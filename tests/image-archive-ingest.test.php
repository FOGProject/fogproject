<?php
/**
 * The archive tier ingests pending generations into a chunk store (#2331, S2).
 *
 * S1 moves the replaced generation of a capture to
 * <ftppath>/.chunks/fog-<ID>/pending/<image path>.gen<N> and writes an imageArchive
 * row `pending`. S2's FOGImageVerify turns each into recipes plus stored
 * chunks, trims each image to the newest IMAGEARCHIVEGENERATIONS, deletes the
 * generations marked `deleting`, and sweeps chunks no recipe needs.
 *
 * This runs the REAL pieces end to end on a temp ftppath:
 *  - chunk-index.php's archive-ingest and archive-sweep modes, as a plain
 *    process (the setpriv stand-in drops its options and execs the call);
 *  - the real ImageVerify methods of the pass (_commonOutput(),
 *    _archivePass(), _archiveSettle(), _archiveStart(), startChunkIndex(),
 *    reapChunkIndex(), _chunkIndexSweep()), lifted into a class whose
 *    node list, settings and account are doubles;
 *  - the real ImageArchiveManager SQL, against a database.
 *
 * It needs a database. With no FOG_TEST_DSN it prints SKIP and exits 0.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/image-archive-ingest.test.php
 *
 * On MySQL it makes its own database, fog_archive_ingest_<pid>, and drops it;
 * the imageArchive table comes from schema step 558. FOG_TEST_DSN=sqlite::memory:
 * runs the same manager SQL on SQLite, for a box with no MySQL server.
 *
 * As root, chunk-index.php refuses to run (A19), so the test prints SKIP.
 *
 * Usage: php tests/image-archive-ingest.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\ImageArchiveManager;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImageGenerations;

$dsn = (string)getenv('FOG_TEST_DSN');
if ('' === $dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the archive ingest is not run\n";
    exit(0);
}
if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
    echo "SKIP  running as root: chunk-index.php refuses root (A19)\n";
    exit(0);
}
if (8 !== PHP_INT_SIZE) {
    echo "SKIP  the chunker needs 64-bit PHP\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';

$repo = dirname(__DIR__);
$classFile = $repo . '/packages/web/src/Util/ImageChunker.php';
$script = $repo . '/packages/service/lib/chunk-index.php';
$verifySrc = $repo . '/packages/web/src/Service/ImageVerify.php';
$serviceSrc = $repo . '/packages/web/src/Service/FOGService.php';

// The database: a per-run one on MySQL, or SQLite in memory.
$sqlite = 0 === strpos($dsn, 'sqlite:');
if ($sqlite) {
    $pdo = new \PDO($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    // The read of Recently Deleted (#3834). An older SQLite has neither.
    $pdo->sqliteCreateFunction('CONCAT', static function (...$parts) {
        return implode('', $parts);
    });
    $pdo->sqliteCreateFunction('IF', static function ($is, $then, $else) {
        return $is ? $then : $else;
    }, 3);
    $pdo->exec(
        'CREATE TABLE `imageArchive` (`iaID` INTEGER PRIMARY KEY AUTOINCREMENT,'
        . ' `iaImageID` int NOT NULL, `iaGeneration` int NOT NULL, `iaNodeID` int NOT NULL,'
        . " `iaState` varchar(16) NOT NULL DEFAULT 'pending',"
        . " `iaPendingPath` varchar(255) NOT NULL DEFAULT '',"
        . ' `iaBytes` bigint NOT NULL DEFAULT 0,'
        . ' `iaCreated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,'
        . ' `iaProtected` tinyint NOT NULL DEFAULT 0, `iaLabel` varchar(255) NOT NULL DEFAULT \'\','
        . ' UNIQUE (`iaImageID`, `iaGeneration`))'
    );
    $pdo->exec(
        'CREATE TABLE `imageManifestFiles` (`imfID` INTEGER PRIMARY KEY AUTOINCREMENT,'
        . ' `imfImageID` int NOT NULL, `imfGeneration` int NOT NULL DEFAULT 0,'
        . ' `imfPath` varchar(1024) NOT NULL, `imfSize` bigint NOT NULL DEFAULT 0,'
        . ' `imfSha256` char(64) NOT NULL, `imfCreatedAt` datetime NOT NULL)'
    );
    $pdo->exec(
        'CREATE TABLE `imageRestore` (`irID` INTEGER PRIMARY KEY AUTOINCREMENT,'
        . ' `irSourceImageID` int NOT NULL, `irGeneration` int NOT NULL, `irNewImageID` int NOT NULL,'
        . " `irState` varchar(16) NOT NULL DEFAULT 'queued', `irChecked` varchar(16) NOT NULL DEFAULT '',"
        . " `irMessage` varchar(255) NOT NULL DEFAULT '', `irCreated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP)"
    );
    $pdo->exec(
        'CREATE TABLE `imageArchiveStats` (`iasNodeID` int NOT NULL, `iasStoreID` int NOT NULL DEFAULT 0,'
        . ' `iasChunks` bigint NOT NULL DEFAULT 0, `iasBytes` bigint NOT NULL DEFAULT 0,'
        . ' `iasLogical` bigint NOT NULL DEFAULT 0, `iasAt` bigint NOT NULL DEFAULT 0,'
        . ' PRIMARY KEY (`iasNodeID`, `iasStoreID`))'
    );
    $pdo->exec(
        'CREATE TABLE `imageDeploySources` (`idsArchiveID` int NOT NULL, `idsState` varchar(16) NOT NULL)'
    );
} else {
    if (!extension_loaded('pdo_mysql')) {
        fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
        exit(1);
    }
    $user = getenv('FOG_TEST_USER') ?: 'root';
    $pass = getenv('FOG_TEST_PASS') ?: '';
    $dbName = 'fog_archive_ingest_' . getmypid();
    $admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $admin->exec('SET SESSION lock_wait_timeout = 5');
    $admin->exec("CREATE DATABASE `$dbName`");
    register_shutdown_function(function () use ($admin, $dbName) {
        $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    });
    $pdo = new \PDO(
        $dsn . ';dbname=' . $dbName,
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    // The tables as the installer makes them: steps 558, 519, 564 and 566.
    $schema = (string)file_get_contents($repo . '/packages/web/commons/schema.php');
    foreach (['558' => 'imageArchive', '519' => 'imageManifestFiles', '564' => 'imageRestore', '566' => 'imageArchiveStats'] as $step => $table) {
        if (!preg_match('/\n\/\/ ' . $step . '\n\$this->schema\[\] = (\[.*?\n\]);/s', $schema, $m)) {
            fwrite(STDERR, "FAIL: step $step not found in schema.php\n");
            exit(1);
        }
        foreach (array_filter(eval('return ' . $m[1] . ';'), 'is_string') as $sql) {
            if (false !== strpos($sql, 'CREATE TABLE IF NOT EXISTS `' . $table . '`')) {
                $pdo->exec($sql);
            }
        }
    }
    // As the step gh3128-historical-archive-path leaves the statistics table.
    $pdo->exec('ALTER TABLE `imageArchiveStats` ADD COLUMN `iasStoreID` int(11) NOT NULL DEFAULT 0, '
        . 'DROP PRIMARY KEY, ADD PRIMARY KEY (`iasNodeID`, `iasStoreID`)');
    // Step 565 adds the policy columns of imageArchive (S5). Its statements
    // are read out of the step text, so a change to the step shows here.
    require_once __DIR__ . '/lib/schema-step-text.php';
    preg_match_all(
        '/"(ALTER TABLE `imageArchive` ADD COLUMN [^"]*)"/',
        fogSchemaStepText($schema, 565),
        $alters
    );
    if (2 !== count($alters[1])) {
        fwrite(STDERR, "FAIL: step 565 does not add two columns to imageArchive\n");
        exit(1);
    }
    foreach ($alters[1] as $sql) {
        $pdo->exec($sql);
    }
    $manifest = require $repo . '/packages/web/commons/schema-expected.php';
    $pdo->exec(portableCreate($pdo, $manifest['tables']['imageDeploySources']['create']));
}
// Archive placement comes from the named historical-pool migration.
$pdo->exec('ALTER TABLE `imageArchive` ADD COLUMN `iaPathID` int DEFAULT NULL');

// The node rows, as far as nodeIDsWithPath() reads them: the id and the
// ftppath. Portable SQL, on both drivers.
$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` (`ngmID` int NOT NULL, `ngmFTPPath` varchar(255) NOT NULL,'
    . ' `ngmRootPath` varchar(255) DEFAULT NULL,'
    . ' `ngmIsEnabled` int NOT NULL DEFAULT 1, `ngmIsExternal` int NOT NULL DEFAULT 0, PRIMARY KEY (`ngmID`))'
);

$pdo->exec(
    'CREATE TABLE `storageNodePaths` (`snpID` int DEFAULT NULL, `snpNodeID` int NOT NULL,'
    . ' `snpPath` varchar(255) NOT NULL, `snpFtpPath` varchar(255) NOT NULL, `snpEnabled` int NOT NULL DEFAULT 1,'
    . " `snpFilesystemUUID` varchar(128) NOT NULL DEFAULT '')"
);

// Recently Deleted, as far as binnedKeep() reads it (#3158): the type and the
// saved copy, and as far as itemNeedingAt() does (#3834). Portable SQL, on
// both drivers.
$pdo->exec(
    'CREATE TABLE `deletedObjects` (`doID` int NOT NULL, `doType` varchar(40) NOT NULL,'
    . ' `doSnapshot` text NOT NULL, `doObjectID` int NOT NULL DEFAULT 0, `doName` varchar(40) NOT NULL DEFAULT \'\','
    . ' `doDeletedAt` datetime NOT NULL DEFAULT \'2000-01-01 00:00:00\', `doFilePath` text, `doFileGroups` text,'
    . ' PRIMARY KEY (`doID`))'
);

// The image rows, as far as anyImageKeeps() reads them (#2857): the id and
// the image's own keep number. On MySQL it is the real table from the
// manifest, which the keep-number checks below fill too.
if ($sqlite) {
    $pdo->exec(
        'CREATE TABLE `images` (`imageID` int NOT NULL, `imageName` varchar(40) NOT NULL DEFAULT \'\','
        . ' `imagePath` varchar(40) NOT NULL DEFAULT \'\', `imageTypeID` int NOT NULL DEFAULT 1,'
        . ' `imagePartitionTypeID` int NOT NULL DEFAULT 1, `imageArchiveKeep` int DEFAULT NULL, `imageDataState` int DEFAULT 0, PRIMARY KEY (`imageID`))'
    );
} else {
    $pdo->exec(portableCreate($pdo, (require $repo . '/packages/web/commons/schema-expected.php')['tables']['images']['create']));
}

FogTestHarness::boot('image-archive-ingest');

/**
 * The harness's fake database, with the real connection behind link().
 */
class ArchiveRealLinkDb extends FogFakeDb
{
    /** @var \PDO */
    public $real;
    /** @var array Pairs of a method name and what runs just before it reads, each once and in order. */
    public $before = [];

    /**
     * @return bool whether everything in $before ran
     */
    public function allRan(): bool
    {
        return !$this->before;
    }

    /**
     * @return \PDO the real connection
     */
    public function link()
    {
        if ($this->before
            && $this->before[0][0] === (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? '')
        ) {
            array_shift($this->before)[1]();
        }
        return $this->real;
    }
}
$fakeDb = new ArchiveRealLinkDb();
$fakeDb->real = $pdo;
FogTestHarness::setStatic('FOGBase', 'DB', $fakeDb);
FogTestHarness::setStatic('DatabaseManager', 'DB', $fakeDb);

// The work folder, made like mktemp -d; removed at the end.
$work = sys_get_temp_dir() . '/fog-archive-ingest-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($work, 0700, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
$work = (string)realpath($work);
register_shutdown_function(function () use ($work) {
    aivRmTree($work);
});
FogTestHarness::setStatic('ImageVerify', 'log', $work . '/imageverify.log');

// The parent: the real methods of the pass, with doubles for the node list,
// the settings, the account and the clock. time() in this namespace is the
// test clock, so a pending folder can be made "older than 24 hours".
eval(
    "namespace FOGTestArchive;\n"
    . "use FOG\\Items\\Image;\n"
    . "use FOG\\Items\\StorageNode;\n"
    . "use FOG\\Util\\ImageGenerations;\n"
    . "use FOG\\Managers\\FileHashManager;\n"
    . "use FOG\\Managers\\ImageManifestFileManager;\n"
    . "use FOG\\Managers\\ImageRestoreManager;\n"
    . "use FOG\\Util\\StoragePaths;\n"
    . "use FOG\\Util\\ImageChunker;\n"
    . "function time() { return \\time() + Svc::\$clockShift; }\n"
    // A ctime cannot be set, so the owner file reads as this much older than
    // it is (#3494): a claim from long before every copy here.
    . "class ImageArchiveStore extends \\FOG\\Util\\ImageArchiveStore {\n"
    . "    public static \$ownerAge = 30 * 86400;\n"
    . "    public static function ownerTime(string \$root, string \$serverDir): ?int {\n"
    . "        \$at = parent::ownerTime(\$root, \$serverDir);\n"
    . "        return null === \$at ? null : \$at - self::\$ownerAge;\n"
    . "    }\n"
    . "}\n"
    // $onBinned runs once, right after a read of Recently Deleted (#3494).
    . "class ImageArchiveManager extends \\FOG\\Managers\\ImageArchiveManager {\n"
    // Short, so a check that hangs does not hold up this test.
    . "    const STAT_SECONDS = 3;\n"
    . "    const STAT_TOTAL_SECONDS = 12;\n"
    . "    public static \$onBinned = null;\n"
    . "    public function binnedKeep(array \$nodeIDs) {\n"
    . "        \$out = parent::binnedKeep(\$nodeIDs); \$run = self::\$onBinned; self::\$onBinned = null;\n"
    . "        if (\$run) { \$run(); }\n"
    . "        return \$out;\n"
    . "    }\n"
    . "}\n"
    . "class Svc {\n"
    . "    public \$chunkIndexProc = null;\n"
    . "    public \$chunkIndexFailed = [];\n"
    . "    public \$archiveFailed = [];\n"
    . "    public \$archiveDeletePending = [];\n"
    . "    public \$archiveSwept = [];\n"
    . "    public \$archiveClaimFailed = [];\n"
    . "    public \$archiveMntLogged = [];\n"
    . "    public \$archivePoolLogged = [];\n"
    . "    public \$archiveKept = [];\n"
    . "    public \$poolWaits = [];\n"
    . "    public \$archiveNoManifest = [];\n"
    . "    public static function auditBaseline(...\$row) {}\n"
    . "    public \$restoreFollow = null;\n"
    . "    public \$_archiveLast = '';\n"
    . "    public \$_chunkSweepDue = [];\n"
    . "    public \$_chunkSweepLast = [0, 0];\n"
    . "    public static \$clockShift = 0;\n"
    . "    public static \$log = [];\n"
    . "    public static \$runAs = null;\n"
    . "    public static \$setpriv = null;\n"
    . "    public static \$script = '';\n"
    . "    public static \$nodes = [];\n"
    . "    public static \$settings = [];\n"
    . "    public static \$machineId = 'machine-1';\n"
    . "    public static function outall(\$s) { self::\$log[] = \$s; }\n"
    . "    public static function getSetting(\$k) { return self::\$settings[\$k] ?? ''; }\n"
    . "    protected static function _archiveMachineId() { return self::\$machineId; }\n"
    . "    public static \$nodeInstall = false;\n"
    // The storage zone, not UTC and not this machine's.
    . "    public static function niceDate(\$d = 'now') { return new \\DateTime(\$d, new \\DateTimeZone('Asia/Tokyo')); }\n"
    . "    protected static function isStorageNodeInstall() { return self::\$nodeInstall; }\n"
    // The main server's writer: the manager calls, straight to the database.
    . "    protected static function archiveWrites(array \$nodeIDs) { return new \\FOG\\Service\\DbArchiveWrites(); }\n"
    . "    protected static function _runAsAccount() { return self::\$runAs; }\n"
    . "    protected static function _setprivPath() { return self::\$setpriv; }\n"
    . "    protected static function _chunkIndexScript() { return self::\$script; }\n"
    . "    protected function _myNodes() { return self::\$nodes; }\n"
    . "    private function _captureSweep(array \$nodes) {}\n"
    . "    private function _checkDeployments(array \$nodes) {}\n"
    . "    protected function serveReplicaHashes() {}\n"
    // _verifyNode()'s chunk-index hook, as far as the sweep: with
    // IMAGECHUNKINDEX 1 every node has every index current, so each is due
    // a chunk-index sweep at the end of the pass.
    . "    private function _verifyNode(\$n) {\n"
    . "        if ((int)self::getSetting('IMAGECHUNKINDEX') > 0) {\n"
    . "            \$this->_chunkSweepDue[(int)\$n->id][0] = ['ftppath' => \$n->ftppath, 'label' => 'n'];\n"
    . "        }\n"
    . "    }\n"
    . "    public function pass() { \$this->_commonOutput(); }\n"
    . "    public function indexSweep() { \$this->_chunkIndexSweep(); }\n"
    . "    public function startIndexSweep(\$root) { return \$this->startChunkIndex(\$root, ['sweep'], self::_chunkIndexLog('n'), 3, 0); }\n"
    . \FogTestHarness::liftMethod($serviceSrc, '_runAsEnv') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_chunkerClassFile') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_chunkIndexLaunch') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, 'startChunkIndex') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, 'reapChunkIndex') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_chunkIndexLog') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_chunkIndexSweep') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_commonOutput') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archivePass') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveStores') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_poolStore') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_isArchiveStoreHere') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archivePoolWaits') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_isArchiveClaimDue') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_managedRestores') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_poolWaits') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveClaim') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveSettle') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveMounted') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveManifests') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveManifest') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, 'shownName') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, 'pendingOfChangingImage') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveStart') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveOrphans') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveTakeOver') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_takeOverManagedArchives') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_takeOverWaitingCopy') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveJudge') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveLogKept') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveHeld') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_localDisk') . "\n"
    . "    public static \$faults = [];\n"
    . "    public static function logFault(\$s) { self::\$faults[] = \$s; }\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveStats') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveLog') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreSettle') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreFail') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreExpected') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreStart') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreLog') . "\n"
    . "}\n"
);

/**
 * Removes a tree; a link is removed, never followed.
 */
function aivRmTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    @chmod($path, 0700);
    foreach ((array)scandir($path) as $name) {
        if ('.' !== $name && '..' !== $name) {
            aivRmTree($path . '/' . $name);
        }
    }
    @rmdir($path);
}

/**
 * sha256($prefix . $n), raw, for n = 0, 1, ...: bytes that do not repeat.
 */
function aivSeeded(string $prefix, int $bytes): string
{
    $out = '';
    for ($n = 0; strlen($out) < $bytes; $n++) {
        $out .= hash('sha256', $prefix . $n, true);
    }
    return substr($out, 0, $bytes);
}

/**
 * Writes the files of a folder: relative path => bytes.
 */
function putFiles(string $dir, array $files): void
{
    foreach ($files as $rel => $data) {
        $path = $dir . '/' . $rel;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }
        file_put_contents($path, $data);
    }
}

/**
 * A setpriv stand-in that drops its options and execs the command after --,
 * as the caller, after $sleep seconds. Each launch adds a line to
 * <dir>/launches, so a test can count the children started. The child finds
 * the stubs of <dir> first: its environment is a clean one.
 */
function aivSetpriv(string $dir, string $name, int $sleep): string
{
    $path = $dir . '/' . $name;
    file_put_contents(
        $path,
        "#!/bin/sh\n"
        . "echo launch >> '$dir/launches'\n"
        . "sleep $sleep\n"
        . "PATH='$dir':\$PATH\n"
        . "while [ \"\$1\" != '--' ]; do shift; done\n"
        . "shift\n"
        . "exec \"\$@\"\n"
    );
    chmod($path, 0755);
    return $path;
}

/**
 * Runs chunk-index.php with a clean environment; returns [exit, stderr].
 */
function aivRun(string $script, array $args): array
{
    // stderr to a file, not a pipe: a full pipe would deadlock the child.
    $errFile = (string)tempnam(sys_get_temp_dir(), 'aiv-err-');
    $proc = proc_open(
        array_merge([PHP_BINARY, $script], $args),
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        sys_get_temp_dir(),
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C']
    );
    $status = proc_close($proc);
    $stderr = (string)file_get_contents($errFile);
    @unlink($errFile);
    // The child changed the tree: drop this process's stat cache.
    clearstatcache();
    return [$status, $stderr];
}

/**
 * Reaps until the child is gone, for up to $seconds.
 */
function aivReap(\FOGTestArchive\Svc $svc, int $seconds = 120): bool
{
    for ($i = 0; $i < $seconds * 20; $i++) {
        $svc->reapChunkIndex();
        if (null === $svc->chunkIndexProc) {
            return true;
        }
        usleep(50000);
    }
    return false;
}

/**
 * One full pass, then the child it started (if any) to its end.
 *
 * @return array|null the job of the child the pass started; null for none
 */
function aivCycle(\FOGTestArchive\Svc $svc): ?array
{
    $svc->pass();
    $job = null === $svc->chunkIndexProc ? null : ($svc->chunkIndexProc['job'] ?? null);
    aivReap($svc);
    // The child changed the tree: drop this process's stat cache, or a
    // check can read a path the pass stat'ed before the child deleted it.
    clearstatcache();
    return $job;
}

/**
 * Sets the global IMAGEARCHIVEGENERATIONS where both readers look: the lifted
 * pass's own getSetting() double, and the real FOGBase cache that
 * ImageGenerations::keepFor() reads (S5).
 */
function aivGlobalKeep(int $n): void
{
    \FOGTestArchive\Svc::$settings['IMAGEARCHIVEGENERATIONS'] = $n;
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        ['IMAGEARCHIVEGENERATIONS' => ['value' => (string)$n, 'ts' => \time() + 86400]]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
}

/**
 * The inode, mtime and size of a file: not its atime, which a read of the
 * file (the sweep reads every recipe) can move.
 */
function aivStat(string $path): array
{
    $st = lstat($path);
    return false === $st ? [] : [$st['ino'], $st['mtime'], $st['size']];
}

/**
 * Every path below a folder, by relative name, with its type, inode, mtime
 * and size: what a check compares to prove nothing in a folder changed.
 */
