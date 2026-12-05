<?php
/**
 * A group multicast deploy offers a session of their own to the much slower
 * hosts (#2391 phase 2).
 *
 * THE RULE (HostImagingRate::suggestSplit()).
 *  - Each host's median rate comes from the unicast rows of its newest KEEP
 *    rows. A multicast row is the session's speed, so it never counts.
 *  - A host is slow when its median is below half of the fastest median, or
 *    when its current disk report is failing. passed, hot, unknown and no
 *    report never make a host slow. A host with no history is standard.
 *  - A suggestion needs a slow host and a standard host.
 *
 * THE DEPLOY (Group::createImagePackage(), $speedSplit).
 *  - 'ask' and a suggestion in any storage group: nothing is written, and
 *    MulticastSpeedSplitSuggested lists the hosts.
 *  - 'keep', the default: one session per storage group, as before. The
 *    REST route passes nothing, so it never asks. (The scheduler's group
 *    task passes 'auto': tests/multicast-auto-speed-split.test.php.)
 *  - 'apply': the hosts in $slowHostIDs get a second session, named
 *    "<name> - slow". An id outside the deploy refuses it. An id a later
 *    step drops is ignored.
 *  - The storage group question comes first.
 *  - A unicast deploy never reads the rates.
 *
 * Drives the real suggestSplit() and Group::createImagePackage() against the
 * fake database of tests/lib/two-group-fixture.php.
 *
 * Usage: php tests/multicast-speed-split.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Exception\MulticastSplitRequired;
use FOG\Items\Group;
use FOG\Items\HostImagingRate;

require __DIR__ . '/lib/fog-test-harness.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('multicast-speed-split');
$db = FogTestHarness::fakeDb();
require __DIR__ . '/lib/two-group-fixture.php';

$fails = [];
$checks = 0;
function check($what, $ok, &$fails, &$checks)
{
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
}

// Host 5, as the fixture builds hosts 1 to 4.
$host5 = fixtureRows('hosts')[0];
$host5['hostID'] = 5;
$host5['hostName'] = 'host5';
$GLOBALS['fixture']['hosts'][] = $host5;

const GB = 1000000000;

/**
 * Seeds the rate rows: hostID => list of [rate in GB, multicast?], newest
 * first.
 *
 * @param array $byHost The rows.
 *
 * @return void
 */
function seedRates(array $byHost)
{
    $GLOBALS['rates'] = [];
    $id = 1;
    foreach ($byHost as $hostID => $list) {
        $n = count($list);
        foreach ($list as $i => $r) {
            $GLOBALS['rates'][] = [
                'hirID' => $id++,
                'hirHostID' => $hostID,
                'hirRateBytes' => (int)round($r[0] * GB),
                'hirTaskTypeID' => 'type8' === ($r[1] ?? '') ? 8 : 1,
                'hirMulticastSessionID' => 'session' === ($r[1] ?? '') ? 40 : null,
                // Newest first: the first entry has the latest time.
                'hirRecordedAt' => sprintf('2026-11-%02d 10:00:00', 1 + $n - $i),
            ];
        }
    }
}

/**
 * Seeds the disk reports: list of [hostID, taskID, result, disk].
 *
 * @param array $rows The rows.
 *
 * @return void
 */
function seedHealth(array $rows)
{
    $GLOBALS['diskHealth'] = [];
    foreach ($rows as $r) {
        $GLOBALS['diskHealth'][] = ['hdhHostID' => $r[0], 'hdhTaskID' => $r[1],
            'hdhResult' => $r[2], 'hdhDisk' => $r[3] ?? '/dev/sda'];
    }
}

// ---- the rule: the example of the issue -----------------------------------
// A 6.0, B 5.5, C 2.4, D none, E 5.8 with a failing disk.
seedRates([
    1 => [[6.0], [6.2], [5.8]],
    2 => [[5.5], [5.4], [5.6], [5.5]],
    3 => [[2.4], [2.5], [2.3]],
    5 => [[5.8]],
]);
seedHealth([[5, 30, 'failing']]);
$s = HostImagingRate::suggestSplit([1, 2, 3, 4, 5]);
$h = $s['hosts'];
check('A: median 6.0', 6.0 * GB === $h[1]['median'], $fails, $checks);
check('B: an even count takes the mean of the two middle values (5.5)', 5.5 * GB === $h[2]['median'], $fails, $checks);
check('C: median 2.4', 2.4 * GB === $h[3]['median'], $fails, $checks);
check('D: no history, no median', null === $h[4]['median'], $fails, $checks);
check('E: failing', true === $h[5]['failing'] && false === $h[1]['failing'], $fails, $checks);
check('C and E are slow', $h[3]['slow'] && $h[5]['slow'], $fails, $checks);
check('A, B and D are standard', !$h[1]['slow'] && !$h[2]['slow'] && !$h[4]['slow'], $fails, $checks);
check('the example splits', true === $s['split'], $fails, $checks);
check('every host is answered', [1, 2, 3, 4, 5] === array_keys($h), $fails, $checks);

