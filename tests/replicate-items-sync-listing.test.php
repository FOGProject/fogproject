<?php
/**
 * What replicateItems() lists and sends for a sync item (#2336 step 1).
 *
 * A sync path is a folder of hidden files (ssl/CA holds only dotfiles) that
 * can hold symlinks into /opt/fog/pki and key files. For a sync item only:
 *  - the local and the remote listing include hidden files (`LIST -a`);
 *  - a symlink on the master is never listed and never entered;
 *  - a symlink on the target, anywhere in or below the item, skips that
 *    node (rule E): lftp would write through it. FOGFTP::listrecursive()
 *    still never lists one;
 *  - a *.key file and a .srvprivate path are left out of both listings, as
 *    the lftp options leave them out, so such a file is never "missing" on
 *    the target for ever;
 *  - lftp gets --no-symlinks and --exclude-glob "*.key";
 *  - a sync path that is itself a symlink, a key file or a plain file is
 *    refused (#2336, rules A and D).
 * An image keeps the plain listing and its lftp options.
 *
 * This runs the REAL replicateItems(), syncLocalFiles() and the FOGFTP
 * listing and probe methods, lifted out of the shipped files by
 * tests/lib/replicate-items-harness.php. Only the outside world is stubbed:
 * the FTP connection (its rawlist() answers in the shapes vsftpd gives for
 * `LIST -a`, with `.`, `..`, directory and symlink lines), the HTTP probes,
 * the route lookups and the lftp launch. The master's folders are real
 * directories with real symlinks.
 *
 * Usage: php tests/replicate-items-sync-listing.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/replicate-items-harness.php';

FogTestHarness::boot('replicate-items-sync-listing');

ReplicateItemsHarness::load(
    // The target's tree: folder (relative to $root) => [[name, type, size]].
    // Type - is a file, d a directory, l a symlink.
    "    public \$tree = [];\n"
    . "    public \$root = '';\n"
    . "    public \$listArgs = [];\n"
    . "    public \$_link;\n"
    . "    public \$cwd = '';\n"
    . "    public function connect() { \$this->_link = \$this; return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public \$deleted = [];\n"
    . "    public function delete(\$p) { \$this->deleted[] = \$p; }\n"
    // No folder of this target is a symlink: PWD reads back the path.
    . "    public function chdirStub(\$p) { \$this->cwd = \$p; return true; }\n"
    . "    public function pwdStub() { return \$this->cwd; }\n"
    // What vsftpd answers: `.` and `..` and hidden names only for -a, and a
    // symlink line is `name -> target`.
    . "    public function rawlist(\$arg) {\n"
    . "        \$this->listArgs[] = \$arg;\n"
    . "        \$all = 0 === strpos(\$arg, '-a ');\n"
    . "        \$path = \$all ? substr(\$arg, 3) : \$arg;\n"
    . "        \$rel = ltrim(substr(\$path, strlen(\$this->root)), '/');\n"
    . "        \$entries = \$this->tree[\$rel] ?? [];\n"
    // A folder above the item root (the symlink probe lists those) holds the
    // next folder of the root, as a real directory.
    . "        if (0 === strpos(\$this->root, \$path . '/')) {\n"
    . "            \$next = explode('/', substr(\$this->root, strlen(\$path) + 1))[0];\n"
    . "            \$entries = [[\$next, 'd', 4096]];\n"
    . "        }\n"
    . "        if (\$all) {\n"
    . "            array_unshift(\$entries, ['.', 'd', 4096], ['..', 'd', 4096]);\n"
    . "        }\n"
    . "        \$perms = ['-' => '-rw-r--r--', 'd' => 'drwxr-xr-x', 'l' => 'lrwxrwxrwx'];\n"
    . "        \$lines = [];\n"
    . "        foreach (\$entries as \$e) {\n"
    . "            if (!\$all && '.' === \$e[0][0]) { continue; }\n"
    . "            \$shown = 'l' === \$e[1] ? \$e[0] . ' -> /opt/fog/pki/elsewhere' : \$e[0];\n"
    . "            \$lines[] = sprintf('%s    1 0        0        %8d Dec 02 12:00 %s', \$perms[\$e[1]], \$e[2], \$shown);\n"
    . "        }\n"
    . "        return \$lines;\n"
    . "    }\n"
);

// The master's tree, as the installer leaves ssl/CA: every name is a
// dotfile, and the Web CA key is a symlink into the pki tree.
$work = sys_get_temp_dir() . '/fog-risl-' . getmypid();
$dirs = [
    'mftp' => $work . '/m-ftp',
    'tftp' => $work . '/t-ftp',
    'msnap' => $work . '/m-snap',
    'tsnap' => $work . '/t-snap',
];
foreach ([
    '/m-ftp/ssl/CA/sub', '/m-ftp/img', '/elsewhere',
    '/m-ftp/full', '/m-ftp/bare/void', '/m-ftp/stale/mnt',
] as $d) {
    if (!is_dir($work . $d) && !mkdir($work . $d, 0777, true)) {
        fwrite(STDERR, "cannot create $work$d\n");
        exit(1);
    }
}
$ca = $work . '/m-ftp/ssl/CA';
file_put_contents($ca . '/.fogCA.pem', 'x');
file_put_contents($ca . '/x.key', 'x');
file_put_contents($ca . '/.srvprivate.crt', 'x');
file_put_contents($ca . '/.fog-store-id', 'x');
file_put_contents($ca . '/.fog-store-id.copy', 'x');
file_put_contents($ca . '/sub/.sub.pem', 'x');
file_put_contents($ca . '/sub/y.key', 'x');
file_put_contents($work . '/m-ftp/full/a', 'x');
file_put_contents($work . '/m-ftp/stale/a', 'x');
// A folder that cannot be read. root reads everything, so it is skipped there.
$isRoot = 0 === posix_geteuid();
if (!$isRoot) {
    mkdir($ca . '/sub/locked');
    file_put_contents($ca . '/sub/locked/.hidden.pem', 'x');
    chmod($ca . '/sub/locked', 0000);
    // A folder that lists its names and answers nothing about them, as a
    // mount that is gone does.
    mkdir($work . '/m-ftp/stale/mnt/share');
    chmod($work . '/m-ftp/stale/mnt', 0444);
}
file_put_contents($work . '/elsewhere/outside.key', 'secret');
file_put_contents($work . '/elsewhere/outside.pem', 'x');
file_put_contents($work . '/elsewhere/inner.pem', 'x');
// A key symlink, a non-key file symlink and a symlinked directory.
symlink($work . '/elsewhere/outside.key', $ca . '/.fogWebCA.key');
symlink($work . '/elsewhere/outside.pem', $ca . '/.fogWebCA.pem');
symlink($work . '/elsewhere', $ca . '/linkdir');
// Sync paths that are one file, and one that is a symlink.
file_put_contents($work . '/m-ftp/ssl/plain.pem', 'x');
file_put_contents($work . '/m-ftp/ssl/solo.key', 'x');
symlink($work . '/elsewhere/outside.pem', $work . '/m-ftp/ssl/link.pem');
// An image folder with a dotfile and a symlink.
file_put_contents($work . '/m-ftp/img/i.img', 'x');
file_put_contents($work . '/m-ftp/img/.hidden', 'x');
symlink($work . '/elsewhere/outside.pem', $work . '/m-ftp/img/ln.img');
register_shutdown_function(function () use ($work, $ca) {
    @chmod($ca . '/sub/locked', 0755);
    @chmod($work . '/m-ftp/stale/mnt', 0755);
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
 * Runs the real method for one item.
 *
 * @param object $item The item.
 * @param array  $tree The target's tree, see the Ftp stub.
 * @param bool   $delete The item's "delete on target" option.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runItem($item, $tree = [], $delete = false)
{
    global $dirs;
    $mk = function ($id, $master, $ftp, $snap) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $snap
        ];
    };
    \FOGTest\Route::$nodes = [
        1 => $mk(1, true, $dirs['mftp'], $dirs['msnap']),
        2 => $mk(2, false, $dirs['tftp'], $dirs['tsnap'])
    ];
    $ftp = new \FOGTest\Ftp();
    $ftp->tree = $tree;
    $ftp->root = $dirs['tftp'] . '/' . $item->get('path');
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = new \FOGTest\Svc();
    \FOGTest\Svc::$syncCalls = 0;
    try {
        @$svc->replicateItems(1, 1, $item, false, $delete);
    } catch (\Throwable $e) {
        \FOGTest\Svc::$out[] = 'EXCEPTION: ' . $e->getMessage();
    }
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

/**
 * The names a run reported as missing on the target.
 *
 * @param array $out The log lines.
 *
 * @return array The file names, sorted.
 */
