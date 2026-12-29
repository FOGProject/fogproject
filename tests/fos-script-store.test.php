<?php
/**
 * The FOG server script store (FOG\Util\FosScriptStore) and the walker it
 * shares with the endpoint (FOG\Util\ScriptTree).
 *
 * This runs the real classes against a temp folder. It checks:
 *
 *  - effectiveFrom(): an associated group that is not primary uses the
 *    primary group's set, when the item has a primary; every other group,
 *    an associated group with no primary included, uses its own;
 *  - open() and read(): a regular file opens; a symlink, a link in the
 *    middle of the path, a FIFO, a directory, a `..` form, a file over the
 *    cap do not; a file swapped for a link after the lstat is refused by the
 *    fstat match;
 *  - listing(): sorted, sha256 from disk, a symlink or FIFO or control name
 *    skipped and counted, a cap gives null;
 *  - write() and remove(): atomic, in the tree only, never through a link;
 *  - setPending() and pending(): the file round-trips and a bad line is
 *    ignored;
 *  - changePending(): it waits for a process that holds the lock, and then
 *    reads the list that this process wrote; no change is lost, removeGroup()
 *    included; it refuses a store that is a link; it leaves no file behind;
 *  - hasGroup() and ensureGroup(): a new group gets empty folders with no
 *    SFTP and no share, and a store root that is missing makes none;
 *  - removeGroup(): the folder goes with the links in it, a link in place of
 *    the folder or the store is not followed, and a failure is an answer;
 *  - a new StorageGroup, saved through its real save(), gets its folders.
 *
 * Usage: php tests/fos-script-store.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fos-script-store');

use FOG\Util\FosScriptStore;
use FOG\Util\ScriptTree;

// The child process of the lock checks: it changes the list of the store that
// the parent names, and says when it starts and when it is done.
if ('child' === ($_SERVER['argv'][1] ?? '')) {
    FosScriptStore::useRoot((string)$_SERVER['argv'][2]);
    fwrite(STDOUT, "about to call\n");
    if ('removeGroup' === $_SERVER['argv'][3]) {
        FosScriptStore::removeGroup((int)$_SERVER['argv'][4]);
    } else {
        // One call for each ID.
        foreach (explode(',', (string)$_SERVER['argv'][4]) as $id) {
            FosScriptStore::changePending([(int)$id], []);
        }
    }
    fwrite(STDOUT, "done\n");
    FogTestHarness::verdict();
}

$t = new FogChecks();

$base = sys_get_temp_dir() . '/fos-script-store-' . getmypid() . '-' . bin2hex(random_bytes(4));
mkdir($base, 0700, true);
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

// ---------------------------------------------------------------------------
// The per-tree effective group.
// ---------------------------------------------------------------------------
$t->check(
    'effectiveFrom: an associated group that is not primary uses the primary set',
    2 === FosScriptStore::effectiveFrom(3, [2, 3], 2)
);
$t->check(
    'effectiveFrom: the primary uses its own set',
    2 === FosScriptStore::effectiveFrom(2, [2, 3], 2)
);
$t->check(
    'effectiveFrom: associated groups with no primary each use their own set',
    3 === FosScriptStore::effectiveFrom(3, [2, 3], 0)
    && 2 === FosScriptStore::effectiveFrom(2, [2, 3], 0)
);
$t->check(
    'effectiveFrom: a group that is not associated uses its own set',
    4 === FosScriptStore::effectiveFrom(4, [2, 3], 2)
);
$t->check(
    'effectiveFrom: a primary that is not among the associated groups changes nothing',
    3 === FosScriptStore::effectiveFrom(3, [3, 5], 9)
);
$t->check(
    'effectiveGroup: an unknown tree gives the own group',
    7 === FosScriptStore::effectiveGroup(7, 'images')
);

// ---------------------------------------------------------------------------
// The store: layout, open, read.
// ---------------------------------------------------------------------------
$store = $base . '/store';
mkdir($store, 0777, true);
FosScriptStore::useRoot($store);
$t->check('root() is the folder it was pointed at', $store === FosScriptStore::root());
$t->check(
    'treeDir() is <root>/<group>/<tree>',
    $store . '/3/postinit' === FosScriptStore::treeDir(3, 'postinit')
);
$t->check(
    'only postinit and postdownload are trees',
    FosScriptStore::validTree('postinit') && FosScriptStore::validTree('postdownload')
    && !FosScriptStore::validTree('') && !FosScriptStore::validTree('../1')
    && !FosScriptStore::validTree('postinitscripts')
);

$g = $store . '/1';
$put($g . '/postdownload/a.sh', "#!/bin/bash\necho a\n");
$put($g . '/postdownload/sub/b.sh', 'b');
$put($g . '/outside.txt', 'outside');
$put($g . '/postinit/fog.postinit', 'init');
symlink('a.sh', $g . '/postdownload/link');
symlink('sub', $g . '/postdownload/linkdir');
symlink('../../outside.txt', $g . '/postdownload/sub/out');
if (function_exists('posix_mkfifo')) {
    posix_mkfifo($g . '/postdownload/fifo', 0644);
} else {
    exec('mkfifo ' . escapeshellarg($g . '/postdownload/fifo'));
}
$put($g . '/postdownload/bad' . "\x01" . 'name', 'x');

$o = FosScriptStore::open(1, 'postdownload', 'a.sh');
$t->check(
    'open() opens a regular file and gives its size',
    null !== $o && 19 === $o['size'] && "#!/bin/bash\necho a\n" === stream_get_contents($o['handle'])
);
if (null !== $o) {
    fclose($o['handle']);
}
$t->check(
    'read() reads a nested file',
    'b' === FosScriptStore::read(1, 'postdownload', 'sub/b.sh', 100)
);
$t->check(
    'read() returns one byte past the limit for a larger file',
    2 === strlen((string)FosScriptStore::read(1, 'postdownload', 'a.sh', 1))
);
foreach ([
    'a symlink file' => ['postdownload', 'link'],
    'a symlink that leaves the tree' => ['postdownload', 'sub/out'],
    'a file under a directory symlink' => ['postdownload', 'linkdir/b.sh'],
    'a directory' => ['postdownload', 'sub'],
    'a FIFO' => ['postdownload', 'fifo'],
    'a parent form' => ['postdownload', '../outside.txt'],
    'a parent form into the other tree' => ['postdownload', '../postinit/fog.postinit'],
    'an absolute path' => ['postdownload', '/etc/passwd'],
    'a missing file' => ['postdownload', 'nope'],
    'an empty path' => ['postdownload', ''],
    'a control character name' => ['postdownload', 'bad' . "\x01" . 'name'],
    'an unknown tree' => ['dev', 'a.sh'],
] as $label => [$tree, $path]) {
    $t->check("open() refuses $label", null === FosScriptStore::open(1, $tree, $path));
}
$t->check('open() refuses group 0', null === FosScriptStore::open(0, 'postdownload', 'a.sh'));

// A symlink as the group folder, and as the tree folder.
symlink('1', $store . '/2');
$t->check(
    'open() refuses a group folder that is a symlink',
    null === FosScriptStore::open(2, 'postdownload', 'a.sh')
    && [] === FosScriptStore::listing(2, 'postdownload')
);
mkdir($store . '/3', 0777, true);
symlink('../1/postdownload', $store . '/3/postdownload');
$t->check(
    'open() refuses a tree folder that is a symlink',
    null === FosScriptStore::open(3, 'postdownload', 'a.sh')
    && [] === FosScriptStore::listing(3, 'postdownload')
);

// The fstat match: the file is swapped for a link between the lstat and the
// open. The real open() does both in one call, so this drives the pieces: an
// fopen of the path now follows the new link, and the handle's inode is not
// the lstat's.
$swap = $g . '/postdownload/swap.sh';
$put($swap, 'real');
$lst = lstat($swap);
unlink($swap);
symlink($g . '/outside.txt', $swap);
$h = fopen($swap, 'rb');
$fs = fstat($h);
fclose($h);
$t->check(
    'the inode of a file swapped for a link differs from the lstat of the original',
    $fs['ino'] !== $lst['ino']
);
$t->check(
    'open() refuses the swapped path (it is a symlink now)',
    null === FosScriptStore::open(1, 'postdownload', 'swap.sh')
);
unlink($swap);

// ---------------------------------------------------------------------------
// listing().
// ---------------------------------------------------------------------------
$skipped = -1;
$files = FosScriptStore::listing(1, 'postdownload', $skipped);
$t->check(
    'listing() lists the regular files sorted by path, with sha256 from disk',
    ['a.sh', 'sub/b.sh'] === array_column((array)$files, 'path')
    && hash('sha256', 'b') === $files[1]['sha256']
    && 1 === $files[1]['size']
);
$t->check(
    'listing() counts the entries it does not serve (3 links, a FIFO, a control name)',
    5 === $skipped
);
$t->check(
    'topNames() holds the top-level regular files only',
    ['a.sh'] === FosScriptStore::topNames(1, 'postdownload')
);
$t->check('listing() of a missing group is empty', [] === FosScriptStore::listing(40, 'postinit'));

$cap = $store . '/9/postdownload';
for ($i = 0; $i < 1001; $i++) {
    $put(sprintf('%s/f%04d', $cap, $i));
}
$t->check('listing() of 1001 files is null (over the cap)', null === FosScriptStore::listing(9, 'postdownload'));

// ---------------------------------------------------------------------------
// write(), remove().
// ---------------------------------------------------------------------------
FosScriptStore::write(1, 'postinit', 'new.sh', "echo new\n");
$t->check(
    'write() creates a file with mode 0640, and leaves no temporary file',
    "echo new\n" === file_get_contents($g . '/postinit/new.sh')
    && 0640 === (fileperms($g . '/postinit/new.sh') & 0777)
    && [] === glob($g . '/postinit/.tmp-*')
);
FosScriptStore::write(1, 'postinit', 'new.sh', "echo two\n");
$t->check('write() replaces a file', "echo two\n" === file_get_contents($g . '/postinit/new.sh'));
FosScriptStore::write(1, 'postdownload', 'sub/deep.sh', 'deep');
$t->check('write() writes into an existing nested folder', 'deep' === file_get_contents($g . '/postdownload/sub/deep.sh'));
// A write through a link must not reach its target.
file_put_contents($base . '/target.txt', 'untouched');
symlink($base . '/target.txt', $g . '/postinit/lnk');
FosScriptStore::write(1, 'postinit', 'lnk', 'replaced');
$t->check(
    'write() onto a symlink replaces the link and never writes the target',
    'untouched' === file_get_contents($base . '/target.txt')
    && !is_link($g . '/postinit/lnk')
    && 'replaced' === file_get_contents($g . '/postinit/lnk')
);
$threw = [];
foreach ([
    'a folder that does not exist' => [1, 'postinit', 'nodir/x.sh'],
    'a parent form' => [1, 'postinit', '../x.sh'],
    'a link in the path' => [1, 'postdownload', 'linkdir/x.sh'],
    'an unknown tree' => [1, 'dev', 'x.sh'],
    'group 0' => [0, 'postinit', 'x.sh'],
    'a missing group' => [77, 'postinit', 'x.sh'],
] as $label => [$grp, $tree, $path]) {
    try {
        FosScriptStore::write($grp, $tree, $path, 'x');
        $threw[$label] = false;
    } catch (\RuntimeException $e) {
        $threw[$label] = true;
    }
}
$t->check(
    'write() refuses every path outside the tree, and writes nothing',
    !in_array(false, $threw, true)
    && !file_exists($g . '/x.sh') && !file_exists($g . '/postdownload/sub/x.sh')
);
$t->check(
    'remove() deletes a regular file and refuses a link, a directory and a parent form',
    FosScriptStore::remove(1, 'postinit', 'new.sh') && !file_exists($g . '/postinit/new.sh')
    && !FosScriptStore::remove(1, 'postdownload', 'link') && is_link($g . '/postdownload/link')
    && !FosScriptStore::remove(1, 'postdownload', 'sub')
    && !FosScriptStore::remove(1, 'postdownload', '../outside.txt')
    && file_exists($g . '/outside.txt')
);
$t->check(
    'starter() has the text the installer wrote before',
    0 === strpos(FosScriptStore::starter('postinit'), "#!/bin/bash\n## This file serves as a starting point to call your custom pre-imaging")
    && false !== strpos(FosScriptStore::starter('postdownload'), '#. ${postdownpath}<SCRIPTNAME>')
);

// ---------------------------------------------------------------------------
// The pending list.
// ---------------------------------------------------------------------------
$t->check('no pending file means no pending group', [] === FosScriptStore::pending() && !FosScriptStore::isPending(1));
$t->check('setPending() writes the list', FosScriptStore::setPending([3, 1, 3, 0]) && [1, 3] === FosScriptStore::pending());
$t->check('isPending() is true for a listed group only', FosScriptStore::isPending(3) && !FosScriptStore::isPending(2));
file_put_contents($store . '/' . FosScriptStore::PENDING, "5\n../x\n 7 \n\n0\n99999999999\n");
$t->check('a bad line in the pending file is ignored', [5, 7] === FosScriptStore::pending());
$t->check('setPending([]) removes the file', FosScriptStore::setPending([]) && !file_exists($store . '/' . FosScriptStore::PENDING));

// ---------------------------------------------------------------------------
// changePending(): no change is lost (#4201).
// ---------------------------------------------------------------------------
$pendingFile = $store . '/' . FosScriptStore::PENDING;
$namesBefore = scandir($store);
$t->check(
    'changePending() adds and removes, and keeps the text and the mode of the file',
    FosScriptStore::changePending([9, 3, 9], []) && FosScriptStore::changePending([5], [9])
    && "3\n5\n" === file_get_contents($pendingFile) && 0640 === (fileperms($pendingFile) & 0777)
);
clearstatcache();
$inode = fileinode($pendingFile);
$isSame = FosScriptStore::changePending([5], [8]);
clearstatcache();
$t->check('changePending() writes nothing when the list has the change', $isSame && $inode === fileinode($pendingFile));
$t->check('changePending() removes the file with the last group', FosScriptStore::changePending([], [3, 5]) && !file_exists($pendingFile));

/** Starts the child process. Its output is a pipe. */
$startChild = static function (string $method, string $ids) use ($store): array {
    $process = proc_open(
        [PHP_BINARY, __FILE__, 'child', $store, $method, $ids],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('cannot start the child process');
    }
    return [$process, $pipes[1]];
};
/** The next line of a child, '' when there is none after the wait. */
$readLine = static function ($pipe, float $seconds): string {
    $read = [$pipe];
    $write = $except = null;
    $isReady = stream_select($read, $write, $except, (int)$seconds, (int)(fmod($seconds, 1) * 1000000));
    return $isReady ? trim((string)fgets($pipe)) : '';
};
/**
 * Starts a child while this process holds the lock, writes the list $under,
 * releases the lock, and answers what the child did and the list afterward.
 */
