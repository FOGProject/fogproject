<?php
/**
 * Apply the source-owned Remote FOG export to this server.
 *
 * PHP version 7.4+
 *
 * @category Service
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

namespace FOG\Service;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Site;
use FOG\Router\V2PeerExport;

/** A bounded read followed by a single destination transaction. */
final class RemoteApply extends FOGBase
{
    const MISSING = 'No longer in the export of this server';
    const MAX_ROWS = 100000;
    const PAGE_SIZE = 100;

    /**
     * Read every collection before opening a destination write transaction.
     * The supplied reader uses the existing confirmed TLS pin and saved token.
     *
     * @return array Server ID and complete collections keyed by source ID.
     */
    public static function fetch(callable $read, string $expected = ''): array
    {
        $collections = [];
        $server = $expected;
        $bytes = 0;
        foreach (array_keys(V2PeerExport::KEYS) as $type) {
            $cursor = '';
            $rows = [];
            $total = null;
            $last = 0;
            $cursors = [];
            do {
                $path = '/api/v2' . V2PeerExport::pathOf($type) . '?limit=' . self::PAGE_SIZE
                    . ('' === $cursor ? '' : '&cursor=' . rawurlencode($cursor));
                $body = $read($path);
                $bytes += strlen($body);
                $page = json_decode($body, true);
                $id = $page['serverId'] ?? null;
                if ($bytes > 64 * 1024 * 1024 || !is_string($id) || !self::serverId($id)
                    || V2PeerExport::VERSION !== ($page['version'] ?? null)
                    || !is_array($page['data'] ?? null)
                    || !is_int($page['page']['total'] ?? null)
                    || $page['page']['total'] < 0 || $page['page']['total'] > self::MAX_ROWS
                    || count($page['data']) > self::PAGE_SIZE
                    || count($page['data']) !== ($page['page']['returned'] ?? null)
                    || !array_key_exists('nextCursor', $page['page'])
                ) {
                    throw self::invalid();
                }
                if ('' !== $server && $server !== $id) {
                    throw new \RuntimeException(_('The remote server ID changed. Apply stopped.'), 409);
                }
                $server = $id;
                $total = $total ?? $page['page']['total'];
                if ($total !== $page['page']['total']) {
                    throw self::invalid();
                }
                foreach ($page['data'] as $row) {
                    if (!is_array($row) || !is_int($row['id'] ?? null) || $row['id'] <= $last
                        || $row['id'] > 2147483647 || count($rows) >= $total
                    ) {
                        throw self::invalid();
                    }
                    $last = $row['id'];
                    $rows[$last] = self::validate($type, $row, $server);
                }
                $cursor = $page['page']['nextCursor'];
                if (null !== $cursor) {
                    if (!is_string($cursor) || '' === $cursor || strlen($cursor) > 2048
                        || isset($cursors[$cursor]) || !$page['data']
                    ) {
                        throw self::invalid();
                    }
                    $cursors[$cursor] = true;
                }
            } while (null !== $cursor);
            if ($total !== count($rows)) {
                throw self::invalid();
            }
            $collections[$type] = $rows;
        }
        return ['serverId' => $server, 'collections' => $collections];
    }

    private static function serverId(string $id): bool
    {
        return 1 === preg_match('/^[0-9a-f]{32}$/D', $id);
    }

    private static function invalid(): \RuntimeException
    {
        return new \RuntimeException(_('The source returned an invalid or incomplete export.'), 502);
    }