function aivSnapshot(string $dir): array
{
    $out = [];
    if (!is_dir($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $entry) {
        $st = lstat($entry->getPathname());
        $out[substr($entry->getPathname(), strlen($dir))] = [$st['mode'] & 0170000, $st['ino'], $st['mtime'], $st['size']];
    }
    ksort($out);
    return $out;
}

/**
 * Every chunk file of the store: sha256 => [inode, mtime, size].
 */
function storeMap(string $root, string $sd = 'fog-aivA'): array
{
    $out = [];
    foreach ((array)glob($root . '/.chunks/' . $sd . '/store/*/*/*') as $file) {
        $st = lstat((string)$file);
        $out[basename((string)$file)] = [$st['ino'], $st['mtime'], $st['size']];
    }
    ksort($out);
    return $out;
}

/**
 * The bytes of the store.
 */
function storeBytes(string $root): int
{
    return (int)array_sum(array_column(storeMap($root), 2));
}

/**
 * The sha256 values of the chunks of some bytes.
 */
function chunkShas(string $data): array
{
    $file = (string)tempnam(sys_get_temp_dir(), 'aiv-chunks-');
    file_put_contents($file, $data);
    $shas = [];
    foreach ((new ImageChunker(dirname($file)))->chunks($file) as $chunk) {
        $shas[] = $chunk[2];
    }
    unlink($file);
    return $shas;
}

/**
 * The distinct chunks of some generations, counted from the chunker and
 * not from the store: [how many, their bytes].
 */
function uniqueChunks(array $generations): array
{
    $unique = [];
    foreach ($generations as $files) {
        foreach ($files as $data) {
            $file = (string)tempnam(sys_get_temp_dir(), 'aiv-chunks-');
            file_put_contents($file, $data);
            foreach ((new ImageChunker(dirname($file)))->chunks($file) as $chunk) {
                $unique[$chunk[2]] = $chunk[1];
            }
            unlink($file);
        }
    }
    return [count($unique), (int)array_sum($unique)];
}

/**
 * The imageArchiveStats rows: nodeID => [chunks, bytes, logical, at].
 */
function statsRows(\PDO $pdo): array
{
    $rows = [];
    foreach ($pdo->query('SELECT * FROM `imageArchiveStats` ORDER BY `iasNodeID`') as $row) {
        $rows[(int)$row['iasNodeID']] = [
            (int)$row['iasChunks'],
            (int)$row['iasBytes'],
            (int)$row['iasLogical'],
            (int)$row['iasAt']
        ];
    }
    return $rows;
}

/**
 * True when every file of a generation rebuilds from its recipe and the
 * store alone, and the rebuilt sha256 equals the recipe header, the .done
 * and the original.
 *
 * @param array $files relative path => the original bytes
 */
function rebuildsWhole(string $root, int $imageID, int $gen, array $files, string $sd = 'fog-aivA'): bool
{
    $dir = "$root/.chunks/$sd/archive/$imageID/$gen";
    $done = ImageArchiveStore::readDone($root, $sd, $imageID, $gen);
    if (null === $done || count($done['files']) !== count($files)) {
        return false;
    }
    foreach ($files as $rel => $data) {
        $idx = "$dir/$rel.idx";
        $header = json_decode((string)fgets(fopen($idx, 'rb')), true);
        $out = '';
        foreach (ImageArchiveStore::recipeChunks($idx) as $chunk) {
            $store = sprintf('%s/.chunks/%s/store/%s/%s/%s', $root, $sd, substr($chunk[2], 0, 2), substr($chunk[2], 2, 2), $chunk[2]);
            $out .= (string)@file_get_contents($store);
        }
        $sha = hash('sha256', $out);
        if ($out !== $data
            || $sha !== ($header['sha256'] ?? '')
            || $sha !== ($done['files'][$rel] ?? '')
            || $rel !== ($header['file'] ?? '')
        ) {
            return false;
        }
    }
    return true;
}

/**
 * True when every chunk every remaining recipe lists is in the store.
 */
function everyListedChunkStored(string $root): bool
{
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root . '/.chunks/fog-aivA/archive', \FilesystemIterator::SKIP_DOTS)
    );
    $store = storeMap($root);
    foreach ($it as $entry) {
        if ('.idx' !== substr($entry->getFilename(), -4)) {
            continue;
        }
        foreach (ImageArchiveStore::recipeChunks($entry->getPathname()) as $chunk) {
            if (!isset($store[$chunk[2]])) {
                return false;
            }
        }
    }
    return true;
}

/**
 * Adds an imageArchive row; returns its id.
 */
function addRow(\PDO $pdo, int $imageID, int $gen, int $nodeID, string $state, string $path, int $bytes = 0): int
{
    $pdo->prepare(
        'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`,'
        . ' `iaPendingPath`, `iaBytes`, `iaCreated`) VALUES (?, ?, ?, ?, ?, ?, ?)'
    )->execute([$imageID, $gen, $nodeID, $state, $path, $bytes, '2030-01-01 10:00:00']);
    return (int)$pdo->lastInsertId();
}

/**
 * One imageArchive row by id; null when it is gone.
 */
function rowOf(\PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT `iaState`, `iaPendingPath`, `iaBytes` FROM `imageArchive` WHERE `iaID` = ?');
    $st->execute([$id]);
    $row = $st->fetch(\PDO::FETCH_ASSOC);
    return false === $row ? null : [(string)$row['iaState'], (string)$row['iaPendingPath'], (int)$row['iaBytes']];
}

/**
 * The generations with manifest rows for an image.
 */
function manifestGens(\PDO $pdo, int $imageID): array
{
    $st = $pdo->prepare('SELECT DISTINCT `imfGeneration` FROM `imageManifestFiles` WHERE `imfImageID` = ? ORDER BY 1');
    $st->execute([$imageID]);
    return array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
}

$t = new FogChecks();
$stubs = $work . '/stubs';
mkdir($stubs);
$fast = aivSetpriv($stubs, 'exec', 0);
$slow = aivSetpriv($stubs, 'slow', 3);
\FOGTestArchive\Svc::$script = $script;
\FOGTestArchive\Svc::$setpriv = $fast;
\FOGTestArchive\Svc::$runAs = [
    'uid' => posix_getuid(),
    'gid' => posix_getgid(),
    'name' => 'fogstore',
    'dir' => $work,
];
\FOGTestArchive\Svc::$settings = [
    'IMAGEVERIFYGLOBALENABLED' => 1,
    'IMAGECHUNKINDEX' => 0,
    'IMAGEARCHIVEGENERATIONS' => 2,
    'FOG_UUID' => 'aivA',
];
aivGlobalKeep(2);
// The children run here, so they write this machine's id into the owner
// file; the parent must read the same one.
\FOGTestArchive\Svc::$machineId = ImageArchiveStore::localMachineId();
if ('' === \FOGTestArchive\Svc::$machineId) {
    $t->skip("this machine has no id (/etc/machine-id, /var/lib/dbus/machine-id, /etc/hostname)");
}

// ---------------------------------------------------------------------------
// A node with no rows and no archive folder: no folder, no child.
// ---------------------------------------------------------------------------
$bare = $work . '/bare';
mkdir($bare);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 9, 'ftppath' => $bare, 'name' => 'n9']];
// #2857: with the archive on but no .mntcheck (the installer's mount marker),
// the storage may be an empty mountpoint, so the pass starts no claim child
// and makes no folder.
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$svc->pass();
$t->check(
    'the archive on and no .mntcheck in the ftppath: no claim child starts and no folder is created',
    null === $svc->chunkIndexProc && [] === array_diff((array)scandir($bare), ['.', '..'])
);
$mntLines = function () {
    return count(preg_grep('/Archive step skipped on .*no \.mntcheck file \(is the storage mounted\?\)/', \FOGTestArchive\Svc::$log));
};
$t->check('the missing .mntcheck is logged once on that pass', 1 === $mntLines());
$svc->pass();
$t->check('the missing .mntcheck is not logged again on the next pass', 1 === $mntLines());
\FOGTestArchive\Svc::$clockShift = ImageArchiveStore::CLAIM_RETRY + 60;
$svc->pass();
\FOGTestArchive\Svc::$clockShift = 0;
$t->check('the missing .mntcheck is logged again an hour later', 2 === $mntLines());
// The marker is there from here on.
touch($bare . '/.mntcheck');
// The archive is off here (#2857): with it on, the pass claims the folder.
aivGlobalKeep(0);
$svc = new \FOGTestArchive\Svc();
$svc->pass();
$t->check(
    'the archive off (global 0, no image keep), no imageArchive rows and no .chunks/fog-aivA folder: no folder is created and no child starts, no claim included',
    null === $svc->chunkIndexProc && ['.mntcheck'] === array_values(array_diff((array)scandir($bare), ['.', '..']))
);
// A database error reading the image keep numbers (the column is missing
// before schema step 565) counts as archive off: the pass goes on, and logs
// one line with the error text.
$pdo->exec('ALTER TABLE `images` DROP COLUMN `imageArchiveKeep`');
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$threw = false;
try {
    $svc->pass();
} catch (\Throwable $e) {
    $threw = true;
}
$pdo->exec('ALTER TABLE `images` ADD COLUMN `imageArchiveKeep` int DEFAULT NULL');
$t->check(
    'the image keep numbers cannot be read: the pass does not abort, starts no child, and logs one line with the error text',
    !$threw && null === $svc->chunkIndexProc
        && 1 === count(preg_grep('/image keep numbers cannot be read.*imageArchiveKeep/', \FOGTestArchive\Svc::$log))
);
// An image with its own keep number turns the archive on for the pass.
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageArchiveKeep`)'
    . " VALUES (990, 'img990', 'p990', 1, 1, 0)"
);
$svc = new \FOGTestArchive\Svc();
$svc->pass();
$t->check(
    'the archive off, an image keep of 0: still no child and no folder',
    null === $svc->chunkIndexProc && ['.mntcheck'] === array_values(array_diff((array)scandir($bare), ['.', '..']))
);
$pdo->exec('UPDATE `images` SET `imageArchiveKeep` = 1 WHERE `imageID` = 990');
$svc = new \FOGTestArchive\Svc();
$svc->pass();
$job = null === $svc->chunkIndexProc ? null : $svc->chunkIndexProc['job'];
aivReap($svc);
$t->check(
    'global 0 and one image with its own keep above 0: the archive is on, so the pass starts archive-claim, which writes the owner file',
    ['kind' => 'claim', 'ftppath' => $bare] === $job && is_file($bare . '/.chunks/fog-aivA/owner')
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 990');
// The claimed folder is removed again: the later checks start from a bare node.
aivRmTree($bare . '/.chunks');
aivGlobalKeep(2);

// A claim that fails (#2857): the per-server folder cannot be written, as on
// storage that refuses the owner file. The child exits non-zero and writes
// no owner file; the pass logs one line and starts the claim again no sooner
// than an hour later.
$noclaim = $work . '/noclaim';
mkdir($noclaim . '/.chunks/fog-aivA', 0755, true);
touch($noclaim . '/.mntcheck');
chmod($noclaim . '/.chunks/fog-aivA', 0555);
list($rc, $err) = aivRun($script, [$classFile, $noclaim, 'archive-claim', 'fog-aivA', 'aivA']);
$t->check(
    'archive-claim on a folder that cannot take the owner file exits non-zero, names the file, and writes no owner file',
    0 !== $rc && false !== strpos($err, 'Archive cannot write the file')
        && [] === array_diff((array)scandir($noclaim . '/.chunks/fog-aivA'), ['.', '..'])
);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 8, 'ftppath' => $noclaim, 'name' => 'n8']];
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$t->check(
    'a failed claim child: the pass started archive-claim, the failure is logged once and the ftppath is remembered',
    ['kind' => 'claim', 'ftppath' => $noclaim] === $job
        && 1 === count($failed = preg_grep(
            '/Archive folder cannot be claimed on .*; the line before this one says why\. Replaced copies wait there until it is claimed\./',
            \FOGTestArchive\Svc::$log
        ))
        // The line before it is the child's own reason.
        && false !== strpos(\FOGTestArchive\Svc::$log[(int)key($failed) - 1], 'Archive cannot write the file')
        && isset($svc->archiveClaimFailed[$noclaim])
);
\FOGTestArchive\Svc::$log = [];
$job = aivCycle($svc);
$t->check(
    'a failed claim is not started again on the next pass: no child, no log line',
    null === $job && null === $svc->chunkIndexProc && [] === preg_grep('/claim/i', \FOGTestArchive\Svc::$log)
);
\FOGTestArchive\Svc::$clockShift = ImageArchiveStore::CLAIM_RETRY - 60;
$job = aivCycle($svc);
$t->check(
    'a failed claim is still not started again just under an hour later',
    null === $job
);
\FOGTestArchive\Svc::$clockShift = ImageArchiveStore::CLAIM_RETRY + 60;
$job = aivCycle($svc);
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    'a failed claim is started again an hour later',
    ['kind' => 'claim', 'ftppath' => $noclaim] === $job
);
chmod($noclaim . '/.chunks/fog-aivA', 0755);

// A claim that cannot start at all (here: no setpriv, so startChunkIndex()
// returns false before any child) also waits the hour, and does not log
// the line of a claim that failed, as no child ran.
$nostart = $work . '/nostart';
mkdir($nostart);
touch($nostart . '/.mntcheck');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 8, 'ftppath' => $nostart, 'name' => 'n8']];
$savedSetpriv = \FOGTestArchive\Svc::$setpriv;
\FOGTestArchive\Svc::$setpriv = null;
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$t->check(
    'a claim that cannot start: no child, the ftppath is remembered, and no line of a failed claim is logged',
    null === $job && null === $svc->chunkIndexProc && isset($svc->archiveClaimFailed[$nostart])
        && [] === preg_grep('/cannot be claimed/', \FOGTestArchive\Svc::$log)
);
\FOGTestArchive\Svc::$setpriv = $savedSetpriv;
$job = aivCycle($svc);
$t->check(
    'a claim that could not start is not retried on the next pass, even though it could start now',
    null === $job && null === $svc->chunkIndexProc && [] === array_diff((array)scandir($nostart), ['.', '..', '.mntcheck'])
);

// Storage not mounted: the ftppath is there, .chunks/fog-aivA/pending is not. A
// pending row is not marked broken for it; it waits.
$unmounted = $work . '/unmounted';
mkdir($unmounted);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 6, 'ftppath' => $unmounted, 'name' => 'n6']];
$rowU = addRow($pdo, 17, 1, 6, 'pending', '.chunks/fog-aivA/pending/img17.gen1');
$svc = new \FOGTestArchive\Svc();
$svc->pass();
$t->check(
    'with no .chunks/fog-aivA/pending at all (not mounted), a pending row stays pending, and no folder or child is made',
    ['pending', '.chunks/fog-aivA/pending/img17.gen1', 0] === rowOf($pdo, $rowU)
        && null === $svc->chunkIndexProc && [] === array_diff((array)scandir($unmounted), ['.', '..'])
);
// The same fixture with the archive off: the pass settles the row, and the
// settle's own not-mounted rule keeps it pending (#2857 did not touch it).
aivGlobalKeep(0);
$svc = new \FOGTestArchive\Svc();
$svc->pass();
aivGlobalKeep(2);
$t->check(
    'the archive off and the same not-mounted storage: the pending row stays pending, no folder or child is made',
    ['pending', '.chunks/fog-aivA/pending/img17.gen1', 0] === rowOf($pdo, $rowU)
        && null === $svc->chunkIndexProc && [] === array_diff((array)scandir($unmounted), ['.', '..'])
);
$pdo->prepare('DELETE FROM `imageArchive` WHERE `iaID` = ?')->execute([$rowU]);

// ---------------------------------------------------------------------------
// The generations: 2 and 3 share most chunks, 4 shares most with 3.
// ---------------------------------------------------------------------------
$root = $work . '/images';
$p1 = aivSeeded('fog-archive-p1-', 1200000);
$p2 = aivSeeded('fog-archive-p2-', 300000);
$mbr = aivSeeded('fog-archive-mbr-', 512);
$gen2 = ['d1p1.img' => $p1, 'd1.mbr' => $mbr, 'sub/d1p2.img' => $p2];
$gen3 = [
    'd1p1.img' => substr_replace($p1, aivSeeded('fog-archive-x-', 30000), 600000, 30000),
    'd1.mbr' => $mbr,
    'sub/d1p2.img' => $p2 . aivSeeded('fog-archive-tail-', 40000),
];
$gen4 = $gen3;
$gen4['d1p1.img'] = substr_replace($gen3['d1p1.img'], aivSeeded('fog-archive-y-', 30000), 200000, 30000);
// The live image, which the recipes must never need.
putFiles($root . '/img7', $gen4);
touch($root . '/.mntcheck');
putFiles($root . '/.chunks/fog-aivA/pending/img7.gen2', $gen2);
putFiles($root . '/.chunks/fog-aivA/pending/img7.gen3', $gen3);
// Node rows 3 and 4 are this machine's; 5 shares the ftppath and is
// disabled, so _myNodes() does not return it. 6 and 9 are the ones above.
foreach ([[3, $root, 1], [4, $root . '/', 1], [5, $root, 0], [6, $unmounted, 1], [9, $bare, 1]] as $node) {
    $pdo->prepare('INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmFTPPath`, `ngmIsEnabled`) VALUES (?, ?, ?)')
        ->execute($node);
}
\FOGTestArchive\Svc::$nodes = [
    (object)['id' => 3, 'ftppath' => $root, 'name' => 'n3'],
    // A second node row of the same machine and the same ftppath.
    (object)['id' => 4, 'ftppath' => $root, 'name' => 'n4'],
];

// ---------------------------------------------------------------------------
// The path rules of archive-ingest, run directly.
// ---------------------------------------------------------------------------
foreach (['../img7', '.chunks/fog-aivA/store/aa', '.chunks/fog-aivA/pending/../img7', '.chunks/fog-aivA/pending/', 'img7'] as $bad) {
    list($rc, $err) = aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA',$bad, '7', '9']);
    $t->check(
        "archive-ingest refuses the pending path $bad: one stderr line, a non-zero exit, nothing written",
        0 !== $rc && 1 === substr_count($err, "\n") && false !== strpos($err, 'Archive path refused')
            && !file_exists($root . '/.chunks/fog-aivA/archive')
    );
}
mkdir($work . '/elsewhere');
file_put_contents($work . '/elsewhere/secret', 'not an image');
symlink($work . '/elsewhere', $root . '/.chunks/fog-aivA/pending/lnk.gen1');
list($rc, $err) = aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA','.chunks/fog-aivA/pending/lnk.gen1', '7', '1']);
$t->check(
    'archive-ingest refuses a pending folder that is a symbolic link: one stderr line, nothing written, the target intact',
    1 === $rc && 1 === substr_count($err, "\n")
        && !file_exists($root . '/.chunks/fog-aivA/archive/7/1')
        && 'not an image' === file_get_contents($work . '/elsewhere/secret')
);
// A link inside a pending folder is skipped, never followed.
symlink($work . '/elsewhere/secret', $root . '/.chunks/fog-aivA/pending/img7.gen2/evil.img');

