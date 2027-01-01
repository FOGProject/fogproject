<?php
/**
 * A group multicast deploy offers a session of their own to the much slower
 * hosts (#2391 phase 2).
 *
 * THE RULE (HostImagingRate::suggestSplit(), #2469).
 *  - Each host's median rate comes from the unicast rows of its newest KEEP
 *    rows. A multicast row is the session's speed, so it never counts.
 *  - Its link is the newest non-null hirLinkMbps in those rows. Below 0.7 of
 *    a known link, the host is disk-bound and its multicast rate is median *
 *    0.42; otherwise median * 0.88.
 *  - predictSeconds() = 60 + image bytes / (lowest multicast rate / 60).
 *  - A host whose current disk report is failing is slow. passed, hot,
 *    unknown and no report never make a host slow. A host with no history
 *    is standard. Neither takes part in the cut.
 *  - The cut of the other hosts, fastest first, with the lowest average
 *    finish that is at least 20% below one session's time makes its slow
 *    part slow.
 *  - A suggestion needs a slow host and a standard host. It carries the
 *    predicted one, average and last times.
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
 *  - Every session it creates stores predictSeconds() of its own hosts in
 *    msPredictedSecs (#2469), split or not. A unicast deploy reads no rate.
 *
 * Drives the real suggestSplit(), predictSeconds() and
 * Group::createImagePackage() against the fake database of
 * tests/lib/two-group-fixture.php.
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
const GIB = 1073741824;

/**
 * Seeds the rate rows: hostID => list of [rate in GB, multicast?, link in
 * Mb/s or null], newest first.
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
                'hirLinkMbps' => $r[2] ?? null,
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
// A 6.0, B 5.5, C 2.4, D none, E 5.8 with a failing disk. A 20 GiB image
// (#2469): on the 1 GiB default the 60 s session start outweighs the gap,
// and no cut saves 20%.
seedRates([
    1 => [[6.0], [6.2], [5.8]],
    2 => [[5.5], [5.4], [5.6], [5.5]],
    3 => [[2.4], [2.5], [2.3]],
    5 => [[5.8]],
]);
seedHealth([[5, 30, 'failing']]);
$s = HostImagingRate::suggestSplit([1, 2, 3, 4, 5], 20 * GIB);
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
check('no ids: no suggestion', ['hosts' => [], 'split' => false, 'predicted' => null] === HostImagingRate::suggestSplit([]), $fails, $checks);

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
// 20 GiB in two partitions: the deploy sums the size column (#2469).
setImageSize('10737418240:10737418240');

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
// #4673: a user who may not see the storage group gets its number only.
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
    $arguments['allowed'] = 'storagegroup' !== $arguments['node'];
});
$hidden = speedDeploy([1, 2, 3, 4], 'ask')[1];
unset($hooks->data['OBJECT_SCOPE_CHECK']);
check('a hidden storage group has no name', $hidden instanceof MulticastSpeedSplitSuggested && ['Storage group 3'] === array_column($hidden->getBuckets(), 'group'), $fails, $checks);
$hosts = $b0['hosts'];
check('each host by id and name', [1, 2, 3, 4] === array_column($hosts, 'id') && ['host1', 'host2', 'host3', 'host4'] === array_column($hosts, 'name'), $fails, $checks);
check('the medians, failing and slow flags', 2.4 * GB === ($hosts[2]['median'] ?? 0) && [false, false, true, false] === array_column($hosts, 'slow') && [false, false, false, false] === array_column($hosts, 'failing'), $fails, $checks);
check('the message counts the slow hosts', $e && 0 === strpos($e->getMessage(), '1 host images much more slowly'), $fails, $checks);

// 'keep': one session holding every host.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'keep');
check('keep: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('keep: one session holding every host', ['X' => [1, 2, 3, 4]] === speedSessionsMade($made), $fails, $checks);
check('keep: four task rows', 4 === count(insertedRows('tasks')), $fails, $checks);
// The rule does not run: the one read is the session's prediction (#2469).
check('keep: the rates are read only for the one session\'s prediction', 1 === $GLOBALS['rateReads'], $fails, $checks);

// 'apply': two sessions, the slow one holds exactly the slow hosts.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'apply', [3, 4]);
check('apply: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('apply: two sessions, " - slow" holds exactly hosts 3 and 4', ['X' => [1, 2], 'X - slow' => [3, 4]] === speedSessionsMade($made), $fails, $checks);
$sess = insertedRows('multicastSessions');
check('apply: the two sessions take different ports', 2 === count($sess) && $sess[0]['msBasePort'] !== $sess[1]['msBasePort'], $fails, $checks);
check('apply: the return marks the slow session', [false, true] === array_column($made['sessions'] ?? [], 'slow'), $fails, $checks);
check('apply: four task rows', 4 === count(insertedRows('tasks')), $fails, $checks);
check('apply: the rates are read only for the two sessions\' predictions', 2 === $GLOBALS['rateReads'], $fails, $checks);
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
check('no $speedSplit: the rates are read only for the one session\'s prediction', 1 === $GLOBALS['rateReads'], $fails, $checks);

// A unicast group deploy never runs the rule.
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask', [], false, 1);
check('a unicast deploy with a gap and ask throws nothing (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('its tasks are created', 4 === count(insertedRows('tasks')) && 0 === count(insertedRows('multicastSessions')), $fails, $checks);
check('and the rates are never read', 0 === $GLOBALS['rateReads'], $fails, $checks);
seedHealth([]);

// ==== the predicted-time rule (#2469) ======================================
/**
 * Whether $a is within $tol of $b.
 */