    private static function validate(string $type, array $row, string $server): array
    {
        if ('groupassociation' === $type) {
            if ($server !== ($row['ownerServerId'] ?? null)) {
                throw self::invalid();
            }
            $ends = [];
            foreach (['group', 'host'] as $end) {
                $ref = $row[$end] ?? [];
                if (!is_array($ref) || $end !== ($ref['type'] ?? null) || !is_int($ref['id'] ?? null)
                    || $ref['id'] < 1 || $ref['id'] > 2147483647 || !is_string($ref['serverId'] ?? null)
                    || !self::serverId($ref['serverId'])
                ) {
                    throw self::invalid();
                }
                $ends[$end] = ['serverId' => $ref['serverId'], 'type' => $end, 'id' => $ref['id']];
            }
            return $ends;
        }
        $out = [];
        foreach (array_keys(V2PeerExport::fields($type)) as $field) {
            $value = $row[$field] ?? null;
            if (in_array($field, V2PeerExport::INTEGER_FIELDS, true)) {
                $valid = is_int($value) && $value > 0 && $value <= 2147483647;
            } elseif (in_array($field, V2PeerExport::BOOLEAN_FIELDS, true)) {
                $valid = is_bool($value);
            } elseif (V2PeerExport::COLLECTED === $field) {
                $valid = array_key_exists($field, $row) && (null === $value
                    || (is_string($value) && 1 === preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $value)
                    && gmdate('Y-m-d\TH:i:s\Z', (int)strtotime($value)) === $value));
            } else {
                $valid = is_string($value);
            }
            if (!$valid) {
                throw self::invalid();
            }
            if ('id' !== $field) {
                $out[$field] = $value;
            }
        }
        if ('macaddressassociation' === $type) {
            $out['mac'] = strtolower($out['mac']);
            if (1 !== preg_match('/^(?:[0-9a-f]{2}:){5}[0-9a-f]{2}$/D', $out['mac'])
                || ($out['primary'] && $out['pending'])
            ) {
                throw self::invalid();
            }
        }
        return $out;
    }

    private static function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = self::$DB->link()->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function expected(int $remote): string
    {
        return (string)self::query('SELECT rapServerID FROM remoteApplyPeers WHERE rapRemoteID = ?', [$remote])
            ->fetchColumn();
    }

    /**
     * Apply validates authorization with the actual operation and rolls back
     * all changes when a write or destination site check is refused.
     *
     * @return array Counts and source IDs requiring operator review.
     */
    public static function apply(int $remote, array $snapshot, int $site, callable $lockPair): array
    {
        self::authorize('remoteserver', 'edit');
        if (NodeWrites::active()) {
            throw new \RuntimeException(_('Apply must run on the main server.'), 403);
        }
        return self::$DB->transaction(static function () use ($remote, $snapshot, $site, $lockPair) {
            $lockPair();
            $server = $snapshot['serverId'];
            $expected = self::expected($remote);
            if (('' !== $expected && $expected !== $server)
                || $server === (string)self::query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn()
            ) {
                throw new \RuntimeException(_('The remote server ID changed or belongs to this server.'), 409);
            }
            if ('' === $expected) {
                if (false !== self::query('SELECT rapRemoteID FROM remoteApplyPeers WHERE rapServerID = ?', [$server])->fetchColumn()) {
                    throw new \RuntimeException(_('This server ID already belongs to another pairing.'), 409);
                }
                self::query('INSERT INTO remoteApplyPeers (rapRemoteID, rapServerID) VALUES (?, ?)', [$remote, $server]);
            }
            $summary = ['created' => 0, 'updated' => 0, 'conflicts' => [], 'pending' => [], 'missing' => []];
            $data = $snapshot['collections'];
            $macs = [];
            $owners = [];
            foreach ($data['macaddressassociation'] as $id => $row) {
                if (isset($owners[$row['mac']])) {
                    throw self::invalid();
                }
                $owners[$row['mac']] = true;
                $macs[$row['hostId']][$id] = $row;
            }
            foreach (['group', 'host'] as $type) {
                foreach ($data[$type] as $id => $row) {
                    self::object($server, $type, $id, $row, $macs[$id] ?? [], $site, $summary);
                }
            }
            foreach ($data['inventory'] as $id => $row) {
                self::inventory($server, $id, $row, $summary);
            }
            foreach ($data['groupassociation'] as $id => $row) {
                self::membership($server, $id, $row, $summary);
            }
            self::markMissing($server, $data, $summary);
            return $summary;
        });
    }

    private static function authorize(string $type, string $action, int $id = 0): void
    {
        $permission = "$type.$action";
        if (Authorization::refuses($permission) || ($id > 0 && !Authorization::objectInScope($type, $id))) {
            throw new \RuntimeException(_('You do not have permission to apply these records.'), 403);
        }
        if ($id > 0 && in_array($type, ['host', 'group'], true)) {
            Site::assertCanManage('host' === $type ? Site::hostSiteIDs($id) : Site::groupSiteIDs($id), $permission);
        }
    }

    private static function binding(string $server, string $type, int $id): array
    {
        return self::query(
            'SELECT * FROM remoteApplyObjects WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ? FOR UPDATE',
            [$server, $type, $id]
        )->fetch(\PDO::FETCH_ASSOC) ?: [];
    }

    private static function record(string $server, string $type, int $id, ?int $local, array $seen, array $applied): void
    {
        $key = [$server, $type, $id];
        $values = [$local, json_encode($seen, JSON_THROW_ON_ERROR), json_encode($applied, JSON_THROW_ON_ERROR)];
        if (self::binding($server, $type, $id)) {
            self::query(
                'UPDATE remoteApplyObjects SET raoLocalID = ?, raoSeen = ?, raoApplied = ?, raoMissing = 0'
                . ' WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
                array_merge($values, $key)
            );
            return;
        }
        self::query(
            'INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)'
            . ' VALUES (?, ?, ?, ?, ?, ?)',
            array_merge($key, $values)
        );
    }

    /** @return array The values with no conflicting local edit, plus conflicts. */
    private static function values(array $remote, array $local, array $old): array
    {
        $seen = (array)json_decode($old['raoSeen'] ?? '[]', true);
        $applied = (array)json_decode($old['raoApplied'] ?? '[]', true);
        $next = $local;
        $conflicts = [];
        foreach ($remote as $key => $value) {
            if ($value === $local[$key]) {
                $applied[$key] = $value;
            } elseif (array_key_exists($key, $applied) && $applied[$key] === $local[$key]) {
                $next[$key] = $applied[$key] = $value;
            } elseif (!array_key_exists($key, $seen) || $seen[$key] !== $value || ($applied[$key] ?? null) !== $value) {
                $conflicts[] = $key;
            }
        }
        return [$next, $applied, $conflicts];
    }

    private static function conflict(array &$summary, string $type, int $id, array $fields): void
    {
        if ($fields) {
            $summary['conflicts'][] = ['type' => $type, 'id' => $id, 'fields' => $fields];
        }
    }

    private static function object(string $server, string $type, int $id, array $row, array $macs, int $site, array &$summary): void
    {
        $old = self::binding($server, $type, $id);
        $local = (int)($old['raoLocalID'] ?? 0);
        $host = 'host' === $type;
        $table = $host ? 'hosts' : 'groups';
        $current = $local ? self::query(
            "SELECT `${type}Name` AS name, `${type}ExportOrigin` AS origin FROM `$table` WHERE `${type}ID` = ? FOR UPDATE",
            [$local]
        )->fetch(\PDO::FETCH_ASSOC) : null;
        if ($local && (!$current || 'imported' !== $current['origin'])) {
            self::conflict($summary, $type, $id, ['binding']);
            return;
        }
        self::authorize($type, $local ? 'edit' : 'create', $local);
        $duplicate = self::query(
            "SELECT `${type}ID` FROM `$table` WHERE `${type}Name` = ? AND `${type}ID` <> ?",
            [$row['name'], $local]
        )->fetchColumn();
        $primary = array_filter($macs, static fn(array $mac): bool => $mac['primary']);
        if ($duplicate !== false || ($host && count($primary) > 1)
            || (!$local && $host && (count($primary) !== 1 || reset($primary)['pending']))
        ) {
            self::conflict($summary, $type, $id, [$duplicate !== false ? 'name' : 'primary']);
            return;
        }
        if ($host) {
            foreach ($macs as $mac) {
                if (false !== self::query('SELECT hmID FROM hostMAC WHERE hmMAC = ? AND hmHostID <> ?', [
                    $mac['mac'], $local,
                ])->fetchColumn()) {
                    self::conflict($summary, $type, $id, ['mac']);
                    return;
                }
            }
        }
        if (!$local) {
            if ($site > 0) {
                Site::assertCanManage([$site], "$type.create");
                if (!(new Site($site))->isValid()) {
                    throw new \RuntimeException(_('The selected site no longer exists.'), 400);
                }
            } elseif (SiteScope::sitesInUse() && !Authorization::isUnrestricted()) {
                throw new \RuntimeException(_('Choose a destination site that you can manage.'), 403);
            }
            $item = $host ? new Host() : new Group();
            $item->set('name', $row['name'])->markImportedOrigin(true);
            if ($host) {
                $item->addPriMAC(reset($primary)['mac']);
            }
            if (!$item->save()) {
                throw new \RuntimeException(_('The imported record could not be saved.'));
            }
            $local = (int)$item->get('id');
            if ($site > 0) {
                Site::addNewMember($type, $local, $site);
            }
            ++$summary['created'];
            $applied = $row;
        } else {
            [$next, $applied, $conflicts] = self::values($row, ['name' => $current['name']], $old);
            self::conflict($summary, $type, $id, $conflicts);
            if ($next['name'] !== $current['name']) {
                $item = $host ? new Host($local) : new Group($local);
                if (!$item->set('name', $next['name'])->save()) {
                    throw new \RuntimeException(_('The imported record could not be saved.'));
                }
                ++$summary['updated'];
            }
        }
        self::record($server, $type, $id, $local, $row, $applied);
        if ($host && $macs) {
            self::macs($server, $local, $macs, !$current, $summary);
        }
    }

    private static function macs(string $server, int $host, array $rows, bool $new, array &$summary): void
    {
        $changes = [];
        $current = self::query(
            'SELECT hmID, hmMAC, hmPrimary, hmPending FROM hostMAC WHERE hmHostID = ? FOR UPDATE', [$host]
        )->fetchAll(\PDO::FETCH_UNIQUE | \PDO::FETCH_ASSOC);
        $primary = array_map(static fn(array $row): bool => (bool)$row['hmPrimary'], $current);
        foreach ($rows as $id => $row) {
            unset($row['hostId']);
            $old = self::binding($server, 'macaddressassociation', $id);
            $local = (int)($old['raoLocalID'] ?? 0);
            $match = array_search($row['mac'], array_map(static fn(array $item): string => strtolower($item['hmMAC']), $current), true);
            if (($local && (!isset($current[$local]) || (false !== $match && (int)$match !== $local)))
                || (!$local && false !== $match && !$new)
            ) {
                self::conflict($summary, 'macaddressassociation', $id, ['mac']);
                return;
            }
            $local = $local ?: (int)$match;
            $before = $local ? [
                'mac' => strtolower($current[$local]['hmMAC']),
                'primary' => (bool)$current[$local]['hmPrimary'],
                'pending' => (bool)$current[$local]['hmPending'],
            ] : [];
            [$next, $applied, $conflicts] = $local && !$new
                ? self::values($row, $before, $old) : [$row, $row, []];
            self::conflict($summary, 'macaddressassociation', $id, $conflicts);
            $primary[$local ?: -$id] = $next['primary'];
            $changes[$id] = [$local, $row, $before, $next, $applied];
        }
        if (count(array_filter($primary)) !== 1) {
            self::conflict($summary, 'host', $host, ['primary']);
            return;
        }
        foreach ($changes as $id => [$local, $row, $before, $next, $applied]) {
            $params = [$next['mac'], (int)$next['primary'], (int)$next['pending']];
            if (!$local) {
                self::query('INSERT INTO hostMAC (hmMAC,hmPrimary,hmPending,hmHostID) VALUES (?, ?, ?, ?)',
                    array_merge($params, [$host]));
                $local = (int)self::$DB->link()->lastInsertId();
                ++$summary['created'];
            } elseif ($before !== $next) {
                self::query('UPDATE hostMAC SET hmMAC = ?, hmPrimary = ?, hmPending = ? WHERE hmID = ?',
                    array_merge($params, [$local]));
                ++$summary['updated'];
            }
            self::record($server, 'macaddressassociation', $id, $local, $row, $applied);
        }
    }

    private static function inventory(string $server, int $id, array $row, array &$summary): void
    {
        $host = self::endpoint($server, 'host', $row['hostId']);
        if (!$host || null === $row[V2PeerExport::COLLECTED]) {
            return;
        }
        self::authorize('host', 'edit', $host);
        $stamp = gmdate('Y-m-d H:i:s', (int)strtotime($row[V2PeerExport::COLLECTED]));
        $current = self::query('SELECT * FROM inventory WHERE iHostID = ? FOR UPDATE', [$host])
            ->fetch(\PDO::FETCH_ASSOC) ?: [];
        $local = (int)($current['iID'] ?? 0);
        if ($current && null !== $current['iObservedAt'] && $stamp <= $current['iObservedAt']) {
            // Seeing an older or equal observation still clears a previous visibility mark.
            if (self::binding($server, 'inventory', $id)) {
                self::query("UPDATE remoteApplyObjects SET raoMissing = 0 WHERE raoServerID = ? AND raoType = 'inventory' AND raoSourceID = ?", [$server, $id]);
            }
            return;
        }
        $columns = array_diff_key(V2PeerExport::fields('inventory'), array_flip(['id', 'hostId', 'other1', 'other2']));
        $incoming = array_intersect_key($row, $columns);
        $incoming[V2PeerExport::COLLECTED] = $stamp;
        $old = self::binding($server, 'inventory', $id);
        $applied = $incoming;
        if ($current && $old) {
            $localValues = [];
            foreach ($columns as $field => $column) {
                $localValues[$field] = $current[$column];
            }
            [$incoming, $applied, $conflicts] = self::values($incoming, $localValues, $old);
            self::conflict($summary, 'inventory', $id, $conflicts);
            if ($conflicts) {
                return;
            }
        }
        $sets = [];
        $params = [];
        foreach ($incoming as $field => $value) {
            $sets[] = '`' . $columns[$field] . '` = ?';
            $params[] = $value;
        }
        if ($local) {
            self::query('UPDATE inventory SET ' . implode(', ', $sets) . ' WHERE iID = ?', array_merge($params, [$local]));
            ++$summary['updated'];
        } else {
            self::query('INSERT INTO inventory SET ' . implode(', ', $sets) . ', iHostID = ?', array_merge($params, [$host]));
            $local = (int)self::$DB->link()->lastInsertId();
            ++$summary['created'];
        }
        self::record($server, 'inventory', $id, $local, $row, $applied);
    }

    private static function endpoint(string $server, string $type, int $id): int
    {
        $localOrigin = (string)self::query('SELECT peiServerID FROM peerExportIdentity WHERE peiSlot = 1')->fetchColumn();
        $local = $server === $localOrigin ? $id : (int)(self::binding($server, $type, $id)['raoLocalID'] ?? 0);
        if (!$local) {
            return 0;
        }
        $table = 'host' === $type ? 'hosts' : 'groups';
        $origin = self::query("SELECT `${type}ExportOrigin` FROM `$table` WHERE `${type}ID` = ? FOR UPDATE", [$local])
            ->fetchColumn();
        return ($server === $localOrigin ? 'local' : 'imported') === $origin ? $local : 0;
    }

    private static function membership(string $server, int $id, array $row, array &$summary): void
    {
        $group = self::endpoint($row['group']['serverId'], 'group', $row['group']['id']);
        $host = self::endpoint($row['host']['serverId'], 'host', $row['host']['id']);
        $old = self::binding($server, 'groupassociation', $id);
        if ($group) {
            self::authorize('group', 'edit', $group);
        }
        if ($host) {
            self::authorize('host', 'view', $host);
        }
        $local = (int)($old['raoLocalID'] ?? 0);
        if (!$group || !$host) {
            self::record($server, 'groupassociation', $id, $local ?: null, $row, []);
            $summary['pending'][] = ['type' => 'groupassociation', 'id' => $id];
            return;
        }
        $existing = (int)self::query('SELECT gmID FROM groupMembers WHERE gmGroupID = ? AND gmHostID = ? FOR UPDATE',
            [$group, $host])->fetchColumn();
        if ($local && $existing !== $local) {
            self::conflict($summary, 'groupassociation', $id, ['binding']);
            return;
        }
        if ($existing && !$local) {
            return; // Local or another peer's link remains theirs.
        }
        if (!$local) {
            self::query('INSERT INTO groupMembers (gmGroupID,gmHostID) VALUES (?, ?)', [$group, $host]);
            $local = (int)self::$DB->link()->lastInsertId();
            ++$summary['created'];
        }
        self::record($server, 'groupassociation', $id, $local, $row, $row);
    }

    private static function markMissing(string $server, array $data, array &$summary): void
    {
        $bindings = self::query('SELECT raoType,raoSourceID,raoLocalID FROM remoteApplyObjects WHERE raoServerID = ?',
            [$server])->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($bindings as $old) {
            $type = $old['raoType'];
            $id = (int)$old['raoSourceID'];
            $missing = !isset($data[$type][$id]);
            if ($missing) {
                $local = (int)$old['raoLocalID'];
                if ($local) {
                    if (in_array($type, ['group', 'host'], true)) {
                        self::authorize($type, 'edit', $local);
                    } elseif ('groupassociation' === $type) {
                        $edge = self::query('SELECT gmGroupID,gmHostID FROM groupMembers WHERE gmID = ?', [$local])
                            ->fetch(\PDO::FETCH_ASSOC);
                        if ($edge) {
                            self::authorize('group', 'edit', (int)$edge['gmGroupID']);
                            self::authorize('host', 'view', (int)$edge['gmHostID']);
                        }
                    } else {
                        $query = 'inventory' === $type
                            ? 'SELECT iHostID FROM inventory WHERE iID = ?'
                            : 'SELECT hmHostID FROM hostMAC WHERE hmID = ?';
                        $host = (int)self::query($query, [$local])->fetchColumn();
                        if ($host) {
                            self::authorize('host', 'edit', $host);
                        }
                    }
                }
                $summary['missing'][] = ['type' => $type, 'id' => $id];
            }
            self::query('UPDATE remoteApplyObjects SET raoMissing = ? WHERE raoServerID = ? AND raoType = ? AND raoSourceID = ?',
                [(int)$missing, $server, $type, $id]);
        }
    }
}
