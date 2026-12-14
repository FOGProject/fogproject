<?php
/**
 * FOGBase::aesencrypt() throws a \RuntimeException on a failure (#2830).
 *
 * It used to echo a JSON error and exit, which ended the request that called
 * it. Worse, a caller that returned '' would have stored an empty ciphertext
 * as a secret, or sent an empty client reply. A wrong-length key now throws,
 * echoes nothing and does not exit.
 *
 * An exit() would end this script before finish(), with status 0 and no
 * check printed. The shutdown function turns that into a failure.
 *
 * Usage: php tests/aesencrypt-throws.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGBase;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('aesencrypt-throws');
$t = new FogChecks();

// A constant, defined at the end, marks that the checks ran to the end.
register_shutdown_function(function () {
    if (!defined('AESENCRYPT_THROWS_FINISHED')) {
        fwrite(STDOUT, "FAIL: aesencrypt() ended the script (exit) before the checks finished\n");
        exit(1);
    }
});

// A 32-hex key is 16 bytes: the wrong length for aes-256-cbc.
$shortKey = str_repeat('ab', 16);
$thrown = null;
ob_start();
try {
    FOGBase::aesencrypt('Hunter2-pass', $shortKey);
} catch (\RuntimeException $e) {
    $thrown = $e;
}
$echoed = (string)ob_get_clean();
$t->check('a wrong-length key throws \RuntimeException', null !== $thrown);
$t->check("a wrong-length key echoes nothing [$echoed]", '' === $echoed);
$t->check(
    'the exception message is not empty',
    null !== $thrown && '' !== $thrown->getMessage()
);

// certEncrypt() with a stored client key of the wrong length answers '#!ihc'
// (redo the key exchange), not the RuntimeException: sendData() echoes the
// requestClientInfo payload, in the clear, beside any other error.
class AesencryptThrowsProbe extends FOGBase
{
    /**
     * Calls the protected certEncrypt().
     *
     * @param string $data the data
     *
     * @return string
     */
    public static function enc($data)
    {
        return self::certEncrypt($data);
    }
}
// A Host whose constructor skips the database: only isValid() and the
// pub_key are read.
FOGBase::$Host = new class ($shortKey) extends \FOG\Items\Host {
    /** @var string */
    private $pubKey;
    /**
     * @param string $key the stored pub_key
     */
    public function __construct($key)
    {
        $this->pubKey = $key;
    }
    /**
     * @return bool
     */
    public function isValid()
    {
        return true;
    }
    /**
     * @param string $key the field
     *
     * @return string
     */
    public function get($key = '')
    {
        return 'pub_key' === $key ? $this->pubKey : '';
    }
};
$certCode = null;
ob_start();
try {
    AesencryptThrowsProbe::enc('{"ADPass":"secret"}');
} catch (\RuntimeException $e) {
    $certCode = 'RuntimeException';
} catch (\Exception $e) {
    $certCode = $e->getMessage();
}
$echoed = (string)ob_get_clean();
$t->check("certEncrypt() with a short client key answers #!ihc [$certCode]", '#!ihc' === $certCode);
$t->check("certEncrypt() echoes nothing [$echoed]", '' === $echoed);

// A good round trip still works.
$plain = 'Hunter2-pass';
$goodKey = str_repeat('ab', 32);
$sealed = FOGBase::aesencrypt($plain, $goodKey);
$t->check(
    'a good 64-hex key round-trips through aesdecrypt()',
    $plain === FOGBase::aesdecrypt($sealed, hex2bin($goodKey), 'aes-256-cbc')
);

define('AESENCRYPT_THROWS_FINISHED', true);
$t->finish();
