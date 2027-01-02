<?php
/**
 * The webhook outbox: one event per task outcome, written with the state change.
 *
 * ADR 0051 section 6. FOG\Webhook\Outbox::transition() runs a task save and
 * the webhookEvents insert in one transaction. This checks, on a real server:
 *
 *   - the payload: the id is a v4 UUID, occurredAt ends in Z, data holds ids
 *     only, and no key looks like a secret
 *   - one row per (task, wire name): a second call adds none
 *   - a save that throws leaves no event row and no state change
 *   - a save that works but whose event insert is refused still returns true,
 *     keeps the state change, and writes a fault line
 *   - the fire sites call the outbox, driven through the real methods:
 *     Task::cancel() (task.canceled and the TASK_CANCELED event) and
 *     TaskError's failure path (task.failed). The checkout() site is driven in
 *     tests/checkout-retry.test.php, which already runs the real method.
 *   - every other cancel of a task row goes through
 *     TaskManager::cancelTaskRows() (#3406): the event, the task log row and
 *     the U-Boot file, driven through the real callers
 *   - every completion that is not a checkout goes through
 *     TaskManager::completeTaskRows() (#3409), driven the same way
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_webhook_outbox_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/webhook-outbox.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP webhook outbox: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

use FOG\Base\EventManager;
use FOG\Items\Task;
use FOG\TaskHandling\TaskError;
use FOG\Webhook\Outbox;

FogTestHarness::boot('webhook-outbox');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED);

/**
 * An event manager that records what is announced.
 */
class OutboxRecordingEvents extends EventManager
{
    /** @var string[] */
    private $_names = [];

    public function notify($event, $eventData = [])
    {
        $this->_names[] = $event;
        return false;
    }

    /**
     * Forgets what was announced. A method rather than a write at the call
     * site, because phpstan narrows a property to what was written and reads
     * every later check as constant.
     *
     * @return void
     */
    public function forget()
    {
        $this->_names = [];
    }

    /**
     * @param string $name the event name
     *
     * @return bool whether it was announced since forget()
     */
    public function heard($name)
    {
        return in_array($name, $this->_names, true);
    }
}

