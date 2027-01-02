<?php
/**
 * A late check-in or a late move changes nothing that has ended (#3447).
 *
 * A snapin check-in loaded the snapin task, its job and its task, and then
 * saved them, with no second read of the stored state. A cancel that came
 * between the two was lost. Here a second connection cancels the run after
 * the request loaded it, and the request goes on:
 *
 *   - the fetch of a payload marks nothing, and sends no file (404);
 *   - a result (complete, retry or reboot) answers 409, and all stays canceled;
 *   - the check-in of the legacy client answers `ns`, as for no snapin to run,
 *     also when the cancel comes while it builds the list;
 *   - a cancel leaves the snapins that already ran as they are, and the task
 *     of the host when it runs another job;
 *   - a check-in with no valid snapin ends the task of the host with the job;
 *   - a host with several jobs keeps one snapin-only task for each open job,
 *     when a job is canceled and when it completes, and a cancel of one of its
 *     tasks ends the job at the place of that task;
 *   - the capture whose upload cannot be moved goes back only while the row
 *     still holds the Complete of that request.
 *
 * Each has its control: a live run is still written.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_staysended_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-stays-ended-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task stays ended: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/software-snapin-fixture.php';
require __DIR__ . '/lib/no-rand-wait.php';

// PHP 7.4 has none: a web request gets it from commons/base.inc.php, which
// this test does not load.
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle)
    {
        return strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}

use FOG\Agent\Snapins;
use FOG\Client\SnapinClient;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\SnapinTask;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\SnapinTaskManager;
use FOG\Managers\TaskManager;

FogTestHarness::boot('task-stays-ended');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING & ~E_NOTICE);

/**
 * A connection that refuses the caller, after the second process had its turn.
 */
class StaysEndedLink
{
    /** @var callable|null what the second process does */
    public $rival;

    /** @var bool what connect() answers */
    public $answer = false;

    /** @var int connects that work before the second process has its turn */
    public $before = 0;

    public function connect()
    {
        if ($this->before > 0) {
            --$this->before;
            return true;
        }
        if (null !== $this->rival) {
            ($this->rival)();
        }
        return $this->answer;
    }

    public function isGone($path)
    {
        return true;
    }

    public function __call($name, $arguments)
    {
        return false;
    }
}

/**
 * A hook manager that lets the second process in while the list is built.
 */
class StaysEndedHooks extends \FOG\Base\HookManager
{
    /** @var callable|null what the second process does, once */
    public $rival;

    public function processEvent($event, $arguments = [])
    {
        if ('SNAPIN_NODE' === $event && null !== $this->rival) {
            $rival = $this->rival;
            $this->rival = null;
            $rival();
        }
    }
}

/**
 * The ftp:// file of a snapin.
 */
class StaysEndedFtp
{
    /** @var resource|null */
    public $context;

    /** @var bool */
    private $_read = false;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return true;
    }

    public function stream_read($count)
    {
        $out = $this->_read ? '' : 'PAYLOAD';
        $this->_read = true;
        return $out;
    }

    public function stream_eof()
    {
        return $this->_read;
    }

    public function stream_stat()
    {
        return [];
    }

    public function stream_close()
    {
    }
}

// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($urls)
    {
        return [true];
    }
});

$cancelRun = static function (\PDO $pdo, $hostID) {
    $pdo->exec("UPDATE tasks SET taskStateID = 5 WHERE taskHostID = $hostID AND taskStateID IN (0, 1, 2, 3)");
    $pdo->exec(
        'UPDATE snapinTasks SET stState = 5 WHERE stState IN (0, 1, 2, 3)'
        . " AND stJobID IN (SELECT sjID FROM snapinJobs WHERE sjHostID = $hostID)"
    );
    $pdo->exec("UPDATE snapinJobs SET sjStateID = 5 WHERE sjHostID = $hostID AND sjStateID IN (0, 1, 2, 3)");
};

// The agent's fetch, in its own process, because a sent file ends the request.
if ('--fetch' === ($argv[1] ?? '')) {
    list(, , $hostID, $race) = $argv;
    $pdo = directoryTestPdo();
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec("SET SESSION sql_mode=''");
    directoryTestBindPdodb($pdo);
    $link = new StaysEndedLink();
    $link->answer = true;
    if ('race' === $race) {
        $link->rival = static function () use ($cancelRun, $hostID) {
            $cancelRun(directoryTestPdo(), (int)$hostID);
        };
    }
    FogTestHarness::setStatic('FOGBase', 'FOGFTP', $link);
    stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', 'StaysEndedFtp');
    try {
        Snapins::payload(new Host((int)$hostID), (int)$hostID * 10);
    } catch (\RuntimeException $e) {
        echo 'refused ' . $e->getCode();
    }
    exit(0);
}

