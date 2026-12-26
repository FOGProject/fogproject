<?php
/**
 * A sync path and a snapin with the same name each start their own transfer.
 *
 * One daemon object now runs the sync path pass and then the snapin pass
 * (#2336), so both share one process table. The table was keyed on the item
 * name, so a snapin called "Drivers" saw the lftp of the sync path "Drivers"
 * as "already running" and was skipped, and both would write one transfer
 * log. The key now holds the item kind as well.
 *
 * This runs the REAL replicateItems() and the real _transferRunning() on one
 * object, in turn, for a sync path and a snapin that are both named
 * "Drivers". The first transfer is still running when the second item runs.
 * Only the outside world is stubbed (see tests/lib/replicate-items-harness.php).
 *
 * Usage: php tests/replicate-items-shared-name.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-shared-name');

ReplicateItemsHarness::load(
    "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    // The target holds nothing, so both items have a file to send.
    // An empty folder, as vsftpd lists it: `.` and `..` only.
    . "    public function rawlist(\$arg) {\n"
    . "        return [\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 .',\n"
    . "            'drwxr-xr-x    2 0        0            4096 Dec 02 12:00 ..'\n"
    . "        ];\n"
    . "    }\n",
    true
);

$work = sys_get_temp_dir() . '/fog-risn-name-' . getmypid();
foreach (['/m/snaps', '/m/ftp/drv'] as $d) {
    if (!is_dir($work . $d) && !mkdir($work . $d, 0777, true)) {
        fwrite(STDERR, "cannot create $work$d\n");
        exit(1);
    }
}
file_put_contents($work . '/m/snaps/setup.exe', 'x');
file_put_contents($work . '/m/ftp/drv/a.txt', 'x');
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
$svc = new \FOGTest\Svc();

$syncPath = new \FOGTest\Item('SyncPath', [
    'id' => 1, 'name' => 'Drivers', 'path' => 'drv', 'storagegroups' => [1]
]);
$snapin = new \FOGTest\Item('Snapin', [
    'id' => 2, 'name' => 'Drivers', 'file' => 'setup.exe', 'storagegroups' => [1]
]);
try {
    @$svc->replicateItems(1, 1, $syncPath, false, false);
    $afterSync = count($svc->started);
    @$svc->replicateItems(1, 1, $snapin, false, true);
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: threw ' . $e->getMessage() . "\n");
    exit(1);
}

$t = new FogChecks();
$t->check('the sync path starts its transfer', 1 === $afterSync);
$t->check(
    'the snapin of the same name starts its own transfer',
    2 === count($svc->started)
);
$t->check(
    'the snapin pass is not told another replication is already running',
    [] === preg_grep('/already running/', \FOGTest\Svc::$out)
);
$t->check(
    'each kind has its own entry in the process table',
    ['SyncPath:Drivers', 'Snapin:Drivers'] === array_keys($svc->procRef['node'] ?? [])
);
$t->check(
    'the two transfers write two transfer logs',
    2 === count(array_unique($svc->startedLogs))
);

// With two nodes to fill, the pass for the second one follows a started
// transfer. It must not read a variable that the first pass unset. The first
// item goes through the folder branch, and the second through the file branch.
\FOGTest\Route::$nodes[3] = $mk(3, false, '/images', '/opt/fog/snapins');
foreach (['a sync path' => [$syncPath, false], 'a snapin' => [$snapin, true]] as $what => list($item, $isFile)) {
    $svc = new \FOGTest\Svc();
    $undefined = [];
    set_error_handler(static function ($no, $text) use (&$undefined) {
        if (0 === strpos($text, 'Undefined ')) {
            $undefined[] = $text;
        }
        return true;
    });
    try {
        $svc->replicateItems(1, 1, $item, false, $isFile);
    } finally {
        restore_error_handler();
    }
    $t->check("$what starts a transfer to each of two nodes, got " . count($svc->started), 2 === count($svc->started));
    $t->check("$what reads no undefined variable, got " . implode(', ', $undefined), [] === $undefined);
}
$t->finish();
