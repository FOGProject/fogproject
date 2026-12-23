<?php
/**
 * Handles FTP connections and operations for FOG
 *
 * PHP version 7.4+
 *
 * @category FOGFTP
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Base\FOGCore;
use FOG\Items\SyncPath;

/**
 * Handles FTP connections and operations for FOG
 *
 * @category FOGFTP
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FOGFTP
{
    /**
     * The default data layout
     *
     * @var array
     */
    protected $data = [
        'host' => '',
        'username' => '',
        'password' => '',
        'port' => 21,
        'timeout' => 90,
        'passive' => true,
        'mode' => FTP_BINARY
    ];
    /**
     * The link to the FTP server
     *
     * @var resource
     */
    private $_link;
    /**
     * Which stage of connect() failed, if one did.
     *
     * Either 'connect' (the socket never came up) or 'login' (the server
     * answered and refused the credentials). connect() returns a bare false
     * for both, so without this the caller cannot tell a network problem from
     * a wrong password -- and every caller guessed "network".
     *
     * @var string
     */
    private $_lastFailure = '';
    /**
     * Sets the variable for us to use later.
     *
     * @param string $key   The key to set.
     * @param mixed  $value The value to set to.
     *
     * @return self
     */
    public function __set($key, $value)
    {
        return $this->data[$key] = $value;
    }
    /**
     * Gets the variable for us to use later.
     *
     * @param string $key The key to get.
     *
     * @return self
     */
    public function __get($key)
    {
        return $this->data[$key];
    }
    /**
     * Magic class to do ftp functions.
     *
     * @param string $func The ftp_function name to be called.
     * @param array  $args The arguments to pass in.
     *
     * @return mixed
     */
    public function __call($func, $args)
    {
        array_unshift(
            $args,
            $this->_link
        );
        $func = 'ftp_' . $func;
        return $func(...$args);
    }
    /**
     * Connect to the ftp server
     *
     * @param string $host          the host to connect to
     * @param int    $port          the port to use
     * @param int    $timeout       the timeout setting of the connection
     * @param bool   $autologin     should we auto login
     * @param string $connectmethod how to connect to the ftp server
     *
     * @return object
     */
    public function connect(
        $host = '',
        $port = 0,
        $timeout = 90,
        $autologin = true,
        $connectmethod = 'ftp_connect'
    ) {
        $this->_lastFailure = '';
        try {
            if (!$host) {
                $host = $this->host;
            }
            list(
                $portOverride,
                $timeoutOverride
            ) = FOGCore::getSetting(['FOG_FTP_PORT','FOG_FTP_TIMEOUT']);
            if (!$port) {
                if ($portOverride) {
                    $port = $portOverride;
                } else {
                    $port = $this->port;
                }
            }
            if (!$timeout) {
                if ($timeoutOverride) {
                    $timeout = $timeoutOverride;
                } else {
                    $timeout = $this->timeout;
                }
            }
            $this->_lastFailure = 'connect';
            $this->_link = $connectmethod($host, $port, $timeout);
            if ($this->_link === false) {
                trigger_error(_('FTP Connection Failed'), E_USER_NOTICE);
                $this->ftperror($this->data);
            }
            if ($autologin) {
                $this->_lastFailure = 'login';
                $this->login();
                $this->pasv($this->passive);
            }
            $this->_lastFailure = '';
        } catch (\Exception $e) {
            FOGCore::error($e->getMessage());
            return false;
        }
        return $this;
    }
    /**
     * Which stage of the last connect() failed.
     *
     * @return string 'connect', 'login', or '' when the last attempt succeeded
     */
    public function lastFailure()
    {
        return $this->_lastFailure;
    }
    /**
     * Deletes the item passed
     * This is the method called for the delete.
     * It is supposed to be recursive in design and should work
     * and I know what's wrong, cause I'm dumb.
     *
     * @param string $path the item to delete
     *
     * @return object
     */
    public function delete($path)
    {
        # here. But there's no method for the ftp_delete caller
        if (!$this->exists($path)) {
            return $this;
        }
        if (!$this->rmdir($path)
            && @ftp_delete($this->_link, $path)
        ) {
            $filelist = $this->nlist($path);
            foreach ((array)$filelist as &$file) {
                $this->delete($file);
                unset($file);
            }
            $this->rmdir($path);
            $rawfilelist = $this->rawlist("-a $path");
            $path = trim(trim($path, '/'));
            foreach ((array)$rawfilelist as &$file) {
                $name = self::_listName($file);
                if (in_array($name, ['.', '..'])) {
                    continue;
                }
                $tmpfile = '/'
                    . $path
                    . '/'
                    . $name;
                $this->delete($tmpfile);
                unset($file);
            }
            $this->delete($path);
        }
        return $this;
    }
    /**
     * Returns the ftp error
     *
     * @param mixed $data the data info
     *
     * @throws Exception
     * @return void
     */
    public function ftperror($data)
    {
        $error = error_get_last();
        throw new \Exception(
            sprintf(
                '%s: %s, %s: %s, %s: %s, %s: %s, %s: %s, %s: %s',
                _('Type'),
                $error['type'],
                _('File'),
                $error['file'],
                _('Line'),
                $error['line'],
                _('Message'),
                $error['message'],
                _('Host'),
                $data['host'],
                _('Username'),
                $data['username']
            )
        );
    }
    /**
     * Perform the login
     *
     * @param string $username the username to login with
     * @param string $password the password to login with
     *
     * @throws Exception
     * @return object
     */
    public function login(
        $username = null,
        $password = null
    ) {
        try {
            if (!$username) {
                $username = $this->username;
            }
            if (!$password) {
                $password = $this->password;
            }
            if (ftp_login($this->_link, $username, $password) === false) {
                $this->ftperror($this->data);
            }
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
        return $this;
    }
    /**
     * List files recursive
     *
     * @param string $path     The path to list recursive.
     * @param bool   $syncItem A sync item (#2336): ask for hidden files
     *                         (`-a`), and leave out a symlink and what
     *                         SyncPath::isExcluded() names, the same as the
     *                         lftp options. The default keeps the listing of
     *                         images and snapins.
     *
     * @throws \RuntimeException The translated reason, when the folder or one
     *                           below it is there and cannot be listed.
     *
     * @return array Empty when the folder is empty or not there yet.
     */
    public function listrecursive($path, $syncItem = false)
    {
        return $this->_listFrom($path, $syncItem, $path);
    }
    /**
     * The recursion of listrecursive().
     *
     * @param string $path     The folder to list.
     * @param bool   $syncItem See listrecursive().
     * @param string $root     The folder the listing started from, so a
     *                         sync item can test the path below it.
     *
     * @throws \RuntimeException See listrecursive().
     *
     * @return array
     */
    private function _listFrom($path, $syncItem, $root)
    {
        $lines = $this->rawlist($syncItem ? "-a $path" : $path);
        if (!is_array($lines)) {
            throw new \RuntimeException(
                sprintf(_('The folder %s cannot be listed.'), $path)
            );
        }
        // No line, or one, is also what a folder that cannot be read gives.
        if (count($lines) < 2) {
            $this->_readFolder($path);
        }
        // A symlink line starts with l. Only a sync item reads it, to skip it.
        $types = $syncItem ? ['d', 'l', '-'] : ['d', '-'];
        $result = [];
        foreach ($lines as $line) {
            $parts = self::_listParts($line);
            if (null === $parts || !in_array($parts['type'], $types, true)) {
                continue;
            }
            $name = $parts['name'];
            $type = $parts['type'];
            $filepath = $path.'/'.$name;
            if ($syncItem) {
                if ('l' === $type) {
                    continue;
                }
                if (!in_array($name, ['.', '..'])
                    && SyncPath::isExcluded(substr($filepath, strlen($root) + 1))
                ) {
                    continue;
                }
            }
            if ($type == 'd') {
                if (in_array($name, ['.', '..'])) {
                    continue;
                }
                $result = FOGCore::fastmerge(
                    $result,
                    $this->_listFrom($filepath, $syncItem, $root)
                );
            } else {
                $result[] = $filepath;
            }
        }
        return $result;
    }
    /**
     * The names in a folder, from `LIST -a`, and proof that it can be read.
     *
     * vsftpd answers 226 for a folder it cannot read, so the reply code does
     * not tell. The lines do: a folder it can read has a `.` line, one it
     * cannot read lists as its own line, and one that is not there lists
     * nothing. A folder that cannot be entered can hide the name too, so
     * for no line at all the folder above must not have the name.
     *
     * @param string $dir The folder.
     *
     * @throws \RuntimeException When it is there and cannot be listed.
     *
     * @return array Empty when the folder is not there.
     */
    private function _readFolder($dir)
    {
        $lines = $this->rawlist("-a $dir");
        $names = is_array($lines)
            ? array_map([self::class, '_listName'], $lines)
            : null;
        $base = substr((string)strrchr("/$dir", '/'), 1);
        $failed = null === $names || [$base] === $names;
        if ([] === $names && dirname($dir) !== $dir) {
            $above = $this->_readFolder(dirname($dir));
            $failed = in_array('.', $above, true)
                && in_array($base, $above, true);
        }
        if ($failed) {
            throw new \RuntimeException(
                sprintf(_('The folder %s cannot be listed.'), $dir)
            );
        }
        return $names;
    }
    /**
     * The real path of a folder on this server, or false (#2336).
     *
     * vsftpd answers PWD with the working folder after symlinks are
     * resolved, so `/images` that links to `/mnt/store/images` reads back as
     * `/mnt/store/images`. False when the folder cannot be entered.
     * Leaves the connection's working folder at $path; every caller after it
     * uses absolute paths.
     *
     * @param string $path The folder.
     *
     * @return string|false
     */
    public function realDir($path)
    {
        if (!@ftp_chdir($this->_link, (string)$path)) {
            return false;
        }
        $real = @ftp_pwd($this->_link);
        if (!is_string($real) || '/' !== substr($real, 0, 1)) {
            return false;
        }
        return $real;
    }
    /**
     * Whether a sync item path has a symlink on this server (#2336).
     *
     * Lists the parent of each component of $rel with `LIST -a`, the same
     * listing as _listFrom(), and reads the type of the component's line. A
     * line that starts with `l` is a symlink. The walk stops at the first
     * component that is not there yet: lftp creates it as a folder. $base
     * itself is not checked: the caller passes its real path (realDir()).
     *
     * With $fileAllowed, as for a snapin file, the last component may be a
     * regular file. The walk ends there and returns false: there is nothing
     * below it. Without it, as for a sync item, a file there is walked like
     * a folder, and fails closed.
     *
     * When the whole path is there, every folder below it is listed too.
     * lftp `mirror -R --no-symlinks` skips a symlink on the master, but it
     * writes through a symlinked folder that is already on the target.
     *
     * The walk fails closed. vsftpd lists `.` for `LIST -a` of a folder it
     * can read. A folder it cannot read lists as its own line, and a folder
     * that is not there lists nothing. So a listing with no `.` throws.
     *
     * @param string $base        The real path of the node's ftppath.
     * @param string $rel         The sync item path or snapin file, relative
     *                            to $base.
     * @param bool   $fileAllowed Whether the last component may be a file.
     *
     * @throws \RuntimeException The translated reason, when a listing fails.
     *
     * @return bool
     */
    public function hasSymlinkIn($base, $rel, $fileAllowed = false)
    {
        $dir = '/' . trim((string)$base, '/');
        $components = explode('/', trim((string)$rel, '/'));
        $last = count($components) - 1;
        foreach ($components as $index => $component) {
            $type = $this->_probeList($dir)[$component] ?? null;
            if ('l' === $type) {
                return true;
            }
            if (null === $type) {
                return false;
            }
            // A regular file at the end of $rel (a snapin file) has nothing
            // below it to walk.
            if ($fileAllowed && '-' === $type && $index === $last) {
                return false;
            }
            $dir = rtrim($dir, '/') . '/' . $component;
        }
        return $this->_symlinkBelow($dir);
    }
    /**
     * Whether anything below a folder is a symlink.
     *
     * The walk throws on a folder more than 32 levels below the item, so a
     * loop that the listing could not show as a symlink cannot recurse
     * without end. It throws the same message as a failed listing on
     * purpose: both mean "cannot prove this tree safe", and the caller
     * refuses the node either way.
     *
     * @param string $dir   The folder, which is there.
     * @param int    $depth How many folders deep the walk is.
     *
     * @throws \RuntimeException When a listing fails, see hasSymlinkIn().
     *
     * @return bool
     */
    private function _symlinkBelow($dir, $depth = 0)
    {
        if ($depth > 32) {
            throw new \RuntimeException(
                sprintf(_('The folder %s cannot be listed.'), $dir)
            );
        }
        foreach ($this->_probeList($dir) as $name => $type) {
            if ('l' === $type) {
                return true;
            }
            if ('d' === $type
                && $this->_symlinkBelow(rtrim($dir, '/') . '/' . $name, $depth + 1)
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * The entries of a folder, name => type, from `LIST -a`.
     *
     * The type is the first character of the line: d, l or -. `.` and `..`
     * are left out.
     *
     * @param string $dir The folder.
     *
     * @throws \RuntimeException When the listing has no `.` line.
     *
     * @return array
     */
    private function _probeList($dir)
    {
        $lines = $this->rawlist("-a $dir");
        $entries = [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $name = ltrim(self::_listName($line));
            // A name seen twice in one listing is refused, not merged. A file
            // whose name holds a newline can forge a second line, for example
            // a `d` line for the name of a real symlink, and a later line must
            // never hide an earlier `l`. A leading space, which is dropped
            // here, collides the same way.
            if (array_key_exists($name, $entries)) {
                throw new \RuntimeException(
                    sprintf(_('The folder %s cannot be listed.'), $dir)
                );
            }
            $entries[$name] = substr((string)$line, 0, 1);
        }
        if ('d' !== ($entries['.'] ?? null)) {
            throw new \RuntimeException(
                sprintf(_('The folder %s cannot be listed.'), $dir)
            );
        }
        unset($entries['.'], $entries['..']);
        return $entries;
    }
    /**
     * Rename function
     *
     * @param string $oldname the old name
     * @param string $newname the name to change to
     *
     * @return ftp_rename
     */
    public function rename(
        $oldname,
        $newname
    ) {
        if (!@ftp_rename($this->_link, $oldname, $newname)) {
            // Only fall back to uploading when oldname is a real local file.
            // A remote path that happens to exist locally as a directory would
            // otherwise be "uploaded" as an empty file and report success.
            if (!is_file($oldname)
                || !$this->put($newname, $oldname, $this->mode)
            ) {
                $this->ftperror($this->data);
            }
        }
        return $this;
    }
    /**
     * CHMOD function
     *
     * @param string $modrw the permissions to define
     * @param string $file  the file to set modifications
     *
     * @return $this;
     */
    public function chmod(
        $modrw,
        $file
    ) {
        if (@ftp_chmod($this->_link, $modrw, $file) === false) {
            $this->ftperror($this->data);
        }
        return $this;
    }
    /**
     * Size of file
     *
     * @param string $remote_file the remote file to get size
     * @param mixed  $rawsize     to use rawlist method
     *
     * @return float|int|false See rawsize().
     */
    public function size(
        $remote_file,
        $rawsize = true
    ) {
        if ($rawsize) {
            return $this->rawsize($remote_file);
        }
        return @ftp_size($this->_link, $remote_file);
    }
    /**
     * Size of file raw (string)
     *
     * The size in the one line of its folder's listing that has exactly this
     * name. The name is never sent or used as a pattern (#3475).
     *
     * @param string $remote_file the file to get rawsize
     *
     * @return float|int|false 0 when it is not there. False when the size is
     *                         unknown, as for a listing that failed, or two
     *                         lines with this name: a file whose name has a
     *                         newline lists its first line as a name.
     */
    public function rawsize($remote_file)
    {
        $listing = $this->rawlist('-a ' . dirname($remote_file));
        if (!is_array($listing)) {
            return false;
        }
        $filename = substr((string)strrchr("/$remote_file", '/'), 1);
        $size = 0;
        $found = 0;
        foreach ($listing as $line) {
            if ($filename === self::_listName($line)) {
                $found++;
                $size = self::_listParts($line)['size'] ?? false;
            }
        }
        return $found > 1 || false === $size ? false : (float)$size;
    }
    /**
     * Connect to the ftp server
     *
     * @param string $host      the host to connect to
     * @param int    $port      the port to use
     * @param int    $timeout   the timeout setting of the connection
     * @param bool   $autologin should we auto login
     *
     * @return object
     */
    public function sslConnect(
        $host = '',
        $port = 0,
        $timeout = 90,
        $autologin = true
    ) {
        try {
            $this->connect(
                $host,
                $port,
                $timeout,
                $autologin,
                'ftp_ssl_connect'
            );
        } catch (\Exception $e) {
            throw new \Exception($e->getMessage());
        }
        return $this;
    }
    /**
     * Tests if item exits
     *
     * @param string $path the path to test
     *
     * @return bool
     */
    public function exists($path)
    {
        return self::_inListing($path, $this->rawlist('-a ' . dirname($path)));
    }
    /**
     * Whether a listing of its folder has a path.
     *
     * @param string      $path       The path to test.
     * @param array|false $rawlisting What rawlist() gave for its folder.
     *
     * @return bool
     */
    private static function _inListing($path, $rawlisting)
    {
        $tmppath = dirname($path);
        $dirlisting = [];
        foreach ((array)$rawlisting as &$file) {
            $name = self::_listName($file);
            if (in_array($name, ['.', '..'])) {
                continue;
            }
            $dirlisting[] = sprintf(
                '/%s/%s',
                trim(trim($tmppath, '/'), '\\'),
                $name
            );
        }
        return in_array($path, $dirlisting, true);
    }
    /**
     * The file name from one LIST line.
     *
     * _listParts() reads the line, so the name keeps its spaces, a leading
     * one too. A line it does not know is split into at most 9 fields.
     * Unlimited, "7450 AIO.CAB" became "7450", and a file with a space in
     * its name never existed on the node (forum 18313). A symlink line ends
     * in " -> target", which is not part of the name.
     *
     * @param string $line one line of a LIST reply
     *
     * @return string
     */
    private static function _listName($line)
    {
        $parts = self::_listParts($line);
        $name = null === $parts
            ? (string)(preg_split('/\s+/', (string)$line, 9)[8] ?? '')
            : $parts['name'];
        if ('l' === substr((string)$line, 0, 1)) {
            $name = explode(' -> ', $name, 2)[0];
        }
        return $name;
    }
    /**
     * The type, the size and the name in one LIST line.
     *
     * An owner or a group name can have a space ("domain users"), so the
     * fields are not counted from the left: the size is the number before the
     * date, and the date starts with the month name. The second pattern reads
     * a date that starts with a digit, with no space in the two names.
     *
     * @param string $line one line of a LIST reply
     *
     * @return array|null type (the first character), size, name
     */
    private static function _listParts($line)
    {
        $line = (string)$line;
        foreach ([
            '/^(\S)\S{9,}\s+\d+\s+\S.*?\s+(\d+)\s+[^\s\d].{11} (.*)$/',
            '/^(\S)\S{9,}\s+\d+\s+\S+\s+\S+\s+(\d+)\s+.{12} (.*)$/'
        ] as $pattern) {
            if (preg_match($pattern, $line, $m)) {
                return ['type' => $m[1], 'size' => $m[2], 'name' => $m[3]];
            }
        }
        return null;
    }
}
