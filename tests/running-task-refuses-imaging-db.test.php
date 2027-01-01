<?php
/**
 * A new deploy or capture does not cancel a task that runs in FOS (#4696).
 *
 * Host::createImagePackage() canceled every active task that is not imaging,
 * and a wipe or a firmware update that was already running too. The computer
 * went on with it, and FOG showed it as canceled.
 *
 * Now a running one refuses the new task with 400, and nothing is written. It
 * can be the second active task of the host. A task that waits is replaced as
 * before, and a snapin task in any state.
 *
 * The scheduler does with such a refusal what it does when a deploy is in the
 * way: a single task stays and starts later, a cron task stays active.
 *
 * Needs FOG_TEST_DSN; skips without it. Its database is per run: wsafeSetup()
 * names it with getmypid().
 *
 * Usage: FOG_TEST_DSN=... php tests/running-task-refuses-imaging-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Service\TaskScheduler;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** The master node lookup asks whether the node answers: yes. */
class RtrOnline
{
    public function process($urls, $method = 'GET', $data = null)
    {
        return [];
    }

    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

/** The child calls this before the request runs. */
function apiRouteRigHook()
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new RtrOnline());
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP running task refuses imaging: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the routes read.
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5), (6, 'Failed', 6)",
    'REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES '
        . "(1, 'Deploy', 'i', 'type=down', 'fog', 'both'), (2, 'Capture', 'i', 'type=up', 'fog', 'host'), "
        . "(8, 'Multi-Cast', 'i', 'type=down mc=yes', 'fog', 'both'), (10, 'Inventory', 'i', 'mode=inventory', 'fog', 'both'), "
        . "(12, 'All Snapins', 'i', '', 'fog', 'both'), (13, 'Single Snapin', 'i', '', 'fog', 'both'), "
        . "(14, 'Wake-Up', 'i', '', 'fog', 'both'), (18, 'Fast Wipe', 'i', 'mode=wipe wipemode=fast', 'fog', 'both'), (30, 'Firmware Update', 'i', 'mode=fwupdate', 'fog', 'both')",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'red', 'red', 1, 1, 1, '1')",
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostPending`) VALUES (911, 'one', 950, '0')",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'group')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`)'
        . " VALUES (961, 'master', '1', 960, '192.0.2.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1')",
] as $sql) {
    $pdo->exec($sql);
}

