<?php
/**
 * `Route::ids()`, `Route::names()`, `Route::savedfiltertargets()` and
 * `Route::_rawRows()` must treat a failed query as no rows.
 *
 * PDODB::get() answers `false` when the query or the fetch fails. On a fresh
 * database the installer's schema step boots the `?node=schema` page before
 * the tables exist, and HookManager::processEvent() calls
 * `Route::getIds('hookevent')` there. ids() and names() passed that `false`
 * to `foreach`:
 *
 *   PHP Warning: foreach() argument must be of type array|object, false given
 *
 * savedfiltertargets() and _rawRows() cast it with `(array)`, and
 * `(array)false` is `[false]`, a phantom row. _rawRows() is private, so the
 * test reaches it, and its caller _primeHostGroups(), by reflection.
 *
 * An empty result is `[]`, so a successful query with no rows never warned.
 * A failed query now answers the same empty `data` envelope.
 *
 * Driven through the real routes with a FakeDB whose get() returns false, as
 * the real PDODB does. FakeDB answers the hookevent read normally so that
 * HookManager::processEvent() does not try to save a row for that read.
 * insertId() exists because Authorization::registry(), which
 * savedfiltertargets() reaches through Authorization::can(), fires an event
 * that does save a HookEvent row.
 *
 * Usage: php tests/route-ids-names-failed-query.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\EventManager;
use FOG\Base\HookManager;
use FOG\Router\Route;

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

$tmp = sys_get_temp_dir() . '/fog-ids-failed-query-test-' . getmypid();
@mkdir($tmp . '/cache', 0700, true);
@mkdir($tmp . '/log', 0700, true);
@mkdir($tmp . '/plugins', 0700, true);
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

/** Stand-in for PDODB. Every query fails (get() is false) but hookevent. */
class FakeDB
{
    public $error = false;
    private $_result = false;

    public function link()
    {
        return null;
    }

    public function query($sql, $a = [], $params = [])
    {
        // HookManager::processEvent() reads the known event names through
        // Route::getIds(); answer it so it does not go on to save a row.
        $this->_result = (false !== strpos($sql, 'hookEvents'))
            ? [['heName' => 'API_SENSITIVE_FIELDS']]
            : false;
        return $this;
    }

    /** Authorization::registry() fires an event that saves a HookEvent row. */
    public function insertId()
    {
        return 1;
    }

    /** A new row was written: save() reads this after an upsert (#2844). */
    public function affectedRows()
    {
        return 1;
    }

    public function fetch($mode = null, $type = '')
    {
        return $this;
    }

    public function get($field = '')
    {
        return $this->_result;
    }
}

$db = new FakeDB();
$dbProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB');
$dbProp->setAccessible(true);
$hmProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager');
$hmProp->setAccessible(true);
$hmProp->setValue(null, new HookManager());
$emProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'EventManager');
$emProp->setAccessible(true);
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

/** What the route left in Route::$data, read as mixed. */
function routeData()
{
    $out = Route::$data;
    Route::getData();
    return $out;
}

// ids(), then names(), then the getIds() wrapper.
$cases = [
    'ids(host, id=1, name)' => function () {
        Route::ids('host', ['id' => 1], 'name');
        return routeData();
    },
    'names(host)' => function () {
        Route::names('host');
        return routeData();
    },
];
foreach ($cases as $label => $run) {
    $warnings->exchangeArray([]);
    $out = $run();
    check(
        "$label raises no warning on a failed query"
        . (count($warnings) ? ' (' . $warnings[0] . ')' : ''),
        0 === count($warnings),
        $failures,
        $checks
    );
    check(
        "$label answers an empty data envelope",
        is_array($out) && [] === ($out['data'] ?? null),
        $failures,
        $checks
    );
}

$warnings->exchangeArray([]);
$ids = Route::getIds('host', ['id' => 1], 'name');
check(
    'getIds() answers an empty list and no warning on a failed query',
    0 === count($warnings) && [] === $ids,
    $failures,
    $checks
);

// _rawRows(): a failed fetch must be no rows, not [false] (a phantom row).
// Private, so reached by reflection; its caller _primeHostGroups() then reads
// a row's columns, which warns on a false row.
$rawRows = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_rawRows');
$rawRows->setAccessible(true);
$warnings->exchangeArray([]);
$rows = $rawRows->invoke(null, 'SELECT 1');
check(
    '_rawRows() answers no rows on a failed fetch',
    [] === $rows && 0 === count($warnings),
    $failures,
    $checks
);
$prime = new \ReflectionMethod(\FOG\Router\RouteRead::class, '_primeHostGroups');
$prime->setAccessible(true);
$warnings->exchangeArray([]);
$prime->invoke(null, new \FOG\Router\ReadScope(), [1]);
check(
    '_primeHostGroups() raises no warning when its read fails'
    . (count($warnings) ? ' (' . $warnings[0] . ')' : ''),
    0 === count($warnings),
    $failures,
    $checks
);

// savedfiltertargets(): a failed read must list no users, groups or roles,
// not one {id: 0, name: ''} entry each. Signed in as a '*' holder so the
// three view gates pass and the queries run.
$stubUser = new class {
    public function isValid()
    {
        return true;
    }
    public function get($k)
    {
        return 1;
    }
};
$userProp = new \ReflectionProperty(\FOG\Auth\Authorization::class, 'FOGUser');
$userProp->setAccessible(true);
$permProp = new \ReflectionProperty(\FOG\Auth\Authorization::class, '_permCache');
$permProp->setAccessible(true);
$userProp->setValue(null, $stubUser);
$permProp->setValue(null, [1 => ['*']]);
$warnings->exchangeArray([]);
Route::$data = '';
Route::savedfiltertargets();
$out = routeData();
check(
    'savedfiltertargets() answers three empty lists on a failed read',
    is_array($out)
    && [] === ($out['users'] ?? null)
    && [] === ($out['groups'] ?? null)
    && [] === ($out['roles'] ?? null),
    $failures,
    $checks
);
$userProp->setValue(null, null);
$permProp->setValue(null, []);

restore_error_handler();
$dbProp->setValue(null, null);

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok  $checks checks passed\n";
