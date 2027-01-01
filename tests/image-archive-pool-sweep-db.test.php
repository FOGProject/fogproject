<?php
/**
 * The sweep of a storage pool (#4000): what no generation needs leaves the
 * pool, and nothing else does.
 *
 *  1. The chunks of a deleted generation go, and those that another one uses
 *     stay. The last generation of a pool gives its space back.
 *  2. What keeps files that no live row needs: Recently Deleted, an open
 *     restore, an archived deployment, an engine change, a copy of another
 *     image, and another node with the same disk.
 *  3. Each safety condition alone: one breaks, and no file goes. Then it is
 *     repaired, and the same files go.
 *  4. Another disk can have a .done of the same generation.
 *  5. A capture that lands while the sweep runs.
 *  6. The other stores, and the restores of the node folder.
 *  7. The chunk index of each pool.
 *  8. The trim after a capture looks at one store.
 *
 * It uses the doubles of tests/lib/pool-pass-rig.php. A server with no pool is
 * in image-archive-pools-db.test.php.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-archive-pool-sweep-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Managers\ImageArchiveManager;
use FOG\TaskHandling\TaskingElement;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\ImagingEngine;

[$pdo, $t, $work, $before] = require __DIR__ . '/lib/pool-pass-rig.php';
require __DIR__ . '/lib/local-disk-ssh.php';

/**
 * The link of FOG to the database. It runs a hook in one query of the sweep of
 * one root. A hook that throws is a query that fails.
 */
class PoolSweepLink extends \PDO
{
    /** @var array{0: string, 1: string, 2: string, 3: callable}|null root, function, row state or '', hook */
    private static $hook = null;

    /** The hook runs once. $where is a function, or a function and a row state. */
    public static function on(string $root, string $where, callable $hook): void
    {
        [$function, $state] = explode(' ', $where . ' ');
        self::$hook = [$root, $function, $state, $hook];
    }

    /** Whether the hook ran. */
    public static function ran(): bool
    {
        return null === self::$hook;
    }

    #[\ReturnTypeWillChange]
    public function prepare($query, $options = [])
    {
        self::look();
        return parent::prepare($query, $options);
    }

    #[\ReturnTypeWillChange]
    public function query(...$args)
    {
        self::look();
        return parent::query(...$args);
    }

    private static function look(): void
    {
        if (null === self::$hook) {
            return;
        }
        [$root, $function, $state, $hook] = self::$hook;
        $isAsked = $isSweep = false;
        foreach (debug_backtrace() as $frame) {
            $args = $frame['args'] ?? [];
            // The other reads of a state name the stores too.
            $isAsked = $isAsked || ($function === $frame['function']
                && ('' === $state || (2 === count($args) && $state === $args[1])));
            $isSweep = $isSweep || ('_archiveStart' === $frame['function'] && $root === $args[1]['root']);
        }
        if ($isAsked && $isSweep) {
            self::$hook = null;
            $hook();
        }
    }
}
// Not directoryTestBindPdodb(): the PDODB that it replaces closes the new link.
FogTestHarness::setStatic('PDODB', '_link', new PoolSweepLink(
    directoryTestDsn(),
    false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
    false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
    [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false
    ]
));

// The files of the archive folder, and not the owner file: a test writes it.
$files = static function (string $root): array {
    $tree = PoolWorld::tree($root . '/.chunks/' . POOLS_SERVER);
    unset($tree['/owner']);
    return array_filter($tree, 'is_array');
};
$chunks = static function (string $root) use ($files): array {
    return array_values(preg_grep('#^/store/#', array_keys($files($root))));
};
$sweeps = static function (array $children, string $root): array {
    return array_values(array_filter($children, static function (array $child) use ($root): bool {
        return [$root, 'archive-sweep'] === [$child[1], $child[2]];
    }));
};
$delete = static function (int ...$ids) use ($pdo): void {
    $pdo->exec("UPDATE imageArchive SET iaState = 'deleting' WHERE iaID IN (" . implode(',', $ids) . ')');
};
/** The numbers of each pool: 'node/pool' => [chunks, bytes, rebuilt bytes]. */
$numbers = static function () use ($pdo): array {
    $all = [];
    foreach ($pdo->query('SELECT * FROM imageArchiveStats ORDER BY iasNodeID, iasStoreID')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
        $all[$row['iasNodeID'] . '/' . $row['iasStoreID']] = [(int)$row['iasChunks'], (int)$row['iasBytes'], (int)$row['iasLogical']];
    }
    return $all;
};
// The numbers have the time of their sweep in seconds, and the service saves
// them when that time is a new one.
$nextSecond = static function (): void {
    for ($now = time(); $now === time(); usleep(20000)) {
        continue;
    }
};
$isWaiting = static function (string $root, int $id): bool {
    clearstatcache();
    return is_dir($root . '/' . PoolWorld::waiting($id));
};
$isStored = static function (string $root, int $id): bool {
    clearstatcache();
    return ImageArchiveStore::recipeExists($root, POOLS_SERVER, 10, $id);
};

