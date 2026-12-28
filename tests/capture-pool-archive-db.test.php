<?php
/**
 * An image on an additional storage pool keeps older generations there, when
 * its storage node can do the archive work (#4001).
 *
 *  1. The whole life of a generation in a pool: the capture hands it over, and
 *     archive, restore, deploy, delete and trim work. Nothing goes to the main
 *     folder.
 *  2. A node with the capture capability only: no task when the image keeps
 *     generations, and a capture as before when it keeps none.
 *  3. The keep number changes while the capture runs: an older node refuses the
 *     landing, at the first check and at the second. The upload stays, and it
 *     lands after an update of the node.
 *  4. The pin decides when the default pool changes.
 *  5. No row can be saved, or the copy cannot be moved: the new image is good,
 *     and the old copy stays on the disk.
 *  6. This server itself, and a capture without a pool: no node is asked.
 *
 * It runs the real Host::createImagePackage(), TaskQueue::checkout() and
 * archive steps on real folders. The SSH session is a double that works on the
 * local disk; the others are those of tests/lib/pool-pass-rig.php. The question
 * that the session sends is in fogssh-pool-archive-capability.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its database is per run: nodeReportRigOpen() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-pool-archive-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Router\Route;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ArchiveUnicast;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageGenerations;
use FOG\Util\StoragePaths;

[$pdo, $t, $work] = require __DIR__ . '/lib/pool-pass-rig.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

/**
 * The SSH session to the storage node, and what the node can do. As with the
 * real one, a question, a look at the image or the upload, and a move need an
 * open session, and a refused login leaves it open.
 */
class PoolCaptureSsh extends LocalDiskSsh
{
    /** @var int the sessions that nobody closed */
    private static $open = 0;
    /** @var bool */
    private $isOpen = false;
    /** @var bool[] the answers about the archive capability; the last one stays */
    public static $archive = [true];
    /** @var bool the account signs in */
    public static $login = true;
    /** @var string a rename to a path with this text fails, '' for none */
    public static $noRename = '';
    /** @var string[] the capabilities that the node was asked for */
    private static $asked = [];

    /** @return string[] the capabilities that the node was asked for since the last call */
    public static function asked(): array
    {
        $asked = self::$asked;
        self::$asked = [];
        return $asked;
    }

    public function put(...$args)
    {
        return true;
    }
    public function __clone()
    {
        $this->isOpen = false;
    }
    /** The sessions that are still open. */
    public static function stillOpen(): int
    {
        return self::$open;
    }
    private function needsSession(): void
    {
        if (!$this->isOpen) {
            throw new \LogicException('The SSH session is closed');
        }
    }
    public function connect($a = '', $port = 22)
    {
        self::$open += $this->isOpen ? 0 : 1;
        $this->isOpen = true;
        return self::$login;
    }
    public function disconnect()
    {
        self::$open -= $this->isOpen ? 1 : 0;
        $this->isOpen = false;
        return true;
    }
    public function captureDestinationExists($root, $path)
    {
        $this->needsSession();
        return parent::captureDestinationExists($root, $path);
    }
    public function sftp_lstat($path)
    {
        $this->needsSession();
        return parent::sftp_lstat($path);
    }
    public function supportsPinnedCapture(string $webroot): bool
    {
        $this->needsSession();
        self::$asked[] = 'capture';
        return true;
    }
    public function supportsPoolArchive(string $webroot): bool
    {
        $this->needsSession();
        self::$asked[] = 'archive';
        return count(self::$archive) > 1 ? array_shift(self::$archive) : self::$archive[0];
    }
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        $this->needsSession();
        return realpath($root) === realpath($alias) && POOLS_DISK === $uuid;
    }
    public function sftp_rename($from, $to)
    {
        $this->needsSession();
        return ('' === self::$noRename || false === strpos($to, self::$noRename)) && parent::sftp_rename($from, $to);
    }
}

