<?php
/**
 * POST /{class}/{id}/task of a class that cannot start a task answers 400 and
 * creates nothing (#3429). It was a 500, because only a host and a group have
 * createImagePackage(). Every class but those two, on both URL prefixes.
 *
 * A server fault answers 500 with the documented error body, and the error log
 * has its reference (#4571).
 *
 * Drives the real router against a real per-run database.
 *
 * Usage: FOG_TEST_DSN=... php tests/api-task-start-class-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    /**
     * Makes the choice of a storage node fail, when a case asks for it.
     *
     * @return void
     */
    function apiRouteRigHook()
    {
        $fault = (string)getenv('START_FAULT');
        if ('' === $fault) {
            return;
        }
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OPTIMAL_STORAGE_NODE',
            static function () use ($fault) {
                throw 'node' === $fault
                    ? FogTestHarness::callStatic('StorageNode', 'readFailed', [901])
                    : new \Exception('SQLSTATE[HY000]: secret_column');
            }
        );
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task start class: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the route reads.
$pdo->exec("SET SESSION sql_mode = ''");
// A task type with no row is refused to everyone.
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (1, 'Deploy', 'x', 'fog')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (901, 'one')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (901, 'im', 'im')");
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (901, 'sn', 'sn')");
$pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`) VALUES (901, 't', 901, 1, 1)");
$pdo->exec("INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stGroupHostID`, `stTaskTypeID`, `stIsGroup`) VALUES (901, 's', 'C', 901, 1, '0')");
$pdo->exec("INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msInterface`, `msState`, `msNFSGroupID`) VALUES (901, 'm', 51000, 901, 'lo', 1, 1)");
$pdo->exec('INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (901, 901, 1)');
$pdo->exec('INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (901, 901, 1, 901)');
$pdo->exec("INSERT INTO `fileDeleteQueue` (`fdqID`, `fdqPathName`, `fdqPathType`, `fdqState`, `fdqStorageGroupID`) VALUES (901, 'x', 'Image', 1, 1)");

$count = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn();
};
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    foreach (['task', 'scheduledtask', 'multicastsession', 'snapinjob', 'snapintask', 'filedeletequeue'] as $class) {
        $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/$class/901/task", '{"taskTypeID":1}');
        $t->check(
            "$prefix/$class/901/task is 400 with the reason: " . $r['status'] . ' ' . $r['body'],
            400 === $r['status'] && false !== strpos((string)$r['body'], 'Only a host or a group can start a task')
        );
    }
    $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/snapinjob/999/task", '{"taskTypeID":1}');
    $t->check("$prefix a missing row is still 404: " . $r['status'], 404 === $r['status']);
}
$t->check('no call made a task', 1 === $count());

// An All Snapins tasking of a group makes a task for the hosts that have a
// snapin, and names only those: a task with no job would stay queued (#3447).
$pdo->exec("INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`) VALUES (12, 'All Snapins', 'x', 'fog')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (902, 'none'), (903, 'has')");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (901, 'g')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (902, 901), (903, 901)');
$pdo->exec('INSERT INTO `snapinAssoc` (`saHostID`, `saSnapinID`) VALUES (903, 901)');
$r = wsafeRequest(
    __FILE__,
    $db,
    'POST',
    '/fog/api/v1/group/901/task',
    '{"taskTypeID":12,"deploySnapins":true,"wol":0}'
);
$tasked = $pdo->query('SELECT `taskHostID` FROM `tasks` WHERE `taskID` <> 901')->fetchAll(\PDO::FETCH_COLUMN);
$jobs = $pdo->query('SELECT `sjHostID` FROM `snapinJobs` WHERE `sjID` <> 901')->fetchAll(\PDO::FETCH_COLUMN);
$t->check(
    'a group snapin tasking tasks only the host with a snapin: ' . implode(',', $tasked) . ' ' . $r['body'],
    [903] === array_map('intval', $tasked) && [903] === array_map('intval', $jobs)
);
$t->check(
    'and the answer names one task: ' . $r['status'],
    201 === $r['status'] && 1 === count(json_decode((string)$r['body'], true)['tasks'] ?? [])
);

// A server fault while a host task is made.
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (901, 'sg')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`, '
    . "`ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (901, 'n', 901, '1', '1', '127.0.0.1', '/i', '/i', 'u', 'p', 10)"
);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageEnabled`) VALUES (902, 'i2', 'i2', 1, 1, '1')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (902, 901, 1)');
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostPending`) VALUES (904, 'four', 902, '0')");
$before = $count();
foreach (['/fog', '/fog/api/v1'] as $prefix) {
    foreach (['node' => 'Storage node 901 could not be read', 'sql' => 'secret_column'] as $fault => $cause) {
        $r = wsafeRequest(__FILE__, $db, 'POST', "$prefix/host/904/task", '{"taskTypeID":1,"wol":0}', ['START_FAULT' => $fault]);
        $body = (array)json_decode((string)$r['body'], true);
        $keys = array_keys($body);
        sort($keys);
        $t->check(
            "$prefix a server fault ($fault) is 500 with the documented body: " . $r['status'] . ' ' . $r['body'],
            500 === $r['status']
            && ['code', 'detail', 'error', 'instance', 'status', 'title', 'type'] === $keys
            && 'server.internal' === $body['code'] && 500 === $body['status'] && $body['detail'] === $body['error']
            && false === strpos((string)$r['body'], $cause)
        );
        $id = (string)($r['headers']['fog-request-id'] ?? '');
        $t->check(
            "$prefix the log has the reference and the cause ($fault): " . substr((string)$r['log'], 0, 300),
            32 === strlen($id) && 1 === preg_match("/FOG API $id .*" . preg_quote($cause, '/') . '/', (string)$r['log'])
        );
    }
}
$t->check('and no task is made', $before === $count());

$t->finish();