// ---------------------------------------------------------------------------
// Ingest of generation 2, then 3: recipes, .done, store chunks, dedupe.
// ---------------------------------------------------------------------------
$archives = new ImageArchiveManager();
$rowA = addRow($pdo, 7, 2, 3, 'pending', '.chunks/fog-aivA/pending/img7.gen2');
$rowB = addRow($pdo, 7, 3, 4, 'pending', '.chunks/fog-aivA/pending/img7.gen3');
foreach ([2, 3, 4] as $g) {
    $pdo->prepare(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . ' VALUES (7, ?, ?, 1, ?, ?)'
    )->execute([$g, 'd1.mbr', str_repeat('a', 64), '2030-01-01 10:00:00']);
}
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$t->check(
    'the first pass starts one child, the ingest of the oldest pending generation (2), for the two node rows of one ftppath',
    ['kind' => 'ingest', 'id' => $rowA, 'imageID' => 7, 'generation' => 2, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job
);
$recipes2 = array_map('basename', (array)glob($root . '/.chunks/fog-aivA/archive/7/2/{*,.done,sub/*}', GLOB_BRACE));
sort($recipes2);
$t->check(
    'generation 2 becomes one recipe per regular file (sub/ keeps its path) and a .done; the link inside is skipped',
    ['.done', 'd1.mbr.idx', 'd1p1.img.idx', 'd1p2.img.idx', 'sub'] === $recipes2
        && is_file($root . '/.chunks/fog-aivA/archive/7/2/sub/d1p2.img.idx')
        && !file_exists($root . '/.chunks/fog-aivA/archive/7/2/evil.img.idx')
        && 'not an image' === file_get_contents($work . '/elsewhere/secret')
);
$t->check('the pending folder of generation 2 is gone', !file_exists($root . '/.chunks/fog-aivA/pending/img7.gen2'));
$t->check(
    'the reap writes nothing to the database: the row is still pending until the next pass',
    ['pending', '.chunks/fog-aivA/pending/img7.gen2', 0] === rowOf($pdo, $rowA)
);
$doneA = ImageArchiveStore::readDone($root, 'fog-aivA',7, 2);
$storeA = storeMap($root);
$t->check(
    'the store holds one raw file per chunk at store/<aa>/<bb>/<sha256>, and .done counts the bytes newly written',
    null !== $doneA && $doneA['bytes'] === storeBytes($root) && $doneA['bytes'] > 0
        && count($storeA) === count(array_unique(array_merge(chunkShas($p1), chunkShas($p2), chunkShas($mbr))))
);

$job = aivCycle($svc);
$t->check(
    'the next pass completes generation 2 from .done: archived, iaBytes from .done, the pending path cleared',
    ['archived', '', $doneA['bytes']] === rowOf($pdo, $rowA)
);
$t->check('the same pass starts the ingest of generation 3', ['kind' => 'ingest', 'id' => $rowB, 'imageID' => 7, 'generation' => 3, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job);
$doneB = ImageArchiveStore::readDone($root, 'fog-aivA',7, 3);
$storeB = storeMap($root);
$t->check(
    'a chunk already in the store is not written again: every file of generation 2\'s chunks keeps its inode and mtime',
    $storeA === array_intersect_key($storeB, $storeA)
);
$t->check(
    'generation 3 adds only its new chunks: .done bytes = the store growth, well under its size',
    null !== $doneB && $doneB['bytes'] === storeBytes($root) - $doneA['bytes']
        && $doneB['bytes'] > 0 && $doneB['bytes'] < (int)(array_sum(array_map('strlen', $gen3)) / 4)
);

$job = aivCycle($svc);
$t->check(
    'generation 3 is archived with its bytes; two archived generations with N = 2: nothing is trimmed',
    ['archived', '', $doneB['bytes']] === rowOf($pdo, $rowB) && 'archived' === rowOf($pdo, $rowA)[0]
);
$t->check('with nothing to ingest, the pass sweeps', ['kind' => 'sweep', 'ftppath' => $root] === $job);
$t->check(
    'the sweep keeps every chunk a remaining recipe lists, and both recipe folders',
    $storeB === storeMap($root) && everyListedChunkStored($root)
        && is_dir($root . '/.chunks/fog-aivA/archive/7/2') && is_dir($root . '/.chunks/fog-aivA/archive/7/3')
);
// S6: the sweep writes stats.json. Generations 2 and 3 share most chunks:
// bytes is the distinct chunk bytes, logical is both generations whole.
$stats = ImageArchiveStore::readStats($root, 'fog-aivA');
list($uniqueCount, $uniqueBytes) = uniqueChunks([$gen2, $gen3]);
$logical = array_sum(array_map('strlen', $gen2)) + array_sum(array_map('strlen', $gen3));
$t->check(
    'the sweep writes stats.json: chunks and bytes are the distinct chunks of generations 2 and 3, logical is both sizes (got ' . json_encode($stats) . ')',
    null !== $stats && $uniqueCount === $stats['chunks'] && $uniqueBytes === $stats['bytes']
        && $logical === $stats['logical'] && $stats['bytes'] < $logical
        && $stats['at'] > 0 && $stats['at'] <= \time()
);
$t->check(
    'a sweep with the same inputs is not run again on the next pass',
    null === aivCycle($svc)
);
// The pass copies the file into one row for each of this machine's node rows
// on the ftppath (3 and 4), and none for node 5, which shares the ftppath
// but is not this machine's.
$want = [$stats['chunks'], $stats['bytes'], $stats['logical'], $stats['at']];
$t->check(
    'the pass writes the statistics row of nodes 3 and 4, and none for node 5 (got ' . json_encode(statsRows($pdo)) . ')',
    [3 => $want, 4 => $want] === statsRows($pdo)
);
// A row whose iasAt equals the file's `at` is not written again.
$pdo->exec('UPDATE `imageArchiveStats` SET `iasChunks` = 999 WHERE `iasNodeID` = 3');
aivCycle($svc);
$t->check(
    'with the file\'s `at` unchanged, the pass writes no row',
    999 === (statsRows($pdo)[3][0] ?? null)
);
// A new `at` (the next sweep) writes both rows again.
$statsFile = $root . '/.chunks/fog-aivA/stats.json';
$newer = ['chunks' => 5, 'bytes' => 50, 'logical' => 500, 'at' => $stats['at'] + 60];
file_put_contents($statsFile, json_encode($newer));
aivCycle($svc);
$t->check(
    'a new `at` in stats.json writes the row of both nodes again',
    [3 => [5, 50, 500, $stats['at'] + 60], 4 => [5, 50, 500, $stats['at'] + 60]] === statsRows($pdo)
);
// The reader takes only ints of 0 or more, from a regular file of at most
// 1 MiB, never through a link.
$bad = [
    'a negative value' => json_encode(['chunks' => -1] + $newer),
    'a string value' => json_encode(['bytes' => '50'] + $newer),
    'a float value' => json_encode(['logical' => 1.5] + $newer),
    'a missing key' => json_encode(['chunks' => 5, 'bytes' => 50, 'logical' => 500]),
    'not JSON' => 'nope',
    'over 1 MiB' => json_encode($newer + ['pad' => str_repeat('x', 1048576)])
];
foreach ($bad as $label => $text) {
    file_put_contents($statsFile, $text);
    $t->check("readStats() refuses stats.json with $label", null === ImageArchiveStore::readStats($root, 'fog-aivA'));
}
unlink($statsFile);
file_put_contents($work . '/stats-target.json', json_encode($newer));
symlink($work . '/stats-target.json', $statsFile);
$t->check('readStats() refuses a stats.json that is a link', null === ImageArchiveStore::readStats($root, 'fog-aivA'));
unlink($statsFile);
file_put_contents($statsFile, json_encode($newer));
// The recipes depend on the store alone.
aivRmTree($root . '/img7');
$t->check(
    'with the live image deleted, every file of generations 2 and 3 rebuilds from its recipe and the store, and its sha256 equals the recipe header and .done',
    rebuildsWhole($root, 7, 2, $gen2) && rebuildsWhole($root, 7, 3, $gen3)
);

// ---------------------------------------------------------------------------
// An ingest error: the pending folder and row stay, no recipe folder.
// ---------------------------------------------------------------------------
$okData = aivSeeded('fog-archive-ok-', 70000);
putFiles($root . '/.chunks/fog-aivA/pending/img10.gen1', ['a-ok.img' => $okData, 'b-bad.img' => 'x']);
chmod($root . '/.chunks/fog-aivA/pending/img10.gen1/b-bad.img', 0000);
$rowD = addRow($pdo, 10, 1, 3, 'pending', '.chunks/fog-aivA/pending/img10.gen1');
\FOGTestArchive\Svc::$log = [];
$job = aivCycle($svc);
$childLines = preg_grep('/^ \| archive of generation 1 of image ID 10 /', \FOGTestArchive\Svc::$log);
$t->check(
    'an ingest error: the child exits non-zero with one stderr line, and the reap logs it and the failure',
    ['kind' => 'ingest', 'id' => $rowD, 'imageID' => 10, 'generation' => 1, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job
        && 1 === count($childLines)
        && false !== strpos((string)end(\FOGTestArchive\Svc::$log), 'Archive failed for generation 1 of image ID 10')
);
$t->check(
    'an ingest error leaves the pending folder and the pending row unchanged, and no recipe folder',
    ['pending', '.chunks/fog-aivA/pending/img10.gen1', 0] === rowOf($pdo, $rowD)
        && is_file($root . '/.chunks/fog-aivA/pending/img10.gen1/a-ok.img')
        && !file_exists($root . '/.chunks/fog-aivA/archive/10')
);
$okShas = chunkShas($okData);
$t->check(
    'the store files the failed ingest wrote stay until a sweep',
    [] === array_diff($okShas, array_keys(storeMap($root)))
);

// ---------------------------------------------------------------------------
// Retention: a third archived generation with N = 2 trims the oldest.
// ---------------------------------------------------------------------------
putFiles($root . '/.chunks/fog-aivA/pending/img7.gen4', $gen4);
$rowC = addRow($pdo, 7, 4, 3, 'pending', '.chunks/fog-aivA/pending/img7.gen4');
$job = aivCycle($svc);
$t->check(
    'the failed row waits: the next ingest is generation 4',
    ['kind' => 'ingest', 'id' => $rowC, 'imageID' => 7, 'generation' => 4, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job
);
$job = aivCycle($svc);
$t->check(
    'with N = 2 and three archived generations, the oldest (2) becomes deleting; 3 and 4 stay archived',
    'deleting' === rowOf($pdo, $rowA)[0] && 'archived' === rowOf($pdo, $rowB)[0] && 'archived' === rowOf($pdo, $rowC)[0]
);
$t->check(
    'nothing else to ingest but the failed row: this pass sweeps, and the next tries the row again',
    ['kind' => 'sweep', 'ftppath' => $root] === $job
);
$only2 = array_diff(array_merge(chunkShas($p1), chunkShas($p2)), array_keys(array_flip(array_merge(
    chunkShas($gen3['d1p1.img']),
    chunkShas($gen4['d1p1.img']),
    chunkShas($gen3['sub/d1p2.img'])
))));
$t->check(
    'the sweep deletes the recipe folder of the deleting generation, the chunks only it needed and the failed ingest\'s leftovers, and keeps every chunk of 3 and 4',
    !file_exists($root . '/.chunks/fog-aivA/archive/7/2')
        && count($only2) > 0 && [] === array_intersect($only2, array_keys(storeMap($root)))
        && [] === array_intersect($okShas, array_keys(storeMap($root)))
        && everyListedChunkStored($root)
        && rebuildsWhole($root, 7, 3, $gen3) && rebuildsWhole($root, 7, 4, $gen4)
);
$t->check(
    'the deleting row stays until the parent sees its recipe folder gone',
    'deleting' === rowOf($pdo, $rowA)[0] && [2, 3, 4] === manifestGens($pdo, 7)
);
$job = aivCycle($svc);
$t->check(
    'then the generation\'s manifest rows and its imageArchive row are deleted; 3 and 4 keep theirs',
    null === rowOf($pdo, $rowA) && [3, 4] === manifestGens($pdo, 7)
);
$t->check('and the failed row is tried again', ['kind' => 'ingest', 'id' => $rowD, 'imageID' => 10, 'generation' => 1, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job);
// The image of the failed row is deleted: its row goes by cascade.
$pdo->prepare('DELETE FROM `imageArchive` WHERE `iaID` = ?')->execute([$rowD]);

// ---------------------------------------------------------------------------
// One child at a time.
// ---------------------------------------------------------------------------
putFiles($root . '/.chunks/fog-aivA/pending/img11.gen1', ['d1p1.img' => aivSeeded('fog-archive-e-', 50000)]);
$rowE = addRow($pdo, 11, 1, 3, 'pending', '.chunks/fog-aivA/pending/img11.gen1');
/**
 * How many children the setpriv stand-ins started so far.
 */
function launches(string $stubs): int
{
    return substr_count((string)@file_get_contents($stubs . '/launches'), "launch\n");
}

/**
 * Waits, up to 30 seconds, until more than $count launches are recorded:
 * a forked stand-in may be slow to write its line under load.
 *
 * @return int the count then
 */
function aivLaunchesAbove(string $stubs, int $count): int
{
    for ($i = 0; $i < 600 && launches($stubs) <= $count; $i++) {
        usleep(50000);
    }
    return launches($stubs);
}
\FOGTestArchive\Svc::$setpriv = $slow;
$launched = launches($stubs);
$svc->startIndexSweep($root);
$indexProc = $svc->chunkIndexProc;
// The stand-in records its own launch first: wait for it, before counting.
$before = aivLaunchesAbove($stubs, $launched);
$svc->pass();
// Wait past the stand-in's sleep, so any child the pass started has
// recorded its launch.
aivReap($svc);
usleep(500000);
$t->check(
    'while a chunk-index child runs, the pass starts no archive job (no second launch)',
    null !== $indexProc && null === $indexProc['job'] && $before === launches($stubs)
        && ['pending', '.chunks/fog-aivA/pending/img11.gen1', 0] === rowOf($pdo, $rowE)
        && !file_exists($root . '/.chunks/fog-aivA/archive/11')
);
\FOGTestArchive\Svc::$settings['IMAGECHUNKINDEX'] = 1;
$svc->pass();
$archiveProc = $svc->chunkIndexProc;
$t->check(
    'with IMAGECHUNKINDEX 1 and its sweep due, the pass still starts the archive job',
    null !== $archiveProc && ['kind' => 'ingest', 'id' => $rowE, 'imageID' => 11, 'generation' => 1, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $archiveProc['job']
);
$before = aivLaunchesAbove($stubs, $before);
$svc->_chunkSweepDue = [3 => [0 => ['ftppath' => $root, 'label' => 'n']]];
$svc->indexSweep();
usleep(500000);
$t->check(
    'while an archive child runs, the chunk-index sweep does not start (no second launch)',
    $archiveProc === $svc->chunkIndexProc && $before === launches($stubs)
);
aivReap($svc);
\FOGTestArchive\Svc::$settings['IMAGECHUNKINDEX'] = 0;
\FOGTestArchive\Svc::$setpriv = $fast;
aivCycle($svc);
$t->check('and the archive job completes', 'archived' === rowOf($pdo, $rowE)[0]);

// ---------------------------------------------------------------------------
// .done already written: completed from it, never ingested again.
// ---------------------------------------------------------------------------
$gen12 = ['d1p1.img' => aivSeeded('fog-archive-f-', 90000)];
putFiles($root . '/.chunks/fog-aivA/pending/img12.gen1', $gen12);
list($rc) = aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA','.chunks/fog-aivA/pending/img12.gen1', '12', '1']);
// A crash after .done, before the delete: the folder is back.
putFiles($root . '/.chunks/fog-aivA/pending/img12.gen1', $gen12 + ['marker' => 'x']);
$doneStat = aivStat($root . '/.chunks/fog-aivA/archive/12/1/.done');
$idxStat = aivStat($root . '/.chunks/fog-aivA/archive/12/1/d1p1.img.idx');
list($rc2, $err2) = aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA','.chunks/fog-aivA/pending/img12.gen1', '12', '1']);
$t->check(
    'archive-ingest with a .done exits 0 and ingests nothing: the folder and the recipe stay as they are',
    0 === $rc && 0 === $rc2 && '' === $err2 && is_file($root . '/.chunks/fog-aivA/pending/img12.gen1/marker')
        && $doneStat === aivStat($root . '/.chunks/fog-aivA/archive/12/1/.done')
        && $idxStat === aivStat($root . '/.chunks/fog-aivA/archive/12/1/d1p1.img.idx')
);
$rowF = addRow($pdo, 12, 1, 3, 'pending', '.chunks/fog-aivA/pending/img12.gen1');
$job = aivCycle($svc);
$t->check(
    'a .done with the pending folder still there: the row is completed, the folder deleted by the sweep, no ingest',
    ['archived', '', ImageArchiveStore::readDone($root, 'fog-aivA',12, 1)['bytes']] === rowOf($pdo, $rowF)
        && ['kind' => 'sweep', 'ftppath' => $root] === $job
        && !file_exists($root . '/.chunks/fog-aivA/pending/img12.gen1')
        && $idxStat === aivStat($root . '/.chunks/fog-aivA/archive/12/1/d1p1.img.idx')
);

// ---------------------------------------------------------------------------
// A pending row with no folder: completed from .done, else broken. N = 0
// trims nothing.
// ---------------------------------------------------------------------------
putFiles($root . '/.chunks/fog-aivA/pending/img13.gen3', ['d1p1.img' => aivSeeded('fog-archive-g-', 20000)]);
aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA','.chunks/fog-aivA/pending/img13.gen3', '13', '3']);
addRow($pdo, 13, 1, 3, 'archived', '');
addRow($pdo, 13, 2, 3, 'archived', '');
$rowG = addRow($pdo, 13, 3, 3, 'pending', '.chunks/fog-aivA/pending/img13.gen3');
$rowH = addRow($pdo, 14, 1, 3, 'pending', '.chunks/fog-aivA/pending/img14.gen1');
aivGlobalKeep(0);
aivCycle($svc);
$st = $pdo->prepare('SELECT `iaState` FROM `imageArchive` WHERE `iaImageID` = 13 ORDER BY `iaGeneration`');
$st->execute();
$t->check(
    'a pending row with no folder and a .done is completed',
    'archived' === rowOf($pdo, $rowG)[0] && rowOf($pdo, $rowG)[2] > 0
);
$t->check('a pending row with no folder and no .done becomes broken', 'broken' === rowOf($pdo, $rowH)[0]);
$t->check(
    'with N = 0 nothing is trimmed: all three archived generations stay',
    ['archived', 'archived', 'archived'] === $st->fetchAll(\PDO::FETCH_COLUMN)
        && 0 === $archives->trim(13, 0)
);
aivGlobalKeep(2);

// ---------------------------------------------------------------------------
// Rows gone by cascade: recipe folders, pending folders and chunks follow.
// ---------------------------------------------------------------------------
// An archive of node 5, which shares the ftppath and is disabled: this
// machine's pass never sees the node, but the sweep must keep its archive.
$gen16 = ['d1p1.img' => aivSeeded('fog-archive-h-', 60000)];
putFiles($root . '/.chunks/fog-aivA/pending/img16.gen1', $gen16);
aivRun($script, [$classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA','.chunks/fog-aivA/pending/img16.gen1', '16', '1']);
addRow($pdo, 16, 1, 5, 'archived', '', 1);
// There is no matching legacy alias for node 5. Its disabled pool still
// names this store through a symlink.
$aliasRoot = $root . '-pool-alias';
symlink($root, $aliasRoot);
register_shutdown_function(static function () use ($aliasRoot) { @unlink($aliasRoot); });
$pdo->prepare('UPDATE nfsGroupMembers SET ngmFTPPath = ? WHERE ngmID = 5')->execute([$aliasRoot . '-unused']);
$pdo->prepare('INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath) VALUES (5, ?, ?)')
    ->execute([$aliasRoot, '/another-ftp-alias']);
$t->check('a disabled node record is found by its real pool directory', in_array(5, $archives->nodeIDsWithPath($root), true));
$only12 = array_diff(chunkShas($gen12['d1p1.img']), chunkShas($gen4['d1p1.img']));
// #3158 (D5): image 12 goes to Recently Deleted first. Its rows go with it
// and are in its saved copy, so the sweep keeps its archive.
$st = $pdo->prepare('SELECT * FROM `imageArchive` WHERE `iaImageID` = 12');
$st->execute();
$saved12 = $st->fetchAll(\PDO::FETCH_ASSOC);
$delete12 = static function () use ($pdo, $saved12) {
    $pdo->prepare('DELETE FROM `imageArchive` WHERE `iaImageID` = 12')->execute();
    $pdo->prepare('INSERT INTO `deletedObjects` (`doID`, `doType`, `doSnapshot`) VALUES (1, ?, ?)')
        ->execute(['image', json_encode([
            'root' => ['row' => ['imageID' => '12', 'imagePath' => 'img12']],
            'tables' => ['imageArchive' => $saved12]
        ])]);
};
$restore12 = static function () use ($pdo, $saved12) {
    $pdo->prepare('DELETE FROM `deletedObjects`')->execute();
    foreach ($saved12 as $row) {
        $pdo->prepare(
            'INSERT INTO `imageArchive` (`' . implode('`, `', array_keys($row)) . '`) VALUES ('
            . implode(', ', array_fill(0, count($row), '?')) . ')'
        )->execute(array_values($row));
    }
};
// A delete and a restore both land while the pass reads its lists (#3523).
$fakeDb->before = [['binnedKeep', static function () {
}], ['keepList', $delete12], ['binnedKeep', $restore12]];
aivCycle($svc);
$t->check(
    'an image that is deleted and restored while the pass reads its lists keeps its archive (#3523)',
    $fakeDb->allRan() && file_exists($root . '/.chunks/fog-aivA/archive/12')
);
// The delete alone.
$fakeDb->before = [['keepList', $delete12]];
aivCycle($svc);
$t->check(
    'an image that is deleted while the pass reads its lists keeps its archive (#3523)',
    $fakeDb->allRan() && file_exists($root . '/.chunks/fog-aivA/archive/12')
);
aivCycle($svc);
$t->check(
    'an image in Recently Deleted keeps its archive through the sweep (#3158)',
    count($saved12) > 0 && file_exists($root . '/.chunks/fog-aivA/archive/12')
        && everyListedChunkStored($root)
);
// Purged: the entry goes, and the next sweep treats the rows as gone.
$pdo->prepare('DELETE FROM `deletedObjects`')->execute();
aivCycle($svc);
$t->check(
    'after a cascade, the next sweep deletes the recipe folder with no row and the chunks only it needed',
    !file_exists($root . '/.chunks/fog-aivA/archive/12')
        && count($only12) > 0 && [] === array_intersect($only12, array_keys(storeMap($root)))
        && everyListedChunkStored($root) && rebuildsWhole($root, 7, 4, $gen4)
);
$t->check(
    'the sweep keeps and rebuilds the disabled node archive through its pool alias',
    rebuildsWhole($root, 16, 1, $gen16)
);
$t->check(
    'a pending folder no row names stays while it is under 24 hours old (S1 renames before it inserts)',
    is_dir($root . '/.chunks/fog-aivA/pending/img10.gen1') && is_link($root . '/.chunks/fog-aivA/pending/lnk.gen1')
);
$inFlight = '.chunks/fog-aivA/pending/old-name.img116.gen1';
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageDataState)"
    . " VALUES (116, 'changing', 'new-name', 1, 1, 2)");
addRow($pdo, 116, 1, 3, 'broken', '');
putFiles($root . '/' . $inFlight, ['disk.img' => 'engine data']);
\FOGTestArchive\Svc::$clockShift = 2 * 86400;
$job = aivCycle($svc);
// One check per condition, so a failure names the one that broke.
$t->check(
    'once over 24 hours old, the pass starts a sweep (got ' . json_encode($job) . ')',
    ['kind' => 'sweep', 'ftppath' => $root] === $job
);
$t->check(
    'once over 24 hours old, the sweep deletes the orphan pending folder',
    !file_exists($root . '/.chunks/fog-aivA/pending/img10.gen1')
);
$t->check('the sweep preserves a staged copy that belongs to a changing engine', is_file($root . '/' . $inFlight . '/disk.img'));
$pdo->exec('UPDATE images SET imageDataState = 0 WHERE imageID = 116');
aivCycle($svc);
$t->check('the sweep releases the staging hold when engine work ends', !file_exists($root . '/' . $inFlight));

$t->check(
    'once over 24 hours old, the sweep removes the orphan link',
    !is_link($root . '/.chunks/fog-aivA/pending/lnk.gen1')
);
$t->check(
    'the sweep never touches the link target',
    'not an image' === file_get_contents($work . '/elsewhere/secret')
);
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    'a delete list that emptied because the last sweep did its work does not start another sweep',
    null === aivCycle($svc)
);
// An ingest that finishes, then its row goes by cascade before any pass
// completes it: the keep list is the last sweep's again, and the sweep must
// still run, or the recipe folder stays until the next archived generation.
$gen21 = ['d1p1.img' => aivSeeded('fog-archive-j-', 60000)];
putFiles($root . '/.chunks/fog-aivA/pending/img21.gen1', $gen21);
$rowJ = addRow($pdo, 21, 1, 3, 'pending', '.chunks/fog-aivA/pending/img21.gen1');
$job = aivCycle($svc);
$only21 = array_diff(chunkShas($gen21['d1p1.img']), chunkShas($gen4['d1p1.img']));
$t->check(
    'the ingest of a new row runs and writes its recipe folder',
    ['kind' => 'ingest', 'id' => $rowJ, 'imageID' => 21, 'generation' => 1, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job && rebuildsWhole($root, 21, 1, $gen21)
);
$pdo->prepare('DELETE FROM `imageArchive` WHERE `iaImageID` = 21')->execute();
$job = aivCycle($svc);
$t->check(
    'its row removed by cascade before it is completed: the next pass still sweeps its recipe folder and chunks',
    ['kind' => 'sweep', 'ftppath' => $root] === $job && !file_exists($root . '/.chunks/fog-aivA/archive/21')
        && count($only21) > 0 && [] === array_intersect($only21, array_keys(storeMap($root)))
        && everyListedChunkStored($root)
);
// The same, for an ingest that wrote .done and then could not delete its
// pending folder: it exits 1, and its recipe folder must still be swept.
$gen22 = ['d1p1.img' => aivSeeded('fog-archive-k-', 60000)];
putFiles($root . '/.chunks/fog-aivA/pending/img22.gen1', $gen22);
$rowK = addRow($pdo, 22, 1, 3, 'pending', '.chunks/fog-aivA/pending/img22.gen1');
chmod($root . '/.chunks/fog-aivA/pending', 0555);
$job = aivCycle($svc);
chmod($root . '/.chunks/fog-aivA/pending', 0755);
$only22 = array_diff(chunkShas($gen22['d1p1.img']), chunkShas($gen4['d1p1.img']));
$t->check(
    'an ingest that cannot delete its pending folder writes .done and leaves the folder',
    ['kind' => 'ingest', 'id' => $rowK, 'imageID' => 22, 'generation' => 1, 'ftppath' => $root, 'serverDir' => 'fog-aivA'] === $job
        && null !== ImageArchiveStore::readDone($root, 'fog-aivA',22, 1)
        && is_dir($root . '/.chunks/fog-aivA/pending/img22.gen1')
);
$pdo->prepare('DELETE FROM `imageArchive` WHERE `iaImageID` = 22')->execute();
$job = aivCycle($svc);
$t->check(
    'that row removed by cascade before it is completed: the next pass still sweeps its recipe folder and chunks',
    ['kind' => 'sweep', 'ftppath' => $root] === $job && !file_exists($root . '/.chunks/fog-aivA/archive/22')
        && count($only22) > 0 && [] === array_intersect($only22, array_keys(storeMap($root)))
        && everyListedChunkStored($root)
);
aivRmTree($root . '/.chunks/fog-aivA/pending/img22.gen1');

// ---------------------------------------------------------------------------
// An unreadable recipe stops the sweep before any store file is deleted.
// ---------------------------------------------------------------------------
$orphan = $root . '/.chunks/fog-aivA/store/ff/ff/' . str_repeat('f', 64);
putFiles(dirname($orphan), [basename($orphan) => 'unreferenced']);
file_put_contents($root . '/.chunks/fog-aivA/archive/7/3/zz.idx', "not a recipe\n");
$keepArgs = ['--keep', '7/3', '7/4', '11/1', '13/3', '16/1', '--delete-pending'];
list($rc, $err) = aivRun($script, array_merge([$classFile, $root, 'archive-sweep', 'fog-aivA', 'aivA'], $keepArgs));
$t->check(
    'an unreadable recipe: the sweep exits non-zero naming it, and deletes no store file',
    1 === $rc && false !== strpos($err, 'zz.idx') && is_file($orphan)
);
unlink($root . '/.chunks/fog-aivA/archive/7/3/zz.idx');
// A kept generation folder that is a link hides its recipes: the same stop.
mkdir($work . '/elsewhere-gen');
symlink($work . '/elsewhere-gen', $root . '/.chunks/fog-aivA/archive/16/2');
list($rc, $err) = aivRun($script, array_merge([$classFile, $root, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '16/2'], array_slice($keepArgs, 1)));
$t->check(
    'a kept generation folder that is a link: the sweep exits non-zero naming it, and deletes no store file',
    1 === $rc && false !== strpos($err, '16/2') && is_file($orphan)
);
unlink($root . '/.chunks/fog-aivA/archive/16/2');
list($rc, $err) = aivRun($script, array_merge([$classFile, $root, 'archive-sweep', 'fog-aivA', 'aivA'], $keepArgs));
$t->check(
    'with every recipe readable, the sweep deletes the unreferenced chunk and prints the bytes freed',
    0 === $rc && !file_exists($orphan) && 1 === preg_match('/^Archive sweep freed 12 bytes\n$/D', $err)
        && everyListedChunkStored($root)
);
list($rc, $err) = aivRun($script, [$classFile, $root, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '../7', '--delete-pending']);
list($rc2, $err2) = aivRun($script, [$classFile, $root, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '--delete-pending', '.chunks/fog-aivA/store']);
$t->check(
    'archive-sweep refuses a keep entry that is not <id>/<gen>, and a pending path outside .chunks/fog-aivA/pending/, before deleting anything',
    1 === $rc && 1 === $rc2 && false !== strpos($err . $err2, 'Archive path refused')
        && is_dir($root . '/.chunks/fog-aivA/archive/7/3') && is_dir($root . '/.chunks/fog-aivA/store')
);

// ---------------------------------------------------------------------------
// Two FOG servers on one storage path (one NAS): each has its own folder,
// .chunks/fog-<ID>, and touches nothing of the other's (#2331, S2b).
// ---------------------------------------------------------------------------
$shared = $work . '/shared';
mkdir($shared);
touch($shared . '/.mntcheck');
$sharedData = ['d1p1.img' => aivSeeded('fog-archive-shared-', 70000)];
putFiles($shared . '/.chunks/fog-aivA/pending/imgA.gen1', $sharedData);
putFiles($shared . '/.chunks/fog-aivB/pending/imgB.gen1', $sharedData);
// Only node 50 is in the node table: B's service gets its node from the
// node list double, as each FOG server has its own database.
$pdo->prepare('INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmFTPPath`, `ngmIsEnabled`) VALUES (?, ?, ?)')
    ->execute([50, $shared, 1]);
$rowSA = addRow($pdo, 31, 1, 50, 'pending', '.chunks/fog-aivA/pending/imgA.gen1');
$rowSB = addRow($pdo, 32, 1, 51, 'pending', '.chunks/fog-aivB/pending/imgB.gen1');
$tree = function (string $sd) use ($shared) {
    return aivSnapshot($shared . '/.chunks/' . $sd);
};

\FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivA';
\FOGTestArchive\Svc::$nodes = [(object)['id' => 50, 'ftppath' => $shared, 'name' => 'n50']];
$beforeB = $tree('fog-aivB');
$svcA = new \FOGTestArchive\Svc();
// #2857: no owner file yet, so the first pass claims the folder and starts
// no ingest; the next pass ingests.
$job = aivCycle($svcA);
$t->check(
    'the archive on and no owner file: the pass starts archive-claim for the ftppath, not the ingest, and the owner file is written',
    ['kind' => 'claim', 'ftppath' => $shared] === $job && is_file($shared . '/.chunks/fog-aivA/owner')
        && !is_file($shared . '/.chunks/fog-aivA/archive/31/1/.done')
);
$job = aivCycle($svcA);
$t->check(
    'server A ingests its pending generation into .chunks/fog-aivA: one recipe, one .done, an owner file',
    ['kind' => 'ingest', 'id' => $rowSA, 'imageID' => 31, 'generation' => 1, 'ftppath' => $shared, 'serverDir' => 'fog-aivA'] === $job
        && rebuildsWhole($shared, 31, 1, $sharedData, 'fog-aivA')
        && is_file($shared . '/.chunks/fog-aivA/owner')
        && 1 === preg_match(
            '/^aivA ' . preg_quote(\FOGTestArchive\Svc::$machineId, '/') . ' \S+\n$/D',
            (string)file_get_contents($shared . '/.chunks/fog-aivA/owner')
        )
);
$t->check('server A\'s ingest changed nothing in server B\'s folder', $beforeB === $tree('fog-aivB'));

\FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivB';
\FOGTestArchive\Svc::$nodes = [(object)['id' => 51, 'ftppath' => $shared, 'name' => 'n51']];
$afterA = $tree('fog-aivA');
$svcB = new \FOGTestArchive\Svc();
aivCycle($svcB);
$job = aivCycle($svcB);
$t->check(
    'server B ingests its pending generation into .chunks/fog-aivB, rebuilt whole from its own recipe and store',
    ['kind' => 'ingest', 'id' => $rowSB, 'imageID' => 32, 'generation' => 1, 'ftppath' => $shared, 'serverDir' => 'fog-aivB'] === $job
        && rebuildsWhole($shared, 32, 1, $sharedData, 'fog-aivB')
        && is_file($shared . '/.chunks/fog-aivB/owner')
);
$t->check('server B\'s ingest changed nothing in server A\'s folder', $afterA === $tree('fog-aivA'));
$mapA = storeMap($shared, 'fog-aivA');
$mapB = storeMap($shared, 'fog-aivB');
$t->check(
    'the two stores hold the same chunk ids as separate files: chunks are not shared between servers',
    [] !== $mapA && array_keys($mapA) === array_keys($mapB)
        && [] === array_intersect(array_column($mapA, 0), array_column($mapB, 0))
);

// Each sweeps: its own pending folder goes, the other's tree is untouched.
$afterA = $tree('fog-aivA');
for ($i = 0; $i < 3; $i++) {
    aivCycle($svcB);
}
$t->check(
    'server B\'s sweep deletes B\'s own pending folder and leaves server A\'s folder byte for byte as it was',
    !file_exists($shared . '/.chunks/fog-aivB/pending/imgB.gen1')
        && $afterA === $tree('fog-aivA')
        && rebuildsWhole($shared, 32, 1, $sharedData, 'fog-aivB')
);
\FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivA';
\FOGTestArchive\Svc::$nodes = [(object)['id' => 50, 'ftppath' => $shared, 'name' => 'n50']];
$afterB = $tree('fog-aivB');
for ($i = 0; $i < 3; $i++) {
    aivCycle($svcA);
}
$t->check(
    'server A\'s sweep deletes A\'s own pending folder and leaves server B\'s folder byte for byte as it was',
    !file_exists($shared . '/.chunks/fog-aivA/pending/imgA.gen1')
        && $afterB === $tree('fog-aivB')
        && rebuildsWhole($shared, 31, 1, $sharedData, 'fog-aivA')
);
// A sweep told to delete a pending folder of the other server refuses.
putFiles($shared . '/.chunks/fog-aivB/pending/imgX.gen1', ['x' => 'keep me']);
$afterB = $tree('fog-aivB');
list($rc, $err) = aivRun(
    $script,
    [$classFile, $shared, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '31/1', '--delete-pending', '.chunks/fog-aivB/pending/imgX.gen1']
);
$t->check(
    'a sweep of server A told to delete a pending folder of server B refuses and deletes nothing',
    1 === $rc && false !== strpos($err, 'Archive path refused') && $afterB === $tree('fog-aivB')
);
// A sweep that keeps nothing empties A's archive and store, and B's stays.
list($rc, $err) = aivRun($script, [$classFile, $shared, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '--delete-pending']);
$t->check(
    'a sweep of server A that keeps nothing deletes every recipe and chunk of A and none of B\'s',
    0 === $rc && [] === storeMap($shared, 'fog-aivA') && !file_exists($shared . '/.chunks/fog-aivA/archive/31/1')
        && $afterB === $tree('fog-aivB')
        && rebuildsWhole($shared, 32, 1, $sharedData, 'fog-aivB')
);

// ---------------------------------------------------------------------------
// An owner file that names another machine: no job, nothing changes.
// ---------------------------------------------------------------------------
$claimed = $work . '/claimed';
mkdir($claimed);
putFiles($claimed . '/.chunks/fog-aivA/pending/img40.gen1', ['d1p1.img' => aivSeeded('fog-archive-claimed-', 30000)]);
file_put_contents($claimed . '/.chunks/fog-aivA/owner', "aivA some-other-machine other-host\n");
$rowCl = addRow($pdo, 40, 1, 52, 'pending', '.chunks/fog-aivA/pending/img40.gen1');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 52, 'ftppath' => $claimed, 'name' => 'n52']];
$beforeClaim = aivSnapshot($claimed);
$launches = count((array)file($stubs . '/launches'));
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$t->check(
    'an owner file naming another machine id: the pass starts no child, changes no row, and logs the claim',
    null === $job && $launches === count((array)file($stubs . '/launches'))
        && ['pending', '.chunks/fog-aivA/pending/img40.gen1', 0] === rowOf($pdo, $rowCl)
        && [] !== preg_grep('/claimed by another FOG server \(other-host\)/', \FOGTestArchive\Svc::$log)
);
$t->check('...and nothing on disk changed', $beforeClaim === aivSnapshot($claimed));
list($rc, $err) = aivRun(
    $script,
    [$classFile, $claimed, 'archive-ingest', 'fog-aivA', 'aivA', '.chunks/fog-aivA/pending/img40.gen1', '40', '1']
);
$t->check(
    'the ingest child refuses a folder another machine claimed: one stderr line naming the claim, nothing written',
    1 === $rc && 1 === substr_count($err, "\n") && false !== strpos($err, 'claimed by another FOG server')
        && $beforeClaim === aivSnapshot($claimed)
);

// No usable FOG_UUID, or no machine id: the pass does nothing.
\FOGTestArchive\Svc::$settings['FOG_UUID'] = '+/ ';
$launches = count((array)file($stubs . '/launches'));
\FOGTestArchive\Svc::$log = [];
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'a FOG_UUID with no usable character: no archive work, and the log says why',
    null === $job && $launches === count((array)file($stubs . '/launches')) && $beforeClaim === aivSnapshot($claimed)
        && [] !== preg_grep('/Archive step skipped: the FOG_UUID/', \FOGTestArchive\Svc::$log)
);
\FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivA';
\FOGTestArchive\Svc::$machineId = '';
\FOGTestArchive\Svc::$log = [];
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'a machine with no id: no archive work, and the log says why',
    null === $job && $launches === count((array)file($stubs . '/launches')) && $beforeClaim === aivSnapshot($claimed)
        && [] !== preg_grep('/Archive step skipped: this machine has no id/', \FOGTestArchive\Svc::$log)
);
\FOGTestArchive\Svc::$machineId = ImageArchiveStore::localMachineId();

// ---------------------------------------------------------------------------
// The owner file is published exclusively: an owner another machine wrote
// between the claim's check and its write is never replaced.
// ---------------------------------------------------------------------------
$pub = $work . '/pub';
$ours = ImageArchiveStore::ownerLine('aivA', ImageArchiveStore::localMachineId(), 'our-host');
$theirs = "aivA other-machine other-host\n";
putFiles($pub . '/.chunks/fog-aivA', ['owner' => $theirs]);
$store = new ImageArchiveStore($pub, 'fog-aivA');
$published = $store->publishOwner($ours);
$t->check(
    'publishOwner() with an owner already there (another machine won the race): it publishes nothing, the owner is unchanged, no temp file is left',
    false === $published && $theirs === file_get_contents($pub . '/.chunks/fog-aivA/owner')
        && ['owner'] === array_values(array_diff((array)scandir($pub . '/.chunks/fog-aivA'), ['.', '..']))
);
unlink($pub . '/.chunks/fog-aivA/owner');
$published = $store->publishOwner($ours);
$t->check(
    'publishOwner() with no owner: it publishes the line, and no temp file is left',
    true === $published && $ours === file_get_contents($pub . '/.chunks/fog-aivA/owner')
        && ['owner'] === array_values(array_diff((array)scandir($pub . '/.chunks/fog-aivA'), ['.', '..']))
);
// claim() sees no owner, then another machine publishes before claim()'s
// own link: claim() must read the owner back and refuse.
$race = $work . '/race';
mkdir($race);
$racer = new class ($race, 'fog-aivA', $theirs) extends ImageArchiveStore {
    private $_ownerPath;
    private $_theirs;
    public function __construct(string $root, string $serverDir, string $theirs)
    {
        parent::__construct($root, $serverDir);
        $this->_ownerPath = $root . '/.chunks/' . $serverDir . '/owner';
        $this->_theirs = $theirs;
    }
    public function publishOwner(string $text): bool
    {
        // The other machine wins the race: its owner lands first.
        file_put_contents($this->_ownerPath, $this->_theirs);
        return parent::publishOwner($text);
    }
};
$t->check(
    'claim() when another machine publishes between its look and its link: it refuses, the other owner is kept',
    false === $racer->claim('aivA', ImageArchiveStore::localMachineId(), 'this-host')
        && $theirs === file_get_contents($race . '/.chunks/fog-aivA/owner')
);

// ---------------------------------------------------------------------------
// Storage without hard links (#3494): link() fails, and the owner file is
// published by a rename under a lock folder.
// ---------------------------------------------------------------------------
/**
 * The store on storage without hard links. $before runs at the failed link,
 * the point where another machine can act.
 */
class NoLinkStore extends ImageArchiveStore
{
    /** @var callable|null */
    public $before = null;

    protected function linkFile(string $from, string $to): bool
    {
        if (null !== $this->before) {
            ($this->before)();
        }
        return false;
    }
}
$names = function (string $root): array {
    return array_values(array_diff((array)scandir($root . '/.chunks/fog-aivA'), ['.', '..']));
};
$noLink = $work . '/nolink';
mkdir($noLink);
$t->check(
    'no hard links: the claim succeeds, the owner file is exact, and no lock and no temp file is left',
    true === (new NoLinkStore($noLink, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && "aivA machine-a host-a\n" === file_get_contents($noLink . '/.chunks/fog-aivA/owner')
        && ['owner'] === $names($noLink)
);
$t->check(
    'no hard links: a second machine is refused, the first can claim again, and the owner is not replaced',
    false === (new NoLinkStore($noLink, 'fog-aivA'))->claim('aivA', 'machine-b', 'host-b')
        && true === (new NoLinkStore($noLink, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && "aivA machine-a host-a\n" === file_get_contents($noLink . '/.chunks/fog-aivA/owner')
        && ['owner'] === $names($noLink)
);
// Machine B publishes between machine A's look and A's lock: A must look
// again under the lock.
$noLink2 = $work . '/nolink2';
mkdir($noLink2);
$won = null;
$a = new NoLinkStore($noLink2, 'fog-aivA');
$a->before = function () use ($noLink2, &$won) {
    file_put_contents($noLink2 . '/b.tmp', "aivA machine-b host-b\n");
    $won = rename($noLink2 . '/b.tmp', $noLink2 . '/.chunks/fog-aivA/owner');
};
$t->check(
    'no hard links, two machines at once: exactly one wins, and its owner file is not replaced',
    false === $a->claim('aivA', 'machine-a', 'host-a') && true === $won
        && "aivA machine-b host-b\n" === file_get_contents($noLink2 . '/.chunks/fog-aivA/owner')
        && ['owner'] === $names($noLink2)
);
// The same, one step later: B publishes and frees the lock just before A
// takes it. A holds the lock, sees B's owner and does not rename over it.
file_put_contents($noLink2 . '/a.tmp', "aivA machine-a host-a\n");
$locked = new \ReflectionMethod(ImageArchiveStore::class, '_publishLocked');
$locked->setAccessible(true);
$t->check(
    'no hard links, an owner that landed just before the lock was taken: it is not replaced, and the lock is released',
    false === $locked->invoke($a, $noLink2 . '/a.tmp', $noLink2 . '/.chunks/fog-aivA/owner')
        && "aivA machine-b host-b\n" === file_get_contents($noLink2 . '/.chunks/fog-aivA/owner')
        && ['owner'] === $names($noLink2)
);
// Three real processes at once, many times: exactly one owner each time.
$racerFile = $work . '/racer.php';
file_put_contents(
    $racerFile,
    '<?php declare(strict_types=1);'
    . 'require $argv[1]; require dirname($argv[1]) . "/ImageArchiveStore.php";'
    . 'class R extends \FOG\Util\ImageArchiveStore {'
    . ' protected function linkFile(string $a, string $b): bool { return false; } }'
    . 'while (microtime(true) < (float)$argv[4]) { usleep(50); }'
    . 'exit((new R($argv[2], "fog-aivA"))->claim("aivA", $argv[3], $argv[3]) ? 0 : 1);'
);
$bad = [];
for ($round = 0; $round < 15; $round++) {
    $dir = $work . '/race' . $round;
    mkdir($dir);
    $at = sprintf('%.4F', microtime(true) + 0.25);
    $procs = [];
    foreach (['machine-a', 'machine-b', 'machine-c'] as $id) {
        $procs[$id] = proc_open(
            [PHP_BINARY, $racerFile, $classFile, $dir, $id, $at],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
    }
    $winners = [];
    foreach ($procs as $id => $proc) {
        if (0 === proc_close($proc)) {
            $winners[] = $id;
        }
    }
    clearstatcache();
    if (1 !== count($winners) || ['owner'] !== $names($dir)
        || "aivA {$winners[0]} {$winners[0]}\n" !== file_get_contents($dir . '/.chunks/fog-aivA/owner')
    ) {
        $bad[] = $round . ':' . implode(',', $winners);
    }
}
$t->check('no hard links, three processes at once, 15 rounds: one winner each time, and the owner names it (' . implode(' ', $bad) . ')', [] === $bad);
// A lock that a crash left: machine B took it over, and machine A,
// which read the age of that lock before, goes on only now. The functions of
// the class's own namespace run in place of PHP's, in a process of its own.
$stepFile = $work . '/step.php';
file_put_contents(
    $stepFile,
    '<?php namespace FOG\Util;'
    . 'class Step { public static $at; public static $a; public static $lie = false; public static $won = 0;'
    . ' public static function run(string $at): void { if ($at !== self::$at) { return; }'
    . '  self::$at = ""; self::$lie = true;'
    . '  try { self::$won += (int)(self::$a)("machine-a"); } catch (\Throwable $e) { } self::$lie = false; } }'
    // The temp file has the process ID in its name: each machine has its own.
    . 'function getmypid() { return "" === Step::$at ? 2 : 1; }'
    . 'function rename($a, $b) { if ("owner" === basename($b)) { Step::run("publish"); } return \rename($a, $b); }'
    . 'function mkdir($p, $m = 0777, $r = false) { $ok = \mkdir($p, $m, $r);'
    . ' if ($ok && "owner.lock" === basename($p)) { Step::run("lock"); }'
    . ' if ($ok && "owner.lock" === basename(dirname($p))) { Step::run("mark"); } return $ok; }'
    . 'function filemtime($p) { if (Step::$lie && "owner.lock" === basename($p)) { Step::$lie = false; return 1; }'
    . ' return \filemtime($p); }'
    . 'require $argv[1]; require dirname($argv[1]) . "/ImageArchiveStore.php";'
    . 'class R extends ImageArchiveStore { protected function linkFile(string $a, string $b): bool { return false; } }'
    . 'Step::$at = $argv[3];'
    . 'Step::$a = function ($id) use ($argv) { return (new R($argv[2], "fog-aivA"))->claim("aivA", $id, $id); };'
    . '$won = (int)(Step::$a)("machine-b"); echo Step::$won + $won, "" === Step::$at ? "" : " step not met";'
);
foreach (['publish' => '1', 'lock' => '0', 'mark' => '0'] as $step => $expected) {
    $dir = $work . '/step-' . $step;
    mkdir($dir . '/.chunks/fog-aivA/owner.lock', 0755, true);
    touch($dir . '/.chunks/fog-aivA/owner.lock', \time() - ImageArchiveStore::CLAIM_LOCK_AGE - 60);
    $proc = proc_open(
        [PHP_BINARY, $stepFile, $classFile, $dir, $step],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    $got = (string)stream_get_contents($pipes[1]);
    proc_close($proc);
    clearstatcache();
    $t->check(
        "a slow machine moves the new lock, at the step '$step' of its holder: $expected winners (got $got), nothing is left, and the next claim works",
        $expected === $got && ('1' === $got ? ['owner'] : []) === $names($dir)
            && true === (new NoLinkStore($dir, 'fog-aivA'))->claim('aivA', 'machine-b', 'machine-b')
    );
}
// A lock another machine holds now: the claim fails, and a later one works.
$noLink3 = $work . '/nolink3';
$lock = $noLink3 . '/.chunks/fog-aivA/owner.lock';
mkdir($lock, 0755, true);
$t->check(
    'no hard links, a fresh lock of another machine: the claim fails, the lock stays, no owner and no temp file',
    false === (new NoLinkStore($noLink3, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && ['owner.lock'] === $names($noLink3)
);
rmdir($lock);
$t->check(
    'the lock is released: the next claim works',
    true === (new NoLinkStore($noLink3, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && ['owner'] === $names($noLink3)
);
// A lock a crash left, older than CLAIM_LOCK_AGE.
unlink($noLink3 . '/.chunks/fog-aivA/owner');
mkdir($lock);
touch($lock, \time() - ImageArchiveStore::CLAIM_LOCK_AGE - 60);
$t->check(
    'no hard links, a lock older than 10 minutes: it is taken over, the claim works, nothing is left',
    true === (new NoLinkStore($noLink3, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && ['owner'] === $names($noLink3)
);
// The same, and the crash left the folder with a random name in it.
unlink($noLink3 . '/.chunks/fog-aivA/owner');
mkdir($lock . '/0123456789abcdef', 0755, true);
touch($lock, \time() - ImageArchiveStore::CLAIM_LOCK_AGE - 60);
$t->check(
    'no hard links, an old lock with the folder of its holder in it: it is taken over, nothing is left',
    true === (new NoLinkStore($noLink3, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && ['owner'] === $names($noLink3)
);
// A symbolic link in the lock's place is never followed or removed.
unlink($noLink3 . '/.chunks/fog-aivA/owner');
mkdir($work . '/locktarget');
touch($work . '/locktarget', \time() - ImageArchiveStore::CLAIM_LOCK_AGE - 60);
symlink($work . '/locktarget', $lock);
$t->check(
    'no hard links, a symbolic link in the place of the lock: the claim fails, the link and its target stay',
    false === (new NoLinkStore($noLink3, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && is_link($lock) && is_dir($work . '/locktarget') && ['owner.lock'] === $names($noLink3)
);

// ---------------------------------------------------------------------------
// The capture hand-off end to end (#3494): the REAL _moveUpload() on real
// folders, the real bound query, then the real pass.
// ---------------------------------------------------------------------------
$queueSrc = $repo . '/packages/web/src/TaskHandling/TaskQueue.php';
eval(
    "namespace FOGTestHandoff;\n"
    . "use FOG\\Managers\\ImageArchiveManager;\n"
    . "use FOG\\Net\\UploadToken;\n"
    // The value that the move stores in dataState (#3690).
    . "use FOG\\Util\\ImagingEngine;\n"
    . "class Audit extends \\FOG\\Audit\\Audit {\n"
    . "    public static \$outcomes = [];\n"
    . "    public static function markOutcome(\$o, \$d = '') { self::\$outcomes[] = [\$o, \$d]; }\n"
    . "}\n"
    . "class Image {\n"
    . "    public static function parseSectorSize(\$dump) { return 0; }\n"
    . "    public static function folderUsedAt(\$f, \$g, \$ip, \$root, \$kept = true) { return null; }\n"
    . "    public static function keptCopyInside(\$ssh, \$f, \$g, \$ip, \$root, \$id = 0) { return null; }\n"
    . "}\n"
    . "class StoragePaths {\n"
    . "    public static function archivePools(array \$n) { return ['own' => [], 'extra' => []]; }\n"
    . "    public static function folderNeededBy(\$n, \$root, \$f, \$x, array &\$b, \$kept = true) { return null; }\n"
    . "}\n"
    . "class ImageManifestFileManager { public function purgeOlder(\$i, \$g) { } }\n"
    . "class ImageSource { public static function landed(\$i, \$g) { return true; } }\n"
    . "class ImageVerificationManager { public function markDue(\$i, \$n) { } }\n"
    . "class NodeWrites { public static function active() { return false; } }\n"
    . "class Task {\n"
    . "    public function isCapture() { return true; }\n"
    . "    public function capturedSize() { return null; }\n"
    . "    public function get(\$k) { return ''; }\n"
    . "}\n"
    // The model's INSERT, straight to the test database.
    . "class ImageArchive {\n"
    . "    public static \$pdo; public \$d = [];\n"
    . "    public function set(\$k, \$v) { \$this->d[\$k] = \$v; return \$this; }\n"
    . "    public function plainInsert() { return \$this; }\n"
    . "    public function save() {\n"
    . "        return \\addRow(self::\$pdo, \$this->d['imageID'], \$this->d['generation'], \$this->d['nodeID'], \$this->d['state'], \$this->d['pendingPath']) > 0;\n"
    . "    }\n"
    . "}\n"
    . "class Row {\n"
    . "    public \$d;\n"
    . "    public function __construct(array \$d) { \$this->d = \$d; }\n"
    . "    public function get(\$k) { return \$this->d[\$k] ?? ''; }\n"
    . "    public function set(\$k, \$v) { \$this->d[\$k] = \$v; return \$this; }\n"
    . "    public function save() { return true; }\n"
    . "    public function sshPort() { return 22; }\n"
    . "}\n"
    // The SFTP session, on the local disk. sftp_mkdir() makes each folder
    // with the mode the hand-off asks for, as the storage account.
    . "class Ssh {\n"
    . "    public \$username; public \$password; public \$host;\n"
    . "    public function connect(\$a, \$p) { return true; }\n"
    . "    public function disconnect() { }\n"
    . "    public function captureDestinationExists(\$r, \$p) { return \$this->exists(\$r . '/' . \$p); }\n"
    . "    public function exists(\$p) { clearstatcache(); return file_exists(\$p); }\n"
    . "    public function isGone(\$p) { return false === \$this->sftp_lstat(\$p); }\n"
    . "    public function sftp_lstat(\$p) { clearstatcache(); return @lstat(\$p); }\n"
    . "    public function sftp_rmdir(\$p) { return @rmdir(\$p); }\n"
    . "    public function listDir(\$p) {\n"
    . "        \$n = @scandir(\$p); return false === \$n ? null : array_values(array_diff(\$n, ['.', '..']));\n"
    . "    }\n"
    . "    public function sftp_mkdir(\$p, \$m = 0777, \$r = false) { return @mkdir(\$p, \$m, \$r); }\n"
    // $die: the request ends there, in the bound: before the rename to the
    // name that is deleted, after it, or after the delete.
    . "    public static \$die = '';\n"
    . "    private static function dies(\$at, \$p) {\n"
    . "        if (\$at === self::\$die && '.drop' === substr(\$p, -5)) { throw new \\RuntimeException('request died'); }\n"
    . "    }\n"
    . "    public function sftp_rename(\$a, \$b) {\n"
    . "        self::dies('rename', \$b); \$ok = @rename(\$a, \$b); self::dies('renamed', \$b); return \$ok;\n"
    . "    }\n"
    . "    public function sftp_chmod(\$p, \$m) { return @chmod(\$p, \$m); }\n"
    . "    public function readFile(\$p) { return (string)@file_get_contents(\$p); }\n"
    . "    public function size(\$p) { return 0; }\n"
    // $stop: the delete ends part way, with d1.mbr of the folder still there.
    . "    public static \$stop = false;\n"
    . "    public function delete(\$p) {\n"
    . "        if (self::\$stop && is_file(\$p . '/d1.mbr')) { unlink(\$p . '/d1p1.img'); return false; }\n"
    . "        \$was = \$this->exists(\$p); \\aivRmTree(\$p);\n"
    . "        if (\$was) { self::dies('deleted', \$p); }\n"
    . "        return !\$this->exists(\$p);\n"
    . "    }\n"
    . "}\n"
    . "class Q {\n"
    . "    public static \$faults = [];\n"
    . "    public static function logFault(\$message) { self::\$faults[] = \$message; }\n"
    . "    public static \$FOGSSH; public static \$Host;\n"
    . "    public \$Task; public \$Image; public \$StorageNode; private \$_captureFacts = null;\n"
    . "    public static function getSetting(\$k) { return 'FOG_UUID' === \$k ? 'aivA' : ''; }\n"
    . "    public static function hasRequestParam(\$k) { return true; }\n"
    . "    public static function requestParam(\$k) { return 'aa:bb:cc:dd:ee:ff'; }\n"
    . "    public static function niceDate() { return new \\DateTime('2030-01-01 10:00:00'); }\n"
    . \FogTestHarness::liftMethod($queueSrc, '_connectNode') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_openSession') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_moveUpload') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_asideGeneration') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_isKept') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_keptCopies') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_isImageFolder') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_byAge') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_asideName') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_nameFits') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_parkCopy') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_dropCopy') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_whyNoDrop') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_whyHeld') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_leftText') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_settleCopies') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_archiveCopy') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_captureStoreIDs') . "\n"
    . \FogTestHarness::liftMethod($queueSrc, '_trimCopies') . "\n"
    . "    public function run() { \$this->_moveUpload(); }\n"
    . "}\n"
);
\FOGTestHandoff\ImageArchive::$pdo = $pdo;
\FOGTestHandoff\Q::$FOGSSH = new \FOGTestHandoff\Ssh();
\FOGTestHandoff\Q::$Host = new \FOGTestHandoff\Row(['archID' => 0]);
/**
 * Captures $files over an image on node $nodeID; its replaced copy is
 * generation $gen. Returns the outcomes the run recorded.
 */
function aivCapture(string $root, int $nodeID, int $imageID, int $gen, int $keep, array $files, string $path = ''): array
{
    \FOGTestHandoff\Audit::$outcomes = [];
    putFiles($root . '/dev/aabbccddeeff', $files);
    $q = new \FOGTestHandoff\Q();
    $q->Task = new \FOGTestHandoff\Task();
    $q->Image = new \FOGTestHandoff\Row(
        ['id' => $imageID, 'generation' => $gen, 'path' => $path ?: 'img' . $imageID, 'format' => 0, 'archiveKeep' => $keep]
    );
    $q->StorageNode = new \FOGTestHandoff\Row(
        ['id' => $nodeID, 'ftppath' => $root, 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.3', 'serveHttps' => 0]
    );
    $q->run();
    clearstatcache();
    return \FOGTestHandoff\Audit::$outcomes;
}
/**
 * The archive rows of an image: generation => state.
 */
function aivStates(\PDO $pdo, int $imageID): array
{
    $st = $pdo->prepare('SELECT `iaGeneration`, `iaState` FROM `imageArchive` WHERE `iaImageID` = ? ORDER BY `iaGeneration`');
    $st->execute([$imageID]);
    return array_map('strval', $st->fetchAll(\PDO::FETCH_KEY_PAIR));
}
/**
 * The names in the pending folder, sorted.
 */
function aivPending(string $root): array
{
    return array_values(array_diff((array)@scandir($root . '/.chunks/fog-aivA/pending'), ['.', '..', false]));
}

$hand = $work . '/hand';
mkdir($hand);
touch($hand . '/.mntcheck');
$g1 = ['d1p1.img' => aivSeeded('fog-hand-1-', 400000), 'd1.mbr' => aivSeeded('fog-hand-m-', 512)];
$g2 = ['d1p1.img' => aivSeeded('fog-hand-2-', 400000), 'd1.mbr' => $g1['d1.mbr']];
putFiles($hand . '/img60', $g1);
$out = aivCapture($hand, 60, 60, 1, 2, $g2);
$t->check(
    'a capture before any claim: the previous copy waits in pending, its row is pending, no owner file, and the run is not PARTIAL',
    [] === $out && ['img60.img60.gen1'] === aivPending($hand) && [1 => 'pending'] === aivStates($pdo, 60)
        && $g1['d1p1.img'] === @file_get_contents($hand . '/.chunks/fog-aivA/pending/img60.img60.gen1/d1p1.img')
        && $g2['d1p1.img'] === file_get_contents($hand . '/img60/d1p1.img')
        && !file_exists($hand . '/.chunks/fog-aivA/owner')
);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 60, 'ftppath' => $hand, 'name' => 'n60']];
\FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivA';
$svc = new \FOGTestArchive\Svc();
$claimJob = aivCycle($svc);
$ingestJob = aivCycle($svc);
$svc->pass();
aivReap($svc);
$t->check(
    'the next passes claim the folder the capture made, then ingest the waiting copy',
    'claim' === ($claimJob['kind'] ?? '') && 'ingest' === ($ingestJob['kind'] ?? '')
        && [1 => 'archived'] === aivStates($pdo, 60) && [] === aivPending($hand)
);
$t->check(
    'the archived generation rebuilds byte for byte to the copy the capture replaced',
    is_file($hand . '/.chunks/fog-aivA/archive/60/1/.done') && rebuildsWhole($hand, 60, 1, $g1)
);

// The archive is turned off after the copy was parked: no claim child runs,
// and the ingest child claims the folder itself.
$off = $work . '/handoff-off';
mkdir($off);
putFiles($off . '/img61', $g1);
aivCapture($off, 61, 61, 1, 2, $g2);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 61, 'ftppath' => $off, 'name' => 'n61']];
aivGlobalKeep(0);
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$svc->pass();
aivReap($svc);
aivGlobalKeep(2);
$t->check(
    'the archive turned off after the copy was parked: the pass ingests it, and the ingest child claims the folder',
    'ingest' === ($job['kind'] ?? '') && [1 => 'archived'] === aivStates($pdo, 61)
        && is_file($off . '/.chunks/fog-aivA/owner') && rebuildsWhole($off, 61, 1, $g1)
);

// The bound: with no owner file, keep 2 and 4 captures leave the 2 newest.
$bound = $work . '/bound';
mkdir($bound);
$copy = function (int $n): array {
    return ['d1p1.img' => 'copy ' . $n];
};
putFiles($bound . '/img62', $copy(1));
$out = [];
for ($g = 1; $g <= 4; $g++) {
    $out = array_merge($out, aivCapture($bound, 62, 62, $g, 2, $copy($g + 1)));
}
$t->check(
    'the bound: no owner file, keep 2 and 4 captures: the 2 newest waiting copies stay, whole, and the older rows and folders are gone',
    [] === $out && ['img62.img62.gen3', 'img62.img62.gen4'] === aivPending($bound)
        && [3 => 'pending', 4 => 'pending'] === aivStates($pdo, 62)
        && 'copy 3' === file_get_contents($bound . '/.chunks/fog-aivA/pending/img62.img62.gen3/d1p1.img')
        && 'copy 4' === file_get_contents($bound . '/.chunks/fog-aivA/pending/img62.img62.gen4/d1p1.img')
);
$pdo->exec('UPDATE `imageArchive` SET `iaProtected` = 1 WHERE `iaImageID` = 62 AND `iaGeneration` = 3');
// Another image, and the same image on another node, are not this trim's.
addRow($pdo, 63, 1, 62, 'pending', '.chunks/fog-aivA/pending/img63.gen1');
addRow($pdo, 62, 0, 99, 'pending', '.chunks/fog-aivA/pending/img62.img62.gen0');
for ($g = 5; $g <= 6; $g++) {
    aivCapture($bound, 62, 62, $g, 2, $copy($g + 1));
}
$t->check(
    'the bound: a protected copy stays and does not count; another image and another node are not touched',
    ['img62.img62.gen3', 'img62.img62.gen5', 'img62.img62.gen6'] === aivPending($bound)
        && [0 => 'pending', 3 => 'pending', 5 => 'pending', 6 => 'pending'] === aivStates($pdo, 62)
        && [1 => 'pending'] === aivStates($pdo, 63)
);
file_put_contents($bound . '/.chunks/fog-aivA/owner', $ours);
aivCapture($bound, 62, 62, 7, 2, $copy(8));
$t->check(
    'the bound: with this machine\'s owner file nothing is deleted',
    ['img62.img62.gen3', 'img62.img62.gen5', 'img62.img62.gen6', 'img62.img62.gen7'] === aivPending($bound)
);
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` IN (60, 61, 62, 63)');

/**
 * Adds an image row: what the sweep knows of an image is its path.
 */
function aivImage(\PDO $pdo, int $id, string $path): void
{
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`)'
        . ' VALUES (?, ?, ?, 1, 1)'
    )->execute([$id, 'img' . $id, $path]);
}

// A delete of the bound that stops part way: what is left is not a whole
// copy, so it is never archived, and the sweep removes it later.
$part = $work . '/part';
mkdir($part);
aivImage($pdo, 64, 'img64');
$whole = function (int $n): array {
    return ['d1p1.img' => 'copy ' . $n, 'd1.mbr' => 'mbr ' . $n];
};
putFiles($part . '/img64', $whole(1));
aivCapture($part, 64, 64, 1, 1, $whole(2));
\FOGTestHandoff\Ssh::$stop = true;
$out = aivCapture($part, 64, 64, 2, 1, $whole(3));
\FOGTestHandoff\Ssh::$stop = false;
$t->check(
    'the bound, a delete that stops part way: the row stays and is broken, and one PARTIAL names the folder',
    ['img64.img64.gen1.drop', 'img64.img64.gen2'] === aivPending($part)
        && !is_file($part . '/.chunks/fog-aivA/pending/img64.img64.gen1.drop/d1p1.img')
        && [1 => 'broken', 2 => 'pending'] === aivStates($pdo, 64)
        && 1 === count($out) && false !== strpos($out[0][1], $part . '/.chunks/fog-aivA/pending/img64.img64.gen1.drop')
);
file_put_contents($part . '/.chunks/fog-aivA/owner', $ours);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 64, 'ftppath' => $part, 'name' => 'n64']];
$svc = new \FOGTestArchive\Svc();
for ($i = 0; $i < 4; $i++) {
    aivCycle($svc);
}
$t->check(
    '...the service archives the whole copy and never the part',
    [1 => 'broken', 2 => 'archived'] === aivStates($pdo, 64) && !file_exists($part . '/.chunks/fog-aivA/archive/64/1')
        && ['img64.img64.gen1.drop'] === aivPending($part)
);
// The claim is as new as it is on a real server: the copies came before it.
// One more is in a folder that an image path goes through.
aivImage($pdo, 65, 'lab/img65');
putFiles($part . '/.chunks/fog-aivA/pending/lab/img65.img65.gen1.drop', ['d1p1.img' => 'a part']);
\FOGTestArchive\ImageArchiveStore::$ownerAge = 0;
\FOGTestArchive\Svc::$clockShift = 2 * 86400;
aivCycle($svc);
\FOGTestArchive\Svc::$clockShift = 0;
\FOGTestArchive\ImageArchiveStore::$ownerAge = 30 * 86400;
$t->check(
    '...and a day later the sweep removes the part, which came before the claim, and one in a folder below',
    ['lab'] === aivPending($part) && [] === array_diff(scandir($part . '/.chunks/fog-aivA/pending/lab'), ['.', '..'])
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 65');

// ---------------------------------------------------------------------------
// Two captures in a row that the archive refuses: both replaced copies stay
// beside the image, and the capture after them archives each one.
// ---------------------------------------------------------------------------
$retry = $work . '/retry';
mkdir($retry);
aivImage($pdo, 94, 'img94');
aivGlobalKeep(5);
putFiles($retry . '/img94', $whole(1));
putFiles($retry . '/.chunks/fog-aivA', ['owner' => "aivA other-machine other-host\n"]);
$first = aivCapture($retry, 94, 94, 1, 5, $whole(2));
$second = aivCapture($retry, 94, 94, 2, 5, $whole(3));
$t->check(
    'the archive refuses two captures in a row: both copies are whole beside the image, and each PARTIAL names the newest',
    'copy 1' === @file_get_contents($retry . '/img94.movetmp.img94.gen1/d1p1.img')
        && 'copy 2' === @file_get_contents($retry . '/img94.movetmp.img94.gen2/d1p1.img')
        && 'copy 3' === file_get_contents($retry . '/img94/d1p1.img') && [] === aivStates($pdo, 94)
        && false !== strpos($first[0][1] ?? '', $retry . '/img94.movetmp.img94.gen1: ')
        && false !== strpos($second[0][1] ?? '', $retry . '/img94.movetmp.img94.gen2: ')
);
file_put_contents($retry . '/.chunks/fog-aivA/owner', $ours);
\FOGTestHandoff\Q::$faults = [];
$third = aivCapture($retry, 94, 94, 3, 5, $whole(4));
$late = \FOGTestHandoff\Q::$faults;
\FOGTestArchive\Svc::$nodes = [(object)['id' => 94, 'ftppath' => $retry, 'name' => 'n94']];
$svc = new \FOGTestArchive\Svc();
for ($i = 0; $i < 6; $i++) {
    aivCycle($svc);
}
$t->check(
    'the archive takes copies again: all three go in with their own generation, and each rebuilds to its files',
    [] === $third && 2 === count(preg_grep('/^Image 94 generation [12] was archived late/', $late))
        && [1 => 'archived', 2 => 'archived', 3 => 'archived'] === aivStates($pdo, 94)
        && [] === glob($retry . '/img94.movetmp*') && rebuildsWhole($retry, 94, 1, $whole(1))
        && rebuildsWhole($retry, 94, 2, $whole(2)) && rebuildsWhole($retry, 94, 3, $whole(3))
);

// ---------------------------------------------------------------------------
// Image 96 leaves its path, with a copy that the archive refused beside it,
// and image 97 takes that path (#3494). The copy is still that of image 96.
// ---------------------------------------------------------------------------
$reuse = $work . '/reuse';
mkdir($reuse);
putFiles($reuse . '/shared', $whole(1));
putFiles($reuse . '/.chunks/fog-aivA', ['owner' => "aivA other-machine other-host\n"]);
aivCapture($reuse, 96, 96, 1, 5, $whole(2), 'shared');
$held = function () use ($reuse): array {
    $out = [];
    foreach (glob($reuse . '/shared.movetmp*') as $dir) {
        $out[] = (string)@file_get_contents($dir . '/d1p1.img');
    }
    return $out;
};
$before = $held();
file_put_contents($reuse . '/.chunks/fog-aivA/owner', $ours);
aivCapture($reuse, 96, 97, 2, 1, $whole(3), 'shared');
aivCapture($reuse, 96, 97, 3, 1, $whole(4), 'shared');
$t->check(
    'a new image at the path of another one: the copy of the other one is not archived as its own',
    ['copy 1'] === $before && ['copy 1'] === $held() && [2 => 'pending', 3 => 'pending'] === aivStates($pdo, 97)
        && [] === aivStates($pdo, 96)
);
file_put_contents($reuse . '/.chunks/fog-aivA/owner', "aivA other-machine other-host\n");
aivCapture($reuse, 96, 97, 4, 1, $whole(5), 'shared');
aivCapture($reuse, 96, 97, 5, 1, $whole(6), 'shared');
$t->check('...and its keep number does not delete that copy', ['copy 1', 'copy 5'] === $held());
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 97');

// ---------------------------------------------------------------------------
// A copy that cannot be read whole is never recorded as archived (#3494).
// ---------------------------------------------------------------------------
$odd = $work . '/odd';
putFiles($odd . '/.chunks/fog-aivA', ['owner' => $ours]);
$oddCases = [
    'a file that cannot be looked at' => function (string $dir) {
        // Listed, but not searchable: opendir() works and lstat() fails.
        putFiles($dir . '/sub', ['d1p2.img' => 'x']);
        chmod($dir . '/sub', 0444);
    },
    'a pipe' => function (string $dir) {
        posix_mkfifo($dir . '/pipe', 0644);
    },
    'no file' => function (string $dir) {
        unlink($dir . '/d1p1.img');
    }
];
$n = 0;
foreach ($oddCases as $what => $break) {
    $n++;
    $rel = '.chunks/fog-aivA/pending/img95.img95.gen' . $n;
    putFiles($odd . '/' . $rel, ['d1p1.img' => 'copy']);
    $break($odd . '/' . $rel);
    if (1 === $n && 0 === posix_geteuid()) {
        continue;
    }
    list($rc, $err) = aivRun($script, [$classFile, $odd, 'archive-ingest', 'fog-aivA', 'aivA', $rel, '95', (string)$n]);
    @chmod($odd . '/' . $rel . '/sub', 0755);
    $t->check(
        "a waiting copy with $what: the ingest fails, there is no .done, and the copy stays",
        0 !== $rc && !file_exists($odd . '/.chunks/fog-aivA/archive/95/' . $n) && is_dir($odd . '/' . $rel)
    );
}
// The storage goes away while the copy is read: another folder is at its path
// when the .done is due. array_keys() in the class's namespace is the step
// between the last file and the .done.
file_put_contents(
    $work . '/swap.php',
    '<?php namespace FOG\Util;'
    . 'function array_keys($a) { global $swap; if ($swap && is_dir($swap[1])) {'
    . ' $s = $swap; $swap = null; \rename($s[0], $s[0] . ".away"); \mkdir($s[0]); } return \array_keys($a); }'
    . 'require $argv[1]; require dirname($argv[1]) . "/ImageArchiveStore.php";'
    . '$swap = [$argv[2] . "/" . $argv[3], $argv[2] . "/.chunks/fog-aivA/archive/95/9"];'
    . '$ok = (new ImageArchiveStore($argv[2], "fog-aivA"))->ingest($argv[3], 95, 9);'
    . 'echo $ok ? "done" : "failed", null === $swap ? "" : " step not met";'
);
$rel = '.chunks/fog-aivA/pending/img95.img95.gen9';
putFiles($odd . '/' . $rel, ['d1p1.img' => 'copy 9']);
$got = (string)shell_exec(
    escapeshellarg(PHP_BINARY) . ' ' . implode(' ', array_map('escapeshellarg', [$work . '/swap.php', $classFile, $odd, $rel])) . ' 2>/dev/null'
);
$t->check(
    "another folder is at the path of the copy when the .done is due: no .done is written (got $got)",
    'failed' === substr($got, -6) && !file_exists($odd . '/.chunks/fog-aivA/archive/95/9')
        && is_file($odd . '/' . $rel . '.away/d1p1.img')
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 94');
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 94');
aivGlobalKeep(2);

// The request of the capture ends inside the bound. A copy that still has its
// own name is whole: it is archived. After the rename it is never archived.
foreach (['rename' => 'archived', 'renamed' => 'broken', 'deleted' => 'broken'] as $at => $want) {
    $id = ['rename' => 90, 'renamed' => 91, 'deleted' => 92][$at];
    $died = $work . '/died-' . $at;
    mkdir($died);
    aivImage($pdo, $id, 'img' . $id);
    putFiles($died . '/img' . $id, $whole(1));
    aivCapture($died, $id, $id, 1, 1, $whole(2));
    \FOGTestHandoff\Ssh::$die = $at;
    aivCapture($died, $id, $id, 2, 1, $whole(3));
    \FOGTestHandoff\Ssh::$die = '';
    $first = "img$id.img$id.gen1";
    $left = ['rename' => [$first], 'renamed' => [$first . '.drop'], 'deleted' => []][$at];
    $t->check(
        "the bound, the request ends at '$at': the row is broken, and the first copy is whole or has the other name",
        [1 => 'broken', 2 => 'pending'] === aivStates($pdo, $id)
            && array_merge($left, ["img$id.img$id.gen2"]) === aivPending($died)
    );
    file_put_contents($died . '/.chunks/fog-aivA/owner', $ours);
    \FOGTestArchive\Svc::$nodes = [(object)['id' => $id, 'ftppath' => $died, 'name' => 'n' . $id]];
    $svc = new \FOGTestArchive\Svc();
    \FOGTestArchive\ImageArchiveStore::$ownerAge = 0;
    \FOGTestArchive\Svc::$clockShift = 2 * 86400;
    for ($i = 0; $i < 6; $i++) {
        aivCycle($svc);
    }
    \FOGTestArchive\Svc::$clockShift = 0;
    \FOGTestArchive\ImageArchiveStore::$ownerAge = 30 * 86400;
    $t->check(
        "...then the service: generation 1 is $want, generation 2 archived, and nothing is left (got "
            . json_encode([aivStates($pdo, $id), aivPending($died)]) . ')',
        [1 => $want, 2 => 'archived'] === aivStates($pdo, $id) && [] === aivPending($died)
    );
}

// ---------------------------------------------------------------------------
// A boot without the mount: the folder below it has a pending folder too, so
// the row is marked broken. Then the storage is back, with the whole copy.
$boot = $work . '/boot';
$bootRel = '.chunks/fog-aivA/pending/img93.img93.gen1';
putFiles($boot . '/.chunks/fog-aivA', ['owner' => $ours]);
putFiles($boot . '/.chunks/fog-aivA/pending/other', ['x' => 'x']);
aivImage($pdo, 93, 'img93');
addRow($pdo, 93, 1, 93, 'pending', $bootRel);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 93, 'ftppath' => $boot, 'name' => 'n93']];
$svc = new \FOGTestArchive\Svc();
aivCycle($svc);
$t->check('a boot without the mount: the row is marked broken', [1 => 'broken'] === aivStates($pdo, 93));
putFiles($boot . '/' . $bootRel, $whole(1));
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
\FOGTestArchive\Svc::$nodeInstall = true;
\FOGTestArchive\Svc::$log = [];
aivCycle($svc);
aivCycle($svc);
$t->check(
    'the storage is back, on a storage node install: the copy is kept whole, its row stays, and one line names it',
    [1 => 'broken'] === aivStates($pdo, 93) && 'copy 1' === @file_get_contents($boot . '/' . $bootRel . '/d1p1.img')
        && 1 === count(preg_grep('#marked broken: ' . preg_quote($boot . '/' . $bootRel, '#') . '$#', \FOGTestArchive\Svc::$log))
);
\FOGTestArchive\Svc::$nodeInstall = false;
// The same copy, and only a row of a node with another path names it.
$pdo->exec('UPDATE `imageArchive` SET `iaNodeID` = 9393 WHERE `iaImageID` = 93');
aivCycle(new \FOGTestArchive\Svc());
$t->check('...a broken row of a node with another path keeps it too', is_file($boot . '/' . $bootRel . '/d1p1.img'));
$pdo->exec('UPDATE `imageArchive` SET `iaNodeID` = 93 WHERE `iaImageID` = 93');
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
for ($i = 0; $i < 3; $i++) {
    aivCycle($svc);
}
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    '...on the main server: the row is pending again, one line says so, and the copy is archived',
    [1 => 'archived'] === aivStates($pdo, 93) && is_dir($boot . '/.chunks/fog-aivA/archive/93/1')
        && 1 === count(preg_grep('/waiting copy of generation 1 of image ID 93 .* is there again/', \FOGTestArchive\Svc::$log))
);
// The copy was archived, the folder is gone, and the row was marked broken.
$pdo->prepare("UPDATE `imageArchive` SET `iaState` = 'broken', `iaPendingPath` = ? WHERE `iaImageID` = 93")->execute([$bootRel]);
\FOGTestArchive\Svc::$log = [];
aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'a broken row whose .done is there: archived, and the log says that, not that a waiting copy is back',
    [1 => 'archived'] === aivStates($pdo, 93)
        && 1 === count(preg_grep('/Generation 1 of image ID 93 on .* was archived after all: its history entry is pending again/', \FOGTestArchive\Svc::$log))
        && [] === preg_grep('/waiting copy of generation 1 of image ID 93/', \FOGTestArchive\Svc::$log)
);
$pdo->prepare("UPDATE `imageArchive` SET `iaState` = 'broken', `iaPendingPath` = ? WHERE `iaImageID` = 93")->execute([$bootRel]);
\FOGTestArchive\Svc::$nodeInstall = true;
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
aivCycle($svc);
aivCycle($svc);
\FOGTestArchive\Svc::$nodeInstall = false;
$t->check(
    '...on a storage node install: the row stays, and one line names it',
    [1 => 'broken'] === aivStates($pdo, 93)
        && 1 === count(preg_grep('/Copy archived, but its history entry is marked broken: .*img93/', \FOGTestArchive\Svc::$log))
);
$pdo->exec("UPDATE `imageArchive` SET `iaState` = 'broken', `iaPendingPath` = '' WHERE `iaImageID` = 93");
aivCycle(new \FOGTestArchive\Svc());
$t->check('a generation that a restore marked broken stays broken', [1 => 'broken'] === aivStates($pdo, 93));

