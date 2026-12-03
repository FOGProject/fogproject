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
