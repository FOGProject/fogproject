<?php
/**
 * The rules to add, change and remove a storage pool, and to choose the pool of
 * a new image (#3995).
 *
 * A stub stands in place of ssh, and answers for each folder from a list that
 * the test sets. The database is a real one. Checks that:
 *  - each method asks for its permission and for the scope of its records, and a
 *    call with no user is refused;
 *  - each folder that must not be a pool is refused, also when it is a store of
 *    another record of the machine;
 *  - the node's own folder can be added, gets its UUID, and is kept while old
 *    generations need it;
 *  - a change of a node or of its extra addresses never puts a folder in or
 *    above a pool;
 *  - of two requests at the same time the second one sees the first one;
 *  - a refused change, and one with no audit row, writes nothing.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/storage-pool-rules-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * FOG_TEST_SERIAL: it holds a lock in one connection until others wait for it.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP storage pool rules DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';
require __DIR__ . '/lib/pool-ssh-stub.php';
require __DIR__ . '/lib/findmnt-stub.php';
require __DIR__ . '/lib/local-disk-ssh.php';

use FOG\Items\Image;
use FOG\Items\NodeAddress;
use FOG\Items\StorageNode;
use FOG\Items\TaskState;
use FOG\Items\User;
use FOG\Managers\ImageRestoreManager;
use FOG\Net\NetworkScopes;
use FOG\Router\MetricsCache;
use FOG\Service\FOGService;
use FOG\Service\ImagePull;
use FOG\Service\ImageVerify;
use FOG\Service\NodeWrites;
use FOG\Util\StoragePaths;
use FOG\Util\StoragePools;

$pdo = efdBoot('pool_rules');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();

// The pool tables as an update makes them, with their foreign keys.
$pdo->exec('DROP TABLE imageOnNode');
$pdo->exec('DROP TABLE storageNodePaths');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-storage-paths.php';
foreach ($step['run']() as $statement) {
    is_callable($statement) ? $statement() : $pdo->exec($statement);
}
$pdo->exec('ALTER TABLE tasks ADD CONSTRAINT fk_tasks_taskCapturePathID FOREIGN KEY (taskCapturePathID) '
    . 'REFERENCES storageNodePaths (snpID) ON DELETE RESTRICT');
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second')");

// ---- The stub of ssh.
$dir = PoolSshStub::installWorld();
PoolSshStub::useWorld($dir);
/** What the nodes answer. Null: they do not answer. */
$world = static function (?array $folders = [], array $disks = []) use ($dir): void {
    PoolSshStub::world($dir, $folders, $disks);
};

// ---- The database.
$hostKey = static function (int $id): string {
    return 'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat(chr(64 + $id), 32));
};
$node = static function (int $id, string $name, string $ip, string $root, array $more = []) use ($pdo, $hostKey): void {
    $row = $more + [
        'ngmID' => $id, 'ngmMemberName' => $name, 'ngmGroupID' => 1, 'ngmRootPath' => $root, 'ngmFTPPath' => $root,
        'ngmSnapinPath' => "/snapins$id", 'ngmSSLPath' => "/ssl$id", 'ngmHostname' => $ip, 'ngmIsExternal' => 0, 'ngmUser' => 'fogproject',
        'ngmPass' => 'x'
    ];
    $pdo->prepare('INSERT INTO nfsGroupMembers (' . implode(', ', array_keys($row)) . ') VALUES (?' . str_repeat(', ?', count($row) - 1) . ')')
        ->execute(array_values($row));
    $pdo->prepare('INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint, niSshHostKeys) VALUES (?, ?, ?, ?)')
        ->execute([$id, 'key', hash('sha256', (string)$id), $hostKey($id)]);
};
/** The start of each part: the nodes 1 and 3 with no pool record. */
$reset = static function () use ($pdo, $node, $world): void {
    foreach (['tasks', 'imageRestore', 'imageDeploySources', 'imageArchive', 'imageOnNode', 'fileDeleteTargets', 'fileDeleteQueue',
        'deletedObjects', 'storageNodePaths', 'nodeAddresses', 'nodeIdentities', 'imageGroupAssoc', 'images', 'nfsGroupMembers',
        'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $node(1, 'main', '192.0.2.1', '/images');
    $node(3, 'store2', '192.0.2.3', '/images/', ['ngmGroupID' => 2, 'ngmFTPPath' => '/ftp/images']);
    $world();
    foreach (glob(FOG_CACHE_DIR . '/*pool-facts-*') ?: [] as $file) {
        unlink($file);
    }
};
$image = static function (int $id, ?int $group = 2, int $generation = 0) use ($pdo): void {
    $pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageGeneration) "
        . "VALUES ($id, 'image$id', 'image$id', 1, 1, $generation)");
    if (null !== $group) {
        $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES ($id, $group)");
    }
};
$column = static function (string $sql) use ($pdo): array {
    return array_map(static function ($value) {
        return null === $value ? null : (string)$value;
    }, $pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN));
};
$live = (int)TaskState::getLiveStates()[0];

// ---- Who asks.
$perms = static function (array $list): void {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(1));
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $list]);
};
$plain = ['storagenode.view', 'storagenode.edit'];
$hidden = [];
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) use (&$hidden) {
        /** @var array<int, array{0: string, 1: int}> $hidden */
        if (in_array([$arguments['node'], (int)$arguments['id']], $hidden, true)) {
            $arguments['allowed'] = false;
        }
    }
);
/** [code, text] of the refusal, or null when the call went through. */
$refusal = static function (callable $call): ?array {
    try {
        $call();
    } catch (\Exception $e) {
        return [(int)$e->getCode(), $e->getMessage()];
    }
    return null;
};
$is = static function (string $label, int $code, string $part, callable $call) use ($t, $refusal): void {
    $got = $refusal($call);
    $t->check($label . ', got ' . json_encode($got), null !== $got && $code === $got[0] && ('' === $part || false !== strpos($got[1], $part)));
};
$rows = static function () use ($column): array {
    return [$column('SELECT CONCAT_WS("|", snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID, snpMinFree) '
        . 'FROM storageNodePaths ORDER BY snpID'), $column("SELECT alText FROM auditLog WHERE alType LIKE 'storagenode.pool.%'")];
};

/**
 * Runs calls in processes of their own, with a connection of their own, while
 * this process holds a lock. It lets go when all of them wait.
 *
 * @param callable   $hold  Gets the connection that holds the lock.
 * @param callable[] $calls The calls. Each returns a value for json_encode().
 *
 * @return array{0: bool, 1: array} did all wait, and [value, code, text] of each
 */
$race = static function (callable $hold, array $calls) use ($database, $dir): array {
    $holder = efdConnect($database);
    $holder->beginTransaction();
    $hold($holder);
    $pids = [];
    foreach ($calls as $n => $call) {
        @unlink("$dir/result$n");
        $pids[$n] = pcntl_fork();
        if (0 === $pids[$n]) {
            $own = efdConnect($database);
            // The end of the old object closes the connection of the class.
            $old = FogTestHarness::getStatic('FOGBase', 'DB');
            efdBind($own, $database);
            try {
                $result = [$call(), 0, ''];
            } catch (\Throwable $e) {
                $result = [null, (int)$e->getCode(), $e->getMessage()];
            }
            file_put_contents("$dir/part$n", json_encode($result));
            rename("$dir/part$n", "$dir/result$n");
            // Not exit(): the end of the test, and its connections, belong to
            // the parent.
            posix_kill(getmypid(), SIGKILL);
        }
    }
    $look = efdConnect($database);
    $waits = false;
    for ($i = 0; !$waits && $i < 150; ++$i) {
        // The server makes this table new only when nobody read it for 0.1
        // second. A faster loop would read the same old rows for ever.
        usleep(200000);
        $waits = count($calls) === (int)$look->query(
            "SELECT COUNT(*) FROM information_schema.INNODB_TRX JOIN information_schema.PROCESSLIST ON ID = trx_mysql_thread_id "
            . "WHERE trx_state = 'LOCK WAIT' AND DB = DATABASE()"
        )->fetchColumn();
        if (count($calls) === count(array_filter(array_keys($calls), static function ($n) use ($dir) {
            return file_exists("$dir/result$n");
        }))) {
            break;
        }
    }
    $holder->commit();
    $results = [];
    foreach ($pids as $n => $pid) {
        pcntl_waitpid($pid, $status);
        $results[$n] = json_decode((string)@file_get_contents("$dir/result$n"), true);
    }
    return [$waits, $results];
};
$lockNodes = static function (\PDO $holder): void {
    $holder->query('SELECT ngmID FROM nfsGroupMembers ORDER BY ngmID FOR UPDATE')->fetchAll();
};

// ==== The example of the issue.
$reset();
$size = 53687091200;
$poolID = StoragePools::add(3, '/data/images', $size);
$pool = $pdo->query("SELECT * FROM storageNodePaths WHERE snpID = $poolID")->fetch(\PDO::FETCH_ASSOC);
$t->check('add: the pool is on, not the default, and has the UUID that the node gave', '/data/images' === $pool['snpPath']
    && '/data/images' === $pool['snpFtpPath'] && null === $pool['snpDefault'] && 1 === (int)$pool['snpEnabled']
    && 'abcd-1234' === $pool['snpFilesystemUUID'] && $size === (int)$pool['snpMinFree']);
$own = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpDefault = 1')->fetchColumn();
$t->check('add: the own folder gets its default record, with its UUID from the same read',
    ["$own|3|/images/|/ftp/images|1|1|1111-2222|0"] === $column("SELECT CONCAT_WS('|', snpID, snpNodeID, snpPath, snpFtpPath, snpDefault, "
        . "snpEnabled, snpFilesystemUUID, snpMinFree) FROM storageNodePaths WHERE snpID = $own"));
$t->check('add: the audit row names the node and the folder', ["storagenode.pool.added|storagenode|3|store2|*|allowed|pool $poolID /data/images: minFree $size"]
    === $column("SELECT CONCAT_WS('|', alType, alSubjectType, alSubjectID, alSubjectLabel, alPermission, alOutcome, alText) FROM auditLog "
        . "WHERE alType LIKE 'storagenode.pool.%'"));
