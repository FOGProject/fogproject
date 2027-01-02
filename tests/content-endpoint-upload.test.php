<?php
/**
 * service/content.php takes a capture upload only from the holder of the
 * task's upload token (#3028, ADR 0046 amended).
 *
 * This drives the real FOG\Net\ContentEndpoint::handle() with a fake database
 * (rows filtered by the bound values), a temp send root made with a random
 * name, and a test body reader. It checks:
 *
 *  - reset, put pieces, then a matching commit leaves the file with the sent
 *    bytes, mode 0664 whatever the process umask, and no .part;
 *  - a mismatched commit (size or hash) leaves neither the file nor .part
 *    (409 with the name in the body);
 *  - a put at the wrong offset answers 409 and the .part size is unchanged;
 *  - 401 and no write for: no token, a wrong token, a token of the wrong
 *    shape, a read token, a token of a task on another node, a finished
 *    task, a canceled task, a deploy task, a node that does not take
 *    captures, and a node header credential; the token alone names the
 *    task, so a token of another task never reaches this task's folder,
 *    whatever task= says; the upload token never passes a read operation;
 *  - 400 for a bad path, offset, size or sha256; 405, 411 and 413;
 *  - 409 and an untouched target for a symlink at dev-https, at
 *    dev-https/<mac>, at <name>.part and at <name>; 409 and no new folder
 *    when dev-https/<mac> is missing;
 *  - two puts at one offset: the second answers 409, nothing is written;
 *    a commit during a put answers 409;
 *  - a body shorter than Content-Length answers 500 and the .part is put back
 *    to its size before the request (deleted at offset 0);
 *  - a failed database read fails closed (500, no write);
 *  - reset removes regular files only;
 *  - a reset frees the disk space of a cut-off upload at once, and the old
 *    worker then cannot write to, delete or finish the file of a newer boot;
 *  - confined() refuses a handle outside the staging folder.
 *
 * Needs no database.
 *
 * Usage: php tests/content-endpoint-upload.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('content-endpoint-upload');

use FOG\Net\ContentEndpoint;
use FOG\Net\ContentSender;

$t = new FogChecks();

// A send root with a random name, and a folder outside it.
$tmp = tempnam(sys_get_temp_dir(), 'upl');
unlink($tmp);
mkdir($tmp, 0700);
$root = realpath($tmp);
$outside = $root . '-outside';
mkdir($outside, 0700);
mkdir($root . '/images', 0700);
$store = $root . '/images';
$dir = $store . '/dev-https/001122334455';
mkdir($dir, 0777, true);
$rm = function (string $path) use (&$rm) {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    foreach ((array)@scandir($path) as $e) {
        if ('.' !== $e && '..' !== $e) {
            $rm($path . '/' . $e);
        }
    }
    @rmdir($path);
};
register_shutdown_function(function () use ($root, $outside, $rm) {
    $rm($root);
    $rm($outside);
});
$_SERVER['FOG_SEND_HEADER'] = 'X-Accel-Redirect';
$_SERVER['FOG_SEND_ROOT'] = $store;

$tok = [];
foreach (['one', 'other', 'remote', 'deploy', 'canceled', 'finished', 'off', 'read', 'folded', 'customdeploy'] as $n) {
    $tok[$n] = bin2hex(random_bytes(32));
}
$tables = [
    'tasks' => [
        1 => ['taskID' => 1, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 2, 'taskUploadTokenHash' => hash('sha256', $tok['one']), 'ttKernelArgs' => ''],
        2 => ['taskID' => 2, 'taskHostID' => 2, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 16, 'taskUploadTokenHash' => hash('sha256', $tok['other']), 'ttKernelArgs' => ''],
        3 => ['taskID' => 3, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 6, 'taskTypeID' => 2, 'taskUploadTokenHash' => hash('sha256', $tok['remote']), 'ttKernelArgs' => ''],
        4 => ['taskID' => 4, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 1, 'taskUploadTokenHash' => hash('sha256', $tok['deploy']), 'ttKernelArgs' => ''],
        5 => ['taskID' => 5, 'taskHostID' => 1, 'taskStateID' => 5, 'taskNFSMemberID' => 5, 'taskTypeID' => 2, 'taskUploadTokenHash' => hash('sha256', $tok['canceled']), 'ttKernelArgs' => ''],
        6 => ['taskID' => 6, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 7, 'taskTypeID' => 2, 'taskUploadTokenHash' => hash('sha256', $tok['off']), 'ttKernelArgs' => ''],
        // No upload token: it holds a read token only.
        7 => ['taskID' => 7, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 2, 'taskUploadTokenHash' => '', 'ttKernelArgs' => ''],
        // A type an administrator made (#3759): "type=2" is only the end of
        // another argument, so it is a deploy.
        10 => ['taskID' => 10, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 102, 'taskUploadTokenHash' => hash('sha256', $tok['customdeploy']), 'ttKernelArgs' => 'type=down imgPartitionType=2'],
        // A finished (Complete) capture: its token ended with the task.
        // A live capture whose stored hash differs from the 'folded' token's
        // hash only in case: a case-folding collation matches it, and only
        // hash_equals() refuses it.
        9 => ['taskID' => 9, 'taskHostID' => 1, 'taskStateID' => 3, 'taskNFSMemberID' => 5, 'taskTypeID' => 2, 'taskUploadTokenHash' => strtoupper(hash('sha256', $tok['folded'])), 'ttKernelArgs' => ''],
        8 => ['taskID' => 8, 'taskHostID' => 1, 'taskStateID' => 4, 'taskNFSMemberID' => 5, 'taskTypeID' => 2, 'taskUploadTokenHash' => hash('sha256', $tok['finished']), 'ttKernelArgs' => ''],
    ],
    'nodes' => [
        5 => ['ngmHostname' => '10.0.0.5', 'ngmRootPath' => $store . '/', 'ngmServeHttps' => 1, 'ngmAcceptUpload' => 1],
        6 => ['ngmHostname' => '192.0.2.9', 'ngmRootPath' => $store, 'ngmServeHttps' => 1, 'ngmAcceptUpload' => 1],
        7 => ['ngmHostname' => '10.0.0.5', 'ngmRootPath' => $store, 'ngmServeHttps' => 1, 'ngmAcceptUpload' => 0],
    ],
    'macs' => [1 => '00:11:22:33:44:55', 2 => 'aa:bb:cc:dd:ee:ff'],
];
$reads = 0;
$io = [
    'readPool' => static function () use ($store): string {
        return $store;
    },
    'rows' => function (string $sql, array $binds) use (&$tables, &$reads): array {
        FogFakeDb::assertBindable($sql, $binds);
        $reads++;
        // Both token lookups bind :hash. Only the upload lookup reads
        // taskUploadTokenHash; no task holds a read token here.
        if (false !== strpos($sql, 'FROM `tasks`')) {
            if (!isset($binds[':hash'])
                || false === strpos($sql, '`taskUploadTokenHash` = :hash')
            ) {
                return [];
            }
            $found = [];
            foreach ($tables['tasks'] as $r) {
                // MySQL's default collation folds case, as the real
                // lookup does; the endpoint must undo that itself.
                if (0 === strcasecmp($binds[':hash'], $r['taskUploadTokenHash'])) {
                    $found[] = $r;
                }
            }
            return $found;
        }
        if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
            $r = $tables['nodes'][$binds[':id']] ?? null;
            return $r ? [$r] : [];
        }
        if (false !== strpos($sql, 'FROM `hostMAC`')) {
            return isset($tables['macs'][$binds[':id']])
                ? [['hmMAC' => $tables['macs'][$binds[':id']]]]
                : [];
        }
        return [];
    },
    'isLocal' => function (string $host): bool {
        return '10.0.0.5' === $host;
    },
    'poolWrite' => static function (): void {
    },
    'liveStates' => function (): array {
        return [0, 1, 2, 3];
    },
    'log' => function (string $line): void {
    },
];

/**
 * One upload request. $body is what the reader returns, $length the
 * Content-Length text ('auto' is the body length).
 */