// ---- a multicast row never changes the median -----------------------------
seedRates([1 => [[6.0], [6.2], [5.8]], 3 => [[6.1]]]);
seedHealth([]);
$before = HostImagingRate::suggestSplit([1, 3])['hosts'][1]['median'];
seedRates([1 => [[0.5, 'session'], [6.0], [0.4, 'type8'], [6.2], [5.8], [0.3, 'session']], 3 => [[6.1]]]);
$after = HostImagingRate::suggestSplit([1, 3]);
check('multicast rows (session id or type 8) leave the median as it was', $before === $after['hosts'][1]['median'] && 6.0 * GB === $before, $fails, $checks);
check('and do not make the host slow', !$after['hosts'][1]['slow'] && !$after['split'], $fails, $checks);
seedRates([1 => [[0.5, 'session'], [0.4, 'type8']], 3 => [[6.1]]]);
$only = HostImagingRate::suggestSplit([1, 3]);
check('a host with multicast rows only has no median and is standard', null === $only['hosts'][1]['median'] && !$only['hosts'][1]['slow'] && !$only['split'], $fails, $checks);

// ---- only the newest KEEP rows count --------------------------------------
$rows = array_merge(array_fill(0, HostImagingRate::KEEP, [1.0]), array_fill(0, 30, [9.0]));
seedRates([1 => $rows, 3 => [[1.0]]]);
check('rows older than the newest ' . HostImagingRate::KEEP . ' are not read', 1.0 * GB === HostImagingRate::suggestSplit([1, 3])['hosts'][1]['median'], $fails, $checks);

// ---- disk health ----------------------------------------------------------
seedRates([1 => [[6.0]], 2 => [[6.0]], 3 => [[6.0]], 4 => [[6.0]]]);
seedHealth([[1, 10, 'unknown'], [2, 11, 'hot'], [3, 12, 'passed']]);
$s = HostImagingRate::suggestSplit([1, 2, 3, 4]);
check('unknown, hot, passed and no report never mark a host slow', !$s['split'] && 0 === count(array_filter(array_column($s['hosts'], 'slow'))), $fails, $checks);
check('and none of them is failing', 0 === count(array_filter(array_column($s['hosts'], 'failing'))), $fails, $checks);
// The latest report holds two disks: a passed second disk does not hide a
// failing first one.
seedHealth([[1, 20, 'failing', '/dev/sda'], [1, 20, 'passed', '/dev/sdb']]);
$s = HostImagingRate::suggestSplit([1, 2, 3, 4]);
check('a failing disk beside a passed one marks the host slow', $s['hosts'][1]['failing'] && $s['hosts'][1]['slow'] && $s['split'], $fails, $checks);
// An older report's failing disk is not the host's current state.
seedHealth([[1, 20, 'failing'], [1, 21, 'passed']]);
check('a failing result in an older report does not count', !HostImagingRate::suggestSplit([1, 2, 3, 4])['hosts'][1]['failing'], $fails, $checks);
seedHealth([]);
// Every host slow is no suggestion either.
seedHealth([[1, 1, 'failing'], [2, 2, 'failing']]);
check('no standard host: no suggestion', !HostImagingRate::suggestSplit([1, 2])['split'], $fails, $checks);
seedHealth([]);
check('no ids: no suggestion', ['hosts' => [], 'split' => false] === HostImagingRate::suggestSplit([]), $fails, $checks);

// ---- the deploy -------------------------------------------------------------
/**
 * Task $hosts as a group deploy of type $typeID.
 *
 * @param array       $hosts      The members.
 * @param string|null $speedSplit null passes nothing, as Route.php does.
 * @param array       $slow       The slow host ids.
 * @param bool        $split      The storage group confirmation.
 * @param int         $typeID     The task type.
 * @param array       $replace    Task ids to replace.
 *
 * @return array [return value, exception or null]
 */
