<?php
/**
 * A capture never touches the files of another image or of another capture
 * (#3531, #3532, #3735, #3781).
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
 *  7. A kept copy of another image, at any depth: refused, also when that
 *     image is in Recently Deleted (#3735). Allowed: a copy of the image
 *     itself, of an image that is gone, one with no ID, one whose delete
 *     began, one in a chunk store, and one behind a link.
 *  8. A change of the image row during the wait is not written back. With
 *     another path, or no row, the capture is refused and its upload stays.
 *  9. The image store or a storage pool of another storage node record of the
 *     machine is in this store, or around it (#3890): a capture that would
 *     replace that store, or files in it, is refused before it starts and at
 *     the checkout, with the history on and off. So is one when FOG cannot
 *     tell whether the record is the same machine, or cannot read it. A
 *     capture that touches no such store lands. In a store with the same path
 *     only an image in Recently Deleted refuses, also after it comes back. A
 *     delete with the ID of the image keeps the rules of a delete.
 * 10. An image in Recently Deleted that has its files in the folder, or in a
 *     folder in it: refused, and the next tries too when that image comes back
 *     (#3781). Allowed: one around the folder, on another disk, or gone. The
 *     same with a damaged copy. One whose folder nobody can know stops no
 *     capture, only a delete.
 * 11. The clean-up keeps a replaced copy that holds a kept copy of another
 *     image, live or in Recently Deleted, and one that it cannot look into.
 *     The capture lands, and the audit row says why the copy stays.
 *
 * 12. The number of an older copy at <image>.movetmp (#4516): a damaged entry
 *     in Recently Deleted, a node name that does not resolve and a folder that
 *     cannot be listed do not stop the capture, and the copy gets the number
 *     that it gets without them. A failed read of the history stops it before
 *     the task is saved. A copy that is first seen at the move gets a number
 *     too.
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

use FOG\Base\FOGBase;
use FOG\Exception\ImageProtected;
use FOG\Items\FileDeleteQueue;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Router\Route;
use FOG\Service\NodeWrites;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ImageEngineChange;
use FOG\Util\StoragePaths;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP capture keeps other images DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

/** The SFTP session to the node: it can refuse, or stop in the middle. */
class CkoSsh extends LocalDiskSsh
{
    /** @var bool the connect fails, so the landing throws */
    public static $refuse = false;
    public static $pinnedCapture = true;
    /** @var bool the node can keep older generations in a pool */
    public static $poolArchive = true;
    /** @var bool stop after the old image is moved aside, until a line comes in */
    public static $stop = false;
    /** @var callable|null runs at the second connect, the one of the move */
    public static $atMove = null;
    /** @var int */
    private $_connects = 0;
    /** @var string a folder whose list cannot be read, '' for none */
    public static $noList = '';

    public function connect($a = '', $port = 22)
    {
        if (2 === ++$this->_connects && self::$atMove) {
            (self::$atMove)();
        }
        return !self::$refuse;
    }
    public function supportsPinnedCapture(string $webroot): bool
    {
        return self::$pinnedCapture;
    }
    public function supportsPoolArchive(string $webroot): bool
    {
        return self::$poolArchive;
    }
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        return realpath($root) === realpath($alias) && 'pool-uuid' === $uuid;
    }
    public function listDir($path)
    {
        return self::$noList === $path ? null : parent::listDir($path);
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

/** The MAC of a host, by the number of its task: 12 digits, as in dev/<MAC>. */
function ckoMac(int $id): string
{
    return sprintf('aabbcc%06d', $id);
}

/**
 * Runs the checkout of one capture task.Task, host and MAC have one number.
 *
 * @param int $id   the task
 * @param int $wait the seconds to wait for another landing
 * @param bool $winpe run the WinPE protocol guard
 *
 * @return string what the client gets
 */
function ckoCheckout($id, $wait, bool $winpe = false)
{
    FogTestHarness::setStatic(TaskQueue::class, '_landingWait', $wait);
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CkoSsh());
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $_POST = ['mac' => implode(':', str_split(ckoMac($id), 2))];
    if ($winpe) {
        $_POST += ['engine' => 'wim', 'winpever' => \FOG\Util\ImagingEngine::WINPE_PROTOCOLS[0]];
    }
    $task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    $node = new StorageNode((int)$task->get('storagenodeID'));
    foreach (['Task' => $task, 'Image' => $task->getImage(), 'StorageNode' => $node, 'imagingTask' => $winpe] as $name => $value) {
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
    if (getenv('CKO_CLIENT')) {
        // As service/Post_Stage2.php: a client, and nobody is signed in.
        define('FOG_MACHINE_REQUEST', true);
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
    }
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
        . " `taskNFSMemberID`, `taskCreateTime`) VALUES ($id, 't$id', $id, 3, 2, $image, $node, $node, '" . FOGBase::storageNow() . "')"
    );
    mkdir($dir = $root . $store . '/dev/' . ckoMac($id), 0777, true);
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
// Image 20 is in Recently Deleted (#3735).
foreach (['deep/b.movetmp.img20.gen1', 'deep/a/b.movetmp.img20.gen1'] as $copy) {
    binImage($pdo, 20, 'Binned', 'binned');
    $put($copy, 'the copy that a restore needs');
    $before = $tree();
    $got = ckoCheckout($a, 1);
    $t->check(
        "$copy of an image in Recently Deleted stops the capture, and the text says so ($got)",
        0 === strpos($got, "The folder of image Deep contains $root/$copy, a kept copy of image Binned, which is in Recently Deleted. ")
    );
    $t->check('and nothing moved, and the task is open', $before === $tree() && [3, 0] === $stored($a));
    // Another request changes Recently Deleted between the two reads.
    foreach (
        [
            'a restore' => ["INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (20, 'Back', 'binned')", ', a kept copy of image Back, so this capture '],
            'a failure' => ['RENAME TABLE `deletedObjects` TO `gone_deletedObjects`', 'Unable to verify the capture destination: ']
        ] as $what => list($sql, $says)
    ) {
        $pdo->exec('DELETE FROM `deletedObjects`');
        BinReadStatement::arm($pdo, 0, static function () use ($pdo, $sql) {
            $pdo->exec($sql);
        });
        $got = ckoCheckout($a, 1);
        $ran = BinReadStatement::disarm();
        $t->check("$what between the two reads stops the capture ($got)", $ran && false !== strpos($got, $says));
        $t->check('and nothing moved, and the task is open', $before === $tree() && [3, 0] === $stored($a));
        $pdo->exec('DELETE FROM `images` WHERE `imageID` = 20');
        if ($ran && 'a failure' === $what) {
            $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
        }
    }
    LocalDiskSsh::remove($root . '/' . $copy);
}
binImage($pdo, 20, 'Binned', 'binned');
// Its files are elsewhere: at this folder they stop the capture (part 10).
binImage($pdo, 10, 'Deep', 'deep.old');
$put('deep/a/h.movetmp', 'no ID');
$put('deep/a/i.movetmp.img20.gen1.drop', 'its delete began, and its image is in Recently Deleted');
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
$upload = 'dev/' . ckoMac($b) . '/d1p1.img';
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
    "upload $b" === ($tree()['dev/' . ckoMac($b) . '/d1p1.img'] ?? '')
        && '0' === (string)$pdo->query('SELECT COUNT(*) FROM `images` WHERE `imageID` = 13')->fetchColumn()
);