// ---------------------------------------------------------------------------
// A pending folder no pending row names (#3494): only a leftover goes.
// ---------------------------------------------------------------------------
$only = $work . '/only';
$onlyPending = $only . '/.chunks/fog-aivA/pending';
putFiles($only . '/.chunks/fog-aivA', ['owner' => $ours]);
aivImage($pdo, 70, 'img70');
aivImage($pdo, 72, 'lab/img72');
aivImage($pdo, 74, '/Img74/');
// The only copy of a generation: its image is here, and no row names it.
$onlyCopies = ['img70.gen2' => 'only 70', 'lab/img72.gen1' => 'only 72', 'img74.gen1' => 'only 74'];
// Leftovers: a generation that was archived, one that is broken, and images
// that are gone.
$leftovers = ['img70.gen1', 'img70.gen3', 'gone71.gen1', 'lab/gone.gen1', 'gone/deep.gen1', 'unnamed'];
foreach ($onlyCopies as $name => $text) {
    putFiles($onlyPending . '/' . $name, ['d1p1.img' => $text]);
}
foreach ($leftovers as $name) {
    putFiles($onlyPending . '/' . $name, ['d1p1.img' => 'leftover']);
}
addRow($pdo, 70, 1, 70, 'archived', '');
addRow($pdo, 70, 3, 70, 'broken', '');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 70, 'ftppath' => $only, 'name' => 'n70']];
$onlyLeft = function () use ($onlyPending, $onlyCopies): bool {
    foreach ($onlyCopies as $name => $text) {
        if ($text !== @file_get_contents($onlyPending . '/' . $name . '/d1p1.img')) {
            return false;
        }
    }
    return true;
};
$keptLines = function () use ($onlyPending): array {
    $out = [];
    foreach (\FOGTestArchive\Svc::$log as $line) {
        if (1 === preg_match('#Replaced copy kept, no history entry names it: ' . preg_quote($onlyPending, '#') . '/(.+)$#', $line, $m)) {
            $out[] = $m[1];
        }
    }
    sort($out);
    return $out;
};
// With the images unreadable nothing can be judged, so nothing goes.
\FOGTestArchive\Svc::$clockShift = 2 * 86400;
\FOGTestArchive\Svc::$log = [];
$pdo->exec('ALTER TABLE `images` RENAME TO `imagesAway`');
$job = aivCycle(new \FOGTestArchive\Svc());
$pdo->exec('ALTER TABLE `imagesAway` RENAME TO `images`');
$t->check(
    'the images cannot be read: no sweep starts, nothing is deleted, and the log says the sweep is skipped',
    null === $job && $onlyLeft() && is_dir($onlyPending . '/gone71.gen1')
        && [] !== preg_grep('/Archive sweep skipped: /', \FOGTestArchive\Svc::$log)
);
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
aivCycle($svc);
$t->check('a folder over a day old whose image is here and that no row names is kept, whole (got ' . json_encode($job) . ')', $onlyLeft());
$stay = array_values(array_filter($leftovers, function ($name) use ($onlyPending) {
    return file_exists($onlyPending . '/' . $name);
}));
$t->check(
    'a folder of an archived or a broken generation, or of an image that is gone, is deleted (left: ' . implode(' ', $stay) . ')',
    [] === $stay && 'sweep' === ($job['kind'] ?? '')
);
$t->check(
    'each kept folder is logged once in two passes, with its path (got ' . json_encode($keptLines()) . ')',
    ['img70.gen2', 'img74.gen1', 'lab/img72.gen1'] === $keptLines()
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 72');
\FOGTestArchive\Svc::$log = [];
aivCycle(new \FOGTestArchive\Svc());
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    'its image is deleted: the kept folder goes with the next sweep; a restarted service logs the others again',
    ['img70.gen2', 'img74.gen1'] === aivPending($only) && ['img70.gen2', 'img74.gen1'] === $keptLines()
);
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` IN (64, 70)');
$pdo->exec('DELETE FROM `images` WHERE `imageID` IN (64, 70, 74)');

// The image ID in the name (#3494): it decides, not the path.
$byId = $work . '/byid';
$byIdPending = $byId . '/.chunks/fog-aivA/pending';
putFiles($byId . '/.chunks/fog-aivA', ['owner' => $ours]);
aivImage($pdo, 80, 'moved/away');
aivImage($pdo, 81, 'reused');
aivImage($pdo, 83, 'odd.img999');
$stays = [
    // Image 80 had these paths before; no image path goes through "was".
    'was80.img80.gen1', 'was/deep/img80.img80.gen2',
    // A name from before the ID was in it, of an image whose path ends so.
    'odd.img999.gen1',
];
$goes = [
    // Image 82 is gone, and image 81 has its path now.
    'reused.img82.gen1',
    'was80.img80.gen3', 'was/deep/gone.img82.gen1', 'all/gone.img82.gen2',
];
foreach (array_merge($stays, $goes) as $name) {
    putFiles($byIdPending . '/' . $name, ['d1p1.img' => $name]);
}
addRow($pdo, 80, 3, 80, 'archived', '');
$there = function (array $list) use ($byIdPending): array {
    clearstatcache();
    return array_values(array_filter($list, function ($name) use ($byIdPending) {
        return $name === @file_get_contents($byIdPending . '/' . $name . '/d1p1.img');
    }));
};
\FOGTestArchive\Svc::$nodes = [(object)['id' => 80, 'ftppath' => $byId, 'name' => 'n80']];
// First as a folder claimed only just now: every copy can have come before
// the claim, from a second FOG server with the same FOG_UUID.
\FOGTestArchive\ImageArchiveStore::$ownerAge = 0;
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
aivCycle($svc);
aivCycle($svc);
$lines = preg_grep('/Replaced copy kept, it can belong to another FOG server: /', \FOGTestArchive\Svc::$log);
$t->check(
    'copies from before the claim: all stay, also of images that are not here, and each is logged once in two passes',
    $goes === $there($goes) && $stays === $there($stays) && count($goes) === count($lines)
);
\FOGTestArchive\ImageArchiveStore::$ownerAge = 30 * 86400;
aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'copies from after the claim: one of an image that is here stays whatever its path is, one of an image that is gone or of a settled generation goes (left: '
        . implode(' ', $there($goes)) . '; kept: ' . implode(' ', $there($stays)) . ')',
    [] === $there($goes) && $stays === $there($stays)
);
$t->check('...and a folder that held only such copies goes with them', !file_exists($byIdPending . '/all') && is_dir($byIdPending . '/was/deep'));
// A folder that cannot be read can hold a copy.
putFiles($byIdPending . '/shut', ['x' => 'x']);
chmod($byIdPending . '/shut', 0000);
aivCycle(new \FOGTestArchive\Svc());
$t->check('a folder in pending that cannot be read stays', is_dir($byIdPending . '/shut'));
chmod($byIdPending . '/shut', 0755);
\FOGTestArchive\Svc::$clockShift = 0;
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 80');
$pdo->exec('DELETE FROM `images` WHERE `imageID` IN (80, 81, 83)');

// ---------------------------------------------------------------------------
// The sweep while the imaging engine of an image changes, one hold at a time.
// ---------------------------------------------------------------------------
$eng = $work . '/engine';
$engPending = $eng . '/.chunks/fog-aivA/pending';
putFiles($eng . '/.chunks/fog-aivA', ['owner' => $ours]);
touch($eng . '/.mntcheck');
$changing = function (int $id, int $state) use ($pdo): void {
    $pdo->prepare('UPDATE `images` SET `imageDataState` = ? WHERE `imageID` = ?')->execute([$state, $id]);
};
$engLeft = function (array $names) use ($engPending): array {
    clearstatcache();
    return array_values(array_filter($names,function ($name) use ($engPending) {
        return is_file($engPending . '/' . $name . '/d1p1.img');
    }));
};
// Every generation is settled, so only the engine change keeps a copy.
$engNames = [
    'old/win.img140.gen1', 'plain.gen1', 'dept/win.img143.gen1',
    'dept/other.img141.gen1', 'dept/win.img144.gen1',
];
aivImage($pdo, 140, 'moved/win');
aivImage($pdo, 141, 'dept/other');
aivImage($pdo, 142, 'Plain');
aivImage($pdo, 143, 'dept/win');
foreach ([140, 141, 142, 143] as $id) {
    addRow($pdo, $id, 1, 140, 'archived', '');
    $changing($id, 141 === $id ? 0 : 2);
}
foreach ($engNames as $name) {
    putFiles($engPending . '/' . $name, ['d1p1.img' => $name]);
}
\FOGTestArchive\Svc::$nodes = [(object)['id' => 140, 'ftppath' => $eng, 'name' => 'n140']];
\FOGTestArchive\Svc::$clockShift = 2 * 86400;
aivCycle(new \FOGTestArchive\Svc());
$left = $engLeft($engNames);
$t->check(
    'the judge alone keeps a folder for the copy of a changing image that is in it',
    in_array('old/win.img140.gen1', $left, true)
);
$t->check('an old name with no ID is kept by the path of the changing image', in_array('plain.gen1', $left, true));
$t->check(
    'beside a copy of a changing image, the copy of another image goes, also one with the same path and another ID (left: ' . implode(' ', $left) . ')',
    in_array('dept/win.img143.gen1', $left, true)
        && [] === array_intersect(['dept/other.img141.gen1', 'dept/win.img144.gen1'], $left)
);
// A failed read of the changing images stops the sweep like the other lists.
$pdo->exec('ALTER TABLE `images` RENAME COLUMN `imageDataState` TO `imageDataStateAway`');
\FOGTestArchive\Svc::$log = [];
$job = aivCycle(new \FOGTestArchive\Svc());
$pdo->exec('ALTER TABLE `images` RENAME COLUMN `imageDataStateAway` TO `imageDataState`');
$t->check(
    'the changing images cannot be read: no sweep, and the log says that the sweep is skipped',
    null === $job && $left === $engLeft($engNames) && 1 === count(preg_grep('/Archive sweep skipped: /', \FOGTestArchive\Svc::$log))
);
foreach ([140, 142, 143] as $id) {
    $changing($id, 0);
}
aivCycle(new \FOGTestArchive\Svc());
$t->check('the engine changes end: the copies go (left: ' . implode(' ', $engLeft($engNames)) . ')', [] === $engLeft($engNames));

// The delete loop alone: these folders are young, so the judge names none.
\FOGTestArchive\Svc::$clockShift = 0;
$changing(140, 2);
$engNames = ['loop.img140.gen1', 'named.gen1', 'loop.img141.gen1'];
foreach ($engNames as $name) {
    putFiles($engPending . '/' . $name, ['d1p1.img' => $name]);
}
// Another node's broken row names the second one.
addRow($pdo, 149, 1, 149, 'broken', '.chunks/fog-aivA/pending/named.gen1');
$svc = new \FOGTestArchive\Svc();
foreach ($engNames as $name) {
    $svc->archiveDeletePending[$eng]['.chunks/fog-aivA/pending/' . $name] = true;
}
aivCycle($svc);
$left = $engLeft($engNames);
$t->check('the delete loop alone keeps the copy of a changing image', in_array('loop.img140.gen1', $left, true));
$t->check('the delete loop keeps a copy that a broken row of another node names', in_array('named.gen1', $left, true));
$t->check('the delete loop deletes a copy that nothing keeps', !in_array('loop.img141.gen1', $left, true));

// The engine job marked these generations `deleting`: they go during the
// change. The first was broken with its copy still waiting, the second was
// archived and its folder is a leftover.
$engNames = ['gone.img140.gen2', 'moved/win.gen4', 'gone.img140.gen5', 'gone.img140.gen3'];
foreach ($engNames as $name) {
    putFiles($engPending . '/' . $name, ['d1p1.img' => $name]);
}
// A kept copy of another image is in this one, so it cannot go.
putFiles($engPending . '/gone.img140.gen5/x.movetmp.img141.gen1', ['d1p1.img' => 'of image 141']);
$rowBroken = addRow($pdo, 140, 2, 140, 'deleting', '.chunks/fog-aivA/pending/gone.img140.gen2');
$rowOld = addRow($pdo, 140, 4, 140, 'deleting', '.chunks/fog-aivA/pending/moved/win.gen4');
$rowHeld = addRow($pdo, 140, 5, 140, 'deleting', '.chunks/fog-aivA/pending/gone.img140.gen5');
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$left = $engLeft($engNames);
$t->check(
    'a deleting generation of a changing image: its waiting copy goes, and its row stays until it is gone',
    'sweep' === ($job['kind'] ?? '') && !in_array('gone.img140.gen2', $left, true) && 'deleting' === (rowOf($pdo, $rowBroken)[0] ?? '')
);
$t->check(
    '...also with an old name that has no ID',
    !in_array('moved/win.gen4', $left, true) && 'deleting' === (rowOf($pdo, $rowOld)[0] ?? '')
);
$t->check(
    '...but one with a kept copy of another image in it stays, and its row does not hold up the engine job',
    in_array('gone.img140.gen5', $left, true) && null === rowOf($pdo, $rowHeld)
);
aivCycle($svc);
$t->check('...then their rows go, so the engine job can go on', null === rowOf($pdo, $rowBroken) && null === rowOf($pdo, $rowOld));
aivRmTree($engPending . '/gone.img140.gen5');
addRow($pdo, 140, 3, 140, 'deleting', '');
putFiles($eng . '/.chunks/fog-aivA/archive/140/3', ['.done' => 'x']);
\FOGTestArchive\Svc::$clockShift = 2 * 86400;
aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'the leftover folder of a deleting generation goes with its archive during the change, and generation 1 stays',
    [] === $engLeft($engNames) && !file_exists($eng . '/.chunks/fog-aivA/archive/140/3') && is_dir($engPending . '/loop.img140.gen1')
);
\FOGTestArchive\Svc::$clockShift = 0;
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` BETWEEN 140 AND 149');
$pdo->exec('DELETE FROM `images` WHERE `imageID` BETWEEN 140 AND 149');

