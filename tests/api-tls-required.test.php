<?php
/**
 * A Bearer token must not cross the network in clear text (RFC 6749 section
 * 3.2; scorecard row 44).
 *
 * - /api/v1/oauth/token over plain HTTP: always 400 invalid_request, even
 *   with FOG_API_ALLOW_HTTP=1.
 * - Any other /api/v1 route over plain HTTP that carries an API credential
 *   (a Bearer token, Basic auth, or the fog-api-token or fog-user-token
 *   header), or a PHP session cookie: 403 auth.tls_required, unless
 *   FOG_API_ALLOW_HTTP is '1'.
 * - Unversioned routes over plain HTTP: the same answer as before, plus a
 *   Deprecation header and a Link to the docs.
 * - Unversioned routes over HTTPS (#3216): a Deprecation header of their
 *   own date and a Link rel="successor-version" to the /api/v1 path.
 *
 * The gate sits in Route::__construct(), before _presentedIdentities(),
 * RateLimit and every credential test. So a refused request must leave NO
 * statement on the database beyond the settings read: no token lookup, no
 * failed-sign-in count, no audit row. The child counts every statement that
 * is not a globalSettings read. A case over HTTPS with a bogus Bearer is the
 * control: it does touch the database, so a zero is not a blind counter.
 *
 * Each case runs in its own process because Route ends the request. The
 * request statics are preset, as in agent-routes-ignore-api-switch.test.php.
 *
 * Usage: php tests/api-tls-required.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// A child is a php-cgi run with the case in the query string.
$childCase = isset($_GET['case']) ? (string)$_GET['case'] : null;
if (null !== $childCase) {
    apiTlsRunChild($childCase);
    exit(0);
}

/**
 * Construct Route for one request and print what it answered.
 *
 * @param string $encoded base64 of the case JSON.
 *
 * @return void
 */
