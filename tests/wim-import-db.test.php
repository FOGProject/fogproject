<?php
/**
 * The import of a WIM file that an admin copied to an image's folder (#3574).
 *
 * FOG_TEST_SERIAL: holds a server-wide GET_LOCK and waits for its timeout; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. A deploy erases the disk and then applies one index of one file.
 * With a wrong index, a file that is not complete, or a verified row of an
 * older file, the computer has no Windows after it. So an import must check
 * all of it, change all of its rows or none, and make the image wait for a
 * new verification.
 *
 * Runs the real WimImport, Image, managers, page and router. Only the SSH
 * session is a double: it works on the local disk.
 *
 *  1. A file with two Windows indexes: read() lists both and changes nothing.
 *     import() stores the index, its size, the architecture and generation
 *     + 1, and marks the node due with IMAGEVERIFYREPAIR and serveHttps off.
 *  2. Each refusal: its text, its code, and nothing changed.
 *  3. Two at once: a held folder lock, an active task, an edit of the path.
 *  4. A call that fails, on SSH or in the database, rolls back all of it.
 *     An image that waits for data (#3690) leaves that state only with a
 *     successful import, in the write that raises its generation.
 *  5. A capture sets the values back. Another path does it too, and raises
 *     the generation of every WIM image that has one. A restore takes the
 *     values of its own generation. An archived import whose file changed
 *     gets no checksums, and its restore no deployable image (#3619). A task
 *     on another connection comes before the save or after it, never between
 *     its check and its write.
 *  6. The APIs and the page: the same permission, scope, refusals and audit
 *     row. An image outside the scope is refused before an SSH connect.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-import-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Gives a request in a child process the SSH double, and the scope listener.
 *
 * @param object $db the fake database of the harness
 *
 * @return void
 */
function apiRouteRigHook($db)
{
    widRig();
    if (getenv('WID_DENY')) {
        widDeny();
    }
}

/**
 * Puts the SSH double in place.
 *
 * @return void
 */
function widRig()
{
    require_once __DIR__ . '/lib/wim-import-ssh.php';
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new WidSsh());
    // The node is this host, so no probe asks if it is up.
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
}

/**
 * A listener that refuses image 1 to everybody, as a plugin that scopes
 * images does.
 *
 * @return void
 */
function widDeny()
{
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if ('image' === $arguments['node'] && 1 === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM import DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// An edit from another process: --move <database> <lock name> [statement ...].
// It has the lock, and changes the path when the import waits for it, or runs
// the statements.
if ('--move' === ($argv[1] ?? '')) {
    $link = wsafePdo($argv[2]);
    $link->query('SELECT GET_LOCK(' . $link->quote($argv[3]) . ', 0)')->fetchAll();
    fwrite(STDOUT, "locked\n");
    for ($i = 0; $i < 80; $i++) {
        $waits = $link->query(
            "SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'SELECT GET_LOCK(%'"
            . ' AND `ID` <> CONNECTION_ID() AND `DB` = DATABASE()'
        )->fetchColumn();
        if ($waits > 0) {
            break;
        }
        usleep(50000);
    }
    foreach (array_slice($argv, 4) ?: ["UPDATE `images` SET `imagePath` = 'other' WHERE `imageID` = 1"] as $change) {
        $link->exec($change);
    }
    exit(0);
}
// A new task of image 1 from another process: --task <database> <order>.
// 'after': it is made when the save of the image sleeps in its trigger. The
// answer is the generation and the path that are committed when the task is.
// 'before': it is made first, and committed when the save waits for it.
// 'now': it is made at once.
if ('--task' === ($argv[1] ?? '')) {
    $link = wsafePdo($argv[2]);
    $add = "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (1, 't', 2, 1, 1, 1)";
    $first = 'before' === $argv[3];
    if ($first) {
        $link->beginTransaction();
        $link->exec($add);
    }
    fwrite(STDOUT, "ready\n");
    $seen = 'now' === $argv[3];
    for ($i = 0; $i < 500 && !$seen; $i++) {
        usleep(20000);
        $seen = 0 < (int)$link->query(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE '
            . ($first ? "`INFO` LIKE '%FOR UPDATE'" : "`STATE` = 'User sleep'")
            . ' AND `ID` <> CONNECTION_ID() AND `DB` = DATABASE()'
        )->fetchColumn();
    }
    $first ? $link->commit() : $link->exec($add);
    $found = $link->query('SELECT `imageGeneration`, `imagePath` FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_NUM);
    fwrite(STDOUT, ($seen ? '' : 'nothing seen ') . (int)$found[0] . ' ' . $found[1] . "\n");
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/wim-file.php';

use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\ImageArchiveManager;
use FOG\Managers\ImageManifestFileManager;
use FOG\Managers\ImageRestoreManager;
use FOG\Router\RouteImages;
use FOG\Router\RouteProblem;
use FOG\Router\RouteRequest;
use FOG\Service\ImageVerify;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageGenerations;
use FOG\Util\WimImport;

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('wim-import-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
widRig();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

/**
 * The image.json of a capture, as New-FogImageJson of fogwinpe.ps1 writes it.
 *
 * @param int $bytes the size of its image.wim
 *
 * @return string
 */
function widJson($bytes)
{
    return (string)json_encode([
        'format' => 1, 'wim_bytes' => $bytes, 'applied_bytes' => 20000000000, 'used_bytes' => 21000000000,
        'source_firmware' => 'uefi', 'edition' => 'Professional', 'version' => '10.0.26100', 'script_protocol' => 1
    ]);
}

/** The real image page. Only the request around it is a stand-in. */
class WidPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
    /** @var int the posted index, as filter_input() gives it */
    public static $index = 0;
    /** @var string the posted fileId, '' when it is missing */
    public static $fileId = '';

    public function __construct()
    {
    }
    protected function _postedImageID()
    {
        return 1;
    }
    protected function _postedWimIndex()
    {
        return self::$index;
    }
    protected function _postedWimFileId()
    {
        return self::$fileId;
    }
}

/** The same page with its constructor, to render the whole edit page. */
class WidEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

$root = tempnam(sys_get_temp_dir(), 'wid');
unlink($root);
mkdir($root);
register_shutdown_function('widRemove', $root);
// The errors that this test causes go to a file, not between the results.
ini_set('error_log', "$root.log");
register_shutdown_function('widRemove', "$root.log");

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'Everything', 'all')"
);
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64'), (2, 'i386'), (3, 'arm64')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'h1'), (2, 'h2')");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'a'), (20, 'b')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (20, 2)');
$issue = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
foreach (['view', 'edit'] as $verb) {
    $issue->execute([$verb, hash('sha256', "fog_wid_$verb"), "[\"image.$verb\"]"]);
}

$folder = "$root/win11";
$file = "$folder/image.wim";
$editions = [
    wimImage(1, 'Windows 11 Home', 'Core'),
    wimImage(2, 'raw', 'Professional', ['display' => 'Windows 11 Pro &amp; more', 'bytes' => 20000000000]),
    wimImage(3, 'Microsoft Windows PE', 'WindowsPE'),
    wimImage(4, 'Windows 11 ARM', 'Professional', ['arch' => 12]),
    wimImage(5, 'Windows 11 other', 'Professional', ['arch' => 5]),
];
// Image 1 is a WIM image at generation 4, with a verified copy of it.
$seed = static function () use ($pdo, $root, $folder, $file, $editions) {
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        widRemove("$root/$name");
    }
    mkdir($folder);
    chmod($folder, 0755);
    file_put_contents($file, wimFile($editions));
    chmod($file, 0644);
    foreach ([
        'nfsGroupMembers', 'images', 'imageGroupAssoc', 'tasks', 'imageManifestFiles',
        'imageVerifications', 'imageArchive', 'auditLog', 'storageNodePaths', 'imageOnNode',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`)'
        . " VALUES (1, 'node1', 1, '1', ?, ?, '1', '127.0.0.1', 'u', 'p')"
    )->execute([$root, $root]);
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEngine`, `imageGeneration`, `imageServerSize`, `imageArchID`) VALUES'
        . " (1, 'Win11 Pro', 'win11', 1, 1, 1, 'wim', 4, 7, 2), (2, 'Other', 'office', 1, 1, 1, 'wim', 1, 7, 1),"
        . " (3, 'Linux', 'linux', 1, 1, 1, 'partclone', 3, 7, 1)"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1), (3, 1, 1)');
    $pdo->exec(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . " VALUES (1, 4, 'image.wim', 7, 'x', NOW()), (2, 1, 'image.wim', 7, 'x', NOW())"
    );
    $pdo->exec(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivLastSuccessGeneration`)'
        . " VALUES (1, 1, 4, 'verified', 4)"
    );
    WidSsh::$fail = '';
    WidSsh::$onRead = null;
    WidSsh::$dropped = false;
    WidSsh::$connects = WidSsh::$reads = WidSsh::$open = 0;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    \FOG\Auth\SiteScope::forgetCaches();
};
// All that a refusal must not change: the rows, and the mode of the files.
$world = static function () use ($pdo, $folder, $file) {
    clearstatcache();
    $all = ['modes' => [@fileperms($folder), @fileperms($file)]];
    foreach (['images' => 'imageID', 'imageManifestFiles' => 'imfID', 'imageVerifications' => 'ivID'] as $table => $key) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY `$key`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
// [index, applied bytes, generation, path] of an image.
$row = static function ($id = 1) use ($pdo) {
    $found = $pdo->query(
        "SELECT `imageWimIndex`, `imageWimAppliedBytes`, `imageGeneration`, `imagePath` FROM `images` WHERE `imageID` = $id"
    )->fetch(\PDO::FETCH_NUM);
    return [(int)$found[0], (int)$found[1], (int)$found[2], $found[3]];
};
$isRow = static function (array $want) use ($row) {
    return $want === $row();
};
// What a call answers, or 'code text' of what it throws.
$ask = static function (callable $call) {
    try {
        return $call();
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$read = static function () use ($ask) {
    return $ask(static function () {
        return WimImport::read(1);
    });
};
$import = static function ($index = 1) use ($ask) {
    return $ask(static function () use ($index) {
        return WimImport::import(1, $index);
    });
};
$audits = static function () use ($pdo) {
    return array_map(static function ($row) {
        return implode('|', $row);
    }, $pdo->query(
        'SELECT `alType`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`'
        . " FROM `auditLog` WHERE `alType` = 'image.wim.imported'"
    )->fetchAll(\PDO::FETCH_NUM));
};

// ------------------------------------------------------------ 1. it works

$seed();
$before = $world();
$got = $read();
$t->check(
    'read() lists every index, and says that no file is imported: ' . json_encode($got),
    is_array($got) && $folder === $got['folder'] && 'node1' === $got['nodeName'] && 0 === $got['index']
        && filesize($file) === $got['fileBytes'] && [1, 2, 3, 4, 5] === array_column($got['editions'], 'index')
        && 'Windows 11 Pro & more' === $got['editions'][1]['name'] && '' !== $got['editions'][2]['refusal']
);
$t->check('read() changes nothing, and closes the session', $before === $world() && 0 === WidSsh::$open);

