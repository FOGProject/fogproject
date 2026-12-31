<?php
/**
 * The SSH session of a capture landing, on the local disk.
 *
 * A test puts it in FOGBase::$FOGSSH, so the real TaskQueue::checkout() moves
 * real folders and reaches no node.
 *
 * Included, never run: run-all.sh runs only tests/*.test.*.
 */
class LocalDiskSsh
{
    public $username;
    public $password;
    public $host;
    public $calltimeout = 0;
    /** @var array[] host, user name and password of each connection */
    public static $logins = [];
    /** @var string what fails now: 'login' or 'sftp' at $badHost, 'rmdir',
     *             'mkdir' (it gives up, and the folder is made), 'mkdir rmdir' (both), or '' */
    public static $broken = '';
    /** @var string the host that refuses the login */
    public static $badHost = '';
    private $_failure = '';

    public function connect($a = '', $port = 22)
    {
        self::$logins[] = [$this->host, $this->username, $this->password, $this->calltimeout];
        $this->_failure = 'login' === self::$broken && self::$badHost === $this->host ? 'login' : '';
        return '' === $this->_failure;
    }
    public function sftp()
    {
        if ('sftp' === self::$broken && self::$badHost === $this->host) {
            throw new \Exception('no file session');
        }
    }
    public function lastFailure()
    {
        return $this->_failure;
    }
    public function failureText(string $text): string
    {
        return $text;
    }
    public function disconnect()
    {
        return true;
    }
    public function captureDestinationExists($root, $path)
    {
        return $this->exists($root . '/' . trim($path, '/'));
    }
    public function exists($path)
    {
        clearstatcache();
        return file_exists($path);
    }
    public function isFolder($path)
    {
        return is_dir($path);
    }
    public function isGone($path)
    {
        return !$this->exists($path);
    }
    public function sftp_lstat($path)
    {
        clearstatcache();
        return @lstat($path);
    }
    public function sftp_rmdir($path)
    {
        return false === strpos(self::$broken, 'rmdir') && @rmdir($path);
    }
    public function sftp_mkdir($path, $mode = 0777, $deep = false)
    {
        return @mkdir($path, $mode, $deep) && 0 !== strpos(self::$broken, 'mkdir');
    }
    public function sftp_chmod($path, $mode)
    {
        return @chmod($path, $mode);
    }
    public function listDir($path)
    {
        $names = @scandir($path);
        return false === $names ? null : array_values(array_diff($names, ['.', '..']));
    }
    public function readFile($path)
    {
        return (string)@file_get_contents($path);
    }
    public function size($path)
    {
        return 0;
    }
    public function delete($path)
    {
        self::remove($path);
        return !$this->exists($path);
    }
    public function sftp_rename($from, $to)
    {
        // As on a node: a rename onto a folder that is there fails.
        return !$this->exists($to) && @rename($from, $to);
    }

    /**
     * Removes a folder and all in it.
     *
     * @param string $path the folder
     *
     * @return void
     */
    public static function remove($path)
    {
        // A link goes, never what it points to.
        $isFolder = is_dir($path) && !is_link($path);
        foreach ($isFolder ? array_diff(scandir($path), ['.', '..']) : [] as $name) {
            self::remove($path . '/' . $name);
        }
        $isFolder ? rmdir($path) : @unlink($path);
    }
}
