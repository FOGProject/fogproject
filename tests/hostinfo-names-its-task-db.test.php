<?php
/**
 * hostinfo.php answers for the task that the machine names, and the firmware
 * cache finds a firmware task that does not sort first (#4587).
 *
 * THE RISK. A host can have two active tasks. Both pages took the first one by
 * name. A deploy that asked again for its content values then got the ones of
 * the other task, and the token of that task was replaced. A Firmware Update
 * got a 404 for each file when another task sorted first.
 *
 * WHAT THIS DRIVES. The two services, each in a php-cgi child against real
 * tables:
 *   - two active tasks, in both orders: the reply is for the named one, and only
 *     that one changes;
 *   - no number, an empty one: the first one by name, as before;
 *   - type=down or type=up, as a debug task sends it: the deploy or the capture,
 *     also when a snapin task sorts first;
 *   - the number of a canceled or a completed task, of a task of another host,
 *     or no number at all: refused, no task changes, and the key of the host is
 *     used up;
 *   - a wrong key with a good or a bad number: the same answer as before;
 *   - the firmware cache: the files open for a firmware task in progress, in
 *     both orders, and for no other task, state or host. The approval check
 *     holds beside a dbx task.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The scratch database is per run: efdBoot() names it with
 * getmypid().
 *
 * Usage: php tests/hostinfo-names-its-task-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hostinfo names its task: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:45:87:00:00:01';

// ---------------------------------------------------------------- child mode
if ('cli' !== PHP_SAPI) {
    // Before the harness boots, so init.php keeps this base directory.
    define('FOG_BASE_DIR', (string)getenv('HNT_BASE'));
    FogTestHarness::boot('hostinfo-names-its-task-child');
    $link = efdConnect((string)getenv('HNT_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('HNT_DB'));
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', $_SERVER['REMOTE_ADDR']);
    $DB = FogTestHarness::getStatic('FOGBase', 'DB');
    $HookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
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
$pdo = efdBoot('hostinfotask');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the task of a hostinfo request did not run');
    $t->skip('no php-cgi binary');
}
$base = (string)tempnam(sys_get_temp_dir(), 'hnt-');
unlink($base);
mkdir("$base/firmware", 0700, true);
register_shutdown_function(static function () use ($base) {
    foreach (["$base/firmware", "$base/sessions"] as $dir) {
        array_map('unlink', array_filter((array)glob("$dir/*"), 'is_file'));
        @rmdir($dir);
    }
    @rmdir($base);
});
const CAB = '3f1c9e-KIOXIA_AGGA4104.cab';
const CABBYTES = 'the firmware file';
file_put_contents("$base/firmware/" . CAB, CABBYTES);

$pdo->exec("SET SESSION sql_mode = ''");
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed', 7 => 'No Report'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
foreach ([1 => 'type=down', 12 => '', 15 => 'type=down mode=debug', 16 => 'type=up mode=debug',
    29 => 'mode=fwinventory', 30 => 'mode=fwupdate', 32 => 'mode=dbxupdate'] as $id => $args) {
    $pdo->exec(
        "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES ($id, 'type $id', 'x', '$args')"
    );
}
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . ' `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`)'
    . " VALUES (1, 'node1', 1, '1', '/images', '/images', '10.9.0.1', 'u', 'p', 10, '1')"
);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`)'
    . " VALUES (1, 'image1', 'image1', 1, 9), (2, 'image2', 'image2', 1, 9)"
);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1)');
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . MAC . "', '1'), (2, '02:45:87:00:00:02', '1')"
);

const QUEUED = 1;
const RUNS = 3;
const COMPLETE = 4;
const CANCELED = 5;
const KEY = 'the key of the host';
const GONE = 'The task this machine started is no longer active.';
// The tasks of a case: id => columns. A row that names no host is of host 1.
$fresh = static function (array $tasks) use ($pdo): void {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `hosts`');
    $pdo->prepare(
        'INSERT INTO `hosts` (`hostID`, `hostName`, `hostCreateDate`, `hostInfoKey`, `hostInfoLock`, `hostInfoLockTime`)'
        . " VALUES (1, 'h1', '2026-01-01 00:00:00', ?, 1, ?), (2, 'h2', '2026-01-01 00:00:00', '', 0, 0)"
    )->execute([hash('sha256', KEY), time()]);
    foreach ($tasks as $id => $row) {
        $row += [
            'taskID' => $id, 'taskName' => "t$id", 'taskHostID' => 1, 'taskImageID' => 1, 'taskNFSGroupID' => 1,
            'taskNFSMemberID' => 1, 'taskReportTokenHash' => hash('sha256', "the token of an earlier boot $id")
        ];
        $pdo->prepare(
            'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    }
};
$rows = static function (int ...$without) use ($pdo): array {
    $all = $pdo->query('SELECT * FROM `tasks` ORDER BY `taskID`')->fetchAll(\PDO::FETCH_ASSOC);
    return array_values(array_filter($all, static function ($row) use ($without) {
        return !in_array((int)$row['taskID'], $without, true);
    }));
};
$locked = static function () use ($pdo): bool {
    return 1 === (int)$pdo->query('SELECT `hostInfoLock` FROM `hosts` WHERE `hostID` = 1')->fetchColumn();
};
$send = static function (string $page, array $query, array $post = []) use ($database, $base): array {
    $env = [
        'REQUEST_METHOD' => [] === $post ? 'GET' : 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'HNT_DB' => $database, 'HNT_BASE' => $base, 'REMOTE_ADDR' => '10.9.0.7',
        'QUERY_STRING' => http_build_query(['case' => $page] + $query)
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    return problemCgi(__FILE__, $page, $env, http_build_query($post));
};
// One request as FOS sends it. The answer: the body, and the settings in it.
$ask = static function (array $more, string $key = KEY) use ($send): array {
    $got = $send('hostinfo.php', [], $more + ['mac' => MAC, 'hosttoken' => $key, 'taskinfo' => '1', 'content' => '1', 'report' => '1']);
    preg_match_all("/ && export (\w+)='(.*)'$/m", $got['body'], $set);
    return [trim($got['body']), array_combine($set[1], $set[2]), substr($got['log'], -300)];
};

// --------------------------------------------------------------- hostinfo.php
foreach (['first' => 'a', 'second' => 'z'] as $place => $name) {
    $tasks = [
        81 => ['taskStateID' => COMPLETE, 'taskTypeID' => 1],
        82 => ['taskStateID' => CANCELED, 'taskTypeID' => 1],
        83 => ['taskStateID' => RUNS, 'taskTypeID' => 1, 'taskName' => $name],
        84 => ['taskStateID' => QUEUED, 'taskTypeID' => 1, 'taskName' => 'm', 'taskImageID' => 2],
        85 => ['taskStateID' => RUNS, 'taskTypeID' => 1, 'taskHostID' => 2]
    ];
    // what => [the fields, the task of the reply]
    $byName = 'first' === $place ? 83 : 84;
    foreach ([
        'the number of 83' => [['taskid' => '83'], 83],
        'the number of 84' => [['taskid' => '84'], 84],
        'no number' => [[], $byName],
        'an empty number' => [['taskid' => ''], $byName]
    ] as $what => [$more, $want]) {
        $what = "hostinfo, 83 sorts $place, $what";
        $fresh($tasks);
        $others = $rows($want);
        [$body, $set, $log] = $ask($more);
        $t->check(
            "$what: the settings of $want " . substr($body, 0, 200) . $log,
            [(string)$want, 'image' . ($want - 82), 'image' . ($want - 82)]
            === [$set['fogtaskid'] ?? '', $set['imagepath'] ?? '', $set['img'] ?? '']
        );
        $t->check("$what: no other task changes", $others === $rows($want));
        $mine = array_column($rows(), null, 'taskID')[$want];
        $t->check(
            "$what: the report token is of $want, and the boot address too",
            hash('sha256', $set['fogreporttoken'] ?? '') === $mine['taskReportTokenHash'] && '10.9.0.7' === $mine['taskBootIP']
        );
    }
    // Another computer that boots the task first keeps it.
    $fresh([83 => ['taskBootIP' => '10.9.0.99'] + $tasks[83]] + $tasks);
    $ask(['taskid' => '83']);
    $t->check(
        "hostinfo, 83 sorts $place: a number does not take over the boot address",
        '10.9.0.99' === array_column($rows(), null, 'taskID')[83]['taskBootIP']
    );
    foreach (['81' => 'a completed task', '82' => 'a canceled task', '85' => 'a task of another host',
        '99' => 'no task', '0' => 'no task', '83 x' => 'no number', '083' => 'another form of the number'] as $id => $what) {
        $what = "hostinfo, 83 sorts $place, $id is $what";
        $fresh($tasks);
        $before = $rows();
        [$body, , $log] = $ask(['taskid' => (string)$id]);
        $t->check("$what: refused " . substr($body, 0, 200) . $log, GONE === $body);
        $t->check("$what: no task changes", $before === $rows());
        $t->check("$what: the key is used up", !$locked());
    }
    foreach (['83', '85'] as $id) {
        $fresh($tasks);
        $before = $rows();
        [$body] = $ask(['taskid' => $id], 'a wrong key');
        $t->check(
            "hostinfo, 83 sorts $place, a wrong key with $id: the answer as before",
            'Invalid token passed for host' === $body && $before === $rows() && $locked()
        );
    }
}
// A debug task sends its type and no number, as its check-in does. The snapin
// task sorts first.
$tasks = [
    83 => ['taskStateID' => RUNS, 'taskTypeID' => 15, 'taskName' => 'm'],
    84 => ['taskStateID' => RUNS, 'taskTypeID' => 16, 'taskName' => 'z', 'taskImageID' => 2],
    86 => ['taskStateID' => QUEUED, 'taskTypeID' => 12, 'taskName' => 'a']
];
foreach (['down' => 83, 'up' => 84] as $type => $want) {
    $what = "hostinfo, a snapin task sorts first, type=$type";
    $fresh($tasks);
    $others = $rows($want);
    [$body, $set, $log] = $ask(['type' => $type]);
    $t->check(
        "$what: the settings of $want " . substr($body, 0, 200) . $log,
        [(string)$want, 'image' . ($want - 82), $type] === [$set['fogtaskid'] ?? '', $set['img'] ?? '', $set['type'] ?? '']
    );
    $t->check("$what: no other task changes", $others === $rows($want));
    $mine = array_column($rows(), null, 'taskID')[$want];
    $t->check("$what: the report token is of $want", hash('sha256', $set['fogreporttoken'] ?? '') === $mine['taskReportTokenHash']);
    $fresh([86 => $tasks[86]]);
    $before = $rows();
    $t->check("$what, no such task: refused, no task changes", 'Invalid tasking!' === $ask(['type' => $type])[0] && $before === $rows());
}
$fresh([81 => ['taskStateID' => COMPLETE, 'taskTypeID' => 1]]);
$t->check('hostinfo, no active task: the answer as before', 'Invalid tasking!' === $ask(['taskid' => '81'])[0]);

// A USB boot has no kernel line of the boot menu. So the reply says that a
// person started the capture there, and FOS holds after an error (#4495).
$pdo->exec('DELETE FROM `clientCaptureRequests`');
$pdo->exec(
    'INSERT INTO `clientCaptureRequests` (`ccToken`, `ccHost`, `ccUser`, `ccSelection`, `ccExpires`, `ccTask`)'
    . " VALUES ('" . str_repeat('a', 64) . "', 1, 1, 'x', '2030-01-01 00:00:00', 84)"
);
foreach ([84 => '84', 87 => null] as $id => $want) {
    $fresh([$id => ['taskStateID' => RUNS, 'taskTypeID' => 16, 'taskImageID' => 2]]);
    [$body, $set, $log] = $ask(['captureos' => '1']);
    $t->check(
        "hostinfo, capture $id: " . (null === $want ? 'a capture from the web page does not hold ' : 'a capture from the boot menu holds ')
        . substr($body, 0, 200) . $log,
        (string)$id === ($set['fogtaskid'] ?? '') && $want === ($set['clientcapture'] ?? null)
    );
}

// --------------------------------------------------------- firmware-cache.php
$file = ['mac' => MAC, 'file' => CAB, 'sha256' => hash('sha256', CABBYTES)];
$opens = static function (array $tasks) use ($fresh, $send, $file): bool {
    $fresh($tasks);
    $got = $send('firmware-cache.php', $file);
    return 200 === $got['status'] && CABBYTES === $got['body'];
};
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_FIRMWARE_APPROVAL', 'off')");
$other = ['taskStateID' => QUEUED, 'taskTypeID' => 12, 'taskName' => 'm'];
foreach (['first' => 'a', 'second' => 'z'] as $place => $name) {
    $mine = ['taskStateID' => RUNS, 'taskName' => $name];
    foreach (['a Firmware Update' => ['taskTypeID' => 30], 'a dbx update' => ['taskTypeID' => 32],
        'a deploy with firmware first' => ['taskTypeID' => 1, 'taskFirmwareFirst' => '1']] as $what => $type) {
        $t->check("firmware cache, $what sorts $place: the file", $opens([83 => $mine + $type, 84 => $other]));
        $t->check(
            "firmware cache, $what sorts $place, beside a task in progress: the file",
            $opens([83 => $mine + $type, 84 => ['taskStateID' => RUNS] + $other])
        );
        foreach (['queued' => ['taskStateID' => QUEUED], 'completed' => ['taskStateID' => COMPLETE],
            'canceled' => ['taskStateID' => CANCELED], 'of another host' => ['taskHostID' => 2]] as $how => $over) {
            $t->check(
                "firmware cache, $what sorts $place and is $how: refused",
                !$opens([83 => $over + $mine + $type, 84 => ['taskStateID' => RUNS] + $other])
            );
        }
    }
    foreach (['a deploy' => 1, 'all snapins' => 12, 'a firmware inventory' => 29] as $what => $type) {
        $t->check(
            "firmware cache, $what sorts $place beside a snapin task: refused",
            !$opens([83 => $mine + ['taskTypeID' => $type], 84 => ['taskStateID' => RUNS] + $other])
        );
    }
}
// Approval is required, and nobody approved this file.
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = 'required' WHERE `settingKey` = 'FOG_FIRMWARE_APPROVAL'");
$dbx = ['taskStateID' => RUNS, 'taskTypeID' => 32, 'taskName' => 'm'];
$t->check('firmware cache, approval required, a dbx update alone: the file, as before', $opens([84 => $dbx]));
foreach (['a', 'z'] as $name) {
    $update = ['taskStateID' => RUNS, 'taskTypeID' => 30, 'taskName' => $name];
    $t->check("firmware cache, approval required, a Firmware Update $name beside another task: refused", !$opens([83 => $update, 84 => $other]));
    $t->check("firmware cache, approval required, a Firmware Update $name beside a dbx update: refused", !$opens([83 => $update, 84 => $dbx]));
}

$t->finish();
