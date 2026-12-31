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
    // Removes the directory and everything the mirror put in it.
    register_shutdown_function(function () use ($baseDir) {
        $sweep = static function (string $dir) use (&$sweep): void {
            foreach ((array)scandir($dir) as $name) {
                if ('.' === $name || '..' === $name) {
                    continue;
                }
                is_dir($dir . '/' . $name) && !is_link($dir . '/' . $name)
                    ? $sweep($dir . '/' . $name)
                    : @unlink($dir . '/' . $name);
            }
            @rmdir($dir);
        };
        $sweep($baseDir);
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
    FogTestHarness::verdict(0);
}

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('boot-file-mirror');
$fakeDb = FogTestHarness::fakeDb();
$fakeDb->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'globalSettings')) {
        return [
            ['settingKey' => 'FOG_WEB_HOST', 'settingValue' => '10.0.0.1'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog'],
        ];
    }
    return null;
};

use FOG\Service\BootFileMirror;

/**
 * An SSH session over a real local directory: the same calls the install makes,
 * with the OpenSSH rule that a rename will not replace a name that is there
 * and switches to make each call fail. Every call is logged.
 */
class BfmFakeSsh
{
    public $log = [];
    public $username;
    public $password;
    public $host;
    public $connectOk = true;
    public $sftpFails = false;
    public $putFails = false;
    public $chmodFails = false;
    public $failRenames = [];
    public $corruptOnRename = false;
    public $renames = 0;
    public $disconnects = 0;
    /** @var int[] the renames that throw, counted as $failRenames */
    public $throwRenames = [];
    /** @var int[] the renames that happen and then throw */
    public $landedRenames = [];
    /** @var int[] the renames that happen and then answer false */
    public $landedFalse = [];
    /** @var string '', 'false', 'throw' or 'lies', for a path with $unlinkOf */
    public $unlinkAs = '';
    public $unlinkOf = '.fogold-';
    public $isGoneThrows = false;
    /** @var bool Whether exists() cannot see any file. */
    public $blind = false;

    public function connect($host = '', $port = 0)
    {
        $this->log[] = 'connect';
        return $this->connectOk;
    }

    public function failureText(string $text): string
    {
        return $text;
    }

    public function sftp()
    {
        $this->log[] = 'sftp';
        if ($this->sftpFails) {
            throw new \Exception('sftp failed');
        }
    }

    public function disconnect()
    {
        $this->disconnects++;
        return true;
    }

    public function put($local, $remote)
    {
        $this->log[] = 'put';
        if ($this->putFails) {
            // A partial file may be left behind.
            file_put_contents($remote, 'partial');
            throw new \Exception('Could not open file');
        }
        copy($local, $remote);
    }

    public function sftp_chmod($path, $mode)
    {
        $this->log[] = 'chmod';
        return !$this->chmodFails && chmod($path, $mode);
    }

    public function sftp_rename($from, $to)
    {
        $this->log[] = 'rename';
        $this->renames++;
        if (in_array($this->renames, $this->throwRenames, true)) {
            throw new \Exception('rename broke');
        }
        if (in_array($this->renames, $this->failRenames, true)) {
            return false;
        }
        if (in_array($this->renames, $this->landedRenames, true)) {
            rename($from, $to);
            throw new \Exception('rename broke');
        }
        if (in_array($this->renames, $this->landedFalse, true)) {
            rename($from, $to);
            return false;
        }
        if (file_exists($to) || is_link($to)) {
            return false;
        }
        if ($this->corruptOnRename && false !== strpos(basename($from), '.bf-')) {
            file_put_contents($from, 'wrong bytes');
        }
        return rename($from, $to);
    }

    public function sftp_lstat($path)
    {
        $this->log[] = 'lstat';
        return (file_exists($path) || is_link($path)) ? ['size' => 1] : false;
    }

    public function exists($path)
    {
        $this->log[] = 'exists';
        return !$this->blind && file_exists($path);
    }

    public function unlinkFile($path)
    {
        $this->log[] = 'unlink';
        if ('' !== $this->unlinkAs && false !== strpos($path, $this->unlinkOf)) {
            if ('throw' === $this->unlinkAs) {
                throw new \Exception('unlink broke');
            }
            if ('lies' === $this->unlinkAs) {
                @unlink($path);
            }
            return false;
        }
        return @unlink($path);
    }

    public function isGone(string $path): bool
    {
        if ($this->isGoneThrows) {
            throw new \Exception('isGone broke');
        }
        clearstatcache(true, $path);
        return !file_exists($path) && !is_link($path);
    }
}

/**
 * A session for the WinPE path: lstat reports the real mode (a symlink is a
 * link), mkdir makes a real directory, and the unlink can be made to fail.
 */
class BfmWinpeSsh extends BfmFakeSsh
{
    public $unlinkFails = false;
    public $unlinkThrows = false;
    /** @var bool Whether the session dropped: no lookup of an upload works. */
    public $dead = false;
    public $mkdirs = [];

    public function sftp_lstat($path)
    {
        $this->log[] = 'lstat';
        if ($this->dead && false !== strpos($path, '.fogupload-')) {
            return false;
        }
        clearstatcache(true, $path);
        $s = @lstat($path);
        return false === $s ? false : ['size' => $s['size'], 'mode' => $s['mode']];
    }

    public function sftp_mkdir($dir, $mode = 0777, $recursive = false)
    {
        $this->log[] = 'mkdir';
        $this->mkdirs[] = $dir;
        $ok = @mkdir($dir);
        $ok && chmod($dir, $mode);
        return $ok;
    }

