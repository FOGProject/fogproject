<?php
/**
 * WIM tasks can be created, within the creation rule (#3029 phase 2, U5).
 *
 * A WIM image runs in the FOG WinPE script, which finds its task by the MAC
 * of a registered host, or by the boot token of a computer with no host
 * record (#3576). So ImagingEngine::taskRefusal() creates a WIM task only
 * when the boot menu can boot it: a unicast deploy or capture of a registered
 * host, or a new plain deploy that a boot token authorizes, with no
 * firmware-first step. Every other WIM task is
 * refused by name, before anything is written. A task that asks for the
 * target disk at the computer is created: the WinPE script asks (#3575).
 *
 *  - the rule: engine x task type x multicast x host x firmware-first x
 *    boot token, through taskRefusal() and assertTaskAllowed();
 *  - who asks: Host::createImagePackage() (the host page, the iPXE menu
 *    and POST /host/{id}/task), Task::save() (the generic task write of
 *    the API, and a boot PIN task), ScheduledTask::save() (the scheduler),
 *    and IpxeBootMenu::falseTasking() (a hostless or boot PIN deploy);
 *  - Quick Registration: Registration::queueDeploy() of a WIM image writes
 *    one deploy task with no disk menu;
 *  - fails closed: an unknown engine keeps "Unknown imaging engine.";
 *  - a Partclone image is not changed by the WIM rule.
 *
 * Group::createImagePackage() is in tests/group-capture-tasking.test.php.
 *
 * Drives the real models against the suite's fake database, as
 * tests/group-capture-tasking.test.php does.
 *
 * Usage: php tests/wim-task-creation.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/winpe-media-row.php';

FogTestHarness::boot('wim-task-creation');
$db = FogTestHarness::fakeDb();

use FOG\Base\FOGCore;
use FOG\Boot\IpxeBootMenu;
use FOG\Boot\Registration;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;

$t = new FogChecks();

/**
 * Stands in for FOGURLRequests: every node answers the online probe.
 */
class WimCreationOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new WimCreationOnline());
FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());

/**
 * An image stand-in: get() over an array.
 */
class WimCreationImage
{
    /** @var array */
    private $_fields;

    /**
     * @param array $fields the fields
     */
    public function __construct(array $fields)
    {
        $this->_fields = $fields;
    }

    /**
     * @param string $key the field
     *
     * @return mixed
     */
    public function get($key)
    {
        return $this->_fields[$key] ?? null;
    }
}