list(, $pdo, $db) = swSnapinFixture('staysended');
directoryTestBindPdodb($pdo);
$other = directoryTestPdo();
$other->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$other->exec("SET SESSION sql_mode='', innodb_lock_wait_timeout = 5");
$hooks = new StaysEndedHooks();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
$ssh = new StaysEndedLink();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $ssh);

$t = new FogChecks();

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $other->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
$other->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$other->exec(
    'INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmIsMasterNode, ngmGroupID,'
    . ' ngmRootPath, ngmFTPPath, ngmSnapinPath, ngmIsEnabled, ngmHostname, ngmUser, ngmPass)'
    . " VALUES (1, 'node', '1', 1, '/images', '/images', '/snapins', '1', '127.0.0.1', 'u', 'p')"
);
foreach ([5, 6] as $id) {
    $other->exec(
        'INSERT INTO snapins (sID, sName, sFilePath, sEnabled, sReturnCodes)'
        . " VALUES ($id, 'probe$id', 'p$id.zip', 1, '1618=retry\n3010=reboot_rerun')"
    );
    $other->exec("INSERT INTO snapinGroupAssoc (sgaSnapinID, sgaStorageGroupID, sgaPrimary) VALUES ($id, 1, 1)");
}

$hosts = 0;
/**
 * A host with a queued snapin task: job <id>, snapin tasks <id>0 and <id>1.
 */
$run = static function () use ($other, &$hosts) {
    $id = ++$hosts;
    $other->exec("INSERT INTO hosts (hostID, hostName) VALUES ($id, 'h$id')");
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID, taskMAC)'
        . " VALUES ($id, 'snapins', 1, 12, $id, 'aa:bb:cc:dd:ee:ff')"
    );
    $other->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ($id, $id, 1)");
    $other->exec(
        'INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID, stSequence)'
        . " VALUES ({$id}0, $id, 1, 5, 1), ({$id}1, $id, 1, 6, 2)"
    );
    return $id;
};
// [task, job, first snapin task, second snapin task]
$states = static function ($id) use ($other) {
    return array_map('intval', $other->query(
        "SELECT (SELECT taskStateID FROM tasks WHERE taskID = $id),"
        . " (SELECT sjStateID FROM snapinJobs WHERE sjID = $id),"
        . " (SELECT stState FROM snapinTasks WHERE stID = {$id}0),"
        . " (SELECT stState FROM snapinTasks WHERE stID = {$id}1)"
    )->fetch(\PDO::FETCH_NUM));
};
// A request that has loaded the task and the job of the host.
$loaded = static function ($id) {
    $Host = new Host($id);
    $Host->get('task')->get('stateID');
    $Host->get('snapinjob')->get('stateID');
    return $Host;
};

// ----------------------------------------------------------- fog-agent: fetch

$fetch = static function ($id, $race) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--fetch', (string)$id, $race],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    fclose($pipes[0]);
    $said = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($proc);
    return $said;
};
$id = $run();
$said = $fetch($id, 'live');
$t->check("a live snapin is sent, and marked in progress ($said)", 'PAYLOAD' === $said && [3, 3, 3, 1] === $states($id));
$id = $run();
$said = $fetch($id, 'race');
$t->check("a snapin canceled during the fetch is not sent ($said)", 'refused 404' === $said);
$t->check('and stays canceled, with its job and its task', [5, 5, 5, 5] === $states($id));

$id = $run();
$Host = $loaded($id);
$SnapinTask = new SnapinTask($id * 10);
$other->exec("UPDATE snapinJobs SET sjStateID = 5 WHERE sjID = $id");
Snapins::markInProgress($Host, $SnapinTask);
$t->check('a run whose job alone has ended is not marked', [1, 5, 1, 1] === $states($id));

// ---------------------------------------------------------- fog-agent: result

