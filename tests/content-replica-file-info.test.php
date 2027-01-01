<?php
/**
 * Signed, asynchronously confirmed managed replica files (ADR 0063, D15).
 *
 * THE RISK. The replicator deletes a file, or gives the source of an image
 * back, on the word of this answer. So a file is confirmed only with the hash
 * of the file that is there now, and only to a node that copies the image here.
 *
 * PHP version 7.4+
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Net\ContentEndpoint;
use FOG\Net\NodeIdentity;
use FOG\Service\ReplicaFileHash;

FogTestHarness::boot('replica-file-info');
$t = new FogChecks();
$root = sys_get_temp_dir() . '/fog-replica-info-' . bin2hex(random_bytes(6));
foreach (['pool/fixture/sub', 'legacy/fixture/sub', 'spool/queue', 'spool/results', 'outside'] as $dir) {
    mkdir($root . '/' . $dir, 0700, true);
}
register_shutdown_function(static function () use ($root): void {
    $files = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($root);
});
$spool = $root . '/spool';
$file = $root . '/pool/fixture/sub/data.img';
file_put_contents($file, 'target data');
file_put_contents($root . '/legacy/fixture/sub/data.img', 'legacy data');
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
openssl_pkey_export($key, $private);
file_put_contents($root . '/key', $private);
$public = openssl_pkey_get_details($key)['key'];
$now = 1800000000;
$state = ['imagePath' => 'fixture', 'imageGeneration' => 8, 'imageDataState' => 0];
$pool = $root . '/pool';
$node = static function (int $id, int $group): array {
    return ['ngmID' => $id, 'ngmHostname' => "192.0.2.$id", 'ngmGroupID' => $group, 'ngmIsEnabled' => 1];
};
// Group 21 sends: 1 is its master, 3 and 5 are its other nodes. 2 is the
// master of group 22, and 6 is another node of it. 4 is in no group of the image.
$nodes = [
    1 => $node(1, 21), 2 => $node(2, 22), 3 => $node(3, 21), 4 => $node(4, 24),
    5 => $node(5, 21), 6 => $node(6, 22)
];
$masters = [21 => 1, 22 => 2, 24 => 4];
$imageGroups = [21, 22];
$keys = [1 => $public, 3 => $public, 4 => $public];
$local = ['192.0.2.2'];
/** @var int $resolves */
$resolves = 0;
/** @var string|null $failing the part of a statement whose read fails */
$failing = null;
$rows = static function (string $sql, array $params) use (&$state, &$nodes, &$masters, &$imageGroups, $keys): array {
    FogFakeDb::assertBindable($sql, $params);
    if (false !== strpos($sql, 'nodeIdentities')) {
        return isset($keys[$params[':id']]) ? [['niPublicKey' => $keys[$params[':id']]]] : [];
    }
    if (isset($params[':group'])) {
        $id = $masters[$params[':group']] ?? 0;
        return isset($nodes[$id]) ? [$nodes[$id]] : [];
    }
    if (false !== strpos($sql, 'nfsGroupMembers')) {
        return isset($nodes[$params[':id']]) ? [$nodes[$params[':id']]] : [];
    }
    if (false !== strpos($sql, 'imageGroupAssoc')) {
        return array_map(static function (int $id): array {
            return ['igaStorageGroupID' => $id];
        }, $imageGroups);
    }
    if (false !== strpos($sql, 'MIN(')) {
        return [['igaStorageGroupID' => 21]];
    }
    if (false !== strpos($sql, 'FROM `images`') && 7 === $params[':id']) {
        return [$state];
    }
    return [];
};
$io = [
    // As ContentToken::rows(): a failed read looks like "no rows".
    'rows' => static function (string $sql, array $params) use ($rows, &$failing): array {
        return null !== $failing && false !== strpos($sql, $failing) ? [] : $rows($sql, $params);
    },
    'replicaRows' => static function (string $sql, array $params) use ($rows, &$failing): array {
        if (null !== $failing && false !== strpos($sql, $failing)) {
            throw new \PDOException('the database went away');
        }
        return $rows($sql, $params);
    },
    'isLocal' => static function (string $address) use (&$local): bool {
        return in_array($address, $local, true);
    },
    'now' => static function () use (&$now): int {
        return $now;
    },
    'replicaHashDir' => static function () use ($spool): string {
        return $spool;
    },
    'replicaForeign' => static function (int $image, string $folder, string $path): bool {
        return 0 === strpos($path, 'other/');
    },
    'replicaPool' => static function () use (&$resolves, &$pool): string {
        $resolves++;
        return $pool;
    }
];
$operation = ContentEndpoint::REPLICA_FILE_INFO;
$send = static function (array $query = [], array $headers = [], ?string $bearer = null) use ($io, $root, &$now, $operation): array {
    $query += ['op' => $operation, 'imageid' => '7', 'nodeid' => '2', 'path' => 'sub/data.img'];
    $headers += ['id' => '1', 'time' => (string)$now, 'addr' => '192.0.2.1'];
    $headers += [
        'sig' => NodeIdentity::signText(
            $root . '/key',
            ContentEndpoint::nodeText($operation, $query['imageid'], $query['nodeid'], $query['path'], $headers['id'], $headers['time'])
        )
    ];
    return ContentEndpoint::handle($bearer, $query, $io, $headers);
};
$resolved = static function (int $image, int $node, string $path) use ($io): ?array {
    return ContentEndpoint::replicaSnapshot($image, $node, $path, $io);
};
// The clock of the worker, relative to the real one: two minutes on, every
// file of this test is old enough to be read.
$clock = 120;
$reconnects = 0;
/** @var array<int, array{int, int}> $gone */
$gone = [];
$worker = [
    'now' => static function () use (&$clock): int {
        return time() + $clock;
    },
    'reconnect' => static function () use (&$reconnects): void {
        $reconnects++;
    },
    'gone' => static function (int $image, int $node) use (&$gone): bool {
        return in_array([$image, $node], $gone, true);
    }
];
$work = static function (?callable $resolve = null) use ($spool, $resolved, $worker) {
    try {
        return ReplicaFileHash::process(0, $spool, $resolve ?? $resolved, $worker);
    } catch (\Throwable $error) {
        return ['escaped: ' . $error->getMessage()];
    }
};
$queued = static function () use ($spool): array {
    return glob($spool . '/queue/*.json') ?: [];
};
$stored = static function () use ($spool): array {
    return glob($spool . '/results/*.json') ?: [];
};
$empty = static function () use ($spool): void {
    foreach (array_merge(glob($spool . '/queue/*') ?: [], glob($spool . '/results/*') ?: []) as $entry) {
        unlink($entry);
    }
};
$shaOf = static function (array $answer): ?string {
    return json_decode($answer['body'], true)['sha256'] ?? null;
};

