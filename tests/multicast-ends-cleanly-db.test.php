<?php
/**
 * A multicast session or task that cannot run is ended, and ended right.
 *
 *   - #3458: a task whose session link the database refuses is canceled, with
 *     the snapin job of the same request. The answer is a 500 and the host can
 *     be tasked again. Nothing older than the request is touched;
 *   - #3464: an ended session stores a client count of 0, whatever the copy
 *     that ends it was loaded with, so a host that rebooted gets in again. A
 *     refused rejoin does not move the task;
 *   - #3470: a session whose sender never started is canceled, not completed;
 *   - #3480: an empty percent is stored as 0;
 *   - the end state and the association rows change together or not at all,
 *     also when a storage node asks;
 *   - a session whose image path is missing is canceled after its max wait.
 *
 * The manager cases run the real service loop, with a shell script in place of
 * udp-sender. The 500 is read from a php-cgi child: under the CLI
 * createImagePackage() throws instead of answering.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_mcends_<pid>.
 * FOG_TEST_SERIAL: a new session takes the server-wide multicast port lock.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/multicast-ends-cleanly-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\HookManager;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\MulticastSessionManager;
use FOG\Managers\TaskManager;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportOps;
use FOG\Pages\GroupManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;
use FOG\Service\MulticastManager;
use FOG\Service\MulticastSessionWrites;
use FOG\Service\MulticastTask;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\TaskQueue;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP multicast ends cleanly: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/directory-db-connect.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/** The node lookups ask whether the node answers: yes. */
class McEndsOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

/**
 * Tasks one host with a multicast.
 *
 * @param int  $hostID  the host
 * @param bool $snapins deploy its snapins too
 * @param bool $byName  join the session 'mcends' by its name
 *
 * @return string the error, '' for success
 */
function mcEndsTask($hostID, $snapins = false, $byName = false)
{
    try {
        (new Host($hostID))->createImagePackage(
            Route::getItem('tasktype', 8),
            'mcends',
            false,
            false,
            $snapins ? -1 : false,
            false,
            'fog',
            '',
            $byName
        );
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
}

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('mc-ends-child');
    $db = (string)getenv('MC_ENDS_DB');
    $pdo = new \PDO(
        directoryTestDsn($db),
        (string)getenv('FOG_TEST_USER'),
        (string)getenv('FOG_TEST_PASS'),
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $db);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new McEndsOnline());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    echo 'answered: ' . mcEndsTask(1);
    FogTestHarness::verdict();
}

// --------------------------------------------------------------- parent mode

// Before the classes: their parents load through the booted autoloader.
$pdo = efdBoot('mcends');

/** The real pages, with the auth gate off and the answer captured. */
class McEndsGroupPage extends GroupManagement
{
    use EfdPageStub;
}
/** @see McEndsGroupPage */
class McEndsTaskPage extends TaskManagement
{
    use EfdPageStub;
}

/** The real manager; its loop ends after three passes. */
class McEndsManager extends MulticastManager
{
    /** @var \PDO */
    public static $pdo;
    /** @var int */
    private $_passes = 0;

    public function waitDbReady()
    {
        // An idle loop drops the link.
        FogTestHarness::setStatic('PDODB', '_link', self::$pdo);
        if (++$this->_passes > 3) {
            throw new \LengthException('enough passes');
        }
        if ($this->_passes > 1) {
            self::_waitForSenders();
        }
        // The next pass is due at once: the wait is here, not in the loop.
        static::$zzz = 0;
    }

    /**
     * Waits the second between two passes, or less: until every process that
     * this one started is over. With none there is nothing to wait for.
     *
     * @return void
     */
    private static function _waitForSenders()
    {
        for ($until = microtime(true) + 1; microtime(true) < $until; usleep(10000)) {
            $live = 0;
            foreach (glob('/proc/[0-9]*/stat') ?: [] as $file) {
                // "pid (name) state parent ...": the name can hold a space.
                $stat = (string)@file_get_contents($file);
                $rest = explode(' ', (string)substr($stat, (int)strrpos($stat, ')') + 2));
                $live += 'Z' !== $rest[0] && getmypid() === (int)($rest[1] ?? 0) ? 1 : 0;
            }
            if (0 === $live) {
                return;
            }
        }
    }

    /**
     * Runs the loop.
     *
     * @return string why it ended
     */
    public function passes(): string
    {
        try {
            $this->serviceRun();
        } catch (\LengthException $e) {
            return $e->getMessage();
        }
        return '';
    }
}

/** Makes the node a master in this process, as the Location plugin does. */
class McEndsPromotes extends HookManager
{
    public function processEvent($event, $arguments = [])
    {
        if ('CHECK_NODE_MASTERS' === $event && count($arguments['StorageNodes']) < 1) {
            $Node = Route::getItem('storagenode', 1);
            $Node->isMaster = 1;
            $arguments['StorageNodes'][] = $Node;
            $arguments['MasterIDs'][] = 1;
        }
        if ('CHECK_NODE_MASTER' === $event) {
            $arguments['StorageNode']->isMaster = 1;
        }
    }
}

/** A session whose connection is killed when its end state is set. */
class McEndsDying extends MulticastSession
{
    /** @var int */
    public static $id = 0;
    /** @var \PDO */
    public static $killer;

    public function set($key, $value)
    {
        if ('stateID' === $key && self::$id > 0) {
            self::$killer->exec('KILL ' . self::$id);
            self::$id = 0;
        }
        return parent::set($key, $value);
    }
}

/** The real sender task with a command of the test's own. */
class McEndsSender extends MulticastTask
{
    /** @var string */
    public $command = '';
    /** @var bool wait until the command is over before the first look */
    public $over = false;

    public function getCMD()
    {
        return 'echo $$ >' . escapeshellarg($this->_pidFile()) . '; ' . $this->command;
    }

    public function closeStdin()
    {
        foreach ((array)$this->procPipes as $pipes) {
            array_map('fclose', (array)$pipes);
        }
    }

    private function _pidFile()
    {
        return FOG_LOG_DIR . '/mcends.pid';
    }