// ---- 1. The chunks of a deleted generation go, and no other. ---------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$w->stored(1, 1, null, 'archived', $own, 'own');
$pool = $w->pool(5, 1, 'pool five');
$w->stored(7, 1, 5, 'archived', $pool, 'both');
$ofSeven = $chunks($pool);
$w->stored(6, 1, 5, 'archived', $pool, 'both');
$both = $chunks($pool);
$w->passes(4);
$ownTree = PoolWorld::tree($own);
$t->check('the two generations share chunks, and each has its own', count($ofSeven) > 1 && count($both) > count($ofSeven)
    && $both === $chunks($pool));
$delete(6);
$nextSecond();
$children = $w->passes(3);
$t->check('one sweep, with the UUID of the pool, keeps every live generation of the node; got ' . json_encode($children),
    [[POOLS_DISK, $pool, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '10/1', '10/7', '--delete-pending']] === $sweeps($children, $pool));
$t->check('the recipe of 10/6 and the chunks that only it used are gone; those that 10/7 uses are there',
    !$isStored($pool, 6) && $isStored($pool, 7) && $ofSeven === $chunks($pool));
$t->check('then its row goes', [1 => 'archived', 7 => 'archived'] === $w->states());
$t->check('the folder of the node is as before', $ownTree === PoolWorld::tree($own));
$t->check('the numbers are those of the pool; got ' . json_encode($numbers()),
    ['1/0', '1/5'] === array_keys($numbers()) && [count($ofSeven), 192005] === [$numbers()['1/5'][0], $numbers()['1/5'][2]]);
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 7, 20, 'queued')");
$w->passes(4);
$t->check('10/7 restores: each file is what was captured', 'done' === $pdo->query('SELECT irState FROM imageRestore')->fetchColumn()
    && str_repeat(hash('sha256', 'generation 7', true), 3000) === (string)@file_get_contents($pool . '/path20/d1p1.img')
    && str_repeat(hash('sha256', 'both', true), 3000) === (string)@file_get_contents($pool . '/path20/d1p2.img'));

$delete(7);
$nextSecond();
$w->passes(4);
$t->check('the last generation of the pool goes, with every chunk, and then its row', [] === $chunks($pool)
    && !$isStored($pool, 7) && [1 => 'archived'] === $w->states());
$t->check('the pool has the numbers 0, and the folder of the node keeps its own; got ' . json_encode($numbers()),
    [0, 0, 0] === $numbers()['1/5'] && $numbers()['1/0'][0] > 0);
$t->check('a pool that is empty is not swept again', [] === $sweeps($w->passes(4), $pool));

// No generation at all is an answer too: the sweep runs with an empty list.
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool', true, false);
$w->stored(6, 1, 5, 'deleting', $pool);
$children = $w->passes(3);
$t->check('the only generation of the server goes, from a disabled pool too; got ' . json_encode($children),
    [[POOLS_DISK, $pool, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '--delete-pending']] === $children
    && [] === $chunks($pool) && [] === $w->states());
$t->check('and a disabled pool gets its numbers', ['1/5' => [0, 0, 0]] === $numbers());

// Rebinding a generation alone gives sweep no authority to retire its old copy (#4436).
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$source = $w->pool(5, 1, 'archive move source');
$destination = $w->pool(6, 1, 'archive move destination');
$w->stored(6, 1, 5, 'archived', $source, 'shared');
$w->stored(7, 1, 5, 'archived', $source, 'shared');
$w->copy(6, $destination, 'shared');
$t->check('the fixture has a complete destination recipe',
    (new ImageArchiveStore($destination, POOLS_SERVER))->ingest(PoolWorld::waiting(6), 10, 6));
