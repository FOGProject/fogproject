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
use FOG\Service\VerifySlots;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoragePaths;

$rig = new IejRig('verifyplacement');

class PlacementVerifier extends ImageVerify
{
    /** @var array List of child launches. */
    public $launches = [];

    public function __construct()
    {
    }

    /** @param object $node Node under verification. */
    public function verify($node, int $image, bool $tick): void
    {
        $this->_verifyImage($node, $image, $tick);
    }

    protected function startChunkIndex($ftppath, array $args, array $log, $nodeID = 0, $imageID = 0, $job = null, $stdin = null)
    {
        $this->launches[] = [$ftppath, (int)$imageID, $args];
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

// A node with no FTP path gets a result that says so, not silence.
$rig->seed();
$rig->sql('DELETE FROM imageVerifications');
$rig->node(1, "ngmFTPPath = ''");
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
$t->finish();
