<?php
/**
 * A REST edit that ends a task owes its event and its log row (#3409).
 *
 * PUT /task/{id} and PUT /task/join can set `stateID` to Complete, Canceled
 * or Failed. The state was saved with no webhook event and no task log row.
 * Each case goes through the real router (a php-cgi child) against a real
 * scratch database (tests/lib/api-write-safety-db.php), on both prefixes:
 *
 *  - an edit to each of the three states writes one event row and one log row;
 *  - a task already in the state, and an edit to an active state, write none;
 *  - the snapin job and the multicast session of the task are not touched;
 *  - a refused UPDATE answers 500 and a duplicate answers 409, with no row;
 *  - a bulk edit does the same for each task, and a failure on the last task
 *    leaves every task, event and log row as it was.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-task-state-edit-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP api task state edit: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
$put = static function ($uri, array $body) use ($db) {
    return wsafeRequest(__FILE__, $db, 'PUT', $uri, json_encode($body))['status'];
};
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $name) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$name')");
}
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttType, ttIsAccess) VALUES (10, 'Inventory', 'fog', 'both')");
$made = 0;
$task = static function ($stateID) use ($pdo, &$made) {
    $made++;
    $pdo->exec("INSERT INTO hosts (hostName) VALUES ('h$made')");
    $hostID = (int)$pdo->lastInsertId();
    $pdo->exec(
        'INSERT INTO tasks (taskName, taskStateID, taskTypeID, taskHostID)'
        . " VALUES ('edit $made', $stateID, 10, $hostID)"
    );
    $taskID = (int)$pdo->lastInsertId();
    $pdo->exec("INSERT INTO snapinJobs (sjHostID, sjStateID) VALUES ($hostID, 1)");
    $pdo->exec("INSERT INTO multicastSessions (msName, msState) VALUES ('s$made', 1)");
    $pdo->exec(
        'INSERT INTO multicastSessionsAssoc (msID, tID)'
        . ' VALUES (' . (int)$pdo->lastInsertId() . ", $taskID)"
    );
    return $taskID;
};
// [state, event names, log states] of one task.
$has = static function ($taskID) use ($pdo) {
    $column = static function ($sql) use ($pdo, $taskID) {
        return $pdo->query($sql . (int)$taskID)->fetchAll(\PDO::FETCH_COLUMN);
    };
    return [
        (int)$column('SELECT taskStateID FROM tasks WHERE taskID = ')[0],
        $column('SELECT wevWireName FROM webhookEvents WHERE wevTaskID = '),
        array_map('intval', $column('SELECT taskStateID FROM taskLog WHERE taskID = '))
    ];
};
$refuse = static function ($taskID, $signal) use ($pdo) {
    $pdo->exec(
        'CREATE TRIGGER refuse BEFORE UPDATE ON tasks FOR EACH ROW BEGIN'
        . " IF NEW.taskID = $taskID THEN SIGNAL $signal; END IF; END"
    );
};
$allow = static function () use ($pdo) {
    $pdo->exec('DROP TRIGGER refuse');
};
$error = "SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'";
$duplicate = "SQLSTATE '23000' SET MYSQL_ERRNO = 1062,"
    . " MESSAGE_TEXT = 'Duplicate entry x for key test'";
$ends = [4 => 'task.completed', 5 => 'task.canceled', 6 => 'task.failed'];

foreach (['/fog/task', '/fog/api/v1/task'] as $base) {
    foreach ($ends as $stateID => $wire) {
        $id = $task(3);
        $t->check("$base/{id} to $wire answers 200", 200 === $put("$base/$id", ['stateID' => $stateID]));
        $t->check("and writes one event row and one log row", [$stateID, [$wire], [$stateID]] === $has($id));
        $put("$base/$id", ['stateID' => $stateID]);
        $t->check('and the same edit again adds none', [$stateID, [$wire], [$stateID]] === $has($id));
        $old = $task($stateID);
        $put("$base/$old", ['stateID' => $stateID, 'name' => 'renamed']);
        $t->check(
            'a task that was already in the state gets none, and is still edited',
            [$stateID, [], []] === $has($old)
            && 'renamed' === $pdo->query("SELECT taskName FROM tasks WHERE taskID = $old")->fetchColumn()
        );
    }
    $id = $task(1);
    $put("$base/$id", ['stateID' => 3]);
    $t->check("$base/{id} to an active state writes none", [3, [], []] === $has($id));

    $id = $task(3);
    $refuse($id, $error);
    $status = $put("$base/$id", ['stateID' => 4]);
    $allow();
    $t->check("$base/{id} answers 500 when the save is refused", 500 === $status);
    $t->check('and writes none', [3, [], []] === $has($id));
    $refuse($id, $duplicate);
    $status = $put("$base/$id", ['stateID' => 4]);
    $allow();
    $t->check("$base/{id} answers 409 for a duplicate", 409 === $status);
    $t->check('and writes none for it', [3, [], []] === $has($id));

    $ids = [$task(3), $task(1), $task(4)];
    $status = $put("$base/join", ['ids' => $ids, 'stateID' => 4]);
    $t->check("$base/join answers 202", 202 === $status);
    $t->check(
        'and each task that moved gets one event row and one log row',
        [[4, ['task.completed'], [4]], [4, ['task.completed'], [4]], [4, [], []]]
        === array_map($has, $ids)
    );
    foreach ([500 => $error, 409 => $duplicate] as $expected => $signal) {
        $ids = [$task(3), $task(3), $task(3)];
        $refuse($ids[2], $signal);
        $status = $put("$base/join", ['ids' => $ids, 'stateID' => 5]);
        $allow();
        $t->check("$base/join answers $expected when the last task is refused", $expected === $status);
        $t->check(
            'and no task moved, and none has an event or log row',
            array_fill(0, 3, [3, [], []]) === array_map($has, $ids)
        );
    }
}
$t->check(
    'no snapin job, session or session link was touched',
    0 === (int)$pdo->query('SELECT COUNT(*) FROM snapinJobs WHERE sjStateID <> 1')->fetchColumn()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM multicastSessions WHERE msState <> 1')->fetchColumn()
    && $made === (int)$pdo->query('SELECT COUNT(*) FROM multicastSessionsAssoc')->fetchColumn()
);

$t->finish();