$got = $import(2);
$t->check(
    'import() answers the index, its name, its size and the generation: ' . json_encode($got),
    ['index' => 2, 'name' => 'Windows 11 Pro & more', 'appliedBytes' => 20000000000, 'generation' => 5] === $got
);
$t->check('it stores the index, the applied size and generation + 1', [2, 20000000000, 5, 'win11'] === $row());
$stored = $pdo->query('SELECT * FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'it stores the size of the folder and the architecture',
    filesize($file) === (int)$stored['imageServerSize'] && 1 === (int)$stored['imageArchID']
);
$settings = json_decode((string)$stored['imageCaptureSettings'], true)['settings'] ?? [];
$t->check(
    'the recorded settings have both values: ' . json_encode($settings),
    2 === ($settings['wimIndex'] ?? null) && 20000000000 === ($settings['wimAppliedBytes'] ?? null)
);
$t->check(
    'the old manifest of this image goes, and only that one',
    [2] === array_map('intval', $pdo->query('SELECT `imfImageID` FROM `imageManifestFiles`')->fetchAll(\PDO::FETCH_COLUMN))
);
$t->check(
    'the node is due, with no setting of a capture on',
    2 === (int)$pdo->query('SELECT `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = 1 AND `ivNodeID` = 1')->fetchColumn()
        && 0 === (int)$pdo->query("SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'IMAGEVERIFYREPAIR'")->fetchColumn()
);
$t->check('the session is closed', 0 === WidSsh::$open);
$t->check('read() then says index 2', 2 === ($read()['index'] ?? null));
$arch = static function () use ($pdo) {
    return $pdo->query('SELECT `imageArchID` FROM `images` WHERE `imageID` = 1')->fetchColumn();
};
$got = $import(4);
$t->check('another index can be imported after it, with its architecture', is_array($got) && 6 === $got['generation'] && 3 === (int)$arch());
$import(5);
$t->check('an architecture that FOG does not know is stored as none', null === $arch());
$seed();
$pdo->exec('DELETE FROM `imageVerifications`');
$import();
$t->check('a node with no verification row gets a due one', 2 === (int)$pdo->query('SELECT `ivRequested` FROM `imageVerifications`')->fetchColumn());

$seed();
chmod($folder, 0750);
chmod($file, 0600);
$before = $world();
$t->check('read() of a file that the web server cannot read works, and changes no mode', is_array($read()) && $before === $world());
$got = $import();
clearstatcache();
$t->check(
    'import() adds the bits that are missing, and no other: ' . json_encode($got),
    is_array($got) && 0755 === (fileperms($folder) & 07777) && 0604 === (fileperms($file) & 07777)
);
$log = (string)file_get_contents("$root.log");
$t->check(
    'the log has the node, the path and the old mode of each change',
    false !== strpos($log, "storage node node1: the mode of $folder changes from 750 to 755")
        && false !== strpos($log, "storage node node1: the mode of $file changes from 600 to 604")
);

// The first verification after the import, through the real service.
$verify = static function ($imageID = 1) use ($pdo, $root) {
    clearstatcache();
    // A request of the same second as the pass stays for the next one.
    $pdo->exec('UPDATE `imageVerifications` SET `ivRequestedAt` = NOW() - INTERVAL 1 MINUTE');
    $service =(new \ReflectionClass(\FOG\Service\ImageVerify::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(\FOG\Service\ImageVerify::class, '_verifyImage');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $method->invoke(
        $service,
        (object)['id' => 1, 'name' => 'node1', 'ftppath' => $root, 'isMaster' => 1, 'storagegroupID' => 1],
        $imageID,
        true
    );
    $result = $pdo->query(
        "SELECT `ivState`, `ivMessage`, `ivRequested` FROM `imageVerifications` WHERE `ivImageID` = $imageID AND `ivNodeID` = 1"
    )->fetch(\PDO::FETCH_NUM);
    $result[] = (int)$pdo->query("SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = $imageID")->fetchColumn();
    return $result;
};
$wimChanged = 'image.wim changed after it was imported, or its storage group has another master node now. This image cannot be deployed until you import the file again.';
$hourAgo = time() - 3600;
$seed();
touch($file, $hourAgo);
$import(2);
$got = $verify();
$t->check('the file of the import is verified: ' . json_encode($got), 'verified' === $got[0] && 1 === $got[3]);
touch($file, $hourAgo - 60);
$got = $verify();
$t->check('a later look asks the manifest, not the time: ' . json_encode($got), 'verified' === $got[0] && 1 === $got[3]);
foreach ([
    'another file of the same size' => static function () use ($file, $hourAgo) {
        touch($file, $hourAgo + 60);
    },
    'a file of another size with the same time' => static function () use ($file, $editions, $hourAgo) {
        file_put_contents($file, wimFile(array_reverse($editions)) . 'x');
        touch($file, $hourAgo);
    },
    // As the import stored it before this check.
    'an import with no file on record' => static function () {
        (new ImageArchiveManager())->recordCaptureSettings(new Image(1));
    },
] as $what => $change) {
    $seed();
    touch($file, $hourAgo);
    $import(2);
    $change();
    $got = $verify();
    $t->check(
        "$what gets no manifest, and the image says why: " . json_encode($got),
        ['notverified', $wimChanged, 0] === [$got[0], $got[1], $got[3]] && 0 === (int)$got[2]
    );
    $import(2);
    $got = $verify();
    $t->check("$what: a new import makes it right: " . json_encode($got), 'verified' === $got[0] && 1 === $got[3]);
}

// ------------------------------------------------------- 2. each refusal

$lost = '409 The storage node node1 could not be read over SSH. Nothing was changed.';
$noList = '409 FOG cannot read the list of editions in image.wim.';
$partial = '409 image.wim is not complete. Wait until the copy is done, or copy it again.';
$noNode = '409 The storage group with the newest copy of this image has no enabled master node.';
$badPath = '409 The path of this image is not a folder inside the image store. Correct the path first.';
$noFile = "409 There is no image.wim in $folder on the storage node node1. Copy the file there with that name.";
$notFile = '409 %s is not a regular file. Copy the file itself, not a link.';
$closed = '409 FOG cannot open %s on the storage node node1. Give the FOG user of that node read access to it.';
$changed = '409 image.wim changed while FOG read it. Wait until the copy is done, then try again.';
$noAccess = '409 The web server on the storage node cannot read %s. Give read access to others (chmod o+r on the file, o+rx on the folder).';
$badName = '409 The folder has a name that a WIM deploy cannot read: %s. Move it out of the folder.';
$notRegular = '409 The folder has an entry that is not a regular file: %s. Move it out of the folder.';
$sql = static function ($statement) use ($pdo) {
    return static function () use ($pdo, $statement) {
        $pdo->exec($statement);
    };
};
$write = static function (array $o) use ($file, $editions) {
    return static function () use ($file, $editions, $o) {
        file_put_contents($file, wimFile($editions, $o));
    };
};
$fail = static function ($call) {
    return static function () use ($call) {
        WidSsh::$fail = $call;
    };
};
$add = static function ($name) use ($folder) {
    return static function () use ($folder, $name) {
        touch("$folder/$name");
    };
};
$onRead = static function (callable $run) {
    return static function () use ($run) {
        WidSsh::$onRead = $run;
    };
};
$both = ['read', 'import'];
$cases = [
    'no image' => ['404 No such image.', $sql('DELETE FROM `images` WHERE `imageID` = 1'), $both],
    'a Partclone image' => [
        '409 Only a WIM image can import a WIM file.',
        $sql("UPDATE `images` SET `imageEngine` = 'partclone' WHERE `imageID` = 1"),
        $both
    ],
    'an empty path' => [$badPath, $sql("UPDATE `images` SET `imagePath` = '' WHERE `imageID` = 1"), $both],
    'a path with ..' => [$badPath, $sql("UPDATE `images` SET `imagePath` = '../win11' WHERE `imageID` = 1"), $both],
    'a master node that is off' => [$noNode, $sql("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0'"), $both],
    'a node that is no master' => [$noNode, $sql("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0'"), $both],
    'a group with no node' => [$noNode, $sql('DELETE FROM `nfsGroupMembers`'), $both],
    'an image on no group' => [$noNode, $sql('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 1'), $both],
    'a capture that lands' => [
        '409 A capture of this image is still landing. Try again when it is done.',
        $sql('UPDATE `imageGroupAssoc` SET `igaNewest` = 2, `igaNewestSince` = NOW() WHERE `igaImageID` = 1'),
        $both
    ],
    'another image on the folder' => [
        "409 Another image uses the folder $folder. Give this image a folder of its own.",
        $sql("UPDATE `images` SET `imagePath` = '/WIN11/' WHERE `imageID` = 3"),
        ['import']
    ],
    'no folder' => [$noFile, static function () use ($folder) {
        widRemove($folder);
    }, $both],
    'no file' => [$noFile, static function () use ($file) {
        unlink($file);
    }, $both],
    'a link' => [sprintf($notFile, $file), static function () use ($file, $root) {
        rename($file, "$root/real.wim");
        symlink("$root/real.wim", $file);
    }, $both],
    'a folder with the name image.wim' => [sprintf($notFile, $file), static function () use ($file) {
        unlink($file);
        mkdir($file);
    }, $both],
    'a file that FOG cannot open' => [sprintf($closed, $file), $fail('open'), $both],
    'a folder whose names FOG cannot read' => [sprintf($closed, $folder), $fail('list closed'), $both],
    'a folder that hides its file from FOG' => [sprintf($closed, $folder), $fail('stat file'), $both],
    'a folder that is a link' => [
        "409 $folder is a link, or not a folder. Copy the folder itself, not a link.",
        static function () use ($folder, $root) {
            rename($folder, "$root/real");
            symlink("$root/real", $folder);
        },
        $both
    ],
    'a name with a space' => [sprintf($badName, 'install notes.txt'), $add('install notes.txt'), $both],
    'a name that ends in .part' => [sprintf($badName, 'image.wim.part'), $add('image.wim.part'), $both],
    'a subfolder' => [sprintf($notRegular, 'drivers'), static function () use ($folder) {
        mkdir("$folder/drivers");
    }, $both],
    'a link beside the file' => [sprintf($notRegular, 'notes.txt'), static function () use ($folder, $file) {
        symlink($file, "$folder/notes.txt");
    }, $both],
    'a folder that the web server cannot read' => [sprintf($noAccess, $folder), static function () use ($folder) {
        chmod($folder, 0700);
        WidSsh::$fail = 'chmod';
    }, ['import']],
    // The mode of the folder is changed by then, and goes back.
    'a file that the web server cannot read' => [sprintf($noAccess, $file), static function () use ($folder, $file) {
        chmod($folder, 0700);
        chmod($file, 0600);
        WidSsh::$fail = 'chmod file';
    }, ['import']],
    // The session is gone after the first chmod: a new one puts it back.
    'a session that drops at the mode of the folder' => [$lost, static function () use ($folder) {
        chmod($folder, 0700);
        WidSsh::$fail = 'drops after chmod';
    }, ['import']],
    'a file of another type' => ['409 image.wim is not a WIM file.', $write(['magic' => 'MZ345678']), $both],
    'an ESD file' => [
        '409 This is an ESD file (solid compression), also when its name ends in .wim. Convert the edition you need on a Windows computer: '
            . 'dism /Export-Image /SourceImageFile:install.esd /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity',
        $write(['version' => 0xe00]),
        $both
    ],
    'a split file' => [
        '409 This is one part of a split WIM file (.swm). Export it to one file on a Windows computer: '
            . 'dism /Export-Image /SourceImageFile:install.swm /SWMFile:install*.swm /SourceIndex:N /DestinationImageFile:image.wim /Compress:max /CheckIntegrity',
        $write(['flags' => 0x8, 'parts' => 3]),
        $both
    ],
    'a write in progress' => [$partial, $write(['flags' => 0x40]), $both],
    'a file that is cut off' => [$partial, static function () use ($file) {
        file_put_contents($file, substr((string)file_get_contents($file), 0, 300));
    }, $both],
    'XML data with a DOCTYPE' => [$noList, $write(['xml' => '<!DOCTYPE x><WIM>' . implode('', $editions) . '</WIM>']), $both],
    'a size that changes in the read' => [$changed, $onRead(static function () use ($file) {
        file_put_contents($file, 'x', FILE_APPEND);
    }), $both],
    'a time that changes in the read' => [$changed, $onRead(static function () use ($file) {
        touch($file, time() - 100);
    }), $both],
    'no connection' => [$lost, $fail('connect'), $both],
    'a connect that throws' => [$lost, $fail('connect throws'), $both],
    'a session that drops at the stat' => [$lost, $fail('lstat'), $both],
    'a session that drops at the names' => [$lost, $fail('list'), $both],
    'a session that drops at the header' => [$lost, $fail('read 1'), $both],
    'a session that drops at the XML data' => [$lost, $fail('read 2'), $both],
    'a session that drops after the read' => [$lost, $fail('lstat after'), $both],
    'a session that drops at the size' => [$lost, $fail('size'), ['import']],
];
foreach ($cases as $what => list($want, $change, $calls)) {
    foreach ($calls as $call) {
        $seed();
        $change();
        $before = $world();
        $got = 'read' === $call ? $read() : $import();
        $t->check("$call(), $what: " . json_encode($got), $want === $got);
        $t->check("$call(), $what: no false word of a mode", false === strpos((string)@file_get_contents("$root.log"), 'was not put back'));
        $t->check("$call(), $what: nothing is changed, and no session is open", $before === $world() && 0 === WidSsh::$open);
    }
}
// Both sessions are gone, so the log says which mode is left.
$seed();
chmod($folder, 0700);
WidSsh::$fail = 'drops for good';
$got = $import();
$t->check(
    'a mode that cannot be put back is in the log: ' . json_encode($got),
    $lost === $got && false !== strpos((string)file_get_contents("$root.log"), "storage node node1: the mode of $folder was not put back to 700")
);
foreach ([6 => '400 image.wim has no index 6.', 3 => '409 Index 3 has no Windows installation that FOG can deploy.'] as $index => $want) {
    $seed();
    chmod($file, 0600);
    $before = $world();
    $got = $import($index);
    $t->check("index $index is refused, and the mode of the file stays: " . json_encode($got), $want === $got && $before === $world());
}
$seed();
$pdo->exec("UPDATE `images` SET `imagePath` = 'win11' WHERE `imageID` = 3");
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 2 WHERE `igaImageID` = 3');
$t->check('an image with the same path on a group of another node does not count', is_array($import()));

// ------------------------------------------------------- 3. two at once

$busy = '409 A capture, a WIM import or a remote pull is changing the files of the image Win11 Pro. Try again.';
$changed = '409 The image Win11 Pro changed during the import. Nothing was imported. Try again.';
foreach ([1, 2, 3] as $state) {
    $seed();
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`)'
        . " VALUES (1, 't', 2, $state, 1, 1)"
    );
    // This user does not see host 2, and its task counts all the same.
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.view', 'image.edit']]);
    \FOG\Auth\SiteScope::forgetCaches();
    $before = $world();
    $got = $import();
    $t->check(
        "a task in state $state refuses: " . json_encode($got),
        '409 This image has an active task. Wait for it or cancel it, then import again.' === $got && $before === $world()
    );
    $t->check("a task in state $state: the read works", is_array($read()));
}
foreach (['4, 1' => 'a task that is complete', '3, 2' => 'a task of another image'] as $values => $what) {
    $seed();
    $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskTypeID`, `taskStateID`, `taskImageID`) VALUES (1, 't', 2, 1, $values)");
    $t->check("$what does not", is_array($import()));
}

// Another connection has the lock of a landing, under the name that a
// capture gives it since #3531.
$lockName = 'fog_landing_' . md5('127.0.0.1|' . mb_strtolower(trim($folder, '/'), 'UTF-8'));
$other = wsafePdo($database);
$seed();
$other->query('SELECT GET_LOCK(' . $other->quote($lockName) . ', 0)')->fetchAll();
$before = $world();
$got = $import();
$t->check('a held folder lock refuses, before an SSH connect: ' . json_encode($got), $busy === $got && 0 === WidSsh::$connects && $before === $world());
$t->check('the read needs no lock', is_array($read()));
$other->query('SELECT RELEASE_LOCK(' . $other->quote($lockName) . ')')->fetchAll();
$t->check('the import works after it', is_array($import()));
$free = static function () use ($other, $lockName) {
    return 1 === (int)$other->query('SELECT IS_FREE_LOCK(' . $other->quote($lockName) . ')')->fetchColumn();
};
$t->check('and frees its lock', $free());
$import(6);
$t->check('a refusal frees it too', $free());

// A pull of this image into another storage group has the lock of the image,
// and the lock of a folder on another node (#3577).
$imageLock = 'fog_landing_' . md5($pdo->query('SELECT DATABASE()')->fetchColumn() . '|image|1');
$lockImage = static function () use ($other, $imageLock) {
    return 1 === (int)$other->query('SELECT GET_LOCK(' . $other->quote($imageLock) . ', 0)')->fetchColumn();
};
$unlockImage = static function () use ($other, $imageLock) {
    $other->query('SELECT RELEASE_LOCK(' . $other->quote($imageLock) . ')')->fetchAll();
};
$seed();
$t->check('the test holds the lock of the image', $lockImage());
$before = $world();
$got = $import();
$t->check(
    'a pull of the image on another node refuses the import as busy: ' . json_encode($got),
    $busy === $got && 0 === WidSsh::$connects && $before === $world()
);
$t->check('and the refused import keeps no folder lock', $free());
$unlockImage();
// The other order: while the import reads the file, that pull cannot have
// the image.
$seed();
$taken = null;
WidSsh::$onRead = static function () use ($lockImage, $unlockImage, &$taken) {
    $taken = $lockImage();
    if ($taken) {
        $unlockImage();
    }
};
$got = $import();
$t->check('an import holds the lock of the image, so a pull on another node waits', is_array($got) && false === $taken);
$t->check('and frees it', $lockImage());
$unlockImage();

// A picked image that never pulled has no generation on its link. An imported
// file is local content, so the first pull must not replace it (#3577).
$seed();
$pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 1');
$link = ['riLastSuccess' => null, 'riLocalGeneration' => null];
$generationNow = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `imageGeneration` FROM `images` WHERE `imageID` = 1')->fetchColumn();
};
$t->check('a picked image with no file is no conflict', null === \FOG\Service\RemotePull::conflict($link, $generationNow(), null));
$import();
$t->check(
    'after a real import, the first pull is a conflict',
    1 === $generationNow() && null !== \FOG\Service\RemotePull::conflict($link, $generationNow(), null)
);