foreach ([0 => 'a success', 1 => 'a failure', 1618 => 'a retry', 3010 => 'a reboot'] as $code => $what) {
    $id = $run();
    $Host = $loaded($id);
    $SnapinTask = new SnapinTask($id * 10);
    $cancelRun($other, $id);
    $answer = 'none';
    try {
        Snapins::close($Host, $SnapinTask, $code, 'late');
    } catch (\RuntimeException $e) {
        $answer = $e->getCode();
    }
    $t->check("$what that comes after a cancel answers 409 ($answer)", 409 === $answer);
    $t->check("and $what brings nothing back", [5, 5, 5, 5] === $states($id));
}
$id = $run();
$Host = $loaded($id);
$SnapinTask = new SnapinTask($id * 10);
$other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
try {
    Snapins::close($Host, $SnapinTask, 1618, 'late');
} catch (\RuntimeException $e) {
    // The next check looks at the row.
}
$t->check(
    'a retry is not queued when the task of the host has ended',
    '' === (string)$other->query("SELECT stReturnDetails FROM snapinTasks WHERE stID = {$id}0")->fetchColumn()
);
$id = $run();
Snapins::close($loaded($id), new SnapinTask($id * 10), 1618, 'again');
$t->check('a retry of a live run goes back to the queue', [1, 1, 1, 1] === $states($id));
Snapins::close($loaded($id), new SnapinTask($id * 10), 0, 'done');
$t->check('a success of a live run completes its snapin task', [1, 1, 4, 1] === $states($id));
Snapins::close($loaded($id), new SnapinTask($id * 10 + 1), 0, 'done');
$t->check('and the last one completes the job and the task', [4, 4, 4, 4] === $states($id));

// ----------------------------------------------------------- legacy: check-in

$GLOBALS['sub'] = 'requestClientInfo';
$checkIn = static function (Host $Host) {
    FogTestHarness::setStatic('FOGBase', 'Host', $Host);
    $client = (new \ReflectionClass(SnapinClient::class))->newInstanceWithoutConstructor();
    // As the client reads it.
    return json_decode((string)json_encode($client->json()), true);
};
$id = $run();
$answer = $checkIn($loaded($id));
$t->check(
    'a live check-in gets its two snapins, and all is checked in',
    2 === count($answer['snapins'] ?? []) && [2, 2, 2, 2] === $states($id)
);

$id = $run();
$Host = $loaded($id);
$cancelRun($other, $id);
$answer = $checkIn($Host);
$t->check('a check-in after a cancel has nothing to run', ['error' => 'ns'] === $answer);
$t->check('and the run stays canceled', [5, 5, 5, 5] === $states($id));

// A cancel ends the task first, and its job and snapin tasks after that.
$id = $run();
$Host = $loaded($id);
$other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
$answer = $checkIn($Host);
$t->check('a check-in in the middle of a cancel has nothing to run', ['error' => 'ns'] === $answer);
$t->check('and writes nothing', [5, 1, 1, 1] === $states($id));

$id = $run();
$hooks->rival = static function () use ($cancelRun, $other, $id) {
    $cancelRun($other, $id);
};
$answer = $checkIn($loaded($id));
$t->check('a cancel while the list is built leaves nothing to run', ['error' => 'ns'] === $answer);
$t->check('and all of it stays canceled', [5, 5, 5, 5] === $states($id));

$id = $run();
$hooks->rival = static function () use ($other, $id) {
    $other->exec("UPDATE snapinTasks SET stState = 5 WHERE stID = {$id}0");
};
$answer = $checkIn($loaded($id));
$t->check(
    'a snapin canceled while the list is built is left out, and the other one is sent',
    (string)($id * 10 + 1) === implode(',', array_column($answer['snapins'] ?? [], 'jobtaskid'))
    && [2, 2, 5, 2] === $states($id)
);

// ------------------------------------- a cancel, and what already ended

$id = $run();
$other->exec("UPDATE snapinTasks SET stState = 4 WHERE stID = {$id}0");
(new Task($id))->cancel();
$t->check('a cancel leaves the snapin that already ran Complete', [5, 5, 4, 5] === $states($id));

$id = $run();
$other->exec("UPDATE snapinTasks SET stState = 4 WHERE stID = {$id}0");
(new SnapinTaskManager())->cancel([$id * 10, $id * 10 + 1]);
$t->check('as a cancel of its snapin tasks does', [5, 5, 4, 5] === $states($id));

