<?php
/**
 * A checkout completes the task it is about, and no newer one (#4576).
 *
 * THE RISK. Post_Stage2.php and Post_Stage3.php took the current task of the
 * host for the one that ended. When an admin canceled task 83 and made task 84,
 * the machine that still ran task 83 completed task 84. So a client can post
 * the taskid that it started with.
 * A checkout is also sent again when its answer was lost. When a newer task
 * waits by then, the client must still get '##' for the task that it completed.
 *
 * WHAT THIS DRIVES. The real scripts in a php-cgi child against real tables:
 *   - no taskid, and the ID of the waiting task: as before;
 *   - a canceled, a failed and an unknown task, and a task of another host: one
 *     answer, and nothing is written;
 *   - a completed task of this host or of this boot token: '##', and nothing is
 *     written or notified;
 *   - with no active task, the named task decides, not the newest one;
 *   - with two active tasks of one host, every script that takes a taskid
 *     works on the named one, whichever sorts first.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS) and php-cgi; skips
 * without them. The scratch database is per run: efdBoot() names it with
 * getmypid().
 *
 * Usage: php tests/checkout-names-its-task-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Base\FOGBase;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP a checkout names its task: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const MAC = '02:45:76:00:00:01';

// ---------------------------------------------------------------- child mode
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('checkout-names-its-task-child');
    $link = efdConnect((string)getenv('CNT_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('CNT_DB'));
    /** Writes the name of each notification to the log of the request. */
    class CntNotes
    {
        public function notify($event, $data = [])
        {
            error_log('NOTIFIED ' . $event);
            return true;
        }
    }
    FogTestHarness::setStatic('FOGBase', 'EventManager', new CntNotes());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // The node is at an address of this machine: online, unasked.
    FogTestHarness::setStatic('FOGBase', 'ips', ['10.9.0.1']);
    FogTestHarness::markVerdict();
    $page = [
        'up' => 'Post_Stage2.php', 'down' => 'Post_Stage3.php', 'wipe' => 'Post_Wipe.php',
        'blame' => 'blame.php', 'progress' => 'progress.php', 'checkin' => 'Pre_Stage1.php',
        'checkin of a deploy' => 'Pre_Stage1.php', 'mc_checkin' => 'mc_checkin.php'
    ][$_GET['case']];
    // The whole script. Only its boot is done already, above.
    $boot = "require '../commons/base.inc.php';";
    $src = (string)file_get_contents(dirname(__DIR__) . "/packages/web/service/$page");
    if (1 !== substr_count($src, $boot)) {
        echo "$page has no boot line to replace";
        exit;
    }
    eval('?>' . str_replace($boot, '', $src));
    exit;
}