function near($a, $b, $tol = 1.0)
{
    return null !== $a && abs((float)$a - (float)$b) <= $tol;
}

// ---- the worked example ------------------------------------------------------
// A and B 6.0 GB/min, link-bound. C 2.4 GB/min on a 1000 Mb/s link: 320
// Mb/s, below 700, so disk-bound. A 20 GiB image.
seedRates([1 => [[6.0, '', 1000]], 2 => [[6.0, '', 1000]], 3 => [[2.4, '', 1000]]]);
$s = HostImagingRate::suggestSplit([1, 2, 3], 20 * GIB);
$h = $s['hosts'];
check('worked example: C is slow, A and B standard, split', $h[3]['slow'] && !$h[1]['slow'] && !$h[2]['slow'] && true === $s['split'], $fails, $checks);
check('worked example: C is disk-bound, A and B link-bound', true === $h[3]['diskBound'] && false === $h[1]['diskBound'] && false === $h[2]['diskBound'], $fails, $checks);
check('worked example: multicast rates 5.28 and 1.008 GB/min', near($h[1]['rate'], 5.28 * GB, 1) && near($h[3]['rate'], 1.008 * GB, 1), $fails, $checks);
$p = $s['predicted'] ?? [];
check('worked example: predicted one 1338, average 649, last 1338 (got ' . json_encode($p) . ')', near($p['one'] ?? null, 1338) && near($p['average'] ?? null, 649) && near($p['last'] ?? null, 1338), $fails, $checks);
check('worked example: predictSeconds() of all 1338 s, of A and B 304 s', near(HostImagingRate::predictSeconds([1, 2, 3], 20 * GIB), 1338) && near(HostImagingRate::predictSeconds([1, 2], 20 * GIB), 304), $fails, $checks);

// ---- old rule splits, new rule does not --------------------------------------
// 6.0 and 2.9, link-bound, 1 GiB. The 2x rule split them: 2.9 < 3.0.
seedRates([1 => [[6.0]], 2 => [[2.9]]]);
$s = HostImagingRate::suggestSplit([1, 2], GIB);
check('old splits, new does not: T1 85 s, Tf 72 s', near(HostImagingRate::predictSeconds([1, 2], GIB), 85.2) && near(HostImagingRate::predictSeconds([1], GIB), 72.2), $fails, $checks);
check('old splits, new does not: a 7.7% saving is no split', false === $s['split'] && !$s['hosts'][2]['slow'] && null === $s['predicted'], $fails, $checks);

// ---- new rule splits, old rule does not --------------------------------------
// 6.0 link-bound, 4.0 disk-bound on a 1000 Mb/s link (533 Mb/s), 20 GiB.
// The 2x rule did not split them: 4.0 > 3.0.
seedRates([1 => [[6.0]], 2 => [[4.0, '', 1000]]]);
$s = HostImagingRate::suggestSplit([1, 2], 20 * GIB);
check('new splits, old does not: T1 827 s, Tf 304 s', near(HostImagingRate::predictSeconds([1, 2], 20 * GIB), 827.0) && near(HostImagingRate::predictSeconds([1], 20 * GIB), 304.0), $fails, $checks);
check('new splits, old does not: a 31.6% saving splits, the 4.0 host slow', true === $s['split'] && $s['hosts'][2]['slow'] && !$s['hosts'][1]['slow'], $fails, $checks);

