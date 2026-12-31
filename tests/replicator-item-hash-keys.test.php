<?php
/**
 * A snapin and a Storage Sync file get a full hash on the target, and a
 * recopied image is marked for a check (#2429 gaps A and B, #4321).
 *
 * Gap A. The replicator looks the TARGET's hash row up by a key, and the
 * target node's own ImageVerify must store the row under the same key, or a
 * snapin or sync file above 10 MiB stays "not yet confirmed" for ever. One
 * helper builds the key (FileHashCache::remoteKey()). This test runs the REAL
 * ImageVerify::hashSnapin() and hashSyncItem() on the target's side and the
 * REAL replicateItems() on the master's side, from one fixture, and a
 * same-size middle-byte change is a mismatch. The harness has one file
 * system, so the master and the target share one folder; the target's row is
 * the hash from before the file changed, which is what a target copy that
 * differs from the master's looks like.
 *
 * Gap B. When the replicator recopies or deletes an IMAGE file on a target it
 * marks the image Pending on that node (ImageVerificationManager::markRepairing()),
 * or only due while Image Verify is off (markDue()). A snapin or a sync file is
 * not marked. The SQL itself runs in tests/image-integrity-db.test.php.
 *
 * Usage: php tests/replicator-item-hash-keys.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicator-item-hash-keys');
// hashSnapin() and hashSyncItem() read the read limit; 0 is the plain read.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

use FOG\Service\FileHashCache;
use FOG\Service\ImageVerify;

ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $extra = [];
    public $_link;
    public $cwd = '';
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; }
    public function chdirStub($p) { $this->cwd = $p; return true; }
    public function pwdStub() { return $this->cwd; }
    public function rawlist($arg) {
        $all = 0 === strpos($arg, '-a ');
        $path = $all ? substr($arg, 3) : $arg;
        if (!is_dir($path)) { return []; }
        $lines = [];
        $names = (array)scandir($path);
        if ($all) { $lines[] = 'drwxr-xr-x    1 0        0            4096 Dec 02 12:00 .'; }
        foreach ($this->extra as $x) {
            if (dirname($x) === $path) { $names[] = basename($x); }
        }
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name) { continue; }
            if (!$all && '.' === $name[0]) { continue; }
            $full = $path . '/' . $name;
            if (in_array($full, $this->extra, true)) {
                $lines[] = sprintf('-rw-r--r--    1 0        0        %8d Dec 02 12:00 %s', 5, $name);
                continue;
            }
            $perm = is_link($full) ? 'lrwxrwxrwx' : (is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--');
            $shown = is_link($full) ? $name . ' -> /x' : $name;
            $lines[] = sprintf('%s    1 0        0        %8d Dec 02 12:00 %s', $perm, is_file($full) ? filesize($full) : 4096, $shown);
        }
        return $lines;
    }
PHP
);

$work = realpath(sys_get_temp_dir()) . '/fog-rihk-' . getmypid();
$ftp = $work . '/ftp';
$snaps = $work . '/snaps';
foreach ([$ftp . '/data/ca/sub', $ftp . '/img1', $snaps, $work . '/elsewhere'] as $d) {
    if (!mkdir($d, 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
        exit(1);
    }
}
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || $entry->isFile()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});

// 21 MiB: the partial hash reads [0, 10 MiB) and [11 MiB, 21 MiB).
$size = 21 * 1048576;
$body = str_repeat('0123456789abcdef', $size / 16);
$flip = $body;
$flip[(int)(10.5 * 1048576)] = 'X';
$sha = hash('sha256', $body);
$old = time() - 7200;

$snapFile = $snaps . '/big.bin';
$syncFile = $ftp . '/data/ca/sub/.big.pem';
$imgFile = $ftp . '/img1/disk.img';
foreach ([$snapFile, $syncFile, $imgFile] as $f) {
    file_put_contents($f, $body);
    touch($f, $old);
}

/**
 * The rows of the in-memory hash table.
 *
 * @return array
 */
function hashRows()
{
    return FileHashFakes::$rows;
}

/**
 * Changes a file's middle byte, keeps its size and its mtime.
 *
 * The master's own rows (node 1) are dropped, so the master hashes the file
 * again. The cache compares a ctime of whole seconds, and a write in the
 * second of the last hash would keep the row current.
 *
 * @param string $file The file.
 * @param string $to   The bytes to write.
 *
 * @return void
 */
