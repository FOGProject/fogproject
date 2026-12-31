<?php
/**
 * A task of a custom capture or deploy type is one at check-in and checkout
 * (#3759).
 *
 * THE BUG. A server can have a task type that an administrator made, with
 * `type=up` or `type=down` in its Kernel Arguments. FOS captured or deployed
 * for it, and the server took its task for no imaging task: the files of the
 * capture stayed in dev/<MAC>, and the deploy skipped the image policy and
 * the storage checks.
 *
 * Each request here is one php-cgi process that does what Pre_Stage1.php and
 * Post_Stage3.php do, with a real POST. Only the SSH session to the node is a
 * double: it works on the local disk. Every case runs for the shipped type
 * and for the custom one, and both must do the same. FOS sends the type of
 * the task, "up" or "down", and the host's task is looked up by it. So a case
 * also runs without it, where the server has only the task to go by.
 *
 *  1. Capture: the master node at check-in, and the landing at checkout.
 *  2. Deploy: the times and rows that a checkout writes.
 *  3. A retry of a checkout whose answer was lost gets '##'. So does that of
 *     a machine with no host record, which sends the token of its task (#3854).
 *  4. The refusals of a deploy at check-in: the image policy, a node that
 *     failed, no open slot, a host in front, a multicast with no session.
 *  5. A custom type with neither text is no imaging task.
 *  6. A running custom task counts where the server asks "is this image or
 *     node in use", and its bulk log row has its image.
 *  7. A custom task takes a slot, and it stands in the line for one until its
 *     check-in is too old.
 *  8. A cancel, the shutdown flag, the sweep for tasks that can never run,
 *     the disk health report, the agent's facts and the dashboard.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/custom-task-type-checkin-checkout-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Agent\State;
use FOG\Audit\ImagingStats;
use FOG\Base\FOGBase;
use FOG\Boot\UbootTftpSync;
use FOG\Items\Host;
use FOG\Items\HostDiskHealth;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Managers\TaskManager;
use FOG\Pages\StorageNodeManagement;
use FOG\Service\TaskScheduler;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImageSource;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP custom task type check-in and checkout DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

// One request of FOS: ?case=checkin or ?case=checkout.
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('custom-task-type-child');
    $link = efdConnect((string)getenv('CTT_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('CTT_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new LocalDiskSsh());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    // Each enabled node is at an address of this machine: online, unasked.
    FogTestHarness::setStatic('FOGBase', 'ips', ['10.9.0.1', '10.9.0.2', '10.9.0.3']);
    FogTestHarness::markVerdict();
    if ('checkin' === $_GET['case']) {
        (new TaskQueue())->checkIn();
        exit;
    }
    TaskQueue::ackIfAlreadyComplete();
    (new TaskQueue())->checkout();
    exit;
}

$pdo = efdBoot('customtype');
/** The scheduler of the main server, whatever install this machine has. */
class CttScheduler extends TaskScheduler
{
    /**
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return false;
    }
}
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the check-in and checkout cases did not run');
    $t->skip('no php-cgi binary');
}
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$root = tempnam(sys_get_temp_dir(), 'ctt');
unlink($root);
mkdir($root);
register_shutdown_function([LocalDiskSsh::class, 'remove'], $root);

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
$type = $pdo->prepare("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES (?, ?, 'bug', ?)");
foreach ([
    [1, 'Deploy', 'type=down'],
    [2, 'Capture', 'type=up'],
    [8, 'Multi-Cast', 'type=down mc=yes'],
    [101, 'My capture', 'type=up my=arg'],
    [102, 'My deploy', 'type=down my=arg'],
    [103, 'My tool', 'mode=tool'],
    [104, 'My multicast', 'type=down mc=yes my=arg']
] as $one) {
    $type->execute($one);
}
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
// Node 1 takes deploys, node 2 is the master, node 3 has one slot, node 4 is off.
$node = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`) VALUES (?, ?, 1, ?, ?, ?, ?, 'u', 'p', ?, ?)"
);
$node->execute([1, 'node1', '0', $root . '/node1', $root . '/node1', '10.9.0.1', 10, '1']);
$node->execute([2, 'master', '1', $root . '/master', $root . '/master', '10.9.0.2', 10, '1']);
$node->execute([3, 'small', '0', $root . '/small', $root . '/small', '10.9.0.3', 1, '1']);
$node->execute([4, 'off', '0', $root . '/off', $root . '/off', '10.9.0.4', 10, '0']);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$setting = $pdo->prepare(
    'INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)'
    . ' ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
);
$setting->execute(['FOG_USED_TASKS', '1,15,17']);
$setting->execute(['SCHEDULERGLOBALENABLED', '1']);

$number = 0;
$mac = static function ($id) {
    return sprintf('02:00:00:00:00:%02x', $id);
};
/**
 * One host with its own image and one task. The number is the id of all.
 *
 * @return int the number
 */
$add = static function ($type, $node, array $task = []) use ($pdo, $mac, &$number) {
    $id = ++$number;
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($id, 'h$id')");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '" . $mac($id) . "', '1')");
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageSize`, `imageGeneration`)'
        . " VALUES ($id, 'image$id', 'image$id', 1, 9, 'old size', 1)"
    );
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
    $row = $task + [
        'taskID' => $id,
        'taskName' => "t$id",
        'taskHostID' => $id,
        'taskStateID' => 1,
        'taskTypeID' => $type,
        'taskImageID' => $id,
        'taskNFSGroupID' => 1,
        'taskNFSMemberID' => $node,
        'taskScheduledStartTime' => '2026-01-02 00:00:00'
    ];
    $pdo->prepare(
        'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
        . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
    )->execute(array_values($row));
    return $id;
};
// The answer FOS gets for one request. $more replaces or adds POST fields.
$ask = static function ($case, $id, $kind, array $more = []) use ($mac, $database) {
    $env = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CTT_DB' => $database];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $got = problemCgi(__FILE__, $case, $env, http_build_query($more + ['mac' => $mac($id), 'type' => $kind]));
    return trim($got['body']);
};
$one = static function ($sql) use ($pdo) {
    $row = $pdo->query($sql)->fetch(\PDO::FETCH_NUM);
    return array_map('strval', false === $row ? [] : $row);
};
$put = static function ($path, $text) use ($root) {
    @mkdir($root . '/' . $path, 0777, true);
    file_put_contents($root . '/' . $path . '/d1p1.img', $text);
};
$read = static function ($path) use ($root) {
    return (string)@file_get_contents($root . '/' . $path . '/d1p1.img');
};

// ------------------------------------------------------- 1 and 3. A capture

foreach ([
    [2, 'up', 'Capture'],
    [101, 'up', 'a custom type=up'],
    [101, '', 'a custom type=up, with no type in the request,']
] as list($typeID, $kind, $what)) {
    // Forced, and on a node that is off, so check-in picks another node.
    // The network boot of a capture records the master node.
    $id = $add($typeID, 2, ['taskForce' => '1']);
    $got = $ask('checkin', $id, $kind);
    $t->check("$what checks in ($got)", '##@GO' === $got);
    $stored = $one("SELECT `taskStateID`, `taskNFSMemberID` FROM `tasks` WHERE `taskID` = $id");
    $t->check("$what runs on the master node: " . json_encode($stored), ['3', '2'] === $stored);
    $size = $one("SELECT `imageSize`, `taskCapturedSize` FROM `images` JOIN `tasks` ON `taskImageID` = `imageID` WHERE `imageID` = $id");
    $t->check(
        "check-in of $what keeps the image size, and starts an empty list on the task: " . json_encode($size),
        ['old size', ''] === $size
    );

    $dev = 'master/dev/' . str_replace(':', '', $mac($id));
    $put("master/image$id", 'the old image');
    $put($dev, "upload $id");
    $got = $ask('checkout', $id, $kind);
    $t->check("$what checks out ($got)", '##' === $got);
    $t->check("the upload of $what is the image", "upload $id" === $read("master/image$id"));
    $t->check("and it is not in dev any more", '' === $read($dev));
    $stored = $one(
        'SELECT `taskStateID`, `imageGeneration`, `imageLastDeploy` IS NOT NULL FROM `tasks`'
        . " JOIN `images` ON `imageID` = `taskImageID` WHERE `taskID` = $id"
    );
    $t->check("$what is Complete, with a new generation: " . json_encode($stored), ['4', '2', '1'] === $stored);
    $stored = $one(
        "SELECT `logImageName`, `logStorageGroupID`, `logStorageNodeID` FROM `taskLog` WHERE `taskID` = $id"
        . ' ORDER BY `id` DESC LIMIT 1'
    );
    $t->check("the log row of $what has the image and the node: " . json_encode($stored), ["image$id", '1', '2'] === $stored);

    // The type in the request is what a retry is found by.
    if ('' === $kind) {
        continue;
    }
    $got = $ask('checkout', $id, $kind);
    $t->check("a second checkout of $what is acknowledged ($got)", '##' === $got);
    $t->check('and it moves nothing', "upload $id" === $read("master/image$id"));
}

// The group has a second master, node 3 (#4571). FOS uploads to the node of its
// boot. An upload on another node than the checkout uses must not land: the
// folder there can hold an older upload of the same computer.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 3");
foreach ([
    'does not load' => ["`ngmPass` = ''", "`ngmPass` = 'p'"],
    'is offline' => ["`ngmHostname` = '192.0.2.1'", "`ngmHostname` = '10.9.0.2'"]
] as $what => list($break, $repair)) {
    $id = $add(2, 2);
    $pdo->exec("UPDATE `nfsGroupMembers` SET $break WHERE `ngmID` = 2");
    $got = $ask('checkin', $id, 'up');
    $stored = $one("SELECT `taskStateID`, `taskNFSMemberID` FROM `tasks` WHERE `taskID` = $id");
    $t->check(
        "the boot node $what: the check-in refuses, and the task keeps its state and node ($got)",
        1 === preg_match('/restart the computer/i', $got) && ['1', '2'] === $stored
    );
    $pdo->exec("UPDATE `nfsGroupMembers` SET $repair WHERE `ngmID` = 2");
    $got = $ask('checkin', $id, 'up');
    $t->check("the boot node works again: the check-in starts ($got)", '##@GO' === $got);

    // The node breaks during the upload.
    $dev = 'dev/' . str_replace(':', '', $mac($id));
    $put("master/$dev", "upload $id");
    $put("small/$dev", 'an older upload');
    $pdo->exec("UPDATE `nfsGroupMembers` SET $break WHERE `ngmID` = 2");
    $got = $ask('checkout', $id, 'up');
    $stored = $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id");
    $t->check(
        "the boot node $what: the checkout refuses, and the task goes on ($got)",
        false !== strpos($got, 'The image was not saved') && false !== strpos($got, 'Repair that node') && ['3'] === $stored
    );
    $t->check('and no older upload becomes the image', '' === $read("small/image$id"));
    $pdo->exec("UPDATE `nfsGroupMembers` SET $repair WHERE `ngmID` = 2");
    $got = $ask('checkout', $id, 'up');
    $t->check("the boot node works again: the capture lands ($got)", '##' === $got && "upload $id" === $read("master/image$id"));
}
// The first master is offline at the boot and back before the checkout. FOS
// uploaded to node 3.
$first = static function ($online) use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '" . ($online ? '10.9.0.2' : '192.0.2.1') . "' WHERE `ngmID` = 2");
};
$id = $add(2, 3);
$dev = 'dev/' . str_replace(':', '', $mac($id));
$first(false);
$got = $ask('checkin', $id, 'up');
$t->check("the first master is offline: the capture starts on the second ($got)", '##@GO' === $got);
$put("small/$dev", "upload $id");
$put("master/$dev", 'an older upload');
$put("master/image$id", 'the old image');
$first(true);
$got = $ask('checkout', $id, 'up');
$stored = $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id");
$t->check(
    "the first master is back, with its own disk: the checkout refuses, and names both ($got)",
    false !== strpos($got, 'upload is on storage node small, but the capture goes to storage node master') && ['3'] === $stored
);
$t->check('the old image stays, and no older upload replaces it', 'the old image' === $read("master/image$id"));
$t->check('and nothing lands on the second master, where replication would replace it', '' === $read("small/image$id"));

// One disk with two addresses, and a path of its own for each record. This
// landed before #4571.
@mkdir($root . '/master/dev', 0777, true);
symlink($root . '/master', $root . '/same');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '$root/same', `ngmFTPPath` = '$root/same' WHERE `ngmID` = 3");
foreach (['works all the time' => true, 'is offline at the boot' => false] as $what => $online) {
    $id = $add(2, 3);
    $dev = 'dev/' . str_replace(':', '', $mac($id));
    $first($online);
    $got = $ask('checkin', $id, 'up');
    $t->check("one disk, the first master $what: the capture starts ($got)", '##@GO' === $got);
    $stored = $one("SELECT `taskNFSMemberID` FROM `tasks` WHERE `taskID` = $id");
    $t->check('and the task keeps the node of its boot', ['3'] === $stored);
    $put("same/$dev", "upload $id");
    $first(true);
    $got = $ask('checkout', $id, 'up');
    $t->check("one disk, the first master $what: the capture lands ($got)", '##' === $got && "upload $id" === $read("master/image$id"));
}
// The boot node is no master any more when the upload ends.
$id = $add(2, 3);
$got = $ask('checkin', $id, 'up');
$put('same/dev/' . str_replace(':', '', $mac($id)), "upload $id");
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 3");
$got = $ask('checkout', $id, 'up');
$t->check("one disk, the boot node is no master at the end: the capture lands ($got)", '##' === $got && "upload $id" === $read("master/image$id"));
$t->check('no folder of the check is left', [] === glob($root . '/*/dev/.fog-same-disk-*'));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmRootPath` = '$root/small', `ngmFTPPath` = '$root/small' WHERE `ngmID` = 3");

// Its image is on a storage pool of the master, and the task has no pin (#3128).
$id = $add(2, 2, ['taskForce' => '1']);
$pdo->exec("INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (1, 2, '/pool', '/pool')");
$pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ($id, 2, 1)");
$got = $ask('checkin', $id, 'up');
$t->check(
    "a capture past the pool of its image does not check in ($got)",
    0 === strpos($got, 'This capture does not go to the storage pool that its image uses')
);
$stored = $one("SELECT `taskStateID`, `imageSize` FROM `tasks` JOIN `images` ON `imageID` = `taskImageID` WHERE `taskID` = $id");
$t->check(
    'and it does not start, and the image keeps its size: ' . json_encode($stored),
    '3' !== $stored[0] && 'old size' === $stored[1]
);
$pdo->exec('DELETE FROM `imageOnNode`');
$pdo->exec('DELETE FROM `storageNodePaths`');

// -------------------------------------------------------- 2 and 3. A deploy

foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $id = $add($typeID, 1);
    $pdo->exec("INSERT INTO `softwareStatus` (`sstHostID`, `sstSoftwareID`) VALUES ($id, 1)");
    $got = $ask('checkin', $id, 'down');
    $t->check("$what checks in ($got)", '##@GO' === $got);
    $stored = $one("SELECT `taskStateID`, `taskNFSMemberID` FROM `tasks` WHERE `taskID` = $id");
    $t->check("$what keeps the node of its boot: " . json_encode($stored), ['3', '1'] === $stored);
    $size = $one("SELECT `imageSize` FROM `images` WHERE `imageID` = $id");
    $t->check("$what leaves the image size", ['old size'] === $size);
    $got = $ask('checkout', $id, 'down');
    $t->check("$what checks out ($got)", '##' === $got);
    $stored = $one(
        'SELECT `taskStateID`, `hostLastDeploy` IS NOT NULL, `imageLastDeploy` IS NOT NULL, `imageGeneration`,'
        . " (SELECT COUNT(*) FROM `softwareStatus` WHERE `sstHostID` = $id) FROM `tasks`"
        . ' JOIN `hosts` ON `hostID` = `taskHostID` JOIN `images` ON `imageID` = `taskImageID`'
        . " WHERE `taskID` = $id"
    );
    $t->check(
        "$what sets both deploy times and clears the software results: " . json_encode($stored),
        ['4', '1', '1', '1', '0'] === $stored
    );
    $got = $ask('checkout', $id, 'down');
    $t->check("a second checkout of $what is acknowledged ($got)", '##' === $got);
}