$pdo->exec('UPDATE imageArchive SET iaPathID = 6 WHERE iaID = 6');
$sourceChunks = $chunks($source);
$children = $w->passes(4);
$t->check('changing iaPathID alone leaves the old recipe and its shared chunks intact',
    [] !== $sweeps($children, $source)
    && $isStored($source, 6) && $isStored($source, 7) && $sourceChunks === $chunks($source));
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 6, 20, 'queued')");
$w->passes(4);
$t->check('restore reads the rebound archive pool while the old copy is still present',
    'done' === $pdo->query('SELECT irState FROM imageRestore')->fetchColumn()
    && str_repeat(hash('sha256', 'generation 6', true), 3000) === @file_get_contents($destination . '/path20/d1p1.img')
    && str_repeat(hash('sha256', 'shared', true), 3000) === @file_get_contents($destination . '/path20/d1p2.img')
    && !file_exists($source . '/path20'));

// ---- 2. What keeps files that no live row needs. ---------------------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
// Disabled: a restore waits then, so it stays open.
$pool = $w->pool(5, 1, 'pool', true, false);
$w->stored(2, 1, 5, 'archived', $pool);
$w->stored(3, 1, 5, 'deleting', $pool);
$w->stored(4, 1, 5, 'deleting', $pool);
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 3, 20, 'queued')");
$pdo->prepare("INSERT INTO imageDeploySources (idsID, idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState)"
    . " VALUES (1, 4, 'task', 1, ?, '{}', 'ready')")->execute([$pool]);
// Image 30 is in Recently Deleted: only its entry knows these two.
$w->copy(30, $pool);
rename($pool . '/' . PoolWorld::waiting(30), $pool . '/' . ImageArchiveStore::pendingPrefix(POOLS_SERVER) . 'path30.img30.gen1');
(new ImageArchiveStore($pool, POOLS_SERVER))->ingest(ImageArchiveStore::pendingPrefix(POOLS_SERVER) . 'path30.img30.gen1', 30, 1);
$binned = ImageArchiveStore::pendingPrefix(POOLS_SERVER) . 'path30.img30.gen2';
mkdir($pool . '/' . $binned);
touch($pool . '/' . $binned . '/d1.mbr');
$pdo->prepare("INSERT INTO deletedObjects (doType, doObjectID, doName, doSnapshot, doDeletedAt) VALUES ('image', 30, 'thirty', ?, NOW())")->execute([json_encode([
    'root' => ['row' => ['imageID' => 30, 'imagePath' => 'path30']],
    'tables' => ['imageArchive' => [
        ['iaImageID' => 30, 'iaGeneration' => 1, 'iaNodeID' => 1, 'iaState' => 'archived', 'iaPendingPath' => ''],
        ['iaImageID' => 30, 'iaGeneration' => 2, 'iaNodeID' => 1, 'iaState' => 'pending', 'iaPendingPath' => $binned]
    ]]
])]);
// Node 2 is another machine, with this disk under another path.
$w->node(2, 'two');
array_pop($w->nodes);
$w->record(11, 2, '/mnt/other-path', '/mnt/other-path', true, strtoupper(POOLS_DISK));
$w->stored(12, 2, 11, 'archived', $pool);
$w->row(13, 2, 11, 'pending', $pool);
// The engine of image 21 changes: that job can still need this copy.
$changing = ImageArchiveStore::pendingPrefix(POOLS_SERVER) . 'path21.img21.gen1';
mkdir($pool . '/' . $changing);
touch($pool . '/' . $changing . '/d1.mbr');
$pdo->exec("UPDATE images SET imageDataState = '" . ImagingEngine::DATA_CHANGING . "' WHERE imageID = 21");
// Copies that no live row needs. The one of 15 holds a copy of image 20.
$w->row(14, 1, 5, 'deleting', $pool);
$w->row(15, 1, 5, 'deleting', $pool);
mkdir($pool . '/' . PoolWorld::waiting(15) . '/path20.movetmp.img20.gen3');
// Stored, but its copy could not be deleted.
$w->stored(16, 1, 5, 'pending', $pool);
$pdo->exec("UPDATE imageArchive SET iaPendingPath = '" . PoolWorld::waiting(16) . "' WHERE iaID = 16");
$w->copy(16, $pool);
$w->stored(17, 1, 5, 'deleting', $pool);
$all = $chunks($pool);
$children = $w->passes(4);
$t->check('the sweep runs; got ' . json_encode($children), [] !== $sweeps($children, $pool));
foreach ([3 => 'an open restore', 4 => 'an archived deployment', 12 => 'another node with the disk under another path'] as $id => $label) {
    $t->check("the generation of $label stays", $isStored($pool, $id));
}
$t->check('the generation of an image in Recently Deleted stays, and its waiting copy',
    ImageArchiveStore::recipeExists($pool, POOLS_SERVER, 30, 1) && is_file($pool . '/' . $binned . '/d1.mbr'));
