<?php
/**
 * The active-task progress cell must be blank when there is no transfer data.
 *
 * THE FAILURE. The Active Tasks grid's column 8 render (fog.task.list.js)
 * always builds "timeElapsed / timeRemaining dataCopied of dataTotal
 * (bpm/min)" plus a progress bar, whatever the task's state. A queued task,
 * a snapin task, or any other non-imaging task never populates those
 * transfer fields, so the cell renders literally "/ of (/min)" with an
 * empty bar instead of nothing. Reported via the forum, screenshotted on
 * two queued "All Snapins" tasks.
 *
 * THE FIX is a guard at the top of the render: when row.dataTotal is
 * empty/falsy there is no transfer size to describe. The cell may show the
 * server's health warning, or an empty string when there is no warning.
 *
 * The times, the size and the speed are columns of their own since #4665, and
 * each one has the same guard.
 *
 * Usage: php tests/task-progress-cell-empty-without-data.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$failures = [];
$checks = 0;

function check($what, $ok, &$failures, &$checks)
{
    $checks++;
    if (!$ok) {
        $failures[] = $what;
    }
}

$list = (string) file_get_contents(
    $root . '/packages/web/management/js/fog/task/fog.task.list.js'
);

$active = substr($list, (int) strpos($list, 'function buildActive(pane)'));
// Progress, Elapsed / Left, Copied and Speed. The guard must come before the
// text is built.
foreach ([8 => 'taskProgressBar(', 9 => 'row.timeElapsed', 10 => "' of '", 11 => "'/min'"] as $column => $text) {
    $end = strpos($active, "targets: $column\n");
    $render = substr($active, 0, (int) $end);
    $render = substr($render, (int) strrpos($render, 'render: '));
    $guard = strpos($render, 'row.dataTotal');
    $built = strpos($render, $text);
    check("column $column builds its text", false !== $built, $failures, $checks);
    check(
        "column $column is empty when the task has no transfer data",
        false !== $guard && $guard < $built && false !== strpos($render, "''"),
        $failures,
        $checks
    );
}
check(
    'without transfer data the Progress cell shows only the health warning',
    (bool) preg_match(
        "/var warning = row\.healthWarning\s*\?.*?: '';\s*if\s*\(\s*!row\.dataTotal\s*\)\s*\{\s*return warning;\s*\}/s",
        $active
    ),
    $failures,
    $checks
);

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}

echo "ok  $checks checks passed\n";
exit(0);
