<?php
/**
 * Deleting a group removes the scheduled tasks of that group, and keeps the
 * scheduled tasks of the host with the same ID (#3208), against a real
 * scratch database.
 *
 * THE RISK. The group delete cascade in RouteEntityDelete::_removeItemsFor() (now _cascadeMapFor()) had no
 * scheduledtask entry, so group schedules stayed behind. scheduledTasks.
 * stGroupHostID holds a group ID when stIsGroup is 1 and a host ID when it is
 * 0, so the entry must also match stIsGroup = 1. Group::destroy() and the REST
 * delete both run that cascade through Route::deletemass('group').
 *
 * Needs FOG_TEST_DSN (mysql:host=...;port=...); FOG_TEST_USER and
 * FOG_TEST_PASS are read too. Skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/group-delete-group-schedules-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP group delete group schedules db: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('group-delete-group-schedules-db');
error_reporting(E_ERROR | E_PARSE);
FogTestHarness::fakeDb();
apiRouteBindRealDb($db);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

// Hosts 5 and 6, and groups 5 and 6: group 5 has the same ID as host 5.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (5, 'host-5'), (6, 'host-6')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (5, 'group-5'), (6, 'group-6')");
$sched = $pdo->prepare(
    'INSERT INTO `scheduledTasks` (`stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) '
    . "VALUES (?, 'C', 1, ?, ?)"
);
foreach ([
    ['host-5-sched', '0', 5],
    ['group-5-sched', '1', 5],
    ['group-5-sched-2', '1', 5],
    ['group-6-sched', '1', 6],
] as $row) {
    $sched->execute($row);
}
$names = static function () use ($pdo) {
    return $pdo->query('SELECT `stName` FROM `scheduledTasks` ORDER BY `stName`')
        ->fetchAll(\PDO::FETCH_COLUMN);
};

// The UI path: Group::destroy() runs Route::deletemass('group').
(new \FOG\Items\Group(5))->destroy();
$t->check(
    'the group is deleted',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM `groups` WHERE `groupID` = 5')->fetchColumn()
);
$left = $names();
$t->check(
    "the deleted group's schedules are gone, got " . json_encode($left),
    !in_array('group-5-sched', $left, true) && !in_array('group-5-sched-2', $left, true)
);
$t->check(
    'the schedule of the host with the same ID is kept, got ' . json_encode($left),
    in_array('host-5-sched', $left, true)
);
$t->check(
    "another group's schedule is kept, got " . json_encode($left),
    in_array('group-6-sched', $left, true)
);

$t->finish();
