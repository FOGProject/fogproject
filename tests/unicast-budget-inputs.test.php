<?php
/**
 * The inputs of the unicast bandwidth admission (#2506), on the real classes.
 *
 * tests/unicast-budget-admission.test.php stubs these to drive
 * TaskQueue::checkIn(). That file aliases StorageNode, so one PHP process
 * cannot also load the real one: these checks live here.
 *
 *  1. StorageNode::runningDeployHostIDs(): one host id per in-progress task on
 *     the node with a deploy type. MULTICAST is left out: a session counts by
 *     its own rate.
 *  2. HostImagingRate::unicastRatesMbps(): the host's raw unicast median in
 *     Mbit/s. A disk-bound host is not scaled by DISK_BOUND_EFFICIENCY (that
 *     is a multicast session rate). A host with no history is absent.
 *  3. Task::getInFrontOfHostTasks(): one entry per task in line in front,
 *     with its host and whether it is a unicast deploy. A capture and a
 *     multicast task are in the list, with deploy false.
 *  4. getInFrontOfHostCount() is count() of that list, so the two cannot
 *     drift, and the list still expires a stale check-in.
 *
 * Each new method is guarded with method_exists(), so a tree without it
 * prints FAIL lines instead of stopping on a fatal error.
 *
 * Usage: php tests/unicast-budget-inputs.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Items\HostImagingRate;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('unicast-budget-inputs');
$db = FogTestHarness::fakeDb();
error_reporting(E_ERROR | E_PARSE);
$t = new FogChecks();

FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    [
        'FOG_USED_TASKS' => ['value' => '1,2,8,15,17', 'ts' => time()],
        'FOG_CHECKIN_TIMEOUT' => ['value' => '600', 'ts' => time()],
        'FOG_LOG_INFO' => ['value' => '0', 'ts' => time()],
        'FOG_LOG_DEBUG' => ['value' => '0', 'ts' => time()],
    ]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);

/**
 * Whether the class has the method. A function, so a tree without the
 * method prints a FAIL line, and PHPStan does not fold the answer to true
 * from the class it reads.
 *
 * @param string $class  the class
 * @param string $method the method
 *
 * @return bool
 */
function budgetHasMethod(string $class, string $method): bool
{
    return method_exists($class, $method);
}

$progress = (int)TaskState::getProgressState();
$mc = (int)TaskType::MULTICAST;

// --- 1. StorageNode::runningDeployHostIDs() ---------------------------------

// The statement and its binds, and three host rows back.
$GLOBALS['runningSql'] = '';
$GLOBALS['runningBinds'] = [];
$db->responder = function ($sql, $binds) {
    if (false === strpos($sql, 'SELECT `taskHostID` FROM `tasks`')) {
        return null;
    }
    $GLOBALS['runningSql'] = $sql;
    $GLOBALS['runningBinds'] = $binds;
    return [['taskHostID' => '31'], ['taskHostID' => '32'], ['taskHostID' => '31']];
};
if (!budgetHasMethod(StorageNode::class, 'runningDeployHostIDs')) {
    $t->check('runningDeployHostIDs(): the method exists', false);
} else {
    $got = (new StorageNode())->set('id', 5)->runningDeployHostIDs();
    $t->check(
        'runningDeployHostIDs(): one int host id per task row, no dedupe',
        [31, 32, 31] === $got
    );
    // The value each condition binds, by its column.
    $bound = function ($column) {
        $sql = $GLOBALS['runningSql'];
        $binds = $GLOBALS['runningBinds'];
        if (1 === preg_match('/`' . $column . '` = :(\w+)/', $sql, $m)) {
            return [(int)$binds[$m[1]]];
        }
        if (1 === preg_match('/`' . $column . '` IN \(([^)]*)\)/', $sql, $m)) {
            $out = [];
            foreach (explode(',', $m[1]) as $name) {
                $out[] = (int)$binds[ltrim(trim($name), ':')];
            }
            sort($out);
            return $out;
        }
        return null;
    };
    $t->check(
        'runningDeployHostIDs(): asks for the in-progress state',
        [$progress] === $bound('taskStateID')
    );
    $t->check('runningDeployHostIDs(): asks for this node', [5] === $bound('taskNFSMemberID'));
    // The deploy types isDeploy(true) gives, less MULTICAST.
    $want = [];
    foreach ((array)(new TaskType())->isDeploy(true) as $typeID) {
        if ((int)$typeID !== $mc) {
            $want[] = (int)$typeID;
        }
    }
    sort($want);
    $t->check(
        'runningDeployHostIDs(): asks for the deploy types without MULTICAST (got '
            . json_encode($bound('taskTypeID')) . ')',
        $want === $bound('taskTypeID') && !in_array($mc, (array)$bound('taskTypeID'), true)
    );
}
$db->responder = null;

// --- 2. HostImagingRate::unicastRatesMbps() ---------------------------------