$id = $run();
$other->exec("UPDATE snapinTasks SET stState = 4 WHERE stJobID = $id");
$other->exec("UPDATE snapinJobs SET sjStateID = 4 WHERE sjID = $id");
$other->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID = $id");
(new SnapinTaskManager())->cancel([$id * 10]);
$t->check('a cancel of a finished snapin run changes nothing', [4, 4, 4, 4] === $states($id));

// A second job of the host, with one snapin task: both have the id <id>5.
$addJob = static function ($id, $jobState, $taskState) use ($other) {
    $other->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ({$id}5, $id, $jobState)");
    $other->exec(
        'INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID, stSequence)'
        . " VALUES ({$id}5, {$id}5, $taskState, 5, 1)"
    );
    return $id * 10 + 5;
};
$jobState = static function ($jobID) use ($other) {
    return (int)$other->query("SELECT sjStateID FROM snapinJobs WHERE sjID = $jobID")->fetchColumn();
};
foreach ([4 => 'Complete', 5 => 'Canceled'] as $old => $label) {
    $id = $run();
    $oldTask = $addJob($id, $old, $old);
    (new SnapinTaskManager())->cancel([$oldTask]);
    $t->check(
        "a cancel of a snapin task of an old, $label job leaves the run the host has now",
        [1, 1, 1, 1] === $states($id) && $old === $jobState($oldTask)
    );
}
foreach ([SnapinTaskManager::class, SnapinJobManager::class] as $manager) {
    $id = $run();
    $second = $addJob($id, 1, 1);
    (new $manager())->cancel([$second]);
    $t->check(
        "$manager: a cancel of a second job of the host leaves the task of the first one",
        [1, 1, 1, 1] === $states($id) && 5 === $jobState($second)
    );
    $id = $run();
    (new $manager())->cancel(SnapinJobManager::class === $manager ? [$id] : [$id * 10, $id * 10 + 1]);
    $t->check("$manager: a cancel of the job that the task runs ends the task", [5, 5, 5, 5] === $states($id));
}

// No snapin of the job exists, so the legacy client can run none of them.
$id = $run();
$other->exec("UPDATE snapinTasks SET stSnapinID = 900 + stSequence WHERE stJobID = $id");
$answer = $checkIn($loaded($id));
$t->check('a check-in with no valid snapin says so', ['error' => 'No valid tasks found'] === $answer);
$t->check(
    'and ends the task of the host with the job (' . implode(',', $states($id)) . ')',
    [5, 5, 5, 5] === $states($id)
);
$written = array_map('intval', $other->query(
    "SELECT (SELECT COUNT(*) FROM auditLog WHERE alType = 'task.cancel' AND alSubjectID = $id),"
    . " (SELECT COUNT(*) FROM taskLog WHERE taskID = $id AND taskStateID = 5),"
    . " (SELECT COUNT(*) FROM webhookEvents WHERE wevTaskID = $id AND wevWireName = 'task.canceled')"
)->fetch(\PDO::FETCH_NUM));
$t->check('with one audit row, one log row and one event', [1, 1, 1] === $written);
$source = static function ($id) use ($other) {
    return $other->query(
        "SELECT alCreatedBy, alAuthSource FROM auditLog WHERE alType = 'task.cancel' AND alSubjectID = $id"
    )->fetchAll(\PDO::FETCH_NUM);
};
$t->check('the audit row is anonymous, as the one of task.start', [['(system)', 'anonymous']] === $source($id));

$id = $run();
$other->exec("UPDATE snapinJobs SET sjAbortOnFail = 1 WHERE sjID = $id");
Snapins::close($loaded($id), new SnapinTask($id * 10), 1, 'failed');
$t->check('an abort on fail cancels the task of the host', [5, 5, 4, 5] === $states($id));
$t->check('and its audit row is anonymous too', [['(system)', 'anonymous']] === $source($id));

// ------------------------------- a host with several jobs, and maybe tasks

