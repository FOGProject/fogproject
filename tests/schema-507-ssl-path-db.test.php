<?php
/**
 * Schema step 507 moves the default storage-node SSL path out of the snapin
 * folder (#2336).
 *
 * The installer now keeps the .srvprivate.key and .srvpublic.crt links in
 * /opt/fog/pki/client and retires /opt/fog/snapins/ssl. certDecrypt() opens
 * <ngmSSLPath>/.srvprivate.key, so a row still naming the old default would
 * point at a directory that no longer holds the key. This runs the REAL step
 * 507 statements against a scratch nfsGroupMembers table and checks:
 *   - the old default is rewritten with no, one or two trailing slashes
 *     (step 212 wrote it bare; the storage node form writes it with one);
 *   - a path an admin set is left alone, including one that only starts
 *     with the old default.
 *
 * The table is the minimum the step reads: ngmSSLPath and a key. The step
 * changes no column, so nothing else bears on it.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=13358' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-507-ssl-path-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 507 ssl path: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-507-ssl-path-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema507_test_' . getmypid();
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

$pdo->exec(
    'CREATE TABLE `nfsGroupMembers` ( `ngmID` int(11) NOT NULL AUTO_INCREMENT, '
    . '`ngmMemberName` varchar(250) NOT NULL, `ngmSSLPath` longtext NOT NULL, '
    . 'PRIMARY KEY (`ngmID`) ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb3 '
    . 'COLLATE=utf8mb3_general_ci ROW_FORMAT=DYNAMIC'
);

// Required AFTER boot, as the step 450 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    507
);
$step = $steps[506] ?? null;
if (!is_array($step) || !$step
    || false === strpos(implode("\n", array_filter($step, 'is_string')), '/opt/fog/pki/client')
) {
    fwrite(STDERR, "FAIL: schema 507 must be the SSL path step at index 506\n");
    exit(1);
}

$rows = [
    1 => '/opt/fog/snapins/ssl',
    2 => '/opt/fog/snapins/ssl/',
    3 => '/opt/fog/snapins/ssl//',
    4 => '/srv/fog/snapins/ssl',
    5 => '/opt/fog/snapins/ssl2',
    6 => '/opt/fog/pki/client',
    7 => '/etc/my-fog-ssl/',
];
$ins = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmSSLPath`) VALUES (?, ?, ?)'
);
foreach ($rows as $id => $path) {
    $ins->execute([$id, "node$id", $path]);
}

$failures = [];
try {
    foreach ($step as $sql) {
        if (is_string($sql)) {
            $pdo->exec($sql);
        } else {
            $failures[] = 'step 507 holds a non-string element';
        }
    }
} catch (\Throwable $e) {
    $failures[] = 'the step threw: ' . $e->getMessage();
}

$got = $pdo->query('SELECT `ngmID`, `ngmSSLPath` FROM `nfsGroupMembers` ORDER BY `ngmID`')
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
$want = [
    1 => '/opt/fog/pki/client',
    2 => '/opt/fog/pki/client',
    3 => '/opt/fog/pki/client',
    4 => '/srv/fog/snapins/ssl',
    5 => '/opt/fog/snapins/ssl2',
    6 => '/opt/fog/pki/client',
    7 => '/etc/my-fog-ssl/',
];
foreach ($want as $id => $path) {
    if (($got[$id] ?? null) !== $path) {
        $failures[] = "row $id ('{$rows[$id]}'): want '$path', got '"
            . ($got[$id] ?? 'missing') . "'";
    }
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

if ($failures) {
    fwrite(STDERR, "FAIL: schema 507 ssl path\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 507 rewrites only the old default SSL path\n";
FogTestHarness::verdict(0);
