<?php
/**
 * The query of the Performance Report on a real server: the newest run of each
 * host, the window and the site limit. Then the page of the report and the
 * link on the host page.
 *
 * The people and the sites are those of tests/lib/site-walk.php: hosts 1, 3
 * and 4 are of the north, 2 and 5 of the south.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. It makes its own database,
 * fog_editfield_perfstats_<pid>.
 *
 * Usage: php tests/performance-stats-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

namespace FOG\Audit {
    /**
     * ReportWindow reads the dates with filter_input(), which has no request
     * under the CLI.
     *
     * @param int    $type INPUT_GET
     * @param string $name the field
     *
     * @return mixed
     */
    function filter_input($type, $name)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}

namespace FOG\Reports {
    /**
     * The same, for the chosen model.
     *
     * @param int    $type INPUT_GET
     * @param string $name the field
     *
     * @return mixed
     */
    function filter_input($type, $name)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}

namespace {
    use FOG\Audit\PerformanceStats;
    use FOG\Pages\HostManagement;
    use FOG\Reports\Performance_Report;

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP performance stats: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require_once __DIR__ . '/lib/site-walk.php';
    siteWalkChild();

    $pdo = efdBoot('perfstats');
    $t = new FogChecks();
    $people = siteWalkPeople();
    siteWalkSeed($pdo);
    foreach ([
        'DELETE FROM `hostPerfTests`',
        "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Desk 7')",
        // Host 5 has no hardware model and an inventory. Host 6 has neither.
        "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (6, 'plain')",
        'UPDATE `hosts` SET `hostHardwareModelID` = 7 WHERE `hostID` < 5',
        "INSERT INTO `inventory` (`iID`, `iHostID`, `iSysman`, `iSysproduct`) VALUES (5, 5, 'A&amp;B', 'Box')",
    ] as $sql) {
        $pdo->exec($sql);
    }
    $add = $pdo->prepare(
        'INSERT INTO `hostPerfTests` (`hptID`, `hptHostID`, `hptDateTime`, `hptDiskMBps`) VALUES (?, ?, ?, ?)'
    );
    foreach ([
        // Host 1: the newest of three is id 1. A later id is an older run.
        [1, 1, '2026-06-20 10:00:00', 500], [2, 1, '2026-06-10 10:00:00', 11], [3, 1, '2026-06-11 10:00:00', 12],
        // Host 2: two runs at one time, so the higher id is the newest.
        [4, 2, '2026-06-20 10:00:00', 13], [5, 2, '2026-06-20 10:00:00', 100],
        // Host 3: a newer run after the window, and an older one before it.
        [6, 3, '2026-06-20 10:00:00', 300], [7, 3, '2026-08-01 10:00:00', 14], [8, 3, '2026-01-01 10:00:00', 15],
        [9, 4, '2026-06-20 10:00:00', 520], [10, 5, '2026-06-20 10:00:00', 700],
        // Host 6: only outside the window.
        [11, 6, '2026-01-01 10:00:00', 16],
    ] as $row) {
        $add->execute($row);
    }
    $window = ['start' => '2026-06-01 00:00:00', 'end' => '2026-06-30 00:00:00'];

    // --- 1. The newest run in the window ------------------------------------

    $report = static function ($start, $end) {
        return PerformanceStats::report(new \DateTimeImmutable($start), new \DateTimeImmutable($end));
    };
    $got = $report($window['start'], $window['end']);
    $rates = [];
    foreach ($got['computers'] as $computer) {
        $rates[$computer['hostID']] = (int)$computer['rates']['disk'];
    }
    ksort($rates);
    $t->check(
        'each host counts once, with its newest run in the window, got ' . json_encode($rates),
        [1 => 500, 2 => 100, 3 => 300, 4 => 520, 5 => 700] === $rates && 5 === $got['tested']
    );
    $t->check(
        'the median of the four hosts of the model is 400',
        400.0 === $got['models']['id:7']['medians']['disk'][0]['median'] && false === $got['truncated']
    );
    $empty = $report('2025-06-01 00:00:00', '2025-06-30 00:00:00');
    $t->check('an empty window has no computer', 0 === $empty['tested'] && [] === $empty['computers']);

    // --- 2. The site limit, on the rows and on the page ---------------------

    $run = static function ($who, $class, $method, array $more = []) use ($pdo, $people) {
        return siteWalkRun(
            __FILE__,
            $pdo,
            $people[$who],
            ['kind' => 'page', 'class' => $class, 'method' => $method] + $more
        );
    };
    $cells = static function (array $got) {
        $decoded = json_decode($got['body'], true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('Expected report rows, got ' . $got['body']);
        }
        return array_column((array)($decoded['data'] ?? []), 'disk', 'hostLink');
    };
    $link = static function ($id, $name) {
        return '<a href="../management/index.php?node=host&sub=edit&id=' . $id . '">' . $name . ' - (' . $id . ')</a>';
    };
    $got = $cells($run('admin', Performance_Report::class, 'reportRows', ['get' => $window]));
    $t->check(
        'admin: the slow host is first, and the median is of every site, got ' . json_encode($got),
        [
            $link(2, 'south-1') => '100 (25 %)', $link(1, 'north-1') => '500 (125 %)',
            $link(3, 'north-2') => '300 (75 %)', $link(4, 'north-new') => '520 (130 %)',
            $link(5, 'south-new') => '700',
        ] === $got
    );
    foreach (['member', 'role', 'usergroup'] as $who) {
        $got = $cells($run($who, Performance_Report::class, 'reportRows', ['get' => $window]));
        $t->check(
            "$who: only the hosts of the site, and their median, got " . json_encode($got),
            [
                $link(3, 'north-2') => '300 (60 %)', $link(1, 'north-1') => '500 (100 %)',
                $link(4, 'north-new') => '520 (104 %)',
            ] === $got
        );
    }

