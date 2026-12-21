<?php
/**
 * Schema step 538 against a real database: the Network Discovery rows of a
 * deleted host are removed, and the rows of a live host are kept (#2546).
 *
 * RouteEntityDelete::_removeItemsFor() clears these rows on a host delete from now on;
 * the step removes the orphans that earlier deletes left. The cascade map
 * itself is pinned by tests/route-cascade-contract.test.php.
 * With no FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts
 * as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/netdiscovery-orphan-rows-db.test.php
 *
 * It makes its own scratch database and drops it.
 *
 * Usage: php tests/netdiscovery-orphan-rows-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the orphan cleanup step is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_netorphan_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec("CREATE DATABASE `$dbName`");
register_shutdown_function(function () use ($admin, $dbName) {
    $admin->exec("DROP DATABASE IF EXISTS `$dbName`");
});
$pdo = new \PDO(
    $dsn . ';dbname=' . $dbName,
    $user,
    $pass,
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]
);

FogTestHarness::boot('netdiscovery-orphan-rows-db');
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$manifest = require $web . '/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostNetworkNeighbor']['create']));
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostNetworkConnection']['create']));
$pdo->exec('CREATE TABLE `hosts` (`hostID` int NOT NULL, PRIMARY KEY (`hostID`))');
$pdo->exec('INSERT INTO `hosts` (`hostID`) VALUES (12)');
// Host 12 is alive. Host 99 was deleted before the cascade named these tables.
foreach ([12, 99] as $host) {
    $pdo->exec(
        "INSERT INTO `hostNetworkNeighbor` (`hnnHostID`) VALUES ($host)"
    );
    $pdo->exec(
        'INSERT INTO `hostNetworkConnection` '
        . '(`hncHostID`,`hncFirstSeen`,`hncLastSeen`) '
        . "VALUES ($host,'2026-12-01 09:00:00','2026-12-01 09:00:00')"
    );
}

// The step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents($web . '/commons/schema.php');
if (!preg_match('/\n\/\/ (\d+)\n\$this->schema\[\] = (\[\n    \/\/ Network Discovery rows of deleted hosts.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: the orphan cleanup step was not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[2] . ';');
foreach ($statements as $sql) {
    $pdo->exec($sql);
}
// A rerun changes nothing.
foreach ($statements as $sql) {
    $pdo->exec($sql);
}

$t->check(
    'the neighbor rows of the deleted host are gone, the live host keeps its row',
    [12] === array_map('intval', $pdo->query(
        'SELECT `hnnHostID` FROM `hostNetworkNeighbor`'
    )->fetchAll(\PDO::FETCH_COLUMN))
);
$t->check(
    'the connection rows of the deleted host are gone, the live host keeps its row',
    [12] === array_map('intval', $pdo->query(
        'SELECT `hncHostID` FROM `hostNetworkConnection`'
    )->fetchAll(\PDO::FETCH_COLUMN))
);

$t->finish();
