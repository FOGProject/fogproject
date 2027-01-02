<?php
/**
 * service/content.php answers a storage node's pull with the status ADR 0046
 * step 2 gives it, in order.
 *
 * A node request carries no Bearer token, and X-FOG-Node-Id, X-FOG-Node-Time
 * and X-FOG-Node-Mac: an HMAC keyed with FOG_STORAGENODE_MYSQLPASS. The
 * answers, first match wins:
 *
 *  - 503 no FOG_STORAGENODE_MYSQLPASS;
 *  - 401 a header missing, a time more than 300 s off, a wrong MAC;
 *  - 403 the node record missing or disabled, its ip not an IP literal, or
 *    not the source address; nodeid not the master of its group;
 *  - 503 the nodeid record not this machine, no send path, the wrong root;
 *  - 404 an unknown op;
 *  - 403 an imageid that is not a number;
 *  - 404 no such image;
 *  - 403 the node does not pull the image;
 *  - then the step 1 rules: the manifest, or a file the manifest names.
 *
 * Each boundary is checked with a request that fails the check and the one
 * after it, so the earlier status must win. The MAC is built here with
 * hash_hmac(), not with the class's own helper. An IPv6 source in two text
 * forms matches; a node registered by host name is refused; a Bearer request
 * keeps the step 1 behavior even with node headers on it. The replication
 * address of a node (ADR 0076) is a source too, only with the node's own key.
 *
 * Needs no database.
 *
 * Usage: php tests/content-endpoint-node-auth.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-endpoint-node-auth');

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;

$t = new FogChecks();

$store = sys_get_temp_dir() . '/content-node-auth-' . getmypid();
mkdir($store . '/imgA/sub', 0777, true);
file_put_contents($store . '/imgA/d1.img', 'AAAA');
file_put_contents($store . '/imgA/sub/p.img', 'BB');
register_shutdown_function(function () use ($store) {
    // The symlinked index folder case: the link, then the folder it names.
    @unlink($store . '/.chunks/index/imgA-real/sub/p.img.idx');
    if (is_link($store . '/.chunks/index/imgA')) {
        @unlink($store . '/.chunks/index/imgA');
    }
    $rm = function ($dir) use (&$rm) {
        if (is_link($dir) || !is_dir($dir)) {
            @unlink($dir);
            return;
        }
        foreach ((array)scandir($dir) as $n) {
            if ('.' !== $n && '..' !== $n) {
                $rm($dir . '/' . $n);
            }
        }
        @rmdir($dir);
    };
    $rm($store . '/.chunks/index/imgA-real');
    @unlink($store . '/.chunks/index/imgA/sub/p.img.idx');
    @rmdir($store . '/.chunks/index/imgA/sub');
    @rmdir($store . '/.chunks/index/imgA');
    @rmdir($store . '/.chunks/index');
    @rmdir($store . '/.chunks');
    @unlink($store . '/imgA/sub/p.img');
    @unlink($store . '/imgA/d1.img');
    @rmdir($store . '/imgA/sub');
    @rmdir($store . '/imgA');
    @rmdir($store);
});

$secret = 'lab-only-node-secret';
$now = 1800000000;
$token = bin2hex(random_bytes(32));

// Group 1: a disabled master 4, master 5 (this machine), node 7 (10.0.0.7),
// node 8 (disabled), node 9 (registered by host name), node 12 (fd00::c).
// Group 2: master 6, node 11.
$nodes = [
    4 => ['ngmID' => 4, 'ngmIsEnabled' => '0', 'ngmIsMasterNode' => '1', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.4', 'ngmRootPath' => $store, 'ngmWebroot' => 'fog', 'ngmServeHttps' => 1, 'ngmTlsPin' => 'x'],
    5 =>['ngmID' => 5, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.5', 'ngmRootPath' => $store . '/', 'ngmWebroot' => 'fog', 'ngmServeHttps' => 1, 'ngmTlsPin' => 'x'],
    6 => ['ngmID' => 6, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmGroupID' => 2, 'ngmHostname' => '10.0.0.6', 'ngmRootPath' => $store, 'ngmWebroot' => 'fog', 'ngmServeHttps' => 1, 'ngmTlsPin' => 'x'],
    7 => ['ngmID' => 7, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.7', 'ngmRootPath' => $store],
    8 => ['ngmID' => 8, 'ngmIsEnabled' => '0', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.8', 'ngmRootPath' => $store],
    9 => ['ngmID' => 9, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 1, 'ngmHostname' => 'node9.lab', 'ngmRootPath' => $store],
    11 => ['ngmID' => 11, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 2, 'ngmHostname' => '10.0.0.11', 'ngmRootPath' => $store],
    12 => ['ngmID' => 12, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 1, 'ngmHostname' => 'fd00::c', 'ngmRootPath' => $store],
];
/** @var array<int, string> $keys node ID => the public key it enrolled */
$keys = [];
$images = [
    10 => ['imagePath' => 'imgA', 'imageGeneration' => 4],
    20 => ['imagePath' => 'imgB', 'imageGeneration' => 1],
];
$manifest = [
    ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'd1.img', 'imfSize' => 4, 'imfSha256' => str_repeat('a', 64)],
    ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'sub/p.img', 'imfSize' => 2, 'imfSha256' => str_repeat('b', 64)],
];
// Which node pulls which image: StorageNode::pullEligible() is tested in
// tests/pulls-image-over-https.test.php.
$pulls = ['7|10' => true, '12|10' => true, '9|10' => true, '8|10' => true, '11|10' => true];
$tasks = [
    ['taskID' => 1, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $token)],
    ['taskID' => 2, 'taskImageID' => 20, 'taskNFSMemberID' => 5, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', 'another token')],
];

