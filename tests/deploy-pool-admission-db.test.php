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
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\User;
use FOG\Router\MetricsCache;
use FOG\Router\Route;
use FOG\Util\DeployPolicy;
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
$ask = static function (int $image = 1, int $group = 0, int $node = 0) use ($thrown): ?array {
    return $thrown(static function () use ($image, $group, $node): void {
        StoragePaths::assertDeployable(new Image($image), $group, $node);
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
// The fence of image 1 on one node (#3128).
$move = static function (int $node = 1) use ($pdo): void {
    $pdo->exec("UPDATE `imageOnNode` SET `ionMoving` = 1 WHERE `ionImageID` = 1 AND `ionNodeID` = $node");
};
$movingText = 'The image img1 cannot be deployed now. FOG moves its files to another storage pool on the storage node n1, and no other storage node can serve it. '
    . 'Try again when the move is done.';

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
    'the last check is older than ten minutes' => [null, static function () use ($record) {
        $record(1, '/pool', 'ffff-0000', 660);
        $record(2, '/pool2', '', 660);
    }],
    'the folder of the node itself is its default, and its disk has another UUID' => [null, static function () use ($pdo, $record) {
        $pdo->exec('DELETE FROM `imageOnNode`');
        $pdo->exec("UPDATE `storageNodePaths` SET `snpPath` = '/images', `snpFtpPath` = '/images', `snpDefault` = 1");
        $record(1, '/images', 'ffff-0000');
        $record(2, '/images', 'ffff-0000');
    }],
    'the image moves' => [$movingText, static function () use ($pdo, $off) {
        $off();
        $pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 1');
    }],
    'the image moves on one node' => [null, static function () use ($move) {
        $move();
    }],
    'the image moves on one node, and the other node is off' => [$movingText, static function () use ($move, $pdo) {
        $move();
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
    }],
    'the image moves out of the folder of the node itself' => [$movingText, static function () use ($move, $off, $pdo) {
        $move();
        $off('20');
        $pdo->exec("UPDATE `storageNodePaths` SET `snpPath` = '/images', `snpFtpPath` = '/images', `snpDefault` = 1 WHERE `snpID` = 10");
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
$t->check('a location can choose a group that the image is not in: ' . json_encode($ask(1, 2)), null === $ask(1, 2) && null === $ask(1, 0, 3));
$t->check('an image in no pool asks no disk', null === $ask(2) && !file_exists($work . '/asked'));

$seed();
$off('10');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0', `ngmMaxClients` = 0 WHERE `ngmID` = 2");
$t->check('the node of the task counts when it is disabled and has no slots', $refused($offText) === $ask() && null === $ask(1, 1, 2));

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
// logFault() never creates its directory; the installer does.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
$got = $ask();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check('the log has the full text for that user', 1 === substr_count((string)@file_get_contents($faultLog), '] A user was refused. ' . $offText . PHP_EOL));
$shortText = 'The image img1 cannot be deployed. Its storage pool is turned off or its disk is not mounted, and no other storage node can serve it.';
$t->check('no name for a user who cannot see the node: ' . json_encode($got), $refused($shortText) === $got);
$move();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['host.task']]);
$got = [$ask(), $thrown(static function () {
    StoragePaths::assertDeployableFrom(new Image(1), new StorageNode(1), null);
}), $thrown(static function () {
    StoragePaths::assertMulticast(new Image(1), 1);
})];
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check('an image that moves, and no name for that user: ' . json_encode($got), [
    $refused('The image img1 cannot be deployed now. FOG moves its files to another storage pool, and no other storage node can serve it. Try again when the move is done.'),
    $refused('The image img1 cannot be deployed now. FOG moves its files to another storage pool, and no other storage node for this host can serve it. Try again when the move is done.'),
    $refused('The image img1 cannot be deployed now. FOG moves its files to another storage pool on the storage node that sends the multicast. Try again when the move is done.')
] === $got);
$pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 0');
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User());
$service = $ask();
$_SERVER['REQUEST_METHOD'] = 'GET';
$boot = $ask();
$ask();
unset($_SERVER['REQUEST_METHOD']);
$t->check('two boots leave one line in the log, with the pool and the node',
    1 === substr_count((string)@file_get_contents($faultLog), '] A computer was refused. ' . $offText . PHP_EOL));
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
$t->check('no name on the screen of a computer that boots, and the full text for a service: ' . json_encode([$boot, $service]), [$refused($shortText), $refused($offText)] === [$boot, $service]);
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
$sendText = 'The image img1 cannot be deployed. Multicast sends from the storage node n1, and its storage pool /pool is turned off.';
$sends = ['a multicast of one host', 'a multicast of a group', 'a session of the image page and of the API'];
foreach ($writers as $what => $write) {
    $wantText = in_array($what, $sends, true) ? $sendText : $offText;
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
                ? $wantText === ($got[2] ?? '') && $before === $after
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
        $isOff ? $sendText === ($got[2] ?? '') && $before === $after : null === $got && $before !== $after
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

// ---------------------------------------------- 2b. The choice of the node

/** The node of the task that was made last. */
$nodeOf = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT `taskNFSMemberID` FROM `tasks` ORDER BY `taskID` DESC LIMIT 1')->fetchColumn();
};
// Node 2 is busy, so node 1 is the pick.
$busy = static function () use ($pdo): void {
    $pdo->exec("INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskNFSGroupID`, `taskNFSMemberID`) VALUES ('b', 2, 3, 1, 1, 2)");
};
foreach (['on' => 1, 'off' => 2] as $switch => $want) {
    $seed();
    $busy();
    'off' === $switch && $off('10');
    $got = (int)(new StorageGroup(1))->getOptimalStorageNode(1)->get('id');
    $thrown($writers['a host']);
    $t->check("the pick with the pool of node 1 $switch: $got, " . $nodeOf(), $want === $got && $want === $nodeOf());
}
// A group deploy: each task names a node that can serve its image (#4373).
/** The storage group and the node of the task of each host. */
$placed = static function () use ($pdo): array {
    return $pdo->query(
        "SELECT `taskHostID`, CONCAT_WS(':', `taskNFSGroupID`, `taskNFSMemberID`, `taskLastMemberID`) FROM `tasks` WHERE `taskName` LIKE 'Task%'"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
foreach (['on' => '1:1:1', 'off' => '1:2:2'] as $switch => $want) {
    $seed();
    $busy();
    'off' === $switch && $off('10');
    $got = [$thrown($writers['a group']), $placed()];
    $t->check("a group, the pool of node 1 $switch: " . json_encode($got), [null, [1 => $want, 3 => $want]] == $got);
}
$seed();
$busy();
$off('10');
$pdo->exec('UPDATE `hosts` SET `hostImage` = 2 WHERE `hostID` = 3');
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = 2');
$got = [$thrown($writers['a group']), $placed()];
$t->check('a group with two images, each in its own storage group: ' . json_encode($got), [null, [1 => '1:2:2', 3 => '2:3:3']] == $got);
$seed();
$pdo->exec('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0');
$got = [$thrown($writers['a group']), $placed()];
$t->check('a group, no node takes a client: the task keeps the master: ' . json_encode($got), [null, [1 => '1:1:1', 3 => '1:1:1']] == $got);

$seed();
$busy();
$off();
$t->check('no node can serve: the pick stays', 1 === (int)(new StorageGroup(1))->getOptimalStorageNode(1)->get('id'));
$t->check('servableNodes keeps the order, and an image in no pool has every node', [] === StoragePaths::servableNodes(1, [2, 1])
    && [2, 1] === StoragePaths::servableNodes(2, [2, 1]));

// Multicast sends from the master only, so a copy on node 2 does not help.
foreach (['a multicast of one host', 'a multicast of a group', 'a session of the image page and of the API'] as $what) {
    foreach (['10' => $sendText, '20' => null] as $ids => $want) {
        $seed();
        $off((string)$ids);
        $before = $written();
        $got = $thrown($writers[$what]);
        $t->check("$what, only the pool $ids off: " . json_encode($got), $want === ($got[2] ?? null) && (null === $want) === ($before !== $written()));
    }
}
// The same for an image that moves (#3128).
$moveSendText = 'The image img1 cannot be deployed now. Multicast sends from the storage node n1, and FOG moves the files of the image to another storage pool there. '
    . 'Try again when the move is done.';
foreach ($sends as $what) {
    foreach ([1 => $moveSendText, 2 => null] as $node => $want) {
        $seed();
        $move($node);
        $before = $written();
        $got = $thrown($writers[$what]);
        $t->check("$what, the image moves on node $node: " . json_encode($got), $want === ($got[2] ?? null) && (null === $want) === ($before !== $written()));
    }
}
foreach (['a host', 'a schedule that comes due', 'a task record', 'a group'] as $what) {
    $seed();
    $busy();
    $move();
    $got = $thrown($writers[$what]);
    // The boot chooses the node of a group task and of a task record.
    $t->check("$what, the image moves on node 1: node 2 can serve: " . json_encode([$got, $nodeOf()]), null === $got
        && (in_array($what, ['a group', 'a task record'], true) || 2 === $nodeOf()));
    $seed();
    $move();
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
    $before = $written();
    $got = $thrown($writers[$what]);
    $t->check("$what, the image moves on node 1, and node 2 is off: " . json_encode($got), $movingText === ($got[2] ?? '') && $before === $written());
}
$seed();
$move();
$got = $thrown(static function () {
    StoragePaths::assertDeployableFrom(new Image(1), new StorageNode(1), null);
});
$t->check('a location that names the node where the image moves: ' . json_encode($got), $refused(
    'The image img1 cannot be deployed now. FOG moves its files to another storage pool on the storage node n1, and no other storage node for this host can serve it. '
    . 'Try again when the move is done.'
) === $got);
$t->check('servableNodes leaves out the node where the image moves', [2] === StoragePaths::servableNodes(1, [2, 1]));
$t->check('isPartlyServed sees that the image moves', StoragePaths::isPartlyServed(new Image(1)) && !StoragePaths::isPartlyServed(new Image(2)));
$seed();
$off('10');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '1' WHERE `ngmID` = 2");
$t->check('a group with a second master that can send', null === $thrown(static function () {
    StoragePaths::assertMulticast(new Image(1), 1);
}));

// A location: [node, group] by host. A node of 'pick' is chosen as the Location
// plugin does it for a location with no node of its own.
$GLOBALS['dpaPlace'] = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('HOST_NEW_SETTINGS', static function ($arguments): void {
    list($node, $group) = $GLOBALS['dpaPlace'][(int)$arguments['Host']->get('id')] ?? [null, null];
    if (null !== $group) {
        $arguments['StorageGroup'] = new StorageGroup($group);
    }
    if (null !== $node) {
        $arguments['StorageNode'] = 'pick' === $node ? (new StorageGroup($group))->getOptimalStorageNode() : new StorageNode($node);
    }
});
$hostText = 'The image img1 cannot be deployed. Its storage pool /pool on the storage node n1 is turned off, and no other storage node for this host can serve it.';
foreach ([
    'the node of the location cannot serve' => [[1, 1], '10', $hostText, null],
    'the node of the location can serve' => [[2, 1], '10', null, 2],
    'the group of the location can serve' => [[null, 1], '10', null, 2],
    'the location has no node of its own, and its pick cannot serve' => [['pick', 1], '10', null, 2],
    'no node of the group of the location can serve' => [['pick', 1], '10, 20', $hostText, null]
] as $what => list($where, $ids, $want, $node)) {
    foreach (['a host', 'a group'] as $writer) {
        $seed();
        $busy();
        // Another group of the image can serve it, but the location has this one.
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 2)');
        $off($ids);
        $GLOBALS['dpaPlace'] = [1 => $where];
        $before = $written();
        $got = $thrown($writers[$writer]);
        $isRight = null === $want
            ? null === $got && $before !== $written() && ('a host' !== $writer || json_encode($node) === json_encode($nodeOf()))
            : ('a host' === $writer ? $want : "h1: $want") === ($got[2] ?? '') && $before === $written();
        $t->check("$writer, $what: " . json_encode([$got, $nodeOf()]), $isRight);
    }
}
// The reviewed case: the location names a node that is off and has no slots.
$seed();
$off('10');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0', `ngmMaxClients` = 0 WHERE `ngmID` = 2");
$GLOBALS['dpaPlace'] = [1 => [2, 1]];
$got = $thrown($writers['a host']);
$t->check('a location that names a disabled node with no slots: ' . json_encode([$got, $nodeOf()]), null === $got && 2 === $nodeOf());
$GLOBALS['dpaPlace'] = [];

// Require Verified: a node that is not verified is no other node.
$seed();
$off('10');
FogTestHarness::callStatic('FOGBase', 'setSetting', [DeployPolicy::SETTING, DeployPolicy::REQUIRE]);
$isRequired = DeployPolicy::isRequired();
$got = $ask();
$seed();
$move();
$gotMoving = $ask();
FogTestHarness::callStatic('FOGBase', 'setSetting', [DeployPolicy::SETTING, DeployPolicy::OFF]);
$t->check('Require Verified, and the node that can serve has no verified copy: ' . json_encode([$isRequired, $got]), $isRequired && $refused($offText) === $got);
$t->check('Require Verified, the image moves, and the other copy is not verified: ' . json_encode($gotMoving), $isRequired && $refused($movingText) === $gotMoving);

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
    ['/fog/api/v2/multicast-sessions', ['name' => 's', 'image' => '1', 'port' => 50000, 'storageGroupId' => 1], 422]
] as list($uri, $body, $status)) {
    $isV2 = false !== strpos($uri, '/v2/');
    $wantText = false !== strpos($uri, 'multicast') || 8 === ($body['taskTypeID'] ?? 0) ? $sendText : $offText;
    foreach (['off' => true, 'on' => false] as $switch => $isOff) {
        $seed();
        $isOff && $off();
        $before = $written();
        $r = wsafeRequest(__FILE__, $db, 'POST', $uri, (string)json_encode($body), $isV2 ? $v2 : [], !$isV2);
        $after = $written();
        $t->check(
            "POST $uri " . json_encode($body) . ", pools $switch: " . $r['status'] . ' ' . json_encode($after) . ' ' . substr($r['body'], 0, 900),
            $isOff
                ? $status === $r['status'] && false !== strpos(stripslashes($r['body']), $wantText) && $before === $after
                : $r['status'] < 300 && $before !== $after
        );
    }
}

// An image that moves on node 1 (#3128): node 2 serves it, or the answer says why.
foreach ([
    ['/fog/host/1/task', ['taskTypeID' => 1], 400], ['/fog/api/v1/host/1/task', ['taskTypeID' => 1], 400],
    ['/fog/api/v2/hosts/1/tasks', ['taskTypeId' => 1], 422]
] as list($uri, $body, $status)) {
    $isV2 = false !== strpos($uri, '/v2/');
    foreach (['on' => false, 'off' => true] as $switch => $isOff) {
        $seed();
        $busy();
        $move();
        $isOff && $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
        $before = $written();
        $r = wsafeRequest(__FILE__, $db, 'POST', $uri, (string)json_encode($body), $isV2 ? $v2 : [], !$isV2);
        $after = $written();
        $t->check(
            "POST $uri, the image moves on node 1, node 2 $switch: " . $r['status'] . ' ' . json_encode([$after, $nodeOf()]) . ' ' . substr($r['body'], 0, 500),
            $isOff
                ? $status === $r['status'] && false !== strpos(stripslashes($r['body']), $movingText) && $before === $after
                : $r['status'] < 300 && $before !== $after && 2 === $nodeOf()
        );
    }
}

// v2: a session that gets another image, and the same problem code everywhere.
$codeOf = static function (array $r): array {
    return [$r['status'], json_decode($r['body'], true)['code'] ?? null];
};
$codes = [];
foreach ([
    ['POST', '/fog/api/v2/hosts/1/tasks', ['taskTypeId' => 1]],
    ['POST', '/fog/api/v2/groups/1/tasks', ['taskTypeId' => 8]],
    ['POST', '/fog/api/v2/multicast-sessions', ['name' => 's', 'image' => '1', 'port' => 50000, 'storageGroupId' => 1]],
    ['PATCH', '/fog/api/v2/multicast-sessions/5', ['image' => '1']]
] as list($method, $uri, $body)) {
    $seed();
    $off();
    $pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msImage`, `msState`, `msNFSGroupID`, `msBasePort`) VALUES (5, 'old', 2, 1, 1, 50000)");
    $r = wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($body), $v2, false);
    $codes["$method $uri"] = $codeOf($r);
}
$t->check('v2 gives one status and one code: ' . json_encode($codes), 1 === count(array_unique($codes, SORT_REGULAR)) && 422 === reset($codes)[0]
    && '2' === (string)$pdo->query('SELECT `msImage` FROM `multicastSessions` WHERE `msID` = 5')->fetchColumn());

$t->finish();
