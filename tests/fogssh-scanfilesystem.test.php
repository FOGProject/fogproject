<?php
/**
 * FOGSSH::scanFilesystem() returns full paths for a nested tree, and lists a
 * symlink as an entry without walking into it (#2606).
 *
 * The old code prefixed the recursion's full paths a second time, so a file two
 * levels down came back as /a/b//a/b/c/file, and called closedir() on a failed
 * opendir(). A symlink stays listed: delete() unlinks it from that list.
 *
 * The function reads "ssh2.sftp://<sftp><path>" through PHP's directory
 * functions. This test registers a stream wrapper under that protocol name that
 * maps the path onto a local temp tree, so the real scanFilesystem() runs with
 * no ssh2 extension and no server. The wrapper reports a symlink through
 * url_stat() with the STREAM_URL_STAT_LINK flag, as the real wrapper does for
 * filetype().
 *
 * It also runs listDir() and delete() on "/", and isGone() on what is directly
 * in it (#3682).
 *
 * Usage: php tests/fogssh-scanfilesystem.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fogssh-scanfilesystem');

$t = new FogChecks();

/**
 * Maps ssh2.sftp://<path> onto a local root directory.
 */
class LocalSftpWrapper
{
    /** @var string local directory the remote "/" maps to */
    public static $root = '';

    /** @var resource|false */
    private $_dh;

    public $context;

    private static function _local($url)
    {
        return self::$root . substr($url, strlen('ssh2.sftp://'));
    }

    public function url_stat($path, $flags)
    {
        $local = self::_local($path);
        if ($flags & STREAM_URL_STAT_LINK) {
            return @lstat($local);
        }

        return @stat($local);
    }

    public function dir_opendir($path, $options)
    {
        // The wrapper of the ssh2 extension opens "/." and not "/" (#3682).
        if ('' === rtrim(substr($path, strlen('ssh2.sftp://')), '/')) {
            return false;
        }
        $this->_dh = @opendir(self::_local($path));

        return false !== $this->_dh;
    }

    public function dir_readdir()
    {
        return readdir($this->_dh);
    }

    public function dir_rewinddir()
    {
        rewinddir($this->_dh);

        return true;
    }

    public function dir_closedir()
    {
        closedir($this->_dh);

        return true;
    }
}

/**
 * The real class with the connection step removed. sftp() would call
 * ssh2_sftp(); the wrapper needs no handle, so the URL prefix stays empty.
 */
class LocalScanFOGSSH extends \FOG\Net\FOGSSH
{
    public function sftp()
    {
    }

    /**
     * delete() reaches ssh2_sftp_lstat/rmdir/unlink through __call. Map the
     * three onto the local tree: lstat never follows a link, as on the wire.
     */
    /** @var string[] remote paths whose rmdir and unlink both fail */
    public $refuse = [];

    public function __call($func, $args)
    {
        $local = LocalSftpWrapper::$root . $args[0];
        if (in_array($args[0], $this->refuse, true)
            && in_array($func, ['sftp_rmdir', 'sftp_unlink'], true)
        ) {
            return false;
        }
        switch ($func) {
            case 'sftp_realpath':
                $real = realpath($local);
                return false === $real ? false : substr($real, strlen(LocalSftpWrapper::$root));
            case 'sftp_lstat':
                return @lstat($local);
            case 'sftp_stat':
                return @stat($local);
            case 'sftp_rmdir':
                return @rmdir($local);
            case 'sftp_unlink':
                return @unlink($local);
        }
        throw new \BadMethodCallException($func);
    }
}

// The ssh2 extension, when loaded, has registered this protocol already.
if (in_array('ssh2.sftp', stream_get_wrappers(), true)) {
    stream_wrapper_unregister('ssh2.sftp');
}
stream_wrapper_register('ssh2.sftp', 'LocalSftpWrapper');

// tempnam() gives a unique name; the file is swapped for a directory.
$root = tempnam(sys_get_temp_dir(), 'fog-scanfs-');
unlink($root);
mkdir($root, 0700);
LocalSftpWrapper::$root = $root;
mkdir($root . '/a/b', 0700, true);
touch($root . '/a/top.txt');
touch($root . '/a/b/deep.txt');
// A link to a directory (a loop back into the tree) and a link to a file.
symlink($root . '/a', $root . '/a/loop');
symlink($root . '/a/top.txt', $root . '/a/b/alias.txt');
register_shutdown_function(function () use ($root) {
    // Remove the whole tree. CHILD_FIRST empties each directory before its
    // rmdir; a symlink is unlinked, never followed.
    $it = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $entry) {
        $path = $entry->getPathname();
        is_dir($path) && !is_link($path) ? @rmdir($path) : @unlink($path);
    }
    @rmdir($root);
});

$fs = new LocalScanFOGSSH();
$found = $fs->scanFilesystem('/a');
sort($found);

$t->check(
    'a two-level tree returns each entry once, with a single prefix',
    ['/a/b/alias.txt', '/a/b/deep.txt', '/a/loop', '/a/top.txt'] === $found
);
$t->check(
    'no returned path holds a doubled separator',
    [] === preg_grep('#//#', $found)
);
$t->check(
    'a symlink is listed as an entry and never walked into',
    [] === preg_grep('#^/a/loop/#', $found)
);
$t->check(
    'a path that does not exist returns an empty list',
    [] === $fs->scanFilesystem('/nope')
);
mkdir($root . '/.fog-pools-7', 0700);
file_put_contents($root . '/.fog-pools-7/keep', 'fixture image');
symlink($root . '/.fog-pools-7', $root . '/pool-link');
$t->check('scan rejects a path that resolves into an alias', [] === $fs->scanFilesystem('/pool-link'));
$t->check('size rejects a path that resolves into an alias', 0 === $fs->size('/pool-link'));
$t->check('delete rejects a file whose parent resolves into an alias', false === $fs->delete('/pool-link/keep'));
$t->check('the alias data remains intact', 'fixture image' === file_get_contents($root . '/.fog-pools-7/keep'));