// Each group tasking adds a job and a task. The second pair has the id <id>5.
$addTask = static function ($id, $name = 'snapins') use ($other) {
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID)'
        . " VALUES ({$id}5, '$name', 1, 13, $id)"
    );
};
// [first task, second task or 0, first job, second job]
$pairs = static function ($id) use ($other) {
    return array_map('intval', $other->query(
        "SELECT (SELECT taskStateID FROM tasks WHERE taskID = $id),"
        . " (SELECT taskStateID FROM tasks WHERE taskID = {$id}5),"
        . " (SELECT sjStateID FROM snapinJobs WHERE sjID = $id),"
        . " (SELECT sjStateID FROM snapinJobs WHERE sjID = {$id}5)"
    )->fetch(\PDO::FETCH_NUM));
};
$is = static function ($what, array $expected, $id) use ($t, $pairs) {
    $found = $pairs($id);
    $t->check($what . ' (' . implode(',', $found) . ')', $expected === $found);
};
$finish = static function ($id, array $snapinTaskIDs, $code = 0) use ($loaded) {
    foreach ($snapinTaskIDs as $snapinTaskID) {
        Snapins::close($loaded($id), new SnapinTask($snapinTaskID), $code, 'done');
    }
};
$cancelJob = [
    'SnapinTaskManager' => static function (array $jobIDs) use ($other) {
        $ids = $other->query('SELECT stID FROM snapinTasks WHERE stJobID IN (' . implode(',', $jobIDs) . ')');
        (new SnapinTaskManager())->cancel($ids->fetchAll(\PDO::FETCH_COLUMN));
    },
    'SnapinJobManager' => static function (array $jobIDs) {
        (new SnapinJobManager())->cancel($jobIDs);
    }
];
foreach ($cancelJob as $manager => $cancel) {
    $id = $run();
    $second = $addJob($id, 1, 1);
    $addTask($id);
    $cancel([$second]);
    $is("$manager: a cancel of the second of two jobs ends the second task", [1, 5, 1, 5], $id);
    $finish($id, [$id * 10, $id * 10 + 1]);
    $is('and the first job completes with the first task, so nothing is left', [4, 5, 4, 5], $id);

    $id = $run();
    $addJob($id, 1, 1);
    $addTask($id);
    $cancel([$id]);
    $is("$manager: a cancel of the first of two jobs ends the first task", [5, 1, 5, 1], $id);

    $id = $run();
    $addJob($id, 1, 1);
    $cancel([$id]);
    $is("$manager: one task stays for the job that is still open", [1, 0, 5, 1], $id);

    $id = $run();
    $other->exec("UPDATE snapinJobs SET sjStateID = 5 WHERE sjID = $id");
    $cancel([$id]);
    $t->check(
        "$manager: a job that an edit had canceled leaves no task (" . implode(',', $states($id)) . ')',
        [5, 5, 5, 5] === $states($id)
    );

    // One call: both jobs of one host, and one of the two of another host.
    $id = $run();
    $second = $addJob($id, 1, 1);
    $addTask($id);
    $next = $run();
    $nextSecond = $addJob($next, 1, 1);
    $addTask($next);
    $cancel([$id, $second, $nextSecond]);
    $is("$manager: a cancel of both jobs ends both tasks", [5, 5, 5, 5], $id);
    $is('and the same call ends only the second task of another host', [1, 5, 1, 5], $next);

    // The older task keeps its job even when the later task sorts first by name.
    $id = $run();
    $second = $addJob($id, 1, 1);
    $addTask($id, 'a first one');
    $cancel([$second]);
    $is("$manager: cancelling the later job leaves the older task active", [1, 5, 1, 5], $id);

    $id = $run();
    $second = $addJob($id, 1, 1);
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $cancel([$id, $second]);
    $is("$manager: a deploy task is not touched", [1, 0, 5, 5], $id);
}

