<?php
/**
 * Pool-aware verification and indexing through the image verification service.
 *
 * Uses a per-run database and paths under the test's temporary directory.
 * FOG_TEST_DSN enables the DB checks. A stub of findmnt gives the filesystem
 * UUID of the managed cases. The locks, the index child and its questions are
 * in tests/image-index-guard-db.test.php.
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image verify placement DB: FOG_TEST_DSN not set\n";
    exit(0);
}
require_once __DIR__ . '/lib/image-engine-job-rig.php';
require_once __DIR__ . '/lib/findmnt-stub.php';

use FOG\Managers\ImageVerificationManager;
use FOG\Service\ImageVerify;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Service\VerifySlots;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoragePaths;

$rig = new IejRig('verifyplacement');

class PlacementVerifier extends ImageVerify
{
    /** @var array List of child launches. */
    public $launches = [];
    /** @var array The pool UUID of each launch. */
    public $uuids = [];

    public function __construct()
    {
    }

    /** @param object $node Node under verification. */
    public function verify($node, int $image, bool $tick): void
    {
        $this->_verifyImage($node, $image, $tick);
    }

    protected function startChunkIndex($ftppath, array $args, array $log, $nodeID = 0, $imageID = 0, $job = null, $stdin = null, ?string $poolUuid = null)
    {
        $this->launches[] = [$ftppath, (int)$imageID, $args];
        $this->uuids[] = $poolUuid;
        return false;
    }
}

