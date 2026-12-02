<?php
/**
 * Validates a DHCP scope, and writes the text of /opt/fog/.fogscopes.
 *
 * PHP version 7.4+
 *
 * @category NetworkScopes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates a DHCP scope, and writes the text of /opt/fog/.fogscopes.
 *
 * A scope is an extra IPv4 subnet that FOG-managed DHCP serves beside the
 * primary network. It is "relay" (a routed network that a DHCP relay forwards)
 * or "direct" (a network on a local interface that already exists). The page
 * stores a validated row. FOGNetworkServices, a root daemon, validates the row
 * again with this same function and writes the file, which the installer's
 * generators read as DATA (#2313). So the threat is the one NetworkSettings
 * names: a value becomes a line of a root-owned file that a root shell function
 * turns into a DHCP daemon configuration. Nothing here sanitizes. A value is
 * accepted whole, in one canonical form, or refused, and render() writes a line
 * only when every field passes the contract pattern.
 *
 * validate() is pure: no database, no file, no clock. The caller passes the
 * other scopes and the interfaces, so the overlap and duplicate rules need no
 * query.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * @category NetworkScopes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkScopes
{
    /**
     * The first line of the file.
     *
     * @var string
     */
    const HEADER = '# FOG DHCP scopes. Written by FOGNetworkServices. Do not edit.';
    /**
     * The most scopes. The installer reads 256.
     *
     * @var int
     */
    const MAX_SCOPES = 256;
    /**
     * The contract patterns of the file's fields.
     *
     * @var string
     */
    const OCTET = '(25[0-5]|2[0-4][0-9]|1[0-9]{2}|[1-9]?[0-9])';
    const IPV4 = '/^' . self::OCTET . '(\.' . self::OCTET . '){3}$/D';
    const DNS = '/^' . self::OCTET . '(\.' . self::OCTET . '){3}'
        . '(,' . self::OCTET . '(\.' . self::OCTET . '){3}){0,3}$/D';
    // At most 9 digits: the Kea subnet id is id + 1 and must fit 32 bits, and
    // the shell reader (_scopeRowOk in lib/common/functions.sh) refuses more.
    const ID = '/^[1-9][0-9]{0,8}$/D';
    const PREFIX = '/^([89]|[12][0-9]|30)$/D';
    const LEASE = '/^[1-9][0-9]{2,6}$/D';
    const INTERFACE = '/^[A-Za-z0-9_.-]{1,15}$/D';
    /**
     * The text of a name or a description: no control, format or unassigned
     * character, and none above U+FFFF (the columns are utf8mb3).
     *
     * @var string
     */
    const TEXT = '/^[^\p{C}\x{10000}-\x{10FFFF}]*$/u';
    /**
     * The longest text any field is read from, in bytes. A description of 255
     * characters is at most 765 bytes.
     *
     * @var int
     */
    const MAX_LENGTH = 1024;
    const NAME_MAX = 64;
    const DESCRIPTION_MAX = 255;
    const PREFIX_MIN = 8;
    const PREFIX_MAX = 30;
    const VLAN_MAX = 4094;
    const LEASE_MIN = 300;
    const LEASE_MAX = 2592000;
    const DNS_MAX = 4;
    /**
     * The editable fields of a row.
     *
     * @var array
     */
    const FIELDS = [
        'name', 'description', 'vlan', 'kind', 'interface', 'network',
        'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns', 'leaseTime',
    ];
    /**
     * Why no scope can be made on this server.
     *
     * @param array $config the installer's network settings (config())
     *
     * @return array field => code; [] when scopes can be made. The codes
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
        // proxyDHCP hands out no address, so there is no scope to serve.
        if ('dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
            && 'yes' === (string)($config['DHCP_proxy'] ?? '')
        ) {
            return ['DHCP_proxy' => 'proxy_mode'];
        }
        return [];
    }
    /**
     * Validates one scope against this server and the other scopes.
     *
     * @param array $input      the fields of FIELDS. name, kind, network,
     *                          prefix, rangeStart and rangeEnd are required;
     *                          the others are optional and default to empty.
     *                          A text field is a string. vlan, prefix and
     *                          leaseTime may also be an int.
     * @param array $config     the installer's network settings (config())
     * @param array $others     the other scopes' canonical values (name,
     *                          network, prefix); the row being edited is not
     *                          one of them
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $vlans      the VLAN rows of the VLANs page (parent, vid,
     *                          state): a direct scope may not name a FOG VLAN
     *                          that is not confirmed (#2313)
     *
     * @return array 'values' => the canonical row (name, description, vlan
     *               int|null, kind, interface, network, prefix int,
     *               rangeStart, rangeEnd, router, dns, leaseTime int|null),
     *               [] when there is an error; 'errors' => field => code. A
     *               field is one of FIELDS, scopes, DHCP_enabled, DHCP_engine,
     *               DHCP_proxy. A code is one of: dhcp_not_managed,
     *               engine_unknown, proxy_mode, missing, invalid, too_long,
     *               duplicate, notnetwork, subnet_unknown, overlapsprimary,
     *               overlaps, islocal, outside_subnet, network_address,
     *               broadcast_address, range_order, in_range, nointerface,
     *               noaddress, primaryinterface, interface_in_range,
     *               vlan_unconfirmed, too_many.
     */
    public static function validate(
        array $input,
        array $config,
        array $others,
        array $interfaces,
        array $vlans = []
    ): array {
        $why = self::unavailable($config);
        if ([] !== $why) {
            return ['values' => [], 'errors' => $why];
        }
        $errors = [];
        $in = [];
        $required = ['name', 'kind', 'network', 'prefix', 'rangeStart', 'rangeEnd'];
        foreach (self::FIELDS as $key) {
            if (!array_key_exists($key, $input)) {
                if (in_array($key, $required, true)) {
                    $errors[$key] = 'missing';
                }
                $in[$key] = '';
                continue;
            }
            $val = $input[$key];
            if (null === $val && !in_array($key, $required, true)) {
                $val = '';
            }
            if (is_int($val) && in_array($key, ['vlan', 'prefix', 'leaseTime'], true)) {
                $val = (string)$val;
            }
            if (!is_string($val)) {
                $errors[$key] = 'invalid';
            } elseif (strlen($val) > self::MAX_LENGTH) {
                $errors[$key] = 'too_long';
            } else {
                $in[$key] = $val;
            }
        }
        if (count($others) >= self::MAX_SCOPES) {
            $errors['scopes'] = 'too_many';
        }

        // ---- the text and the numbers -------------------------------------
        $name = isset($in['name']) && !isset($errors['name']) ? trim($in['name']) : '';
        if (!isset($errors['name'])) {
            if ('' === $name || !self::_textOk($name, self::NAME_MAX)) {
                $errors['name'] = 'invalid';
            } else {
                $lower = mb_strtolower($name, 'UTF-8');
                foreach ($others as $other) {
                    if (mb_strtolower((string)($other['name'] ?? ''), 'UTF-8') === $lower) {
                        $errors['name'] = 'duplicate';
                        break;
                    }
                }
            }
        }
        $description = isset($in['description']) && !isset($errors['description'])
            ? trim($in['description'])
            : '';
        if (!isset($errors['description'])
            && !self::_textOk($description, self::DESCRIPTION_MAX)
        ) {
            $errors['description'] = 'invalid';
        }
        $vlan = null;
        if (!isset($errors['vlan']) && '' !== $in['vlan']) {
            $vlan = self::_number($in['vlan'], 1, self::VLAN_MAX);
            if (null === $vlan) {
                $errors['vlan'] = 'invalid';
            }
        }
        $kind = $in['kind'] ?? '';
        if (!isset($errors['kind']) && !in_array($kind, ['relay', 'direct'], true)) {
            $errors['kind'] = 'invalid';
        }
        $prefix = null;
        if (!isset($errors['prefix'])) {
            $prefix = self::_number($in['prefix'], self::PREFIX_MIN, self::PREFIX_MAX);
            if (null === $prefix) {
                $errors['prefix'] = 'invalid';
            }
        }
        $lease = null;
        if (!isset($errors['leaseTime']) && '' !== $in['leaseTime']) {
            $lease = self::_number($in['leaseTime'], self::LEASE_MIN, self::LEASE_MAX);
            if (null === $lease) {
                $errors['leaseTime'] = 'invalid';
            }
        }

        // ---- the addresses ------------------------------------------------
        $network = null;
        if (!isset($errors['network'])) {
            $network = NetworkSettings::ipv4($in['network']);
            if (null === $network) {
                $errors['network'] = 'invalid';
            }
        }
        $net = null;
        $mask = 0;
        if (null !== $network && null !== $prefix) {
            $mask = self::maskOf($prefix);
            $net = ip2long($network);
            if (($net & $mask) !== $net) {
                $errors['network'] = 'notnetwork';
                $net = null;
            }
        }
        $first = null;
        $last = null;
        if (null !== $net) {
            $first = $net;
            $last = $net | (~$mask & 0xFFFFFFFF);
            $code = self::_overlap($net, $mask, $config, $interfaces, $others);
            if (null !== $code) {
                $errors['network'] = $code;
            }
        }
        $start = self::_member('rangeStart', $in, $errors, $net, $mask, $first, $last);
        $end = self::_member('rangeEnd', $in, $errors, $net, $mask, $first, $last);
        if (null !== $start && null !== $end && $start > $end) {
            $errors['rangeEnd'] = 'range_order';
        }
        $router = '';
        if (!isset($errors['router']) && '' !== $in['router']) {
            $at = self::_member('router', $in, $errors, $net, $mask, $first, $last);
            if (null !== $at && null !== $start && null !== $end
                && $at >= $start && $at <= $end
            ) {
                $errors['router'] = 'in_range';
            }
            if (!isset($errors['router'])) {
                $router = (string)NetworkSettings::ipv4($in['router']);
            }
        }
        $dns = '';
        if (!isset($errors['dns']) && '' !== $in['dns']) {
            $dns = self::_dnsList($in['dns']);
            if (null === $dns) {
                $errors['dns'] = 'invalid';
                $dns = '';
            }
        }

        // ---- the kind -------------------------------------------------------
        $interface = '';
        if (!isset($errors['interface']) && !isset($errors['kind'])) {
            $interface = $in['interface'];
            $code = 'direct' === $kind
                ? self::_directRules($interface, $config, $interfaces, $net, $mask, $start, $end)
                : self::_relayRules($interface, $interfaces, $net, $mask);
            // The VLAN the scope names may go away in a minute (#2313).
            if (null === $code && 'direct' === $kind) {
                $code = NetworkVlans::scopeInterfaceRefusal($interface, $vlans);
            }
            // A relay network that is local is about the network. An overlap
            // already found is the better answer, so it stays.
            $field = 'islocal' === $code ? 'network' : 'interface';
            if (null !== $code && !isset($errors[$field])) {
                $errors[$field] = $code;
            }
        }

        if ([] !== $errors) {
            return ['values' => [], 'errors' => $errors];
        }
        return [
            'values' => [
                'name' => $name,
                'description' => $description,
                'vlan' => $vlan,
                'kind' => $kind,
                'interface' => $interface,
                'network' => (string)$network,
                'prefix' => (int)$prefix,
                'rangeStart' => long2ip((int)$start),
                'rangeEnd' => long2ip((int)$end),
                'router' => $router,
                'dns' => $dns,
                'leaseTime' => $lease,
            ],
            'errors' => [],
        ];
    }
    /**
     * Checks the registration profile a scope names (#2313).
     *
     * Not part of validate(): the daemon runs validate() again, and the
     * profile is not DHCP data. Pure: the caller passes the ids of the
     * profiles that exist.
     *
     * @param mixed $value    the posted text; '', '0' and null name none
     * @param array $existing the ids of the registration profiles that exist
     *
     * @return array 'id' => int|null (null names none), 'error' => '' or
     *               'invalid' (the id is not a profile)
     */
    public static function regProfile($value, array $existing): array
    {
        if (null === $value || '' === $value || '0' === $value) {
            return ['id' => null, 'error' => ''];
        }
        $text = is_string($value) ? $value : '';
        if (1 !== preg_match('/^[1-9][0-9]{0,9}$/D', $text)
            || !in_array((int)$text, array_map('intval', $existing), true)
        ) {
            return ['id' => null, 'error' => 'invalid'];
        }
        return ['id' => (int)$text, 'error' => ''];
    }
    /**
     * Checks the networks a menu entry is limited to (#2313).
     *
     * Pure: the caller passes the ids of the scopes that exist.
     *
     * @param mixed $value    the posted value; null and [] limit it to none
     * @param array $existing the ids of the scopes that exist
     *
     * @return array 'ids' => the distinct scope ids, ascending (empty for
     *               every network), 'error' => '' or 'invalid' (the value is
     *               not a list of ids of scopes that exist)
     */
    public static function menuScopes($value, array $existing): array
    {
        if (null === $value) {
            return ['ids' => [], 'error' => ''];
        }
        if (!is_array($value)) {
            return ['ids' => [], 'error' => 'invalid'];
        }
        $known = array_map('intval', $existing);
        $ids = [];
        foreach ($value as $one) {
            if (!is_string($one)
                || 1 !== preg_match('/^[1-9][0-9]{0,9}$/D', $one)
                || !in_array((int)$one, $known, true)
            ) {
                return ['ids' => [], 'error' => 'invalid'];
            }
            $ids[(int)$one] = (int)$one;
        }
        sort($ids);
        return ['ids' => $ids, 'error' => ''];
    }
    /**
     * The scope that holds an address, enabled or not.
     *
     * Only IPv4 matches. An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is the
     * IPv4 address it wraps, as a dual-stack web server reports it. Any other
     * IPv6 address, and any text that is no address, is in no scope.
     *
     * @param string $ip   the client address (REMOTE_ADDR)
     * @param array  $rows scopes: network, prefix
     *
     * @return array|null the first row that holds the address, null for none
     */
    public static function scopeForAddress(string $ip, array $rows): ?array
    {
        $bin = @inet_pton($ip);
        if (false === $bin) {
            return null;
        }
        if (16 === strlen($bin) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr($bin, 0, 12)) {
            $bin = substr($bin, 12);
        }
        if (4 !== strlen($bin)) {
            return null;
        }
        $long = (int)unpack('N', $bin)[1];
        foreach ($rows as $row) {
            $addr = NetworkSettings::ipv4((string)($row['network'] ?? ''));
            $bits = (int)($row['prefix'] ?? 0);
            if (null === $addr || $bits < 1 || $bits > 32) {
                continue;
            }
            if (self::_inNetwork($long, ip2long($addr), self::maskOf($bits))) {
                return $row;
            }
        }
        return null;
    }
    /**
     * The IPv4 mask of a prefix length.
     *
     * @param int $bits the prefix length, 1 to 32
     *
     * @return int the mask as int
     */
    public static function maskOf(int $bits): int
    {
        return (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
    }
    /**
     * Whether an IPv4 address is in a network.
     *
     * @param int $long the address as int
     * @param int $net  the network as int
     * @param int $mask the mask as int
     *
     * @return bool
     */
    private static function _inNetwork(int $long, int $net, int $mask): bool
    {
        return ($long & $mask) === ($net & $mask);
    }
    /**
     * Whether a registration profile may be used from an address.
     *
     * A profile that no scope names may be used from anywhere. A profile that
     * a scope names may be used only from an address in one of those scopes.
     *
     * @param int    $profileID the registration profile id
     * @param string $ip        the client address (REMOTE_ADDR)
     * @param array  $rows      the scopes that name a profile: network,
     *                          prefix, regProfileID
     *
     * @return bool
     */
    public static function profileAllowed(int $profileID, string $ip, array $rows): bool
    {
        $named = [];
        foreach ($rows as $row) {
            if (isset($row['regProfileID']) && (int)$row['regProfileID'] === $profileID) {
                $named[] = $row;
            }
        }
        return [] === $named || null !== self::scopeForAddress($ip, $named);
    }
    /**
     * The text of /opt/fog/.fogscopes for these rows.
     *
     * Pure. One line per row, ordered by id, so the same set of rows always
     * gives the same bytes: the daemon compares the text with the file to
     * decide whether anything changed. A row with a field that fails the
     * contract pattern is left out, which is the second wall behind validate().
     *
     * @param array $rows each: id, network, prefix, rangeStart, rangeEnd,
     *                    router, dns, leaseTime, interface
     *
     * @return string the file text, one line each, ending in a line break
     */
    public static function render(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $id = (string)($row['id'] ?? '');
            $network = (string)($row['network'] ?? '');
            $prefix = (string)($row['prefix'] ?? '');
            $start = (string)($row['rangeStart'] ?? '');
            $end = (string)($row['rangeEnd'] ?? '');
            $router = (string)($row['router'] ?? '');
            $dns = (string)($row['dns'] ?? '');
            $lease = isset($row['leaseTime']) ? (string)$row['leaseTime'] : '';
            $iface = (string)($row['interface'] ?? '');
            if (1 !== preg_match(self::ID, $id)
                || 1 !== preg_match(self::IPV4, $network)
                || 1 !== preg_match(self::PREFIX, $prefix)
                || 1 !== preg_match(self::IPV4, $start)
                || 1 !== preg_match(self::IPV4, $end)
                || ('' !== $router && 1 !== preg_match(self::IPV4, $router))
                || ('' !== $dns && 1 !== preg_match(self::DNS, $dns))
                || ('' !== $lease && (1 !== preg_match(self::LEASE, $lease)
                    || (int)$lease < self::LEASE_MIN || (int)$lease > self::LEASE_MAX))
                || ('' !== $iface && 1 !== preg_match(self::INTERFACE, $iface))
            ) {
                continue;
            }
            $lines[] = [
                (int)$id,
                'v4 ' . $id . ' ' . $network . ' ' . $prefix . ' ' . $start
                . ' ' . $end . ' ' . ('' === $router ? '-' : $router)
                . ' ' . ('' === $dns ? '-' : $dns)
                . ' ' . ('' === $lease ? '-' : $lease)
                . ' ' . ('' === $iface ? '-' : $iface) . "\n",
            ];
        }
        usort(
            $lines,
            function ($a, $b) {
                return $a[0] <=> $b[0];
            }
        );
        $text = self::HEADER . "\n";
        foreach ($lines as $line) {
            $text .= $line[1];
        }
        return $text;
    }
    /**
     * Whether a text passes the contract rule for a name or a description.
     *
     * @param string $text the text, trimmed
     * @param int    $max  the most characters
     *
     * @return bool
     */
    private static function _textOk(string $text, int $max): bool
    {
        return 1 === preg_match(self::TEXT, $text)
            && mb_strlen($text, 'UTF-8') <= $max;
    }
    /**
     * A decimal number in its only accepted form: digits, no leading zero.
     *
     * @param string $text the text
     * @param int    $min  the least value
     * @param int    $max  the most value
     *
     * @return int|null null when it is not one, or it is out of range
     */
    private static function _number(string $text, int $min, int $max): ?int
    {
        if (1 !== preg_match('/^[1-9][0-9]{0,9}$/D', $text)) {
            return null;
        }
        $n = (int)$text;
        return $n >= $min && $n <= $max ? $n : null;
    }
    /**
     * An address field that must be a host address of the scope's subnet.
     *
     * Sets the error of the field when it breaks a rule. A router may be empty
     * (the caller skips it then); a range end or start may not.
     *
     * @param string   $key    rangeStart, rangeEnd or router
     * @param array    $in     the raw fields
     * @param array    $errors the errors so far, by reference
     * @param int|null $net    the network as int, null when it is not known
     * @param int      $mask   the mask as int
     * @param int|null $first  the network address as int
     * @param int|null $last   the broadcast address as int
     *
     * @return int|null the address as int, null when there is an error or the
     *                  subnet is not known
     */
    private static function _member(
        string $key,
        array $in,
        array &$errors,
        ?int $net,
        int $mask,
        ?int $first,
        ?int $last
    ): ?int {
        if (isset($errors[$key])) {
            return null;
        }
        $ip = NetworkSettings::ipv4($in[$key]);
        if (null === $ip) {
            $errors[$key] = 'invalid';
            return null;
        }
        if (null === $net) {
            return null;
        }
        $long = ip2long($ip);
        if (!self::_inNetwork($long, $net, $mask)) {
            $errors[$key] = 'outside_subnet';
        } elseif ($long === $first) {
            $errors[$key] = 'network_address';
        } elseif ($long === $last) {
            $errors[$key] = 'broadcast_address';
        } else {
            return $long;
        }
        return null;
    }
    /**
     * The subnet rules that name the other subnets.
     *
     * @param int   $net        the network as int
     * @param int   $mask       the mask as int
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $others     the other scopes (network, prefix)
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _overlap(
        int $net,
        int $mask,
        array $config,
        array $interfaces,
        array $others
    ): ?string {
        $primary = NetworkSettings::subnets($config, $interfaces);
        if ([] === $primary) {
            return 'subnet_unknown';
        }
        foreach ($primary as $p) {
            if (self::overlaps($net, $mask, $p[0], $p[1])) {
                return 'overlapsprimary';
            }
        }
        foreach ($others as $other) {
            $addr = NetworkSettings::ipv4((string)($other['network'] ?? ''));
            $bits = (int)($other['prefix'] ?? 0);
            if (null === $addr || $bits < 1 || $bits > 32) {
                continue;
            }
            $m = self::maskOf($bits);
            if (self::overlaps($net, $mask, ip2long($addr) & $m, $m)) {
                return 'overlaps';
            }
        }
        return null;
    }
    /**
     * Whether two subnets share an address: the shorter mask decides.
     *
     * @param int $netA  network A
     * @param int $maskA mask A
     * @param int $netB  network B
     * @param int $maskB mask B
     *
     * @return bool
     */
    public static function overlaps(int $netA, int $maskA, int $netB, int $maskB): bool
    {
        $mask = $maskA & $maskB;
        return ($netA & $mask) === ($netB & $mask);
    }
    /**
     * The addresses of an interface that are inside a subnet.
     *
     * @param array $if   one NetworkServices::interfaces() entry
     * @param int   $net  the network as int
     * @param int   $mask the mask as int
     *
     * @return array each an address as int
     */
    private static function _addressesIn(array $if, int $net, int $mask): array
    {
        $found = [];
        foreach ((array)($if['ipv4'] ?? []) as $cidr) {
            $addr = NetworkSettings::ipv4(explode('/', (string)$cidr, 2)[0]);
            if (null !== $addr && self::_inNetwork(ip2long($addr), $net, $mask)) {
                $found[] = ip2long($addr);
            }
        }
        return $found;
    }
    /**
     * The rules of a direct scope's interface.
     *
     * The router may be the interface's own address. On a direct network
     * with no other router, the FOG server is the clients' gateway.
     *
     * @param string   $interface  the interface name
     * @param array    $config     the installer's network settings
     * @param array    $interfaces NetworkServices::interfaces()
     * @param int|null $net        the network as int, null when not known
     * @param int      $mask       the mask as int
     * @param int|null $start      the range start as int
     * @param int|null $end        the range end as int
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _directRules(
        string $interface,
        array $config,
        array $interfaces,
        ?int $net,
        int $mask,
        ?int $start,
        ?int $end
    ): ?string {
        if ('' === $interface) {
            return 'missing';
        }
        if (1 !== preg_match(self::INTERFACE, $interface)) {
            return 'invalid';
        }
        if ($interface === (string)($config['NET_interface'] ?? '')) {
            return 'primaryinterface';
        }
        $found = null;
        foreach ($interfaces as $if) {
            if (is_array($if) && (string)($if['name'] ?? '') === $interface) {
                $found = $if;
                break;
            }
        }
        if (null === $found) {
            return 'nointerface';
        }
        if (null === $net) {
            return null;
        }
        $held = self::_addressesIn($found, $net, $mask);
        if ([] === $held) {
            return 'noaddress';
        }
        foreach ($held as $long) {
            if (null !== $start && null !== $end && $long >= $start && $long <= $end) {
                return 'interface_in_range';
            }
        }
        return null;
    }
    /**
     * The rules of a relay scope's interface and network.
     *
     * @param string   $interface  the interface name; must be empty
     * @param array    $interfaces NetworkServices::interfaces()
     * @param int|null $net        the network as int, null when not known
     * @param int      $mask       the mask as int
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _relayRules(
        string $interface,
        array $interfaces,
        ?int $net,
        int $mask
    ): ?string {
        if ('' !== $interface) {
            return 'invalid';
        }
        if (null === $net) {
            return null;
        }
        foreach ($interfaces as $if) {
            if (is_array($if) && [] !== self::_addressesIn($if, $net, $mask)) {
                return 'islocal';
            }
        }
        return null;
    }
    /**
     * A DNS list in the contract form: 1 to 4 IPv4 addresses, no repeat,
     * comma separated, no space.
     *
     * @param string $text the text; spaces around a comma are allowed
     *
     * @return string|null null when it is not one
     */
    private static function _dnsList(string $text): ?string
    {
        $out = [];
        foreach (explode(',', $text) as $one) {
            $ip = NetworkSettings::ipv4(trim($one));
            if (null === $ip || in_array($ip, $out, true)) {
                return null;
            }
            $out[] = $ip;
        }
        return count($out) <= self::DNS_MAX ? implode(',', $out) : null;
    }
}
