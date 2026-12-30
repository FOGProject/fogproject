<?php
/**
 * The API switch must not switch off fog-agent, or a plugin's sign-in pages.
 *
 * While FOG_API_ENABLED is off, Route answers with a 308 to the login page.
 * That check ran before anything else looked at the path, so it took
 * /agent/v1/ with it: on a server with the REST API off, every fog-agent was
 * redirected on enroll and on every poll, and could never join. Reported on
 * the forum as topic 18241:
 *
 *   POST https://192.168.1.100/fog/agent/v1/enroll
 *   HTTP/1.1 308 Permanent Redirect
 *   Location: https://192.168.1.100/fog/management/index.php
 *
 * The setting governs the REST API that people and API tokens use. The agent
 * routes are FOG's client channel and have their own gate.
 *
 * What this pins, each case in its own process because the gate exits:
 *
 * - enroll with the API off is not redirected;
 * - poll with the API off reaches the agent gate and gets its 401, which
 *   proves the request got past the switch and still needs a certificate;
 * - a plugin route declared public (an OpenID Connect or Kerberos sign-in
 *   page) with the API off is not redirected, on its exact path only;
 * - an ordinary API route, a plugin route that needs a login and the
 *   /api/v1 spelling of a public one are still redirected, so the switch
 *   still does its job.
 *
 * The same routes while a schema update is pending (#3547): a public sign-in
 * page is served, and every other plugin route answers 503.
 *
 * The request statics are preset rather than fed through a CGI environment.
 * Route's dispatcher reads REQUEST_METHOD through filter_input(), which the
 * CLI SAPI leaves empty, so no route matches and enroll's handler is never
 * reached. That is why the enroll case asserts only "not a redirect" and the
 * poll case carries the proof.
 *
 * Usage: php tests/agent-routes-ignore-api-switch.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--case=')) {
        $childCase = substr($arg, 7);
    }
}
if (null !== $childCase) {
    apiSwitchRunChild($childCase);
    FogTestHarness::verdict(0);
}

/**
 * Construct Route for one request and print what it answered. Never
 * asserts -- the parent owns the verdict.
 *
 * Both helpers carry a prefix because phpstan analyses tests/ as one
 * program, and route-read-path-guards.test.php already declares runChild()
 * and child(). Unprefixed, phpstan read this file's calls against those
 * declarations and failed the CI job.
 *
 * @param string $case "<FOG_API_ENABLED><p when a schema update is pending> <request uri>"
 *
 * @return void
 */
