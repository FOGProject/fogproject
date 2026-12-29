<?php
/**
 * Temporary maintenance host reservations and isolation (#3146).
 *
 * FOG_TEST_SERIAL: races a MAC write with a reservation held open for one second; CPU load can spread the two apart.
 *
 * PHP version 7.4+
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP maintenance host: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
use FOG\Audit\FleetStats;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\GroupAssociation;
use FOG\Items\Host;
use FOG\Items\MACAddressAssociation;
use FOG\Items\PowerManagement;
use FOG\Items\PrinterAssociation;
use FOG\Items\SoftwareAssociation;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\HostAutoLogoutManager;
use FOG\Managers\MACAddressAssociationManager;
use FOG\Managers\TaskManager;
use FOG\Net\FirmwareCache;
use FOG\Reports\Printer_Deployment;
use FOG\Router\Route;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\MaintenanceInventory;

FogTestHarness::boot('maintenance-host-db');
if (in_array($argv[1] ?? '', ['--reserve', '--start'], true)) {
    $dsn = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
    $connection = new \PDO(
        $dsn,
        getenv('FOG_TEST_USER') ?: 'root',
        (string)getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    namedUseDatabase($connection, $argv[2]);
    FogTestHarness::setStatic(PDODB::class, '_link', $connection);
    FogTestHarness::setStatic(FOGBase::class, 'DB', new PDODB());
    $tech = new User(10);
    echo 'ready' . ('--start' === $argv[1] ? ' ' . $connection->query('SELECT CONNECTION_ID()')->fetchColumn() : '') . "\n";
    fgets(STDIN);
    if ('--start' === $argv[1]) {
        MaintenanceInventory::start($tech, [$argv[3]], 'availability');
        echo "started\n";
        FogTestHarness::verdict();
    }
    try {
        Host::reserveMaintenance($tech, ['02:00:00:00:00:05']);
        echo "reserved\n";
    } catch (\RuntimeException $e) {
        if ($e->getCode() !== 409) {
            throw $e;
        }
        echo "conflict\n";
    }
    FogTestHarness::verdict();
}
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
foreach (['hostMaintenanceOnly', 'hostMaintenanceSiteID'] as $column) {
    if ($pdo->query("SHOW COLUMNS FROM hosts LIKE '$column'")->fetch()) {
        $pdo->exec("ALTER TABLE hosts DROP COLUMN $column");
    }
}
$pdo->exec("INSERT INTO hosts (hostName) VALUES ('registered'), ('pending')");
$pdo->exec("UPDATE hosts SET hostPending = 1 WHERE hostID = 2");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmDesc) VALUES "
    . "(1, '02:00:00:00:00:01', ''), (2, '02:00:00:00:00:02', '')");
// An update puts the new files in place before the schema step runs.
DatabaseManager::forgetTableColumns();
$early = false;
// Kept for the whole test: its destructor closes the shared connection.
$database = new PDODB();
try {
    $early = $database->transaction(static function (): bool {
        return (bool)(new Host(1))->set('description', 'before the step')->save()
            && (bool)(new MACAddressAssociation())->set('hostID', 1)->set('mac', '02:00:00:00:00:09')->save();
    });
} catch (\Throwable $e) {
    echo $e->getMessage() . "\n";
}
$t->check('a host and a MAC can be saved before the schema step runs', $early);
$pdo->exec("DELETE FROM hostMAC WHERE hmMAC = '02:00:00:00:00:09'");
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3146-maintenance-hosts.php';
for ($run = 0; $run < 2; ++$run) {
    DatabaseManager::forgetTableColumns();
    foreach ($step['run']() as $sql) {
        $pdo->exec($sql);
    }
}
$t->check('upgrade preserves registered and pending host markers', '0,0' === $pdo->query(
    'SELECT GROUP_CONCAT(hostMaintenanceOnly ORDER BY hostID) FROM hosts'
)->fetchColumn());
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (10, 'tech', 'x'), (11, 'other', 'x')");
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (10, 'inventory')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (29, 'Firmware Inventory', 'microchip')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (10, 'tasktype.29')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (10, 10)');
$tech = new User(10);
$other = new User(11);
$refused = static function (callable $work, int $code): bool {
    try {
        $work();
    } catch (\Exception $e) {
        return $e->getCode() === $code;
    }
    return false;
};
$reservation = static function () use ($tech): Host {
    return Host::reserveMaintenance($tech, ['02:00:00:00:00:03']);
};
$t->check('reservation is disabled by default', $refused($reservation, 403));
$pdo->exec("UPDATE globalSettings SET settingValue = '1' WHERE settingKey = '" . Host::MAINTENANCE_ENABLED . "'");
FOGBase::refreshSettingsCache();
$t->check('inventory permission is required', $refused(static function () use ($other): void {
    Host::reserveMaintenance($other, ['02:00:00:00:00:03']);
}, 403));
foreach (['02:00:00:00:00:01', '02:00:00:00:00:02'] as $owned) {
    $t->check('existing MAC refused: ' . $owned, $refused(static function () use ($tech, $owned): void {
        Host::reserveMaintenance($tech, ['02:00:00:00:00:09', $owned]);
    }, 409));
}
$host = $reservation();
$id = (int)$host->get('id');
$t->check('reservation is marked and unscoped when no sites exist', $host->isMaintenanceOnly()
    && $pdo->query("SELECT hostMaintenanceSiteID FROM hosts WHERE hostID = $id")->fetchColumn() === null);
$t->check('the same MAC cannot reserve a second host', $refused($reservation, 409));
$workers = [];
for ($worker = 0; $worker < 2; ++$worker) {
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--reserve', DATABASE_NAME],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process) || trim((string)fgets($pipes[1])) !== 'ready') {
        throw new \RuntimeException('Maintenance reservation worker failed to start.');
    }
    $workers[] = [$process, $pipes];
}
foreach ($workers as [, $pipes]) {
    fwrite($pipes[0], "reserve\n");
    fclose($pipes[0]);
}
$results = [];
foreach ($workers as [$process, $pipes]) {
    $results[] = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    $t->check('reservation worker exits successfully', proc_close($process) === 0);
}
sort($results);
$t->check('parallel same-MAC requests reserve only one host and leave no orphan',
    $results === ['conflict', 'reserved']
    && (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmMAC = '02:00:00:00:00:05'")->fetchColumn() === 1
    && (int)$pdo->query('SELECT count(*) FROM hosts WHERE hostMaintenanceOnly = 1')->fetchColumn() === 2);
$t->check('deployment admission refuses', $refused(static function () use ($host): void {
    $host->createImagePackage(new TaskType(TaskType::DEPLOY));
}, 0));
$t->check('group links are refused', $refused(static function () use ($id): void {
    (new GroupAssociation())->set('hostID', $id)->set('groupID', 1)->save();
}, 409));
$t->check('software assignment is refused', $refused(static function () use ($id): void {
    (new SoftwareAssociation())->set('hostID', $id)->set('softwareID', 1)->set('state', 'present')->save();
}, 409));
$t->check('a power schedule is refused', $refused(static function () use ($id): void {
    (new PowerManagement())->set('hostID', $id)->set('min', '0')->set('hour', '1')->set('action', 'shutdown')->save();
}, 409));
$t->check('a printer is refused', $refused(static function () use ($id): void {
    (new PrinterAssociation())->set('hostID', $id)->set('printerID', 1)->save();
}, 409));
$t->check('a batch of auto-logout rows is refused', $refused(static function () use ($id): void {
    (new HostAutoLogoutManager())->insertBatch(['hostID', 'time'], [[1, 5], [$id, 5]]);
}, 409));
$macID = (int)$pdo->query("SELECT hmID FROM hostMAC WHERE hmHostID = $id")->fetchColumn();
$t->check('the reserved native MAC cannot be moved to a regular host', $refused(static function () use ($macID): void {
    (new MACAddressAssociation($macID))->set('hostID', 1)->save();
}, 409));
$t->check('a regular host save cannot edit a reserved host', $refused(static function () use ($id): void {
    (new Host($id))->set('description', 'regular edit')->save();
}, 409));
$t->check('registered host saves are unchanged', (bool)(new Host(1))->set('description', 'saved')->save());
$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (20, 'one'), (21, 'two')");
SiteScope::forgetCaches();
$t->check('a scoped installation requires a configured site', $refused(static function () use ($tech): void {
    Host::reserveMaintenance($tech, ['02:00:00:00:00:04']);
}, 403));
$pdo->exec("UPDATE globalSettings SET settingValue = '20' WHERE settingKey = '" . Host::MAINTENANCE_SITE . "'");
FOGBase::refreshSettingsCache();
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (21, 10)');
SiteScope::forgetCaches();
$scoped = static function () use ($tech): Host {
    return Host::reserveMaintenance($tech, ['02:00:00:00:00:04']);
};
$t->check('technician from another site is refused', $refused($scoped, 403));
$pdo->exec('UPDATE siteUserMembers SET sumSiteID = 20 WHERE sumUserID = 10');
SiteScope::forgetCaches();
$scopedHost = $scoped();
$scopedID = (int)$scopedHost->get('id');
$t->check('site snapshot and native host membership are recorded',
    (int)$pdo->query("SELECT hostMaintenanceSiteID FROM hosts WHERE hostID = $scopedID")->fetchColumn() === 20
    && (int)$pdo->query("SELECT shmSiteID FROM siteHostMembers WHERE shmHostID = $scopedID")->fetchColumn() === 20);
Host::reapEndedMaintenance();
$t->check('fresh reservations survive reaping', (new Host($scopedID))->isValid());
$pdo->exec("UPDATE hosts SET hostCreateDate = '2000-01-01 00:00:00' WHERE hostMaintenanceOnly = 1");
// The first host cannot be removed: the others still are, and the caller hears of it.
$pdo->exec("CREATE TRIGGER keepFirst BEFORE DELETE ON hostMAC FOR EACH ROW"
    . " IF OLD.hmHostID = $id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'; END IF");
$failed = '';
try {
    Host::reapEndedMaintenance();
} catch (\RuntimeException $e) {
    $failed = $e->getMessage();
}
$t->check('one host that cannot be removed does not keep the others, and is reported by ID', 0 === strpos($failed, $id . ': ')
    && (new Host($id))->isValid() && !(new Host($scopedID))->isValid());
$pdo->exec('DROP TRIGGER keepFirst');
Host::reapEndedMaintenance();
Host::reapEndedMaintenance();
$t->check('the expired host and MAC are gone', !(new Host($scopedID))->isValid()
    && 0 === (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmHostID = $scopedID")->fetchColumn());
$t->check('the audit survives removal and records the site', 1 === (int)$pdo->query(
    "SELECT count(*) FROM auditLog WHERE alType = 'firmware.maintenance.expired' AND alSubjectID = 20"
)->fetchColumn());
$t->check('registered and pending hosts still exist', (new Host(1))->isValid() && (new Host(2))->isValid());

// T08 uses the same native MAC and site scope fixture.
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3146-maintenance-inventory.php';
$pdo->exec('ALTER TABLE tasks DROP COLUMN taskMaintenanceMode');
for ($run = 0; $run < 2; ++$run) {
    DatabaseManager::forgetTableColumns();
    foreach ($step['run']() as $sql) {
        $pdo->exec($sql);
    }
}
// A machine with fewer than 8 NICs leaves the script at its first absent NIC,
// so a field after that line is never sent. The fields are the ones that every
// chain of the menu itself sends.
$menuClass = new \ReflectionClass(\FOG\Boot\IpxeBootMenu::class);
$chainParams = $menuClass->getMethod('_chainParams');
if (PHP_VERSION_ID < 80100) {
    $chainParams->setAccessible(true);
}
$fields = preg_grep('/^param /', $chainParams->invoke($menuClass->newInstanceWithoutConstructor(), [], false));
$inventoryFields = array_diff($fields, [
    // Model deployment uses these fields before registration. The installed
    // maintenance entries hand the request to FOS for the inventory instead.
    'param sysversion ${smbios/1.6.0}',
    'param mbproductname ${smbios/2.5.0}',
]);
$t->check('the menu chain names the platform and the serial number', in_array('param platform ${platform}', $fields, true)
    && in_array('param sysserial ${serial}', $fields, true));
foreach (['inventory', 'availability'] as $mode) {
    $script = (string)$pdo->query("SELECT pxeParams FROM pxeMenu WHERE pxeName = 'fog.fwmaintenance.$mode'")->fetchColumn();
    $sent = explode("\n", (string)strstr($script, 'isset ${net1/mac}', true));
    $t->check("the $mode entry sends every field before the first NIC line, missing: "
        . implode(', ', array_diff($inventoryFields, $sent)), !array_diff($inventoryFields, $sent)
        && in_array('param fwtype maintenance-' . $mode, $sent, true));
}
FOGBase::refreshSettingsCache();
$t->check('both read-only operations start disabled',
    !MaintenanceInventory::enabled('inventory') && !MaintenanceInventory::enabled('availability'));
$pdo->exec("UPDATE globalSettings SET settingValue = '1' WHERE settingKey = 'FOG_FIRMWARE_MAINTENANCE_AVAILABILITY'");
FOGBase::refreshSettingsCache();
$t->check('availability switch is independent of inventory', MaintenanceInventory::enabled('availability')
    && !MaintenanceInventory::enabled('inventory'));
$t->check('pending host firmware task is refused with sites enabled', $refused(static function () use ($tech): void {
    MaintenanceInventory::start($tech, ['02:00:00:00:00:02'], 'availability');
}, 409));
$t->check('firmware update mode is unavailable', $refused(static function () use ($tech): void {
    MaintenanceInventory::start($tech, ['02:00:00:00:00:06'], 'update');
}, 403));
$uuid = 'b7ff3377-ca7f-4d04-86de-969c3a97b6ff';
$pdo->exec("INSERT INTO inventory (iHostID, iSystemUUID) VALUES (1, '$uuid')");
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (21, 1)');
$mac = '02:00:00:00:00:06';
[$host, $task, $proof, $warn] = MaintenanceInventory::start($tech, [$mac], 'availability', ['sysuuid' => $uuid]);
$t->check('a duplicate SMBIOS in another site is recorded without resolving the temporary MAC to it or warning the caller',
    !$warn && (int)$host->get('id') !== 1 && 'registered' === (new Host(1))->get('name')
    && 1 === (int)$pdo->query("SELECT count(*) FROM auditLog WHERE alType = 'firmware.maintenance.duplicate-smbios' AND alSubjectID = 20")->fetchColumn());
$t->check('admission queues a native type 29 task bound to the temporary host and boot MAC',
    $host->isMaintenanceOnly() && (int)$task->get('typeID') === TaskType::FIRMWARE_INVENTORY
    && (int)$task->get('hostID') === (int)$host->get('id') && $task->get('mac') === $mac
    && !hash_equals((string)$task->get('tokenHash'), $proof)
    && MaintenanceInventory::mode($task) === 'availability');
$t->check('native boot proof matches a queued task by MAC', BootToken::taskForMaintenance($host, $mac, $proof) !== null);
$t->check('wrong boot MAC and wrong proof are refused',
    BootToken::taskForMaintenance($host, '02:00:00:00:00:07', $proof) === null
    && BootToken::taskForMaintenance($host, $mac, str_repeat('0', 64)) === null);
$t->check('normal task save cannot change temporary work', $refused(static function () use ($task): void {
    $task->set('name', 'ordinary edit')->save();
}, 409));
$report = '{"Devices":[{"DeviceId":"' . str_repeat('a', 40) . '","Name":"Device","Version":"1.0"}]}';
$t->check('unchecked availability cannot report', MaintenanceInventory::report($mac, $proof, $report, 'metadata-unavailable') === 403);
$t->check('native check-in transitions temporary work', $task->taskCheckIn()
    && $task->saveLive(['stateID' => TaskState::getProgressState()]));
$t->check('the scoped report stores read-only firmware inventory', MaintenanceInventory::report(
    $mac, $proof, $report, 'metadata-unavailable'
) === 200 && (int)$pdo->query('SELECT count(*) FROM hostFirmware WHERE hfHostID = ' . (int)$host->get('id'))->fetchColumn() === 1);
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_FIRMWARECACHE_OFFLINE', '1')");
FOGBase::refreshSettingsCache();
$cache = new FirmwareCache(FOG_CACHE_DIR, static function (): int {
    throw new \RuntimeException('Offline metadata must stay local.');
});
$t->check('an absent offline metadata pair refuses', $cache->openMaintenanceMetadata($mac, 'firmware.xml.zst', $proof) === null);
foreach (['firmware.xml.zst', 'firmware.xml.zst.jcat'] as $file) {
    file_put_contents(FOG_CACHE_DIR . '/' . $file, 'fixture ' . $file);
}
$served = $cache->openMaintenanceMetadata($mac, 'firmware.xml.zst', $proof);
$t->check('an active availability attempt can read the local metadata', is_resource($served)
    && stream_get_contents($served) === 'fixture firmware.xml.zst');
if (is_resource($served)) {
    fclose($served);
}
$t->check('wrong proof cannot read even warm metadata',
    $cache->openMaintenanceMetadata($mac, 'firmware.xml.zst', str_repeat('0', 64)) === null);
$t->check('even a valid active availability proof cannot request a CAB',
    $cache->openMaintenanceMetadata($mac, 'example.cab', $proof) === null);
$t->check('temporary records are absent from ordinary host lists and pickers',
    !in_array((int)$host->get('id'), array_map('intval', Route::getIds('host')), true)
    && !in_array((int)$host->get('id'), array_map('intval', array_column(Route::getNames('host'), 'id')), true));
$pdo->exec("UPDATE hostMAC SET hmPrimary = 1 WHERE hmHostID = 1");
$t->check('a late regular write cannot upsert the temporary MAC or save the host', $refused(
    static function () use ($mac): void {
        (new Host(1))->set('description', 'late-register')->set('mac', $mac)->save();
    },
    409
) && 0 === (int)$pdo->query("SELECT count(*) FROM hosts WHERE hostDesc = 'late-register'")->fetchColumn());
$t->check('the maintenance MAC stays unavailable to agent enrollment', Host::hasReservedMacs([$mac]));
$t->check('site removal refuses a site holding a reservation', $refused(static function (): void {
    Host::assertSitesWithoutMaintenance([20]);
}, 409));
$pdo->exec("UPDATE globalSettings SET settingValue = '21' WHERE settingKey = '" . Host::MAINTENANCE_SITE . "'");
FOGBase::refreshSettingsCache();
$t->check('an existing token cannot cross a serving site change', BootToken::taskForMaintenance($host, $mac, $proof) === null);
$pdo->exec("UPDATE globalSettings SET settingValue = '20' WHERE settingKey = '" . Host::MAINTENANCE_SITE . "'");
FOGBase::refreshSettingsCache();
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (12, 'administrator', 'x')");
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (12, 'admin')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (12, '*')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (12, 12)');
$admin = new User(12);
$t->check('an administrator must reach the reservation site before release',
    !Host::releaseMaintenance($admin, (int)$host->get('id')));
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (20, 12)');
SiteScope::forgetCaches();
$adminRows = Host::maintenanceReservations($admin);
$t->check('the scoped maintenance view keeps the explicit unavailable result', count($adminRows) === 1
    && $adminRows[0]['reportStatus'] === 'firmware.maintenance.metadata-unavailable');
$t->check('an inventory technician cannot release a reservation', $refused(static function () use ($tech, $host): void {
    Host::releaseMaintenance($tech, (int)$host->get('id'));
}, 403));
$t->check('an administrator cannot release a live task', $refused(static function () use ($admin, $host): void {
    Host::releaseMaintenance($admin, (int)$host->get('id'));
}, 409));
$task->saveLive(['stateID' => TaskState::getCompleteState()]);
$t->check('completed boot proof can acknowledge a lost checkout only',
    MaintenanceInventory::requestTask($mac, $proof, (int)TaskState::getCompleteState()) !== null
    && MaintenanceInventory::requestTask($mac, $proof) === null);
$t->check('administrator releases the ended reservation and the audit remains',
    Host::releaseMaintenance($admin, (int)$host->get('id')) && !Host::hasReservedMacs([$mac])
    && 1 === (int)$pdo->query("SELECT count(*) FROM auditLog WHERE alType = 'firmware.maintenance.released' AND alSubjectID = 20")->fetchColumn());
$pdo->exec('DELETE FROM tasks');

// The boot line is built before the commit: a fault there leaves nothing.
$mac = '02:00:00:00:00:10';
$start = static function (string $mac, ?callable $prepare = null) use ($tech): array {
    return MaintenanceInventory::start($tech, [$mac], 'availability', [], $prepare);
};
$seen = 0;
try {
    $start($mac, static function (Host $host, Task $task) use (&$seen): void {
        $seen = (int)$host->get('id') * (int)$task->get('id');
        throw new \Error('fixture');
    });
} catch (\Error $e) {
    // The menu turns it into its message.
}
$t->check('a fault while the boot line is built leaves no host, MAC or task', $seen > 0
    && !Host::hasReservedMacs([$mac]) && 0 === (int)$pdo->query('SELECT count(*) FROM tasks')->fetchColumn());

/*
 * A regular write of an additional MAC against a reservation that is not
 * committed yet. The writer cannot see it, so its own check passes. A trigger
 * holds the reservation open. The writer must then be refused: an upsert took
 * the MAC, and with it the task, from the temporary host.
 */
