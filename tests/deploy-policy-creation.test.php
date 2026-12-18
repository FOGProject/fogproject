<?php
/**
 * The deploy policy when a group deploy is created (#2429).
 *
 * Group::createImagePackage() is the creation layer for a group deploy. Under
 * Require Verified it refuses a deploy of an image that has no verified copy
 * on any node in ANY of the image's storage groups, not only its primary one:
 * a plugin routes each host to a group at PXE boot, so a verified copy in a
 * site group is a copy the host can reach. The hand-off check stays the
 * guarantee for the node FOS is given. A refusal comes before the cancels, so
 * it writes and changes nothing.
 *
 * Drives the real Group::createImagePackage() against the fake database of
 * tests/lib/two-group-fixture.php: image 7 is in group 3 (node 5), and in
 * group 4 (nodes 6 and 7) when $GLOBALS['holds4'] is set.
 *
 * Usage: php tests/deploy-policy-creation.test.php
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

use FOG\Items\Group;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/verify-rows.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('deploy-policy-creation');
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

// The verification rows: node id => generation it was verified at. The image
// is at generation 3.
$GLOBALS['verifiedRows'] = [];
$GLOBALS['verifyQueries'] = 0;
$fixtureResponder = $db->responder;
$db->responder = function ($sql, $params) use ($fixtureResponder) {
    if (false === strpos($sql, 'imageVerifications')) {
        return $fixtureResponder($sql, $params);
    }
    $GLOBALS['verifyQueries']++;
    return verifyRowsForBinds($params, verifiedCopies($GLOBALS['verifiedRows']));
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

/**
 * Task hosts 1 to 4 as a unicast group deploy.
 *
 * @return string the exception message, '' for none
 */
function deployGroup()
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $GLOBALS['mcSessions'] = [];
    $Group = (new Group())->set('name', 'lab')->set('hosts', [1, 2, 3, 4]);
    $left = [];
    try {
        $Group->createImagePackage(
            twoGroupTaskType(1),
            'Deploy Task',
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
            false
        );
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
}

$GLOBALS['hookMap'] = [];

// Image 7 is in group 3 only. Node 5 is its one node.
$GLOBALS['holds4'] = false;
$setPolicy('require');
$GLOBALS['verifiedRows'] = [];
$error = deployGroup();
check('require: an image with no verified copy anywhere is refused (got: ' . $error . ')', 'Image win has no verified copy on any storage node (policy Require Verified)' === $error, $fails, $checks);
// The hook registry's own inserts are not the deploy's.
check('require: the refusal creates no task and cancels nothing', [] === insertedRows('tasks') && [] === $GLOBALS['updates'], $fails, $checks);

$GLOBALS['verifiedRows'] = [5 => 3];
$error = deployGroup();
check('require: a verified copy in the image\'s group deploys (got: ' . $error . ')', '' === $error && 1 <= count(insertedRows('tasks')), $fails, $checks);

$GLOBALS['verifiedRows'] = [5 => 2];
$error = deployGroup();
check('require: a copy verified for an older generation is refused', false !== strpos($error, 'has no verified copy'), $fails, $checks);

// P5. The image is also in group 4, and the verified copy is on node 7 there
// (a site group a plugin routes some hosts to). The primary group's node 5 is
// unverified: the deploy is allowed.
$GLOBALS['holds4'] = true;
$GLOBALS['verifiedRows'] = [7 => 3];
$error = deployGroup();
check('require: a verified copy in another group of the image allows the deploy (got: ' . $error . ')', '' === $error && 1 <= count(insertedRows('tasks')), $fails, $checks);

// A verified copy in a group the image is not in does not count.
$GLOBALS['holds4'] = false;
$GLOBALS['verifiedRows'] = [7 => 3];
$error = deployGroup();
check('require: a verified node in a group the image is not in is refused', false !== strpos($error, 'has no verified copy'), $fails, $checks);

// The policy reads the same node set the picks do (StorageGroup::
// deployNodeIDs()): the enabled nodes, or every node when none is enabled.
// Group 4 holds nodes 6 and 7. With node 6 disabled, a copy verified only on
// node 6 is not on a node a deploy can use. The image is in groups 3 and 4,
// and node 5 (group 3) is unverified.
$GLOBALS['holds4'] = true;
$GLOBALS['disabledNodes'] = [6];
$GLOBALS['verifiedRows'] = [6 => 3];
$error = deployGroup();
check('require: a copy verified only on a disabled node does not count (got: ' . $error . ')', false !== strpos($error, 'has no verified copy'), $fails, $checks);
// Node 5 is the only node of group 3 and is disabled: with no enabled node the
// group's deploy set is every node, so its verified copy counts.
$GLOBALS['holds4'] = false;
$GLOBALS['disabledNodes'] = [5];
$GLOBALS['verifiedRows'] = [5 => 3];
$error = deployGroup();
check('require: a group with no enabled node offers all its nodes, and a verified copy on one counts (got: ' . $error . ')', '' === $error, $fails, $checks);
$GLOBALS['disabledNodes'] = [];
$GLOBALS['holds4'] = false;

// Capture is not a deploy: no copy to read.
$GLOBALS['verifiedRows'] = [];
$inserts = [];
$updates = [];
$left = [];
$error = '';
try {
    (new Group())->set('name', 'lab')->set('hosts', [1])->createImagePackage(
        twoGroupTaskType(2),
        'Capture Task',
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
        false
    );
} catch (\Exception $e) {
    $error = $e->getMessage();
}
check('require: a capture needs no verified copy (got: ' . $error . ')', '' === $error, $fails, $checks);

foreach (['warn', 'off'] as $mode) {
    $setPolicy($mode);
    $GLOBALS['verifiedRows'] = [];
    $GLOBALS['verifyQueries'] = 0;
    $error = deployGroup();
    check($mode . ': an unverified image deploys and runs no verification query (got: ' . $error . ')', '' === $error && 0 === $GLOBALS['verifyQueries'], $fails, $checks);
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
