<?php
/**
 * Validates the DHCP, DNS and router advertisement values an administrator
 * edits on Network -> Settings.
 *
 * PHP version 7.4+
 *
 * @category NetworkSettings
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates the DHCP, DNS and router advertisement values an administrator
 * edits on Network -> Settings.
 *
 * THE THREAT. A validated value is stored as a request. FOGNetworkServices, a
 * root daemon, validates it again, writes it into a file the installer parses,
 * and the installer puts it into a dnsmasq, Kea or ISC configuration. A
 * dnsmasq line such as "dhcp-script=" runs a program as root, so one line
 * break in one value is a root command. Nothing here sanitizes. A value is
 * accepted whole, in one canonical form, or refused.
 *
 * Three layers, in this order, and each one alone stops a break-out:
 *  1. Every value is plain ASCII from one small set, [0-9A-Za-z.:,-], and at
 *     most MAX_LENGTH long. No line break, no space, no quote, no backtick,
 *     no dollar sign, no semicolon, no equals sign, no backslash, no NUL, no
 *     byte above 0x7f. The set is the union of what the types below need.
 *  2. A type check, narrower for each field. Every pattern ends in /D: without
 *     it "$" also matches before a final line break, which is how a check on a
 *     single line lets "192.0.2.1\n" through.
 *  3. The value that is stored is rebuilt from the parsed value (the
 *     canonical text of an address), not copied from the input.
 *
 * validate() is pure: no database, no file, no clock. The daemon calls the
 * same function on the stored request, so the two checks cannot differ.
 *
 * The installer's own rules are the floor. The web must not accept what the
 * installer refuses: validip6() and validhostname() in lib/common/functions.sh,
 * and the cross-checks in bin/installfog.sh. The web is stricter in places
 * (an IPv4 address has no leading zero, an IPv6 address has no embedded IPv4),
 * which is allowed.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * @category NetworkSettings
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkSettings
{
    /**
     * Every editable key and its type.
     *
     * @var array
     */
    const FIELDS = [
        'DHCP_range_start' => 'ipv4',
        'DHCP_range_end' => 'ipv4',
        'DHCP_router' => 'ipv4',
        'DHCP_dns_server_ip' => 'ipv4list',
        'DHCP_lease_time' => 'seconds',
        'DHCP_ntp_servers' => 'ipv4list',
        'DHCP_domain_search' => 'domainlist',
        'DHCP6_range_start' => 'ipv6',
        'DHCP6_range_end' => 'ipv6',
        'DHCP6_dns' => 'ipv6list',
        'DHCP6_stateless' => 'yesno',
        'DHCP6_ra' => 'ra',
        'DHCP6_slaac' => 'yesno',
        'DHCP6_boot_only' => 'yesno',
        'DHCP_dnsmasq_dns' => 'yesno',
        'DHCP_dnsmasq_domain' => 'domain',
    ];
    /**
     * The keys each DHCP engine can use. A key not listed for the engine is
     * refused when it is submitted: the engine has nothing to do with it.
     *
     * @var array
     */
    const ENGINES = [
        'dnsmasq' => [
            'DHCP_range_start',
            'DHCP_range_end',
            'DHCP_router',
            'DHCP_dns_server_ip',
            'DHCP_lease_time',
            'DHCP_ntp_servers',
            'DHCP_domain_search',
            'DHCP6_range_start',
            'DHCP6_range_end',
            'DHCP6_dns',
            'DHCP6_stateless',
            'DHCP6_ra',
            'DHCP6_slaac',
            'DHCP6_boot_only',
            'DHCP_dnsmasq_dns',
            'DHCP_dnsmasq_domain',
        ],
        'kea' => [
            'DHCP_range_start',
            'DHCP_range_end',
            'DHCP_router',
            'DHCP_dns_server_ip',
            'DHCP_lease_time',
            'DHCP_ntp_servers',
            'DHCP_domain_search',
            'DHCP6_range_start',
            'DHCP6_range_end',
            'DHCP6_dns',
            'DHCP6_boot_only',
        ],
        'isc' => [
            'DHCP_range_start',
            'DHCP_range_end',
            'DHCP_router',
            'DHCP_dns_server_ip',
            'DHCP_lease_time',
            'DHCP_ntp_servers',
            'DHCP_domain_search',
        ],
    ];
    /**
     * The allowed values of each enumerated type, in the order the form lists
     * them. A yes/no key is "yes" or "" (off): the installer tests these keys
     * with -n and "== yes" and writes "" for off, so "no" would read as on
     * (bin/installfog.sh, DHCP6_stateless and DHCP_dnsmasq_dns).
     *
     * @var array
     */
    const ENUMS = [
        'yesno' => ['yes', ''],
        'ra' => ['', 'prefix', 'router'],
    ];
    /**
     * The keys where the installer writes a comment ("#   No router address
     * added") when the administrator declines the question. The comment stops
     * the installer asking again, so a save keeps it when the field is empty.
     *
     * @var array
     */
    const PLACEHOLDER_KEYS = ['DHCP_router', 'DHCP_dns_server_ip'];
    /**
     * Shown on the page and never editable: change them with the installer.
     *
     * @var array
     */
    const READ_ONLY = ['DHCP_enabled', 'DHCP_engine', 'NET_interface'];
    /**
     * The keys of the IPv4 pool, router, DNS, lease time, NTP servers and
     * search domains. proxyDHCP hands out no addresses and has none of these
     * to set (_offerDhcpRefresh in lib/common/functions.sh). Only editableKeys()
     * reads this list: the checks between two fields test editableKeys().
     *
     * @var array
     */
    const V4_KEYS = [
        'DHCP_range_start',
        'DHCP_range_end',
        'DHCP_router',
        'DHCP_dns_server_ip',
        'DHCP_lease_time',
        'DHCP_ntp_servers',
        'DHCP_domain_search',
    ];
    /**
     * The longest value of any key. The longest legal value is a domain at
     * 253 characters; a list of IPv6 addresses is the next longest.
     *
     * @var int
     */
    const MAX_LENGTH = 512;
    /**
     * The longest domain name, in characters (RFC 1035).
     *
     * @var int
     */
    const MAX_DOMAIN = 253;
    /**
     * Why nothing is editable on this server.
     *
     * @param array $config the installer's network settings (config())
     *
     * @return string dhcp_not_managed, engine_unknown, or '' when the keys of
     *                the engine are editable
     */
    public static function unavailable(array $config): string
    {
        if ('yes' !== (string)($config['DHCP_enabled'] ?? '')) {
            return 'dhcp_not_managed';
        }
        $engine = strtolower((string)($config['DHCP_engine'] ?? ''));
        return isset(self::ENGINES[$engine]) ? '' : 'engine_unknown';
    }
    /**
     * The keys an administrator may edit on this server.
     *
     * @param array $config the installer's network settings (config())
     *
     * @return array the keys, in FIELDS order; [] when FOG does not manage
     *               DHCP here or the engine is not one FOG knows
     */
    public static function editableKeys(array $config): array
    {
        if ('' !== self::unavailable($config)) {
            return [];
        }
        $engine = strtolower((string)($config['DHCP_engine'] ?? ''));
        $keys = self::ENGINES[$engine];
        if ('dnsmasq' === $engine && 'yes' === (string)($config['DHCP_proxy'] ?? '')) {
            $keys = array_values(array_diff($keys, self::V4_KEYS));
        }
        return $keys;
    }
    /**
     * The current value of each editable key, as the form shows it.
     *
     * The installer writes a router or DNS it was told to skip as a comment
     * ("#   No router address added"), so a value that starts with a "#" is
     * shown as empty. A yes/no key is "yes" or "" (off), as the installer
     * stores it. Nothing else is validated: a value that is not valid shows as
     * it is, so the administrator sees it.
     *
     * @param array $config the installer's network settings
     *
     * @return array key => text, for editableKeys() only
     */
    public static function currentValues(array $config): array
    {
        $out = [];
        foreach (self::editableKeys($config) as $key) {
            $text = trim((string)($config[$key] ?? ''));
            if ('' !== $text && '#' === $text[0]) {
                $text = '';
            }
            if ('yesno' === self::FIELDS[$key]) {
                $text = 'yes' === $text ? 'yes' : '';
            }
            $out[$key] = $text;
        }
        return $out;
    }
    /**
     * Validates one submission against this server.
     *
     * Every editable key must be present: a missing key is an error, not a
     * default, so a form that lost a field cannot clear a setting. A key that
     * is not editable on this engine, and a key nobody defined, is an error.
     *
     * @param array $input      key => submitted text
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array 'values' => key => canonical text, for editableKeys()
     *               only, and [] when there is an error; 'errors' => key =>
     *               code. A code is one of: dhcp_not_managed, engine_unknown,
     *               not_editable, unknown_key, missing, invalid, too_long,
     *               bad_chars, required, range_order, outside_subnet,
     *               subnet_unknown, v6_range_pair, stateless_and_range,
     *               ra_needs_pool, domain_needs_dns, slaac_needs_pool,
     *               slaac_needs_ra, slaac_and_stateless, boot_only_needs_pool,
     *               boot_only_and_stateless, boot_only_needs_slaac.
     */
    public static function validate(
        array $input,
        array $config,
        array $interfaces
    ): array {
        $errors = [];
        $why = self::unavailable($config);
        if ('dhcp_not_managed' === $why) {
            return ['values' => [], 'errors' => ['DHCP_enabled' => $why]];
        }
        if ('' !== $why) {
            return ['values' => [], 'errors' => ['DHCP_engine' => $why]];
        }
        $editable = self::editableKeys($config);

        // A submitted key the engine does not use, or nobody defined. The key
        // is hostile text, so an odd one is reported under '*'.
        foreach (array_keys($input) as $key) {
            if (in_array($key, $editable, true)) {
                continue;
            }
            $name = is_string($key) && 1 === preg_match('/^[A-Za-z0-9_]{1,64}$/D', $key)
                ? $key
                : '*';
            $known = isset(self::FIELDS[$key]) || in_array($key, self::READ_ONLY, true);
            $errors[$name] = $known ? 'not_editable' : 'unknown_key';
        }

        $values = [];
        $placeholder = [];
        foreach ($editable as $key) {
            if (!array_key_exists($key, $input)) {
                $errors[$key] = 'missing';
                continue;
            }
            if (!is_string($input[$key])) {
                $errors[$key] = 'invalid';
                continue;
            }
            $one = self::_clean(self::FIELDS[$key], $input[$key]);
            if (null !== $one[1]) {
                $errors[$key] = $one[1];
                continue;
            }
            // The installer's placeholder comment is kept when the field is
            // empty. It never comes from the input: _clean() refuses a "#".
            $now = trim((string)($config[$key] ?? ''));
            if ('' === $one[0] && in_array($key, self::PLACEHOLDER_KEYS, true)
                && '' !== $now && '#' === $now[0]
            ) {
                $one[0] = $now;
                $placeholder[$key] = true;
            }
            $values[$key] = $one[0];
        }

        // The rules between two fields. A rule runs only on values that
        // passed their own check, so one bad value shows one message.
        $get = function ($key) use ($values) {
            return $values[$key] ?? '';
        };
        // By reference: a rule below adds an error, and a later rule must see it.
        $ok = function ($key) use (&$values, &$errors) {
            return isset($values[$key]) && !isset($errors[$key]);
        };

        // IPv4 pool, router. The installer fills in an empty pool from the
        // subnet, but a request that carries no pool has nothing to apply.
        if (in_array('DHCP_range_start', $editable, true)) {
            foreach (['DHCP_range_start', 'DHCP_range_end'] as $key) {
                if ($ok($key) && '' === $get($key)) {
                    $errors[$key] = 'required';
                }
            }
            if ($ok('DHCP_range_start') && $ok('DHCP_range_end')
                && ip2long($get('DHCP_range_start')) > ip2long($get('DHCP_range_end'))
            ) {
                $errors['DHCP_range_end'] = 'range_order';
            }
            $subnets = self::_subnets($config, $interfaces);
            foreach (['DHCP_range_start', 'DHCP_range_end', 'DHCP_router'] as $key) {
                if (!$ok($key) || '' === $get($key) || isset($errors[$key])
                    || isset($placeholder[$key])
                ) {
                    continue;
                }
                if ([] === $subnets) {
                    $errors[$key] = 'subnet_unknown';
                } elseif (!self::_inAny($get($key), $subnets)) {
                    $errors[$key] = 'outside_subnet';
                }
            }
        }

        // IPv6 pool: both ends or neither (--dhcp6-range takes START,END).
        $v6 = false;
        if (in_array('DHCP6_range_start', $editable, true)) {
            $s = $get('DHCP6_range_start');
            $e = $get('DHCP6_range_end');
            if ($ok('DHCP6_range_start') && $ok('DHCP6_range_end')) {
                if ('' === $s && '' !== $e) {
                    $errors['DHCP6_range_start'] = 'v6_range_pair';
                } elseif ('' !== $s && '' === $e) {
                    $errors['DHCP6_range_end'] = 'v6_range_pair';
                } elseif ('' !== $s && strcmp((string)inet_pton($s), (string)inet_pton($e)) > 0) {
                    $errors['DHCP6_range_end'] = 'range_order';
                }
                $v6 = '' !== $s && '' !== $e;
            }
            // The installer refuses a pool unless the /64 of its start holds
            // an IPv6 address of the server ("no IPv6 address in the /64").
            // The whole pool must sit in that one /64 (dnsmasq and Kea
            // serve one /64).
            if ($v6 && !isset($errors['DHCP6_range_start'])
                && !isset($errors['DHCP6_range_end'])
            ) {
                $nets = self::_subnets6($config, $interfaces);
                $first = substr((string)inet_pton($s), 0, 8);
                if ([] === $nets) {
                    $errors['DHCP6_range_start'] = 'subnet_unknown';
                    $errors['DHCP6_range_end'] = 'subnet_unknown';
                } else {
                    if (!in_array($first, $nets, true)) {
                        $errors['DHCP6_range_start'] = 'outside_subnet';
                    }
                    $last = substr((string)inet_pton($e), 0, 8);
                    if ($last !== $first || !in_array($last, $nets, true)) {
                        $errors['DHCP6_range_end'] = 'outside_subnet';
                    }
                }
            }
        }
        $stateless = 'yes' === $get('DHCP6_stateless');
        // A pool and stateless are two answers to one question
        // (bin/installfog.sh, "--dhcp6-stateless and --dhcp6-range cannot be
        // used together").
        if ($stateless && $v6 && $ok('DHCP6_stateless')) {
            $errors['DHCP6_stateless'] = 'stateless_and_range';
        }
        // Router advertisements need something to advertise
        // (bin/installfog.sh, "--dhcp6-ra requires --dhcp6-range or
        // --dhcp6-stateless"). Only dnsmasq has the key, so the engine is met.
        if ($ok('DHCP6_ra') && '' !== $get('DHCP6_ra') && !$v6 && !$stateless) {
            $errors['DHCP6_ra'] = 'ra_needs_pool';
        }
        // SLAAC adds the A flag to the router advertisement of a stateful
        // pool (bin/installfog.sh, --dhcp6-slaac). It needs a pool, a router
        // advertisement, and no stateless DHCPv6. Only dnsmasq has the key, so
        // the engine is met. A rule runs only when the keys it reads passed
        // their own check.
        if ($ok('DHCP6_slaac') && 'yes' === $get('DHCP6_slaac')) {
            $rangeBad = isset($errors['DHCP6_range_start'])
                || isset($errors['DHCP6_range_end']);
            if ($stateless && $ok('DHCP6_stateless')) {
                $errors['DHCP6_slaac'] = 'slaac_and_stateless';
            } elseif (!$rangeBad) {
                // A bad range has its own error, so the rules on the range
                // and on RA say nothing more about slaac.
                if (!$v6) {
                    $errors['DHCP6_slaac'] = 'slaac_needs_pool';
                } elseif ('' === $get('DHCP6_ra') && !isset($errors['DHCP6_ra'])) {
                    $errors['DHCP6_slaac'] = 'slaac_needs_ra';
                }
            }
        }
        // Boot-only addresses (--dhcp6-boot-only) give the stateful pool to
        // iPXE and UEFI PXE clients only, so it needs a pool and no stateless
        // DHCPv6. Only dnsmasq and Kea have the key, so the engine is met. On
        // dnsmasq with router advertisements on, the other clients need the A
        // flag (SLAAC), or FOG's own RA (M without A) leaves them no address.
        // On Kea, or with RA off, the router sends the flags and nothing here
        // can check it. A rule runs only when the keys it reads passed their
        // own check.
        if ($ok('DHCP6_boot_only') && 'yes' === $get('DHCP6_boot_only')) {
            $rangeBad = isset($errors['DHCP6_range_start'])
                || isset($errors['DHCP6_range_end']);
            if ($stateless && $ok('DHCP6_stateless')) {
                $errors['DHCP6_boot_only'] = 'boot_only_and_stateless';
            } elseif (!$rangeBad && !$stateless) {
                // Stateless with a pool already has its own error above.
                if (!$v6) {
                    $errors['DHCP6_boot_only'] = 'boot_only_needs_pool';
                } elseif ('dnsmasq' === strtolower((string)($config['DHCP_engine'] ?? ''))
                    && $ok('DHCP6_ra') && '' !== $get('DHCP6_ra')
                    && $ok('DHCP6_slaac') && 'yes' !== $get('DHCP6_slaac')
                ) {
                    $errors['DHCP6_boot_only'] = 'boot_only_needs_slaac';
                }
            }
        }
        // The local domain lives in fog-dnsmasq's DNS (bin/installfog.sh,
        // "--dnsmasq-domain requires --dnsmasq-dns").
        if ($ok('DHCP_dnsmasq_domain') && '' !== $get('DHCP_dnsmasq_domain')
            && 'yes' !== $get('DHCP_dnsmasq_dns')
        ) {
            $errors['DHCP_dnsmasq_domain'] = 'domain_needs_dns';
        }

        return [
            'values' => [] === $errors ? $values : [],
            'errors' => $errors,
        ];
    }
    /**
     * Checks one value and returns its canonical form.
     *
     * @param string $type the FIELDS type
     * @param string $raw  the submitted text, untouched: no trim
     *
     * @return array [canonical text, error code or null]
     */
    private static function _clean(string $type, string $raw): array
    {
        if (strlen($raw) > self::MAX_LENGTH) {
            return ['', 'too_long'];
        }
        if (1 !== preg_match('/^[0-9A-Za-z.:,-]*$/D', $raw)) {
            return ['', 'bad_chars'];
        }
        switch ($type) {
            case 'ipv4':
                if ('' === $raw) {
                    return ['', null];
                }
                $ip = self::_ipv4($raw);
                return null === $ip ? ['', 'invalid'] : [$ip, null];
            case 'ipv4list':
                if ('' === $raw) {
                    return ['', null];
                }
                // One to four addresses (the installer's _ip4ListValid).
                $out = self::_list($raw, 4, function ($one) {
                    return self::_ipv4($one);
                });
                return null === $out ? ['', 'invalid'] : [$out, null];
            case 'domainlist':
                if ('' === $raw) {
                    return ['', null];
                }
                // One to six domains, each as 'domain' (the installer's
                // _domainListValid).
                $out = self::_list($raw, 6, function ($one) {
                    $dom = self::_clean('domain', $one);
                    return null === $dom[1] && '' !== $dom[0] ? $dom[0] : null;
                });
                return null === $out ? ['', 'invalid'] : [$out, null];
            case 'seconds':
                if ('' === $raw) {
                    return ['', null];
                }
                // A lease time: 300 to 2592000 (30 days), decimal digits, no
                // sign and no leading zero (the installer's _leaseTimeValid).
                return 1 === preg_match('/^[1-9][0-9]{2,6}$/D', $raw)
                    && (int)$raw >= 300 && (int)$raw <= 2592000
                    ? [$raw, null]
                    : ['', 'invalid'];
            case 'ipv6':
                if ('' === $raw) {
                    return ['', null];
                }
                $ip = self::_ipv6($raw);
                return null === $ip ? ['', 'invalid'] : [$ip, null];
            case 'ipv6list':
                if ('' === $raw) {
                    return ['', null];
                }
                // No empty entry: "a,,b", ",a" and "a," are all refused, as
                // --dhcp6-dns refuses them.
                $out = [];
                foreach (explode(',', $raw) as $one) {
                    $ip = self::_ipv6($one);
                    if (null === $ip) {
                        return ['', 'invalid'];
                    }
                    $out[] = $ip;
                }
                return [implode(',', $out), null];
            case 'yesno':
            case 'ra':
                return in_array($raw, self::ENUMS[$type], true)
                    ? [$raw, null]
                    : ['', 'invalid'];
            case 'domain':
                $raw = strtolower($raw);
                if ('' === $raw) {
                    return ['', null];
                }
                if (strlen($raw) > self::MAX_DOMAIN) {
                    return ['', 'too_long'];
                }
                // validhostname() in lib/common/functions.sh. The web is also
                // stricter on one point: the last label is not all digits
                // (RFC 3696), so "192.0.2.1" is an address and not a domain.
                return 1 === preg_match(
                    '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?'
                    . '(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D',
                    $raw
                ) && 1 !== preg_match('/(^|\.)[0-9]+$/D', $raw)
                    ? [$raw, null]
                    : ['', 'invalid'];
        }
        return ['', 'invalid'];
    }
    /**
     * A comma separated list of 1 to $max items, each canonical form unique.
     *
     * Refuses a leading, trailing or doubled comma (an empty item), an item
     * the check refuses, a repeat, and more than $max items.
     *
     * @param string   $raw  the list text
     * @param int      $max  the most items
     * @param callable $item takes one item, returns its canonical text or null
     *
     * @return string|null the canonical list, null when it is not valid
     */
    private static function _list(string $raw, int $max, callable $item): ?string
    {
        $items = explode(',', $raw);
        if (count($items) > $max) {
            return null;
        }
        $out = [];
        foreach ($items as $one) {
            $canon = '' === $one ? null : $item($one);
            if (null === $canon || in_array($canon, $out, true)) {
                return null;
            }
            $out[] = $canon;
        }
        return implode(',', $out);
    }
    /**
     * One IPv4 address in its only accepted form: four decimal numbers, no
     * leading zero, no space.
     *
     * @param string $text the text
     *
     * @return string|null the address, null when it is not one
     */
    private static function _ipv4(string $text): ?string
    {
        if (false === filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }
        $long = ip2long($text);
        if (false === $long || long2ip($long) !== $text) {
            return null;
        }
        return $text;
    }
    /**
     * One IPv6 address, as its canonical text.
     *
     * Hex groups and colons only: no zone id, no brackets, no embedded IPv4,
     * which is validip6()'s rule. An address whose canonical form carries a
     * dot (an IPv4-mapped address) is refused for the same reason.
     *
     * @param string $text the text
     *
     * @return string|null the canonical address, null when it is not one
     */
    private static function _ipv6(string $text): ?string
    {
        if (1 !== preg_match('/^[0-9A-Fa-f:]+$/D', $text)
            || false === filter_var($text, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
        ) {
            return null;
        }
        $bin = @inet_pton($text);
        if (false === $bin) {
            return null;
        }
        $canon = inet_ntop($bin);
        if (false === $canon || false !== strpos($canon, '.')) {
            return null;
        }
        return $canon;
    }
    /**
     * The IPv4 subnets the pool and the router may sit in.
     *
     * The installer declares its DHCP subnet from NET_fog_server_ip and
     * NET_subnet_mask, not from the interface's live prefix, which can
     * differ. So when both are valid, that one subnet is the answer.
     * Otherwise, those of the FOG interface (NET_interface): only the one that
     * holds the server address when exactly one does.
     *
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array each [network as int, mask as int]; [] when there is none
     */
    private static function _subnets(array $config, array $interfaces): array
    {
        $server = self::_ipv4((string)($config['NET_fog_server_ip'] ?? ''));
        $netmask = self::_ipv4((string)($config['NET_subnet_mask'] ?? ''));
        if (null !== $server && null !== $netmask) {
            $m = ip2long($netmask);
            // A real netmask: contiguous ones, then zeros, and not 0.0.0.0.
            $inv = ~$m & 0xFFFFFFFF;
            if (0 !== $m && 0 === (($inv + 1) & $inv)) {
                return [[ip2long($server) & $m, $m]];
            }
        }
        $found = [];
        foreach (self::_fogInterfaceAddrs($config, $interfaces, 'ipv4') as $cidr) {
            $parts = explode('/', $cidr, 2);
            if (2 !== count($parts) || !ctype_digit($parts[1])) {
                continue;
            }
            $addr = self::_ipv4($parts[0]);
            $bits = (int)$parts[1];
            if (null === $addr || $bits < 1 || $bits > 32) {
                continue;
            }
            $mask = (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            $found[] = [ip2long($addr) & $mask, $mask];
        }
        if (null !== $server) {
            $mine = [];
            foreach ($found as $net) {
                if ((ip2long($server) & $net[1]) === $net[0]) {
                    $mine[] = $net;
                }
            }
            if (1 === count($mine)) {
                return $mine;
            }
        }
        return $found;
    }
    /**
     * The /64 networks of the IPv6 addresses of the FOG interface.
     *
     * Link-local addresses are left out: the installer counts global
     * addresses only. The prefix length of an address is not read, because
     * the installer matches the /64 of the address whatever its length.
     *
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array each the first 8 bytes of an address, as binary; [] when
     *               there is none
     */
    private static function _subnets6(array $config, array $interfaces): array
    {
        $found = [];
        foreach (self::_fogInterfaceAddrs($config, $interfaces, 'ipv6') as $cidr) {
            $addr = self::_ipv6(explode('/', $cidr, 2)[0]);
            if (null === $addr) {
                continue;
            }
            $bin = (string)inet_pton($addr);
            if (self::isLinkLocal6($bin)) {
                continue;
            }
            $found[] = self::head64($bin);
        }
        return $found;
    }
    /**
     * The addresses of one family on the FOG interface (NET_interface).
     *
     * @param array  $config     the installer's network settings
     * @param array  $interfaces NetworkServices::interfaces()
     * @param string $family     'ipv4' or 'ipv6'
     *
     * @return array each an address/prefix string; [] when there is none
     */
    private static function _fogInterfaceAddrs(
        array $config,
        array $interfaces,
        string $family
    ): array {
        $name = (string)($config['NET_interface'] ?? '');
        if ('' === $name) {
            return [];
        }
        $out = [];
        foreach ($interfaces as $if) {
            if (!is_array($if) || (string)($if['name'] ?? '') !== $name) {
                continue;
            }
            foreach ((array)($if[$family] ?? []) as $cidr) {
                $out[] = (string)$cidr;
            }
        }
        return $out;
    }
    /**
     * Whether an address is inside one of the subnets.
     *
     * @param string $ip      a canonical IPv4 address
     * @param array  $subnets _subnets()
     *
     * @return bool
     */
    private static function _inAny(string $ip, array $subnets): bool
    {
        $long = ip2long($ip);
        foreach ($subnets as $net) {
            if (($long & $net[1]) === $net[0]) {
                return true;
            }
        }
        return false;
    }
    /**
     * The public doors of the checks above, for NetworkReservations: an
     * address is checked by the same rules as the settings. Each takes the
     * arguments and gives the answer of its private twin.
     *
     * @param string $text the text
     *
     * @return string|null the address, null when it is not one
     */
    public static function ipv4(string $text): ?string
    {
        return self::_ipv4($text);
    }
    /**
     * @param string $text the text
     *
     * @return string|null the canonical address, null when it is not one
     */
    public static function ipv6(string $text): ?string
    {
        return self::_ipv6($text);
    }
    /**
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array each [network as int, mask as int]; [] when there is none
     */
    public static function subnets(array $config, array $interfaces): array
    {
        return self::_subnets($config, $interfaces);
    }
    /**
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array each the first 8 bytes of a global IPv6 address of the
     *               FOG interface, as binary; [] when there is none
     */
    public static function subnets6(array $config, array $interfaces): array
    {
        return self::_subnets6($config, $interfaces);
    }
    /**
     * @param string $ip      a canonical IPv4 address
     * @param array  $subnets subnets()
     *
     * @return bool
     */
    public static function inAny(string $ip, array $subnets): bool
    {
        return self::_inAny($ip, $subnets);
    }
    /**
     * The /64 of an IPv6 address: its first 8 bytes.
     *
     * @param string $bin an address as 16 bytes of binary
     *
     * @return string 8 bytes of binary
     */
    public static function head64(string $bin): string
    {
        return substr($bin, 0, 8);
    }
    /**
     * Whether an IPv6 address has all its host bits (the last 64) zero, so
     * that it names a /64.
     *
     * @param string $bin an address as 16 bytes of binary
     *
     * @return bool
     */
    public static function isNetwork64(string $bin): bool
    {
        return "\0\0\0\0\0\0\0\0" === substr($bin, 8);
    }
    /**
     * Whether an IPv6 address is link-local, fe80::/10.
     *
     * @param string $bin an address as 16 bytes of binary
     *
     * @return bool
     */
    public static function isLinkLocal6(string $bin): bool
    {
        return 16 === strlen($bin) && "\xfe" === $bin[0] && 0x80 === (ord($bin[1]) & 0xc0);
    }
    /**
     * Whether an IPv6 address can be the network of a DHCP scope: global
     * unicast, 2000::/3, or unique local, fc00::/7. The unspecified address,
     * loopback, link-local and multicast are not.
     *
     * @param string $bin an address as 16 bytes of binary
     *
     * @return bool
     */
    public static function isScopeable6(string $bin): bool
    {
        return 16 === strlen($bin)
            && (0x20 === (ord($bin[0]) & 0xe0) || 0xfc === (ord($bin[0]) & 0xfe));
    }
    /**
     * The addresses of one interface that are inside a /64.
     *
     * @param array  $if   one NetworkServices::interfaces() entry
     * @param string $head the /64 as binary (the first 8 bytes count)
     *
     * @return array each an address as 16 bytes of binary
     */
    public static function addressesIn64(array $if, string $head): array
    {
        $found = [];
        foreach ((array)($if['ipv6'] ?? []) as $cidr) {
            $addr = self::_ipv6(explode('/', (string)$cidr, 2)[0]);
            if (null !== $addr && self::head64((string)inet_pton($addr)) === self::head64($head)) {
                $found[] = (string)inet_pton($addr);
            }
        }
        return $found;
    }
}
