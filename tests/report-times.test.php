<?php
/**
 * The times of the reports are in the zone and the format of the person
 * (#4401).
 *
 * A report that sends the stored string shows UTC, or the old zone of the
 * server, with no sign of it. Each date field carries the machine string in
 * the zone of the person, and `<field>__display` carries the text that the
 * grid paints over it.
 *
 * The type of the column decides the conversion. A TIMESTAMP is UTC at any
 * age. A DATETIME from before the move to UTC is in the old zone of the
 * server. The stored value here is from before the move, and the old zone is
 * not UTC, so a report with the wrong type gives another time.
 *
 * Disk Health is in disk-health-current.test.php, and Imaging is in
 * imaging-report.test.php.
 *
 * Usage: php tests/report-times.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('report-times');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

FogTestHarness::setStatic(
    'FOGBase',
    '_displayTimeZone',
    new \DateTimeZone('America/Chicago')
);
FogTestHarness::setStatic('FOGBase', '_displayTimeFormat', 'mdy12');
FogTestHarness::setStatic('FOG\Base\StorageEpoch', '_row', [
    'seBoundary' => '2026-06-01 00:00:00',
    'seZone' => 'Asia/Tokyo',
    'seDbZone' => 'SYSTEM',
    'seSchema' => '1'
]);

const STORED = '2026-03-01 09:00:00';
const TIMESTAMP = ['2026-03-01 03:00:00', '03/01/2026 3:00:00 AM CST'];
const DATETIME = ['2026-02-28 18:00:00', '02/28/2026 6:00:00 PM CST'];
const NONE = ['', ''];
const NEVER = ['Never', ''];

/**
 * The rows a report gives for the rows its own query finds.
 *
 * @param object $db     the fake connection
 * @param string $report the report class
 * @param string $needle text that only the query of the report has
 * @param array  $rows   the rows the query finds
 *
 * @return array
 */
function reportRowsOf($db, $report, $needle, array $rows)
{
    $db->responder = function ($sql) use ($needle, $rows) {
        return false === strpos($sql, $needle) ? null : $rows;
    };
    $class = 'FOG\\Reports\\' . $report;
    $method = new \ReflectionMethod($class, 'reportRows');
    $method->setAccessible(true);

    return $method->invoke(new $class())['data'];
}

/**
 * Checks one field and its `__display` key.
 *
 * @param FogChecks $t     the checks
 * @param string    $label the report and the case
 * @param array     $row   the row of the report
 * @param string    $field the field
 * @param array     $want  the machine value and the text
 *
 * @return void
 */
function checkTimes($t, $label, array $row, $field, array $want)
{
    $got = [$row[$field] ?? null, $row[$field . '__display'] ?? null];
    $t->check("$label, $field: " . json_encode($got), $want === $got);
}

/*
 * 1. One case for each field. Then the same row with no date, in the three
 *    spellings that a database can hold.
 *
 * report => [text of its query, the other columns the report reads,
 *            field => [column of the row, the times, the times for no date]]
 */
$reports = [
    'Snapin_Report' => ['AS `completed`', [], [
        'completed' => ['completed', DATETIME, NONE]
    ]],
    'Fleet_Report' => ['AS `lastCheckin`', ['ageDays' => null], [
        'lastDeploy' => ['lastDeploy', DATETIME, NEVER],
        'lastCheckin' => ['lastCheckin', DATETIME, NEVER],
        'created' => ['created', TIMESTAMP, NONE]
    ]],
    'Storage_Report' => ['AS `lastDeploy`', [], [
        'created' => ['created', TIMESTAMP, NONE],
        'lastDeploy' => ['lastDeploy', DATETIME, NEVER]
    ]],
    'Audit_Report' => ['AS `at`', [], [
        'at' => ['at', DATETIME, NONE]
    ]],
    'Software_Report' => [
        'AS `checked`',
        ['hostID' => '1', 'softwareID' => '1', 'state' => 'present'],
        ['checked' => ['checked', DATETIME, NONE]]
    ],
    'User_Sessions' => ['`husStartedAt`', [], [
        'startedAt' => ['husStartedAt', DATETIME, NONE]
    ]],
    'Directory_Membership' => ['`hdObservedAt`', [], [
        'observedAt' => ['hdObservedAt', DATETIME, NONE],
        'checkin' => ['hostAgentCheckin', DATETIME, NONE]
    ]],
    'Printer_Deployment' => ['`hspObservedAt`', ['hostID' => '1'], [
        'observedAt' => ['hspObservedAt', DATETIME, NONE]
    ]],
    'Client_Authentication' => ['`hostAuthFailSince`', ['hostID' => '1'], [
        'since' => ['hostAuthFailSince', DATETIME, NONE],
        'checkin' => ['hostLastCheckin', DATETIME, NONE]
    ]]
];
foreach ($reports as $report => [$needle, $other, $fields]) {
    $columns = array_column($fields, 0);
    $rows = [];
    foreach ([STORED, null, '', '0000-00-00 00:00:00'] as $value) {
        $rows[] = $other + array_fill_keys($columns, $value);
    }
    $out = reportRowsOf($db, $report, $needle, $rows);
    if (!$t->check("$report gives each row", 4 === count($out))) {
        continue;
    }
    foreach ($fields as $field => [, $dated, $undated]) {
        checkTimes($t, $report, $out[0], $field, $dated);
        checkTimes($t, "$report, NULL", $out[1], $field, $undated);
        checkTimes($t, "$report, empty", $out[2], $field, $undated);
        checkTimes($t, "$report, zero date", $out[3], $field, $undated);
    }
}

/*
 * 2. Run History. The source decides the type of the start, and each finish
 *    is a DATETIME. Two sources have no finish.
 */
$sources = [
    'task' => [TIMESTAMP, NONE],
    'snapinjob' => [TIMESTAMP, NONE],
    'snapintask' => [TIMESTAMP, DATETIME],
    'multicastsession' => [DATETIME, DATETIME],
    'filedeletequeue' => [DATETIME, DATETIME]
];
$rows = [];
foreach ($sources as $source => [, $ended]) {
    $rows[] = [
        'source' => $source,
        'subjectID' => '0',
        'startedAt' => STORED,
        'endedAt' => NONE === $ended ? null : STORED,
        'state' => '0',
        'label' => ''
    ];
}
$out = reportRowsOf($db, 'Run_History', 'UNION ALL', $rows);
$t->check('Run_History gives each row', 5 === count($out));
foreach (array_keys($sources) as $i => $source) {
    [$started, $ended] = $sources[$source];
    checkTimes($t, "Run_History, $source", $out[$i] ?? [], 'startedAt', $started);
    checkTimes($t, "Run_History, $source", $out[$i] ?? [], 'endedAt', $ended);
}

/*
 * 3. The Duration of a session reads the stored value, not the converted one.
 */
$out = reportRowsOf($db, 'User_Sessions', '`husStartedAt`', [
    ['husStartedAt' => gmdate('Y-m-d H:i:s', time() - 3600)]
]);
$t->check(
    'a session that started one hour ago has the Duration 1h 0m: '
    . json_encode($out[0]['duration'] ?? null),
    '1h 0m' === ($out[0]['duration'] ?? null)
);

$t->finish();
