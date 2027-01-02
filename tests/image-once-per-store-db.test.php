<?php
/**
 * The files of an image store are read once, not once for each node (#4248,
 * step 4 of ADR 0076).
 *
 * THE RISK. A node that takes the result of its master without a proof, or with
 * a proof of an older version of the image or of another folder, shows Verified
 * for files that nobody read. And a node that waits for a master that is off
 * never checks at all.
 *
 * The real ImageVerify::_verifyImage(), _chunkIndexNode() and the real image
 * size service run. Only the live file, the index child and SFTP are stand-ins.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-once-per-store-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image once per store DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Managers\ImageVerificationManager;
use FOG\Service\ImageSize;
use FOG\Service\ImageVerify;
use FOG\Util\ImageIntegrity;
use FOG\Util\StorePlaces;

$rig = new IejRig('onceperstore');

class OnceVerifier extends ImageVerify
{
    /** @var bool what the live file says */
    public $isSame = true;
    /** @var int how often the master was asked */
    private $_asked = 0;
    /** @var callable|null runs after the answer of the master */
    public $after = null;
    /** @var int[] the images with an index child */
    public $indexed = [];

    public function __construct()
    {
    }

    /**
     * How often the master was asked.
     *
     * @phpstan-impure
     */
    public function asked(): int
    {
        return $this->_asked;
    }

    public function setSlowAnswer(int $seconds): void
    {
        $this->slowAnswer = $seconds;
    }

    public function look($requests, $node): void
    {
        $this->serveNodeRequests($requests, $node, 3600);
    }

    public function verify($node, int $image, bool $tick = false): void
    {
        $this->_verifyImage($node, $image, $tick);
    }

    protected function isFolderOfMaster($StorageNode, int $imageID, string $folder): bool
    {
        $this->_asked++;
        if (null !== $this->after) {
            ($this->after)();
        }
        return $this->isSame;
    }

    protected function startChunkIndex($ftppath, array $args, array $log, $nodeID = 0, $imageID = 0, $job = null, $stdin = null, ?string $poolUuid = null)
    {
        $this->indexed[] = (int)$imageID;
        return false;
    }
}

class OnceSize extends ImageSize
{
    public function __construct()
    {
    }
}

const READ = '2026-12-20 01:02:03';
$t = new FogChecks();
$rows = new ImageVerificationManager();
$hash = hash('sha256', 'x');
$store = str_repeat('a', 32);
// Image 2 is in group 1. Node 1 is its master, node 2 the other node.
$node = (object)[
    'id' => 2, 'ip' => '10.0.0.2', 'name' => 'node2', 'isMaster' => 0, 'storagegroupID' => 1, 'ftppath' => $rig->root . '/n2'
];
$attach = static function (bool $isAttached = true) use ($rig, $store): void {
    $rig->sql('DELETE FROM imageStorePlaces', 'DELETE FROM imageStores');
    foreach ([1, 2] as $id) {
        StorePlaces::store($id, "{$rig->root}/n$id", $store);
    }
    if ($isAttached) {
        $rig->sql(
            "INSERT INTO imageStores (istID, istName, istStoreID, istCreatedTime) VALUES (1, '', '$store', NOW())",
            'UPDATE imageStorePlaces SET ispAttachedStoreID = 1'
        );
    }
};
/** The master is Verified, the node has no row, and its files are right. */
$reset = static function () use ($rig, $rows, $attach, $hash): OnceVerifier {
    $rig->seed();
    $rig->sql('DELETE FROM imageVerifications', "UPDATE imageManifestFiles SET imfSize = 1, imfSha256 = '$hash'");
    $rig->setting(['IMAGEVERIFYGLOBALENABLED' => 1, 'IMAGECHUNKINDEX' => 1]);
    foreach (['n1', 'n2'] as $folder) {
        $rig->put("$folder/office/d1p1.img");
        touch("{$rig->root}/$folder/office/d1p1.img", time() - 180);
    }
    $attach();
    $rows->record(2, 1, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED, 'readAt' => READ, 'requested' => 0, 'lastAttempt' => $rows->dbNow()]);
    return new OnceVerifier();
};
$row = static function () use ($rows): array {
    $found = $rows->currentRow(2, 2);
    return null === $found ? [] : [$found['state'], $found['generation'], $found['readAt'], $found['requested']];
};
/** How many files the node read. */
$reads = static function () use ($rig): int {
    return (int)$rig->one('SELECT COUNT(*) FROM fileHashes');
};
$taken = [ImageIntegrity::VERIFIED, 4, READ, 0];
/** The node read the files itself and found them right. */
$isOwn = static function () use ($row, $reads): bool {
    return 1 === $reads() && ImageIntegrity::VERIFIED === ($row()[0] ?? '') && READ !== $row()[2];
};

