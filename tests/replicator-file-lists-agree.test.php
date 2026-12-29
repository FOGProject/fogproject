<?php
/**
 * The replicator's two lists of an image name the same files (#3443).
 *
 * replicateItems() compares a list of the files on this node with
 * FOGFTP::listrecursive() of the target. A file that only one of the two
 * could list was "missing" in every cycle, or was deleted on the target:
 *
 *  - a target folder with the setgid or the sticky bit, or an owner or a
 *    group name with a hyphen or a dot, was not listed;
 *  - a file here whose name ends in a dot, a comma or an exclamation mark,
 *    and a file in a folder with a glob character in its name, was not
 *    listed, so the target's copy was deleted and never sent again;
 *  - a symlink here was entered and listed. lftp sends a link, and vsftpd
 *    cannot make one, so the target never has it.
 *
 * This runs the REAL replicateItems() (lifted by tests/lib/replicate-items-
 * harness.php), syncLocalFiles(), listrecursive() and FileHashCache on two
 * real folders. rawlist() answers the lines vsftpd 3.0.5 gives for the
 * target's folder, with the real mode of each entry.
 *
 * Usage: php tests/replicator-file-lists-agree.test.php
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

require_once __DIR__ . '/lib/replicate-items-harness.php';

// The key of this node, which signs the question about a managed copy.
$pki = sys_get_temp_dir() . '/fog-rfl-pki-' . bin2hex(random_bytes(6));
define('FOG_PKI_DIR', $pki);

FogTestHarness::boot('replicator-file-lists-agree');
register_shutdown_function(static function () use ($pki) {
    exec('rm -rf ' . escapeshellarg($pki));
});
\FOG\Net\NodeIdentity::ensureKey();

ReplicateItemsHarness::load(
    <<<'PHP'
    public static $owner = '1000     1000    ';
    public $deleted = [];
    public $_link;
    private $cwd;
    // The folder that is "/" for the FTP account (chroot_local_user).
    public static $chroot = '';
    public static $afterList = null;
    public function chdirStub($path) {
        $real = realpath(self::$chroot . $path);
        $this->cwd = false === $real ? false : (substr($real, strlen(self::$chroot)) ?: '/');
        return false !== $real;
    }
    public function pwdStub() { return $this->cwd; }
    public function connect() { $this->_link = $this; return true; }
    public function lastFailure() { return ''; }
    public function size($p) { $p = self::$chroot . $p; return is_file($p) ? filesize($p) : 0; }
    public function mdtm($p) { $p = self::$chroot . $p; return is_file($p) ? filemtime($p) : -1; }
    public function delete($p) { $this->deleted[] = $p; }
    // Without -a vsftpd leaves out every name that starts with a dot.
    public function rawlist($arg) {
        $all = 0 === strpos($arg, '-a ');
        $dir = self::$chroot . ($all ? substr($arg, 3) : $arg);
        $lines = [];
        foreach (is_dir($dir) ? scandir($dir) : [] as $name) {
            if (!$all && '.' === $name[0]) { continue; }
            $full = $dir . '/' . $name;
            $mode = lstat($full)['mode'];
            $bits = '';
            foreach ([[0400, 'r'], [0200, 'w'], [0100, 'x'], [040, 'r'], [020, 'w'], [010, 'x'], [04, 'r'], [02, 'w'], [01, 'x']] as $bit) {
                $bits .= $mode & $bit[0] ? $bit[1] : '-';
            }
            foreach ([[04000, 2, 's'], [02000, 5, 's'], [01000, 8, 't']] as $bit) {
                if ($mode & $bit[0]) {
                    $bits[$bit[1]] = 'x' === $bits[$bit[1]] ? $bit[2] : strtoupper($bit[2]);
                }
            }
            $types = [0040000 => 'd', 0120000 => 'l', 0010000 => 'p', 0140000 => 's'];
            $type = $types[$mode & 0170000] ?? '-';
            $lines[] = sprintf(
                '%s%s    1 %s %8d Dec 23 09:44 %s%s',
                $type,
                $bits,
                self::$owner,
                lstat($full)['size'],
                $name,
                'l' === $type ? ' -> ' . readlink($full) : ''
            );
        }
        if (null !== self::$afterList) { (self::$afterList)($dir); }
        return $lines;
    }
PHP
);

$work = sys_get_temp_dir() . '/fog-rfl-' . getmypid();
$mdir = $work . '/m-ftp';
$tdir = $work . '/t-ftp';
foreach ([$mdir, $tdir, $work . '/outside'] as $d) {
    if (!mkdir($d, 0777, true)) {
        fwrite(STDERR, "cannot create $d\n");
        exit(1);
    }
}
file_put_contents($work . '/outside/o.img', 'oooo');
register_shutdown_function(function () use ($work) {
    exec('rm -rf ' . escapeshellarg($work));
});

/**
 * Writes an image folder.
 *
 * @param string $root  The node's ftppath.
 * @param array  $files The files, name => bytes.
 * @param string $image The image folder name.
 *
 * @return void
 */
