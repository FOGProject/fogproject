<?php
/**
 * Every writer of a capture task pins the storage pool of its image, or
 * refuses (#3128).
 *
 * A capture with no pin goes to the own store of the node. When its image is on
 * a storage pool there, the pool keeps the old files, and deploys serve them.
 *
 *  1. REST and the model, a host and a group: the pool is checked before the
 *     task is made, and the task has the pin. The refusal of a pool below its
 *     minimum has the folder and the numbers only for a user who may see the
 *     node (#4423).
 *  2. A REST edit makes no such capture, and moves none to such a node.
 *  3. A boot that sends a capture to such a node is refused.
 *  4. The check before a task: the storage account of a local node must run
 *     commands over SSH too. A node that does not answer and one that refuses
 *     the sign-in give two texts, and only a user who may see the node reads its
 *     name (#4185). For an image that keeps older generations, the
 *     node must be able to keep them in a pool (#4001).
 *  5. The check for another image store (#3890) looks at the store where the
 *     capture goes.
 *  6. The pin of a finished capture does not keep a storage node. That of a
 *     live one does, and says what to do.
 *  7. A location of the host decides the group. The check, the pin and the
 *     boot use the master of that group.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-pool-writers-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Boot\BootMenuBase;
use FOG\Exception\DeployRefused;
use FOG\Exception\ImageProtected;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\Util\StoragePaths;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** The child of a request calls this first. CPW_HIDE=1: node 1 is out of the scope of the user. */
function apiRouteRigHook($db)
{
    if ('1' === (string)getenv('CPW_HIDE')) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
            if ('storagenode' === $arguments['node'] && 1 === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        });
    }
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP capture pool writers: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

/** The SSH session to a storage node, and what its account can do. */
class CpwSsh extends LocalDiskSsh
{
    /** @var string where the sign-in stops: connect, login or hostkey, '' for nowhere */
    public static $failure = '';
    /** @var bool the account runs the pool check */
    public static $shell = true;
    /** @var bool the node can keep older generations in a pool */
    public static $archive = true;

    public function put(...$args)
    {
        return true;
    }
    public function connect($a = '', $port = 22)
    {
        return '' === self::$failure;
    }
    public function lastFailure()
    {
        return self::$failure;
    }
    public function supportsPinnedCapture(string $webroot): bool
    {
        return true;
    }
    public function supportsPoolArchive(string $webroot): bool
    {
        return self::$archive;
    }
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        return self::$shell;
    }
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("SET SESSION sql_mode = ''");
// The two keys that stop a delete: the manifest tables carry none.
$pdo->exec(
    'ALTER TABLE `storageNodePaths` ADD CONSTRAINT `cpw_node` FOREIGN KEY (`snpNodeID`)'
    . ' REFERENCES `nfsGroupMembers` (`ngmID`) ON DELETE CASCADE'
);
$pdo->exec(
    'ALTER TABLE `tasks` ADD CONSTRAINT `cpw_pin` FOREIGN KEY (`taskCapturePathID`)'
    . ' REFERENCES `storageNodePaths` (`snpID`) ON DELETE RESTRICT'
);

