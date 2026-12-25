<?php
/**
 * service/content.php accepts an independent server's transfer token
 * (ADR 0055, D4).
 *
 * A Bearer token that no live task holds is looked up in contentTransfers.
 * This drives the real FOG\Net\ContentEndpoint and ContentSender with a fake
 * database (rows filtered by the bound values, as the SQL filters them), a
 * temp image store, a header sink, and a transferAllowed seam. It checks:
 *
 *  - 200: a transfer token reads op=manifest, op=file and op=index at the
 *    generation of the grant, ctGeneration, when the image's current
 *    generation (images.imageGeneration) is another one;
 *  - 401: an expired row, a transferAllowed that answers false (the minting
 *    API token was revoked, narrowed or moved out of scope), an unknown
 *    token, and a token of the wrong shape;
 *  - the seam is asked about the API token that minted the grant and the
 *    granted image, and about no other;
 *  - 403: another image's id;
 *  - 503: a granted node that is not this machine;
 *  - a task token still cannot read op=index.
 *
 * Needs no database.
 *
 * Usage: php tests/content-endpoint-transfer.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-endpoint-transfer');

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;

$t = new FogChecks();

$store = sys_get_temp_dir() . '/content-transfer-' . getmypid();
mkdir($store . '/imgA/sub', 0777, true);
mkdir($store . '/.chunks/index/imgA/sub', 0777, true);
file_put_contents($store . '/imgA/old.img', 'OLD');
file_put_contents($store . '/imgA/d1.img', 'AAAA');
// The index header carries the sha256 and size of the generation 3 file.
file_put_contents(
    $store . '/.chunks/index/imgA/old.img.idx',
    json_encode(['format' => 1, 'file' => 'old.img', 'size' => 3, 'mtime' => 1, 'sha256' => str_repeat('c', 64)]) . "\n"
    . '0 3 ' . str_repeat('0', 64) . "\n"
);
register_shutdown_function(function () use ($store) {
    foreach ([
        '/imgA/old.img', '/imgA/d1.img', '/.chunks/index/imgA/old.img.idx',
    ] as $f) {
        @unlink($store . $f);
    }
    foreach (['/.chunks/index/imgA/sub', '/.chunks/index/imgA', '/.chunks/index', '/.chunks', '/imgA/sub', '/imgA'] as $d) {
        @rmdir($store . $d);
    }
    @rmdir($store);
});

$now = '2026-12-14 10:00:00';
$tokens = [];
foreach (['live', 'expired', 'revoked', 'otherNode', 'task'] as $name) {
    $tokens[$name] = bin2hex(random_bytes(32));
}
$tables = [
    // The grants. The image's current generation is 4; each grant reads 3.
    'transfers' => [
        ['ctID' => 1, 'ctTokenHash' => hash('sha256', $tokens['live']), 'ctImageID' => 10, 'ctGeneration' => 3, 'ctNodeID' => 5, 'ctAPITokenID' => 77, 'ctExpires' => '2026-12-14 10:30:00'],
        ['ctID' => 2, 'ctTokenHash' => hash('sha256', $tokens['expired']), 'ctImageID' => 10, 'ctGeneration' => 3, 'ctNodeID' => 5, 'ctAPITokenID' => 77, 'ctExpires' => '2026-12-14 09:59:59'],
        ['ctID' => 3, 'ctTokenHash' => hash('sha256', $tokens['revoked']), 'ctImageID' => 10, 'ctGeneration' => 3, 'ctNodeID' => 5, 'ctAPITokenID' => 88, 'ctExpires' => '2026-12-14 10:30:00'],
        ['ctID' => 4, 'ctTokenHash' => hash('sha256', $tokens['otherNode']), 'ctImageID' => 10, 'ctGeneration' => 3, 'ctNodeID' => 6, 'ctAPITokenID' => 77, 'ctExpires' => '2026-12-14 10:30:00'],
    ],
    'tasks' => [
        ['taskID' => 1, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $tokens['task'])],
    ],
    'nodes' => [
        5 => ['ngmHostname' => '10.0.0.5', 'ngmRootPath' => $store . '/'],
        6 => ['ngmHostname' => '192.0.2.9', 'ngmRootPath' => $store],
    ],
    'images' => [
        10 => ['imagePath' => 'imgA', 'imageGeneration' => 4],
        20 => ['imagePath' => 'imgB', 'imageGeneration' => 1],
    ],
    'manifest' => [
        ['imfImageID' => 10, 'imfGeneration' => 3, 'imfPath' => 'old.img', 'imfSize' => 3, 'imfSha256' => str_repeat('c', 64)],
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'd1.img', 'imfSize' => 4, 'imfSha256' => str_repeat('a', 64)],
    ],
];

$asked = [];
$allowed = [77 => true, 88 => false];
$io = [
    'readPool' => static function () use ($store): string {
        return $store;
    },
    'rows' => function (string $sql, array $binds) use (&$tables): array {
        FogFakeDb::assertBindable($sql, $binds);
        if (false !== strpos($sql, 'FROM `contentTransfers`')) {
            return array_values(array_filter(
                $tables['transfers'],
                function ($r) use ($binds) {
                    return $r['ctTokenHash'] === $binds[':hash']
                        && $r['ctExpires'] > $binds[':now'];
                }
            ));
        }
        if (false !== strpos($sql, 'FROM `tasks`')) {
            foreach ($tables['tasks'] as $r) {
                if ($r['taskReadTokenHash'] === $binds[':hash']) {
                    return [$r];
                }
            }
            return [];
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
            $r = $tables['nodes'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        if (false !== strpos($sql, 'FROM `images`')) {
            $r = $tables['images'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        $out = [];
        foreach ($tables['manifest'] as $r) {
            if ($r['imfImageID'] !== $binds[':image'] || $r['imfGeneration'] !== $binds[':gen']) {
                continue;
            }
            if (isset($binds[':path']) && $r['imfPath'] !== $binds[':path']) {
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
    'storageNow' => function () use ($now): string {
        return $now;
    },
    'transferAllowed' => function (int $apiTokenID, int $imageID) use (&$asked, &$allowed): bool {
        $asked[] = [$apiTokenID, $imageID];
        return $allowed[$apiTokenID] ?? false;
    },
];

$lines = [];
ContentSender::setHeaderSink(function ($line) use (&$lines) {
    $lines[] = $line;
});
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store;

$ask = function (?string $auth, array $q, array $over = []) use ($io, &$lines, &$asked) {
    $lines = [];
    $asked = [];
    return ContentEndpoint::handle($auth, $q, $over + $io);
};

// 200: the manifest, at the generation of the grant and not the current one.
$r = $ask($tokens['live'], ['op' => 'manifest', 'imageid' => '10']);
$json = json_decode($r['body'], true);
$t->check(
    '200: the manifest is the granted generation, not the image\'s current one',
    200 === $r['status']
    && 3 === ($json['generation'] ?? null)
    && ['old.img'] === array_column($json['files'] ?? [], 'path')
);
$t->check(
    'the seam was asked about the minting API token and the granted image',
    [[77, 10]] === $asked
);

// 200: a file of the granted generation. d1.img is only in generation 4.
$r = $ask($tokens['live'], ['op' => 'file', 'imageid' => '10', 'path' => 'old.img']);
$t->check(
    '200: a file of the granted generation',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images/imgA/old.img', $lines, true)
);
$r = $ask($tokens['live'], ['op' => 'file', 'imageid' => '10', 'path' => 'd1.img']);
$t->check('404: a file of the current generation only', 404 === $r['status'] && [] === $lines);

// 200: op=index, which a task token cannot read.
$r = $ask($tokens['live'], ['op' => 'index', 'imageid' => '10', 'path' => 'old.img']);
$t->check(
    '200: op=index of the granted generation',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/.chunks/index/imgA/old.img.idx', $lines, true)
);
$r = $ask($tokens['task'], ['op' => 'index', 'imageid' => '10', 'path' => 'd1.img']);
$t->check('404: a task token still cannot read op=index', 404 === $r['status'] && [] === $lines);
foreach (['manifest', 'file', 'index'] as $op) {
    $r = $ask($tokens['live'], ['op' => $op, 'imageid' => '10', 'path' => 'old.img'], [
        'readPool' => static function (int $imageID, int $nodeID) use ($t): string {
            $t->check('transfer checks the granted image and serving node', 10 === $imageID && 5 === $nodeID);
            throw new \RuntimeException('assigned pool unavailable');
        },
    ]);
    $t->check("503: explicit assignment forbids transfer $op from the default root", 503 === $r['status'] && [] === $lines);
}
$r = $ask($tokens['task'], ['op' => 'manifest', 'imageid' => '10']);
$t->check(
    'a task token still reads the current generation, with no transfer check',
    200 === $r['status'] && 4 === (json_decode($r['body'], true)['generation'] ?? null) && [] === $asked
);

$tables['images'][10]['imageDataState'] = 2;
$r = $ask($tokens['live'], ['op' => 'file', 'imageid' => '10', 'path' => 'old.img'], [
    'readPool' => static function (): string {
        throw new \LogicException('The engine guard must run before the resolver');
    }
]);
$t->check('503: the engine guard refuses a transfer before pool resolution', 503 === $r['status'] && [] === $lines);
unset($tables['images'][10]['imageDataState']);

$assigned = $store . '/assigned';
mkdir($assigned . '/imgA', 0700, true);
mkdir($assigned . '/.chunks/index/imgA', 0700, true);
file_put_contents($assigned . '/imgA/old.img', 'xyz');
copy($store . '/.chunks/index/imgA/old.img.idx', $assigned . '/.chunks/index/imgA/old.img.idx');
$_SERVER['FOG_SEND_POOLS'] = '8:' . base64_encode($assigned);
foreach (['file' => 'imgA/old.img', 'index' => '.chunks/index/imgA/old.img.idx'] as $op => $path) {
    $r = $ask($tokens['live'], ['op' => $op, 'imageid' => '10', 'path' => 'old.img'], [
        'readPool' => static function () use ($assigned): string {
            return $assigned;
        }
    ]);
    $t->check("the $op comes from the assigned copy", 200 === $r['status']
        && in_array('X-Accel-Redirect: /fog-internal-images-8/' . $path, $lines, true));
}
unset($_SERVER['FOG_SEND_POOLS']);
unlink($assigned . '/imgA/old.img');
unlink($assigned . '/.chunks/index/imgA/old.img.idx');
foreach (['/.chunks/index/imgA', '/.chunks/index', '/.chunks', '/imgA', ''] as $dir) {
    rmdir($assigned . $dir);
}

// 401.
$r = $ask($tokens['expired'], ['op' => 'manifest', 'imageid' => '10']);
$t->check('401: an expired grant', 401 === $r['status'] && [] === $asked);
$r = $ask($tokens['revoked'], ['op' => 'manifest', 'imageid' => '10']);
$t->check(
    '401: the minting API token no longer passes (transferAllowed is false)',
    401 === $r['status'] && [[88, 10]] === $asked && [] === $lines
);
$r = $ask($tokens['revoked'], ['op' => 'file', 'imageid' => '10', 'path' => 'old.img']);
$t->check('401: the same, for op=file', 401 === $r['status'] && [] === $lines);
$r = $ask($tokens['revoked'], ['op' => 'index', 'imageid' => '10', 'path' => 'old.img']);
$t->check('401: the same, for op=index', 401 === $r['status'] && [] === $lines);
$r = $ask(str_repeat('0', 64), ['op' => 'manifest', 'imageid' => '10']);
$t->check('401: an unknown token', 401 === $r['status'] && [] === $asked);
$r = $ask(substr($tokens['live'], 0, 63), ['op' => 'manifest', 'imageid' => '10']);
$t->check('401: a token of the wrong shape', 401 === $r['status'] && [] === $asked);
$r = $ask(null, ['op' => 'manifest', 'imageid' => '10']);
$t->check('401: no token', 401 === $r['status']);
// A seam that throws is not an answer. The default seam turns an error into
// false; a stub that returns false stands in for that.
$r = $ask($tokens['live'], ['op' => 'manifest', 'imageid' => '10'], [
    'transferAllowed' => function (int $a, int $i): bool {
        return false;
    },
]);
$t->check('401: transferAllowed false', 401 === $r['status']);

// 403: another image's id.
foreach (['manifest', 'file', 'index'] as $op) {
    $r = $ask($tokens['live'], ['op' => $op, 'imageid' => '20', 'path' => 'old.img']);
    $t->check("403: another image's id ($op)", 403 === $r['status'] && [] === $lines);
}

// 503: the granted node is not this machine.
$r = $ask($tokens['otherNode'], ['op' => 'manifest', 'imageid' => '10']);
$t->check('503: the granted node record is not this machine', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = '';
$r = $ask($tokens['live'], ['op' => 'manifest', 'imageid' => '10']);
$t->check('503: the web server has no send path', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';

// 404: an unknown operation.
$r = $ask($tokens['live'], ['op' => 'scripts', 'imageid' => '10']);
$t->check('404: an unknown operation', 404 === $r['status']);

$t->finish();
