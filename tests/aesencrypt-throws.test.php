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