// ------------------------------------ 9: another store of the same machine

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (3, 'g3'), (4, 'g4')");
$node->execute([3, 'node3', 3, $root, $root, '10.9.1.1']);
$node->execute([4, 'node4', 4, $root, $root, '10.9.1.1']);
$addImage(60, 'Mine', 'branch', 3);
$addImage(61, 'Theirs', 'win', 4);
/**
 * Captures image Mine on node3. Node4 is the other record, and has image
 * Theirs. The case gives what differs from the first form of the issue. With
 * 'pool', node4 has a storage pool there too, and 'placed' says that Theirs is
 * on it. 'bin' is an image in Recently Deleted: its path, whether nobody can
 * know that path, and its group, 4 if it is not there. 'record' is the group of
 * node4.
 *
 * @return array [the refusal before the start, '' for none; what the client
 *               gets; every file before the checkout; and after it; the task;
 *               the file of the upload]
 */
$capture = static function (array $case) use ($pdo, $root, $put, $tree, $addCapture) {
    $case += [
        'keep' => 0, 'mine' => 'branch', 'theirs' => 'win', 'on' => '/m', 'store' => '/m/branch', 'export' => null,
        'host' => '10.9.1.1', 'enabled' => '1', 'both' => false, 'home' => 3, 'extra' => null, 'item' => null, 'away' => null, 'group' => 4,
        'pool' => null, 'placed' => false, 'bin' => null, 'record' => 4
    ];
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmGroupID` = ? WHERE `ngmID` = 4')->execute([$case['record']]);
    LocalDiskSsh::remove($root . '/m');
    LocalDiskSsh::remove($root . '/n');
    $set = $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmFTPPath` = ?, `ngmRootPath` = ?, `ngmHostname` = ?, `ngmIsEnabled` = ? WHERE `ngmID` = ?');
    $set->execute([$root . $case['on'], $root . $case['on'], '10.9.1.1', '1', 3]);
    $set->execute([$root . $case['store'], $root . ($case['export'] ?? $case['store']), $case['host'], $case['enabled'], 4]);
    $set = $pdo->prepare('UPDATE `images` SET `imagePath` = ?, `imageArchiveKeep` = ?, `imageGeneration` = 1 WHERE `imageID` = ?');
    $set->execute([$case['mine'], $case['keep'], 60]);
    $set->execute([$case['theirs'], $case['keep'], 61]);
    $pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 60 AND `igaStorageGroupID` = 4');
    $pdo->prepare('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = ? WHERE `igaImageID` = 60')->execute([$case['home']]);
    $pdo->prepare('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = ? WHERE `igaImageID` = 61')->execute([$case['group']]);
    if ($case['both']) {
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (60, 4)');
    }
    foreach (['nodeAddresses', 'syncPaths', 'syncPathGroupAssoc', 'imageOnNode', 'storageNodePaths'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 62');
    if ($case['pool']) {
        $pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (1, 4, ?, ?)')
            ->execute([$root . $case['pool'], $root . $case['pool']]);
    }
    if ($case['placed']) {
        $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (61, 4, 1)');
    }
    if ($case['bin']) {
        binImage($pdo, 62, 'Binned there', $case['bin'][0], $case['bin'][2] ?? 4);
        $case['bin'][1] && $pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{' WHERE `doObjectID` = 62");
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
    $disk = $case['pool'] ?? $case['store'];
    foreach ($here ? [$case['on'], $case['store'], $case['export'] ?? $case['store'], $disk] : [$case['on']] as $store) {
        @mkdir($root . $store, 0777, true);
        file_put_contents($root . $store . '/.mntcheck', '');
    }
    $put(ltrim($case['on'], '/') . '/' . $case['mine'], 'the old files of Mine');
    if ($here) {
        $put(ltrim($disk, '/') . '/' . $case['theirs'], 'the files of Theirs');
    }
    if ($case['away']) {
        $pdo->exec("RENAME TABLE `{$case['away']}` TO `away`");
    }
    $early = '';
    try {
        (new Image(60))->assertCapturable();
    } catch (\Exception $e) {
        $early = ($e instanceof ImageProtected ? '' : get_class($e) . ' ') . $e->getCode() . ' ' . $e->getMessage();
    }
    $id = $addCapture(60, 3, $case['on']);
    $before = $tree();
    $got = ckoCheckout($id, 1);
    if ($case['away']) {
        $pdo->exec("RENAME TABLE `away` TO `{$case['away']}`");
    }
    return [
        $early, $got, $before, $tree(), $id,
        ltrim($case['on'], '/') . '/dev/' . ckoMac($id) . '/d1p1.img'
    ];
};
$ofStore = 'The folder of image Mine is, holds or is part of the image store of storage node node4, ';
$ofImage = 'The folder of image Mine is, or contains, the folder of image Theirs in the image store of another storage node record ';
$unknown = 'FOG cannot tell whether 10.9.1.1 and node.invalid (storage node node4) are one machine';
$kept = ' Nothing was moved or deleted. This upload is kept in the capture folder for at least 7 days after the upload.';
$inner = ['mine' => 'branch/win'];
$binned = 'The image "Binned there" in Recently Deleted still has its files in the folder branch/win. ';
foreach ([
    'the folder is a storage pool of the other record' => [['store' => '/n', 'pool' => '/m/branch'], $ofStore],
    'the folder holds a storage pool of the other record' => [['store' => '/n', 'pool' => '/m/branch/deep'], $ofStore],
    'the folder is the one of an image in a storage pool of the other record' => [
        ['store' => '/n', 'pool' => '/m/branch', 'placed' => true] + $inner, $ofImage
    ],
    'the folder is the one of an image in Recently Deleted in that store' => [['theirs' => 'other', 'bin' => ['win', false]] + $inner, $binned],
    'the folder holds the one of an image in Recently Deleted in that store' => [['theirs' => 'other', 'bin' => ['win/x', false]] + $inner, $binned],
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
        $t->check(
            "$name: the checkout gives the same reason, and says once that nothing moved ($got)",
            substr($early, 4) . ' This upload is kept in the capture folder for at least 7 days after the upload.' === $got && $kept === substr($got, -strlen($kept))
                && 1 === substr_count($got, 'othing was moved or deleted')
        );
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
    'an unknown name, and its store has another image' => ['host' => 'node.invalid', 'mine' => 'branch/new'],
    'the image of that path in the other store is on a storage pool elsewhere' => ['pool' => '/n', 'placed' => true] + $inner,
    'another image in Recently Deleted in that store' => ['mine' => 'branch/new', 'bin' => ['win', false]],
    'an entry in Recently Deleted whose folder nobody knows' => ['mine' => 'branch/new', 'bin' => ['lost', true]]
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
// The other record has a store with the same path, and an image of its group in
// Recently Deleted has its files in the folder. Live images may share it.
$two = ['host' => '10.9.1.7', 'extra' => '10.9.1.1'];
$both = ['theirs' => 'other', 'bin' => ['win', false]] + $same;
$inBin = 'The image "Binned there" in Recently Deleted still has its files in the folder win. ';
foreach ([
    'the store of another address of the machine' => [$two + $both, $inBin],
    'the same, and the deleted image is in a folder in it' => [$two + ['bin' => ['win/x', false]] + $both, $inBin],
    'a storage pool of the other record' => [['store' => '/n', 'pool' => '/m'] + $both, $inBin],
    'a storage pool of the other record at another address' => [$two + ['store' => '/n', 'pool' => '/m'] + $both, $inBin],
    'the store of a name that does not resolve' => [['host' => 'node.invalid'] + $both, $unknown],
    'the same, but in the group of this node' => [['host' => 'node.invalid', 'record' => 3, 'bin' => ['win', false, 3]] + $both, $inBin]
] as $what => list($case, $why)) {
    foreach ([0, 3] as $keep) {
        list($early, $got, $before, $after, $id) = $capture(['keep' => $keep] + $case);
        $t->check("an image in Recently Deleted, $what, keep $keep: refused before it starts ($early)", 0 === strpos($early, "400 $why"));
        $t->check(
            "an image in Recently Deleted, $what, keep $keep: the checkout refuses it, and nothing moves ($got)",
            0 === strpos($got, 3 === ($case['record'] ?? 4) ? str_replace('win. ', "$root/m/win. ", $why) : $why)
                && 1 === substr_count($got, 'othing was moved or deleted') && $before === $after && [3, 0] === $stored($id)
        );
    }
}
foreach ([
    // Every node has the same path, one does not resolve, and nothing in
    // Recently Deleted needs the folder.
    'one node does not resolve' => ['bin' => null, 'host' => 'node.invalid', 'record' => 3],
    'one node of another group does not resolve' => ['bin' => null, 'host' => 'node.invalid'],
    'one does not resolve, and an image of it has the same folder' => ['bin' => null, 'theirs' => 'win', 'host' => 'node.invalid'],
    'one does not resolve, and another folder is in Recently Deleted' => ['bin' => ['win2', false], 'host' => 'node.invalid'],
    'one does not resolve, and a folder around this one is in Recently Deleted' => [
        'mine' => 'win/x', 'bin' => ['win', false], 'host' => 'node.invalid'
    ],
    'the deleted image is on another machine' => ['host' => '10.9.1.2'],
    'the deleted image is on a pool of another machine' => ['host' => '10.9.1.2', 'store' => '/n', 'pool' => '/m'],
    'what the other store uses is as before' => ['bin' => null, 'mine' => 'drivers', 'item' => ['drivers', 4]]
] as $what => $case) {
    list($early, $got, , $after, $id) = $capture($case + $both);
    $t->check(
        "one store path on two records, $what: it lands ($early $got)",
        '' === $early && '##' === $got && "upload $id" === ($after['m/' . ($case['mine'] ?? 'win') . '/d1p1.img'] ?? '')
    );
}
// The client tries again until its capture lands. The image comes back
// between two tries: it is a live image that shares the folder now.
// A restore does not bring the pool of the image back.
foreach ([
    'a store with the same path' => $two + $both,
    'a pool with the same path' => ['store' => '/n', 'pool' => '/m'] + $both,
    'a pool in this store' => ['store' => '/n', 'pool' => '/m/branch', 'theirs' => 'other', 'bin' => ['win', false]] + $inner
] as $what => $case) {
    list(, , $before, , $id) = $capture($case);
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 62');
    $pdo->exec("UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 61");
    $pdo->exec(
        "INSERT INTO `auditLog` (`alType`, `alSubjectID`, `alCreatedTime`) VALUES ('image.restored', 61, '" . FOGBase::storageNow() . "')"
    );
    foreach (['next', 'one after'] as $try) {
        $got = ckoCheckout($id, 1);
        $t->check(
            "an image of $what comes back after a try: the $try is refused too ($got)",
            0 === strpos($got, $ofImage) && $before === $tree() && [3, 0] === $stored($id)
        );
    }
    $pdo->exec("UPDATE `auditLog` SET `alCreatedTime` = '2000-01-01 00:00:00' WHERE `alType` = 'image.restored'");
    $got = ckoCheckout($id, 1);
    $t->check("one that came back before the task, in $what, stops nothing ($got)", '##' === $got);
    $pdo->exec("DELETE FROM `auditLog` WHERE `alType` = 'image.restored'");
}
// It comes back between the two reads of one check.
$capture($two + $both);
BinReadStatement::arm($pdo, 0, static function () use ($pdo) {
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 62');
    $pdo->exec("UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 61");
});
$early = '';
try {
    (new Image(60))->assertCapturable();
} catch (ImageProtected $e) {
    $early = $e->getMessage();
}
$ran = BinReadStatement::disarm();
$t->check("an image that comes back between the two reads, in a store with the same path: refused ($early)", $ran && 0 === strpos($early, $ofImage));
// On a storage node with the database views of an older main server.
$capture(['theirs' => 'other'] + $inner);
$pdo->exec('RENAME TABLE `deletedObjects` TO `gone_deletedObjects`');
NodeWrites::useForTest(null, true);
$early = '';
try {
    (new Image(60))->assertCapturable();
} catch (\Exception $e) {
    $early = ($e instanceof ImageProtected ? '' : get_class($e) . ' ') . $e->getCode() . ' ' . $e->getMessage();
}
NodeWrites::useForTest();
$pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
$t->check("old database views: refused, and the text says what to do ($early)", '400 ' . Image::refusalText('views', 'branch/win') === $early);
// A client at the checkout, with nobody signed in, gets the names.
foreach ([$ofStore => [], $ofImage => $inner, $unknown => ['host' => 'node.invalid']] as $why => $case) {
    list(, , , , $id) = $capture($case);
    putenv('CKO_CLIENT=1');
    $got = $end($start($id, 1));
    putenv('CKO_CLIENT');
    $t->check("a client gets the names ($got)", 0 === strpos($got, $why));
}
// Two images that share one folder: as on one record (1 and 2 above).
// The ID of the captured image turns on no rule of a capture: a delete has it
// too, and keeps the folder.
foreach (['one address' => [], 'two addresses' => ['host' => '10.9.1.7', 'extra' => '10.9.1.1']] as $what => $case) {
    list($early, $got, , $after, $id) = $capture($case + $same);
    $t->check(
        "two images with one folder on two records with one path, $what: it lands ($early $got)",
        '' === $early && '##' === $got && "upload $id" === ($after['m/win/d1p1.img'] ?? '')
    );
    $record = (object)['id' => 3, 'name' => 'node3', 'ip' => '10.9.1.1', 'storagegroupID' => 3, 'ftppath' => $root . '/m'];
    $binNeeds = [];
    $user = StoragePaths::folderNeededBy($record, $root . '/m', 'win', 60, $binNeeds);
    $t->check("and a delete for Mine is refused, $what: " . json_encode($user), 61 === ($user['id'] ?? 0) && false === $user['deleted']);
    $user = ImageEngineChange::userOf(new Image(60), new StorageNode(3), $root . '/m', $root . '/m/win', $binNeeds);
    $t->check("and an engine change of Mine, $what: $user", 'image' === $user);
}
// A delete of Mine does not go on when nobody knows the folder of an entry.
$capture(['mine' => 'branch/new', 'bin' => ['lost', true]]);
$got = '';
$binNeeds = [];
try {
    StoragePaths::folderNeededBy($record, $root . '/m', 'branch/new', 60, $binNeeds);
} catch (\RuntimeException $e) {
    $got = $e->getMessage();
}
$t->check("a delete for Mine stops at an entry whose folder nobody knows ($got)", 'The copy of Binned there in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.' === $got);
// A sync item of the other store stops a capture. A delete never asked for it.
$capture(['mine' => 'branch/drivers', 'item' => ['drivers', 4]]);
$user = StoragePaths::folderNeededBy($record, $root . '/m', 'branch/drivers', 60, $binNeeds);
$t->check('a delete goes by the rules it had: ' . json_encode($user), null === $user);
// The image of the entry comes back between the two reads.
$capture(['theirs' => 'other', 'bin' => ['win', false]] + $inner);
BinReadStatement::arm($pdo, 0, static function () use ($pdo) {
    $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 62');
    $pdo->exec("UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 61");
});
$early = '';
try {
    (new Image(60))->assertCapturable();
} catch (ImageProtected $e) {
    $early = $e->getMessage();
}
$ran = BinReadStatement::disarm();
$t->check("an image that comes back in the other store between the two reads stops the capture ($early)", $ran && 0 === strpos($early, $ofImage));

// Mine is on a storage pool of node3, and the capture has no pin (#3128). In
// the own store of the node, the pool would keep the old files.
$capture(['store' => '/n']);
$pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (1, 3, ?, ?)')->execute([$root . '/p', $root . '/p']);
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (60, 3, 1)');
$id = $addCapture(60, 3, '/m');
$put('p/branch', 'the files of Mine in the pool');
$before = $tree();
$got = ckoCheckout($id, 1);
$t->check(
    "an image on a storage pool of the node: the capture does not land, and nothing moves ($got)",
    0 === strpos($got, 'This capture does not go to the storage pool that its image uses')
        && false !== strpos($got, "The upload is kept in $root/m/dev for at least 7 days after the upload. Nothing was moved or deleted.")
        && $before === $tree() && [3, 0] === $stored($id)
);
$pdo->exec('RENAME TABLE `imageOnNode` TO `gone_imageOnNode`');
$got = ckoCheckout($id, 1);
$pdo->exec('RENAME TABLE `gone_imageOnNode` TO `imageOnNode`');
$t->check(
    "the same when the pool cannot be read, with no text of the database ($got)",
    "The server could not resolve the image storage. The upload is kept in $root/m/dev for at least 7 days after the upload. Nothing was moved or deleted." === $got
        && $before === $tree() && [3, 0] === $stored($id)
);
$pdo->exec("UPDATE `tasks` SET `taskCapturePathID` = 1 WHERE `taskID` = $id");
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0');
$got = ckoCheckout($id, 1);
$t->check(
    "a pool that is off: the refusal says where the upload is ($got)",
    "The capture storage pool is unavailable. The upload is kept in $root/p/dev for at least 7 days after the upload. Nothing was moved or deleted." === $got
        && $before === $tree() && [3, 0] === $stored($id)
);
// The place of the upload is in the table that cannot be read.
$pdo->exec('RENAME TABLE `storageNodePaths` TO `gone_storageNodePaths`');
$got = ckoCheckout($id, 1);
$pdo->exec('RENAME TABLE `gone_storageNodePaths` TO `storageNodePaths`');
$t->check(
    "a pool that cannot be read: no text of the database, and no wrong place ($got)",
    'The server could not resolve the image storage. The upload is kept in the capture folder for at least 7 days after the upload. Nothing was moved or deleted.' === $got
        && $before === $tree() && [3, 0] === $stored($id)
);
$pdo->exec("DELETE FROM `tasks` WHERE `taskID` = $id");
LocalDiskSsh::remove($root . '/p');

// A plugin sends the capture to a group that is not the one of the image.
list($early, $got, $before, $after, $id) = $capture(['home' => 1]);
$t->check(
    "on a node that only the checkout knows: the checkout refuses it ($early $got)",
    '' === $early && 0 === strpos($got, $ofStore) && $before === $after && [3, 0] === $stored($id)
);

// Theirs is not in the group of node4, but it has its files there.
foreach ([[0, []], [3, []], [0, ['store' => '/n', 'pool' => '/m/branch']]] as list($keep, $case)) {
    list($early, $got, $before, $after, $id) = $capture(['keep' => $keep, 'theirs' => 'win//Office/', 'group' => 2] + $case + $inner);
    $t->check(
        "keep $keep " . json_encode($case) . ", a folder inside of an image that left that store: the checkout refuses it ($early $got)",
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
    $pdo->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = 60')->execute([$path]);
    try {
        (new Image(60))->assertCapturable();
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
$pdo->exec("UPDATE `images` SET `imagePath` = '/' WHERE `imageID` = 60");
$early = '';
try {
    (new Image(60))->assertCapturable();
} catch (ImageProtected $e) {
    $early = $e->getMessage();
}
$t->check(
    "an image whose path names no folder is refused before it starts ($early)",
    0 === strpos($early, 'The folder of image Mine is, holds or is part of the image store of storage node node3, ')
);

// No enabled master node (#4429). Image Mine is in groups 3 and 4.
$capture(['both' => true, 'store' => '/n', 'host' => '10.9.1.2']);
$pdo->exec("UPDATE `images` SET `imagePath` = 'alone' WHERE `imageID` = 60");
$starts = static function (string $three, string $four, string $enabled = '1') use ($pdo) {
    $set = $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = ?, `ngmIsEnabled` = ? WHERE `ngmID` = ?');
    $set->execute([$three, $enabled, 3]);
    $set->execute([$four, $enabled, 4]);
    try {
        (new Image(60))->assertCapturable();
        return '';
    } catch (ImageProtected $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$noMaster = '400 The storage group of this capture has no enabled master node.';
$t->check('a master in the primary group: allowed (' . $starts('1', '0') . ')', '' === $starts('1', '0'));
$t->check('a master in another group only: allowed (' . $starts('0', '1') . ')', '' === $starts('0', '1'));
$t->check('no master in any group: refused (' . $starts('0', '0') . ')', 0 === strpos($starts('0', '0'), $noMaster));
$t->check('every master is disabled: refused (' . $starts('1', '1', '0') . ')', 0 === strpos($starts('1', '1', '0'), $noMaster));
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
FogTestHarness::setStatic('FOGBase', 'HookManager', new class () extends \FOG\Base\HookManager {
    public function hasListeners($event)
    {
        return 'HOST_NEW_SETTINGS' === $event;
    }
});
$got = $starts('0', '0');
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
$t->check("a plugin chooses the group: the check-in asks ($got)", '' === $got);

// The next parts have node1 and node2 only.
foreach (['imageOnNode', 'storageNodePaths', 'nodeAddresses', 'syncPathGroupAssoc', 'syncPaths'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` IN (60, 61)');
$pdo->exec('DELETE FROM `images` WHERE `imageID` IN (60, 61)');
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 62');
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 2');
$pdo->exec('DELETE FROM `nfsGroups` WHERE `ngID` > 2');
LocalDiskSsh::remove($root . '/m');
LocalDiskSsh::remove($root . '/n');

// ------------------------ 10: the files of an image in Recently Deleted (#3781)

FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
// A restore needs the operating system and the partition type of the image.
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows 10')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
// Deletes an image as the API does: its files stay. The entry's ID.
$delete = static function ($id) use ($pdo) {
    Route::deletemass('image', ['id' => [$id]]);
    return (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'image' AND `doObjectID` = $id")->fetchColumn();
};
$refusal = static function ($name, $path) use ($root) {
    return "The image \"$name\" in Recently Deleted still has its files in the folder $root/$path."
        . ' Delete it there for good, or change the path of this image. Nothing was moved or deleted.';
};
$next = 400;
/** @var array<string, array{string, string, int, bool}> $places */
$places = [
    // the path of the deleted image, that of the new one, the storage group
    // of the deleted one, and whether the capture is refused
    'the same path' => ['bin1', 'bin1', 1, true],
    'the entry with a slash behind' => ['bin2/', 'bin2', 1, true],
    'the entry with a slash in front' => ['/bin3', 'bin3', 1, true],
    'the image with both slashes, in another case' => ['bin4', '/Bin4/', 1, true],
    'an inner path' => ['bin5/a/win11', 'bin5', 1, true],
    'an outer path' => ['bin6', 'bin6/win11', 1, false],
    'the same start of the name' => ['bin7', 'bin70', 1, false],
    'another storage group with another disk' => ['bin8', 'bin8', 2, false],
];
// Each of them with a damaged copy too: the entry has the place in columns, so
// only its own folder is refused.
foreach ($places as $what => $place) {
    $place[0] = str_replace('bin', 'cut', $place[0]);
    $place[1] = str_replace(['bin', 'Bin'], ['cut', 'Cut'], $place[1]);
    $places["a damaged copy, $what"] = $place;
}
foreach ($places as $what => list($old, $path, $group, $refused)) {
    $addImage($gone = ++$next, "Old $gone", $old, $group);
    // On the other disk, not on this one.
    $group < 2 && $put(trim($old, '/'), "the files of $gone");
    $entry = $delete($gone);
    if (0 === strpos($what, 'a damaged copy')) {
        $pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{' WHERE `doID` = $entry");
    }
    $addImage($new = ++$next, "New $new", $path);
    $a = $addCapture($new);
    $before = $tree();
    $got = ckoCheckout($a, 1);
    if ($refused) {
        $t->check(
            "$what: the capture is refused, and the text names the image ($got)",
            $entry > 0 && $refusal("Old $gone", trim($path, '/')) === $got
        );
        $t->check("$what: nothing moved, and the task is open", $before === $tree() && [3, 0] === $stored($a));
        // Deleted for good: its files do not count.
        RecycleBin::changeObject($entry, false);
        $got = ckoCheckout($a, 1);
    }
    $now = $tree();
    $t->check(
        "$what: the capture lands" . ($refused ? ' when the entry is gone' : '') . " ($got)",
        $entry > 0 && '##' === $got && "upload $a" === ($now[trim($path, '/') . '/d1p1.img'] ?? '')
    );
    if (!$refused && 1 === $group) {
        $t->check("$what: the files of the deleted image stay", "the files of $gone" === ($now["$old/d1p1.img"] ?? ''));
    }
}

// Deleted with its files: they wait for the entry to go, so a restore has them.
$addImage(120, 'With files', 'binq');
$pdo->exec('UPDATE `images` SET `imagePartitionTypeID` = 1 WHERE `imageID` = 120');
$put('binq', 'the files of 120');
$entry = $delete(120);
FileDeleteQueue::queueHeld('Image', 'binq', 1, $entry);
$addImage(121, 'New', 'binq');
$a = $addCapture(121);
$before = $tree();
$got = ckoCheckout($a, 1);
$t->check(
    "an entry that waits for the delete of its files stops the capture ($got)",
    $refusal('With files', 'binq') === $got && $before === $tree() && [3, 0] === $stored($a)
);
putenv('CKO_CLIENT=1');
$got = $end($start($a, 1));
putenv('CKO_CLIENT');
$t->check("a client, with nobody signed in, gets the same text ($got)", $refusal('With files', 'binq') === $got && $before === $tree());
CkoSsh::$refuse = true;
$got = ckoCheckout($a, 1);
CkoSsh::$refuse = false;
$t->check(
    "a node that does not answer: nothing moved, and the task is open ($got)",
    '##' !== $got && $before === $tree() && [3, 0] === $stored($a)
);

// Recently Deleted cannot be read.
$unread = "FOG could not check whether an image in Recently Deleted has its files in the folder $root/binq."
    . ' The FOG error log has the cause. Nothing was moved or deleted.';
BinReadStatement::arm($pdo, 0, static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `deletedObjects` TO `gone_deletedObjects`');
});
$got = ckoCheckout($a, 1);
$ran = BinReadStatement::disarm();
$ran && $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
$t->check("a failed read stops the capture ($got)", $ran && $unread === $got && $before === $tree() && [3, 0] === $stored($a));

// The image comes back between the two reads. The client tries again until
// its capture lands, so the next tries must not take the files either.
BinReadStatement::arm($pdo, 0, static function () use ($entry) {
    RecycleBin::changeObject($entry, true);
});
$now = 'The image "With files" now has its files in the folder ' . "$root/binq. Change the path of this image. Nothing was moved or deleted.";
$got = ckoCheckout($a, 1);
$ran = BinReadStatement::disarm();
$t->check("a restore between the two reads stops the capture ($got)", $ran && $now === $got && $before === $tree() && [3, 0] === $stored($a));
$got = ckoCheckout($a, 1);
$t->check("and the next try too ($got)", $now === $got && $before === $tree() && [3, 0] === $stored($a));
// A restore from before the capture task: two images with one path (part 1).
$pdo->exec("UPDATE `auditLog` SET `alCreatedTime` = '2000-01-01 00:00:00' WHERE `alType` = 'image.restored'");
$got = ckoCheckout($a, 1);
$t->check("a restore from before the task stops nothing ($got)", '##' === $got && "upload $a" === ($tree()['binq/d1p1.img'] ?? ''));

// A copy that was damaged before FOG kept the place in columns: nobody knows
// its folder, so no capture stops, and the log names it once. The entry behind
// it still counts.
@mkdir(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR, 0700, true);
$faults = static function () {
    return implode('', array_map('file_get_contents', glob(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/*.log')));
};
binImage($pdo, 130, 'Lost', 'lost');
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{' WHERE `doObjectID` = 130");
binImage($pdo, 131, 'Behind', 'behind');
foreach (['lost' => 'its own folder', 'other' => 'an unrelated folder', 'behind' => 'the folder of another entry'] as $path => $what) {
    $put($path, "the files at $path");
    $addImage($id = ++$next, "New $id", $path);
    $a = $addCapture($id);
    $before = $tree();
    $got = ckoCheckout($a, 1);
    $t->check(
        "an entry with no known folder, a capture into $what ($got)",
        'behind' === $path
            ? $refusal('Behind', $path) === $got && $before === $tree()
            : '##' === $got && "upload $a" === ($tree()["$path/d1p1.img"] ?? '')
    );
}
$said = $faults();
$t->check(
    "the error log names that entry once, and says how to end it ($said)",
    1 === substr_count($said, 'The copy of the image Lost (id 130) in Recently Deleted cannot be read')
        && false !== strpos($said, 'A capture can replace its files. To end this message, delete it there for good.')
);
// The same entry stops the check of a delete.
$got = '';
try {
    RecycleBin::itemNeedingAt('image', 'free', 1, '10.9.0.1', $root);
} catch (\RuntimeException $e) {
    $got = $e->getMessage();
}
$t->check("a delete does not go on without its folder ($got)", 'The copy of Lost in Recently Deleted cannot be read. To end this, open Recently Deleted and delete that entry for good.' === $got);
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` IN (130, 131)');

// An entry damaged before the upgrade whose image was deleted with its files:
// the schema step takes the folder from the file deletes that it holds.
binImage($pdo, 132, 'Queued', 'unread');
$pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{' WHERE `doObjectID` = 132");
$entry = (int)$pdo->query('SELECT `doID` FROM `deletedObjects` WHERE `doObjectID` = 132')->fetchColumn();
foreach ([2, 1] as $group) {
    $pdo->exec(
        'INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqStorageGroupID`, `fdqState`, `fdqPathType`, `fdqHoldDoID`)'
        . " VALUES ('Queued', $group, 1, 'Image', $entry)"
    );
}
foreach (array_column(\FOG\Items\Schema::namedSteps(), null, 'id')['gh3781-deleted-file-place']['run']() as $statement) {
    $got = $statement();
    $t->check('the step fills the entries (' . json_encode($got) . ')', true === $got);
}
foreach (['queued' => true, 'queue-other' => false] as $path => $refused) {
    $put($path, "the files at $path");
    $addImage($id = ++$next, "New $id", $path);
    $a = $addCapture($id);
    $before = $tree();
    $got = ckoCheckout($a, 1);
    $t->check(
        "a damaged entry whose folder is in the delete queue, a capture into $path ($got)",
        $refused
            ? $refusal('Queued', $path) === $got && $before === $tree() && [3, 0] === $stored($a)
            : '##' === $got && "upload $a" === ($tree()["$path/d1p1.img"] ?? '')
    );
}
$pdo->exec("DELETE FROM `fileDeleteQueue` WHERE `fdqHoldDoID` = $entry");
$pdo->exec("DELETE FROM `deletedObjects` WHERE `doID` = $entry");

// ------------------------------- 11: the clean-up and nested copies (#3781)

$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_UUID', 'cko-server')");
FOGBase::clearSettingsCache();
binImage($pdo, 21, 'Nested', 'nested');
$next = 200;
$report = static function () use ($pdo) {
    return implode(' ', $pdo->query(
        "SELECT `alOutcome`, `alText` FROM `auditLog` WHERE `alType` = 'task.complete' ORDER BY `alID` DESC LIMIT 1"
    )->fetch(\PDO::FETCH_NUM));
};
// Where a file with this text is now, '' for nowhere.
$where = static function ($text) use ($tree) {
    return (string)array_search($text, $tree(), true);
};
$renamed = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `deletedObjects` TO `gone_deletedObjects`');
};
// Which copy holds what, the text that says why it stays, and what fails.
/** @var array<string, array{string, string, string}> $holds */
$holds = [
    'of a live image' => ['a/b.movetmp.img11.gen1', 'a kept copy of image Moved', ''],
    'of an image in Recently Deleted' => ['a/b.movetmp.img21.gen1', 'a kept copy of image Nested, which is in Recently Deleted', ''],
    'that cannot be judged, with no read of Recently Deleted' => ['a/b.movetmp.img21.gen1', 'FOG could not check', 'bin'],
    'on a node that does not list the folder' => ['a/b.movetmp.img11.gen1', 'FOG could not check', 'node'],
    'of an image that is gone' => ['a/b.movetmp.img999.gen1', '', ''],
];
foreach ([
    'the history is off' => 0,
    'the history is on, and the copy goes to the archive' => 5,
    'the history is on, and there are too many copies' => 1,
] as $history => $keep) {
    foreach ($holds as $what => list($inner, $says, $fails)) {
        $addImage($id = ++$next, "Clean $id", "clean$id");
        $pdo->exec("UPDATE `images` SET `imageArchiveKeep` = $keep, `imageGeneration` = 3 WHERE `imageID` = $id");
        $put("clean$id", "the image $id");
        // Off: the copy that a landing did not get to. On: an older one.
        $copy = "clean$id.movetmp" . ($keep ? ".img$id.gen1" : '');
        $put($copy, "the old copy $id");
        $put("$copy/$inner", "nested $id");
        $a = $addCapture($id);
        if ('node' === $fails) {
            CkoSsh::$noList = "$root/$copy" . ($keep ? '' : ".img$id.gen2") . '/a';
        } elseif ('bin' === $fails) {
            // The first read is that of the check before the landing.
            BinReadStatement::arm($pdo, 1, $renamed);
        }
        $got = ckoCheckout($a, 1);
        CkoSsh::$noList = '';
        if ('bin' === $fails) {
            $t->check("$history, a copy $what: the read of the clean-up failed", $ran = BinReadStatement::disarm());
            $ran && $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
        }
        $said = $report();
        $t->check(
            "$history, a copy $what: the capture lands ($got)",
            '##' === $got && "upload $a" === ($tree()["clean$id/d1p1.img"] ?? '')
        );
        $at = $where("nested $id");
        if ('' === $says) {
            // 5: the archive takes it as a whole. Else it is one too many.
            $t->check(
                "$history, a copy $what: it is not kept beside the image ('$at' $said)",
                $keep > 1 ? 0 === strpos($at, '.chunks/') : '' === $at && '' === $where("the old copy $id")
            );
            continue;
        }
        $t->check(
            "$history, a copy $what: it stays as a whole beside the image ('$at')",
            0 === strpos($at, "clean$id.movetmp.img$id.gen")
                && $at === dirname($where("the old copy $id")) . "/$inner/d1p1.img"
        );
        $t->check("$history, a copy $what: the log says why ($said)", 0 === strpos($said, 'partial ') && false !== strpos($said, $says));
    }
}

// A copy that is the folder of an image through a second record of the machine
// (#3882) is no copy. With a history of 1 the clean-up would delete it.
foreach (['10.9.0.1' => true, '10.9.0.3' => false] as $host => $stays) {
    $addImage($id = ++$next, "Clean $id", "clean$id");
    $store = "$root/clean$id.movetmp.img$id.gen1";
    $node->execute([3, 'node3', 2, $store, $store, $host]);
    $pdo->exec("UPDATE `images` SET `imageArchiveKeep` = 1, `imageGeneration` = 3 WHERE `imageID` = $id");
    $addImage(++$next, "Second $id", 'inner', 2);
    $put("clean$id", "the image $id");
    $put("clean$id.movetmp.img$id.gen1/inner", "the folder of the other image $id");
    $got = ckoCheckout($addCapture($id), 1);
    $at = $where("the folder of the other image $id");
    $t->check(
        "a copy with the folder of an image of a record at $host in it ('$at' $got)",
        '##' === $got && ($stays ? "clean$id.movetmp.img$id.gen1/inner/d1p1.img" === $at : '' === $at)
    );
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
}

// ------------------- 12: the number of a copy that a landing left (#4516)

// An image of generation 3 with an older copy at .movetmp. Generation 1 is
// kept beside it, and $isTaken says whether generation 2 is too.
$older = static function (bool $isTaken) use ($pdo, $addImage, $addCapture, $put, &$next) {
    $addImage($id = ++$next, "Older $id", "older$id");
    $pdo->exec("UPDATE `images` SET `imageGeneration` = 3 WHERE `imageID` = $id");
    $put("older$id", "the previous copy $id");
    $put("older$id.movetmp", "the older copy $id");
    $put("older$id.movetmp.img$id.gen1", "copy 1 of $id");
    $isTaken && $put("older$id.movetmp.img$id.gen2", "copy 2 of $id");
    return [$id, $addCapture($id)];
};
// The generation in the name of the copy, beside the image or in the archive.
$number = static function ($text) use ($where) {
    return preg_match('/\.gen(\d+)(\.\d+)?\//', $where($text), $part) ? (int)$part[1] : -1;
};
foreach (['nothing', 'a damaged entry', 'a node name', 'no list'] as $cause) {
    foreach ([false, true] as $isTaken) {
        list($id, $a) = $older($isTaken);
        $what = "$cause, generation 2 is " . ($isTaken ? 'taken' : 'free');
        if ('a damaged entry' === $cause) {
            // Read for a second record of the machine only.
            $node->execute([3, 'node3', 2, $root, $root, '10.9.0.1']);
            binImage($pdo, 140, 'Harmed', 'harmed');
            $pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{' WHERE `doObjectID` = 140");
        } elseif ('a node name' === $cause) {
            $store = "$root/older$id.movetmp.img$id.gen" . ($isTaken ? 2 : 1);
            $node->execute([3, 'node3', 2, $store, $store, 'node.invalid']);
        } elseif ('no list' === $cause) {
            CkoSsh::$noList = $root;
        }
        $got = ckoCheckout($a, 1);
        CkoSsh::$noList = '';
        $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
        $pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` = 140');
        $t->check("$what: the capture lands ($got)", '##' === $got && "upload $a" === ($tree()["older$id/d1p1.img"] ?? ''));
        $numbers = array_map($number, ["copy 1 of $id", "copy 2 of $id", "the older copy $id"]);
        $t->check(
            "$what: each copy is there, and the older one has the right number " . json_encode($numbers),
            [1, $isTaken ? 2 : -1, $isTaken ? 3 : 2] === $numbers && '' !== $where("the previous copy $id")
        );
    }
}
$hide = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `imageArchive` TO `gone_imageArchive`');
};
$show = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `gone_imageArchive` TO `imageArchive`');
};
list($id, $a) = $older(false);
$before = $tree();
$hide();
$got = ckoCheckout($a, 1);
$show();
$t->check(
    "the history cannot be read: the capture stops, nothing moved, and the task is open ($got)",
    0 === strpos($got, 'Unable to look up the generation') && $before === $tree() && [3, 0] === $stored($a)
);
$got = ckoCheckout($a, 1);
$t->check("and the next try lands it with the right number ($got)", '##' === $got && 2 === $number("the older copy $id"));
// First seen at the move: checkout() found no copy before the commit.
foreach (['a copy' => false, 'a copy, and the history cannot be read then' => true] as $what => $isBroken) {
    list($id, $a) = $older(false);
    LocalDiskSsh::remove("$root/older$id.movetmp");
    CkoSsh::$atMove = static function () use ($put, $id, $isBroken, $hide) {
        $put("older$id.movetmp", "the older copy $id");
        $isBroken && $hide();
    };
    $got = ckoCheckout($a, 1);
    CkoSsh::$atMove = null;
    $isBroken && $show();
    $t->check(
        "first seen at the move, $what ($got)",
        $isBroken
            ? 0 === strpos($got, 'Unable to look up the generation') && [3, 0] === $stored($a)
                && "the previous copy $id" === ($tree()["older$id/d1p1.img"] ?? '') && "older$id.movetmp/d1p1.img" === $where("the older copy $id")
            : '##' === $got && 2 === $number("the older copy $id")
    );
}
// The history goes away after the question: the move uses the answer.
list($id, $a) = $older(false);
CkoSsh::$atMove = $hide;
$got = ckoCheckout($a, 1);
CkoSsh::$atMove = null;
$show();
$t->check(
    "the history goes away after the question: the upload lands, and the older copy has its number ($got)",
    "upload $a" === ($tree()["older$id/d1p1.img"] ?? '') && 2 === $number("the older copy $id")
);

$poolRoot = $root . '/capture-pool';
mkdir($poolRoot);
$pdo->prepare(
    'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID) VALUES (10, 1, ?, ?, ?)'
)->execute([$poolRoot, $poolRoot, 'pool-uuid']);
foreach (['valid', 'winpe', 'keeps-archives', 'moved', 'wrong-uuid', 'keeps-archives-old-node'] as $scenario) {
    $id = ++$next;
    $name = 'pinned-' . $id;
    $addImage($id, $name, $name);
    $task = $addCapture($id);
    $pdo->exec("UPDATE images SET imageArchiveKeep = 0 WHERE imageID = $id");
    $pdo->exec("UPDATE tasks SET taskCapturePathID = 10 WHERE taskID = $task");
    if ('moved' !== $scenario) {
        $pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES ($id, 1, 10)");
    }
    if (0 === strpos($scenario, 'keeps-archives')) {
        $pdo->exec("UPDATE images SET imageArchiveKeep = 5 WHERE imageID = $id");
    }
    CkoSsh::$poolArchive = 'keeps-archives-old-node' !== $scenario;
    $uuid = 'wrong-uuid' === $scenario ? 'different-uuid' : 'pool-uuid';
    $pdo->prepare('UPDATE storageNodePaths SET snpFilesystemUUID = ? WHERE snpID = 10')->execute([$uuid]);
    $winpe = 'winpe' === $scenario;
    $staging = ($winpe ? 'dev-https/' : 'dev/') . ckoMac($task);
    if ($winpe) {
        $pdo->prepare('INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (?, ?, 1)')
            ->execute([$task, implode(':', str_split(ckoMac($task), 2))]);
        $pdo->exec("UPDATE images SET imageEngine = 'wim' WHERE imageID = $id");
        $pdo->exec("UPDATE tasks SET taskUploadTokenHash = REPEAT('a',64) WHERE taskID = $task");
    }
    $put('capture-pool/' . $staging, 'pool upload');
    $artifact = $winpe ? 'd1.wim' : 'd1p1.img';
    if ($winpe) {
        rename($poolRoot . '/' . $staging . '/d1p1.img', $poolRoot . '/' . $staging . '/' . $artifact);
    }
    $put('capture-pool/' . $name, 'pool current');
    $put($name, 'legacy current');
    $answer = ckoCheckout($task, 1, $winpe);
    CkoSsh::$poolArchive = true;
    $files = $tree();
    $t->check("$scenario keeps the legacy decoy", 'legacy current' === $files[$name . '/d1p1.img']);
    if ('keeps-archives' === $scenario) {
        $row = $pdo->query("SELECT CONCAT_WS('/', iaNodeID, iaPathID, iaPendingPath) FROM imageArchive WHERE iaImageID = $id")->fetchColumn();
        $old = array_search('pool current', $files, true);
        $t->check("$scenario: the old files wait in the pool, and the row has the node and the pool ($old $row)",
            0 === strpos((string)$old, 'capture-pool/.chunks/') && '1/10/' . substr(dirname((string)$old), strlen('capture-pool/')) === $row);
    }
    if ('valid' === $scenario || 'keeps-archives' === $scenario || $winpe) {
        $t->check("the pinned capture lands on its pool ($answer)", '##' === $answer
            && 'pool upload' === $files['capture-pool/' . $name . '/' . $artifact]);
    } else {
        $t->check("$scenario preserves the staged upload and Current ($answer)", '##' !== $answer
            && 'pool current' === $files['capture-pool/' . $name . '/d1p1.img']
            && 'pool upload' === $files['capture-pool/' . $staging . '/d1p1.img']
            && 3 === $stored($task)[0]);
    }
    if ('keeps-archives-old-node' === $scenario) {
        $t->check("$scenario: the text names the node and the folder of the upload ($answer)",
            'The storage node node1 cannot keep older generations on an additional pool yet. Update the node and try again.'
            . " The upload is kept in $poolRoot/dev for at least 7 days after the upload. Nothing was moved or deleted." === $answer);
    }
}

$pdo->exec("UPDATE images SET imageArchiveKeep = 0 WHERE imageID = $id");
$nodeForAdmission = new StorageNode(1);
try {
    CkoSsh::$pinnedCapture = false;
    \FOG\Util\StoragePaths::assertCaptureAdmission(new Image($id), $nodeForAdmission, 10);
    $t->check('an older node refuses admission', false);
} catch (\RuntimeException $e) {
    $t->check('an older node refuses admission', false !== strpos($e->getMessage(), 'does not confirm support'));
} finally {
    CkoSsh::$pinnedCapture = true;
}
$pdo->exec("UPDATE images SET imageArchiveKeep = 3 WHERE imageID = $id");
foreach ([true, false] as $can) {
    $said = '';
    CkoSsh::$poolArchive = $can;
    try {
        \FOG\Util\StoragePaths::assertCaptureAdmission(new Image($id), $nodeForAdmission, 10);
    } catch (\RuntimeException $e) {
        $said = $e->getMessage();
    }
    CkoSsh::$poolArchive = true;
    $t->check('an image that keeps generations: a node that ' . ($can ? 'can' : 'cannot') . " archive in a pool ($said)", $can
        ? '' === $said
        : 'The storage node node1 cannot keep older generations on an additional pool yet. Update the node and try again.' === $said);
}

$t->finish();
