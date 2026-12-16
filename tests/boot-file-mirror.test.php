<?php
/**
 * The storage-node boot file mirror (#2892, phase 2, slice S4, decisions D11
 * and D12, guard inputs G3).
 *
 * THE RISK. A node serves what it holds, and a client boots it. A mirror that
 * keeps a partial or wrong download, writes through a symlink, follows a name
 * out of the boot directory or touches a signed loader hands clients a bad
 * kernel, or overwrites a file the node must keep. So a file reaches its
 * place only by an atomic rename after its SHA-256 equals the main server's,
 * and only a plain kernel or init name is ever touched.
 *
 * WHAT THIS DRIVES. BootFileMirror::mirror() with a real temporary directory
 * and fake seams for the node records, the wanted list and the download. A
 * child process drives the real AgentReleaseSync::serviceRun() as a node
 * install: it runs the mirror pass, and a main install never does.
 *
 * Usage: php tests/boot-file-mirror.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$mode = $argv[1] ?? '';
if ('main' === $mode || 'node' === $mode) {
    define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
    require __DIR__ . '/lib/fog-test-harness.php';
    $baseDir = (string)tempnam(sys_get_temp_dir(), 'fog-bfm-run-');
    unlink($baseDir);
    mkdir($baseDir, 0700);
    define('FOG_BASE_DIR', $baseDir);
    register_shutdown_function(function () use ($baseDir) {
        @rmdir($baseDir);
    });
    FogTestHarness::boot('boot-file-mirror-' . $mode);
    $db = FogTestHarness::fakeDb();
    $db->responder = function ($sql, $params) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [
                ['settingKey' => 'AGENTRELEASESYNCGLOBALENABLED', 'settingValue' => '1'],
                ['settingKey' => 'FOG_SOFTWARECACHE_NODES', 'settingValue' => '0'],
                ['settingKey' => 'FOG_STORAGENODE_MYSQLUSER', 'settingValue' => 'fogstorage'],
            ];
        }
        return null;
    };
    /**
     * Skips the master election: the fake database has no node records.
     */
    class BfmSync extends \FOG\Service\AgentReleaseSync
    {
        protected function checkIfNodeMaster()
        {
            return [];
        }
    }
    (new BfmSync())->serviceRun();
    $all = implode("\n", $db->log);
    echo json_encode(
        [
            'nodeLookup' => false !== strpos($all, 'nfsGroupMembers'),
            'probeQuery' => false !== strpos($all, 'networkScopes'),
        ]
    ) . "\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('boot-file-mirror');
FogTestHarness::fakeDb();

use FOG\Service\BootFileMirror;

$t = new FogChecks();
$eq = function ($label, $want, $got) use ($t) {
    return $t->check(
        $label . ' [want ' . var_export($want, true)
            . ', got ' . var_export($got, true) . ']',
        $want === $got
    );
};

$root = (string)tempnam(sys_get_temp_dir(), 'fog-bfm-');
unlink($root);
mkdir($root, 0700);
register_shutdown_function(function () use ($root) {
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($root);
});

$bodies = [
    'bzImage' => 'master kernel bytes',
    'init.xz' => 'master init bytes',
];
$sha = function ($body) {
    return hash('sha256', $body);
};
$row = function ($name, $role = 'kernel', $hash = null) use ($bodies, $sha) {
    return [
        'name' => $name,
        'sha' => $hash ?? $sha($bodies[$name] ?? 'x'),
        'role' => $role,
    ];
};
$listing = function ($dir) {
    $out = array_values(array_diff((array)scandir($dir), ['.', '..']));
    sort($out, SORT_STRING);
    return $out;
};

/**
 * A pass over a fresh directory. $files seeds it; $rows is the wanted list;
 * $serve maps a URL's name to the bytes the fake download writes.
 */
$run = function (array $files, array $rows, array $serve = null, array $over = []) use ($root, $bodies) {
    $dir = $root . '/' . bin2hex(random_bytes(4));
    mkdir($dir, 0755);
    foreach ($files as $n => $b) {
        file_put_contents($dir . '/' . $n, $b);
    }
    $serve = $serve ?? $bodies;
    $log = ['fetch' => [], 'say' => []];
    $io = $over + [
        'localNodes' => function () {
            return [['id' => 11]];
        },
        'wanted' => function (array $ids) use ($rows) {
            return $rows;
        },
        'dir' => function () use ($dir) {
            return $dir;
        },
        'baseUrl' => function () {
            return 'http://10.0.0.1/fog/service/ipxe/';
        },
        'fetch' => function ($url, $to) use (&$log, $serve) {
            $log['fetch'][] = $url;
            $name = rawurldecode(basename($url));
            if (!array_key_exists($name, $serve)) {
                throw new \RuntimeException('HTTP 404');
            }
            file_put_contents($to, $serve[$name]);
        },
    ];
    $log['counts'] = BootFileMirror::mirror(
        function ($l) use (&$log) {
            $log['say'][] = $l;
        },
        $io
    );
    $log['dir'] = $dir;
    return $log;
};

