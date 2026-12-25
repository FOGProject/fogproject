<?php
/**
 * service/content.php no longer serves the post-init and post-download
 * script trees (the scripts moved to the FOG server script store, which
 * service/fosscripts.php serves; tests/fos-scripts-endpoint.test.php).
 *
 * This drives the real FOG\Net\ContentEndpoint with the seams of
 * tests/content-endpoint.test.php: a fake database, a temp store as
 * FOG_SEND_ROOT, and a header sink. It checks that the old script ops:
 *
 *  - answer 404 for a valid task token, for both trees, even when the node
 *    image store still holds a script folder (an old share copy);
 *  - answer 401 for no token, a wrong token, a completed or canceled task,
 *    as every other op does;
 *  - answer 404 for a node request;
 *  - send no file and write no fault line;
 *  - leave the image ops working (the control).
 *
 * Needs no database.
 *
 * Usage: php tests/content-scripts.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-scripts');

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;

$t = new FogChecks();

$base = sys_get_temp_dir() . '/content-scripts-' . getmypid() . '-' . bin2hex(random_bytes(4));
$rmTree = function (string $p) use (&$rmTree): void {
    if (is_link($p) || (file_exists($p) && !is_dir($p))) {
        @unlink($p);
        return;
    }
    if (!is_dir($p)) {
        return;
    }
    foreach (scandir($p) ?: [] as $n) {
        if ('.' !== $n && '..' !== $n) {
            $rmTree($p . '/' . $n);
        }
    }
    @rmdir($p);
};
register_shutdown_function(function () use ($rmTree, $base) {
    $rmTree($base);
});
$put = function (string $file, string $data = '') {
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, $data);
};

// An image store that still holds both old script folders, as an upgraded
// server's share does. The endpoint must not serve either.
$store = $base . '/main';
$put($store . '/dev/postinitscripts/fog.postinit', str_repeat('p', 312));
$put($store . '/postdownloadscripts/fog.postdownload', "#!/bin/bash\necho down\n");
$put($store . '/postdownloadscripts/sub/helper.sh', 'helper');

$tokens = [];
foreach (['one', 'two', 'done', 'canceled', 'remote'] as $name) {
    $tokens[$name] = bin2hex(random_bytes(32));
}
$secret = 'lab-only-node-secret';
$now = 1800000000;
$tables = [
    'tasks' => [
        ['taskID' => 42, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $tokens['one'])],
        ['taskID' => 43, 'taskImageID' => 20, 'taskNFSMemberID' => 5, 'taskStateID' => 1, 'taskReadTokenHash' => hash('sha256', $tokens['two'])],
        ['taskID' => 44, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 4, 'taskReadTokenHash' => hash('sha256', $tokens['done'])],
        ['taskID' => 45, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 5, 'taskReadTokenHash' => hash('sha256', $tokens['canceled'])],
        ['taskID' => 46, 'taskImageID' => 10, 'taskNFSMemberID' => 6, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $tokens['remote'])],
    ],
    // Group 1: master 5 (this machine) and node 7, for the node request.
    'nodes' => [
        5 => ['ngmID' => 5, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.5', 'ngmRootPath' => $store . '/'],
        6 => ['ngmID' => 6, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '1', 'ngmGroupID' => 2, 'ngmHostname' => '192.0.2.9', 'ngmRootPath' => $store],
        7 => ['ngmID' => 7, 'ngmIsEnabled' => '1', 'ngmIsMasterNode' => '0', 'ngmGroupID' => 1, 'ngmHostname' => '10.0.0.7', 'ngmRootPath' => $store],
    ],
    'images' => [
        10 => ['imagePath' => 'imgA', 'imageGeneration' => 4],
    ],
    'manifest' => [
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'd1.img', 'imfSize' => 4, 'imfSha256' => str_repeat('a', 64)],
    ],
];

$io = [
    'readPool' => static function () use ($store): string {
        return $store;
    },
    'rows' => function (string $sql, array $binds) use (&$tables): array {
        FogFakeDb::assertBindable($sql, $binds);
        if (false !== strpos($sql, 'FROM `tasks`')) {
            $states = [];
            foreach ($binds as $k => $v) {
                if (0 === strpos($k, ':s')) {
                    $states[] = $v;
                }
            }
            return array_values(array_filter(
                $tables['tasks'],
                function ($r) use ($binds, $states) {
                    return $r['taskReadTokenHash'] === $binds[':hash']
                        && in_array($r['taskStateID'], $states, true);
                }
            ));
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`') && isset($binds[':group'])) {
            foreach ($tables['nodes'] as $r) {
                if ($r['ngmGroupID'] === $binds[':group'] && '1' === $r['ngmIsMasterNode']) {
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
            if ($r['imfImageID'] === $binds[':image'] && $r['imfGeneration'] === $binds[':gen']) {
                $out[] = $r;
            }
        }
        return $out;
    },
    'isLocal' => function (string $host): bool {
        return '10.0.0.5' === $host;
    },
    'liveStates' => function (): array {
        return [0, 1, 2, 3];
    },
    'secret' => function () use ($secret): string {
        return $secret;
    },
    'now' => function () use ($now): int {
        return $now;
    },
    'pulls' => function (int $nodeID, int $imageID): bool {
        return 7 === $nodeID && 10 === $imageID;
    },
];

$faultDir = FOG_LOG_DIR . '/faults';
@mkdir($faultDir, 0700, true);
$faultLog = $faultDir . '/faults-service.log';
$faultLines = function () use ($faultLog): array {
    clearstatcache();
    return is_file($faultLog)
        ? file($faultLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
        : [];
};

$lines = [];
ContentSender::setHeaderSink(function ($line) use (&$lines) {
    $lines[] = $line;
});
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store;

/**
 * One Bearer request, with the fault lines it wrote.
 */
