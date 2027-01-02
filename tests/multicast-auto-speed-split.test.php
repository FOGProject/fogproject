<?php
/**
 * A group can split its slow hosts off automatically on a multicast deploy
 * (#2466, #2391 phase 3).
 *
 * THE SETTING. groups.groupAutoSpeedSplit, mapped as Group autoSpeedSplit,
 * default 0. The group General tab sets it.
 *
 * THE DEPLOY (Group::createImagePackage(), $speedSplit 'auto').
 *  - The setting on and a suggestion from HostImagingRate::suggestSplit():
 *    the hosts the rule marks slow get the " - slow" session, as 'apply'
 *    does with that list. Nothing throws MulticastSpeedSplitSuggested.
 *  - The setting off, or no suggestion: one session, as 'keep'. With the
 *    setting off, no rate is read.
 *
 * THE CALLERS.
 *  - GroupManagement::deployPost() passes 'auto' instead of 'ask' when the
 *    group's setting is on and no speedSplit is posted. A posted answer
 *    wins. It keeps the return value and adds "Slow hosts were split into
 *    their own session automatically" with the counts.
 *  - TaskScheduler passes 'auto' for a group task only, and logs "Slow hosts
 *    split into their own session" with the group and the slow host count.
 *    The host task call is unchanged.
 *  - HostManagement::deployMultiPost() and Route.php never pass 'auto'.
 *
 * The deploy is driven against the fake database of
 * tests/lib/two-group-fixture.php, as tests/multicast-speed-split.test.php
 * does. The callers need a session or the daemon, so their source is pinned,
 * as tests/multicast-speed-split-confirm.test.php does.
 *
 * Usage: php tests/multicast-auto-speed-split.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Exception\MulticastSpeedSplitSuggested;
use FOG\Items\Group;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-auto-speed-split');
$db = FogTestHarness::fakeDb();
require __DIR__ . '/lib/two-group-fixture.php';
require_once __DIR__ . '/lib/route-source.php';

$t = new FogChecks();

const GB = 1000000000;

/**
 * Seeds one unicast rate row per host, in GB per minute.
 *
 * @param array $byHost hostID => rate.
 *
 * @return void
 */
function seedRates(array $byHost)
{
    $GLOBALS['rates'] = [];
    $id = 1;
    foreach ($byHost as $hostID => $rate) {
        $GLOBALS['rates'][] = [
            'hirID' => $id++,
            'hirHostID' => $hostID,
            'hirRateBytes' => (int)round($rate * GB),
            'hirTaskTypeID' => 1,
            'hirMulticastSessionID' => null,
            'hirRecordedAt' => '2026-11-01 10:00:00',
        ];
    }
}

/**
 * A multicast group deploy of $hosts with $speedSplit.
 *
 * @param array  $hosts      The members.
 * @param string $speedSplit The slow host choice.
 * @param int|string $auto   The group's autoSpeedSplit. The database
 *                           gives a string.
 *
 * @return array [return value, exception or null]
 */
function autoDeploy(array $hosts, $speedSplit, $auto)
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $GLOBALS['mcSessions'] = [];
    $GLOBALS['rateReads'] = 0;
    $Group = (new Group())
        ->set('name', 'lab')
        ->set('autoSpeedSplit', $auto)
        ->set('hosts', $hosts);
    $left = [];
    try {
        $made = $Group->createImagePackage(
            twoGroupTaskType(8),
            'Win11',
            false,
            false,
            false,
            true,
            'tester',
            '',
            false,
            false,
            false,
            false,
            0,
            0,
            false,
            0,
            0,
            [],
            $left,
            false,
            $speedSplit
        );
        return [$made, null];
    } catch (\Exception $e) {
        return [null, $e];
    }
}

/**
 * The sessions the last deploy made, name => sorted host ids. The group
 * name and the date are cut from the name.
 *
 * @param mixed $made The return value.
 *
 * @return array
 */
