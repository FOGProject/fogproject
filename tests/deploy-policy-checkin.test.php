<?php
/**
 * The deploy policy at the hand-offs behind a task (#2429): check-in and the
 * multicast sender.
 *
 * FOS reads a refusal at check-in as the text TaskQueue::checkIn() prints, the
 * channel "No nodes available" and "No open slots" already use. The real
 * TaskQueue::checkIn() and the real DeployPolicy run here, over a fake
 * database that holds the verification rows. The node and group are cut-down
 * stand-ins, as in tests/forced-checkin-keeps-boot-node.test.php; the group's
 * pick calls the real DeployPolicy::filterCandidates() and the real refusal
 * message.
 *
 *  1. An unforced task whose stored node is unverified is refused under
 *     Require Verified, before the slot wait, and is not started. FOS mounted
 *     that node at PXE boot, so a check-in pick would not reach it: the host
 *     retries, and a Verify can clear the refusal.
 *  2. A verified stored node starts. Warn starts an unverified one. Off
 *     starts it and runs no verification query.
 *  3. A FORCED task is held to the same rule: FOS has mounted its boot node
 *     too, so an unverified boot node is refused, not re-picked. A pick runs
 *     only when no boot node is recorded, and it takes a verified node or
 *     refuses.
 *  4. Warn writes one line for a deploy, at the point the task starts: not
 *     while it waits for a slot, and not twice for one task.
 *  5. MulticastManager refuses to start a sender whose node has no verified
 *     copy of the session's image, and starts one that has. Warn writes one
 *     line for each session. Off loads nothing and runs no query.
 *
 * Usage: php tests/deploy-policy-checkin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

// Uniquely named stubs, aliased onto the real names below. Declaring
// FOG\Items\StorageNode here would give PHPStan's tests pass a second one
// beside the other tests' stubs.
namespace {
    /**
     * A node, valid when the scenario lists its id.
     */
    class PolicyNode
    {
        /** @var array ids that exist */
        public static $exists = [];
        /** @var int the slots in use on every node */
        public static $usedSlots = 0;
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $id = in_array((int)$id, self::$exists, true) ? (int)$id : 0;
            $this->_data = [
                'id' => $id,
                'name' => 'Node' . $id,
                'maxClients' => 1,
            ];
        }
        public function getUsedSlotCount()
        {
            return self::$usedSlots;
        }
        public function getNodeFailure($Host)
        {
            return false;
        }
        public function isValid()
        {
            return $this->_data['id'] > 0;
        }
        public function get($key = '')
        {
            return $this->_data[$key] ?? '';
        }
        public function set($key, $value)
        {
            $this->_data[$key] = $value;
            return $this;
        }
    }
    /**
     * A group whose pick follows StorageGroup::getOptimalStorageNode(): it
     * filters with the real DeployPolicy and refuses with its real message.
     */
    class PolicyGroup
    {
        /** @var array group id => enabled node ids */
        public static $enabled = [];
        /** @var array the image ids the pick was asked with */
        public static $asked = [];
        public static function resetAsked()
        {
            self::$asked = [];
        }
        public static function asked()
        {
            return self::$asked;
        }
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $this->_data = [
                'id' => (int)$id,
                'name' => 'Group' . (int)$id,
                'enablednodes' => self::$enabled[(int)$id] ?? [],
            ];
        }
        public function get($key = '')
        {
            return $this->_data[$key] ?? '';
        }
        public function hasEnabledNode(int $nodeID): bool
        {
            return in_array(
                $nodeID,
                array_map('intval', (array)$this->_data['enablednodes']),
                true
            );
        }
        /**
         * Runs the REAL StorageGroup::getOptimalStorageNode(), lifted into
         * FOG\PolicyLift\LiftedGroup below, so the filter-and-throw wiring
         * under test is the source's own and not a copy.
         */
        public function getOptimalStorageNode($imageID = null)
        {
            self::$asked[] = $imageID;
            $lifted = new \FOG\PolicyLift\LiftedGroup(
                (string)$this->_data['name'],
                (array)$this->_data['enablednodes']
            );
            return new PolicyNode($lifted->getOptimalStorageNode($imageID)->get('id'));
        }
        public function getMasterStorageNode()
        {
            return $this->getOptimalStorageNode();
        }
    }
}

namespace {
    use FOG\Items\Image;
    use FOG\Items\Task;
    use FOG\Util\DeployPolicy;

    require __DIR__ . '/lib/fog-test-harness.php';
    require __DIR__ . '/lib/verify-rows.php';

