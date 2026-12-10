<?php
/**
 * FOGBase::_init() must hold the request server variables as strings.
 *
 * filter_input(INPUT_SERVER, ...) answers null when the variable is absent,
 * as SCRIPT_NAME, HTTP_X_REQUESTED_WITH and REQUEST_METHOD are on the CLI.
 * FOGBase::$scriptname, $httpreqwith and $reqmethod then went to stripos(),
 * strtolower(), basename() and preg_match(). PHP 8.1+ deprecates null there
 * (the 8.5 CI lane printed "stripos(): Passing null to parameter #1
 * ($haystack) of type string is deprecated"); PHP 9 makes it a TypeError.
 *
 * Drives the real code: a FOGBase subclass is constructed, which runs
 * _init(), with an error handler already recording every message. The
 * deprecation check can only go red on PHP 8.1+; the string checks go red on
 * every version.
 *
 * Usage: php tests/cli-server-vars-are-strings.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$webroot = dirname(__DIR__) . '/packages/web';
$init = $webroot . '/commons/init.php';
if (!is_readable($init)) {
    fwrite(STDERR, "FAIL: cannot read $init\n");
    exit(1);
}

// tempnam() picks a unique name; swap the file it made for a directory.
$tmp = tempnam(sys_get_temp_dir(), 'fog-cli-server-vars-');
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

// Collected in an object so the handler's writes are visible to the checks.
// Installed before anything loads, so a deprecation from any later step lands.
$messages = new \ArrayObject();
set_error_handler(
    function ($no, $str, $file, $line) use ($messages) {
        $messages->append([$no, $str, $file, $line]);
        return true;
    }
);

require_once $init;
$initiator = new Initiator();

/**
 * Open a private member to reflection. PHP 7.4 needs setAccessible(); 8.1
 * made it a no-op and 8.5 deprecates it, so call it only where it does
 * something.
 */
function cliServerVarsAccessible($reflector)
{
    if (PHP_VERSION_ID < 80100) {
        $reflector->setAccessible(true);
    }
    return $reflector;
}

// Force _init() to run again, whatever init.php already constructed.
$flag = cliServerVarsAccessible(
    new \ReflectionProperty(\FOG\Base\FOGBase::class, '_initialized')
);
$flag->setValue(null, false);
$messages->exchangeArray([]);

// FOGBase is abstract; the constructor is the real entry to _init().
new class extends \FOG\Base\FOGBase {
};

$failures = [];
$checks = 0;

function check($label, $cond, array &$failures, &$checks)
{
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
}

// Read through reflection: the property is documented as string, so a direct
// read lets static analysis call the check always true, but the runtime
// value is what the test is about.
$base = new \ReflectionClass(\FOG\Base\FOGBase::class);
foreach (['scriptname', 'httpreqwith', 'reqmethod'] as $prop) {
    check(
        "\$$prop is a string on the CLI",
        is_string($base->getStaticPropertyValue($prop)),
        $failures,
        $checks
    );
}
check('$ajax is false on the CLI', \FOG\Base\FOGBase::$ajax === false, $failures, $checks);
check('$post is false on the CLI', \FOG\Base\FOGBase::$post === false, $failures, $checks);

$fromFogBase = [];
foreach ($messages as $m) {
    if (basename($m[2]) === 'FOGBase.php') {
        $fromFogBase[] = "{$m[1]} (line {$m[3]})";
    }
}
check(
    'no diagnostic from FOGBase.php during _init(): ' . implode('; ', $fromFogBase),
    [] === $fromFogBase,
    $failures,
    $checks
);

if ($failures) {
    foreach ($failures as $f) {
        fwrite(STDERR, "FAIL: $f\n");
    }
    fwrite(STDERR, count($failures) . " of $checks checks failed\n");
    exit(1);
}
echo "PASS: $checks checks\n";
exit(0);
