<?php
/**
 * The Performance Report compares a computer with the median of its model.
 *
 * The wiring every ADR 0030 report shares is in tests/lib/report-wiring.php.
 * What is here is the calculation of PerformanceStats::compare() on fixed
 * rows: the median, the percentages, the limits, the ratio and the format.
 *
 * Usage: php tests/performance-report.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/report-wiring.php';

FogTestHarness::boot('performance-report');
FogTestHarness::fakeDb();

use FOG\Audit\PerformanceStats;

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$code = FogReportWiring::check(
    $t,
    $web,
    'performance_report',
    'Performance_Report',
    'host',
    'performancereport-table',
    ['raw' => ['hostLink']]
);
FogReportWiring::checkSql($t, 'FOG\Audit\PerformanceStats');
FogReportWiring::checkTiles(
    $t,
    'Performance_Report',
    [
        'computers' => ['performance-report-computers', false],
        'models' => ['performance-report-models', false],
        'slow' => ['performance-report-computers', true]
    ]
);

$t->check(
    'the report covers a year by default',
    '-365 days' === (new \ReflectionClass('FOG\Reports\Performance_Report'))->getConstant('DEFAULT_WINDOW')
);
$t->check(
    'the heading says that the network rate is the one on the wire',
    false !== strpos($code, "_('Network (on the wire)')")
);
foreach (['_runsSql', '_anySql'] as $builder) {
    $t->check(
        "$builder is limited",
        1 === preg_match(
            '/LIMIT \d+\s*$/',
            FogTestHarness::callStatic('FOG\Audit\PerformanceStats', $builder)
        )
    );
}

/**
 * One row of the query. The host id is the name's number.
 *
 * @param int   $id   the host
 * @param array $more the columns that differ
 *
 * @return array
 */
function perfRow($id, array $more = [])
{
    return $more + [
        'hostID' => $id, 'hostName' => 'pc-' . $id, 'modelID' => 7,
        'modelName' => 'Desk 7', 'sysman' => '', 'sysproduct' => '',
        'date' => '2026-12-01 10:00:00', 'disk' => 0, 'network' => 0,
        'cpu' => 0, 'ratio' => 200, 'format' => 'zstd', 'sample' => '/images/a',
        'bottleneck' => ''
    ];
}
/**
 * Compares rows that differ in one column.
 *
 * @param string $column the column
 * @param array  $values its values, one for each host
 * @param array  $more   columns that all rows share
 *
 * @return array the report, with 'by' => host id => computer
 */
function perfCompare($column, array $values, array $more = [])
{
    $rows = [];
    foreach ($values as $i => $value) {
        $rows[] = perfRow($i + 1, [$column => $value] + $more);
    }
    return perfById(PerformanceStats::compare($rows));
}
/**
 * Adds the computers by host id.
 *
 * @param array $report what compare() returned
 *
 * @return array
 */
function perfById(array $report)
{
    $report['by'] = array_column($report['computers'], null, 'hostID');
    return $report;
}
/**
 * One cell of the grid.
 *
 * @param array  $computer a computer
 * @param string $stage    the stage
 *
 * @return string
 */
function perfCell(array $computer, $stage)
{
    return FogTestHarness::callStatic(
        'FOG\Reports\Performance_Report',
        '_rate',
        [$computer, $stage]
    );
}

/*
 * 1. The example of #4090.
 */
$got = perfCompare('disk', [500, 510, 490, 505, 120]);
$t->check(
    'the median of the five hosts is 500',
    500.0 === $got['models']['id:7']['medians']['disk'][0]['median']
);
$t->check('the fifth host shows 120 (24 %)', '120 (24 %)' === perfCell($got['by'][5], 'disk'));
$t->check('the fifth host is slow in the disk stage', ['disk'] === $got['by'][5]['slow']);
$t->check(
    'the other four are not slow',
    [[], [], [], []] === [
        $got['by'][1]['slow'], $got['by'][2]['slow'], $got['by'][3]['slow'], $got['by'][4]['slow']
    ]
);
$t->check('the slow host comes first', 5 === $got['computers'][0]['hostID']);
$t->check(
    'the tiles count five computers, one model and one slow computer',
    [5, 1, 1] === [$got['tested'], $got['compared'], $got['slow']]
    && 1 === $got['models']['id:7']['slow']
);

/*
 * 2. The limits.
 */
$got = perfCompare('disk', [100, 400, 600, 900]);
$t->check(
    'an even count uses the mean of the middle two',
    500.0 === $got['models']['id:7']['medians']['disk'][0]['median']
);
$got = perfCompare('disk', [1000, 1000, 1000, 750, 749]);
$t->check('75 % of the median is not slow', [] === $got['by'][4]['slow']);
$t->check(
    'the unrounded value is tested: 74.9 % is slow, and shows 75 %',
    ['disk'] === $got['by'][5]['slow'] && '749 (75 %)' === perfCell($got['by'][5], 'disk')
);
$got = perfCompare('disk', [500, 100]);
$t->check(
    'a model with 2 hosts has no slow host and shows no percentage',
    0 === $got['slow'] && 0 === $got['compared'] && '100' === perfCell($got['by'][2], 'disk')
);
$got = perfCompare('disk', [500, 500, 500, 0]);
$t->check(
    'a rate of 0 does not lower the median, and shows "not measured"',
    500.0 === $got['models']['id:7']['medians']['disk'][0]['median']
    && 'not measured' === perfCell($got['by'][4], 'disk') && [] === $got['by'][4]['slow']
);
$got = perfCompare('disk', [500, 500, 0]);
$t->check('a rate of 0 does not count to the 3 hosts', 0 === $got['compared']);
$rows = [];
foreach ([500, 500, 500, 100] as $i => $rate) {
    $rows[] = perfRow($i + 1, ['disk' => $rate, 'cpu' => $rate]);
}
$got = perfById(PerformanceStats::compare($rows));
$t->check(
    'a computer that is slow in two stages counts once',
    ['disk', 'cpu'] === $got['by'][4]['slow'] && 1 === $got['slow'] && 1 === $got['models']['id:7']['slow']
);