// Node 1 is the master of group 1, node 2 that of group 2. Host 1 has image 1,
// which is on pool 10 of node 1. Host 2 has image 2, which is on no pool.
$seed = static function () use ($pdo) {
    foreach ([
        'tasks', 'imageOnNode', 'storageNodePaths', 'images', 'imageGroupAssoc', 'hosts', 'hostMAC', 'groups',
        'groupMembers', 'nfsGroupMembers', 'nfsGroups', 'deletedObjects',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([
        "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')",
        'INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
        . " VALUES (1, 'part', 'all')",
        "INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'os')",
        "REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`)"
        . " VALUES (1, 'Deploy', 'd', 'down', 'both', 'type=down'), (2, 'Capture', 'c', 'up', 'host', 'type=up')",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')",
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
        . ' `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES'
        . " (1, 'n1', 1, '1', '1', '192.0.2.51', '/images', '/images', 'u', 'p', 10),"
        . " (2, 'n2', 2, '1', '1', '192.0.2.52', '/images', '/images', 'u', 'p', 10)",
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`)'
        . " VALUES (10, 1, '/pool', '/pool', 'abcd-0010'), (20, 2, '/pool2', '/pool2', 'abcd-0020')",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'g1')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)',
    ] as $sql) {
        $pdo->exec($sql);
    }
    foreach ([1, 2] as $id) {
        $pdo->exec(
            'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
            . " `imageEnabled`, `imageArchiveKeep`) VALUES ($id, 'img$id', 'img$id', 1, 1, 1, '1', 0)"
        );
        $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
        $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES ($id, 'h$id', $id)");
        $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '00:11:22:33:44:0$id', '1')");
    }
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 1, 10)');
};
// host:type:image:node:pin of every task.
$tasks = static function () use ($pdo) {
    return implode(',', $pdo->query(
        "SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskImageID`, `taskNFSMemberID`, IFNULL(`taskCapturePathID`, '-'))"
        . ' FROM `tasks` ORDER BY `taskID`'
    )->fetchAll(\PDO::FETCH_COLUMN));
};
$addTask = static function ($id, $type, $image, $node, $state = 1, $pin = 'NULL') use ($pdo) {
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`, `taskCapturePathID`) VALUES ($id, 't$id', $id, $state, $type, $image, $node, $node, $pin)"
    );
};
$notThere = 'This capture does not go to the storage pool that its image uses on this storage node';

// ------------------------------------------- 2. An edit of a task over REST

foreach (['/fog', '/fog/api/v1'] as $base) {
    $edit = static function ($path, array $body, $refused, $after, $label) use ($t, $db, $base, $tasks, $notThere) {
        $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/$path", json_encode($body));
        $t->check(
            "PUT $base/task/$path: $label, got " . $r['status'] . ' ' . $tasks() . ' ' . substr($r['body'], 0, 200),
            $refused === (400 === $r['status'] && false !== strpos($r['body'], $notThere))
                && ($refused || in_array($r['status'], [200, 202], true)) && $after === $tasks()
        );
    };
    $seed();
    $addTask(1, 1, 1, 1);
    $addTask(2, 2, 1, 2);
    $start = '1:1:1:1:-,2:2:1:2:-';
    $edit('1', ['typeID' => 2], true, $start, 'a deploy cannot become a capture of an image on a pool');
    $edit('join', ['ids' => [1], 'typeID' => 2], true, $start, 'nor by the bulk edit');
    $edit('2', ['storagenodeID' => 1], true, $start, 'a capture cannot move to the node with the pool');
    $edit('2', ['name' => 'x'], false, $start, 'a capture stays editable');
    $edit('1', ['typeID' => 2, 'imageID' => 2], false, '1:2:2:1:-,2:2:1:2:-', 'a capture of an image on no pool');
    // From before this check: it can still be canceled.
    $seed();
    $addTask(1, 2, 1, 1);
    $edit('1', ['stateID' => 5], false, '1:2:1:1:-', 'such a capture can be canceled');
    $edit('1', ['stateID' => 5, 'storagenodeID' => 1], false, '1:2:1:1:-', 'and stays canceled');
    // A pin holds for its own node only.
    $seed();
    $addTask(1, 2, 1, 1, 1, 10);
    $r = wsafeRequest(__FILE__, $db, 'PUT', "$base/task/1", json_encode(['storagenodeID' => 2]));
    $t->check(
        "PUT $base/task/1: a capture with a pin cannot leave its node, got " . $r['status'] . ' ' . $tasks(),
        in_array($r['status'], [406, 422], true) && '1:2:1:1:10' === $tasks()
    );
    $edit('1', ['name' => 'x'], false, '1:2:1:1:10', 'a capture with a pin stays editable');
}

// ------------------------------ 6. A delete of a storage node over REST

$left = static function () use ($pdo) {
    return implode(',', $pdo->query('SELECT `ngmID` FROM `nfsGroupMembers` ORDER BY `ngmID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$live = 'An active capture writes to a storage pool of this storage node. Wait until it ends or cancel the task';
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach ([1 => true, 2 => true, 3 => true, 4 => false, 5 => false, 6 => false] as $state => $refused) {
        $seed();
        $addTask(1, 2, 2, 2, $state, 20);
        $r = wsafeRequest(__FILE__, $db, 'DELETE', "$base/storagenode/2");
        $t->check(
            "DELETE $base/storagenode/2, its capture in state $state: got " . $r['status'] . ' ' . $left() . ' ' . $tasks() . ' '
            . substr($r['body'], 0, 200),
            $refused
                ? 409 === $r['status'] && false !== strpos($r['body'], $live) && '1,2' === $left() && '1:2:2:2:20' === $tasks()
                : $r['status'] < 300 && '1' === $left() && ':-' === substr($tasks(), -2)
        );
    }
}

// ---------------------------------------- 1. A new task, host and group

// Nothing answers at the address of the node, so the check refuses.
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach (['host', 'group'] as $kind) {
        $seed();
        $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1' WHERE `ngmID` = 1");
        $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$kind/1/task", json_encode(['taskTypeID' => 2]));
        $t->check(
            "POST $base/$kind/1/task: a pool that fails its check is 400 and makes no task, got " . $r['status'] . ' ' . $tasks() . ' '
            . substr($r['body'], 0, 200),
            400 === $r['status'] && '' === $tasks()
        );
    }
}