// --- 1. Who may ask --------------------------------------------------------
foreach ([
    'unenrolled signer' => $send([], ['id' => '2', 'addr' => '192.0.2.2']),
    'signature absent' => $send([], ['sig' => '', 'mac' => str_repeat('a', 64)]),
    'stale signed request' => $send([], ['time' => (string)($now - 301)]),
    'Bearer token is not accepted' => $send([], [], 'test-token')
] as $label => $answer) {
    $t->check($label, 401 === $answer['status']);
}
foreach ([
    'wrong address' => $send([], ['addr' => '192.0.2.3']),
    'non-master' => $send([], ['id' => '3', 'addr' => '192.0.2.3']),
    'unrelated master' => $send([], ['id' => '4', 'addr' => '192.0.2.4']),
    'nonlocal recipient' => $send(['nodeid' => '3'])
] as $label => $answer) {
    $t->check($label, 403 === $answer['status']);
}
// Only a pull may come from the replication address (ADR 0076).
$nodes[1]['ngmReplicationIP'] = '198.51.100.1';
$t->check('the replication address of the sender', 403 === $send([], ['addr' => '198.51.100.1'])['status']);
unset($nodes[1]['ngmReplicationIP']);
$local = ['192.0.2.1', '192.0.2.2', '192.0.2.4', '192.0.2.5', '192.0.2.6'];
$t->check('a recipient that is not the master of its group is refused to another group', 403 === $send(['nodeid' => '6'])['status']);
$t->check('a recipient whose group does not hold the image is refused', 403 === $send(['nodeid' => '4'])['status']);
$t->check('a node does not ask itself', 403 === $send(['nodeid' => '1'])['status']);
$nodes[1]['ngmIsEnabled'] = 0;
$t->check('a requester that is not enabled is refused', 403 === $send()['status']);
$nodes[1]['ngmIsEnabled'] = 1;
$sql = '';
(new \ReflectionMethod(\FOG\Items\StorageNode::class, 'groupMasterRow'))->invoke(null, 21, static function (string $text) use (&$sql): array {
    $sql = $text;
    return [];
});
$t->check('the master of a group is read among its enabled nodes only', false !== strpos($sql, "AND `ngmIsEnabled` = '1'"));
$nodes[2]['ngmIsEnabled'] = 0;
$t->check('a recipient that is not enabled is refused', 403 === $send()['status']);
$t->check('the worker does not read for a recipient that is not enabled', null === $resolved(7, 2, 'sub/data.img'));
$nodes[2]['ngmIsEnabled'] = 1;
$nodes[5]['ngmIsEnabled'] = 0;
$t->check('nor is one of the group of the sender', 403 === $send(['nodeid' => '5'])['status']);
$nodes[5]['ngmIsEnabled'] = 1;
$imageGroups = [];
$t->check('an image with no storage group is refused, with no fall back to the lowest group', 403 === $send(['nodeid' => '5'])['status']);
$imageGroups = [21, 22];
/** @var int $resolves */
$resolves = 0;
foreach (['nodeIdentities', 'WHERE `ngmID`', 'ngmGroupID` = :group', 'imageGroupAssoc', 'FROM `images`'] as $failing) {
    $answer = $send(['nodeid' => '5']);
    $t->check("a failed read ($failing) is no answer about the image, got {$answer['status']}", 503 === $answer['status']);
}
$failing = null;
$t->check('a failed read stops before the pool', 0 === $resolves);
$db = FogTestHarness::fakeDb();
$db->pdo = new class () extends FogFakePdo {
    public function prepare($sql, $options = [])
    {
        throw new \PDOException('the database went away');
    }
};
$thrown = false;
try {
    (ContentEndpoint::defaultIo()['replicaRows'] ?? ContentEndpoint::defaultIo()['rows'])('SELECT 1', []);
} catch (\PDOException $error) {
    $thrown = true;
}
$t->check('the read that the operation uses throws when it fails', $thrown);
$t->check('a node of the group of the sender may be asked about', 202 === $send(['nodeid' => '5'])['status']);
$local = ['192.0.2.2'];
$empty();
/** @var int $resolves */
$resolves = 0;

