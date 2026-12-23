<?php
/**
 * Temporary maintenance host reservations and isolation (#3146).
 *
 * PHP version 7.4+
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP maintenance host: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/named-schema-db.php';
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
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\HostAutoLogoutManager;

FogTestHarness::boot('maintenance-host-db');
if (($argv[1] ?? '') === '--reserve') {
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
    echo "ready\n";
    fgets(STDIN);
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
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (29, 'Firmware Inventory', '')");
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
Host::reapIdleMaintenance();
$t->check('fresh reservations survive reaping', (new Host($scopedID))->isValid());
$pdo->exec("UPDATE hosts SET hostCreateDate = '2000-01-01 00:00:00' WHERE hostMaintenanceOnly = 1");
// The first host cannot be removed: the others still are, and the caller hears of it.
$pdo->exec("CREATE TRIGGER keepFirst BEFORE DELETE ON hostMAC FOR EACH ROW"
    . " IF OLD.hmHostID = $id THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'; END IF");
$failed = '';
try {
    Host::reapIdleMaintenance();
} catch (\RuntimeException $e) {
    $failed = $e->getMessage();
}
$t->check('one host that cannot be removed does not keep the others, and is reported by ID', 0 === strpos($failed, $id . ': ')
    && (new Host($id))->isValid() && !(new Host($scopedID))->isValid());
$pdo->exec('DROP TRIGGER keepFirst');
Host::reapIdleMaintenance();
Host::reapIdleMaintenance();
$t->check('the expired host and MAC are gone', !(new Host($scopedID))->isValid()
    && 0 === (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmHostID = $scopedID")->fetchColumn());
$t->check('the audit survives removal and records the site', 1 === (int)$pdo->query(
    "SELECT count(*) FROM auditLog WHERE alType = 'firmware.maintenance.expired' AND alSubjectID = 20"
)->fetchColumn());
$t->check('registered and pending hosts still exist', (new Host(1))->isValid() && (new Host(2))->isValid());
$t->finish();
