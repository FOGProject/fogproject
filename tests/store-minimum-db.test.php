<?php
/**
 * One minimum of free space for all storage pools of an image store (#4248).
 *
 * THE RISK. Two storage nodes lead to one disk. With a minimum on one of them
 * only, a capture through the other one fills the disk. And a user who sees one
 * of the two nodes must not change the minimum of the other one.
 *
 * The real StoragePools, ImageStores, StoreAttachments and the two pages run
 * against a real database. It checks that:
 *  - a change of one pool, or of the store, reaches each attached pool, and no
 *    pool of another store or of a folder that is not attached;
 *  - the largest minimum wins when a folder joins a store, and in the next pass
 *    after an update;
 *  - two changes at once end with one value on all pools;
 *  - a user who cannot see each node of the store gets a 403 from the pool and
 *    from the store, on the page and in the class that the API calls, and can
 *    send the value that it has already;
 *  - a node that is gone counts for nothing.
 *
 * FOG_TEST_SERIAL: a second process must wait for a lock while this one polls for it; CPU load from tests beside it makes the timing flaky.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-minimum-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store minimum DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\User;
use FOG\Service\NodeWrites;
use FOG\Util\ImageStores;
use FOG\Util\StoragePools;
use FOG\Util\StoreAttachments;
use FOG\Util\StoreMinimum;

/** The pools: two of store 5, one of store 6, and one with no store. */
const ONE = 1;
const TWO = 2;
const OTHER_STORE = 3;
const NO_STORE = 4;
const STORE = 5;
const HIDDEN_TEXT = 'This image store is also used by storage nodes that you cannot see. Ask an administrator to change its minimum of free space.';

// A change in a second process: --change <database> <pool or store> <bytes>.
if ('--change' === ($argv[1] ?? '')) {
    FogTestHarness::boot('store-minimum-db');
    efdBind(efdConnect($argv[2]), $argv[2]);
    NodeWrites::useForTest(null, false);
    try {
        'store' === $argv[3] ? ImageStores::edit(STORE, ['minFree' => (int)$argv[4]]) : StoragePools::edit(2, TWO, ['minFree' => (int)$argv[4]]);
        fwrite(STDOUT, "saved\n");
    } catch (\Exception $e) {
        fwrite(STDOUT, 'refused ' . $e->getCode() . ' ' . $e->getMessage() . "\n");
    }
    FogTestHarness::markVerdict();
    exit(0);
}

$pdo = efdBoot('store_minimum');
$pdo->exec("SET SESSION sql_mode = ''");
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
NodeWrites::useForTest(null, false);
$t = new FogChecks();
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got) . ', want ' . json_encode($want)), $want === $got);
};
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");

/** @var int[] $hidden */
$hidden = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hidden) {
    if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], $hidden, true)) {
        $arguments['allowed'] = false;
    }
});
/** Signs in user 2, who cannot see some nodes, or user 1 with full access. */
$signIn = static function (?array $perms = null, int ...$nodes) use (&$hidden): void {
    $hidden = $nodes;
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
};
$editor = ['storagenode.view', 'storagenode.edit'];