// --- 2. What it answers about ----------------------------------------------
$t->check('relative path is required', 400 === $send(['path' => '/fixture/sub/data.img'])['status']);
$state['imageDataState'] = 2;
$t->check('all refusals above and state 2 stop before resolving', 503 === $send()['status'] && 0 === $resolves);
$state['imageDataState'] = 0;
$t->check('foreign nested image paths are refused', 503 === $send(['path' => 'other/file.img'])['status']);
$t->check('a missing pool stays unconfirmed', (static function () use ($send, &$pool, $root): bool {
    $pool = $root . '/missing';
    $answer = $send();
    $pool = $root . '/pool';
    return 503 === $answer['status'];
})());
$pool = '';
$t->check('legacy placement does not use this signed managed operation', 503 === $send()['status']);
$pool = $root . '/pool';
file_put_contents($root . '/outside/data.img', 'outside');
symlink($root . '/outside', $root . '/pool/fixture/linked');
$t->check(
    'a file behind a linked folder is refused',
    503 === $send(['path' => 'linked/data.img'])['status'] && null === $resolved(7, 2, 'linked/data.img')
);
$t->check(
    'a hash never leaves the folder it is asked for',
    null === ContentEndpoint::fileInfo($root . '/pool/fixture/linked/data.img', $root . '/pool/fixture/')
        && ['size' => 11, 'sha256' => hash('sha256', 'target data')] === ContentEndpoint::fileInfo($file, $root . '/pool/fixture/')
);

