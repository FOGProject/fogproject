<?php
/**
 * The PHP upload limits, and a request PHP dropped for being over them.
 *
 * PHP version 7.4+
 *
 * @category UploadLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Exception\UploadException;

/**
 * The PHP upload limits, and a request PHP dropped for being over them.
 *
 * @category UploadLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UploadLimit
{
    /**
     * A php.ini size in bytes: plain bytes, or a number with K, M or G.
     *
     * @param string $size the ini value
     *
     * @return int bytes; 0 for no limit (0 or a negative value) or a value
     *             that is not a size
     */
    public static function bytes(string $size): int
    {
        if (!preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $size, $m)) {
            return 0;
        }
        $shift = ['' => 0, 'K' => 10, 'M' => 20, 'G' => 30];
        return (int)$m[1] << $shift[strtoupper($m[2])];
    }
    /**
     * Did PHP drop this request because it is larger than post_max_size?
     *
     * PHP then leaves $_POST and $_FILES empty and runs the script anyway, so
     * a handler sees a form with nothing in it (#3662).
     *
     * @param array  $server the $_SERVER array
     * @param array  $post   the $_POST array
     * @param array  $files  the $_FILES array
     * @param string $limit  post_max_size
     *
     * @return bool
     */
    public static function postDropped(
        array $server,
        array $post,
        array $files,
        string $limit
    ): bool {
        $max = self::bytes($limit);
        return $max > 0
            && 'POST' === strtoupper((string)($server['REQUEST_METHOD'] ?? ''))
            && !$post
            && !$files
            && 0 === stripos(
                (string)($server['CONTENT_TYPE'] ?? ''),
                'multipart/form-data'
            )
            && (int)($server['CONTENT_LENGTH'] ?? 0) > $max;
    }
    /**
     * Did PHP drop files of this request, because it has more than
     * max_file_uploads?
     *
     * PHP keeps the first ones and runs the script. Only a warning from before
     * the script tells, so api/index.php keeps it in FOG_STARTUP_ERROR. PHP
     * keeps the last warning only: with far more files it is the second one.
     *
     * @param string|null $startup the warning; null reads the constant
     *
     * @return bool
     */
    public static function filesDropped(?string $startup = null): bool
    {
        $startup = $startup ?? (defined('FOG_STARTUP_ERROR') ? (string)constant('FOG_STARTUP_ERROR') : '');
        return false !== strpos($startup, 'allowable file uploads has been exceeded')
            || false !== strpos($startup, 'Multipart body parts limit exceeded');
    }
    /**
     * The refusal for too many files.
     *
     * @return string
     */
    public static function tooManyMessage(): string
    {
        return sprintf(
            _('Send at most %d files in one request. No file was stored.'),
            (int)ini_get('max_file_uploads')
        );
    }
    /**
     * The refusal for a dropped request.
     *
     * @param string $limit post_max_size
     *
     * @return string
     */
    public static function tooLargeMessage(string $limit): string
    {
        return sprintf(
            _('The upload is larger than this server accepts (%1$s). Raise post_max_size and upload_max_filesize in php.ini.'),
            $limit
        );
    }
    /**
     * The refusal for one file over upload_max_filesize.
     *
     * @param string $label the field the file came from, translated
     *
     * @return string
     */
    public static function fileTooLargeMessage(string $label): string
    {
        return sprintf(
            _('The file for %1$s is too large for this server (%2$s). Raise upload_max_filesize in php.ini.'),
            $label,
            ini_get('upload_max_filesize')
        );
    }
    /**
     * The refusal for an upload error code other than UPLOAD_ERR_OK.
     *
     * @param int    $error the $_FILES error code
     * @param string $label the field the file came from, translated
     *
     * @return string
     */
    public static function errorMessage(int $error, string $label): string
    {
        return UPLOAD_ERR_INI_SIZE === $error
            ? self::fileTooLargeMessage($label)
            : (new UploadException($error))->getMessage();
    }
    /**
     * Is the server at fault for this upload error?
     *
     * The sender can fix a file that is too large, cut off or missing (400).
     * For any other code the server could not store the file (500).
     *
     * @param int $error the $_FILES error code, not UPLOAD_ERR_OK
     *
     * @return bool
     */
    public static function isServerFault(int $error): bool
    {
        return !in_array(
            $error,
            [
                UPLOAD_ERR_INI_SIZE,
                UPLOAD_ERR_FORM_SIZE,
                UPLOAD_ERR_PARTIAL,
                UPLOAD_ERR_NO_FILE,
            ],
            true
        );
    }
    /**
     * The "Max Size" line under a file field, or nothing when there is no
     * limit.
     *
     * @param string|null $size the limit; null reads php.ini
     *
     * @return string
     */
    public static function maxSizeNote(?string $size = null): string
    {
        $size = $size ?? self::maxFileSize();
        return '' === $size
            ? ''
            : '<br/>(' . _('Max Size') . ': ' . $size . ')';
    }
    /**
     * The largest file a field with its own cap takes: the smaller of the cap
     * and the PHP limits.
     *
     * @param string      $cap    the cap, as an ini size
     * @param string|null $post   post_max_size; null reads php.ini
     * @param string|null $upload upload_max_filesize; null reads php.ini
     *
     * @return string
     */
    public static function cappedFileSize(
        string $cap,
        ?string $post = null,
        ?string $upload = null
    ): string {
        $php = self::maxFileSize($post, $upload);
        return '' !== $php && self::bytes($php) < self::bytes($cap) ? $php : $cap;
    }
    /**
     * The largest file one upload can carry: the smaller of post_max_size and
     * upload_max_filesize, as php.ini writes it. 0 is no limit for either.
     *
     * @param string|null $post   post_max_size; null reads php.ini
     * @param string|null $upload upload_max_filesize; null reads php.ini
     *
     * @return string '' when neither sets a limit
     */
    public static function maxFileSize(
        ?string $post = null,
        ?string $upload = null
    ): string {
        $post = $post ?? (string)ini_get('post_max_size');
        $upload = $upload ?? (string)ini_get('upload_max_filesize');
        $postBytes = self::bytes($post);
        $uploadBytes = self::bytes($upload);
        // 0 is no limit, so it is never the smaller one.
        if ($postBytes > 0 && ($postBytes < $uploadBytes || 0 === $uploadBytes)) {
            return $post;
        }
        return $uploadBytes > 0 ? $upload : '';
    }
}
