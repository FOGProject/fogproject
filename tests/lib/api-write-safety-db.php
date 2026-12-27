<?php
/**
 * A real scratch database for the REST write-safety tests (phase 4).
 *
 * Included by a test that has already checked FOG_TEST_DSN, never run on its
 * own. It creates fog_wsafe_<pid> on the server FOG_TEST_DSN names, builds
 * every table of commons/schema-expected.php in it, and seeds what the router
 * needs to authenticate one request: the API settings, one user with a
 * fog-user-token, one Bearer token, one `os` row. The request itself runs in
 * a php-cgi child (tests/lib/api-route-cgi.php, SNAP_REAL_DB) that binds the
 * application's own PDODB to this database, so a request goes through the
 * real router, the real authentication and the real SQL.
 *
 * It never touches another database. Every name carries the process id, and
 * only the creating process drops it (#2532). Environment: FOG_TEST_DSN,
 * FOG_TEST_USER (default root), FOG_TEST_PASS (default empty).
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

require_once __DIR__ . '/api-route-cgi.php';
/** The Bearer token the seed issues. */
const WSAFE_BEARER = 'fog_write_safety_test_token';

/**
 * Builds and seeds the scratch database. Returns its name.
 *
 * @return string
 */
function wsafeSetup()
{
    $user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
    $pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
    $server = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
    $name = 'fog_wsafe_' . getmypid();
    $admin = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $admin->exec('CREATE DATABASE IF NOT EXISTS `' . $name . '`');
    $creator = getmypid();
    register_shutdown_function(static function () use ($name, $creator, $server, $user, $pass) {
        if (getmypid() !== $creator) {
            return;
        }
        try {
            $drop = new \PDO($server, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $drop->exec('DROP DATABASE IF EXISTS `' . $name . '`');
        } catch (\Throwable $e) {
            fwrite(STDERR, 'cannot drop ' . $name . ': ' . $e->getMessage() . "\n");
        }
    });
    $pdo = wsafePdo($name);
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $table) {
        $pdo->exec(portableCreate($pdo, $table['create']));
    }
    wsafeSeed($pdo);

    return $name;
}

/**
 * A connection to the scratch database.
 *
 * @param string $name The database.
 *
 * @return \PDO
 */
function wsafePdo($name)
{
    $user = false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER');
    $pass = false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
        . ';dbname=' . $name . ';charset=utf8';

    return new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}

/**
 * The rows a request needs to get through the router.
 *
 * @param \PDO $pdo The scratch database.
 *
 * @return void
 */
function wsafeSeed(\PDO $pdo)
{
    $setting = $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) '
        . "VALUES (?, '', ?, 'API System') ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
    );
    foreach (
        [
            'FOG_API_ENABLED' => '1',
            'FOG_API_TOKEN' => 'sha256:' . hash('sha256', 'servertoken'),
            'FOG_WEB_ROOT' => '/fog/',
            // The defaults the schema step 553 ships.
            'FOG_API_RATE_LIMIT_ENABLED' => '1',
            'FOG_API_RATE_LIMIT_PER_MINUTE' => '1200',
            'FOG_API_RATE_LIMIT_ANON_PER_MINUTE' => '300',
            'FOG_API_AUTH_FAIL_LIMIT' => '20',
            'FOG_API_AUTH_FAIL_WINDOW' => '300',
        ] as $key => $value
    ) {
        $setting->execute([$key, $value]);
    }
    // Users 1 and 2 are API users, each with its own fog-user-token.
    $users = $pdo->prepare(
        'INSERT INTO `users` (`uId`, `uName`, `uPass`, `uAllowAPI`, `uAPIToken`) VALUES (?, ?, ?, 1, ?)'
    );
    $users->execute([1, 'snapshot', 'x', 'sha256:' . hash('sha256', 'usertoken')]);
    $users->execute([2, 'second', 'x', 'sha256:' . hash('sha256', 'usertoken2')]);
    $pdo->prepare(
        'INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`) VALUES (1, ?, ?, 1)'
    )->execute(['write-safety', hash('sha256', WSAFE_BEARER)]);
    $pdo->exec("INSERT INTO `os` (`osID`, `osName`, `osDescription`) VALUES (1, 'before', 'd')");
}

/**
 * Makes the server refuse the value of one setting, when it comes to its row.
 *
 * A view takes the place of globalSettings, and the sum in it is out of range
 * (1690). Not a subquery: MySQL then builds the whole view first, and every
 * setting fails.
 *
 * @param \PDO   $pdo The scratch database.
 * @param string $key The setting.
 *
 * @return void
 */
function wsafeBreakSetting(\PDO $pdo, $key)
{
    $pdo->exec('RENAME TABLE `globalSettings` TO `settingsBase`');
    $pdo->exec(
        'CREATE ALGORITHM = MERGE VIEW `globalSettings` AS SELECT `settingID`, `settingKey`, `settingDesc`, '
        . 'IF(`settingKey` = ' . $pdo->quote($key) . ', `settingID` + 18446744073709551615, `settingValue`) '
        . 'AS `settingValue`, `settingCategory` FROM `settingsBase`'
    );
}

