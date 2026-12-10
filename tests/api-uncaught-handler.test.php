<?php
/**
 * A real dispatch whose handler throws a \TypeError answers a clean 500
 * (ADR 0049 rules 5 and 6).
 *
 * Route::__construct() installs an exception handler and sends the
 * FOG-Request-Id header before it dispatches. Nothing else in the suite runs
 * the constructor to the end of a request, so this does: a php-cgi child
 * (tests/lib/problem-cgi.php) builds the router, a plugin declares a public
 * /ext/ route through the real API_PLUGIN_ROUTES hook, the dispatcher matches
 * it, and the handler passes a string to an int parameter.
 *
 * Without the handler the TypeError is a PHP fatal whose text depends on
 * display_errors. Pinned here:
 *
 *  - status 500 and a problem document;
 *  - nothing of the exception in the body: not its message, its file, its
 *    class, nor the word "TypeError";
 *  - the FOG-Request-Id header equals the id in `instance`;
 *  - the cause is in the log under that same id.
 *
 * The database is the fake from FogTestHarness. The request statics are
 * preset, as tests/agent-routes-ignore-api-switch.test.php does.
 *
 * Usage: php tests/api-uncaught-handler.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--case=')) {
        $childCase = substr($arg, 7);
    }
}
if (null === $childCase && isset($_GET['case'])) {
    $childCase = (string)$_GET['case'];
}

/**
 * The text the handler's failure carries. It must reach the log only.
 */
const UNCAUGHT_PROBE = 'probe-handler-argument';

if (null !== $childCase) {
    uncaughtRunChild();
    exit(0);
}

/**
 * Builds the router for one request, as the entry point does.
 *
 * @return void
 */
function uncaughtRunChild()
{
    FogTestHarness::boot('uncaught-handler-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    $db->responder = function ($sql) {
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        return [
            ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => '1'],
            ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'test'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog/'],
        ];
    };
    foreach (
        [
            '_initialized' => true,
            'requesturi' => '/fog/ext/probe/boom',
            'reqmethod' => 'GET',
            'post' => false,
            'ajax' => false,
            'httpproto' => 'https',
            'httphost' => '192.168.1.100',
            'remoteaddr' => '192.168.102.20',
            'scriptname' => '/fog/api/index.php',
            'querystring' => '',
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    $known = new \ReflectionProperty(FOG\Base\HookManager::class, 'knownEvents');
    if (PHP_VERSION_ID < 80100) {
        $known->setAccessible(true);
    }
    $known->setValue(null, ['API_PLUGIN_ROUTES' => true]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'API_PLUGIN_ROUTES',
        static function (array $args) {
            $args['routes'][] = [
                'name' => 'probeboom',
                'path' => '/ext/probe/boom',
                'method' => 'GET',
                'auth' => 'public',
                'handler' => static function () {
                    // A TypeError, which the routes' catch (\Exception) misses.
                    // The round trip hides the constant's literal type from
                    // phpstan, which would otherwise reject the bad call below.
                    $value = unserialize(serialize(UNCAUGHT_PROBE));

                    return (static function (int $n) {
                        return $n;
                    })($value);
                }
            ];
        }
    );
    new Route();
    echo "RETURNED\n";
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the uncaught-handler case did not run');
    echo "SKIP: no php-cgi binary\n";
    exit(0);
}

$r = problemCgi(
    __FILE__,
    'boom',
    ['REQUEST_URI' => '/fog/ext/probe/boom', 'HTTP_ACCEPT' => 'application/json']
);
$j = json_decode($r['body'], true);
$generic = 'An internal error occurred. Quote the reference in instance to the administrator.';

$t->check("the request answers 500 (got {$r['status']}: {$r['raw']})", 500 === $r['status']);
$t->check('the body is a problem document with code server.internal', is_array($j)
    && 'server.internal' === ($j['code'] ?? null) && 500 === ($j['status'] ?? null)
    && isset($j['type'], $j['title'], $j['instance']));
$t->check('detail and error are the generic sentence', is_array($j)
    && $generic === ($j['detail'] ?? null) && $generic === ($j['error'] ?? null));
foreach ([UNCAUGHT_PROBE, 'TypeError', '.php', 'Stack trace', '#0 '] as $marker) {
    $t->check("the body does not carry `$marker`", false === strpos($r['body'], $marker));
}
// PHP 7.4 says "must be of the type int", PHP 8 says "must be of type int".
$typeText = '/must be of (the )?type int/';
$t->check('the body does not carry the TypeError text', 0 === preg_match($typeText, $r['body']));
$id = is_array($j) ? substr((string)($j['instance'] ?? ''), strlen('urn:fog:request:')) : '';
$t->check('instance carries a request id', 1 === preg_match('/^[0-9a-f]{32}$/', $id));
$t->check(
    'the FOG-Request-Id header equals the id in instance',
    $id === ($r['headers']['fog-request-id'] ?? null)
);
$t->check(
    'the log holds the cause under that id',
    false !== strpos($r['log'], "FOG API $id ")
    && false !== strpos($r['log'], 'TypeError')
    && 1 === preg_match($typeText, $r['log'])
);

$t->finish();
