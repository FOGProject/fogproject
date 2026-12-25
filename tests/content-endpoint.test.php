<?php
/**
 * service/content.php answers each request with the status ADR 0046 gives it.
 *
 * The endpoint hands image files to FOS on the strength of one bearer token,
 * so every refusal is checked, and the one success path is checked to send
 * the right file. This drives the real FOG\Net\ContentEndpoint and the real
 * ContentSender with a fake database (rows filtered by the bound values, the
 * way the SQL filters them, with a case-insensitive path match like the
 * column's collation), a temp image store, and a header sink. It checks:
 *
 *  - 401: no header, a header of the wrong shape, a token in the query string
 *    only, a wrong token, and a task that is completed or canceled;
 *  - 503: the task's node record is not this machine (another record on the
 *    same address does not help), the web server has no send path, or its
 *    root is not the node's image path;
 *  - 403: another image's id, for both operations;
 *  - 404: an unknown operation, a path the manifest does not name (`../`
 *    forms, another case, a prefix), no manifest for the image, a file the
 *    manifest names that is missing from the store (one fault line);
 *  - 500: a file the manifest names that exists, but that the send refuses
 *    (a directory; one fault line), or a symlink in the image's folder that
 *    leaves that folder, into another image's folder or the store (#3336);
 *  - the endpoint logs to the fault log, never error_log(), and its header
 *    says a 503 fails the task (fos#252), not "use NFS";
 *  - 200: the manifest JSON of the current generation only, and a file send
 *    that names the file under the store;
 *  - no error body holds the token, a path or the store;
 *  - a token reads the image of its own task and no other.
 *
 * Needs no database.
 *
 * Usage: php tests/content-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-endpoint');

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;

$t = new FogChecks();

$store = sys_get_temp_dir() . '/content-endpoint-' . getmypid();
mkdir($store . '/imgA/sub', 0777, true);
mkdir($store . '/imgB', 0777, true);
file_put_contents($store . '/imgA/d1.img', 'AAAA');
file_put_contents($store . '/imgA/sub/p.img', 'BB');
file_put_contents($store . '/secret.txt', 'outside the image');
// #3336: symlinks in image A's folder. One reaches image B's folder, one the
// store root outside A, and one stays inside A.
file_put_contents($store . '/imgB/b.img', 'image B');
symlink('../imgB/b.img', $store . '/imgA/tob.img');
symlink('../secret.txt', $store . '/imgA/toroot.img');
symlink('d1.img', $store . '/imgA/alias.img');
register_shutdown_function(function () use ($store) {
    foreach (['/imgA/sub/p.img', '/imgA/d1.img', '/imgA/tob.img', '/imgA/toroot.img', '/imgA/alias.img',
        '/imgB/b.img', '/imgB/x', '/secret.txt', '/extra/imgA/d1.img'] as $f) {
        @unlink($store . $f);
    }
    foreach (['/imgA/sub', '/imgA', '/imgB', '/extra/imgA', '/extra'] as $d) {
        @rmdir($store . $d);
    }
    @rmdir($store);
});

// Two live tasks and a finished one. Tasks 1 and 2 are on node 5; task 1
// reads image 10 and task 2 reads image 20.
$tokens = [];
foreach (['one', 'two', 'done', 'canceled', 'remote'] as $name) {
    $tokens[$name] = bin2hex(random_bytes(32));
}
$tables = [
    'tasks' => [
        ['taskID' => 1, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $tokens['one'])],
        ['taskID' => 2, 'taskImageID' => 20, 'taskNFSMemberID' => 5, 'taskStateID' => 1, 'taskReadTokenHash' => hash('sha256', $tokens['two'])],
        ['taskID' => 3, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 4, 'taskReadTokenHash' => hash('sha256', $tokens['done'])],
        ['taskID' => 4, 'taskImageID' => 10, 'taskNFSMemberID' => 5, 'taskStateID' => 5, 'taskReadTokenHash' => hash('sha256', $tokens['canceled'])],
        // On a record that is not this machine, though node 5 shares its address.
        ['taskID' => 5, 'taskImageID' => 10, 'taskNFSMemberID' => 6, 'taskStateID' => 3, 'taskReadTokenHash' => hash('sha256', $tokens['remote'])],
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
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'd1.img', 'imfSize' => 4, 'imfSha256' => str_repeat('a', 64)],
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'sub/p.img', 'imfSize' => 2, 'imfSha256' => str_repeat('b', 64)],
        // An older generation of image 10 and a file that is not on disk.
        ['imfImageID' => 10, 'imfGeneration' => 3, 'imfPath' => 'old.img', 'imfSize' => 1, 'imfSha256' => str_repeat('c', 64)],
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'gone.img', 'imfSize' => 1, 'imfSha256' => str_repeat('d', 64)],
        // A manifest path that is a traversal, to prove the send path refuses it.
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => '../secret.txt', 'imfSize' => 1, 'imfSha256' => str_repeat('e', 64)],
        // A manifest path that is a directory in the store: it exists, and
        // the send refuses it.
        ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => 'sub', 'imfSize' => 0, 'imfSha256' => str_repeat('f', 64)],
    ],
];

$io = [
    'readPool' => static function (int $imageID, int $nodeID) use ($store): string {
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
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
            $r = $tables['nodes'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        // A Bearer token no task holds is looked up as a transfer token
        // (ADR 0055). This fixture has none.
        if (false !== strpos($sql, 'FROM `contentTransfers`')) {
            return [];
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
            // The column's collation ignores case.
            if (isset($binds[':path']) && 0 !== strcasecmp($r['imfPath'], $binds[':path'])) {
                continue;
            }
            $out[] = $r;
        }
        usort($out, function ($a, $b) {
            return strcmp($a['imfPath'], $b['imfPath']);
        });
        return $out;
    },
    'isLocal' => function (string $host): bool {
        return '10.0.0.5' === $host;
    },
    'liveStates' => function (): array {
        return [0, 1, 2, 3];
    },
];

// The fault log. logFault() never creates its directory (the installer
// does), so the test does.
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
 * One request: the answer, and the headers the send emitted.
 */