// The own folder of node 1 is this checkout, and its minimum is larger than any
// disk (#4423). Only a user who may see the node reads the folder and the numbers.
$full = 'The storage pool ' . __DIR__ . ' has ';
$short = 'The storage pool of this image is below its minimum free space.';
$may = 'host.view,host.task,group.view,group.task,image.view,tasktype.2';
foreach ([
    ['/fog/host/2/task', ['taskTypeID' => 2], 400],
    ['/fog/api/v1/host/2/task', ['taskTypeID' => 2], 400],
    ['/fog/api/v2/hosts/2/tasks', ['taskTypeId' => 2], 422],
    ['/fog/group/2/task', ['taskTypeID' => 2], 400],
    ['/fog/api/v1/group/2/task', ['taskTypeID' => 2], 400],
    ['/fog/api/v2/groups/2/tasks', ['taskTypeId' => 2], 422]
] as list($uri, $body, $status)) {
    $isV2 = false !== strpos($uri, '/v2/');
    foreach ([
        'a user who may see the node' => ["$may,storagenode.view", '', true],
        'a user without storagenode.view' => [$may, '', false],
        'a user with the node out of scope' => ["$may,storagenode.view", '1', false]
    ] as $who => list($perms, $hide, $isFull)) {
        $seed();
        $pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (2, 'g2')");
        $pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (2, 2)');
        $pdo->prepare("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1', `ngmRootPath` = ?, `ngmFTPPath` = ? WHERE `ngmID` = 1")
            ->execute([__DIR__, __DIR__]);
        $pdo->prepare('UPDATE `storageNodePaths` SET `snpPath` = ?, `snpFtpPath` = ?, `snpMinFree` = ? WHERE `snpID` = 10')
            ->execute([__DIR__, __DIR__, PHP_INT_MAX]);
        $r = wsafeRequest(
            __FILE__,
            $db,
            'POST',
            $uri,
            (string)json_encode($body),
            ['SNAP_PERMS' => $perms, 'CPW_HIDE' => $hide] + ($isV2 ? ['HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : []),
            !$isV2
        );
        $answer = stripslashes($r['body']);
        $t->check(
            "POST $uri, a pool below its minimum, $who: " . $r['status'] . ' ' . $tasks() . ' ' . substr($answer, 0, 400),
            $status === $r['status'] && '' === $tasks() && ($isFull
                ? false !== strpos($answer, $full)
                : false !== strpos($answer, $short) && false === strpos($answer, __DIR__) && !preg_match('/\bn1\b|[KMGTPE]iB/', $answer)
                    && false !== strpos($r['log'], "A user was refused. Storage node n1: $full"))
        );
    }
}

FogTestHarness::boot('capture-pool-writers-db');
$bound = efdConnect($db);
$bound->exec("SET SESSION sql_mode = ''");
efdBind($bound, $db);
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CpwSsh());
// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
});
// What a call throws: [class, text].
$thrown = static function (callable $run) {
    try {
        $run();
    } catch (\Throwable $e) {
        return [get_class($e), $e->getMessage()];
    }
    return ['', ''];
};
$capture = Route::getItem('tasktype', 2);
$signIn = 'FOG cannot sign in to the storage node over SSH, so the capture cannot start. Check the storage account of the node.';
foreach ([
    'host' => static function ($id) {
        return new Host($id);
    },
    'group' => static function ($id) {
        return (new Group())->set('name', 'x')->set('hosts', [$id]);
    }
] as $label => $make) {
    $seed();
    list(, $text) = $thrown(static function () use ($make, $capture) {
        $make(1)->createImagePackage($capture, 'Task');
    });
    $t->check("$label: a capture of an image on a pool has its pin ($text) " . $tasks(), '1:2:1:1:10' === $tasks());
    list(, $text) = $thrown(static function () use ($make, $capture) {
        $make(2)->createImagePackage($capture, 'Task');
    });
    $t->check("$label: a capture of an image on no pool has none ($text) " . $tasks(), '1:2:1:1:10,2:2:2:1:-' === $tasks());
    foreach ([
        'an account with no shell' => ['shell', false, 'storage account of the node can run commands'],
        'an account that cannot sign in' => ['failure', 'login', $signIn],
        'a node with another host key' => ['failure', 'hostkey', $signIn],
        'a node that is off' => ['failure', 'connect', 'The storage node n1 does not answer over SSH.'],
    ] as $what => list($name, $value, $why)) {
        $seed();
        $normal = CpwSsh::${$name};
        CpwSsh::${$name} = $value;
        list($class, $text) = $thrown(static function () use ($make, $capture) {
            $make(1)->createImagePackage($capture, 'Task');
        });
        CpwSsh::${$name} = $normal;
        $t->check("$label: $what makes no task ($class $text)", '' === $tasks() && false !== strpos($text, $why));
    }
    foreach ([[2, true], [2, false], [0, false]] as list($keep, $can)) {
        $seed();
        $pdo->exec("UPDATE `images` SET `imageArchiveKeep` = $keep");
        CpwSsh::$archive = $can;
        list(, $text) = $thrown(static function () use ($make, $capture) {
            $make(1)->createImagePackage($capture, 'Task');
        });
        CpwSsh::$archive = true;
        $t->check(
            "$label: an image that keeps $keep generations, a node that " . ($can ? 'can' : 'cannot') . " archive in a pool ($text) " . $tasks(),
            $keep > 0 && !$can
                ? '' === $tasks() && 0 === strpos($text, 'The storage node n1 cannot keep older generations on an additional pool yet.')
                : '1:2:1:1:10' === $tasks()
        );
    }
}

