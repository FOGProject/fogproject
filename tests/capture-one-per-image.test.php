<?php
/**
 * One capture task for an image at a time (#2961, ADR 0060).
 *
 * THE RISK. Two captures of one image write one folder. Both finish by
 * renaming their upload into it, so the second overwrites the first, and the
 * newest-copy flag names a group whose files are a mix of two captures.
 * Host::createImagePackage() now refuses a capture while another host has a
 * queued, checked-in or running capture (or debug capture) of the image, and
 * writes nothing. The Group capture arm does the same (the second half of
 * this file is tests/group-capture-tasking.test.php, section 4).
 *
 * Drives the real method against the suite's fake database, as
 * tests/host-disk-select-tasking.test.php does. The other host's capture is a
 * fixture row: the SQL that finds it runs in tests/image-source-db.test.php
 * (16 and 16b to 16f).
 *
 *  - host 1 captures image 7 while host 2 has a capture of it: refused with
 *    "Image win already has a capture task (host host2). Cancel it first.",
 *    and no task row, no update
 *  - the same call with no other capture: created
 *  - a deploy of the image while a capture runs: created
 *  - host 1 already has an active task: that refusal wins, even with another
 *    host's capture present. It names the task's type, state and creation
 *    time, the time as the task list shows it, and drops the details it
 *    cannot read (#4015)
 *  - the refusal is a plain \Exception, which the TaskScheduler logs as
 *    "Skipping scheduled task" and goes on to the next task
 *
 * Usage: php tests/capture-one-per-image.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Base\FOGManagerController;
use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('capture-one-per-image');
$db = FogTestHarness::fakeDb();

/**
 * Stands in for FOGURLRequests: the storage node is always reachable.
 */
class AlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new AlwaysOnline());
// A user with full access: the refusal names only what the user may see.
FogTestHarness::setStatic('FOGBase', 'FOGUser', (new User())->set('id', 1)->set('name', 'admin'));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$fails = [];
$checks = 0;
function check($what, $ok, &$fails, &$checks)
{
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
}

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it.
 */