$before = $rows();
$is('add: a system folder', 400, 'system folder', static function () {
    StoragePools::add(3, '/etc/images', 0);
});
$is('add: a folder in the new pool names that pool', 409, '/data/images of', static function () {
    StoragePools::add(3, '/data/images/two', 0);
});
$is('add: the same path with a slash at the end', 409, 'overlaps the folder', static function () {
    StoragePools::add(3, '/data/images/', 0);
});
$is('add: a folder above the own folder of the node', 400, '', static function () {
    StoragePools::add(3, '/', 0);
});
foreach ([-1, '-1', 1.5, '1.5', '', '9999999999999999999', null, true, '5 GB'] as $bad) {
    $is('add: a minimum of ' . json_encode($bad), 400, 'whole number', static function () use ($bad) {
        StoragePools::add(3, '/more/a', $bad);
    });
    $is('edit: a minimum of ' . json_encode($bad), 400, 'whole number', static function () use ($bad, $poolID) {
        StoragePools::edit(3, $poolID, ['minFree' => $bad]);
    });
}

// ==== Who may.
$perms($plain);
$hasAll = 'You do not have permission';
$calls = [
    'check' => static function () {
        return StoragePools::check(3, '/more/a');
    },
    'add' => static function () {
        return StoragePools::add(3, '/more/a', 0);
    },
    'remove' => static function () use ($poolID) {
        return StoragePools::remove(3, $poolID);
    },
    'edit' => static function () use ($poolID) {
        return StoragePools::edit(3, $poolID, ['minFree' => 7]);
    },
    'readStates' => static function () {
        return StoragePools::readStates(3);
    },
    'listing' => static function () {
        return StoragePools::listing(3);
    }
];
foreach (['check', 'add', 'remove'] as $name) {
    $is("storagenode.edit without full access: $name", 403, $hasAll, $calls[$name]);
}
$perms(['storagenode.view']);
$is('storagenode.view alone: readStates', 403, $hasAll, $calls['readStates']);
$is('storagenode.view alone: edit', 403, $hasAll, $calls['edit']);
$t->check('storagenode.view alone: listing', null === $refusal($calls['listing']));
$perms(['storagenode.edit']);
$is('storagenode.edit without view: listing', 403, $hasAll, $calls['listing']);
FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
foreach ($calls as $name => $call) {
    $is("no user: $name", 403, $hasAll, $call);
}
$perms($plain);
$hidden = [['storagenode', 3]];
foreach (['listing', 'readStates', 'edit'] as $name) {
    $is("a node that a plugin hides: $name", 404, 'storage node was not found', $calls[$name]);
}
$hidden = [];
$perms(['*']);
foreach (['listing' => [99], 'readStates' => [99], 'check' => [99, '/more/a'], 'add' => [99, '/more/a', 0], 'remove' => [99, $poolID],
    'edit' => [99, $poolID, ['minFree' => 7]]] as $name => $arguments) {
    $is("a node that is not there: $name", 404, 'storage node was not found', static function () use ($name, $arguments) {
        StoragePools::$name(...$arguments);
    });
}
$t->check('no refusal changed a pool or wrote a pool audit row', $before === $rows());
$perms($plain);
$row = $calls['edit']();
$t->check('storagenode.edit can change the minimum, and gets the row', 7 === $row['minFree'] && $poolID === $row['id']
    && null === $row['notice'] && isset($row['state']['key']));
$t->check('edit: the audit row has the old and the new value', "pool $poolID: minFree $size -> 7" === ($rows()[1][1] ?? ''));
StoragePools::edit(3, $poolID, ['minFree' => 7]);
$t->check('edit: a change to the same value writes no audit row', 2 === count($rows()[1]));
$perms(['*']);

// ==== Folders that cannot be a pool.
$reset();
$world([
    '/data/link' => ['realpath' => '/mnt/disk'],
    '/data/theirs' => ['owned' => 'no'],
    '/data/readonly' => ['writable' => 'no'],
    '/data/nodev' => ['dev' => 'no'],
    '/data/hung' => ['hung' => true],
    '/data/gone' => ['realpath' => '', 'mount' => '', 'size' => ''],
    '/data/nouuid' => ['mount' => 'UUID="" TARGET="/data" FSTYPE="zfs"'],
    '/srv/pool' => ['mount' => 'UUID="abcd-1234" TARGET="/srv" FSTYPE="ext4"'],
    '/images' => ['realpath' => '/srv/real']
]);
$before = $rows();
foreach ([
    '/etc/x' => [400, 'system folder'],
    '/var/www/x' => [400, 'system folder'],
    '/opt/fog/x' => [400, 'system folder'],
    '/var' => [400, 'system folder'],
    '/data/.ssh/x' => [400, 'system folder'],
    '/data/.fog-pools-1' => [400, 'reserved for the NFSv4 exports'],
    '/data/.fog-pools-1/x' => [400, 'reserved for the NFSv4 exports'],
    '/' => [400, 'full path'],
    '' => [400, 'full path'],
    'data/images' => [400, 'full path'],
    '/data/..' => [400, 'full path'],
    '/data/../x' => [400, 'full path'],
    '/data/./x' => [400, 'full path'],
    '/data/a:b' => [400, 'full path'],
    "/data/a\n/b" => [400, 'full path'],
    "/data/a\n" => [400, 'full path'],
    '/data//a' => [400, 'full path'],
    '/data/link' => [409, 'symbolic link'],
    '/home/fogproject' => [409, 'home folder of the storage account fogproject'],
    '/home/fogproject/pool' => [409, 'home folder'],
    '/data/theirs' => [409, 'The storage account fogproject does not own'],
    '/data/readonly' => [409, 'The storage account fogproject cannot write'],
    '/data/nodev' => [409, 'that the storage account fogproject owns'],
    '/data/hung' => [409, 'does not answer'],
    '/data/gone' => [409, 'not on the storage node'],
    '/data/nouuid' => [409, 'filesystem UUID'],
    '/images/x' => [409, '/images of the storage node store2'],
    '/snapins3' => [409, '/snapins3 of the storage node store2'],
    '/ssl3/x' => [409, '/ssl3 of the storage node store2'],
    '/ftp' => [409, '/ftp/images of the storage node store2'],
    '/srv/real/x' => [409, '/images of the storage node store2'],
    '/root-disk' => [409, 'disk of /']
] as $path => [$code, $part]) {
    $is('add refuses ' . json_encode($path), $code, $part, static function () use ($path) {
        StoragePools::add(3, (string)$path, 0);
    });
    $problems = StoragePools::check(3, (string)$path)['problems'];
    $t->check('check says the same first: ' . json_encode($path), $code === ($problems[0]['code'] ?? 0) && false !== strpos($problems[0]['text'], $part));
}
$is('add refuses a folder in the web root of this server', 400, 'FOG uses', static function () {
    StoragePools::add(3, rtrim(BASEPATH, '/') . '/x', 0);
});
// Not /home: the checkout that runs this test can be under it.
$world(['/data/link' => ['realpath' => '/home']]);
$t->check('a folder above the home folder is refused', false !== strpos(
    implode(' ', array_column(StoragePools::check(3, '/data/link')['problems'], 'text')),
    'home folder of the storage account'
));
$world(null);
$is('add refuses when the node does not answer', 409, 'does not answer over SSH', static function () {
    StoragePools::add(3, '/data/images', 0);
});
$t->check('check gives no facts then', null === StoragePools::check(3, '/data/images')['facts']);
// A link in a folder that FOG cannot read can lead to the new pool.
$world(['/snapins3' => ['hung' => 1]]);
$is('add refuses when another folder of the machine does not answer', 409, 'could not read the folder /snapins3 of the storage node store2', static function () {
    StoragePools::add(3, '/data/images', 0);
});
$world(['/snapins3' => ['realpath' => '', 'mount' => '', 'size' => '']]);
$t->check('...but not when that folder is not there', [] === StoragePools::check(3, '/data/images')['problems']);
$world();
$pdo->exec("UPDATE nfsGroupMembers SET ngmSnapinPath = '/snapins@3' WHERE ngmID = 3");
$is('...and refuses when the node cannot be asked for it', 409, 'could not read the folder /snapins@3', static function () {
    StoragePools::add(3, '/data/images', 0);
});
$pdo->exec("UPDATE nfsGroupMembers SET ngmSnapinPath = '/snapins3' WHERE ngmID = 3");
$checked = StoragePools::check(3, '/etc/images');
$t->check('check does not stop at the first problem: ' . json_encode($checked['problems']), [400, 409] === array_column($checked['problems'], 'code')
    && $checked['needsShared'] && '/etc/images' === $checked['facts']['realpath']);
$t->check('check has nothing to say about a good folder', [[], false] === [StoragePools::check(3, '/data/images')['problems'],
    StoragePools::check(3, '/data/images')['needsShared']]);
$t->check('no refusal and no check wrote a row', $before === $rows());
$t->check('a confirmed folder on the disk of / is added', 0 < StoragePools::add(3, '/root-disk', 0, true));
$is('add: the disk of another folder of the node', 409, 'disk of the folder', static function () {
    StoragePools::add(3, '/data/a', 0, true);
    StoragePools::add(3, '/data/b', 0);
});
$t->check('...and the user can confirm it', 0 < StoragePools::add(3, '/data/b', 0, true));
$pdo->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 1 WHERE ngmID = 1');
$is('a NAS node keeps one folder', 409, 'NAS', static function () {
    StoragePools::add(1, '/data/images', 0);
});

// ==== A node key joins two records that were saved apart (#4122).
$reset();
$node(4, 'twin', '192.0.2.4', '/data/images/in');
$pool = StoragePools::add(3, '/data/images', 0);
$t->check('apart: no pool has a problem', [null, null] === array_column(array_column(StoragePools::readStates(3), 'state'), 'problem'));
$pdo->exec('UPDATE nodeIdentities SET niFingerprint = (SELECT f FROM (SELECT niFingerprint f FROM nodeIdentities WHERE niNodeID = 3) x) WHERE niNodeID = 4');
$listed = array_column(StoragePools::listing(3), 'state', 'path');
$t->check('joined: the pool says which folder it overlaps, and keeps its space: ' . json_encode($listed['/data/images']),
    ['notready', null, 'overlap'] === [$listed['/data/images']['key'], $listed['/data/images']['why'], $listed['/data/images']['problem']]
    && false !== strpos((string)$listed['/data/images']['detail'], '/data/images/in of the storage node twin') && null !== $listed['/data/images']['free']);
