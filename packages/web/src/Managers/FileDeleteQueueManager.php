<?php
/**
 * File Delete Queue handler class (informative).
 *
 * PHP version 7.4+
 *
 * @category FileDeleteQueueManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * File Delete Queue handler class (informative).
 *
 * @category FileDeleteQueueManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FileDeleteQueueManager extends FOGManagerController
{
    /**
     * A queue row `f` that Recently Deleted holds (#3158): its hold names an
     * entry that still exists. heldIDs() reads it; claim() takes its negation.
     */
    const HELD = '`f`.`fdqHoldDoID` IS NOT NULL AND EXISTS (SELECT 1 FROM `deletedObjects` `d`'
        . ' WHERE `d`.`doID` = `f`.`fdqHoldDoID`)';
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'fileDeleteQueue';
    /**
     * Cancels the passed tasks
     *
     * @param mixed $filedeletequeueids the ids to cancel
     *
     * @return void
     */
    public function cancel($filedeletequeueids)
    {
        $canceled = self::getCancelledState();
        $this->finish($filedeletequeueids, (int)$canceled);
    }

    private function finish($ids, int $state): void
    {
        $ids = array_values(array_map('intval', (array)$ids));
        if (!$ids) {
            return;
        }
        $notComplete = self::fastmerge(
            (array)self::getQueuedStates(),
            (array)self::getProgressState()
        );
        self::$DB->transaction(function () use ($ids, $state, $notComplete): void {
            $this->update(
                ['id' => $ids, 'stateID' => $notComplete],
                '',
                ['completedTime' => self::storageNow(), 'stateID' => $state]
            );
            $query = self::$DB->link()->prepare(
                'DELETE t FROM fileDeleteTargets t JOIN fileDeleteQueue q ON q.fdqID = t.fdtQueueID'
                . ' WHERE q.fdqState = ? AND q.fdqID IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            );
            $query->execute(array_merge([$state], $ids));
        });
    }

    /** Null denotes legacy work, while an empty array completes a bound row. */
    public function pendingTargets(int $id): ?array
    {
        $query = self::$DB->link()->prepare(
            'SELECT q.fdqTargetsBound, t.fdtNodeID, t.fdtPoolID, t.fdtUUID, t.fdtRoot'
            . ' FROM fileDeleteQueue q LEFT JOIN fileDeleteTargets t ON t.fdtQueueID = q.fdqID AND t.fdtDone IS NULL'
            . ' WHERE q.fdqID = ? AND q.fdqState = ? ORDER BY t.fdtNodeID'
        );
        $query->execute([$id, self::getProgressState()]);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return [];
        }
        return !(int)$rows[0]['fdqTargetsBound'] ? null : (null === $rows[0]['fdtNodeID'] ? [] : $rows);
    }

    public function finishTarget(int $id, int $nodeID): void
    {
        $query = self::$DB->link()->prepare(
            'UPDATE fileDeleteTargets SET fdtDone = ? WHERE fdtQueueID = ? AND fdtNodeID = ? AND fdtDone IS NULL'
        );
        $query->execute([self::storageNow(), $id, $nodeID]);
    }
    /**
     * The rows of these ids that Recently Deleted holds (#3158): a hold that
     * names an entry that still exists. A hold that names a gone entry is
     * released, for a server without the foreign key that clears it.
     *
     * @param int[] $ids the queue row ids
     *
     * @throws \PDOException when the hold cannot be read: the caller deletes
     *                       nothing (fails closed)
     *
     * @return array id => true
     */
    public function heldIDs(array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $st = self::$DB->link()->prepare(
            'SELECT `f`.`fdqID` FROM `fileDeleteQueue` `f`'
            . ' WHERE `f`.`fdqID` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'
            . ' AND ' . self::HELD
        );
        $st->execute($ids);
        return array_fill_keys(array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN)), true);
    }
    /**
     * Marks a row in progress, only while it is still queued and not held
     * (#3158). One statement, so a restore that cancels the row and this
     * claim cannot both win.
     *
     * @param int $id the queue row id
     *
     * @throws \PDOException when the row cannot be read: the caller deletes
     *                       nothing (fails closed)
     *
     * @return bool whether this caller now holds the row
     */
    public function claim($id)
    {
        $queued = array_values(array_map('intval', (array)self::getQueuedStates()));
        $st = self::$DB->link()->prepare(
            'UPDATE `fileDeleteQueue` `f` SET `f`.`fdqState` = ?'
            . ' WHERE `f`.`fdqID` = ? AND `f`.`fdqState` IN ('
            . implode(',', array_fill(0, count($queued), '?')) . ')'
            . ' AND NOT (' . self::HELD . ')'
        );
        $st->execute(array_merge([(int)self::getProgressState(), (int)$id], $queued));
        return 1 === $st->rowCount();
    }
    /**
     * Completes the passed tasks
     *
     * @param mixed $filedeletequeueids the ids to complete
     *
     * @return void
     */
    public function complete($filedeletequeueids)
    {
        $this->finish($filedeletequeueids, (int)self::getCompleteState());
    }
}