function rewrite($file, $to)
{
    global $old;
    foreach (array_keys(FileHashFakes::$rows) as $k) {
        if (0 === strpos((string)$k, '1|')) {
            unset(FileHashFakes::$rows[$k]);
        }
    }
    file_put_contents($file, $to);
    touch($file, $old);
    clearstatcache();
}

/**
 * Runs the real replicateItems() for one item: node 1 the master, node 2 the
 * target. Both use the same folders.
 *
 * @param object $item            The item.
 * @param bool   $deleteTargetOnly Delete a file only the target holds.
 * @param array  $extra           Files only the target lists.
 * @param string $targetSnaps     The target's snapinpath, when it differs
 *                                from the master's.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runKeyItem($item, $deleteTargetOnly = false, $extra = [], $targetSnaps = null)
{
    global $ftp, $snaps;
    $mk = function ($id, $master) use ($ftp, $snaps, $targetSnaps) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp,
            'snapinpath' => (!$master && null !== $targetSnaps) ? $targetSnaps : $snaps
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true), 2 => $mk(2, false)];
    $conn = new \FOGTest\Ftp();
    $conn->extra = $extra;
    \FOGTest\Svc::$FOGFTP = $conn;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\ImageVerificationManager::$due = [];
    \FOGTest\ImageVerificationManager::$repairing = [];
    \FOGTest\ImageVerificationManager::$counted = [];
    $svc = new \FOGTest\Svc();
    try {
        @$svc->replicateItems(1, 1, $item, false, $deleteTargetOnly);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $conn];
}

/**
 * The marks of the last run: the due ones, the Pending ones and whether each
 * Pending one counts an attempt.
 *
 * @return array
 */
function keyMarks()
{
    return [
        \FOGTest\ImageVerificationManager::$due,
        \FOGTest\ImageVerificationManager::$repairing,
        \FOGTest\ImageVerificationManager::$counted
    ];
}

$t = new FogChecks();
// Image Verify is on, and IMAGEVERIFYREPAIR is off (the default).
\FOGTest\Svc::$settings = ['IMAGEVERIFYGLOBALENABLED' => '1'];
$snapItem = new \FOGTest\Item('Snapin', [
    'id' => 3, 'name' => 'App', 'file' => 'big.bin', 'storagegroups' => [1]
]);
$syncItem = new \FOGTest\Item('SyncPath', [
    'id' => 4, 'name' => 'ca', 'path' => 'data/ca', 'storagegroups' => [1]
]);
$imgItem = new \FOGTest\Item('Image', [
    'id' => 7, 'name' => 'img1', 'path' => 'img1', 'storagegroups' => [1]
]);

// ---------------------------------------------------------------------------
// The key: one helper, the same text from both sides.
// ---------------------------------------------------------------------------
$t->check(
    'remoteKey() joins base, item and file with one slash form',
    '/images/img1/d.img' === FileHashCache::remoteKey('/images/', 'img1', 'd.img')
        && '/images/img1/d.img' === FileHashCache::remoteKey('images', '/img1/', 'd.img')
        && '/opt/fog/snapins/big.bin' === FileHashCache::remoteKey('/opt/fog/snapins/', 'big.bin')
        && '/b/data/ca/.k' === FileHashCache::remoteKey('/b//', 'data/ca', '.k')
);

// ---------------------------------------------------------------------------
// Gap A, snapin.
// ---------------------------------------------------------------------------
FileHashFakes::$rows = [];
list($started, $out, $conn) = runKeyItem($snapItem);
$t->check(
    'snapin, no row on the target: not yet confirmed, nothing deleted, no transfer',
    1 === count(preg_grep('/1 file not yet confirmed by a full hash on node2/', $out))
        && [] === $conn->deleted && [] === $started
);
$stored = ImageVerify::hashSnapin(2, $snaps, 'big.bin');
$t->check(
    'ImageVerify::hashSnapin() stores the row under the key the replicator looks up',
    1 === $stored
        && isset(hashRows()[FileHashFakes::key(2, FileHashCache::remoteKey($snaps, 'big.bin'))])
        && $sha === hashRows()[FileHashFakes::key(2, $snapFile)]['sha256']
);
list($started, $out, $conn) = runKeyItem($snapItem);
$t->check(
    'snapin, fresh row, identical file: no need to sync, nothing deleted',
    1 === count(preg_grep('/No need to sync big\.bin/', $out))
        && [] === $conn->deleted && [] === $started
);
// The target's row stays the old content; the file now differs in the middle.
rewrite($snapFile, $flip);
FileHashFakes::resetCounters();
list($started, $out, $conn) = runKeyItem($snapItem);
$t->check(
    'snapin over 10 MiB, middle byte changed, both rows fresh: a hash mismatch, deleted, transfer starts',
    1 === count(preg_grep('/File hash mismatch - big\.bin/', $out))
        && [$snapFile] === $conn->deleted && 1 === count($started)
);
$t->check(
    'a recopied snapin marks nothing (it has no verification row, and its ID can be the ID of an image)',
    [[], [], []] === keyMarks()
);
$t->check(
    'a snapin: the forget names the item, or the main server refuses it for another group (#3443)',
    ['snapin|3'] === FileHashFakes::$forgot
);
rewrite($snapFile, $body);

