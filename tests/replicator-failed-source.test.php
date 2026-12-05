<?php
/**
 * A Failed master does not spread to the replicas (#2429).
 *
 * replicateItems() read the master's hash from the cache. A pass that read the
 * corrupt master stored the corrupt hash, so the replicator deleted each good
 * replica file and uploaded the corrupt one. A file the master lacked was
 * deleted on every replica. It now asks whether this machine's own row of the
 * image is Failed at the image's current generation, before any delete or
 * transfer, and skips the image for the cycle with one log line.
 *
 * This runs the REAL replicateItems() and the real _sourceFailed() (lifted by
 * tests/lib/replicate-items-harness.php), on real files. The target is a
 * second real directory with a file that differs in size and a file the
 * master lacks, so an unguarded pass deletes both and starts lftp. Only the
 * Failed row is faked; the SQL of ImageVerificationManager::sourceFailed() runs
 * in tests/image-integrity-db.test.php.
 *
 *  - source row Failed at the current generation: zero deletes (the missing
 *    file included), zero lftp starts, and the log line;
 *  - Failed at an older generation, Failed on the target node only, and no
 *    row (or Verified: it is not Failed): the transcript of today;
 *  - a snapin: the same transcript with and without a Failed row.
 *
 * Usage: php tests/replicator-failed-source.test.php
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

FogTestHarness::boot('replicator-failed-source');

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

$work = sys_get_temp_dir() . '/fog-rfs-' . getmypid();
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

// The master holds disk.img. The target holds a disk.img of another size (a
// mismatch: delete and recopy) and gone.bin, which the master lacks (deleted
// when the target-only files are deleted).
$old = time() - 7200;
file_put_contents($mdir . '/img1/disk.img', str_repeat('M', 4096));
file_put_contents($tdir . '/img1/disk.img', str_repeat('T', 2048));
file_put_contents($tdir . '/img1/gone.bin', 'orphan');
foreach ([$mdir . '/img1/disk.img', $tdir . '/img1/disk.img', $tdir . '/img1/gone.bin'] as $f) {
    touch($f, $old);
}
clearstatcache();

/**
 * Runs the real method for the item.
 *
 * @param string $type Image or Snapin.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runFailedSourceItem($type = 'Image')
{
    global $mdir, $tdir;
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $ftp
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $mdir),
        2 => $mk(2, false, $tdir)
    ];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = new \FOGTest\Svc();
    $fields = 'Image' === $type
        ? ['id' => 7, 'generation' => 3, 'name' => 'img1', 'path' => 'img1']
        : ['id' => 7, 'generation' => 3, 'name' => 'snap1', 'file' => 'disk.img'];
    $item = new \FOGTest\Item($type, $fields);
    try {
        // Target-only files are deleted, so the missing file is in play.
        @$svc->replicateItems(1, 1, $item, false, true);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

$t = new FogChecks();
$guardLine = '/img1: the copy on this node failed verification; it is not replicated until it verifies/';

// ---------------------------------------------------------------------------
// The baseline: no row. Today's transcript, and the premise that the setup
// does delete and start lftp when nothing guards it.
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = [];
list($baseStarted, $baseOut, $baseFtp) = runFailedSourceItem();
$t->check(
    'premise: with no row the pass deletes the mismatch and the file the master lacks, and starts lftp',
    in_array($tdir . '/img1/disk.img', $baseFtp->deleted, true)
        && in_array($tdir . '/img1/gone.bin', $baseFtp->deleted, true)
        && 1 === count($baseStarted)
        && 1 === count(preg_grep('/File does not exist on master node, deleting/', $baseOut))
        && [] === preg_grep($guardLine, $baseOut)
);

// ---------------------------------------------------------------------------
// Failed at the current generation (3) on the source node (1).
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = ['7|1' => 3];
list($started, $out, $ftp) = runFailedSourceItem();
$t->check(
    'source Failed at the current generation: no FTP delete, including the file the master lacks',
    [] === $ftp->deleted
        && [] === preg_grep('/File does not exist on master node, deleting/', $out)
);
$t->check(
    'source Failed at the current generation: lftp does not start',
    [] === $started
);
$t->check(
    'source Failed at the current generation: one log line says the copy is not replicated',
    1 === count(preg_grep($guardLine, $out))
);

// ---------------------------------------------------------------------------
// Failed at an older generation: Stale, not a block.
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = ['7|1' => 2];
list($started, $out, $ftp) = runFailedSourceItem();
$t->check(
    'source Failed at an older generation: the transcript of today',
    $baseOut === $out && $baseStarted === $started && $baseFtp->deleted === $ftp->deleted
);

// ---------------------------------------------------------------------------
// Failed on the target node only: the source is not asked about it.
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = ['7|2' => 3];
list($started, $out, $ftp) = runFailedSourceItem();
$t->check(
    'Failed on the target node only: the transcript of today',
    $baseOut === $out && $baseStarted === $started && $baseFtp->deleted === $ftp->deleted
);

// ---------------------------------------------------------------------------
// Verified or no row: sourceFailed() answers false, as with the baseline run.
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = [];
list($started, $out, $ftp) = runFailedSourceItem();
$t->check(
    'Verified or no row: the same transcript on a second run',
    $baseOut === $out && $baseStarted === $started && $baseFtp->deleted === $ftp->deleted
);

// ---------------------------------------------------------------------------
// A snapin has no verification row: a Failed row with its id changes nothing.
// ---------------------------------------------------------------------------
\FOGTest\ImageVerificationManager::$failed = [];
list($snapStarted, $snapOut, $snapFtp) = runFailedSourceItem('Snapin');
\FOGTest\ImageVerificationManager::$failed = ['7|1' => 3];
list($started, $out, $ftp) = runFailedSourceItem('Snapin');
$t->check(
    'a snapin: a Failed row of the same id changes nothing and logs no guard line',
    $snapOut === $out && $snapStarted === $started && $snapFtp->deleted === $ftp->deleted
        && [] === preg_grep('/failed verification/', $out)
);

$t->finish();
