<?php
/**
 * The per-session client view on Active Multicast Tasks (#2253).
 *
 * An admin could see each multicast session but not the hosts in it. Three
 * things must hold:
 *
 * - The counts are right. TaskManagement::multicastClientCounts() is pure, so
 *   it is driven directly, keyed by the TaskState helpers, with no database.
 *   A state that is none of the six counts in the total only.
 * - The JS sends "sessionid", never "id". On node=task the page constructor
 *   reads id as a Task id and answers 404 before the sub runs.
 * - The sub and the modal are wired: the sub exists as a public method, the
 *   modal is emitted outside the task.task gate, and the JS clears its poll
 *   and bumps its sequence counter when the modal hides.
 *
 * Usage: php tests/multicast-session-clients.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-session-clients');
FogTestHarness::fakeDb();

use FOG\Items\TaskState;
use FOG\Pages\TaskManagement;

$t = new FogChecks();

$queued = (int)TaskState::getQueuedState();
$checkedIn = (int)TaskState::getCheckedInState();
$progress = (int)TaskState::getProgressState();
$complete = (int)TaskState::getCompleteState();
$failed = (int)TaskState::getFailedState();
$canceled = (int)TaskState::getCancelledState();

// --------------------------------------------------------------- counts

$counts = TaskManagement::multicastClientCounts(
    [
        $queued, $queued, $checkedIn, $progress, $progress, $progress,
        $complete, $complete, $complete, $complete, $failed, $canceled, 999
    ]
);
$t->check('two queued', 2 === $counts['queued']);
$t->check('one checked in', 1 === $counts['checkedin']);
$t->check('three running', 3 === $counts['running']);
$t->check('four complete', 4 === $counts['complete']);
$t->check('one failed', 1 === $counts['failed']);
$t->check('one canceled', 1 === $counts['canceled']);
$t->check(
    'an unknown state counts in the total only',
    13 === $counts['total']
);
$empty = TaskManagement::multicastClientCounts([]);
$t->check(
    'no clients is all zeros',
    0 === array_sum($empty) && 0 === $empty['total']
);
// A complete host is not running: this is the break the test was made to see.
$one = TaskManagement::multicastClientCounts([$complete]);
$t->check(
    'a complete task is not counted as running',
    0 === $one['running'] && 1 === $one['complete']
);

// ------------------------------------------------------------ source shape

$jsSrc = (string)file_get_contents(
    __DIR__ . '/../packages/web/management/js/fog/task/fog.task.list.js'
);
$phpSrc = (string)file_get_contents(
    __DIR__ . '/../packages/web/src/Pages/TaskManagement.php'
);

$t->check(
    'the JS sends sessionid to the sub',
    1 === preg_match(
        '#sub=getMulticastSessionClients.*?data:\s*\{sessionid:#s',
        $jsSrc
    )
);
$t->check(
    'the JS never sends id to the sub',
    0 === preg_match(
        '#sub=getMulticastSessionClients.*?data:\s*\{\s*id\s*:#s',
        $jsSrc
    )
);
$t->check(
    'the JS clears the poll when the modal hides',
    1 === preg_match(
        "#hidden\\.bs\\.modal'.*?clearInterval\\(clientsTimer\\).*?"
        . 'clientsSeq\+\+#s',
        $jsSrc
    )
);
$t->check(
    'the server reads sessionid, not id',
    1 === preg_match(
        "#function getMulticastSessionClients\\(\\).*?"
        . "requestParam\\(\\s*'sessionid'#s",
        $phpSrc
    )
);
$t->check(
    'the sub is a public method',
    (new \ReflectionMethod(
        TaskManagement::class,
        'getMulticastSessionClients'
    ))->isPublic()
);
$t->check(
    'the modal is emitted outside the task.task gate',
    1 === preg_match(
        "#echo \\\$this->_sessionClientsModal\\(\\);\s*"
        . "if \\(Authorization::can\\('task\\.task'\\)\\)#",
        $phpSrc
    )
);

$t->finish();
