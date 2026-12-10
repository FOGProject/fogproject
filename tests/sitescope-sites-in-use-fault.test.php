<?php
/**
 * SiteScope::sitesInUse() must not read a failed count as "no sites" (#2661).
 *
 * "No sites in use" turns the whole site boundary off: inScope() allows,
 * filterInScope() passes every id, the bounded-user lookups apply no
 * boundary. So a failed read of the count must answer true (boundary on)
 * and must not be cached. The one failure that still means "none" is MySQL
 * 1146, the missing `sites` table of the pre-migration window.
 *
 * Every case drives the real SiteScope::sitesInUse() through a fake PDODB
 * injected into the FOGBase::$DB static. No database is needed.
 *
 * Usage: php tests/sitescope-sites-in-use-fault.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\SiteScope;

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

$tmp = sys_get_temp_dir() . '/fog-sitescope-fault-test-' . getmypid();
@mkdir($tmp . '/cache', 0700, true);
@mkdir($tmp . '/log', 0700, true);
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

// The constructor only registers the autoloader; startInit() needs MySQL
// and is never called.
if (!defined('FOG_CACHE_DIR')) {
    define('FOG_CACHE_DIR', $tmp . '/cache');
}
if (!defined('FOG_LOG_DIR')) {
    define('FOG_LOG_DIR', $tmp . '/log');
}
if (!defined('FOG_PLUGIN_DIR')) {
    define('FOG_PLUGIN_DIR', $tmp . '/plugins');
}

require_once $init;
$initiator = new Initiator();

if (!class_exists(\FOG\Auth\SiteScope::class, true)) {
    fwrite(STDERR, "FAIL: SiteScope does not resolve\n");
    exit(1);
}

$failures = [];
$checks = 0;

function sisfCheck($label, $cond, array &$failures, &$checks)
{
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

/**
 * Stands in for PDODB. The responder returns a row/rows, or one of:
 *   ['__ERROR__' => code]       query() fails with that errorCode
 *   ['__FETCHERROR__' => true]  fetch() fails
 * and it may throw. Mirrors PDODB's query()->fetch()->get() chain.
 */
class SisfFakeDB
{
    public $error = false;
    public $errorCode = 0;
    private $_responder;
    private $_result;

    public function __construct(callable $responder)
    {
        $this->_responder = $responder;
    }

    public function query($sql, $a = [], $params = [])
    {
        $this->error = false;
        $this->errorCode = 0;
        $this->_result = call_user_func($this->_responder, $sql, $params);
        if (is_array($this->_result) && isset($this->_result['__ERROR__'])) {
            $this->error = 'failed';
            $this->errorCode = $this->_result['__ERROR__'];
        }
        return $this;
    }

    public function fetch($mode = null, $type = '')
    {
        if (is_array($this->_result) && isset($this->_result['__FETCHERROR__'])) {
            $this->error = 'fetch failed';
        }
        return $this;
    }

    public function get($field = '')
    {
        return $this->_result;
    }
}

$dbProp = new \ReflectionProperty(\FOG\Base\FOGBase::class, 'DB');
if (PHP_VERSION_ID < 80100) {
    $dbProp->setAccessible(true);
}

/**
 * Installs a fake whose `sites` count answers $sitesAnswer (a callable or a
 * value) and whose membership reads answer: user 3 is in site 1, host 7 is
 * in site 1, host 5 is in no site. Caches are reset.
 */
$sisfInstall = function ($sitesAnswer) use ($dbProp) {
    $db = new SisfFakeDB(
        function ($sql, $params) use ($sitesAnswer) {
            // The catch-all membership probe, before the plain count: it
            // also mentions `sites`.
            if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
                return ['cnt' => 0];
            }
            if (false !== strpos($sql, 'IS NOT NULL LIMIT 1')) {
                return ['cnt' => 0];
            }
            if (false !== strpos($sql, 'FROM `sites`')) {
                if (is_callable($sitesAnswer)) {
                    return call_user_func($sitesAnswer);
                }
                return $sitesAnswer;
            }
            if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
                return [['siteID' => 1]];
            }
            if (false !== strpos($sql, 'SELECT DISTINCT')) {
                return [['oid' => 7]];
            }
            // Single-object membership count.
            return ['cnt' => ((int)$params['oid'] === 7) ? 1 : 0];
        }
    );
    $dbProp->setValue(null, $db);
    SiteScope::forgetCaches();
    return $db;
};

// (a) 1146: the pre-migration state, unchanged. Not in use, and cached.
$calls = 0;
$sisfInstall(
    function () use (&$calls) {
        $calls++;
        return ['__ERROR__' => 1146];
    }
);
sisfCheck('(a) error 1146: not in use', SiteScope::sitesInUse() === false, $failures, $checks);
SiteScope::sitesInUse();
sisfCheck('(a) error 1146: answer is cached', 1 === $calls, $failures, $checks);

// (b) any other error code: in use, and NOT cached.
$sisfInstall(['__ERROR__' => 2006]);
sisfCheck('(b) error 2006: in use', SiteScope::sitesInUse() === true, $failures, $checks);
$sisfInstall(['__ERROR__' => 2006]);
SiteScope::sitesInUse();
// Same process, same caches: swap only the DB, keep the caches.
$dbProp->setValue(null, new SisfFakeDB(function ($sql, $params) {
    return ['cnt' => 0];
}));
sisfCheck(
    '(b) error 2006: fault not cached, next healthy cnt=0 reads not in use',
    SiteScope::sitesInUse() === false,
    $failures,
    $checks
);

// (c) fetch error: in use.
$sisfInstall(['__FETCHERROR__' => true]);
sisfCheck('(c) fetch error: in use', SiteScope::sitesInUse() === true, $failures, $checks);

// (d) exception from query(): in use.
$sisfInstall(
    function () {
        throw new \Exception('gone away');
    }
);
sisfCheck('(d) exception: in use', SiteScope::sitesInUse() === true, $failures, $checks);

// (e) healthy.
$sisfInstall(['cnt' => 0]);
sisfCheck('(e) healthy cnt=0: not in use', SiteScope::sitesInUse() === false, $failures, $checks);
$sisfInstall(['cnt' => 3]);
sisfCheck('(e) healthy cnt=3: in use', SiteScope::sitesInUse() === true, $failures, $checks);

// (f) end to end. During a fault a scoped user (3: site 1 only) must not be
// allowed everything. Host 7 is in site 1, host 5 is in no site.
$sisfInstall(['__ERROR__' => 2006]);
sisfCheck(
    '(f) fault: inScope denies a host outside the user\'s site',
    SiteScope::inScope('host', 5, 3) === false,
    $failures,
    $checks
);
sisfCheck(
    '(f) fault: inScope still allows a host in the user\'s site',
    SiteScope::inScope('host', 7, 3) === true,
    $failures,
    $checks
);
$sisfInstall(['__ERROR__' => 2006]);
sisfCheck(
    '(f) fault: filterInScope does not pass every id',
    SiteScope::filterInScope('host', [5, 7, 9], 3) === [7],
    $failures,
    $checks
);

if ($failures) {
    fwrite(STDERR, "FAIL ($checks checks):\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "PASS: $checks checks\n";
exit(0);