$t->check('joined: the own folder of the node has no problem', [null, null] === [$listed['/images/']['problem'], $listed['/images/']['detail']]);
$other = StoragePools::listing(4)[0];
$t->check('joined: the other record says it too, and stays unknown before a read', null === $other['id'] && 'unknown' === $other['state']['key'] && 'overlap' === $other['state']['problem']
    && false !== strpos((string)$other['state']['detail'], '/data/images of the storage node store2'));
$perms($plain);
$hidden = [['storagenode', 4]];
$text = (string)StoragePools::listing(3)[1]['state']['detail'];
$t->check('joined: a user that cannot see the other record learns no name and no folder: ' . $text, false !== strpos($text, 'another storage node on the same machine')
    && !preg_match('~twin|/data~', $text));
$hidden = [];
$perms(['*']);
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $pool");
$t->check('joined: a pool that is off says that it is off', 'disabled' === StoragePools::listing(3)[1]['state']['key']);
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 1, snpFilesystemUUID = 'dead-0000' WHERE snpID = $pool");
$state = StoragePools::listing(3)[1]['state'];
$t->check('joined: a disk that is not mounted is still told, with the overlap: ' . json_encode($state), ['notmounted', 'overlap'] === [$state['key'], $state['problem']]
    && null !== $state['detail']);
$reset();
$node(4, 'twin', '192.0.2.3', '/images');
$t->check('two records with one own folder and no extra pool are no problem', null === StoragePools::listing(3)[0]['state']['problem']);

// ==== The other records of the machine.
$others = [
    'the same address' => static function () use ($node) {
        $node(4, 'twin', '192.0.2.3', '/data/images');
    },
    'the address as an extra one' => static function () use ($node, $pdo) {
        $node(4, 'twin', 'twin.invalid', '/data/images');
        $pdo->exec("INSERT INTO nodeAddresses (naStorageNodeID, naAddress, naFamily) VALUES (4, '192.0.2.3', 4)");
    },
    'another name for the address' => static function () use ($node, $pdo) {
        $pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.1' WHERE ngmID = 3");
        $node(4, 'twin', 'localhost', '/data/images');
    },
    'the same node key' => static function () use ($node, $pdo) {
        $node(4, 'twin', '192.0.2.4', '/data/images');
        $pdo->exec('UPDATE nodeIdentities SET niFingerprint = (SELECT f FROM (SELECT niFingerprint f FROM nodeIdentities WHERE niNodeID = 3) x) WHERE niNodeID = 4');
    },
    'the same SSH host keys' => static function () use ($node, $pdo) {
        $node(4, 'twin', '192.0.2.4', '/data/images');
        $pdo->exec('UPDATE nodeIdentities SET niSshHostKeys = (SELECT f FROM (SELECT niSshHostKeys f FROM nodeIdentities WHERE niNodeID = 3) x) WHERE niNodeID = 4');
    },
    'a third record between them' => static function () use ($node, $pdo) {
        $node(4, 'twin', '192.0.2.4', '/data/images');
        $node(5, 'between', '192.0.2.3', '/fifth');
        $pdo->exec('UPDATE nodeIdentities SET niFingerprint = (SELECT f FROM (SELECT niFingerprint f FROM nodeIdentities WHERE niNodeID = 5) x) WHERE niNodeID = 4');
    }
];
foreach ($others as $name => $make) {
    $reset();
    $make();
    foreach (['/data/images', '/data/images/in', '/data'] as $path) {
        $is("another record of the machine, by $name: $path", 409, '/data/images of the storage node twin', static function () use ($path) {
            StoragePools::add(3, $path, 0);
        });
    }
}
$reset();
$node(4, 'other machine', '192.0.2.4', '/data/images');
$pdo->exec("UPDATE nodeIdentities SET niFingerprint = '', niSshHostKeys = NULL WHERE niNodeID IN (1, 4)");
$pdo->exec("UPDATE nodeIdentities SET niFingerprint = '' WHERE niNodeID = 3");
$t->check('a record of another machine is no reason, and an empty key matches nothing', 0 < StoragePools::add(3, '/data/images', 0));
$reset();
$node(4, 'lost', 'lost.invalid', '/elsewhere');
$is('a record that does not resolve', 409, 'Correct the address of storage node lost first.', static function () {
    StoragePools::add(3, '/data/images', 0);
});

// Each name is looked up once in a request. This one has an answer from before,
// that no name server gives.
$reset();
NetworkScopes::addressesByNode([['address' => 'once.invalid']], static function (): array {
    return ['192.0.2.3'];
});
$node(4, 'twin', 'once.invalid', '/data/images');
$is('a name is not looked up again', 409, 'of the storage node twin', static function () {
    StoragePools::add(3, '/data/images', 0);
});
// A save looks up the names before it waits for the lock.
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = 'before.invalid', ngmRootPath = '/fourth', ngmFTPPath = '/fourth' WHERE ngmID = 4");
$pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath) VALUES (1, '/data/main', '/data/main')");
$isLookedUp = static function (string $name): bool {
    $method = new \ReflectionMethod(NetworkScopes::class, 'addressesByNode');
    return isset($method->getStaticVariables()['resolved'][$name]);
};
$holder = efdConnect($database);
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
$log = (string)ini_set('error_log', $dir . '/log');
foreach ([
    'a node' => ['before.invalid', static function (): bool {
        return (bool)(new StorageNode(3))->set('ip', '192.0.2.30')->save();
    }],
    'an extra address' => ['address.invalid', static function (): bool {
        /** @var \FOG\Base\FOGController $record */
        $record = (new \ReflectionClass(NodeAddress::class))->newInstance();
        return (bool)$record->set('storagenodeID', 3)->set('address', '192.0.2.31')->save();
    }],
    'several nodes' => ['several.invalid', static function (): bool {
        StoragePaths::asOneChange(static function (): void {
        }, 'several.invalid');
        return true;
    }]
] as $name => [$host, $call]) {
    $pdo->prepare('UPDATE nfsGroupMembers SET ngmHostname = ? WHERE ngmID = 4')->execute([$host]);
    $wasThere = $isLookedUp($host);
    $holder->beginTransaction();
    $lockNodes($holder);
    try {
        $isSaved = $call();
    } catch (\PDOException $e) {
        $isSaved = false;
    }
    $holder->rollBack();
    $t->check("$name: the names are looked up before the lock", !$wasThere && !$isSaved && $isLookedUp($host));
}
ini_set('error_log', $log);
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 50');
$holder = null;

// The rules under the lock, for a caller that asked before the change.
$reset();
$seen = new StorageNode(3);
$node(4, 'twin', '192.0.2.3', '/data/images');
$is('the second look under the lock finds a new record', 409, 'of the storage node twin', static function () use ($seen) {
    StoragePaths::addPool(3, '/data/images', 'abcd-1234', 0, $seen);
});
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 4');
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.33' WHERE ngmID = 3");
$is('...and another address of the node', 409, 'changed while FOG read', static function () use ($seen) {
    StoragePaths::addPool(3, '/data/images', 'abcd-1234', 0, $seen);
});

// ==== The node's own folder.
$t->check('own folder: both paths are those of the node, with no look at a slash at the end', [true, false, false] === [
    StoragePaths::isOwnPair('/images', '/ftp/images/', '/images/', '/ftp/images'),
    StoragePaths::isOwnPair('/images', '/other', '/images', '/ftp/images'),
    StoragePaths::isOwnPair('/other', '/ftp/images', '/images', '/ftp/images')
]);
$reset();
$image(7);
$image(20);
$extra = StoragePools::add(3, '/data/images', 0);
$own = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpDefault = 1')->fetchColumn();
StoragePools::edit(3, $extra, ['default' => true]);
$pdo->exec('DELETE FROM imageOnNode');
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (7, 2, 3, 'archived')");
$is('own folder: its record stays while a generation with no pool is there', 409, 'archived generation', static function () use ($own) {
    StoragePools::remove(3, $own);
});
$pdo->exec("INSERT INTO deletedObjects (doType, doObjectID, doName, doDeletedAt, doSnapshot) VALUES ('image', 99, 'gone', NOW(), '"
    . '{"tables":{"imageArchive":[{"iaNodeID":3,"iaPathID":null}]}}' . "')");
$pdo->exec('UPDATE imageArchive SET iaNodeID = 1');
$is('own folder: ...also one of an image in Recently Deleted', 409, 'archived generation in Recently Deleted', static function () use ($own) {
    StoragePools::remove(3, $own);
});
$pdo->exec('DELETE FROM deletedObjects');
$t->check('own folder: with none its record can go, and there is no notice', null === StoragePools::remove(3, $own));
$pdo->exec('UPDATE imageArchive SET iaNodeID = 3');
$listed = StoragePools::listing(3);
$t->check('own folder: it is still a row, with no ID and not the default', null === $listed[0]['id'] && $listed[0]['own']
    && !$listed[0]['default'] && 1 === $listed[0]['generations'] && '/images/' === $listed[0]['path']);
$pdo->exec("INSERT INTO imageRestore (irID, irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 7, 2, 20, 'running')");
$restores = new ImageRestoreManager();
$is('own folder: with no record a restore cannot start', 0, 'No storage pool has the path', static function () use ($restores) {
    $restores->move(1, 'running', 'placing', '', 3, null);
});
$world(['/images' => ['realpath' => '/mnt/real']], ['/images' => '9999-0000']);
$again = StoragePools::add(3, '/images', 5);
$t->check('own folder: it can be added, also as a link on the disk of /, and has the FTP path of the node',
    ["/images/|/ftp/images|1|9999-0000|5"] === $column("SELECT CONCAT_WS('|', snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID, "
        . "snpMinFree) FROM storageNodePaths WHERE snpID = $again"));
$t->check('own folder: then the restore starts, in that record', $restores->move(1, 'running', 'placing', '', 3, null)
    && $again === StoragePools::assignedPool(20, 3));
