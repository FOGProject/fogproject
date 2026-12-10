<?php
/**
 * Connections to the directory DB tests' scratch database, without building
 * it. tests/lib/directory-db.php builds it and includes this file; a forked
 * worker includes this file alone, so it never resets what its parent set up.
 *
 * Environment: FOG_TEST_DSN (mysql:host=...;port=...), FOG_TEST_USER (default
 * root) and FOG_TEST_PASS (default empty). The database is
 * fog_directory_test_<pid>, see directoryTestDatabase().
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * The scratch database name, one per test run. Two runs at once on one MySQL
 * server would drop each other's fixed-name database (#2532). The first caller
 * (the test process) computes the name and exports it, so a worker, a forked
 * child or a php -S server gets the parent's name, not its own getmypid().
 */
function directoryTestDatabase()
{
    $name = getenv('FOG_DIRECTORY_TEST_DB');
    if (false === $name || '' === $name) {
        $name = 'fog_directory_test_' . getmypid();
        putenv('FOG_DIRECTORY_TEST_DB=' . $name);
    }
    return $name;
}

/** The DSN with its database replaced by the scratch one. */
function directoryTestDsn($database = null)
{
    if (null === $database) {
        $database = directoryTestDatabase();
    }
    $dsn = preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'));
    return rtrim($dsn, ';') . ';dbname=' . $database;
}

/** A new connection to the scratch database. */
function directoryTestPdo()
{
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $pdo = new \PDO(
        directoryTestDsn(),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
        ]
    );
    if (directoryTestDatabase() !== (string)$pdo->query('SELECT DATABASE()')->fetchColumn()) {
        throw new \RuntimeException('directory DB tests only run in ' . directoryTestDatabase());
    }
    return $pdo;
}

/**
 * Points the application's own PDODB at $pdo, so code that reaches the
 * database through FOGBase::$DB (Route::getList() and the like) uses it.
 */
function directoryTestBindPdodb(\PDO $pdo)
{
    if (!defined('DATABASE_NAME')) {
        define('DATABASE_NAME', directoryTestDatabase());
    }
    $link = new \ReflectionProperty(FOG\Db\PDODB::class, '_link');
    if (PHP_VERSION_ID < 80100) {
        $link->setAccessible(true);
    }
    $link->setValue(null, $pdo);
    // PDODB::query() refuses to run until it knows its database name.
    $name = new \ReflectionProperty(FOG\Db\PDODB::class, '_dbName');
    if (PHP_VERSION_ID < 80100) {
        $name->setAccessible(true);
    }
    $name->setValue(null, directoryTestDatabase());
    $db = new FOG\Db\PDODB();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
}
