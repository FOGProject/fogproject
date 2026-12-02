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
        array $networks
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
            $row = NetworkScopes::scopeForAddress(trim((string)$ip), $rows);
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
     * An address as binary, 4 bytes for IPv4 and 16 for IPv6. An IPv4-mapped
     * IPv6 address is the IPv4 address it wraps, as scopeForAddress() reads it.
     *
     * @param string $ip the text
     *
     * @return string|null null when the text is no address
     */
    private static function _bin(string $ip): ?string
    {
        $bin = @inet_pton(trim($ip));
        if (false === $bin) {
            return null;
        }
        if (16 === strlen($bin) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr($bin, 0, 12)) {
            $bin = substr($bin, 12);
        }
        return $bin;
    }
}
