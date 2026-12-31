<?php
/**
 * One storage node that does not load must not stop the others (#4571).
 *
 * THE FAILURE. A node with an empty required setting (a password, a path)
 * fails isValid(). Route::getItem() throws "No such route." for it, so a loop
 * over the nodes ended there: no wake request went out, the queued task was
 * reported as failed, and each pass of the task scheduler ended early.
 *
 * THE RULE. FOGBase::storageNodeItem() answers null for such a node and names
 * it once in the fault log. The other nodes go on. When the only node of a job
 * is broken, the job stops, and the message names the node. A failed database
 * read is still an error. A failed wake hides no task that was made, and it
 * does not end the pass of the scheduler.
 *
 * Runs the real code against a scratch database, fog_nodereport_noload_<pid>.
 * No request is sent: FOGURLRequests is a stub that keeps the URLs.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP.
 *
 * Usage: php tests/storage-node-that-does-not-load-db.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP a storage node that does not load: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Base\FOGBase;
use FOG\Exception\ServerFault;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Pages\FOGConfigurationPage;
use FOG\Router\Problem;
use FOG\Router\Route;
use FOG\Service\FOGService;
use FOG\Service\ImagePull;
use FOG\Service\ImageVerify;
use FOG\Service\MulticastManager;
use FOG\Service\MulticastTask;
use FOG\Service\NodeWrites;
use FOG\Service\RemotePull;
use FOG\Service\TaskScheduler;

$pdo = nodeReportRigOpen('noload');
// The fixtures name only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
// The version page prints them.
defined('FOG_VERSION') || define('FOG_VERSION', '0.0.0');
defined('FOG_CHANNEL') || define('FOG_CHANNEL', 'Stable');
defined('FOG_COMMIT') || define('FOG_COMMIT', '');
defined('FOG_COMMIT_TIME') || define('FOG_COMMIT_TIME', '');
// The replicator needs a storage account that exists. No transfer starts here.
defined('STORAGE_FTP_USERNAME') || define('STORAGE_FTP_USERNAME', 'nobody');
NodeWrites::useForTest(null, false);

/** Stands in for FOGURLRequests: it keeps the URLs and sends nothing. */
class NoLoadRequests
{
    /** @var string[] */
    public static $urls = [];
    /** @var string[] the addresses that do not answer */
    public static $down = [];
    /** @var bool make each send fail */
    public static $fail = false;

    /**
     * @param string $ip      The address.
     * @param int    $timeout Unused.
     * @param int    $port    Unused.
     *
     * @return bool[]
     */
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [!in_array($ip, self::$down, true)];
    }

    /**
     * @param mixed $urls The URLs.
     *
     * @return array
     */
    public function process($urls)
    {
        self::$urls = array_merge(self::$urls, (array)$urls);
        if (self::$fail) {
            throw new \RuntimeException('the network is gone');
        }
        return [];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new NoLoadRequests());
FogTestHarness::setStatic('FOGBase', 'ips', ['10.0.0.1', '10.0.0.2']);

$snapDir = (string)tempnam(sys_get_temp_dir(), 'fog-noload-');
if ('' === $snapDir || !unlink($snapDir) || !mkdir($snapDir)) {
    fwrite(STDERR, "FAIL: no temporary folder could be made\n");
    exit(1);
}
file_put_contents($snapDir . '/tool.msi', 'snapin');
register_shutdown_function(static function () use ($snapDir) {
    @unlink($snapDir . '/tool.msi');
    @rmdir($snapDir);
});

/**
 * Sets the nodes of group 1. Node 1 is the broken one when it is there.
 *
 * @param array $nodes id => [ip, is it a master, password]
 */
function noLoadNodes(array $nodes)
{
    global $pdo, $snapDir;
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    foreach ($nodes as $id => list($ip, $master, $pass)) {
        nodeReportRigNode($pdo, $id, 1, $master, $ip);
        $pdo->prepare(
            'UPDATE `nfsGroupMembers` SET `ngmPass` = ?, `ngmMaxClients` = 10,'
            . ' `ngmSnapinPath` = ? WHERE `ngmID` = ?'
        )->execute([$pass, $snapDir, $id]);
    }
    NoLoadRequests::$urls = [];
    NoLoadRequests::$down = [];
    NoLoadRequests::$fail = false;
}

