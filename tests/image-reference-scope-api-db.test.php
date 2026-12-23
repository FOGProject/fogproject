<?php
/**
 * The image a REST body names is checked like the image itself.
 *
 * Core does not limit images; a plugin can (API_SCOPE_WHERE). A create, an
 * edit, a bulk edit or a task that names an image the caller could not open
 * answers 404 and writes nothing, as any other reference field does. An edit
 * that sends the stored image back is not a new reference, and a row that
 * stores such an image stays readable.
 *
 * Each case goes through the real router and a real database. A plugin hook
 * limits user 1 to image 950.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN=... php tests/image-reference-scope-api-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/** A plugin that limits every account to image 950. */
class IrsImageScope
{
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_WHERE' === $event && 'image' === $arguments['classname']) {
            $arguments['where'] = '`images`.`imageID` = 950';
        }
        return $this;
    }

    public function listenerCount($event)
    {
        return 0;
    }

    public function hasListeners($event)
    {
        return $this->listenerCount($event) > 0;
    }
}

/**
 * A plugin that answers OBJECT_SCOPE_CHECK alone, so it lists no ids. It
 * limits every account to image 950 and group 920.
 */
class IrsObjectScope extends IrsImageScope
{
    public function processEvent($event, $arguments = [])
    {
        $only = ['image' => 950, 'group' => 920];
        if ('OBJECT_SCOPE_CHECK' === $event
            && ($only[$arguments['node']] ?? $arguments['id']) !== $arguments['id']
        ) {
            $arguments['allowed'] = false;
        }
        return $this;
    }

    public function listenerCount($event)
    {
        return (int)('OBJECT_SCOPE_CHECK' === $event);
    }
}

/** The master node lookup asks whether the node answers: yes. */
class IrsOnline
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
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        '1' === (string)getenv('IRS_OBJECT_SCOPE') ? new IrsObjectScope() : new IrsImageScope()
    );
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IrsOnline());
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image reference scope API: FOG_TEST_DSN not set\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
// The fixture rows name only the columns the routes read.
$pdo->exec("SET SESSION sql_mode = ''");
foreach ([
    "INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single', 'n')",
    "INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) VALUES (1, 'All', 'all')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (960, 'g'), (961, 'h')",
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmIsMasterNode`, `ngmGroupID`, `ngmHostname`, `ngmIsEnabled`, `ngmMaxClients`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmInterface`) '
        . "VALUES (961, 'n', '1', 960, '127.0.0.1', '1', 10, '/images', '/images', 'fog', 'x', 'lo')",
    "INSERT IGNORE INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3), (4, 'Complete', 4), (5, 'Canceled', 5)",
    "INSERT IGNORE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`, `ttIsAccess`) VALUES (1, 'Deploy', 'i', 'type=down', 'fog', 'both')",
] as $sql) {
    $pdo->exec($sql);
}

/**
 * Puts the rows of one case in place.
 *
 * @param \PDO     $pdo    the connection
 * @param int|null $stored the image every row stores
 *
 * @return void
 */
