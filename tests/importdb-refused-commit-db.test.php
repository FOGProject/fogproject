<?php
/**
 * Schema::importdb() reports a COMMIT that the server refused.
 *
 * It answered true, "imported", whatever the COMMIT said, so a restore whose
 * rows were rolled back read as a success.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_importdb_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/importdb-refused-commit-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP importdb refused commit DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('importdb-refused-commit-db');
FogTestHarness::fakeDb();
require __DIR__ . '/lib/refused-commit-db.php';

// Per-run name (#2532).
$db = 'fog_importdb_test_' . getmypid();
$connect = function ($database) {
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    return new \PDO(
        '' === $database
            ? preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN'))
            : directoryTestDsn($database),
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
};
$admin = $connect('');
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
$file = tempnam(sys_get_temp_dir(), 'fogimport');
register_shutdown_function(static function () use ($admin, $db, $file) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
    @unlink($file);
});
$admin->exec("CREATE TABLE `$db`.`t` (`id` INT PRIMARY KEY) ENGINE=InnoDB");
$rows = function () use ($admin, $db) {
    return implode(',', $admin->query("SELECT id FROM `$db`.`t` ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
};

$t = new FogChecks();

directoryTestBindPdodb($connect($db));
// A PDODB that goes away closes the shared connection, so keep this one.
$replaced = FogTestHarness::getStatic('FOGBase', 'DB');
$DB = new RefusedCommitDb();
FogTestHarness::setStatic('FOGBase', 'DB', $DB);

file_put_contents($file, "INSERT INTO `t` VALUES (1),(2);\n");
$t->check('an import that commits answers true', true === (new \FOG\Items\Schema())->importdb($file));
$t->check('and its rows are stored', '1,2' === $rows());

file_put_contents($file, "INSERT INTO `t` VALUES (3);\n");
RefusedCommitDb::$killer = $admin;
$result = (new \FOG\Items\Schema())->importdb($file);
$t->check('the COMMIT was reached', null === RefusedCommitDb::$killer);
$t->check('a refused COMMIT is an error', is_string($result) && false !== strpos($result, 'COMMIT'));
$t->check('and its rows are not stored', '1,2' === $rows());

$t->finish();
