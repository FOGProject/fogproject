<?php
/**
 * A task the firmware hold keeps waiting takes no place in the image queue
 * (#3479).
 *
 * THE RISK. TaskQueue::checkIn() checks a task in, and then FirmwareHold
 * holds it. Task::getInFrontOfHostTasks() counted each checked-in task of the
 * node and group, so with ten firmware first deploys that wait for a window
 * on a node with ten slots, a normal deploy or a capture waited for the same
 * window.
 *
 * The real TaskQueue::checkIn(), Task, StorageNode and FirmwareHold run here
 * on real rows. Each poll loads its task again, as a request does. The node
 * has two slots.
 *
 *  1. Held by the window, two firmware first deploys and a Firmware Update
 *     task: a later deploy, capture and Deploy - No Snapins each start.
 *  2. Held by the limit: the same.
 *  3. The hold ends: a held task counts again, with the start it had, and two
 *     held tasks do not block each other.
 *  4. Two tasks that run fill the slots, and a later task waits. An unflagged
 *     task in front still counts while the hold is on.
 *  5. A firmware first deploy that started, rebooted for its capsule and came
 *     back to a full node is not held again when the window closed or the
 *     limit is reached: it waits for a slot, counts in front of a later task,
 *     and starts. A deploy that never started is held, and so is a new task of
 *     a host whose earlier task ran its firmware step.
 *  6. The queue count runs no query per task, and with no flagged task in
 *     front it does not read the running count.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/firmware-hold-image-queue-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\FirmwareHold;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('firmware-hold-image-queue');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);
error_reporting(E_ERROR | E_PARSE);

$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmMaxClients`, '
    . '`ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`) VALUES '
    . "(1, 1, 'master', '1', '1', 2, '127.0.0.1', '/images', '/images', 'node', 'node')"
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `images`(`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`) VALUES (1, 'win11', 'win11', 1, 9)");

// Every setting the path reads that a case changes.
$hold = static function ($window, $max) {
    $cache = [];
    foreach ([
        FirmwareHold::WINDOW => $window,
        FirmwareHold::MAX => $max,
        'FOG_USED_TASKS' => '1,2,15,17,30',
        'FOG_CHECKIN_TIMEOUT' => '600',
    ] as $key => $value) {
        $cache[$key] = ['value' => $value, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
// A window that starts two hours from now and ends an hour later: closed.
$zone = \FOG\Base\FOGBase::defaultDisplayTimeZone();
$now = new \DateTimeImmutable('now', $zone);
$closed = $now->modify('+2 hours')->format('H:i') . '-' . $now->modify('+3 hours')->format('H:i');

$DEPLOY = TaskType::DEPLOY;
$CAPTURE = TaskType::CAPTURE;
$NOSNAP = TaskType::DEPLOY_NO_SNAPINS;
$FW = TaskType::FIRMWARE_UPDATE;

// A task of its own host on node 1. The state is queued unless given.
$add = static function ($type, $flag = 0, $state = 1) use ($pdo) {
    static $id = 0;
    $id++;
    $time = \FOG\Base\FOGBase::niceDate()->format('Y-m-d H:i:s');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostImage`) VALUES ($id, 'h$id', 0, 1)");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskNFSMemberID`, '
        . '`taskNFSGroupID`, `taskImageID`, `taskFirmwareFirst`, `taskCheckIn`, `taskScheduledStartTime`) VALUES '
        . "($id, 't$id', $id, $state, $type, 1, 1, 1, $flag, '$time', '$time')"
    );
    return $id;
};
$clear = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `tasks`');
};
$state = static function ($id) use ($pdo) {
    return (int)$pdo->query("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
// One poll of FOS: a new request loads the task and checks it in.
$poll = static function ($id) {
    $Task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => $Task->isImagingTask(),
        'Image' => new Image(1),
        // The constructor sets it. A capture asks it first (#4429).
        'StorageNode' => new StorageNode(1),
    ] as $name => $value) {
        $p = new \ReflectionProperty(\FOG\TaskHandling\TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($Task->get('hostID')));
    ob_start();
    $queue->checkIn();
    return (string)ob_get_clean();
};
$isHeld = static function ($id, $out) use ($state) {
    return 0 === strpos($out, FirmwareHold::PREFIX) && 2 === $state($id);
};
$later = [
    'deploy' => $DEPLOY,
    'capture' => $CAPTURE,
    'Deploy - No Snapins' => $NOSNAP,
];

// 1. Held by the window, more held tasks than slots.
foreach ($later as $label => $type) {
    $clear();
    $hold($closed, '0');
    $held = [$add($DEPLOY, 1), $add($DEPLOY, 1), $add($FW)];
    $ok = true;
    foreach ($held as $id) {
        $ok = $isHeld($id, $poll($id)) && $ok;
    }
    $t->check("window, before a $label: the firmware tasks are held and checked in", $ok);
    $id = $add($type);
    $out = $poll($id);
    $t->check("window: a later $label starts (got '$out')", '##@GO' === $out && 3 === $state($id));
}

// 2. Held by the limit. One firmware update runs and takes one slot of two.
foreach ($later as $label => $type) {
    $clear();
    $hold('', '1');
    $add($DEPLOY, 1, 3);
    $held = [$add($DEPLOY, 1), $add($DEPLOY, 1)];
    $ok = true;
    foreach ($held as $id) {
        $ok = $isHeld($id, $poll($id)) && $ok;
    }
    $t->check("limit, before a $label: the firmware deploys are held and checked in", $ok);
    $id = $add($type);
    $out = $poll($id);
    $t->check("limit: a later $label starts (got '$out')", '##@GO' === $out && 3 === $state($id));
}

// A Deploy - No Snapins that the setting flagged (#3147) takes a slot too, and
// goes on without the firmware step when there is none.
$clear();
$hold('', '1');
$add($NOSNAP, 1, 3);
$id = $add($NOSNAP, 1);
$pdo->exec("UPDATE `tasks` SET `taskFirmwareBySetting` = 1 WHERE `taskID` = $id");
$out = $poll($id);
$t->check(
    "limit: a second flagged Deploy - No Snapins starts without firmware (got '$out')",
    0 === strpos($out, '##@GO') && 3 === $state($id)
    && '0' === (string)$pdo->query("SELECT `taskFirmwareFirst` FROM `tasks` WHERE `taskID` = $id")->fetchColumn()
);

// 3. The hold ends.
$clear();
$hold($closed, '0');
$first = $add($DEPLOY, 1);
$second = $add($DEPLOY, 1);
$poll($first);
$poll($second);
$normal = $add($DEPLOY);
$startsOf = static function () use ($pdo, $first, $second) {
    return $pdo->query("SELECT `taskID`, `taskScheduledStartTime` FROM `tasks` WHERE `taskID` IN ($first, $second)")
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$starts = $startsOf();
$t->check('hold on: no task is in front of the later deploy', 0 === (new Task($normal))->getInFrontOfHostCount());
// FOG_FIRMWARE_WITH_DEPLOY flagged it, so it does not wait (#3147).
$pdo->exec("UPDATE `tasks` SET `taskFirmwareBySetting` = 1 WHERE `taskID` = $first");
$t->check('hold on: a deploy that only the setting flagged keeps its place', 1 === (new Task($normal))->getInFrontOfHostCount());
$pdo->exec("UPDATE `tasks` SET `taskFirmwareBySetting` = 0 WHERE `taskID` = $first");
$hold('', '0');
$t->check('hold over: both tasks count again', 2 === (new Task($normal))->getInFrontOfHostCount());
$t->check('hold over: the second held task is behind the first', 1 === (new Task($second))->getInFrontOfHostCount());
$out = $poll($normal);
$t->check("hold over: the later deploy waits behind them (got '$out')", false !== strpos($out, 'but there are 2 before me on this node'));
$t->check(
    'hold over: each held task keeps its own scheduled start',
    2 === count($starts) && $starts === $startsOf()
);
$out = $poll($second);
$t->check("hold over: the second held task starts first when it asks first (got '$out')", '##@GO' === $out);
$out = $poll($first);
$t->check("hold over: the first held task starts too (got '$out')", '##@GO' === $out);

// 4. Tasks that run, and an unflagged task in line, still count.
$clear();
$hold($closed, '0');
$running = [$add($DEPLOY, 0, 3), $add($DEPLOY, 1, 3)];
$heldID = $add($DEPLOY, 1);
$poll($heldID);
$id = $add($DEPLOY);
$out = $poll($id);
$t->check(
    "full slots: a later deploy waits, with no held task in its count (got '$out')",
    false !== strpos($out, 'No open slots, There are 0 before me on this node') && 2 === $state($id)
);
$next = $add($CAPTURE);
$out = $poll($next);
$t->check("full slots: the deploy in line counts in front of the next task (got '$out')", false !== strpos($out, 'There are 1 before me on this node'));
$pdo->exec("UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = {$running[0]}");
$out = $poll($next);
$t->check("one slot free: the task behind still waits (got '$out')", false !== strpos($out, 'but there are 1 before me on this node'));
$out = $poll($id);
$t->check("one slot free: the task in front starts (got '$out')", '##@GO' === $out);

// 5. A deploy that started its firmware step, rebooted, and came back to a
// full node.
foreach (['window' => [$closed, '0'], 'limit' => ['', '1']] as $label => $settings) {
    $clear();
    $hold('', '0');
    $back = $add($DEPLOY, 1);
    $out = $poll($back);
    $t->check("reboot, $label: the deploy starts while firmware may start (got '$out')", '##@GO' === $out && 3 === $state($back));
    // Two tasks take the slots. The first is a firmware update, so the limit
    // of 1 is reached.
    $busy = [$add($DEPLOY, 1, 3), $add($DEPLOY, 0, 3)];
    $hold(...$settings);
    $out = $poll($back);
    $t->check("reboot, $label: the first poll waits for a slot (got '$out')", 0 === strpos($out, 'No open slots') && 2 === $state($back));
    $out = $poll($back);
    $t->check("reboot, $label: the second poll is not held (got '$out')", 0 === strpos($out, 'No open slots') && 2 === $state($back));
    $never = $add($DEPLOY, 1);
    $out = $poll($never);
    $t->check("reboot, $label: a deploy that never started is held (got '$out')", $isHeld($never, $out));
    $normal = $add($DEPLOY);
    $t->check("reboot, $label: only the started deploy counts in front of a later one", 1 === (new Task($normal))->getInFrontOfHostCount());
    $pdo->exec("UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = {$busy[1]}");
    $out = $poll($back);
    $t->check("reboot, $label: it starts when a slot is free (got '$out')", '##@GO' === $out && 3 === $state($back));
    // The earlier task ends, and its host gets a new one. The host's firmware
    // report is there too.
    $pdo->exec("UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = $back");
    $pdo->exec("INSERT INTO `hostFirmware` (`hfHostID`, `hfDeviceID`, `hfDate`) VALUES ($back, 'a', NOW())");
    $new = $add($DEPLOY, 1);
    $pdo->exec("UPDATE `tasks` SET `taskHostID` = $back WHERE `taskID` = $new");
    $out = $poll($new);
    $t->check("reboot, $label: a new task of the same host is held (got '$out')", $isHeld($new, $out));
}

// 6. The queries of the queue count.
FogTestHarness::holdStorageEpochRead();
$queries = static function ($id) use ($pdo) {
    $Task = new Task($id);
    $read = static function () use ($pdo) {
        return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetchColumn(1);
    };
    $before = $read();
    $Task->getInFrontOfHostTasks();
    return $read() - $before;
};
$cost = static function ($flag, $count, $window, $max) use ($clear, $hold, $add, $queries) {
    $clear();
    $hold($window, $max);
    for ($i = 0; $i < $count; $i++) {
        $add(TaskType::DEPLOY, $flag, 2);
    }
    return $queries($add(TaskType::DEPLOY));
};
$cost(0, 1, '', '0');
$base = $cost(0, 1, '', '0');
$t->check('no flagged task: five in front cost what one costs', $base === $cost(0, 5, '', '0'));
$t->check('no flagged task: a limit adds no query', $base === $cost(0, 5, '', '1'));
$t->check('flagged tasks, no hold set: no query is added', $base === $cost(1, 5, '', '0'));
$one = $cost(1, 1, $closed, '0');
$t->check('flagged tasks, a closed window: the task log is read once for the list', $one > $base && $one === $cost(1, 5, $closed, '0'));
$one = $cost(1, 1, '', '1');
$t->check('flagged tasks, a limit: the running count is read once for the list', $one > $base && $one === $cost(1, 5, '', '1'));

// A capture whose computer started with a node that is not the master now
// (#4429). FOS uploads to that node, so only a restart helps. $poll gives the
// master, node 1, as the node of the checkout.
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmMaxClients`, '
    . '`ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`) VALUES '
    . "(2, 1, 'second', '0', '1', 2, '10.9.9.9', '/images', '/images', 'node', 'node')"
);
$hold('', '0');
$boot = static function ($type, $node, $set = '') use ($pdo, $clear, $add, $poll, $state) {
    $clear();
    if ($set) {
        $pdo->exec("UPDATE `nfsGroupMembers` SET $set WHERE `ngmID` = 2");
    }
    $id = $add($type);
    $pdo->exec("UPDATE `tasks` SET `taskNFSMemberID` = $node WHERE `taskID` = $id");
    $out = $poll($id);
    return [$out, $state($id)];
};
list($out, $now) = $boot($CAPTURE, 2);
$t->check(
    "a capture on a boot node that is no master: refused before the upload, and the task stays queued (got '$out', $now)",
    false !== strpos($out, 'storage node second, which cannot take the capture now') && 1 === $now
);
list($out, $now) = $boot($DEPLOY, 2);
$t->check("a deploy from that node starts (got '$out')", '##@GO' === $out && 3 === $now);
list($out, $now) = $boot($CAPTURE, 2, "`ngmHostname` = '127.0.0.1'");
$t->check("a second record of the same machine: the capture is not refused for its node (got '$out')", '##@GO' === $out);
list($out, $now) = $boot($CAPTURE, 2, "`ngmHostname` = '10.9.9.9', `ngmIsMasterNode` = '1'");
$t->check("the boot node is a master now: the capture starts (got '$out')", '##@GO' === $out);
list($out, $now) = $boot($CAPTURE, 2, "`ngmIsEnabled` = '0'");
$t->check("the boot node is disabled: refused (got '$out', $now)", false !== strpos($out, 'cannot take the capture now') && 1 === $now);


// A capture into a storage pool stays on the node of that pool, also when the
// computer restarts. So the check-in asks about that node, not about node 1.
$pdo->exec(
    'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`)'
    . " VALUES (20, 2, '/pool', '/pool', 'pool-uuid')"
);
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 2, 20)');
$pinned = static function ($isMaster) use ($pdo, $clear, $add, $poll, $state, $CAPTURE) {
    $clear();
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1', `ngmIsMasterNode` = '$isMaster' WHERE `ngmID` = 2");
    $id = $add($CAPTURE);
    $pdo->exec("UPDATE `tasks` SET `taskNFSMemberID` = 2, `taskCapturePathID` = 20 WHERE `taskID` = $id");
    $out = $poll($id);
    return [$out, $state($id)];
};
list($out, $now) = $pinned('0');
$t->check(
    "the node of the storage pool is no master now: refused before the upload, with no word of a restart (got '$out', $now)",
    false !== strpos($out, 'has no enabled master node') && 1 === $now
);
// Node 1 is no master here: only the node of the pool counts.
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0' WHERE `ngmID` = 1");
list($out, $now) = $pinned('1');
$t->check("the node of the storage pool is a master: the capture starts (got '$out', $now)", '##@GO' === $out && 3 === $now);

$t->finish();