    public function startTasking(
        $cmd,
        $logname,
        $index = 0,
        $itemType = false,
        $filename = false,
        $runAs = null,
        $stdin = null
    ) {
        @unlink($this->_pidFile());
        $made = parent::startTasking($cmd, $logname, $index, $itemType, $filename, $runAs, $stdin);
        // A zombie: over, and nobody has asked for its exit code yet.
        for ($i = 0; $this->over && $i < 500; $i++) {
            $pid = (int)@file_get_contents($this->_pidFile());
            $stat = $pid > 0 ? (string)@file_get_contents("/proc/$pid/stat") : '';
            if (false !== strpos($stat, ') Z ')) {
                break;
            }
            usleep(10000);
        }
        return $made;
    }
}

McEndsManager::$pdo = $pdo;
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new McEndsOnline());
FogTestHarness::setStatic('FOGBase', 'ajax', true);
FogTestHarness::setStatic('FOGBase', 'ips', ['::1']);
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
// The installer makes this directory; logFault() never does.
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);

$work = FOG_LOG_DIR . '/mcends';
mkdir("$work/img", 0700, true);
file_put_contents("$work/img/d1p1.img", 'x');
file_put_contents("$work/udp-sender", "#!/bin/sh\ncat >/dev/null\nexit \$(cat '$work/code')\n");
chmod("$work/udp-sender", 0700);
define('UDPSENDERPATH', "$work/udp-sender");
// A refused delete logs its stack trace here.
ini_set('error_log', "$work/php.log");

$t = new FogChecks();
$say = static function ($got) {
    return ' (got ' . json_encode($got) . ')';
};
$row = static function ($sql) use ($pdo) {
    $row = $pdo->query($sql)->fetch(\PDO::FETCH_NUM);
    return $row ? array_map('intval', $row) : [];
};
$rows = static function ($sql) use ($pdo) {
    return $pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
};
$faults = static function () {
    $text = '';
    foreach (glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-*.log') ?: [] as $file) {
        $text .= (string)file_get_contents($file);
    }
    return $text;
};
/**
 * Runs $work. An old tree lacks the method or the constant: that is a failed
 * check, not the end of the test.
 */
$try = static function (callable $work) {
    try {
        return $work();
    } catch (\Error $e) {
        return $e->getMessage();
    }
};

/** Three hosts with one image and one snapin, and no task. */
$seed = static function () use ($pdo, $work) {
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs',
        'snapinTasks', 'hosts', 'hostMAC', 'images', 'taskLog', 'webhookEvents',
        'taskTypes', 'taskStates', 'imageGroupAssoc', 'nfsGroups',
        'nfsGroupMembers', 'snapins', 'snapinAssoc', 'imageTypes',
        'imagePartitionTypes', 'globalSettings', 'groups', 'groupMembers'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        'globalSettings (settingKey, settingValue)' => "('MULTICASTGLOBALENABLED', '1'), ('MULTICASTSLEEPTIME', '1'),"
            . " ('MULTICASTLOGFILENAME', 'multicast.log'), ('FOG_MULTICAST_MAX_SESSIONS', '64'),"
            . " ('FOG_UDPCAST_STARTINGPORT', '63100'), ('FOG_UDPCAST_MAXWAIT', '10')",
        'taskStates (tsID, tsName)' => "(1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled'), (6, 'Failed')",
        'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttInitrd, ttKernelArgs, ttKernel, ttIsAdvanced)'
            => "(1, 'Deploy', 'i', 'down', 'both', '', 'type=down', '', '0'),"
            . " (8, 'Multicast', 'i', 'down', 'both', '', 'type=down mc=yes', '', '0')",
        'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
        'imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue)' => "(1, 'Everything', 'all')",
        'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)' => "(1, 'mcends', 'img', 1, 1, 9, '1')",
        'nfsGroups (ngID, ngName)' => "(1, 'mcends')",
        'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => "(1, 1, '1')",
        'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
            => "(1, 'mcends', 1, '1', '1', '::1', '$work', '$work', 'fog', 'x', 10)",
        'snapins (sID, sName, sFilePath, sEnabled)' => "(1, 'mcends', 'mcends.sh', '1')",
        'snapinAssoc (saHostID, saSnapinID)' => '(1, 1), (2, 1), (3, 1)',
        'hosts (hostID, hostName, hostImage, hostPending)' => "(1, 'mcends-1', 1, '0'), (2, 'mcends-2', 1, '0'), (3, 'mcends-3', 1, '0')",
        'hostMAC (hmHostID, hmMAC, hmPrimary)' => "(1, '02:00:00:00:00:01', '1'), (2, '02:00:00:00:00:02', '1'), (3, '02:00:00:00:00:03', '1')",
    ] as $into => $values) {
        $pdo->exec("INSERT INTO $into VALUES $values");
    }
};
/** Session 1 with one task per host, task 1 of host 1 and so on. */
$session = static function (array $taskStates, $state = 3, $clients = 0, $port = 63100) use ($pdo) {
    $pdo->exec(
        'INSERT INTO multicastSessions (msID, msName, msState, msImage, msLogPath, msIsDD, msNFSGroupID, msBasePort, msClients, msSessClients, msMaxwait, msPercent)'
        . " VALUES (1, 'mcends', $state, 1, 'img', 1, 1, $port, $clients, " . count($taskStates) . ', 600, 9)'
    );
    foreach ($taskStates as $i => $taskState) {
        $id = $i + 1;
        $pdo->exec(
            'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskMulticastSessionID)'
            . " VALUES ($id, 'mcends', $id, $taskState, 8, 1, 1)"
        );
        $pdo->exec("INSERT INTO multicastSessionsAssoc (msID, tID) VALUES (1, $id)");
    }
};
/** A trigger that refuses every new row of a table. */
$refusal = static function ($table) {
    return "CREATE TRIGGER `refuse` BEFORE INSERT ON `$table` FOR EACH ROW "
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'";
};

// ------------------------------------------- #3458: the link that is refused