$ask = function (?string $auth, array $q, array $over = []) use ($io, &$lines) {
    $lines = [];
    return ContentEndpoint::handle($auth, $q, $over + $io);
};
$bearer = function ($name) use ($tokens) {
    return $tokens[$name];
};

// The header is parsed by the API's Route::bearerCredential(): the scheme is
// case-insensitive (RFC 7235), a header of another scheme gives no token.
unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
foreach (['Bearer', 'bearer', 'BEARER'] as $scheme) {
    $_SERVER['HTTP_AUTHORIZATION'] = $scheme . ' ' . $tokens['one'];
    $r = $ask(\FOG\Router\Route::bearerCredential(), ['op' => 'manifest', 'imageid' => '10']);
    $t->check("the scheme '$scheme' is accepted", 200 === $r['status']);
}
$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . $tokens['one'];
$t->check('another scheme gives no token', null === \FOG\Router\Route::bearerCredential());
unset($_SERVER['HTTP_AUTHORIZATION']);
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer ' . $tokens['one'];
$t->check(
    'the Apache redirect spelling is read',
    $tokens['one'] === \FOG\Router\Route::bearerCredential()
);
unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);

// 401.
foreach ([
    'no header' => null,
    'an empty token' => '',
    'a short token' => substr($tokens['one'], 0, 63),
    'an upper-case token' => strtoupper($tokens['one']),
    'a wrong token' => str_repeat('0', 64),
    'a token of a completed task' => $bearer('done'),
    'a token of a canceled task' => $bearer('canceled'),
] as $label => $auth) {
    foreach (['manifest', 'file'] as $op) {
        $r = $ask($auth, ['op' => $op, 'imageid' => '10', 'path' => 'd1.img']);
        $t->check("401 for $label ($op)", 401 === $r['status'] && [] === $lines);
    }
}
// The token in the query string is not a credential.
$r = $ask(null, ['op' => 'manifest', 'imageid' => '10', 'token' => $tokens['one']]);
$t->check('401: a token in the query string is ignored', 401 === $r['status']);

