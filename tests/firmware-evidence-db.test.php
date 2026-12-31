<?php
/** Persist the paired FOS evidence in a synthetic Core database. */

use FOG\Audit\Retention;
use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Items\TaskState;
use FOG\Items\User;
use FOG\Util\FirmwareUpdateHistory;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware evidence DB: FOG_TEST_DSN not set\n";
    exit(0);
}

FogTestHarness::boot('firmware-evidence-db');
FogTestHarness::fakeDb();
$db = wsafeSetup();
apiRouteBindRealDb($db);
$pdo = wsafePdo($db);
$t = new FogChecks();
$source = getenv('FOG_TEST_FIRMWARE_RESULT');
$components = $source === false ? [
    ['device' => str_repeat('a', 40), 'name' => 'Controller A', 'previous' => '1.0',
        'target' => '2.0', 'checked' => '2.0', 'result' => 'updated', 'reason' => '', 'time' => time()],
    ['device' => str_repeat('b', 40), 'name' => 'Controller B', 'previous' => '3.0',
        'target' => '4.0', 'checked' => '3.0', 'result' => 'failed', 'reason' => 'mismatch', 'time' => time()],
] : json_decode((string)file_get_contents($source), true)['components'];
$pack = static function (array $rows): string {
    return base64_encode(json_encode(['version' => 1, 'components' => $rows]));
};
$final = FirmwareUpdateHistory::parse($pack($components), false);
$t->check('the mixed result is readable by Core', is_array($final) && count($final) >= 2);
$firstPass = array_map(static function (array $entry): array {
    return $entry['result'] === 'failed'
        ? ['result' => 'pending', 'checked' => '', 'reason' => 'staged'] + $entry
        : $entry;
}, $components);
$pending = FirmwareUpdateHistory::parse($pack($firstPass), true);
if ($final === null || $pending === null) {
    $t->finish();
    exit(1);
}
FirmwareUpdateHistory::save(42, 7, $pending);
$t->check('Core stores a staged pending component before terminalization', (int)$pdo->query(
    "SELECT COUNT(*) FROM firmwareUpdateResult WHERE taskID = 42 AND result = 'pending' AND endedAt IS NULL"
)->fetchColumn() > 0);
FirmwareUpdateHistory::save(42, 7, $final);
FirmwareUpdateHistory::end([42], (int)TaskState::getCompleteState());
$t->check('Core can acknowledge the exact paired checkout after closing it',
    FirmwareUpdateHistory::matches(42, $final));
$t->check('both verified and failed components are retained',
    (int)$pdo->query("SELECT COUNT(DISTINCT result) FROM firmwareUpdateResult WHERE taskID = 42 AND result IN ('updated','failed')")->fetchColumn() === 2);
FirmwareUpdateHistory::save(43, 7, $pending);
FirmwareUpdateHistory::end([43], (int)TaskState::getCancelledState());
$t->check('cancellation resolves pending entries and retains successful first-pass evidence', (int)$pdo->query(
    "SELECT COUNT(DISTINCT result) FROM firmwareUpdateResult WHERE taskID = 43 AND endedAt IS NOT NULL AND result IN ('updated', 'unverified')"
)->fetchColumn() === 2);

$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (7, 'visible')");
$pdo->exec("INSERT INTO sites (siteID, siteName, siteCatchAll) VALUES (1, 'north', NULL), (2, 'south', NULL), (3, 'all', 1)");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 1), (3, 2)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1, 7)');
$pdo->exec("INSERT INTO roles (rID, rName) VALUES (1, 'host reader'), (2, 'history reader')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID, rpName) VALUES (1, 'host.view'), (2, 'host.view'), (2, 'task.view')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID, ruaUserID) VALUES (1, 1), (2, 2)');
$pdo->exec('INSERT INTO taskLog (taskID, taskStateID, logHostID) VALUES (42, 1, 7)');
$signIn = static function (int $id): void {
    FogTestHarness::setStatic(FOGBase::class, 'FOGUser', new User($id));
    Authorization::resetCache();
    SiteScope::forgetCaches();
};
$count = count($components);
$request = ['historyHost' => 7, 'start' => '0', 'length' => '25'];
$signIn(1);
$scoped = FirmwareUpdateHistory::grid($request);
$t->check('host.view returns local history without task links',
    $scoped['recordsTotal'] === $count * 2 && array_filter(array_column($scoped['data'], 'task')) === []);
$pdo->exec('UPDATE siteHostMembers SET shmSiteID = 2 WHERE shmHostID = 7');
$signIn(1);
$t->check('a host move hides history and counts from its former site', FirmwareUpdateHistory::grid($request)['recordsTotal'] === 0);
$pdo->exec('DELETE FROM hosts WHERE hostID = 7');
$signIn(1);
$t->check('a scoped viewer cannot read deleted-host history', FirmwareUpdateHistory::grid($request)['recordsTotal'] === 0);
$signIn(2);
$archived = FirmwareUpdateHistory::grid($request);
$t->check('an unscoped host reader can see deleted-host rows and task.view exposes retained log links',
    $archived['recordsTotal'] === $count * 2 && in_array(42, array_map('intval', array_column($archived['data'], 'task')), true));
$pdo->exec("DELETE FROM rolePermissions WHERE rpRoleID = 2 AND rpName = 'host.view'");
$signIn(2);
$t->check('task.view alone grants no component history', FirmwareUpdateHistory::grid($request)['recordsTotal'] === 0);

FirmwareUpdateHistory::save(44, 7, $pending);
$pdo->exec("UPDATE firmwareUpdateResult SET endedAt = '2000-01-01 00:00:00' WHERE taskID = 42");
$pdo->exec("UPDATE taskLog SET createTime = '2000-01-01 00:00:00' WHERE taskID = 42");
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_TASKLOG_RETENTION_DAYS', '30')");
FOGBase::clearSettingsCache();
$removed = Retention::sweep();
$t->check('native task-log retention expires old history and leaves recent and active rows',
    ($removed['taskLog'] ?? 0) === 1 && ($removed['firmwareUpdateResult'] ?? 0) === $count
    && (int)$pdo->query('SELECT COUNT(*) FROM firmwareUpdateResult WHERE taskID IN (43, 44)')->fetchColumn() === $count * 2);
$t->finish();