$ask = function (?string $token, array $q, string $method = 'PUT', string $body = '', string $length = 'auto', array $over = []) use ($io) {
    $len = 'auto' === $length ? (string)strlen($body) : $length;
    return ContentEndpoint::handle(
        $token,
        $q,
        $over + [
            'method' => function () use ($method) {
                return $method;
            },
            'length' => function () use ($len) {
                return $len;
            },
            'input' => function () use ($body) {
                $f = fopen('php://memory', 'w+b');
                fwrite($f, $body);
                rewind($f);
                return $f;
            },
        ] + $io
    );
};
$put = function (?string $token, string $name, int $offset, string $body, array $over = []) use ($ask) {
    return $ask($token, ['op' => 'put', 'task' => '1', 'path' => $name, 'offset' => (string)$offset], 'PUT', $body, 'auto', $over);
};
$commit = function (?string $token, string $name, $size, string $sha, array $q = []) use ($ask) {
    return $ask($token, $q + ['op' => 'commit', 'task' => '1', 'path' => $name, 'size' => (string)$size, 'sha256' => $sha], 'POST');
};
$reset = function (?string $token, string $task = '1') use ($ask) {
    return $ask($token, ['op' => 'reset', 'task' => $task], 'POST');
};
$snap = function (string $d): array {
    clearstatcache();
    $out = [];
    foreach ((array)@scandir($d) as $e) {
        if ('.' === $e || '..' === $e) {
            continue;
        }
        $p = $d . '/' . $e;
        $out[$e] = is_link($p) ? 'link:' . readlink($p) : (is_file($p) ? md5_file($p) . ':' . filesize($p) : 'dir');
    }
    ksort($out);
    return $out;
};

