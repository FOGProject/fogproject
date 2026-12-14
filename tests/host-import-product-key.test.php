<?php
/**
 * A host import stores the plain product key (#2831).
 *
 * THE BUG THIS GUARDS. importText() ran aesdecrypt() on the productkey cell
 * and then base64-decoded the RAW cell, not the decrypted value. A sealed key
 * ("iv|cipher|key") was stored as ciphertext, or as the decoded bytes of it.
 * The import now reads the cell through FOGBase::decodeStoredText(), the one
 * decoder every reader of a stored key uses.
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
require __DIR__ . '/lib/seal-text.php';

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

/**
 * Imports one host row and answers the product key the INSERT bound.
 *
 * @param FogFakeDb $db   the fake database
 * @param string    $cell the productkey cell
 * @param string    $mac  a MAC no other row uses
 *
 * @return string|null null when no INSERT carried a key
 */
function importedKey($db, $cell, $mac)
{
    $inserts = [];
    $db->responder = function ($sql, $params) use (&$inserts) {
        if (preg_match('/^\s*INSERT\s+INTO\s+`hosts`/i', $sql)) {
            $inserts[] = $params;
        }
        return null;
    };
    $page = Route::importExportPage('host', 'import');
    $csv = "primac,name,productkey\n$mac,pk" . substr($mac, -2) . ",$cell\n";
    $page->importText($csv, false);
    foreach ($inserts as $params) {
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
    $plain === importedKey($db, sealText($plain), '02:00:00:00:00:01')
);
$t->check(
    'a plain key imports unchanged',
    $plain === importedKey($db, $plain, '02:00:00:00:00:02')
);
$t->check(
    'a base64 key imports as the plain key',
    $plain === importedKey($db, base64_encode($plain), '02:00:00:00:00:03')
);
$t->check(
    'a sealed base64 key imports as the plain key',
    $plain === importedKey(
        $db,
        sealText(base64_encode($plain)),
        '02:00:00:00:00:04'
    )
);

$t->finish();