foreach (['without snapins' => false, 'with snapins' => true] as $name => $snapins) {
    $seed();
    // Another host's job, which no cancel of host 1 may touch.
    $pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (1, 2, 1)');
    $pdo->exec($refusal('multicastSessionsAssoc'));
    $error = mcEndsTask(1, $snapins);
    $t->check("new session $name: the request fails" . $say($error), 'Unable to create association' === $error);
    $got = $row('SELECT COUNT(*), MAX(taskStateID) FROM tasks');
    $t->check("new session $name: its task is canceled" . $say($got), [1, 5] === $got);
    $got = $row('SELECT COUNT(*) FROM multicastSessions');
    $t->check("new session $name: the session is gone" . $say($got), [0] === $got);
    $got = $row('SELECT COUNT(*), SUM(sjStateID = 5) FROM snapinJobs WHERE sjHostID = 1');
    $t->check("new session $name: the snapin job is canceled" . $say($got), ($snapins ? [1, 1] : [0, 0]) === $got);
    $got = $row('SELECT COUNT(*), SUM(stState = 5) FROM snapinTasks');
    $t->check("new session $name: and its snapin task" . $say($got), ($snapins ? [1, 1] : [0, 0]) === $got);
    $got = $row('SELECT sjStateID FROM snapinJobs WHERE sjID = 1');
    $t->check("new session $name: the job of another host stays" . $say($got), [1] === $got);
    $pdo->exec('DROP TRIGGER `refuse`');
    $error = mcEndsTask(1, $snapins);
    $got = $row(
        'SELECT (SELECT COUNT(*) FROM tasks WHERE taskStateID = 1), (SELECT COUNT(*) FROM multicastSessions),'
        . ' (SELECT COUNT(*) FROM multicastSessionsAssoc)'
    );
    $t->check("new session $name: the next request works" . $say([$error, $got]), '' === $error && [1, 1, 1] === $got);
}

// The answer a browser gets.
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the 500 of a refused link was not read');
    echo "SKIP the 500 of a refused link: no php-cgi\n";
} else {
    $seed();
    $pdo->exec($refusal('multicastSessionsAssoc'));
    $answer = problemCgi(__FILE__, 'refused', [
        'MC_ENDS_DB' => $database,
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'FOG_TEST_USER' => false === getenv('FOG_TEST_USER') ? 'root' : (string)getenv('FOG_TEST_USER'),
        'FOG_TEST_PASS' => (string)getenv('FOG_TEST_PASS')
    ]);
    $body = json_decode($answer['body'], true);
    $t->check(
        'a refused link answers 500' . $say([$answer['status'], $answer['body']]),
        500 === $answer['status'] && 'Unable to create association' === ($body['error'] ?? null)
    );
    $got = $row('SELECT COUNT(*), MAX(taskStateID) FROM tasks');
    $t->check('and its task is canceled' . $say($got), [1, 5] === $got);
}

foreach (['found by its image' => false, 'joined by name' => true] as $name => $byName) {
    $seed();
    $session([1, 1], 1, -1);
    $before = [$rows('SELECT * FROM multicastSessions'), $rows('SELECT * FROM multicastSessionsAssoc'), $rows('SELECT * FROM tasks')];
    $pdo->exec($refusal('multicastSessionsAssoc'));
    $error = mcEndsTask(3, false, $byName);
    $t->check("a session $name: the request fails" . $say($error), 'Unable to create association' === $error);
    $got = $row('SELECT COUNT(*), MAX(taskStateID) FROM tasks WHERE taskHostID = 3');
    $t->check("a session $name: the new task is canceled" . $say($got), [1, 5] === $got);
    $t->check(
        "a session $name: it stays, with its other tasks",
        $before === [
            $rows('SELECT * FROM multicastSessions'),
            $rows('SELECT * FROM multicastSessionsAssoc'),
            $rows('SELECT * FROM tasks WHERE taskHostID <> 3')
        ]
    );
}

// What was there before the request, in every table a cancel writes.
$world = static function () use ($rows) {
    return [
        $rows('SELECT * FROM tasks'), $rows('SELECT * FROM taskLog'), $rows('SELECT * FROM snapinJobs'),
        $rows('SELECT * FROM snapinTasks'), $rows('SELECT * FROM multicastSessions'),
        $rows('SELECT * FROM multicastSessionsAssoc')
    ];
};
foreach ([
    // The start of it: the rest names the task, which capture-one-per-image pins.
    'an active deploy' => [1, 1, 'DO 0', 'This host already has an active task'],
    'a disabled image' => [1, 0, "UPDATE images SET imageEnabled = '0'", 'Image is not enabled'],
    'a task the database refuses' => [2, 1, $refusal('tasks'), 'Failed to create task'],
] as $name => list($hostID, $active, $break, $message)) {
    $seed();
    if ($active) {
        $pdo->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID) VALUES (7, 'old', $hostID, 1, 1, 1)");
    }
    $pdo->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (7, $hostID, 1)");
    $pdo->exec('INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES (7, 7, 1, 1)');
    $pdo->exec($break);
    $before = $world();
    $error = mcEndsTask(1);
    $t->check(
        "$name: the request fails" . $say($error),
        'an active deploy' === $name ? 0 === strpos($error, $message) : $message === $error
    );
    $t->check("$name: nothing is canceled", $before === $world());
}

