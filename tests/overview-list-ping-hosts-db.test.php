<?php
/**
 * Hosts -> Overview: the list behind the Online and Offline counts.
 *
 * HostManagement::overviewPingHosts() lists the non-pending hosts the tiles
 * count, by name, with no LIMIT, inside the host scope fragment.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-ping-hosts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\HostManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-ping-hosts');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

$off = SOCKET_ETIMEDOUT;
// 1-3 online, 4-5 offline, 6 unknown (no ping code), 7 pending and offline,
// 8 offline but outside the scope below.
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostPingCode`) VALUES '
    . "(1, 'on-b', 0, '0'), (2, 'on-a', 0, '0'), (3, 'on-c', 0, '0'), "
    . "(4, 'off-b', 0, '$off'), (5, 'off-a', 0, '$off'), (6, 'new', 0, NULL), "
    . "(7, 'pend', 1, '$off'), (8, 'away', 0, '$off')"
);
$ids = static function (array $rows) {
    return array_column($rows, 'id');
};

$online = HostManagement::overviewPingHosts('online', null);
$t->check('online: the online hosts, by name', [2, 1, 3] === $ids($online));
$t->check('online: rows are id and name only', ['id' => 2, 'name' => 'on-a'] === $online[0]);
$offline = HostManagement::overviewPingHosts('offline', null);
$t->check('offline: pending and unknown hosts are left out', [8, 5, 4] === $ids($offline));
$t->check('offline: by name', ['away', 'off-a', 'off-b'] === array_column($offline, 'name'));
$t->check(
    'the list is what the tiles count',
    count($offline) === HostManagement::overviewCounts(
        $pdo->query('SELECT `hostPingCode` AS `code`, COUNT(*) AS `n` FROM `hosts` WHERE `hostPending` = 0 GROUP BY `hostPingCode`')->fetchAll(\PDO::FETCH_ASSOC),
        true
    )['offline']
);

// A scoped user sees only the hosts in scope.
$scoped = HostManagement::overviewPingHosts('offline', '`hosts`.`hostID` <> 8');
$t->check('scope: a host outside the fragment is not listed', [5, 4] === $ids($scoped));
$t->check('scope: nothing in scope is an empty list', [] === HostManagement::overviewPingHosts('offline', '1=0'));

// The popup lists what the tile counts, however many that is.
$rows = [];
for ($i = 1; $i <= 201; $i++) {
    $rows[] = sprintf("(%d, 'many%03d', 0, '%s')", 100 + $i, $i, $off);
}
$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostPingCode`) VALUES ' . implode(', ', $rows));
$t->check('201 more offline hosts all come back', 201 + 3 === count(HostManagement::overviewPingHosts('offline', null)));

$t->check('an empty table is an empty list', (function () use ($pdo) {
    $pdo->exec('DELETE FROM `hosts`');
    return [] === HostManagement::overviewPingHosts('online', null);
})());
$t->finish();
