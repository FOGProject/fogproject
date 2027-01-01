<?php
/**
 * A group multicast deploy splits by storage group, with the admin's
 * confirmation (#2313 phase 5).
 *
 * THE FAILURE. Group::createImagePackage() took the image's storage group and
 * master node for EVERY host and made one session. It never fired
 * HOST_NEW_SETTINGS, so the Location plugin was never asked: hosts in another
 * building's group got a session streamed from the wrong node.
 *
 * THE RULE.
 *  - Each host resolves to a group the way a single-host task does
 *    (Host::resolveStorageTarget()). One group: one session, as before.
 *  - Two or more groups and no confirmation: nothing is written, and
 *    MulticastSplitRequired lists the groups and their host counts.
 *  - Two or more groups and the confirmation: one session for each group,
 *    on that group's master node, on its own port, named for the group.
 *  - Capacity for every session is checked before the first is saved.
 *  - A host that cannot be resolved refuses the whole deploy, by name.
 *  - The bitrate and the retry read the session's own group.
 *
 * The first half drives the real Group::createImagePackage() against the
 * fake database of tests/lib/two-group-fixture.php. The rest pins the source
 * of the callers that need a session or a browser.
 *
 * Usage: php tests/multicast-split-by-storage-group.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Exception\MulticastSplitRequired;
use FOG\Items\Group;

require __DIR__ . '/lib/fog-test-harness.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('multicast-split-by-storage-group');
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

$multicast = twoGroupTaskType(8);
check('fixture: type 8 is a multicast', $multicast && $multicast->isMulticast, $fails, $checks);

/**
 * Task hosts 1 to 4 as a multicast group deploy.
 *
 * @param bool $split The confirmation.
 *
 * @return array [return value, exception or null]
 */
function deploy($split)
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $GLOBALS['mcSessions'] = [];
    $Group = (new Group())->set('name', 'lab')->set('hosts', [1, 2, 3, 4]);
    $left = [];
    try {
        $made = $Group->createImagePackage(
            twoGroupTaskType(8),
            'Multi-Cast Task',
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
            $split
        );
        return [$made, null];
    } catch (\Exception $e) {
        return [null, $e];
    }
}

/**
 * How many rows the last deploy wrote to the session tables.
 */
function sessionWrites()
{
    return count(insertedRows('multicastSessions'))
        + count(insertedRows('multicastSessionsAssoc'))
        + count(insertedRows('tasks'));
}

// ---- the pure bucket function ---------------------------------------------
check('one group makes one bucket', [3 => [1, 2]] === Group::bucketByStorageGroup([1 => 3, 2 => 3]), $fails, $checks);
check('two groups make two buckets, by group id', [3 => [2, 4], 4 => [1, 3]] === Group::bucketByStorageGroup([1 => 4, 2 => 3, 3 => 4, 4 => 3]), $fails, $checks);
check('no hosts make no bucket', [] === Group::bucketByStorageGroup([]), $fails, $checks);
check('ids are integers', [3 => [1]] === Group::bucketByStorageGroup(['1' => '3']), $fails, $checks);

