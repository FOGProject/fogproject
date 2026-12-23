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
 *    leaves every task, event and log row as it was;
 *  - a task, a snapin task, a snapin job, a multicast session or a queued
 *    file delete that has ended does not change its state, also when a second
 *    process ended it after the edit loaded it: 409, and nothing of the edit
 *    is written (#3448).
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

// ------------------------------------------------- what has ended (#3448)

// 9 is a state that an administrator added (the taskstateedit plugin).
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES (7, 'No Report'), (9, 'On Hold')");
$send = static function ($verb, $uri, array $body) use ($db) {
    return wsafeRequest(__FILE__, $db, $verb, $uri, json_encode($body));
};
$name = static function ($taskID) use ($pdo) {
    return (string)$pdo->query("SELECT taskName FROM tasks WHERE taskID = $taskID")->fetchColumn();
};
// table, id column and state column of the other classes with such a state.
$others = [
    'snapintask' => ['snapinTasks', 'stID', 'stState'],
    'snapinjob' => ['snapinJobs', 'sjID', 'sjStateID'],
    'multicastsession' => ['multicastSessions', 'msID', 'msState'],
    'filedeletequeue' => ['fileDeleteQueue', 'fdqID', 'fdqState'],
];
$pdo->exec("INSERT IGNORE INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$rivalEnv = array_merge(getenv(), [
    'RIVAL_DSN' => rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $db,
    'RIVAL_USER' => false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    'RIVAL_PASS' => (string)getenv('FOG_TEST_PASS')
]);
foreach (['/fog', '/fog/api/v1'] as $base) {
    // A state that an administrator added is not an end state.
    foreach ([[9, 1], [1, 9]] as $move) {
        list($from, $to) = $move;
        $id = $task($from);
        $r = $send('PUT', "$base/task/$id", ['stateID' => $to]);
        $t->check(
            "PUT $base/task/{id} from state $from to $to works (" . $r['status'] . ')',
            200 === $r['status'] && [$to, [], []] === $has($id)
        );
    }
    $ids = [$task(9), $task(1)];
    $r = $send('PUT', "$base/task/join", ['ids' => $ids, 'stateID' => 3]);
    $t->check(
        "PUT $base/task/join from an added state works (" . $r['status'] . ')',
        202 === $r['status'] && [[3, [], []], [3, [], []]] === array_map($has, $ids)
    );
    foreach ([[4, 1], [5, 3], [6, 2], [7, 1], [4, 9], [4, 5], [5, 4]] as $move) {
        list($from, $to) = $move;
        $id = $task($from);
        $before = $name($id);
        $r = $send('PUT', "$base/task/$id", ['stateID' => $to, 'name' => 'late']);
        $t->check(
            "PUT $base/task/{id} from state $from to $to answers 409 (" . $r['status'] . ')',
            409 === $r['status'] && false !== strpos($r['body'], 'Create a new task')
        );
        $t->check('and writes nothing', [$from, [], []] === $has($id) && $before === $name($id));
    }
    $id = $task(4);
    $r = $send('PATCH', "$base/task/$id", ['stateID' => 1]);
    $t->check("PATCH $base/task/{id} answers 409 too", 409 === $r['status'] && [4, [], []] === $has($id));
    $r = $send('PATCH', "$base/task/$id", ['name' => 'later']);
    $t->check('and an edit with no state is still saved', 200 === $r['status'] && 'later' === $name($id));

    $ids = [$task(1), $task(4)];
    $r = $send('PUT', "$base/task/join", ['ids' => $ids, 'stateID' => 3]);
    $t->check("PUT $base/task/join with one ended task answers 409", 409 === $r['status']);
    $t->check('and moves no task', [[1, [], []], [4, [], []]] === array_map($has, $ids));

    // The rival commits its cancel only while the edit waits for the row, so
    // the edit has loaded the live state.
    $id = $task(3);
    $script = '$p = new PDO(getenv("RIVAL_DSN"), getenv("RIVAL_USER"), getenv("RIVAL_PASS"),'
        . ' [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);'
        . '$p->beginTransaction(); $p->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = ' . $id . '");'
        . 'echo "ready\n"; fgets(STDIN); $p->commit();';
    $proc = proc_open(
        [PHP_BINARY, '-r', $script],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
        $pipes,
        null,
        $rivalEnv
    );
    fgets($pipes[1]);
    // Lets the rival go when a statement of this database waits for its row.
    // The server caches innodb_trx until 0.1 s pass with no read of it.
    $watch = '$p = new PDO(getenv("RIVAL_DSN"), getenv("RIVAL_USER"), getenv("RIVAL_PASS"),'
        . ' [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $n = 0; $until = microtime(true) + 20;'
        . 'while (!$n && microtime(true) < $until) { usleep(150000);$n = (int)$p->query("SELECT COUNT(*)'
        . ' FROM information_schema.innodb_trx t JOIN information_schema.processlist l'
        . ' ON l.ID = t.trx_mysql_thread_id WHERE t.trx_state = \'LOCK WAIT\' AND l.DB = DATABASE()")->fetchColumn(); }'
        . 'echo $n; fwrite(fopen("php://fd/3", "w"), "go\n");';
    $watcher = proc_open(
        [PHP_BINARY, '-r', $watch],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 3 => $pipes[0]],
        $watchPipes,
        null,
        $rivalEnv
    );
    $r = $send('PUT', "$base/task/$id", ['stateID' => 2]);
    $waited = (int)stream_get_contents($watchPipes[1]);
    proc_close($watcher);
    fclose($pipes[0]);
    proc_close($proc);
    $t->check("premise: the edit waited for the cancel ($waited)", $waited > 0);
    $t->check(
        "an edit of a task canceled after it was loaded answers 409 on $base (" . $r['status'] . ')',
        409 === $r['status'] && [5, [], []] === $has($id)
    );

    $doc = json_decode($send('GET', "$base/system/openapi", [])['body'], true);
    $text = $doc['paths']['/task/{id}']['put']['responses']['409']['description'] ?? '';
    $t->check(
        "the document of $base says what an edit of a task does not end",
        false !== strpos($text, 'Create a new task instead.')
        && false !== strpos($text, 'does not end the snapin job or the multicast session')
    );
    foreach ($others as $class => $columns) {
        $text = $doc['paths']["/$class/{id}"]['put']['responses']['409']['description'] ?? '';
        $t->check("and gives no task advice for $class", '' !== $text && false === strpos($text, 'new task'));
        list($table, $idColumn, $stateColumn) = $columns;
        $documented = 0;
        foreach (['/{id}' => ['put', 'patch'], '/join' => ['put']] as $path => $verbs) {
            foreach ($verbs as $verb) {
                $text = $doc['paths']["/$class$path"][$verb]['responses']['409']['description'] ?? '';
                $documented += (int)(false !== strpos($text, 'out of an end state (complete, canceled, failed or no report)'));
            }
        }
        $t->check("the document of $base says so for $class ($documented of 3)", 3 === $documented);
        $row = static function ($stateID) use ($pdo, $class, &$made) {
            $made++;
            if ('snapinjob' === $class) {
                $pdo->exec("INSERT INTO hosts (hostName) VALUES ('h$made')");
                $pdo->exec('INSERT INTO snapinJobs (sjHostID, sjStateID) VALUES (' . (int)$pdo->lastInsertId() . ", $stateID)");
            } elseif ('multicastsession' === $class) {
                $pdo->exec("INSERT INTO multicastSessions (msName, msState) VALUES ('m$made', $stateID)");
            } elseif ('filedeletequeue' === $class) {
                $pdo->exec(
                    'INSERT INTO fileDeleteQueue (fdqPathName, fdqStorageGroupID, fdqState, fdqPathType)'
                    . " VALUES ('d$made', 1, $stateID, 'image')"
                );
            } else {
                $pdo->exec("INSERT INTO snapins (sName, sFilePath) VALUES ('s$made', 'f')");
                $pdo->exec(
                    'INSERT INTO snapinTasks (stJobID, stState, stSnapinID)'
                    . " VALUES (1, $stateID, " . (int)$pdo->lastInsertId() . ')'
                );
            }
            return (int)$pdo->lastInsertId();
        };
        $stored = static function ($id) use ($pdo, $table, $idColumn, $stateColumn) {
            return (int)$pdo->query("SELECT $stateColumn FROM $table WHERE $idColumn = $id")->fetchColumn();
        };
        $id = $row(4);
        $r = $send('PUT', "$base/$class/$id", ['stateID' => 1]);
        $t->check("PUT $base/$class/{id} of an ended one answers 409 (" . $r['status'] . ')', 409 === $r['status'] && 4 === $stored($id));
        $t->check(
            'and says why, with no task advice',
            false !== strpos($r['body'], 'so its state cannot change.') && false === strpos($r['body'], 'new task')
        );
        $r = $send('PUT', "$base/$class/$id", ['stateID' => 4]);
        $t->check('and the same state is no change', 200 === $r['status'] && 4 === $stored($id));
        $ids = [$row(1), $row(5)];
        $r = $send('PUT', "$base/$class/join", ['ids' => $ids, 'stateID' => 3]);
        $t->check("PUT $base/$class/join answers 409 and moves none", 409 === $r['status'] && [1, 5] === array_map($stored, $ids));
        $r = $send('PUT', "$base/$class/$ids[0]", ['stateID' => 4]);
        $t->check('and a live one still moves', 200 === $r['status'] && 4 === $stored($ids[0]));
        $id = $row(9);
        $r = $send('PUT', "$base/$class/$id", ['stateID' => 1]);
        $t->check(
            "PUT $base/$class/{id} from an added state works (" . $r['status'] . ')',
            200 === $r['status'] && 1 === $stored($id)
        );
    }
}

$t->finish();
