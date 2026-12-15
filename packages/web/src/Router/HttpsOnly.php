<?php
/**
 * Decides whether a request arrived over HTTPS (RFC 6749 section 3.2).
 *
 * PHP version 7.4+
 *
 * @category HttpsOnly
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Items\Role;

/**
 * A pure test of the request, with no database and no session.
 *
 * Route::__construct() calls it before it reads any credential, so it must
 * never read one. It answers true only on positive evidence: the web server
 * says the connection is TLS, or a proxy the administrator listed says so.
 * Everything else, including a missing variable, is "not HTTPS".
 *
 * SERVER_PORT, REQUEST_SCHEME and the Forwarded header are ignored on
 * purpose: a client can send the last one, and the first two do not prove
 * TLS behind a proxy. X-Forwarded-For stays untrusted everywhere.
 *
 * @category HttpsOnly
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HttpsOnly
{
    /**
     * Whether a trusted proxy entry may be matched.
     *
     * FOGBase::ipInCidr() casts the prefix with (int), so "10.0.0.0/abc" and
     * "10.0.0.0/" would become /0 and trust every client. An entry is usable
     * only when it is a bare address (an exact host), or an address with a
     * numeric prefix from 1 to the family maximum. A /0 is never usable.
     *
     * @param string $entry One entry from the trusted list.
     *
     * @return bool
     */
    public static function entryIsUsable($entry)
    {
        $parts = explode('/', (string)$entry, 2);
        $bin = @inet_pton($parts[0]);
        if (false === $bin) {
            return false;
        }
        if (!isset($parts[1])) {
            return true;
        }
        if (1 !== preg_match('/^\d{1,3}$/', $parts[1])) {
            return false;
        }
        $bits = (int)$parts[1];
        return $bits >= 1 && $bits <= strlen($bin) * 8;
    }
    /**
     * Whether the request came in over HTTPS.
     *
     * The HTTPS variable counts when it is not empty and not "off", the same
     * rule as commons/base.inc.php. Otherwise REMOTE_ADDR must be in the
     * trusted proxy list and every comma-separated X-Forwarded-Proto value
     * must be "https". A REMOTE_ADDR in the IPv4-mapped IPv6 form
     * (::ffff:a.b.c.d) does not match an IPv4 entry: list it in that form.
     *
     * @param array  $server      The $_SERVER array.
     * @param string $trustedList FOG_API_TRUSTED_PROXIES: addresses and CIDR
     *                            ranges separated by commas or whitespace.
     *
     * @return bool
     */
    public static function requestIsHttps(array $server, $trustedList)
    {
        $https = (string)($server['HTTPS'] ?? '');
        if ('' !== $https && 'off' !== strtolower($https)) {
            return true;
        }
        $proto = (string)($server['HTTP_X_FORWARDED_PROTO'] ?? '');
        if ('' === trim($proto)) {
            return false;
        }
        $entries = array_filter(
            Role::splitNetworks($trustedList),
            [self::class, 'entryIsUsable']
        );
        $addr = trim((string)($server['REMOTE_ADDR'] ?? ''));
        if ('' === $addr || !Role::networkListAllows($addr, $entries)) {
            return false;
        }
        foreach (explode(',', $proto) as $value) {
            if ('https' !== strtolower(trim($value))) {
                return false;
            }
        }
        return true;
    }
}
