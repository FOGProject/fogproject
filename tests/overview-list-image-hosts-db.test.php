<?php
/**
 * Images -> Overview: the list behind the Hosts Assigned count.
 *
 * ImageManagement::overviewAssignedHosts() lists the hosts overviewAssigned()
 * counts: hostImage = the image, pending hosts included, by name, with no
 * LIMIT, inside the host scope fragment.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-image-hosts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\ImageManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-image-hosts');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

// Image 5: hosts 1-3 (3 is pending), host 4 is outside the scope below.
// Image 6: host 5.
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostImage`) VALUES '
    . "(1, 'b-host', 0, 5), (2, 'a-host', 0, 5), (3, 'c-pending', 1, 5), "
    . "(4, 'away', 0, 5), (5, 'other', 0, 6), (6, 'none', 0, 0)"
);
$ids = static function (array $rows) {
    return array_column($rows, 'id');
};

$rows = ImageManagement::overviewAssignedHosts(5);
$t->check('lists the hosts with the image, pending included, by name', [2, 4, 1, 3] === $ids($rows));
$t->check('rows are id and name only', ['id' => 2, 'name' => 'a-host'] === $rows[0]);
$t->check(
    'the list is what overviewAssigned() counts',
    count($rows) === ImageManagement::overviewAssigned(5)
);
$t->check('scope: a host outside the fragment is not listed', [2, 1, 3] === $ids(ImageManagement::overviewAssignedHosts(5, '`hosts`.`hostID` <> 4')));
$t->check('scope: nothing in scope is an empty list', [] === ImageManagement::overviewAssignedHosts(5, '1=0'));
$t->check('an invalid id lists nothing, not the unassigned hosts', [] === ImageManagement::overviewAssignedHosts(0));
$t->check('an unknown id is an empty list', [] === ImageManagement::overviewAssignedHosts(99));

$rows = [];
for ($i = 1; $i <= 201; $i++) {
    $rows[] = sprintf("(%d, 'many%03d', 0, 7)", 100 + $i, $i);
}
$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`, `hostImage`) VALUES ' . implode(', ', $rows));
$t->check('201 hosts all come back', 201 === count(ImageManagement::overviewAssignedHosts(7)));
$t->finish();
