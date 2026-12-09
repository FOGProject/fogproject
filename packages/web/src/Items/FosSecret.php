<?php
/**
 * One named secret that FOS gets for a post-init or post-download script.
 *
 * PHP version 7.4+
 *
 * @category FosSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One named secret of the FOS secret store (#2607).
 *
 * A script names a secret by variable, for example $FOGSECRET_SMB_PASS, and
 * never holds the value. service/fossecrets.php sends the values to a boot
 * that holds its task's token (FOG\Net\FosSecretsEndpoint).
 *
 * The value is write-only. The edit page, the list, the export and the API
 * never return it. The class is NOT a REST class: it is not in
 * Route::$validClasses, so no generic CRUD route reads or writes a row, and
 * the OpenAPI document does not describe it. The only reader of a value is
 * the endpoint, through open().
 *
 * AT REST. The value is stored as aes-256-cbc ciphertext under the
 * installer's key file (BootPin::revealKey(), pki/secrets/bootpin.key), the
 * way the Reveal PIN copy is. hostADPass has no key of its own: it is stored
 * as typed or as base64, and read back by DirectoryPlacement::decodeStored(),
 * so it gives no model for encryption. With no readable key seal() answers
 * null and nothing is stored: a secret is never written in the clear.
 *
 * @category FosSecret
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FosSecret extends FOGController
{
    /**
     * The shape of a secret name. The name is the shell variable
     * FOGSECRET_<NAME> in FOS, so it is a plain upper case identifier.
     *
     * @var string
     */
    const NAME_PATTERN = '/\A[A-Z][A-Z0-9_]{0,63}\z/';
    /**
     * The longest value, in bytes.
     *
     * @var int
     */
    const MAX_BYTES = 4096;
    /**
     * The cipher of the stored value.
     *
     * @var string
     */
    const CIPHER = 'aes-256-cbc';
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'fosSecrets';
    /**
     * Friendly names to column names.
     *
     * secretValue matches Redaction::CREDENTIAL_PATTERN, so it is listed in
     * Route::$sensitiveAlwaysFields. That keeps it out of every API payload
     * and out of the audit trail, whichever way the class is reached later.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'fsID',
        'name' => 'fsName',
        'secretValue' => 'fsValue',
        'user' => 'fsUser',
        'date' => 'fsDate'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'secretValue'
    ];
    /**
     * Whether a name is a valid secret name.
     *
     * @param mixed $name the name
     *
     * @return bool
     */
    public static function validName($name): bool
    {
        return is_string($name) && 1 === preg_match(self::NAME_PATTERN, $name);
    }
    /**
     * Seals a value for the column.
     *
     * The value is base64 first, so the NUL padding of aesencrypt() and the
     * trim() of aesdecrypt() cannot change a value that ends in white space
     * or in a NUL byte.
     *
     * @param string $value the plain value, 1 to MAX_BYTES bytes
     *
     * @return string|null the ciphertext, or null for an empty value, an
     *                     over long value, or no readable key
     */
    public static function seal(string $value): ?string
    {
        $key = BootPin::revealKey();
        if (null === $key || '' === $value || strlen($value) > self::MAX_BYTES) {
            return null;
        }
        return self::aesencrypt(base64_encode($value), $key, self::CIPHER);
    }
    /**
     * Opens a stored value.
     *
     * The shape is checked first, because aesdecrypt() answers a malformed
     * ciphertext with exit(). CBC with no padding returns garbage under a
     * wrong key, so the result must also be strict base64.
     *
     * @param mixed $stored the fsValue column
     *
     * @return string|null the plain value, or null when it is unreadable
     */
    public static function open($stored): ?string
    {
        $key = BootPin::revealKey();
        if (null === $key
            || 1 !== preg_match(
                '/^[0-9a-f]{32}\|(?:[0-9a-f]{32})+$/',
                (string)$stored
            )
        ) {
            return null;
        }
        $b64 = (string)self::aesdecrypt(
            (string)$stored,
            self::hex2bin($key),
            self::CIPHER
        );
        $value = base64_decode($b64, true);
        if (false === $value || '' === $value || base64_encode($value) !== $b64) {
            return null;
        }
        return $value;
    }
    /**
     * One reply line: NAME=<base64 of the value>, with no line break inside.
     *
     * @param string $name  a valid secret name
     * @param string $value the plain value
     *
     * @return string
     */
    public static function wireLine(string $name, string $value): string
    {
        return $name . '=' . base64_encode($value) . "\n";
    }
}