    class_alias(PolicyNode::class, 'FOG\\Items\\StorageNode');
    class_alias(PolicyGroup::class, 'FOG\\Items\\StorageGroup');

    \FogTestHarness::boot('deploy-policy-checkin');
    $db = \FogTestHarness::fakeDb();

    // The real StorageGroup::getOptimalStorageNode() and deployNodeIDs(),
    // lifted into a group of their own, over a router stub that lists the ids
    // it is asked for. The real DeployPolicy and DeployRefused are the ones in
    // the source's own `use` lines. Only the probe, the load and the hook are
    // stubbed: every node answers, every load is 0, so the pick is the first
    // candidate the policy leaves.
    eval(
        'namespace FOG\\PolicyLift;'
        . 'use FOG\\Exception\\DeployRefused;'
        . 'use FOG\\Util\\DeployPolicy;'
        . 'class Route {'
        . ' private static $_ids = [];'
        . ' public static function listem($c, $find = []) { self::$_ids = (array)$find["id"]; }'
        . ' public static function getData() {'
        . '  return json_encode(["data" => array_map(function ($i) { return ["id" => $i]; }, self::$_ids)]); }'
        . ' public static function getItem($c, $id) {'
        . '  return (object)["id" => $id, "online" => true, "isEnabled" => 1, "maxClients" => 10]; }'
        . '}'
        . 'class StorageNode {'
        . ' private $_id;'
        . ' public function __construct($id) { $this->_id = $id; }'
        . ' public function getClientLoad() { return 0; }'
        . ' public function isValid() { return $this->_id > 0; }'
        . ' public function get($k = "") { return "id" === $k ? $this->_id : ""; }'
        . '}'
        . 'class StoragePaths { public static function servableNodes($i, $n) { return $n; } }'
        . 'class HookStub { public function processEvent($e, $a = []) {} }'
        . 'class LiftedGroup {'
        . ' public static $HookManager;'
        . ' private $_d;'
        . ' public function __construct($name, array $enabled) {'
        . '  $this->_d = ["name" => $name, "enablednodes" => $enabled, "allnodes" => $enabled]; }'
        . ' public function get($k = "") { return $this->_d[$k] ?? ""; }'
        . ' public static function storageNodeItem($id) { return Route::getItem("storagenode", $id); }'
        . ' public function _fallbackNode($ids, $why) { return $ids[0] ?? 0; }'
        . \FogTestHarness::liftMethod(
            dirname(__DIR__) . '/packages/web/src/Items/StorageGroup.php',
            'deployNodeIDs'
        )
        . \FogTestHarness::liftMethod(
            dirname(__DIR__) . '/packages/web/src/Items/StorageGroup.php',
            'getOptimalStorageNode'
        )
        . '}'
    );
    \FOG\PolicyLift\LiftedGroup::$HookManager = new \FOG\PolicyLift\HookStub();
    error_reporting(E_ERROR | E_PARSE);

    // The verification rows: node id => [state, generation]. The image is at
    // generation 3. Nodes 2 and 5 are verified; 4 is stale; 6 has no row.
    $rows = [
        2 => ['verified', 3],
        4 => ['verified', 2],
        5 => ['verified', 3],
    ];
    // A global, so PHPStan does not fold the count to its first value.
    $GLOBALS['verifyQueries'] = 0;
    $db->responder = function ($sql, $binds) use (&$rows) {
        if (false === strpos($sql, 'imageVerifications')) {
            return null;
        }
        $GLOBALS['verifyQueries']++;
        return verifyRowsForBinds($binds, $rows);
    };
    $setMode = function ($value) {
        \FogTestHarness::setStatic(
            'FOGBase',
            '_settingsCache',
            [DeployPolicy::SETTING => ['value' => $value, 'ts' => time()]]
        );
        \FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
        \FogTestHarness::setStatic('DeployPolicy', '_warned', []);
    };

