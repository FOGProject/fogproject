<?php
/**
 * The script store: the scripts FOS runs as root, kept on the FOG server.
 *
 * PHP version 7.4+
 *
 * @category FosScriptStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\RowSnapshot;

/**
 * The script store, ${fogprogramdir}/fos-scripts/ (default /opt/fog/fos-scripts/).
 *
 * The folder is owned by root and the web group, mode 2770. Nothing in it is
 * reachable over NFS, FTP or SFTP, so no host can write a script that FOS runs
 * as root. The layout is one script set per storage group:
 *
 *   fos-scripts/<groupID>/postinit/
 *   fos-scripts/<groupID>/postdownload/
 *
 * Storage Sync decides which groups share a set (effectiveGroup()). The
 * installer creates the folder (_ensureFosScriptsStore). The web tier
 * writes the leaf folders.
 *
 * Every method uses lstat() on each path component and never follows a
 * symlink. A write is atomic: a temporary file in the same folder, then
 * rename(). The class has no database access except effectiveGroup(), which
 * reads the sync item of the tree, and forgetGroups(), which asks whether a
 * group is really gone.
 *
 * @category FosScriptStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class FosScriptStore
{
    /**
     * The trees. The key is the folder in the store and the name a request
     * uses. The value is the folder name FOS sees in the listing.
     *
     * @var array
     */
    public const TREES = [
        'postinit' => 'postinitscripts',
        'postdownload' => 'postdownloadscripts',
    ];
    /**
     * The file of the store that lists the groups whose import failed.
     *
     * @var string
     */
    public const PENDING = '.import-pending';
    /**
     * The file of the store that says the upgrade import has run.
     *
     * @var string
     */
    public const DONE = '.import-done';
    /**
     * The folder mode of a leaf folder: group-writable, setgid.
     *
     * @var int
     */
    public const DIR_MODE = 02770;
    /**
     * The mode of a file the web tier writes.
     *
     * @var int
     */
    public const FILE_MODE = 0640;
    /**
     * The store path a test sets, null for the installed one.
     *
     * @var string|null
     */
    private static $_root = null;
    /**
     * Points the store at another folder. Tests only.
     *
     * @param string|null $root The folder, null for the installed store.
     *
     * @return void
     */
    public static function useRoot(?string $root): void
    {
        self::$_root = null === $root ? null : rtrim($root, '/');
    }
    /**
     * The store path.
     *
     * @return string
     */
    public static function root(): string
    {
        if (null !== self::$_root) {
            return self::$_root;
        }
        $base = defined('FOG_BASE_DIR') ? (string)FOG_BASE_DIR : '/opt/fog';
        return rtrim($base, '/') . '/fos-scripts';
    }
    /**
     * Is this a tree the store holds?
     *
     * @param string $tree postinit or postdownload.
     *
     * @return bool
     */
    public static function validTree(string $tree): bool
    {
        return isset(self::TREES[$tree]);
    }
    /**
     * The folder of one tree of one group.
     *
     * @param int    $group The storage group id.
     * @param string $tree  postinit or postdownload.
     *
     * @return string
     */
    public static function treeDir(int $group, string $tree): string
    {
        return self::root() . '/' . $group . '/' . $tree;
    }
    /**
     * The group whose set a group uses, from plain ids.
     *
     * An associated group that is not primary uses the primary group's set,
     * when the item has a primary. Every other group uses its own set, an
     * associated group with no primary included.
     *
     * @param int   $groupID    The group.
     * @param int[] $assocGroups The groups of the sync item.
     * @param int   $primary    The primary group id, 0 for none.
     *
     * @return int
     */
    public static function effectiveFrom(
        int $groupID,
        array $assocGroups,
        int $primary
    ): int {
        $assoc = array_map('intval', $assocGroups);
        if ($primary > 0
            && $primary !== $groupID
            && in_array($groupID, $assoc, true)
            && in_array($primary, $assoc, true)
        ) {
            return $primary;
        }
        return $groupID;
    }
    /**
     * The group whose set a group uses for one tree.
     *
     * Read from the built-in sync item of the tree and its group rows. A
     * missing item gives the group's own set. So does a missing table: an old
     * database before its update.
     *
     * After a failed read the group's own set would be a guess, and FOS would
     * run the wrong scripts as root (#4530).
     *
     * @param int    $groupID The group.
     * @param string $tree    postinit or postdownload.
     *
     * @throws \RuntimeException When the item could not be read.
     *
     * @return int
     */
    public static function effectiveGroup(int $groupID, string $tree): int
    {
        if (!self::validTree($tree)) {
            return $groupID;
        }
        try {
            return PDODB::readOrFail(static function () use ($groupID, $tree): int {
                $item = StorageScripts::syncPathFor($tree);
                return self::effectiveFrom(
                    $groupID,
                    (array)$item->get('storagegroups'),
                    (int)$item->getPrimaryStorageGroup()->get('id')
                );
            });
        } catch (\RuntimeException $e) {
            if (!FOGBase::tableIsMissing()) {
                throw $e;
            }
        } catch (\Exception $e) {
            // No such item.
        }
        return $groupID;
    }
    /**
     * The groups whose import failed and that stay not imported.
     *
     * @return int[]
     */
    public static function pending(): array
    {
        $raw = @file_get_contents(self::root() . '/' . self::PENDING);
        if (false === $raw) {
            return [];
        }
        $ids = [];
        foreach (preg_split('/\R/', $raw) as $line) {
            $line = trim($line);
            if (1 === preg_match('/^[0-9]{1,10}$/', $line) && (int)$line > 0) {
                $ids[(int)$line] = (int)$line;
            }
        }
        ksort($ids);
        return array_values($ids);
    }
    /**
     * Is the group listed as not imported?
     *
     * @param int $group The group.
     *
     * @return bool
     */
    public static function isPending(int $group): bool
    {
        return in_array($group, self::pending(), true);
    }
    /**
     * Do the scripts of the group still wait for the import?
     *
     * Its import failed, or the import of the upgrade has not ended and the
     * group has no folders. An empty set would then hide the scripts that are
     * still on the share.
     *
     * With the marker a group with no folders has no scripts: the database
     * moved to a new server. With no store the installer skipped it.
     *
     * @param int $group The group.
     *
     * @return bool
     */
    public static function awaitsImport(int $group): bool
    {
        if (self::isPending($group)) {
            return true;
        }
        return false === self::importHasRun() && !self::hasGroup($group);
    }
    /**
     * Has the import of the upgrade run?
     *
     * @return bool|null Null when there is no store: its folder is missing,
     *                   or is not a plain folder.
     */
    public static function importHasRun(): ?bool
    {
        $st = @lstat(self::root());
        if (false === $st || ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)) {
            return null;
        }
        return false !== @lstat(self::root() . '/' . self::DONE);
    }
    /**
     * Is there a store that this user may not search?
     *
     * Every file in it then looks missing, the marker and the folders of an
     * imported group too.
     *
     * @return bool
     */
    public static function isClosed(): bool
    {
        return null !== self::importHasRun() && !is_executable(self::root());
    }
    /**
     * Writes the list of the groups that stay not imported.
     *
     * It takes no lock. A change of the list goes through changePending().
     *
     * @param int[] $groups The groups. An empty list removes the file.
     *
     * @return bool
     */
    public static function setPending(array $groups): bool
    {
        $file = self::root() . '/' . self::PENDING;
        $ids = array_values(array_unique(array_filter(array_map('intval', $groups))));
        sort($ids);
        if (count($ids) < 1) {
            return !file_exists($file) || @unlink($file);
        }
        return self::_replace($file, implode("\n", $ids) . "\n");
    }
    /**
     * Adds groups to the list of the groups that stay not imported, and
     * removes groups from it.
     *
     * An import and the permanent delete of a storage group can run at the
     * same moment. So the read and the write are under one lock, and the call
     * waits for it: a change that is lost can make a failed import read as
     * done. The lock is on the store folder itself, so it adds no file to it.
     *
     * @param int[] $add    The groups to add.
     * @param int[] $remove The groups to remove.
     *
     * @throws \RuntimeException When the store is not a plain folder, or
     *                           cannot be opened or locked, or the write fails.
     *
     * @return bool Whether the list has the change.
     */
    public static function changePending(array $add, array $remove): bool
    {
        clearstatcache();
        $st = @lstat(self::root());
        $isFolder = false !== $st && ScriptTree::S_DIR === ($st['mode'] & ScriptTree::S_FMT);
        $handle = $isFolder ? @fopen(self::root(), 'rb') : false;
        if (false === $handle) {
            throw new \RuntimeException('the script store could not be locked');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new \RuntimeException('the script store could not be locked');
            }
            // Another process can have changed the file during the wait.
            clearstatcache();
            $pending = self::pending();
            $wanted = array_unique(array_diff(array_merge($pending, $add), $remove));
            sort($wanted);
            return $wanted === $pending || self::setPending($wanted);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
    /**
     * Does the group have both folders, as plain folders?
     *
     * @param int $group The group.
     *
     * @return bool
     */
    public static function hasGroup(int $group): bool
    {
        foreach (array_keys(self::TREES) as $tree) {
            $st = ScriptTree::lstatChain(
                self::root(),
                [(string)$group, $tree]
            );
            if (null === $st || ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)) {
                return false;
            }
        }
        return true;
    }
    /**
     * Creates the empty folders of a group. Nothing that exists is changed.
     *
     * Does nothing, and answers false, when the store folder is not there:
     * the installer creates it, never this class. Opens no network
     * connection and reads no share.
     *
     * @param int $group The group.
     *
     * @return bool Whether both folders exist afterward.
     */
    public static function ensureGroup(int $group): bool
    {
        if ($group < 1) {
            return false;
        }
        $st = @lstat(self::root());
        if (false === $st
            || ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)
        ) {
            return false;
        }
        foreach ([null, 'postinit', 'postdownload'] as $tree) {
            $segs = null === $tree ? [(string)$group] : [(string)$group, $tree];
            $at = ScriptTree::lstatChain(self::root(), $segs);
            if (null !== $at) {
                if (ScriptTree::S_DIR !== ($at['mode'] & ScriptTree::S_FMT)) {
                    return false;
                }
                continue;
            }
            $dir = self::root() . '/' . implode('/', $segs);
            if (!@mkdir($dir, self::DIR_MODE) && !is_dir($dir)) {
                return false;
            }
            @chmod($dir, self::DIR_MODE);
        }
        return self::hasGroup($group);
    }
    /**
     * Removes the folders of storage groups that were deleted for good.
     *
     * Inside a transaction it waits for the COMMIT, and a ROLLBACK keeps the
     * folders. A group that is live, or is in Recently Deleted, keeps its
     * folder. A folder that cannot be removed goes to the error log: the group
     * is gone already.
     *
     * @param int[] $groups The group ids.
     *
     * @return void
     */
    public static function forgetGroups(array $groups): void
    {
        $forget = static function (bool $committed) use ($groups): void {
            foreach ($committed ? array_unique(array_map('intval', $groups)) : [] as $group) {
                try {
                    $isDone = $group < 1 || self::_isKept($group) || self::removeGroup($group);
                    $why = '';
                } catch (\Throwable $e) {
                    $isDone = false;
                    $why = ' ' . $e->getMessage();
                }
                if (!$isDone) {
                    FOGBase::logFault(sprintf(
                        'The storage group %d is deleted, but FOG could not clean up its script folder %s.%s',
                        $group,
                        self::root() . '/' . $group,
                        $why
                    ));
                }
            }
        };
        if (!PDODB::afterTransaction($forget)) {
            $forget(true);
        }
    }
    /**
     * Is there a live storage group, or one in Recently Deleted, with this id?
     *
     * @param int $group The group.
     *
     * @throws \PDOException When the database does not answer.
     *
     * @return bool
     */
    private static function _isKept(int $group): bool
    {
        return [] !== RowSnapshot::rows(
            'SELECT 1 FROM `nfsGroups` WHERE `ngID` = :live UNION ALL'
            . " SELECT 1 FROM `deletedObjects` WHERE `doType` = 'storagegroup' AND `doObjectID` = :binned",
            [':live' => $group, ':binned' => $group]
        );
    }
    /**
     * Removes the folder of one group, and its id from the pending list.
     *
     * Asks nobody whether the group is gone: forgetGroups() does. A link in
     * the folder goes, and its target stays. A link in place of the folder, or
     * of the store, is not followed and is a failure.
     *
     * @param int $group The group.
     *
     * @throws \RuntimeException When the pending list cannot be locked or written.
     *
     * @return bool Whether there is no such folder afterward.
     */
    public static function removeGroup(int $group): bool
    {
        if ($group < 1) {
            return false;
        }
        clearstatcache();
        $root = self::root();
        $dir = $root . '/' . $group;
        $store = ScriptTree::lstatChain(dirname($root), [basename($root)]);
        if (null === $store) {
            return true;
        }
        if (ScriptTree::S_DIR !== ($store['mode'] & ScriptTree::S_FMT)) {
            // A link: nothing in it changes, the pending list included.
            return false === @lstat($dir);
        }
        $st = ScriptTree::lstatChain($root, [(string)$group]);
        // No such folder: only a store that can be searched says so.
        $isGone = null === $st
            ? false !== @lstat($root . '/.')
            : ScriptTree::S_DIR === ($st['mode'] & ScriptTree::S_FMT) && self::_removeTree($dir);
        if (self::isPending($group) && !self::changePending([], [$group])) {
            throw new \RuntimeException('The list ' . self::PENDING . ' could not be removed.');
        }
        return $isGone;
    }
    /**
     * Removes a plain folder and all in it. A link is removed, never entered.
     *
     * @param string $dir The folder.
     *
     * @return bool Whether all of it is gone.
     */
    private static function _removeTree(string $dir): bool
    {
        $names = @scandir($dir);
        if (false === $names) {
            return false;
        }
        $isGone = true;
        foreach (array_diff($names, ['.', '..']) as $name) {
            $path = $dir . '/' . $name;
            $st = @lstat($path);
            $isFolder = false !== $st && ScriptTree::S_DIR === ($st['mode'] & ScriptTree::S_FMT);
            $isGone = ($isFolder ? self::_removeTree($path) : @unlink($path)) && $isGone;
        }
        return $isGone && @rmdir($dir);
    }
    /**
     * The listing of one tree of one group.
     *
     * @param int    $group   The group whose folder is read.
     * @param string $tree    postinit or postdownload.
     * @param int    $skipped Set to the count of entries not served.
     *
     * @return array|null The files (path, size, sha256), sorted by path, or
     *                    null when the tree is over a cap.
     */
    public static function listing(int $group, string $tree, &$skipped = 0): ?array
    {
        $skipped = 0;
        $files = [];
        if (!self::validTree($tree) || $group < 1) {
            return $files;
        }
        $segs = [(string)$group, $tree];
        $st = ScriptTree::lstatChain(self::root(), $segs);
        if (null === $st || ScriptTree::S_DIR !== ($st['mode'] & ScriptTree::S_FMT)) {
            // Missing, a symlink, or under a symlink: nothing is served.
            $skipped = false === @lstat(self::treeDir($group, $tree)) ? 0 : 1;
            return $files;
        }
        $total = 0;
        if (!ScriptTree::walk(
            self::treeDir($group, $tree),
            '',
            $files,
            $skipped,
            $total
        )) {
            return null;
        }
        usort(
            $files,
            function ($a, $b) {
                return strcmp($a['path'], $b['path']);
            }
        );
        return $files;
    }
    /**
     * The names of the regular files directly in a tree, for the editor.
     *
     * @param int    $group The group.
     * @param string $tree  postinit or postdownload.
     *
     * @return string[]
     */
    public static function topNames(int $group, string $tree): array
    {
        $names = [];
        foreach ((array)self::listing($group, $tree) as $file) {
            if (false === strpos($file['path'], '/')) {
                $names[] = $file['path'];
            }
        }
        return $names;
    }
    /**
     * Opens one listed file for reading.
     *
     * The path must be a regular file under the tree, with no symlink in the
     * path. The handle is checked after it is opened: its fstat() must match
     * the lstat() of the path, so a link swapped in between the two is
     * refused.
     *
     * @param int    $group The group whose folder is read.
     * @param string $tree  postinit or postdownload.
     * @param string $path  The path under the tree.
     *
     * @return array|null The handle and the size, or null.
     */
    public static function open(int $group, string $tree, string $path): ?array
    {
        if (!self::validTree($tree) || $group < 1 || !ScriptTree::okPath($path)) {
            return null;
        }
        $st = ScriptTree::lstatChain(
            self::root(),
            array_merge([(string)$group, $tree], explode('/', $path))
        );
        if (null === $st
            || ScriptTree::S_REG !== ($st['mode'] & ScriptTree::S_FMT)
            || $st['size'] > ScriptTree::MAX_SIZE
        ) {
            return null;
        }
        $handle = @fopen(self::treeDir($group, $tree) . '/' . $path, 'rb');
        if (false === $handle) {
            return null;
        }
        $fs = fstat($handle);
        if (false === $fs
            || $fs['ino'] !== $st['ino']
            || $fs['dev'] !== $st['dev']
            || ScriptTree::S_REG !== ($fs['mode'] & ScriptTree::S_FMT)
        ) {
            fclose($handle);
            return null;
        }
        return ['handle' => $handle, 'size' => (int)$fs['size']];
    }
    /**
     * Reads one file, at most $max bytes plus one.
     *
     * @param int    $group The group.
     * @param string $tree  postinit or postdownload.
     * @param string $path  The path under the tree.
     * @param int    $max   The most bytes the caller accepts.
     *
     * @return string|null The bytes (one past $max when the file is larger),
     *                     null when there is no such regular file.
     */
    public static function read(int $group, string $tree, string $path, int $max): ?string
    {
        $open = self::open($group, $tree, $path);
        if (null === $open) {
            return null;
        }
        $bytes = (string)stream_get_contents($open['handle'], $max + 1);
        fclose($open['handle']);
        return $bytes;
    }
    /**
     * Writes one file, atomically: a temporary file in the same folder, then
     * rename(). The folder must exist as a plain folder.
     *
     * @param int    $group   The group.
     * @param string $tree    postinit or postdownload.
     * @param string $path    The path under the tree.
     * @param string $content The bytes.
     *
     * @throws \RuntimeException When the path or the folder is refused, or the
     *                           write fails.
     *
     * @return void
     */
    public static function write(int $group, string $tree, string $path, string $content): void
    {
        if (!self::validTree($tree) || $group < 1 || !ScriptTree::okPath($path)) {
            throw new \RuntimeException('the script path is not valid');
        }
        $segs = array_merge([(string)$group, $tree], explode('/', $path));
        $name = array_pop($segs);
        $parent = ScriptTree::lstatChain(self::root(), $segs);
        if (null === $parent
            || ScriptTree::S_DIR !== ($parent['mode'] & ScriptTree::S_FMT)
        ) {
            throw new \RuntimeException('the script folder does not exist');
        }
        $dir = self::root() . '/' . implode('/', $segs);
        self::_replace($dir . '/' . $name, $content);
    }
    /**
     * Removes one regular file.
     *
     * @param int    $group The group.
     * @param string $tree  postinit or postdownload.
     * @param string $path  The path under the tree.
     *
     * @return bool
     */
    public static function remove(int $group, string $tree, string $path): bool
    {
        if (!self::validTree($tree) || $group < 1 || !ScriptTree::okPath($path)) {
            return false;
        }
        $st = ScriptTree::lstatChain(
            self::root(),
            array_merge([(string)$group, $tree], explode('/', $path))
        );
        if (null === $st || ScriptTree::S_REG !== ($st['mode'] & ScriptTree::S_FMT)) {
            return false;
        }
        return @unlink(self::treeDir($group, $tree) . '/' . $path);
    }
    /**
     * The text of a new set's starter script.
     *
     * The same text the installer wrote into the share before the store.
     *
     * @param string $tree postinit or postdownload.
     *
     * @return string
     */
    public static function starter(string $tree): string
    {
        if ('postinit' === $tree) {
            return implode(
                "\n",
                [
                    '#!/bin/bash',
                    '## This file serves as a starting point to call your custom pre-imaging/post init loading scripts.',
                    "## <SCRIPTNAME> should be changed to the script you're planning to use.",
                    '## Syntax of post init scripts are',
                    '#. ${postinitpath}<SCRIPTNAME>',
                ]
            ) . "\n";
        }
        return implode(
            "\n",
            [
                '#!/bin/bash',
                '## This file serves as a starting point to call your custom postimaging scripts.',
                "## <SCRIPTNAME> should be changed to the script you're planning to use.",
                '## Syntax of post download scripts are',
                '#. ${postdownpath}<SCRIPTNAME>',
            ]
        ) . "\n";
    }
    /**
     * Replaces one file atomically. The temporary file is in the same folder.
     *
     * @param string $file    The file.
     * @param string $content The bytes.
     *
     * @throws \RuntimeException On a failed write.
     *
     * @return bool true
     */
    private static function _replace(string $file, string $content): bool
    {
        $tmp = dirname($file) . '/.tmp-' . bin2hex(random_bytes(8));
        $handle = @fopen($tmp, 'xb');
        if (false === $handle) {
            throw new \RuntimeException('the script could not be written');
        }
        $ok = strlen($content) === @fwrite($handle, $content);
        $ok = @fclose($handle) && $ok;
        $ok = $ok && @chmod($tmp, self::FILE_MODE) && @rename($tmp, $file);
        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('the script could not be written');
        }
        return true;
    }
}
