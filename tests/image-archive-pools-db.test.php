<?php
/**
 * The older generations of an image in a storage pool (#3999).
 *
 * The image service claims the archive folder of a pool, stores the waiting
 * copies there and records their checksums. It deletes nothing in a pool. A
 * pool is used only while its recorded disk is mounted: a disk that went away
 * must never look like "the files are gone".
 *
 * This drives the real _archivePass() and _deploymentPass() of ImageVerify,
 * with the real chunk-index.php child, on real folders and a real database.
 * Three things are doubles: setpriv (it logs the pool UUID and the arguments of
 * each child, and runs it as the caller), findmnt (the UUID of a folder is in
 * the file <folder>.uuid beside it) and the HTTPS transport to the main
 * server (the report goes to the real NodeReportEndpoint in this process).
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
use FOG\Service\DbArchiveWrites;
use FOG\Service\ImageVerify;
use FOG\Util\ImageArchiveStore;
use FOG\Util\ImageChunker;
use FOG\Util\StoragePaths;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image archive pools: FOG_TEST_DSN not set\n";
    exit(0);
}
if (8 !== PHP_INT_SIZE || !is_executable('/bin/sh')) {
    echo "SKIP the chunker needs 64-bit PHP, and the test needs /bin/sh\n";
    exit(0);
}
require __DIR__ . '/lib/node-report-rig.php';

const POOLS_UUID = 'archive-pools';
const POOLS_SERVER = 'fog-archive-pools';
const POOLS_DISK = 'abcd-1234';

$pdo = nodeReportRigOpen('archive_pools');
$t = new FogChecks();

/**
 * ImageVerify with the doubles, and a hook between the check of a pool and
 * the work on its rows.
 */
class PoolPassWorker extends ImageVerify
{
    /** @var bool whether the main server answers a storage node */
    public static $isMainUp = true;
    /** @var string the folder of the setpriv and findmnt doubles */
    public static $stubs = '';
    /** @var callable|null makes the writer of a storage node; null for the main server */
    public static $node = null;
    /** @var callable|null runs once, after the pass checked a pool */
    public static $between = null;

    public function __construct()
    {
    }

    protected static function _setprivPath($candidates = null)
    {
        return self::$stubs . '/setpriv';
    }

    protected static function _runAsAccount()
    {
        return ['uid' => 4242, 'gid' => 4343, 'name' => 'fogstore', 'dir' => '/'];
    }

    protected static function _chunkIndexScript()
    {
        return dirname(__DIR__) . '/packages/service/lib/chunk-index.php';
    }

    protected static function isStorageNodeInstall()
    {
        return null !== self::$node;
    }

    protected static function archiveWrites(array $nodeIDs)
    {
        // The pass asked findmnt about the pool: its turn has begun.
        if (null !== self::$between && is_file(self::$stubs . '/asked')) {
            $between = self::$between;
            self::$between = null;
            $between();
        }
        return null === self::$node ? new DbArchiveWrites() : (self::$node)($nodeIDs);
    }

    /**
     * Runs one step of the service, and its child to the end.
     */
    public function step(string $method, array $nodes): void
    {
        @unlink(self::$stubs . '/asked');
        $step = new \ReflectionMethod(ImageVerify::class, $method);
        if (PHP_VERSION_ID < 80100) {
            $step->setAccessible(true);
        }
        $step->invoke($this, $nodes);
        for ($until = microtime(true) + 60; null !== $this->chunkIndexProc && microtime(true) < $until; usleep(4000)) {
            $this->reapChunkIndex();
        }
        clearstatcache();
    }

    public function anHourLater(): void
    {
        $this->archivePoolLogged = array_map(static function (int $at): int {
            return $at - ImageArchiveStore::CLAIM_RETRY;
        }, $this->archivePoolLogged);
    }

    /** @return string[] the waiting copies of a root that must go */
    public function toDelete(string $root): array
    {
        return array_map('strval', array_keys($this->archiveDeletePending[$root] ?? []));
    }

    /** @return array<int, array{0: string, 1: int[]}> the root and the pool IDs of each store */
    public function stores(array $nodes): array
    {
        $paths = [];
        foreach ($nodes as $node) {
            $paths[$node->ftppath][] = $node->id;
        }
        $list = new \ReflectionMethod(ImageVerify::class, '_archiveStores');
        if (PHP_VERSION_ID < 80100) {
            $list->setAccessible(true);
        }
        $stores = $list->invoke($this, $paths);
        ksort($stores, SORT_STRING);
        return array_map(static function (array $store): array {
            return [$store['root'], $store['pools'] ? array_keys($store['pools']) : $store['poolIDs']];
        }, array_values($stores));
    }
}

