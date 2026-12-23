<?php
/**
 * The replicator compares whole files, not the first and last 10 MiB (#2429).
 *
 * FOGBase::getHash() reads the first 10 MiB of a file and, for a file of 20 MiB
 * or more, the last 10 MiB. A same-size file that differs only in the middle
 * gave the same hash, and a file above 10 MiB with no hash from the target was
 * counted as equal without any comparison. replicateItems() now compares the
 * whole-file sha256 from FileHashCache when the target's row is FRESH (its
 * size and mtime are the target file's now). Without a fresh row the partial
 * compare is only a filter: it can show a mismatch, but a match is logged as
 * unconfirmed and the file is neither copied again nor called equal.
 *
 * This runs the REAL replicateItems() (lifted by tests/lib/replicate-items-
 * harness.php) and the REAL FileHashCache, on real files. The target's folder
 * is a second real directory, the FTP connection answers size, mdtm and the
 * listing from it, and the table of hashes is in memory.
 *
 *  - fresh row, a byte flipped in the MIDDLE of a 21 MiB file: mismatch, the
 *    remote file is deleted and the transfer starts;
 *  - fresh row, identical file: no need to sync, nothing deleted, no transfer;
 *  - no row for the target: "full hash not yet recorded", nothing deleted, no
 *    transfer, and no "No need to sync" claim;
 *  - a row whose mtime is not the target file's now is not fresh: the same
 *    unconfirmed line, even though the row's hash differs from the master's.
 *
 * Usage: php tests/replicator-full-hash.test.php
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

FogTestHarness::boot('replicator-full-hash');

ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $_link;
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; }
    public function rawlist($arg) {
        $lines = [];
        foreach ((array)scandir($arg) as $name) {
            if ('.' === $name || '..' === $name) { continue; }
            $full = $arg . '/' . $name;
            $lines[] = sprintf(
                '%s    1 0        0        %8d Dec 02 12:00 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                is_file($full) ? filesize($full) : 4096,
                $name
            );
        }
        return $lines;
    }
PHP
);

$work = sys_get_temp_dir() . '/fog-rfh-' . getmypid();
$mdir = $work . '/m-ftp';
$tdir = $work . '/t-ftp';
foreach ([$mdir . '/img1', $tdir . '/img1'] as $d) {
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
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($work);
});

// 21 MiB: the partial hash reads [0, 10 MiB) and [11 MiB, 21 MiB).
$size = 21 * 1048576;
$body = str_repeat('0123456789abcdef', $size / 16);
$flip = $body;
$flip[(int)(10.5 * 1048576)] = 'X';
$old = time() - 7200;
$local = $mdir . '/img1/disk.img';
$remote = $tdir . '/img1/disk.img';
file_put_contents($local, $body);
touch($local, $old);

/**
 * Puts the target's file in place and seeds the row of the target node.
 *
 * @param string      $content The target file's bytes.
 * @param string|null $rowHash The sha256 of the row, null for no row.
 * @param int         $rowMtime The mtime recorded in the row.
 *
 * @return void
 */
function setTarget($content, $rowHash, $rowMtime)
{
    global $remote, $old;
    file_put_contents($remote, $content);
    touch($remote, $old);
    clearstatcache();
    FileHashFakes::$rows = [];
    if (null !== $rowHash) {
        FileHashFakes::$rows[FileHashFakes::key(2, $remote)] = [
            'size' => strlen($content),
            'mtime' => $rowMtime,
            'sha256' => $rowHash
        ];
    }
}