// The path changes while the import waits for the lock.
$seed();
$proc = proc_open(
    [PHP_BINARY, __FILE__, '--move', $database, $lockName],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
    $pipes
);
$t->check('another process has the lock', "locked\n" === fgets($pipes[1]));
$got = $import();
array_map('fclose', $pipes);
proc_close($proc);
$t->check(
    'a path that changes during the wait refuses, and nothing is imported: ' . json_encode([$got, $row()]),
    $changed === $got && [1, 0, 4, 'other'] === $row() && 0 === WidSsh::$connects
);
// The storage pool changes during that wait (#3996). A change of the default
// keeps the image where it is, as StoragePaths::changeDefault() writes it. An
// image that is on another pool after the wait is not imported.
$newDefault = [
    'UPDATE `storageNodePaths` SET `snpDefault` = NULL WHERE `snpID` = 1',
    'UPDATE `storageNodePaths` SET `snpDefault` = 1 WHERE `snpID` = 2',
];
foreach ([
    'a new default with the image kept' => [
        array_merge(['INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 1, 1)'], $newDefault), null
    ],
    'a new default that takes the image' => [$newDefault, $changed],
    'a move that starts' => [
        ['INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES (1, 1, 1, 1)'],
        '409 The image is being moved on this storage node.'
    ],
] as $what => list($changes, $want)) {
    $seed();
    $pdo->prepare(
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpDefault`, `snpFilesystemUUID`) VALUES'
        . " (1, 1, ?, ?, 1, NULL), (2, 1, '/pool', '/pool', NULL, 'aaaa-0002')"
    )->execute([$root, $root]);
    $proc = proc_open(
        array_merge([PHP_BINARY, __FILE__, '--move', $database, $lockName], $changes),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
        $pipes
    );
    $held = "locked\n" === fgets($pipes[1]);
    $got = $import();
    array_map('fclose', $pipes);
    proc_close($proc);
    $t->check(
        "$what during the wait: " . json_encode($got),
        $held && (null === $want
            ? is_array($got) && $isRow([1, 1000, 5, 'win11'])
            : $want === $got && $isRow([1, 0, 4, 'win11']) && 0 === WidSsh::$connects)
    );
}
// And while the file is read: an edit of the image takes no folder lock.
$seed();
WidSsh::$onRead = $sql("UPDATE `images` SET `imagePath` = 'other' WHERE `imageID` = 1");
$got = $import();
$t->check(
    'a path that changes during the read refuses, and the new path stays: ' . json_encode([$got, $row()]),
    $changed === $got && [1, 0, 4, 'other'] === $row()
);

// The other order: an edit that loaded the image before the import, and
// saves after it.
foreach ([4 => 6, 0 => 2] as $generation => $want) {
    $seed();
    $pdo->exec("UPDATE `images` SET `imageGeneration` = $generation WHERE `imageID` = 1");
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    $Late = new Image(1);
    $import(2);
    $Late->set('path', 'moved')->save();
    $t->check(
        "a path edit of an image loaded at generation $generation clears an import that came between: " . json_encode($row()),
        $isRow([1, 0, $want, 'moved'])
    );
}

// ------------------------------------------------------- 4. the rollback

$general = '500 ' . \FOG\Router\Problem::genericText();
foreach (['imageGroupAssoc', 'tasks', 'imageManifestFiles', 'imageVerifications'] as $table) {
    $seed();
    chmod($file, 0600);
    $before = $world();
    $pdo->exec("RENAME TABLE `$table` TO `wid_away`");
    $got = $import(2);
    $pdo->exec("RENAME TABLE `wid_away` TO `$table`");
    $t->check(
        "a database error at $table is a 500 with the general text, and nothing is changed: " . json_encode($got),
        $general === $got && $before === $world() && 0 === WidSsh::$open && !PDODB::$throwOnQueryError
    );
}
$seed();
$before = $world();
$pdo->exec("CREATE TRIGGER `wid_no_save` BEFORE UPDATE ON `images` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'");
$got = $import(2);
$pdo->exec('DROP TRIGGER `wid_no_save`');
$t->check('a save that fails is a 500, and nothing is changed: ' . json_encode($got), $general === $got && $before === $world());

// --------------------------------- an image that waits for data (#3690)

$awaiting = static function () use ($seed, $pdo) {
    $seed();
    $pdo->exec('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1');
};
$dataState = static function () use ($pdo) {
    return (int)$pdo->query('SELECT `imageDataState` FROM `images` WHERE `imageID` = 1')->fetchColumn();
};
// Every write of the images table, as it changes the two columns.
$pdo->exec('CREATE TABLE `wid_writes` (`g0` INT, `g1` INT, `s0` INT, `s1` INT)');
$awaiting();
$pdo->exec(
    'CREATE TRIGGER `wid_log` BEFORE UPDATE ON `images` FOR EACH ROW INSERT INTO `wid_writes`'
    . ' VALUES (OLD.`imageGeneration`, NEW.`imageGeneration`, OLD.`imageDataState`, NEW.`imageDataState`)'
);
$got = $import(2);
$pdo->exec('DROP TRIGGER `wid_log`');
$t->check(
    'an import of an image that waits for data sets the data state to 0: ' . json_encode($got),
    is_array($got) && 0 === $dataState() && 5 === $row()[2]
);
$writes = $pdo->query('SELECT * FROM `wid_writes`')->fetchAll(\PDO::FETCH_NUM);
$moved = array_values(array_filter($writes, static function ($w) {
    return $w[0] !== $w[1] || $w[2] !== $w[3];
}));
$t->check(
    'the data state and the generation change in one write: ' . json_encode($moved),
    1 === count($moved) && [4, 5, 1, 0] === array_map('intval', $moved[0])
);
$pdo->exec('DROP TABLE `wid_writes`');
foreach ([
    'a file that does not parse' => [$write(['magic' => 'MZ345678']), 1],
    'an index that is not there' => [static function () {
    }, 6],
] as $what => list($change, $index)) {
    $awaiting();
    $change();
    $got = $import($index);
    $t->check(
        "$what: the import is refused and the image still waits for data: " . json_encode($got),
        is_string($got) && 1 === $dataState() && 4 === $row()[2]
    );
}
// Both tables are written after the save of the image, in its transaction.
foreach (['imageManifestFiles', 'imageVerifications'] as $table) {
    $awaiting();
    $pdo->exec("RENAME TABLE `$table` TO `wid_away`");
    $got = $import(2);
    $pdo->exec("RENAME TABLE `wid_away` TO `$table`");
    $t->check(
        "a database error at $table: the image still waits for data: " . json_encode($got),
        $general === $got && 1 === $dataState() && 4 === $row()[2]
    );
}

// ---------------------------------------------- 5. what resets the values

// A capture of the image, through the real checkout.
$capture = static function ($imageID = 1) use ($pdo, $root) {
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES (1, 't', 1, 3, 2, $imageID, 1, 1)"
    );
    mkdir("$root/dev/aabbccddee01", 0777, true);
    file_put_contents("$root/dev/aabbccddee01/image.wim", 'captured');
    file_put_contents("$root/dev/aabbccddee01/image.json", widJson(8));
    FogTestHarness::setStatic('FOGBase', 'Host', new Host(1));
    $_POST['mac'] = 'aa:bb:cc:dd:ee:01';
    $task = new Task(1);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach (['Task' => $task, 'Image' => $task->getImage(), 'StorageNode' => new StorageNode(1)] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    ob_start();
    $queue->checkout();
    return (string)ob_get_clean();
};
$seed();
$import(2);
$said = $capture();
$t->check(
    'a capture lands and sets the values back to 1 and 0: ' . json_encode([$said, $row()]),
    'captured' === @file_get_contents($file) && [1, 0, 6, 'win11'] === $row()
);
$stored = json_decode((string)$pdo->query('SELECT `imageCaptureSettings` FROM `images` WHERE `imageID` = 1')->fetchColumn(), true);
$t->check(
    'the capture has settings of its own, and not the file of the import: ' . json_encode($stored),
    6 === ($stored['generation'] ?? null) && !isset($stored['wimFile'])
);

// Another path: [engine, applied bytes, generation, a manifest at it, the
// generation after it].
foreach ([
    'an imported file' => ['wim', 500, 4, true, 5],
    'an imported file at generation 0' => ['wim', 500, 0, false, 1],
    'a captured WIM image' => ['wim', 0, 4, true, 5],
    'a captured WIM image with no manifest yet' => ['wim', 0, 4, false, 5],
    'a restored WIM image' => ['wim', 0, 0, true, 1],
    'a WIM image with no files yet' => ['wim', 0, 0, false, 0],
    'a Partclone image' => ['partclone', 0, 4, true, 4],
] as $what => list($engine, $applied, $generation, $manifest, $want)) {
    $seed();
    $index = $applied > 0 ? 6 : 1;
    $pdo->exec(
        "UPDATE `images` SET `imageEngine` = '$engine', `imageWimIndex` = $index, `imageWimAppliedBytes` = $applied,"
        . " `imageGeneration` = $generation WHERE `imageID` = 1"
    );
    $pdo->exec(
        $manifest
            ? "UPDATE `imageManifestFiles` SET `imfGeneration` = $generation WHERE `imfImageID` = 1"
            : 'DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1'
    );
    (new Image(1))->set('description', 'changed')->set('path', 'win11')->save();
    $t->check("$what: a save with the same path changes nothing", $isRow([$index, $applied, $generation, 'win11']));
    $Image = new Image(1);
    $Image->set('path', 'moved')->save();
    $t->check("$what: another path: " . json_encode($row()), $isRow([1, 0, $want, 'moved']));
    $Image->set('description', 'again')->save();
    $t->check("$what: the next save raises nothing", $isRow([1, 0, $want, 'moved']));
}
// One folder for plainPath(), and two on a node.
$seed();
(new Image(1))->set('path', 'WIN11')->save();
$t->check('another letter case is another path', [1, 0, 5, 'WIN11'] === $row());
// A slash at an end names the same folder (#3619).
foreach (['win11/', '/win11', '//win11//'] as $same) {
    $seed();
    $import(2);
    $before = $row();
    (new Image(1))->set('path', $same)->save();
    $got = $row();
    $t->check("the path $same keeps the import: " . json_encode($got), array_merge(array_slice($before, 0, 3), [$same]) === $got);
    (new Image(1))->set('path', 'win11')->save();
    $t->check("the path $same: and back", $before === $row());
}

// A task that runs reads the old folder: its disk is erased by then.
$inUse = '409 This image has an active task. Wait for it or cancel it, then change the path again.';
$task = static function ($state, $imageID = 1) use ($pdo) {
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`)'
        . " VALUES (1, 't', 2, $state, 1, $imageID)"
    );
};
$move = static function ($path = 'moved') use ($ask) {
    return $ask(static function () use ($path) {
        return (new Image(1))->set('description', 'mine')->set('path', $path)->save() instanceof Image;
    });
};
foreach ([1, 2, 3] as $state) {
    $seed();
    $task($state);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['image.view', 'image.edit']]);
    \FOG\Auth\SiteScope::forgetCaches();
    $before = $world();
    $got = $move();
    $t->check("a task in state $state refuses another path: " . json_encode($got), $inUse === $got && $before === $world());
    $t->check("a task in state $state: the same path saves", true === $move('win11') && [1, 0, 4, 'win11'] === $row());
}
$seed();
$task(3);
$pdo->exec('DELETE FROM `imageManifestFiles`');
$pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 1');
$t->check('a WIM image with no files yet refuses it too', $inUse === $move() && [1, 0, 0, 'win11'] === $row());
foreach ([
    'a task that is complete' => [4, 1, 'wim', 5],
    'a task of another image' => [3, 2, 'wim', 5],
    'a task of a Partclone image' => [3, 1, 'partclone', 4],
] as $what => list($state, $imageID, $engine, $want)) {
    $seed();
    $task($state, $imageID);
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$engine' WHERE `imageID` = 1");
    $t->check("$what does not", true === $move() && [1, 0, $want, 'moved'] === $row());
}