// ---- the check -----------------------------------------------------------------------------------------------
$worker = $reset();
$worker->verify($node, 2);
$t->check('one store, proven: the node has the result of the master and reads nothing: ' . json_encode($row()), $taken === $row() && 0 === $reads());
$index = new \ReflectionMethod(ImageVerify::class, '_chunkIndexNode');
$index->setAccessible(true);
$sweeps = new \ReflectionProperty(ImageVerify::class, '_chunkSweepDue');
$sweeps->setAccessible(true);
$index->invoke($worker, $node, [2]);
$t->check('the master builds the chunk index and sweeps it, not the node', [] === $worker->indexed && [] === $sweeps->getValue($worker));

$worker = $reset();
$worker->isSame = false;
$worker->verify($node, 2);
$t->check('no proof, such as a master that is off: the node reads the files: ' . json_encode($row()), 1 === $worker->asked() && $isOwn());
$index->invoke($worker, $node, [2]);
$t->check('no proof: the node builds the chunk index', [2] === $worker->indexed);

$worker = $reset();
$attach(false);
$worker->verify($node, 2);
$t->check('two folders that are not attached: as in 1.9, with no question', 0 === $worker->asked() && $isOwn());

$worker = $reset();
$rig->node(2, "ngmIsMasterNode = '1'");
$rig->node(1, "ngmIsMasterNode = '0'");
$worker->verify((object)(['isMaster' => 1] + (array)$node), 2);
$t->check('the master reads the files itself', 0 === $worker->asked() && 1 === $reads());

foreach ([
    'the image gets a new version' => 'UPDATE images SET imageGeneration = 5 WHERE imageID = 2',
    'the image gets another folder' => "UPDATE images SET imagePath = 'other' WHERE imageID = 2",
    'the master finds a fault' => "UPDATE imageVerifications SET ivState = 'failed' WHERE ivNodeID = 1"
] as $label => $sql) {
    $worker = $reset();
    $worker->after = static function () use ($rig, $sql): void {
        $rig->sql($sql);
    };
    $worker->verify($node, 2);
    $t->check("$label after the proof: nothing is taken: " . json_encode($row()), READ !== ($row()[2] ?? null));
}

$worker = $reset();
$rows->record(2, 2, [
    'generation' => 4, 'state' => ImageIntegrity::FAILED, 'failures' => '{"count":1,"items":[{"path":"d1p1.img","reason":"wrong hash"}]}'
]);
$worker->verify($node, 2);
$t->check('a fault on the node: it reads the files again', $isOwn());

