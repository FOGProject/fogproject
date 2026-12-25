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
 *   - refuses a root that is a symlink, a pool with no dev directory, a pool
 *     with no recorded UUID, and a pool whose UUID does not match;
 *   - skips the legacy default root and lists a repeated root once.
 *
 * Manual mode prints the pool roots and skips the realpath and UUID checks,
 * but still refuses a root that fails the path pattern. That refusal also
 * holds in auto mode.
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
    public static $pools = [];
    public static $mounted = [];
    public static $asserted = [];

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
     * Same contract as the real method, with the mount UUIDs in $mounted.
     *
     * @param string      $path         The path.
     * @param string|null $expectedUuid The recorded UUID.
     *
     * @return void
     */
    public static function assertFilesystem(string $path, ?string $expectedUuid): void
    {
        self::$asserted[] = $path;
        if (null !== $expectedUuid && (self::$mounted[$path] ?? null) !== $expectedUuid) {
            throw new \RuntimeException('Filesystem UUID does not match storage path ' . $path);
        }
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
    StoragePaths::$asserted = [];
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
    $legacy => 'u-1', "$legacy/dev" => 'u-1',
    $nouuid => 'u-1', "$nouuid/dev" => 'u-1',
];

// Auto mode.
[$out, $err] = runPlan([poolRow(7, $good)], 'auto');
check('auto: a valid local pool is listed with its id', null === $err && "7\t$good\n" === $out);
check('auto: the address check receives the configured address', ['10.0.0.1'] === $GLOBALS['heldChecked']);
check(
    'auto: the UUID of the root and of dev are both checked',
    [$good, "$good/dev"] === StoragePaths::$asserted
);
[$out, $err] = runPlan([poolRow(7, $good . '/')], 'auto');
check('auto: a trailing slash is dropped from the listed root', null === $err && "7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(7, $good)], 'auto', '192.0.2.9');
check('auto: an address this machine does not hold is refused', null !== $err && '' === $out && false !== strpos($err, 'not local'));
[$out, $err] = runPlan([poolRow(8, $link)], 'auto');
check('auto: a root that is a symlink is refused', null !== $err && '' === $out && false !== strpos($err, 'not ready'));
[$out, $err] = runPlan([poolRow(9, $nodev)], 'auto');
check('auto: a pool with no dev directory is refused', null !== $err && '' === $out && false !== strpos($err, 'not ready'));
[$out, $err] = runPlan([poolRow(10, $nouuid, null)], 'auto');
check('auto: a pool with no recorded UUID is refused', null !== $err && '' === $out && false !== strpos($err, 'not ready'));
[$out, $err] = runPlan([poolRow(7, $good, 'u-other')], 'auto');
check('auto: a UUID that does not match the mount is refused', null !== $err && '' === $out && false !== strpos($err, 'UUID does not match'));
[$out, $err] = runPlan([poolRow(11, $legacy, null, $legacy)], 'auto');
check('auto: the legacy default root is skipped, with no UUID needed', null === $err && '' === $out && [] === StoragePaths::$asserted);
[$out, $err] = runPlan([poolRow(7, $good), poolRow(12, $good)], 'auto');
check('auto: a root listed twice is printed once, with the first id', null === $err && "7\t$good\n" === $out);
[$out, $err] = runPlan([poolRow(13, $bad)], 'auto');
check('auto: a root that fails the path pattern is refused', null !== $err && '' === $out && false !== strpos($err, 'not ready'));

// The boot plan carries the verified UUID without changing the v3 plan.
[$out, $err] = runPlan([poolRow(7, $good), poolRow(12, $good)], 'aliases');
check('aliases: retain the canonical id and its verified UUID', null === $err && "7\t$good\tu-1\n" === $out);
StoragePaths::$mounted["$good/dev"] = 'u-other';
[$out, $err] = runPlan([poolRow(7, $good)], 'aliases');
check('aliases: refuse the whole pair when dev has a different UUID', null !== $err && '' === $out);
StoragePaths::$mounted["$good/dev"] = 'u-1';

// Manual mode.
[$out, $err] = runPlan([poolRow(7, $good), poolRow(8, $link), poolRow(9, $nodev), poolRow(10, $nouuid, null)], 'manual');
check(
    'manual: the roots are printed, with no realpath, dev or UUID check',
    null === $err && "7\t$good\n8\t$link\n9\t$nodev\n10\t$nouuid\n" === $out && [] === StoragePaths::$asserted
);
[$out, $err] = runPlan([poolRow(7, $good), poolRow(13, $bad)], 'manual');
check('manual: a root that fails the path pattern is still refused', null !== $err && '' === $out && false !== strpos($err, 'not ready'));
[$out, $err] = runPlan([poolRow(14, 'relative/pool')], 'manual');
check('manual: a relative root is still refused', null !== $err && false !== strpos($err, 'not ready'));
[$out, $err] = runPlan([poolRow(7, $good)], 'manual', '192.0.2.9');
check('manual: an address this machine does not hold is still refused', null !== $err && '' === $out);
[$out, $err] = runPlan([poolRow(11, $legacy, null, $legacy)], 'manual');
check('manual: the legacy default root is skipped', null === $err && '' === $out);

[$passed, $failed] = check(null);
printf("\n%d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
