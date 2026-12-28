<?php
/**
 * Replication never copies .chunks (#2331, design D8).
 *
 * The archive tier keeps its chunk store, recipes and pending generations in
 * <ftppath>/.chunks, on the node in imageArchive.iaNodeID only. Other nodes
 * keep only the live generation. This pins that the image replicator cannot
 * reach that folder:
 *
 *  1. the REAL FOGService::syncLocalFiles(), which replicateItems() lists an
 *     image folder with, run on an image folder whose storage root holds
 *     .chunks/fog-<ID>/store, archive and pending, lists every file of the
 *     image and no .chunks path;
 *  2. replicateItems() lists and mirrors <ftppath>/<image path>, never the
 *     ftppath itself, for an image folder;
 *  3. an image path whose first part is .chunks is refused on save
 *     (Image.php), so no image folder can be the archive;
 *  4. the HTTPS pull (imagepull.php) refuses a source folder under .chunks.
 *
 * Usage: php tests/image-archive-no-replicate.test.php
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

FogTestHarness::boot('image-archive-no-replicate');

use FOG\Service\FOGService;

$repo = dirname(__DIR__);
$t = new FogChecks();

$work = sys_get_temp_dir() . '/fog-archive-norepl-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($work, 0700, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
$work = (string)realpath($work);
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || !$entry->isDir()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});

// A storage root with an image and the archive tier's folders.
$root = $work . '/images';
$sha = str_repeat('ab', 32);
foreach ([
    'img7/d1p1.img',
    'img7/d1.mbr',
    'img7/.hidden',
    'img7/sub/d1p2.img',
    '.chunks/fog-test/store/ab/ab/' . $sha,
    '.chunks/fog-test/archive/7/2/d1p1.img.idx',
    '.chunks/fog-test/archive/7/2/.done',
    '.chunks/fog-test/pending/img7.gen3/d1p1.img',
    '.chunks/fog-test/owner',
    '.chunks/index/img7/d1p1.img.idx',
] as $rel) {
    if (!is_dir(dirname($root . '/' . $rel))) {
        mkdir(dirname($root . '/' . $rel), 0755, true);
    }
    file_put_contents($root . '/' . $rel, 'x');
}

// 1. The list replicateItems() builds for an image folder, by the real
// syncLocalFiles().
$verifySrc = (string)file_get_contents($repo . '/packages/web/src/Service/FOGService.php');
$t->check(
    'replicateItems() lists an image folder with syncLocalFiles($path, ...)',
    1 === preg_match('/\$localfilescheck = array_filter\(\s*self::syncLocalFiles\(\$path, \'\', \$incomplete, true, \$notFiles\),/', $verifySrc)
);
$walk = new \ReflectionMethod(FOGService::class, 'syncLocalFiles');
$walk->setAccessible(true);
$incomplete = false;
$list = $walk->invokeArgs(null, ["$root/img7", '', &$incomplete, true]);
$t->check(
    'the list of an image folder holds no .chunks path, though its storage root holds .chunks/fog-<ID>/store, archive and pending',
    [] === preg_grep('/\.chunks/', $list)
);
// The scope: every path is inside the image folder, never beside it in the
// storage root.
$t->check(
    'every listed path is inside the image folder',
    count($list) > 0
        && [] === array_filter($list, function ($path) use ($root) {
            return 0 !== strpos((string)$path, $root . '/img7/');
        })
);
$t->check(
    'and it still lists the image\'s own files',
    in_array($root . '/img7/d1p1.img', $list, true)
        && in_array($root . '/img7/sub/d1p2.img', $list, true)
);

// 2. The mirror stays below the selected image root.
$t->check(
    'the folder replicated is the selected root joined with the image path. The node\'s ftppath remains available to the non-image paths',
    1 === preg_match('/\$pathField = \'ftppath\';\s*\$fileField = \'path\';/', $verifySrc)
        && 1 === preg_match('/\$myDir = \'\/\' \. trim\(\$sourcePlacement\[\'path\'\] \?\? \$myStorageNode->\{\$pathField\}, \'\/\'\) \. \'\/\';\s*\$myFile = \$Obj->get\(\$fileField\);\s*\$myAdd = "\{\$myDir\}\{\$myFile\}";/', $verifySrc)
        && 1 === preg_match('/\$myAddItem = \$isSyncItem \? \$realAdd : \$myAdd;/', $verifySrc)
);

// 3. No image can be the archive: .chunks is a reserved image path.
$imageSrc = (string)file_get_contents($repo . '/packages/web/src/Items/Image.php');
$t->check(
    'an image path whose first part is .chunks is refused on save',
    1 === preg_match('/if \(ImageChunker::CHUNK_DIR === explode\(\'\/\', trim\(\$path, \'\/\'\)\)\[0\]\) \{\s*throw new \\\\InvalidArgumentException\(/', $imageSrc)
);

// 4. The HTTPS pull takes no source folder under .chunks.
$pullSrc = (string)file_get_contents($repo . '/packages/service/FOGSyncReplicator/imagepull.php');
$t->check(
    'the HTTPS pull refuses a source folder whose first part is .chunks',
    1 === preg_match('/\\\\FOG\\\\Util\\\\ImageChunker::CHUNK_DIR === \$top/', $pullSrc)
);

$t->finish();
