<?php
/**
 * Scheduled and manual host Snapin Apply share the same verified bindings.
 *
 * @category Tests
 * @package FOGProject
 * @license http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Router\V2PeerExport;
use FOG\Service\RemoteApply;
use FOG\Service\RemoteApplySchedule;
use FOG\Service\RemoteHostSnapinApply;
use FOG\Service\RemoteSnapinSource;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('scheduledsnapinapply');
$t = new FogChecks();
$db->exec("INSERT INTO roles (rID,rName) VALUES (1,'Operator')");
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (1,'*')");
$db->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (1,1)');
$source = str_repeat('b', 32);
$local = str_repeat('a', 32);
$db->prepare('INSERT INTO peerExportIdentity (peiSlot,peiServerID) VALUES (1,?)')->execute([$local]);
$db->exec("INSERT INTO remoteServers (rsID,rsName,rsURL,rsPin,rsTokenCipher,rsEnabled)
    VALUES (3,'Fixture peer','https://source.example.test/fog','fixture-pin','fixture-cipher',1)");
$peer = $db->query('SELECT * FROM remoteServers WHERE rsID=3')->fetch(\PDO::FETCH_ASSOC);
$hosts = V2PeerExport::pathOf('host');
$wire = [
    $hosts => [['id' => 11, 'name' => 'Chosen'], ['id' => 12, 'name' => 'Excluded']],
    V2PeerExport::pathOf('group') => [['id' => 21, 'name' => 'Selected group']],
    V2PeerExport::pathOf('macaddressassociation') => [
        ['id' => 41, 'hostId' => 11, 'mac' => '02:00:00:00:18:01', 'primary' => true, 'pending' => false],
        ['id' => 42, 'hostId' => 12, 'mac' => '02:00:00:00:18:02', 'primary' => true, 'pending' => false],
    ],
    V2PeerExport::pathOf('inventory') => [],
    V2PeerExport::pathOf('groupassociation') => [[
        'id' => 51, 'ownerServerId' => $source,
        'group' => ['serverId' => $source, 'type' => 'group', 'id' => 21],
        'host' => ['serverId' => $source, 'type' => 'host', 'id' => 11],
    ]],
];
$hash = hash('sha512', 'synthetic file');
$entries = [];
foreach ([31, 32, 33, 34, 35] as $sourceID) {
    $entries[] = [
        'id' => $sourceID, 'name' => "Source $sourceID", 'sha512' => $hash,
        'size' => 14, 'hasArguments' => false, 'transferable' => true,
    ];
}
$assignments = [11 => [32, 31, 33], 12 => [34]];
/** @var \ArrayObject<string,bool> $sourceState */
$sourceState = new \ArrayObject(['capable' => true, 'incomplete' => false]);
$read = static function (string $path) use (&$wire, $source, $hosts, &$entries, &$assignments, $sourceState): string {
    if (strpos($path, '/api/v1/snapintransfer') === 0) {
        return json_encode(['data' => $entries, 'next' => null], JSON_THROW_ON_ERROR);
    }
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $rows = $wire[$collection];
    $withSnapins = strpos($path, '&snapinAssignments=1') !== false;
    if ($withSnapins) {
        foreach ($rows as &$row) {
            if (isset($assignments[$row['id']])) {
                $row['snapinHost'] = ['serverId' => $source, 'type' => 'host', 'id' => $row['id']];
                $row['snapinAssignmentIds'] = $assignments[$row['id']];
            }
        }
        unset($row);
    }
    return json_encode([
        'version' => 1, 'serverId' => $source, 'data' => $rows,
        'page' => ['total' => count($rows) + (int)($withSnapins && $sourceState['incomplete']), 'returned' => count($rows), 'nextCursor' => null],
    ] + ($sourceState['capable'] && $collection === $hosts ? ['snapinAssignments' => 1] : []), JSON_THROW_ON_ERROR);
};
$reader = static fn (array $unused, string $path): string => $read($path);
$config = ['interval' => 15, 'site' => 0, 'hosts' => true, 'groups' => true, 'groupIds' => [21]];
$status = static fn (): array => RemoteApplySchedule::status(3);
$due = static fn () => $db->exec('UPDATE remoteApplySchedules SET rasNext=0 WHERE rasRemoteID=3');
$run = static function () use ($due, $reader): void {
    $due();
    RemoteApplySchedule::runDue($reader);
};
$audit = static fn (): int => (int)$db->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.snapin.assignment'")->fetchColumn();
$count = static fn (): int => (int)$db->query('SELECT COUNT(*) FROM snapinAssoc')->fetchColumn();