function row($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

// Another host's capture of the image, as ImageSource::activeCapture() reads
// it: set to [['hid' => 2, 'hname' => 'host2']] by a case.
$GLOBALS['otherCapture'] = [];
// Set to give host 1 a live task of its own.
$GLOBALS['hostBusy'] = false;

$imageRow = row('Image', ['imageID' => 7, 'imageName' => 'win',
    'imagePath' => 'win', 'imageEnabled' => 1, 'imageTypeID' => 1,
    'imagePartitionTypeID' => 1, 'imageOSID' => 9, 'imageFormat' => 0,
    'imageProtect' => 0,
    'imageTypeName' => 'Single Disk', 'imageTypeValue' => 'n',
    'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]);
$selectedImage = array_replace($imageRow, [
    'imageID' => 8, 'imageName' => 'selected', 'imagePath' => 'selected',
]);
$protectedImage = array_replace($imageRow, [
    'imageID' => 9, 'imageName' => 'protected', 'imagePath' => 'protected',
    'imageProtect' => 1,
]);
$macRow = row('MACAddressAssociation', ['hmID' => 1, 'hmHostID' => 1,
    'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]);
$fixture = [
    'hosts' => [
        array_merge($imageRow, $macRow, row('Host', ['hostID' => 1,
            'hostName' => 'host1', 'hostImage' => 7, 'hostPending' => 0])),
    ],
    'hostMAC' => [$macRow],
    'images' => [$imageRow, $selectedImage, $protectedImage],
    'imageGroupAssoc' => [
        ['igaID' => 1, 'igaImageID' => 7, 'igaStorageGroupID' => 3, 'igaPrimary' => 1, 'igaNewest' => 0, 'igaNewestSince' => null],
        ['igaID' => 2, 'igaImageID' => 8, 'igaStorageGroupID' => 3, 'igaPrimary' => 1, 'igaNewest' => 0, 'igaNewestSince' => null],
        ['igaID' => 3, 'igaImageID' => 9, 'igaStorageGroupID' => 3, 'igaPrimary' => 1, 'igaNewest' => 0, 'igaNewestSince' => null],
    ],
    'nfsGroups' => [row('StorageGroup', ['ngID' => 3, 'ngName' => 'default'])],
    'nfsGroupMembers' => [row('StorageNode', ['ngmID' => 5,
        'ngmMemberName' => 'master', 'ngmGroupID' => 3, 'ngmIsMasterNode' => 1,
        'ngmIsEnabled' => 1, 'ngmHostname' => '10.0.0.1', 'ngmInterface' => 'eth0',
        'ngmRootPath' => '/images', 'ngmFTPPath' => '/images', 'ngmUser' => 'fog',
        'ngmPass' => 'x', 'ngmMaxClients' => 10])],
    'taskTypes' => [
        row('TaskType', ['ttID' => 1, 'ttName' => 'Deploy', 'ttIcon' => 'd.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
        row('TaskType', ['ttID' => 2, 'ttName' => 'Capture', 'ttIcon' => 'c.png',
            'ttType' => 'up', 'ttIsAccess' => 'host']),
    ],
];
$db->pdo = new class($fixture) extends FogFakePdo {
    private $fx;
    public function __construct(array $fx)
    {
        $this->fx = $fx;
    }
    public function prepare($sql)
    {
        $placement = $this->legacyPlacementStatement($sql);
        if (null !== $placement) {
            return $placement;
        }
        $this->log[] = $sql;
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        preg_match('/FROM `(\w+)`/', $sql, $m);
        $rows = $this->fx[$m[1] ?? ''] ?? [];
        // The host's own live task, for the lists the router reads.
        if ('tasks' === ($m[1] ?? '') && $GLOBALS['hostBusy']
            && false === strpos($sql, 'AS `hname`')
        ) {
            $rows = [row('Task', ['taskID' => 9, 'taskHostID' => 1, 'taskStateID' => 1,
                'taskTypeID' => 2, 'taskName' => 'live'])];
        }
        if (preg_match('/`(\w+ID)` IN \(([^)]*)\)/', $sql, $in)) {
            $ids = array_map(function ($v) { return trim($v, "' "); }, explode(',', $in[2]));
            $rows = array_values(array_filter($rows, function ($r) use ($in, $ids) {
                return in_array((string)($r[$in[1]] ?? ''), $ids, true);
            }));
        }
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            $n = count($rows);
            return new FogFakeStatement([[0 => $n, 'cnt' => $n, 'total' => $n]]);
        }
        return new FogFakeStatement($rows);
    }
};

$inserts = [];
$updates = [];
$db->responder = function ($sql, $params) use ($fixture, &$inserts, &$updates) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        return [];
    }
    if (preg_match('/^\s*UPDATE `(\w+)`/i', $sql, $m)) {
        $updates[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        return [];
    }
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
        return null;
    }
    $table = $m[1];
    if (preg_match('/SELECT\s+COUNT/i', $sql)) {
        $n = count($fixture[$table] ?? []);
        return [['total' => $n, 'cnt' => $n, 0 => $n]];
    }
    if ('tasks' === $table) {
        // ImageSource::activeCapture(): the other host's capture, if a case
        // sets one.
        if (false !== strpos($sql, 'AS `hname`')) {
            return $GLOBALS['otherCapture'];
        }
        // The host's own live task.
        if ($GLOBALS['hostBusy']) {
            // A real load joins the task's type in; so does this row.
            $live = array_merge(
                row('TaskType', ['ttID' => 2, 'ttName' => 'Capture', 'ttIcon' => 'c.png',
                    'ttType' => 'up', 'ttIsAccess' => 'host']),
                row('TaskState', ['tsID' => 1, 'tsName' => 'Queued']),
                row('Task', ['taskID' => 9, 'taskHostID' => 1, 'taskStateID' => 1,
                    'taskTypeID' => 2, 'taskName' => 'live',
                    'taskCreateTime' => '2026-12-26 20:05:12'])
            );
            // The Task load reads one row; the id list reads a list.
            return 0 === strpos($sql, 'SELECT `tasks`.*') ? $live : [$live];
        }
        return [];
    }
    if ('globalSettings' === $table || 'snapinJobs' === $table
        || 'snapinTasks' === $table
    ) {
        return [];
    }
    $rows = $fixture[$table] ?? [];
    if (preg_match('/WHERE `(\w+)`=:id\b/', $sql, $m)) {
        $id = $params[':id'] ?? $params['id'] ?? null;
        foreach ($rows as $row) {
            if ((string)($row[$m[1]] ?? '') === (string)$id) {
                return $row;
            }
        }
        return [];
    }
    return $rows;
};

/**
 * The object the callers pass: the tasktype getter's output.
 */
function taskTypeObject($id)
{
    Route::indiv('tasktype', $id);
    return json_decode(Route::getData());
}

/**
 * Task host 1 through Host::createImagePackage(). Returns [the exception, or
 * null; the task rows written; the updates written].
 */
function taskHost($tasktype, ?int $captureImageID = null, bool $pending = false)
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $caught = null;
    $host = new Host(1);
    if ($pending) {
        $host->set('pending', 1);
    }
    try {
        $host->createImagePackage(
            $tasktype,
            'Task',
            false,
            false,
            false,
            false,
            'tester',
            '', false, false, false, false, 0, 0, false, 0, 0, 0, false, false,
            null, null, $captureImageID
        );
    } catch (\Exception $e) {
        $caught = $e;
    }
    $task = $host->get('task');
    return [$caught, countTaskRows($inserts), count($updates), $host, $task, $updates];
}

/**
 * How many INSERTs into `tasks` were written.
 *
 * @param array $inserts The recorded INSERTs.
 *
 * @return int
 */
function countTaskRows(array $inserts)
{
    $written = 0;
    foreach ($inserts as $ins) {
        if ('tasks' === $ins['table']) {
            $written++;
        }
    }
    return $written;
}

$deploy = taskTypeObject(1);
$capture = taskTypeObject(2);
check('fixture: tasktype 2 is a capture', $capture && $capture->isCapture, $fails, $checks);

// 1. No other capture: the capture is created.
list($e, $written, $updated) = taskHost($capture);
check('control: a capture with no other capture throws nothing (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e, $fails, $checks);
check('control: it writes a task row', 1 === $written, $fails, $checks);

// 2. Another host has a capture of the image.
$GLOBALS['otherCapture'] = [['hid' => 2, 'hname' => 'host2']];
list($e, $written, $updated) = taskHost($capture);
check(
    'a second capture of the image is refused and names the host (got: ' . ($e ? $e->getMessage() : 'no exception') . ')',
    null !== $e && 'Image win already has a capture task (host host2). Cancel it first.' === $e->getMessage(),
    $fails,
    $checks
);
check('the refusal is a plain exception, so the scheduler logs it and goes on', null !== $e && \Exception::class === get_class($e), $fails, $checks);
check('the refusal wrote no task row and made no update', 0 === $written && 0 === $updated, $fails, $checks);

// 3. A deploy of the image is not refused.
list($e, $written, $updated) = taskHost($deploy);
check('a deploy while a capture runs is not refused (got: ' . ($e ? $e->getMessage() : '') . ')', null === $e && 1 === $written, $fails, $checks);

// 4. The same host already has an active task: that message wins. The time is
// stored in UTC and FOG's time zone is Chicago.
FogTestHarness::setStatic('StorageEpoch', '_row', ['seBoundary' => '2000-01-01 00:00:00', 'seZone' => 'UTC']);
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');
$details = static function ($type, $state, $time) {
    return "This host already has an active task: $type ($state), created $time."
        . ' Wait for it to end, or cancel it under Tasks, Active Tasks.';
};
// The cell the Active Tasks list shows for the same stored value.
$listed = FOGManagerController::displayDates(
    [['createdTime' => '2026-12-26 20:05:12']],
    'tasks',
    [['dt' => 'createdTime', 'db' => 'taskCreateTime']]
)[0]['createdTime__display'] ?? '';
check("control: the list shows the time in Chicago (got: $listed)", false !== strpos($listed, '2:05:12 PM CST'), $fails, $checks);
$GLOBALS['hostBusy'] = true;
list($e, $written, $updated) = taskHost($capture);
check(
    're-tasking the same host names the task, its state and its time as listed (got: ' . ($e ? $e->getMessage() : 'no exception') . ')',
    null !== $e && $details('Capture', 'Queued', $listed) === $e->getMessage() && 0 === $written,
    $fails,
    $checks
);
$GLOBALS['hostBusy'] = false;

// 5. Capture a selected image without changing the registered host.
$GLOBALS['otherCapture'] = [];
list($e, $written, , $host, $task, $writes) = taskHost($capture, 8);
check('a selected capture uses the selected image on the task (got: ' . ($e ? $e->getMessage() : '') . ')',
    null === $e && 1 === $written && 8 === (int)$task->get('imageID') && 8 === (int)$task->getImage()->get('id'),
    $fails, $checks);
check('a selected capture preserves the host assignment',
    7 === (int)$host->get('imageID') && !in_array('hosts', array_column($writes, 'table'), true),
    $fails, $checks);

$GLOBALS['otherCapture'] = [['hid' => 2, 'hname' => 'host2']];
list($e, $written, $updated) = taskHost($capture, 8);
check('the capture conflict names the selected image',
    null !== $e && false !== strpos($e->getMessage(), 'Image selected already has a capture task')
    && 0 === $written && 0 === $updated, $fails, $checks);
$GLOBALS['otherCapture'] = [];

list($e, $written, $updated) = taskHost($capture, 9);
check('a protected selected image cannot be captured',
    null !== $e && false !== strpos($e->getMessage(), 'Image is protected')
    && 0 === $written && 0 === $updated, $fails, $checks);

foreach ([[$capture, 0], [$capture, 99], [$deploy, 8]] as [$type, $imageID]) {
    list($e, $written, $updated) = taskHost($type, $imageID);
    check('an invalid capture selection does not fall back to the assigned image',
        null !== $e && 0 === $written && 0 === $updated, $fails, $checks);
}
list($e, $written, $updated) = taskHost($capture, 8, true);
check('a pending host cannot create a selected capture',
    null !== $e && false !== strpos($e->getMessage(), 'A pending host')
    && 0 === $written && 0 === $updated, $fails, $checks);

// 6. The text for tasks that the database does not hand out.
$text = static function ($type, $state, $created) {
    $Task = (new Task())
        ->set('type', (new TaskType())->set('name', $type))
        ->set('state', (new TaskState())->set('name', $state))
        ->set('createdTime', $created);
    return Host::activeTaskMessage($Task);
};
$plain = 'This host already has an active task. Wait for it to end, or cancel it under Tasks, Active Tasks.';
$odd = 'Dep\'loy "100%" %s <b>';
check(
    'a type name with quotes, % and markup comes through unchanged (got: ' . $text($odd, 'Queued', '2026-12-26 20:05:12') . ')',
    $details($odd, 'Queued', $listed) === $text($odd, 'Queued', '2026-12-26 20:05:12'),
    $fails,
    $checks
);
foreach ([
    'a missing task type' => ['', 'Queued', '2026-12-26 20:05:12'],
    'a missing task state' => ['Deploy', '', '2026-12-26 20:05:12'],
    'an empty created time' => ['Deploy', 'Queued', ''],
    'a zero created time' => ['Deploy', 'Queued', '0000-00-00 00:00:00'],
    'an unreadable created time' => ['Deploy', 'Queued', 'not a date'],
] as $what => $args) {
    check("$what gives the text without details (got: " . $text(...$args) . ')', $plain === $text(...$args), $fails, $checks);
}

$GLOBALS['reported'] = true;
if ($fails) {
    fwrite(STDERR, "FAIL: capture one per image\n  - " . implode("\n  - ", $fails) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  capture one per image ($checks checks)\n";
FogTestHarness::verdict(0);
