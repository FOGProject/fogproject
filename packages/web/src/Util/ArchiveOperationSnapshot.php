<?php
/**
 * Bounded, scoped reads for archive and restore operations.
 *
 * PHP version 7.4+
 */

namespace FOG\Util;

use FOG\Base\FOGBase;

final class ArchiveOperationSnapshot extends FOGBase
{
    /**
     * Archive and restore records require the same access as verification.
     */
    public static function allowed(): bool
    {
        return ImageVerificationOverview::allowed();
    }

    /**
     * Read recorded generations in newest-first order.
     *
     * @return array|null Rows and truncation flag, or null on database failure.
     */
    public static function archives(): ?array
    {
        return self::read(
            'SELECT a.`iaGeneration` AS `sourceGeneration`, a.`iaState` AS `status`, '
            . 'a.`iaCreated` AS `recordedAt`',
            'FROM `imageArchive` a JOIN `images` i ON i.`imageID` = a.`iaImageID`',
            'a.`iaID`',
            [],
            ImageArchiveOverview::states(),
            "CASE CAST(a.`iaState` AS BINARY) WHEN 'pending' THEN 'queued' WHEN 'archived' THEN 'completed' END",
            ['queued', 'completed']
        );
    }

    /**
     * Read regular restore requests, including history after archive retention.
     *
     * @return array|null Rows and truncation flag, or null on database failure.
     */
    public static function restores(): ?array
    {
        return self::read(
            'SELECT r.`irGeneration` AS `sourceGeneration`, r.`irState` AS `status`, '
            . 'r.`irCreated` AS `recordedAt`, r.`irMessage` AS `message`, t.`imageName` AS `targetImage`',
            'FROM `imageRestore` r JOIN `images` i ON i.`imageID` = r.`irSourceImageID` '
            . 'JOIN `images` t ON t.`imageID` = r.`irNewImageID` '
            . 'LEFT JOIN `imageArchive` a ON a.`iaImageID` = r.`irSourceImageID` '
            . 'AND a.`iaGeneration` = r.`irGeneration`',
            'r.`irID`',
            [['image', 't.`imageID`']],
            ImageRestoreOverview::states(),
            "CASE CAST(r.`irState` AS BINARY) WHEN 'queued' THEN 'queued' WHEN 'running' THEN 'running' "
                . "WHEN 'placing' THEN 'running' WHEN 'done' THEN 'completed' WHEN 'failed' THEN 'failed' END",
            ['queued', 'running', 'completed', 'failed']
        );
    }

    /**
     * Apply the native SQL object scopes before the row limit. If node or
     * group access is scoped, a missing association cannot establish access.
     *
     * @param string $select Provider projection.
     * @param string $from   Provider table and joins.
     * @param string $order  Provider primary key.
     * @param array  $scopes Additional object and qualified ID pairs.
     * @param array  $states Known recorded state labels.
     * @param string $bucket Bucket expression for the stored state.
     * @param array  $supported Buckets this provider supports.
     *
     * @return array|null
     */
    private static function read(
        string $select,
        string $from,
        string $order,
        array $scopes,
        array $states,
        string $bucket,
        array $supported
    ): ?array {
        if (!self::allowed()) {
            return ['rows' => [], 'truncated' => false];
        }
        $scopes = array_merge($scopes, [
            ['image', 'i.`imageID`'],
            ['storagenode', 'n.`ngmID`'],
            ['storagegroup', 'g.`ngID`'],
        ]);
        $from .= ' LEFT JOIN `nfsGroupMembers` n ON n.`ngmID` = a.`iaNodeID` '
            . 'LEFT JOIN `nfsGroups` g ON g.`ngID` = n.`ngmGroupID`';
        $where = BackgroundOperationOverview::scope($scopes, $from);
        if (null === $where) {
            return null;
        }
        $from .= $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $counts = BackgroundOperationOverview::counts($from, $order, $bucket, $supported);
        if (null === $counts) {
            return null;
        }
        $limit = BackgroundOperationOverview::ROW_LIMIT;
        $rows = self::$DB->query(
            $select . ', i.`imageName` AS `image`, n.`ngmMemberName` AS `source`, g.`ngName` AS `sourceGroup` '
            . $from
            . ' ORDER BY ' . $order . ' DESC LIMIT ' . ($limit + 1)
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (self::$DB->error) {
            return null;
        }
        $rows = is_array($rows) ? $rows : [];
        $visible = array_slice($rows, 0, $limit);
        foreach ($visible as &$row) {
            $row['sourceGeneration'] = (int)$row['sourceGeneration'];
            $row['recordedAt'] = ImageIntegrity::timeDisplay($row['recordedAt']);
            if (!isset($states[$row['status']])) {
                $row['status'] = 'unknown';
            }
        }
        unset($row);
        return ['rows' => $visible, 'truncated' => count($rows) > $limit, 'counts' => $counts];
    }
}