// delete() must unlink a link itself, dangling or not, and never its target
// (#2613). exists() follows a link, so a dangling one used to be skipped and
// the directory's rmdir then failed.
mkdir($root . '/d', 0700);
touch($root . '/outside.txt');
touch($root . '/d/plain.txt');
symlink($root . '/gone-target', $root . '/d/dangling');
symlink($root . '/outside.txt', $root . '/d/to-outside');
$t->check('delete() of a dir holding links returns true', true === $fs->delete('/d'));
$t->check(
    'the dir and both links are gone',
    !file_exists($root . '/d') && !is_link($root . '/d/dangling')
        && !is_link($root . '/d/to-outside')
);
$t->check('the link target outside the dir is untouched', is_file($root . '/outside.txt'));
symlink($root . '/gone-target', $root . '/lone');
$t->check(
    'delete() of a dangling link itself removes it',
    true === $fs->delete('/lone') && !is_link($root . '/lone')
);

// A link to a directory inside a deleted dir: the link goes, the target and
// its file stay (#2613).
mkdir($root . '/tgt', 0700);
touch($root . '/tgt/inner.txt');
mkdir($root . '/e', 0700);
symlink($root . '/tgt', $root . '/e/dirlink');
$t->check('delete() of a dir holding a dir link returns true', true === $fs->delete('/e'));
$t->check(
    'the dir link target and its file are intact',
    is_file($root . '/tgt/inner.txt') && !file_exists($root . '/e')
);

// A top-level link to a directory that cannot be unlinked (parent not
// writable): delete() must return false and leave the target alone, not walk
// the link and empty the directory it points to.
symlink($root . '/tgt', $root . '/toplink');
$fs->refuse = ['/toplink'];
$t->check('an unremovable top-level dir link returns false', false === $fs->delete('/toplink'));
$t->check(
    'and the target directory still holds its file',
    is_file($root . '/tgt/inner.txt') && is_link($root . '/toplink')
);

// Nested directories go depth first (#3494), an empty one too. A link deep in
// the tree goes itself; its target stays.
$nest = static function () use ($root) {
    mkdir($root . '/n/a/b', 0700, true);
    mkdir($root . '/n/a/empty', 0700);
    touch($root . '/n/top.img');
    touch($root . '/n/a/mid.img');
    touch($root . '/n/a/b/deep.img');
    symlink($root . '/tgt', $root . '/n/a/b/dirlink');
};
$nest();
$fs->refuse = [];
$t->check('delete() of a tree with nested directories returns true', true === $fs->delete('/n'));
$t->check(
    'the whole tree is gone, and the target of a link deep in it is untouched',
    !file_exists($root . '/n') && is_file($root . '/tgt/inner.txt')
);
// One entry deep in the tree cannot be removed: false, and what holds it stays.
$nest();
$fs->refuse = ['/n/a/b/deep.img'];
$t->check('delete() of a tree with one entry that stays returns false', false === $fs->delete('/n'));
$t->check('the entry that stays is still there', is_file($root . '/n/a/b/deep.img'));

// FileDeleter's gate must see a dangling link. The daemon needs a database
// and an SSH node, so its source is pinned: the gate is isGone(). What
// isGone() says of a dangling link is run here.
$src = file_get_contents(__DIR__ . '/../packages/web/src/Service/FileDeleter.php');
$t->check(
    'FileDeleter gates the delete on isGone(), not exists()',
    false !== strpos($src, 'elseif (self::$FOGSSH->isGone($deleteFile))')
        && false === strpos($src, 'FOGSSH->exists($deleteFile)')
);
symlink($root . '/no-such-target', $root . '/dangling');
$t->check('a dangling link is not gone', false === $fs->isGone('/dangling'));
unlink($root . '/dangling');
$t->check('the same path is gone once the link is removed', true === $fs->isGone('/dangling'));

// "/" itself, for a node whose image folder is "/". An empty path is the
// parent of an image directly in it (#3682).
$here = array_values(array_diff(scandir($root), ['.', '..']));
foreach (['/', ''] as $path) {
    $t->check("listDir('$path') lists the root", $here === $fs->listDir($path));
    $t->check(
        "delete('$path') refuses and removes nothing",
        false === $fs->delete($path) && $here === array_values(array_diff(scandir($root), ['.', '..']))
    );
}
$t->check('a folder that cannot be listed is still null', null === $fs->listDir('/nope'));
// The path of a node can be wrong for an SFTP user that is locked into one
// folder. Its first folder is then not in "/", and that says nothing.
foreach (['/volume1/f.exe', '/volume1/snapins/f.exe', '/volume1//snapins/f.exe', '//volume1/f.exe'] as $path) {
    $t->check("$path: its first folder is not in \"/\", so it is not gone", false === $fs->isGone($path));
}
$t->check('a file whose folder is gone from a folder that is there is gone', true === $fs->isGone('/a/nope/f.exe'));

$t->finish();