// A restore takes the values of its own generation, not of the image now.
$seed();
$import(2);
foreach ([
    2 => ['{"wimIndex":6,"wimAppliedBytes":777}', [6, 777]],
    3 => ['{"engine":"wim"}', [1, 0]],
    4 => [null, [1, 0]],
    5 => ['', [1, 0]],
] as $generation => list($recorded, $want)) {
    $pdo->prepare(
        'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`, `iaCaptureSettings`)'
        . " VALUES (1, ?, 1, 'archived', 10, '2026-12-14 08:00:00', ?)"
    )->execute([$generation, $recorded]);
    $got = $ask(static function () use ($generation) {
        return ImageGenerations::requestRestore(new Image(1), $generation);
    });
    $new = (int)$pdo->query('SELECT MAX(`imageID`) FROM `images`')->fetchColumn();
    $t->check(
        "a restore of generation $generation: " . json_encode([$got, $row($new)]),
        $new > 3 && $want === array_slice($row($new), 0, 2)
    );
    $pdo->exec("DELETE FROM `images` WHERE `imageID` = $new");
}
$t->check('the image itself keeps its import', [2, 20000000000, 5, 'win11'] === $row());
$settings = ImageArchiveManager::captureSettings(new Image(1));
$t->check('captureSettings() has both as whole numbers', 2 === $settings['wimIndex'] && 20000000000 === $settings['wimAppliedBytes']);