    public function unlinkFile($path)
    {
        $this->log[] = 'unlink';
        if ($this->unlinkThrows) {
            throw new \Exception('unlink broke');
        }
        return !$this->unlinkFails && !$this->dead && @unlink($path);
    }
}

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
// A pin of the right shape, the one the fake main server "holds".
$PIN = base64_encode(hash('sha256', 'main server key', true));
$pinSeam = function () use ($PIN) {
    return $PIN;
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
$run = function (array $files, array $rows, ?array $serve = null, array $over = []) use ($root, $bodies, $pinSeam) {
    $dir = $root . '/' . bin2hex(random_bytes(4));
    mkdir($dir, 0755);
    foreach ($files as $n => $b) {
        file_put_contents($dir . '/' . $n, $b);
    }
    $serve = $serve ?? $bodies;
    $log = ['fetch' => [], 'say' => [], 'install' => [], 'open' => 0, 'close' => 0, 'tmps' => []];
    $io = $over + [
        'pin' => $pinSeam,
        'open' => function (array $node) use (&$log) {
            $log['open']++;
        },
        'close' => function () use (&$log) {
            $log['close']++;
        },
        // The fake SFTP install: records what it was given, then puts the file
        // at the destination by rename, as the SFTP rename does.
        'install' => function ($local, $dest) use (&$log, $dir) {
            $log['install'][] = [
                'local' => $local,
                'dest' => $dest,
                'mode' => substr(sprintf('%o', fileperms($local)), -4),
                'localDir' => dirname($local),
                'body' => file_get_contents($local),
            ];
            $t = $dir . '/.bf-' . bin2hex(random_bytes(4));
            copy($local, $t);
            chmod($t, 0644);
            rename($t, $dest);
        },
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
            $log['tmps'][] = $to;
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
$eq('a missing directory: an idle reason, nothing fetched', [true, []], ['' !== $r['counts']['idle'], $r['fetch']]);

// --- The SFTP install step -------------------------------------------------
$r = $run(['bzImage' => 'old kernel'], [$row('bzImage')]);
$ins = $r['install'][0] ?? [];
$eq(
    'install: gets the verified bytes and the final path',
    [1, $bodies['bzImage'], $r['dir'] . '/bzImage'],
    [count($r['install']), $ins['body'] ?? null, $ins['dest'] ?? null]
);
$eq(
    'install: the local file is private (0600) and outside the boot directory',
    ['0600', true],
    [$ins['mode'] ?? '', ($ins['localDir'] ?? '') !== $r['dir']]
);
$eq('install: the session opens once and closes once', [1, 1], [$r['open'], $r['close']]);
$eq(
    'install: the local temp file is gone after a good pass',
    false,
    file_exists($r['tmps'][0])
);
$r = $run(['bzImage' => 'old kernel'], [$row('bzImage')], ['bzImage' => 'tampered bytes']);
$eq(
    'hash mismatch: install is never called, the temp file is gone',
    [[], false],
    [$r['install'], file_exists($r['tmps'][0])]
);
$r = $run(['bzImage' => 'old kernel'], [$row('bzImage')], null, [
    'install' => function ($local, $dest) {
        throw new \RuntimeException('sftp put failed');
    },
]);
$eq(
    'install failure: the old file stays, failed, logged, temp file gone',
    ['old kernel', 0, 1, true, false],
    [
        file_get_contents($r['dir'] . '/bzImage'),
        $r['counts']['downloaded'],
        $r['counts']['failed'],
        false !== strpos(implode("\n", $r['say']), 'sftp put failed'),
        file_exists($r['tmps'][0]),
    ]
);
$eq('install failure: the session is still closed', 1, $r['close']);
$r = $run(['bzImage' => 'old kernel'], [$row('bzImage')], null, [
    'install' => function ($local, $dest) {
        // Reports success but leaves other bytes in the final file.
        file_put_contents($dest, 'wrong bytes');
    },
]);
$eq(
    'post-install hash mismatch: counted failed, not downloaded, temp file gone',
    [0, 1, false],
    [$r['counts']['downloaded'], $r['counts']['failed'], file_exists($r['tmps'][0])]
);
$r = $run([], [$row('bzImage'), $row('init.xz', 'init')], null, [
    'open' => function (array $node) {
        throw new \RuntimeException('Unable to connect to ssh');
    },
]);
$eq(
    'SSH connect failure: one idle reason, nothing fetched, installed or counted failed',
    [true, [], [], 0, 0],
    ['' !== $r['counts']['idle'], $r['fetch'], $r['install'], $r['counts']['failed'], $r['close']]
);
$eq(
    'SSH connect failure: no temp file left, nothing in the directory',
    [[], false],
    [$listing($r['dir']), file_exists($r['tmps'][0] ?? '/nonexistent')]
);
$r = $run(['bzImage' => $bodies['bzImage']], [$row('bzImage')], null, [
    'open' => function (array $node) {
        throw new \RuntimeException('no ssh');
    },
]);
$eq('a correct file needs no SSH session', ['', []], [$r['counts']['idle'], $r['fetch']]);

// --- The real install over a fake SSH session ------------------------------
// Only the SSH calls are fake: the pass, the default install seam, the verify
// callback and the default open seam are the real ones.
$direct = function (array $files, array $rows, $ssh, array $over = []) use ($root, $bodies, $pinSeam) {
    $dir = $root . '/' . bin2hex(random_bytes(4));
    mkdir($dir, 0755);
    foreach ($files as $n => $b) {
        file_put_contents($dir . '/' . $n, $b);
    }
    $log = ['fetch' => [], 'say' => []];
    $io = $over + [
        'pin' => $pinSeam,
        'newSsh' => function () use ($ssh) {
            return $ssh;
        },
        'localNodes' => function () {
            return [['id' => 11, 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.2', 'port' => 22]];
        },
        'wanted' => function () use ($rows) {
            return $rows;
        },
        'dir' => function () use ($dir) {
            return $dir;
        },
        'baseUrl' => function () {
            return 'https://10.0.0.1/fog/service/ipxe/';
        },
        'fetch' => function ($url, $to) use (&$log, $bodies) {
            $log['fetch'][] = $url;
            file_put_contents($to, $bodies[rawurldecode(basename($url))] ?? 'x');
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

$ssh = new BfmFakeSsh();
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], $ssh);
$eq(
    'install over a rename that refuses to replace: the old file moves aside, the new moves in, the aside goes',
    [$bodies['bzImage'], ['bzImage'], 1, 1],
    [file_get_contents($r['dir'] . '/bzImage'), $listing($r['dir']), $r['counts']['downloaded'], $ssh->disconnects]
);
$eq(
    'install: the new file has mode 0644',
    '0644',
    substr(sprintf('%o', fileperms($r['dir'] . '/bzImage')), -4)
);
$ssh = new BfmFakeSsh();
$r = $direct([], [$row('bzImage')], $ssh);
$eq('install of a new name: a plain rename, no aside', [$bodies['bzImage'], ['bzImage'], 0], [file_get_contents($r['dir'] . '/bzImage'), $listing($r['dir']), (int)in_array('lstat', $ssh->log, true)]);

// The second rename fails: the old file comes back and the temp file goes.
$ssh = new BfmFakeSsh();
$ssh->failRenames = [3];
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], $ssh);
$eq(
    'second rename fails: the old file is restored, the temp file is gone, failed',
    ['old kernel', ['bzImage'], 1, 0],
    [file_get_contents($r['dir'] . '/bzImage'), $listing($r['dir']), $r['counts']['failed'], $r['counts']['downloaded']]
);

// The put fails with a partial temp file left: it is removed, the final name is untouched.
$ssh = new BfmFakeSsh();
$ssh->putFails = true;
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], $ssh);
$eq(
    'put fails: the partial temp file is removed, the final file is untouched',
    ['old kernel', ['bzImage']],
    [file_get_contents($r['dir'] . '/bzImage'), $listing($r['dir'])]
);

// chmod fails: handled as a failure, the temp file is removed.
$ssh = new BfmFakeSsh();
$ssh->chmodFails = true;
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage'), $row('init.xz', 'init')], $ssh);
$eq(
    'chmod fails: that file fails, the next is tried, no temp file stays, the old file is untouched',
    ['old kernel', 2, 0, ['bzImage']],
    [
        file_get_contents($r['dir'] . '/bzImage'),
        $r['counts']['failed'],
        $r['counts']['downloaded'],
        $listing($r['dir']),
    ]
);

// D: the installed bytes fail the re-hash.
$ssh = new BfmFakeSsh();
$ssh->corruptOnRename = true;
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], $ssh);
$eq(
    're-hash mismatch over an old file: the old file is back, nothing else stays',
    ['old kernel', ['bzImage'], 1, 0],
    [file_get_contents($r['dir'] . '/bzImage'), $listing($r['dir']), $r['counts']['failed'], $r['counts']['downloaded']]
);
$ssh = new BfmFakeSsh();
$ssh->corruptOnRename = true;
$r = $direct([], [$row('bzImage')], $ssh);
$eq(
    're-hash mismatch with no old file: the wrong file is removed',
    [[], 1],
    [$listing($r['dir']), $r['counts']['failed']]
);