// The other direction: a cancel that starts at the task.
$cancelTask = [
    'Task' => static function ($taskID) {
        (new Task($taskID))->cancel();
    },
    'TaskManager' => static function ($taskID) {
        (new TaskManager())->cancel([$taskID]);
    }
];
// A host with a pair of each kind, or with one job or one task less.
$pair = static function ($jobs = 2, $tasks = 2) use ($run, $addJob, $addTask) {
    $id = $run();
    if ($jobs > 1) {
        $addJob($id, 1, 1);
    }
    if ($tasks > 1) {
        $addTask($id);
    }
    return $id;
};
// Only a deploy has snapins. A firmware update (30) leaves the job that a
// finished deploy left for the new system, and a deploy (1) still ends it.
foreach ($cancelTask as $class => $cancel) {
    foreach ([30 => [5, 1, 1, 1], 1 => [5, 5, 5, 5]] as $typeID => $expected) {
        $id = $run();
        $other->exec("UPDATE tasks SET taskTypeID = $typeID WHERE taskID = $id");
        $cancel($id);
        $found = $states($id);
        $t->check(
            "$class: a cancel of a task of type $typeID and the snapins of the host (" . implode(',', $found) . ')',
            $expected === $found
        );
        if ('TaskManager' === $class) {
            $t->check(
                "$class: and type $typeID gets its host token reset",
                '' !== (string)$other->query("SELECT hostInfoKey FROM hosts WHERE hostID = $id")->fetchColumn()
            );
        }
    }
}
// A third job and a third snapin task, both with the id <id>6.
$addThird = static function ($id) use ($other) {
    $other->exec("INSERT INTO snapinJobs (sjID, sjHostID, sjStateID) VALUES ({$id}6, $id, 1)");
    $other->exec("INSERT INTO snapinTasks (stID, stJobID, stState, stSnapinID) VALUES ({$id}6, {$id}6, 1, 5)");
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID)'
        . " VALUES ({$id}6, 'snapins', 1, 13, $id)"
    );
};
$third = static function ($id) use ($other) {
    return array_map('intval', $other->query(
        "SELECT (SELECT taskStateID FROM tasks WHERE taskID = {$id}6),"
        . " (SELECT sjStateID FROM snapinJobs WHERE sjID = {$id}6)"
    )->fetch(\PDO::FETCH_NUM));
};
foreach ($cancelTask as $class => $cancel) {
    $id = $pair();
    $cancel((int)"{$id}5");
    $is("$class: a cancel of the second task ends the second job only", [1, 5, 1, 5], $id);
    $t->check(
        'and the snapin tasks of that job only',
        [1, 1, 1, 1] === $states($id)
        && 5 === (int)$other->query("SELECT stState FROM snapinTasks WHERE stID = {$id}5")->fetchColumn()
    );
    $id = $pair();
    $cancel($id);
    $is("$class: a cancel of the first task ends the first job only", [5, 1, 5, 1], $id);
    $id = $pair(1);
    $cancel((int)"{$id}5");
    $is("$class: a task whose place has no job ends no job", [1, 5, 1, 0], $id);
    $id = $pair(1);
    $cancel($id);
    $is("$class: the only job stays for the task that is left", [5, 1, 1, 0], $id);
    $id = $pair(2, 1);
    $cancel($id);
    $is("$class: a cancel of the only task ends every job", [5, 0, 5, 5], $id);
    // The person cancels the second one made, whatever its name is.
    $id = $run();
    $addJob($id, 1, 1);
    $addTask($id, 'a first one');
    $cancel((int)"{$id}5");
    $is("$class: a task ends the job made with it, not the one its name sorts to", [1, 5, 1, 5], $id);
    // A deploy with snapins, and one or two snapin taskings after it.
    $id = $pair();
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $cancel((int)"{$id}5");
    $is("$class: the job of a deploy stays when the snapin task is canceled", [1, 5, 1, 5], $id);
    $id = $pair();
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $addThird($id);
    $cancel((int)"{$id}5");
    $is("$class: also with two snapin tasks", [1, 5, 1, 5], $id);
    $t->check("$class: and the other snapin task keeps its job", [1, 1] === $third($id));
    $id = $pair(1);
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $cancel($id);
    $is("$class: cancelling the deploy preserves the later standalone task and its job", [5, 1, 1, 0], $id);
    $t->check("$class: the preserved task has no cancellation audit row", [] === $source("{$id}5"));
    $id = $pair();
    $other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $id");
    $cancel($id);
    $is(
        "$class: cancelling the deploy ends its own work and preserves the later snapin",
        [5, 1, 5, 1],
        $id
    );
}
$id = $pair();
$next = $pair();
$deploy = $pair();
$other->exec("UPDATE tasks SET taskTypeID = 1 WHERE taskID = $deploy");
(new TaskManager())->cancel([(int)"{$id}5", $next, (int)"{$next}5", $deploy, (int)"{$deploy}5"]);
$is('a bulk cancel ends the job of one task of a host', [1, 5, 1, 5], $id);
$is('both jobs of a host whose two tasks it cancels', [5, 5, 5, 5], $next);
$is('and all of a host with a deploy and a snapin task', [5, 5, 5, 5], $deploy);
$id = $pair();
$addThird($id);
$other->exec("DELETE FROM tasks WHERE taskID = {$id}6");
(new TaskManager())->cancel([$id, (int)"{$id}5"]);
$is('a cancel of all tasks ends the jobs that have no task too', [5, 5, 5, 5], $id);
$t->check('and the third job', 5 === $jobState((int)"{$id}6"));