/**
 * The nodes, pools and generations of one case, in folders of its own. The
 * generation of a row of image 10 is also its ID.
 */
final class PoolWorld
{
    /** @var PoolPassWorker */
    public $worker;
    /** @var string */
    public $dir;
    /** @var object[] */
    public $nodes = [];
    /** @var int the most children that one pass started */
    public $most = 0;
    /** @var string the log of the service */
    private static $log = '';
    /** @var \PDO */
    private $pdo;

    public function __construct(\PDO $pdo, string $work)
    {
        foreach (['imageRestore', 'imageDeploySources', 'imageManifestFiles', 'imageArchive', 'imageArchiveStats',
            'imageOnNode', 'storageNodePaths', 'nodeIdentities', 'nfsGroupMembers'] as $table) {
            $pdo->exec("DELETE FROM `$table`");
        }
        $this->pdo = $pdo;
        $this->dir = $work . '/' . uniqid('case', false);
        mkdir($this->dir);
        $this->worker = new PoolPassWorker();
        PoolPassWorker::$node = null;
        PoolPassWorker::$between = null;
        self::$log = $this->dir . '.log';
        FogTestHarness::setStatic('ImageVerify', 'log', self::$log);
    }

    /** @return string[] */
    public static function lines(): array
    {
        return array_values(array_filter(explode("\n", (string)@file_get_contents(self::$log))));
    }

    public function claim(string $root, string $machine = ''): void
    {
        $folder = $root . '/.chunks/' . POOLS_SERVER;
        is_dir($folder) || mkdir($folder, 0755, true);
        file_put_contents($folder . '/owner', ImageArchiveStore::ownerLine(
            POOLS_UUID,
            '' === $machine ? ImageArchiveStore::localMachineId() : $machine,
            'host'
        ));
    }

    /** @return string the node's own folder; nothing gives it a UUID */
    public function node(int $id, string $name, bool $isClaimed = true, bool $isNas = false): string
    {
        $root = $this->dir . '/' . $name;
        mkdir($root);
        touch($root . '/.mntcheck');
        $isClaimed && $this->claim($root);
        nodeReportRigNode($this->pdo, $id, 1, 1 === $id);
        $this->pdo->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmFTPPath = ?, ngmIsExternal = ? WHERE ngmID = ?')
            ->execute([$root, $root, (int)$isNas, $id]);
        $this->nodes[] = (object)['id' => $id, 'ftppath' => $root, 'name' => 'node' . $id];
        return $root;
    }

    /** @return string the root of the pool */
    public function pool(int $id, int $nodeID, string $name, bool $isClaimed = true, bool $isEnabled = true): string
    {
        $root = $this->dir . '/' . $name;
        if (!is_dir($root)) {
            mkdir($root);
            touch($root . '/.mntcheck');
            file_put_contents($root . '.uuid', POOLS_DISK . "\n");
            $isClaimed && $this->claim($root);
        }
        $this->record($id, $nodeID, $root, $root, $isEnabled, POOLS_DISK);
        return $root;
    }

