<?php
/**
 * The per-IP lockout of a PXE-side login (#3049).
 *
 * PHP version 7.4+
 *
 * @category LoginRateLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Auth;

use FOG\Base\FOGBase;

/**
 * The lockout of service/checkcredentials.php, as a class.
 *
 * service/replacehost.php takes a FOG login from FOS, as checkcredentials.php
 * does. The two must share ONE lockout, or a guesser gets five tries at each
 * endpoint. So this class uses the same file and the same constants: 5 bad
 * logins in 300 seconds lock an address. A bad login on one endpoint counts on
 * the other. Registration and Replace Existing Host use it too, and the boot
 * menu and the advanced menu through FOGBase::authenticateOnly() (#3633).
 *
 * The file is {attempts, timestamp, names}. `attempts` is every bad login of
 * the address, and it alone locks. `names` counts them by the hash of
 * the name (trimmed, lower case), never the name, so that a good sign-in forgets
 * the failures of its own name and of no other: a guesser with one account
 * gets no new tries at a second one. Failures in no name of the map (a file
 * of the old shape, or no name given) end only with the window.
 *
 * Every change holds one exclusive lock from the read to the write, so
 * guesses at the same moment each count. A file that cannot be opened or
 * locked counts nothing and shows no error. Each lock is tried for one second
 * at most. Only the PHP user can read the file. Content that is not a window
 * of this shape is a fresh window.
 *
 * @category LoginRateLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class LoginRateLimit
{
    /**
     * Bad logins that lock an address.
     */
    const MAX_ATTEMPTS = 5;
    /**
     * Seconds a window lasts, and the lock with it.
     */
    const LOCKOUT_SECONDS = 300;
    /**
     * The address of this request: REMOTE_ADDR when it is an IP, else
     * 0.0.0.0, as checkcredentials.php reads it.
     *
     * @return string
     */
    public static function remoteIP(): string
    {
        $ip = filter_input(INPUT_SERVER, 'REMOTE_ADDR');
        return filter_var($ip, FILTER_VALIDATE_IP) ? (string)$ip : '0.0.0.0';
    }
    /**
     * The lockout file of an address.
     *
     * @param string $ip the address
     *
     * @return string
     */
    private static function _file(string $ip): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR
            . 'fog_auth_ratelimit_' . md5($ip);
    }
    /**
     * The stored window. A file that is missing or unreadable reads as no
     * attempts, as in checkcredentials.php. The shared lock keeps a read out
     * of the middle of a write, which would read as no attempts. A lock that
     * cannot be had in time is not waited for: the file is read without it.
     *
     * @param string $file the lockout file
     *
     * @return array
     */
    private static function _read(string $file): array
    {
        $handle = file_exists($file) ? @fopen($file, 'r') : false;
        if (false === $handle) {
            return self::_decode('');
        }
        self::_lock($handle, LOCK_SH);
        $data = self::_contents($handle);
        fclose($handle);
        return $data;
    }
    /**
     * The window of an open file. A window is a few names, so the read has a
     * limit: a huge file is cut and reads as fresh.
     *
     * @param resource $handle the open file
     *
     * @return array
     */
    private static function _contents($handle): array
    {
        return self::_decode((string)stream_get_contents($handle, 65536));
    }
    /**
     * Takes a lock, with a few short tries, one second in all.
     *
     * @param resource $handle the open file
     * @param int      $type   LOCK_SH or LOCK_EX
     *
     * @return bool
     */
    private static function _lock($handle, int $type): bool
    {
        for ($try = 0; $try < 50; $try++) {
            if (@flock($handle, $type | LOCK_NB)) {
                return true;
            }
            usleep(20000);
        }
        return false;
    }
    /**
     * The window a file holds. Anything that is not one reads as fresh: a
     * count that is not a whole number of 0 or more, or a time that is
     * missing, not a whole number or in the future.
     *
     * @param string $json the file contents
     *
     * @return array attempts, timestamp and, when it holds any, names
     */
    private static function _decode(string $json): array
    {
        $fresh = ['attempts' => 0, 'timestamp' => time()];
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return $fresh;
        }
        $time = $data['timestamp'] ?? null;
        $names = $data['names'] ?? [];
        if (!is_int($time) || $time > $fresh['timestamp'] || !is_array($names)) {
            return $fresh;
        }
        foreach (array_merge([$data['attempts'] ?? null], array_values($names)) as $count) {
            if (!is_int($count) || $count < 0) {
                return $fresh;
            }
        }
        $window = ['attempts' => $data['attempts'], 'timestamp' => $time];
        return $names ? $window + ['names' => $names] : $window;
    }
    /**
     * Changes the window of a file, under one exclusive lock from the read to
     * the write. A file that cannot be opened or locked is left as it is.
     *
     * @param string   $file   the lockout file
     * @param callable $change takes the window, returns the new one, or null
     *                         to remove the file
     *
     * @return void
     */
    private static function _update(string $file, callable $change): void
    {
        // Again when clear() removed the file while this waited for its lock:
        // a count written to the removed file would be lost.
        for ($try = 0; $try < 10; $try++) {
            // A new file is readable for the PHP user only.
            $mask = umask(0077);
            $handle = @fopen($file, 'c+');
            umask($mask);
            if (false === $handle) {
                return;
            }
            if (!self::_lock($handle, LOCK_EX)) {
                fclose($handle);
                return;
            }
            clearstatcache(true, $file);
            $onDisk = @stat($file);
            if (false === $onDisk || $onDisk['ino'] !== fstat($handle)['ino']) {
                fclose($handle);
                continue;
            }
            // A file made before this class set the mode keeps its old one.
            @chmod($file, 0600);
            $data = $change(self::_contents($handle));
            if (null === $data) {
                @unlink($file);
            } else {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string)json_encode($data));
                fflush($handle);
            }
            // Closing releases the lock.
            fclose($handle);
            return;
        }
    }
    /**
     * The key of a user name in the file. Never the name itself.
     *
     * Narrow on purpose, unlike RateLimit::nameIdentity(): only outer space
     * and case are folded, and the part after `@` is kept. A wide key would
     * let the holder of `alice@other.example` forget the failures of `alice`.
     * A narrow one gives no new tries: the total of the address locks.
     *
     * @param string $name the name that was tested
     *
     * @return string
     */
    private static function _nameKey(string $name): string
    {
        return substr(hash('sha256', mb_strtolower(trim($name), 'UTF-8')), 0, 32);
    }
    /**
     * Whether the address is locked out.
     *
     * @param string $ip the address
     *
     * @return bool
     */
    public static function locked(string $ip): bool
    {
        $data = self::_read(self::_file($ip));
        $age = time() - ($data['timestamp'] ?? time());
        return ($data['attempts'] ?? 0) >= self::MAX_ATTEMPTS
            && $age < self::LOCKOUT_SECONDS;
    }
    /**
     * Count one bad login. An old window restarts at one.
     *
     * Not one that was refused for a database fault: the password was not
     * tested (#3909).
     *
     * @param string $ip   the address
     * @param string $name the name that was tested, '' for none
     *
     * @return void
     */
    public static function recordBad(string $ip, string $name): void
    {
        if (FOGBase::$pluginsUnread) {
            return;
        }
        self::_update(self::_file($ip), static function (array $data) use ($name) {
            $age = time() - ($data['timestamp'] ?? time());
            if ($age >= self::LOCKOUT_SECONDS) {
                $data = ['attempts' => 0, 'timestamp' => time()];
            }
            $data['attempts'] = ($data['attempts'] ?? 0) + 1;
            if ('' !== $name) {
                $key = self::_nameKey($name);
                $data['names'][$key] = ($data['names'][$key] ?? 0) + 1;
            }
            return $data;
        });
    }
    /**
     * Forget the failures of one name after its good login. The failures of
     * other names stay, and the window does not move. The file goes when none
     * are left.
     *
     * @param string $ip   the address
     * @param string $name the name that signed in, '' forgets nothing
     *
     * @return void
     */
    public static function clear(string $ip, string $name): void
    {
        $file = self::_file($ip);
        if ('' === $name || !file_exists($file)) {
            return;
        }
        self::_update($file, static function (array $data) use ($name) {
            // An old window holds no failures.
            if (time() - ($data['timestamp'] ?? time()) >= self::LOCKOUT_SECONDS) {
                return null;
            }
            $key = self::_nameKey($name);
            $data['attempts'] = ($data['attempts'] ?? 0) - ($data['names'][$key] ?? 0);
            unset($data['names'][$key]);
            return $data['attempts'] > 0 ? $data : null;
        });
    }
}