// ---------------------------------------------------------------------------
// A `deleting` row of an image whose engine does not change: its waiting copy
// goes first, a failed sweep is tried again, and a mount that is gone says
// nothing.
// ---------------------------------------------------------------------------
$del = $work . '/deleting';
$delRel = '.chunks/fog-aivA/pending/win.img145.gen';
putFiles($del . '/.chunks/fog-aivA', ['owner' => $ours]);
touch($del . '/.mntcheck');
aivImage($pdo, 145, 'win');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 145, 'ftppath' => $del, 'name' => 'n145']];
$copyThere = function (int $gen) use ($del, $delRel): bool {
    clearstatcache();
    return is_file($del . '/' . $delRel . $gen . '/d1p1.img');
};
putFiles($del . '/' . $delRel . '1', ['d1p1.img' => 'copy']);
$row = addRow($pdo, 145, 1, 145, 'deleting', $delRel . '1');
$svc = new \FOGTestArchive\Svc();
aivCycle($svc);
$t->check(
    'a deleting generation of an image that does not change: its waiting copy goes first',
    !$copyThere(1) && 'deleting' === (rowOf($pdo, $row)[0] ?? '')
);
aivCycle($svc);
$t->check('...and its row after it', null === rowOf($pdo, $row));

// The copy cannot be deleted at first. The same service object all the time.
putFiles($del . '/' . $delRel . '2', ['d1p1.img' => 'copy']);
$row = addRow($pdo, 145, 2, 145, 'deleting', $delRel . '2');
chmod($del . '/' . $delRel . '2', 0555);
$svc = new \FOGTestArchive\Svc();
$jobs = [];
foreach ([0, 0, ImageArchiveStore::CLAIM_RETRY - 60, ImageArchiveStore::CLAIM_RETRY + 60, ImageArchiveStore::CLAIM_RETRY + 60] as $shift) {
    \FOGTestArchive\Svc::$clockShift = $shift;
    $jobs[] = aivCycle($svc)['kind'] ?? '';
}
$t->check(
    'a sweep that failed runs again only after the retry time, and a second failure waits again (got ' . json_encode($jobs) . ')',
    ['sweep', '', '', 'sweep', ''] === $jobs && $copyThere(2) && 'deleting' === (rowOf($pdo, $row)[0] ?? '')
);
chmod($del . '/' . $delRel . '2', 0755);
$job = aivCycle($svc);
$t->check('the copy can be deleted now: still no sweep before the retry time', null === $job && $copyThere(2));
\FOGTestArchive\Svc::$clockShift = 2 * ImageArchiveStore::CLAIM_RETRY + 120;
$job = aivCycle($svc);
$t->check('...and after it the sweep deletes the copy', 'sweep' === ($job['kind'] ?? '') && !$copyThere(2));
aivCycle($svc);
$t->check('...and the row goes, with no restart of the service', null === rowOf($pdo, $row));
\FOGTestArchive\Svc::$clockShift = 0;

