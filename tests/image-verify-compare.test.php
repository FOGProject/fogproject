<?php
/**
 * ImageVerify walks an image folder, hashes it and compares it with the
 * manifest of the image's generation (#2429).
 *
 * Runs the REAL ImageVerify::walk(), compare() and verifyFolder() and the real
 * FileHashCache, on real files. Only the two tables are stood in for: the hash
 * cache by tests/lib/file-hash-fakes.php, the manifest by the class below. The
 * SQL itself is run by tests/image-integrity-db.test.php.
 *
 *  - all good: verified; the master of the primary group records the manifest
 *    first, on its first pass for a generation above 0;
 *  - generation 0 (captured before this existed): no manifest until the
 *    administrator asks, and then it is recorded;
 *  - a node that is not the primary master never records a manifest;
 *  - missing file, changed byte, changed size and an extra file are reported
 *    by path with their problem;
 *  - a symlink is not followed and not listed;
 *  - an unreadable folder and a file still being written give "unavailable"
 *    rather than a wrong verified or failed;
 *  - the files of another image, whose folder is in this one, are neither
 *    recorded nor compared, whatever an older manifest names (#3549).
 *
 * Usage: php tests/image-verify-compare.test.php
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

FileHashFakes::install();
FogTestHarness::boot('image-verify-compare');
// No settings table here: the read limit is 0, the plain hash_file() read.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYREADLIMIT' => ['value' => '0', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

use FOG\Service\ImageVerify;

/**
 * An in-memory ImageManifestFileManager.
 */
class FakeManifests
{
    /** @var array "imageID|generation" => relative path => [size, sha256] */
    public $sets = [];
    /** @var int How many times replace() ran. */
    public $replaced = 0;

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
        $this->replaced++;
        $this->sets[$imageID . '|' . $generation] = $files;
    }
}

$work = sys_get_temp_dir() . '/fog-ivc-' . getmypid();
$folder = $work . '/img1';
mkdir($folder . '/sub', 0777, true);
mkdir($work . '/elsewhere', 0777);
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