function autoSessionsMade($made)
{
    $out = [];
    foreach ($made['sessions'] ?? [] as $i => $s) {
        $name = (string)(insertedRows('multicastSessions')[$i]['msName'] ?? '');
        $ids = $s['hostIDs'];
        sort($ids);
        $out[preg_replace('/^Win11 - lab \S+ \S+/', 'Win11', $name)] = $ids;
    }
    return $out;
}

$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [];
$GLOBALS['diskHealth'] = [];
// A 20 GiB image (#2469). The predicted-time rule weighs the 60 s session
// start against the transfer, so on the 1 GiB default no split of these
// rates saves 20%. At 20 GiB the issue's example still splits.
setImageSize('21474836480');

// ---- the issue's example: 6.0, 5.5 and 2.4 GB/min ---------------------------
seedRates([1 => 6.0, 2 => 5.5, 3 => 2.4]);

list($made, $e) = autoDeploy([1, 2, 3], 'auto', 1);
$t->check('auto on, a gap: no throw (got: ' . ($e ? get_class($e) . ' ' . $e->getMessage() : '') . ')', null === $e);
$t->check('auto on, a gap: "Win11" holds 2 hosts and "Win11 - slow" holds the slow one', ['Win11' => [1, 2], 'Win11 - slow' => [3]] === autoSessionsMade($made));
$t->check('auto on, a gap: the return marks the slow session', [false, true] === array_column($made['sessions'] ?? [], 'slow'));
$t->check('auto on, a gap: three task rows', 3 === count(insertedRows('tasks')));
$t->check('auto on: the rates are read', $GLOBALS['rateReads'] > 0);
$t->check('the counts: 1 slow of 3 hosts', ['slow' => 1, 'total' => 3] === Group::speedSplitCounts($made));

list($made, $e) = autoDeploy([1, 2, 3], 'auto', 0);
$t->check('auto off, a gap: no throw (got: ' . ($e ? get_class($e) . ' ' . $e->getMessage() : '') . ')', null === $e);
$t->check('auto off, a gap: one session holding every host', ['Win11' => [1, 2, 3]] === autoSessionsMade($made));
// The rule does not run. The one read is the session's prediction (#2469).
$t->check('auto off: the rates are read only for the one session\'s prediction', 1 === $GLOBALS['rateReads']);
$t->check('auto off: the counts have no slow host', ['slow' => 0, 'total' => 3] === Group::speedSplitCounts($made));

// The saved value comes back from the database as a string.
list($made, $e) = autoDeploy([1, 2, 3], 'auto', '0');
$t->check('auto off as the string "0": one session', null === $e && ['Win11' => [1, 2, 3]] === autoSessionsMade($made));

// The setting on and 'ask' still asks: only 'auto' reads the setting.
list($made, $e) = autoDeploy([1, 2, 3], 'ask', 1);
$t->check('ask with the setting on still throws the #2464 question', $e instanceof MulticastSpeedSplitSuggested);