// --- 3. Pending, then confirmed --------------------------------------------
$pending = $send();
$t->check('one job is queued, and Pending carries the size of the file that is there now', 202 === $pending['status']
    && ['state' => 'pending', 'size' => 11] === json_decode($pending['body'], true)
    && 202 === $send()['status'] && 1 === count($queued()));

$again = null;
$secondWorkerReads = 0;
$work(static function ($image, $nodeID, $path) use ($resolved, &$again, &$now, $send, $work, &$secondWorkerReads): ?array {
    if (null === $again) {
        $now += 601;
        $again = $send();
        $work(static function ($i, $n, $p) use (&$secondWorkerReads, $resolved): ?array {
            $secondWorkerReads++;
            return $resolved($i, $n, $p);
        });
    }
    return $resolved($image, $nodeID, $path);
});
$t->check('a new request can still poll Pending after a simulated 601 seconds', 202 === ($again['status'] ?? null));
$t->check('a second worker cannot hash the pending file while the first worker holds its slot', 0 === $secondWorkerReads);
$confirmed = $send();
$t->check('the next request confirms the actual assigned pool bytes', 200 === $confirmed['status']
    && ['size' => 11, 'sha256' => hash('sha256', 'target data')] === json_decode($confirmed['body'], true));
$t->check('unchanged confirmation does not enqueue a second read', 200 === $send()['status'] && [] === $queued());
$t->check('the connection is opened again after the hash', 1 === $reconnects);

$state['imageGeneration']++;
$t->check('a new generation keeps the answer of a file that did not change', 200 === $send()['status'] && [] === $queued());
file_put_contents($file, 'new target data');
$t->check('a changed file invalidates the previous answer', 202 === $send()['status']);
$work();
$confirmed = $send();
$t->check('the changed bytes are confirmed after one new background read', 200 === $confirmed['status']
    && hash('sha256', 'new target data') === $shaOf($confirmed));

// Each part of the identity alone. ctime has whole seconds, so a try counts
// only when its second did not change.
$same = static function (callable $change) use ($file, $send, $work, $empty): bool {
    for ($try = 0; $try < 40; $try++) {
        $empty();
        file_put_contents($file, 'identity');
        touch($file, 1700000000);
        $send();
        $work();
        clearstatcache();
        $before = stat($file);
        $confirmed = $send();
        $change($file);
        clearstatcache();
        $after = stat($file);
        if ($before['ctime'] === $after['ctime']) {
            $changed = $send();
            return 200 === $confirmed['status'] && 202 === $changed['status'];
        }
    }
    return false;
};
$t->check('the mtime alone invalidates the answer', $same(static function (string $file): void {
    touch($file, 1700000001);
}));
$t->check('another inode alone invalidates the answer', $same(static function (string $file): void {
    file_put_contents($file . '.new', 'IDENTITY');
    touch($file . '.new', 1700000000);
    rename($file . '.new', $file);
}));
$empty();
$send();
$work();
$was = $send()['status'];
$born = filectime($file);
do {
    usleep(50000);
    chmod($file, 0600);
    clearstatcache();
} while ($born === filectime($file));
$t->check('the ctime alone invalidates the answer', 200 === $was && 202 === $send()['status']);