/**
 * Runs some work: its result, or the message of what it threw.
 *
 * @param callable $work The work.
 *
 * @return mixed
 */
function noLoadTry(callable $work)
{
    try {
        return $work();
    } catch (\Throwable $e) {
        return 'threw: ' . $e->getMessage();
    }
}

/**
 * Calls a method of an object that was built without its constructor.
 *
 * @param string $class  The class.
 * @param string $method The method.
 * @param array  $args   The arguments.
 *
 * @return mixed
 */
function noLoadCall($class, $method, array $args = [])
{
    $ref = new \ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invokeArgs((new \ReflectionClass($class))->newInstanceWithoutConstructor(), $args);
}

/**
 * The ids of a list of nodes, or the text itself.
 *
 * @param mixed $nodes The list.
 *
 * @return mixed
 */
function noLoadIds($nodes)
{
    return is_array($nodes)
        ? array_map(static function ($n) { return (int)$n->id; }, $nodes)
        : $nodes;
}

/**
 * Does the text name node 1 and what to check, and not a missing route?
 *
 * @param mixed $text The text.
 *
 * @return bool
 */
function noLoadNamed($text)
{
    return is_string($text)
        && false !== strpos($text, 'Storage node node1 (ID 1) cannot be used')
        && false !== strpos($text, 'Node Service Account Password')
        && false === strpos($text, 'No such route');
}

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES"
    . " ('SCHEDULERGLOBALENABLED', '1'), ('FOG_USED_TASKS', '1,2,3'),"
    . " ('SCHEDULERSLEEPTIME', '60'), ('FOG_WEB_HOST', '10.0.0.9')"
    . " ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
);
$bad = ['10.0.0.1', true, ''];
$good = ['10.0.0.2', true, 'p'];
$wakeURL = static function ($ip) {
    return "/$ip/fog/management/index.php?node=client&sub=wakeEmUp";
};
$sent = static function ($ip) use ($wakeURL) {
    return 1 === count(array_filter(NoLoadRequests::$urls, static function ($u) use ($ip, $wakeURL) {
        return false !== strpos($u, $wakeURL($ip));
    }));
};

// ---- 1. wakeUp() ----------------------------------------------------------

noLoadNodes([1 => $bad, 2 => $good]);
$got = null;
$log = FogTestHarness::errorLogOf(static function () use (&$got) {
    $got = noLoadTry(static function () {
        FOGBase::wakeUp(['00:11:22:33:44:55']);
        FOGBase::wakeUp(['00:11:22:33:44:55']);
    });
});
$log = array_values(array_filter($log, static function ($l) {
    return false !== strpos($l, 'node1');
}));
$t->check('wakeUp(): a broken node beside a good one throws nothing', null === $got);
$t->check('wakeUp(): the broken node gets no request', !$sent('10.0.0.1'));
$urls = NoLoadRequests::$urls;
NoLoadRequests::$urls = array_slice($urls, 0, 2);
$t->check('wakeUp(): the good node and the web host get one each', 4 === count($urls) && $sent('10.0.0.2') && $sent('10.0.0.9'));
$t->check('wakeUp(): two calls write one line, and it names the node', 1 === count($log) && noLoadNamed($log[0]));
noLoadNodes([1 => $bad]);
$got = noLoadTry(static function () {
    FOGBase::wakeUp(['00:11:22:33:44:55']);
});
$t->check('wakeUp(): with only a broken node the web host still gets it', null === $got && $sent('10.0.0.9'));

// ---- 2. the storage group -------------------------------------------------

