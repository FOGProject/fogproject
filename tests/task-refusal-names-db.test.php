<?php
/**
 * The refusal of a task names nothing that the user may not see, and a group
 * gets the 400 that a host gets (#4647).
 *
 * A user can start a task on a host whose image or storage node they may not
 * see. A refusal used to name the image, the node, the storage group or
 * another host anyway. Now one hidden object removes every name, and the text
 * with the names goes to the fault log. The policy Require Verified refused a
 * deploy of a group with 500 and no reason; it answers 400 with the reason.
 *
 * Each case goes through the real router and a real database, on the
 * unversioned API and on v1. A plugin double answers OBJECT_SCOPE_CHECK with
 * no for the objects of TRN_HIDE (node:id, ...), and HOST_NEW_SETTINGS with
 * the storage node TRN_NODE or the storage group TRN_GROUP.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/task-refusal-names-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Router\Route;

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** The plugins of the installation: one hides objects, one picks a target. */
class TrnPlugins
{
    public function processEvent($event, $arguments = [])
    {
        if ('OBJECT_SCOPE_CHECK' === $event
            && in_array($arguments['node'] . ':' . $arguments['id'], explode(',', (string)getenv('TRN_HIDE')), true)
        ) {
            $arguments['allowed'] = false;
        }
        if ('HOST_NEW_SETTINGS' === $event) {
            if ((int)getenv('TRN_NODE') > 0) {
                $arguments['StorageNode'] = new StorageNode((int)getenv('TRN_NODE'));
            }
            if ((int)getenv('TRN_GROUP') > 0) {
                $arguments['StorageGroup'] = new StorageGroup((int)getenv('TRN_GROUP'));
            }
        }
        return $this;
    }

    public function listenerCount($event)
    {
        if ('HOST_NEW_SETTINGS' === $event) {
            return (int)((int)getenv('TRN_NODE') > 0 || (int)getenv('TRN_GROUP') > 0);
        }
        return (int)('OBJECT_SCOPE_CHECK' === $event);
    }

    public function hasListeners($event)
    {
        return $this->listenerCount($event) > 0;
    }
}

/** The master node lookup asks whether the node answers: yes. */
class TrnOnline
{
    public function process($urls, $method = 'GET', $data = null)
    {
        return [];
    }

    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

/** The child calls this before the request runs. */
function apiRouteRigHook()
{
    FogTestHarness::setStatic('FOGBase', 'HookManager', new TrnPlugins());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new TrnOnline());
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task refusal names: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the routes read.
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)",
    'REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES '
        . "(1, 'Deploy', 'i', 'type=down', 'fog', 'both'), (2, 'Capture', 'i', 'type=up', 'fog', 'host'), "
        . "(8, 'Multi-Cast', 'i', 'type=down mc=yes', 'fog', 'both')",
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (950, 'image-red', 'red', 1, 1, 1, '1')",
    "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostPending`) VALUES (911, 'host-one', 950, '0'), (912, 'host-two', 950, '0')",
    "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (911, '00:11:22:33:44:01', '1'), (912, '00:11:22:33:44:02', '1')",
    "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (920, 'both'), (921, 'first')",
    // Host 912 first, so a schedule meets it before the host the user sees.
    'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (912, 920), (911, 920), (911, 921)',
] as $sql) {
    $pdo->exec($sql);
}

/**
 * Puts the rows of one case in place.
 *
 * Storage group 960 holds the image: node 961 is its master, node 962 is not.
 * Storage group 961 has the master 963 and lacks the image.
 *
 * @param \PDO   $pdo    the connection
 * @param string $policy the deploy policy
 * @param array  $more   more statements
 *
 * @return void
 */
function trnSeed(\PDO $pdo, $policy, array $more = [])
{
    foreach (['tasks', 'multicastSessions', 'multicastSessionsAssoc', 'scheduledTasks', 'snapinJobs', 'snapinTasks', 'imageGroupAssoc', 'nfsGroupMembers', 'nfsGroups'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach (array_merge([
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'group-holds'), (961, 'group-lacks')",
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) VALUES '
            . "(961, 'node-master', '1', 960, '192.0.2.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo'), "
            . "(962, 'node-picked', '0', 960, '192.0.2.2', '1', 10, '/images', '/images', 'fog', 'x', 'lo'), "
            . "(963, 'node-other', '1', 961, '192.0.2.3', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
        "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (950, 960, '1')",
        "DELETE FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYDEPLOYPOLICY'",
        "INSERT INTO `globalSettings` (`settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES ('IMAGEVERIFYDEPLOYPOLICY', '', '$policy', 'x')",
    ], $more) as $sql) {
        $pdo->exec($sql);
    }
}

