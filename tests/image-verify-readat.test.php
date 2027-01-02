<?php
/**
 * ivReadAt: when the oldest file of a verified copy was read (#2429, phase 3).
 *
 * The validity period counts from ivReadAt, and the hourly pass writes
 * ivLastSuccess from cached hashes, so lastSuccess says nothing about when the
 * bytes were read. verifyFolder() returns the OLDEST fhHashedAt among the
 * files of the image as `readAt`, and serveImage() writes it with a Verified
 * result only. This runs the REAL ImageVerify::serveImage(), verifyFolder()
 * and FileHashCache on real files. The tables are stood in for: the hashes
 * (tests/lib/file-hash-fakes.php), the manifests and the verification row.
 * It pins:
 *
 *  1. A fresh file is hashed now: readAt is the clock of that pass.
 *  2. A cached pass reads no file again, so readAt keeps its old value.
 *  3. A forced pass (an administrator's Verify) reads every file, so readAt
 *     moves to that pass.
 *  4. readAt is the MINIMUM over the files: one old cached file holds it back.
 *  5. A Failed result does not write readAt.
 *
 * Usage: php tests/image-verify-readat.test.php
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
FogTestHarness::boot('image-verify-readat');

use FOG\Service\FileHashCache;
use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;

/**
 * An in-memory ImageManifestFileManager.
 */
class ReadAtFakeManifests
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
class ReadAtFakeVerifications
{
    use CurrentRowFake;

    /** @var array The row. */
    public $row = ['state' => 'notverified', 'requested' => 0, 'readAt' => null];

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
        foreach ($values as $k => $v) {
            $this->row[$k] = $v;
        }
    }

    public function clearRequested($imageID, $nodeID, $passStart)
    {
        $this->row['requested'] = 0;
    }
}

$work = sys_get_temp_dir() . '/fog-ivra-' . getmypid();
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
FogTestHarness::setStatic('FOGBase', 'DB', new FogFakeDb());
// verifyFolder() reads this setting for the hash; 0 is the plain read.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

$old = time() - 7200;
foreach ([$folder . '/d1.img' => 'A', $folder . '/sub/d2.img' => 'B'] as $path => $c) {
    file_put_contents($path, str_repeat($c, 4000));
    touch($path, $old);
}

$manifests = new ReadAtFakeManifests();
$iv = new ReadAtFakeVerifications();
$current = function () {
    return true;
};

/**
 * One pass of the real code on this image and node.
 *
 * @return bool serveImage()'s answer: a row was written
 */
function readAtPass()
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
        false,
        'node2'
    );
}

$t = new FogChecks();

// 1. A fresh file is hashed now.
FileHashFakes::$now = '2030-01-01 10:00:00';
$t->check(
    'a fresh image: the pass verifies it and readAt is the clock of the pass',
    readAtPass() && 'verified' === $iv->row['state']
        && '2030-01-01 10:00:00' === $iv->row['readAt']
);

// 2. A cached pass reads nothing again.
FileHashFakes::$now = '2030-01-02 10:00:00';
FileHashFakes::resetCounters();
$t->check(
    'a cached pass: verified, no file hashed again, readAt keeps the old value',
    readAtPass() && 'verified' === $iv->row['state']
        && 0 === FileHashFakes::$stores
        && '2030-01-01 10:00:00' === $iv->row['readAt']
);

// 3. A forced pass reads every file.
FileHashFakes::$now = '2030-01-03 10:00:00';
$iv->row['requested'] = ImageIntegrity::REQUESTED;
FileHashFakes::resetCounters();
$t->check(
    'a forced pass: every file is hashed again and readAt moves to that pass',
    readAtPass() && 'verified' === $iv->row['state']
        && 2 === FileHashFakes::$stores
        && '2030-01-03 10:00:00' === $iv->row['readAt']
);

// 4. The minimum over the files.
$key = FileHashFakes::key(
    2,
    FileHashCache::remoteKey($folder, '', 'sub/d2.img')
);
FileHashFakes::$rows[$key]['hashedAt'] = '2029-06-01 00:00:00';
// A row with a newer time than its hashes makes the check read again (#4248).
$iv->row['readAt'] = date('Y-m-d H:i:s', mktime(0, 0, 0, 5, 1, 2029));
FileHashFakes::$now = '2030-01-04 10:00:00';
$t->check(
    'one old cached file holds readAt back: it is the oldest of the files',
    readAtPass() && 'verified' === $iv->row['state']
        && '2029-06-01 00:00:00' === $iv->row['readAt']
);

// 5. A Failed result writes no readAt.
file_put_contents($folder . '/d1.img', str_repeat('C', 4000));
touch($folder . '/d1.img', $old);
$iv->row['requested'] = ImageIntegrity::REQUESTED;
FileHashFakes::$now = '2030-01-05 10:00:00';
$t->check(
    'a failed pass keeps the last good readAt',
    readAtPass() && 'failed' === $iv->row['state']
        && '2029-06-01 00:00:00' === $iv->row['readAt']
);

$t->finish();
