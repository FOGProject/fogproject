<?php
/**
 * The row count of a table wraps instead of running out of its card (#4081).
 *
 * The vendored datatables.min.css sets white-space: nowrap on the row count,
 * so on a phone "Showing 1 to 25 of 86 entries" was wider than its card.
 * fog-default-ui.scss sets it back on the same selector. The specificity is
 * equal, so the order of the two files decides, and that is checked too.
 *
 * The compiled stylesheet is checked as well as the source: nothing builds one
 * from the other, and the browser loads the compiled one.
 *
 * Usage: php tests/table-info-wraps.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('table-info-wraps');

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$scss = (string)file_get_contents($web . '/management/css/fog-default-ui.scss');
$min = (string)file_get_contents($web . '/management/css/fog-default-ui.min.css');
$page = (string)file_get_contents($web . '/src/Base/Page.php');

// At the start of a line, so not inside the dark theme block.
$t->check(
    'the SCSS lets the row count wrap, at the top level',
    1 === preg_match(
        '#^div\.dt-container div\.dt-info \{\s*white-space: normal;\s*\}#m',
        $scss
    )
);
$t->check(
    'the minified stylesheet lets the row count wrap',
    false !== strpos(
        $min,
        '}div.dt-container div.dt-info{white-space:normal}'
    )
);

$vendored = strpos($page, "'css/datatables.min.css'");
$own = strpos($page, "'css/fog-default-ui.min.css'");
$t->check(
    'fog-default-ui.min.css loads after datatables.min.css',
    false !== $vendored && false !== $own && $own > $vendored
);

$t->finish();
