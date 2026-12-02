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

$root = dirname(__DIR__) . '/packages/web/src';

/**
 * Lifts one method out of a source file by brace matching.
 *
 * @param string $file   Source file.
 * @param string $name   Method name.
 *
 * @return string The method, made public.
 */
function lift($file, $name)
{
    $code = file_get_contents($file);
    if (false === $code) {
        fwrite(STDERR, "cannot read $file\n");
        exit(1);
    }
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

if (!function_exists('_')) {
    function _($s)
    {
        return $s;
    }
}

$service = $root . '/Service/FOGService.php';
$base = $root . '/Base/FOGBase.php';
$ftp = $root . '/Net/FOGFTP.php';

$svcBody = lift($service, 'replicateItems')
    . lift($service, 'globrecursive')
    . lift($service, '_lftpQuote')
    . lift($base, 'fastmerge')
    . lift($base, 'getFilesize')
    . lift($base, 'urlHost')
    . lift($base, 'byteconvert');
$ftpBody = str_replace(
    'FOGCore::',
    'Svc::',
    lift($ftp, 'listrecursive')
);

$harness = "namespace FOGTest;\n"
    . "class Route {\n"
    . "    public static \$nodes = [];\n"
    . "    public static function getList(\$c, \$f) { return array_values(self::\$nodes); }\n"
    . "    public static function getItem(\$c, \$id) { return self::\$nodes[\$id] ?? null; }\n"
    . "}\n"
    . "class StorageNode {\n"
    . "    public static function resolveFtpPort(\$p) { return \$p ?: 21; }\n"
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
    . "    public \$procRef = [];\n"
    . "    public \$started = [];\n"
    . "    public static function outall(\$s) { self::\$out[] = \$s; }\n"
    . "    public static function shortName(\$o) { return 'Image'; }\n"
    // The path field is not under test here: an image is under ftppath.
    . "    public static function nodePathField(\$o) { return 'ftppath'; }\n"
    . "    public function _transferRunning(\$t, \$n, \$i) { return null; }\n"
    . "    public function getPID(\$p) { return 0; }\n"
    . "    public function killTasking(\$i, \$t, \$n) { }\n"
    . "    public function startTasking(\$cmd, \$log, \$i, \$t, \$n) {\n"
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
    $svc->replicateItems(1, 1, new \FOGTest\Item(), false, false, $deleteTargetOnly);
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
