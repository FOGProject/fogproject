<?php
/**
 * Two processes that end one task, and a deadlock while a task ends (#3409).
 *
 * FOG_TEST_SERIAL: forces a lock race and InnoDB deadlocks between two connections; CPU load from tests running beside it makes the timing flaky.
 *
 * TaskManager::cancelTaskRows() reads the live rows FOR UPDATE, so of two
 * processes that end one task only the first moves and logs it. And it runs
 * its transaction again when the server ended it as the victim of a deadlock
 * (error 1213), three times at the most (PDODB::retryTransaction(); its limit
 * is in api-transaction-retry-db.test.php):
 *
 *   - after one deadlock, and after two, the task ends with one event row and
 *     one log row;
 *   - inside a caller's transaction there is no second try, because the
 *     caller's own writes are rolled back too;
 *   - any other error has no second try.
 *
 * Task::cancel() and TaskQueue::checkout() end one task, and hold its row the
 * same way (#3436). What they do is in task-ends-once-db.test.php.
 *
 * THE DEADLOCK. A rival process holds an uncommitted event row for the task,
 * and then updates the task. The manager holds the task row, and then inserts
 * the same event row. Each waits for the other, in whichever order they get
 * there. The rival has written many more rows, so the server ends the
 * transaction of the manager. The rival then rolls back.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_task_end_race_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-end-race-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task end race: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = false === $user ? 'root' : $user;
$pass = false === $pass ? '' : $pass;
$connect = static function ($db, array $options = []) use ($user, $pass) {
    return new \PDO(
        directoryTestDsn($db),
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + $options
    );
};

// The rival process: argv is --rival and the task, RACE_DB is the database.
if ('--rival' === ($argv[1] ?? '')) {
    $rival = $connect((string)getenv('RACE_DB'));
    $taskID = (int)$argv[2];
    $rival->exec('SET SESSION innodb_lock_wait_timeout = 20');
    $rival->beginTransaction();
    $rows = ["('rival-$taskID', $taskID, 'task.canceled', '{}', NOW(), 0)"];
    for ($i = 1; $i <= 300; $i++) {
        $rows[] = "('rival-$taskID-$i', " . (900000 + $i) . ", 'task.canceled', '{}', NOW(), 0)";
    }
    $rival->exec(
        'INSERT INTO webhookEvents (wevUuid, wevTaskID, wevWireName, wevPayload,'
        . ' wevOccurredAt, wevFannedOut) VALUES ' . implode(',', $rows)
    );
    echo "ready\n";
    fgets(STDIN);
    try {
        $rival->exec("UPDATE tasks SET taskName = 'rival' WHERE taskID = $taskID");
        $said = 'updated';
    } catch (\PDOException $e) {
        $said = 'error ' . ($e->errorInfo[1] ?? '');
    }
    if ($rival->inTransaction()) {
        $rival->rollBack();
    }
    echo $said . "\n";
    exit(0);
}

FogTestHarness::boot('task-end-race');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);
require __DIR__ . '/lib/outbox-rival-task-manager.php';
require __DIR__ . '/lib/rival-task.php';
require __DIR__ . '/lib/no-rand-wait.php';

$db = 'fog_task_end_race_' . getmypid();
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = $connect(
    $db,
    [
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$other = $connect($db);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
$pdo->exec("SET SESSION sql_mode=''");
$other->exec("SET SESSION sql_mode='', innodb_lock_wait_timeout = 1");
foreach ([1, 2, 3, 4, 5] as $id) {
    // Hostless: valid by its token hash, and it has no U-Boot file.
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskTokenHash)'
        . " VALUES ($id, 'race $id', 1, 12, '" . str_repeat('a', 64) . "')"
    );
}
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskTokenHash)'
    . " VALUES (6, 'race 6', 1, 12, '" . str_repeat('a', 64) . "')"
);
// Task 7 has a host, whose row its checkout writes.
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'race')");
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID)'
    . " VALUES (7, 'race 7', 1, 3, 18)"
);
directoryTestBindPdodb($pdo);

// [state, event rows, task log rows] of one task.
$ended = static function ($taskID) use ($other) {
    return array_map('intval', $other->query(
        "SELECT (SELECT taskStateID FROM tasks WHERE taskID = $taskID),"
        . " (SELECT COUNT(*) FROM webhookEvents WHERE wevTaskID = $taskID),"
        . " (SELECT COUNT(*) FROM taskLog WHERE taskID = $taskID)"
    )->fetch(\PDO::FETCH_NUM));
};

/**
 * Starts a rival for one task and waits until it holds its event row.
 *
 * @param string $db     the database
 * @param int    $taskID the task
 *
 * @return array [callable that lets it go on, callable that returns what it said]
 */
function raceRival($db, $taskID)
{
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--rival', (string)$taskID],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['RACE_DB' => $db])
    );
    fgets($pipes[1]);
    return [
        static function () use ($pipes) {
            fwrite($pipes[0], "go\n");
        },
        static function () use ($pipes, $proc) {
            fclose($pipes[0]);
            $said = trim((string)stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            proc_close($proc);
            return $said;
        }
    ];
}

$t = new FogChecks();

