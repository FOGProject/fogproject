<?php
/**
 * In a ticked row of a table, code and gray text take the color of the row.
 *
 * A ticked row is blue. Code is pink and .text-muted is gray, so the name of a
 * boot file could not be read just before its delete (#4206).
 *
 * Run: php tests/ticked-row-text-is-readable.test.php
 *
 * Exits non-zero on failure.
 */
$css = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/management/css/fog-default-ui.min.css'
);
$row = 'table.dataTable>tbody>tr.selected>td ';
if (false === strpos($css, $row . 'code,' . $row . '.text-muted{color:inherit !important}')) {
    echo "FAIL: the built stylesheet does not color code and .text-muted in a ticked row\n";
    exit(1);
}
echo "ok  1 check passed\n";