function putImage($root, array $files, $image = 'img1')
{
    exec('rm -rf ' . escapeshellarg("$root/$image"));
    mkdir("$root/$image");
    foreach ($files as $name => $bytes) {
        @mkdir(dirname("$root/$image/$name"), 0777, true);
        file_put_contents("$root/$image/$name", $bytes);
        touch("$root/$image/$name", 1700000000);
    }
}

/**
 * Runs the real method for one pair of folders.
 *
 * @param array         $here   The files of this node, name => bytes.
 * @param array         $there  The files of the target, name => bytes.
 * @param bool          $delete Delete a file that only the target has.
 * @param callable|null $extra  Changes the two folders before the run.
 * @param array         $assignments Placement for each node.
 * @param callable|null $run Extends the standard one-image pass.
 *
 * @return array [count of lftp runs, deleted names, missing names]; the log
 *               is in FOGTest\Svc::$out
 */
function compare(array $here, array $there, $delete = true, $extra = null, array $assignments = [], $run = null)
{
    global $mdir, $tdir;
    putImage($mdir, $here);
    putImage($tdir, $there);
    FileHashFakes::$rows = [];
    foreach ($there as $name => $bytes) {
        FileHashFakes::$rows[FileHashFakes::key(2, "$tdir/img1/$name")] = [
            'size' => strlen($bytes), 'mtime' => 1700000000, 'sha256' => hash('sha256', $bytes)
        ];
    }
    // With true: symlink() resolves its own name through the realpath cache,
    // which still holds the links of the run before.
    clearstatcache(true);
    if ($extra) {
        $extra("$mdir/img1", "$tdir/img1");
    }
    clearstatcache(true);
    $mk = function ($id, $master, $ftp) {
        return (object)[
            'id' => $id, 'name' => "node$id", 'ip' => "10.0.0.$id",
            'online' => true, 'isMaster' => $master, 'storagegroupID' => 1,
            'ftpport' => 0, 'bandwidth' => 0, 'user' => 'u', 'pass' => 'p',
            'ftppath' => $ftp, 'snapinpath' => $ftp,
            'webroot' => 'fog', 'tlsPin' => ReplicateItemsHarness::PIN
        ];
    };
    \FOGTest\Route::$nodes = [1 => $mk(1, true, $mdir), 2 => $mk(2, false, $tdir)];
    $ftp = new \FOGTest\Ftp();
    \FOGTest\Svc::$FOGFTP = $ftp;
    \FOGTest\Svc::$FOGURLRequests = new \FOGTest\UrlRequests();
    \FOGTest\Svc::$out = [];
    \FOGTest\Svc::$syncCalls = 0;
    $svc = new \FOGTest\Svc();
    $svc->selectedPools = $assignments;
    // A managed target answers about the file below its FTP alias.
    ReplicateItemsHarness::serveReplicas(static function (int $node, string $path) use ($svc) {
        $alias = $svc->selectedPools[$node]['ftppath'];
        return ('/' === $alias ? \FOGTest\Ftp::$chroot : $alias) . '/img1/' . $path;
    });
    $item = new \FOGTest\Item('Image', ['name' => 'img1', 'path' => 'img1']);
    $run = $run ?? function ($svc, $item, $delete) {
        @$svc->replicateItems(1, 1, $item, false, $delete);
    };
    try {
        $run($svc, $item, $delete);
    } catch (\Throwable $e) {
        return ['EXCEPTION: ' . $e->getMessage()];
    }
    $gone = str_replace("$tdir/img1/", '', $ftp->deleted);
    sort($gone);
    $missing = [];
    foreach (\FOGTest\Svc::$out as $line) {
        if (preg_match('/File does not exist (.*)\(node2\)/', $line, $m)) {
            $missing[] = $m[1];
        }
    }
    sort($missing);
    return [count($svc->started), $gone, $missing];
}

