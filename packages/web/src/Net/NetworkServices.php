<?php
/**
 * Reports this server's network interfaces and the state of the network
 * services FOG cares about. Read-only: it changes nothing.
 *
 * PHP version 7.4+
 *
 * @category NetworkServices
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Reports this server's network interfaces and the state of the network
 * services FOG cares about.
 *
 * Two sources, and the page must not blur them. "Listening" comes from the
 * sockets this server has open (/proc/net), so it is a fact about now.
 * "Managed by" comes from .fognetwork, which the FOG installer writes, so it
 * is a fact about what was last configured. A service can be
 * listening and not managed by FOG (another DHCP server on the same box), or
 * managed and not listening (the daemon is down); showing both is the point.
 *
 * Nothing here runs a command. Interfaces come from net_get_interfaces() and
 * sockets from /proc/net, so the web user needs no privilege and there is no
 * shell string to get wrong.
 *
 * This class returns codes, never sentences. The page turns a code into a
 * translated string, so a locale can change the words without touching this.
 *
 * @category NetworkServices
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkServices
{
    /**
     * The codes dhcpInterfaceProblem() returns. Constants, so a typo in the
     * page or a test fails loudly instead of hiding the warning.
     */
    const IF_MISSING = 'if_missing';
    const IF_DOWN = 'if_down';
    const IF_NO_FOG_IP = 'if_no_fog_ip';
    /**
     * The keys config() accepts, with the type of each value. The NET_ keys
     * are the installer's copies of the .fogsettings keys. NET_fog_server_ip
     * picks the subnet the installer builds its DHCP subnet from.
     *
     * @var array
     */
    const TYPES = [
        'NET_interface' => 'iface',
        'NET_fog_server_ip' => 'ip4',
        'NET_subnet_mask' => 'ip4',
        // The DNS Names page's copies (names and addresses). Read only: the
        // web never writes them.
        'NET_hostname' => 'host',
        'PKI_san_dns_names' => 'hostlist',
        'PKI_san_ip_addresses' => 'iplist',
        // Whether FOG issues the served leaf (#2313): the installer's copy of
        // _externallyManagedLeaf. Read only.
        'PKI_web_leaf_external' => 'yesno',
        // The boot file names the installer resolved (#2267), as paths under
        // the TFTP root. Read only: the PXE Health page stats them.
        'NET_boot_bios' => 'bootpath',
        'NET_boot_uefi32' => 'bootpath',
        'NET_boot_uefi64' => 'bootpath',
        'NET_boot_arm64' => 'bootpath',
        // The names the DNS Names page added. The one name key the DAEMON
        // writes, and the installer reads (loadNetworkSettings). Its own type:
        // the installer refuses the whole list on an uppercase or wildcard
        // entry, so the page uses the same rule (NetworkNames::validList()),
        // not the looser 'hostlist' of the installer's own copies.
        'NET_extra_server_names' => 'extranames',
        // The --extra-server-ip addresses, the installer's copy of
        // PKI_extra_ip_addresses, for the webhook URL guard. Read only: the
        // web never writes it, and no page offers it for editing.
        'NET_extra_server_ips' => 'iplist',
        'DHCP_enabled' => 'yesno',
        'DHCP_engine' => 'engine',
        'DHCP_service_name' => 'service',
        'DHCP_router' => 'ip4note',
        'DHCP_dns_server_ip' => 'ip4notelist',
        'DHCP_range_start' => 'ip4',
        'DHCP_range_end' => 'ip4',
        'DHCP6_range_start' => 'ip6',
        'DHCP6_range_end' => 'ip6',
        'DHCP6_dns' => 'ip6list',
        'DHCP_proxy' => 'yesno',
        'DHCP_dnsmasq_dns' => 'yesno',
        'DHCP_dnsmasq_domain' => 'domain',
        'DHCP6_stateless' => 'yesno',
        'DHCP6_ra' => 'ra',
        'DHCP6_slaac' => 'yesno',
        'DHCP6_boot_only' => 'yesno',
        'DHCP_lease_time' => 'seconds',
        'DHCP_ntp_servers' => 'ip4list',
        'DHCP_domain_search' => 'domainlist',
    ];
    /**
     * Where the kernel lists the interfaces.
     *
     * @var string
     */
    private $_sysNet;
    /**
     * Where the kernel lists the sockets.
     *
     * @var string
     */
    private $_procNet;
    /**
     * The network settings file, /opt/fog/.fognetwork.
     *
     * @var string
     */
    private $_netFile;
    /**
     * Builds the reader. The roots are injectable so a test can point them at
     * a captured copy of /sys and /proc.
     *
     * @param string      $sysNet  the interface directory
     * @param string      $procNet the socket table directory
     * @param string|null $netFile the settings file, null for the installed one
     */
    public function __construct(
        string $sysNet = '/sys/class/net',
        string $procNet = '/proc/net',
        ?string $netFile = null
    ) {
        $this->_sysNet = rtrim($sysNet, '/');
        $this->_procNet = rtrim($procNet, '/');
        $this->_netFile = $netFile ?? FOG_BASE_DIR . DS . '.fognetwork';
    }
    /**
     * The network settings, parsed as data.
     *
     * Line by line, and only KEY='value' lines (a key of letters, digits and
     * underscores; a value with no quote inside) count. This is the same shape
     * the installer's loader accepts. parse_ini_file() is not used: one bad
     * line, which the file's header promises is skipped, would make it fail the
     * whole file and report every service as unknown.
     *
     * @return array the parsed keys, or [] when the file is unreadable
     */
    public function config(): array
    {
        $out = [];
        foreach ($this->_pairs() as list($key, $value)) {
            // Only a listed key with a value of its type, as the installer's
            // loadNetworkSettings() accepts. Anything else is skipped.
            if (!isset(self::TYPES[$key])
                || !$this->_valid(self::TYPES[$key], $value)
            ) {
                continue;
            }
            $out[$key] = $value;
        }
        return $out;
    }
    /**
     * Every KEY='value' line of the file, in order, as [key, value].
     *
     * The one place the line shape lives, for config() and rawConfig(). An
     * unreadable file gives an empty list.
     *
     * @param bool $escaped Also accept the installer's quote form: settingLine
     *                      writes a quote inside a value as '\'' and the value
     *                      comes back with the quote. Only rawConfig() asks
     *                      for it; config() keeps the strict shape.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function _pairs(bool $escaped = false): array
    {
        if (!is_readable($this->_netFile)) {
            return [];
        }
        $lines = @file($this->_netFile, FILE_IGNORE_NEW_LINES);
        if (!is_array($lines)) {
            return [];
        }
        $pairs = [];
        foreach ($lines as $line) {
            if ($escaped) {
                if (1 === preg_match("/^([A-Za-z0-9_]+)='((?:[^']|'\\\\'')*)'\$/", $line, $m)) {
                    $pairs[] = [$m[1], str_replace("'\\''", "'", $m[2])];
                }
            } elseif (1 === preg_match("/^([A-Za-z0-9_]+)='([^']*)'\$/", $line, $m)) {
                $pairs[] = [$m[1], $m[2]];
            }
        }
        return $pairs;
    }
    /**
     * The KEY='value' lines of the file with NO type check.
     *
     * config() drops a whole key when one entry of its list is bad, which is
     * right for the pages that edit it. A reader that only needs the good
     * entries (the webhook URL guard) reads the raw text here and checks each
     * entry itself. The line shape of config(), plus the installer's quote
     * form: '\'' inside a value is read back as a quote, so one quote typed
     * at a prompt spoils its own entry and not the whole line. Do not use it
     * to edit.
     *
     * @return array key => the raw value, [] when the file is unreadable
     */
    public function rawConfig(): array
    {
        $out = [];
        foreach ($this->_pairs(true) as list($key, $value)) {
            $out[$key] = $value;
        }
        return $out;
    }
    /**
     * The address to connect to for this server's own HTTPS certificate.
     *
     * nginx listens on the server address (listen ${NET_fog_server_ip}:443
     * in the installer), so 127.0.0.1 is refused there. Apache listens on
     * every address and answers on either. So the address in .fognetwork is
     * used, and 127.0.0.1 only when there is none.
     *
     * @return string NET_fog_server_ip when it is a valid IPv4 address, else
     *                127.0.0.1
     */
    public function servedAddress(): string
    {
        $ip = (string)($this->config()['NET_fog_server_ip'] ?? '');
        return '' !== $ip && $this->_valid('ip4', $ip) ? $ip : '127.0.0.1';
    }
    /**
     * Whether a name is a path under the TFTP root, as the type 'bootpath':
     * 1 to 128 characters from [A-Za-z0-9._/-], no leading "/" and no ".."
     * segment. The page checks it again before it reads a file by that name.
     * _bootPathValid() in lib/common/functions.sh holds the same rule, and
     * tests/fognetwork-keys-in-step.test.php runs both over one list.
     *
     * @param string $value the name
     *
     * @return bool
     */
    public static function bootPathValid(string $value): bool
    {
        return strlen($value) <= 128
            && 1 === preg_match('/^[A-Za-z0-9._-][A-Za-z0-9._\/-]*$/D', $value)
            && false === strpos('/' . $value . '/', '/../');
    }
    /**
     * Whether a value is legal for a type. The type names and the rules are
     * those of _networkSettingType() and _networkValueValid() in
     * lib/common/functions.sh, and tests/fognetwork-keys-in-step.test.php
     * pins the two lists together.
     *
     * @param string $type  a type name from TYPES
     * @param string $value the value, already free of quotes
     *
     * @return bool
     */
    private function _valid(string $type, string $value): bool
    {
        $ip4 = function ($v) {
            if (1 !== preg_match('/^[0-9]{1,3}(\.[0-9]{1,3}){3}$/', $v)) {
                return false;
            }
            foreach (explode('.', $v) as $octet) {
                // Mirror the installer's validip(): bash arithmetic reads a
                // leading 0 as octal, so "08" and "099" are errors there and
                // the line is skipped. Refuse the same octets here.
                if (strlen($octet) > 1 && '0' === $octet[0]
                    && 1 !== preg_match('/^[0-7]+$/', $octet)
                ) {
                    return false;
                }
                if ((int)$octet > 255) {
                    return false;
                }
            }
            return true;
        };
        $ip6 = function ($v) {
            return 1 === preg_match('/^[0-9A-Fa-f:]+$/', $v)
                && false !== filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        };
        // 1 to $max items, comma separated, each passing $check: no empty
        // entry, no repeat (_listValid in lib/common/functions.sh).
        $list = function ($v, $max, $check) {
            if (1 === preg_match('/^,|,$|,,/', $v)) {
                return false;
            }
            $items = explode(',', $v);
            if (count($items) > $max || count($items) !== count(array_unique($items))) {
                return false;
            }
            foreach ($items as $item) {
                if (!$check($item)) {
                    return false;
                }
            }
            return true;
        };
        $domain = function ($v) {
            return strlen($v) <= 253 && 1 === preg_match(
                '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/',
                $v
            );
        };
        // A DNS name as the installer stores it: letters, digits, dot and
        // hyphen, an optional leading "*." for a wildcard, 253 at most.
        $host = function ($v) {
            return strlen($v) <= 253 && 1 === preg_match(
                '/^(\*\.)?[A-Za-z0-9]([A-Za-z0-9._-]*[A-Za-z0-9])?$/D',
                $v
            );
        };
        // Whitespace separated, split by _words(). One bad entry still
        // rejects the whole value.
        $spaced = function ($v, $check) {
            $items = self::_words($v);
            if (!$items) {
                return false;
            }
            foreach ($items as $item) {
                if (!$check($item)) {
                    return false;
                }
            }
            return true;
        };
        if ('' === $value && 'iface' !== $type) {
            return true;
        }
        switch ($type) {
            case 'host':
                return $host($value);
            case 'hostlist':
                return $spaced($value, $host);
            case 'extranames':
                return NetworkNames::validList($value);
            case 'iplist':
                return $spaced(
                    $value,
                    function ($v) use ($ip4, $ip6) {
                        return $ip4($v) || $ip6($v);
                    }
                );
            case 'bootpath':
                return self::bootPathValid($value);
            case 'yesno':
                return 'yes' === $value || 'no' === $value;
            case 'engine':
                return in_array($value, ['isc', 'kea', 'dnsmasq'], true);
            case 'ra':
                return in_array($value, ['prefix', 'router'], true);
            case 'service':
                return 1 === preg_match('/^[A-Za-z0-9@][A-Za-z0-9@._-]{0,63}$/', $value);
            case 'ip4':
                return $ip4($value);
            case 'ip4note':
                return 1 === preg_match('/^#[ A-Za-z0-9]*$/', $value) || $ip4($value);
            case 'ip4notelist':
                // The placeholder alone, or one to four addresses.
                return 1 === preg_match('/^#[ A-Za-z0-9]*$/', $value) || $list($value, 4, $ip4);
            case 'ip4list':
                return $list($value, 4, $ip4);
            case 'domainlist':
                return $list($value, 6, $domain);
            case 'seconds':
                return 1 === preg_match('/^[1-9][0-9]{2,6}$/D', $value)
                    && (int)$value >= 300 && (int)$value <= 2592000;
            case 'ip6':
                return $ip6($value);
            case 'ip6list':
                if (1 === preg_match('/^,|,$|,,/', $value)) {
                    return false;
                }
                foreach (explode(',', $value) as $item) {
                    if (!$ip6($item)) {
                        return false;
                    }
                }
                return true;
            case 'domain':
                return $domain($value);
            case 'iface':
                return 1 === preg_match('/^[A-Za-z0-9._@-]+$/', $value);
        }
        return false;
    }
    /**
     * A space-separated list split as bash word splitting splits it. The
     * installer reads these lists that way, and its free-text prompt can
     * leave a double or trailing space. The validator and the reader both
     * use this, so they cannot disagree on what one entry is.
     *
     * @param string $v the list
     *
     * @return array the entries, none empty
     */
    private static function _words(string $v): array
    {
        // Bash's default IFS: space, tab, newline. No other whitespace.
        return preg_split('/[ \t\n]+/', trim($v, " \t\n"), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    /**
     * The names this server answers to, as the installer last configured them.
     *
     * From the read-only copies in .fognetwork (NET_hostname,
     * PKI_san_dns_names, PKI_san_ip_addresses, PKI_web_leaf_external) and the
     * names the DNS Names page added (NET_extra_server_names). The web never
     * reads .fogsettings, which holds the passwords.
     *
     * @return array present (any copy in the file), hostname, aliases
     *               (the extra names the installer set, without the server
     *               name), extra (the names the page added: the only ones it
     *               removes), external (true when FOG does not issue the
     *               served leaf), ipv4, ipv6
     */
    public function serverNames(): array
    {
        $cfg = $this->config();
        $present = isset($cfg['NET_hostname'])
            || isset($cfg['PKI_san_dns_names'])
            || isset($cfg['PKI_san_ip_addresses']);
        $split = function ($key) use ($cfg) {
            return array_values(array_unique(self::_words((string)($cfg[$key] ?? ''))));
        };
        $hostname = (string)($cfg['NET_hostname'] ?? '');
        $aliases = array_values(
            array_filter(
                $split('PKI_san_dns_names'),
                function ($n) use ($hostname) {
                    return 0 !== strcasecmp($n, $hostname);
                }
            )
        );
        $ipv4 = [];
        $ipv6 = [];
        foreach ($split('PKI_san_ip_addresses') as $ip) {
            if (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $ipv6[] = $ip;
            } elseif (false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ipv4[] = $ip;
            }
        }
        // Added by the page. A name the installer also lists stays an
        // installer alias: the page does not remove what the installer owns.
        $extra = array_values(
            array_filter(
                $split('NET_extra_server_names'),
                function ($n) use ($hostname, $aliases) {
                    return 0 !== strcasecmp($n, $hostname)
                        && [] === array_filter(
                            $aliases,
                            function ($a) use ($n) {
                                return 0 === strcasecmp($a, $n);
                            }
                        );
                }
            )
        );
        return [
            'present' => $present,
            'hostname' => $hostname,
            'aliases' => $aliases,
            'extra' => $extra,
            'external' => 'yes' === ($cfg['PKI_web_leaf_external'] ?? ''),
            'ipv4' => $ipv4,
            'ipv6' => $ipv6,
        ];
    }
    /**
     * The certificate this server's HTTPS port serves, as PEM text.
     *
     * Read the way a client reads it: a TLS connection to this server, with
     * the server name as SNI, keeping the peer certificate. Not from a file:
     * the installer keeps the served certificate in a root-only directory
     * beside its key, and an ACME or external certificate lives elsewhere
     * again. The connection is to this server only, with no request input;
     * the certificate is not trusted for anything, only its names are read.
     *
     * @param string $sni  the server name to ask for
     * @param string $host the address to connect to
     * @param int    $port the HTTPS port
     *
     * @return string|null null when nothing answers TLS there
     */
    public static function servedCertificate(
        string $sni,
        string $host = '127.0.0.1',
        int $port = 443
    ): ?string {
        $all = self::servedCertificates($sni, $host, $port);
        return null === $all ? null : $all[0];
    }
    /**
     * Every certificate this server's HTTPS port sends, as PEM text, the leaf
     * first. The same connection as servedCertificate(), keeping the chain.
     *
     * The DNS Names page reads the Web CA's nameConstraints from the CA
     * certificates in it: the web user cannot read the CA directory, and the
     * server sends the CA with the leaf. A server that sends the leaf alone
     * gives a list of one.
     *
     * @param string $sni  the server name to ask for
     * @param string $host the address to connect to
     * @param int    $port the HTTPS port
     *
     * @return array|null the PEM texts, leaf first; null when nothing
     *                    answers TLS there
     */
    public static function servedCertificates(
        string $sni,
        string $host = '127.0.0.1',
        int $port = 443
    ): ?array {
        $ctx = stream_context_create([
            'ssl' => [
                'capture_peer_cert' => true,
                'capture_peer_cert_chain' => true,
                'verify_peer' => false,
                'verify_peer_name' => false,
                'SNI_enabled' => '' !== $sni,
                'peer_name' => $sni,
            ],
        ]);
        $target = sprintf(
            'ssl://%s:%d',
            false !== strpos($host, ':') ? '[' . $host . ']' : $host,
            $port
        );
        $sock = @stream_socket_client($target, $errno, $errstr, 3, STREAM_CLIENT_CONNECT, $ctx);
        if (false === $sock) {
            return null;
        }
        $params = stream_context_get_params($sock);
        fclose($sock);
        $peer = $params['options']['ssl']['peer_certificate'] ?? null;
        if (!$peer || !openssl_x509_export($peer, $pem)) {
            return null;
        }
        $out = [$pem];
        // The chain starts with the leaf again. Only what follows is a CA.
        $chain = (array)($params['options']['ssl']['peer_certificate_chain'] ?? []);
        foreach (array_slice($chain, 1) as $ca) {
            if ($ca && openssl_x509_export($ca, $caPem)) {
                $out[] = $caPem;
            }
        }
        return $out;
    }
    /**
     * The names a certificate carries: its CN, DNS SANs and IP SANs.
     *
     * @param string $pem the certificate, PEM text (the first one is parsed)
     *
     * @return array|null cn, dns, ipv4, ipv6 (IPs in canonical text form),
     *                    or null when the text is not a certificate
     */
    public static function certificateNames(string $pem): ?array
    {
        if ('' === $pem) {
            return null;
        }
        $x = @openssl_x509_parse($pem);
        if (!is_array($x)) {
            return null;
        }
        $cn = $x['subject']['CN'] ?? '';
        $out = [
            'cn' => is_array($cn) ? (string)reset($cn) : (string)$cn,
            'dns' => [],
            'ipv4' => [],
            'ipv6' => [],
        ];
        $san = (string)($x['extensions']['subjectAltName'] ?? '');
        foreach (preg_split('/,\s*/', $san, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (0 === strpos($entry, 'DNS:')) {
                $out['dns'][] = substr($entry, 4);
            } elseif (0 === strpos($entry, 'IP Address:')) {
                $bin = @inet_pton(substr($entry, 11));
                if (false === $bin) {
                    continue;
                }
                $out[4 === strlen($bin) ? 'ipv4' : 'ipv6'][] = inet_ntop($bin);
            }
        }
        return $out;
    }
    /**
     * Whether a certificate covers a name OR an address, decided per value:
     * a server name or an alias may be an address, and an address is matched
     * only against IP SANs, as a client matches it.
     *
     * @param array  $cert certificateNames() output
     * @param string $item a DNS name or an IP address
     *
     * @return bool
     */
    public static function certificateCovers(array $cert, string $item): bool
    {
        return false !== filter_var($item, FILTER_VALIDATE_IP)
            ? self::certificateCoversIp($cert, $item)
            : self::certificateCoversName($cert, $item);
    }
    /**
     * Whether a certificate's names cover a DNS name. As a client checks it:
     * the DNS SANs when there are any, else the CN. A "*." entry covers one
     * label. Case does not matter.
     *
     * @param array  $cert certificateNames() output
     * @param string $name the name a client uses
     *
     * @return bool
     */
    public static function certificateCoversName(array $cert, string $name): bool
    {
        $name = strtolower($name);
        $have = count($cert['dns']) ? $cert['dns'] : [$cert['cn']];
        foreach ($have as $entry) {
            $entry = strtolower((string)$entry);
            if ('' === $entry) {
                continue;
            }
            if ($entry === $name) {
                return true;
            }
            if (0 === strpos($entry, '*.')) {
                $dot = strpos($name, '.');
                if (false !== $dot && substr($name, $dot) === substr($entry, 1)
                    && $dot > 0
                ) {
                    return true;
                }
            }
        }
        return false;
    }
    /**
     * Whether a certificate carries an IP address as an IP SAN. A client
     * checks an address against the IP SANs only, never the CN.
     *
     * @param array  $cert certificateNames() output
     * @param string $ip   an IPv4 or IPv6 address
     *
     * @return bool
     */
    public static function certificateCoversIp(array $cert, string $ip): bool
    {
        $bin = @inet_pton($ip);
        if (false === $bin) {
            return false;
        }
        $canon = inet_ntop($bin);
        return in_array($canon, $cert['ipv4'], true)
            || in_array($canon, $cert['ipv6'], true);
    }
    /**
     * The interface table, in net_get_interfaces() shape. A seam for tests.
     *
     * @return array
     */
    protected function _rawInterfaces(): array
    {
        $raw = function_exists('net_get_interfaces')
            ? @net_get_interfaces()
            : false;
        return is_array($raw) ? $raw : [];
    }
    /**
     * The prefix length of a netmask: the number of set bits.
     *
     * @param string $mask an IPv4 dotted or an IPv6 netmask
     *
     * @return int the prefix length, -1 when the mask does not parse
     */
    private function _prefix(string $mask): int
    {
        $bin = @inet_pton($mask);
        if (false === $bin) {
            return -1;
        }
        $bits = 0;
        foreach (str_split($bin) as $byte) {
            $bits += substr_count(decbin(ord($byte)), '1');
        }
        return $bits;
    }
    /**
     * One file the kernel keeps for an interface, as trimmed text.
     *
     * @param string $name the interface name, already checked as a plain name
     * @param string $leaf the file: address, operstate, speed or duplex
     *
     * @return string the text, '' when the file is missing or unreadable
     */
    private function _sysValue(string $name, string $leaf): string
    {
        $file = $this->_sysNet . '/' . $name . '/' . $leaf;
        if (!is_readable($file)) {
            return '';
        }
        return trim((string)@file_get_contents($file));
    }
    /**
     * This server's interfaces, loopback excluded.
     *
     * operstate is the kernel's text (up, down, unknown, ...), '' when the
     * file is missing. speed is Mb/s, null when it is missing or not positive
     * (the kernel gives -1 when it does not know). duplex is full, half or ''.
     *
     * @return array each: name, mac, up, operstate, speed, duplex, ipv4, ipv6,
     *               fog
     */
    public function interfaces(): array
    {
        $fogIf = (string)($this->config()['NET_interface'] ?? '');
        $rows = [];
        foreach ($this->_rawInterfaces() as $name => $info) {
            $name = (string)$name;
            if ('lo' === $name) {
                continue;
            }
            // The name goes into a path below, so it is checked first.
            if (!preg_match('/^[A-Za-z0-9._@-]+$/', $name)) {
                continue;
            }
            $mac = $this->_sysValue($name, 'address');
            // The link facts the kernel keeps beside the address (#2313). A
            // virtual interface, or a link that is down, has no speed or
            // duplex, and the read fails: that is "unknown", not an error.
            $speed = $this->_sysValue($name, 'speed');
            $speed = ctype_digit($speed) && (int)$speed > 0 ? (int)$speed : null;
            $duplex = strtolower($this->_sysValue($name, 'duplex'));
            $duplex = in_array($duplex, ['full', 'half'], true) ? $duplex : '';
            $v4 = [];
            $v6 = [];
            foreach (($info['unicast'] ?? []) as $entry) {
                $addr = (string)($entry['address'] ?? '');
                if ('' === $addr) {
                    continue;
                }
                // A scope id ("fe80::1%eth0") is not part of the address.
                $addr = explode('%', $addr, 2)[0];
                $prefix = $this->_prefix((string)($entry['netmask'] ?? ''));
                $text = $prefix < 0 ? $addr : $addr . '/' . $prefix;
                if (false !== filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $v4[] = $text;
                } elseif (false !== filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                    $v6[] = $text;
                }
            }
            $rows[] = [
                'name' => $name,
                'mac' => $mac,
                'up' => !empty($info['up']),
                'operstate' => strtolower($this->_sysValue($name, 'operstate')),
                'speed' => $speed,
                'duplex' => $duplex,
                'ipv4' => $v4,
                'ipv6' => $v6,
                'fog' => ('' !== $fogIf && $fogIf === $name),
            ];
        }
        usort(
            $rows,
            function ($a, $b) {
                return strcmp($a['name'], $b['name']);
            }
        );
        return $rows;
    }
    /**
     * Decodes the hex address of a /proc/net socket line.
     *
     * IPv4 is one little-endian 32-bit word. IPv6 is four of them.
     *
     * @param string $hex 8 or 32 hex characters
     *
     * @return string the printable address, '' when it does not decode
     */
    private function _decodeAddress(string $hex): string
    {
        if (!preg_match('/^(?:[0-9A-Fa-f]{8}|[0-9A-Fa-f]{32})$/', $hex)) {
            return '';
        }
        $bin = '';
        foreach (str_split($hex, 8) as $word) {
            $bin .= strrev((string)hex2bin($word));
        }
        $text = @inet_ntop($bin);
        return false === $text ? '' : $text;
    }
    /**
     * The sockets this server has open and waiting.
     *
     * TCP counts only LISTEN (0A). UDP has no listen state: a bound socket
     * shows as 07, and a connected one (01) is a client, not a service.
     *
     * @return array each: proto, port, addr
     */
    public function listeners(): array
    {
        $files = [
            'udp' => ['proto' => 'udp', 'state' => '07'],
            'udp6' => ['proto' => 'udp', 'state' => '07'],
            'tcp' => ['proto' => 'tcp', 'state' => '0A'],
            'tcp6' => ['proto' => 'tcp', 'state' => '0A'],
        ];
        $out = [];
        foreach ($files as $name => $want) {
            $path = $this->_procNet . '/' . $name;
            if (!is_readable($path)) {
                continue;
            }
            $lines = @file($path, FILE_IGNORE_NEW_LINES);
            if (!is_array($lines)) {
                continue;
            }
            foreach ($lines as $line) {
                $f = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
                // The header line has no hex socket in its second field.
                if (!is_array($f) || count($f) < 4
                    || false === strpos($f[1], ':')
                ) {
                    continue;
                }
                if (strtoupper($f[3]) !== $want['state']) {
                    continue;
                }
                list($hexAddr, $hexPort) = explode(':', $f[1], 2);
                if (!ctype_xdigit($hexPort)) {
                    continue;
                }
                $addr = $this->_decodeAddress($hexAddr);
                if ('' === $addr) {
                    continue;
                }
                $out[] = [
                    'proto' => $want['proto'],
                    'port' => (int)hexdec($hexPort),
                    'addr' => $addr,
                ];
            }
        }
        return $out;
    }
    /**
     * Builds a "managed by" answer.
     *
     * @param string $code   'fog', 'none' or 'unknown'
     * @param string $engine the daemon that does it, '' when none
     * @param string $detail 'proxy', or the DHCP6_ra mode; '' when none
     *
     * @return array code, engine, detail
     */
    private function _managed(
        string $code,
        string $engine = '',
        string $detail = ''
    ): array {
        return ['code' => $code, 'engine' => $engine, 'detail' => $detail];
    }
    /**
     * The services FOG cares about, and what each one is doing.
     *
     * The key is stable; the page maps it to a translated label.
     *
     * @return array each: key, service, proto, port, listening, addresses,
     *               managed (see _managed())
     */
    public function services(): array
    {
        $cfg = $this->config();
        $known = [] !== $cfg;
        $get = function ($key) use ($cfg) {
            return (string)($cfg[$key] ?? '');
        };
        $enabled = 'yes' === $get('DHCP_enabled');
        $engine = $get('DHCP_engine');
        $proxy = 'yes' === $get('DHCP_proxy');
        $unknown = $this->_managed('unknown');
        $none = $this->_managed('none');
        $fog = $this->_managed('fog');

        // DHCPv4.
        if (!$known) {
            $dhcp4 = $unknown;
        } elseif ($enabled) {
            $dhcp4 = $this->_managed('fog', $engine, $proxy ? 'proxy' : '');
        } else {
            $dhcp4 = $none;
        }
        // The PXE boot server port. proxyDHCP clients talk to it, so it is
        // open exactly when the installer opens it in the firewall:
        // the installer's firewall port list in lib/common/functions.sh opens
        // 4011 when DHCP_enabled == yes && DHCP_proxy == yes. A proxy exists
        // only on the dnsmasq engine.
        if (!$known) {
            $pxe = $unknown;
        } elseif ($enabled && 'dnsmasq' === $engine && $proxy) {
            $pxe = $this->_managed('fog', 'dnsmasq');
        } else {
            $pxe = $none;
        }
        // DHCPv6. Mirrors the installer, not a simplification of it.
        // _dnsmasqServesDhcp6 (lib/common/functions.sh): dnsmasq serves
        // v6 when DHCP is enabled on the dnsmasq engine and there is a pool
        // (start AND end) or DHCP6_stateless. configureDHCP6 runs on
        // every install and does not look at DHCP_enabled: when dnsmasq does
        // not serve v6 and both ends of a pool are set, it writes Kea v6.
        $servesV6 = $enabled && 'dnsmasq' === $engine
            && (('' !== $get('DHCP6_range_start')
            && '' !== $get('DHCP6_range_end'))
            || 'yes' === $get('DHCP6_stateless'));
        if (!$known) {
            $dhcp6 = $unknown;
        } elseif ($servesV6) {
            $dhcp6 = $this->_managed('fog', 'dnsmasq');
        } elseif ('' !== $get('DHCP6_range_start')
            && '' !== $get('DHCP6_range_end')
        ) {
            $dhcp6 = $this->_managed('fog', 'kea');
        } else {
            $dhcp6 = $none;
        }
        // DNS.
        if (!$known) {
            $dns = $unknown;
        } elseif ('dnsmasq' === $engine
            && 'yes' === $get('DHCP_dnsmasq_dns')
            && $enabled
        ) {
            $dns = $this->_managed('fog', 'dnsmasq');
        } else {
            $dns = $none;
        }
        // Router advertisements. _dnsmasqSendsRa: DHCP6_ra set, and
        // dnsmasq is the one serving v6.
        if (!$known) {
            $ra = $unknown;
        } elseif ($servesV6 && '' !== $get('DHCP6_ra')) {
            $ra = $this->_managed('fog', 'dnsmasq', $get('DHCP6_ra'));
        } else {
            $ra = $none;
        }

        $defs = [
            ['dhcp4', 'udp', 67, $dhcp4],
            ['pxeproxy', 'udp', 4011, $pxe],
            ['dhcp6', 'udp', 547, $dhcp6],
            ['dns', 'udp', 53, $dns],
            ['tftp', 'udp', 69, $fog],
            ['http', 'tcp', 80, $fog],
            ['https', 'tcp', 443, $fog],
        ];
        $listeners = $this->listeners();
        $rows = [];
        foreach ($defs as $def) {
            list($key, $proto, $port, $managed) = $def;
            $addrs = [];
            foreach ($listeners as $l) {
                if ($l['proto'] === $proto && $l['port'] === $port) {
                    $addrs[$l['addr']] = $l['addr'];
                }
            }
            $rows[] = [
                'key' => $key,
                'proto' => $proto,
                'port' => $port,
                'listening' => [] !== $addrs,
                'addresses' => array_values($addrs),
                'managed' => $managed,
            ];
        }
        // A router advertisement is an ICMPv6 message, not a socket this
        // server holds open, so nothing here can say whether one is sent.
        $rows[] = [
            'key' => 'ra',
            'proto' => null,
            'port' => null,
            'listening' => null,
            'addresses' => [],
            'managed' => $ra,
        ];
        return $rows;
    }
    /**
     * Why the DHCP interface cannot serve FOG clients, '' when it can.
     *
     * Only when FOG manages DHCPv4 or DHCPv6: the dhcp4 or dhcp6 row of
     * services() is 'fog'. services() is reused so the v6 rule is not derived
     * a second time.
     *
     * @return array code, interface, ip. The code is '' (no problem),
     *               self::IF_MISSING, self::IF_DOWN or self::IF_NO_FOG_IP.
     *               "Down" is the admin state (IFF_UP), not the link: an
     *               unplugged cable does not make an interface down here.
     */
    public function dhcpInterfaceProblem(): array
    {
        $cfg = $this->config();
        $iface = (string)($cfg['NET_interface'] ?? '');
        $ip = (string)($cfg['NET_fog_server_ip'] ?? '');
        $out = ['code' => '', 'interface' => $iface, 'ip' => $ip];
        if ([] === $cfg || '' === $iface || '' === $ip) {
            return $out;
        }
        $managed = false;
        foreach ($this->services() as $svc) {
            if (('dhcp4' === $svc['key'] || 'dhcp6' === $svc['key'])
                && 'fog' === $svc['managed']['code']
            ) {
                $managed = true;
            }
        }
        if (!$managed) {
            return $out;
        }
        $row = null;
        foreach ($this->interfaces() as $if) {
            if ($if['name'] === $iface) {
                $row = $if;
                break;
            }
        }
        if (null === $row) {
            $out['code'] = self::IF_MISSING;
            return $out;
        }
        if (!$row['up']) {
            $out['code'] = self::IF_DOWN;
            return $out;
        }
        foreach ($row['ipv4'] as $entry) {
            // interfaces() writes "address/prefix". Only the address counts.
            if (explode('/', $entry, 2)[0] === $ip) {
                return $out;
            }
        }
        $out['code'] = self::IF_NO_FOG_IP;
        return $out;
    }
    /**
     * How full the IPv4 DHCP range is.
     *
     * Pure: the caller passes the settings and the leased addresses. The
     * range ends are compared as unsigned numbers, so a range above
     * 128.0.0.0 is right on a 32-bit PHP as well.
     *
     * @param array $config    config()
     * @param array $addresses activeAddresses('v4') of the lease manager
     *
     * @return array<string, int|string> Empty when there is no pool to show;
     *                                    else start, end, size, used, percent
     */
    public static function poolUsage(array $config, array $addresses): array
    {
        $get = function ($key) use ($config) {
            return (string)($config[$key] ?? '');
        };
        if ('yes' !== $get('DHCP_enabled')) {
            return [];
        }
        // A proxy hands out no address.
        if ('dnsmasq' === strtolower($get('DHCP_engine'))
            && 'yes' === $get('DHCP_proxy')
        ) {
            return [];
        }
        $start = $get('DHCP_range_start');
        $end = $get('DHCP_range_end');
        $num = function ($ip) {
            if (false === filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return null;
            }
            return (float)sprintf('%u', ip2long($ip));
        };
        $lo = $num($start);
        $hi = $num($end);
        if (null === $lo || null === $hi || $lo > $hi) {
            return [];
        }
        $seen = [];
        foreach ($addresses as $addr) {
            $n = $num((string)$addr);
            if (null !== $n && $n >= $lo && $n <= $hi) {
                $seen[(string)$n] = true;
            }
        }
        $size = (int)($hi - $lo + 1);
        $used = count($seen);
        $percent = (int)floor($used * 100 / $size);
        if ($used > 0 && $percent < 1) {
            $percent = 1;
        }
        return [
            'start' => $start,
            'end' => $end,
            'size' => $size,
            'used' => $used,
            'percent' => $percent,
        ];
    }
}
