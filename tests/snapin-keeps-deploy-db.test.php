<?php
/**
 * A Single Snapin submission on a host with another task leaves that task alone.
 *
 * Host::createImagePackage() relabels a queued Single Snapin task when a
 * second snapin is added. It did that to every task of the host, so a queued
 * Deploy became an All Snapins task and the host never got its image (#3524).
 * An imaging task and later submissions now have separate job ownership (#4596).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/snapin-keeps-deploy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin keeps deploy: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");

foreach ([1 => 'Deploy', 2 => 'Capture', 10 => 'Inventory', 12 => 'All Snapins', 13 => 'Single Snapin'] as $id => $name) {
    $pdo->exec(
        "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`) VALUES ($id, '$name', 'i', 'fog', 'both')"
    );
}
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'h1')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', '1')");
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sEnabled`) VALUES (6, 's6', '1'), (7, 's7', '1')");

// The host has one task of $type in $state; ask for snapin 6, then snapin 7.
$run = static function ($uri, $type, $state) use ($pdo, $db) {
    foreach (['tasks', 'snapinTasks', 'snapinJobs'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    if ($type) {
        $pdo->exec(
            "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (1, 'first', 1, $state, $type)"
        );
    }
    $seen = [];
    foreach ([6, 7] as $snapin) {
        $r = wsafeRequest(__FILE__, $db, 'POST', $uri, json_encode(['taskTypeID' => 13, 'deploySnapins' => $snapin]));
        $seen[] = $r['status'] . ' ' . substr($r['body'], 0, 200);
    }
    return [
        implode(',', $pdo->query("SELECT CONCAT(`taskTypeID`, ':', `taskStateID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN)),
        implode(',', $pdo->query('SELECT `stSnapinID` FROM `snapinTasks` WHERE `stState` = 1 ORDER BY `stID`')->fetchAll(\PDO::FETCH_COLUMN)),
        (int)$pdo->query('SELECT COUNT(*) FROM `snapinJobs`')->fetchColumn(),
        implode(' | ', $seen),
        $pdo->query(
            'SELECT `taskTypeID` FROM `snapinJobs` JOIN `tasks` ON `sjTaskID` = `taskID` ORDER BY `sjID`'
        )->fetchAll(\PDO::FETCH_COLUMN)
    ];
};
foreach (['/fog/host/1/task', '/fog/api/v1/host/1/task'] as $uri) {
    foreach ([
        'a queued Deploy' => [1, 1],
        'a running Deploy' => [1, 3],
        'a queued Capture' => [2, 1],
        'a queued Inventory' => [10, 1]
    ] as $name => list($type, $state)) {
        list($tasks, $snapins, $jobs, $seen, $parents) = $run($uri, $type, $state);
        $imaging = in_array($type, [1, 2], true);
        $t->check(
            "$uri: $name stays as it is, got $tasks ($seen)",
            ($imaging ? "$type:$state,13:1,13:1" : "$type:$state") === $tasks
        );
        $t->check(
            "$uri: beside $name both snapins stay queued, got $snapins in $jobs jobs ($seen)",
            '6,7' === $snapins && ($imaging ? 2 : 1) === $jobs
        );
        if ($imaging) {
            $t->check(
                "$uri: each later job belongs to its snapin task, beside $name",
                [13, 13] === array_map('intval', $parents)
            );
        }
    }
    // The relabeling itself stays: one snapin is a Single Snapin task, a
    // second one makes it All Snapins.
    list($tasks, $snapins, $jobs, $seen) = $run($uri, 0, 0);
    $t->check(
        "$uri: two snapins on a free host are one All Snapins task, got $tasks, $snapins in $jobs ($seen)",
        '12:1' === $tasks && '6,7' === $snapins && 1 === $jobs
    );
    // All Snapins on a host that has none is refused. The deploy stays, and
    // the task that the refused call made for the snapins does not.
    foreach (['a queued Deploy' => ['1:1', 1], 'no task' => ['', 0]] as $name => list($want, $type)) {
        foreach (['tasks', 'snapinTasks', 'snapinJobs'] as $table) {
            $pdo->exec("DELETE FROM `$table`");
        }
        if ($type) {
            $pdo->exec(
                "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (1, 'first', 1, 1, $type)"
            );
        }
        $r = wsafeRequest(__FILE__, $db, 'POST', $uri, json_encode(['taskTypeID' => 12, 'deploySnapins' => true]));
        $open = implode(',', $pdo->query("SELECT CONCAT(`taskTypeID`, ':', `taskStateID`) FROM `tasks` WHERE `taskStateID` IN (1, 2, 3) ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
        $t->check(
            "$uri: refused All Snapins beside $name leaves '$want' open, got '$open' (" . $r['status'] . ' ' . substr($r['body'], 0, 160) . ')',
            $r['status'] >= 400 && $want === $open
        );
    }
}
$t->finish();
