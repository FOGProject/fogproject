<?php
/**
 * A host import stores the plain product key (#2831).
 *
 * THE BUG THIS GUARDS. importText() ran aesdecrypt() on the productkey cell
 * and then base64-decoded the RAW cell, not the decrypted value. A sealed key
 * ("iv|cipher|key") was stored as ciphertext, or as the decoded bytes of it.
 * HostnameChanger::json() reads the stored key the other way round, so the
 * import now decodes the decrypted value the same way.
 *
 * This drives the real FOGPage::importText() on the real host import page,
 * with a fake database, and reads the value the host INSERT binds.
 *
 * Gates, each broken once to see it fail:
 *   - a sealed key is stored as the plain key;
 *   - a plain key is stored unchanged;
 *   - a base64 key is stored as the plain key;
 *   - a sealed base64 key is stored as the plain key.
 *
 * Usage: php tests/host-import-product-key.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\Route;

FogTestHarness::boot('host-import-product-key');
$db = FogTestHarness::fakeDb();

// Saving a host builds a MACAddress, which logs through FOGCore.
FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());

$t = new FogChecks();

$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

$GLOBALS['hostInserts'] = [];
$db->responder = function ($sql, $params) {
    if (preg_match('/^\s*INSERT\s+INTO\s+`hosts`/i', $sql)) {
        $GLOBALS['hostInserts'][] = $params;
    }
    return null;
};

/**
 * Seals a plain key the way FOG stores one: "iv|cipher|key", which is the
 * shape aesdecrypt() reads (its third part is the key, in hex).
 *
 * @param string $plain the text to seal
 *
 * @return string
 */
function sealKey($plain)
{
    // aesdecrypt() decrypts with aes-128-cbc and a 16-byte key.
    $keyHex = bin2hex(random_bytes(16));
    $iv = random_bytes(16);
    $padded = str_pad($plain, (int)(ceil(strlen($plain) / 16) * 16), "\0");
    $cipher = openssl_encrypt(
        $padded,
        'aes-128-cbc',
        hex2bin($keyHex),
        OPENSSL_RAW_DATA | OPENSSL_NO_PADDING,
        $iv
    );
    return bin2hex($iv) . '|' . bin2hex($cipher) . '|' . $keyHex;
}

/**
 * Imports one host row and answers the product key the INSERT bound.
 *
 * @param string $cell the productkey cell
 * @param string $mac  a MAC no other row uses
 *
 * @return string|null null when no INSERT carried a key
 */
function importedKey($cell, $mac)
{
    $GLOBALS['hostInserts'] = [];
    $page = Route::importExportPage('host', 'import');
    $csv = "primac,name,productkey\n$mac,pk" . substr($mac, -2) . ",$cell\n";
    $page->importText($csv, false);
    foreach ((array)$GLOBALS['hostInserts'] as $params) {
        foreach ($params as $name => $value) {
            if (false !== stripos((string)$name, 'productkey')) {
                return (string)$value;
            }
        }
    }
    return null;
}

$plain = 'BCDFG-HJKMN-PQRTV-WXY23-46789';

$t->check(
    'a sealed key imports as the plain key',
    $plain === importedKey(sealKey($plain), '02:00:00:00:00:01')
);
$t->check(
    'a plain key imports unchanged',
    $plain === importedKey($plain, '02:00:00:00:00:02')
);
$t->check(
    'a base64 key imports as the plain key',
    $plain === importedKey(base64_encode($plain), '02:00:00:00:00:03')
);
$t->check(
    'a sealed base64 key imports as the plain key',
    $plain === importedKey(sealKey(base64_encode($plain)), '02:00:00:00:00:04')
);

$t->finish();