// The group form and Retry incomplete hosts make the session for many hosts.
/** Posts one form for hosts 1 and 2. @return array [status, error] */
$post = static function ($form) {
    efdRequest(
        'retry' === $form ? 'task' : 'group',
        '',
        'retry' === $form
            ? ['sessionid' => '1', 'hostids' => ['1', '2']]
            : ['scheduleType' => 'instant', 'image' => '1']
    );
    $GLOBALS['sub'] = 'retry' === $form ? 'retryhosts' : 'deploy';
    $GLOBALS['type'] = 8;
    if ('retry' === $form) {
        unset($GLOBALS['id']);
    }
    try {
        if ('retry' === $form) {
            (new McEndsTaskPage())->retryhostsPost();
        } else {
            (new McEndsGroupPage())->deployPost();
        }
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body['error'] ?? null];
    }
    return [0, null];
};
// Session 1 is the canceled one that Retry reads. Session 9 is live, with a
// task and a snapin job of host 3.
$many = static function () use ($seed, $session, $pdo) {
    $seed();
    $session([5, 5], 5);
    $pdo->exec("INSERT INTO `groups` (groupID, groupName) VALUES (1, 'mcends')");
    $pdo->exec('INSERT INTO groupMembers (gmHostID, gmGroupID) VALUES (1, 1), (2, 1)');
    $pdo->exec(
        'INSERT INTO multicastSessions (msID, msName, msState, msImage, msNFSGroupID, msBasePort, msSessClients)'
        . " VALUES (9, 'older', 1, 1, 1, 63200, 1)"
    );
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskMulticastSessionID)'
        . " VALUES (9, 'older', 3, 1, 8, 1, 9)"
    );
    $pdo->exec('INSERT INTO multicastSessionsAssoc (msID, tID) VALUES (9, 9)');
    $pdo->exec('INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES (9, 3, 1)');
};
$older = static function () use ($rows) {
    return [
        $rows('SELECT * FROM multicastSessions WHERE msID <= 9'), $rows('SELECT * FROM tasks WHERE taskID <= 9'),
        $rows('SELECT * FROM multicastSessionsAssoc WHERE msID <= 9'), $rows('SELECT * FROM snapinJobs')
    ];
};
// One id for every row: the insert writes one task and gives no ids.
$oneID = 'CREATE TRIGGER `refuse` BEFORE INSERT ON `tasks` FOR EACH ROW BEGIN SET NEW.taskID = 50; %s END';
foreach (['group', 'retry'] as $form) {
    foreach ([
        'the links are refused' => [$refusal('multicastSessionsAssoc'), 'Failed to create task', 2],
        'the tasks are refused' => [$refusal('tasks'), 'Failed to create task', 0],
        'a row gets no id' => [sprintf($oneID, ''), 'Failed to create multicast task', 1],
    ] as $name => list($break, $message, $made)) {
        $many();
        $before = $older();
        $pdo->exec($break);
        $got = $post($form);
        $t->check("$form, $name: the original error" . $say($got), [500, $message] === $got);
        $got = $row('SELECT COUNT(*), COALESCE(SUM(taskStateID = 5), 0) FROM tasks WHERE taskID > 9');
        $t->check("$form, $name: its tasks are canceled" . $say($got), [$made, $made] === $got);
        $got = $row('SELECT (SELECT COUNT(*) FROM multicastSessions WHERE msID > 9), (SELECT COUNT(*) FROM multicastSessionsAssoc WHERE msID > 9)');
        $t->check("$form, $name: its session is gone" . $say($got), [0, 0] === $got);
        $t->check("$form, $name: the older sessions and tasks stay", $before === $older());
        $pdo->exec('DROP TRIGGER `refuse`');
        $got = $post($form);
        $t->check("$form, $name: the next request works" . $say($got), [201, null] === $got);
    }

    // The cleanup is refused too: the answer is still the original error.
    $many();
    $pdo->exec($refusal('multicastSessionsAssoc'));
    $pdo->exec(
        'CREATE TRIGGER `refuse_cancel` BEFORE UPDATE ON `tasks` FOR EACH ROW '
        . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'the cancel is refused'"
    );
    $had = strlen($faults());
    $got = $post($form);
    $pdo->exec('DROP TRIGGER `refuse_cancel`');
    $log = (string)substr($faults(), $had);
    $t->check("$form, a refused cleanup keeps the original error" . $say($got), [500, 'Failed to create task'] === $got);
    $t->check(
        "$form, both are in the log",
        false !== strpos($log, 'refused by the test') && false !== strpos($log, 'were not canceled after a failed create')
    );

    // Task 9 joins the new session before the insert fails.
    $many();
    $pdo->exec(sprintf(
        $oneID,
        'IF NOT EXISTS (SELECT 1 FROM multicastSessionsAssoc WHERE msID = NEW.taskMulticastSessionID) THEN'
        . ' INSERT INTO multicastSessionsAssoc (msID, tID) VALUES (NEW.taskMulticastSessionID, 9); END IF;'
    ));
    $before = $older();
    $post($form);
    $got = $row('SELECT msState, tID FROM multicastSessions JOIN multicastSessionsAssoc USING (msID) WHERE msID > 9');
    $t->check("$form, a session another host joined stays for it" . $say($got), [1, 9] === $got);
    $got = $row('SELECT taskStateID FROM tasks WHERE taskID = 50');
    $t->check("$form, and only the new task is canceled" . $say($got), [5] === $got && $before === $older());
}

// The insert goes in chunks of 500: the second one is refused.
$many();
$pdo->exec(
    'CREATE TRIGGER `refuse` BEFORE INSERT ON `tasks` FOR EACH ROW IF NEW.taskHostID = 1501 THEN '
    . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF"
);
$error = '';
try {
    MulticastSession::createForHosts(
        range(1001, 1501),
        Route::getItem('tasktype', 8),
        new Image(1),
        new StorageGroup(1),
        new StorageNode(1),
        'mcends',
        'fog',
        false,
        false,
        false,
        '',
        0,
        63300
    );
} catch (\Exception $e) {
    $error = $e->getMessage();
}
$got = $row('SELECT COUNT(*), SUM(taskStateID = 5), (SELECT COUNT(*) FROM multicastSessions WHERE msID > 9) FROM tasks WHERE taskID > 9');
$t->check(
    'the tasks of a first chunk are canceled when the second is refused' . $say([$got, $error]),
    [500, 500, 0] === $got && false !== strpos($error, 'refused by the test')
);

// ----------------------------------------- #3464: the count of an ended session

