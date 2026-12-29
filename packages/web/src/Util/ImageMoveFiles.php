<?php
/**
 * Stages and verifies Current on the storage node of a move (#3128).
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Net\FOGSSH;

/** Filesystem steps over the existing authenticated SFTP connection. */
final class ImageMoveFiles
{
    private $ssh;
    private $alive;

    public function __construct(FOGSSH $ssh, callable $alive)
    {
        $this->ssh = $ssh;
        $this->alive = $alive;
    }

    public function poolFacts(array $pool): array
    {
        if (!$this->ssh->matchesCapturePool($pool['path'], $pool['ftppath'], $pool['uuid'])) {
            throw new \RuntimeException(_('The storage pool mount or its path no longer matches the move.'));
        }
        $this->_check($pool['ftppath'], 0040000);
        $this->_check($pool['ftppath'] . '/.mntcheck', 0100000);
        return $this->ssh->currentMoveFilesystem($pool['path']);
    }

    /** Check every ancestor of Current. Only publication may make parents. */
    public function folder(string $root, string $relative, bool $createParents = false): string
    {
        $parts = explode('/', trim($relative, '/'));
        $leaf = array_pop($parts);
        $path = $root;
        foreach (array_merge($parts, [$leaf]) as $part) {
            if ($part === '' || $part === '.' || $part === '..'
                || !preg_match('/\A[^\/\\\\%\x00-\x1f\x7f]+\z/D', $part)
                || SyncPathRules::isPoolAliasPath($part)
            ) {
                throw new \RuntimeException(_('An unsafe path was found in the current image.'));
            }
        }
        foreach ($parts as $part) {
            $path .= '/' . $part;
            if ($createParents) {
                ($this->alive)();
                $this->_directory($path);
            } elseif (!$this->ssh->isGone($path)) {
                $this->_check($path, 0040000);
            } else {
                // The rest of the path cannot already exist.
                return $root . '/' . trim($relative, '/');
            }
        }
        return $path . '/' . $leaf;
    }

    /** A tree includes empty directories. Special files and links are refused. */
    public function manifest(string $folder): array
    {
        $this->_check($folder, 0040000);
        $files = [];
        $this->_walk($folder, '', $files);
        ksort($files, SORT_STRING);
        return $files;
    }

    public static function digest(array $manifest): string
    {
        return hash('sha256', serialize($manifest));
    }

    /** Create only the directories owned by this operation. */
    public function stage(string $from, string $to, string $staged, array $manifest, int $available): void
    {
        if (!array_filter($manifest, static fn($entry) => $entry !== null) || !$this->_absent($to)) {
            throw new \RuntimeException(_('The current image is empty or the destination already has files.'));
        }
        $this->_check(dirname(dirname($staged)), 0040000);
        $this->_directory(dirname($staged));
        $this->_directory($staged);
        $extra = array_diff_key($this->manifest($staged), $manifest);
        if ($extra) {
            throw new \RuntimeException(_('The staging folder contains files outside the move.'));
        }
        $needed = 0;
        $skip = [];
        foreach ($manifest as $name => $entry) {
            if ($entry === null) {
                continue;
            }
            $path = $staged . '/' . $name;
            $stored = @$this->ssh->sftp_lstat($path);
            if (is_array($stored)) {
                $this->_check($path, 0100000);
                if ($this->_file($path) === $entry) {
                    $skip[$name] = true;
                    continue;
                }
            }
            $needed += $entry[0];
        }
        if ($needed > $available) {
            throw new \RuntimeException(_('There is not enough free space to move the current image.'));
        }
        foreach ($manifest as $name => $entry) {
            ($this->alive)();
            if ($entry === null) {
                $this->_directory($staged . '/' . $name);
            } elseif (!isset($skip[$name])) {
                $this->_copy($from . '/' . $name, $staged . '/' . $name, $entry);
            }
        }
        if ($this->manifest($staged) !== $manifest || $this->manifest($from) !== $manifest) {
            throw new \RuntimeException(_('The staged files do not match the current image.'));
        }
    }

    private function _absent(string $path): bool
    {
        do {
            if ($this->ssh->isGone($path)) {
                return true;
            }
            $path = dirname($path);
        } while ($path !== '/');
        return false;
    }

    /** Resume whether the rename had finished or had yet to start. */
    public function publish(string $staged, string $target, string $digest): void
    {
        if (!$this->ssh->isGone($staged)) {
            if (!$this->ssh->isGone($target) || self::digest($this->manifest($staged)) !== $digest) {
                throw new \RuntimeException(_('The move destination or its staged files changed.'));
            }
            ($this->alive)();
            $this->ssh->publishCurrentMove($staged, $target);
        }
        $this->verify($target, $digest);
    }

