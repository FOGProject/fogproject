<?php
/**
 * FOG_FIRMWARE_WITH_DEPLOY on `before` and Multicast (#3147): the host updates
 * its firmware before it joins its session.
 *
 * The real TaskQueue::checkIn() runs on a real database:
 *
 *   - MulticastSession::createForHosts() flags the tasks by the setting;
 *   - the check-in with `fwstage=1` puts the task in progress and leaves the
 *     session alone. It counts for the firmware limit until the host joins;
 *   - the host joins after it, also after a capsule reboot and after another
 *     host has joined. A host that joined cannot join again;
 *   - a closed window or a reached limit takes the step away at once;
 *   - a session that started without the host answers ##@FAIL, and the end of
 *     that session neither completes nor cancels the task of the host;
 *   - a host that is too late before it starts the step updates nothing;
 *   - Start Now, the start rule of the sender and the session page do not
 *     count a host in the step as arrived;
 *   - an older FOS joins without the step, and the task log says so.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * The database is fog_fw_mc_<pid>, one per run (#2532).
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/firmware-before-multicast-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP firmware before multicast: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/directory-db-connect.php';
require __DIR__ . '/lib/no-rand-wait.php';

use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\FirmwareCache;
use FOG\Net\ReportToken;
use FOG\TaskHandling\TaskError;
use FOG\Util\FirmwareApproval;
use FOG\Util\FirmwareHold;
use FOG\Util\FirmwareObservation;

FogTestHarness::boot('firmware-before-multicast');
FogTestHarness::fakeDb();
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);

$db = 'fog_fw_mc_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$user = false === $user ? 'root' : $user;
$pass = false === $pass ? '' : $pass;
$admin = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    $user,
    $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$admin->exec("DROP DATABASE IF EXISTS `$db`");
$admin->exec("CREATE DATABASE `$db`");
register_shutdown_function(static function () use ($admin, $db) {
    $admin->exec("DROP DATABASE IF EXISTS `$db`");
});
$connect = static function (array $options = []) use ($db, $user, $pass) {
    $pdo = new \PDO(
        directoryTestDsn($db),
        $user,
        $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION] + $options
    );
    $pdo->exec("SET SESSION sql_mode=''");
    return $pdo;
};
$pdo = $connect(
    [
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
);
// A second connection for the test itself.
$other = $connect();
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach ($manifest['tables'] as $table) {
    $other->exec(portableCreate($other, $table['create']));
}
foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $other->exec("INSERT INTO taskStates (tsID, tsName) VALUES ($id, '$label')");
}
foreach ([1 => ['Deploy', 'type=down'], 2 => ['Capture', 'type=up'], 8 => ['Multicast', 'type=down mc=yes'],
    15 => ['Deploy - Debug', 'type=down isdebug=yes'], 17 => ['Deploy - No Snapins', 'type=down'],
    30 => ['Firmware Update', 'mode=fwupdate']] as $id => list($name, $args)) {
    $other->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES ($id, '$name', 'download', '$args')");
}
$other->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES (1, 'disk', 'disk')");
$other->exec("INSERT INTO images (imageID, imageName, imagePath, imageEngine) VALUES (2, 'wim', 'wim', 'wim')");
$other->exec("INSERT INTO hardwareModels (hwmID, hwmName, hwmFirmwarePolicy) VALUES (1, 'locked', 'none')");
// The test names its own task ids, from 1001. FOG's come after them.
$other->exec('ALTER TABLE tasks AUTO_INCREMENT = 5000');
directoryTestBindPdodb($pdo);
// Not UTC, so a schedule made in the wrong time zone fails.
$zone = 'America/New_York';
FogTestHarness::setStatic('FOGBase', 'TimeZone', $zone);

$t = new FogChecks();
$say = static function ($got) {
    return ' (got ' . json_encode($got) . ')';
};
$set = static function ($mode, $window = '', $max = '0') {
    $cache = [];
    foreach ([
        FirmwareApproval::DEPLOY_SETTING => $mode,
        FirmwareApproval::SETTING => 'required',
        FirmwareHold::WINDOW => $window,
        FirmwareHold::MAX => $max
    ] as $key => $value) {
        $cache[$key] = ['value' => $value, 'ts' => time() + 3600];
    }
    FogTestHarness::setStatic('FOGBase', '_settingsCache', $cache);
    FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
};
$rows = static function ($sql) use ($other) {
    return $other->query($sql)->fetchAll(\PDO::FETCH_NUM);
};
$other->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$other->exec(
    'INSERT INTO nfsGroupMembers (ngmID, ngmGroupID, ngmMemberName, ngmIsMasterNode, ngmIsEnabled, ngmMaxClients, '
    . 'ngmHostname, ngmRootPath, ngmFTPPath, ngmUser, ngmPass) VALUES '
    . "(1, 1, 'master', 1, 1, 10, '127.0.0.1', '/images', '/images', 'node', 'node')"
);
/**
 * A session with new hosts, through the code that a group deploy runs.
 * Returns the session id and the task ids.
 */
