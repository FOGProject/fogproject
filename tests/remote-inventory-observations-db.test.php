<?php
/**
 * Apply native inventory reports across independent server identities.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

use FOG\Agent\InventoryFacts;
use FOG\Auth\SiteScope;
use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Items\User;
use FOG\Router\V2PeerExport;
use FOG\Service\RemoteApply;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP inventory observations: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/api-write-safety-db.php';
FogTestHarness::boot('remote-inventory-observations-db');
$db = wsafeSetup();
$pdo = wsafePdo($db);
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
$t = new FogChecks();
$a = str_repeat('a', 32);
$b = str_repeat('b', 32);
$c = str_repeat('c', 32);
$pdo->prepare('INSERT INTO peerExportIdentity VALUES (1, ?)')->execute([$a]);
$user = new User(1);
foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$permissions = static function (array $perms): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
};
$permissions(['*']);
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (10,'device','local')");
$pdo->exec("INSERT INTO inventory (iHostID,iOtherTag,iOtherTag1,iSysserial,iObservedAt) VALUES
    (10,'tag A','tag B','native-old','2020-01-01 01:00:00')");
$row = [
    'id' => 41, 'host' => ['serverId' => $a, 'type' => 'host', 'id' => 10], 'observerServerId' => $b,
    'collectedAt' => '2020-01-02T01:00:00Z', 'hardware' => ['sysSerial' => 'collected-on-b', 'sysProduct' => 'model-b'],
];
$read = static function (string $path) use (&$row, $b): string {
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $inventory = $collection === V2PeerExport::pathOf('inventory');
    if ($inventory && false === strpos($path, 'observations=1')) {
        throw new \RuntimeException('The reader must negotiate the observation representation');
    }
    $rows = $inventory ? [$row] : [];
    return (string)json_encode(['version' => 1, 'serverId' => $b, 'inventoryObservations' => 1, 'data' => $rows,
        'page' => ['returned' => count($rows), 'total' => count($rows), 'nextCursor' => null]]);
};
$apply = static function (?array $selection = null) use ($read, $b): array {
    return RemoteApply::apply(3, RemoteApply::fetch($read, $b), 0, static fn (): string => 'pinned', '', $selection);
};
$inventory = static fn (): array => $pdo->query('SELECT * FROM inventory WHERE iHostID=10')->fetch(\PDO::FETCH_ASSOC);
$first = $apply();
$native = $inventory();
$t->check('B reaches the owner A without assigning a source inventory binding',
    $first['updated'] === 1 && $native['iSysserial'] === 'collected-on-b' && $native['iObserverServerID'] === $b
    && $native['iOtherTag'] === 'tag A' && $native['iOtherTag1'] === 'tag B'
    && 0 === (int)$pdo->query("SELECT COUNT(*) FROM remoteApplyObjects WHERE raoType='inventory'")->fetchColumn());
$row['hardware']['sysSerial'] = 'equal-time-must-not-win';
$t->check('an equal timestamp changes nothing', $apply()['updated'] === 0 && $inventory() === $native);
$row['collectedAt'] = '2020-01-01T01:00:00Z';
$t->check('an older timestamp changes nothing', $apply()['updated'] === 0 && $inventory() === $native);
$row['collectedAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
$result = $apply();
$t->check('future observations report the time conflict', $result['conflicts'][0]['fields'] === ['collectedAt']
    && !empty($result['conflicts'][0]['reason']) && $inventory() === $native);
$row['collectedAt'] = '2020-01-03T01:00:00Z';
$row['host']['id'] = 999;
$t->check('an unknown host is skipped without records or pending state',
    $apply()['updated'] === 0 && $inventory() === $native && 1 === (int)$pdo->query('SELECT COUNT(*) FROM hosts')->fetchColumn());
$row['host']['id'] = 10;
$permissions(['remoteserver.edit']);
try {
    $apply();
    $t->check('known hosts require edit permission', false);
} catch (\RuntimeException $error) {
    $t->check('known hosts require edit permission', $error->getCode() === 403 && $inventory() === $native);
}
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(20,'Site B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,10)');
SiteScope::forgetCaches();
$permissions(['remoteserver.edit', 'host.view', 'host.edit']);
try {
    $apply();
    $t->check('site boundaries apply to the existing inventory host', false);
} catch (\RuntimeException $error) {
    $t->check('site boundaries apply to the existing inventory host',
        $error->getCode() === 403 && $inventory() === $native);
}
$permissions(['*']);
$pdo->exec("UPDATE inventory SET iSysserial='manual-edit' WHERE iHostID=10");
$result = $apply();
$t->check('manual hardware edits are preserved and reported', $result['conflicts'][0]['fields'] === ['sysSerial']
    && $inventory()['iSysserial'] === 'manual-edit' && $inventory()['iObservedAt'] === $native['iObservedAt']);

InventoryFacts::report(new Host(10), ['sysserial' => 'actually-reported-on-a', 'other1' => 'invalid tag change']);
$local = $inventory();
$t->check('a partial native report changes the collector and exports only actually collected fields',
    $local['iObserverServerID'] === $a && $local['iSysserial'] === 'actually-reported-on-a'
    && $local['iSysproduct'] === 'model-b' && $local['iOtherTag'] === 'tag A'
    && json_decode($local['iObservation'], true) === ['sysSerial' => 'actually-reported-on-a', '_collected' => $local['iObservedAt']]);

// Model C with its own local ID and an existing reference to A's host.
$pdo->prepare('UPDATE peerExportIdentity SET peiServerID=?')->execute([$c]);
$pdo->exec("UPDATE hosts SET hostExportOrigin='imported' WHERE hostID=10");
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'host', 10, 10, '{}', '{}', 0)")->execute([$a]);
$row['collectedAt'] = '2020-01-04T01:00:00Z';
$row['hardware'] = ['sysSerial' => 'new-on-b'];
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL WHERE iHostID=10");
$t->check('C receives B through the existing canonical reference to A',
    $apply()['updated'] === 1 && $inventory()['iObserverServerID'] === $b && $inventory()['iSysserial'] === 'new-on-b'
    && $pdo->query('SELECT hostExportOrigin FROM hosts WHERE hostID=10')->fetchColumn() === 'imported');
$t->finish();
