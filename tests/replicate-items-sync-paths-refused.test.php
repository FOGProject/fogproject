<?php
/**
 * replicateItems() refuses a sync item path that leaves the FTP path (#2336).
 *
 * The replicator joins a node's ftppath and the sync item path as a string,
 * and the storage account reaches the whole file system over FTP. So every
 * pass checks the path again, because a row can be edited in the database:
 *  - rule A: the stored path is canonical (SyncPathRules::normalize());
 *  - rule D: on the master, the real path is ftppath/rel (no symlink in any
 *    folder of it), rule C holds on the real path, and it is a folder;
 *  - rule C: on each target, the ftppath has no `..`, and the full path,
 *    with `.` and `//` resolved, is not / and not a system folder;
 *  - rule E: on each target, no folder of the path is a symlink, and every
 *    folder that is there can be listed (FOGFTP::hasSymlinkIn()).
 * A refusal on the master writes one log line for the item. A refusal on a
 * target writes one line that names the node, and skips only that node. No
 * refusal starts lftp. The built-in items mirror exactly as before.
 *
 * This runs the REAL replicateItems(), syncLocalFiles(), listrecursive() and
 * hasSymlinkIn(), lifted out of the shipped files. Only the outside world is
 * stubbed: the FTP connection (its rawlist() answers `LIST -a` per node, in
 * the shape vsftpd gives), the HTTP probes, the route lookups and the lftp
 * launch. The master's folders are real directories and real symlinks, under
 * /images/claude-lab when it is writable, else the system temp directory.
 *
 * Usage: php tests/replicate-items-sync-paths-refused.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('replicate-items-sync-paths-refused');

$root = dirname(__DIR__) . '/packages/web/src';

$service = $root . '/Service/FOGService.php';
$base = $root . '/Base/FOGBase.php';
$ftpFile = $root . '/Net/FOGFTP.php';

$svcBody = FogTestHarness::liftMethod($service, 'replicateItems')
    . FogTestHarness::liftMethod($service, 'globrecursive')
    . FogTestHarness::liftMethod($service, 'syncLocalFiles')
    . FogTestHarness::liftMethod($service, '_lftpQuote')
    . FogTestHarness::liftMethod($base, 'fastmerge')
    . FogTestHarness::liftMethod($base, 'getFilesize')
    . FogTestHarness::liftMethod($base, 'urlHost')
    . FogTestHarness::liftMethod($base, 'byteconvert');
$ftpBody = str_replace(
    'FOGCore::',
    'Svc::',
    FogTestHarness::liftMethod($ftpFile, 'listrecursive')
    . FogTestHarness::liftMethod($ftpFile, '_listFrom')
    . FogTestHarness::liftMethod($ftpFile, 'hasSymlinkIn')
    . FogTestHarness::liftMethod($ftpFile, '_listName')
);

$harness = "namespace FOGTest;\n"
    . "use FOG\\Items\\SyncPath;\n"
    . "use FOG\\Util\\SyncPathRules;\n"
    . "class Route {\n"
    . "    public static \$nodes = [];\n"
    . "    public static function getList(\$c, \$f) { return array_values(self::\$nodes); }\n"
    . "    public static function getItem(\$c, \$id) { return self::\$nodes[\$id] ?? null; }\n"
    . "}\n"
    . "class StorageNode {\n"
    . "    public static function resolveFtpPort(\$p) { return \$p ?: 21; }\n"
    . "}\n"
    . "class UrlRequests {\n"
    . "    public function isAvailable() { return []; }\n"
    . "    public function process() { return []; }\n"
    . "}\n"
    . "class Item {\n"
    . "    public \$type; public \$fields;\n"
    . "    public function __construct(\$type, \$fields) { \$this->type = \$type; \$this->fields = \$fields; }\n"
    . "    public function get(\$f) { return \$this->fields[\$f] ?? ''; }\n"
    . "}\n"
    . "class Ftp {\n"
    . "    public \$username; public \$password; public \$host;\n"
    // Each node's tree: host => [absolute folder => [[name, type, size]]].
    // Type - is a file, d a directory, l a symlink. A folder not in the
    // tree lists empty, as vsftpd lists a folder that is not there.
    . "    public \$trees = [];\n"
    . "    public \$connected = [];\n"
    . "    public \$listed = [];\n"
    . "    public function connect() { \$this->connected[] = \$this->host; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function rawlist(\$arg) {\n"
    . "        \$this->listed[] = \$this->host . ' ' . \$arg;\n"
    . "        \$path = 0 === strpos(\$arg, '-a ') ? substr(\$arg, 3) : \$arg;\n"
    . "        \$entries = \$this->trees[\$this->host][\$path] ?? [];\n"
    // A folder set to false fails to list, as ftp_rawlist() does on error.
    . "        if (false === \$entries) { return false; }\n"
    . "        array_unshift(\$entries, ['.', 'd', 4096], ['..', 'd', 4096]);\n"
    . "        \$perms = ['-' => '-rw-r--r--', 'd' => 'drwxr-xr-x', 'l' => 'lrwxrwxrwx'];\n"
    . "        \$lines = [];\n"
    . "        foreach (\$entries as \$e) {\n"
    . "            \$shown = 'l' === \$e[1] ? \$e[0] . ' -> /etc' : \$e[0];\n"
    . "            \$lines[] = sprintf('%s    1 0        0        %8d Dec 02 12:00 %s', \$perms[\$e[1]], \$e[2], \$shown);\n"
    . "        }\n"
    . "        return \$lines;\n"
    . "    }\n"
    . $ftpBody . "\n"
    . "}\n"
    . "class Svc {\n"
    . "    public static \$FOGFTP;\n"
    . "    public static \$FOGURLRequests;\n"
    . "    public static \$out = [];\n"
    . "    public \$procRef = [];\n"
    . "    public \$started = [];\n"
    . "    public static function outall(\$s) { self::\$out[] = \$s; }\n"
    . "    public static function shortName(\$o) { return \$o->type; }\n"
    . "    public function _transferRunning(\$t, \$n, \$i) { return null; }\n"
    . "    public function getPID(\$p) { return 0; }\n"
    . "    public function killTasking(\$i, \$t, \$n) { }\n"
    . "    public function startTasking(\$cmd, \$log, \$i, \$t, \$n) {\n"
    . "        \$this->started[] = implode(' ', (array)\$cmd);\n"
    . "        \$this->procRef[\$t][\$n][\$i] = 'stub';\n"
    . "    }\n"
    . "    public static \$log = 'x.log';\n"
    . $svcBody . "\n"
    . "}\n";

eval($harness);

// The master side. /images is a real disk on the lab box; CI has no
// /images/claude-lab, so it falls back to the system temp directory there.
$lab = '/images/claude-lab/issue-2336/guard';
$parent = (is_dir($lab) && is_writable($lab)) ? $lab : sys_get_temp_dir();
$work = $parent . '/fog-rispr-' . getmypid();
$mftp = $work . '/m/ftp';
foreach ([
    $mftp . '/postdownloadscripts',
    $mftp . '/dev/postinitscripts',
    $mftp . '/drivers/win10',
    $work . '/outside',
    $work . '/elsewhere/b',
] as $d) {
    if (!is_dir($d) && !mkdir($d, 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
        exit(1);
    }
}
file_put_contents($mftp . '/postdownloadscripts/fog.postdownload', "#!/bin/bash\n");
file_put_contents($mftp . '/dev/postinitscripts/fog.postinit', "#!/bin/bash\n");
file_put_contents($mftp . '/drivers/win10/net.inf', 'x');
file_put_contents($mftp . '/afile', 'x');
file_put_contents($work . '/outside/secret', 'x');
file_put_contents($work . '/elsewhere/b/secret', 'x');
// The last folder of the path is a symlink; the middle folder is a symlink.
symlink($work . '/outside', $mftp . '/linked');
symlink($work . '/elsewhere', $mftp . '/a');
register_shutdown_function(function () use ($work) {
    // unlink() a symlink and a file, rmdir() a directory; a link is not entered.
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

/**
 * Runs the real method for one sync item, with one master and two targets.
 *
 * @param string $path    The stored sync item path.
 * @param array  $ftppath The ftppath by node id: 1 the master, 2 and 3 the
 *                        targets.
 * @param array  $trees   The target trees by host, see the Ftp stub.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runSync($path, $ftppath = [], $trees = [])
{
    global $mftp;
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => '/opt/fog/snapins'
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $ftppath[1] ?? $mftp),
        2 => $mk(2, false, $ftppath[2] ?? '/images'),
        3 => $mk(3, false, $ftppath[3] ?? '/images'),
    ];
    $ftp = new \FOGTest\Ftp();
    $ftp->trees = $trees;
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = new \FOGTest\Svc();
    $item = new \FOGTest\Item('SyncPath', [
        'id' => 7, 'name' => 'Item', 'path' => $path, 'storagegroups' => [1]
    ]);
    try {
        @$svc->replicateItems(1, 1, $item, false, false);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

/**
 * The refusal lines of a run.
 *
 * @param array $out The log lines.
 *
 * @return array
 */
