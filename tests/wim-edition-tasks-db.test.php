<?php
/**
 * Several images from one WIM file: a deploy of an edition (#3571).
 *
 * THE RISK. The task of an edition names the image that holds the file, its
 * owner, and keeps the index of the edition. A wrong index puts another
 * Windows edition on a computer, and a file that changed after the choice can
 * hold anything at that index. The disk is erased before either shows. So each
 * way to make a task writes the index of the edition, and refuses when the
 * file is not the one the index was chosen from. A refusal writes no row and
 * cancels nothing.
 *
 *  1. The tasks: a host, a group, a picked image, a schedule and its run, a
 *     registration, and the API.
 *  2. Each refusal of a new task, at each of those places.
 *  3. The boot of a task whose file changed after it was made.
 *  4. An edit of the task: its type and its image, by the model and the API.
 *  5. A delete of the edition, and an import on the owner.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-tasks-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/**
 * Gives a request in a child process a storage node that always answers.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
    wedOnline();
}

/**
 * The check-in of a computer in a process of its own, during a delete.
 *
 * It waits one second for a row that the delete holds.
 *
 * @param string $database the scratch database
 * @param int    $taskID   the task of the computer
 *
 * @return void prints 'WET:' and the answer: in, ended or refused
 */
function wetCheckIn($database, $taskID)
{
    require_once __DIR__ . '/lib/edit-field-db.php';
    FogTestHarness::boot('wim-edition-tasks-db');
    error_reporting(E_ERROR | E_PARSE);
    $pdo = wsafePdo($database);
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
    $pdo->exec("SET SESSION sql_mode = ''");
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    efdBind($pdo, $database);
    try {
        $answer = (new \FOG\Items\Task($taskID))->taskCheckIn() ? 'in' : 'ended';
    } catch (\Exception $e) {
        $answer = 'refused';
    }
    echo 'WET:' . $answer;
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if ('--checkin' === ($argv[1] ?? '')) {
    wetCheckIn($argv[2], (int)$argv[3]);
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition deploys: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';

use FOG\Boot\Registration;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Pages\ImageManagement;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;
use FOG\Util\WimImport;

/** The edition fields of a task that has no edition, and of images 2 and 5. */
const WET_NONE = '0:0:0:-';
const WET_PRO = '3:20000000000:4:2';
const WET_EDU = '6:30000000000:4:5';
/** What the API caller holds when a listener must limit it. */
const WET_PERMS = ['host.*', 'group.*', 'image.*', 'task.*', 'tasktype.1'];

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-edition-tasks-db');
error_reporting(E_ERROR | E_PARSE);
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
efdBind($pdo, $database);
wedRig();
wedOnline();
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
wedTaskLookups($pdo);
// A refusal is an exception here, as it is for each caller in the product.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);

$seed = static function () use ($pdo, $root) {
    wedTaskSeed($pdo, $root);
};
$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
// The foreign key does not allow an owner that is missing.
$unchecked = static function ($statement) use ($pdo) {
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->exec($statement);
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
};
$type = static function ($id) {
    return Route::getItem('tasktype', $id);
};
$http = static function ($method, $uri, array $body = [], array $more = []) use ($database) {
    $env = $more + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, [] === $body ? '' : (string)json_encode($body), $env, false);
    return [(int)$r['status'], $r['body']];
};

// ------------------------------------------------------------ 1. the tasks

$host = static function ($hostID, $typeID = 1, $imageID = 0) use ($type) {
    return static function () use ($type, $hostID, $typeID, $imageID) {
        return (new Host($hostID))->createImagePackage(
            $type($typeID),
            'Task',
            false,
            false,
            false,
            false,
            't',
            '',
            false,
            false,
            false,
            false,
            0,
            0,
            true,
            NodeAddress::FAMILY_AUTO,
            0,
            $imageID
        );
    };
};
$group = static function ($Group, $imageID = 0) use ($type) {
    return static function () use ($type, $Group, $imageID) {
        return (is_object($Group) ? $Group : new Group($Group))->createImagePackage(
            $type(1),
            'Task',
            false,
            false,
            false,
            true,
            't',
            '',
            false,
            false,
            false,
            false,
            0,
            0,
            true,
            NodeAddress::FAMILY_AUTO,
            $imageID,
            [9]
        );
    };
};
$schedule = static function (array $fields) {
    return static function () use ($fields) {
        $Task = new ScheduledTask();
        $every = ['name' => 's', 'type' => 'C', 'minute' => '*', 'hour' => '*', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*'];
        foreach ($fields + $every + ['taskTypeID' => 1] as $name => $value) {
            $Task->set($name, $value);
        }
        return $Task->save() ? 'saved' : 'not saved';
    };
};
$log = tempnam(sys_get_temp_dir(), 'wet');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 60);
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SCHEDULERGLOBALENABLED', '1')");
$scheduler = static function () use ($log) {
    file_put_contents($log, '');
    // Each call is the first pass, so a schedule of this minute is due.
    FogTestHarness::setStatic(\FOG\Service\TaskScheduler::class, '_lastPass', null);
    \FOG\Base\FOGBase::clearSettingsCache();
    $class = new \ReflectionClass(\FOG\Service\TaskScheduler::class);
    $method = $class->getMethod('_commonOutput');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $method->invoke($class->newInstanceWithoutConstructor());
    return (string)file_get_contents($log);
};
$hostImages = static function () use ($one) {
    return $one("SELECT CONCAT(`hostID`, '-', `hostImage`) FROM `hosts` ORDER BY `hostID`");
};
// A call that makes these tasks, and changes no host and no storage group.
$makes = static function ($what, callable $call, $tasks) use ($t, $seed, $pdo, $hostImages) {
    $seed();
    $before = $hostImages();
    $got = wedAsk($call);
    $t->check("$what makes $tasks, got " . wedTasks($pdo) . ' ' . json_encode($got), $tasks === wedTasks($pdo));
    $t->check("$what: the image of each host stays, and the edition gets no storage group", $before === $hostImages() && 0 === wedGroupRows($pdo));
};
// Two editions and the owner, from one file.
$makes('a deploy of a host with an edition', $host(2), '2:1:1:' . WET_PRO);
$makes('a deploy of a host with another edition', $host(3), '3:1:1:' . WET_EDU);
$makes('a deploy of a host with the owner', $host(4), '4:1:1:' . WET_NONE);
$makes('a deploy of a picked Partclone image to a host with an edition', $host(2, 17, 3), '2:17:3:' . WET_NONE);
$makes('a deploy without snapins', $host(3, 17), '3:17:1:' . WET_EDU);
$makes('a deploy of a picked edition', $host(4, 1, 5), '4:1:1:' . WET_EDU);
$makes('a deploy of the picked owner to a host with an edition', $host(2, 1, 1), '2:1:1:' . WET_NONE);
$makes('a group with one file', $group(4), '2:1:1:' . WET_PRO . ',3:1:1:' . WET_EDU . ',4:1:1:' . WET_NONE);
$seed();
$pdo->exec("INSERT INTO `hardwareModels` (`hwmID`, `hwmName`) VALUES (401, 'Fixture model')");
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 401 WHERE `hostID` = 3');
$got = wedAsk($host(3));
$t->check('a WIM task for a model without minimums can still be created', '3:1:1:' . WET_EDU === wedTasks($pdo));
$pdo->exec("INSERT INTO `hardwareModelFirmwareMinimums` VALUES (401, '12345678-1111-2222-aaaa-123456789abc', '1.2.3', 'triplet')");
$modelMinimum = 'WinPE cannot verify the firmware minimums for this hardware model.';
$t->check('selecting a WIM edition also requires the model minimum policy', $modelMinimum === ImagingEngine::taskRefusal(
    new Image(5), TaskType::DEPLOY, false, true, false, false, false, 401
));
$waiting = new Task((int)$one('SELECT MAX(`taskID`) FROM `tasks`'));
$t->check('adding a minimum also stops WinPE from booting a previously queued deployment', $modelMinimum === ImagingEngine::hostTaskRefusal(
    $waiting, $waiting->getTaskType(), new Image(1), new Host(3)
));
foreach ([
    'host' => $host(3),
    'group sharing the same WIM file across models' => $group(4),
    'scheduled deployment' => $schedule(['hostID' => 3, 'isGroupTask' => 0]),
    'direct task write' => static function () {
        return (new Task())->set('name', 'wim')->set('hostID', 3)->set('imageID', 1)->set('typeID', 1)->save();
    },
] as $what => $call) {
    $seed();
    $pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = 401 WHERE `hostID` = 3');
    $before = wedTaskRows($pdo);
    $got = wedAsk($call);
    $t->check("$what refuses a deployment on a WIM image with a minimum: " . json_encode($got),
        is_string($got) && false !== strpos($got, $modelMinimum) && $before === wedTaskRows($pdo));
}
foreach ([
    ['/fog/api/v1/host/3/task', 'taskTypeID', 400],
    ['/fog/api/v2/hosts/3/tasks', 'taskTypeId', 422],
] as [$uri, $typeField, $status]) {
    $before = wedTaskRows($pdo);
    [$code, $answer] = $http('POST', $uri, [$typeField => 1]);
    $t->check("POST $uri refuses WIM creation, got $code " . substr($answer, 0, 200),
        $status === $code && false !== strpos($answer, $modelMinimum) && $before === wedTaskRows($pdo));
}
$pdo->exec('DELETE FROM `hardwareModelFirmwareMinimums` WHERE `hfmModelID` = 401');
$pdo->exec('UPDATE `hosts` SET `hostHardwareModelID` = NULL WHERE `hostHardwareModelID` = 401');
$pdo->exec('DELETE FROM `hardwareModels` WHERE `hwmID` = 401');
$seed();
$got = wedAsk($host(3, 15));
$t->check('a debug deploy has the refusal of every WIM image: ' . json_encode($got), is_string($got) && false !== strpos($got, 'WIM images support only deploy and capture tasks.') && '' === wedTasks($pdo));
$makes('a group with mixed images', $group(1), '1:1:3:' . WET_NONE . ',2:1:1:' . WET_PRO);
$t->check('a group with mixed images replaces the queued tasks', '5,5' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` IN (8, 9)'));
$makes('a group with a picked edition', $group(2, 5), '1:1:1:' . WET_EDU);
$makes('a list of hosts', $group((new Group())->set('name', 'x')->set('hosts', [2, 3])), '2:1:1:' . WET_PRO . ',3:1:1:' . WET_EDU);
$makes('a registration', static function () {
    Registration::queueDeploy(new Host(3), 'tester');
}, '3:1:1:' . WET_EDU);
foreach ([
    'a host' => [['hostID' => 3, 'isGroupTask' => 0], '3:1:1:' . WET_EDU],
    'a group' => [['hostID' => 1, 'isGroupTask' => 1], '1:1:3:' . WET_NONE . ',2:1:1:' . WET_PRO],
    'a group and a picked edition' => [['hostID' => 2, 'isGroupTask' => 1, 'imageID' => 2], '1:1:1:' . WET_PRO],
] as $what => list($fields, $tasks)) {
    $seed();
    $pdo->exec('DELETE FROM `tasks`');
    $got = wedAsk($schedule($fields));
    $text = $scheduler();
    $t->check("a schedule of $what is saved and runs: $tasks, got " . wedTasks($pdo) . json_encode([$got, $text]), 'saved' === $got && $tasks === wedTasks($pdo));
}
foreach ([
    ['/fog/host/2/task', ['taskTypeID' => 1], '2:1:1:' . WET_PRO],
    ['/fog/api/v1/host/2/task', ['taskTypeID' => 1], '2:1:1:' . WET_PRO],
    ['/fog/api/v2/hosts/2/tasks', ['taskTypeId' => 1], '2:1:1:' . WET_PRO],
    ['/fog/api/v1/group/2/task', ['taskTypeID' => 1, 'imageID' => 5, 'conflicts' => 'replace'], '1:1:1:' . WET_EDU],
    ['/fog/api/v2/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'replace'], '1:1:3:' . WET_NONE . ',2:1:1:' . WET_PRO],
] as list($uri, $body, $tasks)) {
    $seed();
    list($code, $answer) = $http('POST', $uri, $body);
    $t->check("POST $uri makes $tasks, got $code " . wedTasks($pdo) . substr($answer, 0, 200), $code < 300 && $tasks === wedTasks($pdo));
}

// --------------------------------------------------------- 2. the refusals

$missing = 'The image that holds the WIM file of Win11 Pro is missing or not enabled.';
$noFile = 'The image that holds the WIM file of Win11 Pro has no imported file.';
$changed = 'The WIM file changed after Win11 Pro chose its edition. Choose the edition again on the WIM File tab of this image.';
$refusals = [
    'the edition is not enabled' => ["UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 2", 'Image is not enabled'],
    'the owner is not enabled' => ["UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 1", $missing],
    'the owner is missing' => ['UPDATE `images` SET `imageWimSourceID` = 999 WHERE `imageID` = 2', $missing],
    'a capture on the owner' => ['UPDATE `images` SET `imageWimAppliedBytes` = 0, `imageGeneration` = 5 WHERE `imageID` = 1', $noFile],
    'the owner is a Partclone image' => ["UPDATE `images` SET `imageEngine` = 'partclone' WHERE `imageID` = 1", $noFile],
    'an import on the owner' => ['UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1', $changed],
    'an edition with no index' => ['UPDATE `images` SET `imageWimIndex` = 0 WHERE `imageID` = 2', $changed],
];
$places = [
    'a host' => $host(2),
    'a host, a picked image' => $host(4, 1, 2),
    'a group with mixed images' => $group(1),
    'a group, a picked image' => $group(2, 2),
    'a list of hosts' => $group((new Group())->set('name', 'x')->set('hosts', [1, 2])),
    'a schedule of a host' => $schedule(['hostID' => 2, 'isGroupTask' => 0]),
    'a schedule of a group' => $schedule(['hostID' => 1, 'isGroupTask' => 1]),
    'a schedule of a group with no hosts' => $schedule(['hostID' => 3, 'isGroupTask' => 1, 'imageID' => 2]),
    'a registration' => static function () {
        Registration::queueDeploy(new Host(2), 'tester');
    },
];
foreach ($refusals as $why => list($sql, $text)) {
    foreach ($places as $what => $call) {
        $seed();
        $unchecked($sql);
        $before = wedTaskRows($pdo);
        $got = wedAsk($call);
        $t->check("$why, $what: refused with its text, got " . json_encode($got), is_string($got) && false !== strpos($got, $text));
        $t->check("$why, $what: no row is written and no task is canceled", $before === wedTaskRows($pdo));
    }
}
// The API gives the same texts. One refusal for each call.
$plan = [
    'name' => 's', 'type' => 'C', 'minute' => '0', 'hour' => '1', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*',
    'isGroupTask' => 0, 'taskTypeID' => 1, 'hostID' => 2
];
foreach ([
    'the edition is not enabled' => ['/fog/host/2/task', ['taskTypeID' => 1, 'cancelSnapins' => true], 400],
    'the owner is not enabled' => ['/fog/api/v1/host/2/task', ['taskTypeID' => 1, 'cancelSnapins' => true], 400],
    'the owner is missing' => ['/fog/api/v2/hosts/2/tasks', ['taskTypeId' => 1, 'cancelSnapins' => true], 422],
    'a capture on the owner' => ['/fog/group/1/task', ['taskTypeID' => 1, 'conflicts' => 'replace', 'cancelSnapins' => true], 400],
    'the owner is a Partclone image' => ['/fog/api/v1/group/2/task', ['taskTypeID' => 1, 'imageID' => 2, 'conflicts' => 'replace'], 400],
    'an import on the owner' => ['/fog/api/v2/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'replace', 'cancelSnapins' => true], 422],
    'an edition with no index' => ['/fog/api/v1/scheduledtask', $plan, 400],
] as $why => list($uri, $body, $status)) {
    list($sql, $text) = $refusals[$why];
    $seed();
    $unchecked($sql);
    $before = wedTaskRows($pdo);
    list($code, $answer) = $http('POST', $uri, $body);
    $t->check("POST $uri, $why: $status '$text', got $code " . substr($answer, 0, 300), $status === $code && false !== strpos($answer, $text));
    $t->check("POST $uri, $why: no row is written and no task is canceled", $before === wedTaskRows($pdo));
    $t->check("POST $uri, $why: the answer does not name the owner", false === strpos($answer, 'Win11 Home'));
}
// A group task that the engine or the deploy policy refuses. It was a 500.
foreach (['/fog/api/v1/group/2/task' => ['taskTypeID', 'imageID', 400], '/fog/api/v2/groups/2/tasks' => ['taskTypeId', 'imageId', 422]] as $uri => list($typeField, $imageField, $status)) {
    $seed();
    list($code, $answer) = $http('POST', $uri, [$typeField => 8, $imageField => 1, 'conflicts' => 'replace']);
    $t->check("POST $uri: the engine refuses with $status, got $code " . substr($answer, 0, 200), $status === $code && false !== strpos($answer, 'WIM images do not support multicast.'));
    $seed();
    $pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('IMAGEVERIFYDEPLOYPOLICY', 'require')");
    $pdo->exec('DELETE FROM `imageVerifications`');
    $before = wedTaskRows($pdo);
    list($code, $answer) = $http('POST', $uri, [$typeField => 1, $imageField => 5, 'conflicts' => 'replace']);
    $t->check(
        "POST $uri: the deploy policy refuses with $status and names the edition, got $code " . substr($answer, 0, 300),
        $status === $code && false !== strpos($answer, 'Win11 Edu') && false === strpos($answer, 'Win11 Home') && $before === wedTaskRows($pdo)
    );
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYDEPLOYPOLICY'");
}
// The index is chosen again after the import.
$seed();
$pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` IN (1, 2)');
wedAsk($host(2));
$t->check('the edition is chosen again: its deploy works, got ' . wedTasks($pdo), '2:1:1:3:20000000000:5:2' === wedTasks($pdo));
$got = wedAsk($host(3));
$t->check('the other edition is still refused: ' . json_encode($got), is_string($got) && false !== strpos($got, str_replace('Pro', 'Edu', $changed)));
// The scheduler says why, and runs the other schedules.
$seed();
wedAsk($schedule(['hostID' => 2, 'isGroupTask' => 0]));
wedAsk($schedule(['hostID' => 4, 'isGroupTask' => 0]));
$pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1');
$text = $scheduler();
$t->check('a schedule that runs after an import is refused, and the log says why', 1 === substr_count($text, $changed));
$t->check('only the schedule of the owner makes a task: ' . wedTasks($pdo), '4:1:1:' . WET_NONE === wedTasks($pdo));

// ------------------------------------------------------------- 3. the boot

$stale = 'The WIM file changed after this task was created. Create the task again.';
$pro = '2:1:1:' . WET_PRO;
// Makes the task of host 2, and gives its ID.
$made = static function ($hostID = 2) use ($seed, $one, $host) {
    $seed();
    wedAsk($host($hostID));
    return (int)$one('SELECT MAX(`taskID`) FROM `tasks` WHERE `taskID` > 9');
};
foreach ([
    'nothing changed' => ['', ''],
    'an import on the owner' => ['UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1', $stale],
    'a capture on the owner' => ['UPDATE `images` SET `imageWimAppliedBytes` = 0, `imageGeneration` = 5 WHERE `imageID` = 1', $stale],
    'a new choice of the edition' => ['UPDATE `images` SET `imageWimIndex` = 5 WHERE `imageID` = 2', ''],
    'the owner is not enabled' => ["UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 1", 'Image is not enabled'],
    'the edition is not enabled' => ["UPDATE `images` SET `imageEnabled` = '0' WHERE `imageID` = 2", 'Image is not enabled'],
] as $why => list($sql, $text)) {
    $id = $made();
    if ('' !== $sql) {
        $pdo->exec($sql);
    }
    $Task = new Task($id);
    $got = ImagingEngine::hostTaskRefusal($Task, $Task->getTaskType(), $Task->getImage(), new Host(2));
    $t->check("boot, $why: '$text', got '$got'", $text === $got);
    $t->check("boot, $why: the task keeps its index", $pro === wedTasks($pdo));
}
$id = $made(4);
$pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1');
$Task = new Task($id);
$got = ImagingEngine::hostTaskRefusal($Task, $Task->getTaskType(), $Task->getImage(), new Host(4));
$t->check("boot, a task of the owner itself does not ask for the generation: '$got'", '' === $got);

// ------------------------------------------------------------- 4. an edit

$noType = static function ($name) {
    return "This task deploys one edition of a WIM file. Its type cannot change to $name.";
};
$edited = static function (array $changes) use ($made, $pdo) {
    $id = $made();
    $got = wedAsk(static function () use ($id, $changes) {
        $Task = new Task($id);
        foreach ($changes as $name => $value) {
            $Task->set($name, $value);
        }
        return $Task->save() ? 'saved' : 'not saved';
    });
    return [$got, wedTasks($pdo)];
};
foreach ([2 => 'Capture', 16 => 'Capture - Debug', 8 => 'Multi-Cast', 12 => 'All Snapins'] as $typeID => $name) {
    $got = $edited(['typeID' => $typeID]);
    $t->check("save(), type $name: refused, and no column changes: " . json_encode($got), ['400 ' . $noType($name), $pro] === $got);
}
foreach ([
    'another deploy type' => [['typeID' => 17], '2:17:1:' . WET_PRO],
    'another image' => [['imageID' => 3], '2:1:3:' . WET_NONE],
    'another image and Capture' => [['imageID' => 3, 'typeID' => 2], '2:2:3:' . WET_NONE],
    'the stored image' => [['imageID' => 1, 'name' => 'x'], $pro],
    'another field' => [['name' => 'x', 'shutdown' => 1], $pro],
] as $what => list($changes, $tasks)) {
    $got = $edited($changes);
    $t->check("save(), $what: $tasks, got " . json_encode($got), ['saved', $tasks] === $got);
}
$limit = ['SNAP_PERMS' => implode(',', WET_PERMS), 'WED_DENY' => '1'];
foreach ([
    '/fog/task' => ['PUT', 'typeID', 'imageID'],
    '/fog/api/v1/task' => ['PATCH', 'typeID', 'imageID'],
    '/fog/api/v2/tasks' => ['PATCH', 'typeId', 'imageId'],
] as $base => list($verb, $typeField, $imageField)) {
    foreach ([
        'Capture' => [[$typeField => 2], [], 400, $pro, $noType('Capture')],
        'Multicast' => [[$typeField => 8], [], 400, $pro, $noType('Multi-Cast')],
        'the edition sent back' => [[$imageField => 2, 'name' => 'x'], [], 200, $pro, ''],
        'another image' => [[$imageField => 3], [], 200, '2:1:3:' . WET_NONE, ''],
        'the owner, in scope' => [[$imageField => 1], [], 200, '2:1:1:' . WET_NONE, ''],
        'the owner, out of scope' => [[$imageField => 1], $limit, 404, $pro, ''],
        'the edition, its owner out of scope' => [[$imageField => 2], $limit, 200, $pro, ''],
        'Capture and another image' => [[$typeField => 2, $imageField => 3], [], 200, '2:2:3:' . WET_NONE, ''],
        'the name' => [['name' => 'x'], [], 200, $pro, ''],
    ] as $what => list($body, $more, $status, $tasks, $text)) {
        $id = $made();
        list($code, $answer) = $http($verb, "$base/$id", $body, $more);
        $t->check(
            "$verb $base, $what: $status $tasks, got $code " . wedTasks($pdo) . ' ' . substr($answer, 0, 300),
            $status === $code && $tasks === wedTasks($pdo) && ('' === $text || false !== strpos($answer, $text))
        );
        $t->check("$verb $base, $what: the answer does not name the owner", 'the owner, in scope' === $what || false === strpos($answer, 'Win11 Home'));
    }
}
// The audit log has readers who may not see the owner. So it says that the image
// changed, and not to what.
$trail = static function () use ($one) {
    return $one(
        "SELECT CONCAT_WS(':', COALESCE(`acOldValue`, '-'), COALESCE(`acNewValue`, '-'), `acRedacted`) FROM `auditChange`"
        . " WHERE `acSubjectType` = 'task' AND `acField` = 'imageID' ORDER BY `acID`"
    );
};
foreach ([
    'a deploy of the edition' => [2, null, 1],
    'a deploy of a plain image' => [4, null, 0],
    'another image for a task of the edition' => [2, ['imageID' => 3], 1],
    'another image for a plain task' => [4, ['imageID' => 3], 0],
] as $what => list($hostID, $change, $hidden)) {
    if (null === $change) {
        $seed();
        $pdo->exec('DELETE FROM `auditChange`');
        list($code) = $http('POST', "/fog/api/v1/host/$hostID/task", ['taskTypeID' => 1]);
    } else {
        $id = $made($hostID);
        $pdo->exec('DELETE FROM `auditChange`');
        list($code) = $http('PATCH', "/fog/api/v1/task/$id", $change);
    }
    $rows = $trail();
    $t->check(
        "$what: the audit log has the image, hidden $hidden, got $code '$rows'",
        $code < 300 && ($hidden ? 1 === preg_match('/\A[-]?:[-]?:1\z/', $rows) : ':1:0' === $rows || '1:3:0' === $rows)
    );
}
// Several tasks at once.
foreach ([
    'the edition' => [2, [], 202, $pro], 'another image' => [3, [], 202, '2:1:3:' . WET_NONE],
    'the owner, in scope' => [1, [], 202, '2:1:1:' . WET_NONE], 'the owner, out of scope' => [1, $limit, 404, $pro],
] as $what => list($imageID, $more, $status, $tasks)) {
    $id = $made();
    list($code, $answer) = $http('PUT', '/fog/api/v1/task/join', ['ids' => [$id], 'imageID' => $imageID], $more);
    $t->check("PUT task/join, $what: $status $tasks, got $code " . wedTasks($pdo) . ' ' . substr($answer, 0, 300), $status === $code && $tasks === wedTasks($pdo));
}

// ------------------------------------------- 5. a delete, and an import

class WetImage extends ImageManagement
{
    use EfdPageStub;
}

/** Runs the check-in of a computer once, at one event of a delete. */
class WetDuring
{
    /** @var string the scratch database */
    private $_database;
    /** @var string */
    private $_event = '';
    /** @var int */
    private $_taskID = 0;
    /** @var string */
    private $_answer = '';

    public function __construct(string $database)
    {
        $this->_database = $database;
    }

    public function arm(string $event, int $taskID): void
    {
        $this->_event = $event;
        $this->_taskID = $taskID;
        $this->_answer = '';
    }

    public function fire(string $event): void
    {
        if ($event !== $this->_event) {
            return;
        }
        $this->_event = '';
        $proc = proc_open(
            [PHP_BINARY, __FILE__, '--checkin', $this->_database, (string)$this->_taskID],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        $out = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($proc);
        $this->_answer = (string)substr($out, (int)strpos($out, 'WET:') + 4);
    }

    public function answer(): string
    {
        return $this->_answer;
    }
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wet-token';
$page = static function ($method, array $taskIDs) {
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'delete';
    $GLOBALS['id'] = $taskIDs[0];
    $GLOBALS['filter_input_array_fixture'] = $_POST = ['remitems' => $taskIDs];
    try {
        (new WetImage())->$method();
    } catch (EfdSent $sent) {
        return $sent->status . ' ' . json_encode($sent->body);
    }
    return 'nothing';
};
// Not $id: that is a global of the page.
$deletes = [
    'the page' => static function () use ($page) {
        return $page('delete', [2]);
    },
    'the list' => static function () use ($page) {
        return $page('deletemulti', [2, 3]);
    },
    'the API' => static function () {
        Route::delete('image', 2);
    },
    'the API, several' => static function () {
        Route::deletemass('image', ['id' => [2]]);
    },
    'the model' => static function () {
        (new Image(2))->destroy();
    },
];
$gone = 'SELECT COUNT(*) FROM `images` WHERE `imageID` = 2';
$logged = 'SELECT CONCAT_WS(\':\', `logImageName`, `taskStateID`) FROM `taskLog` WHERE `taskID` = %d ORDER BY `id` DESC LIMIT 1';
foreach ($deletes as $what => $call) {
    foreach ([1 => 'queued', 3 => 'running'] as $state => $name) {
        $taskID = $made();
        wedAsk($host(3));
        $pdo->exec("UPDATE `tasks` SET `taskStateID` = $state WHERE `taskID` = $taskID");
        $got = wedAsk($call);
        $t->check("delete by $what: the edition is gone: " . json_encode($got), '0' === $one($gone));
        $t->check(
            "delete by $what: the $name task is canceled, and keeps its index: " . wedTasks($pdo),
            '5' === $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $taskID") && 0 === strpos(wedTasks($pdo), '2:1:1:3:20000000000:4:-')
        );
        $t->check("delete by $what: the task log names the edition: " . $one(sprintf($logged, $taskID)), 'Win11 Pro:5' === $one(sprintf($logged, $taskID)));
        $t->check("delete by $what: the task of the other edition stays", '1' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskHostID` = 3'));
    }
}
$taskID = $made();
$pdo->exec("UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = $taskID");
wedAsk($deletes['the model']);
$t->check(
    'a finished task stays, with no edition: ' . wedTasks($pdo),
    '4' === $one("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $taskID") && '2:1:1:3:20000000000:4:-' === wedTasks($pdo)
);
// A computer read its task, and then the edition was deleted.
$made();
$Task = new Task((int)$one('SELECT MAX(`taskID`) FROM `tasks`'));
$t->check('the computer has a task to check in', $Task->isValid() && 1 === (int)$Task->get('stateID'));
wedAsk($deletes['the API']);
$t->check(
    'a check-in after the delete ends, and the task stays canceled: ' . wedTasks($pdo),
    false === $Task->taskCheckIn() && '5' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` > 9')
        && '2:1:1:3:20000000000:4:-' === wedTasks($pdo)
);
// A computer that checks in during the delete: before the tasks are
// canceled, and after that, while the delete is not complete.
$during = new WetDuring($database);
foreach (['DESTROY_IMAGE', 'DELETEMASS_API'] as $event) {
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register($event, static function () use ($during, $event) {
        $during->fire($event);
    });
}
foreach (['DESTROY_IMAGE', 'DELETEMASS_API'] as $event) {
    $during->arm($event, $made());
    $got = wedAsk($deletes['the API']);
    $state = $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` > 9');
    $t->check("a check-in during the delete ($event) ran: " . $during->answer(), in_array($during->answer(), ['in', 'refused'], true));
    // MariaDB 11.6 and later can refuse the delete: a row changed under it.
    $t->check(
        "a check-in during the delete ($event): the task is canceled, or the delete is refused: $state " . wedTasks($pdo) . ' ' . json_encode($got),
        '0' === $one($gone)
            ? '5' === $state && '2:1:1:3:20000000000:4:-' === wedTasks($pdo)
            : is_string($got) && '2:1:1:' . WET_PRO === wedTasks($pdo)
    );
}
// A cancel that the database refuses: as for an image that is no edition,
// the delete goes on. The task then keeps the index of the edition.
$refused = [];
foreach ([3, 2] as $imageID) {
    $seed();
    wedAsk($host(2, 1, $imageID));
    $pdo->exec(
        "CREATE TRIGGER `refuse` BEFORE UPDATE ON `tasks` FOR EACH ROW BEGIN IF NEW.`taskStateID` = 5"
        . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test'; END IF; END"
    );
    $got = wedAsk(static function () use ($imageID) {
        Route::delete('image', $imageID);
    });
    $pdo->exec('DROP TRIGGER `refuse`');
    $refused[] = [$got, $one("SELECT COUNT(*) FROM `images` WHERE `imageID` = $imageID"), $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` > 9')];
}
$t->check('a cancel that fails: the answer for an edition is that for an image: ' . json_encode($refused), $refused[0] === $refused[1]);
$t->check('a cancel that fails: the task keeps the index, not that of the owner: ' . wedTasks($pdo), '2:1:1:3:20000000000:4:-' === wedTasks($pdo));
// The user is in site 10 with host 1. Host 3, in site 20, has a task of
// image 2, which no host has.
$bound = static function ($state) use ($seed, $pdo, $host) {
    $seed();
    wedAsk($host(3, 1, 2));
    $pdo->exec("UPDATE `tasks` SET `taskStateID` = $state WHERE `taskID` > 9");
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 3 WHERE `hostID` = 2');
    $pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'a'), (20, 'b')");
    $pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
    $pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (10, 1), (10, 2), (20, 3), (20, 4)');
    wedCan('image.view', 'image.delete', 'host.view', 'task.view');
};
foreach ($deletes as $what => $call) {
    $bound(1);
    $before = wedTaskRows($pdo);
    $got = wedAsk($call);
    $t->check("delete by $what, a task outside the sites: refused, got " . json_encode($got), is_string($got) && 1 === preg_match('/1 host outside your sites uses th(is|ese) images?\./', $got));
    $t->check("delete by $what, a task outside the sites: nothing changes", '1' === $one($gone) && $before === wedTaskRows($pdo));
}
$bound(4);
$got = wedAsk($deletes['the API']);
$t->check('delete, a finished task outside the sites does not count: ' . json_encode($got), '0' === $one($gone));

// A task of an edition is a task of the file, so the file stays.
$made();
$got = wedAsk(static function () {
    return WimImport::import(1, 1);
});
$t->check('a queued task of an edition blocks an import: ' . json_encode($got), is_string($got) && false !== strpos($got, 'This image has an active task. Wait for it or cancel it, then import again.'));
$pdo->exec('UPDATE `tasks` SET `taskStateID` = 5 WHERE `taskID` > 9');
$got = wedAsk(static function () {
    return WimImport::import(1, 1);
});
$t->check('after the task, the import works: ' . json_encode($got), is_array($got) && '5' === $one('SELECT `imageGeneration` FROM `images` WHERE `imageID` = 1'));
$got = wedAsk($host(2));
$t->check('after the import, the edition must be chosen again: ' . json_encode($got), is_string($got) && false !== strpos($got, $changed));

$t->finish();
