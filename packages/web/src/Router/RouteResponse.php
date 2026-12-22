<?php
/**
 * The HTTP response side of the API: the emitter, problem answers, link headers and the content type.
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

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Auth\ScopeMissException;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;

/**
 * The HTTP response side of the API: the emitter, problem answers, link headers and the content type.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteResponse extends FOGBase
{
    /**
     * Sends the 400 for request keys the class does not offer.
     *
     * One sender for filter, sort and fields. The caller passes the message
     * as a whole translated phrase with two %s (class, keys) and the code.
     *
     * @param string $format  The translated message, from a literal _().
     * @param string $code    The problem code.
     * @param string $class   The class being queried.
     * @param array  $unknown The refused keys.
     * @param array  $valid   The keys the request may use.
     *
     * @return void
     */
    public static function _sendUnknownKeys($format, $code, $class, $unknown, $valid)
    {
        self::sendResponse(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => sprintf(
                        $format,
                        strtolower($class),
                        implode(', ', $unknown)
                    ),
                    'code' => $code,
                    'valid' => $valid
                ]
            )
        );
    }
    /**
     * Sends a 400 validation.invalid with a message.
     *
     * @param string $message The translated message.
     *
     * @return void
     */
    public static function _sendInvalid($message)
    {
        self::sendResponse(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(['error' => $message, 'code' => 'validation.invalid'])
        );
    }
    /**
     * Refuses the request with an error body that names a code, and ends it.
     *
     * The one builder of a hand-made refusal in the write-safety classes
     * (ETag, Idempotency, RateLimit) and RouteEntityWrite::_requirePrecondition(). Each
     * extra header is sent only while headers can still be sent, so a refusal
     * that comes late never turns into a warning.
     *
     * @param int      $status  The status.
     * @param string   $code    The problem code.
     * @param string   $text    The message.
     * @param string[] $headers Extra header lines, e.g. 'Retry-After: 1'.
     *
     * @return void
     */
    public static function refuse($status, $code, $text, array $headers = [])
    {
        if (!headers_sent()) {
            foreach ($headers as $line) {
                header($line);
            }
        }
        self::sendResponse(
            $status,
            json_encode(['error' => $text, 'code' => $code])
        );
    }
    /**
     * Sends the response code through break head as needed.
     *
     * @param int          $code The code to break head on.
     * @param string|false $msg  The response body, already encoded. Callers
     *                           that have a message to send build a JSON
     *                           object for it -- `{"error": "..."}` is the
     *                           shape the UI reads -- because breakHead()
     *                           echoes this verbatim under a Content-Type of
     *                           application/json, so a bare sentence arrives
     *                           as a body no client can parse. false sends
     *                           no body at all.
     *
     * @return void
     */
    public static function sendResponse($code, $msg = false)
    {
        // The router is the HTTP boundary and is entitled to end the response:
        // breakHead() sets the status and exits. That is still exactly what
        // happens for every caller that reaches here normally.
        //
        // It is the wrong answer below that boundary, and this is called from
        // well below it -- eleven classes under lib/service back the CLI
        // daemons, where the exit ends the daemon process after writing an
        // HTTP status line to stdout, and the client endpoints, where a
        // non-2xx is invisible to the client and reads as a transport failure
        // rather than an answer. multicasttask.class.php already carries a
        // hand-rolled guard against exactly this (see #907); it had to
        // duplicate indiv()'s own validity test to avoid calling it.
        //
        // So when a getX() result wrapper is on the stack, report the failure
        // as an exception and let the caller decide. Those callers can catch
        // and log; they cannot un-exit. See ADR 0011.
        //
        // The guard lives here rather than in the individual catch blocks
        // because this is the single choke point -- 44 call sites in this
        // class funnel through it, and paths like getsearchbody() end the
        // response without ever reaching listem()'s own catch.
        if (Route::$_rethrowDepth > 0) {
            throw new \RuntimeException(
                is_string($msg) && $msg !== '' ? $msg : (string)$code,
                (int)$code
            );
        }
        // The gate could only say the action was ALLOWED. Whether it then
        // worked is known here, and "allowed, and it failed" is a different
        // fact from "allowed" -- particularly to somebody reading the trail
        // to find out why a change did not stick (ADR 0021 merge 4).
        //
        // 401 and 403 are excluded because they are already recorded, as
        // denials, by the gate and by the token tests. Re-marking them would
        // overwrite the row that says somebody was turned away with one that
        // says something went wrong. markOutcome() refuses that anyway; this
        // is the same rule stated where a reader will look for it.
        //
        // A refusal inside PDODB::transaction() ends the request with exit
        // and leaves it open. Roll it back for every error, 401 and 403
        // included, or a write after this point (the audit outcome, the
        // idempotency record) is discarded with it.
        // self::$DB is null on a path with no database connection.
        if ((int)$code >= 400 && self::$DB instanceof PDODB) {
            self::$DB->rollBackOpen();
        }
        if ((int)$code >= 400
            && !in_array(
                (int)$code,
                [
                    HTTPResponseCodes::HTTP_UNAUTHORIZED,
                    HTTPResponseCodes::HTTP_FORBIDDEN
                ],
                true
            )
        ) {
            // The code and the message are both in hand here and both used
            // to be dropped, so every `failed` row in the trail read
            // "something went wrong" with no way to find out what. A delete
            // of an id that is already gone and a delete that hit a
            // constraint are the same row without this.
            $why = 'HTTP ' . (int)$code;
            if (is_string($msg) && '' !== $msg) {
                $why .= ': ' . $msg;
            }
            Audit::markOutcome(Audit::FAILED, $why);
        }
        // ADR 0049: every REST error body is a problem document that keeps
        // the legacy keys. Built here, after the re-raise above and after the
        // audit row, so both still see the body the call site built. The
        // fog-agent channel keeps its own shape (ADR 0049 section 3).
        $contentType = 'application/json';
        if ((int)$code >= 400 && !Problem::isAgentRoute()) {
            $problem = Problem::build((int)$code, $msg);
            // Strict mode can change the status (406 to 422, 403 to 404).
            $code = $problem['status'];
            $msg = json_encode(
                $problem,
                JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
            );
            $contentType = Problem::contentType();
        }
        // A request that owns an Idempotency-Key stores the answer now: the
        // problem body is built, and nothing changes it after this line.
        // No-op for every other request.
        Idempotency::finish((int)$code, (string)$msg, $contentType);
        HTTPResponseCodes::breakHead(
            $code,
            $msg,
            $contentType
        );
    }
    /**
     * Ends the response for an exception caught in a route handler.
     *
     * DEC-5. Every one of these catches used to answer HTTP 406 and discard
     * the code the inner failure chose. Over plain HTTP that was invisible:
     * the inner sendResponse() exits inside breakHead(), so the wire status
     * was whatever that inner call picked and the catch never ran. Under a
     * getX()/asValue() result wrapper it is not -- there sendResponse()
     * throws rather than exiting (see above), the catch below it does run,
     * and a caller reading through the wrapper saw 406 for a refusal the
     * source raised as 400.
     *
     * So re-raise the inner code when it is one, and keep 406 for everything
     * else. "Is one" means 400-599 and nothing wider: a PDOException carries
     * a SQLSTATE ('42S22'), which casts to a plausible-looking 42, and a
     * hand-thrown Exception defaults to 0.
     *
     * ADR 0049 rule 5: a \PDOException and a PHP \Error are internal at any
     * status. Their text goes to the server log and the body carries the
     * generic sentence and a code. The callers still catch \Exception, so an
     * \Error reaches here only from a caller that widens its catch.
     *
     * @param \Throwable $e The caught exception.
     *
     * @return void
     */
    public static function _sendCaught(\Throwable $e)
    {
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_NOT_ACCEPTABLE;
        }
        if ($e instanceof \PDOException || $e instanceof \Error) {
            Problem::logInternal($e, '_sendCaught');
            // The versioned prefix would turn a 406 into a 422. This is not a
            // refusal, so it goes out as the 500 it is.
            if (Problem::$strict) {
                $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            }
            self::sendResponse(
                $code,
                Problem::internalBody(
                    $e instanceof \PDOException
                        ? 'server.database'
                        : 'server.internal'
                )
            );
            return;
        }
        // JSON, not the bare message. breakHead() echoes whatever it is
        // given under a Content-Type of application/json, so a plain string
        // arrives as a body no client can parse: jQuery leaves responseJSON
        // undefined, notifyFromAPI() falls into its unreadable-response
        // guard, and every one of the nineteen catches in this class draws
        // "The server answered 406 with no readable message" over a message
        // that was right there.
        //
        // `error` rather than `msg` is the shape the rest of the router
        // already emits -- five sendResponse() call sites build exactly this
        // -- and it is what the DataTables error handler reads first
        // (fog.common.js, xhr.responseJSON.error). It is also what makes the
        // toast red: notifyFromAPI() types a body carrying `msg` as a
        // SUCCESS, which is the wrong color for anything reaching here.
        //
        // Encoded here rather than in sendResponse() for two reasons. Six
        // callers already pass their own encoded body and would be
        // double-encoded. And sendResponse() re-raises rather than emitting
        // when a result wrapper is on the stack (ADR 0011): encoding there
        // would wrap every re-raise, including the inner ones that carry a
        // plain sentence and are handled in this class rather than sent, so
        // a daemon reading a failure through asValue() would get a JSON
        // document where it used to get the reason. Anything that reaches
        // THIS function is on its way out as a response, which is the point
        // at which a body is the right shape.
        // ...unless the message IS already an encoded body. sendResponse()
        // re-raises rather than emitting when a result wrapper is on the
        // stack (ADR 0011), and it does that by putting the BODY into a
        // RuntimeException's MESSAGE. So an inner refusal that built its own
        // JSON -- _assertFilterKeys() sends {error, valid} -- arrives here
        // as a message that is really a document, and wrapping it again
        // buries the structure inside a string: the caller then sees
        // {"error":"{\"error\":...,\"valid\":[...]}"} and every field
        // below `error` is gone.
        //
        // Decided on SHAPE, not by guessing from content: a body built by
        // this class is a JSON *object*, and a human-readable sentence never
        // decodes to an array. A message that happens to be "404" decodes to
        // an int and is still wrapped, which is correct.
        // JSON_INVALID_UTF8_SUBSTITUTE because json_encode() returns FALSE
        // on a byte sequence it cannot represent, and sendResponse() reads
        // false as "send no body" -- so a message carrying one raw byte
        // would be dropped entirely, which is worse than the bare string
        // this replaces. A database error quoting a binary column value is
        // exactly how that arrives. The flag substitutes U+FFFD for the bad
        // bytes and keeps the rest of the sentence.
        $body = $e->getMessage();
        $decoded = json_decode($body, true);
        // Row 75: a handler's own 403 for a scope its token lacks. Not
        // while re-entered (getList/getItem/asValue): sendResponse() then
        // throws, and the outer caller may answer something else.
        if (HTTPResponseCodes::HTTP_FORBIDDEN === $code
            && $e instanceof ScopeMissException
            && 0 === Route::$_rethrowDepth
        ) {
            Authorization::sendScopeHeader($e->getScope());
        }
        self::sendResponse(
            $code,
            is_array($decoded)
                ? $body
                : json_encode(
                    ['error' => $body],
                    JSON_INVALID_UTF8_SUBSTITUTE
                )
        );
    }
    /**
     * _sendCaught() for a route with no :class segment that names one object.
     *
     * A 404 from the object's own lookup answers the not-found body of that
     * class, the one an out-of-scope object gets on the versioned prefix.
     * Without the class the emitter could only call it a missing route.
     *
     * @param \Throwable $e     The caught exception.
     * @param string     $class The class of the object the route names.
     *
     * @return void
     */
    public static function _sendCaughtFor(\Throwable $e, $class)
    {
        if (HTTPResponseCodes::HTTP_NOT_FOUND === (int)$e->getCode()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound($class)
            );
        }
        self::_sendCaught($e);
    }
    /**
     * Ends the response for a \RuntimeException from an agent admin route.
     *
     * The exception's own 4xx/5xx code is the status; anything else is a 500.
     * A 5xx text goes to the log first, because the emitter redacts it
     * (ADR 0049 rule 5) and the text can carry a helper's raw output.
     *
     * @param \RuntimeException $e The caught exception.
     *
     * @return void
     */
    public static function _sendRuntime(\RuntimeException $e)
    {
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if ($code >= 500) {
            Problem::logInternal($e, 'agent admin route');
        }
        self::sendResponse(
            $code,
            json_encode(['error' => $e->getMessage()])
        );
    }
    /**
     * The body of the 404 for a class that has no Import/Export page.
     *
     * @return array
     */
    public static function _noSuchRoute()
    {
        return json_decode(Problem::notFound(''), true);
    }
    /**
     * Sets an error message.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string   $message The error message to pass.
     * @param bool|int $code    Send custom error code.
     * @param array    $extra   More body members, such as the problem `code`
     *                          and `errors` (ADR 0049). Merged after `error`.
     *
     * @return void
     */
    public static function setErrorMessage(ReadScope $scope, $message, $code = false, $extra = [])
    {
        Route::$data = ['error' => $message] + (array)$extra;
        self::printer($scope, Route::$data, $code);
        exit;
    }
    /**
     * Emits an RFC 5988 Link header from a paginated list envelope so clients
     * that prefer headers over the body can walk pages. No-op unless the
     * payload carries the pagination *Url fields paginate() adds.
     *
     * @param mixed $data The response payload.
     *
     * @return void
     */
    public static function emitLinkHeader($data)
    {
        if (!is_array($data) || headers_sent()) {
            return;
        }
        $rels = [
            'first' => $data['firstUrl'] ?? null,
            'prev' => $data['prevUrl'] ?? null,
            'next' => $data['nextUrl'] ?? null,
            'last' => $data['lastUrl'] ?? null,
        ];
        $parts = [];
        foreach ($rels as $rel => $url) {
            if ($url) {
                $parts[] = sprintf('<%s>; rel="%s"', $url, $rel);
            }
        }
        if (count($parts) > 0) {
            // Appended, not replaced: Deprecation::signal() may already have
            // sent a Link of its own (rel="deprecation"), and it appends too,
            // so the two coexist whichever runs first.
            header('Link: ' . implode(', ', $parts), false);
        }
    }
    /**
     * Gets json data
     *
     * @return string
     */
    public static function getData()
    {
        $message = json_encode(
            Route::$data,
            JSON_UNESCAPED_UNICODE
        );
        Route::$data = '';
        return $message;
    }
    /**
     * Generates a default means to print data to screen.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed       $data      The data to print.
     * @param bool|int    $code      Send custom error code.
     * @param string|null $emitClass The class of a payload that names none and
     *                               that no read of this scope built. Null: the
     *                               class the scope's own read recorded.
     *
     * @return void
     */
    public static function printer(ReadScope $scope, $data, $code = false, $emitClass = null)
    {
        // Masking happens HERE and must not move into indiv()/getData(). The
        // web tier reads through getData() and depends on it staying unmasked:
        // FOGConfigurationPage::settingsPost() compares $Setting->value against
        // the posted value to decide whether to write, so an absent 'value'
        // would leave $val empty, defeat the short-circuit and fall through to
        // writing. See fogconfigurationpage.page.php.
        $data = RouteFieldPolicy::stripSensitivePayload($scope, $data, $emitClass);
        // ?fields=, after the strip so it can only remove, never add back.
        $data = RoutePrefixShim::_trimFields($scope, $data, $code);
        self::emitLinkHeader($data);
        // /api/v1 only: the data-layer shapes of ADR 0050 section 9. After
        // the Link header, which is built from the unversioned list keys.
        $data = RoutePrefixShim::_v1Shape($scope, $data, $code);
        $message = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE
        );
        if (false !== $code) {
            self::sendResponse(
                $code,
                $message
            );
        }
        self::sendResponse(
            HTTPResponseCodes::HTTP_SUCCESS,
            $message
        );
    }
    /**
     * The Content-Type header this request will send, or null if none is set.
     *
     * @return string|null the whole header line
     */
    public static function _contentType()
    {
        // Initiator::sanitizeOutput() reads the header the same way; a fix
        // to one belongs in both.
        $type = null;
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'content-type:')) {
                $type = $line;
            }
        }

        return $type;
    }
    /**
     * The Content-Type header PHP sends when the code sets none.
     *
     * Not header_remove(): after it, PHP sends no type at all, and with
     * nosniff the browser shows the page as text.
     *
     * @return string the whole header line
     */
    public static function _defaultContentType()
    {
        $charset = (string)ini_get('default_charset');

        return 'Content-Type: '
            . (ini_get('default_mimetype') ?: 'text/html')
            . ('' === $charset ? '' : '; charset=' . $charset);
    }
}
