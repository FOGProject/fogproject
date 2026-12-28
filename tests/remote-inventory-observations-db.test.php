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
use FOG\Items\Inventory;
use FOG\Items\User;
use FOG\Router\ReadScope;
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
// More observations, and the rows of the other collections, of the same export.
$more = [];
/** @var array<string, array> $wire */
$wire = [];
$read = static function (string $path) use (&$row, &$more, &$wire, $b): string {
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $inventory = $collection === V2PeerExport::pathOf('inventory');
    if ($inventory && false === strpos($path, 'observations=1')) {
        throw new \RuntimeException('The reader must negotiate the observation representation');
    }
    $rows = $inventory ? array_merge([$row], $more) : $wire[$collection] ?? [];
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
$quiet = ['confirmed' => false, 'created' => 0, 'updated' => 0, 'conflicts' => [], 'pending' => [], 'missing' => [], 'unshared' => 0];
// The report of an Apply, or the text of its refusal.
$outcome = static function () use ($apply) {
    try {
        return $apply();
    } catch (\RuntimeException $error) {
        return $error->getCode() . ' ' . $error->getMessage();
    }
};
$permissions(['remoteserver.edit']);
$t->check('a known host is skipped without edit permission', $quiet === $outcome() && $inventory() === $native);
$pdo->exec("INSERT INTO sites (siteID,siteName) VALUES (10,'Site A'),(20,'Site B')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (10,1)');
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin) VALUES (11,'in-site','local')");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (20,10),(10,11)');
SiteScope::forgetCaches();
$permissions(['remoteserver.edit', 'host.view', 'host.edit']);
$serialOf = static fn (int $host) => $pdo->query("SELECT iSysserial FROM inventory WHERE iHostID=$host")->fetchColumn();
$second = ['id' => 42, 'host' => ['serverId' => $a, 'type' => 'host', 'id' => 11], 'hardware' => ['sysSerial' => 'second-on-b']] + $row;
$more = [$second];
$t->check('a host outside the sites of the user is skipped, and the other rows of the same Apply are written',
    ['created' => 1] + $quiet == $outcome() && $inventory() === $native && 'second-on-b' === $serialOf(11));
// A temporary firmware host (#3146) is in the site too, but no peer may write to it.
$pdo->exec("INSERT INTO hosts (hostID,hostName,hostExportOrigin,hostMaintenanceOnly) VALUES (12,'fw-temp','local',1)");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (10,12)');
SiteScope::forgetCaches();
$more = [['id' => 43, 'host' => ['serverId' => $a, 'type' => 'host', 'id' => 12]] + $second];
$permissions(['*']);
$row['host']['id'] = 999;
$t->check('a temporary firmware host is skipped like an unknown host, also for an administrator',
    $quiet === $outcome() && false === $serialOf(12));
$row['host']['id'] = 10;
$permissions(['remoteserver.edit', 'host.view', 'host.edit']);
$more = [];
$row['collectedAt'] = gmdate('Y-m-d\TH:i:s\Z', time() + 600);
$t->check('the report does not tell of a future time for a host outside the sites of the user',
    $quiet === $outcome() && $inventory() === $native);
$row['collectedAt'] = '2020-01-03T01:00:00Z';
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

// The agent of this server reports the hash it sent before, after B reported.
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL WHERE iHostID=10");
$row['hardware'] = ['sysSerial' => 'collected-on-b', 'sysProduct' => 'model-b'];
$apply();
$received = $inventory();
$pdo->exec("UPDATE inventory SET iSysproduct='typed' WHERE iHostID=10");
$t->check('a local report restores its own values over the received ones, and keeps a manual edit',
    'collected-on-b' === $received['iSysserial'] && $b === $received['iObserverServerID']
    && Inventory::recordCollected(10, true, ['sysserial' => 'own-serial', 'sysproduct' => 'own-model'])
    && 'own-serial' === $inventory()['iSysserial'] && 'typed' === $inventory()['iSysproduct']
    && $a === $inventory()['iObserverServerID']);

// B runs a newer release, and sends a field that this server does not have.
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL WHERE iHostID=10");
$row['hardware'] = ['sysSerial' => 'from-newer-b', 'futureField' => ['any' => 1]];
$result = $apply();
$t->check('a field of a newer source is left out, and the rest is stored',
    1 === $result['updated'] && 'from-newer-b' === $inventory()['iSysserial']
    && false === strpos((string)$inventory()['iObservation'], 'futureField'));
$row['hardware'] = ['sysSerial' => 'collected-on-b', 'sysProduct' => 'model-b'];

// A binding from before B sent observations.
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL WHERE iHostID=10");
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'inventory', 77, ?, '{}', '{}', 0)")->execute([$b, $received['iID']]);
$result = $apply();
$t->check('a complete read of observations does not mark an older inventory binding as missing',
    1 === $result['updated'] && [] === $result['missing']
    && '0' === (string)$pdo->query("SELECT raoMissing FROM remoteApplyObjects WHERE raoType='inventory'")->fetchColumn());
