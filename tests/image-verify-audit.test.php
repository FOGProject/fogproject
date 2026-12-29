<?php
/**
 * The audit rows of FOGImageVerify (#2429, phase 4, ADR 0021).
 *
 * This runs the REAL ImageVerify::serveImage() and verifyFolder() on real
 * files. Only the stores are in memory (the verification and manifest
 * managers), and the rows go to the service's own sink
 * (FOGService::$auditSink), so no database is read or written. It pins:
 *
 *  1. image.baseline.created: building the manifest of a generation writes
 *     one row (the generation and the node in the text), and a pass that only
 *     compares writes none.
 *  2. image.verify.failed: the change to Failed writes one row naming the
 *     node and the FIRST problem, not the list. A repeated Failed at the same
 *     generation writes none. A Failed after a Verified, or at another
 *     generation, writes one.
 *  3. image.repair.succeeded: a Verified result for a row that had a repair
 *     window (ivRepairAt) writes one row. A Verified result for a row with no
 *     window writes none.
 *  4. Every row is the server's (createdBy "(system)", authSource
 *     "image-verify", no permission), about the image.
 *
 * Usage: php tests/image-verify-audit.test.php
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
FogTestHarness::boot('image-verify-audit');

use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;

/**
 * An in-memory ImageManifestFileManager.
 */
class AuditFakeManifests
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
class AuditFakeVerifications
{
    use CurrentRowFake;

    /** @var array The row. */
    public $row = [
        'state' => 'notverified', 'generation' => 0, 'requested' => 0,
        'repairAt' => null, 'readAt' => null
    ];

    /**
     * One field of the row, read now (a test cannot hold it in a variable:
     * the row changes inside serveImage()).
     *
     * @param string $key The field.
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->row[$key];
    }

    public function dbNow()
    {
        return date('Y-m-d H:i:s');
    }

    public function requestedFlag($imageID, $nodeID)
    {
        return (int)$this->row['requested'];
    }

    public function record($imageID, $nodeID, array $values, $unlessRepairedAfter = null)
    {
        foreach ($values as $k => $v) {
            $this->row[$k] = $v;
        }
    }

    public function repairedAfter($imageID, $nodeID, $time)
    {
        return false;
    }

    public function clearRequested($imageID, $nodeID, $passStart)
    {
        $this->row['requested'] = 0;
    }

    public function demoteScheduled($imageID, $nodeID)
    {
    }

    /** @var bool the answer of repairWindowOpen(); its SQL runs in the DB test */
    public $window = false;

    public function repairWindowOpen($imageID, $nodeID, $seconds)
    {
        return $this->window;
    }
}

$work = sys_get_temp_dir() . '/fog-ivau-' . getmypid();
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
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

$old = time() - 7200;
/**
 * Writes the two files of the image, d1.img and sub/d2.img.
 *
 * @param string $a The letter d1.img is filled with.
 * @param string $b The letter d2.img is filled with.
 *
 * @return void
 */
function auditWriteFiles($a, $b)
{
    global $folder, $old, $writes;
    // A new time on every write, as a recopied file has: the hash cache
    // keeps a row for a file whose size and time are unchanged.
    $writes++;
    foreach ([$folder . '/d1.img' => $a, $folder . '/sub/d2.img' => $b] as $path => $c) {
        file_put_contents($path, str_repeat($c, 4000));
        touch($path, $old + $writes);
    }
    clearstatcache();
}
$writes = 0;
auditWriteFiles('A', 'B');

$manifests = new AuditFakeManifests();
$iv = new AuditFakeVerifications();
$current = function () {
    return true;
};
$auditRows = [];
ImageVerify::$auditSink = function (array $row) {
    global $auditRows;
    $auditRows[] = $row;
};

/**
 * One pass of the real code on this image and node.
 *
 * @param int $generation The image's generation.
 * @param int $flag       The flag the pass serves (0 for none).
 *
 * @return bool serveImage()'s answer: a row was written
 */
function auditPass($generation, $flag = 0)
{
    global $iv, $manifests, $folder, $root, $current;
    $iv->row['requested'] = $flag;
    return ImageVerify::serveImage(
        $iv,
        $manifests,
        2,
        10,
        'img1',
        $generation,
        $folder,
        $root,
        true,
        $current,
        false,
        'node2'
    );
}

