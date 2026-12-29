<?php
/**
 * The change of the imaging engine of an image that has no data (#3690).
 *
 * FOG_TEST_SERIAL: holds a server-wide GET_LOCK, waits for its timeout, and forces races between connections; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. The files of one engine are of no use to the other one. A change
 * of an image that has files hides them, and a node that cannot be asked can
 * have files. So a change must ask each storage node that FOG uses, refuse
 * on any doubt, store all of its rows or none, and leave an image that FOG
 * does not deploy.
 *
 * Runs the real ImageEngineChange, Image, BootPin and managers. The SSH
 * session works on the local disk, and the question if a port answers is a
 * stand-in.
 *
 *  1. preview() of an empty image: allowed, a token, and nothing changed.
 *  2. Each reason in the database: its code, its text, in change() too.
 *  3. Each state of a storage node: data, no data, or unknown, which refuses.
 *     Which nodes are asked, and which are named as not checked.
 *  4. change(): what it resets, what it keeps, in both directions.
 *  5. A bad engine and a bad or old token.
 *  6. Two at once: a held lock, two changes, a new task, a node that is
 *     enabled in the middle.
 *  7. A failure in each statement rolls all of it back.
 *  8. The schedules that a WIM image cannot run.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-change-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine change DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\Image;
use FOG\Net\FOGSSH;
use FOG\Net\FOGURLRequests;
use FOG\Util\ImageEngineChange;
use FOG\Util\StoragePaths;

/**
 * One more connection to the scratch database.
 *
 * @param string $database its name
 *
 * @return \PDO
 */
function iecLink(string $database): \PDO
{
    $dsn = rtrim((string)preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';');
    $user = getenv('FOG_TEST_USER');
    $link = new \PDO(
        "$dsn;dbname=$database",
        false === $user ? 'root' : $user,
        (string)getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    // The fixture rows give only the columns that matter here.
    $link->exec("SET SESSION sql_mode = ''");
    return $link;
}

const IEC_TASK = 'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`)'
    . " VALUES (1, 't', 2, 1, 1, 1)";

// A new task of image 1 from another process: --task <database> <order>.
// 'before': it is made first, and committed when the change waits for it.
// 'after': it is made when the save of the image sleeps in its trigger. The
// answer is the generation and the state that are committed when the task is.
if ('--task' === ($argv[1] ?? '')) {
    $link = iecLink($argv[2]);
    $first = 'before' === $argv[3];
    if ($first) {
        $link->beginTransaction();
        $link->exec(IEC_TASK);
    }
    fwrite(STDOUT, "ready\n");
    $seen = false;
    for ($i = 0; $i < 400 && !$seen; $i++) {
        usleep(20000);
        $seen = 0 < (int)$link->query(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE '
            . ($first ? "(`INFO` LIKE '%FOR UPDATE' OR `INFO` LIKE '%LOCK IN SHARE MODE')" : "`STATE` = 'User sleep'")
            . ' AND `ID` <> CONNECTION_ID() AND `DB` = DATABASE()'
        )->fetchColumn();
    }
    $first ? $link->commit() : $link->exec(IEC_TASK);
    $found = $link->query('SELECT `imageGeneration`, `imageDataState` FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_NUM);
    fwrite(STDOUT, ($seen ? '' : 'nothing seen ') . (int)$found[0] . ' ' . (int)$found[1] . "\n");
    exit(0);
}

$isChild = '--change' === ($argv[1] ?? '');
if ($isChild) {
    FogTestHarness::boot('image-engine-change-db');
    $database = $argv[2];
    $pdo = iecLink($database);
    efdBind($pdo, $database);
} else {
    $pdo = efdBoot('enginechange');
    $database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    $pdo->exec("SET SESSION sql_mode = ''");
}
$t = new FogChecks();
error_reporting(E_ERROR | E_PARSE);
require_once __DIR__ . '/lib/wim-import-ssh.php';

/** The SSH session to each node, on the local disk. */
class IecSsh extends WidSsh
{
    /** @var string[] the address of each connect */
    public static $hosts = [];
    /** @var array what fails, by its name: the addresses or the paths */
    public static $fault = [];
    /** @var int the disconnects */
    public static $closes = 0;
    /** @var callable[] runs at a disconnect, by its number */
    public static $onClose = [];
    /** @var string[] each path that lstat was asked for */
    public static $stats = [];

    /**
     * Does this call fail?
     *
     * @param string $what the name of the fault
     * @param string $of   the address or the path
     *
     * @return bool
     */
    private static function fails(string $what, string $of): bool
    {
        return in_array($of, self::$fault[$what] ?? [], true);
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        $address = (string)$this->data['host'];
        self::$hosts[] = $address;
        if (self::fails('connect throws', $address)) {
            throw new \Exception('refused by the node');
        }
        return self::fails('login', $address) ? false : parent::connect($host, $port, $autologin, $connectmethod);
    }
    public function sftp()
    {
        if (self::fails('sftp', (string)$this->data['host'])) {
            throw new \Exception('the subsystem is off');
        }
    }
    public function disconnect()
    {
        self::$closes++;
        $run = self::$onClose[self::$closes] ?? null;
        if (null !== $run) {
            $run();
        }
        return parent::disconnect();
    }
    public function __call($func, $args)
    {
        if ('sftp_lstat' === $func) {
            self::$stats[] = $args[0];
            if (self::fails('session', $args[0])) {
                throw new \TypeError('ssh2_sftp_lstat(): supplied resource is not a valid SSH2 SFTP resource');
            }
            if (self::fails('lstat', $args[0])) {
                return false;
            }
        }
        return parent::__call($func, $args);
    }
    public function listDir($path)
    {
        return self::fails('list', $path) || !is_dir($path) ? null : parent::listDir($path);
    }
    /**
     * The real rule, on the lstat and the list of this session. The one of
     * WidSsh calls a failed lstat "gone".
     */
    public function isGone(string $path): bool
    {
        return FOGSSH::isGone($path);
    }
}

/** Says if a port of a node answers. */
class IecProbe extends FOGURLRequests
{
    /** @var array[] each question: address, port, timeout */
    public static $asked = [];
    /** @var string[] the addresses with an SSH port that is silent */
    public static $silent = [];

    public function isAvailable($urls, $timeout = 30, $port = -1)
    {
        self::$asked[] = [$urls, (int)$port, (int)$timeout];
        // The web port of each node answers.
        return [!in_array($urls, self::$silent, true) || !in_array((int)$port, [22, 2222], true)];
    }
}

FogTestHarness::setStatic('FOGBase', 'FOGSSH', new IecSsh());
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IecProbe());
// No node is this server, so each one is asked for its SSH port.
FogTestHarness::setStatic('FOGBase', 'ips', []);

// What a call answers, or 'code text' of what it throws.
$ask = static function (callable $call) {
    try {
        return $call();
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$preview = static function (int $imageID = 1) use ($ask) {
    return $ask(static function () use ($imageID) {
        return ImageEngineChange::preview($imageID);
    });
};
$change = static function (string $engine, string $token, int $imageID = 1) use ($ask) {
    return $ask(static function () use ($engine, $token, $imageID) {
        return ImageEngineChange::change($imageID, $engine, $token);
    });
};

// A second admin with the same token: --change <database> <log> <token>.
if ($isChild) {
    ini_set('error_log', $argv[3]);
    fwrite(STDOUT, "ready\n");
    fwrite(STDOUT, json_encode($change('wim', $argv[4])) . "\n");
    // The parent gives the verdict.
    FogTestHarness::markVerdict();
    exit(0);
}

$root = (string)tempnam(sys_get_temp_dir(), 'iec');
unlink($root);
mkdir($root);
register_shutdown_function('widRemove', $root);
// The errors that this test causes go to a file, not between the results.
ini_set('error_log', "$root.log");
register_shutdown_function('widRemove', "$root.log");
$other = iecLink($database);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'Everything', 'all')"
);
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64')");
$pdo->exec("INSERT INTO `remoteServers` (`rsID`, `rsName`) VALUES (1, 'secret-server')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'secret-host', 1), (2, 'h2', 2)");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'members'), (2, 'others')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1), (2, 2)');
foreach ([
    1 => ['Deploy', 'type=down', 'user'], 2 => ['Capture', 'type=up', 'user'], 8 => ['Multicast', 'type=down mc=yes', 'user'],
    14 => ['Wake', '', 'fog'], 15 => ['Deploy debug', 'type=down', 'user'], 16 => ['Capture debug', 'type=up', 'user'],
    17 => ['Deploy no snapins', 'type=down', 'user'], 18 => ['Fast wipe', 'mode=wipe', 'user'],
] as $id => list($name, $args, $kind)) {
    $pdo->prepare('INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`) VALUES (?, ?, ?, ?, ?)')
        ->execute([$id, $name, 'x', $args, $kind]);
}

