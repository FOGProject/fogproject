<?php
/**
 * The router lets FOS reach POST /fos/v1/task/progress with no API
 * credential, and only there.
 *
 * FOS has no API token. The route is public in the router and the handler
 * checks the report token (FosProgress, tests/fos-progress.test.php). What
 * this pins is the router's half, each request in its own process because
 * the router ends the request (the shape of tests/agent-gate-path.test.php):
 *
 *   - with no credential, over plain HTTP, the request reaches the
 *     fostaskprogress handler, which answers 401 for a body with no host;
 *   - it still does with FOG_API_ENABLED off, as service/progress.php does;
 *   - under api/v1 it reaches the handler too, so both OpenAPI documents
 *     list it;
 *   - a GET reaches no handler;
 *   - a sibling path under /fos/v1/ with no credential is refused, so the
 *     public entry is the one path, not the prefix.
 *
 * DB-free: the child uses FogTestHarness::fakeDb(). The CLI child has no
 * request body, so the handler's own checks are covered by the unit test.
 *
 * Usage: php tests/fos-progress-route.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Router {
    /**
     * The real filter_input(), except INPUT_SERVER reads $_SERVER.
     *
     * The CLI SAPI leaves filter_input(INPUT_SERVER, ...) empty, so the
     * dispatcher would see no method and no path. PHP resolves an
     * unqualified call inside FOG\Router to this function first, so it
     * stands in for the web server's table in this test only. The same shim
     * as tests/lib/problem-server-shim.php on the API branches.
     *
     * @param int       $type    The input type.
     * @param string    $name    The key.
     * @param int       $filter  The filter.
     * @param array|int $options The options.
     *
     * @return mixed
     */
    function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
    {
        if (INPUT_SERVER === $type) {
            return array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null;
        }

        return \filter_input($type, $name, $filter, $options);
    }
}

namespace {
    use FOG\Router\Route;

    require_once __DIR__ . '/lib/fog-test-harness.php';

    if ('1' === (string)getenv('FPR_CHILD')) {
        fosRouteChild();
        exit(0);
    }

