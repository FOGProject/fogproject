<?php
/**
 * replicateItems() refuses a snapin that leaves its folder (#2336, step 4).
 *
 * A snapin is one file in a node's snapin folder, and lftp copies it as
 * root. So every pass checks the row and both folders again, as it does for a
 * sync item:
 *  - rule A: the file is one plain name (SyncPathRules::snapinFileRefusal()),
 *    so a database edit to ../../tftpboot/ipxe.efi is refused;
 *  - rule D: on the master the real path is snapinpath/file, so a symlink in
 *    the folder (x.exe -> /etc/shadow) is refused, and lftp gets the real
 *    folder. It runs again just before lftp starts;
 *  - rule C: on each target the snapinpath, as text and as its real path
 *    over FTP, passes SyncPathRules::snapinBaseRefusal();
 *  - rule E: on each target the file is not a symlink, and the listing can
 *    be proven (FOGFTP::hasSymlinkIn()).
 * A refusal on the master writes one log line for the snapin. A refusal on a
 * target writes one line that names the node, and skips only that node. No
 * refusal starts lftp.
 *
 * This runs the REAL replicateItems() and the real FOGFTP probes, lifted by
 * tests/lib/replicate-items-harness.php. Only the outside world is stubbed.
 * The master's folders are real directories and real symlinks, and the swap
 * runs in another process (PHP's own rename() and symlink() clear the
 * realpath cache, so an in-process swap would not test the cache).
 *
 * Usage: php tests/replicate-items-snapins-refused.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-snapins-refused');

ReplicateItemsHarness::load(
    // The members are those of replicate-items-sync-paths-refused.test.php.
    // A path that is a file lists as vsftpd lists it: 'unreadable' answers
    // one line and no `.`.
    "    public \$trees = [];\n"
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
    . "    public \$onList = null;\n"
    . "    public function rawlist(\$arg) {\n"
    . "        if (\$this->onList) { (\$this->onList)(\$arg); }\n"
    . "        \$this->listed[] = \$this->host . ' ' . \$arg;\n"
    . "        \$path = 0 === strpos(\$arg, '-a ') ? substr(\$arg, 3) : \$arg;\n"
    . "        \$entries = \$this->trees[\$this->host][\$path] ?? [];\n"
    . "        if (false === \$entries) { return false; }\n"
    . "        if ('empty' === \$entries) { return []; }\n"
    . "        if ('unreadable' === \$entries) {\n"
    . "            return [sprintf('-rw-r--r--    1 1000     1000           10 Dec 03 00:56 %s', basename(\$path))];\n"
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

// The master side: a small tree in the system temp directory.
$work = sys_get_temp_dir() . '/fog-risn-' . getmypid();
$msn = $work . '/m/snaps';
foreach ([$msn, $msn . '/adir', $work . '/outside'] as $d) {
    if (!is_dir($d) && !mkdir($d, 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
        exit(1);
    }
}
file_put_contents($msn . '/setup.exe', 'x');
file_put_contents($msn . '/a.exe', 'x');
file_put_contents($msn . '/a+b(1).exe', 'x');
// A file name that holds a newline: lftp would split its script there.
file_put_contents($msn . "/x\nstart", 'x');
// The master's image folder, for the image run below.
@mkdir($work . '/m/ftp/img', 0777, true);
file_put_contents($work . '/m/ftp/img/d1', 'x');
file_put_contents($work . '/outside/secret', 'x');
file_put_contents($work . '/m/x', 'x');
// A symlink in the snapin folder, as the storage account could leave.
symlink($work . '/outside/secret', $msn . '/evil.exe');
// A snapinpath that is itself a symlink: allowed on the master.
symlink($msn, $work . '/m/snaplink');
$rmsn = realpath($msn);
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

/**
 * Swap the master's setup.exe for a symlink, in another process.
 *
 * @return void
 */
function swapToSymlink()
{
    global $msn, $work;
    shell_exec(
        'mv ' . escapeshellarg($msn . '/setup.exe')
        . ' ' . escapeshellarg($msn . '/setup.exe.bak')
        . ' && ln -s ' . escapeshellarg($work . '/outside/secret')
        . ' ' . escapeshellarg($msn . '/setup.exe')
    );
}

