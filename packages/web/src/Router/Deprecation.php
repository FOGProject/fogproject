<?php
/**
 * Signals that a REST API item is deprecated (ADR 0050 section 4).
 *
 * PHP version 7.4+
 *
 * @category Deprecation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;
use FOG\Items\User;

/**
 * Sets the deprecation headers on a response and logs who used the item.
 *
 * One reusable call for every later deprecation. It sends
 * `Deprecation: @<unix-time>` (RFC 9745), `Sunset: <HTTP-date>` (RFC 8594,
 * only when a removal date is decided) and `Link: <url>; rel="deprecation"`.
 * Each line of the log names the request id, the principal, the address, the
 * method, the path and the item, so an admin can run
 * `grep 'FOG API deprecated'` on the PHP error log and see which clients
 * still use the item.
 *
 * It extends FOGBase only to read the acting user. It never logs a
 * credential.
 *
 * @category Deprecation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Deprecation extends FOGBase
{
    /**
     * The items already signaled in this request.
     *
     * @var array
     */
    private static $_signaled = [];
    /**
     * Signals one deprecated item on the current response.
     *
     * Idempotent per item per request: the second call for the same item
     * sends no header and writes no line.
     *
     * @param string      $item           What is deprecated, in a few words.
     * @param int         $since          The Unix time it was deprecated.
     * @param string|null $sunsetHttpDate The removal date as an HTTP-date, or
     *                                    null when none is decided.
     * @param string      $link           The migration page.
     *
     * @return void
     */
    public static function signal($item, $since, $sunsetHttpDate, $link)
    {
        $item = (string)$item;
        if (isset(self::$_signaled[$item])) {
            return;
        }
        self::$_signaled[$item] = true;
        if (!headers_sent()) {
            self::date($since);
            if (null !== $sunsetHttpDate && '' !== $sunsetHttpDate) {
                header('Sunset: ' . $sunsetHttpDate);
            }
            // Appended: Route::emitLinkHeader() sends a Link of its own for
            // the pagination relations, and a client reads both.
            header(
                sprintf('Link: <%s>; rel="deprecation"', $link),
                false
            );
        }
        error_log(
            sprintf(
                'FOG API deprecated %s %s %s %s %s: %s',
                Problem::requestId(),
                self::_principal(),
                self::_clean((string)self::$remoteaddr),
                self::_clean((string)self::$reqmethod),
                self::_clean((string)strtok((string)self::$requesturi, '?')),
                // The item is our own text and has spaces; only a control
                // character could add a log line.
                preg_replace('/[\x00-\x1f\x7f]/', ' ', $item)
            )
        );
    }
    /**
     * The name of the acting user, or "anonymous". The user an API token
     * resolves to is the token's owner, so this is the token name's account.
     * Never a token or a password.
     *
     * @return string
     */
    private static function _principal()
    {
        $user = static::$FOGUser;
        // A request that failed or skipped sign-in carries no User here; the
        // log line then names no principal instead of failing.
        if ($user instanceof User && $user->isValid()) {
            $name = self::_clean((string)$user->get('name'));
            if ('' !== $name) {
                return $name;
            }
        }

        return 'anonymous';
    }
    /**
     * A request value for one log line: printable ASCII with no spaces, so a
     * crafted value cannot add a line or a field.
     *
     * @param string $value The value.
     *
     * @return string
     */
    private static function _clean($value)
    {
        $clean = (string)preg_replace('/[^\x21-\x7e]/', '_', (string)$value);

        return '' === $clean ? '-' : $clean;
    }
    /**
     * Queues the Deprecation date, keeping the earliest one (#3216).
     *
     * One response carries one Deprecation date (RFC 9745). When several
     * items are deprecated (plain HTTP, the unversioned prefix, a legacy
     * credential, a column key, an alias path), the earliest date is sent,
     * in whatever order they are signaled. Every sender of the header calls
     * this, so there is one rule.
     *
     * @param int $since The Unix time the item was deprecated.
     *
     * @return void
     */
    public static function date($since)
    {
        if (headers_sent()) {
            return;
        }
        $queued = null;
        foreach (headers_list() as $line) {
            if (1 === preg_match('/^Deprecation:\s*@(\d+)/i', $line, $m)) {
                $queued = (int)$m[1];
            }
        }
        if (null === $queued || (int)$since < $queued) {
            header('Deprecation: @' . (int)$since);
        }
    }
    /**
     * Sends the one `Link: <...>; rel="successor-version"` of the response.
     *
     * A later call replaces an earlier one, so the most specific successor
     * wins: an alias path replaces the unversioned prefix's same-path Link
     * with its canonical path (#3216). The other Link lines are kept.
     * Anything outside the URI characters is encoded, so a '>' or ','
     * cannot end the Link value early.
     *
     * @param string $url The successor path, already percent-encoded.
     *
     * @return void
     */
    public static function successor($url)
    {
        if (headers_sent()) {
            return;
        }
        $url = (string)preg_replace_callback(
            "#[^A-Za-z0-9\\-._~!$&'()*+;=:@/%?]#",
            static function ($m) {
                return rawurlencode($m[0]);
            },
            (string)$url
        );
        $keep = [];
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'Link:')
                && false === stripos($line, 'rel="successor-version"')
            ) {
                $keep[] = $line;
            }
        }
        header_remove('Link');
        foreach ($keep as $line) {
            header($line, false);
        }
        header('Link: <' . $url . '>; rel="successor-version"', false);
    }
}
