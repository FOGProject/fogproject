<?php
/**
 * Validates a DHCP reservation, and writes the text of /opt/fog/.fogreservations.
 *
 * PHP version 7.4+
 *
 * @category NetworkReservations
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates a DHCP reservation, and writes the text of /opt/fog/.fogreservations.
 *
 * A reservation keeps one address for one client: a MAC address (IPv4) or a
 * DHCP unique identifier, a DUID (IPv6). The page stores a validated row.
 * FOGNetworkServices, a root daemon, validates the row again with this same
 * function and writes the file, which the installer's generators read as DATA
 * (#2267 phase 4b). So the threat is the one NetworkSettings names: a value
 * becomes a line of a root-owned file that a root shell function turns into a
 * DHCP daemon configuration. Nothing here sanitizes. A value is accepted whole,
 * in one canonical form, or refused, and render() writes a line only when every
 * field passes the contract pattern.
 *
 * validate() is pure: no database, no file, no clock. The caller passes the
 * other rows, so the duplicate rules need no query.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * @category NetworkReservations
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkReservations
{
    /**
     * The first line of the file.
     *
     * @var string
     */
    const HEADER = '# FOG DHCP reservations. Written by FOGNetworkServices. Do not edit.';
    /**
     * The contract patterns of the file's fields.
     *
     * @var string
     */
    const MAC = '/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/D';
    const DUID = '/^([0-9a-f]{2}:){2,129}[0-9a-f]{2}$/D';
    // A hostname starts with a letter: dnsmasq reads a bare dhcp-host field
    // such as 600 or 10m as a lease time. ignore and infinite are its keywords.
    const HOSTNAME = '/^[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/D';
    const RESERVED_NAMES = ['ignore', 'infinite'];
    /**
     * The longest text any field is read from, in bytes. A DUID of 130 bytes
     * is 389 characters.
     *
     * @var int
     */
    const MAX_LENGTH = 400;
    /**
     * The editable fields of a row.
     *
     * @var array
     */
    const FIELDS = ['family', 'client', 'address', 'hostname'];
    /**
     * Why no reservation can be made on this server.
     *
     * @param array $config the installer's network settings (config())
     *
     * @return array field => code; [] when reservations can be made. The codes
     *               are dhcp_not_managed, engine_unknown and proxy_mode.
     */
    public static function unavailable(array $config): array
    {
        $why = NetworkSettings::unavailable($config);
        if ('dhcp_not_managed' === $why) {
            return ['DHCP_enabled' => $why];
        }
        if ('' !== $why) {
            return ['DHCP_engine' => $why];
        }
        // proxyDHCP hands out no address, so there is nothing to reserve.
        if ('dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
            && 'yes' === (string)($config['DHCP_proxy'] ?? '')
        ) {
            return ['DHCP_proxy' => 'proxy_mode'];
        }
        return [];
    }
    /**
     * Validates one row against this server and the other rows.
     *
     * @param array $row        family, client, address, hostname (optional)
     * @param array $config     the installer's network settings
     * @param array $others     the other rows, each with family, client and
     *                          address; the row being edited is not one of them
     * @param array $interfaces NetworkServices::interfaces(), for the subnet
     *                          when .fognetwork has no usable server address
     * @param array $scopes     the ENABLED DHCP scopes (network, prefix,
     *                          rangeStart, rangeEnd, router): a v4 address
     *                          in one of their subnets is allowed (#2313)
     *
     * @return array 'values' => the canonical row (family, client, address,
     *               hostname), [] when there is an error; 'errors' => field =>
     *               code. A field is one of family, client, address, hostname,
     *               DHCP_enabled, DHCP_engine, DHCP_proxy. A code is one of:
     *               dhcp_not_managed, engine_unknown, proxy_mode, missing,
     *               invalid, too_long, v6_engine, v6_no_pool, subnet_unknown,
     *               outside_subnet, network_address, broadcast_address,
     *               server_address, router_address, in_pool_isc,
     *               in_pool_isc_scope, dup_client, dup_address.
     *               'detail' => what the message of the address error
     *               names: subnet for outside_subnet; scope, start and end
     *               for in_pool_isc_scope; [] otherwise.
     */
    public static function validate(
        array $row,
        array $config,
        array $others,
        array $interfaces = [],
        array $scopes = []
    ): array {
        $why = self::unavailable($config);
        if ([] !== $why) {
            return ['values' => [], 'errors' => $why];
        }
        $errors = [];
        $in = [];
        foreach (['family', 'client', 'address'] as $key) {
            if (!array_key_exists($key, $row)) {
                $errors[$key] = 'missing';
            } elseif (!is_string($row[$key])) {
                $errors[$key] = 'invalid';
            } elseif (strlen($row[$key]) > self::MAX_LENGTH) {
                $errors[$key] = 'too_long';
            } else {
                $in[$key] = $row[$key];
            }
        }
        $host = $row['hostname'] ?? '';
        if (!is_string($host)) {
            $errors['hostname'] = 'invalid';
        } elseif (strlen($host) > self::MAX_LENGTH) {
            $errors['hostname'] = 'too_long';
        }
        if (isset($in['family']) && !in_array($in['family'], ['v4', 'v6'], true)) {
            $errors['family'] = 'invalid';
        }
        if (isset($errors['family'])) {
            // Nothing else can be checked without the family.
            return ['values' => [], 'errors' => $errors];
        }
        $family = $in['family'];

        $client = null;
        if (isset($in['client'])) {
            $client = 'v4' === $family
                ? self::_mac($in['client'])
                : self::_duid($in['client']);
            if (null === $client) {
                $errors['client'] = 'invalid';
            }
        }
        $address = null;
        if (isset($in['address'])) {
            $address = 'v4' === $family
                ? NetworkSettings::ipv4($in['address'])
                : NetworkSettings::ipv6($in['address']);
            if (null === $address) {
                $errors['address'] = 'invalid';
            }
        }
        $hostname = '';
        if (is_string($host) && !isset($errors['hostname'])) {
            $hostname = strtolower($host);
            if ('' !== $hostname && !self::_hostnameOk($hostname)) {
                $errors['hostname'] = 'invalid';
            }
        }

        $detail = [];
        if (null !== $address && !isset($errors['address'])) {
            $code = 'v4' === $family
                ? self::_v4Rules($address, $config, $interfaces, $scopes, $detail)
                : self::_v6Rules($address, $config, $scopes, $interfaces, $detail);
            if (null !== $code) {
                // A v6 engine or pool problem is about the family choice.
                $errors['v6_engine' === $code || 'v6_no_pool' === $code
                    ? 'family'
                    : 'address'] = $code;
            }
        }

        // Another row with the same client, or the same address. The
        // database refuses it too (a unique key on each); this says which.
        foreach ($others as $other) {
            if ((string)($other['family'] ?? '') !== $family) {
                continue;
            }
            if (null !== $client && !isset($errors['client'])
                && strtolower((string)($other['client'] ?? '')) === $client
            ) {
                $errors['client'] = 'dup_client';
            }
            if (null !== $address && !isset($errors['address'])
                && strtolower((string)($other['address'] ?? '')) === $address
            ) {
                $errors['address'] = 'dup_address';
            }
        }
        if ([] !== $errors) {
            // 'detail' is only about the address, and only for the codes
            // that name something (see _v4Rules()).
            return [
                'values' => [],
                'errors' => $errors,
                'detail' => isset($errors['address']) ? $detail : [],
            ];
        }
        return [
            'values' => [
                'family' => $family,
                'client' => (string)$client,
                'address' => (string)$address,
                'hostname' => $hostname,
            ],
            'errors' => [],
            'detail' => [],
        ];
    }
    /**
     * A MAC in the contract form: lowercase, colons.
     *
     * The one MAC normalizer the page reads, so a caller that needs the key
     * groupPlan() uses (a lease lookup) gets the same text.
     *
     * @param string $text the MAC; upper or lower case, ":" or "-"
     *
     * @return string|null null when the text is not a MAC
     */
    public static function canonicalMac(string $text): ?string
    {
        return self::_mac($text);
    }
    /**
     * The rows of "Reserve a group": one for each MAC of each host, with what
     * would be reserved and why a row cannot be (#2267 slice 4).
     *
     * Pure: no database, no file, no clock. The page's preview and the commit
     * both call it, so the preview cannot promise what the commit refuses.
     * IPv4 only: a DHCPv6 lease has a DUID, not a MAC, so a v6 lease is never
     * used. The rows are in a fixed order (host name, host id, MAC), and each
     * row is validated against the stored rows and the rows marked "add"
     * above it, so a MAC that two hosts share is added once.
     *
     * The address a row proposes is always its current lease address: the
     * point is to pin each host where it is, so no host is moved. On ISC
     * DHCP a lease address inside the pool is refused by validate()
     * (in_pool_isc), so that row is a "conflict" with the reason, and the
     * single Reserve button stays the way to choose another address. A
     * client that has a stored IPv4 reservation, at any address, is
     * "reserved" and shows the stored address and hostname.
     *
     * @param array $hosts      each: id, name, macs (a list of MAC texts)
     * @param array $leases     each: family, mac, address. The first v4 lease
     *                          of a MAC is its current one, so the caller
     *                          lists the preferred lease first.
     * @param array $stored     the stored reservations, each: family, client,
     *                          address, hostname
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $scopes     the ENABLED DHCP scopes
     *
     * @return array each: hostID, hostName, mac, lease (the current lease
     *               address, '' for none; shown only), address (the address
     *               the row would reserve, '' for none), hostname (what the
     *               row would reserve), verdict (add, reserved, conflict or
     *               nolease), errors (field => code, the validate() errors,
     *               for a conflict), detail (validate()'s detail, for a
     *               conflict)
     */
    public static function groupPlan(
        array $hosts,
        array $leases,
        array $stored,
        array $config,
        array $interfaces = [],
        array $scopes = []
    ): array {
        // The first v4 lease of each MAC.
        $leaseOf = [];
        foreach ($leases as $lease) {
            if ('v4' !== (string)($lease['family'] ?? '')) {
                continue;
            }
            $mac = self::_mac((string)($lease['mac'] ?? ''));
            if (null !== $mac && !isset($leaseOf[$mac])) {
                $leaseOf[$mac] = (string)($lease['address'] ?? '');
            }
        }
        usort(
            $hosts,
            function ($a, $b) {
                return strcasecmp((string)$a['name'], (string)$b['name'])
                    ?: ((int)$a['id'] <=> (int)$b['id']);
            }
        );
        // The stored IPv4 reservation of each client.
        $heldBy = [];
        foreach ($stored as $r) {
            if ('v4' === (string)($r['family'] ?? '')) {
                $heldBy[strtolower((string)($r['client'] ?? ''))] = [
                    'address' => (string)($r['address'] ?? ''),
                    'hostname' => (string)($r['hostname'] ?? ''),
                ];
            }
        }
        $others = $stored;
        $rows = [];
        foreach ($hosts as $host) {
            $macs = array_values(array_map('strval', (array)$host['macs']));
            sort($macs, SORT_STRING);
            foreach ($macs as $text) {
                $client = self::_mac($text);
                $row = [
                    'hostID' => (int)$host['id'],
                    'hostName' => (string)$host['name'],
                    'mac' => null === $client ? strtolower($text) : $client,
                    'lease' => '',
                    'address' => '',
                    'hostname' => '',
                    'verdict' => 'nolease',
                    'errors' => [],
                    'detail' => [],
                ];
                if (null === $client) {
                    $row['verdict'] = 'conflict';
                    $row['errors'] = ['client' => 'invalid'];
                    $rows[] = $row;
                    continue;
                }
                $row['lease'] = $leaseOf[$client] ?? '';
                if (isset($heldBy[$client])) {
                    // Never edited here: the row shows what is stored.
                    $row['verdict'] = 'reserved';
                    $row['address'] = $heldBy[$client]['address'];
                    $row['hostname'] = $heldBy[$client]['hostname'];
                    $rows[] = $row;
                    continue;
                }
                if (!isset($leaseOf[$client])) {
                    $rows[] = $row;
                    continue;
                }
                // The host stays where it is: the proposal is its lease.
                $address = $leaseOf[$client];
                $row['address'] = $address;
                $row['hostname'] = (string)$host['name'];
                $result = self::validate(
                    [
                        'family' => 'v4',
                        'client' => $client,
                        'address' => $address,
                        'hostname' => (string)$host['name'],
                    ],
                    $config,
                    $others,
                    $interfaces,
                    $scopes
                );
                if ([] !== $result['errors']) {
                    $row['verdict'] = 'conflict';
                    $row['errors'] = $result['errors'];
                    $row['detail'] = $result['detail'] ?? [];
                    $rows[] = $row;
                    continue;
                }
                // The canonical values, so the commit stores what was shown.
                $row['verdict'] = 'add';
                $row['address'] = $result['values']['address'];
                $row['hostname'] = $result['values']['hostname'];
                $others[] = $result['values'];
                $rows[] = $row;
            }
        }
        return $rows;
    }
    /**
     * The IPv4 address the Reserve button on a lease prefills.
     *
     * The lease's own address, unless ISC DHCP refuses it for being inside
     * the pool. Every lease address comes from the pool, so on ISC the
     * button would always fail. Then it is the free address of the same
     * subnet nearest the pool (_freeV4()) that passes every rule and that no
     * reservation or lease holds.
     * The client moves to that address when it renews its lease.
     *
     * @param string $address    the lease address
     * @param array  $config     the installer's network settings
     * @param array  $interfaces NetworkServices::interfaces()
     * @param array  $taken      the addresses held by a reservation or a lease
     * @param array  $memo       the pick per subnet, kept by the caller across
     *                           the leases of one listing: every pool lease of
     *                           a subnet gets the same pick, so the subnet is
     *                           scanned once, not once per lease
     *
     * @return string the address to prefill; the lease address when no free
     *                one exists, so the save names the rule it breaks
     */
    public static function suggestV4(
        string $address,
        array $config,
        array $interfaces,
        array $taken,
        array &$memo = []
    ): string {
        $canon = NetworkSettings::ipv4($address);
        // Primary subnet only, on purpose: the button is a convenience, and
        // a lease of a scope keeps its own address (#2313). No scopes are
        // passed, so a scope address is not in_pool_isc here.
        if (null === $canon
            || 'in_pool_isc' !== self::_v4Rules($canon, $config, $interfaces)
        ) {
            return $address;
        }
        $long = ip2long($canon);
        foreach (NetworkSettings::subnets($config, $interfaces) as $net) {
            if (($long & $net[1]) !== $net[0]) {
                continue;
            }
            $key = $net[0] . '/' . $net[1];
            if (!array_key_exists($key, $memo)) {
                $memo[$key] = self::_freeV4($net, $config, $interfaces, $taken);
            }
            return $memo[$key] ?? $address;
        }
        return $address;
    }
    /**
     * The free address nearest the pool: up from just after its end, then
     * down from just before its start. Not the lowest of the subnet, which
     * is where a router or a static machine usually sits, and FOG cannot
     * see those.
     *
     * @param array $net        a subnets() entry: network, mask
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $taken      the addresses held by a reservation or a lease
     *
     * @return string|null null when every address is taken or refused
     */
    private static function _freeV4(
        array $net,
        array $config,
        array $interfaces,
        array $taken
    ): ?string {
        $held = array_flip(array_map('strtolower', $taken));
        $last = $net[0] | (~$net[1] & 0xFFFFFFFF);
        // suggestV4() calls this only for in_pool_isc, so both are valid.
        $start = ip2long((string)NetworkSettings::ipv4(trim((string)$config['DHCP_range_start'])));
        $end = ip2long((string)NetworkSettings::ipv4(trim((string)$config['DHCP_range_end'])));
        $free = function ($ip) use ($held, $config, $interfaces) {
            $text = long2ip($ip);
            return !isset($held[$text])
                && null === self::_v4Rules($text, $config, $interfaces);
        };
        for ($ip = max($end + 1, $net[0]); $ip <= $last; $ip++) {
            if ($free($ip)) {
                return long2ip($ip);
            }
        }
        for ($ip = min($start - 1, $last); $ip >= $net[0]; $ip--) {
            if ($free($ip)) {
                return long2ip($ip);
            }
        }
        return null;
    }
    /**
     * The text of /opt/fog/.fogreservations for these rows.
     *
     * Pure. v4 lines first, then v6, each by address, so the same set of rows
     * always gives the same bytes: the daemon compares the text with the file
     * to decide whether anything changed. A row with a field that fails the
     * contract pattern is left out, which is the second wall behind validate().
     *
     * @param array $rows each: family, client, address, hostname
     *
     * @return string the file text, one line each, ending in a line break
     */
    public static function render(array $rows): string
    {
        $lines = ['v4' => [], 'v6' => []];
        foreach ($rows as $row) {
            $family = (string)($row['family'] ?? '');
            $client = (string)($row['client'] ?? '');
            $address = (string)($row['address'] ?? '');
            $name = (string)($row['hostname'] ?? '');
            if ('' === $name) {
                $name = '-';
            }
            $ip = 'v4' === $family
                ? NetworkSettings::ipv4($address)
                : ('v6' === $family ? NetworkSettings::ipv6($address) : null);
            if (null === $ip || $ip !== $address
                || 1 !== preg_match('v4' === $family ? self::MAC : self::DUID, $client)
                || ('-' !== $name && !self::_hostnameOk($name))
            ) {
                continue;
            }
            // The sort key is the address in network byte order. It is a
            // value and not an array key: a key of digits becomes an int.
            $lines[$family][] = [
                (string)inet_pton($address),
                $family . ' ' . $client . ' ' . $address . ' ' . $name . "\n",
            ];
        }
        $text = self::HEADER . "\n";
        foreach ($lines as $set) {
            usort(
                $set,
                function ($a, $b) {
                    return strcmp($a[0], $b[0]);
                }
            );
            foreach ($set as $line) {
                $text .= $line[1];
            }
        }
        return $text;
    }
    /**
     * The rules of a v4 address that name the server's own addresses.
     *
     * @param string $address   the canonical address
     * @param array  $config    the installer's network settings
     * @param array  $interfaces NetworkServices::interfaces()
     * @param array  $scopes    the ENABLED scopes: network, prefix, rangeStart,
     *                          rangeEnd, router, name
     * @param array  $detail    set to what the message of outside_subnet
     *                          (subnet) or in_pool_isc_scope (scope, start,
     *                          end) names; [] for any other code
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _v4Rules(
        string $address,
        array $config,
        array $interfaces,
        array $scopes = [],
        array &$detail = []
    ): ?string {
        $detail = [];
        $subnets = NetworkSettings::subnets($config, $interfaces);
        if ([] === $subnets) {
            return 'subnet_unknown';
        }
        $long = ip2long($address);
        if (!NetworkSettings::inAny($address, $subnets)) {
            // The scope that holds the address decides which subnet serves
            // the client in every engine, so it is the reservation's scope
            // (#2313). A disabled scope is not in $scopes.
            $scope = [] === $scopes
                ? null
                : NetworkScopes::scopeForAddress($address, $scopes);
            if (null === $scope) {
                // The message names the primary subnet (the first one).
                $detail = ['subnet' => long2ip($subnets[0][0]) . '/'
                    . substr_count(decbin($subnets[0][1]), '1')];
                return 'outside_subnet';
            }
            $net = ip2long((string)NetworkSettings::ipv4((string)$scope['network']));
            $mask = NetworkScopes::maskOf((int)$scope['prefix']);
            $code = self::_addressRules(
                $long,
                $address,
                $net & $mask,
                $mask,
                (string)($scope['router'] ?? ''),
                (string)($scope['rangeStart'] ?? ''),
                (string)($scope['rangeEnd'] ?? ''),
                $config,
                'in_pool_isc_scope'
            );
            if ('in_pool_isc_scope' === $code) {
                $detail = [
                    'scope' => (string)($scope['name'] ?? ''),
                    'start' => (string)$scope['rangeStart'],
                    'end' => (string)$scope['rangeEnd'],
                ];
            }
            return $code;
        }
        // A server with several addresses can hold the address in more than
        // one subnet. It must not be the network or broadcast address of any
        // of them, so check each before the shared rules.
        $held = [];
        foreach ($subnets as $one) {
            if (($long & $one[1]) !== $one[0]) {
                continue;
            }
            $edge = self::_edgeAddress($long, $one[0], $one[1]);
            if (null !== $edge) {
                return $edge;
            }
            $held[] = $one;
        }
        // The router may be the installer's "#   No router" comment.
        return self::_addressRules(
            $long,
            $address,
            $held[0][0],
            $held[0][1],
            (string)($config['DHCP_router'] ?? ''),
            (string)($config['DHCP_range_start'] ?? ''),
            (string)($config['DHCP_range_end'] ?? ''),
            $config,
            'in_pool_isc'
        );
    }
    /**
     * Which network a stored reservation is in, for the Network column.
     *
     * The address decides, as it does in every DHCP engine (#2313).
     *
     * @param string $family  v4 or v6
     * @param string $address the stored address
     * @param array  $scopes  the scopes, enabled or not: network, prefix, name
     * @param array  $subnets NetworkSettings::subnets()
     *
     * @return array 'kind' => v6 (no network), scope (a scope holds it, a
     *               disabled one too), primary, or none (no subnet holds it,
     *               as after a scope was deleted); 'name' => the scope's name
     */
    public static function networkOf(
        string $family,
        string $address,
        array $scopes,
        array $subnets
    ): array {
        if ('v4' !== $family) {
            // An IPv6 address in the /64 of an IPv6 scope is in that scope
            // (a disabled one too). Any other is in no network of the list.
            $scope = NetworkScopes::scopeForAddress($address, $scopes);
            return null === $scope
                ? ['kind' => 'v6', 'name' => '']
                : ['kind' => 'scope', 'name' => (string)($scope['name'] ?? '')];
        }
        $scope = NetworkScopes::scopeForAddress($address, $scopes);
        if (null !== $scope) {
            return ['kind' => 'scope', 'name' => (string)($scope['name'] ?? '')];
        }
        return [
            'kind' => NetworkSettings::inAny($address, $subnets) ? 'primary' : 'none',
            'name' => '',
        ];
    }
    /**
     * Refuse a subnet's network and broadcast address.
     *
     * @param int $long the address as an integer
     * @param int $net  the subnet's network as an integer
     * @param int $mask the subnet's mask as an integer
     *
     * @return string|null network_address, broadcast_address, or null
     */
    private static function _edgeAddress(int $long, int $net, int $mask): ?string
    {
        // A /31 and a /32 have no network and no broadcast address.
        if ((~$mask & 0xFFFFFFFF) > 1) {
            if ($long === $net) {
                return 'network_address';
            }
            if ($long === ($net | (~$mask & 0xFFFFFFFF))) {
                return 'broadcast_address';
            }
        }
        return null;
    }
    /**
     * The rules that one subnet's addresses share, for the primary subnet
     * and for a scope's: the network and broadcast address, the server, the
     * router, and with ISC the dynamic range.
     *
     * @param int    $long     the address
     * @param string $address  the canonical address
     * @param int    $net      the subnet's network
     * @param int    $mask     the subnet's mask
     * @param string $router   the subnet's router; may be no address
     * @param string $start    the start of the dynamic range
     * @param string $end      the end of the dynamic range
     * @param array  $config   the installer's network settings
     * @param string $poolCode the code for an address in the range
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _addressRules(
        int $long,
        string $address,
        int $net,
        int $mask,
        string $router,
        string $start,
        string $end,
        array $config,
        string $poolCode
    ): ?string {
        $edge = self::_edgeAddress($long, $net, $mask);
        if (null !== $edge) {
            return $edge;
        }
        $server = NetworkSettings::ipv4(trim((string)($config['NET_fog_server_ip'] ?? '')));
        if (null !== $server && $server === $address) {
            return 'server_address';
        }
        $routerIp = NetworkSettings::ipv4(trim($router));
        if (null !== $routerIp && $routerIp === $address) {
            return 'router_address';
        }
        // ISC dhcpd refuses a fixed address that is inside its dynamic pool.
        if ('isc' === strtolower((string)($config['DHCP_engine'] ?? ''))) {
            $first = NetworkSettings::ipv4(trim($start));
            $last = NetworkSettings::ipv4(trim($end));
            if (null !== $first && null !== $last
                && $long >= ip2long($first) && $long <= ip2long($last)
            ) {
                return $poolCode;
            }
        }
        return null;
    }
    /**
     * The rules of a v6 address.
     *
     * The /64 is the one of the saved DHCPv6 range, not of an interface, or
     * the /64 of an enabled IPv6 scope (#2313). In a scope the network
     * address and an address that this server holds are refused, as in an
     * IPv4 scope.
     *
     * @param string $address    the canonical address
     * @param array  $config     the installer's network settings
     * @param array  $scopes     the ENABLED scopes: family, network, prefix
     * @param array  $interfaces NetworkServices::interfaces(): the addresses
     *                           this server holds
     * @param array  $detail     set to the primary /64 for outside_subnet
     *                           (subnet); [] for any other code
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _v6Rules(
        string $address,
        array $config,
        array $scopes,
        array $interfaces,
        array &$detail
    ): ?string {
        $detail = [];
        // The engine and the primary range: the same rule as an IPv6 scope.
        $code = NetworkScopes::v6Available($config);
        if (null !== $code) {
            return $code;
        }
        $start = (string)inet_pton((string)NetworkSettings::ipv6(trim((string)$config['DHCP6_range_start'])));
        $bin = (string)inet_pton($address);
        if (NetworkSettings::head64($bin) === NetworkSettings::head64($start)) {
            return null;
        }
        $scope = [] === $scopes
            ? null
            : NetworkScopes::scopeForAddress($address, $scopes);
        if (null === $scope) {
            // The message names the primary /64.
            $detail = ['subnet' => (string)inet_ntop(
                NetworkSettings::head64($start) . "\0\0\0\0\0\0\0\0"
            ) . '/64'];
            return 'outside_subnet';
        }
        if (NetworkSettings::isNetwork64($bin)) {
            // The subnet-router anycast address of the /64.
            return 'network_address';
        }
        foreach ($interfaces as $if) {
            if (in_array($bin, NetworkSettings::addressesIn64((array)$if, $bin), true)) {
                return 'server_address';
            }
        }
        return null;
    }
    /**
     * Whether a hostname passes the contract rule.
     *
     * @param string $name the name, lowercase
     *
     * @return bool
     */
    private static function _hostnameOk(string $name): bool
    {
        return 1 === preg_match(self::HOSTNAME, $name)
            && !in_array($name, self::RESERVED_NAMES, true);
    }
    /**
     * A MAC address in the contract form: lowercase, colons.
     *
     * @param string $text the text; upper or lower case, with ":" or "-"
     *
     * @return string|null the MAC, null when it is not one
     */
    private static function _mac(string $text): ?string
    {
        $mac = self::_hexBytes($text);
        return null !== $mac && 1 === preg_match(self::MAC, $mac) ? $mac : null;
    }
    /**
     * A DUID in the contract form: lowercase, colons, 3 to 130 bytes.
     *
     * @param string $text the text; upper or lower case, with ":" or "-"
     *
     * @return string|null the DUID, null when it is not one
     */
    private static function _duid(string $text): ?string
    {
        $duid = self::_hexBytes($text);
        return null !== $duid && 1 === preg_match(self::DUID, $duid)
            ? $duid
            : null;
    }
    /**
     * Hex bytes joined by one kind of separator, as lowercase with colons.
     *
     * @param string $text the text
     *
     * @return string|null null when the text mixes separators or has a
     *                     character that is not a hex digit or a separator
     */
    private static function _hexBytes(string $text): ?string
    {
        foreach ([':', '-'] as $sep) {
            if (1 === preg_match(
                '/^[0-9A-Fa-f]{2}(' . $sep . '[0-9A-Fa-f]{2})+$/D',
                $text
            )) {
                return strtolower(str_replace('-', ':', $text));
            }
        }
        return null;
    }
}