$pdo->exec("DELETE FROM remoteApplyObjects WHERE raoType='inventory'");

// Host 10 is a member of the selected group. Host 11 is not.
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL");
$wire = [
    V2PeerExport::pathOf('group') => [['id' => 21, 'name' => 'chosen-group']],
    V2PeerExport::pathOf('groupassociation') => [['id' => 51, 'ownerServerId' => $b,
        'group' => ['serverId' => $b, 'type' => 'group', 'id' => 21], 'host' => $row['host']]],
];
$row['hardware'] = ['sysSerial' => 'group-member'];
$more = [['hardware' => ['sysSerial' => 'no-group-member']] + $second];
$apply(['hosts' => true, 'groups' => true, 'groupIds' => [21]]);
$t->check('a group selection takes the observations of its members of any origin, and no others',
    'group-member' === $serialOf(10) && 'second-on-b' === $serialOf(11));

// DatabaseManager::tableColumns() answers [] when it cannot read the columns.
$more = [];
$wire = [V2PeerExport::pathOf('group') => [['id' => 21, 'name' => 'chosen-group'], ['id' => 22, 'name' => 'not-written']]];
$row['collectedAt'] = '2020-01-05T01:00:00Z';
$snapshot = RemoteApply::fetch($read, $b);
$known = FogTestHarness::getStatic('DatabaseManager', '_tableColumns');
FogTestHarness::setStatic('DatabaseManager', '_tableColumns', ['inventory' => []] + $known);
$was = $inventory();
$codeOf = static function (callable $action): int {
    try {
        $action();
    } catch (\RuntimeException $error) {
        return (int)$error->getCode();
    }
    return 0;
};
$t->check('the read of an export stops with 503 when the columns cannot be read',
    503 === $codeOf(static fn () => RemoteApply::fetch($read, $b)));
$t->check('an Apply stops with 503 and writes nothing when the columns cannot be read',
    503 === $codeOf(static fn () => RemoteApply::apply(3, $snapshot, 0, static fn (): string => 'pinned'))
    && $was === $inventory() && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `groups` WHERE groupName='not-written'")->fetchColumn());
$t->check('the export stops with 503 when the columns cannot be read', 503 === $codeOf(static function (): void {
    V2PeerExport::read(new ReadScope(), 'host', 10, '');
}));
$t->check('a hardware report answers false and writes nothing when the columns cannot be read',
    false === Inventory::recordCollected(10, true, ['sysserial' => 'lost']) && $was === $inventory());
FogTestHarness::setStatic('DatabaseManager', '_tableColumns', $known);
$wire = [];

// Model C with its own local ID and an existing reference to A's host.
$pdo->prepare('UPDATE peerExportIdentity SET peiServerID=?')->execute([$c]);
$pdo->exec("UPDATE hosts SET hostExportOrigin='imported' WHERE hostID=10");
$pdo->prepare("INSERT INTO remoteApplyObjects VALUES (?, 'host', 10, 10, '{}', '{}', 0)")->execute([$a]);
$row['collectedAt'] = '2020-01-06T01:00:00Z';
$row['hardware'] = ['sysSerial' => 'new-on-b'];
$pdo->exec("UPDATE inventory SET iObservedAt='2020-01-01 01:00:00', iObservation=NULL WHERE iHostID=10");
$t->check('C receives B through the existing canonical reference to A',
    $apply()['updated'] === 1 && $inventory()['iObserverServerID'] === $b && $inventory()['iSysserial'] === 'new-on-b'
    && $pdo->query('SELECT hostExportOrigin FROM hosts WHERE hostID=10')->fetchColumn() === 'imported');
$t->finish();
