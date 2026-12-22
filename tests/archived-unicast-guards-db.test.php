<?php
/**
 * The guards of an archived unicast deployment each refuse on their own.
 *
 * tests/archived-unicast-source-db.test.php pins ArchiveUnicast itself. This
 * file pins the callers that must stay closed when the pinned source is not
 * Ready or is not the one the admin chose:
 *
 *  - ContentEndpoint: 503 while the task's source is not Ready, the archive
 *    deploy path when it is Ready, and a refusal for a path that leaves the
 *    deploy tree through a symlink;
 *  - ContentToken::forTask: no read token and no URL while the pinned source
 *    is not Ready, a token when it is Ready;
 *  - the archiveGeneration parse in HostManagement::deployPost(): a value that
 *    is not archive:<non-negative integer>, or that is sent for another kind
 *    of task, is refused;
 *  - Host::resolveStorageTarget(): a node a listener chose that does not hold
 *    the archive, is disabled or has maxClients below 1 is refused, as is
 *    another image's generation;
 *  - TaskQueue::checkIn(): a task whose source is Preparing is not checked in.
 *
 * The deployPost block is cut out of the file by its anchors, as
 * tests/hostinfo-deploy-policy.test.php does for hostinfo.php.
 */

use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;
use FOG\Net\ContentToken;
use FOG\TaskHandling\TaskQueue;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archived unicast guards: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

$db = nodeReportRigOpen('unicast_guards');
$checks = new FogChecks();
if (!class_exists(\FOG\Util\ArchiveUnicast::class)) {
    $checks->check('the archived unicast guards need ArchiveUnicast', false);
    $checks->finish();
    exit;
}

// A real directory for the image store, with a folder outside it.
$base = realpath(sys_get_temp_dir()) . '/archived-guards-' . getmypid() . '-' . bin2hex(random_bytes(3));
$store = $base . '/store';
$outside = $base . '/outside';
$deploy = $store . '/.chunks/fog-archived-guards/deploy/21';
mkdir($deploy, 0777, true);
mkdir($store . '/other-image', 0777, true);
mkdir($outside, 0777, true);
file_put_contents($deploy . '/a.img', 'AAAA');
file_put_contents($store . '/other-image/secret.img', 'SECRET');
file_put_contents($outside . '/escape.img', 'ESCAPE');
symlink($store . '/other-image', $deploy . '/inside-link');
symlink($outside, $deploy . '/outside-link');
register_shutdown_function(static function () use ($base) {
    if (is_dir($base)) {
        exec('rm -rf ' . escapeshellarg($base));
    }
});

// Image 10 has generation 0 on node 1, 1 on node 3 (disabled) and 2 on node 4
// (no client slots). Image 11 has generation 5 on node 1. Node 2 holds none.
$db->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
nodeReportRigNode($db, 1, 1, true);
nodeReportRigNode($db, 2, 1, false);
nodeReportRigNode($db, 3, 1, false);
nodeReportRigNode($db, 4, 1, false);
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 10, ngmRootPath = " . $db->quote($store)
    . " WHERE ngmID IN (1, 2, 3)");
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 3");
nodeReportRigImage($db, 10, 4, 1);
nodeReportRigImage($db, 11, 4, 1);
$db->exec("UPDATE images SET imageOSID = 1 WHERE imageID IN (10, 11)");
$db->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1), (11, 1, 1)");
$db->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', 'archived-guards')");
$db->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
$db->exec(
    "INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaState) VALUES"
    . " (12, 10, 0, 1, 'archived'), (14, 10, 1, 3, 'archived'), (15, 10, 2, 4, 'archived'),"
    . " (13, 11, 5, 1, 'archived')"
);
$write = $db->prepare(
    "INSERT INTO imageDeploySources (idsID,idsArchiveID,idsOwnerType,idsOwnerID,idsRoot,idsSettings,idsState)"
    . " VALUES (21,12,'task',20,?,?,'preparing')"
);
$write->execute([$store, '{"engine":"partclone","format":0,"compress":-1,"osID":null}']);
$ready = static function (string $state) use ($db): void {
    $db->exec("UPDATE imageDeploySources SET idsState = '$state' WHERE idsID = 21");
};
$db->exec(
    "INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt) VALUES"
    . " (10, 0, 'a.img', 4, '" . str_repeat('a', 64) . "', NOW()),"
    . " (10, 0, 'inside-link/secret.img', 6, '" . str_repeat('b', 64) . "', NOW()),"
    . " (10, 0, 'outside-link/escape.img', 6, '" . str_repeat('c', 64) . "', NOW())"
);

