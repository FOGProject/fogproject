<?php
/**
 * FOG_FIRMWARE_WITH_DEPLOY on `after` (#3147): a deploy that ends gets a
 * Firmware Update task of its own.
 *
 * The real TaskQueue::checkout() ends a deploy on a real database:
 *
 *   - firmware may start now: one queued task, with the shutdown flag of the
 *     deploy. FOS is told not to power off and to run it in the same boot. A
 *     completion that FOS posts again gets the same answer and no second task;
 *   - the window is closed: no task, so the host boots its new system. One
 *     scheduled task for the next opening, and a line in the task log;
 *   - the limit is reached: the same, half an hour later;
 *   - the tasks that wait count toward the limit too;
 *   - a schedule made here is moved or removed by a later deploy, and one that
 *     a person made is left alone;
 *   - a failed deploy is followed as well, and wakes a host that powers off;
 *   - `off`, `before`, a capture, a debug deploy, a WIM image, a pending host,
 *     a deploy that updated firmware first and a model without firmware
 *     updates get nothing.
 *
 * runAt() is also run with a fixed clock, over midnight and over the change to
 * summer time.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_fw_after_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/firmware-after-deploy-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware after deploy: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';
require __DIR__ . '/lib/no-rand-wait.php';

use FOG\Items\Host;
use FOG\Items\ScheduledTask;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Util\FirmwareAfterDeploy;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareHold;

FogTestHarness::boot('firmware-after-deploy');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);

$db = 'fog_fw_after_' . getmypid();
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
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $other->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
foreach ([1 => ['Deploy', 'type=down'], 2 => ['Capture', 'type=up'], 8 => ['Multicast', 'type=down mc=yes'],
    15 => ['Deploy - Debug', 'type=down isdebug=yes'], 17 => ['Deploy - No Snapins', 'type=down'],
    30 => ['Firmware Update', 'mode=fwupdate']] as $id => list($name, $args)) {
    $other->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES ($id, '$name', 'download', '$args')");
}
$other->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES (1, 'disk', 'disk')");
$other->exec("INSERT INTO images (imageID, imageName, imagePath, imageEngine) VALUES (2, 'wim', 'wim', 'wim')");
$other->exec("INSERT INTO hardwareModels (hwmID, hwmName, hwmFirmwarePolicy) VALUES (1, 'locked', 'none')");
// The test names its own task ids, from 1001. FOG's come after them.
$other->exec('ALTER TABLE tasks AUTO_INCREMENT = 5000');
directoryTestBindPdodb($pdo);
// Not UTC, so a schedule made in the wrong time zone fails.
$zone = 'America/New_York';
FogTestHarness::setStatic('FOGBase', 'TimeZone', $zone);

// Takes the wake on LAN request.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class () {
    public function process(...$args)
    {
        return [];
    }
    public function isAvailable(...$args)
    {
        return [];
    }
});

$t = new FogChecks();
$say = static function ($got) {
    return ' (got ' . json_encode($got) . ')';
};
$set = static function ($mode, $window = '', $max = '0') {
    $cache = [];
    foreach ([
        FirmwareApproval::DEPLOY_SETTING => $mode,
        FirmwareApproval::SETTING => 'required',
        FirmwareHold::WINDOW => $window,
        FirmwareHold::MAX => $max
    ] as $key => $value) {
        $cache[$key] = ['value' => $value, 'ts' => time() + 3600];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
/**
 * One host in a running task. Returns the id of both.
 */