foreach (['complete(true)' => 4, 'complete()' => 4, 'cancel()' => 5] as $name => $state) {
    $seed();
    $session([3, 3]);
    $Held = new MulticastSession(1);
    $t->check("$name: the copy holds 0", 0 === (int)$Held->get('clients'));
    // Two check-ins and an admin, after the copy was loaded.
    $pdo->exec("UPDATE multicastSessions SET msClients = 2, msShutdown = '1' WHERE msID = 1");
    $done = 'cancel()' === $name ? $Held->cancel() : $Held->complete('complete(true)' === $name);
    $got = $row('SELECT msState, msClients, msShutdown FROM multicastSessions');
    $t->check("$name: stores a count of 0 and keeps the flag" . $say($got), $done && [$state, 0, 1] === $got);
}

/** What mc_checkin.php or Post_Stage2.php runs for one task. */
$stage = static function ($taskID, $step) {
    $Task = new Task($taskID);
    FogTestHarness::setStatic('FOGBase', 'Host', new Host((int)$Task->get('hostID')));
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
        'StorageNode' => new StorageNode(1)
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    ob_start();
    $queue->$step();
    return (string)ob_get_clean();
};
$checkin = static function ($taskID) use ($stage) {
    return $stage($taskID, 'checkIn');
};
$seed();
$session([1, 1]);
$Held = new MulticastSession(1);
$Held->get('clients');
$got = [$checkin(1), $checkin(2), $row('SELECT msClients FROM multicastSessions')];
$t->check('both hosts get in' . $say($got), ['##@GO', '##@GO', [2]] === $got);
$before = $world();
$answer = $checkin(1);
$t->check('a host in progress is refused' . $say($answer), false !== strpos($answer, 'already joined this multicast session'));
$got = $row('SELECT taskStateID FROM tasks WHERE taskID = 1');
$t->check('its task stays In-Progress, and no row changes' . $say($got), [3] === $got && $before === $world());
$Held->complete(true);
$answer = $checkin(1);
$got = $row('SELECT msState, msClients FROM multicastSessions');
$t->check('it gets in when the session has completed' . $say([$answer, $got]), '##@GO' === $answer && [3, 1] === $got);

// Host 2 still has to check out of the first stream. The count is of the
// second stream, which host 1 joined, so it must not go down (#1744).
$pdo->exec("UPDATE tasks SET taskCheckIn = '2020-01-01 10:00:00' WHERE taskID = 2");
$answer = $stage(2, 'checkout');
$got = $row('SELECT msState, msClients, (SELECT GROUP_CONCAT(tID) FROM multicastSessionsAssoc) FROM multicastSessions');
$t->check('a host of the first stream checks out, and the second stream keeps its count' . $say([$answer, $got]), '##' === $answer && [3, 1, 1] === $got);
$answer = $checkin(1);
$t->check('so the host in the second stream is still refused' . $say($answer), false !== strpos($answer, 'already joined this multicast session'));
$answer = $stage(1, 'checkout');
$got = $row('SELECT msState, msClients FROM multicastSessions');
$t->check('its own check-out takes it off the count' . $say([$answer, $got]), '##' === $answer && [3, 0] === $got);

// Both hosts of a stream reboot after it: each one gets in again, until the new
// sender transfers. The time of the old transfer stays in the row until then.
foreach ([
    'no sender yet' => [0, true, 5, 2, '##@GO'],
    'a sender that waits' => [77, false, 5, 2, '##@GO'],
    'a sender that transfers' => [77, true, 5, 1, 'already joined this multicast session'],
    'a sender that had no receiver for longer than its max wait' => [77, false, 700, 2, '##@GO']
] as $name => list($pid, $sent, $age, $clients, $answer)) {
    $seed();
    $session([1, 1]);
    $checkin(1);
    $checkin(2);
    (new MulticastSession(1))->complete(true);
    $pdo->exec("UPDATE tasks SET taskCheckIn = '2020-01-01 10:00:00'");
    $first = $checkin(1);
    $pdo->exec("UPDATE multicastSessions SET msSenderPID = $pid, msTransferStart = " . ($sent ? "'2020-01-01 10:00:00'" : 'NULL')
        . ", msSenderStart = '" . FOGBase::niceDate()->modify("-$age seconds")->format('Y-m-d H:i:s') . "'");
    $second = $checkin(2);
    $got = $row('SELECT msClients FROM multicastSessions');
    $t->check(
        "two hosts come back, $name: the second one gets '$answer'" . $say([$first, $second, $got]),
        '##@GO' === $first && [$clients] === $got && false !== strpos($second, $answer)
    );
}

// ---------------- #3508: the last host fails, or is canceled, after the stream

foreach ([
    'a failed host' => static function () {
        (new Task(1))->leaveMulticastSession();
    },
    'a bulk cancel' => static function () {
        (new TaskManager())->cancel([1]);
    }
] as $name => $leave) {
    foreach ([4 => 4, 3 => 5] as $before => $after) {
        $seed();
        $session([3], $before);
        $pdo->exec("UPDATE multicastSessions SET msSessClients = 0, msCompleteDateTime = '2020-01-01 10:00:00'");
        $leave();
        $got = $pdo->query('SELECT msState, msCompleteDateTime, (SELECT COUNT(*) FROM multicastSessionsAssoc) FROM multicastSessions')->fetch(\PDO::FETCH_NUM);
        $t->check(
            "$name leaves a session in state $before: it goes to $after" . $say($got),
            $after === (int)$got[0] && 0 === (int)$got[2]
            && (4 === $after) === ('2020-01-01 10:00:00' === $got[1])
        );
    }
}

// A page that was open since before the end posts sessions 1 and 2.
$seed();
$session([4], 4);
$pdo->exec("UPDATE multicastSessions SET msCompleteDateTime = '2020-01-01 10:00:00'");
$pdo->exec(
    'INSERT INTO multicastSessions (msID, msName, msState, msImage, msLogPath, msIsDD, msNFSGroupID, msBasePort)'
    . " VALUES (2, 'mcends', 3, 1, 'img', 1, 1, 63102), (3, 'mcends', NULL, 1, 'img', 1, 1, 63104)"
);
$done = (new MulticastSessionManager())->cancel([1, 2, 3]);
$got = $row(
    "SELECT SUM(msID = 1 AND msState = 4 AND msCompleteDateTime = '2020-01-01 10:00:00'), SUM(msID > 1 AND msState = 5) FROM multicastSessions"
);
$t->check('a cancel of many leaves a completed session as it is' . $say($got), $done && [1, 2] === $got);

