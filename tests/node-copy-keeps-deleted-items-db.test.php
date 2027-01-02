<?php
/**
 * A copy to another storage node never takes the files of an image in Recently
 * Deleted (#3834).
 *
 * THE RISK. An image is deleted and goes to Recently Deleted; its files stay on
 * the nodes of its storage group. A new image with the same path is captured in
 * another group, and then gets the first group too. The next pass replaced the
 * old files, and a restore of the deleted image found the wrong ones.
 *
 * Runs on a real database and real folders:
 *
 *  - FTP: the real replicateItems(), lifted by lib/replicate-items-harness.php,
 *    with the real Image::deletedImageRefusal(), RecycleBin::itemNeedingAt()
 *    and ImageVerificationManager. The FTP session is a double on the local
 *    disk. lftp does not run: this test puts the files there.
 *  - HTTPS: the real ImagePull with its real child. The master is a double.
 *
 *  1. The example of the issue, by both ways. The other nodes get the copy, the
 *     log and the image page say why and name no image, and the next pass goes
 *     on when the entry is gone or restored.
 *  2. Which paths, groups and nodes are refused.
 *  3. An entry that waits for the delete of its files; a failed read; a node
 *     that does not answer; a pass inside one storage group.
 *  4. A delete and a restore during the pass.
 *  5. A copy that is Verified keeps its row.
 *  6. The file of a snapin.
 *  7. An image on a storage pool: the pool counts, not the path of the node.
 *  8. A node that waited for its copy, and is the source now.
 *  9. A snapin of another storage group whose node is the same machine.
 * 10. How many statements a pass sends, and which writes it leaves out.
 * 11. The guards around the checks: when one does not ask, records nothing or
 *     goes on.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/node-copy-keeps-deleted-items-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\FileDeleteQueue;
use FOG\Items\Image;
use FOG\Items\RecycleBin;
use FOG\Items\User;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageVerificationManager;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Util\ImageIntegrity;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node copy keeps deleted items DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
require_once __DIR__ . '/lib/replicate-items-harness.php';

$pdo = efdBoot('nodecopybin');
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();

ReplicateItemsHarness::load(
    <<<'PHP'
    /** @var string[] what ran: "connect <address>" and "delete <path>" */
    public static $did = [];
    /** @var string the address of a node that does not answer */
    public static $down = '';
    /** @var array [address, function]: it runs once, when the files there are listed */
    public static $onList = [];
    public $_link;
    public function connect() {
        self::$did[] = 'connect ' . $this->host;
        $this->_link = $this;
        return $this->host !== self::$down;
    }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { self::$did[] = 'delete ' . $p; unlink($p); clearstatcache(); }
    public $cwd = '';
    public function chdirStub($p) { $this->cwd = $p; return is_dir($p); }
    public function pwdStub() { return rtrim($this->cwd, '/'); }
    public function rawlist($arg) {
        if (self::$onList && $this->host === self::$onList[0]) {
            $run = self::$onList[1];
            self::$onList = [];
            $run();
        }
        // As vsftpd: `LIST -a` of a folder has the line of the folder itself.
        $all = 0 === strpos($arg, '-a ');
        $dir = $all ? substr($arg, 3) : $arg;
        $lines = [];
        foreach (is_dir($dir) ? array_diff(scandir($dir), $all ? [] : ['.', '..']) : [] as $name) {
            $full = $dir . '/' . $name;
            $lines[] = sprintf(
                '%s    1 1000     1000     %8d Dec 23 09:44 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                filesize($full),
                $name
            );
        }
        return $lines;
    }
PHP
    ,
    true
);
\FOGTest\Image::$refusal = [Image::class, 'copyRefusal'];
\FOGTest\Image::$source = [Image::class, 'isReplicationSource'];
\FOGTest\Image::$DB = FogTestHarness::getStatic('FOGBase', 'DB');
\FOGTest\RecycleBin::$needing = [RecycleBin::class, 'itemNeedingAt'];
\FOGTest\RecycleBin::$naming = [RecycleBin::class, 'itemNeedsPath'];
\FOGTest\StoragePaths::$places = [\FOG\Util\StoragePaths::class, 'snapinPlaces'];
$rows = \FOGTest\ImageVerificationManager::$real = new ImageVerificationManager();
\FOGTest\Route::$filter = true;

/** The pull with a master, a login and a child for the test. */
class NckPull extends ImagePull
{
    /** @var int the image that the node pulls */
    public static $id = 0;
    /** @var string the root of the storage pool of the image, '' for the path of the node */
    public static $pool = '';

    // Another disk than the master: see tests/image-pull-same-store-db.test.php.
    protected function askMaster($target, \FOG\Service\ImagePullSource $src, int $imageID, string $folder): array
    {
        return [\FOG\Util\StoreProof::UNSEEN, ''];
    }
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return null;
    }

    public function receiverRoot($node, int $imageID): string
    {
        return self::$pool ?: (string)$node->ftppath;
    }
    protected function remotePass(): void
    {
    }
    protected function remoteKeep(string $root): array
    {
        return [];
    }
    /** @var bool[] the next answers of eligible(), then always true */
    public static $answers = [];

    /** Were all of $answers asked for? */
    public static function answered(): bool
    {
        return !self::$answers;
    }
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return self::$answers ? array_shift(self::$answers) : true;
    }
    protected function masterRow(int $groupID): ?array
    {
        return ['ngmID' => 2, 'ngmHostname' => '10.9.0.2', 'ngmWebroot' => 'fog', 'ngmTlsPin' => str_repeat('P', 43) . '='];
    }
    protected function imageIDs(int $groupID): array
    {
        return [self::$id];
    }
    protected function secret(): string
    {
        return 'test-only';
    }
    protected function lookupHash(int $nodeID, string $key): ?array
    {
        return null;
    }
    protected function storeHash(int $nodeID, string $key, array $stat): void
    {
    }
    protected function flushHashes(): void
    {
    }
    protected function childCommand(): array
    {
        return [PHP_BINARY, dirname(__DIR__) . '/packages/service/FOGSyncReplicator/imagepull.php'];
    }
}

// ------------------------------------------------------------- the FOG server

$reserved = (string)tempnam(sys_get_temp_dir(), 'nck');
$root = $reserved . '.d';
$creator = getmypid();
register_shutdown_function(static function () use ($root, $reserved, $creator) {
    if (getmypid() === $creator) {
        exec('rm -rf ' . escapeshellarg($root));
        @unlink($reserved);
    }
});
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'A'), (2, 'B'), (3, 'C'), (4, 'D')");
// Node 4 is no master: it pulls. Node 5 is node 2 in another storage group.
foreach ([1 => [1, 1, 1], 2 => [2, 1, 2], 3 => [3, 1, 3], 4 => [2, 0, 4], 5 => [4, 1, 2]] as $id => list($group, $master, $place)) {
    foreach (["$root/n$place", "$root/s$place"] as $dir) {
        is_dir($dir) || mkdir($dir, 0777, true);
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`)'
        . " VALUES (?, ?, ?, ?, ?, ?, ?, '1', ?, 'u', 'p')"
    )->execute([$id, "node$id", $group, (string)$master, "$root/n$place", "$root/n$place", "$root/s$place", "10.9.0.$place"]);
    \FOGTest\Route::$nodes[$id] = (object)[
        'id' => $id, 'name' => "node$id", 'ip' => "10.9.0.$place", 'online' => true, 'isMaster' => (bool)$master,
        'storagegroupID' => $group, 'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
        'ftppath' => "$root/n$place", 'snapinpath' => "$root/s$place"
    ];
}
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`) VALUES (1, 'Everything')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (9, 'Windows 10')");
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);

$last = 0;
// Every deleted item has a name with "secret" in it: no text may show one.
$addImage = static function (string $name, string $path, array $groups) use ($pdo, &$last): int {
    $id = ++$last;
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageGeneration`)'
        . ' VALUES (?, ?, ?, 1, 1, 9, 1)'
    )->execute([$id, $name . $id, $path]);
    foreach ($groups as $n => $group) {
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`)' . " VALUES ($id, $group, " . (int)(0 === $n) . ')');
    }
    return $id;
};
// Deletes an item as the API does: its files stay. The ID of the entry.
$delete = static function (int $id, string $type = 'image') use ($pdo): int {
    Route::deletemass($type, ['id' => [$id]]);
    return (int)$pdo->query("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = '$type' AND `doObjectID` = $id")->fetchColumn();
};
// Writes a file, and its hash as the node of that folder has it.
$put = static function (string $path, string $text) use ($root): void {
    $file = "$root/$path";
    is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
    file_put_contents($file, $text);
    touch($file, 1700000000);
    clearstatcache();
    FileHashFakes::$rows[FileHashFakes::key((int)$path[1], $file)] = [
        'size' => strlen($text), 'mtime' => 1700000000, 'ctime' => filectime($file), 'sha256' => hash('sha256', $text)
    ];
};
// The files below a folder, path => content.
$tree = static function (string $below) use ($root): array {
    $files = [];
    if (is_dir("$root/$below")) {
        $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$below", \FilesystemIterator::SKIP_DOTS));
        foreach ($all as $file) {
            $files[substr($file->getPathname(), strlen("$root/$below") + 1)] = file_get_contents($file->getPathname());
        }
    }
    ksort($files);
    return $files;
};
// "state: message" of an image on a node, '' for no row.
$shown = static function (int $image, int $node) use ($pdo): string {
    return (string)$pdo->query(
        "SELECT CONCAT(`ivState`, ': ', `ivMessage`) FROM `imageVerifications` WHERE `ivImageID` = $image AND `ivNodeID` = $node"
    )->fetchColumn();
};
// A row that says that a node waited, from an earlier pass.
$waited = static function (int $image, int $node, int $generation = 1) use ($rows): void {
    $rows->record($image, $node, ['generation' => $generation, 'state' => 'failed', 'failures' => '[]', 'message' => 'an old reason']);
};
// Every text that a pass logged, for the check that none names an item.
$texts = '';

/** @var array $pools node ID => the storage pool there of the image that a pass copies, false for one that is not available */
$pools = [];
// The replicator, with nodes that confirm the files of their storage pool. Its
// parent is made at run time, so this class is too.
eval(<<<'PHP'
class NckReplicator extends \FOGTest\Svc
{
    public static $root = '';

    public function replicaFileInfo($source, $target, int $imageID, string $path): array
    {
        $image = new \FOG\Items\Image($imageID);
        $file = self::$root . '/p' . (int)$target->id . '/' . $image->get('path') . '/' . $path;
        return ['size' => (int)filesize($file), 'sha256' => (string)hash_file('sha256', $file), 'why' => '', 'all' => false];
    }
}
NckReplicator::$root = $root;
PHP
);
$replicator = 'NckReplicator';
/** @var \FOGTest\Svc|null $service the replicator of the next copies, for more than one in a pass; null for a new one each */
$service = null;
/** @var array $transfers the transfers that the replicator of the next pass still holds (procRef) */
$transfers = [];
/**
 * One pass of the replicator for an item, from node 1 to the other masters, or
 * inside storage group 2.
 *
 * What lftp would bring is there after it: the files of the sender.
 */