$old = time() - 7200;
/**
 * Writes a file with an old mtime.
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
put($folder . '/d1.mbr', 'mbr', $old);
put($folder . '/sub/d2.img', str_repeat('B', 3000), $old);
put($work . '/elsewhere/secret', 'outside', $old);
symlink($work . '/elsewhere/secret', $folder . '/link.img');
symlink($work . '/elsewhere', $folder . '/linkdir');

$t = new FogChecks();

// ---------------------------------------------------------------------------
// walk(): regular files only, relative paths, no symlink followed.
// ---------------------------------------------------------------------------
$walk = ImageVerify::walk($folder);
$t->check(
    'walk() lists the regular files by relative path and no symlink',
    is_array($walk)
        && ['d1.img', 'd1.mbr', 'sub/d2.img'] === array_keys($walk)
);
$t->check(
    'walk() of a missing folder is null',
    null === ImageVerify::walk($work . '/nope')
);
// root reads every folder, so the check is skipped there.
if (0 !== posix_geteuid()) {
    mkdir($work . '/part/mnt', 0777, true);
    put($work . '/part/mnt/d2.img', 'y', $old);
    put($work . '/part/d1.img', 'x', $old);
    foreach ([0444 => 'a file that does not answer', 0000 => 'a subfolder that cannot be read'] as $mode => $what) {
        chmod($work . '/part/mnt', $mode);
        $got = ImageVerify::walk($work . '/part');
        chmod($work . '/part/mnt', 0755);
        $t->check("walk() of a folder with $what is null, so the copy is Unavailable and no manifest is made", null === $got);
    }
}

// ---------------------------------------------------------------------------
// compare(): the four problems, by path and in path order.
// ---------------------------------------------------------------------------
$m = [
    'a' => ['size' => 1, 'sha256' => 'x'],
    'b' => ['size' => 2, 'sha256' => 'y'],
    'c' => ['size' => 3, 'sha256' => 'z'],
    'd' => ['size' => 4, 'sha256' => 'w'],
];
$a = [
    'b' => ['size' => 2, 'sha256' => 'y'],
    'c' => ['size' => 9, 'sha256' => 'z'],
    'd' => ['size' => 4, 'sha256' => 'CHANGED'],
    'e' => ['size' => 5, 'sha256' => 'v'],
];
$t->check(
    'compare() reports missing, size, checksum and extra',
    [
        ['path' => 'a', 'problem' => 'missing'],
        ['path' => 'c', 'problem' => 'size'],
        ['path' => 'd', 'problem' => 'checksum'],
        ['path' => 'e', 'problem' => 'extra'],
    ] === ImageVerify::compare($m, $a)
);
$t->check('compare() of equal sets is empty', [] === ImageVerify::compare($m, $m));

// ---------------------------------------------------------------------------
// verifyFolder(): the primary master records the manifest, then compares.
// ---------------------------------------------------------------------------
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 10, 1, $folder, $work, false, true, $mf);
$t->check(
    'generation 1 on the primary master: the manifest is recorded and the image is verified',
    'verified' === $r['state'] && [] === $r['failures']
        && 1 === $mf->replaced
        && ['d1.img', 'd1.mbr', 'sub/d2.img'] === array_keys($mf->sets['10|1'])
        && hash('sha256', str_repeat('A', 5000)) === $mf->sets['10|1']['d1.img']['sha256']
);
$r = ImageVerify::verifyFolder(1, 10, 1, $folder, $work, false, true, $mf);
$t->check(
    'the next pass compares and does not record again',
    'verified' === $r['state'] && 1 === $mf->replaced
);

// Another node of the same image, with its own copy of the files.
$other = $work . '/img1-node2';
mkdir($other . '/sub', 0777, true);
put($other . '/d1.img', str_repeat('A', 5000), $old);
put($other . '/d1.mbr', 'mbr', $old);
put($other . '/sub/d2.img', str_repeat('B', 3000), $old);
$r = ImageVerify::verifyFolder(2, 10, 1, $other, $work, false, false, $mf);
$t->check(
    'another node with the same files is verified against the manifest',
    'verified' === $r['state'] && 1 === $mf->replaced
);

// A changed byte: size and mtime kept, so only a forced pass can see it.
// The cache also keys on ctime, which a test cannot set: the rewrite moves
// it to "now". In the same second as the last write the key is unchanged
// and the pass is a cache hit; under load the clock can cross a second, and
// then the cache rightly reads the bytes again. Assert whichever case the
// clock produced, so the check never depends on timing.
clearstatcache();
$ctimeBefore = filectime($other . '/d1.img');
put($other . '/d1.img', str_repeat('A', 4999) . 'Z', $old);
clearstatcache();
$ctimeSame = $ctimeBefore === filectime($other . '/d1.img');
$r = ImageVerify::verifyFolder(2, 10, 1, $other, $work, false, false, $mf);
if ($ctimeSame) {
    $t->check(
        'a byte changed with the same size, mtime and ctime is a cache hit, as designed',
        'verified' === $r['state']
    );
} else {
    $t->check(
        'a byte changed with a new ctime is read again and reported',
        'failed' === $r['state']
            && [['path' => 'd1.img', 'problem' => 'checksum']] === $r['failures']
    );
}
$r = ImageVerify::verifyFolder(2, 10, 1, $other, $work, true, false, $mf);
$t->check(
    'a requested (forced) verify reads the bytes again and reports the checksum',
    'failed' === $r['state']
        && [['path' => 'd1.img', 'problem' => 'checksum']] === $r['failures']
);
// The same change with a new mtime, as every real write has.
put($other . '/d1.img', str_repeat('A', 4999) . 'Y', $old - 10);
$r = ImageVerify::verifyFolder(2, 10, 1, $other, $work, false, false, $mf);
$t->check(
    'a changed byte with a new mtime is a checksum failure without force',
    'failed' === $r['state']
        && [['path' => 'd1.img', 'problem' => 'checksum']] === $r['failures']
);

// Missing, size and extra, together.
unlink($other . '/d1.mbr');
put($other . '/sub/d2.img', str_repeat('B', 3001), $old);
put($other . '/extra.bin', 'x', $old);
$r = ImageVerify::verifyFolder(2, 10, 1, $other, $work, false, false, $mf);
$t->check(
    'missing, size and extra files are all reported with their paths',
    'failed' === $r['state']
        && [
            ['path' => 'd1.img', 'problem' => 'checksum'],
            ['path' => 'd1.mbr', 'problem' => 'missing'],
            ['path' => 'extra.bin', 'problem' => 'extra'],
            ['path' => 'sub/d2.img', 'problem' => 'size'],
        ] === $r['failures']
);

// ---------------------------------------------------------------------------
// The manifest rules.
// ---------------------------------------------------------------------------
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 11, 0, $folder, $work, false, true, $mf);
$t->check(
    'generation 0 with no request: no manifest is recorded, "not verified"',
    'notverified' === $r['state'] && 0 === $mf->replaced
);
// A scheduled pass forces a read ($force true) but is not an administrator's
// request ($baseline false): it must not baseline a copy that may be corrupt.
$r = ImageVerify::verifyFolder(1, 11, 0, $folder, $work, true, true, $mf, null, false);
$t->check(
    'generation 0 on a scheduled pass: no manifest is recorded, "not verified"',
    'notverified' === $r['state'] && 0 === $mf->replaced
);
$r = ImageVerify::verifyFolder(1, 11, 0, $folder, $work, true, true, $mf, null, true);
$t->check(
    'generation 0 on an administrator request: the baseline is recorded',
    'verified' === $r['state'] && 1 === $mf->replaced
);
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(2, 12, 3, $other, $work, false, false, $mf);
$t->check(
    'a node that is not the primary master records no manifest: "not verified"',
    'notverified' === $r['state'] && 0 === $mf->replaced
        && 'There is no manifest yet.' === $r['message']
);
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 13, 2, $folder, $work, false, true, $mf);
$mf->sets['13|3'] = ['d1.img' => ['size' => 1, 'sha256' => 'x']];
$t->check(
    'a manifest of an older generation is not used for the current one',
    'verified' === $r['state'] && isset($mf->sets['13|2'])
        && !isset($mf->sets['13|1'])
);

// ---------------------------------------------------------------------------
// No result is better than a wrong one.
// ---------------------------------------------------------------------------
$r = ImageVerify::verifyFolder(1, 14, 1, $work . '/nope', $work, false, true, new FakeManifests());
$t->check(
    'a folder that cannot be read is unavailable',
    'unavailable' === $r['state']
);
put($folder . '/young.img', 'still being written', time());
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 15, 1, $folder, $work, false, true, $mf);
$t->check(
    'a file younger than 60 seconds makes the pass unavailable, not failed, and records nothing',
    'unavailable' === $r['state'] && 0 === $mf->replaced
        && 1 === preg_match('/^1 file could not be hashed/', $r['message'])
        && false !== strpos($r['message'], 'wait 60 seconds and verify again')
);
unlink($folder . '/young.img');

// The empty folder cannot start a manifest.
$empty = $work . '/empty';
mkdir($empty);
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 16, 1, $empty, $work, false, true, $mf);
$t->check(
    'an empty folder does not record an empty manifest',
    'notverified' === $r['state'] && 0 === $mf->replaced
);

// ---------------------------------------------------------------------------
// An imported WIM file (#3574): the first manifest is made only from the file
// that the import read.
// ---------------------------------------------------------------------------
$wim = $work . '/wim';
mkdir($wim);
put($wim . '/image.wim', 'imported', $old);
$verifyWim = static function (?array $imported, $manifests, $build = true, $node = 1) use ($wim, $work) {
    return ImageVerify::verifyFolder($node, 17, 5, $wim, $work, false, $build, $manifests, null, false, [], $imported);
};
foreach ([
    'the file that the import read' => [['size' => 8, 'mtime' => $old], true],
    'another size' => [['size' => 9, 'mtime' => $old], false],
    'another time' => [['size' => 8, 'mtime' => $old + 1], false],
    'no file on record' => [[], false],
    'an image with no import' => [null, true],
] as $what => list($imported, $builds)) {
    $mf = new FakeManifests();
    $r = $verifyWim($imported, $mf);
    $t->check(
        "first manifest, $what: {$r['state']} {$r['message']}",
        $builds
            ? 'verified' === $r['state'] && 1 === $mf->replaced
            : 'notverified' === $r['state'] && 0 === $mf->replaced && true === ($r['final'] ?? false)
                && 'image.wim changed after it was imported, or its storage group has another master node now. This image cannot be deployed until you import the file again.' === $r['message']
    );
}
// Another node copies the file, and its copy has another time.
$mf = new FakeManifests();
$verifyWim(['size' => 8, 'mtime' => $old], $mf);
put($wim . '/image.wim', 'imported', $old - 500);
$r = $verifyWim(['size' => 8, 'mtime' => $old], $mf, false, 2);
$t->check('a copy on another node with another time is verified by its SHA-256', 'verified' === $r['state']);
$r = $verifyWim(['size' => 8, 'mtime' => $old], $mf);
$t->check('a later pass on the master asks the manifest, not the time', 'verified' === $r['state'] && 1 === $mf->replaced);
$r = $verifyWim(['size' => 8, 'mtime' => $old], new FakeManifests(), false, 2);
$t->check('a node that makes no manifest says so, not that the file changed', 'There is no manifest yet.' === $r['message']);

// A WIM image with no import (#3619): the image.json of a capture has the
// size of its image.wim. Without a manifest, and with an older one.
$capture = $work . '/capture';
mkdir($capture);
put($capture . '/image.wim', 'captured', $old);
$verifyCapture = static function ($manifests, $build = true, $engine = 'wim', $force = true) use ($capture, $work) {
    clearstatcache();
    return ImageVerify::verifyFolder(1, 18, 5, $capture, $work, $force, $build, $manifests, null, false, [], null, $engine);
};
$noImport = 'FOG did not capture this WIM image, and has no record of an import. This image cannot be deployed until you click Read file and then Import on its WIM File tab.';
$json = static function (array $change = []) {
    return (string)json_encode($change + ['format' => 1, 'wim_bytes' => 8, 'applied_bytes' => 20000]);
};
foreach ([
    'a good capture' => [$json(), true],
    'the size of another image.wim' => [$json(['wim_bytes' => 9]), false],
    'a size of 0' => [$json(['wim_bytes' => 0]), false],
    'a size that is text' => [$json(['wim_bytes' => '8']), false],
    'no wim_bytes' => ['{"format":1,"applied_bytes":20000}', false],
    'text that is not JSON' => ['{"wim_bytes":8', false],
    'an empty file' => ['', false],
    'JSON that is no object' => ['8', false],
    'more text than a capture writes' => [$json(['edition' => str_repeat('x', 70000)]), false],
] as $what => list($text, $good)) {
    put($capture . '/image.json', $text, $old);
    foreach (['no manifest' => false, 'an older manifest' => true] as $which => $older) {
        $mf = new FakeManifests();
        if ($older) {
            foreach (['image.wim', 'image.json'] as $name) {
                $mf->sets['18|5'][$name] = ['size' => filesize("$capture/$name"), 'sha256' => hash_file('sha256', "$capture/$name")];
            }
        }
        $r = $verifyCapture($mf);
        $t->check(
            "image.json with $what, $which: {$r['state']} {$r['message']}",
            $good
                ? 'verified' === $r['state']
                : ['notverified', $noImport, true, 0] === [$r['state'], $r['message'], $r['final'] ?? false, $mf->replaced]
        );
        clearstatcache();
    }
    $t->check("image.json with $what: a Partclone image is verified", 'verified' === $verifyCapture(new FakeManifests(), true, 'partclone')['state']);
}
// A copy of a good capture that is damaged has failed. It needs no import.
put($capture . '/image.json', $json(), $old);
$mf = new FakeManifests();
$verifyCapture($mf);
foreach (['image.wim' => 'capture', 'image.json' => '{}'] as $name => $bad) {
    $text = (string)file_get_contents("$capture/$name");
    put("$capture/$name", $bad, $old);
    $r = $verifyCapture($mf, false);
    $t->check("a copy with a bad $name is failed: {$r['state']} {$r['message']}", 'failed' === $r['state']);
    unlink("$capture/$name");
    $r = $verifyCapture($mf, false);
    $t->check("a copy with no $name is failed: {$r['state']} {$r['message']}", 'failed' === $r['state']);
    put("$capture/$name", $text, $old);
}
// A file that cannot be read has no checksum, and is Unavailable before this.
// Here the read fails after the checksum: the file goes at the first question
// for the manifest.
foreach (['a first manifest' => [], 'a later pass' => $mf->sets] as $what => $sets) {
    put($capture . '/image.json', $json(), $old);
    $gone = new class($capture . '/image.json') extends FakeManifests {
        /** @var string */
        private $_path;

        public function __construct($path)
        {
            $this->_path = $path;
        }

        public function hasGeneration($imageID, $generation)
        {
            @unlink($this->_path);
            return parent::hasGeneration($imageID, $generation);
        }
    };
    $gone->sets = $sets;
    $r = $verifyCapture($gone);
    $t->check(
        "$what, an image.json that this node cannot read: {$r['state']} {$r['message']}",
        ['unavailable', 'The image.json of this image cannot be read on this node.', 0] === [$r['state'], $r['message'], $gone->replaced]
            && empty($r['final'])
    );
}

