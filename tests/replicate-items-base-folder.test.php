<?php
/**
 * replicateItems() picks the node path field from the item's base (#2336).
 *
 * A sync path names the node field it is relative to: ftppath for the
 * post-download scripts, snapinpath for ssl/CA. A snapin always uses
 * snapinpath and an image ftppath. A sync path whose base is outside
 * SyncPath::BASES is skipped with a log line and never falls back to ftppath,
 * since that would write the item into the wrong directory of every node.
 *
 * This runs the REAL replicateItems() and nodePathField(), lifted out of the
 * shipped file. Only the outside world is stubbed (the FTP connection, the
 * HTTP probes, the route lookups and the lftp launch). The source and target
 * trees are real directories: a node's ftppath and snapinpath differ, so the
 * directory the lftp command targets shows which field was used.
 *
 * Usage: php tests/replicate-items-base-folder.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('replicate-items-base-folder');

$root = dirname(__DIR__) . '/packages/web/src';

/**
 * Lifts one method out of a source file by brace matching.
 *
 * @param string $file Source file.
 * @param string $name Method name.
 *
 * @return string The method, made public.
 */
function lift($file, $name)
{
    $code = (string)file_get_contents($file);
    if (!preg_match(
        '/^    (?:public |protected |private )?(?:static )?function '
        . preg_quote($name, '/') . '\(/m',
        $code,
        $m,
        PREG_OFFSET_CAPTURE
    )) {
        fwrite(STDERR, "$name() not found in $file\n");
        exit(1);
    }
    $start = $m[0][1];
    $open = strpos($code, '{', $start);
    $depth = 0;
    $end = null;
    for ($i = $open, $n = strlen($code); $i < $n; $i++) {
        if ('{' === $code[$i]) {
            $depth++;
        } elseif ('}' === $code[$i]) {
            $depth--;
            if (0 === $depth) {
                $end = $i;
                break;
            }
        }
    }
    if (null === $end) {
        fwrite(STDERR, "could not brace-match $name()\n");
        exit(1);
    }
    $text = substr($code, $start, $end - $start + 1);
    return preg_replace('/^    (?:protected|private) /', '    public ', $text);
}

$service = $root . '/Service/FOGService.php';
$base = $root . '/Base/FOGBase.php';

$svcBody = lift($service, 'replicateItems')
    . lift($service, 'nodePathField')
    . lift($service, 'globrecursive')
    . lift($service, 'syncLocalFiles')
    . lift($service, '_lftpQuote')
    . lift($base, 'fastmerge')
    . lift($base, 'getFilesize')
    . lift($base, 'urlHost')
    . lift($base, 'byteconvert');

// The real listrecursive(), over a stubbed rawlist().
$ftpBody = str_replace(
    'FOGCore::',
    'Svc::',
    lift($root . '/Net/FOGFTP.php', 'listrecursive')
);

$harness = "namespace FOGTest;\n"
    . "use FOG\\Items\\SyncPath;\n"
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
    . "    public function connect() { return true; }\n"
    . "    public function lastFailure() { return ''; }\n"
    // The files on the target, name => size. Like vsftpd, rawlist() hides a
    // name that starts with a dot unless the argument starts with -a.
    . "    public \$remote = [];\n"
    . "    public \$listArgs = [];\n"
    . "    public function size(\$p) { return \$this->remote[basename(\$p)] ?? null; }\n"
    . "    public function delete(\$p) { }\n"
    . "    public function rawlist(\$arg) {\n"
    . "        \$this->listArgs[] = \$arg;\n"
    . "        \$all = 0 === strpos(\$arg, '-a ');\n"
    . "        \$lines = [];\n"
    . "        foreach (\$this->remote as \$name => \$size) {\n"
    . "            if (!\$all && '.' === \$name[0]) { continue; }\n"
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