function apiSwitchRunChild($case)
{
    list($flag, $uri) = explode(' ', $case, 2);
    $pending = 'p' === substr($flag, 1);
    $flag = $flag[0];
    FogTestHarness::boot('agent-routes-ignore-api-switch');
    $db = FogTestHarness::fakeDb();
    $db->responder = function ($sql) use ($flag) {
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        return [
            ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => $flag],
            ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'test'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog/'],
        ];
    };
    foreach (
        [
            'mySchema' => FOG_SCHEMA,
            '_schemaCurrent' => !$pending,
            '_initialized' => true,
            'requesturi' => $uri,
            'reqmethod' => 'POST',
            'post' => true,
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
    // What a plugin declares through API_PLUGIN_ROUTES, already validated.
    $route = [
        'method' => 'GET',
        'handler' => 'phpversion',
        'permission' => 'host.view'
    ];
    FogTestHarness::setStatic(
        'Route',
        '_pluginRoutes',
        [
            ['name' => 'signIn', 'path' => '/ext/demo/start', 'auth' => 'public'] + $route,
            ['name' => 'data', 'path' => '/ext/demo/data', 'auth' => 'required'] + $route,
        ]
    );
    ob_start();
    register_shutdown_function(
        function () {
            $body = trim((string)ob_get_clean());
            echo 'RESULT ' . (int)http_response_code() . ' '
                . str_replace("\n", ' ', $body) . "\n";
        }
    );
    // Route ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    new Route();
}

/**
 * Run one request in a child process.
 *
 * @param string $flag FOG_API_ENABLED, then p when a schema update is pending
 * @param string $uri  the request uri
 *
 * @return array [int status (0 when the child printed nothing), string body]
 */
function apiSwitchChild($flag, $uri)
{
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'aria-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--case=' . $flag . ' ' . $uri],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return [0, 'SPAWN FAILED'];
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (preg_match('/^RESULT (\d+) ?(.*)$/m', (string)$out, $m)) {
        return [(int)$m[1], $m[2]];
    }
    return [0, 'NO RESULT: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err))];
}

$t = new FogChecks();

list($code, $body) = apiSwitchChild('0', '/fog/agent/v1/enroll');
$t->check(
    "enroll with the API off is not redirected (got $code $body)",
    0 !== $code && ($code < 300 || $code >= 400)
);

list($code, $body) = apiSwitchChild('0', '/fog/agent/v1/poll');
$t->check(
    "poll with the API off reaches the agent gate and gets 401 (got $code)",
    401 === $code
);
$t->check(
    'and the agent gate is what answered, not a token check',
    false !== strpos($body, '"reason":"no_client_certificate"')
);

list($code, $body) = apiSwitchChild('0', '/fog/host');
$t->check(
    "an API route with the API off is still redirected (got $code)",
    308 === $code
);

foreach (['/fog/ext/demo/start', '/fog/ext/demo/start?provider=1'] as $uri) {
    list($code, $body) = apiSwitchChild('0', $uri);
    $t->check(
        "a public plugin route with the API off is served: $uri (got $code $body)",
        200 === $code
    );
}
$closed = [
    'a plugin route that needs a login' => '/fog/ext/demo/data',
    'a public plugin route with a slash after it' => '/fog/ext/demo/start/',
    'a path under a public plugin route' => '/fog/ext/demo/start/more',
    'the versioned spelling of a public plugin route' => '/fog/api/v1/ext/demo/start',
];
foreach ($closed as $what => $uri) {
    list($code) = apiSwitchChild('0', $uri);
    $t->check("$what is still redirected with the API off (got $code)", 308 === $code);
}

// ------------------------------------------------- a schema update is pending
foreach (['0p', '1p'] as $flag) {
    foreach (['/fog/ext/demo/start', '/fog/ext/demo/start?provider=1'] as $uri) {
        list($code, $body) = apiSwitchChild($flag, $uri);
        $t->check("update pending ($flag): a public plugin route is served: $uri (got $code $body)", 200 === $code);
    }
}
foreach ($closed as $what => $uri) {
    list($code, $body) = apiSwitchChild('1p', $uri);
    $t->check(
        "update pending: $what answers 503 with the reason (got $code $body)",
        503 === $code && false !== strpos($body, 'update is pending')
    );
}
// A v2 answer keeps the reason in the server log.
foreach (['/fog/api/v2/ext/demo', '/fog/api/v2/ext/demo/1', '/fog/api/v2/hosts/ext/start'] as $uri) {
    list($code, $body) = apiSwitchChild('1p', $uri);
    $t->check("update pending: v2 has no open path: $uri (got $code $body)", 503 === $code && false !== strpos($body, 'server.unavailable'));
    list($code) = apiSwitchChild('1', $uri);
    $t->check("no update pending: v2 asks for a token: $uri (got $code)", in_array($code, [401, 403], true));
}
list($code) = apiSwitchChild('1', '/fog/ext/demo/data');
$t->check("no update pending: a plugin route that needs a login asks for it (got $code)", 401 === $code);

// DatabaseManager lets only the API router have them.
FogTestHarness::boot('agent-routes-ignore-api-switch');
foreach ([
    ['/fog/api/index.php', '/fog/ext/oidc/start', true],
    ['/api/index.php', '/ext/oidc/callback', true],
    ['/fog/api/index.php', '/fog/host', false],
    ['/fog/management/index.php', '/fog/management/index.php/ext/oidc/start', false],
    ['/fog/service/index.php', '/fog/ext/oidc/start', false],
] as list($script, $path, $want)) {
    $t->check("the boot redirect lets it through: $script $path", $want === FOG\Db\DatabaseManager::isPluginRoute([$script, '/fog/commons/base.inc.php'], $path));
}
// Apache with php-fpm gives the path before the rewrite as SCRIPT_NAME.
$webroot = (string)tempnam(sys_get_temp_dir(), 'fog-entry-');
unlink($webroot);
mkdir($webroot . '/api', 0700, true);
file_put_contents(
    $webroot . '/api/index.php',
    "<?php\nrequire " . var_export(__DIR__ . '/lib/fog-test-harness.php', true) . ";\n"
    . "FogTestHarness::boot('entry-script');\n"
    . "echo 'name=', \$_SERVER['SCRIPT_NAME'], ' route=', (int)FOG\\Db\\DatabaseManager::isPluginRoute("
    . "get_included_files(), \$_SERVER['SCRIPT_NAME']);\nFogTestHarness::verdict(0);\n"
);
file_put_contents($webroot . '/first.php', '<?php');
foreach (['' => 'no other file', $webroot . '/first.php' => 'auto_prepend_file'] as $first => $what) {
    $proc = proc_open(
        ['php-cgi', '-q', '-d', 'auto_prepend_file=' . $first],
        [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        [
            'PATH' => (string)getenv('PATH'), 'REDIRECT_STATUS' => '200', 'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => $webroot . '/api/index.php', 'SCRIPT_NAME' => '/fog/ext/oidc/start',
            'REQUEST_URI' => '/fog/ext/oidc/start?provider=1',
        ]
    );
    $said = (string)stream_get_contents($pipes[1]);
    proc_close($proc);
    $t->check(
        "the router is known by its file when SCRIPT_NAME is the plugin path, $what [" . substr($said, -200) . ']',
        false !== strpos($said, 'name=/fog/ext/oidc/start route=1')
    );
}
unlink($webroot . '/api/index.php');
unlink($webroot . '/first.php');
rmdir($webroot . '/api');
rmdir($webroot);
$source = (string)file_get_contents(__DIR__ . '/../packages/web/src/Db/DatabaseManager.php');
$t->check(
    'and the redirect asks that rule, only with a database that answers',
    1 === preg_match('/\$isPluginRoute = self::isPluginRoute\(get_included_files\(\), .*\)\s+&& self::\$mySchema > 0;/', $source)
        && 1 === preg_match('/&& !\$isPluginRoute\s+\) \{/', $source)
);

$t->finish();
