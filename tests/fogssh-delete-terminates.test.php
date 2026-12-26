<?php
/**
 * FOGSSH::delete() always terminates, and says whether it worked.
 *
 * The old shape ended with a bare `$this->delete($path)` after emptying the
 * directory -- an unconditional self-call with identical arguments and no test
 * for whether anything had changed. For a path that exists but CANNOT be
 * removed, every pass repeated itself exactly: sftp_rmdir failed, sftp_unlink
 * failed, scanFilesystem() returned [] (it lists files, and a plain file is not
 * a directory), and delete() called itself again. No termination condition at
 * all -- it ran until PHP exhausted memory_limit.
 *
 * Observed in the field as:
 *
 *   PHP Fatal error: Allowed memory size of 268435456 bytes exhausted
 *   in src/Net/FOGSSH.php on line 336
 *
 * once per FOS retry. A memory-exhaustion fatal is not catchable, so
 * TaskQueue::checkout()'s catch never ran, the response body was empty, and FOS
 * -- which waits for '##' -- printed "Error returned:" with nothing after it
 * until it gave up. The capture had already been renamed into place; the task
 * never reached Complete. Reached because `<image>.movetmp` keeps the ownership
 * of whatever it was renamed from, and a root-owned 0755 directory cannot be
 * emptied by the storage node's SSH user.
 *
 * The runaway is what this file pins, so the stub COUNTS the passes and throws
 * once they exceed a small bound. A regression therefore fails this test in
 * milliseconds instead of reproducing the out-of-memory kill inside CI.
 *
 * No ssh2 extension needed: FOGSSH has no constructor, sftp_rmdir/sftp_unlink
 * reach the real class only through __call, and exists()/listDir() are
 * ordinary methods -- so a subclass can stand in for the filesystem entirely.
 *
 * Usage: php tests/fogssh-delete-terminates.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fogssh-delete');

$t = new FogChecks();

/**
 * A fake remote filesystem with per-path removal permission.
 */
class FakeSshFs extends \FOG\Net\FOGSSH
{
    /** @var array path => 'file'|'dir'|'link' */
    public $tree = [];

    /** @var array paths whose removal always fails, whatever they are */
    public $refuse = [];

    /** @var bool whether an unlink of a folder answers true and does nothing */
    public $liesOnDirs = false;

    /** @var int how many times delete() has looked at anything */
    public $passes = 0;

    /** @var int the bound; past this the stub assumes a runaway */
    public $bound = 40;

    /** @var int after this many lookups the session is gone; -1 for never */
    public $dropAfter = -1;

    /**
     * The paths that are in the tree now.
     *
     * @return string[]
     */
    public function paths(): array
    {
        return array_keys($this->tree);
    }

    /**
     * Whether the session still answers.
     *
     * @return bool
     */
    private function _up()
    {
        return $this->dropAfter < 0 || $this->passes <= $this->dropAfter;
    }

    public function exists($path)
    {
        return isset($this->tree[$path]);
    }

    public function sftp_realpath($path)
    {
        return $path;
    }

    public function sftp_lstat($path)
    {
        // delete() calls this first on every pass (lstat, not exists(): #2613),
        // so it is the natural place to notice that we are going around in
        // circles.
        if (++$this->passes > $this->bound) {
            throw new \RuntimeException(
                'runaway: delete() made more than ' . $this->bound . ' passes'
            );
        }

        // "/images/." is the folder itself.
        $path = '/.' === substr($path, -2) ? (substr($path, 0, -2) ?: '/') : $path;
        $modes = ['file' => 0100644, 'dir' => 0040755, 'link' => 0120777];
        return $this->_up() && isset($this->tree[$path]) ? ['mode' => $modes[$this->tree[$path]]] : false;
    }

    public function scanFilesystem($remote_file)
    {
        if ('dir' !== ($this->tree[$remote_file] ?? '')) {
            return [];
        }
        // Files only, matching the real method.
        $prefix = rtrim($remote_file, '/') . '/';
        $found = [];
        foreach ($this->tree as $path => $type) {
            if ($path === $remote_file || 'file' !== $type) {
                continue;
            }
            if (0 === strpos($path, $prefix)) {
                $found[] = $path;
            }
        }

        return $found;
    }

    public function listDir($remote_dir)
    {
        if (!$this->_up() || 'dir' !== ($this->tree[$remote_dir] ?? '')) {
            return null;
        }
        $names = [];
        foreach (array_keys($this->tree) as $path) {
            if (dirname($path) === $remote_dir) {
                $names[] = basename($path);
            }
        }

        return $names;
    }

