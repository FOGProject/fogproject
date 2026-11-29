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

$js = (string) file_get_contents(
    dirname(__DIR__)
    . '/packages/web/management/js/fog/regprofile/fog.regprofile.list.js'
);
$failures = [];
foreach (['slug', 'mask'] as $field) {
    if (false === strpos($js, "\$.escapedColumn('$field')")) {
        $failures[] = "the $field column is not an \$.escapedColumn()";
    }
    if (preg_match('/\{\s*data:\s*[\'"]' . $field . '[\'"]\s*\}/', $js)) {
        $failures[] = "the $field column is a bare {data: '$field'}";
    }
}
// Any other bare column must be one of the two known-safe ones.
preg_match_all('/\{\s*data:\s*[\'"](\w+)[\'"]\s*\}/', $js, $m);
foreach ($m[1] as $field) {
    if (!in_array($field, ['mainlink', 'enabled'], true)) {
        $failures[] = "the $field column is bare and not known to be safe";
    }
}
if ($failures) {
    echo "FAIL:\n  " . implode("\n  ", $failures) . "\n";
    exit(1);
}
echo "ok  the profile grid escapes slug and mask\n";
exit(0);
