<?php
/**
 * The key and the cipher for a remote server's API token.
 *
 * PHP version 7.4+
 *
 * @category RemoteSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;

/**
 * The key and the cipher for a remote server's API token.
 *
 * ADR 0055, slice 3b. The puller must send the token to the source server, so
 * it is stored encrypted (remoteServers.rsTokenCipher). The key is a 64 hex
 * character file the installer makes once under the PKI root
 * (secrets/remote.key). It is never in the database or in .fogsettings, so a
 * database dump holds no usable token. The read is PkiSecret::read(), the same
 * one BootPin::revealKey() and the webhook SecretBox use.
 *
 * @category RemoteSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemoteSecret
{
    /**
     * The cipher, named at every call. aesdecrypt() defaults to a 128-bit
     * cipher, which would turn a 256-bit ciphertext into garbage.
     *
     * @var string
     */
    const CIPHER = 'aes-256-cbc';

    /**
     * The key: 64 hex characters from the installer's key file.
     *
     * The text is checked here because aesencrypt() answers a bad key with
     * exit(), which a request or a daemon must never reach.
     *
     * @return string|null The key, or null when the file is missing,
     *                     unreadable or not 64 hex characters.
     */
    public static function key()
    {
        return PkiSecret::read('remote.key');
    }

    /**
     * Encrypts one token for storage.
     *
     * @param string $token The token, as the admin entered it.
     *
     * @throws \RuntimeException When there is no usable key. Saving a server
     *                           fails closed on it.
     *
     * @return string The ciphertext, "<iv hex>|<data hex>".
     */
    public static function encrypt($token)
    {
        $key = self::key();
        if (null === $key) {
            throw new \RuntimeException('remote key file is missing or bad');
        }
        return FOGBase::aesencrypt((string)$token, $key, self::CIPHER);
    }

    /**
     * Decrypts one stored token.
     *
     * The ciphertext is checked for shape first, because aesdecrypt()
     * answers a malformed one with exit().
     *
     * @param string|null $stored The stored ciphertext.
     *
     * @return string|null The token, or null when there is no key or the
     *                     text is not a ciphertext.
     */
    public static function decrypt($stored)
    {
        $key = self::key();
        if (null === $key
            || 1 !== preg_match(
                '/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/',
                (string)$stored
            )
        ) {
            return null;
        }
        $token = FOGBase::aesdecrypt(
            (string)$stored,
            hex2bin($key),
            self::CIPHER
        );
        return '' === $token ? null : $token;
    }
}
