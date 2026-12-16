<?php
/**
 * The daemon claim rule for a multicast session sent by a site node (#2892
 * phase 1, slice S1).
 *
 * THE RULE. getAllMulticastTasks() used to stop at "not a master", so only
 * the master of a group listed (and sent) its sessions. Now a session with
 * msNodeID set is the listed by that node, master or not, in any group. The
 * group's sessions with no node and no parent are the master's, as before. A
 * split child whose node was deleted (msNodeID NULL, msParentID set) belongs
 * to no node: the master never sends it.
 *
 * Also pinned here:
 *  - MulticastManager::_senderNodes() adds a local site node to today's
 *    masters, after checkIfNodeMaster() ran its hook;
 *  - checkIfNodeMaster() itself is unchanged, so FOGReplicator and the other
 *    daemons still refuse a site node;
 *  - a child's command line has no --mcast-rdv-address, and its bitrate is
 *    the site node's;
 *  - a task moved to a child is dropped from the parent's known list.
 *
 * Drives the real methods against the fake database of
 * tests/lib/two-group-fixture.php. The atomic claim is tested on a real
 * database in tests/multicast-site-claim-db.test.php.
 *
 * World (from the fixture): node 5 master of group 3, node 6 master of group
 * 4, node 7 a non-master member of group 4. Image 7 lives under "win".
 *
 * Usage: php tests/multicast-site-claim.test.php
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

use FOG\Service\MulticastManager;
use FOG\Service\MulticastTask;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-site-claim');
$db = FogTestHarness::fakeDb();
require __DIR__ . '/lib/two-group-fixture.php';

$t = new FogChecks();
defined('UDPSENDERPATH') || define('UDPSENDERPATH', '/usr/local/sbin/udp-sender');

// The image directory the sessions name, under a root of this run's own.
$root = sys_get_temp_dir() . '/fog-mcsite-' . getmypid();
mkdir($root . '/win', 0777, true);
file_put_contents($root . '/win/d1p1.img', 'x');
register_shutdown_function(function () use ($root) {
    @unlink($root . '/win/d1p1.img');
    @rmdir($root . '/win');
    @rmdir($root);
});

// outall() writes the daemon log: give it a file of this run's own.
MulticastTask::$log = $root . '/multicast.log';
register_shutdown_function(function () use ($root) {
    @unlink($root . '/multicast.log');
});

// This machine holds the addresses of nodes 5, 6 and 7.
FogTestHarness::setStatic('FOGBase', 'ips', ['10.0.0.5', '10.0.0.6', '10.0.0.7']);

/**
 * One session row. The default is a session of group 4 with one host.
 *
 * @param int   $id     The session id.
 * @param array $values Columns to override.
 *
 * @return array
 */
function siteSession($id, array $values = [])
{
    return row('MulticastSession', array_merge([
        'msID' => $id, 'msName' => 's' . $id, 'msImage' => 7,
        'msBasePort' => 63100 + 2 * $id, 'msState' => 1,
        'msNFSGroupID' => 4, 'msShutdown' => 0, 'msFamily' => 0,
        'msLogPath' => 'win', 'msSessClients' => 0, 'msIsDD' => 1
    ], $values));
}

// Each session has one task, so no session is "empty".
$fixture['multicastSessionsAssoc'] = [];
foreach ([10, 11, 12, 13, 14] as $i => $id) {
    $fixture['multicastSessionsAssoc'][] = row(
        'MulticastSessionAssociation',
        ['msaID' => $i + 1, 'msID' => $id, 'tID' => 100 + $id]
    );
}

/**
 * The ids of the sessions a node lists.
 *
 * @param int $nodeID The node.
 *
 * @return array
 */
function listed($nodeID)
{
    global $root;
    $tasks = MulticastTask::getAllMulticastTasks($root, $nodeID, [1]) ?: [];
    $ids = [];
    foreach ($tasks as $task) {
        $ids[] = (int)$task->getID();
    }
    sort($ids);
    return $ids;
}

