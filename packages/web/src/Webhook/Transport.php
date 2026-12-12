<?php
/**
 * The webhook HTTP send: one POST, pinned to an address that was checked.
 *
 * PHP version 7.4+
 *
 * @category Transport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

/**
 * The webhook HTTP send: one POST, pinned to an address that was checked.
 *
 * This uses curl directly and not FOGURLRequests. FOGURLRequests follows
 * redirects and relaxes TLS for FOG hosts, and the endpoint URL guard needs
 * the opposite on each point (ADR 0051 section 6):
 *
 * - The connection is pinned to the address UrlGuard checked
 *   (CURLOPT_RESOLVE), so a second DNS answer cannot move the request.
 * - Redirects are not followed, so a 3xx cannot move the request to an
 *   address that was never checked.
 * - Only http and https are allowed.
 * - The certificate and the host name are verified.
 * - The whole request has a 10 second limit, and the connect a 5 second
 *   limit.
 * - No proxy is used, whatever FOG's proxy settings say: a proxy would
 *   connect to the host name itself and skip the pin.
 * - At most the first 1 KiB of the answer is read. The transfer stops
 *   there, so a hostile endpoint cannot stream into the sender.
 *
 * It does not run the URL guard. The sender runs the guard first and passes
 * the address it got. A test can therefore point it at a local server.
 *
 * @category Transport
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Transport
{
    /**
     * The limit for the whole request, in seconds (Decision 2).
     *
     * @var int
     */
    const TIMEOUT = 10;

    /**
     * The limit for the connect, in seconds. Not above TIMEOUT.
     *
     * @var int
     */
    const CONNECT_TIMEOUT = 5;

    /**
     * How many bytes of the answer are kept.
     *
     * @var int
     */
    const BODY_CAP = 1024;

    /**
     * The curl options for one send. A method of its own so a test can read
     * every option without opening a socket.
     *
     * @param string   $url     The endpoint URL.
     * @param string   $body    The body bytes.
     * @param string[] $headers "Name: value" lines.
     * @param string   $address The checked address to connect to.
     *
     * @return array
     */
    public static function options($url, $body, array $headers, $address)
    {
        $parts = parse_url($url);
        $host = trim((string)($parts['host'] ?? ''), '[]');
        $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
        $port = (int)($parts['port'] ?? ('https' === $scheme ? 443 : 80));
        // curl wants an IPv6 address in brackets in a RESOLVE entry.
        $ip = false !== strpos($address, ':') ? "[$address]" : $address;
        return [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Expect:']),
            CURLOPT_RESOLVE => [sprintf('%s:%d:%s', $host, $port, $ip)],
            // CONNECT_TO pins by address whatever host name curl parses
            // from the URL (it URL-decodes the host, so RESOLVE alone can
            // miss). An empty host and an empty port match any.
            CURLOPT_CONNECT_TO => [sprintf('::%s:%d', $ip, $port)],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            // An empty proxy and "*" for NOPROXY: curl reads the environment
            // too (http_proxy), so both are set.
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false
        ];
    }

    /**
     * Sends one POST.
     *
     * @param string   $url     The endpoint URL.
     * @param string   $body    The body bytes.
     * @param string[] $headers "Name: value" lines.
     * @param string   $address The checked address to connect to.
     *
     * @return array{status: int, durationMs: int, body: string, error: string}
     *               status is 0 when no HTTP answer came. body is at most
     *               BODY_CAP bytes. error is a short curl error name, never
     *               a header or a secret.
     */
    public static function send($url, $body, array $headers, $address)
    {
        $kept = '';
        $capped = false;
        $ch = curl_init();
        $opts = self::options($url, $body, $headers, $address);
        // The writer keeps the first BODY_CAP bytes and then stops the
        // transfer by returning less than it was given.
        $opts[CURLOPT_WRITEFUNCTION] = static function ($c, $data) use (&$kept, &$capped) {
            $room = self::BODY_CAP - strlen($kept);
            if ($room > 0) {
                $kept .= substr($data, 0, $room);
            }
            if (strlen($kept) >= self::BODY_CAP) {
                $capped = true;
                return 0;
            }
            return strlen($data);
        };
        curl_setopt_array($ch, $opts);
        $start = microtime(true);
        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $ms = (int)round((microtime(true) - $start) * 1000);
        curl_close($ch);
        $error = '';
        // Error 23 is the write abort the cap caused on purpose. If the
        // status line arrived, it is not a failure.
        if (0 !== $errno && !($capped && 23 === $errno && $status > 0)) {
            $error = 'curl error ' . $errno;
            $status = 0;
        }
        return [
            'status' => $status,
            'durationMs' => $ms,
            'body' => $kept,
            'error' => $error
        ];
    }
}
