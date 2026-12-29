<?php
/**
 * Shutdown after deploy, changed while a deploy runs (#2286).
 *
 * THE FEATURE. FOS reads X-FOG-Shutdown from the completion reply and uses it
 * at the end of the task, unless the kernel line carries shutdownforced=1. So
 * the server's task flag is what powers a host off. An admin changes it for a
 * whole multicast session, or for selected unicast tasks, while they run.
 *
 * WHAT THIS PINS:
 *
 *   setShutdown()   MulticastSession::setShutdown() DRIVEN against the
 *                   in-memory session tables. It sets the session flag and
 *                   the flag of every LIVE task (Queued, Checked In, In
 *                   Progress), found by the lasting link and by the
 *                   association rows. A task in any other state keeps its
 *                   flag: Complete, Failed, Canceled, No Report, and a state
 *                   an administrator added.
 *   Selected tasks  TaskManager::setShutdown() DRIVEN against the same
 *                   tables: only live deploy and capture tasks in the ids
 *                   change; and each type goes through the task type gate, so
 *                   a type the user may not task refuses the whole request.
 *   The header      The real TaskQueue::ackIfAlreadyComplete() RUN in a
 *                   php-cgi child against a Complete hostless task, for a
 *                   stored flag of '', '0' and '1'. The child's response
 *                   headers carry X-FOG-Shutdown. checkout() is not run: see
 *                   the note at its pin below.
 *   The wiring      The two new subs need task.task on GET and POST.
 *
 * Usage: php tests/session-shutdown.test.php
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

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\MulticastSession;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Managers\TaskManager;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const RAW = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';
const MAC = 'aa:bb:cc:dd:ee:ff';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('session-shutdown-child');
    $db = FogTestHarness::fakeDb();
    // A Complete hostless deploy checked in just now: FOS retries its
    // checkout because the first reply was lost. The stored flag comes from
    // the query string.
    $tasks = [
        7 => hostlessRow(
            [
                'taskTokenHash' => hash('sha256', RAW),
                'taskStateID' => TaskState::getCompleteState(),
                'taskCheckIn' => FOGBase::niceDate()->format('Y-m-d H:i:s'),
                'taskShutdown' => (string)($_GET['sd'] ?? ''),
            ]
        ),
    ];
    $seen = [];
    $db->responder = hostlessResponder($tasks, $seen);
    // Prints the header and '##' and exits when the token finds the task.
    FOG\TaskHandling\TaskQueue::ackIfAlreadyComplete();
    echo "NONE\n";
    exit;
}

/**
 * Runs the retry ack in a php-cgi child and returns what it answered.
 *
 * @param string $flag the stored taskShutdown: '', '0' or '1'
 *
 * @return array [response headers by lowercase name, body]
 */
