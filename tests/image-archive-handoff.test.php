<?php
/**
 * The capture hands the replaced generation to the archive tier (#2331, S1).
 *
 * With IMAGEARCHIVEGENERATIONS above 0, TaskQueue::_moveUpload() renames the
 * previous copy (<path>.movetmp) to <ftppath>/.chunks/fog-<ID>/pending/<path>.img<ID>.gen<G>
 * instead of deleting it, and writes an imageArchive row. G is the generation
 * BEFORE the capture's own increment, ID the image's. With the setting absent or 0 the
 * previous copy is deleted, as before.
 *
 * This runs the REAL TaskQueue::_moveUpload() (lifted into a class whose
 * collaborators are doubles: the SSH session, the archive row, the manifest
 * and verification managers, the audit writer). It pins:
 *
 *  1. Setting absent or 0: the previous copy is deleted and no row is written.
 *  2. Setting 2: the previous copy is renamed to the pending path, and one
 *     `pending` row is written, with the old generation, the node the
 *     capture wrote to and the relative path.
 *  3. Setting 2 and the rename fails: the previous copy is kept (#3494)
 *     beside the image as <path>.movetmp.img<ID>.gen<G>, ONE PARTIAL names the path
 *     and the reason, the capture does not fail, and no row is written.
 *  4. Setting 2 and the pending path exists: it is not overwritten; kept as
 *     in 3.
 *  5. Setting 2 and the row cannot be saved: the folder is put back, with one
 *     retry, and kept as in 3.
 *  6. Setting 2, the row cannot be saved and the folder cannot be put back:
 *     the copy stays at the pending path, and ONE PARTIAL names that path.
 *  7. Setting 2, and the owner file of the per-server folder names another
 *     machine id than the node's: kept as in 3, and the PARTIAL names the
 *     claim. The node's id is read over the SFTP session
 *     (/etc/machine-id, else /var/lib/dbus/machine-id, else /etc/hostname);
 *     the hand-off never writes the owner file. An owner that names this
 *     machine archives as normal. No FOG_UUID folder name, or no machine id:
 *     kept as in 3.
 *  8. Setting 2, and no owner file, or an empty one (#3494): the copy is
 *     renamed to the pending path and its row is written, as in 2.
 *  9. The bound (#3494): in a folder nobody claimed, the oldest waiting copies
 *     beyond the keep number go: the row is marked broken, then the folder
 *     goes, and the row goes only when it is gone. In a claimed folder no
 *     waiting copy is deleted. A claim that comes between two rows stops it.
 * 10. The capture records ONE PARTIAL for all it could not finish, and the
 *     path of the previous copy comes first (#3494).
 * 11. A move that fails, or a request that dies between any two steps, and
 *     then a retry: no copy is deleted that no landed capture replaced
 *     (#3494).
 * 12. The history already has the generation, or the pending path is longer
 *     than its column: kept as in 3, and the row there is not changed (#3494).
 * 13. The session drops: an owner file that cannot be looked up counts as
 *     another machine's (#3494).
 * 14. Setting 2, and the settings snapshot cannot be read: the archive is
 *     kept with no snapshot, no Audit outcome is recorded, and one log line
 *     names the image, the generation and the error.
 * 15. The copies kept beside the image (#3494): the next capture archives them
 *     with their own generation, the oldest first; those the archive still
 *     refuses count with the waiting ones, and only the oldest beyond the keep
 *     number go, after the capture landed. History off leaves them alone. The
 *     folder of another image is never one of them.
 * 16. The database cannot tell the generation of a copy at <path>.movetmp
 *     (#4516): the checkout stops before anything moves, and the next try
 *     lands it. A folder that cannot be listed stops nothing.
 *
 * Usage: php tests/image-archive-handoff.test.php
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

FogTestHarness::boot('image-archive-handoff');
// ImageGenerations::keepFor() reads the global setting through FOGBase.
FogTestHarness::fakeDb();

$queue = dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php';

// The doubles live in a namespace of their own, so the lifted method
// resolves Audit, Image, ImageArchive and the managers to them.
eval(
    'namespace FOGTest;'
    // The value that the move stores in dataState (#3690).
    . 'use FOG\Util\ImagingEngine;'
    . 'class Audit extends \FOG\Audit\Audit {'
    . '  public static $outcomes = [];'
    . '  public static function markOutcome($outcome, $detail = "") { self::$outcomes[] = [$outcome, $detail]; }'
    . '}'
    . 'class Image {'
    . '  public static function parseSectorSize($dump) { return 0; }'
    // $folders: the paths of the images on the node.
    . '  public static $folders = [];'
    . '  public static function folderUsedAt($f, $group, $ip, $root, $kept = true) {'
    . '    return !$kept && in_array($f, self::$folders, true) ? ["id" => 9, "name" => "other"] : null;'
    . '  }'
    // $holding: the folders with a kept copy of another image in them. The
    // real one runs in tests/capture-keeps-other-images-db.test.php.
    . '  public static $holding = [];'
    . '  public static function keptCopyInside($ssh, $f, $group, $ip, $root, $imageID = 0) {'
    . '    return in_array($f, self::$holding, true)'
    . '      ? ["id" => 9, "name" => "other", "path" => "$f/x.movetmp.img9.gen1", "binned" => false] : null;'
    . '  }'
    . '}'
    // The other storage node records. The real one runs in
    // tests/filedeleter-snapin-shared-file-db.test.php.
    . 'class StoragePaths {'
    . '  public static $folders = []; public static $throw = null;'
    . '  public static function archivePools(array $nodeIDs) { return ["own" => [], "extra" => []]; }'
    . '  public static function folderNeededBy($node, $root, $f, $except, array &$bin, $kept = true, $capture = false) {'
    . '    if (self::$throw) { throw self::$throw; }'
    . '    return !$kept && in_array($f, self::$folders, true) ? ["id" => 9, "name" => "other", "deleted" => false] : null;'
    . '  }'
    . '}'
    . 'class ImageManifestFileManager {'
    . '  public function purgeOlder($imageID, $generation) { }'
    . '}'
    . 'class ImageArchiveManager {'
    . '  public static $captured = [];'
    . '  public static $throwSettings = false; public static $throwHas = false;'
    . '  public function capturedSettings(int $imageID, int $generation): ?string {'
    . '    if (self::$throwSettings) { throw new \\RuntimeException("settings read failed"); }'
    . '    return 7 === $imageID && 2 === $generation ? "{\"format\":4}" : null;'
    . '  }'
    . '  public function recordCaptureSettings($image): void {'
    . '    self::$captured[] = [$image->get("generation"), $image->get("format")];'
    . '  }'
    // The bound's query: $old is what it answers, $asked each call, $dropped
    // each row deleted and $back each row put back to pending. A row marked
    // broken goes in the Ssh log, so a check can see that it came before the
    // delete. The real SQL runs in tests/image-archive-ingest.test.php.
    . '  public static $old = []; public static $asked = []; public static $dropped = [];'
    . '  public static $back = []; public static $onBroken = null; public static $has = [];'
    . '  public function waitingCopies($imageID, $nodeID, array $storeIDs) {'
    . '    self::$asked[] = [$imageID, $nodeID, $storeIDs]; return self::$old;'
    . '  }'
    . '  public function hasGeneration($imageID, $gen) {'
    . '    if (self::$throwHas) { throw new \\PDOException("generation read failed"); }'
    . '    return in_array($gen, self::$has, true);'
    . '  }'
    . '  public function putBack($id) { self::$back[] = $id; return true; }'
    . '  public function markBroken($id) { Ssh::$log[] = "broken $id"; if (self::$onBroken) { (self::$onBroken)($id); } }'
    . '  public function dropBroken($id) { self::$dropped[] = $id; }'
    . '}'
    // The newest-copy flag turns landed after the move (#2961); its SQL runs
    // in tests/image-source-db.test.php.
    . 'class ImageSource {'
    . '  public static function landed($imageID, $groupID) { return true; }'
    . '}'
    . 'class ImageVerificationManager {'
    . '  public function markDue($imageID, $nodeID) { }'
    . '}'
    // The archive row: every set() is kept, and save() can be made to throw.
    // $taken: the generation has a row. A plain insert is then refused, and
    // the upsert of a plain save() writes over it, as FOGController does.
    . 'class ImageArchive {'
    . '  public static $rows = []; public static $throw = false; public static $taken = false;'
    . '  public $d = []; private $plain = false;'
    . '  public function set($k, $v) { $this->d[$k] = $v; return $this; }'
    . '  public function plainInsert() { $this->plain = true; return $this; }'
    . '  public function save() {'
    . '    if (self::$throw) { throw new \RuntimeException("db gone"); }'
    . '    if (self::$taken && $this->plain) { throw new \FOG\Exception\DuplicateKey("imageArchive", "x"); }'
    . '    self::$rows[] = $this->d; return $this;'
    . '  }'
    . '}'
    // Only a capture over HTTPS uses it: $staged in runArchive().
    . 'class UploadToken {'
    . '  const PART_SUFFIX = ".part"; const STAGING = "dev-https";'
    . '  public static function macDir($mac) { return "aabbccddeeff"; }'
    . '}'
    . 'class Row {'
    . '  public $d;'
    . '  public function __construct(array $d) { $this->d = $d; }'
    . '  public function get($k) { return $this->d[$k] ?? ""; }'
    . '  public function set($k, $v) { $this->d[$k] = $v; return $this; }'
    . '  public function save() { return true; }'
    . '  public function sshPort() { return 22; }'
    . '}'
    // _moveUpload() asks whether this is a storage node install: it is not.
    . 'class NodeWrites {'
    . '  public static function active() { return false; }'
    . '}'
    . 'class Task {'
    . '  public function isCapture() { return true; }'
    . '  public function capturedSize() { return null; }'
    . '  public static $hash = "";'
    . '  public function get($k) { return "uploadTokenHash" === $k ? self::$hash : ""; }'
    . '}'
    // A small file tree: $paths holds the paths that exist, each with its
    // content. A rename moves the content, and fails onto a path that exists.
    // The $fail* flags make one step fail: a rename into the
    // pending folder, a rename back out of it, a mkdir, or the delete of a
    // path that exists (the delete of one that does not is a success, as in
    // FOGSSH::delete()). $failMoves holds the renames that fail, "from -> to".
    // $dieAt ends the request at that step (0 the first): before the step is
    // done, or with $dieAfter just after it.
    . 'class Ssh {'
    . '  public static $paths = []; public static $log = []; public static $files = [];'
    // $nameMax: the bytes a folder name can have, 0 for no limit.
    . '  public static $nameMax = 0;'
    . '  public static $failMoves = []; public static $dieAt = -1; public static $dieAfter = false;'
    . '  private static function step(callable $do) {'
    . '    if (0 !== self::$dieAt--) { return $do(); }'
    . '    if (self::$dieAfter) { $do(); }'
    . '    throw new \RuntimeException("request died");'
    . '  }'
    // $dropped: every lookup fails, as on a session that is gone.
    . '  public static $dropped = "";'
    . '  public function isGone($p) {'
    . '    if ("" !== self::$dropped && false !== strpos($p, self::$dropped)) { return false; }'
    . '    return !$this->exists($p);'
    . '  }'
    . '  public static $failPendingRename = false; public static $failRenameBack = 0;'
    . '  public static $failMkdir = false; public static $failDelete = false;'
    . '  public $username; public $password; public $host;'
    . '  public function connect($a, $port) { return true; }'
    . '  public function captureDestinationExists($root, $imagePath) { return $this->exists($root . "/" . trim($imagePath, "/")); }'
    // $flip: a path that does not exist on its first look and does after, as
    // an owner file another machine publishes between two reads (#2857).
    . '  public static $flip = ""; public static $flipSeen = false;'
    . '  public function exists($p) {'
    . '    if ("" !== self::$dropped && false !== strpos($p, self::$dropped)) { return false; }'
    . '    if ("" !== self::$flip && $p === self::$flip && !self::$flipSeen) { self::$flipSeen = true; return false; }'
    . '    return isset(self::$paths[$p]) || isset(self::$files[$p]);'
    . '  }'
    . '  public function delete($p) {'
    . '    self::$log[] = "delete $p";'
    . '    if (self::$failDelete && isset(self::$paths[$p])) { return false; }'
    . '    return self::step(function () use ($p) { unset(self::$paths[$p]); return true; });'
    . '  }'
    . '  public function sftp_mkdir($p, $m = 0777, $r = false) {'
    . '    self::$log[] = "mkdir $p";'
    . '    if (self::$failMkdir) { return false; }'
    . '    self::$paths[$p] = true; return true;'
    . '  }'
    . '  public function sftp_rename($a, $b) {'
    . '    self::$log[] = "rename $a -> $b";'
    . '    if (self::$failPendingRename && false !== strpos($b, "/pending/")) { return false; }'
    // $failRenameBack: how many renames back out of the pending folder fail.
    . '    if (self::$failRenameBack > 0 && false !== strpos($a, "/pending/")) { self::$failRenameBack--; return false; }'
    . '    if (!isset(self::$paths[$a]) || isset(self::$paths[$b])) { return false; }'
    . '    if (self::$nameMax && strlen(basename($b)) > self::$nameMax) { return false; }'
    . '    if (in_array("$a -> $b", self::$failMoves, true)) { return false; }'
    . '    return self::step(function () use ($a, $b) {'
    . '      self::$paths[$b] = self::$paths[$a]; unset(self::$paths[$a]); return true;'
    . '    });'
    . '  }'
    . '  public function sftp_lstat($p) {'
    . '    if ("" !== self::$dropped && false !== strpos($p, self::$dropped)) { return false; }'
    . '    if ("" !== self::$flip && $p === self::$flip && !self::$flipSeen) { return false; }'
    . '    if (isset(self::$files[$p])) { return ["size" => strlen(self::$files[$p])]; }'
    . '    return isset(self::$paths[$p]) ? ["size" => 4096] : false;'
    . '  }'
    . '  public function sftp_chmod($p, $m) { return true; }'
    . '  public function readFile($p) { self::$log[] = "read $p"; return self::$files[$p] ?? ""; }'
    . '  public function size($p) { return 0; }'
    // A capture over HTTPS leaves these names in its folder, and no delete
    // of one of them works.
    . '  public static $entries = []; public static $noList = false;'
    // $dropAtList: what $dropped gets at a list that fails.
    . '  public static $dropAtList = "";'
    . '  public function listDir($p) {'
    . '    if ("/images/img7" === $p) { return self::$entries; }'
    . '    if (false !== strpos($p, "/dev-https/")) { return self::$entries; }'
    . '    if (self::$noList) { self::$dropped = self::$dropAtList; return null; }'
    . '    $names = [];'
    . '    foreach (array_keys(self::$paths) as $path) { if (dirname($path) === $p) { $names[] = basename($path); } }'
    . '    return $names;'
    . '  }'
    // Works on an empty folder only.
    . '  public function sftp_rmdir($p) {'
    . '    if ("" !== (self::$paths[$p] ?? null)) { return false; }'
    . '    unset(self::$paths[$p]); return true;'
    . '  }'
    . '  public function unlinkFile($p) { return false; }'
    . '  public function disconnect() { }'
    . '}'
    . 'class Q {'
    . '  public static $settings = []; public static $faults = [];'
    . '  public static function logFault($message) { self::$faults[] = $message; }'
    . '  public static $FOGSSH; public static $Host;'
    . '  public $Task; public $Image; public $StorageNode; private $_captureFacts = null;'
    . '  public static function getSetting($k) { return self::$settings[$k] ?? ""; }'
    . '  public static function hasRequestParam($k) { return true; }'
    . '  public static function requestParam($k) { return "aa:bb:cc:dd:ee:ff"; }'
    . '  public static function niceDate() { return new \DateTime("2030-01-01 10:00:00"); }'
    . FogTestHarness::liftMethod($queue, '_connectNode')
    . FogTestHarness::liftMethod($queue, '_openSession')
    . FogTestHarness::liftMethod($queue, '_moveUpload')
    . FogTestHarness::liftMethod($queue, '_asideGeneration')
    . FogTestHarness::liftMethod($queue, '_isKept')
    . FogTestHarness::liftMethod($queue, '_keptCopies')
    . FogTestHarness::liftMethod($queue, '_isImageFolder')
    . FogTestHarness::liftMethod($queue, '_byAge')
    . FogTestHarness::liftMethod($queue, '_asideName')
    . FogTestHarness::liftMethod($queue, '_nameFits')
    . FogTestHarness::liftMethod($queue, '_parkCopy')
    . FogTestHarness::liftMethod($queue, '_dropCopy')
    . FogTestHarness::liftMethod($queue, '_whyNoDrop')
    . FogTestHarness::liftMethod($queue, '_whyHeld')
    . FogTestHarness::liftMethod($queue, '_leftText')
    . FogTestHarness::liftMethod($queue, '_settleCopies')
    . FogTestHarness::liftMethod($queue, '_archiveCopy')
    . FogTestHarness::liftMethod($queue, '_captureStoreIDs')
    . FogTestHarness::liftMethod($queue, '_trimCopies')
    // The test calls the private method through this.
    . '  public function run() { $this->_moveUpload(); }'
    . '}'
);

/**
 * Runs the real _moveUpload() for a capture of image 7 (generation 2, path
 * img7) to node 3, with the old copy on disk.
 *
 * @param mixed $setting    The IMAGEARCHIVEGENERATIONS value, null for none.
 *                          The image's own number (S5) is $keep.
 * @param array $extraPaths Paths that exist before the run.
 * @param array $fail       Steps that fail: any of 'rename' (into the pending
 *                          folder), 'renameBack' (once each time it is
 *                          given), 'mkdir', 'delete', 'save', 'taken' (the
 *                          generation has a row already).
 * @param array $files      Files on the node: path => contents. The default
 *                          is a machine id and no owner file.
 * @param string $uuid      The FOG_UUID setting.
 * @param mixed  $keep      The image's own keep number (S5): null inherits.
 * @param string $path The image path as the images table holds it.
 * @param array|null $tree  The whole file tree, path => content, in place of
 *                          the usual one and $extraPaths.
 *
 * @return string The exception message ('' for none).
 */
