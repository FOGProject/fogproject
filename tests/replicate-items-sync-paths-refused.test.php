<?php
/**
 * replicateItems() refuses a sync item path that leaves the FTP path (#2336).
 *
 * The replicator joins a node's ftppath and the sync item path as a string,
 * and the storage account reaches the whole file system over FTP. So every
 * pass checks the path again, because a row can be edited in the database:
 *  - rule A: the stored path is canonical (SyncPathRules::normalize());
 *  - rule D: on the master, the real path is ftppath/rel (no symlink in any
 *    folder of it), rule C holds on the real path, and it is a folder. lftp
 *    gets that real path;
 *  - rule C: on each target, the ftppath has no `..`, and the full path,
 *    with `.` and `//` resolved, is not / and not a system folder. After the
 *    connection it runs again on the real path of the ftppath (PWD after
 *    CWD, FOGFTP::realDir()), and lftp gets that real path;
 *  - rule E: on each target, no folder of the path and nothing below it is
 *    a symlink, and every folder that is there can be listed
 *    (FOGFTP::hasSymlinkIn()).
 * A refusal on the master writes one log line for the item. A refusal on a
 * target writes one line that names the node, and skips only that node. No
 * refusal starts lftp. The built-in items mirror exactly as before.
 *
 * This runs the REAL replicateItems(), syncLocalFiles(), listrecursive(),
 * realDir() and hasSymlinkIn(), lifted out of the shipped files by
 * tests/lib/replicate-items-harness.php. Only the outside world is stubbed:
 * the FTP connection (its rawlist() answers `LIST -a` per node in the shapes
 * vsftpd 3.0.5 gives, and CWD/PWD answer per node), the HTTP probes, the
 * route lookups and the lftp launch. The master's folders are real
 * directories and real symlinks.
 *
 * Usage: php tests/replicate-items-sync-paths-refused.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-sync-paths-refused');

ReplicateItemsHarness::load(
    // Each node's tree: host => [absolute folder => entries]. An entry is
    // [name, type, size]; type - is a file, d a directory, l a symlink. A
    // folder not in the tree lists as empty. A folder set to 'unreadable'
    // lists as vsftpd lists a folder it cannot read: its own line, no `.`.
    // A folder set to 'empty' answers no line, as vsftpd answers for a
    // folder that is not there. A folder set to false fails, as
    // ftp_rawlist() does on an error.
    "    public \$trees = [];\n"
    // What PWD answers after CWD: host => [path => real path, or false when
    // CWD fails]. A path not in the map reads back as itself.
    . "    public \$real = [];\n"
    . "    public \$connected = [];\n"
    . "    public \$listed = [];\n"
    . "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; \$this->connected[] = \$this->host; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function chdirStub(\$p) {\n"
    . "        \$r = \$this->real[\$this->host][\$p] ?? \$p;\n"
    . "        if (false === \$r) { return false; }\n"
    . "        \$this->cwd = \$r;\n"
    . "        return true;\n"
    . "    }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    // Called on every listing, before it answers: lets a test change the
    // master's tree while the compare loop runs.
    . "    public \$onList = null;\n"
    . "    public function rawlist(\$arg) {\n"
    . "        if (\$this->onList) { (\$this->onList)(\$arg); }\n"
    . "        \$this->listed[] = \$this->host . ' ' . \$arg;\n"
    . "        \$path = 0 === strpos(\$arg, '-a ') ? substr(\$arg, 3) : \$arg;\n"
    . "        \$entries = \$this->trees[\$this->host][\$path] ?? [];\n"
    . "        if (false === \$entries) { return false; }\n"
    . "        if ('empty' === \$entries) { return []; }\n"
    . "        if ('unreadable' === \$entries) {\n"
    . "            return [sprintf('d-wx--x--x    1 1000     1000           10 Dec 03 00:56 %s', basename(\$path))];\n"
    . "        }\n"
    . "        array_unshift(\$entries, ['.', 'd', 4096], ['..', 'd', 4096]);\n"
    . "        \$perms = ['-' => '-rw-r--r--', 'd' => 'drwxr-xr-x', 'l' => 'lrwxrwxrwx'];\n"
    . "        \$lines = [];\n"
    . "        foreach (\$entries as \$e) {\n"
    . "            \$shown = 'l' === \$e[1] ? \$e[0] . ' -> /etc' : \$e[0];\n"
    . "            \$lines[] = sprintf('%s    1 0        0        %8d Dec 02 12:00 %s', \$perms[\$e[1]], \$e[2], \$shown);\n"
    . "        }\n"
    . "        return \$lines;\n"
    . "    }\n"
);

// The master side: a few small folders, in the system temp directory.
$work = sys_get_temp_dir() . '/fog-rispr-' . getmypid();
$mftp = $work . '/m/ftp';
foreach ([
    $mftp . '/postdownloadscripts',
    $mftp . '/dev/postinitscripts',
    $mftp . '/drivers/win10',
    $mftp . '/tftpboot',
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
file_put_contents($mftp . '/tftpboot/ipxe.efi', 'x');
file_put_contents($mftp . '/afile', 'x');
file_put_contents($work . '/outside/secret', 'x');
file_put_contents($work . '/elsewhere/b/secret', 'x');
// The last folder of the path is a symlink; the middle folder is a symlink.
symlink($work . '/outside', $mftp . '/linked');
symlink($work . '/elsewhere', $mftp . '/a');
// An ftppath that is itself a symlink: allowed on the master.
symlink($mftp, $work . '/m/ftplink');
$rmftp = realpath($mftp);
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
 * Swap the master's drivers/win10 for a symlink, in another process, as the
 * storage account would. PHP's own rename() and symlink() clear the realpath
 * cache; a swap by another process does not.
 *
 * @return void
 */
