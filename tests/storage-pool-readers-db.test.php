<?php
/**
 * The readers of an image folder use the storage pool of the image (#3996).
 *
 * THE RISK. An image on an extra pool has its files there. A reader that looks
 * in the main folder of the node says that they are gone, or takes the file of
 * another image with the same folder name.
 *
 *  1. WimImport: place(), read() and import() of an image on a pool touch only
 *     that pool. The node has two pools, one with a space in its path and an
 *     FTP path of its own.
 *  2. Another image counts only in the same pool and with an equal path.
 *  3. A pool that is not mounted is refused right after the connect, before
 *     the first read. One that is off or moves is refused before it, and so is
 *     a failed query. No folder is made.
 *  4. A node with no extra pool works as before, with no check of a mount.
 *  5. ChunkIndexOverview finds the root that StoragePaths::placement() gives.
 *
 * Runs the real classes. The SSH session works on the local disk. The mount
 * check is the real one: its command runs in a shell, with a findmnt that reads
 * the UUID from a file in the pool.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/storage-pool-readers-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Util\ChunkIndexOverview;
use FOG\Util\StoragePaths;
use FOG\Util\WimImport;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage pool readers: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/wim-file.php';

$t = new FogChecks();
$pdo = efdBoot('storage_pool_readers');
$pdo->exec("SET SESSION sql_mode = ''");
error_reporting(E_ERROR | E_PARSE);
require_once __DIR__ . '/lib/wim-import-ssh.php';

/** The session of the WIM tests. It logs its calls, and it has a shell. */
class SprSsh extends WidSsh
{
    /** @var string[] 'connect', 'mount' or a path, in the order of the calls */
    public static $calls = [];
    /** @var string the folder with the findmnt of this test */
    public static $bin = '';
    /** @var int the mount checks that find the pool, then it is gone */
    public static $mounts = PHP_INT_MAX;

    /**
     * @phpstan-impure
     *
     * @return string[]
     */
    public static function calls(): array
    {
        return self::$calls;
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$calls[] = 'connect';
        return parent::connect($host, $port, $autologin, $connectmethod);
    }
    public function __call($func, $args)
    {
        if ('exec' !== $func) {
            self::$calls[] = $args[0];
            return parent::__call($func, $args);
        }
        self::$calls[] = 'mount';
        $bin = self::$mounts-- > 0 ? self::$bin : self::$bin . '/gone';
        return popen('exec 2>/dev/null; PATH=' . escapeshellarg($bin) . ':"$PATH"; ' . $args[0], 'r');
    }
    public function sftpUrl($path)
    {
        self::$calls[] = $path;
        return parent::sftpUrl($path);
    }
    public function sftp_chmod($path, $mode)
    {
        self::$calls[] = $path;
        return parent::sftp_chmod($path, $mode);
    }
    public function listDir($path)
    {
        self::$calls[] = $path;
        return parent::listDir($path);
    }
}

$base = tempnam(sys_get_temp_dir(), 'spr');
unlink($base);
mkdir($base);
$base = (string)realpath($base);
register_shutdown_function('widRemove', $base);
ini_set('error_log', "$base.log");
register_shutdown_function('widRemove', "$base.log");
$main = "$base/images";
$pool = "$base/data pool";
$alias = "$base/ftp name";
$third = "$base/data3";
SprSsh::$bin = "$base/bin";
mkdir(SprSsh::$bin);
mkdir(SprSsh::$bin . '/gone');
// The last argument is the path.
file_put_contents(SprSsh::$bin . '/findmnt', "#!/bin/sh\nfor path; do :; done\ncat \"\$path/uuid\"\n");
file_put_contents(SprSsh::$bin . '/gone/findmnt', "#!/bin/sh\necho root-disk\n");
chmod(SprSsh::$bin . '/findmnt', 0755);
chmod(SprSsh::$bin . '/gone/findmnt', 0755);

FogTestHarness::setStatic('FOGBase', 'FOGSSH', new SprSsh());
// The node is this host, so no probe asks if it is up.
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec("INSERT INTO `architectures` (`archID`, `archName`) VALUES (1, 'x86_64')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'Everything', 'all')"
);

