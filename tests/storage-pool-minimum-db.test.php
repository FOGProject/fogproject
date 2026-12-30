<?php
/**
 * The minimum free space of a storage pool stops new image data (#4097).
 *
 *  1. StoragePools::spaceRefusal(): a pool of this machine, of another node, and
 *     the node's own folder. Only a known value below the minimum refuses.
 *  2. A capture is refused before its task is made. A deploy is not. Only a
 *     service and a user who may see the node read the path and the numbers
 *     (#4423).
 *  3. A push asks once for each target, before it deletes a file.
 *  4. A pull asks once, before its first file, and waits. The link has the
 *     short text, and the service log has the numbers.
 *
 * The free space of this machine is DiskFake::$free. Another node answers
 * through a stub in place of the ssh program. The rest is real: the database,
 * the task writers, replicateItems(), and the pass and the child of a pull.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/storage-pool-minimum-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage pool minimum: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/remote-pull-fixture.php';
require_once __DIR__ . '/lib/replicate-items-harness.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';
require_once __DIR__ . '/lib/findmnt-stub.php';

use FOG\Exception\DeployRefused;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Items\User;
use FOG\Managers\FileHashManager;
use FOG\Router\Route;
use FOG\Service\FOGService;
use FOG\Service\ImagePull;
use FOG\Service\SyncReplicator;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;

const GIB = 1073741824;
const MINIMUM = 50 * GIB;

/** The free space of this machine. */
final class DiskFake
{
    /** @var float|false */
    public static $free = 0.0;
    /** @var string[] each folder that was asked about */
    public static $asked = [];

    /** @return float|false */
    public static function read(string $path)
    {
        self::$asked[] = $path;
        return self::$free;
    }
}

/** An SSH session to a storage node that can take a capture. */
class SpmSsh extends LocalDiskSsh
{
    public function put(...$args)
    {
        return true;
    }
    public function supportsPinnedCapture(string $webroot): bool
    {
        return true;
    }
    public function supportsPoolArchive(string $webroot): bool
    {
        return true;
    }
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        return true;
    }
}

$ctx = rpfBoot('poolmin');
$t = new FogChecks();
$pdo = $ctx['pdo'];
$root = $ctx['root'];
$work = $ctx['work'];

// Every caller gets the real class with one method replaced.
$source = file_get_contents(dirname(__DIR__) . '/packages/web/src/Util/StoragePools.php');
eval(substr(str_replace('class StoragePools extends', 'class RealStoragePools extends', $source), strlen('<?php')));
eval('namespace FOG\Util; class StoragePools extends RealStoragePools {'
    . ' protected static function diskFree(string $path) { return \DiskFake::read($path); } }');

// ---- The other node.
mkdir($work . '/bin');
findmntStub($work . '/bin');
file_put_contents($work . '/key', 'key');
file_put_contents($work . '/bin/ssh', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($work . '/ssh.php') . "\n");
chmod($work . '/bin/ssh', 0755);
file_put_contents($work . '/ssh.php', '<?php require ' . var_export(__DIR__ . '/lib/pool-ssh-stub.php', true) . ';'
    . ' file_put_contents(__DIR__ . "/starts", "x", FILE_APPEND);'
    . ' $size = file_get_contents(__DIR__ . "/size");'
    . ' if ("" === $size) { exit(255); }'
    . ' $text = ""; foreach (array_values(array_filter(explode("\n", stream_get_contents(STDIN)))) as $n => $path) {'
    . ' $text .= PoolSshStub::folder($n + 1, $path, ["size" => $size]); }'
    . ' echo PoolSshStub::whole($text);');
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', $work . '/key');
/** Sets the free space everywhere, null for not known, and forgets what was read. */
$free = static function (?int $bytes) use ($work): void {
    DiskFake::$free = null === $bytes ? false : (float)$bytes;
    DiskFake::$asked = [];
    file_put_contents($work . '/size', null === $bytes ? '' : '9999999999999 1 ' . $bytes);
    file_put_contents($work . '/starts', '');
    foreach (glob(FOG_CACHE_DIR . '/*pool-facts-*') ?: [] as $file) {
        unlink($file);
    }
};
/** How often the free space was read: on this machine, and by ssh. */
$reads = static function () use ($work): array {
    return [count(DiskFake::$asked), (int)filesize($work . '/starts')];
};
@mkdir(FOG_LOG_DIR . '/faults', 0700, true);
$faults = static function (): int {
    clearstatcache();
    return substr_count((string)@file_get_contents(FOG_LOG_DIR . '/faults/faults-service.log'), 'Free space of storage pool');
};

