<?php
/**
 * certDecrypt() finds the client communication key after #2336.
 *
 * The installer moved the default storage-node SSL path from
 * /opt/fog/snapins/ssl to the client zone, /opt/fog/pki/client, and retires
 * the old directory. A storage-node row can still name the old path: schema
 * step 507 rewrites only the default, and a node's row changes only when the
 * node is installed again. certDecrypt() used to take the first row whose
 * DIRECTORY was readable and then fail on the key inside it.
 *
 * Executed here, against the real FOGBase::certDecrypt() and the harness's
 * fake connection, with FOG_BASE_DIR pointed at a scratch tree:
 *   - a row naming a directory that is gone falls back to
 *     FOG_BASE_DIR/pki/client;
 *   - a row naming a directory that exists but holds no key (the old
 *     directory with an admin's file left in it) falls back the same way;
 *   - a row whose key is readable wins over the client zone;
 *   - with no readable key anywhere, the error is 'Private key path not
 *     found'.
 *
 * Usage: php tests/certdecrypt-ssl-candidates.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$base = sys_get_temp_dir() . '/fog-certdecrypt-' . getmypid();
define('FOG_BASE_DIR', $base);

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('certdecrypt-ssl-candidates');
FogTestHarness::fakeDb();

$t = new FogChecks();

register_shutdown_function(function () use ($base) {
    if (is_dir($base)) {
        exec('rm -rf ' . escapeshellarg($base));
    }
});

/**
 * A new RSA key, written to $dir/.srvprivate.key. Returns the public key.
 *
 * @param string $dir the directory to write the key into
 *
 * @return string
 */
function writeKey($dir)
{
    @mkdir($dir, 0700, true);
    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($key, $pem);
    file_put_contents($dir . '/.srvprivate.key', $pem);
    return openssl_pkey_get_details($key)['key'];
}

/**
 * $plain encrypted to $pub, hex encoded the way a fog-client sends it.
 *
 * @param string $plain the message
 * @param string $pub   the public key
 *
 * @return string
 */
function encryptTo($plain, $pub)
{
    openssl_public_encrypt($plain, $out, $pub);
    return bin2hex($out);
}

/**
 * certDecrypt() with the storage-node rows set to $rows.
 *
 * @param array  $rows the ngmSSLPath values getIds() answers with
 * @param string $hex  the ciphertext
 *
 * @return string the plaintext, or 'EXCEPTION: <message>'
 */
function decryptWith(array $rows, $hex)
{
    $DB = FogTestHarness::getStatic('FOGBase', 'DB');
    $DB->responder = function ($sql, $params) use ($rows) {
        if (false === strpos($sql, 'nfsGroupMembers')) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = ['ngmSSLPath' => $row];
        }
        return $out;
    };
    try {
        $plain = FogTestHarness::callStatic('FOGBase', 'certDecrypt', [[$hex]]);
        return (string)($plain[0] ?? '');
    } catch (\Exception $e) {
        return 'EXCEPTION: ' . $e->getMessage();
    }
}

$zone = $base . '/pki/client';
$zonePub = writeKey($zone);
$legacy = $base . '/snapins/ssl';

// 1. The row names a directory that no longer exists.
$got = decryptWith([$legacy], encryptTo('zone-secret', $zonePub));
$t->check(
    'a row naming a removed directory falls back to FOG_BASE_DIR/pki/client'
    . " (got: $got)",
    'zone-secret' === $got
);

// 2. The row names a directory that exists, with no key in it.
@mkdir($legacy, 0755, true);
file_put_contents($legacy . '/snapin-upload.crt', 'an admin file');
$got = decryptWith([$legacy . '/'], encryptTo('zone-secret-2', $zonePub));
$t->check(
    'a row whose directory holds no key falls back to the client zone'
    . " (got: $got)",
    'zone-secret-2' === $got
);

// 3. A row with its own readable key comes first.
$custom = $base . '/custom-ssl';
$customPub = writeKey($custom);
$got = decryptWith([$legacy, $custom], encryptTo('custom-secret', $customPub));
$t->check(
    'a row with a readable key wins over the client zone'
    . " (got: $got)",
    'custom-secret' === $got
);

// 4. No readable key anywhere.
unlink($zone . '/.srvprivate.key');
$got = decryptWith([$legacy], encryptTo('nothing', $zonePub));
$t->check(
    "no readable key anywhere is 'Private key path not found'"
    . " (got: $got)",
    'EXCEPTION: Private key path not found' === $got
);

$t->finish();
