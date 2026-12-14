<?php
/**
 * The endpoint URL guard: refuses a webhook URL that reaches somewhere it must not.
 *
 * PHP version 7.4+
 *
 * @category UrlGuard
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Base\FOGBase;
use FOG\Net\NetworkServices;

/**
 * The endpoint URL guard: refuses a webhook URL that reaches somewhere it must not.
 *
 * ADR 0051 section 6 ("Endpoint URL guard"). The sender POSTs to an address an
 * administrator typed, so the URL is a server-side request forgery vector.
 * The create and edit paths call check() to refuse a bad URL early. The
 * sender calls it again before every attempt, because DNS can change after
 * the create. Both use the same function, so they cannot disagree.
 *
 * Every address the name resolves to must pass, not only the first. The
 * sender then connects to the first checked address and pins it for that
 * connection (Transport), so a second DNS answer cannot move the request.
 *
 * - Always refused: loopback (127.0.0.0/8, ::1), link-local (169.254.0.0/16,
 *   fe80::/10), unspecified (0.0.0.0, ::). An IPv4-mapped IPv6 address
 *   (::ffff:0:0/96) is judged by the IPv4 address inside it. So are the
 *   deprecated IPv4-compatible form (::/96) and the NAT64 prefix
 *   (64:ff9b::/96). Legacy IPv4 spellings (127.1, 2130706433, 0x7f.1,
 *   0177.0.0.1) are read the way inet_aton() reads them, because a client
 *   library would connect to them.
 * - This server's own addresses are refused unless FOG_WEBHOOK_ALLOW_SELF is
 *   1. They are the addresses FOG_WEB_HOST resolves to plus every address on
 *   the server's interfaces (net_get_interfaces()).
 * - RFC 1918, ULA fc00::/7 and 100.64.0.0/10 are refused only when
 *   FOG_WEBHOOK_ALLOW_PRIVATE is 0. The default allows them, because FOG
 *   integrations run on the LAN.
 *
 * "This server's own addresses" covers four sources:
 *   (a) the addresses FOG_WEB_HOST resolves to;
 *   (b) every address on the server's interfaces;
 *   (c) NET_extra_server_ips in /opt/fog/.fognetwork: the installer's copy of
 *       the --extra-server-ip values, which exist only in .fogsettings (a
 *       credential file PHP must not read). It covers an address that is on
 *       no interface, such as one that exists only through NAT;
 *   (d) every address each name in NET_extra_server_names (the DNS Names
 *       page), PKI_san_dns_names (the installer's SAN names, including
 *       --extra-server-name; a "*." wildcard entry is skipped) and
 *       NET_hostname resolves to.
 * (c) and (d) are read through NetworkServices::rawConfig(), entry by entry:
 * the lists are split on whitespace and commas, one trailing dot is trimmed,
 * and a bad entry is skipped alone, so it cannot drop the good ones. A
 * missing or unreadable .fognetwork adds nothing, and logs nothing.
 *
 * FAILS OPEN on a name: a self name that does not resolve adds no address,
 * because failing closed would refuse every webhook on a server whose own
 * hostname is not in DNS; the sender logs those names once per pass.
 * The set is cached until resetCache() (the sender resets it each pass), so a
 * name resolves once per pass and not once per URL.
 *
 * The resolver and the setting reads are replaceable so a test never
 * touches real DNS or the database.
 *
 * @category UrlGuard
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UrlGuard
{
    /**
     * A test replaces the name lookup with callable(string $host): string[].
     * Null means real DNS.
     *
     * @var callable|null
     */
    public static $resolver = null;

    /**
     * A test replaces the interface address list with callable(): string[].
     * Null means net_get_interfaces().
     *
     * @var callable|null
     */
    public static $interfaces = null;

    /**
     * A test points the guard at a .fognetwork file. Null means the
     * installed one (/opt/fog/.fognetwork, through NetworkServices).
     *
     * @var string|null
     */
    public static $networkFile = null;

    /**
     * The own-address set, built once and kept until resetCache().
     *
     * @var array|null
     */
    private static $_own = null;

    /**
     * The self names that resolved to nothing while $_own was built.
     *
     * @var string[]
     */
    private static $_unresolved = [];

    /**
     * Drops the cached own-address set and the unresolved-name list. The
     * sender calls it at the start of every pass.
     *
     * @return void
     */
    public static function resetCache()
    {
        self::$_own = null;
        self::$_unresolved = [];
    }

    /**
     * The self names that resolved to nothing since the last resetCache().
     * Empty until a check() needed the own-address set.
     *
     * @return string[]
     */
    public static function unresolvedNames()
    {
        return self::$_unresolved;
    }

    /**
     * A test replaces the settings with [name => value]. A name that is not
     * in the list is read from globalSettings.
     *
     * @var array
     */
    public static $settings = [];

    /**
     * Checks one URL.
     *
     * @param string $url The endpoint URL.
     *
     * @return array{ok: bool, reason: string, addresses: array} The
     *               verdict, the refusal reason ('' when ok) and every
     *               address that was checked, in the order resolved.
     */
    public static function check($url)
    {
        $url = (string)$url;
        // Whitespace and control characters never belong in a URL. curl
        // would trim or reinterpret them, so the checked text and the
        // connected text could differ.
        if (1 === preg_match('/[\x00-\x20\x7f]/', $url)) {
            return self::_refuse(_('The URL is not a valid web address'));
        }
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host'])) {
            return self::_refuse(_('The URL is not a valid web address'));
        }
        // The authority is the text between "//" and the first of / ? #.
        // curl URL-decodes the host ("%6cocalhost" is localhost), so a
        // percent sign here would send the request to a name this guard
        // never resolved. Userinfo ("a@b") is refused outright: a webhook
        // URL needs none, and a parser disagreement over "@" is the classic
        // way to point the check and the connect at different hosts.
        $authority = (string)preg_replace(
            '~^[^:/?#]*://([^/?#]*).*$~s',
            '$1',
            $url
        );
        if (false !== strpos($authority, '@')
            || false !== strpos($authority, '%')
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return self::_refuse(_('The URL holds an address that is not valid'));
        }
        $scheme = strtolower((string)$parts['scheme']);
        if ('http' !== $scheme && 'https' !== $scheme) {
            return self::_refuse(_('The URL must start with http:// or https://'));
        }
        $host = trim((string)$parts['host'], '[]');
        if ('' === $host) {
            return self::_refuse(_('The URL is not a valid web address'));
        }
        $literal = self::_literal($host);
        if (false === $literal) {
            return self::_refuse(_('The URL holds an address that is not valid'));
        }
        if (null !== $literal) {
            $found = [$literal];
        } else {
            // A name must be a plain DNS name. Anything else (an IDN that
            // is not in punycode, a stray character) is a spelling curl
            // might read differently from the resolver.
            if (!self::_validName($host)) {
                return self::_refuse(_('The URL holds an address that is not valid'));
            }
            $found = self::_lookup($host);
            if ([] === $found) {
                return self::_refuse(_('The URL name does not resolve'));
            }
        }
        $addresses = [];
        $packed = [];
        foreach ($found as $ip) {
            $bin = @inet_pton($ip);
            if (false === $bin) {
                continue;
            }
            $addresses[] = (string)inet_ntop($bin);
            $packed[] = self::_unmap($bin);
        }
        if ([] === $packed) {
            return self::_refuse(_('The URL name does not resolve'));
        }
        // Every address, not the first: one bad answer in a list is enough.
        foreach ($packed as $i => $bin) {
            $class = self::_classify($bin);
            if ('public' === $class || 'private' === $class) {
                continue;
            }
            return self::_refuse(self::_classReason($class, $addresses[$i]), $addresses);
        }
        if (!self::_flag('FOG_WEBHOOK_ALLOW_SELF', false)) {
            $own = self::_ownAddresses();
            foreach ($packed as $i => $bin) {
                if (isset($own[bin2hex($bin)])) {
                    return self::_refuse(
                        sprintf(
                            _('The URL points at this server (%s)'),
                            $addresses[$i]
                        ),
                        $addresses
                    );
                }
            }
        }
        if (!self::_flag('FOG_WEBHOOK_ALLOW_PRIVATE', true)) {
            foreach ($packed as $i => $bin) {
                if ('private' === self::_classify($bin)) {
                    return self::_refuse(
                        sprintf(
                            _('The URL points at a private network address (%s)'),
                            $addresses[$i]
                        ),
                        $addresses
                    );
                }
            }
        }
        return ['ok' => true, 'reason' => '', 'addresses' => $addresses];
    }

    /**
     * A refusal.
     *
     * @param string $reason    Why.
     * @param array  $addresses What was checked so far.
     *
     * @return array
     */
    private static function _refuse($reason, array $addresses = [])
    {
        return ['ok' => false, 'reason' => $reason, 'addresses' => $addresses];
    }

    /**
     * The reason text for an always-refused class.
     *
     * @param string $class   loopback, linklocal or unspecified.
     * @param string $address The address, for the message.
     *
     * @return string
     */
    private static function _classReason($class, $address)
    {
        if ('loopback' === $class) {
            return sprintf(_('The URL points at a loopback address (%s)'), $address);
        }
        if ('linklocal' === $class) {
            return sprintf(_('The URL points at a link-local address (%s)'), $address);
        }
        return sprintf(_('The URL points at an unspecified address (%s)'), $address);
    }

    /**
     * A setting read as a flag.
     *
     * @param string $name    The setting.
     * @param bool   $default The value when the setting is empty.
     *
     * @return bool
     */
    private static function _flag($name, $default)
    {
        $value = array_key_exists($name, self::$settings) ?
            self::$settings[$name] :
            FOGBase::getSetting($name);
        if (null === $value || '' === (string)$value) {
            return $default;
        }
        return '1' === trim((string)$value);
    }

    /**
     * The host as an address, when it is spelled as one.
     *
     * @param string $host The URL host, brackets removed.
     *
     * @return string|false|null The normalized address; null when the host
     *                           is a name; false when it looks like an
     *                           address and is not a valid one.
     */
    private static function _literal($host)
    {
        if (false !== strpos($host, ':')) {
            // A zone id (fe80::1%eth0) is not an address the sender can
            // pin, and it is always link-local anyway.
            return false !== @inet_pton($host) ? $host : false;
        }
        $pieces = explode('.', $host);
        if (count($pieces) > 4) {
            return null;
        }
        $nums = [];
        foreach ($pieces as $piece) {
            if (1 !== preg_match('/^(?:0x[0-9a-f]*|[0-9]+)$/i', $piece)) {
                // A letter outside a hex prefix: this is a name.
                return null;
            }
            $nums[] = $piece;
        }
        // inet_aton(): decimal, 0-prefixed octal, 0x-prefixed hex. The last
        // part fills every byte that is left.
        $values = [];
        foreach ($nums as $n) {
            if (1 === preg_match('/^0x/i', $n)) {
                $hex = substr($n, 2);
                $v = '' === $hex ? 0 : (1 === preg_match('/^[0-9a-f]+$/i', $hex) ?
                    hexdec($hex) : false);
            } elseif (strlen($n) > 1 && '0' === $n[0]) {
                $v = 1 === preg_match('/^[0-7]+$/', $n) ? octdec($n) : false;
            } else {
                $v = (int)$n;
            }
            if (false === $v || $v > 4294967295) {
                return false;
            }
            $values[] = $v;
        }
        $last = array_pop($values);
        $left = 4 - count($values);
        if ($last >= (1 << (8 * $left))) {
            return false;
        }
        $addr = 0;
        foreach ($values as $i => $v) {
            if ($v > 255) {
                return false;
            }
            $addr |= $v << (8 * (3 - $i));
        }
        $addr |= $last;
        return long2ip($addr);
    }

    /**
     * Is this a valid DNS name: labels of 1 to 63 characters from
     * [A-Za-z0-9-], no leading or trailing hyphen, at most 253 characters,
     * and one optional trailing dot. An IDN passes only as punycode (xn--).
     *
     * @param string $host The host, brackets removed.
     *
     * @return bool
     */
    private static function _validName($host)
    {
        if ('.' === substr($host, -1)) {
            $host = substr($host, 0, -1);
        }
        if ('' === $host || strlen($host) > 253) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if (1 !== preg_match(
                '/^(?!-)[A-Za-z0-9-]{1,63}(?<!-)$/',
                $label
            )) {
                return false;
            }
        }
        return true;
    }

    /**
     * Every A and AAAA address of a name.
     *
     * @param string $host The name.
     *
     * @return string[]
     */
    private static function _lookup($host)
    {
        if (null !== self::$resolver) {
            return array_values((array)call_user_func(self::$resolver, $host));
        }
        $found = [];
        // gethostbynamel() honors /etc/hosts and nsswitch, like the connect
        // will. dns_get_record() adds the AAAA answers it cannot give.
        $v4 = @gethostbynamel($host);
        foreach ((array)$v4 as $ip) {
            $found[] = $ip;
        }
        $v6 = @dns_get_record(rtrim($host, '.') . '.', DNS_AAAA);
        foreach ((array)$v6 as $rec) {
            if (isset($rec['ipv6'])) {
                $found[] = $rec['ipv6'];
            }
        }
        return array_values(array_unique($found));
    }

    /**
     * The class of one address in text form, with an IPv4-mapped IPv6 address
     * taken as its IPv4 address.
     *
     * The one rule check() uses, for a caller that has the address already
     * (the puller of ADR 0055 resolves the name itself and pins the address).
     *
     * @param string $ip An IPv4 or IPv6 address.
     *
     * @return string|null loopback, linklocal, unspecified, private or public;
     *                     null when $ip is not an address.
     */
    public static function addressClass($ip)
    {
        $bin = filter_var($ip, FILTER_VALIDATE_IP) ? @inet_pton($ip) : false;
        if (false === $bin) {
            return null;
        }
        return self::_classify(self::_unmap($bin));
    }

    /**
     * Turns an address that carries an IPv4 address into that IPv4 address.
     *
     * @param string $bin A packed address, 4 or 16 bytes.
     *
     * @return string The packed IPv4 address, or $bin unchanged.
     */
    private static function _unmap($bin)
    {
        if (16 !== strlen($bin)) {
            return $bin;
        }
        $head = substr($bin, 0, 12);
        // ::ffff:a.b.c.d (mapped), ::a.b.c.d (compatible) and 64:ff9b::/96
        // (NAT64) each carry an IPv4 address in the last 4 bytes.
        if ($head === str_repeat("\0", 10) . "\xff\xff"
            || $head === str_repeat("\0", 12)
            || $head === "\x00\x64\xff\x9b" . str_repeat("\0", 8)
        ) {
            $v4 = substr($bin, 12, 4);
            // :: and ::1 are not IPv4-compatible addresses. They stay as
            // they are so the 16 byte classes below see them.
            if ($head === str_repeat("\0", 12) && "\0\0\0\1" === $v4) {
                return $bin;
            }
            if ($head === str_repeat("\0", 12) && "\0\0\0\0" === $v4) {
                return $bin;
            }
            return $v4;
        }
        return $bin;
    }

    /**
     * The class of a packed address.
     *
     * @param string $bin A packed address, after _unmap().
     *
     * @return string loopback, linklocal, unspecified, private or public.
     */
    private static function _classify($bin)
    {
        if (4 === strlen($bin)) {
            $a = ord($bin[0]);
            $b = ord($bin[1]);
            if (0 === $a) {
                // 0.0.0.0/8: "this network". 0.0.0.0 itself reaches this
                // host on Linux, so the whole block is refused.
                return 'unspecified';
            }
            if (127 === $a) {
                return 'loopback';
            }
            if (169 === $a && 254 === $b) {
                return 'linklocal';
            }
            if (10 === $a
                || (172 === $a && $b >= 16 && $b <= 31)
                || (192 === $a && 168 === $b)
                || (100 === $a && $b >= 64 && $b <= 127)
            ) {
                return 'private';
            }
            return 'public';
        }
        if ($bin === str_repeat("\0", 16)) {
            return 'unspecified';
        }
        if ($bin === str_repeat("\0", 15) . "\1") {
            return 'loopback';
        }
        $first = ord($bin[0]);
        $second = ord($bin[1]);
        if (0xfe === $first && 0x80 === ($second & 0xc0)) {
            return 'linklocal';
        }
        if (0xfc === ($first & 0xfe)) {
            return 'private';
        }
        return 'public';
    }

    /**
     * The unchecked lines of .fognetwork, through the one reader the Network
     * pages use. The guard checks each entry itself.
     *
     * @return array [] when the file is missing or unreadable.
     */
    private static function _networkConfig()
    {
        // NetworkServices builds its default path from FOG_BASE_DIR, which
        // a bare test run may not define: then there is no file to read.
        if (null === self::$networkFile && !defined('FOG_BASE_DIR')) {
            return [];
        }
        return (new NetworkServices(
            '/sys/class/net',
            '/proc/net',
            self::$networkFile
        ))->rawConfig();
    }

    /**
     * The entries of one list value of .fognetwork that pass a check.
     *
     * Split on whitespace and commas (the CA prompt writes free text). One
     * trailing dot is trimmed from a name. A bad entry is skipped alone.
     *
     * @param string $value The raw value.
     * @param bool   $names True for host names, false for IP addresses.
     *
     * @return string[]
     */
    private static function _entries($value, $names)
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $e) {
            if ($names) {
                // "*.example.org" names no one host: _validName() refuses it.
                $e = '.' === substr($e, -1) ? substr($e, 0, -1) : $e;
                if (!self::_validName($e)) {
                    continue;
                }
            } elseif (false === filter_var($e, FILTER_VALIDATE_IP)) {
                continue;
            }
            $out[] = $e;
        }
        return $out;
    }

    /**
     * This server's own addresses, as a set keyed by packed hex.
     *
     * @return array
     */
    private static function _ownAddresses()
    {
        if (null === self::$_own) {
            self::$_own = self::_buildOwn();
        }
        return self::$_own;
    }

    /**
     * The addresses of one self name. A name that resolves to nothing adds
     * none (fail open, see the class docblock) and is noted for the log.
     *
     * @param string $name The name.
     *
     * @return string[]
     */
    private static function _selfLookup($name)
    {
        $found = self::_lookup($name);
        if ([] === $found) {
            self::$_unresolved[] = $name;
        }
        return $found;
    }

    /**
     * Builds the own-address set. Called once per cache, by _ownAddresses().
     *
     * @return array
     */
    private static function _buildOwn()
    {
        $ips = [];
        $web = trim((string)(
            array_key_exists('FOG_WEB_HOST', self::$settings) ?
            self::$settings['FOG_WEB_HOST'] :
            FOGBase::getSetting('FOG_WEB_HOST')
        ));
        if ('' !== $web) {
            $literal = self::_literal(trim($web, '[]'));
            if (is_string($literal)) {
                $ips[] = $literal;
            } elseif (null === $literal) {
                foreach (self::_selfLookup($web) as $ip) {
                    $ips[] = $ip;
                }
            }
        }
        if (null !== self::$interfaces) {
            foreach ((array)call_user_func(self::$interfaces) as $ip) {
                $ips[] = $ip;
            }
        } elseif (function_exists('net_get_interfaces')) {
            foreach ((array)@net_get_interfaces() as $iface) {
                foreach ((array)($iface['unicast'] ?? []) as $uni) {
                    if (isset($uni['address'])) {
                        // fe80::1%eth0 carries a zone: drop it.
                        $ips[] = (string)strstr($uni['address'] . '%', '%', true);
                    }
                }
            }
        }
        // The installer's --extra-server-ip copy and the DNS Names page's
        // names (see the class docblock). Both are optional: with no
        // readable .fognetwork rawConfig() answers [] and nothing is added.
        // Each list is read entry by entry: one bad entry is skipped alone.
        $net = self::_networkConfig();
        foreach (self::_entries((string)($net['NET_extra_server_ips'] ?? ''), false) as $ip) {
            $ips[] = $ip;
        }
        // The names this server answers to: the DNS Names page's list, the
        // installer's SAN name list (--extra-server-name and the like) and
        // the server's own host name. A wildcard entry ("*.example.org") names
        // no one host, so it is skipped.
        $names = [];
        foreach (['NET_extra_server_names', 'PKI_san_dns_names', 'NET_hostname'] as $key) {
            $names = array_merge($names, self::_entries((string)($net[$key] ?? ''), true));
        }
        foreach (array_unique($names) as $name) {
            foreach (self::_selfLookup($name) as $ip) {
                $ips[] = $ip;
            }
        }
        $set = [];
        foreach ($ips as $ip) {
            $bin = @inet_pton((string)$ip);
            if (false !== $bin) {
                $set[bin2hex(self::_unmap($bin))] = true;
            }
        }
        return $set;
    }
}
