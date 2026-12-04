<?php
/**
 * Validates a local DNS record, and writes the text of /opt/fog/.fogdnsrecords.
 *
 * PHP version 7.4+
 *
 * @category NetworkDnsRecords
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Validates a local DNS record, and writes the text of /opt/fog/.fogdnsrecords.
 *
 * FOG's own dnsmasq serves three kinds of record (#2267, DNS Records):
 *
 *   host     a name with an IPv4 and/or an IPv6 address (host-record=)
 *   cname    an alias for a name FOG serves (cname=)
 *   forward  a domain that goes to one DNS server (server=/domain/ip)
 *
 * The page stores a validated row. FOGNetworkServices, a root daemon, validates
 * the row again with this same function and writes the file, which the
 * installer's generator reads as DATA. So the threat is the one
 * NetworkReservations names: a value becomes a line of a root-owned file that a
 * root shell function turns into a DNS daemon configuration. Nothing here
 * sanitizes. A value is accepted whole, in one canonical form, or refused. The
 * name rule and the address rules leave no space, comma, slash, equals sign or
 * line break in an accepted value, and render() writes a line only when every
 * field passes the contract pattern again.
 *
 * The records exist only while FOG serves DNS: DHCP on, the dnsmasq engine,
 * and --dnsmasq-dns (the rule of _dnsmasqServesDns() in functions.sh).
 *
 * validate() is pure except for the server's own names: no database, no file.
 * From the command line, detectedNames() asks the machine for its names (and
 * reads the clock for its cache); from the web server it reads gethostname()
 * only. The caller passes the other rows, so the duplicate rules need no
 * query.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string.
 *
 * @category NetworkDnsRecords
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkDnsRecords
{
    /**
     * The first line of the file.
     *
     * @var string
     */
    const HEADER = '# FOG DNS records. Written by FOGNetworkServices. Do not edit.';
    /**
     * The record types, in the order the file lists them. A cname target has
     * to be a host record, so the hosts come first.
     *
     * @var array
     */
    const TYPES = ['host', 'cname', 'forward'];
    /**
     * The contract pattern of a name: lowercase labels of letters, digits and
     * "-", joined by ".", no trailing dot. The same pattern is in
     * loadDnsRecords() in lib/common/functions.sh.
     *
     * @var string
     */
    const NAME = '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D';
    /**
     * The longest name, in bytes.
     *
     * @var int
     */
    const MAX_NAME = 253;
    /**
     * The longest text any field is read from, in bytes.
     *
     * @var int
     */
    const MAX_LENGTH = 400;
    /**
     * Why no DNS record can be made on this server.
     *
     * @param array $config the installer's network settings (config())
     *
     * @return array field => code; [] when records can be made. The codes are
     *               dhcp_not_managed (DHCP_enabled), dns_engine (DHCP_engine)
     *               and dns_off (DHCP_dnsmasq_dns).
     */
    public static function unavailable(array $config): array
    {
        if ('yes' !== (string)($config['DHCP_enabled'] ?? '')) {
            return ['DHCP_enabled' => 'dhcp_not_managed'];
        }
        if ('dnsmasq' !== strtolower((string)($config['DHCP_engine'] ?? ''))) {
            return ['DHCP_engine' => 'dns_engine'];
        }
        if ('yes' !== (string)($config['DHCP_dnsmasq_dns'] ?? '')) {
            return ['DHCP_dnsmasq_dns' => 'dns_off'];
        }
        return [];
    }
    /**
     * Validates one row against this server and the other rows.
     *
     * @param array $row        type, name, value, value6 (optional)
     * @param array $config     the installer's network settings
     * @param array $others     the other rows, each with type, name and value;
     *                          'enabled' false marks a row the daemon does not
     *                          write (a missing key means enabled). The row
     *                          being edited is not one of them.
     * @param array $interfaces NetworkServices::interfaces(), for the addresses
     *                          of this server
     * @param array $scopes     unused; the signature is the one the daemon's
     *                          shared reconcile calls
     *
     * @return array 'values' => the canonical row (type, name, value, value6),
     *               [] when there is an error; 'errors' => field => code. A
     *               field is one of type, name, value, value6, DHCP_enabled,
     *               DHCP_engine, DHCP_dnsmasq_dns. A code is one of:
     *               dhcp_not_managed, dns_engine, dns_off, missing, invalid,
     *               too_long, address_needed, server_name, host_is_alias,
     *               alias_is_host, alias_is_target, target_unknown,
     *               local_domain, own_address, dup_name.
     *               'detail' => [].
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
            return ['values' => [], 'errors' => $why, 'detail' => []];
        }
        $errors = [];
        $in = [];
        foreach (['type', 'name'] as $key) {
            if (!array_key_exists($key, $row)) {
                $errors[$key] = 'missing';
            }
        }
        foreach (['type', 'name', 'value', 'value6'] as $key) {
            if (!array_key_exists($key, $row)) {
                $in[$key] = '';
            } elseif (!is_string($row[$key])) {
                $errors[$key] = 'invalid';
            } elseif (strlen($row[$key]) > self::MAX_LENGTH) {
                $errors[$key] = 'too_long';
            } else {
                $in[$key] = $row[$key];
            }
        }
        if (isset($in['type']) && !in_array($in['type'], self::TYPES, true)) {
            $errors['type'] = '' === $in['type'] ? 'missing' : 'invalid';
        }
        if (isset($errors['type'])) {
            // Nothing else can be checked without the type.
            return ['values' => [], 'errors' => $errors, 'detail' => []];
        }
        $type = $in['type'];
        if (isset($in['name']) && '' === $in['name']) {
            $errors['name'] = 'missing';
        }

        $name = null;
        if (isset($in['name']) && !isset($errors['name'])) {
            $name = self::_name($in['name']);
            if (null === $name) {
                $errors['name'] = 'invalid';
            }
        }
        $value = '';
        $value6 = '';
        if ('host' === $type) {
            if (isset($in['value']) && '' !== $in['value']) {
                $ip = NetworkSettings::ipv4($in['value']);
                if (null === $ip) {
                    $errors['value'] = 'invalid';
                } else {
                    $value = $ip;
                }
            }
            if (isset($in['value6']) && '' !== $in['value6']) {
                $ip = NetworkSettings::ipv6($in['value6']);
                if (null === $ip) {
                    $errors['value6'] = 'invalid';
                } else {
                    $value6 = $ip;
                }
            }
            if ('' === ($in['value'] ?? '') && '' === ($in['value6'] ?? '')
                && !isset($errors['value']) && !isset($errors['value6'])
            ) {
                $errors['value'] = 'address_needed';
            }
        } else {
            // A cname and a forward have one value, and no IPv6 value.
            if (isset($in['value6']) && '' !== $in['value6']) {
                $errors['value6'] = 'invalid';
            }
            if (!isset($in['value']) || '' === $in['value']) {
                if (!isset($errors['value'])) {
                    $errors['value'] = 'missing';
                }
            } elseif (!isset($errors['value'])) {
                $one = 'cname' === $type
                    ? self::_name($in['value'])
                    : (NetworkSettings::ipv4($in['value'])
                        ?? NetworkSettings::ipv6($in['value']));
                if (null === $one) {
                    $errors['value'] = 'invalid';
                } else {
                    $value = $one;
                }
            }
        }

        $own = self::ownNames($config);
        $live = [];
        foreach ($others as $other) {
            if (false !== ($other['enabled'] ?? true)) {
                $live[] = $other;
            }
        }
        // The row names that exist in the file, by type.
        $names = function (array $rows, string $kind): array {
            $out = [];
            foreach ($rows as $one) {
                if ($kind === (string)($one['type'] ?? '')) {
                    $out[] = strtolower((string)($one['name'] ?? ''));
                }
            }
            return $out;
        };
        if (null !== $name && !isset($errors['name'])) {
            if ('forward' !== $type && in_array($name, $own, true)) {
                // dnsmasq already answers for this server's own names.
                $errors['name'] = 'server_name';
            } elseif ('host' === $type
                && in_array($name, $names($live, 'cname'), true)
            ) {
                $errors['name'] = 'host_is_alias';
            } elseif ('cname' === $type
                && in_array($name, $names($live, 'host'), true)
            ) {
                $errors['name'] = 'alias_is_host';
            } elseif ('forward' === $type) {
                $local = strtolower((string)($config['DHCP_dnsmasq_domain'] ?? ''));
                // That domain is local=, so FOG answers it and never forwards.
                if ('' !== $local
                    && ($name === $local
                        || substr($name, -strlen($local) - 1) === '.' . $local)
                ) {
                    $errors['name'] = 'local_domain';
                }
            }
        }
        if ('cname' === $type && '' !== $value && !isset($errors['value'])) {
            if (null !== $name && $value === $name) {
                $errors['value'] = 'alias_is_target';
            } elseif (!in_array($value, $own, true)
                && !in_array($value, $names($live, 'host'), true)
            ) {
                // dnsmasq answers a cname only when its target is a record
                // it holds itself (man dnsmasq, --cname).
                $errors['value'] = 'target_unknown';
            }
        }
        if ('forward' === $type && '' !== $value && !isset($errors['value'])
            && in_array($value, self::_ownAddresses($config, $interfaces), true)
        ) {
            // A server= that points at this dnsmasq asks itself.
            $errors['value'] = 'own_address';
        }

        // Another row of the same type with the same name. The database
        // refuses it too (a unique key); this says which.
        if (null !== $name && !isset($errors['name'])) {
            foreach ($others as $other) {
                if ($type === (string)($other['type'] ?? '')
                    && strtolower((string)($other['name'] ?? '')) === $name
                ) {
                    $errors['name'] = 'dup_name';
                }
            }
        }
        if ([] !== $errors) {
            return ['values' => [], 'errors' => $errors, 'detail' => []];
        }
        return [
            'values' => [
                'type' => $type,
                'name' => (string)$name,
                'value' => $value,
                'value6' => $value6,
            ],
            'errors' => [],
            'detail' => [],
        ];
    }
    /**
     * The text of /opt/fog/.fogdnsrecords for these rows.
     *
     * Pure. Hosts first, then cnames, then forwards, each by name, so the same
     * set of rows always gives the same bytes: the daemon compares the text
     * with the file to decide whether anything changed. A row with a field
     * that fails the contract pattern is left out, which is the second wall
     * behind validate(). One line each:
     *
     *   host <name> <ipv4 or -> <ipv6 or ->
     *   cname <alias> <target>
     *   forward <domain> <server address>
     *
     * @param array $rows each: type, name, value, value6
     *
     * @return string the file text, one line each, ending in a line break
     */
    public static function render(array $rows): string
    {
        $lines = array_fill_keys(self::TYPES, []);
        foreach ($rows as $row) {
            $type = (string)($row['type'] ?? '');
            $name = (string)($row['name'] ?? '');
            $value = (string)($row['value'] ?? '');
            $value6 = (string)($row['value6'] ?? '');
            if (!in_array($type, self::TYPES, true)
                || null === self::_name($name) || $name !== self::_name($name)
            ) {
                continue;
            }
            if ('host' === $type) {
                $v4 = '' === $value ? '-' : (string)NetworkSettings::ipv4($value);
                $v6 = '' === $value6 ? '-' : (string)NetworkSettings::ipv6($value6);
                if (('-' !== $v4 && $v4 !== $value)
                    || ('-' !== $v6 && $v6 !== $value6)
                    || ('-' === $v4 && '-' === $v6)
                    || '' === $v4 || '' === $v6
                ) {
                    continue;
                }
                $text = 'host ' . $name . ' ' . $v4 . ' ' . $v6;
            } elseif ('cname' === $type) {
                if ('' !== $value6 || $value !== self::_name($value)) {
                    continue;
                }
                $text = 'cname ' . $name . ' ' . $value;
            } else {
                $ip = NetworkSettings::ipv4($value) ?? NetworkSettings::ipv6($value);
                if ('' !== $value6 || null === $ip || $ip !== $value) {
                    continue;
                }
                $text = 'forward ' . $name . ' ' . $value;
            }
            // The sort key is a value and not an array key: a key of digits
            // becomes an int.
            $lines[$type][] = [$name, $text . "\n"];
        }
        $out = self::HEADER . "\n";
        foreach ($lines as $set) {
            usort(
                $set,
                function ($a, $b) {
                    return strcmp($a[0], $b[0]);
                }
            );
            foreach ($set as $line) {
                $out .= $line[1];
            }
        }
        return $out;
    }
    /**
     * A DNS name in the contract form.
     *
     * @param string $text the text; upper or lower case
     *
     * @return string|null the lowercase name, null when it is not one. The
     *                     last label is not all digits (RFC 3696), so an
     *                     address is never a name.
     */
    private static function _name(string $text): ?string
    {
        $name = strtolower($text);
        if (strlen($name) > self::MAX_NAME
            || 1 !== preg_match(self::NAME, $name)
            || 1 === preg_match('/(^|\.)[0-9]+$/D', $name)
        ) {
            return null;
        }
        return $name;
    }
    /**
     * The server name the installer puts in the dnsmasq host-record: the
     * same choice as _certLeafName() in lib/common/functions.sh. The first of
     * NET_hostname and the names this machine reports that
     * _usableHostname() accepts (one trailing dot removed; not empty, "(none)",
     * an IPv4 address or localhost; letters, digits and hyphens in labels of 63
     * characters or fewer). When none is usable, "fogserver".
     *
     * @param array $config   the installer's network settings
     * @param array $detected the names this machine reports, in order; null
     *                        reads detectedNames()
     *
     * @return string the name, lowercase
     */
    public static function leafName(array $config, ?array $detected = null): string
    {
        if (null === $detected) {
            $detected = self::detectedNames();
        }
        $candidates = array_merge([(string)($config['NET_hostname'] ?? '')], $detected);
        foreach ($candidates as $n) {
            if ('.' === substr($n, -1)) {
                $n = substr($n, 0, -1);
            }
            $low = strtolower($n);
            if ('' === $n || '(none)' === $low
                || 1 === preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/D', $n)
                || 'localhost' === $low || 0 === strpos($low, 'localhost.')
                || 1 !== preg_match(self::NAME, $low)
            ) {
                continue;
            }
            return $low;
        }
        return 'fogserver';
    }
    /**
     * The names this machine reports, in the order _detectedHostname() in
     * lib/common/functions.sh asks for them: `hostname -f`, `hostname`,
     * `hostnamectl --static`. gethostname() alone is only the second, so a
     * server whose fully qualified name differs would pick another own name
     * than the shell does, and the service would mark a record applied that
     * the shell skips. Each command runs from an argv array (no shell) and,
     * like the shell, with no timeout of its own: a cut-off `hostname -f`
     * would give the short name where the shell waits for the full one. The
     * FOG service validates on every pass and lives for days, so the names
     * are kept for 60 seconds, not for the life of the process: a rename is
     * seen on a later pass, and a slow resolver costs one wait a minute.
     *
     * The commands run only from the command line: the FOG service, which
     * runs as root and sets each row's applied or failed state, and the
     * tests. The web server never runs them. A save from the page checks
     * NET_hostname and gethostname() only; when the service then finds a
     * clash with a name the page could not see, the row shows failed with
     * the reason.
     *
     * @param string|null $sapi the PHP interface; null reads PHP_SAPI. Tests
     *                          pass a web interface to prove no command runs.
     *
     * @return array the names, in order; a command that fails gives ''
     */
    public static function detectedNames(?string $sapi = null): array
    {
        if ('cli' !== ($sapi ?? PHP_SAPI)) {
            return ['', (string)gethostname(), ''];
        }
        static $names = null;
        static $at = 0;
        $age = time() - $at;
        // A clock stepped back gives a negative age: read the names again.
        if (null !== $names && 0 <= $age && $age < 60) {
            return $names;
        }
        $names = [];
        $ran = false;
        $commands = [
            ['hostname', '-f'],
            ['hostname'],
            ['hostnamectl', '--static'],
        ];
        foreach ($commands as $argv) {
            $line = self::_firstLine($argv);
            $ran = $ran || null !== $line;
            $names[] = (string)$line;
        }
        if (!$ran) {
            // PHP may not start a command here (proc_open disabled or
            // refused). gethostname() is the same call `hostname` makes, so it
            // stands in for that one source. A missing hostname binary is not
            // this case: the shell gets nothing from it either.
            $names[1] = (string)gethostname();
        }
        $at = time();
        return $names;
    }
    /**
     * The first line a command prints, trimmed.
     *
     * @param array $argv the command and its arguments, run with no shell
     *
     * @return string|null null when PHP cannot start a command at all; ''
     *                     when the command fails or prints nothing
     */
    private static function _firstLine(array $argv): ?string
    {
        if (!function_exists('proc_open')) {
            return null;
        }
        $spec = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $proc = @proc_open($argv, $spec, $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        $out = (string)stream_get_contents($pipes[1], 1024);
        fclose($pipes[1]);
        if (0 !== proc_close($proc)) {
            return '';
        }
        return trim((string)strtok($out, "\n"));
    }
    /**
     * The names this server's own dnsmasq host-record holds
     * (configureDnsmasqDHCP, _dnsRecOwnNames): the server name (leafName), the
     * same name under the local domain, and the domain itself.
     *
     * @param array $config   the installer's network settings
     * @param array $detected see leafName()
     *
     * @return array the names, lowercase
     */
    public static function ownNames(array $config, ?array $detected = null): array
    {
        $host = self::leafName($config, $detected);
        $domain = strtolower((string)($config['DHCP_dnsmasq_domain'] ?? ''));
        $out = [$host];
        if ('' !== $domain) {
            if (false === strpos($host, '.')) {
                $out[] = $host . '.' . $domain;
            }
            $out[] = $domain;
        }
        return $out;
    }
    /**
     * Every address this server holds: the FOG address and the addresses of
     * its interfaces. A forwarder on one of them asks this dnsmasq itself.
     *
     * @param array $config     the installer's network settings
     * @param array $interfaces NetworkServices::interfaces()
     *
     * @return array canonical addresses
     */
    private static function _ownAddresses(array $config, array $interfaces): array
    {
        $out = [];
        $server = NetworkSettings::ipv4(trim((string)($config['NET_fog_server_ip'] ?? '')));
        if (null !== $server) {
            $out[] = $server;
        }
        foreach ($interfaces as $if) {
            foreach ((array)($if['ipv4'] ?? []) as $cidr) {
                $ip = NetworkSettings::ipv4(explode('/', (string)$cidr)[0]);
                if (null !== $ip) {
                    $out[] = $ip;
                }
            }
            foreach ((array)($if['ipv6'] ?? []) as $cidr) {
                $ip = NetworkSettings::ipv6(explode('/', (string)$cidr)[0]);
                if (null !== $ip) {
                    $out[] = $ip;
                }
            }
        }
        return $out;
    }
}