$t->check('the new schedule option starts off', $status()['snapinAssignments'] === false);
RemoteApply::apply(3, RemoteApply::fetch($read), 0, static fn (): string => $peer['rsPin'], '', null,
    static fn (array $unused, string $server) => RemoteApplySchedule::recordManual(3, $peer, $server));
$chosen = (int)$db->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host' AND raoSourceID=11")->fetchColumn();
$excluded = (int)$db->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host' AND raoSourceID=12")->fetchColumn();
$snapin = $db->prepare('INSERT INTO snapins (sID,sName,sFilePath,sHash,sEnabled) VALUES (?,?,?,?,?)');
foreach ([21=>0,22=>1,23=>0,24=>0,26=>0] as $id => $enabled) {
    $snapin->execute([$id, "Target $id", "fixture-$id.bin", $hash, $enabled]);
}
$link = $db->prepare("INSERT INTO remoteSnapins
    (rspServerID,rspSourceID,rspLocalID,rspSourceName,rspHash,rspUserID,rspGroupID,rspState)
    VALUES (3,?,?,?,?,1,9,'complete')");
foreach ([31=>21,32=>22,34=>23,35=>24] as $sourceID => $target) {
    $link->execute([$sourceID, $target, "Source $sourceID", $hash]);
}
$db->prepare('INSERT INTO snapinAssoc (saHostID,saSnapinID,saSequence) VALUES (?,26,1)')->execute([$chosen]);
$order = static fn (int $host): array => array_map('intval', $db->query(
    'SELECT saSnapinID FROM snapinAssoc WHERE saHostID=' . $host . ' ORDER BY saSequence,saID'
)->fetchAll(\PDO::FETCH_COLUMN));

RemoteApplySchedule::configure(3, true, $config);
$run();
$t->check('an existing schedule keeps the previous behavior', $count() === 1 && $audit() === 0);
try {
    RemoteApplySchedule::configure(3, true, ['hosts' => false, 'snapinAssignments' => true] + $config);
    $t->check('the Snapin option requires hosts', false);
} catch (\RuntimeException $error) {
    $t->check('the Snapin option requires hosts', $error->getCode() === 400);
}
$config['snapinAssignments'] = true;
RemoteApplySchedule::configure(3, true, $config);
$run();
$t->check('only the selected host gains a verified disabled assignment',
    $order($chosen) === [26, 21] && $order($excluded) === [] && $status()['summary']['snapinChanges'] === 1);
$t->check('enabled targets and missing links stay pending', $status()['status'] === 'review'
    && $status()['summary']['snapinPending'] === 2);
$t->check('the audit records the scheduled actor and the order',
    $audit() === 1 && 1 === (int)$db->query("SELECT COUNT(*) FROM auditLog JOIN auditChange ON acAuditID=alID
        WHERE alType='remote.snapin.assignment' AND alAuthSource='schedule' AND alSubjectLabel='Chosen'
        AND acOldValue='26' AND acNewValue='26,21'")->fetchColumn());
$run();
$t->check('the same scheduled run writes no duplicate assignment or audit', $count() === 2 && $audit() === 1
    && $status()['summary']['snapinChanges'] === 0);

$origin = ['serverId' => $source, 'type' => 'host', 'id' => 11];
$catalog = RemoteHostSnapinApply::catalog(
    static fn (int $after): array => RemoteSnapinSource::catalogPage(['data'=>$entries,'next'=>null], $after), [31,32]
);
$pin = static fn (): string => $peer['rsPin'];
$preview = RemoteHostSnapinApply::take(3, $source, 11, $origin, [32,31], $catalog, $pin);
RemoteHostSnapinApply::take(3, $source, 11, $origin, [32,31], $catalog, $pin, $preview['review'], ['add-22']);
$t->check('manual Apply can still confirm an enabled addition', $order($chosen) === [26,22,21]);
$assignments[11] = [31];
$run();
$t->check('scheduled Apply never removes a previously confirmed assignment',
    $order($chosen) === [26,22,21] && $status()['summary']['snapinPending'] === 1 && $audit() === 2);
$preview = RemoteHostSnapinApply::take(3, $source, 11, $origin, [31], $catalog, $pin);
RemoteHostSnapinApply::take(3, $source, 11, $origin, [31], $catalog, $pin, $preview['review'], ['remove-22']);
$t->check('a fresh manual confirmation can remove the managed row', $order($chosen) === [26,21] && $audit() === 3);

$sourceState['capable'] = false;
$run();
$t->check('an older exporter leaves assignments intact', !empty($status()['summary']['snapinAssignmentsUnsupported'])
    && $order($chosen) === [26,21]);
$sourceState['capable'] = true;
$assignments[11] = [31,35];
$sourceState['incomplete'] = true;
$run();
$t->check('an incomplete Snapin export performs no write', $order($chosen) === [26,21] && $audit() === 3);
$t->check('an export that changed during the read is tried again and pauses nothing',
    $status()['enabled'] && $status()['status'] === 'fault');
$sourceState['incomplete'] = false;
$due();
RemoteApplySchedule::runDue(static function (array $peer, string $path) use ($db, $reader): string {
    if (strpos($path, '/api/v1/snapintransfer') === 0) {
        $db->exec('UPDATE snapins SET sEnabled=1 WHERE sID=24');
    }
    return $reader($peer, $path);
});
$t->check('a target enabled during the read is checked again inside Apply', $order($chosen) === [26,21]
    && $status()['summary']['snapinPending'] === 1 && $audit() === 3);
$db->exec('UPDATE snapins SET sEnabled=0 WHERE sID=24');
$due();
RemoteApplySchedule::runDue(static function (array $peer, string $path) use ($db, $reader): string {
    if (strpos($path, '/api/v1/snapintransfer') === 0) {
        $db->exec("UPDATE rolePermissions SET rpName='remoteserver.edit' WHERE rpRoleID=1 AND rpName='*'");
    }
    return $reader($peer, $path);
});
$t->check('permissions revoked during the read stop the write and pause the schedule',
    !$status()['enabled'] && $status()['status'] === 'permission' && $order($chosen) === [26,21]);
$db->exec("UPDATE rolePermissions SET rpName='*' WHERE rpRoleID=1 AND rpName='remoteserver.edit'");
Authorization::resetCache();
RemoteApplySchedule::configure(3, true, $config);
$run();
$t->check('regaining access allows a subsequent run to add the verified assignment',
    $order($chosen) === [26,21,24] && $audit() === 4 && $status()['status'] === 'success');
$db->exec("DELETE FROM snapinAssoc WHERE saHostID=$chosen AND saSnapinID=24");
$run();
$t->check('a Snapin that somebody took off the host waits for a person', $order($chosen) === [26,21]
    && $status()['summary']['snapinPending'] === 1 && $status()['summary']['missing'] === 0 && $audit() === 4);
$both = RemoteHostSnapinApply::catalog(
    static fn (int $after): array => RemoteSnapinSource::catalogPage(['data'=>$entries,'next'=>null], $after), [31,35]
);
$preview = RemoteHostSnapinApply::take(3, $source, 11, $origin, [31,35], $both, $pin);
RemoteHostSnapinApply::take(3, $source, 11, $origin, [31,35], $both, $pin, $preview['review'], []);
$run();
$t->check('manual Apply puts it back, and the schedule keeps it', $order($chosen) === [26,21,24]
    && $status()['status'] === 'success' && $audit() === 5);
$t->check('joint Apply never creates Snapin execution tasks', (int)$db->query('SELECT COUNT(*) FROM snapinTasks')->fetchColumn() === 0);
$t->finish();
