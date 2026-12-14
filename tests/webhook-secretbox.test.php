<?php
/**
 * SecretBox: the webhook endpoint secret is encrypted under the key file,
 * and the hash is the shown-once check.
 *
 * ADR 0051 section 6. The sender signs with the endpoint secret, so it is
 * stored encrypted (aes-256-cbc, cipher passed explicitly) as well as hashed.
 * This checks the key reader the way BootPin::revealKey() is checked, and the
 * round trip:
 *
 *   - no key file, an empty file, a short key and a non-hex key all read as
 *     null, and encrypt() refuses (fail closed) instead of reaching
 *     aesencrypt(), whose answer to a bad key is exit()
 *   - a good key round-trips a secret, and the ciphertext is not the secret
 *   - decrypt() answers null for text that is not a ciphertext, or when the
 *     key is gone, instead of reaching aesdecrypt(), whose answer to a
 *     malformed one is '' (it was exit() before #2796)
 *   - the same secret encrypts to a different ciphertext each time (random
 *     IV) and hash() is the sha256 of it
 *
 * The installer's key helper is pinned in tests/webhook-sender-daemon.test.php.
 *
 * Usage: php tests/webhook-secretbox.test.php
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

use FOG\Webhook\SecretBox;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns.
$keyRoot = (string)tempnam(sys_get_temp_dir(), 'fog-webhook-secretbox-');
unlink($keyRoot);
define('FOG_PKI_DIR', $keyRoot);
$keyDir = $keyRoot . '/secrets';
$keyFile = $keyDir . '/webhook.key';
mkdir($keyDir, 0700, true);
register_shutdown_function(function () use ($keyFile, $keyDir, $keyRoot) {
    @unlink($keyFile);
    @rmdir($keyDir);
    @rmdir($keyRoot);
});

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('webhook-secretbox');
FogTestHarness::fakeDb();
$t = new FogChecks();

$t->check('no key file reads as null', null === SecretBox::key());
$refused = false;
try {
    SecretBox::encrypt('whsec_abc');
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
    $t->check("$label reads as null", null === SecretBox::key());
}

$key = bin2hex(random_bytes(32));
file_put_contents($keyFile, $key . "\n");
$t->check('a 64 hex character key reads, trimmed', $key === SecretBox::key());

$secret = 'whsec_' . bin2hex(random_bytes(16));
$stored = SecretBox::encrypt($secret);
$t->check('the ciphertext is not the secret', false === strpos($stored, $secret));
$t->check(
    'and has the iv|data shape the decrypt guard expects',
    1 === preg_match('/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/', $stored)
);
$t->check('decrypt() returns the secret', $secret === SecretBox::decrypt($stored));
$t->check(
    'the same secret encrypts to a different ciphertext each time',
    $stored !== SecretBox::encrypt($secret)
);
$t->check('a malformed ciphertext decrypts to null', null === SecretBox::decrypt('not a ciphertext'));
$t->check('and so does an empty one', null === SecretBox::decrypt(''));
$t->check('and a null one', null === SecretBox::decrypt(null));
$t->check('hash() is the sha256 of the secret', hash('sha256', $secret) === SecretBox::hash($secret));
$t->check('and is 64 hex characters', 1 === preg_match('/^[0-9a-f]{64}$/', SecretBox::hash($secret)));

// A different key must not hand back the secret (CBC with no padding returns
// garbage under a wrong key, so this is "not the secret", not "null").
file_put_contents($keyFile, bin2hex(random_bytes(32)));
$t->check(
    'a different key does not return the secret',
    $secret !== SecretBox::decrypt($stored)
);
unlink($keyFile);
$t->check('with the key gone, decrypt() answers null', null === SecretBox::decrypt($stored));

$t->finish();
