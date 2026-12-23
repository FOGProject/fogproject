<?php
/**
 * A task ends once, and the first request wins (#3436).
 *
 * Task::cancel() and TaskQueue::checkout() saved the state of the task they
 * had loaded, and did not read the stored state again. So a cancel that came
 * late changed a Complete task to Canceled, and FOG sent both webhooks. Two
 * copies of the task, both loaded before the first request ends it, are the
 * two requests here:
 *
 *   - the later request changes no row, sends no event and writes no log row;
 *   - a late cancel is a success, and its task holds the stored state;
 *   - a late checkout answers '##', the answer FOS had before;
 *   - a deadlock (1213) or a changed row (1020) runs the transaction again,
 *     and what comes after the commit still runs once;
 *   - a request that failed leaves the task active, and the next one ends it.
 *
 * A trigger raises the database errors, as in api-transaction-retry-db.test.php.
 * The lock itself is in task-end-race-db.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_task_ends_once_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-ends-once-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task ends once: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';
require __DIR__ . '/lib/no-rand-wait.php';

use FOG\Base\EventManager;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\TaskHandling\TaskError;

FogTestHarness::boot('task-ends-once');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);

/**
 * An event manager that records what is announced.
 */
class EndsOnceEvents extends EventManager
{
    /** @var string[] */
    private $_names = [];

    public function notify($event, $eventData = [])
    {
        $this->_names[] = $event;
        return false;
    }

    /**
     * @return string[] what was announced since the last call
     */
    public function take()
    {
        $names = $this->_names;
        $this->_names = [];
        return $names;
    }
}

$db = 'fog_task_ends_once_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = false === $user ? 'root' : $user;
$pass = false === $pass ? '' : $pass;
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
$connect = static function (array $options = []) use ($db, $user, $pass) {
    $pdo = new \PDO(
        directoryTestDsn($db),
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + $options
    );
    $pdo->exec("SET SESSION sql_mode=''");
    return $pdo;
};
$pdo = $connect(
    [
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
// A second connection for the test itself.
$other = $connect();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $other->exec(portableCreate($other, $table['create']));
}
// MyISAM: a rollback does not touch it, so it counts the runs.
$other->exec('CREATE TABLE `runs` (`at` INT) ENGINE=MyISAM');
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $other->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
$other->exec("INSERT INTO taskTypes (ttID, ttName) VALUES (8, 'Multicast')");
directoryTestBindPdodb($pdo);
$events = new EndsOnceEvents();
FogTestHarness::setStatic('FOGBase', 'EventManager', $events);

$markFailed = new \ReflectionMethod(TaskError::class, '_markFailed');
if (PHP_VERSION_ID < 80100) {
    $markFailed->setAccessible(true);
}

/**
 * One host in a multicast task of a session for two, with a snapin job. The
 * number is the id of every row.
 *
 * @return int the number
 */
$seed = static function () use ($other, $events) {
    static $id = 0;
    $id++;
    $other->exec("INSERT INTO hosts (hostID, hostName, hostSecToken) VALUES ($id, 'once$id', 'secret')");
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskPCT)'
        . " VALUES ($id, 'once $id', $id, 3, 8, 40)"
    );
    $other->exec(
        'INSERT INTO multicastSessions (msID, msName, msClients, msSessClients, msState, msNFSGroupID)'
        . " VALUES ($id, 'once$id', 2, 2, 3, 1)"
    );
    $other->exec("INSERT INTO multicastSessionsAssoc (msID, tID) VALUES ($id, $id)");
    $other->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ($id, $id, 1)");
    $other->exec("INSERT INTO snapinTasks (stJobID, stState, stSnapinID) VALUES ($id, 1, 1)");
    $events->take();
    return $id;
};

