<?php
/**
 * The FOS post-download and post-init scripts on the source storage node.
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

use FOG\Exception\StorageScriptConflict;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\SyncPath;
use FOG\Router\Route;

/**
 * The FOS post-download and post-init scripts on a storage group's master
 * node (#2322).
 *
 * Each root is a sync path (Storage Sync). The editor works on one storage
 * group at a time, chosen per request. The allowed groups follow the sync
 * path (picker(), by the rule of allowedFrom()): its primary group, which
 * holds the central copy, and every group that is not associated with it. A
 * group that is associated and not primary has its copy replaced by the
 * central one, so an edit there would be lost, and it is not allowed. This
 * class reads and writes the scripts over SFTP on the chosen group's master
 * node, the way SnapinManagement writes a snapin. That master copies them to its own nodes,
 * so the web server never has to reach more than one node.
 *
 * Every public instance method checks the root and the file name first. A
 * name is one path segment with no dot-dot, so no input can leave the
 * script directory. The directory is the one FOS reads, so a name that
 * passes here is a name FOS can run.
 *
 * Writes carry the hash of the file as the editor opened it. A file that
 * changed on the node since then is refused with StorageScriptConflict. The
 * check and the write are two SFTP calls, so two saves in the same moment can
 * still overwrite each other. That is the same gap an upload of a snapin has,
 * and it is far smaller than the gap between "open" and "save".
 *
 * The class reads the SFTP object from the $FOGSSH global, the same object as
 * FOGBase::$FOGSSH, and does not extend FOGBase. That keeps the name and hash
 * helpers loadable by a test with no server.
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
     * The script roots. The key is what a request names. dir is the path
     * under the storage node's ftppath (the same base FOGService uses for
     * replication, not the image path). entry is the file FOS sources first.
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
     * The storage node the instance works on.
     *
     * @var StorageNode
     */
    private $_node;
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
     * associations, the allowed groups are the primary group (the central
     * copy) and every group that is not associated. An associated group that
     * is not primary is out, because its copy is replaced by the primary's.
     * With associations and no primary, only the groups that are not
     * associated are allowed.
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
        if (count($assoc) < 1) {
            sort($all);
            return $all;
        }
        $allowed = array_diff($all, $assoc);
        if ($primary > 0 && in_array($primary, $assoc, true)) {
            $allowed[] = $primary;
        }
        $allowed = array_unique($allowed);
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
     * @throws \Exception On an unknown root or a missing sync path.
     *
     * @return array allowed (ids), primary (id, 0 for none), default (id, 0
     *               when no group is allowed)
     */
    public static function picker(string $root): array
    {
        $syncPath = self::syncPathFor($root);
        $flagged = self::_primaryOf($syncPath);
        $allowed = self::allowedFrom(
            (array)Route::getIds('storagegroup'),
            array_map('intval', (array)$syncPath->get('storagegroups')),
            $flagged
        );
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
     * rule allows no group at all (checked first, so the message says to pick
     * a central group under Storage Sync), 400 for a missing or malformed
     * group, 403 for a group the rule excludes, and 400 for a group deleted
     * since the rule was read.
     *
     * @param string $root      The root key.
     * @param mixed  $requested The posted or queried group id.
     *
     * @throws \Exception 400 or 403, with a message for the user.
     *
     * @return StorageGroup
     */
    public static function requireGroup(string $root, $requested): StorageGroup
    {
        $picker = self::picker($root);
        if (count($picker['allowed']) < 1) {
            // The page asks for the default group, and there is none to
            // offer: say what to change, not "Choose a storage group".
            throw new \Exception(
                _('No storage group can be edited: every group receives this folder from Storage Sync, and none is the central group. Pick a central group under Storage Sync.'),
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
                _('That storage group cannot be edited here. It receives the central copy of these scripts.'),
                403
            );
        }
        $group = new StorageGroup($id);
        if (!$group->isValid()) {
            throw new \Exception(_('That storage group does not exist.'), 400);
        }
        return $group;
    }
    /**
     * The master node of a storage group.
     *
     * @param StorageGroup $group The group.
     *
     * @throws \Exception When the group has no usable master node.
     *
     * @return StorageNode
     */
    public static function sourceNode(StorageGroup $group): StorageNode
    {
        $node = $group->getMasterStorageNode();
        if (!$node->get('id')) {
            throw new \Exception(
                sprintf(
                    _('Storage group %s has no master node.'),
                    $group->get('name')
                )
            );
        }
        // getMasterStorageNode() falls back to a non-master member when no
        // master is online. The replicator copies the scripts only from the
        // master, so a write to any other node would be overwritten.
        if (!$node->get('isMaster')) {
            throw new \Exception(
                sprintf(
                    _('The master node of storage group %s is not available. The scripts can be changed only on the master.'),
                    $group->get('name')
                )
            );
        }
        return $node;
    }
    /**
     * Binds the instance to a node.
     *
     * @param StorageNode $node The node, from sourceNode().
     */
    public function __construct(StorageNode $node)
    {
        $this->_node = $node;
    }
    /**
     * The full path of a root directory on the node.
     *
     * Built from ftppath, as FOGService::replicateItems() does, because that
     * is the base the replicator copies the directories under.
     *
     * @param string $root The root key.
     *
     * @throws \Exception On an unknown root.
     *
     * @return string
     */
    public function dirPath(string $root): string
    {
        $this->_checkRoot($root);
        return '/' . trim((string)$this->_node->get('ftppath'), '/')
            . '/' . self::ROOTS[$root]['dir'];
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
     * @throws \Exception On an unknown root or a failed connection.
     *
     * @return string[]
     */
    public function listFiles(string $root): array
    {
        $dir = $this->dirPath($root);
        $entry = self::ROOTS[$root]['entry'];
        $this->_open();
        try {
            // scanFilesystem() recurses and answers full paths, so keep the
            // entries whose parent is the root directory itself.
            $paths = $this->_ssh()->scanFilesystem($dir);
        } finally {
            $this->_close();
        }
        $names = [];
        foreach ($paths as $path) {
            if (dirname($path) !== $dir) {
                continue;
            }
            $name = basename($path);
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
        $path = $this->_filePath($root, $name);
        $this->_open();
        try {
            if (!$this->_ssh()->exists($path)) {
                throw new \Exception(_('That file does not exist.'));
            }
            // One byte past the limit shows that the file is too big
            // without reading all of it.
            $content = (string)$this->_ssh()->readFile(
                $path,
                self::MAX_BYTES + 1
            );
        } finally {
            $this->_close();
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
        $path = $this->_filePath($root, $name);
        $content = self::normalize($content);
        if (strlen($content) > self::MAX_BYTES) {
            throw new \Exception(_('That file is too large to save here.'));
        }
        $this->_open();
        try {
            $exists = $this->_ssh()->exists($path);
            if (null === $expectHash) {
                if ($exists) {
                    throw new StorageScriptConflict(
                        _('A file with that name already exists.')
                    );
                }
            } else {
                $this->_expect($path, $exists, $expectHash);
            }
            $dir = $this->dirPath($root);
            if (!$this->_ssh()->exists($dir)) {
                // The post-init directory may not exist yet, and its parent
                // dev/ may not either, so create the whole chain.
                if (false === $this->_ssh()->sftp_mkdir($dir, 0755, true)) {
                    throw new \Exception(
                        _('The script directory does not exist and cannot be created.')
                    );
                }
            }
            $tmp = tempnam(sys_get_temp_dir(), 'fog-script-');
            if (false === $tmp) {
                throw new \Exception(_('Could not create a temporary file.'));
            }
            try {
                if (strlen($content) !== file_put_contents($tmp, $content)) {
                    throw new \Exception(
                        _('The script could not be written to a temporary file on this server.')
                    );
                }
                $this->_ssh()->put($tmp, $path);
                // The mode is set explicitly because the SFTP user's umask
                // can leave a new file unreadable to the NFS client FOS
                // mounts with. 0755 matches a script an admin may also run
                // by hand.
                $this->_ssh()->sftp_chmod($path, 0755);
            } finally {
                @unlink($tmp);
            }
        } finally {
            $this->_close();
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
        $path = $this->_filePath($root, $name);
        if (self::ROOTS[$root]['entry'] === $name) {
            throw new \Exception(
                sprintf(
                    _('%s cannot be deleted. FOS runs it on every deploy.'),
                    $name
                )
            );
        }
        $this->_open();
        try {
            $this->_expect($path, $this->_ssh()->exists($path), $expectHash);
            if (!$this->_ssh()->unlinkFile($path)) {
                throw new \Exception(_('The file could not be deleted.'));
            }
        } finally {
            $this->_close();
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
     * Checks the root and the name, then builds the file path.
     *
     * @param string $root The root key.
     * @param string $name The file name.
     *
     * @throws \Exception On bad input.
     *
     * @return string
     */
    private function _filePath(string $root, string $name): string
    {
        $this->_checkRoot($root);
        if (!self::validName($name)) {
            throw new \Exception(_('That file name is not valid.'));
        }
        return $this->dirPath($root) . '/' . $name;
    }
    /**
     * Refuses a change when the file is not the one the editor opened.
     *
     * Needs the SFTP session open.
     *
     * @param string $path       The remote file.
     * @param bool   $exists     Whether the file is there.
     * @param string $expectHash The hash the editor holds.
     *
     * @throws StorageScriptConflict On a mismatch or a vanished file.
     *
     * @return void
     */
    private function _expect(string $path, bool $exists, string $expectHash): void
    {
        $now = $exists
            ? self::hash((string)$this->_ssh()->readFile($path, self::MAX_BYTES + 1))
            : '';
        if (!$exists || !hash_equals($expectHash, $now)) {
            throw new StorageScriptConflict(
                _('This file changed on the storage node after you opened it. Reload it, then make your change again.')
            );
        }
    }
    /**
     * The shared SFTP object.
     *
     * @return mixed A FOGSSH. Untyped on purpose: it is a magic-property
     *               object, as FOGBase::$FOGSSH is.
     */
    private function _ssh()
    {
        return $GLOBALS['FOGSSH'];
    }
    /**
     * Opens the SFTP session to the node.
     *
     * @throws \Exception When the connection fails.
     *
     * @return void
     */
    private function _open(): void
    {
        $ssh = $this->_ssh();
        $ssh->username = $this->_node->get('user');
        $ssh->password = $this->_node->get('pass');
        $ssh->host = $this->_node->get('ip');
        // The node's own ssh port, not only FOG_SSH_PORT (forum 18303).
        if (!$ssh->connect('', $this->_node->sshPort())) {
            throw new \Exception(
                sprintf(
                    _('Storage Node %s: SSH Connection has failed.'),
                    $this->_node->get('ip')
                )
            );
        }
        $ssh->sftp();
    }
    /**
     * Closes the SFTP session.
     *
     * @return void
     */
    private function _close(): void
    {
        $this->_ssh()->disconnect();
    }
}
