<?php
/**
 * The Snapin History Duration column shows a duration, never a date (#3744).
 *
 * The `diff` column of the snapintask list is bound to the check-in date and
 * its formatter returns text such as "1 second". displayDates() took that
 * text for a stored date, read it as a time relative to now, and converted
 * it. This runs the real column through the two passes a grid response takes.
 *
 * Usage: php tests/grid-duration-is-not-a-date.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGManagerController;
use FOG\Router\ReadScope;
use FOG\Router\RouteRead;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('grid-duration');
FogTestHarness::fakeDb();

$build = new \ReflectionMethod(RouteRead::class, '_gridColumns');
$build->setAccessible(true);
$tableID = null;
$columns = $build->invokeArgs(
    null,
    [
        new ReadScope(),
        'snapintask',
        ['checkin' => 'stCheckinDate', 'complete' => 'stCompleteDate'],
        &$tableID
    ]
);
// The two date columns and the duration; the rest need related rows.
$columns = array_values(
    array_filter(
        $columns,
        static function ($column) {
            return in_array($column['dt'], ['checkin', 'complete', 'diff'], true);
        }
    )
);

$checkin = '2026-12-24 19:47:38';
$cases = [
    'a run of one second' => ['2026-12-24 19:47:39', '1 second'],
    'a run with a NULL completion date' => [null, ''],
    'a run with a zero completion date' => ['0000-00-00 00:00:00', ''],
];
$fails = [];
foreach ($cases as $name => list($complete, $want)) {
    $data = [['stCheckinDate' => $checkin, 'stCompleteDate' => $complete]];
    $rows = FOGManagerController::displayDates(
        FOGManagerController::dataOutput($columns, $data),
        'snapinTasks',
        $columns
    );
    $row = $rows[0];
    if ($row['diff'] !== $want) {
        $fails[] = "$name: diff is '{$row['diff']}', expected '$want'";
    }
    foreach (['diff__display', 'diff__unadjusted'] as $key) {
        if (isset($row[$key])) {
            $fails[] = "$name: $key is '{$row[$key]}', expected none";
        }
    }
    // A real date beside it still gets its viewer format.
    if (!isset($row['checkin__display'])) {
        $fails[] = "$name: checkin lost its display value";
    }
}

if ($fails) {
    fwrite(STDERR, "FAIL:\n - " . implode("\n - ", $fails) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS: the duration column carries no date\n";
FogTestHarness::verdict(0);