// ContentEndpoint: the task row is a fixture, every other query is the real
// database.
$token = bin2hex(random_bytes(32));
$taskRow = [
    'taskID' => 20, 'taskImageID' => 10, 'taskNFSMemberID' => 1, 'taskTypeID' => 1,
    'taskReadTokenHash' => hash('sha256', $token), 'taskArchiveGeneration' => '0',
];
$io = [
    'rows' => static function (string $sql, array $binds) use ($db, $taskRow): array {
        if (false !== strpos($sql, 'FROM `tasks`')) {
            return $binds[':hash'] === $taskRow['taskReadTokenHash'] ? [$taskRow] : [];
        }
        $statement = $db->prepare($sql);
        $statement->execute($binds);
        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    },
    'isLocal' => static function (string $host): bool {
        return '10.0.0.1' === $host;
    },
    'liveStates' => static function (): array {
        return [0, 1, 2, 3];
    },
];
$lines = [];
ContentSender::setHeaderSink(static function ($line) use (&$lines) {
    $lines[] = $line;
});
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store;
$ask = static function (array $query) use ($io, $token, &$lines): array {
    $lines = [];
    return ContentEndpoint::handle($token, $query + ['imageid' => '10'], $io);
};

$r = $ask(['op' => 'manifest']);
$checks->check('content: a Preparing source answers 503 for the manifest', 503 === $r['status']);
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a Preparing source answers 503 for a file and sends nothing',
    503 === $r['status'] && [] === $lines);
$ready('done');
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a terminal source answers 503 and sends nothing', 503 === $r['status'] && [] === $lines);
$ready('ready');
$r = $ask(['op' => 'manifest']);
$json = json_decode($r['body'], true);
$checks->check('content: a Ready source serves the manifest of the pinned generation, not the current one',
    200 === $r['status'] && 0 === ($json['generation'] ?? null)
    && in_array('a.img', array_column($json['files'] ?? [], 'path'), true));
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a Ready source sends the file from the archive deploy path',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/.chunks/fog-archived-guards/deploy/21/a.img', $lines, true));
$r = $ask(['op' => 'file', 'path' => 'inside-link/secret.img']);
$checks->check('content: a symlink from the deploy tree to another folder of the store is refused',
    503 === $r['status'] && [] === $lines);
$r = $ask(['op' => 'file', 'path' => 'outside-link/escape.img']);
$checks->check('content: a symlink from the deploy tree out of the store is refused with the same answer',
    503 === $r['status'] && [] === $lines);

