<?php
/**
 * Builds the response codes.
 *
 * PHP version 7.4+
 *
 * @category HTTPResponseCodes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.com/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org/
 */

namespace FOG\Router;

/**
 * Builds the response codes.
 *
 * @category HTTPResponseCodes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.com/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org/
 */
class HTTPResponseCodes
{
    // Informational Codes
    const HTTP_CONTINUE = 100;
    const HTTP_SWITCHING_PROTOCOLS = 101;
    const HTTP_PROCESSING = 102;
    // Success
    const HTTP_OK = 200;
    const HTTP_SUCCESS = 200;
    const HTTP_CREATED = 201;
    const HTTP_ACCEPTED = 202;
    const HTTP_NON_AUTHORITATIVE_INFORMATION = 203;
    const HTTP_NO_CONTENT = 204;
    const HTTP_RESET_CONTENT = 205;
    const HTTP_PARTIAL_CONTENT = 206;
    const HTTP_MULTI_STATUS = 207;
    const HTTP_ALREADY_REPORTED = 208;
    const HTTP_IM_USED = 226;
    // Redirection
    const HTTP_MULTIPLE_CHOICES = 300;
    const HTTP_MOVED_PERMANENTLY = 301;
    const HTTP_FOUND = 302;
    const HTTP_SEE_OTHER = 303;
    const HTTP_NOT_MODIFIED = 304;
    const HTTP_USE_PROXY = 305;
    const HTTP_SWITCH_PROXY = 306;
    const HTTP_TEMPORARY_REDIRECT = 307;
    const HTTP_PERMANENT_REDIRECT = 308;
    // Client Errors
    const HTTP_BAD_REQUEST = 400;
    const HTTP_UNAUTHORIZED = 401;
    const HTTP_PAYMENT_REQUIRED = 402;
    const HTTP_FORBIDDEN = 403;
    const HTTP_NOT_FOUND = 404;
    const HTTP_METHOD_NOT_ALLOWED = 405;
    const HTTP_NOT_ACCEPTABLE = 406;
    const HTTP_PROXY_AUTHENTICATION_REQUIRED = 407;
    const HTTP_REQUEST_TIMEOUT = 408;
    const HTTP_CONFLICT = 409;
    const HTTP_GONE = 410;
    const HTTP_LENGTH_REQUIRED = 411;
    const HTTP_PRECONDITION_FAILED = 412;
    const HTTP_PAYLOAD_TOO_LARGE = 413;
    const HTTP_URI_TOO_LONG = 414;
    const HTTP_UNSUPPORTED_MEDIA_TYPE = 415;
    const HTTP_RANGE_NOT_SATISFIABLE = 416;
    const HTTP_EXPECTATION_FAILED = 417;
    const HTTP_TEAPOT = 418;
    const HTTP_MISDIRECTED_REQUEST = 421;
    const HTTP_UNPROCESSABLE_ENTITY = 422;
    const HTTP_LOCKED = 423;
    const HTTP_FAILED_DEPENDENCY = 424;
    const HTTP_UPGRADE_REQUIRED = 426;
    const HTTP_PRECONDITION_REQUIRED = 428;
    const HTTP_TOO_MANY_REQUESTS = 429;
    const HTTP_REQUEST_HEADER_FIELDS_TOO_LARGE = 431;
    const HTTP_UNAVAILABLE_FOR_LEGAL_REASONS = 451;
    // Server Errors
    const HTTP_INTERNAL_SERVER_ERROR = 500;
    const HTTP_NOT_IMPLEMENTED = 501;
    const HTTP_BAD_GATEWAY = 502;
    const HTTP_SERVICE_UNAVAILABLE = 503;
    const HTTP_GATEWAY_TIMEOUT = 504;
    const HTTP_VERSION_NOT_SUPPORTED = 505;
    const HTTP_VARIANT_ALSO_NEGOTIATES = 506;
    const HTTP_INSUFFICIENT_STORAGE = 507;
    const HTTP_LOOP_DETECTED = 508;
    const HTTP_NOT_EXTENDED = 510;
    const HTTP_NETWORK_AUTHENTICATION_REQUIRED = 511;
    // Unofficial
    const HTTP_CHECKPOINT = 103;
    const HTTP_EARLY_HINTS = 103;
    const HTTP_THIS_IS_FINE = 218;
    const HTTP_PAGE_EXPIRED = 419;
    const HTTP_METHOD_FAILURE = 420;
    const HTTP_ENHANCE_YOUR_CALM = 420;
    const HTTP_REQUEST_HEADER_FIELDS_TOO_LARGE_SHOPIFY = 430;
    const HTTP_BLOCKED_BY_WINDOWS_PARENTAL_CONTROLS = 450;
    const HTTP_INVALID_TOKEN = 498;
    const HTTP_TOKEN_REQUIRED = 499;
    const HTTP_BANDWIDTH_LIMIT_EXCEEDED = 509;
    const HTTP_SITE_IS_OVERLOADED = 529;
    const HTTP_SITE_IS_FROZEN = 530;
    const HTTP_NETWORK_READ_TIMEOUT_ERROR = 598;
    const HTTP_NETWORK_CONNECT_TIMEOUT_ERROR = 599;
    // IIS
    const HTTP_LOGIN_TIME_OUT = 440;
    const HTTP_RETRY_WITH = 449;
    const HTTP_REDIRECT = 451;
    // nginx
    const HTTP_NO_RESPONSE = 444;
    const HTTP_REQUEST_HEADER_TOO_LARGE = 494;
    const HTTP_SSL_CERTIFICATE_ERROR = 495;
    const HTTP_SSL_CERTIFICATE_REQUIRED = 496;
    const HTTP_REQUEST_SENT_TO_HTTPS_PORT = 497;
    const HTTP_CLIENT_CLOSED_REQUEST = 499;
    // Cloudflare
    const HTTP_UNKNOWN_ERROR = 520;
    const HTTP_WEB_SERVER_IS_DOWN = 521;
    const HTTP_CONNECTION_TIMED_OUT = 522;
    const HTTP_ORIGIN_IS_UNREACHABLE = 523;
    const HTTP_A_TIMEOUT_OCCURRED = 524;
    const HTTP_SSL_HANDSHAKE_FAILED = 525;
    const HTTP_INVALID_SSL_CERTIFICATE = 526;
    const HTTP_RAILGUN_ERROR = 527;