$push = static function (int $id, int $from = 1, string $type = 'Image', bool $toGroups = false, int $generation = 1) use ($pdo, $put, $tree, $replicator, &$texts, &$pools, &$service, &$transfers): array {
    if ('Image' === $type) {
        $row = $pdo->query("SELECT `imageName`, `imagePath` FROM `images` WHERE `imageID` = $id")->fetch(\PDO::FETCH_NUM);
        $groups = $pdo->query("SELECT `igaStorageGroupID` FROM `imageGroupAssoc` WHERE `igaImageID` = $id")->fetchAll(\PDO::FETCH_COLUMN);
        $fields = ['name' => $row[0], 'path' => $row[1], 'generation' => $generation];
    } else {
        $row = $pdo->query("SELECT `sName`, `sFilePath` FROM `snapins` WHERE `sID` = $id")->fetch(\PDO::FETCH_NUM);
        $groups = [1, 2, 3];
        $fields = ['name' => $row[0], 'file' => $row[1], 'hash' => ''];
    }
    $item = new \FOGTest\Item($type, ['id' => $id, 'storagegroups' => array_map('intval', $groups)] + $fields);
    \FOGTest\Ftp::$did = \FOGTest\Svc::$out = \FOGTest\Svc::$faults = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    $svc = $service ?: new $replicator();
    foreach (['started', 'stopped', 'procRef'] as $list) {
        $svc->$list = [];
    }
    $svc->procRef = $transfers;
    $svc->selectedPools = $pools;
    clearstatcache();
    $svc->replicateItems($from, $from, $item, $toGroups || 1 === $from);
    $sent = [];
    foreach ($svc->started as $command) {
        $node = preg_match('/10\.9\.0\.(\d)/', $command, $m) ? (int)$m[1] : 0;
        $sent[] = $node;
        $folder = 'Image' === $type ? '/' . trim($row[1], '/') : '';
        foreach ($tree(('Image' === $type ? 'n' : 's') . $from . $folder) as $name => $text) {
            $put((isset($pools[$node]) ? 'p' : ('Image' === $type ? 'n' : 's')) . $node . $folder . '/' . $name, $text);
        }
    }
    $texts .= $log = implode("\n", \FOGTest\Svc::$out) . "\n";
    return ['sent' => $sent, 'did' => \FOGTest\Ftp::$did, 'log' => $log, 'stopped' => count($svc->stopped)];
};

/** @var string[] $requests what the pull asked for */
$requests = [];
/** @var callable|null $onRequest runs once, before the next answer */
$onRequest = null;
$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fogproject', 'dir' => '/home/fogproject'];
/** One pass of node 4, which pulls the image over HTTPS from a double. */
$pull = static function (int $id) use ($pdo, $tree, $account, &$requests, &$onRequest, &$texts): array {
    $path = trim((string)$pdo->query("SELECT `imagePath` FROM `images` WHERE `imageID` = $id")->fetchColumn(), '/');
    $files = $tree("n1/$path");
    $requests = [];
    ImagePull::$fetcher = static function (string $url, array $opt, callable $onBody) use ($id, $files, &$requests, &$onRequest) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $requests[] = $q['op'];
        if ($onRequest) {
            $run = $onRequest;
            $onRequest = null;
            $run();
        }
        $body = null;
        if ('manifest' === $q['op']) {
            $list = [];
            foreach ($files as $name => $text) {
                $list[] = ['path' => $name, 'size' => strlen($text), 'sha256' => hash('sha256', $text)];
            }
            $body = (string)json_encode(['image' => $id, 'generation' => 1, 'files' => $list]);
        } elseif ('file' === $q['op']) {
            $body = $files[$q['path']] ?? null;
        }
        $status = null === $body ? 404 : 200;
        $onBody(null === $body ? 'Not found' : $body, $status);
        return ['status' => $status, 'error' => '', 'errno' => 0];
    };
    $log = '';
    NckPull::$id = $id;
    $service = new NckPull(
        $account,
        '/usr/bin/setpriv',
        [],
        'not used',
        static function ($line) use (&$log) {
            $log .= $line . "\n";
        }
    );
    $service->run([\FOGTest\Route::$nodes[4]]);
    clearstatcache();
    $texts .= $log;
    return ['requests' => count($requests), 'log' => $log];
};
$refused = static function (string $path): string {
    return "An image in Recently Deleted still has its files in the folder $path. Delete it there for good, or change the path"
        . ' of this image. If you do not see it there, ask an administrator. Nothing was moved or deleted.';
};
$unread = static function (string $path): string {
    return "FOG could not check whether an image in Recently Deleted has its files in the folder $path."
        . ' The FOG error log has the cause. Nothing was moved or deleted.';
};

// ------------------------------------------------------------- 1: the example

foreach (['gone for good' => false, 'restored' => true] as $end => $restore) {
    $path = $restore ? 'win11b' : 'win11';
    $old = $addImage('secret', $path, [2]);
    foreach ([2, 4] as $node) {
        $put("n$node/$path/d1p1.img", 'the files of the deleted image');
        $put("n$node/$path/only-old.img", 'old');
    }
    $entry = $delete($old);
    $new = $addImage('New', $path, [1, 2, 3]);
    $put("n1/$path/d1p1.img", 'the new files');
    $before = [$tree('n2'), $tree('n4')];
    // The services run with no user. One who may see every image must not get
    // a name either: the text is stored for all.
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User($restore ? 0 : 1));
    $got = $push($new);
    $t->check(
        "FTP, $end: nothing is deleted or sent on the node of the deleted image, no session is opened there ("
            . json_encode([$got['sent'], $got['did']]) . ')',
        $entry > 0 && $before[0] === $tree('n2') && [3] === $got['sent'] && ['connect 10.9.0.3'] === $got['did']
    );
    $t->check("FTP, $end: the other node gets the copy", ['d1p1.img' => 'the new files'] === $tree("n3/$path"));
    $t->check("FTP, $end: a transfer that still runs to that node stops", 1 === $got['stopped']);
    $t->check(
        "FTP, $end: the log and the image page say why (" . $shown($new, 2) . ')',
        'failed: ' . $refused($path) === $shown($new, 2) && '' === $shown($new, 1)
            && 1 === substr_count($got['log'], "New$new: not copying to node2: " . $refused($path))
            && false === strpos($shown($new, 3), 'failed')
    );
    $got = $pull($new);
    $t->check(
        "HTTPS, $end: nothing is requested, and the files stay (" . json_encode($got) . ')',
        0 === $got['requests'] && $before[1] === $tree('n4')
    );
    $t->check(
        "HTTPS, $end: the log and the image page say why (" . $shown($new, 4) . ')',
        'failed: ' . $refused($path) === $shown($new, 4) && false !== strpos($got['log'], $refused($path))
    );
    // Nothing changes on the next pass.
    $got = $push($new);
    $t->check(
        "FTP, $end: the next pass waits too, with one row",
        $before[0] === $tree('n2') && [] === $got['sent'] && 'failed: ' . $refused($path) === $shown($new, 2)
    );

    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    RecycleBin::changeObject($entry, $restore);
    $got = $push($new);
    $t->check(
        "FTP, $end: the next pass goes on (" . json_encode($got['sent']) . ')',
        [2] === $got['sent'] && ['d1p1.img' => 'the new files'] === $tree("n2/$path") && 0 === $got['stopped']
    );
    $t->check(
        "FTP, $end: the reason is gone, and the copy is no repair (" . $shown($new, 2) . ')',
        'notverified: ' === $shown($new, 2) && false === $rows->markRepairing($new, 2, 1)
    );
    $got = $pull($new);
    $t->check(
        "HTTPS, $end: the next pass goes on (" . $shown($new, 4) . ')',
        'verified: ' === $shown($new, 4) && ['d1p1.img' => 'the new files'] === $tree("n4/$path")
    );
}

// --------------------------------------- 2: which paths, groups and nodes wait

/** @var array<string, array{string, string, int, int[]}> $places */
$places = [
    // the path of the deleted image, that of the new one, the storage group of
    // the deleted one, and the nodes that get nothing
    'the entry with a slash behind' => ['p1/', 'p1', 2, [2, 4]],
    'the entry with a slash in front' => ['/p2', 'p2', 2, [2, 4]],
    'the image with both slashes, in another case' => ['p3', '/P3/', 2, [2, 4]],
    'a folder inside the image folder' => ['p4/a/win11', 'p4', 2, [2, 4]],
    'a folder around the image folder' => ['p5', 'p5/win11', 2, []],
    'the same start of the name' => ['p6', 'p60', 2, []],
    'the same path on the disk of another storage group' => ['p7', 'p7', 3, [3]],
    'a storage group that shares the node' => ['p8', 'p8', 4, [2]],
    'the entry with no storage group: the lowest one has it' => ['p9', 'p9', 0, []],
];
foreach ($places as $what => list($gone, $path, $group, $wait)) {
    $old = $addImage('secret', $gone, $group ? [$group] : []);
    foreach ([2 => [2, 4], 3 => [3], 4 => [2]][$group] ?? [] as $node) {
        $put("n$node/" . trim($gone, '/') . '/d1p1.img', 'the files of the deleted image');
    }
    $entry = $delete($old);
    $new = $addImage('New', $path, [1, 2, 3]);
    $folder = trim($path, '/');
    $put("n1/$folder/d1p1.img", 'the new files');
    $before = [];
    foreach ([2, 3, 4] as $node) {
        $before[$node] = $tree("n$node");
    }
    $push($new);
    $pull($new);
    $new4 = ['d1p1.img' => 'the new files'];
    foreach ([2 => 'FTP', 3 => 'FTP', 4 => 'HTTPS'] as $node => $by) {
        $waits = in_array($node, $wait, true);
        $t->check(
            "$what, $by to node $node: " . ($waits ? 'waits' : 'goes on') . ' (' . $shown($new, $node) . ')',
            $entry > 0 && ($waits
                ? $before[$node] === $tree("n$node") && 'failed: ' . $refused($path) === $shown($new, $node)
                : $new4 === $tree("n$node/$folder") && 0 !== strpos($shown($new, $node), 'failed'))
        );
        if (!$waits && in_array($node, [2 => [2, 4], 3 => [3], 4 => [2]][$group] ?? [], true)) {
            $kept = $tree("n$node/" . trim($gone, '/'));
            $t->check("$what, node $node: the files of the deleted image stay", 'the files of the deleted image' === ($kept['d1p1.img'] ?? ''));
        }
    }
    if ($wait) {
        RecycleBin::changeObject($entry, false);
        $push($new);
        $pull($new);
        $t->check(
            "$what: every node gets the copy when the entry is gone",
            [$new4, $new4, $new4] === [$tree("n2/$folder"), $tree("n3/$folder"), $tree("n4/$folder")]
                && [] === preg_grep('/^failed/', [$shown($new, 2), $shown($new, 3), $shown($new, 4)])
        );
    }
}