$is('own folder: it is there now', 409, '/images of the storage node store2', static function () {
    StoragePools::add(3, '/images', 0, true);
});
$is('own folder: a restore uses it, so it stays on', 409, 'restore', static function () use ($again) {
    StoragePools::edit(3, $again, ['enabled' => false]);
});
$reset();
$first = StoragePools::add(3, '/images/', 0);
$t->check('own folder: it is the default when the node has none', ['1'] === $column("SELECT snpDefault FROM storageNodePaths WHERE snpID = $first"));
$reset();
$world(['/images' => ['owned' => 'no']]);
$is('own folder: the rules for its owner stay', 409, 'does not own', static function () {
    StoragePools::add(3, '/images', 0);
});

// The UUID of its record, default or not.
foreach (['1', 'NULL'] as $default) {
    $reset();
    $pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault) VALUES (3, '/images', '/ftp/images', $default)");
    if ('NULL' === $default) {
        $pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpFilesystemUUID) VALUES (3, '/more/a', '/more/a', 1, 'abcd-5678')");
    }
    $uuid = "SELECT snpFilesystemUUID FROM storageNodePaths WHERE snpPath = '/images'";
    $t->check("own folder, default $default: an installer report fills its UUID",
        StoragePaths::recordInstallerUuid('192.0.2.3', '/images', 'AAAA-0001') && ['aaaa-0001'] === $column($uuid));
    $t->check("own folder, default $default: a later report replaces nothing",
        !StoragePaths::recordInstallerUuid('192.0.2.3', '/images', 'AAAA-0002') && ['aaaa-0001'] === $column($uuid));
    StoragePools::add(3, '/data/a', 0);
    $t->check("own folder, default $default: an add replaces nothing", ['aaaa-0001'] === $column($uuid));
    $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpPath = '/images'");
    StoragePools::add(3, '/data/b', 0, true);
    $t->check("own folder, default $default: an add fills its UUID", ['1111-2222'] === $column($uuid));
}

// ==== edit().
$reset();
$one = StoragePools::add(3, '/data/images', 0);
$own = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpDefault = 1')->fetchColumn();
$foreign = StoragePools::add(1, '/data/main', 0);
$before = $rows();
foreach ([
    'an unknown key' => [400, 'path', ['path' => '/x', 'minFree' => 3]],
    'a list' => [400, '0', [3]],
    'the default off' => [400, 'needs a default', ['default' => false]],
    'the default as 1' => [400, 'needs a default', ['default' => 1]],
    'enabled as text' => [400, 'must be true or false',['enabled' => '0']],
    'off and the default at once' => [409, 'turned off', ['minFree' => 3, 'enabled' => false, 'default' => true]]
] as $name => [$code, $part, $changes]) {
    $is("edit refuses $name", $code, $part, static function () use ($one, $changes) {
        StoragePools::edit(3, $one, $changes);
    });
}
$is('the default pool stays on', 409, 'default storage pool cannot be turned off', static function () use ($own) {
    StoragePools::edit(3, $own, ['enabled' => false, 'minFree' => 9]);
});
$is('the default pool stays', 409, 'Make another pool the default first',static function () use ($own) {
    StoragePools::remove(3, $own);
});
foreach (['of another node' => $foreign, 'that is not there' => 9999] as $name => $id) {
    $is("edit: a pool $name", 404, 'storage pool was not found', static function () use ($id) {
        StoragePools::edit(3, $id, ['minFree' => 1]);
    });
    $is("remove: a pool $name", 404, 'storage pool was not found', static function () use ($id) {
        StoragePools::remove(3, $id);
    });
}
$t->check('a refused edit saves none of its keys, and no audit row', $before === $rows());
$notice = 'The folder stays exported over NFS until you run the FOG installer again on this node. Do that before you unmount the disk.';
$row = StoragePools::edit(3, $one, ['minFree' => 11, 'enabled' => false]);
$t->check('off: the row and the notice', [false, 11, 'disabled', $notice] === [$row['enabled'], $row['minFree'], $row['state']['key'], $row['notice']]);
$t->check('off: one audit row for both', "pool $one: minFree 0 -> 11, enabled 1 -> 0" === ($rows()[1][2] ?? ''));
$is('a pool that is off cannot be the default', 409, 'turned off', static function () use ($one) {
    StoragePools::edit(3, $one, ['default' => true]);
});
$t->check('on again: no notice', null === StoragePools::edit(3, $one, ['enabled' => true])['notice']);
$pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = NULL WHERE snpID = $one");
$is('a pool with no UUID cannot be the default', 409, 'UUID', static function () use ($one) {
    StoragePools::edit(3, $one, ['default' => true]);
});
$pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = 'abcd-1234' WHERE snpID = $one");

// What uses a pool.
$image(1);
$image(2);
$image(3);
$uses = [
    'a capture' => ['active capture', "INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskCapturePathID) VALUES (1, $live, 2, $one)"],
    'a task of an image there' => ['active task', "INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 3, $one)",
        "INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskImageID) VALUES (1, $live, 1, 1)"],
    'a restore from it' => ['restore', "INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaPathID, iaState) VALUES (1, 1, 2, 3, $one, 'archived')",
        "INSERT INTO imageRestore (irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 2, 2, 'queued')"],
    'a restore to it' => ['restore', "INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (2, 3, $one)",
        "INSERT INTO imageRestore (irSourceImageID, irGeneration, irNewImageID, irState) VALUES (1, 2, 2, 'placing')"],
    'a deploy of a generation' => ['deploy', "INSERT INTO imageArchive (iaID, iaImageID, iaGeneration, iaNodeID, iaPathID, iaState) VALUES (1, 1, 2, 3, $one, 'archived')",
        "INSERT INTO imageDeploySources (idsArchiveID, idsOwnerType, idsOwnerID, idsRoot, idsSettings, idsState) VALUES (1, 'task', 1, '', '', 'preparing')"]
];
$clean = static function () use ($pdo): void {
    foreach (['tasks', 'imageRestore', 'imageDeploySources', 'imageArchive', 'imageOnNode'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
};
foreach ($uses as $name => $statements) {
    $part = array_shift($statements);
    array_map([$pdo, 'exec'], $statements);
    $is("$name keeps the pool on", 409, $part, static function () use ($one) {
        StoragePools::edit(3, $one, ['enabled' => false]);
    });
    $clean();
}
$pdo->exec("INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskCapturePathID) VALUES (1, " . TaskState::getCompleteState() . ", 2, $one)");
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 3, $one)");
$t->check('a finished capture and an image at rest do not', !StoragePools::edit(3, $one, ['enabled' => false])['enabled']);
StoragePools::edit(3, $one, ['enabled' => true]);
$clean();

// The default. Each image keeps its place.
$image(4, null);
$image(5, 1);
$image(6, 1);
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (2, 3, $one)");
$pdo->exec("INSERT INTO imageArchive (iaImageID, iaGeneration, iaNodeID, iaState) VALUES (5, 2, 3, 'archived')");
$pdo->exec('INSERT INTO imageVerifications (ivImageID, ivNodeID) VALUES (6, 3)');
$places = static function (): array {
    $found = [];
    foreach ([1, 2, 3, 5, 6] as $id) {
        $found[$id] = StoragePaths::resolve(new Image($id), new StorageNode(3));
    }
    return $found;
};
$old = $places();
$row = StoragePools::edit(3, $one, ['default' => true]);
$t->check('a new default: each image has the path that it had', $old === $places() && '/images/' === $old[1]['path'] && '/data/images' === $old[2]['path']);
$t->check('a new default: there is one, and no notice', $row['default'] && null === $row['notice']
    && [(string)$one] === $column('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpDefault = 1'));
$pdo->exec('DELETE FROM imageVerifications');

// ==== listing() and readStates().
$listed = StoragePools::listing(3);
$t->check('listing: the rows and their fields', [
    'id', 'nodeID', 'path', 'ftppath', 'own', 'filesystemUUID', 'default', 'enabled', 'minFree', 'images', 'generations', 'state'
] === array_keys($listed[0]) && [$own, $one] === array_column($listed, 'id') && [true, false] === array_column($listed, 'own'));
// imagesAtRoot() is asked for an image that is written, and leaves that one out.
// So a new image in each pool asks for the folder of each other image.
$image(91);
$atRoot = [];
foreach ($listed as $pool) {
    $pdo->exec("REPLACE INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (91, 3, {$pool['id']})");
    $target = (object)['id' => 3, 'name' => 'store2', 'ip' => '192.0.2.3', 'storagegroupID' => 2, 'ftppath' => '/ftp/images'];
    $atRoot[] = array_sum(array_map(static function (int $id) use ($target, $pool): int {
        return count(StoragePaths::imagesAtRoot($target, $pool['ftppath'], "image$id", 91));
    }, [1, 2, 3, 4, 5, 6]));
}
$pdo->exec('DELETE FROM imageOnNode WHERE ionImageID = 91');
$t->check('listing: the images are those that imagesAtRoot() finds: ' . json_encode([array_column($listed, 'images'), $atRoot]),
    $atRoot === array_column($listed, 'images') && 0 < min($atRoot) && $atRoot[0] !== $atRoot[1]
    && [1, 0] === array_column($listed, 'generations'));
$reset();
file_put_contents($dir . '/asked', '');
$listed = StoragePools::listing(3);
$t->check('listing: before a read the state is unknown, and it signs in nowhere', 1 === count($listed) && null === $listed[0]['id'] && $listed[0]['own']
    && $listed[0]['default'] && ['unknown', null, null] === [$listed[0]['state']['key'], $listed[0]['state']['at'], $listed[0]['state']['why']]
    && '' === file_get_contents($dir . '/asked'));
$one = StoragePools::add(3, '/data/images', 0);
unlink(MetricsCache::file('pool-facts-3'));
$perms($plain);
$t->check('readStates: it asks the node', ['ready', 'ready'] === array_column(array_column(StoragePools::readStates(3), 'state'), 'key'));
$t->check('listing: then it has that state', ['ready', 'ready'] === array_column(array_column(StoragePools::listing(3), 'state'), 'key'));
$perms(['*']);
$pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES (1, '/data/off', '/data/off', 0)");
$t->check('listing: a pool that is off says so before a read', 'disabled' === StoragePools::listing(1)[1]['state']['key']);

// ==== remove().
$image(1);
$image(2);
$image(3);
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 3, $one), (2, 3, $one), (3, 3, $one)");
$before = $rows();
$is('remove: images in it, and how many', 409, '3 images use this pool', static function () use ($one) {
    StoragePools::remove(3, $one);
});
$pdo->exec('DELETE FROM imageOnNode');
$pdo->exec("CREATE TRIGGER pool_audit BEFORE INSERT ON auditLog FOR EACH ROW BEGIN "
    . "IF NEW.alType LIKE 'storagenode.pool.%' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no audit'; END IF; END");