// A master with an ftppath tree and a snapinpath tree, and a target node
// with two other trees. Each holds one file in the folder under test.
$work = sys_get_temp_dir() . '/fog-rib-' . getmypid();
$dirs = [
    'mftp' => $work . '/m-ftp',
    'msnap' => $work . '/m-snap',
    'tftp' => $work . '/t-ftp',
    'tsnap' => $work . '/t-snap',
];
foreach (['/m-ftp/postdownloadscripts', '/m-snap/ssl/CA', '/m-ftp/img'] as $d) {
    if (!is_dir($work . $d) && !mkdir($work . $d, 0777, true)) {
        fwrite(STDERR, "cannot create $work$d\n");
        exit(1);
    }
}
file_put_contents($work . '/m-ftp/postdownloadscripts/a.sh', 'x');
// ssl/CA as the installer leaves it: every name starts with a dot, and the
// Web CA key is a symlink into the pki tree. x.key is a regular key file.
file_put_contents($work . '/m-snap/ssl/CA/.fogCA.pem', 'x');
file_put_contents($work . '/m-snap/ssl/CA/x.key', 'x');
file_put_contents($work . '/m-snap/pki-web-ca.key', 'secret');
symlink($work . '/m-snap/pki-web-ca.key', $work . '/m-snap/ssl/CA/.fogWebCA.key');
file_put_contents($work . '/m-ftp/img/i.img', 'x');
file_put_contents($work . '/m-ftp/img/.hidden', 'x');
file_put_contents($work . '/m-snap/s.bin', 'x');
register_shutdown_function(function () use ($work) {
    // unlink() a symlink, and the files; rmdir() the directories.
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
 * @param object $item   The item.
 * @param array  $remote The files on the target, name => size.
 *
 * @return array [started lftp commands, log lines, the FTP stub]
 */
function runItem($item, $remote = [])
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
    $ftp->remote = $remote;
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    $svc = new \FOGTest\Svc();
    @$svc->replicateItems(1, 1, $item, false, false, false);
    return [$svc->started, \FOGTest\Svc::$out, $ftp];
}

$t = new FogChecks();
$svc = new \FOGTest\Svc();

// nodePathField(), alone.
$sp = function ($base) {
    return new \FOGTest\Item('SyncPath', [
        'name' => 'x', 'path' => 'ssl/CA', 'base' => $base,
        'storagegroups' => [1, 2]
    ]);
};
$t->check(
    'a sync path with base snapinpath resolves to snapinpath',
    'snapinpath' === $svc->nodePathField($sp('snapinpath'))
);
$t->check(
    'a sync path with base ftppath resolves to ftppath',
    'ftppath' === $svc->nodePathField($sp('ftppath'))
);
$t->check(
    'a sync path with an unknown base resolves to nothing, not to ftppath',
    null === $svc->nodePathField($sp('/etc'))
        && null === $svc->nodePathField($sp(''))
);
$t->check(
    'a snapin stays on snapinpath and an image on ftppath',
    'snapinpath' === $svc->nodePathField(new \FOGTest\Item('Snapin', []))
        && 'ftppath' === $svc->nodePathField(new \FOGTest\Item('Image', []))
);

// replicateItems(), end to end.
list($started, $out) = runItem($sp('snapinpath'));
$t->check(
    'base snapinpath: one transfer starts, to the target snapinpath ssl/CA',
    1 === count($started)
        && false !== strpos($started[0], $dirs['tsnap'] . '/ssl/CA')
        && false === strpos($started[0], $dirs['tftp'])
);
$post = new \FOGTest\Item('SyncPath', [
    'name' => 'Post-download scripts', 'path' => 'postdownloadscripts',
    'base' => 'ftppath', 'storagegroups' => [1, 2]
]);
list($started, $out) = runItem($post);
$t->check(
    'base ftppath: one transfer starts, to the target ftppath postdownloadscripts',
    1 === count($started)
        && false !== strpos($started[0], $dirs['tftp'] . '/postdownloadscripts')
        && false === strpos($started[0], $dirs['tsnap'])
);
$bad = new \FOGTest\Item('SyncPath', [
    'name' => 'Bad', 'path' => 'postdownloadscripts',
    'base' => 'bogus', 'storagegroups' => [1, 2]
]);
list($started, $out) = runItem($bad);
$t->check(
    'an unknown base starts no transfer, and says why',
    [] === $started
        && 1 === count(preg_grep('/base folder is not valid/', $out))
);
$img = new \FOGTest\Item('Image', [
    'name' => 'img', 'path' => 'img', 'storagegroups' => [1, 2]
]);
list($started, $out) = runItem($img);
$t->check(
    'an image still goes to the target ftppath',
    1 === count($started)
        && false !== strpos($started[0], $dirs['tftp'] . '/img')
);

// Sync items include hidden files: every file of ssl/CA is a dotfile, and the
// old glob and the plain remote listing saw none, so nothing ever transferred.
// A symlink and a *.key file stay out of the listing, so the compare agrees
// with the transfer and never reports them as missing on the target.
list($started, $out, $ftp) = runItem($sp('snapinpath'));
$t->check(
    'ssl/CA: .fogCA.pem is listed as missing on the target, so the transfer runs',
    1 === count($started)
        && 1 === count(preg_grep('/File does not exist \.fogCA\.pem/', $out))
);
$t->check(
    'ssl/CA: the Web CA key symlink and a regular *.key file are not listed as missing',
    [] === preg_grep('/\.key/', array_filter($out, function ($l) {
        return false !== strpos($l, 'File does not exist');
    }))
);
$t->check(
    'ssl/CA: the remote listing asks for hidden files',
    ['-a ' . $dirs['tsnap'] . '/ssl/CA'] === $ftp->listArgs
);
// A key file already on the target is not a file "only on the target".
list($started, $out) = runItem(
    $sp('snapinpath'),
    ['.fogCA.pem' => 99, 'old.key' => 5]
);
$t->check(
    'ssl/CA: a *.key file on the target is not listed',
    [] === preg_grep('/old\.key/', $out)
);
// An image with a dotfile behaves as before: the plain listing, no hidden file.
list($started, $out, $ftp) = runItem($img);
$t->check(
    'an image with a dotfile lists as before: no -a, the dotfile is not seen',
    [$dirs['tftp'] . '/img'] === $ftp->listArgs
        && [] === preg_grep('/\.hidden/', $out)
        && 1 === count(preg_grep('/File does not exist i\.img/', $out))
);

// Sync items never copy a symlink or a *.key file: the master's ssl/CA holds
// links into /opt/fog/pki, the Web CA private key among them. Images and
// snapins keep the old options, as a snapin file may have any name.
$noLinks = '--no-symlinks --exclude-glob "*.key"';
$snapin = new \FOGTest\Item('Snapin', [
    'name' => 's', 'file' => 's.bin', 'storagegroups' => [1, 2]
]);
list($startedSnapin) = runItem($snapin);
list($startedSync) = runItem($sp('snapinpath'));
list($startedImg) = runItem($img);
$t->check(
    'a sync path transfer carries --no-symlinks and --exclude-glob "*.key"',
    1 === count($startedSync) && false !== strpos($startedSync[0], $noLinks)
);
$t->check(
    'an image transfer carries neither option',
    1 === count($startedImg)
        && false === strpos($startedImg[0], '--no-symlinks')
        && false === strpos($startedImg[0], '--exclude-glob')
);
$t->check(
    'a snapin transfer carries neither option',
    1 === count($startedSnapin)
    && false === strpos(implode(' ', $startedSnapin), '--no-symlinks')
        && false === strpos(implode(' ', $startedSnapin), '--exclude-glob')
);

$t->finish();