// -------------------------------- 3. A machine with no host record (#3854)

// Its task is Complete, and FOS sends the last message again.
$retry = static function ($typeID, $kind) use ($add) {
    $token = hash('sha256', "raw $typeID $kind");
    $address = sprintf('02:00:00:00:%02x:%02x', 'up' === $kind ? 2 : 1, $typeID);
    $id = $add($typeID, 1, [
        'taskHostID' => null,
        'taskMAC' => $address,
        'taskTokenHash' => hash('sha256', $token),
        'taskStateID' => 4,
        'taskCheckIn' => FOGBase::niceDate()->format('Y-m-d H:i:s')
    ]);
    return [$id, ['mac' => $address, 'fogtoken' => $token]];
};
foreach ([1 => 'Deploy', 102 => 'a custom type=down', 104 => 'a custom multicast'] as $typeID => $what) {
    list($id, $asked) = $retry($typeID, 'down');
    $got = $ask('checkout', $id, 'down', $asked);
    $t->check("a second checkout of $what with no host record is acknowledged ($got)", '##' === $got);
    $got = $ask('checkout', $id, 'down', ['mac' => '02:00:00:00:03:01'] + $asked);
    $t->check("not from another address ($got)", 'No Active Task found for Host:  (02:00:00:00:03:01)' === $got);
    $got = $ask('checkout', $id, 'down', ['fogtoken' => hash('sha256', 'another')] + $asked);
    $t->check("not with another token ($got)", "No Active Task found for Host:  ({$asked['mac']})" === $got);
    $pdo->prepare('UPDATE `tasks` SET `taskCheckIn` = ? WHERE `taskID` = ?')
        ->execute([FOGBase::niceDate('-2 days')->format('Y-m-d H:i:s'), $id]);
    $got = $ask('checkout', $id, 'down', $asked);
    $t->check("and not two days later ($got)", "No Active Task found for Host:  ({$asked['mac']})" === $got);
}
// Type 199 is a custom deploy type that was deleted after the deploy.
foreach ([
    [2, 'down', 'Capture'],
    [101, 'down', 'a custom type=up'],
    [101, 'up', 'a custom type=up that says so'],
    [103, 'down', 'a custom type with neither text'],
    [199, 'down', 'a custom type that is gone']
] as list($typeID, $kind, $what)) {
    list($id, $asked) = $retry($typeID, $kind);
    $got = $ask('checkout', $id, $kind, $asked);
    $t->check(
        "a second checkout of $what with no host record is refused ($got)",
        "No Active Task found for Host:  ({$asked['mac']})" === $got
    );
}