// Every row of one task, as text, for "changes nothing".
$rows = static function ($id) use ($other) {
    $all = [];
    foreach ([
        'tasks WHERE taskID', 'webhookEvents WHERE wevTaskID', 'taskLog WHERE taskID',
        'hosts WHERE hostID', 'multicastSessions WHERE msID', 'multicastSessionsAssoc WHERE msID',
        'snapinJobs WHERE sjID', 'snapinTasks WHERE stJobID'
    ] as $from) {
        $all[$from] = $other->query("SELECT * FROM $from = $id")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return json_encode($all);
};
// [state, the wire names of its events, the states in its log].
$ended = static function ($id) use ($other) {
    return [
        (int)$other->query("SELECT taskStateID FROM tasks WHERE taskID = $id")->fetchColumn(),
        $other->query("SELECT wevWireName FROM webhookEvents WHERE wevTaskID = $id")
            ->fetchAll(\PDO::FETCH_COLUMN),
        array_map('intval', $other->query("SELECT taskStateID FROM taskLog WHERE taskID = $id")
            ->fetchAll(\PDO::FETCH_COLUMN))
    ];
};
// [clients still to check out, clients the session expects].
$session = static function ($id) use ($other) {
    return array_map('intval', $other->query(
        "SELECT msClients, msSessClients FROM multicastSessions WHERE msID = $id"
    )->fetch(\PDO::FETCH_NUM));
};

/**
 * What Post_Stage3.php runs for one loaded task.
 *
 * @param Task $Task the task
 *
 * @return string the answer to FOS
 */
$checkout = static function (Task $Task) {
    FogTestHarness::setStatic('FOGBase', 'Host', new Host((int)$Task->get('hostID')));
    $queue = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))->newInstanceWithoutConstructor();
    foreach (['Task' => $Task, 'imagingTask' => true, 'Image' => $Task->getImage()] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    ob_start();
    $queue->checkout();
    return (string)ob_get_clean();
};

/**
 * Makes the first $losses writes of $what to $table fail with $errno.
 */
$lose = static function ($what, $table, $errno, $losses) use ($other) {
    $other->exec('DROP TRIGGER IF EXISTS `lose`');
    $other->exec('DELETE FROM `runs`');
    if ($losses < 1) {
        return;
    }
    $other->exec(
        "CREATE TRIGGER `lose` BEFORE $what ON `$table` FOR EACH ROW BEGIN "
        . 'INSERT INTO `runs` VALUES (1); '
        . "IF (SELECT COUNT(*) FROM `runs`) <= $losses THEN "
        . "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = $errno, MESSAGE_TEXT = 'refused by the test'; "
        . 'END IF; END'
    );
};
$runs = static function () use ($other) {
    return (int)$other->query('SELECT COUNT(*) FROM `runs`')->fetchColumn();
};

$t = new FogChecks();
$say = static function ($got) {
    return ' (got ' . json_encode($got) . ')';
};

// ------------------------------------------------------- two requests, in turn

$first = [
    'a checkout' => static function (Task $Task) use ($checkout) {
        return '##' === $checkout($Task);
    },
    'a cancel' => static function (Task $Task) {
        return (bool)$Task->cancel();
    },
    'an error report' => static function (Task $Task) use ($markFailed) {
        $markFailed->invoke(null, $Task);
        return true;
    }
];
$result = [
    'a checkout' => [4, ['task.completed'], [4]],
    'a cancel' => [5, ['task.canceled'], [5]],
    'an error report' => [6, ['task.failed'], [6]]
];
foreach ($first as $one => $end) {
    foreach ($first as $two => $endLate) {
        $id = $seed();
        $early = new Task($id);
        $late = new Task($id);
        $late->getHost()->get('snapinjob');
        $t->check("$one ends the task", $end($early) && $result[$one] === $ended($id));
        $before = $rows($id);
        $events->take();
        $t->check("$two after $one is a success", $endLate($late));
        $got = $ended($id);
        $t->check("$two after $one changes no row" . $say($got), $before === $rows($id));
        $heard = $events->take();
        $t->check("$two after $one announces nothing" . $say($heard), [] === $heard);
        $t->check(
            "$two after $one: the late task holds the stored state",
            $result[$one][0] === (int)$late->get('stateID')
        );
    }
}
$id = $seed();
$Task = new Task($id);
$Task->cancel();
$before = $rows($id);
$events->take();
$t->check('a second cancel of the same object is a success', false !== $Task->cancel());
$t->check('and changes nothing', $before === $rows($id) && [] === $events->take());

// ------------------------------------------------- another request wins the row

