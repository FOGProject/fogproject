<?php
/**
 * Update firmware first: a unicast deploy that installs the approved
 * firmware updates before it images (#2457, phase 4, server half).
 *
 * THE RISK. Four server paths decide "this task runs firmware updates", and
 * each used to compare the task type with 30: the hostinfo reply, the CAB
 * cache gate, the firmware post gate and the hold. A deploy with
 * `firmwareFirst` = '1' must pass all four, and a deploy without it must pass
 * none. A predicate that is "type 30 only" leaves the flagged deploy with
 * nothing to download, no place to post, and no hold.
 *
 * WHAT THIS DRIVES, for a flagged deploy (type 1, firmwareFirst '1'), an
 * unflagged deploy and a Firmware Update task (type 30):
 *
 *  - FirmwareApproval::isFirmwareTask(), and a flag on a Capture, which
 *    never counts, and on a multicast deploy, which does (#3147).
 *  - The real boot menu render and service/hostinfo.php's merge block (the
 *    parity rig): `fwfirst=1` on the kernel line and in the reply for the
 *    flagged deploy only, and fwapproval / fwdecisions for the flagged deploy
 *    and the Firmware Update task, empty for the unflagged deploy.
 *  - FirmwareCache::resolve() with a stub fetcher: a flagged deploy in
 *    progress is served a CAB, an unflagged one is not, and the approval
 *    setting still applies to the flagged one.
 *  - HostFirmware::refusal(): a flagged deploy's report is stored, an
 *    unflagged deploy's is refused.
 *  - The hold through its real caller, TaskQueue::checkIn(): a flagged deploy
 *    outside the window or at the cap gets `##@WAIT ` before the imaging
 *    queue runs, an unflagged deploy never does, and the count includes the
 *    flagged deploys in progress.
 *
 * Needs no database.
 *
 * Usage: php tests/firmware-first-deploy.test.php
 * Exit status 0 = pass, 1 = fail.
 */

namespace {
    use FOG\Items\HostFirmware;
    use FOG\Items\Image;
    use FOG\Items\Task;
    use FOG\Items\TaskState;
    use FOG\Items\TaskType;
    use FOG\Net\FirmwareCache;
    use FOG\Util\FirmwareApproval;
    use FOG\Util\FirmwareHold;

    require_once __DIR__ . '/lib/fog-test-harness.php';
    require_once __DIR__ . '/lib/hostinfo-parity.php';
    require_once __DIR__ . '/lib/firmware-task-fixture.php';

    if (!defined('FOG_VERSION')) {
        define('FOG_VERSION', '0.0.0-test');
    }

    \FogTestHarness::boot('firmware-first-deploy');
    $db = \FogTestHarness::fakeDb();
    $t = new \FogChecks();
    error_reporting(E_ERROR | E_PARSE);

    // A task with the three fields the predicate reads.
    $taskOf = function ($type, $flag) {
        return new class($type, $flag) {
            private $_type;
            private $_flag;

            public function __construct($type, $flag)
            {
                $this->_type = $type;
                $this->_flag = $flag;
            }

            public function get($key = '')
            {
                $values = ['typeID' => $this->_type, 'firmwareFirst' => $this->_flag];
                return $values[$key] ?? '';
            }
        };
    };
    $FW = TaskType::FIRMWARE_UPDATE;
    $DBX = TaskType::DBX_UPDATE;
    $DEPLOY = TaskType::DEPLOY;

    // 1. The predicate.
    // Compared as JSON text: static analysis folds a direct === of two
    // constants to "always true".
    $t->check(
        'FirmwareApproval constants equal the task types',
        json_encode([$FW, $DEPLOY, TaskType::MULTICAST, TaskType::DEPLOY_NO_SNAPINS]) === json_encode(array_merge([FirmwareApproval::FIRMWARE_UPDATE_TASK], FirmwareApproval::FIRST_TYPES))
    );
    $t->check('a Firmware Update task is a firmware task', FirmwareApproval::isFirmwareTask($taskOf($FW, '0')));
    $t->check('a flagged deploy is a firmware task', FirmwareApproval::isFirmwareTask($taskOf($DEPLOY, '1')));
    $t->check('an unflagged deploy is not', !FirmwareApproval::isFirmwareTask($taskOf($DEPLOY, '0')));
    $t->check('a deploy with an empty flag is not', !FirmwareApproval::isFirmwareTask($taskOf($DEPLOY, '')));
    $t->check('a dbx Update task is not (it keeps its own handling)', !FirmwareApproval::isFirmwareTask($taskOf($DBX, '0')));
    $t->check('a flag on a Capture does not count', !FirmwareApproval::isFirmwareTask($taskOf(TaskType::CAPTURE, '1')));
    $t->check('a flag on a multicast deploy counts (#3147)', FirmwareApproval::isFirmwareTask($taskOf(TaskType::MULTICAST, '1')));
    $t->check('a flag on a Deploy - No Snapins counts (#3147)', FirmwareApproval::isFirmwareTask($taskOf(TaskType::DEPLOY_NO_SNAPINS, '1')));
    $t->check('a flag on a Deploy - Debug does not count', !FirmwareApproval::isFirmwareTask($taskOf(TaskType::DEPLOY_DEBUG, '1')));