// ---- no plugin answers: one group, as before -------------------------------
$hookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
$listeners = $hookManager->data['HOST_NEW_SETTINGS'];
$hookManager->data['HOST_NEW_SETTINGS'] = [];
$GLOBALS['hookSeen'] = [];
list($made, $e) = deploy(false);
check('no listener: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('no listener: one session', 1 === count(insertedRows('multicastSessions')), $fails, $checks);
$session = insertedRows('multicastSessions')[0] ?? [];
check('no listener: the image\'s group 3', 3 === (int)($session['msNFSGroupID'] ?? 0), $fails, $checks);
check('no listener: its master node\'s interface', 'eth5' === ($session['msInterface'] ?? ''), $fails, $checks);
check('no listener: the session name is not suffixed', 0 === preg_match('/ - Building/', (string)($session['msName'] ?? '')), $fails, $checks);
check('no listener: four task rows', 4 === count(insertedRows('tasks')), $fails, $checks);
check('no listener: no host is loaded for the hook', [] === $GLOBALS['hookSeen'], $fails, $checks);
check('no listener: the return lists the one session', 1 === count($made['sessions'] ?? []) && [1, 2, 3, 4] === ($made['sessions'][0]['hostIDs'] ?? null), $fails, $checks);
$hookManager->data['HOST_NEW_SETTINGS'] = $listeners;

// ---- the plugin answers the same for every host ----------------------------
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['group' => 4], 3 => ['group' => 4], 4 => ['group' => 4]];
list($made, $e) = deploy(false);
check('all hosts in group 4: no refusal (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('all hosts in group 4: one session in group 4', 1 === count(insertedRows('multicastSessions')) && 4 === (int)(insertedRows('multicastSessions')[0]['msNFSGroupID'] ?? 0), $fails, $checks);
check('all hosts in group 4: the master node 6, not the optimal one', 'eth6' === (insertedRows('multicastSessions')[0]['msInterface'] ?? ''), $fails, $checks);
check('the listener ran for each host', [1, 2, 3, 4] === array_slice($GLOBALS['hookSeen'], -4), $fails, $checks);
list($made, $e) = deploy(true);
check('the confirmation is ignored when the hosts share a group', null === $e && 1 === count(insertedRows('multicastSessions')), $fails, $checks);

// ---- the plugin splits the hosts ------------------------------------------
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
list($made, $e) = deploy(false);
check('a split without confirmation is refused with MulticastSplitRequired', $e instanceof MulticastSplitRequired, $fails, $checks);
check('the refusal writes nothing', 0 === sessionWrites() && [] === $GLOBALS['mcSessions'], $fails, $checks);
check('the refusal cancels nothing', [] === $GLOBALS['updates'], $fails, $checks);
$buckets = $e instanceof MulticastSplitRequired ? $e->getBuckets() : [];
check('the buckets list each group with its host count', [
    ['groupID' => 3, 'name' => 'Building 1', 'hostCount' => 2],
    ['groupID' => 4, 'name' => 'Building 2', 'hostCount' => 2],
] === $buckets, $fails, $checks);
check('the message names the groups and counts', $e && false !== strpos($e->getMessage(), 'Building 1: 2 hosts') && false !== strpos($e->getMessage(), 'Building 2: 2 hosts'), $fails, $checks);

list($made, $e) = deploy(true);
check('a confirmed split is not refused (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
$sessions = insertedRows('multicastSessions');
check('two sessions', 2 === count($sessions), $fails, $checks);
$byGroup = [];
foreach ($sessions as $s) {
    $byGroup[(int)$s['msNFSGroupID']] = $s;
}
check('one session for each group', [3, 4] === array_keys($byGroup) || [4, 3] === array_keys($byGroup), $fails, $checks);
check('group 3 streams from its master node', 'eth5' === ($byGroup[3]['msInterface'] ?? ''), $fails, $checks);
check('group 4 streams from its master node, not node 7', 'eth6' === ($byGroup[4]['msInterface'] ?? ''), $fails, $checks);
check('the session names differ', ($byGroup[3]['msName'] ?? 'a') !== ($byGroup[4]['msName'] ?? 'a'), $fails, $checks);
check('each name ends with its group', 1 === preg_match('/ - Building 1$/', (string)($byGroup[3]['msName'] ?? '')) && 1 === preg_match('/ - Building 2$/', (string)($byGroup[4]['msName'] ?? '')), $fails, $checks);
check('the ports differ', ($byGroup[3]['msBasePort'] ?? 1) !== ($byGroup[4]['msBasePort'] ?? 1) && 0 < (int)($byGroup[3]['msBasePort'] ?? 0) && 0 < (int)($byGroup[4]['msBasePort'] ?? 0), $fails, $checks);
$taskRows = insertedRows('tasks');
check('four task rows', 4 === count($taskRows), $fails, $checks);
$nodeOf = [];
foreach ($taskRows as $r) {
    $nodeOf[(int)$r['hostID']] = (int)$r['storagenodeID'];
}
ksort($nodeOf);
check('hosts 3 and 4 are on node 5, hosts 1 and 2 on node 6', [1 => 6, 2 => 6, 3 => 5, 4 => 5] === $nodeOf, $fails, $checks);
check('the return lists both sessions', 2 === count($made['sessions'] ?? []), $fails, $checks);
$ret = $made['sessions'] ?? [];
check('each returned session has an id, task ids and its hosts', 2 === count(array_filter($ret, function ($s) {
    return $s['sessionID'] > 0 && count($s['taskIDs']) === count($s['hostIDs']);
})), $fails, $checks);
check('the returned sessions are in group order', [3, 4] === array_column($ret, 'storageGroupID') && [[3, 4], [1, 2]] === array_column($ret, 'hostIDs'), $fails, $checks);

// ---- capacity is asked for every session before the first is saved ---------
setMaxSessions(1);
list($made, $e) = deploy(true);
check('a full server refuses a two-session split (got: ' . ($e ? $e->getMessage() : '') . ')', $e && false !== strpos($e->getMessage(), 'only configured to run 1 multicast task'), $fails, $checks);
check('the refused split leaves no session behind', 0 === sessionWrites(), $fails, $checks);
setMaxSessions(2);
list($made, $e) = deploy(true);
check('room for both sessions: the split goes through', null === $e && 2 === count(insertedRows('multicastSessions')), $fails, $checks);
// One session is already running, so only one more fits.
setMaxSessions(2);
$inserts = [];
$GLOBALS['mcSessions'] = [row('MulticastSession', ['msID' => 90, 'msBasePort' => 63100, 'msState' => 1])];
$Group = (new Group())->set('name', 'lab')->set('hosts', [1, 2, 3, 4]);
$left = [];
$refused = null;
try {
    $Group->createImagePackage(twoGroupTaskType(8), 'Multi-Cast Task', false, false, false, true, 'tester', '', false, false, false, false, 0, 0, false, 0, 0, [], $left, true);
} catch (\Exception $x) {
    $refused = $x;
}
check('one running and room for one: the two-session split is refused', null !== $refused, $fails, $checks);
check('and nothing is written', 0 === sessionWrites(), $fails, $checks);
// The same server takes a one-session deploy.
$GLOBALS['hookMap'] = [];
$GLOBALS['mcSessions'] = [row('MulticastSession', ['msID' => 90, 'msBasePort' => 63100, 'msState' => 1])];
$inserts = [];
$ok = null;
try {
    $Group->createImagePackage(twoGroupTaskType(8), 'Multi-Cast Task', false, false, false, true, 'tester', '', false, false, false, false, 0, 0, false, 0, 0, [], $left, false);
    $ok = true;
} catch (\Exception $x) {
    $ok = false;
}
check('one running and room for one: a one-session deploy goes through', true === $ok && 1 === count(insertedRows('multicastSessions')), $fails, $checks);
check('and it takes a port the running session does not hold', 63102 === (int)(insertedRows('multicastSessions')[0]['msBasePort'] ?? 0), $fails, $checks);
setMaxSessions(0);

// ---- a schedule that spans groups is refused when it is saved ---------------
/**
 * Run the schedule-time check for hosts 1 to 4 and a task type.
 *
 * @param int $typeID The task type id.
 *
 * @return \Exception|null What the check threw.
 */
function scheduleCheck($typeID)
{
    $Group = (new Group())->set('name', 'lab')->set('hosts', [1, 2, 3, 4]);
    try {
        $Group->assertScheduledMulticastUsesOneGroup(twoGroupTaskType($typeID), 0);
        return null;
    } catch (\Exception $x) {
        return $x;
    }
}
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
$inserts = [];
$updates = [];
$GLOBALS['mcSessions'] = [];
$e = scheduleCheck(8);
check('a scheduled multicast over two groups is refused', $e instanceof MulticastSplitRequired, $fails, $checks);
check('the refusal is marked scheduled and is a 400', $e instanceof MulticastSplitRequired && $e->isScheduled() && 400 === $e->getCode(), $fails, $checks);
check('the message says it must use one storage group, and how to proceed', $e && 0 === strpos($e->getMessage(), 'A scheduled multicast must use one storage group') && false !== strpos($e->getMessage(), 'Start it now and split it') && false !== strpos($e->getMessage(), 'Building 1: 2 hosts') && false !== strpos($e->getMessage(), 'Building 2: 2 hosts'), $fails, $checks);
check('it lists both groups', $e instanceof MulticastSplitRequired && 2 === count($e->getBuckets()), $fails, $checks);
check('the check writes nothing', 0 === sessionWrites() && [] === $GLOBALS['updates'], $fails, $checks);
$GLOBALS['hookMap'] = [];
$e = scheduleCheck(8);
check('a scheduled multicast in one group is accepted (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
check('a scheduled deploy that is not a multicast is never refused', null === scheduleCheck(1), $fails, $checks);
// The instant split is unchanged by the schedule check.
list($made, $e) = deploy(true);
check('an instant split still starts one session for each group (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e && 2 === count(insertedRows('multicastSessions')), $fails, $checks);
$GLOBALS['hookMap'] = [];

// ---- a user who may not see one of the groups (#4673) ----------------------
$hookManager->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
    if ('storagegroup' === $arguments['node'] && 4 === (int)$arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$GLOBALS['hookMap'] = [1 => ['group' => 4], 2 => ['node' => 7]];
foreach (['a deploy' => deploy(false)[1], 'a schedule' => scheduleCheck(8)] as $what => $e) {
    $said = $e ? $e->getMessage() . json_encode($e instanceof MulticastSplitRequired ? $e->getBuckets() : null) : '';
    check("$what: the hidden group has its number only, the other its name ($said)", $e instanceof MulticastSplitRequired
        && false === strpos($said, 'Building 2')
        && false !== strpos($said, 'Building 1: 2 hosts, Storage group 4: 2 hosts')
        && ['Building 1', 'Storage group 4'] === array_column($e->getBuckets(), 'name'), $fails, $checks);
}
unset($hookManager->data['OBJECT_SCOPE_CHECK']);
$GLOBALS['hookMap'] = [];

// ---- a host that cannot be resolved refuses the whole deploy ---------------
$GLOBALS['holds4'] = false;
$GLOBALS['hookMap'] = [2 => ['group' => 4]];
list($made, $e) = deploy(true);
check('a host whose group lacks the image refuses the deploy', $e && false !== strpos($e->getMessage(), 'Image is not replicated to this storage group'), $fails, $checks);
check('the message names the host', $e && 0 === strpos($e->getMessage(), 'host2: '), $fails, $checks);
check('nothing is written', 0 === sessionWrites(), $fails, $checks);
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [];

// ---- source pins -----------------------------------------------------------
$root = dirname(__DIR__) . '/packages/web';
$groupSrc = file_get_contents($root . '/src/Items/Group.php');
$hostSrc = file_get_contents($root . '/src/Items/Host.php');
$sessionSrc = file_get_contents($root . '/src/Items/MulticastSession.php');
$cip = (string)substr($groupSrc, (int)strpos($groupSrc, 'public function createImagePackage('));
$cip = (string)substr($cip, 0, (int)strpos($cip, 'private function _cancelReplaced'));

// The third argument is the master rule: a single-host multicast is a group
// multicast of one (#2429), pinned by tests/host-task-storage-resolution.test.php.
// A capture lands on a master too (#3128).
check('the single-host path calls the shared resolution', 1 === preg_match('/\$target = \$this->resolveStorageTarget\(\s*\$Image,\s*\$TaskType,\s*\$TaskType->isMulticast \|\| \$isCapture,\s*\$archiveGeneration,\s*\$archivedJoin \|\| null !== \$multicastGeneration\s*\);/', $hostSrc), $fails, $checks);
check('the group path resolves through the same method', 1 === preg_match('/->resolveStorageTarget\(\$Image, \$type, true, null, null !== \$generation\)/', $groupSrc), $fails, $checks);
// $planned holds one entry for each session: one per group, and a second
// for a group whose slow hosts get their own (#2391).
check('the split is refused before anything is allocated or canceled', (int)strpos($cip, 'throw new MulticastSplitRequired(') < (int)strpos($cip, 'MulticastSession::assertCapacity(count($planned))') && (int)strpos($cip, 'MulticastSession::assertCapacity(count($planned))') < (int)strpos($cip, '$this->_cancelReplaced('), $fails, $checks);
check('every port is picked before the first session is saved', (int)strpos($cip, 'MulticastSession::allocatePort(') < (int)strpos($cip, 'MulticastSession::createForHosts('), $fails, $checks);
check('each pick is told the ports already taken', 1 === preg_match('/MulticastSession::allocatePort\(\s+array_values\(\$ports\)\s+\)/', $cip), $fails, $checks);
check('the capacity check asks for every session', 1 === preg_match('/function assertCapacity\(\$sessions = 1\)/', $sessionSrc) && 1 === preg_match('/activeCount\(\) \+ max\(1, \(int\)\$sessions\) > \$max/', $sessionSrc), $fails, $checks);
check('the port helper skips the ports it is given', 1 === preg_match('/function allocatePort\(array \$taken = \[\]\)/', $sessionSrc) && 1 === preg_match('/array_merge\(self::activePorts\(\), array_map\(\'intval\', \$taken\)\)/', $sessionSrc), $fails, $checks);

if (count($fails)) {
    $GLOBALS['reported'] = true;
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " of $checks checks failed\n";
    FogTestHarness::verdict(1);
}
$GLOBALS['reported'] = true;
echo "PASS: $checks checks\n";
FogTestHarness::verdict(0);
