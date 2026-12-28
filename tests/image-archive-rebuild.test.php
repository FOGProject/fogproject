<?php
/**
 * The archive tier rebuilds a restored generation (#2331, S3, slice B).
 *
 * A restore request (ImageGenerations::requestRestore()) makes a disabled
 * image and a `queued` imageRestore row. FOGImageVerify then rebuilds the
 * generation from its recipes and the store in chunk-index.php's
 * archive-restore mode, places the folder with archive-place, and enables the
 * image only when every file matches.
 *
 * This runs the REAL pieces end to end on a temp ftppath:
 *  - S2's real ingest builds the archive (archive-ingest, as a plain process);
 *  - ImageGenerations::requestRestore() makes the restore request;
 *  - the real ImageVerify methods of the pass (_archivePass(), _restoreSettle(),
 *    _restoreStart(), startChunkIndex(), reapChunkIndex()), lifted into a class
 *    whose node list, settings, machine id and account are doubles, run the
 *    real children (the setpriv stand-in drops its options and execs the call);
 *  - the real managers' SQL, against a database.
 *
 * It needs a database. With no FOG_TEST_DSN it prints SKIP and exits 0. It
 * makes its own database, fog_archive_rebuild_<pid>, from the schema manifest.
 *
 * As root, chunk-index.php refuses to run (A19), so the test prints SKIP.
 *
 * Usage: php tests/image-archive-rebuild.test.php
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
use FOG\Managers\ImageRestoreManager;
use FOG\Util\BackgroundOperationOverview;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImageGenerations;

$dsn = (string)getenv('FOG_TEST_DSN');
if ('' === $dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the archive rebuild is not run\n";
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
if (0 === strpos($dsn, 'sqlite:') || !extension_loaded('pdo_mysql')) {
    echo "SKIP  the rebuild test needs MySQL or MariaDB\n";
    exit(0);
}

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/directory-db-connect.php';
require_once __DIR__ . '/lib/findmnt-stub.php';

$repo = dirname(__DIR__);
$classFile = $repo . '/packages/web/src/Util/ImageChunker.php';
$script = $repo . '/packages/service/lib/chunk-index.php';
$verifySrc = $repo . '/packages/web/src/Service/ImageVerify.php';
$serviceSrc = $repo . '/packages/web/src/Service/FOGService.php';

// The database: one per run, from the schema manifest.
$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_archive_rebuild_' . getmypid();
putenv('FOG_DIRECTORY_TEST_DB=' . $dbName);
$server = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', $dsn), ';');
$admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$dbName`");
$creator = getmypid();
register_shutdown_function(function () use ($admin, $dbName, $creator) {
    if (getmypid() === $creator) {
        $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
    }
});
$pdo = new \PDO(
    $server . ';dbname=' . $dbName . ';charset=utf8',
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
);
$manifest = require $repo . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $pdo->exec(portableCreate($pdo, $table['create']));
}

FogTestHarness::boot('image-archive-rebuild');
// PDODB gets an unbuffered link, as in production (a fetched and undrained
// statement fails the next query with 2014); $pdo stays the buffered link
// that the test writes and reads through.
directoryTestBindPdodb(
    new \PDO(
        $server . ';dbname=' . $dbName . ';charset=utf8',
        $user,
        $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
        ]
    )
);

// The work folder, made like mktemp -d; removed at the end.
$work = sys_get_temp_dir() . '/fog-archive-rebuild-' . getmypid() . '-' . bin2hex(random_bytes(4));
if (!mkdir($work, 0700, true)) {
    fwrite(STDERR, "cannot create $work\n");
    exit(1);
}
$work = (string)realpath($work);
register_shutdown_function(function () use ($work, $creator) {
    if (getmypid() === $creator) {
        arbRmTree($work);
    }
});
FogTestHarness::setStatic('ImageVerify', 'log', $work . '/imageverify.log');

// The parent: the real methods of the pass, with doubles for the node list,
// the settings, the account and the machine id.
eval(
    "namespace FOGTestRebuild;\n"
    . "use FOG\\Items\\Image;\n"
    . "use FOG\\Items\\StorageNode;\n"
    . "use FOG\\Managers\\ImageArchiveManager;\n"
    . "use FOG\\Managers\\FileHashManager;\n"
    . "use FOG\\Managers\\ImageManifestFileManager;\n"
    . "use FOG\\Managers\\ImageRestoreManager;\n"
    . "use FOG\\Util\\ImageArchiveStore;\n"
    . "use FOG\\Util\\ImageChunker;\n"
    . "use FOG\\Util\\StoragePaths;\n"
    . "use FOG\\Service\\ApiArchiveWrites;\n"
    . "use FOG\\Db\\PDODB;\n"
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
    . "    public \$archiveNoManifest = [];\n"
    . "    public static function auditBaseline(...\$row) {}\n"
    . "    public \$restoreFollow = null;\n"
    . "    public \$placeStarts = [];\n"
    . "    public \$poolWaits = [];\n"
    . "    public function waitDbReady() {}\n"
    . "    protected function releaseDbWhileIdle() {}\n"
    . "    public \$_archiveLast = '';\n"
    . "    public \$_chunkSweepDue = [];\n"
    . "    public \$_chunkSweepLast = [0, 0];\n"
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
    // The main server's writer: the manager calls, straight to the database.
    . "    public static \$writesFactory = null;\n"
    . "    public static \$posts = [];\n"
    . "    protected static function archiveWrites(array \$nodeIDs) {\n"
    . "        \$make = self::\$writesFactory;\n"
    . "        return null === \$make ? new \\FOG\\Service\\DbArchiveWrites() : \$make(\$nodeIDs);\n"
    . "    }\n"
    . "    protected static function _runAsAccount() { return self::\$runAs; }\n"
    . "    protected static function _setprivPath() { return self::\$setpriv; }\n"
    . "    protected static function _chunkIndexScript() { return self::\$script; }\n"
    . "    protected function _myNodes() { return self::\$nodes; }\n"
    . "    public static \$verifyHook = null;\n"
    // The real _verifyNode() is out of reach here; a test puts the one thing
    // it does that matters to the pass (a report to the main server) here.
    . "    private function _verifyNode(\$n) { if (null !== self::\$verifyHook) { (self::\$verifyHook)(); } }\n"
    . "    public function pass() { \$this->_commonOutput(); }\n"
    . "    private function _captureSweep(array \$nodes) {}\n"
    . "    private function _checkDeployments(array \$nodes) {}\n"
    . "    protected function serveReplicaHashes() {}\n"
    // What waitUntilDue() does after its reap.
    . "    public function follow() { \$this->_restoreFollow(); }\n"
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
    . "    public static function niceDate(\$d = 'now') { return new \\DateTime(\$d); }\n"
    . "    protected static function isStorageNodeInstall() { return null !== self::\$writesFactory; }\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveStats') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_archiveLog') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreFollow') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_managedRestores') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreSettle') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreFail') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreRefused') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_poolWaits') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreExpected') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreStart') . "\n"
    . \FogTestHarness::liftMethod($verifySrc, '_restoreLog') . "\n"
    . "}\n"
);

/**
 * Removes a tree; a link is removed, never followed.
 */
function arbRmTree(string $path): void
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
            arbRmTree($path . '/' . $name);
        }
    }
    @rmdir($path);
}

/**
 * sha256($prefix . $n), raw, for n = 0, 1, ...: bytes that do not repeat.
 */
function arbSeeded(string $prefix, int $bytes): string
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
function arbPutFiles(string $dir, array $files): void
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
 * A setpriv stand-in that drops its options and execs the command after --.
 * The child finds the stubs of the folder first: its environment is a clean
 * one, and a child of a pool asks findmnt (#3999).
 */
function arbSetpriv(string $dir): string
{
    $path = $dir . '/exec';
    file_put_contents(
        $path,
        "#!/bin/sh\n"
        . "PATH='$dir':\$PATH\n"
        . "while [ \"\$1\" != '--' ]; do shift; done\n"
        . "shift\n"
        . "exec \"\$@\"\n"
    );
    chmod($path, 0755);
    return $path;
}

/**
 * Runs chunk-index.php with a clean environment and $stdin on its standard
 * input; returns [exit, stderr].
 */
function arbRun(string $script, array $args, string $stdin = ''): array
{
    $errFile = (string)tempnam(sys_get_temp_dir(), 'arb-err-');
    $proc = proc_open(
        array_merge([PHP_BINARY, $script], $args),
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        sys_get_temp_dir(),
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C']
    );
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $status = proc_close($proc);
    $stderr = (string)file_get_contents($errFile);
    @unlink($errFile);
    clearstatcache();
    return [$status, $stderr];
}

/**
 * Reaps until the child is gone, for up to $seconds.
 */
function arbReap(\FOGTestRebuild\Svc $svc, int $seconds = 120): bool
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
function arbCycle(\FOGTestRebuild\Svc $svc): ?array
{
    $svc->pass();
    $job = null === $svc->chunkIndexProc ? null : ($svc->chunkIndexProc['job'] ?? null);
    arbReap($svc);
    clearstatcache();
    return $job;
}

/**
 * The chunk sha256 values of some bytes.
 */
function arbChunkShas(string $data): array
{
    $file = (string)tempnam(sys_get_temp_dir(), 'arb-chunks-');
    file_put_contents($file, $data);
    $shas = [];
    foreach ((new ImageChunker(dirname($file)))->chunks($file) as $chunk) {
        $shas[] = $chunk[2];
    }
    unlink($file);
    return $shas;
}

/**
 * The store file of a chunk.
 */
function arbStoreFile(string $root, string $sha): string
{
    return sprintf('%s/.chunks/fog-arbA/store/%s/%s/%s', $root, substr($sha, 0, 2), substr($sha, 2, 2), $sha);
}

/**
 * The files below a folder: relative path => bytes; links are not followed.
 */
function arbReadTree(string $dir): array
{
    $out = [];
    if (!is_dir($dir) || is_link($dir)) {
        return $out;
    }
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $entry) {
        if (is_file($entry->getPathname()) && !is_link($entry->getPathname())) {
            $out[substr($entry->getPathname(), strlen($dir) + 1)] = (string)file_get_contents($entry->getPathname());
        }
    }
    ksort($out);
    return $out;
}

/**
 * Adds a pending imageArchive row; returns its id.
 */
function arbAddRow(\PDO $pdo, int $imageID, int $gen, int $nodeID, string $state, string $path): int
{
    $pdo->prepare(
        'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`,'
        . ' `iaPendingPath`, `iaBytes`, `iaCreated`) VALUES (?, ?, ?, ?, ?, 0, ?)'
    )->execute([$imageID, $gen, $nodeID, $state, $path, '2030-01-01 10:00:00']);
    return (int)$pdo->lastInsertId();
}

/**
 * The state of one generation of an image.
 */
function arbGenState(\PDO $pdo, int $imageID, int $gen): ?string
{
    $st = $pdo->prepare('SELECT `iaState` FROM `imageArchive` WHERE `iaImageID` = ? AND `iaGeneration` = ?');
    $st->execute([$imageID, $gen]);
    $v = $st->fetchColumn();
    return false === $v ? null : (string)$v;
}

/**
 * One imageRestore row: [state, checked, message, new image id]; null when gone.
 */
function arbRestoreRow(\PDO $pdo, int $id): ?array
{
    $st = $pdo->prepare('SELECT `irState`, `irChecked`, `irMessage`, `irNewImageID` FROM `imageRestore` WHERE `irID` = ?');
    $st->execute([$id]);
    $row = $st->fetch(\PDO::FETCH_ASSOC);
    return false === $row ? null : [(string)$row['irState'], (string)$row['irChecked'], (string)$row['irMessage'], (int)$row['irNewImageID']];
}