function speedDeploy(array $hosts, $speedSplit, array $slow = [], $split = false, $typeID = 8, array $replace = [])
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $GLOBALS['mcSessions'] = [];
    $GLOBALS['rateReads'] = 0;
    $Group = (new Group())->set('name', 'lab')->set('hosts', $hosts);
    $left = [];
    $args = [twoGroupTaskType($typeID), 'Multi-Cast Task', false, false,
        false, true, 'tester', '', false, false, false, false, 0, 0, false, 0,
        0, $replace];
    try {
        if (null === $speedSplit) {
            $made = $Group->createImagePackage(...array_merge($args, [&$left, $split]));
        } else {
            $made = $Group->createImagePackage(...array_merge($args, [&$left, $split, $speedSplit, $slow]));
        }
        return [$made, null];
    } catch (\Exception $e) {
        return [null, $e];
    }
}

/**
 * How many rows the last deploy wrote to the session and task tables.
 */
function speedSessionWrites()
{
    return count(insertedRows('multicastSessions'))
        + count(insertedRows('multicastSessionsAssoc'))
        + count(insertedRows('tasks'));
}

/**
 * The sessions the last deploy made, name => sorted host ids.
 */
function speedSessionsMade($made)
{
    $out = [];
    foreach ($made['sessions'] ?? [] as $i => $s) {
        $name = (string)(insertedRows('multicastSessions')[$i]['msName'] ?? '');
        $ids = $s['hostIDs'];
        sort($ids);
        $out[preg_replace('/^Multi-Cast Task - lab \S+ \S+/', 'X', $name)] = $ids;
    }
    return $out;
}

$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [];
seedHealth([]);