$empty();
// One file with two names: only the root differs.
unlink($root . '/legacy/fixture/sub/data.img');
link($file, $root . '/legacy/fixture/sub/data.img');
$send();
$work();
$t->check('the file is confirmed in its pool', 200 === $send()['status']);
$pool = $root . '/legacy';
$t->check('the same file below another root is not confirmed', 202 === $send()['status']);
unlink($root . '/legacy/fixture/sub/data.img');
file_put_contents($root . '/legacy/fixture/sub/data.img', 'legacy data');
$t->check('a reassigned pool never returns a cached hash from the previous pool', 202 === $send()['status']);
$work();
$t->check('the next confirmation reflects the reassigned pool', hash('sha256', 'legacy data') === $shaOf($send()));
$pool = $root . '/pool';

// --- 4. A file that can still change in the same second ---------------------
$empty();
file_put_contents($file, 'one content');
$send();
$clock = 0;
$work();
$first = $send();
file_put_contents($file, 'two content');
$t->check('a file younger than a minute is not confirmed, and its job waits', 202 === $first['status'] && 1 === count($queued()));
$clock = 120;
$send();
$work();
$t->check('the bytes that were written last are confirmed', hash('sha256', 'two content') === $shaOf($send()));

$empty();
touch($file, time() + 86400);
$send();
$work();
$t->check('an mtime in the future does not wait: the ctime decides', 200 === $send()['status']);

$empty();
$send();
// The clock of this node was set back: the ctime is an hour ahead.
$clock = -3600;
$work();
$t->check('a ctime in the future waits', 202 === $send()['status'] && 1 === count($queued()));
$clock = -3500;
$work();
$t->check('it waits one minute from when it was first seen, not until the clock is there', 200 === $send()['status']);
$clock = 120;

// --- 5. A hash that takes long ----------------------------------------------
$fresh = static function (string $bytes) use ($empty, $file, $send): void {
    $empty();
    file_put_contents($file, $bytes);
    $send();
};
$fresh('hashed once');
$calls = 0;
$errors = $work(static function ($image, $nodeID, $path) use (&$calls, $resolved): ?array {
    if (2 === ++$calls) {
        throw new \PDOException('the database went away');
    }
    return $resolved($image, $nodeID, $path);
});
$t->check('a failed read after the hash keeps the job and the hash', 2 === $calls && 1 === count($queued()) && 1 === count($stored()));
$t->check('and the worker says so: ' . json_encode($errors), ['the database went away'] === $errors);
$calls = 0;
$work(static function ($image, $nodeID, $path) use (&$calls, $resolved): ?array {
    $calls++;
    return $resolved($image, $nodeID, $path);
});
$t->check('the next look uses the kept hash and does not read the file again', 1 === $calls && [] === $queued() && 200 === $send()['status']);

$fresh('kept, then changed');
$calls = 0;
$work(static function ($image, $nodeID, $path) use (&$calls, $resolved): ?array {
    if (2 === ++$calls) {
        throw new \PDOException('the database went away');
    }
    return $resolved($image, $nodeID, $path);
});
file_put_contents($file, 'other bytes!');
$t->check('a kept hash is not used for a file that changed since', 202 === $send()['status']);

$fresh('moved meanwhile');
$calls = 0;
$work(static function ($image, $nodeID, $path) use (&$calls, $resolved, &$pool, $root): ?array {
    if (2 === ++$calls) {
        $pool = $root . '/legacy';
    }
    return $resolved($image, $nodeID, $path);
});
$pool = $root . '/pool';
$t->check('a placement that changed during the hash stores nothing', 2 === $calls && [] === $stored() && [] === $queued());

$fresh('queued bytes');
file_put_contents($file, 'the file is not the queued one');
$calls = 0;
$work(static function ($image, $nodeID, $path) use (&$calls, $resolved): ?array {
    $calls++;
    return $resolved($image, $nodeID, $path);
});
$t->check('a stale job is dropped, not read', 1 === $calls && [] === $stored() && [] === $queued());