// Node 1 and image 1 are in group 1, node 2 is in group 2, and node 3 is a
// disabled one in group 1. Image 1 has a value in each field, and no file.
$seed = static function () use ($pdo, $root) {
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        widRemove("$root/$name");
    }
    foreach ([
        'nfsGroupMembers', 'storageNodePaths', 'images', 'imageGroupAssoc', 'tasks', 'imageManifestFiles',
        'imageVerifications', 'imageArchive', 'imageRestore', 'imageOnNode', 'multicastSessions', 'remoteImages',
        'bootPins', 'contentTransfers', 'scheduledTasks', 'auditLog', 'globalSettings', 'winpeMedia',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $node = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
        . " VALUES (?, ?, ?, '1', ?, ?, ?, ?, 'u', 'p', 10)"
    );
    foreach ([1 => [1, '1'], 2 => [2, '1'], 3 => [1, '0']] as $id => list($group, $enabled)) {
        mkdir("$root/n$id");
        touch("$root/n$id/.mntcheck");
        $node->execute([$id, "node$id", $group, "$root/n$id", "$root/n$id", $enabled, "10.0.0.$id"]);
    }
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imageDesc`, `imagePath`, `imageSize`, `imageTypeID`,'
        . ' `imagePartitionTypeID`, `imageOSID`, `imageFormat`, `imageCompress`, `imageEnabled`, `imageReplicate`,'
        . ' `imageServerSize`, `imageSectorSize`, `imageArchID`, `imageGeneration`, `imageAllowRemotePull`, `imageArchiveKeep`,'
        . ' `imageEngine`, `imageCaptureSettings`, `imageWimCompress`, `imageCleanBootEntries`, `imageWimIndex`,'
        . ' `imageWimAppliedBytes`, `imageWimRecovery`, `imageWimFastStartupOff`) VALUES'
        . " (1, 'Win11', 'kept', 'win11', '100:200', 1, 1, 1, '2', 9, 0, 0, 77, 4096, 1, 4, 1, 3, 'partclone', '{\"a\":1}', 'fast', 2, 3, 9, 1, 1),"
        . " (2, 'secret-image', 'x', 'office', '5:6', 1, 1, 1, '2', 9, 1, 1, 7, 512, 1, 4, 1, 3, 'partclone', '{\"b\":1}', 'fast', 0, 1, 0, 0, 0)"
    );
    $pdo->exec(
        'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`, `igaNewest`, `igaNewestSince`)'
        . " VALUES (1, 1, 1, 1, '2030-01-01 00:00:00'), (2, 1, 1, 1, '2030-01-01 00:00:00')"
    );
    $pdo->exec(
        'INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
        . " VALUES (1, 4, 'd1p1.img', 7, 'x', NOW()), (2, 4, 'd1p1.img', 7, 'x', NOW())"
    );
    $pdo->exec(
        'INSERT INTO `imageVerifications` (`ivImageID`, `ivNodeID`, `ivGeneration`, `ivState`, `ivLastSuccessGeneration`)'
        . " VALUES (1, 1, 4, 'verified', 4)"
    );
    $pdo->exec(
        'INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpExpires`) VALUES'
        . " (1, 'a', 'image', 1, '2099-01-01'), (2, 'b', 'image', 2, '2099-01-01'), (3, 'c', 'session', 1, '2099-01-01'),"
        . " (4, 'd', 'image', 1, '2099-01-01')"
    );
    $pdo->exec(
        'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`)'
        . " VALUES ('a', 1, 4, 1, 1, '2099-01-01'), ('b', 2, 4, 1, 1, '2099-01-01')"
    );
    IecSsh::$hosts = IecSsh::$fault = IecSsh::$onClose = IecSsh::$stats = [];
    IecSsh::$closes = 0;
    IecProbe::$asked = IecProbe::$silent = [];
    FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
};
// Each row that a refusal must not change.
$world = static function () use ($pdo) {
    $all = [];
    foreach (['images', 'imageGroupAssoc', 'imageManifestFiles', 'imageVerifications', 'bootPins', 'contentTransfers', 'hosts', 'auditLog'] as $table) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
$sql = static function (string $statement) use ($pdo) {
    return static function () use ($pdo, $statement) {
        $pdo->exec($statement);
    };
};
$put = static function (string $file) use ($root) {
    return static function () use ($root, $file) {
        is_dir(dirname("$root/$file")) || mkdir(dirname("$root/$file"), 0755, true);
        file_put_contents("$root/$file", 'x');
    };
};
$folder = static function (string $path) use ($root) {
    return static function () use ($root, $path) {
        mkdir("$root/$path", 0755, true);
    };
};

$connect = static function (int $id): array {
    return ['code' => 'unknown', 'text' => "FOG cannot connect to the storage node node$id, so it cannot check it for data. Start the node, or disable it in FOG if it is retired."];
};
$connectInUse = static function (int $id): array {
    return ['code' => 'unknown', 'text' => "FOG cannot connect to the storage node node$id, so it cannot check it for data. The node is disabled, but its storage group has no other node to use. Start the node, or enable another node in that group."];
};
$mount = static function (int $id, string $path = '') use ($root): array {
    return ['code' => 'unknown', 'text' => 'The folder ' . ($path ?: "$root/n$id") . " on the storage node node$id has no .mntcheck file. Mount the disk. If it is mounted, create that empty file."];
};
$noPath = static function (int $id): array {
    return ['code' => 'unknown', 'text' => "The storage node node$id has no FTP path, so FOG cannot check it for data. Set its FTP path first."];
};
$closed = static function (int $id, string $path): array {
    return ['code' => 'unknown', 'text' => "FOG cannot read $path on the storage node node$id. Check its permissions."];
};
$data = static function (int $id, string $path) use ($root): array {
    return ['code' => 'data', 'text' => "This image has data: $root/$path on the storage node node$id."];
};
$noNode = ['code' => 'no_node', 'text' => 'FOG found no enabled storage node to check.'];
$https = 'A WIM image needs HTTPS: turn on "Serve images over HTTPS" on its storage nodes, and "Accept captures over HTTPS" on the node that takes the capture.';
$winpe = 'A WIM image needs WinPE boot media, and FOG found no complete one that is set to "Use for WIM imaging". Turn on that setting for one on the WinPE Boot Media page.';
$changedText = '409 The image or a storage node changed after the preview. Open the preview again.';

// ----- 1. the preview of an image with no file

$seed();
$before = $world();
$got = $preview();
$t->check('an image with no file can change: ' . json_encode($got), is_array($got) && true === $got['allowed'] && [] === $got['refusals']);
$t->check('the token is a sha256', 1 === preg_match('/^[0-9a-f]{64}$/D', $got['token']));
$t->check('from, to and name', ['partclone', 'wim', 'Win11'] === [$got['from'], $got['to'], $got['name']]);
$t->check('the disabled node is named as not checked', ['node3'] === $got['notChecked']);
$t->check(
    'the warning to WIM: ' . json_encode($got['warnings']),
    [$https, $winpe] === $got['warnings']
);
$t->check('a node of another storage group is asked too, the disabled one is not', ['10.0.0.1', '10.0.0.2'] === IecSsh::$hosts);
$t->check(
    'the SSH port of each node is asked first, for one second: ' . json_encode(IecProbe::$asked),
    [['10.0.0.1', 22, 1], ['10.0.0.2', 22, 1]] === IecProbe::$asked
);
$t->check('each session is closed', 0 === IecSsh::$open && 2 === IecSsh::$closes);
$t->check('the preview changes nothing', $before === $world());
$t->check('the same state gives the same token', $got['token'] === $preview()['token']);
$pdo->exec("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 1");
$got = $preview();
$t->check('a WIM image changes to Partclone', $got['allowed'] && ['wim', 'partclone'] === [$got['from'], $got['to']]);
$t->check(
    'the warning to Partclone names the kept values: ' . json_encode($got['warnings']),
    ['Image Type: Single Disk. Image Partition: Everything. Check them before the capture.'] === $got['warnings']
);

// The WinPE media (#3773): the check of the readiness box, to WIM only.
$media = $sql(
    'INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`,'
    . ' `wpmWimSHA256`, `wpmWimSize`, `wpmWimImaging`)'
    . " VALUES (1, 'pe', REPEAT('a', 64), 1, REPEAT('b', 64), 1, REPEAT('c', 64), 1, 1)"
);
foreach ([
    'no media' => [static function () {
    }, true],
    'media that is set' => [$media, false],
    'media that is not set' => [static function () use ($media, $pdo) {
        $media();
        $pdo->exec('UPDATE `winpeMedia` SET `wpmWimImaging` = 0');
    }, true],
    'media that is not complete' => [static function () use ($media, $pdo) {
        $media();
        $pdo->exec("UPDATE `winpeMedia` SET `wpmWimSHA256` = ''");
    }, true],
    'a failed read of the media' => [$sql('RENAME TABLE `winpeMedia` TO `winpeMedia_gone`'), true],
] as $what => list($set, $warns)) {
    $seed();
    $set();
    $got = $preview();
    $t->check(
        "to WIM, $what: " . json_encode($got),
        is_array($got) && true === $got['allowed'] && ($warns ? [$https, $winpe] : [$https]) === $got['warnings']
    );
    $done = $change('wim', $got['token'] ?? '');
    $t->check("to WIM, $what: a warning stops nothing: " . json_encode($done), 'wim' === ($done['engine'] ?? ''));
    $got = $preview();
    $t->check(
        "to Partclone, $what: no warning about WinPE: " . json_encode($got),
        is_array($got) && 1 === count($got['warnings']) && 0 === strpos($got['warnings'][0], 'Image Type: ')
    );
    if ('a failed read of the media' === $what) {
        $pdo->exec('RENAME TABLE `winpeMedia_gone` TO `winpeMedia`');
    }
}
$seed();
$t->check('a missing image: 404', '404 No such image.' === $preview(99) && '404 No such image.' === $change('wim', 'x', 99));
$pdo->exec("UPDATE `images` SET `imageEngine` = 'foo' WHERE `imageID` = 1");
$t->check('an engine that FOG does not know: 409', '409 Unknown imaging engine.' === $preview() && '409 Unknown imaging engine.' === $change('wim', 'x'));

// ----- 2. what stops it in the database

$session = static function (int $state) use ($sql) {
    return $sql("INSERT INTO `multicastSessions` (`msName`, `msImage`, `msNFSGroupID`, `msState`) VALUES ('secret-session', '1', 1, $state)");
};
$restore = static function (int $source, int $new, string $state) use ($sql) {
    return $sql("INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`) VALUES ($source, 1, $new, '$state')");
};
$archive = static function (string $state, int $protected = 0, int $generation = 2) use ($sql) {
    return $sql("INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaProtected`) VALUES (1, $generation, 1, '$state', $protected)");
};
$path = static function (string $value, int $imageID = 1) use ($pdo) {
    return static function () use ($pdo, $value, $imageID) {
        $pdo->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = ?')->execute([$value, $imageID]);
    };
};
$texts = [
    'edition' => 'This image uses the WIM file of another image, so it has the engine of that image.',
    'editions' => 'Other images use the WIM file of this image. Delete those images first.',
    'protected' => 'This image is protected. Turn off Image Protected first.',
    'generations' => 'This image has archived generations. Delete them on the Generations tab first.',
    'restore' => 'A generation is being restored. Wait until it is done.',
    'task' => 'This image has an active task. Wait for it or cancel it.',
    'multicast' => 'A multicast session uses this image. Wait for it or cancel it.',
    'landing' => 'A capture of this image is still landing. Try again when it is done.',
    'remote' => 'This image is pulled from another FOG server. Remove the link first.',
    'moving' => 'This image is being moved on a storage node. Try again when it is done.',
    'path' => 'The path of this image is not a folder inside the image store. Correct the path first.',
    'folder' => 'Another image uses the folder of this image, or a folder inside it. Give each image a folder of its own.',
    'state' => 'This image cannot be used now. Its imaging engine is being changed.',
];
$reason = static function (string ...$codes) use ($texts): array {
    return array_map(static function (string $code) use ($texts): array {
        return ['code' => $code, 'text' => $texts[$code]];
    }, $codes);
};
$protectedGeneration = static function (int $generation): array {
    return ['code' => 'generation_protected', 'text' => "Generation $generation is protected. Remove the protection first."];
};
$task = static function (int $state, int $imageID = 1) use ($sql) {
    return $sql(
        'INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`)'
        . " VALUES ('t', 1, $state, 1, $imageID)"
    );
};
$both = static function (callable ...$steps) {
    return static function () use ($steps) {
        foreach ($steps as $step) {
            $step();
        }
    };
};
$link = $sql('INSERT INTO `remoteImages` (`riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`) VALUES (1, 9, 1)');
$moving = static function (int $imageID, int $on) use ($sql) {
    return $sql("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`, `ionMoving`) VALUES ($imageID, 1, 1, $on)");
};
$landing = static function (int $imageID) use ($sql) {
    return $sql("UPDATE `imageGroupAssoc` SET `igaNewest` = 2 WHERE `igaImageID` = $imageID");
};
$cases = [
    'an edition' => ['wim', $sql('UPDATE `images` SET `imageWimSourceID` = 2 WHERE `imageID` = 1'), $reason('edition')],
    'the owner of an edition' => ['wim', $sql("UPDATE `images` SET `imageWimSourceID` = 1, `imageEngine` = 'wim' WHERE `imageID` = 2"), $reason('editions')],
    'a protected image' => ['partclone', $sql('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1'), $reason('protected')],
    'a state that this version does not know' => ['partclone', $sql('UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 1'), $reason('state')],
    'two protected generations and one that is not' => [
        'partclone',
        $both($archive('archived', 1, 2), $archive('archived', 0, 3), $archive('pending', 1, 1)),
        array_merge([$protectedGeneration(1), $protectedGeneration(2)], $reason('generations'))
    ],
    'an archived generation' => ['partclone', $archive('archived'), $reason('generations')],
    'a generation that waits' => ['partclone', $archive('pending'), $reason('generations')],
    'a generation that failed' => ['partclone', $archive('failed'), $reason('generations')],
    'a restore of it that waits' => ['partclone', $restore(1, 2, 'queued'), $reason('restore')],
    'a restore of it that runs' => ['partclone', $restore(1, 2, 'running'), $reason('restore')],
    'a restore of it that places its files' => ['partclone', $restore(1, 2, 'placing'), $reason('restore')],
    'a restore into it' => ['partclone', $restore(2, 1, 'running'), $reason('restore')],
    'a queued task' => ['partclone', $task(1), $reason('task')],
    'a task in progress' => ['partclone', $task(3), $reason('task')],
    'a queued multicast session' => ['partclone', $session(1), $reason('multicast')],
    'a multicast session in progress' => ['partclone', $session(3), $reason('multicast')],
    'a capture that lands' => ['partclone', $landing(1), $reason('landing')],
    'a linked image' => ['partclone', $link, $reason('remote')],
    'an image that moves on a node' => ['partclone', $moving(1, 1), $reason('moving')],
    'a path that leaves the store' => ['partclone', $both($path('../win11'), $put('n1/win11/f')), $reason('path')],
    'no path' => ['partclone', $both($path(''), $put('n1/win11/f')), $reason('path')],
    'another image with the same folder' => ['partclone', $path('/win11/', 2), $reason('folder')],
    'another image inside the folder' => ['partclone', $path('win11/sub', 2), $reason('folder')],
    'three reasons at once' => [
        'partclone',
        $both($sql('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1'), $task(1), $put('n1/win11/f')),
        array_merge($reason('protected', 'task'), [$data(1, 'n1/win11')])
    ],
    // What does not stop it.
    'an ended task' => ['partclone', $both($task(4), $task(5), $task(1, 2)), []],
    'an ended multicast session' => ['partclone', $both($session(4), $session(5)), []],
    'an ended restore' => ['partclone', $both($restore(1, 2, 'done'), $restore(2, 1, 'failed')), []],
    'another image that lands and moves' => ['partclone', $both($landing(2), $moving(2, 1), $moving(1, 0)), []],
];
foreach ($cases as $what => list($engine, $setup, $want)) {
    $seed();
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$engine' WHERE `imageID` = 1");
    $to = 'wim' === $engine ? 'partclone' : 'wim';
    $token = $preview()['token'];
    $setup();
    IecSsh::$connects = 0;
    $before = $world();
    $got = $preview();
    $t->check(
        "$what: " . json_encode($got['refusals'] ?? $got),
        $want === $got['refusals'] && ([] === $want) === $got['allowed'] && ([] === $want) === ('' !== $got['token'])
    );
    $said = json_encode($got);
    $t->check("$what: names no other image, host, session or server", 0 === preg_match('/secret-/', $said));
    $t->check("$what: the disabled node is named also when it is refused", ['node3'] === $got['notChecked']);
    if ('path' === ($want[0]['code'] ?? '')) {
        $t->check("$what: no node is asked", !IecSsh::connected());
    }
    if ([] === $want) {
        continue;
    }
    $got = $change($to, $token);
    $t->check(
        "$what: the change is refused with each reason, and changes nothing: " . json_encode($got),
        '409 ' . implode(' ', array_column($want, 'text')) === $got && $before === $world()
    );
}

// Current moves share the database checks without treating protection or
// historical generations as blockers. An edition still shares its files.
foreach ([
    'protected, with a protected archive and a remote link' => [
        $both($sql('UPDATE images SET imageProtect = 1 WHERE imageID = 1'), $archive('archived', 1), $link), []
    ],
    'queued deployment' => [$task(1), ['task']],
    'running deployment' => [$task(3), ['task']],
    'running multicast' => [$session(3), ['multicast']],
    'archive restore' => [$restore(1, 2, 'queued'), ['restore']],
    'landing capture' => [$landing(1), ['landing']],
    'competing move' => [$moving(1, 1), ['moving']],
    'shared folder' => [$path('win11/sub', 2), ['folder']],
    'WIM edition' => [$sql("UPDATE images SET imageEngine = 'wim', imageWimSourceID = 2 WHERE imageID = 1"), ['edition']],
    'WIM source' => [$sql("UPDATE images SET imageEngine = 'wim', imageWimSourceID = 1 WHERE imageID = 2"), []],
    'WIM source with a queued task for an edition' => [
        $both($sql("UPDATE images SET imageEngine = 'wim', imageWimSourceID = 1 WHERE imageID = 2"), $task(1, 2)), ['task']
    ],
] as $what => [$setup, $expectedCodes]) {
    $seed();
    $setup();
    $codes = array_column(ImageEngineChange::databaseRefusals(new Image(1), false, 'move'), 'code');
    $t->check("Current move: $what: " . json_encode($codes), $codes === $expectedCodes);
}

$seed();
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.1' WHERE ngmID = 2");
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES
    (101, 1, '$root/new', '$root/new', 1), (102, 2, '$root/n1', '$root/n1', 1)");
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (1, 1, 101, 0)');
$moves = ['imageID' => 1, 'nodeID' => 1, 'poolID' => 101];
$hold = static function (array $move, int $except = 0) use ($root): ?array {
    $target = (object)['id' => 1, 'name' => 'node1', 'storagegroupID' => 1, 'ip' => '10.0.0.1', 'ftppath' => "$root/n1"];
    return StoragePaths::poolFolderUser($target, 'win11', ["$root/n1"], $except, $move);
};
$t->check('move cleanup skips the confirmed new binding for exactly one node', null === $hold($moves));
$t->check('move cleanup needs the recorded destination pool', null !== $hold(['poolID' => 102] + $moves));
$pdo->exec('UPDATE imageOnNode SET ionMoving = 1 WHERE ionImageID = 1 AND ionNodeID = 1');
$t->check('move cleanup waits until the fence is released', null !== $hold($moves));
$pdo->exec('UPDATE imageOnNode SET ionMoving = 0 WHERE ionImageID = 1 AND ionNodeID = 1');
$pdo->exec("UPDATE storageNodePaths SET snpPath = '$root/n1/nested' WHERE snpID = 101");
$t->check('move cleanup refuses an overlapping new pool', null !== $hold($moves));
$pdo->exec("UPDATE storageNodePaths SET snpPath = '$root/new' WHERE snpID = 101");
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (1, 2, 102, 0)');
$t->check('move cleanup protects the same image on another record of the machine', [
    'id' => 1, 'name' => 'Win11', 'retry' => false
] === $hold($moves));
$t->check('move cleanup never honors the broad image-ID exclusion', null !== $hold($moves, 1));

$seed();
$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpDefault) VALUES
    (101, 1, '$root/n1', '$root/n1', 1, 1), (102, 1, '$root/new', '$root/new', 1, NULL),
    (103, 2, '$root/n2', '$root/n2', 1, 1)");
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (1, 2, 103, 0)');
$node = new \FOG\Items\StorageNode(1);
$pin = static function () use ($pdo): array {
    $pdo->beginTransaction();
    try {
        return StoragePaths::pinCurrentMove(1, 1, 102);
    } catch (\Throwable $error) {
        $pdo->rollBack();
        throw $error;
    }
};
$expected = ['source' => 101, 'target' => 102, 'generation' => 4, 'path' => 'win11'];
$t->check('move pins the current default to the selected node', $expected === $pin());
$pdo->rollBack();
$t->check('failure to record the job can roll back the pin', null === StoragePaths::assignedPool(1, 1));
$pin();
$pdo->commit();
$pdo->exec('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = 101');
$pdo->exec('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = 102');
$t->check('a later default change keeps the original source pinned', 101 === StoragePaths::assignedPool(1, 1));
$t->check('the other node keeps its independent placement', 103 === StoragePaths::assignedPool(1, 2));
try {
    StoragePaths::placement(new Image(1), $node);
    $t->check('the resolver refuses the move-fenced node', false);
} catch (\RuntimeException $error) {
    $t->check('the resolver refuses the move-fenced node', false !== strpos($error->getMessage(), 'being moved'));
}
$pdo->exec('UPDATE imageOnNode SET ionMoving = 0 WHERE ionImageID = 1 AND ionNodeID = 1');
$t->check('move honors an explicit non-default source', $expected === $pin());
$pdo->rollBack();
try {
    StoragePaths::pinCurrentMove(1, 1, 102);
    $t->check('move needs a transaction that stores the job', false);
} catch (\LogicException $error) {
    $t->check('move needs a transaction that stores the job', true);
}
foreach ([101 => 'same pool', 103 => 'another node'] as $poolID => $problem) {
    $pdo->beginTransaction();
    try {
        StoragePaths::pinCurrentMove(1, 1, $poolID);
        $t->check("move rejects a destination on $problem", false);
    } catch (\RuntimeException $error) {
        $t->check("move rejects a destination on $problem", in_array($error->getCode(), [404, 409], true));
    } finally {
        $pdo->rollBack();
    }
}

