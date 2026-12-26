<?php
/**
 * The Name column of the Storage Sync lists has room for a name of 30
 * characters.
 *
 * fog.syncpath.list.js puts a class on the column, and the compiled
 * fog-default-ui.min.css gives that class a minimum width.
 *
 * Usage: php tests/syncpath-name-column-width.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web/management/';
$js = (string)file_get_contents($web . 'js/fog/syncpath/fog.syncpath.list.js');
$scss = (string)file_get_contents($web . 'css/fog-default-ui.scss');
$min = (string)file_get_contents($web . 'css/fog-default-ui.min.css');
$fail = 0;
$check = function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail = 1;
    }
};

$class = 'fog-syncpath-name-col';
$check(
    2 === preg_match_all("/className: '$class', responsivePriority: -1, targets: 0\\}/", $js),
    'the Name column of the sync items, and of the snapins and images, has the class'
);
$check(2 === substr_count($js, $class), 'no other column has it');
$found = preg_match_all('/\.' . $class . '\{([^}]*)\}/', $min, $rules);
$check(1 === $found, 'the compiled css has one rule for the class');
$width = 1 === $found && preg_match('/(?:^|;)min-width:([\d.]+)rem ?!important(?:;|$)/', $rules[1][0], $m)
    ? (float)$m[1] * 16
    : 0;
$check($width >= 256, "its minimum width holds 30 characters, got {$width} pixels");
$check($width <= 320, "and leaves room for the other columns at 1280 pixels, got {$width} pixels");
// Without it the column grows, and the Images list hides its last column.
$check(
    1 === $found && 1 === preg_match('/(?:^|;)width:' . preg_quote((string)($width / 16), '/') . 'rem(?:;|$)/', $rules[1][0]),
    'its width is the minimum width'
);
$check(
    1 === substr_count($scss, ".$class {"),
    'the scss has the rule too, so the next build keeps it'
);
exit($fail);
