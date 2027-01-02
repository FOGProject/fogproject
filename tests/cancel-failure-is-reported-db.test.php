<?php
/**
 * A cancel that the database refuses is not reported as a success (#3409).
 *
 * TaskManager::cancel() and MulticastSessionManager::cancel() leave the snapin
 * job or the session open when a task could not be canceled, and they say so.
 * Every caller must pass that on:
 *
 *  - the task pages, Image > Multicast and Start Now answer 500 with an error;
 *  - DELETE /{class}/{id}/cancel answers 500;
 *  - a new tasking of a host or a group is refused, with 500 for a host, and
 *    the row it wanted to replace is still there, with no new task beside it.
 *
 * A page cancel with no cancelconfirm field cancels nothing, so it answers 400
 * and not a success (#3629).
 *
 * Each case reseeds, puts a trigger on one row that refuses its UPDATE, and
 * runs the real handler in a child process, because the answer ends the
 * process. The same request with no trigger must work, and a request that
 * finds nothing to cancel is a success.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_cancelfail_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/cancel-failure-is-reported-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Pages\ImageManagement;
use FOG\Pages\TaskManagement;
use FOG\Router\Route;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP cancel failure is reported DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

if (false === getenv('CFR_CHILD_DB')) {
    $pdo = efdBoot('cancelfail');
} else {
    $pdo = null;
    FogTestHarness::boot('cancelfail-child');
}

/** Captures the terminal response of a page. */
trait CfrPageStub
{
    protected static function jsonSend($code, $body)
    {
        $sent = new EfdSent('sent');
        $sent->status = $code;
        $sent->body = (array)json_decode($body, true);
        throw $sent;
    }
}
/** The real pages. */
class CfrTaskPage extends TaskManagement
{
    use CfrPageStub;
}
/** @see CfrTaskPage */
class CfrImagePage extends ImageManagement
{
    use CfrPageStub;
}
/** The master node lookup asks whether the node answers: yes. */
class CfrAlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

define('CFR_MARKER', 'CFR-RESULT:');

/**
 * Puts the whole world back. All tasks and sessions are Queued but task 7.
 *
 * Host 1: tasks 1 (Deploy) and 3 (Multicast, session 1). Host 2: tasks 6 and
 * 9 (All Snapins), with snapin job 3 and its snapin task 3. Host 4: task 7
 * (Multicast, session 1, checked in) and task 8 (Deploy). Session 3 is empty.
 * Group 1 holds host 4 only.
 *
 * @param \PDO $pdo the connection
 *
 * @return void
 */
function cfrSeed(\PDO $pdo)
{
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs',
        'snapinTasks', 'hosts', 'groups', 'groupMembers', 'images', 'taskLog',
        'webhookEvents', 'taskTypes', 'imageGroupAssoc', 'nfsGroups',
        'nfsGroupMembers', 'snapins', 'snapinAssoc', 'imageTypes',
        'scheduledTasks', 'fileDeleteQueue'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    $rows = [
        'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
        'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)'
            => "(1, 'cfr-img', 'cfr', 1, 1, 9, '1')",
        'nfsGroups (ngID, ngName)' => "(1, 'cfr')",
        'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => "(1, 1, '1')",
        'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
            => "(1, 'cfr', 1, '1', '1', '192.0.2.1', '/images', '/images', 'fog', 'x', 10)",
        'snapins (sID, sName, sFilePath, sEnabled)' => "(1, 'cfr', 'cfr.sh', '1')",
        'snapinAssoc (saHostID, saSnapinID)' => '(2, 1)',
        'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess)'
            => "(1, 'Deploy', 'i', 'down', 'both'), (8, 'Multicast', 'i', 'down', 'both'), (12, 'All Snapins', 'i', 'fog', 'both')",
        'hosts (hostID, hostName, hostImage, hostPending)' => "(1, 'cfr-1', 1, '0'), (2, 'cfr-2', 1, '0'), (4, 'cfr-4', 1, '0'), (5, 'cfr-5', 1, '0')",
        '`groups` (groupID, groupName)' => "(1, 'cfr')",
        'groupMembers (gmHostID, gmGroupID)' => '(4, 1)',
        'tasks (taskID, taskHostID, taskStateID, taskTypeID)'
            => '(1, 1, 1, 1), (3, 1, 1, 8), (6, 2, 1, 12), (9, 2, 1, 12), (7, 4, 2, 8), (8, 4, 1, 1), (10, 5, 1, 1), (11, 5, 1, 12)',
        'multicastSessions (msID, msState, msNFSGroupID, msSessClients)' => '(1, 1, 1, 2), (3, 1, 1, 0)',
        'multicastSessionsAssoc (msID, tID)' => '(1, 3), (1, 7)',
        'snapinJobs (sjID, sjHostID, sjStateID, sjTaskID)' => '(3, 2, 1, NULL), (5, 5, 1, 10)',
        'snapinTasks (stID, stJobID, stState, stSnapinID)' => '(3, 3, 1, 1), (5, 5, 1, 1)',
        'scheduledTasks (stID, stName, stType, stTaskTypeID, stIsGroup, stGroupHostID)' => "(1, 'cfr', 'C', 1, '0', 1)",
        'fileDeleteQueue (fdqID, fdqPathName, fdqPathType, fdqStorageGroupID, fdqState)' => "(1, 'cfr-old', 'Image', 1, 1)"
    ];
    foreach ($rows as $into => $values) {
        $pdo->exec("INSERT INTO $into VALUES $values");
    }
}