// ---- disk-bound against link-bound; the link ---------------------------------
// The same 3.0 GB/min median (400 Mb/s): on a 1000 link disk-bound, on a 100
// link link-bound, with no link link-bound.
seedRates([1 => [[3.0, '', 1000]], 2 => [[3.0, '', 100]], 3 => [[3.0]]]);
$h = HostImagingRate::suggestSplit([1, 2, 3])['hosts'];
check('disk-bound and link-bound at one median: rates in the ratio 0.42 : 0.88', $h[1]['diskBound'] && !$h[2]['diskBound'] && abs($h[1]['rate'] / $h[2]['rate'] - 0.42 / 0.88) < 1e-9, $fails, $checks);
check('an unknown link is link-bound', false === $h[3]['diskBound'] && near($h[3]['rate'], 3.0 * GB * 0.88, 1), $fails, $checks);
// The newest non-null link counts: a newer row with no link does not hide it.
seedRates([1 => [[3.0, '', null], [3.0, '', 1000], [3.0, '', 100]]]);
check('the newest non-null link counts', true === HostImagingRate::suggestSplit([1])['hosts'][1]['diskBound'], $fails, $checks);
// A link only in rows past the newest KEEP is not read.
seedRates([1 => array_merge(array_fill(0, HostImagingRate::KEEP, [3.0]), [[3.0, '', 1000]])]);
check('a link older than the newest ' . HostImagingRate::KEEP . ' rows is not read', false === HostImagingRate::suggestSplit([1])['hosts'][1]['diskBound'], $fails, $checks);
// A multicast row's link is the host's own: it counts.
seedRates([1 => [[0.5, 'session', 1000], [3.0]]]);
check('a multicast row\'s link counts, its rate does not', true === HostImagingRate::suggestSplit([1])['hosts'][1]['diskBound'] && 3.0 * GB === HostImagingRate::suggestSplit([1])['hosts'][1]['median'], $fails, $checks);

// ---- predictSeconds() ----------------------------------------------------------
seedRates([1 => [[6.0]]]);
check('predictSeconds(): no host with history is null', null === HostImagingRate::predictSeconds([4], GIB) && null === HostImagingRate::predictSeconds([], GIB), $fails, $checks);
check('predictSeconds(): a size of 0 uses 1 GiB', HostImagingRate::predictSeconds([1], 0) === HostImagingRate::predictSeconds([1], GIB) && HostImagingRate::predictSeconds([1], -5) === HostImagingRate::predictSeconds([1], GIB), $fails, $checks);
check('predictSeconds(): 60 + S / (rate / 60), rounded', (int)round(60 + GIB / (6.0 * GB * 0.88 / 60)) === HostImagingRate::predictSeconds([1], GIB), $fails, $checks);

// A median of 0 predicts nothing (the time divides by the rate): the host
// counts as no history, standard, with no median. #2464 marked it slow.
seedRates([1 => [[6.0]], 2 => [[0.0]]]);
$s = HostImagingRate::suggestSplit([1, 2], 20 * GIB);
check('a median of 0 is no history: standard, no median, no rate', false === $s['split'] && null === $s['hosts'][2]['median'] && null === $s['hosts'][2]['rate'] && null === HostImagingRate::predictSeconds([2], GIB), $fails, $checks);

// ---- the last-host cap -------------------------------------------------------
$cap = new \ReflectionMethod(HostImagingRate::class, '_lastHostOk');
$cap->setAccessible(true);
check('_lastHostOk(): true at 1.5 x T1', true === $cap->invoke(null, 1500.0, 1000.0), $fails, $checks);
check('_lastHostOk(): false just above it', false === $cap->invoke(null, 1500.001, 1000.0), $fails, $checks);