/**
 * One image's enabled flag.
 */
function arbImageEnabled(\PDO $pdo, int $id): ?int
{
    $st = $pdo->prepare('SELECT `imageEnabled` FROM `images` WHERE `imageID` = ?');
    $st->execute([$id]);
    $v = $st->fetchColumn();
    return false === $v ? null : (int)$v;
}

/**
 * How many manifest rows an image has.
 */
function arbManifestCount(\PDO $pdo, int $imageID): int
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = ?');
    $st->execute([$imageID]);
    return (int)$st->fetchColumn();
}

/**
 * The expected list a restore child takes on stdin.
 */
function arbExpectedJson(array $files): string
{
    $list = [];
    foreach ($files as $rel => $data) {
        $list[] = ['path' => (string)$rel, 'size' => strlen($data), 'sha256' => hash('sha256', $data)];
    }
    return (string)json_encode($list);
}

// ---------------------------------------------------------------------------
// The fixture.
// ---------------------------------------------------------------------------
$root = $work . '/images';
mkdir($root);
// The installer's mount marker: the pass claims a folder only on storage that has it (#2857).
touch($root . '/.mntcheck');
$serverDir = 'fog-arbA';

$pdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (1, 'os', 'd')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (2, 'Multiple Partition', 'n')");
$pdo->exec("INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (3, 'Everything', 'all')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'group1')");
$pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, '
    . '`ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmWebroot`) '
    . "VALUES (3, 'master', '1', 1, ?, ?, '1', '192.0.2.50', 'u', 'p', 'fog')"
)->execute([$root . '/', $root]);
$imageIns = $pdo->prepare(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageDesc`, `imageOSID`, `imageTypeID`, '
    . '`imagePartitionTypeID`, `imageCompress`, `imageFormat`, `imageEnabled`) VALUES (?, ?, ?, ?, 1, 2, 3, 9, 4, 1)'
);
$assocIns = $pdo->prepare('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (?, 1, 1)');
foreach ([[7, 'img7', 'img7'], [8, 'img8', 'img8']] as $img) {
    $imageIns->execute([$img[0], $img[1], $img[2], 'the source']);
    $assocIns->execute([$img[0]]);
}

$t = new FogChecks();
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'overviewer', 'fixture')");
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$operation = static function (string $type, int $generation): array {
    foreach (BackgroundOperationOverview::snapshot()['rows'] ?? [] as $row) {
        if ($type === $row['operation'] && $generation === $row['sourceGeneration']) {
            return $row;
        }
    }
    return [];
};
$stubs = $work . '/stubs';
mkdir($stubs);
\FOGTestRebuild\Svc::$script = $script;
\FOGTestRebuild\Svc::$setpriv = arbSetpriv($stubs);
\FOGTestRebuild\Svc::$runAs = [
    'uid' => posix_getuid(),
    'gid' => posix_getgid(),
    'name' => 'fogstore',
    'dir' => $work,
];
\FOGTestRebuild\Svc::$settings = [
    'IMAGEVERIFYGLOBALENABLED' => 1,
    'IMAGECHUNKINDEX' => 0,
    'IMAGEARCHIVEGENERATIONS' => 50,
    'FOG_UUID' => 'arbA',
];
// The children run here, so they write this machine's id into the owner
// file; the parent must read the same one.
\FOGTestRebuild\Svc::$machineId = ImageArchiveStore::localMachineId();
if ('' === \FOGTestRebuild\Svc::$machineId) {
    $t->skip("this machine has no id (/etc/machine-id, /var/lib/dbus/machine-id, /etc/hostname)");
}
\FOGTestRebuild\Svc::$nodes = [(object)['id' => 3, 'ftppath' => $root, 'name' => 'n3']];
// FOG_ARCHIVE_VIA_API=1 (tests/image-archive-rebuild-via-node-report.test.php):
// the pass runs as a storage node (#2974). Every write goes through
// ApiArchiveWrites, signed with a key enrolled for node 3, to a transport
// that hands the request to the real NodeReportEndpoint in this process.
if ('1' === getenv('FOG_ARCHIVE_VIA_API')) {
    $keyFile = $work . '/node.key';
    $nodePem = \FOG\Net\NodeIdentity::ensureKey($keyFile);
    \FOG\Net\NodeIdentity::enroll([3], (string)$nodePem);
    \FOGTestRebuild\Svc::$writesFactory = static function (array $nodeIDs) use ($keyFile) {
        return new \FOG\Service\ApiArchiveWrites(
            $nodeIDs,
            [
                'keyFile' => static function () use ($keyFile) {
                    return $keyFile;
                },
                'url' => static function () {
                    return 'https://master.test/fog/service/nodereport.php';
                },
                'pin' => static function () {
                    return str_repeat('A', 43) . '=';
                },
                'now' => static function () {
                    return time();
                },
                'log' => static function ($line) {
                    \FOGTestRebuild\Svc::$log[] = $line;
                },
                'post' => static function ($url, array $headers, $body, $pin) {
                    $named = [];
                    foreach ($headers as $line) {
                        list($name, $value) = explode(': ', $line, 2);
                        $named[strtolower($name)] = $value;
                    }
                    list($code, $out) = \FOG\Net\NodeReportEndpoint::handle(
                        $named,
                        'POST',
                        (string)parse_url($url, PHP_URL_PATH),
                        $body,
                        time()
                    );
                    \FOGTestRebuild\Svc::$posts[] = json_decode($body, true);
                    return [$code, (string)json_encode($out)];
                },
            ]
        );
    };
}
$svc = new \FOGTestRebuild\Svc();

/**
 * Archives one generation of image 7 through the real ingest; $withManifest
 * also records the capture manifest rows.
 */
$archiveGen = function (int $gen, array $files, bool $withManifest, ?callable $observe = null) use ($pdo, $root, $svc) {
    arbPutFiles($root . '/.chunks/fog-arbA/pending/img7.gen' . $gen, $files);
    arbAddRow($pdo, 7, $gen, 3, 'pending', '.chunks/fog-arbA/pending/img7.gen' . $gen);
    if ($withManifest) {
        $ins = $pdo->prepare(
            'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
            . ' VALUES (7, ?, ?, ?, ?, ?)'
        );
        foreach ($files as $rel => $data) {
            $ins->execute([$gen, (string)$rel, strlen($data), hash('sha256', $data), '2030-01-01 10:00:00']);
        }
    }
    if (null !== $observe) {
        $observe();
    }
    for ($i = 0; $i < 8 && 'archived' !== arbGenState($pdo, 7, $gen); $i++) {
        arbCycle($svc);
    }
};
/**
 * Requests a restore of a generation of image 7 through the real code.
 *
 * @return array|null ['restoreID', 'imageID']; null when it was refused
 */
$request = function (int $gen) {
    try {
        $r = ImageGenerations::requestRestore(new \FOG\Items\Image(7), $gen);
        return ['restoreID' => $r['restoreID'], 'imageID' => $r['imageID']];
    } catch (\Throwable $e) {
        fwrite(STDERR, 'request refused: ' . $e->getMessage() . "\n");
        return null;
    }
};
/**
 * Passes (each with its child) until the restore is done or failed.
 *
 * @return string[] the kinds of the children the passes started
 */
$drive = function (int $restoreID, int $max = 8, ?callable $observe = null) use ($svc, $pdo) {
    $kinds = [];
    for ($i = 0; $i < $max; $i++) {
        $job = arbCycle($svc);
        if (null !== $job) {
            $kinds[] = (string)$job['kind'];
        }
        $row = arbRestoreRow($pdo, $restoreID);
        if (null !== $observe) {
            $observe();
        }
        if (null === $row || in_array($row[0], ['done', 'failed'], true)) {
            break;
        }
    }
    return $kinds;
};
/**
 * Passes that sweep what the restores left.
 */
$sweepUp = function () use ($svc) {
    for ($i = 0; $i < 3; $i++) {
        arbCycle($svc);
    }
};
$restoreDir = $root . '/.chunks/fog-arbA/restore';
$leftOver = function () use ($restoreDir) {
    return is_dir($restoreDir) ? array_values(array_diff((array)scandir($restoreDir), ['.', '..'])) : [];
};

// Files per generation. Each generation has its own bytes, so a chunk of one
// is in no other, and removing it breaks that generation alone.
$mk = function (string $tag) {
    // Sorted, as arbReadTree() returns a folder, so a tree compares with ===.
    return [
        'd1.mbr' => arbSeeded('arb-' . $tag . '-mbr-', 512),
        'd1p1.img' => arbSeeded('arb-' . $tag . '-p1-', 400000),
        'sub/d1p2.img' => arbSeeded('arb-' . $tag . '-p2-', 150000),
    ];
};
$g = [];
foreach ([2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14] as $n) {
    $g[$n] = $mk('g' . $n);
}

// ---------------------------------------------------------------------------
// 1. A rebuild whose files all match enables the image: checked = manifest.
// ---------------------------------------------------------------------------
$archiveGen(2, $g[2], true, static function () use ($t, $operation) {
    $row = $operation('image-archive', 2);
    $t->check('overview reads the native pending generation and archive node',
        'pending' === ($row['status'] ?? '') && 'master' === $row['source'] && null === $row['progress']);
});
$t->check('setup: generation 2 is archived by the real ingest', 'archived' === arbGenState($pdo, 7, 2));
$t->check('overview reads the archived state after native ingest',
    'archived' === ($operation('image-archive', 2)['status'] ?? ''));
$t->check(
    'the "Archived generation" line is logged when the write took (main server and node alike)',
    1 === count(
        array_filter(
            \FOGTestRebuild\Svc::$log,
            static function ($l) {
                return false !== strpos((string)$l, 'Archived generation 2 of image ID 7');
            }
        )
    )
);
// A restore keeps the recovery partition option (#3578), the Fast Startup
// option (#3790) and the boot entry cleanup (#3989) of the image.
$options = static function (int $id) use ($pdo) {
    return (string)$pdo->query('SELECT CONCAT(`imageWimRecovery`, `imageWimFastStartupOff`, `imageCleanBootEntries`) FROM `images` WHERE `imageID` = ' . $id)->fetchColumn();
};
$pdo->exec('UPDATE `images` SET `imageWimRecovery` = 1, `imageWimFastStartupOff` = 1, `imageCleanBootEntries` = 2 WHERE `imageID` = 7');
$r2 = $request(2);
$t->check('setup: a restore of generation 2 is requested: a disabled new image and a queued row', null !== $r2
    && ['queued', '', '', $r2['imageID']] === arbRestoreRow($pdo, $r2['restoreID'])
    && 0 === arbImageEnabled($pdo, $r2['imageID']));
$t->check('a restore of an image with the three options on keeps them', null !== $r2 && '112' === $options($r2['imageID']));
$pdo->exec('UPDATE `images` SET `imageWimRecovery` = 0, `imageWimFastStartupOff` = 0, `imageCleanBootEntries` = 0 WHERE `imageID` = 7');
$restoreStates = [];
$observe = static function () use (&$restoreStates, $t, $operation) {
    $row = $operation('image-restore', 2);
    $state = $row['status'] ?? '';
    if (!isset($restoreStates[$state])) {
        $t->check("overview reads restore phase $state with no live progress claim",
            'img7 (generation 2)' === ($row['targetImage'] ?? '') && null === $row['progress']);
        $restoreStates[$state] = true;
    }
};
$observe();
$kinds = $drive($r2['restoreID'], 8, $observe);
$t->check('overview sees the native restore advance from queued through placement to done',
    ['queued', 'running', 'placing', 'done'] === array_keys($restoreStates));
$row = arbRestoreRow($pdo, $r2['restoreID']);
$t->check(
    'manifest: the restore ends done, checked = manifest, empty message, got ' . json_encode($row) . ' ' . json_encode($kinds),
    ['done', 'manifest', ''] === array_slice((array)$row, 0, 3)
);
$t->check('manifest: the jobs were one restore, one place', ['restore', 'place'] === array_slice($kinds, 0, 2));
$t->check('manifest: the new image is enabled', 1 === arbImageEnabled($pdo, $r2['imageID']));
$t->check('manifest: the folder at the new path holds exactly the original files', $g[2] === arbReadTree($root . '/img7_gen2'));
$t->check('manifest: the new image has a manifest row per file', count($g[2]) === arbManifestCount($pdo, $r2['imageID']));
$t->check('manifest: the source generation is still archived', 'archived' === arbGenState($pdo, 7, 2));
$sweepUp();
$t->check('manifest: after the next sweep nothing is under restore/', [] === $leftOver());
$t->check('manifest: the sweep left the placed image folder', $g[2] === arbReadTree($root . '/img7_gen2'));

// ---------------------------------------------------------------------------
// 2. No capture manifest. The main server records one from the archive when it
// archives the generation (#3525). It takes none from a storage node for an
// older generation, so there the check uses the ingest's .done and says so.
// ---------------------------------------------------------------------------
$checkedAs = '1' === getenv('FOG_ARCHIVE_VIA_API') ? 'ingest' : 'manifest';
$archiveGen(3, $g[3], false);
$r3 = $request(3);
$t->check('a restore of an image with the three options off leaves them off', '000' === $options($r3['imageID']));
$drive($r3['restoreID']);
$row = arbRestoreRow($pdo, $r3['restoreID']);
$t->check(
    "ingest: the restore ends done, checked = $checkedAs, got " . json_encode($row),
    ['done', $checkedAs, ''] === array_slice((array)$row, 0, 3) && 1 === arbImageEnabled($pdo, $r3['imageID'])
);
$t->check('ingest: the files are the originals', $g[3] === arbReadTree($root . '/img7_gen3'));
$t->check('ingest: the new image has manifest rows read from the placed files', count($g[3]) === arbManifestCount($pdo, $r3['imageID']));
$sweepUp();

// ---------------------------------------------------------------------------
// 3. Each negative case: failed, image disabled, nothing at the new path,
// nothing under restore/ after the next sweep.
// ---------------------------------------------------------------------------
$negative = function (string $label, int $gen, ?string $expectCause, string $expectState) use ($request, $drive, $sweepUp, $leftOver, $pdo, $root, $t) {
    $r = $request($gen);
    if (null === $r) {
        $t->check("$label: the request was made", false);
        return;
    }
    $drive($r['restoreID']);
    $row = arbRestoreRow($pdo, $r['restoreID']);
    $t->check("$label: the restore is failed, got " . json_encode($row), null !== $row && 'failed' === $row[0] && '' !== $row[2]);
    $t->check("$label: the new image is still disabled", 0 === arbImageEnabled($pdo, $r['imageID']));
    $t->check("$label: nothing is at the new path", !file_exists($root . '/img7_gen' . $gen) && !is_link($root . '/img7_gen' . $gen));
    $t->check("$label: the new image has no manifest rows", 0 === arbManifestCount($pdo, $r['imageID']));
    $t->check("$label: the source generation is $expectState", $expectState === arbGenState($pdo, 7, $gen));
    $sweepUp();
    $t->check("$label: nothing is under restore/ after the next sweep", [] === $leftOver());
};

// A tampered manifest row: the rebuilt file does not match it.
$archiveGen(4, $g[4], true);
$pdo->prepare('UPDATE `imageManifestFiles` SET `imfSha256` = ? WHERE `imfImageID` = 7 AND `imfGeneration` = 4 AND `imfPath` = ?')
    ->execute([str_repeat('0', 64), 'd1.mbr']);
$negative('tampered manifest row', 4, 'file', 'archived');

// A missing recipe.
$archiveGen(5, $g[5], true);
unlink($root . '/.chunks/fog-arbA/archive/7/5/d1.mbr.idx');
$negative('missing recipe', 5, 'file', 'archived');

// An extra recipe: a recipe no expected file names.
$archiveGen(6, $g[6], true);
copy($root . '/.chunks/fog-arbA/archive/7/6/d1.mbr.idx', $root . '/.chunks/fog-arbA/archive/7/6/extra.mbr.idx');
$negative('extra recipe', 6, 'file', 'archived');

// A missing store chunk: the cause is chunk, and the generation is broken.
$archiveGen(7, $g[7], true);
$shas = arbChunkShas($g[7]['d1p1.img']);
unlink(arbStoreFile($root, $shas[0]));
$negative('missing store chunk', 7, 'chunk', 'broken');

// A store chunk with the wrong bytes: the same.
$archiveGen(8, $g[8], true);
$shas = arbChunkShas($g[8]['sub/d1p2.img']);
$file = arbStoreFile($root, $shas[0]);
file_put_contents($file, str_repeat('x', (int)filesize($file)));
$negative('store chunk with wrong bytes', 8, 'chunk', 'broken');

// An empty expected list: no manifest rows and no readable .done.
$archiveGen(9, $g[9], false);
unlink($root . '/.chunks/fog-arbA/archive/7/9/.done');
$pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 7 AND `imfGeneration` = 9');
$negative('empty expected list', 9, null, 'archived');

// The child itself refuses an empty list, a bad list and a duplicate path.
$a = [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '9', '9001'];
list($rc, $err) = arbRun($script, $a, '[]');
$t->check('archive-restore with an empty list exits non-zero and writes no result', 0 !== $rc && null === ImageArchiveStore::readRestoreResult($root, $serverDir, 9001));
list($rc, $err) = arbRun($script, $a, 'not json');
$t->check('archive-restore with a list that is not JSON exits non-zero', 0 !== $rc);

// ---------------------------------------------------------------------------
// 3b. The free-space check (S6): the rebuild refuses to start without room
// for the rebuilt size plus the margin, before any file is written.
// ---------------------------------------------------------------------------
// The margin: 1 GiB, or 5% of the size (rounded up) when that is more.
$gib = 1073741824;
$t->check(
    'withMargin(): 1 GiB up to 20 GiB, 5% rounded up above it',
    $gib === ImageArchiveStore::withMargin(0)
        && 21 + $gib === ImageArchiveStore::withMargin(21)
        && 21 * $gib === ImageArchiveStore::withMargin(20 * $gib)
        && 42 * $gib === ImageArchiveStore::withMargin(40 * $gib)
        && 40 * $gib + 21 + 2 * $gib + 2 === ImageArchiveStore::withMargin(40 * $gib + 21)
);

// A size past what an int holds is capped at NEED_MAX, so the margin
// cannot overflow: the exact answer is NEED_MAX plus its 5% (NEED_MAX is
// a multiple of 20). The return type is int, so is_int() proves nothing.
$t->check(
    'withMargin() of the largest int caps at NEED_MAX plus 5%, with no overflow',
    ImageArchiveStore::NEED_MAX + intdiv(ImageArchiveStore::NEED_MAX, 20)
        === ImageArchiveStore::withMargin(PHP_INT_MAX)
);

// End to end, on the real disk: two recipes of 2^62 bytes each (together
// past PHP_INT_MAX) fail the restore with the message, not an overflow; the
// image stays disabled, and nothing is written under restore/<id>/. The
// free-space pass reads only the recipes, so no chunk of that size has to
// exist.
$g[60] = $mk('g60');
$archiveGen(60, $g[60], true);
foreach (['d1.mbr', 'd1p1.img'] as $name) {
    $idx = $root . '/.chunks/fog-arbA/archive/7/60/' . $name . '.idx';
    $header = json_decode((string)strtok((string)file_get_contents($idx), "\n"), true);
    $header['size'] = 1 << 62;
    file_put_contents($idx, json_encode($header) . "\n" . '0 ' . (1 << 62) . ' ' . str_repeat('ab', 32) . "\n");
}
$r60 = $request(60);
if (null === $r60) {
    $t->check('free space: the request was made', false);
} else {
    $kinds = $drive($r60['restoreID']);
    $row = arbRestoreRow($pdo, $r60['restoreID']);
    $t->check(
        'free space: a restore bigger than the free space fails with the message, got ' . json_encode($row),
        null !== $row && 'failed' === $row[0]
            && 0 === strpos($row[2], 'Not enough free space on the storage node: the restore needs ')
            && false !== strpos($row[2], ' is free')
    );
    $t->check(
        'free space: the restore child ran and no place followed, got ' . json_encode($kinds),
        'restore' === ($kinds[0] ?? null) && !in_array('place', $kinds, true)
    );
    $t->check('free space: the new image is still disabled', 0 === arbImageEnabled($pdo, $r60['imageID']));
    $t->check('free space: nothing is under restore/<id>/', !file_exists($restoreDir . '/' . $r60['restoreID']));
    $t->check('free space: nothing is at the new path', !file_exists($root . '/img7_gen60'));
    $t->check('free space: the source generation is still archived', 'archived' === arbGenState($pdo, 7, 60));
}
$sweepUp();
// The sweep keeps those recipes: its logical sum stays an int too, and it
// still writes stats.json.
$stats = ImageArchiveStore::readStats($root, $serverDir);
$t->check(
    'stats: a logical size past PHP_INT_MAX is written as PHP_INT_MAX, got ' . json_encode($stats),
    null !== $stats && PHP_INT_MAX === $stats['logical']
);

// In process, with the reader replaced: the threshold, false, and the
// unreadable recipe of the first pass.
$setFree = static function ($fn) {
    FogTestHarness::setStatic(ImageArchiveStore::class, 'freeSpace', $fn);
};
$g[61] = $mk('g61');
$archiveGen(61, $g[61], false);
$expected61 = [];
foreach ($g[61] as $rel => $data) {
    $expected61[$rel] = ['size' => strlen($data), 'sha256' => hash('sha256', $data)];
}
$want61 = ImageArchiveStore::withMargin((int)array_sum(array_map('strlen', $g[61])));
$asked = [];
$tryRoom = function (int $irID, $free) use ($setFree, $root, $serverDir, $expected61, &$asked) {
    $asked = [];
    $setFree(static function ($dir) use ($free, &$asked) {
        $asked[] = $dir;
        return $free;
    });
    $ok = (new ImageArchiveStore($root, $serverDir))->restore(7, 61, $irID, $expected61);
    $setFree('disk_free_space');
    clearstatcache();
    return [$ok, ImageArchiveStore::readRestoreResult($root, $serverDir, $irID)];
};
list($ok, $res) = $tryRoom(9201, $want61 - 1);
$t->check(
    'free space: one byte short of size + margin refuses with cause other and the formatted need and free, got ' . json_encode($res),
    false === $ok && null !== $res && false === $res['ok'] && 'other' === $res['cause']
        && 'Not enough free space on the storage node: the restore needs 1.00 GiB, 1.00 GiB is free' === $res['message']
        && !file_exists($restoreDir . '/9201')
);
$t->check('free space: the reader is asked about the restore folder', [(string)realpath($restoreDir)] === $asked);
list($ok, $res) = $tryRoom(9202, $want61);
$t->check(
    'free space: exactly size + margin is enough: the rebuild completes, got ' . json_encode($res),
    true === $ok && null !== $res && true === $res['ok'] && $g[61] === arbReadTree($restoreDir . '/9202')
);
$poolStore = new ImageArchiveStore($root, $serverDir);
$t->check(
    'a legacy rebuild result cannot place a managed restore',
    !$poolStore->place(9202, 'pool_restore_61', 201)
        && !file_exists($root . '/pool_restore_61')
);
$t->check(
    'a managed rebuild result can only be read on its recorded pool',
    $poolStore->restore(7, 61, 9205, $expected61, 201)
        && null === ImageArchiveStore::readRestoreResult($root, $serverDir, 9205)
        && null === ImageArchiveStore::readRestoreResult($root, $serverDir, 9205, 202)
        && true === (ImageArchiveStore::readRestoreResult($root, $serverDir, 9205, 201)['ok'] ?? false)
);
$t->check(
    'placement preserves the pool identity alongside the placed file list',
    $poolStore->place(9205, 'pool_restore_61', 201)
        && null === ImageArchiveStore::readRestoreResult($root, $serverDir, 9205, 202)
        && $expected61 === (ImageArchiveStore::readRestoreResult($root, $serverDir, 9205, 201)['placed'] ?? null)
);
arbRmTree($root . '/pool_restore_61');
@unlink($restoreDir . '/9205.result.json');
list($ok, $res) = $tryRoom(9203, false);
$t->check(
    'free space: a free space that cannot be read refuses the restore, got ' . json_encode($res),
    false === $ok && null !== $res && false === $res['ok'] && 'other' === $res['cause']
        && 'The free space on the storage node could not be read' === $res['message']
        && !file_exists($restoreDir . '/9203')
);
// A recipe the first pass cannot read fails with cause file, before the
// free space is read and before any file is written.
$idx = $root . '/.chunks/fog-arbA/archive/7/61/sub/d1p2.img.idx';
$saved = (string)file_get_contents($idx);
file_put_contents($idx, $saved . "garbage\n");
list($ok, $res) = $tryRoom(9204, PHP_INT_MAX);
$t->check(
    'free space: an unreadable recipe in the first pass fails with cause file, before the free space is read, got ' . json_encode($res),
    false === $ok && null !== $res && 'file' === $res['cause'] && [] === $asked
        && !file_exists($restoreDir . '/9204')
);
file_put_contents($idx, $saved);
foreach ([9201, 9202, 9203, 9204] as $id) {
    arbRmTree($restoreDir . '/' . $id);
    @unlink($restoreDir . '/' . $id . '.result.json');
}

// ---------------------------------------------------------------------------
// 4. The restart rules.
// ---------------------------------------------------------------------------
// A running row without a result is failed: interrupted. The slot is empty.
$archiveGen(10, $g[10], true);
$r = $request(10);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'running' WHERE `irID` = ?")->execute([$r['restoreID']]);
arbCycle($svc);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('restart: a running row with no result is failed, got ' . json_encode($row), null !== $row && 'failed' === $row[0] && '' !== $row[2]);
$t->check('restart: the generation is still archived and nothing was placed', 'archived' === arbGenState($pdo, 7, 10) && !file_exists($root . '/img7_gen10'));
$sweepUp();

// A running row with a result ok continues at Place.
$archiveGen(11, $g[11], true);
$r = $request(11);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'running' WHERE `irID` = ?")->execute([$r['restoreID']]);
list($rc, $err) = arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '11', (string)$r['restoreID']], arbExpectedJson($g[11]));
$t->check('restart: the restore child alone wrote an ok result', 0 === $rc && true === (ImageArchiveStore::readRestoreResult($root, $serverDir, $r['restoreID'])['ok'] ?? false));
$kinds = $drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'restart: a running row with a result continues at Place and ends done, got ' . json_encode($row) . ' ' . json_encode($kinds),
    'done' === $row[0] && 'place' === ($kinds[0] ?? '') && 1 === arbImageEnabled($pdo, $r['imageID']) && $g[11] === arbReadTree($root . '/img7_gen11')
);
$sweepUp();

// A placing row completes only when the placed files match.
$archiveGen(12, $g[12], true);
$r = $request(12);
list($rc) = arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '12', (string)$r['restoreID']], arbExpectedJson($g[12]));
list($rc2) = arbRun($script, [$classFile, $root, 'archive-place', $serverDir, 'arbA', (string)$r['restoreID'], 'img7_gen12']);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
arbCycle($svc);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'restart: a placing row whose placed files match is done, checked, and enables the image, got ' . json_encode($row),
    0 === $rc && 0 === $rc2 && 'done' === $row[0] && 'manifest' === $row[1] && 1 === arbImageEnabled($pdo, $r['imageID'])
);
$sweepUp();

$archiveGen(13, $g[13], true);
$r = $request(13);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '13', (string)$r['restoreID']], arbExpectedJson($g[13]));
// The place child hashes the files, so the tamper goes in BEFORE it.
file_put_contents($root . '/.chunks/fog-arbA/restore/' . $r['restoreID'] . '/d1.mbr', 'tampered after the rebuild');
arbRun($script, [$classFile, $root, 'archive-place', $serverDir, 'arbA', (string)$r['restoreID'], 'img7_gen13']);
$res = ImageArchiveStore::readRestoreResult($root, $serverDir, $r['restoreID']);
$t->check(
    'restart: the place child wrote the placed list it read, with the tampered file',
    is_array($res['placed'] ?? null) && hash('sha256', 'tampered after the rebuild') === ($res['placed']['d1.mbr']['sha256'] ?? '')
);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
arbCycle($svc);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'restart: a placing row whose placed files do not match is failed and the image stays disabled, got ' . json_encode($row),
    'failed' === $row[0] && 0 === arbImageEnabled($pdo, $r['imageID']) && 0 === arbManifestCount($pdo, $r['imageID'])
);
$sweepUp();

// The settle reads no image file: the place child did.
$settleSrc = \FogTestHarness::liftMethod($verifySrc, '_restoreSettle');
$t->check(
    'settle: _restoreSettle() has no hash_init, fopen, fread or _walk',
    '' !== $settleSrc && 0 === preg_match('/hash_init|hash_file|fopen|fread|_walk|folderMatches/', $settleSrc)
);

// A place cut off after the move: the folder is at the new path, the result
// has no placed list. The next pass starts the place again and it resumes.
$g[41] = $mk('g41');
$archiveGen(41, $g[41], true);
$r = $request(41);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '41', (string)$r['restoreID']], arbExpectedJson($g[41]));
rename($restoreDir . '/' . $r['restoreID'], $root . '/img7_gen41');
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
$res = ImageArchiveStore::readRestoreResult($root, $serverDir, $r['restoreID']);
$t->check('resume: the setup has an ok result with no placed list', true === $res['ok'] && null === $res['placed']);
$kinds = $drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'resume: a placing row with the folder moved and no placed list starts the place again and ends done, got ' . json_encode($row) . ' ' . json_encode($kinds),
    'done' === $row[0] && 'place' === ($kinds[0] ?? '') && 1 === arbImageEnabled($pdo, $r['imageID'])
    && $g[41] === arbReadTree($root . '/img7_gen41')
);
$sweepUp();

// The third interrupted place is the last: placeTries at 3 fails the restore.
$g[42] = $mk('g42');
$archiveGen(42, $g[42], true);
$r = $request(42);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '42', (string)$r['restoreID']], arbExpectedJson($g[42]));
$resFile = $restoreDir . '/' . $r['restoreID'] . '.result.json';
$j = json_decode((string)file_get_contents($resFile), true);
$j['placeTries'] = 3;
file_put_contents($resFile, json_encode($j));
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'tries: a place the service cut off three times fails the restore, got ' . json_encode($row),
    'failed' === $row[0] && false !== strpos($row[2], 'interrupted too often') && 0 === arbImageEnabled($pdo, $r['imageID'])
    && !file_exists($root . '/img7_gen42') && 0 === arbManifestCount($pdo, $r['imageID'])
);
$sweepUp();

// A malformed placed list reads as none; a good one and a false one read as they are.
$sha = str_repeat('a', 64);
$cases = [
    'a good list' => [['d1.mbr' => ['size' => 5, 'sha256' => $sha]], true],
    'a bad path' => [['../x' => ['size' => 5, 'sha256' => $sha]], false],
    'a bad sha256' => [['d1.mbr' => ['size' => 5, 'sha256' => 'ABC']], false],
    'a negative size' => [['d1.mbr' => ['size' => -1, 'sha256' => $sha]], false],
    'a size that is not an int' => [['d1.mbr' => ['size' => '5', 'sha256' => $sha]], false],
    'a list that is not an array' => ['nope', false],
];
foreach ($cases as $name => $case) {
    file_put_contents($restoreDir . '/9300.result.json', json_encode(['ok' => true, 'placed' => $case[0]]));
    $res = ImageArchiveStore::readRestoreResult($root, $serverDir, 9300);
    $t->check(
        'result: ' . $name . ' reads as ' . ($case[1] ? 'the list' : 'null') . ', got ' . json_encode($res),
        true === $case[1] ? $case[0] === $res['placed'] : (null !== $res && null === $res['placed'])
    );
}
file_put_contents($restoreDir . '/9300.result.json', json_encode(['ok' => true, 'placed' => false, 'placeTries' => 2]));
$res = ImageArchiveStore::readRestoreResult($root, $serverDir, 9300);
$t->check('result: placed false reads as false, with placeTries', false === $res['placed'] && 2 === $res['placeTries']);
unlink($restoreDir . '/9300.result.json');
$exp = ['a.img' => ['size' => 5, 'sha256' => $sha], 'b/c.img' => ['size' => null, 'sha256' => $sha]];
$t->check(
    'placedMatches: equal lists match; a size, sha256, missing or extra path does not',
    ['a.img' => ['size' => 5, 'sha256' => $sha], 'b/c.img' => ['size' => 9, 'sha256' => $sha]] === ImageArchiveStore::placedMatches(['a.img' => ['size' => 5, 'sha256' => $sha], 'b/c.img' => ['size' => 9, 'sha256' => $sha]], $exp)
    && null === ImageArchiveStore::placedMatches(['a.img' => ['size' => 6, 'sha256' => $sha], 'b/c.img' => ['size' => 9, 'sha256' => $sha]], $exp)
    && null === ImageArchiveStore::placedMatches(['a.img' => ['size' => 5, 'sha256' => str_repeat('b', 64)], 'b/c.img' => ['size' => 9, 'sha256' => $sha]], $exp)
    && null === ImageArchiveStore::placedMatches(['a.img' => ['size' => 5, 'sha256' => $sha]], $exp)
    && null === ImageArchiveStore::placedMatches(['a.img' => ['size' => 5, 'sha256' => $sha], 'b/c.img' => ['size' => 9, 'sha256' => $sha], 'z' => ['size' => 1, 'sha256' => $sha]], $exp)
);

// A place whose parent is gone while it hashes writes no placed list.
$g[43] = $mk('g43');
$archiveGen(43, $g[43], true);
$r = $request(43);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '43', (string)$r['restoreID']], arbExpectedJson($g[43]));
rename($restoreDir . '/' . $r['restoreID'], $root . '/img7_gen43');
$store = new ImageArchiveStore($root, $serverDir);
$store->stopWithParent(2147483647);
$ok = $store->place($r['restoreID'], 'img7_gen43');
$res = ImageArchiveStore::readRestoreResult($root, $serverDir, $r['restoreID']);
$t->check(
    'orphan place: a place that resumes with its parent gone writes no placed list, got ' . json_encode($res),
    false === $ok && $store->errorCount() > 0 && true === $res['ok'] && null === $res['placed'] && 1 === $res['placeTries']
);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
$drive($r['restoreID']);
$t->check('orphan place: the next start finishes it', 'done' === (arbRestoreRow($pdo, $r['restoreID'])[0] ?? ''));
$sweepUp();

// A place child that can never write its result counts no try itself (the
// restore folder is not writable, so even the counter is not written). The
// service counts its starts: after PLACE_TRIES it fails the row, and the
// queued restore behind it starts.
$g[44] = $mk('g44');
$g[45] = $mk('g45');
$archiveGen(44, $g[44], true);
$archiveGen(45, $g[45], true);
$r = $request(44);
$r2 = $request(45);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '44', (string)$r['restoreID']], arbExpectedJson($g[44]));
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
chmod($restoreDir, 0555);
$kinds = [];
for ($i = 0; $i < ImageArchiveStore::PLACE_TRIES; $i++) {
    $job = arbCycle($svc);
    $kinds[] = null === $job ? '' : (string)$job['kind'];
}
chmod($restoreDir, 0755);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'stall: a place child that cannot write is started ' . ImageArchiveStore::PLACE_TRIES . ' times and the row is still placing, got ' . json_encode($kinds) . ' ' . json_encode($row),
    array_fill(0, ImageArchiveStore::PLACE_TRIES, 'place') === $kinds && 'placing' === $row[0]
);
$kinds = [];
for ($i = 0; $i < 3; $i++) {
    $job = arbCycle($svc);
    $kinds[] = null === $job ? '' : (string)$job['kind'];
}
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'stall: the next pass fails the row "interrupted too often" and starts no fourth place, got ' . json_encode($kinds) . ' ' . json_encode($row),
    'failed' === $row[0] && false !== strpos($row[2], 'interrupted too often') && !in_array('place', array_slice($kinds, 0, 1), true)
    && 0 === arbImageEnabled($pdo, $r['imageID'])
);
$drive($r2['restoreID']);
$t->check(
    'stall: the queued restore behind it ran and is done',
    'done' === (arbRestoreRow($pdo, $r2['restoreID'])[0] ?? '') && 1 === arbImageEnabled($pdo, $r2['imageID'])
);
$sweepUp();

// A place that cannot start at all (no setpriv for more passes than
// PLACE_TRIES) is not an interrupted place: once a child can start, it
// finishes.
$g[46] = $mk('g46');
$archiveGen(46, $g[46], true);
$r = $request(46);
arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '46', (string)$r['restoreID']], arbExpectedJson($g[46]));
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
$setprivWas = \FOGTestRebuild\Svc::$setpriv;
\FOGTestRebuild\Svc::$setpriv = null;
for ($i = 0; $i <= ImageArchiveStore::PLACE_TRIES; $i++) {
    arbCycle($svc);
}
\FOGTestRebuild\Svc::$setpriv = $setprivWas;
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'stall: passes that start no child count no try, and the place then finishes, got ' . json_encode($row),
    'done' === $row[0] && 1 === arbImageEnabled($pdo, $r['imageID'])
);
$sweepUp();

$archiveGen(14, $g[14], true);
$r = $request(14);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = ?")->execute([$r['restoreID']]);
arbCycle($svc);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('restart: a placing row with nothing at the new path is failed, got ' . json_encode($row), 'failed' === $row[0] && 0 === arbImageEnabled($pdo, $r['imageID']));
$sweepUp();

// A restore whose archive row is gone is failed by the next pass.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageDesc`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageCompress`, `imageFormat`, `imageEnabled`) VALUES (50, 'gone', 'gone', '', 1, 2, 3, 9, 4, 0)");
$pdo->exec("INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`, `irCreated`) VALUES (7, 99, 50, 'queued', '2030-01-01 10:00:00')");
$goneID = (int)$pdo->lastInsertId();
arbCycle($svc);
if ('1' === getenv('FOG_ARCHIVE_VIA_API')) {
    // A node's writer does not sweep orphans: the main server's own pass does.
    (new \FOG\Service\DbArchiveWrites())->failOrphans('The archived generation is gone');
}
$t->check('a queued restore of a generation with no archive row is failed', 'failed' === (arbRestoreRow($pdo, $goneID)[0] ?? ''));

