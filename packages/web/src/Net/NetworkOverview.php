<?php
/**
 * The cards of the Network Overview page: one per Network page, with its key
 * count and a flag when something needs attention.
 *
 * PHP version 7.4+
 *
 * @category NetworkOverview
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * The cards of the Network Overview page (#2267).
 *
 * One pure function. The page reads the rows with a fixed number of queries
 * and hands them here, so the rules run without a database and a test drives
 * them with plain arrays.
 *
 * This class returns codes and numbers, never sentences. The page turns a
 * code into a translated sentence.
 *
 * A key that is missing from the input means the page could not read that
 * source. Its card has the detail code 'none' and the level 'ok'.
 *
 * @category NetworkOverview
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class NetworkOverview
{
    /**
     * The IPv4 pool use, in percent, from which the Leases card warns.
     *
     * @var int
     */
    const POOL_WARN_PERCENT = 90;
    /**
     * The request states that mean the daemon has not finished.
     *
     * @var array
     */
    const OPEN = ['pending', 'applying'];
    /**
     * The cards, in the order of the Network menu.
     *
     * @param array $in interfaces and listening (ints);
     *                  dhcpProblem (the code of
     *                  NetworkServices::dhcpInterfaceProblem(), '' for none);
     *                  leases (int); pool (NetworkServices::poolUsage());
     *                  reservations (each state and enabled); scopes (each
     *                  state and kind); vlans (each state, action, id,
     *                  createdAt and updatedAt; null when the user may not
     *                  see VLANs); vlansUnreadable (true when the VLAN rows
     *                  could not be read: the card says "Not available");
     *                  names (int); pxe (PxeHealth::summary() of the local
     *                  checks);
     *                  dnsRecords (each type, state and enabled);
     *                  namesLatest and settingsLatest (the state of the newest
     *                  request, '' for none)
     *
     * @return array each: sub, count (int or null), detail (code and params),
     *               level (ok, info, warn or danger) and reason (code and
     *               count, null when the level is ok). The VLANs card is
     *               left out when vlans is null.
     */
    public static function cards(array $in): array
    {
        $cards = [
            self::_services($in),
            self::_leases($in),
            self::_reservations($in),
            self::_scopes($in),
            self::_relay($in),
            self::_pxe($in),
        ];
        if (!empty($in['vlansUnreadable'])) {
            $cards[] = self::_card('netvlans', null, 'none', [], self::_ok());
        } elseif (null !== ($in['vlans'] ?? null)) {
            $cards[] = self::_vlans($in);
        }
        $cards[] = self::_names($in);
        $cards[] = self::_dnsRecords($in);
        $cards[] = self::_settings($in);
        $cards[] = self::_profiles();
        return $cards;
    }
    /**
     * Builds one card.
     *
     * @param string   $sub    the page
     * @param int|null $count  the key count
     * @param string   $code   the detail code
     * @param array    $params the numbers of the detail
     * @param array    $flag   level and reason, from _flag() or _ok()
     *
     * @return array the card
     */
    private static function _card(
        string $sub,
        ?int $count,
        string $code,
        array $params,
        array $flag
    ): array {
        return [
            'sub' => $sub,
            'count' => $count,
            'detail' => ['code' => $code, 'params' => $params],
            'level' => $flag['level'],
            'reason' => $flag['reason'],
        ];
    }
    /**
     * The flag of a card with nothing to say.
     *
     * @return array level and reason
     */
    private static function _ok(): array
    {
        return ['level' => 'ok', 'reason' => null];
    }
    /**
     * The flag of a card that needs attention.
     *
     * @param string $level  info, warn or danger
     * @param string $code   the reason code
     * @param int    $count  how many rows, or the percent for a full pool
     *
     * @return array level and reason
     */
    private static function _flag(string $level, string $code, int $count): array
    {
        return [
            'level' => $level,
            'reason' => ['code' => $code, 'count' => $count],
        ];
    }
    /**
     * How many rows are in one of the states.
     *
     * @param array $rows   the rows
     * @param array $states the states to count
     *
     * @return int
     */
    private static function _inState(array $rows, array $states): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if (in_array((string)($row['state'] ?? ''), $states, true)) {
                $n++;
            }
        }
        return $n;
    }
    /**
     * The flag of a table of rows with a state: failed, else in progress.
     *
     * A row that is off does not flag. Turning it off makes it pending, and
     * the daemon reads only the rows that are on, so it would stay in progress.
     *
     * @param array $rows each with a state and enabled
     *
     * @return array level and reason
     */
    private static function _rowsFlag(array $rows): array
    {
        $rows = array_filter(
            $rows,
            function ($row) {
                return !empty($row['enabled'] ?? true);
            }
        );
        $failed = self::_inState($rows, ['failed']);
        if ($failed > 0) {
            return self::_flag('danger', 'failed', $failed);
        }
        $open = self::_inState($rows, self::OPEN);
        if ($open > 0) {
            return self::_flag('info', 'in_progress', $open);
        }
        return self::_ok();
    }
    /**
     * The flag of a request table, from the state of its newest row.
     *
     * @param string $state the state, '' for no request
     *
     * @return array level and reason
     */
    private static function _latestFlag(string $state): array
    {
        if ('failed' === $state) {
            return self::_flag('danger', 'failed', 1);
        }
        if (in_array($state, self::OPEN, true)) {
            return self::_flag('info', 'in_progress', 1);
        }
        return self::_ok();
    }
    /**
     * The Services card.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _services(array $in): array
    {
        if (!isset($in['interfaces'], $in['listening'])) {
            return self::_card('netservices', null, 'none', [], self::_ok());
        }
        $flag = self::_ok();
        if ('' !== (string)($in['dhcpProblem'] ?? '')) {
            $flag = self::_flag('warn', 'dhcp_interface', 1);
        }
        return self::_card(
            'netservices',
            (int)$in['listening'],
            'interfaces_listening',
            [(int)$in['interfaces'], (int)$in['listening']],
            $flag
        );
    }
    /**
     * The DHCP Leases card.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _leases(array $in): array
    {
        if (!isset($in['leases'])) {
            return self::_card('netleases', null, 'none', [], self::_ok());
        }
        $pool = (array)($in['pool'] ?? []);
        if ([] === $pool) {
            return self::_card(
                'netleases',
                (int)$in['leases'],
                'leases',
                [],
                self::_ok()
            );
        }
        $percent = (int)($pool['percent'] ?? 0);
        $flag = $percent >= self::POOL_WARN_PERCENT
            ? self::_flag('warn', 'pool_full', $percent)
            : self::_ok();
        return self::_card(
            'netleases',
            (int)$in['leases'],
            'pool',
            [$percent, (int)($pool['used'] ?? 0), (int)($pool['size'] ?? 0)],
            $flag
        );
    }
    /**
     * The Reservations card.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _reservations(array $in): array
    {
        if (!isset($in['reservations'])) {
            return self::_card('netreservations', null, 'none', [], self::_ok());
        }
        $rows = (array)$in['reservations'];
        $enabled = 0;
        foreach ($rows as $row) {
            if (!empty($row['enabled'])) {
                $enabled++;
            }
        }
        return self::_card(
            'netreservations',
            count($rows),
            'enabled',
            [$enabled],
            self::_rowsFlag($rows)
        );
    }
    /**
     * The DHCP Scopes card.
     *
     * A site-only scope is stored as a pending relay scope, but it has no
     * range and no DHCP service reads it. So it is counted on its own, and its
     * state never flags.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _scopes(array $in): array
    {
        if (!isset($in['scopes'])) {
            return self::_card('netscopes', null, 'none', [], self::_ok());
        }
        $rows = (array)$in['scopes'];
        $dhcp = self::_dhcpRows($rows);
        $relay = self::_relayCount($rows);
        return self::_card(
            'netscopes',
            count($rows),
            'kinds',
            [$relay, count($dhcp) - $relay, count($rows) - count($dhcp)],
            self::_rowsFlag($dhcp)
        );
    }
    /**
     * The scopes that have DHCP data: not the site-only ones.
     *
     * @param array $rows each with a rangeStart and a rangeEnd
     *
     * @return array
     */
    private static function _dhcpRows(array $rows): array
    {
        return array_values(
            array_filter(
                $rows,
                function ($row) {
                    return !NetworkScopes::isSiteOnly((array)$row);
                }
            )
        );
    }
    /**
     * How many scopes are relay scopes. A site-only scope is not one.
     *
     * @param array $rows each with a kind, a rangeStart and a rangeEnd
     *
     * @return int
     */
    private static function _relayCount(array $rows): int
    {
        $n = 0;
        foreach (self::_dhcpRows($rows) as $row) {
            if ('relay' === (string)($row['kind'] ?? '')) {
                $n++;
            }
        }
        return $n;
    }
    /**
     * The Routing and Relay card. It never flags.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _relay(array $in): array
    {
        if (!isset($in['scopes'])) {
            return self::_card('netrelay', null, 'none', [], self::_ok());
        }
        return self::_card(
            'netrelay',
            self::_relayCount((array)$in['scopes']),
            'relay',
            [],
            self::_ok()
        );
    }
    /**
     * The PXE Health card. It has no count. It flags a failed check as danger
     * and a warning as warn. Only the local checks reach it: the page does not
     * fetch the iPXE menu for the Overview.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _pxe(array $in): array
    {
        if (!isset($in['pxe'])) {
            return self::_card('netpxe', null, 'none', [], self::_ok());
        }
        $sum = (array)$in['pxe'];
        $pass = (int)($sum['pass'] ?? 0);
        $warn = (int)($sum['warn'] ?? 0);
        $fail = (int)($sum['fail'] ?? 0);
        if ($fail > 0) {
            $flag = self::_flag('danger', 'failed', $fail);
        } elseif ($warn > 0) {
            $flag = self::_flag('warn', 'warnings', $warn);
        } else {
            $flag = self::_ok();
        }
        return self::_card('netpxe', null, 'pxe', [$pass, $warn, $fail], $flag);
    }
    /**
     * The VLANs card: the newest row failed, else a row that waits for
     * confirmation, else one that is under way. Only the newest row flags a
     * failure, as the newest request does on the DNS Names and Settings
     * cards, so a later change clears it. A rolled back row does not flag.
     *
     * @param array $in the input of cards(); vlans is not null
     *
     * @return array the card
     */
    private static function _vlans(array $in): array
    {
        $rows = (array)$in['vlans'];
        $live = 0;
        $open = 0;
        foreach ($rows as $row) {
            if (!in_array((string)($row['state'] ?? ''), NetworkVlans::FINISHED, true)) {
                $live++;
            }
            if (NetworkVlans::inFlight($row)) {
                $open++;
            }
        }
        $awaiting = self::_inState($rows, ['awaiting']);
        if ('failed' === self::_newestState($rows)) {
            $flag = self::_flag('danger', 'failed', 1);
        } elseif ($awaiting > 0) {
            $flag = self::_flag('warn', 'awaiting', $awaiting);
        } elseif ($open > 0) {
            $flag = self::_flag('info', 'in_progress', $open);
        } else {
            $flag = self::_ok();
        }
        return self::_card('netvlans', $live, 'vlans', [], $flag);
    }
    /**
     * The state of the newest VLAN row: the latest updatedAt, else createdAt,
     * and the higher id on a tie.
     *
     * @param array $rows each with a state, id, createdAt and updatedAt
     *
     * @return string the state, '' for no rows
     */
    private static function _newestState(array $rows): string
    {
        $best = null;
        $bestKey = null;
        foreach ($rows as $row) {
            $key = [
                (string)($row['updatedAt'] ?? $row['createdAt'] ?? ''),
                (int)($row['id'] ?? 0),
            ];
            if (null === $bestKey || $key > $bestKey) {
                $best = $row;
                $bestKey = $key;
            }
        }
        return null === $best ? '' : (string)($best['state'] ?? '');
    }
    /**
     * The DNS Names card.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _names(array $in): array
    {
        if (!isset($in['names'])) {
            return self::_card('netdns', null, 'none', [], self::_ok());
        }
        return self::_card(
            'netdns',
            (int)$in['names'],
            'names',
            [],
            self::_latestFlag((string)($in['namesLatest'] ?? ''))
        );
    }
    /**
     * The DNS Records card: the enabled records, by type. A disabled row is
     * not written, so its state says nothing and does not flag.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _dnsRecords(array $in): array
    {
        if (!isset($in['dnsRecords'])) {
            return self::_card('netdnsrecords', null, 'none', [], self::_ok());
        }
        $on = [];
        $by = ['host' => 0, 'cname' => 0, 'forward' => 0];
        foreach ((array)$in['dnsRecords'] as $row) {
            if (empty($row['enabled'])) {
                continue;
            }
            $on[] = $row;
            $type = (string)($row['type'] ?? '');
            if (isset($by[$type])) {
                $by[$type]++;
            }
        }
        return self::_card(
            'netdnsrecords',
            count($on),
            'dnsrecords',
            array_values($by),
            self::_rowsFlag($on)
        );
    }
    /**
     * The Settings card.
     *
     * @param array $in the input of cards()
     *
     * @return array the card
     */
    private static function _settings(array $in): array
    {
        if (!isset($in['settingsLatest'])) {
            return self::_card('netsettings', null, 'none', [], self::_ok());
        }
        return self::_card(
            'netsettings',
            null,
            'settings',
            [],
            self::_latestFlag((string)$in['settingsLatest'])
        );
    }
    /**
     * The Profiles card. It has no count and never flags.
     *
     * @return array the card
     */
    private static function _profiles(): array
    {
        return self::_card('netprofiles', null, 'profiles', [], self::_ok());
    }
}
