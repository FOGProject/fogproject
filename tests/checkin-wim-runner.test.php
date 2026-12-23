<?php
/**
 * Check-in admits a WIM task only for the WinPE runner (#3029 phase 2, U3).
 *
 * service/Pre_Stage1.php runs TaskQueue::checkIn() for FOS and for the FOG
 * WinPE script alike, and resolves the task by MAC. The runner comes from
 * the request: WinPE only for a POST engine=wim with a supported winpever.
 * The cases, each through the real checkIn():
 *
 *  - who asks: FOS (no engine) checking in a WIM task is refused and the
 *    task is not started; WinPE checking in a WIM task starts it; WinPE
 *    checking in a Partclone task is refused; a declared WinPE with an
 *    unknown or missing protocol is refused;
 *  - one call and not the next: a WinPE check-in, then a check-in with no
 *    engine, is refused the second time;
 *  - two at once: two WinPE check-ins both get through, as two FOS
 *    check-ins of a Partclone task do (the task is MAC-resolved; nothing
 *    here is a credential);
 *  - fails closed: an image whose engine cannot be read is refused;
 *  - edge input: engine=WIM, an empty engine, an unknown engine, an array,
 *    engine=wim in the query string only;
 *  - FOS is unchanged: a Partclone task with no engine starts.
 *
 * The harness declares cut-down StorageNode and StorageGroup before the
 * autoloader can load the real ones, as
 * tests/forced-checkin-keeps-boot-node.test.php does, so the node lookups
 * need no database.
 *
 * Usage: php tests/checkin-wim-runner.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace FOG\Items {
    /**
     * A node that always exists, with free slots: node 2 unless named.
     */
    class StorageNode
    {
        /** @var int the nodes built, so a lookup is visible */
        public static $built = 0;
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            ++self::$built;
            $this->_data = ['id' => (int)$id > 0 ? (int)$id : 2, 'maxClients' => 10];
        }
        public function getUsedSlotCount()
        {
            return 0;
        }
        public function getNodeFailure($Host)
        {
            return false;
        }
        public function isValid()
        {
            return true;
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
     * A group whose only enabled node is node 2.
     */
    class StorageGroup
    {
        /** @var array fields */
        private $_data;
        public function __construct($id = 0)
        {
            $this->_data = ['id' => (int)$id, 'enablednodes' => [2]];
        }
        public function get($key = '')
        {
            return $this->_data[$key] ?? '';
        }
        public function hasEnabledNode(int $nodeID): bool
        {
            return 2 === $nodeID;
        }
        public function getOptimalStorageNode()
        {
            return new StorageNode(2);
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
    use FOG\Items\Task;

    require __DIR__ . '/lib/fog-test-harness.php';

    \FogTestHarness::boot('checkin-wim-runner');
    \FogTestHarness::fakeDb();
    error_reporting(E_ERROR | E_PARSE);

    /**
     * A forced unicast deploy that records whether it was started.
     */
    class WimCheckinTask extends Task
    {
        /** @var array fields */
        public $fields = ['storagenodeID' => 2, 'storagegroupID' => 4];
        /** @var bool whether taskCheckIn() ran */
        public $checkedIn = false;
        /** @var bool whether save() ran */
        public $saved = false;
        public function __construct()
        {
        }
        public function taskCheckIn()
        {
            $this->checkedIn = true;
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
            return true;
        }
        public function saveLive(array $fields, ?callable $also = null)
        {
            $this->fields = $fields + $this->fields;
            return $this->save();
        }
        public function save()
        {
            $this->saved = true;
            return true;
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
     * An image of one engine, in group 4. Its engine read can throw.
     */
    class WimCheckinImage extends Image
    {
        /** @var mixed the engine; null for a legacy image */
        public $engine;
        /** @var bool whether the engine read throws */
        public $throws = false;
        public function __construct()
        {
        }
        public function get($key = '')
        {
            if ('engine' === $key) {
                if ($this->throws) {
                    throw new \RuntimeException('engine read failed');
                }
                return $this->engine;
            }
            return 'storagegroups' === $key ? [4] : '';
        }
        public function getStorageGroup()
        {
            return new StorageGroup(4);
        }
    }

    /**
     * One check-in of a fresh task, with a POST body and a query string.
     *
     * @param mixed $engine the image engine
     * @param array $post   the POST body
     * @param array $get    the query string
     * @param bool  $throws whether the engine read throws
     *
     * @return array [answer, task]
     */
    function wimCheckIn($engine, array $post, array $get = [], bool $throws = false)
    {
        $Task = new WimCheckinTask();
        $Img = new WimCheckinImage();
        $Img->engine = $engine;
        $Img->throws = $throws;
        return [wimCheckInTask($Task, $Img, $post, $get), $Task];
    }

    /**
     * One check-in of a given task.
     *
     * @param WimCheckinTask  $Task the task
     * @param WimCheckinImage $Img  the image
     * @param array           $post the POST body
     * @param array           $get  the query string
     *
     * @return string the answer
     */
    function wimCheckInTask($Task, $Img, array $post, array $get = [])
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
        $_POST = $post;
        $_GET = $get;
        ob_start();
        try {
            $tq->checkIn();
        } catch (\Throwable $e) {
            echo 'THROWN ' . $e->getMessage();
        }
        $_POST = $_GET = [];
        return (string)ob_get_clean();
    }

    $t = new \FogChecks();
    $winpe = ['engine' => 'wim', 'winpever' => '1'];
    // Started: checkIn() moved the task and saved it in progress. The task
    // log after the save needs a database, which this harness has not got,
    // so the answer is not '##@GO' here; it is never a refusal either.
    $started = function ($out, $Task) {
        return $Task->checkedIn && $Task->saved
            && false === strpos($out, 'WIM')
            && false === strpos($out, 'Partclone')
            && false === strpos($out, 'protocol');
    };
    $refused = function ($out, $Task, $text) {
        return false !== strpos($out, $text) && !$Task->checkedIn && !$Task->saved;
    };

    // FOS is unchanged.
    list($out, $Task) = wimCheckIn('partclone', []);
    $t->check("FOS: a Partclone task starts (got: $out)", $started($out, $Task));
    list($out, $Task) = wimCheckIn(null, []);
    $t->check("FOS: a legacy image with no engine starts (got: $out)", $started($out, $Task));
    list($out, $Task) = wimCheckIn('wim', []);
    $t->check(
        "FOS: a WIM task is refused and not started (got: $out)",
        $refused($out, $Task, 'This task is a WIM image; it boots WinPE, not FOS.')
    );

    // Who asks.
    list($out, $Task) = wimCheckIn('wim', $winpe);
    $t->check("WinPE: a WIM task starts (got: $out)", $started($out, $Task));
    list($out, $Task) = wimCheckIn('partclone', $winpe);
    $t->check("WinPE: a Partclone task is refused and not started (got: $out)", $refused($out, $Task, 'Partclone'));
    list($out, $Task) = wimCheckIn(null, $winpe);
    $t->check("WinPE: a legacy image with no engine is refused (got: $out)", $refused($out, $Task, 'Partclone'));
    foreach ([
        'no winpever' => ['engine' => 'wim'],
        'winpever=0' => ['engine' => 'wim', 'winpever' => '0'],
        'winpever=999' => ['engine' => 'wim', 'winpever' => '999'],
    ] as $label => $post) {
        list($out, $Task) = wimCheckIn('wim', $post);
        $t->check("WinPE with $label: a WIM task is refused (got: $out)", $refused($out, $Task, 'protocol'));
    }

    // Edge input: none of these is the WinPE runner.
    foreach ([
        'engine=WIM' => [['engine' => 'WIM', 'winpever' => '1'], []],
        'an empty engine' => [['engine' => '', 'winpever' => '1'], []],
        'an unknown engine' => [['engine' => 'dism', 'winpever' => '1'], []],
        'engine[]=wim' => [['engine' => ['wim'], 'winpever' => '1'], []],
        'engine=wim in the query string only' => [[], $winpe],
    ] as $label => [$post, $get]) {
        list($out, $Task) = wimCheckIn('wim', $post, $get);
        $t->check(
            "$label: a WIM task is refused (got: $out)",
            $refused($out, $Task, 'This task is a WIM image; it boots WinPE, not FOS.')
        );
    }
    list($out, $Task) = wimCheckIn('WIM', $winpe);
    $t->check("WinPE: an image engine WIM (case) is refused (got: $out)", $refused($out, $Task, 'Unknown imaging engine.'));

    // The engine declared on one call and not the next.
    $Task = new WimCheckinTask();
    $Img = new WimCheckinImage();
    $Img->engine = 'wim';
    $first = wimCheckInTask($Task, $Img, $winpe);
    $firstStarted = $started($first, $Task);
    $Task->checkedIn = $Task->saved = false;
    $second = wimCheckInTask($Task, $Img, []);
    $t->check(
        "WinPE then no engine: the first starts, the second is refused (got: $first / $second)",
        $firstStarted && $refused($second, $Task, 'This task is a WIM image; it boots WinPE, not FOS.')
    );

    // Two at once: both declared WinPE, both get through.
    $Task = new WimCheckinTask();
    $one = wimCheckInTask($Task, $Img, $winpe);
    $oneStarted = $started($one, $Task);
    $Task->checkedIn = $Task->saved = false;
    $two = wimCheckInTask($Task, $Img, $winpe);
    $t->check("two WinPE check-ins both start (got: $one / $two)", $oneStarted && $started($two, $Task));

    // Fails closed: an engine that cannot be read is no admission.
    foreach (['WinPE' => $winpe, 'FOS' => []] as $label => $post) {
        list($out, $Task) = wimCheckIn('wim', $post, [], true);
        $t->check(
            "$label: an engine read that throws is refused and not started (got: $out)",
            false !== strpos($out, 'engine read failed') && !$Task->checkedIn && !$Task->saved
        );
    }

    $t->finish();
}
