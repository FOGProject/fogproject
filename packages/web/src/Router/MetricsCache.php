<?php
/**
 * Keeps a counted value for some seconds: the metrics, and the pool facts.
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
 * Keeps a counted value for some seconds: the metrics, and the pool facts.
 *
 * ADR 0067 D9. Two readers must not double the load, so the first one counts
 * and the others read its result. FOG_CACHE_DIR is world-writable: a file
 * there is trusted only when this process's user owns it and it is not a
 * link. Every failure of a file here ends in a count, never in an error.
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
     * @param bool     $once  True to throw when the other process is still
     *                        counting after the wait. False to count as well.
     *
     * @throws \RuntimeException When $once is true and another one counts.
     *
     * @return array
     */
    public static function remember($name, $keep, $wait, callable $count, $once = false)
    {
        $file = self::file($name);
        $kept = self::_read($file, $keep);
        if (null !== $kept) {
            return $kept;
        }
        $lock = self::_openLock($file . '.lock');
        try {
            $held = null !== $lock && !self::_take($lock, $wait);
            // The process that held the lock has written its result.
            $kept = self::_read($file, $keep);
            if (null !== $kept) {
                return $kept;
            }
            if ($held && $once) {
                throw new \RuntimeException('another scrape is counting ' . $name);
            }
            $value = $count();
            $json = json_encode(['at' => microtime(true), 'value' => $value]);
            if (false === $json || !OwnedFile::write($file, $json)) {
                error_log('FOG cache: cannot write ' . $file . '. Every read counts again.');
            }

            return $value;
        } finally {
            if (null !== $lock) {
                fclose($lock);
            }
        }
    }
    /**
     * The value that was kept last, of any age. It counts nothing.
     *
     * @param string $name The name of the value.
     *
     * @return array|null Null when there is none.
     */
    public static function last($name)
    {
        return self::_read(self::file($name), INF);
    }
    /**
     * The file of a value.
     *
     * Each web root and each database has its own. Each user too: the folder
     * is sticky, so a PHP that now runs as another user cannot replace the
     * file of the old one.
     *
     * @param string $name The name of the value.
     *
     * @return string
     */
    public static function file($name)
    {
        return FOG_CACHE_DIR . DIRECTORY_SEPARATOR . 'metrics.'
            . md5(BASEPATH . '|' . (defined('DATABASE_NAME') ? DATABASE_NAME : ''))
            . '.' . (function_exists('posix_geteuid') ? posix_geteuid() : 'none')
            . '.' . $name . '.json';
    }
    /**
     * Reads a kept value.
     *
     * @param string    $file The file.
     * @param int|float $keep How many seconds it is kept.
     *
     * @return array|null Null when there is none that is fresh and trusted.
     */
    private static function _read($file, $keep)
    {
        $data = json_decode((string)OwnedFile::read($file), true);
        if (!is_array($data) || !is_array($data['value'] ?? null)) {
            return null;
        }
        // A time in the future is not fresh: the clock was put back.
        $age = microtime(true) - (float)($data['at'] ?? 0);

        return $age >= 0 && $age < $keep ? $data['value'] : null;
    }
    /**
     * Takes a lock, or gives up after $wait seconds.
     *
     * @param resource $lock The open lock file.
     * @param float    $wait The longest wait.
     *
     * @return bool False when another process still holds it.
     */
    private static function _take($lock, $wait)
    {
        $end = hrtime(true) / 1e9 + $wait;
        while (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (hrtime(true) / 1e9 >= $end) {
                return false;
            }
            usleep(25000);
        }

        return true;
    }
    /**
     * Opens a lock file, and makes it when it is missing.
     *
     * @param string $path The lock file.
     *
     * @return resource|null Null when it is not a file of this user, or
     *                       cannot be made. The caller counts without it.
     */
    private static function _openLock($path)
    {
        clearstatcache(true, $path);
        if (!is_link($path) && !file_exists($path)) {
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
            clearstatcache(true, $path);
        }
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
