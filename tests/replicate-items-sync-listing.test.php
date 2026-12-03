<?php
/**
 * What replicateItems() lists and sends for a sync item (#2336 step 1).
 *
 * A sync path is a folder of hidden files (ssl/CA holds only dotfiles) that
 * can hold symlinks into /opt/fog/pki and key files. For a sync item only:
 *  - the local and the remote listing include hidden files (`LIST -a`);
 *  - a symlink is never listed and never entered, on either side;
 *  - a *.key file and a .srvprivate path are left out of both listings, as
 *    the lftp options leave them out, so such a file is never "missing" on
 *    the target for ever;
 *  - lftp gets --no-symlinks and --exclude-glob "*.key";
 *  - a sync path that is itself a symlink, a key file or a plain file is
 *    refused (#2336, rules A and D).
 * An image keeps the glob, the plain listing and its lftp options.
 *
 * This runs the REAL replicateItems(), syncLocalFiles() and
 * FOGFTP::listrecursive(), lifted out of the shipped files. Only the outside
 * world is stubbed: the FTP connection (its rawlist() answers in the shapes
 * vsftpd gives for `LIST -a`, with `.`, `..`, directory and symlink lines),
 * the HTTP probes, the route lookups and the lftp launch. The master's
 * folders are real directories with real symlinks.
 *
 * Usage: php tests/replicate-items-sync-listing.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('replicate-items-sync-listing');

$root = dirname(__DIR__) . '/packages/web/src';

$service = $root . '/Service/FOGService.php';
$base = $root . '/Base/FOGBase.php';

$svcBody = FogTestHarness::liftMethod($service, 'replicateItems')
    . FogTestHarness::liftMethod($service, 'globrecursive')
    // syncLocalFiles() with a call counter, so a runaway recursion ends in an
    // exception the checks can report, and not in a stack overflow.
    . str_replace(
        "{\n        \$dir =",
        "{\n        if (++self::\$syncCalls > 50) { throw new \\RuntimeException('runaway recursion'); }\n        \$dir =",
        FogTestHarness::liftMethod($service, 'syncLocalFiles')
    )
    . FogTestHarness::liftMethod($service, '_lftpQuote')
    . FogTestHarness::liftMethod($base, 'fastmerge')
    . FogTestHarness::liftMethod($base, 'getFilesize')
    . FogTestHarness::liftMethod($base, 'urlHost')
    . FogTestHarness::liftMethod($base, 'byteconvert');
// The real listrecursive(), over a stubbed rawlist().
$ftpBody = str_replace(
    'FOGCore::',
    'Svc::',
    FogTestHarness::liftMethod($root . '/Net/FOGFTP.php', 'listrecursive')
    . FogTestHarness::liftMethod($root . '/Net/FOGFTP.php', '_listFrom')
    // The real symlink probe of the target path (#2336, rule E).
    . FogTestHarness::liftMethod($root . '/Net/FOGFTP.php', 'hasSymlinkIn')
    . FogTestHarness::liftMethod($root . '/Net/FOGFTP.php', '_listName')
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
    // An item: its type is what shortName() reports.
    . "class Item {\n"
    . "    public \$type; public \$fields;\n"
    . "    public function __construct(\$type, \$fields) { \$this->type = \$type; \$this->fields = \$fields; }\n"
    . "    public function get(\$f) { return \$this->fields[\$f] ?? ''; }\n"
    . "}\n"
    . "class Ftp {\n"
    . "    public \$username; public \$password; public \$host;\n"
    // The target's tree: folder (relative to \$root) => [[name, type, size]].
    // Type - is a file, d a directory, l a symlink.
    . "    public \$tree = [];\n"
    . "    public \$root = '';\n"
    . "    public \$listArgs = [];\n"
    . "    public function connect() { return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    . "    public function size(\$p) { return 99; }\n"
    . "    public function delete(\$p) { }\n"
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
    . $ftpBody . "\n"
    . "}\n"
    . "class Svc {\n"
    . "    public static \$FOGFTP;\n"
    . "    public static \$FOGURLRequests;\n"
    . "    public static \$out = [];\n"
    . "    public static \$syncCalls = 0;\n"
    . "    public \$procRef = [];\n"
    . "    public \$started = [];\n"
    . "    public static function outall(\$s) { self::\$out[] = \$s; }\n"
    . "    public static function shortName(\$o) { return \$o->type; }\n"
    . "    public function _transferRunning(\$t, \$n, \$i) { return null; }\n"
    . "    public function getPID(\$p) { return 0; }\n"
    . "    public function killTasking(\$i, \$t, \$n) { }\n"
    . "    public function startTasking(\$cmd, \$log, \$i, \$t, \$n) {\n"
    // The command is a string or an argv array: keep it as one string.
    . "        \$this->started[] = implode(' ', (array)\$cmd);\n"
    . "        \$this->procRef[\$t][\$n][\$i] = 'stub';\n"
    . "    }\n"
    . "    public static \$log = 'x.log';\n"
    . $svcBody . "\n"
    . "}\n";

eval($harness);

// The master's tree, as the installer leaves ssl/CA: every name is a
// dotfile, and the Web CA key is a symlink into the pki tree.
$work = sys_get_temp_dir() . '/fog-risl-' . getmypid();
$dirs = [
    'mftp' => $work . '/m-ftp',
    'tftp' => $work . '/t-ftp',
    'msnap' => $work . '/m-snap',
    'tsnap' => $work . '/t-snap',
];
foreach (['/m-ftp/ssl/CA/sub', '/m-ftp/img', '/elsewhere'] as $d) {
    if (!is_dir($work . $d) && !mkdir($work . $d, 0777, true)) {
        fwrite(STDERR, "cannot create $work$d\n");
        exit(1);
    }
}
$ca = $work . '/m-ftp/ssl/CA';
file_put_contents($ca . '/.fogCA.pem', 'x');
file_put_contents($ca . '/x.key', 'x');
file_put_contents($ca . '/.srvprivate.crt', 'x');
file_put_contents($ca . '/sub/.sub.pem', 'x');
file_put_contents($ca . '/sub/y.key', 'x');
// A folder that cannot be read. root reads everything, so it is skipped there.
$isRoot = 0 === posix_geteuid();
if (!$isRoot) {
    mkdir($ca . '/sub/locked');
    file_put_contents($ca . '/sub/locked/.hidden.pem', 'x');
    chmod($ca . '/sub/locked', 0000);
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
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runItem($item, $tree = [])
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
        @$svc->replicateItems(1, 1, $item, false, false);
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
    'ssl/CA: lftp gets --no-symlinks, --exclude-glob "*.key" and --exclude ".srvprivate"',
    false !== strpos($script, '--no-symlinks --exclude-glob "*.key"')
        && false !== strpos($script, '--exclude ".srvprivate"')
);

$t->check(
    'the lftp --exclude is the regex the listings skip (SyncPath::EXCLUDED_REGEX)',
    false !== strpos($script, '--exclude "' . \FOG\Items\SyncPath::EXCLUDED_REGEX . '"')
);

// ---------------------------------------------------------------------------
// ssl/CA against a target that holds everything vsftpd can show for it. Only
// the two real files compare; nothing else is listed as missing or as only on
// the target, and no symlinked directory is asked for.
// ---------------------------------------------------------------------------
$tree = [
    '' => [
        ['.fogCA.pem', '-', 99],
        ['.fogWebCA.pem', 'l', 30],
        ['.fogWebCA.key', 'l', 30],
        ['linkdir', 'l', 30],
        ['old.key', '-', 5],
        ['.srvprivate.crt', '-', 5],
        ['sub', 'd', 4096],
    ],
    'sub' => [
        ['.sub.pem', '-', 99],
        ['y.key', '-', 5],
    ],
    'linkdir' => [
        ['inner.pem', '-', 5],
    ],
];
list($started, $out, $ftp) = runItem($sp('ssl/CA'), $tree);
// The compare lines only: the CMD line names --exclude ".srvprivate".
$seen = implode("\n", preg_grep('/^  # /', $out));
$t->check(
    'ssl/CA: the remote listing asks for hidden files and enters only the real directory',
    [
        // The symlink probe of each folder of the path, then the listing.
        '-a ' . $dirs['tftp'],
        '-a ' . $dirs['tftp'] . '/ssl',
        '-a ' . $dirs['tftp'] . '/ssl/CA',
        '-a ' . $dirs['tftp'] . '/ssl/CA/sub'
    ] === $ftp->listArgs
);
$t->check(
    'ssl/CA: a remote symlink line (file, key or directory) is never listed',
    false === strpos($seen, '.fogWebCA') && false === strpos($seen, 'linkdir')
        && false === strpos($seen, 'inner.pem')
);
$t->check(
    'ssl/CA: a remote *.key file and a remote .srvprivate file are never listed',
    false === strpos($seen, 'old.key') && false === strpos($seen, 'y.key')
        && false === strpos($seen, 'srvprivate')
);
$t->check(
    'ssl/CA: the two real files are compared and nothing is missing',
    [] === missing($out)
        && 2 === count(preg_grep('/File size mismatch/', $out))
);

// ---------------------------------------------------------------------------
// A sync path that is one file. A sync item is a folder (#2336, rule D).
// ---------------------------------------------------------------------------
list($started, $out) = runItem($sp('ssl/plain.pem'));
$t->check(
    'a sync path that is a plain file is refused, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .* is refused: it is not a folder$/', $out))
);
list($started, $out) = runItem($sp('ssl/link.pem'));
$t->check(
    'a sync path that is a symlink is skipped, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .* is refused: a folder in it is a symlink$/', $out))
);
list($started, $out) = runItem($sp('ssl/solo.key'));
$t->check(
    'a sync path that is a key file is skipped, with a log line, and never transferred',
    [] === $started
        && 1 === count(preg_grep('/^ \* Not syncing sync path .* is refused: the folder name solo\.key ends in \.key/', $out))
);

// ---------------------------------------------------------------------------
// An image behaves as before: the glob (no dotfile, and a symlink is listed),
// the plain remote listing, and no new lftp option.
// ---------------------------------------------------------------------------
$img = new \FOGTest\Item('Image', [
    'name' => 'img', 'path' => 'img', 'storagegroups' => [1, 2]
]);
list($started, $out, $ftp) = runItem($img);
$t->check(
    'an image: the plain listing, no hidden file, and its symlink is listed as before',
    [$dirs['tftp'] . '/img'] === $ftp->listArgs
        && ['i.img', 'ln.img'] === missing($out)
);
$t->check(
    'an image: lftp gets neither --no-symlinks nor --exclude-glob, and the same --exclude',
    1 === count($started)
        && false === strpos($started[0], '--no-symlinks')
        && false === strpos($started[0], '--exclude-glob')
        && false !== strpos($started[0], '--exclude ".srvprivate"')
);

$t->finish();