/*
 * 3. The network rate on the wire.
 */
$got = perfById(PerformanceStats::compare([
    perfRow(1, ['network' => 236, 'ratio' => 200]), perfRow(2, ['network' => 472, 'ratio' => 400]),
    perfRow(3, ['network' => 236, 'ratio' => 200]), perfRow(4, ['network' => 900, 'ratio' => 0]),
]));
$t->check(
    'ratios of 2.00 and 4.00 both show 118',
    '118 (100 %)' === perfCell($got['by'][1], 'network') && '118 (100 %)' === perfCell($got['by'][2], 'network')
);
$t->check(
    'a ratio of 0 is not compared',
    118.0 === (float)$got['models']['id:7']['medians']['network'][0]['median']
    && null === $got['by'][4]['rates']['network'] && null === $got['by'][4]['percents']['network']
    && $got['by'][4]['noRatio'] && !$got['by'][1]['noRatio']
);

/*
 * 4. Decompression: one set for each format and sample.
 */
foreach (['format' => 'gzip', 'sample' => '/images/b'] as $column => $other) {
    $got = perfById(PerformanceStats::compare([
        perfRow(1, ['cpu' => 1000]), perfRow(2, ['cpu' => 1000]), perfRow(3, ['cpu' => 1000]),
        perfRow(4, ['cpu' => 100, $column => $other]),
    ]));
    $t->check(
        "a run with another $column is not compared",
        '100' === perfCell($got['by'][4], 'cpu') && 0 === $got['slow']
        && 1 === count($got['models']['id:7']['medians']['cpu'])
    );
}
$rows = [];
foreach (['/images/a' => 1000, '/images/b' => 400] as $sample => $rate) {
    for ($i = 0; $i < 3; $i++) {
        $rows[] = perfRow(count($rows) + 1, ['cpu' => $rate, 'sample' => $sample]);
    }
}
$got = PerformanceStats::compare($rows);
$t->check(
    'each set has its own median, and the model counts once',
    [['zstd', '/images/a', 1000.0], ['zstd', '/images/b', 400.0]]
        === array_map('array_values', $got['models']['id:7']['medians']['cpu'])
    && 1 === $got['compared'] && 0 === $got['slow']
);

/*
 * 5. The model.
 */
$inv = PerformanceStats::modelKey(0, 'Dell Inc.', 'OptiPlex 7090');
$t->check(
    'the inventory key is base64url of manufacturer, newline, product',
    0 === strpos($inv, 'inv:') && 1 === preg_match('/^inv:[A-Za-z0-9_-]+$/D', $inv)
    && "Dell Inc.\nOptiPlex 7090" === base64_decode(strtr(substr($inv, 4), '-_', '+/'))
);
$t->check('a hardware model wins over the inventory', 'id:7' === PerformanceStats::modelKey(7, 'Dell Inc.', 'x'));
$t->check(
    'an inventory string that was stored escaped gives the same model',
    PerformanceStats::modelKey(0, 'A&B', 'x') === PerformanceStats::modelKey(0, 'A&amp;B', 'x')
);
$got = perfCompare('disk', [500, 500, 500, 100], ['modelID' => null, 'modelName' => null]);
$t->check(
    'hosts with an unknown model are listed and not compared',
    ['Unknown model'] === array_column($got['models'], 'label') && 4 === $got['tested']
    && 0 === $got['slow'] && 0 === $got['compared'] && '100' === perfCell($got['by'][4], 'disk')
);

/*
 * 6. The model choice of the window form.
 */
$select = static function ($chosen) {
    return FogTestHarness::callStatic(
        'FOG\Reports\Performance_Report',
        '_modelSelect',
        [['id:7' => ['label' => '<b>Desk'], '' => ['label' => 'Unknown model']], $chosen]
    );
};
$t->check(
    'the choice names each known model, escaped, and marks the chosen one',
    false !== strpos($select('id:7'), '<option value="id:7" selected>&lt;b&gt;Desk</option>')
    && false === strpos($select('id:7'), 'Unknown model')
    && 1 === substr_count($select('id:7'), ' selected')
);
$t->check(
    'a chosen model with no result in the range stays chosen',
    false !== strpos($select('id:9'), '<option value="id:9" selected>')
);

/*
 * 7. The name of the test image needs image.view.
 */
$table = static function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms]);
    $rows = [];
    for ($i = 1; $i < 4; $i++) {
        $rows[] = perfRow($i, ['cpu' => 1000, 'sample' => 'Win11/d1p2.img']);
    }
    ob_start();
    FogTestHarness::callStatic(
        'FOG\Reports\Performance_Report',
        '_modelTable',
        [PerformanceStats::compare($rows)['models']]
    );
    return (string)ob_get_clean();
};
FogTestHarness::setStatic('Authorization', 'FOGUser', (new \FOG\Items\User())->set('id', 1)->set('name', 'fog'));
$t->check(
    'with image.view the set names its image',
    false !== strpos($table(['host.view', 'image.view']), '1000 (zstd, Win11/d1p2.img)')
);
$t->check(
    'without it the set names only the format',
    false !== strpos($table(['host.view']), '1000 (zstd)')
);

$t->finish();
