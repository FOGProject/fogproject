<?php
/**
 * Shared rig for the tests that build the REAL Route for one request (ADR 0050).
 *
 * Route::__construct() authenticates, dispatches and ends the request, so a
 * case runs in a php-cgi child (tests/lib/problem-cgi.php) and the parent reads
 * the real status, headers, body and PHP error log. The database is a fake that
 * answers the settings, one API user and, when asked, one `os` row. A test file
 * calls apiRouteChild() when SNAP_CHILD=1 is in its environment, and
 * apiRouteRun() from the parent.
 *
 * DB-free. Every temporary file is made by the harness or problem-cgi.php.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

use FOG\Router\Route;

require_once __DIR__ . '/fog-test-harness.php';
require_once __DIR__ . '/problem-cgi.php';

/**
 * One request, in its own process. The real emitter ends it.
 *
 * @return void
 */
function apiRouteChild()
{
    FogTestHarness::boot('api-route-cgi');
    // A fixed release, so a golden does not move with the commit count.
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.6.0-snapshot');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'snapshot');
    }
    // php-cgi answers NULL to filter_input(INPUT_SERVER); see the shim.
    require_once __DIR__ . '/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    $apiEnabled = '0' === (string)getenv('SNAP_API_ENABLED') ? '0' : '1';
    $withOsRow = '1' === (string)getenv('SNAP_OS_ROW');
    // The webroot is /fog/ unless a case names another (the empty-base '/'
    // install puts the API at /api/...).
    $webroot = '' !== (string)getenv('SNAP_WEBROOT') ? (string)getenv('SNAP_WEBROOT') : '/fog/';
    $userVars = \FOG\Base\FOGCore::getClass('User', '', true);
    $userRow = [];
    foreach ($userVars['databaseFields'] as $column) {
        $userRow[$column] = '';
    }
    $userRow['uId'] = 1;
    $userRow['uName'] = 'snapshot';
    $userRow['uAllowAPI'] = 1;
    $userRow['uAPIToken'] = 'usertoken';
    $osVars = \FOG\Base\FOGCore::getClass('OS', '', true);
    $osRow = [];
    foreach ($osVars['databaseFields'] as $column) {
        $osRow[$column] = '';
    }
    $osRow['osID'] = 1;
    $osRow['osName'] = 'before';
    $db->responder = function ($sql, $params) use ($userRow, $osRow, $withOsRow, $apiEnabled, $webroot) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => $apiEnabled],
                ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'servertoken'],
                ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => $webroot],
            ];
        }
        if (false !== strpos($sql, '`users`') && false !== strpos($sql, 'uAPIToken')) {
            // load() reads one flat row.
            return $userRow;
        }
        if ($withOsRow && false !== strpos($sql, '`os`') && false !== strpos($sql, 'WHERE `osID`')) {
            return $osRow;
        }

        return null;
    };
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    foreach (
        [
            '_initialized' => true,
            'requesturi' => $uri,
            'reqmethod' => (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'post' => 'POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            'ajax' => false,
            'httpproto' => 'https',
            'httphost' => '192.168.1.100',
            'remoteaddr' => '192.168.102.20',
            'scriptname' => $webroot . 'api/index.php',
            'querystring' => (string)($_SERVER['QUERY_STRING'] ?? ''),
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    // The two writers of a Link header, in either order, with no route
    // between them.
    $scenario = (string)getenv('SNAP_SCENARIO');
    if ('' !== $scenario) {
        $page = ['nextUrl' => '/fog/api/v1/os?start=2&length=2'];
        if ('link-deprecation-first' === $scenario) {
            \FOG\Router\Deprecation::signal('item one', 1796860800, 'Sun, 01 Nov 2027 00:00:00 GMT', 'https://example.test/m');
            \FOG\Router\Deprecation::signal('item one', 1796860800, null, 'https://example.test/m');
            Route::emitLinkHeader($page);
        } else {
            Route::emitLinkHeader($page);
            \FOG\Router\Deprecation::signal('item one', 1796860800, null, 'https://example.test/m');
        }
        echo "SCENARIO\n";
        exit(0);
    }
    new Route();
    echo "RETURNED\n";
}

/**
 * Runs one request for the parent.
 *
 * @param string $script The test file, which calls apiRouteChild().
 * @param string $method The HTTP method.
 * @param string $uri    The request URI, with the webroot and the query.
 * @param string $body   The raw request body.
 * @param bool   $authed Whether to send the server token and a user token.
 * @param array  $env    More CGI environment, e.g. SNAP_API_ENABLED => '0'.
 *
 * @return array status, type (Content-Type), headers, body (the request id
 *               normalized), log, raw.
 */
function apiRouteRun($script, $method, $uri, $body = '', $authed = false, array $env = [])
{
    $query = (string)parse_url($uri, PHP_URL_QUERY);
    $env += [
        'SNAP_CHILD' => '1',
        'REQUEST_METHOD' => $method,
        'REQUEST_URI' => $uri,
        'QUERY_STRING' => $query,
    ];
    if ($authed) {
        $env['HTTP_FOG_API_TOKEN'] = base64_encode('servertoken');
        $env['HTTP_FOG_USER_TOKEN'] = base64_encode('usertoken');
    }
    $r = problemCgi($script, 'route', $env, $body);

    return [
        'status' => $r['status'],
        'type' => (string)($r['headers']['content-type'] ?? ''),
        'headers' => $r['headers'],
        'body' => preg_replace('/urn:fog:request:[0-9a-f]{32}/', 'urn:fog:request:ID', $r['body']),
        'log' => $r['log'],
        'raw' => $r['raw'],
    ];
}
