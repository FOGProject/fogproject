<?php
/**
 * The date form of a report shows the dates in the zone of the viewer.
 *
 * ReportWindow reads the two dates in that zone. The form printed them in the
 * zone of the server, so each click on Show moved the range by the difference.
 *
 * Usage: php tests/report-window-keeps-its-dates.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('report-window-keeps-its-dates');
FogTestHarness::fakeDb();

use FOG\Pages\ReportManagement;

$t = new FogChecks();
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');

/**
 * The dates that the form holds.
 *
 * @param string $start stored start
 * @param string $end   stored end
 *
 * @return string[]
 */
function formDates($start, $end)
{
    preg_match_all(
        '/type="datetime-local"[^>]* value="([^"]*)"/',
        ReportManagement::renderReportWindow('x', $start, $end),
        $m
    );

    return $m[1];
}

$stored = ['2026-07-01 00:30:00', '2026-12-10 23:15:05'];
foreach ([
    'America/Chicago' => ['2026-07-01T00:30:00', '2026-12-10T23:15:05'],
    'Europe/Berlin' => ['2026-07-01T07:30:00', '2026-12-11T06:15:05']
] as $zone => $want) {
    FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone($zone));
    $shown = formDates($stored[0], $stored[1]);
    $t->check("$zone: the form shows the dates of the viewer", $want === $shown);
    $back = [];
    foreach ($shown as $value) {
        $back[] = ReportManagement::viewerDate($value)->format('Y-m-d H:i:s');
    }
    $t->check("$zone: Show reads the same dates back", $stored === $back);
}

$t->finish();
