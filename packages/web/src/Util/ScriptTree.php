<?php
/**
 * The listing rules of a FOS script tree.
 *
 * PHP version 7.4+
 *
 * @category ScriptTree
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Util;

/**
 * The one source of the listing rules and the caps of a script tree.
 *
 * FOS stages a tree in RAM and checks every file against its listing, so the
 * FOG server lists a tree with these rules and nothing else does. The
 * script store (FosScriptStore), the import (FosScriptImport) and the
 * endpoint (FosScriptsEndpoint) call this class. No method follows a
 * symlink: each path component is checked with lstat().
 *
 * @category ScriptTree
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ScriptTree
{
    /**
     * The most files a script tree may list. FOS stages the tree in RAM.
     *
     * @var int
     */
    public const MAX_FILES = 1000;
    /**
     * The most bytes of one script file: 16 MiB.
     *
     * @var int
     */
    public const MAX_SIZE = 16777216;
    /**
     * The most bytes of one script tree: 64 MiB.
     *
     * @var int
     */
    public const MAX_TOTAL = 67108864;
    /**
     * The file type bits of an lstat() mode, and the two types a script
     * tree serves: a folder and a regular file.
     *
     * @var int
     */
    public const S_FMT = 0170000;
    public const S_DIR = 0040000;
    public const S_REG = 0100000;
    /**
     * List the regular files under one folder, recursively, with lstat().
     *
     * A symlink, a device, a FIFO, a socket, an unreadable entry, or a name
     * that fails the path grammar is skipped and counted. A skipped folder
     * is not entered. Each cap is checked before the file is hashed.
     *
     * @param string $abs     the folder
     * @param string $rel     its path under the tree, '' at the top
     * @param array  $files   the listing so far: path, size, sha256
     * @param int    $skipped the count of entries not served
     * @param int    $total   the bytes listed so far
     *
     * @return bool false when the tree is over a cap
     */
    public static function walk(
        string $abs,
        string $rel,
        array &$files,
        int &$skipped,
        int &$total
    ): bool {
        $names = @scandir($abs);
        if (false === $names) {
            $skipped++;
            return true;
        }
        foreach ($names as $name) {
            if ('.' === $name || '..' === $name) {
                continue;
            }
            $child = $abs . '/' . $name;
            $relChild = '' === $rel ? $name : $rel . '/' . $name;
            $st = @lstat($child);
            $type = false === $st ? 0 : ($st['mode'] & self::S_FMT);
            if (!self::okName($name)
                || (self::S_DIR !== $type && self::S_REG !== $type)
            ) {
                $skipped++;
                continue;
            }
            if (self::S_DIR === $type) {
                if (!self::walk($child, $relChild, $files, $skipped, $total)) {
                    return false;
                }
                continue;
            }
            $size = (int)$st['size'];
            if (count($files) >= self::MAX_FILES
                || $size > self::MAX_SIZE
                || $total + $size > self::MAX_TOTAL
            ) {
                return false;
            }
            $sha = @hash_file('sha256', $child);
            if (false === $sha) {
                $skipped++;
                continue;
            }
            $total += $size;
            $files[] = ['path' => $relChild, 'size' => $size, 'sha256' => $sha];
        }
        return true;
    }
    /**
     * The lstat() of the last of $segs under $base, or null.
     *
     * Null when any of them is missing, or when one before the last is not
     * a plain folder (a symlink included). lstat() does not follow the last
     * component, and each one before it is checked first, so no symlink is
     * followed.
     *
     * @param string $base the folder the segments start from
     * @param array  $segs the path segments
     *
     * @return array|null
     */
    public static function lstatChain(string $base, array $segs): ?array
    {
        $at = $base;
        $st = null;
        foreach ($segs as $seg) {
            if (null !== $st && self::S_DIR !== ($st['mode'] & self::S_FMT)) {
                return null;
            }
            $at .= '/' . $seg;
            $st = @lstat($at);
            if (false === $st) {
                return null;
            }
        }
        return $st;
    }
    /**
     * True for a path FOS accepts in a listing: the okpath grammar of
     * stageContentImage() in FOS. Relative, non-empty segments, no `.` or
     * `..` segment, no control character.
     *
     * @param string $path the path
     *
     * @return bool
     */
    public static function okPath(string $path): bool
    {
        if ('' === $path || '/' === $path[0]) {
            return false;
        }
        foreach (explode('/', $path) as $seg) {
            if ('.' === $seg || '..' === $seg || !self::okName($seg)) {
                return false;
            }
        }
        return true;
    }
    /**
     * True for one non-empty path segment with no control character.
     *
     * Control is Unicode Cc (C0, DEL and C1), as jq's [[:cntrl:]] matches
     * it in FOS. A name that is not valid UTF-8 fails too: the listing is
     * JSON, which cannot carry it.
     *
     * @param string $name the segment
     *
     * @return bool
     */
    public static function okName(string $name): bool
    {
        return 1 === preg_match('/^\P{Cc}+$/u', $name);
    }
}
