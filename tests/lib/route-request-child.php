<?php
/**
 * Runs one API request through Route::__construct() in a php-cgi child.
 *
 * The same mechanism tests/api-tls-required.test.php uses, shared so the
 * #3216 tests (legacy credentials, deprecated paths, the unversioned
 * Deprecation header, request ids) do not each carry a copy. Route ends the
 * request, so each case is its own process. php-cgi, not the CLI SAPI: the
 * CLI records no headers, and the headers are what these tests read.
 *
 * A test file uses it like this:
 *
 *     require_once __DIR__ . '/lib/route-request-child.php';
 *     if (routeChildIsChild()) { routeRunChild('my-test'); exit(0); }
 *     list($code, $other, $body, $headers) = routeChild(__FILE__, [...]);
 *
 * The child answers globalSettings reads from the case's settings and
 * counts every other statement Route makes, so a test can prove a refusal
 * looked nothing up.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\User;

require_once __DIR__ . '/fog-test-harness.php';

/**
 * Whether this process is a child started by routeChild().
 *
 * @return bool
 */
function routeChildIsChild()
{
    return isset($_GET['case']);
}

/**
 * Constructs Route for the case in the query string and prints the answer.
 *
 * @param string $bootName The name FogTestHarness::boot() takes.
 *
 * @return void
 */
function routeRunChild($bootName)
{
    $case = json_decode((string)base64_decode((string)$_GET['case']), true);
    FogTestHarness::boot($bootName);
    // php-cgi answers NULL to filter_input(INPUT_SERVER), which reads the
    // legacy token headers; the shim reads $_SERVER instead.
    require_once __DIR__ . '/problem-server-shim.php';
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
    $query = (string)parse_url((string)$case['uri'], PHP_URL_QUERY);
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
            'querystring' => $query,
        ] as $property => $value
    ) {
        FogTestHarness::setStatic('FOGBase', $property, $value);
    }
    if (!empty($case['session'])) {
        // A browser session: LoadGlobals would have bound this user from the
        // cookie before Route ran.
        $user = new User();
        $user->set('id', 7);
        $user->set('name', 'sessionuser');
        FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    }
    $seen = count($db->log) + count($db->pdo->log);
    ob_start();
    register_shutdown_function(
        function () use ($db, $seen) {
            $body = trim((string)ob_get_clean());
            $other = [];
            $all = array_merge($db->log, $db->pdo->log);
            foreach (array_slice($all, $seen) as $sql) {
                if (false === strpos($sql, 'globalSettings')) {
                    $other[] = str_replace("\n", ' ', (string)$sql);
                }
            }
            echo 'RESULT ' . (int)http_response_code() . ' ' . count($other) . ' '
                . base64_encode(implode("\n", headers_list())) . ' '
                . base64_encode(implode("\n", $other)) . ' '
                . str_replace("\n", ' ', $body) . "\n";
        }
    );
    new FOG\Router\Route();
}

/**
 * Runs one request in a child process.
 *
 * @param string $script   The test file (__FILE__), which the child runs.
 * @param array  $settings globalSettings rows beyond the defaults.
 * @param array  $server   $_SERVER entries.
 * @param string $uri      The request URI.
 * @param string $method   The request method.
 * @param bool   $session  Whether a signed-in session user exists.
 *
 * @return array [int status, int other statements, string body,
 *               string headers, string[] other statements' text]
 */
function routeChild($script, array $settings, array $server, $uri, $method = 'GET', $session = false)
{
    $case = base64_encode(
        (string)json_encode(
            [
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
    $errFile = tempnam(sys_get_temp_dir(), 'route-child-err-');
    $proc = proc_open(
        [trim((string)shell_exec('command -v php-cgi 2>/dev/null')), '-q'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => $script,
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
    if (preg_match('/^RESULT (\d+) (\d+) (\S*) (\S*) ?(.*)$/m', (string)$out, $m)) {
        $sql = '' === $m[4] ? [] : explode("\n", (string)base64_decode($m[4]));
        return [(int)$m[1], (int)$m[2], $m[5], (string)base64_decode($m[3]), $sql];
    }
    return [0, -1, 'NO RESULT: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err)), '', []];
}

/**
 * The statements that read or write a credential, an audit row or a
 * failed sign-in count: what a refusal before the credential test must
 * never run. The router's own start-up (hook names, the storage epoch,
 * the column catalog) is not among them.
 *
 * @param string[] $sql The statements routeChild() returned.
 *
 * @return string[]
 */
function routeChildCredentialStatements(array $sql)
{
    return array_values(
        preg_grep('/`(users|apiTokens|auditLog|auditChange|apiRateLimits)`/', $sql)
    );
}

/**
 * Whether this box can run the child at all; records a skip if not.
 *
 * @param FogChecks $t The test's checks.
 *
 * @return bool
 */
function routeChildAvailable($t)
{
    if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
        FogTestHarness::failIfCiLacksCgi('the request cases did not run');
        $t->skip('no php-cgi binary');
        return false;
    }
    return true;
}