/**
 * How many log lines match.
 *
 * @param string $regex The pattern.
 *
 * @return int
 */
function logged($regex)
{
    return count(preg_grep($regex, \FOGTest\Svc::$out));
}

$t = new FogChecks();
$same = [
    'a.img' => 'aaaa', 'sub/b.img' => 'bbbb', 'sub/deep/c.img' => 'cccc'
];
$extraFiles = ['old.img' => 'x', 'sub/old.img' => 'x'];

// ---------------------------------------------------------------------------
// Each folder mode and owner that vsftpd can list, over every compare result.
// ---------------------------------------------------------------------------
$modes = [
    'plain' => [0755, '1000     1000    '],
    'setgid folder' => [02755, '1000     1000    '],
    'setgid folder, no group execute' => [02745, '1000     1000    '],
    'sticky folder' => [01777, '1000     1000    '],
    'owner with a hyphen, group with a dot' => [0755, 'fog-store web.data']
];
foreach ($modes as $label => $mode) {
    \FOGTest\Ftp::$owner = $mode[1];
    $set = function ($here, $there) use ($mode) {
        chmod("$there/sub", $mode[0]);
    };
    $t->check(
        "$label: equal files, all synced, no transfer",
        [0, [], []] === compare($same, $same, true, $set)
            && 1 === logged('/All files synced/')
    );
    $t->check(
        "$label: a file missing in the root and in a subfolder is sent",
        [1, [], ['a.img', 'sub/b.img']] === compare($same, ['sub/deep/c.img' => 'cccc'], true, $set)
    );
    $t->check(
        "$label: delete on, only the extra files are deleted",
        [0, ['old.img', 'sub/old.img'], []] === compare($same, $same + $extraFiles, true, $set)
    );
    $t->check(
        "$label: delete off, the extra files stay",
        [0, [], []] === compare($same, $same + $extraFiles, false, $set)
    );
    $t->check(
        "$label: changed files are deleted and sent again",
        [1, ['a.img', 'sub/b.img'], []] === compare(
            $same,
            ['a.img' => 'aaXa', 'sub/b.img' => 'b'] + $same,
            true,
            $set
        )
    );
}
\FOGTest\Ftp::$owner = $modes['plain'][1];
$t->check(
    'a socket, a pipe and a symlink on the target are not listed as files, so none is deleted',
    [0, [], []] === compare($same, $same, true, function ($here, $there) {
        // The path of a socket is short, so it is made in the folder itself.
        $cwd = getcwd();
        chdir($there);
        $socket = stream_socket_server('unix://sock');
        chdir($cwd);
        fclose($socket);
        posix_mkfifo("$there/pipe", 0600);
        symlink('a.img', "$there/link");
    })
);