function runArchive($setting, array $extraPaths = [], array $fail = [], $files = null, $uuid = 'test-uuid', $keep = null, $path = 'img7', $tree = null)
{
    \FOGTest\ImageArchive::$taken = in_array('taken', $fail, true);
    \FOGTest\Audit::$outcomes = [];
    \FOGTest\ImageArchive::$rows = [];
    \FOGTest\ImageArchive::$throw = in_array('save', $fail, true);
    \FOGTest\Ssh::$log = [];
    \FOGTest\Ssh::$failPendingRename = in_array('rename', $fail, true);
    \FOGTest\Ssh::$failRenameBack = count(array_keys($fail, 'renameBack', true));
    \FOGTest\ImageArchiveManager::$asked = [];
    \FOGTest\ImageArchiveManager::$dropped = [];
    \FOGTest\ImageArchiveManager::$back = [];
    \FOGTest\Ssh::$failMkdir = in_array('mkdir', $fail, true);
    \FOGTest\Ssh::$failDelete = in_array('delete', $fail, true);
    \FOGTest\Ssh::$paths = $tree ?? array_merge(
        array_fill_keys($extraPaths, 'extra'),
        ['/images/' . trim($path, '/') => 'the previous copy', '/images/dev/aabbccddeeff' => 'the new capture']
    );
    // The default node has claimed its folder (#2857): the owner file names
    // this machine. A test of the unclaimed folder passes its own files.
    \FOGTest\Ssh::$files = $files ?? [
        '/etc/machine-id' => "node-machine-1\n",
        '/images/.chunks/fog-test-uuid/owner' => "test-uuid node-machine-1 node-host\n"
    ];
    \FOGTest\Q::$settings = ['FOG_UUID' => $uuid];
    if (null !== $setting) {
        \FOGTest\Q::$settings['IMAGEARCHIVEGENERATIONS'] = (string)$setting;
    }
    // ImageGenerations::keepFor() reads the real settings cache, not Q's.
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        null === $setting ? [] : ['IMAGEARCHIVEGENERATIONS' => ['value' => (string)$setting, 'ts' => time() + 86400]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    \FOGTest\Q::$FOGSSH = new \FOGTest\Ssh();
    \FOGTest\Q::$Host = new \FOGTest\Row(['archID' => 0]);
    $q = new \FOGTest\Q();
    $q->Task = new \FOGTest\Task();
    $q->Image = new \FOGTest\Row(['id' => 7, 'generation' => 2, 'path' => $path, 'format' => 0, 'archiveKeep' => $keep]);
    $q->StorageNode = new \FOGTest\Row(
        ['id' => 3, 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.3', 'serveHttps' => 0]
    );
    try {
        $q->run();
    } catch (\Throwable $e) {
        return $e->getMessage();
    }
    return '';
}

/**
 * True when the run recorded exactly one PARTIAL outcome and its text holds
 * every needle. "Exactly one" is the point: a second entry would contradict
 * the first.
 *
 * @param array $needles Strings the one outcome must contain.
 *
 * @return bool
 */
function onePartial(array $needles)
{
    if (1 !== count(\FOGTest\Audit::$outcomes)
        || 'partial' !== \FOGTest\Audit::$outcomes[0][0]
    ) {
        return false;
    }
    foreach ($needles as $needle) {
        if (false === strpos(\FOGTest\Audit::$outcomes[0][1], $needle)) {
            return false;
        }
    }
    return true;
}

/**
 * True when the capture landed, the previous copy is whole at $path and
 * nowhere else, no row was written, and ONE PARTIAL names the path and the
 * reason (#3494).
 *
 * @param string $error  What runArchive() returned.
 * @param string $path   Where the previous copy must be.
 * @param string $reason Text the PARTIAL line must hold after the path.
 *
 * @return bool
 */
function keptAt($error, $path, $reason)
{
    return '' === $error
        && 'the new capture' === (\FOGTest\Ssh::$paths['/images/img7'] ?? '')
        && [$path] === array_keys(\FOGTest\Ssh::$paths, 'the previous copy', true)
        && [] === \FOGTest\ImageArchive::$rows
        && onePartial(
            [
                'Image captured; the previous copy was not archived and is '
                    . (false === strpos($path, '/pending/') ? 'kept' : 'in the pending folder') . ' at ' . $path . ': ',
                $reason
            ]
        );
}

$backup = '/images/img7.movetmp';
// Where a copy of generation 2 stays that the archive did not take.
$own = $backup . '.img7.gen2';
$pending = '/images/.chunks/fog-test-uuid/pending/img7.img7.gen2';
$pending1 = '/images/.chunks/fog-test-uuid/pending/img7.img7.gen1';
$t = new FogChecks();

// 14. The settings snapshot of the replaced generation.
\FOGTest\ImageArchiveManager::$captured = [];
$t->check('capture with archival succeeds', '' === runArchive(2));
$t->check(
    'the archive takes the previous settings and capture records the new generation',
    '{"format":4}' === (\FOGTest\ImageArchive::$rows[0]['captureSettings'] ?? null)
    && [[3, 0]] === \FOGTest\ImageArchiveManager::$captured
);
// A failed settings read keeps the archive. The row has no snapshot,
// which is a legacy archive, and the previous copy is not deleted.
\FOGTest\ImageArchiveManager::$throwSettings = true;
\FOGTest\Q::$faults = [];
$t->check(
    'a failed settings read still archives the previous copy, with no snapshot',
    '' === runArchive(2)
        && isset(\FOGTest\Ssh::$paths[$pending])
        && 1 === count(\FOGTest\ImageArchive::$rows)
        // Set to null, not left out: save() stores a column that was never
        // set as '', and a deploy of the generation cannot read '' (#3494).
        && array_key_exists('captureSettings', \FOGTest\ImageArchive::$rows[0])
        && null === \FOGTest\ImageArchive::$rows[0]['captureSettings']
        && [] === \FOGTest\Audit::$outcomes
);
// ... and the failure is logged once, with the image, the generation and
// the error, but is not an Audit outcome.
$t->check(
    'a failed settings read writes one log line naming the image, the generation and the error',
    1 === count(\FOGTest\Q::$faults)
        && false !== strpos(\FOGTest\Q::$faults[0], 'image 7 generation 2')
        && false !== strpos(\FOGTest\Q::$faults[0], 'settings read failed')
        && false !== strpos(\FOGTest\Q::$faults[0], 'without a settings snapshot')
);
\FOGTest\ImageArchiveManager::$throwSettings = false;

// 1. Setting absent, and 0: today's behavior.
foreach ([null, 0] as $setting) {
    $label = null === $setting ? 'absent' : (string)$setting;
    $error = runArchive($setting);
    $t->check(
        "setting $label: the previous copy is deleted, nothing is archived, no outcome is recorded",
        '' === $error
            && !isset(\FOGTest\Ssh::$paths[$backup])
            && !isset(\FOGTest\Ssh::$paths[$pending])
            && isset(\FOGTest\Ssh::$paths['/images/img7'])
            && [] === \FOGTest\ImageArchive::$rows
            && [] === \FOGTest\Audit::$outcomes
            && [] === preg_grep('/\.chunks/', \FOGTest\Ssh::$log)
    );
}

// 2. Setting 2: the previous copy is renamed, and one pending row is written.
$error = runArchive(2);
$t->check(
    'setting 2: the previous copy is renamed to .chunks/fog-<ID>/pending/<path>.gen<G>, not deleted',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending])
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\Audit::$outcomes
        && in_array("rename $backup -> $pending", \FOGTest\Ssh::$log, true)
        && [] === preg_grep('/^delete /', \FOGTest\Ssh::$log)
);
$t->check(
    'setting 2: one pending row, with the generation BEFORE the increment (2), the capture node (3) and the relative path',
    1 === count(\FOGTest\ImageArchive::$rows)
        && [
            'imageID' => 7,
            'generation' => 2,
            'nodeID' => 3,
            'state' => 'pending',
            'pendingPath' => '.chunks/fog-test-uuid/pending/img7.img7.gen2',
            'created' => '2030-01-01 10:00:00',
            'captureSettings' => '{"format":4}',
        ] === \FOGTest\ImageArchive::$rows[0]
);