if ('1' === getenv('FOG_ARCHIVE_VIA_API')) {
    // A refused baseline must not end the pass (#2974): the master refuses a
    // first manifest of an image that is not the node's, the node logs it and
    // carries on, and the archive tier of the same pass still runs.
    $baselines = 0;
    \FOGTestRebuild\Svc::$verifyHook = static function () use (&$baselines) {
        $writes = (\FOGTestRebuild\Svc::$writesFactory)([3]);
        $writes->manifests(3)->replace(99999, 1, ['a.img' => ['size' => 1, 'sha256' => str_repeat('a', 64)]]);
        $baselines++;
    };
    $postsBefore = count(\FOGTestRebuild\Svc::$posts);
    $archiveGen(25, $mk('g25'), true);
    \FOGTestRebuild\Svc::$verifyHook = null;
    $baselineOps = 0;
    foreach (array_slice(\FOGTestRebuild\Svc::$posts, $postsBefore) as $post) {
        foreach ((array)($post['ops'] ?? []) as $op) {
            $baselineOps += 'baseline' === ($op['op'] ?? '') ? 1 : 0;
        }
    }
    $t->check(
        'node mode: the baseline of a foreign image was sent and refused, got ' . $baselineOps . ' sent',
        $baselines > 0 && $baselineOps > 0
        && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = 99999')->fetchColumn()
    );
    $t->check(
        'node mode: with every baseline refused the archive pass still archives, got ' . var_export(arbGenState($pdo, 7, 25), true),
        'archived' === arbGenState($pdo, 7, 25)
    );
}