// The mount is gone for one pass: the folder is there and it is empty.
foreach ([0 => 'off', 2 => 'on'] as $keepNumber => $what) {
    aivGlobalKeep($keepNumber);
    putFiles($del . '/' . $delRel . '3', ['d1p1.img' => 'copy']);
    putFiles($del . '/.chunks/fog-aivA/archive/145/4', ['.done' => 'x']);
    $rowCopy = addRow($pdo, 145, 3, 145, 'deleting', $delRel . '3');
    $rowRecipe = addRow($pdo, 145, 4, 145, 'deleting', '');
    $svc = new \FOGTestArchive\Svc();
    rename($del, $del . '-disk');
    mkdir($del);
    \FOGTestArchive\Svc::$log = [];
    aivCycle($svc);
    $t->check(
        "the archive is $what and the mount is gone: the deleting rows stay, and the log says why once",
        'deleting' === (rowOf($pdo, $rowCopy)[0] ?? '') && 'deleting' === (rowOf($pdo, $rowRecipe)[0] ?? '')
            && 1 === count(preg_grep('/no \.mntcheck file \(is the storage mounted\?\)/', \FOGTestArchive\Svc::$log))
    );
    rmdir($del);
    rename($del . '-disk', $del);
    aivCycle($svc);
    $t->check(
        "the archive is $what and the mount is back: the copy and the recipe go, and the rows are still there",
        !$copyThere(3) && !file_exists($del . '/.chunks/fog-aivA/archive/145/4')
            && null !== rowOf($pdo, $rowCopy) && null !== rowOf($pdo, $rowRecipe)
    );
    aivCycle($svc);
    $t->check("...then the rows go (the archive is $what)", null === rowOf($pdo, $rowCopy) && null === rowOf($pdo, $rowRecipe));
}
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 145');

