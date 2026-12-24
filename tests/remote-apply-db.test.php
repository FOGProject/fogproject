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
$apply = static function () use ($read): array {
    $snapshot = RemoteApply::fetch($read, RemoteApply::expected(3));
    return RemoteApply::apply(3, $snapshot, 0, static function (): void {});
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
    ]], 20, static function (): void {});
    $t->check('a refused site leaves both the object and the pairing unbound', false);
} catch (\Exception $e) {
    $t->check('a refused site leaves both the object and the pairing unbound',
        '' === RemoteApply::expected(4) && false === $pdo->query(
            "SELECT groupID FROM `groups` WHERE groupName='not-in-site'"
        )->fetchColumn());
}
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
