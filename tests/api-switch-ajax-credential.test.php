<?php
/**
 * X-Requested-With must not open a sign-in while the API is off (GH-3601).
 *
 * While FOG_API_ENABLED is off, Route answers 308, but it lets an AJAX
 * request through for the web interface, which reads the API with its browser
 * session. The client sets that header, so a script that added it reached the
 * token and password sign-in.
 *
 * With the switch off, a request with no session that presents an API
 * credential on a route that needs a sign-in, or that asks for the OAuth token
 * path, now gets the same 308. The refusal comes before RateLimit and every credential test, so it must
 * leave NO statement on the database beyond the settings read: no token
 * lookup, no rate count, no audit row. The child counts every other
 * statement, with the rate limiter on. The same requests with the switch on
 * are the control: they do touch the database.
 *
 * Unaffected: a signed-in session, a request with no credential, the agent
 * routes, and the routes that need no sign-in (system/status, system/info,
 * bandwidth, a plugin's public path, FOS progress), whatever they carry.
 *
 * Each case runs in its own process because Route ends the request. The
 * request statics are preset, as in agent-routes-ignore-api-switch.test.php.
 *
 * Usage: php tests/api-switch-ajax-credential.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// A child is a php-cgi run with the case in the query string.
$childCase = isset($_GET['case']) ? (string)$_GET['case'] : null;
if (null !== $childCase) {
    apiAjaxRunChild($childCase);
    exit(0);
}

/**
 * Construct Route for one request and print what it answered.
 *
 * @param string $encoded base64 of the case JSON.
 *
 * @return void
 */