// ---------------------------------------------------------------------------
// The nodes that share the swept folder: an identity, nothing there, or
// "cannot tell". A `stat` on PATH that hangs, fails and logs plays the mounts.
// ---------------------------------------------------------------------------
$pool = $work . '/pool';
$poolArchive = $pool . '/.chunks/fog-aivA/archive/150/1';
putFiles($pool . '/.chunks/fog-aivA', ['owner' => $ours]);
$gen150 = ['d1p1.img' => aivSeeded('fog-archive-pool-', 20000)];
putFiles($pool . '/.chunks/fog-aivA/pending/img150.gen1', $gen150);
aivRun($script, [$classFile, $pool, 'archive-ingest', 'fog-aivA', 'aivA', '.chunks/fog-aivA/pending/img150.gen1', '150', '1']);
symlink($pool, $work . '/pool-alias');
$nodes = new \FOGTestArchive\ImageArchiveManager();
$addNode = $pdo->prepare('INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmFTPPath`, `ngmRootPath`) VALUES (?, ?, ?)');
// 150 has the path itself, 151 an alias of it as its root path, 152 nothing
// that is here, 153 a file as a parent, 154 another store, 157 a mount point
// with nothing mounted, 158 a folder whose .mntcheck cannot be read.
foreach (['other-store', 'mountpoint', 'shut-store'] as $name) {
    mkdir($work . '/' . $name);
}
touch($work . '/other-store/.mntcheck');
touch($work . '/shut-store/.mntcheck');
chmod($work . '/shut-store', 0600);
$addNode->execute([150, $pool . '/', '']);
$addNode->execute([151, '/nothing-here-ftp', $work . '/pool-alias']);
$addNode->execute([152, '/nothing-here-ftp', '/nothing-here-root']);
$addNode->execute([153, $pool . '/.chunks/fog-aivA/owner/x', null]);
$addNode->execute([154, $work . '/other-store', null]);
$got = $nodes->nodeIDsWithPath($pool);
$t->check(
    'the same path and an alias in ngmRootPath are the store; a path that is not there and another store are not (got ' . json_encode($got) . ')',
    [150, 151] === array_values(array_intersect($got, range(150, 154)))
);
$addNode->execute([157, $work . '/mountpoint', null]);
$addNode->execute([158, $work . '/shut-store', null]);
$got = $nodes->nodeIDsWithPath($pool);
$t->check('an empty mount point can be the store', in_array(157, $got, true));
$t->check('a folder whose .mntcheck cannot be read can be the store', in_array(158, $got, true));
chmod($work . '/shut-store', 0700);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 158');
$fakeBin = $work . '/fakebin';
mkdir($fakeBin);
$path = (string)getenv('PATH');
file_put_contents(
    $fakeBin . '/stat',
    "#!/bin/sh\n"
    // stat -L -c <format> -- <path> <path>/.mntcheck
    . "last=\$5\n"
    . "echo \"\$last\" >> '$fakeBin/asked'\n"
    . "case \"\$last\" in\n"
    . "*/dead*) exec sleep 60 ;;\n"
    . "*/pipe*) sleep 60 & exit 0 ;;\n"
    . "*/stale*) echo \"stat: cannot statx '\$last': Stale file handle\" >&2; exit 1 ;;\n"
    . "*/half*) echo 5:7:81fd; echo \"stat: cannot statx '\$last': Stale file handle\" >&2; exit 1 ;;\n"
    . "*/other*) echo \"env: 'stat': No such file or directory\" >&2; exit 127 ;;\n"
    . "esac\n"
    . "PATH='$path'; export PATH\n"
    . "exec stat \"\$@\"\n"
);
chmod($fakeBin . '/stat', 0755);
putenv('PATH=' . $fakeBin . ':' . $path);
$asked = function () use ($fakeBin): array {
    $lines = (array)@file($fakeBin . '/asked', FILE_IGNORE_NEW_LINES);
    @unlink($fakeBin . '/asked');
    return array_count_values(array_filter($lines));
};
// Node 155 owns the archive, and its only path cannot be checked.
$addNode->execute([155, '/stale-mount', null]);
addRow($pdo, 150, 1, 155, 'archived', '');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 150, 'ftppath' => $pool, 'name' => 'n150']];
putFiles($pool . '/.chunks/fog-aivA/archive/151/1', ['.done' => 'x']);
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'an alias that cannot be checked: the sweep runs, and the archive of its node stays',
    'sweep' === ($job['kind'] ?? '') && !file_exists($pool . '/.chunks/fog-aivA/archive/151') && rebuildsWhole($pool, 150, 1, $gen150)
);
// The same for a node whose disk is not mounted.
$pdo->exec('UPDATE `imageArchive` SET `iaNodeID` = 157 WHERE `iaImageID` = 150');
putFiles($pool . '/.chunks/fog-aivA/archive/151/1', ['.done' => 'x']);
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'a node whose path is an empty mount point: the sweep runs, and its archive stays',
    'sweep' === ($job['kind'] ?? '') && !file_exists($pool . '/.chunks/fog-aivA/archive/151') && rebuildsWhole($pool, 150, 1, $gen150)
);
$addNode->execute([156, '/other-program', null]);
$t->check('a missing stat command is not a missing path', in_array(156, $nodes->nodeIDsWithPath($pool), true));
// The root itself: not there, not checkable, or a check that hangs.
putenv('PATH=' . $path);
$refused = [];
foreach (['not there' => '/nothing-here-root', 'stale' => '/stale-mount', 'marker only' => '/half-root', 'dead' => '/dead-root'] as $what => $at) {
    putenv('PATH=' . ('not there' === $what ? '' : $fakeBin . ':') . $path);
    try {
        $nodes->nodeIDsWithPath($at);
    } catch (\RuntimeException $e) {
        $refused[] = $what;
    }
}
$t->check('a root that gives no identity is refused, got ' . json_encode($refused), ['not there', 'stale', 'marker only', 'dead'] === $refused);
// And in the pass: the row of the archive is gone, so a sweep would delete it.
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 150');
$stale = $work . '/stale-pool';
rename($pool, $stale);
\FOGTestArchive\Svc::$nodes = [(object)['id' => 150, 'ftppath' => $stale, 'name' => 'n150']];
\FOGTestArchive\Svc::$log = [];
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'the swept folder cannot be checked: no sweep starts, nothing is deleted, and the log says so',
    null === $job && rebuildsWhole($stale, 150, 1, $gen150)
        && 1 === count(preg_grep('/Archive sweep skipped: /', \FOGTestArchive\Svc::$log))
);
putenv('PATH=' . $path);
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    '...and once it can be checked the same sweep deletes the archive',
    'sweep' === ($job['kind'] ?? '') && !file_exists($stale . '/.chunks/fog-aivA/archive/150')
);
rename($stale, $pool);
// Checks that hang. The bounds are far below the 60 seconds of one hang and
// far above the limits, so a slow machine does not fail them.
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 150');
putenv('PATH=' . $fakeBin . ':' . $path);
$addNode->execute([160, '/dead-a', '/dead-a/']);
$addNode->execute([161, '/dead-a', null]);
$addNode->execute([162, '/pipe-b', null]);
$asked();
$from = microtime(true);
$got = $nodes->nodeIDsWithPath($pool);
$took = microtime(true) - $from;
$t->check(
    sprintf('a check that hangs ends at its limit and keeps the node (got %s in %.1f s)', json_encode($got), $took),
    [] === array_diff([150, 160, 161, 162], $got) && $took < 30
);
$count = $asked();
$t->check(
    'each path is asked once, and one that hangs leaves time for the next (asked ' . json_encode($count) . ')',
    1 === ($count['/dead-a'] ?? 0) && 1 === ($count['/pipe-b'] ?? 0)
);
$t->check('a node with the swept path itself needs no check of its own', 1 === ($count[$pool] ?? 0));
for ($id = 163; $id < 193; ++$id) {
    $addNode->execute([$id, '/dead-' . $id, null]);
}
$from = microtime(true);
$got = $nodes->nodeIDsWithPath($pool);
$took = microtime(true) - $from;
$count = count(preg_grep('#^/(dead|pipe)#', array_keys($asked())));
$t->check(
    sprintf('many checks that hang end at the total limit: %d asked in %.1f s, and every node is kept', $count, $took),
    $count < 7 && $took < 30 &&[] === array_diff(range(160, 192), $got)
);
putenv('PATH=' . $path);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` >= 150');

// An image in Recently Deleted is not gone (#3494): a restore brings it back.
// The claim is old, so only the image and its saved rows decide.
$bin = $work . '/bin';
$binPending = $bin . '/.chunks/fog-aivA/pending';
putFiles($bin . '/.chunks/fog-aivA', ['owner' => $ours]);
$saved = [
    ['iaImageID' => '87', 'iaGeneration' => '2', 'iaNodeID' => '87', 'iaState' => 'archived', 'iaPendingPath' => ''],
    ['iaImageID' => '87', 'iaGeneration' => '3', 'iaNodeID' => '87', 'iaState' => 'pending',
        'iaPendingPath' => '.chunks/fog-aivA/pending/lab/img87.img87.gen3'],
    // A row of another node, marked broken while the storage was away.
    ['iaImageID' => '87', 'iaGeneration' => '5', 'iaNodeID' => '9387', 'iaState' => 'broken',
        'iaPendingPath' => '.chunks/fog-aivA/pending/lab/img87.img87.gen5'],
];
$putBin = $pdo->prepare('INSERT INTO `deletedObjects` (`doID`, `doType`, `doSnapshot`) VALUES (?, ?, ?)');
$putBin->execute([87, 'image', json_encode([
    'root' => ['row' => ['imageID' => '87', 'imagePath' => '/lab/img87']],
    'tables' => ['imageArchive' => $saved]
])]);
// Without a row; without a row, with the name from before the ID was in it;
// and the two its saved rows name.
$binStays = ['lab/img87.img87.gen1', 'lab/img87.gen4', 'lab/img87.img87.gen3', 'lab/img87.img87.gen5'];
foreach (array_merge($binStays, ['lab/img87.img87.gen2']) as $name) {
    putFiles($binPending . '/' . $name, ['d1p1.img' => $name]);
}
$binThere = function () use ($binPending, $binStays): array {
    clearstatcache();
    return array_values(array_filter(
        array_merge($binStays, ['lab/img87.img87.gen2']),
        function ($name) use ($binPending) {
            return $name === @file_get_contents($binPending . '/' . $name . '/d1p1.img');
        }
    ));
};
\FOGTestArchive\Svc::$nodes = [(object)['id' => 87, 'ftppath' => $bin, 'name' => 'n87']];
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
// Another entry cannot be read, and its text has no archive table in it.
$putDamaged = $pdo->prepare(
    'INSERT INTO `deletedObjects` (`doID`, `doType`, `doSnapshot`, `doName`, `doDeletedAt`)'
    . " VALUES (?, 'image', ?, ?, '2026-01-02 03:04:05')"
);
$putDamaged->execute([88, '{broken', 'win88']);
\FOGTestArchive\Svc::$log = [];
$job = aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'an entry of Recently Deleted cannot be read: nothing is swept, and the log says so',
    null === $job && 5 === count($binThere())
        && [] !== preg_grep('/A saved image in Recently Deleted cannot be read/', \FOGTestArchive\Svc::$log)
);
// The log names the entry and the way out (#4528). One damaged entry at a
// time: the first failed read ends the sweep.
$wayOut = static function (string $label): array {
    return preg_grep(
        '/A saved image in Recently Deleted cannot be read: ' . $label
            . '\. To end this, open Recently Deleted and delete that entry for good\.$/',
        \FOGTestArchive\Svc::$log
    );
};
$t->check('...and names the entry and the way out: ' . json_encode(\FOGTestArchive\Svc::$log), 1 === count($wayOut('win88')));
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doID` = 88');
foreach ([
    // binnedKeep() reads only an entry with this word in its text.
    'an entry that binnedKeep() cannot read' => [90, '{"imageArchive"', 'win90', 'win90', 1],
    // As a storage node reads it.
    'an entry with no name' => [91, '{broken', '', 'ID 91, deleted 2026-01-02 03:04:05', 0]
] as $what => list($id, $text, $name, $label, $isKeep)) {
    $putDamaged->execute([$id, $text, $name]);
    \FOGTestArchive\Svc::$log = [];
    $job = aivCycle(new \FOGTestArchive\Svc());
    $t->check(
        "$what: nothing is swept, and the log names it and the way out: " . json_encode(\FOGTestArchive\Svc::$log),
        null === $job && 5 === count($binThere()) && 1 === count($wayOut($label))
            && $isKeep === count(preg_grep('/the lists of archives to keep cannot be read/', \FOGTestArchive\Svc::$log))
    );
    $pdo->exec("DELETE FROM `deletedObjects` WHERE `doID` = $id");
}
\FOGTestArchive\Svc::$log = [];
aivCycle(new \FOGTestArchive\Svc());
$t->check(
    'an image in Recently Deleted: its copies with no row stay and are logged, the ones its saved rows name stay, one of a settled generation goes (left: '
        . implode(' ', $binThere()) . ')',
    $binStays === $binThere()
        && 2 === count(preg_grep('/Replaced copy kept, no history entry names it: .*img87/', \FOGTestArchive\Svc::$log))
);
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doID` = 87');
aivCycle(new \FOGTestArchive\Svc());
\FOGTestArchive\Svc::$clockShift = 0;
$t->check('its entry is gone too: every copy goes with the next sweep', [] === $binThere() && [] === aivPending($bin));

// The image is deleted while the sweep collects what stays: its rows go into
// the entry between two reads.
$mid = $work . '/mid';
$midRel = '.chunks/fog-aivA/pending/img89.img89.gen';
putFiles($mid . '/.chunks/fog-aivA', ['owner' => $ours]);
aivImage($pdo, 89, 'img89');
putFiles($mid . '/' . $midRel . '1', $g1);
addRow($pdo, 89, 1, 89, 'pending', $midRel . '1');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 89, 'ftppath' => $mid, 'name' => 'n89']];
$svc = new \FOGTestArchive\Svc();
for ($i = 0; $i < 3; $i++) {
    aivCycle($svc);
}
$midState = aivStates($pdo, 89);
putFiles($mid . '/' . $midRel . '2', $g2);
$midRow = addRow($pdo, 89, 2, 89, 'pending', $midRel . '2');
\FOGTestArchive\ImageArchiveManager::$onBinned = function () use ($pdo, $putBin) {
    $rows = $pdo->query('SELECT * FROM `imageArchive` WHERE `iaImageID` = 89')->fetchAll(\PDO::FETCH_ASSOC);
    $putBin->execute([89, 'image', json_encode([
        'root' => ['row' => ['imageID' => '89', 'imagePath' => 'img89']], 'tables' => ['imageArchive' => $rows]
    ])]);
    $pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 89');
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 89');
};
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
$svc = new \FOGTestArchive\Svc();
// Its ingest failed a moment ago, so this pass goes on to the sweep.
$svc->archiveFailed[$midRow] = true;
aivCycle($svc);
aivCycle($svc);
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    'an image is deleted while the sweep collects what stays: its archived generation and its waiting copy stay',
    [1 => 'archived'] === $midState && null === \FOGTestArchive\ImageArchiveManager::$onBinned && [] === aivStates($pdo, 89)
        && rebuildsWhole($mid, 89, 1, $g1) && is_file($mid . '/' . $midRel . '2/d1p1.img')
);
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doID` = 89');

// A waiting copy that holds a kept copy of another image (#3834). The child
// deletes the whole folder, after an ingest and in a sweep. A capture does not
// put such a copy there any more, but one of an older build can wait.
$held = $work . '/held';
$heldRel = '.chunks/fog-aivA/pending/';
putFiles($held . '/.chunks/fog-aivA', ['owner' => $ours]);
aivImage($pdo, 180, 'outer');
aivImage($pdo, 181, 'moved');
// What waits => the kept copy in it, and whose it is.
$inner = [
    'outer.img180.gen1' => 'a/b.movetmp.img181.gen1',
    'outer.img180.gen2' => 'x.movetmp.img182.gen4',
    // Its own copy, one of an image that is gone, and one of which a delete
    // began: nobody needs them.
    'outer.img180.gen3' => 'x.movetmp.img180.gen1',
    'outer.img180.gen4' => 'x.movetmp.img999.gen1',
    'outer.img180.gen5' => 'x.movetmp.img181.gen1.drop',
];
foreach ($inner as $name => $copy) {
    putFiles($held . '/' . $heldRel . $name, ['d1p1.img' => 'files of ' . $name]);
    putFiles($held . '/' . $heldRel . $name . '/' . $copy, ['d1p1.img' => 'inner of ' . $name]);
    addRow($pdo, 180, (int)substr($name, -1), 180, 'pending', $heldRel . $name);
}
// No archive of the image is trimmed here.
aivGlobalKeep(9);
$pdo->prepare(
    'INSERT INTO `deletedObjects` (`doID`, `doType`, `doSnapshot`, `doObjectID`, `doName`, `doFilePath`, `doFileGroups`)'
    . " VALUES (182, 'image', ?, 182, 'Secret name', 'elsewhere', '[1]')"
)->execute([json_encode([
    'root' => ['row' => ['imageID' => '182', 'imagePath' => 'elsewhere']], 'tables' => ['imageArchive' => []]
])]);
$waiting = function () use ($held, $heldRel, $inner): array {
    clearstatcache();
    return array_values(array_filter(array_keys($inner), function ($name) use ($held, $heldRel, $inner) {
        return 'inner of ' . $name === @file_get_contents("$held/$heldRel$name/{$inner[$name]}/d1p1.img");
    }));
};
\FOGTestArchive\Svc::$nodes = [(object)['id' => 180, 'ftppath' => $held, 'name' => 'n180']];
\FOGTestArchive\Svc::$log = \FOGTestArchive\Svc::$faults = [];
$svc = new \FOGTestArchive\Svc();
for ($i = 0; $i < 6; $i++) {
    aivCycle($svc);
}
$t->check(
    'a waiting copy that holds a kept copy of a live image or of one in Recently Deleted stays, with its row; the others are archived (left: '
        . json_encode($waiting()) . ', ' . json_encode(aivStates($pdo, 180)) . ')',
    ['outer.img180.gen1', 'outer.img180.gen2'] === $waiting()
        && [1 => 'pending', 2 => 'pending', 3 => 'archived', 4 => 'archived', 5 => 'archived'] === aivStates($pdo, 180)
);
$lines = preg_grep('/Waiting copy kept/', \FOGTestArchive\Svc::$log);
$t->check(
    'each is logged once in six passes, and the text names no image: ' . json_encode(array_values($lines)),
    2 === count($lines) && [] === preg_grep('/Secret name|img181/', \FOGTestArchive\Svc::$log)
);
// Archived by an older build, which could not delete the folder: the sweep does
// not delete it either. The same for a copy that no row names.
mkdir($held . '/.chunks/fog-aivA/archive/180/1', 0755, true);
copy($held . '/.chunks/fog-aivA/archive/180/3/.done', $held . '/.chunks/fog-aivA/archive/180/1/.done');
putFiles($held . '/' . $heldRel . 'outer.img180.gen1.drop/a.movetmp.img181.gen7', ['d1p1.img' => 'in a copy whose delete began']);
putFiles($held . '/' . $heldRel . 'outer.img180.gen2.drop', ['d1p1.img' => 'a copy whose delete began']);
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
$svc = new \FOGTestArchive\Svc();
aivCycle($svc);
aivCycle($svc);
\FOGTestArchive\Svc::$clockShift = 0;
clearstatcache();
$t->check(
    'the sweep keeps such a folder too, and deletes the one that holds nothing: ' . json_encode([aivPending($held), aivStates($pdo, 180)]),
    ['outer.img180.gen1', 'outer.img180.gen2'] === $waiting()
        && is_file($held . '/' . $heldRel . 'outer.img180.gen1.drop/a.movetmp.img181.gen7/d1p1.img')
        && !file_exists($held . '/' . $heldRel . 'outer.img180.gen2.drop')
        && 'archived' === aivStates($pdo, 180)[1]
);
// A folder that cannot be listed can hold one.
putFiles($held . '/' . $heldRel . 'outer.img180.gen6/shut', ['x' => 'x']);
addRow($pdo, 180, 6, 180, 'pending', $heldRel . 'outer.img180.gen6');
chmod($held . '/' . $heldRel . 'outer.img180.gen6/shut', 0000);
$svc = new \FOGTestArchive\Svc();
\FOGTestArchive\Svc::$log = \FOGTestArchive\Svc::$faults = [];
aivCycle($svc);
aivCycle($svc);
chmod($held . '/' . $heldRel . 'outer.img180.gen6/shut', 0755);
$t->check(
    'a waiting copy that cannot be looked into stays, and the cause is logged once: ' . json_encode(\FOGTestArchive\Svc::$faults),
    'pending' === aivStates($pdo, 180)[6] && 1 === count(preg_grep('/gen6 for a kept copy.*cannot be read/', \FOGTestArchive\Svc::$faults))
);
// Nobody needs the inner copies any more: the next passes go on.
$pdo->exec('DELETE FROM `deletedObjects` WHERE `doID` = 182');
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 181');
$svc = new \FOGTestArchive\Svc();
\FOGTestArchive\Svc::$clockShift = 40 * 86400;
for ($i = 0; $i < 5; $i++) {
    aivCycle($svc);
}
\FOGTestArchive\Svc::$clockShift = 0;
$left = aivPending($held);
$t->check(
    'the other images are gone for good: the copies are archived and their folders go (left: ' . json_encode($left) . ')',
    [] === $left && ['archived'] === array_values(array_unique(aivStates($pdo, 180)))
);
aivGlobalKeep(2);
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 180');
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 180');

// Two nodes of one FOG server on one storage (#3494): node 85 claimed the
// folder, and copies of node 86 wait in it.
$nas = $work . '/nas';
putFiles($nas . '/.chunks/fog-aivA', ['owner' => $ours]);
putFiles($nas . '/.chunks/fog-aivA/pending/img85.img85.gen1', $g1);
$rowIn = addRow($pdo, 85, 1, 86, 'pending', '.chunks/fog-aivA/pending/img85.img85.gen1');
$rowOut = addRow($pdo, 85, 2, 86, 'pending', '.chunks/fog-aivA/pending/img85.img85.gen2');
// A copy with the path of a row whose own copy is on another storage: its
// time is 11 minutes off.
putFiles($nas . '/.chunks/fog-aivA/pending/img85.img85.gen3', ['d1p1.img' => 'not that one']);
$rowOff = addRow($pdo, 85, 3, 86, 'pending', '.chunks/fog-aivA/pending/img85.img85.gen3');
$setCreated = $pdo->prepare('UPDATE `imageArchive` SET `iaCreated` = ? WHERE `iaID` = ?');
$setCreated->execute([\FOGTestArchive\Svc::niceDate('now -9 minutes')->format('Y-m-d H:i:s'), $rowIn]);
$setCreated->execute([\FOGTestArchive\Svc::niceDate('now -11 minutes')->format('Y-m-d H:i:s'), $rowOff]);
$nodeOf = function (int $id) use ($pdo): int {
    return (int)$pdo->query('SELECT `iaNodeID` FROM `imageArchive` WHERE `iaID` = ' . $id)->fetchColumn();
};
\FOGTestArchive\Svc::$nodes = [(object)['id' => 85, 'ftppath' => $nas, 'name' => 'n85']];
\FOGTestArchive\Svc::$nodeInstall = true;
aivCycle(new \FOGTestArchive\Svc());
\FOGTestArchive\Svc::$nodeInstall = false;
$t->check('a storage node install takes over no row of another node', 86 === $nodeOf($rowIn) && [1 => 'pending', 2 => 'pending', 3 => 'pending'] === aivStates($pdo, 85));
file_put_contents($nas . '/.chunks/fog-aivA/owner', $theirs);
aivCycle(new \FOGTestArchive\Svc());
$t->check('a folder another machine claimed: no row is taken over', 86 === $nodeOf($rowIn));
file_put_contents($nas . '/.chunks/fog-aivA/owner', $ours);
\FOGTestArchive\Svc::$log = [];
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$svc->pass();
aivReap($svc);
$t->check(
    'the machine that claimed the folder takes over the row whose copy is in it, archives it, and leaves the row whose copy is elsewhere',
    'ingest' === ($job['kind'] ?? '') && 85 === $nodeOf($rowIn) && 86 === $nodeOf($rowOut)
        && [1 => 'archived', 2 => 'pending', 3 => 'pending'] === aivStates($pdo, 85) && rebuildsWhole($nas, 85, 1, $g1)
        && 1 === count(preg_grep('/node ID 85 takes it/', \FOGTestArchive\Svc::$log))
);
$t->check(
    'a copy whose time is not that of the row is not taken over, stays, and is logged once in two passes',
    86 === $nodeOf($rowOff) && ['img85.img85.gen3'] === aivPending($nas)
        && 1 === count(preg_grep('/Waiting copy of another node left alone/', \FOGTestArchive\Svc::$log))
);
$archives = new ImageArchiveManager();
$t->check(
    'takeOver() changes a row only while it is pending and still of the node it was read with',
    false === $archives->takeOver($rowIn, 85, 86, null, null)
    && false === $archives->takeOver($rowOut, 84, 85, null, null)
        && 85 === $nodeOf($rowIn) && 86 === $nodeOf($rowOut)
);
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 85');