// Node 1 has the main folder, the pool 2 and the pool 3. Each has the folder
// Win11-wim with an image.wim of its own. Image 1 is on pool 2, image 2 with
// the same path is in the main folder.
$seed = static function () use ($pdo, $main, $pool, $alias, $third) {
    foreach ([$main, $pool, $alias, $third] as $store) {
        widRemove($store);
    }
    foreach ([$main => 'In the main folder', $pool => 'In pool 2', $third => 'In pool 3'] as $store => $name) {
        mkdir("$store/Win11-wim", 0755, true);
        file_put_contents("$store/Win11-wim/image.wim", wimFile([wimImage(1, $name, 'Professional')]));
        chmod("$store/Win11-wim/image.wim", 0600);
    }
    symlink($pool, $alias);
    file_put_contents("$pool/uuid", "aaaa-0002\n");
    file_put_contents("$third/uuid", "aaaa-0003\n");
    foreach ([
        'nfsGroupMembers', 'storageNodePaths', 'imageOnNode', 'images', 'imageGroupAssoc', 'imageManifestFiles', 'imageVerifications',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`)'
        . " VALUES (1, 'node1', 1, '1', ?, ?, '1', '127.0.0.1', 'u', 'p')"
    )->execute([$main, $main]);
    $add = $pdo->prepare(
        'INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpDefault`, `snpFilesystemUUID`)'
        . ' VALUES (?, 1, ?, ?, ?, ?)'
    );
    $add->execute([1, $main, $main, 1, null]);
    $add->execute([2, $pool, $alias, null, 'aaaa-0002']);
    $add->execute([3, $third, $third, null, 'aaaa-0003']);
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . " `imageEngine`, `imageGeneration`, `imageEnabled`) VALUES (1, 'Win11-wim', 'Win11-wim', 1, 1, 1, 'wim', 4, '1'),"
        . " (2, 'Other', 'Win11-wim', 1, 1, 1, 'partclone', 1, '1')"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1)');
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 1, 2)');
    WidSsh::$fail = '';
    WidSsh::$onRead = null;
    WidSsh::$dropped = false;
    WidSsh::$connects = WidSsh::$reads = WidSsh::$open = 0;
    SprSsh::$calls = [];
    SprSsh::$mounts = PHP_INT_MAX;
};
$sql = static function (string $text) use ($pdo) {
    return static function () use ($pdo, $text) {
        $pdo->exec($text);
    };
};
// What a call answers, or 'code text' of what it throws.
$ask = static function (string $call) {
    try {
        return 'import' === $call ? WimImport::import(1, 1) : WimImport::$call(1);
    } catch (\Exception $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
// Every path in the stores with its mode, and the rows that an import writes.
$world = static function () use ($pdo, $base) {
    clearstatcache();
    $all = [];
    foreach (array_keys(iterator_to_array(new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST
    ))) as $path) {
        // The FTP path is a link, and it can point to nothing.
        $all[$path] = lstat($path)['mode'];
    }
    ksort($all);
    foreach (['images' => 'imageID', 'imageVerifications' => 'ivID'] as $table => $key) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY `$key`")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
// The paths that the session used outside a store.
$outside = static function (string $store): array {
    return array_values(array_filter(SprSsh::calls(), static function (string $call) use ($store): bool {
        return '/' === $call[0] && 0 !== strpos($call . '/', $store . '/');
    }));
};
$modeOf = static function (string $store): int {
    clearstatcache();
    return fileperms("$store/Win11-wim/image.wim") & 07777;
};

// ------------------------------------------------- 1. An image on a pool

$seed();
$got = $ask('place');
$t->check('WIM: the tab shows the folder in the pool: ' . json_encode($got), "$alias/Win11-wim" === ($got['folder'] ?? null));
$t->check('and that makes no session', 0 === WidSsh::$connects);
$got = $ask('read');
$t->check(
    'WIM: read() reads the file in the pool: ' . json_encode($got),
    "$alias/Win11-wim" === ($got['folder'] ?? null) && 'In pool 2' === ($got['editions'][0]['name'] ?? null)
);
$t->check('and nothing outside of it: ' . json_encode($outside($alias)), [] === $outside($alias));
$t->check('the mount is checked right after the connect', ['connect', 'mount'] === array_slice(SprSsh::calls(), 0, 2));
SprSsh::$calls = [];
$got = $ask('import');
$t->check('WIM: import() takes the file in the pool: ' . json_encode($got), 'In pool 2' === ($got['name'] ?? null));
$t->check(
    'and writes in that pool only: ' . json_encode($outside($alias)),
    [] === $outside($alias) && 0604 === $modeOf($pool) && 0600 === $modeOf($main) && 0600 === $modeOf($third)
);
$t->check('and checks the mount right after its connect', ['connect', 'mount'] === array_slice(SprSsh::calls(), 0, 2));
$t->check('the session is closed', 0 === WidSsh::$open);

foreach (['read', 'import'] as $call) {
    $seed();
    widRemove("$pool/Win11-wim");
    $before = $world();
    $got = $ask($call);
    $t->check(
        "$call(): a file in the main folder is not the one of the image: " . json_encode($got),
        "409 There is no image.wim in $alias/Win11-wim on the storage node node1. Copy the file there with that name." === $got
            && $before === $world()
    );
}
$seed();
$pdo->exec('UPDATE `imageOnNode` SET `ionPathID` = 3');
$got = $ask('import');
$t->check('an image on the other pool of the node uses that one: ' . json_encode($got), 'In pool 3' === ($got['name'] ?? null));
$seed();
$pdo->exec('DELETE FROM `imageOnNode`');
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = NULL');
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = 1 WHERE `snpID` = 3');
$pdo->exec('UPDATE `images` SET `imagePath` = \'elsewhere\' WHERE `imageID` = 2');
$got = $ask('import');
$t->check(
    'an image with no pool of its own uses the default one: ' . json_encode($got),
    'In pool 3' === ($got['name'] ?? null) && 'mount' === SprSsh::calls()[1]
);

// ------------------------------------------------------ 2. Another image

$taken = "409 Another image uses the folder $alias/Win11-wim. Give this image a folder of its own.";
foreach ([
    'on the same pool' => ['UPDATE `images` SET `imagePath` = \'/win11-WIM/\' WHERE `imageID` = 2', 2, $taken],
    'on another pool' => ['SET @none = 1', 3, 'In pool 2'],
    'in a folder below' => ['UPDATE `images` SET `imagePath` = \'Win11-wim/below\' WHERE `imageID` = 2', 2, 'In pool 2'],
] as $what => list($change, $onPool, $want)) {
    $seed();
    $pdo->exec($change);
    $pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (2, 1, $onPool)");
    $got = $ask('import');
    $t->check("another image $what: " . json_encode($got), $want === ($got['name'] ?? $got));
}

// ------------------------------------------------- 3. A pool that is not there

$notMounted = '409 The storage pool is not mounted';
foreach ([
    // An empty folder is left where the pool was.
    'no mount' => static function () use ($pool) {
        widRemove($pool);
        mkdir($pool);
    },
    'another disk' => static function () use ($pool) {
        file_put_contents("$pool/uuid", "bbbb-0002\n");
    },
    'no folder' => static function () use ($pool) {
        widRemove($pool);
    },
    'an FTP path with another folder behind it' => static function () use ($alias, $main) {
        unlink($alias);
        symlink($main, $alias);
    },
] as $what => $change) {
    foreach (['read', 'import'] as $call) {
        $seed();
        $change();
        $before = $world();
        $got = $ask($call);
        $t->check(
            "$call(), $what: " . json_encode([$got, SprSsh::calls()]),
            $notMounted === $got && ['connect', 'mount'] === SprSsh::calls() && 0 === WidSsh::$open
        );
        $t->check("$call(), $what: nothing is made or changed", $before === $world());
    }
}
$log = (string)file_get_contents("$base.log");
$t->check('the log names the node and the pool', false !== strpos($log, "storage node node1: the storage pool $pool is not mounted"));

foreach ([
    'a pool that is off' => ['UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 2', "409 Assigned storage path $pool is unavailable on this node."],
    'an image that moves' => ['UPDATE `imageOnNode` SET `ionMoving` = 1', '409 The image is being moved on this storage node.'],
    'a pool with no UUID' => [
        'UPDATE `storageNodePaths` SET `snpFilesystemUUID` = NULL WHERE `snpID` = 2', '409 The capture storage pool is unavailable.'
    ],
    'a default pool that is off' => [
        'DELETE FROM `imageOnNode`; UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 1',
        "409 Default storage path $main is unavailable."
    ],
] as $what => list($change, $want)) {
    foreach (['place', 'read', 'import'] as $call) {
        $seed();
        array_map([$pdo, 'exec'], explode('; ', $change));
        $before = $world();
        $got = $ask($call);
        $t->check(
            "$call(), $what: refused before a session: " . json_encode($got),
            $want === $got && [] === SprSsh::calls() && $before === $world()
        );
    }
}
$seed();
$before = $world();
$pdo->exec('RENAME TABLE `imageOnNode` TO `gone_imageOnNode`');
foreach (['place', 'read', 'import'] as $call) {
    $got = $ask($call);
    $t->check(
        "$call(), a failed query: refused with no detail: " . json_encode($got),
        is_string($got) && 0 === strpos($got, '500 ') && false === strpos($got, 'imageOnNode') && [] === SprSsh::calls()
    );
}
$pdo->exec('RENAME TABLE `gone_imageOnNode` TO `imageOnNode`');
$t->check('and nothing is changed', $before === $world());

// The mount goes away with the session. The second session, which puts the
// modes back, must not touch the folder that is there then.
$seed();
chmod("$pool/Win11-wim", 0700);
WidSsh::$fail = 'drops after chmod';
SprSsh::$mounts = 1;
$ask('import');
$t->check(
    'a pool that is gone gets no mode back: ' . json_encode(SprSsh::calls()),
    ['connect', 'mount'] === array_slice(SprSsh::calls(), -2) && 0 === WidSsh::$open
        && false !== strpos((string)file_get_contents("$base.log"), "the mode of $alias/Win11-wim was not put back to 700")
);

// --------------------------------------------- 4. A node with no extra pool

foreach ([
    'no pool at all' => ['DELETE FROM `imageOnNode`', 'DELETE FROM `storageNodePaths`'],
    'its own folder as the only pool' => ['DELETE FROM `imageOnNode`', 'DELETE FROM `storageNodePaths` WHERE `snpID` > 1'],
    'the image on its own folder' => ['UPDATE `imageOnNode` SET `ionPathID` = 1'],
] as $what => $changes) {
    $seed();
    array_map([$pdo, 'exec'], $changes);
    $got = $ask('import');
    $t->check(
        "$what: another image in the main folder counts: " . json_encode($got),
        "409 Another image uses the folder $main/Win11-wim. Give this image a folder of its own." === $got
    );
    $pdo->exec('UPDATE `images` SET `imagePath` = \'elsewhere\' WHERE `imageID` = 2');
    $got = [$ask('place')['folder'] ?? null, $ask('read')['folder'] ?? null, $ask('import')['name'] ?? null];
    $t->check(
        "$what: the main folder, and no check of a mount: " . json_encode($got),
        ["$main/Win11-wim", "$main/Win11-wim", 'In the main folder'] === $got
            && !in_array('mount', SprSsh::calls(), true) && [] === $outside($main)
    );
}

// ------------------------------------------- 5. The list of chunk indexes

// The list reads all placements in one query, so its rules are a second copy.
// Each case asks StoragePaths::placement() for the same image.
$copies = new \ReflectionMethod(ChunkIndexOverview::class, 'copies');
if (PHP_VERSION_ID < 80100) {
    $copies->setAccessible(true);
}
$external = 'UPDATE `nfsGroupMembers` SET `ngmIsExternal` = 1';
$noImage = 'DELETE FROM `imageOnNode`';
$toThird = 'UPDATE `storageNodePaths` SET `snpDefault` = NULL; UPDATE `storageNodePaths` SET `snpDefault` = 1 WHERE `snpID` = 3';
foreach ([
    'on a pool' => ['SET @none = 1', $pool, ''],
    'on the main folder by choice' => ['UPDATE `imageOnNode` SET `ionPathID` = 1', $main, ''],
    'no pools' => ["$noImage; DELETE FROM `storageNodePaths`", $main, ''],
    'the default is the main folder' => [$noImage, $main, ''],
    'the default is a pool' => ["$noImage; $toThird", $third, ''],
    'on a pool that is off' => ['UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 2', null, 'disabled'],
    'a default pool that is off' => ["$noImage; UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 1", null, 'disabled'],
    'it moves' => ['UPDATE `imageOnNode` SET `ionMoving` = 1', null, 'unknown'],
    'it moves from a pool that is off' => [
        'UPDATE `imageOnNode` SET `ionMoving` = 1; UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 2', null, 'unknown'
    ],
    'an external node' => ["$noImage; $toThird; $external", $main, ''],
    'on a pool of a node that is external now' => [$external, null, 'disabled'],
    'on the main folder by choice, and external now' => ["UPDATE `imageOnNode` SET `ionPathID` = 1; $external", $main, ''],
] as $what => list($change, $root, $refusal)) {
    $seed();
    // The FTP path of the main folder has another name than its root path.
    foreach (['`nfsGroupMembers` SET `ngmFTPPath`', '`storageNodePaths` SET `snpFtpPath`'] as $column) {
        $pdo->prepare("UPDATE $column = ? WHERE " . (strpos($column, 'snp') ? '`snpID` = 1' : '1 = 1'))->execute(["$main/."]);
    }
    array_map([$pdo, 'exec'], explode('; ', $change));
    try {
        $placed = StoragePaths::placement(new Image(1), new StorageNode(1));
        $placed = $placed[$placed['managed'] ? 'path' : 'ftppath'];
    } catch (\RuntimeException $e) {
        $placed = null;
    }
    $row = array_column($copies->invoke(null, 5), null, 'iid')[1];
    $want = $main === $root ? "$main/." : $root;
    $t->check(
        "chunk index list, $what: " . json_encode([$row['root'], $row['refusal'], $placed]),
        $want === $row['root'] && $placed === $row['root']
            && (null !== $row['root'] || $refusal === $row['refusal'])
    );
}
$t->finish();
