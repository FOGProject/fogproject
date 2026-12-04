<?php
/**
 * The checks of the Network PXE Health page.
 *
 * PHP version 7.4+
 *
 * @category PxeHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

/**
 * Whether this server is ready to network-boot clients (#2267).
 *
 * checks() and summary() are pure. The page reads the services and the
 * files and hands them here, so every rule runs without a server and a test
 * drives it with plain arrays. fetchMenu() is the one method that does I/O:
 * the menu request, kept here so that a test drives it against a real web
 * server.
 *
 * This class returns codes, numbers and curl's own error text, never a
 * translated sentence. The page turns a code into a translated sentence.
 *
 * A pass on this page does not prove that a client boots: the client firmware,
 * the client network and the Secure Boot trust are outside this server.
 *
 * @category PxeHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class PxeHealth
{
    /**
     * The statuses, worst first. 'notchecked' is not in the list: summary()
     * counts it and never lets it decide the worst status.
     *
     * @var array
     */
    const ORDER = ['fail', 'warn', 'unknown', 'pass'];
    /**
     * The days left on the HTTPS certificate from which the check warns.
     *
     * @var int
     */
    const CERT_WARN_DAYS = 30;
    /**
     * The boot file keys, with the architecture each one is for.
     *
     * @var array
     */
    const ARCHS = ['bios', 'uefi32', 'uefi64', 'arm64'];
    /**
     * The iPXE script in the TFTP root that sends a client to boot.php.
     *
     * @var string
     */
    const DEFAULT_IPXE = 'default.ipxe';
    /**
     * The value of the cert and menu inputs when the caller did not read
     * them. The row is 'notchecked', which summary() does not count toward
     * the worst status. null means unknown or unavailable.
     *
     * @var string
     */
    const NOT_CHECKED = 'notchecked';
    /**
     * The most of the menu body that fetchMenu() keeps, in bytes.
     *
     * @var int
     */
    const MENU_BYTES = 4096;
    /**
     * The checks, in the order of the page.
     *
     * @param array $in services (NetworkServices::services() rows); tftpRoot
     *                  (path, isDir, readable); bootFiles (arch => null or
     *                  name, exists, readable, size); defaultIpxe (exists,
     *                  readable, chainsBootPhp); menu (NOT_CHECKED when not
     *                  fetched, null when unavailable, else status, ipxe,
     *                  error, noHost, badHost); fos (each: label, name,
     *                  exists, readable, size); cert (days left; NOT_CHECKED
     *                  when not read; null when unavailable)
     *
     * @return array each: key, status (pass, warn, fail, unknown or
     *               notchecked), code (the detail code) and params
     */
    public static function checks(array $in): array
    {
        $rows = [];
        foreach (self::_services((array)($in['services'] ?? [])) as $row) {
            $rows[] = $row;
        }
        $rows[] = self::_tftpRoot($in['tftpRoot'] ?? null);
        $boot = (array)($in['bootFiles'] ?? []);
        foreach (self::ARCHS as $arch) {
            $rows[] = self::_bootFile($arch, $boot[$arch] ?? null);
        }
        $rows[] = self::_defaultIpxe($in['defaultIpxe'] ?? null);
        $rows[] = self::_menu($in['menu'] ?? null);
        foreach ((array)($in['fos'] ?? []) as $file) {
            $rows[] = self::_fos((array)$file);
        }
        $rows[] = self::_cert($in['cert'] ?? null);
        $rows[] = self::_row(
            'secureboot_signatures',
            'notchecked',
            'signatures_not_checked'
        );
        return $rows;
    }
    /**
     * How many rows have each status, and the worst status.
     *
     * @param array $rows checks()
     *
     * @return array pass, warn, fail, unknown, notchecked (ints) and worst:
     *               fail, then warn, then unknown, then pass. A row that was
     *               not checked never decides it. With no row that was
     *               checked, worst is 'unknown'.
     */
    public static function summary(array $rows): array
    {
        $out = [
            'pass' => 0,
            'warn' => 0,
            'fail' => 0,
            'unknown' => 0,
            'notchecked' => 0,
            'worst' => 'unknown',
        ];
        foreach ($rows as $row) {
            $status = (string)($row['status'] ?? '');
            if (isset($out[$status]) && 'worst' !== $status) {
                $out[$status]++;
            }
        }
        foreach (self::ORDER as $status) {
            if ($out[$status] > 0) {
                $out['worst'] = $status;
                break;
            }
        }
        return $out;
    }
    /**
     * The URL of this server's iPXE menu, built as IpxeBootMenu builds it:
     * the protocol, FOG_WEB_HOST and FOG_WEB_ROOT.
     *
     * The host goes into the URL, so it must be a host name, an IPv4
     * address or an IPv6 address (bare or in brackets), with an optional
     * port: see _hostShapeOk(). A port is allowed: IpxeBootMenu puts the
     * same host:port into the URL that iPXE uses. The host and port of the
     * finished URL must then be the configured value. Anything else is
     * refused, and the page does not fetch. The caller handles an empty
     * host first: it is a different answer.
     *
     * @param string $proto the protocol of the request: http or https
     * @param string $host  FOG_WEB_HOST
     * @param string $root  FOG_WEB_ROOT
     *
     * @return string|null the URL; null when the host is refused
     */
    public static function menuUrl(string $proto, string $host, string $root): ?string
    {
        $host = trim($host);
        if (!self::_hostShapeOk($host)) {
            return null;
        }
        $bootroot = trim($root, '/');
        $url = sprintf(
            '%s://%s/%sservice/ipxe/boot.php',
            $proto,
            \FOG\Base\FOGBase::urlHost($host),
            '' === $bootroot ? '' : $bootroot . '/'
        );
        $got = parse_url($url);
        if (!is_array($got) || !isset($got['host'])) {
            return null;
        }
        $port = isset($got['port']) ? ':' . $got['port'] : '';
        $want = strtolower($host);
        // parse_url keeps an IPv6 literal's brackets; the setting may not
        // have them.
        if (strtolower($got['host'] . $port) !== $want
            && strtolower(trim($got['host'], '[]') . $port) !== $want
        ) {
            return null;
        }
        return $url;
    }
    /**
     * Whether the web host setting has a shape that iPXE can use, read the
     * same way by iPXE and by curl:
     *
     * - a dotted-quad IPv4 address, a bare IPv6 address or a bracketed
     *   IPv6 address;
     * - or an ASCII host name (letters, digits, ".", "-", "_"; punycode for
     *   an IDN) whose last label has a letter. iPXE does no IDN conversion,
     *   and a name of digits only ("127.1") is a short IPv4 form that curl
     *   reads as an address and iPXE as a name;
     * - each, except a bare IPv6 address, with an optional port 1 to 65535
     *   (no leading zero; parse_url refuses one above 65535).
     *
     * Everything else is refused, so the row says why instead of the
     * menu_no_answer row.
     *
     * @param string $host the trimmed setting
     *
     * @return bool true when the shape is allowed
     */
    private static function _hostShapeOk(string $host): bool
    {
        if (false !== filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return true;
        }
        $port = '(?::[1-9]\d{0,4})?';
        if (1 === preg_match('/^\[([^\]]+)\]' . $port . '$/', $host, $m)) {
            return false !== filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);
        }
        if (1 !== preg_match('/^([A-Za-z0-9._-]+?)' . $port . '$/', $host, $m)) {
            return false;
        }
        // A fully qualified name may end in a dot.
        $name = rtrim($m[1], '.');
        if (false !== filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return true;
        }
        $labels = explode('.', $name);
        return !in_array('', $labels, true)
            && 1 === preg_match('/[A-Za-z]/', (string)end($labels));
    }
    /**
     * The curl options of the menu request. The request must look like an
     * iPXE client: no session cookie. FOGURLRequests sends the session
     * cookie to this server's own host, and boot.php would then wait on the
     * session lock that the page request holds, so a healthy server would
     * time out. An empty CURLOPT_COOKIE stops it, because the class sets the
     * cookie only when none is given. The TLS rule is not set here: it is
     * FOGURLRequests'.
     *
     * CURLOPT_RETURNTRANSFER is false, and listed before the write function.
     * The class defaults it to true, and in curl's return mode the write
     * function is replaced, so the body would never reach it. A key given
     * here wins over the class default.
     *
     * @param callable      $write receives (curl handle, data): keeps the
     *                             first 4 KB of the body
     * @param resource|null $trace a file for curl's trace, null for none
     *
     * @return array the options
     */
    public static function menuOptions(callable $write, $trace = null): array
    {
        $options = [
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_COOKIE => '',
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => $write,
        ];
        if (null !== $trace) {
            $options[CURLOPT_VERBOSE] = true;
            $options[CURLOPT_STDERR] = $trace;
        }
        return $options;
    }
    /**
     * Fetches the iPXE menu once.
     *
     * The request has a 5 second limit, follows no redirect and keeps the
     * first 4 KB of the body. The TLS rule for this server's own host is
     * FOGURLRequests::isFogHost's.
     *
     * @param string $url the address from menuUrl()
     *
     * @return array status (0 when no answer), ipxe (true when the body
     *               starts with #!ipxe), error (text, '' for none) and
     *               bytes (how much of the body was kept)
     */
    public static function fetchMenu(string $url): array
    {
        $status = 0;
        $body = '';
        // curl writes its trace to a real file, which holds the TLS error.
        $trace = tmpfile();
        $request = new FOGURLRequests(
            function ($output, $info) use (&$status) {
                $status = (int)$info;
            }
        );
        $options = self::menuOptions(
            function ($ch, $data) use (&$body) {
                if (strlen($body) < self::MENU_BYTES) {
                    $body .= substr($data, 0, self::MENU_BYTES - strlen($body));
                }
                return strlen($data);
            },
            false === $trace ? null : $trace
        );
        $request->get($url, null, $options)->execute();
        // curl's own words, untranslated; '' when there is none.
        $error = '';
        if (0 === $status) {
            if (false !== $trace) {
                rewind($trace);
                $lines = preg_grep(
                    '/^\* .*(SSL|certificate|resolve|refused|timed out|failed)/i',
                    explode("\n", (string)stream_get_contents($trace, 65536))
                );
                if ($lines) {
                    $error = substr(trim(substr((string)end($lines), 2)), 0, 200);
                }
            }
        }
        if (false !== $trace) {
            fclose($trace);
        }
        return [
            'status' => $status,
            'ipxe' => 0 === strpos($body, '#!ipxe'),
            'error' => $error,
            'bytes' => strlen($body),
        ];
    }
    /**
     * Builds one row.
     *
     * @param string $key    the check
     * @param string $status the status
     * @param string $code   the detail code
     * @param array  $params the values of the detail
     *
     * @return array the row
     */
    private static function _row(
        string $key,
        string $status,
        string $code,
        array $params = []
    ): array {
        return [
            'key' => $key,
            'status' => $status,
            'code' => $code,
            'params' => $params,
        ];
    }
    /**
     * The TFTP, HTTP and HTTPS rows.
     *
     * @param array $services the rows of NetworkServices::services()
     *
     * @return array the rows
     */
    private static function _services(array $services): array
    {
        $found = [];
        foreach ($services as $svc) {
            $found[(string)($svc['key'] ?? '')] = $svc;
        }
        // The status of a service that does not listen. HTTPS only warns: a
        // server may serve netboot over HTTP alone.
        $rules = ['tftp' => 'fail', 'http' => 'fail', 'https' => 'warn'];
        $rows = [];
        foreach ($rules as $key => $down) {
            $svc = $found[$key] ?? null;
            if (null === $svc || !is_bool($svc['listening'] ?? null)) {
                $rows[] = self::_row($key, 'unknown', 'no_data');
            } elseif ($svc['listening']) {
                $rows[] = self::_row($key, 'pass', 'listening');
            } else {
                $rows[] = self::_row($key, $down, 'not_listening');
            }
        }
        return $rows;
    }
    /**
     * The TFTP root row.
     *
     * @param array|null $root path, isDir, readable
     *
     * @return array the row
     */
    private static function _tftpRoot($root): array
    {
        if (!is_array($root)) {
            return self::_row('tftp_root', 'unknown', 'no_data');
        }
        $path = (string)($root['path'] ?? '');
        if (empty($root['isDir'])) {
            return self::_row('tftp_root', 'fail', 'not_dir', [$path]);
        }
        if (empty($root['readable'])) {
            return self::_row('tftp_root', 'fail', 'dir_not_readable', [$path]);
        }
        return self::_row('tftp_root', 'pass', 'dir_ok', [$path]);
    }
    /**
     * The row of a file that must exist: a boot file or a FOS file.
     *
     * @param string $key  the check
     * @param array  $file name, exists, readable, size
     * @param string $miss the status of a missing or empty file
     *
     * @return array the row
     */
    private static function _file(string $key, array $file, string $miss): array
    {
        $name = (string)($file['name'] ?? '');
        if ('' === $name) {
            return self::_row($key, $miss, 'not_set');
        }
        if (empty($file['exists'])) {
            return self::_row($key, $miss, 'missing', [$name]);
        }
        $size = (int)($file['size'] ?? 0);
        if ($size <= 0) {
            return self::_row($key, $miss, 'empty', [$name]);
        }
        // The web user cannot read it. The TFTP daemon runs as another user
        // and may still serve it, so this is a warning and not a failure.
        if (empty($file['readable'])) {
            return self::_row($key, 'warn', 'not_readable', [$name]);
        }
        return self::_row($key, 'pass', 'present', [$name, $size]);
    }
    /**
     * The row of one boot file.
     *
     * @param string     $arch bios, uefi32, uefi64 or arm64
     * @param array|null $file null when the installer has not recorded the
     *                         name, else name, exists, readable, size
     *
     * @return array the row
     */
    private static function _bootFile(string $arch, $file): array
    {
        $key = 'boot_' . $arch;
        if (!is_array($file)) {
            return self::_row($key, 'unknown', 'rerun_installer');
        }
        return self::_file($key, $file, 'fail');
    }
    /**
     * The default.ipxe row.
     *
     * @param array|null $file exists, readable, chainsBootPhp
     *
     * @return array the row
     */
    private static function _defaultIpxe($file): array
    {
        if (!is_array($file)) {
            return self::_row('default_ipxe', 'unknown', 'no_data');
        }
        if (empty($file['exists'])) {
            return self::_row('default_ipxe', 'fail', 'missing', [self::DEFAULT_IPXE]);
        }
        if (empty($file['readable'])) {
            return self::_row('default_ipxe', 'warn', 'not_readable', [self::DEFAULT_IPXE]);
        }
        if (empty($file['chainsBootPhp'])) {
            return self::_row('default_ipxe', 'warn', 'no_boot_php');
        }
        return self::_row('default_ipxe', 'pass', 'chains_boot_php');
    }
    /**
     * The iPXE menu row.
     *
     * @param array|string|null $menu NOT_CHECKED when the page did not fetch
     *                                it; null when it is unavailable; else
     *                                status, ipxe, error, noHost (true when
     *                                the web host setting is empty) and
     *                                badHost (true when it was refused)
     *
     * @return array the row
     */
    private static function _menu($menu): array
    {
        if (self::NOT_CHECKED === $menu) {
            return self::_row('menu', 'notchecked', 'menu_not_checked');
        }
        if (!is_array($menu)) {
            return self::_row('menu', 'unknown', 'no_data');
        }
        if (!empty($menu['noHost'])) {
            return self::_row('menu', 'fail', 'menu_no_host');
        }
        if (!empty($menu['badHost'])) {
            return self::_row('menu', 'fail', 'menu_bad_host');
        }
        $status = (int)($menu['status'] ?? 0);
        $error = (string)($menu['error'] ?? '');
        if (200 === $status && !empty($menu['ipxe'])) {
            return self::_row('menu', 'pass', 'menu_ok', [$status]);
        }
        if (200 === $status) {
            return self::_row('menu', 'fail', 'menu_not_ipxe', [$status]);
        }
        if ('' !== $error) {
            return self::_row('menu', 'fail', 'menu_error', [$error]);
        }
        if (0 === $status) {
            return self::_row('menu', 'fail', 'menu_no_answer');
        }
        return self::_row('menu', 'fail', 'menu_status', [$status]);
    }
    /**
     * The row of one FOS kernel or init file. The 64-bit files fail when they
     * are missing. The 32-bit and ARM files only warn, as many servers have
     * no client of that kind.
     *
     * @param array $file label, name, exists, readable, size
     *
     * @return array the row
     */
    private static function _fos(array $file): array
    {
        $label = (string)($file['label'] ?? '');
        $miss = 0 === strpos($label, 'x86_64') ? 'fail' : 'warn';
        return self::_file('fos_' . $label, $file, $miss);
    }
    /**
     * The HTTPS certificate row.
     *
     * @param int|string|null $days the days left on the served leaf; null
     *                              when it could not be read; NOT_CHECKED
     *                              when the caller did not read it
     *
     * @return array the row
     */
    private static function _cert($days): array
    {
        if (self::NOT_CHECKED === $days) {
            return self::_row('cert', 'notchecked', 'cert_not_checked');
        }
        if (!is_int($days)) {
            return self::_row('cert', 'unknown', 'no_data');
        }
        if ($days <= 0) {
            return self::_row('cert', 'fail', 'cert_expired', [$days]);
        }
        if ($days <= self::CERT_WARN_DAYS) {
            return self::_row('cert', 'warn', 'cert_expires_soon', [$days]);
        }
        return self::_row('cert', 'pass', 'cert_days', [$days]);
    }
}