// Per-run name (#2532). The creating process drops it at the end.
$db = 'fog_webhook_outbox_' . getmypid();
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
    try {
        $admin->exec("DROP DATABASE IF EXISTS `$db`");
    } catch (\Throwable $e) {
        fwrite(STDERR, 'cannot drop ' . $db . ': ' . $e->getMessage() . "\n");
    }
});
// The application's connection (native prepares, unbuffered), and a second
// one that only reads, so a read never sits on the first one's open cursor.
$pdo = new \PDO(
    directoryTestDsn($db),
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
$reader = new \PDO(
    directoryTestDsn($db),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}
$pdo->exec("SET SESSION sql_mode=''");
foreach ([1 => 'Queued', 2 => 'Check-In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
// Hostless tasks, Queued, of task type 1. A hostless task is valid only with
// a boot token hash (Task::_hasHostOrToken()).
$hash = str_repeat('a', 64);
foreach ([101, 102, 103, 104] as $id) {
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID,'
        . " taskMAC, taskTokenHash) VALUES ($id, 'outbox test', 1, 1, 0,"
        . " 'aa:bb:cc:dd:ee:ff', '$hash')"
    );
}
directoryTestBindPdodb($pdo);

$events = new OutboxRecordingEvents();
FogTestHarness::setStatic('FOGBase', 'EventManager', $events);

$faultDir = rtrim(FOG_LOG_DIR, '/') . '/faults';
@mkdir($faultDir, 0777, true);
$faults = function () use ($faultDir) {
    $text = '';
    foreach ((array)glob($faultDir . '/*.log') as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
};
$one = function ($sql) use ($reader) {
    return $reader->query($sql)->fetchColumn();
};
$count = function ($taskID, $wire = null) use ($reader) {
    $sql = 'SELECT COUNT(*) FROM webhookEvents WHERE wevTaskID = ' . (int)$taskID
        . (null === $wire ? '' : " AND wevWireName = '$wire'");
    return (int)$reader->query($sql)->fetchColumn();
};
$state = function ($taskID) use ($reader) {
    return (int)$reader->query(
        'SELECT taskStateID FROM tasks WHERE taskID = ' . (int)$taskID
    )->fetchColumn();
};

$t = new FogChecks();

// ------------------------------------------------------------ the payload

$when = new \DateTime('2026-12-12 10:20:30', new \DateTimeZone('America/Chicago'));
$sample = (new Task())
    ->set('id', 55)
    ->set('hostID', 7)
    ->set('typeID', 1)
    ->set('stateID', 4);
$uuid = Outbox::uuid();
$payload = Outbox::payload($sample, 'task.completed', $uuid, $when);
$t->check(
    'the event id is a version 4 UUID',
    1 === preg_match(
        '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
        $payload['id']
    )
);
$t->check('two UUIDs differ', Outbox::uuid() !== Outbox::uuid());
$t->check(
    'occurredAt is UTC and ends in Z',
    '2026-12-12T16:20:30Z' === $payload['occurredAt']
);
$t->check('type is the wire name', 'task.completed' === $payload['type']);
$t->check(
    'data holds the four ids and nothing else',
    ['taskID', 'hostID', 'taskTypeID', 'stateID'] === array_keys($payload['data'])
    && [55, 7, 1, 4] === array_values($payload['data'])
);
$hostless = Outbox::payload(
    (new Task())->set('id', 56)->set('hostID', 0)->set('typeID', 1)->set('stateID', 5),
    'task.canceled',
    $uuid,
    $when
);
$t->check('a hostless task has hostID null, not 0', null === $hostless['data']['hostID']);
$keys = [];
array_walk_recursive($payload, function ($v, $k) use (&$keys) {
    $keys[] = (string)$k;
});
$secretLike = array_filter($keys, function ($k) {
    return 1 === preg_match('/secret|token|key|pass|hash|cred/i', $k);
});
$t->check('no payload key looks like a secret', [] === $secretLike);

// -------------------------------------------------- one row per task and wire

$task = new Task(101);
$task->set('stateID', 4);
$ok = Outbox::transition($task, Outbox::TASK_COMPLETED, function () use ($task) {
    return $task->save();
});
$t->check('transition() returns true when the save worked', true === $ok);
$t->check('and the task state was saved', 4 === $state(101));
$t->check('and one event row exists for it', 1 === $count(101, 'task.completed'));
$stored = json_decode((string)$one('SELECT wevPayload FROM webhookEvents WHERE wevTaskID = 101'), true);
$t->check(
    'the stored payload names the task and the new state',
    is_array($stored)
    && 101 === $stored['data']['taskID']
    && 4 === $stored['data']['stateID']
    && 'task.completed' === $stored['type']
);
$t->check(
    'and its id is the row\'s wevUuid',
    $stored['id'] === $one('SELECT wevUuid FROM webhookEvents WHERE wevTaskID = 101')
);
$t->check('and it is not yet fanned out', 0 === (int)$one('SELECT wevFannedOut FROM webhookEvents WHERE wevTaskID = 101'));
$firstUuid = $stored['id'];
$again = Outbox::transition($task, Outbox::TASK_COMPLETED, function () use ($task) {
    return $task->save();
});
$t->check('a second call for the same task and wire returns true', true === $again);
$t->check('and adds no row', 1 === $count(101));
$t->check(
    'and is not a fault: the duplicate is ignored, not refused',
    false === strpos($faults(), 'for task 101 was not recorded')
);
$t->check(
    'and keeps the first event id',
    $firstUuid === $one('SELECT wevUuid FROM webhookEvents WHERE wevTaskID = 101')
);
Outbox::transition($task, Outbox::TASK_FAILED, function () use ($task) {
    return $task->save();
});
$t->check('a different wire name for the task is its own row', 2 === $count(101));

// --------------------------------------------------- a save that throws

$task = new Task(102);
$task->set('stateID', 4);
$thrownOut = null;
try {
    $ok = Outbox::transition($task, Outbox::TASK_COMPLETED, function () use ($task) {
        $task->save();
        throw new \RuntimeException('the save died after writing');
    });
} catch (\Throwable $e) {
    $thrownOut = $e;
}
$t->check(
    'a save that throws a non-PDO exception propagates it out of transition()',
    $thrownOut instanceof \RuntimeException
    && 'the save died after writing' === $thrownOut->getMessage()
);
$t->check('and the state it wrote is rolled back', 1 === $state(102));
$t->check('and no event row exists', 0 === $count(102));
$ok = Outbox::transition($task, Outbox::TASK_COMPLETED, function () {
    throw new \PDOException('the server refused the statement');
});
$t->check('a \\PDOException from the save returns false', false === $ok);
$t->check('and writes no event row', 0 === $count(102));
$thrownOut = null;
try {
    Outbox::transitionMany([102], Outbox::TASK_FAILED, function () {
        throw new \LogicException('not a refused statement');
    });
} catch (\Throwable $e) {
    $thrownOut = $e;
}
$t->check(
    'a non-PDO exception from the set update propagates too',
    $thrownOut instanceof \LogicException && 0 === $count(102)
);
$t->check(
    'a \\PDOException from the set update returns false',
    false === Outbox::transitionMany([102], Outbox::TASK_FAILED, function () {
        throw new \PDOException('refused');
    }) && 0 === $count(102)
);
$ok = Outbox::transition($task, Outbox::TASK_COMPLETED, function () {
    return false;
});
$t->check('a save that returns false returns false', false === $ok);
$t->check('and writes no event row', 0 === $count(102));

// ------------------------------- an event insert that is refused, a save that worked

$pdo->exec('RENAME TABLE webhookEvents TO webhookEventsAway');
$task = new Task(103);
$task->set('stateID', 4);
$thrownOut = null;
try {
    $ok = Outbox::transition($task, Outbox::TASK_COMPLETED, function () use ($task) {
        return $task->save();
    });
} catch (\Throwable $e) {
    $thrownOut = $e;
}
$pdo->exec('RENAME TABLE webhookEventsAway TO webhookEvents');
$t->check('a refused event insert never throws out of transition()', null === $thrownOut);
$t->check('and the save still counts: true', true === $ok);
$t->check('and the task state change is kept', 4 === $state(103));
$t->check('and no event row exists', 0 === $count(103));
$t->check(
    'and a fault line says the event was not recorded',
    false !== strpos($faults(), 'Webhook event task.completed for task 103 was not recorded')
);

// ---------------------------------------------------------- the fire sites

$task = new Task(104);
$events->forget();
$task->cancel();
$t->check('Task::cancel() saves the Canceled state', 5 === $state(104));
$t->check('and writes the task.canceled event', 1 === $count(104, 'task.canceled'));
$t->check('and announces TASK_CANCELED', $events->heard('TASK_CANCELED'));

$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID,'
    . " taskMAC, taskTokenHash) VALUES (105, 'outbox failed', 3, 1, 0,"
    . " 'aa:bb:cc:dd:ee:ff', '$hash')"
);
$failTask = new Task(105);
$markFailed = new \ReflectionMethod(TaskError::class, '_markFailed');
if (PHP_VERSION_ID < 80100) {
    $markFailed->setAccessible(true);
}
$markFailed->invoke(null, $failTask);
$t->check('TaskError saves the Failed state', 6 === $state(105));
$t->check('and writes the task.failed event', 1 === $count(105, 'task.failed'));
$t->check(
    'whatever the task type: the event row carries the type id',
    1 === (int)json_decode(
        (string)$one('SELECT wevPayload FROM webhookEvents WHERE wevTaskID = 105'),
        true
    )['data']['taskTypeID']
);

// ----------------------------- the set forms, through their real callers

foreach ([201, 202, 203, 301, 302] as $id) {
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID,'
        . " taskMAC, taskTokenHash) VALUES ($id, 'outbox bulk', 1, 1, 0,"
        . " 'aa:bb:cc:dd:ee:ff', '$hash')"
    );
}
$manager = new FOG\Managers\TaskManager();
$manager->cancel([201, 202, 203]);
$t->check(
    'TaskManager::cancel() moves the three tasks to Canceled',
    [5, 5, 5] === [$state(201), $state(202), $state(203)]
);
$t->check(
    'and writes three task.canceled rows',
    3 === (int)$one("SELECT COUNT(*) FROM webhookEvents WHERE wevWireName = 'task.canceled' AND wevTaskID IN (201, 202, 203)")
);
$bulk = json_decode(
    (string)$one('SELECT wevPayload FROM webhookEvents WHERE wevTaskID = 202'),
    true
);
$t->check(
    'each row names its task and the Canceled state, hostless as null',
    is_array($bulk)
    && 202 === $bulk['data']['taskID']
    && 5 === $bulk['data']['stateID']
    && null === $bulk['data']['hostID']
    && 'task.canceled' === $bulk['type']
);
$t->check(
    'the three rows have three different event ids',
    3 === (int)$one('SELECT COUNT(DISTINCT wevUuid) FROM webhookEvents WHERE wevTaskID IN (201, 202, 203)')
);
$manager->cancel([201, 202, 203]);
$t->check(
    'a second bulk cancel of the same ids adds no row',
    3 === (int)$one("SELECT COUNT(*) FROM webhookEvents WHERE wevTaskID IN (201, 202, 203)")
);
$pdo->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID = 301");
$manager->cancel([301]);
$t->check(
    'a task that is already Complete is not canceled and is not announced',
    4 === $state(301) && 0 === $count(301)
);
$pdo->exec("UPDATE tasks SET taskStateID = 1 WHERE taskID = 301");

$reaped = $manager->reapUnrunnable();
$t->check(
    'reapUnrunnable() fails the two tasks whose host is gone',
    isset($reaped[301], $reaped[302]) && 6 === $state(301) && 6 === $state(302)
);
$t->check(
    'and writes a task.failed row for each',
    1 === $count(301, 'task.failed') && 1 === $count(302, 'task.failed')
);
$t->check(
    'and no task.failed row for a task it left alone',
    0 === $count(201, 'task.failed')
);
$manager->reapUnrunnable();
$t->check(
    'a second pass adds no row',
    1 === $count(301, 'task.failed') && 1 === $count(302, 'task.failed')
);

// A refused set insert: the update still commits, a fault says why.
$pdo->exec(
    'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID,'
    . " taskMAC, taskTokenHash) VALUES (204, 'outbox bulk', 1, 1, 0,"
    . " 'aa:bb:cc:dd:ee:ff', '$hash')"
);
$pdo->exec('RENAME TABLE webhookEvents TO webhookEventsAway');
$thrownOut = null;
try {
    $manager->cancel([204]);
} catch (\Throwable $e) {
    $thrownOut = $e;
}
$pdo->exec('RENAME TABLE webhookEventsAway TO webhookEvents');
$t->check(
    'a refused set insert never throws out of cancel(), and the cancel is kept',
    null === $thrownOut && 5 === $state(204) && 0 === $count(204)
);
$t->check(
    'and a fault line says the events were not recorded',
    false !== strpos($faults(), 'Webhook event task.canceled for 1 tasks was not recorded')
);

// ------------------- the other cancels of a task row go the same way (#3406)

/**
 * Stands in for the SSH wrapper: counts the U-Boot connects and records the
 * files UbootTftpSync deletes. Every path exists.
 */
class OutboxSshSpy
{
    /** @var int */
    private $_connects = 0;

    /** @var string[] */
    private $_deleted = [];

    /** @var string[] content by file name, until its next removal */
    private $_written = [];

    /** @var callable|null runs at each connect */
    public $probe;

    public function __set($name, $value)
    {
    }

    public function connect()
    {
        if (null !== $this->probe) {
            call_user_func($this->probe);
        }
        $this->_connects++;
        return true;
    }

    public function exists($path)
    {
        return true;
    }

    public function unlinkFile($path)
    {
        $this->_deleted[] = basename($path);
        unset($this->_written[basename($path)]);
    }

    public function put($local, $remote)
    {
        $this->_written[basename($remote)] = (string)file_get_contents($local);
        return true;
    }

    public function sftp_chmod($path, $mode)
    {
        return true;
    }

    public function sftp_stat($path)
    {
        return false;
    }

    /**
     * @param int $hostID the host
     *
     * @return string the boot file written since its last removal
     */
    public function written($hostID)
    {
        return $this->_written[sprintf('01-02-00-00-00-00-%02x', $hostID)] ?? '';
    }

    public function disconnect()
    {
    }

    /**
     * A method for the same reason as OutboxRecordingEvents::forget().
     *
     * @return void
     */
    public function forget()
    {
        $this->_connects = 0;
        $this->_deleted = [];
        $this->_written = [];
    }

    /**
     * @return int connects since forget()
     */
    public function connects()
    {
        return $this->_connects;
    }

    /**
     * @param int $hostID a host given its MAC by $addHost
     *
     * @return bool whether its U-Boot file was deleted since forget()
     */
    public function deleted($hostID)
    {
        return in_array(sprintf('01-02-00-00-00-00-%02x', $hostID), $this->_deleted, true);
    }
}

/**
 * A host whose active task and snapin job are given, not loaded.
 */
class OutboxStubHost extends \FOG\Items\Host
{
    public $parts = [];

    public function get($key = '')
    {
        if (array_key_exists($key, $this->parts)) {
            return $this->parts[$key];
        }
        return parent::get($key);
    }
}

class OutboxStubSnapinTask extends \FOG\Items\SnapinTask
{
    public $snapin;

    public function getSnapin()
    {
        return $this->snapin;
    }
}

$ssh = new OutboxSshSpy();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);

