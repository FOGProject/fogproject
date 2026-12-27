<?php
/**
 * A snapin task started through the API has snapins to run, or it is refused.
 *
 * POST /host/{id}/task with only {"taskTypeID": 12} answered 200, made a task
 * with no snapin job, and canceled the snapins the host had queued (#3801).
 * Now All Snapins without `deploySnapins` means every snapin, and any other
 * snapin task without a usable value answers 400 before anything is written.
 *
 * Drives the real router against a real per-run database.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/api-snapin-task-needs-snapins-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP snapin task needs snapins: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the route reads.
$pdo->exec("SET SESSION sql_mode = ''");

foreach ([1 => ['Deploy', 'down'], 12 => ['All Snapins', 'fog'], 13 => ['Single Snapin', 'fog']] as $id => list($name, $kind)) {
    $pdo->exec(
        "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`) VALUES ($id, '$name', 'i', '$kind', 'both')"
    );
}
// What a Deploy needs: an image on a storage node.
$pdo->exec("INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')");
$pdo->exec("INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'part', 'all')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
    . " `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (1, 'n1', 1, '1', '1', '127.0.0.1',"
    . " '/images', '/images', 'u', 'p', 10)"
);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEnabled`) VALUES (1, 'im', 'im', 1, 1, 1, '1')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
// Host 1 has the snapins 6 and 7 and is the one member of group 1. Host 2 has
// no snapin and is the one member of group 2.
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1), (2, 'h2', 1)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', '1'), (2, '00:11:22:33:44:02', '1')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 2)');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sEnabled`) VALUES (6, 's6', '1'), (7, 's7', '1'), (8, 's8', '1')");
$pdo->exec('INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`, `saSequence`) VALUES (1, 6, 1), (1, 7, 2)');

// Each host starts with one Single Snapin task, and the snapin 8 queued in it.
$reset = static function ($held = true) use ($pdo) {
    foreach (['tasks', 'snapinTasks', 'snapinJobs'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    if ($held) {
        $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES (901, 'first', 1, 1, 13), (902, 'first', 2, 1, 13)");
        $pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (901, 1, 1), (902, 2, 1)');
        $pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (901, 901, 1, 8), (902, 902, 1, 8)');
    }
};
// Every row of the three tables, with its state.
$rows = static function () use ($pdo) {
    $seen = [];
    foreach ([
        'SELECT `taskID`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskName` FROM `tasks` ORDER BY `taskID`',
        'SELECT `sjID`, `sjHostID`, `sjStateID` FROM `snapinJobs` ORDER BY `sjID`',
        'SELECT `stID`, `stJobID`, `stSnapinID`, `stState` FROM `snapinTasks` ORDER BY `stID`'
    ] as $sql) {
        $seen[] = $pdo->query($sql)->fetchAll(\PDO::FETCH_NUM);
    }
    return json_encode($seen);
};
// The snapins queued for host 1, in their order.
$queued = static function () use ($pdo) {
    return implode(',', $pdo->query(
        'SELECT `stSnapinID` FROM `snapinTasks` JOIN `snapinJobs` ON `sjID` = `stJobID`'
        . ' WHERE `sjHostID` = 1 AND `stState` = 1 ORDER BY `stSequence`, `stID`'
    )->fetchAll(\PDO::FETCH_COLUMN));
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
};
$post = static function ($uri, $type, $value) use ($db) {
    // The value is raw JSON; '' leaves the field out.
    $body = '{"taskTypeID":' . $type . ',"wol":0' . ('' === $value ? '' : ',"deploySnapins":' . $value) . '}';
    return wsafeRequest(__FILE__, $db, 'POST', $uri, $body);
};

$unusable = ['false', '0', '"0"', '-2', '""', '"abc"', '"true"', '[]', '[6]', '{"id":6}', '6.5', '999'];
$single = 'it must name one snapin';
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    $made = '/fog' === $prefix ? 200 : 201;
    foreach (['host', 'group'] as $class) {
        $uri = "$prefix/$class/1/task";
        foreach ([12 => $unusable, 13 => array_merge(['', 'null'], $unusable)] as $type => $values) {
            foreach ($values as $value) {
                $reset();
                $before = $rows();
                $r = $post($uri, $type, $value);
                $name = "$uri type $type, deploySnapins " . ('' === $value ? 'absent' : $value);
                $t->check(
                    "$name is 400 with the reason: " . $r['status'] . ' ' . substr($r['body'], 0, 200),
                    400 === $r['status']
                    && false !== strpos($r['body'], 'Invalid value for deploySnapins')
                    && (13 === $type) === (false !== strpos($r['body'], $single))
                );
                $t->check("$name writes nothing and cancels nothing: " . $rows(), $before === $rows());
            }
        }

        // All Snapins: absent and null are the same as true and -1.
        foreach (['', 'null', 'true', '-1', '"-1"'] as $value) {
            $reset(false);
            $r = $post($uri, 12, $value);
            $name = "$uri type 12, deploySnapins " . ('' === $value ? 'absent' : $value);
            $t->check(
                "$name queues every snapin in one job and one task: " . $r['status'] . ' ' . $queued(),
                $made === $r['status'] && '6,7' === $queued()
                && 1 === $count('snapinJobs') && 1 === $count('tasks')
            );
        }
        // The ID of a snapin, on both types.
        foreach ([[12, '6'], [13, '6'], [13, '"6"'], [13, '6.0'], [13, '8']] as list($type, $value)) {
            $reset(false);
            $r = $post($uri, $type, $value);
            $want = (string)(int)trim($value, '"');
            $t->check(
                "$uri type $type, deploySnapins $value queues that snapin: " . $r['status'] . ' ' . $queued(),
                $made === $r['status'] && $want === $queued() && 1 === $count('tasks')
            );
        }
        // true on a Single Snapin keeps what it did.
        $reset(false);
        $r = $post($uri, 13, 'true');
        $t->check(
            "$uri type 13, deploySnapins true is as before: " . $r['status'] . ' ' . $queued(),
            $made === $r['status'] && '6,7' === $queued()
        );
        // A Deploy keeps what it did: no usable value means no snapins.
        foreach (['' => '', 'false' => '', '"abc"' => '', 'true' => '6,7'] as $value => $want) {
            $reset(false);
            $r = $post($uri, 1, $value);
            $t->check(
                "$uri a Deploy, deploySnapins " . ('' === $value ? 'absent' : $value) . ' is as before: ' . $r['status'] . ' ' . $queued() . ' ' . substr($r['body'], 0, 200),
                $made === $r['status'] && $want === $queued() && 1 === $count('tasks')
                && ('' === $want ? 0 : 1) === $count('snapinJobs')
            );
        }
    }

    // Every snapin of a host that has none is refused, and the task and the
    // snapin that are queued for it stay as they are.
    foreach ([[12, ''], [12, 'true'], [13, 'true'], [13, '-1']] as list($type, $value)) {
        $reset();
        $before = $rows();
        $r = $post("$prefix/host/2/task", $type, $value);
        $name = "$prefix/host/2/task type $type, deploySnapins " . ('' === $value ? 'absent' : $value) . ' with no snapins';
        $t->check(
            "$name is refused: " . $r['status'] . ' ' . $r['body'],
            400 === $r['status'] && false !== strpos($r['body'], 'No snapins associated')
        );
        $t->check("$name changes nothing: " . $rows(), $before === $rows());
    }
    // A group whose hosts have none makes no task, as before.
    $reset();
    $before = $rows();
    $r = $post("$prefix/group/2/task", 12, '');
    $t->check(
        "$prefix/group/2/task All Snapins with no snapins makes no task: " . $r['status'] . ' ' . $rows(),
        200 === $r['status'] && $before === $rows()
    );
}
$t->finish();