$ask = function (?string $auth, array $q, array $over = []) use ($io, &$lines, $faultLines) {
    $lines = [];
    $before = count($faultLines());
    $r = ContentEndpoint::handle($auth, $q, $over + $io);
    $r['faults'] = array_slice($faultLines(), $before);
    return $r;
};
$one = $tokens['one'];

// 404: a valid task token reads no script, whatever the tree and the path.
foreach (['postinit' => 'fog.postinit', 'postdownload' => 'fog.postdownload'] as $tree => $file) {
    $r = $ask($one, ['op' => 'scripts', 'tree' => $tree]);
    $t->check(
        "op=scripts tree=$tree answers 404 for a valid task token",
        404 === $r['status'] && [] === $lines && [] === $r['faults']
    );
    $r = $ask($one, ['op' => 'script', 'tree' => $tree, 'path' => $file]);
    $t->check(
        "op=script tree=$tree answers 404 for a valid task token, and sends no file",
        404 === $r['status'] && [] === $lines && [] === $r['faults']
    );
}
$r = $ask($one, ['op' => 'script', 'tree' => 'postdownload', 'path' => 'sub/helper.sh']);
$t->check('op=script answers 404 for a nested file of an old share copy', 404 === $r['status'] && [] === $lines);
$r = $ask($tokens['two'], ['op' => 'scripts', 'tree' => 'postinit']);
$t->check('op=scripts answers 404 for a queued task token', 404 === $r['status']);

// 401 comes before the 404 of an unknown op, as for every other op.
foreach ([
    'no header' => null,
    'an empty token' => '',
    'a wrong token' => str_repeat('0', 64),
    'a token of a completed task' => $tokens['done'],
    'a token of a canceled task' => $tokens['canceled'],
] as $label => $auth) {
    foreach (['scripts', 'script'] as $op) {
        $r = $ask($auth, ['op' => $op, 'tree' => 'postinit', 'path' => 'fog.postinit']);
        $t->check("401 for $label ($op)", 401 === $r['status'] && [] === $lines);
    }
}

// A node request (X-FOG-Node-*, no Bearer) does not get the trees.
$nodeAsk = function (array $q) use ($io, &$lines, $now, $secret) {
    $lines = [];
    $time = (string)$now;
    $peer = [
        'id' => '7',
        'time' => $time,
        'mac' => ContentEndpoint::nodeMac(
            $secret,
            (string)($q['op'] ?? ''),
            (string)($q['imageid'] ?? ''),
            (string)($q['nodeid'] ?? ''),
            (string)($q['path'] ?? ''),
            '7',
            $time
        ),
        'addr' => '10.0.0.7',
    ];
    return ContentEndpoint::handle(null, $q, $io, $peer);
};
$r = $nodeAsk(['op' => 'manifest', 'imageid' => '10', 'nodeid' => '5']);
$t->check('a signed node request for the manifest answers 200 (the control)', 200 === $r['status']);
foreach (['scripts', 'script'] as $op) {
    $r = $nodeAsk(['op' => $op, 'tree' => 'postinit', 'nodeid' => '5', 'path' => 'fog.postinit']);
    $t->check("a node request for op=$op answers 404", 404 === $r['status'] && [] === $lines);
}

// content.php does not pass a tree any more, and ContentEndpoint holds no
// script code.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/content.php');
$t->check('content.php no longer reads a tree', false === strpos($src, "'tree'"));
$ce = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/ContentEndpoint.php');
$t->check(
    'ContentEndpoint no longer holds the script listing or the script-send code',
    false === strpos($ce, '_scriptsDir') && false === strpos($ce, 'MAX_SCRIPT_FILES')
);

ContentSender::setHeaderSink(null);
$t->finish();
