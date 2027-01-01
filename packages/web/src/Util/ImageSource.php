<?php
/**
 * The group that holds the newest copy of an image (#2961, ADR 0060).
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
use FOG\Exception\DeployRefused;
use FOG\Items\StorageNode;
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
 * The flag has two values, and both mean "holds the newest copy":
 * 1 is a copy that has landed, 2 is a copy that is landing. promote() writes
 * 2 in the transaction that completes the capture task, but the upload moves
 * into the image folder and the generation moves up only afterward
 * (TaskQueue::_moveUpload()). landed() turns 2 into 1 once both are done.
 * handBack() clears only a 1, so the branch never hands the source back in
 * that window, when nothing is pending and the generation is unchanged. A
 * crash between the commit and landed(), a failed generation save, or a
 * revert() of a 2 leaves a 2: that group stays the source, never hands back
 * and the primary group does not copy the image out to the other groups. That
 * is the safe side: a 1 could hand back over a folder whose upload never
 * moved. revert() writes back the flag the previous group had, a 1 stays 1.
 *
 * A 2 is not left unseen. igaNewestSince is the database time promote() wrote
 * the 2. A 2 older than STUCK_AFTER_MINUTES, with no capture pending, is a
 * "stuck landing" (stuckLanding()): the replicator logs it each cycle, the
 * image page and Storage Sync show "landing not confirmed", and the admin has
 * two actions on the image's Storage Groups tab. confirmLanding() makes the
 * branch copy the newest one (2 to 1, so it hands back). usePrimaryCopy()
 * clears the flag so the primary group is the source again. Both are
 * conditional on the row still being stuck.
 *
 * A capture that is queued, checked in or in progress, with its storage node
 * in a group, is "pending into" that group. It is derived from the task
 * rows, never stored, so a canceled, failed or deleted task lifts it by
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
     * Minutes after which a landing flag (2) with no capture pending is
     * stuck. A checkout's move runs inside one HTTP request, so no move is
     * still running 15 minutes later.
     */
    public const STUCK_AFTER_MINUTES = 15;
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
     * The group that holds the newest copy of an image, 0 for none. A flag
     * of 1 (landed) and of 2 (landing) both count.
     *
     * @param array $rows The rows of _rows().
     *
     * @return int
     */
    private static function _flagged(array $rows): int
    {
        foreach ($rows as $row) {
            if ((int)$row['newest'] >= 1) {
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
     * Has the source group of an image more than one enabled master (#4582)?
     *
     * Then FOG does not know which one has the newest copy, and none of them
     * records a manifest.
     *
     * @param int $imageID The image.
     *
     * @throws \RuntimeException When the group or its masters cannot be read,
     *                           or the group has no enabled master.
     *
     * @return bool
     */
    public static function hasManyMasters(int $imageID): bool
    {
        $group = self::sourceGroupID($imageID);
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `nfsGroupMembers` WHERE `ngmGroupID` = :group '
            . "AND `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1'",
            [],
            [':group' => $group]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $masters = (int)($rows[0]['n'] ?? 0);
        // Not known is not "one master".
        if ($group < 1 || $masters < 1) {
            throw new \RuntimeException(_('The master nodes of the storage group could not be read.'));
        }
        return $masters > 1;
    }
    /**
     * Is the newest copy of an image still being put in place?
     *
     * @param int $imageID The image.
     *
     * @return bool
     */
    public static function isLanding(int $imageID): bool
    {
        return in_array(2, array_map('intval', array_column(self::_rows($imageID), 'newest')), true);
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
     * The images whose replication source is a group.
     *
     * The rule of sourceGroupID(), for every image of the group in one query:
     * the lowest group with the newest flag, else the lowest one with the
     * primary flag, else the lowest one.
     *
     * @param int $groupID The storage group.
     *
     * @return int[] Image ids, lowest first.
     */
    public static function sourceImageIDs(int $groupID): array
    {
        $rows = self::$DB->query(
            'SELECT `a`.`igaImageID` AS `iid` FROM `imageGroupAssoc` `a` '
            . 'WHERE `a`.`igaStorageGroupID` = :group '
            . 'AND `a`.`igaStorageGroupID` = ' . self::sourceGroupSubquery('`a`.`igaImageID`') . ' '
            . 'ORDER BY `a`.`igaImageID` ASC',
            [],
            [':group' => $groupID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        return is_array($rows) ? array_map('intval', array_column($rows, 'iid')) : [];
    }

    /**
     * The configured source group, correlated to a caller's image ID column.
     *
     * @param string $imageID SQL column expression supplied by the caller.
     *
     * @return string
     */
    public static function sourceGroupSubquery(string $imageID): string
    {
        return '(SELECT `b`.`igaStorageGroupID` FROM `imageGroupAssoc` `b` '
            . 'WHERE `b`.`igaImageID` = ' . $imageID . ' '
            . 'ORDER BY (`b`.`igaNewest` >= 1) DESC, '
            . '(`b`.`igaNewest` < 1 AND `b`.`igaPrimary` = 1) DESC, '
            . '`b`.`igaStorageGroupID` ASC LIMIT 1)';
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
     * The SQL condition on `tasks` for "a capture is pending": a task of a
     * capture type, custom types included, in a pending state. The one
     * definition, read by pendingCaptureGroupIDs(), handBack() and
     * _activeCaptureRow(). The caller adds the image.
     *
     * @return string
     */
    private static function _pendingCaptureCondition(): string
    {
        return '`tasks`.`taskTypeID` IN ('
            . implode(',', TaskType::captureIDs())
            . ') AND `tasks`.`taskStateID` IN ('
            . implode(',', self::_pendingStates()) . ')';
    }
    /**
     * The groups that a capture of an image is pending into.
     *
     * A capture task in a pending state, whose storage node is a member of
     * the group. It keys on the node, not on task.storagegroupID, because the
     * node is where the files land.
     *
     * @param int $imageID The image.
     *
     * @throws \Throwable When the read fails: that is not "none pending".
     *
     * @return int[] Group ids, lowest first.
     */
    public static function pendingCaptureGroupIDs(int $imageID): array
    {
        // Not query(): it answers a failed read as no rows.
        $query = self::$DB->link()->prepare(
            'SELECT DISTINCT `nfsGroupMembers`.`ngmGroupID` AS `gid` '
            . 'FROM `tasks` JOIN `nfsGroupMembers` ON '
            . '`nfsGroupMembers`.`ngmID` = `tasks`.`taskNFSMemberID` '
            . 'WHERE `tasks`.`taskImageID` = :image AND '
            . self::_pendingCaptureCondition() . ' '
            . 'ORDER BY `nfsGroupMembers`.`ngmGroupID` ASC'
        );
        $query->execute([':image' => $imageID]);
        return array_map('intval', $query->fetchAll(\PDO::FETCH_COLUMN));
    }
    /**
     * The primary group, when a group is a temporary sender of an image.
     *
     * A group is a branch sender when it holds the newest copy and is not the
     * primary group. It sends to the primary group's master only, until the
     * primary group's copy is confirmed equal and handBack() clears the flag.
     * One read of the rows answers both questions.
     *
     * @param int $imageID The image.
     * @param int $groupID The storage group.
     *
     * @return int The primary group id, 0 when the group is not a branch
     *             sender.
     */
    public static function branchHubGroupID(int $imageID, int $groupID): int
    {
        $rows = self::_rows($imageID);
        $flagged = self::_flagged($rows);
        $primary = self::_primary($rows);
        return $flagged > 0 && $flagged === $groupID && $flagged !== $primary
            ? $primary
            : 0;
    }
    /**
     * Is a group a temporary sender of an image?
     *
     * @param int $imageID The image.
     * @param int $groupID The storage group.
     *
     * @return bool
     */
    public static function isBranchSender(int $imageID, int $groupID): bool
    {
        return self::branchHubGroupID($imageID, $groupID) > 0;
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
        $hub = self::branchHubGroupID($imageID, $fromGroupID);
        return $hub > 0 && $targetGroup !== $hub;
    }
    /**
     * May the replicator write an image into a group right now?
     *
     * False when the sending group is no longer the source of the image, when
     * it is a branch sender and the target is not the primary group, or when
     * a capture is pending into the target group. The replicator asks again
     * right before it deletes a file or starts a transfer, because a capture
     * or a promote can land between its first look and the write.
     *
     * False too when the image waits for data after a change of its imaging
     * engine (#3690), and when its row cannot be read.
     *
     * @param int $imageID     The image.
     * @param int $targetGroup The group the files go into.
     * @param int $fromGroupID The group that sends.
     *
     * @throws \Throwable When the pending captures cannot be read.
     *
     * @return bool
     */
    public static function pushAllowed(
        int $imageID,
        int $targetGroup,
        int $fromGroupID
    ): bool {
        $state = self::$DB->query(
            'SELECT `imageDataState` AS `state` FROM `images` WHERE `imageID` = :image',
            [],
            [':image' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($state)
            || !isset($state[0]['state'])
            || ImagingEngine::DATA_READY !== (int)$state[0]['state']
        ) {
            return false;
        }
        if (!self::isSource($fromGroupID, $imageID)) {
            return false;
        }
        // A branch sender writes only into the primary group.
        if (self::sendsToHubOnly($imageID, $fromGroupID, $targetGroup)) {
            return false;
        }
        return !in_array(
            $targetGroup,
            self::pendingCaptureGroupIDs($imageID),
            true
        );
    }
    /**
     * May a master start a copy of an image to a node that has none, when the
     * source group has two masters (#4582)?
     *
     * False when a capture is pending into the group of the node, when one lands
     * now, or when one landed since the compare began. pushAllowed() does not
     * see the last two: the source group stays the same.
     *
     * The order closes each gap. A checkout takes the locks before it completes
     * its task, and keeps them until the new generation is saved. So a capture
     * that is not pending any more holds the locks, or has raised the generation.
     *
     * @param int    $imageID    The image.
     * @param object $node       The storage node the files go to.
     * @param string $path       The folder of the image in the image store.
     * @param int    $generation The generation at the start of the compare.
     *
     * @throws \Throwable When the pending captures cannot be read.
     *
     * @return bool
     */
    public static function fillAllowed(int $imageID, $node, string $path, int $generation): bool
    {
        if (in_array((int)$node->storagegroupID, self::pendingCaptureGroupIDs($imageID), true)) {
            return false;
        }
        $release = StorageNode::lockImageFiles($imageID, (string)$node->ip, $node->ftppath . '/' . $path, 0);
        if (null === $release) {
            return false;
        }
        $release();
        $rows = self::$DB->query(
            'SELECT `imageGeneration` AS `generation` FROM `images` WHERE `imageID` = :image',
            [],
            [':image' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return isset($rows[0]['generation']) && $generation === (int)$rows[0]['generation'];
    }
    /**
     * Refuse a capture upload that cannot land.
     *
     * The node must exist, be enabled and be the master of its group. The
     * check-in asks before the upload starts (#4429), and the checkout asks
     * again: FOS retries it, and the upload stays in dev/<mac>. The caller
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
                self::noMasterText()
            );
        }
    }
    /** Why a capture cannot start or land, and what an administrator does. */
    public static function noMasterText(): string
    {
        return _('The storage group of this capture has no enabled master node. Turn on "Storage Node Master" for one of its storage nodes.');
    }
    /**
     * Mark the group a capture landed in as the group with the newest copy.
     *
     * The primary group clears every flag, because the primary group is the
     * source with none set. Any other group of the image gets the flag, set
     * to 2 (landing) with igaNewestSince at the database time, and every
     * other row loses both. landed() turns the 2 into 1 once the upload has
     * moved and the generation is saved. Runs in the transaction that
     * completes the capture task.
     *
     * @param int $imageID The image.
     * @param int $groupID The group the capture landed in.
     *
     * @return array|null group (the group that held the flag before, 0 for
     *                    none) and flag (the value, 1 or 2, that group had,
     *                    0 when none). revert() takes both. Null when the
     *                    image is not in that group. In that case nothing
     *                    changed.
     */
    public static function promote(int $imageID, int $groupID): ?array
    {
        $previousFlag = 0;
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
        foreach ($rows as $row) {
            if ((int)$row['gid'] === $previous) {
                $previousFlag = (int)$row['newest'];
            }
        }
        if ($groupID === self::_primary($rows)) {
            self::$DB->query(
                'UPDATE `imageGroupAssoc` SET `igaNewest` = 0, '
                . '`igaNewestSince` = NULL '
                . 'WHERE `igaImageID` = :image AND `igaNewest` <> 0',
                [],
                [':image' => $imageID]
            );
            return ['group' => $previous, 'flag' => $previousFlag];
        }
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = '
            . 'IF(`igaStorageGroupID` = :group, 2, 0), `igaNewestSince` = '
            . 'IF(`igaStorageGroupID` = :groupsince, NOW(), NULL) '
            . 'WHERE `igaImageID` = :image',
            [],
            [
                ':group' => $groupID,
                ':groupsince' => $groupID,
                ':image' => $imageID
            ]
        );
        return ['group' => $previous, 'flag' => $previousFlag];
    }
    /**
     * The capture has landed: turn the landing flag into a landed one.
     *
     * Called after the upload moved into the image folder and the new
     * generation is saved. Conditional: it changes only a row that is still
     * 2, so a revert or a later capture is not undone.
     *
     * @param int $imageID The image.
     * @param int $groupID The group promote() was given.
     *
     * @return bool Whether a row changed.
     */
    public static function landed(int $imageID, int $groupID): bool
    {
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = 1 '
            . 'WHERE `igaImageID` = :image AND `igaStorageGroupID` = :group '
            . 'AND `igaNewest` = 2',
            [],
            [':image' => $imageID, ':group' => $groupID]
        );
        return 1 === (int)self::$DB->affectedRows();
    }
    /**
     * Put the flag back after a capture that did not finish landing.
     *
     * The previous group gets the flag back with the value it had: a 1
     * (landed) stays 1, a 2 (landing) stays 2 and its igaNewestSince is set
     * to the database time now, so the stuck clock restarts. A 2 that stays 2
     * keeps that group as the source until the next capture, or until an
     * admin acts on a stuck landing (#2961).
     *
     * Conditional: it changes the flag only while it is still what promote()
     * left. A capture of the same image that landed since keeps its flag.
     *
     * @param int $imageID      The image.
     * @param int $previous     The group promote() returned.
     * @param int $promoted     The group promote() was given.
     * @param int $previousFlag The flag value promote() returned for the
     *                          previous group. Any value but 1 is written
     *                          as 2, the safe side.
     *
     * @return bool Whether the flag was put back.
     */
    public static function revert(
        int $imageID,
        int $previous,
        int $promoted,
        int $previousFlag
    ): bool {
        $rows = self::_rows($imageID);
        $expected = $promoted === self::_primary($rows) ? 0 : $promoted;
        if (self::_flagged($rows) !== $expected) {
            return false;
        }
        $flag = 1 === $previousFlag ? 1 : 2;
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = '
            . 'IF(`igaStorageGroupID` = :group, ' . $flag . ', 0), '
            . '`igaNewestSince` = '
            . 'IF(`igaStorageGroupID` = :groupsince, '
            . (2 === $flag ? 'NOW()' : 'NULL') . ', NULL) '
            . 'WHERE `igaImageID` = :image',
            [],
            [
                ':group' => $previous,
                ':groupsince' => $previous,
                ':image' => $imageID
            ]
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
     * the flag is still on the sending group and is 1 (landed, not 2), the
     * image generation is still the one the compare saw, and no capture is
     * pending for the image. Any other state leaves the branch as the
     * source, which is the safe side. Only the main server calls it: for a
     * branch master that is a storage node, see handBackVerified(). The 1
     * matters: between the commit of a
     * capture and the move of its upload nothing is pending and the
     * generation is unchanged, and only the 2 tells handBack() so.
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
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = 0, '
            . '`igaNewestSince` = NULL '
            . 'WHERE `igaImageID` = :image AND `igaNewest` = 1 '
            . 'AND `igaStorageGroupID` = :group '
            . 'AND (SELECT `imageGeneration` FROM `images` '
            . 'WHERE `imageID` = :imagegen) = :generation '
            . 'AND NOT EXISTS (SELECT 1 FROM `tasks` '
            . 'WHERE `tasks`.`taskImageID` = :imagecap AND '
            . self::_pendingCaptureCondition() . ')',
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
     * The SQL condition "the copy of the masters of one group is verified".
     *
     * Every enabled master node of the group has a Verified row at the
     * image's current generation, from a pass that ended after the newest
     * copy landed, and no check is due on it. A group with no enabled master
     * is not verified. The caller names the image generation table `images`
     * and the flagged row `imageGroupAssoc`.
     *
     * @param string $group The column that holds the group id.
     *
     * @return string
     */
    private static function _mastersVerifiedCondition(string $group): string
    {
        $masters = 'SELECT 1 FROM `nfsGroupMembers` `m` ';
        $which = 'WHERE `m`.`ngmGroupID` = ' . $group
            . " AND `m`.`ngmIsMasterNode` = '1' AND `m`.`ngmIsEnabled` = '1'";
        return 'EXISTS (' . $masters . $which . ') '
            . 'AND NOT EXISTS (' . $masters . $which . ' AND NOT EXISTS ('
            . 'SELECT 1 FROM `imageVerifications` `v` '
            . 'WHERE `v`.`ivNodeID` = `m`.`ngmID` '
            . 'AND `v`.`ivImageID` = `images`.`imageID` '
            . "AND `v`.`ivState` = '" . ImageIntegrity::VERIFIED . "' "
            . 'AND `v`.`ivGeneration` = `images`.`imageGeneration` '
            . 'AND `v`.`ivLastSuccessGeneration` = `images`.`imageGeneration` '
            . 'AND `v`.`ivRequested` = 0 '
            . 'AND (`imageGroupAssoc`.`igaNewestSince` IS NULL '
            . 'OR `v`.`ivLastSuccess` >= `imageGroupAssoc`.`igaNewestSince`)))';
    }
    /**
     * Give the source back for the images whose branch copy and primary copy
     * are both verified. The main server only.
     *
     * A storage node writes nothing to the database (ADR 0062), so a branch
     * master that is a storage node cannot call handBack(). The main server
     * decides from the verification rows instead. A generation has one
     * manifest, and it is never replaced. Two copies that are Verified at
     * the same generation match the same manifest, so they are equal.
     *
     * One conditional UPDATE for each image, with the conditions of
     * handBack() and more: the group is still the primary one, each of the two
     * groups has one enabled master (#4582), and both masters are verified
     * (_mastersVerifiedCondition()). Any
     * other state keeps the branch as the source: no Image Verify, a failed
     * or an old result, a check that is due, or generation 0.
     *
     * @return string[] The names of the images handed back, by image id.
     */
    public static function handBackVerified(): array
    {
        $rows = self::$DB->query(
            'SELECT `imageGroupAssoc`.`igaImageID` AS `iid`, '
            . '`imageGroupAssoc`.`igaStorageGroupID` AS `gid`, '
            . '`images`.`imageGeneration` AS `gen`, '
            . '`images`.`imageName` AS `name` FROM `imageGroupAssoc` '
            . 'JOIN `images` ON `images`.`imageID` = `imageGroupAssoc`.`igaImageID` '
            . 'WHERE `imageGroupAssoc`.`igaNewest` = 1 '
            . 'AND `images`.`imageGeneration` > 0 '
            . 'ORDER BY `imageGroupAssoc`.`igaImageID` ASC'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $done = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $imageID = (int)$row['iid'];
            $primary = self::_primary(self::_rows($imageID));
            if ($primary < 1 || $primary === (int)$row['gid']) {
                continue;
            }
            self::$DB->query(
                'UPDATE `imageGroupAssoc` '
                . 'JOIN `imageGroupAssoc` `hub` ON '
                . '`hub`.`igaImageID` = `imageGroupAssoc`.`igaImageID` '
                . 'AND `hub`.`igaStorageGroupID` = :hub '
                . 'AND `hub`.`igaPrimary` = 1 '
                . 'JOIN `images` ON '
                . '`images`.`imageID` = `imageGroupAssoc`.`igaImageID` '
                . 'SET `imageGroupAssoc`.`igaNewest` = 0, '
                . '`imageGroupAssoc`.`igaNewestSince` = NULL '
                . 'WHERE `imageGroupAssoc`.`igaImageID` = :image '
                . 'AND `imageGroupAssoc`.`igaStorageGroupID` = :group '
                . 'AND `imageGroupAssoc`.`igaNewest` = 1 '
                . 'AND `images`.`imageGeneration` = :generation '
                . 'AND NOT EXISTS (SELECT 1 FROM `tasks` '
                . 'WHERE `tasks`.`taskImageID` = `images`.`imageID` AND '
                . self::_pendingCaptureCondition() . ') '
                . 'AND ' . self::_mastersVerifiedCondition(
                    '`imageGroupAssoc`.`igaStorageGroupID`'
                )
                . ' AND ' . self::_mastersVerifiedCondition(
                    '`hub`.`igaStorageGroupID`'
                )
                // Not with two masters in one of the groups (#4582).
                . ' AND 2 = (SELECT COUNT(*) FROM `nfsGroupMembers` `n` '
                . 'WHERE `n`.`ngmGroupID` IN '
                . '(`imageGroupAssoc`.`igaStorageGroupID`, `hub`.`igaStorageGroupID`) '
                . "AND `n`.`ngmIsMasterNode` = '1' AND `n`.`ngmIsEnabled` = '1')",
                [],
                [
                    ':hub' => $primary,
                    ':image' => $imageID,
                    ':group' => (int)$row['gid'],
                    ':generation' => (int)$row['gen']
                ]
            );
            if (1 === (int)self::$DB->affectedRows()) {
                $done[$imageID] = (string)$row['name'];
            }
        }
        return $done;
    }
    /**
     * The SQL condition on `imageGroupAssoc` for "the landing is stuck": the
     * flag is 2, igaNewestSince is older than STUCK_AFTER_MINUTES by the
     * database clock, and no capture is pending for the image. The one
     * definition, read by stuckLanding(), stuckLandingImageIDs(),
     * confirmLanding() and usePrimaryCopy().
     *
     * @return string
     */
    private static function _stuckCondition(): string
    {
        return '`imageGroupAssoc`.`igaNewest` = 2 '
            . 'AND `imageGroupAssoc`.`igaNewestSince` IS NOT NULL '
            . 'AND `imageGroupAssoc`.`igaNewestSince` < NOW() - INTERVAL '
            . self::STUCK_AFTER_MINUTES . ' MINUTE '
            . 'AND NOT EXISTS (SELECT 1 FROM `tasks` WHERE '
            . '`tasks`.`taskImageID` = `imageGroupAssoc`.`igaImageID` AND '
            . self::_pendingCaptureCondition() . ')';
    }
    /**
     * The stuck landing of an image, if it has one.
     *
     * @param int $imageID The image.
     *
     * @return array|null group (id), name (group name), node (the name of
     *                    the group's master node) and since (database time
     *                    of the 2), null when the image has no stuck
     *                    landing.
     */
    public static function stuckLanding(int $imageID): ?array
    {
        $rows = self::$DB->query(
            'SELECT `imageGroupAssoc`.`igaStorageGroupID` AS `gid`, '
            . '`imageGroupAssoc`.`igaNewestSince` AS `since`, '
            . '(SELECT `ngName` FROM `nfsGroups` WHERE `ngID` = '
            . '`imageGroupAssoc`.`igaStorageGroupID`) AS `gname`, '
            . '(SELECT `ngmMemberName` FROM `nfsGroupMembers` WHERE '
            . '`ngmGroupID` = `imageGroupAssoc`.`igaStorageGroupID` '
            . 'AND `ngmIsMasterNode` = \'1\' ORDER BY `ngmID` LIMIT 1) '
            . 'AS `node` '
            . 'FROM `imageGroupAssoc` WHERE `imageGroupAssoc`.`igaImageID` = '
            . ':image AND ' . self::_stuckCondition() . ' LIMIT 1',
            [],
            [':image' => $imageID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || count($rows) < 1) {
            return null;
        }
        return [
            'group' => (int)$rows[0]['gid'],
            'name' => (string)$rows[0]['gname'],
            'node' => (string)$rows[0]['node'],
            'since' => (string)$rows[0]['since']
        ];
    }
    /**
     * The images with a stuck landing.
     *
     * @return int[] Image ids, lowest first.
     */
    public static function stuckLandingImageIDs(): array
    {
        $rows = self::$DB->query(
            'SELECT DISTINCT `imageGroupAssoc`.`igaImageID` AS `iid` '
            . 'FROM `imageGroupAssoc` WHERE ' . self::_stuckCondition() . ' '
            . 'ORDER BY `iid` ASC'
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
     * The admin confirms that the branch copy landed: 2 becomes 1, and the
     * image gets a new generation.
     *
     * One conditional UPDATE, only while the landing is still stuck on that
     * group. The branch then hands back like any landed copy, once the
     * primary master's copy is confirmed equal. A landing can be stuck
     * because its generation was not saved. The manifest and the
     * verifications then describe the files of before the capture, so the
     * confirmed copy is a generation of its own.
     *
     * @param int $imageID The image.
     * @param int $groupID The group the admin saw stuck.
     *
     * @return bool Whether a row changed.
     */
    public static function confirmLanding(int $imageID, int $groupID): bool
    {
        self::$DB->query(
            'UPDATE `imageGroupAssoc` JOIN `images` ON '
            . '`images`.`imageID` = `imageGroupAssoc`.`igaImageID` '
            . 'SET `imageGroupAssoc`.`igaNewest` = 1, '
            . '`images`.`imageGeneration` = `images`.`imageGeneration` + 1 '
            . 'WHERE `igaImageID` = :image AND `igaStorageGroupID` = :group '
            . 'AND ' . self::_stuckCondition(),
            [],
            [':image' => $imageID, ':group' => $groupID]
        );
        // One row of each table.
        return 2 === (int)self::$DB->affectedRows();
    }
    /**
     * The admin drops the branch copy: the primary copy is the newest again.
     *
     * One conditional UPDATE clears the flag and its time, only while the
     * landing is still stuck on that group. The primary group is the source
     * again and replication overwrites the branch copy.
     *
     * @param int $imageID The image.
     * @param int $groupID The group the admin saw stuck.
     *
     * @return bool Whether a row changed.
     */
    public static function usePrimaryCopy(int $imageID, int $groupID): bool
    {
        self::$DB->query(
            'UPDATE `imageGroupAssoc` SET `igaNewest` = 0, '
            . '`igaNewestSince` = NULL '
            . 'WHERE `igaImageID` = :image AND `igaStorageGroupID` = :group '
            . 'AND ' . self::_stuckCondition(),
            [],
            [':image' => $imageID, ':group' => $groupID]
        );
        return 1 === (int)self::$DB->affectedRows();
    }
    /**
     * Another host's capture of an image that is queued or running.
     *
     * @param int $imageID       The image.
     * @param int $excludeHostID A host whose own task is not a conflict.
     *
     * @return string|null The name of the host with the capture, null for none.
     */
    public static function activeCapture(
        int $imageID,
        int $excludeHostID = 0
    ): ?string {
        $row = self::_activeCaptureRow($imageID, $excludeHostID);
        return null === $row ? null : (string)$row['hname'];
    }
    /**
     * The host of another capture of an image that is queued or running.
     *
     * Two captures of one image write one folder. Every capture type
     * counts, in the states ImageIntegrity::isBeingCaptured() reads.
     *
     * @param int $imageID       The image.
     * @param int $excludeHostID A host whose own task is not a conflict.
     *
     * @return array|null The host's `hid` and `hname`, both null for a task
     *                    without a host; null when there is no capture.
     */
    private static function _activeCaptureRow(
        int $imageID,
        int $excludeHostID
    ): ?array {
        $rows = self::$DB->query(
            'SELECT `hosts`.`hostID` AS `hid`, `hosts`.`hostName` AS `hname` '
            . 'FROM `tasks` LEFT JOIN `hosts` ON '
            . '`hosts`.`hostID` = `tasks`.`taskHostID` '
            . 'WHERE `tasks`.`taskImageID` = :image AND '
            . self::_pendingCaptureCondition() . ' '
            . 'AND (`tasks`.`taskHostID` IS NULL '
            . 'OR `tasks`.`taskHostID` <> :host) '
            . 'ORDER BY `tasks`.`taskID` ASC LIMIT 1',
            [],
            [':image' => $imageID, ':host' => $excludeHostID]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!is_array($rows) || count($rows) < 1) {
            return null;
        }
        return $rows[0];
    }
    /**
     * Refuse a second capture of an image.
     *
     * The one refusal that Host::createImagePackage() and the group capture
     * arm both call, before anything is written, so the refusal changes
     * nothing. The text names no object that the user may not see: see
     * DeployPolicy::scopedText().
     *
     * @param int    $imageID       The image.
     * @param string $imageName     The image name, for the message.
     * @param int    $excludeHostID The host asking: its own capture is not a
     *                              conflict.
     *
     * @throws \Exception
     * @return void
     */
    public static function assertNoOtherCapture(
        int $imageID,
        string $imageName,
        int $excludeHostID
    ): void {
        $other = self::_activeCaptureRow($imageID, $excludeHostID);
        if (null !== $other) {
            throw new DeployRefused(
                DeployPolicy::scopedText(
                    sprintf(
                        _('Image %1$s already has a capture task (host %2$s). Cancel it first.'),
                        $imageName,
                        (string)$other['hname']
                    ),
                    _('The image already has a capture task on another host. That task must end or be canceled first.'),
                    ['image' => $imageID, 'host' => (int)$other['hid']]
                )
            );
        }
    }
}