// ---------------------------------------------------------------------------
// 5. A new path that is a link, holds "..", or exists already is refused.
// ---------------------------------------------------------------------------
// Exists already: the restore rebuilds, the place refuses, nothing of the
// existing folder changes.
$g[15] = $mk('g15');
$archiveGen(15, $g[15], true);
mkdir($root . '/img7_gen15');
file_put_contents($root . '/img7_gen15/keep.txt', 'mine');
$r = $request(15);
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'path: a new path that exists is refused, the existing folder is untouched, the image stays disabled, got ' . json_encode($row),
    'failed' === $row[0] && ['keep.txt' => 'mine'] === arbReadTree($root . '/img7_gen15') && 0 === arbImageEnabled($pdo, $r['imageID'])
);
$sweepUp();
$t->check('path: nothing is left under restore/ after the refusal', [] === $leftOver());

// A symbolic link at the new path: refused, the target is not written to.
$g[16] = $mk('g16');
$archiveGen(16, $g[16], true);
mkdir($work . '/elsewhere');
file_put_contents($work . '/elsewhere/secret', 'not an image');
symlink($work . '/elsewhere', $root . '/img7_gen16');
$r = $request(16);
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'path: a new path that is a symbolic link is refused, the link and its target are untouched, got ' . json_encode($row),
    'failed' === $row[0] && is_link($root . '/img7_gen16') && ['secret' => 'not an image'] === arbReadTree($work . '/elsewhere')
        && 0 === arbImageEnabled($pdo, $r['imageID'])
);
$sweepUp();

