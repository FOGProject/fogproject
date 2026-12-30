<?php
/**
 * Route::_jsonBody() has one size limit, for a plain and a compressed body.
 *
 * The CLI fills no php://input, so this file swaps the php:// stream wrapper
 * for one that serves a string and counts the bytes that are read.
 *
 * Needs no database.
 *
 * Usage: php tests/json-body-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

/**
 * Serves php://input from a string, and counts what is read from it.
 */
class JsonBodyInput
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

FogTestHarness::boot('json-body-limit');
$t = new FogChecks();
$limit = Route::MAX_DECOMPRESSED_BODY;
$read = static function ($body, $encoding = '') {
    JsonBodyInput::$body = $body;
    JsonBodyInput::$read = 0;
    $_SERVER['HTTP_CONTENT_ENCODING'] = $encoding;
    $ref = new \ReflectionMethod(Route::class, '_jsonBody');
    $ref->setAccessible(true);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', JsonBodyInput::class);
    try {
        return $ref->invoke(null);
    } finally {
        stream_wrapper_restore('php');
    }
};
$json = static function ($bytes) {
    return str_pad('{"name":"a"}', $bytes);
};

$t->check('a small body is read', ['name' => 'a'] === $read($json(12)));
$t->check('a body of the limit is read', ['name' => 'a'] === $read($json($limit)));
$t->check('one byte more reads as empty', [] === $read($json($limit + 1)));
$t->check('a body of 13 MB reads as empty', [] === $read($json(13631488)));
$t->check(
    'and the reader stops near the limit: ' . JsonBodyInput::$read,
    JsonBodyInput::$read <= $limit + 1 + 8192
);
$t->check('a gzip body of the limit is read', ['name' => 'a'] === $read((string)gzencode($json($limit)), 'gzip'));
$t->check('a gzip body over the limit reads as empty', [] === $read((string)gzencode($json($limit + 1)), 'gzip'));

$t->finish();