// ------------------------------------------------------------- 3. A boot

$boot = static function ($id) use ($thrown) {
    return $thrown(static function () use ($id) {
        $host = new Host($id);
        $task = new Task($id);
        $type = new TaskType($task->get('typeID'));
        BootMenuBase::chooseTaskNode($host, $task, $type, $task->getImage(), null, '192.0.2.9', false, true);
    });
};
$seed();
$addTask(1, 2, 1, 2);
$addTask(2, 2, 2, 2);
list($class, $text) = $boot(1);
$t->check("a boot sends no capture past the pool of its image ($class $text)", DeployRefused::class === $class && 0 === strpos($text, $notThere));
$t->check('a boot of a capture with no pool goes on: ' . json_encode($boot(2)), '2:2:2:1:-' === explode(',', $tasks())[1]);
$seed();
$addTask(1, 2, 1, 1, 1, 10);
$t->check('a boot of a capture with its pin goes on: ' . json_encode($boot(1)), '1:2:1:1:10' === $tasks() && ['', ''] === $boot(1));

// The screen of a computer names no path. A user and a service read it.
// logFault() never creates its directory; the installer does.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
$seed();
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 10');
$user = FogTestHarness::getStatic('FOGBase', 'FOGUser');
foreach ([2, 16] as $typeID) {
    $pdo->exec('DELETE FROM `tasks`');
    $addTask(1, $typeID, 1, 1);
    $texts = [$boot(1)[1]];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $texts[] = $boot(1)[1];
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User());
    $texts[] = $boot(1)[1];
    unset($_SERVER['REQUEST_METHOD']);
    $texts[] = $boot(1)[1];
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    $full = 'The storage pool /pool is turned off.';
    $t->check("a boot of a capture of type $typeID into a pool that is off: " . json_encode($texts),
        [$full, $full, 'The storage pool of the image is turned off.', $full] === $texts);
}
$line = '] A computer was refused. Storage node n1: The storage pool /pool is turned off.' . PHP_EOL;
$lines = static function () use ($faultLog, $line): int {
    return substr_count((string)@file_get_contents($faultLog), $line);
};
$t->check('two boots leave one line in the log, with the pool and the node: ' . $lines(), 1 === $lines());
$ask = static function () use ($boot, $user): string {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User());
    $text = $boot(1)[1];
    unset($_SERVER['REQUEST_METHOD']);
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    return $text;
};
file_put_contents($faultLog, preg_replace('/^\[[^]]+\]/m', '[2020-01-01 00:00:00]', (string)file_get_contents($faultLog)));
$ask();
$t->check('a line that is older than 10 minutes is written again: ' . $lines(), 2 === $lines());

