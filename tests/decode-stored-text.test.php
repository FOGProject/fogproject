<?php
/**
 * FOGBase::decodeStoredText() reads every stored shape of an AD password or
 * product key (#2831).
 *
 * THE BUG THIS GUARDS. Five copies of one idiom decoded a stored value. For a
 * sealed plain key ("iv|cipher|key" over text with no base64 layer) the base64
 * decode of the decrypted text is non-empty bytes that are not UTF-8, so the
 * idiom kept the raw sealed value and sent ciphertext as the key.
 *
 * Gates, each broken once to see it fail:
 *   - plain, base64, sealed and sealed base64 all give the plain text;
 *   - a malformed "a|b|c" gives '' (aesdecrypt() answers '' and the decoder
 *     passes it on) and never exits;
 *   - no caller keeps its own copy of the idiom.
 *
 * Usage: php tests/decode-stored-text.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('decode-stored-text');

$t = new FogChecks();

/**
 * Seals text as "iv|cipher|key", the shape aesdecrypt() reads.
 *
 * @param string $plain the text to seal
 *
 * @return string
 */
function sealText($plain)
{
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

$decode = ['FOG\\Base\\FOGBase', 'decodeStoredText'];
$plain = 'BCDFG-HJKMN-PQRTV-WXY23-46789';
$pass = 'P@ssw0rd!';

foreach ([$plain, $pass] as $text) {
    $t->check("plain: $text", $text === $decode($text));
    $t->check("base64: $text", $text === $decode(base64_encode($text)));
    $t->check("sealed: $text", $text === $decode(sealText($text)));
    $t->check(
        "sealed base64: $text",
        $text === $decode(sealText(base64_encode($text)))
    );
}
$t->check('an empty value stays empty', '' === $decode(''));
$t->check('null gives an empty string', '' === $decode(null));
// aesdecrypt() answers '' for a part it cannot read, so the decoder does too.
$t->check('a malformed a|b|c gives an empty string', '' === $decode('a|b|c'));

// No caller keeps its own copy of the idiom.
$copies = 0;
$files = [
    'packages/web/src/Client/HostnameChanger.php',
    'packages/web/service/hostinfo.php',
    'packages/web/src/Router/Route.php',
    'packages/web/src/Pages/HostManagement.php',
    'packages/web/src/Base/FOGPage.php',
];
foreach ($files as $file) {
    $src = (string)file_get_contents(dirname(__DIR__) . '/' . $file);
    $copies += preg_match_all('/aesdecrypt\(\$(pass|productKey|pk)\b/', $src);
}
$t->check('no caller decodes by hand', 0 === $copies);

$t->finish();
