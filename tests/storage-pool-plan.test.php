<?php
/**
 * create_update_node.php's poolPlan command lists the additional storage
 * pools the installer may export (#3128).
 *
 * The shell tests stub _runMaintenanceScript(), so nothing else runs this
 * code. This runs the REAL poolPlan block, lifted from the shipped file,
 * against pool directories made under a mktemp directory. The two inputs the
 * block reads from outside are replaced: holdsAddress() (the machine's
 * interfaces) and StoragePaths (the database rows and the findmnt UUID
 * lookup). Auto mode:
 *
 *   - lists a valid local pool, and checks the UUID of its root and of dev;
 *   - refuses an address this machine does not hold;
 *   - prints a skip line with a code for each pool that is not ready, and
 *     goes on with the others (#3997);
 *   - leaves out the legacy default root and lists a repeated root once.
 *
 * Manual mode prints the pool roots without the realpath and UUID checks. A
 * root that fails the path pattern is a skip line in both modes, and its text
 * is never printed.
 *
 * The last part runs the whole script in a child, with a stand-in for
 * commons/base.inc.php, for the exit status and the exact output. Then the
 * real pool step of the installer reads that output.
 *
 * Usage: php tests/storage-pool-plan.test.php
 * Exit status 0 = pass, 1 = fail. Needs no database.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$src = dirname(__DIR__) . '/packages/web/maintenance/create_update_node.php';
$code = (string) file_get_contents($src);

// The poolPlan branch: from its address check to the line before the
// replacePoolUuid branch.
$marker = "        if ('poolPlan' === \$command) {\n";
$start = strpos($code, $marker);
$start = false === $start ? false : $start + strlen($marker);
$end =strpos($code, "        } else {\n            if (!function_exists('posix_geteuid')");
if (false === $start || false === $end || $end < $start) {
    fwrite(STDERR, "the poolPlan block was not found in create_update_node.php\n");
    exit(1);
}
$block = substr($code, $start, $end - $start);

if (!function_exists('_')) {
    /**
     * Stand-in for gettext when the extension is absent.
     *
     * @param string $s The text.
     *
     * @return string
     */
    function _($s)
    {
        return $s;
    }
}

/**
 * Stand-in for the address check: only 10.0.0.1 is local.
 *
 * @param string $ip The address.
 *
 * @return bool
 */
function holdsAddress($ip)
{
    $GLOBALS['heldChecked'][] = $ip;
    return '10.0.0.1' === $ip;
}

/**
 * Stand-in for FOG\Util\StoragePaths: the rows come from $pools, and the
 * UUID lookup answers from $mounted, so no database or findmnt is needed.
 */
class StoragePaths
{
    const POOL_PATH = '~^/(?:[A-Za-z0-9._ -]+/)*[A-Za-z0-9._ -]+$~D';
    public static $pools = [];
    public static $mounted = [];
    public static $asked = [];
    /** The body of the real isPoolPath(), as text. */
    const PATH_RULE = 'return 1 === preg_match(self::POOL_PATH, $path) && !array_intersect([\'.\', \'..\'], explode(\'/\', $path));';

    public static function isPoolPath(string $path): bool
    {
        return eval(self::PATH_RULE);
    }

    /**
     * @param string $address The address.
     *
     * @return array
     */
    public static function installerPools(string $address): array
    {
        return self::$pools;
    }

    /**
     * The UUID of the filesystem at a path, from $mounted. Null is what the
     * real method gives without findmnt.
     *
     * @param string $path The path.
     *
     * @return string|null
     */
    public static function filesystemUuid(string $path): ?string
    {
        self::$asked[] = $path;
        return self::$mounted[$path] ?? null;
    }
}

$plan = eval('return function ($ip, $stripped) { ' . $block . ' };');

$base = tempnam(sys_get_temp_dir(), 'fogpoolplan');
unlink($base);
mkdir($base, 0700);
$base = realpath($base);
register_shutdown_function(function () use ($base) {
    $rm = function ($p) use (&$rm) {
        if (is_link($p) || is_file($p)) {
            unlink($p);
            return;
        }
        foreach (array_diff(scandir($p), ['.', '..']) as $e) {
            $rm("$p/$e");
        }
        rmdir($p);
    };
    $rm($base);
});

