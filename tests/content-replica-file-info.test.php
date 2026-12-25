<?php
/**
 * Signed, asynchronously confirmed managed replica files.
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
foreach (['pool/fixture/sub', 'legacy/fixture/sub', 'spool/queue', 'spool/results'] as $dir) {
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
$nodes = [1 => $node(1, 21), 2 => $node(2, 22), 3 => $node(3, 21), 4 => $node(4, 24)];
$keys = [1 => $public, 3 => $public, 4 => $public];
$resolves = 0;
$io = [
    'rows' => static function (string $sql, array $params) use (&$state, $nodes, $keys): array {
        FogFakeDb::assertBindable($sql, $params);
        if (false !== strpos($sql, 'nodeIdentities')) {
            return isset($keys[$params[':id']]) ? [['niPublicKey' => $keys[$params[':id']]]] : [];
        }
        if (isset($params[':group'])) {
            return [21 === $params[':group'] ? $nodes[1] : $nodes[4]];
        }
        if (false !== strpos($sql, 'nfsGroupMembers')) {
            return isset($nodes[$params[':id']]) ? [$nodes[$params[':id']]] : [];
        }
        if (false !== strpos($sql, 'imageGroupAssoc')) {
            return [['igaStorageGroupID' => 21], ['igaStorageGroupID' => 22]];
        }
        if (false !== strpos($sql, 'FROM `images`') && 7 === $params[':id']) {
            return [$state];
        }
        return [];
    },
    'isLocal' => static function (string $address): bool { return '192.0.2.2' === $address; },
    'now' => static function () use (&$now): int { return $now; },
    'replicaHashDir' => static function () use ($root): string { return $root . '/spool'; },
    'replicaForeign' => static function (int $image, string $folder, string $path): bool {
        return 0 === strpos($path, 'other/');
    },
    'replicaPool' => static function () use (&$resolves, &$pool): ?string {
        $resolves++;
        return empty($pool) ? null : $pool;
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
$pending = $send();
$t->check('one job is queued and Pending carries no file metadata', 202 === $pending['status']
    && ['state' => 'pending'] === json_decode($pending['body'], true)
    && 202 === $send()['status'] && 1 === count(glob($root . '/spool/queue/*.json') ?: []));

$again = null;
$secondWorkerReads = 0;
ReplicaFileHash::process(0, $root . '/spool', static function ($image, $nodeID, $path) use ($resolved, &$again, &$now, $send, $root, &$secondWorkerReads): ?array {
    if (null === $again) {
        $now += 601;
        $again = $send();
        ReplicaFileHash::process(0, $root . '/spool', static function ($i, $n, $p) use (&$secondWorkerReads, $resolved): ?array {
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
$t->check('unchanged confirmation does not enqueue a second read', 200 === $send()['status']
    && [] === (glob($root . '/spool/queue/*.json') ?: []));

$state['imageGeneration']++;
$t->check('a new generation invalidates the previous answer', 202 === $send()['status']);
ReplicaFileHash::process(0, $root . '/spool', $resolved);
$t->check('the new generation confirms', 200 === $send()['status']);
file_put_contents($file, 'new target data');
$t->check('a changed file invalidates the previous answer', 202 === $send()['status']);
ReplicaFileHash::process(0, $root . '/spool', $resolved);
$confirmed = $send();
$t->check('the changed bytes are confirmed after one new background read', 200 === $confirmed['status']
    && hash('sha256', 'new target data') === json_decode($confirmed['body'], true)['sha256']);
$pool = $root . '/legacy';
$t->check('a reassigned pool never returns a cached hash from the previous pool', 202 === $send()['status']);
ReplicaFileHash::process(0, $root . '/spool', $resolved);
$t->check('the next confirmation reflects the reassigned pool',
    hash('sha256', 'legacy data') === json_decode($send()['body'], true)['sha256']);
$t->finish();
