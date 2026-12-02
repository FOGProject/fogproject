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
 * - The session's overall progress is right. TaskManagement::
 *   multicastSessionProgress() is pure too: the lowest percent among the
 *   running clients, 0 when none runs, 100 when every client that can still
 *   finish is complete, failed and canceled left out.
 * - The session page's JS sends "sessionid", never "id". On node=task the
 *   page constructor reads id as a Task id and answers 404 before the sub
 *   runs.
 * - The page is wired: both subs exist as public methods, the grid links to
 *   the page, the old modal is gone, and the page's refresh is a
 *   setInterval that returns early when the page's root element is absent.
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

// ------------------------------------------------------------- progress

// One client task row, as _sessionPayload() hands it to the rule.
$row = function (int $stateID, string $percent = '', int $pct = 0, string $bpm = '') {
    return [
        'stateID' => $stateID,
        'percent' => $percent,
        'pct' => $pct,
        'bpm' => $bpm
    ];
};

// Nobody is running yet: the stream has not started, so 0.
$p = TaskManagement::multicastSessionProgress(
    [$row($queued), $row($checkedIn), $row($complete, '100', 100)]
);
$t->check(
    'none running is 0 percent',
    0 === $p['percent'] && 1 === $p['complete'] && 3 === $p['of']
);
$t->check('no speed when none runs', null === $p['bpm']);

// 40 and 70 running: one stream, so the session is at the slowest, 40.
$p = TaskManagement::multicastSessionProgress(
    [
        $row($progress, '70%', 70, '2.00 GB'),
        $row($progress, '40%', 40, '1.00 GB'),
        $row($queued)
    ]
);
$t->check('mixed running is the lowest percent', 40 === $p['percent']);
$t->check(
    'speed is the running average, with its unit',
    '1.50 GB' === $p['bpm']
);
$t->check('nothing complete yet', 0 === $p['complete'] && 3 === $p['of']);

// The numeric pct is the fallback when the percent text is empty.
$p = TaskManagement::multicastSessionProgress(
    [$row($progress, '', 25), $row($progress, '60%', 60)]
);
$t->check('pct is the fallback for empty text', 25 === $p['percent']);

// All complete is 100.
$p = TaskManagement::multicastSessionProgress(
    [$row($complete, '100%', 100), $row($complete, '100%', 100)]
);
$t->check(
    'all complete is 100 percent',
    100 === $p['percent'] && 2 === $p['complete'] && 2 === $p['of']
);

// Failed and canceled are out of the percent and the total. A failed client
// at 5 percent must not drag the stream down, and with the rest complete the
// session is 100.
$p = TaskManagement::multicastSessionProgress(
    [
        $row($complete, '100%', 100),
        $row($failed, '5%', 5, '999'),
        $row($canceled, '1%', 1)
    ]
);
$t->check(
    'failed and canceled are excluded',
    100 === $p['percent'] && 1 === $p['complete'] && 1 === $p['of']
);
$p = TaskManagement::multicastSessionProgress(
    [$row($progress, '55%', 55), $row($failed, '5%', 5)]
);
$t->check('a failed client does not lower the percent', 55 === $p['percent']);

// No client at all is 0, not 100.
$p = TaskManagement::multicastSessionProgress([]);
$t->check(
    'no clients is 0 of 0 at 0 percent',
    0 === $p['percent'] && 0 === $p['of']
);
$p = TaskManagement::multicastSessionProgress([$row($failed), $row($canceled)]);
$t->check('only failed clients is 0 percent', 0 === $p['percent']);

// ------------------------------------------------------------ source shape

$listSrc = (string)file_get_contents(
    __DIR__ . '/../packages/web/management/js/fog/task/fog.task.list.js'
);
$jsSrc = (string)file_get_contents(
    __DIR__ . '/../packages/web/management/js/fog/task/'
    . 'fog.task.multicastSession.js'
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
    'the page script stops when its root element is absent',
    1 === preg_match(
        "#getElementById\\('multicast-session-root'\\);\s*"
        . 'if \\(!root\\) \\{\s*return;#',
        $jsSrc
    )
);
$t->check(
    'the refresh is a setInterval that checks the root first',
    1 === preg_match(
        "#function load\\(\\) \\{.*?document\\.body\\.contains\\(root\\)"
        . ".*?clearInterval\\(timer\\);\s*return;.*?"
        . 'timer = setInterval\\(load#s',
        $jsSrc
    )
);
$t->check(
    'the refresh keeps sort and search',
    false !== strpos($jsSrc, 'table.clear().rows.add(')
    && false !== strpos($jsSrc, '.draw(false)')
);
$t->check(
    'the grid links to the page by sessionid',
    1 === preg_match(
        '#sub=multicastSession&sessionid=\'\s*\+\s*parseInt\(row\.id#',
        $listSrc
    )
);
$t->check(
    'the grid no longer opens or polls a modal',
    false === strpos($listSrc, 'multicast-clients-modal')
    && false === strpos($listSrc, 'loadSessionClients')
    && false === strpos($listSrc, 'session-clients')
);
$t->check(
    'the modal is gone from the server',
    false === strpos($phpSrc, '_sessionClientsModal')
    && false === strpos($phpSrc, 'multicast-clients-modal')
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
    'the page sub is a public method',
    (new \ReflectionMethod(
        TaskManagement::class,
        'multicastSession'
    ))->isPublic()
);
$t->check(
    'the page reads sessionid, not id',
    1 === preg_match(
        "#function multicastSession\\(\\).*?"
        . "requestParam\\(\\s*'sessionid'#s",
        $phpSrc
    )
);
// Each piece is pinned to the gate that opens directly around it. One loose
// regex across the file could match either gate, so moving the button or the
// modal out of its gate would still pass.
$t->check(
    'the Cancel session button is drawn only for task.task',
    1 === preg_match(
        "#if \\(\\\$canTask\\) \\{\\s*echo '<div class=\"card-footer\">';"
        . "[^}]*?makeButton\\(\\s*'multicast-session-cancel',#s",
        $phpSrc
    )
);
$t->check(
    'the cancel modal is drawn only for task.task',
    1 === preg_match(
        "#if \\(\\\$canTask\\) \\{\\s*echo self::makeModal\\(\\s*"
        . "'multicast-session-cancel-modal'#",
        $phpSrc
    )
);

// The page needs the same permission as Active Multicast Tasks, the grid
// that links to it. Without the SUB_OVERRIDES entry the "multicast" prefix
// maps it to task.task, and a view-only user is refused the page.
$t->check(
    'viewing a session page needs task.view',
    'task.view' === FOG\Auth\Authorization::resolvePagePermission(
        'task',
        'multicastSession',
        false
    )
);
$t->check(
    'a POST to the session page needs task.task',
    'task.task' === FOG\Auth\Authorization::resolvePagePermission(
        'task',
        'multicastSession',
        true
    )
);

$t->finish();
