<?php
/**
 * Start Now for a waiting multicast session (#2258).
 *
 * THE FEATURE. udp-sender holds for the hosts a session was sized for, until
 * --max-wait. MulticastSession::startNow() cancels the tasks that have not
 * arrived and lowers sessclients to the hosts left. The daemon's
 * startIfAllConnected() then sends the start message, with no schema or
 * daemon change.
 *
 * WHAT THIS PINS:
 *
 *   startNow()   DRIVEN against an in-memory model of the session tables
 *                (the same query shapes tests/multicast-cancel-one-host.test.php
 *                answers). A queued registered task is canceled with its
 *                association row; checked-in and in-progress tasks are kept;
 *                a hostless queued task is kept; sessclients ends at the
 *                associations left, written by UPDATE and not by save(); a
 *                started, not-active or nobody-joined session answers 409 and
 *                changes nothing.
 *   The wiring   The route permission, the POST guard, the session id read
 *                from "sessionid", the site scope and the task type gate.
 *
 * Usage: php tests/multicast-start-now.test.php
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
use FOG\Items\MulticastSession;
use FOG\Items\TaskState;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-start-now');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/** @var string the message of the last startNow() refusal */
$startNowMessage = '';

// The in-memory model of the session tables, shared with the retry test.
require __DIR__ . '/lib/multicast-session-tables.php';

$queued = (int)TaskState::getQueuedState();
$checkedIn = (int)TaskState::getCheckedInState();
$progress = (int)TaskState::getProgressState();
$complete = (int)TaskState::getCompleteState();
$canceled = (int)TaskState::getCancelledState();

/**
 * Builds the tables for session 10.
 *
 * Tasks: 1 queued registered, 2 checked in, 3 in progress, 4 queued
 * hostless. Session 10 was sized for $sized hosts.
 *
 * @param int         $sized         msSessClients.
 * @param int         $sessionState  msState.
 * @param string|null $transferStart msTransferStart.
 * @param array|null  $taskStates    task id => state, overriding the above.
 *
 * @return MulticastSessionTables
 */
function startTables($sized, $sessionState, $transferStart, $taskStates = null)
{
    global $queued, $checkedIn, $progress;
    $states = $taskStates ?: [
        1 => $queued,
        2 => $checkedIn,
        3 => $progress,
        4 => $queued
    ];
    $m = new MulticastSessionTables();
    $m->rows['multicastSessionsAssoc'] = [];
    $m->rows['tasks'] = [];
    $n = 0;
    foreach ($states as $id => $state) {
        $m->rows['multicastSessionsAssoc'][] = [
            'msaID' => ++$n,
            'msID' => 10,
            'tID' => $id
        ];
        $m->rows['tasks'][] = [
            'taskID' => $id,
            'taskStateID' => $state,
            // Task 4 is the hostless token task of an old FOS.
            'taskHostID' => 4 === $id ? null : 100 + $id
        ];
    }
    $m->rows['multicastSessions'] = [
        [
            'msID' => 10,
            'msName' => 'lab',
            'msBasePort' => 9000,
            'msLogPath' => 'img',
            'msImage' => 1,
            'msClients' => 0,
            'msSessClients' => $sized,
            'msState' => $sessionState,
            'msTransferStart' => $transferStart,
            'msMaxwait' => 600,
            'msNFSGroupID' => 1
        ]
    ];
    return $m;
}

/**
 * Runs startNow() on session 10.
 *
 * @param MulticastSessionTables $m The tables.
 *
 * @return array [canceled count or null, exception code or null]
 */
function runStartNow($m)
{
    global $db, $startNowMessage;
    $db->responder = [$m, 'answer'];
    $count = null;
    $code = null;
    $startNowMessage = '';
    // UbootTftpSync reaches for a storage node the fake cannot give it; its
    // complaint is about the harness, not about the behavior under test.
    ob_start();
    try {
        $count = @(new MulticastSession(10))->startNow();
    } catch (\Exception $e) {
        $code = $e->getCode();
        $startNowMessage = $e->getMessage();
    }
    ob_end_clean();
    $db->responder = null;
    return [$count, $code];
}

