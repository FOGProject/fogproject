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
 *  3. Setting 2 and the rename fails: the previous copy is kept (#3494) at the
 *     .movetmp path, ONE PARTIAL names the path and the reason, the capture
 *     does not fail, and no row is written. The next capture of the image
 *     moves that copy to .movetmp.old and deletes it after it landed itself.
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
 *     goes, and the row goes only when it is gone. In a claimed folder nothing
 *     is deleted.
 * 10. The capture records ONE PARTIAL for all it could not finish, and the
 *     path of the previous copy comes first (#3494).
 * 11. A move that fails, or a request that dies between any two steps, and
 *     then a retry: no copy is deleted that no landed capture replaced
 *     (#3494).
 * 12. The history already has the generation, or the pending path is longer
 *     than its column: kept as in 3, and the row there is not changed (#3494).
 * 13. The session drops: an owner file that cannot be looked up counts as
 *     another machine's (#3494).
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
    // The bound's query: $old is what it answers, $asked each call and
    // $dropped each row deleted. A row marked broken goes in the Ssh log, so
    // a check can see that it came before the delete. The real SQL runs in
    // tests/image-archive-ingest.test.php.
    . 'class ImageArchiveManager {'
    . '  public static $old = []; public static $asked = []; public static $dropped = [];'
    . '  public function pendingTrimCandidates($imageID, $nodeID, $keep) {'
    . '    self::$asked[] = [$imageID, $nodeID, $keep]; return self::$old;'
    . '  }'
    . '  public function markBroken($id) { Ssh::$log[] = "broken $id"; }'
    . '  public function dropBroken($id) { self::$dropped[] = $id; }'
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
    . '  public static $entries = [];'
    . '  public function listDir($p) { return self::$entries; }'
    . '  public function unlinkFile($p) { return false; }'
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
    . FogTestHarness::liftMethod($queue, '_trimWaiting')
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
        && onePartial(['Image captured; the previous copy was not archived and is kept at ' . $path . ': ', $reason]);
}

$backup = '/images/img7.movetmp';
$pending = '/images/.chunks/fog-test-uuid/pending/img7.img7.gen2';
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
        ] === \FOGTest\ImageArchive::$rows[0]
);

// 3. Setting 2, and the rename into the pending folder fails.
$error = runArchive(2, [], ['rename']);
$t->check(
    'setting 2, the rename fails: the previous copy is kept at the .movetmp path, and one PARTIAL names it',
    keptAt($error, $backup, 'the previous copy could not be moved')
);
// The next capture of the image starts with that copy in place: it steps
// aside, and goes only after the capture landed. One such copy stays.
$old = $backup . '.old';
$error = runArchive(2, [$backup], ['rename']);
$t->check(
    'a kept copy from the capture before is deleted only after the new capture landed, and only the newest previous copy is kept',
    [
        "rename $backup -> $old",
        "rename /images/img7 -> $backup",
        "rename /images/dev/aabbccddeeff -> /images/img7",
    ] === array_slice(\FOGTest\Ssh::$log, 0, 3)
        && ["delete $old"] === array_values(preg_grep('/^delete /', \FOGTest\Ssh::$log))
        && keptAt($error, $backup, 'could not be moved')
        && [] === array_keys(\FOGTest\Ssh::$paths, 'extra', true)
);

// The pending folder cannot be made: kept too.
$error = runArchive(2, [], ['mkdir']);
$t->check(
    'setting 2, mkdir fails: the previous copy is kept, and one PARTIAL names it',
    keptAt($error, $backup, 'the pending folder could not be created')
);

// 4. Setting 2, and the pending path is already there: never overwritten.
$error = runArchive(2, [$pending, $pending . '/keep']);
$t->check(
    'setting 2, the pending path exists: it is not overwritten (no rename into it), and the previous copy is kept',
    'extra' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && isset(\FOGTest\Ssh::$paths[$pending . '/keep'])
        && [] === preg_grep('/-> ' . preg_quote($pending, '/') . '$/', \FOGTest\Ssh::$log)
        && keptAt($error, $backup, 'a pending folder for this generation exists')
);

// 5. The row cannot be saved: the folder is put back and kept.
$error = runArchive(2, [], ['save']);
$t->check(
    'setting 2, the row cannot be saved: the folder is put back and kept, one PARTIAL with the path and the reason',
    in_array("rename $pending -> $backup", \FOGTest\Ssh::$log, true)
        && keptAt($error, $backup, 'db gone')
);
$error = runArchive(2, [], ['save', 'renameBack']);
$t->check(
    'setting 2, no row, and the first rename back fails: the second one puts the folder back',
    keptAt($error, $backup, 'db gone')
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
        && keptAt($error, $backup, 'claimed by another FOG server (other-host)')
);
// An owner file that is there but cannot be read (readFile() gives '') can
// name another machine, so it is not taken as a free folder.
$error = runArchive(2, [$owner], [], ['/etc/machine-id' => "node-machine-1\n"]);
$t->check(
    'setting 2, an owner file with a size that cannot be read: not taken as unclaimed, the copy is kept',
    keptAt($error, $backup, 'claimed by another FOG server (unknown)')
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
    ['id' => 51, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.gen0'],
    ['id' => 52, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.img7.gen2'],
    ['id' => 53, 'pendingPath' => 'img7'],
];
$error = runArchive(2, [$old], [], $unclaimed);
$t->check(
    'the bound, no owner file: image 7 on node 3 is asked for with keep 2; the old folder and its row are deleted',
    '' === $error && [[7, 3, 2]] === \FOGTest\ImageArchiveManager::$asked
        && !isset(\FOGTest\Ssh::$paths[$old]) && [51] === \FOGTest\ImageArchiveManager::$dropped
        && [] === \FOGTest\Audit::$outcomes
);
// A delete can stop part way, or the request can die in it. The row must not
// be pending by then, or the service archives what is left as a whole copy.
$t->check(
    'the bound marks the row broken, then gives the folder another name, then deletes that',
    ['broken 51', "rename $old -> $old.drop", "delete $old.drop"]
        === array_slice(\FOGTest\Ssh::$log, (int)array_search('broken 51', \FOGTest\Ssh::$log, true), 3)
        && !isset(\FOGTest\Ssh::$paths[$old . '.drop'])
);
$t->check(
    'the bound never deletes the copy just moved there, or a path outside the pending folder',
    'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && 'the new capture' === (\FOGTest\Ssh::$paths['/images/img7'] ?? '')
);
$error = runArchive(2, [$old], ['delete'], $unclaimed);
$t->check(
    'the bound, the folder cannot be deleted: its row stays, marked broken, the new copy waits, and one PARTIAL names the folder',
    '' === $error && isset(\FOGTest\Ssh::$paths[$old . '.drop']) && [] === \FOGTest\ImageArchiveManager::$dropped
        && in_array('broken 51', \FOGTest\Ssh::$log, true)
        && 1 === count(\FOGTest\ImageArchive::$rows)
        && onePartial(['an older waiting copy was not deleted', $old . '.drop'])
);
\FOGTest\Ssh::$failMoves = ["$old -> $old.drop"];
$error = runArchive(2, [$old], [], $unclaimed);
\FOGTest\Ssh::$failMoves = [];
$t->check(
    'the bound, the folder cannot get the other name: nothing is deleted, its row stays, and one PARTIAL names the folder',
    '' === $error && 'extra' === (\FOGTest\Ssh::$paths[$old] ?? '') && [] === \FOGTest\ImageArchiveManager::$dropped
        && [] === preg_grep('#^delete .*img7\.gen0#', \FOGTest\Ssh::$log)
        && onePartial(['an older waiting copy was not deleted', $old])
);
$error = runArchive(2, [$old]);
$t->check(
    'the bound, an owner file of this machine: nothing is deleted',
    '' === $error && isset(\FOGTest\Ssh::$paths[$old])
        && [] === \FOGTest\ImageArchiveManager::$asked && [] === \FOGTest\ImageArchiveManager::$dropped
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
    '' === $error && onePartial(['is kept at ' . $backup . ': ', '; Image captured; an uncommitted upload file', '/images/img7/d1p9.img.part'])
        && false !== strpos(
            substr(\FOGTest\Audit::$outcomes[0][1], 0, \FOG\Audit\Audit::MAX_DETAIL),
            'is kept at ' . $backup . ': '
        )
);
$error = runArchive(null, ['/images/dev-https/aabbccddeeff'], ['delete']);
$t->check(
    'history off, upload files that stay and a previous copy that cannot be deleted: one PARTIAL, the copy first',
    '' === $error && onePartial(['an uncommitted upload file'])
        && 0 === strpos(\FOGTest\Audit::$outcomes[0][1], 'Image captured; previous copy needs manual removal: ' . $backup . '; ')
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
    keptAt($error, $backup, 'claimed by another FOG server (other-host)')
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
    keptAt($error, $backup, 'the storage node machine id could not be read')
);
// FOG_UUID with nothing usable: no folder name, no archive work.
$error = runArchive(2, [], [], null, '+/ ');
$t->check(
    'setting 2, a FOG_UUID with no usable character: the copy is kept, no row, one PARTIAL',
    keptAt($error, $backup, 'the FOG_UUID setting gives no archive folder name')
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
$aside = $backup . '.old';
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
        && 1 === count(\FOGTest\ImageArchive::$rows)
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
            for ($at = 0; $at < 12; $at++) {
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
                    || !$isIn && isset($extra[$backup]) && !$has('the kept copy')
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
                ) {
                    $lost[] = json_encode([$setting, array_keys($extra), $after, $at, 'retried', $error]);
                }
            }
        }
    }
}
$t->check("the request dies at any step, and a retry: no copy is lost in $runs runs (" . implode(' ', $lost) . ')', [] === $lost);
// The capture landed and the request died before the end. The next capture
// finds all three names in use.
$error = runArchive(
    2,
    [],
    [],
    null,
    'test-uuid',
    null,
    'img7',
    [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy', $aside => 'an older copy']
);
$t->check(
    'all three names in use: the capture lands, the previous copy is archived, and nothing stays beside the image',
    '' === $error && 'the new capture' === (\FOGTest\Ssh::$paths[$dest] ?? '')
        && 'the previous copy' === (\FOGTest\Ssh::$paths[$pending] ?? '')
        && !isset(\FOGTest\Ssh::$paths[$backup]) && !isset(\FOGTest\Ssh::$paths[$aside])
);
$all = [$dest => 'the previous copy', $src => 'the new capture', $backup => 'the kept copy', $aside => 'an older copy'];
$error = runArchive(2, [], ['delete'], null, 'test-uuid', null, 'img7', $all);
$t->check(
    'the .old copy cannot be deleted before the move: the error names that copy, and nothing is moved',
    "Unable to delete an older kept copy of the image: $aside" === $error && $all === \FOGTest\Ssh::$paths
);
$error = runArchive(2, [$aside], ['delete']);
$t->check(
    'the .old copy cannot be deleted after the capture landed: the run is PARTIAL and names it',
    '' === $error && onePartial(['an older kept copy needs manual removal: ' . $aside])
);

// 12. The generation has a row, and a path that its column would cut.
$error = runArchive(2, [], ['taken']);
$t->check(
    'the history already has the generation: its row is not written over, and the copy is put back and kept',
    keptAt($error, $backup, 'the history already has this generation')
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
                && 'the previous copy' === (\FOGTest\Ssh::$paths["/images/$path.movetmp"] ?? '')
                && onePartial(['is kept at', 'too long for the history']))
    );
}

// 13. The owner file names another machine, and the lookup of it fails.
\FOGTest\Ssh::$dropped = '/owner';
\FOGTest\ImageArchiveManager::$old = [['id' => 51, 'pendingPath' => '.chunks/fog-test-uuid/pending/img7.gen0']];
$error = runArchive(
    2,
    [$older = '/images/.chunks/fog-test-uuid/pending/img7.gen0'],
    [],
    ['/etc/machine-id' => "node-machine-1\n", $owner => "test-uuid other-machine other-host\n"]
);
\FOGTest\Ssh::$dropped = '';
$t->check(
    'the owner file cannot be looked up: the folder counts as claimed, the copy is kept, no waiting copy is deleted',
    keptAt($error, $backup, 'claimed by another FOG server')
        && isset(\FOGTest\Ssh::$paths[$older]) && [] === \FOGTest\ImageArchiveManager::$asked
);
\FOGTest\ImageArchiveManager::$old = [];

$t->finish();
