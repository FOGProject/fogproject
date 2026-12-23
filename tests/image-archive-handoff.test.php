<?php
/**
 * The capture hands the replaced generation to the archive tier (#2331, S1).
 *
 * With IMAGEARCHIVEGENERATIONS above 0, TaskQueue::_moveUpload() renames the
 * previous copy (<path>.movetmp) to <ftppath>/.chunks/fog-<ID>/pending/<path>.gen<G>
 * instead of deleting it, and writes an imageArchive row. G is the generation
 * BEFORE the capture's own increment. With the setting absent or 0 the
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
 *  3. Setting 2 and the rename fails: the previous copy is deleted, the run
 *     is marked PARTIAL naming the archive step, the capture does not fail,
 *     and no row is written.
 *  4. Setting 2 and the pending path exists: it is not overwritten; the same
 *     fallback as 3.
 *  5. Setting 2 and the row cannot be saved: the folder is put back and then
 *     deleted, with the same fallback as 3.
 *  6. Setting 2, the row cannot be saved and the folder cannot be put back:
 *     the copy at the pending path is deleted, and ONE PARTIAL names it.
 *  7. Setting 2, the rename fails and the delete fails: ONE PARTIAL, naming
 *     the leftover and the archive step.
 *  8. Setting 2, and the owner file of the per-server folder names another
 *     machine id than the node's: the previous copy is deleted, ONE PARTIAL
 *     names the claim, no row. The node's id is read over the SFTP session
 *     (/etc/machine-id, else /var/lib/dbus/machine-id, else /etc/hostname);
 *     the hand-off never writes the owner file. An owner that names this
 *     machine archives as normal. No FOG_UUID folder name, or no machine id:
 *     the same fallback.
 *  9. Setting 2, and no owner file (#2857): the node service has not claimed
 *     the folder, so the previous copy is deleted, ONE PARTIAL says the node
 *     has not claimed its archive folder yet, and no pending folder or row is
 *     made.
 * 10. Setting 2, and the settings snapshot cannot be read: the archive is
 *     kept with no snapshot, no Audit outcome is recorded, and one log line
 *     names the image, the generation and the error.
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
    . 'class ImageArchiveManager {'
    . '  public static $captured = [];'
    . '  public static $throwSettings = false;'
    . '  public function capturedSettings(int $imageID, int $generation): ?string {'
    . '    if (self::$throwSettings) { throw new \\RuntimeException("settings read failed"); }'
    . '    return 7 === $imageID && 2 === $generation ? "{\"format\":4}" : null;'
    . '  }'
    . '  public function recordCaptureSettings($image): void {'
    . '    self::$captured[] = [$image->get("generation"), $image->get("format")];'
    . '  }'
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
    // _moveUpload() asks whether this is a storage node install: it is not.
    . 'class NodeWrites {'
    . '  public static function active() { return false; }'
    . '}'
    . 'class Task {'
    . '  public function isCapture() { return true; }'
    . '  public function get($k) { return ""; }'
    . '}'
    // A small file tree: $paths is the set of paths that exist. A rename
    // moves one. The $fail* flags make one step fail: a rename into the
    // pending folder, a rename back out of it, a mkdir, or the delete of a
    // path that exists (the delete of one that does not is a success, as in
    // FOGSSH::delete()).
    . 'class Ssh {'
    . '  public static $paths = []; public static $log = []; public static $files = [];'
    . '  public static $failPendingRename = false; public static $failRenameBack = false;'
    . '  public static $failMkdir = false; public static $failDelete = false;'
    . '  public $username; public $password; public $host;'
    . '  public function connect($a, $port) { return true; }'
    . '  public function captureDestinationExists($root, $imagePath) { return $this->exists($root . "/" . $imagePath); }'
    // $flip: a path that does not exist on its first look and does after, as
    // an owner file another machine publishes between two reads (#2857).
    . '  public static $flip = ""; public static $flipSeen = false;'
    . '  public function exists($p) {'
    . '    if ("" !== self::$flip && $p === self::$flip && !self::$flipSeen) { self::$flipSeen = true; return false; }'
    . '    return isset(self::$paths[$p]) || isset(self::$files[$p]);'
    . '  }'
    . '  public function delete($p) {'
    . '    self::$log[] = "delete $p";'
    . '    if (self::$failDelete && isset(self::$paths[$p])) { return false; }'
    . '    unset(self::$paths[$p]); return true;'
    . '  }'
    . '  public function sftp_mkdir($p, $m = 0777, $r = false) {'
    . '    self::$log[] = "mkdir $p";'
    . '    if (self::$failMkdir) { return false; }'
    . '    self::$paths[$p] = true; return true;'
    . '  }'
    . '  public function sftp_rename($a, $b) {'
    . '    self::$log[] = "rename $a -> $b";'
    . '    if (self::$failPendingRename && false !== strpos($b, "/pending/")) { return false; }'
    . '    if (self::$failRenameBack && false !== strpos($a, "/pending/")) { return false; }'
    . '    unset(self::$paths[$a]); self::$paths[$b] = true; return true;'
    . '  }'
    . '  public function sftp_chmod($p, $m) { return true; }'
    . '  public function readFile($p) { self::$log[] = "read $p"; return self::$files[$p] ?? ""; }'
    . '  public function size($p) { return 0; }'
    . '  public function disconnect() { }'
    . '}'
    . 'class Q {'
    . '  public static $settings = []; public static $faults = [];'
    . '  public static function logFault($message) { self::$faults[] = $message; }'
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
 * @param mixed $setting    The IMAGEARCHIVEGENERATIONS value, null for none.
 *                          The image's own number (S5) is $keep.
 * @param array $extraPaths Paths that exist before the run.
 * @param array $fail       Steps that fail: any of 'rename' (into the pending
 *                          folder), 'renameBack', 'mkdir', 'delete', 'save'.
 * @param array $files      Files on the node: path => contents. The default
 *                          is a machine id and no owner file.
 * @param string $uuid      The FOG_UUID setting.
 * @param mixed  $keep      The image's own keep number (S5): null inherits.
 *
 * @return string The exception message ('' for none).
 */
