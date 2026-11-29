<?php
/**
 * Every association tab sorts by its Associated column first (#2213).
 *
 * The column used to be only the default sort. A click on any other heading
 * replaced the whole order, associated and dissociated rows mixed, and a row
 * just removed stayed where it was with its box unticked. So it read as
 * "Remove selected did nothing".
 *
 * Four things make the pin work, and each one alone is not enough:
 *
 * - orderFixed.pre puts the column ahead of whatever the user sorts by.
 * - The column is not orderable to DataTables, or a click on its heading
 *   adds a second, dead copy of it to the user's order.
 * - Not orderable makes the request say orderable=false, and
 *   FOGManagerController::order() drops every such column from ORDER BY.
 *   preXhr puts it back, or the server ignores the pin entirely.
 * - The heading click that flips the direction is bound at init.dt. Before
 *   init, table().container() is null on a server-side grid, and a handler
 *   delegated off it binds to nothing, with no error.
 *
 * Usage: php tests/association-sort-is-pinned.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$js = file_get_contents(
    $root . '/packages/web/management/js/fog/fog.common.js'
);

// Sliced to the function itself, which ends at the first top-level `};`, so
// a match elsewhere in the file cannot pass for it.
$start = strpos($js, '$.registerAssociationTab = function(opts) {');
$end = false === $start ? false : strpos($js, "\n};\n", $start);
$fails = [];
if (false === $start || false === $end) {
    echo "FAIL: \$.registerAssociationTab not found\n";
    exit(1);
}
$fn = substr($js, $start, $end - $start);

if (!preg_match('#orderFixed: \{pre: \[\[assocIdx, assocDir\]\]\}#', $fn)) {
    $fails[] = 'the association column is not the fixed first sort key';
}
if (!preg_match(
    '#columnDefs\.concat\(\[\{orderable: false, targets: assocIdx\}\]\)#',
    $fn
)) {
    $fails[] = 'the association column is orderable to DataTables, so a '
        . 'click on its heading adds a dead second copy to the order';
}
if (!preg_match(
    "#on\\('preXhr\\.dt'.*?data\\.columns\\[i\\]\\.data === 'association'"
    . ".*?data\\.columns\\[i\\]\\.orderable = true#s",
    $fn
)) {
    $fails[] = 'the request does not mark the association column orderable, '
        . 'so FOGManagerController::order() drops it from ORDER BY';
}
// Anywhere inside an init.dt handler, but not past that handler's own `});`.
if (!preg_match(
    "#on\\('init\\.dt', function\\(\\) \\{(?:(?!\\n  \\}\\);).)*?"
    . "\\$\\(table\\.table\\(\\)\\.container\\(\\)\\)\\s*"
    . "\\.off\\('\\.fogassoc'\\)\\s*"
    . "\\.on\\('click\\.fogassoc keydown\\.fogassoc', 'thead th', "
    . "assocHeaderClick\\)#s",
    $fn
)) {
    $fails[] = 'the heading click is not bound at init.dt, so it binds to '
        . 'a container that does not exist yet and never fires';
}

if ($fails) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    exit(1);
}
echo "PASS: the association column is pinned as the first sort key\n";
exit(0);
