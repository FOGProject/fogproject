<?php
/**
 * An image that waits for data is refused everywhere, and takes a capture
 * (#3690).
 *
 * THE RISK. A change of the imaging engine leaves no files of the new engine.
 * A deploy erases the disk and then finds nothing to write. So each path must
 * refuse it, only a capture, a WIM import or a remote pull may clear the
 * state, and no verification or replication may treat old files as data.
 *
 * Runs the real TaskQueue, ImageVerify, replicator, page, router and models on
 * a real database. The SSH session is a double on the local disk. The boot
 * menu and hostinfo.php run in their own harness rigs, with no database.
 *
 *  1. Check-in, also of a task that was inserted after the state was set.
 *  2. The boot menu and hostinfo.php.
 *  3. A multicast: the session form, check-in and the sender list.
 *  4-6. Checkout, a capture that does not save, an import and a remote pull.
 *  7-8. The verify pass, and a new Verify request at each door.
 *  9. The push list of the replicator.
 * 10. Recently Deleted.
 * 11-12. REST and CSV writes, and an edit form from before the switch.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-data-state-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * A request in a child process: an SSH double, a node that answers, and a
 * listener that refuses image 1 when IDS_DENY is set.
 *
 * @return void
 */
function apiRouteRigHook()
{
    idsRig();
    if (getenv('IDS_DENY')) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function ($arguments) {
                if ('image' === $arguments['node'] && 1 === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
}

/**
 * Puts the outside world in place.
 *
 * @return void
 */
function idsRig()
{
    require_once __DIR__ . '/lib/wim-import-ssh.php';
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class extends WidSsh {
        public function sftp()
        {
        }
    });
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
        public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
        {
            return [true];
        }
    });
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The restore of Recently Deleted, as the browser posts it.
    if ('restore' === getenv('IDS_ACTION')) {
        FogTestHarness::boot('image-data-state-db');
        defined('FOG_VERSION') || define('FOG_VERSION', '1.6.0-snapshot');
        defined('FOG_CHANNEL') || define('FOG_CHANNEL', 'snapshot');
        apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
        FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
        FogTestHarness::setStatic('FOGBase', 'FOGUser', new \FOG\Items\User(1));
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
        $_SESSION['_csrf_token'] = 'ids-token';
        (new \ReflectionClass(\FOG\Pages\RecycleBinManagement::class))
            ->newInstanceWithoutConstructor()->recyclebinrestorePost();
        exit(0);
    }
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image data state: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/wim-file.php';

use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\ImageVerificationManager;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\ImageVerify;
use FOG\Service\MulticastTask;
use FOG\Service\RemotePull;
use FOG\Service\SyncReplicator;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\WimImport;

const IDS_WIM = 'This image has no data. Capture or import it before you deploy it.';
const IDS_PARTCLONE = 'This image has no data. Capture it before you deploy it. For files that you copied by hand, make a new image with this path.';
const IDS_OTHER = 'This image cannot be used now. Its imaging engine is being changed.';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('image-data-state-db');
error_reporting(E_ERROR | E_PARSE);
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
efdBind($pdo, $database);
idsRig();
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$pdo->exec("SET SESSION sql_mode = ''");

/** The real image page. Only the request around it is a stand-in. */
class IdsPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
    protected function _postedImageID()
    {
        return 1;
    }
}

/** The same page with its constructor, for the edit form. */
class IdsEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

$root = tempnam(sys_get_temp_dir(), 'ids');
unlink($root);
mkdir($root);
$verifyLog = "$root.verify.log";
register_shutdown_function(static function () use ($root) {
    widRemove($root);
    widRemove("$root.log");
    widRemove("$root.verify.log");
    widRemove("$root.mc");
});
// The errors that this test causes go to a file, not between the results.
ini_set('error_log', "$root.log");
FogTestHarness::setStatic('ImageVerify', 'log', $verifyLog);

foreach ([
    "INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')",
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')",
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')",
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
        . " VALUES (1, 'Everything', 'all')",
    "INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64')",
    "INSERT INTO `taskStates` (`tsID`, `tsName`, `tsOrder`) VALUES (1, 'Queued', 1), (2, 'Checked In', 2), (3, 'In-Progress', 3),"
        . " (4, 'Complete', 4), (5, 'Canceled', 5)",
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES'
        . " (1, 'Deploy', 'i', 'type=down'), (2, 'Capture', 'i', 'type=up'), (8, 'Multi-Cast', 'i', 'type=down mc=yes'),"
        . " (30, 'My capture', 'i', 'type=up')",
] as $sql) {
    $pdo->exec($sql);
}

/**
 * Image 1 of one engine, at generation 4, with one data state. Image 2 is a
 * normal Partclone image. One node, one host.
 */
