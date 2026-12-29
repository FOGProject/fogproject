<?php
/**
 * The files that a failed HTTPS capture left go after 7 days, and nothing else
 * does (ImageVerify::_captureSweep(), CaptureLeftovers).
 *
 *  1. An old folder goes, and the log says what it was. dev/<MAC> stays.
 *  2. Each condition alone: it breaks, and every file stays. Then it is
 *     repaired, and the same folder goes. So no case passes for another reason.
 *  3. The tasks: which ones keep a folder, and a read that fails, the first or
 *     the second one.
 *  4. What changes between the look of the service and the delete, and while
 *     the delete runs.
 *  5. Storage pools, and two nodes on one store.
 *  6. Once a day, from the full pass, and not when the service is turned off.
 *
 * It uses the doubles of tests/lib/pool-pass-rig.php: a real database, real
 * folders below sys_get_temp_dir() and the real chunk-index.php child.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-leftover-sweep-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Net\UploadToken;
use FOG\Util\CaptureLeftovers;

[$pdo, $t, $work, $before] = require __DIR__ . '/lib/pool-pass-rig.php';

// This test deletes files. It runs in the folder of the rig or not at all.
if ('' === $work || !is_dir($work) || 0 !== strpos($work, realpath(sys_get_temp_dir()) . '/fogpools')) {
    fwrite(STDERR, "FAIL: no sandbox folder\n");
    exit(1);
}

/** The service, with a hook before one read of the tasks. */
class CaptureSweepWorker extends PoolPassWorker
{
    /** @var array<int, callable> number of the read => hook, run before it */
    public $onRead = [];
    /** @var int */
    public $reads = 0;
    /** @var object[] */
    public $mine = [];
    /** @var int[] how many children had run at each serveReplicaHashes() */
    public $served = [];

    protected function _myNodes()
    {
        return $this->mine;
    }

    protected function serveReplicaHashes()
    {
        $this->served[] = count(PoolWorld::children());
    }

    protected function captureFoldersInUse(): array
    {
        $this->reads++;
        isset($this->onRead[$this->reads]) && ($this->onRead[$this->reads])();
        return parent::captureFoldersInUse();
    }

    public function tomorrow(): void
    {
        $this->captureSweepAt -= 86400;
        $this->reads = 0;
        $this->onRead = [];
    }
}

const SWEEP_MAC = '0a1b2c3d4e5f';
const SWEEP_DAY = 86400;

