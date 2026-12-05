<?php
/**
 * A due pass does not write a result while a copy is incomplete (#2429).
 *
 * The replicator marks an image due (ivRequested = DUE) when it deletes a file
 * on the target, before lftp copies the new one. The 60 second look can then
 * find the file missing or still young. If it recorded that, the row would go
 * Failed or Unavailable for a copy that is only on its way, and the mark would
 * be cleared. In a due pass served by the look, a missing file or a file that
 * cannot be hashed writes NO row and leaves the flag; the next look retries.
 * The look records only a Verified result for a due row: a partial file that
 * lftp left on a retry fails on size, and is an incomplete copy too.
 * The full pass, and a forced request, always record.
 *
 * This runs the REAL ImageVerify::serveImage() (the code _verifyImage() calls
 * after it has loaded the image) and verifyFolder(), and the real
 * FileHashCache, on real files. Only the three tables are stood in for: the
 * hashes (tests/lib/file-hash-fakes.php), the manifests and the verification
 * rows (the classes below).
 *
 * It also shows that a due pass is not forced: with no file changed, FileHashCache
 * hashes nothing again; a forced pass hashes every file.
 *
 * Usage: php tests/image-verify-due-pass.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/file-hash-fakes.php';
require_once __DIR__ . '/lib/current-row-fake.php';

FileHashFakes::install();
FogTestHarness::boot('image-verify-due-pass');

use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;

/**
 * An in-memory ImageManifestFileManager.
 */
class DueFakeManifests
{
    /** @var array "imageID|generation" => relative path => [size, sha256] */
    public $sets = [];

    public function hasGeneration($imageID, $generation)
    {
        return isset($this->sets[$imageID . '|' . $generation]);
    }

    public function forGeneration($imageID, $generation)
    {
        return $this->sets[$imageID . '|' . $generation] ?? [];
    }

    public function replace($imageID, $generation, array $files)
    {
        $this->sets[$imageID . '|' . $generation] = $files;
    }
}

/**
 * An in-memory ImageVerificationManager for one image on one node.
 */
class DueFakeVerifications
{
    use CurrentRowFake;

    /** @var array The row: state, requested, message, failures. */
    public $row = ['state' => 'notverified', 'requested' => 0, 'message' => '', 'failures' => null];
    /** @var int How many times record() ran. */
    public $records = 0;

    public function dbNow()
    {
        return date('Y-m-d H:i:s');
    }

    public function requestedFlag($imageID, $nodeID)
    {
        return (int)$this->row['requested'];
    }

    public function record($imageID, $nodeID, array $values)
    {
        $this->records++;
        foreach ($values as $k => $v) {
            if (in_array($k, ['state', 'requested', 'message', 'failures'], true)) {
                $this->row[$k] = $v;
            }
        }
    }

    public function clearRequested($imageID, $nodeID, $passStart)
    {
        $this->row['requested'] = 0;
    }
}

$work = sys_get_temp_dir() . '/fog-ivdp-' . getmypid();
$root = $work . '/ftp';
$folder = $root . '/img1';
mkdir($folder . '/sub', 0777, true);
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        ($entry->isDir() && !$entry->isLink())
            ? @rmdir($entry->getPathname())
            : @unlink($entry->getPathname());
    }
    @rmdir($work);
});
ImageVerify::$log = $work . '/iv.log';
// wlog() reads SERVICE_LOG_SIZE once the log file exists.
FogTestHarness::setStatic('FOGBase', 'DB', new FogFakeDb());

$old = time() - 7200;
/**
 * Writes a file and sets its mtime.
 *
 * @param string $path    The file.
 * @param string $content The bytes.
 * @param int    $mtime   The mtime.
 *
 * @return void
 */
function put($path, $content, $mtime)
{
    file_put_contents($path, $content);
    touch($path, $mtime);
}
put($folder . '/d1.img', str_repeat('A', 5000), $old);
put($folder . '/sub/d2.img', str_repeat('B', 3000), $old);

$manifests = new DueFakeManifests();
$iv = new DueFakeVerifications();
$current = function () {
    return true;
};

/**
 * One field of the fake verification row.
 *
 * @param string $key The field.
 *
 * @return mixed
 */
