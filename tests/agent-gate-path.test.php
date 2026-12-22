<?php
/**
 * The agent certificate gate and the dispatcher judge the same path.
 *
 * THE BUG. Route::__construct() decides whether a request is an agent route
 * by testing the raw path against <webroot>agent/v1/. Route::setMatches()
 * then stripped the webroot from the path BY LENGTH, without checking that
 * the path started with it (AltoRouter's old substr). So, with the webroot
 * /fog/, the request /abc/agent/v1/poll:
 *
 *   - did not start with /fog/agent/v1/, so the gate never ran;
 *   - lost its first four characters, '/abc', and was dispatched as
 *     /agent/v1/poll -- the agent handler, with no certificate checked.
 *
 * Any caller that passed the ordinary token or session test reached the
 * agent handlers that way. A stock Apache or nginx config never sends such a
 * path to api/index.php; a custom reverse proxy or rewrite can.
 *
 * THE FIX. The constructor stores the path it tested (the logical request
 * path) and setMatches() dispatches that value, after a starts-with test of
 * the webroot. A path outside the webroot is not found.
 *
 * WHAT THIS PINS, each request in its own process because the router ends
 * the request (the same shape as tests/agent-routes-ignore-api-switch.test.php):
 *
 *   - /abc/agent/v1/poll and /fo//agent/v1/poll, with a valid API token, are
 *     404 and reach no handler (they reached agentpoll before the fix);
 *   - the same path with no credential is refused;
 *   - paths with `..` segments and double slashes reach no agent handler;
 *   - the webroot itself, with and without its slash, is not found;
 *   - /fog/agent/v1/poll is still answered by the agent gate, with and
 *     without an API token;
 *   - an ordinary public route still answers 200, at /fog/ and at a '/'
 *     webroot, and the agent gate still runs at a '/' webroot.
 *
 * The child reads the dispatched route name from Route::getMatches() at
 * shutdown, so "reached the agent handler" is observed, not inferred.
 *
 * DB-free: the child uses FogTestHarness::fakeDb().
 *
 * Usage: php tests/agent-gate-path.test.php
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

    if ('1' === (string)getenv('AGP_CHILD')) {
        agentGatePathChild();
        exit(0);
    }

    /**
     * Construct Route for one request and print what it answered and which
     * route it dispatched. Never asserts -- the parent owns the verdict.
     *
     * @return void
     */
    function agentGatePathChild()
    {
        FogTestHarness::boot('agent-gate-path');
        // /system/info reports the release; the harness defines none.
        if (!defined('FOG_VERSION')) {
            define('FOG_VERSION', '1.6.0-test');
        }
        if (!defined('FOG_CHANNEL')) {
            define('FOG_CHANNEL', 'test');
        }
        $webroot = (string)getenv('AGP_WEBROOT');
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
                    ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => '1'],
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
     *
     * @return array [int status, string route name or '-', string body];
     *               status 0 when the child printed no result.
     */
    function agentGatePathRun($method, $uri, $authed = false, $webroot = '/fog/')
    {
        $env = [
            'AGP_CHILD' => '1',
            'AGP_WEBROOT' => $webroot,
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
        $errFile = tempnam(sys_get_temp_dir(), 'agp-err-');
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

    // The finding: a path outside the webroot, the same length as it.
    foreach (['/abc/agent/v1/poll', '/fo//agent/v1/poll'] as $uri) {
        list($code, $name, $body) = agentGatePathRun('POST', $uri, true);
        $t->check(
            "$uri with an API token reaches no handler (dispatched '$name')",
            '-' === $name
        );
        $t->check(
            "$uri with an API token is 404 (got $code $body)",
            404 === $code
        );
        list($code, $name) = agentGatePathRun('POST', $uri, false);
        $t->check(
            "$uri with no credential is refused and reaches no handler (got $code '$name')",
            401 === $code && '-' === $name
        );
    }
    list($code, $name) = agentGatePathRun('GET', '/abc/agent/v1/payload/snapin/1', true);
    $t->check(
        "a GET agent route outside the webroot is 404 too (got $code '$name')",
        404 === $code && '-' === $name
    );

    // `..` and double slashes are never resolved: no agent handler.
    foreach (
        [
            '/fog/../fog/agent/v1/poll',
            '/fog/x/../agent/v1/poll',
            '/x/../fog/agent/v1/poll',
            '/fog//agent/v1/poll',
            '//fog/agent/v1/poll',
        ] as $uri
    ) {
        list($code, $name) = agentGatePathRun('POST', $uri, true);
        $t->check(
            "$uri reaches no agent handler and is 404 (got $code '$name')",
            0 !== strpos($name, 'agent') && 404 === $code
        );
    }

    // The webroot itself, with and without its slash, is not a route.
    foreach (['/fog', '/fog/'] as $uri) {
        list($code, $name) = agentGatePathRun('GET', $uri, true);
        $t->check("$uri is 404 (got $code '$name')", 404 === $code && '-' === $name);
    }

    // The real agent path is still gated, with or without an API token.
    foreach ([false, true] as $authed) {
        list($code, $name, $body) = agentGatePathRun('POST', '/fog/agent/v1/poll', $authed);
        $t->check(
            '/fog/agent/v1/poll ' . ($authed ? 'with' : 'without')
                . " an API token gets the agent gate's 401 (got $code '$name')",
            401 === $code && false !== strpos($body, '"reason":"no_client_certificate"')
        );
    }

    // An ordinary route still works, at /fog/ and at a '/' webroot.
    list($code, $name) = agentGatePathRun('GET', '/fog/system/info');
    // /system/[status|info] is one route, named 'status'.
    $t->check("/fog/system/info is 200 (got $code '$name')", 200 === $code && 'status' === $name);
    list($code, $name) = agentGatePathRun('GET', '/system/info', false, '/');
    $t->check("/system/info at a '/' webroot is 200 (got $code '$name')", 200 === $code && 'status' === $name);
    list($code, $name, $body) = agentGatePathRun('POST', '/agent/v1/poll', true, '/');
    $t->check(
        "/agent/v1/poll at a '/' webroot gets the agent gate's 401 (got $code '$name')",
        401 === $code && false !== strpos($body, '"reason":"no_client_certificate"')
    );
    list($code, $name) = agentGatePathRun('GET', '/fog/system/info', false, '/');
    $t->check(
        "/fog/system/info at a '/' webroot is not the info route (got $code '$name')",
        200 !== $code && '-' === $name
    );

    $t->finish();
}