$names = ['image-red', 'node-master', 'node-picked', 'node-other', 'group-holds', 'group-lacks', 'host-one', 'host-two'];
$limited = ['SNAP_PERMS' => 'host.*,group.*,image.*,task.*,scheduledtask.*,tasktype.*,storagegroup.*,storagenode.*'];
$snapin = [
    'INSERT INTO `snapinJobs` (`sjID`, `sjHostID`, `sjStateID`) VALUES (970, 911, 1)',
    'INSERT INTO `snapinTasks` (`stID`, `stJobID`, `stState`, `stSnapinID`) VALUES (971, 970, 1, 1)',
];
$otherCapture = ["INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskImageID`) VALUES (980, 'cap', 912, 2, 1, 950)"];
$otherMaster = [
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`)'
    . " VALUES (964, 'node-second', '1', 960, '192.0.2.4', '1', 10, '/images', '/images', 'fog', 'x', 'lo')"
];
$stored = static function () use ($pdo) {
    return implode('|', array_map(static function ($sql) use ($pdo) {
        return implode(',', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
    }, [
        "SELECT CONCAT(`taskID`, ':', `taskStateID`) FROM `tasks` ORDER BY `taskID`",
        "SELECT CONCAT(`msID`, ':', `msState`) FROM `multicastSessions` ORDER BY `msID`",
        "SELECT CONCAT(`sjID`, ':', `sjStateID`) FROM `snapinJobs` ORDER BY `sjID`",
        "SELECT CONCAT(`stID`, ':', `stState`) FROM `snapinTasks` ORDER BY `stID`",
        "SELECT CONCAT(`stID`, ':', `stName`, ':', `stTaskTypeID`) FROM `scheduledTasks` ORDER BY `stID`",
    ]));
};
// The text the user reads: `error` on the unversioned API, `detail` on v1.
$text = static function (array $r) {
    $body = (array)json_decode($r['body'], true);
    return (string)($body['detail'] ?? $body['error'] ?? '');
};
$show = static function (array $r) {
    return "{$r['status']} " . substr($r['body'], 0, 400);
};
$named = static function ($body) use ($names) {
    return array_values(array_filter($names, static function ($name) use ($body) {
        return false !== strpos($body, $name);
    }));
};

$noCopy = 'Image image-red has no verified copy on any storage node (policy Require Verified)';
$noCopyHidden = 'The image has no verified copy on any storage node (policy Require Verified)';
$master = 'Image image-red on master node node-master is not verified (Not Verified); the multicast session is refused (policy Require Verified)';
$masterHidden = 'The image is not verified on the master node of the storage group; the multicast session is refused (policy Require Verified)';
$whyTwo = '. FOG does not check this image, because the storage group has more than one master node. Keep only one master node.';
$lacks = 'Image is not replicated to this storage group: image-red -> group-lacks';
$lacksHidden = 'The image is not replicated to the storage group that this task would use';
$capture = 'Image image-red already has a capture task (host host-two). Cancel it first.';
$captureHidden = 'The image already has a capture task on another host. That task must end or be canceled first.';

// what => path, task type, policy, plugin, more rows, the text with names, the
// text without, what may be hidden, the status. A 500 sends a general text,
// so there the log tells the text.
/** @var array<string, array<int, mixed>> $cases */
$cases = [
    'host deploy, no verified copy' => ['host/911', 1, 'require', [], $snapin, $noCopy, $noCopyHidden, ['image:950'], 400],
    'group deploy, no verified copy' => ['group/920', 1, 'require', [], $snapin, $noCopy, $noCopyHidden, ['image:950'], 400],
    'host deploy, two masters' => ['host/911', 1, 'require', [], $otherMaster, $noCopy . $whyTwo, $noCopyHidden, ['image:950'], 400],
    'group deploy, two masters' => ['group/920', 1, 'require', [], $otherMaster, $noCopy . $whyTwo, $noCopyHidden, ['image:950'], 400],
    'host deploy to the node of a plugin' => [
        'host/911', 1, 'require', ['TRN_NODE' => '962'], $snapin,
        'Image image-red on node node-picked is not verified (Not Verified); the deploy is refused (policy Require Verified)',
        'The image is not verified on the storage node that this deploy would use; the deploy is refused (policy Require Verified)',
        ['image:950', 'storagenode:962'], 400
    ],
    'host multicast' => ['host/911', 8, 'require', [], $snapin, $master, $masterHidden, ['image:950', 'storagenode:961'], 400],
    'host multicast with a plugin' => [
        'host/911', 8, 'require', ['TRN_NODE' => '962'], $snapin, $master, $masterHidden, ['image:950', 'storagenode:961'], 400
    ],
    'group multicast' => ['group/920', 8, 'require', [], $snapin, $master, $masterHidden, ['image:950', 'storagenode:961'], 400],
    'group multicast with a plugin' => [
        'group/921', 8, 'require', ['TRN_NODE' => '962'], $snapin, "host-one: $master", "host-one: $masterHidden",
        ['image:950', 'storagenode:961'], 400
    ],
    'host deploy to a storage group without the image' => [
        'host/911', 1, 'off', ['TRN_GROUP' => '961'], $snapin, $lacks, $lacksHidden, ['image:950', 'storagegroup:961'], 400
    ],
    'group multicast to a storage group without the image' => [
        'group/921', 8, 'off', ['TRN_GROUP' => '961'], $snapin, "host-one: $lacks", "host-one: $lacksHidden",
        ['image:950', 'storagegroup:961'], 500
    ],
    'host capture' => ['host/911', 2, 'off', [], $otherCapture, $capture, $captureHidden, ['image:950', 'host:912'], 400],
    // A task without a host has no name to hide.
    'host capture, the other task has no host' => [
        'host/911', 2, 'off', [], ['INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskImageID`) VALUES (980, \'cap\', NULL, 2, 1, 950)'],
        'Image image-red already has a capture task (host ). Cancel it first.', $captureHidden, ['image:950'], 400
    ],
    'group capture' => ['group/921', 2, 'off', [], $otherCapture, $capture, $captureHidden, ['image:950', 'host:912'], 500],
];
foreach (['/fog', '/fog/api/v1'] as $base) {
    foreach ($cases as $what => list($path, $type, $policy, $plugin, $rows, $full, $hidden, $hide, $status)) {
        $send = static function (array $env) use ($pdo, $db, $base, $path, $type, $policy, $plugin, $rows, $stored) {
            trnSeed($pdo, $policy, $rows);
            $before = $stored();
            $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$path/task", (string)json_encode(['taskTypeID' => $type, 'wol' => 0]), $env + $plugin);
            return $r + ['same' => $before === $stored()];
        };
        $label = "$base, $what";
        // The name of the group's own host stays, when the user may see it.
        $own = 0 === strpos($hidden, 'host-one: ') ? ['host-one'] : [];
        $fullNames = substr($full, $own ? strlen('host-one: ') : 0);
        foreach ($hide as $object) {
            $r = $send($limited + ['TRN_HIDE' => $object]);
            $t->check("$label, $object hidden: $status, writes nothing and cancels nothing: " . $show($r), $status === $r['status'] && $r['same']);
            $t->check("$label, $object hidden: the log has the text with the names: " . substr($r['log'], 0, 400), false !== strpos($r['log'], $fullNames));
            if (500 === $status) {
                $t->check("$label, $object hidden: a general text: " . $show($r), [] === $named($r['body']) && false === strpos($r['body'], $hidden));
                $t->check("$label, $object hidden: the text without names: " . substr($r['log'], 0, 600), false !== strpos($r['log'], $hidden));
                continue;
            }
            $t->check("$label, $object hidden: the text without names: " . $show($r), $hidden === $text($r));
            $t->check("$label, $object hidden: no name: " . $show($r), $own === $named($r['body']));
        }
        // Storage node 963 and storage group 960 have no part in a text.
        foreach ([
            'a hidden object without a part in it' => $limited + ['TRN_HIDE' => 'storagenode:963,storagegroup:960'],
            'a user with full access' => ['TRN_HIDE' => implode(',', $hide)]
        ] as $who => $env) {
            $r = $send($env);
            $t->check("$label, $who: $status, writes nothing and cancels nothing: " . $show($r), $status === $r['status'] && $r['same']);
            if (500 === $status) {
                $t->check("$label, $who: a general text: " . $show($r), [] === $named($r['body']) && false === strpos($r['body'], $full));
                $t->check("$label, $who: the log has no text without names", false === strpos($r['log'], $hidden) && false !== strpos($r['log'], $full));
                continue;
            }
            $t->check("$label, $who: the text of today: " . $show($r), $full === $text($r));
            $t->check("$label, $who: nothing in the fault log: " . substr($r['log'], 0, 400), false === strpos($r['log'], $fullNames));
        }
        // A host sends a body of its own, on v1 too.
        if (400 === $status && '/fog/api/v1' === $base && 0 === strpos($path, 'group/')) {
            $body = (array)json_decode($r['body'], true);
            $t->check("$label: the v1 body: " . $show($r), 400 === ($body['status'] ?? null) && 'request.invalid' === ($body['code'] ?? null) && $full === ($body['detail'] ?? null));
        }
    }

    // A group task that fails for another reason stays a 500.
    trnSeed($pdo, 'require');
    $pdo->exec("UPDATE `images` SET `imageEnabled` = '0'");
    $r = wsafeRequest(__FILE__, $db, 'POST', "$base/group/920/task", '{"taskTypeID":1,"wol":0}', $limited);
    $pdo->exec("UPDATE `images` SET `imageEnabled` = '1'");
    $t->check("$base, group deploy of a disabled image: a 500 with a general text: " . $show($r), 500 === $r['status'] && false === strpos($r['body'], 'not enabled'));

    // Off and Warn refuse nothing.
    foreach (['off', 'warn'] as $policy) {
        foreach (['group/920' => 1, 'group/921' => 8] as $path => $type) {
            trnSeed($pdo, $policy);
            $r = wsafeRequest(__FILE__, $db, 'POST', "$base/$path/task", (string)json_encode(['taskTypeID' => $type, 'wol' => 0]), $limited + ['TRN_HIDE' => 'image:950,storagenode:961']);
            $made = (int)$pdo->query('SELECT COUNT(*) FROM `tasks`')->fetchColumn();
            $t->check("$base, $path, task type $type, policy $policy: the tasks are made, got $made: " . $show($r), $r['status'] < 300 && (1 === $type ? 2 : 1) === $made);
        }
    }

    // A scheduled group multicast asks for every member before the scope check.
    $schedule = ['name' => 'new', 'type' => 'S', 'taskTypeID' => 8, 'hostID' => 920, 'isGroupTask' => 1, 'scheduleTime' => 4000000000, 'isActive' => 1];
    $row = ["INSERT INTO `scheduledTasks` (`stID`, `stName`, `stTaskTypeID`, `stType`, `stGroupHostID`, `stIsGroup`, `stDateTime`, `stActive`) VALUES (931, 'old', 1, 'S', 920, '1', 4000000000, '1')"];
    foreach ([
        'create' => ['POST', 'scheduledtask', $schedule],
        'edit' => ['PUT', 'scheduledtask/931', ['taskTypeID' => 8]],
        'bulk edit' => ['PUT', 'scheduledtask/join', ['ids' => [931], 'taskTypeID' => 8]],
    ] as $what => list($method, $path, $body)) {
        foreach ([
            'policy' => ['require', ['TRN_NODE' => '962'], $master],
            'storage group without the image' => ['off', ['TRN_GROUP' => '961'], $lacks],
        ] as $why => list($policy, $plugin, $reason)) {
            foreach (['host:912' => false, '' => true] as $object => $sees) {
                trnSeed($pdo, $policy, $row);
                $before = $stored();
                $r = wsafeRequest(__FILE__, $db, $method, "$base/$path", (string)json_encode($body), $limited + $plugin + ['TRN_HIDE' => $object]);
                $label = "$base, scheduled group multicast $what, $why, " . ($sees ? 'every member visible' : 'a hidden member');
                $t->check("$label: refused as today, writes nothing: " . $show($r), ('/fog' === $base ? 406 : 422) === $r['status'] && $before === $stored());
                $t->check("$label: the text: " . $show($r), ($sees ? "host-two: $reason" : $reason) === $text($r));
                $t->check("$label: the name in the answer: " . $show($r), $sees === (false !== strpos($r['body'], 'host-two')));
                $t->check("$label: the name in the log: " . substr($r['log'], 0, 400), $sees === (false === strpos($r['log'], "host-two: $reason")));
            }
        }
    }
}

// ------------------------------------------------ a request with no user
FogTestHarness::boot('task-refusal-names-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
$bound->exec("SET SESSION sql_mode = ''");
efdBind($bound, $db);
// efdBind() signs in a user with full access.
FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(0));
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
apiRouteRigHook();
putenv('TRN_HIDE=image:950');
trnSeed($pdo, 'require');
$log = tempnam(sys_get_temp_dir(), 'trn');
ini_set('error_log', $log);
$deploy = Route::getItem('tasktype', 1);
$refused = static function () use ($deploy, $log) {
    file_put_contents($log, '');
    try {
        (new Host(911))->createImagePackage($deploy, 'Task');
    } catch (\Exception $e) {
        return [$e->getMessage(), (string)file_get_contents($log)];
    }
    return ['', ''];
};
list($got) = $refused();
$t->check("no user, and no machine request: the text without names, got '$got'", $noCopyHidden === $got);
define('FOG_MACHINE_REQUEST', true);
list($got, $logged) = $refused();
$t->check("a machine request with no user: the text of today, got '$got'", $noCopy === $got && false === strpos($logged, $noCopy));
unlink($log);

$t->finish();