$t->check('the waiting copy of the other node stays', $isWaiting($pool, 13));
$t->check('the waiting copy of an image whose engine changes stays', is_file($pool . '/' . $changing . '/d1.mbr'));
$t->check('the copy that holds one of another image stays, and its row goes', $isWaiting($pool, 15) && !isset($w->states()[15]));
$t->check('a copy that is stored already goes, and so does the one of a deleted row, and then the row',
    !$isWaiting($pool, 16) && 'archived' === $w->states()[16] && !$isWaiting($pool, 14) && !isset($w->states()[14]));
$t->check('what nothing holds goes: only the chunks of 10/17', !$isStored($pool, 17) && !isset($w->states()[17])
    && [] === array_diff($chunks($pool), $all) && count($all) > count($chunks($pool)));
$t->check('the rows that something holds stay', ['deleting', 'deleting'] === [$w->states()[3] ?? '', $w->states()[4] ?? '']);

$pdo->exec("UPDATE imageRestore SET irState = 'failed'");
$pdo->exec("UPDATE imageDeploySources SET idsState = 'dropped'");
$w->passes(3);
$t->check('when the restore and the deployment end, both generations go', !$isStored($pool, 3) && !$isStored($pool, 4)
    && !isset($w->states()[3], $w->states()[4]));
$pdo->exec('DELETE FROM deletedObjects');
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = 11');
$w->passes(3);
$t->check('the entry of image 30 is deleted and node 2 has no pool on the disk: their generations go',
    !ImageArchiveStore::recipeExists($pool, POOLS_SERVER, 30, 1) && !$isStored($pool, 12) && $isStored($pool, 2) && $isStored($pool, 16));
$pdo->exec("UPDATE images SET imageDataState = DEFAULT WHERE imageID = 21");

// The check for a kept copy of another image fails: a folder cannot be listed.
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->row(18, 1, 5, 'deleting', $pool);
$closed = $pool . '/' . PoolWorld::waiting(18) . '/closed';
mkdir($closed);
if (0 !== posix_geteuid()) {
    chmod($closed, 0);
    $w->passes(3);
    $t->check('a check that fails keeps the copy and its row', $isWaiting($pool, 18) && 'deleting' === ($w->states()[18] ?? ''));
    chmod($closed, 0755);
}
$w->passes(4);
$t->check('when the check works again, both go', !$isWaiting($pool, 18) && [] === $w->states());

// Another disk with the same generation comes before its checksums are recorded.
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->stored(3, 1, 5, 'archived', $pool);
$pdo->exec('DELETE FROM imageManifestFiles');
$disk = (string)file_get_contents($pool . '.uuid');
PoolPassWorker::$between = static function () use ($pool): void {
    file_put_contents($pool . '.uuid', 'ffff-ffff');
};
$w->passes(1);
$recorded = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM imageManifestFiles')->fetchColumn();
};
$t->check('the checksums of another disk are not recorded', null === PoolPassWorker::$between && 0 === $recorded());
file_put_contents($pool . '.uuid', $disk);
$w->passes(1);
$t->check('with the right disk back they are', 0 < $recorded());

// A restore that starts during the turn, before the lists are read.
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->stored(3, 1, 5, 'deleting', $pool);
PoolPassWorker::$between = static function () use ($pdo): void {
    $pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 3, 20, 'queued')");
};
$w->passes(1);
$t->check('a restore that starts during the turn keeps its generation', null === PoolPassWorker::$between && $isStored($pool, 3));
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->stored(3, 1, 5, 'archived', $pool);
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 3, 20, 'queued')");
$w->passes(1);
$delete(3);
$w->passes(4);
$t->check('a generation that is deleted while its restore runs: the restore gets every file, and then the generation goes',
    'done' === $pdo->query('SELECT irState FROM imageRestore')->fetchColumn()
    && str_repeat(hash('sha256', 'generation 3', true), 3000) === (string)@file_get_contents($pool . '/path20/d1p1.img')
    && !$isStored($pool, 3) && [] === $w->states());