$session = static function ($hosts, $imageID = 1) use ($other) {
    static $id = 0;
    $hostIDs = [];
    while ($hosts-- > 0) {
        $id++;
        $other->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostPending) VALUES ($id, 'mc$id', $imageID, '0')");
        $other->exec(sprintf("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (%d, '02:00:00:00:00:%02x', '1')", $id, $id));
        $hostIDs[] = $id;
    }
    $made = MulticastSession::createForHosts(
        $hostIDs,
        (object)['id' => TaskType::MULTICAST],
        new Image($imageID),
        new StorageGroup(1),
        new StorageNode(1),
        "session $id",
        'pat',
        false,
        false,
        false,
        '',
        0,
        50000 + 2 * $id
    );
    return array_merge([(int)$made['sessionID']], array_map('intval', $made['taskIDs']));
};
/**
 * What mc_checkin.php runs, as a new request.
 */
$checkIn = static function ($taskID, $stage = false, array $fields = []) {
    $previous = $_POST;
    $_POST = $fields + $previous;
    unset($_POST['fwstage']);
    if ($stage) {
        $_POST['fwstage'] = '1';
    }
    $Task = new Task($taskID);
    FogTestHarness::setStatic('FOGBase', 'Host', new Host($Task->get('hostID')));
    $queue = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
        'StorageNode' => new StorageNode(1)
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        if (PHP_VERSION_ID < 80100) {
            $p->setAccessible(true);
        }
        $p->setValue($queue, $value);
    }
    ob_start();
    $queue->checkIn();
    $_POST = $previous;
    return (string)ob_get_clean();
};
// state, firmwareFirst, firmwareBySetting, firmwareStage
$task = static function ($id) use ($rows) {
    return array_map('intval', $rows(
        'SELECT taskStateID, taskFirmwareFirst, taskFirmwareBySetting, taskFirmwareStage FROM tasks WHERE taskID = ' . $id
    )[0]);
};
// clients, state
$mc = static function ($id) use ($rows) {
    return array_map('intval', $rows("SELECT msClients, msState FROM multicastSessions WHERE msID = $id")[0]);
};
$warnings = static function ($id) use ($rows) {
    return array_column($rows("SELECT logText FROM taskLog WHERE taskID = $id AND logType = 'warning'"), 0);
};
$now = new \DateTimeImmutable('now', new \DateTimeZone($zone));
$closed = $now->modify('+2 hours')->format('H:i') . '-' . $now->modify('+3 hours')->format('H:i');

// ------------------------------------------------------------------- the flag

foreach (['before' => 1, 'after' => 0, 'off' => 0] as $mode => $want) {
    $set($mode);
    list(, $id) = $session(1);
    $t->check("$mode: the task of a session" . $say($task($id)), [1, $want, $want, 0] === $task($id));
}
$t->check('a person cannot ask for it on Multicast', [
    'firmwareFirst' => 0,
    'firmwareBySetting' => 0
] === FirmwareApproval::flagsFor(true, TaskType::MULTICAST, 1));
$set('before');
$t->check('a debug session is not flagged', 0 === FirmwareApproval::flagsFor(false, TaskType::MULTICAST, 1, true)['firmwareFirst']);
$t->check('a WIM image is not flagged', 0 === FirmwareApproval::flagsFor(false, TaskType::MULTICAST, 2)['firmwareFirst']);

// ------------------------------------------------- the step, then the session

list($ms, $a, $b) = $session(2);
$idle = $mc($ms);
$out = $checkIn($a, true);
$t->check('the firmware check-in answers ##@GO' . $say($out), '##@GO' === $out);
$t->check('the task is in progress and in the step' . $say($task($a)), [3, 1, 1, 1] === $task($a));
$t->check('the session is untouched' . $say($mc($ms)), $idle === $mc($ms));
$t->check('the task may fetch firmware', FirmwareCache::isCacheTask(new Task($a)));

$out = $checkIn($b, true);
$out = $checkIn($b);
$t->check('another host joins' . $say($out), '##@GO' === $out && 1 === $mc($ms)[0] && 3 === $mc($ms)[1]);
$t->check('and has joined' . $say($task($b)), [3, 1, 1, 2] === $task($b));

$set('before', $closed);
$out = $checkIn($a, true);
$t->check('back from a capsule reboot, window closed: the step goes on' . $say($out), '##@GO' === $out && [3, 1, 1, 1] === $task($a));
$out = $checkIn($a);
$t->check('it joins the session that the other host has joined' . $say($out), '##@GO' === $out && 2 === $mc($ms)[0]);
$t->check('and has joined, with no warning' . $say($task($a)), [3, 1, 1, 2] === $task($a) && [] === $warnings($a));

$out = $checkIn($a, true);
$t->check('a host that joined gets no second firmware step' . $say($out), '##@GO nofirmware' === $out && [3, 1, 1, 2] === $task($a));
$out = $checkIn($a);
$t->check('and cannot join again' . $say($out), false !== strpos($out, 'cannot rejoin') && 2 === $mc($ms)[0]);

// ------------------------------------------- the wrong runner updates nothing