$id = $run();
$addJob($id, 1, 1);
$other->exec("UPDATE snapinTasks SET stSnapinID = 900 + stSequence WHERE stJobID = $id");
$checkIn($loaded($id));
$is('a check-in with no valid snapin leaves the checked-in task to the second job', [2, 0, 5, 1], $id);

$id = $run();
$second = $addJob($id, 1, 1);
$finish($id, [$id * 10, $id * 10 + 1]);
$is('a job that completes leaves the only task to the second job', [1, 0, 4, 1], $id);
$finish($id, [$second]);
$is('and the last job completes the task', [4, 0, 4, 4], $id);

$id = $run();
$second = $addJob($id, 1, 1);
$addTask($id);
$finish($id, [$id * 10, $id * 10 + 1]);
$is('a job that completes ends its own task of two', [4, 1, 4, 1], $id);
$finish($id, [$second]);
$is('and the second job the second one', [4, 4, 4, 4], $id);

$id = $run();
$addTask($id);
$addJob($id, 5, 5);
$finish($id, [$id * 10, $id * 10 + 1]);
$is('the last open job completes every task that is left', [4, 4, 4, 5], $id);

$id = $run();
$addJob($id, 1, 1);
$other->exec("UPDATE snapinJobs SET sjAbortOnFail = 1 WHERE sjID = $id");
$finish($id, [$id * 10], 1);
$is('an abort on fail leaves the only task to the second job', [1, 0, 5, 1], $id);

$id = $run();
$addJob($id, 1, 1);
$other->exec("UPDATE snapinTasks SET stState = 4 WHERE stJobID = $id");
$answer = $checkIn($loaded($id));
$t->check('a check-in whose job has nothing left says so', ['error' => 'ns'] === $answer);
$is('and leaves the only task to the second job', [1, 0, 4, 1], $id);

// ---------------------------------------------- a capture that cannot be moved

$other->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES (1, 'win', 'win')");
$other->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, 1)');
$_POST['mac'] = 'aa:bb:cc:dd:ee:ff';
$capture = static function ($id, $rival) use ($ssh) {
    $ssh->rival = $rival;
    // The first session is the look into the image folder before the task is
    // completed (#3531). The move opens the second one.
    $ssh->before = 1;
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $queue = (new \ReflectionClass(\FOG\TaskHandling\TaskQueue::class))->newInstanceWithoutConstructor();
    foreach (['Task' => new Task($id), 'Image' => new Image(1), 'StorageNode' => new StorageNode(1)] as $name => $value) {
        $property = new \ReflectionProperty(\FOG\TaskHandling\TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    ob_start();
    $queue->checkout();
    $ssh->rival = null;
    return (string)ob_get_clean();
};
// [state, percent, task.completed events] of a capture task.
$stored = static function ($id) use ($other) {
    return array_map('intval', $other->query(
        'SELECT taskStateID, taskPCT, (SELECT COUNT(*) FROM webhookEvents'
        . " WHERE wevTaskID = taskID AND wevWireName = 'task.completed') FROM tasks WHERE taskID = $id"
    )->fetch(\PDO::FETCH_NUM));
};
$newCapture = static function () use ($other, &$hosts) {
    $id = ++$hosts;
    $other->exec("INSERT INTO hosts (hostID, hostName) VALUES ($id, 'h$id')");
    $other->exec(
        'INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID, taskHostID, taskImageID, taskPCT)'
        . " VALUES ($id, 'capture', 3, 2, $id, 1, 40)"
    );
    return $id;
};
$id = $newCapture();
$atMove = null;
$answer = $capture($id, static function () use ($stored, $id, &$atMove) {
    $atMove = $stored($id);
});
$t->check('premise: the task is Complete when the move starts', [4, 100, 1] === $atMove);
$t->check("a failed move answers the error ($answer)", false !== strpos($answer, 'Unable to connect to ssh'));
$t->check('and puts the task back, with no event', [3, 40, 0] === $stored($id));

$id = $newCapture();
$answer = $capture($id, static function () use ($other, $id) {
    $other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
});
$t->check("a failed move of a task canceled during it answers the error ($answer)", false !== strpos($answer, 'Unable to connect to ssh'));
$t->check('and the task stays canceled, with no task.completed event', [5, 100, 0] === $stored($id));

$t->finish();