// ---------------------------------------------------------------------------
// Names that the old glob left out.
// ---------------------------------------------------------------------------
$names = [
    'dot.' => '1', 'comma,' => '2', 'bang!' => '3', 'sub/dot.' => '4', 'sub/comma,' => '5',
    'sub/bang!' => '6', 'set[1]/d.img' => '7', 'x' => '8', 'with space.img' => '9'
];
$t->check(
    'names that end in a dot, a comma or a !, and a folder with a glob character: equal files are not deleted',
    [0, [], []] === compare($same + $names, $same + $names)
        && 1 === logged('/All files synced/')
);
$want = array_keys($names);
sort($want);
$t->check(
    'the same names, missing on the target: each one is sent',
    [1, [], $want] === compare($same + $names, $same)
);
$t->check(
    'the same names, only on the target: deleted with delete on, kept with it off',
    [0, $want, []] === compare($same, $same + $names)
        && [0, [], []] === compare($same, $same + $names, false)
);
$t->check(
    'a hidden file or folder is compared on neither side',
    [0, [], []] === compare($same + ['.h' => '1', 'sub/.d/x' => '2'], $same)
        && 1 === logged('/All files synced/')
        && [0, [], []] === compare($same, $same + ['.h' => '1', 'sub/.d/x' => '2'])
);

// ---------------------------------------------------------------------------
// A symlink on this node: to a folder and a file outside, and to one inside.
// ---------------------------------------------------------------------------
$links = function ($here) use ($work) {
    symlink("$work/outside", "$here/ldir");
    symlink("$work/outside/o.img", "$here/sub/lfile");
    symlink('sub', "$here/linside");
    posix_mkfifo("$here/pipe", 0600);
};
$t->check(
    'symlinks and a pipe: none is a missing file, no transfer',
    [0, [], []] === compare($same, $same, true, $links)
);
$t->check(
    'and the image is not logged as all synced: the log names each one',
    0 === logged('/All files synced/')
        && 4 === logged('/img1: (ldir|sub\/lfile|linside|pipe) is a symlink or a special file, so it is not copied to node2/')
);
$t->check(
    'a symlink to its own folder is not entered',
    [0, [], []] === compare($same, $same, true, function ($here) {
        symlink('.', "$here/loop");
    })
);
$behind = ['ldir/o.img' => 'other', 'sub/lfile' => 'oooo', 'linside/b.img' => 'bbbb', 'pipe' => 'x'];
$t->check(
    'real files on the target in the place of a symlink stay, and the extra files are still deleted',
    [0, ['ldirx', 'old.img', 'sub/old.img'], []]
        === compare($same, $same + $behind + $extraFiles + ['ldirx' => 'x'], true, $links)
);
$t->check(
    'a missing and a changed file beside the symlinks are still sent',
    [1, ['a.img'], ['sub/b.img']]
        === compare($same, ['a.img' => 'zz', 'sub/deep/c.img' => 'cccc'], true, $links)
);
$t->check(
    'an image that holds only a symlink sends nothing and deletes nothing',
    [0, [], []] === compare([], $same, true, function ($here) use ($work) {
        symlink("$work/outside", "$here/ldir");
    })
);

// ---------------------------------------------------------------------------
// An entry that cannot be read. A dangling symlink reads like one.
// ---------------------------------------------------------------------------
$dangling = function ($here) {
    symlink('/nonexistent/fog', "$here/sub/gone.img");
};
$t->check(
    'an entry that cannot be read: nothing that only the target has is deleted, and the image is not in sync',
    [0, [], []] === compare($same, $same + $extraFiles + ['sub/gone.img' => 'x'], true, $dangling)
        && 0 === logged('/All files synced/')
        && 1 === logged('/a part of the folder on this node could not be read/')
);
if (0 !== posix_geteuid()) {
    $locked = function ($here) {
        chmod("$here/sub", 0);
    };
    foreach ([true, false] as $delete) {
        $result = compare($same, $same + $extraFiles, $delete, $locked);
        $lines = logged('/All files synced/');
        chmod("$mdir/img1/sub", 0755);
        $t->check(
            'a folder that cannot be read, delete ' . ($delete ? 'on' : 'off')
                . ': nothing is deleted, and the image is not in sync',
            [0, [], []] === $result && 0 === $lines
        );
    }
}

