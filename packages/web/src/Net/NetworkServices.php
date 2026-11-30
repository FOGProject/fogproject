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
 * "Managed by" comes from .fognetwork.pub, which the installer writes, so it
 * is a fact about what the installer last configured. A service can be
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
     * The installer's network settings file.
     *
     * @var string
     */
    private $_pubFile;
    /**
     * Builds the reader. The roots are injectable so a test can point them at
     * a captured copy of /sys and /proc.
     *
     * @param string      $sysNet  the interface directory
     * @param string      $procNet the socket table directory
     * @param string|null $pubFile the settings file, null for the installed one
     */
    public function __construct(
        string $sysNet = '/sys/class/net',
        string $procNet = '/proc/net',
        ?string $pubFile = null
    ) {
        $this->_sysNet = rtrim($sysNet, '/');
        $this->_procNet = rtrim($procNet, '/');
        $this->_pubFile = $pubFile ?? FOG_BASE_DIR . DS . '.fognetwork.pub';
    }
    /**
     * The installer's network settings.
     *
     * @return array the parsed keys, or [] when the file is unreadable
     */
    public function config(): array
    {
        if (!is_readable($this->_pubFile)) {
            return [];
        }
        $parsed = @parse_ini_file($this->_pubFile);
        return is_array($parsed) ? $parsed : [];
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
     * This server's interfaces, loopback excluded.
     *
     * @return array each: name, mac, up, ipv4, ipv6, fog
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
            $mac = '';
            $file = $this->_sysNet . '/' . $name . '/address';
            if (is_readable($file)) {
                $mac = trim((string)@file_get_contents($file));
            }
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
}
