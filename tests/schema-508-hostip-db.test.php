<?php
/**
 * Schema step 508 widens hosts.hostIP from varchar(25) to varchar(45) (#2359).
 *
 * An IPv6 address is up to 39 characters and the IPv4-mapped form is up to
 * 45, so varchar(25) cut a client address without an error. This runs the
 * REAL step 508 statements against a scratch hosts table and checks:
 *   - the column is varchar(45) NOT NULL DEFAULT '' afterward;
 *   - the index new_index1 still covers hostIP;
 *   - an existing row is intact, and a 45-character address now round-trips;
 *   - a second run is harmless (a MODIFY to the same type);
 *   - the manifest and FOG_SCHEMA agree with the step.
 *
 * The table carries the longtext NOT NULL DEFAULT '' columns the real hosts
 * table has, since a MODIFY rechecks every column default.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-508-hostip-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 508 hostIP: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-508-hostip-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema508_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$pdo = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("DROP DATABASE IF EXISTS `$db`");
$pdo->exec("CREATE DATABASE `$db`");
$pdo->exec("USE `$db`");

// The old shape: varchar(25), the index, and longtext NOT NULL DEFAULT ''.
$pdo->exec(portableCreate(
    $pdo,
    'CREATE TABLE `hosts` ( `hostID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`hostName` varchar(16) NOT NULL, '
    . "`hostDesc` longtext NOT NULL DEFAULT '', "
    . "`hostIP` varchar(25) NOT NULL DEFAULT '', "
    . "`hostPubKey` longtext NOT NULL DEFAULT '', "
    . 'PRIMARY KEY (`hostID`), UNIQUE KEY `hostName` (`hostName`), '
    . 'KEY `new_index1` (`hostIP`) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 '
    . 'COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC'
));
$pdo->exec("INSERT INTO `hosts` (`hostName`, `hostIP`) VALUES ('h1', '10.0.0.5')");

// Required AFTER boot, as the step 450 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    508
);
$step = $steps[507] ?? null;
if (!is_array($step) || !$step
    || false === strpos(implode("\n", array_filter($step, 'is_string')), 'hostIP')
) {
    fwrite(STDERR, "FAIL: schema 508 must be the hostIP step at index 507\n");
    exit(1);
}

$failures = [];
$run = function () use ($step, $pdo, &$failures) {
    try {
        foreach ($step as $sql) {
            if (is_string($sql)) {
                $pdo->exec($sql);
            } else {
                $failures[] = 'step 508 holds a non-string element';
            }
        }
    } catch (\Throwable $e) {
        $failures[] = 'the step threw: ' . $e->getMessage();
    }
};

$long = '0000:0000:0000:0000:0000:ffff:255.255.255.255'; // 45 characters
foreach ([1, 2] as $pass_no) {
    $run();
    $col = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'hosts' AND COLUMN_NAME = 'hostIP'"
    )->fetch(\PDO::FETCH_ASSOC);
    if (($col['COLUMN_TYPE'] ?? '') !== 'varchar(45)') {
        $failures[] = "run $pass_no: type is " . ($col['COLUMN_TYPE'] ?? 'missing');
    }
    if (($col['IS_NULLABLE'] ?? '') !== 'NO') {
        $failures[] = "run $pass_no: column is nullable";
    }
    if (trim((string)($col['COLUMN_DEFAULT'] ?? 'x'), "'") !== '') {
        $failures[] = "run $pass_no: default is not empty";
    }
    $idx = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '$db' "
        . "AND TABLE_NAME = 'hosts' AND INDEX_NAME = 'new_index1' AND COLUMN_NAME = 'hostIP'"
    )->fetchColumn();
    if ((int)$idx !== 1) {
        $failures[] = "run $pass_no: new_index1 no longer covers hostIP";
    }
    $row = $pdo->query("SELECT `hostIP` FROM `hosts` WHERE `hostName` = 'h1'")->fetchColumn();
    if ($row !== '10.0.0.5') {
        $failures[] = "run $pass_no: row changed to " . var_export($row, true);
    }
}

try {
    $pdo->exec("INSERT INTO `hosts` (`hostName`, `hostIP`) VALUES ('h2', '$long')");
    $back = $pdo->query("SELECT `hostIP` FROM `hosts` WHERE `hostName` = 'h2'")->fetchColumn();
    if ($back !== $long) {
        $failures[] = "a 45-character address came back as " . var_export($back, true);
    }
} catch (\Throwable $e) {
    $failures[] = 'a 45-character address was refused: ' . $e->getMessage();
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

// The manifest and FOG_SCHEMA move with the step.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$mCol = $manifest['tables']['hosts']['columns']['hostIP'] ?? '';
if ($mCol !== "varchar(45) NOT NULL DEFAULT ''") {
    $failures[] = "manifest hostIP is '$mCol'";
}
$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 508) {
    $failures[] = 'FOG_SCHEMA is below 508';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 508 hostIP\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 508 widens hosts.hostIP to varchar(45), twice, with the index and row intact\n";
FogTestHarness::verdict(0);
