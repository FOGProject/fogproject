<?php
/**
 * The capture hands the replaced generation to the archive tier (#2331, S1).
 *
 * With IMAGEARCHIVEGENERATIONS above 0, TaskQueue::_moveUpload() renames the
 * previous copy (<path>.movetmp) to <ftppath>/.chunks/pending/<path>.gen<G>
 * instead of deleting it, and writes an imageArchive row. G is the generation
 * BEFORE the capture's own increment. With the setting absent or 0 the
 * previous copy is deleted, as before.
 *
 * This runs the REAL TaskQueue::_moveUpload() (lifted into a class whose
 * collaborators are doubles: the SSH session, the archive row, the manifest
 * and verification managers, the audit writer). It pins:
 *
 *  1. Setting absent: the previous copy is deleted and no row is written.
 *  2. Setting 2: the previous copy is renamed to the pending path, and one
 *     `pending` row is written, with the old generation, the node the
 *     capture wrote to and the relative path.
 *  3. Setting 2 and the rename fails: the previous copy is deleted, the run
 *     is marked PARTIAL naming the archive step, the capture does not fail,
 *     and no row is written.
 *  4. Setting 2 and the pending path exists: it is not overwritten; the same
 *     fallback as 3.
 *  5. Setting 2 and the row cannot be saved: the folder is put back and then
 *     deleted, with the same fallback as 3.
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

$queue = dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php';

// The doubles live in a namespace of their own, so the lifted method
// resolves Audit, Image, ImageArchive and the managers to them.
eval(
    'namespace FOGTest;'
    . 'class Audit extends \FOG\Audit\Audit {'
    . '  public static $outcomes = [];'
    . '  public static function markOutcome($outcome, $detail = "") { self::$outcomes[] = [$outcome, $detail]; }'
    . '}'
    . 'class Image {'
    . '  public static function parseSectorSize($dump) { return 0; }'
    . '}'
    . 'class ImageManifestFileManager {'
    . '  public function purgeOlder($imageID, $generation) { }'
    . '}'
    . 'class ImageVerificationManager {'
    . '  public function markDue($imageID, $nodeID) { }'
    . '}'
    // The archive row: every set() is kept, and save() can be made to throw.
    . 'class ImageArchive {'
    . '  public static $rows = []; public static $throw = false;'
    . '  public $d = [];'
    . '  public function set($k, $v) { $this->d[$k] = $v; return $this; }'
    . '  public function save() {'
    . '    if (self::$throw) { throw new \RuntimeException("db gone"); }'
    . '    self::$rows[] = $this->d; return $this;'
    . '  }'
    . '}'
    . 'class Row {'
    . '  public $d;'
    . '  public function __construct(array $d) { $this->d = $d; }'
    . '  public function get($k) { return $this->d[$k] ?? ""; }'
    . '  public function set($k, $v) { $this->d[$k] = $v; return $this; }'
    . '  public function save() { return true; }'
    . '  public function sshPort() { return 22; }'
    . '}'
    . 'class Task {'
    . '  public function isCapture() { return true; }'
    . '}'
    // A small file tree: $paths is the set of paths that exist. A rename
    // moves one, and can be made to fail when it targets the pending folder.
    . 'class Ssh {'
    . '  public static $paths = []; public static $log = [];'
    . '  public static $failPendingRename = false; public static $failMkdir = false;'
    . '  public $username; public $password; public $host;'
    . '  public function connect($a, $port) { return true; }'
    . '  public function exists($p) { return isset(self::$paths[$p]); }'
    . '  public function delete($p) { self::$log[] = "delete $p"; unset(self::$paths[$p]); return true; }'
    . '  public function sftp_mkdir($p, $m = 0777, $r = false) {'
    . '    self::$log[] = "mkdir $p";'
    . '    if (self::$failMkdir) { return false; }'
    . '    self::$paths[$p] = true; return true;'
    . '  }'
    . '  public function sftp_rename($a, $b) {'
    . '    self::$log[] = "rename $a -> $b";'
    . '    if (self::$failPendingRename && false !== strpos($b, "/.chunks/pending/")) { return false; }'
    . '    unset(self::$paths[$a]); self::$paths[$b] = true; return true;'
    . '  }'
    . '  public function sftp_chmod($p, $m) { return true; }'
    . '  public function readFile($p) { return ""; }'
    . '  public function size($p) { return 0; }'
    . '  public function disconnect() { }'
    . '}'
    . 'class Q {'
    . '  public static $settings = [];'
    . '  public static $FOGSSH; public static $Host;'
    . '  public $Task; public $Image; public $StorageNode;'
    . '  public static function getSetting($k) { return self::$settings[$k] ?? ""; }'
    . '  public static function hasRequestParam($k) { return true; }'
    . '  public static function requestParam($k) { return "aa:bb:cc:dd:ee:ff"; }'
    . '  public static function niceDate() { return new \DateTime("2030-01-01 10:00:00"); }'
    . FogTestHarness::liftMethod($queue, '_moveUpload')
    // The test calls the private method through this.
    . '  public function run() { $this->_moveUpload(); }'
    . '}'
);

/**
 * Runs the real _moveUpload() for a capture of image 7 (generation 2, path
 * img7) to node 3, with the old copy on disk.
 *
 * @param mixed $setting     The IMAGEARCHIVEGENERATIONS value, null for none.
 * @param array $extraPaths  Paths that exist before the run.
 * @param bool  $failRename  True when a rename into the pending folder fails.
 * @param bool  $failMkdir   True when the pending folder cannot be made.
 * @param bool  $failSave    True when the archive row cannot be saved.
 *
 * @return string The exception message ('' for none).
 */
