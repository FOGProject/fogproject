<?php
/**
 * The image a form names is checked like the image itself.
 *
 * Core does not limit images; a plugin can (API_SCOPE_WHERE). A page that
 * stores a posted image, or starts a task with it, answers 403 and writes
 * nothing when the user could not open that image, as it does for a host out
 * of scope. The stored image sent back is accepted.
 *
 * Each case posts to the real page method, on a real database. A plugin hook
 * limits the user to image 1. The refusal ends the request, so every post
 * runs in a child process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * It makes its own scratch database, fog_editfield_imageref_<pid>.
 * FOG_TEST_SERIAL: the multicast cases take the server-wide port lock.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-reference-scope-pages-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Pages\FOGConfigurationPage;
use FOG\Pages\GroupManagement;
use FOG\Pages\HostManagement;
use FOG\Pages\ImageManagement;
use FOG\Pages\RegProfileManagement;
use FOG\Pages\RemoteServerManagement;
use FOG\Pages\StorageGroupManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image reference scope pages: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

/** A plugin that limits every account to image 1 and group 1. */
class IrpImageScope
{
    public function processEvent($event, $arguments = [])
    {
        if ('API_SCOPE_WHERE' === $event && 'image' === $arguments['classname']) {
            $arguments['where'] = '`images`.`imageID` = 1';
        }
        if ('API_SCOPE_WHERE' === $event && 'group' === $arguments['classname']) {
            $arguments['where'] = '`groups`.`groupID` = 1';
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
 * A plugin that answers OBJECT_SCOPE_CHECK alone, with the same limit for
 * images and groups.
 */
class IrpObjectScope extends IrpImageScope
{
    public function processEvent($event, $arguments = [])
    {
        if ('OBJECT_SCOPE_CHECK' === $event
            && in_array($arguments['node'], ['image', 'group'], true)
            && 1 !== $arguments['id']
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
class IrpOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}

/**
 * One post to one page method, in the child process.
 *
 * @param string $database the scratch database
 * @param array  $case     node, tab, method, type, id, perms, post; object
 *                         for the plugin that lists no ids; args to call a
 *                         method that returns markup
 *
 * @return void prints 'IRP:' and the answer as JSON
 */
function irpChild($database, array $case)
{
    FogTestHarness::boot('image-reference-scope-pages');
    $user = getenv('FOG_TEST_USER');
    $pass = getenv('FOG_TEST_PASS');
    $pdo = new \PDO(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $database,
        false === $user ? 'root' : $user,
        false === $pass ? '' : $pass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
    );
    $pdo->exec("SET SESSION sql_mode = ''");
    efdBind($pdo, $database);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $case['perms']]);
    FogTestHarness::setStatic(
        'FOGBase',
        'HookManager',
        empty($case['object']) ? new IrpImageScope() : new IrpObjectScope()
    );
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IrpOnline());
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
    $_SERVER['REQUEST_METHOD'] = 'POST';
    // FOGPage and some tab handlers call FOGBase::checkAuthAndCSRF(), which
    // the page stub does not reach.
    $_SESSION['_csrf_token'] = 'irp-token';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'irp-token';
    // The page stubs, after the boot: their parents need the autoloader.
    $pages = [
        'host' => static function () {
            return new class extends HostManagement {
                use EfdPageStub;
            };
        },
        'group' => static function () {
            return new class extends GroupManagement {
                use EfdPageStub;
            };
        },
        'image' => static function () {
            return new class extends ImageManagement {
                use EfdPageStub;
            };
        },
        'regprofile' => static function () {
            return new class extends RegProfileManagement {
                use EfdPageStub;
            };
        },
        'storagegroup' => static function () {
            return new class extends StorageGroupManagement {
                use EfdPageStub;
            };
        },
        'about' => static function () {
            return new class extends FOGConfigurationPage {
                use EfdPageStub;
            };
        },
        'remoteserver' => static function () {
            // This page answers inside its own catch of \Exception, so the
            // stub ends the child instead of throwing.
            return new class extends RemoteServerManagement {
                public static function checkAuthAndCSRF()
                {
                }
                protected static function jsonSend($code, $body)
                {
                    http_response_code((int)$code);
                    echo $body;
                    exit(0);
                }
            };
        },
    ];
    efdRequest($case['node'], $case['tab'], $case['post']);
    $GLOBALS['filter_input_array_fixture'] = $case['post'];
    // The router calls <sub>Post() for a POST.
    $GLOBALS['sub'] = (string)preg_replace('/(Multi)?Post$/', '', $case['method']);
    $GLOBALS['type'] = $case['type'];
    $GLOBALS['id'] = $case['id'];
    if ($case['id'] < 1) {
        unset($GLOBALS['id']);
    }
    $page = $pages[$case['node']]();
    // A refusal prints its body and exits, so the answer is read here.
    ob_start();
    register_shutdown_function(static function () {
        $out = (string)ob_get_clean();
        echo 'IRP:' . json_encode(['status' => (int)http_response_code(), 'body' => $out]);
    });
    if (isset($case['args'])) {
        http_response_code(200);
        // The class that declares it: a private method is not inherited.
        $method = new \ReflectionMethod(get_parent_class($page), $case['method']);
        $method->setAccessible(true);
        echo $method->invokeArgs($page, $case['args']);
        return;
    }
    try {
        $page->{$case['method']}();
    } catch (EfdSent $e) {
        http_response_code((int)$e->status);
        echo json_encode($e->body);
    }
}

if ('--child' === ($argv[1] ?? '')) {
    irpChild($argv[2], (array)json_decode($argv[3], true));
    exit(0);
}

$pdo = efdBoot('imageref');
$t = new FogChecks();
// The seed rows name only the columns the pages read.
$pdo->exec("SET SESSION sql_mode = ''");
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'irp', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`) '
    . "VALUES (1, 'irp', 'all')"
);
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'irp')");
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttInitrd`, `ttKernelArgs`, `ttKernel`, `ttIsAdvanced`) VALUES '
    . "(1, 'Deploy', 'i', 'down', 'both', '', 'type=down', '', '0'),"
    . " (8, 'Multicast', 'i', 'down', 'both', '', 'type=down mc=yes', '', '0')"
);

