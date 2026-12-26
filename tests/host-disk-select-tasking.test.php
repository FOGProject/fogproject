<?php
/**
 * Host::createImagePackage() and the "Choose the target disk at the client"
 * option (#2419).
 *
 * THE RULE. A single-host unicast Deploy of a single-disk image can ask FOS
 * to show a disk menu. The task stores the choice in tasks.taskDiskSelect.
 * Anything else is refused before a row is written:
 *  - a task type that is not a Deploy (a Capture);
 *  - a multicast task type;
 *  - an image of type mpa (multiple disks), whether the host's own image or
 *    the one the caller picked (#2213).
 * Without the option, the task row holds 0.
 *
 * Drives the real method against the suite's fake database, the way
 * tests/deploy-cancels-leftover-snapins.test.php does. The boot line is
 * covered by tests/hostinfo-kernel-parity.test.php.
 *
 * Usage: php tests/host-disk-select-tasking.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\Host;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

// createImagePackage() can end the process on some paths. A run that ends
// before its final report must fail, not pass with exit status 0.
$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('host-disk-select-tasking');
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

// Set to make the host's own image (id 7) an mpa image.
$GLOBALS['hostImageMpa'] = false;
$imageRow = row('Image', ['imageID' => 7, 'imageName' => 'win',
    'imagePath' => 'win', 'imageEnabled' => 1, 'imageTypeID' => 1,
    'imagePartitionTypeID' => 1, 'imageOSID' => 9, 'imageFormat' => 0,
    'imageProtect' => 0,
    'imageTypeName' => 'Single Disk', 'imageTypeValue' => 'n',
    'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]);
// Image 8 is an mpa image the caller can pick for one task.
$pickedRow = array_merge($imageRow, ['imageID' => 8, 'imageName' => 'multi',
    'imagePath' => 'multi', 'imageTypeID' => 2, 'imageTypeName' => 'Multiple Disk',
    'imageTypeValue' => 'mpa']);
$macRow = row('MACAddressAssociation', ['hmID' => 1, 'hmHostID' => 1,
    'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]);
$fixture = [
    'hosts' => [
        array_merge($imageRow, $macRow, row('Host', ['hostID' => 1,
            'hostName' => 'host1', 'hostImage' => 7, 'hostPending' => 0])),
    ],
    'hostMAC' => [$macRow],
    'images' => [$imageRow, $pickedRow],
    'imageGroupAssoc' => [
        ['igaID' => 1, 'igaImageID' => 7, 'igaStorageGroupID' => 3, 'igaPrimary' => 1],
        ['igaID' => 2, 'igaImageID' => 8, 'igaStorageGroupID' => 3, 'igaPrimary' => 1],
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
        row('TaskType', ['ttID' => 8, 'ttName' => 'Multicast', 'ttIcon' => 'm.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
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
    if ('globalSettings' === $table || 'tasks' === $table
        || 'snapinJobs' === $table || 'snapinTasks' === $table
    ) {
        // No setting, no active task, no queued snapin work.
        return [];
    }
    $rows = $fixture[$table] ?? [];
    if ($GLOBALS['hostImageMpa'] && in_array($table, ['hosts', 'images'], true)) {
        // Make image 7 an mpa image.
        $rows = array_map(function ($r) {
            return 7 === (int)($r['imageID'] ?? 0)
                ? array_merge($r, ['imageTypeID' => 2, 'imageTypeName' => 'Multiple Disk',
                    'imageTypeValue' => 'mpa']) : $r;
        }, $rows);
    }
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
 * The Task row (as the INSERT's bound values) written for one call.
 */
function taskRows(array $inserts)
{
    $rows = [];
    foreach ($inserts as $ins) {
        if ('tasks' !== $ins['table']) {
            continue;
        }
        $byRow = [];
        foreach ($ins['params'] as $key => $val) {
            if (preg_match('/^:?(\w+?)_(\d+|insert)$/', $key, $m)) {
                $byRow[(int)$m[2]][$m[1]] = $val;
            }
        }
        foreach ($byRow as $row) {
            $rows[] = $row;
        }
    }
    return $rows;
}