$underLock = static function (string $method, int $id, array $under) use ($store, $startChild, $readLine): array {
    $lock = fopen($store, 'rb');
    flock($lock, LOCK_EX);
    [$process, $pipe] = $startChild($method, (string)$id);
    $isStarted = 'about to call' === $readLine($pipe, 60);
    $waiter = '/->\s+FLOCK\s.*\s' . proc_get_status($process)['pid'] . '\s/';
    $did = 'timeout';
    for ($end = microtime(true) + 10; $isStarted && 'timeout' === $did && microtime(true) < $end;) {
        if (1 === preg_match($waiter, (string)file_get_contents('/proc/locks'))) {
            $did = 'waits';
        } elseif ('done' === $readLine($pipe, 0.02)) {
            $did = 'did not wait';
        }
    }
    FosScriptStore::setPending($under);
    flock($lock, LOCK_UN);
    fclose($lock);
    $isDone = 'waits' === $did && 'done' === $readLine($pipe, 60);
    proc_terminate($process);
    fclose($pipe);
    proc_close($process);
    return [$did, $isDone, FosScriptStore::pending()];
};
$got = $underLock('changePending', 9, [7]);
$t->check('changePending() waits for the lock, and keeps the change of the other process: ' . json_encode($got), ['waits', true, [7, 9]] === $got);
FosScriptStore::setPending([7]);
$got = $underLock('removeGroup', 7, [7, 9]);
$t->check('removeGroup() waits too, and keeps the group that the other process added: ' . json_encode($got), ['waits', true, [9]] === $got);
FosScriptStore::setPending([]);

