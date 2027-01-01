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
// The class below needs it before the harness sets up the autoloader.
require_once dirname(__DIR__, 2) . '/packages/web/src/Db/WatchedConnection.php';

/**
 * A PDO that sleeps before it prepares a statement the case names.
 *
 * SNAP_SLOW_SQL is a PCRE for the statement and SNAP_SLOW_MS the pause. It
 * widens the window between a request's read and its write, so a test can
 * prove a lock closes a race that is otherwise a few microseconds wide.
 *
 * SNAP_RACE_MATCH is a PCRE and SNAP_RACE_SQL a statement: the statement runs
 * once, on this connection, just before the first matching one is prepared.
 * It puts a rival write between a route's own check and its write.
 * SNAP_RACE_SKIP=<n> skips the first n matches. The cleanup of the rate limiter
 * never matches: one request in 100 runs it, so it would move the count by one.
 * SNAP_RACE_OWN_CONN=1 runs the
 * statement on a second, autocommitting connection, so a request that holds a
 * transaction open does not roll the rival write back with its own. A rival that
 * waits two seconds for a lock writes nothing: header X-Snap-Rival-Lost says so.
 * SNAP_RACE_SQL=EXIT ends the request there, with no answer.
 *
 * SNAP_LOCK_WAIT=<n> makes a GET_LOCK() wait n seconds at most. For a case
 * that holds the lock itself and asks what a request does when it does not get
 * it: the answer is the same after one second as after ten. A test that uses
 * it also runs one such case with the real wait.
 */
class ApiRouteSlowPdo extends \FOG\Db\WatchedConnection
{
    /**
     * The connection arguments, kept for SNAP_RACE_OWN_CONN.
     *
     * @var array
     */
    private $_connArgs;

    /**
     * @param string $dsn      The DSN.
     * @param string $user     The user.
     * @param string $pass     The password.
     * @param array  $options  The driver options.
     */
    public function __construct($dsn, $user = null, $pass = null, $options = null)
    {
        $this->_connArgs = [$dsn, $user, $pass, $options];
        parent::__construct($dsn, $user, $pass, $options);
    }

    /**
     * @param string $statement The SQL.
     * @param array  $options   The driver options.
     *
     * @return \PDOStatement|false
     */
    #[\ReturnTypeWillChange]
    public function prepare($statement, $options = [])
    {
        $slow = (string)getenv('SNAP_SLOW_SQL');
        if ('' !== $slow && 1 === preg_match($slow, (string)$statement)) {
            usleep((int)getenv('SNAP_SLOW_MS') * 1000);
        }
        // SNAP_RACE_MATCH=<regex>, SNAP_RACE_SQL=<statement>: run the
        // statement once, on this connection, just before the first matching
        // one. A rival write between the route's own check and its write.
        static $raced = false;
        static $skipped = 0;
        $race = (string)getenv('SNAP_RACE_MATCH');
        if (!$raced && '' !== $race && 1 === preg_match($race, (string)$statement)
            && 0 !== strpos(ltrim((string)$statement), 'DELETE FROM `apiRateLimits` WHERE `rlWindow`')
        ) {
            if ($skipped < (int)getenv('SNAP_RACE_SKIP')) {
                ++$skipped;
            } else {
                $raced = true;
                // So a test that steps through the statements knows its end.
                header('X-Snap-Raced: 1');
                if ('EXIT' === (string)getenv('SNAP_RACE_SQL')) {
                    exit(0);
                }
                if ('1' === (string)getenv('SNAP_RACE_OWN_CONN')) {
                    $rival = new \PDO(...$this->_connArgs);
                    $rival->exec('SET SESSION innodb_lock_wait_timeout = 2');
                    try {
                        $rival->exec((string)getenv('SNAP_RACE_SQL'));
                    } catch (\PDOException $e) {
                        // The request holds the row in a transaction, so the
                        // rival cannot write between: it comes after.
                        if (1205 !== (int)($e->errorInfo[1] ?? 0)) {
                            throw $e;
                        }
                        // So a test can tell that its race did not happen.
                        header('X-Snap-Rival-Lost: 1');
                    }
                } else {
                    // Past the recorder: the request did not write this.
                    \PDO::exec((string)getenv('SNAP_RACE_SQL'));
                }
            }
        }

        $wait = (int)getenv('SNAP_LOCK_WAIT');
        if ($wait > 0) {
            $statement = preg_replace('/\bGET_LOCK\((.+), ?(:\w+|\d+)\)/', 'GET_LOCK($1, LEAST($2, ' . $wait . '))', $statement);
        }

        return parent::prepare($statement, $options);
    }
}

/**
 * Points the application's PDODB at a real scratch database.
 *
 * The connection is buffered, as the application's own is. FOG_TEST_DSN,
 * FOG_TEST_USER and FOG_TEST_PASS name the server, as for every database test.
 *
 * @param string $database The scratch database the parent built.
 *
 * @return void
 */