// ------------------------------------------------------- 4. The refusals

foreach ([
    [1, 'down', 'Deploy'],
    [102, 'down', 'a custom type=down'],
    [102, '', 'a custom type=down, with no type in the request,']
] as list($typeID, $kind, $what)) {
    $setting->execute(['IMAGEVERIFYDEPLOYPOLICY', 'require']);
    $id = $add($typeID, 1);
    $got = $ask('checkin', $id, $kind);
    $t->check(
        "Require Verified refuses $what ($got)",
        false !== strpos($got, "Image image$id on node node1 is not verified")
    );
    $stored = $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id");
    $t->check('and its task is queued again: ' . json_encode($stored), ['1'] === $stored);
    $forced = $add($typeID, 1, ['taskForce' => '1']);
    $got = $ask('checkin', $forced, $kind);
    $t->check("also when it is forced ($got)", false !== strpos($got, 'is not verified'));
    $setting->execute(['IMAGEVERIFYDEPLOYPOLICY', 'off']);

    // Still in force. Near, because a TIMESTAMP ends in 2038 on MariaDB 10.5 and MySQL.
    $id = $add($typeID, 1);
    $until = FOGBase::niceDate('+1 day')->format('Y-m-d H:i:s');
    $pdo->exec(
        'INSERT INTO `nfsFailures` (`nfNodeID`, `nfTaskID`, `nfHostID`, `nfGroupID`, `nfDateTime`)'
        . " VALUES (1, $id, $id, 1, '$until')"
    );
    $got = $ask('checkin', $id, $kind);
    $t->check(
        "$what waits when its node failed for the host ($got)",
        false !== strpos($got, 'The node trying to be used is currently unavailable')
    );

    $busy = $add(1, 3, ['taskStateID' => 3]);
    $id = $add($typeID, 3);
    $got = $ask('checkin', $id, $kind);
    $t->check("$what waits for a slot ($got)", 0 === strpos($got, 'No open slots'));
    // The running deploy is now a host that checked in and got in line first.
    $pdo->exec("DELETE FROM `tasks` WHERE `taskID` = $id");
    $pdo->prepare(
        "UPDATE `tasks` SET `taskStateID` = 2, `taskCheckIn` = ?, `taskScheduledStartTime` = '2026-01-01 00:00:00' WHERE `taskID` = ?"
    )->execute([FOGBase::niceDate()->format('Y-m-d H:i:s'), $busy]);
    $id = $add($typeID, 3);
    $got = $ask('checkin', $id, $kind);
    $t->check("$what waits for the host in front ($got)", 0 === strpos($got, 'There are open slots, but there are 1 before me'));
    $pdo->exec("DELETE FROM `tasks` WHERE `taskID` IN ($id, $busy)");
}
foreach ([8 => 'Multi-Cast', 104 => 'a custom mc=yes'] as $typeID => $what) {
    $id = $add($typeID, 2);
    $got = $ask('checkin', $id, 'down');
    $t->check("$what with no session is refused ($got)", 'Invalid Multicast Session' === $got);
    $stored = $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id");
    $t->check('and its task keeps its state: ' . json_encode($stored), ['1'] === $stored);
}