// The name of a node that is off: for a user who may see it, never for another
// one or for a computer. The log has it each time.
$seed();
$off = static function () use ($thrown): string {
    return $thrown(static function () {
        StoragePaths::admitCapture(new Image(1), new StorageNode(1));
    })[1];
};
$perms = FogTestHarness::getStatic('Authorization', '_permCache');
$named = 'The storage node n1 does not answer over SSH.';
$short = 'The storage node does not answer over SSH.';
@unlink($faultLog);
CpwSsh::$failure = 'connect';
$_SERVER['REQUEST_METHOD'] = 'GET';
$texts = [$off()];
FogTestHarness::setStatic('Authorization', '_permCache', [(int)$user->get('id') => ['image.view', 'task.create']]);
$texts[] = $off();
FogTestHarness::setStatic('Authorization', '_permCache', $perms);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User());
$texts[] = $off();
FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
unset($_SERVER['REQUEST_METHOD']);
CpwSsh::$failure = '';
$t->check('a node that is off, for a user, a user who may not see it, and a computer: ' . json_encode($texts), [$named, $short, $short] === $texts);
$log = (string)@file_get_contents($faultLog);
$t->check("the log names the node each time: $log", 3 === substr_count($log, "] Storage node n1: $short"));

// The path of a pool that is off, and the name of a node that is too old
// (#4423): the same readers, for a capture and for an older generation.
$seed();
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 10');
$archived = static function () use ($thrown): string {
    return $thrown(static function () {
        \FOG\Managers\ImageArchiveManager::deploymentStore(1, ['iaPathID' => 10]);
    })[1];
};
$old = static function () use ($pdo, $off): string {
    $pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 1 WHERE `snpID` = 10');
    $pdo->exec('UPDATE `images` SET `imageArchiveKeep` = 2');
    CpwSsh::$archive = false;
    $text = $off();
    CpwSsh::$archive = true;
    $pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 10');
    return $text;
};
$noArchive = ' cannot keep older generations on an additional pool yet. Update the node and try again.';
foreach ([
    [$old, 'The storage node n1' . $noArchive, 'The storage node' . $noArchive],
    [$off, 'The storage pool /pool is turned off.', 'The storage pool of the image is turned off.'],
    [$archived, 'Archive storage pool /pool is unavailable.', 'The storage pool of the archived image is unavailable.'],
] as list($refused, $full, $short)) {
    @unlink($faultLog);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $texts = [$refused()];
    FogTestHarness::setStatic('Authorization', '_permCache', [(int)$user->get('id') => ['image.view', 'task.create']]);
    $texts[] = $refused();
    $texts[] = $refused();
    FogTestHarness::setStatic('Authorization', '_permCache', $perms);
    unset($_SERVER['REQUEST_METHOD']);
    $texts[] = $refused();
    $t->check('a pool that is off, for a user, a user who may not see the node (twice), and a service: ' . json_encode($texts),
        [$full, $short, $short, $full] === $texts);
    $log = (string)@file_get_contents($faultLog);
    $t->check("the log has the full text one time: $log", 1 === substr_count($log, "] A user was refused. Storage node n1: $full"));
}