/**
 * The audit rows of one type kept so far.
 *
 * @param string $type The row type.
 *
 * @return array
 */
function auditOfType($type)
{
    return array_values(
        array_filter(
            auditAll(),
            function ($r) use ($type) {
                return $type === $r['type'];
            }
        )
    );
}

/**
 * Every audit row kept so far (read now: the sink fills it inside the pass).
 *
 * @return array
 */
function auditAll()
{
    global $auditRows;
    return $auditRows;
}

$t = new FogChecks();
$tick = 0;
FileHashFakes::$now = '2030-01-01 10:00:00';

// ---- 1. The baseline -------------------------------------------------------
$ok = auditPass(1);
$base = auditOfType('image.baseline.created');
$t->check(
    'premise: the first pass at a generation builds the manifest and verifies',
    $ok && 'verified' === $iv->get('state') && $manifests->hasGeneration(10, 1)
);
$t->check(
    'building the manifest writes one image.baseline.created row, naming the generation and the node, as the server',
    1 === count($base)
        && 10 === $base[0]['subjectID'] && 'image' === $base[0]['subjectType']
        && 'img1' === $base[0]['subjectLabel']
        && '(system)' === $base[0]['createdBy'] && 'image-verify' === $base[0]['authSource']
        && !isset($base[0]['permission'])
        && false !== strpos($base[0]['text'], 'generation 1')
        && false !== strpos($base[0]['text'], 'node2')
);
$t->check(
    'a clean first pass writes no other row',
    1 === count(auditAll())
);
FileHashFakes::$now = '2030-01-02 10:00:00';
auditPass(1);
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'passes that only compare against the manifest write no baseline row',
    1 === count(auditOfType('image.baseline.created')) && 1 === count(auditAll())
);

// ---- 2. The change to Failed ----------------------------------------------
auditWriteFiles('C', 'D');
FileHashFakes::$now = '2030-01-03 10:00:00';
$ok = auditPass(1, ImageIntegrity::REQUESTED);
$failed = auditOfType('image.verify.failed');
$t->check(
    'premise: a changed copy records Failed with two problems',
    $ok && 'failed' === $iv->get('state')
);
$t->check(
    'the change to Failed writes exactly one image.verify.failed row, naming the node and the first problem only',
    1 === count($failed)
        && 'image' === $failed[0]['subjectType'] && 10 === $failed[0]['subjectID']
        && '(system)' === $failed[0]['createdBy'] && 'image-verify' === $failed[0]['authSource']
        && false !== strpos($failed[0]['text'], 'node2')
        && false !== strpos($failed[0]['text'], 'checksum d1.img')
        && false === strpos($failed[0]['text'], 'd2.img')
        && 'failed' === $failed[0]['outcome']
);
// A Failed result clears the window and keeps the attempts (the cap holds).
$iv->row['repairAt'] = '2030-01-03 09:00:00';
$iv->row['repairAttempts'] = 3;
FileHashFakes::$now = '2030-01-03 10:30:00';
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'a recorded Failed result clears ivRepairAt and keeps the attempts',
    'failed' === $iv->get('state') && null === $iv->get('repairAt')
        && 3 === $iv->get('repairAttempts')
);
$iv->row['repairAttempts'] = 0;
FileHashFakes::$now = '2030-01-04 10:00:00';
auditPass(1, ImageIntegrity::REQUESTED);
auditPass(1);
$t->check(
    'a repeated Failed at the same generation writes no row',
    1 === count(auditOfType('image.verify.failed')) && 'failed' === $iv->get('state')
);
// Verified again, then Failed again: a new event.
auditWriteFiles('A', 'B');
FileHashFakes::$now = '2030-01-05 10:00:00';
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'the copy is repaired by hand: Verified writes no failed row, and no repair row (no window was open)',
    'verified' === $iv->get('state')
        && 1 === count(auditOfType('image.verify.failed'))
        && [] === auditOfType('image.repair.succeeded')
);
auditWriteFiles('C', 'B');
FileHashFakes::$now = '2030-01-06 10:00:00';
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'Failed after a Verified is a new event: a second row',
    2 === count(auditOfType('image.verify.failed'))
);
// The same Failed state recorded for an older generation is not "already failed".
$iv->row['generation'] = 0;
FileHashFakes::$now = '2030-01-07 10:00:00';
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'a Failed row of another generation does not hide a Failed at this one: a third row',
    3 === count(auditOfType('image.verify.failed'))
);

