<?php
/**
 * `SiteScope` must treat a failed fetch as no rows (#2658).
 *
 * PDODB::query() leaves `->error` false. A failure inside PDODB::fetch()
 * sets `->error` only afterward, so the `false === $res->error` guard passes
 * and get() answers `false`. Three loops in SiteScope.php cast that with
 * `(array)`, and `(array)false` is `[false]`: one phantom row, an id of 0,
 * and "Trying to access array offset on false". Each loop now reads
 * `$rows ?: []`.
 *
 * A failed userSiteIDs() read is also flagged by sitesUnreadable() and is
 * not cached, so Identity::siteRefusal() refuses an impersonation instead
 * of reading "no sites" as "reaches no extra sites".
 *
 * Driven through the real functions with a SiteScopeFakeDB whose query()
 * succeeds and whose fetch_all get() answers false.
 *
 * Usage: php tests/sitescope-failed-fetch.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;
use FOG\Base\EventManager;
use FOG\Base\HookManager;

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

// tempnam() picks a unique name; swap the file it made for a directory.
$tmp = tempnam(sys_get_temp_dir(), 'fog-sitescope-failed-fetch-');
if (false === $tmp || !unlink($tmp)) {
    fwrite(STDERR, "FAIL: cannot make a temp name\n");
    exit(1);
}
foreach ([$tmp, $tmp . '/cache', $tmp . '/log', $tmp . '/plugins'] as $dir) {
    if (!mkdir($dir, 0700)) {
        fwrite(STDERR, "FAIL: cannot make $dir\n");
        exit(1);
    }
}
register_shutdown_function(
    function () use ($tmp) {
        if (!is_dir($tmp)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($tmp);
    }
);

if (!defined('FOG_CACHE_DIR')) {
    define('FOG_CACHE_DIR', $tmp . '/cache');
}
if (!defined('FOG_LOG_DIR')) {
    define('FOG_LOG_DIR', $tmp . '/log');
}
if (!defined('FOG_PLUGIN_DIR')) {
    define('FOG_PLUGIN_DIR', $tmp . '/plugins');
}
if (!defined('FOG_SCHEMA')) {
    define('FOG_SCHEMA', 0);
}

require_once $init;
$initiator = new Initiator();

$failures = [];
$checks = 0;

function check($label, $cond, array &$failures, &$checks)
{
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

/**
 * Stand-in for PDODB. query() succeeds (->error false). A fetch_all get()
 * answers false, as PDODB::get() does after a failed fetch(). A scalar
 * fetch answers a count row so sitesInUse() is true and isUnscoped() false.
 */
class SiteScopeFakeDB
{
    public $error = false;
    private $_sql = '';
    private $_all = false;
    private $_params = [];
    /** userSiteIDs() rows by user id; a missing id answers false (failed fetch). */
    public $sitesByUser = [];

    public function query($sql, $a = [], $params = [])
    {
        $this->_sql = $sql;
        $this->_params = $params;
        return $this;
    }

    public function fetch($mode = null, $type = '')
    {
        $this->_all = 'fetch_all' === $type;
        return $this;
    }

    public function get($field = '')
    {
        if ($this->_all) {
            if (false !== strpos($this->_sql, '`rpName`')) {
                // Authorization::getPermissions(): no roles, not unrestricted.
                return [];
            }
            $uid = $this->_params['uid'] ?? 0;
            return $this->sitesByUser[$uid] ?? false;
        }
        return ['cnt' => false !== strpos($this->_sql, '`siteCatchAll` IS NULL') ? 1 : 0];
    }
}

/**
 * setAccessible() is a no-op since PHP 8.1 and deprecated in 8.5; the
 * recording error handler would count that deprecation as a failure.
 */
function siteScopeAccessible($reflector)
{
    if (PHP_VERSION_ID < 80100) {
        $reflector->setAccessible(true);
    }
    return $reflector;
}

$db = new SiteScopeFakeDB();
$dbProp = siteScopeAccessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB'));
$hmProp = siteScopeAccessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager'));
$hmProp->setValue(null, new HookManager());
$emProp = siteScopeAccessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'EventManager'));
$emProp->setValue(null, new EventManager());
// After the managers: constructing them puts a real PDODB back.
$dbProp->setValue(null, $db);

