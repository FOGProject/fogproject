<?php
/**
 * The fogpin= kernel argument the boot menus hand FOS
 *
 * PHP version 7.4+
 *
 * @category FosTlsPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

/**
 * The fogpin= kernel argument the boot menus hand FOS
 *
 * Its own class, with no parent, because it needs nothing from FOGBase: it
 * reads a TLS key and hashes it, and both boot menus call it the same way.
 *
 * @category FosTlsPin
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosTlsPin
{
    /**
     * The fogpin= kernel argument for FOS, or '' when there is none to give.
     *
     * FOS used to call this server with curl -k on every request. It now
     * verifies the server's TLS key against fogpin= (fos#102, fos ADR-0020),
     * because a FOG server's certificate is usually signed by the CA the
     * installer generated, and no CA bundle in the init carries that CA. The
     * pin is the base64 SHA-256 of the served certificate's
     * SubjectPublicKeyInfo, which is what curl --pinnedpubkey takes.
     *
     * The key is read from the server as a client sees it, at each render,
     * so a renewed or replaced certificate needs no other step. It is read
     * only when the host in $web resolves to an address on THIS machine. A
     * connection to a local address never leaves the box, so no network
     * attacker can answer it, and a poisoned name lookup that points
     * elsewhere is refused rather than pinned. A reverse proxy or a web host
     * that is another machine gets no pin either: FOS then falls back to its
     * CA bundle. A wrong pin would stop every task; a missing one costs only
     * the stronger check.
     *
     * The key is read at that address, not over loopback. The installer's
     * nginx vhost listens on <server ip>:443 only (lib/common/functions.sh),
     * so 127.0.0.1:443 answers nothing there, and an earlier loopback read
     * meant no nginx install ever sent a pin.
     *
     * Plain http has no key to pin.
     *
     * This is the local-pin-only form, kept for its test. The kernel line
     * uses kernelWeb().
     *
     * @param string $web the web= URL the kernel line carries
     *
     * @return string ' fogpin=<base64>' or ''
     */
    public static function arg($web)
    {
        $local = self::localPin($web);
        if ('' === $local) {
            return '';
        }
        return ' fogpin=' . $local;
    }

    /**
     * The web= URL and the fogpin= argument for the FOS kernel line.
     *
     * The boot menus use this, not arg(), for the kernel line. A storage
     * node renders the menu for a host too, and it follows the scheme of the
     * request it got (http, from the node's default.ipxe), and arg() pins
     * only a web host on THIS machine. So a node's kernel line carried
     * web=http://<main server>/ and no pin, and FOS refused to fetch the
     * scripts it runs as root (#2906). When the web host is another machine
     * that the database names as a storage node with a stored tlsPin, the
     * line now gets https and that pin, as the main server's own line does.
     * When the web host is THIS machine and the URL is http, the line gets
     * the https form and this machine's own pin, if it serves a key there
     * (#2935).
     *
     * Trust: the pin is the one the main server stored for that node. It is
     * given only when all hold: the host is an IP literal (a name can resolve
     * differently here and on the master, as in Service/MasterPin), not an
     * address on this machine (localPin() handles that), not loopback, and
     * enabled node rows at that address (compared as packed addresses, so
     * IPv6 spellings match) give exactly ONE distinct stored pin of the right
     * shape. Anything else returns the URL unchanged and no pin.
     *
     * @param string $web the web= URL the kernel line would carry
     * @param array  $io  seams: isLocal(ip), localPin(url), nodePins(ip)
     *
     * @return array [the web= URL, ' fogpin=<base64>' or '']
     */
    public static function kernelWeb($web, array $io = []): array
    {
        $io += self::_kernelWebIo();
        $web = (string)$web;
        $local = (string)$io['localPin']($web);
        if ('' !== $local) {
            return [$web, ' fogpin=' . $local];
        }
        $parts = parse_url($web);
        if (!is_array($parts) || empty($parts['host'])) {
            return [$web, ''];
        }
        /*
         * The main server's own line over http (#2935). The installer's
         * default for a server addressed by IP with a private CA is http
         * netboot and https web, so boot.php arrives over http and $web is
         * http://<this server>/. localPin() pins https only, so the line
         * carried no pin and FOS refused its scripts. Try the https form of
         * the same URL: localPin() still pins only a key this machine serves
         * at a local address, so this is the line an https fetch gets. Only
         * the default port (none, or 80) is mapped to 443; another http
         * port says nothing about where https listens. A loopback literal is
         * left alone, as the node path below leaves it: FOS cannot reach the
         * server at 127.0.0.1 or ::1, so a pin there helps nothing.
         */
        // One loopback test for both paths below, so the two cannot drift.
        $host = trim($parts['host'], '[]');
        $isIp = (bool)filter_var($host, FILTER_VALIDATE_IP);
        $loopback = $isIp && self::isLoopback($host);
        if ('http' === strtolower($parts['scheme'] ?? '')
            && (!isset($parts['port']) || 80 === (int)$parts['port'])
            && !$loopback
        ) {
            $https = 'https://' . $parts['host'] . ($parts['path'] ?? '');
            $own = (string)$io['localPin']($https);
            if ('' !== $own) {
                return [$https, ' fogpin=' . $own];
            }
        }
        if (!$isIp
            || $loopback
            || $io['isLocal']($host)
        ) {
            return [$web, ''];
        }
        $pins = [];
        foreach ((array)$io['nodePins']($host) as $pin) {
            if (self::isPin($pin)) {
                $pins[$pin] = true;
            }
        }
        if (1 !== count($pins)) {
            return [$web, ''];
        }
        $url = 'https://'
            . (false !== strpos($host, ':') ? "[$host]" : $host)
            . (isset($parts['port']) ? ':' . (int)$parts['port'] : '')
            . ($parts['path'] ?? '');
        return [$url, ' fogpin=' . key($pins)];
    }

    /**
     * The default seams of kernelWeb().
     *
     * nodePins() reads ENABLED storage node rows whose ip is the same
     * address (inet_pton, so spellings of one IPv6 address match) and returns
     * their stored tlsPin values.
     *
     * @return array
     */
    private static function _kernelWebIo(): array
    {
        return [
            'isLocal' => function (string $ip): bool {
                return self::isLocalAddress($ip);
            },
            'localPin' => function (string $url): string {
                return self::localPin($url);
            },
            'nodePins' => function (string $ip): array {
                $want = inet_pton($ip);
                $pins = [];
                $rows = \FOG\Router\Route::getList(
                    'storagenode',
                    ['isEnabled' => 1]
                );
                foreach ((array)$rows as $row) {
                    $have = @inet_pton(trim((string)($row->ip ?? ''), '[]'));
                    // The isEnabled re-check stays: the trust decision must not
                    // widen if the getList filter above is ever loosened.
                    if (false === $have
                        || $have !== $want
                        || '1' !== (string)($row->isEnabled ?? '')
                    ) {
                        continue;
                    }
                    $pins[] = (string)($row->tlsPin ?? '');
                }
                return $pins;
            },
        ];
    }

    /**
     * Whether an IP literal is loopback: 127.0.0.0/8 or ::1.
     *
     * @param string $ip an IP literal
     *
     * @return bool
     */
    public static function isLoopback(string $ip): bool
    {
        $bin = inet_pton($ip);
        if (false === $bin) {
            return false;
        }
        if (4 === strlen($bin)) {
            return 127 === ord($bin[0]);
        }
        return inet_pton('::1') === $bin;
    }

    /**
     * The bare pin of the key this machine serves at a URL, or ''.
     *
     * The same read as arg(), without the ' fogpin=' prefix, so a caller
     * that is not a kernel line can use it. It answers '' for the same
     * cases: plain http, a host that does not resolve to an address on THIS
     * machine, and a server that presents no key.
     *
     * @param string $web an https URL
     *
     * @return string the base64 SHA-256, or ''
     */
    public static function localPin($web)
    {
        $parts = parse_url((string)$web);
        if (!is_array($parts)
            || 'https' !== strtolower($parts['scheme'] ?? '')
            || empty($parts['host'])
        ) {
            return '';
        }
        $host = trim($parts['host'], '[]');
        $port = (int)($parts['port'] ?? 443);
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!self::isLocalAddress($ip)) {
            return '';
        }
        return self::_servedKeyPin($ip, $port, $host);
    }

    /**
     * Express a SHA-256 pin in the lowercase hex format used by fog-agent.
     *
     * @param string $pin the base64 SHA-256 pin
     *
     * @return string the same digest in hex, or ''
     */
    public static function pinHex(string $pin): string
    {
        return self::isPin($pin) ? bin2hex(base64_decode($pin)) : '';
    }

    /**
     * The bare pin of the key a REMOTE server presents, or ''.
     *
     * The first look at another FOG server's key, which an admin compares with
     * the pin its Certificates page shows before the puller trusts it (ADR
     * 0055, trust on first use). Unlike localPin() it reads a key that is NOT
     * on this machine, so the URL must pass RemotePull::urlAllowed() (https,
     * no userinfo, no loopback, link-local or unspecified address), and the
     * connection goes to the address that check resolved, so a second name
     * lookup cannot point it elsewhere. It opens a TLS socket only and never
     * sends an HTTP request. Verification is off: the pin is what is read.
     *
     * @param string $url     the source's https web root
     * @param int    $timeout connect timeout in seconds
     *
     * @return string the base64 SHA-256, or ''
     */
    public static function remotePin(string $url, int $timeout = 10): string
    {
        $checked = \FOG\Service\RemotePull::urlAllowed($url);
        if (null === $checked) {
            return '';
        }
        return self::pinAt($checked, $timeout);
    }

    /**
     * The bare pin of the key served at an address RemotePull::urlAllowed()
     * already resolved, or ''. A caller that checks the resolved address
     * itself (the storage node page refuses this server) reads the key from
     * that same address, so a second name lookup cannot move the read.
     *
     * @param array $checked urlAllowed()'s answer: ip, port and host
     * @param int   $timeout connect timeout in seconds
     *
     * @return string the base64 SHA-256, or ''
     */
    public static function pinAt(array $checked, int $timeout = 10): string
    {
        return self::_servedKeyPin(
            $checked['ip'],
            $checked['port'],
            $checked['host'],
            (int)$timeout
        );
    }

    /**
     * The pin of the public key in a certificate request, or ''.
     *
     * service/nodecert.php saves this to the node's tlsPin when it issues the
     * node's web certificate. The certificate carries the CSR's key, so this
     * is the pin of the certificate the node will serve.
     *
     * @param string $csr a PEM certificate request
     *
     * @return string the base64 SHA-256 of the SubjectPublicKeyInfo, or ''
     */
    public static function pinOfCsr($csr)
    {
        $pub = openssl_csr_get_public_key((string)$csr);
        $details = $pub ? openssl_pkey_get_details($pub) : false;
        if (!is_array($details) || empty($details['key'])) {
            return '';
        }
        return self::_pinOfPem($details['key']);
    }

    /**
     * The shape of a pin: the base64 of a SHA-256, as curl --pinnedpubkey
     * takes it. D makes $ end the string: without it a trailing newline
     * matches here, and FOS, whose regex has no such allowance, refuses
     * the pin.
     *
     * @var string
     */
    const PIN_PATTERN = '#^[A-Za-z0-9+/]{43}=$#D';

    /**
     * Whether a value has the shape of a pin.
     *
     * @param mixed $pin the value to test
     *
     * @return bool
     */
    public static function isPin($pin)
    {
        return is_string($pin) && 1 === preg_match(self::PIN_PATTERN, $pin);
    }

    /**
     * Whether a host name or address belongs to this machine.
     *
     * @param string $host an address, or a name that resolves to one
     *
     * @return bool
     */
    public static function isLocalHost($host)
    {
        $ip = filter_var($host, FILTER_VALIDATE_IP)
            ? $host
            : gethostbyname((string)$host);
        return self::isLocalAddress($ip);
    }

    /**
     * Whether an address belongs to this machine: ownsAddress(), for a value
     * that can be a host name that did not resolve.
     *
     * localPin() trusts the key it reads at such an address, so an address of
     * another machine must never pass.
     *
     * @param string $ip the address to test
     *
     * @return bool
     */
    public static function isLocalAddress($ip)
    {
        return self::ownsAddress((string)$ip);
    }

    /**
     * Whether an address is on an interface of this machine, or is loopback.
     *
     * A bind cannot tell. It says yes to every address when the kernel may
     * bind an address it does not own (ip_nonlocal_bind, which the installer
     * sets for nginx with IPv6) (#3882). So a bind only answers when PHP
     * cannot list the interfaces, and only where it can tell.
     *
     * @param string $ip the address to test
     *
     * @return bool
     */
    public static function ownsAddress(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (self::isLoopback($ip)) {
            return true;
        }
        $interfaces = function_exists('net_get_interfaces') ? @net_get_interfaces() : false;
        if (!is_array($interfaces)) {
            // Documentation addresses: no machine owns one.
            $nobody = false !== strpos($ip, ':') ? '2001:db8::1' : '192.0.2.1';
            return !self::_canBind($nobody) && self::_canBind($ip);
        }
        foreach ($interfaces as $interface) {
            foreach ($interface['unicast'] ?? [] as $unicast) {
                if (isset($unicast['address']) && @inet_pton($unicast['address']) === inet_pton($ip)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether a listener can bind an address. Port 0 lets the kernel pick a
     * free port, and the socket is closed at once.
     *
     * @param string $ip a valid address
     *
     * @return bool
     */
    private static function _canBind(string $ip): bool
    {
        $target = false !== strpos($ip, ':') ? "[$ip]" : $ip;
        $sock = @stream_socket_server("tcp://$target:0", $errno, $errstr);
        if (false === $sock) {
            return false;
        }
        fclose($sock);
        return true;
    }

    /**
     * ownsAddress() for a storage node, which can have a name. Ask this before
     * a check of the node's folders on this disk.
     *
     * @param string $host an address, or a name that resolves to one
     *
     * @return bool
     */
    public static function ownsHost(string $host): bool
    {
        return self::ownsAddress(filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host));
    }

    /**
     * The base64 SHA-256 of the key a TLS server presents, or ''.
     *
     * Verification is off on purpose: this reads the key in order to pin
     * it, and the caller's local-address check is what makes it trustworthy.
     *
     * @param string $connect address to connect to
     * @param int    $port    TLS port
     * @param string $name    server name to send, so a name-based vhost
     *                        answers with the certificate FOS will see
     * @param int    $timeout connect timeout in seconds
     *
     * @return string
     */
    private static function _servedKeyPin($connect, $port, $name, $timeout = 2)
    {
        $context = stream_context_create(
            [
                'ssl' => [
                    'capture_peer_cert' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true,
                    'peer_name' => $name,
                ],
            ]
        );
        $target = false !== strpos($connect, ':') ? "[$connect]" : $connect;
        $sock = @stream_socket_client(
            sprintf('ssl://%s:%d', $target, $port),
            $errno,
            $errstr,
            $timeout,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (false === $sock) {
            return '';
        }
        $params = stream_context_get_params($sock);
        fclose($sock);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        $pub = $cert ? openssl_pkey_get_public($cert) : false;
        $details = $pub ? openssl_pkey_get_details($pub) : false;
        if (!is_array($details) || empty($details['key'])) {
            return '';
        }
        return self::_pinOfPem($details['key']);
    }

    /**
     * Save the pin of a certificate request to storage node records.
     *
     * Several records can share one machine, and the machine serves one web
     * certificate, so every record at the requester's address gets the pin.
     * A request whose key gives no pin of the right shape saves nothing.
     *
     * @param array  $nodes storage node records: set(), save()
     * @param string $csr   the PEM certificate request
     *
     * @return int how many records were saved
     */
    public static function saveForNodes(array $nodes, $csr)
    {
        $pin = self::pinOfCsr($csr);
        if (!self::isPin($pin)) {
            return 0;
        }
        $saved = 0;
        foreach ($nodes as $node) {
            $node->set('tlsPin', $pin)->save();
            $saved++;
        }
        return $saved;
    }

    /**
     * The pin of a PEM public key.
     *
     * @param string $pem the PEM of a SubjectPublicKeyInfo
     *
     * @return string the base64 SHA-256 of its DER
     */
    private static function _pinOfPem($pem)
    {
        // The PEM body IS the DER SubjectPublicKeyInfo, base64-encoded.
        $der = base64_decode(
            preg_replace('/-----[^-]+-----|\s+/', '', (string)$pem)
        );
        return base64_encode(hash('sha256', $der, true));
    }
}