// ---- a failing host ------------------------------------------------------------
// 6.0, 5.9 and 5.8: no cut saves 20%. Host 3 has a failing disk.
seedRates([1 => [[6.0]], 2 => [[5.9]], 3 => [[5.8]]]);
seedHealth([[3, 1, 'failing']]);
$s = HostImagingRate::suggestSplit([1, 2, 3], 20 * GIB);
$p = $s['predicted'] ?? [];
$tStd = HostImagingRate::predictSeconds([1, 2], 20 * GIB);
$tSlow = HostImagingRate::predictSeconds([3], 20 * GIB);
check('a failing host is slow when no cut qualifies, and split', $s['split'] && $s['hosts'][3]['slow'] && !$s['hosts'][1]['slow'] && !$s['hosts'][2]['slow'], $fails, $checks);
check('and predicted is set from the final sets, the failing host included (got ' . json_encode($p) . ')', HostImagingRate::predictSeconds([1, 2, 3], 20 * GIB) === ($p['one'] ?? null) && (int)round((2 * $tStd + $tSlow) / 3) === ($p['average'] ?? null) && max($tStd, $tSlow) === ($p['last'] ?? null), $fails, $checks);
// A failing host with no history: the slow session has no time, and is left
// out of average and last.
seedRates([1 => [[6.0]], 2 => [[5.9]]]);
seedHealth([[4, 1, 'failing']]);
$s = HostImagingRate::suggestSplit([1, 2, 4], 20 * GIB);
$p = $s['predicted'] ?? [];
check('a failing host with no history: average and last are the standard session\'s', $s['split'] && $s['hosts'][4]['slow'] && $tStd === ($p['one'] ?? null) && $tStd === ($p['average'] ?? null) && $tStd === ($p['last'] ?? null), $fails, $checks);
// No host with history at all: predicted is null.
seedRates([]);
seedHealth([[4, 1, 'failing']]);
$s = HostImagingRate::suggestSplit([1, 4], 20 * GIB);
check('a split with no host history has no predicted', $s['split'] && null === $s['predicted'], $fails, $checks);
seedHealth([]);

// ---- a host with no history ----------------------------------------------------
seedRates([1 => [[6.0, '', 1000]], 2 => [[6.0, '', 1000]], 3 => [[2.4, '', 1000]]]);
$without = HostImagingRate::suggestSplit([1, 2, 3], 20 * GIB);
$with = HostImagingRate::suggestSplit([1, 2, 3, 4], 20 * GIB);
check('a host with no history is standard', !$with['hosts'][4]['slow'] && null === $with['hosts'][4]['rate'], $fails, $checks);
check('and changes neither the slow set nor T1 or Ts', $with['hosts'][3]['slow'] && !$with['hosts'][1]['slow'] && $without['predicted']['one'] === $with['predicted']['one'] && $without['predicted']['last'] === $with['predicted']['last'], $fails, $checks);
check('nor Tf: predictSeconds() leaves it out', HostImagingRate::predictSeconds([1, 2], 20 * GIB) === HostImagingRate::predictSeconds([1, 2, 4], 20 * GIB) && HostImagingRate::predictSeconds([1, 2, 3], 20 * GIB) === HostImagingRate::predictSeconds([1, 2, 3, 4], 20 * GIB), $fails, $checks);
check('it counts in average with its own session\'s time', (int)round((3 * HostImagingRate::predictSeconds([1, 2], 20 * GIB) + HostImagingRate::predictSeconds([3], 20 * GIB)) / 4) === $with['predicted']['average'], $fails, $checks);

// ---- every session stores its predicted time --------------------------------
/**
 * Whether each session the last deploy made stored predictSeconds() of its
 * own hosts, at the fixture's 20 GiB.
 */