$io = [
    'readPool' => static function () use ($store): string {
        return $store;
    },
    'rows' => function (string $sql, array $binds) use (&$nodes, &$keys, &$images, $manifest, $tasks): array {
        FogFakeDb::assertBindable($sql, $binds);
        if (false !== strpos($sql, 'FROM `tasks`')) {
            return array_values(array_filter($tasks, function ($r) use ($binds) {
                return $r['taskReadTokenHash'] === $binds[':hash'];
            }));
        }
        if (false !== strpos($sql, 'FROM `nodeIdentities`')) {
            return isset($keys[$binds[':id']]) ? [['niPublicKey' => $keys[$binds[':id']]]] : [];
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`') && isset($binds[':group'])) {
            $out = [];
            foreach ($nodes as $r) {
                if ($r['ngmGroupID'] === $binds[':group'] && '1' === $r['ngmIsMasterNode'] && '1' === $r['ngmIsEnabled']) {
                    $out[] = $r;
                }
            }
            return array_slice($out, 0, 1);
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
            $r = $nodes[$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        // A Bearer token no task holds is looked up as a transfer token
        // (ADR 0055). This fixture has none.
        if (false !== strpos($sql, 'FROM `contentTransfers`')) {
            return [];
        }
        if (false !== strpos($sql, 'FROM `images`')) {
            $r = $images[$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        $out = [];
        foreach ($manifest as $r) {
            if ($r['imfImageID'] !== $binds[':image'] || $r['imfGeneration'] !== $binds[':gen']) {
                continue;
            }
            if (isset($binds[':path']) && 0 !== strcasecmp($r['imfPath'], $binds[':path'])) {
                continue;
            }
            $out[] = $r;
        }
        return $out;
    },
    'isLocal' => function (string $host): bool {
        return '10.0.0.5' === $host;
    },
    'liveStates' => function (): array {
        return [0, 1, 2, 3];
    },
    'secret' => function () use (&$secret): string {
        return $secret;
    },
    'now' => function () use ($now): int {
        return $now;
    },
    'pulls' => function (int $nodeID, int $imageID) use (&$pulls): bool {
        return !empty($pulls[$nodeID . '|' . $imageID]);
    },
    'shares' => function (int $nodeID, int $masterID, int $imageID) use (&$shares): bool {
        return in_array([$nodeID, $masterID, $imageID], $shares ?? [], true);
    },
];

/** @var array[] $shares node, master and image of one store */
$shares = [];
$lines = [];
ContentSender::setHeaderSink(function ($line) use (&$lines) {
    $lines[] = $line;
});
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store;

/**
 * A signed node request. $q is the query; $over changes the headers after
 * signing; $io2 changes the seams.
 */
$ask = function (array $q, array $over = [], array $io2 = [], $token = null) use ($io, &$lines, $now) {
    $lines = [];
    $id = (string)($over['signId'] ?? '7');
    $time = (string)($over['signTime'] ?? $now);
    $key = $over['signKey'] ?? 'lab-only-node-secret';
    $peer = [
        'id' => $id,
        'time' => $time,
        'mac' => hash_hmac(
            'sha256',
            "content\n" . ($q['op'] ?? '') . "\n" . ($q['imageid'] ?? '') . "\n"
            . ($q['nodeid'] ?? '') . "\n" . ($q['path'] ?? '') . "\n" . $id . "\n" . $time,
            $key
        ),
        'addr' => '10.0.0.7',
    ];
    foreach (['id', 'time', 'mac', 'sig', 'addr'] as $k) {
        if (array_key_exists($k, $over)) {
            $peer[$k] = $over[$k];
        }
    }
    return ContentEndpoint::handle($token, $q, $io2 + $io, $peer);
};
$q = ['op' => 'manifest', 'imageid' => '10', 'nodeid' => '5'];
$qf = ['op' => 'file', 'imageid' => '10', 'nodeid' => '5', 'path' => 'sub/p.img'];

// The success paths first, so each refusal below is one change away from 200.
$r = $ask($q);
$json = json_decode($r['body'], true);
$t->check(
    '200: the manifest of the current generation',
    200 === $r['status'] && 4 === ($json['generation'] ?? null)
    && ['d1.img', 'sub/p.img'] === array_column($json['files'] ?? [], 'path')
);
$r = $ask($qf);
$t->check(
    '200: a file the manifest names is handed to the web server',
    200 === $r['status'] && '' === $r['body']
    && in_array('X-Accel-Redirect: /fog-internal-images/imgA/sub/p.img', $lines, true)
);

// 503: no secret.
$secret = '';
$r = $ask($q);
$t->check('503: FOG_STORAGENODE_MYSQLPASS is empty', 503 === $r['status']);
$r = $ask($q, ['mac' => null, 'time' => null]);
$t->check('503 before 401: no secret and a header missing', 503 === $r['status']);
$secret = 'lab-only-node-secret';

// 401.
foreach (['id', 'time', 'mac'] as $h) {
    $r = $ask($q, [$h => null]);
    $t->check("401: the $h header is missing", 401 === $r['status']);
}
$r = $ask($q, ['mac' => '']);
$t->check('401: an empty MAC', 401 === $r['status']);
$r = $ask($q, ['signTime' => $now - 301]);
$t->check('401: a time 301 s in the past', 401 === $r['status']);
$r = $ask($q, ['signTime' => $now + 301]);
$t->check('401: a time 301 s in the future', 401 === $r['status']);
$r = $ask($q, ['signTime' => $now - 300]);
$t->check('200: a time 300 s off is still in the window', 200 === $r['status']);
$r = $ask($q, ['signTime' => 'abc']);
$t->check('401: a time that is not a number', 401 === $r['status']);
$r = $ask($q, ['signKey' => 'another-secret']);
$t->check('401: a MAC with another key', 401 === $r['status']);
$r = $ask($q, ['mac' => hash_hmac('sha256', 'other text', 'lab-only-node-secret')]);
$t->check('401: a MAC of other text', 401 === $r['status']);
// The MAC covers each field: a request changed after signing is refused.
foreach (['op' => 'file', 'imageid' => '20', 'nodeid' => '6', 'path' => 'd1.img'] as $field => $value) {
    $peer = [
        'id' => '7',
        'time' => (string)$now,
        'mac' => hash_hmac('sha256', "content\nmanifest\n10\n5\n\n7\n" . $now, 'lab-only-node-secret'),
        'addr' => '10.0.0.7',
    ];
    $r = ContentEndpoint::handle(null, [$field => $value] + $q, $io, $peer);
    $t->check("401: the $field is not the one signed", 401 === $r['status']);
}
$r = $ask($q, ['id' => '11']);
$t->check('401: another node id than the one signed', 401 === $r['status']);
$r = $ask($q, ['signKey' => 'another-secret', 'addr' => '10.9.9.9']);
$t->check('401 before 403: a wrong MAC from the wrong address', 401 === $r['status']);
$r = $ask($q, ['signTime' => $now - 301, 'signId' => '99']);
$t->check('401 before 403: an old time for a record that is gone', 401 === $r['status']);

// 403: who is calling.
$r = $ask($q, ['signId' => '99']);
$t->check('403: the node record does not exist', 403 === $r['status']);
$r = $ask($q, ['signId' => 'abc']);
$t->check('403: a node id that is not a number', 403 === $r['status']);
$r = $ask($q, ['signId' => '8', 'addr' => '10.0.0.8']);
$t->check('403: the node record is disabled', 403 === $r['status']);
// The fault log, in the harness's own log folder. logFault() never creates
// its directory (the installer does), so the test does.
$faultLog = FOG_LOG_DIR . '/faults/faults-service.log';
@mkdir(dirname($faultLog), 0700, true);
$faultLines = function () use ($faultLog): array {
    clearstatcache();
    return is_file($faultLog)
        ? file($faultLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        : [];
};
$before = count($faultLines());
$r = $ask($q, ['signId' => '9', 'addr' => '10.0.0.9']);
$after = $faultLines();
$t->check(
    '403: a node registered by host name, with a fault line that says so',
    403 === $r['status'] && $before + 1 === count($after)
    && false !== strpos((string)end($after), 'FOG content: node 9 is registered by host name, not by IP address, so it cannot pull')
);
$before = count($faultLines());
$r = $ask($q, ['addr' => '10.0.0.70']);
$t->check('403: a source that is not the registered address writes no host-name line', 403 === $r['status'] && $before === count($faultLines()));
$r = $ask($q, ['addr' => '10.0.0.70']);
$t->check('403: the source is not the registered address', 403 === $r['status']);
$r = $ask($q, ['addr' => '::ffff:10.0.0.7']);
$t->check('403: an IPv4-mapped source is another text, and another address', 403 === $r['status']);
$r = $ask($q, ['addr' => '']);
$t->check('403: no source address', 403 === $r['status']);

// The replication address of a node (ADR 0076).
$pair = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$public = openssl_pkey_get_details($pair)['key'];
$signed = static function (array $q, string $id, string $addr) use ($pair, $now): array {
    $text = "content\n{$q['op']}\n{$q['imageid']}\n{$q['nodeid']}\n" . ($q['path'] ?? '') . "\n$id\n$now";
    openssl_sign($text, $sig, $pair, OPENSSL_ALGO_SHA256);
    return ['signId' => $id, 'mac' => '', 'sig' => base64_encode($sig), 'addr' => $addr];
};
$nodes[7]['ngmReplicationIP'] = '198.51.100.7';
$nodes[12]['ngmReplicationIP'] = 'fd01::c';
$r = $ask($q, ['addr' => '198.51.100.7']);
$t->check('403: the replication address with the shared secret', 403 === $r['status']);
$keys = [7 => $public, 11 => $public, 12 => $public];
foreach (['10.0.0.7' => 200, '198.51.100.7' => 200, '198.51.100.8' => 403, '::ffff:198.51.100.7' => 403, '' => 403] as $addr => $status) {
    $r = $ask($q, $signed($q, '7', (string)$addr));
    $t->check("$status: a signed pull of node 7 from '$addr'", $status === $r['status']);
}
$r = $ask($q, $signed($q, '12', '198.51.100.7'));
$t->check('403: a signed pull from the replication address of another node', 403 === $r['status']);
$r = $ask($q, $signed($q, '12', 'fd01:0:0::000c'));
$t->check('200: a replication address in another IPv6 spelling', 200 === $r['status']);
$r = $ask($q, ['sig' => base64_encode('x')] + $signed($q, '7', '198.51.100.7'));
$t->check('401: a wrong signature from the replication address', 401 === $r['status']);
$r = $ask($q, $signed($q, '11', '198.51.100.7'));
$t->check('403: a node with no replication address', 403 === $r['status']);
$nodes[7]['ngmIsEnabled'] = '0';
$r = $ask($q, $signed($q, '7', '198.51.100.7'));
$t->check('403: a disabled node from its replication address', 403 === $r['status']);
$nodes[7]['ngmIsEnabled'] = '1';
foreach (['', 'node7.lab'] as $bad) {
    $nodes[7]['ngmReplicationIP'] = $bad;
    $r = $ask($q, $signed($q, '7', '198.51.100.7'));
    $t->check("403: the stored replication address is '$bad'", 403 === $r['status']);
}
unset($nodes[7]['ngmReplicationIP'], $nodes[12]['ngmReplicationIP']);
$keys = [];
foreach (['fd00::c', 'fd00:0:0:0:0:0:0:c', 'FD00::C'] as $form) {
    $r = $ask($q, ['signId' => '12', 'addr' => $form]);
    $t->check("200: the IPv6 source $form matches fd00::c", 200 === $r['status']);
}
$nodes[12]['ngmHostname'] = 'fd00:0000:0000::000c';
$r = $ask($q, ['signId' => '12', 'addr' => 'fd00::c']);
$t->check('200: a registered IPv6 address in its long form matches', 200 === $r['status']);
$nodes[12]['ngmHostname'] = 'fd00::c';
$r = $ask($q, ['signId' => '12', 'addr' => 'fd00::d']);
$t->check('403: another IPv6 source', 403 === $r['status']);
// nodeid.
$r = $ask(['nodeid' => '6'] + $q);
$t->check('403: nodeid is another group master', 403 === $r['status']);
$r = $ask(['nodeid' => '7'] + $q);
$t->check('403: nodeid is a node, not the master', 403 === $r['status']);
$r = $ask(['nodeid' => ''] + $q);
$t->check('403: no nodeid', 403 === $r['status']);
$r = $ask(['nodeid' => '5x'] + $q);
$t->check('403: a nodeid that is not a number', 403 === $r['status']);
$r = $ask(['nodeid' => '6', 'op' => 'list'] + $q);
$t->check('403 before 404: another master and an unknown op', 403 === $r['status']);
$r = $ask($q, ['addr' => '10.0.0.70'], ['isLocal' => function () {
    return false;
}]);
$t->check('403 before 503: the wrong source on a master that is not local', 403 === $r['status']);
$r = $ask($q, ['signId' => '11', 'addr' => '10.0.0.11']);
$t->check('403: node 11 names master 5, but its master is 6', 403 === $r['status']);

// 503: this machine.
$r = $ask($q, [], ['isLocal' => function () {
    return false;
}]);
$t->check('503: the nodeid record is not this machine', 503 === $r['status']);
$r = $ask(['nodeid' => '6'] + $q, ['signId' => '11', 'addr' => '10.0.0.11']);
$t->check('503: the master of node 11 is not this machine', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = '';
$r = $ask($q);
$t->check('503: no send path', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store . '/imgA';
$faultsBefore = count($faultLines());
$r = $ask($q);
$t->check('503: the send root is not the master image path', 503 === $r['status']);
$ask($q);
$line = implode("\n", array_slice($faultLines(), $faultsBefore));
$t->check(
    'the fault log names both folders and the fix, once: ' . $line,
    1 === substr_count($line, 'STORAGE_image_share_path in /opt/fog/.fogsettings')
    && 1 === substr_count($line, 'Then run the FOG installer again on this storage node')
    && false !== strpos($line, "the folder $store of") && false !== strpos($line, "the folder $store/imgA.")
);
$t->check('the answer does not name a folder', false === strpos($r['body'], $store));
$r = $ask(['op' => 'list'] + $q);
$t->check('404: an unknown op is rejected before resolving a pool', 404 === $r['status']);
$_SERVER['FOG_SEND_ROOT'] = $store;

// 404 then 403 then 404 then 403.
$r = $ask(['op' => 'list'] + $q);
$t->check('404: an unknown op', 404 === $r['status']);
$r = $ask(['op' => 'list', 'imageid' => 'abc'] + $q);
$t->check('404 before 403: an unknown op and a bad image id', 404 === $r['status']);
foreach (['abc', '', '12345678901', '-1', '10 '] as $bad) {
    $r = $ask(['imageid' => $bad] + $q);
    $t->check("403: the image id '$bad'", 403 === $r['status']);
}
$r = $ask(['imageid' => '30'] + $q);
$t->check('404: no such image', 404 === $r['status']);
$pulls['7|30'] = false;
$r = $ask(['imageid' => '30'] + $q);
$t->check('404 before 403: no such image, which the node does not pull', 404 === $r['status']);
$r = $ask(['imageid' => '20'] + $q);
$t->check('403: an image the node does not pull', 403 === $r['status']);
$r = $ask(['imageid' => '20', 'path' => 'nope'] + $qf);
$t->check('403 before 404: an image not pulled and a path not named', 403 === $r['status'] && [] === $lines);
$pulls['7|10'] = false;
$r = $ask($q);
$t->check('403: the node stops pulling the image', 403 === $r['status']);
$pulls['7|10'] = true;

// Then the step 1 path rules.
foreach (['nope.img', '../secret', 'sub/../d1.img', '/etc/passwd', 'D1.IMG', ''] as $path) {
    $r = $ask(['path' => $path] + $qf);
    $t->check("404: the path '$path'", 404 === $r['status'] && [] === $lines);
}
$images[10]['imageGeneration'] = 5;
$r = $ask($q);
$t->check('404: no manifest at the current generation', 404 === $r['status']);
$images[10]['imageGeneration'] = 4;

// op=index (ADR 0046, chunk replication): the node path only, with the checks
// of op=file, and the header must carry the manifest's sha256 and size.
$idxDir = $store . '/.chunks/index/imgA';
$writeIdx = function (string $file, int $size, string $sha) use ($idxDir): void {
    $path = $idxDir . '/' . $file . '.idx';
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0777, true);
    }
    file_put_contents(
        $path,
        json_encode(['format' => 1, 'file' => $file, 'size' => $size, 'mtime' => 1, 'sha256' => $sha]) . "\n"
        . "0 {$size} " . str_repeat('0', 64) . "\n"
    );
};
$qi = ['op' => 'index', 'imageid' => '10', 'nodeid' => '5', 'path' => 'sub/p.img'];
$expectLine = 'X-Accel-Redirect: /fog-internal-images/.chunks/index/imgA/sub/p.img.idx';

$r = $ask($qi);
$t->check('404: op=index with no index file', 404 === $r['status'] && [] === $lines);
$writeIdx('sub/p.img', 2, str_repeat('b', 64));
$r = $ask($qi);
$t->check(
    '200: op=index hands the .idx under the node root to the web server',
    200 === $r['status'] && '' === $r['body'] && in_array($expectLine, $lines, true)
);
$r = $ask($qi, [], [], $token);
$t->check('404: a Bearer request for op=index is an unknown operation', 404 === $r['status'] && [] === $lines);
foreach (['manifest', 'file', 'index'] as $op) {
    $r = $ask(['op' => $op, 'path' => 'manifest' === $op ? '' : 'sub/p.img'] + $qi, [], [
        'readPool' => static function (int $imageID, int $nodeID) use ($t): string {
            $t->check('node pull checks the image on its serving master', 10 === $imageID && 5 === $nodeID);
            throw new \RuntimeException('assigned pool unavailable');
        },
    ]);
    $t->check("503: explicit assignment forbids node $op from the default root", 503 === $r['status'] && [] === $lines);
}
$r = $ask($qi, ['signKey' => 'another-secret']);
$t->check('401: op=index with a bad MAC', 401 === $r['status'] && [] === $lines);
$peer = [
    'id' => '7',
    'time' => (string)$now,
    'mac' => hash_hmac('sha256', "content\nfile\n10\n5\nsub/p.img\n7\n" . $now, 'lab-only-node-secret'),
    'addr' => '10.0.0.7',
];
$r = ContentEndpoint::handle(null, $qi, $io, $peer);
$t->check('401: the MAC of op=file replayed as op=index', 401 === $r['status']);
$pulls['7|10'] = false;
$r = $ask($qi);
$t->check('403: op=index for a node that does not pull the image', 403 === $r['status'] && [] === $lines);
$pulls['7|10'] = true;
// An index exists for the path, so only the manifest check can refuse it.
$writeIdx('nope.img', 2, str_repeat('b', 64));
$r = $ask(['path' => 'nope.img'] + $qi);
$t->check('404: op=index for a path the manifest does not name', 404 === $r['status'] && [] === $lines);
@unlink($idxDir . '/nope.img.idx');
foreach (['../secret', '/etc/passwd', 'D1.IMG'] as $path) {
    $r = $ask(['path' => $path] + $qi);
    $t->check("404: op=index for the path '$path'", 404 === $r['status'] && [] === $lines);
}
$writeIdx('sub/p.img', 2, str_repeat('c', 64));
$r = $ask($qi);
$t->check('404: a stale index (header sha256 is not the manifest\'s)', 404 === $r['status'] && [] === $lines);
$writeIdx('sub/p.img', 3, str_repeat('b', 64));
$r = $ask($qi);
$t->check('404: an index whose header size is not the manifest\'s', 404 === $r['status'] && [] === $lines);
$writeIdx('sub/p.img', 2, str_repeat('b', 64));
$r = $ask($qi);
$t->check('200: op=index again once the header matches', 200 === $r['status'] && in_array($expectLine, $lines, true));
rename($idxDir, $idxDir . '-real');
symlink($idxDir . '-real', $idxDir);
$r = $ask($qi);
$t->check('404: .chunks/index/<image> is a symlink', 404 === $r['status'] && [] === $lines);
unlink($idxDir);
rename($idxDir . '-real', $idxDir);
$r = $ask(['path' => 'd1.img'] + $qi);
$t->check('404: op=index for a manifest file that has no index', 404 === $r['status'] && [] === $lines);

// op=probe (#4248, ADR 0076): whether the folder of the image has the probe
// file that the node made. Only the key of the node asks it.
$probe = \FOG\Util\StoreId::probeName();
$probeFile = "$store/imgA/$probe";
$qp = ['op' => 'probe', 'imageid' => '10', 'nodeid' => '5', 'path' => $probe];
$keys = [7 => $public, 11 => $public];
$asks = static function (array $over = [], array $io2 = [], string $id = '7', string $addr = '10.0.0.7') use ($ask, $signed, $qp): array {
    return $ask($over + $qp, $signed($over + $qp, $id, $addr), $io2);
};
$said = static function (bool $isSeen): array {
    return ['status' => 200, 'type' => 'application/json', 'body' => $isSeen ? '{"seen":true}' : '{"seen":false}'];
};
$t->check('200: op=probe with no file: not seen', $said(false) === $asks());
touch($probeFile);
$t->check('200: op=probe with the file: seen', $said(true) === $asks() && [] === $lines);
unlink($probeFile);
$t->check('200: op=probe after it is gone: not seen', $said(false) === $asks());
mkdir($probeFile);
$t->check('200: op=probe for a folder with that name: not seen', $said(false) === $asks());
rmdir($probeFile);
symlink("$store/imgA/d1.img", $probeFile);
$t->check('200: op=probe for a link with that name: not seen', $said(false) === $asks());
unlink($probeFile);
touch($probeFile);
touch("$store/$probe");
foreach (['', '/', 'imgA/../imgA', '..'] as $path) {
    $images[10]['imagePath'] = $path;
    $t->check("503: op=probe for the image path '$path', which is no image folder", 503 === $asks()['status']);
}
// "Not seen" lets the node delete files, so a master that cannot look says 503.
$images[10]['imagePath'] = 'gone';
$t->check('503: op=probe for a folder that is not there, such as after a lost mount', 503 === $asks()['status']);
$images[10]['imagePath'] = 'imgA/d1.img';
$t->check('503: op=probe for an image path that is a file', 503 === $asks()['status']);
$images[10]['imagePath'] = 'imgA';
if (0 !== posix_geteuid()) {
    $mode = fileperms("$store/imgA") & 07777;
    foreach ([0000, 0400, 0100] as $closed) {
        chmod("$store/imgA", $closed);
        $t->check(sprintf('503: op=probe for a folder of mode %04o', $closed), 503 === $asks()['status']);
    }
    chmod("$store/imgA", $mode);
}
$images[10]['imagePath'] = '/imgA/';
$t->check('200: op=probe for an image path with slashes', $said(true) === $asks());
$images[10]['imagePath'] = 'imgA';
// The node asks so about a link on the way to the image folder.
unlink($probeFile);
$t->check('200: op=probe with the file above the image folder, in the pool: seen', $said(true) === $asks());
rename("$store/$probe", dirname($store) . "/$probe");
$t->check('200: op=probe with the file above the pool: not seen', $said(false) === $asks());
rename(dirname($store) . "/$probe", "$store/$probe");
touch($probeFile);
unlink("$store/$probe");
foreach (['d1.img', "sub/$probe", "../imgA/$probe", "/$probe", $probe . '0', '.fogstore-x', ''] as $path) {
    $t->check("400: op=probe for the path '$path'", 400 === $asks(['path' => $path])['status']);
}
$t->check('401: op=probe with a wrong signature', 401 === $ask($qp, ['sig' => base64_encode('x')] + $signed($qp, '7', '10.0.0.7'))['status']);
$t->check('401: op=probe with the signature of another path', 401 === $ask($qp, $signed(['path' => 'd1.img'] + $qp, '7', '10.0.0.7'))['status']);
$t->check('401: op=probe with the shared secret, from a node with a key', 401 === $ask($qp)['status']);
$t->check('403: op=probe from another address', 403 === $asks([], [], '7', '10.0.0.70')['status']);
$t->check('403: op=probe from a node of another group', 403 === $asks([], [], '11', '10.0.0.11')['status']);
$pulls['7|10'] = false;
$t->check('403: op=probe for an image that the node does not pull', 403 === $asks()['status']);
$shares = [[7, 5, 10]];
$t->check('200: op=probe for an image that the node does not pull, but has on the store of the master', $said(true) === $asks());
foreach (['manifest' => '', 'file' => 'd1.img', 'index' => 'd1.img'] as $op => $path) {
    $t->check("403: op=$op for that image: the node still does not pull it", 403 === $asks(['op' => $op, 'path' => $path])['status']);
}
$t->check('401: op=probe for that image with the shared secret', 401 === $ask($qp)['status']);
$t->check('403: op=probe for that image from another address', 403 === $asks([], [], '7', '10.0.0.70')['status']);
$shares = [];
$pulls['7|10'] = true;
$t->check('503: op=probe for a pool that cannot be read', 503 === $asks([], ['readPool' => static function (): string {
    throw new \RuntimeException('the pool is off');
}])['status']);
$keys = [];
$t->check('403: op=probe with the shared secret, from a node with no key', 403 === $ask($qp)['status']);
$t->check('404: a Bearer request for op=probe is an unknown operation', 404 === $ask($qp, [], [], $token)['status']);
unlink($probeFile);

// A Bearer request keeps the step 1 behavior, node headers or not.
$r = $ask(['op' => 'manifest', 'imageid' => '10'], [], [], $token);
$t->check('200: a Bearer request with node headers is a task request', 200 === $r['status']);
$r = $ask(['op' => 'manifest', 'imageid' => '10'], [], [], str_repeat('0', 64));
$t->check('401: a wrong Bearer token is not saved by valid node headers', 401 === $r['status']);
$r =ContentEndpoint::handle(null, ['op' => 'manifest', 'imageid' => '10'], $io);
$t->check('401: no token and no node header', 401 === $r['status']);
$r = ContentEndpoint::handle($token, ['op' => 'manifest', 'imageid' => '10'], $io);
$t->check('200: a Bearer request without the peer argument', 200 === $r['status']);

// No error body names the secret, a MAC, a path or the store.
$bodies = [];
foreach ([
    $ask($q, ['signKey' => 'x']),
    $ask($q, ['addr' => '10.0.0.70']),
    $ask(['path' => 'nope.img'] + $qf),
    $ask(['imageid' => '20'] + $q),
] as $r) {
    $bodies[] = $r['body'];
}
$joined = implode("\n", $bodies);
$t->check(
    'an error body holds no secret, MAC, path or store',
    false === strpos($joined, $secret)
    && false === strpos($joined, 'nope.img')
    && false === strpos($joined, $store)
    && 1 !== preg_match('/[0-9a-f]{64}/', $joined)
    && strlen($joined) < 80
);

// content.php reads the node values and passes them; handle() reads none.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/content.php');
foreach (['HTTP_X_FOG_NODE_ID', 'HTTP_X_FOG_NODE_TIME', 'HTTP_X_FOG_NODE_MAC', 'REMOTE_ADDR'] as $var) {
    $t->check(
        "content.php reads $var with filter_input()",
        1 === preg_match("/filter_input\(INPUT_SERVER, '$var'\)/", $src)
    );
}
$t->check(
    'content.php reads nodeid from the query string',
    1 === preg_match("/'nodeid' => filter_input\(INPUT_GET, 'nodeid'\)/", $src)
);
$endpoint = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/ContentEndpoint.php');
$t->check(
    'ContentEndpoint reads no server variable itself',
    false === strpos($endpoint, '$_SERVER') && false === strpos($endpoint, 'INPUT_SERVER')
);

ContentSender::setHeaderSink(null);
$t->finish();