// ------------------------------------------------ the shared question

$ask = static function ($image, $node, $pin) use ($thrown) {
    return $thrown(static function () use ($image, $node, $pin) {
        StoragePaths::assertCaptureStore(new Image($image), new StorageNode($node), $pin);
    });
};
$seed();
$t->check('the right pin, and no pin with no pool, pass', ['', ''] === $ask(1, 1, 10) && ['', ''] === $ask(2, 1, 0));
foreach (['no pin' => [1, 1, 0], 'another pin' => [1, 1, 20], 'a pin with no pool' => [2, 1, 10]] as $what => $case) {
    list($class, $text) = $ask(...$case);
    $t->check("$what refuses ($class)", DeployRefused::class === $class && 0 === strpos($text, $notThere));
}
$pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 1');
$t->check('an image that moves refuses', [DeployRefused::class, 'The image is being moved on this storage node.'] === $ask(1, 1, 0));
$pdo->exec('RENAME TABLE `imageOnNode` TO `gone_imageOnNode`');
$fault = [DeployRefused::class, 'The server could not resolve the image storage.'];
$t->check('a failed query refuses, and keeps its text out of the answer', $fault === $ask(1, 1, 0) && $fault === $ask(2, 1, 0));
$addTask(2, 2, 2, 1);
$t->check('and at a boot: ' . json_encode($boot(2)), $fault === $boot(2));
$t->check('and the check before a task too', '' !== $thrown(static function () {
    StoragePaths::admitCapture(new Image(2), new StorageNode(1));
})[0]);
$pdo->exec('RENAME TABLE `gone_imageOnNode` TO `imageOnNode`');

// ----------------------------------------- 4. A pool of this machine

