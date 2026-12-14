<?php
/**
 * FOGBase::aesdecrypt() answers '' for a value it cannot decrypt (#2796).
 *
 * It used to echo the openssl error and exit, which ended the request that
 * called it: one bad host row ended a whole REST list, a client endpoint or a
 * daemon loop. A value openssl cannot decrypt now answers '', like the other
 * bad input, and the openssl error goes to the PHP error log.
 *
 * An exit() would end this script before finish(), with status 0 and no
 * check printed. The shutdown function turns that into a failure.
 *
 * Usage: php tests/aesdecrypt-no-exit.test.php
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

FogTestHarness::boot('aesdecrypt-no-exit');
$t = new FogChecks();

// A constant, defined at the end, marks that the checks ran to the end.
register_shutdown_function(function () {
    if (!defined('AESDECRYPT_NO_EXIT_FINISHED')) {
        fwrite(STDOUT, "FAIL: aesdecrypt() ended the script (exit) before the checks finished\n");
        exit(1);
    }
});

// The PHP error log goes to a file this test owns, so the check can read it.
$log = (string)tempnam(sys_get_temp_dir(), 'fog-aesdecrypt-log-');
ini_set('error_log', $log);

// Well-formed hex, a 16-byte IV and a key, but a ciphertext openssl refuses:
// one byte is not a whole block under OPENSSL_NO_PADDING.
$iv = str_repeat('00', 16);
$key = str_repeat('11', 16);
$cases = [
    'a one-byte ciphertext' => "$iv|01|$key",
    'the #2796 example' => '00|01|02',
    'no key part' => "$iv|01",
];
foreach ($cases as $what => $value) {
    ob_start();
    $out = FOGBase::aesdecrypt($value);
    $echoed = (string)ob_get_clean();
    $t->check("$what: answers '' [" . var_export($out, true) . ']', '' === $out);
    $t->check("$what: echoes nothing [$echoed]", '' === $echoed);
}

$logged = (string)file_get_contents($log);
@unlink($log);
$t->check(
    'the openssl failure is in the PHP error log',
    false !== strpos($logged, 'FOG aesdecrypt: openssl_decrypt failed')
);
$t->check(
    'the log line does not hold the value',
    false === strpos($logged, $key) && false === strpos($logged, $iv)
);

// A good round trip still works.
$plain = 'Hunter2-pass';
$goodKey = str_repeat('ab', 32);
$sealed = FOGBase::aesencrypt($plain, $goodKey);
$t->check(
    'a value aesencrypt() sealed still decrypts',
    $plain === FOGBase::aesdecrypt($sealed, hex2bin($goodKey), 'aes-256-cbc')
);

define('AESDECRYPT_NO_EXIT_FINISHED', true);
$t->finish();
