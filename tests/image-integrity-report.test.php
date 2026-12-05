<?php
/**
 * The Image Integrity report's gate (#2429).
 *
 * The rows are the image Integrity tab's, gated on image.view. A report not
 * listed in REPORT_NODES inherits `report`, so a report.view grant would
 * read them through a different screen, and nothing would look wrong. This
 * pins that the report resolves to the `image` node.
 *
 * The rest is checked elsewhere: the title, the JS case, the columns and
 * their escaping by report-titles.test.php and report-tables-wired.test.php
 * (both walk every file in src/Reports), and the rows (scope, cap, repair
 * attempts) by image-integrity-db.test.php.
 *
 * PHP version 7.4+
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('image-integrity-report');
FogTestHarness::fakeDb();
$t = new FogChecks();

$file = dirname(__DIR__) . '/packages/web/src/Reports/Image_Integrity.php';
// The class and the REPORT_NODES key come from the file name, as the menu
// derives them.
$class = 'FOG\\Reports\\' . basename($file, '.php');
$slug = strtolower(basename($file, '.php'));

$t->check(
    'the report class loads and is a report',
    class_exists($class)
    && is_subclass_of($class, 'FOG\Pages\ReportManagement')
);
$nodes = (array)constant('FOG\Auth\Authorization::REPORT_NODES');
$t->check(
    'listed in REPORT_NODES as `image` (image.view), not inheriting `report`',
    'image' === ($nodes[$slug] ?? null)
);
// The gate itself, run: the page (GET file), the grid (POST getList) and the
// CSV (POST exportAll), each with the report named in `f`, as the sidebar
// shape carries it (the CLI has no query string for filter_input()).
$f = base64_encode('image integrity');
foreach (
    [['file', false], ['getList', true], ['exportAll', true]] as [$sub, $isPost]
) {
    $got = \FOG\Auth\Authorization::resolvePagePermission(
        'report',
        $sub . '&f=' . $f,
        $isPost
    );
    $t->check(
        "the gate for $sub requires image.view (got " . var_export($got, true) . ')',
        'image.view' === $got
    );
}
// A real request sends a bare sub (`getList`) with `f` in the query string.
// That path also consults the override maps by the bare sub, which the
// sidebar shape above never matches. So no override may claim these subs,
// or the real gate would differ from the one run above.
// Read at run time (reflection): the check guards a future edit to the maps.
$auth = new \ReflectionClass('FOG\Auth\Authorization');
$imageOverrides = array_keys((array)($auth->getConstant('SUB_OVERRIDES')['image'] ?? []));
$globalOverrides = array_keys((array)$auth->getConstant('GLOBAL_SUB_OVERRIDES'));
foreach (['file', 'getlist', 'exportall'] as $sub) {
    $t->check(
        "no override claims the bare sub $sub, for image or globally",
        !in_array($sub, $imageOverrides, true)
            && !in_array($sub, $globalOverrides, true)
    );
}

$t->finish();