foreach (['complete()' => 100, 'cancel()' => 9] as $name => $percent) {
    $seed();
    $session([3, 3]);
    'cancel()' === $name ? (new MulticastSession(1))->cancel() : (new MulticastSession(1))->complete();
    $got = $row('SELECT msPercent FROM multicastSessions');
    $t->check("$name: the percent is $percent" . $say($got), [$percent] === $got);
}

// ------------------------ the end state and the association rows, all or none

// A storage node asks the main server. This one answers in this process, with
// the operation handler of the real endpoint, for node 1.
$asNode = static function (callable $work) {
    $key = FOG_LOG_DIR . '/mcends.key';
    NodeIdentity::ensureKey($key);
    $answer = static function ($url, $headers, $body, $pin) {
        NodeWrites::useForTest(null, false);
        $results = [];
        foreach (json_decode($body, true)['ops'] as $op) {
            $results[] = NodeReportOps::run($op, [1]);
        }
        NodeWrites::useForTest($GLOBALS['mcEndsClient'], true);
        return [200, json_encode(['results' => $results])];
    };
    $GLOBALS['mcEndsClient'] = new NodeReportClient([1], [
        'keyFile' => static function () use ($key) {
            return $key;
        },
        'url' => static function () {
            return 'https://10.0.0.9/fog/service/nodereport.php';
        },
        'pin' => static function () {
            return str_repeat('a', 64);
        },
        'now' => static function () {
            return time();
        },
        'log' => static function ($line) {
        },
        'post' => $answer
    ]);
    NodeWrites::useForTest($GLOBALS['mcEndsClient'], true);
    try {
        return $work();
    } finally {
        NodeWrites::useForTest(null, false);
    }
};
$enders = [
    'complete()' => [4, [3, 3], static function () {
        return (new MulticastSession(1))->complete();
    }],
    'complete(true)' => [4, [3, 3], static function () {
        return (new MulticastSession(1))->complete(true);
    }],
    'cancel()' => [5, [3, 3], static function () {
        return (new MulticastSession(1))->cancel();
    }],
    'the cancel of many sessions' => [5, [3, 3], static function () {
        return (new MulticastSessionManager())->cancel([1]);
    }],
    'complete() for a node' => [4, [3, 3], static function () use ($asNode) {
        return $asNode(static function () {
            return MulticastSessionWrites::complete(new MulticastSession(1), false);
        });
    }],
    'cancel() for a node' => [5, [3, 3], static function () use ($asNode) {
        return $asNode(static function () {
            return MulticastSessionWrites::cancel(new MulticastSession(1));
        });
    }]
];
// One host never arrived, so complete(true) has a row to delete too.
$enders['complete(true)'][1] = [3, 1];
$ended = static function () use ($row) {
    return $row('SELECT msState, (SELECT COUNT(*) FROM multicastSessionsAssoc) FROM multicastSessions');
};
foreach ($enders as $name => list($state, $clients, $end)) {
    foreach ([
        'the end state is refused' => ['UPDATE', 'multicastSessions'],
        'a link delete is refused' => ['DELETE', 'multicastSessionsAssoc']
    ] as $what => list($verb, $table)) {
        $seed();
        $session($clients);
        $pdo->exec('UPDATE multicastSessions SET msSenderNode = 1');
        $pdo->exec("CREATE TRIGGER `refuse` BEFORE $verb ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'");
        try {
            $done = $end();
        } catch (\Exception $e) {
            $done = $e->getMessage();
        }
        $got = $ended();
        $t->check("$name, $what: it says no" . $say(is_object($done) ? true : $done), false === $done);
        $t->check("$name, $what: the session is live with its links" . $say($got), [3, 2] === $got);
        $pdo->exec('DROP TRIGGER `refuse`');
        $end();
        $got = $ended();
        $t->check("$name, $what: the next try ends it" . $say($got), [$state, 'complete(true)' === $name ? 1 : 0] === $got);
    }

    // Another request takes the first run: it goes again, from the row.
    $seed();
    $session($clients, 3, 2);
    $pdo->exec("UPDATE multicastSessions SET msSenderNode = 1");
    $pdo->exec('SET @mcends = 0');
    $pdo->exec(
        'CREATE TRIGGER `refuse` BEFORE UPDATE ON `multicastSessions` FOR EACH ROW IF @mcends = 0 THEN SET @mcends = 1; '
        . "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'a deadlock by the test'; END IF"
    );
    $done = $end();
    $got = $row('SELECT msState, msClients FROM multicastSessions');
    $t->check("$name: a deadlock is tried again" . $say($got), $done && [$state, 0] === $got);
}