$otherHere = $work . '/source-pool';
$otherThere = $work . '/target-alias';
mkdir($otherHere);
mkdir($otherThere);
putImage($otherHere, ['assigned.img' => 'assigned source']);
putImage($otherThere, ['assigned.img' => 'stale destination']);
$placements = [
    1 => ['path' => $otherHere, 'ftppath' => '/sender-alias', 'managed' => true],
    2 => ['path' => '/destination-root', 'ftppath' => $otherThere, 'managed' => true]
];
$t->check(
    'the push skips an unavailable assigned receiver even when its legacy folder is usable',
    [0, [], []] === compare(['legacy.img' => 'source'], ['legacy.img' => 'target'], true, null, $placements)
        && 1 === logged('/assigned storage pool is unavailable/')
);
touch($otherThere . '/.mntcheck');
$t->check(
    'the push compares the selected source and target instead of same-named legacy content',
    1 === compare(['legacy.img' => 'same'], ['legacy.img' => 'same'], false, null, $placements)[0]
);
$t->check(
    'a missing explicit source never runs a push using the legacy tree',
    [0, [], []] === compare(['legacy.img' => 'from'], ['legacy.img' => 'to'], false, null, [1 => false])
);
// An FTP account whose root is the pool: the alias is "/", and PWD says "/".
\FOGTest\Ftp::$chroot = $otherThere;
$rooted = $placements;
$rooted[2]['ftppath'] = '/';
$ran = compare(['legacy.img' => 'same'], ['legacy.img' => 'same'], false, null, $rooted);
$t->check(
    'the push accepts a pool whose FTP alias is "/": ' . json_encode($ran),
    1 === ($ran[0] ?? null) && 0 === logged('/Not syncing/')
);
unlink($otherThere . '/.mntcheck');
$t->check(
    'the alias "/" still needs the .mntcheck file',
    0 === compare(['legacy.img' => 'same'], ['legacy.img' => 'same'], false, null, $rooted)[0]
        && 1 === logged('/assigned storage pool is unavailable/')
);
touch($otherThere . '/.mntcheck');
\FOGTest\Ftp::$chroot = '';
// The folder is there, but it is a link to a folder that FOG does not expect.
symlink($otherThere, $work . '/linked-alias');
$linked = $placements;
$linked[2]['ftppath'] = $work . '/linked-alias';
$t->check(
    'the push refuses a linked pool root, and names the folder it expected and the one the server reported',
    0 === compare(['legacy.img' => 'same'], ['legacy.img' => 'same'], false, null, $linked)[0]
        && 1 === logged(
            '#expected the storage pool folder ' . preg_quote($work . '/linked-alias', '#')
            . ', but the server reported ' . preg_quote((string)realpath($otherThere), '#') . '$#'
        )
);