const CPA_NODE = 3;
const CPA_POOL = 5;
const CPA_MAC = '00:11:22:33:44:01';
const CPA_REFUSED = 'The storage node node3 cannot keep older generations on an additional pool yet. Update the node and try again.';

FogTestHarness::setStatic('FOGBase', 'FOGSSH', new PoolCaptureSsh());
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
});
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'pool-tester', 'x')",
    "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`)"
    . " VALUES (1, 'Deploy', 'd', 'down', 'both', 'type=down'), (2, 'Capture', 'c', 'up', 'host', 'type=up')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)"
    . " VALUES (1, 'part', 'all')",
    "INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (9, 'os')",
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 10)",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '" . CPA_MAC . "', '1')",
    // Every state that a task is saved with, also one that is put back later.
    'CREATE TABLE `cpaStates` (`state` INT NOT NULL)',
    'CREATE TRIGGER `cpa_states` AFTER UPDATE ON `tasks` FOR EACH ROW INSERT INTO `cpaStates` VALUES (NEW.`taskStateID`)',
] as $sql) {
    $pdo->exec($sql);
}
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));

$main = $pool = $other = '';
// One node with its main folder and two pools, and image 10 on the first pool.
// Nothing claimed an archive folder yet. The path of the pool has a space.
$world = static function (?int $keep, bool $isPlaced = true) use ($pdo, $work, &$main, &$pool, &$other): PoolWorld {
    $w = new PoolWorld($pdo, $work);
    $main = $w->node(CPA_NODE, 'images', false);
    $pool = $w->pool(CPA_POOL, CPA_NODE, 'pool five', false);
    $other = $w->pool(6, CPA_NODE, 'six', false);
    $pdo->exec("UPDATE nfsGroupMembers SET ngmIsMasterNode = '1', ngmHostname = '192.0.2.53', ngmMaxClients = 10 WHERE ngmID = " . CPA_NODE);
    foreach (['tasks', 'cpaStates', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DELETE FROM images WHERE imageID NOT IN (10, 20, 21)');
    $pdo->exec('DELETE FROM imageGroupAssoc WHERE igaImageID NOT IN (10, 20, 21)');
    $pdo->prepare('UPDATE images SET imageArchiveKeep = ?, imageGeneration = 0 WHERE imageID = 10')->execute([$keep]);
    $isPlaced && $pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (10, ' . CPA_NODE . ', ' . CPA_POOL . ')');
    PoolCaptureSsh::$archive = [true];
    PoolCaptureSsh::$login = true;
    PoolCaptureSsh::$noRename = '';
    PoolCaptureSsh::asked();
    return $w;
};
$keep = static function (int $number) use ($pdo): void {
    $pdo->exec("UPDATE images SET imageArchiveKeep = $number WHERE imageID = 10");
};
/** @return array{0: int, 1: string} the ID of the new task, or 0 and the refusal */
$task = static function (int $type = 2, ?int $generation = null) use ($pdo): array {
    $last = static function () use ($pdo): int {
        return (int)$pdo->query('SELECT MAX(taskID) FROM tasks')->fetchColumn();
    };
    $before = $last();
    $text = '';
    try {
        (new Host(1))->createImagePackage(
            Route::getItem('tasktype', $type),
            'Task',
            false,
            false,
            false,
            false,
            'tester',
            '',
            false,
            false,
            false,
            false,
            0,
            0,
            false,
            NodeAddress::FAMILY_AUTO,
            0,
            0,
            false,
            false,
            $generation
        );
    } catch (\Exception $e) {
        $text = $e->getMessage();
    }
    return [$last() > $before ? $last() : 0, $text];
};
// What FOS wrote: the files of one capture, in the staging folder of a store.
$upload = static function (string $root, string $text): string {
    $folder = $root . '/dev/' . str_replace(':', '', CPA_MAC);
    is_dir($folder) || mkdir($folder, 0777, true);
    file_put_contents($folder . '/d1.mbr', "mbr $text");
    file_put_contents($folder . '/d1p1.img', str_repeat(hash('sha256', $text, true), 3000));
    return $folder;
};
$holds = static function (string $folder, string $text): bool {
    return "mbr $text" === @file_get_contents($folder . '/d1.mbr')
        && str_repeat(hash('sha256', $text, true), 3000) === @file_get_contents($folder . '/d1p1.img');
};
/** What the client gets for the checkout of a task. $post is what it adds. */
$checkout = static function (int $id, array $post = []) use ($t): string {
    FogTestHarness::setStatic('FOGBase', 'Host', new Host(1));
    $_POST = ['mac' => CPA_MAC] + $post;
    $task = new Task($id);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $task,
        'Image' => $task->getImage(),
        'StorageNode' => new StorageNode((int)$task->get('storagenodeID')),
        'imagingTask' => false
    ] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    ob_start();
    try {
        $queue->checkout();
    } finally {
        $said = (string)ob_get_clean();
    }
    $t->check("the checkout of task $id leaves no SSH session open; got $said", 0 === PoolCaptureSsh::stillOpen());
    return $said;
};
/** One capture from the task to the landing: what the client gets. */
$capture = static function (string $text, string $root = '') use ($task, $upload, $checkout, &$pool): string {
    [$id, $refused] = $task();
    if ($id < 1) {
        return 'no task: ' . $refused;
    }
    $upload('' === $root ? $pool : $root, $text);
    return $checkout($id);
};
/** The rows of image 10: generation => 'node/pool/state'. */
$rows = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT iaGeneration, CONCAT_WS('/', iaNodeID, IFNULL(iaPathID, '-'), iaState) FROM imageArchive"
        . ' WHERE iaImageID = 10 ORDER BY iaGeneration'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
// The state of a task now, and whether it was ever saved as done.
$state = static function (int $id) use ($pdo): array {
    return [
        (int)$pdo->query("SELECT taskStateID FROM tasks WHERE taskID = $id")->fetchColumn(),
        (int)$pdo->query('SELECT COUNT(*) FROM cpaStates WHERE state = 4')->fetchColumn() > 0
    ];
};
$audit = static function () use ($pdo): string {
    return implode(' ', (array)$pdo->query(
        "SELECT alOutcome, alText FROM auditLog WHERE alType = 'task.complete' ORDER BY alID DESC LIMIT 1"
    )->fetch(\PDO::FETCH_NUM));
};
$waiting = static function (int $generation): string {
    return ImageArchiveStore::pendingPrefix(POOLS_SERVER) . "path10.img10.gen$generation";
};
$archived = static function (int ...$generations): array {
    return array_fill_keys($generations, CPA_NODE . '/' . CPA_POOL . '/archived');
};
// What a store has besides the files that the service writes in each one.
$content = static function (string $root): array {
    return array_values((array)preg_grep('#^/(?!\.chunks)|/(pending|archive|store)/.#', array_keys(PoolWorld::tree($root))));
};

// ---- 1. The whole life of a generation in a pool. --------------------------
$w = $world(2);
mkdir($main . '/path20');
file_put_contents($main . '/path20/d1p1.img', 'another image');
$before = [$content($main), $content($other)];
[$id, $text] = $task();
$pin = $pdo->query("SELECT CONCAT_WS('/', taskNFSMemberID, taskCapturePathID) FROM tasks WHERE taskID = $id")->fetchColumn();
$t->check("a capture of an image that keeps generations gets a task with the node and the pool; got $id $pin $text",
    $id > 0 && CPA_NODE . '/' . CPA_POOL === $pin);
if ($id < 1) {
    // Nothing below can work.
    $t->finish();
}
$upload($pool, 'one');
$answer = $checkout($id);
$t->check("the first capture has no old files: it lands, and there is no row; got $answer " . json_encode($rows()),
    '##' === $answer && [] === $rows() && $holds($pool . '/path10', 'one'));
$asked = PoolCaptureSsh::asked();
$t->check('the node was asked before the task, before the save and before the move; got ' . json_encode($asked),
    ['capture', 'archive', 'archive', 'archive'] === $asked);
$answer = $capture('two');
$t->check("the second capture lands; got $answer", '##' === $answer && $holds($pool . '/path10', 'two'));
$t->check('the old files wait in the pool, with no owner file there yet',
    $holds($pool . '/' . $waiting(1), 'one') && !file_exists($pool . '/.chunks/' . POOLS_SERVER . '/owner'));
$t->check('the row has the node and the pool; got ' . json_encode($rows()), [1 => '3/5/pending'] === $rows());
$t->check('no file of the image is in the main folder or in the other pool', $before === [$content($main), $content($other)]);
$w->passes(6);
$t->check('the service archives it in the pool; got ' . json_encode($rows()), $archived(1) === $rows()
    && null !== ImageArchiveStore::readDone($pool, POOLS_SERVER, 10, 1) && !file_exists($pool . '/' . $waiting(1)));
if ($archived(1) !== $rows()) {
    $t->finish();
}

$restore = ImageGenerations::requestRestore(new Image(10), 1);
$w->passes(5);
$done = $pdo->query('SELECT irState, irMessage FROM imageRestore')->fetch(\PDO::FETCH_NUM);
$t->check('a restore makes a new image with the old files, in the same pool; got ' . json_encode($done),
    ['done', ''] === $done && $holds($pool . '/path10_gen1', 'one')
    && CPA_POOL === StoragePaths::capturePlacement(new Image((int)$restore['imageID']), new StorageNode(CPA_NODE)));

[$id, $text] = $task(1, 1);
$t->check("a deploy of the old generation gets a task; got $text", $id > 0);
$w->passes(3, '_deploymentPass');
$source = [];
try {
    $source = ArchiveUnicast::forTask(new Task($id), new StorageNode(CPA_NODE));
} catch (DeployRefused $e) {
    $text = $e->getMessage();
}
$t->check("and the client gets the old files, from the pool; got $text " . json_encode($source),
    $pool === ($source['root'] ?? '') && $holds($pool . '/' . $source['path'], 'one'));
$pdo->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID = $id");
$w->passes(3, '_deploymentPass');

ImageGenerations::requestDelete(10, 1);
$w->passes(5);
$t->check('a delete takes the row and the files; got ' . json_encode($rows()), [] === $rows()
    && !ImageArchiveStore::recipeExists($pool, POOLS_SERVER, 10, 1)
    && [] === glob(str_replace(' ', '\ ', $pool) . '/.chunks/' . POOLS_SERVER . '/store/*/*/*'));
$answers = [$capture('three'), $capture('four'), $capture('five')];
$w->passes(12);
$t->check('a trim keeps the newest two generations; got ' . json_encode([$answers, $rows()]), ['##', '##', '##'] === $answers
    && $archived(3, 4) === $rows() && !ImageArchiveStore::recipeExists($pool, POOLS_SERVER, 10, 2)
    && null !== ImageArchiveStore::readDone($pool, POOLS_SERVER, 10, 3) && $holds($pool . '/path10', 'five'));
$t->check('and none is there at the end; got ' . json_encode([$content($main), $content($other)]),
    $before === [$content($main), $content($other)]);

// ---- 2. A node with the capture capability only. ---------------------------
$w = $world(2);
PoolCaptureSsh::$archive = [false];
$t->check('no task while the image keeps generations, and the text names the node; got ' . json_encode($made = $task()),
    [0, CPA_REFUSED] === $made);
$pdo->exec('UPDATE images SET imageArchiveKeep = NULL WHERE imageID = 10');
$t->check('also when the number is the one of the server; got ' . json_encode($made = $task()), [0, CPA_REFUSED] === $made);
$keep(0);
PoolCaptureSsh::asked();
$answers = [$capture('one'), $capture('two')];
$t->check('the same node takes a capture of an image that keeps none; got ' . json_encode($answers), ['##', '##'] === $answers
    && $holds($pool . '/path10', 'two') && [] === $rows() && !file_exists($pool . '/' . $waiting(1)));
$asked = PoolCaptureSsh::asked();
$t->check('and it is not asked about generations; got ' . json_encode($asked), ['capture', 'capture'] === $asked);

// ---- 3. The keep number goes from 0 to 2 while the capture runs. -----------
$kept = static function () use (&$pool): string {
    return ' The upload is kept in ' . $pool . '/dev for at least 7 days after the upload. Nothing was moved or deleted.';
};
$capture('three');
[$id] = $task();
$staged = $upload($pool, 'four');
$pdo->exec('UPDATE tasks SET taskStateID = 3');
$pdo->exec('DELETE FROM cpaStates');
$keep(2);
$was = PoolWorld::tree($w->dir);
$answer = $checkout($id, ['capturePathID' => '6', 'archivePool' => '1', 'X-FOG-Archive-Pool' => '1']);
$t->check("an older node refuses the landing, with its name and the folder, whatever the client sends; got $answer",
    CPA_REFUSED . $kept() === $answer);
$t->check('no file has moved, and the task was never saved as done; got ' . json_encode($state($id)),
    $was === PoolWorld::tree($w->dir) && [3, false] === $state($id));
// With an upload token the files are in dev-https. After a second boot they
// can be in dev, and only the move finds out (#4130).
foreach (['192.0.2.60' => "$pool/dev-https", \FOG\Net\UploadToken::ASKED_AGAIN => "$pool/dev-https or $pool/dev"] as $from => $folders) {
    $pdo->prepare('UPDATE tasks SET taskUploadTokenHash = ?, taskUploadIP = ? WHERE taskID = ?')->execute([str_repeat('a', 64), $from, $id]);
    $answer = $checkout($id);
    $t->check("a token with the owner $from: the text names $folders; got $answer",
        CPA_REFUSED . " The upload is kept in $folders for at least 7 days after the upload. Nothing was moved or deleted." === $answer);
}
$pdo->exec("UPDATE tasks SET taskUploadTokenHash = '', taskUploadIP = '' WHERE taskID = $id");
PoolCaptureSsh::$archive = [true];
PoolCaptureSsh::$login = false;
$answer = $checkout($id);
$t->check("a node that refuses the login refuses it too; got $answer", 'Unable to connect to ssh during move upload.' . $kept() === $answer
    && $was === PoolWorld::tree($w->dir) && [3, false] === $state($id));
PoolCaptureSsh::$login = true;
PoolCaptureSsh::$archive = [true, false];
$answer = $checkout($id);
$t->check("the second check asks again: the same text, and the task is put back; got $answer " . json_encode($state($id)),
    CPA_REFUSED . $kept() === $answer && $was === PoolWorld::tree($w->dir) && [3, true] === $state($id) && [] === $rows());
PoolCaptureSsh::$archive = [true];
$answer = $checkout($id);
$t->check("after the update of the node the same upload lands; got $answer " . json_encode($rows()), '##' === $answer
    && $holds($pool . '/path10', 'four') && $holds($pool . '/' . $waiting(3), 'three') && !file_exists($staged)
    && [3 => '3/5/pending'] === $rows());

// ---- 4. The default pool changes while the capture runs. -------------------
foreach (['assigned to the pool' => true, 'on the pool only because it is the default' => false] as $label => $isPlaced) {
    $w = $world(2, $isPlaced);
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = ' . CPA_POOL);
    [$id] = $task();
    $upload($pool, 'one');
    $pdo->exec('UPDATE tasks SET taskStateID = 3');
    $pdo->exec('DELETE FROM cpaStates');
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = 0 WHERE snpID = ' . CPA_POOL);
    $pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 6');
    $was = PoolWorld::tree($w->dir);
    $refused = '';
    try {
        StoragePaths::assertCaptureStore(new Image(10), new StorageNode(CPA_NODE), CPA_POOL);
    } catch (DeployRefused $e) {
        $refused = $e->getMessage();
    }
    $answer = $checkout($id);
    $t->check("an image $label: got $answer / $refused", $isPlaced
        ? '##' === $answer && '' === $refused && $holds($pool . '/path10', 'one')
        : 0 === strpos($refused, 'This capture does not go to the storage pool that its image uses')
            && "The capture placement changed. The upload remains in $pool/dev for at least 7 days after the upload, and Current was not moved." === $answer
            && $was === PoolWorld::tree($w->dir) && [3, false] === $state($id));
}

// ---- 5. A failed save and a failed rename. ---------------------------------
foreach ([
    'the row cannot be saved' => [
        "CREATE TRIGGER `cpa_fault` BEFORE INSERT ON `imageArchive` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cpa fault'",
        'DROP TRIGGER `cpa_fault`',
        ''
    ],
    'the archive table cannot be read or written' => [
        'RENAME TABLE `imageArchive` TO `imageArchiveAway`', 'RENAME TABLE `imageArchiveAway` TO `imageArchive`', ''
    ],
    'the copy cannot be moved' => ['', '', '/pending/']
] as $label => [$break, $repair, $noRename]) {
    $w = $world(2);
    $capture('one');
    '' === $break || $pdo->exec($break);
    PoolCaptureSsh::$noRename = $noRename;
    $answer = $capture('two');
    '' === $repair || $pdo->exec($repair);
    PoolCaptureSsh::$noRename = '';
    $aside = $pool . '/path10.movetmp.img10.gen1';
    $t->check("$label: the new image is good, and the old copy stays beside it; got $answer", '##' === $answer
        && $holds($pool . '/path10', 'two') && $holds($aside, 'one') && [] === $rows());
    $t->check("$label: the audit log says where it is; got " . $audit(),
        0 === strpos($audit(), 'partial ') && false !== strpos($audit(), $aside));
    $answer = $capture('three');
    $w->passes(8);
    $t->check("$label: the next capture hands over both; got $answer " . json_encode($rows()),
        '##' === $answer && $archived(1, 2) === $rows() && !file_exists($aside));
}

// ---- 6. No node is asked. --------------------------------------------------
$w = $world(2);
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.1' WHERE ngmID = " . CPA_NODE);
PoolCaptureSsh::$archive = [false];
foreach ([1 => 'one', 2 => 'two'] as $id => $text) {
    // Admission needs an NFS export of this machine, so the row is written here.
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskImageID, taskNFSGroupID, taskNFSMemberID, taskCapturePathID)'
        . " VALUES ($id, 't$id', 1, 3, 2, 10, 1, " . CPA_NODE . ', ' . CPA_POOL . ')'
    );
    $upload($pool, $text);
    $answer = $checkout($id);
}
$asked = PoolCaptureSsh::asked();
$t->check("this server itself is not asked; got $answer " . json_encode([$rows(), $asked]),
    '##' === $answer && [1 => '3/5/pending'] === $rows() && [] === $asked);
$w = $world(2, false);
PoolCaptureSsh::$archive = [false];
$was = PoolWorld::tree($pool);
$answers = [$capture('one', $main), $capture('two', $main)];
$asked = PoolCaptureSsh::asked();
$t->check('a capture without a pool asks no node, and uses the main folder; got ' . json_encode([$answers, $rows(), $asked]),
    ['##', '##'] === $answers && [] === $asked && [1 => '3/-/pending'] === $rows()
    && $holds($main . '/path10', 'two') && $holds($main . '/' . $waiting(1), 'one') && $was === PoolWorld::tree($pool));

$t->finish();
