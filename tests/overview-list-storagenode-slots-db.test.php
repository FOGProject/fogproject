<?php
/**
 * Storage Nodes -> Overview: the list behind the Active Now and Queued counts.
 *
 * StorageNodeManagement::overviewSlotRows() lists one row per slot the node
 * counts: a unicast task of a used type is the host and the task type, and a
 * multicast session is one row named by the session, whatever number of hosts
 * it serves. It mirrors StorageNode::_slotCount(), so the row count must equal
 * getUsedSlotCount() and getQueuedSlotCount(). Unicast rows carry the host
 * scope fragment.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/overview-list-storagenode-slots-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Pages\StorageNodeManagement;

require __DIR__ . '/lib/overview-list-db.php';

FogTestHarness::boot('overview-list-storagenode-slots');
$t = new FogChecks();
$pdo = overviewListDbOpen($t);

// FOG_USED_TASKS: deploy (1), multicast (8) and capture (2).
$pdo->exec("INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_USED_TASKS', '1,2,8')");
$pdo->exec("INSERT INTO `taskTypes` (`ttID`, `ttName`) VALUES (1, 'Deploy'), (2, 'Capture'), (8, 'Multicast')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmGroupID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmMaxClients`) VALUES '
    . "(1, 1, 'master', 1, 1, 10), (2, 1, 'member', 0, 1, 10)"
);
$pdo->exec(
    'INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES '
    . "(1, 'b-host', 0), (2, 'a-host', 0), (3, 'away', 0), (4, 'm1', 0), (5, 'm2', 0), (6, 'q-host', 0)"
);
// Active (state 3) on node 1: hosts 1 (deploy), 2 (capture), 3 (deploy,
// outside the scope below). A unicast deploy on node 2 is not node 1's.
// Queued (state 1) on node 1: host 6. Two hosts of one multicast session
// (state 3): both tasks are multicast tasks recorded on node 1, and the
// session is the group's, so the master counts ONE slot for it.
$pdo->exec(
    'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskNFSMemberID`, `taskNFSGroupID`) VALUES '
    . '(1, 1, 3, 1, 1, 1), (2, 2, 3, 2, 1, 1), (3, 3, 3, 1, 1, 1), (4, 6, 1, 1, 1, 1), '
    . '(5, 4, 3, 8, 1, 1), (6, 5, 3, 8, 1, 1), (7, 1, 3, 1, 2, 1)'
);
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msNFSGroupID`, `msState`) VALUES (1, 'Session A', 1, 3)");
$pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 5), (1, 6)');

$master = new StorageNode(1);
$member = new StorageNode(2);
$t->check('the fixture loads the node', 1 === (int)$master->get('id') && '1' === (string)$master->get('isMaster'));

$active = StorageNodeManagement::overviewSlotRows($master, 'active', null);
$names = array_column($active, 'name');
sort($names);
$t->check(
    'active: each unicast task is a host and its task type, a session is one row',
    ['Session A', 'a-host (Capture)', 'away (Deploy)', 'b-host (Deploy)'] === $names
);
$t->check(
    'active: the row count equals the Active Now number',
    count($active) === (int)$master->getUsedSlotCount() && 4 === count($active)
);
$queued = StorageNodeManagement::overviewSlotRows($master, 'queued', null);
$t->check(
    'queued: the row count equals the Queued number',
    count($queued) === (int)$master->getQueuedSlotCount() && ['q-host (Deploy)'] === array_column($queued, 'name')
);
$hrefs = [];
foreach ($active as $row) {
    $hrefs[$row['name']] = $row['href'];
}
$t->check(
    'a host row links to the host and a session row to nothing',
    'host' === $hrefs['b-host (Deploy)'] && '' === $hrefs['Session A']
);
$t->check(
    'a member node lists its own unicast task and no session of its group',
    ['b-host (Deploy)'] === array_column(StorageNodeManagement::overviewSlotRows($member, 'active', null), 'name')
);
$t->check(
    'a member node row count equals its Active Now number',
    (int)$member->getUsedSlotCount() === count(StorageNodeManagement::overviewSlotRows($member, 'active', null))
);

// A pinned session counts on the site node it is pinned to, not on the master.
$pdo->exec('UPDATE `multicastSessions` SET `msNodeID` = 2 WHERE `msID` = 1');
$t->check(
    'a pinned session counts on its node, and the rows agree with the numbers',
    count(StorageNodeManagement::overviewSlotRows(new StorageNode(1), 'active', null)) === (int)(new StorageNode(1))->getUsedSlotCount()
        && count(StorageNodeManagement::overviewSlotRows(new StorageNode(2), 'active', null)) === (int)(new StorageNode(2))->getUsedSlotCount()
        && in_array('Session A', array_column(StorageNodeManagement::overviewSlotRows(new StorageNode(2), 'active', null), 'name'), true)
);
$pdo->exec('UPDATE `multicastSessions` SET `msNodeID` = 0 WHERE `msID` = 1');

// The host scope: a host outside the fragment is not named or linked, but
// its slot still has a row, so the list counts what the tile counts.
$scoped = StorageNodeManagement::overviewSlotRows($master, 'active', '`hosts`.`hostID` <> 3');
$t->check(
    'scope: a host outside the fragment is not named',
    !in_array('away (Deploy)', array_column($scoped, 'name'), true)
);
$t->check(
    'scope: its slot stays as an unnamed, unlinked row, so the count matches the tile',
    (int)$master->getUsedSlotCount() === count($scoped)
    && in_array(['id' => 0, 'name' => 'A host outside your sites', 'href' => ''], $scoped, true)
);
$t->check(
    'scope: nothing in scope names no host but still counts every slot',
    (int)$master->getUsedSlotCount() === count(StorageNodeManagement::overviewSlotRows($master, 'active', '1=0'))
    && in_array('Session A', array_column(StorageNodeManagement::overviewSlotRows($master, 'active', '1=0'), 'name'), true)
);
$t->check('another state lists nothing', [] === StorageNodeManagement::overviewSlotRows($master, 'done', null));

// The popup lists every slot the tile counts, however many that is.
$tasks = [];
$hosts = [];
for ($i = 1; $i <= 201; $i++) {
    $hosts[] = sprintf("(%d, 'many%03d', 0)", 100 + $i, $i);
    $tasks[] = sprintf('(%d, %d, 3, 1, 1, 1)', 100 + $i, 100 + $i);
}
$pdo->exec('INSERT INTO `hosts` (`hostID`, `hostName`, `hostPending`) VALUES ' . implode(', ', $hosts));
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskNFSMemberID`, `taskNFSGroupID`) VALUES ' . implode(', ', $tasks));
$many = StorageNodeManagement::overviewSlotRows(new StorageNode(1), 'active', null);
$t->check(
    '201 more tasks all come back, and still equal the Active Now number',
    4 + 201 === count($many) && count($many) === (int)(new StorageNode(1))->getUsedSlotCount()
);
$t->finish();