function swapToSymlink()
{
    global $mftp, $work;
    shell_exec(
        'mv ' . escapeshellarg($mftp . '/drivers/win10')
        . ' ' . escapeshellarg($mftp . '/drivers/win10.bak')
        . ' && ln -s ' . escapeshellarg($work . '/outside')
        . ' ' . escapeshellarg($mftp . '/drivers/win10')
    );
}

/**
 * Undo swapToSymlink(), only if the swap happened, so a run where it did not
 * leaves the tree as it was for the later checks.
 *
 * @return void
 */
function restoreSwap()
{
    global $mftp;
    if (is_link($mftp . '/drivers/win10')) {
        unlink($mftp . '/drivers/win10');
        rename($mftp . '/drivers/win10.bak', $mftp . '/drivers/win10');
    }
}

/**
 * Runs the real method for one sync item, with one master and two targets.
 *
 * @param string $path    The stored sync item path.
 * @param array  $ftppath The ftppath by node id: 1 the master, 2 and 3 the
 *                        targets.
 * @param array  $trees   The target trees by host, see the Ftp stub.
 * @param array  $real    The target PWD answers by host, see the Ftp stub.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runSync($path, $ftppath = [], $trees = [], $real = [], $onList = null)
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
    $ftp->real = $real;
    $ftp->onList = $onList;
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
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

/**
 * The one refusal line for node2 and the item drivers/win10.
 *
 * @param string $reason The reason.
 *
 * @return array
 */
function node2Refused($reason)
{
    return [' * Not syncing sync path Item (id 7) to node2: ' . $reason];
}

/**
 * Whether only node3 got lftp.
 *
 * @param array $started The started lftp commands.
 *
 * @return bool
 */
function onlyNode3($started)
{
    return 1 === count($started)
        && false === strpos($started[0], '10.0.0.2')
        && false !== strpos($started[0], '10.0.0.3');
}

$t = new FogChecks();
$symlinkReason = 'A folder in the path drivers/win10, or something below it, is a symlink.';