$good = "$base/pool a";
mkdir("$good/dev", 0700, true);
$real = "$base/real";
mkdir("$real/dev", 0700, true);
$link = "$base/link";
symlink($real, $link);
$nodev = "$base/nodev";
mkdir($nodev, 0700);
$nouuid = "$base/nouuid";
mkdir("$nouuid/dev", 0700, true);
$bad = "$base/bad;rm";
mkdir("$bad/dev", 0700, true);
$legacy = "$base/legacy";
mkdir("$legacy/dev", 0700, true);
// The mount point of a dead disk: the folder of the pool went with the disk.
mkdir("$base/dead", 0700);
$dead = "$base/dead/images";
// A disk that is mounted, without the folder of the pool.
mkdir("$base/empty", 0700);
$nofolder = "$base/empty/images";
// A link to another disk, which is mounted.
$otherlink = "$base/otherlink";
symlink($nodev, $otherlink);
$otherdev = "$base/otherdev";
mkdir("$otherdev/dev", 0700, true);

/**
 * One pool row as installerPools() returns it.
 *
 * @param int         $id   snpID.
 * @param string      $path snpPath.
 * @param string|null $uuid snpFilesystemUUID.
 * @param string      $root ngmRootPath.
 *
 * @return array
 */
function poolRow($id, $path, $uuid = 'u-1', $root = '/images')
{
    return [
        'snpID' => $id,
        'snpPath' => $path,
        'snpFilesystemUUID' => $uuid,
        'ngmRootPath' => $root,
    ];
}

/**
 * Runs the poolPlan block.
 *
 * @param array  $pools The rows.
 * @param string $mode  auto or manual.
 * @param string $ip    The address.
 *
 * @return array{0: string, 1: string|null} Output and the refusal message.
 */
function runPlan(array $pools, $mode, $ip = '10.0.0.1')
{
    global $plan;
    StoragePaths::$pools = $pools;
    StoragePaths::$asked = [];
    $GLOBALS['heldChecked'] = [];
    ob_start();
    $error = null;
    try {
        $plan($ip, ['mode' => $mode]);
    } catch (\RuntimeException $e) {
        $error = $e->getMessage();
    }
    return [ob_get_clean(), $error];
}

/**
 * Prints one result and keeps the tally.
 *
 * @param string|null $label What the assertion proves. Null returns the tally.
 * @param bool        $cond  Whether it held.
 *
 * @return array{0: int, 1: int} Passed and failed so far.
 */
function check(?string $label, bool $cond = true)
{
    static $tally = [0, 0];
    if (null !== $label) {
        echo ($cond ? '  ok    ' : '  FAIL  '), $label, "\n";
        $tally[$cond ? 0 : 1]++;
    }
    return $tally;
}

StoragePaths::$mounted = [
    $good => 'u-1', "$good/dev" => 'u-1',
    $real => 'u-1', "$real/dev" => 'u-1',
    $link => 'u-1', "$link/dev" => 'u-1',
    $nodev => 'u-1',
    $otherlink => 'u-other',
    $legacy => 'u-1', "$legacy/dev" => 'u-1',
    $nouuid => 'u-1', "$nouuid/dev" => 'u-1',
    "$base/dead" => 'u-root',
    "$base/empty" => 'u-1',
    $otherdev => 'u-1', "$otherdev/dev" => 'u-2',
];