// --- The good path ---------------------------------------------------------
$blocked = $put($tok['one'], 'mount-probe.img', 0, 'fixture', [
    'poolWrite' => static function (int $node, string $path) use ($t, $store): void {
        $t->check('write guard receives the authorized serving node and configured root', 5 === $node && $store === $path);
        throw new \RuntimeException('simulated mount identity mismatch');
    },
]);
$t->check('mount identity failure refuses the upload before opening staging', 503 === $blocked['status']);
$old = umask(077);
$r = $reset($tok['one']);
$t->check('reset answers 200', 200 === $r['status']);
$r = $put($tok['one'], 'd1p2.img.000', 0, 'AAAA');
$t->check('put at offset 0 answers 200', 200 === $r['status']);
$t->check('.part holds the piece', 'AAAA' === file_get_contents($dir . '/d1p2.img.000.part'));
$t->check('.part is mode 0664 whatever the process umask', 0664 === (fileperms($dir . '/d1p2.img.000.part') & 0777));
umask($old);
$r = $put($tok['one'], 'd1p2.img.000', 4, 'BBBB');
$t->check('put at the .part size answers 200', 200 === $r['status'] && 'AAAABBBB' === file_get_contents($dir . '/d1p2.img.000.part'));
$r = $commit($tok['one'], 'd1p2.img.000', 8, hash('sha256', 'AAAABBBB'));
$t->check('a matching commit answers 200', 200 === $r['status']);
$t->check(
    'the file holds the sent bytes and no .part remains',
    'AAAABBBB' === file_get_contents($dir . '/d1p2.img.000') && !file_exists($dir . '/d1p2.img.000.part')
);
$t->check('the committed file is mode 0664', 0664 === (fileperms($dir . '/d1p2.img.000') & 0777));
// A commit replaces a file of that name.
$put($tok['one'], 'd1p2.img.000', 0, 'ZZ');
$r = $commit($tok['one'], 'd1p2.img.000', 2, hash('sha256', 'ZZ'));
$t->check('a commit replaces a file of that name', 200 === $r['status'] && 'ZZ' === file_get_contents($dir . '/d1p2.img.000'));

// --- Mismatch --------------------------------------------------------------
$put($tok['one'], 'm.img', 0, 'hello');
$wrong = hash('sha256', 'hello');
$wrong[63] = '0' === $wrong[63] ? '1' : '0';
$r = $commit($tok['one'], 'm.img', 5, $wrong);
$t->check(
    'a commit with one wrong hex digit answers 409 with the name, and leaves neither file nor .part',
    409 === $r['status'] && 'm.img: size or sha256 mismatch' === $r['body']
    && !file_exists($dir . '/m.img') && !file_exists($dir . '/m.img.part')
);
$put($tok['one'], 'm.img', 0, 'hello');
$r = $commit($tok['one'], 'm.img', 6, hash('sha256', 'hello'));
$t->check(
    'a commit with the wrong size answers 409 and leaves neither file nor .part',
    409 === $r['status'] && !file_exists($dir . '/m.img') && !file_exists($dir . '/m.img.part')
);
$r = $commit($tok['one'], 'nopart.img', 1, hash('sha256', 'x'));
$t->check('a commit with no .part answers 409', 409 === $r['status']);

// --- Offsets ---------------------------------------------------------------
$put($tok['one'], 'o.img', 0, 'AAAA');
$before = $snap($dir);
$r = $put($tok['one'], 'o.img', 3, 'XX');
$t->check('a put at an offset below the size answers 409 and writes nothing', 409 === $r['status'] && $before === $snap($dir));
$r = $put($tok['one'], 'o.img', 9, 'XX');
$t->check('a put at an offset above the size answers 409 and writes nothing', 409 === $r['status'] && $before === $snap($dir));
$r = $put($tok['one'], 'o.img', 0, 'XX');
$t->check('a put at offset 0 on a .part with bytes answers 409', 409 === $r['status'] && $before === $snap($dir));
$r = $put($tok['one'], 'fresh.img', 5, 'XX');
$t->check('a put at offset above 0 with no .part answers 409 and creates none', 409 === $r['status'] && !file_exists($dir . '/fresh.img.part'));
$reset($tok['one']);