// The own folder of a node gives no UUID, but the pool record of it can.
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$w->record(4, 1, $own, $own, true, POOLS_DISK);
$w->node(2, 'two');
array_pop($w->nodes);
$w->record(11, 2, '/mnt/other-path', '/mnt/other-path', true, POOLS_DISK);
$w->stored(2, 1, null, 'archived', $own);
$w->stored(3, 1, 4, 'deleting', $own);
$w->stored(12, 2, 11, 'archived', $own);
$children = $w->passes(3);
$t->check('the pool record of the own folder gets no second sweep; got ' . json_encode($children),
    [['none', $own, 'archive-sweep', POOLS_SERVER, POOLS_UUID, '--keep', '10/12', '10/2', '--delete-pending']] === $children);
$t->check('another node has a pool on the disk of the own folder: its generation stays', $isStored($own, 12) && $isStored($own, 2) && !$isStored($own, 3));

// ---- 3. Each safety condition alone. ---------------------------------------
$fault = static function (): void {
    throw new \PDOException('sweep list fault');
};
$hide = static function (string $root): void {
    rename($root, $root . '.disk');
    mkdir($root);
    touch($root . '/.mntcheck');
    file_put_contents($root . '.uuid', "ffff-0000\n");
};
$renumber = static function (string $root): void {
    file_put_contents($root . '.uuid', "ffff-0000\n");
};
$rob = static function (string $root) use (&$w): void {
    $w->claim($root, 'machine-2');
};
$disown = static function (string $root): void {
    unlink($root . '/.chunks/' . POOLS_SERVER . '/owner');
};
$forget = static function () use ($pdo): void {
    $pdo->exec('UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = 5');
};
$cases = [];
foreach ([
    'an unmounted pool' => $hide,
    'a pool with another UUID' => $renumber,
    'a pool with no recorded UUID' => $forget,
    'a pool that another machine owns' => $rob
] as $label => $break) {
    $cases[$label] = ['pass', $break];
}
foreach ([
    'unmounted' => $hide,
    'on another disk' => $renumber,
    'with no recorded UUID' => $forget,
    'taken by another machine' => $rob,
    'with no owner file' => $disown
] as $label => $break) {
    // The last of the lists.
    $cases["a pool $label after the lists were read"] = ['activeIDs', $break];
}
foreach ([
    'nodeIDsWithPath', 'nodeIDsWithDisk', 'changingImagesForSweep', 'rowsInState deleting', 'binnedKeep',
    'rowsInState pending', 'brokenPaths', 'keepList', 'pathsAndSettled', 'activeIDs'
] as $list) {
    $cases["a failed read of $list"] = [$list, $fault];
}
$cases['a pool on another disk as the child starts'] = ['child', "echo ffff-0000 > '%s.uuid'"];
$cases['a pool that another machine takes as the child starts'] = ['child', "sed -i 's/ [^ ]* / machine-2 /' '%s/.chunks/" . POOLS_SERVER . "/owner'"];
foreach ($cases as $label => [$when, $break]) {
    $w = new PoolWorld($pdo, $work);
    $w->node(1, 'own');
    $pool = $w->pool(5, 1, 'pool');
    $w->stored(6, 1, 5, 'archived', $pool);
    $w->stored(7, 1, 5, 'deleting', $pool);
    $w->row(8, 1, 5, 'deleting', $pool);
    // No row names it, so the sweep reads the images too. It is too new to go.
    $w->copy(9, $pool);
    $was = $files($pool);
    $states = $w->states();
    if ('pass' === $when) {
        $break($pool);
    } elseif ('child' === $when) {
        $before(sprintf($break, $pool), 'archive-sweep');
    } else {
        PoolSweepLink::on($pool, $when, static function () use ($break, $pool): void {
            $break($pool);
        });
    }
    $children = $w->passes();
    $t->check("$label: " . ('child' === $when ? 'the child is told' : 'no child starts') . '; got ' . json_encode($children),
        ('child' === $when ? 1 : 0) === count($children) && PoolSweepLink::ran() && !file_exists(PoolPassWorker::$stubs . '/before'));
    if (is_dir($pool . '.disk')) {
        unlink($pool . '/.mntcheck');
        // Fails when the pass wrote in the folder of the mount.
        rmdir($pool);
        rename($pool . '.disk', $pool);
    }
    $t->check("$label: no file goes, and no row", $was === $files($pool) && $states === $w->states());
    file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
    $w->claim($pool);
    $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = '" . POOLS_DISK . "' WHERE snpID = 5");
    // A child that failed is tried again after an hour.
    if ('child' === $when) {
        $w->worker->anHourLater();
    }
    $w->passes(3);
    $t->check("$label: when it is right again, the same files go; got " . json_encode([$w->states(), array_keys($files($pool))]),
        [6 => 'archived'] === $w->states() && $isStored($pool, 6) && !$isStored($pool, 7) && !$isWaiting($pool, 8));
}