function apiAjaxRunChild($encoded)
{
    $case = json_decode((string)base64_decode($encoded), true);
    FogTestHarness::boot('api-switch-ajax-credential');
    // php-cgi answers NULL to filter_input(INPUT_SERVER), which reads the
    // legacy token headers; the shim reads $_SERVER instead.
    require_once __DIR__ . '/lib/problem-server-shim.php';
    // An enrolled agent: the certificate passes, and the fake database below
    // binds it to a host.
    $enrolled = !empty($case['enrolled']);
    if ($enrolled) {
        require_once __DIR__ . '/lib/agent-principal-shim.php';
    }
    $db = FogTestHarness::fakeDb();
    $settings = [
        'FOG_API_ENABLED' => $case['enabled'],
        // Stored hashed (#3169). The header carries the plain value.
        'FOG_API_TOKEN' => \FOG\Base\FOGBase::apiTokenHash('test'),
        'FOG_WEB_ROOT' => '/fog/',
        // On, so a rate count or a blocked-source read would show.
        'FOG_API_RATE_LIMIT_ENABLED' => '1',
    ];
    $db->responder = function ($sql) use ($settings, $enrolled) {
        if ($enrolled && false !== strpos($sql, 'FROM `hostAgents`')) {
            return [[
                'hostID' => 3, 'os' => 'linux', 'fingerprint' => str_repeat('a', 64),
                'notAfter' => null, 'version' => '1.0.0', 'updateState' => '', 'checkin' => null
            ]];
        }
        if ($enrolled && false !== strpos($sql, 'FROM `hosts`')) {
            return ['hostID' => 3, 'hostName' => 'agent01'];
        }
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        $rows = [];
        foreach ($settings as $key => $value) {
            $rows[] = ['settingKey' => $key, 'settingValue' => $value];
        }
        return $rows;
    };
    $_SERVER['HTTPS'] = 'on';
    // The dispatcher reads the method through filter_input().
    $_SERVER['REQUEST_METHOD'] = $case['method'];
    $_SERVER['REMOTE_ADDR'] = '192.168.102.20';
    foreach ($case['server'] as $key => $value) {
        $_SERVER[$key] = $value;
    }
    // system/status reports the release.
    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '1.8.0-test');
    }
    if (!defined('FOG_CHANNEL')) {
        define('FOG_CHANNEL', 'test');
    }
    foreach (
        [
            'mySchema' => FOG_SCHEMA,
            '_schemaCurrent' => true,
            '_initialized' => true,
            'requesturi' => $case['uri'],
            'reqmethod' => $case['method'],
            'post' => 'POST' === $case['method'],
            'ajax' => $case['ajax'],
            'httpproto' => 'https',
            'httphost' => '192.168.1.100',
            'remoteaddr' => '192.168.102.20',
            'scriptname' => '/fog/api/index.php',
            'querystring' => '',
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    // What a plugin declares through API_PLUGIN_ROUTES, already validated.
    FogTestHarness::setStatic(
        'Route',
        '_pluginRoutes',
        [
            [
                'name' => 'signIn',
                'method' => 'GET',
                'path' => '/ext/demo/start',
                'handler' => 'phpversion',
                'permission' => 'host.view',
                'auth' => 'public'
            ],
        ]
    );
    if (!empty($case['session'])) {
        // A browser session: LoadGlobals would have bound this user from the
        // cookie before Route ran.
        $user = new User();
        $user->set('id', 7);
        $user->set('name', 'sessionuser');
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    }
    // Statements the fixture itself made are not Route's: count from here.
    $seen = count($db->log);
    $seenPdo = count($db->pdo->log);
    ob_start();
    register_shutdown_function(
        function () use ($db, $seen, $seenPdo) {
            $body = trim((string)ob_get_clean());
            $other = [];
            $all = array_merge(
                array_slice($db->log, $seen),
                array_slice($db->pdo->log, $seenPdo)
            );
            foreach ($all as $sql) {
                // storageEpoch is the time zone read the session test causes
                // in this fixture; it is no lookup, count or audit row.
                if (false === strpos($sql, 'globalSettings')
                    && false === strpos($sql, '`storageEpoch`')
                ) {
                    $other[] = $sql;
                }
            }
            echo 'RESULT ' . (int)http_response_code() . ' ' . count($other) . ' '
                . base64_encode(implode("\n", headers_list())) . ' '
                . base64_encode((string)json_encode($other)) . ' '
                . str_replace("\n", ' ', $body) . "\n";
        }
    );
    new FOG\Router\Route();
}

/**
 * Run one request in a child process.
 *
 * @param string $enabled FOG_API_ENABLED.
 * @param array  $server  $_SERVER entries.
 * @param string $uri     The request URI.
 * @param string $method  The request method.
 * @param bool   $session Whether a signed-in session user exists.
 *
 * @param bool   $enrolled Whether the request comes from an enrolled agent.
 * @param bool   $ajax     Whether the request is an AJAX request.
 *
 * @return array [int status, int other statements, string body, string headers,
 *               string those statements as JSON]
 */
function apiAjaxChild(
    $enabled,
    array $server,
    $uri,
    $method = 'GET',
    $session = false,
    $enrolled = false,
    $ajax = true
) {
    $case = base64_encode(
        (string)json_encode(
            [
                'enabled' => $enabled,
                'server' => $server,
                'uri' => $uri,
                'method' => $method,
                'session' => $session,
                'enrolled' => $enrolled,
                'ajax' => $ajax,
            ]
        )
    );
    $pipes = [];
    // stderr goes to a file: reading stdout to the end first deadlocks once
    // the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'asac-err-');
    // php-cgi, not the CLI SAPI: the CLI records no headers, and Location is
    // what this test reads.
    $proc = proc_open(
        array_merge([problemCgiBinary(), '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => 'GET',
            'QUERY_STRING' => 'case=' . rawurlencode($case),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return [0, -1, 'SPAWN FAILED', '', ''];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (preg_match('/^RESULT (\d+) (\d+) (\S*) (\S*) ?(.*)$/m', (string)$out, $m)) {
        return [(int)$m[1], (int)$m[2], $m[5], (string)base64_decode($m[3]), (string)base64_decode($m[4])];
    }
    return [0, -1, 'NO RESULT: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err)), '', ''];
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the request cases did not run');
    $t->skip("no php-cgi binary");
}
$location = 'Location: https://192.168.1.100/fog/management/index.php';
$credentials = [
    'Bearer' => ['HTTP_AUTHORIZATION' => 'Bearer fog_notarealtoken'],
    'a bare Bearer' => ['HTTP_AUTHORIZATION' => 'Bearer'],
    'Basic' => ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('nobody:nothing')],
    'Basic decoded by PHP' => ['PHP_AUTH_USER' => 'nobody', 'PHP_AUTH_PW' => 'nothing'],
    // Where Apache puts the header after a rewrite.
    'a redirected Bearer' => ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer fog_notarealtoken'],
    'a redirected Basic' => ['REDIRECT_HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('nobody:nothing')],
    'fog-api-token' => ['HTTP_FOG_API_TOKEN' => base64_encode('test')],
    'fog-user-token' => ['HTTP_FOG_USER_TOKEN' => base64_encode('nouser')],
    'the legacy header pair' => [
        'HTTP_FOG_API_TOKEN' => base64_encode('test'),
        'HTTP_FOG_USER_TOKEN' => base64_encode('nouser'),
    ],
];
$uris = ['/fog/host', '/fog/api/v1/host'];

// Switch off, no session, a credential: refused like any other request.
foreach ($credentials as $label => $credential) {
    foreach ($uris as $uri) {
        list($code, $other, $body, $headers) = apiAjaxChild('0', $credential, $uri);
        $t->check(
            "off: AJAX + $label on $uri is 308 to the management page (got $code $body)",
            308 === $code && false !== strpos($headers, $location)
        );
        $t->check("off: AJAX + $label on $uri touches no table ($other)", 0 === $other);
    }
}

// The token endpoint is a sign-in whatever the request presents. It exists on
// /api/v1 only; the unversioned spelling is a 404 as before.
foreach (
    [
        'no credential' => [],
        'Basic' => $credentials['Basic'],
        'Bearer' => $credentials['Bearer'],
    ] as $label => $credential
) {
    foreach (['/fog/api/v1/oauth/token', '/fog/api/v1/oauth/token/'] as $uri) {
        list($code, $other, $body, $headers) = apiAjaxChild('0', $credential, $uri, 'POST');
        $t->check(
            "off: AJAX + $label on $uri is 308 (got $code $body)",
            308 === $code && false !== strpos($headers, $location)
        );
        $t->check("off: AJAX + $label on $uri touches no table ($other)", 0 === $other);
    }
}
list($code) = apiAjaxChild('0', [], '/fog/oauth/token', 'POST');
$t->check("off: the unversioned oauth/token is still 404 (got $code)", 404 === $code);

// A signed-in session keeps working, also behind a web server with Basic auth.
foreach (['nothing else' => [], 'Basic' => $credentials['Basic']] as $label => $credential) {
    foreach ($uris as $uri) {
        list($code, , $body) = apiAjaxChild('0', $credential, $uri, 'GET', true);
        $t->check(
            "off: AJAX + a session + $label on $uri passes (got $code $body)",
            0 !== $code && 308 !== $code && 401 !== $code
        );
    }
}

// No session and no credential: the answer the web interface relies on.
foreach ($uris as $uri) {
    list($code) = apiAjaxChild('0', [], $uri);
    $t->check("off: AJAX with nothing on $uri is still 401 (got $code)", 401 === $code);
}

// The routes the switch never governed.
list($code, , $body) = apiAjaxChild('0', $credentials['Bearer'], '/fog/agent/v1/poll');
$t->check(
    "off: an agent route with a Bearer header reaches its own gate (got $code $body)",
    401 === $code && false !== strpos($body, 'no_client_certificate')
);
list($code) = apiAjaxChild('0', $credentials['Bearer'], '/fog/agent/v1/enroll', 'POST');
$t->check("off: agent enroll with a Bearer header is not redirected (got $code)", 0 !== $code && 308 !== $code);
// The gate reads the public flag after the agent gate sets it, so a bound
// agent is not refused for a header it carries.
foreach (['Bearer', 'Basic'] as $label) {
    list($code, , $body, , $sql) = apiAjaxChild('0', $credentials[$label], '/fog/agent/v1/poll', 'POST', false, true);
    $t->check(
        "off: an enrolled agent with $label is past both gates (got $code $body)",
        0 !== $code && 308 !== $code && 401 !== $code && false !== strpos($sql, 'hostAgents')
    );
}
foreach (['nothing' => [], 'Basic' => $credentials['Basic']] as $label => $credential) {
    list($code, , $body) = apiAjaxChild('0', $credential, '/fog/ext/demo/start');
    $t->check("off: a public plugin path with $label is served (got $code $body)", 200 === $code);
}
// The router counts the /api/v1 spelling of a public path as public too: it
// tests no credential there. So the gate leaves it its answer, unlike the
// first gate, which refuses that spelling to a request that is not AJAX.
list($code, , $body) = apiAjaxChild('0', $credentials['Basic'], '/fog/api/v1/ext/demo/start');
$t->check("off: the /api/v1 spelling of a public plugin path with Basic is served (got $code $body)", 200 === $code);
// RateLimit::_prune() runs on a random request, so its statement says nothing
// about the credential.
$withoutPrune = static function ($sql) {
    return array_values(preg_grep('/^DELETE FROM `apiRateLimits`/', (array)json_decode($sql, true), PREG_GREP_INVERT));
};
// A route that needs no sign-in answers the same with a credential it never
// reads (Basic for a proxy) as without one: same status, same statements.
foreach (['/fog/system/status', '/fog/system/info', '/fog/bandwidth/eth0'] as $path) {
    foreach ([$path, str_replace('/fog/', '/fog/api/v1/', $path)] as $uri) {
        list($plain, , , , $plainSql) = apiAjaxChild('0', [], $uri);
        foreach (['Basic', 'Bearer'] as $label) {
            list($code, , $body, , $sql) = apiAjaxChild('0', $credentials[$label], $uri);
            $t->check(
                "off: $uri with $label keeps its answer (got $code, without $plain)",
                200 === $plain && $code === $plain
            );
            $t->check("off: $uri with $label tests no credential ($sql)", [] !== $withoutPrune($sql) && $withoutPrune($sql) === $withoutPrune($plainSql));
        }
    }
}
foreach (['/fog/system/status', '/fog/api/v1/system/status'] as $uri) {
    list($code) = apiAjaxChild('0', [], $uri);
    $t->check("off: $uri with no credential is served (got $code)", 200 === $code);
}

// FOS progress is public, so it reaches its handler with or without a
// credential. The handler refuses the unknown machine.
foreach (['nothing' => [], 'Bearer' => $credentials['Bearer'], 'Basic' => $credentials['Basic']] as $label => $credential) {
    list($code, , $body) = apiAjaxChild('0', $credential, '/fog/fos/v1/task/progress', 'POST', false, false, false);
    $t->check(
        "off: FOS progress with $label reaches its handler (got $code $body)",
        401 === $code && false !== strpos($body, 'Unknown host')
    );
}
// Any other FOS path needs a sign-in. The first gate lets FOS paths pass, so
// the second gate refuses the credential, AJAX or not.
foreach (['AJAX' => true, 'no AJAX' => false] as $label => $ajax) {
    list($code, $other, $body, $headers) = apiAjaxChild(
        '0',
        $credentials['Bearer'],
        '/fog/fos/v1/task/other',
        'POST',
        false,
        false,
        $ajax
    );
    $t->check(
        "off: $label + Bearer on another FOS path is 308 (got $code $body)",
        308 === $code && false !== strpos($headers, $location)
    );
    $t->check("off: $label + Bearer on another FOS path touches no table ($other)", 0 === $other);
}
// Version 2 answers 503 by itself, before any credential test.
list($code, $other, $body) = apiAjaxChild('0', $credentials['Bearer'], '/fog/api/v2/hosts');
$t->check("off: AJAX + Bearer on /api/v2 is 503 (got $code $body)", 503 === $code);
$t->check("off: AJAX + Bearer on /api/v2 runs no credential statement ($other)", 0 === $other);

// The control: with the switch on, the same requests reach the credential
// test, which uses the database.
foreach (['Bearer', 'Basic', 'the legacy header pair'] as $label) {
    foreach ($uris as $uri) {
        list($code, $other, $body) = apiAjaxChild('1', $credentials[$label], $uri);
        $t->check(
            "on: AJAX + $label on $uri reaches the credential test (got $code, $other statements)",
            (401 === $code || 403 === $code) && $other > 0
        );
    }
}
list($code, $other) = apiAjaxChild('1', $credentials['Basic'], '/fog/api/v1/oauth/token', 'POST');
$t->check("on: AJAX on the token endpoint is not redirected (got $code, $other statements)", 0 !== $code && 308 !== $code);

$t->finish();