// The place child directly, with a restore folder that is ok to place.
$g[17] = $mk('g17');
$archiveGen(17, $g[17], true);
$r = $request(17);
list($rc) = arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '17', (string)$r['restoreID']], arbExpectedJson($g[17]));
$t->check('path: the rebuild for the direct place cases is ok', 0 === $rc);
symlink($work . '/elsewhere', $root . '/linkdir');
foreach (['../escape', 'a/../escape', '/abs/escape', '.chunks/x', '.chunksX', 'a//b', './x', 'a/./b', "a\nb", 'linkdir/sub', ''] as $bad) {
    list($rc, $err) = arbRun($script, [$classFile, $root, 'archive-place', $serverDir, 'arbA', (string)$r['restoreID'], $bad]);
    $t->check(
        'archive-place refuses the path ' . json_encode($bad) . ': non-zero, the rebuilt folder stays, nothing was placed',
        0 !== $rc && is_dir($restoreDir . '/' . $r['restoreID']) && !file_exists($work . '/escape')
            && !file_exists($root . '/escape') && !file_exists($work . '/elsewhere/sub')
            && ['secret' => 'not an image'] === arbReadTree($work . '/elsewhere')
    );
}
// A new image path with ".." in the database: the parent refuses it.
$pdo->prepare("UPDATE `images` SET `imagePath` = '../img7_gen17' WHERE `imageID` = ?")->execute([$r['imageID']]);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'running' WHERE `irID` = ?")->execute([$r['restoreID']]);
arbCycle($svc);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'path: a new image path with .. is refused by the parent: failed, nothing placed outside the root, got ' . json_encode($row),
    'failed' === $row[0] && !file_exists($work . '/img7_gen17') && !file_exists($root . '/img7_gen17')
);
$sweepUp();

// ---------------------------------------------------------------------------
// 6. Retention and deletion skip a generation with a restore in progress.
// ---------------------------------------------------------------------------
$archives = new ImageArchiveManager();
$restores = new ImageRestoreManager();
foreach (['queued', 'running', 'placing'] as $i => $state) {
    $gen = 100 + $i;
    $pdo->prepare(
        'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPendingPath`, `iaBytes`, `iaCreated`)'
        . " VALUES (8, ?, 3, 'archived', '', 1, '2030-01-01 10:00:00')"
    )->execute([$gen]);
    $pdo->prepare(
        'INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`, `irCreated`)'
        . " VALUES (8, ?, 50, ?, '2030-01-01 10:00:00')"
    )->execute([$gen, $state]);
}
// Two newer generations with no restore, so the three are beyond the newest 2.
foreach ([110, 111] as $gen) {
    $pdo->prepare(
        'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPendingPath`, `iaBytes`, `iaCreated`)'
        . " VALUES (8, ?, 3, 'archived', '', 1, '2030-01-01 10:00:00')"
    )->execute([$gen]);
}
// The newest 2 of {100, 101, 102, 110, 111} are 110 and 111; the older ones
// are marked, except those with a restore queued, running or placing.
$marked = $archives->trim(8, 2);
$t->check(
    'retention: trim never marks a generation with a restore queued, running or placing (marked ' . $marked . ')',
    0 === $marked && 'archived' === arbGenState($pdo, 8, 100) && 'archived' === arbGenState($pdo, 8, 101)
        && 'archived' === arbGenState($pdo, 8, 102)
);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'done' WHERE `irSourceImageID` = 8")->execute();
$marked = $archives->trim(8, 2);
$t->check('retention: with the restores ended, trim marks the three older generations deleting', 3 === $marked && 'deleting' === arbGenState($pdo, 8, 100));
// The same generations, now deleting, with a restore in progress: kept.
foreach (['queued', 'running', 'placing'] as $i => $state) {
    $pdo->prepare('UPDATE `imageRestore` SET `irState` = ? WHERE `irSourceImageID` = 8 AND `irGeneration` = ?')
        ->execute([$state, 100 + $i]);
}
$keep = $archives->keepList([3]);
$t->check(
    'deletion: a deleting generation with a restore queued, running or placing stays in the keep list',
    in_array('8/100', $keep, true) && in_array('8/101', $keep, true) && in_array('8/102', $keep, true)
);
$pdo->prepare("UPDATE `imageRestore` SET `irState` = 'failed' WHERE `irSourceImageID` = 8")->execute();
$keep = $archives->keepList([3]);
$t->check(
    'deletion: once the restores end, the deleting generations leave the keep list (the next sweep removes them)',
    !in_array('8/100', $keep, true) && in_array('8/110', $keep, true)
);
$t->check('deletion: a delete request is refused while a restore is in progress', (function () use ($archives, $pdo) {
    $pdo->prepare("UPDATE `imageArchive` SET `iaState` = 'archived' WHERE `iaImageID` = 8 AND `iaGeneration` = 100")->execute();
    $pdo->prepare("UPDATE `imageRestore` SET `irState` = 'queued' WHERE `irSourceImageID` = 8 AND `irGeneration` = 100")->execute();
    return !$archives->markDeleting(8, 100);
})());

