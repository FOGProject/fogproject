<?php
/**
 * A forced deploy at check-in keeps the node PXE boot chose.
 *
 * FOS mounts the node named in `storage=` at PXE boot and never asks again.
 * TaskQueue::checkIn() used to re-pick a forced deploy's node by load, which
 * wrote a node into the task that the client never used (forums 18310). Now
 * the task's node stays when it is valid and in the enabled nodes of the
 * task's group, and that group is one of the image's groups. The cases:
 *
 *   boot node valid, in the task group's enabled nodes, group in the image
 *                       -> the task keeps the boot node
 *   boot node not enabled in the group  -> the getter's node
 *   task group not one of the image's   -> the getter's node
 *   boot node invalid                   -> the getter's node
 *
 * The real TaskQueue::checkIn() runs. The harness declares cut-down
 * StorageNode and StorageGroup before the autoloader can load the real ones,
 * as tests/lib/bootmenu-harness.php does, so the node and group lookups
 * need no database.
 *
 * Usage: php tests/forced-checkin-keeps-boot-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Items {
    /**
     * A node, valid when the scenario lists its id.
     */
    class StorageNode
    {
        /** @var array ids that exist */
        public static $exists = [];
        /** @var int the Max Clients of every node */
        public static $maxClients = 10;
        /** @var int the slots in use on every node */
        public static $usedSlots = 0;
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $this->_data = [
                'id' => in_array((int)$id, self::$exists, true) ? (int)$id : 0,
                'maxClients' => self::$maxClients,
            ];
        }
        // The slot wait of an unforced task reads these two.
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
        // PHPStan sees this stub as FOG\Items\StorageNode for every other
        // test too, so it carries the real model's setter.
        public function set($key, $value)
        {
            $this->_data[$key] = $value;
            return $this;
        }
    }
    /**
     * A group, with the enabled nodes the scenario gives it.
     */
    class StorageGroup
    {
        /** @var array group id => enabled node ids */
        public static $enabled = [];
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $this->_data = [
                'id' => (int)$id,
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
        /** The load-based pick: a node no boot ever chose. */
        public function getOptimalStorageNode()
        {
            StorageNode::$exists[] = 99;
            return new StorageNode(99);
        }
        public function getMasterStorageNode()
        {
            return $this->getOptimalStorageNode();
        }
    }
}

namespace {
    use FOG\Items\Image;
    use FOG\Items\StorageGroup;
    use FOG\Items\StorageNode;
    use FOG\Items\Task;

    require __DIR__ . '/lib/fog-test-harness.php';

    \FogTestHarness::boot('forced-checkin-keeps-boot-node');
    \FogTestHarness::fakeDb();
    error_reporting(E_ERROR | E_PARSE);

    /**
     * A forced deploy task. Nothing here reads a database.
     */
    class ForcedTask extends Task
    {
        /** @var array fields */
        public $fields = [];
        public function __construct()
        {
        }
        public function taskCheckIn()
        {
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
        /** @var bool the task's isForced flag */
        public $forced = true;
        public function isForced()
        {
            return $this->forced;
        }
        /** @var bool whether checkIn() got as far as saving the task */
        public $saved = false;
        // checkIn() saves the task only once it has let it start.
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
        // The queue position an unforced task reports while it waits.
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
     * An image in the groups the scenario lists.
     */
    class ForcedImage extends Image
    {
        /** @var array group ids */
        public $groups = [];
        public function __construct()
        {
        }
        public function get($key = '')
        {
            return 'storagegroups' === $key ? $this->groups : '';
        }
        public function getStorageGroup()
        {
            return new StorageGroup($this->groups[0] ?? 1);
        }
    }

    /**
     * Runs checkIn() for one forced deploy and returns the node the task
     * ends up naming.
     *
     * @param array $task   storagenodeID and storagegroupID of the task
     * @param array $image  group ids of the image
     * @param array $groups group id => enabled node ids
     * @param array $nodes  node ids that exist
     *
     * @return int
     */
    function forcedNode(array $task, array $image, array $groups, array $nodes)
    {
        StorageNode::$exists = $nodes;
        StorageGroup::$enabled = $groups;
        $Task = new ForcedTask();
        $Task->fields = $task;
        $Img = new ForcedImage();
        $Img->groups = $image;
        runCheckIn($Task, $Img);
        return (int)$Task->get('storagenodeID');
    }

    /**
     * Runs the real TaskQueue::checkIn() for a task and returns what it
     * printed. checkIn() catches its own exceptions and prints the message,
     * so "No open slots" is read from this output.
     *
     * @param ForcedTask $Task the task
     * @param ForcedImage $Img the image
     *
     * @return string
     */
    function runCheckIn($Task, $Img)
    {
        $tq = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))
            ->newInstanceWithoutConstructor();
        foreach ([
            'Task' => $Task,
            'imagingTask' => true,
            'Image' => $Img,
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

    $t = new \FogChecks();
    $boot = ['storagenodeID' => 2, 'storagegroupID' => 4];

    $t->check(
        'the boot node, enabled in the task group, is kept',
        2 === forcedNode($boot, [3, 4], [4 => [2, 5]], [2, 5])
    );
    $t->check(
        'a boot node that is not enabled in the task group is re-picked',
        99 === forcedNode($boot, [3, 4], [4 => [5]], [2, 5])
    );
    $t->check(
        'a task group that is not one of the image groups is re-picked',
        99 === forcedNode($boot, [3], [4 => [2]], [2])
    );
    $t->check(
        'a boot node that no longer exists is re-picked',
        99 === forcedNode($boot, [4], [4 => [2]], [])
    );
    $t->check(
        'a task with no group is re-picked',
        99 === forcedNode(['storagenodeID' => 2, 'storagegroupID' => 0], [4], [], [2])
    );

    // The slot wait. Node 2 has Max Clients 1 and one task in progress, so it
    // is full. A task that is not forced waits ("No open slots"); the same
    // task, forced at Active Tasks (Force start), takes the forced arm and
    // is let through. Driven through the real checkIn(), which is the caller
    // that decides which arm runs.
    StorageNode::$exists = [2];
    StorageNode::$maxClients = 1;
    StorageNode::$usedSlots = 1;
    $slotImg = new ForcedImage();
    $slotImg->groups = [4];
    StorageGroup::$enabled = [4 => [2]];

    $waiting = new ForcedTask();
    $waiting->fields = $boot;
    $waiting->forced = false;
    $waitOut = runCheckIn($waiting, $slotImg);
    $t->check(
        'an unforced task on a full node is told "No open slots"',
        false !== strpos($waitOut, 'No open slots')
        && !$waiting->saved
    );

    $forcedTask = new ForcedTask();
    $forcedTask->fields = $boot;
    $forcedOut = runCheckIn($forcedTask, $slotImg);
    $t->check(
        'a forced task on the same full node skips the wait and starts',
        false === strpos($forcedOut, 'No open slots')
        && $forcedTask->saved
    );

    $t->finish();
}
