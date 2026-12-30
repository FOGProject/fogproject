<?php
/**
 * The Imaging Report is wired to ImagingStats, to the panel helpers, and to
 * the right gate.
 *
 * ADR 0030's first report. Everything this pins fails SILENTLY:
 *
 *   - a report is discovered by FILENAME. lib/reports/*.report.php becomes a
 *     menu entry with underscores turned into spaces, so the file name, the
 *     class name, the `f` parameter the JS switches on and the REPORT_NODES
 *     key all have to agree. Any one out of step gives a menu entry that
 *     opens an empty page, with no error anywhere.
 *   - the column keys getList() emits must match the ones the DataTables
 *     definition asks for. A mismatch renders blank cells, not an error.
 *   - the permission. Reports share the `report` node by default, which is
 *     the defect ADR 0023 opens with; this one reads taskLog and must
 *     resolve to `task`. Getting it wrong widens access silently.
 *   - the counting rules stay in ImagingStats. A page that grows its own
 *     `taskLog` query gets a chart that disagrees with the grid under it,
 *     and both look plausible.
 *   - the embedded chart payload is a JSON block the browser does not
 *     execute. An image named `</script><script>…` would otherwise close it.
 *
 * Usage: php tests/imaging-report.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/report-wiring.php';

FogTestHarness::boot('imaging-report');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

/*
 * The names, columns, gate, label and window wiring are what every report
 * built on ADR 0030's helpers shares, so they are checked in one place --
 * see tests/lib/report-wiring.php. Everything below is this report's own.
 */
$code = FogReportWiring::check(
    $t,
    $web,
    'imaging_report',
    'Imaging_Report',
    'task',
    'imaging-table'
);
FogReportWiring::checkSql($t, 'FOG\Audit\ImagingStats');
FogReportWiring::checkGraphs($t, $db, 'Imaging_Report', ['FOG\Audit\ImagingStats', 'runs']);
FogReportWiring::checkTiles($t, 'Imaging_Report');

/*
 * 4. The counting rules did not come back here.
 *
 * ImagingStats exists because `taskLog` records one row per state
 * TRANSITION, so counting it needs three rules that are wrong in three
 * different quiet ways if restated. A page holding its own query would give
 * a grid that disagrees with the chart above it (ADR 0030 decision 3).
 */
$t->check(
    'the page has no taskLog query of its own',
    false === strpos($code, '`taskLog`')
);
foreach (['totals(', 'runsPerDay(', 'runsByImage(', 'runs('] as $call) {
    $t->check(
        "it reads ImagingStats::$call)",
        false !== strpos($code, 'ImagingStats::' . $call)
    );
}

/*
 * 5. The window, and this report's own default.
 *
 * A month rather than Run History's day, because a trend needs enough days
 * to be a trend. The default is the report's; the parsing is shared.
 */
$t->check(
    'this report defaults to a month',
    '-30 days' === constant('FOG\Reports\Imaging_Report::DEFAULT_WINDOW')
);

/*
 * 6. `Finished` is only a finish.
 *
 * The fold's `ended` is MAX(createTime) over the run's rows, which is a
 * finish time only once the run has finished. For one still in progress it
 * is the last transition, and printing that under "Finished" says a deploy
 * completed while it is still copying. ADR 0022 decision 2: state is
 * authoritative for WHAT, timestamps for WHEN.
 */
$t->check(
    'the finish time is gated on a terminal state',
    1 === preg_match(
        "/\\\$ended\s*=\s*in_array\(\s*\\\$stateID,\s*\\\$terminal,\s*true\s*\)/",
        $code
    )
);
// The terminal set is TaskState's one list, so a new finished state is added
// there and not here.
$t->check(
    'and the terminal set is TaskState::getTerminalStates()',
    false !== strpos($code, '$terminal = TaskState::getTerminalStates();')
);
$stateSrc = (string)file_get_contents($web . '/src/Items/TaskState.php');
preg_match('/function getTerminalStates\(\).*?\n    }/s', $stateSrc, $term);
foreach ([
    'getCompleteState',
    'getCancelledState',
    'getFailedState',
    'getNoReportState'
] as $st) {
    $t->check(
        "and `$st` counts as terminal",
        false !== strpos($term[0] ?? '', 'self::' . $st . '()')
    );
}

/*
 * 6b. An unregistered host names itself by its MAC.
 *
 * A deploy to an unregistered host is logged with no host id and no host
 * name, only the MAC it booted with. An empty Host cell reads as a defect, so
 * the cell carries the MAC instead -- in the existing column, because a new
 * one would change the grid's column contract. Behavioral: canned run rows go
 * through the real reportRows().
 */
$db->responder = function ($sql) {
    if (false === strpos($sql, 'taskLog')) {
        return null;
    }
    return [
        // A host-less task that completed (forum 18086): a real task id, no
        // host, the MAC it booted with.
        ['taskID' => '9', 'hostID' => '0', 'hostName' => '',
         'mac' => 'aa:bb:cc:dd:ee:ff', 'imageName' => 'win11',
         'taskTypeName' => 'Deploy', 'stateID' => '4',
         'started' => '2026-03-01 09:00:00',
         'ended' => '2026-03-01 09:30:00', 'createdBy' => 'menu'],
        ['taskID' => '7', 'hostID' => '3', 'hostName' => 'lab-pc',
         'mac' => '', 'imageName' => 'win11',
         'taskTypeName' => 'Deploy', 'stateID' => '0',
         'started' => '2026-03-02 09:00:00', 'createdBy' => 'fog'],
        // A named host keeps its name even when a MAC is present.
        ['taskID' => '8', 'hostID' => '4', 'hostName' => 'lab-pc2',
         'mac' => '11:22:33:44:55:66', 'imageName' => 'win11',
         'taskTypeName' => 'Deploy', 'stateID' => '0',
         'started' => '2026-03-03 09:00:00', 'createdBy' => 'fog'],
    ];
};
$report = (new \ReflectionClass('FOG\Reports\Imaging_Report'))
    ->newInstanceWithoutConstructor();
