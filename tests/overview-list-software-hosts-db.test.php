<?php
/**
 * Software -> Overview: the list behind the Hosts Targeted and bucket counts.
 *
 * SoftwareManagement::overviewTargetHosts() lists every host the entry
 * targets with its status bucket, by the rows of overviewSummary(), with no
 * cap (the pane list stops at OVERVIEW_HOST_ROWS), inside the host scope
 * fragment.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-software-hosts-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\SoftwareManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-software-hosts');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

$pdo->exec(
    "INSERT INTO `software` (`swID`, `swName`, `swPackage`, `swEnabled`) VALUES (5, 'App', 'app', 1)"
);
// Hosts 1-3 and 4 are linked to the entry; 4 is outside the scope below.
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES '
    . "(1, 'b-host', 0), (2, 'a-host', 0), (3, 'c-host', 0), (4, 'away', 0), (5, 'unlinked', 0)"
);
$pdo->exec('INSERT INTO `softwareAssoc` (`swaHostID`, `swaSoftwareID`) VALUES (1, 5), (2, 5), (3, 5), (4, 5)');
$pdo->exec(
    'INSERT INTO `softwareStatus` (`sstHostID`, `sstSoftwareID`, `sstStatus`) VALUES '
    . "(1, 5, 'failed'), (2, 5, 'installed'), (4, 5, 'installed')"
);

$rows = SoftwareManagement::overviewTargetHosts(5);
$byName = [];
foreach ($rows as $row) {
    $byName[$row['name']] = $row['bucket'];
}
ksort($byName);
$t->check('lists every targeted host with its bucket', [
    'a-host' => 'installed', 'away' => 'installed', 'b-host' => 'failed', 'c-host' => 'not_reported'
] === $byName);
$t->check('rows are id, name and bucket only', ['id', 'name', 'bucket'] === array_keys($rows[0]));
$t->check(
    'the list is what the Hosts Targeted tile counts',
    count($rows) === SoftwareManagement::overviewSummary(
        SoftwareManagement::overviewTargets(5),
        []
    )['targeted']
);
$scoped = SoftwareManagement::overviewTargetHosts(5, '`hosts`.`hostID` <> 4');
$t->check('scope: a host outside the fragment is not listed', 3 === count($scoped) && !in_array('away', array_column($scoped, 'name'), true));
$t->check('scope: nothing in scope is an empty list', [] === SoftwareManagement::overviewTargetHosts(5, '1=0'));
$t->check('an invalid id is an empty list', [] === SoftwareManagement::overviewTargetHosts(0));
$t->check('an unknown id is an empty list', [] === SoftwareManagement::overviewTargetHosts(99));

// A temporary firmware host with a model whose bundle holds the entry (#3146).
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostHardwareModelID`, `hostMaintenanceOnly`) VALUES (6, 'fw-model', 9, 1), (7, 'model', 9, 0)");
$pdo->exec('INSERT INTO `hardwareModelBundleAssoc` (`hmbaModelID`, `hmbaBundleID`) VALUES (9, 3)');
$pdo->exec("INSERT INTO `bundleItems` (`biBundleID`, `biType`, `biItemID`) VALUES (3, 'software', 5)");
$names = array_column(SoftwareManagement::overviewTargetHosts(5), 'name');
$t->check('a temporary firmware host is not targeted, a regular host with its model is: ' . implode(',', $names),
    in_array('model', $names, true) && !in_array('fw-model', $names, true));
$t->check('and the badge does not count it', 5 === SoftwareManagement::overviewSoftware('')['software'][0]['hosts']);
$pdo->exec('DELETE FROM `hosts` WHERE `hostID` IN (6, 7)');

// The pane list stops at OVERVIEW_HOST_ROWS (200). The popup does not.
$hosts = [];
$assoc = [];
for ($i = 1; $i <= 201; $i++) {
    $hosts[] = sprintf("(%d, 'many%03d', 0)", 100 + $i, $i);
    $assoc[] = sprintf('(%d, 5)', 100 + $i);
}
$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES ' . implode(', ', $hosts));
$pdo->exec('INSERT INTO `softwareAssoc` (`swaHostID`, `swaSoftwareID`) VALUES ' . implode(', ', $assoc));
$t->check('201 more targeted hosts all come back', 4 + 201 === count(SoftwareManagement::overviewTargetHosts(5)));
$t->finish();