    public function record(int $id, int $nodeID, string $path, string $ftp, bool $isEnabled, ?string $uuid): void
    {
        $this->pdo->prepare(
            'INSERT INTO storageNodePaths (snpID, snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID)'
            . ' VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$id, $nodeID, $path, $ftp, (int)$isEnabled, $uuid]);
    }

    /** Puts a waiting copy in a root. */
    public function copy(int $id, string $root): string
    {
        $folder = $root . '/' . self::waiting($id);
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/d1.mbr', "mbr $id");
        file_put_contents($folder . '/d1p1.img', str_repeat(hash('sha256', "generation $id", true), 3000));
        return $folder;
    }

    public static function waiting(int $id): string
    {
        return ImageArchiveStore::pendingPrefix(POOLS_SERVER) . "path10.img10.gen$id";
    }

    /** One row; with $root also its waiting copy there. */
    public function row(int $id, int $nodeID, ?int $poolID, string $state, string $root = ''): void
    {
        '' === $root || $this->copy($id, $root);
        $this->pdo->prepare(
            'INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaPathID, iaState, iaPendingPath)'
            . ' VALUES (?, 10, ?, ?, ?, ?, ?)'
        )->execute([$id, $id, $nodeID, $poolID, $state, 'archived' === $state ? '' : self::waiting($id)]);
    }

    /** One row whose copy is stored already. */
    public function stored(int $id, int $nodeID, ?int $poolID, string $state, string $root): void
    {
        $this->copy($id, $root);
        (new ImageArchiveStore($root, POOLS_SERVER, static function ($line): void {
        }))->ingest(self::waiting($id), 10, $id);
        $this->row($id, $nodeID, $poolID, $state);
        $this->pdo->exec("UPDATE imageArchive SET iaPendingPath = '' WHERE iaID = $id");
    }

    /** The next steps; returns the children: [pool UUID or 'none', root, argument, ...]. */
    public function passes(int $count = 1, string $method = '_archivePass'): array
    {
        $all = [];
        while ($count-- > 0) {
            @unlink(PoolPassWorker::$stubs . '/launches');
            $this->worker->step($method, $this->nodes);
            $lines = array_filter(explode("\n", (string)@file_get_contents(PoolPassWorker::$stubs . '/launches')));
            $this->most = max($this->most, count($lines));
            foreach ($lines as $line) {
                $all[] = explode('|', $line);
            }
        }
        return $all;
    }

    /** @return array<int, string> generation => state */
    public function states(): array
    {
        return $this->pdo->query('SELECT iaID, iaState FROM imageArchive ORDER BY iaID')->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** Every column of every row that the pass can write. */
    public function database(): array
    {
        $all = [];
        foreach (['imageArchive', 'imageManifestFiles', 'imageArchiveStats'] as $table) {
            $all[] = $this->pdo->query("SELECT * FROM `$table`")->fetchAll(\PDO::FETCH_ASSOC);
        }
        return $all;
    }

    /**
     * Everything below a folder: the inode, size and time of each file, and the
     * name of each folder. Not stats.json: a sweep writes the time in it.
     */
    public static function tree(string $dir): array
    {
        $tree = [];
        foreach (is_dir($dir) ? new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        ) : [] as $path => $entry) {
            $stat = lstat((string)$path);
            if (POOLS_SERVER . '/stats.json' !== basename(dirname((string)$path)) . '/' . basename((string)$path)) {
                $tree[substr((string)$path, strlen($dir))] = $entry->isDir() && !$entry->isLink()
                    ? 'folder'
                    : [$stat['mode'], $stat['ino'], $stat['size'], $stat['mtime']];
            }
        }
        ksort($tree);
        return $tree;
    }

    /** Whether a generation is stored whole in a root, and its copy is gone. */
    public static function isStored(string $root, int $id): bool
    {
        return null !== ImageArchiveStore::readDone($root, POOLS_SERVER, 10, $id)
            && count((array)glob(str_replace(['[', ' '], ['\[', '\ '], $root) . '/.chunks/' . POOLS_SERVER . '/store/*/*/*')) > 0
            && !file_exists($root . '/' . self::waiting($id));
    }

    /** How many log lines have each of some texts. */
    public static function logged(string ...$texts): int
    {
        return count(array_filter(self::lines(), static function (string $line) use ($texts): bool {
            foreach ($texts as $text) {
                if (false === strpos($line, $text)) {
                    return false;
                }
            }
            return true;
        }));
    }
}

if ('' === ImageArchiveStore::localMachineId()) {
    $t->skip('this machine has no id');
}
$work = (string)tempnam(sys_get_temp_dir(), 'fogpools');
unlink($work);
mkdir($work);
$work = (string)realpath($work);
register_shutdown_function(static function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});
$stubs = PoolPassWorker::$stubs = $work . '/stubs';
mkdir($stubs);
file_put_contents($stubs . '/findmnt', "#!/bin/sh\nfor root; do :; done\n: > '$stubs/asked'\ncat \"\$root.uuid\" 2>/dev/null\n");
// 'before' is the disk or the machine that fails as the child starts.
file_put_contents($stubs . '/setpriv', <<<SH
#!/bin/sh
while [ "\$1" != '--' ]; do shift; done
shift
{
    printf '%s' "\${FOG_POOL_UUID-none}"
    n=0
    for arg; do n=\$((n + 1)); [ \$n -le 3 ] || printf '|%s' "\$arg"; done
    printf '\\n'
} >> '$stubs/launches'
PATH='$stubs':\$PATH
[ ! -f '$stubs/before' ] || . '$stubs/before'
exec "\$@"

SH);
chmod($stubs . '/findmnt', 0755);
chmod($stubs . '/setpriv', 0755);
putenv('PATH=' . $stubs . ':' . getenv('PATH'));
$before = static function (string $script) use ($stubs): void {
    file_put_contents($stubs . '/before', "rm '$stubs/before'\n$script\n");
};