// The old file and the failures around it (#4503). The renames of an install
// over a server that will not replace a name: 1 refused, 2 aside, 3 move in,
// 4 back. Each case: what breaks, whether the check of the bytes passes, the
// error (null for success), the content at the name (null for no file), whether
// the old file stays aside, and the cause in the line (null for no line).
$put = ['failRenames' => [3, 4]];
/** @var array<string, array{0: array<string, mixed>, 1: bool, 2: ?string, 3: ?string, 4: bool, 5: ?string}> $swaps */
$swaps = [
    'the rename back answers false' => [$put, true, 'Cannot write', null, true, 'the rename answered false'],
    'the rename back throws' => [['failRenames' => [3], 'throwRenames' => [4]], true, 'Cannot write', null, true, 'rename broke'],
    'the move in throws' => [['throwRenames' => [3]], true, 'rename broke', 'old', false, null],
    'the move in throws, the rename back fails' => [
        ['throwRenames' => [3], 'failRenames' => [4]], true, 'rename broke', null, true, 'the rename answered false'
    ],
    'the move in lands and throws' => [['landedRenames' => [3]], true, 'rename broke', 'new', true, 'a file is there'],
    'the move in throws, isGone() throws' => [
        ['throwRenames' => [3], 'isGoneThrows' => true], true, 'rename broke', null, true, 'FOG cannot tell'
    ],
    'the move aside lands and answers false' => [['landedFalse' => [2]], true, 'Cannot write', 'old', false, null],
    'the move aside lands and throws' => [['landedRenames' => [2]], true, 'rename broke', 'old', false, null],
    'the move aside lands, the rename back fails' => [
        ['landedFalse' => [2], 'failRenames' => [3]], true, 'Cannot write', null, true, 'the rename answered false'
    ],
    'the move aside fails, nothing moved' => [['failRenames' => [2]], true, 'Cannot write', 'old', false, null],
    'the old file cannot be removed' => [['unlinkAs' => 'false'], true, null, 'new', true, 'the removal answered false'],
    'the removal of the old file throws' => [['unlinkAs' => 'throw'], true, null, 'new', true, 'unlink broke'],
    'the removal answers false for a file it removed' => [['unlinkAs' => 'lies'], true, null, 'new', false, null],
    'wrong bytes, the rename back answers false' => [
        ['failRenames' => [4]], false, 'does not match', null, true, 'the rename answered false'
    ],
    'wrong bytes, the removal of them throws' => [
        ['unlinkAs' => 'throw', 'unlinkOf' => 'bzImage'], false, 'does not match', 'new', true, 'the rename answered false'
    ],
];
foreach ($swaps as $how => list($breaks, $good, $wantError, $atName, $aside, $cause)) {
    $dir = $root . '/swap-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    file_put_contents($dir . '/bzImage', 'old');
    file_put_contents($dir . '.new', 'new');
    $ssh = new BfmFakeSsh();
    $ssh->host = '10.0.0.9';
    $ssh->password = 'sup-secret-pass';
    foreach ($breaks as $key => $value) {
        $ssh->$key = $value;
    }
    $error = null;
    $lines = FogTestHarness::errorLogOf(static function () use ($ssh, $dir, $good, &$error) {
        try {
            BootFileMirror::installFile($ssh, $dir . '.new', $dir . '/bzImage', static function () use ($good): bool {
                return $good;
            });
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
    });
    $lines = array_values(preg_grep('/boot file/', $lines));
    $left = glob($dir . '/bzImage.fogold-*');
    $case = "old file: $how";
    $t->check(
        "$case: " . (null === $wantError ? 'success' : "the error says '$wantError'") . " [$error]",
        null === $wantError ? null === $error : false !== strpos((string)$error, $wantError)
    );
    clearstatcache();
    $eq("$case: at the name", $atName, is_file($dir . '/bzImage') ? file_get_contents($dir . '/bzImage') : null);
    $eq("$case: the old file stays aside", $aside, 1 === count($left) && 'old' === file_get_contents($left[0]));
    $t->check(
        "$case: " . (null === $cause ? 'no line' : 'one line names the node, the path and the cause') . ' [' . implode(' | ', $lines) . ']',
        null === $cause ? [] === $lines : 1 === count($lines)
            && false !== strpos($lines[0], '10.0.0.9')
            && (!$left || false !== strpos($lines[0], $left[0]))
            && false !== strpos($lines[0], $cause)
            && false === strpos($lines[0], 'sup-secret-pass')
            && false === strpos($lines[0], '://')
    );
}

// The temporary .bf- file of a failed install (#4503): one line when it stays,
// and the first error reaches the caller.
foreach (
    [
        'it is removed' => ['', null],
        'the removal answers false' => ['false', 'the removal answered false'],
        'the removal throws' => ['throw', 'unlink broke'],
    ] as $how => list($as, $cause)
) {
    $dir = $root . '/tmp-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    file_put_contents($dir . '.new', 'new');
    $ssh = new BfmFakeSsh();
    $ssh->host = '10.0.0.9';
    $ssh->chmodFails = true;
    $ssh->unlinkAs = $as;
    $ssh->unlinkOf = '.bf-';
    $error = null;
    $lines = FogTestHarness::errorLogOf(static function () use ($ssh, $dir, &$error) {
        try {
            BootFileMirror::installFile($ssh, $dir . '.new', $dir . '/bzImage', static function (): bool {
                return true;
            });
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }
    });
    $lines = array_values(preg_grep('/boot file/', $lines));
    $left = glob($dir . '/.bf-*');
    $t->check("temporary file, $how: the first error [$error]", false !== strpos((string)$error, 'Cannot write'));
    $t->check(
        "temporary file, $how: " . (null === $cause ? 'no line' : 'one line names the node, the path and the cause') . ' [' . implode(' | ', $lines) . ']',
        null === $cause ? [] === $lines && [] === $left : 1 === count($lines) && 1 === count($left)
            && false !== strpos($lines[0], '10.0.0.9')
            && false !== strpos($lines[0], $left[0])
            && false !== strpos($lines[0], $cause)
    );
}

// A line says "remains" only when the node shows the file, else "can remain"
// (#4503).
$leftOver = [
    'the temporary file' => [['chmodFails' => true, 'unlinkAs' => 'false', 'unlinkOf' => '.bf-'], '.bf-*'],
    'the replaced file' => [['unlinkAs' => 'false'], 'bzImage.fogold-*'],
    'the file not put back' => [['failRenames' => [3, 4]], 'bzImage.fogold-*'],
];
foreach ($leftOver as $which => list($breaks, $pattern)) {
    foreach (['it remains at ' => false, 'it can remain at ' => true] as $words => $blind) {
        $dir = $root . '/word-' . bin2hex(random_bytes(4));
        mkdir($dir, 0700);
        file_put_contents($dir . '/bzImage', 'old');
        file_put_contents($dir . '.new', 'new');
        $ssh = new BfmFakeSsh();
        $ssh->blind = $blind;
        $ssh->isGoneThrows = $blind;
        foreach ($breaks as $key => $value) {
            $ssh->$key = $value;
        }
        $lines = FogTestHarness::errorLogOf(static function () use ($ssh, $dir) {
            try {
                BootFileMirror::installFile($ssh, $dir . '.new', $dir . '/bzImage', static function (): bool {
                    return true;
                });
            } catch (\Throwable $e) {
                // The line is what this case reads.
            }
        });
        $lines = array_values(preg_grep('/boot file/', $lines));
        $left = glob($dir . '/' . $pattern);
        $t->check(
            "boot file, $which: '" . trim($words) . "' [" . implode(' | ', $lines) . ']',
            1 === count($lines) && 1 === count($left) && false !== strpos($lines[0], $words . $left[0])
        );
    }
}

// E: the storage account cannot create files in the directory.
$ssh = new BfmFakeSsh();
$ssh->putFails = true;
$r = $direct([], [$row('bzImage'), $row('init.xz', 'init'), $row('x.bin', 'init')], $ssh, [
    'wanted' => function () use ($row, $bodies) {
        $bodies['x.bin'] = 'x';
        return [$row('bzImage'), $row('init.xz', 'init'), ['name' => 'x.bin', 'sha' => hash('sha256', 'x'), 'role' => 'init']];
    },
]);
$eq(
    'an unwritable directory for the storage account: the first put idles the pass, one try, no failures counted, nothing logged per file',
    [true, 1, 0, [], 1],
    [
        '' !== $r['counts']['idle'],
        count(array_filter($ssh->log, function ($l) {
            return 'put' === $l;
        })),
        $r['counts']['failed'],
        $r['say'],
        $ssh->disconnects,
    ]
);

// A dangling symlink at the destination is replaced.
$ssh = new BfmFakeSsh();
$dangling = $root . '/dangle';
mkdir($dangling, 0755);
symlink($root . '/nowhere-at-all', $dangling . '/bzImage');
$r = $direct([], [$row('bzImage')], $ssh, [
    'dir' => function () use ($dangling) {
        return $dangling;
    },
]);
$eq(
    'a dangling symlink at the destination: replaced by the real file, the link is gone, no aside left',
    [false, $bodies['bzImage'], ['bzImage'], false],
    [is_link($dangling . '/bzImage'), file_get_contents($dangling . '/bzImage'), $listing($dangling), file_exists($root . '/nowhere-at-all')]
);

// C: a session that connects and then fails to open SFTP is closed, and the
// next pass opens a fresh one.
$made = [];
$factory = function () use (&$made) {
    $s = new BfmFakeSsh();
    $s->sftpFails = 0 === count($made);
    $made[] = $s;
    return $s;
};
$over = ['newSsh' => $factory];
$r1 = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], null, $over);
$eq(
    'sftp fails after connect: the session is closed, the pass idles, nothing fetched',
    [1, 1, true, []],
    [count($made), $made[0]->disconnects, '' !== $r1['counts']['idle'], $r1['fetch']]
);
$r2 = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], null, $over);
$eq(
    'the next pass opens a fresh session and installs',
    [2, true, 1, 1, $bodies['bzImage']],
    [count($made), $made[0] !== $made[1], $r2['counts']['downloaded'], $made[1]->disconnects, file_get_contents($r2['dir'] . '/bzImage')]
);
$s = new BfmFakeSsh();
$s->connectOk = false;
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], $s);
$eq('connect fails: idle, no disconnect needed, nothing fetched', [true, []], ['' !== $r['counts']['idle'], $r['fetch']]);

