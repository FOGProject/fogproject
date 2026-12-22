<?php
/**
 * A capture never replaces the files of a protected image.
 *
 * Host::createImagePackage() and Group::createImagePackage() refuse it, so
 * every way to start a capture has the check: REST (409), the host list
 * (through a Group) and a scheduled task. A scheduled capture whose image was
 * protected later is skipped with a log line, and the tasks after it still
 * run. A deploy of a protected image is not affected, and a capture that is
 * already queued keeps its task.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/protected-image-capture-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP protected image capture: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");

$seedTypes = [
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')",
    'INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'part', 'all')",
    "INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'os')",
    "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`) VALUES (1, 'Deploy', 'd', 'down', 'both')",
    "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`) VALUES (2, 'Capture', 'c', 'up', 'host')",
];
// Host 1 has image 1, host 2 has image 2. Group 1 holds host 1 only.
$seed = static function ($protected) use ($pdo, $seedTypes) {
    foreach ([
        'tasks', 'scheduledTasks', 'images', 'imageGroupAssoc', 'hosts', 'hostMAC', 'groups', 'groupMembers',
        'nfsGroups', 'nfsGroupMembers',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ($seedTypes as $sql) {
        $pdo->exec($sql);
    }
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
        . " `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (1, 'n1', 1, '1', '1', '127.0.0.1',"
        . " '/images', '/images', 'u', 'p', 10)"
    );
    foreach ([1, 2] as $id) {
        $flag = 1 === $id ? (int)$protected : 0;
        $pdo->exec(
            'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
            . " `imageEnabled`, `imageProtect`) VALUES ($id, 'img$id', 'img$id', 1, 1, 1, '1', $flag)"
        );
        $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES ($id, 'h$id', $id)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '00:11:22:33:44:0$id', '1')");
    }
    $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1')");
    $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)');
};
$tasks = static function () use ($pdo) {
    return implode(',', $pdo->query("SELECT CONCAT(`taskHostID`, ':', `taskTypeID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
};

// --- REST --------------------------------------------------------------------
foreach (['/fog/host/1/task', '/fog/group/1/task', '/fog/api/v1/host/1/task', '/fog/api/v1/group/1/task'] as $uri) {
    $seed(true);
    $r = wsafeRequest(__FILE__, $db, 'POST', $uri, json_encode(['taskTypeID' => 2]));
    $t->check(
        "POST $uri: a capture of a protected image is 409 and makes no task, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        409 === $r['status'] && false !== strpos($r['body'], 'Image is protected') && '' === $tasks()
    );
    $r = wsafeRequest(__FILE__, $db, 'POST', $uri, json_encode(['taskTypeID' => 1]));
    $t->check(
        "POST $uri: a deploy of a protected image makes its task, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        in_array($r['status'], [200, 201], true) && '1:1' === $tasks()
    );
    $seed(false);
    $r = wsafeRequest(__FILE__, $db, 'POST', $uri, json_encode(['taskTypeID' => 2]));
    $t->check(
        "POST $uri: a capture of an image that is not protected makes its task, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        in_array($r['status'], [200, 201], true) && '1:2' === $tasks()
    );
}
$pdo->exec('UPDATE `images` SET `imageProtect` = 1');
$t->check('a capture that is queued when the flag is set keeps its task', '1:2' === $tasks());

// --- the model, and the scheduler --------------------------------------------
FogTestHarness::boot('protected-image-capture-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$bound->exec("SET SESSION sql_mode = ''");
efdBind($bound, $db);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
});
$capture = Route::getItem('tasktype', 2);
foreach (['host' => new Host(1), 'host list' => (new Group())->set('name', 'x')->set('hosts', [1])] as $label => $item) {
    $seed(true);
    $text = '';
    try {
        $item->createImagePackage($capture, 'Task');
    } catch (\Exception $e) {
        $text = $e->getMessage();
    }
    $t->check("$label: a capture of a protected image is refused, got '$text'", 'Image is protected' === $text && '' === $tasks());
}

$log = tempnam(sys_get_temp_dir(), 'pic');
FogTestHarness::setStatic('FOGService', 'log', $log);
FogTestHarness::setStatic('FOGService', 'zzz', 60);
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('SCHEDULERGLOBALENABLED', '1')");
$run = static function () use ($log) {
    file_put_contents($log, '');
    \FOG\Base\FOGBase::clearSettingsCache();
    $class = new \ReflectionClass(\FOG\Service\TaskScheduler::class);
    $method = $class->getMethod('_commonOutput');
    $method->setAccessible(true);
    $method->invoke($class->newInstanceWithoutConstructor());
    return (string)file_get_contents($log);
};
$seed(true);
$pdo->exec(
    'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stMinute`, `stHour`, `stDOM`, `stMonth`, `stDOW`,'
    . " `stIsGroup`, `stGroupHostID`, `stActive`) VALUES (1, 'cap', 'C', 2, '*', '*', '*', '*', '*', '0', 1, '1'),"
    . " (2, 'dep', 'C', 1, '*', '*', '*', '*', '*', '0', 2, '1')"
);
$text = $run();
$t->check(
    'the scheduler logs why it skips the capture',
    false !== strpos($text, 'Skipping scheduled task 1: Image is protected')
);
$t->check('the scheduler goes on: the next task is made, got ' . $tasks(), '2:1' === $tasks());
unlink($log);

$t->finish();