function missing($out)
{
    $names = [];
    foreach ($out as $l) {
        if (preg_match('/File does not exist (.*)\(node2\)/', $l, $m)) {
            $names[] = $m[1];
        }
    }
    sort($names);
    return $names;
}

$t = new FogChecks();
$sp = function ($path) {
    return new \FOGTest\Item('SyncPath', [
        'name' => $path, 'path' => $path, 'storagegroups' => [1, 2]
    ]);
};

// ---------------------------------------------------------------------------
// ssl/CA against an empty target: only the two real, non-excluded files are
// missing, and the transfer runs (it never did: the listings were empty).
// ---------------------------------------------------------------------------
list($started, $out, $ftp) = runItem($sp('ssl/CA'));
$t->check(
    'ssl/CA: the hidden files are listed as missing and the transfer runs',
    1 === count($started)
        && ['.fogCA.pem', 'sub/.sub.pem'] === missing($out)
);
if ($isRoot) {
    echo "note: running as root, so the unreadable-folder check is skipped\n";
} else {
    $t->check(
        'ssl/CA: an unreadable folder is logged once and ends the walk, no runaway recursion',
        [] === preg_grep('/^EXCEPTION/', $out)
            && 1 === count(preg_grep('/Cannot read the folder .*sub\/locked/', $out))
    );
}
$t->check(
    'ssl/CA: a non-key file symlink is never listed',
    !in_array('.fogWebCA.pem', missing($out), true)
);
$t->check(
    'ssl/CA: a symlinked directory is never listed and never entered',
    [] === preg_grep('/linkdir|inner\.pem/', $out)
);
$t->check(
    'ssl/CA: the key symlink and a regular *.key file are never listed',
    [] === preg_grep('/\.key/', array_filter($out, function ($l) {
        return false !== strpos($l, 'File does not exist');
    }))
);
$t->check(
    'ssl/CA: a .srvprivate file is never listed, as lftp excludes it',
    [] === preg_grep('/srvprivate/', array_filter($out, function ($l) {
        return false !== strpos($l, 'File does not exist');
    }))
);
$script = $started[0] ?? '';
$t->check(
    'ssl/CA: the ID file of an image store is never listed, and lftp excludes it',
    [] === preg_grep('/File does not exist.*fog-store-id/', $out)
        && false !== strpos($script, '--exclude "(^|/)([.]fog-store-id|[.]fog-store-id[.]copy)/?$"')
);
$t->check(
    'ssl/CA: lftp gets --no-symlinks, --exclude-glob "*.key" and --exclude ".srvprivate"',
    false !== strpos($script, '--no-symlinks --exclude-glob "*.key"')
        && false !== strpos($script, '--exclude ".srvprivate"')
);

