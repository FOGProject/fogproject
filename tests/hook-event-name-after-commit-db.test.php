<?php
/**
 * The first use of a hook event writes its name to hookEvents outside the
 * caller's transaction, on a real server (#4379).
 *
 * MariaDB 11.6.2 and later refuse an insert in a transaction with 1020 when
 * another request wrote the table meanwhile, and the caller's own save then
 * fails. This checks:
 *   - inside a transaction, nothing is written before the COMMIT, and the
 *     name is there after it, also after a ROLLBACK;
 *   - without a transaction, the name is written at once;
 *   - a write that fails does not fail the caller.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_directory_test_<pid>.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/hook-event-name-after-commit-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP hook event name after commit DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';

FogTestHarness::boot('hook-event-name-after-commit-db');
FogTestHarness::fakeDb();

$db = directoryTestDatabase();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$pdo = directoryTestPdo();
$pdo->exec(
    'CREATE TABLE `hookEvents` (`heID` INT NOT NULL AUTO_INCREMENT,'
    . '`heName` VARCHAR(255) NOT NULL, PRIMARY KEY(`heID`),'
    . 'UNIQUE INDEX `name` (`heName`)) ENGINE=InnoDB'
);
$pdo->exec('CREATE TABLE `other` (`id` INT PRIMARY KEY) ENGINE=InnoDB');
// The log settings that a save reads.
$pdo->exec('CREATE TABLE `globalSettings` (`settingKey` VARCHAR(255), `settingValue` LONGTEXT)');
directoryTestBindPdodb($pdo);
$DB = FogTestHarness::getStatic('FOGBase', 'DB');

$t = new FogChecks();

// A log line asks whether the schema is current, and this database has none.
FogTestHarness::setStatic('FOGBase', '_schemaCurrent', true);
// No name is known, and the constructor would load every hook.
FogTestHarness::setStatic(\FOG\Base\HookManager::class, 'knownEvents', []);
$hooks = (new \ReflectionClass(\FOG\Base\HookManager::class))->newInstanceWithoutConstructor();

// On this connection, so an uncommitted row counts too.
$here = function (string $name) use ($pdo): int {
    $q = $pdo->query('SELECT COUNT(*) FROM `hookEvents` WHERE `heName` = ' . $pdo->quote($name));
    $count = (int)$q->fetchColumn();
    $q->closeCursor();
    return $count;
};
// On another connection: what is committed.
$stored = function (string $name) use ($admin, $db): int {
    return (int)$admin->query(
        "SELECT COUNT(*) FROM `$db`.`hookEvents` WHERE `heName` = " . $admin->quote($name)
    )->fetchColumn();
};

$during = null;
$DB->transaction(function () use ($hooks, $here, &$during) {
    $hooks->processEvent('TEST_IN_TRANSACTION');
    $during = $here('TEST_IN_TRANSACTION');
});
$t->check('in a transaction: no write before the COMMIT, got ' . $during, 0 === $during);
$t->check('in a transaction: the name is there after the COMMIT', 1 === $stored('TEST_IN_TRANSACTION'));

try {
    $DB->transaction(function () use ($hooks) {
        $hooks->processEvent('TEST_ROLLED_BACK');
        throw new \RuntimeException('no');
    });
} catch (\RuntimeException $e) {
}
$t->check('a rolled back transaction: the name is still written', 1 === $stored('TEST_ROLLED_BACK'));

$hooks->processEvent('TEST_NO_TRANSACTION');
$t->check('without a transaction: the name is written at once', 1 === $stored('TEST_NO_TRANSACTION'));

$pdo->exec('RENAME TABLE `hookEvents` TO `hookEventsAway`');
$thrown = '';
try {
    $DB->transaction(function () use ($hooks, $pdo) {
        $pdo->exec('INSERT INTO `other` (`id`) VALUES (1)');
        $hooks->processEvent('TEST_FAILS_IN_TRANSACTION');
    });
    $hooks->processEvent('TEST_FAILS_WITHOUT');
} catch (\Throwable $e) {
    $thrown = $e->getMessage();
}
$kept = (int)$admin->query("SELECT COUNT(*) FROM `$db`.`other`")->fetchColumn();
$t->check('a write that fails does not fail the caller: ' . $thrown, '' === $thrown && 1 === $kept);

$t->finish();
