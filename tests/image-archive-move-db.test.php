<?php
/**
 * The archive move through the real signed node report and Image Verify child.
 * Uses the pool rig's isolated database, filesystem and mount probes.
 */

use FOG\Managers\ImageArchiveManager;
use FOG\Items\User;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageMoveJob;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP archive move: FOG_TEST_DSN not set\n";
    exit(0);
}
[$pdo, $t, $work] = require __DIR__ . '/lib/pool-pass-rig.php';
NodeWrites::useForTest(null, false);
$pdo->exec("INSERT INTO users (uId, uName, uPass) VALUES (1, 'archive-operator', 'fixture')");
$operator = new User(1);
FogTestHarness::setStatic('FOGBase', 'FOGUser', $operator);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$GLOBALS['currentUser'] = $operator;
$world = new PoolWorld($pdo, $work);
$target = $world->node(1, 'own');
$world->node(2, 'other node');
$world->node(3, 'second record of the worker');
$source = $world->pool(5, 1, 'disabled source', true, false);
$elsewhere = $world->pool(6, 1, 'other pool');
$world->stored(6, 1, 5, 'archived', $source, 'shared');
$world->stored(7, 1, 5, 'archived', $source, 'shared');
$world->stored(8, 1, 6, 'archived', $elsewhere);
$world->record(11, 3, $source, $source, true, POOLS_DISK);
$world->copy(9, $source, 'shared');
$t->check('another image has a recipe using the same chunks',
    (new ImageArchiveStore($source, POOLS_SERVER))->ingest(PoolWorld::waiting(9), 20, 9));
$keys = [1 => nodeReportRigKey($world->dir, 'one.key'), 2 => nodeReportRigKey($world->dir, 'two.key')];
NodeIdentity::enroll([1, 3], $keys[1][1]);
NodeIdentity::enroll([2], $keys[2][1]);
$path = '/fog/service/nodereport.php';
$signed = static function (int $node, array $op) use ($keys, $path): array {
    return nodeReportRigRequest($keys[$node][0], $keys[$node][2], $path, ['ops' => [['op' => 'archiveMove'] + $op]], time());
};
$receive = static function (array $signed) use ($path): array {
    return NodeReportEndpoint::handle($signed[0], 'POST', $path, $signed[1], time());
};
$state = static function () use ($pdo): string {
    return (string)$pdo->query('SELECT imjState FROM imageMoveJobs WHERE imjImageID = 10')->fetchColumn();
};
$pools = static function () use ($pdo): array {
    return $pdo->query('SELECT iaGeneration, iaPathID FROM imageArchive ORDER BY iaGeneration')->fetchAll(\PDO::FETCH_KEY_PAIR);
};

try {
    ImageMoveJob::request(10, 1, 5, ImageMoveJob::ARCHIVES, 5);
    $t->check('refuse the same source and destination', false);
} catch (\RuntimeException $error) {
    $t->check('refuse the same source and destination', 409 === $error->getCode());
}
ImageMoveJob::request(10, 1, 0, ImageMoveJob::ARCHIVES, 5);
$view = ImageMoveJob::status(10);
$t->check('an old or silent node has a visible waiting reason and can be canceled', $view['canCancel']
    && false !== strpos($view['message'], 'Waiting for the storage node'));
try {
    ImageMoveJob::assertPoolNotMoving(1, 5, true);
    $t->check('a source pool cannot be removed during an archive move', false);
} catch (\RuntimeException $error) {
    $t->check('a source pool cannot be removed during an archive move', 409 === $error->getCode());
}
$own = ['kind' => 'take', 'nodes' => [1]];
[$code, $answer] = $receive($signed(2, $own));
$t->check('an unrelated signing key cannot take the job', 200 === $code && empty($answer['results'][0]['ok']));
$request = $signed(1, $own);
[$code, $answer] = $receive($request);
$assignment = $answer['results'][0]['work'];
$t->check('the owner gets one assigned generation', 200 === $code && 6 === $assignment['generation']);
[$code] = $receive($request);
$t->check('the same signed nonce cannot be replayed', 401 === $code);
$report = ['kind' => 'report', 'id' => $assignment['id'], 'revision' => $assignment['revision'], 'outcome' => 'new'];
[, $answer] = $receive($signed(2, $report));
$t->check('a different key cannot report for the job', empty($answer['results'][0]['ok']));
[, $answer] = $receive($signed(1, $report + ['poolID' => 6]));
$t->check('the node cannot provide a binding in its report', empty($answer['results'][0]['ok']));
[, $first] = $receive($signed(1, $report));
[, $repeat] = $receive($signed(1, $report));
$t->check('a signed retry of the same outcome is idempotent', !empty($first['results'][0]['ok']) && $first === $repeat);