    /**
     * A deploy task. Nothing here reads a database.
     */
    class PolicyTask extends Task
    {
        /** @var array fields */
        public $fields = [];
        /** @var bool the task's isForced flag */
        public $forced = false;
        /** @var bool whether the task was saved as started (not queued) */
        public $saved = false;
        /** @var array the stateID of each save, in order */
        public $savedStates = [];
        public function __construct()
        {
        }
        // As the real one: the task is checked in (stateID 2 here).
        public function taskCheckIn()
        {
            $this->fields['stateID'] = 2;
            return true;
        }
        public function isCapture($nums = false)
        {
            return false;
        }
        public function isMulticast($nums = false)
        {
            return false;
        }
        public function isForced()
        {
            return $this->forced;
        }
        // No task row to write the log line to: the line's scope is under test.
        public function isValid()
        {
            return false;
        }
        // A save back to queued (1) is a refusal putting the state back,
        // not a start.
        public function save()
        {
            $this->savedStates[] = $this->fields['stateID'] ?? null;
            if (1 !== ($this->fields['stateID'] ?? null)) {
                $this->saved = true;
            }
            return true;
        }
        /** @var bool whether another request ended the task (#3436) */
        public $ended = false;
        // No row to lock.
        public function saveLive(array $fields, ?callable $also = null)
        {
            if ($this->ended) {
                return false;
            }
            $this->fields = $fields + $this->fields;
            return $this->save();
        }
        public function getInFrontOfHostCount()
        {
            return 0;
        }
        public function get($key = '')
        {
            return $this->fields[$key] ?? '';
        }
        public function set($key, $value)
        {
            $this->fields[$key] = $value;
            return $this;
        }
    }

    /**
     * The image: id 7, in group 4.
     */
    class PolicyImage extends Image
    {
        /** @var int how many times a session asked for it */
        public static $loads = 0;
        public function __construct()
        {
            self::$loads++;
        }
        public function get($key = '')
        {
            $f = ['id' => 7, 'name' => 'win11', 'storagegroups' => [4]];
            return $f[$key] ?? '';
        }
        public function getStorageGroup()
        {
            return new PolicyGroup(4);
        }
    }