// A capture archives the import before Image Verify read it (#3619). The
// archive pass must not record the checksums of another file than the import's,
// and a restore of it must not be deployable with that index.
$uuid = 'wim-import-' . getmypid();
$server = ImageArchiveStore::serverDir($uuid);
$verifyLog = "$root.verify.log";
register_shutdown_function('widRemove', $verifyLog);
FogTestHarness::setStatic('ImageVerify', 'log', $verifyLog);
$settingsCache = FogTestHarness::getStatic('FOGBase', '_settingsCache');
FogTestHarness::setStatic('FOGBase', '_settingsCache', ['FOG_UUID' => ['value' => $uuid, 'ts' => time() + 86400]] + (array)$settingsCache);
$recordArchived = static function () use ($root, $server) {
    $service = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
    $method = new \ReflectionMethod(ImageVerify::class, '_archiveManifests');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    $store = ['root' => $root, 'nodeIDs' => [1], 'poolIDs' => [0], 'pools' => [], 'uuid' => null];
    $method->invoke($service, new ImageArchiveManager(), $store, $server);
};
// The manifest rows of one generation.
$recorded = static function ($imageID, $generation) use ($pdo) {
    return (int)$pdo->query("SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = $imageID AND `imfGeneration` = $generation")
        ->fetchColumn();
};
$nothing = static function () {
};
foreach ([
    'the file of the import' => ['wim', true, $nothing, true],
    'another file of the same size' => ['wim', true, static function () use ($file, $hourAgo) {
        touch($file, $hourAgo + 60);
    }, false],
    'a file of another size with the same time' => ['wim', true, static function () use ($file, $editions, $hourAgo) {
        file_put_contents($file, wimFile(array_reverse($editions)) . 'x');
        touch($file, $hourAgo);
    }, false],
    'a file that is gone' => ['wim', true, static function () use ($file, $folder) {
        rename($file, "$folder/other.wim");
    }, false],
    'an import with no file on record' => ['wim', true, static function () {
        (new ImageArchiveManager())->recordCaptureSettings(new Image(1));
    }, false],
    'a captured WIM image' => ['wim', false, $nothing, true],
    'a Partclone image' => ['partclone', false, $nothing, true],
] as $what => list($engine, $imported, $change, $good)) {
    $seed();
    @unlink($verifyLog);
    $pdo->exec("UPDATE `images` SET `imageArchiveKeep` = 5, `imageEngine` = '$engine', `imageGeneration` = 5 WHERE `imageID` = 1");
    touch($file, $hourAgo);
    if ($imported) {
        $pdo->exec('UPDATE `images` SET `imageGeneration` = 4 WHERE `imageID` = 1');
        $import(2);
    } else {
        // A capture of a WIM has this file too.
        clearstatcache();
        file_put_contents("$folder/image.json", widJson(filesize($file)));
        touch("$folder/image.json", $hourAgo);
        (new ImageArchiveManager())->recordCaptureSettings(new Image(1));
    }
    $change();
    $names = array_diff(scandir($folder), ['.', '..']);
    $held = array_combine($names, array_map(static function ($name) use ($folder) {
        return (string)file_get_contents("$folder/$name");
    }, $names));
    $said = $capture();
    $archived = $pdo->query('SELECT `iaGeneration`, `iaPendingPath`, `iaCaptureSettings` FROM `imageArchive`')->fetch(\PDO::FETCH_NUM);
    $t->check("$what: the capture archives generation 5: " . json_encode([$said, $archived]), $archived && 5 === (int)$archived[0]);
    $kept = json_decode((string)$archived[2], true);
    $t->check("$what: only an import keeps its file with the archive", $imported === isset($kept['wimFile'], $kept['wimFound']));
    touch("$root/.mntcheck");
    $store = new ImageArchiveStore($root, $server);
    $store->claim($uuid, ImageArchiveStore::localMachineId(), 'test');
    $t->check("$what: the generation is stored", $store->ingest((string)$archived[1], 1, 5));
    $pdo->exec("UPDATE `imageArchive` SET `iaState` = 'archived', `iaPendingPath` = ''");
    if ($good) {
        // The check cannot read its values: no checksums then.
        $pdo->exec('ALTER TABLE `imageArchive` CHANGE `iaCaptureSettings` `wid_away` text');
        $recordArchived();
        $pdo->exec('ALTER TABLE `imageArchive` CHANGE `wid_away` `iaCaptureSettings` text');
        $t->check("$what: a failed query records nothing", 0 === $recorded(1, 5));
        @unlink($verifyLog);
    }
    $recordArchived();
    $said = (string)@file_get_contents($verifyLog);
    $t->check(
        "$what: the archive pass " . ($good ? 'records the checksums' : 'records nothing, and says why') . ': ' . $said,
        $good ? count($held) === $recorded(1, 5) : 0 === $recorded(1, 5) && false !== strpos($said, $wimChanged)
    );

    // The restore, up to the image that it enables. With and without the
    // manifest of the source: a restore can run before the archive pass.
    foreach ($good ? ['manifest', 'ingest'] : ['ingest'] as $checked) {
        $pdo->exec("UPDATE `images` SET `imageName` = CONCAT('Win11 ', '$checked'), `imagePath` = 'win11$checked' WHERE `imageID` = 1");
        if ('ingest' === $checked) {
            $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
        }
        $got = $ask(static function () {
            return ImageGenerations::requestRestore(new Image(1), 5);
        });
        $new = (int)($got['imageID'] ?? 0);
        $restoreID = (int)($got['restoreID'] ?? 0);
        $pdo->exec("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = $restoreID");
        $files = ImageArchiveStore::doneManifest($root, $server, 1, 5, ImageArchiveStore::readDone($root, $server, 1, 5));
        if ('ingest' === $checked) {
            $pdo->exec('ALTER TABLE `imageArchive` CHANGE `iaCaptureSettings` `wid_away` text');
            $failed = $ask(static function () use ($restoreID, $new, $files, $checked) {
                (new ImageRestoreManager())->finishPlace($restoreID, $new, 0, $files, $checked);
                return true;
            });
            $pdo->exec('ALTER TABLE `imageArchive` CHANGE `wid_away` `iaCaptureSettings` text');
            $t->check(
                "$what: a restore whose check fails enables no image: " . json_encode($failed),
                true !== $failed && 0 === $recorded($new, 0)
                    && 0 === (int)$pdo->query("SELECT `imageEnabled` FROM `images` WHERE `imageID` = $new")->fetchColumn()
            );
        }
        $ask(static function () use ($restoreID, $new, $files, $checked) {
            (new ImageRestoreManager())->finishPlace($restoreID, $new, 0, $files, $checked);
        });
        $done = $pdo->query(
            "SELECT `irState`, `irMessage`, `imageEnabled`, `imagePath` FROM `imageRestore` JOIN `images` ON `imageID` = `irNewImageID` WHERE `irID` = $restoreID"
        )->fetch(\PDO::FETCH_NUM);
        $t->check(
            "$what: the restore ($checked) is done" . ($good ? '' : ', and says why it has no checksums') . ': ' . json_encode($done),
            ['done', $good ? '' : $wimChanged, 1] === [$done[0], $done[1], (int)$done[2]] && ($good ? count($held) : 0) === $recorded($new, 0)
        );
        mkdir("$root/$done[3]");
        foreach ($held as $name => $bytes) {
            file_put_contents("$root/$done[3]/$name", $bytes);
            touch("$root/$done[3]/$name", $hourAgo);
        }
        $got = $verify($new);
        $t->check(
            "$what: Image Verify " . ($good ? 'verifies the restored image' : 'leaves the restored image not verified') . ': ' . json_encode($got),
            $good
                ? 'verified' === $got[0] && count($held) === $got[3] && [1] === DeployPolicy::verifiedNodeIDs($new, [1])
                : 'notverified' === $got[0] && 0 === $got[3] && [] === DeployPolicy::verifiedNodeIDs($new, [1])
        );
        $pdo->exec("DELETE FROM `images` WHERE `imageID` = $new");
    }
}