// ----------------------- 3: a held delete, a failed read, a node with no answer

$held = $addImage('secret', 'held', [2]);
$put('n2/held/d1p1.img', 'the files of the deleted image');
$put('n4/held/d1p1.img', 'the files of the deleted image');
$entry = $delete($held);
FileDeleteQueue::queueHeld('Image', 'held', 2, $entry);
$new = $addImage('New', 'held', [1, 2, 3]);
$put('n1/held/d1p1.img', 'the new files');
$before = [$tree('n2'), $tree('n4')];
$got = $push($new);
$pull($new);
$t->check(
    'an entry that waits for the delete of its files stops the copy by both ways',
    $before === [$tree('n2'), $tree('n4')] && [3] === $got['sent']
        && 'failed: ' . $refused('held') === $shown($new, 2) && 'failed: ' . $refused('held') === $shown($new, 4)
);

// Inside storage group 2, node 2 is the source. It waits for its own copy, so
// nothing goes on from there, and node 4 shows why it gets none.
$audits = [];
\FOGTest\Svc::$auditSink = static function (...$row) use (&$audits) {
    $audits[] = $row;
};
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new AND `ivNodeID` = 4");
$got = $push($new, 2);
$t->check(
    'a pass inside one storage group, the master waits too: the member shows why (' . $shown($new, 4) . ')',
    'failed: ' . $refused('held') === $shown($new, 4) && [] === $got['sent'] && [] === $got['did']
);
$t->check('and a transfer that still runs to the member stops', 1 === $got['stopped']);
$t->check(
    'and no text says that a check failed (' . $got['log'] . ')',
    false === strpos($got['log'], 'failed verification') && [] === $audits
        && 1 === substr_count($got['log'], "New$new: this node waits for its own copy")
);
$rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => '{"count":1,"items":[]}', 'message' => 'a check']);
$got = $push($new, 2);
$t->check(
    'when a check failed there, the log and the audit log say so',
    1 === substr_count($got['log'], 'failed verification') && 1 === count($audits)
);
\FOGTest\Svc::$auditSink = null;
// With no row the master is asked too: it is not in the group that the image is
// copied from, so its files can still be those of the deleted image.
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
$got = $push($new, 2);
$t->check(
    'a pass inside one storage group: the master and the node that gets the files are asked (' . json_encode($got['did']) . ')',
    $before === [$tree('n2'), $tree('n4')] && [] === $got['sent'] && [] === $got['did']
        && 1 === substr_count($got['log'], 'not copying to node2') && 1 === substr_count($got['log'], 'not copying to node4')
);
// The source of the image itself is not asked: it only reads.
$got = $push($new);
$t->check('the source of the image is not asked', false === strpos($got['log'], 'not copying to node1') && [3] === array_unique(array_merge([3], $got['sent'])));
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new AND `ivNodeID` = 2");

\FOGTest\Ftp::$down = '10.9.0.2';
RecycleBin::changeObject($entry, false);
// With the repair setting on, the pass inside the group waits until the master
// is Verified. The members lose the old reason at once.
\FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] = '1';
$got = $push($new, 2);
$t->check(
    'the entry is gone, and the master is not verified yet: the member does not wait for the entry any more (' . $shown($new, 4) . ')',
    'notverified: ' === $shown($new, 4) && 1 === substr_count($got['log'], 'not verified') && 0 === $got['stopped']
);
// The same while a capture is queued.
$waited($new, 4);
\FOGTest\DeployPolicy::$verified["$new|2"] = \FOGTest\ImageIntegrity::$capturing[$new] = true;
$got = $push($new, 2);
\FOGTest\Svc::$settings = \FOGTest\DeployPolicy::$verified = \FOGTest\ImageIntegrity::$capturing = [];
$t->check(
    'and so it is while a capture is queued (' . $shown($new, 4) . ')',
    'notverified: ' === $shown($new, 4) && 1 === substr_count($got['log'], 'a capture is queued or running')
);
$new = $addImage('New', 'down', [1, 2, 3]);
$put('n1/down/d1p1.img', 'the new files');
$got = $push($new);
\FOGTest\Ftp::$down = '';
$t->check(
    'a node that does not answer: the other one gets the copy',
    [3] === $got['sent'] && [] === $tree('n2/down') && ['d1p1.img' => 'the new files'] === $tree('n3/down')
);

$new = $addImage('New', 'unread', [1, 2, 3]);
$put('n1/unread/d1p1.img', 'the new files');
foreach ([2, 3, 4] as $node) {
    $put("n$node/unread/d1p1.img", 'any old files');
}
$old3 = ['d1p1.img' => 'any old files'];
$hide = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `deletedObjects` TO `gone_deletedObjects`');
};
$back = static function () use ($pdo) {
    $pdo->exec('RENAME TABLE `gone_deletedObjects` TO `deletedObjects`');
};
$hide();
$got = $push($new);
$pull($new);
$asked = count($requests);
$back();
$t->check(
    'Recently Deleted cannot be read: nothing is copied or deleted on any node',
    [] === $got['sent'] && [] === $got['did'] && 0 === $asked
        && [$old3, $old3, $old3] === [$tree('n2/unread'), $tree('n3/unread'), $tree('n4/unread')]
);
$t->check(
    'and the image page says so (' . $shown($new, 2) . ')',
    ['failed: ' . $unread('unread')] === array_unique([$shown($new, 2), $shown($new, 3), $shown($new, 4)])
);
\FOGTest\Ftp::$onList = ['10.9.0.2', $hide];
$got = $push($new);
$back();
$t->check(
    'it cannot be read any more when the first file would go: nothing is deleted or sent',
    ['connect 10.9.0.2'] === $got['did'] && [] === $got['sent'] && $old3 === $tree('n2/unread')
        && 'failed: ' . $unread('unread') === $shown($new, 2)
);
$got = $push($new);
$pull($new);
$t->check(
    'the pass after that goes on by both ways',
    [2, 3] === $got['sent'] && 'the new files' === $tree('n2/unread')['d1p1.img'] && 'verified: ' === $shown($new, 4)
);

// ------------------------------------ 4: a delete or a restore during the pass

/** @var array<string, array<string, string>> $first what node 2 has first */
$first = [
    'a file that only the node has' => ['a.img' => 'same', 'b.img' => 'the new files', 'x.img' => 'old'],
    'a file that differs' => ['a.img' => 'same', 'b.img' => 'an old file'],
    'a file that is not there' => ['a.img' => 'same'],
];
$n = 0;
foreach ($first as $what => $files) {
    $path = 'during' . ++$n;
    // Two live images with one folder, until one of them is deleted.
    $old = $addImage('secret', $path, [2]);
    $new = $addImage('New', $path, [1, 2, 3]);
    $put("n1/$path/a.img", 'same');
    $put("n1/$path/b.img", 'the new files');
    foreach ($files as $name => $text) {
        $put("n2/$path/$name", $text);
    }
    ksort($files);
    \FOGTest\Ftp::$onList = ['10.9.0.2', static function () use ($delete, $old, &$entry) {
        $entry = $delete($old);
    }];
    $got = $push($new);
    $t->check(
        "a delete while the files are compared, $what: nothing is deleted or sent (" . json_encode($got['did']) . ')',
        [] === \FOGTest\Ftp::$onList && $files === $tree("n2/$path") && [3] === $got['sent']
            && 'failed: ' . $refused($path) === $shown($new, 2)
    );
    RecycleBin::changeObject($entry, false);
    $got = $push($new);
    $t->check(
        "$what: the next pass goes on when the entry is gone",
        ['a.img' => 'same', 'b.img' => 'the new files'] === $tree("n2/$path") && 'notverified: ' === $shown($new, 2)
    );
}

$old = $addImage('secret', 'pulling', [2]);
$new = $addImage('New', 'pulling', [1, 2]);
$put('n1/pulling/d1p1.img', 'the new files');
$put('n4/pulling/d1p1.img', 'the files of the deleted image');
$onRequest = static function () use ($delete, $old, &$entry) {
    $entry = $delete($old);
};
$got = $pull($new);
$t->check(
    'HTTPS, a delete while the files come: none of them replaces a file (' . json_encode($got) . ')',
    $got['requests'] > 1 && ['d1p1.img' => 'the files of the deleted image'] === $tree('n4/pulling')
        && 'failed: ' . $refused('pulling') === $shown($new, 4)
);
// The files that came wait too, for as long as the entry is there. A row that
// cannot be written must not end the pass.
$away = static function (bool $gone) use ($pdo) {
    $pdo->exec(
        $gone ? 'RENAME TABLE `imageVerifications` TO `awayVerifications`'
            : 'RENAME TABLE `awayVerifications` TO `imageVerifications`'
    );
};
$noRow = 'Could not record the sync state of node 4';
$away(true);
try {
    $got = $pull($new);
} catch (\Throwable $e) {
    $got = ['requests' => -1, 'log' => $e->getMessage()];
}
$away(false);
$t->check(
    'HTTPS: the reason cannot be stored, and the pass goes on (' . json_encode($got) . ')',
    0 === $got['requests'] && 1 === substr_count($got['log'], $noRow)
);
RecycleBin::changeObject($entry, false);
$away(true);
$onRequest = static function () use ($away) {
    $away(false);
};
try {
    $got = $pull($new);
} catch (\Throwable $e) {
    $away(false);
    $got = ['requests' => -1, 'log' => $e->getMessage()];
}
$onRequest = null;
$t->check(
    'HTTPS: a later pass goes on when the entry is gone, with the files that came before (' . json_encode($got) . ')',
    ['d1p1.img' => 'the new files'] === $tree('n4/pulling') && 'verified: ' === $shown($new, 4) && 1 === $got['requests']
        && 1 === substr_count($got['log'], $noRow)
);
$waited($new, 4);
$during = '';
$onRequest = static function () use ($shown, $new, &$during) {
    $during = $shown($new, 4);
};
$pull($new);
$t->check("HTTPS: an old reason is gone when the pull goes on ($during)", 'notverified: ' === $during);

// The image comes back between two reads of one check.
foreach (['FTP' => 2, 'HTTPS' => 4] as $by => $node) {
    $path = strtolower("back$by");
    $old = $addImage('secret', $path, [2]);
    $new = $addImage('New', $path, [1, 2]);
    $put("n1/$path/d1p1.img", 'the new files');
    $put("n$node/$path/d1p1.img", 'the files of the deleted image');
    $entry = $delete($old);
    BinReadStatement::arm($pdo, 0, static function () use ($entry) {
        RecycleBin::changeObject($entry, true);
    });
    'FTP' === $by ? $push($new) : $pull($new);
    $t->check(
        "$by, a restore between two reads: nothing changes (" . $shown($new, $node) . ')',
        BinReadStatement::disarm() && ['d1p1.img' => 'the files of the deleted image'] === $tree("n$node/$path")
            && 0 === strpos($shown($new, $node), "failed: Another image now has its files in the folder $path.")
    );
}