// ---- no gap -------------------------------------------------------------------
seedRates([1 => 6.0, 2 => 5.0, 3 => 4.0]);
list($made, $e) = autoDeploy([1, 2, 3], 'auto', 1);
$t->check('auto on, no gap: no throw (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e);
$t->check('auto on, no gap: one session holding every host', ['Win11' => [1, 2, 3]] === autoSessionsMade($made));

// A failing disk marks a host slow, as it does for 'ask'.
$GLOBALS['diskHealth'] = [['hdhHostID' => 2, 'hdhTaskID' => 9, 'hdhResult' => 'failing', 'hdhDisk' => '/dev/sda']];
list($made, $e) = autoDeploy([1, 2, 3], 'auto', 1);
$t->check('auto on, a failing disk: that host gets the slow session', null === $e && ['Win11' => [1, 3], 'Win11 - slow' => [2]] === autoSessionsMade($made));
$GLOBALS['diskHealth'] = [];

// Across two storage groups: the rule runs within each group.
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
seedRates([1 => 6.0, 2 => 2.4, 3 => 6.0, 4 => 5.8]);
$GLOBALS['mcSessions'] = [];
$Group = (new Group())->set('name', 'lab')->set('autoSpeedSplit', 1)->set('hosts', [1, 2, 3, 4]);
$left = [];
$inserts = [];
try {
    $made = $Group->createImagePackage(twoGroupTaskType(8), 'Win11', false, false, false, true, 'tester', '', false, false, false, false, 0, 0, false, 0, 0, [], $left, true, 'auto');
    $e = null;
} catch (\Exception $e) {
    $made = null;
}
$names = [];
foreach ($made['sessions'] ?? [] as $i => $s) {
    $ids = $s['hostIDs'];
    sort($ids);
    $names[preg_replace('/^Win11 - lab \S+ \S+/', 'Win11', (string)insertedRows('multicastSessions')[$i]['msName'])] = $ids;
}
$t->check('auto across storage groups: the slow session is in the group with the gap', null === $e && ['Win11 - Building 1' => [3, 4], 'Win11 - Building 2' => [1], 'Win11 - Building 2 - slow' => [2]] === $names);
$GLOBALS['hookMap'] = [];

// ---- speedSplitCounts() ------------------------------------------------------
$t->check('counts: a non-multicast return counts no host', ['slow' => 0, 'total' => 0] === Group::speedSplitCounts([5, 2]) && ['slow' => 0, 'total' => 0] === Group::speedSplitCounts(null));
$t->check('counts: sums the hosts of every session, slow ones apart', ['slow' => 3, 'total' => 7] === Group::speedSplitCounts(['sessions' => [
    ['hostIDs' => [1, 2], 'slow' => false],
    ['hostIDs' => [3], 'slow' => true],
    ['hostIDs' => [4, 5], 'slow' => false],
    ['hostIDs' => [6, 7], 'slow' => true],
]]));

// ---- the source of the callers ----------------------------------------------
$root = dirname(__DIR__) . '/packages/web';
$read = function ($file) use ($root) {
    return (string)file_get_contents($root . '/' . $file);
};
$groupPage = $read('src/Pages/GroupManagement.php');
$hostPage = $read('src/Pages/HostManagement.php');
$route = fogRouteSource();
$sched = $read('src/Service/TaskScheduler.php');
$model = $read('src/Items/Group.php');

$t->check('Group maps autoSpeedSplit to groupAutoSpeedSplit, after init', 1 === preg_match("/'init' => 'groupInit',\s+(?:\/\/[^\n]*\n\s+)*'autoSpeedSplit' => 'groupAutoSpeedSplit'\s+\];/", $model));

// The General tab.
$general = (string)substr($groupPage, (int)strpos($groupPage, 'function groupGeneral()'));
$general = (string)substr($general, 0, (int)strpos($general, 'function groupGeneralPost'));
$generalPost = (string)substr($groupPage, (int)strpos($groupPage, 'function groupGeneralPost'));
$generalPost = (string)substr($generalPost, 0, (int)strpos($generalPost, 'function groupHosts'));
$t->check('the General tab has the checkbox, labeled', false !== strpos($general, "_('Split slow hosts automatically')") && 1 === preg_match("/'autoSpeedSplit',\s+'',\s+'checkbox',/", $general));
$t->check('the checkbox is ticked from the saved value', false !== strpos($general, "\$this->obj->get('autoSpeedSplit') ? 'checked' : ''"));
$t->check('the help text', false !== strpos($general, "'On a multicast deploy of this group, slow hosts get their '\n                . 'own session without asking. See the multicast docs for '\n                . 'what counts as slow.'"));
$t->check('the save stores 0 or 1', false !== strpos($generalPost, "filter_has_var(INPUT_POST, 'autoSpeedSplit') ? 1 : 0") && false !== strpos($generalPost, "->set('autoSpeedSplit', \$autoSpeedSplit)"));

// The group deploy.
$deploy = (string)substr($groupPage, (int)strpos($groupPage, 'function deployPost'));
$deploy = (string)substr($deploy, 0, (int)strpos($deploy, 'function getLoginHist'));
$t->check('deployPost passes auto only when nothing is posted and the setting is on', 1 === preg_match("/\[\\\$speedSplit, \\\$slowHostIDs\] = self::speedSplitAnswer\(\);\s+(?:\/\/[^\n]*\n\s+)*if \('ask' === \\\$speedSplit && \\\$this->obj->get\('autoSpeedSplit'\)\) \{\s+\\\$speedSplit = 'auto';\s+\}/", $deploy));
$t->check('deployPost sets auto in one place only', 1 === substr_count($deploy, "\$speedSplit = 'auto';"));
$t->check('deployPost keeps the return value', 1 === preg_match('/return \$this->obj->createImagePackage\(.*?\$made = \$reportConflicts\s+\? TaskConflicts::admit\([^;]*?\$create\)\s+: \$create\(\);/s', $deploy) && false !== strpos($deploy, '$speedCounts = Group::speedSplitCounts($made);'));
$t->check('deployPost adds the message with the counts when a slow session was made', 1 === preg_match("/if \('auto' === \\\$speedSplit && \\\$speedCounts\['slow'\] > 0\) \{\s+\\\$okMsg \.= ' ' \. sprintf\(\s+_\('Slow hosts were split into their own session automatically: %1\\\$d of %2\\\$d hosts\.'\),\s+\\\$speedCounts\['slow'\],\s+\\\$speedCounts\['total'\]\s+\);/", $deploy));
$t->check('the counts are set before the instant and scheduled branches', (int)strpos($deploy, "\$speedCounts = ['slow' => 0, 'total' => 0];") < (int)strpos($deploy, "if (\$scheduleType == 'instant')"));

// The scheduler.
$call = (string)substr($sched, (int)strpos($sched, 'if ($gbased) {'));
$call = (string)substr($call, 0, (int)strpos($call, "_('Task started for')"));
$groupCall = (string)substr($call, 0, (int)strpos($call, '} else {'));
$hostCall = (string)substr($call, (int)strpos($call, '} else {'));
$t->check('the scheduler branches the call on $gbased', '' !== $groupCall && '' !== $hostCall);
$t->check('the group branch passes [], the left-out list, false and auto after imageID, and keeps the return', 1 === preg_match("/\\\$made = \\\$Item->createImagePackage\(.*\(int\)\\\$Task->get\('imageID'\),\s+(?:\/\/[^\n]*\n\s+)*\[\],\s+\\\$leftOutIDs,\s+false,\s+'auto'\s+\);/s", $groupCall));
$t->check('auto appears in the group branch only', 1 === substr_count($sched, "'auto'") && false !== strpos($groupCall, "'auto'"));
$t->check('the host branch is the old call: it stops at imageID and keeps no return', 1 === preg_match("/\} else \{\s+\\\$Item->createImagePackage\(\s+\\\$tasktype,.*\(int\)\\\$Task->get\('imageID'\)\s+\);\s+\}/s", $hostCall));
$t->check('the scheduler logs the group and the slow host count', 1 === preg_match("/\\\$slowCount = Group::speedSplitCounts\(\\\$made\)\['slow'\];\s+if \(\\\$slowCount > 0\) \{\s+self::outall\(\s+sprintf\(\s+\"\\\\t\\\\t - %s: %s \(%d\)\",\s+_\('Slow hosts split into their own session'\),\s+\\\$Item->get\('name'\),\s+\\\$slowCount\s+\)/", $sched));

// The callers that never apply it.
$multi = (string)substr($hostPage, (int)strpos($hostPage, 'function deployMultiPost'));
$multi = (string)substr($multi, 0, (int)strpos($multi, 'public function deploy()'));
$t->check('deployMultiPost never passes auto', false === strpos($multi, "'auto'") && false === stripos($multi, 'autoSpeedSplit'));
$t->check('Route.php never passes auto', false === strpos($route, "'auto'") && false === stripos($route, 'speedSplit'));

$t->finish();
