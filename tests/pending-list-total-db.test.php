<?php
/**
 * The total of the two pending lists counts pending rows only (#3486).
 *
 * The page showed "filtered from 5 total entries" for a list with no filter,
 * because recordsTotal counted the whole table. A search in the grid still
 * lowers recordsFiltered and not the total.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, named with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/pending-list-total-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\HostManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP pending list total DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('pendingtotal');
$t = new FogChecks();

$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec(
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES (1, 'one', '1'), (2, 'two', '1'),"
    . " (3, 'three', '0'), (4, 'four', '0'), (5, 'five', '0')"
);
$pdo->exec(
    "INSERT INTO `hostMAC` (`hmID`, `hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES"
    . " (1, 3, '02:00:00:00:00:01', '1', '0'), (2, 3, '02:00:00:00:00:02', '0', '1'),"
    . " (3, 4, '02:00:00:00:00:03', '1', '0')"
);

$rows = new \ReflectionMethod(HostManagement::class, '_pendingRows');
if (PHP_VERSION_ID < 80100) {
    $rows->setAccessible(true);
}
foreach (['host' => 2, 'macaddressassociation' => 1] as $class => $want) {
    $list = json_decode($rows->invoke(null, $class), true);
    $t->check(
        "$class: the total is the pending rows ($want), not the table (" . ($list['recordsTotal'] ?? 'none') . ')',
        $want === ($list['recordsTotal'] ?? null)
            && $want === ($list['recordsFiltered'] ?? null)
            && $want === count($list['data'] ?? [])
    );
}

$t->finish();