// A live snapin job of a host, with one live snapin task, or with none.
$addJob = function ($jobID, $hostID, $snapinTaskID = 0) use ($pdo) {
    $pdo->exec(
        "INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ($jobID, $hostID, 1)"
    );
    if ($snapinTaskID > 0) {
        $pdo->exec(
            'INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID)'
            . " VALUES ($snapinTaskID, $jobID, 1, 2)"
        );
    }
};

$addTask = function ($id, $hostID, $typeID, $stateID) use ($pdo, $hash) {
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID,'
        . " taskMAC, taskTokenHash) VALUES ($id, 'outbox 3406', $stateID, $typeID,"
        . " $hostID, 'aa:bb:cc:dd:ee:ff', '$hash')"
    );
};
// [task.canceled event rows, task log rows] of one task.
$owed = function ($taskID) use ($count, $one) {
    return [
        $count($taskID, 'task.canceled'),
        (int)$one('SELECT COUNT(*) FROM taskLog WHERE taskID = ' . (int)$taskID)
    ];
};
// A host with one MAC, so it has one U-Boot file name.
$addHost = function ($hostID) use ($pdo) {
    $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES ($hostID, 'h$hostID')");
    $pdo->exec(
        'INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES'
        . sprintf(" (%d, '02:00:00:00:00:%02x', '1')", $hostID, $hostID)
    );
};
foreach ([11, 12, 19, 21, 22, 23, 31, 32, 41, 42, 51, 52, 53] as $hostID) {
    $addHost($hostID);
}

