<?php
/**
 * A capture never touches the files of another image or of another capture
 * (#3531, #3532).
 *
 * FOG_TEST_SERIAL: forces two landings to overlap on a server-wide GET_LOCK and waits for its timeout; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. A capture replaces the whole image folder. With a second landing
 * in the same folder, each deletes the copy that the other moved aside. With
 * the folder of another image inside, that image goes with the old copy.
 *
 * Runs the real TaskQueue::checkout() on real folders, one process for each
 * capture. Only the SSH session is a double: it works on the local disk.
 *
 *  1. Capture A stops between its two renames. Capture B, of another image
 *     with the same path, gets no lock in time: a clear text, nothing moves,
 *     its upload stays, the task never completes and no event is written.
 *  2. Capture C waits for A. Both land, and each replaced copy is kept.
 *  3. A second capture of one image that waited counts from the new
 *     generation, so its replaced copy has the right number.
 *  4. A landing that throws frees the lock.
 *  5. An image inside the folder: the capture is refused and names both
 *     images, in the answer and in the audit row. Nothing moves.
 *  6. Allowed: the inner image, a folder with the same start of its name,
 *     and an image inside that is on no storage group of the node and has no
 *     folder there. With a folder there, the capture is refused.
 *  7. A kept copy of another image, at any depth: refused. Allowed: a copy of
 *     the image itself, of an image that is gone, one whose delete began, one
 *     in a chunk store, and one behind a link.
 *  8. A change of the image row during the wait is not written back. With
 *     another path, or no row, the capture is refused and its upload stays.
 *  9. The image store of another storage node record of the machine is in this
 *     one, or around it (#3890): a capture that would replace that store, or
 *     files in it, is refused before it starts and at the checkout, with the
 *     history on and off. So is one when FOG cannot tell whether the record is
 *     the same machine, or cannot read it. A capture that touches no such
 *     store lands.
 *
 * 10. No storage group of the image has an enabled master node (#4429): the
 *     capture is refused before it starts. One group that has one is enough,
 *     and a plugin that chooses the group is asked at the check-in.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-keeps-other-images-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Exception\ImageProtected;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP capture keeps other images DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

/** The SFTP session to the node: it can refuse, or stop in the middle. */
class CkoSsh extends LocalDiskSsh
{
    /** @var bool the connect fails, so the landing throws */
    public static $refuse = false;
    /** @var bool stop after the old image is moved aside, until a line comes in */
    public static $stop = false;

    public function connect($a = '', $port = 22)
    {
        return !self::$refuse;
    }
    public function sftp_rename($from, $to)
    {
        $done = parent::sftp_rename($from, $to);
        if (self::$stop && '.movetmp' === substr($to, -8)) {
            self::$stop = false;
            fwrite(STDOUT, "aside\n");
            fgets(STDIN);
        }
        return $done;
    }
}

/**
 * Runs the checkout of one capture task. Task, host and MAC have one number.
 *
 * @param int $id   the task
 * @param int $wait the seconds to wait for another landing
 *
 * @return string what the client gets
 */
function ckoCheckout($id, $wait)
{
    FogTestHarness::setStatic(TaskQueue::class, '_landingWait', $wait);
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CkoSsh());
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $_POST['mac'] = sprintf('aa:bb:cc:dd:ee:%02d', $id);
    $task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    $node = new StorageNode((int)$task->get('storagenodeID'));
    foreach (['Task' => $task, 'Image' => $task->getImage(), 'StorageNode' => $node] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    ob_start();
    $queue->checkout();
    return (string)ob_get_clean();
}