$client = null;
$transport = new class {
    public bool $connected = true;
};
$client = new NodeReportClient([1, 3], [
    'keyFile' => static function () use ($keys): string { return $keys[1][0]; },
    'url' => static function (): string { return 'https://master.test/fog/service/nodereport.php'; },
    'pin' => static function (): string { return str_repeat('A', 43) . '='; },
    'post' => static function ($url, array $headers, string $body) use (&$client, $transport, $path): array {
        if (!$transport->connected) {
            return [0, ''];
        }
        $named = [];
        foreach ($headers as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $named[strtolower($name)] = $value;
        }
        NodeWrites::useForTest(null, false);
        try {
            [$code, $result] = NodeReportEndpoint::handle($named, 'POST', $path, $body, time());
            return [$code, (string)json_encode($result)];
        } finally {
            NodeWrites::useForTest($client, true);
        }
    },
]);
$pass = static function (int $count = 1) use ($client, $world): void {
    NodeWrites::useForTest($client, true);
    try {
        while ($count-- > 0) {
            $world->worker->step('_archiveMovePass', [$world->nodes[0], $world->nodes[2]], new ImageArchiveManager(),
                POOLS_SERVER, POOLS_UUID, ImageArchiveStore::localMachineId());
        }
    } finally {
        NodeWrites::useForTest(null, false);
    }
};
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 7, 21, 'queued')");
$pass();
$transport->connected = false;
$pass();
$world->worker = new PoolPassWorker();
$t->check('a node restart before reporting leaves the binding and both copies intact',
    [6 => 5, 7 => 5, 8 => 6] === array_map('intval', $pools()) && PoolWorld::isStored($source, 6) && PoolWorld::isStored($target, 6));
$transport->connected = true;
$pass(8);
$t->check('both generations copy while an open restore delays cutover', ImageMoveJob::STAGED === $state()
    && 5 === (int)$pools()[7] && PoolWorld::isStored($target, 7));

$pdo->prepare("INSERT INTO imageDeploySources (idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)"
    . " VALUES (6, 'task', 1, ?, '{}', 'ready')")->execute([$source]);
$pdo->exec('DELETE FROM imageRestore WHERE irID = 1');
$pass(2);
$t->check('a historical deployment keeps its source binding until it releases the hold',
    ImageMoveJob::STAGED === $state() && 5 === (int)$pools()[6]);

$pdo->exec("CREATE TRIGGER archive_move_rollback BEFORE UPDATE ON imageArchive FOR EACH ROW BEGIN"
    . " IF NEW.iaGeneration = 7 AND NEW.iaPathID IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'rollback fixture'; END IF; END");
$pdo->exec('DELETE FROM imageDeploySources WHERE idsOwnerID = 1');
$pass(5);
$t->check('a failure on the second binding rolls back the first binding and the phase',
    ImageMoveJob::STAGED === $state() && [6 => 5, 7 => 5, 8 => 6] === array_map('intval', $pools()));
$pdo->exec('DROP TRIGGER archive_move_rollback');
$pass();
$t->check('cutover uses NULL for the own store and leaves other pools alone', ImageMoveJob::SWITCHED === $state()
    && [6 => null, 7 => null, 8 => 6] === $pools() && PoolWorld::isStored($source, 6));

$recipe = $target . '/.chunks/' . POOLS_SERVER . '/archive/10/6/d1p1.img.idx';
$chunks = iterator_to_array(ImageArchiveStore::recipeChunks($recipe));
$sha = $chunks[0][2];
$chunk = $target . '/.chunks/' . POOLS_SERVER . '/store/' . substr($sha, 0, 2) . '/' . substr($sha, 2, 2) . '/' . $sha;
rename($chunk, $chunk . '.test');
$pass(2);
$t->check('a target that loses data after cutover cannot retire its source', ImageMoveJob::FAILED === $state()
    && PoolWorld::isStored($source, 6));
rename($chunk . '.test', $chunk);
ImageMoveJob::retry(10);
$pass(6);
$t->check('retry retires the moved recipes and leaves the other pool and shared source recipe', '' === $state()
    && !ImageArchiveStore::recipeExists($source, POOLS_SERVER, 10, 6)
    && !ImageArchiveStore::recipeExists($source, POOLS_SERVER, 10, 7)
    && PoolWorld::isStored($elsewhere, 8) && ImageArchiveStore::recipeExists($source, POOLS_SERVER, 20, 9));

$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (2, 10, 7, 21, 'queued')");
$world->passes(5);
$t->check('native restore reads the new binding after the real move and source retirement',
    'done' === $pdo->query('SELECT irState FROM imageRestore WHERE irID = 2')->fetchColumn()
    && str_repeat(hash('sha256', 'generation 7', true), 3000) === @file_get_contents($target . '/path21/d1p1.img'));

ImageMoveJob::request(10, 1, 6, ImageMoveJob::ARCHIVES, 0);
$pass(2);
ImageMoveJob::cancel(10);
$pass(8);
$t->check('cancel removes only the unused destination recipe and retains the binding', '' === $state()
    && null === $pools()[6] && PoolWorld::isStored($target, 6)
    && !ImageArchiveStore::recipeExists($elsewhere, POOLS_SERVER, 10, 6) && PoolWorld::isStored($elsewhere, 8));
$t->finish();