// ---------------------------------------- 5. A custom type with neither text

$setting->execute(['IMAGEVERIFYDEPLOYPOLICY', 'require']);
$id = $add(103, 99);
$put('master/dev/' . str_replace(':', '', $mac($id)), 'not a capture');
$got = $ask('checkin', $id, '');
$t->check("a custom type with neither text checks in ($got)", '##@GO' === $got);
$got = $ask('checkout', $id, '');
$t->check("and checks out ($got)", '##' === $got);
$stored = $one(
    'SELECT `taskStateID`, `imageGeneration`, `imageSize`, `imageLastDeploy` IS NULL, `hostLastDeploy` IS NULL FROM `tasks`'
    . " JOIN `hosts` ON `hostID` = `taskHostID` JOIN `images` ON `imageID` = `taskImageID` WHERE `taskID` = $id"
);
$t->check('and it changes no image and no host time: ' . json_encode($stored), ['4', '1', 'old size', '1', '1'] === $stored);
$t->check('and moves no file', '' === $read("master/image$id"));
$setting->execute(['IMAGEVERIFYDEPLOYPOLICY', 'off']);

// ------------------------------------------------ 6. Is this image in use?

foreach ([2 => 'Capture', 101 => 'a custom type=up'] as $typeID => $what) {
    $id = $add($typeID, 2, ['taskStateID' => 3]);
    $t->check("$what of an image stops a second one", "h$id" === ImageSource::activeCapture($id));
    $t->check("$what keeps the replicator out of its group", [1] === ImageSource::pendingCaptureGroupIDs($id));
    $t->check("$what marks its image as being captured", true === ImageIntegrity::isBeingCaptured($id));
    TaskLog::recordStates([$id]);
    $stored = $one("SELECT `logImageName`, `logStorageNodeID` FROM `taskLog` WHERE `taskID` = $id");
    $t->check("the bulk log row of $what has its image and node: " . json_encode($stored), ["image$id", '2'] === $stored);
}
$pdo->exec('DELETE FROM `tasks` WHERE `taskStateID` = 3');
$running = [];
foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $id = $running[] = $add($typeID, 1, ['taskStateID' => 3]);
    $t->check("$what holds the files of its image on its node", true === ImageIntegrity::isBeingDeployedTo($id, 1));
}
// Not in the bandwidth of unicast deploys: a capture, and a multicast.
foreach ([2, 101, 8, 104, 103] as $typeID) {
    $add($typeID, 1, ['taskStateID' => 3]);
}
$got = (new StorageNode())->set('id', 1)->runningDeployHostIDs();
sort($got);
$t->check('the unicast deploys that run on a node: ' . json_encode($got), $running === $got);