// 3. Setting 2, and the rename into the pending folder fails.
$error = runArchive(2, [], ['rename']);
$t->check(
    'setting 2, the rename fails: the previous copy is kept beside the image, and one PARTIAL names it',
    keptAt($error, $own, 'the copy could not be moved')
);
// The pending folder cannot be made: kept too.
$error = runArchive(2, [], ['mkdir']);
$t->check(
    'setting 2, mkdir fails: the previous copy is kept, and one PARTIAL names it',
    keptAt($error, $own, 'the pending folder could not be created')
);

// 4. Setting 2, and the pending path is already there: never overwritten.
$error = runArchive(2, [$pending, $pending . '/keep']);
$t->check(
    'setting 2, the pending path exists: it is not overwritten (no rename into it), and the previous copy is kept',
    'extra' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && isset(\FOGTest\Ssh::$paths[$pending . '/keep'])
        && [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
        && keptAt($error, $own, 'a pending folder for this generation exists')
);

// 5. The row cannot be saved: the folder is put back and kept.
$error = runArchive(2, [], ['save']);
$t->check(
    'setting 2, the row cannot be saved: the folder is put back and kept, one PARTIAL with the path and the reason',
    in_array("rename $pending -> $backup", \FOGTest\Ssh::$log, true)
        && keptAt($error, $own, 'db gone')
);
$error = runArchive(2, [], ['save', 'renameBack']);
$t->check(
    'setting 2, no row, and the first rename back fails: the second one puts the folder back',
    keptAt($error, $own, 'db gone')
);

// 6. The row cannot be saved and the folder cannot be put back: the pending
// path is where the copy is, so that is the path the PARTIAL names.
$error = runArchive(2, [], ['save', 'renameBack', 'renameBack']);
$t->check(
    'setting 2, no row and no rename back: the copy stays at the pending path, and one PARTIAL names that path',
    keptAt($error, $pending, 'db gone')
);

// 7. The per-server folder is claimed by another node machine: nothing is
// archived, the copy is kept, one PARTIAL names the claim.
$owner = '/images/.chunks/fog-test-uuid/owner';
$error = runArchive(
    2,
    [],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid other-machine other-host\n"]
);
$t->check(
    'setting 2, the owner file names another machine id: the copy is kept, no rename into pending, and one PARTIAL names the claim and the other host',
    [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
        && keptAt($error, $own, 'claimed by another FOG server (other-host)')
);
// An owner file that is there but cannot be read (readFile() gives '') can
// name another machine, so it is not taken as a free folder.
$error = runArchive(2, [$owner], [], ['/etc/machine-id' => "node-machine-1\n"]);
$t->check(
    'setting 2, an owner file with a size that cannot be read: not taken as unclaimed, the copy is kept',
    keptAt($error, $own, 'claimed by another FOG server (unknown)')
);
// The owner names this machine: archived as normal.
$error = runArchive(
    2,
    [],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid node-machine-1 node-host\n"]
);
$t->check(
    'setting 2, the owner file names this machine: archived as normal, no outcome',
    '' === $error && 1 === count(\FOGTest\ImageArchive::$rows) && [] === \FOGTest\Audit::$outcomes
);
// 8. No owner file (#3494), or an empty one: no machine has claimed the
// folder yet. The copy waits there, with its row, until one does.
foreach (['no owner file' => [], 'an empty owner file' => [$owner => '']] as $label => $files) {
    $error = runArchive(2, [], [], ['/etc/machine-id' => "node-machine-1\n"] + $files);
    $t->check(
        "setting 2, $label: the previous copy waits in the pending folder, one pending row is written, the run is not PARTIAL",
        '' === $error
            && [$pending] === array_keys(\FOGTest\Ssh::$paths, 'the previous copy', true)
            && 'the new capture' === \FOGTest\Ssh::$paths['/images/img7']
            && 1 === count(\FOGTest\ImageArchive::$rows)
            && 'pending' === \FOGTest\ImageArchive::$rows[0]['state']
            && '.chunks/fog-test-uuid/pending/img7.img7.gen2' === \FOGTest\ImageArchive::$rows[0]['pendingPath']
            && [] === \FOGTest\Audit::$outcomes
    );
}

// 9. The bound: the oldest waiting copies go while nobody claimed the folder.
$old = '/images/.chunks/fog-test-uuid/pending/img7.gen0';
$unclaimed = ['/etc/machine-id' => "node-machine-1\n"];
\FOGTest\ImageArchiveManager::$old = [
    ['id' => 52, 'generation' => 2, 'broken' => false, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.img7.gen2'],
    ['id' => 53, 'generation' => 1, 'broken' => false, 'pendingPath' => 'img7'],
    ['id' => 51, 'generation' => 0, 'broken' => false, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.gen0'],
];
$error = runArchive(1, [$old], [], $unclaimed);
$t->check(
    'the bound, no owner file: image 7 on node 3, in its own folder, is asked for; with keep 1 the old folder and its row are deleted',
    '' === $error && [[7, 3, [0]]] === \FOGTest\ImageArchiveManager::$asked
        && !isset(\FOGTest\Ssh::$paths[$old]) && [51] === \FOGTest\ImageArchiveManager::$dropped
        && [] === \FOGTest\Audit::$outcomes
);
// A delete can stop part way, or the request can die in it. The row must not
// be pending by then, or the service archives what is left as a whole copy.
$t->check(
    'the bound marks the row broken, then gives the folder another name, then deletes that',
    ['broken 51', "delete $old.drop", "rename $old -> $old.drop", "delete $old.drop"]
        === array_slice(\FOGTest\Ssh::$log, (int)array_search('broken 51', \FOGTest\Ssh::$log, true), 4)
        && !isset(\FOGTest\Ssh::$paths[$old . '.drop'])
);
$t->check(
    'the bound never deletes the copy just moved there, or a path outside the pending folder',
    'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && 'the new capture' === (\FOGTest\Ssh::$paths['/images/img7'] ?? '')
);
$error = runArchive(1, [$old], ['delete'], $unclaimed);
$t->check(
    'the bound, the folder cannot be deleted: its row stays, marked broken, the new copy waits, and one PARTIAL names the folder',
    '' === $error && isset(\FOGTest\Ssh::$paths[$old . '.drop']) && [] === \FOGTest\ImageArchiveManager::$dropped
        && in_array('broken 51', \FOGTest\Ssh::$log, true)
        && 1 === count(\FOGTest\ImageArchive::$rows)
        && onePartial(['an older waiting copy was not deleted', $old . '.drop'])
);
\FOGTest\Ssh::$failMoves = ["$old -> $old.drop"];
$error = runArchive(1, [$old], [], $unclaimed);
\FOGTest\Ssh::$failMoves = [];
$t->check(
    'the bound, the folder cannot get the other name: nothing is deleted, its row stays, and one PARTIAL names the folder',
    '' === $error && 'extra' === (\FOGTest\Ssh::$paths[$old] ?? '') && [] === \FOGTest\ImageArchiveManager::$dropped
        && [] === preg_grep('#^delete .*img7\.gen0$#', \FOGTest\Ssh::$log)
        && onePartial(['an older waiting copy was not deleted', $old])
);
$error = runArchive(1, [$old]);
$t->check(
    'the bound, an owner file of this machine: nothing is deleted',
    '' === $error && isset(\FOGTest\Ssh::$paths[$old])
        && [] === preg_grep('/^broken/', \FOGTest\Ssh::$log) && [] === \FOGTest\ImageArchiveManager::$dropped
);
\FOGTest\ImageArchiveManager::$old = [];

// 10. A capture over HTTPS that also leaves .part files it cannot delete. The
// audit row keeps the first text only and cuts it at MAX_DETAIL, so the path
// of the previous copy comes first, whatever else went wrong.
\FOGTest\Task::$hash = 'a-token-hash';
\FOGTest\Ssh::$entries = array_merge(['d1p1.img'], array_map(function ($i) {
    return 'd1p' . $i . '.img.part';
}, range(1, 9)));
$error = runArchive(2, ['/images/dev-https/aabbccddeeff'], ['rename']);
$t->check(
    'upload files that stay and a previous copy that is kept: one PARTIAL, and what the audit row shows names the copy, then the files',
    '' === $error && onePartial(['is kept at ' . $own . ': ', '; Image captured; an uncommitted upload file', '/images/img7/d1p9.img.part'])
        && false !== strpos(
            substr(\FOGTest\Audit::$outcomes[0][1], 0, \FOG\Audit\Audit::MAX_DETAIL),
            'is kept at ' . $own . ': '
        )
);
$error = runArchive(null, ['/images/dev-https/aabbccddeeff'], ['delete']);
$t->check(
    'history off, upload files that stay and a previous copy that cannot be deleted: one PARTIAL, the copy first',
    '' === $error && onePartial(['an uncommitted upload file'])
        && 0 === strpos(\FOGTest\Audit::$outcomes[0][1], 'Image captured; previous copy needs manual removal: ' . $backup . '.drop; ')
);
\FOGTest\Task::$hash = '';
\FOGTest\Ssh::$entries = [];

// An owner file another machine publishes after the first look: the look
// after the move sees it, and the copy is taken out of that folder again.
\FOGTest\Ssh::$flip = $owner;
\FOGTest\Ssh::$flipSeen = false;
$error = runArchive(
    2,
    [],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid other-machine other-host\n"]
);
\FOGTest\Ssh::$flip = '';
$t->check(
    'setting 2, an owner of another machine appears after the first look: the copy is put back and kept, no row',
    keptAt($error, $own, 'claimed by another FOG server (other-host)')
);
// The machine id comes from the first file that gives one.
$error = runArchive(2, [], [], ['/etc/machine-id' => "\n", '/var/lib/dbus/machine-id' => "dbus-id\n", $owner => "test-uuid dbus-id h\n"]);
$t->check(
    'setting 2, an empty /etc/machine-id: the next file names the machine (dbus), and it matches the owner',
    '' === $error && 1 === count(\FOGTest\ImageArchive::$rows)
);
// No machine id on the node: no archive work.
$error = runArchive(2, [], [], []);
$t->check(
    'setting 2, no machine id on the node: the copy is kept, no row, one PARTIAL',
    keptAt($error, $own, 'the storage node machine id could not be read')
);
// FOG_UUID with nothing usable: no folder name, no archive work.
$error = runArchive(2, [], [], null, '+/ ');
$t->check(
    'setting 2, a FOG_UUID with no usable character: the copy is kept, no row, one PARTIAL',
    keptAt($error, $own, 'the FOG_UUID setting gives no archive folder name')
);
// The hand-off never writes the owner file.
$t->check(
    'the hand-off writes no owner file (it only reads it)',
    [] === preg_grep('/owner/', array_filter(\FOGTest\Ssh::$log, function ($l) {
        return 0 !== strpos($l, 'read ');
    }))
);

// With the archive off, a failed delete is still today's one message.
$error = runArchive(null, [], ['delete']);
$t->check(
    'setting absent, the delete fails: today\'s one PARTIAL, naming the backup path',
    '' === $error && onePartial(['previous copy needs manual removal', $backup])
);

// S5 (#2331): the image's own keep number decides, not only the global one.
// Global 0 and image keep 2: the old copy is handed to the archive.
$error = runArchive(0, [], [], null, 'test-uuid', 2);
$t->check(
    'global 0 and image keep 2: the previous copy is renamed to the pending path and one row is written',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending])
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && 1 === count(\FOGTest\ImageArchive::$rows)
);
// No global setting row at all and image keep 2: the same.
$error = runArchive(null, [], [], null, 'test-uuid', '2');
$t->check(
    'no global setting and image keep "2": the previous copy is archived',
    '' === $error && isset(\FOGTest\Ssh::$paths[$pending]) && 1 === count(\FOGTest\ImageArchive::$rows)
);
// Global 2 and image keep 0: deleted as today.
$error = runArchive(2, [], [], null, 'test-uuid', 0);
$t->check(
    'global 2 and image keep 0: the previous copy is deleted, nothing is archived',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && [] === \FOGTest\ImageArchive::$rows
        && [] === preg_grep('/\.chunks/', \FOGTest\Ssh::$log)
);
// An empty own number inherits the global setting.
$error = runArchive(2, [], [], null, 'test-uuid', '');
$t->check(
    'global 2 and an empty image keep: inherits, so the previous copy is archived',
    '' === $error && isset(\FOGTest\Ssh::$paths[$pending]) && 1 === count(\FOGTest\ImageArchive::$rows)
);
// A path can be stored with a slash in front. The service refuses a pending
// path with an empty part, so the copy would never be archived (#3494).
$error = runArchive(2, [], [], null, 'test-uuid', null, '/img7');
$t->check(
    "image path '/img7': the previous copy waits at the same pending path as for 'img7'",
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending])
        && 1 === count(\FOGTest\ImageArchive::$rows)
        && '/images/' . \FOGTest\ImageArchive::$rows[0]['pendingPath'] === $pending
);

