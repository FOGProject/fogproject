<?php
/**
 * One pass of the archive step over real storage pools, for the tests of the
 * pools of a storage node (#3999, #4000).
 *
 * It drives the real methods of ImageVerify, with the real chunk-index.php
 * child, on real folders and a real database. Three things are doubles:
 * setpriv (it logs the pool UUID and the arguments of each child, and runs it
 * as the caller), findmnt (the UUID of a folder is in the file <folder>.uuid
 * beside it) and, for a storage node, the HTTPS transport to the main server.
 *
 * Needs FOG_TEST_DSN, and a machine with an id, 64-bit PHP and /bin/sh. Each
 * database and each work folder is per run.
 *
 * Returns [the database, the checks, the work folder, $before]. $before runs a
 * shell script as the next child starts, or the next one with a given mode: a
 * disk or a machine that fails then.
 */

use FOG\Service\DbArchiveWrites;
use FOG\Service\ImageVerify;
use FOG\Util\ImageArchiveStore;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP: FOG_TEST_DSN not set\n";
    exit(0);
}
if (8 !== PHP_INT_SIZE || !is_executable('/bin/sh')) {
    echo "SKIP: the chunker needs 64-bit PHP, and the test needs /bin/sh\n";
    exit(0);
}
require __DIR__ . '/node-report-rig.php';

const POOLS_UUID = 'archive-pools';
const POOLS_SERVER = 'fog-archive-pools';
const POOLS_DISK = 'abcd-1234';

// First: the classes below extend one of FOG.
$pdo = nodeReportRigOpen('pools');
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
        return dirname(__DIR__, 2) . '/packages/service/lib/chunk-index.php';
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
    public function step(string $method, ...$args): void
    {
        @unlink(self::$stubs . '/asked');
        $step = new \ReflectionMethod(ImageVerify::class, $method);
        if (PHP_VERSION_ID < 80100) {
            $step->setAccessible(true);
        }
        $step->invoke($this, ...$args);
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
        // [3] is the time of a sweep that failed.
        foreach ($this->archiveSwept as $root => $last) {
            if (isset($last[3])) {
                $this->archiveSwept[$root][3] -= ImageArchiveStore::CLAIM_RETRY;
            }
        }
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

    /** Puts a waiting copy in a root. $shared is a file that other copies can have too. */
    public function copy(int $id, string $root, string $shared = ''): string
    {
        $folder = $root . '/' . self::waiting($id);
        mkdir($folder, 0755, true);
        file_put_contents($folder . '/d1.mbr', "mbr $id");
        file_put_contents($folder . '/d1p1.img', str_repeat(hash('sha256', "generation $id", true), 3000));
        '' === $shared || file_put_contents($folder . '/d1p2.img', str_repeat(hash('sha256', $shared, true), 3000));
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
    public function stored(int $id, int $nodeID, ?int $poolID, string $state, string $root, string $shared = ''): void
    {
        $this->copy($id, $root, $shared);
        (new ImageArchiveStore($root, POOLS_SERVER))->ingest(self::waiting($id), 10, $id);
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
            $children = self::children();
            $this->most = max($this->most, count($children));
            $all = array_merge($all, $children);
        }
        return $all;
    }

    /** @return array<int, string[]> the children since the log of them was deleted */
    public static function children(): array
    {
        return array_map(static function (string $line): array {
            return explode('|', $line);
        }, array_values(array_filter(explode("\n", (string)@file_get_contents(PoolPassWorker::$stubs . '/launches')))));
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
$before = static function (string $script, string $mode = '') use ($stubs): void {
    file_put_contents($stubs . '/before', "case \"\$*\" in *'$mode'*) rm '$stubs/before'\n$script;; esac\n");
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
return [$pdo, $t, $work, $before];
