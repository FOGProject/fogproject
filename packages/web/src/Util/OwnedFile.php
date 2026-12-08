<?php
/**
 * Reads a file only when this process's own user owns it.
 *
 * PHP version 7.4+
 *
 * @category OwnedFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

/**
 * Reads a file only when this process's own user owns it.
 *
 * FOG_CACHE_DIR is world-writable and sticky, so another local user can plant
 * a file there, or a symlink to one. A caller that trusts the content of such
 * a file reads it through here. The owner is checked on the OPEN handle, so
 * the file that is checked is the file that is read: a separate is_file(),
 * fileowner() and file_get_contents() are three lookups, and a path can change
 * between them.
 *
 * @category OwnedFile
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class OwnedFile
{
    /**
     * The content of a regular file owned by the effective user.
     *
     * @param string $file the file
     *
     * @return string|null null for a symlink, a missing file, a file of
     *                     another user, or where POSIX is absent (no file is
     *                     trusted then)
     */
    public static function read(string $file): ?string
    {
        if (!function_exists('posix_geteuid') || is_link($file)) {
            return null;
        }
        $handle = @fopen($file, 'rb');
        if (false === $handle) {
            return null;
        }
        $stat = fstat($handle);
        // The path, not followed, must still name the file that was opened.
        // is_link() and fopen() are two lookups, so a symlink swapped in
        // between them would be followed. lstat() after the open catches it:
        // a symlink has its own inode.
        clearstatcache(true, $file);
        $path = @lstat($file);
        $raw = false;
        if (false !== $stat
            && false !== $path
            && $path['ino'] === $stat['ino']
            && $path['dev'] === $stat['dev']
            && 0100000 === ($stat['mode'] & 0170000)
            && $stat['uid'] === posix_geteuid()
        ) {
            $raw = stream_get_contents($handle);
        }
        fclose($handle);
        return false === $raw ? null : $raw;
    }
}
