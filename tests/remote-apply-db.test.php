<?php
/**
 * Manual Remote FOG apply on a scratch database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

use FOG\Router\V2PeerExport;
use FOG\Service\RemoteApply;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote apply: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/api-write-safety-db.php';
FogTestHarness::boot('remote-apply-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$t = new FogChecks();
$local = str_repeat('a', 32);
$source = str_repeat('b', 32);
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1, ?)')->execute([$local]);
$user = new \FOG\Items\User(1);
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$permissions = static function (array $perms): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
};
$permissions(['*']);
$pdo->exec("INSERT INTO hosts (hostName,hostExportOrigin) VALUES ('already-here','local')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (1,'02:00:00:00:10:01',1)");
$pdo->exec("INSERT INTO `groups` (groupName,groupExportOrigin) VALUES ('local-group','local')");
$pdo->exec('INSERT INTO groupMembers (gmHostID,gmGroupID) VALUES (1,1)');
$inventory = array_fill_keys(array_keys(V2PeerExport::fields('inventory')), '');
$wire = [
    V2PeerExport::pathOf('host') => [['id' => 11, 'name' => 'source-host'], ['id' => 12, 'name' => 'already-here']],
    V2PeerExport::pathOf('group') => [['id' => 21, 'name' => 'source-group']],
    V2PeerExport::pathOf('macaddressassociation') => [
        ['id' => 31, 'hostId' => 11, 'mac' => '02:00:00:00:10:02', 'primary' => true, 'pending' => false],
        ['id' => 32, 'hostId' => 11, 'mac' => '02:00:00:00:10:03', 'primary' => false, 'pending' => true],
        ['id' => 33, 'hostId' => 12, 'mac' => '02:00:00:00:10:04', 'primary' => true, 'pending' => false],
    ],
    V2PeerExport::pathOf('inventory') => [[
        'id' => 41, 'hostId' => 11, 'sysSerial' => 'serial-1', 'collectedAt' => '2026-03-01T10:00:00Z',
    ] + $inventory],
    V2PeerExport::pathOf('groupassociation') => [
        ['id' => 51, 'ownerServerId' => $source, 'group' => ['serverId' => $source, 'type' => 'group', 'id' => 21],
            'host' => ['serverId' => $source, 'type' => 'host', 'id' => 11]],
        ['id' => 52, 'ownerServerId' => $source, 'group' => ['serverId' => $source, 'type' => 'group', 'id' => 21],
            'host' => ['serverId' => $source, 'type' => 'host', 'id' => 12]],
    ],
];
$read = static function (string $path) use (&$wire, $source): string {
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $rows = $wire[$collection];
    return (string)json_encode(['version' => 1, 'serverId' => $source, 'data' => $rows,
        'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]);
};
$pin = 'pin-1';
$lock = static function () use (&$pin): string {
    return $pin;
};
$apply = static function () use ($read, $lock): array {
    $snapshot = RemoteApply::fetch($read, RemoteApply::expected(3));
    return RemoteApply::apply(3, $snapshot, 0, $lock);
};
$first = $apply();
$id = (int)$pdo->query("SELECT hostID FROM hosts WHERE hostName='source-host' AND hostExportOrigin='imported'")->fetchColumn();
$t->check('initial apply binds hosts and groups, keeps conflicts unbound, and defers unresolved memberships',
    $id > 1 && count($first['conflicts']) === 1 && count($first['pending']) === 1
    && $source === RemoteApply::expected(3) && 2 === (int)$pdo->query('SELECT COUNT(*) FROM groupMembers')->fetchColumn());
$t->check('approved and pending MACs and the original inventory time are stored',
    ['0', '1'] === array_map('strval', $pdo->query("SELECT hmPending FROM hostMAC WHERE hmHostID=$id ORDER BY hmID")->fetchAll(\PDO::FETCH_COLUMN))
    && '2026-03-01 10:00:00' === $pdo->query("SELECT iObservedAt FROM inventory WHERE iHostID=$id")->fetchColumn());
$again = $apply();
$t->check('repeat apply does not make duplicates or update unchanged records', 0 === $again['created'] && 0 === $again['updated']);
$wire[V2PeerExport::pathOf('host')][0]['name'] = 'source-renamed';
$apply();
$t->check('rename preserves the local host ID and membership', $id === (int)$pdo->query(
    "SELECT h.hostID FROM hosts h JOIN groupMembers g ON g.gmHostID=h.hostID WHERE h.hostName='source-renamed'"
)->fetchColumn());
$pdo->exec("UPDATE hosts SET hostName='local-edit' WHERE hostID=$id");
$wire[V2PeerExport::pathOf('host')][0]['name'] = 'remote-edit';
$conflict = $apply();
$t->check('a concurrent local edit wins and goes to review',
    'local-edit' === $pdo->query("SELECT hostName FROM hosts WHERE hostID=$id")->fetchColumn()
    && in_array(['type' => 'host', 'id' => 11, 'fields' => ['name']], $conflict['conflicts'], true));
$permissions(['remoteserver.edit', 'group.edit']);
$wire[V2PeerExport::pathOf('group')][0]['name'] = 'should-roll-back';
try {
    $apply();
    $t->check('a later permission refusal rolls back the group update', false);
} catch (\RuntimeException $e) {
    $t->check('a later permission refusal rolls back the group update',
        $e->getCode() === 403 && 'source-group' === $pdo->query("SELECT groupName FROM `groups` WHERE groupID > 1")->fetchColumn());
}
$permissions(['*']);
unset($wire[V2PeerExport::pathOf('group')][0]);
$missing = $apply();
$t->check('a complete changed scope marks the group without removing the row or its link',
    in_array(['type' => 'group', 'id' => 21], $missing['missing'], true)
    && 2 === (int)$pdo->query('SELECT COUNT(*) FROM groupMembers')->fetchColumn());
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(20,'Site B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
\FOG\Auth\SiteScope::forgetCaches();
$permissions(['remoteserver.edit', 'group.create']);
$newPeer = str_repeat('c', 32);
try {
    RemoteApply::apply(4, ['serverId' => $newPeer, 'collections' => [
        'host' => [], 'group' => [91 => ['name' => 'not-in-site']], 'inventory' => [],
        'macaddressassociation' => [], 'groupassociation' => [],
    ]], 20, $lock);
    $t->check('a refused site leaves both the object and the pairing unbound', false);
} catch (\Exception $e) {
    $t->check('a refused site leaves both the object and the pairing unbound',
        403 === (int)$e->getCode() && '' === RemoteApply::expected(4) && false === $pdo->query(
            "SELECT groupID FROM `groups` WHERE groupName='not-in-site'"
        )->fetchColumn());
}
// ---------------------------------------------------------------------------
// One source for each case below. The pages come from $rows, $limit records at a time.
// ---------------------------------------------------------------------------
$empty = array_fill_keys(array_keys(V2PeerExport::KEYS), []);
$reader = static function (string $source, array $rows, int $limit = 100): callable {
    return static function (string $path) use ($source, $rows, $limit): string {
        [$collection, $query] = explode('?', substr($path, strlen('/api/v2')), 2);
        parse_str($query, $args);
        foreach ($rows as &$sorted) {
            usort($sorted, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        }
        unset($sorted);
        foreach (array_keys($rows) as $type) {
            if (V2PeerExport::pathOf($type) === $collection) {
                $from = (int)($args['cursor'] ?? 0);
                $page = array_slice($rows[$type], $from, $limit);
                $next = $from + $limit < count($rows[$type]) ? (string)($from + $limit) : null;
                return (string)json_encode(['version' => 1, 'serverId' => $source, 'data' => $page,
                    'page' => ['returned' => count($page), 'total' => count($rows[$type]), 'nextCursor' => $next]]);
            }
        }
        throw new \RuntimeException('unknown path');
    };
};
$pull = static function (int $pairing, string $source, array $rows, int $site = 0, int $limit = 100, string $confirm = '') use ($reader, $lock): array {
    return RemoteApply::apply(
        $pairing,
        RemoteApply::fetch($reader($source, $rows, $limit), RemoteApply::expected($pairing)),
        $site,
        $lock,
        $confirm
    );
};
$refusal = static function (callable $work): int {
    try {
        $work();
        return 0;
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
};
$one = static function (string $sql) use ($pdo) {
    $value = $pdo->query($sql)->fetchColumn();
    return false === $value ? false : (string)$value;
};
$edge = static function (int $id, string $owner, array $group, array $host): array {
    return ['id' => $id, 'ownerServerId' => $owner,
        'group' => ['serverId' => $group[0], 'type' => 'group', 'id' => $group[1]],
        'host' => ['serverId' => $host[0], 'type' => 'host', 'id' => $host[1]]];
};
$mac = static function (int $id, int $host, string $mac, bool $primary = true): array {
    return ['id' => $id, 'hostId' => $host, 'mac' => $mac, 'primary' => $primary, 'pending' => false];
};
$as = static function (array $perms) use ($permissions): void {
    \FOG\Auth\SiteScope::forgetCaches();
    $permissions($perms);
};
$as(['*']);

// A name that only looks different: save() trims it, so it would land on the local record.
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostDesc,hostExportOrigin) VALUES (501,'pc1','mine','local')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (501,'02:00:00:00:20:01',1)");
$pdo->exec("INSERT INTO `groups` (groupID,groupName,groupDesc,groupExportOrigin) VALUES (601,'lab','mine','local')");
$names = str_repeat('d', 32);
$before = [$pdo->query('SELECT * FROM hosts')->fetchAll(), $pdo->query('SELECT * FROM `groups`')->fetchAll()];
$report = $pull(10, $names, [
    'host' => [['id' => 1, 'name' => "pc1\n"], ['id' => 2, 'name' => 'pc1']],
    'group' => [['id' => 3, 'name' => ' lab'], ['id' => 4, 'name' => 'lab'], ['id' => 5, 'name' => '']],
    'macaddressassociation' => [$mac(6, 1, '02:00:00:00:20:02'), $mac(7, 2, '02:00:00:00:20:03')],
] + $empty);
$t->check('a name with outer whitespace, and a taken name, leave the local host and group as they are',
    $before === [$pdo->query('SELECT * FROM hosts')->fetchAll(), $pdo->query('SELECT * FROM `groups`')->fetchAll()]
    && 5 === count($report['conflicts']) && 0 === $report['created']);

// Record by record: a bad one is named, and the others are applied.
$strict = str_repeat('e', 32);
$rows = [
    'host' => [['id' => 1, 'name' => 'good'], ['id' => 2, 'name' => 'sixteen-letters-'], ['id' => 3, 'name' => 'has space'],
        ['id' => 4, 'name' => 'mac-bad'], ['id' => 5, 'name' => 'time-bad']],
    'group' => [['id' => 1, 'name' => str_repeat('g', 51)], ['id' => 2, 'name' => "lab \u{1F600}"], ['id' => 3, 'name' => 'Büro'],
        ['id' => 4, 'name' => 7]],
    'macaddressassociation' => [$mac(1, 1, '02:00:00:00:30:01'), $mac(2, 4, 'no-mac'), $mac(3, 5, '02:00:00:00:30:03'),
        $mac(4, 1, '02:00:00:00:30:01', false)],
    'inventory' => [
        ['id' => 1, 'hostId' => 1, 'sysSerial' => str_repeat('s', 251), 'collectedAt' => '2026-03-01T10:00:00Z'] + $inventory,
        ['id' => 2, 'hostId' => 5, 'collectedAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 90000)] + $inventory,
        ['id' => 3, 'hostId' => 1, 'collectedAt' => '2026-02-30T10:00:00Z'] + $inventory,
    ],
    'groupassociation' => [['group' => 'x'] + $edge(1, $strict, [$strict, 3], [$strict, 1])],
];
$report = $pull(11, $strict, $rows);
$fields = [];
foreach ($report['conflicts'] as $item) {
    $fields[$item['type']][$item['id']] = $item['fields'];
}
$t->check('each bad record is a conflict with its field: ' . json_encode($fields), [
    'group' => [1 => ['name'], 2 => ['name'], 4 => ['name']],
    'host' => [2 => ['name'], 3 => ['name'], 4 => ['primary']],
    'macaddressassociation' => [2 => ['mac'], 4 => ['mac']],
    'inventory' => [1 => ['sysSerial'], 2 => ['collectedAt'], 3 => ['collectedAt']],
    'groupassociation' => [1 => ['group']],
] == $fields);
$t->check('and the good records of the same export are applied',
    'imported' === $one("SELECT hostExportOrigin FROM hosts WHERE hostName='good'")
    && 'imported' === $one("SELECT groupExportOrigin FROM `groups` WHERE groupName='Büro'")
    && 'imported' === $one("SELECT hostExportOrigin FROM hosts WHERE hostName='time-bad'")
    && false === $one("SELECT hostID FROM hosts WHERE hostName='mac-bad'"));
$rows['host'][0]['name'] = 'not good';
$report = $pull(11, $strict, $rows);
$t->check('a bound record that turns bad is still in the export', [] === $report['missing']
    && false !== $one("SELECT hostID FROM hosts WHERE hostName='good'"));
$t->check('a membership of another owner stops everything', 502 === $refusal(static function () use ($pull, $strict, $edge, $empty): void {
    $pull(11, $strict, ['groupassociation' => [$edge(1, str_repeat('9', 32), [$strict, 1], [$strict, 1])]] + $empty);
}));

// A source speaks for its own objects only.
$edges = str_repeat('f', 32);
$third = str_repeat('8', 32);
$pull(12, $third, ['host' => [['id' => 1, 'name' => 'third-host']], 'group' => [['id' => 2, 'name' => 'third-group']],
    'macaddressassociation' => [$mac(1, 1, '02:00:00:00:40:01')]] + $empty);
$rows = [
    'host' => [['id' => 1, 'name' => 'edge-host']], 'group' => [['id' => 2, 'name' => 'edge-group']],
    'macaddressassociation' => [$mac(1, 1, '02:00:00:00:40:02')],
    'groupassociation' => [$edge(1, $edges, [$local, 601], [$local, 501]), $edge(2, $edges, [$third, 2], [$third, 1]),
        $edge(3, $edges, [$edges, 2], [$local, 501]), $edge(4, $edges, [$edges, 2], [$edges, 1]),
        $edge(5, $edges, [$edges, 2], [$edges, 7])],
] + $empty;
$links = $one('SELECT COUNT(*) FROM groupMembers');
$heard = [];
$hooks = new \FOG\Base\HookManager();
$hooks->register('ASSOCIATION_UPDATED', static function ($args) use (&$heard): void {
    $heard[] = [$args['association'], $args['owner']->get('name'), count($args['added'])];
});
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
FogTestHarness::setStatic('Audit', '_current', null);
\FOG\Audit\Audit::record(['type' => 'test.gate', 'subjectType' => 'remoteserver', 'subjectID' => 13]);
$report = $pull(13, $edges, $rows);
$t->check('only the edge between two objects of the source is applied',
    (int)$links + 1 === (int)$one('SELECT COUNT(*) FROM groupMembers')
    && false === $one('SELECT gmID FROM groupMembers WHERE gmGroupID=601 OR gmHostID=501')
    && [1, 2, 3, 5] === array_column($report['pending'], 'id'));
$t->check('a pending edge shows both references', in_array([
    'type' => 'groupassociation', 'id' => 1,
    'group' => ['serverId' => $local, 'type' => 'group', 'id' => 601],
    'host' => ['serverId' => $local, 'type' => 'host', 'id' => 501],
], $report['pending'], true));
$t->check('a new member goes through the group save, with its event: ' . json_encode($heard),
    [['GroupAssociation', 'edge-group', 1]] === $heard);
$rows['host'][] = ['id' => 7, 'name' => 'edge-late'];
$rows['macaddressassociation'][] = $mac(7, 7, '02:00:00:00:40:07');
$report = $pull(13, $edges, $rows);
$t->check('a pending edge is applied when its host arrives', [1, 2, 3] === array_column($report['pending'], 'id')
    && '1' === $one("SELECT COUNT(*) FROM groupMembers JOIN hosts ON hostID=gmHostID WHERE hostName='edge-late'"));

// MAC changes after the first apply.
$rows['macaddressassociation'] = [$mac(1, 1, '02:00:00:00:40:12', false), $mac(2, 1, '02:00:00:00:40:03'),
    $mac(7, 7, '02:00:00:00:40:07')];
$pdo->exec('DELETE FROM auditChange');
$pull(13, $edges, $rows);
$t->check('a changed MAC and a new primary MAC are applied', [['02:00:00:00:40:12', '0'], ['02:00:00:00:40:03', '1']] === array_map(
    static function (array $row): array {
        return array_map('strval', $row);
    },
    $pdo->query("SELECT hmMAC,hmPrimary FROM hostMAC JOIN hosts ON hostID=hmHostID WHERE hostName='edge-host' ORDER BY hmID")
        ->fetchAll(\PDO::FETCH_NUM)
));
$t->check('and the audit log has them',
    2 <= (int)$one("SELECT COUNT(*) FROM auditChange WHERE acField='mac'"));
$rows['macaddressassociation'][1]['primary'] = false;
$report = $pull(13, $edges, $rows);
$t->check('a conflict on the primary MAC names the host ID of the source',
    in_array(['type' => 'host', 'id' => 1, 'fields' => ['primary']], $report['conflicts'], true));
$rows['macaddressassociation'][1]['primary'] = true;

// Inventory: a newer report applies whole, also after a report of this server.
$hostID = (int)$one("SELECT hostID FROM hosts WHERE hostName='edge-host'");
$sent = static function (string $time, string $serial) use ($inventory): array {
    return [['id' => 9, 'hostId' => 1, 'sysSerial' => $serial, 'collectedAt' => $time] + $inventory];
};
$stored = static function () use ($pdo, $hostID): array {
    return $pdo->query("SELECT iSysserial,iObservedAt FROM inventory WHERE iHostID=$hostID")->fetch(\PDO::FETCH_NUM);
};
$pull(13, $edges, ['inventory' => $sent('2026-03-01T10:00:00Z', 'one')] + $rows);
$report = $pull(13, $edges, ['inventory' => $sent('2026-03-02T10:00:00Z', 'two')] + $rows);
$t->check('a second report of the source is applied', ['two', '2026-03-02 10:00:00'] === $stored() && [] === $report['conflicts']);
$pdo->exec("UPDATE inventory SET iSysserial='here', iObservedAt='2026-03-03 10:00:00' WHERE iHostID=$hostID");
$pull(13, $edges, ['inventory' => $sent('2026-03-02T12:00:00Z', 'old')] + $rows);
$t->check('an older report does not replace a newer local one', ['here', '2026-03-03 10:00:00'] === $stored());
$report = $pull(13, $edges, ['inventory' => $sent('2026-03-04T10:00:00Z', 'four')] + $rows);
$t->check('a newer report applies whole after a local report',
    ['four', '2026-03-04 10:00:00'] === $stored() && [] === $report['conflicts']);
$report = $pull(13, $edges, ['inventory' => $sent('2026-03-05T10:00:00Z', 'five')] + $rows);
$t->check('and so does the next one', ['five', '2026-03-05 10:00:00'] === $stored() && [] === $report['conflicts']);
$pdo->exec("UPDATE inventory SET iSysserial='typed' WHERE iHostID=$hostID");
$report = $pull(13, $edges, ['inventory' => $sent('2026-03-06T10:00:00Z', 'six')] + $rows);
$t->check('a field that a person set stays, and is the one conflict', 'typed' === $stored()[0]
    && [['type' => 'inventory', 'id' => 9, 'fields' => ['sysSerial']]] === $report['conflicts']);

// The read itself.
$paged = str_repeat('7', 32);
$rows = $empty;
for ($i = 1; $i <= 5; $i++) {
    $rows['host'][] = ['id' => $i, 'name' => "paged-$i"];
    $rows['macaddressassociation'][] = $mac($i, $i, "02:00:00:00:50:0$i");
}
$pull(14, $paged, $rows, 0, 2);
$t->check('an export of more than one page is read whole', '5' === $one("SELECT COUNT(*) FROM hosts WHERE hostName LIKE 'paged-%'"));
unset($rows['host'][4], $rows['macaddressassociation'][4]);
$marks = "SELECT COUNT(*) FROM remoteApplyObjects WHERE raoServerID='$paged' AND raoMissing=1";
$cut = $reader($paged, $rows, 2);
$code = $refusal(static function () use ($cut, $paged, $lock): void {
    $snapshot = RemoteApply::fetch(static function (string $path) use ($cut): string {
        if (false !== strpos($path, 'cursor=2')) {
            throw new \RuntimeException('cut', 599);
        }
        return $cut($path);
    }, $paged);
    RemoteApply::apply(14, $snapshot, 0, $lock);
});
$t->check('a read that stops half way marks nothing', 599 === $code && '0' === $one($marks));
$pull(14, $paged, $rows, 0, 2);
$t->check('and a complete read does', '2' === $one($marks));
$t->check('a read past its deadline stops before a write', 504 === $refusal(static function () use ($reader, $paged, $rows): void {
    RemoteApply::fetch($reader($paged, $rows), $paged, 0);
}));
$t->check('a second pairing to one server is refused', 409 === $refusal(static function () use ($pull, $paged, $rows): void {
    $pull(15, $paged, $rows);
}) && '' === RemoteApply::expected(15));

// Sites, by the rule of Pull group. User 1 is in site 10. Site 30 is the catch-all.
$all = ['remoteserver.edit', 'host.create', 'host.edit', 'host.view', 'group.create', 'group.edit'];
$pdo->exec("INSERT INTO sites (siteID,siteName,siteCatchAll) VALUES (30,'Everything',1)");
$siteOf = static function (string $name) use ($one) {
    return $one("SELECT shmSiteID FROM siteHostMembers JOIN hosts ON hostID=shmHostID WHERE hostName='$name'");
};
$new = static function (string $name, int $n) use ($empty, $mac): array {
    return ['host' => [['id' => $n, 'name' => $name]], 'macaddressassociation' => [$mac($n, $n, "02:00:00:00:60:0$n")]] + $empty;
};
$scoped = str_repeat('6', 32);
$as($all);
$pull(16, $scoped, $new('one-site', 1));
$t->check('a user with one site needs no choice: the record goes to that site', '10' === $siteOf('one-site'));
$both = $new('one-site', 1);
$both['host'][0]['name'] = 'one-renamed';
$pull(16, $scoped, $both);
$t->check('and that user can update it', '10' === $siteOf('one-renamed'));
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (20,1)');
$as($all);
$both['host'][] = ['id' => 2, 'name' => 'two-sites'];
$both['macaddressassociation'][] = $mac(2, 2, '02:00:00:00:60:02');
$t->check('a user with several sites must choose one', 403 === $refusal(static function () use ($pull, $scoped, $both): void {
    $pull(16, $scoped, $both);
}) && false === $one("SELECT hostID FROM hosts WHERE hostName='two-sites'"));
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (20,1)');
$as($all);
$t->check('a site of someone else is refused', 403 === $refusal(static function () use ($pull, $new): void {
    $pull(17, str_repeat('5', 32), $new('refused', 3), 10);
}) && '' === RemoteApply::expected(17));
$t->check('an existing object outside the sites of the caller is refused', 403 === $refusal(static function () use ($pull, $scoped, $new): void {
    $pull(16, $scoped, $new('one-again', 1));
}));
$report = $pull(16, $scoped, $empty);
$t->check('a missing object outside the sites of the caller does not stop the apply and is not reported',
    [] === $report['missing'] && '0' === $one("SELECT SUM(raoMissing) FROM remoteApplyObjects WHERE raoServerID='$scoped'"));
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (30,1)');
$as($all);
$both['host'][0]['name'] = 'catch-all-edit';
$pull(16, $scoped, $both);
$t->check('a user of the catch-all site creates without a site and updates a host of any site',
    false === $siteOf('two-sites') && false !== $one("SELECT hostID FROM hosts WHERE hostName='two-sites'")
    && '10' === $siteOf('catch-all-edit'));
$as(['*']);

// An object that was deleted and added again at the source has a new ID.
$fieldsOf = static function (array $report): array {
    return array_map(static function (array $item): array {
        return [$item['type'], $item['id'], $item['fields']];
    }, $report['conflicts']);
};
$re = str_repeat('4', 32);
$boundTo = static function (string $type, int $id) use ($one, $re) {
    return $one("SELECT raoLocalID FROM remoteApplyObjects WHERE raoServerID='$re' AND raoType='$type' AND raoSourceID=$id");
};
$report1 = static function (int $id, int $day, string $serial) use ($inventory): array {
    return ['id' => $id, 'hostId' => 1, 'sysSerial' => $serial, 'collectedAt' => "2026-04-0{$day}T10:00:00Z"] + $inventory;
};
$rows = [
    'host' => [['id' => 1, 'name' => 're-host']], 'group' => [['id' => 2, 'name' => 're-group']],
    'macaddressassociation' => [$mac(3, 1, '02:00:00:00:70:01'), $mac(4, 1, '02:00:00:00:70:02', false),
        $mac(5, 1, '02:00:00:00:70:03', false)],
    'inventory' => [$report1(5, 1, 'a')], 'groupassociation' => [$edge(6, $re, [$re, 2], [$re, 1])],
];
$pull(20, $re, $rows);
$was = [$boundTo('host', 1), $boundTo('group', 2), $boundTo('macaddressassociation', 4), $boundTo('inventory', 5),
    $boundTo('groupassociation', 6)];
$rows['inventory'] = [$report1(7, 2, 'b')];
$rows['groupassociation'][0]['id'] = 16;
$rows['macaddressassociation'][1]['id'] = 14;
$rows['macaddressassociation'][2]['mac'] = '02:00:00:00:70:33';
$report = $pull(20, $re, $rows);
$t->check('a new source ID for the same inventory, MAC and membership moves the binding: ' . json_encode($report),
    [] === $report['conflicts'] && [] === $report['missing']
    && array_slice($was, 2) === [$boundTo('macaddressassociation', 14), $boundTo('inventory', 7), $boundTo('groupassociation', 16)]
    && false === $boundTo('inventory', 5) && 'b' === $one("SELECT iSysserial FROM inventory WHERE iID={$was[3]}")
    && '02:00:00:00:70:33' === $one('SELECT hmMAC FROM hostMAC WHERE hmID=' . $boundTo('macaddressassociation', 5)));
$rows['inventory'][] = $report1(8, 3, 'c');
$rows['macaddressassociation'][1]['mac'] = '02:00:00:00:70:22';
$rows['macaddressassociation'][] = $mac(15, 1, '02:00:00:00:70:02', false);
$rows['groupassociation'][] = $edge(17, $re, [$re, 2], [$re, 1]);
$report = $pull(20, $re, $rows);
$t->check('when the old ID is still in the export, only that row is a conflict: ' . json_encode($report['conflicts']), [
    ['macaddressassociation', 15, ['mac']], ['inventory', 8, ['binding']], ['groupassociation', 17, ['binding']],
] === $fieldsOf($report) && '02:00:00:00:70:22' === $one("SELECT hmMAC FROM hostMAC WHERE hmID={$was[2]}")
    && 'b' === $one("SELECT iSysserial FROM inventory WHERE iID={$was[3]}"));
$rows = [
    'host' => [['id' => 31, 'name' => 're-host-2']], 'group' => [['id' => 32, 'name' => 're-group']],
    'macaddressassociation' => [$mac(33, 31, '02:00:00:00:70:01')],
    'groupassociation' => [$edge(36, $re, [$re, 32], [$re, 31])],
] + $empty;
$report = $pull(20, $re, $rows);
$t->check('a host with the same primary MAC and a group with the same name move too: ' . json_encode($report['conflicts']),
    [] === $report['conflicts'] && 0 === $report['created'] && [$was[0], $was[1]] === [$boundTo('host', 31), $boundTo('group', 32)]
    && $was[4] === $boundTo('groupassociation', 36) && 're-host-2' === $one("SELECT hostName FROM hosts WHERE hostID={$was[0]}"));
$rows['host'][] = ['id' => 41, 'name' => 're-host-2'];
$rows['macaddressassociation'][] = $mac(43, 41, '02:00:00:00:70:41');
$rows['host'][0]['id'] = 51;
$rows['macaddressassociation'][0] = $mac(53, 51, '02:00:00:00:70:51');
$report = $pull(20, $re, $rows);
$t->check('a host with the old name and another MAC is another machine',
    [['host', 41, ['name']], ['host', 51, ['name']]] === $fieldsOf($report) && $was[0] === $boundTo('host', 31));

// The bindings of a server ID belong to its certificate.
$rows = ['group' => [['id' => 1, 'name' => 'pinned']]] + $empty;
$pinned = str_repeat('3', 32);
$pull(21, $pinned, $rows);
$pdo->exec('UPDATE remoteApplyPeers SET rapRemoteID = NULL WHERE rapRemoteID = 21');
$pull(22, $pinned, $rows);
$t->check('the same pin gets the bindings back with no question', $pinned === RemoteApply::expected(22));
$pdo->exec('UPDATE remoteApplyPeers SET rapRemoteID = NULL WHERE rapRemoteID = 22');
$rows['group'][0]['name'] = 'taken-over';
$state = static function () use ($pdo): string {
    return json_encode([$pdo->query('SELECT * FROM `groups`')->fetchAll(), $pdo->query('SELECT * FROM remoteApplyPeers')->fetchAll(),
        $pdo->query('SELECT * FROM remoteApplyObjects')->fetchAll()]);
};
$held = $state();
foreach (['pin-2', ''] as $pin) {
    $t->check("another or no pin ('$pin') writes nothing and asks", ['confirm' => $pinned] === $pull(23, $pinned, $rows) && $held === $state());
}
$pin = 'pin-2';
$t->check('a confirmation of another server ID is no answer', ['confirm' => $pinned] === $pull(23, $pinned, $rows, 0, 100, $re) && $held === $state());
$report = $pull(23, $pinned, $rows, 0, 100, $pinned);
$t->check('the confirmation applies and stores the new pin', true === $report['confirmed'] && 1 === $report['updated']
    && 'pin-2' === $one("SELECT rapPin FROM remoteApplyPeers WHERE rapServerID='$pinned'")
    && false === $pull(23, $pinned, $rows)['confirmed']);
$pin = 'pin-1';

// The MAC filter of this server, on each new or changed MAC.
$filter = str_repeat('2', 32);
$rows = ['host' => [['id' => 1, 'name' => 'filter-host']], 'macaddressassociation' => [$mac(1, 1, '02:00:00:00:80:01'),
    $mac(2, 1, '0a:00:00:00:80:02', false)]] + $empty;
$pdo->exec("REPLACE INTO globalSettings (settingKey,settingDesc,settingValue,settingCategory) VALUES ('FOG_QUICKREG_PENDING_MAC_FILTER','','0a:00','x')");
\FOG\Base\FOGBase::clearSettingsCache('FOG_QUICKREG_PENDING_MAC_FILTER');
$macsOf = static function () use ($pdo): array {
    return $pdo->query("SELECT hmMAC FROM hostMAC JOIN hosts ON hostID=hmHostID WHERE hostName='filter-host' ORDER BY hmID")
        ->fetchAll(\PDO::FETCH_COLUMN);
};
$report = $pull(24, $filter, $rows);
$t->check('a filtered additional MAC is a conflict: ' . json_encode($report['conflicts']),
    [['macaddressassociation', 2, ['mac']]] === $fieldsOf($report) && ['02:00:00:00:80:01'] === $macsOf());
$rows['macaddressassociation'] = [$mac(1, 1, '0a:00:00:00:80:01'), $mac(3, 1, '02:00:00:00:80:03', false)];
$report = $pull(24, $filter, $rows);
$t->check('and so is a primary MAC that changes to a filtered one, while the others are applied',
    [['macaddressassociation', 1, ['mac']]] === $fieldsOf($report) && ['02:00:00:00:80:01', '02:00:00:00:80:03'] === $macsOf());
$pdo->exec("UPDATE globalSettings SET settingValue='' WHERE settingKey='FOG_QUICKREG_PENDING_MAC_FILTER'");
\FOG\Base\FOGBase::clearSettingsCache('FOG_QUICKREG_PENDING_MAC_FILTER');

// The report does not name an object that the caller may not see. User 1 is in site 20 only.
$hide = str_repeat('1', 32);
$rows = ['host' => [['id' => 1, 'name' => 'hidden']], 'group' => [['id' => 2, 'name' => 'hidden-group']],
    'macaddressassociation' => [$mac(1, 1, '02:00:00:00:90:01')], 'groupassociation' => [$edge(1, $hide, [$hide, 2], [$hide, 1])]] + $empty;
$pull(25, $hide, $rows, 10);
$bad = $rows;
$bad['host'][0]['name'] = 'not good';
$bad['group'][0]['name'] = ' x';
$bad['macaddressassociation'] = [$mac(1, 1, 'no-mac'), $mac(9, 1, 'no-mac')];
$bad['inventory'] = [['id' => 1, 'hostId' => 1, 'collectedAt' => 'never'] + $inventory];
$bad['groupassociation'] = [];
$pdo->exec('DELETE FROM siteUserMembers');
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (20,1)');
$as($all);
$report = $pull(25, $hide, $bad);
$t->check('a bad record of a hidden object is not in the report: ' . json_encode($report['conflicts']), [] === $report['conflicts']);
$pdo->exec("UPDATE hosts SET hostExportOrigin='local' WHERE hostName='hidden'");
$pdo->exec("UPDATE `groups` SET groupExportOrigin='local' WHERE groupName='hidden-group'");
$report = $pull(25, $hide, $rows);
$t->check('nor is a changed origin or a pending membership of one: ' . json_encode($report),
    [] === $report['conflicts'] && [] === $report['pending']);
$as(['*']);
$report = $pull(25, $hide, $rows);
$t->check('and a user with full access sees all of them', [['group', 2, ['binding']], ['host', 1, ['binding']]] === $fieldsOf($report)
    && [1] === array_column($report['pending'], 'id'));
$as($all);
$mine = str_repeat('0', 31) . '1';
$report = $pull(26, $mine, ['host' => [['id' => 1, 'name' => 'mine']], 'macaddressassociation' => [$mac(1, 1, '02:00:00:00:90:02')],
    'inventory' => [['id' => 1, 'hostId' => 1, 'collectedAt' => 'never'] + $inventory]] + $empty);
$report = $pull(26, $mine, ['host' => [['id' => 1, 'name' => 'mine too']], 'macaddressassociation' => [$mac(1, 1, '02:00:00:00:90:02')]] + $empty);
$t->check('a user sees the conflicts of a host in their own site', [['host', 1, ['name']]] === $fieldsOf($report));
$as(['*']);

// A conflict names the local host that has the MAC, for a user who may see that host.
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (801,'owner-here','local'),(802,'owner-hidden','local')");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (801,'02:00:00:00:91:01',1),(802,'02:00:00:00:91:02',1)");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,801),(10,802)');
$denied = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alOutcome='denied'")->fetchColumn();
$owned = static function (array $perms, string $name, string ...$macs) use ($pull, $mac, $empty, $as): array {
    $as($perms);
    $list = [];
    foreach ($macs as $i => $address) {
        $list[] = $mac($i + 1, 1, $address, $i === count($macs) - 1);
    }
    $report = $pull(27, str_repeat('0', 30) . '27', ['host' => [['id' => 1, 'name' => $name]], 'macaddressassociation' => $list] + $empty);
    return array_map(static fn(array $item): array => [$item['fields'], $item['local'] ?? null], $report['conflicts']);
};
$here = ['id' => 801, 'name' => 'owner-here'];
$is = static function (string $what, array $want, array $got) use ($t): void {
    $t->check($what . ': ' . json_encode($got), $want === $got);
};
$is('a MAC conflict names the local host', [[['mac'], $here]], $owned($all, 'other-name', '02:00:00:00:91:01'));
$is('so does a name conflict of a host with the same MAC', [[['name'], $here]], $owned($all, 'owner-here', '02:00:00:00:91:01'));
$is('a name conflict with no shared MAC names no host', [[['name'], null]], $owned($all, 'owner-here', '02:00:00:00:91:09'));
$is('a host outside the sites of the user is not named', [[['mac'], null]], $owned($all, 'other-name', '02:00:00:00:91:02'));
$is('a user with full access sees that host', [[['mac'], ['id' => 802, 'name' => 'owner-hidden']]],
    $owned(['*'], 'other-name', '02:00:00:00:91:02'));
$is('the host of the primary MAC is named first', [[['mac'], ['id' => 802, 'name' => 'owner-hidden']]],
    $owned(['*'], 'other-name', '02:00:00:00:91:01', '02:00:00:00:91:02'));
$is('with two owners, only the one that the user may see is named', [[['mac'], $here]],
    $owned($all, 'other-name', '02:00:00:00:91:01', '02:00:00:00:91:02'));
// Host 803 was bound to source host 1 and then deleted. Host 801 has its MAC now.
$pdo->exec("INSERT INTO remoteApplyObjects (raoServerID,raoType,raoSourceID,raoLocalID,raoSeen,raoApplied)
    VALUES ('" . str_repeat('0', 30) . "27','host',1,803,'[]','[]')");
$is('a binding conflict names the host that replaced the bound one', [[['binding'], $here]], $owned(['*'], 'other-name', '02:00:00:00:91:01'));
$pdo->exec('DELETE FROM remoteApplyObjects WHERE raoLocalID=803');
// A temporary firmware host has the MAC: the conflict stays, and nobody reads its name.
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostMaintenanceOnly) VALUES (804,'fw-temporary',1)");
$pdo->exec("INSERT INTO hostMAC (hmHostID,hmMAC,hmPrimary) VALUES (804,'02:00:00:00:91:04',1)");
$is('a temporary firmware host is not named', [[['mac'], null]], $owned(['*'], 'other-name', '02:00:00:00:91:04'));
$is('a regular owner of another MAC is named instead', [[['mac'], $here]],
    $owned(['*'], 'other-name', '02:00:00:00:91:01', '02:00:00:00:91:04'));
// Source group 1 and source host 1 share a number only. 'lab' is a local group already.
$report = $pull(27, str_repeat('0', 30) . '27', ['group' => [['id' => 1, 'name' => 'lab']], 'host' => [['id' => 1, 'name' => 'other-name']],
    'macaddressassociation' => [$mac(1, 1, '02:00:00:00:91:01')]] + $empty);
$t->check('a group conflict names no host: ' . json_encode($report['conflicts']), [
    ['type' => 'group', 'id' => 1, 'fields' => ['name']],
    ['type' => 'host', 'id' => 1, 'fields' => ['mac'], 'local' => $here],
] === $report['conflicts']);
$before = $denied();
$is('a user without host.view gets no name', [[['mac'], null]],
    $owned(array_values(array_diff($all, ['host.view'])), 'other-name', '02:00:00:00:91:01'));
$t->check('and the report writes no refusal to the audit log', $before === $denied());
$as(['*']);

foreach ([false, true] as $wrongIdentity) {
    try {
        RemoteApply::fetch(static function (string $path) use ($read, $wrongIdentity): string {
            $page = json_decode($read($path), true);
            if ($wrongIdentity) {
                $page['serverId'] = str_repeat('c', 32);
            } else {
                ++$page['page']['total'];
            }
            return (string)json_encode($page);
        }, $source);
        $t->check('identity change or incomplete read is rejected', false);
    } catch (\RuntimeException $e) {
        $t->check('identity change or incomplete read is rejected', $e->getCode() === ($wrongIdentity ? 409 : 502));
    }
}
$t->finish();
