<?php
/**
 * A refusal or a failure that a router service answers with.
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

use FOG\Auth\ScopeMissException;

/**
 * A refusal or a failure that a router service answers with.
 *
 * A service throws one instead of printing (ADR 0066). The handler decides
 * how to send it: RouteResponse::sendProblem() on the unversioned and v1
 * prefixes. The code is the HTTP status and the message is the exact
 * response body, so an in-process caller that catches \RuntimeException sees
 * what sendResponse() always threw below a result wrapper (ADR 0011).
 *
 * A catch in a service that turns an exception into an answer goes through
 * caught(), which passes a RouteProblem on unchanged.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteProblem extends \RuntimeException
{
    /**
     * The encoded body. False sends none.
     *
     * @var string|false
     */
    private $body = false;
    /**
     * The body as an array, when printer() encodes it. Null: the message is
     * the encoded body.
     *
     * @var array|null
     */
    private $payload = null;
    /**
     * Extra header lines, e.g. 'Retry-After: 1'.
     *
     * @var string[]
     */
    private $headers = [];
    /**
     * The scope a token lacks, or null.
     *
     * @var string|null
     */
    private $missedScope = null;
    /**
     * A problem with a status and an encoded body.
     *
     * @param int             $status   The HTTP status.
     * @param string|false    $body     The encoded body. False sends none.
     * @param string[]        $headers  Extra header lines.
     * @param \Throwable|null $previous What caused it.
     */
    public function __construct($status, $body = false, array $headers = [], $previous = null)
    {
        parent::__construct(
            is_string($body) && '' !== $body ? $body : (string)$status,
            (int)$status,
            $previous
        );
        Problem::noteThrown((int)$status, $this->getMessage());
        $this->body = $body;
        $this->headers = $headers;
    }
    /**
     * A 400 validation.invalid with a message.
     *
     * @param string $message The translated message.
     *
     * @return self
     */
    public static function invalid($message)
    {
        return self::coded(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            'validation.invalid',
            $message
        );
    }
    /**
     * A refusal whose body names a code.
     *
     * @param int      $status  The status.
     * @param string   $code    The problem code.
     * @param string   $text    The message.
     * @param string[] $headers Extra header lines.
     *
     * @return self
     */
    public static function coded($status, $code, $text, array $headers = [])
    {
        return new self(
            $status,
            json_encode(['error' => $text, 'code' => $code]),
            $headers
        );
    }
    /**
     * The 400 for request keys the class does not offer.
     *
     * One builder for filter, sort and fields. The caller passes the message
     * as a whole translated phrase with two %s (class, keys) and the code.
     *
     * @param string $format  The translated message, from a literal _().
     * @param string $code    The problem code.
     * @param string $class   The class being queried.
     * @param array  $unknown The refused keys.
     * @param array  $valid   The keys the request may use.
     *
     * @return self
     */
    public static function unknownKeys($format, $code, $class, $unknown, $valid)
    {
        return new self(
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
     * An error message with more body members, such as `code` and `errors`.
     *
     * @param string $message The error message.
     * @param int    $status  The status.
     * @param array  $extra   More body members, after `error` (ADR 0049).
     * @param string[] $headers Extra header lines.
     *
     * @return self
     */
    public static function message($message, $status, $extra = [], array $headers = [])
    {
        $payload = ['error' => $message] + (array)$extra;
        $problem = new self($status, json_encode($payload, JSON_UNESCAPED_UNICODE), $headers);
        $problem->payload = $payload;
        return $problem;
    }
    /**
     * The 304 for a caller that already holds the version it asked for.
     *
     * @return self
     */
    public static function notModified()
    {
        return new self(HTTPResponseCodes::HTTP_NOT_MODIFIED, '');
    }
    /**
     * The answer for an exception a service caught.
     *
     * DEC-5. Every one of these catches used to answer HTTP 406 and discard
     * the code the inner failure chose. So the inner code is kept when it is
     * 400-599, and anything else is a 406: a PDOException carries a SQLSTATE
     * ('42S22'), which casts to a plausible-looking 42, and a hand-thrown
     * Exception defaults to 0.
     *
     * ADR 0049 rule 5: a \PDOException and a PHP \Error are internal at any
     * status. Their text goes to the server log and the body carries the
     * generic sentence and a code.
     *
     * A RouteProblem is an answer already and comes back unchanged.
     *
     * @param \Throwable $e The caught exception.
     *
     * @return self
     */
    public static function caught(\Throwable $e)
    {
        if ($e instanceof self) {
            return $e;
        }
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_NOT_ACCEPTABLE;
        }
        if ($e instanceof \PDOException || $e instanceof \Error) {
            Problem::logInternal($e, '_sendCaught');
            // A versioned prefix would turn a 406 into a 422. This is not a
            // refusal, so it goes out as the 500 it is.
            if (ApiVersion::typed()) {
                $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            }
            return new self(
                $code,
                Problem::internalBody(
                    $e instanceof \PDOException
                        ? 'server.database'
                        : 'server.internal'
                ),
                [],
                $e
            );
        }
        // JSON, not the bare message: the body goes out as application/json,
        // and `error` is the key every client of this router reads first.
        // Encoded here and not in sendResponse(), whose other callers pass a
        // body that is encoded already, and which re-raises below a result
        // wrapper (ADR 0011).
        //
        // Unless the message IS an encoded body: sendResponse() re-raises
        // with the BODY as the message, and wrapping that again buries the
        // structure in a string. Decided on SHAPE: a body built by the router
        // is a JSON object, and a sentence never decodes to an array.
        //
        // JSON_INVALID_UTF8_SUBSTITUTE because json_encode() returns FALSE on
        // a byte sequence it cannot represent, and sendResponse() reads false
        // as "send no body".
        $body = $e->getMessage();
        $problem = new self(
            $code,
            is_array(json_decode($body, true))
                ? $body
                : json_encode(['error' => $body], JSON_INVALID_UTF8_SUBSTITUTE),
            [],
            $e
        );
        // Row 75: a handler's own 403 for a scope its token lacks.
        if (HTTPResponseCodes::HTTP_FORBIDDEN === $code
            && $e instanceof ScopeMissException
        ) {
            $problem->missedScope = $e->getScope();
        }
        return $problem;
    }
    /**
     * caught() for a write that runs in a transaction. A statement the
     * database refuses throws there, where it used to fail the save(), and
     * that answered 500. It still does (#3392).
     *
     * @param \Throwable $e The caught exception.
     *
     * @return self
     */
    public static function caughtWrite(\Throwable $e)
    {
        if (!$e instanceof \PDOException) {
            return self::caught($e);
        }
        Problem::logInternal($e, '_sendWriteCaught');
        return new self(
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            Problem::internalBody('server.database'),
            [],
            $e
        );
    }
    /**
     * caught() for a route with no :class segment that names one object.
     *
     * A 404 from the object's own lookup answers the not-found body of that
     * class, the one an out-of-scope object gets on the versioned prefix.
     * Without the class the emitter could only call it a missing route.
     *
     * @param \Throwable $e     The caught exception.
     * @param string     $class The class of the object the route names.
     *
     * @return self
     */
    public static function caughtFor(\Throwable $e, $class)
    {
        // A 404 that is an answer already keeps its body, except below a
        // result wrapper, where the class's body always replaced it.
        if (HTTPResponseCodes::HTTP_NOT_FOUND === (int)$e->getCode()
            && (!($e instanceof self) || Route::$_rethrowDepth > 0)
        ) {
            return new self(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound($class),
                [],
                $e
            );
        }
        return self::caught($e);
    }
    /**
     * The answer for a \RuntimeException from an agent admin route.
     *
     * The exception's own 4xx/5xx code is the status; anything else is a 500.
     * A 5xx text goes to the log first, because the emitter redacts it
     * (ADR 0049 rule 5) and the text can carry a helper's raw output.
     *
     * @param \RuntimeException $e The caught exception.
     *
     * @return self
     */
    public static function runtime(\RuntimeException $e)
    {
        if ($e instanceof self) {
            return $e;
        }
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if ($code >= 500) {
            Problem::logInternal($e, 'agent admin route');
        }
        return new self($code, json_encode(['error' => $e->getMessage()]), [], $e);
    }
    /**
     * The encoded body, or false when the answer has none.
     *
     * @return string|false
     */
    public function body()
    {
        return $this->body;
    }
    /**
     * The body printer() encodes, or null when the message is the body.
     *
     * @return array|null
     */
    public function payload()
    {
        return $this->payload;
    }
    /**
     * The sentence of the body, or an empty string.
     *
     * @return string
     */
    public function text()
    {
        return (string)(json_decode((string)$this->body, true)['error'] ?? '');
    }
    /**
     * The extra header lines.
     *
     * @return string[]
     */
    public function headers()
    {
        return $this->headers;
    }
    /**
     * Names the scope a 403 is for (RFC 6750 section 3.1).
     *
     * @param string|null $scope The scope, or null for none.
     *
     * @return self
     */
    public function withMissedScope($scope)
    {
        $this->missedScope = $scope;
        return $this;
    }
    /**
     * The scope the token lacks, or null.
     *
     * @return string|null
     */
    public function missedScope()
    {
        return $this->missedScope;
    }
}
