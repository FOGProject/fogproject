<?php
/**
 * FOGSSH::readRange() returns exactly the bytes asked for, or throws (#3574).
 *
 * A subclass of the real FOGSSH gives a local URL in place of the ssh2 one, so
 * the real open, seek and read loop run.
 *
 * Usage: php tests/fogssh-read-range.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Net\FOGSSH;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fogssh-read-range');
$t = new FogChecks();

/** The session, with the remote path as a local URL. */
class RangeSsh extends FOGSSH
{
    public function sftpUrl($path)
    {
        return $path;
    }
}

/** A stream that gives 3 bytes for a read, and that can fail to seek. */
class ShortStream
{
    /** @var resource|null the stream context PHP sets */
    public $context;
    /** @var string the bytes of the file */
    public static $data = '';
    /** @var bool a seek fails */
    public static $noSeek = false;
    /** @var int where the next read starts */
    private $_at = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return true;
    }
    public function stream_read($count)
    {
        $got = (string)substr(self::$data, $this->_at, min(3, $count));
        $this->_at += strlen($got);
        return $got;
    }
    public function stream_seek($offset, $whence)
    {
        if (self::$noSeek) {
            return false;
        }
        $this->_at = $offset;
        return true;
    }
    public function stream_tell()
    {
        return $this->_at;
    }
    public function stream_eof()
    {
        return $this->_at >= strlen(self::$data);
    }
    public function stream_stat()
    {
        return [];
    }
}
stream_wrapper_register('shortread', ShortStream::class);

$ssh = new RangeSsh();
$fails = static function (string $path, int $offset, int $length) use ($ssh) {
    try {
        $ssh->readRange($path, $offset, $length);
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};

$file = tempnam(sys_get_temp_dir(), 'range');
register_shutdown_function('unlink', $file);
file_put_contents($file, 'abcdefghij');
$t->check('the start of a file', 'abc' === $ssh->readRange($file, 0, 3));
$t->check('the end of a file', 'hij' === $ssh->readRange($file, 7, 3));
$t->check('no bytes', '' === $ssh->readRange($file, 4, 0));
$t->check('a file that ends first throws', false !== strpos($fails($file, 8, 3), 'cannot be read at byte 10'));
$t->check('an offset past the end throws', '' !== $fails($file, 11, 1));
$t->check('a missing file throws', false !== strpos($fails($file . '.no', 0, 1), 'cannot be opened'));

// A sparse file: 5 GiB of hole, then the marker.
$at = 5 * 1073741824;
$handle = fopen($file, 'cb');
if (ftruncate($handle, $at) && 0 === fseek($handle, $at)) {
    fwrite($handle, 'marker');
    fclose($handle);
    $t->check('an offset of 5 GiB', "\0marker" === $ssh->readRange($file, $at - 1, 7));
} else {
    $t->check('this file system has no file of 5 GiB', false);
}

ShortStream::$data = implode('', range('a', 'z'));
$t->check('short reads are put together', substr(ShortStream::$data, 5, 17) === $ssh->readRange('shortread://x', 5, 17));
$t->check('short reads up to the end, then no more, throw', '' !== $fails('shortread://x', 20, 7));
ShortStream::$noSeek = true;
$t->check('a seek that fails throws', '' !== $fails('shortread://x', 5, 2));

$t->finish();