// Host::cancelQueuedSnapins(). 404 is an imaging task: what a deploy writes.
$addTask(401, 11, 12, 1);
$addTask(402, 11, 13, 3);
$addTask(403, 11, 12, 4);
$addTask(404, 11, 1, 1);
$addTask(405, 19, 12, 1);
$ssh->forget();
\FOG\Items\Host::cancelQueuedSnapins([11, 19]);
$t->check(
    'cancelQueuedSnapins() cancels queued snapins and preserves a running snapin',
    [5, 3] === [$state(401), $state(402)]
);
$t->check(
    'and writes one event row and one log row for the canceled snapin',
    [1, 1] === $owed(401) && [0, 0] === $owed(402)
);
$t->check(
    'and nothing for a finished snapin task',
    4 === $state(403) && [0, 0] === $owed(403)
);
$t->check(
    'and nothing for the imaging task',
    1 === $state(404) && [0, 0] === $owed(404)
);
$t->check(
    'and removes the U-Boot file of the host with no task left, in one SSH session',
    $ssh->deleted(19) && 1 === $ssh->connects()
);
$t->check(
    'and writes the file again for the host with a live task',
    $ssh->deleted(11) && '' !== $ssh->written(11) && '' === $ssh->written(19)
);
\FOG\Items\Host::cancelQueuedSnapins([11, 19]);
$t->check(
    'a second call has nothing to cancel: no row, no SSH session',
    [1, 1] === $owed(401) && 1 === $ssh->connects()
);

// Host::_cancelJobsSnapinsForHost(): every live task but the host's own.
$forNewTasking = new \ReflectionMethod(\FOG\Items\Host::class, '_cancelJobsSnapinsForHost');
if (PHP_VERSION_ID < 80100) {
    $forNewTasking->setAccessible(true);
}
$addTask(411, 12, 12, 1);
$addTask(412, 12, 12, 1);
$addTask(413, 12, 12, 4);
$ssh->forget();
$forNewTasking->invoke(
    (new \FOG\Items\Host())->set('id', 12)->set('task', new Task(411))
);
$t->check(
    '_cancelJobsSnapinsForHost() writes the event and log rows of the other task',
    5 === $state(412) && [1, 1] === $owed(412)
);
$t->check(
    'and nothing for the task the host keeps, or a finished one',
    1 === $state(411) && [0, 0] === $owed(411) && [0, 0] === $owed(413)
);
$t->check('and writes the U-Boot file of the kept task', '' !== $ssh->written(12));
$addTask(421, 13, 12, 1);
$forNewTasking->invoke(
    (new \FOG\Items\Host())->set('id', 13)->set('task', new Task(421))
);
$t->check(
    'with no other task it cancels nothing',
    1 === $state(421) && [0, 0] === $owed(421)
);

// MulticastSession::cancel() and complete().
foreach ([1, 2] as $msID) {
    $pdo->exec(
        "INSERT INTO multicastSessions (msID, msName, msState) VALUES ($msID, 's$msID', 1)"
    );
}
foreach ([[431, 14, 1, 1], [432, 15, 4, 1], [441, 16, 1, 2], [442, 17, 3, 2]] as $row) {
    list($id, $hostID, $stateID, $msID) = $row;
    $addTask($id, $hostID, 8, $stateID);
    (new \FOG\Items\MulticastSessionAssociation())
        ->set('msID', $msID)
        ->set('taskID', $id)
        ->save();
}
(new \FOG\Items\MulticastSession(1))->cancel();
$t->check(
    'MulticastSession::cancel() writes the event and log rows of its live task',
    5 === $state(431) && [1, 1] === $owed(431)
);
$t->check(
    'and leaves a finished task Complete',
    4 === $state(432) && [0, 0] === $owed(432)
);
(new \FOG\Items\MulticastSession(2))->complete();
$t->check(
    'MulticastSession::complete() writes them for a host that never started',
    5 === $state(441) && [1, 1] === $owed(441)
);
$t->check(
    'and completes the received task with no task.canceled row',
    4 === $state(442) && 0 === $count(442, 'task.canceled')
);

// Agent\Snapins::close() on a job that aborts on failure.
$addTask(451, 18, 12, 3);
$addJob(4, 18, 7);
$AbortTask = new Task(451);
$AbortSnapinTask = (new OutboxStubSnapinTask())
    ->set('id', 7)
    ->set('jobID', 4)
    ->set('snapinID', 2)
    ->set('stateID', 1);
$AbortSnapinTask->snapin = (new \FOG\Items\Snapin())
    ->set('id', 2)
    ->set('name', 'probe')
    ->set('file', 'probe.exe');
$AbortHost = (new OutboxStubHost())->set('id', 18)->set('name', 'host18');
$AbortHost->parts = [
    'task' => $AbortTask,
    'snapinjob' => (new \FOG\Items\SnapinJob())
        ->set('id', 4)
        ->set('hostID', 18)
        ->set('abortOnFail', 1)
        ->set('stateID', 1)
];
\FOG\Agent\Snapins::close($AbortHost, $AbortSnapinTask, 1, 'boom');
$t->check(
    'an aborted snapin job writes the event and log rows of its task',
    5 === $state(451) && [1, 1] === $owed(451)
);
$t->check(
    'and the task object the listeners get reads Canceled',
    5 === (int)$AbortTask->get('stateID')
);