    // 2. The kernel line and the hostinfo reply, through the real render.
    $rows = [
        ['fdGuid' => 'A1', 'fdVersion' => '2', 'fdState' => 'approved'],
    ];
    $render = function (array $type, array $task, array $extra = []) use ($rows) {
        $scenario = parityScenario(
            $type,
            [],
            $task,
            $extra + ['firmwareRows' => $rows, 'settings' => ['FOG_FIRMWARE_APPROVAL' => 'required']]
        );
        list($kernel, $fields, $out) = renderParity($scenario);
        return [kernelVars($kernel), is_array($fields) ? $fields : [], $out];
    };
    $fwUpdate = ['id' => 30, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => 'mode=fwupdate'];

    list($kv, $hf, $out) = $render(PARITY_DEPLOY, ['firmwareFirst' => '1']);
    $t->check('flagged deploy: the kernel line rendered', [] !== $kv);
    $t->check('flagged deploy: fwfirst=1 is on the kernel line', '1' === ($kv['fwfirst'] ?? null));
    $t->check('flagged deploy: fwfirst=1 is in the hostinfo reply', '1' === ($hf['fwfirst'] ?? null));
    $t->check(
        'flagged deploy: fwapproval and fwdecisions are sent',
        'required' === ($hf['fwapproval'] ?? null)
            && '' !== ($hf['fwdecisions'] ?? '')
            && [['guid' => 'a1', 'version' => '2', 'state' => 'approved']] === json_decode(base64_decode((string)($hf['fwdecisions'] ?? '')), true)
    );
    $t->check('BootMenuBase::TASK_KEYS lists fwfirst', in_array('fwfirst', taskKeysFrom($out), true));

    list($kv, $hf) = $render(['id' => TaskType::DEPLOY_NO_SNAPINS] + PARITY_DEPLOY, ['firmwareFirst' => '1']);
    $t->check('flagged Deploy - No Snapins: fwfirst=1 and the approval (#3147)', '1' === ($kv['fwfirst'] ?? null) && '1' === ($hf['fwfirst'] ?? null) && 'required' === ($hf['fwapproval'] ?? null));

