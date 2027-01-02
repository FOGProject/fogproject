<?php
/**
 * The master of the group that holds the newest copy builds the manifest
 * (#2961, ADR 0060).
 *
 * THE RISK. After a capture lands on a group that is not the image's primary
 * group, the primary group's master still held the right to record the
 * manifest, and the master that holds the new copy did not. The first
 * verification would then compare the new files with the OLD generation's
 * manifest, or record the old copy's. This runs the REAL
 * ImageVerify::_verifyImage() (lifted by FogTestHarness::liftMethod into a
 * class with stubbed neighbors) and reads the $canBuild it hands to
 * serveImage(). The newest-copy rules are stubbed (their SQL runs in
 * tests/image-source-db.test.php): the source group of image 7 is a variable.
 *
 * The cases, for image 7 whose source is group 2:
 *  - the master of group 2: canBuild
 *  - the master of group 1 (primary, not the source): not
 *  - a non-master of group 2: not
 *  - the source is group 1 again (no flag): the master of group 1 builds
 *  - the newest copy is not in place yet: not
 *  - an invalid image path (no folder): never
 *
 * Usage: php tests/image-verify-can-build.test.php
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

FogTestHarness::boot('image-verify-can-build');

$verify = dirname(__DIR__) . '/packages/web/src/Service/ImageVerify.php';

eval(
    'namespace FOGTest;'
    // The real rule of the data state (#3690).
    . 'use FOG\Util\ImagingEngine;'
    . 'class Image {'
    . '  public function __construct($id) { }'
    . '  public function isValid() { return true; }'
    . '  public static $applied = 0; public static $state = 0;'
    . '  public function get($f) { return ["name" => "img7", "generation" => 3, "path" => "img7", "engine" => "wim", "applied" => self::$applied, "dataState" => self::$state][$f] ?? ""; }'
    // The folders of other images it passes on (#3549).
    . '  public static $throw = false;'
    . '  public static function foldersInside($path, $id) {'
    . '    if (self::$throw) { throw new \RuntimeException("images table is gone"); }'
    . '    return "img7" === $path && 7 === $id ? [8 => ["name" => "in", "below" => "win11"]] : [];'
    . '  }'
    . '}'
    . 'class StorageNode { public static function lockImageFiles(...$args) { return static function () {}; } }'
    . 'class ImageIntegrity { public static function isBeingCaptured($id) { return false; } }'
    . 'class ImageSource {'
    . '  public static $source = 2;'
    . '  public static $landing = false;'
    . '  public static $shared = false;'
    . '  public static function hasManyMasters($image) { return self::$shared; }'
    . '  public static function isSource($group, $image) { return $group === self::$source; }'
    . '  public static function isLanding($image) { return self::$landing; }'
    . '}'
    . 'class FileHashCache { public static function flush() { } }'
    . 'class ImageVerificationManager {'
    . '  public static $cleared = [];'
    . '  public function dbNow() { return "2030-01-01 00:00:00"; }'
    . '  public function clearRequested($image, $node, $start) { self::$cleared[] = [$image, $node, $start]; }'
    . '}'
    . 'class ApiArchiveWrites { const E_UNAVAILABLE = 5001; }'
    . 'class ImageManifestFileManager { }'
    // The file that an import read (#3574).
    . 'class WimImport { public static function importedIndex($Image) { return $Image->get("applied") > 0 ? 2 : 0; } }'
    . 'class ImageArchiveManager { public function importedWimFile($id, $gen) { return 7 === $id && 3 === $gen ? ["size" => 5, "mtime" => 6] : []; } }'
    . 'class Probe {'
    . '  private $verifiedPlacements = [];'
    // The check of a node on the store of its master (#4248).
    . '  private $_ofMaster = [];'
    . '  private function _masterCheck($node, $id, $gen) { return ["do" => "own", "master" => 0]; }'
    . '  public static $canBuild = null; public static $folder = "/f";'
    . '  public static $throw = null; public static $log = "";'
    . '  public static function outall($s) { self::$log .= $s . "\n"; }'
    . '  public static function getSetting($k) { return 1; }'
    . '  protected function imageWorkPlacement($image, $node) {'
    . '    return ["root" => $node->ftppath, "folder" => self::$folder, "path" => $image->get("path"),'
    . '        "engine" => $image->get("engine"), "managed" => false];'
    . '  }'
    . '  public static function withSlot($serve, $max, $name) { return $serve(); }'
    // #2974: _verifyImage() takes its manifest writer from archiveWrites().
    . '  public static function archiveWrites(array $ids) {'
    . '    return new class { public function manifests($id) { return new ImageManifestFileManager(); } };'
    . '  }'
    . '  public static function serveImage($v, $m, $node, $image, $name, $gen, $folder, $root, $canBuild, $isCurrent = null, $tick = false, $nodeName = "", array $nested = [], $imported = false, $engine = null) { if (self::$throw) { throw self::$throw; } self::$canBuild = $canBuild; self::$nested = $nested; self::$imported = $imported; self::$engine = $engine; return null; }'
    . '  public static $nested = null; public static $imported = false; public static $engine = null;'
    . FogTestHarness::liftMethod($verify, '_verifyImage')
    . '}'
);

/**
 * Runs _verifyImage() for a node and answers the canBuild it passed on.
 *
 * @param int    $groupID  The node's group.
 * @param int    $isMaster 1 for a master node.
 * @param string|null $folder The folder returned by placement, null for none.
 *
 * @return bool|null
 */