// ContentToken::forTask: the offer.
$model = new class (['id' => 20, 'storagenodeID' => 1, 'imageID' => 10, 'typeID' => 1,
    'archiveGeneration' => 0, 'readTokenHash' => '']) {
    public $f;
    public function __construct(array $f)
    {
        $this->f = $f;
    }
    public function get($key)
    {
        return $this->f[$key] ?? null;
    }
    public function set($key, $value)
    {
        $this->f[$key] = $value;
        return $this;
    }
};
$pin = base64_encode(hash('sha256', 'node key', true));
$offer = static function () use ($model, $io, $pin): array {
    $task = clone $model;
    $node = new StorageNode(1);
    $type = new class {
        public function isDeploy()
        {
            return true;
        }
        public function isMulticast()
        {
            return false;
        }
        public function isCapture()
        {
            return false;
        }
    };
    $image = new $model(['id' => 10, 'generation' => 4]);
    return ContentToken::forTask($task, $type, $image, $node, true, [
        'exec' => static function (string $sql, array $binds): bool {
            return true;
        },
        'isLocal' => static function (string $host): bool {
            return false;
        },
    ] + $io);
};
$db->exec("UPDATE nfsGroupMembers SET ngmServeHttps = 1, ngmWebroot = 'fog', ngmTlsPin = " . $db->quote($pin) . " WHERE ngmID = 1");
$ready('preparing');
$values = $offer();
$checks->check('token: no offer while the pinned source is Preparing',
    '' === $values['fogcontenttoken'] && '' === $values['fogcontenturl']);
$ready('ready');
$values = $offer();
$checks->check('token: an offer for the Ready source, on the pinned node',
    1 === preg_match('/^[0-9a-f]{64}$/', $values['fogcontenttoken'])
    && false !== strpos($values['fogcontenturl'], '10.0.0.1')
    && $pin === $values['fogcontentpin']);

// The archiveGeneration parse of HostManagement::deployPost(), cut out by its
// anchors and run in a class that has FOGBase::requestParam().
$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/HostManagement.php'
);
$from = strpos($source, "            \$archiveGeneration = null;\n            \$generationChoice");
$to = strpos($source, '            if ($diskSelect && $scheduleType != ');
$block = (false === $from || false === $to || $from >= $to) ? '' : substr($source, $from, $to - $from);
$checks->check('the archiveGeneration parse is found by its anchors', '' !== $block);
class ArchiveGenerationProbe extends \FOG\Base\FOGBase
{
    /**
     * Run the block.
     *
     * @return array [the parsed generation, the refusal message or '']
     */
    public static function run(string $block, $TaskType, string $scheduleType): array
    {
        try {
            eval($block);
        } catch (\Exception $error) {
            return [null, $error->getMessage()];
        }
        return [$archiveGeneration, ''];
    }
}
$kind = static function (bool $deploy, bool $multicast) {
    return (object)['isDeploy' => $deploy, 'isMulticast' => $multicast];
};
$parse = static function ($choice, $type, string $schedule = 'instant') use ($block): array {
    $_POST = null === $choice ? [] : ['archiveGeneration' => $choice];
    $_GET = [];
    $answer = ArchiveGenerationProbe::run($block, $type, $schedule);
    $_POST = [];
    return $answer;
};
$refusal = 'Select a valid archive generation for an instant unicast deploy';
$checks->check('parse: no field is the current image', [null, ''] === $parse(null, $kind(true, false)));
$checks->check('parse: current is the current image', [null, ''] === $parse('current', $kind(true, false)));
$checks->check('parse: archive:3 is generation 3', [3, ''] === $parse('archive:3', $kind(true, false)));
$checks->check('parse: archive:0 is generation 0', [0, ''] === $parse('archive:0', $kind(true, false)));
foreach (['archive:abc', 'archive:', 'archive:-1', 'archive:1.5', 'archive:1e2', 'archive:2147483648',
    'archive: 3x', '3', 'archive', 'zzz'] as $bad) {
    $checks->check("parse: '$bad' is refused", [null, $refusal] === $parse($bad, $kind(true, false)));
}
$checks->check('parse: an array value is refused', [null, $refusal] === $parse(['archive:1'], $kind(true, false)));
$checks->check('parse: a generation on a task that is not a deploy is refused',
    [null, $refusal] === $parse('archive:1', $kind(false, false)));
$checks->check('parse: a generation on a multicast deploy is refused',
    [null, $refusal] === $parse('archive:1', $kind(true, true)));
$checks->check('parse: a generation on a scheduled deploy is refused',
    [null, $refusal] === $parse('archive:1', $kind(true, false), 'single'));