    // --- 3. The chosen model ------------------------------------------------

    $key = PerformanceStats::modelKey(0, 'A&B', 'Box');
    $got = $cells($run('admin', Performance_Report::class, 'reportRows', ['get' => $window + ['model' => $key]]));
    $t->check('a chosen model filters the computers', [$link(5, 'south-new') => '700'] === $got);
    $got = $cells($run('admin', Performance_Report::class, 'reportRows', ['get' => $window + ['model' => 'id:7']]));
    $t->check(
        'the filter comes after the medians',
        4 === count($got) && '100 (25 %)' === $got[$link(2, 'south-1')]
    );
    $page = $run('admin', Performance_Report::class, 'file', ['get' => $window + ['model' => $key]])['body'];
    $t->check(
        'the window form holds the chosen model, so new dates keep it',
        1 === preg_match('~<form[^>]*data-report-window.*?<option value="' . $key . '" selected>A&amp;B Box</option>.*?</form>~s', $page)
    );
    $csv = $run('admin', Performance_Report::class, 'exportAll', [
        'get' => $window + ['model' => $key],
        'lists' => [],
    ])['body'];
    $t->check(
        'the export holds the columns of the table and the filtered row',
        false !== strpos($csv, 'hostLink,model,disk,network,cpu,slow,bottleneck,date')
        && false !== strpos($csv, 'A&B Box') && false === strpos($csv, 'Desk 7')
    );

    // --- 4. No result -------------------------------------------------------

    $never = 'No Performance Test results yet.';
    $range = 'No results in this range.';
    $old = ['start' => '2025-06-01 00:00:00', 'end' => '2025-06-30 00:00:00'];
    $page = $run('admin', Performance_Report::class, 'file', ['get' => $old])['body'];
    $t->check(
        'results outside the window only: the page says so',
        false !== strpos($page, $range) && false === strpos($page, $never)
    );

    // --- 5. The link on the host page ---------------------------------------

    $href = static function ($id) use ($run) {
        $body = $run('admin', HostManagement::class, 'hostPerfTests', ['host' => $id])['body'];
        return preg_match('~<a href="([^"]*)">Compare with this model</a>~', $body, $m)
            ? $m[1]
            : (false === strpos($body, 'host-perftest-table') ? 'no page: ' . $body : '');
    };
    foreach ([1 => 'id:7', 5 => $key] as $id => $model) {
        parse_str((string)parse_url($href($id), PHP_URL_QUERY), $query);
        $t->check(
            "host $id links to the report with its model chosen, got " . json_encode($query),
            ['node' => 'report', 'sub' => 'file', 'f' => base64_encode('performance report'), 'model' => $model] === $query
        );
    }
    $t->check('a host with an unknown model has no link, got ' . $href(6), '' === $href(6));

