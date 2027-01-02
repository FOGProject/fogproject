<?php
/**
 * The data state of an image refuses a deploy task (#3690).
 *
 * After a change of the imaging engine an image has no data (state 1). Then a
 * deploy is refused and a capture is allowed. Every other state but 0 refuses
 * both. A state 0 image behaves as before.
 *
 *  - the rule: state x engine x task type x capture flag, through
 *    taskRefusal(), against a table of expected answers;
 *  - who asks: Host::createImagePackage(), Task::save(),
 *    ScheduledTask::save() (host and group), IpxeBootMenu::falseTasking() and
 *    BootPin::issueForImage();
 *  - a custom task type with type=up is a capture;
 *  - an update that does not change what a task runs is still saved;
 *  - a schedule that is turned off is still saved.
 *
 * Drives the real models against the suite's fake database, as
 * tests/wim-task-creation.test.php does. Needs no database.
 *
 * Usage: php tests/task-data-state.test.php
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

FogTestHarness::boot('task-data-state');
$db = FogTestHarness::fakeDb();

use FOG\Base\FOGCore;
use FOG\Boot\IpxeBootMenu;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;

$t = new FogChecks();

/**
 * Stands in for FOGURLRequests: every node answers the online probe.
 */
class DataStateOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new DataStateOnline());
FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());

/**
 * An image stand-in: get() over an array.
 */
class DataStateImage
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

// The texts of the spec, as literals.
const DS_PC = 'This image has no data. Capture it before you deploy it. For files that you copied by hand, make a new image with this path.';
const DS_WIM = 'This image has no data. Capture or import it before you deploy it.';
const DS_OTHER = 'This image cannot be used now. Its imaging engine is being changed.';
const DS_TYPES = 'WIM images support only deploy and capture tasks.';
const DS_MULTICAST = 'WIM images do not support multicast.';
const DS_HOST = 'A WIM task needs a registered host.';

// The task types of this test: [name, multicast, imaging, captures].
// 101 and 102 are custom types. 5 is Test Disk, which images nothing.
$types = [
    1 => ['deploy', false, true, false],
    2 => ['capture', false, true, true],
    15 => ['debug deploy', false, true, false],
    16 => ['debug capture', false, true, true],
    17 => ['deploy without snapins', false, true, false],
    8 => ['multicast', true, true, false],
    5 => ['test disk', false, false, false],
    101 => ['custom type=up', false, true, true],
    102 => ['custom type=down', false, true, false],
];

/**
 * The expected answer for a registered host, from the table of the spec.
 *
 * @param string $engine  partclone or wim
 * @param int    $state   the data state
 * @param int    $typeID  the task type id
 * @param bool   $capture whether the task counts as a capture
 *
 * @return string
 */
function dsExpect(string $engine, int $state, int $typeID, bool $capture): string
{
    if ('wim' === $engine) {
        if (8 === $typeID) {
            return DS_MULTICAST;
        }
        if (!in_array($typeID, [1, 2, 17], true)) {
            return DS_TYPES;
        }
    }
    if (0 === $state) {
        return '';
    }
    if (1 !== $state) {
        return DS_OTHER;
    }
    if ($capture) {
        return '';
    }
    return 'wim' === $engine ? DS_WIM : DS_PC;
}

// 1. The rule itself. null reads the type id: only 2 and 16 capture then.
foreach (['partclone', 'wim'] as $engine) {
    foreach ([0, 1, 2] as $state) {
        $image = new DataStateImage(['engine' => $engine, 'dataState' => $state]);
        foreach ($types as $typeID => [$name, $mc, , $captures]) {
            foreach (['null' => null, 'true' => true, 'false' => false] as $flagName => $flag) {
                $as = null === $flag ? in_array($typeID, [2, 16], true) : $flag;
                $want = dsExpect($engine, $state, $typeID, $as);
                $got = ImagingEngine::taskRefusal($image, $typeID, $mc, true, false, $flag);
                $t->check(
                    "taskRefusal: $engine state $state, $name, capture $flagName (got '$got')",
                    $want === $got
                );
            }
        }
    }
}

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it.
 */
function dsRow($class, array $values)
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