// An image inside the folder comes back after the pass read which folders to
// leave out. Its entry is of storage group 3, so nodes 2 and 4 did not wait.
foreach (['FTP' => 3, 'HTTPS' => 4] as $by => $node) {
    $path = strtolower("outer$by");
    $old = $addImage('secret', "$path/inner", [3]);
    $new = $addImage('New', $path, [1, 2, 3]);
    $put("n1/$path/d1p1.img", 'the new files');
    $put("n$node/$path/inner/d1p1.img", 'the files of the inner image');
    $entry = $delete($old);
    $restore = static function () use ($entry) {
        RecycleBin::changeObject($entry, true);
    };
    if ('FTP' === $by) {
        \FOGTest\Ftp::$onList = ['10.9.0.2', $restore];
        $push($new);
    } else {
        $onRequest = $restore;
        $pull($new);
    }
    $t->check(
        "$by, an image inside the folder comes back during the pass: nothing changes (" . $shown($new, $node) . ')',
        ['inner/d1p1.img' => 'the files of the inner image'] === $tree("n$node/$path")
            && "failed: The folder of another image is now inside the folder $path. The next pass leaves it out. Nothing was moved or deleted."
            === $shown($new, $node)
    );
    'FTP' === $by ? $push($new) : $pull($new);
    $t->check(
        "$by: the next pass goes on, and leaves out the folder of that image (" . $shown($new, $node) . ')',
        ['d1p1.img' => 'the new files', 'inner/d1p1.img' => 'the files of the inner image'] === $tree("n$node/$path")
            && 0 !== strpos($shown($new, $node), 'failed')
    );
}

// ------------------------------------------------- 5: a copy that is Verified

$old = $addImage('secret', 'right', [2]);
$new = $addImage('New', 'right', [1, 2]);
foreach ([1, 2, 4] as $node) {
    $put("n$node/right/d1p1.img", 'the new files');
}
foreach ([2, 4] as $node) {
    $rows->record($new, $node, ['generation' => 1, 'state' => 'verified', 'lastSuccessGeneration' => 1]);
}
$entry = $delete($old);
$got = $push($new);
$also = $pull($new);
$t->check(
    'a copy that is Verified stays Verified, and the log says why nothing is copied',
    ['verified: ', 'verified: '] === [$shown($new, 2), $shown($new, 4)] && [] === $got['sent'] && 0 === $also['requests']
        && false !== strpos($got['log'], $refused('right')) && false !== strpos($also['log'], $refused('right'))
);
// An administrator asks for a check: that says nothing about the files.
$rows->record($new, 4, ['state' => 'pending', 'requested' => 1]);
$pull($new);
$t->check('and one that waits for a check that was asked for stays Pending', 'pending: ' === $shown($new, 4));
$pdo->exec("UPDATE `images` SET `imageGeneration` = 2 WHERE `imageID` = $new");
$pull($new);
$t->check('after the next capture it is an old copy, and the image page says why', 'failed: ' . $refused('right') === $shown($new, 4));
// The refusal replaces what a check said, so a check is due after it.
$found = '{"count":1,"items":[{"path":"d1p1.img","problem":"checksum"}]}';
$rows->record($new, 2, ['generation' => 2, 'state' => 'failed', 'failures' => $found, 'message' => 'a check']);
$got = $push($new);
$t->check(
    'a check found this copy bad: its result stays, and the log says why nothing is copied',
    'failed: a check' === $shown($new, 2) && $found === $pdo->query("SELECT `ivFailures` FROM `imageVerifications` WHERE `ivImageID` = $new AND `ivNodeID` = 2")->fetchColumn()
        && [] === $got['sent'] && false !== strpos($got['log'], $refused('right'))
);
$rows->record($new, 2, ['generation' => 1]);
$push($new);
$t->check('a check found an older copy bad: the image page says why nothing is copied', 'failed: ' . $refused('right') === $shown($new, 2));
RecycleBin::changeObject($entry, false);
$push($new);
$t->check(
    'and a check is due when the entry is gone',
    'notverified: ' === $shown($new, 2) && ImageIntegrity::DUE === $rows->currentRow($new, 2)['requested']
);
// Only a refusal is taken back.
foreach (['a check' => $found, 'a pull that stopped' => null] as $what => $failures) {
    $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $failures, 'message' => $what]);
    $push($new);
    $t->check("a Failed result of $what stays", "failed: $what" === $shown($new, 2));
}

// ---------------------------------------------------- 6: the file of a snapin

$addSnapin = static function (string $name, string $file, int $group) use ($pdo, &$last): int {
    $id = ++$last;
    $pdo->prepare('INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (?, ?, ?)')->execute([$id, $name . $id, $file]);
    $pdo->exec("INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES ($id, $group, 1)");
    return $id;
};
$state = static function (int $id, int $node): array {
    return \FOGTest\SyncStateManager::$rows["snapin|$id|$node"] ?? ['', ''];
};
$old = $addSnapin('secret', 'setup.exe', 2);
$put('s2/setup.exe', 'the file of the deleted snapin');
$entry = $delete($old, 'snapin');
$new = $addSnapin('NewSnapin', 'setup.exe', 1);
$put('s1/setup.exe', 'the new file');
$got = $push($new, 1, 'Snapin');
$why = 'A snapin in Recently Deleted still needs the file setup.exe on this node. Delete it there for good, or give this snapin'
    . ' a file with another name. If you do not see it there, ask an administrator. The file is not replaced.';
$t->check(
    'a snapin: its file does not replace that of a deleted snapin, and the other node gets it (' . json_encode($got['sent']) . ')',
    $entry > 0 && [3] === $got['sent'] && ['setup.exe' => 'the file of the deleted snapin'] === $tree('s2')
        && ['setup.exe' => 'the new file'] === $tree('s3')
);
$t->check(
    'a snapin: the log and the Storage Sync overview say why (' . json_encode($state($new, 2)) . ')',
    ['refused', $why] === $state($new, 2) && 'refused' !== $state($new, 3)[0] && false !== strpos($got['log'], $why)
);
$hide();
$got = $push($new, 1, 'Snapin');
$back();
$t->check(
    'a snapin, a failed read: the file is not replaced (' . $state($new, 2)[1] . ')',
    [] === $got['sent'] && ['setup.exe' => 'the file of the deleted snapin'] === $tree('s2')
        && 'refused' === $state($new, 2)[0] && 0 === strpos($state($new, 2)[1], 'FOG could not check whether a snapin in Recently Deleted needs')
        && 1 === count(\FOGTest\Svc::$faults)
);
// The same file needs no copy, and a missing one replaces nothing.
$put('s2/setup.exe', 'the new file');
$got = $push($new, 1, 'Snapin');
$t->check('a snapin: the same file is in sync', [] === $got['sent'] && 'insync' === $state($new, 2)[0]);
unlink("$root/s2/setup.exe");
$got = $push($new, 1, 'Snapin');
$t->check('a snapin: a missing file is sent', [2] === $got['sent'] && ['setup.exe' => 'the new file'] === $tree('s2'));
$put('s2/setup.exe', 'the file of the deleted snapin');
RecycleBin::changeObject($entry, false);
$got = $push($new, 1, 'Snapin');
$t->check('a snapin: the next pass goes on when the entry is gone', [2] === $got['sent'] && ['setup.exe' => 'the new file'] === $tree('s2'));

// --------------------------------------------- 7: an image on a storage pool