function irsSeed(\PDO $pdo, $stored)
{
    foreach ([
        'images', 'hosts', 'hostMAC', 'groups', 'groupMembers', 'imageGroupAssoc', 'regProfiles', 'scheduledTasks',
        'multicastSessions', 'multicastSessionsAssoc', 'tasks', 'pxeMenu',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $image = null === $stored ? 'NULL' : (string)$stored;
    foreach ([
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageOSID`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES '
            . "(950, 'mine', 'mine', 1, 1, 1, '1'), (951, 'other', 'other', 1, 1, 1, '1')",
        "INSERT INTO `imageGroupAssoc` (`igaID`, `igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 950, 960, '1'), (2, 951, 960, '1')"
            . (null === $stored ? '' : ", (3, $stored, 961, '0')"),
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`, `hostPending`) VALUES (911, 'irs-1', $image, '0'), (912, 'irs-2', $image, '0')",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (920, 'irs-g'), (921, 'irs-h')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (911, 920), (912, 920)',
        'INSERT INTO `regProfiles` (`rpID`, `rpName`, `rpSlug`, `rpDesc`, `rpMask`, `rpNextNumber`, `rpImageID`)'
            . " VALUES (930, 'irs', 'irs', '', 'IRS-**', 1, $image)",
        'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stTaskTypeID`, `stType`, `stGroupHostID`, `stIsGroup`, `stDateTime`, `stActive`, `stImageID`)'
            . " VALUES (931, 'irs', 1, 'S', 920, '1', 4000000000, '1', $image)",
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msSessClients`, `msInterface`, `msState`, `msNFSGroupID`)'
            . " VALUES (932, 'irs', 51000, " . (int)$stored . ", 2, 'lo', 1, 960)",
        "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskImageID`) VALUES (933, 'irs', 911, 1, 5, $image)",
        'DELETE FROM `globalSettings` WHERE `settingID` IN (935, 936)',
        'INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`) VALUES '
            . "(935, 'FOG_QUICKREG_IMG_ID', '', '" . (string)$stored . "', 'x'), (936, 'FOG_QUICKREG_GROUP_ASSOC', '', '0', 'x')",
    ] as $sql) {
        $pdo->exec($sql);
    }
}

$limited = ['SNAP_PERMS' => 'host.*,group.*,image.*,task.*,tasktype.*,regprofile.*,settings.*,storagegroup.*'];
$one = static function ($sql) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
};
$hosts = 'SELECT `hostImage` FROM `hosts` WHERE `hostID` IN (911, 912) ORDER BY `hostID`';
$new = static function ($table, $column, $id, $known) {
    return "SELECT `$column` FROM `$table` WHERE `$id` NOT IN ($known)";
};