$pick = static function ($method) {
    return noLoadTry(static function () use ($method) {
        return (int)(new StorageGroup(1))->{$method}()->get('id');
    });
};
foreach (['getMasterStorageNode', 'getOptimalStorageNode'] as $method) {
    noLoadNodes([1 => $bad, 2 => $good]);
    $t->check("$method(): takes the good node", 2 === $pick($method));
    NoLoadRequests::$down = ['10.0.0.2'];
    // The answer of a port is kept for 30 seconds.
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    $t->check("$method(): takes a good node that does not answer before a broken one", 2 === $pick($method));
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    noLoadNodes([1 => $bad]);
    $log = FogTestHarness::errorLogOf(static function () use (&$got, $pick, $method) {
        FogTestHarness::setStatic('FOGBase', '_unusableNodes', []);
        $got = $pick($method);
    });
    $t->check(
        "$method(): only a broken node stops, with no name and no setting ($got)",
        0 === strpos((string)$got, 'threw: The storage node of this task cannot be used.')
    );
    $t->check("$method(): and the log names it once", 1 === count(array_filter($log, 'noLoadNamed')));
}
// No master: the log names the member that was picked in its place.
noLoadNodes([1 => ['10.0.0.1', false, '']]);
$log = FogTestHarness::errorLogOf(static function () use ($pick) {
    FogTestHarness::setStatic('FOGBase', '_unusableNodes', []);
    $pick('getMasterStorageNode');
});
$t->check('getMasterStorageNode(): with only a broken member the log names it', 1 === count(array_filter($log, 'noLoadNamed')));
$pdo->exec('DELETE FROM `nfsGroupMembers`');
$t->check('getMasterStorageNode(): a group with no node keeps its message', 'threw: No master nodes available' === $pick('getMasterStorageNode'));
noLoadNodes([1 => $bad, 2 => $good]);
$t->check('preferredNode(): a broken site node is not eligible', null === noLoadCall(StorageGroup::class, 'preferredNode', [1]));

/**
 * Runs some work of a service and returns what it wrote to its log.
 *
 * @param callable $work The work.
 *
 * @return string
 */
function noLoadLog(callable $work)
{
    $file = tempnam(sys_get_temp_dir(), 'noload');
    if (false === $file) {
        fwrite(STDERR, "FAIL: no temporary file could be made\n");
        exit(1);
    }
    $log = new \ReflectionProperty(FOGService::class, 'log');
    $log->setAccessible(true);
    $log->setValue(null, $file);
    $work();
    $text = (string)file_get_contents($file);
    unlink($file);
    return $text;
}

// ---- 3. the nodes of this machine -----------------------------------------