// No gap: no question, one session.
seedRates([1 => [[6.0]], 2 => [[5.0]], 3 => [[4.0]], 4 => [[3.5]]]);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask');
check('no 2x gap: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('no 2x gap: one session with every host', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);
check('the ask read the rates', $GLOBALS['rateReads'] > 0, $fails, $checks);

// A gap and 'ask': nothing is written.
seedRates([1 => [[6.0]], 2 => [[5.5]], 3 => [[2.4]], 4 => [[5.0]]]);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask');
check('a gap and ask throws MulticastSpeedSplitSuggested', $e instanceof MulticastSpeedSplitSuggested, $fails, $checks);
check('nothing is written', 0 === speedSessionWrites() && [] === $GLOBALS['mcSessions'], $fails, $checks);
check('nothing is canceled', [] === $GLOBALS['updates'], $fails, $checks);
$buckets = $e instanceof MulticastSpeedSplitSuggested ? $e->getBuckets() : [];
$b0 = $buckets[0] ?? ['groupID' => 0, 'group' => '', 'hosts' => []];
check('one bucket, its group named', 1 === count($buckets) && 'Building 1' === $b0['group'] && 3 === $b0['groupID'], $fails, $checks);
$hosts = $b0['hosts'];
check('each host by id and name', [1, 2, 3, 4] === array_column($hosts, 'id') && ['host1', 'host2', 'host3', 'host4'] === array_column($hosts, 'name'), $fails, $checks);
check('the medians, failing and slow flags', 2.4 * GB === ($hosts[2]['median'] ?? 0) && [false, false, true, false] === array_column($hosts, 'slow') && [false, false, false, false] === array_column($hosts, 'failing'), $fails, $checks);
check('the message counts the slow hosts', $e && 0 === strpos($e->getMessage(), '1 host images much more slowly'), $fails, $checks);

// 'keep': one session holding every host.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'keep');
check('keep: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('keep: one session holding every host', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);
check('keep: four task rows', 4 === count(insertedRows('tasks')), $fails, $checks);
check('keep: the rates are not read', 0 === $GLOBALS['rateReads'], $fails, $checks);

// 'apply': two sessions, the slow one holds exactly the slow hosts.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3, 4]);
check('apply: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('apply: two sessions, " - slow" holds exactly hosts 3 and 4', ['X' => [1, 2], 'X - slow' => [3, 4]] === speedSessionsMade($made), $fails, $checks);
$sess = insertedRows('multicastSessions');
check('apply: the two sessions take different ports', 2 === count($sess) && $sess[0]['msBasePort'] !== $sess[1]['msBasePort'], $fails, $checks);
check('apply: the return marks the slow session', [false, true] === array_column($made['sessions'] ?? [], 'slow'), $fails, $checks);
check('apply: four task rows', 4 === count(insertedRows('tasks')), $fails, $checks);
check('apply: the rates are not read', 0 === $GLOBALS['rateReads'], $fails, $checks);
// The admin's answer is taken as it is, even against the suggestion.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [1]);
check('apply follows the admin, not the suggestion', ['X' => [2, 3, 4], 'X - slow' => [1]] === speedSessionsMade($made), $fails, $checks);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', []);
check('apply with no slow host makes one session', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [1, 2, 3, 4]);
check('apply with every host slow makes one session, not suffixed', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);

// Capacity counts both sessions before the first is saved.
setMaxSessions(1);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3]);
check('a full server refuses the two-session split (got: ' . ($e ? $e->getMessage() : '') . ')', $e && false !== strpos($e->getMessage(), 'only configured to run 1 multicast task'), $fails, $checks);
check('and leaves nothing behind', 0 === speedSessionWrites(), $fails, $checks);
setMaxSessions(0);

// An id outside the selection: refused, nothing created.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3, 5]);
check('a slow id outside the selection is refused', $e && 'A host marked slow is not one of the hosts to task' === $e->getMessage(), $fails, $checks);
check('and nothing is created', 0 === speedSessionWrites() && [] === $GLOBALS['updates'], $fails, $checks);
// An unknown answer is refused too.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'split');
check('a speedSplit value other than ask, keep or apply is refused', $e && 'Invalid choice for the slow hosts' === $e->getMessage() && 0 === speedSessionWrites(), $fails, $checks);

// A slow id the busy-host step dropped is ignored, as its host is.
$busy = function ($state) {
    return [array_merge(fixtureRows('taskTypes')[2], row('Task', ['taskID' => 90,
        'taskHostID' => 3, 'taskTypeID' => 8, 'taskStateID' => $state]))];
};
$GLOBALS['activeTasks'] = $busy(1);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3]);
check('a slow id of a busy host is ignored (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('the busy host is left out and one session holds the rest', ['X' => [1, 2, 4]] === speedSessionsMade($made), $fails, $checks);
// The replace step: the task to replace is running, so the cancel drops
// host 3 after the sessions were planned.
$GLOBALS['activeTasks'] = $busy(2);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3], false, 8, [90]);
check('a slow id the replace step dropped is ignored (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('one session, not suffixed, holds the rest', ['X' => [1, 2, 4]] === speedSessionsMade($made), $fails, $checks);
$GLOBALS['activeTasks'] = [];

// The storage group question comes first; the speed rule then runs within
// each group.
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
seedRates([1 => [[6.0]], 2 => [[2.4]], 3 => [[6.0]], 4 => [[5.8]]]);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask');
check('two storage groups and a gap: the storage group 409 first', $e instanceof MulticastSplitRequired, $fails, $checks);
check('the speed check did not run before it', 0 === $GLOBALS['rateReads'] && 0 === speedSessionWrites(), $fails, $checks);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask', [], true);
check('after the storage group confirm, the speed question', $e instanceof MulticastSpeedSplitSuggested, $fails, $checks);
$buckets = $e instanceof MulticastSpeedSplitSuggested ? $e->getBuckets() : [];
$b0 = $buckets[0] ?? ['groupID' => 0, 'group' => '', 'hosts' => []];
check('only the group with a gap is listed', 1 === count($buckets) && 4 === $b0['groupID'] && [1, 2] === array_column($b0['hosts'], 'id'), $fails, $checks);
check('and the question writes nothing', 0 === speedSessionWrites(), $fails, $checks);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [2], true);
check('apply across groups: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('apply across groups: three sessions, the slow one after the group suffix', ['X - Building 1' => [3, 4], 'X - Building 2' => [1], 'X - Building 2 - slow' => [2]] === speedSessionsMade($made), $fails, $checks);
$GLOBALS['hookMap'] = [];

// The default never asks, gap or not.
seedRates([1 => [[6.0]], 2 => [[5.5]], 3 => [[2.4]], 4 => [[5.0]]]);
seedHealth([[4, 1, 'failing']]);
list($made, $e) = speedDeploy([1, 2, 3, 4], null);
check('no $speedSplit (Route.php): no throw (got: ' . ($e ? get_class($e) . ' ' . $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('no $speedSplit: one session', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);
check('no $speedSplit: the rates are not read', 0 === $GLOBALS['rateReads'], $fails, $checks);

// A unicast group deploy never runs the rule.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask', [], false, 1);
check('a unicast deploy with a gap and ask throws nothing (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('its tasks are created', 4 === count(insertedRows('tasks')) && 0 === count(insertedRows('multicastSessions')), $fails, $checks);
check('and the rates are never read', 0 === $GLOBALS['rateReads'], $fails, $checks);
seedHealth([]);

$GLOBALS['reported'] = true;
if (count($fails)) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " of $checks checks failed\n";
    exit(1);
}
echo "PASS: $checks checks\n";
exit(0);
