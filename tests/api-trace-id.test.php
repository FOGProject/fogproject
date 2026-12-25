<?php
/**
 * A caller's trace id is echoed and logged beside the server id (#3216).
 *
 * - A valid W3C traceparent, else an X-Request-Id of 1 to 128 characters
 *   from [A-Za-z0-9._:-], comes back in FOG-Trace-Id (and an X-Request-Id
 *   also in X-Request-Id) and in `traceId` of a problem document.
 * - FOG-Request-Id and `instance` stay the server's own random id, whatever
 *   the caller sends: a caller cannot choose the id the log is keyed on
 *   (ADR 0049 rule 6, amended 2026-12-21).
 * - A malformed value is ignored, never refused: the request answers as it
 *   would without the header.
 * - Problem::traceparentTraceId() follows W3C Trace Context: lowercase hex,
 *   version ff invalid, version 00 exactly four fields, a later version may
 *   carry more, an all-zero trace-id or parent-id is invalid.
 *
 * Usage: php tests/api-trace-id.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Router\Problem;

require_once __DIR__ . '/lib/route-request-child.php';

if (routeChildIsChild()) {
    routeRunChild('api-trace-id');
    exit(0);
}

$t = new FogChecks();

// The parser, with no request.
FogTestHarness::boot('api-trace-id');
$trace = '4bf92f3577b34da6a3ce929d0e0e4736';
$valid = "00-$trace-00f067aa0ba902b7-01";
$parse = [
    $valid => $trace,
    "00-$trace-00f067aa0ba902b7-00" => $trace,
    "01-$trace-00f067aa0ba902b7-01-future" => $trace,
    "01-$trace-00f067aa0ba902b7-01" => $trace,
    "00-$trace-00f067aa0ba902b7-01-extra" => null,
    "ff-$trace-00f067aa0ba902b7-01" => null,
    '00-' . strtoupper($trace) . '-00f067aa0ba902b7-01' => null,
    '00-' . str_repeat('0', 32) . '-00f067aa0ba902b7-01' => null,
    "00-$trace-" . str_repeat('0', 16) . '-01' => null,
    "00-$trace-00f067aa0ba902b7" => null,
    "0-$trace-00f067aa0ba902b7-01" => null,
    '' => null,
    'garbage' => null,
];
foreach ($parse as $value => $want) {
    $t->check("traceparent '$value' -> " . var_export($want, true), $want === Problem::traceparentTraceId($value));
}

if (!routeChildAvailable($t)) {
    $t->finish();
}

$tls = ['HTTPS' => 'on', 'REMOTE_ADDR' => '192.168.102.20'];
$run = static function (array $server) use ($tls) {
    return routeChild(__FILE__, [], $tls + $server, '/fog/api/v1/host');
};
$header = static function ($headers, $name) {
    return preg_match('/^' . preg_quote($name, '/') . ': (.*)$/mi', (string)$headers, $m) ? trim($m[1]) : null;
};

// Nothing sent: the server id only.
list($code, , $body, $headers) = $run([]);
$serverId = $header($headers, 'FOG-Request-Id');
$t->check("no trace header: a 32-hex FOG-Request-Id (got $serverId)", 1 === preg_match('/^[0-9a-f]{32}$/', (string)$serverId));
$t->check('no trace header: no FOG-Trace-Id', null === $header($headers, 'FOG-Trace-Id'));
$t->check('no trace header: no traceId in the body', false === strpos($body, 'traceId'));

// traceparent.
list($code, , $body, $headers) = $run(['HTTP_TRACEPARENT' => $valid]);
$t->check("traceparent: FOG-Trace-Id is its trace-id", $trace === $header($headers, 'FOG-Trace-Id'));
$t->check('traceparent: FOG-Request-Id is still a server id, not the trace-id', $trace !== $header($headers, 'FOG-Request-Id') && 1 === preg_match('/^[0-9a-f]{32}$/', (string)$header($headers, 'FOG-Request-Id')));
$t->check('traceparent: the problem carries traceId', false !== strpos($body, '"traceId":"' . $trace . '"'));
$t->check('traceparent: instance is the server id', false !== strpos($body, 'urn:fog:request:' . $header($headers, 'FOG-Request-Id')));
$t->check('traceparent: no X-Request-Id echo', null === $header($headers, 'X-Request-Id'));

// X-Request-Id.
$rid = 'req-2026.12.21:abc_DEF';
list(, , $body, $headers) = $run(['HTTP_X_REQUEST_ID' => $rid]);
$t->check('X-Request-Id: echoed in FOG-Trace-Id and X-Request-Id', $rid === $header($headers, 'FOG-Trace-Id') && $rid === $header($headers, 'X-Request-Id'));
$t->check('X-Request-Id: FOG-Request-Id is not the caller value', $rid !== $header($headers, 'FOG-Request-Id'));
$t->check('X-Request-Id: the problem carries traceId', false !== strpos($body, '"traceId":"' . $rid . '"'));

// Both: traceparent wins.
list(, , , $headers) = $run(['HTTP_TRACEPARENT' => $valid, 'HTTP_X_REQUEST_ID' => $rid]);
$t->check('both: the traceparent wins', $trace === $header($headers, 'FOG-Trace-Id'));
// A bad traceparent falls back to a good X-Request-Id.
list(, , , $headers) = $run(['HTTP_TRACEPARENT' => 'nope', 'HTTP_X_REQUEST_ID' => $rid]);
$t->check('a bad traceparent falls back to X-Request-Id', $rid === $header($headers, 'FOG-Trace-Id'));

// A forged copy of another request's server id is only a trace id.
list(, , , $headers) = $run(['HTTP_X_REQUEST_ID' => $serverId]);
$t->check('a copied server id comes back as a trace id only', $serverId === $header($headers, 'FOG-Trace-Id') && $serverId !== $header($headers, 'FOG-Request-Id'));

// Malformed: ignored, never refused.
list($plainCode, , $plainBody) = $run([]);
foreach (
    [
        'too long' => str_repeat('a', 129),
        'a space' => 'a b',
        'a quote' => 'a"b',
        'CRLF text' => "a\\r\\nX-Evil: 1",
        'a semicolon' => 'a;b',
        'empty' => '',
    ] as $label => $value
) {
    list($code, , $body, $headers) = $run(['HTTP_X_REQUEST_ID' => $value]);
    $t->check("X-Request-Id $label: ignored, same answer ($code)", $plainCode === $code && null === $header($headers, 'FOG-Trace-Id') && false === strpos($body, 'traceId'));
}
list($code, , , $headers) = $run(['HTTP_X_REQUEST_ID' => str_repeat('a', 128)]);
$t->check('X-Request-Id of 128 characters is accepted', str_repeat('a', 128) === $header($headers, 'FOG-Trace-Id'));
list($code, , , $headers) = $run(['HTTP_TRACEPARENT' => 'ff-' . $trace . '-00f067aa0ba902b7-01']);
$t->check("traceparent version ff: ignored, same answer ($code)", $plainCode === $code && null === $header($headers, 'FOG-Trace-Id'));

// The log line carries both ids.
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Deprecation.php')
    . (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Router/Problem.php');
$t->check('log lines use logIds() (server id, then trace=)', 3 === substr_count($src, 'logIds(),') + substr_count($src, "'FOG API ' . self::logIds()"));
Problem::reset();
$_SERVER['HTTP_X_REQUEST_ID'] = 'abc';
$t->check('logIds() is "<server id> trace=abc"', 1 === preg_match('/^[0-9a-f]{32} trace=abc$/', Problem::logIds()));
unset($_SERVER['HTTP_X_REQUEST_ID']);

$t->finish();