$pdo->exec('CREATE TRIGGER slowTask AFTER INSERT ON tasks FOR EACH ROW DO SLEEP(1)');
$writers = [
    'addMAC' => static function (string $mac): void {
        (new Host(1))->addMAC([$mac]);
    },
    'addPendMAC' => static function (string $mac): void {
        (new Host(1))->addPendMAC($mac);
    },
    'insertBatch' => static function (string $mac): void {
        (new MACAddressAssociationManager())->insertBatch(['hostID', 'mac'], [[1, '02:00:00:00:00:1f'], [1, $mac]]);
    },
    'a saved MACAddressAssociation' => static function (string $mac): void {
        (new MACAddressAssociation())->set('hostID', 1)->set('mac', $mac)->save();
    },
];
$at = 0x20;
foreach ($writers as $label => $write) {
    $mac = sprintf('02:00:00:00:00:%02x', $at++);
    $process = proc_open(
        [PHP_BINARY, __FILE__, '--start', DATABASE_NAME, $mac],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes
    );
    if (!is_resource($process) || 1 !== sscanf((string)fgets($pipes[1]), 'ready %d', $connection)) {
        throw new \RuntimeException('Maintenance start worker failed to start.');
    }
    fwrite($pipes[0], "start\n");
    fclose($pipes[0]);
    $open = false;
    for ($until = microtime(true) + 10; !$open && microtime(true) < $until; usleep(20000)) {
        $open = 'User sleep' === $pdo->query(
            "SELECT STATE FROM information_schema.PROCESSLIST WHERE ID = $connection"
        )->fetchColumn();
    }
    $conflict = $refused(static function () use ($write, $mac): void {
        $write($mac);
    }, 409);
    $started = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($process);
    $owner = $pdo->query("SELECT hostMaintenanceOnly FROM hosts JOIN hostMAC ON hmHostID = hostID WHERE hmMAC = '$mac'")->fetchColumn();
    $t->check("$label cannot take a MAC from an open reservation: " . json_encode([$open, $conflict, $started, $owner]),
        $open && $conflict && 'started' === $started && 1 === (int)$owner);
}
$t->check('a refused batch stores none of its MACs', 0 === (int)$pdo->query(
    "SELECT count(*) FROM hostMAC WHERE hmMAC = '02:00:00:00:00:1f'"
)->fetchColumn());
$pdo->exec('DROP TRIGGER slowTask');
$t->check('additional MACs of a regular host are still stored', (new Host(1))->addMAC(['02:00:00:00:00:1f']) instanceof Host
    && 1 === (int)$pdo->query("SELECT hmHostID FROM hostMAC WHERE hmMAC = '02:00:00:00:00:1f'")->fetchColumn());