// A deleting generation whose restore is still queued: the pass ends the
// restore (not archived), and only then does the sweep remove the recipe.
$g[20] = $mk('g20');
$archiveGen(20, $g[20], true);
$r = $request(20);
$pdo->prepare("UPDATE `imageArchive` SET `iaState` = 'deleting' WHERE `iaImageID` = 7 AND `iaGeneration` = 20")->execute();
$t->check('deletion: the recipe of the deleting generation is there before the pass', is_dir($root . '/.chunks/fog-arbA/archive/7/20'));
$sweepUp();
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('deletion: the queued restore of the deleting generation ends failed (not archived), got ' . json_encode($row), 'failed' === $row[0]);
$t->check('deletion: after the restore ended, the generation is removed', !is_dir($root . '/.chunks/fog-arbA/archive/7/20') && null === arbGenState($pdo, 7, 20));

// ---------------------------------------------------------------------------
// 6b. A write error is cause `other`, not `file`.
// ---------------------------------------------------------------------------
$g[22] = $mk('g22');
$archiveGen(22, $g[22], true);
// The child runs under a file size limit of 100 blocks, with SIGXFSZ ignored,
// so the 400000 byte image file cannot be written: write() fails with EFBIG,
// as it does on a full disk. The small result file still fits.
$limited = proc_open(
    ['sh', '-c', 'ulimit -f 100; trap "" XFSZ; exec "$@"', 'sh', PHP_BINARY, $script, $classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '22', '9101'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $limitedPipes,
    sys_get_temp_dir(),
    ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C']
);
fwrite($limitedPipes[0], arbExpectedJson($g[22]));
fclose($limitedPipes[0]);
$limitedRc = proc_close($limited);
clearstatcache();
$result = ImageArchiveStore::readRestoreResult($root, $serverDir, 9101);
$t->check(
    'write error: a restore that cannot write is cause other, got ' . json_encode($result) . ' exit ' . $limitedRc,
    null !== $result && false === $result['ok'] && 'other' === $result['cause']
);
// A missing, extra or different file stays `file` (the negative cases above
// check 'file' for a tampered row, a missing recipe and an extra recipe).

// ---------------------------------------------------------------------------
// 6c. The sweep removes a crashed temp result file of an id it deletes.
// ---------------------------------------------------------------------------
@mkdir($restoreDir, 0755, true);
file_put_contents($restoreDir . '/9101.result.json.4242.tmp', 'crashed');
file_put_contents($restoreDir . '/9102.result.json.4243.tmp', 'crashed, nothing else of this id');
$t->check('temp result: the crashed temp files are there before the sweep', is_file($restoreDir . '/9101.result.json.4242.tmp') && is_file($restoreDir . '/9102.result.json.4243.tmp'));
$sweepUp();
$t->check(
    'temp result: the sweep removed both, the id with a result and the id with only a temp file, left ' . json_encode($leftOver()),
    !file_exists($restoreDir . '/9101.result.json.4242.tmp') && !file_exists($restoreDir . '/9102.result.json.4243.tmp') && [] === $leftOver()
);
// A live restore keeps its temp files: id 9103 is a queued row.
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageDesc`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageCompress`, `imageFormat`, `imageEnabled`) VALUES (5151, 'live', 'live', '', 1, 2, 3, 9, 4, 0)");
$pdo->exec("INSERT INTO `imageRestore` (`irID`, `irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`, `irCreated`) VALUES (9103, 7, 22, 5151, 'running', '2030-01-01 10:00:00')");
file_put_contents($restoreDir . '/9103.result.json.4244.tmp', 'a live restore');
// The child alone, not a pass: a pass would fail this running row (no result).
$keepLive = (new ImageArchiveManager())->keepList([3]);
list($rc) = arbRun($script, array_merge([$classFile, $root, 'archive-sweep', $serverDir, 'arbA', '--keep'], $keepLive, ['--delete-pending']));
$t->check('temp result: a sweep that is not told the id keeps the temp file of a live restore', 0 === $rc && is_file($restoreDir . '/9103.result.json.4244.tmp'));
$pdo->exec('DELETE FROM `imageRestore` WHERE `irID` = 9103');
$sweepUp();

// ---------------------------------------------------------------------------
// 6d. The next restore step runs when the child is reaped, not a pass later.
// ---------------------------------------------------------------------------
$g[23] = $mk('g23');
$archiveGen(23, $g[23], true);
$r = $request(23);
$svc->pass();
$first = null === $svc->chunkIndexProc ? null : ($svc->chunkIndexProc['job']['kind'] ?? null);
$kindsSeen = [(string)$first];
// What waitUntilDue() does on every look: reap, then the follow-up.
for ($i = 0; $i < 6000; $i++) {
    $svc->reapChunkIndex();
    $svc->follow();
    if (null !== $svc->chunkIndexProc) {
        $kindsSeen[] = (string)($svc->chunkIndexProc['job']['kind'] ?? '');
    }
    $row = arbRestoreRow($pdo, $r['restoreID']);
    if (null === $row || in_array($row[0], ['done', 'failed'], true)) {
        break;
    }
    if (null === $svc->chunkIndexProc && null === $svc->restoreFollow) {
        break;
    }
    usleep(5000);
}
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'cadence: one pass plus reaps takes a restore from queued to done, got ' . json_encode($row) . ' ' . json_encode(array_values(array_unique($kindsSeen))),
    'done' === $row[0] && 1 === arbImageEnabled($pdo, $r['imageID']) && $g[23] === arbReadTree($root . '/img7_gen23')
);
$t->check(
    'cadence: the look reaps and then follows up, before it waits',
    1 === preg_match('/\$this->reapChunkIndex\(\);\s*(?:\/\/[^\n]*\n\s*)*\$this->_restoreFollow\(\);\s*(?:\/\/[^\n]*\n\s*)*parent::waitUntilDue/', \FogTestHarness::liftMethod($verifySrc, 'waitUntilDue'))
);
$sweepUp();

// ---------------------------------------------------------------------------
// 6e. A child stops when its service worker is gone, in every mode.
// ---------------------------------------------------------------------------
/**
 * [state, parent id] of a process from /proc; null when it is gone.
 */
function arbProc(int $pid): ?array
{
    $stat = @file_get_contents('/proc/' . $pid . '/stat');
    if (false === $stat || false === ($close = strrpos($stat, ')'))) {
        return null;
    }
    $f = explode(' ', trim(substr($stat, $close + 1)));
    return 'Z' === $f[0] ? null : [$f[0], (int)$f[1]];
}

/**
 * Runs chunk-index.php under a parent (a shell) that this function kills
 * once the child shows $ready: the child is stopped, its parent is killed,
 * the payload is delivered, and the child is let go. The child's start
 * parent is then gone, so every mode must end by itself.
 *
 * @return array ['ready', 'reparented', 'gone', 'stderr']
 */
function arbOrphan(string $script, array $args, callable $ready, ?string $payload = null): array
{
    // Named signals: the numbers differ by CPU. pcntl defines them when it
    // is loaded; without it the fallback is the x86 and ARM numbers, which
    // are the CPUs FOG runs on.
    $sigStop = defined('SIGSTOP') ? SIGSTOP : 19;
    $sigCont = defined('SIGCONT') ? SIGCONT : 18;
    $sigKill = defined('SIGKILL') ? SIGKILL : 9;
    $base = sys_get_temp_dir() . '/arb-orphan-' . getmypid() . '-' . bin2hex(random_bytes(4));
    // The shell's standard input is a pipe this function holds the write end
    // of; the child gets it, so it sees no end of input until the write end
    // is closed. dash (Ubuntu's sh) sets a background job's input to
    // /dev/null before its own redirections, so "<&0" would copy /dev/null:
    // the pipe goes to fd 3 first, and the job reads that.
    $parent = proc_open(
        array_merge(['sh', '-c', 'exec 3<&0; "$@" <&3 3<&- 2>"$ERRF" & echo $! >"$PIDF"; wait', 'sh', PHP_BINARY, $script], $args),
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        sys_get_temp_dir(),
        ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C', 'ERRF' => $base . '.err', 'PIDF' => $base . '.pid']
    );
    $writer = $pipes[0];
    $parentPid = (int)proc_get_status($parent)['pid'];
    $childPid = 0;
    for ($i = 0; $i < 1000 && $childPid < 1; $i++) {
        $childPid = (int)@file_get_contents($base . '.pid');
        usleep(10000);
    }
    // A test that dies while the child is stopped and reparented would leave
    // it stopped forever: end it on the way out.
    // $state['done'] is set once the child is known gone or killed, so the hook never
    // kills a later process that was given the same pid.
    $state = new \ArrayObject(['done' => false]);
    if ($childPid > 0) {
        register_shutdown_function(static function () use ($childPid, $sigKill, $state) {
            if (!$state['done'] && null !== arbProc($childPid)) {
                posix_kill($childPid, $sigKill);
            }
        });
    }
    $isReady = false;
    for ($i = 0; $i < 6000 && $childPid > 0 && !$isReady; $i++) {
        $isReady = $ready($childPid);
        if (!$isReady) {
            usleep(5000);
        }
    }
    $out = ['ready' => $isReady, 'reparented' => false, 'gone' => false, 'stderr' => ''];
    if ($isReady) {
        posix_kill($childPid, $sigStop);
        posix_kill($parentPid, $sigKill);
        // proc_close() would close the write end too: wait for the end first.
        for ($i = 0; $i < 500 && proc_get_status($parent)['running']; $i++) {
            usleep(10000);
        }
        $now = arbProc($childPid);
        $out['reparented'] = null !== $now && $parentPid !== $now[1];
        fwrite($writer, (string)$payload);
        fclose($writer);
        proc_close($parent);
        posix_kill($childPid, $sigCont);
        for ($i = 0; $i < 6000 && !$out['gone']; $i++) {
            $out['gone'] = null === arbProc($childPid);
            if (!$out['gone']) {
                usleep(10000);
            }
        }
    } else {
        posix_kill($parentPid, $sigKill);
        proc_close($parent);
    }
    if (null !== arbProc($childPid) && $childPid > 0) {
        // Still there: say what it was doing, then end it.
        $out['state'] = json_encode(arbProc($childPid)) . ' ' . trim((string)@file_get_contents('/proc/' . $childPid . '/wchan'))
            . ' ' . (string)@readlink('/proc/' . $childPid . '/fd/0');
        posix_kill($childPid, $sigKill);
    }
    $state['done'] = true;
    $out['stderr'] = (string)@file_get_contents($base . '.err');
    foreach (['.pid', '.err'] as $ext) {
        @unlink($base . $ext);
    }
    return $out;
}

