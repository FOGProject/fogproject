<?php
/**
 * replicateItems() keeps a target-only file when $deleteTargetOnlyFiles is false.
 *
 * A sync path with deleteOnTarget unset must never delete a file that exists
 * only on the target (#2322). The rule is one `continue` in the file loop of
 * FOGService::replicateItems(). A same-named file must still be compared and
 * replaced, and with the flag true (images, snapins) the target-only file is
 * still deleted.
 *
 * This runs the REAL replicateItems(), globrecursive(), getFilesize(),
 * FOGFTP::listrecursive() and the helpers they call, lifted out of the
 * shipped files. Only the outside world is stubbed: the FTP connection (its
 * rawlist() answers in the real `ls -l` format that listrecursive() parses),
 * the HTTP size and hash probes (reported unavailable), the route lookups,
 * and the lftp process launch. The source files are real files on disk.
 *
 * Usage: php tests/replicate-items-keep-target-only.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__) . '/packages/web/src';

if (!function_exists('_')) {
    function _($s)
    {
        return $s;
    }
}

$service = $root . '/Service/FOGService.php';
$base = $root . '/Base/FOGBase.php';
$ftp = $root . '/Net/FOGFTP.php';

$svcBody = FogTestHarness::liftMethod($service, 'replicateItems')
    . FogTestHarness::liftMethod($service, 'mayChangeTarget')
    . FogTestHarness::liftMethod($service, 'globrecursive')
    . FogTestHarness::liftMethod($service, 'syncLocalFiles')
    . FogTestHarness::liftMethod($service, '_lftpQuote')
    . FogTestHarness::liftMethod($service, '_transferLogName')
    . FogTestHarness::liftMethod($service, 'runAsRefusal')
    . FogTestHarness::liftMethod($service, '_runAsEnv')
    . FogTestHarness::liftMethod($base, 'storageNodeItem')
    . FogTestHarness::liftMethod($base, 'noteUnusableNode')
    . ' private static $_unusableNodes = [];'
    . FogTestHarness::liftMethod($base, 'fastmerge')
    . FogTestHarness::liftMethod($base, 'getFilesize')
    . FogTestHarness::liftMethod($base, 'getHash')
    . FogTestHarness::liftMethod($base, 'urlHost')
    . FogTestHarness::liftMethod($base, 'byteconvert');
$ftpBody = str_replace(
    'FOGCore::',
    'Svc::',
    FogTestHarness::liftMethod($ftp, 'listrecursive') . FogTestHarness::liftMethod($ftp, '_listFrom')
    . FogTestHarness::liftMethod($ftp, '_readFolder') . FogTestHarness::liftMethod($ftp, '_listName')
    . FogTestHarness::liftMethod($ftp, '_listParts')
);

// replicateItems() compares whole-file hashes through FileHashCache (#2429).
require_once __DIR__ . '/lib/file-hash-fakes.php';
FileHashFakes::install();
require_once $root . '/Service/FileHashCache.php';
require_once $root . '/Util/SyncPathRules.php';
require_once $root . '/Util/ImageChunker.php';
// Only for StoreId::FILE.
eval('namespace FOG\Base; abstract class FOGBase {}');
require_once $root . '/Util/StoreId.php';

$harness = "namespace FOGTest;\n"
    . "use FOG\\Service\\FileHashCache;\n"
    . "use FOG\\Util\\SyncPathRules;\n"
    . "class SyncPath { const EXCLUDED_REGEX = '.srvprivate'; }\n"
    // The nodes have two stores (#4248): one store is tested in
    // tests/replicate-items-same-store-db.test.php.
    . "class StoreProof { public static function isSame() { return false; } }\n"
    . "class Route {\n"
    . "    public static \$nodes = [];\n"
    . "    public static function getList(\$c, \$f) { return array_values(self::\$nodes); }\n"
    . "    public static function getItem(\$c, \$id) { return self::\$nodes[\$id] ?? null; }\n"
    . "}\n"
    . "class StorageNode {\n"
    . "    public static function resolveFtpPort(\$p) { return \$p ?: 21; }\n"
    . "    public static function plainPath(\$p) { return \$p; }\n"
    . "}\n"
    // No image is inside another one here (#3549): that is tested in
    // tests/replicate-items-nested-images.test.php.
    . "class Image {\n"
    . "    public static function foldersInside(\$f, \$i) { return []; }\n"
    . "    public static function insideFolder(\$f, \$n) { return null; }\n"
    // None is in Recently Deleted (#3834): that is tested in
    // tests/node-copy-keeps-deleted-items-db.test.php.
    . "    public static function copyRefusal(\$node, \$root, \$path, \$id, \$left, &\$needs) { return null; }\n"
    . "    public static function isReplicationSource(\$group, \$id) { return true; }\n"
    . "    public static function keptPattern(\$withID = false) { return '\\\\.movetmp'; }\n"
    . "}\n"
    . "class ImageVerificationManager {\n"
    . "    public function isRefused(\$i, \$n) { return false; }\n"
    . "    public function clearRefused(\$i, \$n) { return 0; }\n"
    . "}\n"
    . "class UrlRequests {\n"
    // Nothing answers HTTP, so sizes come from the FTP listing.
    . "    public function isAvailable() { return []; }\n"
    . "    public function process() { return []; }\n"
    . "}\n"
    . "class Item {\n"
    . "    public function get(\$f) {\n"
    . "        return ['name' => 'img', 'path' => 'img', 'storagegroups' => [1, 2]][\$f] ?? '';\n"
    . "    }\n"
    . "}\n"
    // The FTP connection. rawlist() is the one stubbed call under the real
    // listrecursive(); its lines are in the format that regex parses.
    . "class Ftp {\n"
    . "    public \$username; public \$password; public \$host;\n"
    . "    public \$remote = [];\n"
    . "    public \$deleted = [];\n"
    . "    public function connect() { return true; }\n"
    . "    public function realDir(\$path) { return rtrim(\$path, '/'); }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function delete(\$p) { \$this->deleted[] = \$p; }\n"
    . "    public function size(\$p) { return \$this->remote[basename(\$p)] ?? null; }\n"
    . "    public function rawlist(\$path) {\n"
    . "        \$lines = [];\n"
    . "        foreach (\$this->remote as \$name => \$size) {\n"
    . "            \$lines[] = sprintf('-rw-r--r--   1 ftp      ftp      %d Jan 01 00:00 %s', \$size, \$name);\n"
    . "        }\n"
    . "        return \$lines;\n"
    . "    }\n"
    . $ftpBody . "\n"
    . "}\n"
    . "class Svc {\n"
    . "    public static \$FOGFTP;\n"
    . "    public static \$FOGURLRequests;\n"
    . "    public static \$out = [];\n"
    // A main server: replicateItems() reads the node row for the login (#2998).
    . "    public static function onStorageNodeInstall() { return false; }\n"
    . "    public \$procRef = [];\n"
    . "    protected \$binNeeds = [];\n"
    . "    public \$replicaPlacements = [];\n"
    . "    public function copySpaceRefusal(\$image, int \$nodeID): ?array { return null; }\n"
    . "    public function imageReplicaPlacement(\$image, \$node, \$local) {\n"
    . "        return ['path' => \$node->ftppath, 'ftppath' => \$node->ftppath, 'managed' => false];\n"
    . "    }\n"
    . "    public \$started = [];\n"
    . "    public static function outall(\$s) { self::\$out[] = \$s; }\n"
    . "    public static function shortName(\$o) { return 'Image'; }\n"
    // Seam for the run-as account and setpriv (#2366); the argv is not read here.
    . "    protected static function _runAsAccount() { return ['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct']; }\n"
    . "    protected static function _setprivPath() { return '/usr/bin/setpriv'; }\n"
    // The storage account reads every file here (#3475).
    . "    protected static function _unreadableByAccount(\$p, array \$r, \$s) { return []; }\n"
    // The due mark of a recopied image (#2429) is tested in
    // tests/replicator-item-hash-keys.test.php.
    . "    protected static function _markImageDue(\$t, \$o, \$n) { }\n"
    // The Failed-source guard (#2429) is tested in
    // tests/replicator-failed-source.test.php.
    . "    protected static function _sourceFailed(\$t, \$o, \$n) { return false; }\n"
    // The IMAGEVERIFYREPAIR guards (#2429) are tested in
    // tests/replicator-repair.test.php.
    . "    protected static function _repairEnabled(\$t) { return false; }\n"
    // The audit rows (#2429) are tested in tests/replicator-repair.test.php.
    . "    protected static function _auditForget(\$p) { }\n"
    . "    public function _transferRunning(\$t, \$n, \$i) { return null; }\n"
    // How a copy ended (#4439) is tested in tests/replicator-repair.test.php.
    . "    protected static \$imageCopies = [];\n"
    . "    public function killTasking(\$i, \$t, \$n) { }\n"
    . "    public function startTasking(\$cmd, \$log, \$i, \$t, \$n, \$runAs = null, \$stdin = null) {\n"
    . "        \$this->started[] = \$cmd;\n"
    . "        \$this->procRef[\$t][\$n][\$i] = 'stub';\n"
    . "    }\n"
    . "    public static \$log = 'x.log';\n"
    . $svcBody . "\n"
    . "}\n";

eval($harness);

// Two source files of a few bytes each, so the system temp directory is
// fine, and it exists on every machine the suite runs on (CI included).
$work = sys_get_temp_dir() . '/fog-rik-' . getmypid();
$srcDir = $work . '/img';
if (!is_dir($srcDir) && !mkdir($srcDir, 0777, true)) {
    fwrite(STDERR, "cannot create $srcDir\n");
    exit(1);
}
file_put_contents($srcDir . '/a.txt', 'hello');
register_shutdown_function(function () use ($work) {
    @unlink($work . '/img/a.txt');
    @rmdir($work . '/img');
    @rmdir($work);
});

/**
 * Runs the real method for one flag value.
 *
 * @param bool $deleteTargetOnly The flag under test.
 *
 * @return array [deleted remote paths, started lftp commands, log lines]
 */
