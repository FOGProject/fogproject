<?php
/**
 * service/fosscripts.php serves the script store of a storage group.
 *
 * This drives the real FOG\Net\FosScriptsEndpoint::handle() and the real
 * FOG\Util\FosScriptStore against a temp store. Only the group lookup is
 * stubbed (the io seams), so no database is needed. It checks:
 *
 *  - op=scripts for both trees: 200, the listing sorted by path in byte
 *    order, each size and sha256 equal to the file on disk, nested folders
 *    walked, the "dir" name FOS expects;
 *  - a symlink, a FIFO, a directory symlink and a name with a control
 *    character are not listed, with one fault line that names no path;
 *  - the caps: 1000 files, 16 MiB per file, 64 MiB in total answer 413, and
 *    the limits themselves answer 200;
 *  - op=script: 200 with the bytes, and 404 for a path not in the tree,
 *    `../` forms, a symlink component, a directory, a file over the cap;
 *  - the effective group: an associated group that is not primary reads the
 *    primary's set;
 *  - group=0 lists nothing, a group that does not exist is 404, a group in
 *    .import-pending is 503, an unknown tree or op or a bad id is 404;
 *  - the query takes no credential and the endpoint is the only reader.
 *
 * Usage: php tests/fos-scripts-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fos-scripts-endpoint');

use FOG\Net\FosScriptsEndpoint;
use FOG\Util\FosScriptStore;

$t = new FogChecks();

$base = sys_get_temp_dir() . '/fos-scripts-endpoint-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
$rmTree = function (string $p) use (&$rmTree): void {
    if (is_link($p) || (file_exists($p) && !is_dir($p))) {
        @unlink($p);
        return;
    }
    if (!is_dir($p)) {
        return;
    }
    @chmod($p, 0700);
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

$store = $base . '/store';
mkdir($store, 0777, true);
FosScriptStore::useRoot($store);

// Group 1 holds the brief's example set. Group 2 has no files. Group 3 is an
// associated group that is not primary, so it reads group 1's set. Group 9
// does not exist.
$g1 = $store . '/1';
$put($g1 . '/postinit/fog.postinit', str_repeat('p', 312));
$put($g1 . '/postdownload/fog.postdownload', "#!/bin/bash\necho down\n");
$put($g1 . '/postdownload/sub/helper.sh', 'helper');
$put($g1 . '/postdownload/empty', '');
$put($g1 . '/postdownload/Zed', 'upper case sorts first');
$put($g1 . '/postdownload/sub-z', 'after the walk, before sub/');
$put($g1 . '/outside.txt', 'outside the scripts');
symlink('fog.postdownload', $g1 . '/postdownload/link');
symlink('sub', $g1 . '/postdownload/linkdir');
symlink('../../outside.txt', $g1 . '/postdownload/sub/out');
$fifo($g1 . '/postdownload/fifo');
$put($g1 . '/postdownload/bad' . "\x01" . 'name', 'x');
mkdir($store . '/2/postinit', 0777, true);
mkdir($store . '/2/postdownload', 0777, true);
// The import of the upgrade has run.
$done = $store . '/' . FosScriptStore::DONE;
$put($done);

$existing = [1, 2, 3, 4];
$effective = [3 => 1];
$io = [
    'groupExists' => function (int $id) use (&$existing): bool {
        return in_array($id, $existing, true);
    },
    'effective' => function (int $id, string $tree) use (&$effective): int {
        return $effective[$id] ?? $id;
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
$ask = function (array $q) use ($io, $faultLines) {
    $before = count($faultLines());
    $r = FosScriptsEndpoint::handle($q, $io);
    $r['faults'] = array_slice($faultLines(), $before);
    return $r;
};
$entry = function (string $file, string $path) {
    return ['path' => $path, 'size' => filesize($file), 'sha256' => hash_file('sha256', $file)];
};

// 200: the post-init tree.
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '1']);
$t->check(
    '200: tree=postinit lists the group set, size and sha256 from disk',
    200 === $r['status'] && 'application/json' === $r['type']
    && json_encode([
        'dir' => 'postinitscripts',
        'files' => [$entry($g1 . '/postinit/fog.postinit', 'fog.postinit')],
    ], JSON_UNESCAPED_SLASHES) === $r['body']
    && false !== strpos($r['body'], '"size":312')
    && [] === $r['faults']
);
$r = $ask(['tree' => 'postinit', 'group' => '1']);
$t->check('an empty op means scripts', 200 === $r['status'] && 'application/json' === $r['type']);
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '1', 'path' => 'fog.postinit']);
$t->check(
    '200: op=script sends the bytes of fog.postinit',
    200 === $r['status'] && 'application/octet-stream' === $r['type']
    && str_repeat('p', 312) === $r['body']
);

// 200: the post-download tree, with each skipped kind present.
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '1']);
$d = $g1 . '/postdownload';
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
    && false !== strpos($r['faults'][0], 'FOG fosscripts: the postdownload scripts of group 1 hold 5 entries that are not served')
    && false === strpos($r['faults'][0], $store)
    && false === strpos($r['faults'][0], 'link')
    && false === strpos($r['faults'][0], 'fifo')
);

// op=script refusals.
foreach ([
    'a path not in the tree' => 'nope.sh',
    'a parent directory' => '../outside.txt',
    'a parent directory in the middle' => 'sub/../fog.postdownload',
    'a parent directory into the other tree' => '../postinit/fog.postinit',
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
    $r = $ask(['op' => 'script', 'tree' => 'postdownload', 'group' => '1', 'path' => $path]);
    $t->check("op=script 404: $label", 404 === $r['status'] && 'not found' === $r['body']);
}
$r = $ask(['op' => 'script', 'tree' => 'postdownload', 'group' => '1', 'path' => 'sub/helper.sh']);
$t->check('op=script 200: a nested file', 200 === $r['status'] && 'helper' === $r['body']);
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '1', 'path' => '../postdownload/fog.postdownload']);
$t->check('op=script 404: the other tree by a parent path', 404 === $r['status']);

// Unknown tree, op or group id.
foreach (['', 'images', 'dev', 'postinit/', 'POSTINIT'] as $tree) {
    foreach (['scripts', 'script'] as $op) {
        $r = $ask(['op' => $op, 'tree' => $tree, 'group' => '1', 'path' => 'fog.postinit']);
        $t->check("404: tree '$tree' ($op)", 404 === $r['status']);
    }
}
$r = $ask(['op' => 'manifest', 'tree' => 'postinit', 'group' => '1']);
$t->check('404: an unknown op', 404 === $r['status']);
foreach (['', 'x', '-1', '1.5', '01 ', '12345678901', '1;2', '1/../1'] as $g) {
    $r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => $g]);
    $t->check("404: a bad group id '$g'", 404 === $r['status']);
}
$r = $ask(['op' => 'scripts', 'tree' => 'postinit']);
$t->check('404: no group', 404 === $r['status']);

// The group rules.
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '0']);
$t->check(
    'group=0 (no valid node) lists no file',
    200 === $r['status'] && '{"dir":"postinitscripts","files":[]}' === $r['body']
);
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '0', 'path' => 'fog.postinit']);
$t->check('group=0 serves no script', 404 === $r['status']);
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '9']);
$t->check('404: a group that does not exist', 404 === $r['status']);
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '2']);
$t->check(
    '200: an empty set lists no file',
    200 === $r['status'] && '{"dir":"postinitscripts","files":[]}' === $r['body']
);
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '4']);
$t->check(
    '200: a group with no folders lists no file',
    200 === $r['status'] && '{"dir":"postinitscripts","files":[]}' === $r['body']
);
// Before the import of the upgrade has ended, that answer would hide the
// scripts that are still on the share.
unlink($done);
foreach (['scripts', 'script'] as $op) {
    $r = $ask(['op' => $op, 'tree' => 'postinit', 'group' => '4', 'path' => 'fog.postinit']);
    $t->check(
        "503: a group with no folders, before the import has run ($op)",
        503 === $r['status'] && 'unavailable' === $r['body']
    );
}
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '3']);
$t->check('a group that is imported is served before the marker is there', 200 === $r['status']);
FosScriptStore::useRoot($base . '/no-store');
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '4']);
$t->check(
    '200: a server whose store was skipped lists no file',
    200 === $r['status'] && '{"dir":"postinitscripts","files":[]}' === $r['body']
);
FosScriptStore::useRoot($store);
$put($done);
// Group 3 is associated and not primary: it reads group 1's set.
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '3']);
$t->check(
    'an associated group that is not primary reads the primary set',
    200 === $r['status'] && false !== strpos($r['body'], '"path":"fog.postdownload"')
);
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '3', 'path' => 'fog.postinit']);
$t->check(
    'op=script for that group reads the primary set too',
    200 === $r['status'] && str_repeat('p', 312) === $r['body']
);
foreach (['scripts', 'script'] as $op) {
    $bound = ['op' => $op, 'tree' => 'postdownload', 'group' => '3', 'path' => 'fog.postdownload'];
    $r = $ask($bound + ['owner' => '1']);
    $t->check("the $op request accepts the planned script owner", 200 === $r['status']);
    $r = $ask($bound + ['owner' => '3']);
    $t->check("the $op request refuses a different effective owner", 409 === $r['status']);
}
$effective = [];
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '3']);
$t->check(
    'with no primary, group 3 uses its own set (empty here)',
    200 === $r['status'] && '{"dir":"postinitscripts","files":[]}' === $r['body']
);
$effective = [3 => 1];

// 503: a group in .import-pending, by the group that is read.
file_put_contents($store . '/' . FosScriptStore::PENDING, "1\n");
foreach (['scripts', 'script'] as $op) {
    $r = $ask(['op' => $op, 'tree' => 'postinit', 'group' => '1', 'path' => 'fog.postinit']);
    $t->check("503: a pending group ($op)", 503 === $r['status'] && 'unavailable' === $r['body']);
}
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '3']);
$t->check('503: a group whose effective group is pending', 503 === $r['status']);
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '2']);
$t->check('a group that is not pending still answers 200', 200 === $r['status']);
unlink($store . '/' . FosScriptStore::PENDING);

// The caps. At each limit: 200.
$atCap = $store . '/4/postdownload';
for ($i = 0; $i < 999; $i++) {
    $put(sprintf('%s/f%04d', $atCap, $i));
}
$sparse($atCap . '/big', 16777216);
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '4']);
$json = json_decode($r['body'], true);
$t->check(
    '200 at the caps: 1000 files, one of exactly 16 MiB',
    200 === $r['status'] && 1000 === count($json['files'] ?? [])
    && 16777216 === $json['files'][0]['size']
);
$r = $ask(['op' => 'script', 'tree' => 'postdownload', 'group' => '4', 'path' => 'big']);
$t->check('op=script 200: a file of exactly 16 MiB', 200 === $r['status'] && 16777216 === strlen($r['body']));
$put($atCap . '/sub/f1000');
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '4']);
$t->check(
    '413: 1001 files, with a fault line that names the tree',
    413 === $r['status'] && 'too large' === $r['body']
    && 1 === count($r['faults'])
    && false !== strpos($r['faults'][0], 'the postdownload scripts of group 4 are over a cap')
);
$over = $store . '/5/postinit';
$existing[] = 5;
$sparse($over . '/big', 16777217);
$put($over . '/fog.postinit', 'x');
$r = $ask(['op' => 'scripts', 'tree' => 'postinit', 'group' => '5']);
$t->check(
    '413: one file over 16 MiB',
    413 === $r['status'] && 1 === count($r['faults'])
);
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '5', 'path' => 'big']);
$t->check('op=script 404: a file over 16 MiB', 404 === $r['status']);
$total = $store . '/6/postdownload';
$existing[] = 6;
for ($i = 0; $i < 5; $i++) {
    $sparse(sprintf('%s/p%d', $total, $i), 15 * 1048576);
}
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '6']);
$t->check('413: 75 MiB in total', 413 === $r['status'] && 1 === count($r['faults']));

// A folder that is a symlink inside the store is not followed.
$existing[] = 7;
$put($store . '/7real/fog.postdownload', 'x');
mkdir($store . '/7', 0777, true);
symlink('../7real', $store . '/7/postdownload');
$r = $ask(['op' => 'scripts', 'tree' => 'postdownload', 'group' => '7']);
$t->check(
    'a tree folder that is a symlink lists no file',
    200 === $r['status'] && '{"dir":"postdownloadscripts","files":[]}' === $r['body']
);
$r = $ask(['op' => 'script', 'tree' => 'postdownload', 'group' => '7', 'path' => 'fog.postdownload']);
$t->check('op=script 404: a file in a tree folder that is a symlink', 404 === $r['status']);
// A group folder that is a symlink is not followed either.
$existing[] = 8;
symlink('1', $store . '/8');
$r = $ask(['op' => 'script', 'tree' => 'postinit', 'group' => '8', 'path' => 'fog.postinit']);
$t->check('op=script 404: a group folder that is a symlink', 404 === $r['status']);

// 500: the group or its set could not be read (#4530). Not another set, not
// "no such group", and not the 503 that FOS prints as "is not imported".
$unread = [
    'effective' => function (int $id, string $tree): int {
        throw new \RuntimeException('not read');
    },
    'groupExists' => function (int $id): bool {
        throw new \RuntimeException('not read');
    },
];
foreach ($unread as $seam => $fails) {
    foreach (['scripts', 'script'] as $op) {
        try {
            $r = FosScriptsEndpoint::handle(
                ['op' => $op, 'tree' => 'postinit', 'group' => '1', 'path' => 'fog.postinit'],
                [$seam => $fails] + $io
            );
        } catch (\RuntimeException $e) {
            $r = [];
        }
        $t->check(
            "500: a failed read of $seam ($op)",
            ['status' => 500, 'type' => 'text/plain', 'body' => 'unavailable'] === $r
        );
    }
}

// 500: a store that the web user may not open. Its marker and its folders look
// missing, so an imported group would read as not imported.
if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
    echo "SKIP the closed store checks: root may open every folder\n";
} else {
    chmod($store, 0600);
    clearstatcache();
    foreach (['scripts', 'script'] as $op) {
        $r = $ask(['op' => $op, 'tree' => 'postinit', 'group' => '1', 'path' => 'fog.postinit']);
        $t->check(
            "500: a store that the web user may not open, with one fault line that names it ($op)",
            500 === $r['status'] && 'unavailable' === $r['body']
            && 1 === count($r['faults']) && false !== strpos($r['faults'][0], $store)
        );
    }
    chmod($store, 0777);
    clearstatcache();
}

// The entry point takes no credential and reads only the four values.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/fosscripts.php');
$t->check(
    'fosscripts.php reads op, tree, group and path with filter_input',
    false !== strpos($src, "'op' => filter_input(INPUT_GET, 'op')")
    && false !== strpos($src, "'tree' => filter_input(INPUT_GET, 'tree')")
    && false !== strpos($src, "'group' => filter_input(INPUT_GET, 'group')")
    && false !== strpos($src, "'path' => filter_input(INPUT_GET, 'path')")
    && false !== strpos($src, "define('FOG_MACHINE_REQUEST', true)")
);

$t->finish();
