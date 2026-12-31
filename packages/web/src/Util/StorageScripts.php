<?php
/**
 * The FOS post-download and post-init scripts in the script store.
 *
 * PHP version 7.4+
 *
 * @category StorageScripts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Db\PDODB;
use FOG\Exception\StorageScriptConflict;
use FOG\Items\StorageGroup;
use FOG\Items\SyncPath;
use FOG\Router\Route;

/**
 * The FOS post-download and post-init scripts of a storage group (#2322).
 *
 * The scripts live in the script store on the FOG server
 * (FosScriptStore), not on a share, so no host can write a script that FOS
 * runs as root. Each root is a sync path (Storage Sync). The editor works on
 * one storage group at a time, chosen per request. The allowed groups follow
 * the sync path (picker(), by the rule of allowedFrom()): every group except
 * one that is associated, is not primary, and so uses the primary group's set
 * (FosScriptStore::effectiveGroup()). A group that is associated and has no
 * primary uses its own set, so it is allowed.
 *
 * Every public instance method checks the root and the file name first. A
 * name is one path segment with no dot-dot, so no input can leave the
 * script directory. The directory is the one FOS reads, so a name that
 * passes here is a name FOS can run.
 *
 * Writes carry the hash of the file as the editor opened it. A file that
 * changed in the store since then is refused with StorageScriptConflict. The
 * check and the write are two calls, so two saves in the same moment can
 * still overwrite each other. The write itself is atomic.
 *
 * The class does not extend FOGBase. That keeps the name and hash helpers
 * loadable by a test with no server.
 *
 * @category StorageScripts
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StorageScripts
{
    /**
     * The script roots. The key is what a request names, and the tree of
     * the script store. dir is the path of the built-in sync item of the
     * root (Storage Sync). entry is the file FOS sources first.
     *
     * @var array
     */
    public const ROOTS = [
        'postdownload' => [
            'dir' => 'postdownloadscripts',
            'entry' => 'fog.postdownload'
        ],
        'postinit' => [
            'dir' => 'dev/postinitscripts',
            'entry' => 'fog.postinit'
        ],
    ];
    /**
     * The largest script the editor reads or writes, in bytes.
     *
     * @var int
     */
    public const MAX_BYTES = 262144;
    /**
     * The storage group the instance works on.
     *
     * @var int
     */
    private $_group;
    /**
     * Is this a root the editor serves?
     *
     * @param string $root The root key.
     *
     * @return bool
     */
    public static function validRoot(string $root): bool
    {
        return isset(self::ROOTS[$root]);
    }
    /**
     * Is this one safe file name?
     *
     * One segment, not hidden, no dot-dot anywhere, at most 128 characters.
     * The leading character rule also refuses '.', '-' and '/'.
     *
     * @param string $name The file name.
     *
     * @return bool
     */
    public static function validName(string $name): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/D', $name)
            && false === strpos($name, '..');
    }
    /**
     * Converts CRLF and lone CR line ends to LF.
     *
     * FOS runs the script with bash. A CR at the end of a line is part of the
     * command there, so a script saved from a Windows browser fails.
     *
     * @param string $content The script text.
     *
     * @return string
     */
    public static function normalize(string $content): string
    {
        return str_replace(["\r\n", "\r"], "\n", $content);
    }
    /**
     * The hash the editor sends back to prove what it opened.
     *
     * @param string $content The file bytes.
     *
     * @return string SHA-256, lowercase hex.
     */
    public static function hash(string $content): string
    {
        return hash('sha256', $content);
    }
    /**
     * The sync path that carries a root.
     *
     * The path of the sync path is the root directory, so the root and its
     * sync path cannot disagree.
     *
     * @param string $root The root key.
     *
     * @throws \Exception On an unknown root, or when no sync path has the
     *                    root's directory.
     *
     * @return SyncPath
     */
    public static function syncPathFor(string $root): SyncPath
    {
        if (!self::validRoot($root)) {
            throw new \Exception(_('That script type is not valid.'));
        }
        $ids = Route::getIds(
            'syncpath',
            ['path' => self::ROOTS[$root]['dir']]
        );
        $syncPath = new SyncPath((int)array_shift($ids));
        if (!$syncPath->isValid()) {
            throw new \Exception(
                _('The Storage Sync item of these scripts does not exist.')
            );
        }
        return $syncPath;
    }
    /**
     * The editor's storage-group rule, from plain ids.
     *
     * With no association every group is allowed: nothing is replaced. With
     * associations and a primary, the allowed groups are the primary group
     * (the central copy) and every group that is not associated. An
     * associated group that is not primary is out, because it uses the
     * primary's set. With associations and no primary, every group is
     * allowed: each one uses its own set (FosScriptStore::effectiveFrom()).
     *
     * @param int[] $allGroups  The ids of every storage group.
     * @param int[] $assocGroups The ids of the groups of the sync path.
     * @param int   $primary    The primary group id, 0 for none.
     *
     * @return int[] The allowed ids, ascending.
     */
    public static function allowedFrom(
        array $allGroups,
        array $assocGroups,
        int $primary
    ): array {
        $all = array_unique(array_filter(array_map('intval', $allGroups)));
        $assoc = array_unique(array_filter(array_map('intval', $assocGroups)));
        $allowed = [];
        foreach ($all as $id) {
            if (FosScriptStore::effectiveFrom($id, $assoc, $primary) === $id) {
                $allowed[] = $id;
            }
        }
        sort($allowed);
        return $allowed;
    }
    /**
     * The primary group id of a sync path.
     *
     * @param SyncPath $syncPath The sync path.
     *
     * @return int The id, 0 when no group is flagged primary.
     */
    private static function _primaryOf(SyncPath $syncPath): int
    {
        // The same lookup as the list and the tab. No flagged row gives 0:
        // a primary is never chosen automatically.
        return (int)$syncPath->getPrimaryStorageGroup()->get('id');
    }
    /**
     * What the picker of a root offers.
     *
     * @param string $root The root key.
     *
     * @throws \Exception On an unknown root or a missing sync path, and with
     *                    503 when a read failed: a missing association would
     *                    allow every group.
     *
     * @return array allowed (ids), primary (id, 0 for none), default (id, 0
     *               when no group is allowed)
     */
    public static function picker(string $root): array
    {
        [$allowed, $flagged] = PDODB::readOrFail(static function () use ($root): array {
            $syncPath = self::syncPathFor($root);
            $flagged = self::_primaryOf($syncPath);
            $allowed = self::allowedFrom(
                (array)Route::getIds('storagegroup'),
                array_map('intval', (array)$syncPath->get('storagegroups')),
                $flagged
            );
            return [$allowed, $flagged];
        });
        $primary = in_array($flagged, $allowed, true) ? $flagged : 0;
        return [
            'allowed' => $allowed,
            'primary' => $primary,
            // The primary group, else the lowest allowed group.
            'default' => $primary > 0 ? $primary : (int)($allowed[0] ?? 0)
        ];
    }
    /**
     * The storage group a request names, checked against the picker rule.
     *
     * Every read and write of the editor calls this, so the browser's choice
     * is never trusted. The exception code is the HTTP status: 400 when the
     * rule allows no group at all (checked first, so the message says there
     * is no group), 400 for a missing or malformed group, 403 for a group
     * the rule excludes, 400 for a group deleted since the rule was read, and
     * 503 when the database could not be read.
     *
     * @param string $root      The root key.
     * @param mixed  $requested The posted or queried group id.
     *
     * @throws \Exception 400, 403 or 503, with a message for the user.
     *
     * @return StorageGroup
     */
    public static function requireGroup(string $root, $requested): StorageGroup
    {
        $picker = self::picker($root);
        if (count($picker['allowed']) < 1) {
            // The page asks for the default group, and there is none to
            // offer: say why, not "Choose a storage group".
            throw new \Exception(
                _('No storage group can be edited: no storage group uses its own copy of these scripts.'),
                400
            );
        }
        $raw = trim((string)$requested);
        if ('' === $raw || !ctype_digit($raw) || (int)$raw < 1) {
            throw new \Exception(_('Choose a storage group.'), 400);
        }
        $id = (int)$raw;
        if (!in_array($id, $picker['allowed'], true)) {
            throw new \Exception(
                _('That storage group cannot be edited here. It uses the central copy of these scripts.'),
                403
            );
        }
        $group = PDODB::readOrFail(static function () use ($id): StorageGroup {
            return new StorageGroup($id);
        });
        if (!$group->isValid()) {
            throw new \Exception(_('That storage group does not exist.'), 400);
        }
        return $group;
    }
    /**
     * Whether the scripts of a group are in the store and usable.
     *
     * A group is not imported when the upgrade import failed for it (it is
     * listed in .import-pending) or when its folders do not exist.
     *
     * @param int $group The group id.
     *
     * @return bool
     */
    public static function isImported(int $group): bool
    {
        return FosScriptStore::hasGroup($group) && !FosScriptStore::isPending($group);
    }
    /**
     * Binds the instance to a group.
     *
     * @param StorageGroup $group The group, from requireGroup().
     */
    public function __construct(StorageGroup $group)
    {
        $this->_group = (int)$group->get('id');
    }
    /**
     * The plain files directly in a root directory.
     *
     * The subtree under files/ and any other subdirectory is left out: FOS
     * runs the files in the top directory, and the editor edits only those.
     * The entry file comes first, the rest in natural order.
     *
     * @param string $root The root key.
     *
     * @throws \Exception On an unknown root or a group that is not imported.
     *
     * @return string[]
     */
    public function listFiles(string $root): array
    {
        $this->_checkRoot($root);
        $this->_checkImported();
        $entry = self::ROOTS[$root]['entry'];
        $names = [];
        foreach (FosScriptStore::topNames($this->_group, $root) as $name) {
            if (self::validName($name)) {
                $names[$name] = $name;
            }
        }
        $first = isset($names[$entry]) ? [$entry] : [];
        unset($names[$entry]);
        natcasesort($names);
        return array_merge($first, array_values($names));
    }
    /**
     * Reads one script.
     *
     * @param string $root The root key.
     * @param string $name The file name.
     *
     * @throws \Exception On bad input, a missing file, or a file over
     *                    MAX_BYTES.
     *
     * @return array content and hash
     */
    public function read(string $root, string $name): array
    {
        $this->_checkName($root, $name);
        $this->_checkImported();
        // One byte past the limit shows that the file is too big without
        // reading all of it.
        $content = FosScriptStore::read(
            $this->_group,
            $root,
            $name,
            self::MAX_BYTES
        );
        if (null === $content) {
            throw new \Exception(_('That file does not exist.'));
        }
        if (strlen($content) > self::MAX_BYTES) {
            throw new \Exception(_('That file is too large to edit here.'));
        }
        return ['content' => $content, 'hash' => self::hash($content)];
    }
    /**
     * Writes one script, or creates it.
     *
     * @param string      $root       The root key.
     * @param string      $name       The file name.
     * @param string      $content    The new text. Line ends are normalized.
     * @param string|null $expectHash The hash from read(), or null to create
     *                                a file that must not exist yet.
     *
     * @throws StorageScriptConflict When the file changed, or a create finds
     *                               the name taken.
     * @throws \Exception            On any other refusal or a failed write.
     *
     * @return string The hash of the content as stored.
     */
    public function write(
        string $root,
        string $name,
        string $content,
        ?string $expectHash
    ): string {
        $this->_checkName($root, $name);
        $this->_checkImported();
        $content = self::normalize($content);
        if (strlen($content) > self::MAX_BYTES) {
            throw new \Exception(_('That file is too large to save here.'));
        }
        $exists = null !== $this->_current($root, $name);
        if (null === $expectHash) {
            if ($exists) {
                throw new StorageScriptConflict(
                    _('A file with that name already exists.')
                );
            }
        } else {
            $this->_expect($root, $name, $expectHash);
        }
        try {
            FosScriptStore::write($this->_group, $root, $name, $content);
        } catch (\RuntimeException $e) {
            throw new \Exception(_('The script could not be written.'));
        }
        return self::hash($content);
    }
    /**
     * Deletes one script.
     *
     * @param string $root       The root key.
     * @param string $name       The file name.
     * @param string $expectHash The hash from read().
     *
     * @throws StorageScriptConflict When the file changed.
     * @throws \Exception            On the entry file, a missing file, or a
     *                               failed delete.
     *
     * @return void
     */
    public function delete(string $root, string $name, string $expectHash): void
    {
        $this->_checkName($root, $name);
        if (self::ROOTS[$root]['entry'] === $name) {
            throw new \Exception(
                sprintf(
                    _('%s cannot be deleted. FOS runs it on every deploy.'),
                    $name
                )
            );
        }
        $this->_checkImported();
        $delete = function () use ($root, $name, $expectHash): void {
            $this->_expect($root, $name, $expectHash);
            if (!FosScriptStore::remove($this->_group, $root, $name)) {
                throw new \Exception(_('The file could not be deleted.'));
            }
        };
        if ('postdownload' === $root) {
            ImagePostDownloadScripts::deleteFile($this->_group, $name, $delete);
        } else {
            $delete();
        }
    }
    /**
     * Refuses an unknown root.
     *
     * @param string $root The root key.
     *
     * @throws \Exception On an unknown root.
     *
     * @return void
     */
    private function _checkRoot(string $root): void
    {
        if (!self::validRoot($root)) {
            throw new \Exception(_('That script type is not valid.'));
        }
    }
    /**
     * Checks the root and the name.
     *
     * @param string $root The root key.
     * @param string $name The file name.
     *
     * @throws \Exception On bad input.
     *
     * @return void
     */
    private function _checkName(string $root, string $name): void
    {
        $this->_checkRoot($root);
        if (!self::validName($name)) {
            throw new \Exception(_('That file name is not valid.'));
        }
    }
    /**
     * Refuses a group whose scripts are not in the store.
     *
     * @throws \Exception When the group is not imported.
     *
     * @return void
     */
    private function _checkImported(): void
    {
        if (!self::isImported($this->_group)) {
            throw new \Exception(
                _('The scripts of this storage group are not in the script store. Use Import from the master node.')
            );
        }
    }
    /**
     * The bytes of a script now, or null when there is none.
     *
     * @param string $root The root key.
     * @param string $name The file name.
     *
     * @return string|null
     */
    private function _current(string $root, string $name): ?string
    {
        return FosScriptStore::read(
            $this->_group,
            $root,
            $name,
            self::MAX_BYTES
        );
    }
    /**
     * Refuses a change when the file is not the one the editor opened.
     *
     * @param string $root       The root key.
     * @param string $name       The file name.
     * @param string $expectHash The hash the editor holds.
     *
     * @throws StorageScriptConflict On a mismatch or a vanished file.
     *
     * @return void
     */
    private function _expect(string $root, string $name, string $expectHash): void
    {
        $current = $this->_current($root, $name);
        $now = null === $current ? '' : self::hash($current);
        if (null === $current || !hash_equals($expectHash, $now)) {
            throw new StorageScriptConflict(
                _('This file changed in the script store after you opened it. Reload it, then make your change again.')
            );
        }
    }
}