    /**
     * Error codes begin where?
     *
     * @var int
     */
    private static $_errorCodesBeginAt = 400;
    /**
     * Messages to codes.
     *
     * @var array
     */
    private static $_messages = [
        // Informational
        100 => '100 Continue',
        101 => '101 Switching Protocols',
        102 => '102 Processing',
        103 => '103 Early Hints',
        // Success
        200 => '200 OK',
        201 => '201 Created',
        202 => '202 Accepted',
        203 => '203 Non-Authoritative Information',
        204 => '204 No Content',
        205 => '205 Reset Content',
        206 => '206 Partial Content',
        207 => '207 Multi-Status',
        208 => '208 Already Reported',
        226 => '226 IM Used',
        // Redirect
        300 => '300 Multiple Choices',
        301 => '301 Moved Permanently',
        302 => '302 Found',
        303 => '303 See Other',
        304 => '304 Not Modified',
        305 => '305 Use Proxy',
        306 => '306 Switch Proxy',
        307 => '307 Temporary Redirect',
        308 => '308 Permanent Redirect',
        // Client Errors
        400 => '400 Bad Request',
        401 => '401 Unauthorized',
        402 => '402 Payment Required',
        403 => '403 Forbidden',
        404 => '404 Not Found',
        405 => '405 Method Not Allowed',
        406 => '406 Not Acceptable',
        407 => '407 Proxy Authentication Required',
        408 => '408 Request Timeout',
        409 => '409 Conflict',
        410 => '410 Gone',
        411 => '411 Length Required',
        412 => '412 Precondition Failed',
        413 => '413 Payload Too Large',
        414 => '414 URI Too Long',
        415 => '415 Unsupported Media Type',
        416 => '416 Range Not Satisfiable',
        417 => '417 Expectation Failed',
        418 => "418 I'm a teapot",
        421 => '421 Misdirected Request',
        422 => '422 Unprocessable Entity',
        423 => '423 Locked',
        424 => '424 Failed Dependency',
        425 => '425 Too Early',
        426 => '426 Upgrade Required',
        428 => '428 Precondition Required',
        429 => '429 Too Many Requests',
        431 => '431 Request Header Fields Too Large',
        451 => '451 Unavailable For Legal Reasons',
        // Server Errors
        500 => '500 Internal Server Error',
        501 => '501 Not Implemented',
        502 => '502 Bad Gateway',
        503 => '503 Service Unavailable',
        504 => '504 Gateway Timeout',
        505 => '505 HTTP Version Not Supported',
        506 => '506 Variant Also Negotiates',
        507 => '507 Insufficient Storage',
        508 => '508 Loop Detected',
        510 => '510 Not Extended',
        511 => '511 Network Authentication Required'
    ];
    /**
     * Returns the server protocol.
     *
     * @return string
     */
    public static function getServerProtocol()
    {
        return filter_input(INPUT_SERVER, 'SERVER_PROTOCOL');
    }
    /**
     * Returns header string as appropriate.
     *
     * @param int $code The code to lookup
     *
     * @return string
     */
    public static function getMessageForCode($code)
    {
        return self::$_messages[$code];
    }
    /**
     * Returns if is error.
     *
     * @param int $code The code to test.
     *
     * @return bool
     */
    public static function isError($code)
    {
        return (is_numeric($code) && $code >= self::$_errorCodesBeginAt);
    }
    /**
     * Run the header based on code and exit.
     *
     * @param int    $code        The code to pass.
     * @param string|resource $msg The message to send, or what spoolRows()
     *                             answered.
     * @param string $contentType The Content-Type of the body. An error
     *                            body may be application/problem+json.
     *
     * @return void
     */
    public static function breakHead(
        $code,
        $msg = '',
        $contentType = 'application/json'
    ) {
        header(
            sprintf(
                '%s %s',
                self::getServerProtocol(),
                self::getMessageForCode($code)
            ),
            true,
            $code
        );
        $method = filter_input(INPUT_SERVER, 'REQUEST_METHOD');
        if (in_array($method, ['HEAD', 'OPTIONS'])) {
            header('Content-Length: 0');
        }
        header('Content-Type: ' . $contentType);
        self::sendText($msg);
        exit;
    }
    /**
     * Prints a finished answer. The caller ends the request after it.
     *
     * The output buffer of base.inc.php holds a large text up to three more
     * times when it is sent, so one over 4 MB goes out without it (#4519).
     * That buffer does not change JSON. With zlib.output_compression on, such
     * a text goes out without compression.
     *
     * @param string|resource $text JSON, or a short text, or what spoolRows()
     *                              answered
     *
     * @return void
     */
    public static function sendText($text)
    {
        $isSpool = is_resource($text);
        if (($isSpool ? (int)fstat($text)['size'] : strlen((string)$text)) > 4194304) {
            // Stops at a buffer that cannot be removed.
            while (ob_get_level() > 0 && ob_end_clean());
        }
        if (!$isSpool) {
            echo $text;
            return;
        }
        rewind($text);
        while ('' !== ($piece = (string)fread($text, 65536))) {
            echo $piece;
        }
        fclose($text);
    }
    /**
     * Writes a list answer to a temporary stream, some rows at a time.
     *
     * Anyone can make some lists large (#4519). The whole answer in memory is
     * too much for the default limit of 128 MB, so over 2 MB it goes to a
     * temporary file. Nothing is sent until the last row is there: a read
     * that fails halfway is still an error, not half a list.
     *
     * @param iterable   $blocks lists of rows
     * @param array|null $rest   the members after `data`, one or more, or null
     *                           for the `msg` of v1
     * @param int        $flags  for json_encode()
     *
     * @throws \RuntimeException When the answer cannot be written.
     *
     * @return resource The bytes of json_encode(['data' => rows] + $rest).
     */
    public static function spoolRows($blocks, $rest = null, $flags = JSON_UNESCAPED_UNICODE)
    {
        $spool = fopen('php://temp', 'w+b');
        // $lead, then the JSON of $value without its first $open bytes and its
        // last $close.
        $write = static function ($lead, $value, $open, $close) use ($spool, $flags) {
            $json = json_encode($value, $flags);
            $text = $lead . substr((string)$json, $open, strlen((string)$json) - $open - $close);
            if (false === $spool || false === $json || strlen($text) !== fwrite($spool, $text)) {
                throw new \RuntimeException(
                    'the list could not be written',
                    self::HTTP_INTERNAL_SERVER_ERROR
                );
            }
        };
        $write('', ['data' => []], 0, 2);
        $lead = '';
        foreach ($blocks as $rows) {
            if (count($rows) > 0) {
                $write($lead, $rows, 1, 1);
                $lead = ',';
            }
        }
        $write('],', $rest ?? ['msg' => _('success')], 1, 0);
        return $spool;
    }
}
