<?php
/**
 * Form values from an iPXE request body, with a literal plus kept
 *
 * PHP version 7.4+
 *
 * @category IpxeForm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Boot;

use FOG\Base\FOGBase;

/**
 * Form values from an iPXE request body, with a literal plus kept
 *
 * iPXE builds an application/x-www-form-urlencoded body with
 * uri_encode_string(0, ...). That field never escapes "+". iPXE always sends
 * a space as "%20", so in an iPXE body a raw "+" is always a plus. PHP decodes
 * a raw "+" as a space, so a typed "a+b" reaches $_POST, and so filter_input(),
 * as "a b" (#2445). This class reads the body itself and decodes it with
 * rawurldecode(), which leaves "+" alone.
 *
 * Use it only for values iPXE types or posts: the menu credentials, the
 * product key, the menu passwords and the session name. A browser form
 * encodes a space as "+", so a browser value must not be read here.
 *
 * @category IpxeForm
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class IpxeForm
{
    /**
     * The stream the body is read from. A test points it at a file.
     *
     * @var string
     */
    public static $source = 'php://input';
    /**
     * The parsed body, or null when it is not read yet.
     *
     * @var array|null
     */
    private static $_body = null;
    /**
     * The source $_body was read from.
     *
     * @var string|null
     */
    private static $_bodySource = null;

    /**
     * Parses a form-urlencoded body, decoding with rawurldecode().
     *
     * Splits on "&", then each pair at its first "=". A pair with no "=" has
     * the value ''. A pair with an empty key is skipped. The last pair of a
     * key wins. Keys are plain: there is no "[]" handling.
     *
     * @param string $body the raw request body
     *
     * @return array key => value
     */
    public static function parse(string $body): array
    {
        $values = [];
        foreach (explode('&', $body) as $pair) {
            $at = strpos($pair, '=');
            $key = false === $at ? $pair : substr($pair, 0, $at);
            $value = false === $at ? '' : substr($pair, $at + 1);
            $key = rawurldecode($key);
            if ('' === $key) {
                continue;
            }
            $values[$key] = rawurldecode($value);
        }

        return $values;
    }

    /**
     * Reads one form value, exactly as sent.
     *
     * A POST with a urlencoded body is read from the body, so a "+" stays a
     * "+". Any other request falls back to FOGBase::rawRequestParam(). The
     * value is not trimmed and keeps NUL bytes, as rawRequestParam() does.
     *
     * @param string $key     the field name
     * @param mixed  $default returned when the field is absent
     *
     * @return mixed
     */
    public static function param(string $key, $default = null)
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $type = (string)($_SERVER['CONTENT_TYPE'] ?? '');
        if ('POST' === $method
            && 0 === stripos($type, 'application/x-www-form-urlencoded')
        ) {
            if (null === self::$_body || self::$_bodySource !== self::$source) {
                self::$_body = self::parse(
                    (string)@file_get_contents(self::$source)
                );
                self::$_bodySource = self::$source;
            }
            if (array_key_exists($key, self::$_body)) {
                return self::$_body[$key];
            }
        }

        return FOGBase::rawRequestParam($key, $default);
    }
}