// ---------------------------------------------------------------------------
// Gap A, Storage Sync file (a dotfile in a subfolder).
// ---------------------------------------------------------------------------
FileHashFakes::$rows = [];
list($started, $out, $conn) = runKeyItem($syncItem);
$t->check(
    'sync file, no row on the target: not yet confirmed, nothing deleted',
    1 === count(preg_grep('/1 file not yet confirmed by a full hash on node2/', $out))
        && [] === $conn->deleted
);
$after = 0;
$stored = ImageVerify::hashSyncItem(2, $ftp, 'data/ca', function () use (&$after) {
    $after++;
});
$t->check('hashSyncItem() calls back after each file (#4367)', $after > 0 && $after >= $stored);
$t->check(
    'ImageVerify::hashSyncItem() stores the row under the key the replicator looks up',
    1 === $stored
        && isset(hashRows()[FileHashFakes::key(
            2,
            FileHashCache::remoteKey($ftp, 'data/ca', 'sub/.big.pem')
        )])
);
list($started, $out, $conn) = runKeyItem($syncItem);
$t->check(
    'sync file, fresh row, identical file: no need to sync',
    1 === count(preg_grep('/No need to sync sub\/\.big\.pem/', $out))
        && [] === $conn->deleted
);
rewrite($syncFile, $flip);
FileHashFakes::resetCounters();
list($started, $out, $conn) = runKeyItem($syncItem);
$t->check(
    'sync file over 10 MiB, middle byte changed, both rows fresh: a hash mismatch and a recopy',
    1 === count(preg_grep('/File hash mismatch - sub\/\.big\.pem/', $out))
        && [$syncFile] === $conn->deleted
        && [[], [], []] === keyMarks()
);
$t->check(
    'a sync file: the forget names the item, or the main server refuses it for another group (#3443)',
    ['syncpath|4'] === FileHashFakes::$forgot
);
rewrite($syncFile, $body);

// ---------------------------------------------------------------------------
// Gap A safety: what the node refuses to hash.
// ---------------------------------------------------------------------------
FileHashFakes::$rows = [];
FileHashFakes::resetCounters();
file_put_contents($work . '/elsewhere/secret.bin', 'x');
touch($work . '/elsewhere/secret.bin', $old);
symlink($work . '/elsewhere/secret.bin', $snaps . '/link.bin');
symlink($work . '/elsewhere', $ftp . '/data/ca/linkdir');
symlink($work . '/elsewhere/secret.bin', $ftp . '/data/ca/linkfile');
file_put_contents($ftp . '/data/ca/x.key', 'k');
touch($ftp . '/data/ca/x.key', $old);
file_put_contents($ftp . '/data/ca/young.pem', 'y');
$t->check(
    'a symlinked snapin file is not hashed',
    0 === ImageVerify::hashSnapin(2, $snaps, 'link.bin') && 0 === FileHashFakes::$stores
);
$t->check(
    'a snapin name with a slash, and a missing one, are not hashed',
    0 === ImageVerify::hashSnapin(2, $snaps, '../elsewhere/secret.bin')
        && 0 === ImageVerify::hashSnapin(2, $snaps, 'nope.bin')
        && 0 === ImageVerify::hashSnapin(2, $work . '/nope', 'big.bin')
);
$t->check(
    'a snapin path that resolves to /etc is refused',
    0 === ImageVerify::hashSnapin(2, '/etc', 'hostname')
);
FileHashFakes::resetCounters();
$stored = ImageVerify::hashSyncItem(2, $ftp, 'data/ca');
$t->check(
    'a sync item hashes its regular files only: no symlink, no symlinked folder, no .key file, no young file',
    1 === $stored && 1 === FileHashFakes::$stores
        && isset(hashRows()[FileHashFakes::key(2, $syncFile)])
);
$t->check(
    'a sync item that climbs out of the ftppath or is missing is not hashed',
    0 === ImageVerify::hashSyncItem(2, $ftp, '../elsewhere')
        && 0 === ImageVerify::hashSyncItem(2, $ftp, 'data/none')
        && 0 === ImageVerify::hashSyncItem(2, $work . '/nope', 'data/ca')
);
symlink($ftp . '/data/ca', $ftp . '/data/calink');
$t->check(
    'a sync item that is itself a symlink is not hashed',
    0 === ImageVerify::hashSyncItem(2, $ftp, 'data/calink')
);