// what => [method, uri, body, the statement that reads what it wrote, what an
// accepted write leaves]. IMG stands for the image. 'join' and 'task' name
// two hosts.
$cases = [
    'host create' => [
        'POST', '/fog/host', ['name' => 'irs-new', 'macs' => ['00:11:22:33:44:55'], 'imageID' => 'IMG'],
        $new('hosts', 'hostImage', 'hostID', '911, 912'), 'IMG'
    ],
    'host create, v1' => [
        'POST', '/fog/api/v1/host', ['name' => 'irs-new', 'macs' => ['00:11:22:33:44:55'], 'imageID' => 'IMG'],
        $new('hosts', 'hostImage', 'hostID', '911, 912'), 'IMG'
    ],
    'host edit' => [
        'PUT', '/fog/host/911', ['imageID' => 'IMG'],
        'SELECT `hostImage` FROM `hosts` WHERE `hostID` = 911', 'IMG'
    ],
    'host edit, v1' => [
        'PATCH', '/fog/api/v1/host/911', ['imageID' => 'IMG'],
        'SELECT `hostImage` FROM `hosts` WHERE `hostID` = 911', 'IMG'
    ],
    'host bulk edit' => ['PUT', '/fog/host/join', ['ids' => [911, 912], 'imageID' => 'IMG'], $hosts, 'IMG,IMG'],
    'group create with hosts' => [
        'POST', '/fog/group', ['name' => 'irs-new', 'hosts' => [911, 912], 'imageID' => 'IMG'], $hosts, 'IMG,IMG'
    ],
    'group edit' => ['PUT', '/fog/group/920', ['imageID' => 'IMG'], $hosts, 'IMG,IMG'],
    'group edit with hosts' => [
        'PUT', '/fog/group/920', ['hosts' => [911, 912], 'imageID' => 'IMG'], $hosts, 'IMG,IMG'
    ],
    'group bulk edit' => ['PUT', '/fog/group/join', ['ids' => [920], 'imageID' => 'IMG'], $hosts, 'IMG,IMG'],
    'group task' => [
        'POST', '/fog/group/920/task', ['taskTypeID' => 1, 'wol' => 0, 'imageID' => 'IMG'],
        $new('tasks', 'taskImageID', 'taskID', '933'), 'IMG,IMG'
    ],
    'image association create' => [
        'POST', '/fog/imageassociation', ['imageID' => 'IMG', 'storagegroupID' => 961],
        $new('imageGroupAssoc', 'igaImageID', 'igaID', '1, 2'), 'IMG'
    ],
    'registration profile create' => [
        'POST', '/fog/regprofile', ['name' => 'irs2', 'slug' => 'irs2', 'mask' => 'IRT-**', 'imageID' => 'IMG'],
        $new('regProfiles', 'rpImageID', 'rpID', '930'), 'IMG'
    ],
    'registration profile edit' => [
        'PUT', '/fog/regprofile/930', ['imageID' => 'IMG'], 'SELECT `rpImageID` FROM `regProfiles`', 'IMG'
    ],
    'scheduled task create' => [
        'POST', '/fog/scheduledtask',
        ['name' => 'irs2', 'type' => 'S', 'taskTypeID' => 1, 'hostID' => 920, 'isGroupTask' => 1, 'scheduleTime' => 4000000000, 'imageID' => 'IMG'],
        $new('scheduledTasks', 'stImageID', 'stID', '931'), 'IMG'
    ],
    'scheduled task edit' => [
        'PUT', '/fog/scheduledtask/931', ['imageID' => 'IMG'], 'SELECT `stImageID` FROM `scheduledTasks`', 'IMG'
    ],
    'multicast session create' => [
        'POST', '/fog/multicastsession',
        ['name' => 'irs2', 'port' => 51010, 'image' => 'IMG', 'interface' => 'lo', 'stateID' => 5, 'storagegroupID' => 960, 'logpath' => 'x'],
        $new('multicastSessions', 'msImage', 'msID', '932'), 'IMG'
    ],
    'multicast session edit' => [
        'PUT', '/fog/multicastsession/932', ['image' => 'IMG'], 'SELECT `msImage` FROM `multicastSessions`', 'IMG'
    ],
    'task edit' => ['PUT', '/fog/task/933', ['imageID' => 'IMG'], 'SELECT `taskImageID` FROM `tasks`', 'IMG'],
    'quick registration image setting' => [
        'PUT', '/fog/setting/935', ['value' => 'IMG'],
        'SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = 935', 'IMG'
    ],
];

$send = static function (array $case, $image, array $env) use ($db) {
    $body = $case[2];
    foreach ($body as $key => $value) {
        if ('IMG' === $value) {
            $body[$key] = $image;
        }
    }
    return wsafeRequest(__FILE__, $db, $case[0], $case[1], (string)json_encode($body), $env);
};
$show = static function (array $r, $got) {
    return "{$r['status']}, stored '$got' " . substr($r['body'], 0, 300);
};
foreach ($cases as $what => $case) {
    irsSeed($pdo, null);
    $before = $one($case[3]);
    $groups = $one('SELECT COUNT(*) FROM `groups`');
    $r = $send($case, 951, $limited);
    $got = $one($case[3]);
    $t->check(
        "$what: an image out of scope is a 404 and writes nothing: " . $show($r, $got),
        404 === $r['status']
        && false !== strpos($r['body'], 'A referenced object does not exist.')
        && $before === $got
        && $groups === $one('SELECT COUNT(*) FROM `groups`')
    );
    foreach (['an image in scope' => [950, $limited], 'a * user, any image' => [951, []]] as $who => list($image, $env)) {
        irsSeed($pdo, null);
        $r = $send($case, $image, $env);
        $got = $one($case[3]);
        $t->check(
            "$what: $who is accepted: " . $show($r, $got),
            $r['status'] < 300 && str_replace('IMG', (string)$image, $case[4]) === $got
        );
    }
}