/**
 * Runs the real method for the image.
 *
 * @param string|null $masterRoot The master's ftppath, null for $mdir.
 * @param bool        $delete     Delete a file that only the target has.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runImage($masterRoot = null, $delete = false)
{
    global $mdir, $tdir;
    $masterRoot = null === $masterRoot ? $mdir : $masterRoot;
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $ftp
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $masterRoot),
        2 => $mk(2, false, $tdir)
    ];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    $svc = new \FOGTest\Svc();
    $item = new \FOGTest\Item('Image', ['name' => 'img1', 'path' => 'img1']);
    try {
        @$svc->replicateItems(1, 1, $item, false, $delete);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

$t = new FogChecks();
$sha = hash('sha256', $body);
$shaFlip = hash('sha256', $flip);

// ---------------------------------------------------------------------------
// The partial hash cannot see the flipped byte. This is the premise of the fix.
// ---------------------------------------------------------------------------
file_put_contents($remote, $flip);
$t->check(
    'premise: getHash() gives the same value for both files',
    \FOG\Base\FOGBase::getHash($local) === \FOG\Base\FOGBase::getHash($remote)
        && $sha !== $shaFlip
);

// ---------------------------------------------------------------------------
// Fresh row, a byte flipped in the middle: a mismatch.
// ---------------------------------------------------------------------------
setTarget($flip, $shaFlip, $old);
list($started, $out, $ftp) = runImage();
$t->check(
    'fresh row, middle byte flipped: reported as a hash mismatch',
    1 === count(preg_grep('/File hash mismatch - disk\.img/', $out))
        && [] === preg_grep('/No need to sync/', $out)
);
$t->check(
    'fresh row, middle byte flipped: the remote file is deleted and the transfer starts',
    [$remote] === $ftp->deleted && 1 === count($started)
);
$t->check(
    'fresh row, middle byte flipped: the mismatch line shows the two whole-file hashes',
    1 === count(preg_grep('/' . $sha . ' != ' . $shaFlip . '/', $out))
);

// ---------------------------------------------------------------------------
// Fresh row, identical file.
// ---------------------------------------------------------------------------
setTarget($body, $sha, $old);
list($started, $out, $ftp) = runImage();
$t->check(
    'fresh row, identical file: no need to sync, nothing deleted, no transfer',
    1 === count(preg_grep('/No need to sync disk\.img/', $out))
        && [] === $ftp->deleted
        && [] === $started
);

// ---------------------------------------------------------------------------
// No row for the target: unconfirmed, and left alone.
// ---------------------------------------------------------------------------
setTarget($flip, null, 0);
FileHashFakes::resetCounters();
list($started, $out, $ftp) = runImage();
$t->check(
    'no row: logs one summary line, 1 file not yet confirmed on the node (R8)',
    1 === count(preg_grep(
        '/ \| img1: 1 file not yet confirmed by a full hash on node2$/',
        $out
    ))
);
$t->check(
    'no row: does not claim the file is equal, deletes nothing, starts no transfer',
    [] === preg_grep('/No need to sync|File hash mismatch/', $out)
        && [] === $ftp->deleted
        && [] === $started
);
$t->check(
    'no row: the item is not logged as "All files synced" (R8)',
    [] === preg_grep('/All files synced/', $out)
);
$t->check(
    'no row: the local file is not hashed in full (R9)',
    0 === FileHashFakes::$stores
);

// ---------------------------------------------------------------------------
// A row whose mtime is not the target file's now is not fresh.
// ---------------------------------------------------------------------------
setTarget($flip, $shaFlip, $old - 500);
list($started, $out, $ftp) = runImage();
$t->check(
    'row with another mtime is not fresh: unconfirmed, not a mismatch',
    1 === count(preg_grep('/1 file not yet confirmed by a full hash on node2/', $out))
        && [] === preg_grep('/File hash mismatch/', $out)
        && [] === $ftp->deleted
);

// ---------------------------------------------------------------------------
// An unconfirmed file does not leak into the next file of the same item: a
// second file with a different size is still a size mismatch and still goes.
// ---------------------------------------------------------------------------
setTarget($flip, null, 0);
file_put_contents($mdir . '/img1/zz.bin', 'abcdef');
file_put_contents($tdir . '/img1/zz.bin', 'abc');
touch($mdir . '/img1/zz.bin', $old);
touch($tdir . '/img1/zz.bin', $old);
list($started, $out, $ftp) = runImage();
$t->check(
    'after an unconfirmed file, a size mismatch is still reported and deleted',
    1 === count(preg_grep('/1 file not yet confirmed by a full hash on node2/', $out))
        && 1 === count(preg_grep('/File size mismatch - zz\.bin: 6 != 3/', $out))
        && [$tdir . '/img1/zz.bin'] === $ftp->deleted
);

// ---------------------------------------------------------------------------
// R5a: the replicator deletes a file on the target, so it drops that node's row
// of the file. Without it the row of the old copy would describe the new one.
// ---------------------------------------------------------------------------
unlink($mdir . '/img1/zz.bin');
unlink($tdir . '/img1/zz.bin');
setTarget($flip, $shaFlip, $old);
$rowKey = FileHashFakes::key(2, $remote);
$t->check('premise: the target node has a row for the file', isset(FileHashFakes::$rows[$rowKey]));
FileHashFakes::resetCounters();
list($started, $out, $ftp) = runImage();
$t->check(
    'a recopy deletes the remote file and the row of the target node (R5a)',
    [$remote] === $ftp->deleted
        && 1 === FileHashFakes::$forgets
        && !isset(FileHashFakes::$rows[$rowKey])
);

// ---------------------------------------------------------------------------
// F2: the master's ftppath is a symlink. Its own ImageVerify keys a file by the
// ftppath text, so the replicator must too: one row for the file, one hash.
// ---------------------------------------------------------------------------
$link = $work . '/m-link';
symlink($mdir, $link);
setTarget($body, $sha, $old);
FileHashFakes::resetCounters();
list($started, $out, $ftp) = runImage($link);
$masterRows = array_filter(
    array_keys(FileHashFakes::$rows),
    function ($k) {
        return 0 === strpos($k, '1|');
    }
);
$t->check(
    'a symlinked ftppath: the master row is keyed by the ftppath text, and it is the only one (F2)',
    [FileHashFakes::key(1, $link . '/img1/disk.img')] === array_values($masterRows)
        && 1 === FileHashFakes::$stores
        && 1 === count(preg_grep('/No need to sync disk\.img/', $out))
);
// Before the shutdown cleanup, which cannot remove a link to a folder.
unlink($link);

// ---------------------------------------------------------------------------
// An image with subfolders (#3443). The target's listing holds files only, and
// the master's listing also held the folders, so each folder was a missing
// file and lftp started in every cycle. The files must still decide alone.
// ---------------------------------------------------------------------------
/**
 * Puts files in the two image folders, seeds the target's rows and runs the
 * method. The folders "sub", "sub/deep" and "empty" are on the master always.
 *
 * @param array $target The target's files, name => bytes.
 * @param bool  $delete See runImage().
 *
 * @return array [count of lftp runs, deleted names, missing names, log lines]
 */
