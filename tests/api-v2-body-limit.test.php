<?php
/**
 * The reader of a request body stops at RouteRequest::MAX_V2_BODY on
 * /api/v2, and has no limit on the other routes (#4409).
 *
 * The CLI SAPI fills no php://input, so this file swaps the php:// stream
 * wrapper for one that counts the bytes that are read from it:
 *
 *  - v2: a body of 13 MB is a 413, and the reader took the limit, one byte and
 *    at most one stream chunk. With no Content-Length and with a wrong one;
 *  - v2: a body of exactly the limit is returned whole;
 *  - not v2: 13 MB is returned whole, and _jsonBody() reads it as empty
 *    (tests/json-body-limit.test.php). A gzip body is unpacked.
 *
 * This file needs no database. tests/api-v2-body-limit-db.test.php sends real
 * requests.
 *
 * Usage: php tests/api-v2-body-limit.test.php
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

use FOG\Router\ApiVersion;
use FOG\Router\RouteProblem;
use FOG\Router\RouteRequest;

require_once __DIR__ . '/lib/fog-test-harness.php';

/**
 * Serves php://input from a string, and counts what is read from it.
 */
class CountingInput
{
    /** @var string the request body */
    public static $body = '';
    /** @var int */
    public static $read = 0;
    /** @var resource|null set by PHP */
    public $context;
    /** @var int */
    private $_pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return 'php://input' === $path;
    }

    public function stream_read($count)
    {
        $out = (string)substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($out);
        self::$read += strlen($out);

        return $out;
    }

    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }
}

FogTestHarness::boot('api-v2-body-limit');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * Runs one reader against a body.
 *
 * @param bool   $v2     Whether the request is on /api/v2.
 * @param string $reader The method of RouteRequest.
 * @param string $body   The body.
 *
 * @return mixed What the reader answered, or the RouteProblem it threw.
 */
$run = static function ($v2, $reader, $body) {
    CountingInput::$body = $body;
    CountingInput::$read = 0;
    ApiVersion::setV2($v2);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', 'CountingInput');
    try {
        return call_user_func([RouteRequest::class, $reader]);
    } catch (RouteProblem $e) {
        return $e;
    } finally {
        stream_wrapper_restore('php');
        ApiVersion::setV2(false);
    }
};
$limit = 8388608;
$pad = static function ($bytes) {
    return str_pad('{"name":"a"}', $bytes);
};
$large = $pad(13 * 1048576);

foreach (['no Content-Length' => null, 'a Content-Length of 10' => '10'] as $label => $length) {
    unset($_SERVER['CONTENT_LENGTH']);
    if (null !== $length) {
        $_SERVER['CONTENT_LENGTH'] = $length;
    }
    foreach (['_rawRequestBody', '_jsonBody'] as $reader) {
        $got = $run(true, $reader, $large);
        $t->check(
            "v2 $reader, $label: 13 MB is a 413",
            $got instanceof RouteProblem && 413 === $got->getCode()
        );
        $t->check(
            "v2 $reader, $label: it read " . CountingInput::$read . ' bytes',
            CountingInput::$read > $limit && CountingInput::$read <= $limit + 1 + 8192
        );
    }
}
unset($_SERVER['CONTENT_LENGTH']);
$got = $run(true, '_rawRequestBody', $pad($limit + 1));
$t->check('v2: one byte over the limit is a 413', $got instanceof RouteProblem && 413 === $got->getCode());
$exact = $pad($limit);
$t->check('v2: a body of the limit is returned whole', $exact === $run(true, '_rawRequestBody', $exact));
$t->check('v2: a small body is returned whole', '{"a":1}' === $run(true, '_rawRequestBody', '{"a":1}'));

// ---- the other routes.
$t->check('not v2: 13 MB is returned whole', $large === $run(false, '_rawRequestBody', $large));
$t->check('not v2: _jsonBody() reads 13 MB as empty', [] === $run(false, '_jsonBody', $large));
$_SERVER['HTTP_CONTENT_ENCODING'] = 'gzip';
$t->check(
    'not v2: a gzip body is unpacked',
    ['name' => 'a'] === $run(false, '_jsonBody', (string)gzencode('{"name":"a"}'))
);
unset($_SERVER['HTTP_CONTENT_ENCODING']);

$t->finish();