// The fixture: image 100+state is Partclone, image 200+state is WIM. Each has
// one registered host and one group with the same id as the image.
$fixture = [
    'hosts' => [],
    'hostMAC' => [],
    'images' => [],
    'imageGroupAssoc' => [],
    'winpeMedia' => [winpeMediaRow()],
    'nfsGroups' => [dsRow('StorageGroup', ['ngID' => 3, 'ngName' => 'default'])],
    'nfsGroupMembers' => [dsRow('StorageNode', ['ngmID' => 5, 'ngmMemberName' => 'master',
        'ngmGroupID' => 3, 'ngmIsMasterNode' => 1, 'ngmIsEnabled' => 1,
        'ngmHostname' => '10.0.0.1', 'ngmInterface' => 'eth0', 'ngmRootPath' => '/images',
        'ngmFTPPath' => '/images', 'ngmUser' => 'fog', 'ngmPass' => 'x', 'ngmMaxClients' => 10])],
    'groups' => [],
    'groupMembers' => [],
    'taskTypes' => [],
];
$ids = ['partclone' => [0 => 100, 1 => 101, 2 => 102], 'wim' => [0 => 200, 1 => 201, 2 => 202]];
foreach ($ids as $engine => $byState) {
    foreach ($byState as $state => $id) {
        $fixture['images'][] = dsRow('Image', ['imageID' => $id, 'imageName' => "img$id",
            'imagePath' => "img$id", 'imageEnabled' => 1, 'imageTypeID' => 1,
            'imagePartitionTypeID' => 1, 'imageOSID' => 9, 'imageFormat' => 0,
            'imageEngine' => $engine, 'imageProtect' => 0, 'imageDataState' => $state,
            'imageTypeName' => 'Single Disk', 'imageTypeValue' => 1,
            'imagePartitionTypeName' => 'Everything', 'imagePartitionTypeValue' => 1]);
        $fixture['imageGroupAssoc'][] = ['igaID' => $id, 'igaImageID' => $id, 'igaStorageGroupID' => 3,
            'igaPrimary' => 1, 'igaNewest' => 0, 'igaNewestSince' => null];
        $fixture['hosts'][] = dsRow('Host', ['hostID' => $id, 'hostName' => "host$id",
            'hostImage' => $id, 'hostPending' => 0]);
        $fixture['hostMAC'][] = ['hmID' => $id, 'hmHostID' => $id,
            'hmMAC' => sprintf('00:11:22:33:%02x:%02x', intdiv($id, 100), $id % 100), 'hmPrimary' => 1];
        $fixture['groups'][] = dsRow('Group', ['groupID' => $id, 'groupName' => "group$id"]);
        $fixture['groupMembers'][] = ['gmID' => $id, 'gmHostID' => $id, 'gmGroupID' => $id];
    }
}
foreach ($types as $typeID => [$name, $mc, $imaging, $captures]) {
    $kernel = [8 => 'type=8', 5 => 'mode=checkdisk', 101 => 'type=up', 102 => 'type=down'];
    $fixture['taskTypes'][] = dsRow('TaskType', ['ttID' => $typeID, 'ttName' => $name,
        'ttIcon' => 'x.png', 'ttType' => $captures ? 'up' : 'down', 'ttIsAccess' => 'both',
        'ttKernelArgs' => $kernel[$typeID] ?? '']);
}

