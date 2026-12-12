<?php
/**
 * The key and the cipher for webhook endpoint secrets.
 *
 * PHP version 7.4+
 *
 * @category SecretBox
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Base\FOGBase;

/**
 * The key and the cipher for webhook endpoint secrets.
 *
 * ADR 0051 section 6. The sender must sign with an endpoint secret, so the
 * secret is stored encrypted as well as hashed. The key is a 64 hex
 * character file the installer makes once under the PKI root
 * (secrets/webhook.key). It is never in the database or in .fogsettings, so
 * a database dump holds no usable secret. The read follows
 * BootPin::revealKey().
 *
 * @category SecretBox
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SecretBox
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
        $path = FOG_PKI_DIR . DS . 'secrets' . DS . 'webhook.key';
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $key = trim((string)@file_get_contents($path));
        return 1 === preg_match('/^[0-9a-fA-F]{64}$/', $key) ? $key : null;
    }

    /**
     * Encrypts one secret for storage.
     *
     * @param string $secret The secret, as it was drawn.
     *
     * @throws \RuntimeException When there is no usable key. Create and
     *                           rotate fail closed on it.
     *
     * @return string The ciphertext, "<iv hex>|<data hex>".
     */
    public static function encrypt($secret)
    {
        $key = self::key();
        if (null === $key) {
            throw new \RuntimeException('webhook key file is missing or bad');
        }
        return FOGBase::aesencrypt((string)$secret, $key, self::CIPHER);
    }

    /**
     * Decrypts one stored secret.
     *
     * The ciphertext is checked for shape first, because aesdecrypt()
     * answers a malformed one with exit().
     *
     * @param string|null $stored The stored ciphertext.
     *
     * @return string|null The secret, or null when there is no key or the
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
        $secret = FOGBase::aesdecrypt(
            (string)$stored,
            hex2bin($key),
            self::CIPHER
        );
        return '' === $secret ? null : $secret;
    }

    /**
     * The hash that answers the shown-once check.
     *
     * @param string $secret The secret.
     *
     * @return string 64 hex characters.
     */
    public static function hash($secret)
    {
        return hash('sha256', (string)$secret);
    }
}