/**
 * Undo swapToSymlink(), only if the swap happened.
 *
 * @return void
 */
function restoreSwap()
{
    global $msn;
    if (is_link($msn . '/setup.exe')) {
        unlink($msn . '/setup.exe');
        rename($msn . '/setup.exe.bak', $msn . '/setup.exe');
    }
}

/**
 * Runs the real method for one snapin, with one master and two targets.
 *
 * @param string $file   The stored snapin file.
 * @param array  $paths  The snapinpath by node id: 1 the master, 2 and 3 the
 *                       targets.
 * @param array  $trees  The target trees by host, see the Ftp stub.
 * @param array  $real   The target PWD answers by host, see the Ftp stub.
 * @param mixed  $onList A callable run on each listing, or null.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runSnapin($file, $paths = [], $trees = [], $real = [], $onList = null, $snapName = 'App')
{
    global $msn;
    $mk = function ($id, $master, $snap) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => '/images', 'snapinpath' => $snap
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $paths[1] ?? $msn),
        2 => $mk(2, false, $paths[2] ?? '/opt/fog/snapins'),
        3 => $mk(3, false, $paths[3] ?? '/opt/fog/snapins'),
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
    $item = new \FOGTest\Item('Snapin', [
        'id' => 3, 'name' => $snapName, 'file' => $file, 'storagegroups' => [1]
    ]);
    try {
        @$svc->replicateItems(1, 1, $item, false, false);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

/**
 * Runs the real method for one image, with one master and two targets.
 *
 * @param string $imageName The image name.
 *
 * @return array [started lftp commands, log lines]
 */
function runImage($imageName)
{
    global $work;
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => '/opt/fog/snapins'
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $work . '/m/ftp'),
        2 => $mk(2, false, '/images'),
        3 => $mk(3, false, '/images'),
    ];
    \FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    $svc = new \FOGTest\Svc();
    $item = new \FOGTest\Item('Image', [
        'id' => 4, 'name' => $imageName, 'path' => 'img', 'storagegroups' => [1]
    ]);
    try {
        @$svc->replicateItems(1, 1, $item, false, false);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out];
}

/**
 * The refusal lines of a run.
 *
 * @param array $out The log lines.
 *
 * @return array
 */