// The stored image sent back, with another change, is not a new reference.
foreach ([
    'host edit' => ['/fog/host/911', ['imageID' => 951, 'description' => 'changed'], 'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 911'],
    'host bulk edit' => [
        '/fog/host/join', ['ids' => [911, 912], 'imageID' => 951, 'description' => 'changed'],
        'SELECT DISTINCT `hostDesc` FROM `hosts`'
    ],
    'group edit' => [
        '/fog/group/920', ['imageID' => 951, 'description' => 'changed'],
        'SELECT `groupDesc` FROM `groups` WHERE `groupID` = 920'
    ],
    'group bulk edit' => [
        '/fog/group/join', ['ids' => [920], 'imageID' => 951, 'description' => 'changed'],
        'SELECT `groupDesc` FROM `groups` WHERE `groupID` = 920'
    ],
    'registration profile edit' => [
        '/fog/regprofile/930', ['imageID' => 951, 'description' => 'changed'], 'SELECT `rpDesc` FROM `regProfiles`'
    ],
    'scheduled task edit' => ['/fog/scheduledtask/931', ['imageID' => 951, 'name' => 'changed'], 'SELECT `stName` FROM `scheduledTasks`'],
    'multicast session edit' => ['/fog/multicastsession/932', ['image' => 951, 'name' => 'changed'], 'SELECT `msName` FROM `multicastSessions`'],
    'task edit' => ['/fog/task/933', ['imageID' => 951, 'name' => 'changed'], 'SELECT `taskName` FROM `tasks`'],
] as $what => list($uri, $body, $sql)) {
    irsSeed($pdo, 951);
    $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, (string)json_encode($body), $limited);
    $got = $one($sql);
    $t->check("$what: the stored image sent back is accepted: " . $show($r, $got), $r['status'] < 300 && 'changed' === $got);
}

// One host of the group has the image, the other does not: new for one.
irsSeed($pdo, 951);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 950 WHERE `hostID` = 912');
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/group/920', '{"imageID":951}', $limited);
$t->check('group edit: an image new to one host is a 404: ' . $show($r, $one($hosts)), 404 === $r['status'] && '951,950' === $one($hosts));

// No image is always allowed.
foreach ([['/fog/host/911', '{"imageID":0}'], ['/fog/host/911', '{"imageID":""}'], ['/fog/host/911', '{"imageID":null}']] as list($uri, $body)) {
    irsSeed($pdo, 951);
    $r = wsafeRequest(__FILE__, $db, 'PUT', $uri, $body, $limited);
    $t->check("host edit $body: no image is accepted: " . $show($r, ''), $r['status'] < 300);
}

// A row that stores the image stays readable and in the list.
irsSeed($pdo, 951);
foreach (['host/911', 'regprofile/930', 'scheduledtask/931', 'multicastsession/932', 'task/933', 'imageassociation/3'] as $path) {
    $r = wsafeRequest(__FILE__, $db, 'GET', '/fog/' . $path, '', $limited);
    $t->check("GET $path: a row with the image stays readable: {$r['status']}", 200 === $r['status']);
    list($class, $id) = explode('/', $path);
    $r = wsafeRequest(__FILE__, $db, 'GET', "/fog/$class/ids", '', $limited);
    $t->check(
        "GET $class/ids: a row with the image stays in the list: " . substr($r['body'], 0, 200),
        in_array((int)$id, array_map('intval', (array)(json_decode($r['body'], true)['data'] ?? [])), true)
    );
}