    // --- 6. Real imaging runs from existing transition and rate history ---

    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES (3, 'In Progress'), (4, 'Complete'), (6, 'Failed')");
    $event = $pdo->prepare(
        'INSERT INTO `taskLog` (`taskID`, `logHostID`, `logTaskTypeID`, `taskStateID`, `createTime`, `logType`) '
        . 'VALUES (?, ?, ?, ?, ?, ?)'
    );
    foreach ([
        [100, 1, 1, 3, '2026-05-31 23:59:00', 'state'],
        [100, 1, 1, 4, '2026-06-01 00:01:00', 'state'],
        [100, 1, 1, 4, '2026-06-01 00:02:00', 'state'],
        [101, 3, 2, 3, '2026-06-02 00:00:00', 'state'],
        [101, 3, 2, 4, '2026-06-02 00:00:00', 'state'],
        [102, 3, 8, 4, '2026-06-03 00:00:00', 'state'],
        [103, 2, 8, 4, '2026-06-04 00:00:00', 'state'],
        [104, 1, 1, 4, '2026-06-05 00:00:00', 'warning'],
        [105, 1, 1, 3, '2026-06-06 00:00:00', 'state'],
        [105, 1, 1, 6, '2026-06-06 00:00:02', 'state'],
        [106, 1, 27, 4, '2026-06-07 00:00:00', 'state'],
        [107, 99, 1, 4, '2026-06-07 00:00:00', 'state'],
        [108, 6, 1, 4, '2026-06-08 00:00:00', 'state'],
    ] as $values) {
        $event->execute($values);
    }
    $pdo->exec(
        'INSERT INTO `hostImagingRates` (`hirHostID`, `hirTaskID`, `hirTaskTypeID`, `hirRateBytes`, `hirRecordedAt`) VALUES '
        . "(1,100,1,6000000000,'2026-06-01 00:01:00'),(1,100,1,7500000000,'2026-06-01 00:01:00'),"
        . "(3,100,1,9000000000,'2026-06-01 00:01:00'),(3,102,8,0,'2026-06-03 00:00:00'),"
        . "(2,103,8,4800000000,'2026-06-04 00:00:00'),(1,105,1,60000000,'2026-06-06 00:00:02')"
    );
    $imaging = $window + ['show' => 'imaging'];
    $payload = static function ($who, array $get, array $options = []) use ($run) {
        return (array)(json_decode($run($who, Performance_Report::class, 'reportRows', ['get' => $get] + $options)['body'], true)['data'] ?? []);
    };
    $rows = $payload('admin', $imaging);
    $t->check('one row per real terminal task', 6 === count($rows));
    $t->check('a completion uses its own latest rate and finds the start before the date filter',
        125 === ($rows[5]['rate'] ?? null) && 120 === ($rows[5]['duration'] ?? null));
    $t->check('capture has a measured zero elapsed time and no retained rate',
        'Capture' === ($rows[4]['operation'] ?? null) && 0 === ($rows[4]['duration'] ?? null)
        && 'Not recorded' === ($rows[4]['rate'] ?? null));
    $t->check('multicast with missing start and zero stored rate reports both as missing',
        'Multicast' === ($rows[3]['operation'] ?? null) && 'Not recorded' === ($rows[3]['duration'] ?? null)
        && 'Not recorded' === ($rows[3]['rate'] ?? null));
    $t->check('failed imaging shows its elapsed time and does not borrow a rate',
        'Failed' === ($rows[1]['state'] ?? null) && 2 === ($rows[1]['duration'] ?? null)
        && 'Not recorded' === ($rows[1]['rate'] ?? null));
    $rows = $payload('member', $imaging);
    $t->check('site scope excludes imaging rows and rates for the other site',
        4 === count($rows) && !in_array(80, array_column($rows, 'rate'), true));
    $t->check('imaging rows require task view in addition to host view',
        [] === $payload('member', $imaging, ['perms' => ['host.view']]));
    $t->check('imaging rows require host view in addition to task view',
        [] === $payload('member', $imaging, ['perms' => ['task.view']]));
    $rows = $payload('member', $imaging, ['where' => ['host', '%s <> 3']]);
    $t->check('host scope applies independently of task log scope',
        ['Failed', 'Complete'] === array_column($rows, 'state')
        && ['Unicast', 'Unicast'] === array_column($rows, 'operation'));
    $rows = $payload('member', $imaging, [
        'where' => ['tasklog', '%s NOT IN (SELECT `id` FROM `taskLog` WHERE `taskID` = 100)'],
    ]);
    $t->check('task log scope excludes the exact task without hiding the host or leaking its rate',
        ['Failed', 'Complete', 'Complete'] === array_column($rows, 'state')
        && !in_array(125, array_column($rows, 'rate'), true));
    $filtered = $imaging + ['model' => 'id:7'];
    $t->check('model filter uses the same keys as the Performance Test view',
        5 === count($payload('admin', $filtered)));
    $page = $run('admin', Performance_Report::class, 'file', ['get' => $filtered])['body'];
    $t->check('the imaging view retains the view and model on date changes and explains the Partclone rate',
        false !== strpos($page, 'name="show" value="imaging"')
        && false !== strpos($page, '<option value="id:7" selected>Desk 7</option>')
        && false !== strpos($page, 'last Partclone rate reported by FOS'));
    $body = $run('admin', HostManagement::class, 'hostPerfTests', ['host' => 1])['body'];
    $t->check('Host History links to imaging tasks for the same model',
        false !== strpos($body, 'model=id%3A7&show=imaging'));
    $csv = $run('member', Performance_Report::class, 'exportAll', ['get' => $filtered])['body'];
    $t->check('the export uses the imaging columns, model and site scope',
        false !== strpos($csv, 'hostLink,model,operation,state,finished,finished__display,duration,rate')
        && false !== strpos($csv, 'Not recorded') && false === strpos($csv, 'south-1'));
    $csv = $run('member', Performance_Report::class, 'exportAll', [
        'get' => $filtered, 'perms' => ['host.view'],
        'post' => ['cols' => ['hostLink', 'rate'], 'heads' => ['Host', 'Rate']],
    ])['body'];
    $t->check('direct CSV export without task view returns headings only',
        "\xEF\xBB\xBFHost,Rate\n" === $csv);

    // Only the south has results: a member of the north is told of none.
    $pdo->exec('DELETE FROM `hostPerfTests` WHERE `hptHostID` <> 2');
    $page = $run('member', Performance_Report::class, 'file', ['get' => $window])['body'];
    $t->check(
        'member: results of another site only read as no result',
        false !== strpos($page, $never) && false === strpos($page, $range)
    );

    $t->finish();
}