function runArchive($setting, array $extraPaths = [], $failRename = false, $failMkdir = false, $failSave = false)
{
    \FOGTest\Audit::$outcomes = [];
    \FOGTest\ImageArchive::$rows = [];
    \FOGTest\ImageArchive::$throw = $failSave;
    \FOGTest\Ssh::$log = [];
    \FOGTest\Ssh::$failPendingRename = $failRename;
    \FOGTest\Ssh::$failMkdir = $failMkdir;
    \FOGTest\Ssh::$paths = array_fill_keys(
        array_merge(['/images/img7', '/images/dev/aabbccddeeff'], $extraPaths),
        true
    );
    \FOGTest\Q::$settings = null === $setting ? [] : ['IMAGEARCHIVEGENERATIONS' => (string)$setting];
    \FOGTest\Q::$FOGSSH = new \FOGTest\Ssh();
    \FOGTest\Q::$Host = new \FOGTest\Row(['archID' => 0]);
    $q = new \FOGTest\Q();
    $q->Task = new \FOGTest\Task();
    $q->Image = new \FOGTest\Row(['id' => 7, 'generation' => 2, 'path' => 'img7', 'format' => 0]);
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

$backup = '/images/img7.movetmp';
$pending = '/images/.chunks/pending/img7.gen2';
$t = new FogChecks();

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
    'setting 2: the previous copy is renamed to .chunks/pending/<path>.gen<G>, not deleted',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending])
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\Audit::$outcomes
        && in_array("rename $backup -> $pending", \FOGTest\Ssh::$log, true)
        && [] === preg_grep('/^delete .*movetmp$/', array_slice(\FOGTest\Ssh::$log, 1))
);
$t->check(
    'setting 2: one pending row, with the generation BEFORE the increment (2), the capture node (3) and the relative path',
    1 === count(\FOGTest\ImageArchive::$rows)
        && [
            'imageID' => 7,
            'generation' => 2,
            'nodeID' => 3,
            'state' => 'pending',
            'pendingPath' => '.chunks/pending/img7.gen2',
            'created' => '2030-01-01 10:00:00',
        ] === \FOGTest\ImageArchive::$rows[0]
);

// 3. Setting 2, and the rename into the pending folder fails.
$error = runArchive(2, [], true);
$t->check(
    'setting 2, the rename fails: the previous copy is deleted, the capture does not fail, no row',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\ImageArchive::$rows
);
$t->check(
    'setting 2, the rename fails: the run is marked PARTIAL, naming the archive step',
    1 === count(\FOGTest\Audit::$outcomes)
        && 'partial' === \FOGTest\Audit::$outcomes[0][0]
        && false !== strpos(\FOGTest\Audit::$outcomes[0][1], 'not archived')
);

// The pending folder cannot be made: the same fallback.
$error = runArchive(2, [], false, true);
$t->check(
    'setting 2, mkdir fails: the previous copy is deleted, PARTIAL is recorded, no row, the capture does not fail',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && [] === \FOGTest\ImageArchive::$rows
        && 1 === count(\FOGTest\Audit::$outcomes)
        && 'partial' === \FOGTest\Audit::$outcomes[0][0]
        && false !== strpos(\FOGTest\Audit::$outcomes[0][1], 'not archived')
);

// 4. Setting 2, and the pending path is already there: never overwritten.
$error = runArchive(2, [$pending, $pending . '/keep']);
$t->check(
    'setting 2, the pending path exists: it is not overwritten (no rename into it), the previous copy is deleted',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending . '/keep'])
        && [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && [] === \FOGTest\ImageArchive::$rows
);
$t->check(
    'setting 2, the pending path exists: the run is marked PARTIAL, naming the archive step',
    1 === count(\FOGTest\Audit::$outcomes)
        && 'partial' === \FOGTest\Audit::$outcomes[0][0]
        && false !== strpos(\FOGTest\Audit::$outcomes[0][1], 'not archived')
);

// 5. The row cannot be saved: the folder is put back, then deleted.
$error = runArchive(2, [], false, false, true);
$t->check(
    'setting 2, the row cannot be saved: the folder is put back and deleted, PARTIAL is recorded, the capture does not fail',
    '' === $error
        && in_array("rename $pending -> $backup", \FOGTest\Ssh::$log, true)
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && 1 === count(\FOGTest\Audit::$outcomes)
        && false !== strpos(\FOGTest\Audit::$outcomes[0][1], 'db gone')
);

$t->finish();