// A capture in a process of its own: --capture <task> <wait> <1 to stop>.
if ('--capture' === ($argv[1] ?? '')) {
    FogTestHarness::boot('capture-keeps-other-images-child');
    $link = efdConnect((string)getenv('CKO_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('CKO_DB'));
    CkoSsh::$stop = '1' === $argv[4];
    fwrite(STDOUT, 'answer ' . ckoCheckout((int)$argv[2], (int)$argv[3]) . "\n");
    FogTestHarness::verdict();
}

$pdo = efdBoot('capturekeeps');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$root = tempnam(sys_get_temp_dir(), 'cko');
unlink($root);
mkdir($root);
register_shutdown_function([LocalDiskSsh::class, 'remove'], $root);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$node = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES (?, ?, ?, '1', ?, ?, '1', ?, 'u', 'p')"
);
$node->execute([1, 'node1', 1, $root, $root, '10.9.0.1']);
$node->execute([2, 'node2', 2, $root, $root, '10.9.0.2']);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");

$addImage = static function ($id, $name, $path, $group = 1) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageArchiveKeep`, `imageGeneration`)'
        . ' VALUES (?, ?, ?, 1, 9, 5, 1)'
    )->execute([$id, $name, $path]);
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, $group, 1)");
};
$tasks = 0;
// A new capture task, with its upload in dev/<MAC>. The host is not in the
// database under test for anything but its row. Node and group have one number.
$addCapture = static function ($image, $node = 1, $store = '') use ($pdo, $root, &$tasks) {
    $id = ++$tasks;
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($id, 'h$id')");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES ($id, 't$id', $id, 3, 2, $image, $node, $node)"
    );
    mkdir($dir = sprintf('%s/dev/aabbccddee%02d', $root . $store, $id), 0777, true);
    file_put_contents($dir . '/d1p1.img', "upload $id");
    return $id;
};
$put = static function ($path, $text) use ($root) {
    @mkdir($root . '/' . $path, 0777, true);
    file_put_contents($root . '/' . $path . '/d1p1.img', $text);
};
// Every file below the root, path => content.
$tree = static function () use ($root) {
    $files = [];
    $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
    foreach ($all as $file) {
        if ($file->isLink()) {
            continue;
        }
        $files[substr($file->getPathname(), strlen($root) + 1)] = file_get_contents($file->getPathname());
    }
    ksort($files);
    return $files;
};
// [state, task.completed events] of a task.
$stored = static function ($id) use ($pdo) {
    return array_map('intval', $pdo->query(
        'SELECT `taskStateID`, (SELECT COUNT(*) FROM `webhookEvents` WHERE `wevTaskID` = `taskID`'
        . " AND `wevWireName` = 'task.completed') FROM `tasks` WHERE `taskID` = $id"
    )->fetch(\PDO::FETCH_NUM));
};
// Starts a capture in its own process: [the process, its pipes].
$start = static function ($id, $wait, $stop = false) use ($database) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--capture', (string)$id, (string)$wait, $stop ? '1' : '0'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), ['CKO_DB' => $database])
    );
    return [$proc, $pipes];
};
// Lets a capture go on, and returns what its client gets.
$end = static function (array $run) {
    // The process can be gone: then its answer says so, not a notice here.
    @fwrite($run[1][0], "go\n");
    fclose($run[1][0]);
    $said = (string)stream_get_contents($run[1][1]);
    fclose($run[1][1]);
    proc_close($run[0]);
    $at = strpos($said, 'answer ');
    return false === $at ? 'no answer: ' . $said : trim(substr($said, $at + 7));
};
// Waits until another connection waits for a lock, or the process ends.
$waits = static function (array $run) use ($pdo) {
    for ($i = 0; $i < 200; $i++) {
        $found = $pdo->query(
            "SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT GET_LOCK(%' AND `ID` <> CONNECTION_ID()"
            . ' AND `DB` = DATABASE()'
        )->fetchColumn();
        if ($found > 0) {
            return true;
        }
        if (!proc_get_status($run[0])['running']) {
            return false;
        }
        usleep(50000);
    }
    return false;
};

// ------------------------------------------- 1 and 2: two images, one path

$addImage(1, 'Win A', 'win');
// The same folder in another spelling.
$addImage(2, 'Win B', '/Win/');
$addImage(3, 'Win C', 'win/');
$put('win', 'the old image');
$a = $addCapture(1);
$b = $addCapture(2);
$c = $addCapture(3);
$runA = $start($a, 30, true);
$t->check('capture A has moved the old image aside', "aside\n" === fgets($runA[1][1]));
$before = $tree();
$got = ckoCheckout($b, 1);
$t->check(
    "a landing that gets no lock in time says why ($got)",
    false !== strpos($got, 'Another capture or a remote pull is still replacing the files in ')
        && false !== strpos($got, 'on storage node node1. This upload is kept')
);
$t->check('and it moves and deletes nothing', $before === $tree());
$t->check('and its task is open, with no event: ' . json_encode($stored($b)), [3, 0] === $stored($b));

$runC = $start($c, 30);
$t->check('capture C waits for capture A', $waits($runC));
$gotA = $end($runA);
$gotC = $end($runC);
$t->check("capture A lands ($gotA)", '##' === $gotA);
$t->check("then capture C lands ($gotC)", '##' === $gotC);
$now = $tree();
$t->check(
    'the files of C are the image, and the old image and the files of A are kept: ' . json_encode($now),
    "upload $c" === ($now['win/d1p1.img'] ?? '')
        && 1 === count(array_keys($now, 'the old image', true))
        && 1 === count(array_keys($now, "upload $a", true))
        && 1 === count(array_keys($now, "upload $b", true))
);

// -------------------------------------------------- 3: one image, two hosts

$addImage(4, 'One', 'one');
$put('one', 'the old one');
$a = $addCapture(4);
$b = $addCapture(4);
$runA = $start($a, 30, true);
fgets($runA[1][1]);
$runB = $start($b, 30);
$t->check('the second capture of an image waits for the first', $waits($runB));
$gotA = $end($runA);
$gotB = $end($runB);
$t->check("both land ($gotA, $gotB)", '##' === $gotA && '##' === $gotB);
$now = $tree();
$t->check(
    'each replaced copy has the number of its own generation: ' . json_encode($now),
    'the old one' === ($now['one.movetmp.img4.gen1/d1p1.img'] ?? '')
        && "upload $a" === ($now['one.movetmp.img4.gen2/d1p1.img'] ?? '')
        && "upload $b" === ($now['one/d1p1.img'] ?? '')
);
$t->check(
    'and the generation went up twice',
    '3' === (string)$pdo->query('SELECT `imageGeneration` FROM `images` WHERE `imageID` = 4')->fetchColumn()
);

// ------------------------------------------------ 4: a landing that throws

$a = $addCapture(4);
CkoSsh::$refuse = true;
$got = ckoCheckout($a, 1);
CkoSsh::$refuse = false;
$t->check("a landing with no session to the node fails ($got)", 'Unable to connect to ssh during move upload' === $got);
$got = $end($start($a, 1));
$t->check("and the next one gets the lock at once ($got)", '##' === $got);

// ------------------------------------------------- 5: an image in the folder

$addImage(5, 'Lab outer', 'lab');
$addImage(6, 'Lab inner', '/lab//win11/');
$put('lab', 'the outer image');
$put('lab/win11', 'the inner image');
$a = $addCapture(5);
$before = $tree();
$got = ckoCheckout($a, 1);
$t->check(
    "a capture around another image is refused, and names both ($got)",
    0 === strpos($got, 'The folder of image Lab outer contains the folder of image Lab inner, ')
        && false !== strpos($got, 'Change the image path of Lab outer ')
);
$t->check('and nothing moved', $before === $tree());
$t->check('and the task is open, with no event: ' . json_encode($stored($a)), [3, 0] === $stored($a));
$row = (string)json_encode($pdo->query(
    "SELECT * FROM `auditLog` WHERE `alType` = 'task.complete' ORDER BY `alID` DESC LIMIT 1"
)->fetch(\PDO::FETCH_ASSOC));
$t->check(
    "and the audit row of the task names both ($row)",
    false !== strpos($row, 'image Lab outer contains the folder of image Lab inner')
);

// ------------------------------------------ 6: allowed, and another group

$got = ckoCheckout($b = $addCapture(6), 1);
$now = $tree();
$t->check("the inner image can be captured ($got)", '##' === $got && 'the outer image' === ($now['lab/d1p1.img'] ?? ''));
$addImage(7, 'Sib', 'sib');
$addImage(8, 'Sib two', 'sib2/win11');
$addImage(9, 'Elsewhere', '/sib//Win11/', 2);
$put('sib', 'the old sib');
$put('sib2/win11', 'the sibling');
$got = ckoCheckout($a = $addCapture(7), 1);
$now = $tree();
$t->check(
    "a folder with the same start of its name, and an image on another group with no folder here, stop nothing ($got)",
    '##' === $got && "upload $a" === ($now['sib/d1p1.img'] ?? '') && 'the sibling' === ($now['sib2/win11/d1p1.img'] ?? '')
);
$put('sib/Win11', 'the files of Elsewhere');
$a = $addCapture(7);
$before = $tree();
$got = ckoCheckout($a, 1);
$t->check(
    "an image on another group with its folder here stops the capture ($got)",
    0 === strpos($got, 'The folder of image Sib contains the folder of image Elsewhere, ')
);
$t->check('and nothing moved, and the task is open', $before === $tree() && [3, 0] === $stored($a));

// -------------------------------------------- 7: a kept copy in the folder

$addImage(10, 'Deep', 'deep');
$addImage(11, 'Moved', 'moved');
$put('deep', 'the old deep');
$put('deep/a/b.movetmp.img11.gen1', 'the kept copy');
$a = $addCapture(10);
$before = $tree();
$got = ckoCheckout($a, 1);
$t->check(
    "a kept copy of another image stops the capture, and the text names both ($got)",
    0 === strpos($got, "The folder of image Deep contains $root/deep/a/b.movetmp.img11.gen1, a kept copy of image Moved, ")
);
$t->check('and nothing moved, and the task is open', $before === $tree() && [3, 0] === $stored($a));
LocalDiskSsh::remove($root . '/deep/a');
$put('deep/a/b.movetmp.img999.gen1', 'no such image');
$put('deep/a/c.movetmp.img11.gen2.drop', 'its delete began');
$put('deep/a/d.movetmp.img10.gen1', 'its own');
$put('deep/.chunks/e.movetmp.img11.gen1', 'not a folder of an image');
$put('linked/f.movetmp.img11.gen1', 'behind a link');
symlink($root . '/linked', $root . '/deep/a/link');
symlink($root . '/linked', $root . '/deep/a/g.movetmp.img11.gen1');
$got = ckoCheckout($a, 1);
$now = $tree();
$t->check(
    "what is no kept copy of another image stops nothing ($got)",
    '##' === $got && "upload $a" === ($now['deep/d1p1.img'] ?? '')
        && 'behind a link' === ($now['linked/f.movetmp.img11.gen1/d1p1.img'] ?? '')
);

// ---------------------------------------- 8: the image changes in the wait

$addImage(12, 'Wait', 'wait');
$put('wait', 'the old wait');
$image = static function () use ($pdo) {
    return implode(' ', $pdo->query(
        'SELECT `imagePath`, `imageProtect`, `imageDesc`, `imageGeneration` FROM `images` WHERE `imageID` = 12'
    )->fetch(\PDO::FETCH_NUM));
};
// Capture A lands. $change runs while capture B of the image waits for it.
$race = static function ($id, $change) use ($pdo, $addCapture, $start, $end, $waits) {
    $a = $addCapture($id);
    $b = $addCapture($id);
    $runA = $start($a, 30, true);
    fgets($runA[1][1]);
    $runB = $start($b, 30);
    $waited = $waits($runB);
    $pdo->exec($change);
    $end($runA);
    return [$b, $waited, $end($runB)];
};
list(, $waited, $got) = $race(12, "UPDATE `images` SET `imageProtect` = 1, `imageDesc` = 'new' WHERE `imageID` = 12");
$t->check("a capture that waited lands ($got)", $waited && '##' === $got);
$t->check('and writes no old value back: ' . $image(), 'wait 1 new 3' === $image());

list($b, $waited, $got) = $race(12, "UPDATE `images` SET `imagePath` = 'wait2' WHERE `imageID` = 12");
$now = $tree();
$upload = sprintf('dev/aabbccddee%02d/d1p1.img', $b);
$t->check(
    "with another path the capture that waited is refused ($got)",
    $waited && 0 === strpos($got, 'The path of image Wait changed while its capture waited. ')
);
$t->check(
    'its upload stays, the new path stays, and the task is open: ' . $image(),
    "upload $b" === ($now[$upload] ?? '') && 0 === strpos($image(), 'wait2 ') && [3, 0] === $stored($b)
);
$got = ckoCheckout($b, 1);
$t->check("the next try lands at the new path ($got)", '##' === $got && "upload $b" === ($tree()['wait2/d1p1.img'] ?? ''));

$addImage(13, 'Gone', 'gone');
$put('gone', 'the old gone');
list($b, $waited, $got) = $race(13, 'SET FOREIGN_KEY_CHECKS = 0; DELETE FROM `images` WHERE `imageID` = 13');
$t->check(
    "with no image row the capture that waited is refused ($got)",
    $waited && 0 === strpos($got, 'Image Gone could not be read after its capture waited. It may be deleted. ')
);
$t->check(
    'and its upload stays, and no image row came back',
    "upload $b" === ($tree()[sprintf('dev/aabbccddee%02d/d1p1.img', $b)] ?? '')
        && '0' === (string)$pdo->query('SELECT COUNT(*) FROM `images` WHERE `imageID` = 13')->fetchColumn()
);

// ------------------------------------ 9: another store of the same machine

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (3, 'g3'), (4, 'g4')");
$node->execute([3, 'node3', 3, $root, $root, '10.9.1.1']);
$node->execute([4, 'node4', 4, $root, $root, '10.9.1.1']);
$addImage(20, 'Mine', 'branch', 3);
$addImage(21, 'Theirs', 'win', 4);
/**
 * Captures image Mine on node3. Node4 is the other record, and has image
 * Theirs. The case gives what differs from the first form of the issue.
 *
 * @return array [the refusal before the start, '' for none; what the client
 *               gets; every file before the checkout; and after it; the task;
 *               the file of the upload]
 */
$capture = static function (array $case) use ($pdo, $root, $put, $tree, $addCapture) {
    $case += [
        'keep' => 0, 'mine' => 'branch', 'theirs' => 'win', 'on' => '/m', 'store' => '/m/branch', 'export' => null,
        'host' => '10.9.1.1', 'enabled' => '1', 'both' => false, 'home' => 3, 'extra' => null, 'item' => null, 'away' => null, 'group' => 4
    ];
    LocalDiskSsh::remove($root . '/m');
    LocalDiskSsh::remove($root . '/n');
    $set = $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmFTPPath` = ?, `ngmRootPath` = ?, `ngmHostname` = ?, `ngmIsEnabled` = ? WHERE `ngmID` = ?');
    $set->execute([$root . $case['on'], $root . $case['on'], '10.9.1.1', '1', 3]);
    $set->execute([$root . $case['store'], $root . ($case['export'] ?? $case['store']), $case['host'], $case['enabled'], 4]);
    $set = $pdo->prepare('UPDATE `images` SET `imagePath` = ?, `imageArchiveKeep` = ?, `imageGeneration` = 1 WHERE `imageID` = ?');
    $set->execute([$case['mine'], $case['keep'], 20]);
    $set->execute([$case['theirs'], $case['keep'], 21]);
    $pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 20 AND `igaStorageGroupID` = 4');
    $pdo->prepare('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = ? WHERE `igaImageID` = 20')->execute([$case['home']]);
    $pdo->prepare('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = ? WHERE `igaImageID` = 21')->execute([$case['group']]);
    if ($case['both']) {
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (20, 4)');
    }
    foreach (['nodeAddresses', 'syncPaths', 'syncPathGroupAssoc'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    if ($case['extra']) {
        $pdo->prepare('INSERT INTO `nodeAddresses` (`naStorageNodeID`, `naAddress`, `naFamily`) VALUES (4, ?, 4)')->execute([$case['extra']]);
    }
    // A sync item of group [1] at the path [0].
    if ($case['item']) {
        $pdo->prepare("INSERT INTO `syncPaths` (`spID`, `spName`, `spPath`) VALUES (1, 'Item', ?)")->execute([$case['item'][0]]);
        $pdo->prepare('INSERT INTO `syncPathGroupAssoc` (`spgaSyncPathID`, `spgaStorageGroupID`) VALUES (1, ?)')->execute([$case['item'][1]]);
    }
    // The files of a record of another machine are not on this disk.
    $here = '10.9.1.2' !== $case['host'];
    foreach ($here ? [$case['on'], $case['store'], $case['export'] ?? $case['store']] : [$case['on']] as $store) {
        @mkdir($root . $store, 0777, true);
        file_put_contents($root . $store . '/.mntcheck', '');
    }
    $put(ltrim($case['on'], '/') . '/' . $case['mine'], 'the old files of Mine');
    if ($here) {
        $put(ltrim($case['store'], '/') . '/' . $case['theirs'], 'the files of Theirs');
    }
    if ($case['away']) {
        $pdo->exec("RENAME TABLE `{$case['away']}` TO `away`");
    }
    $early = '';
    try {
        (new Image(20))->assertCapturable();
    } catch (\Exception $e) {
        $early = ($e instanceof ImageProtected ? '' : get_class($e) . ' ') . $e->getCode() . ' ' . $e->getMessage();
    }
    $id = $addCapture(20, 3, $case['on']);
    $before = $tree();
    $got = ckoCheckout($id, 1);
    if ($case['away']) {
        $pdo->exec("RENAME TABLE `away` TO `{$case['away']}`");
    }
    return [
        $early, $got, $before, $tree(), $id,
        sprintf('%s/dev/aabbccddee%02d/d1p1.img', ltrim($case['on'], '/'), $id)
    ];
};
$ofStore = 'The folder of image Mine is, holds or is part of the image store of storage node node4, ';
$ofImage = 'The folder of image Mine is, or contains, the folder of image Theirs in the image store of another storage node record ';
$unknown = 'FOG cannot tell whether 10.9.1.1 and node.invalid (storage node node4) are one machine';
$kept = ' This upload is kept in the capture folder, and nothing was moved or deleted.';
$inner = ['mine' => 'branch/win'];
foreach ([
    'the folder is the store of the other record' => [[], $ofStore],
    'the folder is the one of an image in that store' => [$inner, $ofImage],
    'the folder holds that store' => [['store' => '/m/branch/deep'], $ofStore],
    'the folder holds the folder of an image in that store' => [['theirs' => 'win/office'] + $inner, $ofImage],
    'the folder is where that store has its uploads' => [['mine' => 'branch/Dev'], $ofStore],
    'the folder is in the uploads over HTTPS of that store' => [['mine' => 'branch/dev-https/x'], $ofStore],
    'the folder is a sync item of that store' => [['mine' => 'branch/drivers', 'item' => ['Drivers/', 4]], $ofStore],
    'the folder is in a sync item of that store' => [['mine' => 'branch/drivers/w11', 'item' => ['drivers', 4]], $ofStore],
    'the folder holds a sync item of that store' => [['mine' => 'branch/tools', 'item' => ['tools/x', 4]], $ofStore],
    'that store is around this one' => [['on' => '/m/branch', 'store' => '/m', 'mine' => 'win', 'theirs' => 'branch/win'], $ofImage],
    'only the exported path of the other record is the folder' => [['store' => '/m', 'export' => '/m/branch'], $ofStore],
    'a sync item in the reserved folder that holds this store' => [
        ['on' => '/m/dev', 'store' => '/m', 'mine' => 'postinitscripts', 'item' => ['dev/postinitscripts', 4]], $ofStore
    ],
    'another spelling' => [['mine' => '/Branch//Win/', 'theirs' => 'WIN'], $ofImage],
    'another address of the machine in the other record' => [['host' => '10.9.1.7', 'extra' => '10.9.1.1'], $ofStore],
    'the other record is disabled' => [['enabled' => '0'], $ofStore],
    'the other record is disabled, and the folder is the one of its image' => [['enabled' => '0'] + $inner, $ofImage],
    'a name that does not resolve, and the folder is the store' => [['host' => 'node.invalid'], $unknown],
    'a name that does not resolve, and the folder is the one of an image' => [['host' => 'node.invalid'] + $inner, $unknown]
] as $what => list($case, $why)) {
    foreach ([0, 3] as $keep) {
        list($early, $got, $before, $after, $id, $upload) = $capture(['keep' => $keep] + $case);
        $name = "$what, keep $keep";
        $t->check("$name: refused before it starts ($early)", 0 === strpos($early, "400 $why"));
        $t->check("$name: the checkout gives the same reason ($got)", substr($early, 4) . $kept === $got);
        $t->check("$name: every file is there: " . json_encode($after), $before === $after);
        $t->check(
            "$name: the files of Theirs, .mntcheck and the upload are among them",
            2 <= count(preg_grep('#(^|/)\.mntcheck$#', array_keys($after))) && "upload $id" === ($after[$upload] ?? '')
                && in_array('the files of Theirs', $after, true)
        );
        $t->check("$name: the task is open, with no event: " . json_encode($stored($id)), [3, 0] === $stored($id));
    }
}

$same = ['mine' => 'win', 'store' => '/m'];
foreach ([
    'a recapture, and the other record is elsewhere' => ['mine' => 'win', 'store' => '/n'],
    'a recapture on two records with one path' => ['both' => true, 'theirs' => 'other'] + $same,
    'the store is in the uploads of the store around it' => ['on' => '/m/dev', 'store' => '/m', 'mine' => 'win'],
    'the store is in a sync item of the store around it' => ['on' => '/m/tools/b', 'store' => '/m', 'mine' => 'win', 'item' => ['tools', 4]],
    'and with an unknown name in the other record' => ['both' => true, 'theirs' => 'other', 'host' => 'node.invalid'] + $same,
    'a recapture beside a store in this one' => ['mine' => 'win'],
    'a new folder in the other store' => ['mine' => 'branch/new'],
    'a sync item that is not in the other store' => ['mine' => 'branch/drivers', 'item' => ['drivers', 3]],
    'the image is in the other store too, and its path there names a folder in this one' => ['both' => true, 'mine' => 'branch/branch'],
    'a folder that only starts the same as the store' => ['mine' => 'bran'],
    'a store that only starts the same as the folder' => ['store' => '/m/branch2'],
    'the same paths on another machine' => ['host' => '10.9.1.2'],
    'the same image folder on another machine' => ['host' => '10.9.1.2'] + $inner,
    'an unknown name, and its store is elsewhere' => ['host' => 'node.invalid', 'store' => '/n'],
    'an unknown name, and its store has another image' => ['host' => 'node.invalid', 'mine' => 'branch/new']
] as $what => $case) {
    foreach ([0, 3] as $keep) {
        $here = '10.9.1.2' !== ($case['host'] ?? '');
        list($early, $got, , $after, $id) = $capture(['keep' => $keep] + $case);
        $t->check("$what, keep $keep: it can start ($early)", '' === $early);
        $t->check(
            "$what, keep $keep: it lands ($got) " . json_encode($after),
            '##' === $got && "upload $id" === ($after[ltrim($case['on'] ?? '/m', '/') . '/' . ($case['mine'] ?? 'branch') . '/d1p1.img'] ?? '')
                && $here === in_array('the files of Theirs', $after, true)
                && ($keep > 0) === in_array('the old files of Mine', $after, true)
        );
    }
}
// Two images that share one folder: as on one record (1 and 2 above).
list($early, $got, , $after, $id) = $capture($same);
$t->check(
    "two images with one folder on two records with one path: it lands ($early $got)",
    '' === $early && '##' === $got && "upload $id" === ($after['m/win/d1p1.img'] ?? '')
);

// A plugin sends the capture to a group that is not the one of the image.
list($early, $got, $before, $after, $id) = $capture(['home' => 1]);
$t->check(
    "on a node that only the checkout knows: the checkout refuses it ($early $got)",
    '' === $early && 0 === strpos($got, $ofStore) && $before === $after && [3, 0] === $stored($id)
);

// Theirs is not in the group of node4, but it has its files there.
foreach ([0, 3] as $keep) {
    list($early, $got, $before, $after, $id) = $capture(['keep' => $keep, 'theirs' => 'win//Office/', 'group' => 2] + $inner);
    $t->check(
        "keep $keep, a folder inside of an image that left that store: the checkout refuses it ($early $got)",
        '' === $early && 0 === strpos($got, 'The folder of image Mine contains the folder of image Theirs, ')
            && $before === $after && in_array('the files of Theirs', $after, true) && [3, 0] === $stored($id)
    );
}
// The same folder can be the one of Mine: nothing says that it is not.
list($early, $got, , $after, $id) = $capture(['theirs' => 'win', 'group' => 2] + $inner);
$t->check(
    "an image that is not in that store, with the same path in it, stops nothing ($early $got)",
    '' === $early && '##' === $got && "upload $id" === ($after['m/branch/win/d1p1.img'] ?? '')
);

// Mine is in group 4 too, on another machine, and a store is over its folder
// there. A site of that group would send the capture there, so it cannot start.
// The checkout knows the node, and asks for that one only.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (5, 'g5')");
$node->execute([5, 'node5', 5, $root . '/m/branch', $root . '/m/branch', '10.9.1.2']);
list($early, $got, , $after, $id) = $capture(['host' => '10.9.1.2', 'store' => '/m', 'both' => true]);
$t->check(
    "a store over the folder in another group of the image: refused before it starts, not at the checkout ($early $got)",
    0 === strpos($early, '400 The folder of image Mine is, holds or is part of the image store of storage node node5, ')
        && '##' === $got && "upload $id" === ($after['m/branch/d1p1.img'] ?? '')
);

// A read that fails: whether the record is the same machine, and what its
// store uses.
foreach (['nodeAddresses' => ['host' => '10.9.1.2'], 'syncPaths' => ['mine' => 'branch/new']] as $table => $case) {
    list($early, $got, $before, $after, $id) = $capture(['away' => $table] + $case);
    $t->check("$table cannot be read: refused before it starts ($early)", 0 === strpos($early, 'PDOException '));
    $t->check(
        "$table cannot be read: the checkout moves nothing, and the task is open ($got)",
        false !== strpos($got, $table) && $before === $after && [3, 0] === $stored($id)
    );
}

// The FTP server of node3 shows /fm for the store $root/m. Only the root path
// of node3 says that the store of node4 is in it.
$capture([]);
$early = [];
foreach (['branch', 'branch/win', 'free'] as $path) {
    $pdo->prepare("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '/fm', `ngmRootPath` = ? WHERE `ngmID` = 3")->execute([$root . '/m']);
    $pdo->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = 20')->execute([$path]);
    try {
        (new Image(20))->assertCapturable();
        $early[] = '';
    } catch (ImageProtected $e) {
        $early[] = $e->getMessage();
    }
}
$t->check(
    'an FTP path with another name than the root path hides no store: ' . json_encode($early),
    0 === strpos($early[0], $ofStore) && 0 === strpos($early[1], $ofImage) && '' === $early[2]
);

// The folder of the image is the image store itself.
$pdo->exec("UPDATE `images` SET `imagePath` = '/' WHERE `imageID` = 20");
$early = '';
try {
    (new Image(20))->assertCapturable();
} catch (ImageProtected $e) {
    $early = $e->getMessage();
}
$t->check(
    "an image whose path names no folder is refused before it starts ($early)",
    0 === strpos($early, 'The folder of image Mine is, holds or is part of the image store of storage node node3, ')
);

// No enabled master node (#4429). Image Mine is in groups 3 and 4.
$capture(['both' => true, 'store' => '/n', 'host' => '10.9.1.2']);
$pdo->exec("UPDATE `images` SET `imagePath` = 'alone' WHERE `imageID` = 20");
$early = static function (string $three, string $four, string $enabled = '1') use ($pdo) {
    $set = $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = ?, `ngmIsEnabled` = ? WHERE `ngmID` = ?');
    $set->execute([$three, $enabled, 3]);
    $set->execute([$four, $enabled, 4]);
    try {
        (new Image(20))->assertCapturable();
        return '';
    } catch (ImageProtected $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$noMaster = '400 The storage group of this capture has no enabled master node.';
$t->check('a master in the primary group: allowed (' . $early('1', '0') . ')', '' === $early('1', '0'));
$t->check('a master in another group only: allowed (' . $early('0', '1') . ')', '' === $early('0', '1'));
$t->check('no master in any group: refused (' . $early('0', '0') . ')', 0 === strpos($early('0', '0'), $noMaster));
$t->check('every master is disabled: refused (' . $early('1', '1', '0') . ')', 0 === strpos($early('1', '1', '0'), $noMaster));
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
FogTestHarness::setStatic('FOGBase', 'HookManager', new class () extends \FOG\Base\HookManager {
    public function hasListeners($event)
    {
        return 'HOST_NEW_SETTINGS' === $event;
    }
});
$got = $early('0', '0');
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$t->check("a plugin chooses the group: the check-in asks ($got)", '' === $got);

$t->finish();
