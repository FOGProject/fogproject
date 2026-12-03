<?php
/**
 * A pass that names its transfer logs after another log gets that name (#2336).
 *
 * The image pass of FOGSyncReplicator sets FOGService::$transferLogPath to
 * the old image log, so its transfer logs stay
 * fogreplicator.<image>.transfer.<node>.log. This runs the REAL
 * replicateItems() twice on one object: once with the path empty (the
 * service log names the transfer log) and once with the path set (the path
 * does). The name reaches the transfer through startTasking()'s log argument.
 * Only the outside world is stubbed (see tests/lib/replicate-items-harness.php).
 *
 * Usage: php tests/replicate-items-transfer-log-path.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-transfer-log-path');

ReplicateItemsHarness::load(
    "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    // The target holds nothing, so the item has a file to send. An empty
    // folder, as vsftpd lists it: `.` and `..` only.
    . "    public function rawlist(\$arg) {\n"
    . "        return [\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 .',\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 ..'\n"
    . "        ];\n"
    . "    }\n",
    true
);
// The single-file branch asks file_exists() for the target file over ftp://.
eval(
    "namespace FOGTest;\n"
    . "function file_exists(\$p) {\n"
    . "    return 0 === strpos((string)\$p, 'ftp://') ? false : \\file_exists(\$p);\n"
    . "}\n"
);

$work = sys_get_temp_dir() . '/fog-ritlp-' . getmypid();
if (!is_dir($work . '/m/snaps') && !mkdir($work . '/m/snaps', 0777, true)) {
    fwrite(STDERR, "cannot create $work/m/snaps\n");
    exit(1);
}
file_put_contents($work . '/m/snaps/setup.exe', 'x');
register_shutdown_function(function () use ($work) {
    $tree = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($tree as $entry) {
        if ($entry->isLink() || $entry->isFile()) {
            @unlink($entry->getPathname());
        } else {
            @rmdir($entry->getPathname());
        }
    }
    @rmdir($work);
});

$mk = function ($id, $master, $ftp, $snap) {
    return (object)[
        'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
        'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
        'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
        'ftppath' => $ftp, 'snapinpath' => $snap
    ];
};
\FOGTest\Route::$nodes = [
    1 => $mk(1, true, $work . '/m/ftp', $work . '/m/snaps'),
    2 => $mk(2, false, '/images', '/opt/fog/snapins'),
];
\FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
\FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
\FOGTest\Svc::$out = [];
\FOGTest\Svc::$syncCalls = 0;
// The service log: the harness class names it 'x.log'.
$svc = new \FOGTest\Svc();

$one = new \FOGTest\Item('Snapin', [
    'id' => 1, 'name' => 'First', 'file' => 'setup.exe', 'storagegroups' => [1]
]);
$two = new \FOGTest\Item('Snapin', [
    'id' => 2, 'name' => 'Second', 'file' => 'setup.exe', 'storagegroups' => [1]
]);
try {
    @$svc->replicateItems(1, 1, $one, false, true);
    $svc->transferLogPath = '/opt/fog/log/fogreplicator.log';
    @$svc->replicateItems(1, 1, $two, false, true);
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: threw ' . $e->getMessage() . "\n");
    exit(1);
}

$t = new FogChecks();
$t->check('both items start a transfer', 2 === count($svc->startedLogs));
$t->check(
    'an empty transfer log path names the log after the service log',
    'x.snapin.First.transfer.node2.log' === basename((string)($svc->startedLogs[0] ?? ''))
);
$t->check(
    'a set transfer log path names the log after that path',
    'fogreplicator.snapin.Second.transfer.node2.log'
        === basename((string)($svc->startedLogs[1] ?? ''))
);
$t->finish();