// ---- The database. Node 7 is this machine and node 8 is not. Images 1 and 3
// are on an extra pool, images 2 and 4 in the own folder of the node.
symlink($root, $work . '/alias');
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$add = static function (string $table, array $row) use ($pdo): void {
    $pdo->prepare("INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . '`) VALUES (?' . str_repeat(', ?', count($row) - 1) . ')')
        ->execute(array_values($row));
};
foreach ([7 => ['127.0.0.1', $root, 1], 8 => ['192.0.2.8', '/images', 2]] as $id => [$ip, $path, $group]) {
    $add('nfsGroupMembers', [
        'ngmID' => $id, 'ngmMemberName' => "n$id", 'ngmGroupID' => $group, 'ngmIsMasterNode' => '1', 'ngmIsEnabled' => '1',
        'ngmHostname' => $ip, 'ngmRootPath' => $path, 'ngmFTPPath' => $path, 'ngmUser' => 'u', 'ngmPass' => 'p', 'ngmMaxClients' => 10
    ]);
    $add('nodeIdentities', [
        'niNodeID' => $id, 'niPublicKey' => 'key', 'niFingerprint' => hash('sha256', (string)$id),
        'niSshHostKeys' => 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat('x', 32))
    ]);
}
$pools = [70 => [7, $root, $root], 71 => [7, $root, $work . '/alias'], 80 => [8, '/images', '/images'], 81 => [8, '/pool', '/pool']];
foreach ($pools as $id => [$node, $path, $ftp]) {
    $add('storageNodePaths', [
        'snpID' => $id, 'snpNodeID' => $node, 'snpPath' => $path, 'snpFtpPath' => $ftp, 'snpFilesystemUUID' => 'abcd-1234'
    ]);
}
$pdo->exec("REPLACE INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttType`, `ttIsAccess`, `ttKernelArgs`)"
    . " VALUES (1, 'Deploy', 'd', 'down', 'both', 'type=down'), (2, 'Capture', 'c', 'up', 'host', 'type=up')");
foreach ([1, 2, 3, 4] as $id) {
    $add('images', [
        'imageID' => $id, 'imageName' => "img$id", 'imagePath' => "img$id", 'imageTypeID' => 1, 'imagePartitionTypeID' => 1,
        'imageOSID' => 1, 'imageEnabled' => '1', 'imageArchiveKeep' => 0
    ]);
    $add('imageGroupAssoc', ['igaImageID' => $id, 'igaStorageGroupID' => $id < 3 ? 1 : 2, 'igaPrimary' => 1]);
    $add('hosts', ['hostID' => $id, 'hostName' => "h$id", 'hostImage' => $id]);
    $add('hostMAC', ['hmHostID' => $id, 'hmMAC' => "00:11:22:33:44:0$id", 'hmPrimary' => '1']);
}
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (1, 7, 71), (3, 8, 81)');
$minimum = static function (int $bytes) use ($pdo): void {
    $pdo->exec("UPDATE `storageNodePaths` SET `snpMinFree` = $bytes");
};
$minimum(MINIMUM);
$text = static function (string $path, string $has = '12.00', string $min = '50.00 GiB'): string {
    return "The storage pool $path has $has GiB free, and its minimum is $min.";
};
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new SpmSsh());
// The storage node always answers.
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class extends \FOG\Net\FOGURLRequests {
    public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
    {
        return [true];
    }
});

// ------------------------------------------------------- 1. The question