$addSession = function ($msID, array $taskIDs) use ($pdo) {
    $pdo->exec(
        "INSERT INTO multicastSessions (msID, msName, msState) VALUES ($msID, 's$msID', 1)"
    );
    foreach ($taskIDs as $taskID) {
        (new \FOG\Items\MulticastSessionAssociation())
            ->set('msID', $msID)
            ->set('taskID', $taskID)
            ->save();
    }
};

// MulticastSessionManager::cancel(). Host 23 also has a queued snapin task.
$addTask(461, 21, 8, 1);
$addTask(462, 22, 8, 4);
$addTask(463, 23, 8, 1);
$addTask(464, 23, 12, 1);
$addSession(3, [461, 462, 463]);
$ssh->forget();
(new \FOG\Managers\MulticastSessionManager())->cancel([3]);
$t->check(
    'MulticastSessionManager::cancel() writes the event and log rows of its live tasks',
    [5, 5] === [$state(461), $state(463)]
    && [1, 1] === $owed(461) && [1, 1] === $owed(463)
);
$t->check(
    'and leaves a finished task Complete',
    4 === $state(462) && [0, 0] === $owed(462)
);
$t->check(
    'and writes the U-Boot file again for the host with another live task',
    $ssh->deleted(21) && '' === $ssh->written(21)
    && $ssh->deleted(23) && '' !== $ssh->written(23) && 1 === $state(464)
);

// SnapinTaskManager::cancel(). Host 32 also has a queued inventory.
$addTask(471, 31, 12, 1);
$addJob(31, 31, 71);
$addTask(472, 32, 12, 1);
$addTask(473, 32, 10, 1);
$addJob(32, 32, 72);
$addTask(474, 31, 12, 4);
$ssh->forget();
(new \FOG\Managers\SnapinTaskManager())->cancel([71, 72]);
$t->check(
    'SnapinTaskManager::cancel() writes the event and log rows of the snapin tasks',
    [5, 5] === [$state(471), $state(472)]
    && [1, 1] === $owed(471) && [1, 1] === $owed(472)
);
$t->check(
    'and leaves a finished task Complete',
    4 === $state(474) && [0, 0] === $owed(474)
);
$t->check(
    'and writes the U-Boot file again for the host with a queued inventory',
    $ssh->deleted(31) && '' === $ssh->written(31)
    && $ssh->deleted(32) && '' !== $ssh->written(32) && 1 === $state(473)
);

// SnapinJobManager::cancel() on jobs whose snapin tasks are gone, the path
// that cancels the task itself. Host 42 also has a queued inventory.
$addTask(481, 41, 12, 1);
$addTask(482, 41, 12, 4);
$addJob(41, 41);
$addTask(483, 42, 12, 1);
$addTask(484, 42, 10, 1);
$addJob(42, 42);
$ssh->forget();
(new \FOG\Managers\SnapinJobManager())->cancel([41, 42]);
$t->check(
    'SnapinJobManager::cancel() writes the event and log rows of the snapin tasks',
    [5, 5] === [$state(481), $state(483)]
    && [1, 1] === $owed(481) && [1, 1] === $owed(483)
);
$t->check(
    'and leaves a finished task Complete',
    4 === $state(482) && [0, 0] === $owed(482)
);
$t->check(
    'and writes the U-Boot file again for the host with a queued inventory',
    $ssh->deleted(41) && '' === $ssh->written(41)
    && $ssh->deleted(42) && '' !== $ssh->written(42) && 1 === $state(484)
);

// One user cancel: TaskManager::cancel() runs the three managers after its
// own transition. Snapin 493 was queued separately and stays active.
$addTask(491, 51, 12, 1);
$addJob(51, 51, 75);
$addTask(492, 52, 8, 1);
$addSession(4, [492]);
$addTask(495, 53, 1, 1);
$addTask(493, 53, 12, 1);
$addJob(53, 53, 76);
(new \FOG\Managers\TaskManager())->cancel([491, 492, 495]);
$t->check(
    'one user cancel reaches the selected snapin job and the emptied session',
    5 === (int)$one('SELECT sjStateID FROM snapinJobs WHERE sjID = 51')
    && 1 === (int)$one('SELECT sjStateID FROM snapinJobs WHERE sjID = 53')
    && 5 === (int)$one('SELECT msState FROM multicastSessions WHERE msID = 4')
);
foreach ([491, 492, 495] as $taskID) {
    $t->check(
        "and task $taskID gets exactly one event row and one log row",
        5 === $state($taskID) && [1, 1] === $owed($taskID)
    );
}
$t->check('the separately queued snapin has no cancellation audit', 1 === $state(493) && [0, 0] === $owed(493));

// Two hosts keep a live task. 61 names a kernel that is not on disk, so its
// file cannot be rendered. 62 must still get its file.
$addHost(61);
$addHost(62);
$pdo->exec("UPDATE hosts SET hostKernel = 'no-such-kernel' WHERE hostID = 61");
$addTask(601, 61, 10, 1);
$addTask(602, 61, 12, 1);
$addTask(621, 62, 10, 1);
$addTask(622, 62, 12, 1);
$ssh->forget();
(new \FOG\Managers\TaskManager())->cancelTaskRows([602, 622]);
$t->check(
    'a host that cannot be rendered is logged, and gets no file',
    false !== strpos($faults(), 'UbootTftpSync::removeMany: host 61:')
    && '' === $ssh->written(61)
);
$t->check('and the next host still gets its file', '' !== $ssh->written(62));

// ---------- the completions that are not a checkout go the same way (#3409)

// [state, task.completed rows, other event rows, task log rows] of one task.
$ended = function ($taskID) use ($count, $one, $state) {
    $completed = $count($taskID, 'task.completed');
    return [
        $state($taskID),
        $completed,
        $count($taskID) - $completed,
        (int)$one('SELECT COUNT(*) FROM taskLog WHERE taskID = ' . (int)$taskID)
    ];
};
$logState = function ($taskID) use ($one) {
    return (int)$one(
        'SELECT taskStateID FROM taskLog WHERE taskID = ' . (int)$taskID
        . ' ORDER BY id DESC LIMIT 1'
    );
};
for ($hostID = 71; $hostID <= 89; $hostID++) {
    $addHost($hostID);
}