// ---- 3. A repair that verified --------------------------------------------
auditWriteFiles('A', 'B');
// A distribution (the replicator marked a row of an older generation: no
// attempt) that verifies is not a repair.
$iv->row['state'] = 'pending';
$iv->row['generation'] = 1;
$iv->row['repairAt'] = '2030-01-08 09:58:00';
$iv->row['repairAttempts'] = 0;
$iv->window = true;
FileHashFakes::$now = '2030-01-08 09:59:00';
$ok = auditPass(1, ImageIntegrity::DUE);
$t->check(
    'a distribution that verifies (window open, no attempt) writes no image.repair.succeeded row, and the row is Verified',
    $ok && 'verified' === $iv->get('state') && [] === auditOfType('image.repair.succeeded')
);
// A cap reached and then fixed by hand: the Failed result cleared the window
// (the pass records it), the admin fixes the copy and clicks Verify. The
// attempts stay, the window is closed.
$iv->row['state'] = 'failed';
$iv->row['repairAt'] = null;
$iv->row['repairAttempts'] = 3;
$iv->window = false;
FileHashFakes::$now = '2030-01-08 09:59:30';
auditPass(1, ImageIntegrity::REQUESTED);
$t->check(
    'cap reached, then the copy is fixed and Verify is clicked: Verified, and no image.repair.succeeded row',
    'verified' === $iv->get('state') && [] === auditOfType('image.repair.succeeded')
);
// An administrator's Verify INSIDE the window records Failed (a file is still
// on its way) and keeps the window: lftp may still finish, and the Verified
// result after it ends that repair (below). Clearing it here lost the row.
auditWriteFiles('C', 'B');
$iv->row['state'] = 'pending';
$iv->row['repairAt'] = '2030-01-08 09:58:30';
$iv->row['repairAttempts'] = 1;
$iv->window = true;
FileHashFakes::$now = '2030-01-08 09:59:45';
// An attempt is counted only with IMAGEVERIFYREPAIR on.
$auditSettingsOff = ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]];
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    $auditSettingsOff + ['IMAGEVERIFYREPAIR' => ['value' => '1', 'ts' => time()]]
);
auditPass(1, ImageIntegrity::REQUESTED);
FogTestHarness::setStatic('FOGBase', '_settingsCache', $auditSettingsOff);
$t->check(
    'an administrator\'s Failed inside the repair window is recorded and keeps ivRepairAt and the attempts',
    'failed' === $iv->get('state') && null !== $iv->get('repairAt')
        && 1 === $iv->get('repairAttempts')
        && [] === auditOfType('image.repair.succeeded')
);
auditWriteFiles('A', 'B');
// A repair: an attempt at this generation, a window time, the window open.
$iv->row['state'] = 'pending';
$iv->row['repairAt'] = '2030-01-08 09:59:00';
$iv->row['repairAttempts'] = 1;
$iv->window = true;
FileHashFakes::$now = '2030-01-08 10:00:00';
$ok = auditPass(1, ImageIntegrity::DUE);
$done = auditOfType('image.repair.succeeded');
$t->check(
    'a Verified result for a row with an attempt at this generation, a window time and the window open writes one image.repair.succeeded row, naming the node, as the server',
    $ok && 'verified' === $iv->get('state') && null === $iv->get('repairAt')
        && 1 === count($done)
        && 10 === $done[0]['subjectID'] && '(system)' === $done[0]['createdBy']
        && 'image-verify' === $done[0]['authSource']
        && false !== strpos($done[0]['text'], 'node2')
);
auditPass(1, ImageIntegrity::REQUESTED);
auditPass(1);
$t->check(
    'the next Verified results (the window is closed) write no second repair row',
    1 === count(auditOfType('image.repair.succeeded'))
);
// Every row of this test is an image row of the server.
$t->check(
    'every row is about an image, as the server, from the image-verify service, with no permission',
    count(auditAll()) > 0
        && count(auditAll()) === count(array_filter(
            auditAll(),
            function ($r) {
                return 'image' === $r['subjectType'] && '(system)' === $r['createdBy']
                    && 'image-verify' === $r['authSource'] && !isset($r['permission'])
                    && 0 === strpos($r['type'], 'image.');
            }
        ))
);

$t->finish();