foreach ([
    'a pool of this machine' => [7, 71, $root, [1, 0]],
    'the own folder of this machine' => [7, null, $root, [1, 0]],
    'a pool of another node' => [8, 81, '/pool', [0, 1]],
    'the own folder of another node' => [8, null, '/images', [0, 1]]
] as $what => [$nodeID, $poolID, $path, $read]) {
    $ask = static function () use ($nodeID, $poolID): ?string {
        return StoragePools::spaceRefusal(new StorageNode($nodeID), $poolID);
    };
    $free(12 * GIB);
    $got = $ask();
    $t->check("$what: below the minimum is refused ($got) " . json_encode($reads()), $text($path) === $got && $read === $reads());
    $ask();
    $t->check("$what: a second question signs in no second time", $read[1] === $reads()[1]);
    $free(MINIMUM - 1);
    $t->check("$what: one byte below the minimum is refused", null !== $ask());
    $free(MINIMUM);
    $t->check("$what: exactly the minimum is not", null === $ask() && $read === $reads());
    $before = $faults();
    $free(0);
    $t->check("$what: a full disk is a known value", null !== $ask() && $before === $faults());
    $free(null);
    $t->check("$what: a free space that is not known is one line, and no refusal", null === $ask() && $before + 1 === $faults());
    $minimum(0);
    $free(0);
    $t->check("$what: with no minimum nothing is read", null === $ask() && [0, 0] === $reads());
    $minimum(PHP_INT_MAX);
    $free(9000 * GIB);
    $t->check("$what: a minimum larger than the disk refuses", null !== $ask());
    $minimum(MINIMUM);
}
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 0 WHERE `snpID` = 80');
$free(12 * GIB);
$t->check('an own folder works while its record is off, so its minimum counts', null !== StoragePools::spaceRefusal(new StorageNode(8), null));
$pdo->exec('UPDATE `storageNodePaths` SET `snpEnabled` = 1');
// The disk is not mounted: the free space is that of another disk.
$pdo->exec("UPDATE `storageNodePaths` SET `snpFilesystemUUID` = 'ffff-0000' WHERE `snpID` = 81");
$t->check('the space of another disk is not that of the pool', null === StoragePools::spaceRefusal(new StorageNode(8), 81));
$pdo->exec("UPDATE `storageNodePaths` SET `snpFilesystemUUID` = 'abcd-1234'");
$pdo->exec('UPDATE `storageNodePaths` SET `snpNodeID` = 9 WHERE `snpID` IN (70, 80)');
$free(0);
$t->check(
    'an own folder with no record has no minimum, and nothing is read',
    null === StoragePools::spaceRefusal(new StorageNode(7), null) && null === StoragePools::spaceRefusal(new StorageNode(8), null)
        && [0, 0] === $reads()
);
$pdo->exec('UPDATE `storageNodePaths` SET `snpNodeID` = FLOOR(`snpID` / 10)');
// A storage node has no key and no host keys, so it knows no other node.
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', $work . '/no-key');
$before = $faults();
$t->check('no key: not known', null === StoragePools::spaceRefusal(new StorageNode(8), 81) && $before + 1 === $faults() && [0, 0] === $reads());
FogTestHarness::setStatic('FOG\\Net\\PoolReader', '_keyFile', $work . '/key');
foreach (['storageNodePaths', 'nodeIdentities'] as $table) {
    $free(0);
    $before = $faults();
    $pdo->exec("RENAME TABLE `$table` TO `gone_$table`");
    $got = StoragePools::spaceRefusal(new StorageNode(8), 81);
    $pdo->exec("RENAME TABLE `gone_$table` TO `$table`");
    $t->check("a failed read of $table: not known, one line", null === $got && $before + 1 === $faults());
}
$disk = new \ReflectionMethod('FOG\Util\RealStoragePools', 'diskFree');
if (PHP_VERSION_ID < 80100) {
    $disk->setAccessible(true);
}
$t->check(
    'the real method reads the disk, and gives false with no warning for a folder that is not there',
    0 < $disk->invoke(null, $work) && false === $disk->invoke(null, $work . '/none')
);