// Two pool records on the same store. Only the main worker may take over,
// and neither the disabled legacy route nor an unavailable pool is a fallback.
$managed = $work . '/managed-takeover';
$alias = $work . '/managed-alias';
$legacy = $work . '/managed-node-legacy';
$pending = '.chunks/fog-aivA/pending/img86.img86.gen1';
putFiles($managed . '/.chunks/fog-aivA', ['owner' => $ours]);
putFiles($managed . '/' . $pending, $g1);
mkdir($legacy);
symlink($managed, $alias);
$pdo->prepare('INSERT INTO nfsGroupMembers (ngmID, ngmFTPPath) VALUES (186, ?), (187, ?)')
    ->execute([$legacy, $legacy . '-remote']);
$pools = $pdo->prepare(
    'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID) '
    . "VALUES (201, 186, ?, ?, 0, 'abcd-4101'), (202, 187, ?, ?, 1, 'abcd-4101')"
);
$pools->execute([$managed, $alias, $managed, $managed]);
$managedRow = addRow($pdo, 86, 1, 187, 'pending', $pending);
$setCreated->execute([\FOGTestArchive\Svc::niceDate()->format('Y-m-d H:i:s'), $managedRow]);
$pdo->exec('UPDATE imageArchive SET iaPathID = 202 WHERE iaID = ' . $managedRow);
$binding = static function () use ($pdo, $managedRow): array {
    $result = $pdo->query('SELECT iaNodeID, iaPathID FROM imageArchive WHERE iaID = ' . $managedRow)->fetch(\PDO::FETCH_NUM);
    return array_map('intval', $result);
};
// The service and its children read the same UUID.
$mountedUuid = static function (string $uuid) use ($stubs): void {
    file_put_contents($stubs . '/uuid', $uuid . "\n");
};
file_put_contents($stubs . '/findmnt', "#!/bin/sh\ncat '$stubs/uuid'\n");
chmod($stubs . '/findmnt', 0700);
$previousPath = (string)getenv('PATH');
putenv('PATH=' . $stubs . ':' . $previousPath);
$mountedUuid('abcd-4101');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 186, 'ftppath' => $legacy, 'name' => 'managed node']];
$svc = new \FOGTestArchive\Svc();
try {
    aivCycle($svc);
    $t->check('a missing pool mount marker keeps the source node and pool', [187, 202] === $binding());
    touch($managed . '/.mntcheck');
    $mountedUuid('abcd-0000');
    aivCycle($svc);
    $t->check('a wrong filesystem UUID keeps both archive bindings', [187, 202] === $binding());
    $mountedUuid('abcd-4101');
    file_put_contents($managed . '/.chunks/fog-aivA/owner', $theirs);
    aivCycle($svc);
    $t->check('a different worker owner keeps both archive bindings', [187, 202] === $binding());
    file_put_contents($managed . '/.chunks/fog-aivA/owner', $ours);
    \FOGTestArchive\Svc::$nodeInstall = true;
    aivCycle($svc);
    $t->check('a storage-node worker takes over no managed row', [187, 202] === $binding());
    \FOGTestArchive\Svc::$nodeInstall = false;
    $different = $work . '/managed-other';
    putFiles($different . '/.chunks/fog-aivA', ['owner' => $ours]);
    putFiles($different . '/' . $pending, $g1);
    touch($different . '/.mntcheck');
    $setPoolRoot = $pdo->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFtpPath = ? WHERE snpID = 201');
    $setPoolRoot->execute([$different, $different]);
    aivCycle($svc);
    $t->check('matching UUID and file name on a different directory do not transfer the binding',
        [187, 202] === $binding());
    $setPoolRoot->execute([$managed, $alias]);
    $t->check('and the copy waits', file_exists($managed . '/' . $pending . '/d1p1.img'));
    $job = aivCycle($svc);
    $t->check('the main pass updates the owner and pool together for a started copy through an alias',
        [186, 201] === $binding());
    $t->check('and the same pass stores the copy in that pool, which is disabled (#3999)',
        ['ingest', $alias] === [$job['kind'] ?? null, $job['ftppath'] ?? null] && !file_exists($managed . '/' . $pending)
        && null !== ImageArchiveStore::readDone($managed, 'fog-aivA', 86, 1));
    aivCycle($svc);
    $t->check('the next pass keeps the new managed pair, archives the row and leaves the legacy store alone',
        [186, 201] === $binding() && [1 => 'archived'] === aivStates($pdo, 86) && ['.', '..'] === scandir($legacy));
} finally {
    \FOGTestArchive\Svc::$nodeInstall = false;
    putenv('PATH=' . $previousPath);
    unlink($stubs . '/findmnt');
    $pdo->exec('DELETE FROM imageArchive WHERE iaID = ' . $managedRow);
    $pdo->exec('DELETE FROM storageNodePaths WHERE snpID IN (201, 202)');
    $pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID IN (186, 187)');
}

// ---------------------------------------------------------------------------
// An empty owner file is what a crash leaves (#3494).
// ---------------------------------------------------------------------------
$hollow = function (string $name, int $age) use ($work): string {
    putFiles($work . '/' . $name . '/.chunks/fog-aivA', ['owner' => '']);
    touch($work . '/' . $name . '/.chunks/fog-aivA/owner', \time() - $age);
    return $work . '/' . $name;
};
$oldAge = ImageArchiveStore::CLAIM_LOCK_AGE + 60;
foreach ([ImageArchiveStore::class => 'hard links', NoLinkStore::class => 'no hard links'] as $class => $label) {
    $dir = $hollow('hollow-old-' . strlen($label), $oldAge);
    $t->check(
        "$label, an empty owner file older than 10 minutes: the claim replaces it, exact, and leaves no lock and no temp file",
        true === (new $class($dir, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
            && "aivA machine-a host-a\n" === file_get_contents($dir . '/.chunks/fog-aivA/owner')
            && ['owner'] === $names($dir)
    );
    $dir = $hollow('hollow-new-' . strlen($label), 5);
    $claimed = (new $class($dir, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a');
    $t->check(
        "$label, a younger empty owner file: the claim fails and leaves it",
        false === $claimed && '' === file_get_contents($dir . '/.chunks/fog-aivA/owner') && ['owner'] === $names($dir)
    );
    touch($dir . '/.chunks/fog-aivA/owner', \time() - $oldAge);
    $claimed = (new $class($dir, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a');
    $t->check("$label, the same file past that age: the claim works", true === $claimed);
}
// Another machine writes its owner between our look and our lock.
$dir = $hollow('hollow-race', $oldAge);
$a = new NoLinkStore($dir, 'fog-aivA');
$a->before = function () use ($dir) {
    file_put_contents($dir . '/.chunks/fog-aivA/owner', "aivA machine-b host-b\n");
};
$t->check(
    'an empty owner file that another machine fills first: the claim is refused and that owner stays',
    false === $a->claim('aivA', 'machine-a', 'host-a')
        && "aivA machine-b host-b\n" === file_get_contents($dir . '/.chunks/fog-aivA/owner')
);
// Text that names nobody, however old, is not empty: refused, as before.
$dir = $hollow('hollow-text', 0);
file_put_contents($dir . '/.chunks/fog-aivA/owner', "x\n");
touch($dir . '/.chunks/fog-aivA/owner', \time() - $oldAge);
$t->check(
    'an old owner file with text that names no machine: the claim is refused and the file stays',
    false === (new ImageArchiveStore($dir, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && "x\n" === file_get_contents($dir . '/.chunks/fog-aivA/owner')
);
// A link to an empty file is not an empty owner file.
$dir = $hollow('hollow-link', 0);
rename($dir . '/.chunks/fog-aivA/owner', $dir . '/target');
touch($dir . '/target', \time() - $oldAge);
symlink($dir . '/target', $dir . '/.chunks/fog-aivA/owner');
$t->check(
    'a link in the place of the owner file, to an old empty file: the claim is refused, the link and its target stay',
    false === (new ImageArchiveStore($dir, 'fog-aivA'))->claim('aivA', 'machine-a', 'host-a')
        && is_link($dir . '/.chunks/fog-aivA/owner') && '' === file_get_contents($dir . '/target')
);
// The service: a copy waits behind an empty owner file.
$dir = $hollow('hollow-pass', 5);
touch($dir . '/.mntcheck');
putFiles($dir . '/.chunks/fog-aivA/pending/img75.gen1', $g1);
addRow($pdo, 75, 1, 75, 'pending', '.chunks/fog-aivA/pending/img75.gen1');
\FOGTestArchive\Svc::$nodes = [(object)['id' => 75, 'ftppath' => $dir, 'name' => 'n75']];
aivGlobalKeep(0);
$job = aivCycle(new \FOGTestArchive\Svc());
aivGlobalKeep(2);
$t->check(
    'the service, an empty owner file and the archive off: no child starts, and nothing changes',
    null === $job && '' === file_get_contents($dir . '/.chunks/fog-aivA/owner') && [1 => 'pending'] === aivStates($pdo, 75)
);
$svc = new \FOGTestArchive\Svc();
$job = aivCycle($svc);
$t->check(
    'the service, a young empty owner file: the claim is tried and fails, and the copy still waits',
    'claim' === ($job['kind'] ?? '') && '' === file_get_contents($dir . '/.chunks/fog-aivA/owner')
        && [1 => 'pending'] === aivStates($pdo, 75) && ['img75.gen1'] === aivPending($dir)
);
touch($dir . '/.chunks/fog-aivA/owner', \time() - $oldAge);
\FOGTestArchive\Svc::$clockShift = ImageArchiveStore::CLAIM_RETRY + 60;
for ($i = 0; $i < 3; $i++) {
    aivCycle($svc);
}
\FOGTestArchive\Svc::$clockShift = 0;
$t->check(
    'the service, the same file an hour later: it is replaced, and the waiting copy is archived whole',
    [1 => 'archived'] === aivStates($pdo, 75) && rebuildsWhole($dir, 75, 1, $g1)
);
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaImageID` = 75');

// ---------------------------------------------------------------------------
// The sweep claims the folder too.
// ---------------------------------------------------------------------------
$swp = $work . '/swp';
$orphanSha = str_repeat('c', 64);
putFiles($swp . '/.chunks/fog-aivA/store/cc/cc', [$orphanSha => 'orphan chunk']);
list($rc, $err) = aivRun($script, [$classFile, $swp, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '--delete-pending']);
$t->check(
    'a sweep on an unclaimed folder writes the owner file with this machine\'s id, then sweeps',
    0 === $rc && 1 === preg_match(
        '/^aivA ' . preg_quote(ImageArchiveStore::localMachineId(), '/') . ' \S+\n$/D',
        (string)file_get_contents($swp . '/.chunks/fog-aivA/owner')
    ) && !file_exists($swp . '/.chunks/fog-aivA/store/cc/cc/' . $orphanSha)
);
$swp2 = $work . '/swp2';
putFiles($swp2 . '/.chunks/fog-aivA/store/cc/cc', [$orphanSha => 'orphan chunk']);
putFiles($swp2 . '/.chunks/fog-aivA/archive/9/9', ['f.idx' => 'recipe']);
file_put_contents($swp2 . '/.chunks/fog-aivA/owner', $theirs);
$beforeSwp = aivSnapshot($swp2);
list($rc, $err) = aivRun($script, [$classFile, $swp2, 'archive-sweep', 'fog-aivA', 'aivA', '--keep', '--delete-pending']);
$t->check(
    'a sweep on a folder another machine id owns deletes nothing and exits refusing, naming the claim',
    1 === $rc && false !== strpos($err, 'claimed by another FOG server') && $beforeSwp === aivSnapshot($swp2)
);

// ---------------------------------------------------------------------------
// S5 (#2331): the image's own keep number, protected generations, the trim
// races. MySQL only: the integration part needs the real images table.
// ---------------------------------------------------------------------------
if (!$sqlite) {
    // The Image model answers from this table, through the fake's responder.
    $fakeDb->responder = function ($sql, $binds) use ($pdo) {
        // The model's load joins four more tables; the keep number is a
        // column of images alone, so answer that row.
        if (0 !== strpos($sql, 'SELECT `images`.*')) {
            return null;
        }
        $id = (int)($binds['id'] ?? $binds[':id'] ?? 0);
        $st = $pdo->prepare('SELECT * FROM `images` WHERE `imageID` = ?');
        $st->execute([$id]);
        // A load reads one row, not a list.
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        return false === $row ? [] : $row + [
            'imageTypeName' => '', 'imageTypeValue' => '',
            'imagePartitionTypeName' => '', 'imagePartitionTypeValue' => ''
        ];
    };
    $mkImage = function (int $id, ?int $keep) use ($pdo) {
        $pdo->prepare(
            'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`,'
            . ' `imagePartitionTypeID`, `imageArchiveKeep`) VALUES (?, ?, ?, 1, 1, ?)'
        )->execute([$id, 'img' . $id, 'p' . $id, $keep]);
    };
    $states = function (int $imageID) use ($pdo) {
        $st = $pdo->prepare(
            'SELECT `iaGeneration`, `iaState` FROM `imageArchive` WHERE `iaImageID` = ? ORDER BY `iaGeneration`'
        );
        $st->execute([$imageID]);
        return $st->fetchAll(\PDO::FETCH_KEY_PAIR);
    };
    $protect = function (int $imageID, int $gen, int $on) use ($pdo) {
        $pdo->prepare('UPDATE `imageArchive` SET `iaProtected` = ? WHERE `iaImageID` = ? AND `iaGeneration` = ?')
            ->execute([$on, $imageID, $gen]);
    };
    $gens = function (int $imageID, int $n, string $state = 'archived') use ($pdo) {
        $ids = [];
        for ($g = 1; $g <= $n; $g++) {
            $ids[$g] = addRow($pdo, $imageID, $g, 3, $state, '');
        }
        return $ids;
    };

    // keepFor(): the image's own number, else the global one.
    aivGlobalKeep(0);
    $t->check(
        'keepFor: global 0 and image keep 5 gives 5',
        5 === ImageGenerations::keepFor((new \FOG\Items\Image())->set('archiveKeep', 5))
    );
    aivGlobalKeep(2);
    $t->check(
        'keepFor: global 2 and image keep 0 gives 0',
        0 === ImageGenerations::keepFor((new \FOG\Items\Image())->set('archiveKeep', 0))
            && 0 === ImageGenerations::keepFor((new \FOG\Items\Image())->set('archiveKeep', '0'))
    );
    $t->check(
        'keepFor: no own number (null or empty) gives the global 2',
        2 === ImageGenerations::keepFor((new \FOG\Items\Image())->set('archiveKeep', null))
            && 2 === ImageGenerations::keepFor((new \FOG\Items\Image())->set('archiveKeep', ''))
    );
    $mkImage(60, 4);
    $mkImage(61, null);
    $t->check(
        'keepFor takes an image id too, read from the images table',
        4 === ImageGenerations::keepFor(60) && 2 === ImageGenerations::keepFor(61)
    );

    // Keep 2, generations 1-5 archived, generation 1 protected: 5 and 4 stay,
    // 3 and 2 are deleting, 1 stays archived.
    $gens(70, 5);
    $protect(70, 1, 1);
    $t->check('trim marks two generations', 2 === $archives->trim(70, 2));
    $t->check(
        'protected 1 stays archived with 5 and 4; 3 and 2 are deleting',
        ['archived', 'deleting', 'deleting', 'archived', 'archived'] === array_values($states(70))
    );
    $t->check(
        'with keep 0 there are no candidates and trim marks nothing',
        [] === $archives->trimCandidates(70, 0) && 0 === $archives->trim(70, 0)
    );
    // A protected generation does not count toward the keep number.
    $gens(71, 4);
    $protect(71, 4, 1);
    $archives->trim(71, 1);
    $t->check(
        'a protected newest generation does not count toward N: keep 1 keeps 4 (protected) and 3',
        ['deleting', 'deleting', 'archived', 'archived'] === array_values($states(71))
    );

    // The race: a protect lands between trimCandidates() and markTrimmed().
    $ids = $gens(72, 3);
    $cand = $archives->trimCandidates(72, 1);
    $t->check('the candidates are generations 2 and 1', [$ids[2], $ids[1]] === $cand);
    $protect(72, 1, 1);
    $t->check('markTrimmed marks only the row still unprotected', 1 === $archives->markTrimmed($cand));
    $t->check(
        'the row protected after trimCandidates() stays archived; 2 is deleting',
        ['archived', 'deleting', 'archived'] === array_values($states(72))
    );

    // markDeleting() and requestDelete() on a protected generation.
    $gens(73, 2);
    $protect(73, 1, 1);
    $t->check('markDeleting refuses a protected generation', false === $archives->markDeleting(73, 1));
    $code = 0;
    $msg = '';
    try {
        ImageGenerations::requestDelete(73, 1);
    } catch (\Exception $e) {
        $code = $e->getCode();
        $msg = $e->getMessage();
    }
    $t->check(
        'requestDelete of a protected generation is 409 "Protected: remove the protection first"',
        409 === $code && 'Protected: remove the protection first' === $msg
            && 'archived' === $states(73)[1]
    );
    $protect(73, 1, 0);
    $answer = ImageGenerations::requestDelete(73, 1);
    $t->check(
        'after the protection is removed the same delete works',
        isset($answer['title']) && 'deleting' === $states(73)[1]
    );

    // requestUpdate(): protect, unprotect, label, and the refusals.
    $gens(74, 1);
    $row = ImageGenerations::requestUpdate(74, 1, ['protected' => true, 'label' => '  before the upgrade ']);
    $t->check(
        'requestUpdate sets protected and a trimmed label',
        true === $row['protected'] && 'before the upgrade' === $row['label'] && 'archived' === $row['state']
    );
    $row = ImageGenerations::requestUpdate(74, 1, ['protected' => false]);
    $t->check(
        'requestUpdate clears protected and leaves the label',
        false === $row['protected'] && 'before the upgrade' === $row['label']
    );
    $row = ImageGenerations::requestUpdate(74, 1, ['label' => '']);
    $t->check('requestUpdate clears the label', '' === $row['label']);
    $row = ImageGenerations::requestUpdate(74, 1, ['label' => 'same']);
    $row = ImageGenerations::requestUpdate(74, 1, ['label' => 'same']);
    $t->check('a write that changes nothing is still 200', 'same' === $row['label']);
    $refuse = function (array $body, int $img = 74, int $gen = 1) {
        try {
            ImageGenerations::requestUpdate($img, $gen, $body);
        } catch (\Exception $e) {
            return $e->getCode();
        }
        return 0;
    };
    $t->check('requestUpdate: an empty body is 400', 400 === $refuse([]));
    $t->check('requestUpdate: a control character in the label is 400', 400 === $refuse(['label' => "a\nb"]));
    $t->check('requestUpdate: a 256-character label is 400', 400 === $refuse(['label' => str_repeat('x', 256)]));
    $t->check('requestUpdate: a 255-character label is accepted', 0 === $refuse(['label' => str_repeat('x', 255)]));
    $t->check('requestUpdate: protected "maybe" is 400', 400 === $refuse(['protected' => 'maybe']));
    $t->check('requestUpdate: no such generation is 404', 404 === $refuse(['protected' => true], 74, 99));
    $pendingIds = $gens(75, 1, 'pending');
    $t->check(
        'requestUpdate: a pending generation is 409 and is not changed',
        409 === $refuse(['protected' => true], 75, 1) && '0' === (string)$pdo->query(
            'SELECT `iaProtected` FROM `imageArchive` WHERE `iaImageID` = 75'
        )->fetchColumn()
    );
    // A trim that marks the row deleting first wins: the update answers 409
    // and protects nothing.
    $gens(76, 3);
    $cand = $archives->trimCandidates(76, 1);
    $archives->markTrimmed($cand);
    $t->check(
        'a trim that marked generation 1 deleting first makes the protect answer 409',
        409 === $refuse(['protected' => true], 76, 1)
            && 0 === (int)$pdo->query(
                'SELECT COUNT(*) FROM `imageArchive` WHERE `iaImageID` = 76 AND `iaProtected` = 1'
            )->fetchColumn()
            && 'deleting' === $states(76)[1]
    );
    $gens(77, 1, 'broken');
    $t->check('requestUpdate: a broken generation can be protected', 0 === $refuse(['protected' => true], 77, 1));

    // _archiveSettle() trims by the image's own number. Image 80 has keep 1
    // under a global 0; image 81 has keep 0 under a global 2.
    $mkImage(80, 1);
    $mkImage(81, 0);
    foreach ([80 => '3', 81 => '3'] as $imgId => $gen) {
        putFiles(
            $root . '/.chunks/fog-aivA/pending/img' . $imgId . '.gen' . $gen,
            ['d1p1.img' => aivSeeded('fog-archive-s5-' . $imgId, 20000)]
        );
        aivRun($script, [
            $classFile, $root, 'archive-ingest', 'fog-aivA', 'aivA',
            '.chunks/fog-aivA/pending/img' . $imgId . '.gen' . $gen, (string)$imgId, $gen
        ]);
        addRow($pdo, $imgId, 1, 3, 'archived', '');
        addRow($pdo, $imgId, 2, 3, 'archived', '');
        addRow($pdo, $imgId, 3, 3, 'pending', '.chunks/fog-aivA/pending/img' . $imgId . '.gen' . $gen);
    }
    \FOGTestArchive\Svc::$nodes = [(object)['id' => 3, 'ftppath' => $root, 'name' => 'n3']];
    \FOGTestArchive\Svc::$machineId = ImageArchiveStore::localMachineId();
    \FOGTestArchive\Svc::$settings['FOG_UUID'] = 'aivA';
    $svc = new \FOGTestArchive\Svc();
    aivGlobalKeep(0);
    aivCycle($svc);
    aivCycle($svc);
    aivGlobalKeep(2);
    $s80 = $states(80);
    $t->check(
        'the pass trims image 80 by its own keep 1 under a global 0: 3 stays, 2 and 1 are marked and removed',
        [3 => 'archived'] === $s80
            && [] !== preg_grep('/Deleted archived generation 1 of image ID 80/', \FOGTestArchive\Svc::$log)
            && [] !== preg_grep('/Deleted archived generation 2 of image ID 80/', \FOGTestArchive\Svc::$log)
    );
    // Image 81 settles under global 2 with its own 0: nothing is trimmed.
    $pdo->exec("UPDATE `imageArchive` SET `iaState` = 'pending', `iaPendingPath` = '.chunks/fog-aivA/pending/img81.gen3' WHERE `iaImageID` = 81 AND `iaGeneration` = 3");
    aivCycle($svc);
    aivCycle($svc);
    $t->check(
        'the pass trims nothing for image 81, whose own keep 0 beats a global 2',
        ['archived', 'archived', 'archived'] === array_values($states(81))
    );
}

$t->finish();
