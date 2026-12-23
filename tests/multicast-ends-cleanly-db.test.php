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
 *   - #3480: an empty percent is stored as 0.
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

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Pages\GroupManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;
use FOG\Service\MulticastManager;
use FOG\Service\MulticastSessionWrites;
use FOG\Service\MulticastTask;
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
    'an active deploy' => [1, 1, 'DO 0','Host is already a member of an active task'],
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
    $t->check("$name: the request fails" . $say($error), $message === $error);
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

/** What mc_checkin.php runs for one task. */
$checkin = static function ($taskID) {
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
    $queue->checkIn();
    return (string)ob_get_clean();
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
    // It waits: the image can still arrive on this node.
    'no image path' => [[1, 1], 1, 63100, 'gone', '1: 1,1'],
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