    public function sftp_rmdir($path)
    {
        if (in_array($path, $this->refuse, true)
            || 'dir' !== ($this->tree[$path] ?? '')
            || count($this->scanFilesystem($path))
        ) {
            return false;
        }
        unset($this->tree[$path]);

        return true;
    }

    public function sftp_unlink($path)
    {
        // A Synology NAS: OK for a folder that is not empty, and it stays.
        if ($this->liesOnDirs && 'dir' === ($this->tree[$path] ?? '')) {
            return true;
        }
        if (in_array($path, $this->refuse, true)
            || !in_array($this->tree[$path] ?? '', ['file', 'link'], true)
        ) {
            return false;
        }
        unset($this->tree[$path]);

        return true;
    }
}

/**
 * Runs one case, turning a runaway into a failure rather than a hang.
 *
 * @param object $fs   the fake filesystem
 * @param string $path what to delete
 *
 * @return array [bool|null $answer, string $error]
 */
function tryDelete($fs, $path)
{
    try {
        return [$fs->delete($path), ''];
    } catch (\RuntimeException $e) {
        return [null, $e->getMessage()];
    }
}

/*
 * 1. THE REPORTED CASE. A root-owned directory the SSH user cannot empty:
 *    neither the directory nor anything in it can be removed.
 */
$fs = new FakeSshFs();
$fs->tree = [
    '/images/Base-Dev.movetmp' => 'dir',
    '/images/Base-Dev.movetmp/d1.partitions' => 'file',
    '/images/Base-Dev.movetmp/d1.original.fstypes' => 'file',
];
$fs->refuse = array_keys($fs->tree);

list($answer, $error) = tryDelete($fs, '/images/Base-Dev.movetmp');
$t->check(
    'an unremovable directory terminates instead of recursing',
    '' === $error
);
$t->check(
    'and it answers false rather than claiming success',
    false === $answer
);

/*
 * 2. A single unremovable FILE. This is the tighter version of the same
 *    runaway: scanFilesystem() returns [] for a file, so the old code had
 *    nothing at all to make progress with and simply called itself.
 */
$fs = new FakeSshFs();
$fs->tree = ['/images/locked' => 'file'];
$fs->refuse = ['/images/locked'];

list($answer, $error) = tryDelete($fs, '/images/locked');
$t->check(
    'an unremovable file terminates',
    '' === $error
);
$t->check(
    'an unremovable file answers false',
    false === $answer
);

/*
 * 3. The case that has to keep working: a populated directory the user CAN
 *    empty. rmdir fails first (not empty), the contents go, and the retry
 *    succeeds.
 */
$fs = new FakeSshFs();
$fs->tree = [
    '/images/Base-Dev.movetmp' => 'dir',
    '/images/Base-Dev.movetmp/d1.partitions' => 'file',
    '/images/Base-Dev.movetmp/d1.img' => 'file',
];

list($answer, $error) = tryDelete($fs, '/images/Base-Dev.movetmp');
$t->check(
    'a removable directory still terminates',
    '' === $error
);
$t->check(
    'a removable directory is removed and answers true',
    true === $answer
);
$t->check(
    'and nothing is left behind',
    [] === $fs->tree
);

/*
 * 3b. A Synology NAS answers OK to an unlink of a folder that is not empty,
 *     and removes nothing (#3866). The answer was believed, so the files
 *     of a deleted image stayed on the NAS and the log said that they went.
 */
$nas = [
    '/images/lab' => 'dir',
    '/images/lab/d1.img' => 'file',
    '/images/lab/sub' => 'dir',
    '/images/lab/sub/d2.img' => 'file',
];
$fs = new FakeSshFs();
$fs->tree = $roots = ['/' => 'dir', '/images' => 'dir'];
$fs->tree += $nas;
$fs->liesOnDirs = true;
list($answer, $error) = tryDelete($fs, '/images/lab');
$t->check('a server that answers OK and removes nothing: the folder is emptied', '' === $error && true === $answer);
$t->check('and nothing is left on the NAS', array_keys($roots) === $fs->paths());
$fs->tree = $roots + $nas;
$fs->passes = 0;
$fs->refuse = ['/images/lab/sub/d2.img'];
list($answer, $error) = tryDelete($fs, '/images/lab');
$t->check('the same server and a file that stays: false', '' === $error && false === $answer);

