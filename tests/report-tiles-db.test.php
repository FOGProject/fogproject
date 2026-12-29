<?php
/**
 * The number on a report tile is the number of rows that its link opens, on a
 * real server.
 *
 * It reads the tiles from the page of each report, follows each link, and
 * counts the rows of the table with the parameters of that link. Each person
 * of tests/lib/site-walk.php does so: hosts 1, 3, 4, 7 and 8 are of the north,
 * 2 and 5 of the south, and host 6 is of no site.
 *
 * No two tiles of a report that count rows have the same number, so a tile
 * that opens the rows of another one fails.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. It makes its own database,
 * fog_editfield_reporttiles_<pid>.
 *
 * Usage: php tests/report-tiles-db.test.php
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
    use FOG\Audit\AuditStats;
    use FOG\Reports\Audit_Report;
    use FOG\Reports\Fleet_Report;
    use FOG\Reports\Hardware_Report;
    use FOG\Reports\Imaging_Report;
    use FOG\Reports\Performance_Report;
    use FOG\Reports\Snapin_Report;
    use FOG\Reports\Storage_Report;

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP report tiles: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require_once __DIR__ . '/lib/site-walk.php';
    require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
    siteWalkChild();

    $pdo = efdBoot('reporttiles');
    $t = new FogChecks();
    $people = siteWalkPeople();
    siteWalkSeed($pdo);
    $in = "'2026-06-10 10:00:00'";
    $old = "'2026-01-10 10:00:00'";
    foreach ([
        'auditLog', 'images', 'snapinJobs', 'snapinTasks', 'hostPerfTests', 'nfsGroups', 'nfsGroupMembers',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        "INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (6, 'plain'), (7, 'north-3'), (8, 'north-4')",
        'INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 7), (10, 8)',
        // Imaged in range: 1, at the last second of it, and 2. Never: 3, 5
        // and 7, with both spellings of no date. 4 and 8 are before, 6 is
        // after.
        "UPDATE `hosts` SET `hostLastDeploy` = ELT(`hostID`, '2026-06-30 23:59:59', $in, NULL, $old, "
            . "'0000-00-00 00:00:00', '2026-08-01 10:00:00', NULL, $old)",
        "INSERT INTO `inventory` (`iID`, `iHostID`) VALUES (3, 3)",
        "UPDATE `inventory` SET `iCreateDate` = IF(`iHostID` = 3, $old, $in)",
        // Two refusals of the south, two of the north, one of no host and one
        // before the range.
        'INSERT INTO `auditLog` (`alCreatedTime`, `alSubjectType`, `alSubjectID`, `alOutcome`, `alCreatedBy`) VALUES '
            . "($in, 'host', 1, 'denied', 'ann'), ($in, 'host', 2, 'denied', 'bob'), ($in, 'host', 2, 'denied', 'bob'), "
            . "($in, '', 0, 'denied', ''), ($old, 'host', 1, 'denied', 'ann'), ($in, 'host', 3, 'failed', 'ann'), "
            . "($in, 'host', 3, 'denied', 'ann'), ($in, 'host', 5, 'failed', 'bob'),($in, 'host', 1, 'partial', 'ann'), ($in, 'host', 1, 'allowed', 'ann')",
        // Stale: 1 and 2. 3 is deployed in the range. 4 is a part of image 1,
        // so it is no image of its own.
        'INSERT INTO `images` (`imageID`, `imageName`, `imageLastDeploy`, `imageWimSourceID`) VALUES '
            . "(1, 'never', NULL, NULL), (2, 'old', $old, NULL), (3, 'fresh', $in, NULL), (4, 'part', NULL, 1)",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'store')",
        "INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`) "
            . "VALUES (1, 'node', 1, '/images', '/images')",
        'INSERT INTO `snapinJobs` (`sjID`, `sjHostID`) VALUES (1, 1), (2, 2)',
        // A negative code is a failure too.
        'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stSnapinID`, `stCompleteDate`, `stReturnCode`) VALUES '
            . "(1, 1, 1, $in, 0), (2, 1, 2, $in, 1), (3, 1, 3, $old, 1), (4, 2, 1, $in, -1), (5, 2, 2, $in, 5)",
        "INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (7, 'Desk 7'), (8, 'Desk 8')",
        'UPDATE `hosts` SET `hostHardwareModelID` = IF(`hostID` = 6, 8, 7)',
        'INSERT INTO `hostPerfTests` (`hptHostID`, `hptDateTime`, `hptDiskMBps`) VALUES '
            . "(1, $in, 500), (2, $in, 100), (3, $in, 510), (4, $in, 90), (5, $in, 520), (6, $in, 500)",
        // Task 101 is one run of two rows. 104 is before the range.
        'INSERT INTO `taskLog` (`taskID`, `taskStateID`, `logHostID`, `logHostName`, `logImageName`, `createTime`) VALUES '
            . "(101, 1, 1, 'north-1', 'fresh', $in), (101, 3, 1, 'north-1', 'fresh', $in), "
            . "(102, 1, 3, 'north-2', 'fresh', $in), (103, 1, 2, 'south-1', 'fresh', $in), "
            . "(104, 1, 1, 'north-1', 'fresh', $old)",
    ] as $sql) {
        $pdo->exec($sql);
    }
    $window = ['start' => '2026-06-01 00:00:00', 'end' => '2026-06-30 23:59:59'];

    $run = static function ($who, $class, $method, array $get, array $more = []) use ($pdo, $people) {
        return siteWalkRun(__FILE__, $pdo, $people[$who], [
            'kind' => 'page', 'class' => $class, 'method' => $method, 'lists' => [],
            'get' => $get + ['f' => 'YWJj'],
        ] + $more);
    };
    // The tiles of a page: label => [value, the fields of its link or null].
    $tiles = static function (array $got) {
        preg_match_all(
            '~<h3 class="mb-0">([^<]*)</h3><p class="mb-0 text-muted">(?:<a class="stretched-link" href="([^"]*)">)?([^<]*)<~',
            $got['body'],
            $hits,
            PREG_SET_ORDER
        );
        $out = [];
        foreach ($hits as $hit) {
            $query = null;
            if ('' !== $hit[2]) {
                parse_str((string)parse_url(html_entity_decode($hit[2]), PHP_URL_QUERY), $query);
            }
            $out[$hit[3]] = [$hit[1], $query];
        }
        return $out;
    };
    $rows = static function (array $got) {
        $body = json_decode($got['body'], true);
        return is_array($body['data'] ?? null) ? count($body['data']) : -1;
    };
    // The pane that opens, and the name of the filter above its table.
    $open = static function (array $got) {
        preg_match('~<div id="([\w-]+)" class="tab-pane fade show active"[^>]*>(.*)~s', $got['body'], $hit);
        preg_match('~^\s*(?:<div[^>]*>\s*)*<p><strong>([^<]*)</strong> <a ~', $hit[2] ?? '', $line);
        return [$hit[1] ?? '', $line[1] ?? ''];
    };

    // --- 1. Each tile that counts rows, for each person ----------------------

    // [report, the tab with its rows, tile => [what the administrator sees,
    // what the north sees, whether it filters], the other tiles => their tab].
    $walk = [
        [Audit_Report::class, 'audit-report-events', [
            'Events' => ['9', '5', false], 'Refused' => ['5', '2', true], 'Failed' => ['2', '1', true],
        ], ['People' => 'audit-report-people']],
        [Fleet_Report::class, 'fleet-report-hosts', [
            'Hosts' => ['8', '5', false], 'Imaged in range' => ['2', '1', true],
            'Never imaged' => ['3', '2', true], 'No inventory' => ['5', '3', true],
        ], []],
        [
            Storage_Report::class, 'storage-report-images',
            ['Images' => ['3', '3', false], 'Stale' => ['2', '2', true]], ['Allocated' => 'storage-report-where'],
        ],
        [Hardware_Report::class, 'hardware-report-inventory', [
            'Inventoried' => ['3', '2', false], 'Recorded in range' => ['2', '1', true],
        ],['Manufacturers' => 'hardware-report-make', 'Models' => 'hardware-report-make']],
        [
            Imaging_Report::class, 'imaging-runs', ['Imaging runs' => ['3', '2', false]],
            ['Machines imaged' => 'imaging-runs', 'Images used' => 'imaging-runs', 'Runs per day' => 'imaging-activity'],
        ],
        [
            Snapin_Report::class, 'snapin-report-runs',
            ['Snapin runs' => ['4', '2', false], 'Failed' => ['3', '1', true]],
            ['Snapins used' => 'snapin-report-runs', 'Machines' => 'snapin-report-runs'],
        ],
        [Performance_Report::class, 'performance-report-computers', [
            'Computers tested' => ['6', '3', false], 'Slow computers' => ['2', '1', true],
        ], ['Models compared' => 'performance-report-models']],
    ];
    foreach ($walk as [$class, $pane, $expected, $others]) {
        $name = substr((string)strrchr($class, '\\'), 1);
        foreach (['admin', 'member', 'role', 'usergroup'] as $who) {
            $page = $run($who, $class, 'file', $window);
            $got = $tiles($page);
            foreach ($expected as $label => [$all, $north, $filters]) {
                [$value, $query] = $got[$label] ?? ['no tile', null];
                $want = 'admin' === $who ? $all : $north;
                $count = $rows($run($who, $class, 'reportRows', (array)$query));
                $t->check(
                    "$name, $who: $label says $value and opens $count rows",
                    null !== $query && $value === (string)$count && $want === $value
                );
                if ('admin' !== $who) {
                    continue;
                }
                $t->check(
                    "$name: the link of $label opens $pane" . ($filters ? ' and names its filter' : ''),
                    [$pane, $filters ? $label : ''] === $open($run($who, $class, 'file', (array)$query))
                );
                if ($filters) {
                    $csv = trim($run($who, $class, 'exportAll', (array)$query)['body']);
                    $t->check(
                        "$name: the export of $label holds the same rows",
                        (int)$value === substr_count($csv, "\n")
                    );
                }
            }
            if ('admin' !== $who) {
                continue;
            }
            foreach ($others as $label => $tab) {
                $query = $got[$label][1] ?? null;
                $t->check(
                    "$name: the link of $label opens $tab",
                    null !== $query && [$tab, ''] === $open($run($who, $class, 'file', $query))
                );
            }
            $t->check(
                "$name: no other tile is on the page, got " . json_encode(array_keys($got)),
                [] === array_diff(array_keys($got), array_keys($expected + $others), ['Storage nodes'])
            );
        }
        $t->check(
            "$name: an unknown show gives every row",
            $rows($run('admin', $class, 'reportRows', $window))
                === $rows($run('admin', $class, 'reportRows', $window + ['show' => 'nope']))
        );
    }

    // --- 2. The other links --------------------------------------------------

    $got = $tiles($run('admin', Storage_Report::class, 'file', $window));
    $t->check(
        'the storage nodes tile opens the node list',
        ['1', ['node' => 'storagenode', 'sub' => 'list']] === $got['Storage nodes']
    );
    $got = $tiles($run('member', Storage_Report::class, 'file', $window));
    $t->check('and is no link for a user who may not see the nodes', ['1', null] === $got['Storage nodes']);

    // --- 3. A chosen model ---------------------------------------------------

    foreach (['id:7' => ['5', '2', 5], 'id:8' => ['1', '0', 1]] as $model => [$tested, $slow, $count]) {
        $get = $window + ['model' => $model];
        $page = $run('admin', Performance_Report::class, 'file', $get);
        $got = $tiles($page);
        $t->check(
            "model $model: the tiles count that model, and it opens the computers",
            [$tested, $slow] === [$got['Computers tested'][0], $got['Slow computers'][0]]
            && 'performance-report-computers' === $open($page)[0]
            && $count === $rows($run('admin', Performance_Report::class, 'reportRows', $get))
        );
        $query = $got['Slow computers'][1];
        $t->check(
            "model $model: the slow tile " . ('0' === $slow ? 'is no link' : 'opens its slow computers'),
            '0' === $slow
                ? null === $query
                : (int)$slow === $rows($run('admin', Performance_Report::class, 'reportRows', (array)$query))
        );
    }

    // What the browser sends for Show: the fields of the form, with a model.
    $submit = static function (array $page) {
        preg_match('~<form[^>]*data-report-window.*?</form>~s', $page['body'], $form);
        preg_match_all('~<input[^>]* name="(\w+)"[^>]* value="([^"]*)"~', $form[0] ?? '', $hits);
        return ['model' => 'id:7'] + array_combine($hits[1], $hits[2]);
    };
    foreach (['models' => ['performance-report-computers', ''], 'slow' => ['performance-report-computers', 'Slow computers']] as $show => $want) {
        $sent = $submit($run('admin', Performance_Report::class, 'file', $window + ['show' => $show]));
        $t->check(
            "after show=$show, a model chosen in the form opens the computers, sent " . json_encode($sent),
            isset($sent['start'], $sent['end'])
            && $want === $open($run('admin', Performance_Report::class, 'file', $sent))
        );
    }

    // --- 4. Nothing to show --------------------------------------------------

    $empty = ['start' => '2025-06-01 00:00:00', 'end' => '2025-06-30 00:00:00'];
    $got = $tiles($run('admin', Audit_Report::class, 'file', $empty));
    $t->check('a filtered tile with the value 0 is no link', ['0', null] === $got['Refused']);
    $got = json_decode($run('admin', Audit_Report::class, 'reportRows', $empty + ['show' => 'denied'])['body'], true);
    $t->check('and its filter gives no row', [] === $got['data'] && false === $got['truncated']);

    // --- 5. Past the row limit -----------------------------------------------

    // The refusals are older than all of these, so a filter that came after
    // the limit would lose them.
    $values = implode(', ', array_fill(0, 1000, "('2026-06-20 10:00:00', 'allowed')"));
    for ($i = 0; $i <= AuditStats::MAX_ROWS; $i += 1000) {
        $pdo->exec("INSERT INTO `auditLog` (`alCreatedTime`, `alOutcome`) VALUES $values");
    }
    foreach (['' => true, 'denied' => false] as $show => $capped) {
        $get = $window + ['show' => $show];
        $got = json_decode($run('admin', Audit_Report::class, 'reportRows', $get)['body'], true);
        $page = $run('admin', Audit_Report::class, 'file', $get)['body'];
        $t->check(
            'over the limit, ' . ($capped ? 'all events are cut' : 'the refusals are complete'),
            $capped === $got['truncated']
            && $capped === (false !== strpos($page, 'More than 5,000 rows'))
            && ($capped || 5 === count($got['data']))
        );
    }

    $t->finish();
}
