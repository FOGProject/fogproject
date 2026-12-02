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

use FOG\Base\FOGBase;
use FOG\Exception\StorageScriptConflict;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;

/**
 * The FOS post-download and post-init scripts on the source storage node
 * (#2322).
 *
 * One storage group, named by FOG_SCRIPTS_STORAGE_GROUP, holds the one
 * authoritative copy of the scripts. This class reads and writes that copy
 * over SFTP on the group's master node, the way SnapinManagement writes a
 * snapin. The image replicator on that master copies the directories to every
 * other group (FOGReplicator::_replicateExtraPaths()), so the web server
 * never has to reach more than one node.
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
     * The storage group that holds the scripts.
     *
     * @throws \Exception When the setting is unset, not a number, or names
     *                    no group.
     *
     * @return StorageGroup
     */
    public static function sourceGroup(): StorageGroup
    {
        $id = trim((string)FOGBase::getSetting(ScriptsGroupSetting::SETTING));
        if ('' === $id || !ctype_digit($id) || (int)$id < 1) {
            throw new \Exception(
                _('The scripts storage group is not set. Set it in FOG Configuration.')
            );
        }
        $group = new StorageGroup((int)$id);
        if (!$group->isValid()) {
            throw new \Exception(
                _('The scripts storage group does not exist. Set it in FOG Configuration.')
            );
        }
        return $group;
    }
    /**
     * The master node of the scripts storage group.
     *
     * @throws \Exception When the group has no usable master node.
     *
     * @return StorageNode
     */
    public static function sourceNode(): StorageNode
    {
        $group = self::sourceGroup();
        $node = $group->getMasterStorageNode();
        if (!$node->get('id')) {
            throw new \Exception(
                _('The scripts storage group has no master node.')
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
     * @param StorageNode|null $node The node, or null for the source node.
     */
    public function __construct(?StorageNode $node = null)
    {
        $this->_node = $node ?? self::sourceNode();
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