/*
 * 3c. A link goes, and its target is never listed (#2613).
 */
$fs = new class extends FakeSshFs {
    public $listed = [];
    public function listDir($remote_dir)
    {
        $this->listed[] = $remote_dir;
        return parent::listDir($remote_dir);
    }
    /** @phpstan-impure */
    public function walked(string $path): bool
    {
        return in_array($path, $this->listed, true);
    }
};
$fs->tree = $roots + ['/images/link' => 'link'];
list($answer, $error) = tryDelete($fs, '/images/link');
$t->check('a link is removed', '' === $error && true === $answer && array_keys($roots) === $fs->paths());
$fs->tree = $roots + ['/images/link' => 'link'];
$fs->refuse = ['/images/link'];
$fs->listed = [];
list($answer, $error) = tryDelete($fs, '/images/link');
$t->check('a link that cannot be removed is not walked', false === $answer && !$fs->walked('/images/link'));

/*
 * 4. One unremovable file inside an otherwise removable directory. The
 *    directory must not be reported as deleted, and the pass count must stay
 *    bounded even though part of the work succeeded.
 */
$fs = new FakeSshFs();
$fs->tree = [
    '/images/part' => 'dir',
    '/images/part/ok.img' => 'file',
    '/images/part/locked.img' => 'file',
];
$fs->refuse = ['/images/part/locked.img'];

list($answer, $error) = tryDelete($fs, '/images/part');
$t->check(
    'a partially removable directory terminates',
    '' === $error
);
$t->check(
    'a partially removable directory answers false',
    false === $answer
);
$t->check(
    'the file that could be removed still was',
    !isset($fs->tree['/images/part/ok.img'])
);

/*
 * 5. Nothing to do. A path that is not there is not a failure -- the caller
 *    wanted it gone and it is gone.
 */
$roots = ['/' => 'dir', '/images' => 'dir'];
$fs = new FakeSshFs();
$fs->tree = $roots;
list($answer, $error) = tryDelete($fs, '/images/never-existed');
$t->check(
    'a missing path answers true without touching anything',
    '' === $error && true === $answer && array_keys($roots) === $fs->paths()
);
list($answer, $error) = tryDelete($fs, '/images/gone/deeper/file');
$t->check('a path whose parent folders are gone too answers true', '' === $error && true === $answer);

/*
 * 5b. A session that is gone answers false to every lookup, as a missing path
 *     does. The path can still be there, so the answer is false (#3494).
 */
$fs = new FakeSshFs();
$fs->tree = $roots + ['/images/kept' => 'dir', '/images/kept/d1.img' => 'file'];
$fs->dropAfter = 0;
list($answer, $error) = tryDelete($fs, '/images/kept');
$t->check('the session is gone before the delete: false, not "already gone"', '' === $error && false === $answer);
$fs->dropAfter = 1;
$fs->passes = 0;
$fs->refuse = ['/images/kept', '/images/kept/d1.img'];
list($answer, $error) = tryDelete($fs, '/images/kept');
$t->check(
    'the session goes away during the delete: false, and the folder is still there',
    '' === $error && false === $answer && in_array('/images/kept', $fs->paths(), true)
);
// The lookup fails, and the parent lists the name: it is there.
$fs = new class extends FakeSshFs {
    public function sftp_lstat($path)
    {
        return '/images/kept' === $path ? false : parent::sftp_lstat($path);
    }
};
$fs->tree = $roots + ['/images/kept' => 'dir'];
$t->check('a path that the parent still lists is not gone', false === $fs->isGone('/images/kept') && true === $fs->isGone('/images/other'));
$fs = new FakeSshFs();
$fs->tree = ['/' => 'dir', '/srv' => 'dir', '/srv/images' => 'file'];
$t->check('a parent that cannot be listed and is still there: not gone', false === $fs->isGone('/srv/images/kept'));

/*
 * 6. The return type itself. filedeleter.class.php tests
 *    `!self::$FOGSSH->delete($deleteFile)` to decide whether to report a failed
 *    removal; while delete() returned $this that branch could never run, so
 *    every failure was reported as a success. Pinned here because it is a
 *    contract between two files.
 */
$fs = new FakeSshFs();
$fs->tree = ['/images/locked' => 'file'];
$fs->refuse = ['/images/locked'];
list($answer, $error) = tryDelete($fs, '/images/locked');
$t->check(
    'delete() returns a bool, not a fluent $this',
    '' === $error && is_bool($answer)
);

$t->finish();