$storeCount = function () use ($root) {
    return count((array)glob($root . '/.chunks/fog-arbA/store/*/*/*'));
};

// Ingest: stopped while it chunks its first file.
$bigFiles = [
    'd1.mbr' => arbSeeded('arb-orphan-mbr-', 512),
    'd1p1.img' => arbSeeded('arb-orphan-p1-', 12000000),
    'd1p2.img' => arbSeeded('arb-orphan-p2-', 12000000),
];
arbPutFiles($root . '/.chunks/fog-arbA/pending/img7.gen30', $bigFiles);
$baseline = $storeCount();
$o = arbOrphan(
    $script,
    [$classFile, $root, 'archive-ingest', $serverDir, 'arbA', '.chunks/fog-arbA/pending/img7.gen30', '7', '30'],
    function ($pid) use ($storeCount, $baseline) {
        return $storeCount() > $baseline;
    }
);
clearstatcache();
$t->check('orphan ingest: the child was running its work, and its parent is gone', $o['ready'] && $o['reparented']);
$t->check('orphan ingest: the child ended by itself, got ' . json_encode($o), $o['gone'] && false !== strpos($o['stderr'], 'the service is gone'));
$t->check(
    'orphan ingest: no .done and no partial recipe folder, and the pending folder is whole',
    !file_exists($root . '/.chunks/fog-arbA/archive/7/30/.done')
        && !is_dir($root . '/.chunks/fog-arbA/archive/7/30')
        && $bigFiles === arbReadTree($root . '/.chunks/fog-arbA/pending/img7.gen30')
);
list($rc) = arbRun($script, [$classFile, $root, 'archive-ingest', $serverDir, 'arbA', '.chunks/fog-arbA/pending/img7.gen30', '7', '30']);
$t->check('orphan ingest: the next ingest of the same folder completes', 0 === $rc && is_file($root . '/.chunks/fog-arbA/archive/7/30/.done'));

// Sweep: stopped while it deletes the unneeded chunks of the store.
$junk = $root . '/.chunks/fog-arbA/store/ab/cd';
mkdir($junk, 0755, true);
for ($i = 0; $i < 20000; $i++) {
    touch(sprintf('%s/abcd%060x', $junk, $i));
}
$junkCount = function () use ($junk) {
    return count((array)scandir($junk)) - 2;
};
$keepAll = (new ImageArchiveManager())->keepList([3]);
$o = arbOrphan(
    $script,
    array_merge([$classFile, $root, 'archive-sweep', $serverDir, 'arbA', '--keep'], $keepAll, ['--delete-pending']),
    function ($pid) use ($junkCount) {
        return $junkCount() < 20000;
    }
);
clearstatcache();
$left = is_dir($junk) ? $junkCount() : 0;
$t->check('orphan sweep: the child was deleting, and its parent is gone', $o['ready'] && $o['reparented']);
$t->check('orphan sweep: the child ended by itself, got ' . json_encode($o), $o['gone'] && false !== strpos($o['stderr'], 'the service is gone'));
$t->check('orphan sweep: it stopped part way, with ' . $left . ' of 20000 left', $left > 0 && $left < 20000);
list($rc) = arbRun($script, array_merge([$classFile, $root, 'archive-sweep', $serverDir, 'arbA', '--keep'], $keepAll, ['--delete-pending']));
$t->check('orphan sweep: the next sweep finishes the job', 0 === $rc && !is_dir($junk));

// Restore: stopped before its first file; no result, no temp folder.
$g[24] = $mk('g24');
$archiveGen(24, $g[24], true);
$o = arbOrphan(
    $script,
    [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '24', '9110'],
    function ($pid) {
        static $sleeping = 0;
        $p = arbProc($pid);
        $cmd = (string)@file_get_contents('/proc/' . $pid . '/cmdline');
        // The child is PHP itself (not the shell that opens its input) and
        // sleeps: it waits for the list on its standard input.
        if (null !== $p && 'S' === $p[0] && false !== strpos($cmd, 'archive-restore') && 0 === strpos(basename((string)@readlink('/proc/' . $pid . '/exe')), 'php')) {
            $sleeping++;
        } else {
            $sleeping = 0;
        }
        usleep(20000);
        return $sleeping >= 5;
    },
    arbExpectedJson($g[24])
);
clearstatcache();
$t->check('orphan restore: the child was waiting for its list, and its parent is gone', $o['ready'] && $o['reparented']);
$t->check('orphan restore: the child ended by itself, got ' . json_encode($o), $o['gone'] && false !== strpos($o['stderr'], 'the service is gone'));
$t->check(
    'orphan restore: no result file and no temp folder',
    null === ImageArchiveStore::readRestoreResult($root, $serverDir, 9110) && [] === array_values(array_filter($leftOver(), function ($n) {
        return 0 === strpos((string)$n, '9110');
    }))
);
list($rc) = arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '24', '9110'], arbExpectedJson($g[24]));
$t->check('orphan restore: the next restore of the generation completes', 0 === $rc && true === (ImageArchiveStore::readRestoreResult($root, $serverDir, 9110)['ok'] ?? false));

// Place and the chunk index stop with the parent too. The same objects, with
// a parent id that no process has, so the parent is gone from the first check.
$store = new ImageArchiveStore($root, $serverDir);
$store->stopWithParent(2147483647);
$placed = $store->place(9110, 'img7_gen24x');
$t->check(
    'orphan place: place() with the parent gone leaves the rebuilt folder where it is',
    false === $placed && $store->errorCount() > 0 && !file_exists($root . '/img7_gen24x') && is_dir($restoreDir . '/9110')
);
$sweepUp();

mkdir($root . '/imgidx');
file_put_contents($root . '/imgidx/d1p1.img', arbSeeded('arb-idx-', 3000000));
$chunker = new ImageChunker($root, function ($line) {
});
$chunker->stopWithParent(2147483647);
$t->check(
    'orphan index: indexFile() with the parent gone writes no index',
    null === $chunker->indexFile('imgidx', 'd1p1.img') && $chunker->errorCount() > 0 && !is_file($root . '/.chunks/index/imgidx/d1p1.img.idx')
);
$made = (new ImageChunker($root, function ($line) {
}))->indexFile('imgidx', 'd1p1.img');
$t->check('orphan index: the same call with a live parent writes the index', is_array($made) && is_file($root . '/.chunks/index/imgidx/d1p1.img.idx'));
unlink($root . '/imgidx/d1p1.img');
$t->check('orphan index: sweep() with the parent gone deletes no index', 0 === $chunker->sweep() && is_file($root . '/.chunks/index/imgidx/d1p1.img.idx'));
$t->check('orphan index: the same sweep with a live parent deletes the stale index', 1 === (new ImageChunker($root, function ($line) {
}))->sweep());
@rmdir($root . '/imgidx');