// Child: bind to the parent's database, run one case, print the answer.
if (false !== getenv('CFR_CHILD_DB')) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    efdBind(
        new \PDO(
            $dsn . ';dbname=' . getenv('CFR_CHILD_DB'),
            false === $user ? 'root' : $user,
            false === $pass ? '' : $pass,
            [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
            ]
        ),
        (string)getenv('CFR_CHILD_DB')
    );
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new CfrAlwaysOnline());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    list($kind, $what, $arg, $noConfirm) = json_decode((string)getenv('CFR_CASE'), true) + [3 => false];
    $result = ['status' => 0, 'error' => ''];
    try {
        if ('rest' === $kind) {
            // The seam that turns the router's own exit into an exception.
            FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
            Route::cancel($what, (int)$arg);
        } elseif ('host' === $kind) {
            // Under php-cgi a refusal is a status line, a body and an exit.
            (new Host((int)$arg))->createImagePackage(
                Route::getItem('tasktype', (int)$what),
                'cfr',
                false,
                false,
                12 === (int)$what ? -1 : false,
                false,
                'tester'
            );
        } elseif ('group' === $kind) {
            (new Group(1))->createImagePackage(
                Route::getItem('tasktype', 1),
                'cfr',
                false,
                false,
                false,
                true,
                'tester',
                '',
                false,
                false,
                false,
                false,
                0,
                0,
                false,
                \FOG\Items\NodeAddress::FAMILY_AUTO,
                0,
                [7, 8]
            );
        } else {
            $post = ['cancelconfirm' => 1, 'sessionid' => 1];
            if ($noConfirm) {
                unset($post['cancelconfirm']);
            }
            efdRequest($kind, '', $post);
            $GLOBALS['sub'] = 'list';
            unset($GLOBALS['id']);
            $GLOBALS['filter_input_array_fixture'] = ['tasks' => $arg];
            $page = 'image' === $kind ? new CfrImagePage() : new CfrTaskPage();
            $page->{$what}();
        }
    } catch (EfdSent $sent) {
        $result = ['status' => (int)$sent->status, 'error' => (string)($sent->body['error'] ?? '')];
    } catch (\Exception $e) {
        $result = [
            'status' => (int)$e->getCode(),
            'error' => $e->getMessage(),
            'refusal' => \FOG\Exception\DeployRefused::isRefusal($e),
        ];
    }
    echo CFR_MARKER . json_encode($result) . "\n";
    FogTestHarness::verdict(0);
}
$t = new FogChecks();

if (!$pdo instanceof \PDO) {
    fwrite(STDERR, "FAIL: the parent did not boot a database\n");
    exit(1);
}
$database = 'fog_editfield_cancelfail_' . getmypid();
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");

/**
 * Runs one case in a child process.
 *
 * @param string $database the scratch database
 * @param array  $case     [kind, what, argument, true for no cancelconfirm]
 *
 * @return array [status, error, everything the child printed]
 */
