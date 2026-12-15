<?php
/**
 * Schema step 536 against a real database: the hostNetworkConnection table,
 * the retention setting, and the backfill from hostNetworkNeighbor (#2477).
 *
 * A fake database cannot say whether the backfill SQL is valid, or whether
 * it groups as written. This test runs it, with ONLY_FULL_GROUP_BY in the
 * sql_mode, so a statement that only runs because FOG clears sql_mode fails
 * here. Like tests/network-leases-db.test.php it needs a server, and with no
 * FOG_TEST_DSN it prints SKIP and exits 0, which run-all.sh counts as a pass.
 *
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/netdiscovery-history-db.test.php
 *
 * It makes its own scratch database and drops it. hostNetworkNeighbor comes
 * from the schema manifest; the step itself makes the rest.
 *
 * WHAT THIS PINS:
 *   - the table has the columns of the manifest, in order;
 *   - the setting exists with value 0, in Logging Settings;
 *   - one history row per distinct (host, lower-case MAC, heard, chassis ID,
 *     port ID) of the dated rows; a row with no date is skipped;
 *   - the lowest hnnID of each key supplies the copied columns, and both
 *     dates are its hnnDate;
 *   - hncHeard is 0 for an interface that heard nothing, and 1 for a
 *     neighbor that sent only Autoneg false, or only PVID 0;
 *   - the Switch filter's SQL heard rule
 *     (HostNetworkNeighborManager::notHeardSql()) agrees on the same rows.
 *
 * Usage: php tests/netdiscovery-history-db.test.php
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

use FOG\Managers\HostNetworkNeighborManager;

$dsn = getenv('FOG_TEST_DSN');
if (!$dsn) {
    echo "SKIP  no FOG_TEST_DSN set; the history step is not run\n";
    exit(0);
}
if (!extension_loaded('pdo_mysql')) {
    fwrite(STDERR, "FAIL: FOG_TEST_DSN is set but the pdo_mysql driver is missing.\n");
    exit(1);
}

require __DIR__ . '/lib/fog-test-harness.php';

$user = getenv('FOG_TEST_USER') ?: 'root';
$pass = getenv('FOG_TEST_PASS') ?: '';
$dbName = 'fog_nethistory_' . getmypid();
$admin = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
$admin->exec('SET SESSION lock_wait_timeout = 5');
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
// Stricter than FOG's runtime, which clears sql_mode: the backfill must be
// valid SQL under ONLY_FULL_GROUP_BY.
$pdo->exec(
    "SET SESSION sql_mode = 'ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,"
    . "NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO'"
);

FogTestHarness::boot('netdiscovery-history-db');
$t = new FogChecks();

$web = dirname(__DIR__) . '/packages/web';
$manifest = require $web . '/commons/schema-expected.php';
$pdo->exec(portableCreate($pdo, $manifest['tables']['hostNetworkNeighbor']['create']));
$pdo->exec(
    'CREATE TABLE `globalSettings` (`settingID` int NOT NULL AUTO_INCREMENT, '
    . '`settingKey` varchar(255) NOT NULL, `settingDesc` longtext, '
    . '`settingValue` longtext, `settingCategory` varchar(255), '
    . 'PRIMARY KEY (`settingID`), UNIQUE KEY `settingKey` (`settingKey`))'
);

// The current reports the step backfills from. Columns not named are the
// table defaults: '' for text, NULL for numbers.
$seed = [
    // Host 12, eth0: one key reported three times (two neighbors on the
    // same port and a second spelling of the MAC). hnnID 1 supplies it.
    [1, 12, 'eth0', 'AA:BB:CC:00:00:01', ['hnnChassisID' => 'c1', 'hnnPortID' => 'Gi1/0/1', 'hnnSysName' => 'FIRST', 'hnnPVID' => 30, 'hnnSpeed' => 1000], '2026-12-01 09:00:00'],
    [2, 12, 'eth0', 'AA:BB:CC:00:00:01', ['hnnChassisID' => 'c1', 'hnnPortID' => 'Gi1/0/1', 'hnnSysName' => 'SECOND'], '2026-12-01 09:00:00'],
    [3, 12, 'eth0', 'aa:bb:cc:00:00:01', ['hnnChassisID' => 'c1', 'hnnPortID' => 'Gi1/0/1', 'hnnSysName' => 'THIRD'], '2026-12-01 09:00:00'],
    // Same MAC, another port: its own key.
    [4, 12, 'eth0', 'aa:bb:cc:00:00:01', ['hnnChassisID' => 'c1', 'hnnPortID' => 'Gi1/0/2', 'hnnSysName' => 'OTHER-PORT'], '2026-12-01 09:00:00'],
    // An interface that heard nothing.
    [5, 12, 'eth1', 'aa:bb:cc:00:00:02', [], '2026-12-01 09:00:00'],
    // A neighbor that sent only Autoneg false.
    [6, 12, 'eth2', 'aa:bb:cc:00:00:03', ['hnnAutoneg' => 0], '2026-12-01 09:00:00'],
    // A neighbor that sent only PVID 0.
    [7, 12, 'eth3', 'aa:bb:cc:00:00:04', ['hnnPVID' => 0], '2026-12-01 09:00:00'],
    // No date: skipped.
    [8, 12, 'eth4', 'aa:bb:cc:00:00:05', ['hnnChassisID' => 'c9', 'hnnPortID' => 'p9'], null],
    // Another host with the same MAC and port: its own key.
    [9, 13, 'eth0', 'aa:bb:cc:00:00:01', ['hnnChassisID' => 'c1', 'hnnPortID' => 'Gi1/0/1', 'hnnSysName' => 'HOST13'], '2026-12-02 10:00:00'],
];
foreach ($seed as [$id, $host, $if, $mac, $cols, $date]) {
    $cols += ['hnnID' => $id, 'hnnHostID' => $host, 'hnnInterface' => $if, 'hnnMAC' => $mac, 'hnnDate' => $date];
    $names = array_keys($cols);
    $pdo->prepare(
        'INSERT INTO `hostNetworkNeighbor` (`' . implode('`,`', $names) . '`) VALUES (:'
        . implode(',:', $names) . ')'
    )->execute($cols);
}

// The step, run as the installer runs it: every statement in order.
$schema = (string)file_get_contents($web . '/commons/schema.php');
if (!preg_match('/\n\/\/ (\d+)\n\$this->schema\[\] = (\[\n    \/\/ Network Discovery connection history.*?\n\]);/s', $schema, $m)) {
    fwrite(STDERR, "FAIL: the connection history step was not found in schema.php\n");
    exit(1);
}
$statements = eval('return ' . $m[2] . ';');
foreach ($statements as $sql) {
    $pdo->exec($sql);
}

$columns = $pdo->query(
    "SELECT `COLUMN_NAME`,`IS_NULLABLE` FROM `information_schema`.`COLUMNS` "
    . "WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'hostNetworkConnection' "
    . 'ORDER BY `ORDINAL_POSITION`'
)->fetchAll(\PDO::FETCH_KEY_PAIR);
$want = [];
foreach ($manifest['tables']['hostNetworkConnection']['columns'] as $name => $def) {
    $want[$name] = false !== strpos($def, 'NOT NULL') ? 'NO' : 'YES';
}
$t->check(
    'the table has the manifest columns, in order, with the same NULL rule',
    $want === $columns && 14 === count($columns)
);
$t->check(
    'the step adds the retention setting with value 0 in Logging Settings',
    [['settingValue' => '0', 'settingCategory' => 'Logging Settings']] === $pdo->query(
        "SELECT `settingValue`,`settingCategory` FROM `globalSettings` "
        . "WHERE `settingKey` = 'FOG_NETDISCOVERY_HISTORY_RETENTION_DAYS'"
    )->fetchAll()
);

$rows = $pdo->query(
    'SELECT * FROM `hostNetworkConnection` ORDER BY `hncHostID`,`hncMAC`,`hncPortID`'
)->fetchAll();
$byKey = [];
foreach ($rows as $r) {
    $byKey[$r['hncHostID'] . '|' . $r['hncMAC'] . '|' . $r['hncPortID']] = $r;
}
$t->check(
    'one history row per distinct (host, lower-case MAC, heard, chassis, port) of the dated rows',
    6 === count($rows) && 6 === count($byKey)
        && !isset($byKey['12|aa:bb:cc:00:00:05|p9'])
);
$first = $byKey['12|aa:bb:cc:00:00:01|Gi1/0/1'] ?? [];
$t->check(
    'the lowest hnnID of a key supplies the copied columns and both dates',
    'FIRST' === ($first['hncSysName'] ?? null)
        && '30' === (string)($first['hncPVID'] ?? '')
        && '1000' === (string)($first['hncSpeed'] ?? '')
        && 'eth0' === ($first['hncInterface'] ?? null)
        && '2026-12-01 09:00:00' === ($first['hncFirstSeen'] ?? null)
        && '2026-12-01 09:00:00' === ($first['hncLastSeen'] ?? null)
        && '1' === (string)($first['hncHeard'] ?? '')
);
$t->check(
    'the MAC is stored lower-case, and the other port and the other host are their own rows',
    isset($byKey['12|aa:bb:cc:00:00:01|Gi1/0/2'])
        && 'HOST13' === ($byKey['13|aa:bb:cc:00:00:01|Gi1/0/1']['hncSysName'] ?? null)
        && '2026-12-02 10:00:00' === ($byKey['13|aa:bb:cc:00:00:01|Gi1/0/1']['hncFirstSeen'] ?? null)
);
$t->check(
    'an interface that heard nothing has hncHeard = 0',
    '0' === (string)($byKey['12|aa:bb:cc:00:00:02|']['hncHeard'] ?? '')
);
$t->check(
    'a neighbor that sent only Autoneg false, or only PVID 0, has hncHeard = 1',
    '1' === (string)($byKey['12|aa:bb:cc:00:00:03|']['hncHeard'] ?? '')
        && '1' === (string)($byKey['12|aa:bb:cc:00:00:04|']['hncHeard'] ?? '')
);
$notHeard = $pdo->query(
    'SELECT `hnnID` FROM `hostNetworkNeighbor` WHERE '
    . HostNetworkNeighborManager::notHeardSql('`hostNetworkNeighbor`')
    . ' ORDER BY `hnnID`'
)->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'the Switch filter heard rule matches only the interface that heard nothing',
    ['5'] === array_map('strval', $notHeard)
);

$t->finish();
