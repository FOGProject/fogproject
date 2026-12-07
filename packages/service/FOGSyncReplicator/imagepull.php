<?php
/**
 * Writes the files of an image a storage node pulls over HTTPS (ADR 0046,
 * step 2).
 *
 * FOGSyncReplicator starts this script through setpriv, as the storage
 * account (STORAGE_FTP_USERNAME), never as root:
 *
 *   php imagepull.php
 *
 * It boots no FOG, opens no database and makes no network request. The root
 * daemon reads the database, makes every HTTP request and holds the secret;
 * this script only reads, hashes and writes files under the node's ftppath.
 * The two talk over stdin and stdout, one JSON line per message:
 *
 *  - daemon -> child, once: {"job": {"image", "root", "folder", "manifest",
 *    "cached"}} or {"sweep": {"root", "keep"}};
 *  - child -> daemon, for each manifest file: {"have": path, "size",
 *    "mtime", "ctime", "sha256"} or {"need": path}, with {"hashing": path}
 *    at least every HASHING_EVERY seconds while a file is hashed, then
 *    {"listed": n};
 *  - daemon -> child, for each need: {"file": path, "size": S} and exactly S
 *    raw bytes;
 *  - child -> daemon, for each file: {"wrote": path, "size", "mtime",
 *    "ctime", "sha256"} or {"error": path, "message"};
 *  - child -> daemon at the end: {"done": true} after the deletes, or
 *    {"failed": message}.
 *
 * End of input where a file frame is due ends the job with no reply: the
 * daemon paused the pull or stopped it. Input that ends inside a frame exits
 * non-zero; the daemon handles that as a crash.
 *
 * PHP version 7.4+
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

/**
 * The writer of an HTTPS pull. One instance runs one job or one sweep.
 *
 * Safety. The image folder must resolve below the real ftppath. No symlink is
 * followed: each folder and file is checked with lstat(), and a symlink
 * where a file or a folder is expected is deleted. The temporary files live
 * in <ftppath>/.fog-pull/<image id>, outside every image folder, and each is
 * renamed over its target only after its size and sha256 match the
 * manifest.
 *
 * @category ImagePull
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagePullChild
{
    /**
     * The folder of the temporary files, under the node's ftppath. The same
     * name as FOG\Service\ImagePull::PULL_DIR.
     *
     * @var string
     */
    const PULL_DIR = '.fog-pull';
    /**
     * The most seconds between two {"hashing"} lines while a file is hashed.
     *
     * @var int
     */
    const HASHING_EVERY = 60;
    /**
     * The mode of a pulled file: the mode a file of an FTP-pushed image has.
     *
     * @var int
     */
    const FILE_MODE = 0644;
    /**
     * The mode of a folder the pull creates in an image: the mode a folder
     * of an FTP-pushed image has.
     *
     * @var int
     */
    const DIR_MODE = 0755;
    /**
     * The size of one read, in bytes.
     *
     * @var int
     */
    const CHUNK = 1048576;
    /**
     * The chmod of a file or folder: fn(string $path, int $mode): bool. A
     * test replaces it to see the calls.
     *
     * @var callable
     */
    public $chmod = 'chmod';
    /**
     * The device of a path: fn(string $path): int|false. A test replaces it
     * to stand for a second file system.
     *
     * @var callable
     */
    public $devOf;
    /**
     * The uid this script runs as: the owner a temporary folder must have.
     * A test replaces it to stand for another owner.
     *
     * @var int
     */
    public $uid;
    /**
     * The input stream.
     *
     * @var resource
     */
    private $_in;
    /**
     * The output stream.
     *
     * @var resource
     */
    private $_out;
    /**
     * Builds the writer.
     *
     * @param resource $in  The daemon's messages.
     * @param resource $out The replies.
     */
    public function __construct($in, $out)
    {
        $this->_in = $in;
        $this->_out = $out;
        $this->devOf = function (string $path) {
            $st = @stat($path);
            return false === $st ? false : (int)$st['dev'];
        };
        $this->uid = posix_geteuid();
    }
    /**
     * Whether a manifest path is safe as text: relative, with no `.`, `..`
     * or empty segment, no backslash, and only [A-Za-z0-9._/-]. The daemon
     * refuses a manifest with the same rule (FOG\Service\ImagePull).
     *
     * @param string $path The path.
     *
     * @return bool
     */
    public static function safePath(string $path): bool
    {
        if (1 !== preg_match('#^[A-Za-z0-9._/-]+$#', $path)) {
            return false;
        }
        foreach (explode('/', $path) as $part) {
            if ('' === $part || '.' === $part || '..' === $part) {
                return false;
            }
        }
        return true;
    }
    /**
     * Reads the first message and runs it.
     *
     * @return int The exit status: 0 when the protocol ended as it should.
     */
    public function run(): int
    {
        $line = fgets($this->_in);
        $msg = false === $line ? null : json_decode($line, true);
        if (is_array($msg) && isset($msg['sweep']) && is_array($msg['sweep'])) {
            return $this->_sweep($msg['sweep']);
        }
        if (is_array($msg) && isset($msg['job']) && is_array($msg['job'])) {
            return $this->_job($msg['job']);
        }
        $this->_send(['failed' => 'Image pull helper got no job']);
        return 2;
    }
    /**
     * Sends one message.
     *
     * @param array $msg The message.
     *
     * @return void
     */
    private function _send(array $msg): void
    {
        fwrite($this->_out, json_encode($msg, JSON_UNESCAPED_SLASHES) . "\n");
        fflush($this->_out);
    }
    /**
     * Ends a job as failed: empties the temporary folder and says why.
     *
     * @param string $tmp     The temporary folder of the image, or ''.
     * @param string $message Why.
     *
     * @return int 0
     */
    private function _fail(string $tmp, string $message): int
    {
        if ('' !== $tmp) {
            $this->_remove($tmp);
        }
        $this->_send(['failed' => $message]);
        return 0;
    }
    /**
     * Runs one image.
     *
     * @param array $job image, root, folder, manifest, cached.
     *
     * @return int The exit status.
     */
    private function _job(array $job): int
    {
        $imageID = (int)($job['image'] ?? 0);
        $root = (string)($job['root'] ?? '');
        $folder = trim((string)($job['folder'] ?? ''), '/');
        $manifest = [];
        foreach ((array)($job['manifest'] ?? []) as $file) {
            $path = (string)($file['path'] ?? '');
            if (!self::safePath($path)) {
                return $this->_fail('', 'The manifest names a path that is not safe');
            }
            $manifest[$path] = [
                'size' => (int)($file['size'] ?? -1),
                'sha256' => (string)($file['sha256'] ?? '')
            ];
        }
        $cached = (array)($job['cached'] ?? []);
        $realRoot = realpath($root);
        if ($imageID < 1 || false === $realRoot || !is_dir($realRoot)
            || '' === $folder || false !== strpos($folder, "\0")
            || array_intersect(explode('/', $folder), ['', '.', '..'])
        ) {
            return $this->_fail('', 'The image folder cannot be used');
        }
        // An image folder that resolves outside the ftppath is refused, not
        // replaced: it may be the admin's link to another disk.
        clearstatcache();
        $before = realpath(rtrim($realRoot, '/') . '/' . $folder);
        if (false !== $before
            && 0 !== strpos($before, rtrim($realRoot, '/') . '/')
        ) {
            return $this->_fail('', 'The image folder resolves outside the storage path');
        }
        $folderAbs = $this->_ensureDirs($realRoot, $folder);
        clearstatcache();
        $realFolder = null === $folderAbs ? false : realpath($folderAbs);
        if (false === $realFolder
            || 0 !== strpos($realFolder, rtrim($realRoot, '/') . '/')
        ) {
            return $this->_fail('', 'The image folder resolves outside the storage path');
        }
        // The temporary folder: never a link (a link is deleted and a folder
        // made), 0700, owned by this account. An existing folder with another
        // mode or owner is refused (_ensureDirs()).
        $pullRoot = $this->_ensureDirs($realRoot, self::PULL_DIR, 0700);
        $tmp = null === $pullRoot
            ? null
            : $this->_ensureDirs($pullRoot, (string)$imageID, 0700);
        if (null === $tmp) {
            return $this->_fail(
                '',
                'The temporary folder cannot be used: it must be a folder of mode 0700 owned by the storage account'
            );
        }
        // The listing: what is present and right, and what is needed.
        $needs = [];
        foreach ($manifest as $path => $want) {
            // A key of digits only is an int in PHP.
            $path = (string)$path;
            $have = $this->_have($realFolder, $path, $want, (array)($cached[$path] ?? []));
            if (null === $have) {
                $needs[$path] = true;
                $this->_send(['need' => $path]);
                continue;
            }
            $this->_send(['have' => $path] + $have);
        }
        // rename() must stay on one file system, so it is atomic and never
        // fails with EXDEV.
        if ($needs && ($this->devOf)($tmp) !== ($this->devOf)($realFolder)) {
            return $this->_fail(
                $tmp,
                sprintf(
                    'Image folder is on another file system than %s; an HTTPS pull needs one file system',
                    addcslashes($root, "\0..\37\177")
                )
            );
        }
        $this->_send(['listed' => count($manifest)]);
        while ($needs) {
            $line = fgets($this->_in);
            if (false === $line) {
                // Paused or stopped by the daemon: no reply, no deletes.
                return 0;
            }
            $frame = json_decode($line, true);
            $path = is_array($frame) ? (string)($frame['file'] ?? '') : '';
            $size = is_array($frame) ? ($frame['size'] ?? null) : null;
            if (!isset($needs[$path]) || !is_int($size)
                || $size !== $manifest[$path]['size']
            ) {
                return $this->_fail($tmp, 'The image pull helper got a frame it did not ask for');
            }
            $wrote = $this->_write($realFolder, $tmp, $path, $size, $manifest[$path]);
            if (null === $wrote) {
                // The input ended inside the frame.
                $this->_remove($tmp);
                return 3;
            }
            if (isset($wrote['error'])) {
                $this->_send(['error' => $path, 'message' => $wrote['error']]);
                return $this->_fail($tmp, $wrote['error']);
            }
            unset($needs[$path]);
            $this->_send(['wrote' => $path] + $wrote);
        }
        $this->_deleteExtra($realFolder, '', $manifest);
        $this->_remove($tmp);
        $this->_send(['done' => true]);
        return 0;
    }
    /**
     * Makes sure each folder of a relative path exists below a base, as a
     * real folder. A symlink is deleted and replaced with a folder; it is
     * never followed.
     *
     * @param string $base A real folder.
     * @param string $rel  The folders below it, '/' separated; '' for none.
     * @param int    $mode The mode of a folder this creates. 0700 marks a
     *                     temporary folder: one that exists must also be
     *                     0700 and owned by $this->uid.
     *
     * @return string|null The full path; null when a part is not a folder
     */
    private function _ensureDirs(string $base, string $rel, int $mode = self::DIR_MODE): ?string
    {
        $path = rtrim($base, '/');
        foreach ('' === $rel ? [] : explode('/', $rel) as $part) {
            $path .= '/' . $part;
            clearstatcache(true, $path);
            $st = @lstat($path);
            if (false !== $st && 0120000 === ($st['mode'] & 0170000)) {
                if (!@unlink($path)) {
                    return null;
                }
                $st = false;
            }
            if (false === $st) {
                if (!@mkdir($path, $mode)) {
                    return null;
                }
                ($this->chmod)($path, $mode);
                continue;
            }
            if (0040000 !== ($st['mode'] & 0170000)) {
                return null;
            }
            // A temporary folder that already exists must be private to
            // this account, as the one made above is: mode 0700, owned by
            // this uid. Another owner or mode is refused, not repaired.
            if (0700 === $mode
                && (0700 !== ($st['mode'] & 07777) || (int)$st['uid'] !== (int)$this->uid)
            ) {
                return null;
            }
        }
        return $path;
    }
    /**
     * Looks a path up below a folder without following a symlink. A symlink
     * on the way is deleted.
     *
     * @param string $folder The real image folder.
     * @param string $path   The manifest path.
     *
     * @return array|null The lstat() of a regular file; null when it is not
     *                    one
     */
    private function _lookup(string $folder, string $path): ?array
    {
        $parts = explode('/', $path);
        $full = $folder;
        foreach ($parts as $i => $part) {
            $full .= '/' . $part;
            clearstatcache(true, $full);
            $st = @lstat($full);
            if (false === $st) {
                return null;
            }
            if (0120000 === ($st['mode'] & 0170000)) {
                @unlink($full);
                return null;
            }
            $last = $i === count($parts) - 1;
            $type = $st['mode'] & 0170000;
            if (($last && 0100000 !== $type) || (!$last && 0040000 !== $type)) {
                return null;
            }
            if ($last) {
                return $st;
            }
        }
        return null;
    }
    /**
     * Whether a manifest file is present and right.
     *
     * @param string $folder The real image folder.
     * @param string $path   The manifest path.
     * @param array  $want   size, sha256.
     * @param array  $row    The cached hash row, or [].
     *
     * @return array|null size, mtime, ctime, sha256; null when it is needed
     */
    private function _have(string $folder, string $path, array $want, array $row): ?array
    {
        $st = $this->_lookup($folder, $path);
        if (null === $st || (int)$st['size'] !== $want['size']) {
            return null;
        }
        $stat = [
            'size' => (int)$st['size'],
            'mtime' => (int)$st['mtime'],
            'ctime' => (int)$st['ctime']
        ];
        if (isset($row['sha256'])
            && (int)($row['size'] ?? -1) === $stat['size']
            && (int)($row['mtime'] ?? -1) === $stat['mtime']
            && (int)($row['ctime'] ?? -1) === $stat['ctime']
        ) {
            $sha = (string)$row['sha256'];
        } else {
            $sha = $this->_hash($folder . '/' . $path, $path, $st);
        }
        if (null === $sha || !hash_equals($want['sha256'], $sha)) {
            return null;
        }
        return $stat + ['sha256' => $sha];
    }
    /**
     * The sha256 of a file, with a {"hashing"} line at least every
     * HASHING_EVERY seconds.
     *
     * @param string $full The file.
     * @param string $path The manifest path, for the progress line.
     * @param array  $st   Its lstat(): the open file must be the same one.
     *
     * @return string|null
     */
    private function _hash(string $full, string $path, array $st): ?string
    {
        $fh = @fopen($full, 'rb');
        if (false === $fh) {
            return null;
        }
        $fst = fstat($fh);
        if (false === $fst || $fst['ino'] !== $st['ino'] || $fst['dev'] !== $st['dev']) {
            fclose($fh);
            return null;
        }
        $ctx = hash_init('sha256');
        $this->_send(['hashing' => $path]);
        $last = time();
        while (!feof($fh)) {
            $chunk = fread($fh, self::CHUNK);
            if (false === $chunk) {
                fclose($fh);
                return null;
            }
            hash_update($ctx, $chunk);
            if (time() - $last >= self::HASHING_EVERY) {
                $this->_send(['hashing' => $path]);
                $last = time();
            }
        }
        fclose($fh);
        return hash_final($ctx);
    }
    /**
     * Writes one file frame to a temporary file, checks it and renames it
     * over the target.
     *
     * @param string $folder The real image folder.
     * @param string $tmp    The temporary folder of the image.
     * @param string $path   The manifest path.
     * @param int    $size   The frame size: the manifest size.
     * @param array  $want   size, sha256.
     *
     * @return array|null size, mtime, ctime, sha256, or error => message;
     *                    null when the input ended inside the frame
     */
    private function _write(string $folder, string $tmp, string $path, int $size, array $want): ?array
    {
        $dir = dirname($path);
        $error = null;
        if (null === $this->_ensureDirs($folder, '.' === $dir ? '' : $dir)) {
            $error = 'A folder of the file cannot be created';
        }
        $part = $tmp . '/' . hash('sha256', $path) . '.part';
        $fh = false;
        if (null === $error) {
            // A leftover, or a planted symlink: removed, never followed.
            clearstatcache(true, $part);
            if (false !== @lstat($part)) {
                @unlink($part);
            }
            $fh = @fopen($part, 'x');
            if (false === $fh) {
                $error = 'The temporary file cannot be created';
            }
        }
        $ctx = hash_init('sha256');
        $left = $size;
        while ($left > 0) {
            $chunk = fread($this->_in, min(self::CHUNK, $left));
            if (false === $chunk || '' === $chunk) {
                if (false !== $fh) {
                    fclose($fh);
                    @unlink($part);
                }
                return null;
            }
            $left -= strlen($chunk);
            hash_update($ctx, $chunk);
            if (false !== $fh && strlen($chunk) !== fwrite($fh, $chunk)) {
                fclose($fh);
                @unlink($part);
                $fh = false;
                $error = 'The temporary file cannot be written';
            }
        }
        if (false === $fh) {
            return ['error' => (string)$error];
        }
        fclose($fh);
        if (!hash_equals($want['sha256'], hash_final($ctx))) {
            @unlink($part);
            return ['error' => 'The file does not match the manifest'];
        }
        ($this->chmod)($part, self::FILE_MODE);
        $target = $folder . '/' . $path;
        if (!@rename($part, $target)) {
            @unlink($part);
            return ['error' => 'The file cannot be put in place'];
        }
        clearstatcache(true, $target);
        $st = @lstat($target);
        if (false === $st) {
            return ['error' => 'The file cannot be put in place'];
        }
        return [
            'size' => (int)$st['size'],
            'mtime' => (int)$st['mtime'],
            'ctime' => (int)$st['ctime'],
            'sha256' => $want['sha256']
        ];
    }
    /**
     * Deletes every file below a folder that the manifest does not name, and
     * every folder that holds no manifest path, once it is empty. A symlink
     * is deleted, never followed.
     *
     * @param string $folder   The real image folder.
     * @param string $rel      The folder below it now, '' for the top.
     * @param array  $manifest path => size, sha256.
     *
     * @return void
     */
    private function _deleteExtra(string $folder, string $rel, array $manifest): void
    {
        $dir = '' === $rel ? $folder : $folder . '/' . $rel;
        foreach ((array)@scandir($dir) as $name) {
            $name = (string)$name;
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $child = '' === $rel ? $name : $rel . '/' . $name;
            $full = $folder . '/' . $child;
            $st = @lstat($full);
            if (false === $st) {
                continue;
            }
            if (0040000 !== ($st['mode'] & 0170000)) {
                if (!isset($manifest[$child])) {
                    @unlink($full);
                }
                continue;
            }
            $this->_deleteExtra($folder, $child, $manifest);
            $holds = false;
            foreach (array_keys($manifest) as $path) {
                if (0 === strpos((string)$path, $child . '/')) {
                    $holds = true;
                    break;
                }
            }
            if (!$holds) {
                @rmdir($full);
            }
        }
    }
    /**
     * Removes a file or a folder and all below it. A symlink is deleted,
     * never followed.
     *
     * @param string $path The path.
     *
     * @return void
     */
    private function _remove(string $path): void
    {
        clearstatcache(true, $path);
        $st = @lstat($path);
        if (false === $st) {
            return;
        }
        if (0040000 !== ($st['mode'] & 0170000)) {
            @unlink($path);
            return;
        }
        foreach ((array)@scandir($path) as $name) {
            if ('.' !== $name && '..' !== $name) {
                $this->_remove($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
    /**
     * Removes every <ftppath>/.fog-pull/<id> folder whose id is not kept.
     *
     * @param array $sweep root, keep (image ids).
     *
     * @return int 0
     */
    private function _sweep(array $sweep): int
    {
        $realRoot = realpath((string)($sweep['root'] ?? ''));
        if (false === $realRoot) {
            $this->_send(['done' => true]);
            return 0;
        }
        $keep = array_map('strval', array_map('intval', (array)($sweep['keep'] ?? [])));
        $pullRoot = rtrim($realRoot, '/') . '/' . self::PULL_DIR;
        clearstatcache(true, $pullRoot);
        $st = @lstat($pullRoot);
        if (false !== $st && 0040000 !== ($st['mode'] & 0170000)) {
            @unlink($pullRoot);
        } elseif (false !== $st) {
            foreach ((array)@scandir($pullRoot) as $name) {
                $name = (string)$name;
                if ('.' === $name || '..' === $name) {
                    continue;
                }
                $full = $pullRoot . '/' . $name;
                $est = @lstat($full);
                if (in_array($name, $keep, true) && false !== $est
                    && 0040000 === ($est['mode'] & 0170000)
                ) {
                    continue;
                }
                $this->_remove($full);
            }
        }
        $this->_send(['done' => true]);
        return 0;
    }
}

// Run only as the script, not when a test requires this file.
if ('cli' === PHP_SAPI
    && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__
) {
    // Root never writes under the ftppath, which the storage account owns.
    if (function_exists('posix_geteuid') && 0 === posix_geteuid()) {
        fwrite(STDERR, "Image pull helper refuses to run as root\n");
        exit(1);
    }
    exit((new ImagePullChild(STDIN, STDOUT))->run());
}
