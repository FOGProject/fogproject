<?php
/**
 * replicateItems() does not replace a file that another snapin names (#2926).
 *
 * A snapin can belong to several storage groups, and Storage Sync copies its
 * file from the primary group into each of them. If another snapin names the
 * same file on a target node and gets it from another group, the copy would
 * replace that snapin's file. replicateItems() asks Snapin::replicaOwner()
 * before any FTP connection and refuses that node with the existing
 * $refuseSync: a log line that names the other snapin, and a `refused` row in
 * the Storage Sync overview. The other nodes still get the file.
 *
 * This runs the REAL replicateItems(), lifted by
 * tests/lib/replicate-items-harness.php. The Snapin stub of the harness
 * answers the owner; the SQL runs in tests/snapin-replica-owner-db.test.php.
 *
 *  - group pass: the node of the owner is refused, the other target copies;
 *  - node pass: the same, and the stub gets groupPass false;
 *  - the stub gets the file, the id, the hash, the source group, the target
 *    group, the address and the trimmed path;
 *  - a failed check refuses the node with its own reason;
 *  - an image and a sync path never ask.
 *
 * Usage: php tests/replicate-items-snapin-named-elsewhere.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-snapin-named-elsewhere');

ReplicateItemsHarness::load(
    "    public \$connected = [];\n"
    . "    public \$deleted = [];\n"
    . "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; \$this->connected[] = \$this->host; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { \$this->deleted[] = \$this->host . ' ' . \$p; }\n"
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    . "    public function rawlist(\$arg) {\n"
    . "        return ['drwxr-xr-x    1 0        0            4096 Dec 02 12:00 .', 'drwxr-xr-x    1 0        0            4096 Dec 02 12:00 ..'];\n"
    . "    }\n"
);
// No server answers, so a target file reads as not there.
eval(
    "namespace FOGTest;\n"
    . "function file_exists(\$p) {\n"
    . "    return 0 === strpos((string)\$p, 'ftp://') ? false : \\file_exists(\$p);\n"
    . "}\n"
);

$work = sys_get_temp_dir() . '/fog-rinamed-' . getmypid();
$msn = $work . '/snaps';
if (!is_dir($msn) && !mkdir($msn, 0777, true)) {
    fwrite(STDERR, "cannot create $msn\n");
    exit(1);
}
file_put_contents($msn . '/setup.exe', 'x');
register_shutdown_function(function () use ($work) {
    @unlink($work . '/snaps/setup.exe');
    @rmdir($work . '/snaps');
    @rmdir($work);
});

/**
 * Runs the real method for one item: a master in group 1 and two targets.
 *
 * Group pass: the targets are in groups 2 and 3. Node pass: both are in
 * group 1.
 *
 * @param string $type   Item type: Snapin, Image or SyncPath.
 * @param bool   $master True for the group pass.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runNamedElsewhere($type, $master)
{
    global $msn;
    $mk = function ($id, $isMaster, $group, $snap) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $isMaster, 'storagegroupID' => $group,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => '/images', 'snapinpath' => $snap
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, 1, $msn),
        2 => $mk(2, $master, $master ? 2 : 1, '/opt/fog/snapins/'),
        3 => $mk(3, $master, $master ? 3 : 1, '/opt/fog/snapins'),
    ];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\SyncStateManager::$rows = [];
    \FOGTest\Snapin::$calls = [];
    $svc = new \FOGTest\Svc();
    $fields = [
        'Snapin' => ['id' => 3, 'name' => 'App', 'file' => 'setup.exe', 'hash' => 'HASH-S', 'storagegroups' => [1]],
        'Image' => ['id' => 4, 'name' => 'Img', 'path' => 'img', 'storagegroups' => [1]],
        'SyncPath' => ['id' => 5, 'name' => 'Sp', 'ftppath' => 'x', 'path' => 'x', 'storagegroups' => [1]],
    ];
    $item = new \FOGTest\Item($type, $fields[$type]);
    try {
        @$svc->replicateItems(1, 1, $item, $master, false);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

$t = new FogChecks();
$owner = ['id' => 9, 'name' => 'Other App'];

foreach ([true, false] as $master) {
    $pass = $master ? 'group pass' : 'node pass';
    \FOGTest\Snapin::$throw = false;
    \FOGTest\Snapin::$owners = ['10.0.0.2' => $owner];
    list($started, $out, $ftp) = runNamedElsewhere('Snapin', $master);
    $lines = implode("\n", $out);
    $t->check(
        "$pass: node 2 is not connected, and no lftp starts for it",
        !in_array('10.0.0.2', $ftp->connected, true)
            && [] === $ftp->deleted
            && 1 === count($started)
            && false === strpos($started[0], '10.0.0.2')
    );
    $t->check(
        "$pass: the log names the other snapin, its id, the file and the node",
        false !== strpos(
            $lines,
            'Not syncing snapin App (id 3) to node2: Snapin Other App (id 9) names the file setup.exe on this node'
            . ' and gets it from another storage group. The file is not replaced.'
        )
    );
    $t->check(
        "$pass: the Storage Sync overview records refused for node 2 only",
        isset(\FOGTest\SyncStateManager::$rows['snapin|3|2'])
            && 'refused' === \FOGTest\SyncStateManager::$rows['snapin|3|2'][0]
            && false !== strpos(\FOGTest\SyncStateManager::$rows['snapin|3|2'][1], 'Other App')
            && 'refused' !== (\FOGTest\SyncStateManager::$rows['snapin|3|3'][0] ?? '')
    );
    $t->check(
        "$pass: node 3 still transfers",
        1 === count($started) && false !== strpos($started[0], '10.0.0.3')
    );
    $calls = \FOGTest\Snapin::$calls;
    $t->check(
        "$pass: the check gets file, id, hash, source group, pass, target group, ip and trimmed path",
        2 === count($calls)
            && ['setup.exe', 3, 'HASH-S', 1, $master, $master ? 2 : 1, '10.0.0.2', 'opt/fog/snapins'] === $calls[0]
            && ['setup.exe', 3, 'HASH-S', 1, $master, $master ? 3 : 1, '10.0.0.3', 'opt/fog/snapins'] === $calls[1]
    );

    // No owner: both nodes copy.
    \FOGTest\Snapin::$owners = [];
    list($started, $out) = runNamedElsewhere('Snapin', $master);
    $t->check(
        "$pass: no other snapin: both nodes get lftp and nothing is refused",
        2 === count($started) && [] === preg_grep('/Not syncing snapin/', $out)
    );

    // A failed check refuses the node, and the others go on.
    \FOGTest\Snapin::$throw = true;
    list($started, $out, $ftp) = runNamedElsewhere('Snapin', $master);
    $t->check(
        "$pass: a failed check refuses both nodes with its own reason, no connection",
        [] === $started && [] === $ftp->connected
            && 2 === count(preg_grep('/Could not check whether another snapin names the file setup\.exe on this node: snapins table is gone\. The file is not replaced\./', $out))
            && 'refused' === (\FOGTest\SyncStateManager::$rows['snapin|3|2'][0] ?? '')
    );
    \FOGTest\Snapin::$throw = false;
}

// An image and a sync path never ask the Snapin class.
\FOGTest\Snapin::$owners = ['10.0.0.2' => $owner, '10.0.0.3' => $owner];
foreach (['Image', 'SyncPath'] as $type) {
    runNamedElsewhere($type, true);
    $t->check(
        "$type: the Snapin check is never called",
        [] === \FOGTest\Snapin::$calls
    );
}

$t->finish();
