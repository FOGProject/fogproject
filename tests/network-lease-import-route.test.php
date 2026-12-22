<?php
/**
 * POST /network/leases/import through the real router (forum 18347).
 *
 * WHAT THIS PINS: the route is gated by network.leaseimport and by nothing
 * else the account lacks. An account without that permission is answered 403
 * and an account with only that permission is answered 200 and reaches the
 * handler. The unit test of the permission map alone cannot catch a route that
 * is registered under a name the map does not know, so each case dispatches
 * through the real FastRoute table, hands the result to Route the way
 * setMatches() does, and runs the real runMatches() in a php-cgi child, with
 * the JSON body on the child's stdin. DB-free: FogTestHarness::fakeDb().
 *
 * Usage: php tests/network-lease-import-route.test.php
 * Exit status 0 = pass or skip (no php-cgi), 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

$childPerms = isset($_GET['perms']) ? (string)$_GET['perms'] : null;
if (null !== $childPerms) {
    runLeaseImportChild(explode(',', $childPerms));
    exit(0);
}

/**
 * Runs one POST /network/leases/import as an account holding these
 * permissions, and prints one marker line.
 *
 * @param array $perms the permissions of the account
 *
 * @return void
 */
function runLeaseImportChild(array $perms)
{
    FogTestHarness::boot('network-lease-import-route-child');
    // The handler writes in a transaction, which the fake handle has none
    // of: an in-memory SQLite stands in for the two tables it touches.
    $sqlite = new \PDO('sqlite::memory:');
    $sqlite->exec(
        'CREATE TABLE `networkLeases` (`nlID` INTEGER PRIMARY KEY, `nlServer` TEXT,'
        . ' `nlFamily` TEXT, `nlAddress` TEXT, `nlMAC` TEXT, `nlDUID` TEXT,'
        . ' `nlHostname` TEXT, `nlExpires` TEXT, `nlEngine` TEXT, `nlSeen` TEXT)'
    );
    $sqlite->exec(
        'CREATE TABLE `nfsGroupMembers` (`ngmMemberName` TEXT, `ngmHostname` TEXT)'
    );
    $db = new class($sqlite) extends FogFakeDb {
        /** @var \PDO */
        private $_sqlite;

        /**
         * @param \PDO $sqlite the handle to hand out
         */
        public function __construct(\PDO $sqlite)
        {
            parent::__construct();
            $this->_sqlite = $sqlite;
        }

        /**
         * @return \PDO the SQLite handle
         */
        public function link()
        {
            return $this->_sqlite;
        }
    };
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    $actor = (new User())->set('id', 7)->set('name', 'importer');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $actor);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    $define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
    $define->setAccessible(true);
    $router = Route::newDispatcher(
        function (\FastRoute\RouteCollector $r) use ($define) {
            $define->invoke(null, $r);
        }
    );
    $result = $router->dispatch('POST', '/network/leases/import');
    if (\FastRoute\Dispatcher::FOUND !== $result[0]) {
        echo "NOROUTE\n";
        return;
    }
    // What setMatches() keeps for runMatches().
    FogTestHarness::setStatic(
        'Route',
        'matches',
        [
            'target' => $result[1]['target'],
            'params' => $result[2],
            'name' => $result[1]['name'],
        ]
    );
    try {
        $data = Route::asValue(
            function () {
                Route::runMatches();
            }
        );
        echo 'STATUS 200 ' . str_replace("\n", ' ', json_encode($data)) . "\n";
    } catch (\Throwable $e) {
        if ($e instanceof \RuntimeException) {
            echo 'STATUS ' . $e->getCode() . ' '
                . str_replace("\n", ' ', $e->getMessage()) . "\n";
        } else {
            echo 'CRASH ' . get_class($e) . ' '
                . str_replace("\n", ' ', $e->getMessage()) . "\n";
        }
    }
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param array  $perms the permissions of the account
 * @param string $body  the request body
 *
 * @return string the marker line
 */
function leaseImportChild(array $perms, $body)
{
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/json',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'perms=' . rawurlencode(implode(',', $perms)),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'nlir-err-');
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return 'SPAWN FAILED';
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    foreach (preg_split('/\r?\n/', $out) as $candidate) {
        if (preg_match('/^(STATUS|NOROUTE|CRASH)/', trim($candidate))) {
            return trim($candidate);
        }
    }
    return 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err));
}

FogTestHarness::boot('network-lease-import-route');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request cases did not run');
    $t->skip("no php-cgi binary");
}

if (!extension_loaded('pdo_sqlite')) {
    $t->skip("no pdo_sqlite");
}

$body = json_encode(
    [
        'source' => 'dhcp01',
        'leases' => [
            ['family' => 'v4', 'address' => '10.20.0.15', 'mac' => '00:11:22:33:44:55'],
        ],
    ]
);

// An account with host and settings rights but not network.leaseimport.
$line = leaseImportChild(['host.view', 'host.create', 'settings.edit', 'settings.view'], $body);
$t->check("an account without network.leaseimport is answered 403 (got: $line)", 0 === strpos($line, 'STATUS 403 '));

// An account with only network.leaseimport.
$line = leaseImportChild(['network.leaseimport'], $body);
$t->check(
    "an account with only network.leaseimport is answered 200 and the handler ran (got: $line)",
    1 === preg_match('/^STATUS 200 .*"source":"dhcp01".*"stored":1/', $line)
);

$t->finish();