/** The base service, which is abstract. */
class NoLoadService extends FOGService
{
}
$lists = [
    'checkIfNodeMaster()' => [NoLoadService::class, 'checkIfNodeMaster'],
    'ImageVerify::_myNodes()' => [ImageVerify::class, '_myNodes'],
    'MulticastManager::_senderNodes()' => [MulticastManager::class, '_senderNodes'],
];
foreach ($lists as $name => list($class, $method)) {
    noLoadNodes([1 => $bad, 2 => $good]);
    $t->check("$name: the good node stays", [2] === noLoadIds(noLoadTry(static function () use ($class, $method) {
        return noLoadCall($class, $method);
    })));
    noLoadNodes([1 => $bad]);
    $t->check("$name: only a broken node stops, and names it", noLoadNamed(noLoadTry(static function () use ($class, $method) {
        return noLoadCall($class, $method);
    })));
}
noLoadNodes([1 => $bad, 2 => $good]);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmPullHttps` = 1, `ngmIsMasterNode` = '0'");
$t->check('ImagePull::localPullNodes(): the good node stays', [2] === noLoadIds(noLoadTry([ImagePull::class, 'localPullNodes'])));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2');
$t->check('ImagePull::localPullNodes(): only a broken node gives no node, so the remote pull runs', [] === noLoadTry([ImagePull::class, 'localPullNodes']));

noLoadNodes([1 => $bad, 2 => $good]);
$t->check('RemotePull::localMaster(): the good master is found', 2 === noLoadTry(static function () {
    return (int)(RemotePull::localMaster(1)->id ?? 0);
}));
noLoadNodes([1 => $bad]);
$why = null;
$t->check('RemotePull::localMaster(): only a broken master gives null and the reason', null === noLoadTry(static function () use (&$why) {
    return RemotePull::localMaster(1, $why);
}) && noLoadNamed($why));
$t->check('MulticastTask: a broken node lists no task', null === noLoadTry(static function () {
    return MulticastTask::getAllMulticastTasks('/images', 1, [1]);
}));

// ---- 4. replicateItems() --------------------------------------------------

$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sEnabled`) VALUES (9, 'tool', 'tool.msi', 1)");
$pdo->exec("INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (9, 1, 1)");
noLoadNodes([1 => ['10.0.0.1', false, ''], 2 => $good, 3 => ['10.0.0.3', false, 'p']]);
NoLoadRequests::$down = ['10.0.0.3'];
FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
$text = noLoadLog(static function () use (&$got) {
    $got = noLoadTry(static function () {
        return noLoadCall(NoLoadService::class, 'replicateItems', [1, 2, new Snapin(9)]);
    });
});
$t->check('replicateItems(): a broken target throws nothing', null === $got);
$t->check('replicateItems(): the log names the broken target', noLoadNamed($text));
$t->check('replicateItems(): the target after it is still reached', false !== strpos($text, 'node3 server does not appear to be online'));
$states = $pdo->query('SELECT `ssNodeID`, `ssState` FROM `syncStates` ORDER BY `ssNodeID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check('replicateItems(): the overview shows the broken target as failed', 'failed' === ($states[1] ?? '') && 'offline' === ($states[3] ?? ''));
noLoadNodes([1 => $bad, 2 => $good]);
$t->check('replicateItems(): a broken sending node stops, and names it', noLoadNamed(noLoadTry(static function () {
    return noLoadCall(NoLoadService::class, 'replicateItems', [1, 1, new Snapin(9)]);
})));

// ---- 5. the FOG version page ----------------------------------------------

noLoadNodes([1 => $bad, 2 => $good]);
FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
ob_start();
$got = noLoadTry(static function () {
    noLoadCall(FOGConfigurationPage::class, 'version');
});
$html = (string)ob_get_clean();
$t->check('version page: it renders, with a card that says why', null === $got && noLoadNamed($html));
$t->check('version page: the good node keeps its card', false !== strpos($html, 'nodekernvers-2'));

// ---- 6. a failed read is still an error -----------------------------------

noLoadNodes([2 => $good]);
// The id query still works; the read of the whole row does not.
$pdo->exec('RENAME TABLE `nfsGroups` TO `gone`');
$load = static function ($id) {
    return noLoadTry(static function () use ($id) {
        $item = new \ReflectionMethod(FOGBase::class, 'storageNodeItem');
        $item->setAccessible(true);
        return $item->invoke(null, $id);
    });
};
$got = $load(2);
$fallback = noLoadTry(static function () {
    return noLoadCall(StorageGroup::class, '_fallbackNode', [[2], 'test']);
});
$pdo->exec('RENAME TABLE `gone` TO `nfsGroups`');
$plain = 'A storage node could not be read from the database. The error log of the FOG server names it.';
$t->check('the pick of last resort: a failed read is an error too, with no node ID', "threw: $plain" === $fallback);
$t->check('a failed read throws, with no node ID', "threw: $plain" === $got);
// Who asks decides the text. Only a page and the API show a reference.
$script = FOGBase::$scriptname;
$texts = [];
$log = FogTestHarness::errorLogOf(static function () use (&$texts) {
    foreach (['/fog/management/index.php', '/fog/service/Pre_Stage1.php', '/fog/service/ipxe/boot.php', '/fog/api/index.php'] as $name) {
        FOGBase::$scriptname = $name;
        Route::$apiRequest = '/fog/api/index.php' === $name;
        $fault = noLoadCall(StorageNode::class, 'readFailed', [2, new \Exception('the cause')]);
        $texts[] = [$fault->getMessage(), $fault->getCode(), Problem::genericText()];
    }
});
$t->check('a page answers 500 with the generic text', [$texts[0][2], 500] === array_slice($texts[0], 0, 2));
$t->check('a computer that boots gets a plain sentence', [$plain, $plain] === [$texts[1][0], $texts[2][0]]);
$t->check('the API has the generic text too', $texts[3][2] === $texts[3][0]);
Route::$apiRequest = false;
FOGBase::$scriptname = $script;
$t->check(
    'each has a line with a reference, the node and the cause: ' . $log[0],
    1 === preg_match('/^FOG API [0-9a-f]{32} .*Storage node 2 could not be read from the database: Exception: the cause /', $log[0])
);
$fault = noLoadCall(StorageNode::class, 'readFailed', [2]);
$isFault = false;
$t->check(
    'a task that is not made for it is a server fault too',
    $fault instanceof ServerFault && $plain === FOGBase::taskFailureText($fault, $isFault) && $isFault
);
$t->check('a node that is gone is null', null === $load(77));

// ---- 7. tasks and the scheduler -------------------------------------------

$states = [
    [(int)FOGBase::getQueuedState(), 'Queued'],
    [(int)FOGBase::getProgressState(), 'In-Progress'],
    [(int)FOGBase::getCompleteState(), 'Complete'],
    [(int)FOGBase::getCancelledState(), 'Canceled'],
    [(int)FOGBase::getFailedState(), 'Failed'],
];
foreach ($states as $state) {
    $pdo->prepare('INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`) VALUES (?, ?)')->execute($state);
}
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`)"
    . " VALUES (10, 'Hardware Inventory', 'i', 'fog', 'both'), (14, 'Wake-Up', 'w', 'fog', 'both')"
);
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (1, 'pc1', '0')");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (1, '00:11:22:33:44:55', '1', '0')");

$queue = static function ($type) {
    return noLoadTry(static function () use ($type) {
        return (new Host(1))->createImagePackage(
            Route::getItem('tasktype', $type),
            'Test',
            false,
            false,
            false,
            false,
            'tester',
            '',
            false,
            true
        );
    });
};
$taskState = static function ($type) use ($pdo) {
    return (int)$pdo->query("SELECT `taskStateID` FROM `tasks` WHERE `taskTypeID` = $type ORDER BY `taskID` DESC LIMIT 1")->fetchColumn();
};
noLoadNodes([1 => $bad, 2 => $good]);
$warning = static function () {
    $m = new \ReflectionMethod(FOGBase::class, 'wakeWarning');
    $m->setAccessible(true);
    $got = $m->invoke(null);
    FogTestHarness::setStatic('FOGBase', '_wakeIncomplete', false);
    return 1 === count($got) && 0 === strpos($got['warning'] ?? '', 'The wake request did not go to every storage node');
};
$warning();
$got = $queue(10);
$t->check('a task with Wake Up: a broken node is no failure of the task', true === $got && $states[0][0] === $taskState(10));
$t->check('a task with Wake Up: the page answer warns of the node that was left out', $warning());
noLoadNodes([2 => $good]);
$pdo->exec('DELETE FROM `tasks`');
$queue(10);
$t->check('a task with Wake Up and good nodes only: no warning', !$warning());
$t->check('a task with Wake Up: the good node gets the request', $sent('10.0.0.2'));
$pdo->exec('DELETE FROM `tasks`');
NoLoadRequests::$fail = true;
$got = $queue(10);
$t->check('a wake that fails does not hide that the task was made', true === $got && $states[0][0] === $taskState(10));
$t->check('a wake that fails: the page answer warns', $warning());
$pdo->exec('DELETE FROM `tasks`');
$got = $queue(14);
$t->check('a Wake-Up task that sends nothing reports it, and is Failed', 'threw: the network is gone' === $got && $states[4][0] === $taskState(14));
$t->check('and nobody canceled it: no cancel audit row', 0 === (int)$pdo->query("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'task.cancel'")->fetchColumn());
$t->check('and its one event is task.failed', ['task.failed'] === $pdo->query('SELECT `wevWireName` FROM `webhookEvents` WHERE `wevTaskID` = (SELECT MAX(`taskID`) FROM `tasks`)')->fetchAll(\PDO::FETCH_COLUMN));

// A group: the same rule.
$queueGroup = static function ($type) {
    return noLoadTry(static function () use ($type) {
        (new Group())->set('name', 'selection')->set('hosts', [1])->createImagePackage(
            Route::getItem('tasktype', $type),
            'Test',
            false,
            false,
            false,
            true,
            'tester',
            '',
            false,
            true
        );
        return true;
    });
};
$pdo->exec('DELETE FROM `tasks`');
$got = $queueGroup(10);
$t->check('a group task whose wake fails is made, and is no failure', true === $got && $states[0][0] === $taskState(10));
$t->check('a group task whose wake fails: the page answer warns', $warning());
$pdo->exec('DELETE FROM `tasks`');
$t->check('a group Wake-Up that sends nothing reports it', 'threw: the network is gone' === $queueGroup(14));

/** The scheduler of a main server. */
class NoLoadScheduler extends TaskScheduler
{
    /**
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return false;
    }
}
$pass = static function () use ($pdo) {
    // A queued task with Wake Up, a task that can never run, and a schedule
    // that is due now.
    $queued = (int)FOGBase::getQueuedState();
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `scheduledTasks`');
    $pdo->exec(
        "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskWOL`)"
        . " VALUES (1, 'wol', 1, $queued, 10, 1), (2, 'orphan', 4242, $queued, 10, 0)"
    );
    $pdo->prepare(
        "INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stDateTime`,"
        . " `stIsGroup`, `stGroupHostID`, `stOther3`, `stActive`) VALUES (5, 'later', 'S', 14, ?, 0, 1, 'tester', 1)"
    )->execute([time() - 5]);
    FogTestHarness::setStatic('StorageNode', '_portAnswers', []);
    $m = new \ReflectionMethod(TaskScheduler::class, '_commonOutput');
    $m->setAccessible(true);
    // Built first: its constructor sets the log of the service.
    $sched = new NoLoadScheduler();
    return noLoadLog(static function () use ($m, $sched) {
        $m->invoke($sched);
    });
};
$orphan = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 2')->fetchColumn();
};
$active = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `stActive` FROM `scheduledTasks` WHERE `stID` = 5')->fetchColumn();
};
noLoadNodes([1 => $bad, 2 => $good]);
$out = $pass();
$t->check('scheduler, broken node: the pass goes on to its later steps', $states[4][0] === $orphan());
$t->check('scheduler, broken node: the due task runs and is not skipped', false !== strpos($out, 'Task started for') && false === strpos($out, 'Skipping scheduled task'));
$t->check('scheduler, broken node: the scheduled task is closed as done', 0 === $active());
NoLoadRequests::$fail = true;
$out = $pass();
$t->check('scheduler, failed wake: the log says so', false !== strpos($out, 'could not be sent: the network is gone'));
$t->check('scheduler, failed wake: the pass goes on to its later steps', $states[4][0] === $orphan() && false !== strpos($out, 'Found a scheduled task that should run'));

