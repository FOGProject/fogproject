<?php

namespace FOG\Service;

use FOG\Auth\Authorization;
use FOG\Items\Host;
use FOG\Router\V2PeerExport;

/** Read verified host references and resolve their canonical local host. */
final class RemoteHostAssignments
{
    /**
     * Read a complete host export before accepting absence of an assignment.
     *
     * @return ($optional is true ? array|null : array)
     */
    public static function fetch(
        callable $read,
        string $server,
        string $kind,
        string $unsupported,
        bool $optional = false
    ): ?array
    {
        $capabilityKey = $kind . 'Assignments';
        $idsKey = $kind . 'AssignmentIds';
        $hostKey = $kind . 'Host';
        $path = '/api/v2' . V2PeerExport::pathOf('host') . '?limit=' . RemoteApply::PAGE_SIZE;
        $capability = json_decode($read($path), true);
        if (($capability['serverId'] ?? null) !== $server || ($capability['version'] ?? null) !== V2PeerExport::VERSION) {
            throw new \RuntimeException($unsupported, 409);
        }
        if (($capability[$capabilityKey] ?? null) !== 1) {
            if ($optional) {
                return null;
            }
            throw new \RuntimeException($unsupported, 409);
        }
        $path .= '&' . $capabilityKey . '=1';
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
                || ($page['version'] ?? null) !== V2PeerExport::VERSION || ($page[$capabilityKey] ?? null) !== 1
                || !is_int($total) || $total < 0 || $total > RemoteApply::MAX_ROWS || ($info['total'] ?? null) !== $total
                || !is_array($page['data'] ?? null) || count($page['data']) > RemoteApply::PAGE_SIZE
                || count($page['data']) !== ($info['returned'] ?? null) || !array_key_exists('nextCursor', $info)
            ) {
                throw self::invalid($kind);
            }
            foreach ($page['data'] as $row) {
                $id = $row['id'] ?? null;
                if (!is_int($id) || $id <= $last || $id > 2147483647 || count($records) >= $total) {
                    throw self::invalid($kind);
                }
                $last = $id;
                $assignments = null;
                if (array_key_exists($idsKey, $row)) {
                    $assignments = $row[$idsKey];
                    if (!is_array($assignments) || array_values($assignments) !== $assignments) {
                        throw self::invalid($kind);
                    }
                    $seen = [];
                    foreach ($assignments as $assignment) {
                        if (!is_int($assignment) || $assignment < 1 || $assignment > 2147483647 || isset($seen[$assignment])) {
                            throw self::invalid($kind);
                        }
                        $seen[$assignment] = true;
                    }
                }
                $origin = $row[$hostKey] ?? null;
                if ($assignments !== null && (
                    !is_array($origin) || ($origin['type'] ?? null) !== 'host'
                    || !is_string($origin['serverId'] ?? null) || !preg_match('/^[0-9a-f]{32}$/D', $origin['serverId'])
                    || !is_int($origin['id'] ?? null) || $origin['id'] < 1 || $origin['id'] > 2147483647
                )) {
                    throw self::invalid($kind);
                }
                if ($assignments !== null) {
                    $canonical = $origin['serverId'] . ':' . $origin['id'];
                    if (isset($origins[$canonical])) {
                        throw self::invalid($kind);
                    }
                    $origins[$canonical] = true;
                }
                $records[$id] = $assignments === null ? null : ['origin' => $origin, 'assignments' => $assignments];
            }
            $cursor = $info['nextCursor'];
            if ($cursor !== null) {
                if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 2048 || isset($cursors[$cursor]) || !$page['data']) {
                    throw self::invalid($kind);
                }
                $cursors[$cursor] = true;
            }
        } while ($cursor !== null);
        if (count($records) !== $total) {
            throw self::invalid($kind);
        }
        return $records;
    }

    private static function invalid(string $kind): \RuntimeException
    {
        return new \RuntimeException($kind === 'snapin'
            ? _('The host Snapin assignment export was incomplete or invalid.')
            : _('The host printer assignment export was incomplete or invalid.'), 502);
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

    /** Resolve and lock a canonical local host. */
    public static function lockHost(array $origin): array
    {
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

        return $row;
    }
}