// The reservation can end between the 409 and the second look: one more try.
foreach ([1 => true, 2 => false] as $conflicts => $stored) {
    $writer = new class(1) extends Host {
        /** @var int How many of the next writes meet a reservation. */
        public $conflicts = 0;
        /** @var int */
        public $writes = 0;

        public function addMAC($addArray)
        {
            if (++$this->writes <= $this->conflicts) {
                throw new \RuntimeException('fixture', 409);
            }
            return parent::addMAC($addArray);
        }
    };
    $writer->conflicts = $conflicts;
    $mac = '02:00:00:00:00:2' . (7 + $conflicts);
    $threw = $refused(static function () use ($writer, $mac): void {
        $writer->addUnreservedMacs([$mac]);
    }, 409);
    $t->check("a write that meets $conflicts ended reservation(s) is tried twice and " . ($stored ? 'stores the MAC' : 'then refused'),
        2 === $writer->writes && $threw === !$stored
        && (int)$stored === (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmHostID = 1 AND hmMAC = '$mac'")->fetchColumn());
}
$pdo->exec('DELETE FROM hostMAC WHERE hmHostID IN (SELECT hostID FROM hosts WHERE hostMaintenanceOnly = 1)');
$pdo->exec('DELETE FROM hosts WHERE hostMaintenanceOnly = 1');
$pdo->exec('DELETE FROM tasks');

/*
 * The end. Each host has one task: [state, checked in, started or ended this
 * many hours ago, has a report, is kept]. FOG runs the two sweeps in this order.
 */
$pdo->exec("INSERT INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (7, 'No Report', '', 7, 'x')");
$cases = [
    'a queued task that is 23 hours old' => [1, false, 23, false, true],
    'a queued task that never started for 25 hours' => [1, false, 25, false, false],
    'a queued task that checked in once, 23 hours ago' => [1, true, 23, false, true],
    'a queued task that checked in once, 25 hours ago' => [1, true, 25, false, false],
    'a running task that checked in 23 hours ago' => [3, true, 23, false, true],
    'a running task that checked in 25 hours ago' => [3, true, 25, false, false],
    // It ends, and its report is there to read for the usual day.
    'a running task with a report that checked in 25 hours ago' => [3, true, 25, true, true],
    'a completed task for the first 24 hours' => [4, true, 23, true, true],
    'a completed task after 24 hours' => [4, true, 25, true, false],
    'a canceled task with no report' => [5, false, 0, false, false],
    'a failed task with no report' => [6, true, 0, false, false],
    'a failed task with a report, for the first 24 hours' => [6, true, 23, true, true],
    'a failed task with a report, after 24 hours' => [6, true, 25, true, false],
];
$hosts = [];
$at = 0x30;
$webhooks = (int)$pdo->query("SELECT count(*) FROM webhookEvents WHERE wevWireName LIKE 'host.%'")->fetchColumn();
foreach ($cases as $label => $case) {
    [$state, $checkedIn, $hours, $report] = $case;
    [$host, $task] = $start(sprintf('02:00:00:00:00:%02x', $at++));
    $hosts[$label] = (int)$host->get('id');
    $when = FOGBase::niceDate("-$hours hours")->format('Y-m-d H:i:s');
    $pdo->prepare('UPDATE tasks SET taskStateID = ?, taskCheckIn = ?, taskCreateTime = ?, taskStateChangedTime = ? WHERE taskID = ?')
        ->execute([$state, $checkedIn ? $when : null, $when, $state > 3 ? $when : null, (int)$task->get('id')]);
    if ($report) {
        $pdo->prepare("INSERT INTO hostFirmware (hfHostID, hfDeviceID, hfName) VALUES (?, ?, 'Device')")
            ->execute([$hosts[$label], str_repeat('b', 40)]);
    }
}
$t->check('a temporary host sends no host webhook', $webhooks === (int)$pdo->query(
    "SELECT count(*) FROM webhookEvents WHERE wevWireName LIKE 'host.%'"
)->fetchColumn());

// The hosts are in no report either. A report shows the hosts that its reader
// may see (#3414), so an administrator reads it.
FogTestHarness::setStatic('FOGBase', 'FOGUser', $admin);
$window = [new \DateTime('-2 days'), new \DateTime('+1 day')];
$pdo->exec("UPDATE hosts SET hostPrinterLevel = '1'");
$report = (new \ReflectionClass(Printer_Deployment::class))->newInstanceWithoutConstructor();
$printerRows = new \ReflectionMethod($report, 'reportRows');
if (PHP_VERSION_ID < 80100) {
    $printerRows->setAccessible(true);
}
$printers = json_encode($printerRows->invoke($report));
$t->check('the printer report holds the regular hosts only', false !== strpos($printers, 'registered')
    && false === strpos($printers, 'fw-'));
$names = array_column(FleetStats::hosts(...$window), 'hostName');
sort($names);
$t->check('the fleet report lists and counts the regular hosts only: ' . implode(',', $names), ['pending', 'registered'] === $names
    && 2 === FleetStats::totals(...$window)['hosts']
    && 2 === (int)array_sum(array_column(FleetStats::ageBuckets(...$window), 'count')));

$ended = (new TaskManager())->reapSilentHostless();
$t->check('only the task that never started ends', 1 === count($ended) && 7 === (int)$pdo->query(
    'SELECT taskStateID FROM tasks WHERE taskHostID = ' . $hosts['a queued task that never started for 25 hours']
)->fetchColumn());
$t->check('its log row names the host', 1 === (int)$pdo->query(
    "SELECT count(*) FROM taskLog WHERE logType = 'error' AND logHostID = "
    . $hosts['a queued task that never started for 25 hours']
)->fetchColumn());
Host::reapEndedMaintenance();
foreach ($cases as $label => $case) {
    $id = $hosts[$label];
    $kept = [
        (int)$pdo->query("SELECT count(*) FROM hosts WHERE hostID = $id")->fetchColumn(),
        (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmHostID = $id")->fetchColumn(),
    ];
    $t->check($label . ($case[4] ? ' keeps' : ' releases') . ' the host and the MAC', $kept === ($case[4] ? [1, 1] : [0, 0]));
}
$ended = $pdo->query('SELECT taskHostID, taskStateID FROM tasks')->fetchAll(\PDO::FETCH_KEY_PAIR);
$silent = [
    'a queued task that checked in once, 25 hours ago',
    'a running task that checked in 25 hours ago',
    'a running task with a report that checked in 25 hours ago',
];
$states = [];
foreach ($silent as $label) {
    $states[] = (int)($ended[$hosts[$label]] ?? 0);
}
$t->check('a silent read-only task ends as No Report: ' . json_encode($states), [7, 7, 7] === $states);
$events = $pdo->query("SELECT alType, COUNT(*) FROM auditLog WHERE alType LIKE 'firmware.maintenance.abandoned%' GROUP BY alType")
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check('and its audit row does not speak of a write: ' . json_encode($events),
    ['firmware.maintenance.abandoned' => 3] === array_map('intval', $events));

/*
 * A shared adapter: a temporary host has its MAC, and a registered computer
 * reports it next to its own MAC. One host for each MAC, all of them primary.
 */
$pdo->exec('DELETE FROM hostMAC');
$pdo->exec('DELETE FROM hosts WHERE hostMaintenanceOnly = 1');
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostMaintenanceOnly, hostMaintenanceSiteID) VALUES "
    . "(700, 'pc-a', 0, NULL), (701, 'pc-b', 0, NULL), "
    . "(710, 'fw-own', 1, 20), (711, 'fw-other', 1, 21), (712, 'fw-null', 1, NULL)");
$macOf = [700 => '02:00:00:00:70:00', 701 => '02:00:00:00:70:01', 710 => '02:00:00:00:71:00', 711 => '02:00:00:00:71:01'];
foreach ($macOf as $id => $mac) {
    $pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES ($id, '$mac', 1)");
}
$found = static function (int ...$ids) use ($macOf): string {
    $list = [];
    foreach ($ids as $id) {
        $list[] = $macOf[$id];
    }
    try {
        (new \FOG\Managers\HostManager())->getHostByMacAddresses($list);
    } catch (\Exception $e) {
        return false !== strpos($e->getMessage(), 'suspected true host') ? 'tie' : $e->getMessage();
    }
    return (string)FogTestHarness::getStatic('FOGBase', 'Host')->get('id');
};
$lookups = [
    'a regular and a temporary host: the regular one' => ['700', $found(700, 710)],
    'in either order' => ['700', $found(710, 700)],
    'two temporary hosts and a regular one: the regular one' => ['700', $found(710, 711, 700)],
    'a temporary host alone keeps its result' => ['710', $found(710)],
    'two regular hosts that tie are still an error' => ['tie', $found(700, 701)],
    'a temporary host does not change that error' => ['tie', $found(700, 710, 701)],
    'two temporary hosts that tie are still an error' => ['tie', $found(710, 711)],
];
$pdo->exec("UPDATE hostMAC SET hmPrimary = 0 WHERE hmHostID = 700");
$lookups['a regular host found by a second MAC only still wins'] = ['700', $found(700, 710)];
$pdo->exec("UPDATE hostMAC SET hmPrimary = 1 WHERE hmHostID = 700");
// The column list is kept for the request, so the read of the marker fails.
DatabaseManager::tableColumns('hosts');
$pdo->exec('ALTER TABLE hosts CHANGE hostMaintenanceOnly markerGone tinyint(1) NOT NULL DEFAULT 0');
$lookups['temporary hosts that cannot be read: as before'] = ['tie', $found(700, 710)];
$pdo->exec('ALTER TABLE hosts CHANGE markerGone hostMaintenanceOnly tinyint(1) NOT NULL DEFAULT 0');
foreach ($lookups as $label => [$want, $got]) {
    $t->check("MAC lookup, $label: $got", $want === $got);
}

/*
 * The Firmware page: a release that only a temporary host is offered. Each
 * version is one release: [the hosts it is offered to, is it decided].
 */
$pdo->exec('DELETE FROM firmwareOffer');
$pdo->exec('DELETE FROM firmwareDecision');
$pdo->exec("INSERT INTO sites (siteID, siteName, siteCatchAll) VALUES (30, 'all', 1)");
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (14, 'everywhere', 'x'), (15, 'site-less', 'x')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (30, 14)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (20, 700), (21, 701), (20, 710), (21, 711)');
$releases = [
    'own' => [[710], false],
    'other' => [[711], false],
    'null' => [[712], false],
    'own+regular' => [[710, 700], false],
    'own+regular-other' => [[710, 701], false],
    'decided-own' => [[710], true],
    'decided-other' => [[711], true],
    'decided-regular-other' => [[701], true],
    'decided-both-other' => [[701, 711], true],
    'decided-nowhere' => [[], true],
];
foreach ($releases as $version => [$offered, $decided]) {
    foreach ($offered as $id) {
        $pdo->prepare("INSERT INTO firmwareOffer (foHostID, foDeviceID, foGuids, foName, foPlugin, foVersion, foCab) "
            . "VALUES (?, 'd', 'g1', 'BIOS', 'uefi_capsule', ?, 'x.cab')")->execute([$id, $version]);
    }
    if ($decided) {
        $pdo->prepare("INSERT INTO firmwareDecision (fdGuid, fdVersion, fdCab, fdName, fdState, fdUser, fdDate) "
            . "VALUES ('g1', ?, 'x.cab', 'BIOS', 'approved', 'boss', '2026-12-01 10:00:00')")->execute([$version]);
    }
}
// No '*' by default: the page needs no more than the right to see it.
$listFor = static function (int $userID, array $can = ['firmware.view', 'host.view']): array {
    SiteScope::forgetCaches();
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User($userID));
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [$userID => $can]);
    $scope = \FOG\Router\RouteQuery::_andWhere(
        \FOG\Auth\Authorization::scopedObjectWhere('host', '`firmwareOffer`.`foHostID`'),
        Host::regularHostWhere('`firmwareOffer`.`foHostID`')
    );
    $out = [];
    foreach (\FOG\Util\FirmwareApproval::scopedGroups($scope) as $group) {
        $out[$group['version']] = $group['hosts'] . $group['user'];
    }
    ksort($out);
    return $out;
};
$wanted = [
    'a user with no site limit sees every release, and no temporary host is counted' => [14, [
        'decided-both-other' => '1boss', 'decided-nowhere' => '0boss', 'decided-other' => '0boss', 'decided-own' => '0boss',
        'decided-regular-other' => '1boss', 'null' => '0', 'other' => '0', 'own' => '0', 'own+regular' => '1',
        'own+regular-other' => '1',
    ]],
    'a user of site 20 sees the releases of its own temporary host, and no approver of another site' => [12, [
        'decided-nowhere' => '0boss', 'decided-other' => '0', 'decided-own' => '0boss', 'own' => '0', 'own+regular' => '1',
        'own+regular-other' => '0',
    ]],
    'a user with no site sees no release of a temporary host' => [15, [
        'decided-nowhere' => '0boss', 'decided-other' => '0', 'decided-own' => '0',
    ]],
];
foreach ($wanted as $label => [$userID, $want]) {
    $got = $listFor($userID);
    $t->check("Firmware page, $label: " . json_encode($got), $want === $got);
}
$got = $listFor(12, ['*']);
$t->check('Firmware page, an administrator with a site sees what a user with no limit sees: ' . json_encode($got),
    $wanted['a user with no site limit sees every release, and no temporary host is counted'][1] === $got);