// Collected in an object so the handler's writes are visible to the checks.
$warnings = new \ArrayObject();
set_error_handler(
    function ($no, $str) use ($warnings) {
        $warnings->append($str);
        return true;
    }
);

/** Seed SiteScope::$_userSites so the later functions reach their loop. */
function seedUserSites($userID, array $ids)
{
    $p = siteScopeAccessible(new \ReflectionProperty(SiteScope::class, '_userSites'));
    $p->setValue(null, [$userID => $ids]);
}

$cases = [
    'userSiteIDs() answers no sites, not [0]' => [
        function () {
            SiteScope::forgetCaches();
            return SiteScope::userSiteIDs(7);
        },
        [],
    ],
    'allInScopeIDs() answers no ids, not [0]' => [
        function () {
            SiteScope::forgetCaches();
            seedUserSites(7, [1]);
            return SiteScope::allInScopeIDs('host', 7);
        },
        [],
    ],
    'filterInScope() keeps no ids, not the phantom 0' => [
        function () {
            SiteScope::forgetCaches();
            seedUserSites(7, [1]);
            return SiteScope::filterInScope('host', [0, 5], 7);
        },
        [],
    ],
];
foreach ($cases as $label => $case) {
    $warnings->exchangeArray([]);
    $out = $case[0]();
    check(
        $label . (count($warnings) ? ' (warning: ' . $warnings[0] . ')' : '')
        . ($case[1] !== $out ? ' (got ' . json_encode($out) . ')' : ''),
        $case[1] === $out && 0 === count($warnings),
        $failures,
        $checks
    );
}

// A failed read answers [], flags the user, and is not cached as "no sites".
$cache = siteScopeAccessible(new \ReflectionProperty(SiteScope::class, '_userSites'));
SiteScope::forgetCaches();
$out = SiteScope::userSiteIDs(7);
check(
    'failed read: [] and sitesUnreadable() true',
    [] === $out && true === SiteScope::sitesUnreadable(7),
    $failures,
    $checks
);
check(
    'failed read is not cached in $_userSites',
    !array_key_exists(7, $cache->getValue()),
    $failures,
    $checks
);
SiteScope::forgetCaches();
$db->sitesByUser[7] = [['siteID' => 3]];
$out = SiteScope::userSiteIDs(7);
check(
    'successful read: sites returned and sitesUnreadable() false',
    [3] === $out && false === SiteScope::sitesUnreadable(7),
    $failures,
    $checks
);
check(
    'forgetCaches() clears the unreadable flag',
    (function () use ($db) {
        SiteScope::forgetCaches();
        $db->sitesByUser = [];
        SiteScope::userSiteIDs(9);
        $was = SiteScope::sitesUnreadable(9);
        SiteScope::forgetCaches();
        return $was && !SiteScope::sitesUnreadable(9);
    })(),
    $failures,
    $checks
);

// Identity::siteRefusal() through the real function: sites in use, both users
// scoped (no role '*', no catch-all membership).
SiteScope::forgetCaches();
$db->sitesByUser = [5 => [['siteID' => 1], ['siteID' => 2]]];
$why = \FOG\Auth\Identity::siteRefusal(5, 7);
check(
    'siteRefusal(): target site read fails -> refused (got ' . json_encode($why) . ')',
    '' !== $why,
    $failures,
    $checks
);
// The real user's read fails and the target is in no site: both lists are
// [], so array_diff alone would allow it. The real-user leg must refuse.
SiteScope::forgetCaches();
$db->sitesByUser = [7 => []];
$why = \FOG\Auth\Identity::siteRefusal(5, 7);
check(
    'siteRefusal(): real user site read fails -> refused (got ' . json_encode($why) . ')',
    '' !== $why,
    $failures,
    $checks
);
SiteScope::forgetCaches();
$db->sitesByUser = [5 => [['siteID' => 1], ['siteID' => 2]], 7 => [['siteID' => 2]]];
$why = \FOG\Auth\Identity::siteRefusal(5, 7);
check(
    'siteRefusal(): target sites within the real user\'s -> allowed (got ' . json_encode($why) . ')',
    '' === $why,
    $failures,
    $checks
);

restore_error_handler();
SiteScope::forgetCaches();
$dbProp->setValue(null, null);

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok  $checks checks passed\n";