// A writer that never stops while the file is read. It keeps the size.
$busy = $root . '/pool/fixture/busy.img';
file_put_contents($busy, str_repeat('b', 8 * 1048576));
$writer = proc_open(
    [PHP_BINARY, '-r', '$f = fopen($argv[1], "r+b"); echo "x"; for (;;) { rewind($f); fwrite($f, "c"); fflush($f); usleep(20000); }', $busy],
    [1 => ['pipe', 'w']],
    $pipes
);
fread($pipes[1], 1);
$read = ContentEndpoint::fileInfo($busy, $root . '/pool/fixture/', 4);
proc_terminate($writer, 9);
proc_close($writer);
$t->check('a file that changed during the read has no hash', null === $read);
unlink($busy);

// One change while the file is open. The child waits for the open file, so it
// cannot act too early. The read takes two seconds or more.
$during = static function (string $file, string $code) use ($root): ?array {
    $child = proc_open(
        [
            PHP_BINARY, '-r',
            '[, $pid, $file, $root] = $argv; $open = realpath($file);'
            . ' for ($i = 0; $i < 3000; $i++) {'
            . ' foreach (glob("/proc/$pid/fd/*") as $fd) { if (@readlink($fd) === $open) { break 2; } }'
            . ' usleep(10000); } ' . $code,
            (string)getmypid(), $file, $root
        ],
        [],
        $none
    );
    $read = ContentEndpoint::fileInfo($file, $root . '/pool/fixture/', 4);
    proc_close($child);
    clearstatcache(true);
    return $read;
};
$bytes = str_repeat('b', 8 * 1048576);
file_put_contents($busy, $bytes);
$t->check('control: a file that nothing changes has a hash', hash('sha256', $bytes) === ($during($busy, '')['sha256'] ?? ''));
$t->check('a change of only the ctime during the read', null === $during($busy, 'usleep(1100000); chmod($file, 0600);'));
unlink($busy);
// ctime has whole seconds, so a try counts only when its second did not change.
$mtimeOnly = false;
for ($try = 0; $try < 20 && !$mtimeOnly; $try++) {
    file_put_contents($busy, $bytes);
    touch($busy, 1700000000);
    clearstatcache();
    $made = stat($busy)['ctime'];
    $read = $during($busy, 'touch($file, 1600000000);');
    $mtimeOnly = $made === stat($busy)['ctime'];
}
$t->check('a change of only the mtime during the read', $mtimeOnly && null === $read);
unlink($busy);
mkdir($root . '/outside-folder');
file_put_contents($root . '/outside-folder/in.img', $bytes);
symlink($root . '/outside-folder', $root . '/pool/fixture/moved');
$read = $during(
    $root . '/pool/fixture/moved/in.img',
    'unlink("$root/pool/fixture/moved"); rename("$root/outside-folder", "$root/pool/fixture/moved");'
);
$t->check('a file outside the root is not read, wherever it is afterward', null === $read && is_file($root . '/pool/fixture/moved/in.img'));
$read = $during($root . '/pool/fixture/moved/in.img', 'rename("$root/pool/fixture/moved", "$root/outside-folder");');
$t->check('a file whose folder left the root during the read has no hash', null === $read && is_file($root . '/outside-folder/in.img'));

$fresh('another file is opened');
$before = $resolved(7, 2, 'sub/data.img');
$t->check(
    'the file that is read must be the one that was resolved',
    null === ContentEndpoint::fileInfo($file, $root . '/pool/fixture/', 0, ['ino' => $before['ino'] + 1] + $before)
        && null !== ContentEndpoint::fileInfo($file, $root . '/pool/fixture/', 0, $before)
);

// --- 6. Many jobs -----------------------------------------------------------
$empty();
for ($i = 0; $i < 20; $i++) {
    file_put_contents("$root/pool/fixture/f$i.img", "file $i");
    $send(['path' => "f$i.img"]);
}
$t->check('twenty files wait', 20 === count($queued()));
$late = false;
$errors = $work(static function ($image, $nodeID, $path) use ($resolved, $send, &$late): ?array {
    if ('f0.img' === $path) {
        throw new \TypeError('a bad job');
    }
    if (!$late) {
        // One more is asked for while the worker runs.
        $late = true;
        $send();
    }
    return $resolved($image, $nodeID, $path);
});
$t->check(
    'one failing job blocks no other, and the worker runs until none is left: ' . count($stored()),
    20 === count($stored()) && 1 === count($queued()) && ['a bad job'] === $errors
);
for ($i = 0; $i < 20; $i++) {
    unlink("$root/pool/fixture/f$i.img");
}

