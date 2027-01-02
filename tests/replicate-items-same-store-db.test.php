<?php
/**
 * The replicator leaves an image alone on a node that shows the files of the
 * sender (#4248, ADR 0076).
 *
 * THE RISK. Two nodes mount one NAS. The compare reads the same files twice, and
 * a stale hash of the target makes it delete a file that is also the source. The
 * other risk is the skip itself: when the two folders are not one folder, the
 * target keeps old files. So each refusal of today still comes first, and without
 * a live proof the pass does what it did before.
 *
 * The real replicateItems() runs, lifted by tests/lib/replicate-items-harness.php,
 * with the real StoreProof and StorePlaces on a real database and real folders.
 * The FTP session shows folders of this machine. $mounts gives the target another
 * folder than this machine has at the same path, as a mount on it does. lftp does
 * not run: its commands are counted.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/replicate-items-same-store-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP replicate items same store DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Base\FOGBase;
use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Service\NodeWrites;
use FOG\Util\StoreId;
use FOG\Util\StorePlaces;
use FOG\Util\StoreProof;
use FOGTest\Ftp;
use FOGTest\Image;
use FOGTest\ImageCopyWaitManager;
use FOGTest\ImageIntegrity;
use FOGTest\ImageSource;
use FOGTest\ImageVerificationManager;
use FOGTest\Svc;

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/replicate-items-harness.php';

$pdo = efdBoot('same-store');
$pdo->exec("SET SESSION sql_mode = ''");
$t = new FogChecks();
NodeWrites::useForTest(null, false);
StoreId::$waitMicroseconds = 20000;

ReplicateItemsHarness::load(
    <<<'PHP'
    /** @var string[] the deleted files */
    public static $deleted = [];
    /** @var string[] the folders that a compare listed */
    public static $listed = [];
    /** @var array<string, string> a path of the target => the folder that is there */
    public static $mounts = [];
    /** @var bool whether exists() throws for the folder of an image */
    public static $broken = false;
    public $_link;
    private static function _real($path) {
        $path = preg_replace('#^/+#', '/', $path);
        foreach (self::$mounts as $at => $real) {
            if (0 === strpos("$path/", "$at/")) { return $real . substr($path, strlen($at)); }
        }
        return $path;
    }
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { $p = self::_real($p); return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { $p = self::_real($p); return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { self::$deleted[] = $p; unlink(self::_real($p)); clearstatcache(); }
    public function rawlist($arg) {
        $all = 0 === strpos($arg, '-a ');
        $all || self::$listed[] = $arg;
        if ($all && self::$broken && '/win11' === substr($arg, -6)) { throw new \RuntimeException('the session is closed'); }
        $dir = self::_real($all ? substr($arg, 3) : $arg);
        $lines = [];
        foreach (@scandir($dir) ?: [] as $name) {
            if (!$all && 0 === strpos($name, '.')) { continue; }
            $lines[] = sprintf(
                '%s    1 1000     1000     %8d Dec 23 09:44 %s',
                is_dir("$dir/$name") ? 'drwxr-xr-x' : '-rw-r--r--',
                filesize("$dir/$name"),
                $name
            );
        }
        return $lines;
    }
PHP
    ,
    true
);

$root = (string)tempnam(sys_get_temp_dir(), 'fog-same-');
unlink($root);
mkdir($root);
$creator = getmypid();
register_shutdown_function(static function () use ($root, $creator): void {
    if (getmypid() === $creator) {
        exec('chmod -R u+rwX ' . escapeshellarg($root) . '; rm -rf ' . escapeshellarg($root));
    }
});
$faults = FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faults, 0700, true);
$faults .= '/faults-service.log';
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`)'
    . " VALUES (1, 'node1', 1, '10.9.0.1'), (2, 'node2', 1, '10.9.0.2'), (3, 'node3', 1, '10.9.0.3')"
);
$pdo->exec(
    "INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (1, '', REPEAT('a', 32), NOW()),"
    . " (2, '', REPEAT('b', 32), NOW())"
);
/** Attaches the folders n1 to n3 of the nodes: node => store or null. */
$attach = static function (array $stores) use ($pdo, $root): void {
    $pdo->exec('DELETE FROM `imageStorePlaces`');
    foreach ($stores as $node => $store) {
        StorePlaces::store($node, "$root/n$node", str_repeat('a', 32));
        $pdo->prepare('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = ? WHERE `ispNodeID` = ?')->execute([$store, $node]);
    }
};
// The setpriv of the test: it opens the folder of the image, as the storage
// account of a NAS with root_squash can write there.
file_put_contents("$root/setpriv", "#!/bin/sh\nwhile [ \"\$1\" != -- ]; do shift; done\nshift\nchmod 0700 '$root/n1/win11'\n\"\$@\"\nchmod 0500 '$root/n1/win11'\n");
chmod("$root/setpriv", 0755);

const FILES = ['d1.img' => 'aaaa', 'sub/d2.img' => 'bbbb'];
/** Writes files with one time below a folder. */
$put = static function (string $folder, array $files): void {
    is_dir($folder) || mkdir($folder, 0777, true);
    foreach ($files as $name => $text) {
        is_dir(dirname("$folder/$name")) || mkdir(dirname("$folder/$name"), 0777, true);
        file_put_contents("$folder/$name", $text);
        touch("$folder/$name", 1700000000);
    }
};
/** Gives node 2 a cached hash for each file of an image. */
$hashes = static function (array $files, string $image = 'win11') use ($root): void {
    foreach ($files as $name => $text) {
        FileHashFakes::$rows[FileHashFakes::key(2, "$root/n2/$image/$name")] = [
            'size' => strlen($text), 'mtime' => 1700000000, 'sha256' => hash('sha256', $text)
        ];
    }
};
/**
 * Node 1 has the image win11. Node 2 has the same folder (true), or its own one
 * with these files. Both are attached to one store, and nothing refuses.
 */
$reset = static function ($there = true) use ($root, $put, $hashes, $attach, $faults): void {
    exec('chmod -R u+rwX ' . escapeshellarg($root) . '; rm -rf ' . escapeshellarg("$root/n1") . ' ' . escapeshellarg("$root/n2") . ' ' . escapeshellarg("$root/own"));
    // PHP 7.4 does not see that a command removed a folder that is_dir() saw.
    clearstatcache(true);
    $put("$root/n1/win11", FILES);
    FileHashFakes::$rows = [];
    if (true === $there) {
        symlink("$root/n1", "$root/n2");
    } else {
        $put("$root/n2/win11", $there);
    }
    $hashes(true === $there ? FILES : $there);
    clearstatcache(true);
    $attach([1 => 1, 2 => 1]);
    Ftp::$mounts = [];
    Ftp::$broken = false;
    Image::$paths = [];
    Image::$refusal = null;
    ImageSource::$pending = ImageSource::$source = ImageSource::$queue = ImageSource::$handBacks = [];
    ImageVerificationManager::$rows = ImageVerificationManager::$attempts = [];
    \FOGTest\DeployPolicy::$verified = ImageIntegrity::$deploying = [];
    Svc::$settings = [];
    Svc::$isNode = false;
    Svc::$setpriv = '/usr/bin/setpriv';
    Svc::$replicaPools = [];
    file_put_contents($faults, '');
    FogTestHarness::setStatic(StoreProof::class, '_logged', []);
};
/** A row of a node. */
$node = static function (int $id, bool $isMaster, int $group) use ($root): object {
    return (object)[
        'id' => $id, 'name' => "node$id", 'ip' => "10.9.0.$id", 'online' => true, 'isMaster' => $isMaster,
        'storagegroupID' => $group, 'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
        'ftppath' => "$root/n$id", 'snapinpath' => "$root/n$id/win11"
    ];
};
/**
 * One pass of node 1 for an item.
 *
 * @param array $with 'master' => a pass between groups, 'nodes' => the rows,
 *                    'pull' => node IDs, 'item' => [kind, fields],
 *                    'svc' => a function that gets the service first
 *
 * @return array deleted, started, listed, waits, log (one text), asked (whether
 *               something was written into the folder of the image here), copies
 */
$pass = static function (array $with = []) use ($root, $node): array {
    \FOGTest\Route::$nodes = [];
    foreach ($with['nodes'] ?? [$node(1, true, 1), $node(2, (bool)($with['master'] ?? false), empty($with['master']) ? 1 : 2)] as $row) {
        \FOGTest\Route::$nodes[$row->id] = $row;
    }
    list($kind, $fields) = $with['item'] ?? ['Image', []];
    Svc::$FOGFTP = new Ftp();
    Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    Svc::$out = Ftp::$deleted = Ftp::$listed = [];
    ImageCopyWaitManager::$calls = \FOGTest\SyncStateManager::$calls = [];
    Svc::$syncCalls = 0;
    $svc = new Svc();
    isset($with['svc']) && $with['svc']($svc);
    touch("$root/n1/win11", 1700000000);
    clearstatcache();
    $svc->replicateItems(1, 1, new \FOGTest\Item($kind, $fields + [
        'id' => 10, 'name' => 'win11', 'path' => 'win11', 'generation' => 3, 'storagegroups' => [1, 2]
    ]), !empty($with['master']), true, $with['pull'] ?? []);
    clearstatcache();
    $copies = new \ReflectionProperty(Svc::class, '_masterCopies');
    PHP_VERSION_ID < 80100 && $copies->setAccessible(true);
    return [
        'deleted' => Ftp::$deleted, 'started' => count($svc->started), 'listed' => Ftp::$listed, 'waits' => ImageCopyWaitManager::$calls,
        'log' => implode("\n", Svc::$out), 'asked' => 1700000000 !== filemtime("$root/n1/win11"),
        'copies' => $copies->getValue($svc)["$kind:win11"]['copies'] ?? null
    ];
};
const SKIPPED = ' | win11: node2 uses the same image store as this node, so nothing is copied';
/** Whether a pass left the target alone because it has the same folder. */
$isSkipped = static function (array $got): bool {
    return [] === $got['deleted'] && 0 === $got['started'] && [] === $got['listed'] && $got['asked']
        && 1 === substr_count($got['log'], SKIPPED);
};
/** Whether no probe file is left, and the image has its files. */
$isWhole = static function () use ($root): bool {
    $found = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/n1", \FilesystemIterator::SKIP_DOTS)) as $file) {
        $found[substr($file->getPathname(), strlen("$root/n1/win11/"))] = file_get_contents($file->getPathname());
    }
    ksort($found);
    return FILES === $found && [] === glob("$root/{n2,own}{,/*}/.fogstore-*", GLOB_BRACE);
};
/** How many lines of the fault log have a text. */
$logged = static function (string $text) use ($faults): int {
    return substr_count((string)file_get_contents($faults), $text);
};

// ---- one folder ------------------------------------------------------------------------------------------
$reset();
$got = $pass();
$t->check('one folder on two nodes: nothing is listed, deleted or sent, and the log says why: ' . json_encode($got), $isSkipped($got) && $isWhole());
$t->check('the wait of the image for the node is cleared', [[10, 2, null]] === $got['waits']);
$t->check('no sync state is written, and no line in the fault log', [] === \FOGTest\SyncStateManager::$calls && 0 === $logged("\n"));
$t->check('from master to master of two groups too', $isSkipped($pass(['master' => true])) && $isWhole());
$hashes(['d1.img' => 'zzzz'] + FILES);
$t->check('a wrong cached hash of the target deletes no file', $isSkipped($pass()) && $isWhole());
$attach([]);
$got = $pass();
$t->check('without the records, that hash makes the pass delete the file of both nodes: ' . json_encode($got['deleted']), ["$root/n2/win11/d1.img"] === $got['deleted'] && !is_file("$root/n1/win11/d1.img"));
$reset();
Svc::$replicaPools = [2 => ['path' => '/', 'ftppath' => '/', 'managed' => false]];
Ftp::$mounts = ['/win11' => "$root/n1/win11"];
$pdo->exec("UPDATE `imageStorePlaces` SET `ispPath` = '/', `ispPathDigest` = '" . hash('sha256', '') . "' WHERE `ispNodeID` = 2");
$t->check('a store at the root of the FTP account, so a folder that starts with //, is found', $isSkipped($pass()) && $isWhole());

// ---- two folders -------------------------------------------------------------------------------------------
$other = ['d1.img' => 'zzzz', 'old.img' => 'x'];
$before = null;
foreach ([
    'no attachment' => [[], false],
    'an attachment of one node only' => [[1 => 1, 2 => null], false],
    'attachments to two stores' => [[1 => 1, 2 => 2], false],
    'one store on record' => [[1 => 1, 2 => 1], true]
] as $label => list($stores, $isAsked)) {
    $reset($other);
    $attach($stores);
    $got = $pass();
    $before = $before ?? $got;
    $t->check("$label, and two folders: the pass does what it did before: " . json_encode($got), [
        "$root/n2/win11/d1.img", "$root/n2/win11/old.img"
    ] === $got['deleted'] && 1 === $got['started'] && $isAsked === $got['asked'] && $isWhole());
    unset($got['asked']);
    $t->check("$label: with the same log", array_intersect_key($before, $got) === $got);
    $t->check("$label: lines in the fault log", (int)$isAsked === $logged('was not seen in that folder on node2'));
}
$pass();
$put("$root/n1/win10", FILES);
$pass(['item' => ['Image', ['id' => 11, 'name' => 'win10', 'path' => 'win10']]]);
$t->check('a second pass and a second image give no second line', 1 === $logged("\n"));

$reset();
$put("$root/own", $other);
Ftp::$mounts = ["$root/n2/win11" => "$root/own"];
$hashes($other);
$got = $pass();
$t->check('one store, but the folder of the image is another one on the target: it is compared and sent: ' . json_encode($got), [
    "$root/n2/win11/d1.img", "$root/n2/win11/old.img"
] === $got['deleted'] && 1 === $got['started'] && $isWhole() && 1 === $logged('was not seen'));

// ---- no proof -----------------------------------------------------------------------------------------------
$reset();
Ftp::$broken = true;
$got = $pass();
$t->check('exists() throws: the files are compared, and the log has the reason: ' . json_encode($got), ["$root/n2/win11"] === array_slice($got['listed'], 0, 1)
    && $got['asked'] && false !== strpos($got['log'], 'All files synced') && 1 === $logged('could not finish the check') && $isWhole());
if (0 !== posix_geteuid()) {
    $reset();
    chmod("$root/n1/win11", 0500);
    Svc::$setpriv = "$root/setpriv";
    $t->check('the folder takes no file from the service: the storage account makes it', $isSkipped($pass()) && $isWhole() && 0 === $logged("\n"));
    Svc::$setpriv = '/usr/bin/env';
    $put("$root/n1/win10", FILES);
    chmod("$root/n1/win10", 0500);
    $got = $pass();
    $pass(['item' => ['Image', ['id' => 11, 'name' => 'win10', 'path' => 'win10']]]);
    chmod("$root/n1/win10", 0700);
    exec('rm -r ' . escapeshellarg("$root/n1/win10"));
    $t->check('nor from the account: the files are compared, with one line for two images', !$isSkipped($got) && [] !== $got['listed']
        && 1 === $logged('could not write a file') && 1 === $logged("\n") && $isWhole());
}

// ---- what comes before the skip ---------------------------------------------------------------------------------
$two = [$node(1, true, 1), $node(2, true, 1)];
$repair = static function (): void {
    Svc::$settings = ['IMAGEVERIFYREPAIR' => '1'];
    \FOGTest\DeployPolicy::$verified = ['10|1' => true];
    ImageVerificationManager::$rows['10|1'] = 'verified';
};
$offline = $node(2, false, 1);
$offline->online = false;
foreach ([
    'a node that pulls' => ['pulls over HTTPS', ['pull' => [2]], null],
    'a node that is off' => ['does not appear to be online', ['nodes' => [$node(1, true, 1), $offline]], null],
    'a pending capture' => ['a capture into storage group 2 is pending', ['master' => true], static function (): void {
        ImageSource::$pending = [10 => [2]];
    }],
    'a place that Recently Deleted needs' => ['not copying to node2', [], static function (): void {
        Image::$refusal = static function (object $node): ?string {
            return 2 === (int)$node->id ? 'deleted' : null;
        };
    }],
    'a transfer that runs' => ['Replication already running', ['svc' => static function (Svc $svc): void {
        $svc->procRef['node']['Image:win11'][1] = 'running';
    }], null],
    'a deploy that runs' => ['a deploy is running', [], static function () use ($repair): void {
        $repair();
        ImageIntegrity::$deploying = ['10|2' => true];
    }],
    'a repair with no attempt left' => ['repair stopped after 3 attempts', [], static function () use ($repair): void {
        $repair();
        ImageVerificationManager::$attempts = ['10|2' => 3];
    }],
    'a target that is verified while the sender is not' => ['is verified and the copy on node1 is not', [], static function (): void {
        ImageVerificationManager::$rows = ['10|1' => 'pending', '10|2' => 'verified'];
    }],
    'two masters, and the other ones are not known yet' => ['', ['master' => true, 'nodes' => [$node(1, true, 1), $node(3, true, 1), $node(2, true, 2)]], null]
] as $label => list($line, $with, $prepare)) {
    $reset();
    $prepare && $prepare();
    $got = $pass($with);
    $t->check("$label comes first: no probe file, no skip: " . json_encode($got), !$got['asked'] && ('' === $line || false !== strpos($got['log'], $line))
        && false === strpos($got['log'], SKIPPED) && [] === $got['deleted'] && 0 === $got['started'] && $isWhole());
}
$reset();
exec('rm -r ' . escapeshellarg("$root/n1/win11") . '/*');
ImageSource::$source = [10 => 1];
ImageSource::$primary = 2;
$got = $pass(['master' => true]);
$t->check('an empty folder comes first, and the source is not handed back', !$got['asked'] && false !== strpos($got['log'], 'the folder on this node holds no file')
    && false === strpos($got['log'], SKIPPED) && [] === ImageSource::$handBacks);
ImageSource::$primary = 1;

if (0 !== posix_geteuid()) {
    $reset();
    chmod("$root/n1/win11/sub", 0);
    $got = $pass();
    chmod("$root/n1/win11/sub", 0700);
    $t->check('a list that is not complete: no proof is asked for', !$got['asked'] && [] !== $got['listed'] && $isWhole());
}

// The source changes after the proof.
$reset();
ImageSource::$queue = [false];
$got = $pass(['master' => true]);
$t->check('the push is blocked at the last look: no skip, and the wait stays: ' . json_encode($got), $got['asked'] && false === strpos($got['log'], SKIPPED)
    && false !== strpos($got['log'], 'the source or a pending capture changed') && [] === $got['waits'] && 0 === $got['started'] && [] === $got['listed']);

// ---- two masters in one group ---------------------------------------------------------------------------------------
$reset();
$got = $pass(['nodes' => $two]);
$t->check('the other master of the group has the same copy', $isSkipped($got) && [2 => 'same'] === $got['copies'] && $isWhole());
$reset();
ImageSource::$generation = 4;
$got = $pass(['nodes' => $two]);
ImageSource::$generation = 3;
$t->check('and it is not known when the push is blocked', $got['asked'] && false === strpos($got['log'], SKIPPED) && [2 => 'unknown'] === $got['copies']);

// ---- the hand-back to the primary group -------------------------------------------------------------------------------
// Node 1 is in group 1 and holds the newest copy. The primary group is group 2.
ImageSource::$primary = 2;
/** How many times the source was given back. */
$given = static function (): int {
    return count(ImageSource::$handBacks);
};
/** @var array<string, array{string, bool, object[]|null, int}> $cases the log line, a storage node, the nodes, the hand-backs */
$cases = [
    'the main server' => ['the primary group holds the newest copy again', false, null, 1],
    'a storage node' => ['the primary group becomes the source again when Image Verify', true, null, 0],
    'a group with two masters' => ['so the primary group does not become the source again', false, [$node(1, true, 1), $node(2, true, 2), $node(3, true, 2)], 0]
];
foreach ($cases as $label => list($line, $isNode, $nodes, $count)) {
    foreach (['the same folder' => true, 'an equal folder' => FILES] as $kind => $there) {
        $reset($there);
        ImageSource::$source = [10 => 1];
        Svc::$isNode = $isNode;
        $nodes && $attach([1 => 1, 2 => 1, 3 => null]);
        // Node 3 pulls, so that this pass is about node 2 only.
        $got = $pass(['master' => true, 'pull' => [3]] + ($nodes ? ['nodes' => $nodes] : []));
        $t->check("$label, $kind: the hand-back: " . json_encode($got), [
            true === $there, 1, $count, [], 0
        ] === [$isSkipped($got), substr_count($got['log'], $line), $given(), $got['deleted'], $got['started']]);
    }
}
ImageSource::$primary = 1;

// ---- a storage node, a snapin and a sync path ---------------------------------------------------------------------------
$reset();
$mainDb = (string)FogTestHarness::getStatic(PDODB::class, '_dbName');
$nodeDb = NodeReadSchema::nodeDb($mainDb);
$main = efdConnect($mainDb);
register_shutdown_function(static function () use ($nodeDb, $main, $creator): void {
    getmypid() === $creator && $main->exec("DROP DATABASE IF EXISTS `$nodeDb`");
});
NodeReadSchema::rebuild($main, $mainDb);
NodeWrites::useForTest(null, true);
// The database that a storage node reads: the views, and no other table.
FogTestHarness::setStatic(PDODB::class, '_link', efdConnect($nodeDb));
FogTestHarness::setStatic(PDODB::class, '_dbName', $nodeDb);
$got = $pass();
FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
FogTestHarness::setStatic(PDODB::class, '_dbName', $mainDb);
NodeWrites::useForTest(null, false);
$t->check('a storage node that is a master skips the copy too, with its own database: ' . json_encode($got), $isSkipped($got) && $isWhole() && 0 === $logged("\n"));
foreach (['Snapin' => ['file' => 'd1.img'], 'SyncPath' => []] as $kind => $fields) {
    $reset();
    $got = $pass(['item' => [$kind, $fields]]);
    $t->check("$kind: no proof is asked for: " . json_encode($got), !$got['asked'] && false === strpos($got['log'], SKIPPED) && $isWhole() && 0 === $logged("\n"));
}

$t->finish();