function cfrRun($database, array $case)
{
    $env = array_merge(getenv(), ['CFR_CHILD_DB' => $database, 'CFR_CASE' => json_encode($case)]);
    $command = [PHP_BINARY, __FILE__];
    // Host::createImagePackage() rethrows under the CLI, with no status.
    if ('host' === $case[0]) {
        $command = ['php-cgi'];
        $env += [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'GET',
        ];
    }
    $errFile = (string)tempnam(sys_get_temp_dir(), 'cfr-err-');
    $proc = proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']], $pipes, null, $env);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $out .= (string)file_get_contents($errFile);
    @unlink($errFile);
    foreach (preg_split('/\R/', $out) as $line) {
        if (0 === strpos($line, CFR_MARKER)) {
            $result = json_decode(substr($line, strlen(CFR_MARKER)), true);
            return [(int)$result['status'], (string)$result['error'], $out];
        }
    }
    preg_match('/^Status: (\d+)/m', $out, $status);
    preg_match('/^\{"error":"([^"]*)"/m', $out, $error);
    return [(int)($status[1] ?? 0), $error[1] ?? '', $out];
}

$sql = [
    'task' => 'SELECT taskStateID FROM tasks WHERE taskID = ',
    'session' => 'SELECT msState FROM multicastSessions WHERE msID = ',
    'clients' => 'SELECT msSessClients FROM multicastSessions WHERE msID = ',
    'job' => 'SELECT sjStateID FROM snapinJobs WHERE sjID = ',
    'scheduled' => 'SELECT COUNT(*) FROM scheduledTasks WHERE stID = ',
    'deletion' => 'SELECT fdqState FROM fileDeleteQueue WHERE fdqID = ',
    'newtasks' => 'SELECT COUNT(*) FROM tasks WHERE taskID > 9 AND taskHostID = ',
];
$refuse = [
    'task' => "tasks FOR EACH ROW BEGIN IF NEW.taskID = %d THEN SIGNAL SQLSTATE '45000'",
    'job' => "snapinJobs FOR EACH ROW BEGIN IF NEW.sjID = %d AND NEW.sjStateID = 5 THEN SIGNAL SQLSTATE '45000'",
    'session' => "multicastSessions FOR EACH ROW BEGIN IF NEW.msID = %d AND NEW.msState = 5 THEN SIGNAL SQLSTATE '45000'",
];
$unfinished = 'The cancel did not finish. Try again.';
$notUpdated = 'Unable to update task';