/**
 * Puts the rows of one case in place.
 *
 * @param \PDO     $pdo    the connection
 * @param int|null $stored the image the hosts and the profile store
 *
 * @return void
 */
function irpSeed(\PDO $pdo, $stored)
{
    foreach ([
        'images', 'imageGroupAssoc', 'hosts', 'hostMAC', 'groups', 'groupMembers', 'nfsGroups', 'nfsGroupMembers',
        'regProfiles', 'pxeMenu', 'tasks', 'scheduledTasks', 'multicastSessions', 'multicastSessionsAssoc',
        'remoteServers', 'remoteImages', 'globalSettings',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $image = null === $stored ? 'NULL' : (string)$stored;
    foreach ([
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEnabled`) VALUES '
            . "(1, 'irp-mine', 'mine', 1, 1, 1, '1'), (2, 'irp-other', 'other', 1, 1, 1, '1')",
        "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'irp-empty'), (2, 'irp-store')",
        "INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 2, '1'), (2, 2, '1')",
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`, `ngmRootPath`, `ngmFTPPath`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmInterface`) '
            . "VALUES (1, 'irp', 2, '1', '1', '192.0.2.1', '/images', '/images', 'fog', 'x', 10, 'lo')",
        "INSERT INTO `hosts` (`hostID`, `hostName`, `hostDesc`, `hostImage`, `hostPending`) VALUES (1, 'irp-1', 'd', $image, '0'), (2, 'irp-2', 'd', $image, '0')",
        "INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES (1, '00:11:22:33:44:01', '1'), (2, '00:11:22:33:44:02', '1')",
        "INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'irp'), (2, 'irp-g2')",
        'INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 1)',
        'INSERT INTO `regProfiles` (`rpID`, `rpName`, `rpSlug`, `rpDesc`, `rpMask`, `rpNextNumber`, `rpImageID`)'
            . " VALUES (1, 'irp', 'irp', 'd', 'IRP-**', 1, $image)",
        "INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`) VALUES (1, 'irp', 'https://src.example.test/fog')",
        'INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riRemoteName`, `riLocalImageID`, `riState`)'
            . " VALUES (1, 1, 11, 'irp-a', 1, 'idle'), (2, 1, 12, 'irp-b', 2, 'idle')",
        'INSERT INTO `globalSettings` (`settingID`, `settingKey`, `settingDesc`, `settingValue`, `settingCategory`)'
            . " VALUES (1, 'FOG_QUICKREG_IMG_ID', '', '" . (string)$stored . "', 'x'), (2, 'FOG_QUICKREG_GROUP_ASSOC', '', '" . (string)$stored . "', 'x')",
    ] as $sql) {
        $pdo->exec($sql);
    }
}

$one = static function ($sql) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN)));
};
$post = static function (array $case, $image, array $perms) use ($database) {
    array_walk_recursive($case, static function (&$value) use ($image) {
        $value = 'IMG' === $value ? (string)$image : $value;
    });
    $case += ['tab' => '', 'type' => 1, 'id' => 0, 'perms' => $perms];
    $errFile = (string)tempnam(sys_get_temp_dir(), 'fog-irp-err-');
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--child', $database, (string)json_encode($case)],
        [1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes
    );
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    unlink($errFile);
    $answer = json_decode((string)substr((string)strstr($out, 'IRP:'), 4), true);
    // No status: the page ended on its own, so show what it printed.
    return !empty($answer['status']) ? $answer : ['status' => 0, 'body' => substr($out . $err, -600)];
};