// ---- 4. Another disk with a .done of the same generation. ------------------
$w = new PoolWorld($pdo, $work);
$w->node(1, 'own');
$pool = $w->pool(5, 1, 'pool');
$w->stored(1, 1, 5, 'archived', $pool);
$w->row(2, 1, 5, 'pending', $pool);
$twin = $w->dir . '/twin';
mkdir($twin);
touch($twin . '/.mntcheck');
$w->claim($twin);
$w->copy(2, $twin);
(new ImageArchiveStore($twin, POOLS_SERVER))->ingest(PoolWorld::waiting(2), 10, 2);
// The other disk has numbers of its own.
(new ImageArchiveStore($twin, POOLS_SERVER))->sweep(['10/2'], []);
$t->check('the other disk has its numbers in a file', null !== ImageArchiveStore::readStats($twin, POOLS_SERVER));
PoolPassWorker::$between = static function () use ($pool, $twin, $renumber): void {
    rename($pool, $pool . '.disk');
    rename($twin, $pool);
    $renumber($pool);
};
$w->passes();
$t->check('the disk is exchanged during the turn, and the other one has a .done of the generation: its row stays pending; got '
    . json_encode($w->states()), null === PoolPassWorker::$between && [1 => 'archived', 2 => 'pending'] === $w->states());
$t->check('and the pool does not get the numbers of the other disk; got ' . json_encode($numbers()), [] === $numbers());
rename($pool, $twin);
rename($pool . '.disk', $pool);
file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
$t->check('the only copy is still there', $isWaiting($pool, 2));
$w->passes(4);
$t->check('with the disk back it is stored', [1 => 'archived', 2 => 'archived'] === $w->states() && PoolWorld::isStored($pool, 2));

// ---- 5. A capture that lands while the sweep runs. -------------------------
foreach (['before the lists are read' => 'nodeIDsWithPath', 'after the lists are read' => 'activeIDs', 'as the child runs' => 'child'] as $label => $when) {
    $w = new PoolWorld($pdo, $work);
    $w->node(1, 'own');
    $pool = $w->pool(5, 1, 'pool');
    $w->stored(6, 1, 5, 'archived', $pool);
    $w->stored(7, 1, 5, 'deleting', $pool, 'both');
    // The new copy has a file of the generation that goes.
    if ('child' === $when) {
        // The files land first, and the row after them.
        mkdir($w->dir . '/capture');
        $before(sprintf("mv '%s' '%s'", $w->copy(8, $w->dir . '/capture', 'both'), $pool . '/' . PoolWorld::waiting(8)), 'archive-sweep');
    } else {
        PoolSweepLink::on($pool, $when, static function () use ($w, $pool): void {
            $w->copy(8, $pool, 'both');
            $w->row(8, 1, 5, 'pending');
        });
    }
    $children = $w->passes();
    if ('child' === $when) {
        $w->row(8, 1, 5, 'pending');
    }
    $t->check("a capture lands $label: the sweep runs, and the new copy stays; got " . json_encode($children),
        1 === count($sweeps($children, $pool)) && PoolSweepLink::ran() && !$isStored($pool, 7) && is_file($pool . '/' . PoolWorld::waiting(8) . '/d1p2.img'));
    $w->passes(4);
    $pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 10, 8, 20, 'queued')");
    $w->passes(4);
    $t->check("...$label: then it is stored, and restores whole", [6 => 'archived', 8 => 'archived'] === $w->states()
        && str_repeat(hash('sha256', 'both', true), 3000) === (string)@file_get_contents($pool . '/path20/d1p2.img'));
}

// ---- 6. The other stores, and the restores of the node folder. -------------
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$pool = $w->pool(5, 1, 'five');
$other = $w->pool(6, 1, 'six');
$empty = $w->pool(7, 1, 'seven');
foreach ([[1, null, $own], [2, null, $own], [3, 5, $pool], [4, 5, $pool], [5, 6, $other]] as [$id, $poolID, $root]) {
    $w->stored($id, 1, $poolID, 'archived', $root, 'both');
}
$w->passes(6);
$t->check('each store has the numbers of its own files; got ' . json_encode($numbers()), [
    '1/0' => count($chunks($own)), '1/5' => count($chunks($pool)), '1/6' => count($chunks($other))
] === array_map(static function (array $one): int {
    return $one[0];
}, $numbers()));
$trees = array_map([PoolWorld::class, 'tree'], [$own, $other, $empty]);
$delete(4);
$children = $w->passes(6);
$t->check('10/4 leaves its pool; got ' . json_encode($children), !$isStored($pool, 4) && $isStored($pool, 3) && !isset($w->states()[4]));
$t->check('the folder of the node, the second pool and the empty pool are as before', $trees === array_map([PoolWorld::class, 'tree'], [$own, $other, $empty]));
$t->check('an empty pool starts no child', [] === array_filter($children, static function (array $child) use ($empty): bool {
    return $empty === $child[1];
}));

