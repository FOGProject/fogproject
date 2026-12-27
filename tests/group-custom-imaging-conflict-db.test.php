<?php
/**
 * A group task and a multicast retry see a task of a custom imaging type
 * (#3809).
 *
 * THE BUG. The busy lists asked for the shipped type ids only. A task type
 * that an administrator made, with `type=up` or `type=down` in its Kernel
 * Arguments, was in none of them. So a group Deploy gave a host that ran such
 * a task a second imaging task, with no question. The retry list also counted
 * only a Deploy and a Multi-Cast as a later deploy that completed.
 *
 *  1. The group task form: 409, "exclude" and "replace".
 *  2. The REST route: the skip and `conflicts: "replace"`, and a capture.
 *  3. The retry: a busy host is left out.
 *  4. The retry: a host that a later deploy completed is not offered.
 *
 * Each case also runs with shipped types, which must do what they did before.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 * FOG_TEST_SERIAL: the multicast case takes the server-wide port lock.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/group-custom-imaging-conflict-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\MulticastSession;
use FOG\Pages\GroupManagement;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP group custom imaging conflict DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

FogTestHarness::boot('group-custom-imaging-conflict');
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the REST cases did not run');
    $t->skip('no php-cgi binary');
}
$db = wsafeSetup();
$pdo = efdConnect($db);
// The seed rows name only the columns the test reads.
$pdo->exec("SET SESSION sql_mode = ''");
efdBind($pdo, $db);

/** The answer of the page. An Error, because the page catches an Exception. */
class GciSent extends \Error
{
}
/** The real page, with the auth gate off and the answer captured. */
class GciGroupPage extends GroupManagement
{
    public static function checkAuthAndCSRF()
    {
    }
    protected static function jsonSend($code, $body)
    {
        throw new GciSent((string)$body, (int)$code);
    }
}

/** The master node lookup asks whether the node answers: yes. */
class GciAlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new GciAlwaysOnline());
FogTestHarness::setStatic('FOGBase', 'ajax', true);

foreach ([
    'imageTypes (imageTypeID, imageTypeName, imageTypeValue)' => "(1, 'Single Disk', 'n')",
    'imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue)' => "(1, 'All', 'all')",
    'images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled)'
        => "(1, 'gci-img', 'gci', 1, 1, 1, '1')",
    'nfsGroups (ngID, ngName)' => "(1, 'gci')",
    'imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary)' => "(1, 1, '1')",
    'nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmIsMasterNode, ngmIsEnabled, ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass, ngmMaxClients)'
        => "(1, 'gci', 1, '1', '1', '127.0.0.1', '/images', '/images', 'fog', 'x', 10)",
    'taskStates (tsID, tsName)' => "(1, 'Queued'), (2, 'Checked In'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled'), (6, 'Failed')",
    // 101 to 104 are custom types. 103 is no imaging type.
    'taskTypes (ttID, ttName, ttIcon, ttType, ttIsAccess, ttKernelArgs)'
        => "(1, 'Deploy', 'i', 'fog', 'both', 'type=down'),"
        . " (2, 'Capture', 'i', 'fog', 'host', 'type=up'),"
        . " (8, 'Multi-Cast', 'i', 'fog', 'group', 'type=down mc=yes'),"
        . " (10, 'Inventory', 'i', 'fog', 'both', 'mode=autoreg'),"
        . " (12, 'All Snapins', 'i', 'fog', 'both', ''),"
        . " (15, 'Deploy - Debug', 'i', 'fog', 'host', 'type=down mode=debug'),"
        . " (16, 'Capture - Debug', 'i', 'fog', 'host', 'type=up mode=debug'),"
        . " (17, 'Deploy - No Snapins', 'i', 'fog', 'both', 'type=down'),"
        . " (28, 'Disk Diagnostics', 'i', 'fog', 'both', 'mode=diskdiag'),"
        . " (101, 'My capture', 'i', 'fog', 'both', 'type=up my=arg'),"
        . " (102, 'My deploy', 'i', 'fog', 'both', 'type=down my=arg'),"
        . " (103, 'My tool', 'i', 'fog', 'both', 'mode=tool'),"
        . " (104, 'My multicast', 'i', 'fog', 'both', 'type=down mc=yes my=arg')",
    'hosts (hostID, hostName, hostImage, hostPending)' => "(1, 'gci-1', 1, '0'), (2, 'gci-2', 1, '0'), (3, 'gci-3', 1, '0')",
    '`groups` (groupID, groupName)' => "(1, 'gci'), (2, 'gci-one')",
    'groupMembers (gmHostID, gmGroupID)' => '(1, 1), (2, 1), (1, 2)',
    // Every host was canceled in this multicast, by tasks 1 to 3 below.
    'multicastSessions (msID, msName, msState, msImage, msNFSGroupID, msSessClients)' => "(1, 'gci', 5, 1, 1, 3)",
] as $into => $values) {
    $pdo->exec("INSERT INTO $into VALUES $values");
}

