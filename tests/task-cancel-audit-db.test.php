<?php
/**
 * A cancel leaves one audit row for each task it ended (#3465).
 *
 * A check-in and a completion write `task.start` and `task.complete`. A
 * cancel wrote no row that names the task. Now it writes `task.cancel`:
 *
 *   - one row per task, with the task, its machine and the user;
 *   - none for a task that had already ended, and none for a completion;
 *   - from each path: one task, the bulk cancel, a multicast session, the
 *     snapin tasks, and the REST API, for one task and for a group, also
 *     when an edit sets the state;
 *   - one INSERT for many tasks, and the header row of the request stays;
 *   - an audit write that fails does not stop the cancel.
 *
 * It also holds the REST check that the cancel of one task or one host resets
 * the host token and lock (#4701).
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: FOG_TEST_DSN=... php tests/task-cancel-audit-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task cancel audit: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/directory-db-connect.php';

use FOG\Agent\Snapins;
use FOG\Audit\Audit;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\SnapinTask;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;

$db = wsafeSetup();
putenv('FOG_DIRECTORY_TEST_DB=' . $db);
FogTestHarness::boot('task-cancel-audit');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
$app = wsafePdo($db);
$app->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$app->exec("SET SESSION sql_mode = ''");
directoryTestBindPdodb($app);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', 1)->set('name', 'snapshot'));
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");

$t = new FogChecks();

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $name) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$name')");
}
$pdo->exec(
    'INSERT INTO taskTypes (ttID, ttName, ttType, ttIsAccess) VALUES'
    . " (1, 'Deploy', 'fog', 'both'), (8, 'Multicast', 'fog', 'both'),"
    . " (10, 'Inventory', 'fog', 'both'), (12, 'All Snapins', 'fog', 'both')"
);
$made = 0;
$task = static function ($stateID = 1, $typeID = 10) use ($pdo, &$made) {
    $made++;
    $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES ($made, 'h$made')");
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID)'
        . " VALUES ($made, 'audit $made', $stateID, $typeID, $made)"
    );
    return $made;
};
// The task.cancel rows of some tasks: [task, machine, user].
$rows = static function (array $taskIDs) use ($pdo) {
    return $pdo->query(
        'SELECT alSubjectID, alSubjectLabel, alCreatedBy FROM auditLog'
        . " WHERE alType = 'task.cancel' AND alSubjectType = 'task' AND alOutcome = 'allowed'"
        . ' AND alSubjectID IN (' . implode(',', $taskIDs) . ') ORDER BY alSubjectID, alID'
    )->fetchAll(\PDO::FETCH_NUM);
};
$want = static function (array $taskIDs) {
    return array_map(static function ($id) {
        return [(string)$id, 'h' . $id, 'snapshot'];
    }, $taskIDs);
};
$strings = static function (array $found) {
    return array_map(static function ($row) {
        return array_map('strval', $row);
    }, $found);
};
$has = static function (array $taskIDs, array $ended) use ($rows, $strings, $want) {
    return $want($ended) === $strings($rows($taskIDs));
};
$state = static function ($taskID) use ($pdo) {
    return (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $taskID")->fetchColumn();
};

// ------------------------------------------------------------------ one task

$id = $task(3);
(new Task($id))->cancel();
$t->check('Task::cancel() writes one row, with the task, the host and the user', $has([$id], [$id]));
(new Task($id))->cancel();
$t->check('a second cancel writes none', $has([$id], [$id]));
$done = $task(4);
(new Task($done))->cancel();
$t->check('and a cancel of a Complete task writes none', $has([$done], []) && 4 === $state($done));

$made++;
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskMAC, taskTokenHash)'
    . " VALUES ($made, 'hostless', 1, 1, 'aa:bb:cc:dd:ee:01', '" . str_repeat('a', 64) . "')"
);
(new Task($made))->cancel();
$t->check(
    'a task with no host is named by its MAC, as in task.start',
    [[(string)$made, 'aa:bb:cc:dd:ee:01 (unregistered)', 'snapshot']] === $strings($rows([$made]))
);

// ---------------------------------------------------------------- many tasks

$inserts = static function () use ($app) {
    return (int)$app->query("SHOW SESSION STATUS LIKE 'Com_insert'")->fetch(\PDO::FETCH_NUM)[1];
};
$cost = static function (array $ids) use ($inserts) {
    $before = $inserts();
    (new TaskManager())->cancelTaskRows($ids);
    return $inserts() - $before;
};
$one = [$task()];
$many = [$task(1), $task(3), $task(4), $task(2), $task(5), $task(1)];
$costOne = $cost($one);
$costMany = $cost($many);
$ended = [$many[0], $many[1], $many[3], $many[5]];
$t->check('a bulk cancel writes one row for each task it ended, and only for those', $has($many, $ended));
$t->check("with one INSERT for all of them ($costOne for one task, $costMany for four)", $costOne === $costMany);

$ids = [$task(), $task(3)];
(new TaskManager())->cancel($ids);
$t->check('TaskManager::cancel() writes them', $has($ids, $ids));

$header = Audit::record(['type' => 'test.gate', 'subjectType' => 'task', 'subjectID' => 1]);
$headerID = is_object($header) ? (int)$header->get('id') : 0;
$ids = [$task(), $task()];
(new TaskManager())->cancelTaskRows($ids);
$t->check('the header row of the request stays the header', $headerID > 0 && $header === Audit::current());
$correlation = $pdo->query(
    'SELECT COUNT(DISTINCT alCorrelationID) FROM auditLog WHERE alID = ' . $headerID
    . ' OR alSubjectID IN (' . implode(',', $ids) . ") AND alType = 'task.cancel'"
)->fetchColumn();
$t->check('and the rows belong to the same request', 1 === (int)$correlation && $has($ids, $ids));

$id = $task(3);
(new TaskManager())->completeTaskRows([$id]);
$t->check('a completion writes no task.cancel row', 4 === $state($id) && $has([$id], []));

// -------------------------------------- a multicast session, and snapin tasks

$ids = [$task(1, 8), $task(4, 8)];
$pdo->exec("INSERT INTO multicastSessions (msID, msName, msState) VALUES (1, 's', 1)");
$pdo->exec("INSERT INTO multicastSessionsAssoc (msID, tID) VALUES (1, $ids[0]), (1, $ids[1])");
(new MulticastSession(1))->cancel();
$t->check('the cancel of a multicast session writes the row of its live task', $has($ids, [$ids[0]]));

$id = $task(1, 12);
$pdo->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (1, $id, 1)");
$pdo->exec('INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES (1, 1, 1, 1)');
(new SnapinTaskManager())->cancel([1]);
$t->check('the cancel of the last snapin task writes the row of its task', 5 === $state($id) && $has([$id], [$id]));

// A failed snapin aborts the job. fog-agent proved its key; the legacy client
// (SnapinClient, which calls close() as here) proved nothing.
$pdo->exec("INSERT INTO snapins (sID, sName, sFilePath, sEnabled) VALUES (5, 'probe', 'p.zip', 1)");
$aborts = [
    'agent' => static function ($id) {
        return Snapins::report(new Host($id), $id * 10, ['status' => 'ran', 'exit_code' => 1]);
    },
    'anonymous' => static function ($id) {
        return Snapins::close(new Host($id), new SnapinTask($id * 10), 1, 'failed');
    }
];
foreach ($aborts as $source => $abort) {
    $id = $task(1, 12);
    $pdo->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID, sjAbortOnFail) VALUES ($id, $id, 1, 1)");
    $pdo->exec(
        'INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID, stSequence)'
        . " VALUES ({$id}0, $id, 1, 5, 1), ({$id}1, $id, 1, 6, 2)"
    );
    $outcome = $abort($id);
    $found = $pdo->query(
        "SELECT DISTINCT alAuthSource FROM auditLog WHERE (alType = 'task.cancel' AND alSubjectID = $id)"
        . " OR (alType = 'agent.result' AND alSubjectID = $id)"
    )->fetchAll(\PDO::FETCH_COLUMN);
    $t->check(
        "an abort by the $source client cancels the task with one row ($outcome)",
        5 === $state($id) && $has([$id], [$id])
    );
    $t->check("whose source is $source (" . implode(',', $found) . ')', [$source] === $found);
}

// ----------------------------------------------------------- the REST API

foreach (['/fog', '/fog/api/v1'] as $base) {
    $id = $task(3);
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "$base/task/$id/cancel");
    $t->check(
        "DELETE $base/task/{id}/cancel writes one row (" . $r['status'] . ')',
        $r['status'] < 300 && 5 === $state($id) && $has([$id], [$id])
    );
    $ids = [$task(1), $task(3)];
    $pdo->exec("INSERT INTO `groups` (groupName) VALUES ('g$ids[0]')");
    $groupID = (int)$pdo->lastInsertId();
    foreach ($ids as $hostID) {
        $pdo->exec("INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES ($hostID, $groupID)");
    }
    $r = wsafeRequest(__FILE__, $db, 'DELETE', "$base/group/$groupID/cancel");
    $t->check(
        "DELETE $base/group/{id}/cancel writes one row for each host (" . $r['status'] . ')',
        $r['status'] < 300 && $has($ids, $ids)
    );
    $sources = $pdo->query(
        "SELECT COUNT(*) FROM auditLog WHERE alType = 'task.cancel' AND alAuthSource IN ('anonymous', 'agent')"
        . ' AND alSubjectID IN (' . implode(',', $ids) . ')'
    )->fetchColumn();
    $t->check('and none of them has the source of a client', 0 === (int)$sources);
    foreach (['PUT', 'PATCH'] as $verb) {
        $id = $task(3);
        $r = wsafeRequest(__FILE__, $db, $verb, "$base/task/$id", '{"stateID": 5}');
        $t->check(
            "$verb $base/task/{id} to Canceled writes one row (" . $r['status'] . ')',
            200 === $r['status'] && 5 === $state($id) && $has([$id], [$id])
        );
        wsafeRequest(__FILE__, $db, $verb, "$base/task/$id", '{"stateID": 5, "name": "again"}');
        $t->check('and the same edit again writes none', $has([$id], [$id]));
    }
    $ids = [$task(1), $task(5), $task(3)];
    $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/join", json_encode(['ids' => $ids, 'stateID' => 5]));
    $t->check(
        "PUT $base/task/join to Canceled writes one row for each task it moved (" . $r['status'] . ')',
        202 === $r['status'] && $has($ids, [$ids[0], $ids[2]])
    );
    $id = $task(3);
    $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/$id", '{"stateID": 4}');
    $t->check('and an edit to Complete writes none', 200 === $r['status'] && $has([$id], []));
}

// ------------------------------------------- the host token (#4701)

$token = str_repeat('c', 32);
$lock = static function ($id) use ($pdo, $token) {
    $pdo->exec("UPDATE hosts SET hostInfoKey = '$token', hostInfoLock = 1, hostInfoLockTime = 99 WHERE hostID = $id");
};
// [still the old token, lock, lock time].
$held = static function ($id) use ($pdo, $token) {
    $row = $pdo->query(
        "SELECT hostInfoKey, hostInfoLock, hostInfoLockTime FROM hosts WHERE hostID = $id"
    )->fetch(\PDO::FETCH_NUM);
    return [$token === (string)$row[0], (int)$row[1], (int)$row[2]];
};
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach (['task', 'host'] as $class) {
        // The task and its host share the number.
        $id = $task(3);
        $lock($id);
        $r = wsafeRequest(__FILE__, $db, 'DELETE', "$base/$class/$id/cancel");
        $t->check(
            "DELETE $base/$class/{id}/cancel resets the host token and lock (" . $r['status'] . ' '
                . json_encode($held($id)) . ')',
            $r['status'] < 300 && 5 === $state($id) && [false, 0, 0] === $held($id)
        );
    }
    $id = $task(4);
    $lock($id);
    wsafeRequest(__FILE__, $db, 'DELETE', "$base/task/$id/cancel");
    $t->check(
        "DELETE $base/task/{id}/cancel of a Complete task keeps the token and lock",
        4 === $state($id) && [true, 1, 99] === $held($id)
    );
}

// ------------------------------------------------------- a refused audit row

$pdo->exec(
    'CREATE TRIGGER refuse BEFORE INSERT ON auditLog FOR EACH ROW'
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'"
);
$log = ini_set('error_log', '/dev/null');
$ids = [$task(), $task()];
$answer = (new TaskManager())->cancelTaskRows($ids);
$id = $task(3);
$object = (new Task($id))->cancel();
ini_set('error_log', (string)$log);
$pdo->exec('DROP TRIGGER refuse');
$t->check(
    'an audit write that fails does not stop a cancel',
    true === $answer && is_object($object)
    && [5, 5, 5] === array_map($state, [$ids[0], $ids[1], $id])
);
$events = $pdo->query(
    "SELECT COUNT(*) FROM webhookEvents WHERE wevWireName = 'task.canceled'"
    . " AND wevTaskID IN ($ids[0], $ids[1], $id)"
)->fetchColumn();
$t->check('nor its webhook events', 3 === (int)$events);

$t->finish();
