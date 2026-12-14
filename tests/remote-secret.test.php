<?php
/**
 * RemoteSecret: the API token of a remote server is encrypted under the key
 * file remote.key.
 *
 * ADR 0055, slice 3b. The puller must send the token to the source server, so
 * it is stored encrypted (aes-256-cbc, cipher passed explicitly). This checks
 * the key reader the way tests/webhook-secretbox.test.php checks the webhook
 * key, and the round trip:
 *
 *   - no key file, an empty file, a short key and a non-hex key all read as
 *     null, and encrypt() refuses (fail closed) instead of reaching
 *     aesencrypt(), whose answer to a bad key is exit()
 *   - the key is read from remote.key and from no other file of secrets/: a
 *     webhook.key with a good key does not make it readable
 *   - a good key round-trips a token, and the ciphertext is not the token
 *   - decrypt() answers null for text that is not a ciphertext, or when the
 *     key is gone, instead of reaching aesdecrypt(), whose answer to a
 *     malformed one is '' (it was exit() before #2796)
 *   - the same token encrypts to a different ciphertext each time (random IV)
 *
 * The installer's key helper is pinned in tests/remote-key.test.sh.
 *
 * Usage: php tests/remote-secret.test.php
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

use FOG\Util\RemoteSecret;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-remote-secret-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/remote.key';
$otherFile = $keyDir . '/webhook.key';
mkdir($keyDir, 0700, true);
register_shutdown_function(function () use ($keyFile, $otherFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @unlink($otherFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('remote-secret');
FogTestHarness::fakeDb();
$t = new FogChecks();

$t->check('no key file reads as null', null === RemoteSecret::key());
$refused = false;
try {
    RemoteSecret::encrypt('token-abc');
} catch (\RuntimeException $e) {
    $refused = true;
}
$t->check('and encrypt() refuses, instead of reaching exit()', $refused);

foreach ([
    'an empty file' => '',
    'a 63 character key' => str_repeat('a', 63),
    'a 65 character key' => str_repeat('a', 65),
    'a non-hex key' => str_repeat('z', 64),
] as $label => $text) {
    file_put_contents($keyFile, $text);
    $t->check("$label reads as null", null === RemoteSecret::key());
}
unlink($keyFile);

// Another key of secrets/ must not stand in for this one.
file_put_contents($otherFile, bin2hex(random_bytes(32)));
$t->check('a good webhook.key does not make remote.key readable', null === RemoteSecret::key());
unlink($otherFile);

$key = bin2hex(random_bytes(32));
file_put_contents($keyFile, $key . "\n");
$t->check('a 64 hex character key reads, trimmed', $key === RemoteSecret::key());

$token = 'fog_' . bin2hex(random_bytes(24));
$stored = RemoteSecret::encrypt($token);
$t->check('the ciphertext is not the token', false === strpos($stored, $token));
$t->check(
    'and has the iv|data shape the decrypt guard expects',
    1 === preg_match('/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/', $stored)
);
$t->check('decrypt() returns the token', $token === RemoteSecret::decrypt($stored));
$t->check(
    'the same token encrypts to a different ciphertext each time',
    $stored !== RemoteSecret::encrypt($token)
);
$t->check('a malformed ciphertext decrypts to null', null === RemoteSecret::decrypt('not a ciphertext'));
$t->check('and so does an empty one', null === RemoteSecret::decrypt(''));
$t->check('and a null one', null === RemoteSecret::decrypt(null));

// A different key must not hand back the token (CBC with no padding returns
// garbage under a wrong key, so this is "not the token", not "null").
file_put_contents($keyFile, bin2hex(random_bytes(32)));
$t->check(
    'a different key does not return the token',
    $token !== RemoteSecret::decrypt($stored)
);
unlink($keyFile);
$t->check('with the key gone, decrypt() answers null', null === RemoteSecret::decrypt($stored));

$t->finish();
