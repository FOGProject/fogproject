<?php
/**
 * Builds the REST API error body: an RFC 9457 problem document that keeps the
 * legacy keys (ADR 0049).
 *
 * PHP version 7.4+
 *
 * @category Problem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

/**
 * Builds the REST API error body.
 *
 * Route::sendResponse() is the one choke point every REST error leaves
 * through. It hands the status and the body its caller built to build(), and
 * sends what comes back. A call site keeps building `{"error": "..."}`; this
 * class adds the problem members around it and keeps every legacy key.
 *
 * @category Problem
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Problem
{
    /**
     * Where the `type` member points. The anchor is the code.
     */
    const TYPE_BASE = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-problems#';
    /**
     * The members this class owns. A legacy key with one of these names is
     * not copied through, because it would overwrite the member.
     */
    const OWNED = ['type', 'title', 'status', 'detail', 'instance', 'code', 'errors', 'error'];
    /**
     * Strict mode applies the status rules of ADR 0049 rule 7. The versioned
     * prefix sets it (ADR 0050). Unversioned routes keep today's statuses.
     *
     * @var bool
     */
    public static $strict = false;
    /**
     * Whether the request is on the fog-agent channel, which keeps its own
     * error shape (ADR 0049 section 3). Route::__construct() sets it from its
     * own anchored test of the request path. It is a flag and not a search of
     * the URI here, because a path such as /host/list/agent/v1/x is a REST
     * route and must keep the problem body and the 5xx redaction.
     *
     * @var bool
     */
    public static $agentRoute = false;
    /**
     * The id of this request, made on first use.
     *
     * @var string|null
     */
    private static $_requestId = null;
    /**
     * The caller's trace id (#3216), '' for none, null until read.
     *
     * @var string|null
     */
    private static $_traceId = null;
    /**
     * The header the trace id came from.
     *
     * @var string
     */
    private static $_traceSource = '';
    /**
     * The texts already in the log, so build() does not write one twice. Keyed
     * on the text, so a different failure later in the same process still logs.
     *
     * @var array
     */
    private static $_logged = [];
    /**
     * The status and known problem code of thrown answers, keyed by message.
     *
     * @var array
     */
    private static $_thrown = [];
    /**
     * The cause of the last failed save, '' for none. It is not in the log
     * yet: see logCause() (#4627).
     *
     * @var string
     */
    private static $_saveNote = '';
    /**
     * The class of the object the last scope refusal named.
     *
     * @var string
     */
    private static $_scopeClass = '';
    /**
     * The 128-bit id of this request, as 32 hex characters.
     *
     * The server never takes an id from the client: a client value in the log
     * would let a caller forge log correlation (ADR 0049 rule 6).
     *
     * @return string
     */
    public static function requestId()
    {
        if (null === self::$_requestId) {
            self::$_requestId = bin2hex(random_bytes(16));
        }

        return self::$_requestId;
    }
    /**
     * The caller's own trace id, or '' when it sent none that is valid.
     *
     * #3216. A W3C `traceparent` (its trace-id), else an `X-Request-Id` of 1
     * to 128 characters from [A-Za-z0-9._:-]. Anything else is ignored: the
     * request runs as usual and is never refused for it.
     *
     * It never replaces requestId(). The caller chooses this value, so it
     * can copy another request's id; the server id next to it in every log
     * line and in FOG-Request-Id still names the real request (ADR 0049
     * rule 6, amended 2026-12-21). It is a correlation key for the caller's
     * own tracing, not proof of which request wrote a line.
     *
     * @return string
     */
    public static function traceId()
    {
        if (null !== self::$_traceId) {
            return self::$_traceId;
        }
        self::$_traceId = '';
        $parent = self::_server('HTTP_TRACEPARENT');
        if ('' !== $parent) {
            $traceId = self::traceparentTraceId($parent);
            if (null !== $traceId) {
                self::$_traceId = $traceId;
                self::$_traceSource = 'traceparent';
                return self::$_traceId;
            }
        }
        $given = self::_server('HTTP_X_REQUEST_ID');
        if (1 === preg_match('/^[A-Za-z0-9._:\-]{1,128}$/D', $given)) {
            self::$_traceId = $given;
            self::$_traceSource = 'x-request-id';
        }

        return self::$_traceId;
    }
    /**
     * Which header traceId() came from: 'traceparent', 'x-request-id' or ''.
     *
     * @return string
     */
    public static function traceSource()
    {
        self::traceId();

        return self::$_traceSource;
    }
    /**
     * The trace-id of a W3C Trace Context `traceparent`, or null if invalid.
     *
     * version-traceid-parentid-flags, lowercase hex. Version ff is invalid.
     * Version 00 has exactly these four fields. A later version may add
     * fields after a dash, which are ignored. An all-zero trace-id or
     * parent-id is invalid.
     *
     * @param string $value The header value.
     *
     * @return string|null
     */
    public static function traceparentTraceId($value)
    {
        $value = trim((string)$value);
        if (1 !== preg_match('/^([0-9a-f]{2})-([0-9a-f]{32})-([0-9a-f]{16})-([0-9a-f]{2})(-.*)?$/sD', $value, $m)) {
            return null;
        }
        if ('ff' === $m[1]
            // PHP leaves out an unmatched last group, so isset() is the
            // test for fields after the flags.
            || ('00' === $m[1] && isset($m[5]))
            || str_repeat('0', 32) === $m[2]
            || str_repeat('0', 16) === $m[3]
        ) {
            return null;
        }

        return $m[2];
    }
    /**
     * The id part of a FOG API log line: the server id, then the caller's
     * trace id when it sent one, as `<id> trace=<trace>`.
     *
     * @return string
     */
    public static function logIds()
    {
        $trace = self::traceId();

        return self::requestId() . ('' !== $trace ? ' trace=' . $trace : '');
    }
    /**
     * The `instance` member that names this request.
     *
     * @return string
     */
    public static function instance()
    {
        return 'urn:fog:request:' . self::requestId();
    }
    /**
     * Sets or clears strict mode.
     *
     * @param bool $strict Whether to apply the versioned status rules.
     *
     * @return void
     */
    public static function setStrict($strict)
    {
        self::$strict = (bool)$strict;
    }
    /**
     * Marks the request as the fog-agent channel, or not.
     *
     * @param bool $agent Whether the request path is under /agent/v1/.
     *
     * @return void
     */
    public static function setAgentRoute($agent)
    {
        self::$agentRoute = (bool)$agent;
    }
    /**
     * Forgets the per-request state. For tests.
     *
     * @return void
     */
    public static function reset()
    {
        self::$_requestId = null;
        self::$_traceId = null;
        self::$_traceSource = '';
        self::$_logged = [];
        self::$_thrown = [];
        self::$_saveNote = '';
        self::$_scopeClass = '';
        self::$strict = false;
        self::$agentRoute = false;
        ApiVersion::setV2(false);
    }
    /**
     * Notes an answer that the router throws and does not send. A page often
     * has only the message, so the status is kept here (#4556). A daemon runs
     * for a long time and shows no page, so it keeps none.
     *
     * @param int    $status  The status of the answer.
     * @param string $message The message of the exception.
     * @param string $code    The problem code, when known by the caller.
     *
     * @return void
     */
    public static function noteThrown(int $status, string $message, string $code = ''): void
    {
        if ($status >= 400 && 'cli' !== PHP_SAPI) {
            self::$_thrown[$message] = [$status, $code];
        }
    }
    /**
     * The status and type associated with a trusted failure message.
     *
     * @param string $message The message of the exception.
     *
     * @return array{int, string}|null
     */
    public static function thrownError(string $message): ?array
    {
        return self::$_thrown[$message] ?? null;
    }
    /**
     * Writes a text to the server log, when it is not there yet.
     *
     * @param string|\Throwable $failure The failure.
     * @param string            $context The operation that failed.
     *
     * @return void
     */
    public static function logOnce($failure, string $context = ''): void
    {
        $text = $failure instanceof \Throwable ? $failure->getMessage() : $failure;
        if (!isset(self::$_logged[$text])) {
            self::logInternal($failure, $context);
        }
    }
    /**
     * Keeps the cause of a failed save, for logCause() (#4627).
     *
     * @param string $text The cause, without values. '' clears it.
     *
     * @return void
     */
    public static function noteFailedSave(string $text): void
    {
        self::$_saveNote = $text;
    }
    /**
     * Writes the pending failed save to PHP's log, and consumes the note.
     *
     * The original write is already in the fault log. Mirror its cause in
     * PHP's log when the failed save is used in a page response.
     *
     * @return bool
     */
    public static function logCause(): bool
    {
        if ('' === self::$_saveNote) {
            return false;
        }
        $cause = self::$_saveNote;
        self::$_saveNote = '';
        self::logInternal($cause, 'save');
        return true;
    }
    /**
     * Reads a request header from the server table.
     *
     * filter_input(INPUT_SERVER) reads the SAPI's original table and does not
     * see a value set at run time, so $_SERVER is the fallback.
     *
     * @param string $key The $_SERVER key.
     *
     * @return string
     */
    private static function _server($key)
    {
        $value = filter_input(INPUT_SERVER, $key);
        if (null === $value || false === $value) {
            $value = $_SERVER[$key] ?? '';
        }

        return (string)$value;
    }
    /**
     * The Content-Type of an error body.
     *
     * application/problem+json when the request asks for it, and always in
     * strict mode. Otherwise application/json, so a client that checks the
     * media type exactly keeps working.
     *
     * @return string
     */
    public static function contentType()
    {
        if (ApiVersion::typed()
            || false !== stripos(self::_server('HTTP_ACCEPT'), 'application/problem+json')
        ) {
            return 'application/problem+json';
        }

        return 'application/json';
    }
    /**
     * Whether the request is on the fog-agent channel.
     *
     * @return bool
     */
    public static function isAgentRoute()
    {
        return self::$agentRoute;
    }
    /**
     * The text every redacted 5xx carries.
     *
     * An API answer names its own field `instance`, and that text is frozen
     * (ADR 0050). Any other answer is for a person: the page shows the
     * reference below the text ($.apiErrorText(), #4556). This is the only
     * place that picks one, so no page has a copy of its own.
     *
     * @return string
     */
    public static function genericText()
    {
        // Only a Route that was made sets the mark, so do not load the class.
        return class_exists(Route::class, false) && Route::$apiRequest
            ? _('An internal error occurred. Quote the reference in instance to the administrator.')
            : _('An internal error occurred. Give the reference to your administrator.');
    }
    /**
     * The JSON a call site sends for an internal failure.
     *
     * The emitter adds the request id. The cause goes to logInternal().
     *
     * @param string $code server.internal or server.database.
     *
     * @return string
     */
    public static function internalBody($code)
    {
        return json_encode(
            ['error' => self::genericText(), 'code' => (string)$code]
        );
    }
    /**
     * The class the dispatched route serves, lowercase, or ''.
     *
     * @return string
     */
    public static function entity()
    {
        $class = strtolower((string)(Route::$matches['params']['class'] ?? ''));

        return ProblemCode::isEntity($class) ? $class : '';
    }
    /**
     * The code and the text of a miss on one class.
     *
     * @param string $class The class, or '' for a path no route owns.
     *
     * @return array [code, text]
     */
    private static function _notFoundParts($class)
    {
        $class = strtolower((string)$class);
        if (!ProblemCode::isEntity($class)) {
            return ['route.not_found', _('No such route.')];
        }
        if (ApiVersion::isV2()) {
            $name = V2Routes::codeName($class);

            return [$name . '.not_found', sprintf(_('No such %s.'), str_replace('_', ' ', $name))];
        }

        return [$class . '.not_found', sprintf(_('No such %s.'), $class)];
    }
    /**
     * The JSON a missing object answers with. The one builder: a real miss,
     * a fixed route's miss and a strict out-of-scope object all use it, so
     * their bodies are the same member for member.
     *
     * @param string $class The class of the object, or '' for no route.
     *
     * @return string
     */
    public static function notFound($class)
    {
        list($code, $text) = self::_notFoundParts($class);

        return json_encode(['error' => $text, 'code' => $code]);
    }
    /**
     * Records the class of an object a scope refusal named.
     *
     * Authorization::assertApiObjectScope() calls it just before it throws
     * the 403, so the strict mapping can answer the not-found body of that
     * class, whether or not the route has a :class segment.
     *
     * @param string $class The class of the object.
     *
     * @return void
     */
    public static function outOfScope($class)
    {
        self::$_scopeClass = strtolower((string)$class);
    }
    /**
     * Writes the full text of an internal failure to the server log.
     *
     * This is the only place the full text goes. One line, then the trace for
     * a Throwable. The admin finds it with `grep <request id>`. Under the CLI
     * one process serves many calls, so each line gets a fresh id there.
     *
     * @param \Throwable|string $what    The failure.
     * @param string            $context Optional label for where it happened.
     *
     * @return void
     */
    public static function logInternal($what, $context = '')
    {
        if ('cli' === PHP_SAPI) {
            self::$_requestId = null;
        }
        self::$_logged[$what instanceof \Throwable ? $what->getMessage() : (string)$what] = true;
        $method = \FOG\Base\FOGBase::logText(self::_server('REQUEST_METHOD'));
        $path = \FOG\Base\FOGBase::logText((string)strtok(self::_server('REQUEST_URI'), '?'));
        $line = sprintf(
            'FOG API %s %s %s: %s',
            self::logIds(),
            $method,
            $path,
            '' !== $context ? \FOG\Base\FOGBase::logText($context) . ': ' : ''
        );
        if ($what instanceof \Throwable) {
            $line .= sprintf(
                '%s: %s at %s:%d' . "\n" . '%s',
                // Log text, so the short name (ADR 0013); the file and line
                // that follow say where it came from.
                \FOG\Base\FOGBase::logText(\FOG\Base\FOGBase::shortName($what)),
                \FOG\Base\FOGBase::faultText($what->getMessage()),
                \FOG\Base\FOGBase::logText($what->getFile()),
                $what->getLine(),
                self::_traceWithoutArguments($what)
            );
        } else {
            $line .= \FOG\Base\FOGBase::faultText((string)$what);
        }
        error_log($line);
    }
    /**
     * The trace of a Throwable as getTraceAsString() lays it out, with no
     * argument values.
     *
     * With zend.exception_ignore_args Off, getTraceAsString() prints the
     * values passed to every frame. A Bearer token or a client secret that
     * reached a function on the way down would then be in the error log. A
     * frame here carries only file, line, class and function.
     *
     * @param \Throwable $e The failure.
     *
     * @return string
     */
    private static function _traceWithoutArguments(\Throwable $e)
    {
        $lines = [];
        foreach ($e->getTrace() as $i => $frame) {
            $lines[] = sprintf(
                '#%d %s: %s%s%s()',
                $i,
                isset($frame['file'])
                    ? \FOG\Base\FOGBase::logText($frame['file']) . '(' . (int)($frame['line'] ?? 0) . ')'
                    : '[internal function]',
                \FOG\Base\FOGBase::logText((string)($frame['class'] ?? '')),
                (string)($frame['type'] ?? ''),
                \FOG\Base\FOGBase::logText($frame['function'])
            );
        }
        $lines[] = '#' . count($lines) . ' {main}';

        return implode("\n", $lines);
    }
    /**
     * Whether a decoded JSON value is an object, not a list or a scalar.
     *
     * @param mixed $value The decoded value.
     *
     * @return bool
     */
    private static function _isObject($value)
    {
        return is_array($value)
            && ([] === $value || array_keys($value) !== range(0, count($value) - 1));
    }
    /**
     * Builds the problem document for one error.
     *
     * @param int               $status The status the caller chose.
     * @param string|false|null $legacy What sendResponse() got: empty, a JSON
     *                                  object string, or bare text.
     *
     * @return array The body. Its `status` member is the status to send: in
     *               strict mode it can differ from $status.
     */
    public static function build($status, $legacy)
    {
        $status = (int)$status;
        $text = is_string($legacy) ? $legacy : '';
        $decoded = '' !== $text ? json_decode($text, true) : null;
        $extra = [];
        $detail = null;
        $code = '';
        $title = '';
        $errors = null;
        $type = '';
        $instance = '';
        if (self::_isObject($decoded)) {
            // Already a problem document: keep it, but it still meets the
            // status rules and the redaction below. The CALLER's status
            // stands, never the body's: a body claiming 404 or 200 inside a
            // 500 would otherwise lower the status and skip the redaction.
            if (isset($decoded['status'], $decoded['type'])
                && is_int($decoded['status'])
                && is_string($decoded['type'])
            ) {
                $type = $decoded['type'];
                $instance = is_string($decoded['instance'] ?? null) ? $decoded['instance'] : '';
                if (isset($decoded['detail']) && is_scalar($decoded['detail'])) {
                    $detail = (string)$decoded['detail'];
                }
            }
            if (null === $detail && isset($decoded['error']) && is_scalar($decoded['error'])) {
                $detail = (string)$decoded['error'];
            }
            $code = isset($decoded['code']) && is_string($decoded['code'])
                ? $decoded['code']
                : '';
            $title = isset($decoded['title']) && is_string($decoded['title'])
                ? $decoded['title']
                : '';
            if (isset($decoded['errors']) && is_array($decoded['errors'])) {
                $errors = $decoded['errors'];
            }
            foreach ($decoded as $key => $value) {
                if (!in_array($key, self::OWNED, true)) {
                    $extra[$key] = $value;
                }
            }
        } elseif ('' !== $text) {
            $detail = $text;
        }
        if ('' !== $code && !ProblemCode::isRegistered($code)) {
            error_log(
                'FOG API ' . self::logIds() . ": unregistered problem code '$code'"
            );
            $code = '';
        }
        if ('' === $code) {
            $code = self::_defaultCode($status);
        }
        // ADR 0049 rule 7. Only a versioned prefix applies these.
        if (ApiVersion::typed()) {
            if (HTTPResponseCodes::HTTP_NOT_ACCEPTABLE === $status) {
                $status = HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY;
            } elseif (HTTPResponseCodes::HTTP_BAD_REQUEST === $status
                && 0 === strpos($code, 'validation.')
            ) {
                $status = HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY;
            } elseif (HTTPResponseCodes::HTTP_FORBIDDEN === $status
                && 'auth.out_of_scope' === $code
            ) {
                // The body of a real miss on that class, with nothing of the
                // refusal left.
                $status = HTTPResponseCodes::HTTP_NOT_FOUND;
                $class = '' !== self::$_scopeClass ? self::$_scopeClass : self::entity();
                list($code, $detail) = self::_notFoundParts($class);
                $title = '';
                $errors = null;
                $extra = [];
                $type = '';
            }
        }
        if ('' === $title) {
            $title = ProblemCode::title($code);
        }
        if ($status >= 500) {
            // The cause stays in the log. The client gets the request id, the
            // problem members and the legacy `error` key; nothing a call site
            // added survives. A code registered for a 4xx (a body that said
            // host.not_found inside a 500) would tell the client the wrong
            // thing, so a 5xx keeps only a code registered as a 5xx.
            $registered = ProblemCode::lookup($code);
            if (null === $registered || (int)$registered[0] < 500) {
                $code = self::_defaultCode($status);
            }
            // The answer names this request, so the log must hold it too
            // (#4543). A caller that gave no cause may not have logged one.
            // Only for 500: anybody can send an unmatched method (501).
            if (500 === $status && null === $detail && !self::$_logged) {
                self::logInternal('The request failed and gave no cause');
            } elseif (null !== $detail
                && self::genericText() !== $detail
                && !isset(self::$_logged[$detail])
            ) {
                self::logInternal($detail);
            }
            // A 503 is a condition the client may act on (retry later), not a
            // fault in the server's own code, so "an internal error occurred"
            // misleads it. A 503 whose code is registered as a 503
            // (server.busy, server.unavailable) says the registry's own title
            // instead. It is the registry's text, never the call site's, so
            // nothing a call site wrote reaches the client. 500 and 501 keep
            // the generic sentence.
            $registered = ProblemCode::lookup($code);
            $detail = 503 === $status && null !== $registered && 503 === (int)$registered[0]
                ? $registered[1]
                : self::genericText();
            $errors = null;
            $extra = [];
            // A call site's title ('Import Failed') or a passed-through
            // type and instance are call-site text too.
            $title = ProblemCode::title($code);
            $type = '';
            $instance = '';
        }
        $body = [
            'type' => '' !== $type ? $type : self::TYPE_BASE . ProblemCode::typeAnchor($code),
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'instance' => '' !== $instance ? $instance : self::instance(),
            'code' => $code
        ];
        if (null !== $errors) {
            $body['errors'] = $errors;
        }
        // #3216: the caller's own trace id, so a client can match an error
        // to its trace. `instance` keeps the server's id.
        if ('' !== self::traceId()) {
            $body['traceId'] = self::traceId();
        }
        // v2 has no legacy key, and names each field as its own document does.
        if (ApiVersion::isV2()) {
            return V2Entity::renameProblem($body + $extra);
        }
        $body['error'] = $detail;

        return $body + $extra;
    }
    /**
     * The code an error gets when its call site gave none.
     *
     * @param int $status The status.
     *
     * @return string
     */
    private static function _defaultCode($status)
    {
        switch ($status) {
            case 400:
                return 'request.invalid';
            case 401:
                return 'auth.unauthenticated';
            case 403:
                return 'auth.forbidden';
            case 404:
                return self::_notFoundParts(self::entity())[0];
            case 405:
                return 'request.method_not_allowed';
            case 406:
                return 'request.refused';
            case 409:
                return 'request.conflict';
            case 412:
                return 'request.precondition_failed';
            case 413:
                return 'request.too_large';
            case 422:
                return 'validation.failed';
            case 429:
                return 'rate_limit.exceeded';
            case 500:
                return 'server.internal';
            case 501:
                return 'server.not_implemented';
            case 503:
                return 'server.unavailable';
        }

        return $status >= 500 ? 'server.internal' : 'request.invalid';
    }
}