// ----------------------------------------------------------------------- test
$pdo = efdBoot('checkouttask');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the task of a checkout did not run');
    $t->skip('no php-cgi binary');
}
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed', 7 => 'No Report'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES (1, 'Deploy', 'x', 'type=down'),"
    . " (2, 'Capture', 'x', 'type=up'), (12, 'All Snapins', 'x', ''), (18, 'Fast Wipe', 'x', 'mode=wipe')"
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . ' `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`)'
    . " VALUES (1, 'node1', 1, '1', '/images', '/images', '10.9.0.1', 'u', 'p', 10, '1'),"
    . " (2, 'node2', 1, '0', '/images', '/images', '10.9.0.1', 'u', 'p', 10, '1')"
);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`)'
    . " VALUES (1, 'image1', 'image1', 1, 9)"
);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . MAC . "', '1'), (2, '02:45:76:00:00:02', '1')"
);

$token = hash('sha256', 'the boot token');
$now = FOGBase::niceDate()->format('Y-m-d H:i:s');
const QUEUED = 1;
const RUNS = 3;
const COMPLETE = 4;
const CANCELED = 5;
const FAILED = 6;
// The tasks of a case: id => columns. A row that names no host is of host 1.
$fresh = static function (array $tasks) use ($pdo, $now): void {
    foreach (['tasks', 'taskLog', 'auditLog', 'hosts', 'nfsFailures'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'h1'), (2, 'h2')");
    foreach ($tasks as $id => $row) {
        $row += [
            'taskID' => $id, 'taskName' => "t$id", 'taskHostID' => 1, 'taskTypeID' => 1, 'taskImageID' => 1,
            'taskNFSGroupID' => 1, 'taskNFSMemberID' => 1, 'taskCheckIn' => $now, 'taskShutdown' => '1'
        ];
        $pdo->prepare(
            'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
            . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    }
};
// All that a checkout can write.
$stored = static function () use ($pdo): array {
    $all = [];
    foreach (['tasks', 'taskLog', 'auditLog', 'hosts', 'images', 'nfsFailures'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$send = static function (string $type, array $more = []) use ($database): array {
    $env = [
        'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CNT_DB' => $database
    ];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    // What FOS posts to each script. Only the scripts of an image get a type.
    $base = ['wipe' => [], 'checkin' => [], 'mc_checkin' => [], 'checkin of a deploy' => ['type' => 'down'], 'blame' => ['type' => 'down'], 'progress' => [
        'status' => base64_encode(' 13.11GB@00:10@00:20@1G@2G@50')
    ]][$type] ?? ['type' => $type];
    $got = problemCgi(__FILE__, $type, $env, http_build_query($more + ['mac' => MAC] + $base));
    $got['body'] = trim($got['body']);
    $got['task'] = $got['headers']['x-fog-task'] ?? null;
    $got['shutdown'] = $got['headers']['x-fog-shutdown'] ?? null;
    $got['notified'] = false !== strpos($got['log'], 'NOTIFIED');
    return $got;
};
$seen = static function (array $got): string {
    return ' ' . json_encode(array_intersect_key($got, array_flip(['status', 'body', 'task', 'shutdown', 'notified'])));
};
$state = static function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
const REFUSED = 'The task this machine started is no longer active.';
const NO_TASK = 'No Active Task found for Host: h1 (' . MAC . ')';

// The answer, and nothing written or notified.
$quiet = static function (
    string $what,
    string $type,
    array $post,
    string $body,
    ?string $task,
    ?string $shutdown = null
) use ($t, $send, $stored, $seen): void {
    $before = $stored();
    $got = $send($type, $post);
    $t->check(
        "$what: the answer" . $seen($got),
        200 === $got['status'] && $body === $got['body'] && $task === $got['task'] && $shutdown === $got['shutdown']
    );
    $t->check("$what: nothing is written or notified", $before === $stored() && !$got['notified']);
};

// ------------------------------------------------------ 1. its own task runs
foreach (['no taskid' => [], 'an empty taskid' => ['taskid' => ''], 'its own taskid' => ['taskid' => '84']] as $what => $post) {
    $fresh([83 => ['taskStateID' => CANCELED], 84 => ['taskStateID' => RUNS]]);
    $got = $send('down', $post);
    $t->check(
        "$what: task 84 is completed as before" . $seen($got) . substr($got['log'], -200),
        '##' === $got['body'] && null === $got['task'] && '1' === $got['shutdown'] && COMPLETE === $state(84)
        && $got['notified']
    );
}

// -------------------------------------- 2. another task took its place (84)
foreach (['down' => 1, 'up' => 2] as $type => $typeID) {
    $waits = [84 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID]];
    foreach (['a canceled task' => CANCELED, 'a failed task' => FAILED] as $what => $ended) {
        $fresh([83 => ['taskStateID' => $ended, 'taskTypeID' => $typeID]] + $waits);
        $quiet("$type, $what", $type, ['taskid' => '83'], REFUSED, 'none');
    }
    $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID, 'taskHostID' => 2]] + $waits);
    $quiet("$type, a completed task of another host", $type, ['taskid' => '83'], REFUSED, 'none');
    $quiet("$type, a task that does not exist", $type, ['taskid' => '999'], REFUSED, 'none');
    $quiet("$type, a value that is no ID", $type, ['taskid' => '84x'], REFUSED, 'none');

    $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID]] + $waits);
    $quiet("$type, a completed task whose answer was lost", $type, ['taskid' => '83'], '##', null);
    foreach (['083', '83 or 1', '%', '-83'] as $value) {
        $quiet("$type, $value is not task 83", $type, ['taskid' => $value], REFUSED, 'none');
    }
    // 83 is of the other kind: this checkout did not complete it.
    $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => 3 - $typeID]] + $waits);
    $quiet("$type, a completed task of the other direction", $type, ['taskid' => '83'], REFUSED, 'none');
}
$fresh([
    83 => ['taskStateID' => COMPLETE, 'taskCheckIn' => FOGBase::niceDate('-2 days')->format('Y-m-d H:i:s')],
    84 => ['taskStateID' => RUNS]
]);
$quiet('a completed task that checked in two days ago', 'down', ['taskid' => '83'], '##', null);
$pdo->exec('DELETE FROM `tasks` WHERE `taskID` = 84');
$quiet('the same with no other task', 'down', ['taskid' => '83'], '##', null, '1');
$quiet('the same with no taskid: refused as before', 'down', [], NO_TASK, 'none');

// ------------------------------------------------- 3. the host has no active task
$fresh([82 => ['taskStateID' => COMPLETE], 83 => ['taskStateID' => CANCELED]]);
$quiet('no task waits, no taskid: the newest completed task answers, as before', 'down', [], '##', null, '1');
$quiet('no task waits, the completed task', 'down', ['taskid' => '82'], '##', null, '1');
$quiet('no task waits, the canceled task', 'down', ['taskid' => '83'], NO_TASK, 'none');
$fresh([83 => ['taskStateID' => CANCELED]]);
$quiet('no task waits, no taskid, a canceled task: the same text, and the header', 'down', [], NO_TASK, 'none');

// ---------------------------------------------------- 4. a boot token (task 90)
$hostless = static function (int $state) use ($token): array {
    return [90 => [
        'taskStateID' => $state, 'taskHostID' => null, 'taskMAC' => MAC, 'taskTokenHash' => hash('sha256', $token)
    ]];
};
$waits = [91 => ['taskStateID' => RUNS]];
$fresh($hostless(COMPLETE) + $waits);
$quiet('a boot token, its completed task', 'down', ['fogtoken' => $token, 'taskid' => '90'], '##', null, '1');
$old = FOGBase::niceDate('-2 days')->format('Y-m-d H:i:s');
$pdo->exec("UPDATE `tasks` SET `taskCheckIn` = '$old' WHERE `taskID` = 90");
$quiet('a boot token, its completed task of two days ago', 'down', ['fogtoken' => $token, 'taskid' => '90'], '##', null, '1');
$fresh($hostless(CANCELED) + $waits);
$gone = 'No Active Task found for Host:  (' . MAC . ')';
$quiet('a boot token, its canceled task', 'down', ['fogtoken' => $token, 'taskid' => '90'], $gone, 'none');
$fresh($hostless(RUNS) + $waits);
$quiet('a boot token with the ID of the task of the host', 'down', ['fogtoken' => $token, 'taskid' => '91'], REFUSED, 'none');

// ------------------ 5. the end of another task, a blamed node and the progress
// case => [type of the task, its answer, whether it did its work]
$did = [
    'wipe' => [18, '##', static function () use ($state): bool {
        return COMPLETE === $state(84);
    }],
    'blame' => [1, '##', static function () use ($state, $pdo): bool {
        return QUEUED === $state(84)
            && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `nfsFailures` WHERE `nfTaskID` = 84')->fetchColumn();
    }],
    'progress' => [1, '', static function () use ($pdo): bool {
        return 50 === (int)$pdo->query('SELECT `taskPCT` FROM `tasks` WHERE `taskID` = 84')->fetchColumn();
    }],
];
foreach ($did as $case => [$typeID, $answer, $worked]) {
    // progress.php has no caller that reads a header.
    $header = 'progress' === $case ? null : 'none';
    $waits = [84 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID]];
    foreach (['no taskid' => [], 'an empty taskid' => ['taskid' => ''], 'its own taskid' => ['taskid' => '84']] as $what => $post) {
        $fresh([83 => ['taskStateID' => CANCELED, 'taskTypeID' => $typeID]] + $waits);
        $got = $send($case, $post);
        $t->check(
            "$case, $what: it acts on task 84 as before" . $seen($got) . substr($got['log'], -200),
            $answer === $got['body'] && null === $got['task'] && $worked()
        );
    }
    foreach (['a canceled task' => CANCELED, 'a failed task' => FAILED] as $what => $ended) {
        $fresh([83 => ['taskStateID' => $ended, 'taskTypeID' => $typeID]] + $waits);
        $quiet("$case, $what", $case, ['taskid' => '83'], REFUSED, $header);
    }
    $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID, 'taskHostID' => 2]] + $waits);
    $quiet("$case, a completed task of another host", $case, ['taskid' => '83'], REFUSED, $header);
    $fresh([83 => ['taskStateID' => RUNS, 'taskTypeID' => $typeID, 'taskHostID' => 2]] + $waits);
    $quiet("$case, a running task of another host", $case, ['taskid' => '83'], REFUSED, $header);
    $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID]] + $waits);
    if ('wipe' === $case) {
        $quiet("$case, a completed task whose answer was lost", $case, ['taskid' => '83'], '##', null);
        $fresh([83 => ['taskStateID' => COMPLETE, 'taskTypeID' => $typeID]]);
        $quiet("$case, the same with no other task", $case, ['taskid' => '83'], '##', null, '1');
        $quiet("$case, no task waits, no taskid: as before", $case, [], NO_TASK, 'none');
    } else {
        $quiet("$case, a completed task", $case, ['taskid' => '83'], REFUSED, $header);
    }
}

// ------------------------------- 6. two active tasks of one host, 83 and 84
// The lookup takes the first one by name. The client works on 83.
// case => [type, state before, answer, the columns of 83 after it, other types]
$two = [
    'checkin' => [18, QUEUED, '##@GO', ['taskStateID' => RUNS], [12, 18]],
    'mc_checkin' => [18, QUEUED, '##@GO', ['taskStateID' => RUNS], [12, 18]],
    'checkin of a deploy' => [1, QUEUED, '##@GO', ['taskStateID' => RUNS, 'taskNFSMemberID' => 1], [1]],
    'down' => [1, RUNS, '##', ['taskStateID' => COMPLETE], [1]],
    // The capture has no files on a node here, so only its audit row says that
    // the checkout is about task 83.
    'up' => [2, RUNS, null, [], [2]],
    'wipe' => [18, RUNS, '##', ['taskStateID' => COMPLETE], [12, 18]],
    'blame' => [1, RUNS, '##', ['taskStateID' => QUEUED], [1]],
    'progress' => [1, RUNS, '', ['taskPCT' => 50], [1, 12]],
];
$row = static function (int $id) use ($pdo): array {
    return (array)$pdo->query("SELECT * FROM `tasks` WHERE `taskID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
