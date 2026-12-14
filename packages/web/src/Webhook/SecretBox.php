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

use FOG\Util\PkiSecret;

/**
 * The key and the cipher for webhook endpoint secrets.
 *
 * ADR 0051 section 6. The sender must sign with an endpoint secret, so the
 * secret is stored encrypted as well as hashed. The key is a 64 hex
 * character file the installer makes once under the PKI root
 * (secrets/webhook.key). It is never in the database or in .fogsettings, so
 * a database dump holds no usable secret. The read is PkiSecret::read(), the
 * same one BootPin::revealKey() uses.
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
     * The key file under secrets/, named once for every read.
     *
     * @var string
     */
    const KEY_FILE = 'webhook.key';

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
        $sealed = PkiSecret::seal(self::KEY_FILE, (string)$secret);
        if (null === $sealed) {
            throw new \RuntimeException('webhook key file is missing or bad');
        }
        return $sealed;
    }

    /**
     * Decrypts one stored secret.
     *
     * PkiSecret::open() checks the ciphertext's shape before it decrypts.
     *
     * @param string|null $stored The stored ciphertext.
     *
     * @return string|null The secret, or null when there is no key or the
     *                     text is not a ciphertext.
     */
    public static function decrypt($stored)
    {
        $secret = PkiSecret::open(self::KEY_FILE, $stored);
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
