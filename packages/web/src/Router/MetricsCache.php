<?php
/**
 * Keeps the counted metrics for a few seconds.
 *
 * PHP version 7.4+
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Util\OwnedFile;

/**
 * Keeps the counted metrics for a few seconds.
 *
 * ADR 0067 D9. Two scrapers must not double the load, so the first one counts
 * and the others read its result. FOG_CACHE_DIR is world-writable: a file
 * there is trusted only when this process's user owns it and it is not a
 * link. Every failure here ends in a count, never in an error.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class MetricsCache
{
    /**
     * The kept value, or the result of $count, which is then kept.
     *
     * @param string   $name  The name of the value.
     * @param int      $keep  How many seconds it is kept.
     * @param float    $wait  How many seconds to wait for another process
     *                        that is counting the same value.
     * @param callable $count Counts the value. It returns an array.
     *
     * @return array
     */
    public static function remember($name, $keep, $wait, callable $count)
    {
        $file = self::file($name);
        $kept = self::_read($file, $keep);
        if (null !== $kept) {
            return $kept;
        }
        $lock = self::_lock($file . '.lock', $wait);
        try {
            // The process that held the lock has written its result.
            $kept = self::_read($file, $keep);
            if (null !== $kept) {
                return $kept;
            }
            $value = $count();
            self::_write($file, $value);

            return $value;
        } finally {
            if (null !== $lock) {
                fclose($lock);
            }
        }
    }
    /**
     * The file of a value. Each web root and each database has its own.
     *
     * @param string $name The name of the value.
     *
     * @return string
     */
    public static function file($name)
    {
        return FOG_CACHE_DIR . DIRECTORY_SEPARATOR . 'metrics.'
            . md5(BASEPATH . '|' . (defined('DATABASE_NAME') ? DATABASE_NAME : ''))
            . '.' . $name . '.json';
    }
    /**
     * Reads a kept value.
     *
     * @param string $file The file.
     * @param int    $keep How many seconds it is kept.
     *
     * @return array|null Null when there is none that is fresh and trusted.
     */
    private static function _read($file, $keep)
    {
        clearstatcache(true, $file);
        // is_file() first: to open a planted FIFO waits for a writer.
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string)OwnedFile::read($file), true);
        if (!is_array($data) || !is_array($data['value'] ?? null)) {
            return null;
        }
        // A time in the future is not fresh: the clock was put back.
        $age = microtime(true) - (float)($data['at'] ?? 0);

        return $age >= 0 && $age < $keep ? $data['value'] : null;
    }
    /**
     * Writes a value under a temporary name, then renames it.
     *
     * The rename replaces a link and does not follow it.
     *
     * @param string $file  The file.
     * @param array  $value The value.
     *
     * @return void
     */
    private static function _write($file, array $value)
    {
        $json = json_encode(['at' => microtime(true), 'value' => $value]);
        if (false === $json) {
            return;
        }
        $temporary = $file . '.' . bin2hex(random_bytes(8));
        // 'x' makes a new file or fails. It never opens one that exists.
        $handle = @fopen($temporary, 'xb');
        if (false === $handle) {
            return;
        }
        $written = @chmod($temporary, 0600) && strlen($json) === @fwrite($handle, $json);
        fclose($handle);
        if (!$written || !@rename($temporary, $file)) {
            @unlink($temporary);
        }
    }
    /**
     * Takes the lock of a value, or gives up after $wait seconds.
     *
     * @param string $path The lock file.
     * @param float  $wait The longest wait.
     *
     * @return resource|null The open lock, or null. The caller counts in
     *                       both cases.
     */
    private static function _lock($path, $wait)
    {
        $handle = self::_openLock($path);
        if (null === $handle) {
            // Made under a random name, then linked: link() fails on a name
            // that exists. fopen('x') does not: PHP follows a planted link
            // whose target is missing, and makes the target.
            $temporary = $path . '.' . bin2hex(random_bytes(8));
            if (!@touch($temporary)) {
                return null;
            }
            @chmod($temporary, 0600);
            @link($temporary, $path);
            @unlink($temporary);
            $handle = self::_openLock($path);
        }
        if (null === $handle) {
            return null;
        }
        $end = hrtime(true) / 1e9 + $wait;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) / 1e9 >= $end) {
                fclose($handle);

                return null;
            }
            usleep(25000);
        }

        return $handle;
    }
    /**
     * Opens a lock file that exists, when it is a file of this user.
     *
     * @param string $path The lock file.
     *
     * @return resource|null
     */
    private static function _openLock($path)
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || !function_exists('posix_geteuid')) {
            return null;
        }
        $handle = @fopen($path, 'r+b');
        if (false === $handle) {
            return null;
        }
        $stat = fstat($handle);
        if (false === $stat || $stat['uid'] !== posix_geteuid()) {
            fclose($handle);

            return null;
        }

        return $handle;
    }
}
