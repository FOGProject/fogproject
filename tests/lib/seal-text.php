<?php
/**
 * Seals text as "iv|cipher|key", the shape aesdecrypt() reads (#2831).
 *
 * Shared by the tests that feed a sealed AD password or product key to the
 * stored-text decoder.
 */

/**
 * @param string $plain the text to seal
 *
 * @return string
 */
function sealText($plain)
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