// --- Who asks: 401 and no write -------------------------------------------
$put($tok['one'], 'keep.img', 0, 'KEEP');
$state = $snap($dir);
$bad = [
    'no token' => null,
    'an empty token' => '',
    'a short token' => substr($tok['one'], 0, 63),
    'an upper-case token' => strtoupper($tok['one']),
    'a wrong token' => str_repeat('0', 64),
    'a read token of the task' => $tok['read'],
    'a token of a task on another node' => $tok['remote'],
    'a canceled task' => $tok['canceled'],
    'a finished task' => $tok['finished'],
    'a deploy task' => $tok['deploy'],
    'a custom deploy task' => $tok['customdeploy'],
    'a node that does not take captures' => $tok['off'],
    'a stored hash that matches only when case is folded' => $tok['folded'],
];
foreach ($bad as $label => $token) {
    $a = $ask($token, ['op' => 'put', 'path' => 'x.img', 'offset' => '0'], 'PUT', 'DATA');
    $b = $ask($token, ['op' => 'reset'], 'POST');
    $c = $ask($token, ['op' => 'commit', 'path' => 'keep.img', 'size' => '4', 'sha256' => hash('sha256', 'KEEP')], 'POST');
    $t->check(
        "401 and no write for $label",
        401 === $a['status'] && 401 === $b['status'] && 401 === $c['status'] && $state === $snap($dir)
    );
}
// The same type as a capture may upload.
$tables['tasks'][10]['ttKernelArgs'] = 'type=up imgPartitionType=1';
$r = $put($tok['customdeploy'], 'custom.img', 0, 'DATA');
$t->check('a custom type=up may upload', 200 === $r['status'] && file_exists($dir . '/custom.img.part'));
unlink($dir . '/custom.img.part');
// The token alone names the task: task= is not read. The upload token of
// another task (host 2, whose staging folder does not exist) never reaches
// task 1's folder, whatever task= says.
foreach (['1', '2', '99', '1x', ''] as $task) {
    $a = $ask($tok['other'], ['op' => 'put', 'task' => $task, 'path' => 'x.img', 'offset' => '0'], 'PUT', 'DATA');
    $b = $ask($tok['other'], ['op' => 'reset', 'task' => $task], 'POST');
    $t->check(
        "the upload token of another task, task=$task: its own missing folder (409), no write here",
        409 === $a['status'] && 409 === $b['status'] && $state === $snap($dir)
    );
}
// Node headers and no token are not a credential for an upload.
$r = ContentEndpoint::handle(
    null,
    ['op' => 'put', 'task' => '1', 'path' => 'x.img', 'offset' => '0'],
    ['method' => function () {
        return 'PUT';
    }, 'length' => function () {
        return '4';
    }] + $io,
    ['id' => '5', 'time' => (string)time(), 'mac' => str_repeat('a', 64), 'sig' => 'AAAA', 'addr' => '10.0.0.9']
);
$t->check('401 and no write for a node request', 401 === $r['status'] && $state === $snap($dir));
// The upload token reads nothing.
foreach (['manifest', 'file'] as $op) {
    $r = ContentEndpoint::handle($tok['one'], ['op' => $op, 'imageid' => '10', 'path' => 'd1.img'], $io);
    $t->check("the upload token on op=$op answers 401", 401 === $r['status']);
}
$r = ContentEndpoint::handle($tok['one'], ['kind' => 'snapin', 'task' => '1'], $io);
$t->check('the upload token on a snapin download answers 401', 401 === $r['status']);
// A snapin or node request is never an upload.
$r = ContentEndpoint::handle($tok['read'], ['kind' => 'snapin', 'op' => 'put', 'task' => '1', 'path' => 'x.img', 'offset' => '0'], $io);
$t->check('a snapin credential on op=put answers 401', 401 === $r['status'] && $state === $snap($dir));
$reset($tok['one']);

