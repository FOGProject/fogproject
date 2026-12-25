<?php
/**
 * The sha256 cache of a storage node's own files.
 *
 * PHP version 7.4+
 *
 * @category FileHashCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Service;

use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Managers\FileHashManager;

/**
 * The sha256 cache of a storage node's own files (#2429).
 *
 * A replicator compares a file on the master with the same file on a target.
 * The image verification service compares every file of an image with its
 * manifest. Both need the sha256 of a whole file, and an image holds files of
 * many GiB. This class hashes a file once and keeps the result in the
 * fileHashes table, by node and absolute real path, with the size and the
 * mtime and ctime the file had at that time. It reads the file again only when
 * the size, the mtime or the ctime changes, or when the caller forces it.
 *
 * Each node's own service writes the rows of that node. Another node reads
 * them with lookup(), which does no I/O on the file.
 *
 * @category FileHashCache
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileHashCache
{
    /**
     * A file whose mtime is younger than this many seconds is still being
     * written, so it is not hashed.
     *
     * @var int
     */
    const YOUNG_SECONDS = 60;
    /**
     * The size of one read when the read rate is limited, in bytes.
     *
     * @var int
     */
    const CHUNK_BYTES = 4194304;
    /**
     * The clock of the throttle: a callable that returns seconds as a float.
     * Null uses microtime(true). Only a test sets it.
     *
     * @var callable|null
     */
    public static $clock = null;
    /**
     * The sleep of the throttle: a callable that takes microseconds. Null
     * uses usleep(). Only a test sets it, so it runs without real sleeping.
     *
     * @var callable|null
     */
    public static $sleeper = null;
    /**
     * The manager, made on first use.
     *
     * @var FileHashManager|null
     */
    private static $_manager = null;
    /**
     * The manager of the fileHashes table.
     *
     * @return FileHashManager
     */
    private static function _manager()
    {
        if (null === self::$_manager) {
            self::$_manager = new FileHashManager();
        }
        return self::$_manager;
    }
    /**
     * The one form of a path that a row is keyed by.
     *
     * The replicator builds a key from the node's ftppath text and a file
     * name, and the node's own service builds the same key from the same
     * text. The two must give the same bytes, so both pass the path through
     * here: a run of slashes becomes one, and a trailing slash goes.
     *
     * @param string $path The path text.
     *
     * @return string
     */
    public static function normalizePath($path)
    {
        $path = (string)preg_replace('#/{2,}#', '/', (string)$path);
        return '/' === $path ? $path : rtrim($path, '/');
    }
    /**
     * The key text of one file of an item on a node (#2429).
     *
     * The ONE place that builds it. The replicator looks a target's row up
     * by this text, and the node's own ImageVerify stores the row under the
     * same text, so the two cannot drift apart.
     *
     *  - an image: $base is the node's ftppath text, $item the image path,
     *    $rel the file below it;
     *  - a sync item: $base is the real path of the node's ftppath (the FTP
     *    server's own real path on the target, realpath() on the node), $item
     *    the sync item path, $rel the file below it;
     *  - a snapin: $base is the real path of the node's snapinpath, $item the
     *    snapin file name, $rel empty.
     *
     * @param string $base The node's base path.
     * @param string $item The item's path or file name below $base.
     * @param string $rel  The file below the item, or '' for the item itself.
     *
     * @return string The path text, normalized.
     */
    public static function remoteKey($base, $item, $rel = '')
    {
        return self::normalizePath(
            '/' . trim((string)$base, '/') . '/' . trim((string)$item, '/')
            . ('' === (string)$rel ? '' : '/' . $rel)
        );
    }
    /**
     * The stored hash of a file on a node, without touching the file.
     *
     * @param int    $nodeID The storage node (nfsGroupMembers.ngmID).
     * @param string $path   The path text on that node (see normalizePath()).
     *
     * @return array|null size, mtime, ctime, sha256; null when no row exists
     */
    public static function lookup($nodeID, $path)
    {
        return self::_manager()->forPath(
            (int)$nodeID,
            hash('sha256', self::normalizePath($path))
        );
    }
    /**
     * Drops the stored hash of a file on a node.
     *
     * The replicator calls this when it deletes a file on a target node, so
     * the row of the old copy never describes the copy that replaces it.
     *
     * @param int    $nodeID The storage node.
     * @param string $path   The path text on that node.
     * @param string $kind   image, syncpath or snapin: what the file is of.
     * @param int    $itemID That item.
     *
     * @return void
     */
    public static function forget($nodeID, $path, $kind = '', $itemID = 0)
    {
        self::_manager()->forget(
            (int)$nodeID,
            hash('sha256', self::normalizePath($path)),
            $kind,
            (int)$itemID
        );
    }
    /**
     * Stores the hash of one file of a node through the shared manager, which
     * holds the row back on a storage node until flush() (#2988).
     *
     * @param int    $nodeID The storage node.
     * @param string $key    The path text, remoteKey().
     * @param array  $stat   size, mtime, ctime, sha256.
     *
     * @return void
     */
    public static function store($nodeID, $key, array $stat)
    {
        $key = self::normalizePath($key);
        self::_manager()->store(
            (int)$nodeID,
            $key,
            hash('sha256', $key),
            (int)$stat['size'],
            (int)$stat['mtime'],
            (int)$stat['ctime'],
            (string)$stat['sha256']
        );
    }
    /**
     * Sends the hashes a storage node held back (#2988). A no-op elsewhere.
     *
     * @return void
     */
    public static function flush()
    {
        self::_manager()->flushStores();
    }
    /**
     * Drops the stored hashes of a path and everything below it on a node.
     *
     * FileDeleter calls this after it removes a file or an image directory.
     *
     * @param int    $nodeID The storage node.
     * @param string $path   The path text on that node.
     *
     * @return int The number of rows deleted.
     */
    public static function forgetUnder($nodeID, $path)
    {
        return self::_manager()->forgetUnder(
            (int)$nodeID,
            self::normalizePath($path)
        );
    }
    /**
     * The sha256 of a file on this machine, from the cache when it is current.
     *
     * Returns null for a path that is not a readable regular file, for a file
     * younger than YOUNG_SECONDS, and for a file that changed while it was
     * hashed. A null result is not stored.
     *
     * The row is keyed by $keyPath, not by $path. $keyPath is the text the
     * replicator builds for the same file (the node's ftppath joined with the
     * item path and the file), so the replicator finds the row. $path is the
     * real path the file is read from.
     *
     * A row is current only when the size, the mtime and the ctime all match.
     * A file replaced with the same size and mtime still changes its ctime.
     *
     * @param int         $nodeID  The storage node this machine is for.
     * @param string      $path    The absolute real path.
     * @param bool        $force   True to hash again even when the cache is
     *                             current.
     * @param string|null $keyPath The path text to key the row by; null keys
     *                             it by $path.
     * @param int         $readLimit The read rate in MiB per second for this
     *                             hash; 0 reads at full speed. Only an image
     *                             verification passes it
     *                             (IMAGEVERIFYREADLIMIT); the replicator's
     *                             whole-file compare passes nothing.
     *
     * @return array|null size, mtime, ctime, sha256
     */
    public static function hashFor(
        $nodeID,
        $path,
        $force = false,
        $keyPath = null,
        $readLimit = 0
    ) {
        $path = (string)$path;
        $key = null === $keyPath ? $path : (string)$keyPath;
        // The daemon is long-lived, and PHP caches stat() answers.
        clearstatcache(true, $path);
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $size = filesize($path);
        $mtime = filemtime($path);
        $ctime = filectime($path);
        if (false === $size || false === $mtime || false === $ctime) {
            return null;
        }
        if (time() - $mtime < self::YOUNG_SECONDS) {
            return null;
        }
        if (!$force) {
            $row = self::lookup($nodeID, $key);
            if (null !== $row
                && $row['size'] === $size
                && $row['mtime'] === $mtime
                && $row['ctime'] === $ctime
            ) {
                return $row;
            }
        }
        $sha256 = self::_hash($path, (int)$readLimit);
        if (false === $sha256) {
            return null;
        }
        // A file that changed while it was read has no hash worth keeping.
        clearstatcache(true, $path);
        if (filesize($path) !== $size
            || filemtime($path) !== $mtime
            || filectime($path) !== $ctime
        ) {
            return null;
        }
        // store() returns the datetime it wrote, so the caller sees the same
        // clock that fhHashedAt holds.
        $row = [
            (int)$nodeID,
            self::normalizePath($key),
            hash('sha256', self::normalizePath($key)),
            $size,
            $mtime,
            $ctime,
            $sha256
        ];
        try {
            $hashedAt = self::_manager()->store(...$row);
        } catch (\PDOException $e) {
            // The server can end the connection during a long read. Without
            // the row, the next pass reads the whole file again.
            if (!in_array((int)($e->errorInfo[1] ?? 0), [2006, 2013, 4031], true)) {
                throw $e;
            }
            PDODB::disconnect();
            DatabaseManager::getLink();
            $hashedAt = self::_manager()->store(...$row);
        }
        return [
            'size' => $size,
            'mtime' => $mtime,
            'ctime' => $ctime,
            'sha256' => $sha256,
            'hashedAt' => $hashedAt
        ];
    }
    /**
     * The sha256 of a whole file, at the configured read rate.
     *
     * With a limit of 0 this is hash_file(), as it always was. Above 0 the
     * file is read in CHUNK_BYTES pieces, and after each piece the call
     * sleeps until bytes / elapsed is at or below the limit. A limit on the
     * read rate of one file keeps a single very large file from reading the
     * disk at full speed, which a pause between files would not. One MiB is
     * 1048576 bytes.
     *
     * @param string $path  The absolute real path.
     * @param int    $limit MiB per second; 0 for no limit.
     *
     * @return string|false The hash, false when the file cannot be read.
     */
    private static function _hash($path, $limit)
    {
        if ($limit < 1) {
            // hash_file() streams the file, so a large image does not use
            // memory.
            return @hash_file('sha256', $path);
        }
        $fh = @fopen($path, 'rb');
        if (false === $fh) {
            return false;
        }
        $ctx = hash_init('sha256');
        $clock = self::$clock ?: 'microtime';
        $sleeper = self::$sleeper ?: 'usleep';
        $perSecond = $limit * 1048576;
        $start = $clock(true);
        $bytes = 0;
        while (!feof($fh)) {
            $chunk = fread($fh, self::CHUNK_BYTES);
            if (false === $chunk) {
                fclose($fh);
                return false;
            }
            hash_update($ctx, $chunk);
            $bytes += strlen($chunk);
            // The time the bytes read so far must have taken, less the time
            // that has passed, is how long to wait.
            $wait = $bytes / $perSecond - ($clock(true) - $start);
            if ($wait > 0) {
                $sleeper((int)ceil($wait * 1000000));
            }
        }
        fclose($fh);
        return hash_final($ctx);
    }
}