// -------------------------------------------------------- 2. A new task

$tasks = static function () use ($pdo): string {
    return implode(',', $pdo->query(
        "SELECT CONCAT_WS(':', `taskHostID`, `taskTypeID`, `taskNFSMemberID`, IFNULL(`taskCapturePathID`, '-')) FROM `tasks` ORDER BY `taskID`"
    )->fetchAll(\PDO::FETCH_COLUMN));
};
/** Makes a task as the page and the API do. Returns [[refusal or fault, its text], the tasks]. */
$task = static function (string $kind, int $hostID, int $type) use ($pdo, $tasks): array {
    $pdo->exec('DELETE FROM `tasks`');
    $error = ['', ''];
    try {
        ('host' === $kind ? new Host($hostID) : (new Group())->set('name', 'x')->set('hosts', [$hostID]))
            ->createImagePackage(Route::getItem('tasktype', $type), 'Task');
    } catch (\Throwable $e) {
        $error = [DeployRefused::isRefusal($e) ? 'refusal' : 'fault', $e->getMessage()];
    }
    return [$error, $tasks()];
};
$rows = [
    1 => ['a pool of this machine', $root, '7:71'],
    2 => ['the own folder of this machine', $root, '7:-'],
    3 => ['a pool of another node', '/pool', '8:81'],
    4 => ['the own folder of another node', '/images', '8:-']
];
$https = "`ngmServeHttps` = 1, `ngmAcceptUpload` = 1, `ngmTlsPin` = '" . ReplicateItemsHarness::PIN . "'";
foreach (['NFS' => '`ngmServeHttps` = 0, `ngmAcceptUpload` = 0', 'HTTPS' => $https] as $transport => $set) {
    $pdo->exec("UPDATE `nfsGroupMembers` SET $set");
    foreach (['host', 'group'] as $kind) {
        foreach ($rows as $id => [$what, $path, $place]) {
            $label = "$transport, $kind, capture to $what";
            $free(12 * GIB);
            $got = $task($kind, $id, 2);
            $t->check("$label: refused, no task " . json_encode($got), [['refusal', $text($path)], ''] === $got);
            $free(MINIMUM);
            $got = $task($kind, $id, 2);
            $t->check("$label: exactly the minimum works " . json_encode($got), [['', ''], "$id:2:$place"] === $got);
            $free(null);
            $got = $task($kind, $id, 2);
            $t->check("$label: not known goes on " . json_encode($got), [['', ''], "$id:2:$place"] === $got);
        }
    }
}
// Who reads the path and the numbers (#4423). The scope is a listener, as a
// plugin would add it.
$hidden = new \ArrayObject();
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) use ($hidden) {
    if ('storagenode' === $arguments['node'] && in_array((int)$arguments['id'], (array)$hidden, true)) {
        $arguments['allowed'] = false;
    }
});
$short = 'The storage pool of this image is below its minimum free space.';
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
$user = FogTestHarness::getStatic('FOGBase', 'FOGUser');
$perms = FogTestHarness::getStatic('Authorization', '_permCache');
$free(12 * GIB);
foreach ([
    'a user who may see the node' => [new User(1), ['host.task', 'storagenode.view'], [], true, true],
    'a user without storagenode.view' => [new User(1), ['host.task'], [], true, false],
    'a user who may not see this node' => [new User(1), ['host.task', 'storagenode.view'], [7, 8], true, false],
    'a user who may not see another node' => [new User(1), ['host.task', 'storagenode.view'], [9], true, true],
    'a computer' => [new User(), [], [], true, false],
    'a service' => [new User(), [], [], false, true]
] as $who => [$reader, $can, $not, $isWeb, $isFull]) {
    foreach (['host', 'group'] as $kind) {
        foreach ($rows as $id => [$what, $path, $place]) {
            @unlink($faultLog);
            FogTestHarness::setStatic('FOGBase', 'FOGUser', $reader);
            FogTestHarness::setStatic('Authorization', '_permCache', [1 => $can]);
            $hidden->exchangeArray($not);
            if ($isWeb) {
                $_SERVER['REQUEST_METHOD'] = 'POST';
            }
            $got = $task($kind, $id, 2);
            unset($_SERVER['REQUEST_METHOD']);
            $hidden->exchangeArray([]);
            FogTestHarness::setStatic('Authorization', '_permCache', $perms);
            FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
            $want = '] A ' . ($reader->isValid() ? 'user' : 'computer') . ' was refused. Storage node n' . $place[0] . ': ' . $text($path) . PHP_EOL;
            $t->check(
                "$who, $kind, capture to $what: " . ($isFull ? 'the numbers' : 'the short text, and the numbers in the log') . ' ' . json_encode($got),
                [['refusal', $isFull ? $text($path) : $short], ''] === $got
                    && ($isFull ? 0 : 1) === substr_count((string)@file_get_contents($faultLog), $want)
            );
        }
    }
}
$free(0);
foreach ($rows as $id => [$what]) {
    $got = $task('host', $id, 1);
    $t->check("a deploy from $what does not ask " . json_encode($got), '' === $got[0][0] && 0 === strpos($got[1], "$id:1:") && [0, 0] === $reads());
}
$minimum(0);
$got = $task('host', 3, 2);
$t->check('a capture with no minimum reads nothing ' . json_encode($got), ['', ''] === $got[0] && [0, 0] === $reads());
$minimum(MINIMUM);
$pdo->exec('DELETE FROM `tasks`');