// --- Shapes ----------------------------------------------------------------
foreach (['../x', 'a/b', 'x.part', '', '.hidden', "x\n", str_repeat('a', 129), 'a b', 'a..b/../c'] as $path) {
    $show = json_encode($path);
    $r = $put($tok['one'], $path, 0, 'DATA');
    $t->check("put path $show answers 400", 400 === $r['status']);
    $r = $commit($tok['one'], $path, 4, hash('sha256', 'DATA'));
    $t->check("commit path $show answers 400", 400 === $r['status']);
}
$t->check('a path of 128 characters is accepted', 200 === $put($tok['one'], str_repeat('a', 128), 0, 'D')['status']);
$t->check('a path with dots, dashes and underscores is accepted', 200 === $put($tok['one'], 'd1p2.img_a-b.001', 0, 'D')['status']);
$t->check('a path with an upper-case .PART is not a .part file and is accepted', 200 === $put($tok['one'], 'x.PART', 0, 'D')['status']);
$reset($tok['one']);
foreach (['abc', '-1', '1.5', '', ' 1', '0x10', '1e3', '9999999999999999'] as $off) {
    $r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img', 'offset' => $off], 'PUT', 'DATA');
    $t->check('put offset ' . json_encode($off) . ' answers 400', 400 === $r['status']);
}
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img'], 'PUT', 'DATA');
$t->check('put with no offset answers 400', 400 === $r['status']);
foreach (['abc', '-1', '', '1.5'] as $size) {
    $r = $commit($tok['one'], 'e.img', $size, hash('sha256', 'DATA'));
    $t->check('commit size ' . json_encode($size) . ' answers 400', 400 === $r['status']);
}
foreach ([strtoupper(hash('sha256', 'a')), substr(hash('sha256', 'a'), 1), hash('sha256', 'a') . '0', '', str_repeat('g', 64)] as $sha) {
    $r = $commit($tok['one'], 'e.img', 1, $sha);
    $t->check('commit sha256 ' . json_encode($sha) . ' answers 400', 400 === $r['status']);
}
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img', 'offset' => '0'], 'PUT', 'DATA', '');
$t->check('put with no Content-Length answers 411', 411 === $r['status'] && !file_exists($dir . '/e.img.part'));
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img', 'offset' => '0'], 'PUT', 'DATA', '33554433');
$t->check('put above 32 MiB answers 413 and writes nothing', 413 === $r['status'] && !file_exists($dir . '/e.img.part'));
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img', 'offset' => '0'], 'PUT', 'DATA', 'abc');
$t->check('put with a Content-Length that is not a number answers 400', 400 === $r['status']);
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'e.img', 'offset' => '0'], 'GET', 'DATA');
$t->check('put with another method answers 405 and writes nothing', 405 === $r['status'] && !file_exists($dir . '/e.img.part'));
$r = $ask($tok['one'], ['op' => 'reset', 'task' => '1'], 'GET');
$t->check('reset with GET answers 405', 405 === $r['status']);

