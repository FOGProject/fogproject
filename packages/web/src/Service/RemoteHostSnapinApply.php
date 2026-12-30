<?php

namespace FOG\Service;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Router\ETag;
use FOG\Router\V2PeerExport;

/** Manual preview and transactional apply of direct host Snapin assignments. */
final class RemoteHostSnapinApply extends FOGBase
{
    /**
     * The raoType of the row that remembers which Snapins Apply assigned to a
     * host. It is no object of the source, so RemoteApply never reports it.
     *
     * @var string
     */
    const MEMORY = 'hostsnapin';

    public static function supported(): bool
    {
        $columns = DatabaseManager::tableColumns('snapinAssoc');
        return in_array('saremoteorigin', $columns, true) && in_array('saremotesnapin', $columns, true);
    }

    public static function authorize(): void
    {
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Apply must run on the main server.'), 403);
        }
        foreach (['remoteserver.edit', 'host.edit', 'snapin.view'] as $permission) {
            if (Authorization::refuses($permission)) {
                throw new \RuntimeException(_('You do not have permission to change host Snapin assignments.'), 403);
            }
        }
        if (!self::supported()) {
            throw new \RuntimeException(_('The host Snapin assignment schema is not installed.'), 503);
        }
    }

    /**
     * Read a complete host export before accepting absence of an assignment.
     *
     * @return ($optional is true ? array|null : array)
     */
    public static function fetch(callable $read, string $server, bool $optional = false): ?array
    {
        $path = '/api/v2' . V2PeerExport::pathOf('host') . '?limit=' . RemoteApply::PAGE_SIZE;
        $capability = json_decode($read($path), true);
        if (($capability['serverId'] ?? null) !== $server || ($capability['version'] ?? null) !== V2PeerExport::VERSION) {
            throw new \RuntimeException(_('The verified source does not offer host Snapin assignments.'), 409);
        }
        if (($capability['snapinAssignments'] ?? null) !== 1) {
            if ($optional) {
                return null;
            }
            throw new \RuntimeException(_('The verified source does not offer host Snapin assignments.'), 409);
        }
        $path .= '&snapinAssignments=1';
        $cursor = null;
        $cursors = [];
        $origins = [];
        $records = [];
        $total = null;
        $last = 0;
        $bytes = 0;
        $deadline = microtime(true) + RemoteApply::FETCH_SECONDS;
        do {
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException(_('The source took too long to send its export.'), 504);
            }
            $wire = $read($path . ($cursor === null ? '' : '&cursor=' . rawurlencode($cursor)));
            $bytes += strlen($wire);
            $page = json_decode($wire, true);
            $info = $page['page'] ?? [];
            $total = $total ?? ($info['total'] ?? null);
            if ($bytes > 64 * 1024 * 1024 || ($page['serverId'] ?? null) !== $server
                || ($page['version'] ?? null) !== V2PeerExport::VERSION || ($page['snapinAssignments'] ?? null) !== 1
                || !is_int($total) || $total < 0 || $total > RemoteApply::MAX_ROWS || ($info['total'] ?? null) !== $total
                || !is_array($page['data'] ?? null) || count($page['data']) > RemoteApply::PAGE_SIZE
                || count($page['data']) !== ($info['returned'] ?? null) || !array_key_exists('nextCursor', $info)
            ) {
                throw self::invalid();
            }
            foreach ($page['data'] as $row) {
                $id = $row['id'] ?? null;
                if (!is_int($id) || $id <= $last || $id > 2147483647 || count($records) >= $total) {
                    throw self::invalid();
                }
                $last = $id;
                $assignments = null;
                if (array_key_exists('snapinAssignmentIds', $row)) {
                    $assignments = $row['snapinAssignmentIds'];
                    if (!is_array($assignments) || array_values($assignments) !== $assignments) {
                        throw self::invalid();
                    }
                    $seen = [];
                    foreach ($assignments as $snapin) {
                        if (!is_int($snapin) || $snapin < 1 || $snapin > 2147483647 || isset($seen[$snapin])) {
                            throw self::invalid();
                        }
                        $seen[$snapin] = true;
                    }
                }
                $origin = $row['snapinHost'] ?? null;
                if ($assignments !== null && (
                    !is_array($origin) || ($origin['type'] ?? null) !== 'host'
                    || !is_string($origin['serverId'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $origin['serverId'])
                    || !is_int($origin['id'] ?? null) || $origin['id'] < 1 || $origin['id'] > 2147483647
                )) {
                    throw self::invalid();
                }
                if ($assignments !== null) {
                    $canonical = $origin['serverId'] . ':' . $origin['id'];
                    if (isset($origins[$canonical])) {
                        throw self::invalid();
                    }
                    $origins[$canonical] = true;
                }
                $records[$id] = $assignments === null ? null : ['origin' => $origin, 'assignments' => $assignments];
            }
            $cursor = $info['nextCursor'];
            if ($cursor !== null) {
                if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 2048 || isset($cursors[$cursor]) || !$page['data']) {
                    throw self::invalid();
                }
                $cursors[$cursor] = true;
            }
        } while ($cursor !== null);
        if (count($records) !== $total) {
            throw self::invalid();
        }
        return $records;
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException(_('The host Snapin assignment export was incomplete or invalid.'), 502);
    }

    /** Resolve canonical hosts through existing confirmed bindings. */
    public static function hosts(array $records): array
    {
        $regular = Host::regularHostWhere('hostID') ?? '1=1';
        $scope = Authorization::scopedObjectWhere('host', 'hostID') ?? '1=1';
        $rows = RemotePull::rows(
            "SELECT hostID,hostName,COALESCE(raoServerID,peiServerID) AS originServer,COALESCE(raoSourceID,hostID) AS originID
            FROM hosts JOIN peerExportIdentity ON peiSlot=1
            LEFT JOIN remoteApplyObjects ON raoType='host' AND hostExportOrigin='imported' AND raoLocalID=hostID
            WHERE (hostExportOrigin='local' OR raoServerID IS NOT NULL) AND hostPending=0
            AND ($regular) AND ($scope) ORDER BY hostName,hostID"
        );
        // A scope check of one host can ask a plugin, so only the hosts of the
        // export are checked.
        $exported = [];
        foreach (array_filter($records) as $record) {
            $exported[$record['origin']['serverId']][$record['origin']['id']] = true;
        }
        $visible = [];
        foreach ($rows as $row) {
            if (isset($exported[$row['originServer']][(int)$row['originID']])
                && Authorization::objectInScope('host', (int)$row['hostID'])) {
                $visible[$row['originServer']][(int)$row['originID']] = (string)$row['hostName'];
            }
        }
        $hosts = [];
        foreach ($records as $source => $record) {
            if ($record === null) {
                continue;
            }
            $origin = $record['origin'];
            $name = $visible[$origin['serverId']][$origin['id']] ?? null;
            if ($name !== null) {
                $hosts[] = ['id' => $source, 'name' => $name];
            }
        }
        return $hosts;
    }

    /**
     * How many hosts that are bound to $server here, and that this user may
     * see, came without their Snapin list.
     */
    public static function withheld(array $records, string $server): int
    {
        $held = [];
        foreach ($records as $id => $record) {
            if ($record === null) {
                $held[$id] = ['origin' => ['serverId' => $server, 'type' => 'host', 'id' => $id], 'assignments' => []];
            }
        }
        return $held ? count(self::hosts($held)) : 0;
    }

    /** Only entries still visible in the verified catalog can be added. */
    public static function catalog(callable $readPage, array $assignments): array
    {
        $wanted = array_fill_keys($assignments, true);
        $items = [];
        $after = 0;
        $seen = 0;
        $deadline = microtime(true) + RemoteApply::FETCH_SECONDS;
        while ($wanted) {
            $page = $readPage($after);
            $seen += count($page['data']);
            if (microtime(true) >= $deadline) {
                throw new \RuntimeException(_('The source took too long to send its export.'), 504);
            }
            if ($seen > RemoteApply::MAX_ROWS) {
                throw self::invalid();
            }
            foreach ($page['data'] as $item) {
                if (isset($wanted[$item['id']]) && $item['transferable']) {
                    $items[$item['id']] = ['name' => $item['name'], 'sha512' => $item['sha512']];
                    unset($wanted[$item['id']]);
                }
            }
            if ($page['next'] === null) {
                break;
            }
            $after = $page['next'];
        }
        return $items;
    }

    /** Compare under the same row locks used for the write. */
    public static function take(
        int $peer,
        string $server,
        int $sourceHost,
        array $origin,
        array $assignments,
        array $catalog,
        callable $pairLock,
        string $review = '',
        array $confirmed = [],
        bool $scheduled = false
    ): array {
        self::authorize();
        $key = $scheduled ? '' : ETag::lastingKey();
        return self::$DB->retryTransaction(static function () use (
            $peer,
            $server,
            $sourceHost,
            $origin,
            $assignments,
            $catalog,
            $pairLock,
            $review,
            $confirmed,
            $scheduled,
            $key
        ): array {
            $pin = $pairLock();
            $binding = RemotePull::rows(
                'SELECT rapPin FROM remoteApplyPeers WHERE rapServerID=? AND rapRemoteID=? FOR UPDATE',
                [$server, $peer]
            );
            if ($pin === '' || ($binding[0]['rapPin'] ?? null) !== $pin) {
                throw new \RuntimeException(_('Apply a verified export from this pairing first.'), 409);
            }
            $regular = Host::regularHostWhere('hostID') ?? '1=1';
            $find = "SELECT hostID,hostName FROM hosts JOIN peerExportIdentity ON peiSlot=1
                LEFT JOIN remoteApplyObjects ON raoType='host' AND raoLocalID=hostID AND hostExportOrigin='imported'
                WHERE hostPending=0 AND ($regular)
                AND ((hostExportOrigin='local' AND peiServerID=? AND hostID=?)
                OR (raoServerID=? AND raoSourceID=?))";
            $owner = [$origin['serverId'], $origin['id'], $origin['serverId'], $origin['id']];
            // A schedule asks this for each host. So the host is found by key,
            // and then only that one is locked and checked.
            $bound = RemotePull::rows(
                "SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host' AND raoServerID=? AND raoSourceID=?",
                [$origin['serverId'], $origin['id']]
            );
            $row = [];
            foreach ([(int)($bound[0]['raoLocalID'] ?? 0), (int)$origin['id']] as $id) {
                $row = $row ?: (RemotePull::rows("$find AND hostID=? FOR UPDATE", array_merge($owner, [$id]))[0] ?? []);
            }
            $host = (int)($row['hostID'] ?? 0);
            if ($host < 1 || !Authorization::objectInScope('host', $host)) {
                throw new \RuntimeException(_('The bound host is not available in your sites.'), 404);
            }

            $current = RemotePull::rows(
                'SELECT saID,saSnapinID,saSequence,saRemoteOrigin,saRemoteSnapin FROM snapinAssoc
                WHERE saHostID=? ORDER BY saSequence,saID FOR UPDATE',
                [$host]
            );
            $links = RemotePull::rows(
                "SELECT rspSourceID,rspSourceName,rspHash,sID,sName,sEnabled,sHash
                FROM remoteSnapins JOIN snapins ON sID=rspLocalID WHERE rspServerID=?
                AND rspState='complete' FOR UPDATE",
                [$peer]
            );
            $local = array_column($current, null, 'saSnapinID');
            $linked = array_column($links, null, 'rspSourceID');
            $plan = ['host' => (string)$row['hostName'], 'changes' => [], 'pending' => []];
            $keep = [];
            $managed = [];
            $existingOrder = [];
            foreach ($current as $association) {
                if ($association['saRemoteOrigin'] === $server) {
                    $existingOrder[] = (int)$association['saSnapinID'];
                }
            }
            foreach ($assignments as $source) {
                $link = $linked[$source] ?? [];
                $entry = $catalog[$source] ?? null;
                $target = (int)($link['sID'] ?? 0);
                if ($target < 1 || !Authorization::objectInScope('snapin', $target) || $entry === null
                    || $link['rspSourceName'] !== $entry['name'] || strtolower($link['rspHash']) !== $entry['sha512']
                    || strtolower((string)$link['sHash']) !== $entry['sha512']
                ) {
                    $plan['pending'][] = $source;
                    continue;
                }
                $old = $local[$target] ?? [];
                if ($old && ($old['saRemoteOrigin'] !== $server || (int)$old['saRemoteSnapin'] !== $source)) {
                    continue;
                }
                $managed[$target] = $source;
                if (!$old) {
                    $plan['changes']['add-' . $target] = self::change('add', $link, (bool)$link['sEnabled']);
                }
            }
            foreach ($current as $association) {
                $target = (int)$association['saSnapinID'];
                $source = (int)$association['saRemoteSnapin'];
                if ($association['saRemoteOrigin'] !== $server) {
                    $keep[$target] = (int)$association['saSequence'];
                    continue;
                }
                if (isset($managed[$target])) {
                    continue;
                }
                $stillAssigned = in_array($source, $assignments, true);
                $link = $linked[$source] ?? [];
                if ($stillAssigned || (int)($link['sID'] ?? 0) !== $target
                    || !Authorization::objectInScope('snapin', $target)
                ) {
                    $keep[$target] = (int)$association['saSequence'];
                    continue;
                }
                $plan['changes']['remove-' . $target] = self::change('remove', $link, true);
            }
            $expectedOrder = array_keys($managed);
            $lastLocal = $keep ? max($keep) : 0;
            // Only the assignments made here come first. The order between two
            // source servers is free, or each Apply would move the other one.
            $lastOwn = 0;
            foreach ($current as $association) {
                if ($association['saRemoteOrigin'] === '') {
                    $lastOwn = max($lastOwn, (int)$association['saSequence']);
                }
            }
            $reorder = array_values(array_intersect($existingOrder, $expectedOrder)) !== array_values(array_intersect($expectedOrder, $existingOrder));
            foreach ($expectedOrder as $target) {
                $reorder = $reorder || (isset($local[$target]) && (int)$local[$target]['saSequence'] <= $lastOwn);
            }
            if ($reorder) {
                $plan['changes']['order'] = ['type' => 'order', 'name' => _('Update the remote Snapin order'), 'confirm' => false];
            }
            $known = self::known($server, $sourceHost, $host);
            if ($scheduled) {
                // Apply assigned it before, and somebody took it off this host.
                // Only a person puts it back.
                foreach (array_keys(array_diff_key($known, $local)) as $target) {
                    if (isset($plan['changes']['add-' . $target])) {
                        $plan['changes']['add-' . $target]['confirm'] = true;
                    }
                }
                $result = self::applyScheduled((string)$row['hostName'], $host, $server, $assignments, $local, $plan, $keep, $managed, $existingOrder);
                self::remember($server, $sourceHost, $host, $known);
                return $result;
            }
            $plan['review'] = hash_hmac('sha256', json_encode(
                [(int)self::$FOGUser->get('id'), $peer, $pin, $server, $sourceHost, $origin, $host, $current, $assignments, $catalog, $links, $plan],
                JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
            ), $key);
            if ($review === '') {
                return $plan;
            }
            if (!hash_equals($plan['review'], $review)) {
                throw new \RuntimeException(_('The assignments changed. Open a new preview before applying.'), 409);
            }
            foreach ($plan['changes'] as $action => $change) {
                if ($change['confirm'] && !in_array($action, $confirmed, true)) {
                    throw new \RuntimeException(_('Confirm every enabled Snapin and removal shown in the preview.'), 409);
                }
            }
            if ($plan['changes']) {
                // As on the host page: the limit refuses more, never fewer.
                $adds = in_array('add', array_column($plan['changes'], 'type'), true);
                $limit = $adds ? (int)self::getSetting('FOG_SNAPIN_LIMIT') : 0;
                if (($limit > 0 && count($keep) + count($managed) > $limit) || $lastLocal + count($managed) > 2147483647) {
                    throw new \RuntimeException(_('The host would exceed its Snapin assignment limit.'), 409);
                }
                self::write($host, (string)$row['hostName'], $server, $plan['changes'], $managed, $lastLocal, $local);
            }
            // A removal at the source ends here, so a later assignment there
            // counts as a new one.
            foreach (array_keys($known) as $target) {
                if (isset($plan['changes']['remove-' . $target])) {
                    unset($known[$target]);
                }
            }
            self::remember($server, $sourceHost, $host, $known);
            return ['applied' => count($plan['changes'])];
        });
    }

    private static function change(string $type, array $link, bool $confirm): array
    {
        return ['type' => $type, 'name' => (string)$link['sName'], 'confirm' => $confirm];
    }

    /**
     * The Snapins that Apply assigned to a host, as keys.
     *
     * @return array<int, true>
     */
    private static function known(string $server, int $sourceHost, int $host): array
    {
        $row = RemotePull::rows(
            'SELECT raoApplied FROM remoteApplyObjects WHERE raoServerID=? AND raoType=? AND raoSourceID=? FOR UPDATE',
            [$server, self::MEMORY, $sourceHost]
        )[0] ?? [];
        $memory = (array)json_decode((string)($row['raoApplied'] ?? ''), true);
        // The source host can be bound to another host now.
        return $host === ($memory['host'] ?? 0) ? array_fill_keys((array)($memory['snapins'] ?? []), true) : [];
    }

    /** Store what Apply assigned: $known and what is on the host now. */
    private static function remember(string $server, int $sourceHost, int $host, array $known): void
    {
        $rows = RemotePull::rows(
            'SELECT saSnapinID FROM snapinAssoc WHERE saHostID=? AND saRemoteOrigin=? FOR UPDATE',
            [$host, $server]
        );
        foreach ($rows as $row) {
            $known[(int)$row['saSnapinID']] = true;
        }
        if ($known === self::known($server, $sourceHost, $host)) {
            return;
        }
        $applied = json_encode(['host' => $host, 'snapins' => array_keys($known)], JSON_THROW_ON_ERROR);
        RemotePull::write(
            'INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoSeen,raoApplied) VALUES (?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE raoApplied=?',
            [$server, self::MEMORY, $sourceHost, '{}', $applied, $applied]
        );
    }

    /** Apply only actions that need no human confirmation. */
    private static function applyScheduled(
        string $name,
        int $host,
        string $server,
        array $assignments,
        array $local,
        array $plan,
        array $keep,
        array $managed,
        array $existingOrder
    ): array {
        $pending = count($plan['pending']);
        $changes = $plan['changes'];
        foreach ($changes as $action => $change) {
            if (!$change['confirm']) {
                continue;
            }
            ++$pending;
            unset($changes[$action]);
            if ($change['type'] === 'remove') {
                $target = (int)substr($action, 7);
                $keep[$target] = (int)$local[$target]['saSequence'];
            } else {
                unset($managed[(int)substr($action, 4)]);
            }
        }
        if (array_intersect_key($keep, array_fill_keys($existingOrder, true))) {
            // A retained source row stays where it is. Only append new rows
            // that follow all its source assignments already on this host.
            if (isset($changes['order'])) {
                ++$pending;
                unset($changes['order']);
            }
            $positions = array_flip($assignments);
            $lastExisting = -1;
            foreach ($existingOrder as $target) {
                $lastExisting = max($lastExisting, $positions[(int)$local[$target]['saRemoteSnapin']] ?? -1);
            }
            $keep = array_column($local, 'saSequence', 'saSnapinID');
            foreach ($managed as $target => $source) {
                if (!isset($changes['add-' . $target])) {
                    unset($managed[$target]);
                } elseif ($positions[$source] < $lastExisting) {
                    unset($managed[$target], $changes['add-' . $target]);
                    ++$pending;
                }
            }
        }
        $sequence = $keep ? max($keep) : 0;
        $added = count($managed) - count(array_intersect_key($managed, $local));
        $limit = $added > 0 ? (int)self::getSetting('FOG_SNAPIN_LIMIT') : 0;
        if (($limit > 0 && count($keep) + count($managed) > $limit) || $sequence + count($managed) > 2147483647) {
            return ['applied' => 0, 'pending' => $pending + count($changes)];
        }
        if ($changes) {
            self::write($host, $name, $server, $changes, $managed, $sequence, $local, true);
        }
        return ['applied' => count($changes), 'pending' => $pending];
    }

    private static function write(
        int $host,
        string $name,
        string $server,
        array $changes,
        array $managed,
        int $sequence,
        array $local,
        bool $scheduled = false
    ): void {
        $before = array_keys($local);
        foreach ($changes as $action => $change) {
            if ($change['type'] === 'remove') {
                $target = (int)substr($action, 7);
                RemotePull::write('DELETE FROM snapinAssoc WHERE saID=? AND saHostID=? AND saRemoteOrigin=?', [$local[$target]['saID'], $host, $server]);
            }
        }
        foreach ($managed as $target => $source) {
            ++$sequence;
            if (isset($local[$target])) {
                if ((int)$local[$target]['saSequence'] !== $sequence) {
                    RemotePull::write(
                        'UPDATE snapinAssoc SET saSequence=? WHERE saID=? AND saHostID=? AND saRemoteOrigin=?',
                        [$sequence, $local[$target]['saID'], $host, $server]
                    );
                }
            } else {
                RemotePull::write(
                    'INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence,saRemoteOrigin,saRemoteSnapin) VALUES (?,?,?,?,?)',
                    [$host, $target, $sequence, $server, $source]
                );
            }
        }
        // FOR UPDATE reads the newest rows, as the read of $local does.
        $after = array_map('intval', array_column(RemotePull::rows(
            'SELECT saSnapinID FROM snapinAssoc WHERE saHostID=? ORDER BY saSequence,saID FOR UPDATE',
            [$host]
        ), 'saSnapinID'));
        $audit = Audit::recordAside([
            'type' => 'remote.snapin.assignment', 'subjectType' => 'host', 'subjectID' => $host,
            'subjectLabel' => $name, 'permission' => 'host.edit', 'outcome' => Audit::ALLOWED, 'renderable' => 1,
            'text' => sprintf('Applied Snapin assignments from server %s', $server),
        ] + ($scheduled ? ['authSource' => 'schedule'] : []));
        // The Snapins of the host in run order, before and after.
        if (1 !== Audit::changes($audit, 'host', $host, ['snapins' => [implode(',', $before), implode(',', $after)]], $name)) {
            throw new \RuntimeException(_('The Snapin assignment apply could not be audited.'), 500);
        }
        // A plugin hears of the change as after a save of the host, and only
        // when the transaction is committed.
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if ($added || $removed) {
            PDODB::afterTransaction(static function ($committed) use ($host, $added, $removed) {
                if ($committed) {
                    self::$HookManager->processEvent('ASSOCIATION_UPDATED', [
                        'association' => 'SnapinAssociation',
                        'owner' => new Host($host),
                        'item' => 'snapin',
                        'added' => $added,
                        'removed' => $removed,
                    ]);
                }
            });
        }
    }
}