function apiRouteBindRealDb($database)
{
    require_once __DIR__ . '/directory-db-connect.php';
    putenv('FOG_DIRECTORY_TEST_DB=' . $database);
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $dsn = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';')
        . ';dbname=' . $database . ';charset=utf8';
    $pdo = new ApiRouteSlowPdo(
        $dsn,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
    // An auto_increment step for this child's connection only. SESSION, not
    // GLOBAL: a global change reaches every other client of the server and
    // needs a privilege a test user may not hold.
    $step = (int)getenv('SNAP_AI_STEP');
    if ($step > 1) {
        $pdo->exec('SET SESSION auto_increment_increment = ' . $step);
    }
    directoryTestBindPdodb($pdo);
}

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
        define('FOG_COMMIT', '');
        define('FOG_COMMIT_TIME', '');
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
    $userRow['uAPIToken'] = 'sha256:' . hash('sha256', 'usertoken');
    // SNAP_ROLE_ROW=1: a role 1, a user 1 and a user group 1 exist, for the
    // role edit cases.
    $roleVars = \FOG\Base\FOGCore::getClass('Role', '', true);
    $roleRow = [];
    foreach ($roleVars['databaseFields'] as $column) {
        $roleRow[$column] = '';
    }
    $roleRow['rID'] = 1;
    $roleRow['rName'] = 'before';
    $withRoleRow = '1' === (string)getenv('SNAP_ROLE_ROW');
    $groupVars = \FOG\Base\FOGCore::getClass('UserGroup', '', true);
    $groupRow = ['ugID' => 1, 'ugName' => 'before']
        + array_fill_keys(array_values($groupVars['databaseFields']), '');
    $osVars = \FOG\Base\FOGCore::getClass('OS', '', true);
    $osRow = [];
    foreach ($osVars['databaseFields'] as $column) {
        $osRow[$column] = '';
    }
    $osRow['osID'] = 1;
    $osRow['osName'] = 'before';
    // SNAP_REAL_DB=<database>: the request runs against that real scratch
    // database (the parent built and seeded it) instead of the fake. The
    // write-safety tests need a real server: GET_LOCK, INSERT ... ON
    // DUPLICATE KEY UPDATE and a unique index have no meaning on a fake.
    $realDb = '' !== (string)getenv('SNAP_REAL_DB');
    if ($realDb) {
        apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
        // LoadGlobals builds this on a live server; a host create reaches
        // code that logs through it.
        FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
        // LoadGlobals builds this too; a storage node read asks it whether
        // the node answers (StorageNode::loadOnline()).
        FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    } else {
        // The canned host fixture predates maintenance reservations. Keep
        // its full field inventory for sort and filter validation.
        $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
        $fields = array_diff(
            array_keys($manifest['tables']['hosts']['columns']),
            ['hostMaintenanceOnly', 'hostMaintenanceSiteID']
        );
        FogTestHarness::setStatic('DatabaseManager', '_tableColumns', ['hosts' => array_map('strtolower', $fields)]);
    }
    $db->responder = $realDb ? null : function ($sql, $params) use ($userRow, $osRow, $withOsRow, $roleRow, $groupRow, $withRoleRow, $apiEnabled, $webroot) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'FOG_API_ENABLED', 'settingValue' => $apiEnabled],
                ['settingKey' => 'FOG_API_TOKEN', 'settingValue' => 'sha256:' . hash('sha256', 'servertoken')],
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
        if ($withRoleRow && false !== strpos($sql, '`roles`') && false !== strpos($sql, 'WHERE `rID`')) {
            return $roleRow;
        }
        if ($withRoleRow) {
            if (false !== strpos($sql, 'WHERE `uId`')) {
                return $userRow;
            }
            if (false !== strpos($sql, 'WHERE `ugID`')) {
                return $groupRow;
            }
        }

        return null;
    };
    // A test file may shape the rows the fake answers with: it defines
    // apiRouteRigHook($db) and the child calls it before the request runs.
    if (function_exists('apiRouteRigHook')) {
        apiRouteRigHook($db);
    }
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    foreach (
        [
            // The tables of a test are current: no update is pending.
            'mySchema' => FOG_SCHEMA,
            '_schemaCurrent' => true,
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
    // User 2 exists only in the real-database seed (a second principal).
    // SNAP_PERMS=<a,b>: user 1 holds only these permissions, not '*'.
    $perms = '' !== (string)getenv('SNAP_PERMS') ? explode(',', (string)getenv('SNAP_PERMS')) : ['*'];
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $perms, 2 => ['*']]);
    // SNAP_SESSION=1: the request arrives with a valid session, so the
    // router sees an already-authenticated user before any credential test.
    if ($realDb && '1' === (string)getenv('SNAP_SESSION')) {
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
    }
    // SNAP_BARRIER=<prefix>: signal ready, then wait for <prefix>.go, so two
    // children start their request at the same moment.
    $barrier = (string)getenv('SNAP_BARRIER');
    if ('' !== $barrier) {
        touch($barrier . '.ready.' . getmypid());
        $until = microtime(true) + 20;
        while (!is_file($barrier . '.go') && microtime(true) < $until) {
            usleep(1000);
        }
    }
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
    // Row 44 and the TLS row: a Bearer token, the token endpoint, and on v1
    // every other API credential (Basic, the fog-api-token or fog-user-token
    // header) are refused over plain HTTP. The tests that send one are about
    // something else, so their request arrives as TLS. An unversioned
    // request with a legacy credential stays plain, so it keeps its
    // Deprecation header. A test that wants plain HTTP passes HTTPS ''.
    $path = (string)strtok($uri, '?');
    $legacyCredential = '' !== (string)($env['HTTP_AUTHORIZATION'] ?? '')
        || isset($env['HTTP_FOG_API_TOKEN'])
        || isset($env['HTTP_FOG_USER_TOKEN'])
        || isset($env['PHP_AUTH_USER']);
    if (!isset($env['HTTPS'])
        && (0 === stripos((string)($env['HTTP_AUTHORIZATION'] ?? ''), 'bearer')
            || false !== strpos($path, '/oauth/token')
            || ($legacyCredential && 1 === preg_match('#/api/v1(/|$)#', $path)))
    ) {
        $env['HTTPS'] = 'on';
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
