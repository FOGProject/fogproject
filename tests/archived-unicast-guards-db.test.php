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
 *  - HostManagement::archiveGenerationFor(): a value that is not
 *    archive:<non-negative integer>, or that is sent for another kind of
 *    task, is refused, and deployPost() passes it the task kind;
 *  - Host::resolveStorageTarget(): a node a listener chose is pinned when it
 *    holds the generation; otherwise the node of the image's group that holds
 *    it is pinned (#3332). A generation whose node is disabled, has
 *    maxClients below 1 or does not exist is refused. A Current deploy keeps
 *    the listener's node;
 *  - TaskQueue::checkIn(): a task whose source is Preparing is not checked in;
 *  - BootMenuBase::getTasking(): the pinned node replaces a node a boot
 *    listener sets, and a pinned node that is disabled or not Ready is refused.
 */

use FOG\Db\PDODB;
use FOG\Boot\BootMenuBase;
use FOG\Exception\DeployRefused;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskType;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;
use FOG\Net\ContentToken;
use FOG\Pages\HostManagement;
use FOG\Router\RouteProblem;
use FOG\TaskHandling\TaskConflicts;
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

// Image 10 has generation 0 on node 1, 1 on node 3 (disabled), 2 on node 4
// (no client slots) and 5 on node 2. Image 11 has generation 5 on node 1. A
// generation is on one node only (the iaImageGeneration key).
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
    . " (13, 11, 5, 1, 'archived'), (16, 10, 5, 2, 'archived')"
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
$ask = static function (array $query, array $readIo = []) use ($io, $token, &$lines): array {
    $lines = [];
    return ContentEndpoint::handle($token, $query + ['imageid' => '10'], $readIo + $io);
};

// logFault() never creates its directory; the installer does.
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
$r = $ask(['op' => 'manifest']);
$checks->check('content: a Preparing source answers 503 for the manifest', 503 === $r['status']);
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a Preparing source answers 503 for a file and sends nothing',
    503 === $r['status'] && [] === $lines);
$ready('done');
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a terminal source answers 503 and sends nothing', 503 === $r['status'] && [] === $lines);
$checks->check('content: the terminal source is logged, and the wait for a copy is not',
    1 === substr_count((string)@file_get_contents($faultLog), 'FOG content: task 20: '));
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
// An archived read does not go through the Current pool seam. This says nothing
// about a moving copy: ArchiveUnicast::ready() resolves the placement on every
// request, so ionMoving = 1 answers 503 here too. The approved design refuses a
// move while a deploy task is active, so the two states do not meet.
$currentPoolReads = 0;
$currentUnavailable = [
    'readPool' => static function () use (&$currentPoolReads): string {
        ++$currentPoolReads;
        throw new \RuntimeException('The current image is being moved');
    },
];
$r = $ask(['op' => 'manifest'], $currentUnavailable);
$json = json_decode($r['body'], true);
$checks->check('content: the pinned archive manifest survives a refused Current pool',
    200 === $r['status'] && 0 === ($json['generation'] ?? null)
    && in_array('a.img', array_column($json['files'] ?? [], 'path'), true));
