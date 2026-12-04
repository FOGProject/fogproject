<?php
/**
 * A multicast session takes ONE slot, on the master node of its storage
 * group.
 *
 * StorageNode::getUsedSlotCount() and getQueuedSlotCount() used to add one
 * slot per multicastsessionassociation row of the in-progress (or queued)
 * MULTICAST tasks of ALL nodes, on every node:
 *   - a multicast on node A took a slot on node B too, and TaskQueue admits a
 *     client from getUsedSlotCount() against the node's maxClients;
 *   - a session of N hosts added about 2N (the per-task count, plus one per
 *     association row with no DISTINCT).
 * A node filter on the task is not the answer: a queued multicast task made
 * for one host (Host path, API, scheduler, iPXE join) carries the group's
 * OPTIMAL node until check-in rewrites it to the master (TaskQueue), so it
 * would give a member node a session it will not serve and miss the master.
 *
 * The rule now: the per-task count leaves MULTICAST out, and a session counts
 * once (DISTINCT msID), on the enabled master node of the session's group,
 * when Multicast is a used task type (FOG_USED_TASKS; it is not by default).
 *
 * This runs the REAL methods against a fake connection that answers the COUNT
 * on tasks and the three SELECTs from in-memory rows, applying each
 * statement's own conditions, so a missing condition shows as a wrong count.
 * The fake COUNT is real, not a constant, so a double count shows.
 *
 * Usage: php tests/storagenode-slot-count-multicast-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storagenode-slot-count-multicast-node');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();

$progress = (int)TaskState::getProgressState();
$queuedStates = array_map('intval', (array)TaskState::getQueuedStates());
// 1 is Queued in the taskStates table; 0 is in the range but is no real state.
$queued = 1;
if (!in_array($queued, $queuedStates, true)) {
    fwrite(STDERR, "FAIL: state 1 is not a queued state.\n");
    exit(1);
}
$mc = (int)TaskType::MULTICAST;
$deploy = (int)TaskType::DEPLOY;

// Nodes: id => [group, isMaster]. Group 1: master A (5), member B (6).
// Group 2: master C (7).
$A = 5;
$B = 6;
$C = 7;
// taskID => [state, node, type]
$tasks = [
    // plain deploys: A has two running and one queued, B one running
    1 => [$progress, $A, $deploy],
    2 => [$progress, $A, $deploy],
    3 => [$progress, $B, $deploy],
    4 => [$queued, $A, $deploy],
    // session 10 (group 1): three QUEUED tasks carrying B, the optimal node
    100 => [$queued, $B, $mc],
    101 => [$queued, $B, $mc],
    102 => [$queued, $B, $mc],
    // session 11 (group 1): three RUNNING tasks carrying A, the master
    110 => [$progress, $A, $mc],
    111 => [$progress, $A, $mc],
    112 => [$progress, $A, $mc],
    // session 12 (group 2): one queued task carrying C
    120 => [$queued, $C, $mc],
];
// taskID => msID
$assoc = [100 => 10, 101 => 10, 102 => 10, 110 => 11, 111 => 11, 112 => 11,
    120 => 12];
// msID => storage group
$sessions = [10 => 1, 11 => 1, 12 => 2];

/**
 * The rows of $rows (key => list of column values) that satisfy the
 * statement's own conditions on the named columns.
 *
 * @param string $sql     the statement
 * @param array  $binds   its binds, by name; empty for inlined values
 * @param array  $rows    key => [column => value]
 *
 * @return array the matching keys
 */
$matching = function ($sql, array $binds, array $rows) {
    $keys = [];
    foreach ($rows as $key => $row) {
        $keep = true;
        foreach ($row as $col => $value) {
            if (1 === preg_match('/`' . $col . '` = (:\w+|\'[^\']*\')/', $sql, $m)) {
                $want = ':' === $m[1][0] ? $binds[substr($m[1], 1)] : trim($m[1], "'");
                $keep = $keep && (int)$want === (int)$value;
            } elseif (1 === preg_match('/`' . $col . '` IN \(([^)]*)\)/', $sql, $m)) {
                $in = [];
                foreach (explode(',', $m[1]) as $item) {
                    $item = trim($item);
                    $in[] = ':' === $item[0]
                        ? (int)$binds[substr($item, 1)]
                        : (int)trim($item, "'");
                }
                $keep = $keep && in_array((int)$value, $in, true);
            }
        }
        if ($keep) {
            $keys[] = $key;
        }
    }
    return $keys;
};
$taskRows = [];
foreach ($tasks as $id => $row) {
    $taskRows[$id] = [
        'taskStateID' => $row[0],
        'taskNFSMemberID' => $row[1],
        'taskTypeID' => $row[2]
    ];
}
$sessionRows = [];
foreach ($sessions as $id => $group) {
    $sessionRows[$id] = ['msID' => $id, 'msNFSGroupID' => $group];
}