// The deleted image is of another storage group. A node of that group is on the
// same machine, with another path, and has the same pool.
foreach (['FTP' => [2, 6, 5], 'HTTPS' => [4, 7, 6]] as $by => list($node, $twin, $group)) {
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($group, 'group$group')");
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
        . " VALUES (?, ?, ?, '1', ?, ?, '1', ?)"
    )->execute([$twin, "node$twin", $group, "$root/n$twin", "$root/n$twin", "10.9.0.$node"]);
    $addPool = $pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`) VALUES (?, ?, ?, ?, ?)');
    foreach ([$node, $twin] as $at) {
        $addPool->execute([$at, $at, "$root/p$node", "$root/p$node", 'test-uuid']);
    }
    $path = strtolower("pool$by");
    $old = $addImage('secret', $path, [$group]);
    $new = $addImage('New', $path, [1, 2, 3]);
    $put("n1/$path/d1p1.img", 'the new files');
    $put("p$node/$path/d1p1.img", 'the files of the deleted image');
    touch("$root/p$node/.mntcheck");
    $entry = $delete($old);
    $copy = static function (bool $onPool) use ($by, $node, $root, $new, $pdo, $push, $pull, &$pools): array {
        $pdo->exec("DELETE FROM `imageOnNode` WHERE `ionImageID` = $new");
        $pools = [];
        NckPull::$pool = '';
        if ($onPool) {
            $pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ($new, $node, $node)");
            $pools = [$node => ['path' => "$root/p$node", 'ftppath' => "$root/p$node", 'managed' => true]];
            NckPull::$pool = "$root/p$node";
        }
        return 'FTP' === $by ? $push($new) : $pull($new);
    };
    $got = $copy(true);
    $t->check(
        "$by, a storage pool: the files of the deleted image stay there (" . $shown($new, $node) . ')',
        $entry > 0 && ['d1p1.img' => 'the files of the deleted image'] === $tree("p$node/$path")
            && 'failed: ' . $refused($path) === $shown($new, $node)
    );
    $pdo->exec('RENAME TABLE `storageNodePaths` TO `awayPaths`');
    $got = $copy(true);
    $pdo->exec('RENAME TABLE `awayPaths` TO `storageNodePaths`');
    $t->check(
        "$by, the pools cannot be read: nothing changes (" . $shown($new, $node) . ')',
        ['d1p1.img' => 'the files of the deleted image'] === $tree("p$node/$path")
            && 'failed: ' . $unread($path) === $shown($new, $node)
    );
    $got = $copy(false);
    $t->check(
        "$by: the image is on the path of the node: the copy goes on, and the pool stays as it is (" . json_encode($got) . ')',
        ['d1p1.img' => 'the new files'] === $tree("n$node/$path")
            && ['d1p1.img' => 'the files of the deleted image'] === $tree("p$node/$path")
            && 0 !== strpos($shown($new, $node), 'failed')
    );
    RecycleBin::changeObject($entry, false);
    $got = $copy(true);
    $t->check(
        "$by, a storage pool: the next pass goes on when the entry is gone (" . json_encode($got) . ')',
        ['d1p1.img' => 'the new files'] === $tree("p$node/$path")
    );
}

// The pool of the source is not there. As for each source that cannot send, a
// node does not keep an old reason. Node 3 has no pool for the copy either.
$new = $addImage('New', 'nosource', [1, 2, 3]);
$put('n1/nosource/d1p1.img', 'the new files');
foreach ([2, 3] as $node) {
    $waited($new, $node);
}
$pools = [1 => false, 3 => false];
$got = $push($new);
$pools = [];
$t->check(
    'the source has no pool: an old reason goes, and a node with no pool keeps its row (' . json_encode($got) . ')',
    [] === $got['sent'] && 2 === $got['stopped'] && 'notverified: ' === $shown($new, 2) && 'failed: an old reason' === $shown($new, 3)
        && 1 === substr_count($got['log'], 'not copying to node3: pool refused')
);

// ------------------------------------- 8: the source waited for its own copy

NckPull::$pool = '';
foreach ([1 => 'this generation', 0 => 'an older generation'] as $generation => $what) {
    $path = "source$generation";
    $entry = $delete($addImage('secret', $path, [2]));
    $new = $addImage('New', $path, [2]);
    $put("n2/$path/d1p1.img", 'the new files');
    $waited($new, 2, $generation);
    $got = $push($new, 2);
    $t->check(
        "a source that waited at $what keeps its row while the entry is there (" . $shown($new, 2) . ')',
        [] === $got['sent'] && 'failed: an old reason' === $shown($new, 2)
    );
    RecycleBin::changeObject($entry, false);
    $pools = [2 => false];
    $push($new, 2);
    $pools = [];
    $t->check("$what: it keeps its row while its own place is not known", 'failed: an old reason' === $shown($new, 2));
    $got = $push($new, 2);
    $t->check(
        "$what: the entry is gone: the row goes, a check is due, and nothing is sent before it (" . json_encode($got) . ')',
        'notverified: ' === $shown($new, 2) && ImageIntegrity::DUE === $rows->currentRow($new, 2)['requested']
            && [] === $got['sent']
    );
    $got = $push($new, 2);
    $t->check("$what: the next pass sends the copy", [4] === $got['sent'] && ['d1p1.img' => 'the new files'] === $tree("n4/$path"));
}
// The only member of its storage group has no node to send to.
$new = $addImage('New', 'alone', [3]);
$waited($new, 3);
$push($new, 3);
$t->check('a source with no node to send to loses its old reason too', 'notverified: ' === $shown($new, 3));

// The deleted image is of a group that has only a second record of node 2, so
// nothing refuses the copy to node 4. Group 2 is asked before group 1.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (9, 'group9')");
$pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
    . " VALUES (9, 'node9', 9, '1', ?, ?, '1', '10.9.0.2')"
)->execute(["$root/n2", "$root/n2"]);
foreach ([null => 'with no row', 0 => 'that waited at an older generation', 1 => 'that waited at this generation'] as $generation => $what) {
    $path = "early$generation";
    $entry = $delete($addImage('secret', $path, [9]));
    $new = $addImage('New', $path, [1, 2]);
    $put("n1/$path/d1p1.img", 'the new files');
    $put("n2/$path/d1p1.img", 'the files of the deleted image');
    $put("n4/$path/d1p1.img", 'the new files');
    if ('' !== $generation) {
        $waited($new, 2, $generation);
    }
    $sent = array_merge($push($new, 2)['sent'], $push($new)['sent'], $push($new, 2)['sent']);
    $t->check(
        "a node $what does not send the files of the deleted image to its group (" . json_encode([$sent, $shown($new, 2)]) . ')',
        [] === $sent && ['d1p1.img' => 'the new files'] === $tree("n4/$path")
            && ['d1p1.img' => 'the files of the deleted image'] === $tree("n2/$path") && 'failed: ' . $refused($path) === $shown($new, 2)
    );
    RecycleBin::changeObject($entry, false);
    $push($new, 2);
    $push($new);
    $t->check("a node $what: the entry is gone, and the node gets the new files", ['d1p1.img' => 'the new files'] === $tree("n2/$path"));
}
// A result that an administrator's request or an unread disk hides says nothing
// about the files of a sender. A new image is at generation 0, as is the last
// success of a copy that no check has read.
foreach (['pending' => ImageIntegrity::REQUESTED, 'unavailable' => 0] as $hidden => $requested) {
    foreach ([1, 0] as $generation) {
        $path = "hidden$hidden$generation";
        $entry = $delete($addImage('secret', $path, [9]));
        $new = $addImage('New', $path, [1, 2]);
        $put("n2/$path/d1p1.img", 'the files of the deleted image');
        $put("n4/$path/d1p1.img", 'the new files');
        $rows->record($new, 2, ['generation' => $generation, 'state' => $hidden, 'lastSuccessGeneration' => $generation, 'requested' => $requested]);
        $got = $push($new, 2, 'Image', false, $generation);
        $t->check(
            "a node whose row is $hidden at generation $generation does not send the files of the deleted image (" . json_encode($got['sent']) . ')',
            [] === $got['sent'] && ['d1p1.img' => 'the new files'] === $tree("n4/$path")
        );
    }
}
// Its own pool is not there, so nobody can ask for its folder.
$new = $addImage('New', 'nopool', [1, 2]);
$put('n2/nopool/d1p1.img', 'the files of the deleted image');
$pools = [2 => false];
$got = $push($new, 2);
$pools = [];
$t->check(
    'a node with no place for its own copy sends nothing, and says so (' . $got['log'] . ')',
    [] === $got['sent'] && 1 === substr_count($got['log'], "New$new: this node waits for its own copy")
);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 9');

// Node 2 has bad files, and node 4 has good ones that no check has read. The
// pass of group A must not hide the result of the check.
$problem = '{"count":1,"items":[{"path":"d1p1.img","problem":"checksum"}]}';
$entry = $delete($addImage('secret', 'badsource', [2]));
$new = $addImage('New', 'badsource', [1, 2]);
$put('n1/badsource/d1p1.img', 'the new files');
$put('n2/badsource/d1p1.img', 'the bad files');
$put('n4/badsource/d1p1.img', 'the new files');
$rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'message' => 'a check']);
$push($new);
RecycleBin::changeObject($entry, false);
$sent = array_merge($push($new, 2)['sent'], $push($new, 2)['sent']);
$t->check(
    'a source that a check found bad sends nothing after its entry is gone (' . json_encode([$sent, $shown($new, 2)]) . ')',
    [] === $sent && ['d1p1.img' => 'the new files'] === $tree('n4/badsource') && 'failed: a check' === $shown($new, 2)
);

// One cycle asks an image twice: for the groups, then for the nodes.
foreach (['its own pass' => 2, 'the pass of another group' => 1] as $what => $from) {
    $path = "cycle$from";
    $new = $addImage('New', $path, [2, 3]);
    foreach ([1, 2] as $node) {
        $put("n$node/$path/d1p1.img", 'the new files');
    }
    $put("n4/$path/d1p1.img", 'any old files');
    $waited($new, 2);
    $service = new \FOGTest\Svc();
    2 === $from ? $push($new, 2, 'Image', true) : $push($new);
    $freed = $shown($new, 2);
    $got = $push($new, 2);
    $service = null;
    $t->check(
        "$what clears the row of a source: it sends nothing in the rest of the cycle (" . json_encode([$freed, $got['sent']]) . ')',
        'notverified: ' === $freed && [] === $got['sent'] && ['d1p1.img' => 'any old files'] === $tree("n4/$path")
            && 1 === substr_count($got['log'], 'in a later pass')
    );
    $got = $push($new, 2);
    $t->check("$what: it sends in the next cycle (" . json_encode($got['sent']) . ')', [4] === $got['sent']);
}

// ----------------- 9: a snapin of another storage group on the same machine

// Node 3 is this machine by address, node 9 by name with the same snapin path,
// and node 10 by name with another one.
$put('s3/twin.exe', 'the file of the deleted snapin');
$put('s1/twin.exe', 'the new file');
$put('s3/other.exe', 'an old file');
$put('s1/other.exe', 'the new file');
$node3 = clone \FOGTest\Route::$nodes[3];
\FOGTest\Route::$nodes[3]->ip = '127.0.0.1';
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` = 3");
foreach ([9 => [7, "$root/s3/"], 10 => [8, "$root/s10"]] as $id => list($group, $snapins)) {
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES ($group, 'group$group')");
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
        . " `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`) VALUES (?, ?, ?, '1', ?, ?, ?, '1', 'localhost')"
    )->execute([$id, "node$id", $group, "$root/n$id", "$root/n$id", $snapins]);
}
$entry = $delete($addSnapin('secret', 'twin.exe', 7), 'snapin');
$new = $addSnapin('NewSnapin', 'twin.exe', 1);
$got = $push($new, 1, 'Snapin');
$t->check(
    'a snapin of another group, whose node has another name for the same machine: its file stays (' . json_encode($got['did']) . ')',
    $entry > 0 && 'the file of the deleted snapin' === $tree('s3')['twin.exe'] && 'refused' === $state($new, 3)[0]
);
$delete($addSnapin('secret', 'other.exe', 8), 'snapin');
$new = $addSnapin('NewSnapin', 'other.exe', 1);
$got = $push($new, 1, 'Snapin');
$t->check(
    'and one of a group whose node there has another snapin path stops nothing (' . json_encode($got['did']) . ')',
    in_array("delete $root/s3/other.exe", $got['did'], true) && 'refused' !== $state($new, 3)[0]
);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.3' WHERE `ngmID` = 3");
\FOGTest\Route::$nodes[3] = $node3;

// ------------------------------------------- 10: what a pass asks and writes

