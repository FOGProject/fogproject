<?php
/**
 * The SSH session of the WIM import tests (#3574), on the local disk.
 *
 * Load it after FogTestHarness::boot(): the class it extends comes from the
 * autoloader. FOGSSH::readRange() is the real one.
 *
 * PHP version 7.4+
 */

use FOG\Net\FOGSSH;

/** The session to the node. Each call can fail, by the name in $fail. */
class WidSsh extends FOGSSH
{
    /** @var string the call that fails, '' for none */
    public static $fail = '';
    /** @var callable|null runs once, at the first read of the file */
    public static $onRead;
    /** @var int the connects */
    public static $connects = 0;
    /** @var int the sessions that are open */
    public static $open = 0;
    /** @var int the reads of the file */
    public static $reads = 0;
    /** @var bool the session is dead until the next connect */
    public static $dropped = false;

    /**
     * Was a session opened since the count was set to 0?
     *
     * @return bool
     */
    public static function connected()
    {
        return self::$connects > 0;
    }
    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$connects++;
        // A request in a child process says so to its parent.
        if (getenv('WID_CONNECTED')) {
            touch((string)getenv('WID_CONNECTED'));
        }
        if ('connect throws' === self::$fail) {
            throw new \Exception('refused by the node');
        }
        if ('connect' === self::$fail || ('drops for good' === self::$fail && self::$connects > 1)) {
            return false;
        }
        self::$open++;
        self::$dropped = false;
        return $this;
    }
    public function disconnect()
    {
        self::$open = 0;
        return true;
    }
    public function sftpUrl($path)
    {
        if (null !== self::$onRead) {
            $run = self::$onRead;
            self::$onRead = null;
            $run();
        }
        self::$reads++;
        // Read 1 is the header, read 2 the XML data. A file that is closed to
        // the user fails to open, and the session goes on.
        self::$dropped = self::$dropped || 'read ' . self::$reads === self::$fail;
        return self::$dropped || 'open' === self::$fail ? $path . '.gone' : $path;
    }
    public function __call($func, $args)
    {
        clearstatcache();
        switch ($func) {
            case 'sftp_lstat':
                $dead = self::$dropped || 'lstat' === self::$fail || ('lstat after' === self::$fail && self::$reads > 0)
                    // A folder with no x bit: its names are read, no more.
                    || ('stat file' === self::$fail && 'image.wim' === basename($args[0]));
                return $dead ? false : @lstat($args[0]);
            case 'sftp_mkdir':
                return @mkdir($args[0], $args[1] ?? 0777, $args[2] ?? false);
            case 'sftp_rename':
                // As on a node: a rename onto a folder that is there fails.
                return !file_exists($args[1]) && @rename($args[0], $args[1]);
            case 'sftp_rmdir':
                return @rmdir($args[0]);
        }
        throw new \RuntimeException("the double has no $func");
    }
    public function sftp_chmod($path, $mode)
    {
        clearstatcache();
        if (0 === strpos(self::$fail, 'drops') && !self::$dropped && 1 === self::$connects) {
            self::$dropped = true;
            return @chmod($path, $mode);
        }
        return 'chmod' !== self::$fail
            && !self::$dropped
            && !('chmod file' === self::$fail && is_file($path))
            && @chmod($path, $mode);
    }
    public function listDir($path)
    {
        self::$dropped = self::$dropped || 'list' === self::$fail;
        return self::$dropped || 'list closed' === self::$fail ? null : array_values(array_diff(scandir($path), ['.', '..']));
    }
    public function size($path)
    {
        if ('size' === self::$fail) {
            return 0;
        }
        clearstatcache();
        $sum = 0;
        foreach ($this->listDir($path) as $name) {
            $sum += filesize("$path/$name");
        }
        return $sum;
    }
    // What the landing of a capture needs besides.
    public function captureDestinationExists(string $root, string $imagePath): bool
    {
        return $this->exists($root . '/' . trim($imagePath, '/'));
    }
    public function exists($path)
    {
        clearstatcache();
        return file_exists($path);
    }
    public function isGone(string $path): bool
    {
        return !$this->exists($path);
    }
    public function readFile($path, $maxBytes = 65536)
    {
        return (string)@file_get_contents($path);
    }
    public function delete($path)
    {
        widRemove($path);
        return true;
    }
}

/**
 * Removes a path and all in it. A link goes, never what it points to.
 *
 * @param string $path the path
 *
 * @return void
 */
function widRemove($path)
{
    $isFolder = is_dir($path) && !is_link($path);
    foreach ($isFolder ? array_diff(scandir($path), ['.', '..']) : [] as $name) {
        widRemove($path . '/' . $name);
    }
    $isFolder ? rmdir($path) : @unlink($path);
}
