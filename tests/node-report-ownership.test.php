<?php
/**
 * What a signed report may change (#2974, ADR 0059).
 *
 * Runs the real FOG\Net\NodeReportEndpoint::handle() and the real
 * DbArchiveWrites against a scratch database, with two nodes that each hold
 * their own key. Each section sends operations as the node with key A (node
 * 1, the master of storage group 1, the primary group of image 10) or key B
 * (node 2, group 2), and reads the rows back. It checks that:
 *  - an operation on a row of another node is refused, and changes nothing;
 *  - a bad transition is refused: archived on a row that is not pending, a
 *    restore move that is not one of the four allowed, a drop of a generation
 *    that is not deleting, brokenArchived with no restore running;
 *  - finishPlace refuses files that differ from the manifest of the source, a
 *    check of `ingest` when the source has a manifest, and a `manifest` check
 *    when it has none; it enables the image the master's row names, not an
 *    image the report names;
 *  - a baseline is refused over an existing manifest, for a node that is not
 *    the master of a primary group, for a generation that is not the current
 *    one, and while a capture runs; the same files again are a repeat;
 *  - every repeated operation answers ok with no change.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_own_<pid>.
 *
 * Usage: php tests/node-report-ownership.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP node report ownership: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Managers\ImageArchiveManager;
use FOG\Service\ImageVerify;
use FOG\Util\ImageArchiveStore;

$pdo = nodeReportRigOpen('own');
$t = new FogChecks();

$dir = (string)tempnam(sys_get_temp_dir(), 'fog-nodereport-own-');
unlink($dir);
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir) {
    foreach ((array)glob($dir . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});

const PATH = '/fog/service/nodereport.php';
$GLOBALS['clock'] = 1800000000;

nodeReportRigNode($pdo, 1, 1, true, '10.0.0.1');
nodeReportRigNode($pdo, 2, 2, true, '10.0.0.2');
list($fileA, $pemA, $fpA) = nodeReportRigKey($dir, 'a.key');
list($fileB, $pemB, $fpB) = nodeReportRigKey($dir, 'b.key');
NodeIdentity::enroll([1], $pemA);
NodeIdentity::enroll([2], $pemB);

/**
 * Sends operations as a node; returns the list of results.
 */
function ownSend(string $who, array $ops): array
{
    global $fileA, $fpA, $fileB, $fpB;
    $file = 'A' === $who ? $fileA : $fileB;
    $fp = 'A' === $who ? $fpA : $fpB;
    $now = ++$GLOBALS['clock'];
    list($h, $b) = nodeReportRigRequest($file, $fp, PATH, ['ops' => $ops], $now);
    list($code, $out) = NodeReportEndpoint::handle($h, 'POST', PATH, $b, $now);
    return 200 === $code ? $out['results'] : [['ok' => false, 'changed' => false, 'error' => "HTTP $code"]];
}

/**
 * Sends one operation; returns its result.
 */
function ownOne(string $who, array $op): array
{
    return ownSend($who, [$op])[0];
}

/**
 * One value of one query.
 */
function ownVal(\PDO $pdo, string $sql)
{
    return $pdo->query($sql)->fetchColumn();
}

final class DeploymentWorkerFixture extends ImageVerify
{
    public $starts = [];
    public static $messages = [];

    public static function getSetting($key): string
    {
        return 'FOG_UUID' === $key ? 'test-worker' : '';
    }

    protected static function isStorageNodeInstall()
    {
        return false;
    }

    public static function outall($string)
    {
        self::$messages[] = $string;
    }

    protected function startChunkIndex($ftppath, array $args, array $log, $nodeID = 0, $imageID = 0, $job = null, $stdin = null, ?string $poolUuid = null)
    {
        $this->starts[] = ['root' => $ftppath, 'args' => $args, 'job' => $job, 'stdin' => $stdin, 'uuid' => $poolUuid];
        return true;
    }
}

$sha = static function (string $s): string {
    return hash('sha256', $s);
};

// Images: 10 is the image archived on node 1 (current generation 5). 20 and
// 21 are restore targets (disabled). 30 is an image no restore names.
nodeReportRigImage($pdo, 10, 5, 1);
nodeReportRigImage($pdo, 20, 3, 0);
nodeReportRigImage($pdo, 21, 7, 0);
nodeReportRigImage($pdo, 30, 1, 0);
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 1)');

$ar = $pdo->prepare(
    'INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPendingPath`)'
    . " VALUES (?, ?, ?, ?, ?, 'p')"
);
// 1, 2: pending on node 1. 3: pending on node 2. 4: deleting on node 1.
// 5, 6: archived on node 1 (restore sources). 7: archived on node 2.
foreach ([[1, 10, 1, 1, 'pending'], [2, 10, 2, 1, 'pending'], [3, 10, 3, 2, 'pending'],
    [4, 10, 4, 1, 'deleting'], [5, 10, 5, 1, 'archived'], [6, 10, 6, 1, 'archived'],
    [7, 10, 7, 2, 'archived']] as $row) {
    $ar->execute($row);
}