function runArchive($setting, array $extraPaths = [], array $fail = [], $files = null, $uuid = 'test-uuid', $keep = null)
{
    \FOGTest\Audit::$outcomes = [];
    \FOGTest\ImageArchive::$rows = [];
    \FOGTest\ImageArchive::$throw = in_array('save', $fail, true);
    \FOGTest\Ssh::$log = [];
    \FOGTest\Ssh::$failPendingRename = in_array('rename', $fail, true);
    \FOGTest\Ssh::$failRenameBack = in_array('renameBack', $fail, true);
    \FOGTest\Ssh::$failMkdir = in_array('mkdir', $fail, true);
    \FOGTest\Ssh::$failDelete = in_array('delete', $fail, true);
    \FOGTest\Ssh::$paths = array_fill_keys(
        array_merge(['/images/img7', '/images/dev/aabbccddeeff'], $extraPaths),
        true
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
    $q->Image = new \FOGTest\Row(['id' => 7, 'generation' => 2, 'path' => 'img7', 'format' => 0, 'archiveKeep' => $keep]);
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

$backup = '/images/img7.movetmp';
$pending = '/images/.chunks/fog-test-uuid/pending/img7.gen2';
$t = new FogChecks();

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
        && !isset(\FOGTest\ImageArchive::$rows[0]['captureSettings'])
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
        // Entry 0 of the log is the delete of a stale .movetmp that
        // _moveUpload() always makes first. Only a later delete of the
        // backup would be a delete of the previous copy.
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
            'pendingPath' => '.chunks/fog-test-uuid/pending/img7.gen2',
            'created' => '2030-01-01 10:00:00',
            'captureSettings' => '{"format":4}',
        ] === \FOGTest\ImageArchive::$rows[0]
);

// 3. Setting 2, and the rename into the pending folder fails.
$error = runArchive(2, [], ['rename']);
$t->check(
    'setting 2, the rename fails: the previous copy is deleted, the capture does not fail, no row',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\ImageArchive::$rows
);
$t->check(
    'setting 2, the rename fails: one PARTIAL, naming the archive step',
    onePartial(['not archived', 'is deleted'])
);

// The pending folder cannot be made: the same fallback.
$error = runArchive(2, [], ['mkdir']);
$t->check(
    'setting 2, mkdir fails: the previous copy is deleted, one PARTIAL, no row, the capture does not fail',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && [] === \FOGTest\ImageArchive::$rows
        && onePartial(['not archived', 'is deleted'])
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
    'setting 2, the pending path exists: one PARTIAL, naming the archive step',
    onePartial(['not archived', 'is deleted'])
);

// 5. The row cannot be saved: the folder is put back, then deleted.
$error = runArchive(2, [], ['save']);
$t->check(
    'setting 2, the row cannot be saved: the folder is put back and deleted, one PARTIAL with the reason, the capture does not fail',
    '' === $error
        && in_array("rename $pending -> $backup", \FOGTest\Ssh::$log, true)
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && onePartial(['not archived', 'db gone'])
);

