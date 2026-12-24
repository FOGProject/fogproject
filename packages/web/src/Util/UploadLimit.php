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
     * @return int bytes; 0 for 0 or a value that is not a size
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
     * The largest file one upload can carry: the smaller of post_max_size and
     * upload_max_filesize, as php.ini writes it.
     *
     * @param string|null $post   post_max_size; null reads php.ini
     * @param string|null $upload upload_max_filesize; null reads php.ini
     *
     * @return string
     */
    public static function maxFileSize(
        ?string $post = null,
        ?string $upload = null
    ): string {
        $post = $post ?? (string)ini_get('post_max_size');
        $upload = $upload ?? (string)ini_get('upload_max_filesize');
        $postBytes = self::bytes($post);
        // 0 is no limit, so it is never the smaller one.
        return $postBytes > 0 && $postBytes < self::bytes($upload)
            ? $post
            : $upload;
    }
}
