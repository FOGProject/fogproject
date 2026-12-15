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

// ---------------------------------------------- retract, for an undone capture

Outbox::retract(new Task(101), Outbox::TASK_COMPLETED);
$t->check('retract() removes the event of an undone transition', 0 === $count(101, 'task.completed'));
$t->check('and leaves the other events of the task', 1 === $count(101, 'task.failed'));

// A failure is easier to read with what the fault log said.
if (count($t->failures)) {
    fwrite(STDERR, "fault log:\n" . $faults() . "\n");
}
$t->finish();