// ------------------------------------- a plugin that judges one object only
$object = $limited + ['IRS_OBJECT_SCOPE' => '1'];
foreach ($cases as $what => $case) {
    irsSeed($pdo, null);
    $before = $one($case[3]);
    $r = $send($case, 951, $object);
    $got = $one($case[3]);
    $t->check(
        "OBJECT_SCOPE_CHECK alone, $what: an image out of scope is a 404 and writes nothing: " . $show($r, $got),
        404 === $r['status'] && $before === $got
    );
    irsSeed($pdo, null);
    $r = $send($case, 950, $object);
    $got = $one($case[3]);
    $t->check(
        "OBJECT_SCOPE_CHECK alone, $what: an image in scope is accepted: " . $show($r, $got),
        $r['status'] < 300 && str_replace('IMG', '950', $case[4]) === $got
    );
}
// The value checked must be the value saved, so an id is a whole number.
$plugins = ['API_SCOPE_WHERE' => $limited, 'OBJECT_SCOPE_CHECK alone' => $object];
foreach ($plugins as $plugin => $env) {
    foreach ([
        'host edit' => ['PUT', '/fog/host/911', '{"imageID":950.9}', $hosts],
        'group edit' => ['PUT', '/fog/group/920', '{"imageID":950.9}', $hosts],
        'group task' => [
            'POST', '/fog/group/920/task', '{"taskTypeID":1,"wol":0,"imageID":950.9}',
            'SELECT `taskID` FROM `tasks` WHERE `taskID` <> 933'
        ],
        'image association create' => [
            'POST', '/fog/imageassociation', '{"imageID":"950x","storagegroupID":961}',
            'SELECT `igaID` FROM `imageGroupAssoc`'
        ],
    ] as $what => list($method, $uri, $body, $sql)) {
        irsSeed($pdo, null);
        $before = $one($sql);
        $r = wsafeRequest(__FILE__, $db, $method, $uri, $body, $env);
        $t->check(
            "$plugin, $what $body: a 400 that writes nothing: " . $show($r, $one($sql)),
            400 === $r['status']
            && false !== strpos($r['body'], 'A referenced id must be a whole number.')
            && $before === $one($sql)
        );
    }
}
// Another reference field, with the plugin that lists no ids.
irsSeed($pdo, null);
$r = wsafeRequest(__FILE__, $db, 'POST', '/fog/groupassociation', '{"hostID":911.9,"groupID":920}', $object);
$t->check(
    'OBJECT_SCOPE_CHECK alone, a group association with hostID 911.9 is a 400: ' . $show($r, ''),
    400 === $r['status'] && '2' === $one('SELECT COUNT(*) FROM `groupMembers`')
);

// ----------------------------------- taking an image out of a storage group
$row = 'SELECT CONCAT(`igaImageID`, \'/\', `igaStorageGroupID`) FROM `imageGroupAssoc` WHERE `igaID` = 3';
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (962, 'i')");
foreach ([
    'delete' => ['DELETE', '', ''],
    'move to another storage group' => ['PUT', '{"storagegroupID":962}', 'IMG/962'],
] as $what => list($method, $body, $leaves)) {
    foreach ($plugins as $plugin => $env) {
        irsSeed($pdo, 951);
        $r = wsafeRequest(__FILE__, $db, $method, '/fog/imageassociation/3', $body, $env);
        $t->check(
            "$plugin, image association $what: an image out of scope is a 404 and stays: " . $show($r, $one($row)),
            404 === $r['status'] && '951/961' === $one($row)
        );
    }
    foreach (['an image in scope' => [950, $limited], 'a * user, any image' => [951, []]] as $who => list($image, $env)) {
        irsSeed($pdo, $image);
        $r = wsafeRequest(__FILE__, $db, $method, '/fog/imageassociation/3', $body, $env);
        $t->check(
            "image association $what: $who is accepted: " . $show($r, $one($row)),
            $r['status'] < 300 && str_replace('IMG', (string)$image, $leaves) === $one($row)
        );
    }
}
irsSeed($pdo, 951);
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/imageassociation/3', '{"imageID":950}', $limited);
$t->check(
    'image association: an image out of scope is not replaced: ' . $show($r, $one($row)),
    404 === $r['status'] && '951/961' === $one($row)
);