$log = (string)ini_set('error_log', $dir . '/log');
foreach ([
    'add' => static function () {
        StoragePools::add(3, '/more/a', 0);
    },
    'edit' => static function () use ($one) {
        StoragePools::edit(3, $one, ['minFree' => 5]);
    },
    'remove' => static function () use ($one) {
        StoragePools::remove(3, $one);
    }
] as $name => $call) {
    $t->check("with no audit row $name changes nothing", null !== $refusal($call) && $before === $rows());
}
ini_set('error_log', $log);
$pdo->exec('DROP TRIGGER pool_audit');
$unread = 'FOG could not look for uploads of failed captures in this storage pool. They are in the folder /data/images/dev-https, '
    . 'if there are any. FOG does not delete them later.';
$t->check('remove: the notice, that nobody looked for uploads, and the audit row', "$notice $unread" === StoragePools::remove(3, $one)
    && "pool $one /data/images" === ($rows()[1][1] ?? '') && [] === $column("SELECT 1 FROM storageNodePaths WHERE snpID = $one"));

// ==== remove() and the uploads of captures over HTTPS (#4172).
/** The node, on the local disk. */
class PoolRemoveSsh extends LocalDiskSsh
{
    /** @var bool */
    public static $isMounted = true;
    /** @var string A file that cannot be deleted. */
    public static $keeps = '';
    /** @var bool No answer about .chunks, as from a session that dropped. */
    public static $isLost = false;
    /** @var int */
    public static $open = 0;

    public function connect($a = '', $port = 22)
    {
        self::$open++;
        return true;
    }
    public function disconnect()
    {
        self::$open--;
        return true;
    }
    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        return self::$isMounted && '/data/images' === $root && 'abcd-1234' === $uuid;
    }
    public function sftp_lstat($path)
    {
        return self::$isLost && false !== strpos($path, '/.chunks') ? false : parent::sftp_lstat($path);
    }
    public function isGone($path)
    {
        return !(self::$isLost && false !== strpos($path, '/.chunks')) && parent::isGone($path);
    }
    public function unlinkFile($path)
    {
        return ('' === self::$keeps || basename($path) !== self::$keeps) && @unlink($path);
    }
}
$hadSsh = FogTestHarness::getStatic('FOGBase', 'FOGSSH');
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new PoolRemoveSsh());
$disk = "$dir/disk";
/** The record of the pool with this content in dev-https, path => text. */
$upload = static function (array $files, array $folders = []) use ($pdo, $disk): int {
    LocalDiskSsh::remove($disk);
    mkdir($disk);
    foreach (array_merge($folders, array_map('dirname', array_keys($files))) as $folder) {
        is_dir("$disk/$folder") || mkdir("$disk/$folder", 0777, true);
    }
    foreach ($files as $name => $text) {
        file_put_contents("$disk/$name", $text);
    }
    $pdo->exec('DELETE FROM tasks');
    $pdo->exec('DELETE FROM storageNodePaths');
    $pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpEnabled, snpFilesystemUUID) "
        . "VALUES (3, '/data/images', '$disk', 1, 'abcd-1234')");
    return (int)$pdo->lastInsertId();
};
$has = static function (int $id) use ($column): bool {
    return ['1'] === $column("SELECT COUNT(*) FROM storageNodePaths WHERE snpID = $id");
};
$audit = static function () use ($column): string {
    return (string)$column("SELECT alText FROM auditLog WHERE alType = 'storagenode.pool.remove' OR alType LIKE 'storagenode.pool.%' ORDER BY alID DESC LIMIT 1")[0];
};
$mac = 'dev-https/0011223344aa';

$one = $upload([]);
$t->check('uploads: with no such folder the pool goes, with the plain notice', $notice === StoragePools::remove(3, $one) && !$has($one));
$one = $upload(["$mac/d1.mbr" => 'x', "$mac/d1p1.img.part" => 'half', "$mac/d1p2.img.part" => ''], ['dev-https/0011223344bb']);
$got = StoragePools::remove(3, $one);
$t->check('uploads: a cut-off one and an empty folder are deleted, and the audit row names them: ' . $audit(), $notice === $got && !$has($one)
    && !file_exists("$disk/dev-https") && "pool $one /data/images, deleted: $mac, dev-https/0011223344bb" === $audit());
$one = $upload(["$mac/d1p1.img.part" => 'half', 'dev-https/other/x.part' => 'x', 'image/d1.mbr' => 'x']);
$t->check('uploads: only the folders that FOG makes are touched', $notice === StoragePools::remove(3, $one)
    && !file_exists("$disk/$mac") && is_file("$disk/dev-https/other/x.part") && is_file("$disk/image/d1.mbr"));

$whole = "The folder /data/images/$mac on the storage node has the upload of a failed capture. "
    . 'Copy what you need, delete the folder, and remove the storage pool again.';