$limited = ['host.*', 'group.*', 'image.*', 'task.*', 'tasktype.*', 'regprofile.*', 'storagegroup.*', 'settings.*', 'remoteserver.*'];
$hosts = 'SELECT `hostImage` FROM `hosts` WHERE `hostID` IN (1, 2) ORDER BY `hostID`';
$tasks = 'SELECT `taskImageID` FROM `tasks`';
$sessions = 'SELECT `msImage` FROM `multicastSessions`';
$profile = [
    'regprofile' => 'irp', 'slug' => 'irp', 'description' => 'changed', 'mask' => 'IRP-**',
    'nextnumber' => '1', 'nextnumbershown' => '1', 'imageID' => 'IMG', 'enabled' => 'on',
];
$general = ['host' => 'irp-1', 'description' => 'changed', 'image' => 'IMG'];
$mass = ['hosts' => ['1', '2'], 'action' => ['image' => 'set'], 'value' => ['image' => 'IMG']];

// what => [the request, the statement that reads what it wrote, what an
// accepted post leaves]. IMG stands for the image.
$cases = [
    'group deploy' => [
        ['node' => 'group', 'method' => 'deployPost', 'id' => 1, 'post' => ['scheduleType' => 'instant', 'image' => 'IMG']],
        $tasks, 'IMG,IMG'
    ],
    'group multicast' => [
        ['node' => 'group', 'method' => 'deployPost', 'id' => 1, 'type' => 8, 'post' => ['scheduleType' => 'instant', 'image' => 'IMG']],
        $sessions, 'IMG'
    ],
    'group deploy, scheduled' => [
        [
            'node' => 'group', 'method' => 'deployPost', 'id' => 1,
            'post' => ['scheduleType' => 'single', 'scheduleSingleTime' => '2099-01-01 00:00:00', 'image' => 'IMG'],
        ],
        'SELECT `stImageID` FROM `scheduledTasks`', 'IMG'
    ],
    'host list multicast' => [
        ['node' => 'host', 'method' => 'deployMultiPost', 'type' => 8, 'post' => ['hosts' => ['1', '2'], 'image' => 'IMG']],
        $sessions, 'IMG'
    ],
    'host create' => [
        ['node' => 'host', 'method' => 'addPost', 'post' => ['host' => 'irp-new', 'mac' => '00:11:22:33:44:55', 'image' => 'IMG']],
        'SELECT `hostImage` FROM `hosts` WHERE `hostID` NOT IN (1, 2)', 'IMG'
    ],
    'host General tab' => [
        ['node' => 'host', 'method' => 'editPost', 'tab' => 'host-general', 'id' => 1, 'post' => $general],
        'SELECT `hostImage` FROM `hosts` WHERE `hostID` = 1', 'IMG'
    ],
    'host mass edit' => [['node' => 'host', 'method' => 'massEditPost', 'post' => $mass], $hosts, 'IMG,IMG'],
    'multicast session form' => [
        [
            'node' => 'image', 'method' => 'multicastPost', 'tab' => 'session-create',
            'post' => ['sessionname' => 'irp', 'sessioncount' => '2', 'sessiontimeout' => '1', 'image' => 'IMG'],
        ],
        $sessions, 'IMG'
    ],
    'registration profile create' => [
        ['node' => 'regprofile', 'method' => 'addPost', 'post' => ['regprofile' => 'irp2', 'slug' => 'irp2'] + $profile],
        'SELECT `rpImageID` FROM `regProfiles` WHERE `rpID` <> 1', 'IMG'
    ],
    'registration profile edit' => [
        ['node' => 'regprofile', 'method' => 'editPost', 'tab' => 'regprofile-general', 'id' => 1, 'post' => $profile],
        'SELECT `rpImageID` FROM `regProfiles` WHERE `rpID` = 1', 'IMG'
    ],
    'storage group, add images' => [
        [
            'node' => 'storagegroup', 'method' => 'editPost', 'tab' => 'storagegroup-image', 'id' => 1,
            'post' => ['confirmadd' => '1', 'additems' => ['IMG']],
        ],
        'SELECT `igaImageID` FROM `imageGroupAssoc` WHERE `igaStorageGroupID` = 1', 'IMG'
    ],
    'storage group, make primary' => [
        [
            'node' => 'storagegroup', 'method' => 'editPost', 'tab' => 'storagegroup-image', 'id' => 1,
            'post' => ['confirmaddprimary' => '1', 'additems' => ['IMG']],
        ],
        "SELECT `igaImageID` FROM `imageGroupAssoc` WHERE `igaStorageGroupID` = 1 AND `igaPrimary` = '1'", 'IMG'
    ],
];
foreach ($cases as $what => list($case, $sql, $leaves)) {
    irpSeed($pdo, null);
    $before = $one($sql);
    $r = $post($case, 2, $limited);
    $got = $one($sql);
    $t->check(
        "$what: an image out of scope is a 403 and writes nothing: {$r['status']}, stored '$got' " . substr($r['body'], 0, 300),
        403 === $r['status']
        && false !== strpos($r['body'], 'You do not have permission to perform this action.')
        && $before === $got
    );
    foreach (['an image in scope' => [1, $limited], 'a * user, any image' => [2, ['*']]] as $who => list($image, $perms)) {
        irpSeed($pdo, null);
        $r = $post($case, $image, $perms);
        $got = $one($sql);
        $t->check(
            "$what: $who is accepted: {$r['status']}, stored '$got' " . substr($r['body'], 0, 600),
            $r['status'] >= 200 && $r['status'] < 300 && str_replace('IMG', (string)$image, $leaves) === $got
        );
    }
}

