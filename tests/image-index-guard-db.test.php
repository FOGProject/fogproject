<?php
/**
 * The lock on the image files, and the questions of the chunk index child
 * (#3128).
 *
 * Runs the real ImageVerify, the real chunk-index.php as a child process and
 * the real locks on a per-run database. Only the account switch (setpriv), the
 * reconnect and the filesystem UUID are stand-ins.
 *
 *  1. The child asks while the database connection is closed between passes.
 *  2. The answer takes longer than default_socket_timeout, or never comes.
 *  3. Another connection holds the lock during a read, or at the publication.
 *  4. The placement or the engine changes at the worst moment.
 *  5. A killed child leaves no lock.
 *  6. A storage node and the main server take the same locks.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-index-guard-db.test.php
 *
 * FOG_TEST_SERIAL: it holds locks (GET_LOCK), kills processes and waits for
 * socket timeouts.
 *
 * PHP version 7.4+
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image index guard DB: FOG_TEST_DSN not set\n";
    exit(0);
}
if (0 === posix_geteuid()) {
    echo "SKIP image index guard DB: chunk-index.php refuses to run as root\n";
    exit(0);
}
require_once __DIR__ . '/lib/image-engine-job-rig.php';
require_once __DIR__ . '/lib/findmnt-stub.php';

use FOG\Db\NodeReadSchema;
use FOG\Db\PDODB;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Managers\ImageVerificationManager;
use FOG\Service\FileHashCache;
use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoragePaths;

$rig = new IejRig('indexguard');

/**
 * The service with a stand-in for setpriv and for the reconnect.
 */
class GuardWorker extends ImageVerify
{
    /** @var string */
    public static $setpriv = '';
    /** @var string */
    public static $database = '';
    /** @var int how many times it connected again */
    public $connects = 0;
    /** @var callable|null fn(int $call): void before each look at a placement */
    public $before = null;
    /** @var int looks at a placement since $before was set */
    public $looks = 0;
    /** @var callable|null fn(int $wait): void after each wait for the database */
    public $ready = null;
    /** @var int waits for the database */
    public $waits = 0;

    public function __construct()
    {
    }

    public function waitDbReady()
    {
        $this->_connect();
        if (null !== $this->ready) {
            ($this->ready)(++$this->waits);
        }
    }

    private function _connect(): void
    {
        if (!PDODB::isConnected()) {
            $this->connects++;
            $link = efdConnect(self::$database);
            $link->exec("SET SESSION sql_mode = ''");
            FogTestHarness::setStatic(PDODB::class, '_link', $link);
        }
    }

    protected static function _setprivPath($candidates = null)
    {
        return self::$setpriv;
    }

    protected static function _runAsAccount()
    {
        return ['uid' => 4242, 'gid' => 4343, 'name' => 'fogstore', 'dir' => '/'];
    }

    protected static function _chunkIndexScript()
    {
        return dirname(__DIR__) . '/packages/service/lib/chunk-index.php';
    }

    protected function imageWorkPlacement(Image $image, object $node): ?array
    {
        if (null !== $this->before) {
            ($this->before)(++$this->looks);
        }
        return parent::imageWorkPlacement($image, $node);
    }

    /** @param object $node Node under verification. */
    public function verify($node, int $image, bool $tick = false): bool
    {
        return (bool)$this->_verifyImage($node, $image, $tick);
    }

    /** @param object $node Node whose next image is indexed. */
    public function index($node, array $images): void
    {
        $this->before(null);
        $method = new \ReflectionMethod(ImageVerify::class, '_chunkIndexNode');
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }
        $method->invoke($this, $node, $images);
    }

    public function before(?callable $before): void
    {
        $this->before = $before;
        $this->looks = 0;
    }

    public function look(): void
    {
        $this->reapChunkIndex();
    }

    public function idle(): void
    {
        $this->releaseDbWhileIdle();
    }

    /**
     * @return array|null the child record
     *
     * @phpstan-impure
     */
    public function child(): ?array
    {
        return $this->chunkIndexProc;
    }

    /** @phpstan-impure */
    public function failed(): array
    {
        return $this->chunkIndexFailed;
    }

    /**
     * Looks until the child is gone; the number of looks, 0 for never.
     *
     * @phpstan-impure
     */
    public function finish(int $seconds = 20): int
    {
        $until = microtime(true) + $seconds;
        for ($looks = 1; microtime(true) < $until; $looks++) {
            $this->look();
            if (null === $this->chunkIndexProc) {
                return $looks;
            }
            usleep(50000);
        }
        return 0;
    }
}