// 1. The rule itself.
$wim = new WimCreationImage(['engine' => 'wim']);
$pc = new WimCreationImage(['engine' => 'partclone']);
$odd = new WimCreationImage(['engine' => 'ntfsclone']);
$multicast = 'WIM images do not support multicast.';
$types = 'WIM images support only deploy and capture tasks.';
$host = 'A WIM task needs a registered host.';
$fw = 'WIM tasks do not support firmware-first deploys.';
$cases = [
    // [label, image, type, multicast, registered, firmwareFirst, expect, boot token]
    ['wim deploy, registered host', $wim, TaskType::DEPLOY, false, true, false, ''],
    ['wim deploy without snapins', $wim, TaskType::DEPLOY_NO_SNAPINS, false, true, false, ''],
    ['wim capture, registered host', $wim, TaskType::CAPTURE, false, true, false, ''],
    ['wim multicast', $wim, TaskType::MULTICAST, true, true, false, $multicast],
    ['wim multicast wins over a missing host', $wim, TaskType::MULTICAST, true, false, false, $multicast],
    ['wim debug deploy', $wim, TaskType::DEPLOY_DEBUG, false, true, false, $types],
    ['wim debug capture', $wim, TaskType::CAPTURE_DEBUG, false, true, false, $types],
    ['wim wipe', $wim, TaskType::FAST_WIPE, false, true, false, $types],
    ['wim deploy with no registered host and no boot token', $wim, TaskType::DEPLOY, false, false, false, $host],
    ['wim deploy with a boot token', $wim, TaskType::DEPLOY, false, false, false, '', true],
    ['wim deploy without snapins, with a boot token', $wim, TaskType::DEPLOY_NO_SNAPINS, false, false, false, $host, true],
    ['wim capture with a boot token', $wim, TaskType::CAPTURE, false, false, false, $host, true],
    ['wim debug deploy with a boot token', $wim, TaskType::DEPLOY_DEBUG, false, false, false, $types, true],
    ['wim multicast with a boot token', $wim, TaskType::MULTICAST, true, false, false, $multicast, true],
    ['wim deploy with a boot token, firmware first', $wim, TaskType::DEPLOY, false, false, true, $fw, true],
    ['wim capture of a registered host, with the boot token flag', $wim, TaskType::CAPTURE, false, true, false, '', true],
    ['unknown engine with a boot token', $odd, TaskType::DEPLOY, false, false, false, 'Unknown imaging engine.', true],
    ['wim capture with no registered host', $wim, TaskType::CAPTURE, false, false, false, $host],
    ['wim deploy, firmware first', $wim, TaskType::DEPLOY, false, true, true, $fw],
    ['partclone deploy, hostless (unchanged)', $pc, TaskType::DEPLOY, false, false, true, ''],
    ['partclone multicast (unchanged)', $pc, TaskType::MULTICAST, true, false, false, ''],
    ['partclone debug (unchanged)', $pc, TaskType::DEPLOY_DEBUG, false, true, false, ''],
    ['unknown engine fails closed', $odd, TaskType::DEPLOY, false, true, false, 'Unknown imaging engine.'],
    ['no image object', null, TaskType::DEPLOY, false, true, false, 'Image is not valid'],
];
foreach ($cases as $case) {
    [$label, $image, $type, $mc, $reg, $ff, $expect] = $case;
    $got = ImagingEngine::taskRefusal($image, $type, $mc, $reg, $ff, null, $case[7] ?? false);
    $t->check("taskRefusal: $label (got '$got')", $expect === $got);
}
try {
    ImagingEngine::assertTaskAllowed($wim, TaskType::DEPLOY, false, false);
    $got = 'NOT THROWN';
} catch (\InvalidArgumentException $e) {
    $got = $e->getCode() . ' ' . $e->getMessage();
}
$t->check("assertTaskAllowed throws a 400 with the reason (got $got)", "400 $host" === $got);
try {
    ImagingEngine::assertTaskAllowed($wim, TaskType::DEPLOY, false, false, false, null, true);
    $got = '';
} catch (\InvalidArgumentException $e) {
    $got = $e->getMessage();
}
$t->check("assertTaskAllowed hands the boot token flag on (got '$got')", '' === $got);
// A FOS is still refused a WIM task at the machine endpoints.
$t->check(
    'refusal(): the FOS runner still refuses a WIM task',
    'This task is a WIM image; it boots WinPE, not FOS.' === ImagingEngine::refusal($wim)
);

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it.
 */