$pdo->exec(
    "INSERT INTO `imageDeploySources` (`idsID`, `idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`, `idsState`)"
    . " VALUES (101, 5, 'task', 101, '/images', '{}', 'preparing'),"
    . " (102, 5, 'session', 102, '/images', '{}', 'canceled'),"
    . " (103, 5, 'task', 103, '/images', '{}', 'preparing')"
);
$outcome = ['op' => 'deployPrepared', 'id' => 101, 'nodeID' => 1, 'state' => 'ready'];
$t->check('deployment result is refused from a foreign signing node', false === ownOne('B', $outcome)['ok']);
$t->check('a key bound to its own node cannot report for an archive on another node', false === ownOne(
    'B',
    array_replace($outcome, ['nodeID' => 2])
)['ok']);
$t->check('the owning node can mark a preparing source Ready', true === ownOne('A', $outcome)['changed']);
$t->check('Ready cannot be reopened by a report', false === ownOne('A', array_replace($outcome, ['state' => 'preparing']))['ok']);
$t->check('canceled cannot be reopened by a late Ready report', false === ownOne('A', array_replace($outcome, ['id' => 102]))['ok']);
$t->check('the owning node can mark a preparing source failed', true === ownOne(
    'A',
    array_replace($outcome, ['id' => 103, 'state' => 'failed'])
)['changed']);
$t->check('state changes affect only the accepted sources', ['ready', 'canceled', 'failed'] === $pdo->query(
    'SELECT `idsState` FROM `imageDeploySources` ORDER BY `idsID`'
)->fetchAll(\PDO::FETCH_COLUMN));
$sources = new ImageArchiveManager();
if ((new \ReflectionClass($sources))->hasMethod('readyDeployment')) {
    $pdo->prepare('UPDATE `imageDeploySources` SET `idsSettings` = ? WHERE `idsID` = 101')
        ->execute(['{"compress":null,"format":0,"osID":null,"imageTypeID":4}']);
    $t->check('Ready lookup delivers format 0 as 0 and null as absent', [
        'id' => 101,
        'generation' => 5,
        'settings' => ['compress' => null, 'format' => 0, 'osID' => null, 'imageTypeID' => 4],
    ] === $sources->readyDeployment('task', 101, 1, '/images'));
    // -1 is the image's own "use the global level" value, as on the native deploy path.
    $pdo->prepare('UPDATE `imageDeploySources` SET `idsSettings` = ? WHERE `idsID` = 101')
        ->execute(['{"compress":-1,"format":5,"osID":9}']);
    $t->check('Ready lookup delivers compress -1 as -1 for the global level',
        ['compress' => -1, 'format' => 5, 'osID' => 9]
        === ($sources->readyDeployment('task', 101, 1, '/images')['settings'] ?? null));
    $t->check('zero compression and recorded format and OS survive decoding',
        ['compress' => 0, 'format' => 5, 'osID' => 9]
        === ImageArchiveManager::decodeDeploymentSettings(['compress' => 0, 'format' => 5, 'osID' => 9]));
    $t->check('Ready lookup refuses a changed root, wrong node or missing source',
        null === $sources->readyDeployment('task', 101, 1, '/different')
        && null === $sources->readyDeployment('task', 101, 2, '/images')
        && null === $sources->readyDeployment('task', 999, 1, '/images'));
    $pdo->exec(
        "INSERT INTO `imageDeploySources` (`idsID`, `idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`, `idsState`)"
        . " VALUES (104, 5, 'session', 104, '/images', '{}', 'preparing'),"
        . " (105, 5, 'task', 105, '/images', '{}', 'ready')"
    );
    $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (105, 1, 1, 10)");
    $t->check('reconciliation ends missing task and session sources while keeping an active owner',
        2 === $sources->reconcileDeploymentOwners() && $sources->deploymentSourceOpen(105)
        && !$sources->deploymentSourceOpen(101) && !$sources->deploymentSourceOpen(104));
    $pdo->exec('UPDATE `tasks` SET `taskStateID` = 4 WHERE `taskID` = 105');
    $t->check('terminal task reconciliation releases the hold and is idempotent',
        1 === $sources->reconcileDeploymentOwners() && !$sources->deploymentSourceOpen(105)
        && 0 === $sources->reconcileDeploymentOwners());
    // The worker reads this on every look: terminal rows stay in the table,
    // so the read returns Preparing rows only and stays bounded.
    $t->check('the worker source read leaves out ready, failed, canceled and done rows',
        [] === $sources->deploymentSources([1, 2]));
    // Positive control: a Preparing row on the same nodes is returned.
    $priorState = (string)$pdo->query('SELECT `idsState` FROM `imageDeploySources` WHERE `idsID` = 101')->fetchColumn();
    $pdo->exec("UPDATE `imageDeploySources` SET `idsState` = 'preparing' WHERE `idsID` = 101");
    $t->check('the worker source read returns a source set back to Preparing',
        [101] === array_keys($sources->deploymentSources([1, 2])));
    $pdo->prepare('UPDATE `imageDeploySources` SET `idsState` = ? WHERE `idsID` = 101')->execute([$priorState]);
    $t->check('a late signed success cannot reopen a reconciled source', false === ownOne('A', $outcome)['ok']);
    $pdo->exec('DELETE FROM `tasks` WHERE `taskID` = 105');

    $workerRoot = $dir . '/images';
    mkdir($workerRoot);
    register_shutdown_function(static function () use ($dir, $workerRoot): void {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workerRoot, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($workerRoot);
        rmdir($dir);
    });
    touch($workerRoot . '/.mntcheck');
    $serverDir = ImageArchiveStore::serverDir('test-worker');
    $store = new ImageArchiveStore($workerRoot, $serverDir);
    $store->claim('test-worker', ImageArchiveStore::localMachineId(), 'test-worker');
    $tree = $workerRoot . '/.chunks/' . $serverDir . '/deploy';
    mkdir($tree);
    mkdir($tree . '/900');
    $pdo->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmFTPPath = ? WHERE ngmID = 1')
        ->execute([$workerRoot, $workerRoot]);
    $pdo->exec("INSERT INTO `tasks` (`taskID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (106, 1, 1, 10)");
    $pdo->prepare(
        "INSERT INTO imageDeploySources (idsID,idsArchiveID,idsOwnerType,idsOwnerID,idsRoot,idsSettings,idsState)"
        . " VALUES (106,5,'task',106,?,'{}','preparing')"
    )->execute([$workerRoot]);
    $pdo->prepare(
        'INSERT INTO imageManifestFiles (imfImageID,imfGeneration,imfPath,imfSize,imfSha256,imfCreatedAt)'
        . " VALUES (10,5,'partition.img',8,?,NOW())"
    )->execute([$sha('archived')]);
    $reflection = new \ReflectionClass(DeploymentWorkerFixture::class);
    $worker = $reflection->newInstanceWithoutConstructor();
    $tick = new \ReflectionMethod(ImageVerify::class, '_deploymentPass');
    $completion = new \ReflectionProperty(ImageVerify::class, 'deploymentResult');
    if (PHP_VERSION_ID < 80100) {
        $tick->setAccessible(true);
        $completion->setAccessible(true);
    }
    $nodes = [(object)['id' => 1, 'ftppath' => $workerRoot]];
    $tick->invoke($worker, $nodes);
    $t->check('the native worker queues preparation before orphan cleanup with the generation manifest ('
        . implode(', ', DeploymentWorkerFixture::$messages) . ')',
        'archive-deploy-prepare' === ($worker->starts[0]['args'][0] ?? null)
        && $workerRoot === ($worker->starts[0]['root'] ?? null)
        && [['path' => 'partition.img', 'size' => 8, 'sha256' => $sha('archived')]]
            === json_decode($worker->starts[0]['stdin'] ?? '', true));
    $completion->setValue($worker, ['id' => 106, 'nodeID' => 1, 'state' => 'ready']);
    $tick->invoke($worker, $nodes);
    $t->check('the worker reports Ready and queues teardown for the orphan',
        null !== $sources->readyDeployment('task', 106, 1, $workerRoot)
        && 'archive-deploy-drop' === ($worker->starts[1]['args'][0] ?? null)
        && 900 === ($worker->starts[1]['args'][3] ?? null));
    $t->check("the node's own folder passes no UUID to its children",
        [null, null] === array_column($worker->starts, 'uuid'));
    $pdo->exec('DELETE FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 5');
    $pdo->exec('DELETE FROM tasks WHERE taskID = 106');
} else {
    $t->check('native Ready lookup and owner reconciliation are available', false);
}