// MulticastSession::complete(). 701 checked in, 702 is in progress, 703 never
// started; 704, 705 and 706 already ended.
foreach ([701 => 2, 702 => 3, 703 => 1, 704 => 4, 705 => 5, 706 => 6] as $id => $stateID) {
    $addTask($id, $id - 630, 8, $stateID);
}
$addSession(71, [701, 702, 703, 704, 705, 706]);
$ssh->forget();
(new \FOG\Items\MulticastSession(71))->complete();
$t->check(
    'MulticastSession::complete() writes one task.completed and one log row for each received task',
    [4, 1, 0, 1] === $ended(701) && [4, 1, 0, 1] === $ended(702)
    && [4, 4] === [$logState(701), $logState(702)]
);
$t->check(
    'and cancels the one that never started, with no task.completed row',
    [5, 0, 1, 1] === $ended(703)
);
$t->check('and nothing for a task already Complete', [4, 0, 0, 0] === $ended(704));
$t->check(
    'and a Canceled or Failed task keeps its state',
    [5, 0, 0, 0] === $ended(705) && [6, 0, 0, 0] === $ended(706)
);
$t->check(
    'and removes the U-Boot files of the received tasks',
    $ssh->deleted(71) && $ssh->deleted(72) && !$ssh->deleted(74)
);
$addSession(72, [701, 702]);
(new \FOG\Items\MulticastSession(72))->complete();
$t->check(
    'a second completion adds no row',
    [4, 1, 0, 1] === $ended(701) && [4, 1, 0, 1] === $ended(702)
);
$addTask(707, 77, 8, 3);
$addSession(73, [707]);
(new \FOG\Items\MulticastSession(73))->complete(true);
$t->check(
    'a session that awaits the checkout leaves the task, and announces nothing',
    [3, 0, 0, 0] === $ended(707)
);

// Agent\Snapins::close() on the last snapin of a job.
$closeLast = function ($taskID, $hostID) use ($addJob) {
    $addJob(700 + $hostID, $hostID, 700 + $hostID);
    $SnapinTask = (new OutboxStubSnapinTask())
        ->set('id', 700 + $hostID)
        ->set('jobID', 700 + $hostID)
        ->set('snapinID', 2)
        ->set('stateID', 1);
    $SnapinTask->snapin = (new \FOG\Items\Snapin())
        ->set('id', 2)
        ->set('name', 'probe')
        ->set('file', 'probe.exe');
    $Host = (new OutboxStubHost())->set('id', $hostID)->set('name', 'host' . $hostID);
    $Task = new Task($taskID);
    $Host->parts = [
        'task' => $Task,
        'snapinjob' => (new \FOG\Items\SnapinJob())
            ->set('id', 700 + $hostID)
            ->set('hostID', $hostID)
            ->set('abortOnFail', 1)
            ->set('stateID', 1)
    ];
    \FOG\Agent\Snapins::close($Host, $SnapinTask, 0, 'done');
    return $Task;
};
$addTask(711, 78, 12, 3);
$ClosedTask = $closeLast(711, 78);
$t->check(
    'a finished snapin job writes one task.completed and one log row of its task',
    [4, 1, 0, 1] === $ended(711) && 4 === $logState(711)
);
$t->check(
    'and the task object the listeners get reads Complete',
    4 === (int)$ClosedTask->get('stateID')
);
$addTask(712, 79, 12, 4);
$closeLast(712, 79);
$t->check('and nothing for a task already Complete', [4, 0, 0, 0] === $ended(712));
$addTask(713, 80, 1, 1);
$closeLast(713, 80);
$t->check('and nothing for a deploy', [1, 0, 0, 0] === $ended(713));

// A refused UPDATE: the task does not move, so nothing announces it.
$addTask(714, 81, 12, 3);
$admin->exec(
    "CREATE TRIGGER `$db`.`refuse714` BEFORE UPDATE ON `$db`.`tasks` FOR EACH ROW"
    . ' BEGIN IF NEW.taskID = 714 THEN SIGNAL SQLSTATE \'45000\''
    . " SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
);
$closeLast(714, 81);
$admin->exec("DROP TRIGGER `$db`.`refuse714`");
$t->check('a failed write has no event and no log row', [3, 0, 0, 0] === $ended(714));

// SnapinClient::json(): a legacy client checks in to a job with nothing left.
$addTask(721, 82, 12, 1);
$addJob(782, 82);
$LegacyHost = (new OutboxStubHost())->set('id', 82)->set('name', 'host82');
$LegacyHost->parts = [
    'task' => new Task(721),
    'snapinjob' => (new \FOG\Items\SnapinJob())
        ->set('id', 782)
        ->set('hostID', 82)
        ->set('stateID', 1)
];
$savedHost = FogTestHarness::getStatic('FOGBase', 'Host');
FogTestHarness::setStatic('FOGBase', 'Host', $LegacyHost);
$client = (new \ReflectionClass(\FOG\Client\SnapinClient::class))->newInstanceWithoutConstructor();
$t->check('a legacy client with nothing left is told so', ['error' => 'ns'] === $client->json());
FogTestHarness::setStatic('FOGBase', 'Host', $savedHost);
$t->check(
    'and its snapin task writes one task.completed and one log row',
    [4, 1, 0, 1] === $ended(721) && 4 === $logState(721)
);

/**
 * A host that sends no Wake on LAN packet.
 */
class OutboxNoWakeHost extends \FOG\Items\Host
{
    public function wakeOnLAN()
    {
        return $this;
    }
}
// Host::createImagePackage() with a Wake Up task: Complete when it is sent.
$pdo->exec(
    'INSERT INTO taskTypes (ttID, ttName, ttType, ttIsAccess) VALUES'
    . " (14, 'Wake Up', 'wol', 'both')"
);
$addTask(731, 83, 12, 1);
(new OutboxNoWakeHost(83))->createImagePackage(
    // The members the tasktype getter gives a Wake Up task.
    (object)[
        'id' => 14,
        'name' => 'Wake Up',
        'isImagingTask' => false,
        'isCapture' => false,
        'isDeploy' => false,
        'isMulticast' => false,
        'isSnapinTask' => false,
        'isSnapinTasking' => false,
        'initIDs' => []
    ],
    'Wake',
    false,
    false,
    false,
    false,
    'tester'
);
$wakeID = (int)$one('SELECT MAX(taskID) FROM tasks WHERE taskHostID = 83');
$t->check(
    "and the host's queued snapin task is left alone",
    $wakeID > 731 && [1, 0, 0, 0] === $ended(731)
);
$t->check(
    'a Wake Up task writes one task.completed and one log row',
    $wakeID > 0 && [4, 1, 0, 1] === $ended($wakeID) && 4 === $logState($wakeID)
);