function wimRow($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    if (PHP_VERSION_ID < 80100) {
        $p->setAccessible(true);
    }
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

// The fixture: host 1 is registered, host 2 is pending, both on WIM image 7,
// whose storage group 3 has node 5 as its master. Group 4 holds both.
$fixture = [
    'hosts' => [
        wimRow('Host', ['hostID' => 1, 'hostName' => 'host1', 'hostImage' => 7, 'hostPending' => 0]),
        wimRow('Host', ['hostID' => 2, 'hostName' => 'host2', 'hostImage' => 7, 'hostPending' => 1]),
    ],
    'hostMAC' => [['hmID' => 1, 'hmHostID' => 1, 'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]],
    'images' => [wimRow('Image', ['imageID' => 7, 'imageName' => 'win', 'imagePath' => 'win',
        'imageEnabled' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'imageOSID' => 9,
        'imageFormat' => 0, 'imageEngine' => 'wim', 'imageProtect' => 0,
        'imageTypeName' => 'Single Disk', 'imageTypeValue' => 1,
        'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]),
        // A Partclone image: the controls, which the WIM rule must not touch.
        wimRow('Image', ['imageID' => 6, 'imageName' => 'pc', 'imagePath' => 'pc',
        'imageEnabled' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'imageOSID' => 9,
        'imageFormat' => 0, 'imageEngine' => 'partclone', 'imageProtect' => 0,
        'imageTypeName' => 'Single Disk', 'imageTypeValue' => 1,
        'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]),
        // Another WIM and another Partclone image, for an edit of a task.
        wimRow('Image', ['imageID' => 8, 'imageName' => 'win2', 'imagePath' => 'win2',
        'imageEnabled' => 1, 'imageEngine' => 'wim']),
        wimRow('Image', ['imageID' => 9, 'imageName' => 'pc2', 'imagePath' => 'pc2',
        'imageEnabled' => 1, 'imageEngine' => 'partclone'])],
    'imageGroupAssoc' => [['igaID' => 1, 'igaImageID' => 7, 'igaStorageGroupID' => 3,
        'igaPrimary' => 1, 'igaNewest' => 0, 'igaNewestSince' => null]],
    'winpeMedia' => [winpeMediaRow()],
    'nfsGroups' => [wimRow('StorageGroup', ['ngID' => 3, 'ngName' => 'default'])],
    'nfsGroupMembers' => [wimRow('StorageNode', ['ngmID' => 5, 'ngmMemberName' => 'master',
        'ngmGroupID' => 3, 'ngmIsMasterNode' => 1, 'ngmIsEnabled' => 1,
        'ngmHostname' => '10.0.0.1', 'ngmInterface' => 'eth0', 'ngmRootPath' => '/images',
        'ngmFTPPath' => '/images', 'ngmUser' => 'fog', 'ngmPass' => 'x', 'ngmMaxClients' => 10])],
    'groups' => [wimRow('Group', ['groupID' => 4, 'groupName' => 'both'])],
    'groupMembers' => [
        ['gmID' => 1, 'gmHostID' => 1, 'gmGroupID' => 4],
        ['gmID' => 2, 'gmHostID' => 2, 'gmGroupID' => 4],
    ],
    'taskTypes' => [
        wimRow('TaskType', ['ttID' => 1, 'ttName' => 'Deploy', 'ttIcon' => 'd.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
        wimRow('TaskType', ['ttID' => 2, 'ttName' => 'Capture', 'ttIcon' => 'c.png',
            'ttType' => 'up', 'ttIsAccess' => 'host']),
        wimRow('TaskType', ['ttID' => 8, 'ttName' => 'Multicast', 'ttIcon' => 'm.png',
            'ttType' => 'down', 'ttIsAccess' => 'both', 'ttKernelArgs' => 'type=8']),
        wimRow('TaskType', ['ttID' => 17, 'ttName' => 'Deploy - No Snapins', 'ttIcon' => 'd.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
        wimRow('TaskType', ['ttID' => 15, 'ttName' => 'Deploy - Debug', 'ttIcon' => 'd.png',
            'ttType' => 'down', 'ttIsAccess' => 'both']),
    ],
];
// Route::listem() prepares on the raw PDO handle: answer it from the
// fixture, narrowed by an `xID IN (...)` list, as the group test does.
$db->pdo = new class($fixture) extends FogFakePdo {
    private $fx;
    public function __construct(array $fx)
    {
        $this->fx = $fx;
    }
    public function prepare($sql)
    {
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        $placement = $this->legacyPlacementStatement($sql) ?? winpeMediaList($sql);
        if (null !== $placement) {
            return $placement;
        }
        $this->log[] = $sql;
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
            return new FogFakeStatement([[0 => $n, 'cnt' => $n]]);
        }
        if (preg_match_all('/JOIN `(\w+)`/', $sql, $j)) {
            foreach ($j[1] as $joined) {
                foreach ($rows as &$r) {
                    $r = array_merge($this->fx[$joined][0] ?? [], $r);
                }
                unset($r);
            }
        }
        return new FogFakeStatement($rows);
    }
};
$inserts = [];
$taskRow = [];
$db->responder = function ($sql, $params) use (&$fixture, &$inserts, &$taskRow) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = $m[1];
        if ('tasks' === $m[1]) {
            $taskRow = $params;
        }
        return [];
    }
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
        return ['cnt' => 0];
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
 * The tasktype getter's object, as the host page and the API pass it.
 */
function wimTaskType($id)
{
    Route::indiv('tasktype', $id);
    return json_decode(Route::getData());
}

/**
 * An edit of stored task 9 on image $imageID that sets only $field.
 */
function wimTaskEdit(int $imageID, string $field, $value): callable
{
    return function () use ($imageID, $field, $value) {
        $Task = (new Task())->set('id', 9)->set('typeID', 1)->set('hostID', 1)
            ->set('imageID', $imageID)->set('stateID', 1);
        $dirty = new \ReflectionProperty($Task, 'dirty');
        if (PHP_VERSION_ID < 80100) {
            $dirty->setAccessible(true);
        }
        $dirty->setValue($Task, []);
        $Task->set($field, $value)->save();
    };
}

/**
 * An edit of stored task 9 on image $imageID, which has a boot token and no
 * host, that sets only $changes.
 */
function wimHostlessEdit(int $imageID, array $changes): callable
{
    return function () use ($imageID, $changes) {
        $stored = ['id' => 9, 'typeID' => 1, 'imageID' => $imageID, 'stateID' => 1, 'tokenHash' => str_repeat('a', 64)];
        $Task = new Task();
        foreach ($stored as $field => $value) {
            $Task->set($field, $value);
        }
        foreach (['dirty' => [], 'original' => $stored] as $name => $value) {
            $property = new \ReflectionProperty($Task, $name);
            if (PHP_VERSION_ID < 80100) {
                $property->setAccessible(true);
            }
            $property->setValue($Task, $value);
        }
        foreach ($changes as $field => $value) {
            $Task->set($field, $value);
        }
        $Task->save();
    };
}

/**
 * The value the task insert of the last wimAttempt() gave $column.
 */
function wimTaskValue(string $column)
{
    global $taskRow;
    return $taskRow[":{$column}_insert"] ?? null;
}

/**
 * Run $fn; return [the exception message or '', the tables it inserted into].
 */
function wimAttempt(callable $fn)
{
    global $inserts, $taskRow;
    $inserts = $taskRow = [];
    try {
        $fn();
        $error = '';
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    return [$error, $inserts];
}

// 2. Host::createImagePackage(): the host page, the iPXE menu, the API.
$hostCases = [
    // [label, host, type, diskSelect, firmwareFirst, expect]
    ['registered host, WIM deploy', 1, 1, 0, false, ''],
    ['registered host, WIM capture', 1, 2, 0, false, ''],
    ['pending host, WIM deploy', 2, 1, 0, false, $host],
    ['registered host, WIM debug deploy', 1, 15, 0, false, $types],
    ['registered host, WIM deploy with the target disk menu', 1, 1, 1, false, ''],
    ['registered host, WIM deploy with boot-menu disk mode 2', 1, 1, 2, false, ''],
    ['registered host, WIM deploy with firmware first', 1, 1, 0, true, $fw],
    ['registered host, WIM multicast', 1, 8, 0, false, $multicast],
];
foreach ($hostCases as [$label, $hostID, $typeID, $ds, $ff, $expect]) {
    [$error, $wrote] = wimAttempt(function () use ($hostID, $typeID, $ds, $ff) {
        // A real load joins the image in; the fake database does not.
        (new Host($hostID))->set('imagename', new Image(7))->createImagePackage(
            wimTaskType($typeID),
            'WIM',
            false, false, false, false, 'tester', '', false, false, false,
            false, 0, 0, false, 'auto', 0, 0, $ds, $ff
        );
    });
    // Compared here: inside the branch phpstan gives $ds no type.
    $stored = $ds === wimTaskValue('taskDiskSelect');
    if ('' === $expect) {
        $t->check("host: $label creates a task (got '$error')", '' === $error && in_array('tasks', $wrote, true));
        $t->check("host: $label stores disk mode $ds", $stored);
    } else {
        $t->check("host: $label is refused by name (got '$error')", $expect === $error);
        $t->check("host: $label writes nothing", [] === $wrote);
    }
}

// 3. Task::save(): the generic task write, and the new task of a computer
//    with no host record, which a boot token of 64 hex characters authorizes.
$hostless = ['typeID' => 1, 'tokenHash' => str_repeat('a', 64), 'imageID' => 7, 'stateID' => 1];
$taskCases = [
    // [label, fields, expect]
    ['registered host', ['typeID' => 1, 'hostID' => 1, 'imageID' => 7, 'stateID' => 1], ''],
    ['boot PIN task with no host', $hostless, ''],
    ['no host, a hash that is too short', ['tokenHash' => str_repeat('a', 63)] + $hostless, $host],
    ['no host, a hash with a new line', ['tokenHash' => str_repeat('a', 64) . "\n"] + $hostless, $host],
    ['no host, a hash that is not lowercase hex', ['tokenHash' => str_repeat('A', 64)] + $hostless, $host],
    ['no host, deploy without snapins', ['typeID' => 17] + $hostless, $host],
    ['no host, capture', ['typeID' => 2] + $hostless, $host],
    ['no host, debug deploy', ['typeID' => 15] + $hostless, $types],
    ['no host, firmware first', ['firmwareFirst' => 1] + $hostless, $fw],
    ['registered host with a boot token', ['typeID' => 1, 'hostID' => 1, 'tokenHash' => str_repeat('a', 64), 'imageID' => 7], $host],
    ['pending host', ['typeID' => 1, 'hostID' => 2, 'imageID' => 7], $host],
    ['pending host with a boot token', ['typeID' => 1, 'hostID' => 2, 'tokenHash' => str_repeat('a', 64), 'imageID' => 7], $host],
    ['target disk menu', ['typeID' => 1, 'hostID' => 1, 'imageID' => 7, 'stateID' => 1, 'diskselect' => 1], ''],
    ['firmware first', ['typeID' => 1, 'hostID' => 1, 'imageID' => 7, 'firmwareFirst' => 1], $fw],
    ['debug deploy', ['typeID' => 15, 'hostID' => 1, 'imageID' => 7], $types],
];
foreach ($taskCases as [$label, $fields, $expect]) {
    [$error, $wrote] = wimAttempt(function () use ($fields) {
        $Task = new Task();
        foreach ($fields as $k => $v) {
            $Task->set($k, $v);
        }
        $Task->save();
    });
    if ('' === $expect) {
        $t->check("task: $label is saved (got '$error')", '' === $error && ['tasks'] === $wrote);
    } else {
        $t->check("task: $label is refused by name (got '$error')", $expect === $error && [] === $wrote);
    }
}

// An edit of a stored WIM task (PUT /task/{id}) cannot add what creation
// refuses: the stored row is task 9, with nothing pending.
foreach ([
    ['firmwareFirst', 1, $fw],
    ['tokenHash', str_repeat('b', 64), $host],
] as [$field, $value, $expect]) {
    [$error, $wrote] = wimAttempt(wimTaskEdit(7, $field, $value));
    $t->check("task: an edit that sets $field is refused by name (got '$error')", $expect === $error && [] === $wrote);
}
// The WinPE script asks for the target disk (#3575), so that edit saves. The
// same edits of a Partclone task (image 6) still save.
foreach ([[7, 'WIM', 'diskselect'], [6, 'Partclone', 'diskselect'], [6, 'Partclone', 'firmwareFirst']] as [$imageID, $name, $field]) {
    [$error, $wrote] = wimAttempt(wimTaskEdit($imageID, $field, 1));
    $t->check("task: a $name edit that sets $field saves (got '$error')", '' === $error && ['tasks'] === $wrote);
}

// A stored hostless task is not a new one, so its boot token opens nothing
// more. The image of a WIM one does not change: the read token that
// service/winpe/taskinfo.php gave would open the new image (#3576). An edit
// that names a host too is judged by the stored row.
$keep = 'The image of a WIM deploy to an unregistered computer cannot be changed. Cancel the task and start the deploy again.';
foreach ([
    ['Partclone to WIM', 6, ['imageID' => 7], $host],
    ['WIM to Partclone', 7, ['imageID' => 6], $keep],
    ['WIM to another WIM image', 7, ['imageID' => 8], $keep],
    ['WIM to Partclone, with a host', 7, ['hostID' => 1, 'tokenHash' => '', 'imageID' => 6], $keep],
    ['an image that is gone', 99, ['imageID' => 6], $keep],
    ['WIM deploy to capture', 7, ['typeID' => 2], $host],
    ['WIM, a new token', 7, ['tokenHash' => str_repeat('b', 64)], $host],
    ['Partclone to another Partclone image', 6, ['imageID' => 9], ''],
    ['WIM, the state', 7, ['stateID' => 2], ''],
    ['WIM, the progress', 7, ['percent' => 50], ''],
] as [$label, $imageID, $changes, $expect]) {
    [$error, $wrote] = wimAttempt(wimHostlessEdit($imageID, $changes));
    [$verb, $tables] = '' === $expect ? ['saved', ['tasks']] : ['refused', []];
    $t->check(
        "stored hostless task, $label: $verb (got '$error' " . json_encode($wrote) . ')',
        $expect === $error && $tables === $wrote
    );
}

// 4. ScheduledTask::save(): the scheduler.
$schedCases = [
    // [label, fields, expect]
    ['host deploy', ['type' => 'S', 'taskTypeID' => 1, 'hostID' => 1], ''],
    ['host capture', ['type' => 'S', 'taskTypeID' => 2, 'hostID' => 1], ''],
    ['pending host deploy', ['type' => 'S', 'taskTypeID' => 1, 'hostID' => 2], $host],
    ['host multicast', ['type' => 'S', 'taskTypeID' => 8, 'hostID' => 1], $multicast],
    ['group deploy with a pending member', ['type' => 'S', 'taskTypeID' => 1, 'hostID' => 4, 'isGroupTask' => 1], $host],
];
foreach ($schedCases as [$label, $fields, $expect]) {
    [$error, $wrote] = wimAttempt(function () use ($fields) {
        $Sched = new ScheduledTask();
        foreach ($fields as $k => $v) {
            $Sched->set($k, $v);
        }
        $Sched->save();
    });
    if ('' === $expect) {
        $t->check("schedule: $label is saved (got '$error')", '' === $error && ['scheduledTasks'] === $wrote);
    } else {
        $t->check("schedule: $label is refused by name (got '$error' " . json_encode($wrote) . ')', $expect === $error && [] === $wrote);
    }
}

// 5. IpxeBootMenu::falseTasking(): a login or boot PIN deploy passes the rule.
//    The refusal that comes next, for a boot that is not on the main server,
//    proves it. tests/bootmenu-wim-task.test.php has the rest.
$boot = new class extends IpxeBootMenu {
    public $reason = '';

    public function __construct()
    {
        $this->_kernel = '';
        $this->_storage = '';
    }

    protected function _printDeployRefused($reason)
    {
        $this->reason = $reason;
    }
};
$menuFlag = static function (string $name, bool $value) use ($boot) {
    $property = new \ReflectionProperty(IpxeBootMenu::class, $name);
    if (PHP_VERSION_ID < 80100) {
        $property->setAccessible(true);
    }
    $property->setValue($boot, $value);
};
foreach ([
    'a computer with no host record' => new Host(),
    'a pending host' => new Host(2),
] as $label => $Host) {
    FogTestHarness::setStatic('FOGBase', 'Host', $Host);
    $menuFlag('_hookMovedWeb', true);
    $menuFlag('_requireToken', false);
    [$error, $wrote] = wimAttempt(function () use ($boot) {
        $boot->falseTasking(false, new Image(7));
    });
    $t->check(
        "iPXE, $label: a WIM deploy passes the creation rule (got '{$boot->reason}' '$error')",
        'A WIM deploy to an unregistered computer must start from the main FOG server.' === $boot->reason
        && '' === $error && [] === $wrote
    );
    // A deploy by hardware model has no login.
    $menuFlag('_requireToken', true);
    [$error, $wrote] = wimAttempt(function () use ($boot) {
        $boot->falseTasking(false, new Image(7));
    });
    $t->check(
        "iPXE, $label: a deploy by hardware model of a WIM image is refused by name (got '{$boot->reason}' '$error')",
        $host === $boot->reason && '' === $error && [] === $wrote
    );
}

// 6. BootPin::issueForImage(): a boot PIN deploys a WIM image to a computer
//    with no registered host (#3576), so it is stored. The caller holds every
//    permission, so only the engine rule can refuse it.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
[$error, $wrote] = wimAttempt(function () {
    \FOG\Items\BootPin::issueForImage(7, 1, 60);
});
$t->check("boot PIN for a WIM image is stored (got '$error' " . json_encode($wrote) . ')', '' === $error && in_array('bootPins', $wrote, true));
// Control: a PIN for a Partclone image is still stored.
[$error, $wrote] = wimAttempt(function () {
    \FOG\Items\BootPin::issueForImage(6, 1, 60);
});
$t->check("boot PIN for a Partclone image is stored (got '$error' " . json_encode($wrote) . ')', '' === $error && in_array('bootPins', $wrote, true));

// 7. Registration::queueDeploy(): Quick Registration, and a host replacement,
//    queue a normal deploy of a WIM image. The host's next network boot
//    starts WinPE.
[$error, $wrote] = wimAttempt(function () {
    $Host = new Host(1);
    $Host->set('imagename', new Image(7));
    // With a token set, queueDeploy() does not write one to the host first.
    $Host->set('token', str_repeat('c', 64));
    Registration::queueDeploy($Host, 'tester');
});
$t->check("quick registration: a WIM image answers with imaging (got '$error')", 'Done, with imaging' === $error);
$t->check(
    'quick registration: one deploy task of the WIM image, with no disk menu (' . json_encode($wrote) . ')',
    1 === count(array_keys($wrote, 'tasks', true))
    && 1 === (int)wimTaskValue('taskTypeID') && 7 === (int)wimTaskValue('taskImageID')
    && 0 === (int)wimTaskValue('taskDiskSelect')
);

$t->finish();
