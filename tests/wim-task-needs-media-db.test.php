<?php
/**
 * A WIM task is not made when no WinPE media can boot it (#3973).
 *
 * THE RISK. FOG took a WIM task with no complete media set to "Use for WIM
 * imaging". The task could only fail at the computer. The refusal must be
 * made where a task is made, and nowhere else: a schedule can be saved before
 * the media exists, a stored task can still be canceled after the media is
 * gone, and a Partclone task never reads the media.
 *
 *  1. Each way to make a WIM task, with each kind of media that cannot be
 *     used. No row is written and nothing is canceled.
 *  2. The API answers 400 with the text, for any user.
 *  3. A database that cannot answer about the media: no task, and no SQL text.
 *  4. Partclone does not read the media.
 *  5. A stored task is saved and canceled with no media.
 *  6. A schedule is saved, its run is refused and logged, and it stays active.
 *  7. Quick Registration keeps the host and prints the refusal.
 *
 * An archived Partclone generation of a WIM image is in
 * archived-bulk-form-post-db. The boot menu is in bootmenu-wim-task.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-task-needs-media-db.test.php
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

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM task without WinPE media: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';

use FOG\Items\BootPin;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\NodeAddress;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Router\Route;

const WNM_TEXT = 'No complete WinPE media is set to "Use for WIM imaging".';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
$pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
FogTestHarness::boot('wim-task-needs-media-db');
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
$setting = static function ($key, $value) use ($pdo) {
    $pdo->prepare('REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$key, $value]);
};

// Image 1 is WIM with an imported file, 2 is an edition of it, 3 is
// Partclone, 4 is WIM with no imported file. Host 1 has image 3, host 2 the
// edition, host 3 image 4, host 4 image 1. Group 1 has hosts 1 and 2, group 2
// has host 1. The world has one media that can be used.
$seed = static function ($media = '') use ($pdo, $root) {
    wedTaskSeed($pdo, $root);
    $pdo->exec('UPDATE `hosts` SET `hostImage` = 4 WHERE `hostID` = 3');
    if ('' !== $media) {
        $pdo->exec($media);
    }
};
$type = static function ($id) {
    return Route::getItem('tasktype', $id);
};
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
// Task 9, the queued deploy of host 1, is to be replaced.
$group = static function ($Group, $imageID = 0, $typeID = 1) use ($type) {
    return static function () use ($type, $Group, $imageID, $typeID) {
        return (is_object($Group) ? $Group : new Group($Group))->createImagePackage(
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
            [9]
        );
    };
};
$row = static function (array $fields) {
    return static function () use ($fields) {
        $Task = new Task();
        foreach ($fields + ['name' => 'Task', 'stateID' => 1, 'storagegroupID' => 1, 'storagenodeID' => 1] as $name => $value) {
            $Task->set($name, $value);
        }
        return $Task->save() ? 'saved' : 'not saved';
    };
};
$pin = static function ($imageID) {
    return static function () use ($imageID) {
        return BootPin::issueForImage($imageID, 1, 60);
    };
};
$list = static function (array $hostIDs) {
    return (new Group())->set('name', 'x')->set('hosts', $hostIDs);
};
$http = static function ($method, $uri, array $body = []) use ($database) {
    $r = wsafeRequest(
        __FILE__,
        $database,
        $method,
        $uri,
        [] === $body ? '' : (string)json_encode($body),
        ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER],
        false
    );
    return [(int)$r['status'], $r['body']];
};

// ---------------------------------------------- 1. each way to make a task

$unusable = [
    'no media' => 'DELETE FROM `winpeMedia`',
    'a flagged media that is not complete' => "UPDATE `winpeMedia` SET `wpmWimSHA256` = '', `wpmWimSize` = 0",
    'a complete media that is not flagged' => 'UPDATE `winpeMedia` SET `wpmWimImaging` = 0',
];
$places = [
    'a deploy of a host' => $host(4),
    'a deploy without snapins of a host' => $host(4, 17),
    'a deploy of an edition' => $host(2),
    'a deploy of a picked WIM image' => $host(1, 1, 1),
    'a deploy of a picked edition' => $host(1, 1, 2),
    'a capture of a host' => $host(3, 2),
    'a group with one WIM image' => $group(1),
    'a group with a picked edition' => $group(2, 2),
    'a capture of a list of one host' => $group($list([3]), 0, 2),
    'a list of hosts' => $group($list([2, 4])),
    'a task row' => $row(['typeID' => 1, 'hostID' => 4, 'imageID' => 1]),
    'a capture row' => $row(['typeID' => 2, 'hostID' => 3, 'imageID' => 4]),
    'a task row with a boot token' => $row(['typeID' => 1, 'imageID' => 1, 'tokenHash' => str_repeat('a', 64)]),
    'a boot PIN' => $pin(1),
    'a boot PIN for an edition' => $pin(2),
];
foreach ($places as $what => $call) {
    // Host 1 holds the queued deploy 9, which only a group replaces.
    $free = 0 === strpos($what, 'a deploy of a picked') ? 'DELETE FROM `tasks` WHERE `taskID` = 9' : 'DO 0';
    // A host gives its caller a plain exception. The API adds the 400, below.
    $refusal = (0 === strpos($what, 'a deploy') || 'a capture of a host' === $what ? '0 ' : '400 ') . WNM_TEXT;
    $seed($free);
    $before = wedTaskRows($pdo);
    $got = wedAsk($call);
    $t->check("$what: made when a media can be used, got " . json_encode($got), $before !== wedTaskRows($pdo));
    foreach ($unusable as $why => $sql) {
        $seed($free);
        $pdo->exec($sql);
        $before = wedTaskRows($pdo);
        $got = wedAsk($call);
        $t->check("$what, $why: refused with the text, got " . json_encode($got), $refusal === $got);
        $t->check("$what, $why: no row is written and no task is canceled", $before === wedTaskRows($pdo));
    }
}

// -------------------------------------------------------------- 2. the API

$requests = [
    ['/fog/host/2/task', ['taskTypeID' => 1, 'cancelSnapins' => true], 400],
    ['/fog/api/v1/host/4/task', ['taskTypeID' => 1], 400],
    ['/fog/api/v1/host/3/task', ['taskTypeID' => 2], 400],
    ['/fog/group/1/task', ['taskTypeID' => 1, 'conflicts' => 'replace'], 400],
    ['/fog/api/v1/group/2/task', ['taskTypeID' => 1, 'imageID' => 2, 'conflicts' => 'replace'], 400],
    ['/fog/api/v1/image/1/pin', [], 400],
    // v2 answers 422 for each refusal of a model (ADR 0050).
    ['/fog/api/v2/hosts/4/tasks', ['taskTypeId' => 1], 422],
];
foreach ($requests as list($uri, $body, $status)) {
    $seed($unusable['a complete media that is not flagged']);
    $before = wedTaskRows($pdo);
    list($code, $answer) = $http('POST', $uri, $body);
    $detail = json_decode($answer, true);
    $t->check("POST $uri: $status with the text, got $code " . substr($answer, 0, 300), $status === $code && in_array(WNM_TEXT, (array)$detail, true));
    $t->check("POST $uri: no row is written", $before === wedTaskRows($pdo));
}
// A user with no right to see the media gets the same text.
$seed($unusable['a complete media that is not flagged']);
wedCan('host.view', 'host.task', 'group.view', 'image.view', 'task.task', 'tasktype.1');
$t->check('this user may not see the media', !\FOG\Auth\Authorization::can('winpe.view'));
foreach (['a host' => $host(4), 'a boot PIN' => $pin(1)] as $what => $call) {
    $got = wedAsk($call);
    $t->check("$what, a user who may not see the media: the same text, got " . json_encode($got), is_string($got) && WNM_TEXT === substr($got, strpos($got, ' ') + 1));
}
wedCan('*');

// ------------------------- 3. and 4. no answer about the media, Partclone

$partclone = [
    'a host' => $host(1, 1),
    'a capture of a host' => $host(1, 2),
    'a deploy of a picked Partclone image' => $host(4, 1, 3),
    'a group' => $group(2),
    'a task row' => $row(['typeID' => 1, 'hostID' => 4, 'imageID' => 3]),
    'a boot PIN' => $pin(3),
];
$pdo->exec('RENAME TABLE `winpeMedia` TO `winpeMediaAway`');
try {
    // The seed writes a media row, so it gets an empty table for a moment.
    $away = static function ($more = 'DO 0') use ($pdo, $seed) {
        $pdo->exec('RENAME TABLE `winpeMediaAway` TO `winpeMedia`');
        $seed($more);
        $pdo->exec('RENAME TABLE `winpeMedia` TO `winpeMediaAway`');
    };
    foreach ($places as $what => $call) {
        $away(0 === strpos($what, 'a deploy of a picked') ? 'DELETE FROM `tasks` WHERE `taskID` = 9' : 'DO 0');
        $before = wedTaskRows($pdo);
        $got = wedAsk($call);
        $t->check("$what, the media cannot be read: an error, got " . json_encode($got), is_string($got));
        $t->check("$what, the media cannot be read: no row is written and no task is canceled", $before === wedTaskRows($pdo));
    }
    $away();
    list($code, $answer) = $http('POST', '/fog/api/v1/host/4/task', ['taskTypeID' => 1]);
    $t->check(
        "the API, the media cannot be read: 500 with no SQL text, got $code " . substr($answer, 0, 300),
        500 === $code && false === stripos($answer, 'winpeMedia') && false === strpos($answer, 'SQLSTATE')
    );
    foreach ($partclone as $what => $call) {
        $away('a group' === $what ? 'DO 0' : 'DELETE FROM `tasks` WHERE `taskID` = 9');
        $before = wedTaskRows($pdo);
        $got = wedAsk($call);
        $t->check("Partclone, $what: made, and the media is not read, got " . json_encode($got), $before !== wedTaskRows($pdo));
    }
} finally {
    $pdo->exec('RENAME TABLE `winpeMediaAway` TO `winpeMedia`');
}

// -------------------------------------------------------- 5. a stored task

$state = static function ($id) use ($pdo) {
    return (int)$pdo->query("SELECT `taskStateID` FROM `tasks` WHERE `taskID` = $id")->fetchColumn();
};
foreach (['a deploy' => $host(4), 'an edition' => $host(2), 'a capture' => $host(3, 2)] as $what => $call) {
    $seed();
    wedAsk($call);
    $id = (int)$pdo->query('SELECT MAX(`taskID`) FROM `tasks`')->fetchColumn();
    $pdo->exec($unusable['no media']);
    // typeID makes save() judge the task again.
    $got = wedAsk(static function () use ($id) {
        $Task = new Task($id);
        return $Task->set('typeID', $Task->get('typeID'))->set('name', 'renamed')->save() ? 'saved' : 'not saved';
    });
    $t->check("$what that exists is saved with no media, got " . json_encode($got), $id > 9 && 'saved' === $got);
    $got = wedAsk(static function () use ($id) {
        return (new Task($id))->cancel() ? 'canceled' : 'not canceled';
    });
    $t->check("$what that exists is canceled with no media, got " . json_encode($got), 'canceled' === $got && 5 === $state($id));
}

// ----------------------------------------------------------- 6. a schedule

$log = tempnam(sys_get_temp_dir(), 'wnm');
register_shutdown_function(static function () use ($log) {
    @unlink($log);
});
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 60);
$setting('SCHEDULERGLOBALENABLED', '1');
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
foreach ([
    'a host' => ['hostID' => 4, 'isGroupTask' => 0],
    'a host with an edition' => ['hostID' => 2, 'isGroupTask' => 0],
    'a group' => ['hostID' => 4, 'isGroupTask' => 1],
] as $what => $fields) {
    // A delayed schedule runs once, and is not active after its run.
    foreach (['C' => ['minute' => '*', 'hour' => '*', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*'], 'S' => ['scheduleTime' => time() - 5]] as $kind => $when) {
        $seed($unusable['no media']);
        $pdo->exec('DELETE FROM `tasks`');
        $got = wedAsk(static function () use ($fields, $kind, $when) {
            $Task = new ScheduledTask();
            foreach ($fields + $when + ['name' => 's', 'type' => $kind, 'taskTypeID' => 1, 'isActive' => 1] as $name => $value) {
                $Task->set($name, $value);
            }
            return $Task->save() ? 'saved' : 'not saved';
        });
        $id = (int)$pdo->query('SELECT MAX(`stID`) FROM `scheduledTasks`')->fetchColumn();
        $t->check("a schedule of $what ($kind) is saved with no media, got " . json_encode($got), 'saved' === $got);
        $text = $scheduler();
        $t->check("a schedule of $what ($kind): the log says why, got $text", false !== strpos($text, " * Skipping scheduled task $id: " . WNM_TEXT));
        $active = static function () use ($pdo, $id) {
            return (int)$pdo->query("SELECT `stActive` FROM `scheduledTasks` WHERE `stID` = $id")->fetchColumn();
        };
        $t->check("a schedule of $what ($kind): no task, and it stays active", '' === wedTasks($pdo) && 1 === $active()
            && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn());
        // The media comes later.
        winpeMediaInsert($pdo);
        $scheduler();
        $t->check("a schedule of $what ($kind): it runs when the media is there", (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn() > 0);
    }
}

// ------------------------------------------------- 7. Quick Registration

foreach ([
    'FOG_QUICKREG_AUTOPOP' => '1', 'FOG_QUICKREG_SYS_NAME' => 'PC-{SYSSERIAL}', 'FOG_QUICKREG_IMG_WHEN_REG' => '1',
    'FOG_QUICKREG_PROD_KEY_BIOS' => '0', 'FOG_QUICKREG_GROUP_ASSOC' => '', 'FOG_QUICKREG_IMG_ID' => '1', 'FOG_QUICKREG_OS_ID' => '1',
] as $key => $value) {
    $setting($key, $value);
}
\FOG\Base\FOGBase::clearSettingsCache();
$register = static function ($serial, $mac) {
    $reg = (new \ReflectionClass(\FOG\Boot\Registration::class))->newInstanceWithoutConstructor();
    foreach (['PriMAC' => $mac, 'MACs' => [], 'macsimple' => str_replace(':', '', $mac), 'description' => 'test'] as $name => $value) {
        $property = new \ReflectionProperty($reg, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($reg, $value);
    }
    $_POST = ['sysserial' => base64_encode($serial)];
    $method = new \ReflectionMethod($reg, '_quickRegAuto');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    ob_start();
    try {
        $method->invoke($reg);
    } catch (\Throwable $e) {
        echo 'THREW: ' . $e->getMessage();
    }
    return (string)ob_get_clean();
};
$registered = static function ($name) use ($pdo) {
    return (int)$pdo->query("SELECT `hostID` FROM `hosts` WHERE `hostName` = '$name' AND `hostImage` = 1")->fetchColumn();
};
$seed();
$got = $register('ONE', '02:00:00:00:93:01');
$t->check("quick registration with a media makes the task, got '$got' " . wedTasks($pdo), 'Done, with imaging' === $got && $registered('PC-ONE') > 0 && '' !== wedTasks($pdo));
$seed($unusable['no media']);
$got = $register('TWO', '02:00:00:00:93:02');
$t->check("quick registration with no media keeps the host and prints the refusal, got '$got'", WNM_TEXT === $got && $registered('PC-TWO') > 0 && '' === wedTasks($pdo));

$t->finish();