// ---------------------------------------------------------------------------
// 6f. Restores of generations that are in a storage pool (#3128).
// ---------------------------------------------------------------------------
$poolUuid = findmntStub($stubs);
$addPool = static function (int $id, string $dir) use ($pdo, $poolUuid): void {
    $pdo->prepare(
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`, `snpFilesystemUUID`)'
        . ' VALUES (?, 3, ?, ?, 1, ?)'
    )->execute([$id, $dir, $dir, $poolUuid]);
};
$pools = [201 => $work . '/pool-a', 202 => $work . '/pool-b'];
foreach ($pools as $id => $dir) {
    mkdir($dir);
    touch($dir . '/.mntcheck');
    $addPool($id, $dir);
}
// The real child archives here, and the row is archived from the start.
// tests/image-archive-pools-db.test.php has the ingest of the pass.
$poolGen = function (int $poolID, int $gen) use (&$g, $mk, $pools, $pdo, $script, $classFile, $serverDir): void {
    $g[$gen] = $mk('g' . $gen);
    $pending = '.chunks/fog-arbA/pending/img7.gen' . $gen;
    arbPutFiles($pools[$poolID] . '/' . $pending, $g[$gen]);
    arbRun($script, [$classFile, $pools[$poolID], 'archive-ingest', $serverDir, 'arbA', $pending, '7', (string)$gen]);
    $id = arbAddRow($pdo, 7, $gen, 3, 'archived', '');
    $pdo->exec("UPDATE `imageArchive` SET `iaPathID` = $poolID WHERE `iaID` = $id");
    $ins = $pdo->prepare(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . " VALUES (7, ?, ?, ?, ?, '2030-01-01 10:00:00')"
    );
    foreach ($g[$gen] as $rel => $data) {
        $ins->execute([$gen, (string)$rel, strlen($data), hash('sha256', $data)]);
    }
};
$placement = static function (int $imageID) use ($pdo): ?int {
    $id = $pdo->query("SELECT `ionPathID` FROM `imageOnNode` WHERE `ionImageID` = $imageID AND `ionNodeID` = 3")->fetchColumn();
    return false === $id ? null : (int)$id;
};
/**
 * Drives a restore; returns the placement of the new image while the restore
 * is `placing`: a pool ID, null for no row, false when it was never seen.
 */
$drivePlacing = function (array $r) use ($drive, $placement, $pdo) {
    $seen = false;
    $drive($r['restoreID'], 8, static function () use (&$seen, $r, $placement, $pdo) {
        if (false === $seen && 'placing' === (arbRestoreRow($pdo, $r['restoreID'])[0] ?? '')) {
            $seen = $placement($r['imageID']);
        }
    });
    return $seen;
};
$waits = static function (string $dir): array {
    return array_values(array_filter(\FOGTestRebuild\Svc::$log, static function ($l) use ($dir) {
        return false !== strpos((string)$l, 'Restores from the pool ' . $dir);
    }));
};

$poolGen(201, 40);
list($rc) = arbRun($script, [$classFile, $pools[201], 'archive-sweep', $serverDir, 'arbA', '--keep', '7/40', '--delete-pending']);
$t->check('pool: the real child archives and sweeps in the pool', 0 === $rc && is_file($pools[201] . '/.chunks/fog-arbA/stats.json'));
$r = $request(40);
$seen = $drivePlacing($r);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('pool: a restore runs from queued to done, got ' . json_encode($row),
    ['done', 'manifest', ''] === array_slice($row, 0, 3) && 1 === arbImageEnabled($pdo, $r['imageID']));
$t->check('pool: the files are in the recorded pool only',
    $g[40] === arbReadTree($pools[201] . '/img7_gen40') && !file_exists($root . '/img7_gen40'));
$t->check('pool: the new image has its pool before the restore is done, got ' . json_encode($seen), 201 === $seen);
$t->check('pool: the statistics of the pool are its own row',
    1 === (int)$pdo->query('SELECT COUNT(*) FROM `imageArchiveStats` WHERE `iasNodeID` = 3 AND `iasStoreID` = 201')->fetchColumn());

// A pool that is off or not there: the restore waits, and says so once.
$poolGen(201, 51);
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 201');
$r = $request(51);
$drive($r['restoreID'], 3);
$t->check('pool: with a disabled pool the restore waits and the log says why once, got ' . json_encode($waits($pools[201])),
    'queued' === arbRestoreRow($pdo, $r['restoreID'])[0] && 1 === count($waits($pools[201])));
$pdo->exec("UPDATE `storageNodePaths` SET `snpEnabled` = 1, `snpFilesystemUUID` = 'abcd-9999' WHERE `snpID` = 201");
$drive($r['restoreID'], 3);
$t->check('pool: another reason (another filesystem) is logged once too, got ' . json_encode($waits($pools[201])),
    'queued' === arbRestoreRow($pdo, $r['restoreID'])[0] && 2 === count($waits($pools[201])));
$pdo->exec("UPDATE `storageNodePaths` SET `snpFilesystemUUID` = '$poolUuid' WHERE `snpID` = 201");
$drive($r['restoreID']);
$t->check('pool: the restore that waited runs to its end when the pool is back',
    'done' === arbRestoreRow($pdo, $r['restoreID'])[0] && $g[51] === arbReadTree($pools[201] . '/img7_gen51'));

// The pool goes away between the look of the pass and the last write.
$poolGen(201, 48);
$r = $request(48);
$drive($r['restoreID'], 2);
$states = [arbRestoreRow($pdo, $r['restoreID'])[0]];
$settle = new \ReflectionMethod($svc, '_restoreSettle');
if (PHP_VERSION_ID < 80100) {
    $settle->setAccessible(true);
}
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 201');
$settle->invoke($svc, $pools[201], $serverDir, [3], 201);
$states[] = arbRestoreRow($pdo, $r['restoreID'])[0];
$t->check('pool: a pool that is disabled at the last write leaves the restore as it is',
    ['placing', 'placing'] === $states && 0 === arbImageEnabled($pdo, $r['imageID']));
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 1 WHERE `snpID` = 201');
$drive($r['restoreID']);
$t->check('pool: and it ends when the pool is back', 'done' === arbRestoreRow($pdo, $r['restoreID'])[0]);

// The database ends the last write to break a deadlock (1213).
$poolGen(201, 57);
$r = $request(57);
$drive($r['restoreID'], 2);
$pdo->exec(
    "CREATE TRIGGER `arb_deadlock` BEFORE UPDATE ON `images` FOR EACH ROW BEGIN IF NEW.`imageID` = {$r['imageID']}"
    . " THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'arb deadlock'; END IF; END"
);
$states = [arbRestoreRow($pdo, $r['restoreID'])[0]];
$drive($r['restoreID'], 1);
$states[] = arbRestoreRow($pdo, $r['restoreID'])[0];
$states[] = arbImageEnabled($pdo, $r['imageID']);
$pdo->exec('DROP TRIGGER `arb_deadlock`');
$drive($r['restoreID'], 1);
$states[] = arbRestoreRow($pdo, $r['restoreID'])[0];
$states[] = arbImageEnabled($pdo, $r['imageID']);
$t->check('pool: a deadlock at the last write leaves the restore as it is, and the next pass ends it, got ' . json_encode($states),
    ['placing', 'placing', 0, 'done', 1] === $states
        && 1 === preg_match('/wait: (.*arb deadlock|refused)$/', (string)(array_slice($waits($pools[201]), -1)[0] ?? '')));
// The same fault still ends a restore from the node's own folder.
$g[58] = $mk('g58');
$archiveGen(58, $g[58], true);
$r = $request(58);
$drive($r['restoreID'], 2);
$pdo->exec(
    "CREATE TRIGGER `arb_deadlock` BEFORE UPDATE ON `images` FOR EACH ROW BEGIN IF NEW.`imageID` = {$r['imageID']}"
    . " THEN SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'arb deadlock'; END IF; END"
);
$drive($r['restoreID'], 1);
$pdo->exec('DROP TRIGGER `arb_deadlock`');
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check("own folder: a deadlock at the last write ends the restore, as before, got " . json_encode($row),
    ['failed', 'The database refused the result'] === [$row[0], $row[2]]);

// A reason that does not go away ends the restore, with the reason.
$other = 'The restored image has a different storage placement';
$poolGen(201, 52);
$r = $request(52);
$pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ({$r['imageID']}, 3, 202)");
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('pool: another placement of the new image ends the restore before a file is placed, got ' . json_encode($row),
    ['failed', $other] === [$row[0], $row[2]] && 202 === $placement($r['imageID'])
        && !file_exists($pools[201] . '/img7_gen52') && 0 === arbImageEnabled($pdo, $r['imageID']));
$poolGen(201, 53);
$r = $request(53);
$drive($r['restoreID'], 2);
$pdo->exec("REPLACE INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES ({$r['imageID']}, 3, 202)");
$drive($r['restoreID'], 3);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('pool: a final refusal of the last write ends the restore with its reason, got ' . json_encode($row),
    ['failed', $other] === [$row[0], $row[2]] && 0 === arbImageEnabled($pdo, $r['imageID']));

// A database fault in one pool: the other pool and the own folder go on.
$poolGen(201, 54);
$poolGen(202, 55);
$bad = $request(54);
$r = $request(55);
$pdo->exec(
    "CREATE TRIGGER `arb_fault` BEFORE UPDATE ON `imageRestore` FOR EACH ROW BEGIN IF NEW.`irID` = {$bad['restoreID']}"
    . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'arb fault'; END IF; END"
);
$g[56] = $mk('g56');
$escaped = '';
try {
    $drive($r['restoreID']);
    $archiveGen(56, $g[56], true);
} catch (\Throwable $e) {
    $escaped = $e->getMessage();
}
$pdo->exec('DROP TRIGGER `arb_fault`');
$t->check("pool: a pool that fails stops neither another pool nor the node's own folder, got " . json_encode($escaped),
    '' === $escaped && 'done' === arbRestoreRow($pdo, $r['restoreID'])[0] && 'archived' === arbGenState($pdo, 7, 56)
        && 'queued' === arbRestoreRow($pdo, $bad['restoreID'])[0]);
if ('1' !== getenv('FOG_ARCHIVE_VIA_API')) {
    $t->check('pool: the log names the node, the pool path and the reason of the fault', 1 === count(array_filter(
        $waits($pools[201]),
        static function ($l) {
            return false !== strpos((string)$l, 'node ID 3') && false !== strpos((string)$l, 'arb fault');
        }
    )));
}
$drive($bad['restoreID']);

// A generation in the node's own folder, while the default pool is another.
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = 1 WHERE `snpID` = 202');
$r = $request(56);
$seen = $drivePlacing($r);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check('own folder: with no pool record of it the restore ends before a file is placed, got ' . json_encode($row),
    false === $seen && 'failed' === $row[0] && 0 === strpos($row[2], 'No storage pool has the path')
        && null === $placement($r['imageID']) && !file_exists($root . '/img7_gen56')
        && 0 === arbImageEnabled($pdo, $r['imageID']));
$addPool(203, $root);
$g[47] = $mk('g47');
$archiveGen(47, $g[47], true);
$r = $request(47);
$seen = $drivePlacing($r);
$t->check('own folder: the image gets the pool record of that folder before a file is placed, got ' . json_encode($seen),
    203 === $seen && 'done' === arbRestoreRow($pdo, $r['restoreID'])[0] && $g[47] === arbReadTree($root . '/img7_gen47'));
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = NULL WHERE `snpID` = 202');

// The recorded pool is the node's own folder.
$g[49] = $mk('g49');
$archiveGen(49, $g[49], true);
$pdo->exec('UPDATE `imageArchive` SET `iaPathID` = 203 WHERE `iaImageID` = 7 AND `iaGeneration` = 49');
$r = $request(49);
$seen = $drivePlacing($r);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check("pool of the node's own folder: its restore runs to its end, got " . json_encode($row),
    203 === $seen && 'done' === $row[0] && $g[49] === arbReadTree($root . '/img7_gen49'));
$t->check("pool of the node's own folder: the folder has one statistics row", ['0'] === array_map('strval', $pdo->query(
    'SELECT `iasStoreID` FROM `imageArchiveStats` WHERE `iasNodeID` = 3 AND `iasStoreID` IN (0, 203)'
)->fetchAll(\PDO::FETCH_COLUMN)));
$sweepUp();

// ---------------------------------------------------------------------------
// 7. A folder another machine owns gets no restore work.
// ---------------------------------------------------------------------------
$g[21] = $mk('g21');
$archiveGen(21, $g[21], true);
$r = $request(21);
file_put_contents($root . '/.chunks/fog-arbA/owner', ImageArchiveStore::ownerLine('arbA', 'another-machine', 'other-host') . "\n");
$before = arbRestoreRow($pdo, $r['restoreID']);
$jobs = [];
for ($i = 0; $i < 3; $i++) {
    $jobs[] = arbCycle($svc);
}
$t->check(
    'claim: a folder another machine owns gets no restore child and no row change',
    [null, null, null] === $jobs && $before === arbRestoreRow($pdo, $r['restoreID'])
);
// The follow-up after a reap checks the claim as the pass does: a folder
// claimed since the pass gets no settle and no child from there either.
$svc->restoreFollow = ['ftppath' => $root, 'serverDir' => $serverDir];
$svc->follow();
$t->check(
    'claim: the follow-up after a reap starts no child and changes no row on a folder another machine owns',
    null === $svc->chunkIndexProc && $before === arbRestoreRow($pdo, $r['restoreID'])
);
// A child whose worker died before the child first read its parent: the
// service names its pid in FOG_CHUNK_PARENT, and another parent stops it.
$named = static function (string $pid) use ($script, $classFile, $root) {
    $p = proc_open(
        [PHP_BINARY, $script, $classFile, $root, 'sweep'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        ['PATH' => '/usr/bin:/bin', 'FOG_CHUNK_PARENT' => $pid]
    );
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($p), (string)$err];
};
list($rc, $err) = $named((string)getmypid());
$t->check('parent: a child started by the pid it was told runs, got ' . $rc . ' ' . trim($err), 0 === $rc);
list($rc, $err) = $named('1');
$t->check(
    'parent: a child whose named parent is not its parent stops at once, got ' . $rc . ' ' . trim($err),
    0 !== $rc && false !== strpos($err, 'the service is gone')
);
list($rc, $err) = arbRun($script, [$classFile, $root, 'archive-restore', $serverDir, 'arbA', '7', '21', (string)$r['restoreID']], arbExpectedJson($g[21]));
$t->check('claim: the restore child itself refuses a folder another machine owns', 0 !== $rc && !is_dir($restoreDir . '/' . $r['restoreID']));
// The same folder, claimed by this machine on storage without hard links
// (#3494): the restore that waited runs to its end, byte for byte.
unlink($root . '/.chunks/fog-arbA/owner');
$claimed = (new class ($root, $serverDir) extends ImageArchiveStore {
    protected function linkFile(string $from, string $to): bool
    {
        return false;
    }
})->claim('arbA', ImageArchiveStore::localMachineId(), 'this-host');
$drive($r['restoreID']);
$row = arbRestoreRow($pdo, $r['restoreID']);
$t->check(
    'claim: a folder claimed without hard links restores a generation whole, got ' . json_encode($row),
    $claimed && 'done' === $row[0] && $g[21] === arbReadTree($root . '/img7_gen21')
);
if ('1' === getenv('FOG_ARCHIVE_VIA_API')) {
    // The writes really went over the signed report, not the database.
    $opsSent = [];
    foreach (\FOGTestRebuild\Svc::$posts as $post) {
        foreach ((array)($post['ops'] ?? []) as $op) {
            $opsSent[$op['op'] ?? ''] = true;
        }
    }
    $t->check(
        'node mode: archived, restoreMove and finishPlace were sent as signed operations, got ' . implode(',', array_keys($opsSent)),
        isset($opsSent['archived'], $opsSent['restoreMove'], $opsSent['finishPlace'])
    );
}

$t->finish();