/**
 * Leaves the tasks of the old multicast (1 to 3), and task 50 of host 1.
 */
$tasks = static function ($type, $state) use ($pdo) {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec('DELETE FROM `multicastSessions` WHERE `msID` > 1');
    $pdo->exec('DELETE FROM `multicastSessionsAssoc`');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskMulticastSessionID`)'
        . " VALUES (1, 1, 5, 8, 1, 1), (2, 2, 5, 8, 1, 1), (3, 3, 5, 8, 1, 1), (50, 1, $state, $type, 1, NULL)"
    );
};
/** The state of task 50, and the hosts that got a new task. */
$now = static function () use ($pdo) {
    $state = $pdo->query('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 50')->fetchColumn();
    $new = $pdo->query('SELECT `taskHostID` FROM `tasks` WHERE `taskID` > 50 ORDER BY `taskHostID`')->fetchAll(\PDO::FETCH_COLUMN);
    return $state . ' ' . implode(',', $new);
};
/** Posts the task form of group 1. */
$form = static function ($type, $choice = null) {
    $post = ['scheduleType' => 'instant', 'image' => '1'];
    if (null !== $choice) {
        $post['conflicts'] = $choice;
    }
    efdRequest('group', '', $post);
    $GLOBALS['sub'] = 'deploy';
    $GLOBALS['type'] = $type;
    try {
        (new GciGroupPage())->deployPost();
    } catch (GciSent $sent) {
        return [$sent->getCode(), (array)json_decode($sent->getMessage(), true)];
    }
    return [0, []];
};
/** Starts a task of a group over REST. */
$rest = static function ($group, array $body) use ($db) {
    $got = wsafeRequest(__FILE__, $db, 'POST', "/fog/api/v1/group/$group/task", (string)json_encode($body + ['wol' => 0]));
    return $got['status'] . ' ' . substr((string)$got['body'], 0, 300);
};

$busy = [
    1 => 'a Deploy',
    10 => 'an Inventory',
    101 => 'a custom type=up',
    102 => 'a custom type=down',
    104 => 'a custom mc=yes'
];

// ---------------------------------------------------- 1. The group task form
// $held, not $type: the page reads the global $type, and $form() sets it.

foreach ($busy as $held => $what) {
    $tasks($held, 1);
    list($status, $body) = $form(1);
    $t->check("form: $what on a member asks (got $status " . json_encode($body) . ')', 409 === $status);
    $t->check(
        "form: the question names the host and the task of $what",
        [[50, 1, 'gci-1', true]] === array_map(
            static function ($row) {
                return [$row['taskID'], $row['hostID'], $row['hostName'], $row['cancelable']];
            },
            $body['conflicts'] ?? []
        )
    );
    $t->check("form: and it writes nothing: {$now()}", '1 ' === $now());

    list($status) = $form(1, 'exclude');
    $t->check("form: exclude leaves out the host with $what (got $status, {$now()})", 201 === $status && '1 2' === $now());

    $tasks($held, 1);
    list($status) = $form(1, 'replace');
    $t->check("form: replace cancels $what that is queued (got $status, {$now()})", 201 === $status && '5 1,2' === $now());

    foreach ([2 => 'checked in', 3 => 'in progress'] as $state => $word) {
        $tasks($held, $state);
        list($status) = $form(1, 'replace');
        $t->check(
            "form: replace keeps $what that is $word (got $status, {$now()})",
            201 === $status && "$state 2" === $now()
        );
    }
}
// The multicast arm has its own call of the cancel.
$tasks(102, 1);
list($status, $body) = $form(8, 'replace');
$t->check("form: a Multi-Cast replaces it too (got $status " . json_encode($body) . ", {$now()})", 201 === $status && '5 1,2' === $now());
// A task that no list has keeps nobody out, as before.
foreach ([103 => 'a custom type that is no imaging', 28 => 'a Disk Diagnostics'] as $held => $what) {
    $tasks($held, 1);
    list($status) = $form(1);
    $t->check("form: $what on a member asks nothing (got $status, {$now()})", 201 === $status && '1 1,2' === $now());
}

// --------------------------------------------------------- 2. The REST route

foreach ($busy as $held => $what) {
    $tasks($held, 1);
    $got = $rest(1, ['taskTypeID' => 1]);
    $t->check("REST: the host with $what is skipped (got $got, {$now()})", 0 === strpos($got, '201') && '1 2' === $now());

    $tasks($held, 1);
    $got = $rest(1, ['taskTypeID' => 1, 'conflicts' => 'replace']);
    $t->check("REST: replace cancels $what that is queued (got $got, {$now()})", 0 === strpos($got, '201') && '5 1,2' === $now());

    $tasks($held, 3);
    $got = $rest(1, ['taskTypeID' => 1, 'conflicts' => 'replace']);
    $t->check("REST: replace keeps $what that runs (got $got, {$now()})", 0 === strpos($got, '201') && '3 2' === $now());

    // Group 2 holds host 1 only: a capture takes one host.
    $tasks($held, 1);
    $got = $rest(2, ['taskTypeID' => 2]);
    $t->check(
        "REST: a group capture of the host with $what is refused (got $got, {$now()})",
        0 !== strpos($got, '2') && '1 ' === $now()
    );
}
$tasks(103, 1);
$got = $rest(1, ['taskTypeID' => 1]);
$t->check("REST: a custom type that is no imaging skips nobody (got $got, {$now()})", '1 1,2' === $now());

// ----------------------------------------------- 3. A retry with a busy host

foreach ($busy as $held => $what) {
    foreach ([1, 3] as $state) {
        $tasks($held, $state);
        $plan = (new MulticastSession(1))->retryPlan([1, 2, 3]);
        $t->check(
            "retry: the host with $what in state $state is left out: " . json_encode($plan),
            [2, 3] === $plan['hostIDs'] && ['gci-1'] === $plan['leftOut']
        );
    }
}
foreach ([103 => 'a custom type that is no imaging', 28 => 'a Disk Diagnostics'] as $held => $what) {
    $tasks($held, 1);
    $plan = (new MulticastSession(1))->retryPlan([1, 2, 3]);
    $t->check("retry: the host with $what is kept: " . json_encode($plan), [1, 2, 3] === $plan['hostIDs']);
}

// ------------------------------------- 4. A retry after a completed deploy

foreach ([
    1 => true, 8 => true, 15 => true, 17 => true, 102 => true, 104 => true,
    2 => false, 10 => false, 16 => false, 101 => false, 103 => false
] as $held => $done) {
    $tasks($held, 4);
    $offered = array_column((new MulticastSession(1))->retryCandidates(), 'hostID');
    $t->check(
        "retry: a completed task of type $held " . ($done ? 'takes the host off the list' : 'leaves the host on the list')
        . ': ' . json_encode($offered),
        ($done ? [2, 3] : [1, 2, 3]) === $offered
    );
}
// An earlier deploy does not count: the multicast failed after it.
$tasks(102, 4);
$pdo->exec('UPDATE `tasks` SET `taskID` = 60 WHERE `taskID` = 1');
$offered = array_column((new MulticastSession(1))->retryCandidates(), 'hostID');
$t->check('retry: a custom deploy from before the multicast does not count: ' . json_encode($offered), [1, 2, 3] === $offered);

$t->finish();