// ------------------------------------- the primary storage group of an image
// Row 2 is the primary of image 951, row 3 is not; row 1 is image 950.
$row = 'SELECT GROUP_CONCAT(CONCAT(`igaID`, \':\', `igaPrimary`) ORDER BY `igaID`) FROM `imageGroupAssoc`';
foreach ([
    'PUT, set' => ['PUT', '/3', '{"primary":1}'],
    'PUT, clear' => ['PUT', '/2', '{"primary":0}'],
    'PUT, clear with false' => ['PUT', '/2', '{"primary":false}'],
    'PATCH, set' => ['PATCH', '/3', '{"primary":1}'],
    'PATCH, clear' => ['PATCH', '/2', '{"primary":0}'],
    'bulk edit, set' => ['PUT', '/join', '{"ids":[1,3],"primary":1}'],
    'bulk edit, clear' => ['PUT', '/join', '{"ids":[1,2],"primary":0}'],
] as $what => list($method, $path, $body)) {
    foreach ($plugins as $plugin => $env) {
        irsSeed($pdo, 951);
        $r = wsafeRequest(__FILE__, $db, $method, '/fog/imageassociation' . $path, $body, $env);
        $t->check(
            "$plugin, image association primary, $what: an image out of scope is a 404 and stays: " . $show($r, $one($row)),
            404 === $r['status'] && '1:1,2:1,3:0' === $one($row)
        );
    }
    irsSeed($pdo, 951);
    $r = wsafeRequest(__FILE__, $db, $method, '/fog/imageassociation' . $path, $body);
    $t->check(
        "image association primary, $what: a * user is accepted: " . $show($r, $one($row)),
        $r['status'] < 300 && '1:1,2:1,3:0' !== $one($row)
    );
}
foreach (['{"primary":0}' => [1, '1:0,2:1,3:0'], '{"primary":1}' => [3, '1:1,2:1,3:1']] as $body => list($id, $leaves)) {
    irsSeed($pdo, 950);
    $r = wsafeRequest(__FILE__, $db, 'PUT', "/fog/imageassociation/$id", $body, $limited);
    $t->check(
        "image association $body: an image in scope is accepted: " . $show($r, $one($row)),
        $r['status'] < 300 && $leaves === $one($row)
    );
}
// An edit that changes nothing is accepted.
foreach ([
    ['/3', '{"imageID":951,"storagegroupID":961,"primary":0}'],
    ['/3', '{"primary":false}'],
    ['/2', '{"imageID":"951","storagegroupID":"960","primary":true}'],
    ['/join', '{"ids":[2],"primary":1}'],
] as list($path, $body)) {
    irsSeed($pdo, 951);
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/imageassociation' . $path, $body, $limited);
    $t->check(
        "image association $path $body: no change is accepted: " . $show($r, $one($row)),
        $r['status'] < 300 && '1:1,2:1,3:0' === $one($row)
    );
}

// ------------------------------------------- the quick registration group
$row = 'SELECT CONCAT(`settingValue`, \'/\', `settingDesc`) FROM `globalSettings` WHERE `settingID` = 936';
foreach ([
    'a group out of scope' => ['0', '{"value":921}', $object, 404, '0/'],
    'a group in scope' => ['0', '{"value":920}', $object, 200, '920/'],
    'a * user, any group' => ['0', '{"value":921}', ['IRS_OBJECT_SCOPE' => '1'], 200, '921/'],
    'the stored group sent back' => ['921', '{"value":921,"description":"changed"}', $object, 200, '921/changed'],
    'no group' => ['921', '{"value":0}', $object, 200, '0/'],
    'a value that is not a whole number' => ['0', '{"value":920.9}', $object, 400, '0/'],
] as $what => list($stored, $body, $env, $status, $leaves)) {
    irsSeed($pdo, null);
    $pdo->exec("UPDATE `globalSettings` SET `settingValue` = '$stored' WHERE `settingID` = 936");
    $r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/setting/936', $body, $env);
    $t->check(
        "quick registration group setting, $what: " . $show($r, $one($row)),
        $status === $r['status'] && $leaves === $one($row)
    );
}
irsSeed($pdo, null);
$pdo->exec("UPDATE `globalSettings` SET `settingValue` = '921' WHERE `settingID` = 936");
$r = wsafeRequest(__FILE__, $db, 'GET', '/fog/setting/936', '', $object);
$t->check("quick registration group setting: stays readable: {$r['status']}", 200 === $r['status']);

$t->finish();
