<?php
/**
 * File hash manager class
 *
 * PHP version 7.4+
 *
 * @category FileHashManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * File hash manager class
 *
 * The one reader and writer of the fileHashes cache (schema step 519, #2429).
 * FileHashCache is its only caller.
 *
 * The write is an upsert on the unique key (fhNodeID, fhPathHash), and that is
 * intended: a row is a cache of the node's own file, so a new hash of the same
 * file replaces the old one.
 *
 * @category FileHashManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileHashManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'fileHashes';
    /**
     * The stored hash of one file on one node.
     *
     * @param int    $nodeID   The storage node (nfsGroupMembers.ngmID).
     * @param string $pathHash The sha256 of the absolute path.
     *
     * @return array|null size, mtime, ctime, sha256, hashedAt (the storage-zone
     *                    datetime the file was read); null when there is no row
     */
    public function forPath($nodeID, $pathHash)
    {
        $st = self::$DB->link()->prepare(
            'SELECT `fhSize`,`fhMtime`,`fhCtime`,`fhSha256`,`fhHashedAt`'
            . ' FROM `fileHashes`'
            . ' WHERE `fhNodeID` = ? AND `fhPathHash` = ?'
        );
        $st->execute([(int)$nodeID, (string)$pathHash]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'size' => (int)$row['fhSize'],
            'mtime' => (int)$row['fhMtime'],
            'ctime' => (int)$row['fhCtime'],
            'sha256' => (string)$row['fhSha256'],
            'hashedAt' => (string)$row['fhHashedAt'],
        ];
    }
    /**
     * Deletes the stored hash of one file on one node.
     *
     * @param int    $nodeID   The storage node.
     * @param string $pathHash The sha256 of the path text.
     *
     * @return void
     */
    public function forget($nodeID, $pathHash)
    {
        self::$DB->link()->prepare(
            'DELETE FROM `fileHashes` WHERE `fhNodeID` = ? AND `fhPathHash` = ?'
        )->execute([(int)$nodeID, (string)$pathHash]);
    }
    /**
     * Deletes the stored hashes of a path and of everything below it on one
     * node (#3007).
     *
     * A row matches when its path is the given path, or starts with the given
     * path and a slash, so /images/test never matches /images/test2/x. The
     * LIKE wildcards in the path are escaped, so a % or _ never widens it.
     * An empty path or / deletes nothing: it must never clear a node's cache.
     *
     * @param int    $nodeID The storage node.
     * @param string $path   The normalized path text.
     *
     * @return int The number of rows deleted; 0 on a database error, because
     *             the file is already gone and a stale row fails the size and
     *             mtime checks.
     */
    public function forgetUnder($nodeID, $path)
    {
        $path = (string)$path;
        if ('' === $path || '/' === $path) {
            return 0;
        }
        $like = strtr($path, ['!' => '!!', '%' => '!%', '_' => '!_']) . '/%';
        // Byte-exact on purpose. The table's collation ignores case and
        // accents, so a plain = or LIKE on fhPath would also take the rows of
        // /images/TEST, another image's folder. The path itself matches on
        // fhPathHash (sha256 of the exact text, as the writers store it); the
        // folder below it matches as bytes.
        try {
            $st = self::$DB->link()->prepare(
                'DELETE FROM `fileHashes` WHERE `fhNodeID` = ?'
                . ' AND (`fhPathHash` = ?'
                . " OR CAST(`fhPath` AS BINARY) LIKE CAST(? AS BINARY) ESCAPE '!')"
            );
            $st->execute([(int)$nodeID, hash('sha256', $path), $like]);
            return (int)$st->rowCount();
        } catch (\Throwable $e) {
            return 0;
        }
    }
    /**
     * Stores the hash of one file, replacing the row of the same node and path.
     *
     * @param int    $nodeID   The storage node.
     * @param string $path     The normalized path text (not the real path).
     * @param string $pathHash The sha256 of $path.
     * @param int    $size     The size when hashed.
     * @param int    $mtime    The mtime when hashed.
     * @param int    $ctime    The ctime when hashed.
     * @param string $sha256   The hash of the content.
     * @param string $now      The storage-zone datetime; only a test passes it
     *
     * @return string The storage-zone datetime written to fhHashedAt, so the
     *                caller reports the same clock the row holds.
     */
    public function store(
        $nodeID,
        $path,
        $pathHash,
        $size,
        $mtime,
        $ctime,
        $sha256,
        $now = null
    ) {
        $now = null === $now ? self::storageNow() : (string)$now;
        self::$DB->link()->prepare(
            'INSERT INTO `fileHashes` (`fhNodeID`,`fhPath`,`fhPathHash`,'
            . '`fhSize`,`fhMtime`,`fhCtime`,`fhSha256`,`fhHashedAt`)'
            . ' VALUES (?,?,?,?,?,?,?,?)'
            . ' ON DUPLICATE KEY UPDATE `fhPath` = VALUES(`fhPath`),'
            . '`fhSize` = VALUES(`fhSize`),`fhMtime` = VALUES(`fhMtime`),'
            . '`fhCtime` = VALUES(`fhCtime`),'
            . '`fhSha256` = VALUES(`fhSha256`),'
            . '`fhHashedAt` = VALUES(`fhHashedAt`)'
        )->execute(
            [
                (int)$nodeID,
                (string)$path,
                (string)$pathHash,
                (int)$size,
                (int)$mtime,
                (int)$ctime,
                (string)$sha256,
                $now,
            ]
        );
        return $now;
    }
}
