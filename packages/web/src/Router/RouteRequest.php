<?php
/**
 * The HTTP request side of the API: the body, the headers and the query parameters.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;
use FOG\Util\UploadLimit;

/**
 * The HTTP request side of the API: the body, the headers and the query parameters.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteRequest extends FOGBase
{
    /**
     * The most bytes a request body can have on /api/v2: 8 MB.
     */
    const MAX_V2_BODY = 8388608;
    /**
     * The JSON body the services read in place of the request's own, or null.
     *
     * @var string|null
     */
    private static $_body = null;
    /**
     * Gives the write services a translated body.
     *
     * v2 checks a body in its own names and hands the services one in the
     * model's names (ADR 0050).
     *
     * @param object $body The body.
     *
     * @return void
     */
    public static function useBody($body)
    {
        self::$_body = (string)json_encode($body);
    }
    /**
     * Reads one request header from the server table, trimmed.
     *
     * The one reader of the write-safety headers (If-Match, If-None-Match,
     * Idempotency-Key). filter_input(INPUT_SERVER) reads the SAPI's original
     * table and does not see a value set at run time, so $_SERVER is the
     * fallback.
     *
     * @param string $key The $_SERVER key, e.g. HTTP_IF_MATCH.
     *
     * @return string|null The trimmed value, or null when the request sent
     *                     no such header. A header sent blank is '', so a
     *                     caller can tell the two apart.
     */
    public static function requestHeader($key)
    {
        $value = filter_input(INPUT_SERVER, $key);
        if (null === $value || false === $value) {
            if (!array_key_exists($key, $_SERVER)) {
                return null;
            }
            $value = $_SERVER[$key];
        }

        return trim((string)$value);
    }
    /**
     * The request body, decoded, for the routes that take JSON.
     *
     * A body over MAX_DECOMPRESSED_BODY reads as empty, compressed or plain.
     * On v2 a body over the limit is a 413, from _rawRequestBody().
     *
     * @return array
     */
    public static function _jsonBody()
    {
        if (null !== self::$_body) {
            return json_decode((string)self::$_body, true);
        }
        // One byte past the limit, so a body over it is seen.
        $raw = ApiVersion::isV2()
            ? self::_rawRequestBody()
            : (string)file_get_contents('php://input', false, null, 0, Route::MAX_DECOMPRESSED_BODY + 1);
        if (strlen($raw) > Route::MAX_DECOMPRESSED_BODY) {
            return [];
        }
        if ('gzip' === strtolower((string)($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))
            && '' !== $raw
        ) {
            $raw = self::_gunzip($raw);
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
    /**
     * Decompresses a gzip request body, or returns nothing.
     *
     * Returning '' rather than a truncated body is the point: a body cut
     * off at the limit could still parse as valid JSON describing a
     * different, smaller request, and the caller would never know it had
     * been trimmed. Empty decodes to no request at all, which every route
     * here already handles.
     *
     * @param string $raw the compressed body
     *
     * @return string the decoded body, or '' if it could not be read
     */
    private static function _gunzip($raw)
    {
        if (!function_exists('gzdecode')) {
            return '';
        }
        // One byte past the limit, so an oversized body is detectable
        // rather than silently arriving at exactly the cap.
        $out = @gzdecode($raw, Route::MAX_DECOMPRESSED_BODY + 1);
        if (false === $out || strlen($out) > Route::MAX_DECOMPRESSED_BODY) {
            return '';
        }

        return $out;
    }
    /**
     * Reads a query-string parameter for the API.
     *
     * FOG's API is served through an nginx/apache internal rewrite to
     * api/index.php that does not propagate the request's query string into
     * QUERY_STRING/$_GET (the API otherwise takes every input from the request
     * body). The original request line still carries the query string, so fall
     * back to parsing REQUEST_URI when $_GET has not been populated.
     *
     * Apache's rewrite carries QSA and never had the problem; nginx's
     * try_files fallback did, and the installer now appends $is_args$args to
     * fix it at the source. This stays because a server that has not re-run
     * the installer keeps its old vhost, and because a handler cannot tell
     * which of the two it is running under.
     *
     * Public, not protected, because plugins register handlers on this same
     * router and hit the same problem the moment they read a query parameter
     * -- the OIDC plugin's ?provider= is how this was found. A plugin calling
     * filter_input(INPUT_GET, ...) on a routed path silently sees nothing, so
     * the working answer has to be reachable rather than re-invented.
     *
     * @param string $key The parameter name to read.
     *
     * @return string|null The raw value, or null when absent.
     */
    public static function queryParam($key)
    {
        $val = filter_input(INPUT_GET, $key);
        if ($val !== null && $val !== false) {
            return $val;
        }
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        if ($qs === '') {
            $uri = $_SERVER['REQUEST_URI'] ?? '';
            $pos = strpos($uri, '?');
            if ($pos !== false) {
                $qs = substr($uri, $pos + 1);
            }
        }
        if ($qs === '') {
            return null;
        }
        parse_str($qs, $parsed);
        return isset($parsed[$key]) ? (string)$parsed[$key] : null;
    }
    /**
     * The decoded JSON request body, or null when there is not one.
     *
     * Every write route opens by reading php://input, and this is the one
     * place that names what that stream is. json_decode() returns null both
     * for an absent body and for a malformed one, which is why every caller
     * tests with property_exists()/isset() rather than trusting the object
     * -- a guard that would have to be added in eight places without this.
     *
     * @return mixed whatever json_decode() made of the body -- an object for
     *               the JSON objects every caller here expects, null for an
     *               absent or malformed one, and in principle any other JSON
     *               scalar. Deliberately not narrowed: pretending it is
     *               always an object would move the callers' isset() guards
     *               from "checking the body" to "silencing the analyzer".
     */
    public static function _requestBody()
    {
        return json_decode(self::_rawRequestBody());
    }
    /**
     * The raw request body, as _requestBody() and RouteImages::_pinMinutes() read it.
     * A caller that must tell an empty body from a malformed one reads this,
     * because json_decode() answers null for both.
     *
     * After useBody() it is that body: the v2 one, in v1 names.
     *
     * On v2 a body over MAX_V2_BODY is refused. The read is the check, not the
     * Content-Length, which can be absent or wrong.
     *
     * @throws RouteProblem 413, on v2 only.
     *
     * @return string
     */
    public static function _rawRequestBody()
    {
        if (null !== self::$_body) {
            return self::$_body;
        }
        if (!ApiVersion::isV2()) {
            return (string)file_get_contents('php://input');
        }
        // One byte past the limit, so a body over it is seen.
        $raw = (string)file_get_contents('php://input', false, null, 0, self::MAX_V2_BODY + 1);
        // PHP parses no form over post_max_size, and leaves it here whole.
        $limit = (string)ini_get('post_max_size');
        if (UploadLimit::postDropped($_SERVER, $_POST, $_FILES, $limit)) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE,
                'request.too_large',
                UploadLimit::tooLargeMessage($limit)
            );
        }
        if (strlen($raw) > self::MAX_V2_BODY) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE,
                'request.too_large',
                sprintf(_('A request body can have at most %d bytes.'), self::MAX_V2_BODY)
            );
        }

        return $raw;
    }
    /**
     * The decoded request body, refused with a 400 unless it is an object.
     *
     * For the write routes that read properties off the body. Without this a
     * body that is absent or not a JSON object reached property_exists() as
     * null, which throws a TypeError the routes' \Exception catches miss, and
     * the client got a 500 with no body. GH-1952.
     *
     * Throws the refusal, so this returns an object or does not return. Routes whose body is optional keep calling
     * _requestBody().
     *
     * @return object
     */
    public static function _requestObject()
    {
        $vars = self::_requestBody();
        if (!is_object($vars)) {
            throw RouteProblem::message(
                _('Request body must be a JSON object'),
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['code' => 'request.body_not_object']
            );
        }
        return $vars;
    }
}
