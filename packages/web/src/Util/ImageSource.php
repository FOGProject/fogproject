<?php
/**
 * The group that holds the newest copy of an image (#2961, ADR 0059).
 *
 * PHP version 7.4+
 *
 * @category ImageSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

/**
 * Where replication copies an image from, and what may write into a group.
 *
 * A capture lands on the master of the host's site group, which can be a
 * group other than the image's primary group. Replication used to copy only
 * from the primary group, so the next pass would overwrite that capture. The
 * flag imageGroupAssoc.igaNewest names the group that holds the newest copy.
 * The source of an image is the group whose row has the flag, else the
 * primary group. A capture landing in the primary group clears every flag,
 * and one landing in another group of the image flags that row. Nothing here
 * resets the flag by itself: the next capture sets it again. It clears when
 * the image leaves the group (the row goes) or the group is deleted (the
 * existing CASCADE).
 *
 * A capture that is queued, checked in or in progress, with its storage node
 * in a group, is "pending into" that group. It is derived from the task
 * rows, never stored, so a cancelled, failed or deleted task lifts it by
 * itself. The replicator does not push into a group with a capture pending.
 *
 * @category ImageSource
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageSource extends FOGBase
{
    /**
     * The rows of an image's group associations.
     *
     * @param int $imageID The image.
     *
     * @return array Rows of gid, primary and newest, lowest group first.
     */
    private static function _rows(int $imageID): array
    {
        $rows = self::$DB->query(
            'SELECT `igaStorageGroupID` AS `gid`, `igaPrimary` AS `isprimary`, '
            . '`igaNewest` AS `newest` FROM `imageGroupAssoc` '
            . 'WHERE `igaImageID` = :image ORDER BY `igaStorageGroupID` ASC',
            [],
            [':image' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        return is_array($rows) ? $rows : [];
    }
    /**
     * The primary group of a list of rows: the lowest group with the primary
     * flag, else the lowest group, as Image::getPrimaryGroup() decides.
     *
     * @param array $rows The rows of _rows().
     *
     * @return int 0 when the image has no group.
     */
    private static function _primary(array $rows): int
    {
        foreach ($rows as $row) {
            if (1 === (int)$row['isprimary']) {
                return (int)$row['gid'];
            }
        }
        return count($rows) > 0 ? (int)$rows[0]['gid'] : 0;
    }
    /**
     * The group that holds the newest copy of an image, 0 for none.
     *
     * @param array $rows The rows of _rows().
     *
     * @return int
     */
    private static function _flagged(array $rows): int
    {
        foreach ($rows as $row) {
            if (1 === (int)$row['newest']) {
                return (int)$row['gid'];
            }
        }
        return 0;
    }
    /**
     * The group replication copies an image from.
     *
     * The group whose row has the newest flag, else the primary group. This
     * only reads: Image::getPrimaryGroup() also repairs an image that has no
     * primary group, and the replicator still runs it.
     *
     * @param int $imageID The image.
     *
     * @return int The group id, 0 when the image has no group.
     */
    public static function sourceGroupID(int $imageID): int
    {
        $rows = self::_rows($imageID);
        $flagged = self::_flagged($rows);
        return $flagged > 0 ? $flagged : self::_primary($rows);
    }
    /**
     * Is a group the replication source of an image?
     *
     * @param int $groupID The storage group.
     * @param int $imageID The image.
     *
     * @return bool
     */
    public static function isSource(int $groupID, int $imageID): bool
    {
        // An item with no id has no association rows: as for
        // Image::getPrimaryGroup(), every group is its source.
        if ($imageID < 1) {
            return true;
        }
        return $groupID === self::sourceGroupID($imageID);
    }
    /**
     * The images whose newest copy is in a group.
     *
     * The scanners (image size) read these as well as the images the group
     * is primary for: a capture can land in a group that is not primary.
     *
     * @param int $groupID The storage group.
     *
     * @return int[] Image ids, lowest first.
     */
    public static function flaggedImageIDs(int $groupID): array
    {
        $rows = self::$DB->query(
            'SELECT `igaImageID` AS `iid` FROM `imageGroupAssoc` '
            . 'WHERE `igaStorageGroupID` = :group AND `igaNewest` = 1 '
            . 'ORDER BY `igaImageID` ASC',
            [],
            [':group' => $groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows)) {
            return [];
        }
        return array_map(
            static function ($row) {
                return (int)$row['iid'];
            },
            $rows
        );
    }
    /**
     * The states in which a capture is pending: queued, checked in and in
     * progress, as ImageIntegrity::isBeingCaptured() reads them.
     *
     * @return int[]
     */
    private static function _pendingStates(): array
    {
        return array_values(
            array_unique(
                array_map(
                    'intval',
                    self::fastmerge(
                        TaskState::getQueuedStates(),
                        [TaskState::getProgressState()]
                    )
                )
            )
        );
    }
    /**
     * The groups that a capture of an image is pending into.
     *
     * A capture task (CAPTURE or CAPTURE_DEBUG) in a pending state, whose
     * storage node is a member of the group. It keys on the node, not on
     * task.storagegroupID, because the node is where the files land.
     *
     * @param int $imageID The image.
     *
     * @return int[] Group ids, lowest first.
     */
    public static function pendingCaptureGroupIDs(int $imageID): array
    {
        $states = implode(',', self::_pendingStates());
        $types = implode(',', [TaskType::CAPTURE, TaskType::CAPTURE_DEBUG]);
        $rows = self::$DB->query(
            'SELECT DISTINCT `nfsGroupMembers`.`ngmGroupID` AS `gid` '
            . 'FROM `tasks` JOIN `nfsGroupMembers` ON '
            . '`nfsGroupMembers`.`ngmID` = `tasks`.`taskNFSMemberID` '
            . 'WHERE `tasks`.`taskImageID` = :image '
            . 'AND `tasks`.`taskTypeID` IN (' . $types . ') '
            . 'AND `tasks`.`taskStateID` IN (' . $states . ') '
            . 'ORDER BY `nfsGroupMembers`.`ngmGroupID` ASC',
            [],
            [':image' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows)) {
            return [];
        }
        return array_map(
            static function ($row) {
                return (int)$row['gid'];
            },
            $rows
        );
    }
    /**
     * Is a group a temporary sender of an image?
     *
     * True when the group holds the newest copy and is not the primary
     * group. It sends to the primary group's master only, until the primary
     * group's copy is confirmed equal and handBack() clears the flag.
     *
     * @param int $imageID The image.
     * @param int $groupID The storage group.
     *
     * @return bool
     */
    public static function isBranchSender(int $imageID, int $groupID): bool
    {
        $rows = self::_rows($imageID);
        $flagged = self::_flagged($rows);
        return $flagged > 0
            && $flagged === $groupID
            && $flagged !== self::_primary($rows);
    }
    /**
     * Must a group pass from this group skip the target group?
     *
     * True when the sending group is a branch sender (isBranchSender()) and
     * the target group is not the primary group. The other groups get the
     * image from the primary group after the hand-back.
     *
     * @param int $imageID     The image.
     * @param int $fromGroupID The group that sends.
     * @param int $targetGroup The group the files would go into.
     *
     * @return bool
     */
    public static function sendsToHubOnly(
        int $imageID,
        int $fromGroupID,
        int $targetGroup
    ): bool {
        $rows = self::_rows($imageID);
        $flagged = self::_flagged($rows);
        $primary = self::_primary($rows);
        return $flagged > 0
            && $flagged === $fromGroupID
            && $flagged !== $primary
            && $targetGroup !== $primary;
    }
    /**
     * May the replicator write an image into a group right now?
     *
     * False when a capture is pending into the target group. With $fromGroupID
     * (a group to group pass) it is also false when that group is no longer
     * the source of the image. The replicator asks again right before it
     * deletes a file or starts a transfer, because a capture or a promote can
     * land between its first look and the write.
     *
     * @param int      $imageID     The image.
     * @param int      $targetGroup The group the files go into.
     * @param int|null $fromGroupID The group that sends, for a group pass.
     *
     * @return bool
     */
    public static function pushAllowed(
        int $imageID,
        int $targetGroup,
        ?int $fromGroupID = null
    ): bool {
        if (null !== $fromGroupID && !self::isSource($fromGroupID, $imageID)) {
            return false;
        }
        // A branch sender writes only into the primary group.
        if (null !== $fromGroupID
            && self::sendsToHubOnly($imageID, $fromGroupID, $targetGroup)
        ) {
            return false;
        }
        return !in_array(
            $targetGroup,
            self::pendingCaptureGroupIDs($imageID),
            true
        );
    }
    /**
     * Refuse a capture upload that cannot land.
     *
     * The node must exist, be enabled and be the master of its group. FOS
     * retries the checkout, and the upload stays in dev/<mac>. The caller
     * runs this before it commits anything.
     *
     * @param mixed $node The StorageNode the upload is on, or null.
     *
     * @throws \Exception
     * @return void
     */
    public static function assertLandable($node): void
    {
        if (!$node
            || !$node->isValid()
            || 1 !== (int)$node->get('isEnabled')
            || 1 !== (int)$node->get('isMaster')
        ) {
            throw new \Exception(
                _('The capture storage node is not an enabled master node')
            );
        }
    }
    /**
     * Mark the group a capture landed in as the group with the newest copy.
     *
     * The primary group clears every flag, because the primary group is the
     * source with none set. Any other group of the image gets the flag, and
     * every other row loses it. Runs in the transaction that completes the
     * capture task.
     *
     * @param int $imageID The image.
     * @param int $groupID The group the capture landed in.
     *
     * @return int|null The group that held the flag before (0 for none), or
     *                  null when the image is not in that group. In that case
     *                  nothing changed.
     */
    public static function promote(int $imageID, int $groupID): ?int
    {
        $rows = self::_rows($imageID);
        $found = false;
        foreach ($rows as $row) {
            if ((int)$row['gid'] === $groupID) {
                $found = true;
                break;
            }
        }
        if (!$found) {
            return null;
        }
        $previous = self::_flagged($rows);
        if ($groupID === self::_primary($rows)) {
            self::$DB->query(
                'UPDATE `imageGroupAssoc` SET `igaNewest` = 0 '
                . 'WHERE `igaImageID` = :image AND `igaNewest` <> 0',
                [],
                [':image' => $imageID]
            );
            return $previous;
        }
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = '
            . '(`igaStorageGroupID` = :group) WHERE `igaImageID` = :image',
            [],
            [':group' => $groupID, ':image' => $imageID]
        );
        return $previous;
    }
    /**
     * Put the flag back after a capture that did not finish landing.
     *
     * Conditional: it changes the flag only while it is still what promote()
     * left. A capture of the same image that landed since keeps its flag.
     *
     * @param int $imageID  The image.
     * @param int $previous What promote() returned.
     * @param int $promoted The group promote() was given.
     *
     * @return bool Whether the flag was put back.
     */
    public static function revert(
        int $imageID,
        int $previous,
        int $promoted
    ): bool {
        $rows = self::_rows($imageID);
        $expected = $promoted === self::_primary($rows) ? 0 : $promoted;
        if (self::_flagged($rows) !== $expected) {
            return false;
        }
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = '
            . '(`igaStorageGroupID` = :group) WHERE `igaImageID` = :image',
            [],
            [':group' => $previous, ':image' => $imageID]
        );
        return true;
    }
    /**
     * Give the source back to the primary group after a branch sent it.
     *
     * A non-primary group that holds the newest copy is a temporary sender:
     * its master pushes the image to the primary group's master only. When
     * the replicator has confirmed the primary master's copy equal, file by
     * file, it calls this. ONE conditional UPDATE clears the flag only when
     * the flag is still on the sending group, the image generation is still
     * the one the compare saw, and no capture is pending for the image. Any
     * other state leaves the branch as the source, which is the safe side.
     *
     * @param int $imageID       The image.
     * @param int $sourceGroupID The group that sent, and holds the flag.
     * @param int $generation    The image generation when the compare began.
     *
     * @return bool Whether the flag was cleared.
     */
    public static function handBack(
        int $imageID,
        int $sourceGroupID,
        int $generation
    ): bool {
        $states = implode(',', self::_pendingStates());
        $types = implode(',', [TaskType::CAPTURE, TaskType::CAPTURE_DEBUG]);
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = 0 '
            . 'WHERE `igaImageID` = :image AND `igaNewest` = 1 '
            . 'AND `igaStorageGroupID` = :group '
            . 'AND (SELECT `imageGeneration` FROM `images` '
            . 'WHERE `imageID` = :imagegen) = :generation '
            . 'AND NOT EXISTS (SELECT 1 FROM `tasks` '
            . 'WHERE `tasks`.`taskImageID` = :imagecap '
            . 'AND `tasks`.`taskTypeID` IN (' . $types . ') '
            . 'AND `tasks`.`taskStateID` IN (' . $states . '))',
            [],
            [
                ':image' => $imageID,
                ':group' => $sourceGroupID,
                ':imagegen' => $imageID,
                ':generation' => $generation,
                ':imagecap' => $imageID
            ]
        );
        return 1 === (int)self::$DB->affectedRows();
    }
    /**
     * Another host's capture of an image that is queued or running.
     *
     * Two captures of one image write one folder. Both capture task types
     * count, in the states ImageIntegrity::isBeingCaptured() reads.
     *
     * @param int $imageID       The image.
     * @param int $excludeHostID A host whose own task is not a conflict.
     *
     * @return array|null The host id and name of the capture, null for none.
     */
    public static function activeCapture(
        int $imageID,
        int $excludeHostID = 0
    ): ?array {
        $states = implode(',', self::_pendingStates());
        $types = implode(',', [TaskType::CAPTURE, TaskType::CAPTURE_DEBUG]);
        $rows = self::$DB->query(
            'SELECT `tasks`.`taskHostID` AS `hid`, `hosts`.`hostName` AS `hname` '
            . 'FROM `tasks` LEFT JOIN `hosts` ON '
            . '`hosts`.`hostID` = `tasks`.`taskHostID` '
            . 'WHERE `tasks`.`taskImageID` = :image '
            . 'AND `tasks`.`taskTypeID` IN (' . $types . ') '
            . 'AND `tasks`.`taskStateID` IN (' . $states . ') '
            . 'AND (`tasks`.`taskHostID` IS NULL '
            . 'OR `tasks`.`taskHostID` <> :host) '
            . 'ORDER BY `tasks`.`taskID` ASC LIMIT 1',
            [],
            [':image' => $imageID, ':host' => $excludeHostID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || count($rows) < 1) {
            return null;
        }
        return [
            'hostID' => (int)$rows[0]['hid'],
            'hostName' => (string)$rows[0]['hname']
        ];
    }
}