// A: the default fetch is https, to the master's own ipxe path, verified
// against the published root, and follows no redirect.
// No baseUrl seam: the default builds the URL from FOG_WEB_HOST and FOG_WEB_ROOT.
$urls = [];
$dirA = $root . '/urlcheck';
mkdir($dirA, 0755);
BootFileMirror::mirror(
    function () {
    },
    [
        'pin' => $pinSeam,
        'newSsh' => function () {
            return new BfmFakeSsh();
        },
        'localNodes' => function () {
            return [['id' => 11, 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.2', 'port' => 22]];
        },
        'wanted' => function () use ($row) {
            return [$row('bzImage') + ['size' => 19]];
        },
        'dir' => function () use ($dirA) {
            return $dirA;
        },
        'fetch' => function ($url, $to, $pin = '', $size = 0) use (&$urls, &$fetchArgs, $bodies) {
            $urls[] = $url;
            $fetchArgs = [$pin, $size];
            file_put_contents($to, $bodies['bzImage']);
        },
    ]
);
$eq('the default download URL is https://<FOG_WEB_HOST>/<root>/service/ipxe/<name>', ['https://10.0.0.1/fog/service/ipxe/bzImage'], $urls);
$eq('the pin and the expected size reach the download', [$PIN, 19], $fetchArgs);
$opts = BootFileMirror::curlOptions($PIN, 19);
$eq(
    'download options: https only, the key pinned, no CA, no redirect, size limit',
    [CURLPROTO_HTTPS, 'sha256//' . $PIN, false, 0, false, false, false, 20],
    [
        $opts[CURLOPT_PROTOCOLS],
        $opts[CURLOPT_PINNEDPUBLICKEY],
        $opts[CURLOPT_SSL_VERIFYPEER],
        $opts[CURLOPT_SSL_VERIFYHOST],
        isset($opts[CURLOPT_CAINFO]),
        isset($opts[CURLOPT_CAPATH]),
        $opts[CURLOPT_FOLLOWLOCATION],
        $opts[CURLOPT_MAXFILESIZE],
    ]
);
$eq('no known size: no size limit', false, isset(BootFileMirror::curlOptions($PIN)[CURLOPT_MAXFILESIZE]));

// The pin comes from the storage node rows at the main server's address.
$nodeRows = function (array $pins) {
    return ['nodePins' => function () use ($pins) {
        return $pins;
    }];
};
$seamsFor = function (array $pins) use ($nodeRows) {
    return $nodeRows($pins) + [
        'isLocal' => function () {
            return false;
        },
        'localPin' => function () {
            return '';
        },
    ];
};
$other = base64_encode(hash('sha256', 'another key', true));
$eq('one stored pin: that pin', $PIN, BootFileMirror::masterPin('10.0.0.1', $seamsFor([$PIN, $PIN])));
$eq('two distinct pins: none', '', BootFileMirror::masterPin('10.0.0.1', $seamsFor([$PIN, $other])));
$eq('no row: none', '', BootFileMirror::masterPin('10.0.0.1', $seamsFor([])));
$eq('a stored value that is not a pin: none', '', BootFileMirror::masterPin('10.0.0.1', $seamsFor(['not a pin'])));
$eq('a host name, not an address: none', '', BootFileMirror::masterPin('fog.example.com', $seamsFor([$PIN])));

// No pin: the pass idles once with a reason and downloads nothing.
$noPin = function () {
    return '';
};
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage'), $row('init.xz', 'init')], new BfmFakeSsh(), ['pin' => $noPin]);
$eq(
    'no pin for the main server: one idle reason, nothing fetched, nothing changed',
    [true, [], 'old kernel', 0],
    ['' !== $r['counts']['idle'], $r['fetch'], file_get_contents($r['dir'] . '/bzImage'), $r['counts']['downloaded']]
);
$r = $direct(['bzImage' => 'old kernel'], [$row('bzImage')], new BfmFakeSsh(), [
    'pin' => function () {
        return 'not a pin';
    },
]);
$eq('a pin of the wrong shape: idle, nothing fetched', [true, []], ['' !== $r['counts']['idle'], $r['fetch']]);

// --- Two mirrors against one directory ------------------------------------
// The second mirror runs inside the first one's download, so both are mid-pass
// on one directory. Each has its own temporary file and renames atomically.
$dir = $root . '/shared';
mkdir($dir, 0755);
$nested = false;
$ioShared = function ($inner) use ($dir, $bodies, $pinSeam) {
    return [
        'pin' => $pinSeam,
        'open' => function (array $node) {
        },
        'close' => function () {
        },
        'install' => function ($local, $dest) use ($dir) {
            $t = $dir . '/.bf-' . bin2hex(random_bytes(4));
            copy($local, $t);
            chmod($t, 0644);
            rename($t, $dest);
        },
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
$otherTemps = [];
$second = function ($url, $to) use ($bodies) {
    $GLOBALS['otherTemps'][] = $to;
    file_put_contents($to, $bodies['bzImage']);
};
$first = function ($url, $to) use ($ioShared, $second, &$seenTemps, $bodies) {
    // The other daemon runs to completion while this download is open.
    BootFileMirror::mirror(function () {
    }, $ioShared($second));
    // The other daemon's own temp file is gone; this one's is still here and
    // is a different path.
    $seenTemps = (int)(is_file($to) && !in_array($to, $GLOBALS['otherTemps'], true));
    file_put_contents($to, $bodies['bzImage']);
};
BootFileMirror::mirror(function () {
}, $ioShared($first));
$eq('two mirrors: this run\'s temp file was never the other\'s', 1, $seenTemps);
$eq('two mirrors: the file is whole and correct', $bodies['bzImage'], file_get_contents($dir . '/bzImage'));
$eq('two mirrors: no temporary file left', ['bzImage'], $listing($dir));

// --- WinPE media on a node (#2914, E2) -----------------------------------------
// Only the SSH session, the download, the free space and the database are fake.
// The pass, _swapIn(), the directory checks and WinpeStore::path() are real.
use FOG\Util\WinpeStore;

$wpBodies = ['bcd' => 'regf-bcd-bytes', 'sdi' => '$SDI0001-bytes', 'wim' => "MSWIM\0\0\0-wim-bytes"];
$wpRow = function (int $id, string $key, ?string $body = null, string $role = 'winpe') use ($wpBodies, $sha) {
    return [
        'name' => 'winpe/' . $id . '/' . WinpeStore::FILENAMES[$key],
        'sha' => $sha($body ?? $wpBodies[$key]),
        'role' => $role,
        'size' => strlen($body ?? $wpBodies[$key]),
    ];
};
$wpAll = function (int $id) use ($wpRow) {
    return [$wpRow($id, 'bcd'), $wpRow($id, 'sdi'), $wpRow($id, 'wim')];
};
/**
 * $prep($base) builds the node's folder; $serve maps a URL path to bytes.
 */
$wp = function (callable $prep, array $rows, $ssh = null, ?array $serve = null, array $over = []) use ($root, $wpBodies, $pinSeam) {
    $base = $root . '/wp' . bin2hex(random_bytes(4));
    mkdir($base, 0755);
    $prep($base);
    $ssh = $ssh ?? new BfmWinpeSsh();
    $serve = $serve ?? [
        'winpe/1/bcd' => $wpBodies['bcd'],
        'winpe/1/boot.sdi' => $wpBodies['sdi'],
        'winpe/1/boot.wim' => $wpBodies['wim'],
    ];
    $log = ['fetch' => [], 'to' => [], 'say' => [], 'ssh' => $ssh, 'base' => $base];
    $io = $over + [
        'pin' => $pinSeam,
        'newSsh' => function () use ($ssh) {
            return $ssh;
        },
        'localNodes' => function () {
            return [['id' => 11, 'user' => 'u', 'pass' => 'p', 'ip' => '10.0.0.2', 'port' => 22]];
        },
        'wanted' => function () use ($rows) {
            return $rows;
        },
        'dir' => function () use ($base) {
            return $base;
        },
        'winpeBase' => function () use ($base) {
            return $base;
        },
        'baseUrl' => function () {
            return 'https://10.0.0.1/fog/service/ipxe/';
        },
        'stageUrl' => function ($s, $path) {
            return $path;
        },
        'freeSpace' => function () {
            return 1.0e15;
        },
        'fetch' => function ($url, $to) use (&$log, $serve) {
            $log['fetch'][] = $url;
            $log['to'][] = $to;
            $key = substr($url, strlen('https://10.0.0.1/fog/service/ipxe/'));
            if (!array_key_exists($key, $serve)) {
                throw new \RuntimeException('HTTP 404');
            }
            file_put_contents($to, $serve[$key]);
        },
    ];
    $log['counts'] = BootFileMirror::mirror(
        function ($l) use (&$log) {
            $log['say'][] = $l;
        },
        $io
    );
    return $log;
};
$mkWinpe = function ($base) {
    mkdir($base . '/winpe', 0755);
};
$sayAll = function ($r) {
    return implode("\n", $r['say']);
};

// A new media: the folder is made 0755, each file goes to WinpeStore::path().
$r = $wp($mkWinpe, $wpAll(1));
$b = $r['base'];
$eq(
    'winpe: the three files land exactly at WinpeStore::path()',
    [$wpBodies['bcd'], $wpBodies['sdi'], $wpBodies['wim']],
    [
        file_get_contents(WinpeStore::path($b, 1, 'bcd')),
        file_get_contents(WinpeStore::path($b, 1, 'sdi')),
        file_get_contents(WinpeStore::path($b, 1, 'wim')),
    ]
);
$eq('winpe: nothing else is in the media folder', ['bcd', 'boot.sdi', 'boot.wim'], $listing($b . '/winpe/1'));
$eq('winpe: the missing <id> folder was made once, mode 0755', [[$b . '/winpe/1'], '0755'], [$r['ssh']->mkdirs, substr(sprintf('%o', fileperms($b . '/winpe/1')), -4)]);
$eq('winpe: the files are mode 0644', '0644', substr(sprintf('%o', fileperms(WinpeStore::path($b, 1, 'wim'))), -4));
$eq('winpe: the slash in the URL is kept, not %2F', 'https://10.0.0.1/fog/service/ipxe/winpe/1/boot.wim', $r['fetch'][2] ?? '');
$eq('winpe: counted as downloaded', [3, 0], [$r['counts']['downloaded'], $r['counts']['failed']]);
$stageOk = true;
foreach ($r['to'] as $to) {
    $stageOk = $stageOk && 0 === strpos($to, $b . '/winpe/1/') && 1 === preg_match('/\.fogupload-[0-9a-f]{12}$/', $to);
}
$eq('winpe: the download is staged in the target folder as <file>.fogupload-<12 hex>, not /tmp', true, $stageOk);

// A correct copy is not downloaded again; the rehash is the proof.
$r = $wp(function ($base) use ($wpBodies) {
    mkdir($base . '/winpe/1', 0755, true);
    file_put_contents($base . '/winpe/1/bcd', $wpBodies['bcd']);
}, [$wpRow(1, 'bcd')]);
$eq('winpe: a correct copy needs no download', [], $r['fetch']);

// A stale copy after a media edit is replaced; no aside file stays.
$r = $wp(function ($base) {
    mkdir($base . '/winpe/1', 0755, true);
    file_put_contents($base . '/winpe/1/boot.wim', 'old wim');
}, [$wpRow(1, 'wim', 'new wim bytes')], null, ['winpe/1/boot.wim' => 'new wim bytes']);
$eq(
    'winpe: a stale node copy is replaced, nothing else left',
    ['new wim bytes', ['boot.wim'], 1],
    [file_get_contents($r['base'] . '/winpe/1/boot.wim'), $listing($r['base'] . '/winpe/1'), $r['counts']['downloaded']]
);

// Role and name must agree, both ways.
$bad = [
    ['name' => 'bzImage', 'sha' => $sha('x'), 'role' => 'winpe'],
    ['name' => 'winpe/../bcd', 'sha' => $sha('x'), 'role' => 'winpe'],
    ['name' => 'winpe/01/bcd', 'sha' => $sha('x'), 'role' => 'winpe'],
    ['name' => 'winpe/1/other', 'sha' => $sha('x'), 'role' => 'winpe'],
    ['name' => 'winpe/1/bcd', 'sha' => $sha('x'), 'role' => 'kernel'],
    ['name' => 'winpe/1/boot.wim', 'sha' => $sha('x'), 'role' => 'init'],
];
$r = $wp($mkWinpe, $bad);
$eq(
    'winpe: a role/name mismatch either way is skipped and logged, nothing fetched or written',
    [[], 0, [], 6],
    [$r['fetch'], $r['counts']['files'], $listing($r['base'] . '/winpe'), substr_count($sayAll($r), 'does not fit its role')]
);

// A symlinked winpe/ folder: nothing is written through it.
$outDir = $root . '/wp-outside-' . bin2hex(random_bytes(3));
mkdir($outDir, 0755);
mkdir($outDir . '/1', 0755);
$r = $wp(function ($base) use ($outDir) {
    symlink($outDir, $base . '/winpe');
}, $wpAll(1));
$eq(
    'winpe: a symlinked winpe folder is refused, nothing written beside or through it',
    [[], [], 0, 3],
    [$listing($outDir . '/1'), $r['fetch'], $r['counts']['downloaded'], $r['counts']['failed']]
);
// A symlinked winpe/<id> folder.
$r = $wp(function ($base) use ($outDir) {
    mkdir($base . '/winpe', 0755);
    symlink($outDir . '/1', $base . '/winpe/1');
}, $wpAll(1));
$eq(
    'winpe: a symlinked <id> folder is refused, nothing written through it',
    [[], [], 0, 3],
    [$listing($outDir . '/1'), $r['fetch'], $r['counts']['downloaded'], $r['counts']['failed']]
);
// An <id> that is a file.
$r = $wp(function ($base) {
    mkdir($base . '/winpe', 0755);
    file_put_contents($base . '/winpe/1', 'a file');
}, $wpAll(1));
$eq(
    'winpe: an <id> that is a file is refused, left alone',
    ['a file', [], 0],
    [file_get_contents($r['base'] . '/winpe/1'), $r['fetch'], $r['counts']['downloaded']]
);
// A missing winpe/ folder is not made.
$r = $wp(function ($base) {
}, $wpAll(1));
$eq(
    'winpe: a missing winpe folder skips the files, it is not made',
    [[], [], [], 3],
    [$listing($r['base']), $r['fetch'], $r['ssh']->mkdirs, $r['counts']['failed']]
);

// A hash mismatch after the download: nothing renamed, temp file removed.
$r = $wp(function ($base) {
    mkdir($base . '/winpe/1', 0755, true);
    file_put_contents($base . '/winpe/1/boot.wim', 'old wim');
}, [$wpRow(1, 'wim')], null, ['winpe/1/boot.wim' => 'tampered bytes']);
$eq(
    'winpe: a hash mismatch after the download keeps the old file and removes the temp file',
    ['old wim', ['boot.wim'], 0, 1],
    [file_get_contents($r['base'] . '/winpe/1/boot.wim'), $listing($r['base'] . '/winpe/1'), $r['counts']['downloaded'], $r['counts']['failed']]
);
$eq('winpe: that mismatch was never renamed', 0, $r['ssh']->renames);

// Low free space: skipped before the download.
$seen = [];
$r = $wp($mkWinpe, [$wpRow(1, 'wim')], null, null, [
    'freeSpace' => function ($path) use (&$seen) {
        $seen[] = $path;
        return 10.0;
    },
]);
$eq(
    'winpe: low space skips the file, nothing fetched, the folder is checked',
    [[], 1, [$r['base'] . '/winpe/1']],
    [$r['fetch'], $r['counts']['failed'], $seen]
);
$r = $wp($mkWinpe, [$wpRow(1, 'wim')], null, null, [
    'freeSpace' => function () {
        return false;
    },
]);
$eq('winpe: an unknown free space skips the file', [[], 1], [$r['fetch'], $r['counts']['failed']]);

// A temp file that cannot be removed is logged with its path.
$ssh = new BfmWinpeSsh();
$ssh->unlinkFails = true;
$r = $wp(function ($base) {
    mkdir($base . '/winpe/1', 0755, true);
}, [$wpRow(1, 'wim')], $ssh, ['winpe/1/boot.wim' => 'tampered bytes']);
$left = glob($r['base'] . '/winpe/1/*.fogupload-*');
$eq(
    'winpe: a temp file that stays is logged with its path',
    [1, true],
    [count($left), false !== strpos($sayAll($r), 'could not remove the leftover file: ' . ($left[0] ?? '?'))]
);

// A removal that throws, or a session that dropped (#4503): the file is logged
// with its path, and the pass goes on to the next file.
foreach (['unlinkThrows' => 'unlink broke', 'dead' => 'the removal answered false'] as $how => $why) {
    $ssh = new BfmWinpeSsh();
    $ssh->$how = true;
    $ssh->isGoneThrows = 'dead' === $how;
    $thrown = '';
    $r = ['base' => '', 'say' => [], 'counts' => ['failed' => 0]];
    try {
        $r = $wp(function ($base) {
            mkdir($base . '/winpe/1', 0755, true);
        }, [$wpRow(1, 'wim'), $wpRow(1, 'bcd')], $ssh, [
            'winpe/1/boot.wim' => 'tampered bytes',
            'winpe/1/bcd' => $wpBodies['bcd'],
        ]);
    } catch (\Throwable $e) {
        $thrown = $e->getMessage();
    }
    $left = '' === $r['base'] ? [] : glob($r['base'] . '/winpe/1/*.fogupload-*');
    $t->check("winpe, $how: the pass does not stop [$thrown]", '' === $thrown && 1 === count($left));
    $t->check(
        "winpe, $how: the file that stays is logged with its path and the cause [" . $sayAll($r) . ']',
        false !== strpos($sayAll($r), 'could not remove the leftover file: ' . ($left[0] ?? '?') . ': ' . $why)
    );
    $eq(
        "winpe, $how: the next file is installed",
        $wpBodies['bcd'],
        is_file($r['base'] . '/winpe/1/bcd') ? file_get_contents($r['base'] . '/winpe/1/bcd') : null
    );
}

// An incomplete media is never wanted: the default reader lists only a
// complete media, only a name winpeName() accepts, with winpeMedia's hashes.
$dbLog = [];
$fakeDb->responder = function ($sql, $params) use (&$dbLog) {
    if (false !== strpos($sql, 'globalSettings')) {
        return [
            ['settingKey' => 'FOG_WEB_HOST', 'settingValue' => '10.0.0.1'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog'],
        ];
    }
    if (false !== strpos($sql, 'INNER JOIN `bootFile`')) {
        return [['name' => 'bzImage', 'sha' => str_repeat('a', 64), 'role' => 'kernel', 'size' => 5]];
    }
    if (false !== strpos($sql, 'LIKE :wp')) {
        $dbLog[] = $params;
        return [
            ['name' => 'winpe/3/bcd'], ['name' => 'winpe/3/boot.wim'], ['name' => 'winpe/4/bcd'],
            ['name' => 'winpe/9/bcd'], ['name' => 'winpe/03/bcd'], ['name' => 'winpe/3/evil'],
        ];
    }
    if (false !== strpos($sql, 'FROM `winpeMedia`')) {
        $dbLog[] = $params;
        $h = str_repeat('b', 64);
        return [
            ['wpmID' => 3, 'wpmBcdSHA256' => $h, 'wpmBcdSize' => 10, 'wpmSdiSHA256' => $h, 'wpmSdiSize' => 20,
                'wpmWimSHA256' => str_repeat('c', 64), 'wpmWimSize' => 30],
            ['wpmID' => 4, 'wpmBcdSHA256' => $h, 'wpmBcdSize' => 10, 'wpmSdiSHA256' => '', 'wpmSdiSize' => 0,
                'wpmWimSHA256' => $h, 'wpmWimSize' => 30],
        ];
    }
    return null;
};
$wantedSeam = new \ReflectionMethod(BootFileMirror::class, '_io');
$wantedSeam->setAccessible(true);
$rows = $wantedSeam->invoke(null)['wanted']([11]);
usort($rows, function ($a, $b) {
    return strcmp($a['name'], $b['name']);
});
$eq(
    'winpe wanted: the kernel row plus only the complete media\'s named files, with winpeMedia hashes and sizes',
    [
        ['bzImage', 'kernel', 5],
        ['winpe/3/bcd', 'winpe', 10],
        ['winpe/3/boot.wim', 'winpe', 30],
    ],
    array_map(function ($x) {
        return [$x['name'], $x['role'], $x['size']];
    }, $rows)
);
$eq('winpe wanted: the sha is the media\'s own', [str_repeat('b', 64), str_repeat('c', 64)], [$rows[1]['sha'], $rows[2]['sha']]);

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