function predictedStored($made)
{
    $rows = insertedRows('multicastSessions');
    if (!$made || count($rows) !== count($made['sessions']) || !$rows) {
        return false;
    }
    foreach ($made['sessions'] as $i => $session) {
        $want = HostImagingRate::predictSeconds($session['hostIDs'], 20 * GIB);
        $got = $rows[$i]['msPredictedSecs'] ?? null;
        if ($want !== (null === $got ? null : (int)$got)) {
            return false;
        }
    }
    return true;
}
seedRates([1 => [[6.0]], 2 => [[5.5]], 3 => [[2.4]]]);
foreach (['ask (no split)' => ['ask', [], [1, 2]], 'keep' => ['keep', [], [1, 2, 3]],
    'apply' => ['apply', [3], [1, 2, 3]], 'the default' => [null, [], [1, 2, 3]]] as $path => $c) {
    list($made, $e) = speedDeploy($c[2], $c[0], $c[1]);
    check($path . ': every session stores predictSeconds() of its own hosts (got: ' . ($e ? $e->getMessage() : json_encode(array_column(insertedRows('multicastSessions'), 'msPredictedSecs'))) . ')', null === $e && predictedStored($made), $fails, $checks);
}
list($made, $e) = speedDeploy([1, 2, 3], 'apply', [3]);
$stored = array_column(insertedRows('multicastSessions'), 'msPredictedSecs');
check('apply: the two sessions store different times, the slow one longer', 2 === count($stored) && (int)$stored[1] > (int)$stored[0], $fails, $checks);
// 'auto' with the group's setting on: the split sessions store theirs too.
$GLOBALS['mcSessions'] = [];
$inserts = [];
$left = [];
try {
    $made = (new Group())->set('name', 'lab')->set('autoSpeedSplit', 1)->set('hosts', [1, 2, 3])
        ->createImagePackage(twoGroupTaskType(8), 'Multi-Cast Task', false, false, false, true, 'tester', '', false, false, false, false, 0, 0, false, 0, 0, [], $left, false, 'auto');
    $e = null;
} catch (\Exception $e) {
    $made = null;
}
check('auto: two sessions, each storing its own prediction', null === $e && 2 === count($made['sessions'] ?? []) && predictedStored($made), $fails, $checks);
// No history: NULL.
seedRates([]);
list($made, $e) = speedDeploy([1, 2, 3], 'keep');
$row0 = insertedRows('multicastSessions')[0] ?? [];
$active0 = $GLOBALS['mcSessions'][0] ?? [];
check('no host with history: msPredictedSecs is bound as NULL', null === $e
    && array_key_exists('msPredictedSecs', $row0) && null === $row0['msPredictedSecs']
    && array_key_exists('msPredictedSecs', $active0) && null === $active0['msPredictedSecs'], $fails, $checks);

// ---- the 409 carries the predicted times -------------------------------------
seedRates([1 => [[6.0]], 2 => [[5.5]], 3 => [[2.4]], 4 => [[5.0]]]);
list($made, $e) = speedDeploy([1, 2, 3, 4], 'ask');
$buckets = $e instanceof MulticastSpeedSplitSuggested ? $e->getBuckets() : [];
$p = $buckets[0]['predicted'] ?? [];
check('the 409 bucket carries predicted: one, average and last', 1 === count($buckets)
    && HostImagingRate::predictSeconds([1, 2, 3, 4], 20 * GIB) === ($p['one'] ?? null)
    && HostImagingRate::predictSeconds([3], 20 * GIB) === ($p['last'] ?? null)
    && (int)round((3 * HostImagingRate::predictSeconds([1, 2, 4], 20 * GIB) + HostImagingRate::predictSeconds([3], 20 * GIB)) / 4) === ($p['average'] ?? null), $fails, $checks);

// ---- the session page --------------------------------------------------------
$tm = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/TaskManagement.php');
$page = (string)substr($tm, (int)strpos($tm, 'public function multicastSession()'));
$page = (string)substr($page, 0, (int)strpos($page, "_('Max wait')"));
check('the session page reads predictedSecs and shows no row for NULL', 1 === preg_match('/\$predictedSecs = \$session->predictedSecs \?\? null;\s+if \(null !== \$predictedSecs && \'\' !== \$predictedSecs\) \{/', $page), $fails, $checks);
check('the Predicted row follows Started, in minutes rounded up', (int)strpos($page, "_('Started')") < (int)strpos($page, "_('Predicted')") && false !== strpos($page, "ceil((int)\$predictedSecs / 60) . ' ' . _('min')"), $fails, $checks);
$payload = (string)substr($tm, (int)strpos($tm, 'function _sessionPayload'));
// The method ends at its closing brace, four spaces in.
$payload = (string)substr($payload, 0, (int)strpos($payload, "\n    }\n"));
check('the refresh payload does not carry it', false !== strpos($payload, "'starttime' =>") && false === stripos($payload, 'predicted'), $fails, $checks);

$GLOBALS['reported'] = true;
if (count($fails)) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " of $checks checks failed\n";
    FogTestHarness::verdict(1);
}
echo "PASS: $checks checks\n";
FogTestHarness::verdict(0);