$pdo->exec('ALTER TABLE siteUserMembers CHANGE sumSiteID siteGone int');
$got = $listFor(12);
$pdo->exec('ALTER TABLE siteUserMembers CHANGE siteGone sumSiteID int');
$t->check('Firmware page, sites that cannot be read show no release of a temporary host: ' . json_encode($got),
    [] === array_intersect(array_keys($got), ['own', 'other', 'null', 'own+regular']));
// The Approve action takes the key of the page.
$listFor(14);
$key = \FOG\Util\FirmwareApproval::groupKey(['g1'], 'own');
$t->check('and the release of a temporary host can be approved', 1 === \FOG\Util\FirmwareApproval::apply(
    'approved',
    [$key],
    'boss',
    '2026-12-02 10:00:00'
) && 1 === (int)$pdo->query("SELECT COUNT(*) FROM firmwareDecision WHERE fdVersion = 'own' AND fdState = 'approved'")->fetchColumn());
// The hosts that a deleted hardware model announces (HardwareModel::releaseHosts()).
$pdo->exec("INSERT INTO hardwareModels (hwmID, hwmName) VALUES (77, 'model')");
$pdo->exec('UPDATE hosts SET hostHardwareModelID = 77 WHERE hostID IN (700, 710)');
$t->check('a deleted hardware model announces no temporary host', [700] === \FOG\Items\HardwareModel::modelHostIDs([77]));
// With no site at all, nobody has a limit.
$pdo->exec('DELETE FROM sites');
$got = $listFor(15);
$t->check('Firmware page, a server with no sites lists every release: ' . json_encode(array_keys($got)), 10 === count($got));
$t->finish();