// ---- archived, broken ------------------------------------------------------
$r = ownOne('B', ['op' => 'archived', 'id' => 1, 'bytes' => 99]);
$t->check('archived on a row of another node is refused', false === $r['ok']);
$t->check('and the row is still pending', 'pending' === ownVal($pdo, 'SELECT `iaState` FROM `imageArchive` WHERE `iaID` = 1'));
$r = ownOne('A', ['op' => 'archived', 'id' => 1, 'bytes' => 1234]);
$t->check('archived on a pending row of the node works', true === $r['ok'] && true === $r['changed']);
$row = $pdo->query('SELECT `iaState`, `iaBytes`, `iaPendingPath` FROM `imageArchive` WHERE `iaID` = 1')
    ->fetch(\PDO::FETCH_ASSOC);
$t->check('the row is archived with its bytes and no pending path', ['archived', '1234', ''] === array_values(array_map('strval', $row)));
$r = ownOne('A', ['op' => 'archived', 'id' => 1, 'bytes' => 1234]);
$t->check('archived again answers ok with no change', true === $r['ok'] && false === $r['changed']);
$r = ownOne('A', ['op' => 'archived', 'id' => 4, 'bytes' => 5]);
$t->check('archived on a deleting row is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'archived', 'id' => 2, 'bytes' => -5]);
$t->check('archived with negative bytes is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'archived', 'id' => 9999, 'bytes' => 5]);
$t->check('archived on a row that does not exist is refused', false === $r['ok']);

$r = ownOne('B', ['op' => 'broken', 'id' => 2]);
$t->check('broken on a row of another node is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'broken', 'id' => 2]);
$t->check('broken on a pending row of the node works', true === $r['ok'] && true === $r['changed']);
$r = ownOne('A', ['op' => 'broken', 'id' => 2]);
$t->check('broken again answers ok with no change', true === $r['ok'] && false === $r['changed']);
$r = ownOne('A', ['op' => 'broken', 'id' => 1]);
$t->check('broken on an archived row is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'archived', 'id' => 2, 'bytes' => 5]);
$t->check('archived on a broken row is refused', false === $r['ok']);

// ---- drop ------------------------------------------------------------------
$pdo->exec('INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`)'
    . " VALUES (10, 4, 'f', 1, '" . str_repeat('1', 64) . "', NOW())");
$r = ownOne('B', ['op' => 'drop', 'id' => 4]);
$t->check('drop on a row of another node is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'drop', 'id' => 5]);
$t->check('drop on an archived row is refused', false === $r['ok'] && 1 === (int)ownVal($pdo, 'SELECT COUNT(*) FROM `imageArchive` WHERE `iaID` = 5'));
$r = ownOne('A', ['op' => 'drop', 'id' => 4]);
$t->check(
    'drop on a deleting row of the node removes the row and its manifest',
    true === $r['ok'] && true === $r['changed']
    && 0 === (int)ownVal($pdo, 'SELECT COUNT(*) FROM `imageArchive` WHERE `iaID` = 4')
    && 0 === (int)ownVal($pdo, 'SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = 10 AND `imfGeneration` = 4')
);
$r = ownOne('A', ['op' => 'drop', 'id' => 4]);
$t->check('drop again answers ok with no change', true === $r['ok'] && false === $r['changed']);

// ---- archived, broken and drop on a row of a storage pool (#3999) -----------
$pooled = $pdo->prepare(
    'INSERT INTO `imageArchive` (`iaID`, `iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaPendingPath`, `iaPathID`)'
    . " VALUES (?, 10, ?, 1, ?, 'p', 71)"
);
foreach ([[41, 'pending'], [42, 'pending'], [43, 'deleting']] as [$id, $rowState]) {
    $pooled->execute([$id, $id, $rowState]);
}
$rowOf = static function (int $id) use ($pdo): array {
    return (array)$pdo->query('SELECT * FROM `imageArchive` WHERE `iaID` = ' . $id)->fetch(\PDO::FETCH_ASSOC);
};
foreach ([[['op' => 'archived', 'id' => 41, 'bytes' => 77], 'archived'], [['op' => 'broken', 'id' => 42], 'broken'],
    [['op' => 'drop', 'id' => 43], null]] as [$op, $after]) {
    $was = $rowOf($op['id']);
    foreach ([
        'another pool' => ['A', ['poolID' => 72]],
        'no pool' => ['A', []],
        'a null pool' => ['A', ['poolID' => null]],
        'the pool, from another node' => ['B', ['poolID' => 71]],
    ] as $label => [$who, $pool]) {
        $t->check(
            $op['op'] . ' of a row of a pool is refused with ' . $label . ', and the row stays',
            false === ownOne($who, $op + $pool)['ok'] && $was === $rowOf($op['id'])
        );
    }
    $r = ownOne('A', $op + ['poolID' => 71]);
    $t->check(
        $op['op'] . ' of a row of a pool works with its pool',
        true === $r['ok'] && true === $r['changed'] && $after === ($rowOf($op['id'])['iaState'] ?? null)
    );
}
$pdo->exec('DELETE FROM `imageArchive` WHERE `iaPathID` = 71');
$t->check(
    'archived of a row with no pool is refused with a pool',
    false === ownOne('A', ['op' => 'archived', 'id' => 5, 'bytes' => 5, 'poolID' => 71])['ok']
);

// ---- stats -----------------------------------------------------------------
$r = ownOne('A', ['op' => 'stats', 'nodeIDs' => [1, 2], 'chunks' => 1, 'bytes' => 1, 'logical' => 1, 'at' => 1]);
$t->check('stats naming another node is refused', false === $r['ok'] && 0 === (int)ownVal($pdo, 'SELECT COUNT(*) FROM `imageArchiveStats`'));
$r = ownOne('A', ['op' => 'stats', 'nodeIDs' => [1], 'chunks' => 3, 'bytes' => 4, 'logical' => 5, 'at' => 6]);
$t->check('stats of the node works', true === $r['ok'] && 3 === (int)ownVal($pdo, 'SELECT `iasChunks` FROM `imageArchiveStats` WHERE `iasNodeID` = 1'));

// ---- brokenArchived --------------------------------------------------------
$rs = $pdo->prepare(
    'INSERT INTO `imageRestore` (`irID`, `irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`) VALUES (?, ?, ?, ?, ?)'
);
// 1: queued, source gen 5 (node 1), new image 20. 2: running, gen 6 (node 1),
// new image 21. 3: placing, gen 5 (node 1) ... see below. 4: queued on node 2's gen 7.
$rs->execute([1, 10, 5, 20, 'queued']);
$r = ownOne('A', ['op' => 'brokenArchived', 'image' => 10, 'gen' => 6]);
$t->check('brokenArchived with no restore running is refused', false === $r['ok']);
$rs->execute([2, 10, 6, 21, 'running']);
$r = ownOne('B', ['op' => 'brokenArchived', 'image' => 10, 'gen' => 6]);
$t->check('brokenArchived on a generation of another node is refused', false === $r['ok']);
$r = ownOne('A', ['op' => 'brokenArchived', 'image' => 10, 'gen' => 6]);
$t->check(
    'brokenArchived with a restore running works',
    true === $r['ok'] && true === $r['changed']
    && 'broken' === ownVal($pdo, 'SELECT `iaState` FROM `imageArchive` WHERE `iaID` = 6')
);
$r = ownOne('A', ['op' => 'brokenArchived', 'image' => 10, 'gen' => 6]);
$t->check('brokenArchived again answers ok with no change', true === $r['ok'] && false === $r['changed']);
$r = ownOne('A', ['op' => 'brokenArchived', 'image' => 10, 'gen' => 5]);
$t->check('brokenArchived on a generation whose restore is only queued is refused', false === $r['ok']
    && 'archived' === ownVal($pdo, 'SELECT `iaState` FROM `imageArchive` WHERE `iaID` = 5'));

// ---- restoreMove -----------------------------------------------------------
$move = static function (string $who, int $id, string $from, string $to) {
    return ownOne($who, ['op' => 'restoreMove', 'id' => $id, 'from' => $from, 'to' => $to, 'message' => 'm']);
};
$state = static function (int $id) use ($pdo) {
    return ownVal($pdo, 'SELECT `irState` FROM `imageRestore` WHERE `irID` = ' . $id);
};
$t->check('a move on a restore of another node is refused', false === $move('B', 1, 'queued', 'running')['ok'] && 'queued' === $state(1));
foreach ([['queued', 'done'], ['queued', 'placing'], ['queued', 'failed'], ['running', 'done'], ['running', 'failed'],
    ['placing', 'queued'], ['placing', 'done'], ['done', 'running'], ['failed', 'queued'], ['queued', 'queued']] as $bad) {
    $r = $move('A', 1, $bad[0], $bad[1]);
    $t->check('the move ' . $bad[0] . ' to ' . $bad[1] . ' is refused', false === $r['ok'] && 'queued' === $state(1));
}
$r = $move('A', 1, 'queued', 'running');
$t->check('queued to running works', true === $r['ok'] && true === $r['changed'] && 'running' === $state(1));
$r = $move('A', 1, 'queued', 'running');
$t->check('queued to running again answers ok with no change', true === $r['ok'] && false === $r['changed'] && 'running' === $state(1));
$t->check('running to placing works', true === $move('A', 1, 'running', 'placing')['changed'] && 'placing' === $state(1));
$t->check('placing to running works', true === $move('A', 1, 'placing', 'running')['changed'] && 'running' === $state(1));
$t->check('running to queued works', true === $move('A', 1, 'running', 'queued')['changed'] && 'queued' === $state(1));

// ---- restoreFail -----------------------------------------------------------
$r = ownOne('B', ['op' => 'restoreFail', 'id' => 1, 'message' => 'x']);
$t->check('restoreFail on a restore of another node is refused', false === $r['ok'] && 'queued' === $state(1));
$r = ownOne('A', ['op' => 'restoreFail', 'id' => 1, 'message' => str_repeat('é', 300)]);
$t->check('restoreFail on an open restore works', true === $r['ok'] && 'failed' === $state(1));
$t->check(
    'the message is cut to 255 characters',
    255 === mb_strlen((string)ownVal($pdo, 'SELECT `irMessage` FROM `imageRestore` WHERE `irID` = 1'))
);
$r = ownOne('A', ['op' => 'restoreFail', 'id' => 1, 'message' => 'again']);
$t->check('restoreFail again answers ok with no change', true === $r['ok'] && false === $r['changed']);

// ---- finishPlace -----------------------------------------------------------
// Source generation 5 of image 10 has a manifest of two files.
$files = ['a/one' => ['size' => 11, 'sha256' => $sha('one')], 'two' => ['size' => 22, 'sha256' => $sha('two')]];
$im = $pdo->prepare('INSERT INTO `imageManifestFiles` (`imfImageID`, `imfGeneration`, `imfPath`, `imfSize`, `imfSha256`, `imfCreatedAt`) VALUES (?, ?, ?, ?, ?, NOW())');
foreach ($files as $path => $info) {
    $im->execute([10, 5, $path, $info['size'], $info['sha256']]);
}
$rs->execute([3, 10, 5, 20, 'placing']);
$fin = static function (string $who, int $id, array $f, string $checked, array $extra = []) {
    return ownOne($who, ['op' => 'finishPlace', 'id' => $id, 'files' => $f, 'checked' => $checked] + $extra);
};
$enabled = static function (int $id) use ($pdo) {
    return (int)ownVal($pdo, 'SELECT `imageEnabled` FROM `images` WHERE `imageID` = ' . $id);
};
$nfiles = static function (int $img, int $gen) use ($pdo) {
    return (int)ownVal($pdo, "SELECT COUNT(*) FROM `imageManifestFiles` WHERE `imfImageID` = $img AND `imfGeneration` = $gen");
};
$r = $fin('B', 3, $files, 'manifest');
$t->check('finishPlace on a restore of another node is refused', false === $r['ok'] && 0 === $enabled(20) && 'placing' === $state(3));
$short = $files;
unset($short['two']);
$r = $fin('A', 3, $short, 'manifest');
$t->check('finishPlace with a file fewer than the source manifest is refused', false === $r['ok'] && 0 === $enabled(20) && 'placing' === $state(3) && 0 === $nfiles(20, 3));
$more = $files + ['three' => ['size' => 1, 'sha256' => $sha('three')]];
$r = $fin('A', 3, $more, 'manifest');
$t->check('finishPlace with a file more than the source manifest is refused', false === $r['ok'] && 0 === $enabled(20));
$wrong = $files;
$wrong['two']['sha256'] = $sha('other');
$r = $fin('A', 3, $wrong, 'manifest');
$t->check('finishPlace with a different hash is refused', false === $r['ok'] && 0 === $enabled(20));
$wrong = $files;
$wrong['two']['size'] = 23;
$r = $fin('A', 3, $wrong, 'manifest');
$t->check('finishPlace with a different size is refused', false === $r['ok'] && 0 === $enabled(20));
$r = $fin('A', 3, $files, 'ingest');
$t->check('an ingest check is refused when the source has a manifest', false === $r['ok'] && 0 === $enabled(20));
$r = $fin('A', 3, $files, 'nonsense');
$t->check('a check that is neither manifest nor ingest is refused', false === $r['ok'] && 0 === $enabled(20));
$r = $fin('A', 3, ['x' => ['size' => 1, 'sha256' => 'nothex']], 'manifest');
$t->check('a file with a bad hash is refused', false === $r['ok'] && 0 === $enabled(20));
$r = $fin('A', 3, [], 'manifest');
$t->check('no files is refused', false === $r['ok'] && 0 === $enabled(20));
// The report names image 30. The master's own row names image 20.
$r = $fin('A', 3, $files, 'manifest', ['newImage' => 30, 'newImageID' => 30, 'generation' => 99]);
$t->check('a good finishPlace works', true === $r['ok'] && true === $r['changed']);
$t->check('it enabled the image of the master\'s row, and not the image the report named', 1 === $enabled(20) && 0 === $enabled(30));
$t->check('it wrote the manifest of the new image at the generation of the master\'s row', 2 === $nfiles(20, 3) && 0 === $nfiles(30, 99) && 0 === $nfiles(30, 1));
$t->check(
    'the restore is done, checked against the manifest',
    'done' === $state(3) && 'manifest' === ownVal($pdo, 'SELECT `irChecked` FROM `imageRestore` WHERE `irID` = 3')
);
$r = $fin('A', 3, $files, 'manifest');
$t->check('finishPlace again answers ok with no change', true === $r['ok'] && false === $r['changed']);
$rs->execute([4, 10, 6, 21, 'queued']);
$r = $fin('A', 4, $files, 'manifest');
$t->check('finishPlace on a restore that is not placing is refused', false === $r['ok'] && 0 === $enabled(21));

// Ingest: generation 7 of image 10 (node 2) has no manifest.
$rs->execute([5, 10, 7, 21, 'placing']);
$ing = ['only' => ['size' => 5, 'sha256' => $sha('only')]];
$r = $fin('B', 5, $ing, 'manifest');
$t->check('a manifest check is refused when the source has no manifest', false === $r['ok'] && 0 === $enabled(21));
$r = $fin('A', 5, $ing, 'ingest');
$t->check('an ingest by a node that does not own the generation is refused', false === $r['ok'] && 0 === $enabled(21));
$r = $fin('B', 5, $ing, 'ingest');
$t->check('an ingest is accepted when the source has no manifest', true === $r['ok'] && 1 === $enabled(21) && 'done' === $state(5));
$t->check('and it wrote the manifest of the new image', 1 === $nfiles(21, 7));

// ---- baseline --------------------------------------------------------------
$base = ['f/1' => ['size' => 10, 'sha256' => $sha('1')], 'f/2' => ['size' => 20, 'sha256' => $sha('2')]];
$bl = static function (string $who, int $image, int $gen, array $f) {
    return ownOne($who, ['op' => 'baseline', 'image' => $image, 'gen' => $gen, 'files' => $f]);
};
$r = $bl('B', 10, 5, $base);
$t->check('a baseline from a node that is not the master of the source group is refused', false === $r['ok']);
$r = $bl('A', 10, 4, $base);
$t->check('a baseline for a generation that is not the current one is refused', false === $r['ok']);
$r = $bl('A', 10, 5, $base);
$t->check('a baseline over an existing manifest is refused (generation 5 has one)', false === $r['ok'] && 2 === $nfiles(10, 5)
    && $sha('one') === ownVal($pdo, "SELECT `imfSha256` FROM `imageManifestFiles` WHERE `imfImageID` = 10 AND `imfGeneration` = 5 AND `imfPath` = 'a/one'"));
// A new generation 6 of image 10, with no manifest yet.
$pdo->exec('UPDATE `images` SET `imageGeneration` = 6 WHERE `imageID` = 10');
// A capture queued or running makes the baseline wait.
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES (1, 3, 2, 10)');
$r = $bl('A', 10, 6, $base);
$t->check('a baseline while a capture runs is refused', false === $r['ok'] && 0 === $nfiles(10, 6));
$pdo->exec('DELETE FROM `tasks`');
// Two enabled masters in the source group: none records a manifest (#4582).
$pdo->exec("INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmUser`, `ngmPass`) SELECT 900, 'node900', `ngmGroupID`, '1', '1', '/x', '/x', 'x', 'x', 'x' FROM `nfsGroupMembers` WHERE `ngmID` = 1");
$r = $bl('A', 10, 6, $base);
$t->check('a baseline while the source group has two masters is refused', false === $r['ok'] && 0 === $nfiles(10, 6));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 900');
$r = $bl('A', 10, 6, $base);
$t->check('a first baseline of the current generation works', true === $r['ok'] && true === $r['changed'] && 2 === $nfiles(10, 6));
$r = $bl('A', 10, 6, $base);
$t->check('the same baseline again answers ok with no change', true === $r['ok'] && false === $r['changed'] && 2 === $nfiles(10, 6));
$other = ['f/1' => ['size' => 10, 'sha256' => $sha('different')]];
$r = $bl('A', 10, 6, $other);
// The node cannot write auditLog, so the main server writes the row (#3443).
$t->check(
    'the one baseline that was written has one audit row, as the server, naming the generation and the node',
    [['image.baseline.created', '10', 'image10', '(system)', 'image-verify', 'Baseline built for generation 6 on node node1']]
        === array_map(
            static function ($row) {
                return array_map('strval', $row);
            },
            $pdo->query('SELECT `alType`, `alSubjectID`, `alSubjectLabel`, `alCreatedBy`, `alAuthSource`, `alText` FROM `auditLog`')->fetchAll(\PDO::FETCH_NUM)
        )
);
$t->check('another baseline over it is refused and replaces nothing', false === $r['ok']
    && 2 === $nfiles(10, 6) && $sha('1') === ownVal($pdo, "SELECT `imfSha256` FROM `imageManifestFiles` WHERE `imfImageID` = 10 AND `imfGeneration` = 6 AND `imfPath` = 'f/1'"));
$r = $bl('A', 99, 1, $base);
$t->check('a baseline for an image that does not exist is refused', false === $r['ok']);
$r = $bl('A', 10, 6, []);
$t->check('a baseline with no files is refused', false === $r['ok']);

// The source group: the newest copy, else the primary group, else the lowest.
// Image 40 is in group 1 (master: node 1) and in group 2 (master: node 2).
nodeReportRigImage($pdo, 40, 1, 1);
$groups = static function (int $gen, int $primary, int $newestInTwo) use ($pdo) {
    $pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 40');
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`, `igaNewest`)'
        . " VALUES (40, 1, $primary, 0), (40, 2, 0, $newestInTwo)");
    $pdo->exec("UPDATE `images` SET `imageGeneration` = $gen WHERE `imageID` = 40");
};
$groups(1, 1, 1);
$r = $bl('A', 40, 1, $base);
$t->check('newest copy in group 2: the master of the primary group is refused', false === $r['ok'] && 0 === $nfiles(40, 1));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 2");
$r = $bl('B', 40, 1, $base);
$t->check('newest copy in group 2: a disabled master of group 2 is refused', false === $r['ok'] && 0 === $nfiles(40, 1));
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 2");
$r = $bl('B', 40, 1, $base);
$t->check('newest copy in group 2: the master of group 2 writes the first manifest', true === $r['ok'] && 2 === $nfiles(40, 1));
$r = $bl('B', 40, 1, $other);
$t->check('and it cannot replace it', false === $r['ok'] && 2 === $nfiles(40, 1));
$groups(2, 1, 2);
$r = $bl('B', 40, 2, $base);
$t->check('newest copy not in place yet: refused', false === $r['ok'] && 0 === $nfiles(40, 2));
$groups(3, 0, 0);
$r = $bl('B', 40, 3, $base);
$t->check('no primary flag: the master of the higher group is refused', false === $r['ok'] && 0 === $nfiles(40, 3));
$r = $bl('A', 40, 3, $base);
$t->check('no primary flag: the master of the lowest group writes the first manifest', true === $r['ok'] && 2 === $nfiles(40, 3));
// An image in no group has no source group.
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 40');
$pdo->exec('UPDATE `images` SET `imageGeneration` = 4 WHERE `imageID` = 40');
$r = $bl('A', 40, 4, $base);
$t->check('an image in no group: refused', false === $r['ok'] && 0 === $nfiles(40, 4));

// ---- shape -----------------------------------------------------------------
$res = ownSend('A', [['op' => 'nonsense'], 'text', ['op' => 'archived']]);
$t->check('an unknown operation, a non-object and missing fields are each refused', 3 === count($res)
    && false === $res[0]['ok'] && false === $res[1]['ok'] && false === $res[2]['ok']);

$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)"
    . " VALUES (201, 1, '/worker-a', '/worker-a', 1, 'aaaa-2001'), (202, 1, '/worker-b', '/worker-b', 1, 'bbbb-2002')");
$stats = ['op' => 'stats', 'nodeIDs' => [1], 'poolID' => 201, 'chunks' => 1, 'bytes' => 8, 'logical' => 16, 'at' => 1];
$t->check(
    'a pool statistics report is scoped to its owning node record',
    false === ownOne('B', array_replace($stats, ['nodeIDs' => [2]]))['ok']
    && true === ownOne('A', $stats)['ok']
    && 8 === (int)ownVal($pdo, 'SELECT iasBytes FROM imageArchiveStats WHERE iasNodeID = 1 AND iasStoreID = 201')
);
$ar->execute([292, 10, 292, 1, 'pending']);
$pdo->exec('UPDATE imageArchive SET iaPathID = 201 WHERE iaID = 292');
$report = ['op' => 'broken', 'id' => 292];
$t->check('an old worker and a worker from another pool cannot mark a managed archive broken',
    false === ownOne('A', $report)['ok']
    && false === ownOne('A', $report + ['poolID' => 202])['ok']
    && 'pending' === ownVal($pdo, 'SELECT iaState FROM imageArchive WHERE iaID = 292'));
$t->check('a current report with the recorded pool can mark a managed archive broken',
    true === ownOne('A', $report + ['poolID' => 201])['changed']
    && 'broken' === ownVal($pdo, 'SELECT iaState FROM imageArchive WHERE iaID = 292'));

$ar->execute([293, 10, 293, 1, 'archived']);
$pdo->exec('UPDATE imageArchive SET iaPathID = 201 WHERE iaID = 293');
$rs->execute([12, 10, 293, 30, 'placing']);
$t->check(
    'legacy and wrong-pool reports cannot publish a managed restore',
    false === $fin('A', 12, $ing, 'ingest')['ok']
    && false === $fin('A', 12, $ing, 'ingest', ['poolID' => 202])['ok']
    && 'placing' === $state(12) && 0 === $enabled(30)
);
$pdo->exec('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 201');
$t->check(
    'a disabled archive pool cannot publish a restore, and the node is told to wait',
    true === ($fin('A', 12, $ing, 'ingest', ['poolID' => 201])['wait'] ?? null)
    && 'placing' === $state(12) && 0 === $enabled(30)
);
$pdo->exec('UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpID = 201');
$pdo->exec('UPDATE images SET imageDataState = 2 WHERE imageID = 10');
$t->check(
    'a source imaging-engine change prevents managed restore publication',
    false === $fin('A', 12, $ing, 'ingest', ['poolID' => 201])['ok']
    && 'placing' === $state(12) && 0 === $enabled(30)
);
$pdo->exec('UPDATE images SET imageDataState = 0 WHERE imageID = 10');
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (30, 1, 202)');
$t->check(
    'restore publication preserves a conflicting explicit placement',
    ['ok' => false, 'changed' => false, 'error' => 'The restored image has a different storage placement', 'wait' => false]
        === $fin('A', 12, $ing, 'ingest', ['poolID' => 201])
    && 202 === (int)ownVal($pdo, 'SELECT ionPathID FROM imageOnNode WHERE ionImageID = 30 AND ionNodeID = 1')
    && 'placing' === $state(12) && 0 === $enabled(30)
);
$pdo->exec('DELETE FROM imageOnNode WHERE ionImageID = 30 AND ionNodeID = 1');
$t->check(
    'restore publication commits the historical pool with the enabled image',
    true === $fin('A', 12, $ing, 'ingest', ['poolID' => 201])['changed']
    && 201 === (int)ownVal($pdo, 'SELECT ionPathID FROM imageOnNode WHERE ionImageID = 30 AND ionNodeID = 1')
    && 'done' === $state(12) && 1 === $enabled(30)
);
// The move to `placing` records the pool. The answer to a refusal has the reason.
$ar->execute([294, 10, 294, 1, 'archived']);
$pdo->exec('UPDATE imageArchive SET iaPathID = 201 WHERE iaID = 294');
$rs->execute([13, 10, 294, 21, 'running']);
$toPlacing = ['op' => 'restoreMove', 'id' => 13, 'poolID' => 201, 'from' => 'running', 'to' => 'placing', 'message' => ''];
$place = static function () use ($pdo) {
    return ownVal($pdo, 'SELECT ionPathID FROM imageOnNode WHERE ionImageID = 21 AND ionNodeID = 1');
};
$t->check('another node or another pool cannot record a placement with a move',
    false === ownOne('B', $toPlacing)['ok'] && false === ownOne('A', array_replace($toPlacing, ['poolID' => 202]))['ok']
    && 'running' === $state(13) && false === $place());
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (21, 1, 202)');
$t->check('a move to placing is refused with the reason when the new image is in another pool',
    ['ok' => false, 'changed' => false, 'error' => 'The restored image has a different storage placement', 'wait' => false]
        === ownOne('A', $toPlacing)
    && 'running' === $state(13) && 202 === (int)$place());
$pdo->exec('DELETE FROM imageOnNode WHERE ionImageID = 21 AND ionNodeID = 1');
$t->check('a move to placing records the pool of the archive',
    true === ownOne('A', $toPlacing)['changed'] && 'placing' === $state(13) && 201 === (int)$place());
$t->check('the same report again answers ok with no change',
    ['ok' => true, 'changed' => false] === ownOne('A', $toPlacing) && 201 === (int)$place());

$pdo->exec("INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)"
    . " VALUES (101, 1, '/archive-a', '/archive-a', 1, 'aaaa-1001')");
$ar->execute([92, 10, 92, 1, 'archived']);
$pdo->exec('UPDATE imageArchive SET iaPathID = 101 WHERE iaID = 92');
$pdo->exec("INSERT INTO imageDeploySources (idsID, idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)"
    . " VALUES (192, 92, 'task', 192, '/archive-a', '{}', 'preparing')");
$poolOutcome = ['op' => 'deployPrepared', 'id' => 192, 'nodeID' => 1, 'state' => 'ready'];
$t->check('an old or differently placed worker cannot mark a managed archive deployment ready',
    false === ownOne('A', $poolOutcome)['ok']
    && false === ownOne('A', $poolOutcome + ['poolID' => 102])['ok']
    && 'preparing' === ownVal($pdo, 'SELECT idsState FROM imageDeploySources WHERE idsID = 192'));
$t->check('the archived deployment accepts a report only for the recorded store',
    true === ownOne('A', $poolOutcome + ['poolID' => 101])['changed']);
// ---- a fault in an operation (#4504) ----------------------------------------
// The node reads the same "refused" as for an operation that it may not do.
// Only the log of the main server says that something is broken.
$pdo->exec('UPDATE `images` SET `imageGeneration` = 60 WHERE `imageID` = 10');
$secretName = 'not-for-the-log/' . bin2hex(random_bytes(8));
$secretFiles = [$secretName => ['size' => 10, 'sha256' => $sha('1')]];
foreach (['images' => 'the loop', 'imageManifestFiles' => 'the transaction of a baseline'] as $table => $where) {
    $pdo->exec("RENAME TABLE `$table` TO `ownAway`");
    $r = [];
    $log = FogTestHarness::errorLogOf(static function () use (&$r, $bl, $secretFiles) {
        $r = $bl('A', 10, 60, $secretFiles);
    });
    $pdo->exec("RENAME TABLE `ownAway` TO `$table`");
    $t->check("a fault in $where answers refused, as before: " . json_encode($r), ['ok' => false, 'changed' => false, 'error' => 'refused'] === $r);
    $line = implode("\n", preg_grep('/^Node report: /', $log));
    $t->check(
        "a fault in $where is logged with the operation, the node and the cause: $line",
        1 === preg_match('/the operation baseline of storage node [0-9,]+ failed: .*' . $table . '/', $line)
    );
    $t->check('and the line has nothing from the body', '' !== $line && false === strpos(implode("\n", $log), $secretName));
}
$log = FogTestHarness::errorLogOf(static function () use ($bl, $base) {
    $bl('B', 10, 60, $base);
    ownOne('A', ['op' => 'no such operation']);
});
$t->check('an operation that is refused on purpose writes no line: ' . json_encode($log), [] === preg_grep('/^Node report: /', $log));

$t->finish();