/** @param array<int, array{int, int}> $tasks each [type, state]; the names sort in this order */
$seed = static function (array $tasks) use ($pdo) {
    foreach (['tasks', 'taskLog', 'multicastSessions', 'multicastSessionsAssoc', 'scheduledTasks', 'snapinJobs', 'snapinTasks'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ($tasks as $i => list($type, $state)) {
        $pdo->exec(
            'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskImageID`)'
            . ' VALUES (' . ($i + 1) . ", 'a$i', 911, $type, $state, 950)"
        );
    }
};
$world = static function () use ($pdo) {
    return array_map(static function ($table) use ($pdo) {
        return $pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
    }, ['tasks', 'taskLog', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs', 'snapinTasks']);
};
$tasks = static function () use ($pdo) {
    return implode(',', $pdo->query("SELECT CONCAT(`taskTypeID`, ':', `taskStateID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
};
$start = static function ($base, $type, bool $cancelSnapins = false) use ($db) {
    $body = ['taskTypeID' => $type, 'wol' => 0];
    if ($cancelSnapins) {
        $body['cancelSnapins'] = true;
    }
    return wsafeRequest(__FILE__, $db, 'POST', "$base/host/911/task", (string)json_encode($body));
};
// The refusal up to "active task". The rest can name the task in the way.
$error = static function (array $r) {
    $body = (array)json_decode($r['body'], true);
    $text = (string)($body['detail'] ?? $body['error'] ?? '');
    return preg_match('/^.*?active task/', $text, $m) ? $m[0] : '';
};

foreach (['/fog', '/fog/api/v1'] as $base) {
    // What a deploy in the way answers: the text to compare with.
    $seed([[1, 1]]);
    $r = $start($base, 1);
    $inTheWay = $error($r);
    $t->check("$base: a waiting deploy refuses a deploy: {$r['status']} {$r['body']}", 400 === $r['status'] && '' !== $inTheWay);

    foreach ([1 => 'deploy', 2 => 'capture', 8 => 'multicast'] as $type => $new) {
        foreach ([
            'a running wipe' => [[18, 3]],
            'a running firmware update' => [[30, 3]],
            'a running inventory' => [[10, 3]],
            'a running wipe behind a queued snapin task' => [[12, 1], [18, 3]],
            'a running deploy behind a queued snapin task' => [[12, 1], [1, 3]],
            'a running wipe behind a queued inventory' => [[10, 1], [18, 3]],
            'a running wipe before a queued inventory' => [[18, 3], [10, 1]],
        ] as $what => $rows) {
            $seed($rows);
            $before = $world();
            $r = $start($base, $type);
            $t->check("$base: $what refuses a $new: {$r['status']} {$r['body']}", 400 === $r['status'] && $inTheWay === $error($r));
            $t->check("$base: $what and a $new: nothing is written, got " . $tasks(), $before === $world());
        }
        foreach ([
            'a queued wipe' => [[18, 1]],
            'a checked-in firmware update' => [[30, 2]],
            'a queued snapin task' => [[12, 1]],
            'a checked-in snapin task' => [[13, 2]],
            'a running snapin task' => [[12, 3]],
            'a running wake-up' => [[14, 3]],
        ] as $what => $rows) {
            $seed($rows);
            [$existingType, $existingState] = $rows[0];
            $snapin = in_array($existingType, [12, 13], true);
            if ($snapin && 1 === $existingState && 2 === $type) {
                $before = $world();
                $blocked = $start($base, $type);
                $t->check("$base: capture refuses queued snapins without cancellation", $blocked['status'] >= 400 && $before === $world());
                $r = $start($base, $type, true);
            } else {
                $r = $start($base, $type);
            }
            $oldState = $snapin && $existingState > 1 ? $existingState : 5;
            $want = "$existingType:$oldState,$type:1";
            $t->check(
                "$base: $new beside $what expects $want, got " . $tasks() . ": {$r['status']} {$r['body']}",
                $r['status'] < 300 && $want === $tasks()
            );
        }
    }
    // A `type` in the request does not hide the running task.
    $seed([[18, 3]]);
    $before = $world();
    $r = wsafeRequest(__FILE__, $db, 'POST', "$base/host/911/task?type=up", (string)json_encode(['taskTypeID' => 1, 'wol' => 0]));
    $t->check("$base: ?type=up and a running wipe: {$r['status']} {$r['body']}", 400 === $r['status'] && $inTheWay === $error($r));
    $t->check("$base: ?type=up and a running wipe: nothing is written, got " . $tasks(), $before === $world());

    // The waiting wipe starts after the first check, before the cancel.
    $seed([[18, 1]]);
    $r = apiRouteRun(
        __FILE__,
        'POST',
        "$base/host/911/task",
        (string)json_encode(['taskTypeID' => 1, 'wol' => 0]),
        true,
        [
            'SNAP_RACE_MATCH' => '/FROM `imageGroupAssoc`/',
            'SNAP_RACE_SQL' => 'UPDATE `tasks` SET `taskStateID` = 3 WHERE `taskTypeID` = 18',
            'SNAP_RACE_OWN_CONN' => '1'
        ] + wsafeEnv($db, [])
    );
    $t->check("$base: a wipe that starts meanwhile: {$r['status']} {$r['body']}", 400 === $r['status'] && $inTheWay === $error($r));
    $t->check("$base: a wipe that starts meanwhile goes on, got " . $tasks(), '18:3' === $tasks());

    // Only an imaging task is refused.
    $seed([[18, 3]]);
    $r = $start($base, 10);
    $t->check("$base: a running wipe and an inventory: as before, got " . $tasks() . ": {$r['status']}", $r['status'] < 300 && '18:3' === $tasks());
}

// ------------------------------------------------------- the scheduler

FogTestHarness::boot('running-task-refuses-imaging-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$bound->exec("SET SESSION sql_mode = ''");
efdBind($bound, $db);
apiRouteRigHook();
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('SCHEDULERGLOBALENABLED', '', '1', 'x')");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);

/** The scheduler of the main server, whatever install this machine has. */
class RtrScheduler extends TaskScheduler
{
    /**
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return false;
    }
}
$method = new \ReflectionMethod(TaskScheduler::class, '_commonOutput');
$method->setAccessible(true);
$log = tempnam(sys_get_temp_dir(), 'rtr');
$pass = static function () use ($method, $log) {
    // As the first pass of the daemon, which covers the current minute.
    FogTestHarness::setStatic(TaskScheduler::class, '_lastPass', null);
    $scheduler = new RtrScheduler();
    FogTestHarness::setStatic(TaskScheduler::class, 'log', $log);
    file_put_contents($log, '');
    $method->invoke($scheduler);
    return (string)file_get_contents($log);
};
$active = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `stActive` FROM `scheduledTasks`')->fetchColumn();
};
foreach ([
    'single' => ["'S', '', '', '', '', '', " . (time() - 60), '0'],
    'cron' => ["'C', '*', '*', '*', '*', '*', 0", '1'],
] as $kind => list($when, $after)) {
    // The running wipe does what a deploy in the way does.
    foreach (['a running wipe' => [18, 3], 'a running deploy' => [1, 3]] as $what => $row) {
        $seed([$row]);
        $pdo->exec(
            'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stTaskTypeID`, `stGroupHostID`, `stIsGroup`, `stActive`, `stOther3`,'
            . ' `stType`, `stMinute`, `stHour`, `stDOM`, `stMonth`, `stDOW`, `stDateTime`)'
            . " VALUES (1, 'later', 1, 911, '0', '1', 'snapshot', $when)"
        );
        $before = $world();
        $out = $pass();
        $t->check("scheduler, $kind task, $what: it says why: $out", false !== strpos($out, "1: $inTheWay"));
        $t->check("scheduler, $kind task, $what: nothing is written, got " . $tasks(), $before === $world());
        $t->check("scheduler, $kind task, $what: it stays active", '1' === $active());
        $pdo->exec('UPDATE `tasks` SET `taskStateID` = 4');
        $out = $pass();
        $t->check("scheduler, $kind task, after $what: it starts, got " . $tasks() . ": $out", $row[0] . ':4,1:1' === $tasks());
        $t->check("scheduler, $kind task, after $what: active is $after", $after === $active());
    }
}
unlink($log);

$t->finish();
