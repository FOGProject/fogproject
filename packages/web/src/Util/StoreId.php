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
 * Two nodes can mount one store. The ID is the first line of the .fog-store-id
 * file at the top of the store, so both nodes read the same one. Only the main
 * server reads and writes it, and FOG owns the file: a person does not edit it.
 *
 * The .mntcheck file beside it says that the disk is mounted. FOG only looks
 * whether it is there.
 *
 * look() never mixes its answers: an ID, NO_ID, NO_STORE, OTHER, or null when
 * nobody can tell. An ID counts with no .mntcheck beside it too: the disk that
 * has the ID is there, and the ID only adds reasons to keep files.
 *
 * StorePlaces has the records of the IDs.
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
     * A store with no ID yet: .mntcheck is there. The ID file is missing, or
     * its text is what a write that stopped early leaves (_isFree()).
     *
     * @var string
     */
    const NO_ID = 'no id';
    /**
     * The server says that neither file is there.
     *
     * @var string
     */
    const NO_STORE = 'none';
    /**
     * The ID file holds something else, or one of the two is no regular file.
     *
     * @var string
     */
    const OTHER = 'other';
    /**
     * The file that holds the ID.
     *
     * @var string
     */
    const FILE = '.fog-store-id';
    /**
     * The second copy of the ID, beside it. It is never the ID of a store: it
     * only says that a folder that lost its ID file is still the same store.
     *
     * @var string
     */
    const COPY = self::FILE . '.copy';
    /**
     * How many bytes of an ID file count: an ID and the end of its line. More
     * text behind them changes nothing.
     *
     * @var int
     */
    const BYTES = 33;
    /**
     * The file that says that the disk is mounted.
     *
     * @var string
     */
    const MOUNT_FILE = '.mntcheck';
    /**
     * The folder in a store that clients capture to. It has a .mntcheck too.
     *
     * @var string
     */
    const DEV = 'dev';
    /**
     * How the name of a probe file starts. An ID follows (probeName()).
     *
     * @var string
     */
    const PROBE = '.fogstore-';
    /**
     * The whole name of a probe file, for PCRE and for the regex of lftp. A
     * check, a pull and a copy of an image leave the file out.
     *
     * @var string
     */
    const PROBE_PATTERN = '[.]fogstore-[0-9a-f]{32}';
    /**
     * Seconds that one call can wait for a node (FOGSSH::within()). A disk that
     * sleeps can take 30 to start.
     *
     * @var int
     */
    const LIMIT = 60;
    /**
     * Microseconds before a second look, in sharedWith() and in StoreIdPass.
     * Only a test changes it.
     *
     * @var int
     */
    public static $waitMicroseconds = 1000000;

    /**
     * A session of its own for a node. Never the shared session: a delete can
     * be open there. A node that hangs does not hold it for ever.
     *
     * @param object $node  a plain object with user, pass, ip and sshport. Not
     *                      a StorageNode: its values are only behind get()
     * @param bool   $isOff is set to true when it is sure that there was no
     *                      connection, or that the sign-in was refused. With
     *                      null and false the node possibly hangs
     * @param int    $limit seconds that one call of the session can wait
     *
     * @return FOGSSH|null null on a storage node, or when no session opens
     */
    public static function connect($node, bool &$isOff = false, int $limit = self::LIMIT): ?FOGSSH
    {
        $isOff = NodeWrites::active();
        if ($isOff) {
            return null;
        }
        $ssh = clone self::$FOGSSH;
        $ssh->username = $node->user;
        $ssh->password = $node->pass;
        $ssh->host = $node->ip;
        $ssh->limit = $limit;
        try {
            if (!$ssh->connect('', StorageNode::resolveSshPort($node->sshport ?? 0))) {
                // A sign-in that reached the limit gives false as a refusal does.
                $isOff = !$ssh->isStuck();
                return null;
            }
        } catch (\Throwable $e) {
            return null;
        }
        return $ssh;
    }

    /**
     * FOGSSH::greets() for a node. Only for one that hung before, or when a
     * person waits for the answer.
     *
     * @param string $ip   its address
     * @param int    $port its SSH port
     *
     * @return bool|null as FOGSSH::greets()
     */
    public static function greets(string $ip, int $port): ?bool
    {
        $ssh = clone self::$FOGSSH;
        $ssh->host = $ip;
        $ssh->limit = self::LIMIT;
        return $ssh->greets($port);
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

    /** A new ID, for a store or for the name of a probe file. */
    private static function _newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * A name for a probe file. No node was asked about it before: NFS caches
     * names.
     *
     * @return string
     */
    public static function probeName(): string
    {
        return self::PROBE . self::_newId();
    }

    /**
     * Whether a name is one of probeName().
     *
     * @param string $name the name of a file
     *
     * @return bool
     */
    public static function isProbeName(string $name): bool
    {
        return 0 === strpos($name, self::PROBE) && self::isId(substr($name, strlen(self::PROBE)));
    }

    /**
     * What the ID file of a folder says. It tells other text from a file that
     * cannot be read: a client can write other text, and that is no store.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the folder on the node
     *
     * @return string|null an ID, NO_ID, NO_STORE, OTHER, or null
     */
    public static function look(FOGSSH $ssh, string $folder): ?string
    {
        if (NodeWrites::active()) {
            return null;
        }
        $folder = rtrim($folder, '/');
        $answer = self::_lookIn($ssh, $folder);
        if (self::DEV !== basename($folder) || in_array($answer, [null, self::NO_STORE], true)) {
            return $answer;
        }
        // The dev folder of a store has the .mntcheck of a store and is none. A
        // store with an ID of its own can have that name too.
        $above = self::_lookIn($ssh, dirname($folder));
        if (null === $above) {
            return null;
        }
        $isOwn = self::isId($above) && self::isId($answer) && $above !== $answer;
        return $isOwn || self::NO_STORE === $above ? $answer : self::NO_STORE;
    }

    /** As look(), for a folder with any name. */
    private static function _lookIn(FOGSSH $ssh, string $folder): ?string
    {
        try {
            $file = self::_stat($ssh, $folder . '/' . self::FILE);
            if (null === $file) {
                return null;
            }
            if ([] !== $file) {
                if (!self::_isFile($file)) {
                    return self::OTHER;
                }
                $line = self::_line($ssh, $folder . '/' . self::FILE, $file);
                if (self::isId($line)) {
                    return $line;
                }
                if (!self::_isFree($line)) {
                    return self::OTHER;
                }
            }
            $mark = self::_stat($ssh, $folder . '/' . self::MOUNT_FILE);
        } catch (\Throwable $e) {
            return null;
        }
        if (null === $mark) {
            return null;
        }
        if ([] === $mark && [] === $file) {
            return self::NO_STORE;
        }
        return self::_isFile($mark) ? self::NO_ID : self::OTHER;
    }

    /**
     * Whether a folder has a .mntcheck that is a regular file.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the folder on the node
     *
     * @return bool|null null when nobody can tell
     */
    public static function hasMountFile(FOGSSH $ssh, string $folder): ?bool
    {
        $mark = self::_stat($ssh, rtrim($folder, '/') . '/' . self::MOUNT_FILE);
        return null === $mark ? null : self::_isFile($mark);
    }

    /**
     * What a path is. lstat: a link is not the file of this folder.
     *
     * @return array|null empty when it is not there, null when nobody can tell
     */
    private static function _stat(FOGSSH $ssh, string $path): ?array
    {
        $stat = @$ssh->sftp_lstat($path);
        if (false === $stat) {
            // ext-ssh2 gives a bare false for each error.
            return $ssh->isGone($path) ? [] : null;
        }
        return $stat;
    }

    /** Whether the answer of _stat() is a regular file, or of the other kind that is asked for. */
    private static function _isFile(array $stat, int $kind = 0100000): bool
    {
        return $kind === ((int)($stat['mode'] ?? 0) & 0170000);
    }

    /**
     * The first line of a file. It reads at most BYTES.
     *
     * @throws \RuntimeException when it cannot be read
     */
    private static function _line(FOGSSH $ssh, string $path, array $stat): string
    {
        $size = (int)($stat['size'] ?? -1);
        if ($size < 0) {
            throw new \RuntimeException('no size');
        }
        return self::_firstLine(0 === $size ? '' : $ssh->readRange($path, 0, min($size, self::BYTES)));
    }

    /** The first line of the first BYTES of a file. */
    private static function _firstLine(string $text): string
    {
        return explode("\n", $text, 2)[0];
    }

    /** Whether a first line is what a write that stopped early leaves: a part of an ID, or of the random text of _put(). */
    private static function _isFree(string $line): bool
    {
        return 1 === preg_match('/\A-?[0-9a-f]{0,31}-?\z/', $line);
    }

    /**
     * Writes the ID file of a store that shows no ID. With no .mntcheck it
     * writes nothing: the disk is possibly not mounted.
     *
     * The ID that a store had is written only when the second copy has it. No
     * other thing proves the store: when the share is off, each path of one
     * machine shows the same local folder.
     *
     * @param FOGSSH      $ssh    a session of the node
     * @param int         $nodeID the node
     * @param string      $folder the folder on the node
     * @param string|null $id     the ID that the store had. Null for a new one,
     *                            and then the ID that is read back is stored
     * @param callable|null $isProven tells whether the folder is still the one
     *                            that the caller checked. It runs while the file
     *                            is open (_put()), so its answer is for the
     *                            folder that gets the ID
     *
     * @return string|null as look()
     */
    public static function ensure(FOGSSH $ssh, int $nodeID, string $folder, ?string $id = null, ?callable $isProven = null): ?string
    {
        $live = self::look($ssh, $folder);
        if (in_array($live, [self::NO_ID, self::OTHER], true) && (null === $id || $id === self::copied($ssh, $folder))) {
            self::_write($ssh, rtrim($folder, '/'), $id ?? self::_newId(), null !== $id, $isProven);
            $live = self::look($ssh, $folder);
        }
        if (null === $id && null !== $live && self::isId($live)) {
            StorePlaces::store($nodeID, $folder, $live);
        }
        return $live;
    }

    /**
     * Gives a store that shows no ID a new one, and stores nothing: ensure()
     * stores each ID that it reads back, and that can be the one of a share that
     * came back during the write.
     *
     * @param FOGSSH   $ssh      a session of the node
     * @param string   $folder   the folder on the node
     * @param callable $isProven as ensure()
     *
     * @return string|null the new ID, null when the folder does not show it
     */
    public static function make(FOGSSH $ssh, string $folder, callable $isProven): ?string
    {
        $id = self::_newId();
        if (in_array(self::look($ssh, $folder), [self::NO_ID, self::OTHER], true)) {
            self::_write($ssh, rtrim($folder, '/'), $id, false, $isProven);
        }
        return $id === self::look($ssh, $folder) ? $id : null;
    }

    /**
     * Whether something that is no file and no link has the name of the ID file.
     * FOG never removes it, so the store gets no ID.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the store
     *
     * @return bool|null null when nobody can tell
     */
    public static function isBlocked(FOGSSH $ssh, string $folder): ?bool
    {
        $file = self::_stat($ssh, rtrim($folder, '/') . '/' . self::FILE);
        return null === $file ? null : [] !== $file && !self::_isFile($file) && !self::_isFile($file, 0120000);
    }

    /**
     * Whether two folders are one folder: a file written through one is seen
     * through the other. For the refusal at a save.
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
        return self::sharedWith($sshA, $folderA, [[$sshB, $folderB]])[0];
    }

    /**
     * isShared() for one folder and many others, with one probe file and one
     * wait for all of them. A delete uses it for one more reason to keep files
     * (StoreUser), never for a reason to delete.
     *
     * A "false" is true only for what each side shows now. The caller must know
     * that both disks are mounted. A "true" does not say that they are.
     *
     * @param FOGSSH  $ssh       a session of the node of the folder
     * @param string  $folder    the folder that gets the probe file
     * @param array[] $others    each [a session of the other node, its folder]
     * @param bool    $isRefused is set to true when the folder took no probe
     *                           file, so the caller can try the other way
     *
     * @return array<int|string, bool|null> the answer for each key of $others
     */
    public static function sharedWith(FOGSSH $ssh, string $folder, array $others, bool &$isRefused = false): array
    {
        $isRefused = false;
        $nobody = $seen = array_fill_keys(array_keys($others), null);
        if (NodeWrites::active()) {
            return $nobody;
        }
        $name = '/' . self::probeName();
        $probe = rtrim($folder, '/') . $name;
        $ask = static function (array $other) use ($name): ?bool {
            try {
                return self::_sees($other[0], $other[1], rtrim($other[1], '/') . $name);
            } catch (\Throwable $e) {
                return null;
            }
        };
        // A folder that is not there says nothing about the store.
        $others = array_filter($others, static function (array $other): bool {
            try {
                return self::_isDir($other[0], $other[1]);
            } catch (\Throwable $e) {
                // Its answer stays null: nobody can tell.
                return false;
            }
        });
        if ([] === $others) {
            return $nobody;
        }
        try {
            try {
                $isRefused = true;
                $stream = self::_open($ssh, $probe, 'x');
                if (false === $stream) {
                    return $nobody;
                }
                $isRefused = false;
                fclose($stream);
                $seen = array_map($ask, $others) + $seen;
                $unseen = array_keys($seen, false, true);
                if ([] !== $unseen) {
                    usleep(self::$waitMicroseconds);
                }
                foreach ($unseen as $key) {
                    $seen[$key] = $ask($others[$key]);
                }
                return $seen;
            } finally {
                $ssh->unlinkFile($probe);
            }
        } catch (\Throwable $e) {
            return $nobody;
        }
    }

    /**
     * The second copy of the ID.
     *
     * @param FOGSSH $ssh      a session of the node
     * @param string $folder   the store
     * @param bool   $isUnread is set to true when nobody can tell whether there
     *                         is a copy, or what is in it
     *
     * @return string|null null when no ID can be read there
     */
    public static function copied(FOGSSH $ssh, string $folder, bool &$isUnread = false): ?string
    {
        $path = rtrim($folder, '/') . '/' . self::COPY;
        $isUnread = true;
        try {
            $file = self::_stat($ssh, $path);
            $id = null !== $file && self::_isFile($file) ? self::_line($ssh, $path, $file) : null;
        } catch (\Throwable $e) {
            return null;
        }
        $isUnread = null === $file;
        return self::isId($id) ? $id : null;
    }

    /**
     * Writes the second copy of the ID of a store that shows this ID.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the store
     * @param string $id     its ID
     *
     * @return bool false when there is no copy now
     */
    public static function copy(FOGSSH $ssh, string $folder, string $id): bool
    {
        $path = rtrim($folder, '/') . '/' . self::COPY;
        $isRight = static function () use ($ssh, $folder, $id): bool {
            return $id === self::look($ssh, $folder);
        };
        try {
            $file = self::_stat($ssh, $path);
            if (NodeWrites::active() || null === $file) {
                return false;
            }
            // In place: an unlink would take the copy of a share that is just back,
            // and that can be the last proof of a store with no ID file.
            if (self::_isFile($file) && self::_put($ssh, $path, 'r+', $id, $isRight, true)) {
                return $id === self::copied($ssh, $folder);
            }
            // No file: nothing to remove, and "x+" never takes one that is there.
            if ([] === $file || ($isRight() && self::_makeRoom($ssh, $path))) {
                self::_put($ssh, $path, 'x+', $id, $isRight);
            }
        } catch (\Throwable $e) {
            return false;
        }
        return $id === self::copied($ssh, $folder);
    }

    /**
     * Writes the ID file, but never over a valid ID. It looks at the file again
     * first, because another node can have written since look(). A folder with
     * the name stays. A failed write is not reported: the caller reads the
     * file again.
     *
     * @param bool          $isRepair the store had this ID, so its second copy
     *                                must have it
     * @param callable|null $isProven as ensure()
     */
    private static function _write(FOGSSH $ssh, string $folder, string $id, bool $isRepair, ?callable $isProven): void
    {
        $path = $folder . '/' . self::FILE;
        $isRight = static function () use ($ssh, $folder, $id, $isRepair, $isProven): bool {
            return self::NO_ID === self::look($ssh, $folder)
                && (!$isRepair || $id === self::copied($ssh, $folder))
                && (null === $isProven || $isProven());
        };
        try {
            $file = self::_stat($ssh, $path);
            if (true !== self::hasMountFile($ssh, $folder) || null === $file) {
                return;
            }
            if (self::_isFile($file) && (self::isId(self::_line($ssh, $path, $file)) || self::_put($ssh, $path, 'r+', $id, $isRight))) {
                return;
            }
            // No file, a link, or a file that does not open for writing.
            if (self::_makeRoom($ssh, $path, true)) {
                self::_put($ssh, $path, 'x+', $id, $isRight);
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /**
     * Removes what cannot be written in place: a link, or a file that does not
     * open for writing. The unlink takes the link, not the file that it names. When a share comes back just before the
     * unlink, its own file goes: that one step stays open.
     *
     * @param bool $keepsID whether a file with an ID stays: the share of a store
     *                      can be back since the caller looked
     *
     * @return bool whether the name is free. A folder stays
     */
    private static function _makeRoom(FOGSSH $ssh, string $path, bool $keepsID = false): bool
    {
        $file = self::_stat($ssh, $path);
        if ($keepsID && null !== $file && self::_isFile($file) && self::isId(self::_line($ssh, $path, $file))) {
            return false;
        }
        $canGo = null !== $file && (self::_isFile($file) || self::_isFile($file, 0120000));
        return [] === $file || ($canGo && $ssh->unlinkFile($path));
    }

    /**
     * Whether a path is a file with this first line now.
     *
     * @phpstan-impure
     */
    private static function _shows(FOGSSH $ssh, string $path, string $line): bool
    {
        $file = self::_stat($ssh, $path);
        return null !== $file && self::_isFile($file) && $line === self::_line($ssh, $path, $file);
    }

    /**
     * Writes an ID into a file of the right store. The share of a store can go
     * or come between any two steps, and then a path names another folder. An
     * open file stays the same one. So a random text goes into it first. The ID
     * follows only when the path shows this text both before and after the look
     * at the store.
     *
     * A write can stop after any byte, and what is left must be no ID. So the
     * random text starts with a dash: the old text below it can be an ID but for
     * its first character. It ends with one too, until the last byte of the ID.
     * A later pass fills the file.
     *
     * No rename: some servers refuse one over an existing name.
     *
     * @param string   $mode    "x+" for a new file: of two nodes, one makes it.
     *                          "r+" for a file with no ID, never for a link: it
     *                          would write into another file. It never makes the
     *                          file
     * @param callable $isRight tells whether the folder is the store
     * @param bool     $isCopy  whether another ID in the file can go, when the
     *                          folder is the store: for the second copy
     *
     * @return bool false when the file cannot be opened
     */
    private static function _put(FOGSSH $ssh, string $path, string $mode, string $id, callable $isRight, bool $isCopy = false): bool
    {
        $stream = self::_open($ssh, $path, $mode);
        if (false === $stream) {
            return false;
        }
        try {
            $write = static function (string $text) use ($ssh, $stream, $path): void {
                $ssh->within(static function () use ($stream, $text): bool {
                    return 0 === @fseek($stream, 0) && strlen($text) === @fwrite($stream, $text);
                }, false, $path);
            };
            if ('r+' === $mode) {
                $now = self::_readOpen($ssh, $stream, $path);
                // The share can be back since the caller looked, with a link.
                $file = self::_stat($ssh, $path);
                if (null === $now || null === $file || !self::_isFile($file)) {
                    return true;
                }
                if (self::isId(self::_firstLine($now)) && !($isCopy && $isRight())) {
                    return true;
                }
            }
            $random = '-' . substr(self::_newId(), 2) . '-';
            $write("$random\n");
            if (self::_shows($ssh, $path, $random) && $isRight() && self::_shows($ssh, $path, $random)) {
                $write($id);
                // The account of another node reads it too.
                $ssh->sftp_chmod($path, 0644);
            } elseif ('x+' === $mode && self::_shows($ssh, $path, $random)) {
                // Only the new file: the path can name another folder now.
                $ssh->unlinkFile($path);
            }
        } finally {
            fclose($stream);
        }
        return true;
    }

    /**
     * The first BYTES of an open file.
     *
     * @param resource $stream the file, at its start
     *
     * @return string|null null when it cannot be read
     */
    private static function _readOpen(FOGSSH $ssh, $stream, string $path): ?string
    {
        return $ssh->within(static function () use ($stream): ?string {
            $text = (string)@stream_get_contents($stream, self::BYTES);
            // The size too: a read that failed gives no text.
            return strlen($text) === min(self::BYTES, (int)(fstat($stream)['size'] ?? -1)) ? $text : null;
        }, null, $path);
    }

    /**
     * Opens a file on a node.
     *
     * @return resource|false
     */
    private static function _open(FOGSSH $ssh, string $path, string $mode)
    {
        return $ssh->within(static function () use ($ssh, $path, $mode) {
            return @fopen($ssh->sftpUrl($path), $mode);
        }, false, $path);
    }

    /**
     * The time on the clock that dates the files of a folder: that of a file
     * made just now. The clock of this server says nothing about it, and on a
     * share it is not the clock of the node either.
     *
     * @param FOGSSH $ssh    a session of the node
     * @param string $folder the folder
     *
     * @return int|null null when the folder takes no file
     */
    public static function clock(FOGSSH $ssh, string $folder): ?int
    {
        $file = rtrim($folder, '/') . '/' . self::probeName();
        $stream = self::_open($ssh, $file, 'x');
        if (false === $stream) {
            return null;
        }
        fclose($stream);
        try {
            $stat = @$ssh->sftp_lstat($file);
        } finally {
            $ssh->unlinkFile($file);
        }
        return isset($stat['mtime']) ? (int)$stat['mtime'] : null;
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
