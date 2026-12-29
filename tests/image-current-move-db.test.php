<?php
/** Current move through the real request, durable worker and pool-bound queue. */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP current image move: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;
use FOG\Util\ImageMoveJob;
use FOG\Util\StoragePaths;
use FOG\Util\StorePlaces;
use FOG\Util\StoreUser;

$r = new IejRig('currentmove');
$t = new FogChecks();

/** Native SSH calls against folders, with interruptions after durable writes. */
class CurrentMoveTestSsh extends IejSsh
{
    public static $failure = '';
    public static $free = 10485760;
    public static $mount = true;

    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        return self::$mount && $root === $alias && 'test-volume' === $uuid;
    }

    public function currentMoveFilesystem(string $root): array
    {
        return ['identity' => '1:' . fileinode($root), 'free' => self::$free];
    }

    public function assertCurrentMoveMounts(string $root, string $folder): void
    {
    }

    public function checkAnswers(string $folder): void
    {
    }

    public function syncCurrentMove(string $root): void
    {
        if ('sync' === self::$failure) {
            throw new \RuntimeException('simulated interruption during sync');
        }
    }

    public function publishCurrentMove(string $from, string $to): void
    {
        if (!rename($from, $to)) {
            throw new \RuntimeException('fixture rename failed');
        }
        if ('publish' === self::$failure) {
            throw new \RuntimeException('simulated interruption after publication');
        }
    }
}