$t = new FogChecks();
$bin = (string)tempnam(sys_get_temp_dir(), 'guard');
unlink($bin);
mkdir($bin);
register_shutdown_function('widRemove', $bin);
$uuid = findmntStub($bin);
// Drops the options of setpriv. The child gives up on a silent socket read
// after 1 second. The environment of the child is a clean one, so the stub of
// findmnt goes into its path here.
file_put_contents(
    $bin . '/setpriv',
    "#!/bin/sh\nPATH='$bin':\$PATH\nwhile [ \"\$1\" != '--' ]; do shift; done\nshift\nphp=\$1\nshift\n"
    . "exec \"\$php\" -d default_socket_timeout=1 \"\$@\"\n"
);
chmod($bin . '/setpriv', 0755);
GuardWorker::$setpriv = $bin . '/setpriv';
GuardWorker::$database = $rig->database;

$node = (object)[
    'id' => 1, 'ip' => '10.0.0.1', 'name' => 'node1', 'isMaster' => 1, 'storagegroupID' => 1,
    'ftppath' => $rig->root . '/n1'
];
$manager = new ImageVerificationManager();
$hash = hash('sha256', 'x');
$pool = $rig->root . '/pool-a';
$idx = 'pool-a/.chunks/index/office/d1p1.img.idx';
$rig->may('*');