$set('before');
$other->exec("INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState) VALUES (1, 1, 0, 1, 'archived')");
foreach (['the current image' => null, 'an archived generation' => 0] as $what => $generation) {
    list($ms, $a) = $session(1);
    if (null !== $generation) {
        $other->exec("UPDATE multicastSessions SET msArchiveGeneration = $generation WHERE msID = $ms");
        $other->exec("INSERT INTO imageDeploySources (idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings)
            VALUES (1, 'session', $ms, '/images', '{\"engine\":\"partclone\"}')");
    }
    $_POST += ['engine' => 'wim', 'winpever' => \FOG\Util\ImagingEngine::WINPE_PROTOCOLS[0]];
    $out = $checkIn($a, true);
    unset($_POST['engine'], $_POST['winpever']);
    $t->check("$what: WinPE is refused before the step" . $say($out), 0 !== strpos($out, '##@GO') && [1, 1, 1, 0] === $task($a));
    $out = $checkIn($a, true);
    $t->check("$what: FOS gets the step" . $say($out), '##@GO' === $out && [3, 1, 1, 1] === $task($a));
}
$set('before', $closed);

// ----------------------------------------------------- the window and the limit

list($ms, $a, $b) = $session(2);
$checkIn($b);
$out = $checkIn($a, true);
$t->check('closed window: no step and no wait' . $say($out), '##@GO nofirmware' === $out && [1, 0, 0, 0] === $task($a));
$t->check('closed window: the task log says why' . $say($warnings($a)), 1 === count($warnings($a)) && false !== strpos($warnings($a)[0], 'server time'));
$t->check('closed window: a lost answer is given again, and logged once', '##@GO nofirmware' === $checkIn($a, true) && 1 === count($warnings($a)));
$out = $checkIn($a);
$t->check('closed window: the host joins beside another' . $say($out), '##@GO' === $out && 2 === $mc($ms)[0]);

$other->exec('UPDATE tasks SET taskStateID = 4');
$set('before', '', '1');
list($ms, $a, $b, $c) = $session(3);
$checkIn($a, true);
$out = $checkIn($b, true);
$t->check('limit: a host in the step takes the slot' . $say($out), '##@GO nofirmware' === $out);
$checkIn($a);
$out = $checkIn($c, true);
$t->check('limit: a host that joined gives it back' . $say($out), '##@GO' === $out);

// --------------------------------------------------- the session did not wait

$set('before');
list($ms, $a, $b, $c) = $session(3);
$checkIn($a, true);
$checkIn($b);
$other->exec("UPDATE multicastSessions SET msSenderPID = 7, msTransferStart = '2026-01-01 00:00:00' WHERE msID = $ms");
$out = $checkIn($a);
$t->check('the session started: FOS is told to stop' . $say($out), 0 === strpos($out, '##@FAIL '));
$t->check('and the host did not join', 1 === $mc($ms)[0] && 1 === $task($a)[3]);
(new MulticastSession($ms))->complete(true);
$t->check(
    'the sender ends: the host in the step keeps its task, one that never came does not' . $say([$task($a)[0], $task($b)[0], $task($c)[0]]),
    [3, 3, 5] === [$task($a)[0], $task($b)[0], $task($c)[0]]
);
$out = $checkIn($a);
$t->check('a session that is complete does not start again for it' . $say($out), 0 === strpos($out, '##@FAIL ') && 4 === $mc($ms)[1]);
list($ms, $a, $b) = $session(2);
$checkIn($a, true);
$checkIn($b);
(new MulticastSession($ms))->complete();
$t->check(
    'an ended session does not complete a host in the step' . $say([$task($a)[0], $task($b)[0]]),
    [3, 4] === [$task($a)[0], $task($b)[0]]
);
$t->check('which still finds the session', 1 === count($rows("SELECT 1 FROM multicastSessionsAssoc WHERE msID = $ms AND tID = $a")));

// The session starts again for another host. It keeps the transfer time of its
// last sender until the next one starts.
list($ms, $a, $b) = $session(2);
$checkIn($a, true);
$other->exec("UPDATE multicastSessions SET msState = 1, msClients = 1, msSenderPID = 0, msTransferStart = '2026-01-01 00:00:00' WHERE msID = $ms");
$out = [$checkIn($b, true), $checkIn($a)];
$t->check('a session that waits again takes hosts from the step' . $say($out), ['##@GO', '##@GO'] === $out && 2 === $mc($ms)[0]);

// ------------------------------------------- too late before the step begins

list($ms, $a, $b) = $session(2);
$checkIn($b);
$other->exec("UPDATE multicastSessions SET msSenderPID = 7, msTransferStart = '2026-01-01 00:00:00' WHERE msID = $ms");
$out = [$checkIn($a, true), $checkIn($a, true)];
$t->check('a host that is too late updates nothing, also after a lost answer' . $say($out), ['##@GO nofirmware', '##@GO nofirmware'] === $out);
$t->check('and may not fetch firmware', !FirmwareCache::isCacheTask(new Task($a)));
$out = $checkIn($a);
$t->check('its next check-in fails the task' . $say($out), 0 === strpos($out, '##@FAIL ') && 1 === $mc($ms)[0]);

// ----------------------------------------------- who has arrived: Start Now

$startNow = static function ($ms) {
    ob_start();
    try {
        return (new MulticastSession($ms))->startNow();
    } catch (\Exception $e) {
        return $e->getCode();
    } finally {
        ob_end_clean();
    }
};
list($ms, $a, $b, $c) = $session(3);
$checkIn($a, true);
$out = $startNow($ms);
$t->check('Start Now with only a host in the step: 409, nobody joined' . $say($out), 409 === $out && 3 === $task($a)[0]);
$checkIn($b);
$t->check('only the host that joined has arrived', [$b] === MulticastSession::arrivedTaskIDs([$a, $b, $c]));
$payload = new \ReflectionMethod('FOG\Pages\TaskManagement', '_sessionPayload');
$payload->setAccessible(true);
$got = $payload->invoke(null, $ms, (object)$other->query("SELECT msID id, msState stateID, msImage image FROM multicastSessions WHERE msID = $ms")->fetch(\PDO::FETCH_ASSOC));
$got = [array_column($got['clients'], 'state'), $got['counts']['running'], $got['counts']['checkedin'], $got['counts']['queued']];
$t->check('the session page shows who updates, and waits for it' . $say($got), [['Updating firmware', 'In-Progress', 'Queued'], 1, 1, 1] === $got);
$out = $startNow($ms);
$got = [$task($a)[0], $task($b)[0], $task($c)[0]];
$t->check('Start Now leaves out the host in the step and the one that never came' . $say([$out, $got]), 2 === $out && [5, 3, 5] === $got);
$out = $checkIn($a);
$t->check('and the host in the step does not join after it' . $say($out), 0 !== strpos($out, '##@GO') && 1 === $mc($ms)[0]);

// ------------------------------------------------------------------ older FOS

list($ms, $a) = $session(1);
$out = $checkIn($a);
$t->check('an older FOS joins without the step' . $say($out), '##@GO' === $out && [3, 0, 0, 0] === $task($a) && 1 === $mc($ms)[0]);
$t->check('and the task log says so' . $say($warnings($a)), 1 === count($warnings($a)) && false !== strpos($warnings($a)[0], 'skips the firmware updates'));

// ------------------------------------------------------------------- canceled

list($ms, $a) = $session(1);
$other->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $a");
$out = $checkIn($a, true);
$t->check('a canceled task does not start the step' . $say($out), 0 !== strpos($out, '##@GO') && 5 === $task($a)[0]);

$set('off');
$t->check('a deploy without a minimum logs no firmware text', 0 < (int)$other->query(
    "SELECT COUNT(*) FROM taskLog WHERE logType = 'state' AND taskStateID = 3 AND COALESCE(logText, '') = ''"
)->fetchColumn() && 0 === (int)$other->query(
    "SELECT COUNT(*) FROM taskLog WHERE logText LIKE '%Firmware verification%'"
)->fetchColumn());
// What a failed task tells everybody else.
$events = new class {
    public $sent = [];

    public function notify($event, $data = [])
    {
        $this->sent[] = [$event, $data['HostName'] ?? '', $data['Reason'] ?? ''];
    }
};
FogTestHarness::setStatic('FOGBase', 'EventManager', $events);
// Held removals of the U-Boot TFTP files: the test has no TFTP server.
$tftp = static function ($value = null) {
    $held = new \ReflectionProperty('FOG\Boot\UbootTftpSync', '_held');
    if (PHP_VERSION_ID < 80100) {
        $held->setAccessible(true);
    }
    $got = $held->getValue();
    if (null === $got && null !== $value) {
        \FOG\Boot\UbootTftpSync::hold();
    }
    $held->setValue(null, $value);
    if (null !== $got && null === $value) {
        \FOG\Boot\UbootTftpSync::release();
    }
    return $got;
};
// The steps after a failure, for one task: notices, audit rows, error rows.
$after = static function ($id) use ($events, $rows) {
    $host = $rows("SELECT hostName FROM hosts JOIN tasks ON taskHostID = hostID WHERE taskID = $id")[0][0];
    return [
        array_values(array_filter($events->sent, static function ($sent) use ($host) {
            return 'HOST_IMAGE_FAIL' === $sent[0] && $host === $sent[1];
        })),
        (int)$rows("SELECT COUNT(*) FROM auditLog WHERE alType = 'task.failed' AND alSubjectID = $id")[0][0],
        array_column($rows("SELECT logText FROM taskLog WHERE taskID = $id AND logType = 'error'"), 0),
    ];
};
// The types of the task log rows that contain the reason, and the number of
// state rows for Failed.
$refusalRows = static function ($id, string $reason) use ($other, $rows): array {
    $found = $other->prepare('SELECT logType FROM taskLog WHERE taskID = ? AND INSTR(logText, ?) > 0 ORDER BY id');
    $found->execute([$id, $reason]);
    return [
        $found->fetchAll(\PDO::FETCH_COLUMN),
        (int)$rows("SELECT COUNT(*) FROM taskLog WHERE taskID = $id AND logType = 'state' AND taskStateID = "
            . (int)TaskState::getFailedState())[0][0],
    ];
};
// The lines of a task in fosreports.log.
@mkdir(FOG_LOG_DIR . '/' . TaskError::LOG_SUBDIR, 0700, true);
$reports = static function ($id): array {
    $file = FOG_LOG_DIR . '/' . TaskError::LOG_SUBDIR . '/' . TaskError::LOG_FILE;
    return array_values(preg_grep("/\\(task $id\\): /", is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : []));
};
// The number of hosts a session expects.
$expects = static function ($ms) use ($rows): int {
    return (int)$rows("SELECT msSessClients FROM multicastSessions WHERE msID = $ms")[0][0];
};
$guid = '12345678-1111-2222-aaaa-123456789abc';
$other->prepare('INSERT INTO hardwareModelFirmwareMinimums (hfmModelID, hfmGuid, hfmVersion, hfmVersionFormat) VALUES (1, ?, ?, ?)')
    ->execute([$guid, '1.2.3', 'triplet']);
[$ms, $first, $second] = $session(2);
$other->exec("UPDATE multicastSessions SET msSessClients = 2 WHERE msID = $ms");
$notJoined = $mc($ms)[0];
$other->exec("UPDATE hosts JOIN tasks ON taskHostID = hostID SET hostHardwareModelID = 1 WHERE taskID IN ($first, $second)");
$scan = static function (string $version) use ($guid): string {
    return (string)json_encode(['Devices' => [[
        'DeviceId' => str_repeat('a', 40), 'Name' => 'System firmware', 'Guid' => [$guid],
        'Version' => $version, 'VersionFormat' => 'triplet',
    ]]]);
};
foreach ([$first => '1.2.2', $second => '1.2.3'] as $id => $version) {
    $client = new Task($id);
    $hostID = (int)$client->get('hostID');
    $token = FirmwareObservation::newBoot($client, true);
    $request = [ReportToken::FIELD => $token];
    $prepared = $checkIn($id, false, $request + ['firmware_verification' => 'prepare']);
    $t->check('required firmware prepares even when automatic updates are off' . $say($prepared),
        '##@VERIFY nofirmware' === $prepared && $notJoined === $mc($ms)[0]
        && [] === MulticastSession::arrivedTaskIDs([$id]));
    $pending = $other->prepare("SELECT COUNT(*) FROM taskLog WHERE taskID = ? AND logText = 'Firmware verification: Verification pending'");
    $checkIn($id, false, $request + ['firmware_verification' => 'prepare']);
    $pending->execute([$id]);
    $t->check('retrying preparation records the pending status only once', 1 === (int)$pending->fetchColumn());
    $t->check('preparation alone does not grant content access', null === FirmwareObservation::withAdmission($id, $hostID, $token, static function (): bool {
        return true;
    }));
    $t->check('the current boot can submit its final firmware observation', FirmwareObservation::record($id, $hostID, $token, $scan($version)));
    $tftp([]);
    $admission = $checkIn($id, false, $request + ['firmware_verification' => 'admit']);
    $removed = $tftp();
    if ($id === $first) {
        $notices = $after($id);
        $t->check('the refusal does what follows every failed deploy, once' . $say([$notices, $removed]),
            1 === count($notices[0]) && false !== strpos($notices[0][0][2], '1.2.2')
            && 1 === $notices[1] && 1 === count($notices[2]) && [$hostID] === array_map('intval', $removed));
        $t->check('the notice starts with the firmware result', 0 === strpos($notices[2][0], 'Firmware verification: Below required minimum. '));
        $lines = $reports($id);
        $t->check('fosreports.log has one line with the host, the task and the reason' . $say($lines), 1 === count($lines)
            && false !== strpos($lines[0], "FOG: error reported by host mc$hostID (task $id): Firmware verification: Below"));
        $t->check('the session expects one host less, once' . $say($expects($ms)), 1 === $expects($ms));
        $t->check('the low-version host is refused without joining' . $say($admission),
            0 === strpos($admission, '##@FAIL Firmware for System firmware is 1.2.2') && $notJoined === $mc($ms)[0]);
        $t->check('refusal releases just the low-version host from the session',
            [$second] === array_map('intval', (new MulticastSession($ms))->getAssociatedTaskIDs()));
        $failedState = (int)TaskState::getFailedState();
        $text = (string)$other->query("SELECT logText FROM taskLog WHERE taskID = $id AND taskStateID = $failedState ORDER BY id DESC LIMIT 1")->fetchColumn();
        $t->check('the refusal keeps the decisive result and both versions', false !== strpos($text, 'Below required minimum')
            && false !== strpos($text, '1.2.2') && false !== strpos($text, '1.2.3'));
        [$reasonTypes, $failedRows] = $refusalRows($id, substr($admission, 8));
        $t->check('the task log has the reason once, as an error' . $say($reasonTypes), ['error'] === $reasonTypes);
        $t->check('and one state row for Failed' . $say($failedRows), 1 === $failedRows);
    } else {
        $t->check('the other participant joins and can obtain its image offer' . $say($admission),
            '##@GO' === $admission && 1 === $mc($ms)[0]
            && true === FirmwareObservation::withAdmission($id, $hostID, $token, static function (): bool {
                return true;
            }));
        $t->check('retrying the answer in the same boot does not join twice',
            '##@GO' === $checkIn($id, false, $request + ['firmware_verification' => 'admit']) && 1 === $mc($ms)[0]);
        $t->check('the committed handoff stores the compliant status', 'Firmware verification: Compliant' ===
            $other->query("SELECT logText FROM taskLog WHERE taskID = $id ORDER BY id DESC LIMIT 1")->fetchColumn());
        $renewed = FirmwareObservation::newBoot(new Task($id), true);
        $t->check('a new boot stops the previous image offer', $renewed !== $token
            && null === FirmwareObservation::withAdmission($id, $hostID, $token, static function (): bool {
                return true;
            }));
    }
}

[$ms, $unknown] = $session(1);
$unknownTask = new Task($unknown);
$unknownHost = (int)$unknownTask->get('hostID');
$other->exec("UPDATE hosts SET hostHardwareModelID = 1 WHERE hostID = $unknownHost");
$unknownToken = FirmwareObservation::newBoot($unknownTask, true);
$unknownRequest = [ReportToken::FIELD => $unknownToken];
$checkIn($unknown, false, $unknownRequest + ['firmware_verification' => 'prepare']);
FirmwareObservation::record($unknown, $unknownHost, $unknownToken, str_replace($guid, '87654321-1111-2222-aaaa-123456789abc', $scan('1.2.3')));
$refused = $checkIn($unknown, false, $unknownRequest + ['firmware_verification' => 'admit']);
$logText = (string)$other->query("SELECT logText FROM taskLog WHERE taskID = $unknown ORDER BY id DESC LIMIT 1")->fetchColumn();
$t->check('a missing required device reports unknown inventory with its GUID', 0 === strpos($refused, '##@FAIL ')
    && false !== strpos($logText, 'Unknown or outdated inventory') && false !== strpos($logText, $guid));

// ------------------------------- PHP stops after the refusal is committed

[$ms, $stopped, $peer] = $session(2);
$other->exec("UPDATE multicastSessions SET msSessClients = 2 WHERE msID = $ms");
$stoppedTask = new Task($stopped);
$stoppedHost = (int)$stoppedTask->get('hostID');
$other->exec("UPDATE hosts SET hostHardwareModelID = 1 WHERE hostID = $stoppedHost");
$stoppedToken = FirmwareObservation::newBoot($stoppedTask, true);
$stoppedRequest = [ReportToken::FIELD => $stoppedToken];
$checkIn($stopped, false, $stoppedRequest + ['firmware_verification' => 'prepare']);
FirmwareObservation::record($stopped, $stoppedHost, $stoppedToken, $scan('1.2.2'));
// Not a list, so the first step after the commit throws and the rest do not run.
// PHP 7.4 only warns there, so the handler throws.
$tftp('stop');
set_error_handler(static function ($level, $text) {
    if (0 === strpos($text, 'array_merge()')) {
        throw new \TypeError($text);
    }
    return false;
});
$out = $checkIn($stopped, false, $stoppedRequest + ['firmware_verification' => 'admit']);
restore_error_handler();
$tftp();
$t->check('the steps after the commit did not run' . $say($after($stopped)), 0 === strpos($out, '##@FAIL ')
    && 6 === $task($stopped)[0] && [[], 0, []] === $after($stopped));
$t->check('the failed host is out of the session all the same, and is counted once' . $say($expects($ms)),
    [$peer] === array_map('intval', (new MulticastSession($ms))->getAssociatedTaskIDs()) && 1 === $expects($ms));

// ------------------------------------- a host of a stream that has ended

[$ms, $back] = $session(1);
$backHost = (int)(new Task($back))->get('hostID');
$other->exec("UPDATE hosts SET hostHardwareModelID = 1 WHERE hostID = $backHost");
$joined = "UPDATE tasks SET taskStateID = 3, taskFirmwareStage = 2, taskCheckIn = '2026-01-01 10:00:00' WHERE taskID = $back";
$other->exec($joined);
$boot = static function ($id, $phase, $token = null) use ($checkIn) {
    $token = $token ?? FirmwareObservation::newBoot(new Task($id), true);
    return [$checkIn($id, false, [ReportToken::FIELD => $token, 'firmware_verification' => $phase]), $token];
};
$other->exec("UPDATE multicastSessions SET msState = 1, msClients = 1, msCompleteDateTime = '2026-01-01 09:00:00' WHERE msID = $ms");
[$out] = $boot($back, 'prepare');
$t->check('a host that joined this stream cannot prepare again' . $say($out), 0 === strpos($out, '##@FAIL ') && [3, 0, 0, 2] === $task($back));
$other->exec("UPDATE multicastSessions SET msCompleteDateTime = '2026-01-01 11:00:00' WHERE msID = $ms");
$other->exec("UPDATE multicastSessions SET msSenderPID = 7, msTransferStart = '2026-01-01 12:00:00' WHERE msID = $ms");
[$out] = $boot($back, 'prepare');
$t->check('nor can a host of an ended stream while the next one transfers' . $say($out), 0 === strpos($out, '##@FAIL ') && [3, 0, 0, 2] === $task($back));
$other->exec("UPDATE multicastSessions SET msSenderPID = 0 WHERE msID = $ms");
[$out, $token] = $boot($back, 'prepare');
$t->check('a host of an ended stream prepares for the next one' . $say($out), '##@VERIFY nofirmware' === $out && 1 === $mc($ms)[0]);
$checkedIn = $rows("SELECT taskCheckIn FROM tasks WHERE taskID = $back")[0][0];
$t->check('it keeps its stage and its check-in time' . $say($checkedIn), [3, 0, 0, 2] === $task($back) && '2026-01-01 10:00:00' === $checkedIn);
FirmwareObservation::record($back, $backHost, $token, $scan('1.2.3'));
// The next stream starts to transfer while this host verifies.
$other->exec("UPDATE multicastSessions SET msSenderPID = 7 WHERE msID = $ms");
[$out] = $boot($back, 'admit', $token);
$t->check('it does not join a stream that transfers by then' . $say($out), false !== strpos($out, 'cannot rejoin') && 1 === $mc($ms)[0]);
$other->exec("UPDATE multicastSessions SET msSenderPID = 0 WHERE msID = $ms");
[$out] = $boot($back, 'admit', $token);
$t->check('and joins it' . $say($out), '##@GO' === $out && 2 === $mc($ms)[0] && 2 === $task($back)[3]);
// The whole session is Complete when the host comes back.
$other->exec("UPDATE multicastSessions SET msState = 4, msClients = 0, msCompleteDateTime = '2026-01-01 11:00:00' WHERE msID = $ms");
[$out] = $boot($back, 'prepare');
$t->check('a host that joined after the end of a Complete session is refused' . $say($out), 0 === strpos($out, '##@FAIL ') && 4 === $mc($ms)[1]);
$other->exec($joined);
[$out, $token] = $boot($back, 'prepare');
$t->check('a host of a Complete session prepares' . $say($out), '##@VERIFY nofirmware' === $out && [0, 4] === $mc($ms));
FirmwareObservation::record($back, $backHost, $token, $scan('1.2.3'));
[$out] = $boot($back, 'admit', $token);
$t->check('and its admission starts the session again' . $say($out), '##@GO' === $out && [1, 3] === $mc($ms) && 2 === $task($back)[3]);
$other->exec('ALTER TABLE tasks RENAME COLUMN taskFirmwareVerification TO away');
[$out] = $boot($back, 'admit', $token);
$other->exec('ALTER TABLE tasks RENAME COLUMN away TO taskFirmwareVerification');
$t->check('a database error reaches FOS as a plain text that it retries' . $say($out),
    'The server could not read its database. Try again.' === $out && 3 === $task($back)[0]);

// ------------------------------------------------- unicast, one slot (#3148)

FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    public function isAvailable($ip, $timeout = 1, $port = -1): array
    {
        return [true];
    }
});
$other->exec('UPDATE tasks SET taskStateID = 4');
$other->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 1');
$other->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, 1)');
$unicast = static function () use ($session, $other): array {
    [, $id] = $session(1);
    $hostID = (int)(new Task($id))->get('hostID');
    $other->exec("UPDATE hosts SET hostHardwareModelID = 1 WHERE hostID = $hostID");
    $other->exec("DELETE FROM multicastSessionsAssoc WHERE tID = $id");
    $other->exec("UPDATE tasks SET taskTypeID = 1, taskNFSGroupID = 1, taskNFSMemberID = 1 WHERE taskID = $id");
    return [$id, $hostID];
};
[$a, $aHost] = $unicast();
[$b] = $unicast();
[$out, $aToken] = $boot($a, 'prepare');
$t->check('host A prepares and takes the slot' . $say($out), '##@VERIFY nofirmware' === $out && 3 === $task($a)[0]);
[$out, $bToken] = $boot($b, 'prepare');
$t->check('host B waits for it' . $say($out), 0 === strpos($out, 'No open slots') && 2 === $task($b)[0]);
// The scan takes longer than one second, so B got in line before the admit.
$other->exec("UPDATE tasks SET taskScheduledStartTime = taskScheduledStartTime - INTERVAL 20 SECOND WHERE taskID = $b");
FirmwareObservation::record($a, $aHost, $aToken, $scan('1.2.3'));
[$out] = $boot($a, 'admit', $aToken);
$t->check('host A keeps its slot when it is admitted' . $say($out), '##@GO' === $out && 3 === $task($a)[0]);
[$out] = $boot($b, 'prepare', $bToken);
$t->check('and host B still waits' . $say($out), 0 === strpos($out, 'No open slots') && 2 === $task($b)[0]);

