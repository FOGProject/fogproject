<?php
/**
 * A scratch database for the Overview list queries (the clickable counts).
 *
 * Each overview-list-*-db.test.php boots FOG, connects to the server named
 * by the FOG_TEST_DSN variable, creates a per-run database holding every
 * manifest table, and binds the application's own PDODB to it, so the page
 * classes' static queries (and Route, for the storage node slots) run for
 * real. User 1 is signed in and holds every permission.
 *
 * Included, never run: run-all.sh globs tests/*.test.php at the top level
 * only, so a helper in tests/lib/ is invisible to it.
 */

use FOG\Db\PDODB;
use FOG\Items\User;

require_once __DIR__ . '/fog-test-harness.php';

/**
 * Connects, makes the per-run database with every manifest table, and binds
 * the framework to it. Ends the test as a SKIP when FOG_TEST_DSN is not set.
 *
 * @param FogChecks $t The test's checks.
 *
 * @return \PDO The connection to the scratch database.
 */
function overviewListDbOpen(FogChecks $t)
{
    $dsn = getenv('FOG_TEST_DSN');
    if (false === $dsn || '' === $dsn) {
        $t->skip('no FOG_TEST_DSN set; SQL semantics not executed');
    }
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $database = 'fog_overview_list_' . getmypid();
    $server = rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)$dsn), ';');
    $admin = new \PDO(
        $server,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $admin->exec("DROP DATABASE IF EXISTS `$database`");
    $admin->exec("CREATE DATABASE `$database`");
    $admin = null;
    $pdo = new \PDO(
        $server . ';dbname=' . $database,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_EMULATE_PREPARES => false,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        ]
    );
    register_shutdown_function(static function () use ($pdo, $database) {
        $pdo->exec("DROP DATABASE IF EXISTS `$database`");
    });
    $pdo->exec("SET SESSION sql_mode = ''");
    // The manifest tables carry no foreign key, so they go in any order.
    $manifest = require dirname(__DIR__, 2) . '/packages/web/commons/schema-expected.php';
    foreach ($manifest['tables'] as $spec) {
        if (!empty($spec['create'])) {
            $pdo->exec(portableCreate($pdo, $spec['create']));
        }
    }
    $pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (1, 'list-tester', 'x')");
    FogTestHarness::setStatic(PDODB::class, '_link', $pdo);
    FogTestHarness::setStatic(PDODB::class, '_dbName', $database);
    FogTestHarness::setStatic('FOGBase', 'DB', new PDODB());
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $_SESSION = [];
    return $pdo;
}
