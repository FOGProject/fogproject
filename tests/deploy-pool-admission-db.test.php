<?php
/**
 * No deploy starts when no storage node can serve its image, because each copy
 * is in a storage pool that is turned off or is not mounted (#4172).
 *
 *  1. The question, StoragePaths::assertDeployable(): which copies count, what
 *     is known, and what the user reads. It opens no SSH session.
 *  2. Every way to make a deploy: a host, a group, a schedule that comes due, a
 *     multicast session, its retry. A refusal writes and cancels nothing.
 *  3. The same over REST, unversioned, v1 and v2.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/deploy-pool-admission-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Exception\DeployRefused;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Router\MetricsCache;
use FOG\Router\Route;
use FOG\Util\StoragePaths;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP deploy pool admission: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/findmnt-stub.php';

/** An SSH session that must not be opened. */
class DpaSsh
{
    /** @var int */
    public static $calls = 0;

    public function __call($name, $arguments)
    {
        self::$calls++;
        return false;
    }
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
$work = (string)tempnam(sys_get_temp_dir(), 'fog-dpa-');
unlink($work);
mkdir($work . '/bin', 0700, true) || exit(1);
mkdir($work . '/pool');
$pid = getmypid();
register_shutdown_function(static function () use ($work, $pid): void {
    if (getmypid() === $pid) {
        exec('rm -rf ' . escapeshellarg($work));
    }
});
findmntStub($work . '/bin');
// It also writes down that it was asked, and reads its answer from a file.
file_put_contents($work . '/bin/findmnt', "#!/bin/sh\necho x >>'$work/asked'\ncat '$work/uuid'\n");
file_put_contents($work . '/bin/ssh', "#!/bin/sh\necho x >>'$work/ssh'\nexit 255\n");
chmod($work . '/bin/ssh', 0755);
file_put_contents($work . '/uuid', "abcd-1234\n");

// Group 1 has the nodes 1 (its master) and 2, group 2 has the node 3. No node
// is this machine. Image 1 is on the pool 10 of node 1 and on the pool 20 of
// node 2. Image 2 is in no pool.
$seed = static function () use ($pdo, $work): void {
    foreach ([
        'tasks', 'multicastSessions', 'multicastSessionsAssoc', 'imageOnNode', 'storageNodePaths', 'images', 'imageGroupAssoc', 'hosts',
        'hostMAC', 'groups', 'groupMembers', 'nfsGroupMembers', 'nfsGroups', 'snapinJobs', 'scheduledTasks'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')",
        'INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
        . " VALUES (1, 'part', 'all')",
        "INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'os')",
        "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`)"
        . " VALUES (1, 'Deploy', 'd', 'down', 'both', 'type=down'), (2, 'Capture', 'c', 'up', 'host', 'type=up'),"
        . " (8, 'Multi-Cast', 'm', 'down', 'both', 'type=down mc=yes')",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')",
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
        . ' `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES'
        . " (1, 'n1', 1, '1', '1', '192.0.2.51', '/images', '/images', 'u', 'p', 10),"
        . " (2, 'n2', 1, '0', '1', '192.0.2.52', '/images', '/images', 'u', 'p', 10),"
        . " (3, 'n3', 2, '1', '1', '192.0.2.53', '/images', '/images', 'u', 'p', 10)",
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`)'
        . " VALUES (10, 1, '/pool', '/pool', 'abcd-1234'), (20, 2, '/pool2', '/pool2', 'abcd-1234')",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (3, 1)'
    ] as $sql) {
        $pdo->exec($sql);
    }
    foreach ([1 => 1, 2 => 2, 3 => 1] as $id => $image) {
        $id < 3 && $pdo->exec(
            'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
            . " `imageEnabled`, `imageArchiveKeep`) VALUES ($id, 'img$id', 'img$id', 1, 1, 1, '1', 0)"
        );
        $id < 3 && $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES ($id, 'h$id', $image)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '00:11:22:33:44:0$id', '1')");
    }
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 1, 10), (1, 2, 20)');
    foreach (glob(FOG_CACHE_DIR . '/*pool-facts-*') ?: [] as $file) {
        unlink($file);
    }
    @unlink($work . '/asked');
};

FogTestHarness::boot('deploy-pool-admission-db');
$bound = efdConnect($db);
$bound->exec("SET SESSION sql_mode = ''");
efdBind($bound, $db);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new DpaSsh());
// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
});
/** What a call throws: [class, code, text], or null. */
$thrown = static function (callable $run): ?array {
    try {
        $run();
    } catch (\Throwable $e) {
        return [get_class($e), (int)$e->getCode(), $e->getMessage()];
    }
    return null;
};
$ask = static function (int $image = 1, int ...$groups) use ($thrown): ?array {
    return $thrown(static function () use ($image, $groups): void {
        StoragePaths::assertDeployable(new Image($image), ...$groups);
    });
};
$off = static function (string $ids = '10, 20') use ($pdo): void {
    $pdo->exec("UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` IN ($ids)");
};
/** Records what the last check of a node found: the UUID of its pool folder, '' for no folder. */
$record = static function (int $node, string $path, string $uuid, int $age = 0): void {
    MetricsCache::remember("pool-facts-$node", 0, 1, static function () use ($path, $uuid, $age): array {
        return ['at' => time() - $age, 'why' => null, 'home' => '/home/u', 'root' => null, 'facts' => [$path => [
            'realpath' => '' === $uuid ? '' : $path, 'uuid' => $uuid, 'target' => '', 'total' => 1, 'used' => 1, 'free' => 1,
            'owned' => true, 'writable' => true, 'dev' => true, 'marks' => true, 'etab' => null, 'showmount' => [], 'poolexports' => []
        ]]];
    });
};
$refused = static function (string $text): array {
    return [DeployRefused::class, 400, $text];
};
$offText = 'The image img1 cannot be deployed. Its storage pool /pool on the storage node n1 is turned off, and no other storage node can serve it.';
$recordedText = 'The image img1 cannot be deployed. The disk of its storage pool /pool on the storage node n1 was not mounted at the last check, '
    . 'and no other storage node can serve it. After you mount the disk, open the Storage Pools tab of the storage node, so that FOG checks it again.';
$goneText = 'The image img1 cannot be deployed. The disk of its storage pool ' . $work . '/pool on the storage node n1 is not mounted, and no other storage node can serve it.';

// ------------------------------------------------------- 1. The question

$cases = [
    'nothing is known about the pools' => [null, static function () {
    }],
    'both pools are off' => [$offText, static function () use ($off) {
        $off();
    }],
    'one pool is on' => [null, static function () use ($off) {
        $off('10');
    }],
    'the node with the other copy is off' => [$offText, static function () use ($off, $pdo) {
        $off('10');
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
    }],
    'the node with the other copy has no client slots' => [$offText, static function () use ($off, $pdo) {
        $off('10');
        $pdo->exec('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0 WHERE `ngmID` = 2');
    }],
    'no node of the group is on, so each one counts' => [null, static function () use ($off, $pdo) {
        $off('10');
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0'");
    }],
    'a node of the group has no record of the image' => [null, static function () use ($off, $pdo) {
        $off();
        $pdo->exec('DELETE FROM `imageOnNode` WHERE `ionNodeID` = 2');
    }],
    'a node of another group of the image can serve it' => [null, static function () use ($off, $pdo) {
        $off();
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 2)');
    }],
    'an image with no group is on the lowest group' => [$offText, static function () use ($off, $pdo) {
        $off();
        $pdo->exec('DELETE FROM `imageGroupAssoc`');
    }],
    'both pools were not mounted' => [$recordedText, static function () use ($record) {
        $record(1, '/pool', 'ffff-0000');
        $record(2, '/pool2', '');
    }],
    'one pool was not mounted' => [null, static function () use ($record) {
        $record(1, '/pool', 'ffff-0000');
    }],
    'one pool was mounted' => [null, static function () use ($record) {
        $record(1, '/pool', 'ffff-0000');
        $record(2, '/pool2', 'abcd-1234');
    }],
    'one pool is off and one was not mounted' => [$offText, static function () use ($record, $off) {
        $off('10');
        $record(2, '/pool2', '');
    }],
    'the last check is older than one hour' => [null, static function () use ($record) {
        $record(1, '/pool', 'ffff-0000', 3700);
        $record(2, '/pool2', '', 3700);
    }],
    'the folder of the node itself is its default, and its disk has another UUID' => [null, static function () use ($pdo, $record) {
        $pdo->exec('DELETE FROM `imageOnNode`');
        $pdo->exec("UPDATE `storageNodePaths` SET `snpPath` = '/images', `snpFtpPath` = '/images', `snpDefault` = 1");
        $record(1, '/images', 'ffff-0000');
        $record(2, '/images', 'ffff-0000');
    }],
    'the image moves' => [null, static function () use ($pdo, $off) {
        $off();
        $pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 1');
    }]
];
foreach ($cases as $what => list($text, $change)) {
    $seed();
    $change();
    $got = $ask();
    $t->check("$what: " . json_encode($got), (null === $text ? null : $refused($text)) === $got);
}
$seed();
$off();
$t->check('a location can choose a group that the image is not in: ' . json_encode($ask(1, 2)), null === $ask(1, 2) && null === $ask(1, 0, 2));
$t->check('an image in no pool asks no disk', null === $ask(2) && !file_exists($work . '/asked'));

// This machine: the disk of now counts, not a record of it.
$local = static function () use ($pdo, $work): void {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` = 1");
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
    $pdo->prepare('UPDATE `storageNodePaths` SET `snpPath` = ?, `snpFtpPath` = ? WHERE `snpID` = 10')->execute([$work . '/pool', $work . '/pool']);
};
foreach ([
    'the disk is there, and an old record says that it is not' => [null, "abcd-1234\n", 'ffff-0000', true],
    'another disk is there, and an old record says that all is well' => [$goneText, "ffff-0000\n", 'abcd-1234', true],
    'no UUID can be read' => [null, '', 'ffff-0000', true],
    'the folder is gone' => [$goneText, "abcd-1234\n", 'abcd-1234', false]
] as $what => list($text, $uuid, $old, $isThere)) {
    $seed();
    $local();
    file_put_contents($work . '/uuid', $uuid);
    $record(1, $work . '/pool', $old);
    $isThere || rename($work . '/pool', $work . '/away');
    $got = $ask();
    $isThere || rename($work . '/away', $work . '/pool');
    $t->check("this machine, $what: " . json_encode($got), (null === $text ? null : $refused($text)) === $got);
}
file_put_contents($work . '/uuid', "abcd-1234\n");

// A user who cannot see storage nodes reads no name of one.
$seed();
$off();
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.task']]);
$got = $ask();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check('no name for a user who cannot see the node: ' . json_encode($got), $refused(
    'The image img1 cannot be deployed. Its storage pool is turned off or its disk is not mounted, and no other storage node can serve it.'
) === $got);
$pdo->exec('RENAME TABLE `imageOnNode` TO `gone_imageOnNode`');
$got = $ask();
$pdo->exec('RENAME TABLE `gone_imageOnNode` TO `imageOnNode`');
$t->check('a failed read starts nothing: ' . ($got[0] ?? ''), \PDOException::class === ($got[0] ?? ''));

$t->check('the question opened no SSH session', 0 === DpaSsh::$calls && !file_exists($work . '/ssh'));

// --------------------------------------------------------- 2. The writers

$written = static function () use ($pdo): array {
    return [
        implode(',', $pdo->query("SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskStateID`) FROM `tasks` ORDER BY `taskID`")->fetchAll(\PDO::FETCH_COLUMN)),
        (int)$pdo->query('SELECT COUNT(*) FROM `multicastSessions`')->fetchColumn(),
        implode(',', $pdo->query('SELECT `sjStateID` FROM `snapinJobs`')->fetchAll(\PDO::FETCH_COLUMN))
    ];
};
$types = [1 => Route::getItem('tasktype', 1), 8 => Route::getItem('tasktype', 8)];
$writers = [
    'a host' => static function () use ($types) {
        (new Host(1))->createImagePackage($types[1], 'Task');
    },
    'a host with a chosen image' => static function () use ($types) {
        (new Host(2))->createImagePackage($types[1], 'Task', false, false, false, false, '', '', false, false, false, false, 0, 0, false, 0, 0, 1);
    },
    'a multicast of one host' => static function () use ($types) {
        (new Host(1))->createImagePackage($types[8], 'Task');
    },
    'a group' => static function () use ($types) {
        (new Group(1))->createImagePackage($types[1], 'Task');
    },
    'a multicast of a group' => static function () use ($types) {
        (new Group(1))->createImagePackage($types[8], 'Task');
    },
    'a schedule that comes due' => static function () use ($types) {
        // As FOG\Service\TaskScheduler calls it.
        (new Host(1))->createImagePackage($types[1], 'Task', false, false, false, false, 'tester', '', false, false, false, false, 0, 0, false, 0, 1);
    },
    'a session of the image page and of the API' => static function () {
        (new MulticastSession())->set('name', 's')->set('image', 1)->set('stateID', 1)->set('port', 50000)->save();
    },
    'a task record' => static function () {
        (new Task())->set('name', 't')->set('hostID', 1)->set('typeID', 1)->set('imageID', 1)->set('stateID', 1)->save();
    }
];
foreach ($writers as $what => $write) {
    foreach (['off' => true, 'on' => false] as $switch => $isOff) {
        $seed();
        $pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (1, 1, 1)');
        $isOff && $off();
        $before = $written();
        $got = $thrown($write);
        $after = $written();
        $t->check(
            "$what, pools $switch: " . json_encode([$got, $after]),
            $isOff
                ? $offText === ($got[2] ?? '') && $before === $after
                : null === $got && $before !== $after
        );
    }
}
// A retry of two hosts of a session that failed.
foreach (['off' => true, 'on' => false] as $switch => $isOff) {
    $seed();
    $pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msState`, `msNFSGroupID`, `msBasePort`) VALUES (5, 'old', 1, 5, 1, 50000)");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskMulticastSessionID`)'
        . " VALUES (51, 'a', 1, 5, 8, 1, 5), (52, 'b', 3, 5, 8, 1, 5)"
    );
    $isOff && $off();
    $before = $written();
    $got = $thrown(static function () {
        (new MulticastSession(5))->retryHosts([1, 3], 'tester');
    });
    $after = $written();
    $t->check(
        "a retry of a session, pools $switch: " . json_encode([$got, $after]),
        $isOff ? $offText === ($got[2] ?? '') && $before === $after : null === $got && $before !== $after
    );
}
// A stored task can still be saved, so that it can end.
$seed();
$writers['a task record']();
$off();
$id = (int)$pdo->query('SELECT MAX(`taskID`) FROM `tasks`')->fetchColumn();
$t->check('a stored task can still be saved', null === $thrown(static function () use ($id) {
    (new Task($id))->set('stateID', 5)->save();
}));

