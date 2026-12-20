<?php
/**
 * Snapins -> Overview: the list behind the Hosts Assigned count.
 *
 * SnapinManagement::overviewAssignedHosts() lists the hosts overviewAssigned()
 * counts: snapinAssoc joined to hosts, by name, with no LIMIT, inside the host
 * scope fragment.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-snapin-hosts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\SnapinManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-snapin-hosts');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

// Snapin 5: hosts 1, 2 and 4 (4 is outside the scope below). Snapin 6: host 3.
// Association 99 names a host that was deleted.
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES '
    . "(1, 'b-host', 0), (2, 'a-host', 0), (3, 'other', 0), (4, 'away', 0)"
);
$pdo->exec(
    'INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES '
    . '(1, 5), (2, 5), (4, 5), (3, 6), (99, 5)'
);
$ids = static function (array $rows) {
    return array_column($rows, 'id');
};

$rows = SnapinManagement::overviewAssignedHosts(5);
$t->check('lists the hosts with the snapin, by name', [2, 4, 1] === $ids($rows));
$t->check('rows are id and name only', ['id' => 2, 'name' => 'a-host'] === $rows[0]);
$t->check(
    'the list is what overviewAssigned() counts, a deleted host in neither',
    count($rows) === SnapinManagement::overviewAssigned(5)
);
$t->check('scope: a host outside the fragment is not listed', [2, 1] === $ids(SnapinManagement::overviewAssignedHosts(5, '`hosts`.`hostID` <> 4')));
$t->check('scope: nothing in scope is an empty list', [] === SnapinManagement::overviewAssignedHosts(5, '1=0'));
$t->check('an invalid id is an empty list', [] === SnapinManagement::overviewAssignedHosts(0));
$t->check('an unknown id is an empty list', [] === SnapinManagement::overviewAssignedHosts(99));

$hosts = [];
$assoc = [];
for ($i = 1; $i <= 201; $i++) {
    $hosts[] = sprintf("(%d, 'many%03d', 0)", 100 + $i, $i);
    $assoc[] = sprintf('(%d, 7)', 100 + $i);
}
$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES ' . implode(', ', $hosts));
$pdo->exec('INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES ' . implode(', ', $assoc));
$t->check('201 hosts all come back', 201 === count(SnapinManagement::overviewAssignedHosts(7)));
$t->finish();
