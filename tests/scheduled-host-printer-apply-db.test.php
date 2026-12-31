<?php
/**
 * Scheduled and manual host printer Apply share the same verified bindings.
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
use FOG\Service\RemoteHostAssignments;
use FOG\Service\RemoteHostPrinterApply;
use FOG\Service\RemotePrinterCatalog;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/edit-field-db.php';

$db = efdBoot('scheduledprinterapply');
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

$assignments = [11 => [31, 32, 33], 12 => [34]];
$sourceState = new \ArrayObject(['capable' => true, 'incomplete' => false, 'unreachable' => false]);
$catalog = [
    ['id' => 31, 'name' => 'Shared printer', 'type' => 'Cups', 'hasDriver' => false, 'hasConfig' => false],
    ['id' => 32, 'name' => 'Local default match', 'type' => 'Network', 'hasDriver' => false, 'hasConfig' => false],
    ['id' => 33, 'name' => 'Unmapped printer', 'type' => 'Network', 'hasDriver' => false, 'hasConfig' => false],
    ['id' => 34, 'name' => 'Other printer', 'type' => 'Network', 'hasDriver' => false, 'hasConfig' => false],
    ['id' => 35, 'name' => 'New printer', 'type' => 'Network', 'hasDriver' => false, 'hasConfig' => false],
];
$read = static function (string $path) use ($wire, $source, $hosts, $catalog, &$assignments, $sourceState): string {
    if ($sourceState['unreachable']) {
        throw new \RuntimeException('Fixture unavailable', 503);
    }
    if ($path === RemotePrinterCatalog::PATH) {
        return json_encode(['serverId' => $source, 'data' => $catalog, 'next' => null], JSON_THROW_ON_ERROR);
    }
    $collection = explode('?', substr($path, strlen('/api/v2')), 2)[0];
    $rows = $wire[$collection];
    $withPrinters = strpos($path, '&printerAssignments=1') !== false;
    if ($withPrinters) {
        foreach ($rows as &$row) {
            $row['printerHost'] = ['serverId' => $source, 'type' => 'host', 'id' => $row['id']];
            $row['printerAssignmentIds'] = $assignments[$row['id']];
            if (!empty($sourceState['withheld'])) {
                // The export leaves both fields out for a list that it does not share.
                unset($row['printerHost'], $row['printerAssignmentIds']);
            }
        }
        unset($row);
    }
    return json_encode([
        'version' => 1, 'serverId' => $source, 'data' => $rows,
        'page' => ['total' => count($rows) + (int)($withPrinters && $sourceState['incomplete']),
            'returned' => count($rows), 'nextCursor' => null],
    ] + ($sourceState['capable'] && $collection === $hosts ? ['printerAssignments' => 1] : []), JSON_THROW_ON_ERROR);
};
$reader = static fn (array $unused, string $path): string => $read($path);
$config = ['interval' => 15, 'site' => 0, 'hosts' => true, 'groups' => true, 'groupIds' => [21]];
$status = static fn (): array => RemoteApplySchedule::status(3);
$due = static fn () => $db->exec('UPDATE remoteApplySchedules SET rasNext=0 WHERE rasRemoteID=3');
$run = static function (?callable $readPeer = null) use ($due, $reader): void {
    $due();
    RemoteApplySchedule::runDue($readPeer ?? $reader, static function (string $message): void {
        fwrite(STDERR, $message . PHP_EOL);
    });
};
$audit = static fn (): int => (int)$db->query("SELECT COUNT(*) FROM auditLog WHERE alType='remote.printer.assignment'")->fetchColumn();
$rows = static fn (int $host): array => $db->query(
    'SELECT paPrinterID,paIsDefault,paRemoteApplied,paError FROM printerAssoc WHERE paHostID=' . $host . ' ORDER BY paID'
)->fetchAll(\PDO::FETCH_NUM);
$ids = static fn (int $host): array => array_map('intval', array_column($rows($host), 0));

$t->check('the new schedule option starts off', ($status()['printerAssignments'] ?? null) === false);
RemoteApply::apply(3, RemoteApply::fetch($read), 0, static fn (): string => $peer['rsPin'], '', null,
    static fn (array $unused, string $server) => RemoteApplySchedule::recordManual(3, $peer, $server));
$chosen = (int)$db->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host' AND raoSourceID=11")->fetchColumn();
$excluded = (int)$db->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='host' AND raoSourceID=12")->fetchColumn();
$db->exec("INSERT INTO printers (pID,pAlias,pConfig) VALUES (41,'Target','Cups'),
    (42,'Local default','Network'),(44,'Excluded target','Network'),(45,'Another target','Network')");
$link = $db->prepare('INSERT INTO remotePrinters (rprPeerID,rprSourceServer,rprSourceID,rprLocalID) VALUES (3,?,?,?)');
foreach ([31=>41,32=>42,34=>44,35=>45] as $sourceID => $target) {
    $link->execute([$source, $sourceID, $target]);
}
$db->prepare("INSERT INTO printerAssoc (paHostID,paPrinterID,paIsDefault,paError) VALUES (?,42,1,'local status')")->execute([$chosen]);
$db->exec("UPDATE hosts SET hostPrinterLevel='2' WHERE hostID=$chosen");
$original = $rows($chosen)[0];

RemoteApplySchedule::configure(3, true, $config);
$run(static function (array $peer, string $path) use ($reader): string {
    if (strpos($path, 'printerAssignments') !== false || $path === RemotePrinterCatalog::PATH) {
        throw new \LogicException('A default schedule requested printer data.');
    }
    return $reader($peer, $path);
});
$t->check('an existing schedule keeps the previous behavior', $ids($chosen) === [42] && $audit() === 0);
try {
    RemoteApplySchedule::configure(3, true, ['hosts' => false, 'printerAssignments' => true] + $config);
    $t->check('the printer option requires hosts', false);
} catch (\RuntimeException $error) {
    $t->check('the printer option requires hosts', $error->getCode() === 400);
}
$config['printerAssignments'] = true;
RemoteApplySchedule::configure(3, true, $config);
$due();
$attempt = (int)$db->query('SELECT rasAttempt FROM remoteApplySchedules WHERE rasRemoteID=3')->fetchColumn();
$database = (string)$db->query('SELECT DATABASE()')->fetchColumn();
$other = efdConnect($database);
$lock = 'fog-apply:' . sha1($database . '/peer:3');
$other->prepare('SELECT GET_LOCK(?,0)')->execute([$lock]);
try {
    RemoteApplySchedule::runDue($reader);
} finally {
    $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
}
$t->check('the shared manual peer lock defers the worker', $audit() === 0 && $status()['attempt'] === $attempt);
$run();
$t->check('only the selected host gains a confirmed printer', $ids($chosen) === [42,41] && $ids($excluded) === []
    && $status()['summary']['printerChanges'] === 1 && $status()['summary']['printerPending'] === 1);
$b = $rows($chosen);
$t->check('the schedule preserves the local default, error and host printer level', $b[0] === $original
    && (int)$b[1][1] === 0 && (int)$b[1][2] === 1
    && (string)$db->query("SELECT hostPrinterLevel FROM hosts WHERE hostID=$chosen")->fetchColumn() === '2');
$t->check('the audit records the scheduled actor and the native assignment change',
    $audit() === 1 && 1 === (int)$db->query("SELECT COUNT(*) FROM auditLog JOIN auditChange ON acAuditID=alID
        WHERE alType='remote.printer.assignment' AND alAuthSource='schedule' AND alSubjectLabel='Chosen'
        AND acOldValue='42' AND acNewValue='42,41'")->fetchColumn());
$run();
$t->check('a repeat creates no assignment or audit duplicate', $ids($chosen) === [42,41] && $audit() === 1
    && $status()['summary']['printerChanges'] === 0);
$assignments[11] = [];
$run();
$t->check('source removal keeps all local associations', $ids($chosen) === [42,41] && $audit() === 1);
$db->exec("DELETE FROM printerAssoc WHERE paHostID=$chosen AND paPrinterID=41");
$assignments[11] = [31];
$run();
$t->check('a local removal requires a person even after a source removal and return', $ids($chosen) === [42]
    && $status()['summary']['printerPending'] === 1 && $audit() === 1);
$record = RemoteHostAssignments::fetch($read, $source, 'printer', 'Fixture export unsupported')[11];
$entries = [31 => ['name' => 'Shared printer', 'type' => 'Cups']];
$pin = static fn (): string => $peer['rsPin'];
$preview = RemoteHostPrinterApply::take(3, $source, 11, $record, $entries, $pin, '');
RemoteHostPrinterApply::take(3, $source, 11, $record, $entries, $pin, $preview['review']);
$t->check('a fresh manual confirmation restores an assignment', $ids($chosen) === [42,41] && $audit() === 2);

$sourceState['withheld'] = true;
$run();
$t->check('a list that the source does not share is not a success', $ids($chosen) === [42,41]
    && 1 === ($status()['summary']['printerWithheld'] ?? null) && $status()['status'] === 'review');
$sourceState['withheld'] = false;
$run();
$t->check('a shared list ends the review', 0 === $status()['summary']['printerWithheld'] && $status()['status'] === 'success');
// A person assigned printer 42 and takes it away. The source has it too.
$own = $rows($chosen)[0];
$db->exec("DELETE FROM printerAssoc WHERE paHostID=$chosen AND paPrinterID=42");
$assignments[11] = [31,32];
$run();
$t->check('a printer that a person assigned and removed stays removed', $ids($chosen) === [41]
    && $status()['summary']['printerPending'] === 1 && $audit() === 2);
$db->prepare('INSERT IGNORE INTO printerAssoc (paID,paHostID,paPrinterID,paIsDefault,paError)
    SELECT MIN(paID)-1,?,42,?,? FROM printerAssoc')->execute([$chosen, $own[1], $own[3]]);

$assignments[11] = [31,35];
$sourceState['capable'] = false;
$run();
$t->check('an older source is reported without touching assignments', $ids($chosen) === [42,41]
    && !empty($status()['summary']['printerAssignmentsUnsupported']));
$sourceState['capable'] = true;
$sourceState['incomplete'] = true;
$run();
$t->check('an incomplete list writes nothing', $ids($chosen) === [42,41] && $audit() === 2 && $status()['status'] === 'fault');
$sourceState['incomplete'] = false;
$sourceState['unreachable'] = true;
$run();
$t->check('an unreachable source leaves the worker eligible to retry', $ids($chosen) === [42,41] && $status()['enabled']);
$sourceState['unreachable'] = false;
$run(static function (array $peer, string $path) use ($db, $reader): string {
    if ($path === RemotePrinterCatalog::PATH) {
        $db->exec("UPDATE rolePermissions SET rpName='remoteserver.edit' WHERE rpRoleID=1 AND rpName='*'");
    }
    return $reader($peer, $path);
});
$t->check('permissions revoked during the read prevent the write', $ids($chosen) === [42,41] && $audit() === 2
    && !$status()['enabled'] && $status()['status'] === 'permission');
$db->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES
    (1,'host.view'),(1,'host.edit'),(1,'host.create'),(1,'group.edit'),(1,'group.create'),(1,'printer.view')");
$group = (int)$db->query("SELECT raoLocalID FROM remoteApplyObjects WHERE raoType='group' AND raoSourceID=21")->fetchColumn();
$db->exec("INSERT INTO sites (siteID,siteName) VALUES (9,'Fixture site')");
$db->exec('INSERT INTO siteUserMembers (sumSiteID,sumUserID) VALUES (9,1)');
$db->exec("INSERT INTO siteHostMembers (shmSiteID,shmHostID) VALUES (9,$chosen)");
$db->exec("INSERT INTO siteGroupMembers (sgmSiteID,sgmGroupID) VALUES (9,$group)");
$config['site'] = 9;
Authorization::resetCache();
RemoteApplySchedule::configure(3, true, $config);
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$deny = new \ArrayObject(['printer' => true]);
$hooks->register('OBJECT_SCOPE_CHECK', static function ($args) use ($deny): void {
    if ($deny['printer'] && $args['node'] === 'printer' && (int)$args['id'] === 45) {
        $args['allowed'] = false;
    }
});
$run();
$t->check('a printer outside the current scope stays pending', $ids($chosen) === [42,41] && $audit() === 2
    && $status()['summary']['printerPending'] === 1);
$deny['printer'] = false;
$run(static function (array $peer, string $path) use ($db, $reader): string {
    if ($path === RemotePrinterCatalog::PATH) {
        $db->exec('DELETE FROM remotePrinters WHERE rprSourceID=35');
    }
    return $reader($peer, $path);
});
$t->check('a mapping removed during the read cannot be used', $ids($chosen) === [42,41] && $audit() === 2
    && $status()['summary']['printerPending'] === 1);
$db->exec('DELETE FROM remotePrinters WHERE rprSourceID=35');
$link->execute([$source, 35, 45]);
$db->exec("CREATE TRIGGER reject_schedule_printer_audit BEFORE INSERT ON auditLog FOR EACH ROW
    BEGIN IF NEW.alType='remote.printer.assignment' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
$run();
$t->check('an audit failure rolls back the association and history', $ids($chosen) === [42,41] && $audit() === 2);
$db->exec('DROP TRIGGER reject_schedule_printer_audit');
$run();
$t->check('retry adds the printer after transient failures and revocations are resolved', $ids($chosen) === [42,41,45]
    && $audit() === 3 && $status()['status'] === 'success');
$assignments[11] = [31,35];
$db->exec("UPDATE remoteServers SET rsTokenCipher='replacement-cipher' WHERE rsID=3");
$run(static function (): string {
    throw new \LogicException('A schedule with a replaced token attempted a read.');
});
$t->check('token replacement pauses the old schedule before reading from the peer',
    !$status()['enabled'] && $status()['status'] === 'pairing' && $ids($chosen) === [42,41,45] && $audit() === 3);
$t->finish();
