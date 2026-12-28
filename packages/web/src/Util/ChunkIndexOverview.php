<?php
/**
 * Read-only views of native chunk indexes for Storage Sync Overview.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;

class ChunkIndexOverview extends FOGBase implements BackgroundOperationProvider
{
    /**
     * Bound both manifest rows fetched and header reads per refresh.
     *
     * @var int
     */
    private const FILE_LIMIT = 512;

    /**
     * Whether the viewer may see an image's copies.
     *
     * @return bool
     */
    public static function allowed(): bool
    {
        return Authorization::can('syncpath.view')
            && Authorization::can('image.view')
            && Authorization::can('storagegroup.view')
            && Authorization::can('storagenode.view');
    }

    /**
     * Translated name of the operation.
     *
     * @return string
     */
    public static function label(): string
    {
        return _('Chunk Index Generation');
    }

    /**
     * Status labels for a recorded manifest and observed index headers.
     *
     * @return array
     */
    public static function states(): array
    {
        return [
            'indexed' => _('Index available'),
            'awaiting' => _('Awaiting index, activity unconfirmed'),
            'missing' => _('Index missing'),
            'outdated' => _('Index needs rebuild'),
            'disabled' => _('Indexing disabled'),
            'unknown' => _('Index state unknown'),
        ];
    }

    /**
     * Read authorized image copies and inspect bounded local index metadata.
     *
     * @return array|null Rows and truncation flag, or null on database failure.
     */
    public static function snapshot(): ?array
    {
        if (!self::allowed()) {
            return ['rows' => [], 'truncated' => false];
        }
        $limit = BackgroundOperationOverview::ROW_LIMIT;
        $copies = self::copies($limit + 1);
        if (null === $copies) {
            return null;
        }
        $visible = array_slice($copies, 0, $limit);
        [$chunkIndex, $imageVerify] = self::getSetting(['IMAGECHUNKINDEX', 'IMAGEVERIFYGLOBALENABLED']);
        $enabled = (int)$chunkIndex > 0 && (int)$imageVerify > 0;
        $addresses = $enabled && $visible && ImageChunker::isSupported()
            ? array_fill_keys(self::getIPAddress(), true)
            : [];
        $imageIDs = [];
        foreach ($visible as $copy) {
            if ((int)$copy['enabled'] && null !== $copy['root'] && isset($addresses[$copy['host']])) {
                $imageIDs[(int)$copy['iid']] = (int)$copy['iid'];
            }
        }
        $manifest = self::manifest($imageIDs);
        if (null === $manifest) {
            return null;
        }
        $rows = [];
        $remaining = self::FILE_LIMIT;
        $truncated = count($copies) > $limit || $manifest['truncated'];
        foreach ($visible as $copy) {
            $nodeEnabled = 1 === (int)$copy['enabled'];
            $files = $manifest['files'][(int)$copy['iid']][(int)$copy['generation']] ?? [];
            $state = 'unknown';
            if (!$enabled || !$nodeEnabled) {
                $state = 'disabled';
            } elseif (null === $copy['root']) {
                $state = $copy['refusal'];
            } elseif (isset($addresses[$copy['host']]) && $files) {
                if (count($files) > $remaining) {
                    $truncated = true;
                } else {
                    $remaining -= count($files);
                    $state = self::state($copy, $files);
                }
            }
            $rows[] = [
                'destination' => (string)$copy['node'],
                'group' => (string)$copy['storagegroup'],
                'image' => (string)$copy['image'],
                'targetGeneration' => (int)$copy['generation'],
                'status' => $state,
                'enabled' => $nodeEnabled,
            ];
        }
        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * Select only scoped copies. Storage credentials never enter the result.
     *
     * @param int $limit Maximum rows.
     *
     * @return array|null
     */
    private static function copies(int $limit): ?array
    {
        $objects = [
            'image' => '`images`.`imageID`',
            'storagegroup' => '`nfsGroups`.`ngID`',
            'storagenode' => '`nfsGroupMembers`.`ngmID`',
        ];
        $where = ['`images`.`imageEnabled` = 1'];
        foreach ($objects as $object => $column) {
            $scope = Authorization::scopedObjectWhere($object, $column);
            if (null !== $scope) {
                $where[] = '(' . $scope . ')';
            }
        }
        $rows = self::$DB->query(
            'SELECT `imageID` AS `iid`, `imageName` AS `image`, `imagePath` AS `path`, '
            . '`imageGeneration` AS `generation`, `ngName` AS `storagegroup`, '
            . '`ngmMemberName` AS `node`, `ngmHostname` AS `host`, '
            . '`ngmRootPath` AS `nodePath`, `ngmFTPPath` AS `nodeFtpPath`, `ngmIsExternal` AS `external`, '
            . '`ionImageID` AS `placed`, `ionMoving` AS `moving`, '
            . '`p`.`snpPath` AS `poolPath`, `p`.`snpFtpPath` AS `poolFtpPath`, `p`.`snpEnabled` AS `poolEnabled`, '
            . '`d`.`snpPath` AS `defaultPath`, `d`.`snpFtpPath` AS `defaultFtpPath`, `d`.`snpEnabled` AS `defaultEnabled`, '
            . '`ngmIsEnabled` AS `enabled`, '
            . '`ivGeneration` AS `verifiedGeneration`, `ivState` AS `verification` '
            . 'FROM `imageGroupAssoc` '
            . 'JOIN `images` ON `imageID` = `igaImageID` '
            . 'JOIN `nfsGroups` ON `ngID` = `igaStorageGroupID` '
            . 'JOIN `nfsGroupMembers` ON `ngmGroupID` = `ngID` '
            . 'LEFT JOIN `imageVerifications` ON `ivImageID` = `imageID` AND `ivNodeID` = `ngmID` '
            . 'LEFT JOIN `imageOnNode` ON `ionImageID` = `imageID` AND `ionNodeID` = `ngmID` '
            . 'LEFT JOIN `storageNodePaths` `p` ON `p`.`snpID` = `ionPathID` AND `p`.`snpNodeID` = `ngmID` '
            . 'LEFT JOIN `storageNodePaths` `d` ON `d`.`snpNodeID` = `ngmID` AND `d`.`snpDefault` = 1 '
            . 'WHERE ' . implode(' AND ', $where)
            . ' ORDER BY `imageName`, `imageID`, `ngID`, `ngmID` LIMIT ' . $limit
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        return array_map(static function (array $copy): array {
            return $copy + self::store($copy);
        }, is_array($rows) ? $rows : []);
    }

    /**
     * The store of a copy, or the state of one that has none now.
     *
     * The rules are those of StoragePaths::placement(), on the row of copies():
     * that method reads one image at a time. The root has the name that the
     * indexer uses (ImageVerify::imageWorkPlacement()): the path of a pool, and
     * the FTP path in the folder of the node itself.
     *
     * @param array $copy The row.
     *
     * @return array ['root' => string|null, 'refusal' => the state for null]
     */
    private static function store(array $copy): array
    {
        $external = 1 === (int)$copy['external'];
        if (null !== $copy['placed']) {
            if ((int)$copy['moving']) {
                return ['root' => null, 'refusal' => 'unknown'];
            }
            // A record for the node's own folder is no additional pool.
            $isOwn = StoragePaths::samePath((string)$copy['poolPath'], (string)$copy['nodePath'])
                && StoragePaths::samePath((string)$copy['poolFtpPath'], (string)$copy['nodeFtpPath']);
            if ($external && $isOwn) {
                return ['root' => (string)$copy['nodeFtpPath'], 'refusal' => ''];
            }
            $isUsable = !$external && (int)$copy['poolEnabled'] && '' !== (string)$copy['poolPath'];
            return ['root' => $isUsable ? $copy[$isOwn ? 'poolFtpPath' : 'poolPath'] : null, 'refusal' => 'disabled'];
        }
        if ($external || null === $copy['defaultPath']) {
            return ['root' => (string)$copy['nodeFtpPath'], 'refusal' => ''];
        }
        if (!(int)$copy['defaultEnabled'] || '' === $copy['defaultPath']) {
            return ['root' => null, 'refusal' => 'disabled'];
        }
        $isPool = rtrim($copy['defaultPath'], '/') !== rtrim((string)$copy['nodePath'], '/');
        return ['root' => $copy[$isPool ? 'defaultPath' : 'defaultFtpPath'], 'refusal' => ''];
    }

    /**
     * Read current manifest paths in one query. A cut manifest is discarded.
     *
     * @param int[] $imageIDs Authorized locally observed images.
     *
     * @return array|null
     */
    private static function manifest(array $imageIDs): ?array
    {
        $files = [];
        if (!$imageIDs) {
            return ['files' => $files, 'truncated' => false];
        }
        $rows = self::$DB->query(
            'SELECT `imfImageID`, `imfGeneration`, `imfPath` FROM `imageManifestFiles` '
            . 'JOIN `images` ON `imageID` = `imfImageID` AND `imageGeneration` = `imfGeneration` '
            . 'WHERE `imfImageID` IN (' . implode(',', $imageIDs) . ') '
            . 'ORDER BY `imfImageID`, `imfPath` LIMIT ' . (self::FILE_LIMIT + 1)
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $rows = is_array($rows) ? $rows : [];
        $extra = $rows[self::FILE_LIMIT] ?? null;
        foreach (array_slice($rows, 0, self::FILE_LIMIT) as $row) {
            $files[(int)$row['imfImageID']][(int)$row['imfGeneration']][] = (string)$row['imfPath'];
        }
        if (null !== $extra) {
            unset($files[(int)$extra['imfImageID']]);
        }
        return ['files' => $files, 'truncated' => null !== $extra];
    }

    /**
     * Summarize headers for one copy, without interpreting a daemon log.
     *
     * @param array    $copy  Authorized image and node metadata.
     * @param string[] $files The complete current manifest's paths.
     *
     * @return string
     */
    private static function state(array $copy, array $files): string
    {
        $chunker = new ImageChunker((string)$copy['root'], static function (string $message): void {
        });
        $seen = [];
        foreach ($files as $file) {
            $seen[$chunker->indexStatus((string)$copy['path'], $file)] = true;
        }
        if (isset($seen['outdated'])) {
            return 'outdated';
        }
        if (isset($seen['unknown'])) {
            return 'unknown';
        }
        if (isset($seen['missing'])) {
            return ImageIntegrity::VERIFIED === $copy['verification']
                && (int)$copy['verifiedGeneration'] === (int)$copy['generation']
                ? 'awaiting'
                : 'missing';
        }
        return 'indexed';
    }
}