// 6. The row cannot be saved and the folder cannot be put back: the pending
// path is where the copy is, so that is what is deleted.
$error = runArchive(2, [], ['save', 'renameBack']);
$t->check(
    'setting 2, no row and no rename back: the copy at the pending path is deleted, not the backup path, and one PARTIAL says so',
    '' === $error
        && in_array("delete $pending", \FOGTest\Ssh::$log, true)
        && [] === preg_grep('/^delete .*movetmp$/', array_slice(\FOGTest\Ssh::$log, 1))
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && [] === \FOGTest\ImageArchive::$rows
        && onePartial(['not archived', 'is deleted', 'db gone'])
);
// ... and when that delete fails too, the one PARTIAL names the pending path.
$error = runArchive(2, [], ['save', 'renameBack', 'delete']);
$t->check(
    'setting 2, no row, no rename back, no delete: one PARTIAL naming the pending path and manual removal',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$pending])
        && onePartial(['not archived', 'needs manual removal', $pending])
        && false === strpos(\FOGTest\Audit::$outcomes[0][1], 'is deleted')
);

// 7. The rename fails and the delete fails: one PARTIAL, not two.
$error = runArchive(2, [], ['rename', 'delete']);
$t->check(
    'setting 2, the rename fails and the delete fails: ONE PARTIAL naming the leftover and the archive step',
    '' === $error
        && isset(\FOGTest\Ssh::$paths[$backup])
        && onePartial(['not archived', 'needs manual removal', $backup])
        && false === strpos(\FOGTest\Audit::$outcomes[0][1], 'is deleted')
);

// 8. The per-server folder is claimed by another node machine: nothing is
// archived, the copy is deleted, one PARTIAL names the claim.
$owner = '/images/.chunks/fog-test-uuid/owner';
$error = runArchive(
    2,
    [],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid other-machine other-host\n"]
);
$t->check(
    'setting 2, the owner file names another machine id: the copy is deleted, no rename into pending, no row, the capture does not fail',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\ImageArchive::$rows
        && [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
);
$t->check(
    'setting 2, the owner file names another machine id: ONE PARTIAL, naming the claim and the other host',
    onePartial(['not archived', 'is deleted', 'claimed by another FOG server', 'other-host'])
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
// No owner file (#2857): the node service has not claimed the folder, so
// nothing can ingest a pending folder there. The copy is deleted, one
// PARTIAL says why, and no pending folder or row is made.
$error = runArchive(2, [], [], ['/etc/machine-id' => "node-machine-1\n"]);
$t->check(
    'setting 2, no owner file: no pending folder, no row, the previous copy is deleted, the capture does not fail',
    '' === $error
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && !isset(\FOGTest\Ssh::$paths['/images/.chunks/fog-test-uuid/pending'])
        && isset(\FOGTest\Ssh::$paths['/images/img7'])
        && [] === \FOGTest\ImageArchive::$rows
        && [] === preg_grep('/\.chunks/', \FOGTest\Ssh::$log)
);
$t->check(
    'setting 2, no owner file: ONE PARTIAL, naming that the storage node has not claimed its archive folder yet',
    onePartial(['not archived', 'is deleted', 'the storage node has not claimed its archive folder yet'])
);
// An owner file another machine publishes between the two reads (#2857): the
// existence check is first, so the folder is not taken as ours.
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
    'setting 2, an owner of another machine appears between the two reads: the copy is deleted, no row, no rename into pending',
    '' === $error
        && [] === \FOGTest\ImageArchive::$rows
        && !isset(\FOGTest\Ssh::$paths[$pending])
        && [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
        && onePartial(['not archived', 'is deleted'])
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
    'setting 2, no machine id on the node: the copy is deleted, no row, one PARTIAL',
    '' === $error
        && [] === \FOGTest\ImageArchive::$rows
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && onePartial(['not archived', 'machine id'])
);
// FOG_UUID with nothing usable: no folder name, no archive work.
$error = runArchive(2, [], [], null, '+/ ');
$t->check(
    'setting 2, a FOG_UUID with no usable character: the copy is deleted, no row, one PARTIAL',
    '' === $error
        && [] === \FOGTest\ImageArchive::$rows
        && !isset(\FOGTest\Ssh::$paths[$backup])
        && onePartial(['not archived', 'FOG_UUID'])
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

$t->finish();