// ---------------------------------------------------------------------------
// R4: an image folder that is a symlink out of the storage path is not walked.
// ---------------------------------------------------------------------------
$storage = $work . '/storage';
mkdir($storage . '/real/imgA', 0777, true);
put($storage . '/real/imgA/d.img', str_repeat('C', 2000), $old);
symlink($work . '/elsewhere', $storage . '/escape');
symlink($storage . '/real/imgA', $storage . '/imgA');
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 17, 1, $storage . '/escape', $storage, false, true, $mf);
$t->check(
    'a folder that resolves outside the storage path is unavailable and records nothing (R4)',
    'unavailable' === $r['state'] && 0 === $mf->replaced
        && 'The image folder resolves outside the storage path.' === $r['message']
);
// An image store can be in the folder of an image. Its ID is in no manifest, so
// no pull copies it to another node (#4177).
put($storage . '/real/imgA/.fog-store-id', str_repeat('a', 32), $old);
put($storage . '/real/imgA/.fog-store-id.copy', str_repeat('a', 32), $old);
$r = ImageVerify::verifyFolder(1, 17, 1, $storage . '/imgA', $storage, false, true, $mf);
$t->check(
    'a symlinked folder that stays inside the storage path is verified',
    'verified' === $r['state'] && 1 === $mf->replaced
);
$t->check(
    'the two ID files of an image store are not read as files of the image',
    isset(FileHashFakes::$rows[FileHashFakes::key(1, $storage . '/imgA/d.img')])
        && !isset(FileHashFakes::$rows[FileHashFakes::key(1, $storage . '/imgA/.fog-store-id')])
        && !isset(FileHashFakes::$rows[FileHashFakes::key(1, $storage . '/imgA/.fog-store-id.copy')])
);
unlink($storage . '/real/imgA/.fog-store-id');
unlink($storage . '/real/imgA/.fog-store-id.copy');
$r = ImageVerify::verifyFolder(1, 17, 1, $storage, $storage, false, true, new FakeManifests());
$t->check(
    'the storage path itself is not an image folder (R4)',
    'unavailable' === $r['state']
);