// ----------------------------------------------------------- 7. The slots

$pdo->exec('DELETE FROM `tasks`');
foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $busy = $add($typeID, 3, ['taskStateID' => 3]);
    foreach ([1, 102] as $waiting) {
        $id = $add($waiting, 3);
        $got = $ask('checkin', $id, 'down');
        $t->check("$what takes the slot that a type $waiting task then waits for ($got)", 0 === strpos($got, 'No open slots'));
        $pdo->exec("DELETE FROM `tasks` WHERE `taskID` = $id");
    }
    $pdo->prepare(
        "UPDATE `tasks` SET `taskStateID` = 2, `taskCheckIn` = ?, `taskScheduledStartTime` = '2026-01-01 00:00:00' WHERE `taskID` = ?"
    )->execute([FOGBase::niceDate()->format('Y-m-d H:i:s'), $busy]);
    $id = $add(1, 3);
    $got = (new Task($id))->getInFrontOfHostTasks();
    $t->check("$what is in front, as a deploy: " . json_encode($got), [['hostID' => $busy, 'deploy' => true]] === $got);
    $pdo->exec("DELETE FROM `tasks` WHERE `taskID` IN ($id, $busy)");
}

// A check-in that is too old frees the line for the tasks behind it.
$pass = new \ReflectionMethod(CttScheduler::class, '_commonOutput');
$pass->setAccessible(true);
foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $id = $add($typeID, 1, ['taskStateID' => 2, 'taskCheckIn' => '2026-01-01 00:00:00']);
    ob_start();
    $pass->invoke(new CttScheduler());
    ob_end_clean();
    $stored = $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id");
    $t->check("the scheduler queues $what again when its check-in is too old: " . json_encode($stored), ['1'] === $stored);
}

