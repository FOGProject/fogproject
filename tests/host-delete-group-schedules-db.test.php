<?php
/**
 * Deleting a host keeps the scheduled tasks of the group with the same ID
 * (#3206), against a real scratch database.
 *
 * THE RISK. scheduledTasks.stGroupHostID holds a host ID when stIsGroup is 0
 * and a group ID when stIsGroup is 1. The host delete cascade in
 * RouteEntityDelete::_removeItemsFor() (now _cascadeMapFor()) matched the column alone, so deleting host 5 also
 * deleted every schedule of group 5. Host::destroy() and the REST delete both
 * run that cascade through Route::deletemass('host').
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/host-delete-group-schedules-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP host delete group schedules db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('host-delete-group-schedules-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// Hosts 5 and 6, and group 5: the same ID as host 5.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (5, 'host-5'), (6, 'host-6')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (5, 'group-5')");
$sched = $pdo->prepare(
    'INSERT INTO `scheduledTasks` (`stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) '
    . "VALUES (?, 'C', 1, ?, ?)"
);
foreach ([
    ['host-5-sched', '0', 5],
    ['group-5-sched', '1', 5],
    ['host-6-sched', '0', 6],
] as $row) {
    $sched->execute($row);
}
$names = static function () use ($pdo) {
    return $pdo->query('SELECT `stName` FROM `scheduledTasks` ORDER BY `stName`')
        ->fetchAll(\PDO::FETCH_COLUMN);
};

// The UI path: Host::destroy() runs Route::deletemass('host').
(new \FOG\Items\Host(5))->destroy();
$t->check(
    'the host is deleted',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `hosts` WHERE `hostID` = 5')->fetchColumn()
);
$left = $names();
$t->check(
    "the deleted host's schedule is gone, got " . json_encode($left),
    !in_array('host-5-sched', $left, true)
);
$t->check(
    'the schedule of the group with the same ID is kept, got ' . json_encode($left),
    in_array('group-5-sched', $left, true)
);
$t->check(
    "another host's schedule is kept, got " . json_encode($left),
    in_array('host-6-sched', $left, true)
);

$t->finish();
