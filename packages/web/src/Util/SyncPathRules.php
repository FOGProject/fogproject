<?php
/**
 * The path rules of a sync item.
 *
 * PHP version 7.4+
 *
 * @category SyncPathRules
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

/**
 * The path rules of a sync item (#2336).
 *
 * A sync item is a folder relative to each storage node's ftppath. The
 * replicator joins the two as a string, and the storage account can reach the
 * whole file system over FTP (vsftpd has no chroot). So the path is checked
 * here, by FOG, and not left to the FTP server.
 *
 * normalize() is the syntax rule: one canonical relative path, or an
 * InvalidArgumentException with the reason. fullPathRefusal() is the absolute
 * deny list for the full path ftppath/rel. FOGService::replicateItems() runs
 * both on every pass, the built-in items included, because a row can be
 * edited in the database directly. overlapReason() is the overlap rule that
 * SyncPath::save() and Image::save() run: a sync item may not share a folder
 * with another sync item, an image, or a node's snapin or SSL store.
 *
 * Every method is pure: no database, no file, no FTP. The caller passes
 * everything it reads, and checks the real file system itself.
 *
 * @category SyncPathRules
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class SyncPathRules
{
    public const POOL_ALIAS_PREFIX = '.fog-pools-';

    /**
     * Whether a FOG file operation names a reserved NFSv4 pool alias.
     *
     * @param string $path Absolute or relative path.
     * @return bool
     */
    public static function isPoolAliasPath(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if (0 === strpos($part, self::POOL_ALIAS_PREFIX)) {
                return true;
            }
        }
        return false;
    }

    /**
     * One folder name. The first character refuses `.`, `..`, a dot-folder
     * and a leading `-`. The class refuses a space, a quote, a glob
     * character, a backslash and non-ASCII.
     *
     * @var string
     */
    public const SEGMENT = '/^[A-Za-z0-9_][A-Za-z0-9._-]{0,63}$/D';
    /**
     * The most folder names in one path.
     *
     * @var int
     */
    public const MAX_SEGMENTS = 8;
    /**
     * The longest path, the width of syncPaths.spPath.
     *
     * @var int
     */
    public const MAX_LENGTH = 250;
    // What holds a path that overlapReason() compares against. Each kind
    // has its own whole-sentence message in _overlapSentence().
    /**
     * A built-in sync item.
     *
     * @var string
     */
    public const KIND_BUILTIN = 'builtin';
    /**
     * A sync item that an administrator added.
     *
     * @var string
     */
    public const KIND_ITEM = 'item';
    /**
     * An image path.
     *
     * @var string
     */
    public const KIND_IMAGE = 'image';
    /**
     * A storage node's snapin path, inside its ftppath.
     *
     * @var string
     */
    public const KIND_SNAPIN = 'snapin';
    /**
     * A storage node's SSL path, inside its ftppath.
     *
     * @var string
     */
    public const KIND_SSL = 'ssl';
    /**
     * The folders a full path may not equal, lie under, or lie above. The
     * storage account owns some of them, and the rest are the system.
     *
     * @var array
     */
    public const DENIED = [
        '/etc',
        '/root',
        '/boot',
        '/bin',
        '/sbin',
        '/lib',
        '/lib64',
        '/usr',
        '/proc',
        '/sys',
        '/dev',
        '/run',
        '/opt/fog',
        '/var/www',
        '/tftpboot',
        '/var/lib/tftpboot',
        '/var/tftpboot',
        '/srv/tftp',
    ];
    /**
     * The canonical form of a sync item path, or the reason it is refused.
     *
     * The path is trimmed, and one trailing `/` is removed. It may not be
     * empty or start with `/`, and no folder name may be empty. Each folder
     * name matches SEGMENT. A folder name that ends in `.key` or contains
     * `.srvprivate` is refused: the copy never sends those. A first folder
     * named `dev`, in any letter case, is the capture upload area and is
     * refused, except for the exact path of a built-in item
     * (StorageScripts::ROOTS, which holds `dev/postinitscripts`).
     *
     * @param string $raw The path as stored or typed.
     *
     * @throws \InvalidArgumentException The translated reason.
     *
     * @return string
     */
    public static function normalize(string $raw): string
    {
        $path = trim($raw);
        if ('/' === substr($path, -1)) {
            $path = substr($path, 0, -1);
        }
        // Each reason is one whole sentence, with the path as data.
        if ('' === $path) {
            throw new \InvalidArgumentException(_('The path is empty.'));
        }
        if ('/' === $path[0]) {
            throw new \InvalidArgumentException(
                sprintf(_('The path %s starts with /.'), $path)
            );
        }
        if (strlen($path) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The path %1$s is longer than %2$d characters.'),
                    $path,
                    self::MAX_LENGTH
                )
            );
        }
        $segments = explode('/', $path);
        if (count($segments) > self::MAX_SEGMENTS) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The path %1$s has more than %2$d folders.'),
                    $path,
                    self::MAX_SEGMENTS
                )
            );
        }
        foreach ($segments as $segment) {
            if ('' === $segment) {
                throw new \InvalidArgumentException(
                    sprintf(_('The path %s has an empty folder name.'), $path)
                );
            }
            if (1 !== preg_match(self::SEGMENT, $segment)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The path %1$s has a folder named %2$s. Use letters, digits, _, . and -, start with a letter, a digit or _, and use at most 64 characters.'),
                        $path,
                        $segment
                    )
                );
            }
            if ('.key' === substr($segment, -4)
                || false !== strpos($segment, '.srvprivate')
            ) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The path %1$s has a folder named %2$s, which ends in .key or contains .srvprivate.'),
                        $path,
                        $segment
                    )
                );
            }
        }
        $builtIn = array_column(StorageScripts::ROOTS, 'dir');
        if (0 === strcasecmp($segments[0], 'dev')
            && !in_array($path, $builtIn, true)
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The path %s starts with dev, the capture upload folder.'),
                    $path
                )
            );
        }
        return $path;
    }
    /**
     * Why the full path ftppath/rel is refused, or null.
     *
     * Refused when ftppath has a `..` folder, when ftppath is `/`, when the
     * full path is equal to, under, or above a folder in DENIED, and when
     * any folder in it is named `.ssh`.
     *
     * A `..` in ftppath is refused, not resolved: the FTP server resolves it
     * on the file system, and after a symlink that is not where the text
     * points. The comparison is by folder name, and both paths are resolved
     * by their text first: `//` and `.` are dropped, and a `..` in rel
     * removes the folder before it, but never goes above `/`.
     *
     * @param string $ftppath The storage node's ftppath.
     * @param string $rel     The sync item path, relative to ftppath.
     *
     * @return ?string The translated reason, or null when it is allowed.
     */
    public static function fullPathRefusal(string $ftppath, string $rel): ?string
    {
        // Each reason is one whole sentence, with the paths as data.
        if (in_array('..', self::_folders($ftppath), true)) {
            return sprintf(
                _('The storage path %s has a .. folder.'),
                $ftppath
            );
        }
        $base = self::_resolve(self::_folders($ftppath));
        if (!$base) {
            return sprintf(
                _('The FTP path of the storage node is /, so the path %s is not synced there.'),
                $rel
            );
        }
        $segments = self::_resolve(
            array_merge($base, self::_folders($rel))
        );
        $full = '/' . implode('/', $segments);
        if (in_array('.ssh', $segments, true)) {
            return sprintf(
                _('The full path %s has a folder named .ssh.'),
                $full
            );
        }
        foreach (self::DENIED as $denied) {
            if ($full === $denied
                || 0 === strpos($full, $denied . '/')
                || 0 === strpos($denied, $full . '/')
            ) {
                return sprintf(
                    _('The full path %1$s is %2$s, or a folder above or below it.'),
                    $full,
                    $denied
                );
            }
        }
        return null;
    }
    /**
     * Why a new sync item path may not take the script store, or null.
     *
     * The script store (fos-scripts, under the FOG program folder) holds the
     * scripts FOS runs as root. A sync item must never copy it, or copy into
     * it. A path is refused when its first folder is fos-scripts, in any
     * letter case, and when its full path on any storage node, from that
     * node's ftppath, is the FOG program folder or lies under it.
     *
     * @param string   $path    The sync item path, as normalize() gives it.
     * @param string[] $ftppaths The ftppath of each storage node.
     * @param string   $base    The FOG program folder, ${fogprogramdir}.
     *
     * @return ?string The translated reason, or null when it is allowed.
     */
    public static function scriptStoreRefusal(
        string $path,
        array $ftppaths,
        string $base
    ): ?string {
        $first = (string)(self::_resolve(self::_folders($path))[0] ?? '');
        if (0 === strcasecmp($first, 'fos-scripts')) {
            return sprintf(
                _('The path %s is the script store folder of the FOG server. A sync item cannot copy it.'),
                $path
            );
        }
        $baseSegs = self::_resolve(self::_folders($base));
        foreach ($ftppaths as $ftppath) {
            $ftp = self::_folders((string)$ftppath);
            if (in_array('..', $ftp, true)) {
                continue;
            }
            $segs = self::_resolve(
                array_merge(self::_resolve($ftp), self::_folders($path))
            );
            if (count($baseSegs) > 0
                && array_map('strtolower', array_slice($segs, 0, count($baseSegs)))
                    === array_map('strtolower', $baseSegs)
            ) {
                return sprintf(
                    _('The path %1$s is inside the FOG program folder %2$s on a storage node. A sync item cannot copy it.'),
                    $path,
                    '/' . implode('/', $baseSegs)
                );
            }
        }
        return null;
    }
    /**
     * Whether a value has a control character (0x00-0x1F or DEL).
     *
     * lftp splits its script at a newline, even inside quotes, so such a
     * value may not reach it.
     *
     * @param string $value The value.
     *
     * @return bool
     */
    public static function hasControlChar(string $value): bool
    {
        return 1 === preg_match('/[\x00-\x1F\x7F]/', $value);
    }
    /**
     * Why a snapin file name is refused, or null.
     *
     * A snapin file is one name inside the node's snapin folder. It is
     * refused when it is empty, is `.` or `..`, or holds `/`, a backslash or
     * a control character (a newline, a NUL byte, DEL). A newline would split
     * the lftp script. The name `ssl` is not refused: a stored row may have
     * it.
     *
     * @param string $file The snapin file name, as stored or typed.
     *
     * @return ?string The translated reason, or null when it is allowed.
     */
    public static function snapinFileRefusal(string $file): ?string
    {
        // Each reason is one whole sentence, with the name as data.
        if ('' === $file) {
            return _('The snapin file name is empty.');
        }
        if ('.' === $file || '..' === $file) {
            return sprintf(
                _('The snapin file name %s is a folder, not a file.'),
                $file
            );
        }
        // lftp splits its script at a newline, even inside quotes. This
        // also refuses a NUL byte. It runs before the / check, so the /
        // message never shows the raw name.
        if (self::hasControlChar($file)) {
            return sprintf(
                _('The snapin file name %s has a control character.'),
                addcslashes($file, "\0..\37\177")
            );
        }
        if (false !== strpbrk($file, '/\\')) {
            return sprintf(
                _('The snapin file name %s has a / or a backslash.'),
                $file
            );
        }
        return null;
    }
    /**
     * Why a storage node's snapin path is refused, or null.
     *
     * The caller runs this on the text of snapinpath, and again on its real
     * path over FTP. A snapin path is refused when:
     *  - it has a `..` folder;
     *  - it is `/`;
     *  - any folder in it is named `.ssh`;
     *  - it equals a folder in DENIED, or is a folder above one (/opt and
     *    /var are refused);
     *  - it is under a folder in DENIED, except under /opt/fog;
     *  - it is under /opt/fog but is not /opt/fog/snapins or a folder below
     *    it. So /opt/fog/secureboot, which holds the signing material, and
     *    /opt/fog/snapinsX are refused, and the default /opt/fog/snapins
     *    and /opt/fog/snapins/x are allowed.
     *
     * @param string $base The storage node's snapin path.
     *
     * @return ?string The translated reason, or null when it is allowed.
     */
    public static function snapinBaseRefusal(string $base): ?string
    {
        // Each reason is one whole sentence, with the path as data.
        if (in_array('..', self::_folders($base), true)) {
            return sprintf(
                _('The snapin path %s has a .. folder.'),
                $base
            );
        }
        $segments = self::_resolve(self::_folders($base));
        if (!$segments) {
            return _('The snapin path is /, so no snapin is synced there.');
        }
        $full = '/' . implode('/', $segments);
        if (in_array('.ssh', $segments, true)) {
            return sprintf(
                _('The snapin path %s has a folder named .ssh.'),
                $full
            );
        }
        foreach (self::DENIED as $denied) {
            $under = 0 === strpos($full, $denied . '/');
            if ($full === $denied
                || 0 === strpos($denied, $full . '/')
                || ($under && '/opt/fog' !== $denied)
            ) {
                return sprintf(
                    _('The snapin path %1$s is %2$s, or a folder above or below it.'),
                    $full,
                    $denied
                );
            }
        }
        // Under /opt/fog only the snapin folder is allowed.
        $store = '/opt/fog/snapins';
        if (0 === strpos($full, '/opt/fog/')
            && $full !== $store
            && 0 !== strpos($full, $store . '/')
        ) {
            return sprintf(
                _('The snapin path %s is under /opt/fog but not in /opt/fog/snapins.'),
                $full
            );
        }
        return null;
    }
    /**
     * Why a sync item path overlaps a path in use, or null.
     *
     * Rule B. Two paths overlap when they are equal, or when one is a folder
     * above the other. The compare is by folder name and ignores letter
     * case, so `Drivers` and `drivers/win10` overlap.
     *
     * Both paths are resolved by their text first: `//` and `.` are
     * dropped, and a `..` removes the folder before it. So `./drivers` and
     * `x/../drivers` are `drivers`. A path whose `..` goes above ftppath
     * overlaps every path: it fails closed.
     *
     * The built-in items (StorageScripts::ROOTS) are always in the set. The
     * caller passes the rest: the other sync items, the image paths, and the
     * snapin and SSL paths of each storage node that lie inside its ftppath
     * (relativeInside()). A path with no folder names overlaps every path.
     *
     * @param string $path  The path, relative to ftppath.
     * @param array  $taken Each entry is [kind, name, path]: a KIND_*
     *                      constant, the name of what holds the path (the
     *                      item, the image path or the node), and that path,
     *                      relative to ftppath.
     *
     * @return ?string The translated sentence, or null when it is allowed.
     */
    public static function overlapReason(string $path, array $taken): ?string
    {
        $all = [];
        foreach (StorageScripts::ROOTS as $root) {
            $all[] = [self::KIND_BUILTIN, $root['dir'], $root['dir']];
        }
        foreach ($taken as $entry) {
            $all[] = $entry;
        }
        $mine = self::_canonical($path);
        foreach ($all as list($kind, $name, $other)) {
            $theirs = self::_canonical((string)$other);
            $overlaps = null === $mine || null === $theirs;
            if (!$overlaps) {
                $common = min(count($mine), count($theirs));
                $overlaps = array_slice($mine, 0, $common)
                    === array_slice($theirs, 0, $common);
            }
            if ($overlaps) {
                return self::_overlapSentence($kind, $path, (string)$name);
            }
        }
        return null;
    }
    /**
     * The sentence for an overlap, one whole msgid per kind.
     *
     * @param string $kind A KIND_* constant.
     * @param string $path The path that is refused.
     * @param string $name The name of what holds the other path.
     *
     * @throws \LogicException An unknown kind: a caller bug, not a refusal.
     *
     * @return string
     */
    private static function _overlapSentence(
        string $kind,
        string $path,
        string $name
    ): string {
        switch ($kind) {
            case self::KIND_BUILTIN:
                $format = _('The path %1$s overlaps the built-in sync item %2$s.');
                break;
            case self::KIND_ITEM:
                $format = _('The path %1$s overlaps the sync item %2$s.');
                break;
            case self::KIND_IMAGE:
                $format = _('The path %1$s overlaps the image path %2$s.');
                break;
            case self::KIND_SNAPIN:
                $format = _('The path %1$s overlaps the snapin path of storage node %2$s.');
                break;
            case self::KIND_SSL:
                $format = _('The path %1$s overlaps the SSL path of storage node %2$s.');
                break;
            default:
                throw new \LogicException('Unknown overlap kind: ' . $kind);
        }
        return sprintf($format, $path, $name);
    }
    /**
     * The lowercase folder names of a path, resolved by their text, or null
     * when a `..` goes above the start of the path.
     *
     * @param string $path The path.
     *
     * @return ?array
     */
    private static function _canonical(string $path): ?array
    {
        $resolved = [];
        foreach (self::_folders($path) as $folder) {
            if ('.' === $folder) {
                continue;
            }
            if ('..' === $folder) {
                if (!$resolved) {
                    return null;
                }
                array_pop($resolved);
                continue;
            }
            $resolved[] = strtolower($folder);
        }
        return $resolved;
    }
    /**
     * Whether a path has a `.` or a `..` folder, which makes it mean another
     * folder, or one outside ftppath.
     *
     * @param string $path The path.
     *
     * @return bool
     */
    public static function hasDotFolder(string $path): bool
    {
        $folders = self::_folders($path);
        return in_array('.', $folders, true) || in_array('..', $folders, true);
    }
    /**
     * The path of $full relative to $ftppath, or null when it is not inside.
     *
     * The compare is by folder name and ignores letter case, as
     * overlapReason() does. '' means $full is $ftppath itself. Both paths
     * are resolved first, so `/x/../images/drivers` is inside `/images/.`.
     *
     * @param string $ftppath The storage node's ftppath.
     * @param string $full    An absolute path on the same node.
     *
     * @return ?string
     */
    public static function relativeInside(string $ftppath, string $full): ?string
    {
        $base = self::_resolve(self::_folders($ftppath));
        $folders = self::_resolve(self::_folders($full));
        if (count($folders) < count($base)
            || array_map('strtolower', array_slice($folders, 0, count($base)))
                !== array_map('strtolower', $base)
        ) {
            return null;
        }
        return implode('/', array_slice($folders, count($base)));
    }
    /**
     * The folder names of a path, without the empty ones that a leading, a
     * trailing or a repeated `/` leaves.
     *
     * @param string $path The path.
     *
     * @return array
     */
    private static function _folders(string $path): array
    {
        return array_values(array_filter(
            explode('/', $path),
            function (string $folder): bool {
                return '' !== $folder;
            }
        ));
    }
    /**
     * The folder names with `.` dropped and each `..` applied to the folder
     * before it. A `..` at `/` stays at `/`.
     *
     * @param array $folders The folder names, from _folders().
     *
     * @return array
     */
    private static function _resolve(array $folders): array
    {
        $resolved = [];
        foreach ($folders as $folder) {
            if ('.' === $folder) {
                continue;
            }
            if ('..' === $folder) {
                array_pop($resolved);
                continue;
            }
            $resolved[] = $folder;
        }
        return $resolved;
    }
}