// --- A mismatch writes nothing -------------------------------------------
$r = $run(
    ['bzImage' => 'old kernel'],
    [$row('bzImage')],
    ['bzImage' => 'tampered bytes']
);
$eq('mismatch: the old file is kept', 'old kernel', file_get_contents($r['dir'] . '/bzImage'));
$eq('mismatch: no temporary file is left', ['bzImage'], $listing($r['dir']));
$eq('mismatch: counted as failed', [0, 1], [$r['counts']['downloaded'], $r['counts']['failed']]);
$r = $run([], [$row('bzImage')], ['bzImage' => 'tampered bytes']);
$eq('mismatch on a new file: nothing is created', [], $listing($r['dir']));

// --- A match renames into place ------------------------------------------
$r = $run(['bzImage' => 'old kernel'], [$row('bzImage'), $row('init.xz', 'init')]);
$eq('match: the file is replaced', $bodies['bzImage'], file_get_contents($r['dir'] . '/bzImage'));
$eq('match: a missing file is created', $bodies['init.xz'], file_get_contents($r['dir'] . '/init.xz'));
$eq('match: mode 0644', '0644', substr(sprintf('%o', fileperms($r['dir'] . '/bzImage')), -4));
$eq('match: no temporary file is left', ['bzImage', 'init.xz'], $listing($r['dir']));
$eq('match: counted as downloaded', 2, $r['counts']['downloaded']);
$eq('match: downloaded from the main server\'s ipxe path', 'http://10.0.0.1/fog/service/ipxe/bzImage', $r['fetch'][0] ?? '');
$sorted = $r['say'];
$eq('match: one line per mirrored file', 2, count($sorted));

// --- A correct file is not downloaded ------------------------------------
$r = $run(['bzImage' => $bodies['bzImage']], [$row('bzImage')]);
$eq('correct file: no download', [], $r['fetch']);

// --- A file not listed is never touched ----------------------------------
$r = $run(['bzImage' => 'old', 'custom.bin' => 'mine', 'refind_x64.efi' => 'signed'], [$row('bzImage')]);
$eq('unlisted files: untouched', ['mine', 'signed'], [file_get_contents($r['dir'] . '/custom.bin'), file_get_contents($r['dir'] . '/refind_x64.efi')]);
$eq('unlisted files: no delete', ['bzImage', 'custom.bin', 'refind_x64.efi'], $listing($r['dir']));

// --- Refused names and roles ----------------------------------------------
$evil = [
    '../escape',
    'sub/bzImage',
    '/etc/passwd',
    '..',
    '.',
    '',
    "bz\0Image",
    '.hidden',
    'a b',
    str_repeat('a', 300),
];
$rows = [];
foreach ($evil as $n) {
    $rows[] = ['name' => $n, 'sha' => $sha('x'), 'role' => 'kernel'];
}
$serve = [];
$r = $run([], $rows, $serve);
$eq('bad names: nothing fetched, nothing counted', [[], 0], [$r['fetch'], $r['counts']['files']]);
$eq('bad names: nothing written beside or above the directory', [[], false], [$listing($r['dir']), file_exists($r['dir'] . '/../escape')]);
$r = $run(
    [],
    [
        $row('shimx64.efi', 'payload'),
        $row('refind_x64.efi', 'unclassified'),
        $row('memtest.bin', ''),
        ['name' => 'bzImage', 'sha' => 'nothex', 'role' => 'kernel'],
        ['name' => 'init.xz', 'sha' => '', 'role' => 'init'],
    ],
    ['shimx64.efi' => 'x', 'refind_x64.efi' => 'x', 'memtest.bin' => 'x', 'bzImage' => 'x', 'init.xz' => 'x']
);
$eq('other roles and a bad hash: refused, nothing fetched', [[], []], [$r['fetch'], $listing($r['dir'])]);