$t = new FogChecks();
$worker = new PlacementVerifier();
$index = new \ReflectionMethod(ImageVerify::class, '_chunkIndexNode');
$index->setAccessible(true);
$node = static function (int $id) use ($rig): object {
    return (object)[
        'id' => $id,
        'ip' => '10.0.0.' . $id,
        'name' => 'node' . $id,
        'isMaster' => 1,
        'storagegroupID' => 1 === $id ? 1 : 2,
        'ftppath' => $rig->root . '/n' . $id
    ];
};
$master = $node(1);
$replica = $node(3);
$rig->seed();
$rig->setting(['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1]);
$rig->put('n1/win11/d1p1.img', 'n1/office/d1p1.img');
$rig->may('*');
$job = $rig->request();
$t->check('S2-R11 queues the real engine job', is_array($job));

$hash = hash('sha256', 'x');
$rig->sql("UPDATE imageManifestFiles SET imfSize = 1, imfSha256 = '$hash'");
foreach (['n1/win11/d1p1.img', 'n1/office/d1p1.img'] as $name) {
    touch($rig->root . '/' . $name, time() - 180);
}
$manager = new ImageVerificationManager();
$manager->record(1, 1, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 1 WHERE ivImageID = 1 AND ivNodeID = 1');
$worker->verify($master, 1, true);
$worker->verify($master, 2, false);
$t->check('S2-R11 acknowledges the request without checking the changing image',
    0 === $manager->requestedFlag(1, 1)
    && ImageIntegrity::VERIFIED === ($manager->currentRow(1, 1)['state'] ?? null)
    && ImageIntegrity::VERIFIED === ($manager->currentRow(2, 1)['state'] ?? null)
    && 1 === (int)$rig->one('SELECT COUNT(*) FROM fileHashes'));
$index->invoke($worker, $master, [1, 2]);
$t->check('S2-R11 indexes the other image while the job owns the first',
    [[$master->ftppath, 2, ['index-checked', 'office', 'd1p1.img']]] === $worker->launches);
// The record of that folder can have an old UUID, which must refuse nothing.
$rig->sql('INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID)'
    . " SELECT ngmID, ngmRootPath, ngmFTPPath, 1, 1, 'ffff-0000' FROM nfsGroupMembers WHERE ngmID = 1");
$index->invoke($worker, $master, [1, 2]);
$t->check("the index child of the node's own folder gets no pool UUID, also when its pool record has one",
    2 === count($worker->launches) && $worker->launches[0] === $worker->launches[1] && [null, null] === $worker->uuids);

// A node with no FTP path gets a result that says so, not silence. The image
// path is there below the current directory, which is / for the service.
$rig->seed();
$rig->sql('DELETE FROM imageVerifications');
$rig->node(1, "ngmFTPPath = ''");
$rig->put('n1/office/d1p1.img');
touch($rig->root . '/n1/office/d1p1.img', time() - 180);
$rig->sql("UPDATE images SET imagePath = '" . ltrim($rig->root, '/') . "/n1/office' WHERE imageID = 2");
chdir('/');
$manager->record(2, 1, ['generation' => 4, 'state' => ImageIntegrity::NOT_VERIFIED]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 1, ivRequestedAt = NOW() - INTERVAL 1 MINUTE');
$worker->verify($master, 2, true);
$t->check('an unmanaged node with an empty FTP path records Unavailable and answers the request',
    ImageIntegrity::UNAVAILABLE === ($manager->currentRow(2, 1)['state'] ?? null)
    && 0 === $manager->requestedFlag(2, 1)
    && 'The image folder cannot be read on this node.' === $rig->one('SELECT ivMessage FROM imageVerifications WHERE ivImageID = 2'));

$bin = (string)tempnam(sys_get_temp_dir(), 'fmnt');
unlink($bin);
mkdir($bin);
register_shutdown_function('widRemove', $bin);
$uuid = findmntStub($bin);
$rig->seed();
$rig->setting(['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1]);
$worker->launches = [];
$rig->put('pool-a/win11/d1p1.img', 'pool-b/win11/d1p1.img', 'n1/win11/d1p1.img', 'n3/win11/d1p1.img');
foreach (['pool-a', 'pool-b', 'n1', 'n3'] as $dir) {
    $file = $rig->root . '/' . $dir . '/win11/d1p1.img';
    if ('n' === $dir[0]) {
        file_put_contents($file, 'decoy');
    }
    touch($file, time() - 180);
}
$rig->sql("UPDATE imageManifestFiles SET imfSize = 1, imfSha256 = '$hash'");
foreach ([1 => 'pool-a', 3 => 'pool-b'] as $id => $dir) {
    $path = $rig->root . '/' . $dir;
    $pool = StoragePaths::addPool($id, $path, $uuid);
    $rig->sql("UPDATE storageNodePaths SET snpFtpPath = '/alias-$id' WHERE snpID = $pool");
    $rig->sql("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, $id, $pool)");
}
$manager->record(1, 3, ['generation' => 4, 'state' => ImageIntegrity::NOT_VERIFIED]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 3 WHERE ivImageID = 1 AND ivNodeID = 3');
$worker->verify($master, 1, false);
$worker->verify($replica, 1, true);
$t->check('S2-R01 full and scheduled passes use independent node-local pools',
    ImageIntegrity::VERIFIED === ($manager->currentRow(1, 1)['state'] ?? null)
    && ImageIntegrity::VERIFIED === ($manager->currentRow(1, 3)['state'] ?? null));
$index->invoke($worker, $master, [1]);
$index->invoke($worker, $replica, [1]);
$t->check('S2-R06 the same image path targets two distinct roots',
    [
        [$rig->root . '/pool-a', 1, ['index-checked', 'win11', 'd1p1.img']],
        [$rig->root . '/pool-b', 1, ['index-checked', 'win11', 'd1p1.img']]
    ] === $worker->launches);
$t->check('the index child of a pool gets the UUID of the pool (#3999)', [$uuid, $uuid] === array_slice($worker->uuids, -2));

$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 3');
$rig->sql('UPDATE imageVerifications SET ivRequested = 1 WHERE ivImageID = 1 AND ivNodeID = 3');
$worker->launches = [];
$worker->verify($replica, 1, true);
$index->invoke($worker, $replica, [1]);
$t->check('S2-R03 disabled explicit pool is deferred for both paths',
    1 === $manager->requestedFlag(1, 3) && [] === $worker->launches);
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpNodeID = 3');
$worker->verify($replica, 1, true);
$index->invoke($worker, $replica, [1]);
$t->check('S2-R03 the original work resumes when the explicit pool returns',
    0 === $manager->requestedFlag(1, 3)
    && [[$rig->root . '/pool-b', 1, ['index-checked', 'win11', 'd1p1.img']]] === $worker->launches);
// Change placement in the real verification caller's slot-wait window.
$rig->setting(['IMAGEVERIFYMAXJOBS' => 1]);
$rig->sql('UPDATE imageVerifications SET ivRequested = 1 WHERE ivImageID = 1 AND ivNodeID = 3');
$waited = false;
VerifySlots::$lockFn = static function () use (&$waited) {
    return $waited;
};
ImageVerify::$slotSleeper = static function () use ($rig, &$waited) {
    $waited = true;
    $rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 3');
};
try {
    $worker->verify($replica, 1, true);
} finally {
    ImageVerify::$slotSleeper = null;
    VerifySlots::$lockFn = null;
}
$t->check('S2-R04 slot wait rechecks the placement and preserves a newer request',
    $waited && 1 === $manager->requestedFlag(1, 3));

// Image 2 (office) has a pool of its own on node 1, and an old Verified row.
$pooled = static function (string $file = 'd1p1.img') use ($rig, $manager, $uuid, $hash): PlacementVerifier {
    $rig->seed();
    $rig->sql('DELETE FROM imageVerifications');
    $rig->setting(['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1, 'IMAGEVERIFYMAXJOBS' => 0]);
    $path = 'office' === $file ? 'pool-a/office' : 'pool-a/office/' . $file;
    $rig->put($path);
    touch($rig->root . '/' . $path, time() - 180);
    $rig->sql("UPDATE imageManifestFiles SET imfSize = 1, imfSha256 = '$hash', imfPath = '$file' WHERE imfImageID = 2");
    $pool = StoragePaths::addPool(1, $rig->root . '/pool-a', $uuid);
    $rig->sql("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (2, 1, $pool)");
    $manager->record(2, 1, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED]);
    return new PlacementVerifier();
};
$logged = static function (string $text) use ($rig): int {
    return substr_count((string)file_get_contents($rig->log), $text);
};
$sweeps = static function (PlacementVerifier $worker): array {
    $due = new \ReflectionProperty(ImageVerify::class, '_chunkSweepDue');
    if (PHP_VERSION_ID < 80100) {
        $due->setAccessible(true);
    }
    // Pool 0 is the legacy root. Each pool of the node has a sweep of its own.
    return array_keys(array_filter($due->getValue($worker), static function (array $stores): bool {
        return isset($stores[0]);
    }));
};

$worker = $pooled();
$index->invoke($worker, $master, [2]);
$t->check('an old Verified row alone starts no index of a pool', [] === $worker->launches);

/**
 * The main server, as a storage node sees it.
 */
class PlacementMain extends NodeReportClient
{
    /** @var bool */
    public $accepts = true;

    public function __construct()
    {
        parent::__construct([]);
    }

    public function send(array $ops, array $ok = []): ?array
    {
        return array_fill(0, count($ops), ['ok' => $this->accepts, 'changed' => false]);
    }
}
$main = new PlacementMain();
foreach ([
    'a Verified result that the main server refuses starts no index' => [false, $hash, 'verified', 0],
    'a Failed result over an old Verified row starts no index' => [true, hash('sha256', 'y'), 'failed', 0],
    'a Verified result that the main server accepts starts the index' => [true, $hash, 'verified', 1]
] as $text => list($accepts, $sha, $result, $launches)) {
    $worker = $pooled();
    $rig->sql("UPDATE imageManifestFiles SET imfSha256 = '$sha'");
    $main->accepts = $accepts;
    NodeWrites::useForTest($main, true);
    $worker->verify($master, 2, false);
    NodeWrites::useForTest();
    $index->invoke($worker, $master, [2]);
    $t->check($text, 1 === $logged(" | secret-image: $result ") && $launches === count($worker->launches)
        && ImageIntegrity::VERIFIED === ($manager->currentRow(2, 1)['state'] ?? null));
}

// The sweep reads the legacy root only.
$worker = $pooled();
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1 AND snpDefault IS NULL');
$index->invoke($worker, $master, [2]);
$t->check('a disabled pool of one image does not stop the sweep of the legacy root', [1] === $sweeps($worker) && [] === $worker->launches);
$worker = $pooled();
$rig->sql('DELETE FROM imageOnNode');
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1 AND snpDefault = 1');
$index->invoke($worker, $master, [2]);
$t->check('an image without its own pool and with no placement stops the sweep', [] === $sweeps($worker) && [] === $worker->launches);

// A record for the node's own folder is no additional pool (#3995).
$toOwn = 'UPDATE imageOnNode SET ionPathID = (SELECT snpID FROM storageNodePaths WHERE snpNodeID = 1 AND snpDefault = 1)';
$worker = $pooled();
$rig->sql($toOwn);
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1 AND snpDefault = 1');
$index->invoke($worker, $master, [2]);
$t->check('an image with a record for the own folder, which is off, stops the sweep too', [] === $sweeps($worker) && [] === $worker->launches);
$worker = $pooled();
$rig->sql($toOwn);
$rig->put('n1/office/d1p1.img');
touch($rig->root . '/n1/office/d1p1.img', time() - 180);
$index->invoke($worker, $master, [2]);
$t->check('an old Verified row starts the index of an image with a record for the own folder',
    [[$master->ftppath, 2, ['index-checked', 'office', 'd1p1.img']]] === $worker->launches && [null] === $worker->uuids);

// An unusable pool: one line for the reason, one try for each look.
$serve = new \ReflectionMethod(ImageVerify::class, 'serveNodeRequests');
$serve->setAccessible(true);
$disabled = 'secret-image: Assigned storage path ' . $rig->root . '/pool-a is unavailable on this node';
$worker = $pooled();
$rig->sql('UPDATE imageVerifications SET ivRequested = 1, ivRequestedAt = NOW() - INTERVAL 1 MINUTE');
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1 AND snpDefault IS NULL');
$serve->invoke($worker, $manager, $master, 3600);
$t->check('a look tries an image with an unusable pool once, and the request stays',
    1 === $logged('Trying image verification for') && 1 === $manager->requestedFlag(2, 1));
$serve->invoke($worker, $manager, $master, 3600);
$t->check('two looks log the reason once, with the image name', 2 === $logged('Trying image verification for') && 1 === $logged($disabled));
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpNodeID = 1');
$serve->invoke($worker, $manager, $master, 3600);
$t->check('the pool is back: the request is served', 0 === $manager->requestedFlag(2, 1));
$rig->sql('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpNodeID = 1 AND snpDefault IS NULL');
$worker->verify($master, 2, false);
$t->check('the pool is gone again: the log says so again', 2 === $logged($disabled));

// An image that is one file, not a folder.
$worker = $pooled('office');
$rig->sql('DELETE FROM imageVerifications');
$worker->verify($master, 2, false);
$t->check('an image that is a single file is verified, and its hash has the path of the file',
    ImageIntegrity::VERIFIED === ($manager->currentRow(2, 1)['state'] ?? null)
    && $rig->root . '/pool-a/office' === $rig->one('SELECT fhPath FROM fileHashes'));
$t->finish();
