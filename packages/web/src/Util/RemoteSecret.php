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
     * The key file under secrets/, named once for every read.
     *
     * @var string
     */
    const KEY_FILE = 'remote.key';

    /**
     * The key: 64 hex characters from the installer's key file.
     *
     * The text is checked here because aesencrypt() throws on a bad key
     * (#2830, it used to exit()), which a request or a daemon must not hit.
     *
     * @return string|null The key, or null when the file is missing,
     *                     unreadable or not 64 hex characters.
     */
    public static function key()
    {
        return PkiSecret::read(self::KEY_FILE);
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
        $sealed = PkiSecret::seal(self::KEY_FILE, (string)$token);
        if (null === $sealed) {
            throw new \RuntimeException('remote key file is missing or bad');
        }
        return $sealed;
    }

    /**
     * Decrypts one stored token.
     *
     * PkiSecret::open() checks the ciphertext's shape before it decrypts.
     *
     * @param string|null $stored The stored ciphertext.
     *
     * @return string|null The token, or null when there is no key or the
     *                     text is not a ciphertext.
     */
    public static function decrypt($stored)
    {
        $token = PkiSecret::open(self::KEY_FILE, $stored);
        return '' === $token ? null : $token;
    }
}