$t->check(
    'the lftp --exclude is the regex the listings skip (SyncPath::EXCLUDED_REGEX)',
    false !== strpos($script, '--exclude "' . \FOG\Items\SyncPath::EXCLUDED_REGEX . '"')
);

// ---------------------------------------------------------------------------
// ssl/CA against a target that holds files the copy leaves out. Only the two
// real files compare; nothing else is listed as missing or as only on the
// target.
// ---------------------------------------------------------------------------
$tree = [
    '' => [
        ['.fogCA.pem', '-', 99],
        ['old.key', '-', 5],
        ['.srvprivate.crt', '-', 5],
        // The ID of an image store (#4177), on this node too.
        ['.fog-store-id', '-', 32],
        ['.fog-store-id.copy', '-', 32],
        ['sub', 'd', 4096],
    ],
    'sub' => [
        ['.sub.pem', '-', 99],
        ['y.key', '-', 5],
    ],
];
list($started, $out, $ftp) = runItem($sp('ssl/CA'), $tree);
// The compare lines only: the CMD line names --exclude ".srvprivate".
$seen = implode("\n", preg_grep('/^  # /', $out));
$t->check(
    'ssl/CA: the probe, then the remote listing, ask for hidden files and enter the real directory',
    [
        // The symlink probe of each folder of the path and below it.
        '-a ' . $dirs['tftp'],
        '-a ' . $dirs['tftp'] . '/ssl',
        '-a ' . $dirs['tftp'] . '/ssl/CA',
        '-a ' . $dirs['tftp'] . '/ssl/CA/sub',
        // The listing the compare reads.
        '-a ' . $dirs['tftp'] . '/ssl/CA',
        '-a ' . $dirs['tftp'] . '/ssl/CA/sub'
    ] === $ftp->listArgs
);
$t->check(
    'ssl/CA: a remote *.key file and a remote .srvprivate file are never listed',
    false === strpos($seen, 'old.key') && false === strpos($seen, 'y.key')
        && false === strpos($seen, 'srvprivate') && false === strpos($seen, 'fog-store-id')
);
$t->check(
    'ssl/CA: the two real files are compared and nothing is missing',
    [] === missing($out)
        && 2 === count(preg_grep('/File size mismatch/', $out))
);

