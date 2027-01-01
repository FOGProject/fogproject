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
 *   - a late checkout answers '##', the answer FOS had before. After a cancel
 *     it still clears the client keys of the host: the disk is written;
 *   - a late check-in does not bring the task back, and FOS does not get '##@GO';
 *   - a deadlock (1213) or a changed row (1020) runs the transaction again,
 *     and what comes after the commit still runs once;
 *   - a request that failed leaves the task active, and the next one ends it;
 *   - a cancel that ends the task, of one, of many or of a multicast session,
 *     resets the host token and lock, unless the host has another live task
 *     that FOS can run. A refused reset is logged (#4701).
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
use FOG\Items\MulticastSession;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\TaskManager;
use FOG\TaskHandling\TaskError;

FogTestHarness::boot('task-ends-once');
FogTestHarness::fakeDb();
require __DIR__ . '/lib/outbox-rival-task-manager.php';
require __DIR__ . '/lib/rival-task.php';
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);

/**
 * An event manager that records what is announced.
 */
class EndsOnceEvents extends EventManager
{
    /** @var string[] */
    private $_names = [];
    /** @var callable|null a listener for one test */
    public $on;

    public function notify($event, $eventData = [])
    {
        $this->_names[] = $event;
        if ($this->on) {
            ($this->on)($event, $eventData);
        }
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
$other->exec(
    'INSERT INTO taskTypes (ttID, ttName) VALUES'
    . " (1, 'Deploy'), (2, 'Capture'), (8, 'Multicast'), (12, 'All Snapins')"
);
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
        "INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES ($id, '"
        . sprintf('02:00:00:00:%02x:%02x', $id >> 8, $id & 255) . "', '1')"
    );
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

// Every row of one task, as text, for "changes nothing". Without the host row
// when $host is false.
$rows = static function ($id, $host = true) use ($other) {
    $all = [];
    foreach ([
        'tasks WHERE taskID', 'webhookEvents WHERE wevTaskID', 'taskLog WHERE taskID',
        'hosts WHERE hostID', 'multicastSessions WHERE msID', 'multicastSessionsAssoc WHERE msID',
        'snapinJobs WHERE sjID', 'snapinTasks WHERE stJobID'
    ] as $from) {
        if (!$host && 'hosts WHERE hostID' === $from) {
            continue;
        }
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
 * The TaskQueue of one loaded task, without its constructor.
 *
 * @param Task $Task    the task
 * @param bool $imaging whether it is an imaging task
 *
 * @return \FOG\TaskHandling\TaskQueue
 */
$queueFor = static function (Task $Task, $imaging) {
    FogTestHarness::setStatic('FOGBase', 'Host', new Host((int)$Task->get('hostID')));
    $queue = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => $imaging,
        'Image' => $Task->getImage(),
        'StorageNode' => (new StorageNode())->set('id', 9)
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    return $queue;
};
/**
 * What Post_Stage3.php runs for one loaded task.
 *
 * @param Task $Task the task
 *
 * @return string the answer to FOS
 */
$checkout = static function (Task $Task) use ($queueFor) {
    $queue = $queueFor($Task, true);
    ob_start();
    $queue->checkout();
    return (string)ob_get_clean();
};
/**
 * What Pre_Stage1.php and mc_checkin.php run for one loaded task.
 *
 * @param Task $Task    the task
 * @param bool $imaging whether it is an imaging task
 *
 * @return string the answer to FOS
 */
$checkin = static function (Task $Task, $imaging = false) use ($queueFor) {
    $queue = $queueFor($Task, $imaging);
    ob_start();
    $queue->checkIn();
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
    },
    'a bulk cancel' => static function (Task $Task) {
        return (new TaskManager())->cancel([$Task->get('id')]);
    }
];
$result = [
    'a checkout' => [4, ['task.completed'], [4]],
    'a cancel' => [5, ['task.canceled'], [5]],
    'an error report' => [6, ['task.failed'], [6]],
    'a bulk cancel' => [5, ['task.canceled'], [5]]
];
// A checkout after a cancel writes the host row, and only that (#3436).
$keysOf = static function ($id) use ($other) {
    return $other->query("SELECT hostSecToken, hostPubKey FROM hosts WHERE hostID = $id")
        ->fetch(\PDO::FETCH_NUM);
};
foreach ($first as $one => $end) {
    foreach ($first as $two => $endLate) {
        $id = $seed();
        $early = new Task($id);
        $late = new Task($id);
        $late->getHost()->get('snapinjob');
        $t->check("$one ends the task", $end($early) && $result[$one] === $ended($id));
        $clears = 'a checkout' === $two && 5 === $result[$one][0];
        $before = $rows($id, !$clears);
        $events->take();
        $t->check("$two after $one is a success", $endLate($late));
        $got = $ended($id);
        $t->check(
            "$two after $one changes no row" . ($clears ? ' but the host' : '') . $say($got),
            $before === $rows($id, !$clears)
        );
        if ($clears) {
            $got = $keysOf($id);
            $t->check("$two after $one clears the client keys" . $say($got), ['', ''] === $got);
        }
        $heard = $events->take();
        $t->check("$two after $one announces nothing" . $say($heard), [] === $heard);
        if ('a bulk cancel' === $two) {
            // It works on the ids, not on this object.
            continue;
        }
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
    'a checkout' => ['HOST_IMAGE_COMPLETE', [1, 2]],
    // These two announce nothing here, and _markFailed() leaves the session
    // to its caller.
    'a bulk cancel' => ['', [2, 1]],
    'an error report' => ['', [2, 2]]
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
            $t->check(
                "$case announces it once" . $say($heard),
                '' === $name ? [] === $heard : 1 === ($heard[$name] ?? 0)
            );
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

/**
 * The lines $work writes to the fault log.
 *
 * @param callable $work what to run
 *
 * @return string[]
 */
$logged = static function (callable $work) {
    $log = tempnam(sys_get_temp_dir(), 'ends');
    $was = ini_set('error_log', $log);
    $work();
    ini_set('error_log', (string)$was);
    $lines = file($log);
    unlink($log);
    return $lines;
};

// A refused write beside the save is one line in the fault log, not two.
$id = $seed();
$Task = new Task($id);
$lines = $logged(static function () use ($Task) {
    $Task->endOnce(4, 'task.completed', [], static function () {
        throw new \PDOException('refused by the test');
    });
});
$lines = array_values(preg_grep('/was not (saved|ended) for/', $lines));
$t->check('a refused write beside the save is logged once' . $say($lines), 1 === count($lines));

// save() names the task when the server refuses it, so nothing repeats it.
$id = $seed();
$Task = new Task($id);
$lose('UPDATE', 'tasks', 1644, 99);
$lines = $logged(static function () use ($Task) {
    $Task->cancel();
});
$lose('UPDATE', 'tasks', 1644, 0);
$lines = array_values(preg_grep("/\\b(Task|ID:) $id\\b/", $lines));
$t->check(
    'a refused save names the task once' . $say($lines),
    1 === count($lines) && false !== strpos($lines[0], 'Database save failed')
);
// save() says nothing for a task with neither a host nor a token.
$id = $seed();
$other->exec("UPDATE tasks SET taskHostID = NULL WHERE taskID = $id");
$Task = new Task($id);
$lines = $logged(static function () use ($Task) {
    $Task->cancel();
});
$lines = array_values(preg_grep("/\\b(Task|ID:) $id\\b/", $lines));
$t->check(
    'a task save() refuses in silence is still named once' . $say($lines),
    1 === count($lines) && false !== strpos($lines[0], 'was not saved for')
);

// The cancel of one task and the bulk cancel reset the host token and lock
// (#4701).
$cancelOne = [
    'a cancel' => static function ($id) {
        return is_object((new Task($id))->cancel());
    },
    'a bulk cancel' => static function ($id) {
        return (new TaskManager())->cancel([$id]);
    }
];
$lock = static function ($id) use ($other) {
    $token = md5("token$id");
    $other->exec(
        "UPDATE hosts SET hostInfoKey = '$token', hostInfoLock = 1, hostInfoLockTime = 99 WHERE hostID = $id"
    );
    return $token;
};
// [token, lock, lock time].
$tokenOf = static function ($id) use ($other) {
    $row = $other->query(
        "SELECT hostInfoKey, hostInfoLock, hostInfoLockTime FROM hosts WHERE hostID = $id"
    )->fetch(\PDO::FETCH_NUM);
    return [(string)$row[0], (int)$row[1], (int)$row[2]];
};
foreach ($cancelOne as $name => $cancel) {
    $id = $seed();
    $token = $lock($id);
    $done = $cancel($id);
    $got = $tokenOf($id);
    $t->check(
        "$name gives the host a new token and frees its lock" . $say(array_slice($got, 1)),
        $done && '' !== $got[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
    );
    foreach ([4, 5, 6] as $state) {
        $id = $seed();
        $other->exec("UPDATE tasks SET taskStateID = $state WHERE taskID = $id");
        $token = $lock($id);
        $done = $cancel($id);
        $t->check(
            "$name of a task that ended first ($state) keeps the token and lock" . $say($tokenOf($id)),
            $done && [$token, 1, 99] === $tokenOf($id)
        );
    }
}

// Each host of a bulk cancel gets a token of its own.
$pair = [$seed(), $seed()];
$old = array_map($lock, $pair);
$done = (new TaskManager())->cancel($pair);
$new = array_column(array_map($tokenOf, $pair), 0);
$t->check(
    'a bulk cancel gives each host its own token',
    true === $done && 4 === count(array_unique(array_merge($old, $new)))
);

// A host with another live task that FOS can run keeps its token and lock:
// that task can be between hostgetkey.php and hostinfo.php. A snapin-only task
// does not run in FOS, so it holds nothing back.
$second = static function ($hostID, $typeID, $stateID = 1) use ($other) {
    $taskID = 500 + $hostID;
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID)'
        . " VALUES ($taskID, 'second $hostID', $hostID, $stateID, $typeID)"
    );
    return $taskID;
};
foreach ([
    'a cancel' => static function ($taskID) {
        return is_object((new Task($taskID))->cancel());
    },
    'a bulk cancel' => $cancelOne['a bulk cancel']
] as $name => $cancel) {
    foreach ([1 => 'queued', 2 => 'checked in', 3 => 'in progress'] as $state => $label) {
        $id = $seed();
        $other->exec("UPDATE tasks SET taskTypeID = 2, taskStateID = $state WHERE taskID = $id");
        $snapin = $second($id, 12);
        $token = $lock($id);
        $done = $cancel($snapin);
        $t->check(
            "$name of a snapin task beside a $label capture keeps the token and lock" . $say($tokenOf($id)),
            $done && 5 === $ended($snapin)[0] && [$token, 1, 99] === $tokenOf($id)
        );
    }
    $id = $seed();
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $snapin = $second($id, 12);
    $other->exec("UPDATE snapinJobs SET sjTaskID = $id WHERE sjID = $id");
    $other->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjTaskID, sjStateID) VALUES ($snapin, $id, $snapin, 1)");
    $token = $lock($id);
    $done = $cancel($id);
    $got = $tokenOf($id);
    $t->check(
        "$name of a deploy with a later snapin task resets the token and leaves the snapin queued"
        . $say([array_slice($got, 1), $ended($snapin)[0]]),
        $done && 1 === $ended($snapin)[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
    );
    $t->check(
        "$name ends exactly the job belonging to that deploy",
        5 === (int)$other->query("SELECT sjStateID FROM snapinJobs WHERE sjID = $id")->fetchColumn()
        && 1 === (int)$other->query("SELECT sjStateID FROM snapinJobs WHERE sjID = $snapin")->fetchColumn()
    );
}

// The cancel of a multicast session resets its hosts, by either way.
$sessionCancels = [
    'a session cancel' => static function ($id) {
        return (bool)(new MulticastSession($id))->cancel();
    },
    'a session manager cancel' => static function ($id) {
        return (new MulticastSessionManager())->cancel([$id]);
    }
];
foreach ($sessionCancels as $name => $cancel) {
    $id = $seed();
    $token = $lock($id);
    $done = $cancel($id);
    $got = $tokenOf($id);
    $t->check(
        "$name resets the token of its host" . $say(array_slice($got, 1)),
        $done && 5 === $ended($id)[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
    );
    $id = $seed();
    $other->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID = $id");
    $token = $lock($id);
    $cancel($id);
    $t->check(
        "$name leaves the host of a task that ended first" . $say($tokenOf($id)),
        [$token, 1, 99] === $tokenOf($id)
    );
}

// A completed session resets nothing. A host that never arrived is canceled by
// it, and is reset.
$id = $seed();
$token = $lock($id);
$done = (bool)(new MulticastSession($id))->complete();
$t->check(
    'a completed session keeps the token and lock' . $say($tokenOf($id)),
    $done && 4 === $ended($id)[0] && [$token, 1, 99] === $tokenOf($id)
);
$id = $seed();
$other->exec("UPDATE tasks SET taskStateID = 1 WHERE taskID = $id");
$token = $lock($id);
$done = (bool)(new MulticastSession($id))->complete();
$got = $tokenOf($id);
$t->check(
    'a completed session resets the host it cancels' . $say(array_slice($got, 1)),
    $done && 5 === $ended($id)[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
);

// A session create that fails cancels its tasks, and so does a new All Snapins
// tasking for the other tasks of the host.
$private = static function ($class, $method) {
    $m = new \ReflectionMethod($class, $method);
    if (PHP_VERSION_ID < 80100) {
        $m->setAccessible(true);
    }
    return $m;
};
$id = $seed();
$token = $lock($id);
$private(MulticastSession::class, '_undoCreateForHosts')
    ->invoke(null, new MulticastSession($id), [$id], [$id]);
$got = $tokenOf($id);
$t->check(
    'an undone session create resets the token' . $say(array_slice($got, 1)),
    5 === $ended($id)[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
);
$id = $seed();
$snapin = $second($id, 12);
$token = $lock($id);
$args = [false];
$private(Host::class, '_cancelJobsSnapinsForHost')->invokeArgs(
    (new Host($id))->set('task', new Task($snapin)),
    $args
);
$got = $tokenOf($id);
$t->check(
    'a new All Snapins tasking that cancels the other task resets the token' . $say(array_slice($got, 1)),
    5 === $ended($id)[0] && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
);

// A listener of TASK_CANCELED that saves the host does not write the old token
// back.
$id = $seed();
$token = $lock($id);
$saved = null;
$events->on = static function ($name, $data) use (&$saved) {
    if ('TASK_CANCELED' === $name) {
        $saved = (bool)$data['Host']->set('description', 'heard')->save();
    }
};
(new Task($id))->cancel();
$events->on = null;
$got = $tokenOf($id);
$heard = $other->query("SELECT hostDesc FROM hosts WHERE hostID = $id")->fetchColumn();
$t->check(
    'a listener that saves the host does not bring the old token back'
        . $say([$saved, $heard, $token === $got[0], array_slice($got, 1)]),
    true === $saved && 'heard' === $heard && $token !== $got[0] && [0, 0] === [$got[1], $got[2]]
);
$events->take();

// A task with no host has none to reset.
$id = $seed();
$token = $lock($id);
$other->exec("UPDATE tasks SET taskHostID = NULL, taskTokenHash = '" . str_repeat('b', 64) . "' WHERE taskID = $id");
$lose('UPDATE', 'hosts', 1644, 99);
$done = null;
$lines = $logged(static function () use ($id, &$done) {
    $done = (new Task($id))->cancel();
});
$tries = $runs();
$lose('UPDATE', 'hosts', 1644, 0);
$lines = array_values(preg_grep('/token was not reset/', $lines));
$t->check(
    'a cancel of a hostless task updates no host' . $say([$tries, $lines]),
    is_object($done) && 0 === $tries && [] === $lines && [$token, 1, 99] === $tokenOf($id)
);

// The token reset comes after the task ended: refused, it is logged, and the
// cancel is still a success. Alone, and inside a caller's transaction.
foreach ($cancelOne as $name => $cancel) {
    foreach (['', " in a caller's transaction"] as $where) {
        $id = $seed();
        $done = null;
        $token = $lock($id);
        $lose('UPDATE', 'hosts', 1644, 99);
        $lines = $logged(static function () use ($id, $where, $cancel, &$done) {
            $run = static function () use ($id, $cancel) {
                return $cancel($id);
            };
            $done = '' === $where
                ? $run()
                : FogTestHarness::getStatic('FOGBase', 'DB')->transaction($run);
        });
        $lose('UPDATE', 'hosts', 1644, 0);
        $named = array_values(preg_grep("/token was not reset after a cancel, host $id\\b/", $lines));
        $t->check("$name: a refused token reset$where is one line with the host" . $say($named), 1 === count($named));
        $t->check(
            "$name: with no token in the log",
            !preg_match('/[0-9a-f]{32}/i', implode('', $lines))
        );
        $t->check(
            "and $name$where is a success" . $say([$done, $ended($id)]),
            true === $done && [$token, 1, 99] === $tokenOf($id) && [5, ['task.canceled'], [5]] === $ended($id)
        );
    }
}

// ------------------------------------------ a bulk cancel and a second process

// The checkout ends the task after the bulk cancel starts and before it reads
// the task under the lock.
$id = $seed();
$live = $seed();
$Task = new Task($id);
$rival = new \OutboxRival\TaskManager();
$before = '';
$rival->beforeLock = static function () use ($other, $id, $rows, &$before) {
    $other->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID = $id");
    $before = $rows($id);
};
$t->check('a bulk cancel that loses to a checkout is a success', $rival->cancel([$id, $live]));
$t->check(
    'and leaves the token, the snapin job and the session of that task alone' . $say($ended($id)),
    '' !== $before && $before === $rows($id)
);
$t->check('and cancels the other task' . $say($ended($live)), [5, ['task.canceled'], [5]] === $ended($live));
$left = array_map('intval', $other->query(
    "SELECT (SELECT sjStateID FROM snapinJobs WHERE sjID = $live), (SELECT stState FROM snapinTasks WHERE stJobID = $live),"
    . " (SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = $live), (SELECT hostInfoKey <> '' FROM hosts WHERE hostID = $live)"
)->fetch(\PDO::FETCH_NUM));
$t->check(
    'with its snapin job, its place in the session and its host token' . $say($left),
    [5, 5, 0, 1] === $left && [2, 1] === $session($live)
);

// A cancel that ended the task and not its session (#3409): the next one does
// the session, and nothing of the host.
$id = $seed();
$other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
$t->check('a bulk cancel of a canceled task is a success', (new TaskManager())->cancel([$id]));
$left = array_map('intval', $other->query(
    "SELECT (SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = $id), (SELECT sjStateID FROM snapinJobs WHERE sjID = $id),"
    . " (SELECT hostInfoKey <> '' FROM hosts WHERE hostID = $id)"
)->fetch(\PDO::FETCH_NUM));
$t->check(
    'it takes the task out of its session, and leaves the snapin job and the host' . $say($left),
    [0, 1, 0] === $left && [2, 1] === $session($id)
);

$id = $seed();
$other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
$other->exec("UPDATE snapinJobs SET sjTaskID = $id WHERE sjID = $id");
$t->check('a previously canceled task can retry cancellation of its exact linked job', (new TaskManager())->cancel([$id]));
$t->check(
    'the retry ends the exact job without touching the host token',
    5 === (int)$other->query("SELECT sjStateID FROM snapinJobs WHERE sjID = $id")->fetchColumn()
    && '' === (string)$other->query("SELECT hostInfoKey FROM hosts WHERE hostID = $id")->fetchColumn()
);

// The reaper: a task canceled after its SELECT stays canceled.
$id = $seed();
$live = $seed();
$other->exec("UPDATE tasks SET taskTypeID = 999 WHERE taskID IN ($id, $live)");
$rival = new \OutboxRival\TaskManager();
$rival->beforeLock = static function () use ($other, $id) {
    $other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
};
$reaped = $rival->reapUnrunnable();
// The other seeds have no image row either, so only these two are read.
$t->check(
    'the reaper leaves a task that was canceled in the meantime' . $say($ended($id)),
    [5, [], []] === $ended($id) && !isset($reaped[$id])
);
$got = $ended($live);
sort($got[2]);
$t->check(
    'and ends the live one once, with a state row and a reason' . $say($got),
    [6, ['task.failed'], [6, 6]] === $got && isset($reaped[$live])
);

// ---------------------------------------------------------------- the check-in

$gone = static function ($answer) {
    return 0 === strpos($answer,'No Active Task found for Host: ');
};
$queued = static function ($type = 18) use ($seed, $other) {
    $id = $seed();
    $other->exec("UPDATE tasks SET taskStateID = 1, taskTypeID = $type WHERE taskID = $id");
    return $id;
};

$id = $queued();
$answer = $checkin(new Task($id));
$t->check('a check-in starts the task' . $say($answer), '##@GO' === $answer && [3, [], [3]] === $ended($id));
$heard = $events->take();
$t->check('and announces it' . $say($heard), ['HOST_CHECKIN'] === $heard);

// The cancel lands before the first write of the check-in, then between the
// first and the last. Before the first, a multicast host does not join its
// session either.
foreach ([[1, 'the first', 18], [2, 'the last', 18], [1, 'the first multicast', 8]] as list($nth, $write, $type)) {
    $id = $queued($type);
    $Task = new \OutboxRival\Task($id);
    $before = '';
    $writes = 0;
    $Task->beforeLive = static function () use ($nth, $id, $rows, $events, &$before, &$writes) {
        if (++$writes === $nth) {
            (new Task($id))->cancel();
            $before = $rows($id);
            $events->take();
        }
    };
    $answer = $checkin($Task, 8 === $type);
    $t->check("a check-in canceled before $write write says so" . $say($answer), $gone($answer));
    $t->check(
        'the task stays canceled, and no row changes' . $say($ended($id)),
        [5, ['task.canceled'], [5]] === $ended($id) && $before === $rows($id)
    );
    $heard = $events->take();
    $t->check('and no check-in is announced' . $say($heard), [] === $heard);
}

// A cancel between the first write of a check-in and the join of its session
// ends the only task, so the session ends too, and it stays ended.
$cancels = [
    'a cancel' => static function ($id) {
        return (new Task($id))->cancel();
    },
    'a bulk cancel' => static function ($id) {
        return (new TaskManager())->cancel([$id]);
    },
    'a session cancel' => static function ($id) {
        return (new MulticastSession($id))->cancel();
    }
];
foreach ($cancels as $name => $cancel) {
    $id = $queued(8);
    $other->exec("UPDATE multicastSessions SET msClients = 0, msSessClients = 1, msState = 1 WHERE msID = $id");
    $Task = new \OutboxRival\Task($id);
    $before = '';
    $Task->afterCheckIn = static function () use ($cancel, $id, $rows, &$before) {
        $cancel($id);
        $before = $rows($id);
    };
    $answer = $checkin($Task, true);
    $state = (int)$other->query("SELECT msState FROM multicastSessions WHERE msID = $id")->fetchColumn();
    $t->check("a check-in that loses its session to $name says so" . $say($answer), $gone($answer));
    $t->check(
        'the task and the session stay canceled, and no row changes' . $say([$ended($id), $state]),
        [5, ['task.canceled'], [5]] === $ended($id) && 5 === $state && $before === $rows($id)
    );
    $events->take();
}

// The join adds one to the stored count, also when another host joined after
// this check-in read the session. A count below zero starts at one.
foreach ([[0, 1, 2], [-1, -1, 1]] as list($read, $stored, $want)) {
    $id = $queued(8);
    $other->exec("UPDATE multicastSessions SET msClients = $read, msState = 1 WHERE msID = $id");
    $Task = new \OutboxRival\Task($id);
    $Task->afterCheckIn = static function () use ($other, $id, $stored) {
        $other->exec("UPDATE multicastSessions SET msClients = $stored WHERE msID = $id");
    };
    $answer = $checkin($Task, true);
    $got = array_map('intval', $other->query(
        "SELECT msClients, msState FROM multicastSessions WHERE msID = $id"
    )->fetch(\PDO::FETCH_NUM));
    $t->check(
        "a session with $stored clients has $want after a check-in" . $say([$answer, $got]),
        '##@GO' === $answer && [$want, 3] === $got
    );
    $events->take();
}

// A session that is canceled or deleted during the check-in is not started
// again, and the host is not started without it: no sender would come.
foreach ([
    'canceled' => ['UPDATE multicastSessions SET msClients = 0, msState = 5', [0, 5]],
    'deleted' => ['DELETE FROM multicastSessions', []]
] as $name => list($sql, $want)) {
    $id = $queued(8);
    $Task = new \OutboxRival\Task($id);
    $Task->afterCheckIn = static function () use ($other, $id, $sql) {
        $other->exec("$sql WHERE msID = $id");
    };
    $answer = $checkin($Task, true);
    $got = array_map('intval', $other->query(
        "SELECT msClients, msState FROM multicastSessions WHERE msID = $id"
    )->fetch(\PDO::FETCH_NUM) ?: []);
    $t->check("a $name session is not started again by a check-in" . $say($got), $want === $got);
    $state = (int)$other->query("SELECT taskStateID FROM tasks WHERE taskID = $id")->fetchColumn();
    $t->check(
        "and its host is not started" . $say([$answer, $state]),
        false === strpos((string)$answer, '##@GO') && 3 !== $state
    );
    $events->take();
}

// The multicast manager closed the session and left the task to its checkout.
// A host that boots again before that starts the session again: it has no
// other way to get a stream.
$id = $seed();
(new MulticastSession($id))->complete(true);
$answer = $checkin(new Task($id), true);
$got = array_map('intval', $other->query(
    "SELECT msClients, msState FROM multicastSessions WHERE msID = $id"
)->fetch(\PDO::FETCH_NUM));
$t->check(
    'a host that boots again after its session closed starts it again' . $say([$answer, $got]),
    '##@GO' === $answer && [1, 3] === $got
);
$events->take();

// The task and the join are one write. A start the server refuses takes the
// join back too, so the same host is let in when it asks again: with a client
// counted, it would be refused as a rejoin (#1744). The same for a refused join.
foreach (['tasks', 'multicastSessions'] as $table) {
    $id = $queued(8);
    $other->exec("UPDATE multicastSessions SET msClients = 0, msState = 1 WHERE msID = $id");
    $Task = new \OutboxRival\Task($id);
    $Task->afterCheckIn = static function () use ($lose, $table) {
        $lose('UPDATE', $table, 1644, 99);
    };
    $answer = $checkin($Task, true);
    $lose('UPDATE', $table, 1644, 0);
    $t->check(
        "a check-in refused on $table starts nothing" . $say([$answer, $ended($id), $session($id)]),
        'Failed to update Task' === $answer && [2, [], []] === $ended($id) && [0, 2] === $session($id)
    );
    $answer = $checkin(new Task($id), true);
    $t->check(
        'and the next check-in of that host is let in' . $say([$answer, $session($id)]),
        '##@GO' === $answer && [1, 2] === $session($id)
    );
    $events->take();
}

// The host row is not there for a hostless task: the MAC of the task names it.
$other->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskTokenHash, taskMAC)'
    . " VALUES (900, 'hostless', 1, 18, '" . str_repeat('a', 64) . "', 'aa:bb:cc:dd:ee:ff')"
);
$Task = new Task(900);
$other->exec('UPDATE tasks SET taskStateID = 5 WHERE taskID = 900');
$answer = $checkin($Task);
$t->check(
    'a canceled hostless task is named by its MAC' . $say($answer),
    $gone($answer) && false !== strpos($answer, 'aa:bb:cc:dd:ee:ff')
);

// The node picked during the check-in is saved with the start.
$id = $queued(8);
$answer = $checkin(new Task($id), true);
$node = (int)$other->query("SELECT taskNFSMemberID FROM tasks WHERE taskID = $id")->fetchColumn();
$t->check(
    'an imaging check-in saves its storage node' . $say([$answer, $node]),
    '##@GO' === $answer && 9 === $node && [3, [], [3]] === $ended($id)
);
$events->take();

foreach ([1213, 1020] as $errno) {
    $id = $queued();
    $Task = new Task($id);
    $lose('UPDATE', 'tasks', $errno, 1);
    $answer = $checkin($Task);
    $tries = $runs();
    $lose('UPDATE', 'tasks', $errno, 0);
    $t->check(
        "a check-in that loses with $errno is run again" . $say([$answer, $tries]),
        '##@GO' === $answer && 3 === $tries && [3, [], [3]] === $ended($id)
    );
}
$id = $queued();
$Task = new Task($id);
$before = $rows($id);
$lose('UPDATE', 'tasks', 1644, 99);
$answer = $checkin($Task);
$lose('UPDATE', 'tasks', 1644, 0);
$t->check(
    'a check-in that is refused says so, and changes nothing' . $say($answer),
    'Failed to update task' === $answer && $before === $rows($id)
);

// A host that waits in line polls this every few seconds.
$id = $queued();
(new Task($id))->taskCheckIn();
$Task = new \OutboxRival\Task($id);
$writes = 0;
$Task->beforeLive = static function () use (&$writes) {
    $writes++;
};
$t->check('a poll that changes nothing takes no lock', true === $Task->taskCheckIn() && 0 === $writes);

// The scheduler puts a task whose check-in expired back in the queue.
$expired = static function () use ($queued, $other) {
    $id = $queued();
    $other->exec(
        "UPDATE tasks SET taskStateID = 2, taskCheckIn = '2020-01-01 00:00:00',"
        . " taskScheduledStartTime = '2020-01-01 00:00:00' WHERE taskID = $id"
    );
    return $id;
};
$id = $expired();
$t->check('an expired check-in goes back in the queue', true === (new Task($id))->expireTaskCheckin());
$got = $other->query("SELECT taskStateID, taskScheduledStartTime FROM tasks WHERE taskID = $id")->fetch(\PDO::FETCH_NUM);
$t->check('with no start time' . $say($got), 1 === (int)$got[0] && null === $got[1]);
$id = $expired();
$Task = new Task($id);
(new Task($id))->cancel();
$before = $rows($id);
$t->check(
    'an expired check-in of a canceled task stays canceled',
    false === $Task->expireTaskCheckin() && $before === $rows($id)
);

$t->finish();