// Archives with no settings on record. The file of an import has no
// image.json, so its lost index shows; a capture of FOG has one.
$wimUnknown = 'FOG did not capture this WIM image, and has no record of an import. This image cannot be deployed until you click Read file and then Import on its WIM File tab.';
$contents = static function ($dir) {
    $found = [];
    foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
        if (is_file("$dir/$name")) {
            $found[$name] = (string)file_get_contents("$dir/$name");
        }
    }
    return $found;
};
// Stores one pending generation, as the service does, and runs the pass.
$archiveOne = static function ($imageID, $generation) use ($pdo, $root, $server, $uuid, $recordArchived, $recorded, $verifyLog) {
    @unlink($verifyLog);
    touch("$root/.mntcheck");
    $store = new ImageArchiveStore($root, $server);
    $store->claim($uuid, ImageArchiveStore::localMachineId(), 'test');
    $found = $pdo->query("SELECT `iaPendingPath`, `iaCaptureSettings` FROM `imageArchive` WHERE `iaImageID` = $imageID AND `iaGeneration` = $generation")
        ->fetch(\PDO::FETCH_NUM);
    $stored = $found && $store->ingest((string)$found[0], $imageID, $generation);
    $pdo->exec("UPDATE `imageArchive` SET `iaState` = 'archived', `iaPendingPath` = '' WHERE `iaImageID` = $imageID AND `iaGeneration` = $generation");
    $recordArchived();
    return [$stored, $found ? $found[1] : false, $recorded($imageID, $generation), (string)@file_get_contents($verifyLog)];
};
// Restores it, with its files, and asks for a verification as an admin does.
$restoreOne = static function ($imageID, $generation, array $held) use ($pdo, $root, $server, $hourAgo, $recorded, $verify) {
    $got = ImageGenerations::requestRestore(new Image($imageID), $generation);
    $new = (int)$got['imageID'];
    $pdo->exec("UPDATE `imageRestore` SET `irState` = 'placing' WHERE `irID` = " . (int)$got['restoreID']);
    $files = ImageArchiveStore::doneManifest(
        $root,
        $server,
        $imageID,
        $generation,
        ImageArchiveStore::readDone($root, $server, $imageID, $generation)
    );
    (new ImageRestoreManager())->finishPlace(
        (int)$got['restoreID'],
        $new,
        0,
        $files,
        $recorded($imageID, $generation) > 0 ? 'manifest' : 'ingest'
    );
    $path = (string)$pdo->query("SELECT `imagePath` FROM `images` WHERE `imageID` = $new")->fetchColumn();
    mkdir("$root/$path");
    foreach ($held as $name => $bytes) {
        file_put_contents("$root/$path/$name", $bytes);
        touch("$root/$path/$name", $hourAgo);
    }
    $message = (string)$pdo->query('SELECT `irMessage` FROM `imageRestore` WHERE `irID` = ' . (int)$got['restoreID'])->fetchColumn();
    $pdo->exec("REPLACE INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivRequested`) VALUES ($new, 1, 0, 'notverified', 1)");
    $pdo->exec("UPDATE `images` SET `imageArchiveKeep` = 5 WHERE `imageID` = $new");
    return [$new, $path, $message, $verify($new)];
};
$isBlocked = static function (array $restored, $text) {
    return $text === $restored[2] && ['notverified', $text, 0] === [$restored[3][0], $restored[3][1], $restored[3][3]]
        && [] === DeployPolicy::verifiedNodeIDs($restored[0], [1]);
};
$isGood = static function (array $restored) {
    return '' === $restored[2] && 'verified' === $restored[3][0] && [1] === DeployPolicy::verifiedNodeIDs($restored[0], [1]);
};
$start = static function () use ($seed, $pdo, $file, $hourAgo) {
    $seed();
    $pdo->exec('UPDATE `images` SET `imageArchiveKeep` = 5 WHERE `imageID` = 1');
    touch($file, $hourAgo);
};
foreach (['unchanged' => false, 'replaced' => true] as $what => $replace) {
    // Another FOG server has the archive folder, so the hand-off fails. The
    // next capture takes the copy too, when the settings are of another one.
    $start();
    $import(2);
    if ($replace) {
        file_put_contents($file, wimFile(array_reverse($editions)) . 'x');
    }
    $held = $contents($folder);
    mkdir("$root/.chunks/$server", 0777, true);
    file_put_contents("$root/.chunks/$server/owner", "$uuid another-machine another\n");
    $capture();
    $none = (int)$pdo->query('SELECT COUNT(*) FROM `imageArchive`')->fetchColumn();
    unlink("$root/.chunks/$server/owner");
    $capture();
    $got = $archiveOne(1, 5);
    $t->check(
        "an import ($what) that is archived late has no settings, and gets no checksums: " . json_encode([$none, $got]),
        [0, true, null, 0] === [$none, $got[0], $got[1], $got[2]] && false !== strpos($got[3], $wimUnknown)
    );
    $restored = $restoreOne(1, 5, $held);
    $t->check("$what: a manual Verify of its restore records none, and says why: " . json_encode($restored), $isBlocked($restored, $wimUnknown));
    $got = $ask(static function () use ($restored) {
        return WimImport::import($restored[0], 2);
    });
    $got = [$got, $verify($restored[0])];
    $t->check("$what: a new import of the restored file makes it right: " . json_encode($got), is_array($got[0]) && 'verified' === $got[1][0]);
    // A manifest of the source, from before this rule, proves the files only.
    (new ImageManifestFileManager())->replace(1, 5, ['image.wim' => [
        'size' => strlen($held['image.wim']), 'sha256' => hash('sha256', $held['image.wim']),
    ]]);
    $pdo->exec("UPDATE `images` SET `imageName` = 'again', `imagePath` = 'again' WHERE `imageID` = 1");
    $restored = $restoreOne(1, 5, $held);
    $t->check("$what: a manifest of the source changes nothing: " . json_encode($restored), $isBlocked($restored, $wimUnknown));

    // The settings read throws at the hand-off.
    $start();
    $import(2);
    if ($replace) {
        file_put_contents($file, wimFile(array_reverse($editions)) . 'x');
    }
    $held = $contents($folder);
    $pdo->exec(
        "UPDATE `images` SET `imageCaptureSettings` = REPLACE(`imageCaptureSettings`, '\"settings\":{', '\"settings\":{\"wid\":1e999,') WHERE `imageID` = 1"
    );
    $capture();
    $got = $archiveOne(1, 5);
    $t->check(
        "an import ($what) whose settings cannot be read gets no checksums: " . json_encode($got),
        [true, null, 0] === [$got[0], $got[1], $got[2]] && false !== strpos($got[3], $wimUnknown)
    );
    $restored = $restoreOne(1, 5, $held);
    $t->check("$what: nor does its restore: " . json_encode($restored), $isBlocked($restored, $wimUnknown));

    // A capture over a restored import, which is at generation 0.
    $start();
    $import(2);
    if ($replace) {
        file_put_contents($file, wimFile(array_reverse($editions)) . 'x');
    }
    $held = $contents($folder);
    $capture();
    $archiveOne(1, 5);
    list($first, , , $state) = $restoreOne(1, 5, $held);
    $capture($first);
    $got = $archiveOne($first, 0);
    $t->check(
        "a restored import ($what) that is captured over keeps its settings: " . json_encode([$state, $got]),
        true === $got[0] && 2 === (json_decode((string)$got[1], true)['wimIndex'] ?? 0) && ($replace ? 0 : 1) === $got[2]
    );
    $restored = $restoreOne($first, 0, $held);
    $t->check(
        "$what: its restore has the index, and " . ($replace ? 'no deploy can use it' : 'is verified') . ': ' . json_encode([$row($restored[0]), $restored]),
        [2, 20000000000] === array_slice($row($restored[0]), 0, 2) && ($replace ? $isBlocked($restored, $wimChanged) : $isGood($restored))
    );
}
// Captures of an older release: no settings, and nothing changes for them.
foreach ([
    'Partclone' => ['partclone', ['d1p1.img' => 'part', 'd1.partitions' => 'sfdisk']],
    'WIM' => ['wim', ['image.wim' => 'captured before', 'image.json' => widJson(15)]],
] as $what => list($engine, $held)) {
    $start();
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$engine', `imageGeneration` = 5 WHERE `imageID` = 1");
    unlink($file);
    foreach ($held as $name => $bytes) {
        file_put_contents("$folder/$name", $bytes);
        touch("$folder/$name", $hourAgo);
    }
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    $got = $verify();
    $t->check("a $what capture with no settings is verified: " . json_encode($got), 'verified' === $got[0] && 2 === $got[3]);
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    $capture();
    $got = $archiveOne(1, 5);
    $t->check("a $what capture with no settings gets its checksums from the archive: " . json_encode($got), [true, null, 2] === array_slice($got, 0, 3));
    $restored = $restoreOne(1, 5, $held);
    $t->check("a $what capture with no settings: its restore is verified: " . json_encode($restored), $isGood($restored));
    $kept = $pdo->query("SELECT `imageCaptureSettings` FROM `images` WHERE `imageID` = $restored[0]")->fetchColumn();
    $t->check("a $what restore records no settings, so no unknown architecture: " . json_encode($kept), null === $kept);
}
// A WIM file with no import and no image.json is no FOG capture. $verify() is
// what a click on Verify asks for.
$noImport = static function ($what, $folder) use ($t, $pdo, $verify, $wimUnknown, $capture, $archiveOne) {
    $request = static function () use ($pdo) {
        $pdo->exec("REPLACE INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivRequested`) VALUES (1, 1, 0, 'notverified', 1)");
    };
    $refused = static function (array $got) use ($wimUnknown) {
        return ['notverified', $wimUnknown] === [$got[0], $got[1]] && [] === DeployPolicy::verifiedNodeIDs(1, [1]);
    };
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    $request();
    $got = $verify();
    $t->check("$what is not verified, and no deploy can use it: " . json_encode($got), $refused($got) && 0 === $got[3]);
    // A manifest that an older release made of the same file.
    $generation = (int)(new Image(1))->get('generation');
    (new ImageManifestFileManager())->replace(1, $generation, ['image.wim' => [
        'size' => filesize("$folder/image.wim"), 'sha256' => hash_file('sha256', "$folder/image.wim")
    ]]);
    $request();
    $got = $verify();
    $t->check("$what, with an older manifest of it, is not either: " . json_encode($got), $refused($got));
    // The settings are on record with no import, and that changes nothing.
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    (new ImageArchiveManager())->recordCaptureSettings(new Image(1));
    $capture();
    $got = $archiveOne(1, $generation);
    $t->check(
        "$what gets no checksums from the archive: " . json_encode($got),
        true === $got[0] && is_string($got[1]) && 0 === $got[2] && false !== strpos($got[3], $wimUnknown)
    );
};
$start();
$import(2);
$verify();
rename($folder, "$root/moved");
(new Image(1))->set('path', 'moved')->save();
$noImport('an import that got another path', "$root/moved");
$start();
$pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 1');
$noImport('a file that was copied to a new image', $folder);
// The image.json of an old capture, beside another image.wim: the size in it
// is of the old file.
$oldJson = static function ($folder, $what, $manifest) use ($t, $pdo, $verify, $wimUnknown, $contents, $capture, $archiveOne, $restoreOne) {
    $generation = (int)(new Image(1))->get('generation');
    $held = $contents($folder);
    $pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
    if ($manifest) {
        (new ImageManifestFileManager())->replace(1, $generation, array_map(static function ($bytes) {
            return ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }, $held));
    }
    $pdo->exec("REPLACE INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivRequested`) VALUES (1, 1, 0, 'notverified', 1)");
    $got = $verify();
    $t->check(
        "$what is not verified, and no deploy can use it: " . json_encode($got),
        ['notverified', $wimUnknown] === [$got[0], $got[1]] && [] === DeployPolicy::verifiedNodeIDs(1, [1])
    );
    // The archive and the restore see only the names. The first verification
    // of the restored image reads the file.
    $capture();
    $archiveOne(1, $generation);
    $pdo->exec("UPDATE `images` SET `imageName` = 'again', `imagePath` = 'again' WHERE `imageID` = 1");
    $restored = $restoreOne(1, $generation, $held);
    $t->check(
        "$what: its restore is refused at the first verification: " . json_encode($restored),
        ['notverified', $wimUnknown] === [$restored[3][0], $restored[3][1]] && [] === DeployPolicy::verifiedNodeIDs($restored[0], [1])
    );
};
foreach (['' => false, ', with an older manifest' => true] as $and => $manifest) {
    $start();
    file_put_contents("$folder/image.json", widJson(8));
    touch("$folder/image.json", $hourAgo);
    $import(2);
    $got = $verify();
    $t->check('an import over an old capture is verified' . $and . ': ' . json_encode($got), 'verified' === $got[0]);
    rename($folder, "$root/moved");
    (new Image(1))->set('path', 'moved')->save();
    $oldJson("$root/moved", 'an import over an old capture that got another path' . $and, $manifest);
    $start();
    $pdo->exec('UPDATE `images` SET `imageGeneration` = 0 WHERE `imageID` = 1');
    file_put_contents("$folder/image.json", widJson(8));
    touch("$folder/image.json", $hourAgo);
    $oldJson($folder, 'a new image on a captured folder with another image.wim' . $and, $manifest);
}
// A capture that lost its image.json has failed, and says which file.
$start();
file_put_contents("$folder/image.json", widJson(filesize($file)));
touch("$folder/image.json", $hourAgo);
$pdo->exec('DELETE FROM `imageManifestFiles` WHERE `imfImageID` = 1');
$got = [$verify()[0]];
unlink("$folder/image.json");
$got[] = $verify()[0];
$t->check('a capture that lost its image.json is failed: ' . json_encode($got), ['verified', 'failed'] === $got);
FogTestHarness::setStatic('FOGBase', '_settingsCache', $settingsCache);