function run($deleteTargetOnly)
{
    global $work;
    $mk = function ($id, $master) use ($work) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $work
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true), 2 => $mk(2, false)];
    $ftp = new \FOGTest\Ftp();
    // a.txt differs in size from the source (5 bytes); extra.txt is
    // target-only.
    $ftp->remote = ['a.txt' => 99, 'extra.txt' => 7];
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = new \FOGTest\Svc();
    $svc->replicateItems(1, 1, new \FOGTest\Item(), false, $deleteTargetOnly);
    return [$ftp->deleted, $svc->started, \FOGTest\Svc::$out];
}

$failures = [];
$check = function ($label, $want, $got) use (&$failures) {
    if ($want !== $got) {
        $failures[] = sprintf(
            "  %s\n    want: %s\n    got : %s",
            $label,
            json_encode($want),
            json_encode($got)
        );
    }
};
$a = $work . '/img/a.txt';
$extra = $work . '/img/extra.txt';

list($deleted, $started) = run(false);
$check(
    'false: only the same-named file is deleted (to be replaced)',
    [$a],
    $deleted
);
$check('false: the target-only file is not deleted', false, in_array($extra, $deleted, true));
$check('false: the replacement transfer still starts', 1, count($started));

// The real method falls through to getFilesize() on the deleted, absent
// local file and warns; that is existing behavior, not under test.
list($deleted, $started) = @run(true);
$check('true: the target-only file is deleted', true, in_array($extra, $deleted, true));
$check('true: the same-named file is still replaced', true, in_array($a, $deleted, true));
$check('true: the transfer starts', 1, count($started));

if ($failures) {
    fwrite(STDERR, "FAIL: replicateItems keep-target-only\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo "PASS: replicateItems keep-target-only (6 checks)\n";
exit(0);
