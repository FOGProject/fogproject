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
use FOG\Items\GroupAssociation;
use FOG\Items\Host;
use FOG\Items\TaskType;
use FOG\Items\User;

FogTestHarness::boot('maintenance-host-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $pdo->exec($table['create']);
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
$t->check('normal task admission refuses', $refused(static function () use ($host): void {
    $host->createImagePackage(new TaskType(TaskType::FIRMWARE_INVENTORY));
}, 0));
$t->check('group links are refused', $refused(static function () use ($id): void {
    (new GroupAssociation())->set('hostID', $id)->set('groupID', 1)->save();
}, 409));
$t->check('a host save cannot clear the marker', $refused(static function () use ($id): void {
    (new Host($id))->set('maintenanceOnly', 0)->save();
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
$t->check('site snapshot and native host membership are recorded', (int)$scopedHost->get('maintenanceSiteID') === 20
    && (int)$pdo->query("SELECT shmSiteID FROM siteHostMembers WHERE shmHostID = $scopedID")->fetchColumn() === 20);
Host::reapIdleMaintenance();
$t->check('fresh reservations survive reaping', (new Host($scopedID))->isValid());
$pdo->exec("UPDATE hosts SET hostCreateDate = '2000-01-01 00:00:00' WHERE hostMaintenanceOnly = 1");
Host::reapIdleMaintenance();
Host::reapIdleMaintenance();
$t->check('the expired host and MAC are gone', !(new Host($scopedID))->isValid()
    && 0 === (int)$pdo->query("SELECT count(*) FROM hostMAC WHERE hmHostID = $scopedID")->fetchColumn());
$t->check('the audit survives removal and records the site', 1 === (int)$pdo->query(
    "SELECT count(*) FROM auditLog WHERE alType = 'firmware.maintenance.expired' AND alSubjectID = 20"
)->fetchColumn());
$t->check('registered and pending hosts still exist', (new Host(1))->isValid() && (new Host(2))->isValid());
$t->finish();