// 11. Each rename that can fail, with the copy of an earlier capture there.
$dest = '/images/img7';
$src = '/images/dev/aabbccddeeff';
// Generation 1: the one before the image's own.
$aside = $backup . '.img7.gen1';
$start = [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy'];
ksort($start);
foreach ([
    "$backup -> $aside" => 'Unable to move the existing image aside',
    "$dest -> $backup" => 'Unable to move the existing image aside',
    "$src -> $dest" => 'Unable to move the captured image into place',
] as $move => $text) {
    \FOGTest\Ssh::$failMoves = [$move];
    $error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $start);
    \FOGTest\Ssh::$failMoves = [];
    ksort(\FOGTest\Ssh::$paths);
    $t->check(
        "the rename $move fails: the checkout says so, every folder is back at its place, and nothing was deleted",
        0 === strpos($error, $text) && $start === \FOGTest\Ssh::$paths && [] === preg_grep('/^delete /', \FOGTest\Ssh::$log)
    );
}
// The database cannot tell the generation of the kept copy. The checkout stops
// before anything moves, so FOS can report the end again (#4516). Here
// checkout() did not ask before: the copy came after its question.
foreach (['the history' => 'generation read failed', 'the images' => 'image read failed'] as $what => $why) {
    $tree = $start + [$backup . '.img7.gen0' => 'copy 0'];
    ksort($tree);
    \FOGTest\Q::$faults = [];
    \FOGTest\ImageArchiveManager::$throwHas = 'the history' === $what;
    \FOGTest\StoragePaths::$throw = 'the images' === $what ? new \PDOException($why) : null;
    $error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $tree);
    \FOGTest\ImageArchiveManager::$throwHas = false;
    \FOGTest\StoragePaths::$throw = null;
    ksort(\FOGTest\Ssh::$paths);
    $t->check(
        "a read of $what fails: the checkout says so, and nothing was moved, deleted or stored ($error)",
        0 === strpos($error, 'Unable to look up the generation of an older kept copy of the image') && $tree === \FOGTest\Ssh::$paths
            && [] === preg_grep('/^(rename|delete|mkdir) /', \FOGTest\Ssh::$log) && [] === \FOGTest\ImageArchive::$rows
    );
    $t->check(
        "...one log line names the image and the cause ($why)",
        1 === count(\FOGTest\Q::$faults) && false !== strpos(\FOGTest\Q::$faults[0], 'kept copy of image 7')
            && false !== strpos(\FOGTest\Q::$faults[0], $why)
    );
    $error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $start);
    $t->check(
        "...and the next try lands the capture and archives both copies under their own numbers ($why)",
        '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
            && 'the kept copy' === (\FOGTest\Ssh::$paths[$pending1] ?? '')
            && 'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
            && [1, 2] === array_column(\FOGTest\ImageArchive::$rows, 'generation')
    );
}
// The folder cannot be listed. That can last, so the capture lands. FOG asks
// for each name, so the number is as right as with a list.
foreach ([
    'no other copy' => [[], "$aside", 'free'],
    'a copy of generation 1' => [[$aside => 'copy 1'], $own, 'taken'],
    'only the second name of generation 1' => [["$aside.2" => 'copy 1'], $own, 'taken'],
    'a copy of generation 0' => [["$backup.img7.gen0" => 'copy 1'], $aside, 'free']
] as $what => list($more, $to, $says)) {
    \FOGTest\Q::$faults = [];
    \FOGTest\Ssh::$noList = true;
    $error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $start + $more);
    \FOGTest\Ssh::$noList = false;
    $t->check(
        "the folder cannot be listed, and $what is there: the capture lands, and the older copy gets the right number "
            . json_encode(\FOGTest\Ssh::$paths),
        '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
            && 'the kept copy' === (\FOGTest\Ssh::$paths[$to] ?? '')
            && 'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
            && [] === array_diff_assoc($more, \FOGTest\Ssh::$paths)
    );
    $t->check(
        '...and one log line says how the number was found: ' . json_encode(\FOGTest\Q::$faults),
        1 === count(\FOGTest\Q::$faults) && false !== strpos(\FOGTest\Q::$faults[0], "That number is $says")
            && false !== strpos(\FOGTest\Q::$faults[0], 'could not be listed')
    );
}
// The session ends at that question: "no such name" means nothing then.
\FOGTest\Ssh::$noList = true;
\FOGTest\Ssh::$dropAtList = '/images';
$error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $start);
\FOGTest\Ssh::$noList = false;
\FOGTest\Ssh::$dropAtList = \FOGTest\Ssh::$dropped = '';
ksort(\FOGTest\Ssh::$paths);
$t->check(
    "the session ends at that question: the checkout stops, and nothing moved ($error)",
    0 === strpos($error, 'Unable to look up the generation') && $start === \FOGTest\Ssh::$paths
);
\FOGTest\Q::$faults = [];
// The put-back fails too. The retry finds the image only at the .movetmp
// path: it is the previous copy, and it is archived as one.
\FOGTest\Ssh::$failMoves = ["$src -> $dest", "$backup -> $dest"];
runArchive(2, [], [], null, 'test-uuid', null, 'img7', $start);
\FOGTest\Ssh::$failMoves = [];
$left = \FOGTest\Ssh::$paths;
$error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $left);
$t->check(
    'the capture does not land and the image cannot be put back: nothing is deleted, and the retry lands and archives it',
    [$backup => 'the previous copy', $src => 'the new capture', $aside => 'the kept copy'] == $left
        && '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
        && 'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && 'the kept copy' === (\FOGTest\Ssh::$paths[$pending1] ?? '')
        && [1, 2] === array_column(\FOGTest\ImageArchive::$rows, 'generation')
);
// No image, and a copy of an earlier run beside it: this run did not move it.
$noImage = [$backup => 'the kept copy', $src => 'the new capture'];
\FOGTest\Ssh::$failMoves = ["$src -> $dest"];
$error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $noImage);
\FOGTest\Ssh::$failMoves = [];
$t->check(
    'the capture does not land and there was no image: the kept copy stays where it is and does not become the image',
    0 === strpos($error, 'Unable to move the captured image into place') && $noImage === \FOGTest\Ssh::$paths
);
// A retry after the capture landed: there is no capture to move.
$landed = [$dest => 'the new capture', $backup => 'the previous copy'];
$error = runArchive(2, [], [], null, 'test-uuid', null, 'img7', $landed);
$t->check(
    'a retry after the capture landed: it fails, and nothing is renamed or deleted',
    0 === strpos($error, 'Unable to move the captured image into place')
        && $landed === \FOGTest\Ssh::$paths && [] === \FOGTest\Ssh::$log
);
// The request dies before or after each step, then the checkout is retried
// until it ends by itself. Before the capture lands every copy is still
// there; the previous copy is there at all times.
$lost = [];
$runs = 0;
foreach ([null, 2] as $setting) {
    foreach ([[], [$backup => 'the kept copy'], [$aside => 'the kept copy'], [$backup => 'the kept copy', $aside => 'an older copy']] as $extra) {
        foreach ([false, true] as $after) {
            for ($at = 0; $at < 24; $at++) {
                $tree = [$dest => 'the previous copy', $src => 'the new capture'] + $extra;
                \FOGTest\Ssh::$dieAfter = $after;
                \FOGTest\Ssh::$dieAt = $at;
                $error = runArchive($setting, [], [], null, 'test-uuid', null, 'img7', $tree);
                \FOGTest\Ssh::$dieAt = -1;
                $runs++;
                $has = function ($text) {
                    return in_array($text, \FOGTest\Ssh::$paths, true);
                };
                $isIn = 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '');
                // With the history off the previous copy goes once the
                // capture landed. That is what "off" means.
                if ((!$isIn || null !== $setting) && !$has('the previous copy')
                    || (!$isIn || null !== $setting) && isset($extra[$backup]) && !$has('the kept copy')
                    || isset($extra[$aside]) && !$has($extra[$aside])
                    || !$has('the new capture')
                ) {
                    $lost[] = json_encode([$setting, array_keys($extra), $after, $at, 'died']);
                }
                if ('request died' !== $error) {
                    continue;
                }
                $error = runArchive($setting, [], [], null, 'test-uuid', null, 'img7', \FOGTest\Ssh::$paths);
                if (($isIn ? '' === $error : '' !== $error)
                    || 'the new capture' !== (\FOGTest\Ssh::$paths[$dest] ?? '')
                    || (null !== $setting && !$has('the previous copy'))
                    || (null !== $setting && isset($extra[$backup]) && !$has('the kept copy'))
                    || isset($extra[$aside]) && !$has($extra[$aside])
                ) {
                    $lost[] = json_encode([$setting, array_keys($extra), $after, $at, 'retried', $error]);
                }
            }
        }
    }
}
$t->check("the request dies at any step, and a retry: no copy is lost in $runs runs (" . implode(' ', $lost) . ')', [] === $lost);
// The capture landed and the request died before the end. The next capture
// finds the copy at .movetmp, and one of generation 1. So that one is of
// generation 2, and so is the image: one of the two stays beside the image.
$all = [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy', $aside => 'an older copy'];
$error = runArchive(5, [], [], null, 'test-uuid', null, 'img7', $all);
$t->check(
    'a request that died left its copy: the capture lands, each copy is there once, and the one the history cannot take is named',
    '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
        && [$pending1 => 'an older copy', $pending => 'the kept copy', $own => 'the previous copy']
            == array_diff_key(\FOGTest\Ssh::$paths, [$dest => 1, dirname($pending) => 1])
        && onePartial(['is kept at ' . $own . ': a pending folder for this generation exists. FOG tries again at the next capture'])
);
// History off: a delete that cannot end stops the next capture before it moves
// anything, so the copies do not pile up.
$stuck = [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy', $backup . '.drop' => 'a part'];
$error = runArchive(null, [], ['delete'], null, 'test-uuid', null, 'img7', $stuck);
$t->check(
    'history off, an earlier delete that still cannot end: the error names that copy, and nothing is moved',
    "Unable to delete an older kept copy of the image: $backup.drop" === $error && $stuck === \FOGTest\Ssh::$paths
);
$error = runArchive(null, [], [], null, 'test-uuid', null, 'img7', $all);
$t->check(
    'history off: the previous copy and the one at .movetmp go after the landing, the one kept earlier stays and is named once',
    '' === $error && [$dest => 'the new capture', $aside => 'an older copy'] == \FOGTest\Ssh::$paths
        && onePartial(['1 older kept copies stay, the first at ' . $aside])
        && array_search("rename $src -> $dest", \FOGTest\Ssh::$log, true) < array_search("rename $backup -> $backup.drop", \FOGTest\Ssh::$log, true)
);

// 12. The generation has a row, and a path that its column would cut.
$error = runArchive(2, [], ['taken']);
$t->check(
    'the history already has the generation: its row is not written over, and the copy is put back and kept',
    keptAt($error, $own, 'the history already has this generation')
);
// The insert fails and the copy cannot be put back: in the pending folder the
// row of the other copy would make the sweep take this one for settled.
\FOGTest\ImageArchiveManager::$has = [2];
$error = runArchive(2, [], ['taken', 'renameBack', 'renameBack']);
\FOGTest\ImageArchiveManager::$has = [];
$t->check(
    'the history has the generation: the copy is not moved into the pending folder at all',
    keptAt($error, $own, 'the history already has this generation')
        && [] === preg_grep('#-> .*/pending/#', \FOGTest\Ssh::$log)
);
$room = \FOG\Items\ImageArchive::PENDING_PATH_LENGTH - strlen('.chunks/fog-test-uuid/pending/' . '.img7.gen2');
foreach ([0 => true, 1 => false] as $over => $fits) {
    $path = str_repeat('é', $room + $over);
    $error = runArchive(2, [], [], null, 'test-uuid', null, $path);
    $t->check(
        'a pending path ' . ($fits ? 'of exactly the column length: archived' : 'one character too long: refused before the move, and kept'),
        '' === $error && ($fits
            ? 1 === count(\FOGTest\ImageArchive::$rows) && [] === \FOGTest\Audit::$outcomes
            : [] === \FOGTest\ImageArchive::$rows && [] === preg_grep('#-> .*/pending/#', \FOGTest\Ssh::$log)
                && 'the previous copy' === (\FOGTest\Ssh::$paths["/images/$path.movetmp.img7.gen2"] ?? '')
                && onePartial(['is kept at', 'too long for the history. Shorten the image path, or set Generations to keep to 0. A shorter path is for new captures only: FOG does not move the existing folder'])
                && false === strpos(\FOGTest\Audit::$outcomes[0][1], 'tries again'))
    );
}

// 13. The owner file names another machine, and the lookup of it fails.
\FOGTest\Ssh::$dropped = '/owner';
\FOGTest\ImageArchiveManager::$old = [
    ['id' => 51, 'generation' => 0, 'broken' => false, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.gen0']
];
$error = runArchive(
    1,
    [$older = '/images/.chunks/fog-test-uuid/pending/img7.gen0'],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid other-machine other-host\n"]
);
\FOGTest\Ssh::$dropped = '';
$t->check(
    'the owner file cannot be looked up: the folder counts as claimed, the copy is kept, no waiting copy is deleted',
    keptAt($error, $own, 'claimed by another FOG server')
        && isset(\FOGTest\Ssh::$paths[$older]) && [] === preg_grep('/^broken/', \FOGTest\Ssh::$log)
);
\FOGTest\ImageArchiveManager::$old = [];

// 15. The copies kept beside the image. $kept(1, 0) is the tree of a capture
// with those generations kept.
$kept = function (...$gens) use ($dest, $src, $backup) {
    $tree = [$dest => 'the previous copy', $src => 'the new capture'];
    foreach ($gens as $gen) {
        $tree[$backup . '.img7.gen' . $gen] = 'copy ' . $gen;
    }
    return $tree;
};
$beside = function () use ($backup) {
    $out = [];
    foreach (\FOGTest\Ssh::$paths as $path => $text) {
        if (0 === strpos($path, $backup)) {
            $out[substr($path, strlen($backup))] = $text;
        }
    }
    ksort($out);
    return $out;
};
$error = runArchive(5, [], ['rename'], null, 'test-uuid', null, 'img7', $kept(1, 0));
$t->check(
    'keep 5, the archive refuses each time: every copy is kept, each with its generation',
    '' === $error && ['.img7.gen0' => 'copy 0', '.img7.gen1' => 'copy 1', '.img7.gen2' => 'the previous copy'] === $beside()
        && onePartial(['is kept at ' . $own . ': ', '; Image captured; older kept copies were not archived. FOG tries again at the next capture. The first is at ' . $backup . '.img7.gen0: '])
);
$error = runArchive(2, [], ['rename'], null, 'test-uuid', null, 'img7', $kept(1, 0));
$t->check(
    'keep 2: only the oldest goes, and only after the capture landed',
    '' === $error && ['.img7.gen1' => 'copy 1', '.img7.gen2' => 'the previous copy'] === $beside()
        && array_search("rename $src -> $dest", \FOGTest\Ssh::$log, true)
            < array_search("rename $backup.img7.gen0 -> $backup.img7.gen0.drop", \FOGTest\Ssh::$log, true)
);
$start = $kept(1, 0);
\FOGTest\Ssh::$failMoves = ["$src -> $dest"];
runArchive(1, [], ['rename'], null, 'test-uuid', null, 'img7', $start);
\FOGTest\Ssh::$failMoves = [];
$t->check('keep 1, the capture does not land: no kept copy is deleted', $start == \FOGTest\Ssh::$paths);
\FOGTest\Q::$faults = [];
$error = runArchive(5, [], [], null, 'test-uuid', null, 'img7', $kept(1, 0));
$t->check(
    'the archive works again: the kept copies go in with their own generation, the oldest first',
    '' === $error && [] === $beside() && [] === \FOGTest\Audit::$outcomes
        && [0, 1, 2] === array_column(\FOGTest\ImageArchive::$rows, 'generation')
        && 'copy 1' === (\FOGTest\Ssh::$paths[$pending1] ?? '')
);
$t->check(
    '...and the log names each copy that went in without its capture settings: the two older ones',
    2 === count(\FOGTest\Q::$faults)
        && 0 === strpos(\FOGTest\Q::$faults[0], 'Image 7 generation 0 was archived late, without its capture settings.')
        && 0 === strpos(\FOGTest\Q::$faults[1], 'Image 7 generation 1 was archived late')
);
\FOGTest\Q::$faults = [];
$error = runArchive(5, [], ['save'], null, 'test-uuid', null, 'img7', $kept(1, 0));
$t->check(
    '...and names none when the row was not saved',
    '' === $error && ['.img7.gen0' => 'copy 0', '.img7.gen1' => 'copy 1', '.img7.gen2' => 'the previous copy'] === $beside()
        && [] === \FOGTest\Q::$faults
);
\FOGTest\ImageArchiveManager::$old = [
    ['id' => 61, 'generation' => 1, 'broken' => false, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.img7.gen1']
];
$error = runArchive(2, [], ['rename'], null, 'test-uuid', null, 'img7', $kept(0) + [$pending1 => 'waits']);
$t->check(
    'a waiting copy and a kept one count together: with keep 2 the older one goes',
    '' === $error && ['.img7.gen2' => 'the previous copy'] === $beside() && 'waits' === (\FOGTest\Ssh::$paths[$pending1] ?? '')
);
\FOGTest\ImageArchiveManager::$old = [];
// Names that are not a copy of this image, or not its own folder.
$others = [
    $backup . '.img7.gen1x' => 'a', $backup . '.img7.gen' => 'b', '/images/img70.movetmp.img7.gen0' => 'c',
    $backup . '.img7.gen0' => 'd', $backup . '.img7.gen9' => 'e', $backup . '.img70.gen0' => 'f', $backup . '.gen0' => 'g'
];
\FOGTest\Image::$folders = ['img7.movetmp.img7.gen0'];
$error = runArchive(1, [], ['rename'], null, 'test-uuid', null, 'img7', $kept() + $others);
\FOGTest\Image::$folders = [];
$t->check(
    'the folder and the copy of another image, a longer name and a later generation: none is touched',
    '' === $error && [] === array_diff_assoc($others, \FOGTest\Ssh::$paths)
        && [] === preg_grep('/^(delete|rename) .*(gen1x|gen |img70|gen0|gen9)/', \FOGTest\Ssh::$log)
);
\FOGTest\Ssh::$noList = true;
$error = runArchive(1, [], ['rename'], null, 'test-uuid', null, 'img7', $kept(1));
\FOGTest\Ssh::$noList = false;
$t->check(
    'the folder cannot be listed: nothing is deleted, and the run says so',
    '' === $error && ['.img7.gen1' => 'copy 1', '.img7.gen2' => 'the previous copy'] === $beside() && onePartial(['could not be listed'])
);
// An empty previous folder is no copy: the capture removes it.
$error = runArchive(1, [], [], null, 'test-uuid', null, 'img7', [$dest => '', $src => 'the new capture', $aside => 'copy 1']);
$t->check(
    'an empty previous folder: removed, not archived, and it does not count against the keep number',
    '' === $error && [1] === array_column(\FOGTest\ImageArchive::$rows, 'generation') && [] === $beside()
        && !isset(\FOGTest\Ssh::$paths[$pending])
);
$error = runArchive(1, [], ['rename'], null, 'test-uuid', null, 'img7', [$dest => '', $src => 'the new capture', $aside => 'copy 1']);
$t->check('...so a kept copy stays', '' === $error && ['.img7.gen1' => 'copy 1'] === $beside());

// The service claims the folder between two rows, and between the mark and
// the rename: that copy goes back to pending, and the rest stay.
$rows = $tree = [];
foreach ([0, 1] as $gen) {
    $rel = '.chunks/fog-test-uuid/pending/img7.img7.gen' . $gen;
    $rows[] = ['id' => 70 + $gen, 'generation' => $gen, 'broken' => false, 'pendingPath' => $rel];
    $tree['/images/' . $rel] = 'waits ' . $gen;
}
\FOGTest\ImageArchiveManager::$old = $rows;
\FOGTest\ImageArchiveManager::$onBroken = function ($id) use ($owner) {
    if (71 === $id) {
        \FOGTest\Ssh::$files[$owner] = "test-uuid node-machine-1 node-host\n";
    }
};
$error = runArchive(1, [], [], $unclaimed, 'test-uuid', null, 'img7', $kept() + $tree);
\FOGTest\ImageArchiveManager::$onBroken = null;
$t->check(
    'the service claims the folder at the second row: only the first copy went, and the second is pending and whole',
    '' === $error && [70] === \FOGTest\ImageArchiveManager::$dropped && [71] === \FOGTest\ImageArchiveManager::$back
        && !isset(\FOGTest\Ssh::$paths['/images/' . $rows[0]['pendingPath']])
        && 'waits 1' === (\FOGTest\Ssh::$paths['/images/' . $rows[1]['pendingPath']] ?? '')
);
// A broken row whose copy is there counts, the oldest first. One whose copy is
// gone does not.
$rows[0]['broken'] = $rows[1]['broken'] = true;
\FOGTest\ImageArchiveManager::$old = $rows;
$error = runArchive(2, [], [], $unclaimed, 'test-uuid', null, 'img7', $kept() + $tree);
$t->check(
    'broken rows with a copy count too: with keep 2 the oldest goes',
    '' === $error && [70] === \FOGTest\ImageArchiveManager::$dropped
        && 'waits 1' === (\FOGTest\Ssh::$paths['/images/' . $rows[1]['pendingPath']] ?? '')
);
unset($tree['/images/' . $rows[1]['pendingPath']]);
$error = runArchive(2, [], [], $unclaimed, 'test-uuid', null, 'img7', $kept() + $tree);
$t->check(
    'a broken row whose copy is gone does not count, so the older copy stays',
    '' === $error && [] === \FOGTest\ImageArchiveManager::$dropped
        && 'waits 0' === (\FOGTest\Ssh::$paths['/images/' . $rows[0]['pendingPath']] ?? '')
);

// Two pending rows whose folder is gone (#3494): only what is there counts.
$rows[0]['broken'] = $rows[1]['broken'] = false;
\FOGTest\ImageArchiveManager::$old = $rows;
$error = runArchive(2, [], ['rename'], $unclaimed, 'test-uuid', null, 'img7', $kept(0));
$t->check(
    'keep 2, two pending rows with no folder: the one copy beside the image stays, and the rows are left to the service',
    '' === $error && ['.img7.gen0' => 'copy 0', '.img7.gen2' => 'the previous copy'] === $beside()
        && [] === \FOGTest\ImageArchiveManager::$dropped && [] === preg_grep('/^broken/', \FOGTest\Ssh::$log)
);
\FOGTest\ImageArchiveManager::$old = [];

// A copy that stays in the pending folder is not tried again, so no text
// says so (#3494).
$error = runArchive(2, [], ['save', 'renameBack', 'renameBack']);
$t->check(
    'the copy cannot be put back beside the image: the text names the pending folder, and promises nothing',
    '' === $error && onePartial(['is in the pending folder at ' . $pending . ': db gone'])
        && false === strpos(\FOGTest\Audit::$outcomes[0][1], 'tries again')
);
$error = runArchive(2, [], ['save', 'renameBack', 'renameBack'], null, 'test-uuid', null, 'img7', $kept(1));
$t->check(
    '...nor for an older copy',
    '' === $error && onePartial(['an older copy was not archived and is in the pending folder at ' . $pending1 . ': db gone'])
        && 'the previous copy' === (\FOGTest\Ssh::$paths[$own] ?? '')
);

// An image path that is there from before the length check: 245 bytes, so
// .movetmp fits and no longer name does. In two-byte letters, so that the
// pending path is still short enough for its column.
\FOGTest\Ssh::$nameMax = 255;
$long = 'x' . str_repeat('é', 122);
$twice = function ($keep, array $fail) use ($long, $src) {
    $out = [];
    $tree = ["/images/$long" => 'capture 1', $src => 'capture 2'];
    foreach ([3, 4] as $next) {
        $error = runArchive($keep, [], $fail, null, 'test-uuid', null, $long, $tree);
        $out[] = [$error, \FOGTest\Audit::$outcomes[0][1] ?? '', \FOGTest\Ssh::$paths];
        $tree = \FOGTest\Ssh::$paths + [$src => 'capture ' . $next];
    }
    return $out;
};
list($one, $two) = $twice(0, []);
$t->check(
    'a folder name of 245 bytes, history off, two captures: both land, and the replaced copy is deleted where it is',
    ['', '', ["/images/$long" => 'capture 2']] === $one && ['', '', ["/images/$long" => 'capture 3']] === $two
);
$error = runArchive(0, [], [], null, 'test-uuid', null, $long, ["/images/$long.movetmp" => 'x', "/images/$long" => 'y', $src => 'z']);
$t->check(
    '...and a copy that an ended request left goes too',
    '' === $error && ["/images/$long" => 'z'] === \FOGTest\Ssh::$paths
);
list($one) = $twice(2, ['rename']);
$start = $one[2] + [$src => 'capture 3'];
$error = runArchive(2, [], [], null, 'test-uuid', null, $long, $start);
$t->check(
    'the same name, keep 2, the archive refuses: the copy stays at .movetmp, and the next capture stops before it moves anything',
    '' === $one[0] && 'capture 1' === ($one[2]["/images/$long.movetmp"] ?? '')
        && false !== strpos(
            $one[1],
            "is kept at /images/$long.movetmp: the copy could not be moved. Shorten the image path, or set Generations to keep to 0. A shorter path is for new captures only: FOG does not move the existing folder"
        )
        && false !== strpos($error, "/images/$long.movetmp is there. Nothing was moved. Shorten the image path, or set Generations to keep to 0. A shorter path is for new captures only: FOG does not move the existing folder.")
        && $start === \FOGTest\Ssh::$paths && [] === preg_grep('/^(delete|rename)/', \FOGTest\Ssh::$log)
);
$error = runArchive(2, [], [], null, 'test-uuid', 0, $long, $start);
$t->check(
    '...and with Generations to keep at 0 the retry of that capture lands',
    '' === $error && ["/images/$long" => 'capture 3'] === array_diff_key(\FOGTest\Ssh::$paths, ['/images/.chunks/fog-test-uuid/pending' => 1])
);
// The bound: no room for the other name, so the row goes before the folder.
\FOGTest\ImageArchiveManager::$old = [
    ['id' => 81, 'generation' => 0, 'broken' => false, 'pendingPath' => ".chunks/fog-test-uuid/pending/$long.img7.gen0"]
];
$tree = ["/images/$long" => 'capture 1', $src => 'capture 2', "/images/.chunks/fog-test-uuid/pending/$long.img7.gen0" => 'capture 0'];
runArchive(1, [], ['delete'], $unclaimed, 'test-uuid', null, $long, $tree);
$t->check(
    '...a waiting copy with such a name whose delete stops part way has no row any more, so it is never archived',
    [81] === array_values(array_unique(\FOGTest\ImageArchiveManager::$dropped)) && onePartial(['an older waiting copy was not deleted: '])
);
\FOGTest\ImageArchiveManager::$old = [];
// With no room for a second copy, one that holds a kept copy of another image
// stops the capture (#3781): the delete was the only way to make room.
\FOGTest\Image::$holding = ["/images/$long.movetmp"];
$tree = ["/images/$long.movetmp" => 'x', "/images/$long" => 'y', $src => 'z'];
$error = runArchive(0, [], [], null, 'test-uuid', null, $long, $tree);
$t->check(
    "...and one that holds a kept copy of another image stops the capture, history off ($error)",
    $tree === \FOGTest\Ssh::$paths && false !== strpos(
        $error,
        "/images/$long.movetmp must stay: /images/$long.movetmp/x.movetmp.img9.gen1 is a kept copy of image other. Nothing was moved. "
    )
);
\FOGTest\Ssh::$nameMax = 0;

// What an earlier delete left at the .drop name holds one (#3781): it stays,
// and so does the previous copy, which goes to that name for its delete. The
// capture lands all the same.
\FOGTest\Image::$holding = [$backup . '.drop'];
$tree = [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy', $backup . '.drop' => 'a part'];
$error = runArchive(0, [], [], null, 'test-uuid', null, 'img7', $tree);
$t->check(
    "history off, a leftover that holds a kept copy of another image stays, and the capture lands ($error)",
    '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
        && 'a part' === (\FOGTest\Ssh::$paths[$backup . '.drop'] ?? '')
        && 'the previous copy' === (\FOGTest\Ssh::$paths[$backup] ?? '')
        && onePartial(["previous copy stays at $backup: $backup.drop/x.movetmp.img9.gen1 is a kept copy of image other"])
);
// The bound: a waiting copy that holds one, or whose .drop leftover does, is
// not marked broken. Nor does the leftover of a broken one go.
$held = '.chunks/fog-test-uuid/pending/img7.img7.gen0';
foreach ([
    'that holds' => [["/images/$held"], false, "/images/$held"],
    'with a leftover that holds' => [["/images/$held", "/images/$held.drop"], false, "/images/$held.drop"],
    'that is gone, with a leftover that holds' => [["/images/$held.drop"], true, "/images/$held.drop"],
] as $what => list($there, $broken, $holds)) {
    \FOGTest\Image::$holding = [$holds];
    \FOGTest\ImageArchiveManager::$old = [['id' => 91, 'generation' => 0, 'broken' => $broken, 'pendingPath' => $held]];
    $error = runArchive(1, $there, [], $unclaimed);
    $t->check(
        "keep 1, a waiting copy $what a kept copy of another image: all stays, with the row ($error)",
        '' === $error && [] === array_diff($there, array_keys(\FOGTest\Ssh::$paths))
            && [] === \FOGTest\ImageArchiveManager::$dropped && [] === preg_grep('/^broken/', \FOGTest\Ssh::$log)
            && onePartial(["an older waiting copy stays at $there[0]: $holds/x.movetmp.img9.gen1 is a kept copy of image other"])
    );
}
\FOGTest\Image::$holding = [];
\FOGTest\ImageArchiveManager::$old = [];

$t->finish();