// The program folder can be a link to another disk: the spool is its real
// path, because request() and process() refuse a link in it.
mkdir($root . '/disk');
symlink($root . '/disk', $root . '/program');
$child = 'define("FOG_BASE_DIR", ' . var_export($root . '/program', true) . '); require '
    . var_export(dirname(__DIR__) . '/packages/web/src/Service/ReplicaFileHash.php', true)
    . '; echo \FOG\Service\ReplicaFileHash::directory();';
$got = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($child) . ' 2>&1');
$t->check("a linked program folder gives the real path of the spool (got: $got)",
    realpath($root) . '/disk/replica-hash' === $got);
unlink($root . '/program');
rmdir($root . '/disk');

// --- 7. The spool stays small -----------------------------------------------
$fresh('asked for');
$work();
$t->check('a confirmed file', 200 === $send()['status'] && 1 === count($stored()));
$age = static function (string $pattern, int $days) use ($spool): void {
    foreach (glob($spool . $pattern) ?: [] as $entry) {
        touch($entry, time() - $days * 86400);
    }
};
$tidy = static function () use ($spool, $work): void {
    @unlink($spool . '/results/tidied');
    $work();
};
$age('/results/*.json', 31);
$tidy();
$t->check('a result that was asked for in the last 30 days stays', 1 === count($stored()));
$age('/queue/*.asked', 31);
$age('/results/*.json', 31);
$tidy();
$t->check('a result that nobody asked for in 30 days is removed', [] === $stored() && [] === (glob($spool . '/queue/*') ?: []));
$send();
$work();
$gone = [[7, 2]];
$tidy();
$t->check('the result of an image or a node that is gone is removed', [] === $stored());
$gone = [];
$fail = static function (): ?array {
    throw new \RuntimeException('no pool');
};
$send();
$work($fail);
$t->check('a job that fails waits', 1 === count($queued()));
$age('/queue/*', 31);
@unlink($spool . '/results/tidied');
$work($fail);
$t->check('a job that nobody asked for in 30 days is removed', [] === $queued());

$empty();
$limit = defined(ReplicaFileHash::class . '::MAX_WAITING') ? ReplicaFileHash::MAX_WAITING : 1000;
for ($i = 0; $i < $limit; $i++) {
    touch(sprintf('%s/queue/7-%064x.json', $spool, $i));
}
$answer = $send();
$t->check(
    'an image with a full queue gets no new job, and its answer is still Pending',
    202 === $answer['status'] && $limit === count($queued())
);
for ($i = 0; $i < $limit; $i++) {
    rename(sprintf('%s/queue/7-%064x.json', $spool, $i), sprintf('%s/queue/77-%064x.json', $spool, $i));
}
$send();
$t->check('the limit is for one image', $limit + 1 === count($queued()));
$empty();

// --- 8. An image that is one file -------------------------------------------
file_put_contents($root . '/pool/single.img', 'one file');
$t->check('"." names no file of an image that is a folder', 503 === $send(['path' => '.'])['status']);
$state['imagePath'] = 'single.img';
$pending = $send(['path' => '.']);
$work();
$t->check(
    '"." is the image itself when its path is one file',
    ['state' => 'pending', 'size' => 8] === json_decode($pending['body'], true)
        && hash('sha256', 'one file') === $shaOf($send(['path' => '.']))
);
foreach (['single.img', '', './', '..', './single.img'] as $path) {
    $t->check("an image that is one file has no other name: '$path'", !in_array($send(['path' => $path])['status'], [200, 202], true));
}
symlink($root . '/outside/data.img', $root . '/pool/link.img');
$state['imagePath'] = 'link.img';
$t->check('an image that is a symlink is refused', 503 === $send(['path' => '.'])['status']);
$t->finish();