/**
 * Task host 1 through Host::createImagePackage(). Returns the exception
 * message, or '' when the call went through.
 */
function taskHost($tasktype, $diskSelect, $taskImageID = 0, $firmwareFirst = false)
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $error = '';
    try {
        (new Host(1))->createImagePackage(
            $tasktype,
            'Task',
            false,
            false,
            false,
            false,
            'tester',
            '',
            false,
            false,
            false,
            false,
            0,
            0,
            false,
            0,
            0,
            $taskImageID,
            $diskSelect,
            $firmwareFirst
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    return $error;
}

$notDeploy = 'Choosing the target disk at the client works only for a single-host unicast Deploy';
$multiDisk = 'Choosing the target disk at the client does not support a multiple-disk image';
$deploy = taskTypeObject(1);
$capture = taskTypeObject(2);
$multicast = taskTypeObject(8);
check('fixture: tasktype 1 is a unicast deploy', $deploy && $deploy->isDeploy && !$deploy->isMulticast, $fails, $checks);
check('fixture: tasktype 2 is a capture', $capture && $capture->isCapture && !$capture->isDeploy, $fails, $checks);
check('fixture: tasktype 8 is a multicast deploy', $multicast && $multicast->isMulticast, $fails, $checks);

// 1. A unicast Deploy of a single-disk image: the task row holds 1.
$error = taskHost($deploy, true);
$rows = taskRows($inserts);
check('deploy with disk select throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
check('deploy with disk select writes one task row', 1 === count($rows), $fails, $checks);
check(
    'the task row holds taskDiskSelect 1',
    1 === count($rows) && '1' === (string)($rows[0]['taskDiskSelect'] ?? 'missing'),
    $fails,
    $checks
);

// 2. The same Deploy without the option: 0.
$error = taskHost($deploy, false);
$rows = taskRows($inserts);
check('deploy without disk select throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
check(
    'the task row holds taskDiskSelect 0',
    1 === count($rows) && '0' === (string)($rows[0]['taskDiskSelect'] ?? 'missing'),
    $fails,
    $checks
);

// 3. A Capture with the option: refused, nothing written.
$error = taskHost($capture, true);
check('capture with disk select is refused (got: ' . $error . ')', $notDeploy === $error, $fails, $checks);
check('the refused capture writes no task row', 0 === count(taskRows($inserts)) && 0 === count($updates), $fails, $checks);

// 4. A multicast Deploy with the option: refused, nothing written.
$error = taskHost($multicast, true);
check('multicast with disk select is refused (got: ' . $error . ')', $notDeploy === $error, $fails, $checks);
check('the refused multicast writes no task row', 0 === count(taskRows($inserts)) && 0 === count($updates), $fails, $checks);

// 5. The host's own image is mpa: refused, nothing written.
$GLOBALS['hostImageMpa'] = true;
$error = taskHost($deploy, true);
check('deploy of an mpa image with disk select is refused (got: ' . $error . ')', $multiDisk === $error, $fails, $checks);
check('the refused mpa deploy writes no task row', 0 === count(taskRows($inserts)) && 0 === count($updates), $fails, $checks);
// The same mpa image without the option is not this test's business.
$error = taskHost($deploy, false);
check('an mpa deploy without disk select is not refused here (got: ' . $error . ')', '' === $error, $fails, $checks);
$GLOBALS['hostImageMpa'] = false;

// 6. The picked image (#2213) is the one that is checked: image 8 is mpa.
$error = taskHost($deploy, true, 8);
check('deploy of a picked mpa image with disk select is refused (got: ' . $error . ')', $multiDisk === $error, $fails, $checks);
check('the refused picked deploy writes no task row', 0 === count(taskRows($inserts)) && 0 === count($updates), $fails, $checks);

// 7. Update firmware first (#2457, phase 4): a ticked Deploy stores 1, and
// every other case stores 0. The permission is the caller's check.
$error = taskHost($deploy, false, 0, true);
$rows = taskRows($inserts);
check('deploy with firmware first throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
check(
    'the task row holds taskFirmwareFirst 1',
    1 === count($rows) && '1' === (string)($rows[0]['taskFirmwareFirst'] ?? 'missing'),
    $fails,
    $checks
);
$error = taskHost($deploy, false);
$rows = taskRows($inserts);
check(
    'a deploy without firmware first holds taskFirmwareFirst 0',
    '' === $error && 1 === count($rows) && '0' === (string)($rows[0]['taskFirmwareFirst'] ?? 'missing'),
    $fails,
    $checks
);
$error = taskHost($capture, false, 0, true);
$rows = taskRows($inserts);
check(
    'a capture asked for firmware first holds taskFirmwareFirst 0 (got: ' . $error . ')',
    '' === $error && 1 === count($rows) && '0' === (string)($rows[0]['taskFirmwareFirst'] ?? 'missing'),
    $fails,
    $checks
);

// 8. Mode 2, the boot-menu Deploy Image (#2640). The kernel line for the
// stored 2 (diskselect=multi) is pinned by tests/hostinfo-kernel-parity.test.php.
$selectOf = function ($rows) {
    return 1 === count($rows) ? (string)($rows[0]['taskDiskSelect'] ?? 'missing') : 'norow';
};
$error = taskHost($deploy, 2);
check('mode 2 on a unicast deploy throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
check('mode 2 on a unicast deploy stores taskDiskSelect 2', '2' === $selectOf(taskRows($inserts)), $fails, $checks);

// The caller is responsible for mpa: mode 2 is never refused, and stored 2.
$GLOBALS['hostImageMpa'] = true;
$error = taskHost($deploy, 2);
check('mode 2 on an mpa image is not refused (got: ' . $error . ')', '' === $error, $fails, $checks);
check('mode 2 on an mpa image stores taskDiskSelect 2', '2' === $selectOf(taskRows($inserts)), $fails, $checks);
$GLOBALS['hostImageMpa'] = false;

// Anything but a unicast Deploy stores 0, and is not refused.
$error = taskHost($capture, 2);
check('mode 2 on a capture is not refused (got: ' . $error . ')', '' === $error, $fails, $checks);
check('mode 2 on a capture stores taskDiskSelect 0', '0' === $selectOf(taskRows($inserts)), $fails, $checks);
$error = taskHost($multicast, 2);
$rows = taskRows($inserts);
check('mode 2 on a multicast is not refused (got: ' . $error . ')', '' === $error, $fails, $checks);
check('mode 2 on a multicast stores no 2 (got: ' . $selectOf($rows) . ')', '2' !== $selectOf($rows), $fails, $checks);

// Mode 1 and true are unchanged.
$error = taskHost($deploy, 1);
check('mode 1 on a unicast deploy stores taskDiskSelect 1 (got: ' . $error . ')', '' === $error && '1' === $selectOf(taskRows($inserts)), $fails, $checks);
$error = taskHost($capture, 1);
check('mode 1 on a capture is still refused (got: ' . $error . ')', $notDeploy === $error, $fails, $checks);
$GLOBALS['hostImageMpa'] = true;
$error = taskHost($deploy, 1);
check('mode 1 on an mpa image is still refused (got: ' . $error . ')', $multiDisk === $error, $fails, $checks);
$GLOBALS['hostImageMpa'] = false;

$GLOBALS['reported'] = true;
if ($fails) {
    fwrite(STDERR, "FAIL: host disk select tasking\n  - " . implode("\n  - ", $fails) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  host disk select tasking ($checks checks)\n";
FogTestHarness::verdict(0);
