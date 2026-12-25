<?php
/**
 * No process writes to an image while FOG changes its imaging engine (#3806,
 * part of #3643).
 *
 * FOG_TEST_SERIAL: forces races between connections on row locks and on a server-wide GET_LOCK; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. In state 2 (ImagingEngine::DATA_CHANGING) FOG deletes the files of
 * the image. A capture, an import, a pull or a restore that lands then loses
 * its files, or leaves files that nobody deletes. A deploy of an archived
 * generation, or a new edition, then reads files that go away. Nothing sets
 * the state yet, so a plain UPDATE does it here.
 *
 * Runs the real TaskQueue, WimImport, WimEdition, pull source, router, page,
 * models and replicator on a real database. The SSH session is a double on
 * the local disk. A second process holds the lock of each race.
 *
 *  0. The rule: which stored value refuses, and with which lock.
 *  1. G1: a capture that waits for the landing lock.
 *  2. G2, G2b: a WIM import, at each door, and in the middle of the read.
 *  3. G3, G3b: a remote pull before it moves files, and when it is done.
 *  4. G4: a new link of a pull.
 *  5. G5: a new edition and a new choice.
 *  6. G6: each delete.
 *  7. G7: a restore of a generation.
 *  8. G8: a deploy of an archived generation: host, hostless, multicast.
 *  9. G9: the path, and what still can be saved.
 * 10. The running push of an image that is not ready any more.
 * 11. A check-in, a progress report and a checkout write one column of the
 *     image, not the old row.
 * 12. A node pull before it moves files.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-changing-guards-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/**
 * Gives a request in a child process the SSH double.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
}

/**
 * The name of the lock that a writer of the files of an image holds
 * (StorageNode::lockImageFiles()).
 *
 * @param string $database the scratch database
 * @param int    $imageID  the image
 *
 * @return string
 */
function icgLockName($database, $imageID)
{
    return 'fog_landing_' . md5("$database|image|$imageID");
}

// service/progress.php itself, in a php-cgi child: filter_input() reads the
// real POST body there. The boot include is replaced by the harness.
if ('progress' === (string)getenv('SNAP_CHILD')) {
    FogTestHarness::boot('image-changing-guards-progress');
    error_reporting(E_ERROR | E_PARSE);
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/progress.php');
    eval('?>' . str_replace("require '../commons/base.inc.php';", '', $source));
    exit(0);
}
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image changing guards: FOG_TEST_DSN not set\n";
    exit(0);
}

// The change of the state, from another process:
// --change <database> <image> <state> <row|landing>.
// It holds the row of the image (its change is not committed), or the lock of
// a landing, until the parent waits for that. Then the change is there.
if ('--change' === ($argv[1] ?? '')) {
    list(, , $name, $imageID, $state, $holds) = $argv;
    $link = wsafePdo($name);
    $change = "UPDATE `images` SET `imageDataState` = " . (int)$state . ' WHERE `imageID` = ' . (int)$imageID;
    $row = 'row' === $holds;
    if ($row) {
        $link->beginTransaction();
        $link->exec($change);
    } else {
        $link->prepare('SELECT GET_LOCK(?, 0)')->execute([icgLockName($name, (int)$imageID)]);
    }
    fwrite(STDOUT, "ready\n");
    $seen = false;
    for ($i = 0; $i < 400 && !$seen; $i++) {
        usleep(20000);
        $seen = 0 < (int)$link->query(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE '
            . ($row
                ? "`INFO` LIKE '%FROM `images`%' AND (`INFO` LIKE '%FOR UPDATE' OR `INFO` LIKE '%LOCK IN SHARE MODE')"
                : "`INFO` LIKE 'SELECT GET_LOCK(%'")
            . ' AND `ID` <> CONNECTION_ID() AND `DB` = DATABASE()'
        )->fetchColumn();
    }
    if ($row) {
        $link->commit();
    } else {
        $link->exec($change);
        $link->prepare('SELECT RELEASE_LOCK(?)')->execute([icgLockName($name, (int)$imageID)]);
    }
    fwrite(STDOUT, ($seen ? 'waited' : 'nothing waited') . "\n");
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';
require_once __DIR__ . '/lib/no-rand-wait.php';

use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\RemoteImage;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Service\ImagePullNodeSource;
use FOG\Service\ImagePullRemoteSource;
use FOG\Service\RemotePull;
use FOG\Service\SyncReplicator;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\FosProgress;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ImageGenerations;
use FOG\Util\ImagingEngine;
use FOG\Util\WimEdition;
use FOG\Util\WimImport;

/** The one text of the rule. */
const ICG_TEXT = 'This image cannot be used now. Its imaging engine is being changed.';
/** The text of a delete. It names no image. */
const ICG_DELETE = 'The imaging engine of an image is being changed. Wait until it is done, or cancel the change, then delete the image.';
/** The text of a new path. */
const ICG_PATH = 'The imaging engine of this image is being changed. Change the path when that is done.';
/** The MAC address of host 1. */
const ICG_MAC = '02:00:00:00:38:06';
/** The report token of its task. Not a secret: only this test uses it. */
const ICG_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('image-changing-guards-db');
error_reporting(E_ERROR | E_PARSE);
foreach (['FOG_VERSION' => '1.6.0-snapshot', 'FOG_CHANNEL' => 'snapshot'] as $name => $value) {
    defined($name) || define($name, $value);
}
efdBind($pdo, $database);
wedRig();
// The landing of a capture asks for the subsystem too.
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class extends WidSsh {
    public function sftp()
    {
    }
});
wedOnline();
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$root = wedRoot();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);
$pdo->exec("REPLACE INTO `globalSettings` (`settingKey`, `settingValue`) VALUES ('FOG_UUID', 'changing-guards')");
$other = wsafePdo($database);
// A delete page checks these itself, which EfdPageStub does not reach.
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'icg-token';

/** The real image page, for a click on a tab. Only the request is a stand-in. */
class IcgPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

/** The real edit page of image 3. */
class IcgEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
        $GLOBALS['id'] = 3;
        parent::__construct();
    }
}

$tables = [
    'images', 'imageGroupAssoc', 'imageManifestFiles', 'imageVerifications', 'imageArchive', 'imageRestore', 'imageDeploySources',
    'fileDeleteQueue', 'deletedObjects', 'tasks', 'multicastSessions', 'remoteImages', 'hosts',
];
/**
 * The world of wedSeed(): image 1 is the owner of a WIM file, image 2 its
 * edition, image 3 a Partclone image, and image 4 a captured WIM image.
 * Host 1 has image 3. Node 1 holds the archived generation 2 of image 3.
 */