function refusals($out)
{
    return array_values(preg_grep('/^ \* Not syncing sync path /', $out));
}

$t = new FogChecks();

// ---------------------------------------------------------------------------
// Rule A and D on the master: the item is refused before any node.
// ---------------------------------------------------------------------------
$master = [
    '../../outside' => 'the folder name .. is not allowed',
    'linked' => 'a folder in it is a symlink',
    'a/b' => 'a folder in it is a symlink',
    'afile' => 'it is not a folder',
];
foreach ($master as $path => $reason) {
    list($started, $out, $ftp) = runSync($path);
    $want = [sprintf(
        ' * Not syncing sync path Item (id 7): the path %s is refused: %s',
        $path,
        $reason
    )];
    $t->check(
        sprintf('%s: refused with one log line: %s', $path, $reason),
        0 === strpos(refusals($out)[0] ?? '', $want[0])
            && 1 === count(refusals($out))
    );
    $t->check(
        sprintf('%s: no lftp, no FTP connection, no listing', $path),
        [] === $started && [] === $ftp->connected && [] === $ftp->listed
    );
}
$t->check(
    'the master paths under test are real: ../../outside and a/b exist',
    is_dir($mftp . '/../../outside') && is_dir($mftp . '/a/b')
);

// ---------------------------------------------------------------------------
// Rule E: a target that shows a folder of the path as a symlink is skipped;
// the other target still gets its copy.
// ---------------------------------------------------------------------------
$trees = [
    '10.0.0.2' => [
        '/images' => [['drivers', 'l', 7]],
    ],
    '10.0.0.3' => [
        '/images' => [['drivers', 'd', 4096]],
        '/images/drivers' => [['win10', 'd', 4096]],
    ],
];
list($started, $out, $ftp) = runSync('drivers/win10', [], $trees);
$t->check(
    'target symlink: one refusal line names the node',
    [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: a folder in it is a symlink']
        === refusals($out)
);
$t->check(
    'target symlink: only the other node gets lftp',
    1 === count($started)
        && false === strpos($started[0], '10.0.0.2')
        && false !== strpos($started[0], '10.0.0.3')
);
$t->check(
    'target symlink: the probe stops at the symlink, and that node is never listed below it',
    ['10.0.0.2 -a /images'] === array_values(preg_grep('/^10\.0\.0\.2 /', $ftp->listed))
);
$t->check(
    'target symlink: the other node probes each folder, then lists the item',
    [
        '10.0.0.3 -a /images',
        '10.0.0.3 -a /images/drivers',
        '10.0.0.3 -a /images/drivers/win10',
    ] === array_values(preg_grep('/^10\.0\.0\.3 /', $ftp->listed))
);
// A symlink as the last folder of the path on a target.
$trees['10.0.0.2'] = [
    '/images' => [['drivers', 'd', 4096]],
    '/images/drivers' => [['win10', 'l', 7]],
];
list($started, $out) = runSync('drivers/win10', [], $trees);
$t->check(
    'target symlink as the last folder: that node is skipped, the other proceeds',
    1 === count(refusals($out)) && 1 === count($started)
        && false !== strpos($started[0], '10.0.0.3')
);
// Both targets show a symlink: one line per node, each naming its node.
$trees['10.0.0.3'] = $trees['10.0.0.2'];
list($started, $out) = runSync('drivers/win10', [], $trees);
$t->check(
    'target symlink on both nodes: one refusal line per node, and no lftp',
    [
        ' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: a folder in it is a symlink',
        ' * Not syncing sync path Item (id 7) to node3: the path drivers/win10 is refused: a folder in it is a symlink',
    ] === refusals($out)
        && [] === $started
);

// ---------------------------------------------------------------------------
// Rule E fails closed: a folder that exists and cannot be listed skips the
// node. A folder that is not in its parent's listing ends the probe.
// ---------------------------------------------------------------------------
$good = [
    '/images' => [['drivers', 'd', 4096]],
    '/images/drivers' => [['win10', 'd', 4096]],
];
list($started, $out, $ftp) = runSync(
    'drivers/win10',
    [],
    ['10.0.0.2' => ['/images' => false], '10.0.0.3' => $good]
);
$t->check(
    'listing error on ftppath: that node is skipped with the folder named, the other proceeds',
    [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: the folder /images cannot be listed']
        === refusals($out)
        && 1 === count($started)
        && false !== strpos($started[0], '10.0.0.3')
);
list($started, $out, $ftp) = runSync(
    'drivers/win10',
    [],
    [
        '10.0.0.2' => [
            '/images' => [['drivers', 'd', 4096]],
            '/images/drivers' => false,
        ],
        '10.0.0.3' => $good,
    ]
);
$t->check(
    'listing error on a middle folder: that node is skipped with the folder named, the other proceeds',
    [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: the folder /images/drivers cannot be listed']
        === refusals($out)
        && 1 === count($started)
        && false !== strpos($started[0], '10.0.0.3')
);
list($started, $out, $ftp) = runSync('drivers/win10', [], ['10.0.0.3' => $good]);
$t->check(
    'a folder not there yet on a target ends the probe, and the copy runs',
    [] === refusals($out) && 2 === count($started)
        && ['10.0.0.2 -a /images', '10.0.0.2 -a /images/drivers/win10']
            === array_values(preg_grep('/^10\.0\.0\.2 /', $ftp->listed))
);

// ---------------------------------------------------------------------------
// Rule C on a target: an ftppath of / is refused before any connection.
// ---------------------------------------------------------------------------
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/']);
$t->check(
    'target ftppath /: one refusal line, the reason is the FTP path',
    [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: the FTP path of the storage node is /']
        === refusals($out)
);
$t->check(
    'target ftppath /: that node is never connected; the other node gets lftp',
    ['10.0.0.3'] === $ftp->connected
        && 1 === count($started)
        && false !== strpos($started[0], '10.0.0.3')
);
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/var/www', 3 => '/var/www']);
$t->check(
    'target ftppath under /var/www on both nodes: one line per node, no connection, no lftp',
    2 === count(refusals($out))
        && 1 === count(preg_grep('/ to node2: /', refusals($out)))
        && 1 === count(preg_grep('/ to node3: /', refusals($out)))
        && [] === $ftp->connected && [] === $started
);
// A `..` in a target ftppath is refused: the FTP server resolves it on the
// file system, not by its text. `.` and `//` are resolved by the text.
foreach (['/images/../etc', '/images/../..', '/images/x/../images'] as $tpath) {
    list($started, $out, $ftp) = runSync('drivers/win10', [2 => $tpath]);
    $t->check(
        "target ftppath $tpath: refused for its .., never connected, the other node proceeds",
        [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: the storage path ' . $tpath . ' contains ..']
            === refusals($out)
            && ['10.0.0.3'] === $ftp->connected
            && 1 === count($started)
    );
}
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/./etc/.']);
$t->check(
    'target ftppath /./etc/.: resolves to /etc and is refused, never connected',
    [' * Not syncing sync path Item (id 7) to node2: the path drivers/win10 is refused: the full path /etc/drivers/win10 is /etc, or a folder above or below it']
        === refusals($out)
        && ['10.0.0.3'] === $ftp->connected
);
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/images/./x//']);
$t->check(
    'target ftppath /images/./x//: allowed, and the copy runs',
    [] === refusals($out) && 2 === count($started)
);
// The master's ftppath is compared by its real path, so `..` and `//` in it
// change nothing.
foreach ([$mftp . '/../ftp//', $mftp . '/./dev/..'] as $mpath) {
    list($started, $out) = runSync('postdownloadscripts', [1 => $mpath]);
    $t->check(
        "master ftppath $mpath: no refusal, and lftp starts for both nodes",
        [] === refusals($out) && 2 === count($started)
    );
}
list($started, $out) = runSync('linked', [1 => $mftp . '/../ftp//']);
$t->check(
    'master ftppath with .. and //: a symlinked item is still refused',
    1 === count(preg_grep('/is refused: a folder in it is a symlink$/', refusals($out)))
        && [] === $started
);

// ---------------------------------------------------------------------------
// Regression: the built-in items mirror exactly as before. The lftp command
// is the one the code before #2336 started, byte for byte.
// ---------------------------------------------------------------------------
foreach ([
    'postdownloadscripts' => 'fog.postdownload',
    'dev/postinitscripts' => 'fog.postinit',
] as $path => $entry) {
    list($started, $out) = runSync($path);
    $logname = 'x.Item.transfer.node%d.log';
    // Recorded from origin/dev-branch 8e43e293f, the code before #2336.
    $cmd = function ($n) use ($path, $mftp, $logname) {
        $log = sprintf($logname, $n);
        return 'lftp -e set xfer:log 1; set xfer:log-file "' . $log . '";'
            . 'set ftp:list-options -a;set net:max-retries 10;'
            . 'set net:timeout 30; mirror -c --parallel=20 -R '
            . '--ignore-time -vvv --exclude ".srvprivate" '
            . '--no-symlinks --exclude-glob "*.key" '
            . '"' . $mftp . '/' . $path . '" "/images/' . $path . '";exit '
            . '-p 21 -u u,p 10.0.0.' . $n;
    };
    $t->check(
        "$path: no refusal, and lftp starts for both nodes",
        [] === refusals($out) && 2 === count($started)
    );
    $t->check(
        "$path: the lftp command is the same as before #2336",
        [$cmd(2), $cmd(3)] === $started
    );
    if ([$cmd(2), $cmd(3)] !== $started) {
        echo "  want: ", $cmd(2), "\n  got : ", $started[0] ?? '', "\n";
    }
    $t->check(
        "$path: the entry script is listed as missing on each node",
        2 === count(preg_grep('/File does not exist ' . preg_quote($entry, '/') . '/', $out))
    );
}

$t->finish();