// ---- who waits -----------------------------------------------------------------------------------------------
$old = ImageIntegrity::SCHEDULED;
foreach ([
    'a capture landed on the master' => ["1 ivState = 'pending', ivRequested = 2, ivRequestedAt = NOW()", 'wait'],
    'the master did not check the capture for 7 hours' => ["1 ivState = 'pending', ivRequested = 2, ivRequestedAt = NOW() - INTERVAL 7 HOUR", 'own'],
    'a repair of the master started now' => ["1 ivState = 'pending', ivRequested = 2, ivRequestedAt = NOW(), ivRepairAt = NOW()", 'wait'],
    'a repair of the master starts again and again for 7 hours' => [
        "1 ivState = 'pending', ivRequested = 2, ivRequestedAt = NOW(), ivRepairAt = NOW() - INTERVAL 7 HOUR", 'own'
    ],
    'the same, and the master still has an old Verified' => ['1 ivRequested = 2, ivRequestedAt = NOW() - INTERVAL 7 HOUR', 'own'],
    'the master found a fault, and the schedule came' => ["1 ivState = 'failed', ivRequested = $old, ivRequestedAt = NOW()", 'own'],
    'the schedule came for the master only' => ["1 ivRequested = $old, ivRequestedAt = NOW()", 'take'],
    'the schedule came, and the node has the last read' => ["2 ivRequested = $old, ivRequestedAt = NOW()", 'wait'],
    'the same, a day ago' => ["2 ivRequested = $old, ivRequestedAt = NOW() - INTERVAL 25 HOUR", 'own'],
    'the schedule came, and the master read before the request of the node' => [
        "2 ivRequested = $old, ivRequestedAt = NOW(), ivReadAt = ivReadAt - INTERVAL 7 DAY", 'take'
    ],
    'the service of the master stopped two days ago' => ['1 ivLastAttempt = NOW() - INTERVAL 2 DAY', 'own'],
    'the same, and a daily schedule renews the request' => [
        "2 ivRequested = $old, ivRequestedAt = NOW()", 'own', 'UPDATE imageVerifications SET ivLastAttempt = NOW() - INTERVAL 2 DAY WHERE ivNodeID = 1'
    ],
    'a person asks for a check of the node' => ['2 ivRequested = 1, ivRequestedAt = NOW()', 'own']
] as $label => $case) {
    $reset();
    $rows->record(2, 2, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED, 'readAt' => READ]);
    $rig->sql('UPDATE imageVerifications SET ' . substr($case[0], 2) . ' WHERE ivNodeID = ' . $case[0][0], ...array_slice($case, 2));
    $said = $rows->masterCheck(2, 2, 1, 4);
    $t->check("$label: $said", $case[1] === $said);
}

$worker = $reset();
$rig->sql("UPDATE imageVerifications SET ivState = 'pending', ivRequested = 2, ivRequestedAt = NOW()");
$worker->verify($node, 2, true);
$t->check('a node that waits reads nothing and asks nothing', '0 0' === $reads() . ' ' . $worker->asked());

$worker = $reset();
$rows->record(2, 2, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED, 'readAt' => READ]);
$rig->sql(
    "UPDATE imageVerifications SET ivRequested = $old, ivRequestedAt = NOW() - INTERVAL 1 HOUR WHERE ivNodeID = 2",
    'UPDATE imageVerifications SET ivReadAt = NOW() WHERE ivNodeID = 1'
);
$new = (string)$rig->one('SELECT ivReadAt FROM imageVerifications WHERE ivNodeID = 1');
$worker->verify($node, 2, true);
$t->check(
    'the master read for the schedule: the node takes the new time and is done: ' . json_encode($row()),
    [ImageIntegrity::VERIFIED, 4, $new, 0] === $row() && 0 === $reads()
);

// The result of the master ends during the question. The old one of the node is no answer.
$worker = $reset();
$rows->record(2, 2, ['generation' => 4, 'state' => ImageIntegrity::VERIFIED, 'readAt' => '2026-12-01 00:00:00']);
$worker->after = static function () use ($rig): void {
    $rig->sql("UPDATE imageVerifications SET ivState = 'failed' WHERE ivNodeID = 1");
};
$worker->verify($node, 2);
$t->check('the master finds a fault after the proof: the node with an old result reads the files', 1 === $reads());

// The node read the files long ago, and then had the newer results of the master.
$worker = $reset();
$worker->isSame = false;
$worker->verify($node, 2);
$rig->sql(
    "UPDATE fileHashes SET fhHashedAt = '2026-10-01 00:00:00'",
    "UPDATE imageVerifications SET ivReadAt = '2026-12-20 01:02:03' WHERE ivNodeID = 2"
);
$worker->verify($node, 2);
$t->check('an own check does not move the read time back, it reads again: ' . json_encode($row()), $row()[2] > READ);
$rig->sql("UPDATE fileHashes SET fhSha256 = REPEAT('0', 64)");
$worker->verify($node, 2);
$t->check('the next check uses the stored hashes again: ' . json_encode($row()), ImageIntegrity::FAILED === $row()[0]);

