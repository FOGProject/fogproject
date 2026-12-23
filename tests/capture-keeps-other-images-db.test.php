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
 *     and an image inside that is on no storage group of the node.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-keeps-other-images-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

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

/** The SFTP session to the node, on the local disk. */
class CkoSsh
{
    public $username;
    public $password;
    public $host;
    /** @var bool the connect fails, so the landing throws */
    public static $refuse = false;
    /** @var bool stop after the old image is moved aside, until a line comes in */
    public static $stop = false;

    public function connect($a = '', $port = 22)
    {
        return !self::$refuse;
    }
    public function disconnect()
    {
        return true;
    }
    public function captureDestinationExists($root, $path)
    {
        return $this->exists($root . '/' . trim($path, '/'));
    }
    public function exists($path)
    {
        clearstatcache();
        return file_exists($path);
    }
    public function isGone($path)
    {
        return !$this->exists($path);
    }
    public function sftp_lstat($path)
    {
        clearstatcache();
        return @lstat($path);
    }
    public function sftp_rmdir($path)
    {
        return @rmdir($path);
    }
    public function sftp_mkdir($path, $mode = 0777, $deep = false)
    {
        return @mkdir($path, $mode, $deep);
    }
    public function sftp_chmod($path, $mode)
    {
        return @chmod($path, $mode);
    }
    public function listDir($path)
    {
        $names = @scandir($path);
        return false === $names ? null : array_values(array_diff($names, ['.', '..']));
    }
    public function readFile($path)
    {
        return (string)@file_get_contents($path);
    }
    public function size($path)
    {
        return 0;
    }
    public function delete($path)
    {
        ckoRemove($path);
        return !$this->exists($path);
    }
    public function sftp_rename($from, $to)
    {
        // As on a node: a rename onto a folder that is there fails.
        $done = !$this->exists($to) && @rename($from, $to);
        if (self::$stop && '.movetmp' === substr($to, -8)) {
            self::$stop = false;
            fwrite(STDOUT, "aside\n");
            fgets(STDIN);
        }
        return $done;
    }
}

/**
 * Removes a folder and all in it.
 *
 * @param string $path the folder
 *
 * @return void
 */
function ckoRemove($path)
{
    foreach (is_dir($path) ? array_diff(scandir($path), ['.', '..']) : [] as $name) {
        ckoRemove($path . '/' . $name);
    }
    is_dir($path) ? rmdir($path) : @unlink($path);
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
    if (property_exists(TaskQueue::class, '_landingWait')) {
        FogTestHarness::setStatic(TaskQueue::class, '_landingWait', $wait);
    }
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CkoSsh());
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($id));
    $_POST['mac'] = sprintf('aa:bb:cc:dd:ee:%02d', $id);
    $task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach (['Task' => $task, 'Image' => $task->getImage(), 'StorageNode' => new StorageNode(1)] as $name => $value) {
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
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $link = new \PDO(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . getenv('CKO_DB'),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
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
register_shutdown_function('ckoRemove', $root);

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
// database under test for anything but its row.
$addCapture = static function ($image) use ($pdo, $root, &$tasks) {
    $id = ++$tasks;
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($id, 'h$id')");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES ($id, 't$id', $id, 3, 2, $image, 1, 1)"
    );
    mkdir($dir = sprintf('%s/dev/aabbccddee%02d', $root, $id), 0777, true);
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
    fwrite($run[1][0], "go\n");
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
    false !== strpos($got, 'Another capture is still replacing the files in ')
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

// ------------------------------------------------------------- 6: allowed

$got = ckoCheckout($b = $addCapture(6), 1);
$now = $tree();
$t->check("the inner image can be captured ($got)", '##' === $got && 'the outer image' === ($now['lab/d1p1.img'] ?? ''));
$addImage(7, 'Sib', 'sib');
$addImage(8, 'Sib two', 'sib2/win11');
$addImage(9, 'Elsewhere', 'sib/win11', 2);
$put('sib', 'the old sib');
$put('sib2/win11', 'the sibling');
$got = ckoCheckout($a = $addCapture(7), 1);
$now = $tree();
$t->check(
    "a folder with the same start of its name, and an image on another group, stop nothing ($got)",
    '##' === $got && "upload $a" === ($now['sib/d1p1.img'] ?? '') && 'the sibling' === ($now['sib2/win11/d1p1.img'] ?? '')
);

$t->finish();