// A real COUNT on tasks, from the statement's own conditions.
$db->pdo = new class ($matching, $taskRows) extends FogFakePdo {
    private $_matching;
    private $_rows;
    public function __construct($matching, $rows)
    {
        $this->_matching = $matching;
        $this->_rows = $rows;
    }
    public function prepare($sql)
    {
        if (1 === preg_match('/^\s*SELECT\s+COUNT.*FROM `tasks`/is', $sql)) {
            $this->log[] = $sql;
            $n = count(call_user_func($this->_matching, $sql, [], $this->_rows));
            return new FogFakeStatement([[0 => $n, 'cnt' => $n]]);
        }
        return parent::prepare($sql);
    }
};
$db->responder = function ($sql, $binds) use ($matching, $taskRows, $assoc, $sessionRows) {
    if (false !== strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
        $out = [];
        foreach ($matching($sql, $binds, $taskRows) as $id) {
            $out[] = ['taskID' => (string)$id];
        }
        return $out;
    }
    if (false !== strpos($sql, 'FROM `multicastSessionsAssoc`')) {
        // One row per association row, so a missing DISTINCT shows.
        $out = [];
        foreach ($binds as $value) {
            if (isset($assoc[(int)$value])) {
                $out[] = ['msID' => (string)$assoc[(int)$value]];
            }
        }
        return $out;
    }
    if (false !== strpos($sql, 'SELECT `msID` FROM `multicastSessions`')) {
        $out = [];
        foreach ($matching($sql, $binds, $sessionRows) as $id) {
            $out[] = ['msID' => (string)$id];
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
$withMc = [$deploy, $mc];

// Used: A runs two deploys and the running session 11; B runs one deploy and
// the master, not B, serves the session; C serves nothing running.
$t->check('A used: 2 deploys + session 11 once', 3 === $node($A, 1, true, $withMc)->getUsedSlotCount());
$t->check('B used: its deploy, no multicast', 1 === $node($B, 1, false, $withMc)->getUsedSlotCount());
$t->check('C used: none', 0 === $node($C, 2, true, $withMc)->getUsedSlotCount());
// Queued: session 10 has three queued tasks carrying B, but takes ONE slot
// on A, the master. C holds its own group's queued session 12.
$t->check('A queued: 1 deploy + session 10 once', 2 === $node($A, 1, true, $withMc)->getQueuedSlotCount());
$t->check('B queued: none, though session 10\'s tasks carry B', 0 === $node($B, 1, false, $withMc)->getQueuedSlotCount());
$t->check('C queued: session 12 only, not group 1\'s session', 1 === $node($C, 2, true, $withMc)->getQueuedSlotCount());

// Multicast not a used task type (the default 1,15,17): no multicast slot.
$t->check(
    'without Multicast in usedtasks A counts deploys only',
    2 === $node($A, 1, true, [$deploy])->getUsedSlotCount()
        && 1 === $node($A, 1, true, [$deploy])->getQueuedSlotCount()
);
// Only Multicast used: no task type is left for the per-task count, so the
// method skips that query, which would match nothing anyway.
$t->check(
    'only Multicast used: sessions only, no per-task count',
    1 === $node($A, 1, true, [$mc])->getUsedSlotCount()
        && 0 === $node($B, 1, false, [$mc])->getUsedSlotCount()
);
// A disabled master serves no session, so it takes no multicast slot.
$t->check(
    'a disabled master counts no session',
    2 === $node($A, 1, true, $withMc, false)->getUsedSlotCount()
        && 1 === $node($A, 1, true, $withMc, false)->getQueuedSlotCount()
);
// The per-task count leaves MULTICAST out of its type list.
$before = count($db->pdo->log);
$node($A, 1, true, $withMc)->getUsedSlotCount();
$countSql = '';
foreach (array_slice($db->pdo->log, $before) as $sql) {
    if (1 === preg_match('/^\s*SELECT\s+COUNT.*WHERE/is', $sql)) {
        $countSql = $sql;
    }
}
$t->check(
    'the per-task COUNT\'s type list has no multicast type',
    1 === preg_match("/`taskTypeID` IN \('" . $deploy . "'\)|`taskTypeID` = '" . $deploy . "'/", $countSql)
        && false === strpos($countSql, "'" . $mc . "'")
);

$t->finish();