// ---- a master that does not answer ---------------------------------------------------------------------------
$worker = $reset();
$worker->isSame = false;
$worker->setSlowAnswer(0);
$worker->verify($node, 2);
$worker->verify($node, 2);
$t->check('a master that does not answer for a long time is not asked again at once', 1 === $worker->asked());

// ---- the cost of the look ------------------------------------------------------------------------------------
$worker = $reset();
$many = new class {
    /** @var int */
    public $flags = 0;
    /** @var int[] the images with a request, in the order of the service */
    public $ids = [];

    public function requestedImageIDs(int $nodeID, int $seconds): array
    {
        return $this->ids;
    }
    public function requestedFlag(int $imageID, int $nodeID): int
    {
        $this->flags++;
        return ImageIntegrity::SCHEDULED;
    }
};
$many->ids = range(101, 160);
$rig->sql(
    'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageEnabled, imageGeneration) VALUES '
    . implode(', ', array_map(static function (int $id): string {
        return "($id, 'i$id', 'p$id', 1, 1, 1, '1', 4)";
    }, $many->ids)),
    'INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) SELECT imageID, 1, 1 FROM images WHERE imageID > 100',
    "INSERT INTO imageVerifications (ivImageID, ivNodeID, ivState, ivRequested, ivRequestedAt) SELECT imageID, 1, 'pending', 2, NOW() FROM images WHERE imageID > 100"
);
$worker->look($many, $node);
$t->check("60 images that wait: one flag is read for each step of the look, not one for each image: {$many->flags}", 0 === $reads() && $many->flags <= 60);
$many->flags = 0;
$worker->look($many, $node);
$t->check("the next look leaves them alone: {$many->flags}", $many->flags <= 1);

// ---- who may ask the master ----------------------------------------------------------------------------------
$gate = new \ReflectionMethod(\FOG\Net\ContentEndpoint::class, '_isOnStore');
$gate->setAccessible(true);
foreach ([
    'both folders are on one store' => ['', true],
    'the image is disabled' => ["UPDATE images SET imageEnabled = '0' WHERE imageID = 2", false],
    'the image is not in the group' => ['DELETE FROM imageGroupAssoc WHERE igaImageID = 2', false],
    'the folder of the node is not attached' => ['UPDATE imageStorePlaces SET ispAttachedStoreID = NULL WHERE ispNodeID = 2', false],
    'the master does not serve over HTTPS' => ["UPDATE nfsGroupMembers SET ngmServeHttps = '0' WHERE ngmID = 1", false],
    'the master has no pin' => ["UPDATE nfsGroupMembers SET ngmTlsPin = '' WHERE ngmID = 1", false]
] as $label => list($sql, $may)) {
    $reset();
    $rig->sql("UPDATE nfsGroupMembers SET ngmServeHttps = '1', ngmTlsPin = 'pin' WHERE ngmID = 1", ...('' === $sql ? [] : [$sql]));
    $t->check("$label: " . ($may ? 'the master answers' : 'refused'), $may === $gate->invoke(null, 2, 1, 2));
}

// ---- the size ------------------------------------------------------------------------------------------------
$size = static function () use ($rig): int {
    $scan = new \ReflectionMethod(\FOG\Service\FOGItemScanner::class, '_scanRemoteGroup');
    $scan->setAccessible(true);
    $scan->invoke(new OnceSize(), 1, []);
    return (int)$rig->one('SELECT imageServerSize FROM images WHERE imageID = 2');
};
$reset();
file_put_contents("{$rig->root}/n2/office/d1p1.img", 'xyz');
$t->check('the master answers: its own folder is measured', 1 === $size());
$reset();
file_put_contents("{$rig->root}/n2/office/d1p1.img", 'xyz');
IejSsh::$fault['login'] = ['10.0.0.1'];
$t->check('the master is off: another node of the store measures', 3 === $size());
$attach(false);
$rig->sql('UPDATE images SET imageServerSize = 7');
IejSsh::$hosts = [];
$kept = $size();
$t->check(
    'the master is off, and no other node has the store: no other node is asked, and the size stays',
    '7 ["10.0.0.1"]' === $kept . ' ' . json_encode(FogTestHarness::getStatic('IejSsh', 'hosts'))
);

$t->finish();
