<?php
/**
 * A report token works for the task that holds it, also when the host has
 * another active task (#4576).
 *
 * THE RISK. A host can have two active tasks. The lookup takes the first one by
 * name, and ReportToken::refusal() compared the token with that one only. So
 * each report of the running task was refused when the other one sorted first.
 *
 * WHAT THIS DRIVES. Each service that checks the token, in a php-cgi child
 * against real tables:
 *   - two active tasks, in both orders: the report is stored, for the task that
 *     holds the token;
 *   - one task: as before;
 *   - the token of a canceled or a completed task or of a task of another host,
 *     a wrong token, no token and the stored hash itself: nothing is stored,
 *     with the same answers as before;
 *   - a hash that cannot be read: nothing is stored;
 *   - progress.php: a taskid and a token of two different tasks store no size.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The scratch database is per run: efdBoot() names it with
 * getmypid().
 *
 * Usage: php tests/report-token-names-its-task-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP a report token names its task: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:45:76:00:00:01';

// ---------------------------------------------------------------- child mode
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('report-token-names-its-task-child');
    $link = efdConnect((string)getenv('RTN_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('RTN_DB'));
    FogTestHarness::markVerdict();
    $page = $_GET['case'];
    // The whole script. Only its boot is done already, above.
    $boot = "require '../commons/base.inc.php';";
    $src = (string)file_get_contents(dirname(__DIR__) . "/packages/web/service/$page");
    if (1 !== substr_count($src, $boot)) {
        echo "$page has no boot line to replace";
        exit;
    }
    // php-cgi answers null to filter_input(INPUT_SERVER). Apache and FPM do not.
    eval('?>' . str_replace(
        [$boot, "filter_input(INPUT_SERVER, 'REMOTE_ADDR')"],
        ['', "\$_SERVER['REMOTE_ADDR']"],
        $src
    ));
    exit;
}

// ----------------------------------------------------------------------- test
$pdo = efdBoot('reporttoken');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the task of a report token did not run');
    $t->skip('no php-cgi binary');
}
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed', 7 => 'No Report'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
foreach ([1 => 'type=down', 2 => 'type=up', 12 => '', 25 => 'mode=sbenroll', 27 => 'mode=perftest',
    28 => 'mode=diskdiag', 29 => 'mode=fwinventory', 31 => 'mode=netdiscovery'] as $id => $args) {
    $pdo->exec(
        "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES ($id, 'type $id', 'x', '$args')"
    );
}
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
// fossecrets.php answers nothing without an allowed source.
$pdo->exec(
    'INSERT INTO `globalSettings` (`settingKey`, `settingValue`)'
    . " VALUES ('FOG_HOSTKEY_ALLOWED_SOURCES', '10.9.0.7')"
);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . MAC . "', '1'), (2, '02:45:76:00:00:02', '1')"
);

const QUEUED = 1;
const RUNS = 3;
const COMPLETE = 4;
const CANCELED = 5;
const TABLES = [
    'tasks', 'hosts', 'images', 'inventory', 'hostPerfTests', 'hostDiskHealth', 'hostFirmware', 'hostNetworkNeighbor'
];
// The report token of a task.
$token = static function (int $id): string {
    return hash('sha256', "the report token of task $id");
};
// The tasks of a case: id => columns. A row that names no host is of host 1.
$fresh = static function (array $tasks) use ($pdo, $token): void {
    foreach (TABLES as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    // Old hosts: inventory.php takes a post with no token from a new one.
    $pdo->exec(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostCreateDate`)'
        . " VALUES (1, 'h1', '2026-01-01 00:00:00'), (2, 'h2', '2026-01-01 00:00:00')"
    );
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`)'
        . " VALUES (1, 'image1', 'image1', 1, 9), (2, 'image2', 'image2', 1, 9)"
    );
    foreach ($tasks as $id => $row) {
        $row += [
            'taskID' => $id, 'taskName' => "t$id", 'taskHostID' => 1, 'taskImageID' => 1, 'taskBootIP' => '10.9.0.7',
            'taskReportTokenHash' => hash('sha256', $token($id))
        ];
        $pdo->prepare(
            'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    }
};
$stored = static function () use ($pdo): array {
    $all = [];
    foreach (TABLES as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$row = static function (int $id) use ($pdo): array {
    return (array)$pdo->query("SELECT * FROM `tasks` WHERE `taskID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$column = static function (string $sql) use ($pdo): array {
    return array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
// What FOS posts to each script.
$posts = [
    'perftest.php' => [
        'disk' => '/dev/nvme0n1', 'diskmbps' => '1800', 'netmbps' => '110', 'cpumbps' => '650', 'ratio' => '250',
        'format' => 'zstd', 'sample' => base64_encode('win11/d1p2.img'), 'bottleneck' => 'network',
        'kernel' => '6.18.59', 'initversion' => '20261027'
    ],
    'diskhealth.php' => [
        'disk' => '/dev/nvme0n1', 'source' => 'diagnostics', 'result' => 'passed', 'model' => 'Samsung SSD 980 PRO 1TB',
        'serial' => 'S5GXNX0T123456A', 'firmware' => '5B2QGXA7', 'wwn' => '0x002538b1234567ab', 'protocol' => 'NVMe',
        'sizebytes' => '1000204886016', 'tempc' => '38', 'wearpct' => '3', 'mediaerrors' => '0', 'reallocated' => '',
        'pending' => '', 'poweronhours' => '4210', 'selftest' => 'passed'
    ],
    'firmware.php' => ['firmware' => base64_encode((string)json_encode(['Devices' => [[
        'Name' => 'Dock', 'DeviceId' => sprintf('%040x', 1), 'Vendor' => 'ACME', 'Version' => '1.0',
        'Plugin' => 'uefi_capsule', 'Guid' => ['guid-0'], 'Flags' => ['updatable']
    ]]]))],
    'netdiscovery.php' => ['netdiscovery' => base64_encode((string)json_encode(['Interfaces' => [[
        'Name' => 'eth0', 'Mac' => '52:54:00:24:77:01', 'SpeedMbps' => null, 'Duplex' => 'full', 'Neighbors' => []
    ]]]))],
    'secureboot.report.php' => ['result' => 'db', 'cert' => str_repeat('ab', 32)],
    'inventory.php' => ['sysman' => base64_encode('ACME')],
    'fossecrets.php' => [],
    'progress.php' => ['status' => base64_encode(' 13.11GB@00:10@00:20@1G@2G@50@47458910208')]
];
$send = static function (string $page, array $more) use ($database, $posts): array {
    $env = [
        'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'RTN_DB' => $database,
        'REMOTE_ADDR' => '10.9.0.7'
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $got = problemCgi(__FILE__, $page, $env, http_build_query($more + ['mac' => MAC] + $posts[$page]));
    $got['body'] = trim($got['body']);
    return $got;
};
$seen = static function (array $got): string {
    return ' ' . json_encode([$got['status'], $got['body']]) . substr($got['log'], -300);
};

// page => [type of the task, the answer, what is stored for task 83, the
// answers to a wrong token when the task sorts first and when it does not]
$pages = [
    'perftest.php' => [27, '##', static function () use ($column): bool {
        return ['83'] === $column('SELECT `hptTaskID` FROM `hostPerfTests`');
    }, 'The report token does not match', 'No active Performance Test task for this host'],
    'diskhealth.php' => [28, '##', static function () use ($column): bool {
        return ['83'] === $column('SELECT `hdhTaskID` FROM `hostDiskHealth`');
    }, '##', '##'],
    'firmware.php' => [29, '##', static function () use ($column): bool {
        return ['1'] === $column('SELECT `hfHostID` FROM `hostFirmware`');
    }, '##', '##'],
    'netdiscovery.php' => [31, '##', static function () use ($column): bool {
        return ['1'] === $column('SELECT `hnnHostID` FROM `hostNetworkNeighbor`');
    }, '##', '##'],
    'secureboot.report.php' => [25, '##ok', static function () use ($column): bool {
        return ['db'] === $column('SELECT `hostSBEnrollVia` FROM `hosts` WHERE `hostID` = 1');
    }, '##notoken', '##notasking'],
    'inventory.php' => [1, 'Done', static function () use ($column): bool {
        return ['ACME'] === $column('SELECT `iSysman` FROM `inventory` WHERE `iHostID` = 1');
    }, 'The report token does not match', 'The report token does not match'],
    'fossecrets.php' => [1, '', static function () use ($row): bool {
        return '1' === (string)$row(83)['taskSecretsServed'];
    }, '', ''],
    'progress.php' => [2, '', static function () use ($column): bool {
        return ['47458910208:'] === $column('SELECT `imageSize` FROM `images` WHERE `imageID` = 1');
    }, '', ''],
];
foreach ($pages as $page => [$typeID, $answer, $worked, $wrongFirst, $wrongSecond]) {
    $progress = 'progress.php' === $page;
    // progress.php takes its task from the number, and the token must agree.
    $named = $progress ? ['taskid' => '83'] : [];
    $fresh([83 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID]]);
    $got = $send($page, $named + ['fogreporttoken' => $token(83)]);
    $t->check("$page, one task: stored as before" . $seen($got), $answer === $got['body'] && $worked());

    foreach (['first' => 'a', 'second' => 'z'] as $place => $name) {
        $what = "$page, two active tasks, 83 sorts $place";
        $tasks = [
            81 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID],
            82 => ['taskStateID' => CANCELED, 'taskTypeID' => $typeID],
            83 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID, 'taskName' => $name],
            // Another image, so that a mix is seen.
            84 => ['taskStateID' => QUEUED, 'taskTypeID' => 12, 'taskName' => 'm', 'taskImageID' => 2],
            85 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID, 'taskHostID' => 2]
        ];
        foreach (['another token' => [], 'no token' => ['taskReportTokenHash' => '']] as $has => $over) {
            $fresh([84 => $over + $tasks[84]] + $tasks);
            $others = [$row(81), $row(82), $row(84), $row(85)];
            $got = $send($page, $named + ['fogreporttoken' => $token(83)]);
            $t->check("$what, 84 has $has: stored for 83" . $seen($got), $answer === $got['body'] && $worked());
            $t->check("$what, 84 has $has: no other task changes", $others === [$row(81), $row(82), $row(84), $row(85)]);
        }
        $bad = [
            'the token of a completed task' => $token(81),
            'the token of a canceled task' => $token(82),
            'the token of a task of another host' => $token(85),
            'a wrong token' => str_repeat('0', 64),
            'uppercase hex' => strtoupper($token(83)),
            'the stored hash itself' => hash('sha256', $token(83)),
            'an empty token' => ''
        ];
        // The progress fields need no token, so progress.php writes the task.
        $kept = static function () use ($progress, $stored): array {
            return array_diff_key($stored(), $progress ? ['tasks' => 0] : []);
        };
        foreach ($bad as $which => $value) {
            $fresh($tasks);
            $before = $kept();
            $got = $send($page, $named + ['fogreporttoken' => $value]);
            $t->check("$what, $which: nothing is stored" . $seen($got), $before === $kept());
            if ('a wrong token' === $which) {
                $t->check(
                    "$what, $which: the answer as before",
                    ('first' === $place ? $wrongFirst : $wrongSecond) === $got['body']
                    && ('firmware.php' === $page ? 403 : 200) === $got['status']
                );
            }
        }
        // No task was given a token: an empty one matches nothing.
        $none = ['taskReportTokenHash' => ''];
        $fresh([83 => $none + $tasks[83], 84 => $none + $tasks[84]]);
        $before = $kept();
        $send($page, $named + ['fogreporttoken' => '']);
        $t->check("$what, no task has a token, an empty token: nothing is stored", $before === $kept());
        // A read that fails refuses.
        $fresh($tasks);
        $before = $kept();
        $pdo->exec("ALTER TABLE `tasks` CHANGE `taskReportTokenHash` `gone` char(64) NOT NULL DEFAULT ''");
        $send($page, $named + ['fogreporttoken' => $token(83)]);
        $pdo->exec("ALTER TABLE `tasks` CHANGE `gone` `taskReportTokenHash` char(64) NOT NULL DEFAULT ''");
        $t->check("$what, the hash cannot be read: nothing is stored", $before === $kept());
    }
}

// ------------- progress.php, two captures: the number and the token disagree
foreach (['a', 'z'] as $name) {
    foreach (['the number names 83, the token 84' => ['taskid' => '83'], 'no number' => []] as $what => $named) {
        $fresh([
            83 => ['taskStateID' => RUNS, 'taskTypeID' => 2, 'taskName' => $name],
            84 => ['taskStateID' => RUNS, 'taskTypeID' => 2, 'taskName' => 'm', 'taskImageID' => 2]
        ]);
        // Without a number the progress is that of the first task by name.
        $other = [] === $named && 'z' === $name ? 83 : 84;
        $send('progress.php', $named + ['fogreporttoken' => $token($other)]);
        $t->check(
            "progress.php, two captures, 83 is $name, $what: no size is stored",
            ['', ''] === $column('SELECT `imageSize` FROM `images`')
        );
        $t->check(
            "progress.php, two captures, 83 is $name, $what: the progress is stored",
            50 === (int)$row([] === $named && 'z' === $name ? 84 : 83)['taskPCT']
        );
    }
}

$t->finish();
