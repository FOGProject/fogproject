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

/**
 * Reads a secret key file the installer keeps under the PKI root.
 *
 * The installer's _ensureSecretKey() makes each file once: 64 hex characters
 * in secrets/ under FOG_PKI_DIR, and never overwrites it. The text is checked
 * here because aesencrypt() answers a bad key with exit(), which a request or
 * a daemon must never reach.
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
