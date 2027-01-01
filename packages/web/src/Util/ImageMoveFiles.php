<?php
/**
 * The files of a move on its storage node (#3128, ADR 0072).
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Net\FOGSSH;

/**
 * The looks and the small steps of the main server, over SFTP. It copies no
 * image file: fog-image-move does that on the node.
 *
 * A method throws when the node gives no answer. So no answer is never an answer
 * about a file.
 */
final class ImageMoveFiles
{
    /** What look() says about the folder of an image. */
    const RIGHT = 'right';
    const CHANGED = 'changed';
    const MISSING = 'missing';
    /** The folders of the jobs, in the home folder of the storage account. */
    const JOBS = '.fog-image-move';
    /** The largest result.json that FOG reads. */
    const RESULT_BYTES = 4096;

    private $ssh;
    private $alive;

    public function __construct(FOGSSH $ssh, callable $alive)
    {
        $this->ssh = $ssh;
        $this->alive = $alive;
    }

    /** Check every ancestor of Current. Only publication may make parents. */
    public function folder(string $root, string $relative, bool $createParents = false): string
    {
        $parts = explode('/', trim($relative, '/'));
        $leaf = array_pop($parts);
        $path = $root;
        foreach (array_merge($parts, [$leaf]) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || !self::_isPlainName($part)) {
                throw new \RuntimeException(_('An unsafe path was found in the current image.'));
            }
        }
        foreach ($parts as $part) {
            $path .= '/' . $part;
            if ($createParents) {
                ($this->alive)();
                $this->_directory($path);
            } elseif ($this->exists($path)) {
                $this->_check($path, 0040000);
            } else {
                // The rest of the path cannot already exist.
                return $root . '/' . trim($relative, '/');
            }
        }
        return $path . '/' . $leaf;
    }

    /**
     * The files of a folder and its empty folders.
     *
     * @throws \RuntimeException when a part of it cannot be read
     *
     * @return array|null path => [size, time in seconds], or null for an empty
     *                    folder. Null when it has a link, a special file or a
     *                    name that a move refuses
     */
    public function listing(string $folder): ?array
    {
        $this->_check($folder, 0040000);
        $files = [];
        if (!$this->_walk($folder, '', $files)) {
            return null;
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * Compares the folder of an image with a list. The caller knows that the
     * pool is mounted.
     *
     * @param string $root     The SFTP path of the pool.
     * @param string $relative The image path.
     * @param array  $files    A list of listing().
     *
     * @throws \RuntimeException when the node gives no answer
     *
     * @return string RIGHT; CHANGED for a real folder with something else in
     *                it; MISSING for all others
     *
     * @phpstan-impure
     */
    public function look(string $root, string $relative, array $files): string
    {
        $path = $root;
        foreach (explode('/', trim($relative, '/')) as $part) {
            $path .= '/' . $part;
            if (!$this->exists($path) || !$this->_isType($path, 0040000)) {
                return self::MISSING;
            }
        }
        $now = $this->listing($path);
        if ([] === $now) {
            return self::MISSING;
        }
        return $now === $files ? self::RIGHT : self::CHANGED;
    }

    /**
     * Is something at this path? It throws when nobody can tell.
     *
     * @phpstan-impure
     */
    public function exists(string $path): bool
    {
        if ($this->ssh->isGone($path)) {
            return false;
        }
        if (is_array(@$this->ssh->sftp_lstat($path))) {
            return true;
        }
        throw self::_problem(_('The storage node did not say whether %s is there.'), $path);
    }

    /** Makes the folder for the private copies in a pool, and gives its path. */
    public function moveFolder(string $root, string $serverDir): string
    {
        $path = $root;
        foreach (['.chunks', $serverDir, 'move'] as $part) {
            $path .= '/' . $part;
            $this->_directory($path);
        }
        return $path;
    }

    /** The folder itself, or the nearest one above it that is there. */
    public function nearest(string $path): string
    {
        while ('/' !== $path && !$this->exists($path)) {
            $path = dirname($path);
        }
        return $path;
    }

    /** Is there a folder of another FOG server in .chunks of a pool? */
    public function hasOtherServer(string $root, string $serverDir): bool
    {
        if (!$this->exists($root . '/.chunks')) {
            return false;
        }
        $names = $this->ssh->listDir($root . '/.chunks');
        if (!is_array($names)) {
            throw new \RuntimeException(sprintf(_('The folder %s cannot be read.'), $root . '/.chunks'));
        }
        return [] !== array_filter($names, static function ($name) use ($serverDir): bool {
            return $name !== $serverDir && ImageArchiveStore::validServerDir((string)$name);
        });
    }

    /**
     * Puts the plan and the lock file of a job on the node, when they are not
     * there. The lock is the last one, so with a lock the plan is complete.
     */
    public function putJob(string $token, array $plan): void
    {
        $jobs = $this->_home() . '/' . self::JOBS;
        $this->_directory($jobs, 0700);
        $folder = $jobs . '/' . $token;
        $this->_directory($folder, 0700);
        if (!$this->exists("$folder/lock") || !$this->exists("$folder/plan.json")) {
            $this->_put("$folder/plan.json", json_encode($plan, JSON_THROW_ON_ERROR));
            $this->_put("$folder/lock", '');
        }
    }

    /**
     * The result of the copy.
     *
     * @return array{state: string, manifest: string, reason: string}|null null
     *         when there is none yet. The state is copied, failed or bad
     */
    public function result(string $token): ?array
    {
        $path = $this->_home() . '/' . self::JOBS . '/' . $token . '/result.json';
        if (!$this->exists($path)) {
            return null;
        }
        $bad = ['state' => 'bad', 'manifest' => 'none', 'reason' => ''];
        $stat = @$this->ssh->sftp_lstat($path);
        if (!is_array($stat)) {
            throw new \RuntimeException(_('The result of the copy cannot be read.'));
        }
        if (0100000 !== (($stat['mode'] ?? 0) & 0170000) || ($stat['size'] ?? 0) > self::RESULT_BYTES) {
            return $bad;
        }
        $text = $this->ssh->readSmallFile($path, self::RESULT_BYTES);
        if (null === $text || strlen($text) !== (int)$stat['size']) {
            throw new \RuntimeException(_('The result of the copy cannot be read.'));
        }
        $result = json_decode($text, true);
        if (!is_array($result) || ($result['token'] ?? null) !== $token
            || !in_array($result['state'] ?? null, ['copied', 'failed'], true)
            || !in_array($result['manifest'] ?? null, ['full', 'extra', 'mismatch', 'none'], true)
            || !in_array($result['reason'] ?? null, ['', 'plan', 'read', 'reread', 'write', 'type', 'sync', 'compare', 'stopped'], true)
        ) {
            return $bad;
        }
        return ['state' => $result['state'], 'manifest' => $result['manifest'], 'reason' => $result['reason']];
    }

    /** Removes the folder of a job. It holds no image file. */
    public function removeJob(string $token): void
    {
        $this->ssh->delete($this->_home() . '/' . self::JOBS . '/' . $token);
    }

    private function _home(): string
    {
        $home = @$this->ssh->sftp_realpath('.');
        if (!is_string($home) || '/' !== substr($home, 0, 1)) {
            throw new \RuntimeException(_('The home folder of the storage account cannot be read.'));
        }
        return rtrim($home, '/');
    }

    private function _put(string $path, string $text): void
    {
        ($this->alive)();
        $file = @fopen($this->ssh->sftpUrl($path), 'wb');
        $done = is_resource($file);
        for ($at = 0; $done && $at < strlen($text); $at += (int)$count) {
            // A write over SFTP can take a part only.
            $count = @fwrite($file, substr($text, $at, 32768));
            $done = (int)$count > 0;
        }
        if (is_resource($file)) {
            $done = @fclose($file) && $done;
        }
        $stat = $done ? @$this->ssh->sftp_lstat($path) : false;
        if (!is_array($stat) || strlen($text) !== (int)($stat['size'] ?? -1)) {
            throw new \RuntimeException(_('The plan of the copy could not be written on the storage node.'));
        }
    }

    private static function _isPlainName($name): bool
    {
        // u: a name that is not UTF-8 is refused too, as the stored list is JSON.
        return is_string($name) && 1 === preg_match('/\A[^\/\\\\%\x00-\x1f\x7f]+\z/Du', $name)
            && !SyncPathRules::isPoolAliasPath($name);
    }

    /** False when the folder has something that a move refuses. */
    private function _walk(string $base, string $relative, array &$files): bool
    {
        $directory = $base . ($relative === '' ? '' : '/' . $relative);
        $names = $this->ssh->listDir($directory);
        if (!is_array($names)) {
            throw new \RuntimeException(_('A folder of the current image cannot be read.'));
        }
        if ([] === $names && '' !== $relative) {
            $files[$relative] = null;
        }
        foreach ($names as $name) {
            ($this->alive)();
            if (!self::_isPlainName($name) || in_array($name, [StoreId::FILE, StoreId::COPY], true)) {
                return false;
            }
            $path = $directory . '/' . $name;
            $rel = $relative === '' ? $name : $relative . '/' . $name;
            $stat = @$this->ssh->sftp_lstat($path);
            if (!is_array($stat) || !isset($stat['mode'], $stat['size'], $stat['mtime'])) {
                throw new \RuntimeException(_('A file of the current image cannot be read.'));
            }
            $type = $stat['mode'] & 0170000;
            if (0040000 === $type) {
                if (!$this->_walk($base, $rel, $files)) {
                    return false;
                }
            } elseif (0100000 === $type) {
                $files[$rel] = [(int)$stat['size'], (int)$stat['mtime']];
            } else {
                return false;
            }
        }
        return true;
    }

    /** A text with a path. StoragePaths::shortText() has the one without it. */
    private static function _problem(string $text, string $path): \RuntimeException
    {
        return new \RuntimeException(sprintf($text, $path), 0, new \RuntimeException(_('The folder of the image cannot be moved.')));
    }

    private function _directory(string $path, int $mode = 0755): void
    {
        if (!$this->exists($path) && !@$this->ssh->sftp_mkdir($path, $mode, false)) {
            throw self::_problem(_('The folder %s could not be made on the storage node.'), $path);
        }
        $this->_check($path, 0040000);
    }

    private function _isType(string $path, int $type): bool
    {
        $stat = @$this->ssh->sftp_lstat($path);
        if (!is_array($stat)) {
            throw self::_problem(_('The storage node did not say whether %s is there.'), $path);
        }
        return (($stat['mode'] ?? 0) & 0170000) === $type;
    }

    private function _check(string $path, int $type): void
    {
        if (!$this->_isType($path, $type)) {
            throw self::_problem(_('%s is a link or is not a folder.'), $path);
        }
    }
}
