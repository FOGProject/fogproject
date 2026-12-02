<?php
/**
 * Checks that a relay scope can work: the return route, the leases, the
 * sentences for the Routing and Relay page.
 *
 * PHP version 7.4+
 *
 * @category RelayDiagnostics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Checks that a relay scope can work (#2313).
 *
 * A DHCP relay forwards the requests of its clients to this server. The server
 * answers to the relay's address, so it needs a route to it. Every function
 * here is pure: no database, no file, no clock. The page reads
 * /proc/net/route, the lease rows and the scope rows, and passes the text and
 * the arrays in.
 *
 * @category RelayDiagnostics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RelayDiagnostics
{
    /**
     * The route the server uses to send a packet to an address.
     *
     * /proc/net/route holds each address as one little-endian hex word. The
     * longest prefix wins; the lower metric breaks a tie. A route that is not
     * up (flag 1) is ignored.
     *
     * @param string $procNetRoute the text of /proc/net/route
     * @param string $ip           an IPv4 address
     *
     * @return array|null iface, gateway ('' for a directly connected
     *                    network), prefix; null when no route matches
     */
    public static function routeFor(string $procNetRoute, string $ip): ?array
    {
        if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $target = (int)ip2long($ip) & 0xFFFFFFFF;
        $best = null;
        $bestMetric = 0;
        foreach (preg_split('/\R/', $procNetRoute) ?: [] as $line) {
            $f = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            // The header line has no hex word in its second field.
            if (!is_array($f) || count($f) < 8
                || !preg_match('/^[0-9A-Fa-f]{8}$/', $f[1])
                || !preg_match('/^[0-9A-Fa-f]{8}$/', $f[2])
                || !preg_match('/^[0-9A-Fa-f]{8}$/', $f[7])
                || !ctype_xdigit($f[3])
            ) {
                continue;
            }
            if (!((int)hexdec($f[3]) & 1)) {
                continue;
            }
            $dest = self::_word($f[1]);
            $mask = self::_word($f[7]);
            if (($target & $mask) !== $dest) {
                continue;
            }
            $prefix = substr_count(decbin($mask), '1');
            $metric = (int)$f[6];
            if (null === $best || $prefix > $best['prefix']
                || ($prefix === $best['prefix'] && $metric < $bestMetric)
            ) {
                $gw = self::_word($f[2]);
                $best = [
                    'iface' => $f[0],
                    'gateway' => 0 === $gw ? '' : long2ip($gw),
                    'prefix' => $prefix,
                ];
                $bestMetric = $metric;
            }
        }
        return $best;
    }
    /**
     * Decodes one little-endian hex word of /proc/net/route.
     *
     * @param string $hex 8 hex characters
     *
     * @return int the address as an unsigned integer
     */
    private static function _word(string $hex): int
    {
        $n = unpack('N', strrev((string)hex2bin($hex)));
        return (int)$n[1];
    }
    /**
     * How many IPv4 leases are inside a network, and the newest seen time.
     *
     * @param array  $leases  rows with family ('v4' or 'v6'), address, seen
     * @param string $network the network address
     * @param int    $prefix  the prefix length
     *
     * @return array count, newest ('' when there is no lease)
     */
    public static function leaseStats(
        array $leases,
        string $network,
        int $prefix
    ): array {
        $out = ['count' => 0, 'newest' => ''];
        if (false === filter_var($network, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
            || $prefix < 0 || $prefix > 32
        ) {
            return $out;
        }
        $mask = 0 === $prefix ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
        $net = (int)ip2long($network) & $mask;
        foreach ($leases as $lease) {
            if ('v4' !== (string)($lease['family'] ?? '')) {
                continue;
            }
            $addr = (string)($lease['address'] ?? '');
            if (false === filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || ((int)ip2long($addr) & $mask) !== $net
            ) {
                continue;
            }
            ++$out['count'];
            $seen = (string)($lease['seen'] ?? '');
            if ($seen > $out['newest']) {
                $out['newest'] = $seen;
            }
        }
        return $out;
    }
    /**
     * The reasons a relay scope cannot work, one sentence each.
     *
     * @param array      $scope        name, enabled, state, message, router
     * @param array|null $route        routeFor() for the scope's router
     * @param bool       $dhcpOn       FOG serves DHCP (DHCP_enabled is yes)
     * @param bool       $listening    something listens on UDP 67
     * @param array      $ifaceUp      interface name => whether it is up
     * @param bool       $routesRead   the routing table could be read
     *
     * @return array the sentences; empty when nothing is wrong
     */
    public static function problems(
        array $scope,
        ?array $route,
        bool $dhcpOn,
        bool $listening,
        array $ifaceUp,
        bool $routesRead = true
    ): array {
        $out = [];
        if (!$dhcpOn) {
            $out[] = _(
                'FOG does not serve DHCP on this server, so it does not '
                . 'serve relay scopes. Use another DHCP server (see Another '
                . 'DHCP server) or turn on DHCP in the installer.'
            );
        }
        if (!$listening) {
            $out[] = _(
                'Nothing listens on UDP port 67, so the DHCP service is not '
                . 'running. Start the DHCP service on this server.'
            );
        }
        if (empty($scope['enabled'])) {
            $out[] = _(
                'This scope is disabled. Enable it on the DHCP Scopes page.'
            );
        } elseif ('failed' === (string)($scope['state'] ?? '')) {
            $out[] = sprintf(
                _('The service failed to apply this scope: %s'),
                (string)($scope['message'] ?? '')
            );
        }
        if (!$routesRead) {
            $out[] = _(
                'This page cannot read the routing table, so it cannot check '
                . 'the return route.'
            );
        } elseif (null === $route && '' === (string)($scope['router'] ?? '')) {
            // No router set: the lookup was for the scope network itself.
            $out[] = _(
                'This server has no route to the scope network, so it cannot '
                . 'send an offer back to the relay. Add a route to that '
                . 'network.'
            );
        } elseif (null === $route) {
            $out[] = _(
                'This server has no route to the scope router, so it cannot '
                . 'send an offer back to the relay. Add a route to the '
                . 'router.'
            );
        } elseif (isset($ifaceUp[$route['iface']])
            && !$ifaceUp[$route['iface']]
        ) {
            $out[] = sprintf(
                _(
                    'The return route uses the interface %s, which is down. '
                    . 'Bring the interface up.'
                ),
                $route['iface']
            );
        }
        return $out;
    }
    /**
     * The hint for a scope that no client has used.
     *
     * @param array $stats leaseStats() of the scope
     *
     * @return string the sentence, '' when a lease exists
     */
    public static function leaseHint(array $stats): string
    {
        if ((int)($stats['count'] ?? 0) > 0) {
            return '';
        }
        return _(
            'No client has received an address from this scope yet. Check '
            . 'the helper address of the relay (see Router settings).'
        );
    }
}