$world = static function () use ($pdo, $work): PoolWorld {
    foreach (['tasks', 'hostMAC', 'hosts'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'lab-one'), (2, 'lab-two')");
    $pdo->exec(
        "INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '0A:1B:2C:3D:4E:5F', 1),"
        . " (1, '0a:1b:2c:3d:4e:60', 0), (2, '0a:1b:2c:3d:4e:70', 1)"
    );
    $w = new PoolWorld($pdo, $work);
    $w->worker = new CaptureSweepWorker();
    return $w;
};
$service = static function (PoolWorld $w): CaptureSweepWorker {
    if (!$w->worker instanceof CaptureSweepWorker) {
        throw new \LogicException('not the service of this test');
    }
    return $w->worker;
};
/** What a failed capture leaves: a committed file and a piece. */
$leave = static function (string $root, string $name = SWEEP_MAC, int $age = 8 * SWEEP_DAY): string {
    $dir = $root . '/dev-https/' . $name;
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/d1.mbr', str_repeat('m', 512));
    file_put_contents($dir . '/d1p1.img.part', str_repeat('p', 1536));
    foreach ([$dir . '/d1.mbr', $dir . '/d1p1.img.part', $dir] as $path) {
        touch($path, time() - $age);
    }
    return $dir;
};
$age = static function (string $path, int $seconds): void {
    // -h: the time of a link itself, which touch() of PHP cannot set. A path
    // that is gone stays gone (-c): the checks after it say so.
    exec('touch -c -h -d @' . (time() - $seconds) . ' ' . escapeshellarg($path) . ' 2>/dev/null');
};
/** One sweep, as on a new day; returns the children it started. */
$sweep = static function (PoolWorld $w, array $onRead = []) use ($service): array {
    $service($w)->tomorrow();
    $service($w)->onRead = $onRead;
    @unlink(PoolPassWorker::$stubs . '/launches');
    $w->worker->step('_captureSweep', $w->nodes);
    return PoolWorld::children();
};
$task = static function (int $state, ?int $host = 1, int $type = 2, string $mac = '') use ($pdo): void {
    $pdo->prepare('INSERT INTO tasks (taskName, taskHostID, taskStateID, taskTypeID, taskMAC, taskUploadTokenHash) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute(['capture', $host, $state, $type, $mac, str_repeat('a', 64)]);
};
$last = static function (): string {
    return json_encode(array_slice(PoolWorld::lines(), -2)) ?: '';
};

// Read as data, so the analyzer does not fold the comparison.
$rules = (new \ReflectionClass(CaptureLeftovers::class))->getConstants();
$t->check('the class of the child names the folder of UploadToken', UploadToken::STAGING === $rules['STAGING']);
$t->check('a folder is kept for 7 days', 7 * SWEEP_DAY === $rules['MAX_AGE']);

// ---- 1. An old folder goes. -------------------------------------------------
$w = $world();
$root = $w->node(1, 'own');
$dir = $leave($root);
$young = $leave($root, '0a1b2c3d4e70', SWEEP_DAY);
$nfs = $root . '/dev/' . SWEEP_MAC;
mkdir($nfs, 0777, true);
file_put_contents($nfs . '/d1p1.img', 'an NFS capture');
$age($nfs . '/d1p1.img', 90 * SWEEP_DAY);
$age($nfs, 90 * SWEEP_DAY);
$children = $sweep($w);
$t->check('an old folder goes: ' . $last(), !file_exists($dir) && is_dir($root . '/dev-https'));
$t->check('the storage account deletes it: ' . json_encode($children), [['none', $root, 'capture-drop', SWEEP_MAC]] === $children);
$t->check('a young one beside it stays', is_file($young . '/d1.mbr') && is_file($young . '/d1p1.img.part'));
$t->check('the folder of an NFS capture stays', is_file($nfs . '/d1p1.img'));
$t->check(
    'the log names the MAC, the host, the files, the size and the age: ' . $last(),
    1 === PoolWorld::logged('MAC 0a:1b:2c:3d:4e:5f', 'host lab-one', '2 files', '2.00 KiB', '8 days old')
);
$leave($root);
$leave($root, '0a1b2c3d4e71');
$service($w)->served = [];
$sweep($w);
$t->check('the replica hashes are served between two folders: ' . json_encode($service($w)->served),
    [1, 2] === $service($w)->served && [$young] === glob($root . '/dev-https/*'));
$dir = $leave($root, 'feedfacecafe');
$sweep($w);
$t->check('a MAC that no host has: it goes, and the log says unknown', !file_exists($dir) && 1 === PoolWorld::logged('MAC fe:ed:fa:ce:ca:fe', 'host unknown'));
$dir = $leave($root);
array_map('unlink', (array)glob($dir . '/*'));
$age($dir, 8 * SWEEP_DAY);
$sweep($w);
$t->check('an old empty folder goes', !file_exists($dir));

// ---- 2. Each condition alone. ------------------------------------------------
/**
 * $break gets the store and the folder and returns the repair. The repair
 * returns the folder that must go then, or null for the same one.
 */
$alone = static function (string $label, callable $break, string $says = '') use ($t, $world, $leave, $sweep, $last): void {
    $w = $world();
    $root = $w->node(1, 'own');
    $dir = $leave($root);
    $repair = $break($root, $dir);
    clearstatcache();
    $was = PoolWorld::tree($w->dir);
    $children = $sweep($w);
    $t->check("$label: every file stays: " . $last(), $was === PoolWorld::tree($w->dir) && [] === $children);
    $t->check("$label: nothing is logged as deleted", 0 === PoolWorld::logged('Deleted the files'));
    '' === $says || $t->check("$label: the log says so: " . $last(), 1 === PoolWorld::logged($says));
    $dir = $repair() ?? $dir;
    $sweep($w);
    $t->check("$label: repaired, and it goes: " . $last(), !file_exists($dir));
};
foreach (['0A1B2C3D4E5F', '0a1b2c3d4e5', '0a1b2c3d4e5f0', '0a1b2c3d4e5g', '0a:1b:2c:3d:4e:5f', "0a1b2c3d4e5f\n"] as $name) {
    $alone('the name ' . json_encode($name), static function (string $root, string $dir) use ($name): callable {
        $bad = $root . '/dev-https/' . $name;
        rename($dir, $bad);
        return static function () use ($bad, $dir): void {
            rename($bad, $dir);
        };
    });
}
$alone('a link with the name of a folder', static function (string $root, string $dir) use ($age): callable {
    rename($dir, $root . '/elsewhere');
    symlink($root . '/elsewhere', $dir);
    $age($dir, 8 * SWEEP_DAY);
    return static function () use ($root, $dir): void {
        unlink($dir);
        rename($root . '/elsewhere', $dir);
    };
});
$alone('dev-https is a link', static function (string $root): callable {
    rename($root . '/dev-https', $root . '/elsewhere');
    symlink($root . '/elsewhere', $root . '/dev-https');
    return static function () use ($root): void {
        unlink($root . '/dev-https');
        rename($root . '/elsewhere', $root . '/dev-https');
    };
});
$alone('a file with the name of a folder', static function (string $root, string $dir) use ($age): callable {
    rename($dir, $root . '/elsewhere');
    file_put_contents($dir, 'a file');
    $age($dir, 8 * SWEEP_DAY);
    return static function () use ($root, $dir): void {
        unlink($dir);
        rename($root . '/elsewhere', $dir);
    };
});
$inside = [
    'a subfolder' => static function (string $path): void {
        mkdir($path);
    },
    'a link to a file' => static function (string $path): void {
        symlink(dirname($path) . '/d1.mbr', $path);
    },
    'a link to nothing' => static function (string $path): void {
        symlink('/nonexistent/file', $path);
    },
    'a pipe' => static function (string $path): void {
        exec('mkfifo ' . escapeshellarg($path));
    }
];
foreach ($inside as $what => $make) {
    $alone("$what in it", static function (string $root, string $dir) use ($make, $age): callable {
        $make($dir . '/extra');
        $age($dir . '/extra', 8 * SWEEP_DAY);
        $age($dir, 8 * SWEEP_DAY);
        return static function () use ($dir, $age): void {
            is_dir($dir . '/extra') && !is_link($dir . '/extra') ? rmdir($dir . '/extra') : unlink($dir . '/extra');
            $age($dir, 8 * SWEEP_DAY);
        };
    }, 'something that is not a regular file');
}
foreach (['/d1p1.img.part' => 'one file', '' => 'the folder'] as $which => $what) {
    foreach (['is 6 days old' => 6 * SWEEP_DAY, 'is an hour short of 7 days' => 7 * SWEEP_DAY - 3600, 'is from the future' => -30 * SWEEP_DAY] as $when => $seconds) {
        $alone("$what $when", static function (string $root, string $dir) use ($which, $seconds, $age): callable {
            $age($dir . $which, $seconds);
            return static function () use ($dir, $which, $age): void {
                $age($dir . $which, 7 * SWEEP_DAY + 3600);
            };
        });
    }
}
$alone('no mount marker', static function (string $root, string $dir): callable {
    unlink($root . '/.mntcheck');
    return static function () use ($root): void {
        touch($root . '/.mntcheck');
    };
}, 'no .mntcheck file');
// An account that ignores the mode bits (root) can read it.
if (0 !== posix_geteuid()) {
    $w = $world();
    $dir = $leave($w->node(1, 'own'));
    foreach ([0 => 'listed', 0444 => 'entered'] as $mode => $what) {
        chmod($dir, $mode);
        $children = $sweep($w);
        chmod($dir, 0777);
        $t->check("a folder that cannot be $what: every file stays, and the log says so: " . $last(),
            [] === $children && is_file($dir . '/d1.mbr') && is_file($dir . '/d1p1.img.part') && 0 < PoolWorld::logged('cannot be read'));
    }
    $sweep($w);
    $t->check('...and with the mode back it goes', !file_exists($dir));
}

// ---- 3. The tasks. -----------------------------------------------------------
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs) VALUES (90, 'My capture', 'x', 'quiet type=up')");
$tasks = [
    'a queued capture' => [[1], true],
    'a capture that checked in' => [[2], true],
    'a capture in progress' => [[3], true],
    'a debug capture' => [[3, 1, 16], true],
    'a capture type of an administrator' => [[3, 1, 90], true],
    'a capture with no host' => [[3, null, 2, '0a:1b:2c:3d:4e:5f'], true],
    'a complete capture' => [[4], false],
    'a canceled capture' => [[5], false],
    'a failed capture' => [[6], false],
    'a deploy in progress' => [[3, 1, 1], false],
    'a capture of another host' => [[3, 2], false]
];
foreach ($tasks as $what => [$args, $isKept]) {
    $w = $world();
    $dir = $leave($w->node(1, 'own'));
    $task(...$args);
    $children = $sweep($w);
    clearstatcache();
    $t->check($what . ($isKept ? ' keeps the folder' : ' does not keep the folder') . ': ' . $last(),
        $isKept === is_file($dir . '/d1p1.img.part') && $isKept === ([] === $children));
}
$w = $world();
$dir = $leave($w->node(1, 'own'), '0a1b2c3d4e60');
$task(3);
$sweep($w);
$t->check('each MAC of the host counts, not only the primary one', is_file($dir . '/d1.mbr'));
$pdo->exec("UPDATE hostMAC SET hmHostID = 2 WHERE hmMAC = '0a:1b:2c:3d:4e:60'");
$pdo->exec('UPDATE tasks SET taskHostID = 2');
$sweep($w);
$t->check('a MAC that moved: a capture of the new host keeps the folder', is_file($dir . '/d1.mbr'));
$pdo->exec('UPDATE tasks SET taskHostID = 1');
$sweep($w);
$t->check('...and one of the old host does not', !file_exists($dir));

$w = $world();
$dir = $leave($w->node(1, 'own'));
$task(6);
$pdo->exec('UPDATE tasks SET taskStateID = 1');
$sweep($w);
$t->check('a failed capture that was started again keeps its folder', is_file($dir . '/d1p1.img.part'));
$pdo->exec('DELETE FROM hosts');
$pdo->exec('DELETE FROM hostMAC');
$pdo->exec('DELETE FROM tasks');
$sweep($w);
$t->check('a host that was deleted since keeps nothing', !file_exists($dir));

// A read that fails. The first one has no name to skip yet, so all must stay.
foreach (['tasks', 'hostMAC', 'taskTypes'] as $table) {
    foreach ([1 => 'first', 2 => 'second'] as $read => $which) {
        $w = $world();
        $root = $w->node(1, 'own');
        $leave($root);
        $leave($root, 'feedfacecafe');
        $was = PoolWorld::tree($root);
        $children = $sweep($w, [$read => static function () use ($pdo, $table): void {
            $pdo->exec("RENAME TABLE `$table` TO `gone`");
        }]);
        $reads = $service($w)->reads;
        $reads < $read || $pdo->exec("RENAME TABLE `gone` TO `$table`");
        $t->check("the $which read of $table fails: every file stays: " . $last(),
            $read === $reads && [] === $children && $was === PoolWorld::tree($root) && 1 === PoolWorld::logged('are not deleted now'));
        $sweep($w);
        $t->check("the $which read of $table works again: both go", [] === glob($root . '/dev-https/*'));
    }
}

// ---- 4. Between the look and the delete. ------------------------------------
$w = $world();
$root = $w->node(1, 'own');
$dir = $leave($root);
$was = PoolWorld::tree($root);
$children = $sweep($w, [2 => static function () use ($task): void {
    $task(1);
}]);
$t->check('a task that appears between the two reads keeps the folder: ' . $last(),
    2 === $service($w)->reads && [] === $children && $was === PoolWorld::tree($root) && 0 === PoolWorld::logged('Deleted the files'));
$pdo->exec('DELETE FROM tasks');
foreach ([
    'a new file' => "echo new > '$dir/d1p2.img.part'\n",
    'a link' => "ln -s d1.mbr '$dir/extra'; touch -h -d '8 days ago' '$dir/extra' '$dir'\n",
    'no mount marker' => "rm '$root/.mntcheck'\n"
] as $what => $script) {
    $before($script);
    $children = $sweep($w);
    clearstatcache();
    $t->check("$what as the child starts: every file stays, and the log says so: " . $last(),
        1 === count($children) && is_file($dir . '/d1.mbr') && is_file($dir . '/d1p1.img.part')
        && 0 === PoolWorld::logged('Deleted the files') && 0 < PoolWorld::logged('was not deleted'));
    @unlink($dir . '/d1p2.img.part');
    @unlink($dir . '/extra');
    touch($root . '/.mntcheck');
    $age($dir, 8 * SWEEP_DAY);
}
if (0 !== posix_geteuid()) {
    chmod($dir, 0555);
    $sweep($w);
    $t->check('a file that cannot be deleted: the log gives the reason: ' . $last(),
        is_file($dir . '/d1.mbr') && 0 === PoolWorld::logged('Deleted the files') && 1 === PoolWorld::logged('was not deleted', 'cannot delete d1.mbr'));
    chmod($dir, 0777);
}
$sweep($w);
$t->check('...and then the folder goes', !file_exists($dir));

// While drop() runs. It asks whether the service is there before each step, so
// that question is the hook: 1 is before d1.mbr, 2 before d1p1.img.part, 3
// before the folder.
$during = static function (int $step, callable $act) use ($world, $leave): array {
    $root = $world()->node(1, 'own');
    $dir = $leave($root);
    $asked = 0;
    $why = CaptureLeftovers::drop($root, SWEEP_MAC, static function () use (&$asked, $step, $act, $dir): bool {
        return ++$asked === $step && true === $act($dir);
    });
    clearstatcache();
    return [$why, $asked, $dir];
};
[$why, $asked, $dir] = $during(0, static function (): void {
});
$t->check("nothing changes: the folder goes after three questions: $why", '' === $why && 3 === $asked && !file_exists($dir));
$part = '/d1p1.img.part';
foreach ([
    'a new file' => static function (string $dir) use ($part): void {
        file_put_contents("$dir/new", 'the next capture');
        rename("$dir/new", $dir . $part);
    },
    'a new write to the same file' => static function (string $dir) use ($part): void {
        file_put_contents($dir . $part, 'more', FILE_APPEND);
    },
    'a file from the future' => static function (string $dir) use ($part): void {
        touch($dir . $part, time() + 30 * SWEEP_DAY);
    },
    'an old link to an old file' => static function (string $dir) use ($part, $age): void {
        rename($dir . $part, dirname($dir, 2) . '/elsewhere');
        symlink(dirname($dir, 2) . '/elsewhere', $dir . $part);
        $age($dir . $part, 8 * SWEEP_DAY);
    }
] as $what => $act) {
    [$why, , $dir] = $during(2, $act);
    $t->check("$what has the name of the second file after the first delete: it stays: $why",
        'the folder changed' === $why && !file_exists($dir . '/d1.mbr') && false !== @lstat($dir . $part));
}
[$why, , $dir] = $during(2, static function (string $dir) use ($part): void {
    unlink($dir . $part);
});
$t->check("the second file is gone after the first delete: the folder stays: $why", 'the folder changed' === $why && is_dir($dir));
// The new folder holds an old file with the same name: only its inode differs.
$replace = static function (string $dir) use ($leave): void {
    rename($dir, $dir . '.moved');
    $leave(dirname($dir, 2));
};
foreach ([1 => 'before the first delete', 2 => 'after the first delete'] as $step => $when) {
    [$why, , $dir] = $during($step, $replace);
    $t->check("another folder has the name $when: every file of it stays: $why",
        'the folder changed' === $why && is_file($dir . '/d1.mbr') && is_file($dir . $part) && is_file($dir . '.moved' . $part));
}
[$why, , $dir] = $during(3, static function (string $dir): void {
    rename($dir, $dir . '.moved');
    mkdir($dir);
});
$t->check("another empty folder has the name before the last step: it stays: $why", 'the folder changed' === $why && is_dir($dir));
foreach ([1 => [true, true], 2 => [false, true], 3 => [false, false]] as $step => $stays) {
    [$why, $asked, $dir] = $during($step, static function (): bool {
        return true;
    });
    $t->check("the service is gone at step $step: nothing more is deleted: $why",
        'the service is gone' === $why && $step === $asked && is_dir($dir) && $stays === [is_file($dir . '/d1.mbr'), is_file($dir . $part)]);
}
// The real child. findmnt runs after the child noted its parent and before the
// delete: here it ends that parent, a shell of this test, and waits until the
// child has another one.
$w = $world();
$pool = $w->pool(5, 1, 'five');
$dir = $leave($pool);
$bin = $w->dir . '/bin';
mkdir($bin);
file_put_contents($bin . '/findmnt', <<<'SH'
#!/bin/sh
if [ -n "$END_PARENT" ]; then
    kill -9 "$FOG_CHUNK_PARENT"
    n=0
    while [ $n -lt 100 ] && [ "$(awk '/^PPid:/ { print $2 }' "/proc/$PPID/status")" = "$FOG_CHUNK_PARENT" ]; do
        n=$((n + 1))
        sleep 0.1
    done
fi
echo abcd-1234

SH);
chmod($bin . '/findmnt', 0755);
$orphan = static function (string $end) use ($bin, $pool, $w): string {
    $said = $w->dir . '/said' . $end;
    // The colon keeps the shell: it must be the parent of php, not become it.
    $proc = proc_open(
        ['/bin/sh', '-c', 'FOG_CHUNK_PARENT=$$; export FOG_CHUNK_PARENT; "$@" 2> "$SAID"; :', 'sh', PHP_BINARY,
            dirname(__DIR__) . '/packages/service/lib/chunk-index.php',
            (string)realpath(dirname(__DIR__) . '/packages/web/src/Util/ImageChunker.php'), $pool, 'capture-drop', SWEEP_MAC],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PATH' => $bin . ':' . getenv('PATH'), 'FOG_POOL_UUID' => POOLS_DISK, 'SAID' => $said, 'END_PARENT' => $end]
    );
    is_resource($proc) && proc_close($proc);
    for ($until = microtime(true) + 20; '' !== $end && '' === (string)@file_get_contents($said) && microtime(true) < $until; usleep(20000)) {
        clearstatcache();
    }
    clearstatcache();
    return trim((string)@file_get_contents($said));
};
$why = $orphan('1');
$t->check("the service dies as the real child starts: every file stays: $why",
    'the service is gone' === $why && is_file($dir . '/d1.mbr') && is_file($dir . $part));
$why = $orphan('');
$t->check("...and with the service there the same child deletes the folder: $why", '' === $why && !file_exists($dir));

// ---- 5. Storage pools, and two nodes on one store. --------------------------
$w = $world();
$own = $w->node(1, 'own');
$pool = $w->pool(5, 1, 'five');
$w->nodes[] = (object)['id' => 2, 'ftppath' => $own . '/', 'name' => 'same store'];
$inOwn = $leave($own);
$inPool = $leave($pool);
file_put_contents($pool . '.uuid', "ffff-0000\n");
$children = $sweep($w);
$t->check('another disk is mounted at the pool: its files stay, and those of the node go: ' . $last(),
    !file_exists($inOwn) && is_file($inPool . '/d1.mbr') && 1 === count($children) && 1 === PoolWorld::logged('are not looked for in ' . $pool));
file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
$before("echo ffff-0000 > '$pool.uuid'\n");
$sweep($w);
$t->check('the disk of the pool changes as the child starts: the files stay: ' . $last(), is_file($inPool . '/d1.mbr') && 1 === PoolWorld::logged('was not deleted'));
file_put_contents($pool . '.uuid', POOLS_DISK . "\n");
$children = $sweep($w);
$t->check('the recorded disk is there: the folder in the pool goes: ' . json_encode($children),
    !file_exists($inPool) && [[POOLS_DISK, $pool, 'capture-drop', SWEEP_MAC]] === $children);

// ---- 6. When it runs. ---------------------------------------------------------
$w = $world();
$root = $w->node(1, 'own');
$service($w)->mine =$w->nodes;
$pdo->exec("INSERT INTO globalSettings (settingKey, settingValue) VALUES ('IMAGEVERIFYGLOBALENABLED', '0')");
$dir = $leave($root);
$w->worker->step('_commonOutput');
$t->check('image verification is turned off: nothing goes', is_file($dir . '/d1.mbr'));
$pdo->exec("UPDATE globalSettings SET settingValue = '1' WHERE settingKey = 'IMAGEVERIFYGLOBALENABLED'");
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
$w->worker->step('_commonOutput');
$t->check('the full pass runs the sweep: ' . $last(), !file_exists($dir) && 1 === PoolWorld::logged('Deleted the files'));
$dir = $leave($root);
$w->worker->step('_captureSweep', $w->nodes);
$t->check('a second pass on the same day does not', is_file($dir . '/d1.mbr'));
$service($w)->tomorrow();
$w->worker->step('_captureSweep', $w->nodes);
$t->check('...and one on the next day does', !file_exists($dir));
$t->finish();