$pinned = $pin();
StoragePaths::switchCurrentMove(1, 1, $pinned);
$pdo->commit();
$t->check('the switch records the new pool and lowers the fence', 102 === StoragePaths::assignedPool(1, 1)
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM imageOnNode WHERE ionMoving = 1')->fetchColumn());
$codes = static function (): array {
    return array_column(ImageEngineChange::databaseRefusals(new Image(1)), 'code');
};
foreach (['switched' => true, 'retiring' => true, 'failed' => false] as $state => $isMoving) {
    $pdo->exec("INSERT INTO imageMoveJobs (imjImageID, imjNodeID, imjState, imjStateAt, imjPlan, imjCreated, imjUpdated)
        VALUES (1, 1, '$state', NOW(), '{}', NOW(), NOW())");
    $t->check("with the fence down, a move that is $state " . ($isMoving ? 'refuses' : 'allows') . ' a change of the engine', $isMoving === in_array('moving', $codes(), true));
    $pdo->exec('DELETE FROM imageMoveJobs');
}

// ----- 3. does a storage node hold data?

$fault = static function (string $what, string ...$of) {
    return static function () use ($what, $of) {
        IecSsh::$fault[$what] = $of;
    };
};
$silent = static function (string ...$addresses) {
    return static function () use ($addresses) {
        IecProbe::$silent = $addresses;
    };
};
$node = static function (int $id, string $set) use ($sql) {
    return $sql("UPDATE `nfsGroupMembers` SET $set WHERE `ngmID` = $id");
};
$pool = static function (int $id, string $path, int $enabled) use ($pdo, $root) {
    return static function () use ($pdo, $root, $id, $path, $enabled) {
        is_dir("$root/$path") || mkdir("$root/$path");
        $pdo->prepare('INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (?, ?, ?, ?)')
            ->execute([$id, "$root/$path", "$root/$path", $enabled]);
    };
};
$do = static function (callable $work) use ($root) {
    return static function () use ($work, $root) {
        $work($root);
    };
};
$all = ['10.0.0.1', '10.0.0.2'];
$withDisabled = ['10.0.0.1', '10.0.0.2', '10.0.0.3'];
// what => [setup, refusals, the nodes with a connect, notChecked]
$cases = [
    // The image folder.
    'an empty image folder' => [$folder('n1/win11'), [], $all, ['node3']],
    'a file in the folder' => [$put('n1/win11/d1p1.img'), [$data(1, 'n1/win11')], $all, ['node3']],
    'one hidden file in the folder' => [$put('n1/win11/.x'), [$data(1, 'n1/win11')], $all, ['node3']],
    'an empty folder in the folder' => [$folder('n1/win11/sub'), [$data(1, 'n1/win11')], $all, ['node3']],
    'a file in place of the folder' => [$put('n1/win11'), [$data(1, 'n1/win11')], $all, ['node3']],
    'a link in place of the folder' => [
        $do(static function ($root) {
            mkdir("$root/n1/elsewhere");
            symlink("$root/n1/elsewhere", "$root/n1/win11");
        }),
        [$data(1, 'n1/win11')], $all, ['node3']
    ],
    'a link that leads nowhere' => [
        $do(static function ($root) {
            symlink("$root/n1/nowhere", "$root/n1/win11");
        }),
        [$data(1, 'n1/win11')], $all, ['node3']
    ],
    'a file on a node of another storage group' => [$put('n2/win11/f'), [$data(2, 'n2/win11')], $all, ['node3']],
    'files on both nodes' => [$both($put('n1/win11/f'), $put('n2/win11/f')), [$data(1, 'n1/win11'), $data(2, 'n2/win11')], $all, ['node3']],
    // The other image stores of a node.
    'a file in a second store of the node' => [
        $both($pool(1, 'p2', 1), $put('p2/.mntcheck'), $put('p2/win11/f')), [$data(1, 'p2/win11')], $all, ['node3']
    ],
    'a file in a store that is off' => [
        $both($pool(1, 'p2', 0), $put('p2/.mntcheck'), $put('p2/win11/f')), [$data(1, 'p2/win11')], $all, ['node3']
    ],
    'a second store with no disk' => [$pool(1, 'p2', 1), [$mount(1, "$root/p2")], $all, ['node3']],
    'the same store twice, one with a slash' => [$both($pool(1, 'n1/', 1), $put('n1/win11/f')), [$data(1, 'n1/win11')], $all, ['node3']],
    // Copies that a capture kept beside the folder.
    'a kept copy of this image' => [$put('n1/win11.movetmp.img1.gen3/f'), [$data(1, 'n1/win11.movetmp.img1.gen3')], $all, ['node3']],
    'a kept copy of this image with a number' => [$put('n1/win11.movetmp.img1.gen3.2/f'), [$data(1, 'n1/win11.movetmp.img1.gen3.2')], $all, ['node3']],
    'a kept copy that names no image' => [$put('n1/win11.movetmp/f'), [$data(1, 'n1/win11.movetmp')], $all, ['node3']],
    'a kept copy whose delete began' => [$put('n1/win11.movetmp.img1.gen3.drop/f'), [$data(1, 'n1/win11.movetmp.img1.gen3.drop')], $all, ['node3']],
    'a kept copy of another image' => [$put('n1/win11.movetmp.img2.gen3/f'), [], $all, ['node3']],
    'a folder with a longer name' => [$put('n1/win11-old/f'), [], $all, ['node3']],
    // A path in a folder.
    'a nested path with no parent' => [$path('a/b'), [], $all, ['node3']],
    'a nested path with data' => [$both($path('a/b'), $put('n1/a/b/f')), [$data(1, 'n1/a/b')], $all, ['node3']],
    'a nested path with a kept copy' => [$both($path('a/b'), $put('n1/a/b.movetmp/f')), [$data(1, 'n1/a/b.movetmp')], $all, ['node3']],
    // What cannot be read is no "no data".
    'a node that does not answer' => [$silent('10.0.0.2'), [$connect(2)], ['10.0.0.1'], ['node3']],
    'a node that takes no password' => [$fault('login', '10.0.0.2'), [$connect(2)], $all, ['node3']],
    'a node whose connect throws' => [$fault('connect throws', '10.0.0.1'), [$connect(1)], $all, ['node3']],
    'a node with SFTP off' => [$fault('sftp', '10.0.0.1'), [$connect(1)], $all, ['node3']],
    'a session that ends' => [$fault('session', "$root/n1/win11"), [$connect(1)], $all, ['node3']],
    'a node with no address' => [$node(2, "`ngmHostname` = ' '"), [$connect(2)], ['10.0.0.1'], ['node3']],
    'a node with no user' => [$node(2, "`ngmUser` = ''"), [$connect(2)], ['10.0.0.1'], ['node3']],
    'a node with no FTP path' => [$node(2, "`ngmFTPPath` = ''"), [$noPath(2)], $all, ['node3']],
    'a disk that is not mounted' => [
        $do(static function ($root) {
            unlink("$root/n1/.mntcheck");
        }),
        [$mount(1)], $all, ['node3']
    ],
    'an image store that is gone' => [
        $do(static function ($root) {
            widRemove("$root/n1");
        }),
        [$mount(1)], $all, ['node3']
    ],
    'a .mntcheck that is a folder' => [
        $do(static function ($root) {
            unlink("$root/n1/.mntcheck");
            mkdir("$root/n1/.mntcheck");
        }),
        [$mount(1)], $all, ['node3']
    ],
    'a .mntcheck that is a link' => [
        $do(static function ($root) {
            rename("$root/n1/.mntcheck", "$root/n1/x");
            symlink("$root/n1/x", "$root/n1/.mntcheck");
        }),
        [$mount(1)], $all, ['node3']
    ],
    'a folder that lstat cannot read' => [$both($folder('n1/win11'), $fault('lstat', "$root/n1/win11")), [$closed(1, "$root/n1/win11")], $all, ['node3']],
    'a folder that cannot be listed' => [$both($folder('n1/win11'), $fault('list', "$root/n1/win11")), [$closed(1, "$root/n1/win11")], $all, ['node3']],
    'an empty folder in a store that cannot be listed' => [
        $both($folder('n1/win11'), $fault('list', "$root/n1")), [$closed(1, "$root/n1")], $all, ['node3']
    ],
    'no folder in a store that cannot be listed' => [
        $fault('list', "$root/n1"), [$closed(1, "$root/n1/win11"), $closed(1, "$root/n1")], $all, ['node3']
    ],
    // Which nodes are asked.
    'an enabled node with Max Clients 0' => [$both($node(2, '`ngmMaxClients` = 0'), $put('n2/win11/f')), [$data(2, 'n2/win11')], $all, ['node3']],
    'files on a disabled node' => [$put('n3/win11/f'), [], $all, ['node3']],
    'a disabled node that does not answer' => [$silent('10.0.0.3'), [], $all, ['node3']],
    'two disabled nodes' => [
        $both($node(2, "`ngmIsEnabled` = '0'"), $put('n2/win11/f')), [], ['10.0.0.1'], ['node2', 'node3']
    ],
    'files on a disabled node that FOG deploys from' => [
        $both($node(1, '`ngmGroupID` = 3'), $put('n3/win11/f')), [$data(3, 'n3/win11')], $withDisabled, []
    ],
    'a dead disabled node that FOG deploys from' => [
        $both($node(1, '`ngmGroupID` = 3'), $silent('10.0.0.3')), [$connectInUse(3)], $all, []
    ],
    'an empty disabled node that FOG deploys from' => [$node(1, '`ngmGroupID` = 3'), [], $withDisabled, []],
    'a disabled node beside one with Max Clients 0' => [
        $both($node(1, '`ngmMaxClients` = 0'), $put('n3/win11/f')), [$data(3, 'n3/win11')], $withDisabled, []
    ],
    'a disabled node alone in a group that is not of the image' => [
        $both($node(3, '`ngmGroupID` = 3'), $put('n3/win11/f')), [], $all, ['node3']
    ],
    'an image in no group: the lowest group counts' => [
        $both($sql('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 1'), $node(1, '`ngmGroupID` = 3'), $put('n3/win11/f')),
        [$data(3, 'n3/win11')], $withDisabled, []
    ],
    'an image in a second group with only a disabled node' => [
        $both($sql('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 3)'), $node(3, '`ngmGroupID` = 3'), $put('n3/win11/f')),
        [$data(3, 'n3/win11')], $withDisabled, []
    ],
    'no node at all' => [$sql('DELETE FROM `nfsGroupMembers`'), [$noNode], [], []],
    'only a disabled node, in another group' => [
        $both($sql('DELETE FROM `nfsGroupMembers` WHERE `ngmID` < 3'), $node(3, '`ngmGroupID` = 3')), [$noNode], [], ['node3']
    ],
    'two nodes with one address and one store' => [
        $both($node(2, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1/'"), $put('n1/win11/f')), [$data(1, 'n1/win11')], ['10.0.0.1'], ['node3']
    ],
    'two nodes with one address and two SSH ports' => [
        $both($node(2, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1', `ngmSshPort` = 2222"), $put('n1/win11/f')),
        [$data(1, 'n1/win11'), $data(2, 'n1/win11')], ['10.0.0.1', '10.0.0.1'], ['node3']
    ],
];
foreach ($cases as $what => list($setup, $want, $hosts, $notChecked)) {
    $seed();
    $setup();
    $got = $preview();
    $t->check(
        "$what: " . json_encode($got['refusals'] ?? $got),
        $want === $got['refusals'] && ([] === $want) === $got['allowed']
    );
    $t->check("$what: the nodes with a connect: " . json_encode(IecSsh::$hosts), $hosts === IecSsh::$hosts);
    $t->check("$what: not checked: " . json_encode($got['notChecked']), $notChecked === $got['notChecked']);
    $t->check("$what: no session stays open", 0 === IecSsh::$open);
    foreach (IecProbe::$asked as list($address)) {
        if ([] !== $notChecked && !in_array('10.0.0.3', $hosts, true) && '10.0.0.3' === $address) {
            $t->check("$what: a node that is not checked is not asked for its port", false);
        }
    }
}
// A dead node is refused at the change too, and the reason is in the log only.
$seed();
$token = $preview()['token'];
$before = $world();
IecProbe::$silent = ['10.0.0.2'];
$got = $change('wim', $token);
$t->check('a node that went silent after the preview refuses the change: ' . json_encode($got), '409 ' . $connect(2)['text'] === $got && $before === $world());
$t->check(
    'the log says why',
    false !== strpos((string)file_get_contents("$root.log"), 'Imaging engine change: storage node node2: the SSH port does not answer')
);
$seed();
$put('n2/win11/f')();
$before = $world();
$got = $change('wim', $token);
$t->check('files that came after the preview refuse the change', '409 ' . $data(2, 'n2/win11')['text'] === $got && $before === $world());
$seed();
$pdo->exec('DELETE FROM `nfsGroupMembers`');
$before = $world();
$t->check('no node to ask refuses the change', '409 FOG found no enabled storage node to check.' === $change('wim', $token) && $before === $world());
// This server needs no question, and its files are read all the same.
$seed();
$put('n1/win11/f')();
FogTestHarness::setStatic('FOGBase', 'ips', ['10.0.0.1']);
IecProbe::$silent = ['10.0.0.1'];
$got = $preview();
FogTestHarness::setStatic('FOGBase', 'ips', []);
$t->check(
    'the node on this server is not asked for its port, and it is checked',
    [$data(1, 'n1/win11')] === $got['refusals'] && ['10.0.0.2'] === array_column(IecProbe::$asked, 0)
);
// Its own SSH port, not the common one.
$seed();
$node(1, '`ngmSshPort` = 2222')();
$preview();
$t->check('the SSH port of the node is asked', ['10.0.0.1', 2222, 1] === IecProbe::$asked[0]);

// ----- 4. the change

// The two locks of a change. The names are written out here: a rename in one
// place would let a capture and a change run at the same time.
$locks = [
    'the image' => 'fog_landing_' . md5("$database|image|1"),
    'its folder on the first node' => 'fog_landing_' . md5('10.0.0.1|' . mb_strtolower(trim("$root/n1/win11", '/'), 'UTF-8')),
];
// Another connection asks: the one that has a lock gets it a second time.
$free = static function () use ($other, $locks): bool {
    foreach ($locks as $name) {
        if (1 !== (int)$other->query('SELECT IS_FREE_LOCK(' . $other->quote($name) . ')')->fetchColumn()) {
            return false;
        }
    }
    return true;
};
$setting = static function (array $values) use ($pdo) {
    foreach ($values as $key => $value) {
        $pdo->prepare('INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES (?, ?)')->execute([$key, $value]);
    }
};
foreach ([
    ['partclone', 'wim', 0, ['FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT' => '0', 'FOG_PIGZ_COMP' => '3'], '0', '3'],
    ['wim', 'partclone', 0, ['FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT' => '99', 'FOG_PIGZ_COMP' => '23'], '5', '6'],
    ['partclone', 'wim', 0, ['FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT' => 'x', 'FOG_PIGZ_COMP' => ''], '5', '6'],
    // An image that waits for data can change back.
    ['wim', 'partclone', 1, [], '5', '6'],
    ['partclone', 'wim', 1, ['FOG_IMAGE_COMPRESSION_FORMAT_DEFAULT' => '6', 'FOG_PIGZ_COMP' => '0'], '6', '0'],
] as list($from, $to, $state, $settings, $format, $compress)) {
    $what = "$from to $to in state $state" . ($settings ? ' with ' . json_encode($settings) : '');
    $seed();
    $pdo->exec("UPDATE `images` SET `imageEngine` = '$from', `imageDataState` = $state WHERE `imageID` = 1");
    $setting($settings);
    $before = $world();
    $token = $preview()['token'];
    $got = $change($to, $token);
    $t->check("$what: the locks are free after it", $free());
    $t->check("$what: the answer: " . json_encode($got), ['engine' => $to, 'from' => $from, 'generation' => 5] === $got);
    $after = $world();
    $want = [
        'imageEngine' => $to, 'imageDataState' => '1', 'imageGeneration' => '5', 'imageFormat' => $format, 'imageCompress' => $compress,
        'imageCleanBootEntries' => '0', 'imageWimCompress' => 'max', 'imageWimRecovery' => '0', 'imageWimIndex' => '1',
        // Both engines use the Fast Startup option, so it keeps its 1 (#4014).
        'imageWimFastStartupOff' => '1', 'imageWimAppliedBytes' => '0', 'imageSize' => '', 'imageServerSize' => '0', 'imageArchID' => null, 'imageSectorSize' => null,
        'imageCaptureSettings' => null,
    ];
    $strings = static function (array $row): array {
        return array_map(static function ($value) {
            return null === $value ? null : (string)$value;
        }, $row);
    };
    $wanted = array_merge($strings($before['images'][0]), $want);
    $found = $strings($after['images'][0]);
    $t->check(
        "$what: the fields of the old engine have their default, each other one is kept: " . json_encode(array_diff_assoc($found, $wanted)),
        $wanted === $found
    );
    $t->check("$what: the other image is as it was", $before['images'][1] === $after['images'][1]);
    $t->check(
        "$what: no group has the newest copy",
        [0, null] === [(int)$after['imageGroupAssoc'][0]['igaNewest'], $after['imageGroupAssoc'][0]['igaNewestSince']]
        && 1 === (int)$after['imageGroupAssoc'][0]['igaPrimary']
        && $before['imageGroupAssoc'][1] === $after['imageGroupAssoc'][1]
    );
    $t->check("$what: the old checksums are gone, those of the other image are not", [$before['imageManifestFiles'][1]] === $after['imageManifestFiles']);
    $t->check("$what: the verification stays, for the old generation", $before['imageVerifications'] === $after['imageVerifications']);
    $t->check("$what: the open transfers end", [$before['contentTransfers'][1]] === $after['contentTransfers']);
    $t->check("$what: only the boot PINs of the image are revoked", [1, 0, 0, 1] === array_map('intval', array_column($after['bootPins'], 'bpRevoked')));
    $t->check(
        "$what: the audit log gives the reason: " . json_encode(array_column($after['auditLog'], 'alText')),
        ['pin=1; imaging engine changed', 'pin=4; imaging engine changed']
        === array_values(array_filter(array_column($after['auditLog'], 'alText'), static function ($text) {
            return 0 === strpos((string)$text, 'pin=');
        }))
    );
    $t->check("$what: the hosts keep the image", $before['hosts'] === $after['hosts']);
    $again = $change($to, $token);
    $t->check(
        "$what: a second post of the same token is refused: " . json_encode($again),
        '409 This image already uses this imaging engine. Reload the page.' === $again && $after === $world()
    );
    $t->check("$what: it can change back", '' !== $token && is_array($change($from, $preview()['token'])));
}

// ----- 5. a bad engine, a bad token

$seed();
$token = $preview()['token'];
$before = $world();
foreach (['WIM', '', 'foo', 'partclone '] as $bad) {
    $got = $change($bad, $token);
    $t->check('the engine ' . json_encode($bad) . ' is refused: ' . $got, '400 Imaging engine must be partclone or wim.' === $got);
}
$t->check('the engine that it has is refused', '409 This image already uses this imaging engine. Reload the page.' === $change('partclone', $token));
$t->check('no token is refused', '400 Open the preview first.' === $change('wim', ''));
$t->check('a wrong token is refused', $changedText === $change('wim', str_repeat('0', 64)) && $changedText === $change('wim', 'x'));
$t->check('none of them changes a thing', $before === $world());
$second = $sql("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`) VALUES (4, 'node4', 2, 'x', '$root/n2', '1', '10.0.0.4', 'u')");
$old = [
    'the path was edited' => $path('win12'),
    'the generation went up' => $sql('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1'),
    'the state changed' => $sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1'),
    'a node was added' => $second,
    'a disabled node was added' => $both($second, $node(4, "`ngmIsEnabled` = '0'")),
    'a disabled node was enabled' => $node(3, "`ngmIsEnabled` = '1'"),
    'a node was disabled' => $node(2, "`ngmIsEnabled` = '0'"),
    'a node got another path' => $node(2, "`ngmFTPPath` = '$root/n1'"),
    'a node got another SSH port' => $node(2, '`ngmSshPort` = 2222'),
    'a node got a second store' => $both($pool(2, 'p2', 1), $put('p2/.mntcheck')),
];
foreach ($old as $what => $step) {
    $seed();
    $step();
    $before = $world();
    $got = $change('wim', $token);
    $t->check("the token is old when $what: " . json_encode($got), $changedText === $got && $before === $world());
    $t->check("a new preview gives another token when $what", $preview()['allowed'] && $token !== $preview()['token']);
}

// ----- 6. two at once

// A capture that lands, an import and a pull hold these locks.
foreach ($locks as $what => $name) {
    $seed();
    $before = $world();
    $held = (int)$other->query('SELECT GET_LOCK(' . $other->quote($name) . ', 0)')->fetchColumn();
    $got = $change('wim', $token);
    $other->query('SELECT RELEASE_LOCK(' . $other->quote($name) . ')')->fetchAll();
    $t->check(
        "another process has the lock of $what: " . json_encode($got),
        1 === $held && '409 Another process writes the files of this image. Try again.' === $got && $before === $world()
    );
    $t->check("another process has the lock of $what: the other lock is free after it", $free());
}
$seed();
$t->check('a refused change frees its locks', $changedText === $change('wim', 'x') && $free());
$t->check('and the next one goes through', is_array($change('wim', $token)));

// After the checks of the nodes and before the transaction: the last session
// of the second preview is closed.
$window = [
    'a new task' => [$task(1), $reason('task')],
    'a new multicast session' => [$session(1), $reason('multicast')],
    'a new edition' => [$sql("UPDATE `images` SET `imageWimSourceID` = 1, `imageEngine` = 'wim' WHERE `imageID` = 2"), $reason('editions')],
    'a new generation' => [$archive('pending'), $reason('generations')],
    'a new restore' => [$restore(1, 2, 'queued'), $reason('restore')],
    'a new link' => [$link, $reason('remote')],
    'a new move' => [$moving(1, 1), $reason('moving')],
    'another image with the folder' => [$path('win11', 2), $reason('folder')],
    'a node that is enabled' => [$node(3, "`ngmIsEnabled` = '1'"), null],
    'a node that is disabled' => [$node(2, "`ngmIsEnabled` = '0'"), null],
    'a node that is new' => [$second, null],
    'another path' => [$path('win12'), null],
    'another generation' => [$sql('UPDATE `images` SET `imageGeneration` = 9 WHERE `imageID` = 1'), null],
    'another state' => [$sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1'), null],
    'another engine' => [$sql("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 1"), null],
    'a protection' => [$sql('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1'), null],
    'an owner of the file' => [$sql('UPDATE `images` SET `imageWimSourceID` = 2 WHERE `imageID` = 1'), null],
];
foreach ($window as $what => list($step, $want)) {
    $seed();
    $before = null;
    IecSsh::$onClose = [2 => static function () use ($step, $world, &$before) {
        $step();
        $before = $world();
    }];
    $got = $change('wim', $token);
    $t->check(
        "$what between the checks and the transaction refuses the change: " . json_encode($got),
        (null === $want ? $changedText : '409 ' . $want[0]['text']) === $got && null !== $before && $before === $world()
    );
}

// A task on another connection.
$race = static function (string $order, callable $work) use ($database, $pdo) {
    if ('after' === $order) {
        $pdo->exec('CREATE TRIGGER `iec_slow` BEFORE UPDATE ON `images` FOR EACH ROW SET @iec = SLEEP(1)');
    }
    $proc = proc_open([PHP_BINARY, __FILE__, '--task', $database, $order], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $got = $work();
    $said = trim((string)fgets($pipes[1]));
    array_map('fclose', $pipes);
    proc_close($proc);
    $pdo->exec('DROP TRIGGER IF EXISTS `iec_slow`');
    return [$got, $said];
};
$work = static function () use ($change, $token) {
    return $change('wim', $token);
};
// From 11.6.2 on, MariaDB refuses the read of a row that is newer than the
// snapshot of the transaction. That refuses the change too, with another text.
$isolates = [] !== $pdo->query("SHOW VARIABLES LIKE 'innodb_snapshot_isolation'")->fetchAll()
    && 1 === (int)$pdo->query('SELECT @@innodb_snapshot_isolation')->fetchColumn();
foreach ([false, true] as $key) {
    $with = $key ? ' (with the foreign key)' : '';
    if ($key) {
        $seed();
        $pdo->exec(
            'ALTER TABLE `tasks` ADD CONSTRAINT `fk_tasks_taskImageID` FOREIGN KEY (`taskImageID`)'
            . ' REFERENCES `images` (`imageID`) ON DELETE SET NULL'
        );
    }
    $seed();
    $before = $world();
    list($got, $said) = $race('before', $work);
    $t->check(
        "a task made just before the change refuses it$with: " . json_encode([$got, $said]),
        ('409 ' . $texts['task'] === $got || ($isolates && !$key && 0 === strpos((string)json_encode($got), '"500 ')))
        && '4 0' === $said && $before === $world()
    );
    $seed();
    list($got, $said) = $race('after', $work);
    $t->check(
        "a task made during the change starts after it, on an image that waits for data$with: " . json_encode([$got, $said]),
        is_array($got) && '5 1' === $said
    );
}
$pdo->exec('ALTER TABLE `tasks` DROP FOREIGN KEY `fk_tasks_taskImageID`');

// Two admins with one token.
$seed();
$proc = proc_open([PHP_BINARY, __FILE__, '--change', $database, "$root.log", $token], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
do {
    $line = fgets($pipes[1]);
} while (false !== $line && 'ready' !== trim($line));
$mine = $change('wim', $token);
$theirs = json_decode((string)fgets($pipes[1]), true);
array_map('fclose', $pipes);
proc_close($proc);
$refusedTexts = ['409 This image already uses this imaging engine. Reload the page.', $changedText];
$t->check(
    'of two changes at once one is done, and the other is refused: ' . json_encode([$mine, $theirs]),
    1 === count(array_filter([$mine, $theirs], 'is_array'))
    && 1 === count(array_intersect([is_array($mine) ? '' : $mine, is_array($theirs) ? '' : $theirs], $refusedTexts))
);
$t->check('the generation goes up by one', '5' === (string)$world()['images'][0]['imageGeneration']);

// ----- 7. a failure in each statement

foreach ([
    'the engine' => ['UPDATE', 'images', "IF NEW.`imageEngine` <> OLD.`imageEngine` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF"],
    'the fields' => ['UPDATE', 'images', "IF NEW.`imageGeneration` <> OLD.`imageGeneration` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF"],
    'the newest copy' => ['UPDATE', 'imageGroupAssoc', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'"],
    'the checksums' => ['DELETE', 'imageManifestFiles', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'"],
    'the transfers' => ['DELETE', 'contentTransfers', "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'"],
    'a boot PIN' => ['UPDATE', 'bootPins', "IF 4 = OLD.`bpID` THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF"],
    // The statement works, and the PIN is not revoked.
    'a boot PIN, with no error' => ['UPDATE', 'bootPins', 'IF 4 = OLD.`bpID` THEN SET NEW.`bpRevoked` = 0; END IF'],
] as $what => list($verb, $table, $body)) {
    $seed();
    $before = $world();
    $pdo->exec("CREATE TRIGGER `iec_no` BEFORE $verb ON `$table` FOR EACH ROW BEGIN $body; END");
    $got = $change('wim', $token);
    $pdo->exec('DROP TRIGGER `iec_no`');
    $t->check(
        "$what is not stored: the change fails with no detail: " . json_encode($got),
        '500 An internal error occurred. Quote the reference in instance to the administrator.' === $got
    );
    $t->check("$what is not stored: nothing is changed", $before === $world());
    $t->check("$what is not stored: the next change works", is_array($change('wim', $token)));
}

// ----- 8. the schedules that a WIM image cannot run

$seed();
$add = $pdo->prepare(
    'INSERT INTO `scheduledTasks` (`stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`, `stImageID`, `stActive`)'
    . " VALUES (?, 'C', ?, ?, ?, ?, ?)"
);
foreach ([
    // name, type, group, host or group ID, image ID, active
    ['host debug deploy', 15, '0', 1, null, '1'],
    ['host debug capture', 16, '0', 1, null, '1'],
    ['host deploy', 1, '0', 1, null, '1'],
    ['host deploy no snapins', 17, '0', 1, null, '1'],
    ['host capture', 2, '0', 1, null, '1'],
    ['host wake', 14, '0', 1, null, '1'],
    ['host wipe', 18, '0', 1, null, '1'],
    ['off', 15, '0', 1, null, '0'],
    ['host of another image', 15, '0', 2, null, '1'],
    ['group multicast of this image', 8, '1', 2, 1, '1'],
    ['group multicast of another image', 8, '1', 1, 2, '1'],
    ['group multicast, image of the hosts', 8, '1', 1, null, '1'],
    ['group debug capture', 16, '1', 1, null, '1'],
    ['group with hosts of another image', 16, '1', 2, null, '1'],
] as $row) {
    $add->execute($row);
}
$got = $preview();
$t->check(
    'the schedules that WIM cannot run are named, and refuse nothing: ' . json_encode($got['schedules']),
    ['group debug capture', 'group multicast of this image', 'group multicast, image of the hosts', 'host debug capture', 'host debug deploy']
    === (static function (array $names): array {
        sort($names);
        return $names;
    })($got['schedules']) && true === $got['allowed']
);
$t->check('the change leaves the schedules', is_array($change('wim', $got['token'])) && 14 === (int)$pdo->query('SELECT COUNT(*) FROM `scheduledTasks`')->fetchColumn());
$t->check('a change to Partclone names no schedule', [] === $preview()['schedules']);
$t->check('the image of the change is one that FOG does not deploy', 1 === (int)(new Image(1))->get('dataState'));

$t->finish();
