<?php
/**
 * The older generations of an image in a storage pool (#3999).
 *
 * The image service claims the archive folder of a pool, stores the waiting
 * copies there and records their checksums. A pool is used only while its
 * recorded disk is mounted: a disk that went away must never look like "the
 * files are gone". What the sweep deletes is in
 * image-archive-pool-sweep-db.test.php.
 *
 * This drives the real _archivePass() and _deploymentPass() of ImageVerify,
 * with the doubles of tests/lib/pool-pass-rig.php. The transport to the main
 * server gives each report to the real NodeReportEndpoint in this process.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its database is per run: nodeReportRigOpen() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-archive-pools-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Managers\ImageManifestFileManager;
use FOG\Net\NodeIdentity;
use FOG\Net\NodeReportEndpoint;
use FOG\Service\ApiArchiveWrites;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\StoragePaths;

[$pdo, $t, $work, $before] = require __DIR__ . '/lib/pool-pass-rig.php';
$stubs = PoolPassWorker::$stubs;
$manifest = static function (int $id): array {
    return array_keys((new ImageManifestFileManager())->forGeneration(10, $id));
};
// Each store keeps the generations of every store of its nodes, so a new one
// anywhere gives each of them one more sweep.
$ofPools = static function (array $children): array {
    return array_values(array_filter($children, static function (array $child): bool {
        return 'archive-sweep' !== $child[2];
    }));
};
$modes = static function (array $children): array {
    return array_map(static function (array $child): array {
        return [$child[0], basename($child[1]), $child[2]];
    }, $children);
};

// ---- 1. A waiting copy of a pool becomes an archived generation. -----------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$w->stored(1, 1, null, 'archived', $own);
$other = $w->pool(6, 1, 'other');
$w->stored(2, 1, 6, 'archived', $other);
$w->passes(3);
$trees = [PoolWorld::tree($own), PoolWorld::tree($other)];
$pool = $w->pool(5, 1, 'pool five', false);
$w->row(7, 1, 5, 'pending', $pool);
$children = $w->passes(6);
$t->check('a pool is claimed and its copy ingested, each with the UUID of the pool; got ' . json_encode($children), [
    [POOLS_DISK, $pool, 'archive-claim', POOLS_SERVER, POOLS_UUID],
    [POOLS_DISK, $pool, 'archive-ingest', POOLS_SERVER, POOLS_UUID, PoolWorld::waiting(7), '10', '7']
] === $ofPools($children));
$t->check('and then it gets one sweep, that keeps every generation of the node', [
    [POOLS_DISK, $pool, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '10/1', '10/2', '10/7', '--delete-pending']
] === array_values(array_filter($children, static function (array $child) use ($pool): bool {
    return [$pool, 'archive-sweep'] === [$child[1], $child[2]];
})));
$t->check('the row is archived, with its size', 'archived' === $w->states()[7]
    && (int)$pdo->query('SELECT iaBytes FROM imageArchive WHERE iaID = 7')->fetchColumn() > 0);
$t->check('its chunks and its recipe are in the pool, whose path has a space', PoolWorld::isStored($pool, 7));
$t->check('no other store changed', $trees === [PoolWorld::tree($own), PoolWorld::tree($other)]);
$t->check('its checksums are recorded', ['d1.mbr', 'd1p1.img'] === $manifest(7));
$t->check('the log names the generation and the pool', 1 === PoolWorld::logged('Archived generation 7 of image ID 10 on ' . $pool));
$t->check('the statistics of each store come with its sweep, in the row of its pool',
    [0, 5, 6] === array_map('intval', $pdo->query('SELECT iasStoreID FROM imageArchiveStats ORDER BY iasStoreID')->fetchAll(\PDO::FETCH_COLUMN)));

// ---- 2. The rows that must go, and the copies of the rows that stay. -------
$pdo->exec("UPDATE imageArchive SET iaState = 'deleting' WHERE iaID = 7");
$w->row(8, 1, 5, 'deleting', $pool);
// The sweep of a node folder leaves this copy alone and drops its row.
$w->row(9, 1, 5, 'deleting', $pool);
mkdir($pool . '/' . PoolWorld::waiting(9) . '/path20.movetmp.img20.gen3');
$w->row(11, 1, 5, 'deleting');
(new ImageManifestFileManager())->replace(10, 11, ['d1.mbr' => ['size' => 1, 'sha256' => str_repeat('a', 64)]]);
// The child stored it, and could not delete the copy.
$w->stored(12, 1, 5, 'pending', $pool);
$pdo->exec("UPDATE imageArchive SET iaPendingPath = '" . PoolWorld::waiting(12) . "' WHERE iaID = 12");
$w->copy(12, $pool);
$w->passes(1);
$t->check('a deleting row with no files goes at once, with its checksums', !isset($w->states()[11]) && [] === $manifest(11));
$listed = $w->worker->toDelete($pool);
sort($listed);
$waiting = array_map([PoolWorld::class, 'waiting'], [12, 8]);
$t->check('the copies that must go are listed for the sweep; got ' . json_encode($listed), $waiting === $listed);
$w->passes(4);
$t->check('a deleting row goes after its files: a recipe and a copy. The row of a copy that must stay goes too; got '
    . json_encode($w->states()), [1 => 'archived', 2 => 'archived', 12 => 'archived'] === $w->states());
$t->check('the copy with a kept copy of another image stays, and the others go', [false, true, false] === array_map(
    static function (int $id) use ($pool): bool {
        return is_dir($pool . '/' . PoolWorld::waiting($id));
    },
    [8, 9, 12]
));

// ---- 3. A pool that cannot be used: no file and no row changes. ------------
$swap = static function (string $root): void {
    rename($root, $root . '.disk');
};
foreach ([
    'an unmounted pool' => [static function (string $root) use ($swap): void {
        $swap($root);
        mkdir($root);
        file_put_contents($root . '.uuid', "ffff-0000\n");
    }, ''],
    'a pool whose folder is gone' => [$swap, ''],
    'a pool with no UUID on its disk' => [static function (string $root): void {
        unlink($root . '.uuid');
    }, ''],
    'a pool with another UUID' => [static function (string $root): void {
        file_put_contents($root . '.uuid', "ffff-0000\n");
    }, ''],
    'a pool with no recorded UUID' => [static function () use ($pdo): void {
        $pdo->exec('UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = 5');
    }, ''],
    'a pool that is a link' => [static function (string $root) use ($swap): void {
        $swap($root);
        symlink($root . '.disk', $root);
    }, ''],
    'a pool that another machine owns' => [static function (string $root) use (&$w): void {
        $w->claim($root, 'machine-2');
    }, 'Archive folder claimed by another FOG server ('],
] as $label => [$break, $reason]) {
    $w = new PoolWorld($pdo, $work);
    $w->node(1, 'own');
    $pool = $w->pool(5, 1, 'pool');
    $w->row(1, 1, 5, 'pending', $pool);
    $w->row(2, 1, 5, 'pending');
    $w->row(3, 1, 5, 'deleting');
    $w->row(4, 1, 5, 'broken', $pool);
    $break($pool);
    $was = [PoolWorld::tree($w->dir), $w->database()];
    $children = $w->passes(2);
    $t->check("$label: no child, no file change and no row change; got " . json_encode($modes($children)),
        [] === $children && $was === [PoolWorld::tree($w->dir), $w->database()]);
    $t->check("$label: the log says once that the pool waits; got " . json_encode(PoolWorld::lines()),
        1 === PoolWorld::logged("The archive step of the storage pool $pool (ID 5) waits: " . $reason) && 1 === count(PoolWorld::lines()));
    $w->worker->anHourLater();
    $w->passes(2);
    $t->check("$label: and once again an hour later", 2 === PoolWorld::logged('waits: '));
    if (is_dir($pool . '.disk')) {
        is_link($pool) ? unlink($pool) : @rmdir($pool);
        rename($pool . '.disk', $pool);
    }
    file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
    $w->claim($pool);
    $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = '" . POOLS_DISK . "' WHERE snpID = 5");
    $w->passes(4);
    $t->check("$label: with the pool back the pass settles each row; got " . json_encode($w->states()),
        [1 => 'archived', 2 => 'broken', 4 => 'archived'] === $w->states());
}

// ---- 4. The disk goes away between two looks of one turn. ------------------
$lose = static function (string $root): void {
    // What was below the root is not there any more, and the disk is another.
    foreach (['pending', 'archive', 'store'] as $name) {
        $folder = $root . '/.chunks/' . POOLS_SERVER . '/' . $name;
        if (is_dir($folder)) {
            rename($folder, "$root.$name");
            mkdir($folder);
        }
    }
    file_put_contents($root . '.uuid', "ffff-0000\n");
};
$return = static function (string $root): void {
    foreach (['pending', 'archive', 'store'] as $name) {
        $folder = $root . '/.chunks/' . POOLS_SERVER . '/' . $name;
        if (is_dir("$root.$name")) {
            exec('rm -rf ' . escapeshellarg($folder));
            rename("$root.$name", $folder);
        }
    }
    file_put_contents($root . '.uuid', POOLS_DISK . "\n");
};
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->row(1, 1, 5, 'pending', $pool);
$w->stored(2, 1, 5, 'deleting', $pool);
$w->stored(3, 1, 5, 'archived', $pool);
$was = $w->database();
PoolPassWorker::$between = static function () use ($lose, $pool): void {
    $lose($pool);
};
$t->check('the disk goes away during the turn: no child starts', [] === $w->passes());
$t->check('the hook ran', null === PoolPassWorker::$between);
$t->check('the pending row is not broken, the deleting row is not dropped, and no checksums are missing for good; got '
    . json_encode($w->states()), $was === $w->database());
$return($pool);
$w->passes(3);
$t->check('with the disk back the copy is archived and the checksums are recorded; got ' . json_encode($w->states()),
    [1 => 'archived', 3 => 'archived'] === $w->states() && [] !== $manifest(3));

$w->row(4, 1, 5, 'pending', $pool);
PoolPassWorker::$between = static function () use ($pdo, $pool): void {
    exec('rm -rf ' . escapeshellarg($pool . '/' . PoolWorld::waiting(4)));
    $pdo->exec('DELETE FROM storageNodePaths WHERE snpID = 5');
};
$w->passes(2);
$t->check('a pool that is removed during the turn: the row stays pending', 'pending' === $w->states()[4]);
$w->record(5, 1, $pool, $pool, true, POOLS_DISK);
$w->passes();
$t->check('with the pool there, a copy that is gone is broken', 'broken' === $w->states()[4]);
$refused = '';
try {
    StoragePaths::removePool(1, 5);
} catch (\RuntimeException $error) {
    $refused = $error->getMessage();
}
$t->check('a pool with generations cannot be removed; got ' . $refused, 'An archived generation is using this storage pool' === $refused);

// The disk goes away after the last look of the service, and a child dies.
$w->row(5, 1, 5, 'pending', $pool);
$before("echo ffff-0000 > '$pool.uuid'");
$tree = PoolWorld::tree($pool);
$t->check('a child on another disk was started', [[POOLS_DISK, 'pool', 'archive-ingest']] === $modes($w->passes()));
$t->check('it changes no file, and the log has its reason', $tree === PoolWorld::tree($pool)
    && 1 === PoolWorld::logged('The filesystem of the storage pool is not the recorded one: ' . $pool));
file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
// The kernel ends a child that writes a file past the limit: the small file is
// stored by then, the large one is not.
$chunks = static function () use ($pool): int {
    return count((array)glob($pool . '/.chunks/' . POOLS_SERVER . '/store/*/*/*'));
};
$stored = $chunks();
$before('ulimit -c 0; ulimit -f 20', 'archive-ingest');
$w->passes(2);
$t->check('a child that dies half way leaves the row and the copy; got ' . ($chunks() - $stored) . ' new chunks',
    $chunks() > $stored && null === ImageArchiveStore::readDone($pool, POOLS_SERVER, 10, 5)
    && 'pending' === $w->states()[5] && is_dir($pool . '/' . PoolWorld::waiting(5)));
$w->passes(3);
$t->check('and a next pass stores the copy', 'archived' === $w->states()[5] && PoolWorld::isStored($pool, 5));

// ---- 5. The child refuses each mode on another disk. -----------------------
$classFile = (string)(new \ReflectionClass(ImageChunker::class))->getFileName();
$child = static function (string $root, array $args, array $env) use ($classFile, $stubs): array {
    $process = proc_open(
        array_merge([PHP_BINARY, dirname(__DIR__) . '/packages/service/lib/chunk-index.php', $classFile, $root], $args),
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env + ['PATH' => $stubs . ':/usr/local/bin:/usr/bin:/bin', 'LANG' => 'C']
    );
    $said = (string)stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    return [proc_close($process), $said];
};
$pool = $w->pool(8, 1, "pool \u{e9}8", false);
$w->copy(30, $pool);
mkdir($pool . '/img');
file_put_contents($pool . '/img/d1p1.img', 'index me');
$tree = PoolWorld::tree($pool);
$common = [POOLS_SERVER, POOLS_UUID];
$commands = [
    ['sweep'],
    ['index', 'img', 'd1p1.img'],
    ['index-checked', 'img', 'd1p1.img'],
    array_merge(['archive-claim'], $common),
    array_merge(['archive-ingest'], $common, [PoolWorld::waiting(30), '10', '30']),
    array_merge(['archive-sweep'], $common, ['--keep', '--delete-pending', PoolWorld::waiting(30)]),
    array_merge(['archive-restore'], $common, ['10', '30', '1', '8']),
    array_merge(['archive-place'], $common, ['1', 'path20', '8']),
    array_merge(['archive-deploy-prepare'], $common, ['10', '30', '1']),
    array_merge(['archive-deploy-drop'], $common, ['1'])
];
foreach ($commands as $command) {
    [$status, $said] = $child($pool, $command, ['FOG_POOL_UUID' => 'ffff-0000']);
    $t->check($command[0] . ' is refused on another disk, with status 1; got ' . $status . ' ' . trim($said), 1 === $status
        && "The filesystem of the storage pool is not the recorded one: $pool\n" === $said && $tree === PoolWorld::tree($pool));
}
$t->check('the right UUID, in capitals, is not refused', [0, ''] === $child($pool, $commands[4], ['FOG_POOL_UUID' => strtoupper(POOLS_DISK)])
    && PoolWorld::isStored($pool, 30));
// Mounts on top of each other: findmnt has a line for each, the hidden one first.
foreach ([
    'no UUID on top of the disk' => [POOLS_DISK . "\n\n", 1], 'no UUID below the disk' => ["\n" . POOLS_DISK . "\n", 1],
    'another disk on top' => [POOLS_DISK . "\nffff-0000\n", 1], 'the disk twice' => [str_repeat(POOLS_DISK . "\n", 2), 0]
] as $what => [$lines, $want]) {
    file_put_contents($pool . '.uuid', $lines);
    [$status, $said] = $child($pool, $commands[3], ['FOG_POOL_UUID' => POOLS_DISK]);
    $t->check("$what: the child ends with $want; got $status " . trim($said), $want === $status);
    $uuid = StoragePaths::filesystemUuid($pool);
    $t->check("$what: the check of the pool itself follows the same rule: " . json_encode($uuid), (0 === $want ? POOLS_DISK : null) === $uuid);
}
unlink($pool . '.uuid');
$t->check('a disk that gives no UUID is refused', 1 === $child($pool, $commands[3], ['FOG_POOL_UUID' => POOLS_DISK])[0]);
@unlink($stubs . '/asked');
$t->check('with no variable the child does not ask: a claim and an index work', 0 === $child($pool, $commands[3], [])[0]
    && 0 === $child($pool, $commands[1], [])[0] && !file_exists($stubs . '/asked')
    && is_file($pool . '/.chunks/index/img/d1p1.img.idx'));

// ---- 6. The pool record of the node's own folder. --------------------------
foreach ([
    'a pool record with a UUID' => [POOLS_DISK, true, false, false],
    'a disabled pool record' => [POOLS_DISK, false, false, false],
    'a pool record with no UUID' => [null, true, false, false],
    'a pool record with another root path' => [POOLS_DISK, true, true, false],
    'a pool record of a NAS node' => [null, true, false, true]
] as $label => [$uuid, $isEnabled, $isElsewhere, $isNas]) {
    $w = new PoolWorld($pdo, $work);
    $own = $w->node(1, 'images', false, $isNas);
    $w->record(4, 1, $isElsewhere ? '/elsewhere' : $own, $own . '/', $isEnabled, $uuid);
    $w->row(1, 1, 4, 'pending', $own);
    $w->row(2, 1, null, 'pending', $own);
    $children = $w->passes(4);
    $t->check("$label: the own folder gets its claim, both copies and its sweep, and none has a UUID; got " . json_encode($modes($children)), [
        ['none', 'images', 'archive-claim'],
        ['none', 'images', 'archive-ingest'],
        ['none', 'images', 'archive-ingest'],
        ['none', 'images', 'archive-sweep']
    ] === $modes($children));
    $t->check("$label: both generations are archived", [1 => 'archived', 2 => 'archived'] === $w->states()
        && PoolWorld::isStored($own, 1) && PoolWorld::isStored($own, 2) && [] !== $manifest(1));
    $pdo->exec("UPDATE imageArchive SET iaState = 'deleting' WHERE iaID = 1");
    $children = $w->passes(2);
    $t->check("$label: a deleting generation goes with the sweep, and then its row; got " . json_encode($modes($children)),
        [['none', 'images', 'archive-sweep']] === $modes($children) && [2 => 'archived'] === $w->states()
        && !ImageArchiveStore::recipeExists($own, POOLS_SERVER, 10, 1));
    $t->check("$label: nothing waits", 0 === PoolWorld::logged('waits: '));
}

// ---- 7. Each pool record is in exactly one store. --------------------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'a-own');
$two = $w->node(2, 'b-own');
$nas = $w->node(3, 'c-nas', true, true);
$w->record(4, 1, $own, $own, true, POOLS_DISK);
$w->record(5, 1, '/elsewhere', $own . '/', false, null);
$extra = $w->pool(6, 1, 'd-extra');
$off = $w->pool(7, 1, 'e-off', true, false);
$w->record(8, 1, $w->dir . '/f-no-uuid', $w->dir . '/f-no-uuid', true, null);
$w->record(9, 3, $nas, $nas, true, null);
$w->record(10, 3, $w->dir . '/g-nas-other', $w->dir . '/g-nas-other', true, null);
$w->pool(11, 2, 'd-extra');
// Node 2 has a pool in the own folder of node 1.
$w->record(12, 2, $own, $own, true, POOLS_DISK);
file_put_contents($own . '.uuid', POOLS_DISK . "\n");
$pools = StoragePaths::archivePools([1, 2, 3]);
$t->check('own folders and extra pools are told apart; got ' . json_encode($pools), [
    'own' => [1 => [4, 5], 3 => [9]],
    'extra' => [$extra => [6 => 1, 11 => 2], $off => [7 => 1], $w->dir . '/f-no-uuid' => [8 => 1], $own => [12 => 2]]
] == $pools);
$t->check('no node has no pool', ['own' => [], 'extra' => []] === StoragePaths::archivePools([]));
foreach ([4 => 1, 5 => 1, 9 => 3, 6 => 1, 7 => 1, 11 => 2, 12 => 2] as $id => $nodeID) {
    $store = StoragePaths::archiveStore($nodeID, $id, true, true);
    $isOwn = in_array($id, $pools['own'][$nodeID] ?? [], true);
    $t->check("archiveStore() agrees about pool $id", $isOwn
        ? [null, null] === [$store['poolID'], $store['uuid']]
        : [$id, POOLS_DISK] === [$store['poolID'], $store['uuid']]);
}
$stores = $w->worker->stores($w->nodes);
$t->check('the service has one store for each root, and the shared root of nodes 1 and 2 twice; got ' . json_encode($stores), [
    [$own, [0, 4, 5]], [$own, [12]], [$two, [0]], [$nas, [0, 9]], [$extra, [6, 11]], [$off, [7]], [$w->dir . '/f-no-uuid', [8]]
] === $stores);
$ids = array_filter(array_merge(...array_column($stores, 1)));
sort($ids);
$t->check('each record is in one store, but the one of the NAS node that no store can use', [4, 5, 6, 7, 8, 9, 11, 12] === $ids);
$w->row(1, 1, 4, 'pending', $own);
$w->row(2, 2, 12, 'pending', $own);
$w->row(3, 1, 6, 'pending', $extra);
$w->row(4, 2, 11, 'pending', $extra);
$children = $w->passes(8);
$t->check('a root that is the own folder of one node and the pool of another gets the work of both; got ' . json_encode($modes($children)),
    [1 => 'archived', 2 => 'archived', 3 => 'archived', 4 => 'archived'] === $w->states()
    && in_array(['none', $own, '10', '1'], array_map(static function (array $c): array {
        return [$c[0], $c[1], $c[6] ?? '', $c[7] ?? ''];
    }, $children), true)
    && in_array([POOLS_DISK, $own, '10', '2'], array_map(static function (array $c): array {
        return [$c[0], $c[1], $c[6] ?? '', $c[7] ?? ''];
    }, $children), true));

// ---- 8. A disabled pool finishes work that has started, and starts none. ---
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool', false, false);
$tree = PoolWorld::tree($pool);
$t->check('a disabled pool with no work is not claimed', [] === $w->passes(2) && $tree === PoolWorld::tree($pool));
unlink($pool . '/.mntcheck');
$t->check('and nothing is logged about it, also with no mount marker', [] === $w->passes(2) && [] === PoolWorld::lines());
touch($pool . '/.mntcheck');
$w->row(1, 1, 5, 'pending', $pool);
$t->check('a copy that waits in it is stored, and the pool is swept', [
    [POOLS_DISK, 'pool', 'archive-claim'], [POOLS_DISK, 'pool', 'archive-ingest'], [POOLS_DISK, 'pool', 'archive-sweep']
] === $modes($w->passes(4)) && [1 => 'archived'] === $w->states());
$pool = $w->pool(6, 1, 'enabled', false);
$t->check('an enabled pool with no work is claimed', [[POOLS_DISK, 'enabled', 'archive-claim']] === $modes($w->passes(2)));
unlink($pool . '/.mntcheck');
unlink($pool . '/.chunks/' . POOLS_SERVER . '/owner');
$t->check('a pool with no mount marker is not claimed, and the log says so once',
    [] === $w->passes(2) && 1 === PoolWorld::logged("Archive step skipped on $pool: no .mntcheck"));

// ---- 9. Stores take turns, and an error in one stops no other. -------------
$w = new PoolWorld($pdo, $work);
$roots = [$w->node(1, 'a'), $w->pool(5, 1, 'b'), $w->pool(6, 1, 'c')];
foreach ([null, 5, 6, null, 5, 6] as $i => $poolID) {
    $w->row($i + 1, 1, $poolID, 'pending', $roots[$i % 3]);
}
$children = $w->passes(6);
$t->check('three stores with work each get a child, in turn; got ' . json_encode($modes($children)), [
    ['none', 'a', 'archive-ingest'], [POOLS_DISK, 'b', 'archive-ingest'], [POOLS_DISK, 'c', 'archive-ingest'],
    ['none', 'a', 'archive-ingest'], [POOLS_DISK, 'b', 'archive-ingest'], [POOLS_DISK, 'c', 'archive-ingest']
] === $modes($children));
$t->check('one child at a time', 1 === $w->most);
$w->passes(2);
$t->check('every generation is archived', array_fill(1, 6, 'archived') === $w->states());

$w->row(7, 1, 5, 'pending', $roots[1]);
$w->row(8, 1, 6, 'pending', $roots[2]);
$w->row(9, 1, null, 'pending', $roots[0]);
$pdo->exec("CREATE TRIGGER `pools_fault` BEFORE UPDATE ON `imageArchive` FOR EACH ROW BEGIN IF NEW.`iaID` = 7"
    . " THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'pools fault'; END IF; END");
$w->passes(5);
$pdo->exec('DROP TRIGGER `pools_fault`');
$states = $w->states();
$t->check('an error in one pool stops neither another pool nor the own folder; got ' . json_encode($states),
    ['pending', 'archived', 'archived'] === [$states[7], $states[8], $states[9]]
    && PoolWorld::logged('Archive step failed for ' . $roots[1], 'pools fault') > 0);
$w->passes();
$t->check('and the next pass goes on with it', 'archived' === $w->states()[7]);
$w->row(10, 1, 5, 'pending', $roots[1]);
$pdo->exec('RENAME TABLE imageArchive TO imageArchiveAway');
$children = $w->passes();
$pdo->exec('RENAME TABLE imageArchiveAway TO imageArchive');
$t->check('a read that fails: each store logs it and starts nothing', [] === $children
    && [1, 1, 1] === array_map(static function (string $root): int {
        return PoolWorld::logged('Archive step failed for ' . $root . ':', 'imageArchive');
    }, $roots));
$w->stored(11, 1, null, 'pending', $roots[0]);
$pdo->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
$w->passes(3);
$pdo->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
$t->check('the pools cannot be read: the own folder settles its rows, and the pool waits; got ' . json_encode($w->states()),
    'archived' === $w->states()[11] && 'pending' === $w->states()[10]);
$w->passes(4);
$t->check('and the pool goes on when they can', 'archived' === $w->states()[10]);

// ---- 10. A storage node reports to the main server. ------------------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->row(1, 1, 5, 'pending', $pool);
$w->row(2, 1, 5, 'pending');
$w->row(3, 1, 5, 'deleting');
$w->row(4, 1, null, 'pending', $own);
$w->row(5, 1, 5, 'broken', $pool);
$key = $w->dir . '/node.key';
NodeIdentity::enroll([1], (string)NodeIdentity::ensureKey($key));
$sent = [];
PoolPassWorker::$node = static function (array $nodeIDs) use ($key, &$sent): ApiArchiveWrites {
    return new ApiArchiveWrites($nodeIDs, [
        'keyFile' => static function () use ($key): string {
            return $key;
        },
        'url' => static function (): string {
            return 'https://master.test/fog/service/nodereport.php';
        },
        'pin' => static function (): string {
            return str_repeat('A', 43) . '=';
        },
        'log' => static function ($line): void {
            PoolPassWorker::outall($line);
        },
        'post' => static function ($url, array $headers, $body) use (&$sent): array {
            if (!PoolPassWorker::$isMainUp) {
                return [0, ''];
            }
            $named = [];
            foreach ($headers as $line) {
                [$name, $value] = explode(': ', $line, 2);
                $named[strtolower($name)] = $value;
            }
            foreach (json_decode($body, true)['ops'] as $op) {
                $sent[] = [$op['op'], $op['id'] ?? 0, $op['poolID'] ?? null];
            }
            [$code, $out] = NodeReportEndpoint::handle($named, 'POST', (string)parse_url($url, PHP_URL_PATH), $body, time());
            return [$code, (string)json_encode($out)];
        }
    ]);
};
PoolPassWorker::$isMainUp = false;
$w->passes(3);
$t->check('the main server does not answer: no row changes', [1 => 'pending', 'pending', 'deleting', 'pending', 'broken'] === $w->states());
PoolPassWorker::$isMainUp = true;
$w->passes(3);
$t->check('it answers: the rows on the main server change; got ' . json_encode($w->states()),
    [1 => 'archived', 2 => 'broken', 4 => 'archived', 5 => 'broken'] === $w->states());
$reported = array_values(array_filter($sent, static function (array $op): bool {
    return in_array($op[0], ['archived', 'broken', 'drop'], true);
}));
sort($reported);
$t->check('each report has the pool of its row; got ' . json_encode($reported),
    [['archived', 1, 5], ['archived', 4, null], ['broken', 2, 5], ['drop', 3, 5]] === $reported);
$t->check('a storage node records no checksums of an old generation', [] === $manifest(1));
$t->check('a storage node keeps the copy of a broken row, and logs it',
    is_dir($pool . '/' . PoolWorld::waiting(5)) && 1 === PoolWorld::logged('Waiting copy kept, its history entry is marked broken: ' . $pool));

$w->passes(3);
$chunksOf = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT iasStoreID, iasChunks FROM imageArchiveStats ORDER BY iasStoreID')->fetchAll(\PDO::FETCH_KEY_PAIR));
};
$t->check('the main server saves the numbers of the folder and of the pool; got ' . json_encode($chunksOf()),
    [0, 5] === array_keys($chunksOf()) && min($chunksOf()) > 0);
$pdo->exec('UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = 5');
$pdo->exec("UPDATE imageArchive SET iaState = 'deleting' WHERE iaID = 1");
// The time of a sweep is in seconds, and only a new time is reported.
for ($now = time(); $now === time(); usleep(20000)) {
    continue;
}
$w->passes(4);
$t->check('and those of a pool that is disabled when its last generation goes; got ' . json_encode($chunksOf()),
    0 === $chunksOf()[5] && $chunksOf()[0] > 0 && !isset($w->states()[1]));

// ---- 11. A restore and a deployment from a pool. ---------------------------
foreach (['a pool' => [5, POOLS_DISK], "the pool record of the node's own folder" => [4, 'none']] as $label => [$poolID, $uuid]) {
    $w = new PoolWorld($pdo, $work);
    $root = $w->node(1, 'own');
    $w->record(4, 1, $root, $root, true, POOLS_DISK);
    if (5 === $poolID) {
        $root = $w->pool(5, 1, 'pool');
    }
    $w->stored(1, 1, $poolID, 'archived', $root);
    $w->passes(2);
    $pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 1, 20, 'queued')");
    $children = $modes($w->passes(3));
    $state = $pdo->query('SELECT irState, irMessage FROM imageRestore WHERE irID = 1')->fetch(\PDO::FETCH_NUM);
    $t->check("$label: a restore and its place get the UUID $uuid; got " . json_encode([$children, $state]),
        [[$uuid, basename($root), 'archive-restore'], [$uuid, basename($root), 'archive-place']] === array_slice($children, 0, 2)
        && ['done', ''] === $state && is_file($root . '/path20/d1p1.img'));
    exec('rm -rf ' . escapeshellarg($root . '/path20'));
    // The place child stopped before it wrote its list.
    $pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (2, 10, 1, 21, 'queued')");
    $w->passes();
    $pdo->exec("UPDATE imageRestore SET irState = 'placing' WHERE irID = 2");
    $children = $modes($w->passes());
    $t->check("$label: so does a place that starts again; got " . json_encode($children),
        [[$uuid, basename($root), 'archive-place']] === $children);

    $pdo->exec('DELETE FROM tasks');
    $pdo->exec('INSERT INTO tasks (taskID, taskHostID, taskImageID, taskTypeID, taskStateID, taskNFSMemberID, taskArchiveGeneration)'
        . ' VALUES (1, 1, 10, 1, 1, 1, 1)');
    $pdo->prepare("INSERT INTO imageDeploySources (idsID, idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)"
        . " VALUES (1, 1, 'task', 1, ?, '{\"engine\":\"partclone\"}', 'preparing')")->execute([$root]);
    $children = $modes($w->passes(2, '_deploymentPass'));
    $state = $pdo->query('SELECT idsState FROM imageDeploySources WHERE idsID = 1')->fetchColumn();
    $t->check("$label: a deployment is prepared with it; got " . json_encode([$children, $state]),
        [[$uuid, basename($root), 'archive-deploy-prepare']] === $children && 'ready' === $state);
    $tree = $root . '/.chunks/' . POOLS_SERVER . '/deploy/1';
    $pdo->exec('UPDATE tasks SET taskStateID = 4');
    if (5 === $poolID) {
        file_put_contents($root . '.uuid', "ffff-0000\n");
        $t->check('a pool on another disk: the prepared files stay', [] === $w->passes(1, '_deploymentPass') && is_dir($tree));
        file_put_contents($root . '.uuid', POOLS_DISK . "\n");
    }
    $children = $modes($w->passes(1, '_deploymentPass'));
    $t->check("$label: and its files are deleted with it; got " . json_encode($children),
        [[$uuid, basename($root), 'archive-deploy-drop']] === $children && !file_exists($tree));
}

// ---- 12. A server with no pool starts the children of before. --------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own', false);
$w->row(1, 1, null, 'pending', $own);
$children = $w->passes(4);
$pdo->exec("UPDATE imageArchive SET iaState = 'deleting'");
$children = array_merge($children, $w->passes(3));
$t->check('the same children with the same arguments; got ' . json_encode($children), [
    ['none', $own, 'archive-claim', POOLS_SERVER, POOLS_UUID],
    ['none', $own, 'archive-ingest', POOLS_SERVER, POOLS_UUID, PoolWorld::waiting(1), '10', '1'],
    ['none', $own, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '10/1', '--delete-pending'],
    ['none', $own, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '--delete-pending']
] === $children);
$t->check('and the generation is gone at the end', [] === $w->states());
$t->finish();