/**
 * Undoes wsafeBreakSetting().
 *
 * @param \PDO $pdo The scratch database.
 *
 * @return void
 */
function wsafeMendSettings(\PDO $pdo)
{
    $pdo->exec('DROP VIEW `globalSettings`');
    $pdo->exec('RENAME TABLE `settingsBase` TO `globalSettings`');
}

/**
 * The environment a child needs to reach the scratch database.
 *
 * @param string $database The scratch database.
 * @param array  $more     More CGI environment.
 *
 * @return array
 */
function wsafeEnv($database, array $more = [])
{
    $env = [
        'SNAP_REAL_DB' => $database,
        'FOG_TEST_DSN' => (string)getenv('FOG_TEST_DSN'),
        'REMOTE_ADDR' => '192.0.2.10',
    ];
    foreach (['FOG_TEST_USER', 'FOG_TEST_PASS'] as $key) {
        if (false !== getenv($key)) {
            $env[$key] = (string)getenv($key);
        }
    }

    return $more + $env;
}

/**
 * Starts several requests as php-cgi children that begin together.
 *
 * Each child boots, signals ready, and waits at a barrier. When all are
 * ready the barrier opens and they all enter Route::__construct() at the same
 * moment, so two requests really overlap. A request is
 * [method, uri, body, headers].
 *
 * @param string $script   The test file, which calls apiRouteChild().
 * @param string $database The scratch database.
 * @param array  $requests The requests.
 * @param array  $more     More CGI environment for every child.
 *
 * @return array One result per request, as apiRouteRun() but with no
 *               `raw` normalization: status, headers, body, log.
 */
function wsafeConcurrent($script, $database, array $requests, array $more = [])
{
    $barrier = tempnam(sys_get_temp_dir(), 'fog-wsafe-barrier-');
    $children = [];
    foreach ($requests as $i => $request) {
        list($method, $uri, $body, $headers) = $request;
        $env = wsafeEnv($database, $headers + $more) + [
            'SNAP_CHILD' => '1',
            'SNAP_BARRIER' => $barrier,
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => $script,
            'REQUEST_METHOD' => $method,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => (string)parse_url($uri, PHP_URL_QUERY),
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => (string)strlen($body),
            'HTTP_FOG_API_TOKEN' => base64_encode('servertoken'),
            'HTTP_FOG_USER_TOKEN' => base64_encode('usertoken'),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ];
        $log = tempnam(sys_get_temp_dir(), 'fog-wsafe-log-');
        $pipes = [];
        // stderr goes to a file, not a pipe: nothing here reads it, and a
        // full pipe would block the child.
        $errFile = tempnam(sys_get_temp_dir(), 'aws-err-');
        $proc = proc_open(
            array_merge([problemCgiBinary(), '-q', '-d', 'error_log=' . $log, '-d', 'log_errors=1', '-d', 'display_errors=0'], problemCgiCacheOptions()),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
            $pipes,
            null,
            $env
        );
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        $children[$i] = ['proc' => $proc, 'pipes' => $pipes, 'log' => $log, 'err' => $errFile];
    }
    // Wait until every child is at the barrier, then open it.
    $until = microtime(true) + 20;
    while (count(glob($barrier . '.ready.*')) < count($requests) && microtime(true) < $until) {
        usleep(2000);
    }
    touch($barrier . '.go');
    $results = [];
    foreach ($children as $i => $child) {
        $out = stream_get_contents($child['pipes'][1]);
        fclose($child['pipes'][1]);
        proc_close($child['proc']);
        @unlink($child['err']);
        $parts = preg_split("/\r?\n\r?\n/", (string)$out, 2);
        $headers = [];
        $status = 200;
        foreach (preg_split("/\r?\n/", (string)$parts[0]) as $line) {
            if (false === strpos($line, ':')) {
                continue;
            }
            list($name, $value) = array_map('trim', explode(':', $line, 2));
            $headers[strtolower($name)] = $value;
            if ('status' === strtolower($name)) {
                $status = (int)$value;
            }
        }
        $results[$i] = [
            'status' => $status,
            'headers' => $headers,
            'body' => (string)($parts[1] ?? ''),
            'log' => (string)@file_get_contents($child['log']),
        ];
        @unlink($child['log']);
    }
    foreach (glob($barrier . '*') as $file) {
        @unlink($file);
    }

    return $results;
}

/**
 * One request through the real router against the scratch database.
 *
 * @param string $script   The test file, which calls apiRouteChild().
 * @param string $database The scratch database.
 * @param string $method   The HTTP method.
 * @param string $uri      The request URI with the webroot.
 * @param string $body     The raw body.
 * @param array  $headers  CGI headers, e.g. ['HTTP_IF_MATCH' => '"x"'].
 * @param bool   $authed   Whether to send the legacy token pair of user 1.
 *
 * @return array As apiRouteRun().
 */
function wsafeRequest($script, $database, $method, $uri, $body = '', array $headers = [], $authed = true)
{
    return apiRouteRun($script, $method, $uri, $body, $authed, wsafeEnv($database, $headers));
}