// ------------------------------------------- a refusal of a unicast deploy

$other->exec("UPDATE tasks SET taskStateID = 4 WHERE taskID IN ($a, $b)");
$set('after');
[$c, $cHost] = $unicast();
[, $token] = $boot($c, 'prepare');
FirmwareObservation::record($c, $cHost, $token, $scan('1.2.2'));
$tftp([]);
[$out] = $boot($c, 'admit', $token);
$removed = $tftp([]);
$notices = $after($c);
$t->check('a refused unicast deploy fails and tells everybody once' . $say([$out, $notices, $removed]),
    0 === strpos($out, '##@FAIL ') && 6 === $task($c)[0] && 1 === count($notices[0]) && 1 === $notices[1]
    && 1 === count($notices[2]) && [$cHost] === array_map('intval', $removed));
// FOS reports the refusal as an error next. A firmware task made here would be
// the active task of the host then, and that report would fail it.
$t->check('it queues no task that the error report of FOS would fail', 0 === (int)$rows(
    "SELECT COUNT(*) FROM tasks WHERE taskHostID = $cHost AND taskID <> $c"
)[0][0]);
$reason = substr($out, 8);
[$reasonTypes, $failedRows] = $refusalRows($c, $reason);
$t->check('the task log of the unicast deploy has the reason once, as an error' . $say($reasonTypes), ['error'] === $reasonTypes);
$t->check('and one state row for Failed' . $say($failedRows), 1 === $failedRows);
$t->check('the reason stays with the ended task', $reason === FirmwareObservation::refusedReason($cHost, $token));
$t->check('for the token of that boot only', '' === FirmwareObservation::refusedReason($cHost, '')
    && '' === FirmwareObservation::refusedReason($cHost, str_repeat('a', 64))
    && '' === FirmwareObservation::refusedReason($aHost, $token));