$seed = static function (array $task = [], array $host = []) use ($other) {
    static $id = 0;
    $id++;
    $insert = static function ($table, array $row) use ($other) {
        $other->prepare(
            "INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES ('
            . implode(',', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    };
    $insert('hosts', $host + ['hostID' => $id, 'hostName' => "after$id", 'hostImage' => 1, 'hostPending' => '0']);
    $insert('hostMAC', ['hmHostID' => $id, 'hmMAC' => sprintf('02:00:00:00:00:%02x', $id), 'hmPrimary' => '1']);
    $insert('tasks', $task + ['taskID' => 1000 + $id, 'taskName' => "deploy $id", 'taskHostID' => $id,
        'taskStateID' => 3, 'taskTypeID' => 1, 'taskImageID' => 1, 'taskShutdown' => '1',
        'taskCreateBy' => 'pat', 'taskCheckIn' => '2026-01-01 00:00:00']);
    return $id;
};
/**
 * What Post_Stage3.php runs. Returns the answer and the headers behind it.
 */
$checkout = static function ($id) {
    $Task = new Task(1000 + $id);
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $class = new \ReflectionClass('FOG\TaskHandling\TaskQueue');
    $queue = $class->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
        'StorageNode' => (new StorageNode())->set('id', 9)
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    ob_start();
    $queue->checkout();
    $answer = (string)ob_get_clean();
    // The CLI has no headers, so ask for the list behind them.
    $headers = $class->getMethod('_finalActionHeaders');
    if (PHP_VERSION_ID < 80100) {
        $headers->setAccessible(true);
    }
    return [$answer, $headers->invoke(null, $Task)];
};
$rows = static function ($sql) use ($other) {
    return $other->query($sql)->fetchAll(\PDO::FETCH_NUM);
};
$queued = static function ($id) use ($rows) {
    return $rows("SELECT taskStateID, taskShutdown, taskCreateBy FROM tasks WHERE taskHostID = $id AND taskTypeID = 30");
};
$scheduled = static function ($id) use ($rows) {
    return $rows(
        'SELECT stType, stShutDown, stOther3, stOther4, stIsGroup, stActive, stDateTime'
        . " FROM scheduledTasks WHERE stGroupHostID = $id AND stTaskTypeID = 30"
    );
};
$warnings = static function ($id) use ($rows) {
    return $rows("SELECT logText FROM taskLog WHERE taskID = " . (1000 + $id) . " AND logType = 'warning'");
};
$follows = static function ($id) use ($rows) {
    $got = $rows("SELECT taskID FROM tasks WHERE taskHostID = $id AND taskTypeID = 30");
    return 1 === count($got) && FirmwareApproval::isAfterDeploy(new Task((int)$got[0][0]));
};
$sameBoot = ['X-FOG-Shutdown' => '0', 'X-FOG-Next' => 'firmware'];

// ------------------------------------------------------------- it may start now

$set('after');
foreach ([1 => 'Deploy', 8 => 'Multicast', 17 => 'Deploy - No Snapins'] as $type => $name) {
    $id = $seed(['taskTypeID' => $type]);
    list($answer, $headers) = $checkout($id);
    $t->check("$name: FOS gets ##" . $say($answer), '##' === $answer);
    $got = $queued($id);
    $t->check(
        "$name: one queued firmware task keeps the shutdown flag and the user" . $say($got),
        [['1', '1', 'pat']] === array_map(static function ($r) {
            return array_map('strval', $r);
        }, $got)
    );
    $t->check("$name: FOS runs it before the final action" . $say($headers), $sameBoot == $headers);
    $t->check("$name: nothing is scheduled", [] === $scheduled($id));
    $t->check("$name: FOS does not wait for a key at its end", $follows($id));
    $state = (int)$rows('SELECT taskStateID FROM tasks WHERE taskID = ' . (1000 + $id))[0][0];
    $t->check("$name: the deploy stays complete", 4 === $state);
}
list($answer, $headers) = $checkout($id);
$t->check('a second completion gets the same answer' . $say($headers), '##' === $answer && $sameBoot == $headers);
$t->check('a second completion queues no second task', 1 === count($queued($id)));

$id = $seed(['taskShutdown' => '0']);
$checkout($id);
$t->check('a deploy that reboots gives a firmware task that reboots', '1' !== (string)$queued($id)[0][1]);

$other->exec("UPDATE taskTypes SET ttKernel = 'custom' WHERE ttID = 30");
$id = $seed();
list(, $headers) = $checkout($id);
$t->check(
    'a task type with a kernel of its own needs a new boot' . $say($headers),
    ['X-FOG-Shutdown' => '0'] === $headers
);
$other->exec("UPDATE taskTypes SET ttKernel = '' WHERE ttID = 30");

// --------------------------------------------------------- it may not start now

$now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
$opens = $now->modify('+2 hours');
$set('after', $opens->format('H:i') . '-' . $now->modify('+3 hours')->format('H:i'));
$id = $seed();
list($answer, $headers) = $checkout($id);
$got = $scheduled($id);
$t->check('closed window: FOS gets ## and its own final action', ['##', ['X-FOG-Shutdown' => '1']] === [$answer, $headers]);
$t->check('closed window: no task holds the host', [] === $queued($id));
$t->check(
    'closed window: one scheduled task at the opening, which wakes the host' . $say($got),
    1 === count($got)
    && ['S', '1', 'pat', '1', '0', '1', $opens->format('Y-m-d H:i')] === array_merge(
        array_map('strval', array_slice($got[0], 0, 6)),
        [(new \DateTimeImmutable('@' . $got[0][6]))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i')]
    )
);
$got = $warnings($id);
$t->check(
    'closed window: the task log of the deploy names the time' . $say($got),
    1 === count($got) && false !== strpos($got[0][0], $opens->format('Y-m-d H:i'))
);
$other->exec('UPDATE tasks SET taskStateID = 3 WHERE taskID = ' . (1000 + $id));
$checkout($id);
$t->check('a second deploy adds no second schedule', 1 === count($scheduled($id)));
// The scheduler marks the task it makes from that schedule.
$t->check(
    'closed window: the scheduler knows the schedule as one that a deploy made',
    FirmwareAfterDeploy::madeSchedule(
        new ScheduledTask((int)$rows("SELECT stID FROM scheduledTasks WHERE stGroupHostID = $id")[0][0])
    )
);
$other->exec("INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID) VALUES ('from the schedule', $id, 1, 30)");
$t->check('a firmware task that a person started waits for a key', !$follows($id));
FirmwareAfterDeploy::mark($id);
$t->check('a marked one does not', $follows($id));
$t->check(
    'the scheduler asks and marks',
    1 === preg_match(
        '/FirmwareAfterDeploy::madeSchedule\(\$Task\)\) \{\s*FirmwareAfterDeploy::mark\(\(int\)\$Item->get\(\'id\'\)\);/',
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/TaskScheduler.php')
    )
);
$other->exec("UPDATE tasks SET taskStateID = 4 WHERE taskHostID = $id AND taskTypeID = 30");

$set('after', '', '1');
$other->exec('UPDATE tasks SET taskStateID = 4');
$busy = $seed(['taskTypeID' => 30, 'taskCheckIn' => gmdate('Y-m-d H:i:s', time() + 86400)]);
$id = $seed();
$checkout($id);
$got = $scheduled($id);
$t->check('limit reached: no task holds the host', [] === $queued($id));
$t->check(
    'limit reached: scheduled for half an hour later' . $say($got),
    1 === count($got) && abs((int)$got[0][6] - time() - FirmwareAfterDeploy::RETRY_SECONDS) < 120
);
$other->exec('UPDATE tasks SET taskStateID = 4 WHERE taskID = ' . (1000 + $busy));

// The hosts of one multicast end together: one task, the rest are scheduled.
$other->exec('UPDATE tasks SET taskStateID = 4');
$ids = [$seed(), $seed(), $seed()];
array_map($checkout, $ids);
$got = [array_map('count', array_map($queued, $ids)), array_map('count', array_map($scheduled, $ids))];
$t->check('limit 1, three hosts: one queued task, two schedules' . $say($got), [[1, 0, 0], [0, 1, 1]] === $got);
$other->exec("UPDATE tasks SET taskCreateTime = taskCreateTime - INTERVAL 3 HOUR WHERE taskTypeID = 30 AND taskHostID = {$ids[0]}");
$id = $seed();
$checkout($id);
$t->check('a task that waits for hours does not fill the limit', 1 === count($queued($id)));
$other->exec('UPDATE tasks SET taskStateID = 4');

// ------------------------------------------- a schedule that waits for the host

$person = static function ($id, $at) use ($other) {
    $other->exec("INSERT INTO scheduledTasks (stName, stType, stTaskTypeID, stGroupHostID, stDateTime) VALUES ('mine', 'S', 30, $id, $at)");
};
$names = static function ($id) use ($rows) {
    return array_column($rows("SELECT stName FROM scheduledTasks WHERE stGroupHostID = $id ORDER BY stID"), 0);
};
$again = static function ($id) use ($other, $checkout) {
    $other->exec('UPDATE tasks SET taskStateID = 3 WHERE taskID = ' . (1000 + $id));
    $checkout($id);
};
$window = $opens->format('H:i') . '-' . $now->modify('+3 hours')->format('H:i');

$set('after', $window);
$id = $seed();
$person($id, time() + 90 * 86400);
$checkout($id);
$t->check('a person\'s later schedule does not stop this one' . $say($names($id)), ['mine', 'Firmware update after deploy'] === $names($id));
$set('after');
$again($id);
$t->check('a queued task takes over the schedule of an earlier deploy only' . $say($names($id)), 1 === count($queued($id)) && ['mine'] === $names($id));

$set('after', $window);
$id = $seed();
$checkout($id);
$other->exec("UPDATE scheduledTasks SET stDateTime = 5, stOther3 = 'old' WHERE stGroupHostID = $id");
$again($id);
$got = $scheduled($id);
$t->check('a later deploy moves the schedule of an earlier one' . $say($got), 1 === count($got) && 'pat' === $got[0][2] && (int)$got[0][6] > time());

$person($id, $soon = time() + 600);
$again($id);
$got = $warnings($id);
$t->check('a person\'s earlier schedule replaces this one' . $say($names($id)), ['mine'] === $names($id));
$made = static function ($id) use ($rows) {
    return FirmwareAfterDeploy::madeSchedule(
        new ScheduledTask((int)$rows("SELECT stID FROM scheduledTasks WHERE stGroupHostID = $id")[0][0])
    );
};
$t->check('the scheduler does not take it for one that a deploy made', !$made($id));
$t->check(
    'and the task log names its time' . $say($got),
    false !== strpos(end($got)[0], (new \DateTimeImmutable('@' . $soon))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i'))
);
$id = $seed();
$person($id, time() - 600);
$checkout($id);
$t->check('a schedule of a person that is past does not count' . $say($names($id)), 2 === count($names($id)));

// ------------------------------------------------------------- a failed deploy

$set('after');
$id = $seed(['taskStateID' => 6]);
FirmwareAfterDeploy::follow(new Task(1000 + $id), new Host($id));
$t->check('a failed deploy is followed', 1 === count($queued($id)));
$wol = static function ($id) use ($rows) {
    return (int)$rows("SELECT taskWOL FROM tasks WHERE taskHostID = $id AND taskTypeID = 30")[0][0];
};
$t->check('a failed deploy that powers off: its firmware task wakes the host', 1 === $wol($id));
$id = $seed(['taskStateID' => 6, 'taskShutdown' => '0']);
FirmwareAfterDeploy::follow(new Task(1000 + $id), new Host($id));
$t->check('a failed deploy that reboots needs no wake', 0 === $wol($id));
$id = $seed();
$checkout($id);
$t->check('a complete deploy needs no wake', 0 === $wol($id));
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskError.php');
$t->check(
    'TaskError follows a deploy after it marked it failed',
    strpos($source, '!self::_markFailed($Task)') < strpos($source, 'FirmwareAfterDeploy::follow($Task, self::$Host)')
);
$id = $seed();
$refused = '';
try {
    FirmwareAfterDeploy::follow(new Task(1000 + $id), new Host($id));
} catch (\Exception $e) {
    $refused = $e->getMessage();
}
$t->check('a host that still has an active task gets no second one', '' !== $refused && [] === $queued($id));
$t->check(
    "the refusal names that task: $refused",
    0 === strpos($refused, 'This host already has an active task: Deploy (')
);

// ------------------------------------------------------------------ not at all

foreach ([
    'off' => ['off', [], []],
    'before' => ['before', [], []],
    'an unknown value' => ['sometimes', [], []],
    'Deploy - Debug' => ['after', ['taskTypeID' => 15], []],
    'a debug task' => ['after', ['taskIsDebug' => '1'], []],
    'a WIM image' => ['after', ['taskImageID' => 2], ['hostImage' => 2]],
    'a pending host' => ['after', [], ['hostPending' => '1']],
    'a firmware first deploy' => ['after', ['taskFirmwareFirst' => '1'], []],
    'a model without firmware updates' => ['after', [], ['hostHardwareModelID' => 1]],
    'a Capture' => ['after', ['taskTypeID' => 2], []]
] as $case => list($mode, $task, $host)) {
    $set($mode);
    $id = $seed($task + ['taskStateID' => 4], $host);
    FirmwareAfterDeploy::follow(new Task(1000 + $id), new Host($id));
    $t->check("$case: nothing follows", [] === $queued($id) && [] === $scheduled($id));
}

// ------------------------------------------------------------- the clock rules

$other->exec('UPDATE tasks SET taskStateID = 4');
$at = static function ($when) use ($zone) {
    $run = FirmwareAfterDeploy::runAt(new \DateTimeImmutable($when, new \DateTimeZone($zone)));
    return null === $run
        ? null
        : (new \DateTimeImmutable('@' . $run))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i');
};
foreach ([
    ['22:00-05:00', '2026-06-10 10:00', '2026-06-10 22:00'],
    ['22:00-05:00', '2026-06-10 23:00', null],
    ['22:00-05:00', '2026-06-10 04:59', null],
    ['22:00-05:00', '2026-06-10 05:00', '2026-06-10 22:00'],
    ['02:00-04:00', '2026-06-10 04:00', '2026-06-11 02:00'],
    ['02:00-04:00', '2026-06-30 23:59', '2026-07-01 02:00'],
    // The day the clock goes from 02:00 to 03:00.
    ['04:00-05:00', '2026-03-07 12:00', '2026-03-08 04:00'],
    ['', '2026-06-10 10:00', null]
] as list($window, $when, $want)) {
    $set('after', $window);
    $got = $at($when);
    $t->check("window \"$window\" at $when" . $say($got), $want === $got);
}
$other->exec("UPDATE tasks SET taskStateID = 3, taskCheckIn = '2037-01-01 00:00:00' WHERE taskID = " . (1000 + $busy));
foreach ([
    ['22:00-05:00', '2026-06-10 23:00', '2026-06-10 23:30'],
    ['22:00-05:00', '2026-06-10 04:45', '2026-06-10 22:00'],
    ['', '2026-06-10 10:00', '2026-06-10 10:30']
] as list($window, $when, $want)) {
    $set('after', $window, '1');
    $got = $at($when);
    $t->check("limit reached, window \"$window\" at $when" . $say($got), $want === $got);
}

$t->finish();