// A task that is made while the save runs (#3619), on two connections. The
// tables of this database have no foreign key, so each one runs with the key
// of a real server too: the task then waits for the row of the image.
$race = static function ($order, callable $save) use ($database, $pdo) {
    if ('after' === $order) {
        $pdo->exec('CREATE TRIGGER `wid_slow` BEFORE UPDATE ON `images` FOR EACH ROW SET @wid = SLEEP(1)');
    }
    $proc = proc_open([PHP_BINARY, __FILE__, '--task', $database, $order], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $got = $save();
    $said = trim((string)fgets($pipes[1]));
    array_map('fclose', $pipes);
    proc_close($proc);
    $pdo->exec('DROP TRIGGER IF EXISTS `wid_slow`');
    return [$got, $said];
};
$importUse = '409 This image has an active task. Wait for it or cancel it, then import again.';
// From 11.6.2 on, MariaDB refuses the read of a row that is newer than the
// snapshot of the transaction. That refuses the save too, with another text.
$isolates = [] !== $pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetchAll()
    && 1 === (int)$pdo->query('SELECT @@innodb_snapshot_isolation')->fetchColumn();
$refused = static function ($got, $text) use ($isolates) {
    return $text === $got || ($isolates && true !== $got && !is_array($got));
};
foreach ([false, true] as $key) {
    $with = $key ? ' (with the foreign key)' : '';
    $seed();
    if ($key) {
        $pdo->exec(
            'ALTER TABLE `tasks` ADD CONSTRAINT `fk_tasks_taskImageID` FOREIGN KEY (`taskImageID`)'
            . ' REFERENCES `images` (`imageID`) ON DELETE SET NULL'
        );
    }
    $got = $race('after', $move);
    $t->check("a task made during a path change starts after it$with: " . json_encode($got), [true, '5 moved'] === $got);
    $seed();
    $got = $race('after', static function () use ($import) {
        return is_array($import(2));
    });
    $t->check("a task made during an import starts after it$with: " . json_encode($got), [true, '5 win11'] === $got);
    if ($key) {
        foreach (['a path change' => [$move, $inUse], 'an import' => [$import, $importUse]] as $what => list($save, $refusal)) {
            $seed();
            $before = $world();
            $got = $race('before', $save);
            $t->check("a task made just before $what refuses it: " . json_encode($got), $refused($got[0], $refusal) && '4 win11' === $got[1] && $before === $world());
        }
        // The new task waits for the row of the image before the check runs.
        // Most tasks are done and of this image, so another index looks better.
        $seed();
        $pdo->exec(
            'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES '
            . implode(',', array_map(static function ($id) {
                return "($id, 'old', 2, 4, 1, 1)";
            }, range(1001, 1500)))
        );
        $pdo->query('ANALYZE TABLE `tasks`')->fetchAll();
        $proc = null;
        $pipes = [];
        $got = $ask(static function () use ($database, $pdo, $move, $other, &$proc, &$pipes) {
            return FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($database, $pdo, $move, $other, &$proc, &$pipes) {
                $pdo->query('SELECT 1 FROM `images` WHERE `imageID` = 1 FOR UPDATE')->fetchAll();
                $proc = proc_open([PHP_BINARY, __FILE__, '--task', $database, 'now'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
                fgets($pipes[1]);
                for ($i = 0, $waits = 0; $i < 500 && $waits < 1; $i++) {
                    usleep(20000);
                    $waits = (int)$other->query(
                        "SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `INFO` LIKE 'INSERT INTO `tasks`%' AND `DB` = DATABASE()"
                    )->fetchColumn();
                }
                // It is in the statement. Give it the time to reach the lock.
                usleep(300000);
                return [$waits, $move()];
            });
        });
        $said = trim((string)fgets($pipes[1]));
        array_map('fclose', $pipes);
        proc_close($proc);
        $t->check(
            'a task that waits for the image is no deadlock: ' . json_encode([$got, $said]),
            [1, true] === $got && '5 moved' === $said
        );
    }
    // The task arrives while the import reads the file.
    $seed();
    $before = $world();
    WidSsh::$onRead = $sql("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (1, 't', 2, 1, 1, 1)");
    $got = $import(2);
    $t->check("a task made while the import reads refuses it$with: " . json_encode($got), $importUse === $got && $before === $world());
    // The caller has a transaction that is older than the task.
    $seed();
    $before = $world();
    $got = $ask(static function () use ($other, $move) {
        return FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($other, $move) {
            (new Image(1))->hasActiveTask();
            $other->exec("INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (1, 't', 2, 1, 1, 1)");
            $got = $move();
            if (true !== $got) {
                throw new \RuntimeException((string)$got);
            }
            return $got;
        });
    });
    $t->check(
        "a path change in an older transaction sees the task$with: " . json_encode($got),
        $refused($got, "0 $inUse") && $before === $world()
    );
    // The check itself fails.
    $seed();
    $before = $world();
    $pdo->exec('RENAME TABLE `tasks` TO `wid_away`');
    $got = $move();
    $pdo->exec('RENAME TABLE `wid_away` TO `tasks`');
    $t->check("a path change whose check fails is not saved$with: " . json_encode($got), false === $got && $before === $world());
    WidSsh::$onRead = $sql('RENAME TABLE `tasks` TO `wid_away`');
    $got = $import(2);
    $pdo->exec('RENAME TABLE `wid_away` TO `tasks`');
    $t->check("an import whose second check fails is a 500$with: " . json_encode($got), $general === $got && $before === $world());
}
$pdo->exec('ALTER TABLE `tasks` DROP FOREIGN KEY `fk_tasks_taskImageID`');
// No key and no index, as after a schema step that could not add them.
$pdo->exec('ALTER TABLE `tasks` DROP INDEX `fk_tasks_taskImageID`');
$seed();
$t->check('with no index on the image of a task, another path works', true === $move());
$seed();
$task(1);
$t->check('and an active task refuses it', $inUse === $move());
$pdo->exec('ALTER TABLE `tasks` ADD INDEX `fk_tasks_taskImageID` (`taskImageID`)');

// ----------------------------------------- 6. the APIs and the page

$_SERVER['REQUEST_METHOD'] = 'POST';
// The page subs check it themselves, which EfdPageStub does not reach.
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wid-token';
$mark = tempnam(sys_get_temp_dir(), 'wid');
register_shutdown_function(static function () use ($mark) {
    @unlink($mark);
});
// One HTTP request: [status, body, was an SSH session opened].
$http = static function ($method, $uri, $body = '', $verb = 'edit', $deny = false) use ($database, $mark) {
    @unlink($mark);
    $r = wsafeRequest(
        __FILE__,
        $database,
        $method,
        $uri,
        $body,
        ['HTTP_AUTHORIZATION' => "Bearer fog_wid_$verb", 'WID_CONNECTED' => $mark] + ($deny ? ['WID_DENY' => '1'] : []),
        false
    );
    clearstatcache();
    return [$r['status'], json_decode($r['body'], true) ?: [$r['body'], $r['log']], file_exists($mark)];
};
// One page sub, with the same answer. With no $fileId it is of the file now.
$page = static function ($sub, $index = 0, $can = 'edit', ?string $fileId = null) use ($read) {
    clearstatcache();
    WidPage::$index = $index;
    WidPage::$fileId = $fileId ?? ('importwim' === $sub ? $read()['fileId'] ?? '' : '');
    WidSsh::$connects = 0;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ["image.$can"]]);
    try {
        (new WidPage())->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body, WidSsh::connected()];
    }
    return [0, [], false];
};
$imports = [
    'unversioned' => static function ($index, ...$more) use ($http) {
        return $http('POST', '/fog/image/1/wim', "{\"index\": $index}", ...$more);
    },
    'v1' => static function ($index, ...$more) use ($http) {
        return $http('POST', '/fog/api/v1/image/1/wim', "{\"index\": $index}", ...$more);
    },
    'v2' => static function ($index, ...$more) use ($http) {
        return $http('POST', '/fog/api/v2/images/1/actions/import-wim', "{\"index\": $index}", ...$more);
    },
];
$reads = [
    'unversioned' => ['GET', '/fog/image/1/wim'],
    'v1' => ['GET', '/fog/api/v1/image/1/wim'],
    'v2' => ['POST', '/fog/api/v2/images/1/actions/read-wim'],
];
$rowOf2 = 'image.wim.imported|image|1|Win11 Pro|image.edit|allowed|index 2';
// What can happen between the read of a file and the import of its index.
$changedText = 'The folder or the file changed after Read file. Click Read file again, then select the index.';
$swapped = wimFile(array_merge(
    [wimImage(1, 'raw', 'Professional', ['display' => 'Windows 11 Pro &amp; more', 'bytes' => 20000000000]), wimImage(2, 'Windows 11 Home', 'Core')],
    array_slice($editions, 2)
));
$changes = [
    'index 1 and 2 swapped in a file of the same size' => static function () use ($file, $swapped) {
        file_put_contents($file, $swapped);
        touch($file, time() + 60);
    },
    'the path of a folder with another WIM' => static function () use ($pdo, $root, $swapped) {
        mkdir("$root/other");
        file_put_contents("$root/other/image.wim", $swapped);
        $pdo->exec("UPDATE `images` SET `imagePath` = 'other' WHERE `imageID` = 1");
    },
];
$seed();
$t->check('the swapped file has the same size', filesize($file) === strlen($swapped));
foreach ($imports as $api => $call) {
    // $call puts the text after "index": in the body, so more fields fit.
    list($method, $uri) = $reads[$api];
    foreach ($changes as $what => $change) {
        $seed();
        $fileId = $http($method, $uri)[1]['fileId'] ?? '';
        $change();
        $before = $world();
        list($status, $body) = $call("2, \"fileId\": \"$fileId\"");
        $t->check(
            "$api refuses the fileId of the read after $what, and changes nothing: " . json_encode([$status, $body]),
            409 === $status && false !== strpos((string)json_encode($body), $changedText) && $before === $world() && [] === $audits()
        );
        list($status, $body) = $call('2');
        $t->check("$api without a fileId imports after $what: " . json_encode([$status, $body]), 202 === $status);
    }
    $seed();
    $before = $world();
    foreach (['null', '5', 'true', '["a"]', '{}'] as $bad) {
        list($status, $body, $ssh) = $call("2, \"fileId\": $bad");
        $t->check(
            "$api refuses the fileId $bad before an SSH connect: " . json_encode([$status, $body]),
            ('v2' === $api ? 422 : 400) === $status && !$ssh && false !== strpos((string)json_encode($body), 'fileId')
        );
    }
    list($status, $body) = $call('2, "fileId": ""');
    $t->check("$api refuses an empty fileId: " . json_encode([$status, $body]), 409 === $status);
    $t->check("$api: no refused fileId changes anything", $before === $world() && [] === $audits());
    $fileId = $http($method, $uri)[1]['fileId'] ?? '';
    list($status, $body) = $call("2, \"fileId\": \"$fileId\"");
    $t->check(
        "$api imports with the fileId of the read: " . json_encode([$status, $body]),
        '' !== $fileId && 202 === $status && [2, 20000000000, 5, 'win11'] === $row()
    );
}
foreach ($imports as $api => $call) {
    $seed();
    list($status, $body) = $call('2');
    $t->check(
        "$api imports index 2 with 202: " . json_encode([$status, $body]),
        202 === $status && 2 === ($body['index'] ?? 0) && 5 === ($body['generation'] ?? 0) && [2, 20000000000, 5, 'win11'] === $row()
    );
    $t->check("$api writes one audit row: " . json_encode($audits()), [$rowOf2] === $audits());

    $seed();
    $before = $world();
    foreach (['0', '-1', '"6"', '6.0', '1.5', 'null', 'true', '[1]'] as $bad) {
        list($status, $body, $ssh) = $call($bad);
        $t->check(
            "$api refuses index $bad before an SSH connect: " . json_encode([$status, $body]),
            ('v2' === $api ? 422 : 400) === $status && !$ssh
                && ('v2' === $api || 'index must be a whole number, 1 or more.' === ($body['error'] ?? $body['detail'] ?? ''))
        );
    }
    foreach (['6' => ['v2' === $api ? 422 : 400, 'image.wim has no index 6.'], '3' => [409, 'Index 3 has no Windows']] as $index => list($code, $text)) {
        list($status, $body) = $call((string)$index);
        $t->check(
            "$api refuses index $index with $code: " . json_encode([$status, $body]),
            $code === $status && false !== strpos((string)json_encode($body), $text)
        );
    }
    list($status, $body, $ssh) = $call('2', 'view');
    $t->check("$api: no image.edit is 403, before an SSH connect: $status", 403 === $status && !$ssh);
    list($status, $body, $ssh) = $call('2', 'edit', true);
    $t->check(
        "$api: an image outside the scope is refused before an SSH connect: $status",
        ('unversioned' === $api ? 403 : 404) === $status && !$ssh
    );
    $t->check("$api: a refusal changes nothing and writes no audit row", $before === $world() && [] === $audits());

    list($method, $uri) = $reads[$api];
    list($status, $body) = $http($method, $uri);
    $keys = ['index', 'name', 'edition', 'v2' === $api ? 'architecture' : 'arch', 'appliedBytes', 'refusal'];
    $t->check(
        "$api reads the file with 200: " . json_encode([$status, $body]),
        200 === $status && ['folder', 'nodeName', 'fileBytes', 'fileId', 'index', 'editions'] === array_slice(array_keys($body), 0, 6)
            && 5 === count($body['editions']) && $keys === array_keys($body['editions'][0])
    );
    $t->check("$api: a read writes no audit row", [] === $audits() && $before === $world());
    list($status, , $ssh) = $http($method, $uri, '', 'view');
    $t->check("$api: a read without image.edit is 403: $status", 403 === $status && !$ssh);
    list($status, , $ssh) = $http($method, $uri, '', 'edit', true);
    $t->check("$api: a read outside the scope: $status", ('unversioned' === $api ? 403 : 404) === $status && !$ssh);
}
// The code of each refusal, as a client gets it.
$code = static function (callable $call) {
    try {
        $call();
    } catch (RouteProblem $e) {
        $own = json_decode((string)$e->body(), true)['code'] ?? null;
        // The server logs an unregistered code and answers another one.
        if (null !== $own && !\FOG\Router\ProblemCode::isRegistered($own)) {
            return "unregistered $own";
        }
        return $e->getCode() . ' ' . \FOG\Router\Problem::build($e->getCode(), (string)$e->body())['code'];
    }
    return '';
};
$seed();
foreach (['0' => '400 request.invalid', '6' => '400 request.invalid', '3' => '409 request.conflict'] as $index => $want) {
    $got = $code(static function () use ($index) {
        RouteRequest::useBody((object)['index' => (int)$index]);
        RouteImages::imageWimImport(1);
    });
    $t->check("index $index has the code $want ($got)", $want === $got);
}
$got = $code(static function () {
    RouteImages::imageWim(99);
});
$t->check("a read of no image has the code 404 route.not_found ($got)", '404 route.not_found' === $got);
$pdo->exec('RENAME TABLE `imageGroupAssoc` TO `wid_away`');
$got = $code(static function () {
    RouteImages::imageWim(1);
});
$pdo->exec('RENAME TABLE `wid_away` TO `imageGroupAssoc`');
$t->check("a database error of a read has the code 500 server.internal ($got)", '500 server.internal' === $got);
$seed();
$pdo->exec('RENAME TABLE `imageVerifications` TO `wid_away`');
list($status, $body) = $imports['v1']('2');
$pdo->exec('RENAME TABLE `wid_away` TO `imageVerifications`');
$t->check(
    'a database error is a 500 with no detail: ' . json_encode([$status, $body]),
    500 === $status && false === strpos((string)json_encode($body), 'imageVerifications') && [1, 0, 4, 'win11'] === $row() && [] === $audits()
);

