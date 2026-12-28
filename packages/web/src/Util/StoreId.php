<?php
/**
 * The ID of an image store (#4177).
 *
 * PHP version 7.4+
 *
 * @category StoreId
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\StorageNode;
use FOG\Net\FOGSSH;
use FOG\Service\NodeWrites;

/**
 * Two nodes can mount one store. The ID is the text of the .mntcheck file at
 * the top of the store, so both nodes read the same one. Only the main server
 * reads and writes it.
 *
 * read() has four answers, and they are never mixed: an ID, EMPTY_FILE, NO_FILE,
 * or null when nobody can tell.
 *
 * @category StoreId
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class StoreId extends FOGBase
{
    /**
     * The file is there and takes an ID: it has no text, one newline, or a part of an ID.
     *
     * @var string
     */
    const EMPTY_FILE = 'empty';
    /**
     * The server says that no such file is there.
     *
     * @var string
     */
    const NO_FILE = 'none';
    /**
     * The file that holds the ID.
     *
     * @var string
     */
    const FILE = '.mntcheck';
    /**
     * Microseconds before isShared() looks a second time.
     *
     * @var int
     */
    const PROBE_WAIT = 1000000;

    /**
     * A session of its own for a node. Never the shared session: a delete can
     * be open there.
     *
     * @param object $node the node: a StorageNode or a row of one
     *
     * @return FOGSSH|null null on a storage node, or when no session opens
     */
    public static function connect($node): ?FOGSSH
    {
        if (NodeWrites::active()) {
            return null;
        }
        $ssh = clone self::$FOGSSH;
        $ssh->username = $node->user;
        $ssh->password = $node->pass;
        $ssh->host = $node->ip;
        try {
            if (!$ssh->connect('', StorageNode::resolveSshPort($node->sshport ?? 0))) {
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return $ssh;
    }

    /**
     * Whether a text is an ID.
     *
     * @param mixed $id the text
     *
     * @return bool
     */
    public static function isId($id): bool
    {
        return is_string($id) && 1 === preg_match('/\A[0-9a-f]{32}\z/', $id);
    }

    /**
     * What the .mntcheck of a folder holds.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the folder on the node
     *
     * @return string|null an ID, EMPTY_FILE, NO_FILE, or null
     */
    public static function read(FOGSSH $ssh, string $folder): ?string
    {
        if (NodeWrites::active()) {
            return null;
        }
        $path = rtrim($folder, '/') . '/' . self::FILE;
        try {
            $stat = @$ssh->sftp_lstat($path);
            if (false === $stat) {
                // ext-ssh2 gives a bare false for each error.
                return $ssh->isGone($path) ? self::NO_FILE : null;
            }
            // lstat: a link is not the file of this folder.
            if (0100000 !== ((int)($stat['mode'] ?? 0) & 0170000)) {
                return null;
            }
            $size = (int)($stat['size'] ?? -1);
            if (0 === $size) {
                return self::EMPTY_FILE;
            }
            if ($size < 0 || $size > 64) {
                return null;
            }
            $text = $ssh->readRange($path, 0, $size);
        } catch (\Throwable $e) {
            return null;
        }
        $line = "\n" === substr($text, -1) ? substr($text, 0, -1) : $text;
        if (self::isId($line)) {
            return $line;
        }
        return self::_isFree($text) ? self::EMPTY_FILE : null;
    }

    /**
     * Whether an ID can replace a text: none, the one newline of
     * `echo > .mntcheck`, or a part of an ID from a write that stopped early.
     */
    private static function _isFree(string $text): bool
    {
        return 1 === preg_match('/\A(?:\n|[0-9a-f]{0,31})\z/', $text);
    }

    /**
     * Gives an empty .mntcheck an ID, and stores the ID that is read back.
     * A missing file is not made: the disk is possibly not mounted.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param object $node   the node
     * @param string $folder the folder on the node
     *
     * @return string|null as read()
     */
    public static function ensure(FOGSSH $ssh, $node, string $folder): ?string
    {
        $id = self::read($ssh, $folder);
        if (self::EMPTY_FILE === $id) {
            self::_write($ssh, rtrim($folder, '/') . '/' . self::FILE, bin2hex(random_bytes(16)));
            $id = self::read($ssh, $folder);
        }
        if (self::isId($id)) {
            self::store((int)$node->id, $folder, $id);
        }
        return $id;
    }

    /**
     * Whether two folders are one folder: a file written through one is seen
     * through the other. For the refusal at a save only, never for a delete.
     *
     * @param FOGSSH $sshA    a session of the first node
     * @param string $folderA the folder on the first node
     * @param FOGSSH $sshB    a session of the second node
     * @param string $folderB the folder on the second node
     *
     * @return bool|null null when nobody can tell
     */
    public static function isShared(FOGSSH $sshA, string $folderA, FOGSSH $sshB, string $folderB): ?bool
    {
        if (NodeWrites::active()) {
            return null;
        }
        // A name that no node was asked about before: NFS caches names.
        $name = '/.fogstore-' . bin2hex(random_bytes(16));
        $probe = rtrim($folderA, '/') . $name;
        $other = rtrim($folderB, '/') . $name;
        try {
            // A second folder that is not there says nothing about the store.
            if (!self::_isDir($sshB, $folderB)) {
                return null;
            }
            try {
                $stream = @fopen($sshA->sftpUrl($probe), 'x');
                if (false === $stream) {
                    return null;
                }
                fclose($stream);
                $seen = self::_sees($sshB, $folderB, $other);
                if (false === $seen) {
                    usleep(self::PROBE_WAIT);
                    $seen = self::_sees($sshB, $folderB, $other);
                }
                return $seen;
            } finally {
                $sshA->unlinkFile($probe);
            }
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Stores the ID that a folder of a node has now.
     *
     * @param int    $nodeID the node
     * @param string $folder the FTP path of the folder
     * @param string $id     the ID
     *
     * @return void
     */
    public static function store(int $nodeID, string $folder, string $id): void
    {
        if (NodeWrites::active() || !self::isId($id)) {
            return;
        }
        self::$DB->link()->prepare(
            'INSERT INTO `imageStorePlaces` (`ispNodeID`, `ispPath`, `ispPathHash`, `ispStoreID`, `ispCheckedTime`)'
            . ' VALUES (?, ?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `ispPath` = VALUES(`ispPath`),'
            . ' `ispStoreID` = VALUES(`ispStoreID`), `ispCheckedTime` = NOW()'
        )->execute([$nodeID, $folder, self::_hash($folder), $id]);
    }

    /**
     * The folders that have an ID, of disabled nodes too.
     *
     * @param string $id the ID
     *
     * @throws \LogicException on a storage node, which cannot read the table:
     *                         an empty answer would read as "nobody has it"
     *
     * @return array[] each ['node' => int, 'path' => string]
     */
    public static function places(string $id): array
    {
        if (NodeWrites::active()) {
            throw new \LogicException('Only the main server reads the places of a store');
        }
        $statement = self::$DB->link()->prepare(
            'SELECT `ispNodeID`, `ispPath` FROM `imageStorePlaces` WHERE `ispStoreID` = ? ORDER BY `ispNodeID`, `ispID`'
        );
        $statement->execute([$id]);
        $places = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $places[] = ['node' => (int)$row['ispNodeID'], 'path' => (string)$row['ispPath']];
        }
        return $places;
    }

    /**
     * Removes the record of a folder of a node.
     *
     * @param int    $nodeID the node
     * @param string $folder the FTP path of the folder
     *
     * @return void
     */
    public static function remove(int $nodeID, string $folder): void
    {
        if (NodeWrites::active()) {
            return;
        }
        self::$DB->link()->prepare(
            'DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = ? AND `ispPathHash` = ?'
        )->execute([$nodeID, self::_hash($folder)]);
    }

    /**
     * One hash for each spelling of a folder, with its letter case.
     */
    private static function _hash(string $folder): string
    {
        return hash('sha256', implode('/', StorageNode::pathParts($folder)));
    }

    /**
     * Writes into a file that exists. No rename: some servers refuse one over
     * an existing name. "r+" never makes the file. It looks at the text again
     * first, because another node or a person can have written since read(). A
     * failed write is not reported: the caller reads the file again.
     */
    private static function _write(FOGSSH $ssh, string $path, string $text): void
    {
        try {
            $stream = @fopen($ssh->sftpUrl($path), 'r+');
            if (false === $stream) {
                return;
            }
            $now = (string)stream_get_contents($stream, 65);
            // The size too: a read that failed gives no text.
            if (strlen($now) === (int)(fstat($stream)['size'] ?? -1) && self::_isFree($now) && 0 === fseek($stream, 0)) {
                @fwrite($stream, $text);
            }
            fclose($stream);
        } catch (\Throwable $e) {
            return;
        }
    }

    /** Whether the server says that a path is a folder. */
    private static function _isDir(FOGSSH $ssh, string $path): bool
    {
        $stat = @$ssh->sftp_stat('' === rtrim($path, '/') ? '/.' : $path);
        return false !== $stat && 0040000 === ((int)($stat['mode'] ?? 0) & 0170000);
    }

    /**
     * Whether a file is in a folder.
     *
     * @return bool|null null when the folder cannot say
     */
    private static function _sees(FOGSSH $ssh, string $folder, string $file): ?bool
    {
        if (false !== @$ssh->sftp_lstat($file)) {
            return true;
        }
        return $ssh->isGone($file) && self::_isDir($ssh, $folder) ? false : null;
    }
}
