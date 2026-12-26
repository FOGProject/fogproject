<?php
/**
 * Per-network counts of hosts, leases, pool use and active tasks.
 *
 * PHP version 7.4+
 *
 * @category NetworkCounts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Per-network counts for the DHCP Scopes page (#2313).
 *
 * One pure function. The page loads the rows (the visible hosts, the active
 * leases and the active-task host IDs) with a fixed number of queries and
 * hands them here, so the counting needs no database and a test drives it
 * with plain arrays.
 *
 * Membership is the test the server uses at boot, NetworkScopes::
 * scopeForAddress(). An address counts once, in the first network that holds
 * it, so two overlapping networks never count the same host twice.
 *
 * @category NetworkCounts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NetworkCounts
{
    /**
     * The counts of each network.
     *
     * @param array $hosts       host ID => the text of hostIP; the caller has
     *                           already dropped the hosts the user may not see
     * @param array $taskHostIDs one host ID per active task
     * @param array $leases4     the addresses of the active IPv4 leases
     * @param array $leases6     the addresses of the active IPv6 leases
     * @param array $networks    each: key (unique), network, prefix, and
     *                           optionally rangeStart and rangeEnd. The order
     *                           is the order a tie is decided in.
     *
     * @param array $pins        host ID => the scope it is pinned to, only the
     *                           hosts the user may see
     *
     * @return array key => hosts, leases, tasks (ints), and pool, size and
     *               percent. pool is the number of distinct active leases in
     *               the range, null when the row has no valid range. size and
     *               percent are null for an IPv6 row, whose /64 range has no
     *               useful percent.
     */
    public static function count(
        array $hosts,
        array $taskHostIDs,
        array $leases4,
        array $leases6,
        array $networks,
        array $pins = []
    ): array {
        $out = [];
        $rows = [];
        foreach ($networks as $row) {
            $key = (string)$row['key'];
            $row['key'] = $key;
            $rows[] = $row;
            $out[$key] = [
                'hosts' => 0,
                'leases' => 0,
                'tasks' => 0,
                'pool' => null,
                'size' => null,
                'percent' => null,
            ];
        }
        $hostKey = [];
        foreach ($hosts as $id => $ip) {
            // hosts.hostIP holds a full IPv6 address since schema step 508
            // (#2359). A value cut short before that step is replaced at the
            // host's next check-in.
            $ip = trim((string)$ip);
            $row = NetworkScopes::scopeForAddress($ip, $rows);
            if (null === $row) {
                continue;
            }
            $out[$row['key']]['hosts']++;
            $hostKey[(int)$id] = $row['key'];
        }
        foreach ($taskHostIDs as $id) {
            if (isset($hostKey[(int)$id])) {
                $out[$hostKey[(int)$id]]['tasks']++;
            }
        }
        // A site with no network holds no address, so its hosts are the pinned
        // ones (#3688). Such a host also counts in the network it is on.
        $tasks = array_count_values(array_map('intval', $taskHostIDs));
        $siteOnly = [];
        foreach ($rows as $row) {
            if (!NetworkScopes::hasNetwork($row)) {
                $siteOnly[$row['key']] = true;
            }
        }
        foreach ($pins as $id => $scopeID) {
            $key = 'scope' . (int)$scopeID;
            if (isset($siteOnly[$key])) {
                $out[$key]['hosts']++;
                $out[$key]['tasks'] += $tasks[(int)$id] ?? 0;
            }
        }
        $seen = [];
        foreach (array_merge($leases4, $leases6) as $addr) {
            $addr = trim((string)$addr);
            $row = NetworkScopes::scopeForAddress($addr, $rows);
            if (null === $row) {
                continue;
            }
            $out[$row['key']]['leases']++;
            $bin = self::_bin($addr);
            $lo = self::_bin((string)($row['rangeStart'] ?? ''));
            $hi = self::_bin((string)($row['rangeEnd'] ?? ''));
            if (null !== $bin && null !== $lo && null !== $hi
                && strlen($lo) === strlen($bin) && strlen($hi) === strlen($bin)
                && strcmp($bin, $lo) >= 0 && strcmp($bin, $hi) <= 0
            ) {
                $seen[$row['key']][$bin] = true;
            }
        }
        foreach ($rows as $row) {
            $lo = self::_bin((string)($row['rangeStart'] ?? ''));
            $hi = self::_bin((string)($row['rangeEnd'] ?? ''));
            if (null === $lo || null === $hi || strlen($lo) !== strlen($hi)
                || strcmp($lo, $hi) > 0
            ) {
                continue;
            }
            $used = count($seen[$row['key']] ?? []);
            $out[$row['key']]['pool'] = $used;
            if (4 !== strlen($lo)) {
                continue;
            }
            $size = (int)unpack('N', $hi)[1] - (int)unpack('N', $lo)[1] + 1;
            $percent = (int)floor($used * 100 / $size);
            if ($used > 0 && $percent < 1) {
                $percent = 1;
            }
            $out[$row['key']]['size'] = $size;
            $out[$row['key']]['percent'] = $percent;
        }
        return $out;
    }
    /**
     * The network rows count() takes, in the order a tie is decided: the
     * Primary IPv4 network, the Primary IPv6 /64, then each scope.
     *
     * @param array $config  the installer's network settings
     * @param array $subnets NetworkSettings::subnets(): [network, mask] as
     *                       ints. The first is used as the Primary IPv4
     *                       network. With a valid server address and mask
     *                       there is exactly one. In the interface fallback
     *                       there may be several, and hosts in the others
     *                       count in no Primary row.
     * @param array $scopes  NetworkScopeManager::listing()
     *
     * @return array each: key (primary4, primary6 or scope<id>), network,
     *               prefix, and rangeStart and rangeEnd where a pool exists
     */
    public static function networks(array $config, array $subnets, array $scopes): array
    {
        $rows = [];
        $primary4 = self::primarySubnet4($subnets);
        if ('' !== $primary4) {
            list($net, $bits) = explode('/', $primary4, 2);
            $row = ['key' => 'primary4', 'network' => $net, 'prefix' => (int)$bits];
            // A proxy, or DHCP that FOG does not serve, hands out no address.
            if ('yes' === (string)($config['DHCP_enabled'] ?? '')
                && !('dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
                    && 'yes' === (string)($config['DHCP_proxy'] ?? ''))
            ) {
                $row['rangeStart'] = (string)($config['DHCP_range_start'] ?? '');
                $row['rangeEnd'] = (string)($config['DHCP_range_end'] ?? '');
            }
            $rows[] = $row;
        }
        $primary6 = self::primarySubnet6($config);
        if ('' !== $primary6) {
            list($net, $bits) = explode('/', $primary6, 2);
            $rows[] = [
                'key' => 'primary6',
                'network' => $net,
                'prefix' => (int)$bits,
                'rangeStart' => (string)($config['DHCP6_range_start'] ?? ''),
                'rangeEnd' => (string)($config['DHCP6_range_end'] ?? ''),
            ];
        }
        foreach ($scopes as $r) {
            $rows[] = [
                'key' => 'scope' . (int)$r['id'],
                'network' => $r['network'],
                'prefix' => (int)$r['prefix'],
                'rangeStart' => $r['rangeStart'],
                'rangeEnd' => $r['rangeEnd'],
            ];
        }
        return $rows;
    }
    /**
     * The Primary IPv4 network as text.
     *
     * @param array $subnets NetworkSettings::subnets()
     *
     * @return string network/prefix of the first subnet, '' when there is none
     */
    public static function primarySubnet4(array $subnets): string
    {
        if ([] === $subnets) {
            return '';
        }
        list($net, $mask) = array_values($subnets[0]);
        return long2ip((int)$net) . '/' . substr_count(decbin((int)$mask), '1');
    }
    /**
     * The /64 of the DHCPv6 range of the primary network.
     *
     * @param array $config the installer's network settings
     *
     * @return string network/64, '' when there is no valid DHCPv6 range start
     */
    public static function primarySubnet6(array $config): string
    {
        $start = NetworkSettings::ipv6((string)($config['DHCP6_range_start'] ?? ''));
        if (null === $start) {
            return '';
        }
        return (string)inet_ntop(
            NetworkSettings::head64((string)inet_pton($start)) . str_repeat("\0", 8)
        ) . '/64';
    }
    /**
     * An address as binary, or null when the text is no address.
     *
     * @param string $ip the text
     *
     * @return string|null
     */
    private static function _bin(string $ip): ?string
    {
        return NetworkScopes::addressBinary(trim($ip));
    }
}
