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

$t->finish();