$seed();
list($status, $body) = $page('importwim', 2);
$t->check(
    'the page imports index 2 with 202: ' . json_encode([$status, $body]),
    202 === $status && 'Image imported. It can be deployed after the storage node has verified it.' === ($body['msg'] ?? '')
        && [2, 20000000000, 5, 'win11'] === $row()
);
$t->check('the page writes the same audit row', [$rowOf2] === $audits());
$size = (int)$pdo->query('SELECT `imageServerSize` FROM `images` WHERE `imageID` = 1')->fetchColumn();
$t->check(
    "the page answers the stored size on server, so it needs no reload (#3730): $size " . json_encode($body['serverSize'] ?? null),
    $size > 1024 && sprintf('%.2f KiB', $size / 1024) === ($body['serverSize'] ?? null)
);
$seed();
$before = $world();
foreach ([0 => [400, 'index must be a whole number, 1 or more.'], 6 => [400, 'image.wim has no index 6.'], 3 => [409, 'Index 3 has no Windows installation that FOG can deploy.']] as $index => $want) {
    list($status, $body) = $page('importwim', $index);
    $t->check(
        "the page refuses index $index: " . json_encode([$status, $body]),
        $want === [$status, $body['error'] ?? ''] && 'Import WIM File Failed' === $body['title']
    );
}
// The index is of the file that Read file showed. Another one now is refused.
foreach ($changes + ['no fileId' => null] as $what => $change) {
    $seed();
    $fileId = '';
    if (null !== $change) {
        $fileId = $page('readwim')[1]['fileId'] ?? '';
        $change();
    }
    $before = $world();
    list($status, $body) = $page('importwim', 2, 'edit', $fileId);
    $t->check(
        "the page refuses an import after $what, and changes nothing: " . json_encode([$status, $body]),
        [409, $changedText] === [$status, $body['error'] ?? ''] && $before === $world() && [] === $audits()
    );
}
$seed();
list($status, $body) = $page('readwim');
$t->check(
    'the page reads the file, with a size as text: ' . json_encode([$status, $body['editions'][1] ?? null]),
    200 === $status && 5 === count($body['editions']) && 1 === preg_match('/\A18\.6.*GiB\z/', $body['editions'][1]['size'])
);
foreach ([
    'an editor of a WIM image' => ['image.edit', 'wim', true],
    'a viewer of a WIM image' => ['image.view', 'wim', false],
    'an editor of a Partclone image' => ['image.edit', 'partclone', false],
] as $who => list($perm, $engine, $want)) {
    $seed();
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$engine' WHERE `imageID` = 1");
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => [$perm]]);
    $html = efdRender(WidEditPage::class, 'image');
    $t->check(
        "$who: the edit page " . ($want ? 'has the tab, with the node and the folder' : 'has no such tab'),
        $want === (false !== strpos($html, 'id="image-wimfile"'))
            && $want === (false !== strpos($html, '<strong>node1</strong><br/>Folder: <code>' . $folder . '</code>'))
            && false !== strpos($html, 'id="image-general"') && 0 === WidSsh::$connects
    );
}
// The General tab of a page that was open during the import. It posts what
// it showed, and the hash of every column.
$general = static function (array $change, callable $between) {
    $base = efdBaseline(WidEditPage::class, 'image');
    $between();
    $post = $change + [
        'image' => 'Win11 Pro', 'description' => '', 'path' => 'win11', 'os' => '1', 'imagetype' => '1',
        'imagepartitiontype' => '1', 'archID' => '2', 'imagemanage' => '0', 'fog_base' => json_encode($base)
    ];
    return efdPost(WidEditPage::class, 'image', 'image-general', $post);
};
$seed();
$got = $general(['path' => 'moved'], static function () use ($import) {
    $import(2);
});
$t->check(
    'a new path on a page from before the import clears the import: ' . json_encode([$got, $row()]),
    $got[0] < 400 && $isRow([1, 0, 6, 'moved'])
);
// The answer of a save has what the WIM File tab shows (#3619).
$shows = static function () {
    return json_decode((string)$GLOBALS['efd_last_body'], true)['wimFile'] ?? null;
};
$t->check(
    'the save says the new folder, and that no file is imported: ' . json_encode($shows()),
    ['folder' => "$root/moved", 'nodeName' => 'node1', 'error' => '', 'index' => 0] === $shows()
);
$seed();
$import(2);
$general(['path' => 'win11/'], static function () {
});
$t->check(
    'a slash at the end of the path: the page keeps the folder and the index: ' . json_encode($shows()),
    ['folder' => $folder, 'nodeName' => 'node1', 'error' => '', 'index' => 2] === $shows() && $isRow([2, 20000000000, 5, 'win11/'])
);
$seed();
$general(['path' => 'moved'], static function () use ($pdo) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0'");
});
$t->check(
    'or why there is no folder: ' . json_encode($shows()),
    ['folder' => '', 'nodeName' => '', 'error' => substr($noNode, 4), 'index' => 0] === $shows()
);
$seed();
$pdo->exec("UPDATE `images` SET `imageEngine` = 'partclone' WHERE `imageID` = 1");
$general(['description' => 'mine'], static function () {
});
$t->check('a Partclone image has no such answer', null === $shows());
$seed();
$got = $general(['description' => 'mine'], static function () use ($import) {
    (new Image(1))->set('path', 'WIN11')->save();
    (new Image(1))->set('path', 'win11/')->save();
    $import(2);
});
$t->check(
    'a page from before another path keeps the path and the import: ' . json_encode([$got, $row()]),
    $got[0] < 400 && $isRow([2, 20000000000, 7, 'win11/'])
        && 'mine' === $pdo->query('SELECT `imageDesc` FROM `images` WHERE `imageID` = 1')->fetchColumn()
);
// Every writer of a path says why an active task refuses it.
$why = substr($inUse, 4);
$seed();
$task(3);
$before = $world();
$got = $general(['path' => 'moved'], static function () {
});
$t->check('the page shows the reason: ' . json_encode($got), $got[0] >= 400 && $why === $got[1] && $before === $world());
$got = $general(['description' => 'mine'], static function () {
});
$t->check('the page saves the rest with the same path: ' . json_encode($got), $got[0] < 400 && [1, 0, 4, 'win11'] === $row());
foreach ([
    'unversioned' => ['PUT', '/fog/image/1'],
    'v1' => ['PATCH', '/fog/api/v1/image/1'],
    'v2' => ['PATCH', '/fog/api/v2/images/1'],
] as $api => list($method, $uri)) {
    $seed();
    $task(3);
    $before = $world();
    list($status, $body) = $http($method, $uri, '{"path": "moved"}');
    $t->check(
        "$api answers 409 with the reason: " . json_encode([$status, $body]),
        409 === $status && false !== strpos((string)json_encode($body), $why) && $before === $world()
    );
    list($status, $body) = $http($method, $uri, '{"description": "mine", "path": "win11"}');
    $t->check("$api saves the same path: " . json_encode([$status, $body]), 200 === $status && [1, 0, 4, 'win11'] === $row());
}
// An import of rows makes new images only, so it cannot move this one.
$seed();
$task(3);
$before = $world();
$new = ['name' => 'Win11 Pro', 'path' => 'moved', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'engine' => 'wim'];
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
foreach ([
    'CSV' => [implode(',', array_keys($new)) . "\n" . implode(',', $new) . "\n", false],
    'JSON' => [json_encode([$new]), true],
] as $what => list($text, $isJson)) {
    list(, $answer) = \FOG\Router\Route::importExportPage('image', 'import')->importText($text, $isJson);
    $t->check(
        "a $what row with the name of the image changes nothing: " . json_encode($answer),
        $before === $world() && false !== strpos((string)json_encode($answer), 'already exists')
    );
}
// A database error of such a save is a failed save, as for any other one.
$seed();
$Image = (new Image(1))->set('path', 'moved');
$pdo->exec('RENAME TABLE `images` TO `wid_away`');
$got = $ask(static function () use ($Image) {
    return $Image->save();
});
$pdo->exec('RENAME TABLE `wid_away` TO `images`');
$t->check('a new path that the database refuses is not saved: ' . json_encode($got), !$got instanceof Image && [1, 0, 4, 'win11'] === $row());
$seed();
WidSsh::$fail = 'connect';
list($status, $body) = $page('readwim');
$t->check('a read that fails has its own title', [409, 'Read WIM File Failed'] === [$status, $body['title'] ?? '']);
$seed();
widDeny();
$before = $world();
foreach (['readwim', 'importwim'] as $sub) {
    list($status, $body, $ssh) = $page($sub, 2);
    $t->check(
        "the page, $sub: an image outside the scope is a missing one, before an SSH connect",
        [404, 'No such image.', false] === [$status, $body['error'] ?? '', $ssh]
    );
}
$t->check('and nothing is changed', $before === $world() && [] === $audits());

$t->finish();
