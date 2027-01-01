<?php
/**
 * A multicast session's bitrate, hello interval and retry follow the
 * session's own storage group, not the image's (#2313 phase 5).
 *
 * THE FAILURE. A session is made in one storage group and streamed by that
 * group's master node. MulticastTask::getBitrate() and getHelloInterval()
 * read the master of the IMAGE's group, and MulticastSession::retryHosts()
 * built the retry session on the image's group. With a group deploy split by
 * storage group, a session in the second group would stream at the first
 * group's bitrate, and its retry would be made in the first group.
 *
 * Drives the real methods against the fake database of
 * tests/lib/two-group-fixture.php: image 7 belongs to group 3 (master node
 * 5), and the session under test belongs to group 4 (master node 6).
 *
 * Usage: php tests/multicast-session-own-group.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\MulticastSession;
use FOG\Items\User;
use FOG\Service\MulticastTask;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/verify-rows.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('multicast-session-own-group');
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
 * The session rows: id 90 in group $group for image 7.
 */
function sessionRows($group)
{
    return [row('MulticastSession', [
        'msID' => 90, 'msName' => 'lab', 'msImage' => 7, 'msBasePort' => 63100,
        'msState' => 1, 'msNFSGroupID' => $group, 'msShutdown' => 0,
        'msFamily' => 0
    ])];
}

// ---- bitrate and hello interval --------------------------------------------
$GLOBALS['mcSessions'] = sessionRows(4);
$task = (new \ReflectionClass(MulticastTask::class))->newInstanceWithoutConstructor();
$p = new \ReflectionProperty(MulticastTask::class, '_MultiSess');
$p->setAccessible(true);
$p->setValue($task, new MulticastSession(90));
check('fixture: the session loads in group 4', 4 === (int)(new MulticastSession(90))->get('storagegroupID'), $fails, $checks);
check('the bitrate is the session group\'s master (node 6), not the image group\'s (node 5): ' . $task->getBitrate(), 'rate6' === (string)$task->getBitrate(), $fails, $checks);
check('the hello interval is the session group\'s master', 106 === (int)$task->getHelloInterval(), $fails, $checks);

// A session in the image's own group is unchanged.
$GLOBALS['mcSessions'] = sessionRows(3);
$p->setValue($task, new MulticastSession(90));
check('a session in group 3 reads node 5', 'rate5' === (string)$task->getBitrate() && 105 === (int)$task->getHelloInterval(), $fails, $checks);

// A session with no valid group reads the image's, where it used to be made.
$GLOBALS['mcSessions'] = sessionRows(0);
$p->setValue($task, new MulticastSession(90));
check('a session with no group falls back to the image\'s group', 'rate5' === (string)$task->getBitrate(), $fails, $checks);

// ---- retry -----------------------------------------------------------------
/**
 * A session whose plan is fixed: two hosts to retry as a multicast. The plan
 * query is tested in tests/multicast-retry-hosts.test.php; what is under test
 * here is the group the retry session is made in.
 */
class PlannedSession extends MulticastSession
{
    public function retryPlan(array $hostIDs): array
    {
        return [
            'mode' => 'multicast',
            'hostIDs' => [1, 2],
            'names' => ['host1', 'host2'],
            'leftOut' => []
        ];
    }
}
$GLOBALS['holds4'] = true;
$GLOBALS['hookMap'] = [];
$GLOBALS['mcSessions'] = sessionRows(4);
$inserts = [];
$error = '';
try {
    $out = (new PlannedSession(90))->retryHosts([1, 2], 'tester');
} catch (\Exception $e) {
    $error = $e->getMessage();
}
check('the retry is not refused (got: ' . $error . ')', '' === $error, $fails, $checks);
$new = insertedRows('multicastSessions');
check('the retry makes one session', 1 === count($new), $fails, $checks);
check('the retry session is made in the original session\'s group 4', 4 === (int)($new[0]['msNFSGroupID'] ?? 0), $fails, $checks);
check('the retry session streams from group 4\'s master (eth6)', 'eth6' === ($new[0]['msInterface'] ?? ''), $fails, $checks);
$tasks = insertedRows('tasks');
check('the retried tasks are on node 6', 2 === count($tasks) && [6, 6] === array_map('intval', array_column($tasks, 'storagenodeID')), $fails, $checks);

// A session in the image's own group retries there, as before.
$GLOBALS['mcSessions'] = sessionRows(3);
$inserts = [];
(new PlannedSession(90))->retryHosts([1, 2], 'tester');
$new = insertedRows('multicastSessions');
check('a group 3 session retries in group 3', 3 === (int)($new[0]['msNFSGroupID'] ?? 0) && 'eth5' === ($new[0]['msInterface'] ?? ''), $fails, $checks);