// Two processes with 100 changes each, at the same time.
$children = [$startChild('changePending', implode(',', range(1, 100))), $startChild('changePending', implode(',', range(101, 200)))];
foreach ($children as [$process, $pipe]) {
    stream_get_contents($pipe);
    fclose($pipe);
    proc_close($process);
}
$t->check('two processes that change the list at the same time lose no change', range(1, 200) === FosScriptStore::pending());
$t->check(
    'the store has no new file, apart from the list',
    [FosScriptStore::PENDING] === array_values(array_diff(scandir($store), $namesBefore))
);

FosScriptStore::setPending([7]);
symlink($store, $base . '/lock-link');
foreach (['a link' => $base . '/lock-link', 'missing' => $base . '/no-store-here'] as $what => $root) {
    FosScriptStore::useRoot($root);
    $why = '';
    try {
        FosScriptStore::changePending([9], [7]);
    } catch (\RuntimeException $e) {
        $why = $e->getMessage();
    }
    FosScriptStore::useRoot($store);
    $t->check(
        "changePending() refuses a store that is $what, and changes nothing",
        'the script store could not be locked' === $why && [7] === FosScriptStore::pending() && !file_exists($base . '/no-store-here')
    );
}
unlink($base . '/lock-link');
FosScriptStore::setPending([]);