// The stored image sent back, with another change, is accepted.
$mass['action']['description'] = 'set';
$mass['value']['description'] = 'changed';
foreach ([
    'host General tab' => [
        ['node' => 'host', 'method' => 'editPost', 'tab' => 'host-general', 'id' => 1, 'post' => $general],
        'SELECT `hostDesc` FROM `hosts` WHERE `hostID` = 1', 'changed'
    ],
    'host mass edit' => [['node' => 'host', 'method' => 'massEditPost', 'post' => $mass], $hosts, '2,2'],
    'registration profile edit' => [
        ['node' => 'regprofile', 'method' => 'editPost', 'tab' => 'regprofile-general', 'id' => 1, 'post' => $profile],
        'SELECT `rpDesc` FROM `regProfiles`', 'changed'
    ],
] as $what => list($case, $sql, $leaves)) {
    irpSeed($pdo, 2);
    $r = $post($case, 2, $limited);
    $got = $one($sql);
    $t->check(
        "$what: the stored image sent back is accepted: {$r['status']}, '$got' " . substr($r['body'], 0, 300),
        $r['status'] >= 200 && $r['status'] < 300 && $leaves === $got
    );
}

// An old generation of the host's own image: refused when the user may not
// see the image, as on the host list. The current one still deploys.
$archive = static function ($choice) {
    return [
        'node' => 'host', 'method' => 'deployPost', 'id' => 1,
        'post' => ['scheduleType' => 'instant', 'archiveGeneration' => $choice, 'archiveImageID' => 'IMG'],
    ];
};
foreach ([
    'an old generation of a hidden image' => [2, 'archive:1', true, ''],
    'an old generation of an image in scope' => [1, 'archive:1', false, null],
    'the current generation of a hidden image' => [2, 'current', false, '1'],
] as $what => list($image, $choice, $refused, $count)) {
    irpSeed($pdo, $image);
    $r = $post($archive($choice), $image, $limited);
    $got = $one('SELECT `taskHostID` FROM `tasks`');
    $t->check(
        "host deploy, $what: {$r['status']}, tasks of host '$got' " . substr($r['body'], 0, 300),
        $refused === (403 === $r['status']) && 0 !== $r['status'] && (null === $count || $count === $got)
    );
}

