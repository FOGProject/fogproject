<?php
/**
 * The requests to copy one sync item to chosen storage nodes now (#3848).
 *
 * PHP version 7.4+
 *
 * @category SyncNow
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Router\HTTPResponseCodes;

/**
 * All reads and writes of the table syncNow, and the rule that says which
 * node gets a sync item from which node.
 *
 * It runs on the main server only. A storage node cannot read the table: its
 * services use the signed operation syncNow of NodeReportOps, which calls
 * this class.
 *
 * The table has one row for each item and storage node: the last Sync now of
 * that pair. FOGSyncReplicator on the source node takes the active rows
 * (take()), copies, and reports each step (report()).
 *
 * A row is active in the states waiting, checking and copying. An active row
 * whose source service gave no sign for 24 hours, or whose source node was
 * deleted, counts as failed. Every read computes that (ACTIVE), so no job has
 * to change such a row, and the service never takes it.
 *
 * @category SyncNow
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncNow extends FOGBase
{
    public const WAITING = 'waiting';
    public const CHECKING = 'checking';
    public const COPYING = 'copying';
    public const DONE = 'done';
    public const FAILED = 'failed';
    /**
     * The states of a row that the service still works on.
     */
    public const ACTIVE_STATES = [self::WAITING, self::CHECKING, self::COPYING];
    /**
     * The characters snMessage holds.
     */
    private const MAX_MESSAGE = 1024;
    /**
     * The condition of an active row.
     */
    private const ACTIVE = "(`snState` IN ('" . self::WAITING . "','" . self::CHECKING . "','" . self::COPYING . "')"
        . ' AND `snSourceID` IS NOT NULL AND `snSeen` >= NOW() - INTERVAL 24 HOUR)';

    /**
     * The storage group whose master sends an item to each target node.
     *
     * The rule of FOGReplicator::_replicateGroup(), read from the database
     * and never from a node. Only a group with an enabled master node runs a
     * pass.
     *
     *   - Node pass: each such group copies to its enabled members (not its
     *     master), from its own master. A replicator with nodesInEveryGroup
     *     (the sync items) does this for every group, associated or not.
     *     A snapin does it for the groups it is associated with.
     *   - Group pass: the primary group's master copies to the master of
     *     each other associated group. No primary group means no group
     *     pass.
     *
     * @param array $nodes      The enabled nodes: [id, group, master] each.
     * @param array $assoc      [groupID => isPrimary] of the item.
     * @param bool  $everyGroup True for a sync item.
     *
     * @return array [nodeID => groupID] of the nodes that are targets.
     */
    public static function sourceGroups(array $nodes, array $assoc, bool $everyGroup): array
    {
        $hasMaster = [];
        foreach ($nodes as $n) {
            if ($n['master']) {
                $hasMaster[$n['group']] = true;
            }
        }
        $primary = self::_primary($assoc);
        $groupPass = $primary > 0 && isset($hasMaster[$primary]);
        $out = [];
        foreach ($nodes as $n) {
            $g = $n['group'];
            if (!$n['master']) {
                if (isset($hasMaster[$g]) && ($everyGroup || isset($assoc[$g]))) {
                    $out[$n['id']] = $g;
                }
                continue;
            }
            if ($groupPass && $g !== $primary && isset($assoc[$g])) {
                $out[$n['id']] = $primary;
            }
        }
        return $out;
    }

    /**
     * The primary group of an item.
     *
     * @param array $assoc [groupID => isPrimary]
     *
     * @return int 0 when no group is the primary one
     */
    private static function _primary(array $assoc): int
    {
        return (int)array_search(true, $assoc, true);
    }

    /**
     * Where an item can go now: each storage node with its source node, or
     * with the reason why it is not a target.
     *
     * Two target records with the same address and FTP path are one place.
     * They are one entry, under the lowest ID, with all the IDs and names.
     *
     * With $visible, the plan is made from all nodes and then cut to what
     * this user may see. A hidden node is not in it. A hidden source has the
     * ID 0 and a phrase for its name. A place that has a hidden record is not
     * a target: a copy would also replace the files of that record.
     *
     * @param int        $itemID  The sync item.
     * @param int[]|null $visible The nodes that the user may see, null for all.
     *
     * @return array [nodeID => ['id', 'name', 'ids', 'names', 'group',
     *               'groupName', 'source', 'sourceName', 'reason']]. A target
     *               has the reason ''. Empty when there is no such item.
     */
    public static function plan(int $itemID, ?array $visible = null): array
    {
        $item = self::_item($itemID);
        if (null === $item) {
            return [];
        }
        $nodes = self::_nodes();
        $hidden = null === $visible ? [] : array_diff_key($nodes, array_flip($visible));
        // Before the reasons are written: some of them name the source.
        foreach (array_keys($hidden) as $id) {
            $nodes[$id]['name'] = self::_hiddenName();
        }
        $sources = self::_sources($item, $nodes);
        $taken = array_flip(array_column($hidden, 'place'));
        $lowest = [];
        foreach (array_diff_key($sources, $hidden) as $id => $source) {
            if ('' !== $source['reason']) {
                continue;
            }
            $place = $nodes[$id]['place'];
            if (isset($taken[$place])) {
                $sources[$id] = [
                    'source' => 0,
                    'reason' => _('Its folder is also the folder of a storage node that you cannot see.')
                ];
                continue;
            }
            $lowest[$place] = min($lowest[$place] ?? $id, $id);
        }
        $out = [];
        foreach (array_diff_key($nodes, $hidden) as $id => $node) {
            $source = $sources[$id];
            $target = '' === $source['reason'];
            $entry = $target ? $lowest[$node['place']] : $id;
            if (!isset($out[$entry])) {
                $kept = $nodes[$entry];
                $from = $sources[$entry]['source'];
                $out[$entry] = [
                    'id' => $entry,
                    'name' => $kept['name'],
                    'ids' => [],
                    'names' => [],
                    'group' => $kept['group'],
                    'groupName' => $kept['groupName'],
                    'source' => isset($hidden[$from]) ? 0 : $from,
                    'sourceName' => $nodes[$from]['name'] ?? '',
                    'reason' => $source['reason'],
                ];
            }
            $out[$entry]['ids'][] = $id;
            $out[$entry]['names'][] = $node['name'];
        }
        return $out;
    }

    /**
     * What a user reads in place of the name of a node outside their scope.
     *
     * @return string
     */
    private static function _hiddenName(): string
    {
        return _('A storage node that you cannot see');
    }

    /**
     * Why no Sync now can run on this server: one of the two switches that
     * FOGSyncReplicator reads before it takes a request.
     *
     * @return string '' when both are on
     */
    public static function offReason(): string
    {
        if ((int)self::getSetting('SYNCREPLICATORGLOBALENABLED') < 1) {
            return _('Sync now is not available, because Storage Sync is turned off in FOG Settings (SYNCREPLICATORGLOBALENABLED).');
        }
        // As FOGReplicator::kindOn(): a missing row is on.
        $on = self::getSetting('SYNCREPLICATORSYNCPATHSENABLED');
        return null === $on || (int)$on > 0
            ? ''
            : _('Sync now is not available, because the copy of sync items is turned off in FOG Settings (SYNCREPLICATORSYNCPATHSENABLED).');
    }

    /**
     * The source of each storage node for one item, one by one.
     *
     * @param array $item  _item().
     * @param array $nodes _nodes().
     *
     * @return array [nodeID => ['source' => nodeID or 0, 'reason' => text]].
     *               A target has a source and the reason ''.
     */
    private static function _sources(array $item, array $nodes): array
    {
        $enabled = array_filter($nodes, static function (array $node): bool {
            return $node['enabled'];
        });
        $groups = self::sourceGroups($enabled, $item['groups'], true);
        $masters = [];
        foreach ($enabled as $id => $node) {
            if ($node['master']) {
                $masters[$node['group']][] = $id;
            }
        }
        $primary = self::_primary($item['groups']);
        $out = [];
        foreach ($nodes as $id => $node) {
            $out[$id] = ['source' => 0, 'reason' => ''];
            if (SyncPath::isBuiltInPath($item['path'])) {
                $out[$id]['reason'] = _('FOG does not copy a built-in sync item.');
            } elseif (!$node['enabled']) {
                $out[$id]['reason'] = _('The node is disabled.');
            } elseif (!isset($groups[$id])) {
                $out[$id]['reason'] = self::_noSource($node, $item['groups'], $primary);
            } elseif (count($masters[$groups[$id]]) > 1) {
                $out[$id]['reason'] = _('The storage group of the source has more than one enabled master node, so the source is not clear.');
            } else {
                $source = $nodes[$masters[$groups[$id]][0]];
                if ($source['external']) {
                    $out[$id]['reason'] = sprintf(
                        _('The source node %s is external, so no FOG service runs there.'),
                        $source['name']
                    );
                } elseif ($source['place'] === $node['place']) {
                    $out[$id]['reason'] = sprintf(
                        _('The node has the same address and FTP path as its source %s.'),
                        $source['name']
                    );
                } else {
                    $out[$id]['source'] = $source['id'];
                }
            }
        }
        return $out;
    }

    /**
     * Why no node sends the item to an enabled node.
     *
     * @param array $node    One of _nodes().
     * @param array $assoc   [groupID => isPrimary] of the item.
     * @param int   $primary The primary group, or 0.
     *
     * @return string
     */
    private static function _noSource(array $node, array $assoc, int $primary): string
    {
        if (!$node['master']) {
            return _('The storage group of this node has no enabled master node.');
        }
        if ($node['group'] === $primary) {
            return _('This node is the source of the sync item.');
        }
        return isset($assoc[$node['group']])
            ? _('The sync item has no primary storage group with an enabled master node.')
            : _('The storage group of this master node is not associated with the sync item.');
    }

    /**
     * Asks the service to copy an item to some of its targets.
     *
     * All rows are written, or none. A row that is active stays as it is, so
     * a node gets one copy also when two users ask for it. All rows of one
     * request have the same snTime.
     *
     * @param int        $itemID  The sync item.
     * @param int[]      $nodeIDs The nodes, as plan() names them.
     * @param string     $path    The path of the item that the user saw.
     * @param array      $seen    The plan that the user saw: [nodeID => the
     *                            'source' of that node], for each node of
     *                            $nodeIDs.
     * @param string     $user    Who asks.
     * @param int[]|null $visible The $visible of the plan that the user saw.
     *
     * @throws \InvalidArgumentException A sentence for the user: nothing is
     *                                   requested. The code is the HTTP
     *                                   status, 409 when the item or a node is
     *                                   not as the user saw it.
     *
     * @return int[] The nodes that have a new request. A node that is not in
     *               the list has an active one already.
     */
    public static function request(
        int $itemID,
        array $nodeIDs,
        string $path,
        array $seen,
        string $user,
        ?array $visible = null
    ): array {
        // In one order, so two requests never wait for each other's rows.
        $nodeIDs = array_values(array_unique(array_map('intval', $nodeIDs)));
        sort($nodeIDs);
        if (!$nodeIDs) {
            throw new \InvalidArgumentException(
                _('Select at least one storage node.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return self::$DB->retryTransaction(static function () use ($itemID, $nodeIDs, $path, $seen, $user, $visible): array {
            $item = self::_item($itemID);
            if (null === $item) {
                throw new \InvalidArgumentException(
                    _('The sync item does not exist any more.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            if (!$item['enabled']) {
                throw new \InvalidArgumentException(_('The sync item is disabled.'), HTTPResponseCodes::HTTP_CONFLICT);
            }
            $changed = new \InvalidArgumentException(
                _('The item or its storage nodes changed. Look at the list again.'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
            if ($item['path'] !== $path) {
                throw $changed;
            }
            $plan = self::plan($itemID);
            $shown = null === $visible ? $plan : self::plan($itemID, $visible);
            foreach ($nodeIDs as $id) {
                if (!isset($shown[$id], $seen[$id])) {
                    throw $changed;
                }
                if ('' !== $shown[$id]['reason']) {
                    throw new \InvalidArgumentException(
                        sprintf('%s: %s', $shown[$id]['name'], $shown[$id]['reason']),
                        HTTPResponseCodes::HTTP_CONFLICT
                    );
                }
                if ((int)$seen[$id] !== $shown[$id]['source']) {
                    throw $changed;
                }
            }
            $link = self::$DB->link();
            $now = $link->query('SELECT NOW()')->fetchAll(\PDO::FETCH_COLUMN)[0];
            // The insert locks the row of the pair, also when it is there.
            // The update then changes it only when it is not active.
            $insert = $link->prepare(
                'INSERT INTO `syncNow` (`snItemID`,`snNodeID`,`snSourceID`,`snPath`,`snState`,`snBy`,`snTime`,`snSeen`)'
                . " VALUES (?,?,?,?,'" . self::WAITING . "',?,?,?) ON DUPLICATE KEY UPDATE `snID` = `snID`"
            );
            $update = $link->prepare(
                "UPDATE `syncNow` SET `snSourceID` = ?, `snPath` = ?, `snState` = '" . self::WAITING . "', `snMessage` = '',"
                . ' `snBy` = ?, `snTime` = ?, `snSeen` = ?, `snEnded` = NULL'
                . ' WHERE `snItemID` = ? AND `snNodeID` = ? AND NOT ' . self::ACTIVE
            );
            $new = [];
            foreach ($nodeIDs as $id) {
                $source = $plan[$id]['source'];
                $insert->execute([$itemID, $id, $source, $path, $user, $now, $now]);
                $written = $insert->rowCount();
                if ($written < 1) {
                    $update->execute([$source, $path, $user, $now, $now, $itemID, $id]);
                    $written = $update->rowCount();
                }
                if ($written > 0) {
                    $new[] = $id;
                }
            }
            return $new;
        });
    }

    /**
     * The last Sync now of an item on each storage node.
     *
     * With $visible, a hidden node has no row. A hidden source has the ID 0
     * and a phrase for its name, and the same phrase takes the place of the
     * name of each hidden node in a message.
     *
     * @param int        $itemID  The sync item.
     * @param int[]|null $visible The nodes that the user may see, null for all.
     *
     * @return array [nodeID => row of _rows()]
     */
    public static function states(int $itemID, ?array $visible = null): array
    {
        $rows = array_column(self::_rows('`snItemID` = ?', [$itemID]), null, 'node');
        $hidden = null === $visible || !$rows ? [] : array_diff_key(self::_nodes(), array_flip($visible));
        if (!$hidden) {
            return $rows;
        }
        $names = array_diff(array_column($hidden, 'name'), ['']);
        // The longest first, and whole names only: "store" is not "store-2".
        usort($names, static function (string $a, string $b): int {
            return strlen($b) - strlen($a);
        });
        $names = '/(?<![\w-])(?<!\w\.)(?:' . implode('|', array_map(static function (string $name): string {
            return preg_quote($name, '/');
        }, $names)) . ')(?![\w-]|\.\w)/u';
        return array_map(static function (array $row) use ($hidden, $names): array {
            // null, for a text that is not UTF-8, must not show the name.
            $row['message'] = (string)preg_replace($names, self::_hiddenName(), $row['message']);
            if (isset($hidden[$row['source']])) {
                $row['sourceName'] = self::_hiddenName();
                $row['source'] = 0;
            }
            return $row;
        }, array_diff_key($rows, $hidden));
    }

    /**
     * One row, for the checks of the node report.
     *
     * @param int $rowID The row.
     *
     * @return array|null row of _rows()
     */
    public static function row(int $rowID): ?array
    {
        return self::_rows('`snID` = ?', [$rowID])[0] ?? null;
    }

    /**
     * What the service of these source nodes has to do now.
     *
     * Each active row of these sources is checked again first. A row fails
     * when the path of the item changed, when the node is not a target of
     * this source any more, or when the item is disabled and its copy did not
     * start. snSeen is set on all the others.
     *
     * A row whose source is itself an active target of the item is returned
     * with `hold`: the source does not have the files yet. When that source
     * failed since the row was requested, the row fails too.
     *
     * @param int[] $masterIDs The master records of the machine that asks.
     *
     * @return array List of ['id', 'item', 'itemName', 'node', 'name' (of the
     *               node), 'source', 'group' (of the source), 'master' (true
     *               when the copy goes to the master of another group),
     *               'state', 'message', 'time', 'age' (seconds since 'time'),
     *               'enabled' (the item), 'external' (the node), 'hold'].
     */
    public static function take(array $masterIDs): array
    {
        $masterIDs = self::_ids($masterIDs);
        if (!$masterIDs) {
            return [];
        }
        $rows = self::_rows(
            '`snSourceID` IN (' . self::_marks($masterIDs) . ') AND ' . self::ACTIVE,
            $masterIDs
        );
        if (!$rows) {
            return [];
        }
        $nodes = self::_nodes();
        $items = [];
        $out = [];
        foreach ($rows as $row) {
            $itemID = $row['item'];
            if (!isset($items[$itemID])) {
                $item = self::_item($itemID);
                if (null === $item) {
                    // Deleted just now, and its rows with it.
                    continue;
                }
                $items[$itemID] = [$item, self::_sources($item, $nodes), self::states($itemID)];
            }
            list($item, $sources, $states) = $items[$itemID];
            $reason = self::_refusal($row, $item, $sources);
            $hold = false;
            if ('' === $reason && self::WAITING === $row['state']) {
                $origin = self::_primary($item['groups']);
                $hold = self::_holds($row, $states, $nodes, $origin);
                foreach (self::_sourceRows($row, $states, $nodes, $origin) as $first) {
                    // A source that had an active row when this one was
                    // requested has an older 'time', so its last sign counts.
                    if (self::FAILED === $first['state'] && $first['seen'] >= $row['time']) {
                        $reason = _('The source node did not get the files.');
                    }
                }
            }
            if ('' !== $reason) {
                self::report($row['id'], $masterIDs, self::FAILED, $reason);
                continue;
            }
            $group = $nodes[$row['source']]['group'];
            $out[] = [
                'id' => $row['id'],
                'item' => $itemID,
                'itemName' => $item['name'],
                'node' => $row['node'],
                'name' => $row['name'],
                'source' => $row['source'],
                'group' => $group,
                'master' => $nodes[$row['node']]['group'] !== $group,
                'state' => $row['state'],
                'message' => $row['message'],
                'time' => $row['time'],
                'age' => $row['age'],
                'enabled' => $item['enabled'],
                'external' => $nodes[$row['node']]['external'],
                'hold' => $hold,
            ];
        }
        if ($out) {
            $ids = array_column($out, 'id');
            self::$DB->link()->prepare(
                'UPDATE `syncNow` SET `snSeen` = NOW() WHERE `snID` IN (' . self::_marks($ids) . ') AND ' . self::ACTIVE
            )->execute($ids);
        }
        return $out;
    }

    /**
     * Why an active row cannot go on.
     *
     * @param array $row     row of _rows()
     * @param array $item    _item().
     * @param array $sources _sources().
     *
     * @return string '' when it can
     */
    private static function _refusal(array $row, array $item, array $sources): string
    {
        if ($row['path'] !== $item['path']) {
            return _('The path of the sync item changed.');
        }
        $now = $sources[$row['node']] ?? ['source' => 0, 'reason' => _('The storage node does not exist any more.')];
        if ('' !== $now['reason']) {
            return $now['reason'];
        }
        if ($now['source'] !== $row['source']) {
            return sprintf(_('The node does not get the files from %s any more.'), $row['sourceName']);
        }
        if (!$item['enabled'] && self::WAITING === $row['state']) {
            return _('The sync item is disabled.');
        }
        return '';
    }

    /**
     * The rows whose copy brings the item to the source node of another row.
     *
     * They are found by place, not by ID: two records of one place have one
     * row. The master of the primary group has the files already, so nothing
     * brings them there, not even a copy to a second record of its place.
     *
     * @param array $row    The row that waits.
     * @param array $states states() of the item.
     * @param array $nodes  _nodes().
     * @param int   $origin The primary group of the item.
     *
     * @return array List of rows of _rows()
     */
    private static function _sourceRows(array $row, array $states, array $nodes, int $origin): array
    {
        $source = $nodes[$row['source']] ?? null;
        if (null === $source || $source['group'] === $origin) {
            return [];
        }
        $out = [];
        foreach ($states as $nodeID => $other) {
            if ($other['id'] !== $row['id'] && ($nodes[$nodeID]['place'] ?? null) === $source['place']) {
                $out[] = $other;
            }
        }
        return $out;
    }

    /**
     * Does a row wait until its source node has the files?
     *
     * Two machines can each be a master for the other one. Then their rows
     * wait for each other, and the row with the lowest ID goes first.
     *
     * @param array $row    The row that waits.
     * @param array $states states() of the item.
     * @param array $nodes  _nodes().
     * @param int   $origin The primary group of the item.
     *
     * @return bool
     */
    private static function _holds(array $row, array $states, array $nodes, int $origin): bool
    {
        $chain = [];
        $next = $row;
        while (null !== $next && !isset($chain[$next['id']])) {
            $chain[$next['id']] = true;
            $active = array_filter(self::_sourceRows($next, $states, $nodes, $origin), static function (array $one): bool {
                return $one['active'];
            });
            $next = array_shift($active);
        }
        if (null === $next) {
            return count($chain) > 1;
        }
        return $next['id'] !== $row['id'] || min(array_keys($chain)) !== $row['id'];
    }

    /**
     * Records what the service did with a row.
     *
     * Only an active row of these sources changes. A final state writes one
     * audit row.
     *
     * @param int    $rowID     The row.
     * @param int[]  $masterIDs The master records of the machine that reports.
     * @param string $state     The new state.
     * @param string $message   A sentence for the user, or ''.
     *
     * @return bool false when nothing was written
     */
    public static function report(int $rowID, array $masterIDs, string $state, string $message = ''): bool
    {
        $masterIDs = self::_ids($masterIDs);
        $final = in_array($state, [self::DONE, self::FAILED], true);
        if (!$masterIDs || (!$final && !in_array($state, self::ACTIVE_STATES, true))) {
            return false;
        }
        $message = self::storable($message);
        $row = self::$DB->retryTransaction(
            static function () use ($rowID, $masterIDs, $state, $message, $final): ?array {
                $link = self::$DB->link();
                $lock = $link->prepare(
                    'SELECT `snID` FROM `syncNow` WHERE `snID` = ? AND `snSourceID` IN ('
                    . self::_marks($masterIDs) . ') AND ' . self::ACTIVE . ' FOR UPDATE'
                );
                $lock->execute(array_merge([$rowID], $masterIDs));
                if (!$lock->fetchAll(\PDO::FETCH_COLUMN)) {
                    return null;
                }
                $link->prepare(
                    'UPDATE `syncNow` SET `snState` = ?, `snMessage` = ?, `snSeen` = NOW(), `snEnded` = '
                    . ($final ? 'NOW()' : 'NULL') . ' WHERE `snID` = ?'
                )->execute([$state, $message, $rowID]);
                return self::row($rowID);
            }
        );
        if (null === $row) {
            return false;
        }
        if ($final) {
            self::_audit($row);
        }
        return true;
    }

    /**
     * A message as the column and a signed request can hold it. A file name
     * on a disk can have any bytes. Without this the report would fail each
     * time, and the row would stay active for 24 hours.
     *
     * @param string $message The message.
     *
     * @return string
     */
    public static function storable(string $message): string
    {
        return mb_substr(
            (string)preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', mb_scrub($message, 'UTF-8')),
            0,
            self::MAX_MESSAGE,
            'UTF-8'
        );
    }

    /**
     * Writes the audit row of a Sync now that ended. A failure is logged: the
     * result itself is stored.
     *
     * @param array $row row of _rows()
     *
     * @return void
     */
    private static function _audit(array $row): void
    {
        try {
            $item = self::_item($row['item']);
            Audit::record([
                'type' => Audit::SYNCPATH_SYNCNOW_ENDED,
                'subjectType' => 'syncpath',
                'subjectID' => $row['item'],
                'subjectLabel' => $item['name'] ?? '',
                'outcome' => self::DONE === $row['state'] ? Audit::ALLOWED : Audit::FAILED,
                'affectedCount' => 1,
                'renderable' => 1,
                'text' => mb_substr(
                    trim(sprintf('Sync now to node %s: %s. %s', $row['name'], $row['state'], $row['message'])),
                    0,
                    Audit::MAX_DETAIL,
                    'UTF-8'
                ),
                'createdBy' => Audit::MACHINE_ACTOR,
                'authSource' => Audit::SOURCE_REPLICATOR,
            ]);
        } catch (\Throwable $e) {
            self::logFault('SyncNow: the audit row was not stored: ' . $e->getMessage());
        }
    }

    /**
     * The folders that some nodes must hash in full now: those of the rows
     * that wait in checking.
     *
     * @param int[] $nodeIDs The target nodes.
     *
     * @return array List of ['item' => itemID, 'path' => folder]
     */
    public static function due(array $nodeIDs): array
    {
        return self::_folders($nodeIDs, " AND `snState` = '" . self::CHECKING . "' AND " . self::ACTIVE);
    }

    /**
     * The folders of every row of some nodes, whatever its state.
     *
     * @param int[] $nodeIDs The target nodes.
     *
     * @return array List of ['item' => itemID, 'path' => folder]
     */
    public static function folders(array $nodeIDs): array
    {
        return self::_folders($nodeIDs, '');
    }

    /**
     * The items of the rows of some nodes, with the path that each has now.
     *
     * @param int[]  $nodeIDs The target nodes.
     * @param string $and     More of the condition.
     *
     * @return array List of ['item' => itemID, 'path' => folder]
     */
    private static function _folders(array $nodeIDs, string $and): array
    {
        $nodeIDs = self::_ids($nodeIDs);
        if (!$nodeIDs) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT DISTINCT `spID`, `spPath` FROM `syncNow` JOIN `syncPaths` ON `spID` = `snItemID`'
            . ' WHERE `snNodeID` IN (' . self::_marks($nodeIDs) . ')' . $and . ' ORDER BY `spID`'
        );
        $st->execute($nodeIDs);
        return array_map(static function (array $row): array {
            return ['item' => (int)$row['spID'], 'path' => (string)$row['spPath']];
        }, $st->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Rows of the table, as they count now.
     *
     * @param string $where The condition.
     * @param array  $binds Its values.
     *
     * @return array List of ['id', 'item', 'node', 'name', 'source' (0 for
     *               none), 'sourceName', 'path', 'state', 'message', 'by',
     *               'time', 'age' (seconds since 'time'), 'seen', 'silence'
     *               (seconds since 'seen'), 'ended', 'active'], by ID
     */
    private static function _rows(string $where, array $binds): array
    {
        $st = self::$DB->link()->prepare(
            'SELECT `syncNow`.*, ' . self::ACTIVE . ' AS `active`, `n`.`ngmMemberName` AS `name`,'
            . ' TIMESTAMPDIFF(SECOND, `snTime`, NOW()) AS `age`,'
            . ' TIMESTAMPDIFF(SECOND, `snSeen`, NOW()) AS `silence`,'
            . ' `s`.`ngmMemberName` AS `sourceName` FROM `syncNow`'
            . ' JOIN `nfsGroupMembers` `n` ON `n`.`ngmID` = `snNodeID`'
            . ' LEFT JOIN `nfsGroupMembers` `s` ON `s`.`ngmID` = `snSourceID`'
            . ' WHERE ' . $where . ' ORDER BY `snID`'
        );
        $st->execute($binds);
        $out = [];
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $active = 1 === (int)$row['active'];
            $state = (string)$row['snState'];
            $message = (string)$row['snMessage'];
            if (!$active && in_array($state, self::ACTIVE_STATES, true)) {
                $state = self::FAILED;
                $message = null === $row['snSourceID']
                    ? _('The source node does not exist any more.')
                    : sprintf(
                        _('The sync service of %s did not answer for 24 hours.'),
                        $row['sourceName']
                    );
            }
            $out[] = [
                'id' => (int)$row['snID'],
                'item' => (int)$row['snItemID'],
                'node' => (int)$row['snNodeID'],
                'name' => (string)$row['name'],
                'source' => (int)$row['snSourceID'],
                'sourceName' => (string)$row['sourceName'],
                'path' => (string)$row['snPath'],
                'state' => $state,
                'message' => $message,
                'by' => (string)$row['snBy'],
                'time' => (string)$row['snTime'],
                'age' => (int)$row['age'],
                'seen' => (string)$row['snSeen'],
                'silence' => (int)$row['silence'],
                'ended' => (string)$row['snEnded'],
                'active' => $active,
            ];
        }
        return $out;
    }

    /**
     * One sync item with its storage groups.
     *
     * @param int $itemID The sync item.
     *
     * @return array|null ['name', 'path', 'enabled', 'groups' => [groupID =>
     *                    isPrimary]]
     */
    private static function _item(int $itemID): ?array
    {
        $link = self::$DB->link();
        $st = $link->prepare('SELECT `spName`, `spPath`, `spIsEnabled` FROM `syncPaths` WHERE `spID` = ?');
        $st->execute([$itemID]);
        $row = $st->fetchAll(\PDO::FETCH_ASSOC)[0] ?? null;
        if (null === $row) {
            return null;
        }
        $st = $link->prepare(
            'SELECT `spgaStorageGroupID`, `spgaPrimary` FROM `syncPathGroupAssoc`'
            . ' WHERE `spgaSyncPathID` = ? ORDER BY `spgaID`'
        );
        $st->execute([$itemID]);
        return [
            'name' => (string)$row['spName'],
            'path' => (string)$row['spPath'],
            'enabled' => 1 === (int)$row['spIsEnabled'],
            'groups' => array_map(static function ($primary): bool {
                return 1 === (int)$primary;
            }, $st->fetchAll(\PDO::FETCH_KEY_PAIR)),
        ];
    }

    /**
     * Every storage node, with its group and its place.
     *
     * Named columns only: nfsGroupMembers has the login of the node in the
     * same row. The place is the address and the FTP path in one spelling.
     *
     * @return array [nodeID => ['id', 'name', 'group', 'groupName', 'master',
     *               'enabled', 'external', 'place']]
     */
    private static function _nodes(): array
    {
        $rows = self::$DB->link()->query(
            'SELECT `ngmID`, `ngmMemberName`, `ngmGroupID`, `ngName`, `ngmIsMasterNode`, `ngmIsEnabled`,'
            . ' `ngmIsExternal`, `ngmHostname`, `ngmFTPPath` FROM `nfsGroupMembers`'
            . ' LEFT JOIN `nfsGroups` ON `ngID` = `ngmGroupID`'
            . ' ORDER BY `ngName`, `ngmIsMasterNode` DESC, `ngmMemberName`, `ngmID`'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $out[(int)$row['ngmID']] = [
                'id' => (int)$row['ngmID'],
                'name' => (string)$row['ngmMemberName'],
                'group' => (int)$row['ngmGroupID'],
                'groupName' => (string)$row['ngName'],
                'master' => 1 === (int)$row['ngmIsMasterNode'],
                'enabled' => 1 === (int)$row['ngmIsEnabled'],
                'external' => 1 === (int)$row['ngmIsExternal'],
                'place' => strtolower(self::canonicalIP($row['ngmHostname']))
                    . '/' . implode('/', StorageNode::pathParts((string)$row['ngmFTPPath'])),
            ];
        }
        return $out;
    }

    /**
     * IDs as positive numbers, each one time.
     *
     * @param array $ids The IDs.
     *
     * @return int[]
     */
    private static function _ids(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
    }

    /**
     * One placeholder for each value.
     *
     * @param array $values The values, at least one.
     *
     * @return string
     */
    private static function _marks(array $values): string
    {
        return implode(',', array_fill(0, count($values), '?'));
    }
}
