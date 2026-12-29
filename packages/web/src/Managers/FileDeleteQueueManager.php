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
use FOG\Items\StorageNode;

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
    /**
     * Takes back the queued deletes of snapin files that are about to be
     * uploaded again.
     *
     * An upload with no snapin row (Snapin::uploadFilesToNode()) gives
     * FOGFileDeleter nothing that names the new file, so a delete queued for
     * an older snapin of the same name would remove it, hours later. An upload
     * with a row can still lose its file when the worker read the names just
     * before that row was saved.
     *
     * Every row counts, whoever asks: a direct query, not Route::getIds(),
     * which narrows to the caller's sites. An error is thrown, so that
     * nothing is uploaded when the queue cannot be read.
     *
     * A delete that already runs cannot be stopped: cancel() would mark its
     * row and the worker would still remove the file. So this refuses then.
     * It looks at every file before it cancels the first row, so a refusal
     * leaves the queue as it was. Only a row that the worker takes in between
     * is found by the second look.
     *
     * A row that Recently Deleted holds stays: its entry still needs it, and
     * claim() does not take it. Ask heldSnapinFile() first: the row would
     * delete the new file when its entry goes.
     *
     * Two storage nodes can use one snapin folder, and FOG cannot see that. So
     * a waiting delete is canceled in every storage group, with the names
     * compared as in Snapin::fileNamedAnywhere() (#4177). A file can then stay
     * behind on a separate node. A running delete refuses only at the place of
     * the upload: it must not stop an upload to another node.
     *
     * @param string[] $files  the file names the upload writes
     * @param int[]    $groups the storage groups with a node at the place of
     *                         the upload (StoragePaths::snapinPlaces()), for
     *                         the refusal
     *
     * @throws \PDOException when the queue cannot be read or written
     *
     * @return string|null the first file whose delete is in progress, or null
     */
    public function releaseSnapinFiles(array $files, array $groups): ?string
    {
        $where = self::_snapinWhere($groups);
        $running = '`f`.`fdqState` = ' . (int)self::getProgressState();
        foreach ($files as $file) {
            if ($this->_rowMatches($running, $where, $file)) {
                return $file;
            }
        }
        $canceled = (int)self::getCancelledState();
        $waiting = '`f`.`fdqState` IN (' . implode(',', array_map('intval', (array)self::getQueuedStates()))
            . ') AND NOT (' . self::HELD . ')';
        // PHP compares the names: no SQL function does it as plainPath() does.
        $names = array_map([StorageNode::class, 'plainPath'], $files);
        $rows = self::$DB->link()->prepare(
            'SELECT `f`.`fdqID`, `f`.`fdqPathName` FROM `fileDeleteQueue` `f`'
            . " WHERE LOWER(`f`.`fdqPathType`) = 'snapin' AND " . $waiting
        );
        $rows->execute();
        $ids = [];
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name)) {
            if (in_array(StorageNode::plainPath((string)$name), $names, true)) {
                $ids[] = (int)$id;
            }
        }
        // The state is in the WHERE, so a row the worker just took is not
        // marked canceled here. The second look below finds it.
        $cancel = self::$DB->link()->prepare(
            'UPDATE `fileDeleteQueue` `f` SET `f`.`fdqState` = ' . $canceled . ', '
            . '`f`.`fdqCompletedDate` = :completed WHERE `f`.`fdqID` = :id AND ' . $waiting
        );
        // The targets of a canceled row go with it, as in finish().
        $forget = self::$DB->link()->prepare(
            'DELETE `t` FROM `fileDeleteTargets` `t` JOIN `fileDeleteQueue` `f` ON `f`.`fdqID` = `t`.`fdtQueueID`'
            . ' WHERE `f`.`fdqState` = ' . $canceled . ' AND `f`.`fdqID` = :id'
        );
        self::$DB->transaction(static function () use ($ids, $cancel, $forget): void {
            foreach ($ids as $id) {
                $cancel->execute([':id' => $id, ':completed' => self::storageNow()]);
                $forget->execute([':id' => $id]);
            }
        });
        foreach ($files as $file) {
            if ($this->_rowMatches($running, $where, $file)) {
                return $file;
            }
        }
        return null;
    }
    /**
     * The first of these snapin files whose queued delete Recently Deleted
     * holds.
     *
     * Snapin::assertFileFree() finds most of them by the saved copy of the
     * entry. An entry with a damaged copy names no file there, but its row
     * here still does, and it deletes the file when the entry is purged.
     *
     * @param string[] $files  the file names the upload writes
     * @param int[]    $groups as for releaseSnapinFiles()
     *
     * @throws \PDOException when the queue cannot be read
     *
     * @return string|null
     */
    public function heldSnapinFile(array $files, array $groups): ?string
    {
        $where = self::_snapinWhere($groups);
        foreach ($files as $file) {
            if ($this->_rowMatches(self::HELD, $where, $file)) {
                return $file;
            }
        }
        return null;
    }
    /**
     * The condition on a queue row `f` for one snapin file, :file, at a place.
     *
     * @param int[] $groups the storage groups with a node at the place
     *
     * @return string
     */
    private static function _snapinWhere(array $groups): string
    {
        // BINARY: the node's disk knows letter case and the collation does not.
        return "LOWER(`f`.`fdqPathType`) = 'snapin' "
            . "AND BINARY TRIM(LEADING '/' FROM `f`.`fdqPathName`) = BINARY :file "
            . 'AND `f`.`fdqStorageGroupID` IN (' . implode(',', array_map('intval', $groups)) . ')';
    }
    /**
     * Whether a row for this file meets a condition. Impure: the worker
     * changes the answer between two calls.
     *
     * @param string $condition the condition on the row `f`
     * @param string $where     _snapinWhere()
     * @param string $file      the file name
     *
     * @phpstan-impure
     *
     * @return bool
     */
    private function _rowMatches(string $condition, string $where, string $file): bool
    {
        $statement = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `fileDeleteQueue` `f` WHERE ' . $condition . ' AND ' . $where
        );
        $statement->execute([':file' => $file]);
        $count = (int)$statement->fetchColumn();
        $statement->closeCursor();
        return $count > 0;
    }
}