// Session 10: no node, no parent (the master's, as today).
// Session 11: a child pinned to site node 7, split from session 10.
// Session 12: a child whose node was deleted (msNodeID NULL, msParentID 10).
// Session 13: pinned to node 7 but filed in group 3 (a node in another group).
$GLOBALS['mcSessions'] = [
    siteSession(10),
    siteSession(11, ['msNodeID' => 7, 'msParentID' => 10]),
    siteSession(12, ['msParentID' => 10]),
    siteSession(13, ['msNodeID' => 7, 'msNFSGroupID' => 3]),
];

$t->check(
    'the site node 7 lists its own children, in any group: ' . json_encode(listed(7)),
    [11, 13] === listed(7)
);
$t->check(
    'the master of group 4 lists the session with no node and no parent, and no child: ' . json_encode(listed(6)),
    [10] === listed(6)
);
$t->check(
    'the master of group 4 lists no child whose node became NULL (12)',
    !in_array(12, listed(6), true)
);
$t->check(
    'the master of group 3 lists nothing: session 13 is pinned to node 7: ' . json_encode(listed(5)),
    [] === listed(5)
);

// Location promotes node 7: the CHECK_NODE_MASTER hook marks it a master. It
// then lists the group's sessions with no node, as a master does, and its own
// children as well.
$GLOBALS['promote'] = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'CHECK_NODE_MASTER',
    function (array $args) {
        if (in_array((int)$args['StorageNode']->id, $GLOBALS['promote'], true)) {
            $args['StorageNode']->isMaster = 1;
        }
    }
);
$GLOBALS['promote'] = [7];
$t->check(
    'a node Location promoted lists the group\'s unpinned session as today, plus its children: ' . json_encode(listed(7)),
    [10, 11, 13] === listed(7)
);
$GLOBALS['promote'] = [];

// A disabled site node lists nothing: only an enabled node sends.
$GLOBALS['disabledNodes'] = [7];
$t->check(
    'a disabled site node lists nothing: ' . json_encode(listed(7)),
    [] === listed(7)
);
$GLOBALS['disabledNodes'] = [];

// A session whose image directory is missing on the node is skipped, and the
// log names the session, its id and the path that was checked (#2892 C1).
$sessionsBefore = $GLOBALS['mcSessions'];
$GLOBALS['mcSessions'][] = siteSession(14, ['msLogPath' => 'nosuchdir']);
file_put_contents(MulticastTask::$log, '');
$skipped = listed(6);
$logText = (string)file_get_contents(MulticastTask::$log);
$t->check(
    'a session with no image path is not listed: ' . json_encode($skipped),
    !in_array(14, $skipped, true)
);
$t->check(
    'and its log line names the session id, its name and the path checked',
    false !== strpos($logText, 'Session 14 (s14)')
    && false !== strpos($logText, $root . '/nosuchdir')
);
$GLOBALS['mcSessions'] = $sessionsBefore;

// A session with no task and no size is canceled as empty -- but not in its
// first NEW_SESSION_GRACE seconds. Host::createImagePackage() saves the
// session before its task joins it, and a cancel in that gap strands the task.
FogTestHarness::setStatic('StorageEpoch', '_row', [
    'seBoundary' => '2025-01-01 00:00:00', 'seZone' => 'Europe/Berlin'
]);
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'Europe/Berlin');
\FOG\Base\FOGBase::forgetDisplayPreferences();
$justCreated = new \ReflectionMethod(MulticastTask::class, '_justCreated');
if (PHP_VERSION_ID < 80100) {
    $justCreated->setAccessible(true);
}
$now = 1800000000;
foreach ([-1 => false, 0 => true, 59 => true, 60 => false, 61 => false] as $age => $inGrace) {
    $t->check(
        "grace decision at age $age seconds",
        $inGrace === $justCreated->invoke(null, gmdate('Y-m-d H:i:s', $now - $age), $now)
    );
}
foreach ([
    'missing' => null,
    'empty' => '',
    'malformed' => 'not a date',
    'relative' => 'now',
    'zero' => '0000-00-00 00:00:00',
    'calendar rollover' => '2025-02-30 12:00:00',
] as $label => $invalidStart) {
    $t->check("$label start gets no new-session grace", false === $justCreated->invoke(null, $invalidStart, $now));
}
$at = function ($secondsAgo) {
    return \FOG\Base\FOGBase::niceDate()
        ->modify('-' . (int)$secondsAgo . ' seconds')
        ->format('Y-m-d H:i:s');
};
foreach ([
    'a session made 5 seconds ago with no task yet is left alone' => [5, false],
    'a session with no task made 2 minutes ago is canceled as empty' => [120, true],
] as $label => [$ago, $canceled]) {
    $GLOBALS['mcSessions'] = [siteSession(15, ['msStartDateTime' => $at($ago)])];
    file_put_contents(MulticastTask::$log, '');
    $listed = listed(6);
    $logged = false !== strpos(
        (string)file_get_contents(MulticastTask::$log),
        'no associated Tasks'
    );
    $t->check($label, [] === $listed && $canceled === $logged);
}
$GLOBALS['mcSessions'] = $sessionsBefore;