$once = [
    'a cancel' => ['TASK_CANCELED', [2, 1]],
    'a checkout' => ['HOST_IMAGE_COMPLETE', [1, 2]]
];
foreach ($once as $one => list($name, $left)) {
    foreach ([1213, 1020] as $errno) {
        // Before the state is saved, and after it.
        foreach (['UPDATE' => 'tasks', 'INSERT' => 'webhookEvents'] as $what => $table) {
            $case = "$one that loses with $errno on $table";
            $id = $seed();
            $Task = new Task($id);
            $lose($what, $table, $errno, 1);
            $done = $first[$one]($Task);
            $tries = $runs();
            $lose($what, $table, $errno, 0);
            $t->check("$case is run again" . $say($tries), $done && 2 === $tries);
            $got = $ended($id);
            $t->check("$case ends the task once" . $say($got), $result[$one] === $got);
            $heard = array_count_values($events->take());
            $t->check("$case announces it once" . $say($heard), 1 === ($heard[$name] ?? 0));
            $got = $session($id);
            $t->check("$case leaves the session once" . $say($got), $left === $got);
        }
    }
}

// ----------------------------------------------------- a request that never wins

foreach ([1213 => 3, 1644 => 1] as $errno => $limit) {
    foreach (['UPDATE' => 'tasks', 'INSERT' => 'webhookEvents'] as $what => $table) {
        if (1644 === $errno && 'webhookEvents' === $table) {
            // A refused event is logged and the task ends (ADR 0051).
            continue;
        }
        foreach (['a cancel', 'a checkout'] as $one) {
            $case = "$one that fails with $errno on $table";
            $id = $seed();
            $Task = new Task($id);
            $before = $rows($id);
            $lose($what, $table, $errno, 99);
            $answer = 'a cancel' === $one ? $Task->cancel() : $checkout($Task);
            $tries = $runs();
            $lose($what, $table, $errno, 0);
            $t->check(
                "$case says so" . $say(is_object($answer) ? 'success' : $answer),
                ('a cancel' === $one ? false : 'Failed to update Task') === $answer
            );
            $t->check("$case stops after $limit" . $say($tries), $limit === $tries);
            $t->check("$case changes no row" . $say($ended($id)), $before === $rows($id));
            $t->check("$case: the next one ends the task", $first[$one]($Task) && $result[$one] === $ended($id));
        }
    }
}
// The host update is in the transaction of a checkout.
foreach ([1213, 1020] as $errno) {
    $id = $seed();
    $Task = new Task($id);
    $lose('UPDATE', 'hosts', $errno, 1);
    $answer = $checkout($Task);
    $tries = $runs();
    $lose('UPDATE', 'hosts', $errno, 0);
    $t->check("a checkout that loses with $errno on hosts is run again" . $say([$answer, $tries]), '##' === $answer && 2 === $tries);
    $t->check('and ends the task once' . $say($ended($id)), [4, ['task.completed'], [4]] === $ended($id));
}

// A refused write beside the save takes the save with it.
$id = $seed();
$Task = new Task($id);
$before = $rows($id);
$done = $Task->endOnce(4, 'task.completed', [], static function () {
    throw new \PDOException('refused by the test');
});
$t->check('a refused write beside the save is a failure', null === $done);
$t->check('and the save is rolled back' . $say($ended($id)), $before === $rows($id));

// The caller's own writes are gone with the transaction, so it gets the error.
$id = $seed();
$Task = new Task($id);
$before = $rows($id);
$lose('UPDATE', 'tasks', 1213, 1);
$errno = 0;
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($Task) {
        return $Task->cancel();
    });
} catch (\PDOException $e) {
    $errno = (int)($e->errorInfo[1] ?? 0);
}
$tries = $runs();
$lose('UPDATE', 'tasks', 1213, 0);
$t->check("a cancel that loses in a caller's transaction tells the caller" . $say($errno), 1213 === $errno);
$t->check('with one run, and no row changed' . $say($tries), 1 === $tries && $before === $rows($id));

$id = $seed();
$Task = new Task($id);
$before = $rows($id);
$lose('UPDATE', 'hosts', 1644, 99);
$answer = $checkout($Task);
$lose('UPDATE', 'hosts', 1644, 0);
$t->check('a checkout whose host update is refused says so' . $say($answer), 'Failed to update host' === $answer);
$t->check('and the task is still active, with no event', $before === $rows($id));
$t->check('and the next checkout ends it', '##' === $checkout($Task) && [4, ['task.completed'], [4]] === $ended($id));

$t->finish();