// One selected host has the image, the other does not: new for one.
irpSeed($pdo, 2);
$pdo->exec('UPDATE `hosts` SET `hostImage` = 1 WHERE `hostID` = 2');
$r = $post(['node' => 'host', 'method' => 'massEditPost', 'post' => $mass], 2, $limited);
$t->check("host mass edit: an image new to one host is a 403: {$r['status']} {$one($hosts)}", 403 === $r['status'] && '2,1' === $one($hosts));

// No image is always allowed.
irpSeed($pdo, 2);
$r = $post(
    ['node' => 'host', 'method' => 'editPost', 'tab' => 'host-general', 'id' => 1, 'post' => ['image' => ''] + $general],
    0,
    $limited
);
$got = $one('SELECT COALESCE(`hostImage`, 0) FROM `hosts` WHERE `hostID` = 1');
$t->check("host General tab: no image is accepted: {$r['status']}, '$got' {$r['body']}", 202 === $r['status'] && '0' === $got);

// A plugin that answers OBJECT_SCOPE_CHECK alone refuses the same posts.
foreach ($cases as $what => list($case, $sql, $leaves)) {
    foreach ([2 => 403, 1 => 0] as $image => $refused) {
        irpSeed($pdo, null);
        $before = $one($sql);
        $r = $post(['object' => 1] + $case, $image, $limited);
        $got = $one($sql);
        $t->check(
            "OBJECT_SCOPE_CHECK alone, $what, image $image: {$r['status']}, stored '$got' " . substr($r['body'], 0, 300),
            $refused
                ? $refused === $r['status'] && $before === $got
                : $r['status'] >= 200 && $r['status'] < 300 && str_replace('IMG', '1', $leaves) === $got
        );
    }
}