$one = $upload(["$mac/d1.mbr" => 'x', "$mac/d1p1.img" => 'all']);
$is('uploads: a whole one refuses, with its folder', 409, $whole, static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and nothing is gone', $has($one) && is_file("$disk/$mac/d1p1.img") && is_file("$disk/$mac/d1.mbr"));
$one = $upload(['dev-https/0011223344a0/d1.img.part' => 'half', 'dev-https/0011223344a0/d1.mbr' => 'x', "$mac/d1p1.img" => 'all']);
$is('uploads: a whole one after a cut-off one refuses', 409, $whole, static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and every file is still there', $has($one) && is_file("$disk/$mac/d1p1.img")
    && is_file("$disk/dev-https/0011223344a0/d1.img.part") && is_file("$disk/dev-https/0011223344a0/d1.mbr"));
$one = $upload(["$mac/d1p1.img.part" => 'x', 'keep/me' => 'x']);
symlink("$disk/keep", "$disk/$mac/link");
$is('uploads: one with a link in it refuses', 409, $whole, static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and nothing is gone from the target of the link', $has($one) && is_file("$disk/keep/me") && is_file("$disk/$mac/d1p1.img.part"));
$one = $upload(['keep/a.part' => 'x'], ['dev-https']);
symlink("$disk/keep", "$disk/$mac");
$t->check('uploads: a link in place of the folder is not followed', $notice === StoragePools::remove(3, $one) && is_file("$disk/keep/a.part"));
$one = $upload(["$mac/d1p1.img.part" => 'x']);
PoolRemoveSsh::$keeps = 'd1p1.img.part';
$is('uploads: a file that cannot be deleted refuses', 409, $whole, static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and the pool is there', $has($one));
$one = $upload(["$mac/a.mbr" => 'x', "$mac/d1p1.img.part" => 'x']);
$is('uploads: a delete that stops halfway refuses', 409, $whole, static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and the audit row names the folder: ' . $audit(), $has($one) && "pool $one not removed, deleted: $mac" === $audit());
PoolRemoveSsh::$keeps = '';

// ==== remove() and the older generations of this server (#4185).
$uuid = static function (string $value) use ($pdo): void {
    $pdo->prepare("REPLACE INTO globalSettings (settingKey, settingDesc, settingValue, settingCategory) VALUES ('FOG_UUID', '', ?, 'General Settings')")
        ->execute([$value]);
    StoragePools::clearSettingsCache('FOG_UUID');
};
$chunks = '/data/images/.chunks/fog-one-1';
$stays = " The folder $chunks stays on the disk. It can hold older generations of images. FOG does not delete it.";
$unknown = " FOG could not look for older generations of images in this storage pool. They are in the folder $chunks, if there are any. FOG does not delete them.";
$uuid('one-1');
$one = $upload(['.chunks/fog-one-1/archive/r.json' => 'x', '.chunks/fog-two/archive/r.json' => 'x']);
$got = StoragePools::remove(3, $one);
$t->check("generations: the message names the folder of this server, and it stays: $got", $notice . $stays === $got && !$has($one)
    && is_file("$disk/.chunks/fog-one-1/archive/r.json"));
$one = $upload(['.chunks/fog-two/archive/r.json' => 'x']);
$t->check('generations: a folder of another server has no message', $notice === StoragePools::remove(3, $one));
// What a move of an image left there (#3128).
$token = str_repeat('0a', 16);
$private = "$chunks/move/$token";
$oldText = " The folder $private-old has the old files of an image that FOG moved. It can be incomplete. Check that the image deploys, then delete this folder by hand.";
$newText = " The folder $private-new is a copy that FOG does not use. Delete it by hand.";
$one = $upload([".chunks/fog-one-1/move/$token-old/d1.mbr" => 'x', ".chunks/fog-one-1/move/$token-new/d1.mbr" => 'x', '.chunks/fog-one-1/move/x' => 'x',
    '.chunks/fog-one-1/owner' => 'x']);
$got = StoragePools::remove(3, $one);
$t->check("moves: the message names each folder of a move, and no generations: $got", $notice . $newText . $oldText === $got
    && is_file("$disk/.chunks/fog-one-1/move/$token-old/d1.mbr"));
$one = $upload([".chunks/fog-one-1/move/$token-old/d1.mbr" => 'x', '.chunks/fog-one-1/store/x' => 'x']);
$got = StoragePools::remove(3, $one);
$t->check("moves: ...and with generations both: $got", $notice . $stays . $oldText === $got);
$one = $upload(['.chunks/fog-one-1/owner' => 'x'], ['.chunks/fog-one-1/move']);
$t->check('moves: an empty move folder and the owner file have no message', $notice === StoragePools::remove(3, $one));
$one = $upload(['image/d1.mbr' => 'x']);
$t->check('generations: with no .chunks there is no message', $notice === StoragePools::remove(3, $one));
$one = $upload(['.chunks/fog-one-1/archive/r.json' => 'x']);
PoolRemoveSsh::$isMounted = false;
$got = StoragePools::remove(3, $one);
$t->check("generations: a pool that FOG could not read says so, with the path: $got", "$notice $unread$unknown" === $got);
PoolRemoveSsh::$isMounted = true;
$one = $upload(['.chunks/fog-one-1/archive/r.json' => 'x']);
PoolRemoveSsh::$isLost = true;
$got = StoragePools::remove(3, $one);
PoolRemoveSsh::$isLost = false;
$t->check("generations: ...also when the session is lost after the uploads were read: $got", $notice . $unknown === $got);
$one = $upload(['.chunks/fog-one-1/archive/r.json' => 'x']);
$pdo->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/data/images', ngmFTPPath = '$disk' WHERE ngmID = 3");
$t->check('generations: the record of the own folder has no message', null === StoragePools::remove(3, $one));
$pdo->exec("UPDATE nfsGroupMembers SET ngmRootPath = '/images/', ngmFTPPath = '/ftp/images' WHERE ngmID = 3");
$uuid('');
$one = $upload(['.chunks/fog-one-1/archive/r.json' => 'x']);
$t->check('generations: a server with no ID says nothing', $notice === StoragePools::remove(3, $one));

$one = $upload(["$mac/d1p1.img.part" => 'x']);
$pdo->exec("INSERT INTO tasks (taskName, taskHostID, taskTypeID, taskStateID, taskCapturePathID) VALUES ('cap', 1, 2, $live, $one)");
$is('uploads: one of an active capture refuses the removal', 409, 'An active capture is using this storage pool', static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and its file is there', $has($one) && is_file("$disk/$mac/d1p1.img.part"));
$pdo->exec('UPDATE tasks SET taskStateID = ' . (int)(new TaskState())->getCancelledState());
$t->check('uploads: after the cancel of that capture it is deleted with the pool', $notice === StoragePools::remove(3, $one)
    && !$has($one) && !file_exists("$disk/$mac"));
$one = $upload(["$mac/d1p1.img.part" => 'x']);
$image(50);
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (50, 3, $one)");
$is('uploads: a pool with an image refuses first', 409, '1 image uses this pool', static function () use ($one) {
    StoragePools::remove(3, $one);
});
$t->check('uploads: ...and nothing was deleted', is_file("$disk/$mac/d1p1.img.part"));
$pdo->exec('DELETE FROM imageOnNode');
PoolRemoveSsh::$isMounted = false;
$t->check('uploads: with another disk there the pool goes, nothing is deleted, and the notice says so', "$notice $unread" === StoragePools::remove(3, $one)
    && !$has($one) && is_file("$disk/$mac/d1p1.img.part"));
$t->check('uploads: each session is closed', 0 === PoolRemoveSsh::$open);
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $hadSsh);

// ==== A change of a node, and of its extra addresses.
/** A new record, or a changed one. */
$save = static function (?int $id, array $fields): bool {
    /** @var \FOG\Base\FOGController $record */
    $record = (new \ReflectionClass(StorageNode::class))->newInstance($id ?? '');
    foreach ($fields as $key => $value) {
        $record->set($key, $value);
    }
    return (bool)$record->save();
};
$new = static function (string $name, string $ip, string $root) use ($save): bool {
    return $save(null, ['name' => $name, 'ip' => $ip, 'path' => $root, 'ftppath' => $root, 'snapinpath' => '/s', 'sslpath' => '/t',
        'storagegroupID' => 1, 'user' => 'fogproject', 'pass' => 'x', 'isEnabled' => 1, 'maxClients' => 1]);
};
$reset();
$node(4, 'fourth', '192.0.2.4', '/fourth');
$t->check('with no extra pool two records of a machine can have one folder', $new('same', '192.0.2.3', '/images')
    && $save(4, ['path' => '/fourth/new', 'isExternal' => 1]) && $save(4, ['path' => '/fourth', 'isExternal' => 0]));
$pdo->exec("DELETE FROM nfsGroupMembers WHERE ngmMemberName = 'same'");
StoragePools::add(3, '/data/images', 0);
$stored = 'SELECT CONCAT_WS("|", ngmID, ngmMemberName, ngmHostname, ngmIsExternal, ngmRootPath, ngmFTPPath, ngmSnapinPath, ngmSSLPath) FROM nfsGroupMembers ORDER BY ngmID';
$before = $column($stored);
$overlap = '/data/images of the storage node store2';
$is('a new record of the machine with a folder in the pool', 409, $overlap, static function () use ($new) {
    $new('twin', '192.0.2.3', '/data/images/in');
});
foreach (['path' => '/data', 'ftppath' => '/data/images/', 'snapinpath' => '/data/images/s', 'sslpath' => '/data/images'] as $field => $value) {
    $is("a new $field of the node on its pool", 409, $overlap, static function () use ($save, $field, $value) {
        $save(3, [$field => $value]);
    });
}
$is('a node with an extra pool cannot become external', 409, 'external', static function () use ($save) {
    $save(3, ['isExternal' => 1]);
});
$t->check('no refused save is in the database', $before === $column($stored));

// A new FTP path of the node: the record of its own folder follows it (#4122).
$paths = 'SELECT CONCAT_WS("|", snpPath, snpFtpPath, IFNULL(snpDefault, 0), IFNULL(snpFilesystemUUID, "")) FROM storageNodePaths WHERE snpNodeID = 3 ORDER BY snpID';
foreach (['the default' => 1, 'not the default' => null] as $name => $default) {
    $reset();
    $add = $pdo->prepare("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpEnabled, snpFilesystemUUID) VALUES (3, ?, ?, ?, 1, 'u-1')");
    $add->execute(['/images', '/ftp/images', $default]);
    $add->execute(['/data/images', '/data/images', null === $default ? 1 : null]);
    $t->check("$name: the node takes a new FTP path", $save(3, ['ftppath' => '/ftp/new']));
    $got = $column($paths);
    $t->check("$name: its own folder has the new FTP path, and the pool keeps its own: " . json_encode($got),
        0 === strpos($got[0], '/images|/ftp/new|' . (int)$default . '|') && 0 === strpos($got[1], '/data/images|/data/images|'));
    $listed = StoragePools::listing(3);
    $t->check("$name: it is still the own folder, with one row", [true, false] === array_column($listed, 'own'));
}
$reset();
$pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpEnabled) VALUES (3, '/images', '/ftp/images', 1)");
$save(3, ['path' => '/moved', 'ftppath' => '/ftp/moved']);
$t->check('a new root path is another folder, so the record stays', ['/images|/ftp/images|0|'] === $column($paths));
$reset();
$node(4, 'fourth', '192.0.2.4', '/fourth');
StoragePools::add(3, '/data/images', 0);
// Nobody can tell where these are. Only an add of a pool asks for that.
$t->check('a new record with a name that does not resolve is saved', $new('lost', 'lost.invalid', '/data/images/in'));
$t->check('a new record with only an IPv6 address, beside a store with only IPv4, is saved', $new('six', '2001:db8::5', '/data/images/in'));
/** Saves a record as the General tab does: it sets each field, and changes one. */
$form = static function (int $id) use ($save): bool {
    $record = new StorageNode($id);
    $fields = ['maxClients' => 7];
    foreach (['name', 'ip', 'isExternal', 'path', 'ftppath', 'snapinpath', 'sslpath', 'storagegroupID', 'user', 'pass'] as $key) {
        $fields[$key] = $record->get($key);
    }
    return $save($id, $fields);
};
$lost = (int)$column("SELECT ngmID FROM nfsGroupMembers WHERE ngmMemberName = 'lost'")[0];
$t->check('new max clients on a record with a name that does not resolve are saved', $form($lost)
    && ['7'] === $column("SELECT ngmMaxClients FROM nfsGroupMembers WHERE ngmID = $lost"));
$node(90, 'old twin', '192.0.2.3', '/data/images/in');
$t->check('new max clients on a record that overlaps since before are saved', $form(90)
    && ['7'] === $column('SELECT ngmMaxClients FROM nfsGroupMembers WHERE ngmID = 90'));
$pdo->exec("DELETE FROM nfsGroupMembers WHERE ngmMemberName IN ('lost', 'six', 'old twin')");
$t->check('a record of another machine, and a folder beside the pool, are saved', $save(4, ['path' => '/data/images'])
    && $save(3, ['path' => '/images2', 'snapinpath' => '/data/snapins']));
$is('a new address that joins two records', 409, $overlap, static function () use ($save) {
    $save(4, ['ip' => '192.0.2.3']);
});
/** An extra address of a node. */
$address = static function (int $nodeID, string $ip): bool {
    /** @var \FOG\Base\FOGController $record */
    $record = (new \ReflectionClass(NodeAddress::class))->newInstance();
    return (bool)$record->set('storagenodeID', $nodeID)->set('address', $ip)->save();
};
$is('an extra address that joins two records', 409, $overlap, static function () use ($address) {
    $address(4, '192.0.2.3');
});
$t->check('...is not saved', [] === $column('SELECT naAddress FROM nodeAddresses'));
// A user that cannot see node 3 learns no name and no folder.
$store = ['node' => 3, 'name' => 'store2', 'pool' => 1, 'path' => '/data/images'];
$texts = static function () use ($store): array {
    return [StoragePaths::overlapText('/data/images/in', $store, 4), StoragePaths::unreadText($store, 4)];
};
$perms($plain);
$t->check('a user that sees the node reads its name and folder: ' . json_encode($texts()),
    [true, true] === array_map(static function (string $text) use ($overlap): bool {
        return false !== strpos($text, $overlap);
    }, $texts()));
foreach (['of a hidden one' => [$plain, [['storagenode', 3]]], 'without storagenode.view' => [['storagenode.edit'], []]] as $name => [$held, $hidden]) {
    $perms($held);
    $t->check("...and nothing $name, got " . json_encode($texts()), !preg_grep('~store2|/data~', $texts())
        && 2 === count(preg_grep('~another storage node on the same machine~', $texts())));
}
$hidden = [];
$perms(['*']);
// Two folders that overlap since before refuse no other change. Node 4 has its
// root in the pool of node 3, and both are one machine.
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.3' WHERE ngmID = 4");
$t->check('an overlap from before: "external", a snapin path and an extra address are saved', $save(4, ['isExternal' => 1])
    && $save(4, ['isExternal' => 0, 'snapinpath' => '/snapins4/new']) && $address(4, '192.0.2.55') && $address(3, '192.0.2.56'));
$is('...but a second folder in the pool is not', 409, $overlap, static function () use ($save) {
    $save(4, ['snapinpath' => '/data/images/s']);
});
$is('...and another folder in it for the root is not', 409, $overlap, static function () use ($save) {
    $save(4, ['path' => '/data/images/other']);
});
// A snapin folder in the pool since before does not let the images follow it.
$fourth = $pdo->query('SELECT ngmRootPath, ngmFTPPath, ngmSnapinPath FROM nfsGroupMembers WHERE ngmID = 4')->fetch(\PDO::FETCH_NUM);
$put = $pdo->prepare('UPDATE nfsGroupMembers SET ngmRootPath = ?, ngmFTPPath = ?, ngmSnapinPath = ? WHERE ngmID = 4');
$put->execute(['/fourth', '/fourth', '/data/images/in']);
$is('...and the root in the folder that only the snapins had there is not', 409, $overlap, static function () use ($save) {
    $save(4, ['path' => '/data/images/in', 'ftppath' => '/data/images/in']);
});
$put->execute($fourth);
// An external node that had an extra pool before the rules.
$pdo->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 1 WHERE ngmID = 3');
$t->check('an external node with an extra pool from before: a snapin path and an extra address are saved',
    $save(3, ['snapinpath' => '/snapins3/new']) && $address(3, '192.0.2.57'));
$pdo->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 0 WHERE ngmID = 3');
$is('...and one that is not external still cannot become it', 409, 'external', static function () use ($save) {
    $save(3, ['isExternal' => 1]);
});
$pdo->exec("INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint) VALUES (4, 'key', 'one') ON DUPLICATE KEY UPDATE niFingerprint = 'one'");
$pdo->exec("UPDATE nodeIdentities SET niFingerprint = 'one' WHERE niNodeID = 3");
$t->check('...and a new address of a record that stays on the machine by its key is saved', $save(4, ['ip' => '192.0.2.4']));
$pdo->exec("UPDATE nodeIdentities SET niFingerprint = CONCAT('own', niNodeID)");
$pdo->exec('DELETE FROM nodeAddresses');
// Node 4 has its own address again, so it is another machine than node 3. A
// third record that is on both joins them.
$node(5, 'joins', '192.0.2.5', '/fifth');
$t->check('an extra address of a third record on one machine is saved', $address(5, '192.0.2.4'));
$is('an extra address of a third record that joins two others', 409, $overlap, static function () use ($address) {
    $address(5, '192.0.2.3');
});
$is('a new address of a third record that joins two others', 409, $overlap, static function () use ($save) {
    $save(5, ['ip' => '192.0.2.3']);
});
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 5');
$pdo->exec('DELETE FROM nodeAddresses');
$t->check('another extra address is saved', $address(4, '192.0.2.44') && ['192.0.2.44'] === $column('SELECT naAddress FROM nodeAddresses'));
$pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID) VALUES (1, '/images', '/images', 'aaaa-0001'), (1, '/more/a', '/more/a', 'aaaa-0002')");
$pdo->exec("UPDATE storageNodePaths SET snpDefault = 1 WHERE snpNodeID = 1 AND snpPath = '/more/a'");
$is('a new root in the old own folder, which is then an extra pool', 409, '/images of the storage node main', static function () use ($save) {
    $save(1, ['path' => '/images/new', 'ftppath' => '/images/new']);
});
// Two records could share the own folder. That changes when it is an extra pool.
$node(6, 'shares', '192.0.2.1', '/images');
$is('a new root elsewhere, when another record has the old own folder too', 409, '/images of the storage node main', static function () use ($save) {
    $save(1, ['path' => '/fresh', 'ftppath' => '/fresh']);
});

// ==== The pool of a new image.
$reset();
$one = StoragePools::add(3, '/data/images', 0);
$two = StoragePools::add(3, '/more/a', 0);
$foreign = StoragePools::add(1, '/data/main', 0);
$own = (int)$pdo->query('SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpDefault = 1')->fetchColumn();
foreach ([1, 2, 3] as $id) {
    $image($id);
}
$image(8, 2, 1);
$perms(['image.create']);
$t->check('imagePools: the default first, then the others: ' . json_encode(StoragePools::imagePools(2, 3)), [
    ['id' => $own, 'path' => '/images/', 'default' => true],
    ['id' => $one, 'path' => '/data/images', 'default' => false],
    ['id' => $two, 'path' => '/more/a', 'default' => false]
] === StoragePools::imagePools(2, 3));
$pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = NULL, snpDefault = IF(snpID = $two, 1, NULL) WHERE snpID IN ($own, $two) ORDER BY snpID");
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $one");
$t->check('imagePools: the default first, also with no UUID; no pool that is off or has no UUID',
    [['id' => $two, 'path' => '/more/a', 'default' => true]] === StoragePools::imagePools(2, 3));
$pdo->exec("UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = $two");
$pdo->exec("DELETE FROM storageNodePaths WHERE snpID = $own");
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 1 WHERE snpID = $one");
$t->check('imagePools: the default first, also with no record', [
    ['id' => null, 'path' => '/images/', 'default' => true], ['id' => $one, 'path' => '/data/images', 'default' => false]
] === StoragePools::imagePools(2, 3));
// The callers send the master node of the primary group.
$ofNode = $pdo->query('SELECT ngmGroupID, ngmIsMasterNode, ngmIsEnabled FROM nfsGroupMembers WHERE ngmID = 3')->fetch(\PDO::FETCH_NUM);
$pdo->exec("UPDATE nfsGroupMembers SET ngmGroupID = 2, ngmIsMasterNode = '1', ngmIsEnabled = '1' WHERE ngmID = 3");
foreach (['storage node' => ['storagenode', 3], 'storage group' => ['storagegroup', 2]] as $name => $what) {
    $hidden = [$what];
    $is("assignNewImage: a hidden $name", 404, "$name was not found", static function () use ($one) {
        StoragePools::assignNewImage(1, [1, 2], 3, $one);
    });
    $t->check("imagePools: a hidden $name gives an empty list", [] === StoragePools::imagePools(2, 3));
}
$pdo->prepare('UPDATE nfsGroupMembers SET ngmGroupID = ?, ngmIsMasterNode = ?, ngmIsEnabled = ? WHERE ngmID = 3')->execute($ofNode);
$hidden = [['storagegroup', 2]];
$is('assignNewImage: a hidden group and no node', 404, 'storage group was not found', static function () use ($one) {
    StoragePools::assignNewImage(1, [1, 2], null, $one);
});
$is('assignNewImage: no group beside a hidden one', 404, 'storage group was not found', static function () use ($one) {
    StoragePools::assignNewImage(1, [0, 2], null, $one);
});
$hidden = [];
$is('assignNewImage: a pool and no group', 404, 'storage group was not found', static function () use ($one) {
    StoragePools::assignNewImage(1, [0], null, $one);
});
$pdo->exec("UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $two");
$pdo->exec("INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskImageID) VALUES (1, $live, 2, 2)");
foreach ([
    'a pool with no node' => [409, 'master node', 1, null, $one],
    // The same answer for these two: an ID cannot be probed.
    'a pool of another node' => [404, 'This storage pool was not found on the storage node.', 1, 3, $foreign],
    'a pool that is not there' => [404, 'This storage pool was not found on the storage node.', 1, 3, 9999],
    'a pool that is off' => [409, 'turned off', 1, 3, $two],
    'an image that is not there' => [404, 'image was not found', 99, 3, $one],
    'an image with data' => [409, 'data or an active task', 8, 3, $one],
    'an image with a task' => [409, 'data or an active task', 2, 3, $one]
] as $name => [$code, $part, $imageID, $nodeID, $id]) {
    $is("assignNewImage: $name", $code, $part, static function () use ($imageID, $nodeID, $id) {
        StoragePools::assignNewImage($imageID, [2], $nodeID, $id);
    });
}
$t->check('assignNewImage: no pool and no refusal wrote a row', [] === $column('SELECT ionImageID FROM imageOnNode'));
$audits = $rows()[1];
StoragePools::assignNewImage(1, [2], 3, $one);
$t->check('assignNewImage: the image is in the pool, with no pool audit row', $one === StoragePools::assignedPool(1, 3)
    && null === StoragePools::assignedPool(2, 3) && $audits === $rows()[1]);
$is('assignNewImage: it never moves an image', 409, 'has a storage pool', static function () use ($one) {
    StoragePools::assignNewImage(1, [2], 3, $one);
});
$perms(['*']);

// A storage node changes no pool.
$before = $rows();
$places = $column('SELECT CONCAT_WS("|", ionImageID, ionPathID) FROM imageOnNode');
NodeWrites::useForTest(null, true);
$is('changePool() on a storage node', 409, 'main server', static function () use ($one) {
    StoragePaths::changePool(3, $one, ['minFree' => 99]);
});
$is('changeDefault() on a storage node', 409, 'main server', static function () use ($one) {
    StoragePaths::changeDefault(3, $one);
});
$is('removePool() on a storage node', 409, 'main server', static function () use ($two) {
    StoragePaths::removePool(3, $two);
});
$is('assignImage() on a storage node', 409, 'main server', static function () use ($one) {
    StoragePaths::assignImage(3, 3, $one);
});
NodeWrites::useForTest();
$t->check('...changes nothing', $before === $rows() && $places === $column('SELECT CONCAT_WS("|", ionImageID, ionPathID) FROM imageOnNode'));

// ==== An image with a record for the node's own folder, read on the node.
findmntStub($dir . '/bin');
mkdir($dir . '/own');
symlink($dir . '/own', $dir . '/link');
symlink($dir . '/own', $dir . '/ftp');
/** Each folder that a reader of the placement of image 1 gets, on the node and from another machine. */
$readers = static function (): array {
    $node = new StorageNode(3);
    $service = (new \ReflectionClass(ImageVerify::class))->newInstanceWithoutConstructor();
    $pull = (new \ReflectionClass(ImagePull::class))->newInstanceWithoutConstructor();
    $replica =new \ReflectionMethod(FOGService::class, 'imageReplicaPlacement');
    if (PHP_VERSION_ID < 80100) {
        $replica->setAccessible(true);
    }
    $record = (object)['id' => 3];
    return [
        'boot menu, multicast, verify' => [StoragePaths::placement(new Image(1), $node, true), StoragePaths::placement(new Image(1), $node)],
        'replication source and target' => [$replica->invoke($service, new Image(1), $record, true), $replica->invoke($service, new Image(1), $record, false)],
        'pull' => $pull->receiverRoot($record, 1),
        'capture' => StoragePaths::capturePlacement(new Image(1), $node),
        'sweep' => StoragePaths::isAssigned(1, 3)
    ];
};
foreach (['folder' => realpath($dir . '/own'), 'symbolic link' => $dir . '/link'] as $name => $root) {
    foreach (['a new default' => true, 'assignNewImage() of the default' => false] as $how => $isSwitch) {
        $reset();
        $pdo->exec("UPDATE nfsGroupMembers SET ngmRootPath = '$root/', ngmFTPPath = '$dir/ftp' WHERE ngmID = 3");
        $image(1);
        $pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault) VALUES (3, '$root', '$dir/ftp', 1)");
        $own = (int)$pdo->lastInsertId();
        $implicit = $readers();
        $pdo->exec("INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID) VALUES (3, '/data/images', '/data/images', 'abcd-1234')");
        if ($isSwitch) {
            StoragePools::edit(3, (int)$pdo->lastInsertId(), ['default' => true]);
        } else {
            StoragePools::assignNewImage(1, [2], 3, $own);
        }
        $t->check("$how, own $name: the image has a record", $own === StoragePools::assignedPool(1, 3));
        $local = static function (): array {
            return StoragePaths::resolve(new Image(1), new StorageNode(3), true);
        };
        $got = $refusal($local);
        $t->check("$how, own $name: works with no UUID, got " . json_encode($got), null === $got && $root === $local()['path']);
        foreach (null === $got ? $readers() : [] as $reader => $answer) {
            $t->check("$how, own $name: the same as with no record, for $reader: " . json_encode($answer), $implicit[$reader] === $answer);
        }
        $pdo->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 1 WHERE ngmID = 3');
        $got = $refusal($local);
        $t->check("$how, own $name: works when the node is external, got " . json_encode($got), null === $got);
        $pdo->exec('UPDATE nfsGroupMembers SET ngmIsExternal = 0 WHERE ngmID = 3');
        $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = 'abcd-1234' WHERE snpID = $own");
        $t->check("$how, own $name: works with its UUID", null === $refusal($local));
        $pdo->exec("UPDATE storageNodePaths SET snpFilesystemUUID = 'ffff-0000' WHERE snpID = $own");
        $is("$how, own $name: another UUID is refused", 0, 'is not mounted, or another disk is mounted there.', $local);
    }
}
// Another folder keeps both rules.
$pdo->exec("UPDATE storageNodePaths SET snpPath = '$dir/link', snpFtpPath = '$dir/link' WHERE snpID = $own");
$pdo->exec('UPDATE nfsGroupMembers SET ngmRootPath = "/images", ngmFTPPath = "/images" WHERE ngmID = 3');
$is('an additional pool that is a link is refused', 0, 'is unavailable', $local);
$t->check('an additional pool is managed, and is one for the sweep', StoragePaths::placement(new Image(1), new StorageNode(3))['managed']
    && StoragePaths::isAssigned(1, 3));
$pdo->exec("UPDATE storageNodePaths SET snpPath = '" . realpath($dir . '/own') . "', snpFilesystemUUID = NULL WHERE snpID = $own");
$is('an additional pool with no UUID is refused', 0, 'No filesystem UUID recorded', $local);

// ==== Two at once.
if (!function_exists('pcntl_fork')) {
    $t->check('this test needs the pcntl extension', false);
    $t->finish();
}
$pools = "SELECT snpPath FROM storageNodePaths WHERE snpNodeID = 3 ORDER BY snpID";
/** A call that adds a pool to node 3. */
$add = static function (string $path = '/data/images'): callable {
    return static function () use ($path) {
        return StoragePools::add(3, $path, 0);
    };
};
$reset();
[$waited, $got] = $race($lockNodes, [$add(), $add()]);
$codes = array_column($got, 1);
sort($codes);
$t->check('two adds of one path: one pool and one 409, got ' . json_encode($got), $waited && [0, 409] === $codes
    && ['/images/', '/data/images'] === $column($pools));

$reset();
[$waited, $got] = $race($lockNodes, [$add(), $add('/data/images/in')]);
$codes = array_column($got, 1);
sort($codes);
$t->check('two adds, one in the other: one pool, got ' . json_encode($got), $waited && [0, 409] === $codes && 2 === count($column($pools)));

// A node change that is not stored yet when the add asks its first questions.
foreach ([
    'a new record' => "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, ngmHostname, ngmUser) "
        . "VALUES (5, 'late', 1, '/data/images/in', '/data/images/in', '192.0.2.3', 'x')",
    'a new path' => "UPDATE nfsGroupMembers SET ngmSnapinPath = '/data/images/in' WHERE ngmID = 3",
    'a new address of another record' => "UPDATE nfsGroupMembers SET ngmHostname = '192.0.2.3' WHERE ngmID = 4",
    'a new extra address of another record' => "INSERT INTO nodeAddresses (naStorageNodeID, naAddress, naFamily) VALUES (4, '192.0.2.3', 4)"
] as $name => $sql) {
    $reset();
    $node(4, 'twin', '192.0.2.4', '/data/images/in');
    [$waited, $got] = $race(static function (\PDO $holder) use ($lockNodes, $sql): void {
        $lockNodes($holder);
        $holder->exec($sql);
    }, [$add()]);
    $t->check("an add beside $name is refused, got " . json_encode($got), $waited && 409 === $got[0][1] && [] === $column($pools));
}
// Both through FOG, in either order: only one of them can win.
foreach ([
    'a new record' => static function () use ($new) {
        return $new('late', '192.0.2.3', '/data/images/in');
    },
    'a new path' => static function () use ($save) {
        return $save(3, ['snapinpath' => '/data']);
    },
    'a new address' => static function () use ($save) {
        return $save(4, ['ip' => '192.0.2.3']);
    },
    'a new extra address' => static function () use ($address) {
        return $address(4, '192.0.2.3');
    }
] as $name => $call) {
    $reset();
    $node(4, 'twin', '192.0.2.4', '/data/images/in');
    [$waited, $got] = $race($lockNodes, [$add(), $call]);
    $codes = array_column($got, 1);
    sort($codes);
    $t->check("an add and $name at once: one of them is refused, got " . json_encode($got), $waited && [0, 409] === $codes);
}

$start = static function () use ($reset, $image): int {
    $reset();
    $image(1);
    $image(2);
    return StoragePools::add(3, '/data/images', 0);
};
$ops = [
    'remove' => static function (int $id): callable {
        return static function () use ($id) {
            return StoragePools::remove(3, $id);
        };
    },
    'disable' => static function (int $id): callable {
        return static function () use ($id) {
            return StoragePools::edit(3, $id, ['enabled' => false])['id'];
        };
    }
];
foreach ($ops as $name => $op) {
    $one = $start();
    [$waited, $got] = $race(static function (\PDO $holder) use ($one, $live): void {
        $holder->exec("INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskImageID, taskCapturePathID) VALUES (1, $live, 2, 1, $one)");
    }, [$op($one)]);
    $t->check("$name beside a new capture is refused, got " . json_encode($got), $waited && 409 === $got[0][1]
        && false !== strpos($got[0][2], 'active capture') && ['1'] === $column("SELECT snpEnabled FROM storageNodePaths WHERE snpID = $one"));

    // The other order: the change is made, and not stored yet.
    $one = $start();
    $change = 'remove' === $name ? "DELETE FROM storageNodePaths WHERE snpID = $one" : "UPDATE storageNodePaths SET snpEnabled = 0 WHERE snpID = $one";
    $hold = static function (\PDO $holder) use ($lockNodes, $change): void {
        $lockNodes($holder);
        $holder->exec($change);
    };
    [$waited, $got] = $race($hold, [static function () use ($one) {
        StoragePools::assignNewImage(1, [2], 3, $one);
    }]);
    $t->check("assignNewImage() beside a $name is refused, got " . json_encode($got), $waited && ('remove' === $name ? 404 : 409) === $got[0][1]
        && [] === $column('SELECT ionImageID FROM imageOnNode'));

    $one = $start();
    [$waited, $got] = $race($lockNodes, [$op($one), static function () use ($one) {
        StoragePools::assignNewImage(1, [2], 3, $one);
    }]);
    $t->check("$name and assignNewImage() at once: no image in a pool that is gone, got " . json_encode($got), $waited && (0 === $got[0][1] || 0 === $got[1][1])
        && ('disable' === $name || 0 !== $got[0][1] || 0 !== $got[1][1])
        && (0 === $got[1][1] ? [(string)$one] : []) === $column('SELECT ionPathID FROM imageOnNode'));
}
// A capture that comes after the change does not start.
$one = $start();
$pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (1, 3, $one)");
StoragePools::edit(3, $one, ['enabled' => false]);
$is('a capture to a pool that is off is refused at its check-in', 400, 'is turned off', static function () use ($one) {
    StoragePaths::assertCaptureStore(new Image(1), new StorageNode(3), $one);
});
$pdo->exec('DELETE FROM imageOnNode');
StoragePools::remove(3, $one);
$is('a capture to a pool that is gone cannot be stored', 0, '', static function () use ($pdo, $one, $live) {
    try {
        $pdo->exec("INSERT INTO tasks (taskID, taskStateID, taskTypeID, taskCapturePathID) VALUES (1, $live, 2, $one)");
    } catch (\PDOException $e) {
        throw new \RuntimeException($e->getMessage());
    }
});

// A new image that is not stored yet when the default changes.
$one = $start();
[$waited, $got] = $race(static function (\PDO $holder): void {
    $holder->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) VALUES (3, 'image3', 'image3', 1, 1)");
    $holder->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES (3, 2)');
}, [static function () use ($one) {
    return StoragePools::edit(3, $one, ['default' => true])['id'];
}]);
$t->check('a new default beside a new image: the image keeps the path of its first moment, got ' . json_encode($got), $waited && $one === $got[0][0]
    && '/images/' === StoragePaths::resolve(new Image(3), new StorageNode(3))['path']);

$t->finish();