// The statements that this connection sent. The question counts too.
$asked = static function () use ($pdo): int {
    return (int)$pdo->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
};
$many = $pdo->prepare(
    'INSERT INTO `deletedObjects` (`doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`, `doFilePath`, `doFileGroups`)'
    . " VALUES ('image', ?, 'secret', '2000-01-01 00:00:00', '{}', ?, '[2]')"
);
for ($i = 1; $i <= 50; $i++) {
    $many->execute([50000 + $i, "many/$i"]);
}
$service = new \FOGTest\Svc();
$counts = [];
foreach (['one', 'two'] as $path) {
    $new = $addImage('New', "sync$path", [1, 2, 3]);
    foreach ([1, 2, 3] as $node) {
        $put("n$node/sync$path/d1p1.img", 'the new files');
    }
    $before = $asked();
    $got = $push($new);
    // Two statements are those of $push(), and one is the question.
    $counts[] = $asked() - $before - 3;
    $t->check("an image in sync on two nodes: nothing is sent ($path)", [] === $got['sent'] && [] === preg_grep('/^delete/', $got['did']));
}
// For each node, one asks whether both folders lead to one store (#4248).
$t->check(
    '50 entries, one image in sync on two nodes: about 22 statements, and fewer for the next image of the pass (' . json_encode($counts) . ')',
    $counts[0] <= 22 && $counts[1] < $counts[0]
);
// The entries are read by now, and one more comes directly before a delete.
$old = $addImage('secret', 'late', [2]);
$new = $addImage('New', 'late', [1, 2]);
$put('n1/late/d1p1.img', 'the new files');
$put('n2/late/d1p1.img', 'the files of the deleted image');
\FOGTest\Ftp::$onList = ['10.9.0.2', static function () use ($delete, $old) {
    $delete($old);
}];
$got = $push($new);
$t->check(
    'an entry made directly before a delete, late in the pass, stops it (' . json_encode($got['did']) . ')',
    [] === \FOGTest\Ftp::$onList && ['d1p1.img' => 'the files of the deleted image'] === $tree('n2/late')
        && 'failed: ' . $refused('late') === $shown($new, 2)
);
$service = null;
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doObjectID` > 50000');

// The same answer again writes nothing.
$pull($new);
$pdo->exec("UPDATE `imageVerifications` SET `ivLastAttempt` = '2000-01-01 00:00:00' WHERE `ivImageID` = $new");
$push($new);
$pull($new);
$times = $pdo->query("SELECT `ivNodeID`, `ivLastAttempt` FROM `imageVerifications` WHERE `ivImageID` = $new ORDER BY `ivNodeID`")
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$t->check(
    'the same reason at the same generation writes no row again (' . json_encode($times) . ')',
    [2 => '2000-01-01 00:00:00', 4 => '2000-01-01 00:00:00'] === $times && 'failed: ' . $refused('late') === $shown($new, 4)
);
$hide();
$push($new);
$back();
$t->check('another reason does (' . $shown($new, 2) . ')', 'failed: ' . $unread('late') === $shown($new, 2));

// A result that lands between the read and the write of a refusal stays.
$new = $addImage('New', 'between', [1, 2]);
foreach ([
    'Verified' => ['generation' => 1, 'state' => 'verified', 'lastSuccessGeneration' => 1, 'message' => 'a result'],
    'Failed, with a problem' => ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'message' => 'a result']
] as $what => $result) {
    foreach (['a row' => true, 'no row' => false] as $had => $row) {
        $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
        $row && $rows->record($new, 2, ['generation' => 0, 'state' => 'notverified']);
        BinReadStatement::arm($pdo, 0, static function () use ($rows, $new, $result) {
            $rows->record($new, 2, $result);
        }, 'INSERT INTO `imageVerifications`');
        $rows->markRefused($new, 2, 'deleted');
        $t->check(
            "a check ends while a refusal is stored ($what, $had before): its result stays (" . $shown($new, 2) . ')',
            BinReadStatement::disarm() && $result['state'] . ': a result' === $shown($new, 2)
        );
    }
}
// The statement has the rule of copyConfirmed(), which PHP asks before.
$wrong = [];
foreach (['notverified', 'pending', 'pulling', 'verified', 'failed', 'unavailable'] as $is) {
    foreach ([0, ImageIntegrity::REQUESTED, ImageIntegrity::DUE, ImageIntegrity::SCHEDULED] as $requested) {
        foreach ([[1, 1], [1, 0], [0, 0]] as list($generation, $success)) {
            // The row remembers the problems of a check before.
            $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
            $rows->record($new, 2, [
                'generation' => $generation, 'state' => $is, 'requested' => $requested,
                'lastSuccessGeneration' => $success, 'failures' => null, 'message' => 'before',
                'repairAt' => '2000-01-01 00:00:00', 'repairAttempts' => 2
            ]);
            $keeps = \FOG\Service\FOGService::copyConfirmed($new, 2, 1, true);
            $rows->markRefused($new, 2, 'deleted');
            $now = $rows->currentRow($new, 2);
            $attempts = 1 === $generation ? [2, '2000-01-01 00:00:00'] : [0, null];
            if ($shown($new, 2) !== ($keeps ? "$is: before" : 'failed: ' . $refused('between'))
                || (!$keeps && [1, $requested, $attempts] !== [$now['generation'], $now['requested'], [$now['repairAttempts'], $now['repairAt']]])
            ) {
                $wrong[] = [$is, $requested, $generation, $success];
            }
        }
    }
}
$t->check('a refusal is stored when the copy is not confirmed, and only then (' . json_encode($wrong) . ')', [] === $wrong);

// A check found problems, and a later state keeps them until a check passes
// (#4329). A refusal and its end must not forget them.
$wrong = [];
foreach (['notverified', 'pending', 'pulling', 'unavailable'] as $is) {
    $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'message' => 'a result']);
    $rows->record($new, 2, ['state' => $is, 'message' => 'before']);
    $rows->markRefused($new, 2, 'deleted');
    $kept = $shown($new, 2);
    $rows->clearRefused($new, 2);
    if ("$is: before" !== $kept || !$rows->sourceFailed($new, 2, 1)) {
        $wrong[] = [$is, $kept];
    }
}
$t->check('a refusal does not forget the problems of a failed check (' . json_encode($wrong) . ')', [] === $wrong);

// The reason then shows beside the result of the check (#4338).
$waits = new ImageCopyWaitManager();
/** @return string|null the reason beside the result, as the Integrity tab reads it */
$beside = static function (int $image, int $node) use ($waits): ?string {
    return $waits->forImage($image)[$node]['refusal'] ?? null;
};
$wrong = [];
foreach (['failed', 'notverified', 'pending', 'pulling', 'unavailable'] as $is) {
    foreach ([0, 1] as $success) {
        $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
        $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'lastSuccessGeneration' => $success]);
        $rows->record($new, 2, ['state' => $is, 'requested' => 'pending' === $is ? 1 : 0, 'message' => 'before']);
        $rows->markRefused($new, 2, 'deleted');
        $during = [$beside($new, 2), $shown($new, 2), $rows->sourceFailed($new, 2, 1)];
        $rows->clearRefused($new, 2);
        $after = [$beside($new, 2), $shown($new, 2), $rows->sourceFailed($new, 2, 1)];
        if ([$refused('between'), "$is: before", true] !== $during || [null, "$is: before", true] !== $after) {
            $wrong[] = [$is, $success, $during, $after];
        }
    }
}
$t->check('the reason shows beside the problems of a check, and goes when the refusal ends (' . json_encode($wrong) . ')', [] === $wrong);
// A check that passes, and a new capture, hide it before the next pass.
$wrong = [];
foreach ([
    'a check passed' => ["UPDATE `imageVerifications` SET `ivState` = 'verified', `ivFailures` = NULL WHERE `ivImageID` = $new", false],
    'a new capture' => ["UPDATE `images` SET `imageGeneration` = 2 WHERE `imageID` = $new", true]
] as $what => list($sql, $isStored)) {
    $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
    $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'lastSuccessGeneration' => 1]);
    $rows->markRefused($new, 2, 'deleted');
    $had = $beside($new, 2);
    $pdo->exec($sql);
    $hidden = $beside($new, 2);
    $rows->markRefused($new, 2, 'deleted');
    if (null === $had || null !== $hidden || null !== $beside($new, 2) || $isStored !== $rows->isRefused($new, 2)) {
        $wrong[] = [$what, $had, $hidden, $beside($new, 2), $shown($new, 2)];
    }
}
$rows->clearRefused($new, 2);
$t->check(
    'a confirmed copy and the copy of a new generation do not show the old reason (' . json_encode($wrong) . ')',
    [] === $wrong && !$waits->hasRefusal($new, 2) && !$rows->isRefused($new, 2)
);
$pdo->exec("UPDATE `images` SET `imageGeneration` = 1 WHERE `imageID` = $new");
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
$rows->markRefused($new, 2, 'deleted');
$t->check('a copy with no problems has the reason in its own row only', $rows->isRefused($new, 2) && !$waits->hasRefusal($new, 2));

// A refusal that stops a running repair gives its attempt back (#4446).
$reached = new \ReflectionMethod(\FOG\Service\FOGService::class, '_repairCapReached');
$reached->setAccessible(true);
$obj = new \FOG\Items\Image($new);
// The copies that _repairCapReached() of the real class knows.
$copies = new \ReflectionProperty(\FOG\Service\FOGService::class, 'imageCopies');
$copies->setAccessible(true);
$wipe = static function () use ($pdo, &$new, $copies): void {
    $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
    $pdo->exec("DELETE FROM `imageCopyWaits` WHERE `icwImageID` = $new");
    $copies->setValue(null, []);
};
/** What a full pass writes after the window. */
$failedCheck = static function () use ($rows, &$new, $problem): void {
    $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'repairAt' => null]);
};
// Three attempts on a copy that was Verified, the third still running.
$repairing = static function () use ($wipe, $rows, &$new): void {
    $wipe();
    $rows->record($new, 2, ['generation' => 1, 'state' => 'verified', 'lastSuccess' => '2026-01-01 00:00:00', 'lastSuccessGeneration' => 1]);
    for ($i = 0; $i < 3; $i++) {
        $rows->markRepairing($new, 2, 1);
    }
};
/** [attempts, is there a repair time] */
$count = static function () use ($rows, &$new): array {
    $row = $rows->currentRow($new, 2);
    return [$row['repairAttempts'], null !== $row['repairAt']];
};
$repairing();
$rows->markRefused($new, 2, 'deleted', false);
$t->check(
    'a refusal that stops a repair gives the attempt back, and the window stays (' . json_encode($count()) . ')',
    [2, true] === $count() && $rows->isRefused($new, 2) && $rows->repairWindowOpen($new, 2, 3600)
);
// A node op that is sent again, and a transfer that did not stop.
$rows->markRefused($new, 2, 'deleted', false);
$rows->markRefused($new, 2, 'live', false);
$t->check('once only for one mark, however often it is said (' . json_encode($count()) . ')', [2, true] === $count());
// A pass that read the copy before the mark, and ends now.
$late = static function () use ($rows, &$new): void {
    $rows->record($new, 2, [
        'generation' => 1, 'state' => 'verified', 'lastSuccessGeneration' => 1,
        'repairAt' => null, 'repairAttempts' => 0
    ], '2000-01-01 00:00:00');
};
$during = $shown($new, 2);
$late();
$refusedStill = $during === $shown($new, 2) && $rows->isRefused($new, 2);
$rows->clearRefused($new, 2);
$lifted = $shown($new, 2);
$late();
$t->check(
    'a pass from before the mark writes no Verified, in the refusal or after it (' . $shown($new, 2) . ')',
    $refusedStill && $lifted === $shown($new, 2) && 0 === strpos($lifted, 'notverified') && [2, true] === $count()
);
// One more copy after the lift, then the limit holds again.
$kind = $rows->markRepairing($new, 2, 1, true, false);
$copies->setValue(null, ["$new|2" => 1]);
$t->check(
    'inside the window, the copy after the lift counts, and the limit is reached (' . json_encode($count()) . ')',
    true === $kind && [3, true] === $count() && true === $reached->invoke(null, $obj, 2)
);
// A full pass of Image Verify after the window, during a long refusal.
$repairing();
$rows->markRefused($new, 2, 'deleted', false);
$failedCheck();
$rows->markRefused($new, 2, 'deleted', false);
$rows->clearRefused($new, 2);
$t->check('after a failed check and the lift, the limit is not reached', false === $reached->invoke(null, $obj, 2));
$kind = $rows->markRepairing($new, 2, 1, true, false);
$t->check('the next mark counts that attempt again, with a new window (' . json_encode($count()) . ')', true === $kind && [3, true] === $count());
// (i) No check ran: Not Verified, with a success at this generation.
$repairing();
$rows->markRefused($new, 2, 'deleted', false);
$rows->clearRefused($new, 2);
$state = $rows->currentRow($new, 2)['state'];
$kind = $rows->markRepairing($new, 2, 1, true, false);
$t->check('Not Verified after the lift: the mark counts (' . json_encode($count()) . ')', 'notverified' === $state && true === $kind && [3, true] === $count());
// A repair of a copy with known problems: only the reason is stored.
$repairing();
$pdo->exec("UPDATE `imageVerifications` SET `ivFailures` = '$problem' WHERE `ivImageID` = $new");
$rows->markRefused($new, 2, 'deleted', false);
$rows->markRefused($new, 2, 'deleted', false);
$t->check(
    'a repair of a copy with problems gives it back once too, as Failed (' . json_encode($count()) . ')',
    [2, true] === $count() && 'failed' === $rows->currentRow($new, 2)['state']
        && $waits->hasRefusal($new, 2) && !$rows->isRefused($new, 2)
);
$rows->clearRefused($new, 2);
$kind = $rows->markRepairing($new, 2, 1, true, false);
$t->check('and its next mark counts (' . json_encode($count()) . ')', true === $kind && [3, true] === $count());
// A running repair copy can read as confirmed: Unavailable, or a check that
// was asked for. It is half copied, so the refusal is stored.
foreach (['unavailable' => 0, 'pending' => ImageIntegrity::REQUESTED] as $is => $requested) {
    $repairing();
    $pdo->exec("UPDATE `imageVerifications` SET `ivState` = '$is', `ivRequested` = $requested WHERE `ivImageID` = $new");
    $confirmed = \FOG\Service\FOGService::copyConfirmed($new, 2, 1, true);
    $rows->markRefused($new, 2, 'deleted', false);
    $t->check(
        "a copy that read as confirmed is refused when FOG stops it, $is (" . $shown($new, 2) . ')',
        $confirmed && [2, true] === $count() && $rows->isRefused($new, 2)
    );
}
$repairing();
$rows->markRefused($new, 2, 'deleted');
$copies->setValue(null, ["$new|2" => 1]);
$rows->clearRefused($new, 2);
$t->check('a copy that ended by itself keeps its count', [3, true] === $count() && true === $reached->invoke(null, $obj, 2));
// A distribution has no attempt to give back.
$wipe();
$rows->markRepairing($new, 2, 1);
$rows->markRefused($new, 2, 'deleted', false);
$t->check('a first copy stays at 0 (' . json_encode($count()) . ')', [0, true] === $count());
// A new capture: the count starts over anyway, and nothing goes below 0.
$repairing();
$pdo->exec("UPDATE `images` SET `imageGeneration` = 2 WHERE `imageID` = $new");
$rows->markRefused($new, 2, 'deleted', false);
$t->check('after a new capture, the count starts at 0 (' . json_encode($count()) . ')', [0, false] === $count());
$repairing();
$rows->markRefused($new, 2, 'deleted', false);
$pdo->exec("UPDATE `images` SET `imageGeneration` = 2 WHERE `imageID` = $new");
$rows->clearRefused($new, 2);
$kind = $rows->markRepairing($new, 2, 2, true, false);
$t->check('a new capture during the refusal: the next mark is its first copy', false === $kind && [0, true] === $count());
$pdo->exec("UPDATE `images` SET `imageGeneration` = 1 WHERE `imageID` = $new");
// (ii) and (iii) A copy that never verified at this generation. Each mark after
// a failed check is an attempt.
foreach (['known problems' => true, 'no check since' => false] as $what => $hasProblems) {
    $wipe();
    $failedCheck();
    $rows->markRepairing($new, 2, 1);
    $failedCheck();
    $rows->markRepairing($new, 2, 1);
    $failedCheck();
    $rows->markRepairing($new, 2, 1);
    if (!$hasProblems) {
        $pdo->exec("UPDATE `imageVerifications` SET `ivFailures` = NULL WHERE `ivImageID` = $new");
    }
    $rows->markRefused($new, 2, 'deleted', false);
    $rows->clearRefused($new, 2);
    $first = $rows->markRepairing($new, 2, 1, true, false);
    $after = $count();
    $window = $rows->currentRow($new, 2)['repairAt'];
    if ($hasProblems) {
        // The row is Failed, so the mark after the lift counts at once.
        $t->check(
            "never verified, $what: the mark after the lift counts (" . json_encode($after) . ')',
            true === $first && [3, true] === $after
        );
    } else {
        // The copy ends by itself and the next pass marks it again, before a
        // check.
        $again = $rows->markRepairing($new, 2, 1);
        $t->check(
            "never verified, $what: one mark is free, and the window stays (" . json_encode($after) . ')',
            false === $first && false === $again && [2, true] === $after && $window === $rows->currentRow($new, 2)['repairAt']
        );
        $failedCheck();
        $rows->markRepairing($new, 2, 1);
    }
    $copies->setValue(null, ["$new|2" => 1]);
    $t->check(
        "never verified, $what: the limit is reached (" . json_encode($count()) . ')',
        [3, true] === $count() && true === $reached->invoke(null, $obj, 2)
    );
}
$wipe();

// The replicator says whether it stops a running copy. $transfers is what it
// holds, and the stopTransfers() of the harness leaves it there, as a transfer
// that did not stop.
$old = $addImage('secret', 'giveback', [2]);
$put('n2/giveback/d1p1.img', 'the files of the deleted image');
$delete($old);
$new = $addImage('New', 'giveback', [1, 2]);
$put('n1/giveback/d1p1.img', 'the new files');
$key = 'Image:New';
/** @var array<string, array{0: int|string|null, 1: int|null, 2: array}> $cases the copy held, its exit, [attempts, window] */
$cases = [
    'it has no transfer (the target itself, or after a restart)' => [null, null, [3, true]],
    'the copy still runs' => ['running', null, [2, true]],
    'the copy ended after the last look' => ['running', 1, [3, true]],
    'it saw the copy end' => [0, null, [3, true]]
];
foreach ($cases as $what => list($copy, $exit, $want)) {
    $repairing();
    \FOGTest\Svc::$exits = null === $exit ? [] : ['stub' => $exit];
    $transfers = 'running' === $copy ? ['node' => [$key => [0 => 'stub']]] : [];
    if (null !== $copy) {
        \FOGTest\Svc::$imageCopies = ["$new|2" => 'running' === $copy ? ['node', $key, 0] : $copy];
    }
    $got = $push($new);
    $push($new);
    $t->check(
        "a pass that refuses, when $what (" . json_encode($count()) . ')',
        $want === $count() && [] === $got['sent'] && $rows->isRefused($new, 2)
    );
}
foreach (['still runs' => [null, [2, true], true], 'has ended' => [1, [3, true], false]] as $what => list($exit, $want, $stored)) {
    $repairing();
    $pdo->exec("UPDATE `imageVerifications` SET `ivState` = 'unavailable', `ivRequested` = 0 WHERE `ivImageID` = $new");
    \FOGTest\Svc::$exits = null === $exit ? [] : ['stub' => $exit];
    $transfers = ['node' => [$key => [0 => 'stub']]];
    \FOGTest\Svc::$imageCopies = ["$new|2" => ['node', $key, 0]];
    $push($new);
    $t->check(
        "a pass on a copy that reads as confirmed and $what (" . json_encode($count()) . ')',
        $want === $count() && $stored === $rows->isRefused($new, 2)
    );
}
// The target is the master of its own group, and its pass comes first (#4459).
// It has no transfer, so it leaves the open repair to the server that sends.
$repairSetting = \FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] ?? '0';
\FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] = '1';
foreach (['still runs' => ['running', [2, true]], 'is not there any more' => [null, [3, true]]] as $what => list($copy, $want)) {
    $repairing();
    \FOGTest\Svc::$imageCopies = \FOGTest\Svc::$exits = $transfers = [];
    $got = $push($new, 2);
    $row = $rows->currentRow($new, 2);
    $t->check(
        'the pass of the target itself comes first: the repair stays open, and nothing goes on from there (' . json_encode($row) . ')',
        [3, true] === $count() && 'pending' === $row['state'] && [] === $got['sent']
            && false !== strpos($got['log'], 'this node waits for its own copy')
            && false === strpos($got['log'], 'Could not record')
    );
    if (null !== $copy) {
        $transfers = ['node' => [$key => [0 => 'stub']]];
        \FOGTest\Svc::$imageCopies = ["$new|2" => ['node', $key, 0]];
    }
    $push($new);
    $after = $count();
    $push($new, 2);
    $push($new);
    $t->check(
        "then the pass of the sender, whose copy $what, ends it once (" . json_encode([$after, $count()]) . ')',
        [$want, $want] === [$after, $count()] && $rows->isRefused($new, 2)
    );
}
// With automatic repair off, no attempt counts: the target says it at once, so
// that its half copied files go nowhere when the refusal ends.
\FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] = '0';
$repairing();
\FOGTest\Svc::$imageCopies = $transfers = [];
$push($new, 2);
$t->check('with automatic repair off, the target shows the reason itself', $rows->isRefused($new, 2));
\FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] = '1';
// With no open repair the target still shows the reason at once.
$wipe();
\FOGTest\Svc::$imageCopies = $transfers = [];
$push($new, 2);
$t->check('with no open repair, the target shows the reason itself', $rows->isRefused($new, 2));
\FOGTest\Svc::$settings['IMAGEVERIFYREPAIR'] = $repairSetting;
\FOGTest\Svc::$imageCopies = \FOGTest\Svc::$exits = $transfers = [];

// The same in whole passes, by both ways. The copy was Verified once at this
// generation, so with Pending and Unavailable it reads as confirmed.
foreach (['failed' => 0, 'pending' => ImageIntegrity::REQUESTED, 'unavailable' => 0] as $is => $requested) {
    $old = $addImage('secret', "beside$is", [2]);
    $other = $addImage('New', "beside$is", [1, 2]);
    foreach ([1 => 'the new files', 2 => 'the files of the deleted image', 4 => 'the files of the deleted image'] as $node => $text) {
        $put("n$node/beside$is/d1p1.img", $text);
    }
    foreach ([2, 4] as $node) {
        $rows->record($other, $node, ['generation' => 1, 'state' => 'failed', 'failures' => $problem, 'lastSuccessGeneration' => 1]);
        $rows->record($other, $node, ['state' => $is, 'requested' => $requested]);
    }
    $entry = $delete($old);
    $push($other);
    $pull($other);
    $t->check(
        "a pass by FTP and one by HTTPS show the reason beside the problems, $is",
        [$refused("beside$is"), $refused("beside$is")] === [$beside($other, 2), $beside($other, 4)]
            && ["$is: ", "$is: "] === [$shown($other, 2), $shown($other, 4)]
            && $rows->sourceFailed($other, 2, 1) && $rows->sourceFailed($other, 4, 1)
    );
    RecycleBin::changeObject($entry, false);
    $push($other);
    $pull($other);
    $t->check(
        "the next passes take it back when the entry is gone, $is (" . $shown($other, 2) . ')',
        !$waits->hasRefusal($other, 2) && !$waits->hasRefusal($other, 4) && $rows->sourceFailed($other, 2, 1)
    );
}
// Nothing copies to a source, so it takes back its own old reason.
$rows->record($other, 1, ['generation' => 1, 'state' => 'failed', 'failures' => $problem]);
$rows->markRefused($other, 1, 'deleted');
$had = $waits->hasRefusal($other, 1);
$push($other);
$t->check('a node that is the source now does not keep the reason', $had && !$waits->hasRefusal($other, 1) && $rows->sourceFailed($other, 1, 1));
$alone = $addImage('Alone', 'alone', [1]);
$put('n1/alone/d1p1.img', 'the files');
$rows->record($alone, 1, ['generation' => 1, 'state' => 'failed', 'failures' => $problem]);
$rows->markRefused($alone, 1, 'deleted');
$had = $waits->hasRefusal($alone, 1);
$log = $push($alone)['log'];
$t->check(
    'nor does the last node that has the image',
    $had && !$waits->hasRefusal($alone, 1) && false !== strpos($log, 'There are no members to sync to')
);
// The text names the folder, so a new path takes the reason away. A wait stays.
$rows->markRefused($alone, 1, 'deleted');
$waits->store($alone, 2, 'silent');
$image = new \FOG\Items\Image($alone);
$image->set('description', 'x')->save();
$had = $waits->hasRefusal($alone, 1);
$image = new \FOG\Items\Image($alone);
$saved = $image->set('path', 'alonenew')->save();
$t->check(
    'a new path of the image removes the reason, and only that',
    $had && $saved && !$waits->hasRefusal($alone, 1) && isset($waits->forImage($alone)[2]) && $rows->sourceFailed($alone, 1, 1)
);

// A pull that stops after that check keeps its problems too. With none, or at
// a new generation, the refusal is stored.
$wrong = [];
foreach (['same' => [1, $problem], 'none' => [1, null], 'old' => [0, $problem]] as $what => list($generation, $failures)) {
    foreach ([null, '2100-01-01 00:00:00'] as $unless) {
        $pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
        $rows->record($new, 2, ['generation' => $generation, 'state' => 'failed', 'failures' => $failures, 'message' => 'a result']);
        $rows->record($new, 2, ['generation' => 1, 'state' => 'failed', 'failures' => null, 'message' => 'stopped'], $unless);
        $blocked = $rows->sourceFailed($new, 2, 1);
        $rows->markRefused($new, 2, 'deleted');
        $refusal = $rows->isRefused($new, 2);
        $rows->clearRefused($new, 2);
        if (!$blocked || ('same' === $what) === $refusal || ('same' === $what) !== $rows->sourceFailed($new, 2, 1)) {
            $wrong[] = [$what, $unless, $blocked, $refusal];
        }
    }
}
$t->check('a pull that stops does not forget the problems of a check (' . json_encode($wrong) . ')', [] === $wrong);
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
// No check found anything wrong with a refused copy. A request for a check
// takes the refusal away, and leaves its mark in the row.
$pdo->exec("DELETE FROM `imageVerifications` WHERE `ivImageID` = $new");
$rows->markRefused($new, 2, 'deleted');
$blocked = $rows->sourceFailed($new, 2, 1);
ImageIntegrity::request($new);
$t->check(
    'a refusal blocks the copy as a source, and a request for a check ends that (' . $shown($new, 2) . ')',
    $blocked && 0 === strpos($shown($new, 2), 'pending') && !$rows->sourceFailed($new, 2, 1)
);

// ------------------------------------------------- 11: the guards of the copy

// The row of the image is right, but node 4 lost a file since then.
$old = $addImage('secret', 'gate', [2]);
$new = $addImage('New', 'gate', [1, 2]);
$put('n1/gate/d1p1.img', 'the new files');
$put('n4/gate/d1p1.img', 'the files of the deleted image');
$rows->record($new, 4, ['generation' => 1, 'state' => 'verified', 'lastSuccessGeneration' => 1]);
$onRequest = static function () use ($delete, $old) {
    $delete($old);
};
$pull($new);
$t->check(
    'HTTPS: the last check comes before the row says that the files move (' . $shown($new, 4) . ')',
    'verified: ' === $shown($new, 4) && ['d1p1.img' => 'the files of the deleted image'] === $tree('n4/gate')
);

$old = $addImage('secret', 'nochange', [2]);
$new = $addImage('New', 'nochange', [1, 2]);
$put('n1/nochange/d1p1.img', 'the new files');
$put('n4/nochange/d1p1.img', 'the new files');
$onRequest = static function () use ($delete, $old) {
    $delete($old);
};
$got = $pull($new);
$t->check(
    'HTTPS: a pull that changes no file does not wait for an entry that came during it (' . json_encode($got) . ')',
    'verified: ' === $shown($new, 4)
);
$new = $addImage('New', 'nochange', [1, 2]);
NckPull::$answers = [true, false];
$got = $pull($new);
$t->check(
    'HTTPS: an image that is not eligible any more records no refusal (' . $shown($new, 4) . ')',
    NckPull::answered() && '' === $shown($new, 4) && 0 === $got['requests'] && false === strpos($got['log'], 'Recently Deleted')
);

$new = $addImage('New', 'nochange', [1, 2, 3]);
$waited($new, 3);
\FOGTest\ImageVerificationManager::$real = new class($rows) {
    /** @var ImageVerificationManager */
    private $rows;
    public function __construct(ImageVerificationManager $rows)
    {
        $this->rows = $rows;
    }
    /** @return mixed */
    public function __call(string $name, array $arguments)
    {
        if (in_array($name, ['markRefused', 'clearRefused'], true)) {
            throw new \RuntimeException('no write');
        }
        return $this->rows->$name(...$arguments);
    }
};
try {
    $got = $push($new);
} catch (\Throwable $e) {
    $got = ['sent' => [$e->getMessage()], 'log' => ''];
}
\FOGTest\ImageVerificationManager::$real = $rows;
$t->check(
    'FTP: a reason that cannot be stored or taken back is logged, and the pass goes on (' . json_encode($got['sent']) . ')',
    [3] === $got['sent'] && 1 === substr_count($got['log'], 'Could not record the sync state of node 2: no write')
        && 1 === substr_count($got['log'], 'Could not record the sync state of node 3: no write')
);

// An image that comes back between two reads counts where its files are: on
// another disk it stops nothing, and on the pool of the copy it does.
$entry = $delete($addImage('secret', 'elsewhere', [3]));
$new = $addImage('New', 'elsewhere', [1, 2]);
$put('n1/elsewhere/d1p1.img', 'the new files');
$comesBack = static function (int $entry) use ($pdo): void {
    BinReadStatement::arm($pdo, 0, static function () use ($entry) {
        RecycleBin::changeObject($entry, true);
    });
};
$comesBack($entry);
$pull($new);
$t->check(
    'an image that comes back on the disk of another node stops nothing (' . $shown($new, 4) . ')',
    BinReadStatement::disarm() && 'verified: ' === $shown($new, 4)
);
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = 1 WHERE `snpNodeID` = 6');
$entry = $delete($addImage('secret', 'poolback', [5]));
$new = $addImage('New', 'poolback', [1, 2]);
$put('n1/poolback/d1p1.img', 'the new files');
$put('p2/poolback/d1p1.img', 'the files of the deleted image');
$pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ($new, 2, 2)");
$pools = [2 => ['path' => "$root/p2", 'ftppath' => "$root/p2", 'managed' => true]];
$comesBack($entry);
$push($new);
$pools = [];
$t->check(
    'an image that comes back on the pool of the copy stops it (' . $shown($new, 2) . ')',
    BinReadStatement::disarm() && ['d1p1.img' => 'the files of the deleted image'] === $tree('p2/poolback')
        && 0 === strpos($shown($new, 2), 'failed: Another image now has its files in the folder poolback.')
);

// Nobody can know where the files of a damaged entry are. It must not stop
// every copy on the server.
$pdo->exec(
    'INSERT INTO `deletedObjects` (`doType`, `doObjectID`, `doName`, `doDeletedAt`, `doSnapshot`)'
    . " VALUES ('image', 60001, 'secret', '2000-01-01 00:00:00', 'cut short'), ('snapin', 60002, 'secret', '2000-01-01 00:00:00', 'cut short')"
);
$new = $addImage('New', 'damaged', [1, 2, 3]);
foreach ([1 => 'the new files', 2 => 'any old files', 4 => 'any old files'] as $node => $text) {
    $put("n$node/damaged/d1p1.img", $text);
}
$got = $push($new);
$pull($new);
$t->check(
    'a damaged entry of an image stops no copy (' . json_encode($got['sent']) . $shown($new, 4) . ')',
    [2, 3] === $got['sent'] && 'verified: ' === $shown($new, 4)
);
$new = $addSnapin('NewSnapin', 'damaged.exe', 1);
$put('s1/damaged.exe', 'the new file');
$put('s2/damaged.exe', 'any old file');
$got = $push($new, 1, 'Snapin');
$t->check('nor one of a snapin (' . json_encode($got['sent']) . ')', [2, 3] === $got['sent'] && 'the new file' === $tree('s2')['damaged.exe']);

// What a pass has read is not for the next one.
$daemon = (new \ReflectionClass(\FOG\Service\SyncReplicator::class))->newInstanceWithoutConstructor();
$pushCycle = static function () use ($daemon) {
    $cycle = new \ReflectionMethod(\FOG\Service\FOGReplicator::class, '_pushCycle');
    $cycle->setAccessible(true);
    $cycle->invoke($daemon, []);
};
foreach ([
    'push' => [\FOG\Service\FOGService::class, 'binNeeds', $daemon, $pushCycle],
    'next push' => [\FOG\Service\FOGService::class, 'freedCopies', $daemon, $pushCycle],
    'pull' => [ImagePull::class, '_binNeeds', $puller = new NckPull($account, '/usr/bin/setpriv', [], 'not used', static function () {
    }), static function () use ($puller) {
        $puller->run([]);
    }],
] as $what => list($class, $name, $object, $run)) {
    $keeps = new \ReflectionProperty($class, $name);
    $keeps->setAccessible(true);
    $keeps->setValue($object, ['image' => ['old' => []]]);
    ob_start();
    $run();
    ob_end_clean();
    $t->check("a $what pass starts with an empty $name", [] === $keeps->getValue($object));
}

$stored = implode("\n", $pdo->query('SELECT `ivMessage` FROM `imageVerifications`')->fetchAll(\PDO::FETCH_COLUMN));
foreach (\FOGTest\SyncStateManager::$rows as $row) {
    $stored .= "\n" . $row[1];
}
$t->check('no stored text and no log line names an item in Recently Deleted', false === strpos($stored . $texts, 'secret'));

$t->finish();
