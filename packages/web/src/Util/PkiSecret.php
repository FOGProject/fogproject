<?php
/**
 * Reads a secret key file the installer keeps under the PKI root.
 *
 * PHP version 7.4+
 *
 * @category PkiSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * Reads a secret key file the installer keeps under the PKI root.
 *
 * The installer's _ensureSecretKey() makes each file once: 64 hex characters
 * in secrets/ under FOG_PKI_DIR, and never overwrites it. The text is checked
 * here because aesencrypt() throws on a bad key (#2830, it used to exit()),
 * and a request or a daemon must not hit that.
 *
 * @category PkiSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class PkiSecret
{
    /**
     * The cipher of every sealed value, named at every call. aesdecrypt()
     * defaults to a 128-bit cipher, which would turn a 256-bit ciphertext
     * into garbage.
     *
     * @var string
     */
    const CIPHER = 'aes-256-cbc';

    /**
     * The shape aesencrypt() writes: "<iv hex>|<data hex>", whole blocks.
     *
     * @var string
     */
    const SEALED_PATTERN = '/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/';

    /**
     * Encrypts one value under the key in one file of secrets/.
     *
     * aesencrypt() pads with NUL bytes and aesdecrypt() trims, so a value
     * that ends in white space or NUL does not come back whole. A caller
     * that stores such values encodes them first.
     *
     * @param string $file  The key file name, for example "remote.key".
     * @param string $plain The value.
     *
     * @return string|null The ciphertext, or null when there is no key or
     *                     the encrypt failed.
     */
    public static function seal($file, $plain)
    {
        $key = self::read($file);
        if (null === $key) {
            return null;
        }
        // aesencrypt() throws when openssl fails (#2830); null is this
        // method's "nothing sealed" answer, so a caller needs no catch.
        try {
            return FOGBase::aesencrypt((string)$plain, $key, self::CIPHER);
        } catch (\RuntimeException $e) {
            return null;
        }
    }

    /**
     * Decrypts one value sealed under the key in one file of secrets/.
     *
     * The shape is checked first, so a malformed value answers null, not
     * the '' that aesdecrypt() gives for any value it cannot decrypt. CBC
     * with no padding returns garbage under a wrong key rather than failing, so the caller still proves the result
     * (a hash, a strict decode) before it trusts it.
     *
     * @param string $file   The key file name.
     * @param mixed  $stored The stored ciphertext.
     *
     * @return string|null The value, possibly '', or null when there is no
     *                     key or the text is not a ciphertext.
     */
    public static function open($file, $stored)
    {
        $key = self::read($file);
        if (null === $key
            || 1 !== preg_match(self::SEALED_PATTERN, (string)$stored)
        ) {
            return null;
        }
        return (string)FOGBase::aesdecrypt(
            (string)$stored,
            hex2bin($key),
            self::CIPHER
        );
    }

    /**
     * The key in one file of secrets/.
     *
     * @param string $file The file name, for example "bootpin.key".
     *
     * @return string|null The key, or null when the file is missing,
     *                     unreadable or not 64 hex characters.
     */
    public static function read($file)
    {
        $path = FOG_PKI_DIR . DS . 'secrets' . DS . $file;
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $key = trim((string)@file_get_contents($path));
        return 1 === preg_match('/^[0-9a-fA-F]{64}$/', $key) ? $key : null;
    }
}