// Taking images out of a storage group.
$case = [
    'node' => 'storagegroup', 'method' => 'editPost', 'tab' => 'storagegroup-image', 'id' => 2,
    'post' => ['confirmdel' => '1', 'remitems' => ['IMG']],
];
$row = 'SELECT `igaImageID` FROM `imageGroupAssoc` WHERE `igaStorageGroupID` = 2 ORDER BY `igaImageID`';
foreach ([
    'an image out of scope' => [2, $limited, 403, '1,2'],
    'an image in scope' => [1, $limited, 202, '2'],
    'a * user, any image' => [2, ['*'], 202, '1'],
] as $who => list($image, $perms, $status, $leaves)) {
    irpSeed($pdo, null);
    $r = $post($case, $image, $perms);
    $t->check(
        "storage group, remove images, $who: {$r['status']}, left '{$one($row)}' " . substr($r['body'], 0, 300),
        $status === $r['status'] && $leaves === $one($row)
    );
}

// The primary storage group of images this group already holds.
$row = 'SELECT GROUP_CONCAT(CONCAT(`igaImageID`, \':\', `igaPrimary`) ORDER BY `igaImageID`) FROM `imageGroupAssoc`';
foreach ([
    'make primary' => ['confirmaddprimary', 'additems', 0, '1:0,2:0', '1:1,2:0', '1:0,2:1'],
    'unset primary' => ['confirmdelprimary', 'remitems', 1, '1:1,2:1', '1:0,2:1', '1:1,2:0'],
] as $what => list($button, $list, $primary, $before, $one1, $one2)) {
    $case = [
        'node' => 'storagegroup', 'method' => 'editPost', 'tab' => 'storagegroup-image', 'id' => 2,
        'post' => [$button => '1', $list => ['IMG']],
    ];
    foreach ([
        'an image out of scope' => [2, $limited, [], 403, $before],
        'an image out of scope, OBJECT_SCOPE_CHECK alone' => [2, $limited, ['object' => 1], 403, $before],
        'an image in scope' => [1, $limited, [], 202, $one1],
        'a * user, any image' => [2, ['*'], [], 202, $one2],
    ] as $who => list($image, $perms, $plugin, $status, $leaves)) {
        irpSeed($pdo, null);
        $pdo->exec("UPDATE `imageGroupAssoc` SET `igaPrimary` = '$primary'");
        $r = $post($plugin + $case, $image, $perms);
        $t->check(
            "storage group, $what, $who: {$r['status']}, left '{$one($row)}' " . substr($r['body'], 0, 300),
            $status === $r['status'] && $leaves === $one($row)
        );
    }
}

// The actions on a linked image. An accepted accept is a 409 here: the image
// has no verified file list.
$row = 'SELECT CONCAT_WS(\'/\', `riID`, `riAuto`, `riPullRequested`, `riState`) FROM `remoteImages` ORDER BY `riID`';
foreach (['pullnowPost' => 202, 'setautoPost' => 202, 'acceptPost' => 409, 'unlinkPost' => 202] as $method => $status) {
    foreach ([
        'an image out of scope' => [2, $limited, 403],
        'an image in scope' => [1, $limited, $status],
        'a * user, any image' => [2, ['*'], $status],
    ] as $who => list($link, $perms, $expected)) {
        irpSeed($pdo, null);
        if ('acceptPost' === $method) {
            $pdo->exec("UPDATE `remoteImages` SET `riState` = 'conflict', `riLastSuccess` = '2026-01-01 00:00:00'");
        }
        $before = $one($row);
        $r = $post(
            ['node' => 'remoteserver', 'method' => $method, 'post' => ['link' => 'IMG', 'auto' => '1']],
            $link,
            $perms
        );
        $t->check(
            "linked image, $method, $who: {$r['status']}, '{$one($row)}' " . substr($r['body'], 0, 300),
            $expected === $r['status'] && (202 === $expected) === ($before !== $one($row))
        );
    }
}

