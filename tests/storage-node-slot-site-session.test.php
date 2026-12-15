<?php
/**
 * A multicast session pinned to a site node takes its slot on that node, not
 * on the master of its group (#2892 phase 1, slice S4).
 *
 * StorageNode::_slotCount() counted each running or queued session once, on
 * the enabled master of the session's group. A session sent by a site node
 * (multicastSessions.msNodeID) is that node's work: the master sends none of
 * it, so a slot taken on the master is wrong twice, once for the master (a
 * slot it does not use) and once for the site node (a slot it uses and does
 * not show). TaskQueue admits a client from the slot count against the
 * node's maxClients.
 *
 * The rule now: a session with a node counts on that node. A session with no
 * node counts on the master of its group, as before. Multicast is counted
 * only when it is one of the used task types (FOG_USED_TASKS).
 *
 * This runs the REAL methods against a fake connection that applies each
 * statement's own conditions to in-memory rows, as
 * tests/storagenode-slot-count-multicast-node.test.php does.
 *
 * World: group 1 has master A (5) and member B (6, the site node). Group 2
 * has master C (7).
 *   session 10, group 1, pinned to B, three running tasks
 *   session 11, group 1, no node, three running tasks
 *   session 12, group 1, pinned to B, queued tasks
 *   session 13, group 2, pinned to B (a node in another group), running
 *
 * Usage: php tests/storage-node-slot-site-session.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storage-node-slot-site-session');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$progress = (int)TaskState::getProgressState();
$queued = 1;
$mc = (int)TaskType::MULTICAST;
$deploy = (int)TaskType::DEPLOY;
$A = 5;
$B = 6;
$C = 7;

// taskID => [state, type]. No unicast deploys: only sessions are counted.
$tasks = [
    100 => [$progress, $mc], 101 => [$progress, $mc], 102 => [$progress, $mc],
    110 => [$progress, $mc], 111 => [$progress, $mc], 112 => [$progress, $mc],
    120 => [$queued, $mc], 121 => [$queued, $mc],
    130 => [$progress, $mc],
];
// taskID => msID
$assoc = [100 => 10, 101 => 10, 102 => 10, 110 => 11, 111 => 11, 112 => 11,
    120 => 12, 121 => 12, 130 => 13];
// msID => [group, pinned node or null]
$sessions = [10 => [1, $B], 11 => [1, null], 12 => [1, $B], 13 => [2, $B]];

/**
 * The task ids in $tasks that satisfy the statement's state and type lists.
 */
$taskIDs = function ($sql, array $binds) use ($tasks) {
    $states = [];
    $types = [];
    if (1 === preg_match('/`taskStateID` IN \(([^)]*)\)/', $sql, $m)) {
        foreach (explode(',', $m[1]) as $item) {
            $item = trim($item);
            $states[] = ':' === $item[0] ? (int)$binds[substr($item, 1)] : (int)trim($item, "'");
        }
    } elseif (1 === preg_match('/`taskStateID` = (:\w+|\'[^\']*\')/', $sql, $m)) {
        $states[] = ':' === $m[1][0] ? (int)$binds[substr($m[1], 1)] : (int)trim($m[1], "'");
    }
    if (1 === preg_match('/`taskTypeID` = (:\w+|\'[^\']*\')/', $sql, $m)) {
        $types[] = ':' === $m[1][0] ? (int)$binds[substr($m[1], 1)] : (int)trim($m[1], "'");
    }
    $out = [];
    foreach ($tasks as $id => $row) {
        if (in_array($row[0], $states, true) && in_array($row[1], $types, true)) {
            $out[] = $id;
        }
    }
    return $out;
};

$db->responder = function ($sql, $binds) use ($taskIDs, $assoc, $sessions) {
    if (false !== strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
        $out = [];
        foreach ($taskIDs($sql, $binds) as $id) {
            $out[] = ['taskID' => (string)$id];
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `multicastSessionsAssoc`')) {
        $out = [];
        foreach ($binds as $value) {
            if (isset($assoc[(int)$value])) {
                $out[] = ['msID' => (string)$assoc[(int)$value]];
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `multicastSessions`')) {
        $ids = [];
        foreach ($binds as $key => $value) {
            if (0 === strpos((string)$key, 'where_0_') || 0 === strpos((string)$key, ':where_0_')) {
                $ids[] = (int)$value;
            }
        }
        $group = null;
        if (1 === preg_match('/`msNFSGroupID` = (:\w+|\'[^\']*\')/', $sql, $m)) {
            $group = ':' === $m[1][0] ? (int)$binds[substr($m[1], 1)] : (int)trim($m[1], "'");
        }
        $both = false !== strpos($sql, '`msNodeID`');
        $out = [];
        foreach ($sessions as $id => $s) {
            if (!in_array($id, $ids, true) || (null !== $group && $group !== $s[0])) {
                continue;
            }
            $row = ['msID' => (string)$id];
            if ($both) {
                $row['msNodeID'] = null === $s[1] ? null : (string)$s[1];
            }
            $out[] = $row;
        }
        return $out;
    }
    return null;
};

$node = function ($id, $group, $isMaster, array $used, $enabled = true) {
    return (new StorageNode())
        ->set('id', $id)
        ->set('storagegroupID', $group)
        ->set('isMaster', $isMaster ? '1' : '0')
        ->set('isEnabled', $enabled ? '1' : '0')
        ->set('usedtasks', $used);
};
$mcOnly = [$mc];

// Running: sessions 10 and 13 are B's, session 11 (no node) is the master A's.
$t->check(
    'the master A used: session 11 (no node) only, not the pinned 10',
    1 === $node($A, 1, true, $mcOnly)->getUsedSlotCount()
);
$t->check(
    'the site node B used: sessions 10 and 13 (13 is in another group)',
    2 === $node($B, 1, false, $mcOnly)->getUsedSlotCount()
);
$t->check(
    'the master C of group 2 used: none, session 13 is pinned to B',
    0 === $node($C, 2, true, $mcOnly)->getUsedSlotCount()
);
// Queued: session 12 is pinned to B.
$t->check(
    'the master A queued: none, session 12 is pinned to B',
    0 === $node($A, 1, true, $mcOnly)->getQueuedSlotCount()
);
$t->check(
    'the site node B queued: session 12',
    1 === $node($B, 1, false, $mcOnly)->getQueuedSlotCount()
);
// A disabled site node counts nothing; Multicast not used counts nothing.
$t->check(
    'a disabled site node counts no session',
    0 === $node($B, 1, false, $mcOnly, false)->getUsedSlotCount()
);
// The per-task count of the deploy type is the same in both calls, so the
// difference is the sessions: two with Multicast used, none without.
$withDeploy = $node($B, 1, false, [$deploy])->getUsedSlotCount();
$t->check(
    'Multicast in usedtasks adds B\'s two sessions; without it none',
    $withDeploy + 2 === $node($B, 1, false, [$deploy, $mc])->getUsedSlotCount()
);

$t->finish();