// A multicast session takes one slot on the master, when its type is listed.
foreach ([
    ['1,8', 8, 'Multi-Cast'],
    ['1,8', 104, 'a custom mc=yes'],
    ['1,8,104', 104, 'a custom mc=yes that is listed too'],
    ['1,104', 104, 'a custom mc=yes that is listed alone']
] as list($used, $typeID, $what)) {
    $setting->execute(['FOG_USED_TASKS', $used]);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    $pdo->exec('DELETE FROM `tasks`');
    $id = $add($typeID, 2, ['taskStateID' => 3]);
    $pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`, `msState`) VALUES ($id, 's$id', 1, 3)");
    $pdo->exec("INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES ($id, $id)");
    $master = new StorageNode(2);
    $got = [$master->getUsedSlotCount(), count(StorageNodeManagement::overviewSlotRows($master, 'active'))];
    $t->check("the session of $what takes one slot, and the page lists it: " . json_encode($got), [1, 1] === $got);
}
$setting->execute(['FOG_USED_TASKS', '1,15,17']);
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$pdo->exec('DELETE FROM `tasks`');

// ------------------------------------------- 8. The rest of the server

// There is no TFTP server here: a cancel only notes the U-Boot files to remove.
FogTestHarness::setStatic(UbootTftpSync::class, '_held', []);
// The snapin job of a host, and its state after the call.
$jobAfter = static function ($hostID, callable $call) use ($pdo, $one) {
    $pdo->exec("INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES ($hostID, $hostID, 1)");
    $pdo->exec("INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES ($hostID, $hostID, 1, 1)");
    $call();
    return $one(
        "SELECT `taskStateID`, `sjStateID`, `stState` FROM `tasks` JOIN `snapinJobs` ON `sjHostID` = `taskHostID`"
        . " JOIN `snapinTasks` ON `stJobID` = `sjID` WHERE `taskID` = $hostID"
    );
};
foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $id = $add($typeID, 1);
    $got = $jobAfter($id, static function () use ($id) {
        (new Task($id))->cancel();
    });
    $t->check("a cancel of $what cancels its snapins: " . json_encode($got), ['5', '5', '5'] === $got);
    $id = $add($typeID, 1);
    $got = $jobAfter($id, static function () use ($id) {
        (new TaskManager())->cancel([$id]);
    });
    $t->check("and so does a bulk cancel: " . json_encode($got), ['5', '5', '5'] === $got);
}
$id = $add(101, 1);
$got = $jobAfter($id, static function () use ($id) {
    (new Task($id))->cancel();
});
$t->check('a cancel of a custom type=up leaves the snapins: ' . json_encode($got), ['5', '1', '1'] === $got);

// The endpoint gets the host by its MAC, and a valid report is accepted.
$report = ['result' => 'passed', 'protocol' => 'NVMe', 'selftest' => '', 'disk' => '/dev/nvme0n1'];
foreach ([
    [1, 'deploy', 'Deploy'],
    [102, 'deploy', 'a custom type=down'],
    [2, 'capture', 'Capture'],
    [101, 'capture', 'a custom type=up']
] as list($typeID, $source, $what)) {
    $id = $add($typeID, 1, ['taskStateID' => 3]);
    $got = HostDiskHealth::refusal(new Host($id), $report + ['source' => $source]);
    $t->check("$what may report disk health ($got)", '' === $got);
    $got = (new TaskManager())->setShutdown([$id], true);
    $stored = $one("SELECT `taskShutdown` FROM `tasks` WHERE `taskID` = $id");
    $t->check("$what takes the shutdown flag: " . json_encode($stored), 1 === $got && ['1'] === $stored);
    $pdo->exec("DELETE FROM `images` WHERE `imageID` = $id");
    $got = (new TaskManager())->reapUnrunnable();
    $t->check(
        "$what with no image can never run: " . json_encode($got),
        [$id] === array_keys($got) && false !== strpos($got[$id], 'image no longer exists')
    );
}
$id = $add(103, 1, ['taskStateID' => 3, 'taskImageID' => 0]);
$got = HostDiskHealth::refusal(new Host($id), $report + ['source' => 'deploy']);
$t->check("a custom type with neither text may not report disk health ($got)", 'The task type does not report disk health' === $got);
$t->check('and it needs no image to run', [] === (new TaskManager())->reapUnrunnable());

$lastDeploy = new \ReflectionMethod(State::class, '_lastDeployEnd');
$lastDeploy->setAccessible(true);
foreach ([1 => 'Deploy', 102 => 'a custom type=down'] as $typeID => $what) {
    $id = $add($typeID, 1, ['taskStateID' => 4, 'taskStateChangedTime' => '2026-01-03 04:05:06']);
    $got = $lastDeploy->invoke(null, $id);
    $t->check("the agent sends its facts again after $what ($got)", '2026-01-03 04:05:06' === $got);
}

$pdo->exec('DELETE FROM `taskLog`');
$log = $pdo->prepare(
    'INSERT INTO `taskLog` (`taskID`, `taskStateID`, `createTime`, `logHostID`, `logTaskTypeID`, `logImageID`, `logImageName`)'
    . " VALUES (?, 3, '2026-01-05 10:00:00', 1, ?, 1, 'image1')"
);
foreach ([1, 2, 8, 101, 102, 104] as $typeID) {
    $log->execute([9000 + $typeID, $typeID]);
}
$got = array_map(static function ($days) {
    return array_sum(array_column($days, 'count'));
}, ImagingStats::runsPerDayByKind(new \DateTimeImmutable('2026-01-04'), new \DateTimeImmutable('2026-01-06')));
ksort($got);
$t->check(
    'the dashboard counts each run as its kind: ' . json_encode($got),
    ['capture' => 2, 'deploy' => 2, 'multicast' => 2] === array_filter($got)
);

$t->finish();
