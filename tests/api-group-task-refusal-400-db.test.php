<?php
/**
 * A group task that the request or the configuration refuses answers 400 with
 * its reason (#4704).
 *
 * Group::createImagePackage() refused with a plain exception, and
 * POST /group/{id}/task answered 500 "An internal error occurred". A server
 * fault still answers 500.
 *
 * Drives the real router against a real per-run database, on the unversioned,
 * v1 and v2 URL prefixes. On v2 a refusal is a 422. The web form's answer is
 * in task-form-server-fault-db.test.php.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/api-group-task-refusal-400-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 * FOG_TEST_SERIAL: the multicast cases take the server-wide port lock.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    /**
     * Moves each host to another storage group, or fails, when a case asks.
     *
     * @return void
     */
    function apiRouteRigHook()
    {
        $hook = (string)getenv('TARGET_HOOK');
        if ('' === $hook) {
            return;
        }
        if ('node' === $hook) {
            FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
                'MASTER_STORAGE_NODE',
                static function () {
                    throw new \Exception('SQLSTATE[HY000]: secret_column');
                }
            );
            return;
        }
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'HOST_NEW_SETTINGS',
            static function ($args) use ($hook) {
                if ('query' === $hook) {
                    // A query that fails, and the request goes on.
                    FogTestHarness::getStatic('FOGBase', 'DB')->query('SELECT `nope` FROM `nope`');
                    return;
                }
                if ('fault' === $hook) {
                    throw new \Exception('SQLSTATE[HY000]: secret_column');
                }
                $args['StorageGroup'] = new \FOG\Items\StorageGroup(2);
            }
        );
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP group task refusal 400: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the route reads.
$pdo->exec("SET SESSION sql_mode = ''");

foreach ([1 => ['Deploy', 'down', ''], 2 => ['Capture', 'up', ''], 8 => ['Multicast', 'down', 'mc=yes']] as $id => list($name, $kind, $args)) {
    $pdo->exec(
        'REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`)'
        . " VALUES ($id, '$name', 'i', '$kind', 'both', '$args')"
    );
}
$pdo->exec("INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'type', 'n')");
$pdo->exec("INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'part', 'all')");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default'), (2, 'other')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1), (2, 'h2', 1)");
$pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', '1'), (2, '00:11:22:33:44:02', '1')");
// Group 1 holds both hosts, group 2 none, group 3 the first.
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'both'), (2, 'empty'), (3, 'one')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1), (1, 3)');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sEnabled`) VALUES (6, 's6', '1')");

// Puts the world back, then runs the statements of the case.
$reset = static function (array $before) use ($pdo) {
    // A case renames a table away to make its read fail.
    foreach (['images', 'groupMembers'] as $table) {
        if ($pdo->query("SHOW TABLES LIKE '{$table}Gone'")->fetchColumn()) {
            $pdo->exec("DROP VIEW IF EXISTS `$table`");
            $pdo->exec("RENAME TABLE `{$table}Gone` TO `$table`");
        }
    }
    foreach ([
        'tasks', 'snapinTasks', 'snapinJobs', 'multicastSessions', 'multicastSessionsAssoc',
        'images', 'imageGroupAssoc', 'nfsGroupMembers'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec('DROP TRIGGER IF EXISTS `refuse`');
    $pdo->exec("DELETE FROM `globalSettings` WHERE `settingKey` = 'FOG_MULTICAST_MAX_SESSIONS'");
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEnabled`) VALUES (1, 'im', 'im', 1, 1, 1, '1')");
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`,'
        . " `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`) VALUES (1, 'n1', 1, '1', '1', '127.0.0.1',"
        . " '/images', '/images', 'u', 'p', 10)"
    );
    foreach ($before as $sql) {
        $pdo->exec($sql);
    }
};
$count = static function ($table) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
};

