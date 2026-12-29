<?php
/**
 * Where the partition sizes of a capture go while it runs (#4085, #4188).
 *
 * The size list holds one entry per captured partition, each closed by a
 * colon. The old code looked for the size anywhere in the text, so "00" was
 * taken for present in "100:200:" and the partition was dropped.
 *
 * It also cleared `images`.`imageSize` at the check-in and filled it while the
 * capture ran. So a capture that was canceled or failed left no size, or a
 * part of the new one, on an image that still had its old files.
 *
 *  1. What Task::addCapturedSize() stores in `tasks`.`taskCapturedSize`. The
 *     image is not written, and another task keeps its list.
 *  2. A task with NULL there checked in before the upgrade: the same list goes
 *     to the image, and the task keeps its NULL.
 *  3. The real check-in, reports, and then a cancel or a failure: the image
 *     keeps its size. A second check-in starts a new list. Two captures at the
 *     same time do not mix.
 *  4. A check-in that cannot start the list does not start the capture.
 *
 * The checkout is in tests/capture-facts-checkout-db.test.php.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid
 * (efdBoot()).
 *
 * Usage: php tests/image-captured-size-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\TaskHandling\FosProgress;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Webhook\Outbox;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image captured size DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('capturedsize');
$t = new FogChecks();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES (2, 'Capture', 'bug', 'type=up')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`) VALUES (1, 'master', 1, '1', '/images', '/images', '10.9.0.1', 'u', 'p', 10, '1')"
);
// The node is at an address of this machine: online, unasked.
FogTestHarness::setStatic('FOGBase', 'ips', ['10.9.0.1']);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());

$mac = static function (int $id): string {
    return sprintf('02:00:00:00:00:%02x', $id);
};
// One host with its own image and one capture. The number is the ID of all.
$add = static function (int $id, string $image, ?string $sizes) use ($pdo, $mac): Task {
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES ($id, 'h$id', $id)");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '" . $mac($id) . "', '1')");
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageSize`, `imageGeneration`)'
        . ' VALUES (?, ?, ?, 1, 9, ?, 4)'
    )->execute([$id, "image$id", "image$id", $image]);
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
    $pdo->prepare(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . ' `taskNFSMemberID`, `taskCheckIn`, `taskScheduledStartTime`, `taskCapturedSize`) VALUES (?, ?, ?, 1, 2, ?, 1, 1, NOW(), NOW(), ?)'
    )->execute([$id, "t$id", $id, $id, $sizes]);
    return new Task($id);
};
// The size of the image and the list of the task, in this order.
$read = static function (int $id) use ($pdo): array {
    return $pdo->query(
        "SELECT `imageSize`, `taskCapturedSize` FROM `images` JOIN `tasks` ON `taskImageID` = `imageID` WHERE `taskID` = $id"
    )->fetch(\PDO::FETCH_NUM);
};

// ------------------------------------------------- 1 and 2. What is stored

$cases = [
    'a size that is only part of an entry is added' => ['100:200:', '00', '100:200:00:'],
    'a size the list holds changes nothing' => ['100:200:', '200', '100:200:'],
    'the first entry counts as held' => ['100:200:', '100', '100:200:'],
    'a list with no last colon gets one first' => ['100', '200', '100:200:'],
    'an entry with no last colon counts as held' => ['100', '100', '100'],
    'an empty list gets no leading colon' => ['', '100', '100:'],
];
$Task = $add(1, '', '');
$add(2, '300:', '400:');
$Old = $add(3, '', null);
$onTask = $pdo->prepare('UPDATE `tasks` SET `taskCapturedSize` = ? WHERE `taskID` = 1');
$onImage = $pdo->prepare('UPDATE `images` SET `imageSize` = ? WHERE `imageID` = ?');
foreach ($cases as $what => list($stored, $size, $want)) {
    $onTask->execute([$stored]);
    $onImage->execute(['1000:2000:', 1]);
    $Task->addCapturedSize($size);
    $got = $read(1);
    $t->check("$what, and the image is not written: '$stored' plus '$size' " . json_encode($got), ['1000:2000:', $want] === $got);

    $onImage->execute([$stored, 3]);
    $Old->addCapturedSize($size);
    $got = $read(3);
    $t->check("a capture from before the upgrade: $what: '$stored' plus '$size' " . json_encode($got), [$want, null] === $got);
}
$t->check('another image and another task keep their lists', ['300:', '400:'] === $read(2));

// ------------------------------------- 3. Check-in, reports, and the end

// The real check-in, on the TaskQueue that its constructor makes for the task.
$checkIn = static function (int $id) use ($mac): string {
    $_POST = ['mac' => $mac($id)];
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $Task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task, 'imagingTask' => $Task->isImagingTask(), 'Image' => $Task->getImage(), 'StorageNode' => new StorageNode(1),
    ] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    ob_start();
    $queue->checkIn();
    $_POST = [];
    return trim((string)ob_get_clean());
};
$report = static function (int $id, int $bytes): void {
    FosProgress::apply(new Task($id), (array)FosProgress::parse([
        'bytes_done' => 1, 'bytes_total' => 2, 'rate_bps' => 1, 'elapsed_s' => 1, 'remaining_s' => 1, 'partition_bytes' => $bytes,
    ]));
};
$state = static function (int $id) use ($pdo): int {
    return (int)$pdo->query("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
$ends = [
    'canceled' => [5, static function (Task $Task): void {
        $Task->cancel();
    }],
    // What TaskError does with the error report of FOS.
    'failed' => [6, static function (Task $Task): void {
        $Task->endOnce(TaskState::getFailedState(), Outbox::TASK_FAILED);
    }],
];
$id = 10;
foreach ($ends as $what => list($want, $end)) {
    $add(++$id, '1000:2000:', null);
    $got = $checkIn($id);
    $t->check("the capture that is $what checks in ($got)", '##@GO' === $got);
    $t->check('the image keeps its size at the check-in: ' . json_encode($read($id)), ['1000:2000:', ''] === $read($id));
    $report($id, 1500);
    $t->check('the first partition goes on the task: ' . json_encode($read($id)), ['1000:2000:', '1500:'] === $read($id));
    $end(new Task($id));
    $t->check("the task is $what", $want === $state($id));
    $t->check("the image of the $what capture has its old size: " . json_encode($read($id)), '1000:2000:' === $read($id)[0]);
}

$add(20, '1000:2000:', null);
$add(21, '3000:', null);
$checkIn(20);
$checkIn(21);
foreach ([[20, 1500], [21, 1500], [21, 4000], [20, 2500], [20, 1500]] as list($which, $bytes)) {
    $report($which, $bytes);
}
$t->check(
    'two captures at the same time do not mix their sizes: ' . json_encode([$read(20), $read(21)]),
    [['1000:2000:', '1500:2500:'], ['3000:', '1500:4000:']] === [$read(20), $read(21)]
);
$got = $checkIn(20);
$t->check("a second check-in starts a new list: $got " . json_encode($read(20)), '##@GO' === $got && ['1000:2000:', ''] === $read(20));
$t->check('and the other capture keeps its list', ['3000:', '1500:4000:'] === $read(21));

// Each save() of a task that was read before a report keeps the list.
$Stale = new Task(21);
$report(21, 5000);
$Stale->set('pct', 50)->save();
$t->check('a save of the task does not write the list: ' . json_encode($read(21)), '1500:4000:5000:' === $read(21)[1]);

// --------------------------------- 4. A check-in that cannot start the list

$add(30, '1000:2000:', null);
$pdo->exec('ALTER TABLE `tasks` DROP COLUMN `taskCapturedSize`');
$got = $checkIn(30);
$t->check("a check-in that cannot start the list is refused ($got)", 'Failed to update Task' === $got);
$t->check(
    'and the capture does not run, and the image keeps its size',
    3 !== $state(30) && '1000:2000:' === $pdo->query('SELECT `imageSize` FROM `images` WHERE `imageID` = 30')->fetchColumn()
);

$t->finish();