// Only the pools have a turn now.
$w->claim($own, 'machine-2');
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState)"
    . " VALUES (1, 10, 1, 20, 'queued'), (2, 10, 2, 21, 'placing')");
$was = $pdo->query('SELECT * FROM imageRestore ORDER BY irID')->fetchAll(\PDO::FETCH_ASSOC);
$delete(3);
$children = $w->passes(4);
$t->check('a queued and a placing restore of the node folder are as before when a pool was swept; got ' . json_encode($children),
    [] !== $sweeps($children, $pool) && !$isStored($pool, 3) && $was === $pdo->query('SELECT * FROM imageRestore ORDER BY irID')->fetchAll(\PDO::FETCH_ASSOC));
$t->check('no pool got a restore folder', [] === array_filter($children, static function (array $child): bool {
    return 'archive-sweep' !== $child[2];
}) && !file_exists($pool . '/.chunks/' . POOLS_SERVER . '/restore') && !file_exists($other . '/.chunks/' . POOLS_SERVER . '/restore'));

// ---- 7. The chunk index of each pool. --------------------------------------
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('IMAGECHUNKINDEX', '1')");
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own');
$pool = $w->pool(5, 1, 'five');
$other = $w->pool(6, 1, 'six');
$w->stored(3, 1, 5, 'archived', $pool);
$deleted = static function (string $root): string {
    $index = $root . '/.chunks/index/gone/d1p1.img.idx';
    foreach (['gone', 'live'] as $image) {
        is_dir("$root/$image") || mkdir("$root/$image");
        file_put_contents("$root/$image/d1p1.img", $image);
        (new ImageChunker($root))->indexFile($image, 'd1p1.img');
    }
    LocalDiskSsh::remove($root . '/gone');
    return is_file($index) ? $index : 'no index';
};
$isLive = static function (string $root): bool {
    clearstatcache();
    return is_file($root . '/.chunks/index/live/d1p1.img.idx');
};
/** One pass with every index current; returns the children. */
$turn = static function () use (&$w): array {
    @unlink(PoolPassWorker::$stubs . '/launches');
    foreach ($w->nodes as $node) {
        $w->worker->step('_chunkIndexNode', $node, []);
    }
    $w->worker->step('_chunkIndexSweep');
    return PoolWorld::children();
};
$indexes = array_map($deleted, [$own, $pool, $other]);
$t->check('each store has the index of an image that is gone', !in_array('no index', $indexes, true));
$archive = $files($pool);
$children = array_merge($turn(), $turn(), $turn(), $turn());
$t->check('the folder and the pools take turns, and a pool has its UUID; got ' . json_encode($children),
    [['none', $own, 'sweep'], [POOLS_DISK, $pool, 'sweep'], [POOLS_DISK, $other, 'sweep'], ['none', $own, 'sweep']] === $children);
$t->check('the index of the image that is gone goes in each store, and that of a live image stays',
    [] === array_filter($indexes, 'is_file') && $isLive($own) && $isLive($pool) && $isLive($other));
$t->check('the archive of the pool is as before', $archive === $files($pool));
$index = $deleted($pool);
$renumber($pool);
$children = $turn();
$t->check('a pool on another disk gives its turn to the next one, and its index stays; got ' . json_encode($children),
    [[POOLS_DISK, $other, 'sweep']] === $children && is_file($index)
    && 1 === PoolWorld::logged("The archive step of the storage pool $pool (ID 5) waits: "));
file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
$pdo->exec('RENAME TABLE storageNodePaths TO storageNodePathsAway');
$children = array_merge($turn(), $turn());
$pdo->exec('RENAME TABLE storageNodePathsAway TO storageNodePaths');
$t->check('the pools cannot be read: the folder of the node has each turn, and the log says why; got ' . json_encode($children),
    [['none', $own, 'sweep'], ['none', $own, 'sweep']] === $children && is_file($index)
    && 2 === PoolWorld::logged('Chunk index sweep of the storage pools skipped', 'storageNodePaths'));