// ---- the deploy policy on a retry (#2429) ------------------------------------
// A retry makes a new session, and its sender reads the image from the
// session group's master. Under Require Verified that master needs a verified
// copy, and a refusal comes before anything is canceled or written. Group 4's
// master is node 6.
$fixtureResponder = $db->responder;
$GLOBALS['verifiedRows'] = [];
$db->responder = function ($sql, $params) use ($fixtureResponder) {
    if (false === strpos($sql, 'imageVerifications')) {
        return $fixtureResponder($sql, $params);
    }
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
$GLOBALS['mcSessions'] = sessionRows(4);
$setPolicy('require');
$inserts = [];
$updates = [];
$error = '';
try {
    (new PlannedSession(90))->retryHosts([1, 2], 'tester');
} catch (\Exception $e) {
    $error = $e->getMessage();
}
check('require: a retry whose session master has no verified copy is refused (got: ' . $error . ')', false !== strpos($error, 'on master node node6 is not verified (Not Verified)') && false !== strpos($error, 'multicast session'), $fails, $checks);
check('require: the refused retry writes nothing and cancels nothing', [] === insertedRows('multicastSessions') && [] === $GLOBALS['updates'], $fails, $checks);
// The user may not see node 6 (#4647): the same refusal without the names,
// and the names in the fault log. There is no log directory, so that is PHP's.
$oldUser = FogTestHarness::getStatic('FOGBase', 'FOGUser');
FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', 2)->set('name', 'limited'));
FogTestHarness::setStatic('Authorization', '_permCache', [2 => ['task.*']]);
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) {
        if (2 === $arguments['userID'] && 'storagenode' === $arguments['node'] && 6 === $arguments['id']) {
            $arguments['allowed'] = false;
        }
    }
);
$log = tempnam(sys_get_temp_dir(), 'msog');
$oldLog = ini_set('error_log', $log);
$GLOBALS['mcSessions'] = sessionRows(4);
$inserts = [];
$updates = [];
$hidden = '';
try {
    (new PlannedSession(90))->retryHosts([1, 2], 'tester');
} catch (\Exception $e) {
    $hidden = $e->getMessage();
}
ini_set('error_log', (string)$oldLog);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $oldUser);
$logged = (string)file_get_contents($log);
unlink($log);
check('require: a retry with a hidden session master names nothing (got: ' . $hidden . ')', 'The image is not verified on the master node of the storage group; the multicast session is refused (policy Require Verified)' === $hidden, $fails, $checks);
check('require: the fault log has the names (got: ' . $logged . ')', '' !== $error && false !== strpos($logged, $error), $fails, $checks);
check('require: that refused retry writes nothing and cancels nothing', [] === insertedRows('multicastSessions') && [] === $GLOBALS['updates'], $fails, $checks);
// Node 6 verified for generation 3: the retry goes ahead.
$GLOBALS['verifiedRows'] = [6 => 3];
$GLOBALS['mcSessions'] = sessionRows(4);
$inserts = [];
$error = '';
try {
    (new PlannedSession(90))->retryHosts([1, 2], 'tester');
} catch (\Exception $e) {
    $error = $e->getMessage();
}
check('require: with a verified master the retry makes its session (got: ' . $error . ')', '' === $error && 1 === count(insertedRows('multicastSessions')), $fails, $checks);
$setPolicy('off');
$GLOBALS['verifiedRows'] = [];
$GLOBALS['mcSessions'] = sessionRows(4);
$inserts = [];
$error = '';
try {
    (new PlannedSession(90))->retryHosts([1, 2], 'tester');
} catch (\Exception $e) {
    $error = $e->getMessage();
}
check('off: an unverified master retries as before (got: ' . $error . ')', '' === $error && 1 === count(insertedRows('multicastSessions')), $fails, $checks);

// ---- source pins -----------------------------------------------------------
$root = dirname(__DIR__) . '/packages/web/src';
$taskSrc = file_get_contents($root . '/Service/MulticastTask.php');
$sessionSrc = file_get_contents($root . '/Items/MulticastSession.php');
check('getBitrate() and getHelloInterval() read the session\'s master', 2 === preg_match_all('/return \$this->_senderMaster\(\)->get\(\'(bitrate|helloInterval)\'\);/', $taskSrc), $fails, $checks);
check('the sender master is the session\'s group', 1 === preg_match('/new StorageGroup\(\s+\$this->_MultiSess->get\(\'storagegroupID\'\)\s+\)/', $taskSrc), $fails, $checks);
check('retryHosts() starts from the session\'s group', 1 === preg_match('/\$StorageGroup = new StorageGroup\(\$this->get\(\'storagegroupID\'\)\);/', $sessionSrc), $fails, $checks);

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