// ---- what a job or a session owes its task: closed after it, files last (#3409)

// Refuses every UPDATE of one task, until $allow().
$refuse = function ($taskID) use ($admin, $db) {
    $admin->exec(
        "CREATE TRIGGER `$db`.`refuse` BEFORE UPDATE ON `$db`.`tasks` FOR EACH ROW"
        . " BEGIN IF NEW.taskID = $taskID THEN SIGNAL SQLSTATE '45000'"
        . " SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
    );
};
$allow = function () use ($admin, $db) {
    $admin->exec("DROP TRIGGER `$db`.`refuse`");
};
$jobState = function ($id) use ($one) {
    return (int)$one("SELECT sjStateID FROM snapinJobs WHERE sjID = $id");
};
$sessionState = function ($id) use ($one) {
    return (int)$one("SELECT msState FROM multicastSessions WHERE msID = $id");
};
// Each: is it a session, the task state at the start, the end state of the
// session or job, and the call. The host, the session and the job of a case
// share one id, and its task is that id + 1000.
$owners = [
    'MulticastSession::complete()' => [true, 3, 4, function ($id) {
        return (new \FOG\Items\MulticastSession($id))->complete();
    }],
    'MulticastSession::complete() of a host that never started' => [true, 1, 4, function ($id) {
        return (new \FOG\Items\MulticastSession($id))->complete();
    }],
    'MulticastSession::cancel()' => [true, 3, 5, function ($id) {
        return (new \FOG\Items\MulticastSession($id))->cancel();
    }],
    'MulticastSessionManager::cancel()' => [true, 3, 5, function ($id) {
        return (new \FOG\Managers\MulticastSessionManager())->cancel([$id]);
    }],
    'SnapinJobManager::cancel()' => [false, 1, 5, function ($id) {
        return (new \FOG\Managers\SnapinJobManager())->cancel([$id]);
    }],
    'SnapinTaskManager::cancel()' => [false, 1, 5, function ($id) {
        return (new \FOG\Managers\SnapinTaskManager())->cancel([$id]);
    }],
    'TaskManager::cancel()' => [false, 1, 5, function ($id) {
        return (new \FOG\Managers\TaskManager())->cancel([$id + 1000]);
    }],
    'TaskManager::cancel() of a multicast task' => [true, 1, 5, function ($id) {
        return (new \FOG\Managers\TaskManager())->cancel([$id + 1000]);
    }],
    'Task::cancel()' => [false, 1, 5, function ($id) {
        return (new Task($id + 1000))->cancel();
    }],
    'Task::cancel() of a multicast task' => [true, 1, 5, function ($id) {
        return (new Task($id + 1000))->cancel();
    }],
    'Host::cancelQueuedSnapins()' => [false, 1, 5, function ($id) {
        \FOG\Items\Host::cancelQueuedSnapins([$id]);
    }],
    'Host::_cancelJobsSnapinsForHost()' => [false, 1, 5, function ($id) use ($forNewTasking) {
        $forNewTasking->invoke(
            (new \FOG\Items\Host())->set('id', $id)->set('task', new Task())
        );
    }]
];
$id = 100;
foreach ($owners as $name => $case) {
    list($isSession, $from, $to, $run) = $case;
    $id++;
    $taskID = $id + 1000;
    $addHost($id);
    $addTask($taskID, $id, $isSession ? 8 : 12, $from);
    if ($isSession) {
        $addSession($id, [$taskID]);
        $ownerState = $sessionState;
    } else {
        $addJob($id, $id, 'SnapinJobManager::cancel()' === $name ? 0 : $id);
        $ownerState = $jobState;
    }
    $refuse($taskID);
    $events->forget();
    $refused = null;
    try {
        $refused = $run($id);
    } catch (\Exception $e) {
        $refused = false;
    }
    $allow();
    $t->check(
        "$name leaves the job or session open when the task write fails, and says so",
        1 === $ownerState($id) && [$from, 0, 0, 0] === $ended($taskID)
        && false === $refused && !$events->heard('TASK_CANCELED')
        && (!$isSession || 1 === (int)$one("SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID = $id"))
    );
    // The next pass, with the write working. The owner is closed by the time
    // the TFTP host is contacted.
    $atConnect = [];
    $ssh->forget();
    $ssh->probe = function () use (&$atConnect, $ownerState, $id) {
        $atConnect[] = $ownerState($id);
    };
    $result = $run($id);
    $ssh->probe = null;
    $t->check("the next $name closes it", $to === $ownerState($id) && false !== $result);
    $t->check(
        "and ends its task with one event row and one log row: $name",
        1 === $count($taskID)
        && 1 === (int)$one("SELECT COUNT(*) FROM taskLog WHERE taskID = $taskID")
        && in_array($state($taskID), [4, 5], true)
    );
    $t->check(
        "and contacts the TFTP host only after the job or session is saved: $name",
        [$to] === array_values(array_unique($atConnect)) && $ssh->deleted($id)
    );
}

// Nothing left to cancel is a success, not a failure.
$t->check(
    'a cancel of a task that already ended is a success',
    true === $manager->cancel([$id + 1000]) && true === $manager->cancel([])
    && true === (new \FOG\Managers\MulticastSessionManager())->cancel([$id])
);
$t->check(
    'and Task::cancel() of it still returns the task, with no second event',
    is_object((new Task($id + 1000))->cancel()) && 1 === $count($id + 1000)
);