// ---------------------------------------------------------------------------
// R3: the row is keyed by the folder text the replicator builds, not by the
// real path the file was read from.
// ---------------------------------------------------------------------------
$t->check(
    'the row of a file is keyed by the folder text plus the file (R3)',
    isset(FileHashFakes::$rows[FileHashFakes::key(1, $storage . '/imgA/d.img')])
        && !isset(FileHashFakes::$rows[FileHashFakes::key(1, $storage . '/real/imgA/d.img')])
);
$t->check(
    'imageFolder() builds the text the replicator builds, one slash form',
    '/images/img1' === ImageVerify::imageFolder('/images/', 'img1')
        && '/images/img1' === ImageVerify::imageFolder('images', '/img1/')
        && '/images/a/b' === ImageVerify::imageFolder('/images//', 'a//b')
);
$t->check(
    'imageFolder() refuses an empty path and a path with a ".." part',
    null === ImageVerify::imageFolder('/images', '')
        && null === ImageVerify::imageFolder('/images', '/')
        && null === ImageVerify::imageFolder('/images', '../etc')
        && null === ImageVerify::imageFolder('/images', 'a/../../b')
        && '/images/a..b' === ImageVerify::imageFolder('/images', 'a..b')
);

// ---------------------------------------------------------------------------
// R6: a recapture during the pass writes no manifest.
// ---------------------------------------------------------------------------
$mf = new FakeManifests();
$r = ImageVerify::verifyFolder(1, 18, 4, $folder, $work, false, true, $mf, function () {
    return false;
});
$t->check(
    'the image changed generation during the pass: no manifest, superseded (R6)',
    !empty($r['superseded']) && 0 === $mf->replaced
);
$r = ImageVerify::verifyFolder(1, 18, 4, $folder, $work, false, true, $mf, function () {
    return true;
});
$t->check(
    'the generation is unchanged: the manifest is recorded',
    empty($r['superseded']) && 1 === $mf->replaced
);

