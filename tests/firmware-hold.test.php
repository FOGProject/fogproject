<?php
/**
 * The firmware hold: a time window and a concurrency cap (#2457, phase 3).
 *
 * THE RISK. A Firmware Update or dbx Update task flashes a device. An admin
 * who sets FOG_FIRMWARE_WINDOW and FOG_FIRMWARE_MAX_CONCURRENT expects a host
 * that checks in outside the window, or over the cap, to wait and not flash.
 * FOS reads a reply that starts `##@WAIT ` as "ask again". The real
 * TaskQueue::checkIn() and the real FirmwareHold run here, over stub tasks and
 * a fake database that answers the running count.
 *
 *  1. With both settings at their defaults, every task type starts.
 *  2. Outside the window a type 30 or 32 task gets `##@WAIT ` and stays
 *     checked in. Type 29 starts. Inside the window it starts.
 *  3. The window arithmetic, with a stubbed clock: a window that crosses
 *     midnight holds at 06:00 and allows 23:00 and 04:59; the end is outside.
 *  4. At the cap a new type 30 or 32 task gets `##@WAIT `. A task that was
 *     already in progress is never held. The count excludes the task itself
 *     and reads only the last two hours of check-ins.
 *  5. The settings page rules: 25:00-01:00, 22:00-22:00, abc and -1 are
 *     refused; empty, 22:00-05:00 and 0 are accepted.
 *
 * The clock of checkIn() is the real one, so the window for 2 is built
 * around the current time. Needs no database.
 *
 * Usage: php tests/firmware-hold.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace {
    use FOG\Items\Task;
    use FOG\Items\TaskType;
    use FOG\Util\FirmwareHold;

    require __DIR__ . '/lib/fog-test-harness.php';

    \FogTestHarness::boot('firmware-hold');
    $db = \FogTestHarness::fakeDb();
    $t = new \FogChecks();
    // The zone the window is read in. Not UTC, so a test that read UTC fails.
    \FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/New_York');
    error_reporting(E_ERROR | E_PARSE);

    /**
     * A task. Nothing here reads a database.
     */
    class HoldTask extends Task
    {
        /** @var array fields */
        public $fields = [];
        /** @var bool whether the task was saved as started */
        public $saved = false;
        public function __construct()
        {
        }
        // As the real one: the task is checked in (state 2).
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
        public function isValid()
        {
            return false;
        }
        public function save()
        {
            if (3 === ($this->fields['stateID'] ?? null)) {
                $this->saved = true;
            }
            return true;
        }
        // No row to lock (#3436).
        public function saveLive(array $fields, ?callable $also = null)
        {
            $this->fields = $fields + $this->fields;
            return $this->save();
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
     * The real TaskQueue, except that the task log row is not written: the
     * stub task has no row to log against.
     */
    class HoldQueue extends \FOG\TaskHandling\TaskQueue
    {
        protected function taskLog()
        {
            return true;
        }
    }

    // The settings, and what the count query sees.
    $GLOBALS['holdRunning'] = 0;
    $GLOBALS['holdBinds'] = [];
    $db->responder = function ($sql, $binds) {
        if (false === strpos($sql, 'FROM `tasks`')) {
            return null;
        }
        $GLOBALS['holdBinds'] = $binds;
        return [['n' => $GLOBALS['holdRunning']]];
    };
    $setHold = function ($window, $max) {
        \FogTestHarness::setStatic(
            'FOGBase',
            '_settingsCache',
            [
                FirmwareHold::WINDOW => ['value' => $window, 'ts' => time()],
                FirmwareHold::MAX => ['value' => $max, 'ts' => time()],
            ]
        );
        \FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
    };

    /**
     * Runs the real TaskQueue::checkIn() on a task and returns what it printed.
     *
     * @param int $type  the task type
     * @param int $state the state the task arrives in
     * @param int $id    the task id
     *
     * @return array the task and the output
     */
    function holdCheckIn($type, $state = 1, $id = 50)
    {
        $Task = new HoldTask();
        $Task->fields = ['id' => $id, 'typeID' => $type, 'stateID' => $state];
        $tq = (new \ReflectionClass(HoldQueue::class))
            ->newInstanceWithoutConstructor();
        foreach (['Task' => $Task, 'imagingTask' => false] as $name => $value) {
            $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
            $p->setAccessible(true);
            $p->setValue($tq, $value);
        }
        \FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
        ob_start();
        $tq->checkIn();
        return [$Task, (string)ob_get_clean()];
    }

    /**
     * The window that holds now: it starts three hours ahead of the current
     * time in the display zone and ends four hours ahead.
     *
     * @param int $startHours hours ahead for the start
     * @param int $endHours   hours ahead for the end
     *
     * @return string HH:MM-HH:MM
     */
    function holdWindowAround($startHours, $endHours)
    {
        $zone = new \DateTimeZone('America/New_York');
        $now = new \DateTimeImmutable('now', $zone);
        return $now->modify(sprintf('%+d hours', $startHours))->format('H:i')
            . '-' . $now->modify(sprintf('%+d hours', $endHours))->format('H:i');
    }

    $t->check(
        'FirmwareHold::TYPES equals the two task types',
        // Compared as JSON text: static analysis folds a direct === of the
        // two constant arrays to "always true" and fails the tests pass.
        json_encode(FirmwareHold::TYPES)
            === json_encode([TaskType::FIRMWARE_UPDATE, TaskType::DBX_UPDATE])
    );
    $FW = TaskType::FIRMWARE_UPDATE;
    $DBX = TaskType::DBX_UPDATE;
    $INV = TaskType::FIRMWARE_INVENTORY;
    $started = function ($Task, $out) {
        return '##@GO' === $out && true === $Task->saved;
    };
    $held = function ($Task, $out) {
        return 0 === strpos($out, '##@WAIT ') && false === $Task->saved
            && 2 === $Task->get('stateID');
    };

    // 1. The defaults change nothing.
    $setHold('', '0');
    $GLOBALS['holdRunning'] = 999;
    foreach ([$FW, $DBX, $INV] as $type) {
        list($Task, $out) = holdCheckIn($type);
        $t->check("defaults: type $type starts", $started($Task, $out));
    }
    // A missing row reads as the defaults.
    \FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
    list($Task, $out) = holdCheckIn($FW);
    $t->check('no setting rows: starts', $started($Task, $out));

    // 2. The window, through checkIn(). Now is outside [+2h, +3h).
    $setHold(holdWindowAround(2, 3), '0');
    foreach ([$FW, $DBX] as $type) {
        list($Task, $out) = holdCheckIn($type);
        $t->check("outside the window: type $type is held", $held($Task, $out));
    }
    $t->check(
        'the hold message names the window and the server time',
        false !== strpos($out, 'Firmware updates start only between ')
            && false !== strpos($out, '(server time)')
    );
    list($Task, $out) = holdCheckIn($INV);
    $t->check('outside the window: Firmware Inventory starts', $started($Task, $out));
    list($Task, $out) = holdCheckIn($FW, 3);
    $t->check('outside the window: a task already in progress starts', $started($Task, $out));
    // Now is inside [-1h, +1h), and inside a window that crosses midnight
    // around it.
    $setHold(holdWindowAround(-1, 1), '0');
    list($Task, $out) = holdCheckIn($FW);
    $t->check('inside the window: type 30 starts', $started($Task, $out));
    $setHold(holdWindowAround(1, -1), '0');
    list($Task, $out) = holdCheckIn($FW);
    $t->check('a window that wraps midnight and leaves a 2h gap around now: held', $held($Task, $out));
    $setHold(holdWindowAround(-1, -2), '0');
    list($Task, $out) = holdCheckIn($FW);
    $t->check('a window that wraps midnight and holds now: starts', $started($Task, $out));

    // 3. The window arithmetic with a stubbed clock.
    $setHold('22:00-05:00', '0');
    $at = function ($time) {
        return new \DateTimeImmutable('2026-12-08 ' . $time, new \DateTimeZone('America/New_York'));
    };
    $try = function ($time) use ($at) {
        try {
            FirmwareHold::assertMayStart(new HoldTask(), $at($time));
            return 'go';
        } catch (\Exception $e) {
            return $e->getMessage();
        }
    };
    $t->check('22:00-05:00 holds at 06:00 with the exact message', '##@WAIT Firmware updates start only between 22:00 and 05:00 (server time)' === $try('06:00:00'));
    $t->check('22:00-05:00 allows 23:00', 'go' === $try('23:00:00'));
    $t->check('22:00-05:00 allows 04:59:59', 'go' === $try('04:59:59'));
    $t->check('22:00-05:00 allows 22:00:00', 'go' === $try('22:00:00'));
    $t->check('22:00-05:00 holds at 05:00:00', 0 === strpos($try('05:00:00'), '##@WAIT '));
    $t->check('22:00-05:00 holds at 21:59:59', 0 === strpos($try('21:59:59'), '##@WAIT '));
    $setHold('09:00-17:00', '0');
    $t->check('09:00-17:00 allows 12:00 and holds at 17:00', 'go' === $try('12:00:00') && 0 === strpos($try('17:00:00'), '##@WAIT '));
    // The clock is read in the display zone: 23:00 UTC is 18:00 in New York.
    $setHold('22:00-05:00', '0');
    $utc = new \DateTimeImmutable('2026-12-08 23:00:00', new \DateTimeZone('UTC'));
    try {
        FirmwareHold::assertMayStart(new HoldTask(), $utc);
        $zoneOk = false;
    } catch (\Exception $e) {
        $zoneOk = true;
    }
    $t->check('the clock is converted to the display zone', $zoneOk);

    // 4. The cap, through checkIn().
    $setHold('', '2');
    $GLOBALS['holdRunning'] = 1;
    list($Task, $out) = holdCheckIn($FW, 1, 77);
    $t->check('under the cap: starts', $started($Task, $out));
    $t->check(
        'the count excludes this task, counts only types 30 and 32 in progress, and reads two hours',
        77 === $GLOBALS['holdBinds'][':id']
            && $FW === $GLOBALS['holdBinds'][':fw']
            && $DBX === $GLOBALS['holdBinds'][':dbx']
            && 3 === $GLOBALS['holdBinds'][':state']
            && abs(
                strtotime($GLOBALS['holdBinds'][':cutoff'])
                - strtotime(\FOG\Base\FOGBase::niceDate()->modify('-7200 seconds')->format('Y-m-d H:i:s'))
            ) < 5
    );
    $GLOBALS['holdRunning'] = 2;
    foreach ([$FW, $DBX] as $type) {
        list($Task, $out) = holdCheckIn($type);
        $t->check("at the cap: type $type is held", $held($Task, $out));
    }
    $t->check('the cap message', '##@WAIT 2 firmware updates are running; the limit is 2' === $out);
    list($Task, $out) = holdCheckIn($INV);
    $t->check('at the cap: Firmware Inventory starts', $started($Task, $out));
    list($Task, $out) = holdCheckIn($FW, 3);
    $t->check('at the cap: a task already in progress is never held', $started($Task, $out));
    $setHold('', '0');
    list($Task, $out) = holdCheckIn($FW);
    $t->check('cap 0 is no cap', $started($Task, $out));

    // A grant before a temporary write must recheck the native hold even
    // after the task has reached In Progress.
    $grantCheck = static function (Task $task, string $time) use ($at): string {
        try {
            FirmwareHold::assertMayGrantMaintenanceWrite($task, $at($time));
            return 'go';
        } catch (\Exception $e) {
            return $e->getMessage();
        }
    };
    $setHold('09:00-17:00', '2');
    $GLOBALS['holdRunning'] = 1;
    $t->check('temporary grant inside the window and below the cap', 'go' === $grantCheck($Task, '16:59:59'));
    $t->check(
        'an already started update cannot get a new grant at the end of the window',
        0 === strpos($grantCheck($Task, '17:00:00'), '##@WAIT Firmware updates start only between')
    );
    $GLOBALS['holdRunning'] = 2;
    $t->check(
        'an already started update cannot get a new grant at the cap',
        '##@WAIT 2 firmware updates are running; the limit is 2' === $grantCheck($Task, '12:00:00')
    );
    $nativeCount = $db->responder;
    $db->responder = static function ($sql, $binds) use ($nativeCount) {
        return false !== strpos($sql, 'SELECT COUNT(*) AS `n`') ? [] : $nativeCount($sql, $binds);
    };
    $t->check(
        'an unavailable native concurrency count holds a temporary grant',
        0 === strpos($grantCheck($Task, '12:00:00'), '##@WAIT ')
    );
    $db->responder = $nativeCount;
    $setHold('', '0');
    $Task->set('typeID', $INV);
    $t->check('inventory cannot get a new write grant', 0 === strpos($grantCheck($Task, '12:00:00'), '##@WAIT '));
    $Task->set('typeID', $FW)->set('stateID', 2);
    $t->check('a queued update cannot get a new write grant', 0 === strpos($grantCheck($Task, '12:00:00'), '##@WAIT '));

    // 5. The settings page rules.
    foreach (['', '22:00-05:00', '00:00-23:59'] as $ok) {
        $t->check("window '$ok' is accepted", FirmwareHold::isValidWindow($ok));
    }
    foreach (['25:00-01:00', '22:00-22:00', 'abc', '22:00', '22:60-01:00', '24:00-01:00'] as $bad) {
        $t->check("window '$bad' is refused", !FirmwareHold::isValidWindow($bad));
    }
    foreach (['0', '20', '10000'] as $ok) {
        $t->check("cap '$ok' is accepted", FirmwareHold::isValidMax($ok));
    }
    foreach (['-1', '10001', 'abc', '', '1.5'] as $bad) {
        $t->check("cap '$bad' is refused", !FirmwareHold::isValidMax($bad));
    }
    $page = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/FOGConfigurationPage.php');
    $t->check(
        'the settings page validates and renders both keys',
        2 === substr_count($page, "case 'FOG_FIRMWARE_WINDOW':")
            && 2 === substr_count($page, "case 'FOG_FIRMWARE_MAX_CONCURRENT':")
            && false !== strpos($page, 'FirmwareHold::isValidWindow')
            && false !== strpos($page, 'FirmwareHold::isValidMax')
    );
    $schema = (string)file_get_contents(dirname(__DIR__) . '/packages/web/commons/schema.php');
    $sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
    $t->check(
        'schema step 541 inserts both settings under Firmware and FOG_SCHEMA is at least 541',
        1 === preg_match("/\\/\\/ 541\\n.*?FOG_FIRMWARE_WINDOW.*?FOG_FIRMWARE_MAX_CONCURRENT/s", $schema)
            && 1 === preg_match("/define\\('FOG_SCHEMA', (\\d+)\\);/", $sys, $schemaMatch)
            && (int)$schemaMatch[1] >= 541
    );

    $t->finish();
}
