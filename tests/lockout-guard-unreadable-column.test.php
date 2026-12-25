<?php
/**
 * The lockout guard must refuse when it cannot read a column (#2659).
 *
 * adminExistsGiven() with 'localOnly' reads users.uAuthSource, and with
 * 'interactiveOnly' reads users.uAPIOnly and users.uType (#3791). When only
 * one of those reads failed, the map came back empty and every administrator counted as local and
 * interactive, so the guard answered "an admin remains" when none might.
 * _externalUsers(), _apiOnlyUsers() and _typeBlockedUsers() answer null on a
 * failed read, and
 * adminExistsGiven() answers false: closed, not open.
 *
 * Driven through the real adminExistsGiven() with a ColumnFakeDB that
 * answers each query by its SQL. The fixture holds one real administrator
 * (user 1, role 1 holding '*'), so the baseline proves the guard can answer
 * true. The assert guards are driven for three cases: the column read
 * fails, it fails only on the baseline read inside the assert, and it reads
 * fine but no local (or interactive) administrator exists to protect.
 *
 * Usage: php tests/lockout-guard-unreadable-column.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\EventManager;
use FOG\Base\HookManager;
use FOG\Auth\Authorization;

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

// tempnam() picks a unique name; swap the file it made for a directory.
$tmp = tempnam(sys_get_temp_dir(), 'fog-lockout-unreadable-');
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
 * Stand-in for PDODB. Answers each query by its SQL: one administrator, and
 * a read of `uAuthSource` or `uAPIOnly` that fails when $failColumn names it.
 * $failCall 0 fails every read of that column; N fails only the Nth read of
 * it since the last reset. $authSource and $apiOnly are user 1's stored
 * values, so a test can make the one administrator external or API-only.
 */
class ColumnFakeDB
{
    public $error = false;
    public static $failColumn = '';
    public static $failCall = 0;
    public static $authSource = '';
    public static $apiOnly = '0';
    public static $disabled = '0';
    private static $_reads = 0;
    private $_result = false;

    /**
     * Put every knob back to the healthy fixture.
     */
    public static function reset()
    {
        self::$failColumn = '';
        self::$failCall = 0;
        self::$authSource = '';
        self::$apiOnly = '0';
        self::$disabled = '0';
        self::$_reads = 0;
    }

