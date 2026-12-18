<?php
/**
 * Where Host::createImagePackage() sends a task (#815, #2313).
 *
 * THE RULE. A host's task is pointed at a storage group and a node in this
 * order:
 *
 *   1. HOST_NEW_SETTINGS runs. A node the listener sets wins, and the node's
 *      own group is the task's group, whatever group the listener also set.
 *   2. Else a group the listener set, with that group's optimal node (the
 *      master node for a capture).
 *   3. Else the image's own group.
 *   4. A group the listener chose must hold the image, or the task is
 *      refused. A capture is exempt: it writes the image to the node.
 *
 * Group::createImagePackage() used to skip all of it for a multicast, so a
 * group deploy sent every host to the image's group. #2313 phase 5 moves the
 * rule into Host::resolveStorageTarget() so both paths share one. This test
 * was written against the code before that move and drives the real
 * createImagePackage(), so it pins the rule from the outside.
 *
 * Usage: php tests/host-task-storage-resolution.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/verify-rows.php';

// Host::createImagePackage() can end the process on a refusal. A run that
// ends before its report is a failure, not an exit 0.
$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('host-task-storage-resolution');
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

/**
 * Task host 1. Returns [task row, exception message].
 */
function taskHost1($type)
{
    global $inserts;
    $inserts = [];
    $error = '';
    try {
        (new Host(1))->createImagePackage(
            $type,
            'Task',
            false,
            false,
            false,
            false,
            'tester'
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    $rows = insertedRows('tasks');
    return [$rows[0] ?? [], $error];
}

$deploy = twoGroupTaskType(1);
$capture = twoGroupTaskType(2);
check('fixture: type 1 is a deploy', $deploy && $deploy->isDeploy, $fails, $checks);
check('fixture: type 2 is a capture', $capture && $capture->isCapture, $fails, $checks);

// No listener answer: the image's own group (3), and its optimal node (5).
$GLOBALS['hookMap'] = [];
list($row, $error) = taskHost1($deploy);
check('no hook: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('no hook: group 3 (got ' . ($row['taskNFSGroupID'] ?? 'none') . ')', 3 === (int)($row['taskNFSGroupID'] ?? 0), $fails, $checks);
check('no hook: node 5', 5 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
check('the listener ran for the host', [1] === array_slice($GLOBALS['hookSeen'], -1), $fails, $checks);

// A node set by the listener wins, and its group is the task's group.
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [1 => ['node' => 7]];
list($row, $error) = taskHost1($deploy);
check('hook node: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('hook node: node 7', 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
check('hook node: its group 4', 4 === (int)($row['taskNFSGroupID'] ?? 0), $fails, $checks);

// A node beats a group the listener set on its own.
$GLOBALS['hookMap'] = [1 => ['node' => 7, 'group' => 3]];
list($row, $error) = taskHost1($deploy);
check('node and group: the node wins (got node ' . ($row['taskNFSMemberID'] ?? 'none') . ')', 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
check('node and group: the node\'s group 4', 4 === (int)($row['taskNFSGroupID'] ?? 0), $fails, $checks);

// A group alone: that group's optimal node. Group 4 has nodes 6 and 7; the
// master is not required for a deploy.
$GLOBALS['hookMap'] = [1 => ['group' => 4]];
list($row, $error) = taskHost1($deploy);
check('hook group: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('hook group: group 4', 4 === (int)($row['taskNFSGroupID'] ?? 0), $fails, $checks);
check('hook group: a node of group 4', in_array((int)($row['taskNFSMemberID'] ?? 0), [6, 7], true), $fails, $checks);

// A hook group that does not hold the image is refused.
$GLOBALS['holds4'] = false;
list($row, $error) = taskHost1($deploy);
check('hook group without the image is refused (got: ' . $error . ')', 0 === strpos($error, 'Image is not replicated to this storage group'), $fails, $checks);
check('the refusal names the image and the group', false !== strpos($error, 'win -> Building 2'), $fails, $checks);
check('the refused task writes no row', [] === $row, $fails, $checks);

// A capture is exempt from the holds-the-image check, and takes the master.
list($row, $error) = taskHost1($capture);
check('capture to a hook group without the image: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('capture takes the group\'s master node 6', 6 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);

// Multicast, one host: the same rule, so the hook decides the group.
$multicast = twoGroupTaskType(8);
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [1 => ['group' => 4]];
list($row, $error) = taskHost1($multicast);
check('multicast with a hook group: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('multicast: the session is stamped group 4', 1 === count(array_filter(insertedRows('multicastSessions'), function ($r) {
    return 4 === (int)($r['msNFSGroupID'] ?? 0);
})), $fails, $checks);

// A single-host multicast is a group multicast of one (#2429): its sender runs
// on the group's master, so the task records the master, not the optimal node.
// Group 4's master is made node 7 here; node 6 comes first in the group, so
// the optimal pick (a load tie) is 6 and only the master rule gives 7.
$fixture['nfsGroupMembers'][1] = nodeRow(6, 4, false);
$fixture['nfsGroupMembers'][2] = nodeRow(7, 4, true);
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [1 => ['group' => 4]];
list($row, $error) = taskHost1($multicast);
check('multicast, one host: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('multicast, one host: the task names the group\'s master node 7 (got ' . ($row['taskNFSMemberID'] ?? 'none') . ')', 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
list($row, $error) = taskHost1($deploy);
check('unicast deploy to the same group still takes the optimal node 6 (got ' . ($row['taskNFSMemberID'] ?? 'none') . ')', 6 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);

// A Location plugin names a node in another group (#2429): the multicast keeps
// that node's group and takes THAT group's master, not the image's group's.
// Node 6 is in group 4 and is not its master; the image's own group is 3,
// whose master is node 5.
$GLOBALS['hookMap'] = [1 => ['node' => 6]];
list($row, $error) = taskHost1($multicast);
check('multicast, plugin node in another group: no refusal (got: ' . $error . ')', '' === $error, $fails, $checks);
check('multicast, plugin node in another group: the task takes that group\'s master 7, not the image group\'s master 5 (got ' . ($row['taskNFSMemberID'] ?? 'none') . ')', 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
check('multicast, plugin node in another group: the task is in the plugin\'s group 4 (got ' . ($row['taskNFSGroupID'] ?? 'none') . ')', 4 === (int)($row['taskNFSGroupID'] ?? 0), $fails, $checks);
check('multicast, plugin node in another group: the session is stamped group 4', 1 === count(array_filter(insertedRows('multicastSessions'), function ($r) {
    return 4 === (int)($r['msNFSGroupID'] ?? 0);
})), $fails, $checks);
$GLOBALS['hookMap'] = [1 => ['group' => 4]];

// The deploy policy at task creation (#2429). The verification rows are
// answered here: node id => [state, generation], the image at generation 3.
$GLOBALS['verifiedRows'] = [];
$GLOBALS['verifyQueries'] = 0;
$fixtureResponder = $db->responder;
$db->responder = function ($sql, $params) use ($fixtureResponder) {
    if (false === strpos($sql, 'imageVerifications')) {
        return $fixtureResponder($sql, $params);
    }
    $GLOBALS['verifyQueries']++;
    return verifyRowsForBinds($params, $GLOBALS['verifiedRows']);
};
$setPolicy = function ($mode) {
    FogTestHarness::setStatic(
        'FOGBase',
        '_settingsCache',
        [
            'IMAGEVERIFYDEPLOYPOLICY' => ['value' => $mode, 'ts' => time()],
            'FOG_MULTICAST_MAX_SESSIONS' => ['value' => '0', 'ts' => time()]
        ]
    );
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
$setPolicy('require');
$GLOBALS['hookMap'] = [];
list($row, $error) = taskHost1($deploy);
check('require: a deploy of an image with no verified copy in any group is refused (got: ' . $error . ')', 'Image win has no verified copy on any storage node (policy Require Verified)' === $error, $fails, $checks);
check('require: the refused deploy writes no task row', [] === $row, $fails, $checks);
// The image is in groups 3 and 4 here. The primary group 3 has no verified
// copy, and group 4's node 7 has one: a plugin can route the client there at
// boot, so the task is made, on the group's unfiltered optimal node 5.
$GLOBALS['verifiedRows'] = [7 => ['verified', 3]];
list($row, $error) = taskHost1($deploy);
check('require: no verified copy in the chosen group, one in another group of the image: the task is made (got: ' . $error . ')', '' === $error && 5 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
// The same with the image in group 3 only: nothing to route to.
$GLOBALS['holds4'] = false;
list($row, $error) = taskHost1($deploy);
check('require: a verified node in a group the image is not in does not help (got: ' . $error . ')', 'Image win has no verified copy on any storage node (policy Require Verified)' === $error && [] === $row, $fails, $checks);
$GLOBALS['holds4'] = true;
$GLOBALS['verifiedRows'] = [];
$GLOBALS['verifiedRows'] = [5 => ['verified', 3]];
$GLOBALS['verifyQueries'] = 0;
list($row, $error) = taskHost1($deploy);
check('require: a verified copy deploys (got: ' . $error . ')', '' === $error && 5 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
check('require: the decision is one verification query, the filtered pick (got ' . $GLOBALS['verifyQueries'] . ')', 1 === $GLOBALS['verifyQueries'], $fails, $checks);
$GLOBALS['verifiedRows'] = [5 => ['verified', 2]];
list($row, $error) = taskHost1($deploy);
check('require: a copy verified for an older generation is refused', false !== strpos($error, 'has no verified copy'), $fails, $checks);
$GLOBALS['verifiedRows'] = [7 => ['verified', 3]];
$GLOBALS['hookMap'] = [1 => ['group' => 4]];
list($row, $error) = taskHost1($deploy);
check('require: the pick takes the verified node 7, not the first node 6 (got ' . ($row['taskNFSMemberID'] ?? 'none') . ': ' . $error . ')', 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
$GLOBALS['hookMap'] = [1 => ['node' => 6]];
list($row, $error) = taskHost1($deploy);
check('require: a node a listener chose, with no verified copy, is refused (got: ' . $error . ')', false !== strpos($error, 'Image win on node node6 is not verified (Not Verified)'), $fails, $checks);
$GLOBALS['hookMap'] = [1 => ['group' => 4]];
$GLOBALS['verifiedRows'] = [6 => ['verified', 3]];
list($row, $error) = taskHost1($multicast);
check('require: a multicast whose master (node 7) has no verified copy is refused (got: ' . $error . ')', false !== strpos($error, 'Image win on master node node7 is not verified') && false !== strpos($error, 'multicast session'), $fails, $checks);
check('require: the refused multicast creates no session', [] === insertedRows('multicastSessions'), $fails, $checks);
$GLOBALS['verifiedRows'] = [7 => ['verified', 3]];
list($row, $error) = taskHost1($multicast);
check('require: a multicast whose master is verified goes ahead (got: ' . $error . ')', '' === $error && 7 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
list($row, $error) = taskHost1($capture);
check('require: a capture needs no verified copy (got: ' . $error . ')', '' === $error, $fails, $checks);
foreach (['warn', 'off'] as $mode) {
    $setPolicy($mode);
    $GLOBALS['verifiedRows'] = [];
    $GLOBALS['hookMap'] = [];
    list($row, $error) = taskHost1($deploy);
    check($mode . ': an unverified deploy goes ahead at creation (got: ' . $error . ')', '' === $error && 5 === (int)($row['taskNFSMemberID'] ?? 0), $fails, $checks);
}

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