// 503.
$r = $ask($bearer('remote'), ['op' => 'manifest', 'imageid' => '10']);
$t->check('503: the task node record is not this machine', 503 === $r['status']);
$r = $ask(
    $bearer('one'),
    ['op' => 'manifest', 'imageid' => '10'],
    ['rows' => function ($sql, $b) use ($io) {
        // The task's node record is gone.
        return false !== strpos($sql, 'nfsGroupMembers') ? [] : $io['rows']($sql, $b);
    }]
);
$t->check('503: the node record is missing', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = '';
$r = $ask($bearer('one'), ['op' => 'manifest', 'imageid' => '10']);
$t->check('503: the web server has no send path', 503 === $r['status']);
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store . '/imgA';
$r = $ask($bearer('one'), ['op' => 'manifest', 'imageid' => '10']);
$t->check('503: the send root is not the node image path', 503 === $r['status']);
$_SERVER['FOG_SEND_ROOT'] = $store;

// 403.
foreach (['manifest', 'file'] as $op) {
    $r = $ask($bearer('one'), ['op' => $op, 'imageid' => '20', 'path' => 'd1.img']);
    $t->check("403: another image's id ($op)", 403 === $r['status'] && [] === $lines);
}
$r = $ask($bearer('one'), ['op' => 'manifest', 'imageid' => 'abc']);
$t->check('403: an image id that is not a number', 403 === $r['status']);
$r = $ask($bearer('one'), ['op' => 'manifest']);
$t->check('403: no image id', 403 === $r['status']);

// 404.
$r = $ask($bearer('one'), ['op' => 'list', 'imageid' => '10']);
$t->check('404: an unknown operation', 404 === $r['status']);
foreach ([
    'a path the manifest does not name' => 'nope.img',
    'a parent directory' => '../secret.txt.x',
    'a parent directory in the middle' => 'sub/../d1.img',
    'an absolute path' => '/etc/passwd',
    'another case' => 'D1.IMG',
    'a trailing space' => 'd1.img ',
    'a prefix of a name' => 'd1',
    'an older generation file' => 'old.img',
    'an empty path' => '',
] as $label => $path) {
    $r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => $path]);
    $t->check("404: $label", 404 === $r['status'] && [] === $lines);
}
$r = $ask($bearer('two'), ['op' => 'manifest', 'imageid' => '20']);
$t->check('404: an image with no manifest rows', 404 === $r['status']);

// 200: the manifest.
$r = $ask($bearer('one'), ['op' => 'manifest', 'imageid' => '10']);
$json = json_decode($r['body'], true);
$t->check(
    '200: the manifest of the current generation, and only that',
    200 === $r['status']
    && 'application/json' === $r['type']
    && 4 === ($json['generation'] ?? null)
    && ['../secret.txt', 'd1.img', 'gone.img', 'sub', 'sub/p.img']
        === array_column($json['files'] ?? [], 'path')
    && [1, 4, 1, 0, 2] === array_column($json['files'], 'size')
    && str_repeat('f', 64) === $json['files'][3]['sha256']
    && str_repeat('b', 64) === $json['files'][4]['sha256']
);

// 200: a file.
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'sub/p.img']);
$t->check(
    '200: a file send names the file under the store',
    200 === $r['status'] && '' === $r['type'] && '' === $r['body']
    && in_array('X-Accel-Redirect: /fog-internal-images/imgA/sub/p.img', $lines, true)
    && in_array('Content-Length: 2', $lines, true)
);
$r = $ask($bearer('two'), ['op' => 'file', 'imageid' => '20', 'path' => 'x']);
$t->check('404: another task reads its own image, and only by manifest', 404 === $r['status']);

// 404: a file the manifest names is missing from the store. FOS then
// reports a missing file, not a web-server fault.
$before = $faultLines();
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'gone.img']);
$after = $faultLines();
$t->check(
    '404: a file the manifest names is missing from the store',
    404 === $r['status'] && 'not found' === $r['body'] && [] === $lines
);
$last = (string)end($after);
$t->check(
    'the missing file writes one fault line that names the task, not the path',
    count($after) === count($before) + 1
    && false !== strpos($last, 'task 1')
    && false !== strpos($last, 'the store does not hold it')
    && false === strpos($last, 'gone.img')
);

// 500: the file exists, but the send refuses it (a directory).
$before = $faultLines();
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'sub']);
$after = $faultLines();
$t->check(
    '500: a manifest path the send refuses',
    500 === $r['status'] && 'server error' === $r['body'] && [] === $lines
);
$t->check(
    'the refused send writes one fault line',
    count($after) === count($before) + 1
    && false !== strpos((string)end($after), 'could not send a file of task 1')
);
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => '../secret.txt']);
$t->check('404: a manifest row that leaves the image is still refused', 404 === $r['status'] && [] === $lines);

// #3336: a file is confined to the task's own image folder, not only to the
// store. The rows are added here so the manifest check above stays as it is.
foreach (['tob.img', 'toroot.img', 'alias.img'] as $i => $name) {
    $tables['manifest'][] = ['imfImageID' => 10, 'imfGeneration' => 4, 'imfPath' => $name, 'imfSize' => 1, 'imfSha256' => str_repeat((string)$i, 64)];
}
foreach ([
    "a symlink in image A's folder into image B's folder" => 'tob.img',
    "a symlink in image A's folder to the store outside A" => 'toroot.img',
] as $label => $path) {
    $before = $faultLines();
    $r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => $path]);
    $after = $faultLines();
    $t->check(
        "500: $label is refused, with one fault line",
        500 === $r['status'] && 'server error' === $r['body'] && [] === $lines
        && count($after) === count($before) + 1
        && false !== strpos((string)end($after), 'could not send a file of task 1')
    );
}
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'd1.img']);
$t->check(
    '200: a file in the image folder still serves',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images/imgA/d1.img', $lines, true)
);
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'sub/p.img']);
$t->check(
    '200: a file in a subfolder of the image folder still serves',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images/imgA/sub/p.img', $lines, true)
);
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'alias.img']);
$t->check(
    '200: a symlink that stays in the image folder still serves',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images/imgA/d1.img', $lines, true)
);
$r = $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'sub/../tob.img']);
$t->check("404: '..' in the requested name is refused", 404 === $r['status'] && [] === $lines);