// ------------------------------------------------------------- 3. A push

// The real table of hashes, before the harness puts a fake in its place.
class_exists(FileHashManager::class);
ReplicateItemsHarness::load(
    <<<'PHP'
    public $deleted = [];
    public $_link;
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = basename($p); }
    public function chdirStub($p) { return is_dir($p); }
    public function pwdStub() { return '/'; }
    public function rawlist($arg) {
        $lines = [];
        foreach ((array)@scandir($arg) as $name) {
            if (in_array($name, [false, '.', '..'], true)) { continue; }
            $full = $arg . '/' . $name;
            $lines[] = sprintf(
                '%s    1 0        0        %8d Dec 02 12:00 %s',
                is_dir($full) ? 'drwxr-xr-x' : '-rw-r--r--',
                is_file($full) ? filesize($full) : 4096,
                $name
            );
        }
        return $lines;
    }
PHP
);
foreach (['src', 'dst'] as $dir) {
    mkdir("$work/$dir/img", 0755, true);
}
$svc = new \FOGTest\Svc();
$real = (new \ReflectionClass(SyncReplicator::class))->newInstanceWithoutConstructor();
$refusal = new \ReflectionMethod(FOGService::class, 'copySpaceRefusal');
if (PHP_VERSION_ID < 80100) {
    $refusal->setAccessible(true);
}
// One entry for each question.
$asks = new \ArrayObject();
/**
 * One pass of an image, or of another item, to node 8. The files of the target
 * stay as they are: the FTP stub only notes a delete.
 *
 * @return array{0: int, 1: string[], 2: string[], 3: int} the lftp runs, the
 *   deleted files, the lines with the reason, the questions
 */