// The pool has the path of the node and another SFTP path, so this needs no
// NFS export of its own.
$uuid = (new \ReflectionClass(StoragePaths::class))->getMethod('filesystemUuid');
$uuid->setAccessible(true);
$uuid = $uuid->invoke(null, __DIR__);
if (null === $uuid) {
    echo "NOTE the disk of this checkout has no UUID: a local pool is not tested\n";
} else {
    $seed();
    $pdo->prepare("UPDATE `nfsGroupMembers` SET `ngmHostname` = '127.0.0.1', `ngmRootPath` = ? WHERE `ngmID` = 1")->execute([__DIR__]);
    $pdo->prepare('UPDATE `storageNodePaths` SET `snpPath` = ?, `snpFtpPath` = ?, `snpFilesystemUUID` = ? WHERE `snpID` = 10')
        ->execute([__DIR__, __DIR__, $uuid]);
    $admit = static function () use ($thrown) {
        return $thrown(static function () {
            StoragePaths::admitCapture(new Image(1), new StorageNode(1));
        });
    };
    $t->check('a local node: a capture to its pool can start: ' . json_encode($admit()), ['', ''] === $admit());
    $pdo->exec('UPDATE `images` SET `imageArchiveKeep` = 2');
    CpwSsh::$archive = false;
    $t->check('a local node: it is this server, so it is not asked whether it can archive: ' . json_encode($admit()), ['', ''] === $admit());
    CpwSsh::$archive = true;
    foreach (['shell' => [false, 'can run commands'], 'failure' => ['login', $signIn]] as $name => list($value, $why)) {
        $normal = CpwSsh::${$name};
        CpwSsh::${$name} = $value;
        list($class, $text) = $admit();
        CpwSsh::${$name} = $normal;
        $t->check("a local node, no $name: refused before the capture ($class $text)", DeployRefused::class === $class && false !== strpos($text, $why));
    }
}

// --------------------------- 5. Another image store in the image folder

$other = static function ($root) use ($pdo, $seed, $thrown) {
    $seed();
    $pdo->prepare("UPDATE `nfsGroupMembers` SET `ngmHostname` = '192.0.2.51', `ngmRootPath` = ?, `ngmFTPPath` = ? WHERE `ngmID` = 2")
        ->execute([$root, $root]);
    return array_map(static function ($id) use ($thrown) {
        return $thrown(static function () use ($id) {
            (new Image($id))->assertCapturable();
        });
    }, [1, 2]);
};
list(list($class, $text)) = $other('/pool/img1');
$t->check("a store in the folder on the pool: refused ($class $text)", ImageProtected::class === $class && false !== strpos($text, 'image store of storage node n2'));
list(list($class, $text)) = $other('/images/img1');
$t->check("a store at that place in the default store: the pool is clear, so it can start ($class $text)", '' === $class);
list(, list($class, $text)) = $other('/images/img2');
$t->check("the image on no pool is refused as before ($class $text)", ImageProtected::class === $class);
// The pool of image 2 on node 2 is off, or image 2 moves there. A capture to
// node 1 can start. A folder in that pool still counts.
foreach (['`snpEnabled` = 0' => 'storageNodePaths', '`ionMoving` = 1' => 'imageOnNode'] as $set => $table) {
    $away = static function () use ($pdo, $seed, $set, $table) {
        $seed();
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (2, 2)');
        $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (2, 2, 20)');
        $pdo->exec("UPDATE `$table` SET $set");
        $pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 1 WHERE `snpID` = 10');
    };
    $away();
    list($class, $text) = $thrown(static function () use ($capture) {
        (new Host(2))->createImagePackage($capture, 'Task');
    });
    $t->check("$set on another master stops no capture ($class $text) " . $tasks(), '2:2:2:1:-' === $tasks());
    $away();
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '192.0.2.52', `ngmRootPath` = '/pool2/img2', `ngmFTPPath` = '/pool2/img2' WHERE `ngmID` = 1");
    list($class, $text) = $thrown(static function () {
        (new Image(2))->assertCapturable();
    });
    $t->check("$set: a store in the folder there is refused ($class $text)", ImageProtected::class === $class && false !== strpos($text, 'image store of storage node n1'));
    // Node 2 is the target of this one.
    $away();
    $pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 2 AND `igaStorageGroupID` = 1');
    list($class, $text) = $thrown(static function () use ($capture) {
        (new Host(2))->createImagePackage($capture, 'Task');
    });
    $why = 'storageNodePaths' === $table ? 'The storage pool /pool2 is turned off.' : 'The image is being moved on this storage node.';
    $t->check("$set on the target: refused ($class $text)", $why === $text && '' === $tasks());
}
$pdo->exec('RENAME TABLE `imageOnNode` TO `gone_imageOnNode`');
list($class) = $thrown(static function () {
    (new Image(2))->assertCapturable();
});
$pdo->exec('RENAME TABLE `gone_imageOnNode` TO `imageOnNode`');
$t->check("a failed read refuses ($class)", '' !== $class);

