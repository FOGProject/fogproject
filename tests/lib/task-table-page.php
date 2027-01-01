<?php
/**
 * Draws the Tasks tab of a host or a group, and the "Queue Task" dialog of
 * their lists, with canned task types (#4217). task-table-page.test.php and
 * task-table-js.test.sh use it.
 */

require_once __DIR__ . '/fog-test-harness.php';

/**
 * Answers the reads of taskTypes from rows. Every other read as the harness.
 */
class TaskTablePdo extends FogFakePdo
{
    /** @var array[] taskTypes rows, by column name, in the order of ttID */
    public $types = [];

    public function prepare($sql)
    {
        if (false === strpos($sql, '`taskTypes`')
            || preg_match('/^\s*SELECT\s+COUNT/i', $sql)
        ) {
            return parent::prepare($sql);
        }
        $this->log[] = $sql;
        $rows = $this->types;
        if (preg_match('/`ttIsAccess` IN \(([^)]*)\)/', $sql, $m)) {
            $rows = array_filter($rows, static function ($row) use ($m) {
                return false !== strpos($m[1], "'" . $row['ttIsAccess'] . "'");
            });
        }
        return new FogFakeStatement(array_values($rows));
    }
}

/**
 * Records each hook that fires, and lets the test change its data.
 */
class TaskTableHooks
{
    /** @var array[] event name and the data it was given */
    private $_fired = [];
    /** @var callable[] by event name, fn(array &$data) */
    public $on = [];

    /**
     * @return array[] the hooks that fired since the last call
     */
    public function takeFired()
    {
        $fired = $this->_fired;
        $this->_fired = [];
        return $fired;
    }

    public function listenerCount()
    {
        return 0;
    }

    public function processEvent($event, $arguments = [])
    {
        if (false === strpos($event, 'TASKS_DATA')) {
            return;
        }
        // A copy: the data itself is a reference that the hook changes.
        $data = $arguments['data'];
        $this->_fired[] = [$event, $data];
        if (isset($this->on[$event])) {
            $this->on[$event]($arguments['data']);
        }
    }
}

class TaskTablePage
{
    const LONG = 'Reads the whole disk of the computer. Then it writes a zebra & '
        . '<img src=x onerror="window.pwned=1"> to the server.';

    /** @var TaskTableHooks */
    public $hooks;

    /** @var TaskTablePdo */
    private $_pdo;

    public function __construct()
    {
        $GLOBALS['id'] = 7;
        $this->_pdo = new TaskTablePdo();
        FogTestHarness::fakeDb()->pdo = $this->_pdo;
        $this->hooks = new TaskTableHooks();
        FogTestHarness::setStatic('FOGBase', 'HookManager', $this->hooks);
        $this->types([
            [1, 'Deploy', 'Sends an image to the computer.', 'circle-arrow-down', 0, 'both'],
            [2, 'Capture', self::LONG, 'circle-arrow-up', 0, 'host'],
            [4, 'Memtest', 'Tests the memory', 'microchip', 1, 'both'],
            [8, 'Multi-Cast', 'Sends an image to many computers.', 'share-nodes', 0, 'group'],
            [14, 'Wake-Up', 'Wakes the computer.', 'bell', 1, 'both'],
            [90, '<b>x</b>', 'A <i>type</i> of a plugin.', 'a"b', 1, 'both'],
        ]);
        $this->permit(['*']);
    }

    /**
     * @param array[] $types ID, name, description, icon, advanced, access
     */
    public function types(array $types)
    {
        $this->_pdo->types = [];
        foreach ($types as $type) {
            $this->_pdo->types[] = [
                'ttID' => $type[0],
                'ttName' => $type[1],
                'ttDescription' => $type[2],
                'ttIcon' => $type[3],
                'ttKernel' => '',
                'ttKernelArgs' => '',
                'ttType' => 'fog',
                'ttIsAdvanced' => (string)$type[4],
                'ttIsAccess' => $type[5],
                'ttInitrd' => ''
            ];
        }
    }

    /**
     * @param string[] $permissions what the signed-in user holds
     */
    public function permit(array $permissions)
    {
        $user = (new \FOG\Items\User())->set('id', 3)->set('name', 'tester');
        foreach (['FOGBase', 'Authorization'] as $class) {
            FogTestHarness::setStatic($class, 'FOGUser', $user);
        }
        FogTestHarness::setStatic(
            'Authorization',
            '_taskTypes',
            array_column($this->_pdo->types, 'ttName', 'ttID')
        );
        FogTestHarness::setStatic('Authorization', '_registry', null);
        FogTestHarness::setStatic('Authorization', '_permCache', [3 => $permissions]);
    }

    /**
     * @param string $who 'host' or 'group'
     *
     * @return string the HTML of the Tasks tab
     */
    public function tab($who)
    {
        $page = $this->_page($who);
        ob_start();
        if ('host' === $who) {
            $page->hostTasks();
        } else {
            $page->groupTasks();
        }
        return (string)ob_get_clean();
    }

    /**
     * @param string $who 'host' or 'group'
     *
     * @return string the HTML of the "Queue Task" dialog of the list
     */
    public function dialog($who)
    {
        return (string)$this->_page($who)->queueTaskActions()['modal'];
    }

    private function _page($who)
    {
        $class = 'host' === $who
            ? \FOG\Pages\HostManagement::class
            : \FOG\Pages\GroupManagement::class;
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