$push = static function (int $imageID, array $from, array $to, string $type = 'Image') use ($work, $svc, $real, $refusal, $asks): array {
    foreach (['src' => $from, 'dst' => $to] as $dir => $files) {
        array_map('unlink', glob("$work/$dir/img/*") ?: []);
        foreach ($files as $name => $bytes) {
            file_put_contents("$work/$dir/img/$name", $bytes);
        }
    }
    clearstatcache();
    $node = static function (int $id, bool $isMaster, string $path): object {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id", 'online' => true, 'isMaster' => $isMaster, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p', 'ftppath' => $path, 'snapinpath' => $path
        ];
    };
    \FOGTest\Route::$nodes = [1 => $node(1, true, "$work/src"), 8 => $node(8, false, "$work/dst")];
    \FOGTest\Svc::$FOGFTP = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    \FOGTest\Svc::$space = static function (int $nodeID) use ($imageID, $real, $refusal, $asks): ?array {
        $asks->append($nodeID);
        return $refusal->invoke($real, new Image($imageID), $nodeID);
    };
    $svc->started = [];
    $asks->exchangeArray([]);
    $file = 'Snapin' === $type ? ['file' => 'img/a'] : [];
    $svc->replicateItems(1, 1, new \FOGTest\Item($type, ['id' => $imageID, 'name' => "img$imageID", 'path' => 'img'] + $file), false, true);
    return [count($svc->started), \FOGTest\Svc::$FOGFTP->deleted, array_values(preg_grep('/not copying to/', \FOGTest\Svc::$out)), count($asks)];
};
$hundred = [];
for ($i = 0; $i < 100; ++$i) {
    $hundred["f$i"] = 'x';
}
$line = static function (int $imageID, string $path) use ($text): array {
    return [" | img$imageID: not copying to node8: " . $text($path)];
};
$free(12 * GIB);
$got = $push(3, $hundred, []);
$t->check('push of 100 files to a full pool: asks once, starts nothing, one line ' . json_encode($got), [0, [], $line(3, '/pool'), 1] === $got);
$got = $push(3, $hundred, []);
$t->check('...the next pass asks again, with no second line in the hour ' . json_encode($got), [0, [], [], 1] === $got);
$got = $push(4, $hundred, []);
$t->check('...the own folder of the node is another pool, with its own line ' . json_encode($got), [0, [], $line(4, '/images'), 1] === $got);
FogTestHarness::setStatic('FOG\Util\RealStoragePools', '_refusedAt', ['8|81' => time() - StoragePools::LOG_EVERY]);
$got = $push(3, $hundred, []);
$t->check('...an hour later there is a line again ' . json_encode($got), [0, [], $line(3, '/pool'), 1] === $got);
$old = ['a' => 'old one', 'b' => 'b', 'gone' => 'x'];
$new = ['a' => 'new', 'b' => 'b', 'c' => 'c'];
$got = $push(3, $new, $old);
$t->check('a refused push deletes no file ' . json_encode($got), [0, [], [], 1] === $got);
$t->check('...and does not say that it will', [] === preg_grep('/Deleting|mismatch|deleting/', \FOGTest\Svc::$out));
$free(MINIMUM);
$got = $push(3, $new, $old);
$t->check('push at exactly the minimum: it runs in the next pass ' . json_encode($got), [1, ['a', 'gone'], [], 1] === $got);
$got = $push(3, $hundred, []);
$t->check('push of 100 files: asks once and starts ' . json_encode($got), [1, [], [], 1] === $got);
$free(null);
$got = $push(3, $new, $old);
$t->check('a node that does not answer: the push goes on ' . json_encode($got), [1, ['a', 'gone'], [], 1] === $got);
$free(0);
$got = $push(3, ['a' => 'a'], ['a' => 'a']);
$t->check('a copy in sync does not ask ' . json_encode($got), [0, [], [], 0] === $got && [0, 0] === $reads());
$got = $push(3, ['a' => 'a'], ['a' => 'a', 'gone' => 'x']);
$t->check('a delete does not ask ' . json_encode($got), [0, ['gone'], [], 0] === $got && [0, 0] === $reads());
// The pool of the image goes away between the compare and the question.
$pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 1');
$got = $push(3, $new, $old);
$t->check(
    'an image with no usable place there: nothing is changed ' . json_encode($got),
    [0, [], [], 1] === $got && [] !== preg_grep('/The image is being moved on this storage node\./', \FOGTest\Svc::$out)
);
$pdo->exec('UPDATE `imageOnNode` SET `ionMoving` = 0');
\FOGTest\Svc::$space = null;
foreach (['Snapin', 'SyncPath'] as $type) {
    $got = $push(3, ['a' => 'new'], [], $type);
    $t->check("a $type does not ask " . json_encode($got), 0 === $got[3] && [0, 0] === $reads());
}