$r = $ask(['op' => 'file', 'path' => 'a.img'], $currentUnavailable);
$checks->check('content: the pinned archive file survives a refused Current pool',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/.chunks/fog-archived-guards/deploy/21/a.img', $lines, true));
$checks->check('content: neither archived operation asks for the Current pool', 0 === $currentPoolReads);
$r = $ask(['op' => 'file', 'path' => 'inside-link/secret.img']);
$checks->check('content: a symlink from the deploy tree to another folder of the store is refused',
    503 === $r['status'] && [] === $lines);
$r = $ask(['op' => 'file', 'path' => 'outside-link/escape.img']);
$checks->check('content: a symlink from the deploy tree out of the store is refused with the same answer',
    503 === $r['status'] && [] === $lines);

// An admin drains the pinned node while a deploy runs. The slot check admits a
// new client only, so the running task keeps its manifest and files (#3332).
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 0 WHERE ngmID = 1");
$r = $ask(['op' => 'manifest']);
$checks->check('content: a running task still gets the manifest after the pinned node is set to maxClients 0',
    200 === $r['status']);
$r = $ask(['op' => 'file', 'path' => 'a.img']);
$checks->check('content: a running task still gets a file after the pinned node is set to maxClients 0',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/.chunks/fog-archived-guards/deploy/21/a.img', $lines, true));
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1");

// Current and the historical generation check their own store. A wrong UUID
// on Current must not block an archive still using the legacy FTP store.
mkdir($store . '/path10');
file_put_contents($store . '/path10/a.img', 'BBBB');
$db->exec(
    "INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt) VALUES"
    . " (10, 4, 'a.img', 4, '" . str_repeat('d', 64) . "', NOW())"
);
$currentTask = [
    'rows' => static function (string $sql, array $binds) use ($io, $taskRow): array {
        if (false !== strpos($sql, 'FROM `tasks`')) {
            return [['taskArchiveGeneration' => null] + $taskRow];
        }
        return $io['rows']($sql, $binds);
    },
];
$r = $ask(['op' => 'file', 'path' => 'a.img'], $currentTask);
$checks->check('content: before the pool is assigned, the Current file is sent',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images/path10/a.img', $lines, true));
$db->prepare(
    'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)'
    . ' VALUES (31, 1, ?, ?, 1, ?)'
)->execute([$store, $store, 'ffff-0000']);
$db->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (10, 1, 31)');
foreach ([['op' => 'manifest'], ['op' => 'file', 'path' => 'a.img']] as $query) {
    $r = $ask($query);
    $checks->check("content: the legacy archive still serves {$query['op']} after Current changes pool",
        200 === $r['status']);
}
$db->exec('UPDATE imageArchive SET iaPathID = 31 WHERE iaImageID = 10 AND iaGeneration = 0');
foreach (['Current' => $currentTask, 'archived' => []] as $copy => $readIo) {
    foreach ([['op' => 'manifest'], ['op' => 'file', 'path' => 'a.img']] as $query) {
        $r = $ask($query, $readIo);
        $checks->check("content: a wrong pool UUID answers 503 for the $copy {$query['op']} and sends nothing",
            503 === $r['status'] && [] === $lines);
    }
}
$checks->check('content: each refused read logs why the pool was refused',
    4 === substr_count((string)@file_get_contents($faultLog), 'FOG content: task 20: The disk of the storage pool '));
// A computer at its boot has a web request and no user.
$_SERVER['REQUEST_METHOD'] = 'GET';
$before = (string)file_get_contents($faultLog);
$screens = [];
foreach ([1, 2] as $try) {
    try {
        \FOG\Util\ArchiveUnicast::ready(20, 10, 1, 0, true);
    } catch (DeployRefused $e) {
        $screens[] = $e->getMessage();
    }
}
$status = $ask(['op' => 'manifest'])['status'];
unset($_SERVER['REQUEST_METHOD']);
$added = substr((string)file_get_contents($faultLog), strlen($before));
$checks->check('an archived deploy names no pool on the screen: ' . json_encode($screens),
    array_fill(0, 2, 'The disk of the storage pool of the image is not mounted, or another disk is mounted there.') === $screens);
$checks->check("the log has it once, also after a content request: $added",
    503 === $status && 1 === substr_count($added, PHP_EOL)
    && 1 === preg_match('/\] A computer was refused\. Storage node \S+: The disk of the storage pool ' . preg_quote($store, '/') . ' is not mounted/', $added));
$db->exec('UPDATE imageArchive SET iaPathID = NULL WHERE iaImageID = 10 AND iaGeneration = 0');
$db->exec('DELETE FROM imageOnNode WHERE ionImageID = 10');
$db->exec('DELETE FROM storageNodePaths WHERE snpID = 31');
$db->exec('DELETE FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 4');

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
$offer = static function () use ($model, $io): array {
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

// The archiveGeneration parse of HostManagement::deployPost(). The second
// argument is true only for an instant unicast deploy.
$refusal = 'Select a valid archive generation for an instant unicast deploy';
$parse = static function ($choice, bool $instantUnicast): array {
    try {
        return [HostManagement::archiveGenerationFor($choice, $instantUnicast), ''];
    } catch (\Exception $error) {
        return [null, $error->getMessage()];
    }
};
$checks->check('parse: an empty field is the current image', [null, ''] === $parse('', true));
$checks->check('parse: current is the current image', [null, ''] === $parse('current', true));
$checks->check('parse: archive:3 is generation 3', [3, ''] === $parse('archive:3', true));
$checks->check('parse: archive:0 is generation 0', [0, ''] === $parse('archive:0', true));
foreach (['archive:abc', 'archive:', 'archive:-1', 'archive:1.5', 'archive:1e2', 'archive:2147483648',
    'archive: 3x', 'archive:03', '3', 'archive', 'zzz'] as $bad) {
    $checks->check("parse: '$bad' is refused", [null, $refusal] === $parse($bad, true));
}
$checks->check('parse: an array value is refused', [null, $refusal] === $parse(['archive:1'], true));
$checks->check('parse: a generation on a task that is not an instant unicast deploy is refused',
    [null, $refusal] === $parse('archive:1', false));
// deployPost() must pass the flag from the task type and the schedule.
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/HostManagement.php');
$checks->check('deployPost passes deploy, not multicast and instant to the parse',
    false !== strpos($source, "\$TaskType->isDeploy && !\$TaskType->isMulticast && 'instant' === \$scheduleType"));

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
$resolve = static function (int $node, Image $image, ?int $generation) use ($probe, $listener): string {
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
// #3332: the host's own node serves the generation when it holds it.
$checks->check("node: the host's location node is pinned when it holds the generation",
    'node 2' === $resolve(2, $image10, 5));
// Otherwise the least-loaded node of the image's group that holds it is
// pinned, and the listener's node is ignored.
$checks->check('node: a listener node that does not hold the generation is replaced by the node that does',
    'node 1' === $resolve(2, $image10, 0));
$checks->check("node: a listener node with another image's generation is replaced by the node that holds this one",
    'node 2' === $resolve(1, $image10, 5));
// A generation is on one node. When that node cannot serve, no node can, and
// the task is refused as before.
$checks->check('node: a disabled node that holds the generation is refused',
    'refused' === $resolve(3, $image10, 1));
$checks->check('node: a node with maxClients below 1 that holds the generation is refused',
    'refused' === $resolve(4, $image10, 2));
$checks->check('node: a generation that no node holds is refused',
    'refused' === $resolve(2, $image10, 9));
$checks->check("node: the same generation of the right image is accepted", 'node 1' === $resolve(1, new Image(11), 5));
$checks->check('node: a Current deploy still takes the node the listener chose',
    'node 2' === $resolve(2, $image10, null));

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
        return true;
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
    public function saveLive(array $fields, ?callable $also = null)
    {
        $this->fields = $fields + $this->fields;
        return $this->save();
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

// BootMenuBase::getTasking: the node pinned on the task wins over a node a
// BOOT_TASK_NEW_SETTINGS listener sets (#3332), and the pinned node must
// still pass ArchiveUnicast::forTask().
class ArchiveBootTask extends ArchiveCheckinTask
{
    public function isValid()
    {
        return true;
    }
    public function isSnapinTasking($nums = false)
    {
        return false;
    }
    public function getTaskType()
    {
        return new TaskType(1);
    }
    public function getImage()
    {
        return new Image(10);
    }
}
class ArchiveBootHost extends Host
{
    /** @var ArchiveBootTask the host's task */
    public $bootTask;
    public function get($key = '')
    {
        if ('task' === $key) {
            return $this->bootTask;
        }
        if ('mac' === $key) {
            return new class {
                public function isImageIgnored()
                {
                    return false;
                }
                public function isPending()
                {
                    return false;
                }
                public function __toString()
                {
                    return '02:00:00:00:05:28';
                }
            };
        }
        return parent::get($key);
    }
}
class ArchiveBootMenu extends BootMenuBase
{
    /** @var string|null the refusal shown */
    public $refused = null;
    /** @var string|null the reason on the waiting screen */
    public $preparing = null;
    /** @var array|null the kernel arguments of the tasking */
    public $tasking = null;
    public function __construct()
    {
        $this->_kernel = '';
        $this->_storage = '';
    }
    public function printDefault()
    {
        $this->refused = 'printDefault';
    }
    protected function _printImageIgnored()
    {
        $this->refused = 'image ignored';
    }
    protected function _printDeployRefused($reason)
    {
        $this->refused = (string)$reason;
    }
    protected function _printArchivePreparing($reason)
    {
        $this->preparing = (string)$reason;
    }
    protected function _printTasking($kernelArgsArray)
    {
        $this->tasking = $kernelArgsArray;
    }
    protected function _printMemtestTasking()
    {
    }
}
$bootListener = new \stdClass();
$bootListener->node = 0;
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'BOOT_TASK_NEW_SETTINGS',
    static function (array $args) use ($bootListener) {
        $args['StorageNode'] = new StorageNode($bootListener->node);
    }
);
$db->exec("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.2' WHERE ngmID = 2");
$boot = static function (int $listenerNode) use ($bootListener): ArchiveBootMenu {
    $bootListener->node = $listenerNode;
    $host = new ArchiveBootHost();
    $host->bootTask = new ArchiveBootTask();
    FogTestHarness::setStatic('FOGBase', 'Host', $host);
    FogTestHarness::setStatic('FOGBase', 'remoteaddr', '10.0.0.50');
    $menu = new ArchiveBootMenu();
    ob_start();
    try {
        $menu->getTasking();
    } catch (\Throwable $error) {
        $menu->refused = 'THROWN ' . $error->getMessage();
    }
    ob_end_clean();
    return $menu;
};
$storageArg = static function (ArchiveBootMenu $menu): string {
    $flat = BootMenuBase::flattenKernelArgs((array)$menu->tasking);
    return preg_match('#storage=(\S*)#', $flat, $m) ? $m[1] : '';
};
$ready('ready');
$menu = $boot(2);
$checks->check("boot: a listener's node is replaced by the pinned node, which serves the task (got: "
    . var_export($menu->refused, true) . ')',
    null === $menu->refused && 0 === strpos($storageArg($menu), '10.0.0.1:'));
$menu = $boot(0);
$checks->check('boot: with no listener node the pinned node serves the task (got: '
    . var_export($menu->refused, true) . ')',
    null === $menu->refused && 0 === strpos($storageArg($menu), '10.0.0.1:'));
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '0' WHERE ngmID = 1");
$menu = $boot(2);
$checks->check('boot: a disabled pinned node is refused, not swapped for the listener node (got: '
    . var_export($menu->refused, true) . ')',
    null !== $menu->refused && null === $menu->tasking);
$db->exec("UPDATE nfsGroupMembers SET ngmIsEnabled = '1' WHERE ngmID = 1");
// An admin sets the pinned node to no client slots after the task was made.
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 0 WHERE ngmID = 1");
$menu = $boot(2);
$checks->check('boot: a pinned node with maxClients 0 is refused, not swapped for the listener node (got: '
    . var_export($menu->refused, true) . ')',
    null !== $menu->refused && null === $menu->tasking);
$db->exec("UPDATE nfsGroupMembers SET ngmMaxClients = 10 WHERE ngmID = 1");
$ready('preparing');
$menu = $boot(2);
$checks->check('boot: a Preparing source shows the waiting screen, not a refusal (got: '
    . var_export($menu->preparing, true) . ')',
    'Preparing archived generation 0' === $menu->preparing && null === $menu->refused && null === $menu->tasking);
$ready('done');
$menu = $boot(2);
$checks->check('boot: a pinned source that is not Ready is refused, not swapped for the listener node (got: '
    . var_export($menu->refused, true) . ')',
    null !== $menu->refused && null === $menu->tasking);
$ready('ready');
$db->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single disk', 'n')");
$db->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (101, 'bulk-archive-a', 10), (102, 'bulk-archive-b', 11)");
$db->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (101, '00:00:5e:00:53:11', '1'), (102, '00:00:5e:00:53:12', '1')");
$placements = new class {
    /** @var array<int, int> */
    private $nodes = [];

    public function record(int $hostID, int $nodeID): void
    {
        $this->nodes[$hostID] = $nodeID;
    }

    /** @return array<int, int> */
    public function get(): array
    {
        return $this->nodes;
    }

    public function clear(): void
    {
        $this->nodes = [];
    }
};
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'HOST_NEW_SETTINGS',
    static function (array $args) use ($placements): void {
        $id = (int)$args['Host']->get('id');
        $node = 101 === $id ? 1 : 2;
        $placements->record($id, $node);
        $args['StorageNode'] = new StorageNode($node);
    }
);
$bulkType = \FOG\Router\Route::getItem('tasktype', 1);
$bulk = static function (int $generation) use ($bulkType): void {
    Host::createArchivedBulkDeployments([101, 102], 10, $generation, $bulkType, [
        'name' => 'Archive bulk fixture', 'username' => 'fixture', 'shutdown' => false,
        'debug' => false, 'snapins' => false, 'snapinAbort' => false, 'wol' => false, 'firmwareFirst' => false,
    ]);
};
$bulkTaskCount = static function () use ($db): int {
    return (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID IN (101, 102)')->fetchColumn();
};
$sourceCount = (int)$db->query('SELECT COUNT(*) FROM imageDeploySources')->fetchColumn();
try {
    $bulk(0);
    $checks->check('a host with a different image aborts the selection', false);
} catch (\Exception $error) {
    $checks->check('a host with a different image aborts the selection after the first native placement',
        false !== strpos($error->getMessage(), 'share the selected image') && isset($placements->get()[101])
        && 0 === $bulkTaskCount() && $sourceCount === (int)$db->query('SELECT COUNT(*) FROM imageDeploySources')->fetchColumn());
}
$db->exec('UPDATE hosts SET hostImage = 10 WHERE hostID = 102');
try {
    $bulk(2);
    $checks->check('an unavailable generation leaves neither tasks nor new holds', false);
} catch (\Exception $error) {
    $checks->check('an unavailable generation leaves neither tasks nor new holds',
        0 === $bulkTaskCount() && $sourceCount === (int)$db->query('SELECT COUNT(*) FROM imageDeploySources')->fetchColumn());
}
// One host with an active imaging task refuses the whole batch and the
// message names that host. 101 sorts first, so its task is written and rolled back.
$db->exec("INSERT INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (1, 'Queued', 'd', 1, 'queued') ON DUPLICATE KEY UPDATE tsName = tsName");
$db->exec("INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskStateChangedTime) VALUES (9902, 'active fixture', 102, 1, 1, NOW())");
try {
    $bulk(0);
    $checks->check('an active task on one host refuses the batch and names it', false);
} catch (\Exception $error) {
    $checks->check('an active task on one host refuses the batch and names it: ' . $error->getMessage(),
        0 === strpos($error->getMessage(), 'bulk-archive-b: ') && false !== strpos($error->getMessage(), 'active task')
        && 0 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 101')->fetchColumn()
        && 1 === (int)$db->query('SELECT COUNT(*) FROM tasks WHERE taskHostID = 102')->fetchColumn());
}
$db->exec('DELETE FROM tasks WHERE taskID = 9902');
$placements->clear();
$bulk(0);
$checks->check('bulk applies native placement separately and pins both tasks to the holder',
    [101 => 1, 102 => 2] === $placements->get() && 2 === (int)$db->query(
        'SELECT COUNT(*) FROM tasks WHERE taskHostID IN (101, 102) AND taskNFSMemberID = 1 AND taskArchiveGeneration = 0'
    )->fetchColumn());
$checks->check('each selected host gets a distinct Preparing source for the selected generation',
    2 === (int)$db->query("SELECT COUNT(DISTINCT s.idsID) FROM imageDeploySources s JOIN tasks t ON s.idsOwnerType = 'task' AND s.idsOwnerID = t.taskID
        WHERE t.taskHostID IN (101, 102) AND s.idsArchiveID = 12 AND s.idsState = 'preparing'")->fetchColumn());

// With the conflict report (#4015): the same tasks, and a busy host refuses all.
$bulkTasks = $bulkTaskCount();
$report = static function () use ($bulkType): int {
    try {
        TaskConflicts::admit([101, 102], $bulkType, false, static function ($guard) use ($bulkType): void {
            Host::createArchivedBulkDeployments([101, 102], 10, 0, $bulkType, [
                'name' => 'bulk', 'username' => 'fixture', 'shutdown' => false, 'debug' => false, 'snapins' => false,
                'snapinAbort' => false, 'wol' => false, 'firmwareFirst' => false,
            ], $guard);
        });
    } catch (RouteProblem $e) {
        return $e->getCode();
    }
    return 0;
};
$busy = $report();
$checks->check("the conflict report refuses a bulk deploy over busy hosts (got: $busy)", 409 === $busy && $bulkTasks === $bulkTaskCount());
$db->exec('UPDATE tasks SET taskStateID = 5 WHERE taskHostID IN (101, 102)');
// Plugins choose a node here, so it must be settled before the rows are locked.
/** @var \ArrayObject<int, bool> $chosen */
$chosen = new \ArrayObject();
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('HOST_NEW_SETTINGS', static function () use ($chosen): void {
    $chosen[] = (bool)FogTestHarness::getStatic(PDODB::class, '_txOpen');
});
$free = $report();
$checks->check('the node of each host is settled before the locks', count($chosen) > 1 && !in_array(true, $chosen->getArrayCopy(), true));
$checks->check("and creates it for free hosts (got: $free)", 0 === $free && 2 === (int)$db->query(
    'SELECT COUNT(*) FROM tasks WHERE taskHostID IN (101, 102) AND taskStateID = 1 AND taskArchiveGeneration = 0'
        . ' AND taskNFSMemberID = 1'
)->fetchColumn());

// #3525: the generation has no manifest. The node service of the main server
// records it from the archive. For a storage node, which has a key of its own,
// nothing can, so the task is refused when it is made.
$create = static function () use ($bulk, $db): string {
    $db->exec("DELETE s FROM imageDeploySources s JOIN tasks t ON s.idsOwnerType = 'task' AND s.idsOwnerID = t.taskID"
        . ' WHERE t.taskHostID IN (101, 102)');
    $db->exec('DELETE FROM tasks WHERE taskHostID IN (101, 102)');
    try {
        $bulk(0);
        return '';
    } catch (\Exception $error) {
        return $error->getMessage();
    }
};
$db->exec("INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint) VALUES (1, 'fixture', '" . str_repeat('e', 64) . "')");
$got = $create();
$checks->check("a storage node deploys a generation that has a manifest (got: $got)", '' === $got && 2 === $bulkTaskCount());
$db->exec('DELETE FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 0');
$got = $create();
$checks->check("a storage node without the manifest is refused with the reason, and no task is made (got: $got)",
    false !== strpos($got, 'no recorded checksums') && 0 === $bulkTaskCount());
// The main server has a key of its own too (ADR 0063, D15), and it records
// the manifest itself. Its record holds an address of this machine.
$db->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.1' WHERE ngmID = 1");
$got = $create();
$checks->check("the main server's node with a key is accepted without a manifest (got: $got)", '' === $got && 2 === $bulkTaskCount());
$db->exec("UPDATE nodeIdentities SET niPendingKey = 'other', niPendingFingerprint = '" . str_repeat('f', 64) . "' WHERE niNodeID = 1");
$got = $create();
$checks->check("and with a key that waits for an admin (got: $got)", '' === $got && 2 === $bulkTaskCount());
$db->exec("UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.44' WHERE ngmID = 1");
$got = $create();
$checks->check("another machine with a key is still refused (got: $got)",
    false !== strpos($got, 'no recorded checksums') && 0 === $bulkTaskCount());
// The installer lets nginx bind any IPv6 address, so a bind cannot answer this.
$db->exec("UPDATE nfsGroupMembers SET ngmHostname = '2001:db8::77' WHERE ngmID = 1");
$got = $create();
$checks->check("and so is one with an IPv6 address (got: $got)",
    false !== strpos($got, 'no recorded checksums') && 0 === $bulkTaskCount());
$db->exec("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.1' WHERE ngmID = 1");
$db->exec('DELETE FROM nodeIdentities');
$got = $create();
$checks->check("the main server's node is accepted without a manifest (got: $got)", '' === $got && 2 === $bulkTaskCount());
$checks->finish();