// Auto mode.
[$out, $err] = runPlan([poolRow(7, $good)], 'auto');
check('auto: a valid local pool is listed with its id', null === $err && "7\t$good\n" === $out);
check('auto: the address check receives the configured address', ['10.0.0.1'] === $GLOBALS['heldChecked']);
check(
    'auto: the UUID of the root and of dev are both checked',
    [$good, "$good/dev"] === StoragePaths::$asked
);
[$out, $err] = runPlan([poolRow(7, $good . '/')], 'auto');
check('auto: a trailing slash is dropped from the listed root', null === $err && "7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(7, $good)], 'auto', '192.0.2.9');
check('auto: an address this machine does not hold is refused', null !== $err && '' === $out && false !== strpos($err, 'not local'));

// A record whose name does not resolve: the installer decides if it matters.
$unknown = ['unknown' => true];
[$out, $err] = runPlan([poolRow(8, $real) + $unknown, poolRow(7, $good)], 'auto');
check('auto: a pool of a node with an unknown name is a skip line', null === $err && "skip\t8\tname\t$real\n7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(8, $good) + $unknown, poolRow(7, $good)], 'auto');
check('auto: not when another record of this machine exports the folder', null === $err && "7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(8, "/a\n5\t/etc") + $unknown, poolRow(7, $good)], 'auto');
check('auto: a bad path of such a record is never printed', null === $err && "7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(8, $real) + $unknown, poolRow(7, $good)], 'manual');
check('manual: such a pool is left out', null === $err && "7\t$good\n" === $out);

// One pool that is not ready, before and after one that is. Each reason has
// its code, and the good pool keeps its line.
$notReady = [
    'a root that is a symlink' => [poolRow(8, $link), "skip\t8\tfolder\t$link\n"],
    'a root that is a symlink to another disk' => [poolRow(8, $otherlink), "skip\t8\tfolder\t$otherlink\n"],
    'a pool with no dev directory' => [poolRow(9, $nodev), "skip\t9\tfolder\t$nodev\n"],
    'a missing folder on a disk that is mounted' => [poolRow(9, $nofolder), "skip\t9\tfolder\t$nofolder\n"],
    'a dev directory on another disk' => [poolRow(9, $otherdev), "skip\t9\tfolder\t$otherdev\n"],
    'a pool with no recorded UUID' => [poolRow(10, $nouuid, null), "skip\t10\tuuid\t$nouuid\n"],
    'a pool with an empty UUID' => [poolRow(10, $nouuid, ''), "skip\t10\tuuid\t$nouuid\n"],
    'a UUID that is not the one of the mount' => [poolRow(10, $real, 'u-other'), "skip\t10\tmount\t$real\n"],
    'a dead disk, whose folder is gone too' => [poolRow(6, $dead), "skip\t6\tmount\t$dead\n"],
    'a root that fails the path pattern' => [poolRow(13, $bad), "skip\t13\tpath\t\n"],
    'a path with a line break and a second plan line' => [poolRow(13, "$good\n5\t/etc"), "skip\t13\tpath\t\n"],
    'a path that ends with a line break' => [poolRow(13, "$good\n"), "skip\t13\tpath\t\n"],
    'a path with a tab' => [poolRow(13, "/pool\t/etc"), "skip\t13\tpath\t\n"],
    'a path with a %' => [poolRow(13, '/pool%s'), "skip\t13\tpath\t\n"],
    'a path with .. in it' => [poolRow(13, "$good/../real"), "skip\t13\tpath\t\n"],
    'a relative path' => [poolRow(13, 'relative/pool'), "skip\t13\tpath\t\n"],
    'an empty path' => [poolRow(13, ''), "skip\t13\tpath\t\n"],
];
foreach ($notReady as $what => [$row, $skip]) {
    [$out, $err] = runPlan([$row, poolRow(7, $good)], 'auto');
    [$last, $lastErr] = runPlan([poolRow(7, $good), $row], 'auto');
    check(
        "auto: $what is skipped, and the good pool stays",
        null === $err && $skip . "7\t$good\n" === $out && null === $lastErr && $last === $out
    );
}
[$out, $err] = runPlan([poolRow(8, $link), poolRow(6, $dead)], 'auto');
check(
    'auto: with no pool ready there are only skip lines, and no refusal',
    null === $err && "skip\t8\tfolder\t$link\nskip\t6\tmount\t$dead\n" === $out
);
$mounted = StoragePaths::$mounted;
StoragePaths::$mounted = [];
[$out, $err] = runPlan([poolRow(7, $good), poolRow(8, $real)], 'auto');
check(
    'auto: without findmnt each pool is skipped with the code mount',
    null === $err && "skip\t7\tmount\t$good\nskip\t8\tmount\t$real\n" === $out
);
StoragePaths::$mounted = $mounted;

[$out, $err] = runPlan([poolRow(11, $legacy, null, $legacy)], 'auto');
check('auto: the legacy default root is left out, with no UUID needed', null === $err && '' === $out && [] === StoragePaths::$asked);
[$out, $err] = runPlan([poolRow(7, $good), poolRow(12, $good)], 'auto');
check('auto: a root listed twice is printed once, with the first id', null === $err && "7\t$good\n" === $out);
foreach ([[poolRow(7, $good), poolRow(12, $good, 'u-old')], [poolRow(12, $good, 'u-old'), poolRow(7, $good)]] as $rows) {
    [$out, $err] = runPlan($rows, 'auto');
    check('auto: a root that another record exports has no skip line', null === $err && "7\t$good\n" === $out);
}

// The boot plan carries the verified UUID without changing the v3 plan.
[$out, $err] = runPlan([poolRow(7, $good), poolRow(12, $good)], 'aliases');
check('aliases: retain the canonical id and its verified UUID', null === $err && "7\t$good\tu-1\n" === $out);
StoragePaths::$mounted["$good/dev"] = 'u-other';
[$out, $err] = runPlan([poolRow(7, $good)], 'aliases');
check('aliases: omit both rows when dev has a different UUID', null === $err && '' === $out);
[$out, $err] = runPlan([poolRow(7, $good), poolRow(8, $real)], 'aliases');
check('aliases: emit only the healthy pool without v3 skip records', null === $err && "8\t$real\tu-1\n" === $out);
StoragePaths::$mounted["$good/dev"] = 'u-1';

// Manual mode.
[$out, $err] = runPlan([poolRow(7, $good), poolRow(8, $link), poolRow(9, $nodev), poolRow(10, $nouuid, null)], 'manual');
check(
    'manual: the roots are printed, with no realpath, dev or UUID check',
    null === $err && "7\t$good\n8\t$link\n9\t$nodev\n10\t$nouuid\n" === $out && [] === StoragePaths::$asked
);
foreach ([$bad, "$good\n5\t/etc", 'relative/pool'] as $path) {
    [$out, $err] = runPlan([poolRow(13, $path), poolRow(7, $good)], 'manual');
    check(
        'manual: a root that fails the path pattern is skipped, and its text is not printed: ' . json_encode($path),
        null === $err && "skip\t13\tpath\t\n7\t$good\n" === $out
    );
}
[$out, $err] = runPlan([poolRow(7, $good)], 'manual', '192.0.2.9');
check('manual: an address this machine does not hold is still refused', null !== $err && '' === $out);
[$out, $err] = runPlan([poolRow(11, $legacy, null, $legacy)], 'manual');
check('manual: the legacy default root is left out', null === $err && '' === $out);
check('the pattern of the stand-in is the one of FOG', false !== strpos(
    (string) file_get_contents(dirname(__DIR__) . '/packages/web/src/Util/StoragePaths.php'),
    'const POOL_PATH = ' . var_export(StoragePaths::POOL_PATH, true) . ';'
));
check('the path rule of the stand-in is the one of FOG', false !== strpos(
    (string) file_get_contents(dirname(__DIR__) . '/packages/web/src/Util/StoragePaths.php'),
    "function isPoolPath(string \$path): bool\n    {\n        " . StoragePaths::PATH_RULE . "\n"
));

// The whole script in a child: the exit status, and what reaches stdout. The
// stand-in opens the buffer that base.inc.php opens.
$init = (string) file_get_contents(dirname(__DIR__) . '/packages/web/commons/init.php');
$from = strpos($init, '    public static function sanitizeOutput(');
$to = false === $from ? false : strpos($init, "\n    }\n", $from);
if (false === $from || false === $to) {
    fwrite(STDERR, "sanitizeOutput() was not found in init.php\n");
    exit(1);
}
$sanitize = substr($init, $from, $to + 7 - $from);
mkdir("$base/web/maintenance", 0700, true);
mkdir("$base/web/commons", 0700);
copy($src, "$base/web/maintenance/create_update_node.php");
file_put_contents(
    "$base/web/commons/base.inc.php",
    '<?php namespace { class Initiator { ' . $sanitize . '} ob_start(["Initiator", "sanitizeOutput"]);'
    . ' if (!function_exists("_")) { function _($s) { return $s; } } }'
    . ' namespace FOG\Util { class StoragePaths {'
    . ' const POOL_PATH = ' . var_export(StoragePaths::POOL_PATH, true) . ';'
    . ' public static function isPoolPath(string $path): bool { ' . StoragePaths::PATH_RULE . ' }'
    . ' public static function installerPools(string $ip): array {'
    . ' if ("fault" === getenv("PLAN_ROWS")) { throw new \PDOException("database fault"); }'
    . ' return json_decode((string) getenv("PLAN_ROWS"), true); }'
    . ' public static function filesystemUuid(string $path): ?string {'
    . ' return "/dead" === substr($path, -5) ? "u-root" : "u-1"; } } }'
);

/**
 * Runs a command that reads the plan of the real script.
 *
 * @param string[] $command The command.
 * @param string   $rows    The rows as JSON, or "fault" for a database error.
 *
 * @return array{0: string, 1: int} Its stdout and its exit status.
 */
function runPlanChild(array $command, string $rows): array
{
    $proc = proc_open(
        $command,
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PLAN_ROWS' => $rows, 'PATH' => (string) getenv('PATH')]
    );
    if (!is_resource($proc)) {
        return ['', -1];
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [$out, proc_close($proc)];
}

$twoSpaces = "$base/two  spaces";
mkdir("$twoSpaces/dev", 0700, true);
$script = [PHP_BINARY, "$base/web/maintenance/create_update_node.php", 'poolPlan', '--ip=127.0.0.1', '--mode=auto'];
[$out, $status] = runPlanChild($script, (string) json_encode([poolRow(6, "/x\n5\t/etc"), poolRow(8, $link), poolRow(7, $twoSpaces)]));
check('script: a pool that is not ready leaves the exit status 0', 0 === $status);
check(
    'script: the plan reaches the installer byte for byte, also two spaces in a path',
    "skip\t6\tpath\t\nskip\t8\tfolder\t$link\n7\t$twoSpaces\n" === $out
);
[$out, $status] = runPlanChild($script, 'fault');
check('script: a database error exits with 1 and prints no plan line', 1 === $status && 'database fault' === $out);

// The round trip: the real script writes the plan, and the real pool step of
// the installer reads it. Each code is in it once, with one pool that is ready.
mkdir("$base/etc/exports.d", 0700, true);
$step = <<<'BASH'
. "$1" >/dev/null 2>&1
T="$2"
php="$3"
nfsconfig="$T/exports"
nfsfogexports="$T/exports.d/fog.exports"
error_log="$T/error.log"
STORAGE_rebuild_nfs_exports=yes
NET_fog_server_ip=127.0.0.1
WEB_server_engine=nginx
novhost=no
SVC_user=$(id -un)
eval "_real$(declare -f configureStoragePools)"
configureStoragePools() { _realconfigureStoragePools "$1" "$T"; }
_runMaintenanceScript() { "$php" "$T/../web/maintenance/$1" "${@:2}"; }
_asSvc() { "$@"; }
exportfs() { [[ $1 != -s ]] || cat "$T"/exports.d/*.exports; }
_nfsEtab() { :; }
_nfsRefreshMarker() { echo "$T/pending.$1"; }
nginx() { return 0; }
_reloadStoragePoolWeb() { return 0; }
configureAdditionalStoragePools
BASH;
[$out, $status] = runPlanChild(
    ['bash', '-c', $step, 'bash', dirname(__DIR__) . '/lib/common/functions.sh', "$base/etc", PHP_BINARY],
    (string) json_encode([
        poolRow(6, "/x\n5\t/etc"), poolRow(7, $twoSpaces), poolRow(8, $link), poolRow(9, $dead), poolRow(10, $nouuid, null)
    ])
);
preg_match_all('~^Warning: Storage pool (.*) is not exported: .* The other pools are unaffected\.$~m', $out, $named);
check(
    'round trip: the installer has a sentence for each code, and the install goes on',
    0 === $status && 4 === substr_count($out, "\n") && ['with ID 6', $link, $dead, $nouuid] === $named[1]
);
$exports = (string) @file_get_contents("$base/etc/exports.d/fog-pools.exports");
preg_match_all('~^([^#\s]\S*) ~m', $exports, $named);
$escaped = str_replace(' ', '\\040', $twoSpaces);
check('round trip: only the pool that is ready is exported', [$escaped, "$escaped/dev"] === $named[1]);
check(
    'round trip: only the pool that is ready has a web server entry',
    'fastcgi_param FOG_SEND_POOLS 7:' . base64_encode($twoSpaces) . ";\n"
        === (string) @file_get_contents("$base/etc/fog-pools-nginx-php.conf")
);

[$passed, $failed] = check(null);
printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