// --- A waiting session: two arrived, one queued, one hostless -------------
$m = startTables(4, $queued, null);
list($count, $code) = runStartNow($m);
$t->check(
    'startNow() answers with how many tasks it canceled',
    1 === $count && null === $code
);
$t->check(
    'a queued registered task is canceled',
    $canceled === $m->taskState(1)
);
$t->check(
    'and its association row is deleted',
    [2, 3, 4] === $m->assocTasks(10)
);
$t->check(
    'a checked-in task is kept',
    $checkedIn === $m->taskState(2) && in_array(2, $m->assocTasks(10))
);
$t->check(
    'an in-progress task is kept',
    $progress === $m->taskState(3) && in_array(3, $m->assocTasks(10))
);
$t->check(
    'a hostless queued task is kept, as startIfAllConnected() keeps it',
    $queued === $m->taskState(4) && in_array(4, $m->assocTasks(10))
);
$t->check(
    'sessclients ends at the associations left',
    3 === $m->sessClients(10)
);
$t->check(
    'the session is not canceled',
    $queued === (int)$m->rows['multicastSessions'][0]['msState']
);

// --- A by-name session: sized 40, five arrived, none queued ---------------
$m = startTables(
    40,
    $queued,
    null,
    [1 => $checkedIn, 2 => $checkedIn, 3 => $progress, 4 => $progress, 5 => $checkedIn]
);
list($count, $code) = runStartNow($m);
$t->check(
    'a session joined by name cancels nothing',
    0 === $count && null === $code
);
$t->check(
    'and sessclients still falls to the five that arrived',
    5 === $m->sessClients(10)
);
$wrote = false;
foreach ($m->updates as $u) {
    if ('multicastSessions' === $u[0] && isset($u[1]['msSessClients'])) {
        $wrote = true;
    }
}
$t->check(
    'sessclients is written by UPDATE',
    $wrote
);
$t->check(
    'and not by save(), which upserts every field',
    0 === $m->inserts
);

// --- A session already sized low is left alone ----------------------------
$m = startTables(2, $queued, null, [1 => $checkedIn, 2 => $progress, 3 => $checkedIn]);
list($count, $code) = runStartNow($m);
$t->check(
    'a session sized below its associations keeps its size',
    0 === $count && 2 === $m->sessClients(10)
);

// --- Refusals: 409 and nothing changed ------------------------------------
$m = startTables(4, $progress, '2026-12-01 10:00:00');
$before = $m->snapshot();
list($count, $code) = runStartNow($m);
$t->check(
    'a session whose transfer started answers 409 "already started"',
    null === $count && 409 === $code
    && 'This multicast session has already started.' === $startNowMessage
);
$t->check(
    'and changes nothing',
    $before === $m->snapshot()
);

$m = startTables(
    4,
    $queued,
    null,
    [1 => $queued, 2 => $queued, 3 => $queued, 4 => $queued]
);
$before = $m->snapshot();
list($count, $code) = runStartNow($m);
$t->check(
    'a session where no task arrived answers 409, saying nobody joined',
    null === $count && 409 === $code
    && 'No host has joined this session yet.' === $startNowMessage
);
$t->check(
    'and cancels nobody',
    $before === $m->snapshot()
);

foreach (['complete' => $complete, 'canceled' => $canceled] as $label => $state) {
    $m = startTables(4, $state, null);
    $before = $m->snapshot();
    list($count, $code) = runStartNow($m);
    $t->check(
        "a $label session answers 409 \"no longer active\"",
        null === $count && 409 === $code
        && 'This multicast session is no longer active.' === $startNowMessage
    );
    $t->check(
        "and a $label session changes nothing",
        $before === $m->snapshot()
    );
}

// --- The wiring no behavior test reaches ----------------------------------
$web = dirname(__DIR__) . '/packages/web';
$taskSrc = (string)file_get_contents($web . '/src/Pages/TaskManagement.php');

/**
 * The body of one method, from its signature to the closing brace at the
 * same indent.
 *
 * @param string $source the file
 * @param string $name   the method name
 *
 * @return string
 */
function startMethodBody($source, $name)
{
    if (!preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    )) {
        return '';
    }
    return $m[1];
}

$post = startMethodBody($taskSrc, 'startnowPost');
$get = startMethodBody($taskSrc, 'startnow');
$t->check(
    'the Start Now sub needs task.task on POST',
    'task.task' === Authorization::resolvePagePermission('task', 'startnow', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'task.task' === Authorization::resolvePagePermission('task', 'startnow', false)
);
$t->check('startnowPost() exists', '' !== $post);
$t->check(
    'startnowPost() begins with the auth and CSRF check',
    0 === strpos(ltrim($post), 'self::checkAuthAndCSRF();')
);
$t->check(
    'it reads "sessionid", not "id"',
    false !== strpos($post, "INPUT_POST, 'sessionid'")
);
$t->check(
    'it applies the site scope',
    false !== strpos($post, 'BootPin::sessionInScope(')
);
$t->check(
    'and the task type gate',
    false !== strpos($post, 'assertTaskType(')
);
$t->check(
    'a GET answers 405',
    false !== strpos($get, 'HTTP_METHOD_NOT_ALLOWED')
);

$t->finish();