// A missing mount marker defers only the image assigned to that pool.
unlink($otherThere . '/.mntcheck');
// The own folder of a node is not managed, also when the image has a record for
// it (StoragePaths::placement(), #3995): it can be a link and has no marker.
$own = $linked;
$own[2]['managed'] = false;
$t->check(
    'the push goes to the own folder of a node when that is a link with no .mntcheck',
    1 === compare(['legacy.img' => 'same'], ['legacy.img' => 'same'], false, null, $own)[0]
        && 0 === logged('/expected the storage pool folder|assigned storage pool is unavailable/')
);
putImage($mdir, ['independent.img' => 'independent source'], 'img2');
putImage($tdir, [], 'img2');
$started = [];
$run = function ($svc, $item, $delete) use ($placements, $otherThere, &$started) {
    @$svc->replicateItems(1, 1, $item, false, $delete);
    $started[] = count($svc->started);

    $svc->selectedPools = [];
    $other = new \FOGTest\Item('Image', ['id' => 2, 'name' => 'img2', 'path' => 'img2']);
    @$svc->replicateItems(2, 1, $other, false, $delete);
    $started[] = count($svc->started);

    $svc->selectedPools = $placements;
    touch($otherThere . '/.mntcheck');
    @$svc->replicateItems(1, 1, $item, false, $delete);
    $started[] = count($svc->started);
};
$result = compare(['legacy.img' => 'source'], ['legacy.img' => 'target'], false, null, $placements, $run);
$t->check(
    'an unavailable target defers its image while another can replicate, and a later pass resumes the deferred image',
    [0, 1, 2] === $started && 2 === $result[0]
        && 'assigned source' === file_get_contents($otherHere . '/img1/assigned.img')
        && 'source' === file_get_contents($mdir . '/img1/legacy.img')
        && 'target' === file_get_contents($tdir . '/img1/legacy.img')
);

// Each destination selects its own managed path, even in the same push pass.
$thirdLegacy = $work . '/third-legacy';
$thirdAlias = $work . '/third-alias';
foreach ([$thirdLegacy, $thirdAlias] as $dir) {
    mkdir($dir);
    putImage($dir, ['assigned.img' => 'third decoy']);
}
touch($thirdAlias . '/.mntcheck');
$bothTargets = $placements + [3 => ['path' => '/third-root', 'ftppath' => $thirdAlias, 'managed' => true]];
$commands = [];
$run = function ($svc, $item, $delete) use ($thirdLegacy, &$commands) {
    $third = clone \FOGTest\Route::$nodes[2];
    $third->id = 3;
    $third->ip = '10.0.0.3';
    $third->name = 'node3';
    $third->ftppath = $thirdLegacy;
    \FOGTest\Route::$nodes[3] = $third;
    @$svc->replicateItems(1, 1, $item, false, $delete);
    $commands = $svc->startedStdin;
};
$result = compare(['legacy.img' => 'source'], ['legacy.img' => 'target'], false, null, $bothTargets, $run);
$t->check(
    'the push starts one transfer per managed receiver with its own destination alias',
    2 === $result[0] && 2 === count($commands)
        && false !== strpos($commands[0], $otherHere . '/img1')
        && false !== strpos($commands[1], $otherHere . '/img1')
        && false !== strpos($commands[0], $otherThere . '/img1')
        && false !== strpos($commands[1], $thirdAlias . '/img1')
        && 'target' === file_get_contents($tdir . '/img1/legacy.img')
        && 'third decoy' === file_get_contents($thirdLegacy . '/img1/assigned.img')
);

// A reassignment during the compare must prevent deleting from the old pool.
$replacement = $work . '/replacement';
mkdir($replacement);
$changed = false;
$run = function ($svc, $item, $delete) use ($otherThere, $replacement, &$changed) {
    \FOGTest\Ftp::$afterList = function ($dir) use ($svc, $otherThere, $replacement, &$changed) {
        if (!$changed && $otherThere . '/img1' === rtrim($dir, '/')) {
            $svc->selectedPools[2]['path'] = $replacement;
            $svc->selectedPools[2]['ftppath'] = $replacement;
            $changed = true;
        }
    };
    try {
        @$svc->replicateItems(1, 1, $item, false, $delete);
    } finally {
        \FOGTest\Ftp::$afterList = null;
    }
};
putImage($otherThere, ['assigned.img' => 'stale destination', 'target-only.img' => 'keep this']);
$result = compare(['legacy.img' => 'source'], ['legacy.img' => 'target'], true, null, $placements, $run);
$t->check(
    'a pool reassignment during comparison prevents deletion and transfer to the former pool',
    $changed && [0, [], []] === $result
        && 'keep this' === file_get_contents($otherThere . '/img1/target-only.img')
        && 'assigned source' === file_get_contents($otherHere . '/img1/assigned.img')
);

$t->finish();