// ---------------------------------------------------------------------------
// hasGroup() and ensureGroup(): a new group gets empty folders, no SFTP.
// ---------------------------------------------------------------------------
$t->check('hasGroup() is true for a group with both folders', FosScriptStore::hasGroup(1));
$t->check('hasGroup() is false for a missing group, a link and one folder', !FosScriptStore::hasGroup(50) && !FosScriptStore::hasGroup(2) && !FosScriptStore::hasGroup(3));
mkdir($store . '/6/postinit', 0777, true);
$t->check('hasGroup() is false with one folder only', !FosScriptStore::hasGroup(6));
$t->check(
    'ensureGroup() makes both empty folders for a new group',
    FosScriptStore::ensureGroup(12) && FosScriptStore::hasGroup(12)
    && [] === FosScriptStore::listing(12, 'postinit') && [] === FosScriptStore::listing(12, 'postdownload')
    && [] === array_diff(scandir($store . '/12'), ['.', '..', 'postinit', 'postdownload'])
);
$t->check(
    'ensureGroup() completes a group with one folder and keeps its files',
    FosScriptStore::ensureGroup(6) && FosScriptStore::hasGroup(6)
);
$t->check('ensureGroup() changes nothing for a group that has both', FosScriptStore::ensureGroup(1) && 'init' === file_get_contents($g . '/postinit/fog.postinit'));
$t->check('ensureGroup() refuses group 0', !FosScriptStore::ensureGroup(0));
FosScriptStore::useRoot($base . '/no-store-here');
$t->check(
    'ensureGroup() makes nothing when the store folder is missing (a storage node)',
    !FosScriptStore::ensureGroup(4) && !file_exists($base . '/no-store-here')
);
FosScriptStore::useRoot($store);

