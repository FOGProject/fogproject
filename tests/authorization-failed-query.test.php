<?php
/**
 * `Authorization` must treat a failed query as no rows (#2658).
 *
 * PDODB::get() answers `false` when the query or the fetch fails. Eight loops
 * in Authorization.php cast that with `(array)`, and `(array)false` is
 * `[false]`: one phantom row with ID 0 and an empty string. A ninth loop,
 * in Identity::notifyViewed(), queued a false "account viewed" notice the
 * same way. Each loop now reads `$rows ?: []`, except two readers that
 * now answer null on a failed read (#2659).
 *
 * Driven through the real functions with a FakeDB whose get() returns false.
 * The private readers (_userIDs, _externalUsers, _apiOnlyUsers) are reached
 * by reflection. adminExistsGiven() is the end-to-end check: with the bug,
 * the phantom user 0 and the phantom '*' role 0 made it answer true on an
 * unreadable database.
 *
 * _externalUsers() and _apiOnlyUsers() answer null on a failed read, so
 * adminExistsGiven() can refuse instead of counting every admin as local
 * or interactive (#2659). Their checks guard the null and the absence of a
 * warning.
 *
 * Usage: php tests/authorization-failed-query.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\EventManager;
use FOG\Base\HookManager;
use FOG\Auth\Authorization;
use FOG\Auth\Identity;

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

// tempnam() picks a unique name; swap the file it made for a directory.
$tmp = tempnam(sys_get_temp_dir(), 'fog-authz-failed-query-');
if (false === $tmp || !unlink($tmp)) {
    fwrite(STDERR, "FAIL: cannot make a temp name\n");
    exit(1);
}
foreach ([$tmp, $tmp . '/cache', $tmp . '/log', $tmp . '/plugins', $tmp . '/sess'] as $dir) {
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

/** Stand-in for PDODB. Every query fails (get() is false) but the hookEvents lookup. */
class FakeDB
{
    public $error = false;
    private $_result = false;

    public function query($sql, $a = [], $params = [])
    {
        // HookManager::processEvent() reads the known event names through
        // Route::getIds(); answer it for USER_TYPES_FILTER so that event is
        // known and no row is saved for it.
        $this->_result = (false !== strpos($sql, 'hookEvents'))
            ? [['heName' => 'USER_TYPES_FILTER']]
            : false;
        return $this;
    }

    /** Any other event Authorization::registry() fires saves a HookEvent row. */
    public function insertId()
    {
        return 1;
    }

    /** No live link: DatabaseManager::tableColumns() then answers []. */
    public function link()
    {
        return false;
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

/**
 * Open a private member to reflection. PHP 7.4 needs setAccessible(); 8.1
 * made it a no-op and 8.5 deprecates it. The warning handler below records
 * that deprecation as a warning, so call it only where it does something.
 */
function accessible($reflector)
{
    if (PHP_VERSION_ID < 80100) {
        $reflector->setAccessible(true);
    }
    return $reflector;
}

$db = new FakeDB();
$dbProp = accessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB'));
$hmProp = accessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'HookManager'));
$hmProp->setValue(null, new HookManager());
$emProp = accessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, 'EventManager'));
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

/** Call a private static method of Authorization. */
function callPrivate($name, array $args = [])
{
    $m = accessible(new \ReflectionMethod(Authorization::class, $name));
    return $m->invokeArgs(null, $args);
}

/** Clear the warning list, then run $fn and answer its return value. */
function runCase($fn, $warnings)
{
    $warnings->exchangeArray([]);
    return $fn();
}

$cases = [
    'rolesHolding() answers no roles, not [0]' => [
        function () {
            return Authorization::rolesHolding('*');
        },
        [],
    ],
    '_userIDs() answers no users, not [0]' => [
        function () {
            return callPrivate('_userIDs');
        },
        [],
    ],
    '_userIDs(types) answers no users, not [0]' => [
        function () {
            return callPrivate('_userIDs', [[1]]);
        },
        [],
    ],
    '_externalUsers() answers null (column unreadable)' => [
        function () {
            return callPrivate('_externalUsers');
        },
        null,
    ],
    '_apiOnlyUsers() answers null (column unreadable)' => [
        function () {
            return callPrivate('_apiOnlyUsers');
        },
        null,
    ],
    // #3158 U5a: no column list either, so it cannot be a database that
    // has not run the step. Closed, not open.
    '_disabledUsers() answers null (column unreadable)' => [
        function () {
            return callPrivate('_disabledUsers');
        },
        null,
    ],
    // The three membership loops in Authorization.php (roleUserAssoc,
    // userGroupMembers, roleUserGroupAssoc) do not change the value
    // adminExistsGiven() answers. On revert they fail only through the
    // no-warning assertion, not through the answer.
    'adminExistsGiven() finds no administrator' => [
        function () {
            return Authorization::adminExistsGiven();
        },
        false,
    ],
    'adminExistsGiven(localOnly, interactiveOnly) finds no administrator' => [
        function () {
            return Authorization::adminExistsGiven(
                ['localOnly' => true, 'interactiveOnly' => true]
            );
        },
        false,
    ],
    'taskTypeNames() answers no task types, not [0 => \'\']' => [
        function () {
            $p = accessible(new \ReflectionProperty(Authorization::class, '_taskTypes'));
            $p->setValue(null, null);
            return Authorization::taskTypeNames();
        },
        [],
    ],
];
foreach ($cases as $label => $case) {
    $out = runCase($case[0], $warnings);
    check(
        "$label"
        . (count($warnings) ? ' (warning: ' . $warnings[0] . ')' : ''),
        $case[1] === $out && 0 === count($warnings),
        $failures,
        $checks
    );
}

// Identity::notifyViewed() reads auditLog rows with the same ->get() loop.
// A failed query used to queue one notice with an empty administrator name.
// Seed the setting cache so the notice switch reads on, and open a session
// so setMessage() has somewhere to queue.
$cacheProp = accessible(new \ReflectionProperty(\FOG\Base\FOGBase::class, '_settingsCache'));
$cache = $cacheProp->getValue();
$cache[Identity::NOTIFY_SETTING] = ['value' => '1', 'ts' => time()];
$cacheProp->setValue(null, $cache);
ini_set('session.save_path', $tmp . '/sess');
session_start();
$_SESSION['FOG_MESSAGES'] = [];
$out = runCase(
    function () {
        Identity::notifyViewed(5);
        return $_SESSION['FOG_MESSAGES'];
    },
    $warnings
);
check(
    'Identity::notifyViewed() queues no notice on a failed query'
    . (count($warnings) ? ' (warning: ' . $warnings[0] . ')' : '')
    . (count($out) ? ' (queued ' . count($out) . ')' : ''),
    [] === $out && 0 === count($warnings),
    $failures,
    $checks
);
session_write_close();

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
