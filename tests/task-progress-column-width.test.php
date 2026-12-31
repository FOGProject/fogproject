<?php
/**
 * The Progress column of the active tasks has room for its text (#3973).
 *
 * At a window 1500 pixels wide the cell was cut after the bar, so the times
 * and the speed were hidden. fog.task.list.js puts a class on the column, and
 * the compiled fog-default-ui.min.css gives that class a minimum width.
 *
 * This reads the source. In Chromium at 1500 pixels the cell needs 465 pixels
 * for "00:12:34 / 00:05:10 12.34 GiB of 45.67 GiB (7.89 GiB/min)", at 14 pixels
 * a letter and with the bar.
 *
 * Usage: php tests/task-progress-column-width.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web/management/';
$js = file_get_contents($web . 'js/fog/task/fog.task.list.js');
$scss = file_get_contents($web . 'css/fog-default-ui.scss');
$min = file_get_contents($web . 'css/fog-default-ui.min.css');
$fail = 0;
$check = function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail = 1;
    }
};

// The class that buildActive() puts on column 8, and on no other column.
$active = '';
if (preg_match('/function buildActive\(pane\) \{(.*?)\n  \}\n/s', $js, $m)) {
    $active = $m[1];
}
$class = '';
if (preg_match("/className: '([\w-]+)',(?:(?!targets:).)*targets: 8\n/s", $active, $m)) {
    $class = $m[1];
}
$check('' !== $class, 'the Progress column of the active tasks has a class');
$check(
    '' !== $class && 1 === substr_count($js, $class),
    'no other column of the task lists has that class'
);

// Every rule in the compiled css that names the class.
$rule = '/\.' . preg_quote($class, '/') . '\{([^}]*)\}/';
$found = '' === $class ? 0 : preg_match_all($rule, $min, $rules);
$check(1 === $found, 'the compiled css has one rule for the class');
$body = 1 === $found ? $rules[1][0] : '';
$width = preg_match('/(?:^|;)min-width:([\d.]+)rem ?!important(?:;|$)/', $body, $m)
    ? (float)$m[1] * 16
    : 0;
$check(
    $width >= 480,
    "its minimum width holds the bar and the text, got {$width} pixels"
);
$check(
    $width <= 640,
    "and leaves room for the other columns at 1500 pixels, got {$width} pixels"
);
// The columns that a person looks for keep their text (#3987): the host, the
// status and the two times.
foreach (['fog-task-host-col' => 1, 'fog-task-status-col' => 1, 'fog-task-time-col' => 2] as $name => $columns) {
    $check(
        $columns === substr_count($active, "className: '$name'")
        && 1 === preg_match('/\.' . $name . '\{min-width:[\d.]+rem ?!important\}/', $min),
        "$name is on $columns column(s) and has a minimum width"
    );
}
// A cell must not get the space from a second line or from a lost clip.
$check(
    1 === preg_match('/\.fog-task-progress\{display:inline-flex;/', $min),
    'the bar is on one line with the text'
);
$check(
    1 === preg_match('/\.fog-table-clip td\{[^}]*white-space:nowrap/', $min),
    'the text of a cell stays on one line'
);
$check(
    '' !== $class && 1 === substr_count($scss, ".$class {"),
    'the scss has the rule too, so the next build keeps it'
);
exit($fail);