    list($kv, $hf) = $render(PARITY_DEPLOY, ['firmwareFirst' => '0']);
    $t->check('unflagged deploy: no fwfirst on the kernel line or in the reply', !array_key_exists('fwfirst', $kv) && !array_key_exists('fwfirst', $hf));
    $t->check(
        'unflagged deploy: fwapproval and fwdecisions are sent empty',
        array_key_exists('fwapproval', $hf) && '' === $hf['fwapproval']
            && array_key_exists('fwdecisions', $hf) && '' === $hf['fwdecisions']
    );
    list($kv, $hf) = $render(PARITY_DEPLOY, []);
    $t->check('a deploy that never had the field: no fwfirst, empty fwapproval', !array_key_exists('fwfirst', $kv) && '' === ($hf['fwapproval'] ?? null));
    list($kv, $hf) = $render($fwUpdate, ['firmwareFirst' => '0']);
    $t->check(
        'Firmware Update task: fwapproval and fwdecisions are sent, and no fwfirst',
        'required' === ($hf['fwapproval'] ?? null) && '' !== ($hf['fwdecisions'] ?? '')
            && !array_key_exists('fwfirst', $kv) && !array_key_exists('fwfirst', $hf)
    );
    // fwafter=1: FOS does not wait for a key after an update that follows a deploy.
    $after = (string)FirmwareApproval::STAGE_AFTER_DEPLOY;
    foreach ([
        'a Firmware Update that follows a deploy sends fwafter=1 (#3147)' => [$fwUpdate, $after, '1'],
        'a Firmware Update that a person started does not' => [$fwUpdate, '0', null],
        'and no deploy does' => [PARITY_DEPLOY, $after, null]
    ] as $name => list($type, $stage, $want)) {
        list($kv, $hf, $out) = $render($type, ['firmwareStage' => $stage]);
        $t->check($name, [] !== $kv && $want === ($kv['fwafter'] ?? null) && $want === ($hf['fwafter'] ?? null));
    }
    $t->check('BootMenuBase::TASK_KEYS lists fwafter', in_array('fwafter', taskKeysFrom($out), true));
    foreach (['0', '1', 'invalid'] as $setting) {
        foreach ([
            'firmware update' => [$fwUpdate, [], []],
            'firmware after deploy' => [$fwUpdate, ['firmwareStage' => $after], []],
            'firmware before unicast' => [PARITY_DEPLOY, ['firmwareFirst' => '1'], []],
            'firmware before multicast' => [
                PARITY_MULTICAST,
                ['firmwareFirst' => '1', 'imageID' => 1],
                ['mcastAssoc' => [['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1, 'port' => 53000, 'maxwait' => 7]]]
            ],
        ] as $name => list($type, $task, $extra)) {
            $extra['settings'] = [
                'FOG_FIRMWARE_APPROVAL' => 'required',
                'FOG_REGISTRATION_SB_CONFIRM_REBOOT' => $setting,
            ];
            list($kv, $hf, $out) = $render($type, $task, $extra);
            $want = $setting === '1' ? '1' : null;
            $t->check(
                "$name with reboot setting $setting agrees in iPXE and hostinfo",
                [] !== $kv && $want === ($kv['confirmreboot'] ?? null)
                    && $want === ($hf['confirmreboot'] ?? null)
            );
        }
    }
    $t->check('BootMenuBase::TASK_KEYS lists confirmreboot', in_array('confirmreboot', taskKeysFrom($out), true));
    list($kv, $hf) = $render(PARITY_CAPTURE, ['firmwareFirst' => '1']);
    $t->check('a flag on a Capture sends no fwfirst and no approval', !array_key_exists('fwfirst', $kv) && !array_key_exists('fwfirst', $hf) && '' === ($hf['fwapproval'] ?? null));
    list($kv, $hf) = $render(
        PARITY_MULTICAST,
        ['firmwareFirst' => '1', 'imageID' => 1],
        ['mcastAssoc' => [['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1, 'port' => 53000, 'maxwait' => 7]]]
    );
    // An older FOS runs the step on fwfirst=1, after it joined the session.
    $t->check('a flag on a multicast deploy sends fwfirst=mc and the approval (#3147)', 'mc' === ($kv['fwfirst'] ?? null) && '' !== ($hf['fwapproval'] ?? ''));

    // 3. The CAB cache.
    $spy = new class {
        /** @var array */
        public $state = [];
        /** @var array */
        public $calls = [];
        /** @var string */
        public $mode = 'off';
    };
    \FOG\Base\FOGBase::$settingsCacheTTL = 0;
    $mac = '52:54:00:24:57:02';
    $taskResponder = firmwareTaskResponder($mac, function () use ($spy) {
        return $spy->state;
    });
    $db->responder = function ($sql, $params) use ($taskResponder, $spy) {
        $flat = (string)preg_replace('/\s+/', ' ', $sql);
        if (false !== strpos($flat, 'FROM `globalSettings`')) {
            return [['settingKey' => 'FOG_FIRMWARE_APPROVAL', 'settingValue' => $spy->mode]];
        }
        if (false !== strpos($flat, 'FROM `firmwareDecision`')) {
            return [];
        }
        return $taskResponder($sql, $params);
    };
    $root = (string)tempnam(sys_get_temp_dir(), 'ffd-');
    unlink($root);
    mkdir($root, 0700, true);
    register_shutdown_function(function () use ($root) {
        foreach ((array)glob($root . '/{,.}*', GLOB_BRACE) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($root);
    });
    $cdn = 'https://cdn.fwupd.org/downloads/';
    $fetch = function (string $url, string $dest) use ($spy) {
        $spy->calls[] = $url;
        file_put_contents($dest, 'CAB body of ' . $url);
        return 200;
    };
    $cache = new FirmwareCache($root, $fetch, function () {
        return 10 * \FOG\Agent\SoftwareCache::MIN_FREE_BYTES;
    }, 1024);
    $progress = TaskState::getProgressState();
    // Read through a closure: PHPStan keeps the value it last saw assigned
    // to a property, and the fetcher changes it out of its sight.
    $calledUrls = function () use ($spy) {
        return $spy->calls;
    };
    $served = function ($type, $flag, $state, $mode, $name, $policy = null) use ($spy, $cache, $mac, $cdn, $calledUrls) {
        $spy->state = [
            'hasTask' => true, 'type' => $type, 'state' => $state, 'firmwareFirst' => $flag,
            'firmwarePolicy' => $policy,
        ];
        $spy->mode = $mode;
        $spy->calls = [];
        $body = 'CAB body of ' . $cdn . $name;
        $got = $cache->resolve($mac, $name, hash('sha256', $body));
        return [$got, $calledUrls()];
    };
    list($got, $calls) = $served($DEPLOY, '1', $progress, 'off', 'aaaa01.cab');
    $t->check('flagged deploy in progress: a CAB is fetched and served', null !== $got && [$cdn . 'aaaa01.cab'] === $calls);
    list($got, $calls) = $served($DEPLOY, '0', $progress, 'off', 'aaaa02.cab');
    $t->check('unflagged deploy in progress: no CAB, no fetch', null === $got && [] === $calls);
    list($got, $calls) = $served($DEPLOY, '1', TaskState::getQueuedState(), 'off', 'aaaa03.cab');
    $t->check('flagged deploy not yet in progress: no CAB, no fetch', null === $got && [] === $calls);
    list($got, $calls) = $served($FW, '0', $progress, 'off', 'aaaa04.cab');
    $t->check('Firmware Update task in progress: still served', null !== $got && [$cdn . 'aaaa04.cab'] === $calls);
    list($got, $calls) = $served($DEPLOY, '1', $progress, 'required', 'aaaa05.cab');
    $t->check('flagged deploy, approval required, no approved decision: the CAB is refused', null === $got && [] === $calls);
    list($got, $calls) = $served($DEPLOY, '1', $progress, 'off', 'aaaa07.cab', 'none');
    $t->check('flagged deploy, model policy none, setting off: the CAB is refused (ADR 0057)', null === $got && [] === $calls);
    list($got, $calls) = $served($DEPLOY, '1', $progress, 'off', 'aaaa08.cab', 'required');
    $t->check('flagged deploy, model policy required, setting off, no approved decision: the CAB is refused', null === $got && [] === $calls);
    list($got, $calls) = $served(TaskType::CAPTURE, '1', $progress, 'off', 'aaaa06.cab');
    $t->check('a flag on a Capture: no CAB, no fetch', null === $got && [] === $calls);

    // 4. The firmware post.
    $token = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
    $stub = function (array $data) {
        return new class($data) {
            private $_data;

            public function __construct($data)
            {
                $this->_data = $data;
            }

            public function isValid()
            {
                return true;
            }

            public function get($key)
            {
                return $this->_data[$key] ?? null;
            }
        };
    };
    $body = json_encode(['Devices' => [[
        'Name' => 'NVMe', 'DeviceId' => str_repeat('a1', 20), 'Vendor' => 'KIOXIA',
        'Version' => '1', 'Plugin' => 'nvme', 'Guid' => ['g'], 'Flags' => ['updatable'],
    ]]]);
    $refusal = function ($type, $flag, $state) use ($stub, $body, $token) {
        $task = $stub([
            'id' => 77, 'typeID' => $type, 'stateID' => $state,
            'firmwareFirst' => $flag, 'reportTokenHash' => hash('sha256', $token),
        ]);
        $rows = [];
        return HostFirmware::refusal($stub(['id' => 12, 'task' => $task]), $body, $rows, $token);
    };
    $t->check('flagged deploy in progress: the report is accepted', '' === $refusal($DEPLOY, '1', $progress));
    $t->check('unflagged deploy: the report is refused', 'The task type does not report firmware' === $refusal($DEPLOY, '0', $progress));
    $t->check('flagged deploy not in progress: the report is refused', 'The task has not checked in' === $refusal($DEPLOY, '1', TaskState::getQueuedState()));
    $t->check('a flag on a Capture: the report is refused', 'The task type does not report firmware' === $refusal(TaskType::CAPTURE, '1', $progress));
    $t->check('Firmware Update task: the report is accepted', '' === $refusal($FW, '0', $progress));

    // 5. The hold, through TaskQueue::checkIn().
    class FfdTask extends Task
    {
        /** @var array fields */
        public $fields = [];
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
            return true;
        }
        public function getTaskTypeText()
        {
            return 'Deploy';
        }
        public function saveLive(array $fields, ?callable $also = null)
        {
            if (array_key_exists('ffdSaveLive', $GLOBALS)) {
                return $GLOBALS['ffdSaveLive'];
            }
            $this->fields = $fields + $this->fields;
            if (null !== $also) {
                $also();
            }
            return true;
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
    class FfdQueue extends \FOG\TaskHandling\TaskQueue
    {
        protected function taskLog()
        {
            return true;
        }
    }
    $GLOBALS['ffdRunning'] = 0;
    $GLOBALS['ffdSql'] = '';
    $GLOBALS['ffdBinds'] = [];
    $GLOBALS['ffdLog'] = [];
    $db->responder = function ($sql, $binds) {
        if (false !== strpos($sql, 'INSERT INTO `taskLog`')) {
            $GLOBALS['ffdLog'][] = array_values((array)$binds);
        }
        if (false === strpos($sql, 'FROM `tasks`')) {
            return null;
        }
        $GLOBALS['ffdSql'] = $sql;
        $GLOBALS['ffdBinds'] = $binds;
        return [['n' => $GLOBALS['ffdRunning']]];
    };
    $setHold = function ($window, $max) {
        \FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/New_York');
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
    // The queue runs as an imaging task would, so a hold that came after the
    // imaging checks would fail on the missing storage node and not answer
    // ##@WAIT.
    $checkIn = function ($type, $flag, $state = 1, $imaging = true, $bySetting = 0) {
        $Task = new FfdTask();
        $Task->fields = ['id' => 50, 'typeID' => $type, 'stateID' => $state, 'firmwareFirst' => $flag, 'firmwareBySetting' => $bySetting];
        $GLOBALS['ffdTask'] = $Task;
        $tq = (new \ReflectionClass(FfdQueue::class))->newInstanceWithoutConstructor();
        foreach (['Task' => $Task, 'imagingTask' => $imaging, 'Image' => new Image()] as $name => $value) {
            $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
            $p->setAccessible(true);
            $p->setValue($tq, $value);
        }
        \FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
        ob_start();
        try {
            $tq->checkIn();
        } catch (\Throwable $e) {
            echo 'THROWN ' . get_class($e);
        }
        return (string)ob_get_clean();
    };
    $around = function ($startHours, $endHours) {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('America/New_York'));
        return $now->modify(sprintf('%+d hours', $startHours))->format('H:i') . '-' . $now->modify(sprintf('%+d hours', $endHours))->format('H:i');
    };
    $isHold = function ($out) {
        return 0 === strpos($out, '##@WAIT ');
    };

    // FirmwareHold::appliesTo() is the call TaskQueue makes.
    $t->check('appliesTo: type 30, type 32 and a flagged deploy', FirmwareHold::appliesTo($taskOf($FW, '0')) && FirmwareHold::appliesTo($taskOf($DBX, '0')) && FirmwareHold::appliesTo($taskOf($DEPLOY, '1')));
    $t->check('appliesTo: not an unflagged deploy, a flag on a Capture or Firmware Inventory', !FirmwareHold::appliesTo($taskOf($DEPLOY, '0')) && !FirmwareHold::appliesTo($taskOf(TaskType::CAPTURE, '1')) && !FirmwareHold::appliesTo($taskOf(TaskType::FIRMWARE_INVENTORY, '0')));

    // Outside the window.
    $setHold($around(2, 3), '0');
    $out = $checkIn($DEPLOY, '1');
    $t->check("window closed: a flagged deploy gets ##@WAIT before the imaging queue ($out)", $isHold($out));
    $t->check('the window message names the server time', false !== strpos($out, '(server time)'));
    $out = $checkIn($DEPLOY, '0', 1, false);
    $t->check("window closed: an unflagged deploy is never held ($out)", !$isHold($out) && '##@GO' === $out);
    $out = $checkIn($DEPLOY, '1', 3, false);
    $t->check("window closed: a flagged deploy already in progress is never held ($out)", !$isHold($out));
    $setHold($around(-1, 1), '0');
    $out = $checkIn($DEPLOY, '1', 1, false);
    $t->check("window open: a flagged deploy starts ($out)", '##@GO' === $out);

    // At the cap.
    $setHold('', '2');
    $GLOBALS['ffdRunning'] = 2;
    $out = $checkIn($DEPLOY, '1');
    $t->check("at the cap: a flagged deploy gets ##@WAIT ($out)", $isHold($out));
    $t->check(
        'the count query counts flagged deploys in progress, with the deploy type bound',
        false !== strpos($GLOBALS['ffdSql'], '`taskFirmwareFirst` = \'1\'')
            && $DEPLOY === $GLOBALS['ffdBinds'][':deploy']
            && $FW === $GLOBALS['ffdBinds'][':fw']
            && $DBX === $GLOBALS['ffdBinds'][':dbx']
    );
    $out = $checkIn($DEPLOY, '0', 1, false);
    $t->check("at the cap: an unflagged deploy is never held ($out)", !$isHold($out) && '##@GO' === $out);
    $GLOBALS['ffdRunning'] = 1;
    $out = $checkIn($DEPLOY, '1', 1, false);
    $t->check("under the cap: a flagged deploy starts ($out)", '##@GO' === $out);

    // A deploy that only FOG_FIRMWARE_WITH_DEPLOY flagged (#3147): a hold
    // drops the flag and the deploy starts, so the cache and the report gate
    // refuse the task. The task says who set the flag, not the setting now.
    $has = function ($flag, $marker) {
        return [$flag, $marker] === [
            (string)$GLOBALS['ffdTask']->get('firmwareFirst'),
            (string)$GLOBALS['ffdTask']->get('firmwareBySetting')
        ];
    };
    // The values of each taskLog INSERT.
    $rows = function () {
        return count($GLOBALS['ffdLog']);
    };
    $logged = function ($type, $text) {
        $values = $GLOBALS['ffdLog'][0] ?? [];
        return in_array($type, $values, true) && [] !== preg_grep('/^' . preg_quote($text, '/') . '/', array_map('strval', $values));
    };
    $setHold($around(2, 3), '0');
    $GLOBALS['ffdLog'] = [];
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("setting's flag, window closed: the deploy starts without firmware ($out)", '##@GO' === $out && $has('0', '0'));
    $t->check("setting's flag, window closed: one warning in the task log says why", $logged('warning', 'This deploy skips the firmware updates: Firmware updates start only between ') && 1 === $rows());
    $t->check("setting's flag, window closed: the task may not fetch firmware", !FirmwareCache::isCacheTask($GLOBALS['ffdTask']));
    $out = $checkIn($DEPLOY, '1', 3, false, 1);
    $t->check("setting's flag, back from a capsule reboot: it stays ($out)", '##@GO' === $out && $has('1', '1'));
    $GLOBALS['ffdSaveLive'] = null;
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("setting's flag that cannot be dropped: the deploy waits ($out)", $isHold($out));
    $GLOBALS['ffdSaveLive'] = false;
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("setting's flag, task canceled meanwhile: it does not start ($out)", '##@GO' !== $out && !$isHold($out));
    unset($GLOBALS['ffdSaveLive']);
    $setHold($around(-1, 1), '0');
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("setting's flag, window open: the firmware step stays ($out)", '##@GO' === $out && $has('1', '1'));
    $setHold('', '2');
    $GLOBALS['ffdRunning'] = 2;
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("setting's flag, at the cap: the deploy starts without firmware ($out)", '##@GO' === $out && $has('0', '0'));

    // FOS that read fwfirst=1 at boot says so, and is told to leave the step out.
    $_POST['fwfirst'] = '1';
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("FOS sends fwfirst=1, the flag was dropped: ##@GO nofirmware ($out)", '##@GO nofirmware' === $out);
    $GLOBALS['ffdLog'] = [];
    $out = $checkIn($DEPLOY, '0', 3, false);
    $t->check("FOS sends fwfirst=1 again after a lost answer: the same answer and no second row ($out)", '##@GO nofirmware' === $out && 0 === $rows());
    $GLOBALS['ffdRunning'] = 0;
    $out = $checkIn($DEPLOY, '1', 1, false, 1);
    $t->check("FOS sends fwfirst=1 and the flag stays: the plain answer ($out)", '##@GO' === $out);
    unset($_POST['fwfirst']);

    $t->finish();
}