$boot($c, 'admit', $token);
$t->check('a second admit of the ended task repeats nothing', $notices === $after($c) && [] === $tftp());
$other->exec("INSERT INTO tasks (taskHostID, taskStateID, taskTypeID) VALUES ($cHost, 1, 1)");
$t->check('and a newer task of the host ends it', '' === FirmwareObservation::refusedReason($cHost, $token));

// ------------------------------------- the minimums cannot be read (#3148)

[$d] = $unicast();
$other->exec('RENAME TABLE hardwareModelFirmwareMinimums TO minimumsAway');
$other->exec('CREATE TABLE hardwareModelFirmwareMinimums (hfmModelID int)');
[$out] = $boot($d, 'prepare');
$t->check('a failed read stops the check-in with a plain text that FOS retries' . $say($out),
    'The firmware minimums could not be read. Try again.' === $out && 1 === $task($d)[0]);
$other->exec('DROP TABLE hardwareModelFirmwareMinimums');
[$out] = $boot($d, '');
$t->check('without the table the deploy starts as it did before it' . $say($out), '##@GO' === $out);
$other->exec('RENAME TABLE minimumsAway TO hardwareModelFirmwareMinimums');
$set('off');
$other->exec('UPDATE tasks SET taskStateID = 4');
$other->exec('UPDATE nfsGroupMembers SET ngmMaxClients = 10');