// Host::resolveStorageTarget: a node a listener chose.
/**
 * Stands in for FOGURLRequests: a node lookup asks whether the node is
 * reachable, and the answer here is always yes.
 */
class ArchiveGuardsOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new ArchiveGuardsOnline());
$image10 = new Image(10);
$probe = new Host();
// The listener (the Location plugin's seat) receives the payload by reference
// and assigns the node through it.
$listener = new \stdClass();
$listener->node = 0;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'HOST_NEW_SETTINGS',
    static function (array $args) use ($listener) {
        $args['StorageNode'] = new StorageNode($listener->node);
    }
);
$resolve = static function (int $node, Image $image, int $generation) use ($probe, $listener): string {
    $listener->node = $node;
    $type = (object)['isCapture' => false];
    try {
        $target = $probe->resolveStorageTarget($image, $type, false, $generation);
        return 'node ' . (int)$target['node']->get('id');
    } catch (DeployRefused $error) {
        return 'refused';
    }
};
$checks->check('node: a listener node that holds the archive, is enabled and has slots is accepted',
    'node 1' === $resolve(1, $image10, 0));
$checks->check('node: a listener node that does not hold the generation is refused',
    'refused' === $resolve(2, $image10, 0));
$checks->check('node: a disabled node that holds the generation is refused',
    'refused' === $resolve(3, $image10, 1));
$checks->check('node: a node with maxClients below 1 that holds the generation is refused',
    'refused' === $resolve(4, $image10, 2));
$checks->check("node: another image's generation is refused", 'refused' === $resolve(1, $image10, 5));
$checks->check("node: the same generation of the right image is accepted", 'node 1' === $resolve(1, new Image(11), 5));

// TaskQueue::checkIn: a Preparing source is not checked in.
class ArchiveCheckinTask extends Task
{
    /** @var array fields */
    public $fields = [
        'id' => 20, 'imageID' => 10, 'storagenodeID' => 1, 'storagegroupID' => 1,
        'typeID' => 1, 'archiveGeneration' => 0, 'stateID' => 1,
    ];
    /** @var bool whether taskCheckIn() ran */
    public $checkedIn = false;
    public function __construct()
    {
    }
    public function taskCheckIn()
    {
        $this->checkedIn = true;
    }
    public function getStorageNode()
    {
        return new StorageNode(1);
    }
    public function isCapture($nums = false)
    {
        return false;
    }
    public function isMulticast($nums = false)
    {
        return false;
    }
    public function isForced()
    {
        return true;
    }
    public function save()
    {
        return true;
    }
    public function getInFrontOfHostCount()
    {
        return 0;
    }
    public function get($key = '')
    {
        return $this->fields[$key] ?? '';
    }
    public function set($key, $value)
    {
        $this->fields[$key] = $value;
        return $this;
    }
}
$checkIn = static function () use ($image10): array {
    $task = new ArchiveCheckinTask();
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    foreach (['Task' => $task, 'imagingTask' => true, 'Image' => $image10] as $name => $value) {
        $property = new \ReflectionProperty(\FOG\TaskHandling\TaskingElement::class, $name);
        $property->setAccessible(true);
        $property->setValue($queue, $value);
    }
    FogTestHarness::setStatic('FOGBase', 'Host', new Host());
    $_POST = $_GET = [];
    ob_start();
    try {
        $queue->checkIn();
    } catch (\Throwable $error) {
        echo 'THROWN ' . $error->getMessage();
    }
    return [(string)ob_get_clean(), $task];
};
$ready('preparing');
list($out, $task) = $checkIn();
$checks->check("checkIn: a Preparing source is refused with its reason and the task is not started (got: $out)",
    false !== strpos($out, 'Preparing archived generation 0') && !$task->checkedIn);
$ready('ready');
list($out, $task) = $checkIn();
$checks->check("checkIn: a Ready source is checked in (got: $out)", $task->checkedIn);
$checks->finish();