// ---- A broken node can be repaired ----------------------------------------

noLoadNodes([1 => $bad]);
$open = static function ($id) {
    global $node, $sub;
    $node = 'storagenode';
    $sub = 'edit';
    $_GET['id'] = (string)$id;
    $GLOBALS['id'] = $id;

    return noLoadTry(static function () {
        $page = new \FOG\Pages\StorageNodeManagement();

        $obj = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
        $obj->setAccessible(true);

        return (int)$obj->getValue($page)->get('id');
    });
};
$got = $open(1);
$t->check('a broken node: its page opens, got ' . json_encode($got), 1 === $got);
$t->check(
    'a node that is gone does not open',
    // Typed: a stand-in of another test hides StorageNode from PHPStan.
    !(static function (\FOG\Base\FOGController $gone) {
        return $gone->canOpen();
    })(new StorageNode(4242))
);
// Set when the request itself is GET /storagenode/{id}.
FogTestHarness::setStatic('Route', '_ownerScopeClass', 'storagenode');
$got = noLoadTry(static function () {
    Route::indiv('storagenode', 1);

    return Route::$data['name'] ?? null;
});
$t->check('a broken node: an API request reads it, got ' . json_encode($got), 'node1' === $got);
FogTestHarness::setStatic('Route', '_ownerScopeClass', null);
$got = noLoadTry(static function () {
    return Route::getItem('storagenode', 1);
});
$t->check('a broken node: code that uses it still gets no node', 0 === strpos((string)json_encode($got), '"threw: '));
$t->check('a broken node: it still cannot be used', !(new StorageNode(1))->isValid());
$repaired = (new StorageNode(1))->set('pass', 'p')->save();
$t->check('... and it works after its setting is saved', $repaired && (new StorageNode(1))->isValid());

$t->finish();
