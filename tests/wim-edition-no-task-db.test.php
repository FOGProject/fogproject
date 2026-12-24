<?php
/**
 * Several images from one WIM file: no task runs with an edition (#3571).
 *
 * THE RISK. An edition has no files yet that a task could use. A task that
 * reaches a computer erases its disk first. So each way to make a task, a
 * schedule or a boot PIN with an edition is refused by name, and the refusal
 * writes no row and cancels no task.
 *
 *  1. The rule: ImagingEngine and Image::assertCapturable().
 *  2. A host and a group, by the model.
 *  3. The API: a task of a host and of a group, a direct write and a direct
 *     edit of a task, a schedule and a boot PIN.
 *  4. A schedule, and a schedule that runs.
 *  5. The computer: quick registration, Replace Host, iPXE Deploy Image and a
 *     boot PIN.
 *  6. No reader and no task writes a storage group row for an edition.
 *
 * FOG_TEST_SERIAL: a host replacement holds a server-wide GET_LOCK.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-no-task-db.test.php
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
    wntOnline();
}

/**
 * A storage node that always answers the online probe.
 *
 * @return void
 */
function wntOnline()
{
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
        public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
        {
            return [true];
        }
    });
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition tasks: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/boot-filter-input-fixture.php';

use FOG\Boot\HostReplace;
use FOG\Boot\IpxeBootMenu;
use FOG\Boot\Registration;
use FOG\Items\BootPin;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\Util\ImagingEngine;

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-edition-no-task-db');
error_reporting(E_ERROR | E_PARSE);
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
efdBind($pdo, $database);
wedRig();
wntOnline();
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttInitrd`, `ttKernelArgs`, `ttKernel`, `ttIsAdvanced`)'
    . " VALUES (12, 'All Snapins', 'i', 'fog', 'both', '', '', '', '1')"
);
// A refusal is an exception here, as it is for each caller in the product.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);

const WNT_TEXT = 'Image Win11 Pro uses the WIM file of another image. FOG cannot run a task with it yet.';
const WNT_MULTICAST = 'WIM images do not support multicast.';

// Host 1 has the Partclone image. Hosts 2 and 3 have the edition. Host 4 has
// the owner. Group 1 has hosts 1 and 2, group 2 has host 1, group 3 has no
// hosts. Host 1 has a queued deploy, host 2 a queued snapin task.
$seed = static function () use ($pdo, $root) {
    wedSeed($pdo, $root);
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 3), (2, 'h2', 2), (3, 'h3', 2), (4, 'h4', 1)");
    $pdo->exec(
        'INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES'
        . " (1, '02:00:00:00:92:01', 1, 0), (2, '02:00:00:00:92:02', 1, 0), (3, '02:00:00:00:92:03', 1, 0), (4, '02:00:00:00:92:04', 1, 0)"
    );
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'mixed'), (2, 'plain'), (3, 'empty')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1), (1, 2)');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`, `taskNFSMemberID`)'
        . " VALUES (8, 'snapins', 2, 1, 12, NULL, 1, 1), (9, 'deploy', 1, 1, 1, 3, 1, 1)"
    );
};
// Every row that a refusal must not write, change or cancel.
$world = static function () use ($pdo) {
    $all = [];
    foreach (['tasks', 'scheduledTasks', 'bootPins', 'multicastSessions', 'multicastSessionsAssoc', 'snapinJobs', 'snapinTasks', 'imageGroupAssoc'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
// host:type:image of each task that the seed did not write.
$tasks = static function () use ($one) {
    return $one("SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskImageID`) FROM `tasks` WHERE `taskID` > 9 ORDER BY `taskID`");
};
// A call that must be refused with this text, and change nothing.
$refused = static function ($what, callable $call, $text = WNT_TEXT) use ($t, $seed, $world) {
    $seed();
    $before = $world();
    $got = wedAsk($call);
    $t->check(
        "$what: refused with its text, got " . json_encode($got),
        is_string($got) && preg_replace('/^\d+ /', '', $got) === $text
    );
    $t->check("$what: no row is written and no task is canceled", $before === $world());
};
$type = static function ($id) {
    return Route::getItem('tasktype', $id);
};

// ------------------------------------------------------------- 1. the rule

$seed();
foreach ([TaskType::DEPLOY, TaskType::DEPLOY_NO_SNAPINS, TaskType::CAPTURE, TaskType::DEPLOY_DEBUG] as $id) {
    foreach ([true, false] as $registered) {
        $got = ImagingEngine::taskRefusal(new Image(2), $id, false, $registered);
        $t->check("taskRefusal(): type $id, registered " . json_encode($registered) . ": $got", WNT_TEXT === $got);
    }
}
$t->check('taskRefusal(): multicast keeps its text', WNT_MULTICAST === ImagingEngine::taskRefusal(new Image(2), TaskType::MULTICAST, true, true));
$t->check('refusal(): FOS is refused', WNT_TEXT === ImagingEngine::refusal(new Image(2)));
$t->check('refusal(): WinPE is refused', WNT_TEXT === ImagingEngine::refusal(new Image(2), false, ImagingEngine::RUNNER_WINPE));
$t->check('refusal(): multicast keeps its text', WNT_MULTICAST === ImagingEngine::refusal(new Image(2), true));
foreach ([1 => 'the owner', 4 => 'a captured image'] as $id => $what) {
    $t->check(
        "$what can still be deployed",
        '' === ImagingEngine::taskRefusal(new Image($id), TaskType::DEPLOY, false, true)
            && '' === ImagingEngine::refusal(new Image($id), false, ImagingEngine::RUNNER_WINPE)
    );
}
$got = wedAsk(static function () {
    (new Image(2))->assertCapturable();
});
$t->check('assertCapturable() refuses it: ' . json_encode($got), '400 ' . WNT_TEXT === $got);
$got = wedAsk(static function () {
    (new Image(1))->assertCapturable();
});
$t->check('assertCapturable() allows the owner: ' . json_encode($got), null === $got);

// ----------------------------------------------------- 2. a host and a group

foreach ([1 => 'Deploy', 17 => 'Deploy without snapins', 2 => 'Capture'] as $id => $name) {
    $refused("host, $name", static function () use ($type, $id) {
        return (new Host(2))->createImagePackage($type($id), 'Task');
    });
}
// It is also asked to cancel the queued snapins of the host.
$refused('host, Capture that cancels the queued snapins', static function () use ($type) {
    return (new Host(2))->createImagePackage($type(2), 'Task', false, false, false, false, 't', '', false, false, false, false, 0, 0, true);
});
$refused('host, Multicast', static function () use ($type) {
    return (new Host(2))->createImagePackage($type(8), 'Task');
}, WNT_MULTICAST);
// A picked image: the host has the owner, and the task names the edition.
$refused('host, a picked image', static function () use ($type) {
    return (new Host(4))->createImagePackage($type(1), 'Task', false, false, false, false, 't', '', false, false, false, false, 0, 0, false, NodeAddress::FAMILY_AUTO, 0, 2);
});
$group = static function ($typeID, $groupID = 1, $imageID = 0, array $replace = [9]) use ($type) {
    return static function () use ($type, $typeID, $groupID, $imageID, $replace) {
        return (new Group($groupID))->createImagePackage(
            $type($typeID),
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
            $replace
        );
    };
};
// Group 1 has a host with another image, and its queued task is to be replaced.
foreach ([1 => 'Deploy', 17 => 'Deploy without snapins', 2 => 'Capture'] as $id => $name) {
    $refused("group with mixed images, $name", $group($id));
}
$refused('group, a picked image', $group(1, 2, 2));
$refused('group, Multicast of a picked image', $group(8, 2, 2), WNT_MULTICAST);
$refused('list of hosts, Deploy', static function () use ($type) {
    return (new Group())->set('name', 'x')->set('hosts', [2, 3])->createImagePackage($type(1), 'Task');
});
// The same calls make a task with another image, so the refusals above say something.
$seed();
$got = wedAsk($group(1, 2));
$t->check('the same group task with another image is made, and replaces the queued task: ' . $tasks(), '1:1:3' === $tasks() && '5' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 9'));
$seed();
$got = wedAsk(static function () use ($type) {
    return (new Host(4))->createImagePackage($type(1), 'Task');
});
$t->check('a deploy of the owner is made as before: ' . $tasks(), '4:1:1' === $tasks());
$seed();
$got = wedAsk(static function () use ($type) {
    return (new Host(2))->createImagePackage($type(1), 'Task', false, false, false, false, 't', '', false, false, false, false, 0, 0, false, NodeAddress::FAMILY_AUTO, 0, 3);
});
$t->check('a host with an edition can deploy another picked image: ' . $tasks() . json_encode($got), '2:1:3' === $tasks());

// ------------------------------------------------------------- 3. the API

$http = static function ($method, $uri, $body = []) use ($database) {
    $env = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, (string)json_encode($body), $env, false);
    return [$r['status'], $r['body'], $r['log']];
};
// $status is 0 when the code is not the point: a refused group task gives a
// 500 for each engine refusal, with the text in the log only.
$refusedHttp = static function ($method, $uri, array $body, $status = 400, $text = WNT_TEXT) use ($t, $seed, $world, $http) {
    $seed();
    $before = $world();
    list($code, $answer, $log) = $http($method, $uri, $body);
    $t->check(
        "$method $uri " . json_encode($body) . ": refused with its text, got $code " . substr($answer, 0, 300),
        $status ? $status === $code && false !== strpos($answer, $text) : $code >= 400 && false !== strpos($answer . $log, $text)
    );
    $t->check("$method $uri " . json_encode($body) . ': no row is written and no task is canceled', $before === $world());
};
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach ([1, 17, 2] as $id) {
        $refusedHttp('POST', "$base/host/2/task", ['taskTypeID' => $id, 'cancelSnapins' => true]);
    }
    $refusedHttp('POST', "$base/host/2/task", ['taskTypeID' => 8], 400, WNT_MULTICAST);
    foreach ([1, 2] as $id) {
        $refusedHttp('POST', "$base/group/1/task", ['taskTypeID' => $id, 'conflicts' => 'replace', 'cancelSnapins' => true], 0);
    }
    $refusedHttp('POST', "$base/group/2/task", ['taskTypeID' => 1, 'imageID' => 2, 'conflicts' => 'replace'], 0);
    // A direct write of a task, and an edit that gives a task another image.
    $new = ['name' => 'direct', 'typeID' => 1, 'stateID' => 1, 'storagegroupID' => 1, 'storagenodeID' => 1];
    // The API creates no task with any image; the model is in part 4.
    $direct = '/fog' === $base ? [400, 'Required database field is empty: id'] : [405, 'A task is not created here.'];
    foreach ([['hostID' => 3, 'imageID' => 2], ['hostID' => 4, 'imageID' => 1]] as $target) {
        $refusedHttp('POST', "$base/task", $target + $new, $direct[0], $direct[1]);
    }
    $refusedHttp('PUT', "$base/task/9", ['imageID' => 2]);
    $refusedHttp('PUT', "$base/task/join", ['ids' => [9], 'imageID' => 2]);
    // A schedule.
    $plan = [
        'name' => 's', 'type' => 'C', 'minute' => '0', 'hour' => '1', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*',
        'isGroupTask' => 0, 'taskTypeID' => 1, 'hostID' => 2
    ];
    $refusedHttp('POST', "$base/scheduledtask", $plan);
    $refusedHttp('POST', "$base/scheduledtask", ['taskTypeID' => 2] + $plan);
    $refusedHttp('POST', "$base/scheduledtask", ['isGroupTask' => 1, 'hostID' => 1] + $plan);
    $refusedHttp('POST', "$base/scheduledtask", ['taskTypeID' => 8] + $plan, 400, WNT_MULTICAST);
    // A boot PIN.
    $refusedHttp('POST', "$base/image/2/pin", ['minutes' => 60]);
}
$refusedHttp('POST', '/fog/api/v2/hosts/2/tasks', ['taskTypeId' => 1], 422);
$refusedHttp('POST', '/fog/api/v2/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'replace'], 0);
// An archived generation skips the rule above. An edition has no archive.
foreach (['/fog/host/2/task' => 'taskTypeID', '/fog/api/v1/host/2/task' => 'taskTypeID', '/fog/api/v2/hosts/2/tasks' => 'taskTypeId'] as $uri => $field) {
    foreach ([0, 3, 4] as $generation) {
        $seed();
        $before = $world();
        list($code, $answer) = $http('POST', $uri, [$field => 1, 'generation' => $generation]);
        $t->check(
            "POST $uri: the archived generation $generation is refused, got $code " . substr($answer, 0, 200),
            $code >= 400 && $code < 500 && $before === $world()
        );
    }
}
$seed();
list($code, $answer) = $http('POST', '/fog/api/v1/host/4/task', ['taskTypeID' => 1]);
$t->check("the API makes a task with the owner as before, got $code " . substr($answer, 0, 200), $code < 300 && '4:1:1' === $tasks());

// ---------------------------------------------- 4. a schedule, and its run

$schedule = static function (array $fields) {
    return static function () use ($fields) {
        $Task = new ScheduledTask();
        foreach ($fields + ['name' => 's', 'type' => 'C', 'minute' => '*', 'hour' => '*', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*'] as $name => $value) {
            $Task->set($name, $value);
        }
        return $Task->save() ? 'saved' : 'not saved';
    };
};
$refused('a schedule of a host', $schedule(['taskTypeID' => 1, 'hostID' => 2, 'isGroupTask' => 0]));
$refused('a schedule of a group', $schedule(['taskTypeID' => 1, 'hostID' => 1, 'isGroupTask' => 1]));
$refused('a schedule, Capture', $schedule(['taskTypeID' => 2, 'hostID' => 2, 'isGroupTask' => 0]));
$refused('a schedule, Multicast', $schedule(['taskTypeID' => 8, 'hostID' => 2, 'isGroupTask' => 0]), WNT_MULTICAST);
// Group 3 has no hosts, so only the picked image can be judged. Image 1 is a
// WIM image, image 3 a Partclone image.
$empty = ['hostID' => 3, 'isGroupTask' => 1];
$refused('a schedule of a group with no hosts', $schedule(['taskTypeID' => 1, 'imageID' => 2] + $empty));
$refused('a multicast schedule of a WIM image, no hosts', $schedule(['taskTypeID' => 8, 'imageID' => 1] + $empty), WNT_MULTICAST);
foreach ([
    'Partclone, Deploy' => [1, 3], 'Partclone, Multicast' => [8, 3], 'the owner, Deploy' => [1, 1], 'no picked image' => [1, null],
] as $what => list($typeID, $imageID)) {
    $seed();
    $got = wedAsk($schedule(['taskTypeID' => $typeID, 'imageID' => $imageID] + $empty));
    $t->check(
        "a schedule of a group with no hosts, $what: saved as before " . json_encode($got),
        'saved' === $got && "$typeID:" . (int)$imageID === $one("SELECT CONCAT_WS(':', `stTaskTypeID`, COALESCE(`stImageID`, 0)) FROM `scheduledTasks`")
    );
}
// A schedule from before this check.
$stored = static function (array $row, array $changes) use ($seed, $pdo, $one) {
    $seed();
    $pdo->prepare(
        'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stMinute`, `stHour`, `stDOM`, `stMonth`, `stDOW`, `stIsGroup`,'
        . " `stGroupHostID`, `stTaskTypeID`, `stImageID`, `stActive`) VALUES (5, 'old', 'C', '0', '1', '*', '*', '*', ?, 3, ?, ?, ?)"
    )->execute(array_merge([$row[3] ?? '1'], array_slice($row, 0, 3)));
    $got = wedAsk(static function () use ($changes) {
        $Task = new ScheduledTask(5);
        foreach ($changes as $name => $value) {
            $Task->set($name, $value);
        }
        return $Task->save() ? 'saved' : 'not saved';
    });
    return [$got, $one("SELECT CONCAT_WS(':', `stName`, `stTaskTypeID`, `stImageID`, `stActive`) FROM `scheduledTasks` WHERE `stID` = 5")];
};
$got = $stored([8, 1, '1'], ['name' => 'new', 'imageID' => 1]);
$t->check('no hosts: an edit that keeps the image and the type is saved as before: ' . json_encode($got), ['saved', 'new:8:1:1'] === $got);
foreach ([
    'another image' => [[1, 3, '1'], ['imageID' => 2], WNT_TEXT, 'old:1:3:1'],
    'an imaging type' => [[10, 2, '1'], ['taskTypeID' => 1], WNT_TEXT, 'old:10:2:1'],
    'Multicast' => [[1, 1, '1'], ['taskTypeID' => 8], WNT_MULTICAST, 'old:1:1:1'],
    'active again' => [[1, 2, '0'], ['isActive' => 1], WNT_TEXT, 'old:1:2:0'],
    'active again, as text' => [[1, 2, '0'], ['isActive' => 'y'], WNT_TEXT, 'old:1:2:0'],
    'a group, as text' => [[1, 2, '1', '0'], ['isGroupTask' => 'y'], WNT_TEXT, 'old:1:2:1'],
] as $what => list($row, $changes, $text, $left)) {
    $got = $stored($row, $changes);
    $t->check("no hosts: an edit to $what is refused: " . json_encode($got), ["400 $text", $left] === $got);
}
$refused('a direct write of a task', static function () {
    return (new Task())->set('typeID', 1)->set('hostID', 3)->set('imageID', 2)->set('stateID', 1)->save();
});
$refused('an edit that gives a task the edition', static function () {
    return (new Task(9))->set('imageID', 2)->save();
});

// The image of the host changed after the schedule was made.
$log = tempnam(sys_get_temp_dir(), 'wnt');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 60);
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SCHEDULERGLOBALENABLED', '1')");
$run = static function () use ($log) {
    file_put_contents($log, '');
    \FOG\Base\FOGBase::clearSettingsCache();
    $class = new \ReflectionClass(\FOG\Service\TaskScheduler::class);
    $method = $class->getMethod('_commonOutput');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $method->invoke($class->newInstanceWithoutConstructor());
    return (string)file_get_contents($log);
};
$seed();
$pdo->exec(
    'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stMinute`, `stHour`, `stDOM`, `stMonth`, `stDOW`,'
    . " `stIsGroup`, `stGroupHostID`, `stActive`) VALUES (1, 'edition', 'C', 1, '*', '*', '*', '*', '*', '0', 2, '1'),"
    . " (2, 'mixed', 'C', 1, '*', '*', '*', '*', '*', '1', 1, '1'), (3, 'owner', 'C', 1, '*', '*', '*', '*', '*', '0', 4, '1')"
);
$text = $run();
$t->check('a schedule that runs is refused, and the log says why', 1 === substr_count($text, 'Skipping scheduled task 1: ' . WNT_TEXT));
$t->check('a schedule of a group that runs is refused too', 1 === substr_count($text, 'Skipping scheduled task 2: ' . WNT_TEXT));
$t->check('only the schedule of the owner makes a task: ' . $tasks(), '4:1:1' === $tasks());
$t->check('the queued tasks stay', '1,1' === $one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` IN (8, 9)'));

// --------------------------------------------------------- 5. the computer

$refused('quick registration', static function () {
    Registration::queueDeploy(new Host(3), 'tester');
});
$seed();
$got = wedAsk(static function () {
    Registration::queueDeploy(new Host(4), 'tester');
});
$t->check('quick registration with the owner images the computer: ' . json_encode($got), '0 Done, with imaging' === $got && '4:1:1' === $tasks());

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
$seed();
$before = $world();
$boot->falseTasking(false, new Image(2));
$t->check("iPXE Deploy Image is refused: {$boot->reason}", WNT_TEXT === $boot->reason && $before === $world());
$refused('a boot PIN', static function () {
    return BootPin::issueForImage(2, 1, 60);
});

// Replace Host, through the whole request.
$ip = '198.18.' . mt_rand(0, 255) . '.' . mt_rand(1, 254);
register_shutdown_function(static function () use ($ip) {
    @unlink(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fog_auth_ratelimit_' . md5($ip));
});
$login = bin2hex(random_bytes(8));
$pdo->prepare('UPDATE `users` SET `uPass` = ? WHERE `uId` = 1')->execute([password_hash($login, PASSWORD_DEFAULT)]);
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_REGISTRATION_ENABLED', '1'), ('FOG_HOST_IDENTIFY_SMBIOS', 'off')");
\FOG\Base\FOGBase::clearSettingsCache();
$_SERVER['REQUEST_METHOD'] = 'POST';
$replace = static function ($action, $host, array $more = []) use ($ip, $login, $one) {
    $name = $one("SELECT `uName` FROM `users` WHERE `uId` = 1");
    $post = array_map('base64_encode', ['username' => $name, 'password' => $login, 'host' => $host, 'mac' => '02:00:00:00:92:f1'] + $more);
    $GLOBALS['filter_input_fixture'] = [INPUT_POST => ['action' => $action] + $post, INPUT_GET => [], INPUT_SERVER => ['REMOTE_ADDR' => $ip]];
    \FOG\Base\FOGBase::$requestMacs = [];
    ob_start();
    try {
        (new \ReflectionClass(HostReplace::class))->newInstanceWithoutConstructor()->handle();
    } finally {
        $body = (string)ob_get_clean();
    }
    return $body;
};
foreach (['h3' => [WNT_TEXT, '', 3], 'h4' => ['Done, with imaging', '4:1:1', 4]] as $host => list($outcome, $made, $hostID)) {
    $seed();
    $before = $world();
    $body = $replace('preview', $host);
    $t->check("Replace Host, preview of $host: " . json_encode($body), 0 === strpos($body, "#!ok\nhost=$host\n") && $before === $world());
    $macs = preg_match('/^macs=(.*)$/m', $body, $m) ? $m[1] : '';
    $body = $replace('commit', $host, ['expectmacs' => $macs, 'doimage' => '1']);
    $t->check("Replace Host, commit of $host: " . json_encode($body), "#!ok\n$outcome" === $body);
    $t->check(
        "Replace Host, commit of $host: the computer is replaced, and its task is '$made': " . $tasks(),
        $made === $tasks() && '02:00:00:00:92:f1' === $one("SELECT `hmMAC` FROM `hostMAC` WHERE `hmHostID` = $hostID")
    );
    $t->check("Replace Host of $host: no storage group row for the edition", 0 === wedGroupRows($pdo));
}
$GLOBALS['filter_input_fixture'] = [];

// --------------------------------------------------- 6. no storage group row

$readers = [
    'an inventory task of a host' => static function () use ($type) {
        (new Host(3))->createImagePackage($type(10), 'Task');
    },
    'a deploy of a host' => static function () use ($type) {
        (new Host(3))->createImagePackage($type(1), 'Task');
    },
    'a deploy of a group' => $group(1),
    'queueDeploy()' => static function () {
        Registration::queueDeploy(new Host(3), 'tester');
    },
    'getStorageGroup()' => static function () {
        return (int)(new Image(2))->getStorageGroup()->get('id');
    },
];
foreach ($readers as $what => $call) {
    $seed();
    $got = wedAsk($call);
    $t->check("$what: no storage group row for the edition: " . json_encode($got), 0 === wedGroupRows($pdo));
    if ('getStorageGroup()' === $what) {
        $t->check('getStorageGroup() of an edition is the lowest group', 1 === $got);
    }
    if ('an inventory task of a host' === $what) {
        $t->check('an inventory task of a host with an edition is made: ' . $tasks(), 0 === strpos($tasks(), '3:10'));
    }
}
$seed();
list($code) = $http('GET', '/fog/api/v1/image/2');
$t->check("GET /image/{id}: no storage group row for the edition, got $code", 200 === $code && 0 === wedGroupRows($pdo));
// An image that is not an edition is as before: it still gets its primary row.
$seed();
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 4');
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (4, 2, 0)');
$got = (int)(new Image(4))->getStorageGroup()->get('id');
$t->check("another image keeps its own group: $got", 2 === $got && '1' === $one('SELECT `igaPrimary` FROM `imageGroupAssoc` WHERE `igaImageID` = 4'));

$t->finish();
