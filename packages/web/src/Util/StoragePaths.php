<?php
/**
 * Node-local image storage paths (#3128).
 *
 * PHP version 7.4+
 *
 * @license https://opensource.org/licenses/GPL-3.0 GPLv3
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Boot\FosTlsPin;
use FOG\Items\Image;
use FOG\Items\StorageNode;

class StoragePaths extends FOGBase
{
    /**
     * The configured pool aliases on the local nodes, including disabled pools.
     *
     * @param int[] $nodeIDs The local storage node IDs.
     * @return string[] FTP paths that the archive worker can check for owned trees.
     */
    public static function ftpPathsForNodes(array $nodeIDs): array
    {
        if (!$nodeIDs) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($nodeIDs), '?'));
        $query = self::statement('SELECT snpFtpPath FROM storageNodePaths WHERE snpNodeID IN (' . $marks . ')', $nodeIDs);
        return array_map('strval', $query->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * Resolve storage for an image and a node the caller already selected.
     *
     * @return array{path: string, ftppath: string} Image root and FTP/SFTP alias.
     * @throws \RuntimeException If the assigned path cannot be used.
     */
    public static function resolve(Image $image, StorageNode $node): array
    {
        $row = self::selection((int)$image->get('id'), (int)$node->get('id'));
        if (!$row) {
            throw new \RuntimeException(_('Storage node does not exist'));
        }
        if (null !== $row['imageID']) {
            if ((int)$row['moving']) {
                throw new \RuntimeException(_('The image is being moved on this storage node'));
            }
            if ((int)$row['isExternal'] || !(int)$row['poolEnabled'] || '' === (string)$row['poolPath']) {
                throw new \RuntimeException(sprintf(
                    _('Assigned storage path %s is unavailable on this node'),
                    (string)($row['poolPath'] ?? $row['poolID'])
                ));
            }
            return ['path' => (string)$row['poolPath'], 'ftppath' => (string)$row['poolFtpPath']];
        }
        // External storage and nodes created before their installer registers
        // a pool keep the configured default path.
        $legacy = (int)$row['isExternal'] || null === $row['defaultPath'];
        $path = (string)($legacy ? $row['legacyPath'] : $row['defaultPath']);
        if ('' === $path || (!$legacy && !(int)$row['defaultEnabled'])) {
            throw new \RuntimeException(sprintf(_('Default storage path %s is unavailable'), $path));
        }
        return ['path' => $path, 'ftppath' => (string)($legacy ? $row['legacyFtpPath'] : $row['defaultFtpPath'])];
    }

    /**
     * Use a single database snapshot so a concurrent default change cannot
     * make an implicit assignment skip its newly inserted explicit row.
     *
     * @return array<string, mixed>|false
     */
    private static function selection(int $imageID, int $nodeID)
    {
        return self::statement(
            'SELECT n.ngmRootPath AS legacyPath, n.ngmFTPPath AS legacyFtpPath, n.ngmIsExternal AS isExternal, '
            . 'i.ionImageID AS imageID, i.ionMoving AS moving, i.ionPathID AS poolID, '
            . 'p.snpPath AS poolPath, p.snpFtpPath AS poolFtpPath, p.snpEnabled AS poolEnabled, '
            . 'd.snpPath AS defaultPath, d.snpFtpPath AS defaultFtpPath, d.snpEnabled AS defaultEnabled '
            . 'FROM nfsGroupMembers n '
            . 'LEFT JOIN imageOnNode i ON i.ionNodeID = n.ngmID AND i.ionImageID = ? '
            . 'LEFT JOIN storageNodePaths p ON p.snpID = i.ionPathID AND p.snpNodeID = n.ngmID '
            . 'LEFT JOIN storageNodePaths d ON d.snpNodeID = n.ngmID AND d.snpDefault = 1 '
            . 'WHERE n.ngmID = ?',
            [$imageID, $nodeID]
        )->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * Carry a legacy edit into the default pool while the caller holds the
     * node row lock. A separately selected default keeps its own paths.
     *
     * @param array{ngmRootPath: string, ngmFTPPath: string} $before
     * @param array{ngmRootPath: string, ngmFTPPath: string} $after
     */
    public static function syncLegacyDefault(int $nodeID, array $before, array $after): void
    {
        if ($before === $after) {
            return;
        }
        self::statement(
            'UPDATE storageNodePaths SET snpPath = ?, '
            . 'snpFtpPath = CASE WHEN BINARY snpFtpPath = BINARY ? THEN ? ELSE snpFtpPath END, '
            . 'snpFilesystemUUID = NULL '
            . 'WHERE snpNodeID = ? AND snpDefault = 1 AND BINARY snpPath = BINARY ? '
            . 'AND (BINARY snpPath <> BINARY ? OR (BINARY snpFtpPath = BINARY ? AND BINARY snpFtpPath <> BINARY ?))',
            [
                $after['ngmRootPath'], $before['ngmFTPPath'], $after['ngmFTPPath'], $nodeID,
                $before['ngmRootPath'], $after['ngmRootPath'], $before['ngmFTPPath'], $after['ngmFTPPath']
            ]
        );
    }

    /**
     * Filesystem UUID of the local path, or null when it has no usable UUID.
     */
    public static function filesystemUuid(string $path): ?string
    {
        if (DIRECTORY_SEPARATOR !== '/' || '' === $path || !is_dir($path) || !function_exists('exec')) {
            return null;
        }
        $lines = [];
        exec('findmnt -rn -o UUID --target ' . escapeshellarg($path) . ' 2>/dev/null', $lines, $status);
        return 0 === $status && 1 === count($lines) ? self::normalizeUuid(trim($lines[0])) : null;
    }

    /**
     * The node-local writer compares the filesystem backing the selected pool.
     * Legacy paths without a recorded UUID keep their existing behavior.
     */
    public static function assertFilesystem(string $path, ?string $expectedUuid): void
    {
        if (null !== $expectedUuid && self::filesystemUuid($path) !== $expectedUuid) {
            throw new \RuntimeException(sprintf(_('Filesystem UUID does not match storage path %s'), $path));
        }
    }

    /**
     * Record the main server's local defaults and preserve all other legacy
     * defaults until those nodes report their own UUID at installer update.
     */
    public static function backfillDefaults(): bool
    {
        $rows = self::statement(
            'SELECT ngmID, ngmHostname, ngmRootPath, ngmFTPPath, ngmIsExternal FROM nfsGroupMembers '
            . 'WHERE NOT EXISTS (SELECT 1 FROM storageNodePaths WHERE snpNodeID = ngmID AND snpDefault = 1)'
        )->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $node) {
            $uuid = !(int)$node['ngmIsExternal'] && FosTlsPin::isLocalAddress($node['ngmHostname'])
                ? self::filesystemUuid((string)$node['ngmRootPath'])
                : null;
            self::insertDefault($node, $uuid);
        }
        return true;
    }

    /**
     * Save the UUID reported by the existing authenticated installer request,
     * for the configured path on records at its address. Never overwrite an
     * already recorded UUID when a later installer run sees another disk.
     */
    public static function recordInstallerUuid(string $address, string $path, string $value): bool
    {
        $uuid = self::normalizeUuid($value);
        if (null === $uuid || '' === $path) {
            return false;
        }
        return (bool)self::$DB->transaction(static function () use ($address, $path, $uuid) {
            $nodes = self::statement(
                'SELECT ngmID, ngmRootPath, ngmFTPPath FROM nfsGroupMembers '
                . 'WHERE ngmHostname = ? AND ngmIsExternal = 0 ORDER BY ngmID FOR UPDATE',
                [$address]
            )->fetchAll(\PDO::FETCH_ASSOC);
            $changed = false;
            foreach ($nodes as $node) {
                if (rtrim((string)$node['ngmRootPath'], '/') !== rtrim($path, '/')) {
                    continue;
                }
                $default = self::statement(
                    'SELECT snpID, snpPath, snpFilesystemUUID FROM storageNodePaths WHERE snpNodeID = ? AND snpDefault = 1',
                    [(int)$node['ngmID']]
                )->fetch(\PDO::FETCH_ASSOC);
                if (!$default) {
                    self::insertDefault($node, $uuid);
                    $changed = true;
                } elseif (null === $default['snpFilesystemUUID']
                    && rtrim((string)$default['snpPath'], '/') === rtrim($path, '/')
                ) {
                    self::statement(
                        'UPDATE storageNodePaths SET snpFilesystemUUID = ? WHERE snpID = ?',
                        [$uuid, (int)$default['snpID']]
                    );
                    $changed = true;
                }
            }
            return $changed;
        });
    }

    /**
     * Add a native pool whose mounted filesystem UUID is already known.
     */
    public static function addPool(int $nodeID, string $path, string $uuid, int $minFree = 0): int
    {
        $uuid = self::normalizeUuid($uuid);
        $path = rtrim($path, '/');
        if (null === $uuid || $minFree < 0 || !preg_match('~^/(?:[^/\x00-\x1f]+/)*[^/\x00-\x1f]+$~D', $path)
            || array_intersect(['.', '..'], explode('/', $path))
        ) {
            throw new \InvalidArgumentException(_('A storage pool needs an absolute path, filesystem UUID and valid minimum free space'));
        }
        return (int)self::$DB->transaction(static function () use ($nodeID, $path, $uuid, $minFree) {
            $node = self::lockNativeNode($nodeID);
            if (FosTlsPin::isLocalAddress($node['ngmHostname']) && realpath($path) !== $path) {
                throw new \RuntimeException(sprintf(_('Storage path %s is missing or uses a symbolic link'), $path));
            }
            $rows = self::statement(
                'SELECT snpPath, snpFtpPath, snpDefault FROM storageNodePaths WHERE snpNodeID = ?',
                [$nodeID]
            )->fetchAll(\PDO::FETCH_ASSOC);
            $existing = [(string)$node['ngmRootPath'], (string)$node['ngmFTPPath']];
            $hasDefault = false;
            foreach ($rows as $row) {
                $existing[] = (string)$row['snpPath'];
                $existing[] = (string)$row['snpFtpPath'];
                $hasDefault = $hasDefault || null !== $row['snpDefault'];
            }
            foreach ($existing as $other) {
                $other = rtrim($other, '/');
                if ('' !== $other && (0 === strpos($path . '/', $other . '/') || 0 === strpos($other . '/', $path . '/'))) {
                    throw new \RuntimeException(sprintf(_('Storage path %s overlaps an existing pool'), $path));
                }
            }
            if (!$hasDefault) {
                self::insertDefault($node, null);
            }
            self::statement(
                'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpFilesystemUUID, snpMinFree) '
                . 'VALUES (?, ?, ?, ?, ?)',
                [$nodeID, $path, $path, $uuid, $minFree]
            );
            return (int)self::$DB->link()->lastInsertId();
        });
    }

    /**
     * Change the pool default, preserving the old effective placement of
     * each known copy without an explicit assignment on this node.
     * The legacy transport fields stay available to unconverted consumers.
     */
    public static function changeDefault(int $nodeID, int $pathID): void
    {
        self::$DB->transaction(static function () use ($nodeID, $pathID) {
            $node = self::lockNativeNode($nodeID);
            $target = self::statement(
                'SELECT snpID FROM storageNodePaths WHERE snpID = ? AND snpNodeID = ? AND snpEnabled = 1',
                [$pathID, $nodeID]
            )->fetchColumn();
            if (false === $target) {
                throw new \RuntimeException(_('The requested default storage pool is unavailable on this node'));
            }
            $old = self::statement(
                'SELECT snpID FROM storageNodePaths WHERE snpNodeID = ? AND snpDefault = 1',
                [$nodeID]
            )->fetchColumn();
            if (false === $old) {
                throw new \RuntimeException(_('The storage node has no default pool to preserve'));
            }
            if ((int)$old === $pathID) {
                return;
            }
            self::statement(
                'INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) '
                . 'SELECT copies.imageID, ?, ? FROM ('
                . 'SELECT igaImageID AS imageID FROM imageGroupAssoc WHERE igaStorageGroupID = ? '
                . 'UNION SELECT ivImageID FROM imageVerifications WHERE ivNodeID = ? '
                . 'UNION SELECT iaImageID FROM imageArchive WHERE iaNodeID = ?'
                . ') copies INNER JOIN images ON images.imageID = copies.imageID '
                . 'LEFT JOIN imageOnNode i ON i.ionImageID = copies.imageID AND i.ionNodeID = ? '
                . 'WHERE i.ionImageID IS NULL',
                [$nodeID, (int)$old, (int)$node['ngmGroupID'], $nodeID, $nodeID, $nodeID]
            );
            self::statement('UPDATE storageNodePaths SET snpDefault = NULL WHERE snpID = ?', [(int)$old]);
            self::statement('UPDATE storageNodePaths SET snpDefault = 1 WHERE snpID = ?', [$pathID]);
        });
    }

    /** @return array<string, mixed> */
    private static function lockNativeNode(int $nodeID): array
    {
        $node = self::statement(
            'SELECT ngmID, ngmGroupID, ngmRootPath, ngmFTPPath, ngmHostname, ngmIsExternal FROM nfsGroupMembers WHERE ngmID = ? FOR UPDATE',
            [$nodeID]
        )->fetch(\PDO::FETCH_ASSOC);
        if (!$node || (int)$node['ngmIsExternal']) {
            throw new \RuntimeException(_('Only native storage nodes can have multiple storage pools'));
        }
        return $node;
    }

    /** @param array<string, mixed> $node */
    private static function insertDefault(array $node, ?string $uuid): void
    {
        self::statement(
            'INSERT INTO storageNodePaths (snpNodeID, snpPath, snpFtpPath, snpDefault, snpFilesystemUUID) '
            . 'VALUES (?, ?, ?, 1, ?) ON DUPLICATE KEY UPDATE snpID = snpID',
            [(int)$node['ngmID'], (string)$node['ngmRootPath'], (string)$node['ngmFTPPath'], $uuid]
        );
    }

    private static function normalizeUuid(string $uuid): ?string
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,127}$/Di', $uuid) ? strtolower($uuid) : null;
    }

    /** @param list<int|string|null> $parameters */
    private static function statement(string $sql, array $parameters = []): \PDOStatement
    {
        $statement = self::$DB->link()->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}