foreach ($two as $case => [$typeID, $before, $answer, $after, $others]) {
    foreach ($others as $other) {
        foreach (['first' => 'a', 'second' => 'z'] as $place => $name) {
            $what = "$case, two active tasks, the other one is of type $other, 83 sorts $place";
            // Another node and another final action, so that a mix is seen.
            $tasks = [
                82 => ['taskStateID' => CANCELED, 'taskTypeID' => $typeID],
                83 => ['taskStateID' => $before, 'taskTypeID' => $typeID, 'taskName' => $name, 'taskShutdown' => '0'],
                84 => ['taskStateID' => $before, 'taskTypeID' => $other, 'taskName' => 'm', 'taskNFSMemberID' => 2]
            ];
            $fresh($tasks);
            $waiting = $row(84);
            $got = $send($case, ['taskid' => '83']);
            $now83 = $row(83);
            $t->check(
                "$what: it works on 83" . $seen($got) . substr($got['log'], -200),
                (null === $answer || $answer === $got['body']) && null === $got['task']
                && $after == array_intersect_key($now83, $after)
                && (!in_array($case, ['down', 'wipe'], true) || '0' === $got['shutdown'])
            );
            $t->check("$what: 84 does not change", $waiting === $row(84));
            $about = array_map('intval', $pdo->query(
                "SELECT DISTINCT `alSubjectID` FROM `auditLog` WHERE `alType` LIKE 'task.%'"
            )->fetchAll(\PDO::FETCH_COLUMN));
            $t->check("$what: the audit names 83 only", ('progress' === $case ? [] : [83]) === $about);
            if ('blame' === $case) {
                $t->check(
                    "$what: the node of 83 is blamed",
                    [['1', '83']] === array_map(
                        static function (array $r): array {
                            return array_map('strval', $r);
                        },
                        $pdo->query('SELECT `nfNodeID`, `nfTaskID` FROM `nfsFailures`')->fetchAll(\PDO::FETCH_NUM)
                    )
                );
            }
            // The number still has to be an active task of this host.
            $fresh($tasks);
            $quiet("$what, but the client names 82", $case, ['taskid' => '82'], REFUSED, 'progress' === $case ? null : 'none');
            $fresh([83 => ['taskHostID' => 2] + $tasks[83], 85 => $tasks[84]] + $tasks);
            $quiet("$what, but 83 is of another host", $case, ['taskid' => '83'], REFUSED, 'progress' === $case ? null : 'none');
        }
        // The compatibility lookup still finds the first named row. A deploy
        // cannot start that row if the shared order selects another task.
        $fresh([
            83 => ['taskStateID' => $before, 'taskTypeID' => $typeID, 'taskName' => 'z'],
            84 => ['taskStateID' => $before, 'taskTypeID' => $typeID, 'taskName' => 'm']
        ]);
        $waiting = $row(83);
        $otherWaiting = $row(84);
        $got = $send($case);
        $t->check("$case, two active tasks, no taskid: 83 does not change", $waiting === $row(83));
        if ('checkin of a deploy' === $case) {
            $t->check(
                "$case, no taskid: a non-selected compatibility lookup waits without mutating 84" . $seen($got),
                0 === strpos($got['body'], '##@WAIT ') && null === $got['task'] && $otherWaiting === $row(84)
            );
            $got = $send($case, ['taskid' => '84']);
            $t->check(
                "$case, explicitly naming a non-selected deploy does not start it" . $seen($got),
                0 === strpos($got['body'], '##@WAIT ') && null === $got['task'] && $otherWaiting === $row(84)
            );
            $got = $send($case, ['taskid' => '83']);
            $t->check(
                "$case, the selected handoff starts by its exact ID" . $seen($got),
                $answer === $got['body'] && $after == array_intersect_key($row(83), $after)
                && $otherWaiting === $row(84)
            );
            continue;
        }
        $t->check(
            "$case, two active tasks, no taskid: it works on the first one",
            $after == array_intersect_key($row(84), $after)
        );
    }
}

