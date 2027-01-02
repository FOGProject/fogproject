<?php
/**
 * FOGSSH::exists() asks the node each time (#4503).
 *
 * PHP keeps the last good stat of a path, and ssh2_sftp_rename() does not clear
 * it. So exists() could say that a file is there after it moved, and a caller
 * then leaves the old file aside instead of putting it back.
 *
 * The real exists() runs. Only the ssh2.sftp stream is a stand-in.
 *
 * Usage: php tests/fogssh-exists-stat-cache.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('fogssh-exists-stat-cache');
$t = new FogChecks();

/** A node with one file, which $there puts there or takes away. */
class SscStream
{
    /** @var resource|null */
    public $context;
    public static $there = true;

    public function url_stat($path, $flags)
    {
        return self::$there ? stat(__FILE__) : false;
    }
}

if (in_array('ssh2.sftp', stream_get_wrappers(), true)) {
    stream_wrapper_unregister('ssh2.sftp');
}
stream_wrapper_register('ssh2.sftp', SscStream::class);

$class = new \ReflectionClass(\FOG\Net\FOGSSH::class);
$ssh = $class->newInstanceWithoutConstructor();
$set = static function (string $name, $value) use ($class, $ssh) {
    $property = $class->getProperty($name);
    $property->setAccessible(true);
    $property->setValue($ssh, $value);
};
// An open session: sftp() then opens nothing.
$link = fopen('php://memory', 'r');
$set('_link', $link);
$set('_sftp', 'node');

$t->check('the file is there', true === $ssh->exists('/opt/fog/snapins/a.sh'));
SscStream::$there = false;
$t->check('after it moved, it is not there', false === $ssh->exists('/opt/fog/snapins/a.sh'));

$set('_link', null);
$set('_sftp', null);
fclose($link);

$t->finish();
