<?php
/**
 * The registration profile grid escapes the text an administrator typed (#2201).
 *
 * DataTables writes cell data as HTML. A profile's slug and hostname mask are
 * free text, so a bare `{data: 'slug'}` column is stored XSS. They must use
 * $.escapedColumn() (fog.common.js). `mainlink` is markup that the server
 * escapes itself, and `enabled` is a number a render turns into a badge, so
 * those two keep a bare column.
 *
 * Usage: php tests/regprofile-grid-escaping.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('regprofile-grid-escaping');

$t = new FogChecks();

$js = (string) file_get_contents(
    dirname(__DIR__)
    . '/packages/web/management/js/fog/regprofile/fog.regprofile.list.js'
);

$t->check('the list script was read', '' !== $js);

foreach (['slug', 'mask'] as $field) {
    $t->check(
        "the $field column is an \$.escapedColumn()",
        false !== strpos($js, "\$.escapedColumn('$field')")
    );
    $t->check(
        "the $field column is not a bare {data: '$field'}",
        !preg_match('/\{\s*data:\s*[\'"]' . $field . '[\'"]\s*\}/', $js)
    );
}

// Any other bare column must be one of the two known-safe ones.
preg_match_all('/\{\s*data:\s*[\'"](\w+)[\'"]\s*\}/', $js, $m);
$unsafe = array_diff($m[1], ['mainlink', 'enabled']);
$t->check(
    'every other bare column is a known-safe one',
    [] === $unsafe
);

$t->finish();