/** Nodes 1 and 2 lead to store 5. Each pool has the minimum that is given. */
$reset = static function (int ...$minimums) use ($pdo, $signIn): void {
    foreach (['nfsGroupMembers', 'storageNodePaths', 'imageStores', 'imageStorePlaces', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([1, 2, 3] as $id) {
        $pdo->exec('INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsEnabled`, `ngmRootPath`, `ngmFTPPath`, `ngmSnapinPath`,'
            . " `ngmSSLPath`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES ($id, 'node$id', 1, '1', '/own', '/own', '/s', '/s', '192.0.2.$id', 'u', 'p')");
    }
    $pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (5, '', REPEAT('5', 32), NOW()), (6, '', REPEAT('6', 32), NOW())");
    $pool = $pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpMinFree`) VALUES (?, ?, ?, ?, ?)');
    $place = $pdo->prepare('INSERT INTO `imageStorePlaces` (`ispID`, `ispNodeID`, `ispPath`, `ispPathDigest`, `ispStoreID`, `ispCheckedTime`, `ispAttachedStoreID`)'
        . ' VALUES (?, ?, ?, ?, ?, NOW(), ?)');
    foreach ([
        // The record and the pool spell this folder in two ways.
        ONE => [1, '/images', '/images/', 5], TWO => [2, '/mnt/nas', '/mnt//nas', 5],
        OTHER_STORE => [3, '/images', '/images', 6], NO_STORE => [1, '/apart', '/apart', null]
    ] as $id => list($nodeID, $path, $ftp, $storeID)) {
        $pool->execute([$id, $nodeID, $path, $ftp, $minimums[$id - 1]]);
        $place->execute([$id, $nodeID, $path, hash('sha256', $path), str_repeat((string)($storeID ?? 5), 32), $storeID]);
    }
    $signIn();
};
/** The minimum of each pool. */
$minimums = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT `snpMinFree` FROM `storageNodePaths` ORDER BY `snpID`')->fetchAll(\PDO::FETCH_COLUMN));
};
/** The audit rows since the last $reset(). */
$audits = static function () use ($pdo): array {
    return $pdo->query("SELECT CONCAT_WS('|', `alType`, `alSubjectID`, `alText`) FROM `auditLog` ORDER BY `alID`")->fetchAll(\PDO::FETCH_COLUMN);
};
/** 'saved', or [the code, the text] of the refusal. */
$try = static function (callable $work) {
    try {
        $work();
    } catch (\Exception $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return 'saved';
};
$pool = static function (int $nodeID, int $poolID, int $bytes) use ($try) {
    return $try(static function () use ($nodeID, $poolID, $bytes): void {
        StoragePools::edit($nodeID, $poolID, ['minFree' => $bytes]);
    });
};
$store = static function (int $bytes) use ($try) {
    return $try(static function () use ($bytes): void {
        ImageStores::edit(STORE, ['minFree' => $bytes]);
    });
};
/** A post of a page: [the status, the error]. */
$post = static function (string $node, string $method, array $fields): array {
    efdRequest($node, '', $fields);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $page = 'imagestores' === $node ? new class extends \FOG\Pages\ImageStoreManagement {
        use EfdPageStub;
    } : new class extends \FOG\Pages\StorageNodeManagement {
        use EfdPageStub;
    };
    ob_start();
    try {
        $page->$method();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body['error'] ?? null];
    } finally {
        ob_end_clean();
    }
    return [0, null];
};

// ---- one change reaches each pool of the store ------------------------------------
$reset(7, 7, 7, 7);
$is('the minimum of one pool: saved', 'saved', $pool(1, ONE, 20));
$is('both pools of the store have it, and no other one', [20, 20, 7, 7], $minimums());
$is('with one audit row that says so', ['storagenode.pool.changed|1|pool 1: minFree 7 -> 20, minFree for each pool of image store 5'], $audits());
$is('back down', ['saved', [5, 5, 7, 7]], [$pool(2, TWO, 5), $minimums()]);
$is('the minimum of the store: saved on each pool', ['saved', [30, 30, 7, 7]], [$store(30), $minimums()]);
$is('with its audit row', 'imagestore.minimum|1|image store 5: minFree 5 -> 30', $audits()[2] ?? null);
$is('the same value again writes nothing', ['saved', 'saved', 3], [$store(30), $pool(1, ONE, 30), count($audits())]);
$is('a pool with no store changes alone', ['saved', [30, 30, 7, 9]], [$pool(1, NO_STORE, 9), $minimums()]);
$is('another change of a pool goes nowhere else', ['saved', [0, 1]], [$try(static function (): void {
    StoragePools::edit(1, ONE, ['enabled' => false]);
}), array_map('intval', $pdo->query('SELECT `snpEnabled` FROM `storageNodePaths` WHERE `snpID` < 3 ORDER BY `snpID`')->fetchAll(\PDO::FETCH_COLUMN))]);

// ---- the largest one wins ---------------------------------------------------------
$attachBeside = new \ReflectionMethod(StoreAttachments::class, '_attachBeside');
if (PHP_VERSION_ID < 80100) {
    $attachBeside->setAccessible(true);
}
foreach (['the store has more' => [40, 40, 7, 3], 'the new folder has more' => [3, 3, 7, 40]] as $label => $values) {
    $reset(...$values);
    $attachBeside->invoke(null, ['ispID' => 4, 'node' => 1, 'path' => '/apart', 'id' => str_repeat('5', 32)], ['ispID' => 2]);
    $is("$label: each pool of the store has the largest one after an attach", [40, 40, 7, 40], $minimums());
}
$is('with a row for each pool that changed', [
    'storagenode.pool.changed|1|pool 1: minFree 3 -> 40, the largest of image store 5', 'storagenode.pool.changed|2|pool 2: minFree 3 -> 40, the largest of image store 5'
], $audits());
$reset(3, 40, 7, 9);
StoreMinimum::alignAll();
$is('after an update, the pass brings the old pools together', [40, 40, 7, 9], $minimums());
$is('the next pass writes nothing', 1, (static function () use ($audits): int {
    StoreMinimum::alignAll();
    return count($audits());
})());
$reset(3, 40, 7, 9);
$reset(3, 40, 7, 9);
$is('before that pass, the largest one again reaches each pool: the store', ['saved', [40, 40, 7, 9]], [$store(40), $minimums()]);
$reset(3, 40, 7, 9);
$is('and a pool', ['saved', [40, 40, 7, 9]], [$pool(1, ONE, 40), $minimums()]);
$reset(3, 40, 7, 9);
$is('before that pass the store shows the largest one', 40, ImageStores::one(STORE)['minFree']);

// ---- who may ----------------------------------------------------------------------
$refused = [403, HIDDEN_TEXT];
$reset(7, 7, 7, 7);
$signIn($editor, 2);
$is('a user who cannot see node 2: the pool of node 1 is refused', $refused, $pool(1, ONE, 20));
$is('the store too', $refused, $store(20));
$is('and with a name in the same change, the name is not saved', [$refused, ''], [$try(static function (): void {
    ImageStores::edit(STORE, ['name' => 'mine', 'minFree' => 20]);
}), (string)$pdo->query('SELECT `istName` FROM `imageStores` WHERE `istID` = 5')->fetchColumn()]);
$is('the page of the node', $refused, $post('storagenode', 'pooleditPost', ['pool' => '1', 'minfree' => '20', 'unit' => 'GB']));
$is('the page of the image stores', $refused, $post('imagestores', 'renamePost', ['id' => '5', 'minfree' => '20', 'unit' => 'GB']));
$is('nothing changed', [7, 7, 7, 7], $minimums());
$t->check('and no row says that it did', [] === preg_grep('/^(imagestore|storagenode\.pool)/', $audits()));
$is('the value that it has is accepted', ['saved', 'saved'], [$pool(1, ONE, 7), $store(7)]);
$is('a pool of a store with only that node is not limited', ['saved', [7, 7, 20, 7]], [$pool(3, OTHER_STORE, 20), $minimums()]);
$signIn($editor);
$is('control: a user who sees both nodes may', ['saved', [21, 21, 20, 7]], [$pool(1, ONE, 21), $minimums()]);
$signIn(['storagenode.edit']);
$is('with the right to edit alone too, as for a pool before', ['saved', [22, 22, 20, 7]], [$pool(1, ONE, 22), $minimums()]);
$signIn();
$is('full access is not limited', ['saved', [23, 23, 20, 7]], [$store(23), $minimums()]);

$reset(7, 7, 7, 7);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2');
$pdo->exec('UPDATE `storageNodePaths` SET `snpMinFree` = 99 WHERE `snpID` = 2');
$signIn($editor, 2);
$is('a node that is gone keeps nobody from a change, and its value does not count', [7, 'saved'], [ImageStores::one(STORE)['minFree'], $store(20)]);
$reset(7, 7, 7, 7);
$pdo->exec('DELETE FROM `storageNodePaths` WHERE `snpID` < 3');
$is('a store with no pool: no minimum, and a new one is refused', [0, 400, 'saved'], [ImageStores::one(STORE)['minFree'], ((array)$store(20))[0], $store(0)]);

// ---- two at once --------------------------------------------------------------------
$holder = efdConnect($database);
foreach (['pool', 'store'] as $what) {
    $reset(7, 7, 7, 7);
    // This process changes one pool of the store, and has not committed yet.
    $holder->beginTransaction();
    $holder->query('SELECT `istID` FROM `imageStores` WHERE `istID` = 5 FOR UPDATE')->fetchAll();
    $holder->exec('UPDATE `storageNodePaths` SET `snpMinFree` = 50 WHERE `snpID` < 3');
    $pipes = [];
    $child = proc_open([PHP_BINARY, __FILE__, '--change', $database, $what, '60'], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $isWaiting = false;
    for ($i = 0; $i < 500 && !$isWaiting; $i++) {
        usleep(20000);
        $isWaiting = 0 < (int)$pdo->query(
            'SELECT COUNT(*) FROM `information_schema`.`PROCESSLIST` WHERE `DB` = DATABASE() AND `ID` <> CONNECTION_ID()'
            . " AND `INFO` LIKE '%imageStores%FOR UPDATE'"
        )->fetchAll(\PDO::FETCH_COLUMN)[0];
    }
    $t->check("a change of the $what waits for the store before it touches a pool", $isWaiting);
    $holder->commit();
    $answer = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    proc_close($child);
    $is("two changes at once ($what): the last one is on all pools", ['saved', [60, 60, 7, 7]], [$answer, $minimums()]);
    $t->check('and its audit row has the value of the first one: ' . json_encode($audits()), false !== strpos($audits()[0] ?? '', 'minFree 50 -> 60'));
}
$t->finish();