// name => [case, the row that refuses, the message, what stays, what a
// working request changes it to]. A 'row id' key is read with $sql.
$cases = [
    'activePost' => [['task', 'activePost', [1]], 'task 1', $unfinished, ['task 1' => 1], ['task 1' => 5]],
    // Task 10 is a deploy, and takes its linked snapin job with it.
    'activePost, the linked snapin job it leaves behind' => [
        ['task', 'activePost', [10]], 'job 5', $unfinished, ['task 11' => 1, 'job 5' => 1], ['task 11' => 1, 'job 5' => 5],
    ],
    'activePost, a session it empties' => [
        ['task', 'activePost', [3, 7]], 'session 1', $unfinished, ['session 1' => 1], ['session 1' => 5],
    ],
    'activemulticastPost' => [
        ['task', 'activemulticastPost', [1]], 'task 3', $unfinished,
        ['task 3' => 1, 'session 1' => 1], ['task 3' => 5, 'session 1' => 5],
    ],
    'activemulticastPost, a session with no task' => [
        ['task', 'activemulticastPost', [3]], 'session 3', $unfinished, ['session 3' => 1], ['session 3' => 5],
    ],
    'activesnapinsPost' => [
        ['task', 'activesnapinsPost', [3]], 'task 6', $unfinished, ['task 6' => 1, 'job 3' => 1], ['task 6' => 5, 'job 3' => 5],
    ],
    // Both snapin tasks of the host: the job stays for one that is left (#3447).
    'activePost, a snapin job it closes' => [
        ['task', 'activePost', [6, 9]], 'job 3', $unfinished, ['job 3' => 1], ['task 6' => 5, 'job 3' => 5, 'task 9' => 5],
    ],
    'activesnapinsPost, the job itself' => [
        ['task', 'activesnapinsPost', [3]], 'job 3', $unfinished, ['job 3' => 1], ['task 6' => 5, 'job 3' => 5],
    ],
    'sessionCancel' => [
        ['image', 'sessionCancel', [1]], 'task 3', $unfinished,
        ['task 3' => 1, 'session 1' => 1], ['task 3' => 5, 'session 1' => 5],
    ],
    'startnowPost' => [
        ['task', 'startnowPost', []], 'task 3', $unfinished,
        ['task 3' => 1, 'clients 1' => 2], ['task 3' => 5, 'clients 1' => 1],
    ],
    'REST cancel of a task' => [['rest', 'task', 1], 'task 1', $unfinished, ['task 1' => 1], ['task 1' => 5]],
    'REST cancel of a multicast task' => [
        ['rest', 'task', 3], 'task 3', $unfinished, ['task 3' => 1, 'clients 1' => 2], ['task 3' => 5, 'clients 1' => 1],
    ],
    'REST cancel of a host' => [
        // Task 9 is left, and keeps the only job (#3447).
        ['rest', 'host', 2], 'task 6', $unfinished, ['task 6' => 1, 'job 3' => 1], ['task 6' => 5, 'job 3' => 1, 'task 9' => 1],
    ],
    'REST cancel of a group' => [
        ['rest', 'group', 1], 'task 8', $unfinished, ['task 7' => 2, 'task 8' => 1], ['task 7' => 5, 'task 8' => 5],
    ],
    'REST cancel of a session' => [
        ['rest', 'multicastsession', 1], 'task 3', $unfinished,
        ['task 3' => 1, 'session 1' => 1], ['task 3' => 5, 'session 1' => 5],
    ],
    'REST cancel of a snapin task' => [
        ['rest', 'snapintask', 3], 'task 6', $unfinished, ['task 6' => 1, 'job 3' => 1], ['task 6' => 5, 'job 3' => 5],
    ],
    'REST cancel of a snapin job' => [
        ['rest', 'snapinjob', 3], 'task 6', $unfinished, ['task 6' => 1, 'job 3' => 1], ['task 6' => 5, 'job 3' => 5],
    ],
    'REST cancel of a snapin job, the job itself' => [
        ['rest', 'snapinjob', 3], 'job 3', $unfinished, ['job 3' => 1], ['task 6' => 5, 'job 3' => 5],
    ],
    // Task 6 is the task the host holds. The deploy cancels it by itself, and
    // 9 with the leftover snapins; All Snapins keeps it and cancels 9.
    'Deploy of a host, its own snapin task' => [
        ['host', 1, 2], 'task 6', $notUpdated,
        ['task 6' => 1, 'job 3' => 1, 'newtasks 2' => 0], ['task 6' => 5, 'job 3' => 5, 'newtasks 2' => 1],
    ],
    'Deploy of a host, a leftover snapin task' => [
        ['host', 1, 2], 'task 9', $notUpdated,
        ['task 9' => 1, 'newtasks 2' => 0], ['task 9' => 5, 'newtasks 2' => 1],
    ],
    'All Snapins of a host, a leftover snapin task' => [
        ['host', 12, 2], 'task 9', $notUpdated, ['task 9' => 1, 'job 3' => 1], ['task 9' => 5, 'job 3' => 5],
    ],
];
$hasCgi = '' !== trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if (!$hasCgi) {
    FogTestHarness::failIfCiLacksCgi('the host tasking cases did not run');
    echo "note: no php-cgi binary, the host tasking cases did not run\n";
}
$read = static function (array $rows) use ($pdo, $sql) {
    foreach (array_keys($rows) as $row) {
        list($kind, $id) = explode(' ', $row);
        $rows[$row] = (int)$pdo->query($sql[$kind] . (int)$id)->fetchColumn();
    }
    return $rows;
};
$arm = static function ($row) use ($pdo, $refuse) {
    list($kind, $id) = explode(' ', $row);
    $pdo->exec(
        'CREATE TRIGGER `refuse` BEFORE UPDATE ON ' . sprintf($refuse[$kind], $id)
        . " SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
    );
};
foreach ($cases as $name => list($case, $refused, $message, $stays, $moves)) {
    if ('host' === $case[0] && !$hasCgi) {
        continue;
    }
    cfrSeed($pdo);
    $arm($refused);
    list($status, $error, $out) = cfrRun($database, $case);
    $t->check(
        "$name: a refused write answers 500 and says so ($status, $error) [" . substr($out, 0, 600) . ']',
        500 === $status && false !== strpos($error, $message)
    );
    $got = $read($stays);
    $t->check("$name: and what it could not cancel is still open " . json_encode($got), $stays === $got);
    cfrSeed($pdo);
    list($status, $error, $out) = cfrRun($database, $case);
    $got = $read($moves);
    $t->check(
        "$name: the same request works when nothing refuses it ($status, $error) " . json_encode($got)
            . ' [' . substr($out, 0, 600) . ']',
        $status < 400 && '' === $error && $moves === $got
    );
}