$r->seed();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new CurrentMoveTestSsh());
$from = $r->root . '/n1';
$to = $r->root . '/n1-extra';
mkdir($to);
mkdir($to . '/dev');
touch($to . '/.mntcheck');
mkdir($from . '/win11');
mkdir($from . '/win11/metadata');
file_put_contents($from . '/win11/d1p1.img', 'Current bytes');
file_put_contents($from . '/win11/metadata/layout', 'Partition layout');
$bindings = $r->db->prepare('INSERT INTO storageNodePaths
    (snpID, snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpDefault) VALUES (?, ?, ?, ?, ?, ?)');
$bindings->execute([51, 1, $from, $from, 'test-volume', 1]);
$bindings->execute([52, 1, $to, $to, 'test-volume', null]);
$bindings->execute([53, 2, $r->root . '/n2', $r->root . '/n2', 'test-volume', 1]);
$r->sql('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 2, 53)');
$r->sql("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaPathID, iaState, iaProtected)
    VALUES (1, 3, 1, 51, 'archived', 1)");
$r->sql("INSERT INTO imageVerifications (ivImageID, ivNodeID, ivGeneration, ivState) VALUES (1, 1, 4, 'verified')");
$countQueue = static function () use ($r): int {
    return (int)$r->db->query('SELECT COUNT(*) FROM fileDeleteQueue')->fetchColumn();
};
$state = static function () use ($r): string {
    return (string)$r->db->query('SELECT imjState FROM imageMoveJobs')->fetchColumn();
};
$stateOf = static function (int $nodeID): array {
    try {
        return StoragePaths::placement(new Image(1), new StorageNode($nodeID));
    } catch (\RuntimeException $error) {
        return ['error' => $error->getMessage()];
    }
};

NodeWrites::useForTest(null, true);
try {
    ImageMoveJob::request(1, 1, 52);
    $t->check('a storage node cannot make a database job', false);
} catch (\RuntimeException $error) {
    $t->check('a storage node cannot make a database job', strpos($error->getMessage(), 'main server') !== false);
} finally {
    NodeWrites::useForTest(null, false);
}
$r->may('image.view');
try {
    ImageMoveJob::request(1, 1, 52);
    $t->check('image view permission cannot start a move', false);
} catch (\Exception $error) {
    $t->check('image view permission cannot start a move', $state() === '');
}
$r->may('*');
ImageMoveJob::request(1, 1, 52);
$t->check('request pins the implicit source and fences only that node', $state() === 'queued'
    && 51 === StoragePaths::assignedPool(1, 1) && isset($stateOf(1)['error']) && !isset($stateOf(2)['error']));
try {
    StoragePaths::changePool(1, 52, ['enabled' => false]);
    $t->check('an active move protects its destination from disabling', false);
} catch (\RuntimeException $error) {
    $t->check('an active move protects its destination from disabling', $error->getCode() === 409);
}
try {
    Image::assertNoneChanging([1]);
    $t->check('an active move blocks image deletion', false);
} catch (\RuntimeException $error) {
    $t->check('an active move blocks image deletion', $error->getCode() === 409);
}
ImageMoveJob::runAll();
$t->check('worker waits for an earlier transfer to settle', $state() === 'queued' && !is_dir($to . '/win11'));
$r->sql('UPDATE imageMoveJobs SET imjCreated = NOW() - INTERVAL 180 SECOND');
CurrentMoveTestSsh::$mount = false;
ImageMoveJob::runAll();
$t->check('an unverified volume leaves the original placement and no cleanup', $state() === 'queued' && $countQueue() === 0);
CurrentMoveTestSsh::$mount = true;
CurrentMoveTestSsh::$free = 0;
ImageMoveJob::runAll();
$t->check('a full target does not publish', $state() === 'queued' && !is_dir($to . '/win11'));
CurrentMoveTestSsh::$free = 10485760;
CurrentMoveTestSsh::$failure = 'sync';
ImageMoveJob::runAll();
$t->check('interruption after copy leaves the source authoritative', $state() === 'queued'
    && 51 === StoragePaths::assignedPool(1, 1) && !is_dir($to . '/win11') && $countQueue() === 0);
CurrentMoveTestSsh::$failure = '';
$r->sql('UPDATE imageMoveJobs SET imjBusy = NOW()');
ImageMoveJob::runAll();
$t->check('a recently interrupted busy step is not picked up at once', $state() === 'queued');
$r->sql('UPDATE imageMoveJobs SET imjBusy = NOW() - INTERVAL 180 SECOND');
ImageMoveJob::runAll();
$t->check('retry finishes staging without switching the resolver', $state() === 'staged' && 51 === StoragePaths::assignedPool(1, 1));
CurrentMoveTestSsh::$failure = 'publish';
ImageMoveJob::runAll();
$t->check('interruption after publication leaves the source authoritative', $state() === 'staged'
    && is_file($to . '/win11/d1p1.img') && 51 === StoragePaths::assignedPool(1, 1) && $countQueue() === 0);
CurrentMoveTestSsh::$failure = '';
$r->sql("CREATE TRIGGER reject_move_switch BEFORE UPDATE ON imageMoveJobs FOR EACH ROW
    BEGIN IF NEW.imjState = 'switched' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'switch fixture'; END IF; END");
ImageMoveJob::runAll();
$t->check('failure recording the switch rolls back placement and verification', $state() === 'staged'
    && 51 === StoragePaths::assignedPool(1, 1) && $countQueue() === 0
    && 'verified' === $r->db->query('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1')->fetchColumn());
$r->sql('DROP TRIGGER reject_move_switch');
ImageMoveJob::runAll();
$t->check('retry verifies the publication and switches only the chosen binding', $state() === 'switched'
    && 52 === StoragePaths::assignedPool(1, 1) && 53 === StoragePaths::assignedPool(1, 2)
    && isset($stateOf(1)['error']) && $countQueue() === 0);
file_put_contents($to . '/win11/d1p1.img', 'Different bytes');
ImageMoveJob::runAll();
$t->check('a corrupt published image keeps the fence and the source', $state() === 'switched'
    && isset($stateOf(1)['error']) && is_file($from . '/win11/d1p1.img') && $countQueue() === 0);
file_put_contents($to . '/win11/d1p1.img', 'Current bytes');
$r->sql("CREATE TRIGGER reject_move_cleanup BEFORE INSERT ON fileDeleteTargets FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'cleanup fixture'");
ImageMoveJob::runAll();
$t->check('failure recording the cleanup rolls back the queue and keeps the fence', $state() === 'switched'
    && isset($stateOf(1)['error']) && $countQueue() === 0);
$r->sql('DROP TRIGGER reject_move_cleanup');
ImageMoveJob::runAll();
$t->check('only the next verified pass reopens the moved copy and queues the source', $state() === 'complete'
    && ($stateOf(1)['ftppath'] ?? '') === $to && $countQueue() === 1 && is_file($from . '/win11/d1p1.img'));
$target = $r->db->query('SELECT fdtNodeID, fdtPoolID, fdtRoot FROM fileDeleteTargets')->fetch(\PDO::FETCH_NUM);
$t->check('the native queue target records the old pool and no other node', [1, 51, $from] === $target);
$t->check('archive and verify states are independent of Current placement',
    51 === (int)$r->db->query('SELECT iaPathID FROM imageArchive')->fetchColumn()
    && 'pending' === $r->db->query('SELECT ivState FROM imageVerifications WHERE ivImageID = 1 AND ivNodeID = 1')->fetchColumn());
$t->check('committed requests and completions have one audit row each', [
    'image.move.requested', 'image.move.completed'
] === $r->db->query("SELECT alType FROM auditLog WHERE alType LIKE 'image.move.%' ORDER BY alID")->fetchAll(\PDO::FETCH_COLUMN));
ImageMoveJob::runAll();
$t->check('repeated passes never enqueue a second source deletion', $countQueue() === 1);

$queuedTarget = $r->db->query('SELECT * FROM fileDeleteTargets')->fetch(\PDO::FETCH_ASSOC);
$cleanup = static function () use ($r, $queuedTarget): array {
    $node = (object)['id' => 1, 'name' => 'node1', 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.1',
        'ftppath' => $r->root . '/n1', 'sshport' => 22, 'storagegroupID' => 1];
    $needs = [];
    StoreUser::clear();
    return FileDeleter::deleteOnNode('Image', 'win11', 1, $node, $needs, 0, $queuedTarget,
        ImageMoveJob::cleanupPlacement((int)$queuedTarget['fdtQueueID']));
};
$r->sql("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.1' WHERE ngmID = 2");
$r->db->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFtpPath = ? WHERE snpID = 53')->execute([$from, $from]);
$result = $cleanup();
$t->check('the real queue handler retains the source used by a second record', $result['retry'] && !$result['touched']
    && is_file($from . '/win11/d1p1.img'));
$r->sql("UPDATE nfsGroupMembers SET ngmHostname = '10.0.0.2' WHERE ngmID = 2");
$r->db->prepare('UPDATE storageNodePaths SET snpPath = ?, snpFtpPath = ? WHERE snpID = 53')
    ->execute([$r->root . '/n2', $r->root . '/n2']);
foreach ([1 => [$from, $to], 2 => [$r->root . '/n2'], 3 => [$r->root . '/n3'],
    4 => [$r->root . '/n4'], 5 => [$r->root . '/n5']] as $nodeID => $roots) {
    foreach ($roots as $index => $root) {
        $store = str_repeat(dechex($nodeID + 8 + $index * 5), 32);
        file_put_contents($root . '/.fog-store-id', $store . "\n");
        StorePlaces::store($nodeID, $root, $store);
    }
}
file_put_contents($from . '/win11/new.txt', 'Not part of this move');
$result = $cleanup();
$t->check('the queue does not remove a changed source tree: ' . $result['text'], $result['retry'] && !$result['touched']
    && is_file($from . '/win11/new.txt'));
unlink($from . '/win11/new.txt');
// A restart after a file was already removed by the cleanup must still work.
unlink($from . '/win11/d1p1.img');
$result = $cleanup();
$t->check('the native cleanup removes only the verified original remnants: ' . $result['text'], !$result['retry']
    && !is_dir($from . '/win11') && file_get_contents($to . '/win11/d1p1.img') === 'Current bytes');
$t->finish();