    /**
     * Runs the real TaskQueue::checkIn() and returns what it printed.
     *
     * @param PolicyTask $Task the task
     *
     * @return string
     */
    function policyCheckIn($Task)
    {
        $tq = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))
            ->newInstanceWithoutConstructor();
        foreach ([
            'Task' => $Task,
            'imagingTask' => true,
            'Image' => new PolicyImage(),
        ] as $name => $value) {
            $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
            $p->setAccessible(true);
            $p->setValue($tq, $value);
        }
        \FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
        ob_start();
        $tq->checkIn();
        return (string)ob_get_clean();
    }

    /**
     * A task of the given node, forced or not.
     *
     * @param int  $node   its stored node
     * @param bool $forced the isForced flag
     * @param int  $id     the task id
     *
     * @return PolicyTask
     */
    function taskOn($node, $forced, $id = 12)
    {
        $Task = new PolicyTask();
        $Task->fields = ['id' => $id, 'storagenodeID' => $node, 'storagegroupID' => 4, 'stateID' => 1];
        $Task->forced = $forced;
        return $Task;
    }

    /**
     * The scopes the Warn line was written for.
     *
     * @return array
     */
    function warnedScopes()
    {
        return array_keys(\FogTestHarness::getStatic('DeployPolicy', '_warned'));
    }

    PolicyNode::$exists = [2, 4, 5, 6];
    PolicyGroup::$enabled = [4 => [2, 4, 5, 6]];
    $t = new \FogChecks();

    // 1 and 2. The unforced task. The nodes have room (Max Clients 1, none
    // in use).
    $setMode('require');
    $Task = taskOn(4, false);
    $out = policyCheckIn($Task);
    $t->check(
        'require: a stale stored node is refused at check-in with the reason',
        false !== strpos($out, 'Image win11 on node Node4 is not verified (Stale)')
            && false !== strpos($out, '(policy Require Verified)')
    );
    $t->check('require: and the task does not start', false === $Task->saved);
    $t->check(
        'require: and it is put back to queued, so it holds no place in the node\'s line',
        [1] === $Task->savedStates && 1 === $Task->get('stateID')
    );
    // Canceled while the check ran: it stays canceled, and FOS is told.
    $Task = taskOn(4, false);
    $Task->ended = true;
    $out = policyCheckIn($Task);
    $t->check(
        "require: a refused task that was canceled is not put back (got: $out)",
        [] === $Task->savedStates && 0 === strpos($out, 'No Active Task found for Host')
    );
    // A task already waiting in line (checked in, 2) or already started (in
    // progress, 3) goes back to queued too, not to the state it came in with.
    foreach ([2, 3] as $arrived) {
        $Task = taskOn(4, false);
        $Task->fields['stateID'] = $arrived;
        policyCheckIn($Task);
        $t->check(
            "require: a refused task that arrived in state $arrived is put back to queued",
            [1] === $Task->savedStates && 1 === $Task->get('stateID')
        );
    }
    $Task = taskOn(6, false);
    $out = policyCheckIn($Task);
    $t->check(
        'require: a node with no row is refused too',
        false !== strpos($out, 'Node6 is not verified (Not Verified)') && false === $Task->saved
    );
    // The refusal comes before the slot wait: a full node does not hide it.
    PolicyNode::$usedSlots = 1;
    $Task = taskOn(4, false);
    $out = policyCheckIn($Task);
    $t->check(
        'require: an unverified node on a full node is refused, not told to wait',
        false !== strpos($out, 'is not verified') && false === strpos($out, 'No open slots')
    );
    PolicyNode::$usedSlots = 0;
    $Task = taskOn(5, false);
    $out = policyCheckIn($Task);
    $t->check(
        'require: a verified stored node starts',
        false === strpos($out, 'not verified') && true === $Task->saved
    );
    $setMode('warn');
    $Task = taskOn(4, false);
    $out = policyCheckIn($Task);
    $t->check(
        'warn: an unverified stored node starts',
        false === strpos($out, 'not verified') && true === $Task->saved
    );
    $setMode('off');
    $GLOBALS['verifyQueries'] = 0;
    $Task = taskOn(4, false);
    $out = policyCheckIn($Task);
    $t->check(
        'off: an unverified stored node starts and no verification query runs',
        false === strpos($out, 'not verified') && true === $Task->saved
            && 0 === $GLOBALS['verifyQueries']
    );

    // 3. The forced task. P1: the boot node FOS mounted is held to the rule.
    $setMode('require');
    PolicyGroup::resetAsked();
    $Task = taskOn(4, true);
    $out = policyCheckIn($Task);
    $t->check(
        'require: a forced task\'s unverified boot node is refused with the reason',
        false !== strpos($out, 'Image win11 on node Node4 is not verified (Stale)')
            && false === $Task->saved
    );
    $t->check(
        'require: and the forced task is put back to queued too',
        [1] === $Task->savedStates && 1 === $Task->get('stateID')
    );
    $t->check(
        'require: and it is not re-picked (a pick would not reach FOS)',
        [] === PolicyGroup::asked() && 4 === (int)$Task->get('storagenodeID')
    );
    PolicyGroup::resetAsked();
    $Task = taskOn(5, true);
    policyCheckIn($Task);
    $t->check(
        'require: a forced task\'s verified boot node is kept and nothing is picked',
        5 === (int)$Task->get('storagenodeID') && [] === PolicyGroup::asked()
            && true === $Task->saved
    );
    // No boot node recorded: the pick runs, with the image id, and takes a
    // verified node.
    PolicyGroup::resetAsked();
    $Task = taskOn(0, true);
    policyCheckIn($Task);
    $t->check(
        'require: with no boot node recorded a verified node is picked with the image id',
        2 === (int)$Task->get('storagenodeID') && [7] === PolicyGroup::asked()
            && true === $Task->saved
    );
    $rows = [];
    $Task = taskOn(0, true);
    $out = policyCheckIn($Task);
    $t->check(
        'require: with no boot node and no verified node the real refusal reaches FOS',
        false !== strpos($out, 'has no verified copy on any node in storage group Group4 (policy Require Verified)')
            && false === $Task->saved
    );
    $t->check(
        'require: and a refusal from the forced pick puts the task back to queued too',
        [1] === $Task->savedStates && 1 === $Task->get('stateID')
    );
    $rows = [2 => ['verified', 3], 4 => ['verified', 2], 5 => ['verified', 3]];
    $setMode('off');
    PolicyGroup::resetAsked();
    $GLOBALS['verifyQueries'] = 0;
    $Task = taskOn(4, true);
    policyCheckIn($Task);
    $t->check(
        'off: a forced task keeps its boot node as before, and no query runs',
        4 === (int)$Task->get('storagenodeID') && [] === PolicyGroup::asked()
            && 0 === $GLOBALS['verifyQueries']
    );

    // 4. The Warn line. One at the start of the task, none while it waits.
    $setMode('warn');
    PolicyNode::$usedSlots = 1;
    $Task = taskOn(4, false, 12);
    policyCheckIn($Task);
    policyCheckIn($Task);
    $t->check(
        'warn: a task that waits for a slot writes no line on its polls',
        [] === warnedScopes() && false === $Task->saved
    );
    PolicyNode::$usedSlots = 0;
    policyCheckIn($Task);
    $t->check(
        'warn: the line is written when the task starts, for that task',
        ['task 12'] === warnedScopes() && true === $Task->saved
    );
    policyCheckIn($Task);
    $t->check('warn: a second check-in of the same task writes no second line', ['task 12'] === warnedScopes());
    policyCheckIn(taskOn(5, false, 13));
    $t->check('warn: a verified copy writes none', ['task 12'] === warnedScopes());
    policyCheckIn(taskOn(4, true, 14));
    $t->check(
        'warn: a forced task on an unverified boot node writes its own line',
        ['task 12', 'task 14'] === warnedScopes()
    );
    $setMode('require');
    policyCheckIn(taskOn(5, false, 15));
    $t->check('require: writes no Warn line', [] === warnedScopes());

    // 5. The multicast sender.
    // _deployPolicyRefusal() lifted into a stub, so it runs with the real
    // DeployPolicy and no daemon.
    eval(
        'namespace FOG\\Service;'
        . 'use FOG\\Exception\\DeployRefused;'
        . 'use FOG\\Items\\StorageNode;'
        . 'use FOG\\Util\\DeployPolicy;'
        . 'class SenderStub {'
        // The daemon log: FOGService::outall() writes a file and STDOUT, so
        // the stub records the lines instead.
        . 'public static function outall($string) {'
        . ' $GLOBALS["daemonLog"][] = $string; }'
        . \FogTestHarness::liftMethod(
            dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php',
            '_deployPolicyRefusal'
        )
        . \FogTestHarness::liftMethod(
            dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php',
            '_noteOnce'
        )
        . \FogTestHarness::liftMethod(
            dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php',
            '_forgetNote'
        )
        . '}'
    );
    $GLOBALS['daemonLog'] = [];
    $session = function ($id) {
        return new class ($id) {
            private $_id;
            public function __construct($id)
            {
                $this->_id = $id;
            }
            public function getID()
            {
                return $this->_id;
            }
            public function getSess()
            {
                return $this;
            }
            public function getImage()
            {
                return new PolicyImage();
            }
            public function archiveGeneration(): ?int
            {
                return 99 === $this->_id ? 0 : null;
            }
        };
    };
    $sender = new \FOG\Service\SenderStub();
    $setMode('require');
    $t->check(
        'sender, require: an archived session starts, its rebuild checked every file',
        null === $sender->_deployPolicyRefusal($session(99), (object)['id' => 4])
    );
    $why = $sender->_deployPolicyRefusal($session(7), (object)['id' => 4]);
    $t->check(
        'sender, require: a node with a stale copy does not start, and the reason names the master',
        is_string($why) && false !== strpos($why, 'master node Node4')
            && false !== strpos($why, 'multicast session')
    );
    $t->check(
        'sender, require: a node with a verified copy starts',
        null === $sender->_deployPolicyRefusal($session(7), (object)['id' => 5])
    );
    $t->check('sender, require: writes no Warn line', [] === warnedScopes());
    $setMode('warn');
    $t->check(
        'sender, warn: a node with a stale copy starts',
        null === $sender->_deployPolicyRefusal($session(7), (object)['id' => 4])
    );
    $sender->_deployPolicyRefusal($session(7), (object)['id' => 4]);
    $t->check(
        'sender, warn: one line for the session however often it is asked',
        ['session 7'] === warnedScopes()
    );
    // The info log is off by default, so the line must reach the daemon log.
    $t->check(
        'sender, warn: the line reaches the daemon log, once for the session',
        1 === count($GLOBALS['daemonLog'])
            && 0 === strpos($GLOBALS['daemonLog'][0], ' | ')
            && false !== strpos($GLOBALS['daemonLog'][0], 'Image win11 on node Node4 is not verified')
            && false !== strpos($GLOBALS['daemonLog'][0], '(policy Warn)')
    );
    $sender->_deployPolicyRefusal($session(8), (object)['id' => 4]);
    $t->check(
        'sender, warn: the next session writes its own line, though the image and node are the same',
        ['session 7', 'session 8'] === warnedScopes() && 2 === count($GLOBALS['daemonLog'])
    );
    $sender->_deployPolicyRefusal($session(9), (object)['id' => 5]);
    $t->check(
        'sender, warn: a verified copy writes none',
        ['session 7', 'session 8'] === warnedScopes() && 2 === count($GLOBALS['daemonLog'])
    );
    $setMode('require');
    $GLOBALS['daemonLog'] = [];
    $sender->_deployPolicyRefusal($session(10), (object)['id' => 4]);
    $t->check('sender, require: a refusal writes no Warn line to the daemon log', [] === $GLOBALS['daemonLog']);
    $setMode('warn');

    // _noteOnce() and _forgetNote(): a note is written once while its
    // condition holds, and again after the condition clears and returns. The
    // real methods, lifted.
    $GLOBALS['daemonLog'] = [];
    // The lists live in $GLOBALS: the methods take them by reference, and a
    // local would be folded to its first value by PHPStan.
    $GLOBALS['noted'] = [];
    $sender::_noteOnce($GLOBALS['noted'], 7, 'claimed 7');
    $sender::_noteOnce($GLOBALS['noted'], 7, 'claimed 7');
    $sender::_noteOnce($GLOBALS['noted'], 8, 'claimed 8');
    $t->check(
        'note once: each session is written once while the condition holds',
        ['claimed 7', 'claimed 8'] === $GLOBALS['daemonLog'] && [7, 8] === $GLOBALS['noted']
    );
    $sender::_forgetNote($GLOBALS['noted'], 7);
    $t->check('forget: only that session is forgotten', [8] === $GLOBALS['noted']);
    $sender::_noteOnce($GLOBALS['noted'], 7, 'claimed 7 again');
    $sender::_noteOnce($GLOBALS['noted'], 8, 'claimed 8');
    $t->check(
        'note once: a session is written again after the condition clears and returns',
        ['claimed 7', 'claimed 8', 'claimed 7 again'] === $GLOBALS['daemonLog']
    );
    // The two notes are separate lists, as the loop keeps them: clearing one
    // does not forget the other.
    $GLOBALS['claimNoted'] = [];
    $GLOBALS['policyNoted'] = [];
    $GLOBALS['daemonLog'] = [];
    $sender::_noteOnce($GLOBALS['claimNoted'], 5, 'claim 5');
    $sender::_noteOnce($GLOBALS['policyNoted'], 5, 'policy 5');
    $sender::_forgetNote($GLOBALS['claimNoted'], 5);
    $sender::_noteOnce($GLOBALS['policyNoted'], 5, 'policy 5');
    $sender::_noteOnce($GLOBALS['claimNoted'], 5, 'claim 5');
    $t->check(
        'claim note and policy note are independent',
        ['claim 5', 'policy 5', 'claim 5'] === $GLOBALS['daemonLog']
    );
    $setMode('warn');
    $GLOBALS['daemonLog'] = [];
    // Off: no image load, no node load, no query of any kind.
    $setMode('off');
    $GLOBALS['verifyQueries'] = 0;
    $loadsBefore = PolicyImage::$loads;
    $logBefore = count($db->log);
    $t->check(
        'sender, off: it starts',
        null === $sender->_deployPolicyRefusal($session(7), (object)['id' => 4])
    );
    $t->check(
        'sender, off: zero database calls and the image is never loaded',
        0 === $GLOBALS['verifyQueries']
            && count($db->log) === $logBefore
            && PolicyImage::$loads === $loadsBefore
    );

    // The loop that calls it is a daemon, so its order is pinned by shape: the
    // refusal is asked, and `continue`s, before the session is known or
    // started.
    $loop = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/src/Service/MulticastManager.php'
    );
    $call = strpos($loop, '$refusal = $this->_deployPolicyRefusal(');
    $skip = false === $call ? false : strpos($loop, 'continue;', $call);
    $known = false === $call ? false : strpos($loop, '$KnownTasks[] = $curTask;', $call);
    $t->check(
        'sender: the loop asks the policy and continues before it records or starts the session',
        false !== $call && false !== $skip && false !== $known
            && $call < $skip && $skip < $known
    );
    // The refusal line is built with sprintf and one msgid, not a fragment.
    $t->check(
        'sender: the refusal line is one translated msgid with the reason as a value',
        1 === preg_match("/sprintf\\(\\s*_\\('failed to execute, %s'\\),\\s*\\\$refusal\\s*\\)/", $loop)
    );
    // The two notes go through the shared helpers, one list each.
    $t->check(
        'sender: the claim note and the policy note use _noteOnce() and _forgetNote()',
        1 === preg_match('/_noteOnce\(\s*\$this->_claimNoted,/', $loop)
            && 1 === preg_match('/_noteOnce\(\s*\$this->_policyNoted,/', $loop)
            && 1 === preg_match('/_forgetNote\(\s*\$this->_claimNoted,/', $loop)
            && 1 === preg_match('/_forgetNote\(\s*\$this->_policyNoted,/', $loop)
    );

    $t->finish();
}