// The optional cross-repository test uses the real FOS report transport and
// check-in loop, the real Core handlers, and a loopback-only test server.
if (getenv('FOG_TEST_FOS_TREE')) {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    if (!$probe) {
        throw new \RuntimeException('Could not allocate a loopback listener for the FOS test.');
    }
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $serverLog = tempnam(sys_get_temp_dir(), 'fog-firmware-http-');
    if (false === $address || false === $serverLog) {
        throw new \RuntimeException('Could not initialize the FOS HTTP test.');
    }
    $serverEnv = ['FOG_TEST_FIRMWARE_DB' => $db] + getenv();
    $server = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0', '-S', $address, __DIR__ . '/lib/firmware-deploy-http.php'], [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', $serverLog, 'a'], 2 => ['file', $serverLog, 'a'],
    ], $serverPipes, null, $serverEnv);
    if (!is_resource($server)) {
        throw new \RuntimeException('Could not start the FOS HTTP test server.');
    }
    register_shutdown_function(static function () use ($server, $serverLog): void {
        proc_terminate($server);
        proc_close($server);
        unlink($serverLog);
    });
    for ($wait = 0; $wait < 40; $wait++) {
        $ready = @stream_socket_client('tcp://' . $address, $number, $error, 0.1);
        if ($ready) {
            fclose($ready);
            break;
        }
        usleep(50000);
    }
    $runFos = static function (Task $task, string $report, string $version, bool $prepareOnly = false) use ($scan, $address, $other, $serverLog): array {
        $mac = $other->query('SELECT hmMAC FROM hostMAC WHERE hmHostID = ' . (int)$task->get('hostID'))->fetchColumn();
        $env = [
            'FOG_TEST_REPORT_TOKEN' => $report,
            'FOG_TEST_HTTP' => 'http://' . $address,
            'FOG_TEST_MAC' => (string)$mac,
            'FOG_TEST_SCAN' => $scan($version),
            'FOG_TEST_CHECKIN' => $task->isMulticast() ? 'mc_checkin.php' : 'Pre_Stage1.php',
            'FOG_TEST_PREPARE_ONLY' => $prepareOnly ? '1' : '0',
        ] + getenv();
        $process = proc_open(['timeout', '420', 'bash', __DIR__ . '/lib/firmware-deploy-fos.sh'], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, null, $env);
        if (!is_resource($process)) {
            return [1, 'Could not start the FOS check-in process.'];
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $result = proc_close($process);
        return [$result, $output . (0 !== $result && 3 !== $result ? substr((string)file_get_contents($serverLog), -1400) : '')];
    };
    foreach ([TaskType::DEPLOY, TaskType::DEPLOY_DEBUG, TaskType::MULTICAST] as $type) {
        [$ms, $id] = $session(1);
        $other->exec("UPDATE hosts JOIN tasks ON taskHostID = hostID SET hostHardwareModelID = 1 WHERE taskID = $id");
        $other->exec("UPDATE tasks SET taskTypeID = $type WHERE taskID = $id");
        $client = new Task($id);
        $old = FirmwareObservation::newBoot($client, true);
        $original = $runFos($client, $old, '1.2.2', true);
        $hostID = (int)$client->get('hostID');
        $t->check('FOS can prepare the first boot of type ' . $type . $say($original), 0 === $original[0]);
        $t->check('the previous boot had a stored scan', FirmwareObservation::record($id, $hostID, $old, $scan('1.2.3')));
        $new = FirmwareObservation::newBoot($client, true);
        if (TaskType::DEPLOY === $type) {
            $started = $runFos($client, $new, '1.2.3', true);
            $t->check('a current boot can lose the acknowledgment for a compliant scan',
                0 === $started[0] && FirmwareObservation::record($id, $hostID, $new, $scan('1.2.3')));
        }
        $result = $runFos($client, $new, TaskType::DEPLOY_DEBUG === $type ? '1.2.2' : '1.2.4');
        $t->check('the real FOS and Core decide the new boot of type ' . $type . $say($result),
            TaskType::DEPLOY_DEBUG === $type
                ? 3 === $result[0] && false !== strpos($result[1], 'requires at least 1.2.3')
                : 0 === $result[0] && false !== strpos($result[1], 'ADMITTED'));
        if (TaskType::DEPLOY === $type) {
            $t->check('an HTTP 409 leaves the decision to the current stored scan',
                false !== strpos($result[1], 'OBSERVATION CONFLICT') && false !== strpos($result[1], 'ADMITTED'));
        }
        $t->check('the previous boot has no remaining image admission',
            $old !== $new && null === FirmwareObservation::withAdmission($id, $hostID, $old, static function (): bool {
                return true;
            }));
    }
}
$t->finish();
