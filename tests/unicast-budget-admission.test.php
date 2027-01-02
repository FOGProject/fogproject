<?php
/**
 * A checked-in unicast deploy waits until its node's bandwidth budget has
 * room (#2506).
 *
 * With FOG_UNICAST_BUDGET_ADMISSION at 1, TaskQueue::checkIn() runs
 * MulticastManager::admit() after the two slot checks pass. The demand is the
 * host's unicast rate. The running demands are the unicast deploys that run on
 * the node, the multicast sessions it sends, and the deploys in line in front.
 * A held host gets one translated message, and FOS polls again.
 *
 * The real TaskQueue::checkIn() runs here, in the shape of
 * tests/deploy-policy-checkin.test.php. The node, the group, the task and the
 * image are stand-ins. The two static reads (the host rates and the session
 * rates) go through TaskQueue::_unicastRates() and _sessionDemands(), which a
 * TaskQueue subclass overrides.
 *
 *  1. The example of the issue: budget 1000, two deploys at 400 run, a host at
 *     300 waits with the exact message; with one deploy gone it starts.
 *  2. A deploy in front counts in the sum, and so does a running session.
 *  3. Not held: the setting at 0 (nothing is read), a forced task, a capture,
 *     a host with no history, an idle node, a capture in front, and an
 *     unknown budget.
 *  4. The slot messages do not change.
 *
 * Usage: php tests/unicast-budget-admission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

// Uniquely named stubs, aliased onto the real names below. Declaring
// FOG\Items\StorageNode here would give PHPStan's tests pass a second one
// beside the other tests' stubs.
namespace {
    /**
     * A node: valid, with the slots, the budget and the running deploys the
     * scenario sets. It records each budget read.
     */
    class BudgetNode
    {
        /** @var int the slots in use */
        public static $usedSlots = 0;
        /** @var int the budget in Mbit/s */
        public static $budget = 1000;
        /** @var array the hosts of the running unicast deploys */
        public static $running = [];
        /** @var array the interface of each budget read */
        public static $budgetReads = [];
        /** @var int how many times the running deploys were read */
        public static $runningReads = 0;
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $this->_data = [
                'id' => (int)$id,
                'name' => 'Node' . (int)$id,
                'maxClients' => 10,
                'interface' => 'eth0',
                'isEnabled' => 1,
                'isMaster' => 1,
            ];
        }
        public function getUsedSlotCount()
        {
            return self::$usedSlots;
        }
        public function imagingBudgetMbps(string $dev): int
        {
            self::$budgetReads[] = $dev;
            return self::$budget;
        }
        public function runningDeployHostIDs(): array
        {
            self::$runningReads++;
            return self::$running;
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
     * A group that holds every node, so a forced task keeps its boot node.
     */
    class BudgetGroup
    {
        /** @var int the id */
        private $_id;
        public function __construct($id = 0)
        {
            $this->_id = (int)$id;
        }
        public function get($key = '')
        {
            return 'id' === $key ? $this->_id : '';
        }
        public function hasEnabledNode(int $nodeID): bool
        {
            return true;
        }
    }
}

namespace {
    use FOG\Items\Host;
    use FOG\Items\Image;
    use FOG\Items\Task;
    use FOG\TaskHandling\TaskQueue;
    use FOG\Util\DeployPolicy;

    require __DIR__ . '/lib/fog-test-harness.php';

    class_alias(BudgetNode::class, 'FOG\\Items\\StorageNode');
    class_alias(BudgetGroup::class, 'FOG\\Items\\StorageGroup');

    \FogTestHarness::boot('unicast-budget-admission');
    \FogTestHarness::fakeDb();
    error_reporting(E_ERROR | E_PARSE);