$fresh([
    83 => ['taskStateID' => QUEUED, 'taskTypeID' => 1],
    84 => ['taskStateID' => QUEUED, 'taskTypeID' => 13],
]);
$snapinBefore = $row(84);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0');
$got = $send('checkin of a deploy', ['taskid' => '83']);
$t->check(
    'P04: the selected deploy waits for capacity and leaves the snapin queued' . $seen($got),
    false !== strpos($got['body'], 'No open slots') && null === $got['task']
    && RUNS !== $state(83) && $snapinBefore === $row(84)
);
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 10');

$fresh([
    83 => ['taskStateID' => QUEUED, 'taskTypeID' => 1, 'taskFirmwareFirst' => '1'],
    84 => ['taskStateID' => QUEUED, 'taskTypeID' => 13],
]);
$snapinBefore = $row(84);
$displayNow = new \DateTimeImmutable('now', FOGBase::defaultDisplayTimeZone());
$closedWindow = $displayNow->modify('+3 hours')->format('H:i') . '-'
    . $displayNow->modify('+4 hours')->format('H:i');
$pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?) '
    . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
)->execute(['FOG_FIRMWARE_WINDOW', $closedWindow]);
$got = $send('checkin of a deploy', ['taskid' => '83']);
$t->check(
    'P04: the selected deploy waits at a closed maintenance window and leaves the snapin queued' . $seen($got),
    0 === strpos($got['body'], '##@WAIT ') && false !== strpos($got['body'], 'Firmware updates start only between')
    && null === $got['task'] && RUNS !== $state(83) && $snapinBefore === $row(84)
);

$t->finish();