$busy = 'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`) VALUES';
// name => [group, task type, statements, the reason, TARGET_HOOK]
$refusals = [
    'every host has a task' => [1, 1, ["$busy (901, 't', 1, 1, 1), (902, 't', 2, 1, 1)"], 'No hosts available to task', ''],
    'no host' => [2, 1, [], 'No hosts to task', ''],
    'no image' => [1, 1, ['DELETE FROM `images`'], 'Image is not valid', ''],
    'a disabled image' => [1, 1, ["UPDATE `images` SET `imageEnabled` = '0'"], 'Image is not enabled', ''],
    'no master node' => [1, 1, ['DELETE FROM `nfsGroupMembers`'], 'No master nodes available', ''],
    'a capture of two hosts' => [1, 2, [], 'Capture can only be run on one host at a time', ''],
    'a capture over queued snapins' => [
        3, 2,
        [
            'INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (901, 1, 1)',
            'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (901, 901, 1, 6)'
        ],
        'Host has queued snapins', ''
    ],
    'a second capture of the image' => [
        3, 2,
        [
            "$busy (901, 't', 2, 1, 2)",
            'UPDATE `tasks` SET `taskImageID` = 1'
        ],
        'already has a capture task', ''
    ],
    'no free multicast session' => [
        1, 8,
        [
            "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('FOG_MULTICAST_MAX_SESSIONS', '', '1', 'Multicast')",
            "INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msState`, `msNFSGroupID`) VALUES (901, 'm', 51000, 1, 1, 1)"
        ],
        'multicast task', ''
    ],
    'a multicast to a group without the image' => [
        1, 8, [], 'Image is not replicated to this storage group', 'move'
    ],
];
// The read of the image fails, and no other: the host count of the group also
// joins `images`, and does not read imageEnabled.
$columns = [];
foreach ($pdo->query('SHOW COLUMNS FROM `images`')->fetchAll(\PDO::FETCH_COLUMN) as $column) {
    $columns[] = 'imageEnabled' === $column
        ? '`imageID` + 18446744073709551615 AS `imageEnabled`'
        : "`$column`";
}
$brokenImages = 'CREATE ALGORITHM = MERGE VIEW `images` AS SELECT ' . implode(', ', $columns) . ' FROM `imagesGone`';
// name => [task type, statements, TARGET_HOOK]
$faults = [
    'the task rows are refused' => [
        1,
        [
            'CREATE TRIGGER `refuse` BEFORE INSERT ON `tasks` FOR EACH ROW '
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"
        ],
        ''
    ],
    'a database error in the choice of a target' => [8, [], 'fault'],
    // Each of these reads looks like a refusal when it fails.
    'a failed image read' => [1, ['RENAME TABLE `images` TO `imagesGone`', $brokenImages], ''],
    'a failed member read' => [1, ['RENAME TABLE `groupMembers` TO `groupMembersGone`'], ''],
    'a database error from a master node listener' => [1, [], 'node'],
];
$post = static function ($prefix, $group, $type, $hook, $more = '') use ($db) {
    $v2 = '/fog/api/v2' === $prefix;
    $env = '' === $hook ? [] : ['TARGET_HOOK' => $hook];
    // v2 takes a bearer token over HTTPS, and has its own route and names.
    return wsafeRequest(
        __FILE__,
        $db,
        'POST',
        $v2 ? "$prefix/groups/$group/tasks" : "$prefix/group/$group/task",
        $v2 ? '{"taskTypeId":' . $type . ',"wol":false' . $more . '}' : '{"taskTypeID":' . $type . ',"wol":0}',
        $env + ($v2 ? ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER] : []),
        !$v2
    );
};
foreach (['/fog', '/fog/api/v1', '/fog/api/v2'] as $prefix) {
    $v2 = '/fog/api/v2' === $prefix;
    // A refusal is a 422 on v2, and its reason is the problem's detail.
    $refused = $v2 ? 422 : 400;
    foreach ($refusals as $name => list($group, $type, $before, $reason, $hook)) {
        $reset($before);
        $had = [$count('tasks'), $count('multicastSessions')];
        $r = $post($prefix, $group, $type, $hook);
        $body = json_decode($r['body'], true);
        $t->check(
            "$prefix, $name: $refused (got " . $r['status'] . ' ' . substr($r['body'], 0, 300) . ')',
            $refused === $r['status']
        );
        $t->check(
            "$prefix, $name: the reason",
            false !== strpos((string)($body[$v2 ? 'detail' : 'error'] ?? ''), $reason)
        );
        $t->check("$prefix, $name: nothing made", $had === [$count('tasks'), $count('multicastSessions')]);
    }
    foreach ($faults as $name => list($type, $before, $hook)) {
        $reset($before);
        $r = $post($prefix, 1, $type, $hook);
        $t->check(
            "$prefix, $name: 500 (got " . $r['status'] . ' ' . substr($r['body'], 0, 300) . ')',
            500 === $r['status']
        );
        $t->check(
            "$prefix, $name: the general text, no SQL: " . substr($r['body'], 0, 400),
            0 === strpos((string)(json_decode($r['body'], true)['code'] ?? ''), 'server.')
            && false === strpos($r['body'], 'SQLSTATE')
            && false === strpos($r['body'], 'secret_column')
        );
    }
    // The same with the report of conflicts on: "no hosts" and a conflict come
    // from a read too, so a failed read is not one of them (#4015).
    foreach ($v2 ? $faults : [] as $name => list($type, $before, $hook)) {
        $reset($before);
        $r = $post($prefix, 1, $type, $hook, ',"reportTaskConflicts":true');
        $t->check(
            "$prefix, conflicts reported, $name: 500 (got " . $r['status'] . ' ' . substr($r['body'], 0, 300) . ')',
            500 === $r['status']
        );
    }
    // The lock of another FOG database on this server does not count here.
    $reset([]);
    $pdo->query("SELECT GET_LOCK('fog_mc_port', 5)")->fetchAll();
    $r = $post($prefix, 1, 8, '');
    $pdo->query("SELECT RELEASE_LOCK('fog_mc_port')")->fetchAll();
    $t->check(
        "$prefix, a port lock that is not of this database: the multicast starts (got " . $r['status'] . ' '
        . substr($r['body'], 0, 300) . ')',
        $r['status'] >= 200 && $r['status'] < 300
    );
    // A busy port lock stays a 503 to retry, also after a failed query.
    $reset([]);
    $pdo->query("SELECT GET_LOCK(CONCAT('fog_mc_port_', MD5(DATABASE())), 5)")->fetchAll();
    $r = $post($prefix, 1, 8, 'query');
    $pdo->query("SELECT RELEASE_LOCK(CONCAT('fog_mc_port_', MD5(DATABASE())))")->fetchAll();
    $t->check(
        "$prefix, a busy port lock after a failed query: 503 with Retry-After (got " . $r['status'] . ' '
        . substr($r['body'], 0, 300) . ')',
        503 === $r['status'] && '1' === (string)($r['headers']['retry-after'] ?? '')
        && 'server.busy' === (json_decode($r['body'], true)['code'] ?? '')
    );
    $reset([]);
    $r = $post($prefix, 1, 1, '');
    $t->check(
        "$prefix: the same group task works with nothing in the way: " . $r['status'] . ' ' . substr($r['body'], 0, 300),
        ('/fog' === $prefix ? 200 : 201) === $r['status'] && 2 === $count('tasks')    );
}
$t->finish();