$seed = static function (array $states = []) use ($pdo, $root) {
    foreach (['remoteServers', 'remoteImages', 'imageRestore', 'imageDeploySources', 'taskLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    wedSeed($pdo, $root);
    file_put_contents("$root/linux/d1p1.img", 'the old files');
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 3)");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (1, '" . ICG_MAC . "', 1, 0)");
    $pdo->exec(
        'INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`)'
        . " VALUES (12, 3, 2, 1, 'archived', 10, '2026-12-14 08:00:00')"
    );
    $pdo->exec(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . " VALUES (3, 2, 'd1p1.img', 7, '" . str_repeat('a', 64) . "', NOW()), (3, 3, 'd1p1.img', 13, '" . str_repeat('b', 64) . "', NOW())"
    );
    foreach ($states as $id => $state) {
        $pdo->exec("UPDATE `images` SET `imageDataState` = $state WHERE `imageID` = $id");
    }
    clearstatcache();
};
$one = static function ($statement) use ($other) {
    return implode(',', array_map('strval', $other->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
// Every row that a refusal must not change. $states: image ID => the state
// that this case set in the meantime.
$world = static function (array $states = []) use ($other, $tables) {
    $all = [];
    foreach ($tables as $table) {
        $all[$table] = $other->query("SELECT * FROM `$table` ORDER BY 1, 2, 3")->fetchAll(\PDO::FETCH_ASSOC);
    }
    foreach ($all['images'] as &$row) {
        $row['imageDataState'] = (string)($states[$row['imageID']] ?? $row['imageDataState']);
    }
    return $all;
};
// [data state, generation] of an image.
$stored = static function ($id) use ($one) {
    return array_map('intval', explode(':', $one("SELECT CONCAT_WS(':', `imageDataState`, `imageGeneration`) FROM `images` WHERE `imageID` = $id")));
};
$setState = static function ($id, $state) use ($pdo) {
    $pdo->exec("UPDATE `images` SET `imageDataState` = $state WHERE `imageID` = $id");
};
// The state is changed by another process, which this call has to wait for:
// [what the call answers, what the other process saw].
$race = static function ($holds, $id, $state, callable $call) use ($database) {
    $proc = proc_open(
        [PHP_BINARY, __FILE__, '--change', $database, (string)$id, (string)$state, $holds],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']],
        $pipes
    );
    fgets($pipes[1]);
    $got = $call();
    $said = trim((string)fgets($pipes[1]));
    fclose($pipes[1]);
    proc_close($proc);
    return [$got, $said];
};
// From 11.6.2 on, MariaDB refuses the read of a row that is newer than the
// snapshot of the transaction. That refuses the caller too, with another text.
$isolates = [] !== $pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetchAll()
    && 1 === (int)$pdo->query('SELECT @@innodb_snapshot_isolation')->fetchColumn();
$refused = static function ($got, $text) use ($isolates) {
    return $text === $got || ($isolates && is_string($got) && 1 === preg_match('/^\d+ /', $got));
};
$http = static function ($method, $uri, array $body = []) use ($database) {
    $env = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
    $r = wsafeRequest(__FILE__, $database, $method, $uri, [] === $body ? '' : (string)json_encode($body), $env, false);
    return [(int)$r['status'], (string)$r['body']];
};
// A click on a tab of the image page.
$click = static function ($sub, $id, array $post = []) {
    efdRequest('image', '', $post + ['imageid' => (string)$id]);
    $GLOBALS['sub'] = $sub;
    try {
        (new IcgPage())->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [$sent->status, (string)json_encode($sent->body)];
    }
    return [0, ''];
};
// Runs a call while the state cannot be read, so the read fails.
$blind = static function (callable $call) use ($pdo) {
    $pdo->exec('ALTER TABLE `images` CHANGE `imageDataState` `icg_away` tinyint(1) NOT NULL DEFAULT 0');
    try {
        return $call();
    } finally {
        $pdo->exec('ALTER TABLE `images` CHANGE `icg_away` `imageDataState` tinyint(1) NOT NULL DEFAULT 0');
    }
};
$private = static function ($class, $name) {
    $method = new \ReflectionMethod($class, $name);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method;
};
$short = static function ($got) {
    return substr((string)json_encode($got), 0, 300);
};

// ------------------------------------------------------------ 0. the rule

foreach ([0 => '', 1 => '', 2 => ICG_TEXT, 3 => ICG_TEXT, -1 => ICG_TEXT] as $state => $want) {
    $seed([3 => $state]);
    $t->check("0 state $state: " . $short(Image::changingRefusal(3)), $want === Image::changingRefusal(3));
}
$t->check('0 an image that is not there refuses nothing', '' === Image::changingRefusal(99));
$got = wedAsk(static function () {
    return Image::changingRefusal(3, ' FOR UPDATE; DROP TABLE `images`');
});
$t->check("0 another text than a lock is refused: $got", '0 Unknown row lock' === $got);

// -------------------------------------------------- 1. G1, a landing capture

$landText = 'The imaging engine of image Linux is being changed. This upload is kept in the capture folder, and nothing was moved or deleted.';
$upload = "$root/dev/" . str_replace(':', '', ICG_MAC);
// The task is a plain INSERT: no save-time guard sees it.
$capture = static function ($image = 3) use ($pdo, $upload) {
    mkdir($upload, 0777, true);
    file_put_contents("$upload/d1p1.img", 'captured');
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`) VALUES (1, 't', 1, 3, 2, $image, 1, 1)"
    );
};
// The real TaskQueue of task 1, as its constructor sets it.
$queue = static function () {
    $_POST = ['mac' => ICG_MAC];
    FogTestHarness::setStatic('FOGBase', 'Host', new Host(1));
    $Task = new Task(1);
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task, 'imagingTask' => $Task->isImagingTask(), 'Image' => $Task->getImage(), 'StorageNode' => new StorageNode(1),
    ] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    return $queue;
};
$checkout = static function (array $post = []) use ($queue) {
    $Queue = $queue();
    $_POST += $post;
    ob_start();
    $Queue->checkout();
    $_POST = [];
    return (string)ob_get_clean();
};
$seed();
$capture();
$before = $world([3 => 2]);
list($got, $said) = $race('landing', 3, 2, $checkout);
clearstatcache();
$t->check("1 the state becomes 2 while the capture waits for the lock: $got ($said)", false !== strpos($got, $landText) && 'waited' === $said);
$t->check('1 the task stays in progress, and no row is changed', $before === $world());
$t->check(
    '1 the upload stays in the capture folder, and the files of the image stay',
    'captured' === @file_get_contents("$upload/d1p1.img") && 'the old files' === @file_get_contents("$root/linux/d1p1.img")
);
$t->check('1 the lock is free again', '1' === $one("SELECT IS_FREE_LOCK('" . icgLockName($database, 3) . "')"));
$got = $checkout();
clearstatcache();
$t->check(
    "1 FOS asks again in state 2: refused before the lock, and the upload stays: $got",
    ICG_TEXT === $got && $before === $world() && 'captured' === @file_get_contents("$upload/d1p1.img")
);
$setState(3, 1);
$got = $checkout();
clearstatcache();
$t->check(
    "1 FOS asks again, and the capture lands when the change is done: $got " . $short($stored(3)),
    '##' === $got && [0, 4] === $stored(3) && 'captured' === @file_get_contents("$root/linux/d1p1.img")
);
$seed();
$capture();
list($got, $said) = $race('landing', 3, 1, $checkout);
$t->check("1 the state becomes 1 while the capture waits: it lands: $got ($said) " . $short($stored(3)), '##' === $got && 'waited' === $said && [0, 4] === $stored(3));
// Image 4 is a WIM image, so WinPE ends its capture.
$seed();
$capture(4);
$before = $world([4 => 2]);
list($got, $said) = $race('landing', 4, 2, static function () use ($checkout) {
    return $checkout(['engine' => ImagingEngine::WIM, 'winpever' => ImagingEngine::WINPE_PROTOCOLS[0]]);
});
clearstatcache();
$t->check(
    "1 WinPE ends a capture, and the state becomes 2 while it waits for the lock: refused, and the upload stays: $got ($said)",
    false !== strpos($got, str_replace('Linux', 'Captured', $landText)) && 'waited' === $said && $before === $world()
        && 'captured' === @file_get_contents("$upload/d1p1.img")
);
$reload = $private(TaskQueue::class, '_reloadImage');
$again = static function ($state) use ($seed, $capture, $queue, $reload, $pdo, $setState) {
    $seed();
    $capture();
    $Queue = $queue();
    null === $state ? $pdo->exec('DELETE FROM `images` WHERE `imageID` = 3') : $setState(3, $state);
    return wedAsk(static function () use ($reload, $Queue) {
        return $reload->invoke($Queue);
    });
};
foreach (['0' => null, '1' => null, '2' => "0 $landText", '3' => "0 $landText", '-1' => "0 $landText"] as $state => $want) {
    $got = $again($state);
    $t->check("1 the second read of the image, state $state: " . $short($got), $want === $got);
}
$got = $again(null);
$t->check(
    "1 the row of the image is gone: the text of today: $got",
    '0 Image Linux could not be read after its capture waited. It may be deleted. This upload is kept in the capture folder, and nothing was moved or deleted.' === $got
);

// --------------------------------------------------- 2. G2, G2b, an import

$seed();
$fileID = WimImport::read(1)['fileId'];
$index = ['index' => 2];
$doors = [
    'the page' => static function () use ($click, $fileID) {
        return $click('importwim', 1, ['index' => '2', 'fileId' => $fileID]);
    },
    'unversioned REST' => static function () use ($http, $index) {
        return $http('POST', '/fog/image/1/wim', $index);
    },
    'REST v1' => static function () use ($http, $index) {
        return $http('POST', '/fog/api/v1/image/1/wim', $index);
    },
    'REST v2' => static function () use ($http, $index) {
        return $http('POST', '/fog/api/v2/images/1/actions/import-wim', $index);
    },
];
foreach ($doors as $door => $import) {
    $seed([1 => 2]);
    $before = $world();
    $got = $import();
    $t->check("2 $door, state 2: 409 with the text, and nothing is written: " . $short($got), 409 === $got[0] && false !== strpos($got[1], ICG_TEXT) && $before === $world());
    $seed([1 => 1]);
    // The switch of the engine leaves no edition.
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 2');
    // The seed writes the file again, with a new time.
    $fileID = WimImport::read(1)['fileId'];
    $got = 'the page' === $door ? $click('importwim', 1, ['index' => '2', 'fileId' => $fileID]) : $import();
    $t->check("2 $door, state 1: imported as today: " . $short([$got, $stored(1)]), in_array($got[0], [200, 202], true) && [0, 5] === $stored(1));
}
foreach (['read' => [WimImport::class, 'read'], 'place' => [WimImport::class, 'place']] as $what => $call) {
    $seed([1 => 2]);
    $got = wedAsk(static function () use ($call) {
        return $call(1);
    });
    $t->check("2 $what(), state 2: refused before a session: " . $short($got), '409 ' . ICG_TEXT === $got && 0 === WidSsh::$connects);
}
$onRead = static function ($id, $state) use ($setState) {
    WidSsh::$onRead = static function () use ($setState, $id, $state) {
        $setState($id, $state);
    };
};
$import = static function ($id = 1, $index = 2) {
    return wedAsk(static function () use ($id, $index) {
        return WimImport::import($id, $index);
    });
};
$seed();
$before = $world([1 => 2]);
$onRead(1, 2);
$got = $import();
$t->check('2 the state becomes 2 in the read of the file: refused: ' . $short($got), '409 ' . ICG_TEXT === $got && null === WidSsh::$onRead);
$t->check('2 the generation, the index and the manifest are as before', $before === $world() && [2, 4] === $stored(1));
$seed();
$before = $world([1 => 2]);
WidSsh::$onRead = null;
list($got, $said) = $race('row', 1, 2, $import);
$t->check("2 the import waits for the row, and is refused: " . $short($got) . " ($said)", $refused($got, '409 ' . ICG_TEXT) && 'waited' === $said && $before === $world());
$seed([1 => 2]);
$before = $world();
$got = $import(2, 5);
$t->check('2 an edition of an image in state 2 imports nothing: ' . $short($got), '409 ' . ICG_TEXT === $got && $before === $world());

// ----------------------------------------------------- 3. G3, G3b, a pull

$link = static function (array $states = [], $state = 'pulling') use ($seed, $pdo) {
    $seed($states);
    $pdo->exec("INSERT INTO `remoteServers` (`rsID`, `rsName`, `rsURL`, `rsEnabled`) VALUES (1, 'src', 'https://192.0.2.1', 1)");
    $body = (string)ContentEndpoint::manifestBody(3, 3, ['rows' => [ContentToken::class, 'rows']]);
    $pdo->prepare(
        'INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riLocalGeneration`,'
        . ' `riRemoteGeneration`, `riWasEnabled`, `riState`, `riLastSuccess`, `riManifestSha256`)'
        . " VALUES (1, 1, 9, 3, 3, 6, 1, ?, '2026-12-01 10:00:00', ?)"
    )->execute([$state, hash('sha256', $body)]);
    $source = new ImagePullRemoteSource(
        new RemotePull(new ImagePull(null, null, [], null, static function () {
        })),
        [],
        $pdo->query('SELECT * FROM `remoteImages` WHERE `riID` = 1')->fetch(\PDO::FETCH_ASSOC),
        ['image' => []],
        (object)['id' => 1, 'ip' => '127.0.0.1', 'ftppath' => '/images', 'storagegroupID' => 1]
    );
    $source->setReceiverFolder('/images/image3', static function (): bool {
        return true;
    });
    return $source;
};
$linkRow = static function () use ($other) {
    return $other->query('SELECT `riState`, `riMessage` FROM `remoteImages` WHERE `riID` = 1')->fetch(\PDO::FETCH_NUM);
};
$free = static function () use ($one, $database) {
    return '1' === $one("SELECT IS_FREE_LOCK('" . icgLockName($database, 3) . "')");
};
foreach (['a pull that moves files' => true, 'a pull with nothing to move' => false] as $what => $changes) {
    foreach (['pulling', 'moving'] as $was) {
        $source = $link([3 => 2], $was);
        $before = $world();
        $got = $source->beforeMove($changes);
        $said = $linkRow();
        $source->release();
        $after = $world();
        $after['remoteImages'] = $before['remoteImages'];
        $t->check(
            "3 $what, $was, state 2: it stops, and the link says why: " . $short($said),
            false === $got && [$was, ICG_TEXT] === $said && $before === $after && $free()
        );
    }
    $source = $link([3 => 1]);
    $got = $source->beforeMove($changes);
    $t->check("3 $what, state 1: it goes on as today: " . $short([$got, $linkRow()]), true === $got && !$free());
    $source->release();
    $source = $link();
    $before = $world();
    $got = $blind(static function () use ($source, $changes, $free) {
        $got = wedAsk(static function () use ($source, $changes) {
            return $source->beforeMove($changes);
        });
        $held = !$free();
        // RemotePull does this at the end of a pull, in every way.
        $source->release();
        return [$got, $held];
    });
    $t->check(
        "3 $what, a read that fails: it throws, nothing is written, and the lock is released: " . $short($got),
        is_string($got[0]) && false !== strpos($got[0], 'imageDataState') && $got[1] && $free() && $before === $world()
    );
}
$pulled = ['d1p1.img' => ['size' => 8, 'sha256' => hash('sha256', 'captured')]];
$done = static function ($source) use ($pulled) {
    return wedAsk(static function () use ($source, $pulled) {
        return $source->done(7, $pulled, ['started' => time(), 'readAt' => null, 'capture' => null]);
    });
};
foreach ([
    'committed' => [true, false],
    'committed, nothing to move' => [false, false],
    'not committed yet, so the pull waits' => [true, true],
] as $what => list($changes, $waits)) {
    $source = $link();
    $moves = $source->beforeMove($changes);
    $before = $world([3 => 2]);
    if ($waits) {
        list($got, $said) = $race('row', 3, 2, static function () use ($done, $source) {
            return $done($source);
        });
    } else {
        $setState(3, 2);
        list($got, $said) = [$done($source), 'waited'];
    }
    $source->release();
    $after = $world();
    $t->check("3 the state becomes 2 after beforeMove() ($what): stopped: " . $short([$moves, $got, $said]), true === $moves && 'stopped' === $got && 'waited' === $said);
    $t->check(
        "3 ... ($what) the state, the generation and the file list stay, and the image is enabled as before: " . $short([$stored(3), $linkRow()]),
        [2, 3] === $stored(3) && $before['imageManifestFiles'] === $after['imageManifestFiles']
            && $before['imageVerifications'] === $after['imageVerifications']
            && ['conflict', RemotePull::changedReason()] === $linkRow()
            && '1' === $one('SELECT `imageEnabled` FROM `images` WHERE `imageID` = 3') && $free()
    );
}
$source = $link([3 => 1]);
$source->beforeMove(true);
$got = $done($source);
$source->release();
$t->check('3 a pull of an image in state 1 is recorded as today: ' . $short([$got, $stored(3)]), 'done' === $got && [0, 4] === $stored(3));
$source = $link();
$source->beforeMove(true);
$before = $world();
$got = $blind(static function () use ($done, $source) {
    return $done($source);
});
$source->release();
$t->check('3 done(), a read that fails: it throws, and nothing is written: ' . $short($got), is_string($got) && 'stopped' !== $got && $before === $world() && $free());

// -------------------------------------------------------- 4. G4, a new link

$newLink = static function () {
    return wedAsk(static function () {
        return (bool)(new RemoteImage())
            ->set('remoteServerID', 1)->set('remoteImageID', 9)->set('localImageID', 3)->set('state', RemoteImage::STATE_NEW)
            ->save();
    });
};
$links = 'SELECT COUNT(*) FROM `remoteImages`';
$seed([3 => 2]);
$got = $newLink();
$t->check('4 a link to an image in state 2 is refused: ' . $short($got), '409 ' . ICG_TEXT === $got && '0' === $one($links));
$got = $blind($newLink);
$t->check('4 a read that fails refuses the link: ' . $short($got), is_string($got) && '0' === $one($links));
$seed([3 => 1]);
$got = $newLink();
$t->check('4 a link to an image in state 1 is made as today: ' . $short($got), true === $got && '1' === $one($links));
$setState(3, 2);
$got = wedAsk(static function () use ($one) {
    return (bool)(new RemoteImage((int)$one('SELECT `riID` FROM `remoteImages`')))->set('auto', 1)->save();
});
$t->check('4 a save of a link that keeps its image is not refused: ' . $short($got), true === $got);

// ----------------------------------------------------- 5. G5, the editions

$calls = [
    'create()' => ['New', static function () {
        return wedAsk(static function () {
            return WimEdition::create(1, 'New', 5);
        });
    }],
    'choose()' => ['Win11 Pro', static function () {
        return wedAsk(static function () {
            return WimEdition::choose(2, 5);
        });
    }],
];
foreach ($calls as $what => list($name, $call)) {
    $seed([1 => 2]);
    $before = $world();
    $got = $call();
    $t->check("5 $what, an owner in state 2: " . $short($got), '409 ' . ICG_TEXT === $got && $before === $world() && 0 === WidSsh::$connects);
    $seed();
    $before = $world([1 => 2]);
    $onRead(1, 2);
    $got = $call();
    $t->check("5 $what, the state becomes 2 in the read of the file: " . $short($got), '409 ' . ICG_TEXT === $got && $before === $world());
    $seed();
    $before = $world([1 => 2]);
    list($got, $said) = $race('row', 1, 2, $call);
    $t->check("5 $what waits for the row of the owner, and stores nothing: " . $short($got) . " ($said)", $refused($got, '409 ' . ICG_TEXT) && 'waited' === $said && $before === $world());
    // What the change of an engine leaves.
    $seed([1 => 1]);
    $pdo->exec('UPDATE `images` SET `imageWimAppliedBytes` = 0, `imageWimIndex` = 1, `imageGeneration` = 5 WHERE `imageID` = 1');
    $before = $world();
    $got = $call();
    $t->check(
        "5 $what, an owner in state 1 is refused for its reason of today: " . $short($got),
        "409 The image that holds the WIM file of $name has no imported file." === $got && $before === $world()
    );
}

// ------------------------------------------------------ 6. G6, each delete

$delete = static function ($path, array $ids, $files = true) use ($http) {
    if (false !== strpos($path, '%d')) {
        return $http('DELETE', sprintf($path, $ids[0]));
    }
    efdRequest('image', '', []);
    $GLOBALS['sub'] = 'delete';
    $GLOBALS['id'] = $ids[0];
    $GLOBALS['filter_input_array_fixture'] = ['remitems' => $ids];
    $_POST = ['remitems' => $ids] + ($files ? ['andFile' => 1] : []);
    try {
        if ('the page' === $path) {
            (new IcgDeletePage())->delete();
        } elseif ('the list' === $path) {
            (new IcgDeletePage())->deletemulti();
        } elseif ('the model' === $path) {
            (new Image($ids[0]))->destroy();
        } else {
            Route::deletemass('image', ['id' => $ids]);
        }
    } catch (EfdSent $sent) {
        return [$sent->status, (string)json_encode($sent->body)];
    } catch (\Exception $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return [200, ''];
};
/** The real page, with its constructor. */
class IcgDeletePage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}
$left = 'SELECT `imageID` FROM `images` ORDER BY 1';
// The page turns each refusal that is not a 403 into a 400.
foreach ([
    'the page' => 400, 'the list' => 400, 'the model' => 409, 'the router' => 409,
    '/fog/image/%d' => 409, '/fog/api/v1/image/%d' => 409, '/fog/api/v2/images/%d' => 409,
] as $path => $code) {
    foreach (in_array($path, ['the page', 'the list'], true) ? [' with its files' => true, ' without its files' => false] : ['' => true] as $with => $files) {
        $seed([3 => 2]);
        $before = $world();
        $got = $delete($path, [3], $files);
        $t->check(
            "6 $path, an image in state 2$with: refused with a text that names no image, and nothing is deleted or queued: " . $short($got),
            $code === $got[0] && false !== strpos($got[1], ICG_DELETE) && false === strpos($got[1], 'Linux') && $before === $world()
        );
        $seed([3 => 1]);
        $got = $delete($path, [3], $files);
        $t->check(
            "6 $path, an image in state 1$with: deleted as today: " . $short([$got, $one('SELECT COUNT(*) FROM `fileDeleteQueue`')]),
            $got[0] < 300 && '1,2,4' === $one($left)
                && ('' === $with || $files === ('0' !== $one("SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqPathName` LIKE 'linux%'")))
        );
    }
}
foreach (['the list' => 400, 'the router' => 409] as $path => $code) {
    foreach ([[3, 4], [4, 3]] as $ids) {
        $seed([3 => 2]);
        $before = $world();
        $got = $delete($path, $ids);
        $t->check("6 $path, " . implode(' and ', $ids) . ', 3 is in state 2: none is deleted: ' . $short($got), $code === $got[0] && false !== strpos($got[1], ICG_DELETE) && $before === $world());
    }
}
$seed([3 => 3]);
$got = $delete('the router', [3]);
$t->check('6 a state that FOG does not know refuses the delete too: ' . $short($got), 409 === $got[0] && '1,2,3,4' === $one($left));
$seed();
$before = $world([3 => 2]);
list($got, $said) = $race('row', 3, 2, static function () use ($delete) {
    return $delete('the list', [4, 3]);
});
$t->check(
    '6 the state becomes 2 when the delete waits for the rows: none is deleted, and no file is queued: ' . $short($got) . " ($said)",
    ($isolates ? $got[0] >= 400 : false !== strpos($got[1], ICG_DELETE)) && 'waited' === $said && $before === $world()
);
$seed([3 => 2]);
$before = $world();
$got = $blind(static function () use ($delete) {
    return $delete('the router', [3]);
});
$t->check('6 a read that fails deletes nothing: ' . $short($got), 200 !== $got[0] && $before === $world());
$got = wedAsk(static function () {
    Image::assertNoneChanging([]);
    return true;
});
$t->check('6 an empty list is not refused: ' . $short($got), true === $got);

// ------------------------------------------------------ 7. G7, a restore

$restores = [
    'the page' => static function () use ($click) {
        return $click('restoregeneration', 3, ['generation' => '2']);
    },
    'unversioned REST' => static function () use ($http) {
        return $http('POST', '/fog/image/3/generations/2/restore');
    },
    'REST v1' => static function () use ($http) {
        return $http('POST', '/fog/api/v1/image/3/generations/2/restore');
    },
    'REST v2' => static function () use ($http) {
        return $http('POST', '/fog/api/v2/image-restores', ['sourceImageId' => 3, 'generation' => 2]);
    },
];
// The rollback of a refused restore deletes the new image as any delete does,
// so Recently Deleted gets an entry. That is not new here.
$notDeleted = static function (array $rows) {
    return array_diff_key($rows, ['deletedObjects' => 1]);
};
foreach ($restores as $door => $restore) {
    $seed([3 => 2]);
    $before = $notDeleted($world());
    $got = $restore();
    $t->check(
        "7 $door, state 2: 409 with the text, no new image and no request: " . $short($got),
        409 === $got[0] && false !== strpos($got[1], ICG_TEXT) && $before === $notDeleted($world())
    );
    $seed([3 => 1]);
    $got = $restore();
    $t->check(
        "7 $door, state 1: accepted as today: " . $short($got),
        ('REST v2' === $door ? 201 : 202) === $got[0] && '1' === $one('SELECT COUNT(*) FROM `imageRestore`') && '5' === $one('SELECT COUNT(*) FROM `images`')
    );
}
// The request row is there, and the second read has not run.
$seed();
$before = $notDeleted($world([3 => 2]));
$pdo->exec('CREATE TRIGGER `icg_late` AFTER INSERT ON `imageRestore` FOR EACH ROW UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 3');
$got = wedAsk(static function () {
    return ImageGenerations::requestRestore(new Image(3), 2);
});
$pdo->exec('DROP TRIGGER `icg_late`');
$t->check('7 the state becomes 2 just before the second read: refused: ' . $short($got), '409 ' . ICG_TEXT === $got && [2, 3] === $stored(3));
$t->check('7 the new image, its storage group and the request row are gone', $before === $notDeleted($world()));

// --------------------------------------- 8. G8, a deploy of a generation

$options = ['name' => 'archived', 'shutdown' => false, 'debug' => false, 'snapins' => false, 'username' => 'fog', 'snapinAbort' => false, 'firmwareFirst' => false];
$deploys = [
    'a host task' => ['tasks', '400 h1: ' . ICG_TEXT, static function () use ($options) {
        Host::createArchivedBulkDeployments([1], 3, 2, Route::getItem('tasktype', 1), $options);
        return true;
    }],
    'a hostless task' => ['tasks', '0 ' . ICG_TEXT, static function () {
        return '' !== BootToken::issueArchive(new Image(3), new StorageNode(1), 2, '02:00:00:00:38:07', 'fixture', 'x86_64', false, false, false);
    }],
    'a multicast session' => ['multicastSessions', '0 ' . ICG_TEXT, static function () {
        (new MulticastSession())
            ->set('name', 'archived')->set('stateID', 1)->set('nodeID', 1)->set('image', 3)->set('storagegroupID', 1)
            ->set('port', 4010)->set('sessclients', 2)->set('maxwait', 300)
            ->saveArchived(new StorageNode(1), 2);
        return true;
    }],
];
foreach ($deploys as $what => list($table, $text, $deploy)) {
    /** @var \ArrayObject<string, string> $thrown */
    $thrown = new \ArrayObject();
    $ask = static function () use ($deploy, $thrown) {
        return wedAsk(static function () use ($deploy, $thrown) {
            try {
                return $deploy();
            } catch (\Exception $e) {
                $thrown['class'] = get_class($e->getPrevious() ?? $e);
                throw $e;
            }
        });
    };
    foreach ([0, 1] as $state) {
        $seed([3 => $state]);
        $got = $ask();
        $t->check(
            "8 $what, state $state: allowed as today: " . $short($got),
            true === $got && '1' === $one("SELECT COUNT(*) FROM `$table`") && '1' === $one('SELECT COUNT(*) FROM `imageDeploySources`')
        );
    }
    $seed([3 => 2]);
    $before = $world();
    $got = $ask();
    $class = $thrown['class'] ?? '';
    $t->check("8 $what, state 2: refused, with no row: " . $short([$got, $class]), $text === $got && DeployRefused::class === $class && $before === $world());
    $seed();
    $before = $world([3 => 2]);
    list($got, $said) = $race('row', 3, 2, $ask);
    $t->check("8 $what waits for the row of the image, and is refused, with no row: " . $short($got) . " ($said)", $refused($got, $text) && 'waited' === $said && $before === $world());
}

// ------------------------------------------------------- 9. G9, the path

$path = static function () use ($one) {
    return $one("SELECT CONCAT_WS('|', `imagePath`, `imageDesc`) FROM `images` WHERE `imageID` = 3");
};
// The form of the General tab as the page shows it now, and its baseline.
$form = static function () {
    $post = [];
    foreach (efdForms(efdParse(efdRender(IcgEditPage::class, 'image')), 'image') as list($tab, $element)) {
        if ('image-general' === $tab) {
            $post = efdDefaults(efdElements($element));
        }
    }
    $post['fog_base'] = json_encode(['id' => 3] + efdBaseline(IcgEditPage::class, 'image'));
    return $post;
};
$post = static function (array $fields) {
    return efdPost(IcgEditPage::class, 'image', 'image-general', efdBrowserPost($fields));
};
$seed([3 => 2]);
$fields = $form();
$t->check('9 the form of the page has the path: ' . $short($fields['path'] ?? null), 'linux' === ($fields['path'] ?? null));
$got = $post(['path' => 'moved', 'description' => 'mine'] + $fields);
$t->check('9 the page, state 2: a new path is refused, and nothing is saved: ' . $short([$got, $path()]), [400, ICG_PATH] === $got && 'linux|' === $path());
$got = $post(['description' => 'mine'] + $fields);
$t->check('9 the page, state 2: a save with the same path is stored: ' . $short([$got, $path()]), 202 === $got[0] && 'linux|mine' === $path());
$seed();
$fields = $form();
$pdo->exec("UPDATE `images` SET `imagePath` = 'moved', `imageDataState` = 2 WHERE `imageID` = 3");
$got = $post(['description' => 'mine'] + $fields);
$t->check('9 an old page that did not touch the path: saved, and the path does not go back: ' . $short([$got, $path()]), 202 === $got[0] && 'moved|mine' === $path());
$got = $post(['path' => 'elsewhere'] + $fields);
$t->check('9 an old page that did change the path: not saved: ' . $short([$got, $path()]), 202 !== $got[0] && 'moved|mine' === $path());
$seed([3 => 1]);
$got = $post(['path' => 'moved'] + $form());
$t->check('9 the page, state 1: a new path is stored as today: ' . $short([$got, $path()]), 202 === $got[0] && 'moved|' === $path());
foreach (['unversioned' => '/fog/image/3', 'v1' => '/fog/api/v1/image/3', 'v2' => '/fog/api/v2/images/3'] as $version => $uri) {
    foreach (['PUT', 'PATCH'] as $method) {
        $seed([3 => 2]);
        // A PUT of v2 replaces the image, so it sends each field back.
        $body = 'v2 PUT' === "$version $method" ? (array)json_decode($http('GET', $uri)[1], true) : [];
        $got = $http($method, $uri, ['path' => 'moved', 'description' => 'mine'] + $body);
        $t->check("9 $version $method, state 2: a new path is a 409: " . $short([$got, $path()]), 409 === $got[0] && false !== strpos($got[1], ICG_PATH) && 'linux|' === $path());
        $got = $http($method, $uri, ['path' => 'linux', 'description' => 'mine', 'name' => 'Renamed'] + $body);
        $t->check(
            "9 $version $method, state 2: the same path, a name and a description are stored: " . $short([$got[0], $path()]),
            200 === $got[0] && 'linux|mine' === $path() && [2, 3] === $stored(3) && '3' === $one("SELECT `imageID` FROM `images` WHERE `imageName` = 'Renamed'")
        );
    }
}
$csv = ['name' => 'Linux', 'path' => 'moved', 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1];
$seed([3 => 2]);
$before = $world();
$got = Route::importExportPage('image', 'import')->importText(implode(',', array_keys($csv)) . "\n" . implode(',', $csv) . "\n", false);
$t->check('9 a CSV row with the name of the image changes nothing: ' . $short($got), $before === $world());
$seed([3 => 2]);
$got = $blind(static function () {
    return wedAsk(static function () {
        // The state is not in the object, so only the guard reads it.
        return (new Image(3))->set('path', 'moved')->save();
    });
});
$t->check('9 a read that fails stores no path: ' . $short([$got, $path()]), true !== $got && !is_object($got) && 'linux|' === $path());

// ------------------------------------------------- 10. the running pushes

$replicator = (new \ReflectionClass(SyncReplicator::class))->newInstanceWithoutConstructor();
$log = "$root.push.log";
register_shutdown_function('widRemove', $log);
FogTestHarness::setStatic('SyncReplicator', 'log', $log);
$look = $private(\FOG\Service\FOGReplicator::class, '_stopChangedImages');
// One transfer for each key, a real process.
$push = static function (array $keys) use ($replicator) {
    $replicator->procRef = [];
    foreach ($keys as $key) {
        $replicator->procRef['group'][$key][1] = proc_open(['sleep', '60'], [], $pipes);
    }
};
$running = static function () use ($replicator) {
    $keys = [];
    foreach ($replicator->procRef['group'] ?? [] as $key => $transfers) {
        foreach ($transfers as $proc) {
            proc_get_status($proc)['running'] && $keys[] = $key;
        }
    }
    return $keys;
};
$end = static function () use ($replicator) {
    foreach ($replicator->procRef['group'] ?? [] as $transfers) {
        foreach ($transfers as $proc) {
            proc_terminate($proc, SIGKILL);
            proc_close($proc);
        }
    }
    $replicator->procRef = [];
};
register_shutdown_function($end);
$seed([1 => 1, 4 => 2]);
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageEnabled`) VALUES (5, 'Off', 'off', 1, 1, 0)");
$push(['Image:Linux', 'Image:Win11 Home', 'Image:Captured', 'Image:Deleted', 'Image:linux', 'Image:Off', 'Snapin:Deleted']);
$look->invoke($replicator);
$got = $running();
$said = (string)@file_get_contents($log);
$t->check(
    '10 state 1, state 2, a deleted image and another letter case are stopped, and no other push: ' . $short($got),
    ['Image:Linux', 'Image:Off', 'Snapin:Deleted'] === $got
);
$t->check("10 the log names each of the four: $said", 4 === substr_count($said, 'Stopping the copy of image ')
    && false !== strpos($said, 'image Captured: it is not there any more, or its imaging engine was changed'));
$end();
$pdo->exec("UPDATE `images` SET `imageName` = 'Linux 2' WHERE `imageID` = 3");
$push(['Image:Linux', 'Image:Linux 2']);
$look->invoke($replicator);
$t->check('10 a renamed image: the push with the old name is stopped: ' . $short($running()), ['Image:Linux 2'] === $running());
$end();
$push(['Image:Linux', 'Image:Deleted']);
$blind(static function () use ($look, $replicator) {
    $look->invoke($replicator);
});
$t->check('10 a query that fails stops nothing, and is in the log: ' . $short($running()), ['Image:Linux', 'Image:Deleted'] === $running()
    && false !== strpos((string)@file_get_contents($log), 'Could not check the running image copies'));
$end();

// ------------------------------- 11. the saves of an image in a FOS request

// Another writer, at the first save of the task: after the request read the
// image and before it saves the image. A trigger, so the time is exact.
$between = static function ($type, $write, callable $call) use ($pdo, $seed) {
    $seed();
    $pdo->exec("UPDATE `images` SET `imageSize` = '1000:' WHERE `imageID` = 3");
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 10 WHERE `ngmID` = 1");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`,'
        . " `taskNFSMemberID`, `taskReportTokenHash`) VALUES (1, 't', 1, 3, $type, 3, 1, 1, '" . hash('sha256', ICG_TOKEN) . "')"
    );
    $pdo->exec(
        'CREATE TRIGGER `icg_between` AFTER UPDATE ON `tasks` FOR EACH ROW BEGIN'
        . " IF @icg_done IS NULL THEN SET @icg_done = 1; $write; END IF; END"
    );
    $pdo->exec('SET @icg_done = NULL');
    try {
        return $call();
    } finally {
        $pdo->exec('DROP TRIGGER `icg_between`');
    }
};
$edit = "UPDATE `images` SET `imageDataState` = 2, `imageDesc` = 'between' WHERE `imageID` = 3";
$delete = 'DELETE FROM `images` WHERE `imageID` = 3';
// [state, description, size] of image 3.
$now = static function () use ($one) {
    return $one("SELECT CONCAT_WS('|', `imageDataState`, `imageDesc`, `imageSize`) FROM `images` WHERE `imageID` = 3");
};
$gone = static function () use ($one) {
    return '0' === $one('SELECT COUNT(*) FROM `images` WHERE `imageID` = 3');
};
$got = $between(1, $edit, $checkout);
$t->check("11 a deploy ends, and the state becomes 2 before the image is saved: both edits stay: $got " . $now(), '##' === $got && '2|between|1000:' === $now());
$t->check(
    '11 ... the deploy time is stored',
    '' !== $one('SELECT `imageLastDeploy` FROM `images` WHERE `imageID` = 3 AND `imageLastDeploy` IS NOT NULL')
);
$t->check(
    '11 ... the audit row of the completion has the one change of the image',
    'task.complete:deployed' === $one(
        "SELECT CONCAT(`alType`, ':', `acField`) FROM `auditChange` JOIN `auditLog` ON `alID` = `acAuditID`"
        . " WHERE `acSubjectType` = 'image' AND `acSubjectID` = 3"
    )
);
$got = $between(1, $delete, $checkout);
$t->check("11 a deploy ends, and its image was deleted: it is not made again: $got", '##' === $got && $gone());