// ------------------------------------------------------------- 4. A pull

/** The puller with the real pool of each image. */
class SpmPull extends RpfPull
{
    public function receiverRoot($node, int $imageID): string
    {
        return ImagePull::receiverRoot($node, $imageID);
    }
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return ImagePull::copySpaceRefusal($node, $imageID);
    }
}
$world = $ctx['world'];
$gen = static function (int $n): array {
    return ['A.img' => str_repeat("a$n", 40), 'B.img' => str_repeat("b$n", 50)];
};
rpfLocalImage($pdo, $root, 10, 'win11', $gen(1), 1, 1);
rpfLink($pdo, 10, [
    'riRemoteGeneration' => 1, 'riLocalGeneration' => 1, 'riManifestSha256' => rpfLocalManifestSha(10, 1),
    'riLastSuccess' => '2026-01-01 00:00:00'
], $world);
$link = static function () use ($pdo): array {
    return rpfRow($pdo, 'SELECT * FROM remoteImages WHERE riID = 1');
};
/** One pass. Returns the state of the link, the file requests, the lines with the reason, the generation on the disk. */
$pull = static function () use ($world, $link, $root, $text): array {
    $world->forget();
    $log = [];
    (new SpmPull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'],
        '/usr/bin/setpriv',
        [],
        RpfPull::$script,
        static function ($line) use (&$log): void {
            $log[] = $line;
        }
    ))->run([]);
    return [
        $link()['riState'],
        $world->fileRequests('A.img') + $world->fileRequests('B.img'),
        count(preg_grep('/Waiting: ' . preg_quote($text($root), '/') . '/', $log)),
        substr(rpfLive($root . '/win11')['A.img'], 1, 1)
    ];
};
foreach (['the own folder' => null, 'an extra pool' => 71] as $what => $poolID) {
    $n = null === $poolID ? 2 : 4;
    if (null !== $poolID) {
        $pdo->exec("INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (10, 7, $poolID)");
    }
    FogTestHarness::setStatic('FOG\Util\RealStoragePools', '_refusedAt', []);
    $world->generation = $n;
    $world->files = $gen($n);
    $free(12 * GIB);
    // Switched off while the child works: it asks nothing, and the line of the
    // hour stays for the next pull.
    $world->onRequest = static function (string $kind) use ($pdo): void {
        'manifest' === $kind && $pdo->exec('UPDATE remoteServers SET rsEnabled = 0');
    };
    $got = $pull();
    $world->onRequest = null;
    $pdo->exec('UPDATE remoteServers SET rsEnabled = 1');
    $t->check("pull into $what: one that stops does not ask " . json_encode($got), [0, 0] === $reads() && 0 === $got[1] + $got[2]);
    $got = $pull();
    $t->check("pull into $what: waits before the first file " . json_encode($got), ['pulling', 0, 1, (string)($n - 1)] === $got);
    $t->check('...it asked once, and the link says why: ' . $link()['riMessage'], 1 === $reads()[0] && "Waiting: $short" === $link()['riMessage']);
    $got = $pull();
    $t->check('...the next pass asks again, with no second line ' . json_encode($got), ['pulling', 0, 0, (string)($n - 1)] === $got);
    $free(MINIMUM);
    $got = $pull();
    $t->check('...exactly the minimum: the next pass pulls it ' . json_encode($got), ['idle', 2, 0, (string)$n] === $got && 1 === $reads()[0]);
    $free(0);
    $pdo->exec('UPDATE remoteImages SET riPullRequested = 1');
    $got = $pull();
    $t->check('...a copy in sync does not ask ' . json_encode($got), ['idle', 0, 0, (string)$n] === $got && [0, 0] === $reads());
    $world->generation = $n + 1;
    $world->files = $gen($n + 1);
    $free(null);
    $got = $pull();
    $t->check('...not known: the pull goes on ' . json_encode($got), ['idle', 2, 0, (string)($n + 1)] === $got);
}

$t->finish();