// ---- the command line of a child -------------------------------------------
$setSettings = function (array $values) {
    $cache = [];
    foreach ($values as $key => $value) {
        $cache[$key] = ['value' => (string)$value, 'ts' => time()];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
$setSettings([
    'FOG_MULTICAST_RENDEZVOUS' => '239.1.1.1',
    'FOG_MULTICAST_ADDRESS' => '',
    'FOG_MULTICAST_DUPLEX' => '--full-duplex',
    'FOG_MULTICAST_MAX_SESSIONS' => '0',
    'FOG_UDPCAST_MAXWAIT' => '10'
]);
$byID = function (array $tasks, $id) {
    foreach ($tasks as $task) {
        if ((int)$task->getID() === $id) {
            return $task;
        }
    }
    return null;
};
// Session 10 (the master's) keeps the rendezvous address.
$masterTask = $byID(MulticastTask::getAllMulticastTasks($root, 6, [1]) ?: [], 10);
$childTask = $byID(MulticastTask::getAllMulticastTasks($root, 7, [1]) ?: [], 11);
$t->check('the fixture lists a master task and a child task', null !== $masterTask && null !== $childTask);
if ($masterTask && $childTask) {
    $masterCmd = $masterTask->getCMD();
    $childCmd = $childTask->getCMD();
    $t->check(
        'the master session keeps --mcast-rdv-address: ' . $masterCmd,
        false !== strpos($masterCmd, '--mcast-rdv-address 239.1.1.1')
    );
    $t->check(
        'a child has no --mcast-rdv-address: ' . $childCmd,
        false !== strpos($childCmd, UDPSENDERPATH)
        && false === strpos($childCmd, '--mcast-rdv-address')
    );
    $t->check(
        'the master session sends at node 6\'s bitrate (rate6)',
        'rate6' === (string)$masterTask->getBitrate()
    );
    $t->check(
        'a child sends at the site node\'s bitrate (rate7), and hello interval',
        'rate7' === (string)$childTask->getBitrate() && 107 === (int)$childTask->getHelloInterval()
    );
    // A site node disabled after the task was built is not the sender's
    // node: the bitrate falls back to the group master's, as every other
    // reader of siteNode() does (#2892 D1).
    $GLOBALS['disabledNodes'] = [7];
    $t->check(
        'a disabled site node is not used for the child\'s bitrate (rate6, the master\'s)',
        'rate6' === (string)$childTask->getBitrate()
    );
    $GLOBALS['disabledNodes'] = [];
    // S3: a child's sender is launched for the family, the parent's hosts and
    // every child's (tasks 110, 111 and 112 here), not for its own one host.
    $t->check(
        'a child\'s --min-receivers is the family\'s three hosts, the master\'s is its own one: '
        . $childTask->getClientCount() . '/' . $masterTask->getClientCount(),
        3 === (int)$childTask->getClientCount()
        && 1 === (int)$masterTask->getClientCount()
        && false !== strpos($childCmd, '--min-receivers 3')
    );
}

// ---- a moved task is dropped from the parent --------------------------------
// Task 111 moved to child 11 (its link names 11). Task 110 is still in 10.
// Task 113 has no link (an old task) and stays.
$GLOBALS['activeTasks'] = [
    row('Task', ['taskID' => 110, 'taskMulticastSessionID' => 10]),
    row('Task', ['taskID' => 111, 'taskMulticastSessionID' => 11]),
    row('Task', ['taskID' => 113, 'taskMulticastSessionID' => 0]),
];
$moved = MulticastManager::movedTaskIDs([110, 111, 113], 10);
$t->check(
    'a task linked to another session is dropped from the parent, others stay: ' . json_encode($moved),
    [111] === array_map('intval', $moved)
);
$t->check(
    'an empty id list drops nothing, and runs no query',
    [] === MulticastManager::movedTaskIDs([], 10)
);

// ---- the sender nodes of the manager ---------------------------------------
/**
 * The manager, built without its constructor, with the nodes of this run.
 */
class SiteManagerProbe extends MulticastManager
{
    public function __construct()
    {
    }
    /**
     * The ids _senderNodes() answers, or "none" when it throws.
     *
     * @return array|string
     */
    public function senders()
    {
        $method = new \ReflectionMethod(MulticastManager::class, '_senderNodes');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        try {
            $ids = array_map(function ($n) {
                return (int)$n->id;
            }, $method->invoke($this));
        } catch (\Exception $e) {
            return 'none';
        }
        sort($ids);
        return $ids;
    }
    /**
     * The ids checkIfNodeMaster() answers: the unchanged method.
     *
     * @return array|string
     */
    public function masters()
    {
        try {
            $ids = array_map(function ($n) {
                return (int)$n->id;
            }, $this->checkIfNodeMaster());
        } catch (\Exception $e) {
            return 'none';
        }
        sort($ids);
        return $ids;
    }
}
$probe = new SiteManagerProbe();

// Active session 11 is pinned to node 7.
$GLOBALS['mcSessions'] = [
    siteSession(10),
    siteSession(11, ['msNodeID' => 7, 'msParentID' => 10]),
];
$t->check(
    'checkIfNodeMaster() answers the masters only: ' . json_encode($probe->masters()),
    [5, 6] === $probe->masters()
);
$t->check(
    'the sender nodes are the masters plus the site node of an active session: ' . json_encode($probe->senders()),
    [5, 6, 7] === $probe->senders()
);

// No session pinned to node 7: it is not a sender, and a non-local node never is.
$GLOBALS['mcSessions'] = [siteSession(10)];
$t->check(
    'with no session on node 7, it is not a sender node: ' . json_encode($probe->senders()),
    [5, 6] === $probe->senders()
);

// A node that is the recorded sender of any session still gets its cleanup.
$GLOBALS['mcSessions'] = [siteSession(10, ['msSenderNode' => 7, 'msSenderPID' => 4242, 'msState' => 3])];
$t->check(
    'the recorded sender node 7 is listed for orphan cleanup: ' . json_encode($probe->senders()),
    [5, 6, 7] === $probe->senders()
);

// Only a site node here, no master: the machine still sends.
FogTestHarness::setStatic('FOGBase', 'ips', ['10.0.0.7']);
$GLOBALS['mcSessions'] = [siteSession(11, ['msNodeID' => 7, 'msParentID' => 10])];
$t->check(
    'a machine with only a site node: checkIfNodeMaster() refuses it, _senderNodes() lists it',
    'none' === $probe->masters() && [7] === $probe->senders()
);
// And with no session at all: the same "not the master node" refusal.
$GLOBALS['mcSessions'] = [];
$t->check(
    'a machine with only a non-master node and no session sends nothing',
    'none' === $probe->senders()
);
// FOGReplicator's own call is checkIfNodeMaster(): it must never return node 7.
$t->check(
    'the replicator\'s check still refuses the site node',
    'none' === $probe->masters()
);
$replicator = file_get_contents(dirname(__DIR__) . '/packages/web/src/Service/FOGReplicator.php');
$t->check(
    'FOGReplicator calls checkIfNodeMaster(), not the sender list',
    false !== strpos($replicator, 'checkIfNodeMaster()') && false === strpos($replicator, '_senderNodes')
);

$t->finish();
