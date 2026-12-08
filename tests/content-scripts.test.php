<?php
/**
 * service/content.php serves the post-init and post-download script trees of
 * the task's node to the task's token (#2545).
 *
 * FOS reads both trees over the pinned HTTPS channel on an HTTPS deploy, so
 * the token now reads more than the task's image. This drives the real
 * FOG\Net\ContentEndpoint and ContentSender with the seams of
 * tests/content-endpoint.test.php: a fake database, temp stores as
 * FOG_SEND_ROOT, and a header sink. It checks:
 *
 *  - op=scripts for both trees: 200, the listing sorted by path, each size
 *    and sha256 equal to the file on disk, nested folders walked;
 *  - tree=postinit uses postinitscripts/ only for a regular fog.postinit,
 *    else dev/postinitscripts/;
 *  - a missing folder, a folder that is a symlink, and a folder under a
 *    symlink: 200 with "files":[] and one fault line;
 *  - a symlink, a FIFO, a directory symlink and a name with a control
 *    character are not listed, with one fault line that names no path;
 *  - the caps: 1000 files, 16 MiB per file, 64 MiB in total answer 413, and
 *    the limits themselves answer 200;
 *  - op=script: 200 through ContentSender, and 404 for a path not in the
 *    tree, `../` forms, a symlink component, a directory, a file over the
 *    file cap, and a bad path;
 *  - 401 for no token, a wrong token, a completed or canceled task; 503 for
 *    the three node conditions; 404 for an unknown tree;
 *  - a node request (X-FOG-Node-*, no Bearer) for op=scripts answers 404.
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

$base = sys_get_temp_dir() . '/content-scripts-' . getmypid();
// Removes a tree without following a symlink.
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
// A sparse file: its size costs no memory on a tmpfs.
$sparse = function (string $file, int $size) {
    @mkdir(dirname($file), 0777, true);
    $h = fopen($file, 'w');
    ftruncate($h, $size);
    fclose($h);
};
$fifo = function (string $file) {
    if (function_exists('posix_mkfifo')) {
        posix_mkfifo($file, 0644);
    } else {
        exec('mkfifo ' . escapeshellarg($file));
    }
};

// The main store: the brief's example plus one of each skipped kind.
$store = $base . '/main';
$put($store . '/dev/postinitscripts/fog.postinit', str_repeat('p', 312));
$put($store . '/postdownloadscripts/fog.postdownload', "#!/bin/bash\necho down\n");
$put($store . '/postdownloadscripts/sub/helper.sh', 'helper');
$put($store . '/postdownloadscripts/empty', '');
$put($store . '/postdownloadscripts/Zed', 'upper case sorts first');
// The walk meets sub/ before sub-z, but '-' sorts before '/'.
$put($store . '/postdownloadscripts/sub-z', 'after the walk, before sub/');
$put($store . '/outside.txt', 'outside the scripts');
symlink('fog.postdownload', $store . '/postdownloadscripts/link');
symlink('sub', $store . '/postdownloadscripts/linkdir');
symlink('../../outside.txt', $store . '/postdownloadscripts/sub/out');
$fifo($store . '/postdownloadscripts/fifo');
$put($store . '/postdownloadscripts/bad' . "\x01" . 'name', 'x');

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

// The store the task's node serves.
$useStore = function (string $dir) use (&$tables) {
    $_SERVER['FOG_SEND_ROOT'] = $dir;
    $tables['nodes'][5]['ngmRootPath'] = $dir . '/';
};
$useStore($store);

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
$entry = function (string $file, string $path) {
    return ['path' => $path, 'size' => filesize($file), 'sha256' => hash_file('sha256', $file)];
};

// 200: the brief's example. Only dev/postinitscripts exists.
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$t->check(
    '200: tree=postinit lists dev/postinitscripts, size and sha256 from disk',
    200 === $r['status'] && 'application/json' === $r['type']
    && json_encode([
        'dir' => 'dev/postinitscripts',
        'files' => [$entry($store . '/dev/postinitscripts/fog.postinit', 'fog.postinit')],
    ], JSON_UNESCAPED_SLASHES) === $r['body']
    && false !== strpos($r['body'], '"size":312')
    && [] === $r['faults']
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postinit', 'path' => 'fog.postinit']);
$t->check(
    '200: op=script sends dev/postinitscripts/fog.postinit through ContentSender',
    200 === $r['status'] && '' === $r['type'] && '' === $r['body']
    && in_array('X-Accel-Redirect: /fog-internal-images/dev/postinitscripts/fog.postinit', $lines, true)
    && in_array('Content-Length: 312', $lines, true)
);
// A queued task's token reads the trees too.
$r = $ask($tokens['two'], ['op' => 'scripts', 'tree' => 'postinit']);
$t->check('200: a queued task reads the trees', 200 === $r['status']);

// 200: tree=postdownload, with each skipped kind present.
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postdownload']);
$d = $store . '/postdownloadscripts';
$t->check(
    '200: tree=postdownload lists the regular files only, sorted by path in byte order',
    200 === $r['status']
    && json_encode([
        'dir' => 'postdownloadscripts',
        'files' => [
            $entry($d . '/Zed', 'Zed'),
            $entry($d . '/empty', 'empty'),
            $entry($d . '/fog.postdownload', 'fog.postdownload'),
            $entry($d . '/sub-z', 'sub-z'),
            $entry($d . '/sub/helper.sh', 'sub/helper.sh'),
        ],
    ], JSON_UNESCAPED_SLASHES) === $r['body']
);
$t->check(
    'a symlink, a directory symlink, a FIFO and a control character name: one fault line, no path',
    1 === count($r['faults'])
    && false !== strpos($r['faults'][0], 'FOG content: task 42: the postdownload scripts folder holds 5 entries that are not served')
    && false === strpos($r['faults'][0], $store)
    && false === strpos($r['faults'][0], 'link')
    && false === strpos($r['faults'][0], 'fifo')
);

// op=script refusals.
foreach ([
    'a path not in the tree' => 'nope.sh',
    'a parent directory' => '../outside.txt',
    'a parent directory in the middle' => 'sub/../fog.postdownload',
    'a parent directory into the other tree' => '../dev/postinitscripts/fog.postinit',
    'a current directory segment' => './fog.postdownload',
    'an absolute path' => '/etc/passwd',
    'an empty segment' => 'sub//helper.sh',
    'an empty path' => '',
    'a symlink file' => 'link',
    'a symlink in a folder that leaves the tree' => 'sub/out',
    'a file under a directory symlink' => 'linkdir/helper.sh',
    'a directory' => 'sub',
    'a FIFO' => 'fifo',
    'a control character name' => 'bad' . "\x01" . 'name',
] as $label => $path) {
    $r = $ask($one, ['op' => 'script', 'tree' => 'postdownload', 'path' => $path]);
    $t->check("op=script 404: $label", 404 === $r['status'] && 'not found' === $r['body'] && [] === $lines);
}
$r = $ask($one, ['op' => 'script', 'tree' => 'postdownload', 'path' => 'sub/helper.sh']);
$t->check(
    'op=script 200: a nested file',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/postdownloadscripts/sub/helper.sh', $lines, true)
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postinit', 'path' => '../postdownloadscripts/fog.postdownload']);
$t->check('op=script 404: the brief example ../postdownloadscripts/fog.postdownload', 404 === $r['status'] && [] === $lines);

// Unknown tree.
foreach (['', 'images', 'dev', 'postinit/', 'POSTINIT'] as $tree) {
    foreach (['scripts', 'script'] as $op) {
        $r = $ask($one, ['op' => $op, 'tree' => $tree, 'path' => 'fog.postinit']);
        $t->check("404: tree '$tree' ($op)", 404 === $r['status'] && [] === $lines);
    }
}
$r = $ask($one, ['op' => 'scripts']);
$t->check('404: no tree', 404 === $r['status']);

// 401.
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

// 503.
$r = $ask($tokens['remote'], ['op' => 'scripts', 'tree' => 'postinit']);
$t->check('503: the task node record is not this machine', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = '';
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$t->check('503: the web server has no send path', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store . '/dev';
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$t->check('503: the send root is not the node image path', 503 === $r['status']);
$useStore($store);

// tree=postinit picks postinitscripts/ only for a regular fog.postinit.
$both = $base . '/both';
$put($both . '/postinitscripts/fog.postinit', 'top');
$put($both . '/dev/postinitscripts/fog.postinit', 'dev');
$useStore($both);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$json = json_decode($r['body'], true);
$t->check(
    'tree=postinit uses postinitscripts/ when it holds a regular fog.postinit',
    200 === $r['status'] && 'postinitscripts' === ($json['dir'] ?? null)
    && [3] === array_column($json['files'], 'size')
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postinit', 'path' => 'fog.postinit']);
$t->check(
    'op=script reads the same folder',
    200 === $r['status']
    && in_array('X-Accel-Redirect: /fog-internal-images/postinitscripts/fog.postinit', $lines, true)
);
$linked = $base . '/linked';
$put($linked . '/dev/postinitscripts/fog.postinit', 'dev');
@mkdir($linked . '/postinitscripts');
symlink('../dev/postinitscripts/fog.postinit', $linked . '/postinitscripts/fog.postinit');
$useStore($linked);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$json = json_decode($r['body'], true);
$t->check(
    'tree=postinit uses dev/postinitscripts/ when postinitscripts/fog.postinit is a symlink',
    200 === $r['status'] && 'dev/postinitscripts' === ($json['dir'] ?? null)
);
$nofile = $base . '/nofile';
$put($nofile . '/postinitscripts/other.sh', 'x');
$put($nofile . '/dev/postinitscripts/fog.postinit', 'dev');
$useStore($nofile);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$json = json_decode($r['body'], true);
$t->check(
    'tree=postinit uses dev/postinitscripts/ when postinitscripts/ has no fog.postinit',
    'dev/postinitscripts' === ($json['dir'] ?? null)
);

// A missing folder, a folder that is a symlink, a folder under a symlink.
$empty = $base . '/empty';
mkdir($empty, 0777, true);
$useStore($empty);
foreach (['postinit' => 'dev/postinitscripts', 'postdownload' => 'postdownloadscripts'] as $tree => $dir) {
    $r = $ask($one, ['op' => 'scripts', 'tree' => $tree]);
    $t->check(
        "a missing $tree folder answers 200 with \"files\":[] and one fault line",
        200 === $r['status']
        && '{"dir":"' . $dir . '","files":[]}' === $r['body']
        && 1 === count($r['faults'])
        && false !== strpos($r['faults'][0], "the $tree scripts folder holds")
    );
}
$sym = $base . '/sym';
$put($sym . '/real/fog.postdownload', 'x');
$put($sym . '/realdev/postinitscripts/fog.postinit', 'x');
symlink('real', $sym . '/postdownloadscripts');
symlink('realdev', $sym . '/dev');
$useStore($sym);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postdownload']);
$t->check(
    'a folder that is a symlink answers 200 with "files":[] and one fault line',
    200 === $r['status'] && '{"dir":"postdownloadscripts","files":[]}' === $r['body']
    && 1 === count($r['faults'])
    && false !== strpos($r['faults'][0], 'the postdownload scripts folder holds 1 entries that are not served')
);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$t->check(
    'a folder under a symlink answers 200 with "files":[] and one fault line',
    200 === $r['status'] && '{"dir":"dev/postinitscripts","files":[]}' === $r['body']
    && 1 === count($r['faults'])
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postdownload', 'path' => 'fog.postdownload']);
$t->check('op=script 404: a file in a folder that is a symlink', 404 === $r['status'] && [] === $lines);
$r = $ask($one, ['op' => 'script', 'tree' => 'postinit', 'path' => 'fog.postinit']);
$t->check('op=script 404: a file in a folder under a symlink', 404 === $r['status'] && [] === $lines);

// The caps. At each limit: 200.
$atCap = $base . '/atcap';
for ($i = 0; $i < 999; $i++) {
    $put(sprintf('%s/postdownloadscripts/f%04d', $atCap, $i));
}
$sparse($atCap . '/postdownloadscripts/big', 16777216);
$useStore($atCap);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postdownload']);
$json = json_decode($r['body'], true);
$t->check(
    '200 at the caps: 1000 files, one of exactly 16 MiB',
    200 === $r['status'] && 1000 === count($json['files'] ?? [])
    && 16777216 === $json['files'][0]['size']
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postdownload', 'path' => 'big']);
$t->check('op=script 200: a file of exactly 16 MiB', 200 === $r['status']);
// 1001 files.
$put($atCap . '/postdownloadscripts/sub/f1000');
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postdownload']);
$t->check(
    '413: 1001 files, with a fault line that names the tree',
    413 === $r['status'] && 'too large' === $r['body']
    && 1 === count($r['faults'])
    && false !== strpos($r['faults'][0], 'task 42: the postdownload scripts folder is over a cap')
);
// One file over 16 MiB.
$overFile = $base . '/overfile';
$sparse($overFile . '/dev/postinitscripts/big', 16777217);
$put($overFile . '/dev/postinitscripts/fog.postinit', 'x');
$useStore($overFile);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postinit']);
$t->check(
    '413: one file over 16 MiB, with a fault line that names the tree',
    413 === $r['status']
    && 1 === count($r['faults'])
    && false !== strpos($r['faults'][0], 'the postinit scripts folder is over a cap')
);
$r = $ask($one, ['op' => 'script', 'tree' => 'postinit', 'path' => 'big']);
$t->check('op=script 404: a file over 16 MiB', 404 === $r['status'] && [] === $lines);
// Over 64 MiB in total.
$overTotal = $base . '/overtotal';
for ($i = 0; $i < 5; $i++) {
    $sparse(sprintf('%s/postdownloadscripts/p%d', $overTotal, $i), 15 * 1048576);
}
$useStore($overTotal);
$r = $ask($one, ['op' => 'scripts', 'tree' => 'postdownload']);
$t->check('413: 75 MiB in total', 413 === $r['status'] && 1 === count($r['faults']));

$useStore($store);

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

// content.php passes the tree through.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/content.php');
$t->check(
    "content.php reads the tree with filter_input(INPUT_GET, 'tree')",
    false !== strpos($src, "'tree' => filter_input(INPUT_GET, 'tree')")
);

ContentSender::setHeaderSink(null);
$t->finish();
