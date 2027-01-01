<?php
/**
 * A click on a part of a report graph opens the rows that the part counts, on
 * a real server (#4296).
 *
 * It reads the graphs from the page of each report, follows each link, and
 * compares the rows with the number of the part. Each person of
 * tests/lib/site-walk.php does so.
 *
 * The viewer is in Chicago. Storage is UTC since 2026-06-01, and was New York
 * before. So the data has a run that starts on one day of the viewer and ends
 * on the next, and DATETIME values that are a day off when they are read in
 * the wrong zone.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. It makes its own database,
 * fog_editfield_reportgraphs_<pid>.
 *
 * Usage: php tests/report-graphs-db.test.php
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

namespace {
    use FOG\Audit\SnapinStats;
    use FOG\Reports\Audit_Report;
    use FOG\Reports\Fleet_Report;
    use FOG\Reports\Hardware_Report;
    use FOG\Reports\Imaging_Report;
    use FOG\Reports\Snapin_Report;
    use FOG\Reports\Storage_Report;

    if (!getenv('FOG_TEST_DSN')) {
        echo "SKIP report graphs: FOG_TEST_DSN not set\n";
        exit(0);
    }

    require_once __DIR__ . '/lib/site-walk.php';
    require_once __DIR__ . '/lib/pages-filter-input-fixture.php';
    siteWalkChild();

    $pdo = efdBoot('reportgraphs');
    $t = new FogChecks();
    $people = siteWalkPeople();
    siteWalkSeed($pdo);

    // --- The data ------------------------------------------------------------

    // Inserts rows: [column => value, ...] each.
    $add = static function ($table, array $rows) use ($pdo) {
        $names = array_keys($rows[0]);
        $one = '(' . implode(', ', array_fill(0, count($names), '?')) . ')';
        foreach (array_chunk($rows, 1000) as $some) {
            $pdo->prepare(
                "INSERT INTO `$table` (`" . implode('`, `', $names) . '`) VALUES ' . implode(', ', array_fill(0, count($some), $one))
            )->execute(array_merge(...array_map('array_values', $some)));
        }
    };
    // [name => count] as a list of names.
    $deal = static function (array $counts) {
        $out = [];
        foreach ($counts as $name => $count) {
            $out = array_merge($out, array_fill(0, $count, (string)$name));
        }
        return $out;
    };
    // A UTC time on one of ten days, all more than BAND_HOURS past the
    // boundary. 03:00 in UTC is the day before in Chicago.
    $at = static function ($i) {
        return sprintf('2026-06-%02d %s', 10 + $i % 10, ['03:00:00', '15:20:00', '04:59:59'][$i % 3]);
    };

    foreach ([
        'auditLog', 'images', 'imageGroupAssoc', 'nfsGroups', 'snapins', 'snapinJobs', 'snapinTasks', 'taskLog', 'inventory', 'storageEpoch',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec(
        "INSERT INTO `storageEpoch` (`seBoundary`, `seZone`, `seDbZone`, `seSchema`) VALUES ('2026-06-01 00:00:00', 'America/New_York', '+00:00', 396)"
    );

    // Hosts 20 to 59: an even id is of the north, an odd id of the south, and
    // 58 and 59 are of no site.
    $hosts = $members = [];
    foreach (range(20, 59) as $i => $id) {
        $hosts[] = [
            'hostID' => $id, 'hostName' => "pc-$id", 'hostCreateDate' => $at($i),
            // No date, and 5, 30, 31, 90, 91, 365, 366 and -2 days of age.
            'hostLastDeploy' => [
                null, '2026-06-26 10:00:00', '2026-06-01 10:00:00', '2026-05-31 10:00:00', '2026-04-02 10:00:00',
                '2026-04-01 10:00:00', '2025-07-01 10:00:00', '2025-06-30 10:00:00', '2026-07-03 10:00:00',
            ][$i % 9],
        ];
        if ($id < 58) {
            $members[] = ['shmSiteID' => 0 === $id % 2 ? 10 : 11, 'shmHostID' => $id];
        }
    }
    $add('hosts', $hosts);
    $add('siteHostMembers', $members);

    // More makers than the graph names. T8 and T9 tie at its limit of 8, and
    // the blank maker is in the fold. The blank model has a slice of its own.
    $makers = $deal([
        'Dell' => 7, ' HP ' => 5, 'Other' => 5, 'M4' => 4, 'M5' => 4, 'M6' => 3, 'M7' => 3, 'T9' => 3, 'T8' => 3, '' => 1, '  ' => 1, "O'M<b>12" => 1,
    ]);
    $models = $deal(['' => 12, '7010' => 8, '7020' => 7, 'X&amp;1' => 6, 'Y' => 5, 'z' => 1, 'Z' => 1]);
    $cpus = $deal(['Xeon(R) CPU           E5620  @ 2.40GHz' => 25, 'i5' => 15]);
    $inventory = [];
    foreach (range(20, 59) as $i => $id) {
        // Every fortieth once, in an order that puts each maker in both sites.
        $k = $i * 7 % 40;
        $inventory[] = [
            'iHostID' => $id, 'iSysman' => $makers[$k], 'iSysproduct' => $models[$k], 'iMem' => (4 << $k % 3) . ' GiB',
            'iCpuversion' => $cpus[$k], 'iCreateDate' => $at($i),
        ];
    }
    $add('inventory', $inventory);

    // The image names of the runs, with a tie at the limit too.
    $log = [];
    foreach ($deal([
        'img-1' => 9, 'img-2' => 8, 'Other' => 7, 'img-4' => 6, 'img-5' => 5, 'img-6' => 5, 'img-7' => 4, 'tie-b' => 3, 'tie-a' => 3, 'img-10' => 2, 'img-11' => 1,
    ]) as $i => $image) {
        $host = 20 + $i * 7 % 40;
        foreach ([1, 3] as $state) {
            $log[] = [
                'taskID' => 1000 + $i, 'taskStateID' => $state, 'logHostID' => $host, 'logHostName' => "pc-$host",
                'logImageName' => $image, 'createTime' => $at($i),
            ];
        }
    }
    // Starts at 23:50 on June 24 for the viewer, and logs a row at 00:10.
    foreach (['2026-06-25 04:50:00' => 1, '2026-06-25 05:10:00' => 3] as $time => $state) {
        $log[] = [
            'taskID' => 2000, 'taskStateID' => $state, 'logHostID' => 20, 'logHostName' => 'over-midnight',
            'logImageName' => 'img-1', 'createTime' => $time,
        ];
    }
    $add('taskLog', $log);

    // The types and the accounts. The blank type is in the fold, the blank
    // account is not.
    $types = $deal(['login' => 9, 'host.edit' => 8, 'Other' => 7, 't4' => 6, 't5' => 6, 't6' => 5, 't7' => 5, 'tie-b' => 4, 'tie-a' => 4, 't10' => 3, '' => 2, 't12' => 1]);
    $actors = $deal(['' => 20, 'ann' => 15, 'bob' => 10, 'cy' => 15]);
    $audit = [];
    foreach ($types as $i => $type) {
        $host = 20 + $i * 7 % 40;
        $audit[] = [
            'alCreatedTime' => $at($i), 'alType' => $type, 'alCreatedBy' => $actors[$i * 7 % 60],
            'alSubjectType' => 'host', 'alSubjectID' => $host, 'alSubjectLabel' => "pc-$host",
            'alOutcome' => ['allowed', 'denied', 'allowed', 'failed', 'denied'][$i % 5],
        ];
    }
    // 02:00 in New York is 01:00 on the same day in Chicago. Read as UTC it is
    // the day before.
    $audit[] = [
        'alCreatedTime' => '2026-05-28 02:00:00', 'alType' => 'login', 'alCreatedBy' => 'ann',
        'alSubjectType' => 'host', 'alSubjectID' => 20, 'alSubjectLabel' => 'before-utc', 'alOutcome' => 'denied',
    ];
    $add('auditLog', $audit);

    // Snapin 12 has no name and snapin 13 is deleted: both have only an id.
    $snapins = [];
    foreach (['s1', 's2', 'Other', 's4', 's5', 's6', 's7', 'tie-b', 'tie-a', 's10', 's11', ''] as $i => $name) {
        $snapins[] = ['sID' => $i + 1, 'sName' => $name];
    }
    $add('snapins', $snapins);
    $jobs = $tasks = [];
    foreach ($deal([1 => 9, 2 => 8, 3 => 7, 4 => 6, 5 => 6, 6 => 5, 7 => 5, 8 => 3, 9 => 3, 10 => 2, 11 => 1, 12 => 1, 13 => 1]) as $i => $snapin) {
        $jobs[] = ['sjID' => $i + 1, 'sjHostID' => 20 + $i * 7 % 40];
        // Two runs, one of them failed.
        foreach ([$snapin => $i % 2 ? 1 : -1, $snapin + 20 => 0] as $id => $code) {
            $tasks[] = [
                'stJobID' => $i + 1, 'stSnapinID' => $id, 'stCompleteDate' => $at($i), 'stReturnCode' => $code, 'stReturnDetails' => '',
            ];
        }
    }
    $tasks[] = ['stJobID' => 1, 'stSnapinID' => 40, 'stCompleteDate' => '2026-05-28 02:00:00', 'stReturnCode' => 9, 'stReturnDetails' => 'before-utc'];
    $add('snapinJobs', $jobs);
    $add('snapinTasks', $tasks);

    // 13 groups, and the graph names 10. The sizes of g11, g12 and the group
    // with id 99, which is deleted, are the smallest. Image 14 is in no group.
    // Image 1 is in two folded groups.
    $groups = $images = $assoc = [];
    foreach (range(1, 12) as $id) {
        $groups[] = ['ngID' => $id, 'ngName' => 3 === $id ? 'Other' : "g$id"];
    }
    $add('nfsGroups', $groups);
    foreach (range(1, 14) as $id) {
        $images[] = [
            'imageID' => $id, 'imageName' => 5 === $id ? 'Other' : "big & <$id>", 'imageServerSize' => 13 === $id ? 0 : $id * 1000,
            'imageDateTime' => $at($id), 'imageWimSourceID' => null,
        ];
    }
    // A part of image 1 is no image of its own.
    $images[] = ['imageID' => 15, 'imageName' => 'part', 'imageServerSize' => 0, 'imageDateTime' => $at(1), 'imageWimSourceID' => 1];
    $add('images', $images);
    foreach (range(3, 12) as $id) {
        $assoc[] = ['igaImageID' => $id, 'igaStorageGroupID' => $id - 2];
    }
    foreach ([[1, 11], [1, 12], [2, 12], [1, 99], [12, 1]] as [$image, $group]) {
        $assoc[] = ['igaImageID' => $image, 'igaStorageGroupID' => $group];
    }
    $add('imageGroupAssoc', $assoc);

    // --- The tools -----------------------------------------------------------

    $window = ['f' => 'YWJj', 'start' => '2026-05-25 00:00:00', 'end' => '2026-06-30 23:59:59'];
    $run = static function ($who, $class, $method, array $get, array $more = []) use ($pdo, $people) {
        return siteWalkRun(__FILE__, $pdo, $people[$who], [
            'kind' => 'page', 'class' => $class, 'method' => $method, 'lists' => [], 'get' => $get, 'zone' => 'America/Chicago',
        ] + $more);
    };
    // The tables of many links at once, in the order of the links.
    $tables = static function ($who, $class, array $gets) use ($run) {
        return json_decode($run($who, $class, 'reportRows', [], ['gets' => array_values($gets)])['body'], true) ?: [];
    };
    // The links of a page: [graph, series, label, count, the fields or null].
    $links = static function (array $page) {
        preg_match_all('~<script type="application/json" id="([\w-]+)-data">(.*?)</script>~s', $page['body'], $hits, PREG_SET_ORDER);
        $out = [];
        foreach ($hits as [, $id, $json]) {
            $chart = json_decode($json, true);
            foreach ($chart['series'] as $line => $series) {
                foreach ($series['data'] as $i => $count) {
                    $link = $series['links'][$i] ?? '';
                    $query = null;
                    if ('' !== $link) {
                        parse_str((string)parse_url($chart['url'] . $link, PHP_URL_QUERY), $query);
                    }
                    $out[] = [$id, $line, (string)$chart['labels'][$i], $count, $query];
                }
            }
        }
        return $out;
    };
    // The pane that opens, and the line above its table.
    $open = static function (array $page) {
        preg_match('~<div id="([\w-]+)" class="tab-pane fade show active"[^>]*>(.*)~s', $page['body'], $hit);
        preg_match('~^\s*(?:<div[^>]*>\s*)*<p><strong>(.*?)</strong> <a href="([^"]*)">Show all</a>~', $hit[2] ?? '', $line);
        return [$hit[1] ?? '', $line[1] ?? '', $line[2] ?? ''];
    };
    // What the browser sends for Show: the fields of the form.
    $submit = static function (array $page) {
        preg_match('~<form[^>]*data-report-window.*?</form>~s', call_user_func(['Initiator', 'sanitizeOutput'], $page['body']), $form);
        preg_match_all('~<input[^>]* name="(\w+)"[^>]* value="([^"]*)"~', $form[0] ?? '', $hits);
        return array_map(static function ($value) {
            return html_entity_decode($value, ENT_QUOTES, 'UTF-8');
        }, array_combine($hits[1], $hits[2]));
    };
    $count = static function ($class, array $table) {
        return Hardware_Report::class === $class ? (int)($table['recordsFiltered'] ?? -1) : count($table['data'] ?? []);
    };

    // --- 1. Each link of each graph, for each person -------------------------

    // report => [pane, graph => [the column that holds the part, the label of
    // the blank value]].
    $reports = [
        Imaging_Report::class => ['imaging-runs', ['imaging-per-day' => [], 'imaging-by-image' => ['imageName']]],
        Audit_Report::class => ['audit-report-events', [
            'audit-per-day' => [], 'audit-denied-per-day' => [], 'audit-by-type' => ['type', 'Unattributed'], 'audit-by-actor' => ['actor', 'Unattributed'],
        ]],
        Fleet_Report::class => ['fleet-report-hosts', ['fleet-age' => [], 'fleet-added' => []]],
        Hardware_Report::class => ['hardware-report-inventory', [
            'hardware-vendor' => ['sysman', 'Not reported'], 'hardware-model' => ['sysproduct', 'Not reported'],
            // The list writes the memory in another form.
            'hardware-memory' => [], 'hardware-cpu' => ['cpuversion'], 'hardware-recorded' => [],
        ]],
        Snapin_Report::class => ['snapin-report-runs', ['snapin-per-day' => [], 'snapin-failed-per-day' => [], 'snapin-failures' => ['snapin']]],
        Storage_Report::class => ['storage-report-images', [
            'storage-group' => [null, 'Unassigned'], 'storage-largest' => ['imageName'], 'storage-added' => [],
        ]],
    ];
    // The links of the administrator: [graph][label] => [count, fields, rows].
    // The label of a fold ends in *.
    $all = [];
    foreach ($reports as $class => [$pane, $graphs]) {
        $name = substr((string)strrchr($class, '\\'), 1);
        foreach (['admin', 'member', 'role', 'usergroup'] as $who) {
            $page = $run($who, $class, 'file', $window);
            $walk = array_values(array_filter($links($page), static function ($link) use ($t, $name, $who) {
                if (($link[3] > 0) !== (null !== $link[4])) {
                    $t->check("$name, $who: $link[0] $link[2] counts $link[3], and is " . (null === $link[4] ? 'no link' : 'a link'), false);
                }
                return null !== $link[4];
            }));
            $got = $tables($who, $class, array_merge([$window], array_column($walk, 4)));
            $whole = array_map('json_encode', $got[0]['data'] ?? []);
            $named = [];
            foreach ($walk as [, , $label, , $fields]) {
                if (isset($fields['part'])) {
                    $named[$fields['graph']][] = strtolower($label);
                }
            }
            $ids = [];
            foreach ($walk as $i => [$id, $line, $label, $number, $fields]) {
                $graph = $fields['graph'] ?? '';
                $ids[$graph] = true;
                $table = $got[$i + 1] ?? [];
                $rows = $table['data'] ?? [];
                $bytes = array_sum(array_map('intval', array_column($rows, 'bytes')));
                if ('storage-group' === $graph) {
                    $same = isset($fields['other']) || $number === $bytes;
                } elseif ('storage-largest' === $graph) {
                    $same = 1 === count($rows) && $number === $bytes;
                } else {
                    $same = $number === $count($class, $table);
                }
                $t->check("$name, $who: $graph $label is $number, and its link opens " . count($rows) . " rows ($bytes)", $same);
                $t->check(
                    "$name, $who: $graph $label opens rows of the unfiltered table",
                    [] === array_diff(array_map('json_encode', $rows), $whole)
                );
                [$column, $blank] = ($graphs[$graph] ?? []) + [null, null];
                if (null !== $column) {
                    $values = array_unique(array_map(static function ($row) use ($column, $blank) {
                        $value = trim((string)$row[$column]);
                        return strtolower('' === $value ? (string)$blank : $value);
                    }, $rows));
                    $t->check(
                        "$name, $who: $graph $label opens the rows of " . json_encode(array_values($values)),
                        isset($fields['other'])
                            ? [] !== $values && [] === array_intersect($values, $named[$graph])
                            : [strtolower($label)] === array_values($values)
                    );
                }
                if ('admin' === $who) {
                    $all[$graph][$label . (isset($fields['other']) ? '*' : '')] = [$number, $fields, $rows];
                }
            }
            $t->check(
                "$name, $who: each graph has links, got " . json_encode(array_keys($ids)),
                [] === array_diff(array_keys($graphs), array_keys($ids))
            );
        }
    }

    // --- 2. The parts that are easy to get wrong -----------------------------

    $t->check(
        '"Other" is the fold and also an image with that name',
        7 === ($all['imaging-by-image']['Other'][0] ?? null)
        && ['graph', 'part'] === array_slice(array_keys($all['imaging-by-image']['Other'][1]), -2)
        && 6 === ($all['imaging-by-image']['Other*'][0] ?? null)
    );
    foreach ([
        'imaging-by-image' => ['tie-a', 'tie-b'], 'audit-by-type' => ['tie-a', 'tie-b'], 'snapin-failures' => ['tie-a', 'tie-b'], 'hardware-vendor' => ['T8', 'T9'],
    ] as $graph => [$in, $out]) {
        $t->check(
            "$graph: a tie at the limit goes by the name",
            isset($all[$graph][$in], $all[$graph]['Other*']) && !isset($all[$graph][$out])
        );
    }
    $t->check(
        'a blank value in the fold is in its rows',
        in_array('', array_column($all['audit-by-type']['Other*'][2] ?? [], 'type'), true)
        && 2 === count(array_filter(array_column($all['hardware-vendor']['Other*'][2] ?? [], 'sysman'), static function ($value) {
            return '' === trim($value);
        }))
    );
    foreach (['audit-by-actor' => ['Unattributed', 20], 'hardware-model' => ['Not reported', 12]] as $graph => [$label, $number]) {
        $t->check(
            "$graph: $label has a link with an empty part, got " . json_encode($all[$graph][$label][1] ?? null),
            [$number, ''] === [$all[$graph][$label][0] ?? null, $all[$graph][$label][1]['part'] ?? null]
        );
    }
    $names = static function ($graph, $label) use (&$all) {
        $out = array_column($all[$graph][$label][2] ?? [], 'imageName');
        sort($out);
        return $out;
    };
    $t->check(
        'an image in two folded groups is one row, and an image in no group is none, got ' . json_encode($names('storage-group', 'Other*')),
        ['big & <1>', 'big & <2>'] === $names('storage-group', 'Other*')
    );
    $t->check(
        'a run over midnight is on the day it started only',
        in_array('over-midnight', array_column($all['imaging-per-day']['2026-06-24'][2] ?? [], 'hostName'), true)
        && !isset($all['imaging-per-day']['2026-06-25'])
    );
    foreach (['audit-per-day' => 'subject', 'audit-denied-per-day' => 'subject', 'snapin-per-day' => 'details', 'snapin-failed-per-day' => 'details'] as $graph => $column) {
        $t->check(
            "$graph: a row from before the UTC boundary is on its own day",
            1 === count($all[$graph]['2026-05-28'][2] ?? [])
            && false !== strpos($all[$graph]['2026-05-28'][2][0][$column], 'before-utc')
        );
    }
    $t->check('fleet-age: each bucket has hosts', 5 === count($all['fleet-age'] ?? []));
    $chart = [];
    foreach ($links($run('admin', Storage_Report::class, 'file', $window)) as [$id, , $label, $number]) {
        $chart[$id][$label] = $number;
    }
    $t->check('storage-largest: one bar for each image, by its name', 10 === count($chart['storage-largest'] ?? []) && 5000 === $chart['storage-largest']['Other']);

    // --- 3. What a URL can hold ----------------------------------------------

    foreach ($reports as $class => [$pane, $graphs]) {
        $name = substr((string)strrchr($class, '\\'), 1);
        $first = (string)array_key_first(array_filter($graphs, static function ($about) {
            return [] !== $about;
        }) ?: ['fleet-age' => 1]);
        $days = array_values(array_filter(array_keys($graphs), static function ($id) {
            return 1 === preg_match('/per-day|added|recorded/', $id);
        }));
        $unfiltered = [
            'no graph' => ['part' => 'x'], 'an unknown graph' => ['graph' => 'nope', 'part' => 'x'], 'a graph alone' => ['graph' => $first],
            // What filter_input() gives for ?graph[]= and ?part[]=.
            'an array as graph' => ['graph' => false, 'part' => 'x'], 'an array as part' => ['graph' => $first, 'part' => false],
            'other=2' => ['graph' => $first, 'other' => '2'], 'an array as other' => ['graph' => $first, 'other' => false],
        ];
        $empty = [
            'a part that is not there' => ['graph' => $first, 'part' => 'no such part'],
            'markup' => ['graph' => $first, 'part' => '"><script>alert(1)</script>'],
        ];
        foreach ($days as $day) {
            foreach (['2026-13-45', '2026-6-10', '2026-06-10x', '', '2026-05-24', '2026-07-01', '0'] as $part) {
                $empty["$day $part"] = ['graph' => $day, 'part' => $part];
            }
            $empty["$day other=1"] = ['graph' => $day, 'other' => '1'];
            $empty["$day other=1 with a part"] = ['graph' => $day, 'other' => '1', 'part' => '2026-06-10'];
        }
        foreach (array_intersect(['fleet-age', 'storage-largest', 'hardware-memory'], array_keys($graphs)) as $flat) {
            $empty["$flat other=1"] = ['graph' => $flat, 'other' => '1'];
        }
        if (Fleet_Report::class === $class) {
            foreach (['5', '-1', '00', '1.0', ' 1', ''] as $part) {
                $empty["bucket '$part'"] = ['graph' => 'fleet-age', 'part' => $part];
            }
        }
        $gets = [$window];
        foreach ($unfiltered + $empty as $fields) {
            $gets[] = $fields + $window;
        }
        $got = $tables('admin', $class, $gets);
        $whole = $count($class, $got[0] ?? []);
        foreach (array_keys($unfiltered + $empty) as $i => $label) {
            $want = isset($unfiltered[$label]) ? $whole : 0;
            $number = $count($class, $got[$i + 1] ?? ['recordsFiltered' => -1, 'data' => [1, 2, 3]]);
            $t->check("$name: $label gives $want rows, got $number", $want === $number && $whole > 0);
        }
        // The page says no error, and prints the value escaped.
        $page = $run('admin', $class, 'file', $empty['markup'] + $window);
        $t->check(
            "$name: markup in a part is escaped, and opens the table",
            $pane === $open($page)[0]
            && false !== strpos($open($page)[1], ': &quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;.')
            && false === strpos($page['body'], '"><script>alert(1)')
            && false === strpos($page['body'], 'FATAL')
        );
    }
    $page = $window + ['graph' => 'audit-by-type'];
    [$fold, $both, $tile, $wins] = $tables('admin', Audit_Report::class, [
        $page + ['other' => '1'], $page + ['other' => '1', 'part' => 'login'],
        $window + ['show' => 'failed', 'graph' => 'nope', 'part' => 'x'], $page + ['part' => 'login', 'show' => 'failed'],
    ]) + [[], [], [], []];
    $t->check('other=1 wins over a part', [] !== $fold['data'] && $fold === $both);
    $t->check('show stays on when the graph filter is not', ['failed'] === array_values(array_unique(array_column($tile['data'], 'outcome'))));
    $t->check('and is ignored when it is', $all['audit-by-type']['login'][0] === count($wins['data']));

    // --- 4. The page of a filter ---------------------------------------------

    foreach ([
        [Imaging_Report::class, ['graph' => 'imaging-by-image', 'other' => '1'], 'Runs by image: Other', 'runs'],
        [Imaging_Report::class, ['graph' => 'imaging-per-day', 'part' => '2026-06-10'], 'Runs per day: 2026-06-10', 'runs'],
        [Audit_Report::class, ['graph' => 'audit-by-actor', 'part' => ''], 'Events by account: Unattributed', 'events'],
        [Audit_Report::class, ['graph' => 'audit-denied-per-day', 'part' => '2026-06-10'], 'Events per day: Refused, 2026-06-10', 'events'],
        [Audit_Report::class, ['graph' => 'audit-per-day', 'part' => '2026-06-10'], 'Events per day: Events, 2026-06-10', 'events'],
        [Fleet_Report::class, ['graph' => 'fleet-age', 'part' => '2'], 'Time since last imaged: 31 to 90 days', 'hosts'],
        [Hardware_Report::class, ['graph' => 'hardware-cpu', 'part' => 'Xeon(R) CPU           E5620  @ 2.40GHz'], 'Processors: Xeon(R) CPU           E5620  @ 2.40GHz', 'inventory'],
        [Hardware_Report::class, ['graph' => 'hardware-model', 'part' => 'X&amp;1'], 'Models: X&amp;1', 'inventory'],
        [Snapin_Report::class, ['graph' => 'snapin-failures', 'part' => 's1'], 'Failures by snapin: s1', 'runs'],
        [Storage_Report::class, ['graph' => 'storage-group', 'part' => ''], 'Allocated bytes per storage group: Unassigned', 'images'],
    ] as [$class, $fields, $label, $show]) {
        $page = $run('admin', $class, 'file', $fields + $window);
        [$pane, $line, $way] = $open($page);
        $t->check("$label: the page names the filter, got $line", $reports[$class][0] === $pane && "Filter: $label." === $line);
        parse_str((string)parse_url(html_entity_decode($way), PHP_URL_QUERY), $out);
        $t->check(
            "$label: Show all has the dates and no filter",
            ['node' => 'report', 'sub' => 'file', 'show' => $show] + $window == $out
        );
        $sent = $submit($page);
        $keep = 1 === preg_match('/per-day/', $fields['graph']) ? [] : $fields;
        $t->check(
            "$label: new dates " . ([] === $keep ? 'drop a day' : 'keep the filter') . ', sent ' . json_encode($sent),
            isset($sent['start'], $sent['end'])
            && $keep == array_intersect_key($sent, array_flip(['graph', 'part', 'other', 'show']))
        );
        // The file has the heading and the rows of the table.
        $csv = trim($run('admin', $class, 'exportAll', $fields + $window)['body']);
        $file = array_map('str_getcsv', explode("\n", $csv));
        $rows = $tables('admin', $class, [$fields + $window])[0]['data'] ?? [];
        $t->check("$label: the export has the " . count($rows) . ' rows of the table', [] !== $rows && count($rows) + 1 === count($file));
    }

    // --- 5. Past the row limit -----------------------------------------------

    // Newer than every other failure, so a filter after the limit loses those.
    $jobs = $tasks = [];
    for ($i = 1; $i <= SnapinStats::MAX_ROWS + 1; $i++) {
        $jobs[] = ['sjID' => 10000 + $i, 'sjHostID' => 20];
        $tasks[] = ['stJobID' => 10000 + $i, 'stSnapinID' => 1, 'stCompleteDate' => '2026-06-27 15:00:00', 'stReturnCode' => 1, 'stReturnDetails' => ''];
    }
    $add('snapinJobs', $jobs);
    $add('snapinTasks', $tasks);
    foreach (['admin', 'member'] as $who) {
        $counts = [];
        foreach ($links($run($who, Snapin_Report::class, 'file', $window)) as [, , $label, $number, $fields]) {
            $counts[$fields['graph'] ?? ''][$label] = [$number, $fields];
        }
        foreach ([
            ['snapin-failures', 's1', true], ['snapin-failures', 's2', false], ['snapin-failed-per-day', '2026-06-27', true],
            ['snapin-per-day', '2026-06-27', true], ['snapin-failed-per-day', '2026-06-14', false],
        ] as [$graph, $label, $cut]) {
            [$number, $fields] = $counts[$graph][$label] ?? [0, []];
            $table = $tables($who, Snapin_Report::class, [$fields])[0] ?? [];
            $page = $run($who, Snapin_Report::class, 'file', $fields)['body'];
            $t->check(
                "$who: $graph $label counts $number, opens " . count($table['data'] ?? []) . ' and is ' . ($cut ? '' : 'not ') . 'cut',
                $number > ($cut ? SnapinStats::MAX_ROWS : 0)
                && min($number, SnapinStats::MAX_ROWS) === count($table['data'] ?? [])
                && $cut === $table['truncated']
                && $cut === (false !== strpos($page, 'More than 5,000 rows'))
            );
        }
        $t->check("$who: with no filter the runs are cut", true === ($tables($who, Snapin_Report::class, [$window])[0]['truncated'] ?? null));
    }

    $t->finish();
}