function snapRefusals($out)
{
    return array_values(preg_grep('/^ \* Not syncing snapin /', $out));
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
$good = ['/opt/fog/snapins' => []];
$goodTrees = ['10.0.0.2' => $good, '10.0.0.3' => $good];
$swapReason = 'The snapin file setup.exe is a symlink, or a folder in its path is.';

// ---------------------------------------------------------------------------
// A normal snapin still reaches lftp, with the master's real folder.
// ---------------------------------------------------------------------------
list($started, $out) = runSnapin('setup.exe', [], $goodTrees);
$t->check(
    'a normal snapin: no refusal, and lftp starts for both nodes',
    [] === snapRefusals($out) && 2 === count($started)
);
$t->check(
    'a normal snapin: lftp sends the one file from the master real folder to the node snapin path',
    1 <= count($started)
        // lftp reads -i as an unanchored regex, so the name is anchored and
        // escaped (the script text doubles the backslash for lftp). lftp
        // writes a name that starts with ~ as ./~name.
        && false !== strpos(
            $started[0],
            'mirror -c --parallel=20 -R -i "^(\\\\./)?setup\\\\.exe$" --ignore-time -vvv --exclude ".srvprivate" '
                . '--exclude "(^|/)[.]fog-pools-[^/]*(/|$)" --exclude "(^|/)([.]fog-store-id|[.]fog-store-id[.]copy)/?$" --no-symlinks "'
        )
        && false !== strpos($started[0], '"' . $rmsn . '" "/opt/fog/snapins";exit')
);
list($started, $out) = runSnapin('setup.exe', [1 => $work . '/m/snaplink'], $goodTrees);
$t->check(
    'a master snapinpath that is a symlink: allowed, and lftp gets the real folder',
    [] === snapRefusals($out) && 2 === count($started)
        && false !== strpos($started[0], '"' . $rmsn . '" "')
        && false === strpos($started[0], 'snaplink')
);
// A target snapin path that is a link to a real store still syncs, and lftp
// writes to the real path.
list($started, $out, $ftp) = runSnapin(
    'setup.exe',
    [],
    ['10.0.0.2' => ['/mnt/store/snaps' => []], '10.0.0.3' => $good],
    ['10.0.0.2' => ['/opt/fog/snapins' => '/mnt/store/snaps']]
);
$t->check(
    'a target snapin path linked to /mnt/store/snaps: copied to the real path',
    [] === snapRefusals($out) && 2 === count($started)
        && false !== strpos($started[0], '"/mnt/store/snaps";exit')
);
// The file is already on the target as a regular file: the walk ends there.
// vsftpd lists a file path as its own line with no `.`, so a walk below the
// file would fail closed and wrongly skip the node.
list($started, $out) = runSnapin(
    'setup.exe',
    [],
    [
        '10.0.0.2' => [
            '/opt/fog/snapins' => [['setup.exe', '-', 1]],
            '/opt/fog/snapins/setup.exe' => 'unreadable',
        ],
        '10.0.0.3' => $good,
    ]
);
$t->check(
    'a regular file already on the target: the node is not skipped',
    [] === snapRefusals($out) && 2 === count($started)
);

// ---------------------------------------------------------------------------
// Rule A and D on the master: refused before any node.
// ---------------------------------------------------------------------------
$master = [
    'evil.exe' => 'The snapin file evil.exe is a symlink, or a folder in its path is.',
    '../x' => 'The snapin file name ../x has a / or a backslash.',
    '../../tftpboot/ipxe.efi' => 'The snapin file name ../../tftpboot/ipxe.efi has a / or a backslash.',
    '..' => 'The snapin file name .. is a folder, not a file.',
    '' => 'The snapin file name is empty.',
    'adir' => 'The snapin file adir is not a regular file.',
];
foreach ($master as $file => $reason) {
    list($started, $out, $ftp) = runSnapin((string)$file, [], $goodTrees);
    $want = ' * Not syncing snapin App (id 3): ' . $reason;
    $t->check(
        sprintf('master file %s: one log line, %s', json_encode((string)$file), $reason),
        [$want] === snapRefusals($out)
    );
    $t->check(
        sprintf('master file %s: no lftp, no FTP connection, no listing', json_encode((string)$file)),
        [] === $started && [] === $ftp->connected && [] === $ftp->listed
    );
}
$t->check(
    'the master path under test is real: ../x resolves to a file',
    is_file($msn . '/../x')
);
// A master snapinpath that is a system folder is refused for its real path.
list($started, $out, $ftp) = runSnapin('passwd', [1 => '/etc'], $goodTrees);
$t->check(
    'master snapinpath /etc: refused, no connection, no lftp',
    [' * Not syncing snapin App (id 3): The snapin path /etc is /etc, or a folder above or below it.']
        === snapRefusals($out)
        && [] === $started && [] === $ftp->connected
);

// ---------------------------------------------------------------------------
// Rule E: a symlink on a target skips that node; the other gets its copy.
// ---------------------------------------------------------------------------
list($started, $out, $ftp) = runSnapin(
    'setup.exe',
    [],
    [
        '10.0.0.2' => ['/opt/fog/snapins' => [['setup.exe', 'l', 7]]],
        '10.0.0.3' => $good,
    ]
);
$t->check(
    'target symlink at the file: one refusal line names the node',
    [' * Not syncing snapin App (id 3) to node2: The snapin file setup.exe on the target is a symlink.']
        === snapRefusals($out)
);
$t->check('target symlink at the file: only the other node gets lftp', onlyNode3($started));
// The probe drops a leading space of each name, so it must find this one.
file_put_contents($msn . '/ lead.exe', 'x');
list($started, $out) = runSnapin(
    ' lead.exe',
    [],
    [
        '10.0.0.2' => ['/opt/fog/snapins' => [[' lead.exe', 'l', 7]]],
        '10.0.0.3' => $good,
    ]
);
$t->check(
    'target symlink whose name starts with a space: that node is skipped, the other proceeds',
    [' * Not syncing snapin App (id 3) to node2: The snapin file  lead.exe on the target is a symlink.']
        === snapRefusals($out) && onlyNode3($started)
);
// A listing that cannot be proven skips the node too.
foreach ([
    'an unreadable snapin folder' => [
        ['/opt/fog/snapins' => 'unreadable'],
        'The folder /opt/fog/snapins cannot be listed.',
    ],
    'a listing error' => [
        ['/opt/fog/snapins' => false],
        'The folder /opt/fog/snapins cannot be listed.',
    ],
    'a name listed twice' => [
        ['/opt/fog/snapins' => [['setup.exe', 'l', 1], ['setup.exe', 'd', 4096]]],
        'The folder /opt/fog/snapins cannot be listed.',
    ],
] as $what => list($tree, $reason)) {
    list($started, $out) = runSnapin(
        'setup.exe',
        [],
        ['10.0.0.2' => $tree, '10.0.0.3' => $good]
    );
    $t->check(
        "target with $what: that node is skipped, the other proceeds",
        [' * Not syncing snapin App (id 3) to node2: ' . $reason] === snapRefusals($out)
            && onlyNode3($started)
    );
}

// ---------------------------------------------------------------------------
// Rule C on a target's snapinpath: the text, then the real path.
// ---------------------------------------------------------------------------
list($started, $out, $ftp) = runSnapin('setup.exe', [2 => '/etc/snaps'], $goodTrees);
$t->check(
    'target snapinpath /etc/snaps: refused before any connection, the other node proceeds',
    [' * Not syncing snapin App (id 3) to node2: The snapin path /etc/snaps is /etc, or a folder above or below it.']
        === snapRefusals($out)
        && ['10.0.0.3'] === $ftp->connected && onlyNode3($started)
);
list($started, $out, $ftp) = runSnapin('setup.exe', [2 => '/opt/fog/../../etc'], $goodTrees);
$t->check(
    'target snapinpath with a .. folder: refused before any connection',
    [' * Not syncing snapin App (id 3) to node2: The snapin path /opt/fog/../../etc has a .. folder.']
        === snapRefusals($out)
        && ['10.0.0.3'] === $ftp->connected
);
list($started, $out) = runSnapin(
    'setup.exe',
    [],
    $goodTrees,
    ['10.0.0.2' => ['/opt/fog/snapins' => '/etc']]
);
$t->check(
    'target snapinpath linked to /etc: refused for the real path',
    [' * Not syncing snapin App (id 3) to node2: The snapin path /etc is /etc, or a folder above or below it.']
        === snapRefusals($out)
        && onlyNode3($started)
);
list($started, $out) = runSnapin(
    'setup.exe',
    [],
    $goodTrees,
    ['10.0.0.2' => ['/opt/fog/snapins' => false]]
);
$t->check(
    'target snapinpath that cannot be entered: that node is skipped',
    [' * Not syncing snapin App (id 3) to node2: The snapin path /opt/fog/snapins cannot be entered.']
        === snapRefusals($out)
        && onlyNode3($started)
);

// ---------------------------------------------------------------------------
// Rule D again, just before lftp starts: the file is swapped for a symlink
// while the node is probed, by another process.
// ---------------------------------------------------------------------------
$swapped = false;
list($started, $out) = runSnapin(
    'setup.exe',
    [],
    $goodTrees,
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
    'a master file swapped for a symlink after rule D: no lftp starts',
    $swapped && [] === $started
        && [] !== preg_grep('/is a symlink, or a folder in its path is\.$/', snapRefusals($out))
);
// Rule D on a later pass in the same process: the first pass leaves the real
// path in PHP's realpath cache, and another process swaps the file.
runSnapin('setup.exe', [], $goodTrees);
swapToSymlink();
list($started, $out) = runSnapin('setup.exe', [], $goodTrees);
restoreSwap();
$t->check(
    'a swap between two passes: rule D reads the file system, not the cache',
    [] === $started
        && [' * Not syncing snapin App (id 3): ' . $swapReason] === snapRefusals($out)
);
list($started, $out) = runSnapin('setup.exe', [], $goodTrees);
$t->check(
    'after the swap is undone the snapin syncs again',
    [] === snapRefusals($out) && 2 === count($started)
);

// ---------------------------------------------------------------------------
// The -i filter is an anchored, escaped regex, and --no-symlinks is set.
// lftp reads -i as an unanchored regex, so setup.exe would also send
// mysetup.exe.bak.
// ---------------------------------------------------------------------------
list($started, $out) = runSnapin('a.exe', [], $goodTrees);
$t->check(
    'snapin a.exe: lftp carries the anchored pattern ^(\\./)?a\\.exe$ and --no-symlinks',
    [] === snapRefusals($out) && 2 === count($started)
        && false !== strpos($started[0], ' -i "^(\\\\./)?a\\\\.exe$" ')
        && false !== strpos($started[0], '--no-symlinks ')
);
list($started, $out) = runSnapin('a+b(1).exe', [], $goodTrees);
$t->check(
    'snapin a+b(1).exe: every regex metacharacter is escaped',
    2 === count($started)
        && false !== strpos($started[0], ' -i "^(\\\\./)?a\\\\+b\\\\(1\\\\)\\\\.exe$" ')
);
list($started, $out) = runImage('Img');
$t->check(
    'an image run still starts lftp with no -i filter and no --no-symlinks',
    2 === count($started)
        && false === strpos($started[0], ' -i ')
        && false === strpos($started[0], '--no-symlinks')
);

// ---------------------------------------------------------------------------
// A control character never reaches the lftp script: lftp splits it at a
// newline, even inside quotes, and `!cmd` runs a command as root.
// ---------------------------------------------------------------------------
$nl = "x\nstart";
list($started, $out, $ftp) = runSnapin($nl, [], $goodTrees);
$t->check(
    'a snapin file with a newline: refused on the master, shown escaped, no lftp',
    [' * Not syncing snapin App (id 3): The snapin file name x\\nstart has a control character.']
        === snapRefusals($out)
        && [] === $started && [] === $ftp->connected
);
list($started, $out) = runSnapin('setup.exe', [], $goodTrees, [], null, "App\n!echo INJECTED #");
$t->check(
    'a snapin name with a newline: no lftp starts, one refusal per node, shown escaped',
    [] === $started
        && 2 === count(preg_grep(
            '/^ \* Not syncing Snapin App\\\\n!echo INJECTED # to node[23]: A value in the lftp command has a control character, so it is not sent\.$/',
            $out
        ))
);
list($started, $out) = runImage("Img\n!echo INJECTED #");
$t->check(
    'an image name with a newline: no lftp starts, one refusal per node, shown escaped',
    [] === $started
        && 2 === count(preg_grep(
            '/^ \* Not syncing Image Img\\\\n!echo INJECTED # to node[23]: A value in the lftp command has a control character, so it is not sent\.$/',
            $out
        ))
);
// A newline in the name must not forge a log line: the Name line and the
// refusal line show it escaped.
list($started, $out) = runSnapin('evil.exe', [], $goodTrees, [], null, "App\n * FORGED");
$t->check(
    'a snapin name with a newline: no log line holds a raw newline, and the name is shown escaped',
    [] === preg_grep('/[\r\n]/', $out)
        && [' | Snapin Name: App\\n * FORGED'] === array_values(preg_grep('/^ \| Snapin Name: /', $out))
        && [' * Not syncing snapin App\\n * FORGED (id 3): The snapin file evil.exe is a symlink, or a folder in its path is.']
            === snapRefusals($out)
);
// A node field can hold a newline too. The refusal reason quotes it, so the
// reason is escaped as well.
list($started, $out) = runSnapin('setup.exe', [2 => "/etc/x\n * FORGED"], $goodTrees);
$t->check(
    'a node snapin path with a newline: no log line holds a raw newline',
    [] === preg_grep('/[\r\n]/', $out)
        && 1 === count(preg_grep('/to node2: .*\\\\n \* FORGED/', $out))
);
$quote = new \ReflectionMethod(\FOGTest\Svc::class, '_lftpQuote');
$quote->setAccessible(true);
foreach (["a\nb", "a\rb", "a\x7fb", "a\0b", "a\x1bb"] as $value) {
    $threw = false;
    try {
        $quote->invoke(null, $value);
    } catch (\InvalidArgumentException $e) {
        $threw = 'A value in the lftp command has a control character, so it is not sent.' === $e->getMessage();
    }
    $t->check(sprintf('_lftpQuote(%s) throws', json_encode($value)), $threw);
}
$t->check(
    '_lftpQuote() still quotes a plain value, a space, a quote and a backslash',
    '"a b\\"c\\\\d" ' === $quote->invoke(null, 'a b"c\\d') . ' '
);

$t->finish();
