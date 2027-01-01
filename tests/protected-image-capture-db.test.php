<?php
/**
 * A capture never replaces the files of a protected image.
 *
 * Host::createImagePackage() and Group::createImagePackage() refuse it, so
 * every way to start a capture has the check: REST (400), the host list
 * (through a Group) and a scheduled task. A REST edit cannot turn a task into
 * such a capture or make a finished one active again, and a REST create or
 * edit cannot schedule one for a host. A scheduled capture whose image was
 * protected later is skipped with a log line, and the tasks after it still
 * run. A deploy of a protected image is not affected, and a capture that is
 * already queued keeps its task.
 *
 * The same check refuses a capture of an image whose folder holds the folder
 * of another image (#3531), where a capture of it can land, and of one whose
 * folder has the files of an image in Recently Deleted (#3781). It refuses one
 * whose folder is the image store of another storage node record of the same
 * machine too, and one where FOG cannot tell whether it is (#3890).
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
require_once __DIR__ . '/lib/bin-read-hook.php';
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
        'nfsGroups', 'nfsGroupMembers', 'deletedObjects',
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
        "POST $uri: a capture of a protected image is 400 and makes no task, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        400 === $r['status'] && false !== strpos($r['body'], 'Image is protected') && '' === $tasks()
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

// --- REST: the folder of image 2 is in the folder of image 1 (#3531) ----------
$nested = 'The folder of image img1 contains the folder of image img2, so a capture of img1 would remove the files of img2.';
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach (['host', 'group'] as $kind) {
        $seed(false);
        $pdo->exec("UPDATE `images` SET `imagePath` = '/IMG1//inner/' WHERE `imageID` = 2");
        $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 2]));
        $t->check(
            "POST $base/$kind/1/task: a capture around another image is 400 and makes no task, got " . $r['status'] . ' ' . substr($r['body'], 0, 300),
            400 === $r['status'] && false !== strpos($r['body'], $nested) && '' === $tasks()
        );
        $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 1]));
        $t->check("POST $base/$kind/1/task: a deploy of it makes its task, got " . $r['status'], '1:1' === $tasks());
        $pdo->exec('DELETE FROM `tasks`');
        // Image 2 on a group with no node at the place of image 1.
        $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'far')");
        $pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = 2');
        $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 2]));
        $t->check(
            "POST $base/$kind/1/task: an image inside that is in another place stops no task, got " . $r['status'] . ' ' . substr($r['body'], 0, 300),
            '1:2' === $tasks()
        );
        foreach ([
            '127.0.0.1' => 'The folder of image img1 is, holds or is part of the image store of storage node n2, ',
            'node.invalid' => 'FOG cannot tell whether 127.0.0.1 and node.invalid (storage node n2) are one machine'
        ] as $address => $why) {
            $seed(false);
            $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'second')");
            $pdo->exec(
                'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`)'
                . " VALUES (2, 'n2', 2, '$address', '/images/img1', '/images/img1')"
            );
            $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 2]));
            $t->check(
                "POST $base/$kind/1/task: a capture over the image store of $address is 400 and makes no task, got "
                . $r['status'] . ' ' . substr($r['body'], 0, 300),
                400 === $r['status'] && false !== strpos($r['body'], $why) && '' === $tasks()
            );
        }
    }
    $seed(false);
    $pdo->exec("UPDATE `images` SET `imagePath` = 'img1/inner' WHERE `imageID` = 2");
    $r = wsafeRequest(__FILE__, $db, 'POST', "$base/host/2/task", json_encode(['taskTypeID' => 2]));
    $t->check("POST $base/host/2/task: the inner image can be captured, got " . $r['status'], '2:2' === $tasks());
}

// --- REST: an image in Recently Deleted has its files there (#3781) ------------
// binImage() puts it in storage group 1, where image 1 is.
$gone = 'The image \"Old\" in Recently Deleted still has its files in the folder img1.'
    . ' Delete it there for good, or change the path of this image. Nothing was moved or deleted.';
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach (['host', 'group'] as $kind) {
        $capture = static function () use ($db, $base, $kind) {
            return wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 2]));
        };
        foreach (['img1' => true, 'img1/' => true, '/IMG1' => true, 'img1/inner' => true, 'img10' => false] as $path => $refused) {
            $seed(false);
            binImage($pdo, 50, 'Old', $path);
            $r = $capture();
            $t->check(
                "POST $base/$kind/1/task, $path in Recently Deleted: got " . $r['status'] . ' ' . substr($r['body'], 0, 300),
                $refused
                    ? 400 === $r['status'] && false !== strpos($r['body'], $gone) && '' === $tasks()
                    : '1:2' === $tasks()
            );
        }
        $seed(false);
        $pdo->exec("UPDATE `images` SET `imagePath` = 'img1/inner' WHERE `imageID` = 1");
        binImage($pdo, 50, 'Old', 'img1');
        $r = $capture();
        $t->check("POST $base/$kind/1/task: one around the folder stops no task, got " . $r['status'], '1:2' === $tasks());
        $seed(false);
        binImage($pdo, 50, 'Old', 'img1');
        $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 1]));
        $t->check("POST $base/$kind/1/task: a deploy makes its task, got " . $r['status'], '1:1' === $tasks());
        // Another storage group, on another node.
        $pdo->exec('DELETE FROM `tasks`');
        $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'far')");
        $pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = REPLACE(`doSnapshot`, 'GroupID\":1', 'GroupID\":2')");
        $r = $capture();
        $t->check("POST $base/$kind/1/task: one in another place stops no task, got " . $r['status'], '1:2' === $tasks());
        // Its saved copy cannot be read. Only its own folder is refused, and
        // none when no column has the folder.
        $pdo->exec("UPDATE `deletedObjects` SET `doSnapshot` = '{'");
        foreach ([
            'its own folder' => ["'img1'", "'[1]'", true],
            'its own folder, as an image row can have it' => ["'/IMG1//'", "'[1]'", true],
            'another folder' => ["'img10'", "'[1]'", false],
            'another place' => ["'img1'", "'[2]'", false],
            'no storage group, so the lowest one' => ["'img1'", "'[]'", true],
            'a folder that nobody knows' => ['NULL', 'NULL', false],
        ] as $what => list($folder, $groups, $refused)) {
            $pdo->exec('DELETE FROM `tasks`');
            $pdo->exec("UPDATE `deletedObjects` SET `doFilePath` = $folder, `doFileGroups` = $groups");
            $r = $capture();
            $t->check(
                "POST $base/$kind/1/task: a damaged entry, $what, got " . $r['status'] . ' ' . substr($r['body'], 0, 300),
                $refused
                    ? 400 === $r['status'] && false !== strpos($r['body'], $gone) && '' === $tasks()
                    : '1:2' === $tasks()
            );
        }
        $pdo->exec('DELETE FROM `tasks`');
        // Deleted for good: its files do not count.
        $pdo->exec('DELETE FROM `deletedObjects`');
        $r = $capture();
        $t->check("POST $base/$kind/1/task: an entry that is gone stops no task, got " . $r['status'], '1:2' === $tasks());
    }
}

// --- REST edits of a task ------------------------------------------------------
// Task 1: host 1, a deploy of the protected image 1. Task 2: host 2, a capture
// of image 2, which is not protected.
$seedTasks = static function () use ($pdo, $seed) {
    $seed(true);
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES (1, 'dep', 1, 1, 1, 1, 1, 1), (2, 'cap', 2, 1, 2, 2, 1, 1)"
    );
};
$rows = static function () use ($pdo) {
    return implode(',', $pdo->query("SELECT CONCAT(`taskName`, ':', `taskTypeID`, ':', `taskImageID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
};
$start = 'dep:1:1,cap:2:2';
foreach (['/fog', '/fog/api/v1'] as $base) {
    $edit = static function ($path, array $body, $expect, $after, $label) use ($t, $db, $base, $rows) {
        $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/$path", json_encode($body));
        $refused = 400 !== $expect || false !== strpos($r['body'], 'Image is protected');
        $t->check(
            "PUT $base/task/$path: $label, got " . $r['status'] . ' ' . $rows() . ' ' . substr($r['body'], 0, 200),
            $expect === $r['status'] && $refused && $after === $rows()
        );
    };
    $seedTasks();
    foreach ([2, 16] as $type) {
        $pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`) VALUES ($type, 't$type', 'c', 'up', 'host')");
        $edit('1', ['name' => 'x', 'typeID' => $type], 400, $start, "a deploy cannot become type $type of a protected image");
    }
    $edit('2', ['imageID' => 1], 400, $start, 'a capture cannot take a protected image');
    $edit('join', ['ids' => [2, 1], 'typeID' => 2], 400, $start, 'the bulk edit refuses the type');
    $edit('join', ['ids' => [1, 2], 'name' => 'x', 'imageID' => 1], 400, $start, 'the bulk edit refuses the image and writes no row');
    $edit('1', ['imageID' => 2, 'typeID' => 2], 200, 'dep:2:2,cap:2:2', 'a deploy may become a capture of another image');
    $seedTasks();
    $edit('1', ['name' => 'new'], 200, 'new:1:1,cap:2:2', 'a deploy of a protected image stays editable');
    $pdo->exec('UPDATE `images` SET `imageProtect` = 1');
    $edit('2', ['name' => 'c2', 'typeID' => 2, 'imageID' => 2], 200, 'new:1:1,c2:2:2', 'a capture from before the flag stays editable');
    $edit('join', ['ids' => [2], 'name' => 'c3'], 202, 'new:1:1,c3:2:2', 'also by the bulk edit');

    // The state of a capture of a protected image: 4 is complete, 5 canceled.
    // $refused is the status of a refusal, or 0: 400 for the image, 409 for
    // any task that has ended (#3448).
    $state = static function ($from, $to, $refused, $type = 2) use ($t, $db, $base, $seedTasks, $pdo) {
        foreach (['2', 'join'] as $path) {
            $seedTasks();
            $pdo->exec('UPDATE `images` SET `imageProtect` = 1');
            $pdo->exec("UPDATE `tasks` SET `taskStateID` = $from, `taskTypeID` = $type WHERE `taskID` = 2");
            $body = ['stateID' => $to] + ('join' === $path ? ['ids' => [1, 2], 'name' => 'x'] : ['name' => 'x']);
            $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/$path", json_encode($body));
            $now = implode(',', $pdo->query("SELECT CONCAT(`taskName`, ':', `taskStateID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN));
            $want = $refused ? "dep:1,cap:$from" : ('join' === $path ? "x:$to,x:$to" : "dep:1,x:$to");
            $status = $refused ?: ('join' === $path ? 202 : 200);
            $t->check(
                "PUT $base/task/$path: type $type from state $from to $to is " . ($refused ? 'refused' : 'free') . ', got ' . $r['status'] . " $now",
                $status === $r['status'] && $want === $now && (400 !== $refused || false !== strpos($r['body'], 'Image is protected'))
            );
        }
    };
    foreach ([[4, 1], [4, 2], [4, 3], [5, 1], [5, 2], [5, 3]] as $move) {
        $state($move[0], $move[1], 400);
    }
    foreach ([[1, 2], [2, 3], [3, 1], [1, 5], [3, 4]] as $move) {
        $state($move[0], $move[1], 0);
    }
    foreach ([[4, 5], [5, 4]] as $move) {
        $state($move[0], $move[1], 409);
    }
    $state(5, 1, 409, 1);
}

// --- REST writes of a scheduled task --------------------------------------------
$schedules = static function () use ($pdo) {
    return implode(',', $pdo->query("SELECT CONCAT(`stName`, ':', `stTaskTypeID`, ':', `stGroupHostID`) FROM `scheduledTasks` ORDER BY `stID`")->fetchAll(\PDO::FETCH_COLUMN));
};
$body = ['name' => 's', 'type' => 'C', 'minute' => '0', 'hour' => '1', 'dayOfMonth' => '*', 'month' => '*', 'dayOfWeek' => '*', 'isGroupTask' => 0];
foreach (['/fog', '/fog/api/v1'] as $base) {
    $write = static function ($verb, $path, array $body, array $expect, $after, $label) use ($t, $db, $base, $schedules) {
        $r = wsafeRequest(__FILE__, $db, $verb, "$base/scheduledtask$path", json_encode($body));
        $t->check(
            "$verb $base/scheduledtask$path: $label, got " . $r['status'] . ' ' . $schedules() . ' ' . substr($r['body'], 0, 200),
            in_array($r['status'], $expect, true) && $after === $schedules()
            && ([400] !== $expect || false !== strpos($r['body'], 'Image is protected'))
        );
    };
    $seed(true);
    $write('POST', '', $body + ['taskTypeID' => 2, 'hostID' => 1], [400], '', 'a capture of a protected image is refused');
    $write('POST', '', $body + ['taskTypeID' => 1, 'hostID' => 1], [200, 201], 's:1:1', 'a deploy is saved');
    $id = (int)$pdo->query('SELECT MAX(`stID`) FROM `scheduledTasks`')->fetchColumn();
    $write('PUT', "/$id", ['taskTypeID' => 2], [400], 's:1:1', 'it cannot become a capture');
    $write('PUT', '/join', ['ids' => [$id], 'taskTypeID' => 2], [400], 's:1:1', 'nor by the bulk edit');
    $write('PUT', "/$id", ['taskTypeID' => 2, 'hostID' => 2], [200], 's:2:2', 'a capture of another host is saved');
    $write('PUT', "/$id", ['hostID' => 1], [400], 's:2:2', 'a capture cannot move to the host');
    $pdo->exec('UPDATE `images` SET `imageProtect` = 1');
    $write('PUT', "/$id", ['name' => 'n'], [200], 'n:2:2', 'a capture from before the flag stays editable');
}

// --- no such host or image: the older checks answer, never a 500 ---------------
foreach (['/fog' => 400, '/fog/api/v1' => 422] as $base => $missing) {
    $seed(true);
    $r = wsafeRequest(__FILE__, $db, 'POST', "$base/scheduledtask", json_encode($body + ['taskTypeID' => 2]));
    $t->check(
        "POST $base/scheduledtask: a capture with no hostID is $missing, got " . $r['status'] . ' ' . substr($r['body'], 0, 200),
        $missing === $r['status'] && false !== strpos($r['body'], 'hostID') && '' === $schedules()
    );
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (3, 'h3', NULL)");
    $pdo->exec("INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`) VALUES (9, 's', 'C', 1, '0', 1)");
    $seedTask = "REPLACE INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (1, 'd', 1, 1, 1, 1)";
    $pdo->exec($seedTask);
    foreach ([
        ['POST', 'scheduledtask', $body + ['hostID' => 99999]],
        ['POST', 'scheduledtask', $body + ['hostID' => 3]],
        ['PUT', 'scheduledtask/9', ['hostID' => 99999]],
        ['PUT', 'scheduledtask/join', ['ids' => [9], 'hostID' => 99999]],
        ['PUT', 'scheduledtask/9', ['hostID' => 3]],
        ['PUT', 'scheduledtask/join', ['ids' => [9], 'hostID' => 3]],
        ['PUT', 'task/1', ['imageID' => 99999]],
        ['PUT', 'task/join', ['ids' => [1], 'imageID' => 99999]],
        ['PUT', 'task/1', ['hostID' => 99999, 'imageID' => 2]],
        ['PUT', 'task/1', ['imageID' => 0]],
    ] as $case) {
        // The deploy (1) shows what the write answers without this check.
        $status = [];
        foreach ([1, 2] as $type) {
            $pdo->exec("UPDATE `scheduledTasks` SET `stTaskTypeID` = 1, `stGroupHostID` = 1 WHERE `stID` = 9");
            $pdo->exec($seedTask);
            $field = 0 === strpos($case[1], 'task') ? 'typeID' : 'taskTypeID';
            $r = wsafeRequest(__FILE__, $db, $case[0], "$base/$case[1]", json_encode($case[2] + [$field => $type]));
            $status[] = $r['status'];
        }
        $t->check(
            "$case[0] $base/$case[1] " . json_encode($case[2]) . ': a capture answers as a deploy does, got ' . implode(', ', $status) . ' ' . substr($r['body'], 0, 160),
            $status[0] === $status[1] && $status[0] < 500
        );
    }
}

// --- the route: only a refusal of the image of a group is a 400 -----------------
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/RouteTasking.php');
$source = (string)substr($source, (int)strpos($source, 'public static function task('));
$source = (string)substr($source, (int)strpos($source, '} catch (ImageProtected $e) {'));
$generic = (int)strpos($source, '} catch (\Exception $e) {');
$source = (string)substr($source, $generic, (int)strpos($source, 'The ids of the tasks a task create made') - $generic);
// The refusals of an archived generation are the exception, and those of the
// engine, the deploy policy and an edition (#3571), which have a type.
$source = (string)preg_replace('/if \(null !== \$generation\s+&& .*?\n            \}\n/s', '', $source, 1);
$typed = <<<'PHP'
            if ($e instanceof DeployRefused
                || ($e instanceof \InvalidArgumentException
                && HTTPResponseCodes::HTTP_BAD_REQUEST === $e->getCode())
            ) {
                throw self::_groupImageRefusal($e);
            }

PHP;
$t->check('a refusal of the engine, the deploy policy or an edition has a type', 1 === substr_count($source, $typed));
$source = str_replace($typed, '', $source);
$t->check(
    'any other exception of a group task stays a 500, also one with code 400',
    false !== strpos($source, 'HTTP_INTERNAL_SERVER_ERROR') && false === strpos($source, 'HTTP_BAD_REQUEST')
        && false === strpos($source, '_groupImageRefusal')
);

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

// The name of an image that the user may not see is left out (#3781): one with
// no right to view images, and one whom a plugin keeps from this image.
$seed(false);
binImage($bound, 50, 'Old', 'img1');
$hidden = 'An image in Recently Deleted still has its files in the folder img1. Delete it there for good, or change the path of this image.'
    . ' If you do not see it there, ask an administrator. Nothing was moved or deleted.';
$deny = 0;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$deny) {
        if ('image' === $arguments['node'] && $deny === (int)$arguments['id']) {
            $arguments['allowed'] = false;
        }
    }
);
foreach ([
    'every right' => [['*'], 0, str_replace('\"', '"', $gone)],
    'the right to view images' => [['host.*', 'image.view'], 0, str_replace('\"', '"', $gone)],
    'no right to view images' => [['host.*'], 0, $hidden],
    'an image out of scope' => [['host.*', 'image.view'], 50, $hidden],
] as $who => list($rights, $deny, $want)) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $rights]);
    $text = '';
    try {
        (new \FOG\Items\Image(1))->assertCapturable();
    } catch (\Exception $e) {
        $text = $e->getMessage();
    }
    $t->check("the refusal for a user with $who: '$text'", $want === $text);
}
$deny = 0;

// The same for what another storage node record needs (#3890). The FOG error
// log has the name of a storage node that the text leaves out.
$denyNode = 0;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$denyNode) {
        if ('storagenode' === $arguments['node'] && $denyNode === (int)$arguments['id']) {
            $arguments['allowed'] = false;
        }
    }
);
$faultDir = FOG_LOG_DIR . '/' . \FOG\Base\FOGBase::FAULT_LOG_SUBDIR;
@mkdir($faultDir, 0700, true);
$faults = static function () use ($faultDir) {
    return implode('', array_map('file_get_contents', glob($faultDir . '/*.log')));
};
$own = ' Change the image path of img1 to a folder of its own. Nothing was moved or deleted.';
$store = [
    'The folder of image img1 is, holds or is part of the image store of storage node n2, so a capture of img1 would remove files that this store needs.' . $own,
    'The folder of image img1 is, holds or is part of the image store of another storage node record, so a capture of img1 would remove files that this store needs. The FOG error log names that storage node.' . $own
];
$live = [
    'The folder of image img1 is, or contains, the folder of image img2 in the image store of another storage node record of the same machine, so a capture of img1 would remove the files of img2.' . $own,
    'The folder of image img1 is, or contains, the folder of another image in the image store of another storage node record of the same machine, so a capture of img1 would remove the files of that image.' . $own
];
$unsure = [
    'FOG cannot tell whether 127.0.0.1 and node.invalid (storage node n2) are one machine: one of them does not resolve, or one has only IPv4 and the other only IPv6. Correct the address, add the missing address to the storage node, or delete the storage node if it is gone. Nothing was moved or deleted.',
    'FOG cannot tell whether another storage node is the same machine as the one that gets this capture, and still needs the folder of this image. The FOG error log names that storage node. Correct its address first, or ask an administrator. Nothing was moved or deleted.'
];
$nodes = ['host.*', 'storagenode.view'];
foreach ([
    'a store, every right' => ['127.0.0.1', 'img1', ['*'], 0, 0, $store[0]],
    'a store, the right to view storage nodes' => ['127.0.0.1', 'img1', $nodes, 0, 0, $store[0]],
    'a store, no right to view storage nodes' => ['127.0.0.1', 'img1', ['host.*', 'image.view'], 0, 0, $store[1]],
    'a store, a storage node out of scope' => ['127.0.0.1', 'img1', $nodes, 0, 2, $store[1]],
    'an image, every right' => ['127.0.0.1', 'img1/win', ['*'], 0, 0, $live[0]],
    'an image, the right to view images' => ['127.0.0.1', 'img1/win', ['host.*', 'image.view'], 0, 0, $live[0]],
    'an image, no right to view images' => ['127.0.0.1', 'img1/win', $nodes, 0, 0, $live[1]],
    'an image out of scope' => ['127.0.0.1', 'img1/win', ['host.*', 'image.view'], 2, 0, $live[1]],
    'an unknown name, the right to view storage nodes' => ['node.invalid', 'img1', $nodes, 0, 0, $unsure[0]],
    'an unknown name, no right to view storage nodes' => ['node.invalid', 'img1', ['host.*', 'image.view'], 0, 0, $unsure[1]],
    'an unknown name, that storage node out of scope' => ['node.invalid', 'img1', $nodes, 0, 2, $unsure[1]],
    'an unknown name, the storage node of the capture out of scope' => ['node.invalid', 'img1', $nodes, 0, 1, $unsure[1]]
] as $who => list($address, $path, $rights, $deny, $denyNode, $want)) {
    $seed(false);
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'second')");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`)'
        . " VALUES (2, 'n2', 2, '$address', '/images/img1', '/images/img1')"
    );
    $pdo->exec("UPDATE `images` SET `imagePath` = '$path' WHERE `imageID` = 1");
    $pdo->exec("UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 2");
    $pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = 2');
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $rights]);
    $was = strlen($faults());
    $text = '';
    try {
        (new \FOG\Items\Image(1))->assertCapturable();
    } catch (\Exception $e) {
        $text = $e->getMessage();
    }
    $said = (string)substr($faults(), $was);
    $t->check("the refusal for another record, $who: '$text'", $want === $text);
    $t->check(
        "the refusal for another record, $who: the log has the name that the text leaves out: '$said'",
        in_array($want, [$store[1], $unsure[1]], true) === (false !== strpos($said, 'storage node n2'))
    );
}
$deny = $denyNode = 0;
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$log =tempnam(sys_get_temp_dir(), 'pic');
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

// --- who reads the name of the other image ------------------------------------
// Image 2 is in the folder of image 1: in the same store, or in a second store
// record around part of it (#3890). The refusal is the same for everyone.
require_once __DIR__ . '/lib/refusal-readers.php';
refusalReaders();
$same = static function () use ($pdo, $seed) {
    $seed(false);
    $pdo->exec("UPDATE `images` SET `imagePath` = 'img1/inner' WHERE `imageID` = 2");
};
$other = static function () use ($pdo, $seed) {
    $seed(false);
    $pdo->exec("UPDATE `images` SET `imagePath` = 'branch/win' WHERE `imageID` = 1");
    $pdo->exec("UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 2");
    $pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (2, 'second')");
    $pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = 2');
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`)'
        . " VALUES (2, 'n2', 2, '127.0.0.1', '/images/branch', '/images/branch')"
    );
};
$why = static function () {
    try {
        (new \FOG\Items\Image(1))->assertCapturable();
    } catch (\FOG\Exception\ImageProtected $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
    return '';
};
$cases = [
    'the same store' => [
        $same,
        '400 The folder of image img1 contains the folder of image img2, so a capture of img1 would remove the files of img2. '
        . 'Change the image path of img1 to a folder of its own.',
        '400 The folder of image img1 contains the folder of another image, so a capture of img1 would remove the files of that image. '
        . 'Change the image path of img1 to a folder of its own.',
        '400 The folder of the image contains the folder of another image, so a capture would remove the files of that image. '
        . 'Change the image path to a folder of its own.'
    ],
    'another store record' => [
        $other,
        '400 The folder of image img1 is, or contains, the folder of image img2 in the image store of another storage node record '
        . 'of the same machine, so a capture of img1 would remove the files of img2. Change the image path of img1 to a folder of its own. Nothing was moved or deleted.',
        '400 The folder of image img1 is, or contains, the folder of another image in the image store of another storage node record '
        . 'of the same machine, so a capture of img1 would remove the files of that image. Change the image path of img1 to a folder of its own. Nothing was moved or deleted.',
        '400 The folder of the image is, or contains, the folder of another image in the image store of another storage node record '
        . 'of the same machine, so a capture would remove the files of that image. Change the image path to a folder of its own. Nothing was moved or deleted.'
    ]
];
foreach ($cases as $where => list($arrange, $full, $unnamed, $nameless)) {
    $arrange();
    foreach ([
        'an administrator' => [1, [], $full],
        'a user without image.view' => [2, [], $unnamed],
        'a site-limited user, both images in its site' => [3, [1, 2], $full],
        'a site-limited user, the other image outside it' => [3, [1], $unnamed],
        // #4673: the image that the host captures is hidden.
        'a site-limited user, the captured image outside it' => [3, [2], $nameless],
        'a site-limited user, no image in its site' => [3, [], $nameless]
    ] as $who => list($user, RefusalScope::$images, $expected)) {
        refusalSignIn($user);
        refusalLog();
        $got = $why();
        $logged = refusalLog();
        $t->check("$where, $who ($got)", $expected === $got);
        $t->check(
            "$where, $who: the log has the full text only when the answer does not ($logged)",
            ($full === $expected) === (false === strpos($logged, substr($full, 4)))
        );
    }
}
// A client at checkout has no user, and its text keeps the name. Last: the
// constant stays.
define('FOG_MACHINE_REQUEST', true);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(0));
foreach ($cases as $where => list($arrange, $full)) {
    $arrange();
    $got = $why();
    $t->check("$where, a client ($got)", $full === $got);
}

$t->finish();