$t->check('and then the pool has its turn', [[POOLS_DISK, $pool, 'sweep']] === $turn() && !file_exists($index));

// ---- 8. The trim after a capture looks at one store. -----------------------
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new LocalDiskSsh());
/** What a capture of image 10 does last: at most $keep copies wait. */
$trim = static function (int $nodeID, string $root, ?int $poolID, int $keep): array {
    $queue = (new \ReflectionClass(TaskQueue::class))->newInstanceWithoutConstructor();
    // Task adds this field only when the database has its column, so
    // model-key-literals.test.php cannot find it as a literal.
    $poolField = 'capturePathID';
    foreach ([
        'Task' => (new Task())->set($poolField, $poolID),
        'Image' => (new Image())->set('id', 10)->set('generation', 90),
        'StorageNode' => (new StorageNode())->set('id', $nodeID)->set('ftppath', $root)
    ] as $name => $value) {
        $property = new \ReflectionProperty(TaskingElement::class, $name);
        if (PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue($queue, $value);
    }
    $method = new \ReflectionMethod(TaskQueue::class, '_trimCopies');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke($queue, [], $keep);
};
$w = new PoolWorld($pdo, $work);
$own = $w->node(1, 'own', false);
$two = $w->node(2, 'two', false);
$pool = $w->pool(5, 1, 'five', false);
$other = $w->pool(6, 1, 'six', false);
$far = $w->pool(11, 2, 'eleven', false);
$w->pool(12, 2, 'five');
foreach ([[1, 1, null, $own], [2, 1, null, $own], [3, 1, 5, $pool], [4, 1, 5, $pool], [5, 1, 6, $other],
    [6, 2, 11, $far], [7, 2, 12, $pool]] as [$id, $nodeID, $poolID, $root]) {
    $w->row($id, $nodeID, $poolID, 'pending', $root);
}
// The same path is in another store too, as after a move of the files.
$w->copy(1, $pool);
$w->copy(3, $own);
$copies = static function (string $root): array {
    clearstatcache();
    return array_map(static function (string $folder): int {
        return (int)substr((string)strrchr($folder, 'n'), 1);
    }, (array)glob($root . '/.chunks/' . POOLS_SERVER . '/pending/*'));
};
$trees = array_map([PoolWorld::class, 'tree'], [$own, $other, $far]);
$t->check('a capture to a pool: the oldest copy of that pool goes, with its row', [] === $trim(1, $pool, 5, 1)
    && [1, 2, 4, 5, 6, 7] === array_keys($w->states()));
$t->check('and no copy of another store, or of a pool of another node; got ' . json_encode($copies($pool)),
    [1, 4, 7] === $copies($pool) && $trees === array_map([PoolWorld::class, 'tree'], [$own, $other, $far]));
$trees = array_map([PoolWorld::class, 'tree'], [$pool, $other, $far]);
$t->check('a capture to the folder of the node: the same, there', [] === $trim(1, $own, null, 1)
    && [2, 4, 5, 6, 7] === array_keys($w->states()) && [2, 3] === $copies($own)
    && $trees === array_map([PoolWorld::class, 'tree'], [$pool, $other, $far]));
$w->record(4, 1, $own, $own . '/', true, POOLS_DISK);
$w->row(8, 1, 4, 'pending', $own);
$t->check('the pool record of the own folder is in the same count', [] === $trim(1, $own, null, 1)
    && [4, 5, 6, 7, 8] === array_keys($w->states()) && [3, 8] === $copies($own));
$t->check('also when the task names that record', [] === $trim(1, $own, 4, 0)
    && [4, 5, 6, 7] === array_keys($w->states()) && [3] === $copies($own));
$pdo->exec("UPDATE storageNodePaths SET snpPath = '/moved', snpFtpPath = '/moved' WHERE snpID = 5");
$trees = array_map([PoolWorld::class, 'tree'], [$own, $pool, $other, $far]);
$t->check('a pool that is not at the root of the capture any more: nothing goes', [] === $trim(1, $pool, 5, 0)
    && [4, 5, 6, 7] === array_keys($w->states()) && $trees === array_map([PoolWorld::class, 'tree'], [$own, $pool, $other, $far]));
$t->check('no store has no copies', [] === (new ImageArchiveManager())->waitingCopies(10, 1, [])
    && [4] === array_column((new ImageArchiveManager())->waitingCopies(10, 1, [5]), 'id'));
$t->finish();