function ackChild($flag)
{
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $body = http_build_query(['fogtoken' => RAW, 'mac' => MAC, 'type' => 'down']);
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'sd=' . rawurlencode($flag),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // No -q: php-cgi then prints the response headers before the body.
    $proc = proc_open(
        array_merge([$bin], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return [[], 'SPAWN FAILED'];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $parts = preg_split('/\r?\n\r?\n/', $out, 2);
    $headers = [];
    foreach (preg_split('/\r?\n/', (string)$parts[0]) as $line) {
        if (false !== strpos($line, ':')) {
            list($name, $value) = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }
    return [$headers, trim((string)($parts[1] ?? $out))];
}

FogTestHarness::boot('session-shutdown');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

require __DIR__ . '/lib/multicast-session-tables.php';

$queued = (int)TaskState::getQueuedState();
$checkedIn = (int)TaskState::getCheckedInState();
$progress = (int)TaskState::getProgressState();
$complete = (int)TaskState::getCompleteState();
$canceled = (int)TaskState::getCancelledState();
$failed = (int)TaskState::getFailedState();
// A state no stock list names, as an administrator can add one.
$adminState = 99;
// No Report resolves by name, and is 0 where its row does not exist.
$noReport = (int)TaskState::getNoReportState() ?: 98;

/**
 * Session 10 with tasks 1..8.
 *
 * Task 1 queued, 2 in progress, 3 complete, 4 failed, 5 canceled, 6 in
 * progress with an association row and no lasting link (as a task from before
 * schema 491 is), 7 No Report, 8 in an administrator's own state. Every task
 * starts with taskShutdown 0.
 *
 * @param int $flag msShutdown
 *
 * @return MulticastSessionTables
 */
function shutdownTables($flag)
{
    global $queued, $progress, $complete, $canceled, $failed;
    global $noReport, $adminState;
    $states = [
        1 => $queued, 2 => $progress, 3 => $complete, 4 => $failed,
        5 => $canceled, 6 => $progress, 7 => $noReport, 8 => $adminState
    ];
    $m = new MulticastSessionTables();
    $m->rows['multicastSessionsAssoc'] = [];
    $m->rows['tasks'] = [];
    foreach ($states as $id => $state) {
        // Task 6 has no lasting link; the association row finds it.
        $m->rows['tasks'][] = [
            'taskID' => $id,
            'taskStateID' => $state,
            'taskHostID' => 100 + $id,
            'taskShutdown' => '0',
            'taskMulticastSessionID' => 6 === $id ? null : 10
        ];
        if (6 === $id) {
            $m->rows['multicastSessionsAssoc'][] = [
                'msaID' => $id,
                'msID' => 10,
                'tID' => $id
            ];
        }
    }
    $m->rows['multicastSessions'] = [
        [
            'msID' => 10,
            'msName' => 'lab',
            'msBasePort' => 9000,
            'msImage' => 1,
            'msState' => $queued,
            'msShutdown' => $flag,
            'msNFSGroupID' => 1
        ]
    ];
    return $m;
}

/**
 * A task's taskShutdown now.
 *
 * @param MulticastSessionTables $m  The tables.
 * @param int                    $id The task.
 *
 * @return string
 */
function taskFlag($m, $id)
{
    foreach ($m->rows['tasks'] as $row) {
        if ($row['taskID'] == $id) {
            return (string)$row['taskShutdown'];
        }
    }
    return '?';
}

/**
 * Runs setShutdown() on session 10.
 *
 * @param MulticastSessionTables $m    The tables.
 * @param bool                   $flag The value.
 *
 * @return array [count or null, exception code or null]
 */
function runSetShutdown($m, $flag)
{
    global $db;
    $db->responder = [$m, 'answer'];
    $count = null;
    $code = null;
    ob_start();
    try {
        $count = @(new MulticastSession(10))->setShutdown($flag);
    } catch (\Exception $e) {
        $code = $e->getCode();
    }
    ob_end_clean();
    $db->responder = null;
    return [$count, $code];
}

// --- Shutdown on: live tasks change, every other task keeps its flag ------
$m = shutdownTables(0);
list($count, $code) = runSetShutdown($m, true);
$t->check(
    'setShutdown(true) answers with the three live tasks it changed',
    3 === $count && null === $code
);
$t->check(
    'the session flag is written',
    1 === (int)$m->rows['multicastSessions'][0]['msShutdown']
);
$t->check('a queued task gets the flag', '1' === taskFlag($m, 1));
$t->check('an in-progress task gets the flag', '1' === taskFlag($m, 2));
$t->check(
    'a task found only by its association row gets the flag',
    '1' === taskFlag($m, 6)
);
foreach ([3 => 'complete', 4 => 'failed', 5 => 'canceled',
    7 => 'No Report', 8 => 'administrator-state'] as $id => $name) {
    $t->check("a $name task keeps its flag", '0' === taskFlag($m, $id));
}

// --- Shutdown off: the same set changes back ------------------------------
$m = shutdownTables(1);
foreach ($m->rows['tasks'] as $i => $row) {
    $m->rows['tasks'][$i]['taskShutdown'] = '1';
}
list($count) = runSetShutdown($m, false);
$t->check(
    'setShutdown(false) changes the same three tasks',
    3 === $count
    && '0' === taskFlag($m, 1) && '0' === taskFlag($m, 2)
    && '0' === taskFlag($m, 6)
);
$t->check(
    'and every other task keeps its flag',
    '1' === taskFlag($m, 3) && '1' === taskFlag($m, 4)
    && '1' === taskFlag($m, 5) && '1' === taskFlag($m, 7)
    && '1' === taskFlag($m, 8)
);
$t->check(
    'and the session flag is cleared',
    0 === (int)$m->rows['multicastSessions'][0]['msShutdown']
);

// --- The daemon's old session object keeps the changed flag ---------------
// The multicast manager loads the session at start and later calls
// complete() or cancel() on that object. It must not put back the flag the
// session started with.
foreach (['complete', 'cancel'] as $closer) {
    $m = shutdownTables(1);
    $saved = [];
    $db->responder = function ($sql, $params) use ($m, &$saved) {
        // A new row is an INSERT; the loaded session, an UPDATE of the
        // columns that changed (:msShutdown_set).
        if (preg_match('/^\s*(INSERT\b.*|UPDATE\s+)`multicastSessions`/s', $sql)) {
            foreach ((array)$params as $k => $v) {
                if (false !== stripos((string)$k, 'msShutdown_insert')
                    || false !== stripos((string)$k, 'msShutdown_set')
                ) {
                    $saved[] = is_array($v) ? $v[0] : $v;
                }
            }
        }
        return $m->answer($sql, $params);
    };
    ob_start();
    $code = null;
    $daemonCopy = null;
    try {
        $daemonCopy = @new MulticastSession(10);
        // An admin turns shutdown off while the session runs.
        $m->rows['multicastSessions'][0]['msShutdown'] = 0;
        @$daemonCopy->$closer();
    } catch (\Exception $e) {
        $code = $e->getMessage();
    }
    ob_end_clean();
    $db->responder = null;
    // The re-read puts the stored flag into the data and the snapshot, so
    // the save writes no msShutdown at all: the old 1 is not put back, and
    // the stored 0 is not written back either.
    $t->check(
        "$closer() on the daemon's old object writes no flag",
        null === $code && [] === $saved
    );
    $t->check(
        "$closer() on the daemon's old object carries the stored flag",
        null !== $daemonCopy && 0 === (int)$daemonCopy->get('shutdown')
    );
}

// --- A session with no live task changes none -----------------------------
$m = shutdownTables(0);
foreach ([1, 2, 6] as $id) {
    foreach ($m->rows['tasks'] as $i => $row) {
        if ($row['taskID'] === $id) {
            $m->rows['tasks'][$i]['taskStateID'] = $complete;
        }
    }
}
list($count) = runSetShutdown($m, true);
$t->check(
    'with no live task, none changes',
    0 === $count && '0' === taskFlag($m, 1)
);

// --- An invalid session answers 404 ---------------------------------------
$none = new class extends MulticastSession {
    public function isValid()
    {
        return false;
    }
};
$code = null;
try {
    $none->setShutdown(true);
} catch (\Exception $e) {
    $code = $e->getCode();
}
$t->check('no such session answers 404', 404 === $code);

// --- Selected tasks: TaskManager::setShutdown() ---------------------------
$deploy = TaskType::DEPLOY;
$capture = TaskType::CAPTURE;
$wipe = TaskType::FAST_WIPE;
$snapin = TaskType::ALL_SNAPINS;

/**
 * Tasks 21..27 for the selected-task cases.
 *
 * 21 live deploy, 22 live capture, 23 live wipe, 24 live snapin, 25 complete
 * deploy, 26 No Report deploy, 27 live deploy that is not in the request.
 *
 * @return MulticastSessionTables
 */
function selectedTables()
{
    global $queued, $progress, $complete, $noReport;
    global $deploy, $capture, $wipe, $snapin;
    $spec = [
        21 => [$progress, $deploy], 22 => [$queued, $capture],
        23 => [$queued, $wipe], 24 => [$queued, $snapin],
        25 => [$complete, $deploy], 26 => [$noReport, $deploy],
        27 => [$queued, $deploy]
    ];
    $m = new MulticastSessionTables();
    $m->rows['tasks'] = [];
    foreach ($spec as $id => $one) {
        $m->rows['tasks'][] = [
            'taskID' => $id,
            'taskStateID' => $one[0],
            'taskTypeID' => $one[1],
            'taskHostID' => 100 + $id,
            'taskShutdown' => '0'
        ];
    }
    return $m;
}

/**
 * Runs TaskManager::setShutdown() as one user.
 *
 * @param MulticastSessionTables $m      The tables.
 * @param array                  $ids    The selected task ids.
 * @param int                    $userID The acting user.
 *
 * @return array [count or null, exception code or null]
 */
function runTaskShutdown($m, array $ids, $userID)
{
    global $db;
    $db->responder = [$m, 'answer'];
    $user = (new User())->set('id', $userID)->set('name', 'u' . $userID);
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $count = null;
    $code = null;
    ob_start();
    try {
        $count = @(new TaskManager())->setShutdown($ids, true);
    } catch (\Exception $e) {
        $code = $e->getCode();
    }
    ob_end_clean();
    $db->responder = null;
    return [$count, $code];
}

FogTestHarness::setStatic(
    'Authorization',
    '_taskTypes',
    [$deploy => 'Deploy', $capture => 'Capture', $wipe => 'Wipe', $snapin => 'Snapin']
);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [
        5 => ['task.task', 'tasktype.' . $deploy],
        6 => ['task.task', 'tasktype.*']
    ]
);

$m = selectedTables();
list($count, $code) = runTaskShutdown($m, [21, 22, 23, 24, 25, 26], 6);
$t->check(
    'a user who may task every type changes the two live imaging tasks',
    2 === $count && null === $code
    && '1' === taskFlag($m, 21) && '1' === taskFlag($m, 22)
);
$t->check(
    'a live wipe task is not changed',
    '0' === taskFlag($m, 23)
);
$t->check(
    'a live snapin task is not changed',
    '0' === taskFlag($m, 24)
);
$t->check(
    'a complete deploy task is not changed',
    '0' === taskFlag($m, 25)
);
$t->check(
    'a No Report deploy task is not changed',
    '0' === taskFlag($m, 26)
);
$t->check(
    'a task outside the selected ids is not changed',
    '0' === taskFlag($m, 27)
);

$m = selectedTables();
list($count, $code) = runTaskShutdown($m, [21, 22], 5);
$t->check(
    'a type the user may not task refuses the request with 403',
    null === $count && 403 === $code
);
$t->check(
    'and the allowed deploy task is not changed either',
    '0' === taskFlag($m, 21) && '0' === taskFlag($m, 22)
);

$m = selectedTables();
list($count, $code) = runTaskShutdown($m, [21, 25, 26], 5);
$t->check(
    'a user who may deploy changes the live deploy task',
    1 === $count && null === $code && '1' === taskFlag($m, 21)
);

$m = selectedTables();
list($count, $code) = runTaskShutdown($m, [], 6);
$t->check(
    'an empty selection changes nothing and reads nothing',
    0 === $count && 0 === $m->writes
);

// --- The header, from the real retry ack in a php-cgi child ---------------
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the header cases did not run');
    echo "SKIP: no php-cgi binary, so the header cases were not run\n";
} else {
    // An empty flag (a task made before the update) sends no header, so
    // FOS keeps its kernel line.
    foreach (['' => null, '0' => '0', '1' => '1'] as $stored => $sent) {
        list($headers, $body) = ackChild((string)$stored);
        $t->check(
            "a stored taskShutdown '" . $stored . "' sends X-FOG-Shutdown: "
            . json_encode($sent)
            . ' (got: ' . json_encode($headers['x-fog-shutdown'] ?? null)
            . ', body ' . json_encode($body) . ')',
            $sent === ($headers['x-fog-shutdown'] ?? null) && '##' === $body
        );
    }
}

// checkout() is not run. It needs the whole TaskQueue: a task in progress, an
// image move, a host update and the task log. The ack above is the same
// reply; this one pin only holds that checkout() sends the header before the
// success token. Whitespace is stripped, so php-cs-fixer cannot break it.
$web = dirname(__DIR__) . '/packages/web';
$queueSrc = (string)file_get_contents($web . '/src/TaskHandling/TaskQueue.php');
$t->check(
    'checkout() sends the header right before the success token',
    false !== strpos(
        preg_replace('/\s+/', '', $queueSrc),
        "self::_sendShutdownHeader(\$this->Task);echo'##';"
    )
);
// The registered-host arm of the ack is not run either: it needs a host
// found by MAC with its task history, which no fake-database fixture models.
// It sends the same header as the token arm driven above.
$t->check(
    'the registered-host ack sends the header right before the success token',
    false !== strpos(
        preg_replace('/\s+/', '', $queueSrc),
        "self::_sendShutdownHeader(\$Task);echo'##';"
    )
);

// --- The wiring no behavior test reaches -----------------------------------
$taskSrc = (string)file_get_contents($web . '/src/Pages/TaskManagement.php');

/**
 * The body of one method, without whitespace, so php-cs-fixer cannot break a
 * pin.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function shutdownMethodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return preg_replace('/\s+/', '', $m[1]);
}

foreach (['sessionshutdown', 'taskshutdown'] as $sub) {
    $t->check(
        "$sub needs task.task on POST",
        'task.task' === Authorization::resolvePagePermission('task', $sub, true)
    );
    $t->check(
        "$sub needs task.task on GET, so a viewer reaches nothing",
        'task.task' === Authorization::resolvePagePermission('task', $sub, false)
    );
    $post = shutdownMethodBody($taskSrc, $sub . 'Post');
    $get = shutdownMethodBody($taskSrc, $sub);
    $t->check("{$sub}Post() exists", '' !== $post);
    $t->check(
        "{$sub}Post() begins with the auth and CSRF check",
        0 === strpos($post, 'self::checkAuthAndCSRF();')
    );
    $t->check(
        "a GET of $sub answers 405",
        false !== strpos($get, 'HTTP_METHOD_NOT_ALLOWED')
    );
}
$post = shutdownMethodBody($taskSrc, 'sessionshutdownPost');
$t->check(
    'sessionshutdownPost() reads "sessionid", not "id"',
    false !== strpos($post, "INPUT_POST,'sessionid'")
);
$t->check(
    'sessionshutdownPost() hands the work to MulticastSession::changeShutdown()',
    false !== strpos($post, 'MulticastSession::changeShutdown(')
);

// --- changeShutdown(): site scope and the multicast type gate, DRIVEN -----
FogTestHarness::setStatic(
    'Authorization',
    '_taskTypes',
    [$deploy => 'Deploy', TaskType::MULTICAST => 'Multi-Cast']
);
FogTestHarness::setStatic('Authorization', '_registry', null);

/**
 * Runs MulticastSession::changeShutdown() as one user.
 *
 * @param MulticastSessionTables $m         The tables.
 * @param int                    $sessionID The session.
 * @param int                    $userID    The acting user.
 *
 * @return array [count or null, exception code or null]
 */
function runChangeShutdown($m, $sessionID, $userID)
{
    global $db;
    $db->responder = [$m, 'answer'];
    $user = (new User())->set('id', $userID)->set('name', 'u' . $userID);
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    $count = null;
    $code = null;
    ob_start();
    try {
        $count = @MulticastSession::changeShutdown($sessionID, true);
    } catch (\Exception $e) {
        $code = $e->getCode();
    }
    ob_end_clean();
    $db->responder = null;
    return [$count, $code];
}

$m = shutdownTables(0);
list($count, $code) = runChangeShutdown($m, 99, 6);
$t->check(
    'a session the router does not find answers 404',
    404 === $code && null === $count
);
list($count, $code) = runChangeShutdown($m, 10, 5);
$t->check(
    'a user who may not start multicast tasks is refused with 403',
    403 === $code
    && 0 === (int)$m->rows['multicastSessions'][0]['msShutdown']
    && '0' === taskFlag($m, 1)
);
list($count, $code) = runChangeShutdown($m, 10, 6);
$t->check(
    'a user who may start multicast tasks changes the session',
    3 === $count && null === $code
    && 1 === (int)$m->rows['multicastSessions'][0]['msShutdown']
);
$t->check(
    'taskshutdownPost() hands the work to TaskManager::setShutdown()',
    false !== strpos(
        shutdownMethodBody($taskSrc, 'taskshutdownPost'),
        '->setShutdown('
    )
);

$t->finish();