// ------------------------------------------------------------ 3. The API

$v2 = ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
foreach ([
    ['/fog/host/1/task', ['taskTypeID' => 1], 400],
    ['/fog/api/v1/host/1/task', ['taskTypeID' => 1], 400],
    ['/fog/api/v2/hosts/1/tasks', ['taskTypeId' => 1], 422],
    ['/fog/group/1/task', ['taskTypeID' => 1], 400],
    ['/fog/api/v1/group/1/task', ['taskTypeID' => 8], 400],
    ['/fog/api/v2/groups/1/tasks', ['taskTypeId' => 1, 'conflicts' => 'replace'], 422],
    ['/fog/multicastsession', ['name' => 's', 'image' => 1, 'port' => 50000, 'stateID' => 1, 'storagegroupID' => 1], 400],
    ['/fog/api/v1/multicastsession', ['name' => 's', 'image' => 1, 'port' => 50000, 'stateID' => 1, 'storagegroupID' => 1], 400],
    ['/fog/api/v2/multicast-sessions', ['name' => 's', 'image' => '1', 'port' => 50000, 'storageGroupId' => 1], 400]
] as list($uri, $body, $status)) {
    $isV2 = false !== strpos($uri, '/v2/');
    foreach (['off' => true, 'on' => false] as $switch => $isOff) {
        $seed();
        $isOff && $off();
        $before = $written();
        $r = wsafeRequest(__FILE__, $db, 'POST', $uri, (string)json_encode($body), $isV2 ? $v2 : [], !$isV2);
        $after = $written();
        $t->check(
            "POST $uri " . json_encode($body) . ", pools $switch: " . $r['status'] . ' ' . json_encode($after) . ' ' . substr($r['body'], 0, 900),
            $isOff
                ? $status === $r['status'] && false !== strpos(stripslashes($r['body']), $offText) && $before === $after
                : $r['status'] < 300 && $before !== $after
        );
    }
}

$t->finish();