// ---------------------------------------------------------------------------
// Gap B: the replicator marks an image on the target.
// ---------------------------------------------------------------------------
FileHashFakes::$rows = [];
FileHashFakes::$rows[FileHashFakes::key(2, FileHashCache::remoteKey($ftp, 'img1', 'disk.img'))] = [
    'size' => strlen($body), 'mtime' => $old, 'ctime' => 0, 'sha256' => $sha
];
list($started, $out, $conn) = runKeyItem($imgItem);
$t->check(
    'an image file that matches marks nothing',
    1 === count(preg_grep('/No need to sync disk\.img/', $out))
        && [[], [], []] === keyMarks()
);
rewrite($imgFile, $flip);
FileHashFakes::resetCounters();
list($started, $out, $conn) = runKeyItem($imgItem);
$t->check(
    'an image file that is recopied: the image is Pending on the target node, once, with no attempt counted',
    [$imgFile] === $conn->deleted && [[], [[7, 2, 0]], [false]] === keyMarks()
);
$t->check(
    'a recopied image file: the forget names the item, or the main server refuses it for another group (#3443)',
    ['image|7'] === FileHashFakes::$forgot
);
rewrite($imgFile, $body);
FileHashFakes::$rows = [];
FileHashFakes::resetCounters();
$ghost = $ftp . '/img1/ghost.bin';
list($started, $out, $conn) = runKeyItem($imgItem, true, [$ghost]);
$t->check(
    'an image file that only the target holds is deleted, and the image is Pending there',
    in_array($ghost, $conn->deleted, true) && [[], [[7, 2, 0]], [false]] === keyMarks()
);
$t->check(
    'an extra image file: the forget names the item, or the main server refuses it for another group (#3443)',
    ['image|7'] === FileHashFakes::$forgot
);
\FOGTest\Svc::$settings = ['IMAGEVERIFYGLOBALENABLED' => '0'];
runKeyItem($imgItem, true, [$ghost]);
$t->check(
    'with Image Verify off the image is marked due as before, and not Pending: no check would end it',
    [[[7, 2]], [], []] === keyMarks()
);
\FOGTest\Svc::$settings = ['IMAGEVERIFYGLOBALENABLED' => '1'];

// ---------------------------------------------------------------------------
// A master and a target with different snapin paths, both holding the same
// file. The single-file branch must strip the local names with the master's
// folder and the remote names with the target's, and read the master's file
// as the local one. The old code used the target's folder for both: the
// snapin was deleted and sent again on every pass.
// ---------------------------------------------------------------------------
$tsnaps = $work . '/target-snaps';
mkdir($tsnaps, 0777, true);
foreach ([$snaps . '/same.bin', $tsnaps . '/same.bin'] as $f) {
    file_put_contents($f, 'same bytes');
    touch($f, $old);
}
FileHashFakes::$rows = [];
ImageVerify::hashSnapin(2, $tsnaps, 'same.bin');
$snapSame = new \FOGTest\Item('Snapin', [
    'id' => 5, 'name' => 'Same', 'file' => 'same.bin', 'storagegroups' => [1]
]);
list($started, $out, $conn) = runKeyItem($snapSame, false, [], $tsnaps);
$t->check(
    'a snapin with another snapinpath on the target: no need to sync, nothing deleted, no transfer',
    1 === count(preg_grep('/No need to sync same\.bin/', $out))
        && [] === $conn->deleted && [] === $started
        && [] === preg_grep('/EXCEPTION|File does not exist|mismatch/', $out)
);
rewrite($snaps . '/same.bin', 'diff bytes');
list($started, $out, $conn) = runKeyItem($snapSame, false, [], $tsnaps);
$t->check(
    'the same, with a master file that differs: a hash mismatch, and the TARGET file is the one deleted',
    1 === count(preg_grep('/File hash mismatch - same\.bin/', $out))
        && [$tsnaps . '/same.bin'] === $conn->deleted
);

$t->finish();