// A form keeps a stored image the user may not see, and does not name it.
$setting = [
    'settingID' => 1, 'settingKey' => 'FOG_QUICKREG_IMG_ID', 'settingValue' => 'IMG', 'settingCategory' => 'x',
    'settingDesc' => '',
];
foreach ([
    'host General tab' => ['node' => 'host', 'method' => 'hostGeneral', 'tab' => 'host-general', 'id' => 1, 'args' => [], 'post' => []],
    'registration profile' => [
        'node' => 'regprofile', 'method' => 'regprofileGeneral', 'tab' => 'regprofile-general', 'id' => 1, 'args' => [], 'post' => [],
    ],
    'quick registration image setting' => [
        'node' => 'about', 'method' => '_renderSettingInput', 'args' => [$setting, [], [], true], 'post' => [],
    ],
] as $what => $case) {
    foreach ([
        'an image out of scope' => [2, $limited, 'Image 2 (not visible to you)', false],
        'an image in scope' => [1, $limited, 'irp-mine - (1)', false],
        'a * user, any image' => [2, ['*'], null, true],
    ] as $who => list($image, $perms, $text, $named)) {
        irpSeed($pdo, $image);
        $r = $post($case, $image, $perms);
        preg_match('/<option value="(\d+)" selected[^>]*>([^<]*)</', $r['body'], $m);
        $t->check(
            "$what form, $who stays selected: " . json_encode(array_slice($m, 1)) . ' ' . (200 === $r['status'] ? '' : $r['body']),
            (string)$image === ($m[1] ?? '')
            && (null === $text || $text === $m[2])
            && ($named || false === strpos($r['body'], 'irp-other'))
        );
    }
}
// The group select of the settings page, the same.
$setting = [
    'settingID' => 2, 'settingKey' => 'FOG_QUICKREG_GROUP_ASSOC', 'settingValue' => 'IMG', 'settingCategory' => 'x',
    'settingDesc' => '',
];
foreach ([
    'a group out of scope' => [2, $limited, '2', 'Group 2 (not visible to you)', false],
    'a group in scope' => [1, $limited, '1', 'irp - (1)', false],
    'a * user, any group' => [2, ['*'], '2', null, true],
    'no group' => [0, $limited, '', null, false],
] as $who => list($group, $perms, $selected, $text, $named)) {
    irpSeed($pdo, $group);
    $r = $post(['node' => 'about', 'method' => '_renderSettingInput', 'args' => [$setting, [], [], true], 'post' => []], $group, $perms);
    preg_match('/<option value="(\d+)" selected[^>]*>([^<]*)</', $r['body'], $m);
    $t->check(
        "quick registration group setting form, $who: " . json_encode(array_slice($m, 1)) . ' ' . (200 === $r['status'] ? '' : $r['body']),
        200 === $r['status']
        && $selected === ($m[1] ?? '')
        && (null === $text || $text === $m[2])
        && $named === (false !== strpos($r['body'], 'irp-g2'))
    );
}
// The OS name beside the image setting.
$setting = [
    'settingID' => 3, 'settingKey' => 'FOG_QUICKREG_OS_ID', 'settingValue' => '', 'settingCategory' => 'x', 'settingDesc' => '',
];
foreach ([
    'an image out of scope' => [2, $limited, [], 'No image specified'],
    'an image out of scope, OBJECT_SCOPE_CHECK alone' => [2, $limited, ['object' => 1], 'No image specified'],
    'an image in scope' => [1, $limited, [], 'irp'],
    'a * user, any image' => [2, ['*'], [], 'irp'],
] as $who => list($image, $perms, $plugin, $text)) {
    irpSeed($pdo, $image);
    $r = $post(['node' => 'about', 'method' => '_renderSettingInput', 'args' => [$setting, [], [], true], 'post' => []] + $plugin, $image, $perms);
    $t->check(
        "quick registration OS name, $who: " . substr($r['body'], 0, 300),
        200 === $r['status'] && false !== strpos($r['body'], ">$text</p>")
    );
}
// No stored image: nothing is selected.
irpSeed($pdo, null);
$r = $post(
    ['node' => 'host', 'method' => 'hostGeneral', 'tab' => 'host-general', 'id' => 1, 'args' => [], 'post' => []],
    0,
    $limited
);
$t->check('host General tab form: no image, no added option', 200 === $r['status'] && false === strpos($r['body'], 'not visible'));