$reportRows = new \ReflectionMethod('FOG\Reports\Imaging_Report', 'reportRows');
$reportRows->setAccessible(true);
$served = $reportRows->invoke($report)['data'];
$t->check(
    'an unregistered run shows its MAC in the Host cell',
    'aa:bb:cc:dd:ee:ff (unregistered)' === ($served[0]['hostName'] ?? null)
);
$t->check(
    'a run with a host name keeps it',
    'lab-pc' === ($served[1]['hostName'] ?? null)
);
$t->check(
    'a host name wins over a MAC',
    'lab-pc2' === ($served[2]['hostName'] ?? null)
);
// A host-less run is a real task with real states, so it is not relabeled:
// a Complete one has a finish time like any other.
$t->check(
    'a completed host-less run shows its finish time',
    '2026-03-01 09:30:00' === ($served[0]['ended'] ?? null)
);
$t->check(
    'no run is relabeled "Started (unregistered)"',
    false === strpos(json_encode($served), 'Started (unregistered)')
);

/*
 * 6c. The times are in the zone and the format of the person.
 *
 * `taskLog.createTime` is UTC. The value stays a sortable string, and the
 * grid paints `<key>__display` over it.
 */
FogTestHarness::setStatic(
    'FOGBase',
    '_displayTimeZone',
    new \DateTimeZone('America/Chicago')
);
FogTestHarness::setStatic('FOGBase', '_displayTimeFormat', 'mdy12');
// An install that moved to UTC after these runs. A TIMESTAMP is UTC at any
// age, so the zone of the time before the move must not change it.
FogTestHarness::setStatic('FOG\Base\StorageEpoch', '_row', [
    'seBoundary' => '2026-06-01 00:00:00',
    'seZone' => 'Asia/Tokyo',
    'seDbZone' => 'SYSTEM',
    'seSchema' => '1'
]);
$canned = $db->responder;
$db->responder = function ($sql) use ($canned) {
    $rows = $canned($sql);
    if (null !== $rows) {
        // A run in progress: its last transition is not a finish.
        $rows[1]['ended'] = '2026-03-02 09:10:00';
    }
    return $rows;
};
$zoned = $reportRows->invoke($report)['data'];
$times = function (array $row) {
    return [
        $row['started'] ?? null,
        $row['started__display'] ?? null,
        $row['ended'] ?? null,
        $row['ended__display'] ?? null
    ];
};
$want = [
    '2026-03-01 03:00:00',
    '03/01/2026 3:00:00 AM CST',
    '2026-03-01 03:30:00',
    '03/01/2026 3:30:00 AM CST'
];
$t->check(
    'a finished run shows its times in the zone and format of the person: '
    . json_encode($times($zoned[0])),
    $want === $times($zoned[0])
);
$want = ['2026-03-02 03:00:00', '03/02/2026 3:00:00 AM CST', '', ''];
$t->check(
    'an unfinished run has no finish time: ' . json_encode($times($zoned[1])),
    $want === $times($zoned[1])
);

/*
 * 7. The chart payload is embedded, and cannot become script.
 *
 * Behavioral, not a grep: the helper is called with an image name that would
 * close the JSON block if it were written raw, and the rendered panel is
 * searched for the escape. json_encode's JSON_HEX_TAG is what stops it, and
 * an assertion on the flag alone would pass if the block stopped being a
 * script element in the first place.
 */
$panel = \FOG\Base\FOGPage::renderChartPanel(
    'test-panel',
    'Title',
    [
        'type' => 'doughnut',
        'labels' => ['</script><script>alert(1)</script>'],
        'series' => [['label' => 'Runs', 'data' => [1]]]
    ]
);
$t->check(
    'the panel carries its own data block',
    false !== strpos($panel, 'id="test-panel-data"')
);
$t->check(
    'a hostile label cannot close the data block',
    1 === substr_count($panel, '</script>')
);
$t->check(
    'and reaches the browser with no raw angle bracket in the payload',
    false === strpos(
        substr($panel, strpos($panel, '-data">')),
        '<script>'
    )
);
$t->check(
    'the payload is still readable JSON',
    is_array(
        json_decode(
            substr(
                $panel,
                strpos($panel, '-data">') + 7,
                strpos($panel, '</script>') - strpos($panel, '-data">') - 7
            ),
            true
        )
    )
);
$t->check(
    'the chart is drawn from that block rather than fetched',
    false === strpos($code, 'sub=panels')
    && false !== strpos(
        file_get_contents(
            $web . '/management/js/fog/report/fog.report.panels.js'
        ),
        "document.getElementById(id + '-data')"
    )
);

/*
 * 8. Chart.js is actually on the page, and before the file that uses it.
 *
 * A missing library here is a silent blank panel: fog.report.panels.js
 * returns early when `Chart` is undefined, exactly so a report with no
 * chart is not a console error -- which also means a broken load looks
 * identical to a report with nothing to draw.
 */
$pagesrc = file_get_contents($web . '/src/Base/Page.php');
$chartAt = strpos($pagesrc, "'js/Chart/chart.umd.min.js'", strpos($pagesrc, "'report' === \$node"));
$panelAt = strpos($pagesrc, "'js/fog/report/fog.report.panels.js'");
$t->check(
    'the report node loads Chart.js',
    false !== $chartAt
);
$t->check(
    'and the panel renderer after it',
    false !== $panelAt && $chartAt < $panelAt
);

$t->finish();