// The two callers that hold the job in memory.
$jobHost = function ($taskID, $hostID) {
    $Host = (new OutboxStubHost())->set('id', $hostID)->set('name', 'h' . $hostID);
    $Host->parts = [
        'task' => new Task($taskID),
        'snapinjob' => (new \FOG\Items\SnapinJob())
            ->set('id', $hostID)
            ->set('hostID', $hostID)
            ->set('stateID', 1)
    ];
    return $Host;
};
$holders = [
    'Agent\Snapins::close()' => function ($Host) use ($pdo) {
        $pdo->exec(
            'REPLACE INTO snapinTasks (stJobID, stState, stSnapinID)'
            . ' VALUES (' . (int)$Host->get('id') . ', 1, 2)'
        );
        $SnapinTask = (new OutboxStubSnapinTask())
            ->set('id', (int)$pdo->lastInsertId())
            ->set('jobID', $Host->get('id'))
            ->set('snapinID', 2)
            ->set('stateID', 1);
        $SnapinTask->snapin = (new \FOG\Items\Snapin())
            ->set('id', 2)
            ->set('name', 'probe')
            ->set('file', 'probe.exe');
        \FOG\Agent\Snapins::close($Host, $SnapinTask, 0, 'done');
    },
    'SnapinClient::json()' => function ($Host) use ($client) {
        $saved = FogTestHarness::getStatic('FOGBase', 'Host');
        FogTestHarness::setStatic('FOGBase', 'Host', $Host);
        $client->json();
        FogTestHarness::setStatic('FOGBase', 'Host', $saved);
    }
];
foreach ($holders as $name => $run) {
    $id++;
    $taskID = $id + 1000;
    $addHost($id);
    $addTask($taskID, $id, 12, 3);
    $addJob($id, $id);
    $Host = $jobHost($taskID, $id);
    $refuse($taskID);
    $events->forget();
    $run($Host);
    $allow();
    $t->check(
        "$name leaves the job open when the task write fails, and announces nothing",
        1 === (int)$Host->get('snapinjob')->get('stateID')
        && 3 === (int)$Host->get('task')->get('stateID')
        && [3, 0, 0, 0] === $ended($taskID)
        && !$events->heard('HOST_SNAPIN_COMPLETE')
    );
    $Host = $jobHost($taskID, $id);
    $atConnect = [];
    $ssh->forget();
    $ssh->probe = function () use (&$atConnect, $Host, $events) {
        $atConnect[] = [
            (int)$Host->get('snapinjob')->get('stateID'),
            $events->heard('HOST_SNAPIN_COMPLETE')
        ];
    };
    $run($Host);
    $ssh->probe = null;
    $t->check(
        "the next $name closes it, and contacts the TFTP host last",
        [4, 1, 0, 1] === $ended($taskID) && [[4, true]] === $atConnect
        && $ssh->deleted($id)
    );
}

// ------------------------------------------ a REST edit of the state (#3409)

$edit = function (Task $EditTask, $stateID, array &$moved) {
    $save = new \ReflectionMethod(\FOG\Router\RouteEntityWrite::class, '_saveEdited');
    if (PHP_VERSION_ID < 80100) {
        $save->setAccessible(true);
    }
    $before = (int)$EditTask->get('stateID');
    return $save->invokeArgs(null, [$EditTask->set('stateID', $stateID), &$moved, $before]);
};
$finish = new \ReflectionMethod(\FOG\Router\RouteEntityWrite::class, '_finishEndedTasks');
if (PHP_VERSION_ID < 80100) {
    $finish->setAccessible(true);
}
$addHost(151);
$addHost(122);
$addTask(1122, 122, 12, 3);
$moved = [];
$ssh->forget();
$t->check('an edit to Complete is saved', true === $edit(new Task(1122), 4, $moved));
$t->check('with its event row', [4, 1, 0, 0] === $ended(1122));
$t->check('and no file work yet', 0 === $ssh->connects() && [1122 => [122, 4]] === $moved);
$finish->invoke(null, $moved);
$t->check(
    'the log row and the U-Boot file follow',
    [4, 1, 0, 1] === $ended(1122) && $ssh->deleted(122)
);
// A bulk edit is one transaction: the file work waits for its COMMIT.
$addTask(1124, 151, 12, 3);
$addTask(1125, 122, 12, 3);
$bulkEdit = new \ReflectionMethod(\FOG\Router\RouteJoining::class, '_joiningUpdate');
$varsOf = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_classVars');
if (PHP_VERSION_ID < 80100) {
    $bulkEdit->setAccessible(true);
    $varsOf->setAccessible(true);
}
$atConnect = [];
$ssh->forget();
$ssh->probe = function () use (&$atConnect, $state) {
    // $state reads on another connection: it sees only what is committed.
    $atConnect[] = [$state(1124), $state(1125)];
};
// An administrator, and the type of the two tasks for the permission registry.
$pdo->exec(
    'INSERT INTO taskTypes (ttID, ttName, ttType, ttIsAccess) VALUES'
    . " (12, 'All Snapins', 'fog', 'both')"
);
FogTestHarness::setStatic('Authorization', '_taskTypes', null);
FogTestHarness::setStatic('Authorization', '_registry', null);
$savedUser = FogTestHarness::getStatic('FOGBase', 'FOGUser');
$admin1 = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin1);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$bulkEdit->invoke(
    null,
    'task',
    $varsOf->invoke(null, 'Task'),
    (object)['ids' => [1124, 1125], 'stateID' => 5]
);
FogTestHarness::setStatic('Authorization', '_permCache', []);
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $savedUser);
}
$ssh->probe = null;
$t->check(
    'a bulk edit contacts the TFTP host once, after its COMMIT',
    [[5, 5]] === $atConnect && $ssh->deleted(151) && $ssh->deleted(122)
);
// The edit loaded the task as active, and a checkout completed it since.
$addTask(1123, 122, 12, 3);
$moved = [];
$LateTask = new Task(1123);
$reader->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = 1123');
$t->check(
    'an edit of a task that another process completed first owes nothing',
    true === $edit($LateTask, 4, $moved)
    && count($moved) < 1 && [4, 0, 0, 0] === $ended(1123)
);

// ---------------------------------------------- retract, for an undone capture

Outbox::retract(new Task(101), Outbox::TASK_COMPLETED);
$t->check('retract() removes the event of an undone transition', 0 === $count(101, 'task.completed'));
$t->check('and leaves the other events of the task', 1 === $count(101, 'task.failed'));

// A failure is easier to read with what the fault log said.
if (count($t->failures)) {
    fwrite(STDERR, "fault log:\n" . $faults() . "\n");
}
$t->finish();
