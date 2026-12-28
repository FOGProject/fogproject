<?php
/**
 * The files that a failed HTTPS capture left on a storage node.
 *
 * PHP version 7.4+
 *
 * @category CaptureLeftovers
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

namespace FOG\Util;

/**
 * Judges and deletes one folder <store>/dev-https/<host MAC>/, which
 * UploadToken::prepareFolder() makes for an HTTPS capture. A capture that
 * landed moved its folder away, so an old one is what a failed capture left.
 *
 * It asks nothing about tasks: ImageVerify::_captureSweep() does that before it
 * starts chunk-index.php, which calls drop() as the storage account. That
 * script boots no FOG and has no autoloader, so this class uses no other one.
 *
 * When in doubt the folder stays.
 *
 * @category CaptureLeftovers
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class CaptureLeftovers
{
    /**
     * UploadToken::STAGING, which this class cannot load. A test compares them.
     *
     * @var string
     */
    const STAGING = 'dev-https';
    /**
     * A folder is deleted when nothing in it changed for longer than this.
     *
     * @var int
     */
    const MAX_AGE = 7 * 86400;
    /** Why a folder stays, from look(). */
    const NOT_MOUNTED = 'not mounted';
    const NOT_A_CAPTURE = 'not a capture folder';
    const UNREADABLE = 'unreadable';
    const OTHER_CONTENT = 'other content';
    const YOUNG = 'young';
    /** Why drop() stopped after look() let the folder go. */
    const CHANGED = 'the folder changed';
    const PARENT_GONE = 'the service is gone';

    /**
     * Whether the mount marker of the installer is in the store. The mount
     * point of a disk that is not mounted is a folder too.
     *
     * @param string $root The store.
     *
     * @return bool
     */
    public static function isMounted(string $root): bool
    {
        $marker = $root . '/.mntcheck';
        clearstatcache(true, $marker);
        return is_file($marker);
    }

    /**
     * The names in the staging folder of a store. look() judges each one.
     *
     * @param string $root The store.
     *
     * @return string[]|null null when the folder is there and cannot be read
     */
    public static function names(string $root): ?array
    {
        $staging = $root . '/' . self::STAGING;
        clearstatcache();
        // No capture over HTTPS yet, or something that FOG did not make.
        if (!self::_isKind($staging, 0040000)) {
            return [];
        }
        $names = @scandir($staging);
        return false === $names ? null : array_values(array_diff($names, ['.', '..']));
    }

    /**
     * Whether a folder may go, by what is on the disk. It reads with lstat()
     * only and never follows a link.
     *
     * @param string $root The store.
     * @param string $name The name in the staging folder.
     *
     * @return array{why: string, folder: string, files: string[], size: int, age: int}
     *               why is '' when the folder may go, else a constant above
     */
    public static function look(string $root, string $name): array
    {
        $facts = ['why' => '', 'folder' => '', 'files' => [], 'size' => 0, 'age' => 0];
        clearstatcache();
        if (!self::isMounted($root)) {
            return ['why' => self::NOT_MOUNTED] + $facts;
        }
        // The names that UploadToken::macDir() gives, and no other.
        $dir = $root . '/' . self::STAGING . '/' . $name;
        if (1 !== preg_match('/\A[0-9a-f]{12}\z/', $name)
            || !self::_isKind(dirname($dir), 0040000)
            || !self::_isKind($dir, 0040000)
        ) {
            return ['why' => self::NOT_A_CAPTURE] + $facts;
        }
        $stat = @lstat($dir);
        $names = @scandir($dir);
        if (false === $stat || false === $names) {
            return ['why' => self::UNREADABLE] + $facts;
        }
        $facts['folder'] = self::_folderID($stat);
        $newest = (int)$stat['mtime'];
        foreach (array_diff($names, ['.', '..']) as $file) {
            $stat = @lstat($dir . '/' . $file);
            if (false === $stat) {
                return ['why' => self::UNREADABLE] + $facts;
            }
            if (0100000 !== ($stat['mode'] & 0170000)) {
                return ['why' => self::OTHER_CONTENT] + $facts;
            }
            $newest = max($newest, (int)$stat['mtime']);
            $facts['files'][] = (string)$file;
            $facts['size'] += (int)$stat['size'];
        }
        // A time in the future gives an age below 0, which is young.
        $facts['age'] = time() - $newest;
        if ($facts['age'] <= self::MAX_AGE) {
            $facts['why'] = self::YOUNG;
        }
        return $facts;
    }

    /**
     * Deletes the files of a folder and then the empty folder, when look()
     * still lets it go. A folder with many files takes time, so it looks again
     * before each step, and stops at the first change or failure. rmdir()
     * refuses a folder that got a new file meanwhile.
     *
     * @param string   $root       The store.
     * @param string   $name       The name in the staging folder.
     * @param callable $parentGone fn(): bool, whether the service that asked
     *                             the tasks is gone.
     *
     * @return string '' when the folder is gone, else why it is not
     */
    public static function drop(string $root, string $name, callable $parentGone): string
    {
        $facts = self::look($root, $name);
        if ('' !== $facts['why']) {
            return $facts['why'];
        }
        $dir = $root . '/' . self::STAGING . '/' . $name;
        foreach ($facts['files'] as $file) {
            $why = self::_whyStop($dir, $facts['folder'], $parentGone);
            if ('' !== $why) {
                return $why;
            }
            $stat = @lstat($dir . '/' . $file);
            if (false === $stat
                || 0100000 !== ($stat['mode'] & 0170000)
                || time() - (int)$stat['mtime'] <= self::MAX_AGE
            ) {
                return self::CHANGED;
            }
            if (!@unlink($dir . '/' . $file)) {
                return 'cannot delete ' . $file;
            }
        }
        $why = self::_whyStop($dir, $facts['folder'], $parentGone);
        if ('' !== $why) {
            return $why;
        }
        return @rmdir($dir) ? '' : 'cannot delete the folder';
    }

    /**
     * Whether a delete must stop now. The age of the folder is not asked: each
     * delete in it makes it new.
     *
     * @param string   $dir        The folder.
     * @param string   $folder     What look() gave for it.
     * @param callable $parentGone As for drop().
     *
     * @return string '' to go on
     */
    private static function _whyStop(string $dir, string $folder, callable $parentGone): string
    {
        if ($parentGone()) {
            return self::PARENT_GONE;
        }
        clearstatcache();
        $stat = @lstat($dir);
        return false !== $stat && $folder === self::_folderID($stat) ? '' : self::CHANGED;
    }

    /**
     * The device and the inode of a folder: another one with the same name has
     * other numbers.
     *
     * @param array<int|string, int> $stat From lstat().
     *
     * @return string
     */
    private static function _folderID(array $stat): string
    {
        return $stat['dev'] . ':' . $stat['ino'];
    }

    /** Whether a path is of a file type (S_IFMT) itself, not through a link. */
    private static function _isKind(string $path, int $type): bool
    {
        $stat = @lstat($path);
        return false !== $stat && $type === ($stat['mode'] & 0170000);
    }
}
