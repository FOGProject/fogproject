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

/**
 * The lockout of service/checkcredentials.php, as a class.
 *
 * service/replacehost.php takes a FOG login from FOS, as checkcredentials.php
 * does. The two must share ONE lockout, or a guesser gets five tries at each
 * endpoint. So this class uses the same file, the same JSON and the same
 * constants: 5 bad logins in 300 seconds lock an address. A bad login on one
 * endpoint counts on the other.
 *
 * checkcredentials.php does not call this class yet: tests/credentials-are-
 * not-html-escaped.test.php requires that file to keep 2500 bytes of code,
 * and pulling its limiter out drops it below that. tests/login-rate-limit.
 * test.php pins that the two still agree.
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
     * attempts, as in checkcredentials.php.
     *
     * @param string $file the lockout file
     *
     * @return array
     */
    private static function _read(string $file): array
    {
        $fresh = ['attempts' => 0, 'timestamp' => time()];
        if (!file_exists($file)) {
            return $fresh;
        }
        $data = json_decode((string)@file_get_contents($file), true);
        return is_array($data) ? $data : $fresh;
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
     * @param string $ip the address
     *
     * @return void
     */
    public static function recordBad(string $ip): void
    {
        $file = self::_file($ip);
        // One read. A missing file reads as {0, now}, so it counts as 1.
        $data = self::_read($file);
        $age = time() - ($data['timestamp'] ?? time());
        if ($age < self::LOCKOUT_SECONDS) {
            $data['attempts'] = ($data['attempts'] ?? 0) + 1;
        } else {
            $data = ['attempts' => 1, 'timestamp' => time()];
        }
        @file_put_contents($file, json_encode($data), LOCK_EX);
    }
    /**
     * Forget the address after a good login.
     *
     * @param string $ip the address
     *
     * @return void
     */
    public static function clear(string $ip): void
    {
        @unlink(self::_file($ip));
    }
}