function ivRow($key)
{
    global $iv;
    return $iv->row[$key];
}

/**
 * One pass of the real code on this image and node.
 *
 * @param bool $tick True for the 60 second look.
 *
 * @return bool serveImage()'s answer: a row was written
 */
function pass($tick)
{
    global $iv, $manifests, $folder, $root, $current;
    return ImageVerify::serveImage(
        $iv,
        $manifests,
        2,
        10,
        'img1',
        1,
        $folder,
        $root,
        true,
        $current,
        $tick,
        'node2'
    );
}

$t = new FogChecks();

// The first full pass records the manifest and the row.
$t->check('premise: a full pass records the manifest and verifies', pass(false) && 'verified' === $iv->row['state'] && 1 === $iv->records);

// ---------------------------------------------------------------------------
// The replicator marked the image due, deleted a file, and lftp has not copied
// it yet: the file is missing.
// ---------------------------------------------------------------------------
$iv->row['requested'] = ImageIntegrity::DUE;
$saved = file_get_contents($folder . '/sub/d2.img');
unlink($folder . '/sub/d2.img');
$records = $iv->records;
$written = pass(true);
$t->check(
    'due look, a manifest file is missing: no row is written, the flag stays, the state is kept',
    false === $written && $records === $iv->records
        && ImageIntegrity::DUE === ivRow('requested') && 'verified' === $iv->row['state']
        && '' === $iv->row['message'] && null === $iv->row['failures']
);

// ---------------------------------------------------------------------------
// lftp has started writing it: the file is there and young.
// ---------------------------------------------------------------------------
put($folder . '/sub/d2.img', $saved, time());
$written = pass(true);
$t->check(
    'due look, the file is still young (cannot be hashed): no row is written, the flag stays',
    false === $written && $records === $iv->records
        && ImageIntegrity::DUE === ivRow('requested') && 'verified' === $iv->row['state']
);

// ---------------------------------------------------------------------------
// lftp stalled on a retry: a partial file, older than the young limit, so it
// is hashed and fails on size. It is still an incomplete copy.
// ---------------------------------------------------------------------------
put($folder . '/sub/d2.img', substr($saved, 0, 1000), $old);
$written = pass(true);
$t->check(
    'due look, a partial file older than the young limit: no row is written, the flag stays',
    false === $written && $records === $iv->records
        && ImageIntegrity::DUE === ivRow('requested') && 'verified' === $iv->row['state']
);

// ---------------------------------------------------------------------------
// The full pass is not a look: it records the real result, even for a due row.
// ---------------------------------------------------------------------------
unlink($folder . '/sub/d2.img');
$written = pass(false);
$t->check(
    'the full pass records a missing file as failed and clears the flag, even for a due row',
    true === $written && 'failed' === $iv->row['state'] && 0 === ivRow('requested')
);
$iv->row['requested'] = ImageIntegrity::REQUESTED;
$records = $iv->records;
$written = pass(true);
$t->check(
    'a forced request served by the look records the result as usual',
    true === $written && $records + 1 === $iv->records && 'failed' === $iv->row['state']
        && 0 === ivRow('requested')
);

// ---------------------------------------------------------------------------
// The copy completes: the next look records and clears.
// ---------------------------------------------------------------------------
put($folder . '/sub/d2.img', $saved, $old);
$iv->row['requested'] = ImageIntegrity::DUE;
$written = pass(true);
$t->check(
    'due look, every file present and hashed: records verified and clears the flag',
    true === $written && 'verified' === $iv->row['state'] && 0 === ivRow('requested')
);

// ---------------------------------------------------------------------------
// A due pass is not forced: nothing changed, so nothing is hashed again.
// ---------------------------------------------------------------------------
$iv->row['requested'] = ImageIntegrity::DUE;
FileHashFakes::resetCounters();
pass(true);
$t->check('a due pass hashes nothing again when no file changed (hashFor force=false)', 0 === FileHashFakes::$stores);
$iv->row['requested'] = ImageIntegrity::REQUESTED;
FileHashFakes::resetCounters();
pass(true);
$t->check('a forced pass hashes every file again (hashFor force=true)', 2 === FileHashFakes::$stores);

$t->finish();