    public function query($sql, $a = [], $params = [])
    {
        $failing = '' !== self::$failColumn
            && false !== strpos($sql, self::$failColumn);
        if ($failing) {
            self::$_reads++;
            $failing = 0 === self::$failCall
                || self::$_reads === self::$failCall;
        }
        if (false !== strpos($sql, 'hookEvents')) {
            $this->_result = [['heName' => 'USER_TYPES_FILTER']];
        } elseif ($failing) {
            $this->_result = false;
        } elseif (false !== strpos($sql, '`uAuthSource`')) {
            $this->_result = [
                ['uID' => '1', 'uAuthSource' => self::$authSource]
            ];
        } elseif (false !== strpos($sql, '`uAPIOnly`')) {
            $this->_result = [['uID' => '1', 'uAPIOnly' => self::$apiOnly]];
        } elseif (false !== strpos($sql, '`uDisabled`')) {
            $this->_result = [['uID' => '1', 'uDisabled' => self::$disabled]];
        } elseif (false !== strpos($sql, '`uType`')) {
            $this->_result = [['uID' => '1', 'uType' => '0']];
        } elseif (false !== strpos($sql, 'FROM `users`')) {
            $this->_result = [['uID' => '1']];
        } elseif (false !== strpos($sql, 'FROM `roleUserAssoc`')) {
            $this->_result = [['ruaRoleID' => '1', 'ruaUserID' => '1']];
        } elseif (false !== strpos($sql, 'FROM `rolePermissions`')) {
            $this->_result = [['rpRoleID' => '1']];
        } else {
            // userGroupMembers, roleUserGroupAssoc: no rows.
            $this->_result = [];
        }
        return $this;
    }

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
 * made it a no-op and 8.5 deprecates it, so call it only where it does
 * something.
 */
function lockoutAccessible($reflector)
{
    if (PHP_VERSION_ID < 80100) {
        $reflector->setAccessible(true);
    }
    return $reflector;
}

$db = new ColumnFakeDB();
$base = \FOG\Base\FOGBase::class;
$dbProp = lockoutAccessible(new \ReflectionProperty($base, 'DB'));
$hmProp = lockoutAccessible(new \ReflectionProperty($base, 'HookManager'));
$hmProp->setValue(null, new HookManager());
$emProp = lockoutAccessible(new \ReflectionProperty($base, 'EventManager'));
$emProp->setValue(null, new EventManager());
// After the managers: constructing them puts a real PDODB back.
$dbProp->setValue(null, $db);

// 1. Healthy baseline: the fixture has a real local, interactive admin.
ColumnFakeDB::$failColumn = '';
check(
    'healthy: adminExistsGiven(localOnly) is true',
    true === Authorization::adminExistsGiven(['localOnly' => true]),
    $failures,
    $checks
);
check(
    'healthy: adminExistsGiven(interactiveOnly) is true',
    true === Authorization::adminExistsGiven(['interactiveOnly' => true]),
    $failures,
    $checks
);

// 2. uAuthSource unreadable: localOnly must refuse.
ColumnFakeDB::$failColumn = '`uAuthSource`';
check(
    'uAuthSource read fails: adminExistsGiven(localOnly) is false',
    false === Authorization::adminExistsGiven(['localOnly' => true]),
    $failures,
    $checks
);
// 3. The plain question does not read the column.
check(
    'uAuthSource read fails: adminExistsGiven() is still true',
    true === Authorization::adminExistsGiven([]),
    $failures,
    $checks
);

// 4. uAPIOnly unreadable: interactiveOnly must refuse.
ColumnFakeDB::$failColumn = '`uAPIOnly`';
check(
    'uAPIOnly read fails: adminExistsGiven(interactiveOnly) is false',
    false === Authorization::adminExistsGiven(['interactiveOnly' => true]),
    $failures,
    $checks
);

/**
 * Run a real assert and say whether it threw.
 */
function lockoutThrew($fn)
{
    try {
        $fn();
    } catch (\Exception $e) {
        return true;
    }
    return false;
}

$makeLocal = function () {
    Authorization::assertLocalAdminRemains(['authSources' => [1 => 'ldap']]);
};
$makeInteractive = function () {
    Authorization::assertInteractiveAdminRemains(['apiOnly' => [1 => true]]);
};

// 5. Healthy reads: the sole admin cannot be moved off local or interactive.
ColumnFakeDB::$failColumn = '';
check(
    'healthy: assertLocalAdminRemains refuses the sole local admin',
    true === lockoutThrew($makeLocal),
    $failures,
    $checks
);
check(
    'healthy: assertInteractiveAdminRemains refuses the sole interactive admin',
    true === lockoutThrew($makeInteractive),
    $failures,
    $checks
);
// 6. Healthy reads: a harmless change is allowed.
check(
    'healthy: assertLocalAdminRemains allows an empty change',
    false === lockoutThrew(function () {
        Authorization::assertLocalAdminRemains([]);
    }),
    $failures,
    $checks
);
check(
    'healthy: assertLocalAdminRemains allows a change to a non-admin user',
    false === lockoutThrew(function () {
        Authorization::assertLocalAdminRemains(
            ['authSources' => [2 => 'ldap']]
        );
    }),
    $failures,
    $checks
);
check(
    'healthy: assertInteractiveAdminRemains allows an empty change',
    false === lockoutThrew(function () {
        Authorization::assertInteractiveAdminRemains([]);
    }),
    $failures,
    $checks
);
check(
    'healthy: assertInteractiveAdminRemains allows a non-admin change',
    false === lockoutThrew(function () {
        Authorization::assertInteractiveAdminRemains(
            ['apiOnly' => [2 => true]]
        );
    }),
    $failures,
    $checks
);

// 7. The real production assert, with the column read failing: must refuse,
// not read the baseline as "no admin to protect" and allow.
ColumnFakeDB::$failColumn = '`uAuthSource`';
check(
    'uAuthSource read fails: assertLocalAdminRemains throws',
    true === lockoutThrew($makeLocal),
    $failures,
    $checks
);
ColumnFakeDB::$failColumn = '`uAPIOnly`';
check(
    'uAPIOnly read fails: assertInteractiveAdminRemains throws',
    true === lockoutThrew($makeInteractive),
    $failures,
    $checks
);
check(
    'uAPIOnly read fails: assertLocalAdminRemains throws too (#3747)',
    true === lockoutThrew($makeLocal),
    $failures,
    $checks
);
ColumnFakeDB::$failColumn = '`uType`';
check(
    'uType read fails: both asserts throw (#3791)',
    true === lockoutThrew($makeInteractive) && true === lockoutThrew($makeLocal),
    $failures,
    $checks
);

// 8. Transient failure: the column reads fine until the baseline read inside
// the assert. That first read is the one that fails, so the assert must tell
// "unreadable" from "no such admin" on that same read and refuse.
ColumnFakeDB::reset();
ColumnFakeDB::$failColumn = '`uAuthSource`';
ColumnFakeDB::$failCall = 1;
check(
    'uAuthSource baseline read fails once: assertLocalAdminRemains throws',
    true === lockoutThrew($makeLocal),
    $failures,
    $checks
);
ColumnFakeDB::reset();
ColumnFakeDB::$failColumn = '`uAPIOnly`';
ColumnFakeDB::$failCall = 1;
check(
    'uAPIOnly baseline read fails once: assertInteractiveAdminRemains throws',
    true === lockoutThrew($makeInteractive),
    $failures,
    $checks
);

// 9. PRESERVES: the reads succeed. When the one administrator is external,
// there is no local administrator to protect. When it is API-only, there is
// no interactive administrator to protect. The guard must not refuse.
ColumnFakeDB::reset();
ColumnFakeDB::$authSource = 'ldap';
check(
    'external-only admin: assertLocalAdminRemains allows a change',
    false === lockoutThrew($makeLocal),
    $failures,
    $checks
);
ColumnFakeDB::reset();
ColumnFakeDB::$apiOnly = '1';
check(
    'API-only admin: assertInteractiveAdminRemains allows a change',
    false === lockoutThrew($makeInteractive),
    $failures,
    $checks
);
ColumnFakeDB::reset();

// 10. users.uDisabled (#3158 U5a). A disabled administrator does not count,
// and every guard reads the flag, so a failed read refuses every guard:
// closed, not open. information_schema answers no rows here, so the guard
// cannot tell the column is missing and must not assume it.
ColumnFakeDB::$disabled = '1';
check(
    'disabled admin: adminExistsGiven() is false',
    false === Authorization::adminExistsGiven([]),
    $failures,
    $checks
);
// The PRESERVES guards must not get wider: their "is there one now?" probe
// still counts a disabled administrator, so a change that removes the sole
// (disabled) local or interactive administrator is refused, as before U5a.
check(
    'disabled sole admin: handing it to a directory is still refused',
    true === lockoutThrew(function () {
        Authorization::assertLocalAdminRemains(['authSources' => [1 => 'ldap']]);
    }),
    $failures,
    $checks
);
check(
    'disabled sole admin: making it API-only is still refused',
    true === lockoutThrew(function () {
        Authorization::assertInteractiveAdminRemains(['apiOnly' => [1 => true]]);
    }),
    $failures,
    $checks
);
ColumnFakeDB::reset();
check(
    'healthy: disabling the sole admin is refused',
    true === lockoutThrew(function () {
        Authorization::assertMayDisable(1);
    }),
    $failures,
    $checks
);
check(
    'healthy: disabling a non-admin is allowed',
    false === lockoutThrew(function () {
        Authorization::assertMayDisable(2);
    }),
    $failures,
    $checks
);
ColumnFakeDB::$failColumn = '`uDisabled`';
check(
    'uDisabled read fails: adminExistsGiven() is false',
    false === Authorization::adminExistsGiven([]),
    $failures,
    $checks
);
check(
    'uDisabled read fails: disabling a non-admin is refused',
    true === lockoutThrew(function () {
        Authorization::assertMayDisable(2);
    }),
    $failures,
    $checks
);
check(
    'uDisabled read fails: deleting a role is refused',
    true === lockoutThrew(function () {
        Authorization::assertAdminRemainsAfterDelete('role', [2]);
    }),
    $failures,
    $checks
);
check(
    'uDisabled read fails: assertLocalAdminRemains throws',
    true === lockoutThrew(function () {
        Authorization::assertLocalAdminRemains([]);
    }),
    $failures,
    $checks
);
check(
    'uDisabled read fails: assertInteractiveAdminRemains throws',
    true === lockoutThrew(function () {
        Authorization::assertInteractiveAdminRemains([]);
    }),
    $failures,
    $checks
);
ColumnFakeDB::reset();

// The decision half, with no database: a proposed value replaces the stored
// one, and only a non-zero number is disabled (NULL and '' read as enabled,
// so a column added by an upgrade locks nobody out).
check(
    'disabledUsersGiven: stored non-zero is disabled, NULL/\'\'/0 are not',
    [3] === Authorization::disabledUsersGiven([1 => null, 2 => '', 3 => '1', 4 => '0'], []),
    $failures,
    $checks
);
check(
    'disabledUsersGiven: a proposal replaces the stored value both ways',
    [1] === Authorization::disabledUsersGiven([1 => '0', 3 => '1'], [1 => true, 3 => false]),
    $failures,
    $checks
);

$dbProp->setValue(null, null);

if (count($failures)) {
    fwrite(STDERR, 'FAIL (' . count($failures) . " of $checks):\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok  $checks checks passed\n";