$checkin = static function () use ($queue) {
    $Queue = $queue();
    ob_start();
    $Queue->checkIn();
    $_POST = [];
    return (string)ob_get_clean();
};
$got = $between(2, $edit, $checkin);
$t->check("11 a capture checks in: the size is cleared, and both edits stay: $got " . $now(), '##@GO' === $got && '2|between|' === $now());
$between(2, $delete, $checkin);
$t->check('11 a capture checks in, and its image was deleted: it is not made again', $gone());

$apply = static function () {
    FosProgress::apply(new Task(1), (array)FosProgress::parse([
        'bytes_done' => 1, 'bytes_total' => 2, 'rate_bps' => 1, 'elapsed_s' => 1, 'remaining_s' => 1, 'partition_bytes' => 2000,
    ]));
};
$between(2, $edit, $apply);
$t->check('11 the progress route: the size is added, and both edits stay: ' . $now(), '2|between|1000:2000:' === $now());
$between(2, $delete, $apply);
$t->check('11 the progress route, and the image was deleted: it is not made again', $gone());

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the progress.php cases did not run');
    echo "SKIP: no php-cgi binary, so the progress.php cases were not run\n";
} else {
    $post = static function () use ($database) {
        $body = http_build_query([
            'mac' => ICG_MAC,
            'status' => base64_encode('108.53MB/min@00:01:23@00:04:17@12.50 GiB@44.20 GiB@ 28.28@2000'),
            'fogreporttoken' => ICG_TOKEN,
        ]);
        $env = ['SNAP_CHILD' => 'progress', 'REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
        return trim(problemCgi(__FILE__, '', wsafeEnv($database, $env), $body)['body']);
    };
    $got = $between(2, $edit, $post);
    $t->check("11 progress.php: the size is added, and both edits stay: $got " . $now(), '' === $got && '2|between|1000:2000:' === $now());
    $t->check('11 ... the task has the progress', '28.28' === $one('SELECT `taskPercentText` FROM `tasks`'));
    $between(2, $delete, $post);
    $t->check('11 progress.php, and the image was deleted: it is not made again', $gone());
}

// ----------------------------------- 12. a node pull before it moves files

// Node 2 pulls image 3 from node 1. The rule and the rows are the real ones.
$nodePull = static function (array $states = []) use ($seed, $pdo, $private) {
    $seed($states);
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmServeHttps` = 1, `ngmTlsPin` = 'pin' WHERE `ngmID` = 1");
    $pdo->exec(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmHostname`, `ngmPullHttps`)'
        . " VALUES (2, 'node2', 1, '0', '1', '127.0.0.2', 1)"
    );
    $pull = new ImagePull(null, null, [], null, static function () {
    });
    $seams = [];
    foreach (['now', 'secret', 'eligible', 'record'] as $name) {
        $seams[$name] = static function (...$with) use ($pull, $private, $name) {
            return $private(ImagePull::class, $name)->invoke($pull, ...$with);
        };
    }
    return new ImagePullNodeSource((object)['id' => 2, 'ip' => '127.0.0.2'], [], 3, $seams);
};
$pullRow = 'SELECT `ivState` FROM `imageVerifications` WHERE `ivImageID` = 3 AND `ivNodeID` = 2';
foreach (['a node pull that moves files' => true, 'a node pull with nothing to move' => false] as $what => $changes) {
    $source = $nodePull();
    $got = [$source->eligible(), $source->beforeMove($changes)];
    $t->check("12 $what, state 0: it goes on: " . $short([$got, $one($pullRow)]), [true, true] === $got && ($changes ? 'pulling' : '') === $one($pullRow));
    foreach ([1, 2] as $state) {
        $source = $nodePull();
        $was = $source->eligible();
        $setState(3, $state);
        $before = $world();
        $got = [$was, $source->beforeMove($changes)];
        $t->check("12 $what, the state becomes $state after the last check: it stops, and nothing is written: " . $short($got), [true, false] === $got && $before === $world());
    }
    $source = $nodePull();
    $before = $world();
    $got = $blind(static function () use ($source, $changes) {
        return $source->beforeMove($changes);
    });
    $t->check("12 $what, a read that fails: it stops, and nothing is written: " . $short($got), false === $got && $before === $world());
}

$locations = [];
$recorded = [];
$allowed = false;
$source = new ImagePullNodeSource((object)['id' => 2], [], 3, [
    'eligible' => static function () use (&$locations, &$allowed): bool {
        $locations[] = 'eligibility';
        return $allowed;
    },
    'record' => static function () use (&$locations, &$recorded): void {
        $locations[] = 'record';
        $recorded[] = true;
    }
]);
$matches = false;
$source->setReceiverCheck(static function () use (&$locations, &$matches): bool {
    $locations[] = 'placement';
    return $matches;
});
$t->check('12 refusal never resolves placement', !$source->beforeMove(true) && ['eligibility'] === $locations);
$allowed = true;
$locations = [];
$t->check('12 an eligible pull checks placement before recording a move',
    !$source->beforeMove(true) && ['eligibility', 'placement'] === $locations && [] === $recorded);
$matches = true;
$locations = [];
$t->check('12 matching placement follows eligibility and precedes publication',
    $source->beforeMove(true) && ['eligibility', 'placement', 'record'] === $locations);
$matches = false;
$locations = [];
$t->check('12 a moved pool is never marked verified',
    'stopped' === $source->done(1, [], []) && ['eligibility', 'placement'] === $locations);

$t->finish();
