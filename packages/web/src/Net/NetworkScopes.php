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

use FOG\Boot\FosTlsPin;
use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Managers\NetworkScopeManager;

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
     * The error code of a scope that names a node list and a storage group
     * (#2960). siteSource() gives it, on the storageGroupID field.
     *
     * @var string
     */
    const SITE_SOURCE_BOTH = 'site_source_both';
    /**
     * The error codes of a site with no network (#3688), from
     * noNetworkErrors(): it names no storage nodes, it names a registration
     * profile, its stored row still names one, or a menu entry is limited to
     * the network that the save clears. range_no_network is from siteSave(),
     * and from NetworkScopeManager::edit() on the locked row: the stored
     * scope has an address range.
     *
     * @var string
     */
    const SITE_NEEDS_NODES = 'site_needs_nodes';
    const PROFILE_NO_NETWORK = 'profile_no_network';
    const PROFILE_BOUND = 'profile_bound';
    const MENU_LIMIT = 'menu_limit';
    const RANGE_NO_NETWORK = 'range_no_network';
    /**
     * The codes that NetworkScopeManager::edit() refuses a cleared network
     * with, each with the form field it belongs to (#3688).
     *
     * @var array
     */
    const CLEAR_REFUSALS = [
        self::PROFILE_BOUND => 'regProfileID',
        self::MENU_LIMIT => 'network',
        self::RANGE_NO_NETWORK => 'network',
    ];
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
    /**
     * The addresses that addressesByNode() looked up, by host name.
     *
     * @var array<string, string[]>
     */
    private static $_resolved = [];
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
        'family',
    ];
    /**
     * The fields of a site-only scope: the ones that carry no DHCP data.
     * validateSite() reads these and no others.
     *
     * @var array
     */
    const SITE_FIELDS = [
        'name', 'description', 'vlan', 'network', 'prefix', 'family'
    ];
    /**
     * An IPv6 scope is a /64: dnsmasq and Kea hand out addresses from one.
     *
     * @var int
     */
    const PREFIX6 = 64;
    /**
     * The contract patterns of an IPv6 file field: canonical lower case.
     * validate() and render() also check the address with
     * NetworkSettings::ipv6(), so the pattern is only the first wall.
     *
     * @var string
     */
    const IPV6 = '/^[0-9a-f:]{2,39}$/D';
    const DNS6 = '/^[0-9a-f:]{2,39}(,[0-9a-f:]{2,39}){0,3}$/D';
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
     *               rangeStart, rangeEnd, router, dns, leaseTime int|null,
     *               family v4|v6; an input with no family is v4), [] when
     *               there is an error. An IPv6 scope is a /64, has no router,
     *               and its DNS list holds IPv6 addresses. 'errors' => field
     *               => code. A field is one of FIELDS, scopes, DHCP_enabled,
     *               DHCP_engine, DHCP_proxy. A code is one of: dhcp_not_managed,
     *               engine_unknown, proxy_mode, missing, invalid, too_long,
     *               duplicate, notnetwork, subnet_unknown, overlapsprimary,
     *               overlaps, islocal, outside_subnet, network_address,
     *               broadcast_address, range_order, in_range, nointerface,
     *               noaddress, primaryinterface, interface_in_range,
     *               vlan_unconfirmed, too_many, prefix64, v6_engine,
     *               v6_no_pool, v6_relay_engine, notglobal.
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
        $in = self::_readInput(
            $input,
            self::FIELDS,
            ['name', 'kind', 'network', 'prefix', 'rangeStart', 'rangeEnd'],
            $errors
        );
        if (count($others) >= self::MAX_SCOPES) {
            $errors['scopes'] = 'too_many';
        }
        // No family means IPv4: a row from before step 505 has none.
        $family = isset($errors['family']) ? '' : (string)($in['family'] ?? '');
        if ('' === $family && !isset($errors['family'])) {
            $family = 'v4';
        }
        if (!in_array($family, ['v4', 'v6'], true) && !isset($errors['family'])) {
            $errors['family'] = 'invalid';
        }
        if ('v6' === $family) {
            // dnsmasq and Kea serve IPv6 scopes. ISC DHCP has no IPv6 here.
            // The primary DHCPv6 pool must exist: the scopes ride on the same
            // DHCPv6 service, and name its server address in the boot URL.
            $code = self::v6Available($config);
            if (null !== $code) {
                $errors['family'] = $code;
            }
        }

        // ---- the text and the numbers -------------------------------------
        list($name, $description, $vlan) = self::_commonFields($in, $errors, $others);
        $kind = $in['kind'] ?? '';
        if (!isset($errors['kind']) && !in_array($kind, ['relay', 'direct'], true)) {
            $errors['kind'] = 'invalid';
        }
        $prefix = 'v4' === $family ? self::_prefix4($in, $errors) : null;
        $lease = null;
        if (!isset($errors['leaseTime']) && '' !== $in['leaseTime']) {
            $lease = self::_number($in['leaseTime'], self::LEASE_MIN, self::LEASE_MAX);
            if (null === $lease) {
                $errors['leaseTime'] = 'invalid';
            }
        }
        // An IPv6 scope has its own address rules (#2313).
        if ('v6' === $family) {
            return self::_validateV6(
                $in,
                $errors,
                [
                    'name' => $name,
                    'description' => $description,
                    'vlan' => $vlan,
                    'kind' => $kind,
                    'leaseTime' => $lease,
                ],
                $config,
                $others,
                $interfaces,
                $vlans
            );
        }

        // ---- the addresses ------------------------------------------------
        list($network, $net, $mask) = self::_network4($in, $errors, $prefix);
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
                'family' => 'v4',
            ],
            'errors' => [],
        ];
    }
    /**
     * Reads the fields of a form or a document into the checked strings of a
     * validator, and notes the errors of the shape of a value.
     *
     * @param array $input    the raw fields
     * @param array $fields   the field names to read
     * @param array $required the names that must be present
     * @param array $errors   the errors so far, by reference
     *
     * @return array field => string; an absent or refused field reads ''
     *               or is not set, and has an error when it is required
     */
    private static function _readInput(
        array $input,
        array $fields,
        array $required,
        array &$errors
    ): array {
        $in = [];
        foreach ($fields as $key) {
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
        return $in;
    }
    /**
     * The checks of the fields every scope has, whatever its kind: the name
     * (required, unique), the description and the VLAN label.
     *
     * @param array $in     the fields, from _readInput()
     * @param array $errors the errors so far, by reference
     * @param array $others the other scopes (name)
     *
     * @return array the name, the description and the VLAN (int|null)
     */
    private static function _commonFields(array $in, array &$errors, array $others): array
    {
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
        return [$name, $description, $vlan];
    }
    /**
     * The IPv4 prefix check of validate() and validateSite(): 8 to 30.
     *
     * @param array $in     the fields, from _readInput()
     * @param array $errors the errors so far, by reference
     *
     * @return int|null the prefix, null when it is refused or already refused
     */
    private static function _prefix4(array $in, array &$errors): ?int
    {
        if (isset($errors['prefix'])) {
            return null;
        }
        $prefix = self::_number($in['prefix'], self::PREFIX_MIN, self::PREFIX_MAX);
        if (null === $prefix) {
            $errors['prefix'] = 'invalid';
        }
        return $prefix;
    }
    /**
     * The IPv4 network check of validate() and validateSite(): an address,
     * and the network address for the prefix.
     *
     * @param array    $in     the fields, from _readInput()
     * @param array    $errors the errors so far, by reference
     * @param int|null $prefix the prefix, from _prefix4()
     *
     * @return array the network text (null when refused), the network as an
     *               int (null when it is refused or has host bits), the mask
     *               (0 until a network and a prefix are both valid)
     */
    private static function _network4(array $in, array &$errors, ?int $prefix): array
    {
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
        return [$network, $net, $mask];
    }
    /**
     * The IPv6 prefix and network checks of validate() and validateSite(): a
     * /64, in canonical form, with the host bits zero.
     *
     * @param array $in     the fields, from _readInput()
     * @param array $errors the errors so far, by reference
     *
     * @return array the network text (null when refused) and the network as
     *               16 bytes (null when it is refused)
     */
    private static function _network6(array $in, array &$errors): array
    {
        if (!isset($errors['prefix']) && (string)self::PREFIX6 !== $in['prefix']) {
            $errors['prefix'] = 'prefix64';
        }
        $network = null;
        $net = null;
        if (!isset($errors['network'])) {
            $network = NetworkSettings::ipv6($in['network']);
            if (null === $network) {
                $errors['network'] = 'invalid';
            } else {
                $net = (string)inet_pton($network);
                if (!NetworkSettings::isScopeable6($net)) {
                    // ::/64, fe80::/64 and ff00::/64 would let a client on
                    // the loopback or the local link match the scope.
                    $errors['network'] = 'notglobal';
                    $net = null;
                } elseif (!NetworkSettings::isNetwork64($net)) {
                    $errors['network'] = 'notnetwork';
                    $net = null;
                }
            }
        }
        return [$network, $net];
    }
    /**
     * Validates one SITE-ONLY scope: a name for a subnet, with no DHCP data.
     *
     * A server that does not manage DHCP (unavailable() is not empty) cannot
     * hand out addresses, but it can still name a site: the subnet, its site
     * storage nodes and its registration profile. So this check needs no
     * installer settings and no interface list. It checks the name (required,
     * unique), the VLAN label, the network and the prefix (v4 8 to 30, v6 a
     * /64), and that the network overlaps no other scope. It does not check
     * the Primary network or the interfaces of this server: a site scope may
     * name any subnet that no other scope names.
     *
     * An empty network and an empty prefix together are no network (#3688):
     * the site is for hosts that are pinned to it by hand. Only one of the
     * two is an error. noNetworkErrors() has the rules of the other fields.
     *
     * @param array $input  the fields of SITE_FIELDS; name, network and prefix
     *                      are required, and the last two may be '' or null.
     *                      Any other key is not read.
     * @param array $others the other scopes' canonical values (name, family,
     *                      network, prefix); the row being edited is not one
     *
     * @return array 'values' => the canonical row of a NEW site-only scope: the
     *               site fields, kind relay, interface, rangeStart, rangeEnd,
     *               router and dns empty, leaseTime null; network '' and prefix
     *               0 for no network; [] when there is an error. 'errors' =>
     *               field => code, one of: missing,
     *               invalid, too_long, duplicate, notnetwork, overlaps,
     *               too_many, prefix64, notglobal.
     */
    public static function validateSite(array $input, array $others): array
    {
        $errors = [];
        // A profile writes null for no network, the form posts ''.
        foreach (['network', 'prefix'] as $key) {
            if (array_key_exists($key, $input) && null === $input[$key]) {
                $input[$key] = '';
            }
        }
        $in = self::_readInput(
            $input,
            self::SITE_FIELDS,
            ['name', 'network', 'prefix'],
            $errors
        );
        // A key that is absent has the error "missing", so it is not empty.
        $noNetwork = !isset($errors['network']) && !isset($errors['prefix'])
            && '' === $in['network'] && '' === $in['prefix'];
        if (count($others) >= self::MAX_SCOPES) {
            $errors['scopes'] = 'too_many';
        }
        $family = isset($errors['family']) ? '' : (string)($in['family'] ?? '');
        if ('' === $family && !isset($errors['family'])) {
            $family = 'v4';
        }
        if (!in_array($family, ['v4', 'v6'], true) && !isset($errors['family'])) {
            $errors['family'] = 'invalid';
        }
        list($name, $description, $vlan) = self::_commonFields($in, $errors, $others);

        // The prefix and network checks are the ones validate() makes.
        $network = null;
        $prefix = null;
        if ($noNetwork) {
            // There is no address to check and nothing it can overlap.
            $network = '';
            $prefix = 0;
        } elseif ('v6' === $family) {
            $prefix = self::PREFIX6;
            list($network, $net) = self::_network6($in, $errors);
            if (null !== $net) {
                $code = self::_overlapOthers6($net, $others);
                if (null !== $code) {
                    $errors['network'] = $code;
                }
            }
        } elseif ('v4' === $family) {
            $prefix = self::_prefix4($in, $errors);
            list($network, $net, $mask) = self::_network4($in, $errors, $prefix);
            if (null !== $net) {
                $code = self::_overlapOthers($net, $mask, $others);
                if (null !== $code) {
                    $errors['network'] = $code;
                }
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
                'kind' => 'relay',
                'interface' => '',
                'network' => (string)$network,
                'prefix' => (int)$prefix,
                'rangeStart' => '',
                'rangeEnd' => '',
                'router' => '',
                'dns' => '',
                'leaseTime' => null,
                'family' => $family,
            ],
            'errors' => [],
        ];
    }
    /**
     * The row a site-only save stores.
     *
     * A new scope is the validateSite() row. An EXISTING scope keeps what it
     * has for every DHCP field (kind, interface, range, router, DNS, lease
     * time) and takes only the site fields, so editing a full scope on a
     * server that does not manage DHCP loses none of its DHCP data. The
     * enabled flag is not in the row, so a save never changes it either.
     *
     * @param array      $site   the 'values' of validateSite()
     * @param array|null $stored the existing row (NetworkScopeManager shape),
     *                           null for a new scope
     *
     * @return array a row for NetworkScopeManager::add() or edit()
     */
    public static function siteRow(array $site, ?array $stored): array
    {
        if (null === $stored) {
            return $site;
        }
        $row = $site;
        foreach (self::FIELDS as $key) {
            if (!in_array($key, self::SITE_FIELDS, true)) {
                $row[$key] = $stored[$key];
            }
        }
        return $row;
    }
    /**
     * One site-only save, for the page and for the profile import.
     *
     * Reads the SITE_FIELDS of the input, runs validateSite(), and refuses a
     * change of the network or the prefix of a stored scope that has an
     * address range: the range and the router sit inside that network, and
     * this server does not hand out addresses, so nothing re-checks them. On
     * success the row is siteRow(): a new scope, or the stored one with the
     * site fields changed.
     *
     * @param array      $input  the raw fields; a key outside SITE_FIELDS is
     *                           not read
     * @param array      $others the other scopes (name, family, network, prefix)
     * @param array|null $stored the existing row, null for a new scope
     *
     * @return array 'values' => the row, [] when there is an error;
     *               'errors' => field => code, those of validateSite() and
     *               has_range, or range_no_network when it clears the network
     */
    public static function siteSave(array $input, array $others, ?array $stored): array
    {
        $site = [];
        foreach (self::SITE_FIELDS as $key) {
            if (array_key_exists($key, $input)) {
                $site[$key] = $input[$key];
            }
        }
        $result = self::validateSite($site, $others);
        if ([] !== $result['errors']) {
            return $result;
        }
        if (null !== $stored && !self::isSiteOnly($stored)
            && ($result['values']['network'] !== (string)$stored['network']
            || $result['values']['prefix'] !== (int)$stored['prefix'])
        ) {
            return ['values' => [], 'errors' => [
                'network' => self::hasNetwork($result['values'])
                    ? 'has_range'
                    : self::RANGE_NO_NETWORK
            ]];
        }
        return [
            'values' => self::siteRow($result['values'], $stored),
            'errors' => []
        ];
    }
    /**
     * Whether a scope row has no address range: a site-only scope. Such a
     * row hands out nothing, so every reader treats it as having no pool.
     *
     * @param array $row a scope row (rangeStart, rangeEnd)
     *
     * @return bool
     */
    public static function isSiteOnly(array $row): bool
    {
        return '' === trim((string)($row['rangeStart'] ?? ''))
            && '' === trim((string)($row['rangeEnd'] ?? ''));
    }
    /**
     * Whether a scope row has a network. A site that hosts are pinned to by
     * hand has none (#3688): it holds no address, so it never matches a
     * client, a menu limit or a registration profile.
     *
     * @param array $row a scope row (network)
     *
     * @return bool
     */
    public static function hasNetwork(array $row): bool
    {
        return '' !== (string)($row['network'] ?? '');
    }
    /**
     * Whether a posted scope form asks for a site with no network (#3688):
     * the network, prefix, range, router, DNS servers and lease time are all
     * empty. A server that manages DHCP saves such a form with siteSave(),
     * and any other one with validate(), so nothing typed is dropped. The
     * kind and the interface have form defaults, so they do not count.
     *
     * @param array $input the posted fields
     *
     * @return bool
     */
    public static function asksNoNetwork(array $input): bool
    {
        $keys = [
            'network', 'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns',
            'leaseTime'
        ];
        foreach ($keys as $key) {
            if ('' !== (string)($input[$key] ?? '')) {
                return false;
            }
        }
        return true;
    }
    /**
     * A scope as one line of English text, for an audit row.
     *
     * @param array $row a scope row (name, network, prefix)
     *
     * @return string "name network/prefix", or "name (no network)"
     */
    public static function label(array $row): string
    {
        return $row['name'] . (self::hasNetwork($row)
            ? ' ' . $row['network'] . '/' . ($row['prefix'] ?? '')
            : ' (no network)');
    }
    /**
     * What a row with no network may not be saved with (#3688).
     *
     * It must name its storage nodes or a storage group, because no node is
     * inside a network it does not have. It names no registration profile and
     * is no menu limit, because no client address matches it. A stored scope
     * that is either one keeps its network until that is removed. Pure.
     *
     * @param array      $values    the row to save: network, storageNodeIDs,
     *                              storageGroupID, regProfileID
     * @param array|null $stored    the existing row, null for a new scope
     * @param bool       $menuLimit whether a menu entry is limited to the
     *                              network of the existing row
     *
     * @return array field => code; [] for a row with a network
     */
    public static function noNetworkErrors(
        array $values,
        ?array $stored = null,
        bool $menuLimit = false
    ): array {
        if (self::hasNetwork($values)) {
            return [];
        }
        $errors = [];
        if (!self::namesNodes($values)) {
            $errors['storageNodeIDs'] = self::SITE_NEEDS_NODES;
        }
        if (!empty($values['regProfileID'])) {
            $errors['regProfileID'] = self::PROFILE_NO_NETWORK;
        } elseif (!empty($stored['regProfileID']) && self::hasNetwork($stored)) {
            $errors['regProfileID'] = self::PROFILE_BOUND;
        }
        if ($menuLimit) {
            $errors['network'] = self::MENU_LIMIT;
        }
        return $errors;
    }
    /**
     * Whether an IPv6 scope can be served on this server.
     *
     * @param array $config the installer's network settings
     *
     * @return string|null v6_engine (ISC DHCP has no IPv6 here), v6_no_pool
     *                     (no primary DHCPv6 range), or null
     */
    public static function v6Available(array $config): ?string
    {
        if ('isc' === strtolower((string)($config['DHCP_engine'] ?? ''))) {
            return 'v6_engine';
        }
        $start = NetworkSettings::ipv6(trim((string)($config['DHCP6_range_start'] ?? '')));
        $end = NetworkSettings::ipv6(trim((string)($config['DHCP6_range_end'] ?? '')));
        return null === $start || null === $end ? 'v6_no_pool' : null;
    }
    /**
     * The IPv6 half of validate(): the prefix, the addresses, the overlap, the
     * DNS list and the kind.
     *
     * @param array $in      the raw fields
     * @param array $errors  the errors so far
     * @param array $common  the checked fields that both families share: name,
     *                       description, vlan, kind, leaseTime
     * @param array $config     the installer's network settings
     * @param array $others     the other scopes
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $vlans      the VLAN rows
     *
     * @return array the result of validate()
     */
    private static function _validateV6(
        array $in,
        array $errors,
        array $common,
        array $config,
        array $others,
        array $interfaces,
        array $vlans
    ): array {
        $kind = $common['kind'];
        // dnsmasq has no proven way to serve a relayed DHCPv6 request for a /64
        // that no local interface holds: its documentation does not say so,
        // and a relayed request got no reply in the lab. Kea does serve one.
        if (!isset($errors['kind']) && 'relay' === $kind
            && 'dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
        ) {
            $errors['kind'] = 'v6_relay_engine';
        }
        list($network, $net) = self::_network6($in, $errors);
        if (null !== $net) {
            $code = self::_overlap6($net, $config, $interfaces, $others);
            if (null !== $code) {
                $errors['network'] = $code;
            }
        }
        $start = self::_member6('rangeStart', $in, $errors, $net);
        $end = self::_member6('rangeEnd', $in, $errors, $net);
        if (null !== $start && null !== $end && strcmp($start, $end) > 0) {
            $errors['rangeEnd'] = 'range_order';
        }
        // The router advertisements name the router, so there is no field.
        if (!isset($errors['router']) && '' !== $in['router']) {
            $errors['router'] = 'invalid';
        }
        $dns = '';
        if (!isset($errors['dns']) && '' !== $in['dns']) {
            $dns = self::_dnsList6($in['dns']);
            if (null === $dns) {
                $errors['dns'] = 'invalid';
                $dns = '';
            }
        }
        $interface = '';
        if (!isset($errors['interface']) && !isset($errors['kind'])) {
            $interface = $in['interface'];
            $code = 'direct' === $kind
                ? self::_directRules6($interface, $config, $interfaces, $net, $start, $end)
                : self::_relayRules6($interface, $interfaces, $net);
            if (null === $code && 'direct' === $kind) {
                $code = NetworkVlans::scopeInterfaceRefusal($interface, $vlans);
            }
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
                'name' => $common['name'],
                'description' => $common['description'],
                'vlan' => $common['vlan'],
                'kind' => $kind,
                'interface' => $interface,
                'network' => (string)$network,
                'prefix' => self::PREFIX6,
                'rangeStart' => (string)inet_ntop((string)$start),
                'rangeEnd' => (string)inet_ntop((string)$end),
                'router' => '',
                'dns' => $dns,
                'leaseTime' => $common['leaseTime'],
                'family' => 'v6',
            ],
            'errors' => [],
        ];
    }
    /**
     * An IPv6 range end that must be in the scope's /64.
     *
     * @param string      $key    rangeStart or rangeEnd
     * @param array       $in     the raw fields
     * @param array       $errors the errors so far, by reference
     * @param string|null $net    the /64 as 16 bytes of binary, null when not
     *                            known
     *
     * @return string|null the address as 16 bytes of binary, null when there
     *                     is an error or the /64 is not known
     */
    private static function _member6(
        string $key,
        array $in,
        array &$errors,
        ?string $net
    ): ?string {
        if (isset($errors[$key])) {
            return null;
        }
        $ip = NetworkSettings::ipv6($in[$key]);
        if (null === $ip) {
            $errors[$key] = 'invalid';
            return null;
        }
        if (null === $net) {
            return null;
        }
        $bin = (string)inet_pton($ip);
        if (NetworkSettings::head64($bin) !== NetworkSettings::head64($net)) {
            $errors[$key] = 'outside_subnet';
        } elseif ($bin === $net) {
            // The subnet-router anycast address.
            $errors[$key] = 'network_address';
        } else {
            return $bin;
        }
        return null;
    }
    /**
     * The /64 rules that name the other /64s.
     *
     * @param string $net        the /64 as 16 bytes of binary
     * @param array  $config     the installer's network settings
     * @param array  $interfaces NetworkServices::interfaces()
     * @param array  $others     the other scopes (network)
     *
     * @return string|null overlapsprimary, overlaps, or null
     */
    private static function _overlap6(
        string $net,
        array $config,
        array $interfaces,
        array $others
    ): ?string {
        $head = NetworkSettings::head64($net);
        $primary = NetworkSettings::subnets6($config, $interfaces);
        $pool = NetworkSettings::ipv6(trim((string)($config['DHCP6_range_start'] ?? '')));
        if (null !== $pool) {
            $primary[] = NetworkSettings::head64((string)inet_pton($pool));
        }
        if (in_array($head, $primary, true)) {
            return 'overlapsprimary';
        }
        return self::_overlapOthers6($net, $others);
    }
    /**
     * The IPv6 overlap rule against the other scopes only (see
     * _overlapOthers()).
     *
     * @param string $net    the /64 as 16 bytes of binary
     * @param array  $others the other scopes (network)
     *
     * @return string|null overlaps, or null
     */
    private static function _overlapOthers6(string $net, array $others): ?string
    {
        $head = NetworkSettings::head64($net);
        foreach ($others as $other) {
            $addr = NetworkSettings::ipv6((string)($other['network'] ?? ''));
            if (null !== $addr && NetworkSettings::head64((string)inet_pton($addr)) === $head) {
                return 'overlaps';
            }
        }
        return null;
    }
    /**
     * The rules of a direct IPv6 scope's interface.
     *
     * @param string      $interface  the interface name
     * @param array       $config     the installer's network settings
     * @param array       $interfaces NetworkServices::interfaces()
     * @param string|null $net        the /64 as binary, null when not known
     * @param string|null $start      the range start as binary
     * @param string|null $end        the range end as binary
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _directRules6(
        string $interface,
        array $config,
        array $interfaces,
        ?string $net,
        ?string $start,
        ?string $end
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
        $held = NetworkSettings::addressesIn64($found, $net);
        if ([] === $held) {
            return 'noaddress';
        }
        foreach ($held as $bin) {
            if (null !== $start && null !== $end
                && strcmp($bin, $start) >= 0 && strcmp($bin, $end) <= 0
            ) {
                return 'interface_in_range';
            }
        }
        return null;
    }
    /**
     * The rules of a relay IPv6 scope's interface and network.
     *
     * @param string      $interface  the interface name; must be empty
     * @param array       $interfaces NetworkServices::interfaces()
     * @param string|null $net        the /64 as binary, null when not known
     *
     * @return string|null the code of the first rule it breaks, null for none
     */
    private static function _relayRules6(
        string $interface,
        array $interfaces,
        ?string $net
    ): ?string {
        if ('' !== $interface) {
            return 'invalid';
        }
        if (null === $net) {
            return null;
        }
        foreach ($interfaces as $if) {
            if (is_array($if) && [] !== NetworkSettings::addressesIn64($if, $net)) {
                return 'islocal';
            }
        }
        return null;
    }
    /**
     * A DNS list in the contract form: 1 to 4 IPv6 addresses, no repeat,
     * canonical, comma separated, no space.
     *
     * @param string $text the text; spaces around a comma are allowed
     *
     * @return string|null null when it is not one
     */
    private static function _dnsList6(string $text): ?string
    {
        $out = [];
        foreach (explode(',', $text) as $one) {
            $ip = NetworkSettings::ipv6(trim($one));
            if (null === $ip || in_array($ip, $out, true)) {
                return null;
            }
            $out[] = $ip;
        }
        return count($out) <= self::DNS_MAX ? implode(',', $out) : null;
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
     * Checks the site storage nodes a scope names.
     *
     * Not part of validate(): the daemon runs validate() again, and the nodes
     * are not DHCP data. Pure: the caller passes the ids of the storage nodes
     * that exist.
     *
     * @param mixed $value    the posted list; null, '' and [] name none
     * @param array $existing the ids of the storage nodes that exist
     *
     * @return array 'ids' => int[] (sorted, distinct; [] names none),
     *               'error' => '' or 'invalid' (the value is not a list of
     *               ids of storage nodes that exist)
     */
    public static function storageNodes($value, array $existing): array
    {
        if (null === $value || '' === $value || [] === $value) {
            return ['ids' => [], 'error' => ''];
        }
        if (!is_array($value)) {
            return ['ids' => [], 'error' => 'invalid'];
        }
        $known = array_map('intval', $existing);
        $ids = [];
        foreach ($value as $item) {
            if (!is_string($item)
                || 1 !== preg_match('/^[1-9][0-9]{0,9}$/D', $item)
                || !in_array((int)$item, $known, true)
            ) {
                return ['ids' => [], 'error' => 'invalid'];
            }
            $ids[(int)$item] = (int)$item;
        }
        sort($ids);
        return ['ids' => $ids, 'error' => ''];
    }
    /**
     * Checks the storage group a scope names (#2960).
     *
     * Not part of validate(), as regProfile() is not. Pure: the caller passes
     * the ids of the storage groups that exist.
     *
     * @param mixed $value    the posted text; null, '' and '0' name none
     * @param array $existing the ids of the storage groups that exist
     *
     * @return array 'id' => int|null (null names none), 'error' => '' or
     *               'invalid' (the id is not a storage group)
     */
    public static function storageGroup($value, array $existing): array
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
     * Checks the one site node source of a scope: a node list or a group.
     *
     * A scope takes its site nodes from ONE source. A list and a group
     * together is an error on the group field (#2960). Pure.
     *
     * @param mixed $postedNodes the posted node list (storageNodes())
     * @param mixed $postedGroup the posted group id (storageGroup())
     * @param array $nodeIDs     the ids of the storage nodes that exist
     * @param array $groupIDs    the ids of the storage groups that exist
     *
     * @return array 'storageNodeIDs' => int[], 'storageGroupID' => int|null,
     *               'errors' => field => 'invalid' or 'site_source_both'
     */
    public static function siteSource(
        $postedNodes,
        $postedGroup,
        array $nodeIDs,
        array $groupIDs
    ): array {
        $errors = [];
        $nodes = self::storageNodes($postedNodes, $nodeIDs);
        if ('' !== $nodes['error']) {
            $errors['storageNodeIDs'] = $nodes['error'];
        }
        // A failed read of the field (false) is invalid, not "none".
        $group = false === $postedGroup
            ? ['id' => null, 'error' => 'invalid']
            : self::storageGroup($postedGroup, $groupIDs);
        if ('' !== $group['error']) {
            $errors['storageGroupID'] = $group['error'];
        }
        if ([] === $errors && [] !== $nodes['ids'] && null !== $group['id']) {
            $errors['storageGroupID'] = self::SITE_SOURCE_BOTH;
        }
        return [
            'storageNodeIDs' => $nodes['ids'],
            'storageGroupID' => $group['id'],
            'errors' => $errors,
        ];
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
     * An address as binary: 4 bytes for IPv4, 16 for IPv6. An IPv4-mapped IPv6
     * address (::ffff:a.b.c.d) is the IPv4 address it wraps, as a dual-stack
     * web server reports it.
     *
     * @param string $ip the text
     *
     * @return string|null null when the text is no address
     */
    public static function addressBinary(string $ip): ?string
    {
        $bin = @inet_pton($ip);
        if (false === $bin) {
            return null;
        }
        if (16 === strlen($bin) && "\0\0\0\0\0\0\0\0\0\0\xff\xff" === substr($bin, 0, 12)) {
            $bin = substr($bin, 12);
        }
        return $bin;
    }
    /**
     * The scope that holds an address, enabled or not.
     *
     * An IPv4 address matches an IPv4 scope. An IPv4-mapped IPv6 address
     * (::ffff:a.b.c.d) is the IPv4 address it wraps, as a dual-stack web
     * server reports it. Any other IPv6 address matches an IPv6 scope, which
     * is a /64 (#2313). Text that is no address is in no scope. A site with no
     * network holds no address, so it is never the answer (#3688).
     *
     * @param string $ip   the client address (REMOTE_ADDR)
     * @param array  $rows scopes: network, prefix
     *
     * @return array|null the first row that holds the address, null for none
     */
    public static function scopeForAddress(string $ip, array $rows): ?array
    {
        $bin = self::addressBinary($ip);
        if (null === $bin) {
            return null;
        }
        if (16 === strlen($bin)) {
            foreach ($rows as $row) {
                $addr = NetworkSettings::ipv6((string)($row['network'] ?? ''));
                if (null !== $addr && self::PREFIX6 === (int)($row['prefix'] ?? 0)
                    && NetworkSettings::head64((string)inet_pton($addr)) === NetworkSettings::head64($bin)
                ) {
                    return $row;
                }
            }
            return null;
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
     * The site storage nodes of a scope.
     *
     * The explicit list when it is not empty. Otherwise the enabled nodes of
     * the scope's storage group, when it names one: a group with no enabled
     * node gives [] and never falls through to the network nodes. Otherwise
     * every node with an address inside the scope network, matched as
     * scopeForAddress() matches a client. Pure: the caller resolves the
     * addresses (nodeAddresses()), and the manager read the group's nodes
     * with the row (storageGroupNodeIDs).
     *
     * @param array $scope scope: network, prefix, family, storageNodeIDs,
     *                     storageGroupID, storageGroupNodeIDs
     * @param array $nodes node id => string[] (the addresses of that node)
     *
     * @return int[] node ids, ascending
     */
    public static function siteNodeIDs(array $scope, array $nodes): array
    {
        $explicit = array_map('intval', (array)($scope['storageNodeIDs'] ?? []));
        if ([] !== $explicit) {
            sort($explicit);
            return $explicit;
        }
        if ((int)($scope['storageGroupID'] ?? 0) > 0) {
            $ids = array_values(
                array_unique(
                    array_map('intval', (array)($scope['storageGroupNodeIDs'] ?? []))
                )
            );
            sort($ids);
            return $ids;
        }
        $ids = [];
        foreach ($nodes as $id => $addresses) {
            foreach ((array)$addresses as $address) {
                if (null !== self::scopeForAddress((string)$address, [$scope])) {
                    $ids[] = (int)$id;
                    break;
                }
            }
        }
        sort($ids);
        return $ids;
    }
    /**
     * Whether a scope names its site nodes: a node list or a storage group.
     *
     * @param array $scope scope: storageNodeIDs, storageGroupID
     *
     * @return bool
     */
    public static function namesNodes(array $scope): bool
    {
        return [] !== (array)($scope['storageNodeIDs'] ?? [])
            || (int)($scope['storageGroupID'] ?? 0) > 0;
    }
    /**
     * Whether the site nodes of a scope need the node addresses (DNS).
     *
     * Only a scope with no explicit list and no storage group matches nodes
     * by the address of their hostname (#2960). No node is inside a network
     * that the scope does not have, so such a scope never needs them (#3688).
     *
     * @param array $scope scope: network, storageNodeIDs, storageGroupID
     *
     * @return bool true when siteNodeIDs() reads the addresses
     */
    public static function needsAddresses(array $scope): bool
    {
        return self::hasNetwork($scope) && !self::namesNodes($scope);
    }
    /**
     * The addresses of a storage node's hostname.
     *
     * An IP literal is its own address. A name is resolved: A records by
     * gethostbynamel(), AAAA records by dns_get_record(). Not pure. The
     * online probe already reaches the node by this name on every boot, so
     * resolving it adds no new dependency class.
     *
     * @param string $hostname the node's ngmHostname
     *
     * @return string[] distinct addresses; [] when the name does not resolve
     */
    public static function nodeAddresses(string $hostname): array
    {
        $hostname = trim($hostname);
        if ('' === $hostname) {
            return [];
        }
        if (false !== @inet_pton($hostname)) {
            return [$hostname];
        }
        $addresses = [];
        $a = @gethostbynamel($hostname);
        foreach (is_array($a) ? $a : [] as $address) {
            $addresses[] = (string)$address;
        }
        $aaaa = @dns_get_record($hostname, DNS_AAAA);
        foreach (is_array($aaaa) ? $aaaa : [] as $record) {
            if (!empty($record['ipv6'])) {
                $addresses[] = (string)$record['ipv6'];
            }
        }
        return array_values(array_unique($addresses));
    }
    /**
     * The addresses of many storage nodes, resolved once per hostname.
     *
     * Memoized for the life of the request, or in a service until
     * forgetAddresses(). Keyed by hostname, so two nodes with one name and two
     * calls resolve that name once. Not pure (DNS).
     *
     * @param array         $nodes   node id => ['address' => ngmHostname,
     *                               ...], the shape
     *                               NetworkScopeManager::storageNodes() answers
     * @param callable|null $resolve hostname => string[]; null is
     *                               nodeAddresses(). The seam lets a test
     *                               count the lookups without DNS. The memo
     *                               is shared across resolvers, so a test
     *                               must use hostnames no earlier call
     *                               resolved.
     * @param bool          $withExtra true adds the 'extra' addresses of each
     *                               row after the resolved ones (#4182). They
     *                               are never in the memo: two nodes can have
     *                               one name.
     *
     * @return array node id => string[], as nodeAddresses() answers
     */
    public static function addressesByNode(
        array $nodes,
        ?callable $resolve = null,
        bool $withExtra = false
    ): array {
        $resolve = $resolve ?? [self::class, 'nodeAddresses'];
        $addresses = [];
        foreach ($nodes as $id => $node) {
            $hostname = (string)($node['address'] ?? '');
            if (!isset(self::$_resolved[$hostname])) {
                self::$_resolved[$hostname] = $resolve($hostname);
            }
            $addresses[$id] = $withExtra
                ? array_merge(self::$_resolved[$hostname], $node['extra'] ?? [])
                : self::$_resolved[$hostname];
        }
        return $addresses;
    }
    /**
     * Forgets the addresses of addressesByNode(). A service calls it before each
     * look for work: it lives for weeks, and a name can fail once or get another
     * address.
     *
     * @return void
     */
    public static function forgetAddresses(): void
    {
        self::$_resolved = [];
    }
    /**
     * The site node ids of the network scope that holds an address.
     *
     * Shared by BootMenuBase::scopeNode() and the snapin node source: the
     * scope's explicit list, or else every node whose address is inside its
     * network (siteNodeIDs()). Reads the scopes from the database.
     *
     * @param string $ip the client's address
     *
     * @return int[] node ids, ascending; empty when no scope holds the
     *               address or its set is empty
     */
    public static function siteNodeIDsForAddress(string $ip): array
    {
        $scope = self::scopeForAddress(
            $ip,
            (new NetworkScopeManager())->all()
        );
        if (null === $scope) {
            return [];
        }
        return self::_siteNodeIDsOf($scope);
    }
    /**
     * The scope a host is pinned to (#2959), else the scope of its address.
     *
     * A pin that names a scope wins, enabled or not: a site-only scope is
     * stored disabled. A pin whose row is gone (a delete race) or a host
     * with no pin falls back to the address. A null or invalid host has no
     * pin, so it is the address result.
     *
     * @param Host|null $Host the host, null when the caller has none
     * @param string    $ip   the client's address
     * @param array     $rows scopes as NetworkScopeManager::all() returns them
     *
     * @return array|null the scope row, null for none
     */
    public static function scopeForHost(?Host $Host, string $ip, array $rows): ?array
    {
        $pin = null !== $Host && $Host->isValid()
            ? (int)$Host->get('siteScopeID')
            : 0;
        if ($pin > 0) {
            foreach ($rows as $row) {
                if ((int)($row['id'] ?? 0) === $pin) {
                    return $row;
                }
            }
        }
        return self::scopeForAddress($ip, $rows);
    }
    /**
     * The site node ids that serve a host (#2959): the set of the scope the
     * host is pinned to, even when that set is empty, else the set of the
     * scope that holds its address (siteNodeIDsForAddress()).
     *
     * @param Host|null $Host the host, null or invalid for the address
     * @param string    $ip   the client's address
     * @param bool      $withExtra true counts the extra addresses of a node
     *                        too (#4182). For unicast imaging only: every
     *                        other caller builds a URL from the primary
     *                        address.
     *
     * @return int[] node ids, ascending
     */
    public static function siteNodeIDsForHost(?Host $Host, string $ip, bool $withExtra = false): array
    {
        $scope = self::scopeForHost(
            $Host,
            $ip,
            (new NetworkScopeManager())->all()
        );
        return null === $scope ? [] : self::_siteNodeIDsOf($scope, $withExtra);
    }
    /**
     * The site node ids of every scope (#3670).
     *
     * A host can be pinned to any scope, also a disabled one, so these are
     * all the nodes that siteNodeIDsForHost() can name.
     *
     * @return int[] node ids, ascending
     */
    public static function allSiteNodeIDs(): array
    {
        $ids = [];
        foreach ((new NetworkScopeManager())->all() as $scope) {
            $ids = array_merge($ids, self::_siteNodeIDsOf($scope));
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }
    /**
     * The site node ids of one scope row.
     *
     * @param array $scope     the scope row
     * @param bool  $withExtra as siteNodeIDsForHost()
     *
     * @return int[] node ids, ascending
     */
    private static function _siteNodeIDsOf(array $scope, bool $withExtra = false): array
    {
        // DNS only when the scope has no explicit list and no storage group:
        // either is the set as it stands, so no name is resolved.
        $addresses = [];
        if (self::needsAddresses($scope)) {
            $addresses = self::addressesByNode(
                (new NetworkScopeManager())->storageNodes(),
                null,
                $withExtra
            );
        }
        return self::siteNodeIDs($scope, $addresses);
    }
    /**
     * The site nodes of the network scope that holds an address, each one a
     * node that can serve content from its own address: a valid record,
     * enabled, with an address, and not this machine (a node on the main
     * server gains nothing over the main server itself).
     *
     * @param string $ip the client's address
     * @param array  $io seams: siteNodeIDs (default
     *                   siteNodeIDsForAddress), node (an id to a StorageNode
     *                   or null), isLocal (an address to a bool, default
     *                   FosTlsPin::isLocalHost)
     *
     * @return StorageNode[] nodes by id, ascending
     */
    public static function siteNodesFor(string $ip, array $io = []): array
    {
        $io += [
            'siteNodeIDs' => [self::class, 'siteNodeIDsForAddress'],
            'node' => function (int $id) {
                $node = new StorageNode($id);
                return $node->isValid() ? $node : null;
            },
            'isLocal' => function (string $host): bool {
                return FosTlsPin::isLocalHost($host);
            },
        ];
        $nodes = [];
        foreach (array_map('intval', $io['siteNodeIDs']($ip)) as $id) {
            $node = $io['node']($id);
            if (null === $node) {
                continue;
            }
            $nodeIP = trim((string)$node->get('ip'));
            if (1 !== (int)$node->get('isEnabled')
                || '' === $nodeIP
                || $io['isLocal']($nodeIP)
            ) {
                continue;
            }
            $nodes[$id] = $node;
        }
        ksort($nodes);
        return $nodes;
    }
    /**
     * siteNodesFor() for a known host (#2959): the nodes of the scope the
     * host is pinned to, else of its address. A siteNodeIDs seam in $io wins.
     *
     * @param Host|null $Host the host, null or invalid for the address
     * @param string    $ip   the client's address
     * @param array     $io   seams, as siteNodesFor()
     *
     * @return StorageNode[] nodes by id, ascending
     */
    public static function siteNodesForHost(?Host $Host, string $ip, array $io = []): array
    {
        $io += [
            'siteNodeIDs' => function (string $ip) use ($Host): array {
                return self::siteNodeIDsForHost($Host, $ip);
            },
        ];
        return self::siteNodesFor($ip, $io);
    }
    /**
     * Whether a site storage node of a scope can serve a storage group.
     *
     * Pure, so the rule itself is unit-tested. The node is eligible when its
     * id is in the group's enabled nodes (a disabled node and a node with
     * Max Clients 0 are not) and the node reports online.
     *
     * @param int   $nodeID         the site node id
     * @param array $enabledNodeIDs the ids in the group's enablednodes
     * @param bool  $online         whether the node item reports online
     *
     * @return bool
     */
    public static function nodeEligible(
        int $nodeID,
        array $enabledNodeIDs,
        bool $online
    ): bool {
        return $nodeID > 0
            && $online
            && in_array($nodeID, array_map('intval', $enabledNodeIDs), true);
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
     * @param array $rows each: id, family (v4 when absent), network, prefix,
     *                    rangeStart, rangeEnd, router, dns, leaseTime,
     *                    interface. An IPv6 row has no router. IPv4 lines
     *                    come first, then IPv6, each ordered by id.
     *
     * @return string the file text, one line each, ending in a line break
     */
    public static function render(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            if ('v6' === (string)($row['family'] ?? 'v4')) {
                $line = self::_renderV6($row);
                if (null !== $line) {
                    // After every v4 line (an id has 9 digits at the most),
                    // then by id.
                    $lines[] = [10000000000 + (int)$row['id'], $line];
                }
                continue;
            }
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
     * The line of an IPv6 scope, or null when a field fails its contract.
     *
     * @param array $row id, network, prefix, rangeStart, rangeEnd, dns,
     *                   leaseTime, interface
     *
     * @return string|null
     */
    private static function _renderV6(array $row): ?string
    {
        $id = (string)($row['id'] ?? '');
        $network = (string)($row['network'] ?? '');
        $start = (string)($row['rangeStart'] ?? '');
        $end = (string)($row['rangeEnd'] ?? '');
        $dns = (string)($row['dns'] ?? '');
        $lease = isset($row['leaseTime']) ? (string)$row['leaseTime'] : '';
        $iface = (string)($row['interface'] ?? '');
        if (1 !== preg_match(self::ID, $id)
            || (string)self::PREFIX6 !== (string)($row['prefix'] ?? '')
            || 1 !== preg_match(self::IPV6, $network)
            || NetworkSettings::ipv6($network) !== $network
            || !NetworkSettings::isNetwork64((string)inet_pton($network))
            || !NetworkSettings::isScopeable6((string)inet_pton($network))
            || 1 !== preg_match(self::IPV6, $start)
            || NetworkSettings::ipv6($start) !== $start
            || 1 !== preg_match(self::IPV6, $end)
            || NetworkSettings::ipv6($end) !== $end
            || ('' !== $dns && (1 !== preg_match(self::DNS6, $dns)
                || self::_dnsList6($dns) !== $dns))
            || ('' !== $lease && (1 !== preg_match(self::LEASE, $lease)
                || (int)$lease < self::LEASE_MIN || (int)$lease > self::LEASE_MAX))
            || ('' !== $iface && 1 !== preg_match(self::INTERFACE, $iface))
        ) {
            return null;
        }
        return 'v6 ' . $id . ' ' . $network . ' ' . self::PREFIX6 . ' ' . $start
            . ' ' . $end . ' ' . ('' === $dns ? '-' : $dns)
            . ' ' . ('' === $lease ? '-' : $lease)
            . ' ' . ('' === $iface ? '-' : $iface) . "\n";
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
        return self::_overlapOthers($net, $mask, $others);
    }
    /**
     * The IPv4 overlap rule against the other scopes only. validate() and
     * validateSite() share it, so a site-only scope refuses an overlap in
     * the same way a full scope does.
     *
     * @param int   $net    the network as int
     * @param int   $mask   the mask as int
     * @param array $others the other scopes (network, prefix)
     *
     * @return string|null overlaps, or null
     */
    private static function _overlapOthers(int $net, int $mask, array $others): ?string
    {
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