// --- A symlink at the destination is replaced, never written through -----
$outside = $root . '/outside-target';
file_put_contents($outside, 'outside file');
$dir = $root . '/linkdir';
mkdir($dir, 0755);
symlink($outside, $dir . '/bzImage');
$r = $run(
    [],
    [$row('bzImage')],
    null,
    [
        'dir' => function () use ($dir) {
            return $dir;
        },
    ]
);
$eq('symlink: the target outside is untouched', 'outside file', file_get_contents($outside));
$eq('symlink: the destination is now a regular file with the right bytes', [false, $bodies['bzImage']], [is_link($dir . '/bzImage'), file_get_contents($dir . '/bzImage')]);

// --- Failure paths ---------------------------------------------------------
$r = $run(['bzImage' => 'old'], [$row('bzImage'), $row('init.xz', 'init')], ['init.xz' => $bodies['init.xz']]);
$eq('a 404 for one file: the old file stays, the next file is still done', ['old', $bodies['init.xz']], [file_get_contents($r['dir'] . '/bzImage'), file_get_contents($r['dir'] . '/init.xz')]);
$eq('a 404 for one file: no temporary file left', ['bzImage', 'init.xz'], $listing($r['dir']));
$r = $run([], [$row('bzImage')], null, ['wanted' => function () {
    throw new \RuntimeException('A database read failed');
}]);
$eq('failed read of the wanted list: nothing done, counted failed', [[], 1], [$r['fetch'], $r['counts']['failed']]);
$r = $run([], [$row('bzImage')], null, ['localNodes' => function () {
    throw new \RuntimeException('A database read failed');
}]);
$eq('failed read of the node records: nothing done', [[], 1], [$r['fetch'], $r['counts']['failed']]);
$r = $run([], [$row('bzImage')], null, ['localNodes' => function () {
    return [];
}]);
$eq('no node record on this machine: idle, nothing fetched', [[], 0], [$r['fetch'], $r['counts']['files']]);
$r = $run([], [$row('bzImage')], null, ['dir' => function () use ($root) {
    return $root . '/does-not-exist';
}]);
$eq('an unwritable directory: an idle reason, nothing fetched', [true, []], ['' !== $r['counts']['idle'], $r['fetch']]);

// --- Two mirrors against one directory ------------------------------------
// The second mirror runs inside the first one's download, so both are mid-pass
// on one directory. Each has its own temporary file and renames atomically.
$dir = $root . '/shared';
mkdir($dir, 0755);
$nested = false;
$ioShared = function ($inner) use ($dir, $bodies) {
    return [
        'localNodes' => function () {
            return [['id' => 11]];
        },
        'wanted' => function () use ($bodies) {
            return [
                ['name' => 'bzImage', 'sha' => hash('sha256', $bodies['bzImage']), 'role' => 'kernel'],
            ];
        },
        'dir' => function () use ($dir) {
            return $dir;
        },
        'baseUrl' => function () {
            return 'http://10.0.0.1/fog/service/ipxe/';
        },
        'fetch' => $inner,
    ];
};
$seenTemps = 0;
$second = function ($url, $to) use ($bodies) {
    file_put_contents($to, $bodies['bzImage']);
};
$first = function ($url, $to) use ($ioShared, $second, &$seenTemps, $dir, $bodies) {
    // The other daemon runs to completion while this download is open.
    BootFileMirror::mirror(function () {
    }, $ioShared($second));
    $seenTemps = count(glob($dir . '/.bf*') ?: []);
    file_put_contents($to, $bodies['bzImage']);
};
BootFileMirror::mirror(function () {
}, $ioShared($first));
$eq('two mirrors: this run\'s temp file was never the other\'s', 1, $seenTemps);
$eq('two mirrors: the file is whole and correct', $bodies['bzImage'], file_get_contents($dir . '/bzImage'));
$eq('two mirrors: no temporary file left', ['bzImage'], $listing($dir));

// --- Who asks: a node mirrors, the main server never does ------------------
$seen = [];
foreach (['main', 'node'] as $case) {
    $p = proc_open(
        [PHP_BINARY, __FILE__, $case],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pp
    );
    $out = (string)stream_get_contents($pp[1]);
    stream_get_contents($pp[2]);
    fclose($pp[1]);
    fclose($pp[2]);
    proc_close($p);
    $lines = array_filter(explode("\n", $out), function ($l) {
        return 0 === strpos($l, '{');
    });
    $seen[$case] = json_decode((string)end($lines), true);
}
$eq('node install: the mirror pass ran (it looked up its node records)', true, !empty($seen['node']['nodeLookup']));
$eq('node install: the main server\'s probe never ran', false, $seen['node']['probeQuery'] ?? true);
$eq('main install: the mirror pass never ran (no node lookup)', false, $seen['main']['nodeLookup'] ?? true);

$t->finish();