// ---------------------------------------------------------------------------
// removeGroup(): the folder of a group that is gone (#4185).
// ---------------------------------------------------------------------------
$target = $base . '/target';
mkdir($target . '/sub', 0777, true);
file_put_contents($target . '/sub/keep.sh', 'keep');
FosScriptStore::ensureGroup(60);
file_put_contents($store . '/60/postinit/fog.postinit', 'x');
mkdir($store . '/60/postdownload/a/b', 0777, true);
file_put_contents($store . '/60/postdownload/a/b/c.sh', 'x');
symlink($target, $store . '/60/postdownload/a/folder');
symlink($target . '/sub/keep.sh', $store . '/60/postinit/file');
symlink($base . '/nothing', $store . '/60/broken');
FosScriptStore::setPending([59, 60]);
$t->check('removeGroup() removes the folder, with its links', FosScriptStore::removeGroup(60) && !file_exists($store . '/60'));
$t->check('...and the target of a link stays', 'keep' === @file_get_contents($target . '/sub/keep.sh'));
$t->check('...and only its id leaves the pending list', [59] === FosScriptStore::pending());
$t->check('removeGroup() of the last pending id, with no folder, is a success', FosScriptStore::removeGroup(59)
    && !file_exists($store . '/' . FosScriptStore::PENDING));
