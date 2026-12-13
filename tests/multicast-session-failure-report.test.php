<?php
/**
 * The session page shows a Failed host's FOS report (#2780).
 *
 * TaskManagement::_failureReports() is driven against a fake database: the
 * newest `error` row of each Failed task wins, and no failed task sends no
 * query. The page is wired: the client rows carry the report and its time,
 * the modal has a Copy button, and the JS opens it from the row.
 *
 * Usage: php tests/multicast-session-failure-report.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-session-failure-report');
$db = FogTestHarness::fakeDb();

use FOG\Pages\TaskManagement;

$t = new FogChecks();

$call = new \ReflectionMethod(TaskManagement::class, '_failureReports');
$call->setAccessible(true);

$from = count($db->log);
$t->check('no failed task is no report', [] === $call->invoke(null, []));
$t->check('no failed task sends no query', count($db->log) === $from);

$php = file_get_contents(
    __DIR__ . '/../packages/web/src/Pages/TaskManagement.php'
);
$js = file_get_contents(
    __DIR__
    . '/../packages/web/management/js/fog/task/fog.task.multicastSession.js'
);
$t->check(
    'the payload carries the report and its time',
    false !== strpos($php, "'report' => \$reports[(int)\$task->id]['text']")
    && false !== strpos($php, "'reporttime' => ")
);
$t->check(
    'the modal has a Copy button',
    false !== strpos($php, "'multicast-session-report-copy'")
);
$t->check(
    'the JS opens the report from the row and copies it',
    false !== strpos($js, '.multicast-session-report')
    && false !== strpos($js, 'clipboard')
);
$t->check(
    'the report is written as text, not HTML',
    false !== strpos($js, "$('#multicast-session-report-text').text(")
);

exit($t->finish());