function apiTlsRunChild($encoded)
{
    $case = json_decode((string)base64_decode($encoded), true);
    FogTestHarness::boot('api-tls-required');
    // php-cgi answers NULL to filter_input(INPUT_SERVER), which reads the
    // legacy token headers; the shim reads $_SERVER instead.
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    $settings = $case['settings'] + [
        'FOG_API_ENABLED' => '1',
        'FOG_API_TOKEN' => 'sha256:' . hash('sha256', 'test'),
        'FOG_WEB_ROOT' => '/fog/',
    ];
    $db->responder = function ($sql) use ($settings) {
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        $rows = [];
        foreach ($settings as $key => $value) {
            $rows[] = ['settingKey' => $key, 'settingValue' => $value];
        }
        return $rows;
    };
    foreach ($case['server'] as $key => $value) {
        $_SERVER[$key] = $value;
    }
    foreach (
        [
            '_initialized' => true,
            'requesturi' => $case['uri'],
            'reqmethod' => $case['method'],
            'post' => 'POST' === $case['method'],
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
    if (!empty($case['cookie'])) {
        // The PHP session cookie as the browser sends it.
        $_COOKIE[session_name()] = $case['cookie'];
    }
    if (!empty($case['session'])) {
        // A browser session: LoadGlobals would have bound this user from the
        // cookie before Route ran.
        $user = new User();
        $user->set('id', 7);
        $user->set('name', 'sessionuser');
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    }
    // Statements the fixture itself made (the session user above) are not
    // Route's: count from here.
    $seen = count($db->log) + count($db->pdo->log);
    ob_start();
    register_shutdown_function(
        function () use ($db, $seen) {
            $body = trim((string)ob_get_clean());
            $other = 0;
            $all = array_merge($db->log, $db->pdo->log);
            foreach (array_slice($all, $seen) as $sql) {
                if (false === strpos($sql, 'globalSettings')) {
                    $other++;
                }
            }
            echo 'RESULT ' . (int)http_response_code() . ' ' . $other . ' '
                . base64_encode(implode("\n", headers_list())) . ' '
                . str_replace("\n", ' ', $body) . "\n";
        }
    );
    new FOG\Router\Route();
}

/**
 * Run one request in a child process.
 *
 * @param array  $settings globalSettings rows beyond the defaults.
 * @param array  $server   $_SERVER entries.
 * @param string $uri      The request URI.
 * @param string $method   The request method.
 * @param bool   $session  Whether a signed-in session user exists.
 *
 * @return array [int status, int other statements, string body, string headers]
 */
function apiTlsChild(array $settings, array $server, $uri, $method = 'GET', $session = false, $cookie = '')
{
    $case = base64_encode(
        (string)json_encode(
            [
                'cookie' => $cookie,
                'settings' => $settings,
                'server' => $server,
                'uri' => $uri,
                'method' => $method,
                'session' => $session,
            ]
        )
    );
    $pipes = [];
    // stderr goes to a file: reading stdout to the end first deadlocks once
    // the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'atls-err-');
    // php-cgi, not the CLI SAPI: the CLI records no headers, and the
    // Deprecation header is one of the things this test reads.
    $proc = proc_open(
        array_merge([trim((string)shell_exec('command -v php-cgi 2>/dev/null')), '-q'], problemCgiCacheOptions()),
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
        return [0, -1, 'SPAWN FAILED', ''];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (preg_match('/^RESULT (\d+) (\d+) (\S*) ?(.*)$/m', (string)$out, $m)) {
        return [(int)$m[1], (int)$m[2], $m[4], (string)base64_decode($m[3])];
    }
    return [0, -1, 'NO RESULT: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err)), ''];
}

$t = new FogChecks();
if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request cases did not run');
    $t->skip("no php-cgi binary");
}
$allow =['FOG_API_ALLOW_HTTP' => '1'];
$bogus = ['HTTP_AUTHORIZATION' => 'Bearer fog_notarealtoken'];
$plain = ['REMOTE_ADDR' => '192.168.102.20'];
$tls = '"code":"auth.tls_required"';
$dep = 'Deprecation: @1797206400';

// v1, plain HTTP, Bearer: refused before anything is judged.
list($code, $other, $body) = apiTlsChild([], $plain + $bogus, '/fog/api/v1/host');
$t->check("v1 + HTTP + Bearer is 403 (got $code $body)", 403 === $code);
$t->check('the v1 body names the code', false !== strpos($body, $tls));
$t->check('the v1 body is a problem document', false !== strpos($body, '"type":"'));
$t->check("the refusal touches no table: no token lookup, no audit row ($other)", 0 === $other);
foreach (['0', '', 'yes', '2'] as $value) {
    list($code, , $body) = apiTlsChild(['FOG_API_ALLOW_HTTP' => $value], $plain + $bogus, '/fog/api/v1/host');
    $t->check(
        "FOG_API_ALLOW_HTTP='$value' still refuses (got $code)",
        403 === $code && false !== strpos($body, $tls)
    );
}
list($code, $other, $body) = apiTlsChild([], $plain + ['HTTP_AUTHORIZATION' => 'Bearer'], '/fog/api/v1/host');
$t->check("a bare Bearer over HTTP is refused too (got $code)", 403 === $code && 0 === $other);

// The control: HTTPS reaches the credential test, which does use the database.
list($code, $other, $body) = apiTlsChild([], $plain + ['HTTPS' => 'on'] + $bogus, '/fog/api/v1/host');
$t->check(
    "control: v1 + HTTPS + bogus Bearer is judged (got $code, $other statements)",
    401 === $code && $other > 0 && false === strpos($body, 'tls_required')
);

// FOG_API_ALLOW_HTTP=1 lifts the refusal for Bearer.
list($code, $other, $body) = apiTlsChild($allow, $plain + $bogus, '/fog/api/v1/host');
$t->check(
    "ALLOW_HTTP=1: v1 + HTTP + Bearer is past the gate (got $code, $other statements)",
    401 === $code && $other > 0 && false === strpos($body, 'tls_required')
);

// v1, plain HTTP, no credential: unchanged.
list($code, , $body) = apiTlsChild([], $plain, '/fog/api/v1/host');
$t->check("v1 + HTTP + nothing is the usual 401 (got $code)", 401 === $code && false === strpos($body, 'tls_required'));
list($code, , $body) = apiTlsChild([], $plain, '/fog/api/v1/host', 'GET', true);
$t->check("v1 + HTTP + a bound user but no cookie is not refused for TLS (got $code)", false === strpos($body, 'tls_required'));

// A session cookie over plain HTTP is refused like an API credential, before
// the session is read (scorecard session row): it is the cookie that is
// tested, never the session behind it.
$sid = 'abcdef0123456789abcdef0123';
list($code, $other, $body) = apiTlsChild([], $plain, '/fog/api/v1/host', 'GET', false, $sid);
$t->check("v1 + HTTP + a session cookie is 403 auth.tls_required (got $code $body)", 403 === $code && false !== strpos($body, $tls));
$t->check("v1 + HTTP + a session cookie: the refusal touches no table ($other)", 0 === $other);
list($code, , $body) = apiTlsChild([], $plain, '/fog/api/v1/host', 'GET', true, $sid);
$t->check("v1 + HTTP + a signed-in session cookie is 403 auth.tls_required (got $code)", 403 === $code && false !== strpos($body, $tls));
list($code, $other, $body) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/api/v1/host', 'GET', false, $sid);
$t->check("control: v1 + HTTPS + a session cookie is not refused for TLS (got $code, $other)", false === strpos($body, 'tls_required'));
list($code, , $body) = apiTlsChild($allow, $plain, '/fog/api/v1/host', 'GET', false, $sid);
$t->check("ALLOW_HTTP=1: v1 + HTTP + a session cookie is past the gate (got $code)", false === strpos($body, 'tls_required'));
list($code, , $body) = apiTlsChild(['FOG_API_TRUSTED_PROXIES' => '10.0.0.5'],['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https'], '/fog/api/v1/host', 'GET', false, $sid);
$t->check("v1 + a session cookie via a listed proxy with XFP https is past the gate (got $code)", false === strpos($body, 'tls_required'));
list($code, , $body) = apiTlsChild([], ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https'], '/fog/api/v1/host', 'GET', false, $sid);
$t->check("v1 + a session cookie via an unlisted proxy is refused (got $code)", 403 === $code && false !== strpos($body, $tls));
list($code, , $body, $headers) = apiTlsChild([], $plain, '/fog/host', 'GET', false, $sid);
$t->check("unversioned + HTTP + a session cookie keeps its answer (got $code)", false === strpos($body, 'tls_required') && false !== strpos($headers, $dep));
list($code, , $body) = apiTlsChild([], $plain, '/fog/api/v1/oauth/token', 'POST', false, $sid);
$t->check("oauth/token + HTTP + a session cookie is still the 400 (got $code)", 400 === $code);

// Every other credential type is refused the same way as Bearer: before any
// lookup, the opt-out lifts it, HTTPS and a listed proxy reach the
// credential test, and an unlisted proxy does not.
$credentials = [
    'Basic' => ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('nobody:nothing')],
    'Basic decoded by PHP' => ['PHP_AUTH_USER' => 'nobody', 'PHP_AUTH_PW' => 'nothing'],
    'Basic with only a password' => ['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode(':nothing')],
    'fog-api-token alone' => ['HTTP_FOG_API_TOKEN' => base64_encode('test')],
    'fog-user-token alone' => ['HTTP_FOG_USER_TOKEN' => base64_encode('nouser')],
    'the legacy header pair' => [
        'HTTP_FOG_API_TOKEN' => base64_encode('test'),
        'HTTP_FOG_USER_TOKEN' => base64_encode('nouser'),
    ],
];
$proxy = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https'];
$listed = ['FOG_API_TRUSTED_PROXIES' => '10.0.0.5'];
foreach ($credentials as $label => $credential) {
    list($code, $other, $body) = apiTlsChild([], $plain + $credential, '/fog/api/v1/host');
    $t->check(
        "v1 + HTTP + $label is 403 auth.tls_required (got $code $body)",
        403 === $code && false !== strpos($body, $tls)
    );
    $t->check("v1 + HTTP + $label: the refusal touches no table ($other)", 0 === $other);
    list($code, $other, $body) = apiTlsChild([], $plain + ['HTTPS' => 'on'] + $credential, '/fog/api/v1/host');
    $t->check(
        "v1 + HTTPS + $label is judged, not refused for TLS (got $code, $other statements)",
        $other > 0 && false === strpos($body, 'tls_required')
    );
    list($code, $other, $body) = apiTlsChild($allow, $plain + $credential, '/fog/api/v1/host');
    $t->check(
        "ALLOW_HTTP=1: v1 + HTTP + $label is past the gate (got $code, $other statements)",
        $other > 0 && false === strpos($body, 'tls_required')
    );
    list($code, , $body) = apiTlsChild($listed, $proxy + $credential, '/fog/api/v1/host');
    $t->check(
        "v1 + $label via a listed proxy with XFP https is past the gate (got $code)",
        false === strpos($body, 'tls_required')
    );
    list($code, , $body) = apiTlsChild([], $proxy + $credential, '/fog/api/v1/host');
    $t->check(
        "v1 + $label via an unlisted proxy with XFP https is refused (got $code)",
        403 === $code && false !== strpos($body, $tls)
    );
    list($code, , $body, $headers) = apiTlsChild([], $plain + $credential, '/fog/host');
    $t->check(
        "unversioned + HTTP + $label keeps its answer and gets the Deprecation header (got $code)",
        false === strpos($body, 'tls_required') && false !== strpos($headers, $dep)
    );
}
// A session that also carries a credential is refused: the credential
// crossed the network either way.
list($code, , $body) = apiTlsChild([], $plain + $credentials['Basic'], '/fog/api/v1/host', 'GET', true);
$t->check("v1 + HTTP + a session plus Basic is refused (got $code)", 403 === $code && false !== strpos($body, $tls));
// A value that does not decode still crossed the network: refused.
foreach (
    [
        'a malformed Basic' => ['HTTP_AUTHORIZATION' => 'Basic !!not-base64!!'],
        'a fog-api-token that is not base64' => ['HTTP_FOG_API_TOKEN' => '!!'],
    ] as $label => $credential
) {
    list($code, , $body) = apiTlsChild([], $plain + $credential, '/fog/api/v1/host');
    $t->check("v1 + HTTP + $label is refused (got $code)", 403 === $code && false !== strpos($body, $tls));
}
// A blank header is no credential, as _presentedIdentities() counts it.
list($code, , $body) = apiTlsChild([], $plain + ['HTTP_FOG_API_TOKEN' => ''], '/fog/api/v1/host');
$t->check("v1 + HTTP + a blank fog-api-token is not refused for TLS (got $code)", false === strpos($body, 'tls_required'));

// The scheme is a whole word, as bearerCredential() reads Bearer: an
// Authorization header whose scheme only starts with "Basic" is not Basic.
list($code, , $body) = apiTlsChild([], $plain + ['HTTP_AUTHORIZATION' => 'BasicAuth x'], '/fog/api/v1/host');
$t->check("v1 + HTTP + an Authorization scheme BasicAuth is not refused for TLS (got $code)", false === strpos($body, 'tls_required'));

// v1 oauth/token over plain HTTP: always 400, whatever the setting says.
foreach ([[], $allow] as $i => $settings) {
    list($code, $other, $body) = apiTlsChild($settings, $plain, '/fog/api/v1/oauth/token', 'POST');
    $t->check("oauth/token + HTTP is 400 (case $i, got $code $body)", 400 === $code);
    $t->check(
        "oauth/token answers the RFC 6749 error object (case $i)",
        false !== strpos($body, '"error":"invalid_request"')
        && false !== strpos($body, '"error_description"')
    );
    $t->check("oauth/token refusal looks up no client and writes no audit row (case $i, $other)", 0 === $other);
}
list($code, $other) = apiTlsChild([], $plain + $bogus, '/fog/api/v1/oauth/token', 'POST');
$t->check("oauth/token + HTTP + Bearer is the 400, not the 403 (got $code)", 400 === $code && 0 === $other);
list($code, $other, $body) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/api/v1/oauth/token', 'POST');
$t->check(
    "control: oauth/token + HTTPS is past the gate (got $code)",
    false === strpos($body, 'accepts requests over HTTPS only')
);
list($code) = apiTlsChild([], $plain, '/fog/oauth/token', 'POST');
$t->check("the unversioned oauth/token is still 404 (got $code)", 404 === $code);

// Unversioned over plain HTTP: the same answer, plus the deprecation headers.
list($code, , $body, $headers) = apiTlsChild([], $plain, '/fog/host');
$t->check("unversioned + HTTP keeps its 401 (got $code)", 401 === $code);
$t->check("unversioned + HTTP sends '$dep' (headers: " . str_replace("\n", ' | ', $headers) . ')', false !== strpos($headers, $dep));
$t->check(
    'unversioned + HTTP sends the Link to the docs',
    1 === preg_match(
        '~^Link: <https://docs\.fogproject\.org/[^>]*#https>; rel="deprecation"; type="text/html"$~m',
        $headers
    )
);
list($code, , , $headers) = apiTlsChild([], $plain + $bogus, '/fog/host');
$t->check("unversioned + HTTP + Bearer keeps its answer (got $code) and the header", 401 === $code && false !== strpos($headers, $dep));
list($code, , , $headers) = apiTlsChild([], $plain, '/fog/system/status');
$t->check("a public unversioned route over HTTP has the header (got $code)", false !== strpos($headers, $dep));
list($code, , , $headers) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/host');
$t->check("unversioned + HTTPS keeps its 401 (got $code)", 401 === $code);
// #3216: the unversioned prefix is deprecated over HTTPS too, from its own
// date, with a Link to the same path under /api/v1. Not the plain-HTTP date.
$t->check('unversioned + HTTPS has the unversioned Deprecation date, not the plain-HTTP one', false !== strpos($headers, 'Deprecation: @1797811200') && false === strpos($headers, $dep));
$t->check('unversioned + HTTPS links its /api/v1 successor', false !== strpos($headers, 'Link: </fog/api/v1/host>; rel="successor-version"'));
list(, , , $headers) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/api/v1/host');
$t->check('v1 + HTTPS has no Deprecation and no successor Link', false === stripos($headers, 'Deprecation:') && false === strpos($headers, 'successor-version'));
list(, , , $headers) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/agent/v1/poll', 'POST');
$t->check('/agent/v1 over HTTPS gets no unversioned signal', false === strpos($headers, 'successor-version'));
list(, , , $headers) = apiTlsChild([], $plain + ['HTTPS' => 'on'], '/fog/host/a>b,c');
$t->check('a > or , in the path is encoded in the successor Link', false !== strpos($headers, 'Link: </fog/api/v1/host/a%3Eb%2Cc>; rel="successor-version"'));
list($code, , $body, $headers) = apiTlsChild([], $plain, '/fog/api/v1/host');
$t->check('v1 + HTTP + nothing has no plain-HTTP Deprecation header', false === strpos($headers, $dep));

// X-Forwarded-Proto counts only from a listed proxy.
list($code, , $body) = apiTlsChild([], $proxy + $bogus, '/fog/api/v1/host');
$t->check("XFP https from an unlisted address is plain: 403 (got $code)", 403 === $code && false !== strpos($body, $tls));
list($code, , $body) = apiTlsChild($listed, $proxy + $bogus, '/fog/api/v1/host');
$t->check("XFP https from a listed proxy is HTTPS: past the gate (got $code)", 401 === $code && false === strpos($body, 'tls_required'));
list($code, , , $headers) = apiTlsChild($listed, $proxy, '/fog/host');
$t->check('XFP https from a listed proxy: unversioned has no plain-HTTP Deprecation date', false === strpos($headers, $dep) && false !== strpos($headers, 'Deprecation: @1797811200'));
list($code, , , $headers) = apiTlsChild([], $proxy, '/fog/host');
$t->check('XFP https from an unlisted address: unversioned has the Deprecation header', false !== strpos($headers, $dep));
list($code, , $body) = apiTlsChild(
    $listed,
    ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https, http'] + $bogus,
    '/fog/api/v1/host'
);
$t->check("a multi-value XFP with http in it is plain: 403 (got $code)", 403 === $code && false !== strpos($body, $tls));

// The agent channel is not affected.
list($code, , $body, $headers) = apiTlsChild([], $plain + $bogus, '/fog/agent/v1/poll');
$t->check(
    "/agent/v1 over HTTP reaches its own gate (got $code)",
    401 === $code && false !== strpos($body, 'no_client_certificate') && false === strpos($body, 'tls_required')
);
$t->check('/agent/v1 over HTTP gets no Deprecation header', false === stripos($headers, 'Deprecation:'));

$t->finish();