// The connection dies between the delete and the save, as when the process
// stops. The next daemon still ends the session as Complete.
$seed();
$session([4, 4]);
$pdo->exec('UPDATE multicastSessions SET msSessClients = 0');
$dying = new \PDO(
    directoryTestDsn($database),
    (string)getenv('FOG_TEST_USER'),
    (string)getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
$dying->exec("SET SESSION sql_mode = ''");
McEndsDying::$id = (int)$dying->query('SELECT CONNECTION_ID()')->fetchColumn();
McEndsDying::$killer = $pdo;
FogTestHarness::setStatic('PDODB', '_link', $dying);
try {
    (new McEndsDying(1))->complete();
} catch (\Throwable $e) {
    // Nothing is left to answer on.
}
FogTestHarness::setStatic('PDODB', '_link', $pdo);
$t->check('the connection died in the middle', 0 === McEndsDying::$id);
$got = $ended();
$t->check('a stop in the middle leaves the links' . $say($got), [3, 2] === $got);
file_put_contents("$work/code", '0');
(new McEndsManager())->passes();
$got = $ended();
$t->check('and the next daemon completes the session' . $say($got), [4, 0] === $got);

// ------------------------------------------------- #3470: the sender's exit code

$sender = static function ($command, $over = false) {
    $Sender = new McEndsSender(1, 'mcends');
    $Sender->command = $command;
    $Sender->over = $over;
    return $Sender;
};
$exitCode = static function (MulticastTask $Task, $status) use ($try) {
    return $try(static function () use ($Task, $status) {
        return $Task->senderExitCode($status);
    });
};
$notStarted = $try(static function () {
    return MulticastTask::NOT_STARTED;
});
$seed();
$session([3, 3]);
$t->check('NOT_STARTED is no exit code' . $say($notStarted), is_int($notStarted) && $notStarted < -1);
// The sender's stderr goes to this file; a directory cannot be opened.
$block = FOG_LOG_DIR . '/multicast.log.udpcast.1';
mkdir($block);
$Sender = $sender('exit 0');
$t->check('a sender with no process does not start', false === $Sender->startTask());
$got = $exitCode($Sender, $Sender->getProcStatus($Sender->procRef));
$t->check('and says NOT_STARTED' . $say($got), $notStarted === $got);
rmdir($block);
$got = $exitCode($sender('exit 0'), false);
$t->check('so does a sender nobody tried to start' . $say($got), $notStarted === $got);
$Sender = $sender('exit 3', true);
$t->check('a sender that ends at once is not running', false === $Sender->startTask());
$got = $exitCode($Sender, $Sender->getProcStatus($Sender->procRef));
$t->check('and keeps its code' . $say($got), 3 === $got);
$Sender->killTask();
foreach ([0, 5] as $code) {
    // It runs until its stdin is closed.
    $Sender = $sender("read line; exit $code");
    $t->check("a sender that will exit $code runs", true === $Sender->startTask());
    $got = $exitCode($Sender, false);
    $t->check('with no status its code is unknown' . $say($got), -1 === $got);
    $Sender->closeStdin();
    for ($i = 0; $i < 500; $i++) {
        $status = $Sender->getProcStatus($Sender->procRef);
        if (!$status || !$status['running']) {
            break;
        }
        usleep(10000);
    }
    $got = $exitCode($Sender, $status);
    $t->check("then it gives $code" . $say($got), $code === $got);
    $Sender->killTask();
}

// The real loop: [exit code, port, a directory to make, the states of the
// session and its tasks]. A directory in place of the log stops the start.
$free = "$work/free";
foreach ([
    'a sender that cannot start' => [0, 63100, $block, '5: 5,5'],
    'an odd port, so no sender is tried' => [0, 63101, $free, '5: 5,5'],
    'a sender that fails' => [3, 63100, $free, '5: 5,5'],
    // The hosts check their own tasks out.
    'a sender that exits 0' => [0, 63100, $free, '4: 2,3'],
] as $name => list($code, $port, $directory, $states)) {
    $seed();
    $session([2, 3], 1, 0, $port);
    file_put_contents("$work/code", (string)$code);
    mkdir($directory);
    $ended = (new McEndsManager())->passes();
    rmdir($directory);
    $t->check("$name: the loop ran", 'enough passes' === $ended);
    $got = $pdo->query(
        "SELECT CONCAT(msState, ': ', (SELECT GROUP_CONCAT(taskStateID ORDER BY taskID) FROM tasks)) FROM multicastSessions"
    )->fetchColumn();
    $t->check("$name: the session and its tasks end as $states" . $say($got), $states === $got);
}

// A new daemon finds a session that was already under way or cannot start.
// Clients that all checked out make it Complete, even where the manager
// refuses to start a sender. A session with no clients never gets as far as
// "there are no clients included": the task list cancels it first.
foreach ([
    'every client checked out before a restart' => [[4, 4], 3, 63100, 'img', '4: 4,4'],
    'the same, and no sender can be tried' => [[4, 4], 3, 63101, 'img', '4: 4,4'],
    'no client, never started' => [[], 1, 63100, 'img', '5: -'],
    // No start time, so no age: it waits.
    'no image path and no start time' => [[1, 1], 1, 63100, 'gone', '1: 1,1'],
] as $name => list($clients, $state, $port, $path, $states)) {
    $seed();
    $session($clients, $state, 0, $port);
    $pdo->exec("UPDATE multicastSessions SET msLogPath = '$path'");
    file_put_contents("$work/code", '0');
    $t->check("$name: the loop ran", 'enough passes' === (new McEndsManager())->passes());
    $got = $pdo->query(
        "SELECT CONCAT(msState, ': ', COALESCE((SELECT GROUP_CONCAT(taskStateID ORDER BY taskID) FROM tasks), '-')) FROM multicastSessions"
    )->fetchColumn();
    $t->check("$name: ends as $states" . $say($got), $states === $got);
}

// A missing image path: the session waits as long as its sender would, and is
// then canceled. [task states, session state, its age, msMaxwait, path, port,
// the end, how many log lines say that the wait is over].
// FOG_UDPCAST_MAXWAIT is 10 minutes, for a max wait of 0.
$log = FOG_LOG_DIR . '/multicast.log';
foreach ([
    'an image path missing for less than the max wait' => [[1, 1], 1, 300, 600, 'gone', 63100, '1: 1,1', 0],
    'an image path missing for longer' => [[1, 1], 1, 700, 600, 'gone', 63100, '5: 5,5', 1],
    'the same with a max wait of its own, not over' => [[1, 1], 1, 700, 1200, 'gone', 63100, '1: 1,1', 0],
    'the same with the max wait of the setting, not over' => [[1, 1], 1, 300, 0, 'gone', 63100, '1: 1,1', 0],
    'the same with the max wait of the setting, over' => [[1, 1], 1, 700, 0, 'gone', 63100, '5: 5,5', 1],
    'the same, but every client checked out' => [[4, 4], 3, 700, 600, 'gone', 63100, '4: 4,4', 1],
    'an old session with its image' => [[2, 3], 1, 700, 600, 'img', 63100, '4: 2,3', 0],
    'an odd port' => [[1, 1], 1, 0, 600, 'img', 63101, '5: 5,5', 0],
] as $name => list($clients, $state, $age, $wait, $path, $port, $states, $said)) {
    foreach (['the main server' => false, 'a storage node' => true] as $where => $isNode) {
        $seed();
        $session($clients, $state, 0, $port);
        $pdo->exec(
            "UPDATE multicastSessions SET msLogPath = '$path', msMaxwait = $wait, msStartDateTime = '"
            . FOGBase::niceDate()->modify("-$age seconds")->format('Y-m-d H:i:s') . "'"
        );
        file_put_contents("$work/code", '0');
        $had = strlen((string)@file_get_contents($log));
        $pass = static function () {
            return (new McEndsManager())->passes();
        };
        $why = $isNode ? $asNode($pass) : $pass();
        $t->check("$name, on $where: the loop ran" . $say($why), 'enough passes' === $why);
        $got = $pdo->query(
            "SELECT CONCAT(msState, ': ', (SELECT GROUP_CONCAT(taskStateID ORDER BY taskID) FROM tasks)) FROM multicastSessions"
        )->fetchColumn();
        $t->check("$name, on $where: ends as $states" . $say($got), $states === $got);
        $got = $row('SELECT COUNT(*) FROM multicastSessions WHERE msSenderNode IS NOT NULL');
        $t->check("$name, on $where: nobody holds it" . $say($got), [0] === $got);
        $lines = preg_grep(
            "#Task ID: 1 Name: mcends .*image mcends: .*$work/gone#",
            explode("\n", (string)substr((string)file_get_contents($log), $had))
        );
        $t->check(
            "$name, on $where: $said line(s) name the session, the image and the path" . $say($lines),
            $said === count((array)$lines)
        );
    }
}

// The deploy policy holds a session. One whose path is missing sends nothing,
// so the policy does not keep it past its max wait.
foreach (['img' => 1, 'gone' => 5] as $path => $state) {
    $seed();
    $session([1, 1], 1);
    $pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('IMAGEVERIFYDEPLOYPOLICY', 'require')");
    FOGBase::clearSettingsCache();
    $pdo->exec(
        "UPDATE multicastSessions SET msLogPath = '$path', msStartDateTime = '"
        . FOGBase::niceDate()->modify('-700 seconds')->format('Y-m-d H:i:s') . "'"
    );
    (new McEndsManager())->passes();
    $got = $row('SELECT msState FROM multicastSessions');
    $t->check("with a deploy policy and the path '$path', the state is $state" . $say($got), [$state] === $got);
}
$seed();
FOGBase::clearSettingsCache();

// The Location plugin makes a node a master in its own process. A path that is
// missing there does not end the session: the stored master can have the image.
// A session that is pinned to the node is its own to end. So is one of a group
// with no enabled stored master, unless another node holds it.
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
FogTestHarness::setStatic('FOGBase', 'HookManager', new McEndsPromotes());
foreach ([
    'not pinned' => ['NULL', 1, 1, 'NULL'],
    'pinned to the node' => ['1', 5, 1, 'NULL'],
    'the stored master is disabled' => ['NULL', 5, 0, 'NULL'],
    'the same, and another node holds it' => ['NULL', 1, 0, '2']
] as $name => list($pin, $state, $enabled, $holder)) {
    $seed();
    $session([1, 1], 1);
    $pdo->exec("UPDATE nfsGroupMembers SET ngmIsMasterNode = '0'");
    $pdo->exec(
        'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
        . " VALUES (2, 'mcends-stored', 1, '1', '$enabled', '192.0.2.1', '$work', '$work', 'fog', 'x', 10)"
    );
    $pdo->exec(
        "UPDATE multicastSessions SET msLogPath = 'gone', msNodeID = $pin, msSenderNode = $holder, msStartDateTime = '"
        . FOGBase::niceDate()->modify('-700 seconds')->format('Y-m-d H:i:s') . "'"
    );
    $had = strlen((string)@file_get_contents($log));
    $why = (new McEndsManager())->passes();
    $said = (string)substr((string)file_get_contents($log), $had);
    $t->check("a promoted node, $name: it looked at the session" . $say([$why, $said]), 'enough passes' === $why && false !== strpos($said, "$work/gone"));
    $got = $row('SELECT msState, IF(msState = 5, 0, IFNULL(msSenderNode, 0)) FROM multicastSessions');
    $t->check("a promoted node, $name: the state is $state" . $say($got), [$state, (int)$holder] === $got);
}
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$seed();

// The path goes while a sender runs, and the max wait is over: the sender
// goes on, and so do its hosts. It ends by itself after the passes.
$seed();
$session([3, 3], 1);
$pdo->exec(
    "UPDATE multicastSessions SET msStartDateTime = '"
    . FOGBase::niceDate()->modify('-700 seconds')->format('Y-m-d H:i:s') . "'"
);
$script = (string)file_get_contents("$work/udp-sender");
file_put_contents("$work/udp-sender", "#!/bin/sh\nmv '$work/img' '$work/away'\nexec sleep 6\n");
(new McEndsManager())->passes();
$got = [is_dir("$work/away"), $row('SELECT msState, (SELECT SUM(taskStateID = 3) FROM tasks) FROM multicastSessions')];
$t->check('a running sender is not ended when the path goes' . $say($got), [true, [3, 2]] === $got);
if (is_dir("$work/away")) {
    rename("$work/away", "$work/img");
}
file_put_contents("$work/udp-sender", $script);

// ------------------------------------------------------ #3480: an empty percent

$pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
foreach ([['', 0], [57, 57]] as list($percent, $stored)) {
    $pdo->exec('UPDATE multicastSessions SET msPercent = 9');
    $had = strlen($faults());
    MulticastSessionWrites::stats(1, $percent);
    $got = $row('SELECT msPercent FROM multicastSessions');
    $t->check(json_encode($percent) . " is stored as $stored" . $say($got), [$stored] === $got);
    $log = (string)substr($faults(), $had);
    $t->check(json_encode($percent) . ' raises no database fault' . $say($log), '' === $log);
}

$t->finish();