$seed = static function ($engine = 'partclone', $state = 1) use ($pdo, $root) {
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        widRemove("$root/$name");
    }
    mkdir("$root/img");
    mkdir("$root/other");
    foreach ([
        'nfsGroupMembers', 'images', 'imageGroupAssoc', 'tasks', 'taskLog', 'multicastSessions', 'multicastSessionsAssoc',
        'imageManifestFiles', 'imageVerifications', 'auditLog', 'hosts', 'hostMAC', 'deletedObjects', 'remoteImages',
        'remoteServers',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmInterface`)'
        . " VALUES (1, 'node1', 1, '1', ?, ?, '1', '127.0.0.1', 'u', 'p', 10, 'lo')"
    )->execute([$root, $root]);
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imageDesc`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,'
        . ' `imageOSID`, `imageEngine`, `imageGeneration`, `imageDataState`, `imageEnabled`, `imageReplicate`,'
        . " `imageFormat`, `imageCompress`, `imageArchID`) VALUES (1, 'one', '', 'img', 1, 1, 1, '$engine', 4, $state,"
        . " 1, 1, '5', 6, 1), (2, 'two', '', 'other', 1, 1, 1, 'partclone', 4, 0, 1, 1, '5', 6, 1)"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1)');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1)");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (1, 'aa:bb:cc:dd:ee:01', 1, 0)");
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    \FOG\Auth\SiteScope::forgetCaches();
};
// A plain INSERT: no save-time guard sees it.
$task = static function ($typeID, $stateID = 1, $imageID = 1) use ($pdo) {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES (1, 't', 1, $stateID, $typeID, $imageID, 1, 1)"
    );
};
$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
$image = static function ($id = 1) use ($pdo) {
    return $pdo->query("SELECT * FROM `images` WHERE `imageID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
// [data state, generation] of image 1.
$stored = static function () use ($image) {
    $row = $image();
    return [(int)$row['imageDataState'], (int)$row['imageGeneration']];
};
$taskState = static function () use ($one) {
    return (int)$one('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 1');
};
// The real TaskQueue of task 1, after the runner of the engine.
$queue = static function ($engine) {
    $_POST = 'wim' === $engine ? ['engine' => 'wim', 'winpever' => '1'] : [];
    $_POST['mac'] = 'aa:bb:cc:dd:ee:01';
    FogTestHarness::setStatic('FOGBase', 'Host', new Host(1));
    $Task = new Task(1);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    // As the constructor sets it.
    $imaging = $Task->isImagingTask();
    foreach (['Task' => $Task, 'imagingTask' => $imaging, 'Image' => $Task->getImage(), 'StorageNode' => new StorageNode(1)] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    return $queue;
};
$run = static function ($engine, $call) use ($queue) {
    $Queue = $queue($engine);
    ob_start();
    $Queue->$call();
    $_POST = [];
    return (string)ob_get_clean();
};
$said = static function ($answer, $text) {
    $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false);
    return false !== strpos((string)$answer, $escaped) || false !== strpos((string)$answer, $text);
};
$texts = ['partclone' => IDS_PARTCLONE, 'wim' => IDS_WIM];

// ------------------------------------------------------------ 1. check-in

foreach ($texts as $engine => $text) {
    $seed($engine, 1);
    $task(1);
    $got = $run($engine, 'checkIn');
    $t->check(
        "1 $engine, state 1: a deploy task inserted later is refused at check-in and stays queued: $got " . $taskState(),
        $said($got, $text) && 1 === $taskState() && [1, 4] === $stored()
    );
    // The check-in does not ask the rule for a custom type: a Task has no
    // kernel arguments, so Task::isImagingTask() is false for it. The boot
    // menu and hostinfo.php read the TaskType and do ask (section 2).
    foreach ([2 => 'a capture', 30 => 'a custom type=up task, which is not asked about,'] as $typeID => $what) {
        $task($typeID);
        $got = $run($engine, 'checkIn');
        $t->check(
            "1 $engine, state 1: $what checks in: $got " . $taskState(),
            '##@GO' === $got && 3 === $taskState() && [1, 4] === $stored()
        );
    }
    foreach ([1 => 'a deploy', 2 => 'a capture'] as $typeID => $what) {
        $seed($engine, 2);
        $task($typeID);
        $got = $run($engine, 'checkIn');
        $t->check(
            "1 $engine, state 2: $what is refused and stays queued: $got " . $taskState(),
            $said($got, IDS_OTHER) && 1 === $taskState() && [2, 4] === $stored()
        );
    }
    $seed($engine, 0);
    $task(1);
    $got = $run($engine, 'checkIn');
    $t->check("1 $engine, state 0: the deploy checks in: $got " . $taskState(), '##@GO' === $got && 3 === $taskState());
}

// ------------------------------------------ 2. the boot menu, hostinfo.php

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$ipxe = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';
$render = static function (array $scenario) use ($renderer, $ipxe) {
    $proc = proc_open([PHP_BINARY, $renderer, json_encode($scenario), $ipxe], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    proc_close($proc);
    return $out;
};
// The WIM scenario of bootmenu-wim-task. It serves Partclone too.
$web = '192.0.2.7';
$node = [
    'tlsPin' => str_repeat('A', 43) . '=', 'serveHttps' => 1, 'acceptUpload' => 1,
    'ftppath' => '/images', 'webroot' => 'fog',
];
$boot = static function ($engine, $typeID, $state) use ($web, $node) {
    $capture = 2 === $typeID;
    return [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'httpproto' => 'https',
        'settings' => ['FOG_WEB_HOST' => $web],
        'storageNodeIp' => $web,
        'storageNodeFields' => $node,
        'verifiedNodes' => [1],
        'winpeMedia' => [5 => ['pe-wim', true, true]],
        'printTaskNode' => true,
        'printTaskWrites' => true,
        'host' => ['id' => 1, 'name' => 'testhost', 'task' => [
            'id' => 1, 'hostID' => 1, 'typeID' => $typeID,
            'tasktype' => [
                'id' => $typeID, 'imaging' => true, 'initneeded' => true, 'capture' => $capture,
                'kernelArgs' => $capture ? 'type=up' : 'type=down',
            ],
            'image' => ['id' => 1, 'path' => 'idsimage', 'engine' => $engine, 'isEnabled' => 1, 'dataState' => $state],
        ]],
    ];
};
foreach ($texts as $engine => $text) {
    $deployLine = 'wim' === $engine ? '/ipxe/wimboot' : 'type=down';
    $captureLine = 'wim' === $engine ? '/ipxe/wimboot' : 'type=up';
    $out = $render($boot($engine, 1, 1));
    $t->check(
        "2 $engine boot, state 1: the deploy is refused with its text, with no imaging line, save or arm: " . substr($out, -600),
        false !== strpos($out, $text) && false === strpos($out, $deployLine)
            && false !== strpos($out, "#harness-task-saves 0\n") && false !== strpos($out, "#harness-arms 0\n")
    );
    $out = $render($boot($engine, 2, 1));
    $t->check(
        "2 $engine boot, state 1: the capture boots: " . substr($out, -600),
        false !== strpos($out, $captureLine) && false === strpos($out, $text) && false !== strpos($out, "#harness-arms 1\n")
    );
    $out = $render($boot($engine, 1, 0));
    $t->check("2 $engine boot, state 0: the deploy boots", false !== strpos($out, $deployLine));
}
$old = str_repeat('e', 64);
$info = static function (array $type, $engine, $state) use ($old, $web, $node) {
    $scenario = parityScenario(
        $type,
        [],
        [
            'image' => parityImage(['engine' => $engine, 'isEnabled' => 1, 'dataState' => $state]),
            'readTokenHash' => $old, 'reportTokenHash' => $old, 'uploadTokenHash' => $old,
        ],
        [
            'hostinfoPost' => 'wim' === $engine ? ['engine' => 'wim', 'winpever' => '1'] : [],
            'printHostinfoHashes' => true,
            'httpproto' => 'https',
            'settings' => ['FOG_WEB_HOST' => $web],
            'storageNodeIp' => $web,
            'storageNodeFields' => $node + ['path' => '/images'],
            'verifiedNodes' => [1],
        ]
    );
    $scenario['request'] += ['report' => '1', 'content' => '1', 'contentup' => '1'];
    list(, $fields, $out) = renderParity($scenario);
    $refused = preg_match('/^#hostinfo-refused (.*)$/m', $out, $m) ? json_decode($m[1], true) : null;
    $hashes = preg_match('/^#hostinfo-hashes (.*)$/m', $out, $m) ? (array)json_decode($m[1], true) : [];
    return [$fields, $refused, $hashes];
};
$untouched = ['readTokenHash' => $old, 'reportTokenHash' => $old, 'uploadTokenHash' => $old];
foreach ($texts as $engine => $text) {
    list($fields, $refused, $hashes) = $info(PARITY_DEPLOY, $engine, 1);
    $t->check(
        "2 $engine hostinfo, state 1: the deploy is refused and no token hash moves: " . json_encode([$refused, $hashes]),
        null === $fields && $text === $refused && $untouched === $hashes
    );
    list($fields, $refused, $hashes) = $info(PARITY_CAPTURE, $engine, 1);
    $t->check(
        "2 $engine hostinfo, state 1: the capture gets its reply and a report token: " . json_encode($refused),
        is_array($fields) && null === $refused && ($hashes['reportTokenHash'] ?? $old) !== $old
    );
}

// ----------------------------------------------------------- 3. multicast

$pdo->exec(
    "REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_UDPCAST_MAXWAIT', '10'),"
    . " ('FOG_UDPCAST_STARTINGPORT', '50000'), ('FOG_MULTICAST_MAX_SESSIONS', '64')"
);
$sessions = static function () use ($one) {
    return (int)$one('SELECT COUNT(*) FROM `multicastSessions`');
};
$form = static function ($name) {
    efdRequest('image', 'session-create', ['sessionname' => $name, 'image' => '1', 'sessioncount' => '2', 'sessiontimeout' => '5']);
    $GLOBALS['sub'] = 'multicast';
    try {
        (new IdsPage())->multicastPost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)($sent->body['error'] ?? '')];
    }
    return [0, ''];
};
foreach ([1 => IDS_PARTCLONE, 2 => IDS_OTHER] as $state => $text) {
    $seed('partclone', $state);
    $got = $form('new');
    $t->check(
        "3 the image page refuses a session of a state $state image and writes none: " . json_encode([$got, $sessions()]),
        400 === $got[0] && false !== strpos($got[1], $text) && 0 === $sessions()
    );
}
$seed('partclone', 0);
$got = $form('new');
$t->check('3 the image page makes a session of a state 0 image: ' . json_encode([$got, $sessions()]), 201 === $got[0] && 1 === $sessions());

// A session of image 1, with one host in it.
$session = static function ($taskImage = 1) use ($pdo, $task) {
    $task(8, 1, $taskImage);
    $pdo->exec('UPDATE `tasks` SET `taskMulticastSessionID` = 1 WHERE `taskID` = 1');
    $pdo->prepare(
        'INSERT INTO `multicastSessions` (`msID`, `msName`, `msBasePort`, `msImage`, `msState`, `msNFSGroupID`, `msClients`,'
        . ' `msSessClients`, `msLogPath`, `msMaxwait`, `msStartDateTime`, `msInterface`, `msIsDD`)'
        . " VALUES (1, 's', 50000, 1, 1, 1, -2, 2, 'img', 300, ?, 'lo', 1)"
    )->execute([\FOG\Base\FOGBase::niceDate()->format('Y-m-d H:i:s')]);
    $pdo->exec('INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES (1, 1)');
};
$clients = static function () use ($one) {
    return (int)$one('SELECT `msClients` FROM `multicastSessions` WHERE `msID` = 1');
};
foreach ([
    'the task and the session of one image' => 1,
    // Only the check of the session image can see this.
    'a task image with data and a session image without' => 2,
] as $what => $taskImage) {
    $seed('partclone', 1);
    $session($taskImage);
    $got = $run('partclone', 'checkIn');
    $t->check(
        "3 multicast check-in, $what: refused, no host joins: $got",
        $said($got, IDS_PARTCLONE) && 1 === $taskState() && -2 === $clients()
    );
}
$seed('partclone', 0);
$session();
$got = $run('partclone', 'checkIn');
$t->check("3 multicast check-in, state 0: the host joins: $got", '##@GO' === $got && 3 === $taskState() && 1 === $clients());

mkdir("$root.mc/img", 0777, true);
foreach ([0 => 1, 1 => 0, 2 => 0] as $state => $want) {
    $seed('partclone', $state);
    $session();
    ob_start();
    $senders = MulticastTask::getAllMulticastTasks("$root.mc", 1, [1]);
    $log = (string)ob_get_clean();
    $t->check(
        "3 the sender list has $want session of a state $state image: " . count((array)$senders) . ' ' . $log,
        $want === count((array)$senders) && 1 === (int)$one('SELECT `msState` FROM `multicastSessions` WHERE `msID` = 1')
    );
}

// ------------------------------------------------------------ 4. checkout

$upload = static function ($engine) use ($root) {
    mkdir("$root/dev/aabbccddee01", 0777, true);
    if ('wim' === $engine) {
        file_put_contents("$root/dev/aabbccddee01/image.wim", 'captured');
        file_put_contents("$root/dev/aabbccddee01/image.json", (string)json_encode([
            'format' => 1, 'wim_bytes' => 8, 'applied_bytes' => 20000000000, 'used_bytes' => 21000000000,
            'source_firmware' => 'uefi', 'edition' => 'Professional', 'version' => '10.0.26100', 'script_protocol' => 1
        ]));
        return;
    }
    file_put_contents("$root/dev/aabbccddee01/d1p1.img", 'captured');
};
$pdo->exec('CREATE TABLE `ids_writes` (`g0` INT, `g1` INT, `s0` INT, `s1` INT)');
foreach (['partclone', 'wim'] as $engine) {
    $seed($engine, 1);
    $upload($engine);
    $task(2, 3);
    $pdo->exec('DELETE FROM `ids_writes`');
    $pdo->exec(
        'CREATE TRIGGER `ids_log` BEFORE UPDATE ON `images` FOR EACH ROW INSERT INTO `ids_writes`'
        . ' VALUES (OLD.`imageGeneration`, NEW.`imageGeneration`, OLD.`imageDataState`, NEW.`imageDataState`)'
    );
    $got = $run($engine, 'checkout');
    $pdo->exec('DROP TRIGGER `ids_log`');
    $t->check(
        "4 $engine: the capture of a state 1 image lands, with state 0 and generation 5: $got " . json_encode($stored()),
        '##' === $got && 4 === $taskState() && [0, 5] === $stored()
    );
    $writes = [];
    foreach ($pdo->query('SELECT * FROM `ids_writes`')->fetchAll(\PDO::FETCH_NUM) as $w) {
        if ($w[0] !== $w[1] || $w[2] !== $w[3]) {
            $writes[] = array_map('intval', $w);
        }
    }
    $t->check("4 $engine: the state and the generation change in one write: " . json_encode($writes), [[4, 5, 1, 0]] === $writes);
    // The deploy was in progress when the image went to state 1. FOS repeats
    // a refused checkout with no end.
    $seed($engine, 1);
    $task(1, 3);
    $got = $run($engine, 'checkout');
    $t->check(
        "4 $engine: the checkout of a deploy that ran completes, and the state stays 1: $got " . $taskState(),
        '##' === $got && 4 === $taskState() && [1, 4] === $stored()
    );
}
$pdo->exec('DROP TABLE `ids_writes`');

// ------------------------------------------- 5. a capture that does not save

foreach (['partclone', 'wim'] as $engine) {
    $seed($engine, 1);
    $upload($engine);
    $task(2, 3);
    $pdo->exec("CREATE TRIGGER `ids_no_save` BEFORE UPDATE ON `images` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
    $got = $run($engine, 'checkout');
    $pdo->exec('DROP TRIGGER `ids_no_save`');
    $t->check(
        "5 $engine: a capture whose image save fails keeps state 1: $got " . json_encode($stored()),
        [1, 4] === $stored() && is_file("$root/img/" . ('wim' === $engine ? 'image.wim' : 'd1p1.img'))
    );
}

// ----------------------------------------- 6. an import and a remote pull

$seed('wim', 1);
file_put_contents("$root/img/image.wim", wimFile([wimImage(1, 'Windows 11 Pro', 'Professional')]));
chmod("$root/img", 0755);
chmod("$root/img/image.wim", 0644);
try {
    $got = WimImport::import(1, 1);
} catch (\Exception $e) {
    $got = $e->getMessage();
}
$t->check('6 a WIM import clears the state: ' . json_encode([$got, $stored()]), [0, 5] === $stored());

// The switch refuses a linked image, so the link is made by hand.
$seed('partclone', 1);
$pdo->exec("INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsEnabled`) VALUES (1, 'src', 'https://192.0.2.1', 1)");
$pdo->exec(
    'INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riLocalGeneration`,'
    . " `riWasEnabled`, `riState`) VALUES (1, 1, 9, 1, 4, 1, 'pulling')"
);
$link = $pdo->query('SELECT * FROM `remoteImages` WHERE `riID` = 1')->fetch(\PDO::FETCH_ASSOC);
$source = new ImagePullRemoteSource(
    new RemotePull(new \FOG\Service\ImagePull(null, null, [], null, static function () {
    })),
    [],
    $link,
    ['image' => []],
    (object)['id' => 1, 'storagegroupID' => 1]
);
$source->setReceiverFolder($root . '/image', static function (): bool {
    return true;
}, $root);
$got = $source->done(
    7,
    ['d1p1.img' => ['size' => 8, 'sha256' => hash('sha256', 'captured')]],
    ['started' => time(), 'readAt' => null, 'capture' => null]
);
$t->check("6 a remote pull clears the state: $got " . json_encode($stored()), 'done' === $got && [0, 5] === $stored());

// ------------------------------------------------------ 7. the verify pass

$look = static function () use ($root) {
    clearstatcache();
    $service = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(ImageVerify::class, '_verifyImage');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    ob_start();
    $method->invoke(
        $service,
        (object)['id' => 1, 'name' => 'node1', 'ftppath' => $root, 'isMaster' => 1, 'storagegroupID' => 1],
        1,
        true
    );
    ob_end_clean();
};
$verification = static function () use ($pdo) {
    return $pdo->query('SELECT `ivState`, `ivGeneration`, `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 1')
        ->fetch(\PDO::FETCH_NUM);
};
$manifests = static function () use ($one) {
    return (int)$one('SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = 1');
};
// Files that somebody copied into the folder, and a request at one time.
$requested = static function ($engine, $state, $when) use ($seed, $pdo, $root) {
    $seed($engine, $state);
    $file = "$root/img/" . ('wim' === $engine ? 'image.wim' : 'd1p1.img');
    file_put_contents($file, 'by hand');
    // Verify does not hash a file that changed in the last minute.
    touch($file, time() - 3600);
    // A copy of a whole capture folder: verify accepts it on a normal image.
    if ('wim' === $engine) {
        file_put_contents("$root/img/image.json", (string)json_encode(['format' => 1, 'wim_bytes' => filesize($file)]));
        touch("$root/img/image.json", time() - 3600);
    }
    $pdo->exec(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivRequested`, `ivRequestedAt`)'
        . " VALUES (1, 1, 3, 'notverified', 1, $when)"
    );
};
foreach ($texts as $engine => $text) {
    // The control: the same files of a normal image get a manifest.
    $requested($engine, 0, 'NOW() - INTERVAL 1 MINUTE');
    $look();
    $t->check("7 $engine, state 0: the look writes a manifest for these files: " . $manifests(), $manifests() > 0);
    foreach ([1, 2] as $state) {
        $requested($engine, $state, 'NOW() - INTERVAL 1 MINUTE');
        $look();
        $t->check(
            "7 $engine, state $state: one look clears the open request: " . json_encode($verification()),
            0 === (int)$verification()[2]
        );
        $look();
        $got = $verification();
        $t->check(
            "7 $engine, state $state: two looks write no manifest, and ivState stays: " . json_encode([$got, $manifests()]),
            0 === $manifests() && ['notverified', 3, 0] === [$got[0], (int)$got[1], (int)$got[2]] && [$state, 4] === $stored()
        );
    }
    $task(1);
    $got = $run($engine, 'checkIn');
    $t->check("7 $engine: a deploy stays refused after the looks: $got", $said($got, IDS_OTHER) && 1 === $taskState());
}
$requested('partclone', 1, 'NOW()');
$look();
sleep(1);
$look();
$t->check(
    '7 a request of the second of the switch: two looks later none is open: ' . json_encode($verification()),
    0 === (int)$verification()[2]
);
$requested('partclone', 1, 'NOW() + INTERVAL 1 MINUTE');
$look();
$t->check('7 a request that comes after the look started stays open: ' . json_encode($verification()), 1 === (int)$verification()[2]);
$t->check(
    '7 the log says why the image is not verified',
    false !== strpos((string)@file_get_contents($verifyLog), 'The image has no data: the imaging engine was changed')
);

// ------------------------------------------------- 8. a new Verify request

$api = static function ($method, $uri, $body = '', array $more = []) use ($database) {
    $env = $more + ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, $body, $env, false);
    return [(int)$r['status'], (string)$r['body']];
};
$page = static function () {
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'verifyimage';
    try {
        (new IdsPage())->verifyimagePost();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)json_encode($sent->body)];
    }
    return [0, ''];
};
$asked = static function () use ($one) {
    return [
        (int)$one('SELECT COUNT(*) FROM `imageVerifications`'),
        (int)$one("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'image.verify.requested'")
    ];
};
$doors = [
    'the page' => null,
    'REST v1' => '/fog/api/v1/image/%d/verify',
    'unversioned REST' => '/fog/image/%d/verify',
    'REST v2' => '/fog/api/v2/images/%d/actions/verify',
];
$verifyAt = static function ($uri, $id = 1, array $more = []) use ($api) {
    return $api('POST', sprintf($uri, $id), '', $more);
};
foreach ($doors as $door => $uri) {
    foreach ([1 => ['partclone' => IDS_PARTCLONE, 'wim' => IDS_WIM], 2 => ['partclone' => IDS_OTHER]] as $state => $byEngine) {
        foreach ($byEngine as $engine => $text) {
            $seed($engine, $state);
            list($code, $body) = null === $uri ? $page() : $verifyAt($uri);
            $t->check(
                "8 $door, $engine, state $state: 409 with its text, no request and no audit row: $code " . substr($body, 0, 300)
                    . json_encode($asked()),
                409 === $code && false !== strpos($body, $text) && [0, 0] === $asked()
            );
        }
    }
    $seed('partclone', 0);
    list($code, $body) = null === $uri ? $page() : $verifyAt($uri);
    $t->check(
        "8 $door, state 0: 202, one request and one audit row: $code " . substr($body, 0, 200) . json_encode($asked()),
        202 === $code && [1, 1] === $asked()
    );
    $seed('partclone', 1);
    // A user with '*' has no scope, so the listener needs a bounded user.
    if (null === $uri) {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.view', 'image.edit']]);
        \FOG\Auth\SiteScope::forgetCaches();
        $deny = static function ($arguments) {
            if ('image' === $arguments['node'] && 1 === (int)$arguments['id']) {
                $arguments['allowed'] = !empty($GLOBALS['ids_open']);
            }
        };
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', $deny);
        list($code, $body) = $page();
        $GLOBALS['ids_open'] = true;
    } else {
        list($code, $body) = $verifyAt($uri, 1, ['IDS_DENY' => '1', 'SNAP_PERMS' => 'image.view,image.edit']);
    }
    // The unversioned API keeps its 403 for a scope refusal (frozen).
    $hidden = 'unversioned REST' === $door ? 403 : 404;
    $t->check(
        "8 $door: an image out of scope answers $hidden in state 1, not the state: $code " . substr($body, 0, 200),
        $hidden === $code && false === strpos($body, 'no data') && [0, 0] === $asked()
    );
    if (null !== $uri) {
        list($code, $body) = $verifyAt($uri, 99);
        $t->check("8 $door: a missing image answers 404: $code " . substr($body, 0, 200), 404 === $code && [0, 0] === $asked());
    }
}

// -------------------------------------------------------- 9. replication

$seed('partclone', 0);
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageEnabled`, `imageReplicate`, `imageDataState`) VALUES'
    . " (3, 'three', 'c', 1, 1, 1), (4, 'four', 'd', 1, 1, 2), (5, 'five', 'e', 0, 1, 0)"
);
$pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
$pdo->exec('DELETE FROM `snapins`');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `sEnabled`, `sReplicate`) VALUES (7, 'snap', 'x', 1, 1)");
$replicator = (new \ReflectionClass(SyncReplicator::class))->newInstanceWithoutConstructor();
$reflect = static function ($name) {
    $class = new \ReflectionClass(\FOG\Service\FOGReplicator::class);
    $member = $class->hasProperty($name) ? $class->getProperty($name) : $class->getMethod($name);
    if (PHP_VERSION_ID < 80100) {
        $member->setAccessible(true);
    }
    return $member;
};
$descriptors = new \ReflectionMethod($replicator, 'descriptors');
if (PHP_VERSION_ID < 80100) {
    $descriptors->setAccessible(true);
}
$lists = [];
foreach ($descriptors->invoke($replicator) as $descriptor) {
    if (!in_array($descriptor['model'], ['Image', 'Snapin'], true)) {
        continue;
    }
    $reflect('_current')->setValue($replicator, $descriptor);
    $lists[$descriptor['model']] = array_map('intval', array_values($reflect('_enabledItemIDs')->invoke($replicator)));
}
$t->check(
    '9 the push list has the enabled state 0 image only: ' . json_encode($lists),
    [1] === ($lists['Image'] ?? null)
);
$t->check('9 the snapin list keeps its filter, and has the enabled snapin: ' . json_encode($lists), [7] === ($lists['Snapin'] ?? null));

// -------------------------------------------------- 10. Recently Deleted

foreach (['the snapshot has the state' => false, 'a snapshot from before the column' => true] as $what => $strip) {
    $seed('wim', 1);
    list($code, $body) = $api('DELETE', '/fog/image/1');
    $entry = (int)$one("SELECT `doID` FROM `deletedObjects` WHERE `doType` = 'image' AND `doObjectID` = 1");
    $t->check(
        "10 $what: the delete moves the image to Recently Deleted: $code " . substr($body, 0, 200),
        $entry > 0 && null === ($image()['imageID'] ?? null)
    );
    if ($strip) {
        $snapshot = json_decode((string)$one("SELECT `doSnapshot` FROM `deletedObjects` WHERE `doID` = $entry"), true);
        $had = array_key_exists('imageDataState', (array)($snapshot['root']['row'] ?? []));
        unset($snapshot['root']['row']['imageDataState']);
        $pdo->prepare("UPDATE `deletedObjects` SET `doSnapshot` = ? WHERE `doID` = $entry")->execute([json_encode($snapshot)]);
        $t->check("10 $what: the cell was in the snapshot, and is removed", $had);
    }
    $r = wsafeRequest(
        __FILE__,
        $database,
        'POST',
        '/fog/management/index.php',
        'remitems[]=' . $entry,
        ['IDS_ACTION' => 'restore', 'HTTP_X_CSRF_TOKEN' => 'ids-token', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'],
        false
    );
    $want = $strip ? '0' : '1';
    $t->check(
        "10 $what: the restored image has state $want: {$r['status']} " . substr((string)$r['body'], 0, 200)
            . json_encode($image()['imageDataState'] ?? null),
        $want === (string)($image()['imageDataState'] ?? '') && 4 === (int)$image()['imageGeneration']
    );
}

// ------------------------------------------------- 11. REST and CSV writes

// [status, the stored row without what a write always moves].
$write = static function ($method, $uri, array $body) use ($api, $image, $seed) {
    $seed('partclone', 1);
    list($code, $answer) = $api($method, $uri, (string)json_encode($body));
    return [$code, $image(), $answer];
};
$targets = [
    'unversioned' => '/fog/image/1',
    'v1' => '/fog/api/v1/image/1',
    'v2' => '/fog/api/v2/images/1',
];
foreach ($targets as $version => $uri) {
    foreach (['PUT', 'PATCH'] as $method) {
        $g = $write($method, $uri, ['description' => 'mine', 'generation' => 99]);
        $d = $write($method, $uri, ['description' => 'mine', 'dataState' => 0]);
        $t->check(
            "11 $version $method: dataState is treated as generation ({$g[0]} and {$d[0]}, description '{$g[1]['imageDesc']}' and '{$d[1]['imageDesc']}')",
            $g[0] === $d[0] && $g[1]['imageDesc'] === $d[1]['imageDesc']
        );
        $t->check(
            "11 $version $method: the stored state stays 1 and the generation 4: {$d[0]} " . substr($d[2], 0, 200),
            '1' === (string)$d[1]['imageDataState'] && 4 === (int)$g[1]['imageGeneration']
        );
        $e = $write($method, $uri, ['engine' => 'wim']);
        $t->check(
            "11 $version $method: engine of a state 1 image is still 400: {$e[0]} " . substr($e[2], 0, 200),
            in_array($e[0], 'v2' === $version ? [400, 422] : [400], true) && 'partclone' === $e[1]['imageEngine']
                && '1' === (string)$e[1]['imageDataState']
        );
    }
}
foreach ([
    'unversioned' => ['/fog/image', 'osID', 'imageTypeID', 'imagePartitionTypeID'],
    'v1' => ['/fog/api/v1/image', 'osID', 'imageTypeID', 'imagePartitionTypeID'],
    'v2' => ['/fog/api/v2/images', 'osId', 'imageTypeId', 'imagePartitionTypeId'],
] as $version => list($uri, $os, $type, $partition)) {
    $made = [];
    foreach (['generation' => 99, 'dataState' => 1] as $field => $value) {
        $seed('partclone', 0);
        list($code, $answer) = $api('POST', $uri, (string)json_encode(
            ['name' => 'made', 'path' => 'made', $os => 1, $type => 1, $partition => 1, $field => $value]
        ));
        $row = $pdo->query("SELECT * FROM `images` WHERE `imageName` = 'made'")->fetch(\PDO::FETCH_ASSOC);
        $made[$field] = [$code, $row ? (int)$row['imageDataState'] : null, $row ? (int)$row['imageGeneration'] : null, substr($answer, 0, 200)];
    }
    $t->check(
        "11 $version POST: dataState is refused or ignored as generation is, and no row has state 1: " . json_encode($made),
        $made['generation'][0] === $made['dataState'][0] && !$made['dataState'][1] && !$made['generation'][2]
            && (null === $made['generation'][1]) === (null === $made['dataState'][1])
    );
}
$seed('partclone', 1);
$new = ['name' => 'csv', 'path' => 'csv', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'dataState' => 1];
list(, $answer) = \FOG\Router\Route::importExportPage('image', 'import')
    ->importText(implode(',', array_keys($new)) . "\n" . implode(',', $new) . "\n", false);
$row = $pdo->query("SELECT * FROM `images` WHERE `imageName` = 'csv'")->fetch(\PDO::FETCH_ASSOC);
$t->check(
    '11 a CSV import does not set the state: ' . json_encode([$answer, $row['imageDataState'] ?? null]),
    (!$row || '0' === (string)$row['imageDataState']) && '1' === (string)$image()['imageDataState']
);

// ------------------------------------------------- 12. the stale edit form

foreach (['partclone' => 'wim', 'wim' => 'partclone'] as $from => $to) {
    $seed($from, 0);
    $base = efdBaseline(IdsEditPage::class, 'image');
    $post = [];
    foreach (efdForms(efdParse(efdRender(IdsEditPage::class, 'image')), 'image') as list($tab, $formEl)) {
        if ('image-general' === $tab) {
            $post = efdDefaults(efdElements($formEl));
        }
    }
    $fields = count($post);
    // What the switch writes.
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$to', `imageDataState` = 1, `imageGeneration` = 5 WHERE `imageID` = 1");
    $post['description'] = 'from the old page';
    $post['fog_base'] = json_encode($base);
    $got = efdPost(IdsEditPage::class, 'image', 'image-general', efdBrowserPost($post));
    $row = $image();
    $t->check(
        "12 a form of the $from image posts after the switch to $to: the engine, state and generation do not go back: "
            . json_encode([$got, $row['imageEngine'], $row['imageDataState'], $row['imageGeneration']]),
        $fields > 0 && $to === $row['imageEngine'] && '1' === (string)$row['imageDataState'] && 5 === (int)$row['imageGeneration']
            && (202 !== $got[0] || 'from the old page' === $row['imageDesc'])
    );
}

$t->finish();
