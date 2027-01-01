<?php
/**
 * The fog.ini that iPXE injects into WinPE for a WIM task
 *
 * PHP version 7.4+
 *
 * @category WinpeConfig
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Base\FOGBase;
use FOG\Util\ImagingEngine;

/**
 * The fog.ini that iPXE injects into WinPE for a WIM task (#3029 phase 2).
 *
 * service/winpe/config.php serves it, with no login. A WIM
 * task's boot lines fetch it as `initrd -n fog.ini <url>`, so wimboot puts it
 * in X:\Windows\System32. It tells the FOG WinPE script where the server is
 * and how to pin it:
 *
 *     [fog]
 *     web=https://<server>/fog/
 *     pin=<base64 SHA-256 of the SubjectPublicKeyInfo>
 *     protocol=1
 *     ip=<the address this request arrived on>
 *     fogmac=<the MAC of the host, as this request posted it>
 *     fogtaskid=<the ID of the task, as this request posted it>
 *     fogtoken=<the boot token this request posted>
 *
 * web and pin come from FosTlsPin::kernelWeb(), the function that builds
 * FOS's web= and fogpin= kernel arguments, so the two cannot drift. Every
 * tasked host's boot script already prints both in clear. ip= is the address
 * iPXE just connected to (see body()).
 *
 * The other lines are what iPXE posts from the boot script, because fog.ini
 * is the only file the server makes for each boot. Nothing is looked up and
 * nothing is logged: a caller learns nothing that it did not send.
 *
 * fogmac= and fogtaskid= name the host and the task that the boot script is
 * for (#4563). WinPE asks for that task only. By its network cards it could
 * get the task of another host, the owner of a shared adapter.
 *
 * fogtoken= is the boot token (BootToken) of the task of a computer with no
 * host record (#3576). service/winpe/taskinfo.php checks it. That file names
 * no host.
 *
 * Fails closed: when no https address with a pin can be given (no key, a
 * pin read that fails, two node rows with two pins), the answer is a 503
 * with no values, never an empty pin. The boot line then fails, and iPXE
 * prints the refusal instead of booting WinPE.
 *
 * @category WinpeConfig
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class WinpeConfig
{
    /**
     * The POST field and the fog.ini key of the MAC of the host (#4563).
     *
     * @var string
     */
    const MAC_FIELD = 'fogmac';
    /**
     * The POST field and the fog.ini key of the task ID, by the name that
     * service/hostinfo.php answers it with (#4563).
     *
     * @var string
     */
    const TASK_FIELD = 'fogtaskid';
    /**
     * The web= address the boot menu gives FOS before kernelWeb(): the
     * request scheme, the web host and the web root, as IpxeBootMenu builds
     * it. An IPv6 literal is bracketed. The web root keeps every segment.
     *
     * @param string $proto     http or https
     * @param mixed  $webserver FOG_WEB_HOST
     * @param mixed  $webroot   FOG_WEB_ROOT, with or without slashes
     *
     * @return string
     */
    public static function webUrl(string $proto, $webserver, $webroot): string
    {
        $bare = trim((string)$webroot, '/');
        return sprintf(
            '%s://%s/%s',
            $proto,
            FOGBase::urlHost($webserver),
            '' === $bare ? '' : $bare . '/'
        );
    }

    /**
     * The bare pin from kernelWeb()'s ' fogpin=<b64>' argument, '' when
     * it has none. The boot menu's transport guard and fog.ini both use it.
     *
     * @param string $arg the second element of FosTlsPin::kernelWeb()
     *
     * @return string
     */
    public static function barePin(string $arg): string
    {
        return (string)preg_replace('/^ fogpin=/', '', $arg);
    }

    /**
     * The address a request arrived on, as an IP literal for fog.ini's ip=,
     * or '' when it is not one. A dual-stack socket reports an IPv4 address
     * as ::ffff:a.b.c.d; that gives the IPv4 form.
     *
     * @param mixed $raw SERVER_ADDR; null or false when the server gives none
     *
     * @return string
     */
    public static function address($raw): string
    {
        $address = is_string($raw) ? $raw : '';
        if (1 === preg_match('/^::ffff:([0-9]{1,3}(?:\.[0-9]{1,3}){3})$/Di', $address, $m)) {
            $address = $m[1];
        }
        return false === filter_var($address, FILTER_VALIDATE_IP) ? '' : $address;
    }

    /**
     * The web address this request gives kernelWeb(), from FOG_WEB_HOST and
     * FOG_WEB_ROOT.
     *
     * @return string
     */
    public static function requestWeb(): string
    {
        list($webserver, $webroot) = FOGBase::getSetting(
            ['FOG_WEB_HOST', 'FOG_WEB_ROOT']
        );
        return self::webUrl((string)FOGBase::$httpproto, $webserver, $webroot);
    }

    /**
     * The checked values of fog.ini, or null when no https address with a
     * pin can be given. body() writes them, and the agent's poll sends them
     * to a host that stages WinPE locally (#3388).
     *
     * @param string $web the web address the boot menu would give FOS
     * @param array  $io  kernelWeb() seams: isLocal, localPin, nodePins
     *
     * @return array|null web, pin and protocol
     */
    public static function values(string $web, array $io = []): ?array
    {
        try {
            list($url, $arg) = FosTlsPin::kernelWeb($web, $io);
        } catch (\Throwable $e) {
            // Fail closed, and leave the cause where an admin can find it.
            error_log('FOG WinPE config: ' . FOGBase::shortName($e) . ': ' . $e->getMessage());
            return null;
        }
        $pin = self::barePin((string)$arg);
        if ('https' !== strtolower((string)parse_url((string)$url, PHP_URL_SCHEME))
            || !FosTlsPin::isPin($pin)
            || preg_match('/[\x00-\x1F\x7F]/', (string)$url)
        ) {
            return null;
        }
        return [
            'web' => (string)$url,
            'pin' => $pin,
            'protocol' => ImagingEngine::WINPE_PROTOCOLS[0]
        ];
    }

    /**
     * The HTTP status and the body for a web address.
     *
     * ip= is the address iPXE fetched this file from (#3029 U4). WinPE
     * cannot resolve some names iPXE can (Windows sends no single-label name
     * to DNS without a suffix), so the script connects to this address when
     * the name in web= does not resolve. It discloses nothing: the caller
     * just connected to it. The pin, not the address, authenticates the
     * server. No ip= line when there is no valid address.
     *
     * fogtoken= is last, and only for a value postedToken() accepts. A
     * refused body never has it. fogmac= and fogtaskid= are there only
     * together, only for values that postedTask() accepts, and never with a
     * token.
     *
     * @param string $web   the web address the boot menu would give FOS
     * @param array  $io    kernelWeb() seams: isLocal, localPin, nodePins
     * @param string $addr  the address the request arrived on, address()'s
     *                      form
     * @param string $token the boot token the request posted, postedToken()'s
     *                      form
     * @param array  $task  the MAC and the task ID the request posted
     *
     * @return array [int status, string body]
     */
    public static function body(
        string $web,
        array $io = [],
        string $addr = '',
        string $token = '',
        array $task = []
    ): array {
        // LF line ends: every machine reply passes Initiator::sanitizeOutput(),
        // which keeps one whitespace character of a run, so a CRLF would
        // arrive as LF anyway. PowerShell reads either.
        $values = self::values($web, $io);
        if (null === $values) {
            return [503, "error=no https address with a TLS pin\n"];
        }
        $ip = self::address($addr);
        $token = self::postedToken($token);
        $lines = '';
        if ('' !== $token) {
            $lines = "fogtoken=$token\n";
        } elseif ($task = self::postedTask($task[0] ?? null, $task[1] ?? null)) {
            $lines = self::MAC_FIELD . "=$task[0]\n" . self::TASK_FIELD . "=$task[1]\n";
        }
        return [
            200,
            "[fog]\n"
            . "web={$values['web']}\n"
            . "pin={$values['pin']}\n"
            . "protocol={$values['protocol']}\n"
            . ('' === $ip ? '' : "ip=$ip\n")
            . $lines,
        ];
    }

    /**
     * The posted MAC and task ID, or [] when one of them is not exactly what
     * the boot script writes. So WinPE never has half of the two.
     *
     * @param mixed $mac    the posted MAC
     * @param mixed $taskID the posted task ID
     *
     * @return array [string MAC, string task ID], or []
     */
    public static function postedTask($mac, $taskID): array
    {
        return is_string($mac) && 1 === preg_match('/\A[0-9a-f]{2}(:[0-9a-f]{2}){5}\z/', $mac)
            && is_string($taskID) && 1 === preg_match('/\A[1-9][0-9]{0,9}\z/', $taskID)
            ? [$mac, $taskID]
            : [];
    }

    /**
     * A posted boot token, or '' when the value is not exactly one.
     *
     * BootToken issues 64 lowercase hex characters. Nothing is trimmed and no
     * case is changed, so what WinPE reads is what BootToken issued.
     *
     * @param mixed $raw the posted value; null when there is none, false for
     *                   an array
     *
     * @return string
     */
    public static function postedToken($raw): string
    {
        return is_string($raw) && 1 === preg_match('/\A[0-9a-f]{64}\z/', $raw) ? $raw : '';
    }

    /**
     * Answers service/winpe/config.php. The boot token, the MAC and the task
     * ID of a POST are the only request values it reads. Not
     * BootToken::posted(): that reads the URL too, and a token must never be
     * in one.
     *
     * @return void
     */
    public static function serve(): void
    {
        // SERVER_ADDR is the web server's own socket address, not a value
        // the caller sends.
        list($code, $body) = self::body(
            self::requestWeb(),
            [],
            (string)($_SERVER['SERVER_ADDR'] ?? ''),
            self::postedToken(filter_input(INPUT_POST, 'fogtoken')),
            [filter_input(INPUT_POST, self::MAC_FIELD), filter_input(INPUT_POST, self::TASK_FIELD)]
        );
        http_response_code($code);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        echo $body;
    }
}
