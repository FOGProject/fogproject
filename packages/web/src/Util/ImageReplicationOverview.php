<?php
/**
 * Read-only projection of storage-node image replication.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Image;
use FOG\Managers\ImageCopyWaitManager;
use FOG\Managers\ImageVerificationManager;

class ImageReplicationOverview extends FOGBase implements BackgroundOperationProvider
{
    public static function allowed(): bool
    {
        return ImageVerificationOverview::allowed();
    }

    public static function label(): string
    {
        return _('Storage Node Image Replication');
    }

    public static function states(): array
    {
        return [
            'unknown' => _('Replication unconfirmed'),
            'refused' => _('Waiting to copy'),
            'pulling' => _('Pull recorded, activity unconfirmed'),
            'verified' => _('Copy verification recorded'),
        ];
    }

    public static function snapshot(): ?array
    {
        if (!self::allowed()) {
            return ['rows' => [], 'truncated' => false];
        }
        $where = [
            '`images`.`imageEnabled` = 1',
            '`images`.`imageReplicate` = 1',
            '`target`.`ngmIsEnabled` = 1',
            '(`target`.`ngmIsMasterNode` <> 1 OR `target`.`ngmGroupID` <> `sourceGroup`.`ngID`)',
        ];
        foreach ([
            ['image', '`images`.`imageID`'],
            ['storagegroup', '`targetGroup`.`ngID`'],
            ['storagenode', '`target`.`ngmID`'],
            ['storagegroup', '`senderGroup`.`ngID`'],
            ['storagenode', '`sender`.`ngmID`'],
        ] as list($object, $column)) {
            $scope = Authorization::scopedObjectWhere($object, $column);
            if (null !== $scope) {
                $where[] = '(' . $scope . ')';
            }
        }
        $limit = BackgroundOperationOverview::ROW_LIMIT;
        $rows = self::$DB->query(
            'SELECT `images`.`imageName` AS image, `images`.`imageGeneration` AS imageGeneration, '
            . '`target`.`ngmMemberName` AS destination, `targetGroup`.`ngName` AS targetGroup, '
            . '`sender`.`ngmMemberName` AS configuredSource, '
            . '`pool`.`snpID` AS poolID, `pool`.`snpEnabled` AS poolEnabled, '
            . '`pool`.`snpPath` AS poolPath, `target`.`ngmIsExternal` AS isExternal, `assignment`.`ionMoving` AS moving, '
            . '`v`.`ivGeneration` AS gen, `v`.`ivState` AS state, `v`.`ivReadAt` AS readat, '
            . '`v`.`ivLastAttempt` AS attempt, `v`.`ivMessage` AS reason, '
            . '`v`.`ivFailures` = :refused AS isRefusal, '
            . '`images`.`imagePath` AS imagePath, `w`.`icwReason` AS refusal, `w`.`icwLastReport` AS refusedAt '
            . 'FROM `images` '
            . 'JOIN `imageGroupAssoc` `placement` ON `placement`.`igaImageID` = `images`.`imageID` '
            . 'JOIN `nfsGroups` `targetGroup` ON `targetGroup`.`ngID` = `placement`.`igaStorageGroupID` '
            . 'JOIN `nfsGroupMembers` `target` ON `target`.`ngmGroupID` = `targetGroup`.`ngID` '
            . 'JOIN `nfsGroups` `sourceGroup` ON `sourceGroup`.`ngID` = '
            . ImageSource::sourceGroupSubquery('`images`.`imageID`') . ' '
            . 'JOIN `nfsGroups` `senderGroup` ON `senderGroup`.`ngID` = '
            . 'IF(`target`.`ngmIsMasterNode` = 1, `sourceGroup`.`ngID`, `targetGroup`.`ngID`) '
            . 'LEFT JOIN (SELECT `ngmGroupID`, MIN(`ngmID`) AS nodeID FROM `nfsGroupMembers` '
            . 'WHERE `ngmIsMasterNode` = 1 AND `ngmIsEnabled` = 1 GROUP BY `ngmGroupID` HAVING COUNT(*) = 1) `masters` '
            . 'ON `masters`.`ngmGroupID` = `senderGroup`.`ngID` '
            . 'LEFT JOIN `nfsGroupMembers` `sender` ON `sender`.`ngmID` = `masters`.nodeID '
            . 'LEFT JOIN `imageOnNode` `assignment` ON `assignment`.`ionImageID` = `images`.`imageID` '
            . 'AND `assignment`.`ionNodeID` = `target`.`ngmID` '
            . 'LEFT JOIN `storageNodePaths` `pool` ON `pool`.`snpNodeID` = `target`.`ngmID` '
            . 'AND IF(`assignment`.`ionImageID` IS NOT NULL, `pool`.`snpID` = `assignment`.`ionPathID`, '
            . '`target`.`ngmIsExternal` = 0 AND `pool`.`snpDefault` = 1) '
            . 'LEFT JOIN `imageVerifications` `v` ON `v`.`ivImageID` = `images`.`imageID` '
            . 'AND `v`.`ivNodeID` = `target`.`ngmID` '
            // The refusal of a copy whose row keeps the problems of a check
            // (#4338), as in ImageCopyWaitManager::forImage().
            . 'LEFT JOIN `imageCopyWaits` `w` ON `w`.`icwImageID` = `images`.`imageID` '
            . 'AND `w`.`icwNodeID` = `target`.`ngmID` AND `w`.`icwLastReport` > :reported '
            . 'AND ' . ImageCopyWaitManager::refusalSql()
            . ' AND ' . ImageVerificationManager::problemsSql('`images`.`imageGeneration`') . ' '
            . 'WHERE ' . implode(' AND ', $where)
            . ' ORDER BY `images`.`imageName`, `images`.`imageID`, `target`.`ngmMemberName`, `target`.`ngmID`'
            . ' LIMIT ' . ($limit + 1),
            [],
            [':refused' => ImageVerificationManager::REFUSED, ':reported' => ImageCopyWaitManager::reportedAfter()]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $rows = is_array($rows) ? $rows : [];
        $cutoff = ImageIntegrity::validCutoff();
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $row) {
            $generation = (int)$row['imageGeneration'];
            $state = 'unknown';
            $reason = null;
            $attempt = $row['attempt'];
            $native = ImageIntegrity::deriveRow($row, $generation, $cutoff);
            $offPath = in_array($native, [ImageIntegrity::VERIFIED, ImageIntegrity::EXPIRED], true)
                ? null
                : StoragePaths::offPool($row['isExternal'], $row['moving'], $row['poolPath'], $row['poolEnabled']);
            if (null !== $offPath) {
                // Read from the settings of now, so there is no attempt and no
                // generation to show (#4353).
                $state = 'refused';
                $reason = sprintf(_('The storage pool %s is turned off.'), $offPath);
            } elseif (null !== $row['refusal']) {
                $state = 'refused';
                $reason = Image::refusalText($row['refusal'], (string)$row['imagePath']);
                $attempt = $row['refusedAt'];
            } elseif (null !== $row['gen'] && (int)$row['gen'] === $generation) {
                if (ImageIntegrity::FAILED === $native && (int)$row['isRefusal'] === 1) {
                    $state = 'refused';
                    $reason = $row['reason'];
                } elseif (in_array($native, [ImageIntegrity::PULLING, ImageIntegrity::VERIFIED], true)) {
                    $state = $native;
                }
            }
            $isStored = 'refused' === $state && null === $offPath;
            $out[] = [
                'image' => $row['image'],
                'destination' => $row['destination'],
                'group' => $row['targetGroup'],
                'configuredSource' => $row['configuredSource'],
                'configuredPool' => null === $row['poolID'] ? null : sprintf(
                    (int)$row['poolEnabled'] === 1 ? _('Pool #%d') : _('Pool #%d (disabled)'),
                    $row['poolID']
                ),
                'sourceGeneration' => 'unknown' === $state || null !== $offPath ? null : (int)$row['gen'],
                'targetGeneration' => $generation,
                'status' => $state,
                'message' => $reason,
                'lastAttempt' => $isStored ? ImageIntegrity::_time($attempt) : null,
                'lastAttempt__display' => $isStored ? ImageIntegrity::timeDisplay($attempt) : null,
            ];
        }
        return ['rows' => $out, 'truncated' => count($rows) > $limit];
    }
}