// A snapin row the database refuses (#3459): a server fault, and the answer
// does not show the SQL.
foreach ($hasCgi ? ['snapinTasks' => 'Failed to create task', 'snapinJobs' => 'Failed to create Snapin Job'] : [] as $table => $message) {
    cfrSeed($pdo);
    $pdo->exec(
        "CREATE TRIGGER `refuse` BEFORE INSERT ON $table FOR EACH ROW SIGNAL SQLSTATE '45000'"
        . " SET MESSAGE_TEXT = 'refused by the test'"
    );
    list($status, $error, $out) = cfrRun($database, ['host', 12, 2]);
    $t->check(
        "All Snapins of a host, $table refused: 500 and a plain message ($status, $error) [" . substr($out, 0, 600) . ']',
        500 === $status && $message === $error
    );
}

// A group rethrows, and its callers map it.
cfrSeed($pdo);
$pdo->exec('DELETE FROM tasks WHERE taskID = 7');
$arm('task 8');
list($status, $error, $out) = cfrRun($database, ['group', '', '']);
$got = $read(['task 8' => 0, 'newtasks 4' => 0]);
$t->check(
    "a group deploy that cannot replace a task is refused ($error) " . json_encode($got) . ' [' . substr($out, 0, 600) . ']',
    $notUpdated === $error && ['task 8' => 1, 'newtasks 4' => 0] === $got
);
$t->check(
    'and its callers read it as a server fault, not as a refusal',
    false !== strpos($out, '"refusal":false')
);
cfrSeed($pdo);
$pdo->exec('DELETE FROM tasks WHERE taskID = 7');
list($status, $error, $out) = cfrRun($database, ['group', '', '']);
$got = $read(['task 8' => 0, 'newtasks 4' => 0]);
$t->check(
    "and it replaces the task when nothing refuses it ($error) " . json_encode($got) . ' [' . substr($out, 0, 600) . ']',
    '' === $error && ['task 8' => 5, 'newtasks 4' => 1] === $got
);

// Another process ended them first: nothing to cancel is a success.
foreach (['activePost' => ['task', [1]], 'activemulticastPost' => ['task', [3]], 'sessionCancel' => ['image', [3]]] as $method => list($node, $ids)) {
    cfrSeed($pdo);
    $pdo->exec('UPDATE tasks SET taskStateID = 4');
    list($status, $error) = cfrRun($database, [$node, $method, $ids]);
    $t->check("$method: nothing left to cancel is a success ($status, $error)", $status < 400 && '' === $error);
}

// No cancelconfirm field: nothing is canceled, and the answer says so (#3629).
// The same request with the field cancels the row.
foreach ([
    'activePost' => ['task', 1, ['task 1' => 1], ['task 1' => 5]],
    'activemulticastPost' => ['task', 1, ['session 1' => 1], ['session 1' => 5]],
    'activesnapinsPost' => ['task', 3, ['job 3' => 1], ['job 3' => 5]],
    'activescheduledPost' => ['task', 1, ['scheduled 1' => 1], ['scheduled 1' => 0]],
    'activescheduleddelsPost' => ['task', 1, ['deletion 1' => 1], ['deletion 1' => 5]],
    'sessionCancel' => ['image', 1, ['session 1' => 1], ['session 1' => 5]]
] as $method => list($node, $id, $open, $canceled)) {
    foreach ([true, false] as $noConfirm) {
        cfrSeed($pdo);
        list($status, $error, $out) = cfrRun($database, [$node, $method, [$id], $noConfirm]);
        $got = $read($open);
        $t->check(
            $method . ($noConfirm ? ': no cancelconfirm is a 400 that says nothing was canceled' : ': with cancelconfirm it cancels')
                . " ($status, $error) " . json_encode($got) . ' [' . substr($out, 0, 600) . ']',
            $noConfirm
                ? 400 === $status && false !== strpos($error, 'Nothing was canceled') && $open === $got
                : $status < 400 && '' === $error && $canceled === $got
        );
    }
}

$t->finish();