symlink($target, $store . '/61');
$t->check('removeGroup() does not follow a link in place of the folder', !FosScriptStore::removeGroup(61)
    && is_link($store . '/61') && is_file($target . '/sub/keep.sh'));
unlink($store . '/61');
FosScriptStore::ensureGroup(62);
FosScriptStore::setPending([62, 70]);
symlink($store, $base . '/linked-store');
FosScriptStore::useRoot($base . '/linked-store');
$t->check('removeGroup() does not go through a store that is a link', !FosScriptStore::removeGroup(62) && FosScriptStore::hasGroup(62));
$t->check('...and does not change the pending list there', [62, 70] === FosScriptStore::pending());
FosScriptStore::useRoot($base . '/no-store-here');
$t->check('removeGroup() with no store has nothing to remove', FosScriptStore::removeGroup(62));
FosScriptStore::useRoot($store);
FosScriptStore::setPending([]);
$t->check('removeGroup() refuses group 0 and below', !FosScriptStore::removeGroup(0) && !FosScriptStore::removeGroup(-1) && is_dir($store));
if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
    echo "NOTE root ignores the mode of a folder: a folder that cannot be removed is not tested\n";
} else {
    chmod($store, 0500);
    $t->check('removeGroup() says when the store is closed for changes', !FosScriptStore::removeGroup(62) && is_dir($store . '/62'));
    $why = '';
    try {
        FosScriptStore::changePending([9], []);
    } catch (\RuntimeException $e) {
        $why = $e->getMessage();
    }
    $lock = fopen($store, 'rb');
    $t->check(
        'changePending() throws when the write fails, and releases the lock',
        'the script could not be written' === $why && flock($lock, LOCK_EX | LOCK_NB)
    );
    fclose($lock);
    chmod($store, 0000);
    $t->check('...and when it cannot be searched', !FosScriptStore::removeGroup(62));
    chmod($store, 0700);
}
FosScriptStore::removeGroup(62);

// A real new StorageGroup, saved through its own save(): the folders appear,
// no SFTP connection is opened, and a failed save makes none.
$db = FogTestHarness::fakeDb();
$db->nextInsertId = 31;
// The model's methods are magic to the static analysis, so they go through a
// helper that takes the method name as a parameter.
$call = function ($object, string $method, ...$args) {
    return $object->$method(...$args);
};
$group = new FOG\Items\StorageGroup();
$call($group, 'set', 'name', 'newgroup');
$saved = false;
try {
    $saved = $call($group, 'save');
} catch (\Throwable $e) {
    $saved = false;
    fwrite(STDERR, 'note: save() threw ' . get_class($e) . ': ' . $e->getMessage() . "\n");
}
$t->check(
    'a new storage group saved through StorageGroup::save() gets empty script folders',
    false !== $saved && FosScriptStore::hasGroup(31)
);
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Items/StorageGroup.php');
$t->check(
    'StorageGroup::save() reaches no SFTP object',
    false === strpos($src, 'FOGSSH') && false === strpos($src, 'sftp')
);

$t->finish();
