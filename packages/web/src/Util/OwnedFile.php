<?php
/**
 * Reads a file only when the expected user owns it.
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
 * Reads a file only when the expected user owns it: this process's own user,
 * unless the caller names another uid.
 *
 * FOG_CACHE_DIR is world-writable and sticky, so another local user can plant
 * a file there, or a symlink to one. A caller that trusts the content of such
 * a file reads it through here. The owner is checked on the OPEN handle, so
 * the file that is checked is the file that is read: a separate is_file(),
 * fileowner() and file_get_contents() are three lookups, and a path can change
 * between them. write() is the other half: it makes a file that read() trusts.
 * A caller that reads what another account writes, such as root's update
 * status, names that owner.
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
     * The content of a regular file owned by the expected user.
     *
     * @param string   $file  the file
     * @param int|null $owner the uid that must own it, null for the effective user
     * @param int|null $limit the largest size in bytes, null for no limit
     *
     * @return string|null null for a symlink, a missing file, a file of
     *                     another user, a larger file, or where POSIX is
     *                     absent (no file is trusted then)
     */
    public static function read(string $file, ?int $owner = null, ?int $limit = null): ?string
    {
        clearstatcache(true, $file);
        // is_file() before the open: to open a planted FIFO waits for a
        // writer, with no limit.
        if (!function_exists('posix_geteuid') || is_link($file) || !is_file($file)) {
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
            && $stat['uid'] === ($owner ?? posix_geteuid())
            && (null === $limit || $stat['size'] <= $limit)
        ) {
            $raw = stream_get_contents($handle);
        }
        fclose($handle);
        return false === $raw ? null : $raw;
    }
    /**
     * Writes a file that only the effective user can read.
     *
     * It writes a new file under a random name, then renames it. The rename
     * replaces a planted symlink and does not follow it, and a reader sees the
     * old content or the new one, never half of it.
     *
     * @param string $file    the file
     * @param string $content the content
     *
     * @return bool false when it was not written, for example because the
     *              file is of another user in a sticky directory
     */
    public static function write(string $file, string $content): bool
    {
        $temporary = $file . '.' . bin2hex(random_bytes(8));
        // 'x' never opens a file that exists.
        $handle = @fopen($temporary, 'xb');
        if (false === $handle) {
            return false;
        }
        $written = @chmod($temporary, 0600) && strlen($content) === @fwrite($handle, $content);
        fclose($handle);
        if (!$written || !@rename($temporary, $file)) {
            @unlink($temporary);
            return false;
        }
        return true;
    }
}
