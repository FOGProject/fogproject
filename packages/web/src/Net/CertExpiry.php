<?php
/**
 * The expiry of the HTTPS certificate this server serves (#2590).
 *
 * PHP version 7.4+
 *
 * @category CertExpiry
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Util\OwnedFile;

/**
 * Reads when the served certificate ends, and decides the notice for it.
 *
 * The Network page and the notices (#3974) both ask here, so the two never
 * disagree on the days left. banner() and daysLeft() are pure. The one
 * connection is the served-certificate read of NetworkServices, which gives
 * up after three seconds. The notices read through cached(), so a page
 * load does not open a TLS connection to this server every time.
 *
 * The cache holds the end time of the certificate, not the days left, so a
 * cached value does not go stale during its lifetime. A null (no HTTPS
 * listener, or an unreadable certificate) is cached too: a broken listener
 * then costs one wait per lifetime, not one per page load.
 *
 * @category CertExpiry
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class CertExpiry
{
    /**
     * How long the notices keep a read of the certificate, in seconds.
     *
     * @var int
     */
    const CACHE_TTL = 3600;
    /**
     * How long they keep a read that shows a notice, in seconds. A new
     * certificate, also one from the installer or the renewal helper, must
     * end the notice soon.
     *
     * @var int
     */
    const CACHE_TTL_PROBLEM = 60;
    /**
     * The session key of the second cache.
     *
     * @var string
     */
    const SESSION_KEY = 'cert_expiry';
    /**
     * The end time (Unix seconds) of the certificate the HTTPS port serves.
     *
     * @param NetworkServices $ns       the services reader
     * @param array|null      $services NetworkServices::services(), when the
     *                                  caller already holds it
     *
     * @return int|null null when nothing listens on HTTPS or the certificate
     *                  cannot be read
     */
    public static function servedExpiry(
        NetworkServices $ns,
        ?array $services = null
    ): ?int {
        $services = $services ?? $ns->services();
        $listening = false;
        foreach ($services as $svc) {
            if ('https' === $svc['key'] && true === $svc['listening']) {
                $listening = true;
            }
        }
        // Asked only when something listens, so a closed port costs no wait.
        if (!$listening) {
            return null;
        }
        $names = $ns->serverNames();
        $pem = NetworkServices::servedCertificate(
            $names['hostname'],
            $ns->servedAddress()
        );
        $cert = null === $pem ? false : openssl_x509_parse($pem);
        if (is_array($cert) && isset($cert['validTo_time_t'])) {
            return (int)$cert['validTo_time_t'];
        }
        return null;
    }
    /**
     * The whole days left until an end time. 0 or less means expired.
     *
     * @param int|null $validTo the end time, Unix seconds
     * @param int      $now     the time now, Unix seconds
     *
     * @return int|null null when the end time is unknown
     */
    public static function daysLeft(?int $validTo, int $now): ?int
    {
        return null === $validTo ? null : (int)ceil(($validTo - $now) / 86400);
    }
    /**
     * Whether a notice shows, and which one.
     *
     * @param int|null $days the days left; null when unknown
     *
     * @return array|null null for no banner; else level ('warning' or
     *                    'danger') and days
     */
    public static function banner(?int $days): ?array
    {
        if (null === $days) {
            return null;
        }
        if ($days <= 0) {
            return ['level' => 'danger', 'days' => $days];
        }
        if ($days <= PxeHealth::CERT_WARN_DAYS) {
            return ['level' => 'warning', 'days' => $days];
        }
        return null;
    }
    /**
     * Whether a stored read is well formed and inside the lifetime.
     *
     * @param mixed $data the stored value: ts and validTo
     * @param int   $now  the time now, Unix seconds
     *
     * @return bool
     */
    private static function _fresh($data, int $now): bool
    {
        if (!is_array($data)
            || !isset($data['ts'])
            || !is_int($data['ts'])
            || $data['ts'] > $now
            || !array_key_exists('validTo', $data)
            || (null !== $data['validTo'] && !is_int($data['validTo']))
        ) {
            return false;
        }
        $ttl = null === self::banner(self::daysLeft($data['validTo'], $now))
            ? self::CACHE_TTL
            : self::CACHE_TTL_PROBLEM;
        return $now - $data['ts'] < $ttl;
    }
    /**
     * The end time through a file cache, with the session as a second tier.
     *
     * The file holds JSON data only: FOG_CACHE_DIR is world-writable, so it
     * never holds code that is included. A file that is unreadable, damaged,
     * older than the lifetime, or not owned by the user this process runs as
     * is read again: another local user could plant a far-future end time and
     * hide the banner. The owner is read with posix_geteuid(); where POSIX is
     * absent no file is trusted and only the session tier serves.
     *
     * Each read is also kept in the session under the same shape. When the
     * file cannot be written (the directory is read-only, or another user
     * owns the file in the sticky directory) or cannot be trusted, the cost
     * is one connection per user per lifetime, not one per page load.
     *
     * @param callable   $fetch   the reader; returns int|null
     * @param string     $file    the cache file
     * @param int        $now     the time now, Unix seconds
     * @param array|null $session the session array, or null with no session
     *
     * @param-out ($session is null ? null : array) $session
     *
     * @return int|null the end time
     */
    public static function cached(
        callable $fetch,
        string $file,
        int $now,
        ?array &$session = null
    ): ?int {
        // OwnedFile::read() refuses a symlink and checks the owner on the
        // open handle it reads from.
        $raw = OwnedFile::read($file);
        $data = null === $raw ? null : json_decode($raw, true);
        if (self::_fresh($data, $now)) {
            return $data['validTo'];
        }
        if (self::_fresh($session[self::SESSION_KEY] ?? null, $now)) {
            return $session[self::SESSION_KEY]['validTo'];
        }
        $validTo = $fetch();
        $entry = ['ts' => $now, 'validTo' => $validTo];
        $json = json_encode($entry);
        // Written to a temp file and renamed, so a reader never sees half
        // a file.
        $tmp = $file . '.' . getmypid() . '.' . mt_rand() . '.tmp';
        $saved = false !== $json
            && false !== @file_put_contents($tmp, $json, LOCK_EX);
        if ($saved) {
            @chmod($tmp, 0600);
            $saved = @rename($tmp, $file);
            if (!$saved) {
                @unlink($tmp);
            }
        }
        // Always kept in the session too. A saved file can still be one this
        // process will not trust (no POSIX extension to read its owner), and
        // without this every page load would connect again.
        if (null !== $session) {
            $session[self::SESSION_KEY] = $entry;
        }
        return $validTo;
    }
}