// --- Symlinks and a missing folder ----------------------------------------
file_put_contents($outside . '/target', 'ORIGINAL');
$targetState = $snap($outside);
$all = function (string $label) use ($tok, $put, $commit, $reset, $t, $outside, &$targetState, $snap) {
    $rs = [
        $reset($tok['one']),
        $put($tok['one'], 'a.img', 0, 'DATA'),
        $commit($tok['one'], 'a.img', 4, hash('sha256', 'DATA')),
    ];
    $ok = true;
    foreach ($rs as $r) {
        $ok = $ok && 409 === $r['status'];
    }
    $t->check("409 for every operation with $label", $ok);
    $t->check("the target is unchanged with $label", $targetState === $snap($outside));
};
$real = $store . '/dev-https/001122334455';
rename($real, $real . '.bak');
symlink($outside, $real);
$all('a symlink at dev-https/<mac>');
unlink($real);
rename($real . '.bak', $real);
rename($store . '/dev-https', $store . '/dev-https.bak');
symlink($outside, $store . '/dev-https');
mkdir($outside . '/001122334455');
$targetState = $snap($outside);
$all('a symlink at dev-https');
unlink($store . '/dev-https');
rmdir($outside . '/001122334455');
rename($store . '/dev-https.bak', $store . '/dev-https');
$targetState = $snap($outside);
// A symlink at <name>.part, and at <name>.
symlink($outside . '/target', $dir . '/p.img.part');
$r = $put($tok['one'], 'p.img', 0, 'EVIL');
$t->check('a symlink at <name>.part answers 409 to a put at offset 0', 409 === $r['status'] && $targetState === $snap($outside) && 'ORIGINAL' === file_get_contents($outside . '/target'));
$r = $commit($tok['one'], 'p.img', 4, hash('sha256', 'EVIL'));
$t->check('a symlink at <name>.part answers 409 to a commit', 409 === $r['status'] && 'ORIGINAL' === file_get_contents($outside . '/target') && is_link($dir . '/p.img.part'));
$r = $put($tok['one'], 'p.img', 8, 'EVIL');
$t->check('a symlink at <name>.part answers 409 to a put at another offset', 409 === $r['status'] && 'ORIGINAL' === file_get_contents($outside . '/target'));
unlink($dir . '/p.img.part');
symlink($outside . '/target', $dir . '/q.img');
$r = $put($tok['one'], 'q.img', 0, 'EVIL');
$t->check('a symlink at <name> answers 409 to a put and no .part is made', 409 === $r['status'] && !file_exists($dir . '/q.img.part'));
$put($tok['one'], 'q2.img', 0, 'DATA');
unlink($dir . '/q.img');
symlink($outside . '/target', $dir . '/q2.img');
$r = $commit($tok['one'], 'q2.img', 4, hash('sha256', 'DATA'));
$t->check('a symlink at <name> answers 409 to a commit and the target is unchanged', 409 === $r['status'] && 'ORIGINAL' === file_get_contents($outside . '/target'));
unlink($dir . '/q2.img');
// A folder where a file belongs.
mkdir($dir . '/dirname.img');
$r = $put($tok['one'], 'dirname.img', 0, 'DATA');
$t->check('a folder at <name> answers 409', 409 === $r['status']);
rmdir($dir . '/dirname.img');
$reset($tok['one']);
// The staging folder of the task is missing: no operation creates it.
rename($dir, $dir . '.bak');
foreach ([
    'reset' => $reset($tok['one']),
    'put' => $put($tok['one'], 'a.img', 0, 'DATA'),
    'commit' => $commit($tok['one'], 'a.img', 4, hash('sha256', 'DATA')),
] as $op => $r) {
    $t->check("$op answers 409 when dev-https/<mac> is missing", 409 === $r['status']);
}
$t->check('no operation creates dev-https/<mac>', !file_exists($dir));
rename($dir . '.bak', $dir);
$tables['macs'] = [];
$t->check('a task whose host has no MAC answers 409', 409 === $reset($tok['one'])['status']);
$tables['macs'] = [1 => '00:11:22:33:44:55', 2 => 'aa:bb:cc:dd:ee:ff'];

// --- Two at once -----------------------------------------------------------
$reset($tok['one']);
$nested = null;
$outer = ContentEndpoint::handle(
    $tok['one'],
    ['op' => 'put', 'task' => '1', 'path' => 'c.img', 'offset' => '0'],
    [
        'method' => function () {
            return 'PUT';
        },
        'length' => function () {
            return '5';
        },
        // The reader runs after the outer put holds the lock on the .part.
        'input' => function () use (&$nested, $put, $commit, $tok) {
            $nested = [
                $put($tok['one'], 'c.img', 0, 'EVIL!'),
                $commit($tok['one'], 'c.img', 5, hash('sha256', 'EVIL!')),
            ];
            $f = fopen('php://memory', 'w+b');
            fwrite($f, 'GOOD!');
            rewind($f);
            return $f;
        },
    ] + $io
);
$t->check('the first of two puts at one offset answers 200', 200 === $outer['status']);
$t->check('the second put at that offset answers 409', 409 === $nested[0]['status']);
$t->check('a commit during a put answers 409', 409 === $nested[1]['status']);
$t->check('only the first put wrote, and the .part is intact', 'GOOD!' === file_get_contents($dir . '/c.img.part') && !file_exists($dir . '/c.img'));
$reset($tok['one']);

// --- Short body, failed read -----------------------------------------------
$put($tok['one'], 's.img', 0, 'AAAA');
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 's.img', 'offset' => '4'], 'PUT', 'BB', '10');
$t->check(
    'a body shorter than Content-Length answers 500 and the .part is put back to its size',
    500 === $r['status'] && 'AAAA' === file_get_contents($dir . '/s.img.part')
);
$r = $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 's2.img', 'offset' => '0'], 'PUT', 'BB', '10');
$t->check('a short body at offset 0 answers 500 and deletes the .part', 500 === $r['status'] && !file_exists($dir . '/s2.img.part'));
$reset($tok['one']);
$put($tok['one'], 'k.img', 0, 'KEEP');
$state = $snap($dir);
$boom = ['rows' => function () {
    throw new \RuntimeException('database gone');
}];
foreach ([
    'put' => $ask($tok['one'], ['op' => 'put', 'task' => '1', 'path' => 'k.img', 'offset' => '4'], 'PUT', 'MORE', 'auto', $boom),
    'reset' => $ask($tok['one'], ['op' => 'reset', 'task' => '1'], 'POST', '', 'auto', $boom),
    'commit' => $ask($tok['one'], ['op' => 'commit', 'task' => '1', 'path' => 'k.img', 'size' => '4', 'sha256' => hash('sha256', 'KEEP')], 'POST', '', 'auto', $boom),
] as $op => $r) {
    $t->check("a failed database read answers 500 to $op", 500 === $r['status']);
}
$t->check('nothing is written or removed after a failed read', $state === $snap($dir));

