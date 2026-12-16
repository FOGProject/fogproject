<?php
/**
 * The database writes a storage node asks of the main server (#2988).
 *
 * PHP version 7.4+
 *
 * @category NodeReportOps
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Agent\SoftwareCache;
use FOG\Base\FOGBase;
use FOG\Items\MulticastSession;
use FOG\Managers\FileHashManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\SyncStateManager;
use FOG\Util\ImageIntegrity;

/**
 * The operations of NodeReportEndpoint that replace a storage node's own
 * database writes (ADR 0061). The account of a node holds SELECT only. Each
 * operation is accepted only for rows that the signing key may write; N is the
 * set of node records the key is bound to.
 *
 * The target rule, for a row about node T (and the item it is about, when
 * there is one): T is in N, or a node of N is the enabled master of a group
 * that holds T, or T is the enabled master of a group the item belongs to.
 *
 *  - verify{record,due,repairing,scheduled,demote,clearRequested}: an
 *    imageVerifications row of an image and a node T (target rule, the item is
 *    the image). `scheduled` names nodes of N only.
 *  - hashStore(rows), hashForget(node, pathHash): fileHashes rows of a node T
 *    (target rule with no item).
 *  - syncState(kind, item, node, state, message): a syncStates row (target
 *    rule, the item is the sync path or the snapin).
 *  - cacheNode{record,restamp}: a softwareCacheNodes row of a node of N.
 *  - syncCycle(column, nodeIDs): a stamp on nodes of N only.
 *  - mcClaim, mcRelease, mcState, mcStats, mcCancel, mcComplete: a multicast
 *    session whose sender node is in N, or that has no sender and is pinned to
 *    a node of N or to none. mcClaim is the conditional UPDATE of
 *    MulticastSession::claimSender(); mcCancel and mcComplete run
 *    MulticastSession::cancel() and complete() on the main server, with the
 *    task, task log and association changes they make.
 *
 * Each operation checks its fields. A field it does not know is refused.
 *
 * @category NodeReportOps
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NodeReportOps extends FOGBase
{
    /**
     * The most rows of one hashStore.
     *
     * @var int
     */
    const MAX_HASH_ROWS = 500;
    /**
     * The item kinds and the group association each one has.
     *
     * @var array
     */
    const ITEMS = [
        'image' => ['imageGroupAssoc', 'igaImageID', 'igaStorageGroupID'],
        'syncpath' => ['syncPathGroupAssoc', 'spgaSyncPathID', 'spgaStorageGroupID'],
        'snapin' => ['snapinGroupAssoc', 'sgaSnapinID', 'sgaStorageGroupID'],
    ];

    /**
     * Runs one operation of this class.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array|null The result, or null when the name is not one of ours
     */
    public static function run(array $op, array $nodes): ?array
    {
        switch ((string)($op['op'] ?? '')) {
            case 'verify':
                return self::_verify($op, $nodes);
            case 'hashStore':
                return self::_hashStore($op, $nodes);
            case 'hashForget':
                return self::_hashForget($op, $nodes);
            case 'syncState':
                return self::_syncState($op, $nodes);
            case 'cacheNode':
                return self::_cacheNode($op, $nodes);
            case 'syncCycle':
                return self::_syncCycle($op, $nodes);
            case 'mcClaim':
                return self::_mcClaim($op, $nodes);
            case 'mcRelease':
                return self::_mcRelease($op, $nodes);
            case 'mcState':
                return self::_mcState($op, $nodes);
            case 'mcStats':
                return self::_mcStats($op, $nodes);
            case 'mcCancel':
                return self::_mcEnd($op, $nodes, false);
            case 'mcComplete':
                return self::_mcEnd($op, $nodes, true);
            case 'transferCheck':
                return self::_transferCheck($op, $nodes);
            case 'nodeCreds':
                // The secrets a node needs, now that it reads views (#2998).
                return NodeCreds::run($op, $nodes);
        }
        return null;
    }

    /**
     * Operation transferCheck{token, image}: does an image transfer grant
     * (ADR 0055) that a node serves still pass? A node reads no token, user
     * or role table (#2998), so the main server runs the check of
     * content.php (ContentEndpoint::transferPasses()) and answers
     * allowed true or false. The grant must exist, be unexpired, be for the
     * image, and name a record of N as its serving node. Anything else is
     * allowed false. The answer holds no scope: the node serves from its own
     * view of the grant row.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _transferCheck(array $op, array $nodes): array
    {
        $token = $op['token'] ?? null;
        $image = self::_int($op['image'] ?? null, 1);
        if (!self::_only($op, ['op', 'token', 'image']) || !is_string($token)
            || 1 !== preg_match(ContentEndpoint::TOKEN_PATTERN, $token) || null === $image
        ) {
            return self::_no();
        }
        $hash = hash('sha256', $token);
        $rows = ContentToken::rows(
            'SELECT `ctTokenHash`, `ctAPITokenID`, `ctNodeID` FROM `contentTransfers` '
            . 'WHERE `ctTokenHash` = :hash AND `ctImageID` = :image AND `ctExpires` > :now',
            [':hash' => $hash, ':image' => $image, ':now' => (string)self::storageNow()]
        );
        foreach ($rows as $row) {
            if (!hash_equals((string)$row['ctTokenHash'], $hash)
                || !in_array((int)$row['ctNodeID'], array_map('intval', $nodes), true)
            ) {
                continue;
            }
            return self::_yes(
                false,
                ['allowed' => ContentEndpoint::transferPasses((int)$row['ctAPITokenID'], $image)]
            );
        }
        return self::_yes(false, ['allowed' => false]);
    }

    /**
     * An accepted result.
     *
     * @param bool  $changed Did a row change?
     * @param array $extra   More fields of the result.
     *
     * @return array
     */
    private static function _yes($changed, array $extra = []): array
    {
        return ['ok' => true, 'changed' => (bool)$changed] + $extra;
    }

    /**
     * A refused result.
     *
     * @param string $why Why.
     *
     * @return array
     */
    private static function _no($why = 'refused'): array
    {
        return ['ok' => false, 'changed' => false, 'error' => (string)$why];
    }

    /**
     * An integer field, or null when it is not a whole number in range.
     *
     * @param mixed $v   The value.
     * @param int   $min The smallest.
     *
     * @return int|null
     */
    private static function _int($v, $min = 0): ?int
    {
        if (is_string($v) && 1 === preg_match('/^[0-9]{1,18}$/', $v)) {
            $v = (int)$v;
        }
        return is_int($v) && $v >= $min ? $v : null;
    }

    /**
     * A datetime field, Y-m-d H:i:s.
     *
     * @param mixed $v The value.
     *
     * @return string|null null when it is not one
     */
    private static function _time($v): ?string
    {
        return is_string($v) && 1 === preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $v)
            ? $v
            : null;
    }

    /**
     * Do the fields of an operation stay inside a list?
     *
     * @param array    $fields The fields as sent.
     * @param string[] $known  The names that are allowed.
     *
     * @return bool
     */
    private static function _only(array $fields, array $known): bool
    {
        return count(array_diff(array_keys($fields), $known)) < 1;
    }

    /**
     * The groups that a node of N is the enabled master of.
     *
     * @param int[] $nodes N.
     *
     * @return int[]
     */
    public static function masteredGroups(array $nodes): array
    {
        $marks = implode(',', array_fill(0, count($nodes), '?'));
        $st = self::$DB->link()->prepare(
            'SELECT DISTINCT `ngmGroupID` FROM `nfsGroupMembers` WHERE `ngmID` IN (' . $marks . ')'
            . " AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1'"
        );
        $st->execute(array_values($nodes));
        $out = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        $st->closeCursor();
        return $out;
    }

    /**
     * The target rule: may the key write a row about node T?
     *
     * @param int[]       $nodes  N.
     * @param int         $target T.
     * @param string|null $kind   image, syncpath or snapin; null for no item.
     * @param int         $item   The item.
     *
     * @return bool
     */
    private static function _mayTarget(array $nodes, int $target, ?string $kind = null, int $item = 0): bool
    {
        if ($target < 1) {
            return false;
        }
        if (in_array($target, $nodes, true)) {
            return true;
        }
        $db = self::$DB->link();
        $st = $db->prepare('SELECT `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled` FROM `nfsGroupMembers` WHERE `ngmID` = ?');
        $st->execute([$target]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (false === $row) {
            return false;
        }
        // A node of N is the enabled master of a group that holds T.
        if (in_array((int)$row['ngmGroupID'], self::masteredGroups($nodes), true)) {
            return true;
        }
        // T is the enabled master of a group the item belongs to.
        if (null === $kind || !isset(self::ITEMS[$kind]) || $item < 1
            || '1' !== (string)$row['ngmIsMasterNode'] || '1' !== (string)$row['ngmIsEnabled']
        ) {
            return false;
        }
        list($table, $itemCol, $groupCol) = self::ITEMS[$kind];
        $st = $db->prepare(
            'SELECT 1 FROM `' . $table . '` WHERE `' . $itemCol . '` = ? AND `' . $groupCol . '` = ? LIMIT 1'
        );
        $st->execute([$item, (int)$row['ngmGroupID']]);
        $found = $st->fetchColumn();
        $st->closeCursor();
        return false !== $found;
    }

    /**
     * Operation verify.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _verify(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $manager = new ImageVerificationManager();
        if ('scheduled' === $kind) {
            $ids = is_array($op['nodeIDs'] ?? null) ? $op['nodeIDs'] : [];
            $ints = [];
            foreach ($ids as $id) {
                $ints[] = self::_int($id, 1);
            }
            if (!self::_only($op, ['op', 'kind', 'nodeIDs']) || count($ints) < 1
                || in_array(null, $ints, true) || count(array_diff($ints, $nodes)) > 0
            ) {
                return self::_no();
            }
            $manager->markScheduled($ints);
            return self::_yes(true);
        }
        $image = self::_int($op['image'] ?? null, 1);
        $node = self::_int($op['node'] ?? null, 1);
        if (null === $image || null === $node || !self::_mayTarget($nodes, $node, 'image', $image)) {
            return self::_no();
        }
        switch ($kind) {
            case 'record':
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'values', 'unless'])
                    || !is_array($op['values'] ?? null)
                ) {
                    return self::_no();
                }
                $values = self::_verifyValues($op['values']);
                $unless = $op['unless'] ?? null;
                if (null === $values || (null !== $unless && null === self::_time($unless))) {
                    return self::_no();
                }
                $manager->record($image, $node, $values, $unless);
                return self::_yes(true);
            case 'due':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::_no();
                }
                $manager->markDue($image, $node);
                return self::_yes(true);
            case 'repairing':
                $generation = $op['generation'] ?? null;
                $generation = null === $generation ? null : self::_int($generation);
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'generation'])
                    || (null === $generation && null !== ($op['generation'] ?? null))
                ) {
                    return self::_no();
                }
                return self::_yes(true, ['repair' => (bool)$manager->markRepairing($image, $node, $generation)]);
            case 'demote':
                if (!self::_only($op, ['op', 'kind', 'image', 'node'])) {
                    return self::_no();
                }
                $manager->demoteScheduled($image, $node);
                return self::_yes(true);
            case 'clearRequested':
                $start = self::_time($op['passStart'] ?? null);
                if (!self::_only($op, ['op', 'kind', 'image', 'node', 'passStart']) || null === $start) {
                    return self::_no();
                }
                $manager->clearRequested($image, $node, $start);
                return self::_yes(true);
        }
        return self::_no('unknown operation');
    }

    /**
     * The values of a verify record, checked. Only the friendly names of
     * ImageVerificationManager::COLUMNS pass.
     *
     * @param array $values The values as sent.
     *
     * @return array|null null when one is not well formed
     */
    private static function _verifyValues(array $values): ?array
    {
        if (count($values) < 1 || !self::_only($values, array_keys(ImageVerificationManager::COLUMNS))) {
            return null;
        }
        $out = [];
        foreach ($values as $name => $v) {
            switch ($name) {
                case 'generation':
                case 'lastSuccessGeneration':
                case 'repairAttempts':
                case 'duration':
                    $out[$name] = self::_int($v);
                    break;
                case 'requested':
                    $out[$name] = self::_int($v);
                    if (null !== $out[$name] && $out[$name] > ImageIntegrity::SCHEDULED) {
                        return null;
                    }
                    break;
                case 'state':
                    $out[$name] = is_string($v) && isset(ImageIntegrity::STATES[$v]) ? $v : null;
                    break;
                case 'lastAttempt':
                case 'lastSuccess':
                case 'readAt':
                case 'repairAt':
                    // A null writes SQL NULL.
                    if (null !== $v && null === self::_time($v)) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
                case 'failures':
                    // JSON text, or null.
                    if (null !== $v && (!is_string($v) || strlen($v) > 16777215)) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
                case 'message':
                    if (!is_string($v) || strlen($v) > 4096) {
                        return null;
                    }
                    $out[$name] = $v;
                    continue 2;
            }
            if (null === $out[$name]) {
                return null;
            }
        }
        return $out;
    }

    /**
     * Operation hashStore: fileHashes rows of nodes the key may write for.
     * All rows are checked before one is written.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _hashStore(array $op, array $nodes): array
    {
        $rows = $op['rows'] ?? null;
        if (!self::_only($op, ['op', 'rows']) || !is_array($rows) || count($rows) < 1
            || count($rows) > self::MAX_HASH_ROWS
        ) {
            return self::_no();
        }
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !self::_only($row, ['node', 'path', 'size', 'mtime', 'ctime', 'sha256'])) {
                return self::_no();
            }
            $node = self::_int($row['node'] ?? null, 1);
            $path = $row['path'] ?? null;
            $sha = (string)($row['sha256'] ?? '');
            $size = self::_int($row['size'] ?? null);
            $mtime = self::_int($row['mtime'] ?? null);
            $ctime = self::_int($row['ctime'] ?? null);
            if (null === $node || !is_string($path) || '' === $path || strlen($path) > 4096
                || false !== strpos($path, "\0") || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
                || null === $size || null === $mtime || null === $ctime
                || !self::_mayTarget($nodes, $node)
            ) {
                return self::_no();
            }
            $clean[] = [$node, $path, $size, $mtime, $ctime, $sha];
        }
        // The main server's own clock, and the hash of the path it computes.
        $manager = new FileHashManager();
        $now = $manager->storageNow();
        foreach ($clean as $r) {
            $manager->store($r[0], $r[1], hash('sha256', $r[1]), $r[2], $r[3], $r[4], $r[5], $now);
        }
        return self::_yes(true);
    }

    /**
     * Operation hashForget.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _hashForget(array $op, array $nodes): array
    {
        $node = self::_int($op['node'] ?? null, 1);
        $hash = (string)($op['pathHash'] ?? '');
        if (!self::_only($op, ['op', 'node', 'pathHash']) || null === $node
            || 1 !== preg_match('/^[0-9a-f]{64}$/', $hash) || !self::_mayTarget($nodes, $node)
        ) {
            return self::_no();
        }
        (new FileHashManager())->forget($node, $hash);
        return self::_yes(true);
    }

    /**
     * Operation syncState.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncState(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $item = self::_int($op['item'] ?? null, 1);
        $node = self::_int($op['node'] ?? null, 1);
        $state = (string)($op['state'] ?? '');
        $message = $op['message'] ?? '';
        if (!self::_only($op, ['op', 'kind', 'item', 'node', 'state', 'message'])
            || !in_array($kind, SyncStateManager::KINDS, true)
            || !in_array($state, SyncStateManager::STATES, true)
            || null === $item || null === $node || !is_string($message) || strlen($message) > 4096
            || !self::_mayTarget($nodes, $node, $kind, $item)
        ) {
            return self::_no();
        }
        (new SyncStateManager())->record($kind, $item, $node, $state, $message);
        return self::_yes(true);
    }

    /**
     * Operation cacheNode: a row of a node of N.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _cacheNode(array $op, array $nodes): array
    {
        $kind = (string)($op['kind'] ?? '');
        $id = self::_int($op['id'] ?? null, 1);
        $node = self::_int($op['node'] ?? null, 1);
        $sha = (string)($op['sha'] ?? '');
        if (null === $id || null === $node || !in_array($node, $nodes, true)
            || 1 !== preg_match('/^[0-9a-f]{64}$/', $sha)
        ) {
            return self::_no();
        }
        if ('restamp' === $kind && self::_only($op, ['op', 'kind', 'id', 'node', 'sha'])) {
            SoftwareCache::restampNode($id, $node, $sha);
            return self::_yes(true);
        }
        $state = (string)($op['state'] ?? '');
        $message = $op['message'] ?? '';
        if ('record' !== $kind || !self::_only($op, ['op', 'kind', 'id', 'node', 'sha', 'state', 'message'])
            || 1 !== preg_match('/^[a-z]{1,16}$/', $state) || !is_string($message)
        ) {
            return self::_no();
        }
        SoftwareCache::recordNode($id, $node, $sha, $state, $message);
        return self::_yes(true);
    }

    /**
     * Operation syncCycle: the cycle stamps of nodes of N, on the clock of the
     * main server.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _syncCycle(array $op, array $nodes): array
    {
        $column = (string)($op['column'] ?? '');
        $ids = is_array($op['nodeIDs'] ?? null) ? $op['nodeIDs'] : [];
        $ints = [];
        foreach ($ids as $id) {
            $ints[] = self::_int($id, 1);
        }
        if (!self::_only($op, ['op', 'column', 'nodeIDs'])
            || !in_array($column, ['ngmSyncCycleStart', 'ngmSyncCycleEnd'], true)
            || count($ints) < 1 || in_array(null, $ints, true) || count(array_diff($ints, $nodes)) > 0
        ) {
            return self::_no();
        }
        self::$DB->link()->prepare(
            'UPDATE `nfsGroupMembers` SET `' . $column . '` = NOW() WHERE `ngmID` IN ('
            . implode(',', array_fill(0, count($ints), '?')) . ')'
        )->execute($ints);
        return self::_yes(true);
    }

    /**
     * The sender node and the pinned node of a session.
     *
     * @param int $id The session.
     *
     * @return array|null
     */
    private static function _session($id): ?array
    {
        $st = self::$DB->link()->prepare(
            'SELECT `msSenderNode`, `msNodeID` FROM `multicastSessions` WHERE `msID` = ?'
        );
        $st->execute([(int)$id]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $row ? null : $row;
    }

    /**
     * Is a session the key's own to write: its sender node is in N, or it has
     * no sender and is pinned to a node of N or to none?
     *
     * @param array|null $row   The row of _session().
     * @param int[]      $nodes N.
     *
     * @return bool
     */
    private static function _mcOwn(?array $row, array $nodes): bool
    {
        if (null === $row) {
            return false;
        }
        $sender = (int)$row['msSenderNode'];
        if ($sender > 0) {
            return in_array($sender, $nodes, true);
        }
        return null === $row['msNodeID'] || in_array((int)$row['msNodeID'], $nodes, true);
    }

    /**
     * Operation mcClaim: the conditional UPDATE of claimSender(), for a node
     * of N. The session must not be held by another node.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array changed is true when the node holds the claim now
     */
    private static function _mcClaim(array $op, array $nodes): array
    {
        $id = self::_int($op['session'] ?? null, 1);
        $node = self::_int($op['node'] ?? null, 1);
        if (!self::_only($op, ['op', 'session', 'node']) || null === $id || null === $node
            || !in_array($node, $nodes, true) || null === self::_session($id)
        ) {
            return self::_no();
        }
        return self::_yes(MulticastSession::claimSender($id, $node));
    }

    /**
     * Operation mcRelease.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcRelease(array $op, array $nodes): array
    {
        $id = self::_int($op['session'] ?? null, 1);
        if (!self::_only($op, ['op', 'session']) || null === $id || !self::_mcOwn(self::_session($id), $nodes)) {
            return self::_no();
        }
        (new MulticastSessionManager())->update(
            ['id' => $id],
            '',
            ['senderpid' => 0, 'sendernode' => null]
        );
        return self::_yes(true);
    }

    /**
     * Operation mcState: the sender columns of a session, and the one write
     * that cancels a session with no task.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcState(array $op, array $nodes): array
    {
        $id = self::_int($op['session'] ?? null, 1);
        $fields = $op['fields'] ?? null;
        if (!self::_only($op, ['op', 'session', 'fields']) || null === $id || !is_array($fields)
            || count($fields) < 1 || !self::_only($fields, ['stateID', 'senderpid', 'sendernode', 'senderstart', 'transferstart', 'name'])
            || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::_no();
        }
        $states = [
            (int)self::getQueuedState(),
            (int)self::getProgressState(),
            (int)self::getCancelledState(),
            (int)self::getCompleteState(),
        ];
        $set = [];
        foreach ($fields as $name => $v) {
            switch ($name) {
                case 'stateID':
                    $v = self::_int($v);
                    if (null === $v || !in_array($v, $states, true)) {
                        return self::_no();
                    }
                    break;
                case 'senderpid':
                    $v = self::_int($v);
                    if (null === $v) {
                        return self::_no();
                    }
                    break;
                case 'sendernode':
                    // A reference: NULL, or a node of N.
                    if (null !== $v) {
                        $v = self::_int($v, 1);
                        if (null === $v || !in_array($v, $nodes, true)) {
                            return self::_no();
                        }
                    }
                    break;
                case 'senderstart':
                    $v = self::_time($v);
                    if (null === $v) {
                        return self::_no();
                    }
                    break;
                case 'transferstart':
                    if (null !== $v) {
                        $v = self::_time($v);
                        if (null === $v) {
                            return self::_no();
                        }
                    }
                    break;
                case 'name':
                    // Only the empty name of a session canceled with no task.
                    if ('' !== $v || (int)($fields['stateID'] ?? -1) !== (int)self::getCancelledState()) {
                        return self::_no();
                    }
                    $st = self::$DB->link()->prepare(
                        'SELECT 1 FROM `multicastSessionsAssoc` WHERE `msID` = ? LIMIT 1'
                    );
                    $st->execute([$id]);
                    $has = $st->fetchColumn();
                    $st->closeCursor();
                    if (false !== $has) {
                        return self::_no();
                    }
                    break;
            }
            $set[$name] = $v;
        }
        (new MulticastSessionManager())->update(['id' => $id], '', $set);
        return self::_yes(true);
    }

    /**
     * Operation mcStats: the percent of a session.
     *
     * @param array $op    The operation.
     * @param int[] $nodes N.
     *
     * @return array
     */
    private static function _mcStats(array $op, array $nodes): array
    {
        $id = self::_int($op['session'] ?? null, 1);
        $percent = self::_int($op['percent'] ?? null);
        if (!self::_only($op, ['op', 'session', 'percent']) || null === $id || null === $percent
            || $percent > 100 || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::_no();
        }
        (new MulticastSessionManager())->update(['id' => $id], '', ['percent' => $percent]);
        return self::_yes(true);
    }

    /**
     * Operations mcCancel and mcComplete: the main server runs
     * MulticastSession::cancel() or complete() itself.
     *
     * @param array $op       The operation.
     * @param int[] $nodes    N.
     * @param bool  $complete true for complete(), false for cancel()
     *
     * @return array
     */
    private static function _mcEnd(array $op, array $nodes, bool $complete): array
    {
        $id = self::_int($op['session'] ?? null, 1);
        $await = $op['await'] ?? false;
        if (!self::_only($op, $complete ? ['op', 'session', 'await'] : ['op', 'session'])
            || null === $id || !is_bool($await) || !self::_mcOwn(self::_session($id), $nodes)
        ) {
            return self::_no();
        }
        $session = new MulticastSession($id);
        return self::_yes($complete ? $session->complete($await) : $session->cancel());
    }
}