// ---------------------------------------------------------------------------
// Rule A and D on the master: the item is refused before any node. The
// reason is one sentence that names the path; the log line adds no second
// "is refused" around it.
// ---------------------------------------------------------------------------
$master = [
    '../../outside' => 'The path ../../outside has a folder named ... Use letters',
    'linked' => 'A folder in the path linked is a symlink.',
    'a/b' => 'A folder in the path a/b is a symlink.',
    'afile' => 'The path afile is not a folder.',
];
foreach ($master as $path => $reason) {
    list($started, $out, $ftp) = runSync($path);
    $want = [' * Not syncing sync path Item (id 7): ' . $reason];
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
// Rule D hands lftp the real path it checked: an ftppath that is a symlink
// syncs, and lftp reads the resolved folder, not the link.
list($started, $out) = runSync('postdownloadscripts', [1 => $work . '/m/ftplink']);
$t->check(
    'master ftppath that is a symlink: lftp gets the checked real path',
    [] === refusals($out) && 2 === count($started)
        && false !== strpos($started[0], '"' . $rmftp . '/postdownloadscripts" ')
        && false === strpos($started[0], 'ftplink')
);

// ---------------------------------------------------------------------------
// Rule E: a target that shows a folder of the path as a symlink is skipped;
// the other target still gets its copy.
// ---------------------------------------------------------------------------
$good = [
    '/images' => [['drivers', 'd', 4096]],
    '/images/drivers' => [['win10', 'd', 4096]],
];
$trees = [
    '10.0.0.2' => [
        '/images' => [['drivers', 'l', 7]],
    ],
    '10.0.0.3' => $good,
];
list($started, $out, $ftp) = runSync('drivers/win10', [], $trees);
$t->check(
    'target symlink: one refusal line names the node',
    node2Refused($symlinkReason) === refusals($out)
);
$t->check('target symlink: only the other node gets lftp', onlyNode3($started));
$t->check(
    'target symlink: the probe stops at the symlink, and that node is never listed below it',
    ['10.0.0.2 -a /images'] === array_values(preg_grep('/^10\.0\.0\.2 /', $ftp->listed))
);
$t->check(
    'target symlink: the other node probes each folder and below, then lists the item',
    [
        '10.0.0.3 -a /images',
        '10.0.0.3 -a /images/drivers',
        '10.0.0.3 -a /images/drivers/win10',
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
    node2Refused($symlinkReason) === refusals($out) && onlyNode3($started)
);
// Both targets show a symlink: one line per node, each naming its node.
$trees['10.0.0.3'] = $trees['10.0.0.2'];
list($started, $out) = runSync('drivers/win10', [], $trees);
$t->check(
    'target symlink on both nodes: one refusal line per node, and no lftp',
    [
        ' * Not syncing sync path Item (id 7) to node2: ' . $symlinkReason,
        ' * Not syncing sync path Item (id 7) to node3: ' . $symlinkReason,
    ] === refusals($out)
        && [] === $started
);

// ---------------------------------------------------------------------------
// Rule E below the item: lftp `mirror -R` writes through a symlinked folder
// that is already on the target (seen with lftp 4.9.2 and vsftpd 3.0.5).
// Any symlink below the item skips that node.
// ---------------------------------------------------------------------------
$below = [
    'a symlinked folder in the item' => [
        '/images/drivers/win10' => [['sub', 'l', 9]],
    ],
    'a symlinked file in the item' => [
        '/images/drivers/win10' => [['net.inf', 'l', 9]],
    ],
    'a symlinked folder two levels down' => [
        '/images/drivers/win10' => [['sub', 'd', 4096]],
        '/images/drivers/win10/sub' => [['deeper', 'd', 4096]],
        '/images/drivers/win10/sub/deeper' => [['x', 'l', 9]],
    ],
];
foreach ($below as $what => $extra) {
    list($started, $out) = runSync(
        'drivers/win10',
        [],
        ['10.0.0.2' => array_merge($good, $extra), '10.0.0.3' => $good]
    );
    $t->check(
        "target with $what: that node is skipped, the other proceeds",
        node2Refused($symlinkReason) === refusals($out) && onlyNode3($started)
    );
}

// ---------------------------------------------------------------------------
// Rule E fails closed. vsftpd lists `.` for a folder it can read. A folder
// it cannot read (mode 0311) lists as its own line; an error is false.
// ---------------------------------------------------------------------------
$failed = [
    'an unreadable middle folder' => [
        ['/images' => [['drivers', 'd', 4096]], '/images/drivers' => 'unreadable'],
        'The folder /images/drivers cannot be listed.',
    ],
    'a middle folder that lists nothing' => [
        ['/images' => [['drivers', 'd', 4096]], '/images/drivers' => 'empty'],
        'The folder /images/drivers cannot be listed.',
    ],
    'an unreadable item folder' => [
        array_merge($good, ['/images/drivers/win10' => 'unreadable']),
        'The folder /images/drivers/win10 cannot be listed.',
    ],
    'an unreadable folder below the item' => [
        array_merge($good, [
            '/images/drivers/win10' => [['sub', 'd', 4096]],
            '/images/drivers/win10/sub' => 'unreadable',
        ]),
        'The folder /images/drivers/win10/sub cannot be listed.',
    ],
    // A regular file at the last component is walked like a folder for a
    // sync item, and vsftpd lists a file path as its own line, with no `.`.
    // Only a snapin may end on a file (hasSymlinkIn's third argument).
    'a regular file at the last component' => [
        [
            '/images' => [['drivers', 'd', 4096]],
            '/images/drivers' => [['win10', '-', 5]],
            '/images/drivers/win10' => 'unreadable',
        ],
        'The folder /images/drivers/win10 cannot be listed.',
    ],
    'a listing error on the ftppath' => [
        ['/images' => false],
        'The folder /images cannot be listed.',
    ],
    'a listing error on a middle folder' => [
        ['/images' => [['drivers', 'd', 4096]], '/images/drivers' => false],
        'The folder /images/drivers cannot be listed.',
    ],
    // A file whose name holds a newline forges a second line: here a `d`
    // line after the real `l` line for the same name. The later line must
    // not hide the symlink.
    'a name listed twice (a forged line)' => [
        array_merge($good, [
            '/images/drivers/win10' => [['evil', 'l', 10], ['evil', 'd', 4096]],
        ]),
        'The folder /images/drivers/win10 cannot be listed.',
    ],
    // _probeList() drops a leading space, so ` x` and `x` are one key.
    'two names that differ by a leading space' => [
        array_merge($good, [
            '/images/drivers/win10' => [['x', 'd', 4096], [' x', 'd', 4096]],
        ]),
        'The folder /images/drivers/win10 cannot be listed.',
    ],
];
// A folder chain deeper than the walk allows: a loop the listing could not
// show as a symlink ends in a refusal, not in endless recursion.
$deep = $good;
$deepDir = '/images/drivers/win10';
for ($level = 0; $level < 40; $level++) {
    $deep[$deepDir] = [['a', 'd', 4096]];
    $deepDir .= '/a';
}
$failed['a folder chain deeper than 32 levels'] = [
    $deep,
    'The folder /images/drivers/win10' . str_repeat('/a', 33) . ' cannot be listed.',
];
foreach ($failed as $what => list($tree, $reason)) {
    list($started, $out) = runSync(
        'drivers/win10',
        [],
        ['10.0.0.2' => $tree, '10.0.0.3' => $good]
    );
    $t->check(
        "target with $what: that node is skipped with the folder named, the other proceeds",
        node2Refused($reason) === refusals($out) && onlyNode3($started)
    );
}
// Rule D runs again just before lftp starts. Here the master's item folder
// is swapped for a symlink while the compare loop lists the target.
$swapped = false;
list($started, $out) = runSync(
    'drivers/win10',
    [],
    ['10.0.0.2' => $good, '10.0.0.3' => $good],
    [],
    function () use (&$swapped) {
        if ($swapped) {
            return;
        }
        $swapped = true;
        swapToSymlink();
    }
);
restoreSwap();
$t->check(
    'a master folder swapped for a symlink after rule D: no lftp starts',
    $swapped && [] === $started
        && [] !== preg_grep('/A folder in the path drivers\/win10 is a symlink\./', refusals($out))
);
// Rule D on a later pass, in the same long-lived process. The first pass
// leaves the item's real path in PHP's realpath cache; the swap happens in
// another process, which does not clear it.
runSync('drivers/win10', [], ['10.0.0.2' => $good, '10.0.0.3' => $good]);
swapToSymlink();
list($started, $out) = runSync(
    'drivers/win10',
    [],
    ['10.0.0.2' => $good, '10.0.0.3' => $good]
);
restoreSwap();
$t->check(
    'a swap between two passes: rule D reads the file system, not the cache',
    [] === $started
        && 1 === count(preg_grep('/A folder in the path drivers\/win10 is a symlink\./', refusals($out)))
);
list($started, $out, $ftp) = runSync('drivers/win10', [], ['10.0.0.3' => $good]);
$t->check(
    'a folder not there yet on a target ends the probe, and the copy runs',
    [] === refusals($out) && 2 === count($started)
        && ['10.0.0.2 -a /images', '10.0.0.2 -a /images/drivers/win10']
            === array_values(preg_grep('/^10\.0\.0\.2 /', $ftp->listed))
);

// ---------------------------------------------------------------------------
// Rule C on the real path of a target's ftppath (PWD after CWD). vsftpd
// answers PWD with the resolved path.
// ---------------------------------------------------------------------------
list($started, $out) = runSync('tftpboot', [], [], ['10.0.0.2' => ['/images' => '/']]);
$t->check(
    'target /images is a symlink to /: item tftpboot is refused for the real path, the other proceeds',
    [' * Not syncing sync path Item (id 7) to node2: The FTP path of the storage node is /, so the path tftpboot is not synced there.']
        === refusals($out)
        && onlyNode3($started)
);
list($started, $out) = runSync('drivers/win10', [], ['10.0.0.3' => $good], ['10.0.0.2' => ['/images' => '/var/www/html']]);
$t->check(
    'target /images is a symlink into /var/www: refused for the real path',
    node2Refused('The full path /var/www/html/drivers/win10 is /var/www, or a folder above or below it.') === refusals($out)
        && onlyNode3($started)
);
list($started, $out) = runSync('drivers/win10', [], ['10.0.0.3' => $good], ['10.0.0.2' => ['/images' => false]]);
$t->check(
    'target ftppath that cannot be entered: that node is skipped',
    node2Refused('The storage path /images cannot be entered.') === refusals($out)
        && onlyNode3($started)
);
list($started, $out, $ftp) = runSync(
    'drivers/win10',
    [],
    ['10.0.0.2' => ['/mnt/store/images' => [['drivers', 'd', 4096]]], '10.0.0.3' => $good],
    ['10.0.0.2' => ['/images' => '/mnt/store/images']]
);
$t->check(
    'target /images -> /mnt/store/images: syncs, probed and copied on the real path',
    [] === refusals($out) && 2 === count($started)
        && false !== strpos($started[0], '"/mnt/store/images/drivers/win10";')
        && '10.0.0.2 -a /mnt/store/images' === ($ftp->listed[0] ?? '')
);

// ---------------------------------------------------------------------------
// Rule C on a target's ftppath text, before any connection.
// ---------------------------------------------------------------------------
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/']);
$t->check(
    'target ftppath /: one refusal line, the reason is the FTP path',
    node2Refused('The FTP path of the storage node is /, so the path drivers/win10 is not synced there.') === refusals($out)
);
$t->check(
    'target ftppath /: that node is never connected; the other node gets lftp',
    ['10.0.0.3'] === $ftp->connected && onlyNode3($started)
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
        node2Refused('The storage path ' . $tpath . ' has a .. folder.') === refusals($out)
            && ['10.0.0.3'] === $ftp->connected
            && onlyNode3($started)
    );
}
list($started, $out, $ftp) = runSync('drivers/win10', [2 => '/./etc/.']);
$t->check(
    'target ftppath /./etc/.: resolves to /etc and is refused, never connected',
    node2Refused('The full path /etc/drivers/win10 is /etc, or a folder above or below it.') === refusals($out)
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
    1 === count(preg_grep('/: A folder in the path linked is a symlink\.$/', refusals($out)))
        && [] === $started
);

// ---------------------------------------------------------------------------
// Regression: the built-in items mirror exactly as before. The lftp command
// differs from the original command only by the reserved pool alias exclusion.
// ---------------------------------------------------------------------------
foreach ([
    'postdownloadscripts' => 'fog.postdownload',
    'dev/postinitscripts' => 'fog.postinit',
] as $path => $entry) {
    list($started, $out) = runSync($path);
    // The transfer log name now holds the item kind (the shared process
    // table, #2336); the rest is as recorded from origin/dev-branch
    // 8e43e293f, the code before #2336.
    $logname = 'x.syncpath.Item.transfer.node%d.log';
    $cmd = function ($n) use ($path, $rmftp, $logname) {
        $log = sprintf($logname, $n);
        // #2366: lftp starts through setpriv, as the (stub) storage account.
        // #2392: the argv ends at lftp. The login and the script go on
        // stdin, which the stub appends after a newline.
        return '/usr/bin/setpriv --reuid=4242 --regid=4343 --init-groups -- lftp'
            . "\n" . 'open -u "u,p" -p 21 "10.0.0.' . $n . '"' . "\n"
            . 'set xfer:log 1; set xfer:log-file "' . $log . '";'
            . 'set ftp:list-options -a;set ftp:use-utf8 no;set net:max-retries 10;'
            . 'set net:timeout 30; mirror -c --parallel=20 -R '
            . '--ignore-time -vvv --exclude ".srvprivate" '
            . '--exclude "(^|/)[.]fog-pools-[^/]*(/|$)" '
            . '--exclude "(^|/)([.]fog-store-id|[.]fog-store-id[.]copy)/?$" '
            . '--no-symlinks --exclude-glob "*.key" '
            . '"' . $rmftp . '/' . $path . '" "/images/' . $path . '";exit' . "\n";
    };
    $t->check(
        "$path: no refusal, and lftp starts for both nodes",
        [] === refusals($out) && 2 === count($started)
    );
    $t->check(
        "$path: the built-in lftp command includes the reserved alias exclusion",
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