// Route::listem() prepares on the raw PDO handle: answer it from the
// fixture, narrowed by an `xID IN (...)` list.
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
        // Image::foldersInside(): no image folder is inside another one.
        if (false !== strpos($sql, 'FROM `images` WHERE `imageID` <>')) {
            return new FogFakeStatement([]);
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
$db->responder = function ($sql, $params) use (&$fixture, &$inserts) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = $m[1];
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
    // The members of one group, and their hosts, only. Without this, a group
    // schedule asks about the images of every host here.
    foreach ([
        'FROM `groupMembers` WHERE `gmGroupID` = :' => 'gmGroupID',
        'FROM `hosts` WHERE `hostID` IN (:' => 'hostID',
    ] as $from => $column) {
        if (false !== strpos($sql, $from)) {
            $wanted = array_map('strval', array_values($params));
            return array_values(array_filter($rows, function ($r) use ($column, $wanted) {
                return in_array((string)$r[$column], $wanted, true);
            }));
        }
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
 * Run $fn; return [the exception message or '', the tables it inserted into].
 */
function dsAttempt(callable $fn)
{
    global $inserts;
    $inserts = [];
    try {
        $fn();
        $error = '';
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    return [$error, $inserts];
}

/**
 * Checks one creation: refused with $want and nothing written, or $table
 * written.
 */
function dsCheck(FogChecks $t, string $label, string $want, string $table, array $got): void
{
    [$error, $wrote] = $got;
    $said = " (got '$error' " . json_encode($wrote) . ')';
    if ('' === $want) {
        $t->check("$label is saved$said", '' === $error && in_array($table, $wrote, true));
        return;
    }
    // A WIM type that WIM refuses for itself: any refusal is right.
    $right = DS_TYPES === $want || DS_MULTICAST === $want ? '' !== $error : $want === $error;
    $t->check("$label is refused$said", $right && [] === $wrote);
}

// The fixture is read as it says: without this, every state reads as 0.
foreach ($ids as $engine => $byState) {
    foreach ($byState as $state => $id) {
        $Image = new Image($id);
        $got = json_encode([$Image->get('engine'), $Image->get('dataState')]);
        $t->check(
            "fixture: image $id is $engine in state $state (got $got)",
            $engine === $Image->get('engine') && (string)$state === (string)$Image->get('dataState')
        );
    }
}

// 2. Host::createImagePackage(): the host page, the iPXE menu, the API.
foreach ($ids as $engine => $byState) {
    foreach ($byState as $state => $id) {
        foreach ($types as $typeID => [$name, $mc, $imaging, $captures]) {
            // A multicast that is allowed needs a session, which this rig
            // does not build. tests/image-data-state-db covers multicast.
            if (8 === $typeID && 'partclone' === $engine && 0 === $state) {
                continue;
            }
            // A task that images nothing does not ask about the image.
            $want = $imaging ? dsExpect($engine, $state, $typeID, $captures) : '';
            $got = dsAttempt(function () use ($id, $typeID) {
                Route::indiv('tasktype', $typeID);
                $TaskType = json_decode(Route::getData());
                // A real load joins the image in; the fake database does not.
                (new Host($id))->set('imagename', new Image($id))->createImagePackage($TaskType, 'T');
            });
            dsCheck($t, "host: $engine state $state, $name", $want, 'tasks', $got);
        }
    }
}

// 3. Task::save(): the generic task write of the API.
foreach ($ids as $engine => $byState) {
    foreach ($byState as $state => $id) {
        foreach ($types as $typeID => [$name, $mc, $imaging, $captures]) {
            $want = $imaging ? dsExpect($engine, $state, $typeID, $captures) : '';
            $got = dsAttempt(function () use ($id, $typeID) {
                (new Task())->set('typeID', $typeID)->set('hostID', $id)
                    ->set('imageID', $id)->set('stateID', 1)->save();
            });
            dsCheck($t, "task: $engine state $state, $name", $want, 'tasks', $got);
        }
    }
}

/**
 * A save of stored task 9 that changes only $field.
 */
function dsEdit(array $stored, string $field, $value): callable
{
    return function () use ($stored, $field, $value) {
        $Task = (new Task())->set('id', 9);
        foreach ($stored as $k => $v) {
            $Task->set($k, $v);
        }
        $dirty = new \ReflectionProperty($Task, 'dirty');
        if (PHP_VERSION_ID < 80100) {
            $dirty->setAccessible(true);
        }
        $dirty->setValue($Task, []);
        $Task->set($field, $value)->save();
    };
}

// An update that does not change what the task runs is saved, as before. An
// update that does change it asks the rule.
foreach ([101 => DS_PC, 102 => DS_OTHER, 201 => DS_WIM, 202 => DS_OTHER] as $id => $text) {
    $deploy = ['typeID' => 1, 'hostID' => $id, 'imageID' => $id, 'stateID' => 1];
    dsCheck($t, "edit: a state update of a stored deploy of image $id", '', 'tasks', dsAttempt(dsEdit($deploy, 'stateID', 3)));
    $healthy = ['hostID' => 100, 'imageID' => 100] + $deploy;
    dsCheck($t, "edit: a stored deploy that moves to image $id", $text, 'tasks', dsAttempt(dsEdit($healthy, 'imageID', $id)));
    dsCheck($t, "edit: a stored capture of image $id that becomes a deploy", $text,'tasks', dsAttempt(dsEdit(['typeID' => 2] + $deploy, 'typeID', 1)));
}
foreach ([101, 201] as $id) {
    $deploy = ['typeID' => 1, 'hostID' => $id, 'imageID' => $id, 'stateID' => 1];
    dsCheck($t, "edit: a stored deploy of image $id that becomes a capture", '', 'tasks', dsAttempt(dsEdit($deploy, 'typeID', 2)));
}

/**
 * A save of a schedule with these fields.
 */
function dsSchedule(array $fields): callable
{
    return function () use ($fields) {
        $Sched = new ScheduledTask();
        foreach ($fields as $k => $v) {
            $Sched->set($k, $v);
        }
        $Sched->save();
    };
}

// 4. ScheduledTask::save(): a new active schedule, for a host and for a group.
foreach ($ids as $engine => $byState) {
    foreach ($byState as $state => $id) {
        foreach ($types as $typeID => [$name, $mc, $imaging, $captures]) {
            $want = $imaging ? dsExpect($engine, $state, $typeID, $captures) : '';
            foreach (['host' => 0, 'group' => 1] as $kind => $group) {
                $got = dsAttempt(dsSchedule([
                    'type' => 'S', 'taskTypeID' => $typeID, 'hostID' => $id,
                    'isGroupTask' => $group, 'imageID' => $group && !$captures ? $id : 0,
                    'isActive' => 1,
                ]));
                dsCheck($t, "$kind schedule: $engine state $state, $name", $want, 'scheduledTasks', $got);
            }
        }
    }
}

/**
 * A save of stored schedule 9 that sets only $field.
 */
function dsScheduleEdit(array $stored, string $field, $value): callable
{
    return function () use ($stored, $field, $value) {
        $Sched = (new ScheduledTask())->set('id', 9);
        foreach ($stored as $k => $v) {
            $Sched->set($k, $v);
        }
        $dirty = new \ReflectionProperty($Sched, 'dirty');
        if (PHP_VERSION_ID < 80100) {
            $dirty->setAccessible(true);
        }
        $dirty->setValue($Sched, []);
        $Sched->set($field, $value)->save();
    };
}

foreach ([101 => DS_PC, 102 => DS_OTHER, 201 => DS_WIM, 202 => DS_OTHER] as $id => $text) {
    foreach (['host' => 0, 'group' => 1] as $kind => $group) {
        $stored = ['type' => 'S', 'taskTypeID' => 1, 'hostID' => $id, 'isGroupTask' => $group,
            'imageID' => $group ? $id : 0, 'isActive' => 1];
        dsCheck($t, "$kind schedule: turning off a deploy of image $id", '', 'scheduledTasks', dsAttempt(dsScheduleEdit($stored, 'isActive', 0)));
        dsCheck($t, "$kind schedule: an edit of an active deploy of image $id", $text, 'scheduledTasks', dsAttempt(dsScheduleEdit($stored, 'name', 'renamed')));
    }
}

// 5. IpxeBootMenu::falseTasking(): a hostless or boot PIN deploy, and a
//    hostless multicast join. It has no capture form.
$boot = new class extends IpxeBootMenu {
    private $reason = '';

    public function __construct()
    {
        $this->_kernel = '';
        $this->_storage = '';
    }

    protected function _printDeployRefused($reason)
    {
        $this->reason = $reason;
    }

    /**
     * The reason of the last refusal, once: the next call gives '' again.
     */
    public function takeReason(): string
    {
        $reason = (string)$this->reason;
        $this->reason = '';
        return $reason;
    }
};
/**
 * A multicast session stand-in that names one image.
 */
class DataStateSession
{
    private $_image;

    public function __construct(int $imageID)
    {
        $this->_image = $imageID;
    }

    public function getImage()
    {
        return new Image($this->_image);
    }

    public function get($key)
    {
        return null;
    }

    public function archiveGeneration()
    {
        return null;
    }
}
foreach ([
    ['deploy', 101, DS_PC], ['multicast', 101, DS_PC], ['deploy', 102, DS_OTHER], ['multicast', 102, DS_OTHER],
    // A login or a PIN opens a WIM image (#3576), by the same states.
    ['deploy', 201, DS_WIM], ['deploy', 202, DS_OTHER],
] as [$how, $id, $want]) {
    // A deploy that is not refused runs on into parts this rig lacks.
    // Its error must give a red check, not stop the test.
    try {
        $answer = $boot->falseTasking('multicast' === $how ? new DataStateSession($id) : false, new Image($id));
    } catch (\Throwable $e) {
        $answer = get_class($e) . ' ' . $e->getMessage();
    }
    $reason = $boot->takeReason();
    $t->check(
        "iPXE hostless $how of image $id is refused (got '$reason')",
        $want === $reason && false === $answer
    );
}
// The control: a state 0 image passes the rule. The rest of the boot needs
// more than this rig has, so only the rule's answer is read.
$level = ob_get_level();
ob_start();
try {
    $boot->falseTasking(false, new Image(100));
    $stopped = '';
} catch (\Throwable $e) {
    $stopped = get_class($e) . ' ' . $e->getMessage();
}
while (ob_get_level() > $level) {
    ob_end_clean();
}
$reason = $boot->takeReason();
$t->check(
    "iPXE hostless deploy of a state 0 image is not refused by the data state (got '$reason', then '$stopped')",
    !in_array($reason, [DS_PC, DS_WIM, DS_OTHER], true)
);

// 6. BootPin::issueForImage(): a PIN always means a deploy. The caller holds
//    every permission, so only the image rule can refuse it.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
foreach ([
    100 => '', 101 => DS_PC, 102 => DS_OTHER,
    // A PIN opens a WIM image too (#3576), by the same states.
    200 => '', 201 => DS_WIM, 202 => DS_OTHER,
] as $id => $want) {
    $got = dsAttempt(function () use ($id) {
        \FOG\Items\BootPin::issueForImage($id, 1, 60);
    });
    [$error, $wrote] = $got;
    $t->check(
        "boot PIN for image $id " . ('' === $want ? 'is stored' : 'is refused, with no PIN row')
        . " (got '$error' " . json_encode($wrote) . ')',
        $want === $error && ('' === $want) === in_array('bootPins', $wrote, true)
    );
}

$t->finish();