// Image 2 (office) is on a managed pool of node 1.
$fresh = static function (array $files = ['d1p1.img']) use ($rig, $pool, $uuid, $hash): GuardWorker {
    $rig->seed();
    $rig->sql('DELETE FROM imageVerifications');
    $rig->setting(['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1]);
    $rig->sql('DELETE FROM imageManifestFiles');
    foreach ($files as $file) {
        $rig->put('pool-a/office/' . $file);
        touch($pool . '/office/' . $file, time() - 180);
        $rig->sql(
            'INSERT INTO imageManifestFiles (imfImageID, imfGeneration, imfPath, imfSize, imfSha256, imfCreatedAt)'
            . " VALUES (2, 4, '$file', 1, '$hash', NOW())"
        );
    }
    $id = StoragePaths::addPool(1, $pool, $uuid);
    $rig->sql("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (2, 1, $id)");
    return new GuardWorker();
};
$started = static function (GuardWorker $worker) use ($node): bool {
    $worker->verify($node, 2);
    $worker->index($node, [2]);
    return null !== $worker->child();
};
$lock = 'fog_landing_' . md5($rig->database . '|image|2');
$take = static function () use ($rig, $lock): bool {
    return 1 === (int)$rig->one("SELECT GET_LOCK('$lock', 0)");
};
$give = static function () use ($rig, $lock): void {
    $rig->one("SELECT RELEASE_LOCK('$lock')");
};
$isFree = static function () use ($rig, $lock): bool {
    return 1 === (int)$rig->one("SELECT IS_FREE_LOCK('$lock')");
};
$logged = static function (string $text) use ($rig): int {
    return substr_count((string)file_get_contents($rig->log), $text);
};
$state = static function () use ($manager): ?string {
    return $manager->currentRow(2, 1)['state'] ?? null;
};
$alive = static function (int $pid): bool {
    // A zombie waits for its new parent only.
    $stat = (string)@file_get_contents("/proc/$pid/stat");
    return '' !== $stat && 1 !== preg_match('/\) Z /', $stat);
};
$busyIndex = 'Another process uses the image files, so no index is written';
$busyCheck = 'Another process uses the image files, so no result is written';
$changedIndex = 'The image changed during the read, so no index is written';
$changedCheck = 'The image changed during the check, so no result is written';

// ------------------------------------------- 1. a closed database connection
$worker = $fresh();
$t->check('1 the child starts', $started($worker));
$worker->idle();
$worker->connects = 0;
$t->check('1 the connection is closed between passes', !PDODB::isConnected());
$looks = $worker->finish();
$t->check('1 the child asks with the connection closed: its index is published', $looks > 0 && $rig->has($idx));
$t->check('1 it connected for the answers, and closed the connection again', $worker->connects > 0 && !PDODB::isConnected());
$worker->waitDbReady();
$t->check('1 the lock is free, and nothing is marked failed', $isFree() && [] === $worker->failed());

// A pool image whose index is current does not keep the legacy root from its sweep.
$worker->index($node, [2]);
$due = new \ReflectionProperty(ImageVerify::class, '_chunkSweepDue');
if (PHP_VERSION_ID < 80100) {
    $due->setAccessible(true);
}
$t->check('1 the sweep of the legacy root is due on a node with a pool image', [1] === array_keys($due->getValue($worker)));

// A database error is no answer: the child waits for the next look.
$worker = $fresh();
$started($worker);
$worker->before(static function (int $call): void {
    if (1 === $call) {
        throw new \PDOException('server has gone away');
    }
});
usleep(500000);
$worker->look();
$t->check('1 a database error gives no answer, and the child waits', null !== $worker->child() && !$rig->has($idx));
$t->check('1 the next look answers, and the index is published', $worker->finish() > 0 && $rig->has($idx) && [] === $worker->failed());

// Two questions for each file, and a look comes each 5 seconds.
$many = array_map(static function (int $i): string {
    return "d1p$i.img";
}, range(1, 12));
$worker = $fresh($many);
$started($worker);
usleep(500000);
$looks = $worker->finish();
$t->check("1 an image with 12 files needs a few looks, not 24: $looks", $looks > 0 && $looks < 6);
$t->check('1 each of the 12 files has its index', 12 === count((array)glob($pool . '/.chunks/index/office/*.idx')));

// ------------------------------------------------------ 2. a late answer
$worker = $fresh();
$started($worker);
sleep(4);
$t->check('2 no answer for longer than the socket timeout: the child goes on when it comes', $worker->finish() > 0 && $rig->has($idx) && [] === $worker->failed());

// A parent as the service is: it has one end of the socket, which the child
// inherits too, and it is killed while the child waits.
$worker = $fresh();
file_put_contents(
    $bin . '/parent.php',
    '<?php $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);'
    . ' $p = proc_open(array_slice($argv, 1), [0 => ["file", "/dev/null", "r"], 1 => ["file", "/dev/null", "w"],'
    . ' 2 => ["file", "/dev/null", "w"], 3 => $pair[1]], $pipes, null,'
    . ' ["FOG_CHUNK_PARENT" => (string)getmypid()]); fclose($pair[1]);'
    . ' fread($pair[0], 1); echo proc_get_status($p)["pid"], "\n"; sleep(60);'
);
$class = (string)(new \ReflectionClass(\FOG\Util\ImageChunker::class))->getFileName();
$parent = proc_open(
    [
        PHP_BINARY, $bin . '/parent.php', PHP_BINARY, dirname(__DIR__) . '/packages/service/lib/chunk-index.php',
        (string)realpath($class), $pool, 'index-checked', 'office', 'd1p1.img'
    ],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes
);
$pid = (int)fgets($pipes[1]);
$t->check('2 the child waits for the answer of its parent', $pid > 0 && $alive($pid));
proc_terminate($parent, 9);
for ($i = 0; $i < 100 && $alive($pid); $i++) {
    usleep(100000);
}
$t->check('2 the parent is gone: the child ends and publishes nothing', !$alive($pid) && !$rig->has($idx));
if ($alive($pid)) {
    posix_kill($pid, 9);
}
fclose($pipes[1]);
proc_close($parent);

// ------------------------------------------------ 3. somebody has the lock
$worker = $fresh();
$rig->setting(['IMAGEVERIFYREADLIMIT' => 1]);
file_put_contents($pool . '/office/d1p1.img', str_repeat('x', 2097152));
touch($pool . '/office/d1p1.img', time() - 180);
$rig->sql("UPDATE imageManifestFiles SET imfSize = 2097152, imfSha256 = '" . hash('sha256', str_repeat('x', 2097152)) . "'");
$slept = 0;
FileHashCache::$sleeper = static function () use (&$slept, $give): void {
    // The read is under way.
    if (0 === $slept++) {
        $give();
    }
};
$t->check('3 another connection has the lock', $take());
$worker->verify($node, 2);
FileHashCache::$sleeper = null;
$t->check('3 the lock is busy during the hash only: the image is verified', $slept > 0 && ImageIntegrity::VERIFIED === $state());

// Another process has the lock on the folder for 2.5 seconds. It counts how
// often it finds the lock on the image free in that time.
$worker = $fresh();
file_put_contents(
    $bin . '/holder.php',
    '<?php $db = new \PDO(getenv("FOG_TEST_DSN"), false === getenv("FOG_TEST_USER") ? "root" : getenv("FOG_TEST_USER"),'
    . ' (string)getenv("FOG_TEST_PASS"), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);'
    . ' echo $db->query("SELECT GET_LOCK(\'$argv[1]\', 0)")->fetchColumn(), "\n"; usleep(500000); $free = 0;'
    . ' for ($i = 0; $i < 20; $i++) { $free += $db->query("SELECT IS_FREE_LOCK(\'$argv[2]\')")->fetchColumn(); usleep(100000); }'
    . ' echo $free, "\n";'
);
$folderLock = 'fog_landing_' . md5('10.0.0.1|' . strtolower(ltrim($pool, '/') . '/office'));
$holder = proc_open([PHP_BINARY, $bin . '/holder.php', $folderLock, $lock], [1 => ['pipe', 'w']], $pipes);
$held = 1 === (int)fgets($pipes[1]);
$inTransaction = null;
$worker->before(static function (int $call) use (&$inTransaction): void {
    $inTransaction = FogTestHarness::getStatic(PDODB::class, '_link')->inTransaction();
});
$worker->verify($node, 2);
$free = (int)fgets($pipes[1]);
fclose($pipes[1]);
proc_close($holder);
$t->check('3 the files are busy for a moment after the hash: the result is kept', $held && ImageIntegrity::VERIFIED === $state());
$t->check("3 the wait keeps no lock on the image and no transaction: free $free of 20 times", $free > 15 && false === $inTransaction);

$worker = $fresh();
$manager->record(2, 1, ['generation' => 4, 'state' => ImageIntegrity::NOT_VERIFIED]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 1');
$take();
$worker->verify($node, 2, true);
$worker->verify($node, 2, true);
$t->check(
    '3 the lock is busy after the hash: no result, and the request stays',
    ImageIntegrity::NOT_VERIFIED === $state() && 1 === $manager->requestedFlag(2, 1)
);
$t->check('3 two looks log it once', 1 === $logged($busyCheck));
$give();
$worker->verify($node, 2, true);
$t->check(
    '3 the lock is free again: the request is served, and the lock is free after it',
    ImageIntegrity::VERIFIED === $state() && 0 === $manager->requestedFlag(2, 1) && $isFree()
);

$worker = $fresh();
$worker->verify($node, 2);
$take();
$worker->index($node, [2]);
$t->check('3 the lock is busy: the child starts', null !== $worker->child());
$worker->before(static function (int $call) use ($give): void {
    // The '+' to the read is on its way.
    if (1 === $call) {
        $give();
    }
});
$t->check('3 the lock is busy at the read only: the index is published', $worker->finish() > 0 && $rig->has($idx));

$worker = $fresh();
$started($worker);
$take();
$done = $worker->finish();
$t->check(
    '3 the lock is busy at the publication: nothing is published, no file is left, nothing is marked failed',
    $done > 0 && [] === $worker->failed() && [] === glob($pool . '/.chunks/index/office/*')
);
$t->check('3 the log has the reason once, and no failure', 1 === $logged($busyIndex) && 0 === $logged('Chunk index failed'));
$give();
$worker->index($node, [2]);
$t->check('3 a later pass publishes it', $worker->finish() > 0 && $rig->has($idx));

// ----------------------------------------- 4. a change at the worst moment
$worker = $fresh();
$rig->sql('DELETE FROM imageManifestFiles');
$manifests = 'SELECT COUNT(*) FROM imageManifestFiles WHERE imfImageID = 2';
$audits = "SELECT COUNT(*) FROM auditLog WHERE alType = 'image.baseline.created'";
$changed = false;
$worker->before(static function () use ($rig, $manifests, &$changed): void {
    if (!$changed && (int)$rig->one($manifests) > 0) {
        $changed = true;
        $rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1');
    }
});
$worker->verify($node, 2);
$t->check(
    '4 the placement changes after the manifest write: one manifest, one audit row, no result',
    $changed && 1 === (int)$rig->one($manifests) && 1 === (int)$rig->one($audits) && null === $state()
);
$t->check('4 the log says why there is no result', 1 === $logged($changedCheck));
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpNodeID = 1');
$worker->before(null);
$worker->verify($node, 2);
$t->check(
    '4 the next check verifies it, with the same manifest and no second audit row',
    ImageIntegrity::VERIFIED === $state() && 1 === (int)$rig->one($manifests) && 1 === (int)$rig->one($audits)
);

$worker = $fresh();
$started($worker);
$worker->before(static function (int $call) use ($rig): void {
    if (2 === $call) {
        $rig->sql('UPDATE images SET imageDataState = 2 WHERE imageID = 2');
    }
});
$t->check(
    '4 an engine change starts during the read: no index is published, and the lock is free',
    $worker->finish() > 0 && !$rig->has($idx) && 1 === $logged($changedIndex) && $isFree()
);

// An engine change starts after the first look at the image.
$worker = $fresh();
$manager->record(2, 1, ['generation' => 4, 'state' => ImageIntegrity::NOT_VERIFIED]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 1, ivRequestedAt = NOW() - INTERVAL 1 MINUTE');
$worker->before(static function (int $call) use ($rig): void {
    if (1 === $call) {
        $rig->sql('UPDATE images SET imageDataState = 2 WHERE imageID = 2');
    }
});
$worker->verify($node, 2, true);
$first = $manager->requestedFlag(2, 1);
$worker->verify($node, 2, true);
$t->check(
    '4 a request at the start of an engine change: the next look answers it, and logs why',
    1 === $first && 0 === $manager->requestedFlag(2, 1) && ImageIntegrity::NOT_VERIFIED === $state()
    && 1 === $logged('The image has no data: the imaging engine was changed')
);

// The pool is another folder after the first look, with the same files.
$worker = $fresh();
$worker->before(static function (int $call) use ($rig, $pool): void {
    if (2 === $call) {
        rename($pool, $pool . '-old');
        $rig->put('pool-a/office/d1p1.img');
        touch($pool . '/office/d1p1.img', time() - 180);
    }
});
$worker->verify($node, 2);
$t->check('4 another folder is mounted at the pool: no result', null === $state() && 1 === $logged($changedCheck));

$worker = $fresh();
$rig->sql("UPDATE storageNodePaths SET snpFilesystemUUID = 'beef-0001' WHERE snpDefault IS NULL");
$worker->verify($node, 2);
$t->check(
    '4 another filesystem is mounted at the pool: no result, and the log says why',
    null === $state() && 1 === $logged('secret-image: Filesystem UUID does not match storage path')
);

// Looks: at the start, in the slot, with the lock after the hash, before the write.
$worker = $fresh();
$worker->before(static function (int $call) use ($rig): void {
    if (4 === $call) {
        $rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1');
    }
});
$worker->verify($node, 2);
$t->check('4 the pool is disabled right before the write: no result', 4 === $worker->looks && null === $state() && 1 === $logged($changedCheck));

$worker = $fresh();
$started($worker);
$worker->before(static function (int $call) use ($pool): void {
    // The file was read, and the child waits for the answer to '!'.
    if (2 === $call) {
        file_put_contents($pool . '/office/d1p1.img', 'xy');
    }
});
$t->check(
    '4 the file changes before the answer: no index is published',
    $worker->finish() > 0 && 2 === $worker->looks && [] === glob($pool . '/.chunks/index/office/*')
);

// The database goes away before the lock for the publication.
$worker = $fresh();
$started($worker);
$worker->waits = 0;
$worker->ready = static function (int $wait) use ($rig): void {
    if (2 === $wait) {
        $link = FogTestHarness::getStatic(PDODB::class, '_link');
        $rig->sql('KILL ' . (int)$link->query('SELECT CONNECTION_ID()')->fetchColumn());
        usleep(200000);
    }
};
for ($i = 0; $i < 100 && $worker->waits < 2; $i++) {
    usleep(50000);
    $worker->look();
}
$worker->ready = null;
$t->check(
    '4 the database cannot lock: that is not busy, and the child waits',
    2 === $worker->waits && null !== $worker->child() && 0 === $logged($busyIndex) && !$rig->has($idx)
);
$worker->idle();
$t->check('4 the database is back: the index is published', $worker->finish() > 0 && $rig->has($idx));
$worker->waitDbReady();

// ------------------------------------------------------ 5. a killed child
$worker = $fresh();
$worker->verify($node, 2);
// Asks to publish, and hangs with the answer.
file_put_contents(
    $bin . '/hang.php',
    '<?php $g = fopen("php://fd/3", "r+"); fwrite($g, "!"); fread($g, 1); sleep(60);'
);
file_put_contents($bin . '/hang', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " '$bin/hang.php'\n");
chmod($bin . '/hang', 0755);
GuardWorker::$setpriv = $bin . '/hang';
$worker->index($node, [2]);
usleep(500000);
$worker->look();
$t->check('5 the lock is held while the child publishes', null !== $worker->child() && !$isFree());
$child = $worker->child();
if (null !== $child) {
    proc_terminate($child['proc'], 9);
}
$t->check('5 the child is killed: the lock is free', $worker->finish() > 0 && $isFree());

// --------------------------------- 6. a storage node and the main server
// A node reads the views of <database>_node. The name of a main database can
// end the same way.
$likeNode = $rig->database . 'x_node';
$databases = [$rig->database . '_node', $likeNode, $likeNode . '_node'];
register_shutdown_function(static function () use ($rig, $databases): void {
    foreach ($databases as $database) {
        $rig->db->exec("DROP DATABASE IF EXISTS `$database`");
    }
});
$rig->db->exec("CREATE DATABASE `$likeNode`");
$rig->db->exec("CREATE TABLE `$likeNode`.`images` LIKE `{$rig->database}`.`images`");
NodeReadSchema::rebuild($rig->db, $rig->database);
NodeReadSchema::rebuild($rig->db, $likeNode);
$link = FogTestHarness::getStatic(PDODB::class, '_link');
foreach ([
    [$rig->database, $rig->database, 'the main server'],
    [$databases[0], $rig->database, 'a storage node'],
    [$likeNode, $likeNode, 'a main server with a name like a node database'],
    [$databases[2], $likeNode, 'its storage node']
] as list($database, $name, $text)) {
    $link->exec("USE `$database`");
    $free = FogTestHarness::callStatic(StorageNode::class, 'lockImageFiles', [9, '10.0.0.1', '/pool/office', 0]);
    $isHeld = null !== $free;
    foreach ([$name . '|image|9', '10.0.0.1|pool/office'] as $key) {
        $isHeld = $isHeld && 0 === (int)$rig->one("SELECT IS_FREE_LOCK('fog_landing_" . md5($key) . "')");
    }
    $t->check("6 $text takes the locks with the name of the main database", $isHeld);
    if (null !== $free) {
        $free();
    }
}
$link->exec("USE `{$rig->database}`");

$t->finish();