// The second process comes in just before the UPDATE of the first.
$won = null;
$racing = new \OutboxRival\TaskManager();
$racing->rival = function () use ($other, &$won) {
    try {
        $other->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = 1');
        $other->exec('INSERT INTO taskLog (taskID, taskStateID) VALUES (1, 4)');
        $won = true;
    } catch (\PDOException $e) {
        $won = false;
    }
};
$t->check('a cancel says that its write worked', true === $racing->cancelTaskRows([1]));
$t->check('a second process waits for the first one to end the task', false === $won);
$t->check('and the task has one event row and one log row', [5, 1, 1] === $ended(1));

// One deadlock.
list($go, $said) = raceRival($db, 2);
$racing = new \OutboxRival\TaskManager();
$racing->rival = $go;
$t->check('a cancel that is the victim of a deadlock is tried again', true === $racing->cancelTaskRows([2]));
$rival = $said();
$t->check("the rival did win the deadlock ($rival)", 'updated' === $rival);
$t->check('with two tries, one event row and one log row', 2 === $racing->tries && [5, 1, 1] === $ended(2));

// Two deadlocks: the second try meets a second rival.
list($go, $said) = raceRival($db, 3);
$racing = new \OutboxRival\TaskManager();
$second = [];
$racing->rival = function () use ($go, $said, $db, $racing, &$second) {
    $go();
    $racing->rival = function () use ($said, $db, &$second) {
        // The first rival has let go of the event row by now.
        $second[] = $said();
        list($goAgain, $second[]) = raceRival($db, 3);
        $goAgain();
    };
};
$t->check('a cancel that meets a second deadlock is tried again', true === $racing->cancelTaskRows([3]));
$rivals = [$second[0] ?? 'none', isset($second[1]) ? $second[1]() : 'none'];
$t->check('both rivals did win (' . implode(', ', $rivals) . ')', ['updated', 'updated'] === $rivals);
$t->check('with three tries, one event row and one log row', 3 === $racing->tries && [5, 1, 1] === $ended(3));

// A deadlock inside a caller's transaction.
list($go, $said) = raceRival($db, 4);
$racing = new \OutboxRival\TaskManager();
$racing->rival = $go;
$thrown = null;
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($racing) {
        return $racing->cancelTaskRows([4]);
    });
} catch (\PDOException $e) {
    $thrown = $e;
}
$rival = $said();
$t->check(
    "a deadlock in a caller's transaction reaches the caller ($rival)",
    'updated' === $rival && $thrown instanceof \PDOException
    && 1213 === (int)($thrown->errorInfo[1] ?? 0)
);
$t->check('with one try, and the task is still active', 1 === $racing->tries && [1, 0, 0] === $ended(4));

// Any other error.
$admin->exec(
    "CREATE TRIGGER `$db`.`refuse` BEFORE UPDATE ON `$db`.`tasks` FOR EACH ROW"
    . " SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'"
);
$racing = new \OutboxRival\TaskManager();
$t->check('another error is a failure', false === $racing->cancelTaskRows([5]));
$t->check('with one try, and the task is still active', 1 === $racing->tries && [1, 0, 0] === $ended(5));
$admin->exec("DROP TRIGGER `$db`.`refuse`");

// One task, through its own cancel and checkout (#3436). Whatever the second
// process asks for has to wait, from the read of the stored state to the
// COMMIT.
$waits = static function ($sql) use ($other) {
    try {
        $other->exec($sql);
    } catch (\PDOException $e) {
        // 1205: the lock wait timed out.
        return 1205 === (int)($e->errorInfo[1] ?? 0);
    }
    return false;
};
$taskWaits = null;
$Task = new \OutboxRival\Task(6);
$Task->beforeSave = static function () use ($waits, &$taskWaits) {
    $taskWaits = $waits('UPDATE tasks SET taskStateID = 4 WHERE taskID = 6');
};
$t->check('Task::cancel() is a success', false !== $Task->cancel());
$t->check('a second process waits for it to end the task', true === $taskWaits);
$t->check('and the task has one event row and one log row', [5, 1, 1] === $ended(6));

$hostWaits = null;
$taskWaits = null;
$Task = new \OutboxRival\Task(7);
$Task->beforeEnd = static function () use ($waits, &$hostWaits) {
    $hostWaits = $waits("UPDATE hosts SET hostDesc = 'rival' WHERE hostID = 1");
};
$Task->beforeSave = static function () use ($waits, &$taskWaits) {
    $taskWaits = $waits('UPDATE tasks SET taskStateID = 5 WHERE taskID = 7');
};
FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host(1));
$queue = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))->newInstanceWithoutConstructor();
$property = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', 'Task');
if (PHP_VERSION_ID < 80100) {
    $property->setAccessible(true);
}
$property->setValue($queue, $Task);
ob_start();
$queue->checkout();
$answer = (string)ob_get_clean();
$t->check("a checkout is a success ($answer)", '##' === $answer);
$t->check('it locks the host row before the task row', true === $hostWaits);
$t->check('and a second process waits for it to end the task', true === $taskWaits);
$t->check('and the task has one event row and one log row', [4, 1, 1] === $ended(7));

$t->finish();