ImageVerify::$auditSink = static function (array $row): void {
};
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('FOG_UUID', '" . POOLS_UUID . "'), ('IMAGEARCHIVEGENERATIONS', '50')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', 'arrow-down')");
foreach ([10 => 1, 20 => 0, 21 => 0] as $image => $isEnabled) {
    nodeReportRigImage($pdo, $image, 90, $isEnabled);
    $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES ($image, 1, 1)");
}
$pdo->exec('UPDATE images SET imageOSID = 9');
$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Single Disk', 'n')");
$manifest = static function (int $id): array {
    return array_keys((new ImageManifestFileManager())->forGeneration(10, $id));
};
// The own folder keeps the generations of every store of its nodes, so a new
// one anywhere gives it one more sweep, as before.
$ofPools = static function (array $children): array {
    return array_values(array_filter($children, static function (array $child): bool {
        return ['none', 'own', 'archive-sweep'] !== [$child[0], basename($child[1]), $child[2]];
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
$t->check('a pool is claimed and its copy ingested, each with the UUID of the pool, and then it gets no sweep; got '
    . json_encode($children), [
        [POOLS_DISK, $pool, 'archive-claim', POOLS_SERVER, POOLS_UUID],
        [POOLS_DISK, $pool, 'archive-ingest', POOLS_SERVER, POOLS_UUID, PoolWorld::waiting(7), '10', '7']
    ] === $ofPools($children));
$t->check('the row is archived, with its size', 'archived' === $w->states()[7]
    && (int)$pdo->query('SELECT iaBytes FROM imageArchive WHERE iaID = 7')->fetchColumn() > 0);
$t->check('its chunks and its recipe are in the pool, whose path has a space', PoolWorld::isStored($pool, 7));
$t->check('no other store changed', $trees === [PoolWorld::tree($own), PoolWorld::tree($other)]);
$t->check('its checksums are recorded', ['d1.mbr', 'd1p1.img'] === $manifest(7));
$t->check('the log names the generation and the pool', 1 === PoolWorld::logged('Archived generation 7 of image ID 10 on ' . $pool));
$t->check('the statistics of a pool come with its sweep, not now', !file_exists($pool . '/.chunks/' . POOLS_SERVER . '/stats.json'));

// ---- 2. No file of a pool is deleted. --------------------------------------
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
$tree = PoolWorld::tree($pool);
$t->check('a deleting row and a copy that must go start no child in a pool', [] === $ofPools($w->passes(4)));
$t->check('and every file stays', $tree === PoolWorld::tree($pool));
$states = $w->states();
$t->check('a deleting row with files stays: a recipe, a copy, and a copy with a kept copy of another image; got ' . json_encode($states),
    ['deleting', 'deleting', 'deleting'] === [$states[7] ?? '', $states[8] ?? '', $states[9] ?? '']);
$t->check('a deleting row with no files goes, with its checksums', !isset($states[11]) && [] === $manifest(11));
$t->check('a stored copy that could not be deleted is archived', 'archived' === $states[12]);
$listed = $w->worker->toDelete($pool);
sort($listed);
$waiting = array_map([PoolWorld::class, 'waiting'], [12, 8, 9]);
$t->check('the copies that must go are listed for the sweep; got ' . json_encode($listed), $waiting === $listed);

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
    [1 => 'archived', 2 => 'deleting', 3 => 'archived'] === $w->states() && [] !== $manifest(3));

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
$before('ulimit -c 0; ulimit -f 20');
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
$t->check('a copy that waits in it is stored', [[POOLS_DISK, 'pool', 'archive-claim'], [POOLS_DISK, 'pool', 'archive-ingest']]
    === $modes($w->passes(4)) && [1 => 'archived'] === $w->states());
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