    /**
     * Construct Route for one request and print what it answered and which
     * route it dispatched. Never asserts -- the parent owns the verdict.
     *
     * @return void
     */
    function fosRouteChild()
    {
        FogTestHarness::boot('fos-progress-route');
        // /system/info reports the release; the harness defines none.
        if (!defined('FOG_VERSION')) {
            define('FOG_VERSION', '1.6.0-test');
        }
        if (!defined('FOG_CHANNEL')) {
            define('FOG_CHANNEL', 'test');
        }
        $webroot = (string)getenv('FPR_WEBROOT');
        $db = FogTestHarness::fakeDb();
        $userVars = \FOG\Base\FOGCore::getClass('User', '', true);
        $userRow = [];
        foreach ($userVars['databaseFields'] as $column) {
            $userRow[$column] = '';
        }
        $userRow['uId'] = 1;
        $userRow['uName'] = 'agentgate';
        $userRow['uAllowAPI'] = 1;
        $userRow['uAPIToken'] = 'sha256:' . hash('sha256', 'usertoken');
        $db->responder = function ($sql) use ($webroot, $userRow) {
            if (false !== strpos($sql, 'globalSettings')) {
                return [
                    ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => (string)getenv('FPR_API')],
                    ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'sha256:' . hash('sha256', 'servertoken')],
                    ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => $webroot],
                ];
            }
            if (false !== strpos($sql, '`users`') && false !== strpos($sql, 'uAPIToken')) {
                return $userRow;
            }
            return null;
        };
        $uri = (string)$_SERVER['REQUEST_URI'];
        $method = (string)$_SERVER['REQUEST_METHOD'];
        foreach (
            [
                '_initialized' => true,
                'requesturi' => $uri,
                'reqmethod' => $method,
                'post' => 'POST' === $method,
                'ajax' => false,
                'httpproto' => 'https',
                'httphost' => '192.168.1.100',
                'remoteaddr' => '192.168.102.20',
                'scriptname' => $webroot . 'api/index.php',
                'querystring' => '',
            ] as $property => $value
        ) {
            FogTestHarness::setStatic('FOGBase', $property, $value);
        }
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
        // The CLI SAPI reports no status until one is set. A web server
        // answers 200 unless told otherwise, and 500 on a fatal error.
        http_response_code(200);
        ob_start();
        register_shutdown_function(
            function () {
                $body = trim((string)ob_get_clean());
                $fatal = error_get_last();
                if ($fatal && in_array($fatal['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                    http_response_code(500);
                }
                $matches = Route::getMatches();
                // false (no match), or the empty array a request that never
                // reached setMatches() leaves: no route was dispatched.
                $name = isset($matches['name'])
                    ? (string)$matches['name']
                    : '-';
                echo 'RESULT ' . (int)http_response_code() . ' ' . $name . ' '
                    . str_replace("\n", ' ', $body) . "\n";
            }
        );
        new Route();
    }

    /**
     * Run one request in a child process.
     *
     * @param string $method  The HTTP method.
     * @param string $uri     The request URI.
     * @param bool   $authed  Whether to send a valid server and user token.
     * @param string $webroot FOG_WEB_ROOT.
     * @param string $api     FOG_API_ENABLED.
     *
     * @return array [int status, string route name or '-', string body];
     *               status 0 when the child printed no result.
     */
    function fosRouteRun($method, $uri, $authed = false, $webroot = '/fog/', $api = '1')
    {
        $env = [
            'FPR_CHILD' => '1',
            'FPR_WEBROOT' => $webroot,
            'FPR_API' => $api,
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ];
        foreach (['HOME', 'TMPDIR'] as $pass) {
            if (false !== getenv($pass)) {
                $env[$pass] = (string)getenv($pass);
            }
        }
        if ($authed) {
            $env['HTTP_FOG_API_TOKEN'] = base64_encode('servertoken');
            $env['HTTP_FOG_USER_TOKEN'] = base64_encode('usertoken');
        }
        $pipes = [];
        // stderr goes to a file, not a pipe: reading stdout to the end first
        // deadlocks once the child's stderr fills a small pipe.
        $errFile = tempnam(sys_get_temp_dir(), 'fpr-err-');
        $proc = proc_open(
            [PHP_BINARY, '-d', 'variables_order=EGPCS', __FILE__],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            null,
            $env
        );
        if (!is_resource($proc)) {
            @unlink($errFile);
            return [0, '-', 'SPAWN FAILED'];
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        $err = (string)file_get_contents($errFile);
        @unlink($errFile);
        if (preg_match('/^RESULT (\d+) (\S+) ?(.*)$/m', (string)$out, $m)) {
            return [(int)$m[1], $m[2], $m[3]];
        }
        return [0, '-', 'NO RESULT: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err))];
    }

    $t = new FogChecks();
    $path = '/fog/fos/v1/task/progress';

    list($code, $name, $body) = fosRouteRun('POST', $path);
    $t->check(
        "no credential reaches the handler (dispatched '$name')",
        'fostaskprogress' === $name
    );
    $t->check(
        "the handler refuses a body with no host (got $code $body)",
        401 === $code && false !== strpos($body, 'Unknown host')
    );
    list($code, $name, $body) = fosRouteRun('POST', $path, false, '/fog/', '0');
    $t->check(
        "with the API switched off it still reaches the handler (got $code '$name')",
        'fostaskprogress' === $name && 401 === $code
    );
    list($code, $name) = fosRouteRun('POST', '/fog/api/v1/fos/v1/task/progress');
    $t->check(
        "under api/v1, with no credential, it reaches the handler (got $code '$name')",
        'fostaskprogress' === $name && 401 === $code
    );
    list($code, $name) = fosRouteRun('GET', $path);
    $t->check(
        "a GET reaches no handler (got $code '$name')",
        '-' === $name
    );
    list($code, $name) = fosRouteRun('POST', '/fog/fos/v1/task/other');
    $t->check(
        "a sibling path with no credential is refused (got $code '$name')",
        401 === $code && '-' === $name
    );

    $t->finish();
}