// The settings page checks a new image or group (setting 1 and 2), not the
// stored one it rendered.
foreach ([
    'a new image out of scope' => ['1', 0, 2, $limited, [], 403, '0'],
    'a new image out of scope, OBJECT_SCOPE_CHECK alone' => ['1', 0, 2, $limited, ['object' => 1], 403, '0'],
    'a new image in scope' => ['1', 0, 1, $limited, [], 202, '1'],
    'the stored image' => ['1', 2, 2, $limited, [], 202, '2'],
    'no image' => ['1', 2, 0, $limited, [], 202, '0'],
    'a * user, any image' => ['1', 0, 2, ['*'], [], 202, '2'],
    'a * user, an unknown image' => ['1', 0, 99, ['*'], [], 400, '0'],
    'a new group out of scope' => ['2', 0, 2, $limited, ['object' => 1], 403, '0'],
    'a new group in scope' => ['2', 0, 1, $limited, ['object' => 1], 202, '1'],
    'the stored group' => ['2', 2, 2, $limited, ['object' => 1], 202, '2'],
    'no group' => ['2', 2, 0, $limited, ['object' => 1], 202, '0'],
    'a * user, any group' => ['2', 0, 2, ['*'], ['object' => 1], 202, '2'],
    'a new group out of scope, API_SCOPE_WHERE' => ['2', 0, 2, $limited, [], 403, '0'],
    'a * user, an unknown group' => ['2', 0, 99, ['*'], [], 400, '0'],
] as $what => list($id, $stored, $value, $perms, $plugin, $status, $leaves)) {
    irpSeed($pdo, $stored);
    $r = $post(['node' => 'about', 'method' => 'settingsPost', 'post' => [$id => 'IMG']] + $plugin, $value, $perms);
    $got = $one("SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = $id");
    $t->check(
        "settings page, $what: {$r['status']}, '$got' " . substr($r['body'], 0, 300),
        $status === $r['status'] && $leaves === $got
    );
}

// The name of the setting row compares without case.
foreach (['1' => 'image', '2' => 'group'] as $id => $what) {
    irpSeed($pdo, 0);
    $pdo->exec('UPDATE `globalSettings` SET `settingKey` = LOWER(`settingKey`)');
    $r = $post(['node' => 'about', 'method' => 'settingsPost', 'post' => [$id => 'IMG']], 2, $limited);
    $got = $one("SELECT `settingValue` FROM `globalSettings` WHERE `settingID` = $id");
    $t->check(
        "settings page, a lower-case row name, a new $what out of scope: {$r['status']}, '$got' " . substr($r['body'], 0, 300),
        403 === $r['status'] && '0' === $got
    );
}

// No image has no OS name.
foreach ([0, 99] as $image) {
    irpSeed($pdo, null);
    $r = $post(['node' => 'about', 'method' => 'getOSID', 'post' => ['image_id' => 'IMG']], $image, ['*']);
    $t->check(
        "OS name, image id $image: {$r['status']} " . substr($r['body'], 0, 300),
        200 === $r['status'] && false !== strpos($r['body'], 'No Image specified')
    );
}

// The OS name of an image.
foreach ([
    'an image out of scope' => [2, $limited, [], 403],
    'an image out of scope, OBJECT_SCOPE_CHECK alone' => [2, $limited, ['object' => 1], 403],
    'an image in scope' => [1, $limited, [], 200],
    'a * user, any image' => [2, ['*'], [], 200],
] as $what => list($image, $perms, $plugin, $status)) {
    irpSeed($pdo, null);
    $r = $post(['node' => 'about', 'method' => 'getOSID', 'post' => ['image_id' => 'IMG']] + $plugin, $image, $perms);
    $t->check("OS name, $what: {$r['status']} " . substr($r['body'], 0, 300), $status === $r['status']);
}

$t->finish();