// ---------------------------------------------------------------------------
// The folder of another image inside this one (#3549).
// ---------------------------------------------------------------------------
$lab = $work . '/lab';
mkdir($lab . '/win11/deep', 0777, true);
mkdir($lab . '/win11-old', 0777);
put($lab . '/a.img', 'aaaa', $old);
put($lab . '/win11-old/o.img', 'oooo', $old);
put($lab . '/win11/w.img', 'wwww', $old);
put($lab . '/win11/deep/x.img', 'xxxx', $old);
$verify = function ($imageID, $canBuild, array $nested) use ($lab, $work, &$mf) {
    return ImageVerify::verifyFolder(1, $imageID, 1, $lab, $work, false, $canBuild, $mf, null, false, $nested);
};
// Copies that a capture kept, two of them with no ID in the name, and a name
// that only looks alike.
foreach (['', '.drop', '.img11.gen3', '.img12.gen4.1', '.img7.txt'] as $copy) {
    mkdir($lab . '/win11.movetmp' . $copy, 0777);
    put($lab . '/win11.movetmp' . $copy . '/k.img', 'kkkk', $old);
}
$mf = new FakeManifests();
$r = $verify(18, true, ['win11']);
$t->check(
    'the kept copies are not in the manifest; a name that only looks alike is',
    'verified' === $r['state']
    && ['a.img', 'win11-old/o.img', 'win11.movetmp.img7.txt/k.img'] === array_keys($mf->sets['18|1'])
);
$verify(17, true, []);
$got = array_keys($mf->sets['17|1']);
$t->check(
    'with no inner image, a kept copy with an ID is not in the manifest; one with no ID is: ' . json_encode($got),
    ['win11.movetmp.drop/k.img', 'win11.movetmp.img7.txt/k.img', 'win11.movetmp/k.img']
    === array_values(preg_grep('/movetmp/', $got))
);
unlink($lab . '/win11.movetmp.img7.txt/k.img');
unlink($lab . '/win11.movetmp.img11.gen3/k.img');
put($lab . '/win11.movetmp.img12.gen4.1/more.img', 'm', $old);
$r = $verify(18, false, ['win11']);
$t->check(
    'a change in a kept copy is no problem; one in the look-alike is',
    'failed' === $r['state']
    && [['path' => 'win11.movetmp.img7.txt/k.img', 'problem' => 'missing']] === $r['failures']
);
exec('rm -rf ' . escapeshellarg($lab) . '/win11.movetmp*');
$mf = new FakeManifests();
$r = $verify(19, true, ['Win11']);
$t->check(
    'an inner image: the manifest names the files of this image only, and it is verified',
    'verified' === $r['state'] && ['a.img', 'win11-old/o.img'] === array_keys($mf->sets['19|1'])
);
$mf = new FakeManifests();
$verify(20, true, []);
unlink($lab . '/win11/w.img');
put($lab . '/win11/new.img', 'nnnn', $old);
$r = $verify(20, false, ['win11']);
$t->check(
    'an older manifest that names files of the inner image: a missing and an extra one there are no problem',
    4 === count($mf->sets['20|1']) && 'verified' === $r['state']
);
put($lab . '/more.img', 'm', $old);
unlink($lab . '/win11-old/o.img');
$r = $verify(20, false, ['win11']);
$t->check(
    'and a missing and an extra file of this image are still found',
    'failed' === $r['state'] && [
        ['path' => 'more.img', 'problem' => 'extra'],
        ['path' => 'win11-old/o.img', 'problem' => 'missing']
    ] === $r['failures']
);
$mf = new FakeManifests();
$mf->sets['21|1'] = ['win11/w.img' => ['size' => 4, 'sha256' => hash('sha256', 'wwww')]];
unlink($lab . '/a.img');
unlink($lab . '/more.img');
$r = $verify(21, false, ['win11']);
$t->check(
    'no file of this image is left, in the folder or the manifest: not verified, not "verified"',
    'notverified' === $r['state'] && [] === $r['failures']
);

$t->finish();