// ------------------------------------------------------- 7. A location

// The Location plugin is not in this repository. This stand-in answers as its
// LocationChangeItems does for a host whose location names node 3 in group 2,
// no master: that node when a task is made, the master of the group at a boot.
// No check below starts a task for another host.
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$hooks->register('HOST_NEW_SETTINGS', static function ($arguments) {
    $arguments['StorageNode'] = new StorageNode(3);
    $arguments['StorageGroup'] = new \FOG\Items\StorageGroup(2);
});
$hooks->register('BOOT_TASK_NEW_SETTINGS', static function ($arguments) {
    $arguments['StorageGroup'] = new \FOG\Items\StorageGroup(2);
    $arguments['StorageNode'] = $arguments['StorageGroup']->getMasterStorageNode();
});
foreach ([
    'host' => static function () {
        return new Host(1);
    },
    'group' => static function () {
        return (new Group())->set('name', 'x')->set('hosts', [1]);
    }
] as $label => $make) {
    foreach ([true, false] as $pooled) {
        $seed();
        $pdo->exec(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
            . " `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (3, 'n3', 2, '0', '1', '192.0.2.53',"
            . " '/images', '/images', 'u', 'p', 10)"
        );
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 2)');
        $pooled && $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 2, 20)');
        list(, $text) = $thrown(static function () use ($make, $capture) {
            $make()->createImagePackage($capture, 'Task');
        });
        $want = '1:2:1:2:' . ($pooled ? '20' : '-');
        $t->check("$label: a location gives the master of its group, and its pool ($text) " . $tasks(), $want === $tasks());
        $id = (int)$pdo->query('SELECT MAX(`taskID`) FROM `tasks`')->fetchColumn();
        $got = $thrown(static function () use ($id) {
            $host = new Host(1);
            $task = new Task($id);
            $type = new TaskType($task->get('typeID'));
            BootMenuBase::chooseTaskNode($host, $task, $type, $task->getImage(), null, '192.0.2.9', false, true);
        });
        $t->check("$label: and the boot goes to it: " . json_encode($got) . ' ' . $tasks(), ['', ''] === $got && $want === $tasks());
    }
}

// ------------------------------------------ 6. The other ways to delete

foreach ([
    'the list' => static function () {
        Route::deletemass('storagenode', ['id' => [1, 2]]);
    },
    'the model' => static function () {
        // By its base class: PHPStan sees the StorageNode stub of another test.
        /** @var \FOG\Base\FOGController $node */
        $node = (new \ReflectionClass(StorageNode::class))->newInstance(2);
        $node->destroy();
    }
] as $what => $delete) {
    $seed();
    $pdo->exec('DELETE FROM `imageOnNode`');
    $addTask(1, 2, 2, 2, 4, 20);
    $addTask(2, 2, 2, 2, 3, 20);
    list($class, $text) = $thrown($delete);
    $t->check(
        "$what: a live capture keeps every node, and the pins stay ($class $text) " . $tasks(),
        '1,2' === $left() && false !== strpos($text, $live) && '1:2:2:2:20,2:2:2:2:20' === $tasks()
    );
    $pdo->exec('UPDATE `tasks` SET `taskStateID` = 5 WHERE `taskID` = 2');
    list($class, $text) = $thrown($delete);
    $t->check(
        "$what: finished captures keep no node, and stay in the history ($class $text) " . $tasks(),
        false === strpos($left(), '2') && 2 === substr_count($tasks(), ':-')
    );
}
$t->check('a release outside a transaction is a fault', \LogicException::class === $thrown(static function () {
    StoragePaths::releaseNodePools([1]);
})[0]);

$t->finish();