    public function verify(string $folder, string $digest): void
    {
        if (self::digest($this->manifest($folder)) !== $digest) {
            throw new \RuntimeException(_('The published image does not match the verified copy.'));
        }
    }

    /** A partially removed source can contain only verified original entries. */
    public function verifyCleanup(string $folder, array $original): void
    {
        foreach ($this->manifest($folder) as $path => $entry) {
            if (!array_key_exists($path, $original) || $original[$path] !== $entry) {
                throw new \RuntimeException(_('The old image contains files that were not part of the move.'));
            }
        }
    }

    private function _walk(string $base, string $relative, array &$files): void
    {
        $directory = $base . ($relative === '' ? '' : '/' . $relative);
        $names = $this->ssh->listDir($directory);
        if (!is_array($names)) {
            throw new \RuntimeException(_('A folder of the current image cannot be read.'));
        }
        foreach (array_diff($names, ['.', '..']) as $name) {
            ($this->alive)();
            if (!is_string($name) || !preg_match('/\A[^\/\\\\%\x00-\x1f\x7f]+\z/D', $name)
                || SyncPathRules::isPoolAliasPath($name)
                || in_array($name, [StoreId::FILE, StoreId::COPY], true)
            ) {
                throw new \RuntimeException(_('An unsafe path was found in the current image.'));
            }
            $path = $directory . '/' . $name;
            $rel = $relative === '' ? $name : $relative . '/' . $name;
            $stat = @$this->ssh->sftp_lstat($path);
            if (is_array($stat) && (($stat['mode'] ?? 0) & 0170000) === 0040000) {
                $files[$rel] = null;
                $this->_walk($base, $rel, $files);
            } else {
                $files[$rel] = $this->_file($path);
            }
        }
    }

    private function _directory(string $path): void
    {
        if ($this->ssh->isGone($path) && !@$this->ssh->sftp_mkdir($path, 0755, false)) {
            throw new \RuntimeException(_('A staging folder could not be created.'));
        }
        $this->_check($path, 0040000);
    }

    private function _check(string $path, int $type): array
    {
        $stat = @$this->ssh->sftp_lstat($path);
        if (!is_array($stat) || (($stat['mode'] ?? 0) & 0170000) !== $type) {
            throw new \RuntimeException(_('A move path is missing or is not a regular file or folder.'));
        }
        return $stat;
    }

    private function _file(string $path): array
    {
        $stat = $this->_check($path, 0100000);
        $read = $this->_transfer($path);
        $fields = array_fill_keys(['size', 'mode', 'mtime', 'ctime', 'ino', 'dev'], true);
        if ($read[0] !== (int)$stat['size']
            || array_intersect_key($this->_check($path, 0100000), $fields) !== array_intersect_key($stat, $fields)
        ) {
            throw new \RuntimeException(_('A file changed while the move read it.'));
        }
        return $read;
    }

    private function _copy(string $from, string $to, array $entry): void
    {
        $this->_check($from, 0100000);
        $mode = $this->ssh->isGone($to) ? 'xb' : 'wb';
        if ('wb' === $mode) {
            $this->_check($to, 0100000);
        }
        $out = @fopen($this->ssh->sftpUrl($to), $mode);
        if (!is_resource($out)) {
            throw new \RuntimeException(_('A staged file could not be opened for writing.'));
        }
        try {
            if ($this->_transfer($from, $out) !== $entry || !fflush($out)) {
                throw new \RuntimeException(_('A staged file could not be copied in full.'));
            }
        } finally {
            fclose($out);
        }
    }

    /** Hash bytes as read, with a connection check between chunks. */
    private function _transfer(string $path, $out = null): array
    {
        $in = @fopen($this->ssh->sftpUrl($path), 'rb');
        if (!is_resource($in)) {
            throw new \RuntimeException(_('A current image file could not be opened.'));
        }
        $size = 0;
        $hash = hash_init('sha256');
        try {
            while (!feof($in)) {
                ($this->alive)();
                $bytes = fread($in, 1048576);
                if ($bytes === false || ($bytes === '' && !feof($in))) {
                    throw new \RuntimeException(_('A current image file could not be read in full.'));
                }
                $count = strlen($bytes);
                if ($out !== null && $count > 0 && fwrite($out, $bytes) !== $count) {
                    throw new \RuntimeException(_('A staged file could not be written in full.'));
                }
                $size += $count;
                hash_update($hash, $bytes);
            }
            return [$size, hash_final($hash)];
        } finally {
            fclose($in);
        }
    }
}