// --- reset removes regular files only --------------------------------------
$reset($tok['one']);
file_put_contents($dir . '/f1.img', 'x');
file_put_contents($dir . '/f2.img.part', 'x');
mkdir($dir . '/sub');
file_put_contents($dir . '/sub/inner', 'x');
symlink($outside . '/target', $dir . '/lnk');
$r = $reset($tok['one']);
$t->check(
    'reset removes every regular file, and leaves a folder and a symlink',
    200 === $r['status'] && !file_exists($dir . '/f1.img') && !file_exists($dir . '/f2.img.part')
    && is_dir($dir . '/sub') && is_link($dir . '/lnk') && 'ORIGINAL' === file_get_contents($outside . '/target')
);
unlink($dir . '/lnk');
unlink($dir . '/sub/inner');
rmdir($dir . '/sub');

// --- A cut-off client: the old worker still has its file open (#4172) -------
// The old worker is a real second process. It waits for the rest of its body
// while a newer boot resets the folder and uploads a file with the same name.
if (!function_exists('pcntl_fork')) {
    echo "NOTE no pcntl: the old worker of a cut-off client is not tested\n";
} else {
    /** Runs $work in a process of its own. Its answer goes to $file. */
    $worker = static function (callable $work, string $file): int {
        $pid = pcntl_fork();
        if (0 === $pid) {
            file_put_contents($file . '.new', json_encode($work()));
            rename($file . '.new', $file);
            // No shutdown function: that would delete the folders of the test.
            posix_kill(getmypid(), SIGKILL);
        }
        return $pid;
    };
    /** Waits up to 20 seconds for something. */
    $until = static function (callable $isTrue): bool {
        for ($end = microtime(true) + 20; microtime(true) < $end; usleep(2000)) {
            clearstatcache();
            if ($isTrue()) {
                return true;
            }
        }
        return false;
    };
    /** The disk blocks of the deleted files that a process still has open. */
    $held = static function (int $pid): ?int {
        clearstatcache();
        $blocks = null;
        foreach ((array)@scandir("/proc/$pid/fd") as $fd) {
            if (false !== strpos((string)@readlink("/proc/$pid/fd/$fd"), 'cut.img.part (deleted)')) {
                $blocks = (int)$blocks + (int)((@stat("/proc/$pid/fd/$fd") ?: [])['blocks'] ?? -1);
            }
        }
        return $blocks;
    };
    $part = $dir . '/cut.img.part';
    $answer = $root . '/worker.json';
    foreach ([
        'its connection ends, first piece' => [0, false],
        'its connection ends, later piece' => [300000, false],
        'the rest of its body comes, first piece' => [0, true],
        'the rest of its body comes, later piece' => [300000, true],
    ] as $what => list($offset, $isWhole)) {
        $reset($tok['one']);
        @unlink($answer);
        if ($offset > 0) {
            $put($tok['one'], 'cut.img', 0, str_repeat('a', $offset));
        }
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $pid = $worker(static function () use ($pair, $ask, $tok, $offset) {
            fclose($pair[0]);
            return $ask($tok['one'], ['op' => 'put', 'path' => 'cut.img', 'offset' => (string)$offset], 'PUT', '', '1000000', [
                'input' => static function () use ($pair) {
                    return $pair[1];
                },
            ]);
        }, $answer);
        fclose($pair[1]);
        fwrite($pair[0], str_repeat('o', 500000));
        $t->check("$what: the old worker wrote a part of its piece", $until(static function () use ($part, $offset): bool {
            return is_file($part) && $offset + 500000 === filesize($part);
        }));
        $r = $reset($tok['one']);
        $t->check(
            "$what: after the reset the old worker holds no disk space, got " . json_encode($held($pid)),
            200 === $r['status'] && 0 === $held($pid) && !file_exists($part)
        );
        $new = $put($tok['one'], 'cut.img', 0, 'NEW BOOT');
        if ($isWhole) {
            @fwrite($pair[0], str_repeat('o', 500000));
        }
        fclose($pair[0]);
        pcntl_waitpid($pid, $status);
        $old = json_decode((string)@file_get_contents($answer), true);
        $t->check(
            "$what: the old worker gets no 200, and the new file stays as it is, got " . ($old['status'] ?? 'nothing'),
            200 === $new['status'] && 409 === ($old['status'] ?? 0) && 'NEW BOOT' === @file_get_contents($part)
        );
        $t->check("$what: the new boot can commit", 200 === $commit($tok['one'], 'cut.img', 8, hash('sha256', 'NEW BOOT'))['status']);
    }
    // An old commit reads a large file (it has no data on the disk) while the
    // newer boot makes its own one.
    $reset($tok['one']);
    @unlink($answer);
    $h = fopen($part, 'xb');
    ftruncate($h, 3 * 1073741824);
    fclose($h);
    $pid = $worker(static function () use ($commit, $tok) {
        return $commit($tok['one'], 'cut.img', 3 * 1073741824, str_repeat('0', 64));
    }, $answer);
    // Only look at the lock. To take it here, also for a moment, can make the
    // commit answer 409 before it reads.
    $t->check('an old commit reads its file', $until(static function () use ($pid): bool {
        foreach ((array)@scandir("/proc/$pid/fdinfo") as $fd) {
            if (false !== strpos((string)@file_get_contents("/proc/$pid/fdinfo/$fd"), 'FLOCK')) {
                return true;
            }
        }
        return false;
    }));
    $reset($tok['one']);
    $put($tok['one'], 'cut.img', 0, 'NEW BOOT');
    pcntl_waitpid($pid, $status);
    $old = json_decode((string)@file_get_contents($answer), true);
    $t->check(
        'an old commit that ends late leaves the new file alone, got ' . ($old['status'] ?? 'nothing'),
        409 === ($old['status'] ?? 0) && 'NEW BOOT' === @file_get_contents($part) && !file_exists($dir . '/cut.img')
    );
    $reset($tok['one']);
}
// A file with a second name somewhere else keeps its data.
file_put_contents($outside . '/twin', 'TWIN');
link($outside . '/twin', $dir . '/twin.img.part');
$r = $reset($tok['one']);
$t->check('reset empties no file that has a second name', 200 === $r['status'] && 'TWIN' === file_get_contents($outside . '/twin') && !file_exists($dir . '/twin.img.part'));