// ---------------------------------------------------------------------------
// "Delete on target": a normal delete still replicates. A source that cannot
// be read in full, or holds no file, deletes nothing.
// ---------------------------------------------------------------------------
$gone = function ($ftp, $item) use ($dirs) {
    $names = [];
    foreach ($ftp->deleted as $path) {
        $names[] = substr($path, strlen($dirs['tftp'] . "/$item/"));
    }
    sort($names);
    return $names;
};
$state = function () {
    return end(\FOGTest\SyncStateManager::$rows);
};
// Every target size reads 99, so the same-named file is always replaced.
$target = [
    '' => [['a', '-', 99], ['b', '-', 5], ['old', 'd', 4096]],
    'old' => [['x', '-', 5]],
];
list($started, $out, $ftp) = runItem($sp('full'), $target, true);
$t->check(
    'delete on: a deleted file and a deleted subfolder replicate while other files remain',
    ['a', 'b', 'old/x'] === $gone($ftp, 'full') && 1 === count($started)
);
foreach ([true, false] as $delete) {
    $on = $delete ? 'on' : 'off';
    \FOGTest\SyncStateManager::$rows = [];
    list($started, $out, $ftp) = runItem($sp('bare'), $target, $delete);
    $t->check(
        "delete $on: a source with no file (one empty subfolder) keeps every file of the target, says so once and records Pending",
        [] === $ftp->deleted && [] === $started
            && 1 === count(preg_grep('/bare: the folder on this node holds no file; the files on node2 stay as they are/', $out))
            && ['pending', 'The source folder holds no file'] === $state()
    );
}
\FOGTest\SyncStateManager::$rows = [];
list($started, $out) = runItem($sp('bare'), [], true);
$t->check(
    'a source and a target with no file are in sync, and nothing is logged about it',
    [] === $started && [] === preg_grep('/holds no file/', $out) && 'insync' === $state()[0]
);
if (!$isRoot) {
    $locked = $tree;
    $locked[''][] = ['gone.pem', '-', 5];
    $locked['sub'][] = ['locked', 'd', 4096];
    $locked['sub/locked'] = [['.hidden.pem', '-', 1]];
    $partLog = '/a part of the folder on this node could not be read; no file that exists only on node2 is deleted in this pass/';
    list($started, $out, $ftp) = runItem($sp('ssl/CA'), $locked, true);
    $t->check(
        'delete on, one folder cannot be read: no target-only file is deleted, and the copy goes on',
        ['.fogCA.pem', 'sub/.sub.pem'] === $gone($ftp, 'ssl/CA') && 1 === count($started)
            && 1 === count(preg_grep($partLog, $out))
    );
    list($started, $out, $ftp) = runItem($sp('stale'), $target, true);
    $t->check(
        'delete on, a name in the source answers nothing: the same',
        ['a'] === $gone($ftp, 'stale') && 1 === count(preg_grep($partLog, $out))
    );
}

// The same rule for an image: its listing is the glob, which does not say what
// it could not read.
if (!$isRoot) {
    $imgItem = function ($path) {
        return new \FOGTest\Item('Image', [
            'id' => 5, 'name' => $path, 'path' => $path, 'storagegroups' => [1, 2]
        ]);
    };
    list($started, $out, $ftp) = runItem($imgItem('stale'), $target, true);
    $t->check(
        'an image with an entry that answers nothing: no target-only file is deleted, the copy goes on, one line says so',
        ['a'] === $gone($ftp, 'stale') && 1 === count($started) && 1 === count(preg_grep($partLog, $out))
    );
    chmod($work . '/m-ftp/stale/mnt', 0000);
    list($started, $out, $ftp) = runItem($imgItem('stale'), $target, true);
    $t->check(
        'an image with a subfolder that cannot be read: the same',
        ['a'] === $gone($ftp, 'stale') && 1 === count($started) && 1 === count(preg_grep($partLog, $out))
            && 1 === count(preg_grep('/Cannot read the folder .*stale\/mnt/', $out))
    );
    list($started, $out, $ftp) = runItem($imgItem('full'), $target, true);
    $t->check(
        'control, an image that can be read in full: a target-only file and subfolder are deleted',
        ['a', 'b', 'old/x'] === $gone($ftp, 'full') && [] === preg_grep($partLog, $out)
    );
}

