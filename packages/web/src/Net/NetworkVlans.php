<?php
/**
 * Validates a VLAN interface change, and writes the text of /opt/fog/.fogvlans.
 *
 * PHP version 7.4+
 *
 * @category NetworkVlans
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates a VLAN interface change, and writes the text of /opt/fog/.fogvlans.
 *
 * FOG makes 802.1Q VLAN interfaces on this server (#2313): "<parent>.<vid>"
 * with one static IPv4 address. It is additive. FOG never changes the
 * parent's address, routes or link state, and it removes only an interface
 * whose row it made. The page stores a validated row. FOGNetworkServices, a
 * root daemon, validates the row again with this same class and writes the
 * file, which lib/common/apply-vlan.sh reads as DATA. So the threat is the one
 * NetworkScopes names: a value becomes a line of a root-owned file that a root
 * shell script turns into a network configuration. Nothing here sanitizes. A
 * value is accepted whole, in one canonical form, or refused, and render()
 * writes a line only when every field passes the contract pattern.
 *
 * validate() is pure: no database, no file, no clock, no host. The caller
 * passes everything it reads, so every rule is testable without a network:
 * the interfaces of the host (NetworkServices::interfaces()), the DHCP
 * scopes, the VLAN rows, the interface that carries the default route, and the
 * address the request arrived on. The page and the daemon read these in their
 * own way and call the one function.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * @category NetworkVlans
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkVlans
{
    /**
     * The first line of the file.
     *
     * @var string
     */
    const HEADER = '# FOG VLAN interfaces. Written by FOGNetworkServices. Do not edit.';
    /**
     * The most VLAN rows the file holds. The root script reads the same
     * number.
     *
     * @var int
     */
    const MAX_VLANS = 64;
    const VID_MAX = 4094;
    /**
     * The longest parent name. "<parent>.<vid>" must fit the 15 characters of
     * an interface name: 10, a dot, and a VID of 4 digits.
     *
     * @var int
     */
    const PARENT_MAX = 10;
    const PREFIX_MIN = 8;
    const PREFIX_MAX = 30;
    /**
     * The seconds an administrator has to confirm a change: the setting
     * FOG_VLAN_CONFIRM_SECONDS, its bounds, and its default.
     *
     * @var int
     */
    const CONFIRM_DEFAULT = 120;
    const CONFIRM_MIN = 60;
    const CONFIRM_MAX = 600;
    /**
     * The contract patterns of the file's fields.
     *
     * @var string
     */
    const PARENT = '/^[A-Za-z0-9_-]{1,10}$/D';
    const VID = '/^[1-9][0-9]{0,3}$/D';
    const PREFIX = '/^([89]|[12][0-9]|30)$/D';
    /**
     * The states in which a row has finished and its interface is not there.
     *
     * @var array
     */
    const FINISHED = ['rolledback', 'failed', 'removed'];
    /**
     * The name of the interface a row makes.
     *
     * @param string $parent the parent interface
     * @param int    $vid    the VLAN id
     *
     * @return string
     */
    public static function interfaceName(string $parent, int $vid): string
    {
        return $parent . '.' . $vid;
    }
    /**
     * Whether a row is a change that has not finished.
     *
     * One change at a time: a row that is waiting for the daemon, being
     * applied, awaiting the administrator's confirmation, or a confirmed row
     * that a removal was requested for.
     *
     * @param array $row a row: state, action
     *
     * @return bool
     */
    public static function inFlight(array $row): bool
    {
        $state = (string)($row['state'] ?? '');
        if (in_array($state, ['pending', 'applying', 'awaiting', 'removing'], true)) {
            return true;
        }
        return 'confirmed' === $state && 'remove' === (string)($row['action'] ?? '');
    }
    /**
     * The seconds an administrator has to confirm, from the setting.
     *
     * A value that is not a whole number gives the default; a number outside
     * the bounds is held to the nearest bound.
     *
     * @param mixed $value the setting's value
     *
     * @return int CONFIRM_MIN to CONFIRM_MAX
     */
    public static function confirmSeconds($value): int
    {
        $text = is_scalar($value) ? trim((string)$value) : '';
        if (1 !== preg_match('/^[0-9]{1,9}$/D', $text)) {
            return self::CONFIRM_DEFAULT;
        }
        return max(self::CONFIRM_MIN, min(self::CONFIRM_MAX, (int)$text));
    }
    /**
     * Whether a direct DHCP scope may name an interface.
     *
     * A scope may not name a FOG VLAN that is not confirmed: the interface
     * may be gone in a minute. An interface that is no FOG VLAN is not this
     * class's to judge.
     *
     * @param string $interface the interface name the scope names
     * @param array  $vlans     the VLAN rows: parent, vid, state
     *
     * @return string|null 'vlan_unconfirmed', null when the scope may name it
     */
    public static function scopeInterfaceRefusal(string $interface, array $vlans): ?string
    {
        foreach ($vlans as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (self::interfaceName((string)($row['parent'] ?? ''), (int)($row['vid'] ?? 0)) !== $interface) {
                continue;
            }
            // A row rolled back or removed no longer owns the name: an
            // interface of that name now exists outside FOG, if at all. A
            // failed row still does: "failed" means the interface is NOT back
            // to what it was, and the next apply's recover may remove it.
            if (in_array((string)($row['state'] ?? ''), ['rolledback', 'removed'], true)) {
                continue;
            }
            if ('confirmed' !== (string)($row['state'] ?? '')) {
                return 'vlan_unconfirmed';
            }
        }
        return null;
    }
    /**
     * The interfaces that carry an IPv4 default route.
     *
     * Pure: it reads the text of /proc/net/route, the kernel's own IPv4
     * routing table, which holds what `ip -4 route show default` prints. One
     * route a line, fields separated by white space:
     *
     *   Iface  Destination  Gateway  Flags  RefCnt  Use  Metric  Mask ...
     *   eth0   00000000     0100000A 0003   0       0    100     00000000 ...
     *
     * A default route has the destination and the mask both 00000000, and the
     * "up" flag (1) set. The caller reads the file; the text is only parsed
     * here, so no program is run by a root daemon for it.
     *
     * @param string $text the text of /proc/net/route
     *
     * @return array the interface names, each once
     */
    public static function defaultRouteInterfaces(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            $f = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
            if (!is_array($f) || count($f) < 8 || '00000000' !== $f[1] || '00000000' !== $f[7]
                || 1 !== preg_match('/^[0-9A-Fa-f]{1,4}$/D', $f[3]) || 0 === (hexdec($f[3]) & 1)
                || 1 !== preg_match('/^[A-Za-z0-9_.@-]{1,15}$/D', $f[0])
            ) {
                continue;
            }
            if (!in_array($f[0], $out, true)) {
                $out[] = $f[0];
            }
        }
        return $out;
    }
    /**
     * Validates a VLAN change against this server, the rows, and the request.
     *
     * @param string       $action        'add' or 'remove'
     * @param array        $input         parent and vid; address for an add;
     *                                    id, the id of the row that is being
     *                                    validated (the daemon passes it, so
     *                                    the row is not counted among the
     *                                    others). Text or int.
     * @param array        $interfaces    NetworkServices::interfaces()
     * @param array        $scopes        the DHCP scope rows: network, prefix
     * @param array        $vlans         every VLAN row: id, parent, vid,
     *                                    address, state, action
     * @param string|array $defaultRoutes the interface (or interfaces) that
     *                                    carry the default route
     * @param string       $serverAddress the address the request arrived on
     *                                    ($_SERVER['SERVER_ADDR']); '' when
     *                                    there is no request (the daemon)
     * @param array        $vlanDevices   the VLAN devices of the kernel, by
     *                                    name (vlanDevices()); a parent may
     *                                    not be one, whatever its name
     *
     * @return array 'values' => parent, vid (int), address ("a.b.c.d/p" for
     *               an add, the row's for a remove), name; [] when there is an
     *               error. 'errors' => field => code. A field is action,
     *               parent, vid, address, vlans. A code is invalid, exists,
     *               nointerface, parent_too_long, parent_is_vlan,
     *               network_address, broadcast_address, overlaps_local,
     *               overlaps_scope, overlaps_vlan, in_flight, too_many,
     *               not_owned, default_route or request_interface.
     */
    public static function validate(
        string $action,
        array $input,
        array $interfaces,
        array $scopes,
        array $vlans,
        $defaultRoutes,
        string $serverAddress,
        array $vlanDevices = []
    ): array {
        if (!in_array($action, ['add', 'remove'], true)) {
            return ['values' => [], 'errors' => ['action' => 'invalid']];
        }
        $errors = [];
        $parent = self::_text($input, 'parent', $errors);
        $vidText = self::_text($input, 'vid', $errors);
        $self = isset($input['id']) ? (int)$input['id'] : 0;
        // The other rows: the one being validated is not one of them.
        $others = [];
        foreach ($vlans as $row) {
            if (is_array($row) && ($self < 1 || (int)($row['id'] ?? 0) !== $self)) {
                $others[] = $row;
            }
        }
        $vid = null;
        if (!isset($errors['vid'])) {
            if (1 !== preg_match(self::VID, $vidText) || (int)$vidText > self::VID_MAX) {
                $errors['vid'] = 'invalid';
            } else {
                $vid = (int)$vidText;
            }
        }
        if (!isset($errors['parent'])) {
            $code = self::_parentCode($parent, $interfaces, 'add' === $action, $vlanDevices);
            if (null !== $code) {
                $errors['parent'] = $code;
            }
        }
        // A change that is already in flight is the only one: one at a time.
        foreach ($others as $row) {
            if (self::inFlight($row)) {
                $errors['vlans'] = 'in_flight';
                break;
            }
        }
        // A finished row holds no interface, so it does not count.
        $live = 0;
        foreach ($others as $row) {
            if (!in_array((string)($row['state'] ?? ''), self::FINISHED, true)) {
                $live++;
            }
        }
        if ($live >= self::MAX_VLANS && 'add' === $action) {
            $errors['vlans'] = $errors['vlans'] ?? 'too_many';
        }

        $address = '';
        if ('add' === $action) {
            $address = self::_addAddress($input, $interfaces, $scopes, $others, $errors);
            if (null !== $vid && !isset($errors['parent'])
                && self::_exists($parent, $vid, $interfaces, $others)
            ) {
                $errors['vid'] = 'exists';
            }
        } elseif (null !== $vid && !isset($errors['parent']) && !isset($errors['vid'])) {
            $address = self::_removeRow(
                $parent,
                $vid,
                $interfaces,
                $vlans,
                (array)$defaultRoutes,
                $serverAddress,
                $errors
            );
        }
        if ([] !== $errors) {
            return ['values' => [], 'errors' => $errors];
        }
        return [
            'values' => [
                'parent' => $parent,
                'vid' => (int)$vid,
                'address' => $address,
                'name' => self::interfaceName($parent, (int)$vid),
            ],
            'errors' => [],
        ];
    }
    /**
     * The text of a field, with a type check.
     *
     * @param array  $input  the input
     * @param string $key    the field
     * @param array  $errors the errors so far, by reference
     *
     * @return string '' when there is an error
     */
    private static function _text(array $input, string $key, array &$errors): string
    {
        if (!array_key_exists($key, $input) || null === $input[$key]) {
            $errors[$key] = 'missing';
            return '';
        }
        $val = $input[$key];
        if (is_int($val)) {
            $val = (string)$val;
        }
        if (!is_string($val) || strlen($val) > 64) {
            $errors[$key] = 'invalid';
            return '';
        }
        if ('' === $val) {
            $errors[$key] = 'missing';
        }
        return $val;
    }
    /**
     * The rules of the parent interface.
     *
     * @param string $parent     the name
     * @param array  $interfaces NetworkServices::interfaces()
     * @param bool   $mustExist  whether the parent must be an interface of
     *                           this host (an add; a removal needs only the
     *                           row)
     * @param array  $devices    the VLAN devices of the kernel, by name
     *
     * @return string|null the code, null when the name is a legal parent
     */
    private static function _parentCode(
        string $parent,
        array $interfaces,
        bool $mustExist,
        array $devices = []
    ): ?string {
        // A "." or an "@" in the name makes it a VLAN already: no VLAN on a
        // VLAN. Checked before the pattern so the code says why.
        if (false !== strpos($parent, '.') || false !== strpos($parent, '@')
            || in_array($parent, $devices, true)
        ) {
            return 'parent_is_vlan';
        }
        if (1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $parent)) {
            return 'invalid';
        }
        if (strlen($parent) > self::PARENT_MAX) {
            return 'parent_too_long';
        }
        if ($mustExist && null === self::_find($parent, $interfaces)) {
            return 'nointerface';
        }
        return null;
    }
    /**
     * One interface of the host by name.
     *
     * @param string $name       the name
     * @param array  $interfaces NetworkServices::interfaces()
     *
     * @return array|null the entry
     */
    private static function _find(string $name, array $interfaces): ?array
    {
        foreach ($interfaces as $if) {
            if (is_array($if) && (string)($if['name'] ?? '') === $name) {
                return $if;
            }
        }
        return null;
    }
    /**
     * Whether "<parent>.<vid>" is already an interface or a live row.
     *
     * @param string $parent     the parent
     * @param int    $vid        the VLAN id
     * @param array  $interfaces NetworkServices::interfaces()
     * @param array  $others     the other VLAN rows
     *
     * @return bool
     */
    private static function _exists(string $parent, int $vid, array $interfaces, array $others): bool
    {
        $name = self::interfaceName($parent, $vid);
        if (null !== self::_find($name, $interfaces)) {
            return true;
        }
        foreach ($others as $row) {
            if (self::interfaceName((string)($row['parent'] ?? ''), (int)($row['vid'] ?? 0)) === $name
                && !in_array((string)($row['state'] ?? ''), self::FINISHED, true)
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * The address rules of an add.
     *
     * @param array $input      the input
     * @param array $interfaces NetworkServices::interfaces()
     * @param array $scopes     the DHCP scope rows
     * @param array $others     the other VLAN rows
     * @param array $errors     the errors so far, by reference
     *
     * @return string the canonical "a.b.c.d/p", '' when there is an error
     */
    private static function _addAddress(
        array $input,
        array $interfaces,
        array $scopes,
        array $others,
        array &$errors
    ): string {
        $text = self::_text($input, 'address', $errors);
        if (isset($errors['address'])) {
            return '';
        }
        $parsed = self::parseCidr($text);
        if (null === $parsed) {
            $errors['address'] = 'invalid';
            return '';
        }
        list($long, $bits) = $parsed;
        $mask = NetworkScopes::maskOf($bits);
        $net = $long & $mask;
        if ($long === $net) {
            $errors['address'] = 'network_address';
            return '';
        }
        if ($long === ($net | (~$mask & 0xFFFFFFFF))) {
            $errors['address'] = 'broadcast_address';
            return '';
        }
        $code = self::_overlapCode($net, $mask, $interfaces, $scopes, $others, '');
        if (null !== $code) {
            $errors['address'] = $code;
            return '';
        }
        return long2ip($long) . '/' . $bits;
    }
    /**
     * The first overlap of a subnet with what this server has.
     *
     * Every local IPv4 network, then every DHCP scope, then every other VLAN
     * that is or will be there.
     *
     * @param int    $net        the network as int
     * @param int    $mask       the mask as int
     * @param array  $interfaces NetworkServices::interfaces()
     * @param array  $scopes     the DHCP scope rows
     * @param array  $others     the other VLAN rows
     * @param string $own        an interface to leave out of the local and the
     *                           scope check: the one the subnet belongs to
     *                           already, and the scopes served on it ('' for
     *                           none)
     *
     * @return string|null overlaps_local, overlaps_scope or overlaps_vlan;
     *                     null for none
     */
    private static function _overlapCode(
        int $net,
        int $mask,
        array $interfaces,
        array $scopes,
        array $others,
        string $own
    ): ?string {
        foreach ($interfaces as $if) {
            if ('' !== $own && (string)($if['name'] ?? '') === $own) {
                continue;
            }
            foreach ((array)($if['ipv4'] ?? []) as $cidr) {
                $one = self::parseCidr((string)$cidr, true);
                if (self::_cidrOverlaps($net, $mask, $one)) {
                    return 'overlaps_local';
                }
            }
        }
        foreach ($scopes as $scope) {
            // A direct scope served on this VLAN must hold an address in the
            // VLAN's own subnet, so it always overlaps: it is the VLAN's
            // scope, not a collision (#2313).
            if ('' !== $own && (string)($scope['interface'] ?? '') === $own) {
                continue;
            }
            $addr = NetworkSettings::ipv4((string)($scope['network'] ?? ''));
            $sbits = (int)($scope['prefix'] ?? 0);
            if (null === $addr || $sbits < 1 || $sbits > 32) {
                continue;
            }
            $smask = NetworkScopes::maskOf($sbits);
            if (NetworkScopes::overlaps($net, $mask, ip2long($addr) & $smask, $smask)) {
                return 'overlaps_scope';
            }
        }
        foreach ($others as $row) {
            if (in_array((string)($row['state'] ?? ''), self::FINISHED, true)) {
                continue;
            }
            $one = self::parseCidr((string)($row['address'] ?? ''));
            if (self::_cidrOverlaps($net, $mask, $one)) {
                return 'overlaps_vlan';
            }
        }
        return null;
    }
    /**
     * Whether a parsed address/prefix overlaps a network.
     *
     * @param int        $net  the network as int
     * @param int        $mask the mask as int
     * @param array|null $one  parseCidr(): [address as int, prefix]; null for none
     *
     * @return bool
     */
    private static function _cidrOverlaps(int $net, int $mask, ?array $one): bool
    {
        if (null === $one) {
            return false;
        }
        $theirs = NetworkScopes::maskOf($one[1]);
        return NetworkScopes::overlaps($net, $mask, $one[0] & $theirs, $theirs);
    }
    /**
     * Whether a confirmed VLAN may stay, as the root daemon asks it.
     *
     * The daemon writes every confirmed VLAN into the file again, so root
     * checks each one against the server of now: the parent is an interface
     * of this host and no VLAN, and the subnet overlaps no other local
     * network, no DHCP scope and no other VLAN. The interface of the VLAN
     * itself is not "another local network".
     *
     * @param array $row          the row: parent, vid, address
     * @param array $interfaces   NetworkServices::interfaces()
     * @param array $scopes       the DHCP scope rows
     * @param array $others       the other VLAN rows
     * @param array $vlanDevices  the VLAN devices of the kernel, by name
     *
     * @return array field => code; [] when the VLAN may stay
     */
    public static function validateKeep(
        array $row,
        array $interfaces,
        array $scopes,
        array $others,
        array $vlanDevices = []
    ): array {
        $errors = [];
        $parent = (string)($row['parent'] ?? '');
        $vid = (string)($row['vid'] ?? '');
        $code = self::_parentCode($parent, $interfaces, true, $vlanDevices);
        if (null !== $code) {
            $errors['parent'] = $code;
        }
        if (1 !== preg_match(self::VID, $vid) || (int)$vid > self::VID_MAX) {
            $errors['vid'] = 'invalid';
        }
        $parsed = self::parseCidr((string)($row['address'] ?? ''));
        if (null === $parsed) {
            $errors['address'] = 'invalid';
        } elseif (!isset($errors['vid'])) {
            $mask = NetworkScopes::maskOf($parsed[1]);
            $code = self::_overlapCode(
                $parsed[0] & $mask,
                $mask,
                $interfaces,
                $scopes,
                $others,
                self::interfaceName($parent, (int)$vid)
            );
            if (null !== $code) {
                $errors['address'] = $code;
            }
        }
        return $errors;
    }
    /**
     * The VLAN devices of the kernel, from /proc/net/vlan/config.
     *
     * Pure: the caller reads the file. The file says what is a VLAN device
     * whatever its name, which "no '.' in the name" cannot:
     *
     *   VLAN Dev name    | VLAN ID
     *   Name-Type: VLAN_NAME_TYPE_RAW_PLUS_VID_NO_PAD
     *   eth0.30        | 30  | eth0
     *
     * @param string $text the text of the file; '' when there is none
     *
     * @return array the device names
     */
    public static function vlanDevices(string $text): array
    {
        $out = [];
        foreach (explode("\n", $text) as $line) {
            if (1 === preg_match('/^([A-Za-z0-9_.@-]{1,15})\s*\|\s*[0-9]+\s*\|\s*\S+\s*$/D', trim($line), $m)) {
                $out[] = $m[1];
            }
        }
        return $out;
    }
    /**
     * The rules of a removal.
     *
     * @param string $parent        the parent
     * @param int    $vid           the VLAN id
     * @param array  $interfaces    NetworkServices::interfaces()
     * @param array  $vlans         every VLAN row
     * @param array  $defaultRoutes the interfaces of the default routes
     * @param string $serverAddress the address the request arrived on
     * @param array  $errors        the errors so far, by reference
     *
     * @return string the row's address, '' when there is an error
     */
    private static function _removeRow(
        string $parent,
        int $vid,
        array $interfaces,
        array $vlans,
        array $defaultRoutes,
        string $serverAddress,
        array &$errors
    ): string {
        $name = self::interfaceName($parent, $vid);
        $found = null;
        foreach ($vlans as $row) {
            if (is_array($row)
                && self::interfaceName((string)($row['parent'] ?? ''), (int)($row['vid'] ?? 0)) === $name
            ) {
                $found = $row;
                break;
            }
        }
        // FOG removes an interface its own row made, and one that is
        // confirmed. An interface with no row is somebody else's.
        if (null === $found) {
            $errors['vid'] = null === self::_find($name, $interfaces) ? 'notfound' : 'not_owned';
            return '';
        }
        if ('confirmed' !== (string)($found['state'] ?? '')) {
            $errors['vid'] = 'not_owned';
            return '';
        }
        foreach ($defaultRoutes as $route) {
            if ((string)$route === $name) {
                $errors['vid'] = 'default_route';
                return '';
            }
        }
        // The administrator's own request came in on this interface.
        $if = self::_find($name, $interfaces);
        if (null !== $if && '' !== $serverAddress) {
            foreach ((array)($if['ipv4'] ?? []) as $cidr) {
                if (explode('/', (string)$cidr, 2)[0] === $serverAddress) {
                    $errors['vid'] = 'request_interface';
                    return '';
                }
            }
        }
        return (string)($found['address'] ?? '');
    }
    /**
     * Parses "a.b.c.d/p" in its canonical form.
     *
     * @param string $text      the text
     * @param bool   $anyPrefix whether the prefix may be 1 to 32, as an
     *                          address of the host can be; false holds it to
     *                          PREFIX_MIN to PREFIX_MAX
     *
     * @return array|null [address as int, prefix as int], null when it is not
     *                    an address with a prefix
     */
    public static function parseCidr(string $text, bool $anyPrefix = false): ?array
    {
        $parts = explode('/', $text);
        if (2 !== count($parts) || 1 !== preg_match(NetworkScopes::IPV4, $parts[0])
            || 1 !== preg_match('/^[1-9][0-9]?$/D', $parts[1])
        ) {
            return null;
        }
        $bits = (int)$parts[1];
        if ($anyPrefix ? ($bits < 1 || $bits > 32) : ($bits < self::PREFIX_MIN || $bits > self::PREFIX_MAX)) {
            return null;
        }
        // The canonical form has no leading zero; the pattern refuses one.
        return [ip2long($parts[0]), $bits];
    }
    /**
     * The text of /opt/fog/.fogvlans.
     *
     * Pure. The file says what apply-vlan.sh does and to which rows:
     *
     *   op apply|confirm|recover
     *   timeout <seconds>   (apply only)
     *   vlan add|keep|remove <parent> <vid> <address/prefix>
     *
     * "add" and "remove" name the row that changes; "keep" names a confirmed
     * row that stays, which the netplan file lists whole. A row that fails
     * the contract is left out, which is the second wall behind validate().
     * The bytes are the same for the same input. "recover" undoes a change
     * whose rollback timer did not survive (a reboot before the deadline);
     * it carries no rows.
     *
     * @param string $op      'apply', 'confirm' or 'recover'
     * @param int    $timeout the seconds the platform waits; 0 for a confirm
     *                        or a recover
     * @param array  $rows    each: verb, parent, vid, address
     *
     * @return string the file text, ending in a line break
     */
    public static function render(string $op, int $timeout, array $rows): string
    {
        $text = self::HEADER . "\n";
        $op = in_array($op, ['confirm', 'recover'], true) ? $op : 'apply';
        $text .= 'op ' . $op . "\n";
        if ('recover' === $op) {
            return $text;
        }
        if ('confirm' !== $op) {
            $text .= 'timeout ' . max(self::CONFIRM_MIN, min(self::CONFIRM_MAX, $timeout)) . "\n";
        }
        $n = 0;
        foreach ($rows as $row) {
            $verb = (string)($row['verb'] ?? '');
            $parent = (string)($row['parent'] ?? '');
            $vid = (string)($row['vid'] ?? '');
            $address = (string)($row['address'] ?? '');
            $cidr = self::parseCidr($address);
            if (!in_array($verb, ['add', 'keep', 'remove'], true)
                || 1 !== preg_match(self::PARENT, $parent)
                || 1 !== preg_match(self::VID, $vid) || (int)$vid > self::VID_MAX
                || null === $cidr || long2ip($cidr[0]) . '/' . $cidr[1] !== $address
                || $n >= self::MAX_VLANS
            ) {
                continue;
            }
            $n++;
            $text .= 'vlan ' . $verb . ' ' . $parent . ' ' . $vid . ' ' . $address . "\n";
        }
        return $text;
    }
}