// An error body names nothing.
$bodies = [];
foreach ([
    $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'gone.img']),
    $ask($bearer('one'), ['op' => 'file', 'imageid' => '10', 'path' => 'nope.img']),
    $ask($bearer('one'), ['op' => 'file', 'imageid' => '20', 'path' => 'nope.img']),
    $ask($tokens['one'] . '0', ['op' => 'manifest', 'imageid' => '10']),
] as $r) {
    $bodies[] = $r['body'];
}
$joined = implode("\n", $bodies);
$t->check(
    'an error body holds no token, no path and no store',
    false === strpos($joined, $tokens['one'])
    && false === strpos($joined, 'nope.img')
    && false === strpos($joined, 'gone.img')
    && false === strpos($joined, $store)
    && strlen($joined) < 80
);

// The script itself.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/content.php');
$t->check(
    'content.php reads the token with Route::bearerCredential() and never a parameter',
    false !== strpos($src, 'Route::bearerCredential()')
    && false === strpos($src, 'HTTP_AUTHORIZATION')
    && 1 !== preg_match("/INPUT_(GET|POST),\s*'token'/", $src)
    && false === strpos($src, '$_GET')
    && false === strpos($src, '$_REQUEST')
);
$endpoint = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Net/ContentEndpoint.php'
);
$t->check(
    'ContentEndpoint.php logs through logFault(), never error_log()',
    false === strpos($endpoint, 'error_log(')
);
$t->check(
    'the ContentEndpoint docblock says a 503 fails the task (fos#252), not "use NFS"',
    false === strpos($endpoint, '"use NFS"')
    && false !== strpos($endpoint, 'fos#252')
);
$t->check(
    'content.php declares itself a machine entry point',
    1 === preg_match("/define\(\s*'FOG_MACHINE_REQUEST'\s*,\s*true\s*\)/", $src)
);

// hostinfo.php hashes the manifest and content.php serves it in two separate
// queries. imfPath is case-insensitive and not unique, so without a unique
// tie-break two paths that compare equal could come back in either order and
// the two bodies would differ. Capture the SQL the real builder sends.
$manifestSql = '';
ContentEndpoint::manifestBody(7, 1, ['rows' => function (string $sql, array $binds) use (&$manifestSql): array {
    $manifestSql = $sql;
    return [];
}]);
$t->check(
    'the manifest query orders by imfPath, then the unique imfID',
    1 === preg_match('/ORDER BY `imfPath`, `imfID`\s*$/', $manifestSql)
);

$extra = $store . '/extra';
mkdir($extra . '/imgA', 0700, true);
file_put_contents($extra . '/imgA/d1.img', 'EXTRA');
$request = ['op' => 'file', 'imageid' => '10', 'path' => 'd1.img'];
$selected = ['readPool' => static function (int $imageID, int $nodeID) use ($t, $extra): string {
    $t->check('pool lookup uses the authorized image and node', 10 === $imageID && 5 === $nodeID);
    return $extra;
}];
$r = $ask($bearer('one'), $request, $selected);
$t->check('an unprovisioned extra pool does not fall back to the legacy file', 503 === $r['status'] && [] === $lines);
$_SERVER['FOG_SEND_POOLS'] = '8:' . base64_encode($extra);
$originalNodeRoot = $tables['nodes'][5]['ngmRootPath'];
$tables['nodes'][5]['ngmRootPath'] = $store . '/old-default';
$r = $ask($bearer('one'), $request, $selected);
$t->check(
    'the assigned pool serves its own file despite a different legacy root and a stale same-named file',
    200 === $r['status'] && in_array('X-Accel-Redirect: /fog-internal-images-8/imgA/d1.img', $lines, true)
    && in_array('Content-Length: 5', $lines, true)
);
$tables['nodes'][5]['ngmRootPath'] = $originalNodeRoot;
$r = $ask($bearer('one'), ['op' => 'manifest'] + $request, [
    'readPool' => static function (): string {
        throw new \RuntimeException('fixture UUID mismatch');
    },
]);
$t->check('the manifest fails closed when the assigned filesystem is unavailable', 503 === $r['status'] && [] === $lines);
unset($_SERVER['FOG_SEND_POOLS']);

ContentSender::setHeaderSink(null);
$t->finish();