    /**
     * A task. Nothing here reads a database.
     */
    class BudgetTask extends Task
    {
        /** @var array fields */
        public $fields = [];
        /** @var bool the isForced flag */
        public $forced = false;
        /** @var bool a capture, not a deploy */
        public $capture = false;
        /** @var array the getInFrontOfHostTasks() entries */
        public $front = [];
        /** @var int how many times the in-front list was read */
        public $frontReads = 0;
        /** @var bool whether the task was saved as started */
        public $saved = false;
        public function __construct()
        {
        }
        public function taskCheckIn()
        {
            $this->fields['stateID'] = 2;
            return true;
        }
        public function isCapture($nums = false)
        {
            return $this->capture;
        }
        public function isMulticast($nums = false)
        {
            return false;
        }
        public function isDeploy($nums = false)
        {
            return !$this->capture;
        }
        public function isForced()
        {
            return $this->forced;
        }
        public function isValid()
        {
            return false;
        }
        public function save()
        {
            $this->saved = true;
            return true;
        }
        // No row to lock (#3436).
        public function saveLive(array $fields, ?callable $also = null)
        {
            $this->fields = $fields + $this->fields;
            return $this->save();
        }
        public function getImage()
        {
            return new BudgetImage();
        }
        public function getHost()
        {
            return new Host();
        }
        public function getInFrontOfHostCount()
        {
            return count($this->front);
        }
        public function getInFrontOfHostTasks(): array
        {
            $this->frontReads++;
            return $this->front;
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
     * The image: id 7, in group 4. A capture's size write goes nowhere.
     */
    class BudgetImage extends Image
    {
        public function __construct()
        {
        }
        public function get($key = '')
        {
            $f = ['id' => 7, 'name' => 'win11', 'storagegroups' => [4]];
            return $f[$key] ?? '';
        }
        public function set($key, $value)
        {
            return $this;
        }
        public function save()
        {
            return true;
        }
    }

    /**
     * The real TaskQueue, with the two static reads stubbed.
     */
    class BudgetQueue extends TaskQueue
    {
        /** @var array host id => Mbit/s */
        public static $rates = [];
        /** @var array the session rates of the node */
        public static $sessions = [];
        /** @var array the host ids of each rate read */
        public static $rateAsks = [];
        /** @var int how many times the sessions were read */
        public static $sessionReads = 0;
        protected function _unicastRates(array $hostIDs): array
        {
            self::$rateAsks[] = $hostIDs;
            return array_intersect_key(self::$rates, array_flip($hostIDs));
        }
        protected function _sessionDemands(int $nodeID): array
        {
            self::$sessionReads++;
            return self::$sessions;
        }
        // The stand-in task has no row to log against; the start itself is
        // what is under test.
        protected function taskLog()
        {
            return true;
        }
    }

    /**
     * Sets the settings the path reads. setStatic() replaces the whole
     * cache, so every key is here.
     *
     * @param string $on FOG_UNICAST_BUDGET_ADMISSION
     *
     * @return void
     */
    function budgetSettings($on)
    {
        \FogTestHarness::setStatic(
            'FOGBase',
            '_settingsCache',
            [
                DeployPolicy::SETTING => ['value' => 'off', 'ts' => time()],
                'FOG_UNICAST_BUDGET_ADMISSION' => ['value' => $on, 'ts' => time()],
                // The log lines on the way read these two.
                'FOG_LOG_INFO' => ['value' => '0', 'ts' => time()],
                'FOG_LOG_DEBUG' => ['value' => '0', 'ts' => time()],
            ]
        );
        \FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    }

    /**
     * Resets the scenario: budget 1000, nothing runs, nothing in front, the
     * host (100) at 300, and the records cleared.
     *
     * @return void
     */
    function budgetReset()
    {
        BudgetNode::$usedSlots = 0;
        BudgetNode::$budget = 1000;
        BudgetNode::$running = [];
        BudgetNode::$budgetReads = [];
        BudgetNode::$runningReads = 0;
        BudgetQueue::$rates = [100 => 300.0];
        BudgetQueue::$sessions = [];
        BudgetQueue::$rateAsks = [];
        BudgetQueue::$sessionReads = 0;
        budgetSettings('1');
    }

    /**
     * A task of host 100 on node 5, in line since 2026-12-01 08:00:00.
     *
     * @return BudgetTask
     */
    function budgetTask()
    {
        $Task = new BudgetTask();
        $Task->fields = [
            'id' => 12,
            'hostID' => 100,
            'storagenodeID' => 5,
            'storagegroupID' => 4,
            'stateID' => 1,
            'scheduledStartTime' => '2026-12-01 08:00:00',
        ];
        return $Task;
    }

    /**
     * Runs the native bandwidth checks for the task selected for check-in.
     *
     * @param BudgetTask $Task the task
     *
     * @return string
     */
    function budgetCheckIn($Task)
    {
        $tq = (new \ReflectionClass(BudgetQueue::class))
            ->newInstanceWithoutConstructor();
        foreach ([
            'Task' => $Task,
            'imagingTask' => true,
            'Image' => new BudgetImage(),
            // The constructor sets it. A capture asks it first (#4429).
            'StorageNode' => new BudgetNode(1),
        ] as $name => $value) {
            $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
            $p->setAccessible(true);
            $p->setValue($tq, $value);
        }
        \FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
        ob_start();
        $checkIn = new \ReflectionMethod(TaskQueue::class, '_checkInSelectedTask');
        $checkIn->setAccessible(true);
        $checkIn->invoke($tq);
        return (string)ob_get_clean();
    }

    /**
     * The host ids of every rate read, in one list.
     *
     * @return array<int>
     */
    function askedHosts()
    {
        return array_map('intval', array_merge([], ...BudgetQueue::$rateAsks));
    }

    $t = new \FogChecks();
    $line = 'Got in line at 2026-12-01 08:00:00.';

    // 1. The example: budget 1000, two deploys at 400 run, no session, no
    // host in front. The host at 300 waits: 800 + 300 > 1000.
    budgetReset();
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $want = 'Waiting for bandwidth on this node: budget 1000 Mbit/s, demand 300 Mbit/s, used 800 Mbit/s. There are 0 before me on this node. ' . $line;
    $t->check("example, pass 1: the host waits with the exact message (got '$out')", $want === $out);
    $t->check('example, pass 1: and the task does not start', false === $Task->saved);
    $t->check(
        'example, pass 1: the budget is read for the node interface',
        ['eth0'] === BudgetNode::$budgetReads
    );
    // One running deploy completes: 400 + 300 <= 1000.
    BudgetNode::$running = [101];
    $out = budgetCheckIn($Task);
    $t->check("example, pass 2: the next poll gets ##@GO (got '$out')", '##@GO' === $out && true === $Task->saved);

    // 2. A deploy in front counts: nothing runs, a deploy at 800 is in line
    // in front, 800 + 300 > 1000.
    budgetReset();
    BudgetQueue::$rates += [103 => 800.0];
    $Task = budgetTask();
    $Task->front = [['hostID' => 103, 'deploy' => true]];
    $out = budgetCheckIn($Task);
    $want = 'Waiting for bandwidth on this node: budget 1000 Mbit/s, demand 300 Mbit/s, used 0 Mbit/s. There are 1 before me on this node. ' . $line;
    $t->check("in front: a deploy in line in front holds the host (got '$out')", $want === $out && false === $Task->saved);

    // A running multicast session counts: one session at 900.
    budgetReset();
    BudgetQueue::$sessions = [900.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $want = 'Waiting for bandwidth on this node: budget 1000 Mbit/s, demand 300 Mbit/s, used 900 Mbit/s. There are 0 before me on this node. ' . $line;
    $t->check("multicast: a running session holds the host (got '$out')", $want === $out && false === $Task->saved);

    // All three together: the used figure sums the running deploys and the
    // sessions, not the hosts in front.
    budgetReset();
    BudgetNode::$running = [101];
    BudgetQueue::$rates += [101 => 200.0, 103 => 100.0];
    BudgetQueue::$sessions = [250.0];
    $Task = budgetTask();
    $Task->front = [['hostID' => 103, 'deploy' => true], ['hostID' => 104, 'deploy' => false]];
    // 200 + 250 + 100 + 300 = 850 > 800.
    BudgetNode::$budget = 800;
    $out = budgetCheckIn($Task);
    $want = 'Waiting for bandwidth on this node: budget 800 Mbit/s, demand 300 Mbit/s, used 450 Mbit/s. There are 2 before me on this node. ' . $line;
    $t->check("all three: used is running deploys + sessions, before me counts the capture (got '$out')", $want === $out);

    // 3. Not held. The setting at 0: the example's node starts the host and
    // nothing is read.
    budgetReset();
    budgetSettings('0');
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $Task->front = [['hostID' => 103, 'deploy' => true]];
    $out = budgetCheckIn($Task);
    $t->check("setting 0: the host starts (got '$out')", '##@GO' === $out && true === $Task->saved);
    $t->check(
        'setting 0: no rate, no session, no running deploy, no in-front list and no budget is read',
        [] === BudgetQueue::$rateAsks && 0 === BudgetQueue::$sessionReads
            && 0 === BudgetNode::$runningReads && 0 === $Task->frontReads
            && [] === BudgetNode::$budgetReads
    );

    // A forced task skips the budget, as it skips the slot queue.
    budgetReset();
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $Task->forced = true;
    $out = budgetCheckIn($Task);
    $t->check(
        "forced: the host starts and the budget is not read (got '$out')",
        '##@GO' === $out && true === $Task->saved && [] === BudgetNode::$budgetReads
    );

    // A capture writes the other way: it is not held.
    budgetReset();
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $Task->capture = true;
    $out = budgetCheckIn($Task);
    $t->check(
        "capture: the host starts and no rate is read (got '$out')",
        '##@GO' === $out && true === $Task->saved && [] === BudgetQueue::$rateAsks
            && [] === BudgetNode::$budgetReads
    );

    // A host with no history starts, before anything else is read.
    budgetReset();
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates = [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $t->check(
        "own rate 0: the host starts and the node is not read (got '$out')",
        '##@GO' === $out && true === $Task->saved && 0 === BudgetNode::$runningReads
            && [] === BudgetNode::$budgetReads
    );

    // An idle node: the head of the queue always starts, with no budget read.
    budgetReset();
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $t->check(
        "idle node: the host starts and the budget is not read (got '$out')",
        '##@GO' === $out && true === $Task->saved && [] === BudgetNode::$budgetReads
    );

    // A capture in front takes a place in line but adds no demand: its host
    // is not even asked for.
    budgetReset();
    BudgetQueue::$rates += [104 => 800.0];
    $Task = budgetTask();
    $Task->front = [['hostID' => 104, 'deploy' => false]];
    $out = budgetCheckIn($Task);
    $t->check(
        "capture in front: the host starts (got '$out')",
        '##@GO' === $out && true === $Task->saved
    );
    $t->check(
        'capture in front: its host rate is not asked for',
        !in_array(104, askedHosts(), true)
    );

    // An unknown budget (0) starts the host.
    budgetReset();
    BudgetNode::$budget = 0;
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $t->check("unknown budget: the host starts (got '$out')", '##@GO' === $out && true === $Task->saved);

    // A sum that fits starts the host: 400 + 300 <= 700.
    budgetReset();
    BudgetNode::$budget = 700;
    BudgetNode::$running = [101];
    BudgetQueue::$rates += [101 => 400.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $t->check("fits exactly: the host starts (got '$out')", '##@GO' === $out);

    // 4. The slot checks come first, and their messages do not change.
    budgetReset();
    BudgetNode::$usedSlots = 10;
    BudgetNode::$running = [101, 102];
    BudgetQueue::$rates += [101 => 400.0, 102 => 400.0];
    $Task = budgetTask();
    $out = budgetCheckIn($Task);
    $t->check(
        "full node: the slot message, unchanged, and no budget read (got '$out')",
        'No open slots, There are 0 before me on this node. Got in line at 2026-12-01 08:00:00.' === $out
            && [] === BudgetNode::$budgetReads
    );
    budgetReset();
    BudgetNode::$usedSlots = 9;
    $Task = budgetTask();
    $Task->front = [['hostID' => 103, 'deploy' => true]];
    $out = budgetCheckIn($Task);
    $t->check(
        "open slots but a host in front: the slot message, unchanged (got '$out')",
        'There are open slots, but there are 1 before me on this node. Got in line at 2026-12-01 08:00:00.' === $out
            && [] === BudgetNode::$budgetReads
    );

    // The message is one msgid, built with sprintf.
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/src/TaskHandling/TaskQueue.php'
    );
    $t->check(
        'the waiting message is one translated msgid',
        false !== strpos(
            $src,
            "_('Waiting for bandwidth on this node: budget %d Mbit/s, demand %d Mbit/s, used %d Mbit/s. There are %d before me on this node. Got in line at %s.')"
        )
    );

    $t->finish();
}
