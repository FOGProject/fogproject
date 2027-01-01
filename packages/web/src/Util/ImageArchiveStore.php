<?php
/**
 * The chunk store and the recipes of the archive tier on a storage node.
 *
 * PHP version 7.4+
 *
 * @category ImageArchiveStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
declare(strict_types=1);

namespace FOG\Util;

/**
 * The archive tier's files on one storage root (#2331, S2).
 *
 * A capture with IMAGEARCHIVEGENERATIONS above 0 moves the replaced
 * generation to
 * <root>/.chunks/fog-<ID>/pending/<image path>.img<image ID>.gen<N> (S1).
 * A copy from before #3494 has no ".img<image ID>" in its name.
 * <ID> is the FOG_UUID setting with every character outside [A-Za-z0-9._-]
 * removed (serverDir()). Everything the archive writes lives in that one
 * folder, so two FOG servers on one storage path never touch each other's
 * archive; below, "<server>" means <root>/.chunks/fog-<ID>. The folder holds
 * an owner file, which names the machine that sweeps it (claimedBy()). The
 * storage needs no hard links: without them the owner file is written under
 * a lock folder, <server>/owner.lock (publishOwner()). A capture can put a
 * generation in pending/ before the folder is claimed: it waits there.
 * ingest() turns it into:
 * - the store: <server>/store/<sha[0..1]>/<sha[2..3]>/<sha256hex>, one
 *   raw file per chunk. A chunk already there is not written again, so the
 *   chunks dedupe across every generation and image of the folder.
 * - the recipes: <server>/archive/<imageID>/<generation>/<file>.idx,
 *   one per regular file of the generation, in the chunk index format of
 *   ImageChunker: a JSON header line (format, params, file, size, sha256),
 *   then one "<offset> <length> <sha256hex>" line per chunk.
 * - .done in the same folder, written last: {"bytes": <bytes newly stored>,
 *   "files": {"<file>": "<sha256>"}}. A generation with .done is never
 *   ingested again.
 * A recipe depends on the store alone, never on the live image files.
 * <server>/stats.json holds what the store costs (S6), written by each
 * sweep with no error and read by readStats().
 * sweep() deletes the recipe folders and the pending folders it is not told
 * to keep, then every store file no remaining recipe lists.
 *
 * chunk-index.php runs ingest() and sweep() as the storage account, never as
 * root, and requires this file and ImageChunker.php only. FOGImageVerify (as
 * root) uses the static readers only: they write nothing and follow no link.
 *
 * No step follows a symbolic link. No folder from .chunks down may be one; a
 * link inside a pending folder is skipped; a delete removes a link, never its
 * target.
 *
 * Needs 64-bit PHP, as ImageChunker does.
 *
 * @category ImageArchiveStore
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageArchiveStore
{
    /**
     * The folder of the generations waiting to be archived, below .chunks.
     *
     * @var string
     */
    const PENDING_DIR = 'pending';
    /**
     * The folder of the recipes, below .chunks.
     *
     * @var string
     */
    const ARCHIVE_DIR = 'archive';
    /**
     * The folder of the chunk files, below .chunks.
     *
     * @var string
     */
    const STORE_DIR = 'store';
    /**
     * The file that marks a generation archived.
     *
     * @var string
     */
    const DONE = '.done';
    /**
     * The most bytes of a .done file a reader takes.
     *
     * @var int
     */
    const DONE_MAX = 16777216;
    /**
     * Seconds after which the sweep looks at a pending folder that no pending
     * row names: a leftover goes, the only copy of a generation stays
     * (#3494). S1 renames the folder before it writes the row, so a younger
     * one may not have its row yet.
     *
     * Also the slack after the owner file's ctime in which a folder still
     * counts as older than the claim: a chown of the whole storage sets both
     * times again, in any order.
     *
     * @var int
     */
    const ORPHAN_AGE = 86400;
    /**
     * The end of the name that a replaced copy gets before the capture deletes
     * it (TaskQueue::_dropCopy(), #3494).
     *
     * @var string
     */
    const DROP = '.drop';
    /**
     * The most seconds between the ctime of a waiting copy and the time in
     * its row, for another node's row to be taken over (#3494).
     *
     * @var int
     */
    const TAKE_OVER_SLACK = 600;
    /**
     * The most chunk ids the sweep holds in memory at once: about 60 MB at
     * about 116 bytes each, under the 128M memory_limit some php-cli builds
     * ship. Past it, the sweep splits the store by the first byte of the
     * sha256 (up to 256 parts, one per store/<aa> folder) and reads the
     * recipes once per part.
     *
     * @var int
     */
    const SWEEP_SET_MAX = 524288;
    /**
     * The real path of the root; null when it does not resolve.
     *
     * @var string|null
     */
    private $_realRoot;
    /**
     * The per-server folder below .chunks: "fog-<ID>".
     *
     * @var string
     */
    private $_serverDir;
    /**
     * How many errors were logged.
     *
     * @var int
     */
    private $_errors = 0;
    /**
     * The store folders this run checked: "<aa>/<bb>" => the folder.
     *
     * @var array
     */
    private $_storeDirs = [];
    /**
     * The folders this run made a folder in: path => true.
     *
     * @var array
     */
    private $_madeIn = [];
    /**
     * The files that name a machine, in the order they are tried.
     *
     * @var string[]
     */
    const MACHINE_ID_FILES = ['/etc/machine-id', '/var/lib/dbus/machine-id', '/etc/hostname'];
    /**
     * The name of the owner file in the per-server folder.
     *
     * @var string
     */
    const OWNER = 'owner';
    /**
     * How many seconds the node service waits after a failed claim of a
     * folder before it starts the claim again (#2857).
     *
     * @var int
     */
    const CLAIM_RETRY = 3600;
    /**
     * Seconds after which the lock folder of a claim on storage without hard
     * links is what a crash left (#3494). A claim holds it for one rename.
     * The same age makes an empty owner file a crash leftover.
     *
     * @var int
     */
    const CLAIM_LOCK_AGE = 600;
    /**
     * The folder of the restores in progress, below the per-server folder
     * (#2331, S3): restore/<irID>/ and restore/<irID>.result.json.
     *
     * @var string
     */
    const RESTORE_DIR = 'restore';
    const DEPLOY_DIR = 'deploy';
    /**
     * The names in restore/ that belong to one restore id: the temp folder
     * <irID>, its result <irID>.result.json, and a result temp file a crash
     * left, <irID>.result.json.<pid>.tmp. The listing and the delete both
     * use it, so they agree on what an id owns.
     *
     * @var string
     */
    const RESTORE_NAME = '/^([0-9]+)(?:\.result\.json(?:\.[0-9]+\.tmp)?)?$/D';
    /**
     * The most bytes of the expected list that chunk-index.php reads from
     * stdin in archive-restore mode.
     *
     * @var int
     */
    const RESTORE_MAX = 268435456;
    /**
     * The cause codes of a failed rebuild, carried by the exception code.
     * Only a file that is missing, extra or different is `file`; a store
     * chunk is `chunk`; a write error or anything else is `other`.
     * CAUSE_WRITE is a write error, reported as `other`. CAUSE_ABORT means
     * the service is gone: no result is written.
     *
     * @var int
     */
    const CAUSE_OTHER = 0;
    const CAUSE_CHUNK = 1;
    const CAUSE_FILE = 2;
    const CAUSE_ABORT = 3;
    const CAUSE_WRITE = 4;
    /**
     * How many times place() may start for one restore before it fails the
     * restore (a place the service cut off each time).
     *
     * @var int
     */
    const PLACE_TRIES = 3;
    /**
     * How many archived generations of one ftppath get a manifest in one pass
     * (#3525). Each one reads all recipes of the generation.
     *
     * @var int
     */
    const MANIFESTS_PER_PASS = 20;
    /**
     * The store statistics file in the per-server folder (S6): the chunk
     * count, their bytes on disk, the rebuilt size of every kept generation,
     * and the time of the sweep that wrote it.
     *
     * @var string
     */
    const STATS = 'stats.json';
    /**
     * The most bytes of stats.json a reader takes.
     *
     * @var int
     */
    const STATS_MAX = 1048576;
    /**
     * The least free space a restore keeps above its rebuilt size: 1 GiB,
     * or 5% of the rebuilt size when that is more (withMargin()).
     *
     * @var int
     */
    const MARGIN_MIN = 1073741824;
    /**
     * The largest rebuilt size counted: a sum past it stays at it, so the
     * size plus its margin is still an int (no disk is that big, so the
     * restore is refused for room, not for an overflow).
     *
     * @var int
     */
    const NEED_MAX = 8784163844623596000; // intdiv(PHP_INT_MAX, 21) * 20
    /**
     * Reads the free bytes of a folder: disk_free_space(), or a test double.
     * It answers a number, or false when it cannot read them.
     *
     * @var callable
     */
    protected static $freeSpace = 'disk_free_space';
    /**
     * The id of the parent process the child started under; 0 when this
     * object does not stop with its parent (see stopWithParent()).
     *
     * @var int
     */
    private $_parentPid = 0;
    /**
     * Sets the root and the per-server folder. Each log line goes to stderr,
     * which FOGImageVerify reads from chunk-index.php. A folder name that is
     * not "fog-" and an id of [A-Za-z0-9._-] leaves the instance with no
     * root: every call refuses.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder, from serverDir().
     */
    public function __construct(string $root, string $serverDir)
    {
        $real = realpath($root);
        $this->_serverDir = $serverDir;
        $this->_realRoot = false === $real || !is_dir($real) || !self::validServerDir($serverDir)
            || ImageChunker::isPoolAliasPath($root) || ImageChunker::isPoolAliasPath($real)
            ? null
            : $real;
    }
    /**
     * Makes every long loop stop when the parent (the service worker) is
     * gone; see ImageChunker::stopWithParent(). chunk-index.php calls it
     * first, in every archive mode.
     *
     * @param int $pid The parent's id at the start; 0 turns the check off.
     *
     * @return void
     */
    public function stopWithParent(int $pid): void
    {
        $this->_parentPid = $pid;
    }

    /**
     * Request a stop at the next safe point in the deployment rebuild.
     *
     * @return void
     */
    public function stopDeployment(): void
    {
        $this->_deploymentStopped = true;
    }

    /** @var bool */
    private $_deploymentStopped = false;
    /**
     * Throws when the parent is gone, at a safe point of a loop.
     *
     * @return void
     *
     * @throws \RuntimeException with the code CAUSE_ABORT
     */
    private function _checkParent(): void
    {
        if ($this->_deploymentStopped) {
            throw new \RuntimeException(_('Archive deployment preparation canceled'), self::CAUSE_ABORT);
        }
        if (ImageChunker::parentChanged($this->_parentPid)) {
            throw new \RuntimeException(_('Archive stopped: the service is gone'), self::CAUSE_ABORT);
        }
    }
    /**
     * Whether a name is a per-server folder: "fog-" and at least one of
     * [A-Za-z0-9._-].
     *
     * @param string $serverDir The name.
     *
     * @return bool
     */
    public static function validServerDir(string $serverDir): bool
    {
        return 1 === preg_match('/^fog-[A-Za-z0-9._-]+$/D', $serverDir);
    }
    /**
     * The per-server folder name for a FOG_UUID: "fog-<ID>", where <ID> is
     * the UUID with every character outside [A-Za-z0-9._-] removed.
     *
     * @param string $uuid The FOG_UUID setting.
     *
     * @return string '' when nothing is left of the UUID
     */
    public static function serverDir(string $uuid): string
    {
        $id = self::cleanId($uuid);
        return '' === $id ? '' : 'fog-' . $id;
    }
    /**
     * Keeps only [A-Za-z0-9._-] of a trimmed text.
     *
     * @param string $text The text.
     *
     * @return string
     */
    public static function cleanId(string $text): string
    {
        return (string)preg_replace('/[^A-Za-z0-9._-]/', '', trim($text));
    }
    /**
     * The id of the machine this PHP runs on: the first non-empty of the
     * MACHINE_ID_FILES, cleaned.
     *
     * @return string '' when none gives an id
     */
    public static function localMachineId(): string
    {
        foreach (self::MACHINE_ID_FILES as $file) {
            $text = is_file($file) ? @file_get_contents($file, false, null, 0, 4096) : false;
            $id = false === $text ? '' : self::cleanId($text);
            if ('' !== $id) {
                return $id;
            }
        }
        return '';
    }
    /**
     * The id of a node machine, read over the SFTP session the capture
     * hand-off already holds: exists() then readFile() of each of the
     * MACHINE_ID_FILES, as localMachineId() does it locally. No remote
     * command runs.
     *
     * @param object $ssh An object with exists($path) and readFile($path).
     *
     * @return string '' when none gives an id
     */
    public static function remoteMachineId($ssh): string
    {
        foreach (self::MACHINE_ID_FILES as $file) {
            $id = $ssh->exists($file) ? self::cleanId((string)$ssh->readFile($file)) : '';
            if ('' !== $id) {
                return $id;
            }
        }
        return '';
    }
    /**
     * The owner line: "<FOG_UUID> <machine id> <hostname>".
     *
     * @param string $uuid      The FOG_UUID setting.
     * @param string $machineId The machine id.
     * @param string $hostname  The hostname, for display.
     *
     * @return string
     */
    public static function ownerLine(string $uuid, string $machineId, string $hostname): string
    {
        $one = function ($text) {
            return (string)preg_replace('/[^A-Za-z0-9._-]/', '', $text);
        };
        return $one($uuid) . ' ' . $machineId . ' ' . ('' === $one($hostname) ? '-' : $one($hostname)) . "\n";
    }
    /**
     * Who the owner text names, when it is not this machine.
     *
     * Only the node service on a machine sweeps a per-server folder. Two
     * sweepers with different keep lists, one per machine, would delete each
     * other's chunks, so a folder whose owner file names another machine is
     * left alone. Two FOG servers cloned from one database share a FOG_UUID
     * and so one folder; when they also share one node machine, that machine
     * has ONE sweeper, so the folder stays consistent. The other server's
     * pending folders have no row there: after ORPHAN_AGE they are kept and
     * logged, or go when they are a leftover (ImageVerify::_archiveOrphans()).
     * That costs the second server the feature, never the first server's
     * history.
     *
     * @param string $text      The owner file text ('' for no file).
     * @param bool   $exists    Whether the owner file exists.
     * @param string $machineId This node machine's id.
     *
     * @return string|null null when the folder is free or this machine's;
     *                     else the hostname from the file ('unknown' when it
     *                     cannot be read)
     */
    public static function claimOf(string $text, bool $exists, string $machineId): ?string
    {
        if (!$exists) {
            return null;
        }
        $parts = explode(' ', trim($text));
        if (3 !== count($parts) || '' === $parts[1]) {
            return 'unknown';
        }
        return $parts[1] === $machineId ? null : ('' === $parts[2] ? 'unknown' : $parts[2]);
    }
    /**
     * The claim on a per-server folder, read safely on this machine.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param string $machineId This node machine's id.
     *
     * @return string|null see claimOf()
     */
    public static function claimedBy(string $root, string $serverDir, string $machineId): ?string
    {
        $dir = (new self($root, $serverDir))->_dir([], false);
        if (!is_string($dir)) {
            return null;
        }
        // ownerExists() is the one test for the owner file's presence.
        if (!self::ownerExists($root, $serverDir)) {
            return null;
        }
        $fh = self::_openRegular($dir . '/' . self::OWNER);
        $text = null === $fh ? false : fread($fh, 4096);
        if (null !== $fh) {
            fclose($fh);
        }
        return self::claimOf(false === $text ? '' : $text, true, $machineId);
    }
    /**
     * The claim on a per-server folder on a node, read over the capture
     * hand-off's SFTP session. A folder nobody has claimed yet is free
     * (remoteUnclaimed()).
     *
     * @param object $ssh       An object with isGone($path),
     *                          sftp_lstat($path) and readFile($path).
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param string $machineId The node machine's id.
     *
     * @return string|null see claimOf()
     */
    public static function remoteClaimedBy($ssh, string $root, string $serverDir, string $machineId): ?string
    {
        if (self::remoteUnclaimed($ssh, $root, $serverDir)) {
            return null;
        }
        return self::claimOf((string)$ssh->readFile(self::_remoteOwner($root, $serverDir)), true, $machineId);
    }
    /**
     * The owner file of a per-server folder on a node.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return string
     */
    private static function _remoteOwner(string $root, string $serverDir): string
    {
        return sprintf('%s/%s/%s/%s', rtrim($root, '/'), ImageChunker::CHUNK_DIR, $serverDir, self::OWNER);
    }
    /**
     * Whether the owner file of a per-server folder is there, checked safely
     * on this machine (#2857): no part of the path a link, each a real
     * folder, the same path rules as claimedBy(). A link in the owner place
     * counts as there, as it does in claim().
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return bool
     */
    public static function ownerExists(string $root, string $serverDir): bool
    {
        $dir = (new self($root, $serverDir))->_dir([], false);
        if (!is_string($dir)) {
            return false;
        }
        clearstatcache();
        return is_link($dir . '/' . self::OWNER) || file_exists($dir . '/' . self::OWNER);
    }
    /**
     * Whether the owner file is a regular file with nothing in it (#3494):
     * what a crash or a full disk leaves, and it names no machine. Read with
     * lstat, so an owner that has text but cannot be read never counts.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return bool
     */
    public static function ownerEmpty(string $root, string $serverDir): bool
    {
        $dir = (new self($root, $serverDir))->_dir([], false);
        if (!is_string($dir)) {
            return false;
        }
        clearstatcache();
        $st = @lstat($dir . '/' . self::OWNER);
        return false !== $st && 0100000 === ($st['mode'] & 0170000) && 0 === $st['size'];
    }
    /**
     * Whether no machine has claimed a per-server folder on a node yet, over
     * the capture hand-off's SFTP session (#3494): no owner file, or an
     * empty one, which claim() replaces. The size is read, not the text:
     * readFile() also gives '' for a file it cannot read, and that file can
     * name another machine. A lookup that fails, such as on a dropped
     * session, counts as claimed (FOGSSH::isGone()).
     *
     * @param object $ssh       An object with isGone($path) and
     *                          sftp_lstat($path).
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return bool
     */
    public static function remoteUnclaimed($ssh, string $root, string $serverDir): bool
    {
        $owner = self::_remoteOwner($root, $serverDir);
        $st = @$ssh->sftp_lstat($owner);
        return is_array($st) ? 0 === (int)($st['size'] ?? 1) : $ssh->isGone($owner);
    }
    /**
     * When the owner file was last written, renamed or given to an account
     * (its ctime), read safely on this machine (#3494).
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return int|null null when there is no owner file
     */
    public static function ownerTime(string $root, string $serverDir): ?int
    {
        $dir = (new self($root, $serverDir))->_dir([], false);
        if (!is_string($dir)) {
            return null;
        }
        clearstatcache();
        $st = @lstat($dir . '/' . self::OWNER);
        return false === $st ? null : (int)$st['ctime'];
    }
    /**
     * Makes the per-server folder and its owner file when the owner file is
     * not there yet, or is an empty one a crash left. Only the node service
     * calls this, before the first ingest on a folder.
     *
     * @param string $uuid      The FOG_UUID setting.
     * @param string $machineId This node machine's id.
     * @param string $hostname  This node machine's hostname.
     *
     * @return bool False when the folder is claimed by another machine or
     *              cannot be written
     */
    public function claim(string $uuid, string $machineId, string $hostname): bool
    {
        $dir = $this->_dir([], true);
        if (!is_string($dir) || '' === $machineId) {
            $this->_fail(_('Archive path refused'), $this->_path([]));
            return false;
        }
        if (!self::ownerExists((string)$this->_realRoot, $this->_serverDir)
            || self::ownerEmpty((string)$this->_realRoot, $this->_serverDir)
        ) {
            try {
                $this->publishOwner(self::ownerLine($uuid, $machineId, $hostname));
            } catch (\RuntimeException $e) {
                $this->_errors++;
                $this->_log($e->getMessage());
                return false;
            }
        }
        // The one decision, made on the owner file as it stands now: another
        // machine can publish between any earlier look and the write in
        // publishOwner(), so only this read decides. Go on only when the
        // owner is ours.
        $other = self::claimedBy((string)$this->_realRoot, $this->_serverDir, $machineId);
        if (null !== $other) {
            $this->_fail(_('Archive folder claimed by another FOG server'), $other);
            return false;
        }
        return true;
    }
    /**
     * Publishes the owner file atomically and exclusively: the line goes to
     * a temp file, which is hard-linked to the owner name. link() fails when
     * the owner exists, so an owner another machine wrote is never replaced
     * (rename() would replace it). On storage without hard links the file is
     * renamed under a lock folder instead (_publishLocked()), and so is an
     * empty owner file replaced. The temp file is removed either way.
     * Public so a test can call it directly; claim() ignores the return
     * value and reads the owner back instead.
     *
     * @param string $text The owner line.
     *
     * @return bool True when this call published the owner; false when one
     *              was there already
     *
     * @throws \RuntimeException when the file cannot be written
     */
    public function publishOwner(string $text): bool
    {
        $dir = $this->_dir([], true);
        if (!is_string($dir)) {
            throw new \RuntimeException(_('Archive path refused') . ': ' . $this->_path([]));
        }
        $owner = $dir . '/' . self::OWNER;
        // Not the process ID alone: two machines can have the same one here.
        $tmp = $owner . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (is_link($tmp) || is_file($tmp)) {
            @unlink($tmp);
        }
        $out = @fopen($tmp, 'xb');
        if (!is_resource($out)) {
            throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $tmp);
        }
        try {
            self::_put($out, $text, $tmp);
            self::_close($out, $tmp);
            $out = null;
            $published = $this->linkFile($tmp, $owner);
            if (!$published
                && (!self::ownerExists((string)$this->_realRoot, $this->_serverDir)
                || self::ownerEmpty((string)$this->_realRoot, $this->_serverDir))
            ) {
                $published = $this->_publishLocked($tmp, $owner);
            }
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_link($tmp) || is_file($tmp)) {
                @unlink($tmp);
            }
        }
        self::_syncDir($dir);
        return $published;
    }
    /**
     * Makes a hard link. A test overrides it to act as storage that has none.
     *
     * @param string $from The file.
     * @param string $to   The new name.
     *
     * @return bool
     */
    protected function linkFile(string $from, string $to): bool
    {
        return @link($from, $to);
    }
    /**
     * Publishes the owner file on storage without hard links (#3494): some
     * CIFS and FUSE mounts, and vfat. rename() writes the whole file at once
     * but replaces an owner, so it runs under a lock folder: mkdir() makes a
     * folder for one caller only, on every file system. A lock older than
     * CLAIM_LOCK_AGE is what a crash left. Its age is counted against the
     * temp file, written just now on the same storage, so a clock difference
     * between this machine and the storage does not matter.
     *
     * An empty owner file of that age is replaced here too, on any storage: a
     * younger one can still be in the middle of a write, so the claim fails
     * and the next one tries again.
     *
     * An old lock is taken over by a rename to a name nobody else uses, then
     * a new mkdir(). A slow caller can move a lock that is no longer the old
     * one: it sees the age of what it moved and gives up. So that the holder
     * of that lock sees it too, each caller makes a folder with a random name
     * in its lock, and must be able to remove it just before the rename.
     *
     * @param string $tmp   The temp file, whole.
     * @param string $owner The owner file.
     *
     * @return bool True when this call published the owner; false when one
     *              was there already
     *
     * @throws \RuntimeException when another machine holds or took the lock,
     *                           an empty owner file is young, or the file
     *                           cannot be written
     */
    private function _publishLocked(string $tmp, string $owner): bool
    {
        $lock = $owner . '.lock';
        $isStale = static function (string $path) use ($tmp): bool {
            clearstatcache();
            return !is_link($path) && is_dir($path)
                && (int)@filemtime($tmp) - (int)@filemtime($path) > self::CLAIM_LOCK_AGE;
        };
        $locked = @mkdir($lock, 0755);
        $away = $lock . '.' . bin2hex(random_bytes(8));
        if (!$locked && $isStale($lock) && @rename($lock, $away)) {
            $locked = $isStale($away) && @mkdir($lock, 0755);
            foreach (self::_names($away) ?? [] as $name) {
                @rmdir($away . '/' . $name);
            }
            @rmdir($away);
        }
        $mark = $lock . '/' . bin2hex(random_bytes(8));
        if (!$locked || !@mkdir($mark, 0755)) {
            throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $owner);
        }
        try {
            $empty = self::ownerEmpty((string)$this->_realRoot, $this->_serverDir);
            if (!$empty && self::ownerExists((string)$this->_realRoot, $this->_serverDir)) {
                return false;
            }
            if (($empty && (int)@filemtime($tmp) - (int)@filemtime($owner) <= self::CLAIM_LOCK_AGE)
                || !@rmdir($mark)
                || !@rename($tmp, $owner)
            ) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $owner);
            }
            return true;
        } finally {
            // A lock with another machine's folder in it stays. One that it
            // made just now is still empty and can go: that machine then
            // cannot make its folder, fails, and tries again later.
            @rmdir($mark);
            @rmdir($lock);
        }
    }
    /**
     * How many errors this instance logged.
     *
     * @return int
     */
    public function errorCount(): int
    {
        return $this->_errors;
    }
    /**
     * Whether a pending path is one ingest() and sweep() take: below
     * .chunks/<server>/pending/, with no empty, "." or ".." part and no
     * control character.
     *
     * @param string $serverDir The per-server folder.
     * @param string $rel       The path, relative to the root.
     *
     * @return bool
     */
    public static function validPending(string $serverDir, string $rel): bool
    {
        if (!self::validServerDir($serverDir)) {
            return false;
        }
        $prefix = self::pendingPrefix($serverDir);
        if (0 !== strpos($rel, $prefix)
            || 1 === preg_match('/[\x00-\x1f\x7f]/', $rel)
        ) {
            return false;
        }
        foreach (explode('/', substr($rel, strlen($prefix))) as $part) {
            if ('' === $part || '.' === $part || '..' === $part) {
                return false;
            }
        }
        return true;
    }
    /**
     * The start of every pending path: ".chunks/<server>/pending/".
     *
     * @param string $serverDir The per-server folder.
     *
     * @return string
     */
    public static function pendingPrefix(string $serverDir): string
    {
        return ImageChunker::CHUNK_DIR . '/' . $serverDir . '/' . self::PENDING_DIR . '/';
    }
    /**
     * Whether the per-server folder holds any of archive, store or pending
     * (a link counts, so the sweep can remove it).
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return bool
     */
    public static function hasTree(string $root, string $serverDir): bool
    {
        if (!self::validServerDir($serverDir)) {
            return false;
        }
        $chunks = rtrim($root, '/') . '/' . ImageChunker::CHUNK_DIR;
        $base = $chunks . '/' . $serverDir;
        clearstatcache();
        if (is_link($chunks) || is_link($base) || !is_dir($base)) {
            return false;
        }
        foreach ([self::ARCHIVE_DIR, self::STORE_DIR, self::PENDING_DIR, self::RESTORE_DIR] as $dir) {
            if (is_link($base . '/' . $dir) || file_exists($base . '/' . $dir)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Whether the pending folder is there, a real folder. When it is not
     * (the storage is not mounted), a missing pending folder says nothing.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return bool
     */
    public static function pendingRootExists(string $root, string $serverDir): bool
    {
        return is_string((new self($root, $serverDir))->_dir([self::PENDING_DIR], false));
    }
    /**
     * Whether a pending folder is there: a valid path, a real folder, and no
     * part of it from .chunks down a link.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param string $rel       The pending path, relative to the root.
     *
     * @return bool
     */
    public static function pendingExists(string $root, string $serverDir, string $rel): bool
    {
        if (!self::validPending($serverDir, $rel)) {
            return false;
        }
        return is_string(
            (new self($root, $serverDir))->_dir(array_slice(explode('/', $rel), 2), false)
        );
    }
    /**
     * When a pending folder was moved there: its ctime (#3494).
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param string $rel       The pending path, relative to the root.
     *
     * @return int|null null when pendingExists() says no
     */
    public static function pendingTime(string $root, string $serverDir, string $rel): ?int
    {
        if (!self::pendingExists($root, $serverDir, $rel)) {
            return null;
        }
        clearstatcache();
        $st = @lstat($root . '/' . $rel);
        return false === $st ? null : (int)$st['ctime'];
    }
    /**
     * Whether anything is at the recipe folder of a generation: a folder, a
     * file or a link.
     *
     * @param string $root       The node's ftppath.
     * @param string $serverDir  The per-server folder.
     * @param int    $imageID    The image.
     * @param int    $generation The generation.
     *
     * @return bool
     */
    public static function recipeExists(string $root, string $serverDir, int $imageID, int $generation): bool
    {
        if (!self::validServerDir($serverDir)) {
            return false;
        }
        $path = sprintf(
            '%s/%s/%s/%s/%d/%d',
            rtrim($root, '/'),
            ImageChunker::CHUNK_DIR,
            $serverDir,
            self::ARCHIVE_DIR,
            $imageID,
            $generation
        );
        clearstatcache();
        return is_link($path) || file_exists($path);
    }
    /**
     * The entries of the pending folder, by name, with their ctime. A rename
     * keeps a folder's mtime but sets its ctime, so the ctime says when S1
     * moved it there.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param string $sub       A folder below the pending folder, "a/b"; ''
     *                          for the pending folder itself.
     *
     * @return array|null name => ctime; empty when there is no such folder,
     *                    null when it is there and cannot be read
     */
    public static function pendingEntries(string $root, string $serverDir, string $sub = ''): ?array
    {
        $dir = (new self($root, $serverDir))->_dir(
            array_merge([self::PENDING_DIR], '' === $sub ? [] : explode('/', $sub)),
            false
        );
        if (!is_string($dir)) {
            return [];
        }
        $names = self::_names($dir);
        if (null === $names) {
            return null;
        }
        $out = [];
        foreach ($names as $name) {
            $st = @lstat($dir . '/' . $name);
            // An entry that cannot be looked at reads as moved there just now.
            $out[$name] = false === $st ? PHP_INT_MAX : (int)$st['ctime'];
        }
        return $out;
    }
    /**
     * The .done of a generation, read safely: no part of its path from
     * .chunks down a link, opened without blocking, a regular file, at most
     * DONE_MAX bytes, and the shape ingest() writes.
     *
     * @param string $root       The node's ftppath.
     * @param string $serverDir  The per-server folder.
     * @param int    $imageID    The image.
     * @param int    $generation The generation.
     *
     * @return array|null ['bytes' => int, 'files' => [file => sha256]]; null
     *                    when there is none or it cannot be read
     */
    public static function readDone(string $root, string $serverDir, int $imageID, int $generation): ?array
    {
        $dir = (new self($root, $serverDir))->_dir(
            [self::ARCHIVE_DIR, (string)$imageID, (string)$generation],
            false
        );
        if (!is_string($dir)) {
            return null;
        }
        $fh = self::_openRegular($dir . '/' . self::DONE);
        if (null === $fh) {
            return null;
        }
        $text = fread($fh, self::DONE_MAX + 1);
        fclose($fh);
        if (!is_string($text) || strlen($text) > self::DONE_MAX) {
            return null;
        }
        $done = json_decode($text, true);
        if (!is_array($done)
            || !is_int($done['bytes'] ?? null)
            || $done['bytes'] < 0
            || !is_array($done['files'] ?? null)
        ) {
            return null;
        }
        return $done;
    }
    /**
     * The manifest an archive proves (#3525): each file of its .done, with
     * the size its recipe adds up to. The .done holds no sizes.
     *
     * @param string $root       The node's ftppath.
     * @param string $serverDir  The per-server folder.
     * @param int    $imageID    The image.
     * @param int    $generation The generation.
     * @param array  $done       What readDone() returned for it.
     *
     * @return array file => ['size' => int, 'sha256' => string]
     *
     * @throws \RuntimeException when a recipe is missing or cannot be read
     */
    public static function doneManifest(
        string $root,
        string $serverDir,
        int $imageID,
        int $generation,
        array $done
    ): array {
        $store = new self($root, $serverDir);
        $files = [];
        foreach ($done['files'] as $rel => $sha) {
            $rel = (string)$rel;
            if (!self::validRelPath($rel) || !is_string($sha) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $sha)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $rel);
            }
            $dirs = explode('/', $rel);
            $name = (string)array_pop($dirs);
            // Folder by folder, so no link is followed: the caller can be root.
            $dir = $store->_dir(
                array_merge([self::ARCHIVE_DIR, (string)$imageID, (string)$generation], $dirs),
                false
            );
            if (!is_string($dir)) {
                throw new \RuntimeException(_('Archive recipe is missing') . ': ' . $rel);
            }
            $size = 0;
            foreach (self::recipeChunks($dir . '/' . $name . '.idx') as $chunk) {
                $size += $chunk[1];
            }
            $files[$rel] = ['size' => $size, 'sha256' => $sha];
        }
        return $files;
    }

    /**
     * Copy one generation while the service owns the shared child slot.
     * Check the source against the recorded manifest before writing, publish
     * chunks before recipes, and check the complete published destination.
     * The source remains in place for archive readers and the later sweep.
     *
     * @param array $expected path => ['size' => int, 'sha256' => string]
     */
    public function copyGeneration(int $imageID, int $generation, array $expected, self $destination): void
    {
        $roots = $this->_assertMovePeer($destination);
        $parts = [self::ARCHIVE_DIR, (string)$imageID, (string)$generation];
        [$chunks, $recipes, $marker] = $this->_moveFiles($parts, $expected);
        $synced = [];
        foreach ($chunks as $sha => $length) {
            $this->_checkParent();
            $chunkParts = self::_chunkParts((string)$sha);
            $dir = $this->_dir($chunkParts, false);
            $path = $this->_path($chunkParts) . '/' . $sha;
            $file = is_string($dir) ? self::_openRegular($path) : null;
            if (null === $file) {
                throw new \RuntimeException(_('Archive store chunk is missing') . ': ' . $sha);
            }
            try {
                $destination->_storeChunk($file, $path, [0, $length, (string)$sha], $synced, true);
            } finally {
                fclose($file);
            }
        }
        foreach (array_keys($synced + $destination->_madeIn) as $dir) {
            self::_syncDir((string)$dir);
        }
        $written = [];
        foreach ($recipes as $name => $proof) {
            $this->_checkParent();
            $this->_copyMoveMetadata($destination, $parts, $name, $proof, $written);
        }
        foreach (array_keys($written + $destination->_madeIn) as $dir) {
            self::_syncDir((string)$dir);
        }
        $this->_checkParent();
        $this->_copyMoveMetadata($destination, $parts, self::DONE, $marker, $written);
        self::_syncDir($destination->_path($parts));
        $destination->_moveFiles($parts, $expected);
        if ($roots !== $this->_assertMovePeer($destination)) {
            throw new \RuntimeException(_('A storage pool changed during the move.'));
        }
    }

    /** Re-prove the authoritative generation before sweeping only its other recipe. */
    public function sweepMovedGeneration(int $imageID, int $generation, array $expected, self $other): bool
    {
        $roots = $this->_assertMovePeer($other);
        $this->verifyMovedGeneration($imageID, $generation, $expected);
        $this->_checkParent();
        if ($roots !== $this->_assertMovePeer($other)) {
            throw new \RuntimeException(_('A storage pool changed during the move.'));
        }
        return $other->sweep([], [], [], $imageID . '/' . $generation);
    }

    /** A full read from the resolved destination, before switching its binding. */
    public function verifyMovedGeneration(int $imageID, int $generation, array $expected): void
    {
        $this->_moveFiles([self::ARCHIVE_DIR, (string)$imageID, (string)$generation], $expected);
    }

    private function _assertMovePeer(self $other): array
    {
        if ($this->_serverDir !== $other->_serverDir || null === $this->_realRoot || null === $other->_realRoot) {
            throw new \RuntimeException(_('Archive path refused'));
        }
        return self::assertDistinctMoveRoots($this->_realRoot, $other->_realRoot);
    }

    /** Local proof used by the archive resolver and repeated inside the child. */
    public static function assertDistinctMoveRoots(string $first, string $second): array
    {
        clearstatcache();
        $one = @stat($first);
        $two = @stat($second);
        if (false === $one || false === $two || [$one['dev'], $one['ino']] === [$two['dev'], $two['ino']]
            || !is_file($first . '/.mntcheck') || !is_file($second . '/.mntcheck')
        ) {
            throw new \RuntimeException(_('The archive move needs two different mounted storage pools'));
        }
        return [[$one['dev'], $one['ino']], [$two['dev'], $two['ino']]];
    }

    /** Verify the recipes and reconstructed file hashes without rebuilding files. */
    private function _moveFiles(array $parts, array $expected): array
    {
        $imageID = (int)$parts[1];
        $generation = (int)$parts[2];
        if (null === $this->_realRoot || $imageID < 1 || $generation < 0 || !$expected) {
            throw new \RuntimeException(_('Nothing to check against'), self::CAUSE_OTHER);
        }
        $dir = $this->_dir($parts, false);
        if (!is_string($dir)) {
            throw new \RuntimeException(_('Archive recipe folder is missing or refused'), self::CAUSE_FILE);
        }
        $marker = self::_moveFile($dir . '/' . self::DONE);
        $done = self::readDone($this->_realRoot, $this->_serverDir, $imageID, $generation);
        if (null === $done || array_diff_key($done['files'], $expected)
            || array_diff_key($expected, $done['files'])
        ) {
            throw new \RuntimeException(_('Archive recipe folder is missing or refused'), self::CAUSE_FILE);
        }
        $found = [];
        self::_walk($dir, '', $found, true);
        $files = [];
        $chunks = [];
        foreach ($expected as $rel => $want) {
            if (!self::validRelPath((string)$rel) || !is_int($want['size'] ?? null) || $want['size'] < 0
                || !is_string($want['sha256'] ?? null) || ($done['files'][$rel] ?? null) !== $want['sha256']
                || !isset($found[$rel . '.idx'])
            ) {
                throw new \RuntimeException(_('Archive file does not match the expected one') . ': ' . $rel, self::CAUSE_FILE);
            }
            $idx = $found[$rel . '.idx'];
            $before = self::_moveFile($idx);
            $hash = hash_init('sha256');
            $size = 0;
            foreach (self::recipeChunks($idx) as [, $length, $sha]) {
                $this->_checkParent();
                if ($length < 1 || $length > ImageChunker::MAX_SIZE || $length > $want['size'] - $size) {
                    throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $rel, self::CAUSE_FILE);
                }
                hash_update($hash, $this->_readChunk($sha, $length));
                $size += $length;
                $chunks[$sha] = $length;
            }
            if ($size !== $want['size'] || hash_final($hash) !== $want['sha256'] || self::_moveFile($idx) !== $before) {
                throw new \RuntimeException(_('Archive file does not match the expected one') . ': ' . $rel, self::CAUSE_FILE);
            }
            $files[$rel . '.idx'] = $before;
        }
        $recipes = preg_grep('/\.idx$/D', array_keys($found));
        if (count($recipes) !== count($expected) || self::_moveFile($dir . '/' . self::DONE) !== $marker) {
            throw new \RuntimeException(_('Archive recipe folder changed'), self::CAUSE_FILE);
        }
        return [$chunks, $files, $marker];
    }

    /** Publish the bytes that were verified, under checked directories. */
    private function _copyMoveMetadata(self $destination, array $parts, string $relative, array $proof, array &$written): void
    {
        $dirs = explode('/', $relative);
        $name = (string)array_pop($dirs);
        $parts = array_merge($parts, $dirs);
        $sourceDir = $this->_dir($parts, false);
        $source = is_string($sourceDir) ? self::_openRegular($sourceDir . '/' . $name) : null;
        if (null === $source) {
            throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $relative);
        }
        try {
            $dir = $destination->_dir($parts, true);
            if (!is_string($dir)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $relative);
            }
            $target = $dir . '/' . $name;
            clearstatcache(true, $target);
            if (false !== @lstat($target) && self::_moveFile($target) === $proof) {
                return;
            }
            $destination->_writeFile($target, $source, $proof);
            $written[$dir] = true;
        } finally {
            fclose($source);
        }
    }

    /** Size and hash of a regular archive metadata file. */
    private static function _moveFile(string $path): array
    {
        $fh = self::_openRegular($path);
        if (null === $fh) {
            throw new \RuntimeException(_('Archive recipe cannot be read'), self::CAUSE_FILE);
        }
        try {
            $stat = fstat($fh);
            $hash = hash_init('sha256');
            $size = hash_update_stream($hash, $fh);
            if (false === $stat || !feof($fh) || $size !== (int)$stat['size']) {
                throw new \RuntimeException(_('Archive recipe cannot be read'), self::CAUSE_FILE);
            }
            return [$size, hash_final($hash)];
        } finally {
            fclose($fh);
        }
    }

    private static function _chunkParts(string $sha): array
    {
        return [self::STORE_DIR, substr($sha, 0, 2), substr($sha, 2, 2)];
    }
    /**
     * Ingests one pending generation: the chunks the store lacks, a recipe
     * per regular file, then .done, then the pending folder is deleted.
     *
     * Already done (.done exists): nothing is read or written, and the
     * pending folder stays for the sweep. On an error the partial recipe
     * folder is deleted and the pending folder stays; the store files
     * written stay, for a later sweep.
     *
     * @param string $pendingRel The pending folder, relative to the root.
     * @param int    $imageID    The image.
     * @param int    $generation The generation.
     *
     * @return bool True on success or when already done
     */
    public function ingest(string $pendingRel, int $imageID, int $generation): bool
    {
        if (null === $this->_realRoot || !self::validPending($this->_serverDir, $pendingRel)
            || $imageID < 1 || $generation < 0
        ) {
            $this->_fail(_('Archive path refused'), $pendingRel);
            return false;
        }
        $recipeParts = [self::ARCHIVE_DIR, (string)$imageID, (string)$generation];
        if (null !== self::readDone($this->_realRoot, $this->_serverDir, $imageID, $generation)) {
            return true;
        }
        $pending = $this->_dir(array_slice(explode('/', $pendingRel), 2), false);
        if (!is_string($pending)) {
            $this->_fail(_('Archive pending folder is missing or refused'), $pendingRel);
            return false;
        }
        // A recipe folder with no .done is what a crash left: start over.
        // Deleted through its checked parent, so no link is followed.
        $imageDir = $this->_dir([self::ARCHIVE_DIR, (string)$imageID], false);
        $recipeAbs = $this->_path($recipeParts);
        if (false === $imageDir || !$this->_deleteTree($recipeAbs)) {
            $this->_fail(_('Archive cannot delete the folder'), $recipeAbs);
            return false;
        }
        try {
            $files = [];
            clearstatcache();
            $folder = @lstat($pending);
            self::_walk($pending, '', $files);
            if (!$files) {
                // The capture hands over no empty folder, so the storage is
                // most likely not mounted (#3494).
                throw new \RuntimeException(_('Archive found no file in the folder') . ': ' . $pending);
            }
            ksort($files, SORT_STRING);
            $synced = [];
            $bytes = 0;
            $shas = [];
            foreach ($files as $rel => $abs) {
                // The service is gone: the catch below deletes the partial
                // recipe folder, and the pending folder stays for the next try.
                $this->_checkParent();
                list($shas[$rel], $added) = $this->_ingestFile(
                    $abs,
                    (string)$rel,
                    $recipeParts,
                    $synced
                );
                $bytes += $added;
            }
            $recipeDir = $this->_dir($recipeParts, true);
            if (!is_string($recipeDir)) {
                throw new \RuntimeException(_('Archive cannot create the folder') . ': ' . $recipeAbs);
            }
            // The folders written to, and the parents of the folders this
            // run made, so a new store or recipe folder survives a crash.
            foreach (array_keys($synced + $this->_madeIn) as $dir) {
                self::_syncDir((string)$dir);
            }
            // The same folder must still be there (#3494): the storage can go
            // away while it is read, and the .done lets the sweep delete it.
            clearstatcache();
            $now = @lstat($pending);
            if (false === $folder || false === $now
                || [$folder['dev'], $folder['ino']] !== [$now['dev'], $now['ino']]
            ) {
                throw new \RuntimeException(_('Archive cannot read the folder') . ': ' . $pending);
            }
            $this->_writeFile(
                $recipeDir . '/' . self::DONE,
                (string)json_encode(
                    ['bytes' => $bytes, 'files' => (object)$shas],
                    JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                )
            );
            self::_syncDir($recipeDir);
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            if (is_string($this->_dir([self::ARCHIVE_DIR, (string)$imageID], false))) {
                $this->_deleteTree($recipeAbs);
                // The image folder too, when this generation was all of it.
                @rmdir($this->_path([self::ARCHIVE_DIR, (string)$imageID]));
            }
            return false;
        }
        if (!$this->_deleteTree($pending)) {
            // .done is written, so the generation is archived; the next
            // sweep deletes the folder.
            $this->_fail(_('Archive cannot delete the folder'), $pending);
            return false;
        }
        return true;
    }
    /**
     * Deletes what the archive no longer needs, in this order: each recipe
     * folder not in $keep, each pending folder in $deletePending, then each
     * store file no remaining recipe lists. When any remaining recipe cannot
     * be read, no store file is deleted. A sweep with no error then writes
     * stats.json (S6): the chunk files left, their bytes, and the rebuilt
     * size of the kept generations. Logs the bytes freed.
     *
     * @param string[] $keep          "<imageID>/<generation>" of each recipe
     *                                folder to keep.
     * @param string[] $deletePending The pending folders to delete, relative
     *                                to the root.
     * @param string[] $deleteRestore The ids of the restores whose folder and
     *                                result file to delete (S3), and nothing
     *                                else of them.
     * @param string|null $only       An archive move may remove only this recipe.
     *
     * @return bool True when there was no error
     */
    public function sweep(array $keep, array $deletePending, array $deleteRestore = [], ?string $only = null): bool
    {
        if (null === $this->_realRoot) {
            $this->_fail(_('Archive path refused'), '');
            return false;
        }
        foreach (null === $only ? $keep : array_merge($keep, [$only]) as $one) {
            if (1 !== preg_match('/^[0-9]+\/[0-9]+$/D', (string)$one)) {
                $this->_fail(_('Archive path refused'), (string)$one);
                return false;
            }
        }
        foreach ($deletePending as $rel) {
            if (!self::validPending($this->_serverDir, (string)$rel)) {
                $this->_fail(_('Archive path refused'), (string)$rel);
                return false;
            }
        }
        foreach ($deleteRestore as $id) {
            if (1 !== preg_match('/^[0-9]+$/D', (string)$id)) {
                $this->_fail(_('Archive path refused'), (string)$id);
                return false;
            }
        }
        $keep = array_fill_keys(array_map('strval', $keep), true);
        $archive = $this->_dir([self::ARCHIVE_DIR], false);
        $store = $this->_dir([self::STORE_DIR], false);
        // A refused archive folder hides recipes: with none read, every
        // chunk would look unneeded. So nothing is deleted.
        if (false === $archive || false === $store) {
            $this->_fail(_('Archive path refused'), $this->_path([]));
            return false;
        }
        // Each delete is whole, so a stop between two leaves a consistent
        // tree: the next sweep finishes.
        try {
            if (null !== $archive) {
                $this->_dropRecipes($archive, $keep, $only);
            }
            foreach ($deletePending as $rel) {
                $this->_checkParent();
                $this->_dropPending((string)$rel);
            }
            $this->_dropRestores($deleteRestore);
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            return false;
        }
        if ($this->_errors > 0) {
            return false;
        }
        try {
            $recipes = [];
            if (null !== $archive) {
                self::_walk($archive, '', $recipes, true);
            }
            $recipes = array_filter(
                $recipes,
                function ($rel) {
                    return '.idx' === substr((string)$rel, -4);
                },
                ARRAY_FILTER_USE_KEY
            );
            ksort($recipes, SORT_STRING);
            // Every recipe is read whole before any store file is deleted.
            // The same read sums the rebuilt size of the kept generations
            // (S6): only kept recipes are left after _dropRecipes().
            $lines = 0;
            $logical = 0;
            foreach ($recipes as $idx) {
                $this->_checkParent();
                foreach (self::recipeChunks($idx) as $chunk) {
                    $lines++;
                    // Saturated, never a float, so _writeStats() gets an int.
                    $logical = $chunk[1] > PHP_INT_MAX - $logical ? PHP_INT_MAX : $logical + $chunk[1];
                }
            }
            $parts = 1;
            while ($parts < 256 && intdiv($lines, $parts) > self::SWEEP_SET_MAX) {
                $parts *= 2;
            }
            $freed = 0;
            // The chunk files the sweep keeps, and their bytes (S6).
            $kept = ['chunks' => 0, 'bytes' => 0];
            for ($part = 0; null !== $store && $part < $parts; $part++) {
                $needed = [];
                foreach ($recipes as $idx) {
                    $this->_checkParent();
                    foreach (self::recipeChunks($idx) as $chunk) {
                        if ((int)hexdec(substr($chunk[2], 0, 2)) % $parts === $part) {
                            $needed[(string)hex2bin($chunk[2])] = true;
                        }
                    }
                }
                $freed += $this->_dropChunks($store, $needed, $parts, $part, $kept);
            }
            // Only a whole sweep writes the statistics, so they never
            // describe half a walk.
            if (0 === $this->_errors) {
                $this->_writeStats($kept['chunks'], $kept['bytes'], $logical);
            }
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            return false;
        }
        $this->_log(sprintf(_('Archive sweep freed %d bytes'), $freed));
        return 0 === $this->_errors;
    }
    /**
     * Whether a path is one a restore may place an image folder at (S3): a
     * relative path with no empty, "." or ".." part, no leading "/", no
     * control character, and not starting with ".chunks". The path comes from
     * the database, so the child checks it again.
     *
     * @param string $rel The path, relative to the root.
     *
     * @return bool
     */
    public static function validNewPath(string $rel): bool
    {
        return self::validRelPath($rel) && 0 !== strpos($rel, ImageChunker::CHUNK_DIR)
            && !ImageChunker::isPoolAliasPath($rel);
    }
    /**
     * Whether a path is relative and plain: not empty, no leading "/", no
     * empty, "." or ".." part and no control character.
     *
     * @param string $rel The path.
     *
     * @return bool
     */
    public static function validRelPath(string $rel): bool
    {
        if ('' === $rel || '/' === $rel[0] || 1 === preg_match('/[\x00-\x1f\x7f]/', $rel)) {
            return false;
        }
        foreach (explode('/', $rel) as $part) {
            if ('' === $part || '.' === $part || '..' === $part) {
                return false;
            }
        }
        return true;
    }
    /**
     * The result file of a restore, read safely.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     * @param int    $irID      The restore.
     *
     * @return array|null ['ok' => bool, 'cause' => string, 'message' =>
     *                    string, 'placeTries' => int, 'placed' => array|
     *                    false|null]; null when there is none or it cannot
     *                    be read. 'placed' is path => ['size', 'sha256'] the
     *                    place child read at the new path, false when the
     *                    place failed, null when there is none or the list
     *                    is malformed (a bad path, size or sha256)
     */
    public static function readRestoreResult(string $root, string $serverDir, int $irID, ?int $poolID = null): ?array
    {
        $dir = (new self($root, $serverDir))->_dir([self::RESTORE_DIR], false);
        if (!is_string($dir)) {
            return null;
        }
        $fh = self::_openRegular($dir . '/' . $irID . '.result.json');
        if (null === $fh) {
            return null;
        }
        $text = fread($fh, self::DONE_MAX + 1);
        fclose($fh);
        $result = is_string($text) && strlen($text) <= self::DONE_MAX ? json_decode($text, true) : null;
        if (!is_array($result) || !is_bool($result['ok'] ?? null) || ($result['poolID'] ?? null) !== $poolID) {
            return null;
        }
        $placed = $result['placed'] ?? null;
        if (is_array($placed)) {
            foreach ($placed as $rel => $info) {
                if (!self::validRelPath((string)$rel)
                    || !is_array($info)
                    || !is_int($info['size'] ?? null) || $info['size'] < 0
                    || !is_string($info['sha256'] ?? null) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $info['sha256'])
                ) {
                    $placed = null;
                    break;
                }
            }
        } elseif (false !== $placed) {
            $placed = null;
        }
        return [
            'ok' => $result['ok'],
            'cause' => is_string($result['cause'] ?? null) ? $result['cause'] : '',
            'message' => is_string($result['message'] ?? null) ? $result['message'] : '',
            'placeTries' => is_int($result['placeTries'] ?? null) && $result['placeTries'] > 0 ? $result['placeTries'] : 0,
            'placed' => $placed
        ];
    }
    /**
     * The store statistics the last whole sweep wrote (S6), read safely: a
     * regular file of at most STATS_MAX bytes, never through a link.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return array|null ['chunks', 'bytes', 'logical', 'at'], each an int of
     *                    0 or more; null when there is none, or it cannot be
     *                    read, or a value is not such an int
     */
    public static function readStats(string $root, string $serverDir): ?array
    {
        $dir = (new self($root, $serverDir))->_dir([], false);
        if (!is_string($dir)) {
            return null;
        }
        $fh = self::_openRegular($dir . '/' . self::STATS);
        if (null === $fh) {
            return null;
        }
        $text = fread($fh, self::STATS_MAX + 1);
        fclose($fh);
        $stats = is_string($text) && strlen($text) <= self::STATS_MAX ? json_decode($text, true) : null;
        if (!is_array($stats)) {
            return null;
        }
        $out = [];
        foreach (['chunks', 'bytes', 'logical', 'at'] as $key) {
            if (!is_int($stats[$key] ?? null) || $stats[$key] < 0) {
                return null;
            }
            $out[$key] = $stats[$key];
        }
        return $out;
    }
    /**
     * The ids of the restores that have a folder or a result file.
     *
     * @param string $root      The node's ftppath.
     * @param string $serverDir The per-server folder.
     *
     * @return int[] sorted; empty when there is no restore folder
     */
    public static function restoreEntries(string $root, string $serverDir): array
    {
        $dir = (new self($root, $serverDir))->_dir([self::RESTORE_DIR], false);
        if (!is_string($dir)) {
            return [];
        }
        $ids = [];
        foreach (self::_names($dir) ?? [] as $name) {
            if (1 === preg_match(self::RESTORE_NAME, $name, $m)) {
                $ids[(int)$m[1]] = true;
            }
        }
        $ids = array_keys($ids);
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
    /**
     * Compares the list the place child wrote (readRestoreResult() 'placed')
     * with the expected files. It reads no file: the child hashed them. The
     * lists match when their paths are exactly the same, each sha256 is the
     * same and, when the expected entry has a size, that size is the same.
     *
     * @param array $placed   path => ['size' => int, 'sha256' => string]
     * @param array $expected path => ['size' => int|null, 'sha256' => string]
     *
     * @return array|null $placed when it matches; null when it does not
     */
    public static function placedMatches(array $placed, array $expected): ?array
    {
        if (count($expected) < 1) {
            return null;
        }
        $have = array_map('strval', array_keys($placed));
        $want = array_map('strval', array_keys($expected));
        sort($have, SORT_STRING);
        sort($want, SORT_STRING);
        if ($have !== $want) {
            return null;
        }
        foreach ($placed as $rel => $info) {
            $entry = $expected[$rel];
            if ($info['sha256'] !== $entry['sha256'] || (null !== $entry['size'] && $info['size'] !== $entry['size'])) {
                return null;
            }
        }
        return $placed;
    }
    /**
     * Rebuilds one generation into restore/<irID>/ from its recipes and the
     * store, and writes restore/<irID>.result.json (S3).
     *
     * Every chunk is checked against its sha256 and its length, then every
     * file against the expected list. The rebuilt set must equal the expected
     * set exactly: a recipe with no expected entry, or an expected entry with
     * no recipe, fails. Before any file is written, the rebuilt size the
     * recipes give, plus the margin of withMargin(), must fit in the free
     * space of the restore folder (S6); else it fails with the cause
     * `other`. On a failure the folder is deleted here and the result says
     * why. It never touches the place of the new image.
     *
     * @param int   $imageID    The source image.
     * @param int   $generation The generation.
     * @param int   $irID       The restore.
     * @param array $expected   path => ['size' => int|null, 'sha256' => string]
     *
     * @return bool True when the result file says ok
     */
    public function restore(int $imageID, int $generation, int $irID, array $expected, ?int $poolID = null): bool
    {
        if (null === $this->_realRoot || $imageID < 1 || $generation < 0 || $irID < 1) {
            $this->_fail(_('Archive path refused'), (string)$irID);
            return false;
        }
        $restoreDir = $this->_dir([self::RESTORE_DIR], true);
        if (!is_string($restoreDir)) {
            $this->_fail(_('Archive path refused'), $this->_path([self::RESTORE_DIR]));
            return false;
        }
        $temp = $restoreDir . '/' . $irID;
        $resultFile = $restoreDir . '/' . $irID . '.result.json';
        // A try that was cut off left a folder, and maybe a result: start
        // over. Deleted through the checked parent, so no link is followed.
        if (!$this->_deleteTree($temp) || !$this->_deleteTree($resultFile)) {
            $this->_fail(_('Archive cannot delete the folder'), $temp);
            return false;
        }
        $payload = ['ok' => true];
        try {
            $this->_rebuild($imageID, $generation, [self::RESTORE_DIR, (string)$irID], $expected);
        } catch (\RuntimeException $e) {
            $code = $e->getCode();
            $payload = [
                'ok' => false,
                'cause' => self::CAUSE_CHUNK === $code ? 'chunk' : (self::CAUSE_FILE === $code ? 'file' : 'other'),
                'message' => mb_substr((string)preg_replace('/[\x00-\x1f\x7f]/', '?', $e->getMessage()), 0, 255)
            ];
            // A failed delete is logged and counted by _dropOrFail().
            $this->_dropOrFail($temp);
            $this->_log($e->getMessage());
            // The service stopped: no result, so the next one says "interrupted".
            if (self::CAUSE_ABORT === $code) {
                $this->_errors++;
                return false;
            }
        }
        if (null !== $poolID) {
            $payload['poolID'] = $poolID;
        }
        try {
            $this->_writeFile(
                $resultFile,
                (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            );
            self::_syncDir($restoreDir);
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            return false;
        }
        return true === $payload['ok'];
    }
    /**
     * Rebuild a deployment source and publish it only after verification.
     *
     * The serving worker supplies the expected manifest. A retry must be
     * settled by that worker before starting a new build for a published ID.
     *
     * @param int   $imageID    The source image.
     * @param int   $generation The requested generation.
     * @param int   $sourceID   The internal deployment source ID.
     * @param array $expected   path => ['size' => int, 'sha256' => string]
     *
     * @return bool Whether the verified tree was published.
     */
    public function prepareDeployment(int $imageID, int $generation, int $sourceID, array $expected): bool
    {
        if (null === $this->_realRoot || $imageID < 1 || $generation < 0 || $sourceID < 1) {
            $this->_fail(_('Archive path refused'), (string)$sourceID);
            return false;
        }
        $parent = $this->_dir([self::DEPLOY_DIR], true);
        if (!is_string($parent)) {
            $this->_fail(_('Archive path refused'), $this->_path([self::DEPLOY_DIR]));
            return false;
        }
        $stageName = '.prepare-' . $sourceID;
        $stage = $parent . '/' . $stageName;
        $target = $parent . '/' . $sourceID;
        clearstatcache(true, $target);
        if (false !== @lstat($target) || !$this->_deleteTree($stage)) {
            $this->_fail(_('Archive path refused'), $target);
            return false;
        }
        try {
            foreach ($expected as $file) {
                if (!is_int($file['size'] ?? null) || $file['size'] < 0
                    || !is_string($file['sha256'] ?? null) || 1 !== preg_match('/^[0-9a-f]{64}$/D', $file['sha256'])
                ) {
                    throw new \RuntimeException(_('Nothing to check against'), self::CAUSE_FILE);
                }
            }
            $this->_rebuild($imageID, $generation, [self::DEPLOY_DIR, $stageName], $expected);
            $this->_checkParent();
            clearstatcache(true, $target);
            if (is_link($target) || file_exists($target) || !@rename($stage, $target)) {
                throw new \RuntimeException(_('Archive cannot publish the folder'), self::CAUSE_OTHER);
            }
            self::_syncDir($parent);
            return true;
        } catch (\RuntimeException $error) {
            $this->_dropOrFail($stage);
            $this->_errors++;
            $this->_log($error->getMessage());
            return false;
        }
    }

    /**
     * Remove only the two paths owned by a terminal deployment source.
     *
     * @phpstan-impure
     *
     * @param int $sourceID The source ID confirmed terminal by the worker.
     *
     * @return bool Whether the paths are absent.
     */
    public function dropDeployment(int $sourceID): bool
    {
        if ($sourceID < 1) {
            return false;
        }
        $parent = $this->_dir([self::DEPLOY_DIR], false);
        if (null === $parent) {
            return true;
        }
        if (!is_string($parent)) {
            $this->_fail(_('Archive path refused'), $this->_path([self::DEPLOY_DIR]));
            return false;
        }
        $stage = $this->_deleteTree($parent . '/.prepare-' . $sourceID);
        $published = $this->_deleteTree($parent . '/' . $sourceID);
        if (!$stage || !$published) {
            $this->_fail(_('Archive cannot delete the folder'), $parent . '/' . $sourceID);
            return false;
        }
        self::_syncDir($parent);
        return true;
    }

    /**
     * The deployment source IDs present in the owned archive's deploy directory.
     *
     * @return int[] The IDs of staged or published trees.
     */
    public static function deploymentDirectories(string $root, string $serverDir): array
    {
        $store = new self($root, $serverDir);
        $directory = $store->_dir([self::DEPLOY_DIR], false);
        if (!is_string($directory) || !is_readable($directory)) {
            return [];
        }
        $ids = [];
        foreach (new \FilesystemIterator($directory) as $entry) {
            if (1 === preg_match('/^(?:\.prepare-)?([1-9][0-9]*)$/D', $entry->getFilename(), $match)
                && (string)(int)$match[1] === $match[1]
            ) {
                $ids[(int)$match[1]] = (int)$match[1];
            }
        }
        return array_values($ids);
    }

    /**
     * Rebuild and verify files for Restore or a deployment.
     *
     * @param int   $imageID    The source image.
     * @param int   $generation The generation.
     * @param string[] $target  Store-relative destination components.
     * @param array $expected   path => ['size', 'sha256']
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    private function _rebuild(int $imageID, int $generation, array $target, array $expected): void
    {
        if (count($expected) < 1) {
            throw new \RuntimeException(_('Nothing to check against'), self::CAUSE_OTHER);
        }
        $recipeDir = $this->_dir([self::ARCHIVE_DIR, (string)$imageID, (string)$generation], false);
        if (!is_string($recipeDir)) {
            throw new \RuntimeException(_('Archive recipe folder is missing or refused'), self::CAUSE_FILE);
        }
        $found = [];
        self::_walk($recipeDir, '', $found, true);
        $recipes = [];
        foreach ($found as $rel => $abs) {
            if ('.idx' === substr((string)$rel, -4)) {
                $recipes[substr((string)$rel, 0, -4)] = $abs;
            }
        }
        // The rebuilt set equals the expected set exactly, before any byte
        // is written.
        $missing = array_diff_key($expected, $recipes);
        $extra = array_diff_key($recipes, $expected);
        if (count($missing) > 0 || count($extra) > 0) {
            throw new \RuntimeException(
                count($missing) > 0
                    ? _('Archive recipe is missing') . ': ' . (string)array_key_first($missing)
                    : _('Archive has a recipe that is not expected') . ': ' . (string)array_key_first($extra),
                self::CAUSE_FILE
            );
        }
        ksort($recipes, SORT_STRING);
        // S6: room for the rebuilt files, before any byte is written. The
        // size comes from the recipes, so a generation with no expected
        // sizes (ingest only) is checked too.
        $need = 0;
        foreach ($recipes as $idx) {
            try {
                foreach (self::recipeChunks($idx) as $chunk) {
                    $this->_checkParent();
                    // Saturated, never a float: see NEED_MAX.
                    $need = $chunk[1] > self::NEED_MAX - $need ? self::NEED_MAX : $need + $chunk[1];
                }
            } catch (\RuntimeException $e) {
                if (self::CAUSE_ABORT === $e->getCode()) {
                    throw $e;
                }
                // The same cause as an unreadable recipe in the write pass.
                throw new \RuntimeException($e->getMessage(), self::CAUSE_FILE);
            }
        }
        $this->_checkRoom($need, $target[0]);
        $touched = [];
        foreach ($recipes as $rel => $idx) {
            $rel = (string)$rel;
            $this->_checkParent();
            if (!self::validRelPath($rel)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $rel, self::CAUSE_FILE);
            }
            $dirs = explode('/', $rel);
            $name = (string)array_pop($dirs);
            $outDir = $this->_dir(array_merge($target, $dirs), true);
            if (!is_string($outDir)) {
                throw new \RuntimeException(_('Archive cannot create the folder') . ': ' . $rel, self::CAUSE_OTHER);
            }
            $out = @fopen($outDir . '/' . $name, 'xb');
            if (!is_resource($out)) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $rel, self::CAUSE_OTHER);
            }
            $ctx = hash_init('sha256');
            $size = 0;
            try {
                foreach (self::recipeChunks($idx) as $chunk) {
                    $this->_checkParent();
                    $bytes = $this->_readChunk($chunk[2], $chunk[1]);
                    // A write error (a full disk) is `other`, not `file`.
                    try {
                        self::_put($out, $bytes, $rel);
                    } catch (\RuntimeException $w) {
                        throw new \RuntimeException($w->getMessage(), self::CAUSE_WRITE, $w);
                    }
                    hash_update($ctx, $bytes);
                    $size += $chunk[1];
                }
                try {
                    self::_close($out, $rel);
                } catch (\RuntimeException $w) {
                    throw new \RuntimeException($w->getMessage(), self::CAUSE_WRITE, $w);
                }
                $out = null;
            } catch (\RuntimeException $e) {
                if (is_resource($out)) {
                    fclose($out);
                }
                if (in_array($e->getCode(), [self::CAUSE_CHUNK, self::CAUSE_ABORT, self::CAUSE_WRITE], true)) {
                    throw $e;
                }
                // An unreadable recipe leaves its file unproven.
                throw new \RuntimeException($e->getMessage(), self::CAUSE_FILE);
            }
            $touched[$outDir] = true;
            $want = $expected[$rel];
            if (hash_final($ctx) !== $want['sha256'] || (null !== $want['size'] && $size !== $want['size'])) {
                throw new \RuntimeException(_('Archive file does not match the expected one') . ': ' . $rel, self::CAUSE_FILE);
            }
        }
        foreach (array_keys($touched + $this->_madeIn) as $dir) {
            self::_syncDir((string)$dir);
        }
    }
    /**
     * A rebuilt size with the margin a restore keeps free (S6): 1 GiB, or 5%
     * of the size (rounded up) when that is more. The Generations tab shows
     * the same number, so the two cannot disagree.
     *
     * @param int $need The rebuilt size, in bytes.
     *
     * @return int
     */
    public static function withMargin(int $need): int
    {
        $need = min(max(0, $need), self::NEED_MAX);
        $five = intdiv($need, 20) + (0 === $need % 20 ? 0 : 1);
        return $need + max(self::MARGIN_MIN, $five);
    }
    /**
     * Refuses a rebuild that the free space of its destination cannot
     * hold, margin included (S6). The check is one moment in time: another
     * writer can use the space later, and a full disk then fails the write
     * as before.
     *
     * @param int $need The rebuilt size, in bytes.
     * @param string $namespace The rebuild's store directory.
     *
     * @return void
     *
     * @throws \RuntimeException with the cause "other"
     */
    private function _checkRoom(int $need, string $namespace): void
    {
        $free = @call_user_func(self::$freeSpace, $this->_path([$namespace]));
        if (!is_int($free) && !is_float($free)) {
            throw new \RuntimeException(
                _('The free space on the storage node could not be read'),
                self::CAUSE_OTHER
            );
        }
        $want = self::withMargin($need);
        if ($free < $want) {
            throw new \RuntimeException(
                sprintf(
                    self::DEPLOY_DIR === $namespace
                        ? _('Not enough free space on the storage node: the deployment needs %1$s, %2$s is free')
                        : _('Not enough free space on the storage node: the restore needs %1$s, %2$s is free'),
                    self::_formatBytes((float)$want),
                    self::_formatBytes((float)$free)
                ),
                self::CAUSE_OTHER
            );
        }
    }
    /**
     * A byte count for a message, in binary units: "1.50 GiB". This class
     * boots no FOG, so it cannot use FOGBase::formatByteSize().
     *
     * @param float $bytes The bytes.
     *
     * @return string
     */
    private static function _formatBytes(float $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'];
        $unit = 0;
        $bytes = max(0.0, $bytes);
        while ($bytes >= 1024 && $unit < count($units) - 1) {
            $bytes /= 1024;
            $unit++;
        }
        return sprintf('%.2f %s', $bytes, $units[$unit]);
    }
    /**
     * One chunk of the store, checked: there, a regular file of the recipe's
     * length, with the recipe's sha256.
     *
     * @param string $sha    The chunk's sha256, hex.
     * @param int    $length The length the recipe gives.
     *
     * @return string The bytes
     *
     * @throws \RuntimeException with the cause "chunk"
     */
    private function _readChunk(string $sha, int $length): string
    {
        $parts = self::_chunkParts($sha);
        $dir = $this->_storeDirs[$parts[1] . '/' . $parts[2]] ?? $this->_dir($parts, false);
        if (!is_string($dir)) {
            throw new \RuntimeException(_('Archive store chunk is missing') . ': ' . $sha, self::CAUSE_CHUNK);
        }
        $this->_storeDirs[$parts[1] . '/' . $parts[2]] = $dir;
        $fh = self::_openRegular($dir . '/' . $sha);
        if (null === $fh) {
            throw new \RuntimeException(_('Archive store chunk is missing') . ': ' . $sha, self::CAUSE_CHUNK);
        }
        $st = fstat($fh);
        $bytes = '';
        if (false !== $st && (int)$st['size'] === $length) {
            while (strlen($bytes) < $length) {
                $read = fread($fh, $length - strlen($bytes));
                if (false === $read || '' === $read) {
                    break;
                }
                $bytes .= $read;
            }
        }
        fclose($fh);
        if (strlen($bytes) !== $length || hash('sha256', $bytes) !== $sha) {
            throw new \RuntimeException(_('Archive store chunk is wrong') . ': ' . $sha, self::CAUSE_CHUNK);
        }
        return $bytes;
    }
    /**
     * Moves the rebuilt folder restore/<irID>/ to the place of the new image
     * (S3). It refuses a path that is not valid (validNewPath()), a result
     * that is not ok, and a place where anything exists, a link included. No
     * link is followed: each part of the path that exists must be a real
     * folder, and the missing parts are made. Then it hashes the placed
     * files and writes them as `placed` in the result file, so the service
     * only compares a list. A place that was cut off after the move resumes
     * without a move; placeTries in the result counts the starts. A failure
     * writes `placed` false and a message; a stop with the service writes
     * nothing new.
     *
     * @param int    $irID    The restore.
     * @param string $newPath The image folder, relative to the root.
     *
     * @return bool True when the folder is in place and its files are in the
     *              result
     */
    public function place(int $irID, string $newPath, ?int $poolID = null): bool
    {
        if (null === $this->_realRoot || $irID < 1 || !self::validNewPath($newPath)) {
            $this->_fail(_('Archive path refused'), $newPath);
            return false;
        }
        $result = self::readRestoreResult($this->_realRoot, $this->_serverDir, $irID, $poolID);
        $restoreDir = $this->_dir([self::RESTORE_DIR], false);
        if (null === $result || true !== $result['ok'] || !is_string($restoreDir)) {
            $this->_fail(_('Archive restore folder is missing or not rebuilt'), (string)$irID);
            return false;
        }
        $resultFile = $restoreDir . '/' . $irID . '.result.json';
        $payload = ['ok' => true, 'cause' => $result['cause'], 'message' => $result['message']];
        if (null !== $poolID) {
            $payload['poolID'] = $poolID;
        }
        // Each start counts. A place the service cut off three times is
        // failed, so a place that always dies cannot start for ever.
        if ($result['placeTries'] >= self::PLACE_TRIES) {
            // The same text as ImageVerify::_restoreStart() fails a row with.
            $tooOften = _('The place was interrupted too often');
            $this->_fail($tooOften, (string)$irID);
            $payload['message'] = $tooOften;
            $payload['placeTries'] = $result['placeTries'];
            return $this->_placeFailed($resultFile, $payload);
        }
        $payload['placeTries'] = $result['placeTries'] + 1;
        if (!$this->_writeResult($resultFile, $payload)) {
            return false;
        }
        try {
            $target = $this->_placeMove($irID, $newPath);
            $payload['placed'] = $this->_placeHash($target);
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            // The service is gone: no new result, so the next service
            // starts the place again and it resumes.
            if (self::CAUSE_ABORT === $e->getCode()) {
                return false;
            }
            $payload['message'] = mb_substr((string)preg_replace('/[\x00-\x1f\x7f]/', '?', $e->getMessage()), 0, 255);
            return $this->_placeFailed($resultFile, $payload);
        }
        return $this->_writeResult($resultFile, $payload);
    }
    /**
     * Writes the result of a place that failed: `placed` false and the
     * message in $payload.
     *
     * @param string $resultFile The result file.
     * @param array  $payload    The result so far.
     *
     * @return bool Always false: the place failed
     */
    private function _placeFailed(string $resultFile, array $payload): bool
    {
        $payload['placed'] = false;
        $this->_writeResult($resultFile, $payload);
        return false;
    }
    /**
     * Writes the result file: the rebuild's result plus placeTries and,
     * when it is known, placed.
     *
     * @param string $resultFile The result file.
     * @param array  $payload    The result.
     *
     * @return bool True when it is written
     */
    private function _writeResult(string $resultFile, array $payload): bool
    {
        try {
            $this->_writeFile(
                $resultFile,
                (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_FORCE_OBJECT)
            );
            self::_syncDir(dirname($resultFile));
        } catch (\RuntimeException $e) {
            $this->_errors++;
            $this->_log($e->getMessage());
            return false;
        }
        return true;
    }
    /**
     * Moves the rebuilt folder to the new path, or finds it already there: a
     * place that was cut off after the move has no restore/<irID>/ and a
     * real folder at the target. The target name is new by construction (the
     * request refuses an existing path), so that folder is this restore's.
     *
     * @param int    $irID    The restore.
     * @param string $newPath The image folder, relative to the root.
     *
     * @return string The folder at the new path
     *
     * @throws \RuntimeException
     */
    private function _placeMove(int $irID, string $newPath): string
    {
        $temp = $this->_dir([self::RESTORE_DIR, (string)$irID], false);
        if (false === $temp) {
            throw new \RuntimeException(_('Archive path refused') . ': ' . $newPath, self::CAUSE_FILE);
        }
        if (null === $temp) {
            // Resume: no link at any part, and the same real path.
            $target = $this->_placeTarget($newPath, false);
            clearstatcache();
            if (is_link($target) || !is_dir($target) || realpath($target) !== $target) {
                throw new \RuntimeException(
                    _('Archive restore folder is missing or not rebuilt') . ': ' . $irID,
                    self::CAUSE_FILE
                );
            }
            return $target;
        }
        $target = $this->_placeTarget($newPath, true);
        clearstatcache();
        if (is_link($target) || file_exists($target)) {
            throw new \RuntimeException(_('Archive place already exists') . ': ' . $newPath, self::CAUSE_FILE);
        }
        // The service is gone: the rebuilt folder stays.
        $this->_checkParent();
        if (!@rename($temp, $target)) {
            throw new \RuntimeException(_('Archive cannot move the folder') . ': ' . $newPath, self::CAUSE_OTHER);
        }
        self::_syncDir(dirname($target));
        self::_syncDir(dirname($temp));
        return $target;
    }
    /**
     * The path of the image folder, after each folder above it is checked:
     * not a link, a real folder. The missing ones are made when asked.
     *
     * @param string $newPath The image folder, relative to the root.
     * @param bool   $create  True to make a missing folder above it.
     *
     * @return string The image folder's path, which may not exist
     *
     * @throws \RuntimeException
     */
    private function _placeTarget(string $newPath, bool $create): string
    {
        $parts = explode('/', $newPath);
        $last = (string)array_pop($parts);
        $path = (string)$this->_realRoot;
        foreach ($parts as $part) {
            $path .= '/' . $part;
            clearstatcache();
            if (is_link($path)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $newPath, self::CAUSE_FILE);
            }
            if ($create && !file_exists($path) && !@mkdir($path, 0755) && !is_dir($path)) {
                throw new \RuntimeException(_('Archive cannot create the folder') . ': ' . $path, self::CAUSE_OTHER);
            }
            clearstatcache();
            if (is_link($path) || !is_dir($path) || realpath($path) !== $path) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $newPath, self::CAUSE_FILE);
            }
        }
        return $path . '/' . $last;
    }
    /**
     * Hashes every regular file below the placed folder, with no link
     * followed. The service compares this list with the expected one and
     * reads no file itself.
     *
     * @param string $target The folder at the new path.
     *
     * @return array path => ['size' => int, 'sha256' => string]
     *
     * @throws \RuntimeException
     */
    private function _placeHash(string $target): array
    {
        $files = [];
        self::_walk($target, '', $files, true);
        ksort($files, SORT_STRING);
        $placed = [];
        foreach ($files as $rel => $abs) {
            $rel = (string)$rel;
            $this->_checkParent();
            if (!self::validRelPath($rel)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $rel, self::CAUSE_FILE);
            }
            $fh = self::_openRegular($abs);
            if (null === $fh) {
                throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $rel, self::CAUSE_FILE);
            }
            $ctx = hash_init('sha256');
            $size = 0;
            try {
                while (!feof($fh)) {
                    $this->_checkParent();
                    $data = fread($fh, 1048576);
                    if (false === $data) {
                        throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $rel, self::CAUSE_FILE);
                    }
                    $size += strlen($data);
                    hash_update($ctx, $data);
                }
            } finally {
                fclose($fh);
            }
            $placed[$rel] = ['size' => $size, 'sha256' => hash_final($ctx)];
        }
        return $placed;
    }
    /**
     * Deletes restore/<id>/, restore/<id>.result.json and a crashed
     * restore/<id>.result.json.<pid>.tmp for each id.
     *
     * @param string[] $ids The restore ids.
     *
     * @return void
     */
    private function _dropRestores(array $ids): void
    {
        if (count($ids) < 1) {
            return;
        }
        $dir = $this->_dir([self::RESTORE_DIR], false);
        if (false === $dir) {
            $this->_fail(_('Archive path refused'), $this->_path([self::RESTORE_DIR]));
            return;
        }
        if (null === $dir) {
            return;
        }
        // The names of the restore folder, once: the folder, the result
        // file, and the temp file of a result write a crash cut off
        // (<id>.result.json.<pid>.tmp).
        $want = [];
        foreach ($ids as $id) {
            $want[(int)$id] = true;
        }
        foreach (self::_names($dir) ?? [] as $name) {
            $this->_checkParent();
            if (1 === preg_match(self::RESTORE_NAME, $name, $m)
                && isset($want[(int)$m[1]])
            ) {
                $this->_dropOrFail($dir . '/' . $name);
            }
        }
    }
    /**
     * The chunk lines of a recipe, streamed, after its header is checked.
     *
     * @param string $idx The recipe file.
     *
     * @return \Generator yields [offset, length, sha256hex]
     *
     * @throws \RuntimeException when the recipe cannot be read or parsed
     */
    public static function recipeChunks(string $idx): \Generator
    {
        $fh = self::_openRegular($idx);
        if (null === $fh) {
            throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $idx);
        }
        try {
            $line = fgets($fh, ImageChunker::HEADER_MAX);
            $header = is_string($line) && "\n" === substr($line, -1)
                ? json_decode($line, true) : null;
            if (!is_array($header)
                || ImageChunker::FORMAT !== ($header['format'] ?? null)
                || ImageChunker::params() !== ($header['params'] ?? null)
                || !is_int($header['size'] ?? null)
                || 1 !== preg_match('/^[0-9a-f]{64}$/D', (string)($header['sha256'] ?? ''))
            ) {
                throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $idx);
            }
            $next = 0;
            while (false !== ($line = fgets($fh, ImageChunker::LINE_MAX))) {
                $f = explode(' ', rtrim($line, "\n"));
                if ("\n" !== substr($line, -1)
                    || 3 !== count($f)
                    || !ctype_digit($f[0])
                    || !ctype_digit($f[1])
                    || (int)$f[0] !== $next
                    || 1 !== preg_match('/^[0-9a-f]{64}$/D', $f[2])
                ) {
                    throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $idx);
                }
                $next += (int)$f[1];
                yield [(int)$f[0], (int)$f[1], $f[2]];
            }
            if (!feof($fh) || $next !== $header['size']) {
                throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $idx);
            }
        } finally {
            fclose($fh);
        }
    }
    /**
     * Stores the chunks of one file the store lacks, and writes its recipe.
     *
     * @param string $abs         The file in the pending folder.
     * @param string $rel         The file, relative to the pending folder.
     * @param array  $recipeParts The recipe folder, below .chunks.
     * @param array  $synced      The folders written to, as keys; added to.
     *
     * @return array [the file's sha256, the bytes newly stored]
     *
     * @throws \RuntimeException on any error
     */
    private function _ingestFile(string $abs, string $rel, array $recipeParts, array &$synced): array
    {
        $src = self::_openRegular($abs);
        if (null === $src) {
            throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $abs);
        }
        $out = null;
        $tmp = '';
        try {
            $st = fstat($src);
            $size = false === $st ? -1 : (int)$st['size'];
            $dirs = explode('/', $rel);
            $name = (string)array_pop($dirs);
            $dir = $this->_dir(array_merge($recipeParts, $dirs), true);
            if (!is_string($dir)) {
                throw new \RuntimeException(_('Archive cannot create the folder') . ': ' . $rel);
            }
            $idx = $dir . '/' . $name . '.idx';
            $tmp = $idx . '.' . getmypid() . '.tmp';
            $out = @fopen($tmp, 'xb');
            if (!is_resource($out)) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $tmp);
            }
            $line = json_encode(
                [
                    'format' => ImageChunker::FORMAT,
                    'params' => ImageChunker::params(),
                    'file' => $rel,
                    'size' => $size,
                    'sha256' => ImageChunker::ZERO_SHA
                ],
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ) . "\n";
            // The sha256 is the last field; its zeros are overwritten in
            // place once the read ends, as ImageChunker::indexFile() does.
            $shaAt = strrpos($line, ImageChunker::ZERO_SHA);
            self::_put($out, $line, $tmp);
            // chunks() logs nothing: it throws on a read error.
            $chunker = new ImageChunker((string)$this->_realRoot);
            $chunker->stopWithParent($this->_parentPid);
            $chunks = $chunker->chunks($abs);
            $buffer = '';
            $total = 0;
            $added = 0;
            foreach ($chunks as $chunk) {
                $added += $this->_storeChunk($src, $abs, $chunk, $synced);
                $total += $chunk[1];
                $buffer .= $chunk[0] . ' ' . $chunk[1] . ' ' . $chunk[2] . "\n";
                if (strlen($buffer) >= ImageChunker::WRITE_BUFFER) {
                    self::_put($out, $buffer, $tmp);
                    $buffer = '';
                }
            }
            self::_put($out, $buffer, $tmp);
            $sha = (string)$chunks->getReturn();
            if ($total !== $size || false === $shaAt) {
                throw new \RuntimeException(_('Archive file changed during the read') . ': ' . $abs);
            }
            if (0 !== fseek($out, $shaAt)) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $tmp);
            }
            self::_put($out, $sha, $tmp);
            self::_close($out, $tmp);
            $out = null;
            if (!@rename($tmp, $idx)) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $idx);
            }
            $synced[$dir] = true;
            return [$sha, $added];
        } finally {
            fclose($src);
            if (is_resource($out)) {
                fclose($out);
            }
            if ('' !== $tmp && !is_link($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
    /**
     * Writes one chunk to the store unless it is there: its bytes are read
     * from the file at the chunk's offset and checked against its sha256.
     *
     * @param resource $src    The file, open.
     * @param string   $abs    The file's path, for the messages.
     * @param array    $chunk  [offset, length, sha256hex].
     * @param array    $synced The folders written to, as keys; added to.
     *
     * @return int The bytes written: 0 when the chunk was there
     *
     * @throws \RuntimeException on any error
     */
    private function _storeChunk($src, string $abs, array $chunk, array &$synced, bool $verifyExisting = false): int
    {
        list($offset, $length, $sha) = $chunk;
        $parts = [self::STORE_DIR, substr($sha, 0, 2), substr($sha, 2, 2)];
        $file = $this->_path($parts) . '/' . $sha;
        // The folder is checked first, so a linked folder is never looked
        // through for a chunk that is "already there". A checked folder is
        // remembered: the run is the only writer (one child per machine).
        $key = $parts[1] . '/' . $parts[2];
        $dir = $this->_storeDirs[$key] ?? $this->_dir($parts, false);
        if (false === $dir || is_link($file)) {
            throw new \RuntimeException(_('Archive path refused') . ': ' . $file);
        }
        if (is_string($dir)) {
            $this->_storeDirs[$key] = $dir;
            if (is_file($file)) {
                if (!$verifyExisting || self::_moveFile($file) === [$length, $sha]) {
                    return 0;
                }
            } elseif ($verifyExisting && false !== @lstat($file)) {
                throw new \RuntimeException(_('Archive path refused') . ': ' . $file);
            }
        }
        if (0 !== fseek($src, $offset)) {
            throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $abs);
        }
        $bytes = '';
        while (strlen($bytes) < $length) {
            $read = fread($src, $length - strlen($bytes));
            if (false === $read || '' === $read) {
                throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $abs);
            }
            $bytes .= $read;
        }
        if (hash('sha256', $bytes) !== $sha) {
            throw new \RuntimeException(_('Archive file changed during the read') . ': ' . $abs);
        }
        $dir = $this->_storeDirs[$key] ?? $this->_dir($parts, true);
        if (!is_string($dir)) {
            throw new \RuntimeException(_('Archive cannot create the folder') . ': ' . $file);
        }
        $this->_storeDirs[$key] = $dir;
        $this->_writeFile($file, $bytes);
        $synced[$dir] = true;
        return $length;
    }
    /**
     * Writes a file whole: a temp name in the same folder, fsync, rename.
     *
     * @param string $file The file.
     * @param string|resource $text The contents or a stream at the start of the file.
     * @param array|null $proof Size and SHA-256 when writing from a stream.
     *
     * @return void
     *
     * @throws \RuntimeException on any error
     */
    private function _writeFile(string $file, $text, ?array $proof = null): void
    {
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (is_link($tmp) || is_file($tmp)) {
            @unlink($tmp);
        }
        $out = @fopen($tmp, 'xb');
        if (!is_resource($out)) {
            throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $tmp);
        }
        try {
            if (is_resource($text)) {
                $hash = hash_init('sha256');
                $size = 0;
                while (!feof($text)) {
                    $this->_checkParent();
                    $bytes = fread($text, 65536);
                    if (false === $bytes || ('' === $bytes && !feof($text))) {
                        throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $file);
                    }
                    $size += strlen($bytes);
                    hash_update($hash, $bytes);
                    self::_put($out, $bytes, $tmp);
                }
                if ([$size, hash_final($hash)] !== $proof) {
                    throw new \RuntimeException(_('Archive recipe folder changed'));
                }
            } else {
                self::_put($out, $text, $tmp);
            }
            self::_close($out, $tmp);
            $out = null;
            if (!@rename($tmp, $file)) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $file);
            }
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (!is_link($tmp) && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }
    /**
     * Writes stats.json in the per-server folder (S6), atomically. A folder
     * that is not there has no store to describe: nothing is written.
     *
     * @param int $chunks  The chunk files the sweep kept.
     * @param int $bytes   Their bytes on disk.
     * @param int $logical The rebuilt size of every kept generation.
     *
     * @return void
     *
     * @throws \RuntimeException when the folder is refused or the file
     *                           cannot be written
     */
    private function _writeStats(int $chunks, int $bytes, int $logical): void
    {
        $dir = $this->_dir([], false);
        if (null === $dir) {
            return;
        }
        if (!is_string($dir)) {
            throw new \RuntimeException(_('Archive path refused') . ': ' . $this->_path([]));
        }
        $this->_writeFile(
            $dir . '/' . self::STATS,
            (string)json_encode(
                ['chunks' => $chunks, 'bytes' => $bytes, 'logical' => $logical, 'at' => time()]
            )
        );
    }
    /**
     * Writes all of a string.
     *
     * @param resource $fh   The stream.
     * @param string   $text The text.
     * @param string   $path The file, for the message.
     *
     * @return void
     *
     * @throws \RuntimeException when the write fails
     */
    private static function _put($fh, string $text, string $path): void
    {
        $length = strlen($text);
        for ($done = 0; $done < $length;) {
            $n = fwrite($fh, substr($text, $done));
            if (false === $n || 0 === $n) {
                throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $path);
            }
            $done += $n;
        }
    }
    /**
     * Flushes a written file to disk and closes it.
     *
     * @param resource $fh   The stream.
     * @param string   $path The file, for the message.
     *
     * @return void
     *
     * @throws \RuntimeException when the flush fails
     */
    private static function _close($fh, string $path): void
    {
        // fsync() is PHP 8.1+; before it, the flush to the kernel is all.
        if (!fflush($fh) || (function_exists('fsync') && !fsync($fh))) {
            fclose($fh);
            throw new \RuntimeException(_('Archive cannot write the file') . ': ' . $path);
        }
        fclose($fh);
    }
    /**
     * Flushes a folder's entries to disk, so a rename in it survives a
     * crash. Best effort: PHP before 8.1 has no fsync().
     *
     * @param string $dir The folder.
     *
     * @return void
     */
    private static function _syncDir(string $dir): void
    {
        if (!function_exists('fsync')) {
            return;
        }
        $fh = @fopen($dir, 'r');
        if (is_resource($fh)) {
            @fsync($fh);
            fclose($fh);
        }
    }
    /**
     * Deletes each folder below .chunks/archive that is not kept: a
     * "<imageID>/<generation>" not in $keep, and anything else there. An
     * image folder left empty is removed.
     *
     * @param string $archive The archive folder.
     * @param array  $keep    "<imageID>/<generation>" => true.
     * @param string|null $only The only recipe an archive move may remove.
     *
     * @return void
     */
    private function _dropRecipes(string $archive, array $keep, ?string $only): void
    {
        if (null !== $only) {
            [$image, $gen] = explode('/', $only, 2);
            $parent = $this->_dir([self::ARCHIVE_DIR, $image], false);
            if (false === $parent) {
                throw new \RuntimeException(_('Archive path refused'));
            }
            if (is_string($parent) && !isset($keep[$only])) {
                $this->_dropOrFail($parent . '/' . $gen);
                @rmdir($parent);
            }
            return;
        }
        foreach (self::_names($archive) ?? [] as $image) {
            $path = $archive . '/' . $image;
            clearstatcache();
            if (is_link($path) || !is_dir($path)) {
                $this->_dropOrFail($path);
                continue;
            }
            foreach (self::_names($path) ?? [] as $gen) {
                $this->_checkParent();
                if (!isset($keep[$image . '/' . $gen])) {
                    $this->_dropOrFail($path . '/' . $gen);
                }
            }
            @rmdir($path);
        }
    }
    /**
     * Deletes one pending folder (or a link in its place); one that is gone
     * already is fine.
     *
     * @param string $rel The pending folder, relative to the root.
     *
     * @return void
     */
    private function _dropPending(string $rel): void
    {
        $parts = array_slice(explode('/', $rel), 2);
        $name = (string)array_pop($parts);
        // Through its checked parent: a linked parent is never followed.
        $parent = $this->_dir($parts, false);
        if (false === $parent) {
            $this->_fail(_('Archive path refused'), $rel);
        } elseif (is_string($parent)) {
            $this->_dropOrFail($parent . '/' . $name);
        }
    }
    /**
     * Deletes every chunk file of one part of the store that is not needed,
     * and every .tmp: a write that a crash left (the archive and the chunk
     * index share one child, so no write is running).
     *
     * @param string $store  The store folder.
     * @param array  $needed Binary sha256 => true: the chunks of this part
     *                       that a recipe lists.
     * @param int    $parts  How many parts the store is split into.
     * @param int    $part   This part.
     * @param array  $kept   ['chunks' => int, 'bytes' => int]: each chunk
     *                       file kept is added (S6).
     *
     * @return int The bytes freed
     */
    private function _dropChunks(string $store, array $needed, int $parts, int $part, array &$kept): int
    {
        $freed = 0;
        foreach (self::_names($store) ?? [] as $a) {
            if (1 !== preg_match('/^[0-9a-f]{2}$/D', $a)
                || (int)hexdec($a) % $parts !== $part
            ) {
                continue;
            }
            $dirA = $store . '/' . $a;
            if (is_link($dirA) || !is_dir($dirA)) {
                continue;
            }
            foreach (self::_names($dirA) ?? [] as $b) {
                $dirB = $dirA . '/' . $b;
                if (is_link($dirB) || !is_dir($dirB)) {
                    continue;
                }
                foreach (self::_names($dirB) ?? [] as $name) {
                    $this->_checkParent();
                    $file = $dirB . '/' . $name;
                    clearstatcache();
                    if (is_link($file) || !is_file($file)) {
                        continue;
                    }
                    $chunk = 1 === preg_match('/^[0-9a-f]{64}$/D', $name);
                    if (($chunk && !isset($needed[(string)hex2bin($name)]))
                        || (!$chunk && '.tmp' === substr($name, -4))
                    ) {
                        $size = (int)@filesize($file);
                        if (@unlink($file)) {
                            $freed += $size;
                        } else {
                            $this->_fail(_('Archive cannot delete the file'), $file);
                        }
                    } elseif ($chunk) {
                        $kept['chunks']++;
                        $kept['bytes'] += (int)@filesize($file);
                    }
                }
                @rmdir($dirB);
            }
            @rmdir($dirA);
        }
        return $freed;
    }
    /**
     * Deletes a path, logging an error when it cannot.
     *
     * @param string $path The path.
     *
     * @return void
     */
    private function _dropOrFail(string $path): void
    {
        if (!$this->_deleteTree($path)) {
            $this->_fail(_('Archive cannot delete the folder'), $path);
        }
    }
    /**
     * Deletes a path and everything below it. A link is removed, never
     * followed. A path that is not there is a success.
     *
     * @param string $path The path.
     *
     * @return bool
     */
    private function _deleteTree(string $path): bool
    {
        clearstatcache();
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            return @unlink($path);
        }
        if (!file_exists($path)) {
            return true;
        }
        $ok = true;
        foreach (self::_names($path) ?? [] as $name) {
            $ok = $this->_deleteTree($path . '/' . $name) && $ok;
        }
        return @rmdir($path) && $ok;
    }
    /**
     * The regular files below a folder, links skipped and never followed.
     * Anything that cannot be looked at, or is no file, folder or link,
     * stops the walk: without it a copy would look whole and is not (#3494).
     *
     * @param string $dir     The folder.
     * @param string $rel     Its path below the walk's start; '' for it.
     * @param array  $files   relative path => absolute path; added to.
     * @param bool   $strict  True to throw on a link or a folder that cannot
     *                        be read (the sweep's recipes); false skips a
     *                        link (a pending folder).
     *
     * @return void
     *
     * @throws \RuntimeException when a folder or an entry cannot be read
     */
    private static function _walk(string $dir, string $rel, array &$files, bool $strict = false): void
    {
        $names = self::_names($dir);
        if (null === $names) {
            throw new \RuntimeException(_('Archive cannot read the folder') . ': ' . $dir);
        }
        foreach ($names as $name) {
            $path = $dir . '/' . $name;
            $sub = '' === $rel ? $name : $rel . '/' . $name;
            clearstatcache();
            $st = @lstat($path);
            if (false === $st) {
                throw new \RuntimeException(_('Archive cannot read the file') . ': ' . $path);
            }
            $type = $st['mode'] & 0170000;
            if (0120000 === $type) {
                // In the kept recipe folders a link can hide recipes (a
                // linked generation folder): the sweep stops, so no chunk
                // they list is deleted.
                if ($strict) {
                    throw new \RuntimeException(_('Archive recipe cannot be read') . ': ' . $path);
                }
                continue;
            }
            if (0040000 === $type) {
                self::_walk($path, $sub, $files, $strict);
            } elseif (0100000 === $type) {
                $files[$sub] = $path;
            } else {
                throw new \RuntimeException(_('Archive refuses a special file') . ': ' . $path);
            }
        }
    }
    /**
     * The names in a folder, sorted, without "." and "..".
     *
     * @param string $dir The folder.
     *
     * @return string[]|null null when it cannot be read
     */
    private static function _names(string $dir): ?array
    {
        $dh = @opendir($dir);
        if (false === $dh) {
            return null;
        }
        $names = [];
        while (false !== ($name = readdir($dh))) {
            if ('.' !== $name && '..' !== $name) {
                $names[] = (string)$name;
            }
        }
        closedir($dh);
        sort($names, SORT_STRING);
        return $names;
    }
    /**
     * The path of folders below <real root>/.chunks/<server>, unchecked.
     *
     * @param string[] $parts The folders below the per-server folder.
     *
     * @return string
     */
    private function _path(array $parts): string
    {
        return implode(
            '/',
            array_merge([$this->_realRoot ?? '', ImageChunker::CHUNK_DIR, $this->_serverDir], $parts)
        );
    }
    /**
     * A folder below <real root>/.chunks/<server>, checked part by part from
     * the root: no part a link, each a real folder. Creates the missing parts
     * when asked. Logs nothing: the caller says what failed, in one line.
     * Nothing outside the per-server folder is reached.
     *
     * @param string[] $parts  The folders below the per-server folder.
     * @param bool     $create True to create a missing folder.
     *
     * @return string|false|null The folder; null when a part is missing (and
     *                           not created); false when a part is refused
     *                           (a link, not a folder, a bad name) or
     *                           cannot be created
     */
    private function _dir(array $parts, bool $create)
    {
        if (null === $this->_realRoot) {
            return false;
        }
        $path = $this->_realRoot;
        foreach (array_merge([ImageChunker::CHUNK_DIR, $this->_serverDir], $parts) as $part) {
            if ('' === $part || '.' === $part || '..' === $part) {
                return false;
            }
            $path .= '/' . $part;
            clearstatcache();
            if (is_link($path)) {
                return false;
            }
            if (!file_exists($path)) {
                if (!$create) {
                    return null;
                }
                if (!@mkdir($path, 0755) && !is_dir($path)) {
                    return false;
                }
                $this->_madeIn[dirname($path)] = true;
                clearstatcache();
            }
            if (is_link($path) || !is_dir($path) || realpath($path) !== $path) {
                return false;
            }
        }
        return $path;
    }
    /**
     * Opens a file to read: not a link, opened without blocking (a FIFO
     * cannot hang the reader, which can be root), and a regular file.
     *
     * @param string $path The file.
     *
     * @return resource|null
     */
    private static function _openRegular(string $path)
    {
        clearstatcache();
        $before = @lstat($path);
        if (false === $before || 0100000 !== ($before['mode'] & 0170000)) {
            return null;
        }
        $fh = @fopen($path, 'rbn');
        if (!is_resource($fh)) {
            return null;
        }
        // fopen() follows a link: a link put in place after the lstat()
        // opens another file, which this refuses by its device and inode.
        $st = fstat($fh);
        if (false === $st || 0100000 !== ($st['mode'] & 0170000)
            || $st['dev'] !== $before['dev'] || $st['ino'] !== $before['ino']
        ) {
            fclose($fh);
            return null;
        }
        return $fh;
    }
    /**
     * Logs an error, which makes chunk-index.php exit non-zero.
     *
     * @param string $message The message.
     * @param string $path    The path; '' for none.
     *
     * @return void
     */
    private function _fail(string $message, string $path): void
    {
        $this->_errors++;
        $this->_log('' === $path ? $message : $message . ': ' . $path);
    }
    /**
     * Writes one log line, with no control character in it.
     *
     * @param string $line The line.
     *
     * @return void
     */
    private function _log(string $line): void
    {
        $line = (string)preg_replace('/[\x00-\x1f\x7f]/', '?', $line);
        fwrite(STDERR, $line . "\n");
    }
}