function canBuildFor($groupID, $isMaster, ?string $folder = '/f')
{
    \FOGTest\Probe::$canBuild = null;
    \FOGTest\Probe::$folder = $folder;
    $node = (object)[
        'id' => 9, 'name' => 'n', 'ftppath' => '/images', 'ip' => '127.0.0.1', 'isMaster' => $isMaster,
        'storagegroupID' => $groupID
    ];
    (new \FOGTest\Probe())->_verifyImage($node, 7);
    return \FOGTest\Probe::$canBuild;
}

$t = new FogChecks();

\FOGTest\ImageSource::$source = 2;
$t->check('1: the master of the group that holds the newest copy builds', true === canBuildFor(2, 1));
$t->check('2: the master of the primary group, which is not the source, does not', false === canBuildFor(1, 1));
$t->check('3: a node of the source group that is not a master does not', false === canBuildFor(2, 0));
\FOGTest\ImageSource::$landing = true;
$t->check('3b: the newest copy is not in place yet: its master does not', false === canBuildFor(2, 1));
\FOGTest\ImageSource::$landing = false;
\FOGTest\ImageSource::$source = 1;
$t->check('4: no flag: the master of the primary group builds, as before', true === canBuildFor(1, 1));
$t->check('4b: no flag: the master of another group does not', false === canBuildFor(2, 1));
$t->check('5: an image path that is not valid never builds', false === canBuildFor(1, 1, null));
canBuildFor(1, 1);
$t->check('5b: the folders of other images in it are passed on (#3549)', ['win11'] === \FOGTest\Probe::$nested);
$t->check('5b2: an image with no imported WIM file passes on no file', null === \FOGTest\Probe::$imported);
$t->check('5b4: the engine of the image is passed on (#3619)', 'wim' === \FOGTest\Probe::$engine);
\FOGTest\Image::$applied = 9;
canBuildFor(1, 1);
$t->check('5b3: an imported one passes on the file of its import (#3574)', ['size' => 5, 'mtime' => 6] === \FOGTest\Probe::$imported);
\FOGTest\Image::$applied = 0;
\FOGTest\Image::$throw = true;
$t->check(
    '5c: they cannot be read: the image gets no result, and the log says why',
    null === canBuildFor(1, 1) && false !== strpos(\FOGTest\Probe::$log, 'img7: images table is gone')
);
\FOGTest\Image::$throw = false;

\FOGTest\ImageSource::$shared = true;
$t->check('7: two masters in the source group: none builds (#4582)', false === canBuildFor(1, 1));
\FOGTest\ImageSource::$shared = false;

// An image whose engine was changed has no data to look at (#3690).
\FOGTest\ImageVerificationManager::$cleared = [];
canBuildFor(1, 1);
$t->check('5d: an image with its data keeps the request open for the look', [] === \FOGTest\ImageVerificationManager::$cleared);
foreach ([1, 2] as $state) {
    \FOGTest\Image::$state = $state;
    \FOGTest\ImageVerificationManager::$cleared = [];
    $t->check(
        "5e: state $state: the image is not looked at, and its request is cleared as of the start of the look",
        null === canBuildFor(1, 1)
            && [[7, 9, '2030-01-01 00:00:00']] === \FOGTest\ImageVerificationManager::$cleared
    );
}
\FOGTest\Image::$state = 0;

// An error on one image is logged and does not end the pass (#3469).
\FOGTest\Probe::$throw = new \PDOException('Incorrect string value');
$ended = false;
try {
    canBuildFor(1, 1);
} catch (\Throwable $e) {
    $ended = true;
}
$t->check(
    '6: an error on one image is logged with its name, and the pass goes on',
    !$ended && false !== strpos(\FOGTest\Probe::$log, 'img7: Incorrect string value')
);

$t->finish();