// A snapin is one named file, never a folder listing, so neither case can
// delete a file of the target's snapin folder.
$snapin = new \FOGTest\Item('Snapin', [
    'id' => 3, 'name' => 'App', 'file' => 'app.exe', 'storagegroups' => [1, 2]
]);
foreach (['/m-snap', '/t-snap'] as $d) {
    is_dir($work . $d) || mkdir($work . $d);
}
file_put_contents($dirs['tsnap'] . '/app.exe', 'x');
file_put_contents($dirs['tsnap'] . '/other.exe', 'x');
list($started, $out, $ftp) = runItem($snapin, [], true);
$t->check(
    'a snapin whose source folder is empty: no delete and no transfer',
    [] === $ftp->deleted && [] === $started && [] !== preg_grep('/Not syncing/', $out)
);
file_put_contents($dirs['msnap'] . '/app.exe', 'x');
list($started, $out, $ftp) = runItem($snapin, [], true);
$t->check(
    'a snapin sends its own file and deletes no other file of the target',
    [] === array_diff($ftp->deleted, [$dirs['tsnap'] . '/app.exe']) && 1 === count($started)
);

// ---------------------------------------------------------------------------
// A target that has a symlink in the item, as a file, a key or a folder, at
// any depth: that node is skipped (rule E). lftp writes through a symlinked
// folder on the target.
// ---------------------------------------------------------------------------
$links = [
    'a symlinked file' => ['', ['.fogWebCA.pem', 'l', 30]],
    'a symlinked key' => ['', ['.fogWebCA.key', 'l', 30]],
    'a symlinked folder' => ['', ['linkdir', 'l', 30]],
    'a symlinked folder one level down' => ['sub', ['deep', 'l', 30]],
];
foreach ($links as $what => list($at, $entry)) {
    $linked = $tree;
    $linked[$at][] = $entry;
    list($started, $out) = runItem($sp('ssl/CA'), $linked);
    $t->check(
        "ssl/CA: $what on the target skips the node, and no lftp",
        [] === $started
            && [' * Not syncing sync path ssl/CA (id 0) to node2: A folder in the path ssl/CA, or something below it, is a symlink.']
                === array_values(preg_grep('/^ \* Not syncing/', $out))
    );
}
// listrecursive() itself still never lists a symlink, nor enters one.
$linked = $tree;
$linked[''][] = ['.fogWebCA.pem', 'l', 30];
$linked[''][] = ['linkdir', 'l', 30];
$linked['linkdir'] = [['inner.pem', '-', 5]];
$ftp = new \FOGTest\Ftp();
$ftp->tree = $linked;
$ftp->root = $dirs['tftp'] . '/ssl/CA';
$listed = $ftp->listrecursive($ftp->root, true);
$t->check(
    'listrecursive() of a sync item: a symlink line is never listed or entered',
    [] === preg_grep('/fogWebCA|linkdir|inner/', $listed)
        && 2 === count($listed)
);

// ---------------------------------------------------------------------------
// A sync path that is one file. A sync item is a folder (#2336, rule D).
// ---------------------------------------------------------------------------
list($started, $out) = runItem($sp('ssl/plain.pem'));
$t->check(
    'a sync path that is a plain file is refused, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .*: The path ssl\/plain\.pem is not a folder\.$/', $out))
);
list($started, $out) = runItem($sp('ssl/link.pem'));
$t->check(
    'a sync path that is a symlink is skipped, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .*: A folder in the path ssl\/link\.pem is a symlink\.$/', $out))
);
list($started, $out) = runItem($sp('ssl/solo.key'));
$t->check(
    'a sync path that is a key file is skipped, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .*: The path ssl\/solo\.key has a folder named solo\.key, which ends in \.key/', $out))
);

// ---------------------------------------------------------------------------
// An image: no hidden file, a symlink is no missing file (#3443), the plain
// remote listing, and no new lftp option.
// ---------------------------------------------------------------------------
$img = new \FOGTest\Item('Image', [
    'name' => 'img', 'path' => 'img', 'storagegroups' => [1, 2]
]);
list($started, $out, $ftp) = runItem($img);
$t->check(
    'an image: the plain listing, no hidden file, and its symlink is not a missing file',
    // No line at all: `-a` tells an empty folder from one that cannot be read.
    [$dirs['tftp'] . '/img', '-a ' . $dirs['tftp'] . '/img'] === $ftp->listArgs
        && ['i.img'] === missing($out)
);
$t->check(
    'an image: lftp gets neither --no-symlinks nor --exclude-glob, and the same --exclude',
    1 === count($started)
        && false === strpos($started[0], '--no-symlinks')
        && false === strpos($started[0], '--exclude-glob')
        && false !== strpos($started[0], '--exclude ".srvprivate"')
);

$t->finish();