// host => [unicast rates in bytes/min, link Mb/s]. 1 is link-bound on a 1000
// link (6 GB/min = 800 Mbit/s >= 0.7 * 1000); 2 is disk-bound on a 10000 link
// (800 Mbit/s < 7000); 3 has no row.
$rateRows = [
    1 => [[6e9, 6e9, 6e9], 1000],
    2 => [[6e9], 10000],
];
$db->responder = function ($sql, $params) use (&$rateRows) {
    if (false === strpos($sql, '`hostImagingRates`')) {
        return null;
    }
    preg_match('/IN \(([0-9,]+)\)/', $sql, $m);
    $want = array_map('intval', explode(',', $m[1] ?? ''));
    $rows = [];
    $id = 1;
    foreach ($rateRows as $host => $spec) {
        if (!in_array($host, $want, true)) {
            continue;
        }
        foreach ($spec[0] as $rate) {
            $rows[] = [
                'hirHostID' => $host, 'hirTaskID' => $id, 'hirRateBytes' => $rate,
                'hirLinkMbps' => $spec[1], 'hirTaskTypeID' => 1,
                'hirMulticastSessionID' => null, 'hirRecordedAt' => '2026-12-01 00:00:0' . $id++,
            ];
        }
    }
    return $rows;
};
$raw = 6e9 * 8 / 60 / 1e6;
$near = function ($a, $b) {
    return abs($a - $b) < 1e-6;
};
if (!budgetHasMethod(HostImagingRate::class, 'unicastRatesMbps')) {
    $t->check('unicastRatesMbps(): the method exists', false);
} else {
    $got = HostImagingRate::unicastRatesMbps([1, 2, 3]);
    $t->check(
        "unicastRatesMbps(): a link-bound host gives its raw median in Mbit/s (got "
            . json_encode($got) . ", want $raw)",
        isset($got[1]) && $near($got[1], $raw)
    );
    $t->check(
        'unicastRatesMbps(): a disk-bound host gives its raw median, not the '
            . 'DISK_BOUND_EFFICIENCY rate (got ' . json_encode($got[2] ?? null) . ')',
        isset($got[2]) && $near($got[2], $raw)
    );
    $t->check('unicastRatesMbps(): a host with no history is absent', !array_key_exists(3, $got));
    $t->check(
        'unicastRatesMbps(): host id 0, and no host, give an empty list',
        [] === HostImagingRate::unicastRatesMbps([0]) && [] === HostImagingRate::unicastRatesMbps([])
    );
}
$db->responder = null;

// --- 3. Task::getInFrontOfHostTasks() ---------------------------------------

// Three tasks checked in on node 5 in group 4, all in line before task 50:
// a deploy (41), a capture (42) and a multicast task (43). Task 50 is in the
// rows too, and is left out. A fresh check-in, so the expiry keeps them.
$fresh = FOGBase::niceDate()->format('Y-m-d H:i:s');
$taskRows = [
    41 => [141, TaskType::DEPLOY],
    42 => [142, TaskType::CAPTURE],
    43 => [143, $mc],
    50 => [150, TaskType::DEPLOY],
];
$db->pdo->rowFactory = function ($columns, $n) use ($taskRows, $fresh) {
    if (!in_array('taskTypeID', $columns, true)) {
        return FogFakePdo::defaultRow($columns, $n);
    }
    $ids = array_keys($taskRows);
    if (!isset($ids[$n - 1])) {
        return null;
    }
    $id = $ids[$n - 1];
    $row = FogFakePdo::defaultRow($columns, $n);
    $row['taskID'] = $id;
    $row['taskHostID'] = $taskRows[$id][0];
    $row['taskTypeID'] = $taskRows[$id][1];
    $row['taskStateID'] = 2;
    $row['taskCheckIn'] = $fresh;
    $row['taskScheduledStartTime'] = 50 === $id
        ? '2026-12-01 08:00:00'
        : '2026-12-01 07:00:00';
    $row['taskNFSGroupID'] = 4;
    $row['taskNFSMemberID'] = 5;
    return $row;
};
$db->pdo->rowCount = count($taskRows);
$mine = (new Task())
    ->set('id', 50)
    ->set('storagenodeID', 5)
    ->set('storagegroupID', 4)
    ->set('scheduledStartTime', '2026-12-01 08:00:00');
if (!budgetHasMethod(Task::class, 'getInFrontOfHostTasks')) {
    $t->check('getInFrontOfHostTasks(): the method exists', false);
} else {
    $got = $mine->getInFrontOfHostTasks();
    $byHost = [];
    foreach ($got as $entry) {
        $byHost[(int)$entry['hostID']] = $entry['deploy'];
    }
    ksort($byHost);
    $t->check(
        'getInFrontOfHostTasks(): a deploy, a capture and a multicast task in front '
            . 'give deploy true, false and false (got ' . json_encode($got) . ')',
        [141 => true, 142 => false, 143 => false] === $byHost && 3 === count($got)
    );
    $t->check(
        'getInFrontOfHostCount(): counts the same three',
        3 === $mine->getInFrontOfHostCount()
    );
}
$db->pdo->rowFactory = null;
$db->pdo->rowCount = 3;

// --- 4. The count is the list's count, and the list still expires ----------

$src = (string)FogTestHarness::liftMethod(
    dirname(__DIR__) . '/packages/web/src/Items/Task.php',
    'getInFrontOfHostCount'
);
$t->check(
    'getInFrontOfHostCount() returns count() of getInFrontOfHostTasks()',
    1 === preg_match('/return\s+count\(\s*\$this->getInFrontOfHostTasks\(\)\s*\);/', $src)
);
$list = budgetHasMethod(Task::class, 'getInFrontOfHostTasks')
    ? (string)FogTestHarness::liftMethod(
        dirname(__DIR__) . '/packages/web/src/Items/Task.php',
        'getInFrontOfHostTasks'
    )
    : '';
$t->check(
    'getInFrontOfHostTasks() still expires a stale check-in',
    false !== strpos($list, '->expireTaskCheckin()')
);

// The rename: the multicast loop calls the public runningDemands(), and no
// _runningDemands() is left.
$mm = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php'
);
$t->check(
    'MulticastManager: runningDemands() is public and the loop calls it',
    1 === preg_match('/public static function runningDemands\(/', $mm)
        && false !== strpos($mm, 'self::runningDemands(')
        && false === strpos($mm, '_runningDemands')
);

$t->finish();