// --- confined() ------------------------------------------------------------
$prefix = $dir . '/';
file_put_contents($dir . '/in.img', 'x');
$h = fopen($dir . '/in.img', 'rb');
$t->check('confined() accepts a handle inside the staging folder', true === ContentEndpoint::confined($h, $prefix, $dir . '/in.img'));
fclose($h);
$h = fopen($outside . '/target', 'rb');
$t->check('confined() refuses a handle outside the staging folder', false === ContentEndpoint::confined($h, $prefix, $outside . '/target'));
fclose($h);
$h = fopen($outside . '/target', 'rb');
unlink($dir . '/in.img');
symlink($outside . '/target', $dir . '/in.img');
$t->check('confined() refuses a path that is now a symlink', false === ContentEndpoint::confined($h, $prefix, $dir . '/in.img'));
fclose($h);
unlink($dir . '/in.img');

$poolRoot = $root . '/pool';
$poolDir = $poolRoot . '/dev-https/001122334455';
mkdir($poolDir, 0777, true);
$tables['tasks'][1]['taskCapturePathID'] = 27;
$checks = [];
$pinned = [
    'capturePool' => static function (int $node, int $pool, bool $check) use ($poolRoot, &$checks): array {
        $checks[] = [$node, $pool, $check];
        return ['path' => $poolRoot, 'ftppath' => $poolRoot, 'uuid' => 'fake-uuid'];
    },
];
$put($tok['one'], 'pinned.img', 0, 'capture', $pinned);
$t->check('upload resolves the task pool on its own node with mount verification',
    [[5, 27, true]] === $checks);
$t->check('pinned upload writes only to the admitted store',
    is_file($poolDir . '/pinned.img.part') && !file_exists($dir . '/pinned.img.part'));
$refused = $put($tok['one'], 'refused.img', 0, 'capture', [
    'capturePool' => static function (): array {
        throw new \RuntimeException('pool unavailable');
    },
]);
$t->check('an unavailable pin fails closed without writing to either store',
    503 === $refused['status']
    && !file_exists($dir . '/refused.img.part') && !file_exists($poolDir . '/refused.img.part'));

$t->finish();