function runFolders(array $target, $delete = true)
{
    global $mdir, $tdir, $old;
    $put = function ($root, array $files) use ($old) {
        exec('rm -rf ' . escapeshellarg("$root/img1"));
        mkdir("$root/img1");
        foreach ($files as $name => $bytes) {
            @mkdir(dirname("$root/img1/$name"), 0777, true);
            file_put_contents("$root/img1/$name", $bytes);
            touch("$root/img1/$name", $old);
        }
    };
    $put($mdir, ['a.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'sub/deep/c.img' => 'cccc']);
    mkdir("$mdir/img1/empty");
    $put($tdir, $target);
    clearstatcache();
    FileHashFakes::$rows = [];
    foreach ($target as $name => $bytes) {
        FileHashFakes::$rows[FileHashFakes::key(2, "$tdir/img1/$name")] = [
            'size' => strlen($bytes), 'mtime' => $old, 'sha256' => hash('sha256', $bytes)
        ];
    }
    list($started, $out, $ftp) = runImage(null, $delete);
    $gone = str_replace("$tdir/img1/", '', $ftp->deleted);
    sort($gone);
    $missing = [];
    foreach ($out as $line) {
        if (preg_match('/File does not exist (.*)\(node2\)/', $line, $m)) {
            $missing[] = $m[1];
        }
    }
    sort($missing);
    return [count($started), $gone, $missing, $out];
}
$same = ['a.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'sub/deep/c.img' => 'cccc'];
list($runs, $gone, $missing, $out) = runFolders($same);
$t->check(
    'subfolders, equal files: no folder is a missing file, no transfer, all files synced',
    0 === $runs && [] === $gone && [] === $missing
        && 3 === count(preg_grep('/No need to sync/', $out))
        && 1 === count(preg_grep('/All files synced/', $out))
);
$t->check(
    'a file missing in a subfolder is sent, and nothing is deleted',
    [1, [], ['sub/deep/c.img']] === array_slice(runFolders(array_diff_key($same, ['sub/deep/c.img' => 1])), 0, 3)
);
$t->check(
    'a whole subfolder missing on the target is sent',
    [1, [], ['sub/b.img', 'sub/deep/c.img']] === array_slice(runFolders(['a.img' => 'aaaa']), 0, 3)
);
$extra = $same + ['sub/deep/old.img' => 'x', 'gone/old.img' => 'x'];
$t->check(
    'delete on: only the files that the target alone has are deleted, in a shared subfolder and in one the master does not have',
    [0, ['gone/old.img', 'sub/deep/old.img'], []] === array_slice(runFolders($extra), 0, 3)
);
$t->check(
    'delete off: they stay',
    [0, [], []] === array_slice(runFolders($extra, false), 0, 3)
);
$t->check(
    'a changed file in a subfolder is deleted and sent again (the same size, and another size)',
    [1, ['sub/b.img', 'sub/deep/c.img'], []]
        === array_slice(runFolders(['sub/b.img' => 'bbXb', 'sub/deep/c.img' => 'c'] + $same), 0, 3)
);
$t->check(
    'a file on the target with the name of a subfolder is deleted, and the files of the subfolder are sent',
    [1, ['sub'], ['sub/b.img', 'sub/deep/c.img']] === array_slice(runFolders(['a.img' => 'aaaa', 'sub' => 'x']), 0, 3)
);

$t->finish();
