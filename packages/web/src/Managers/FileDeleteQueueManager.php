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
        $notComplete = self::fastmerge(
            (array)self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $findWhere = [
            'id' => (array)$filedeletequeueids,
            'stateID' => $notComplete
        ];
        $this->update(
            $findWhere,
            '',
            [
                'completedTime' => self::storageNow(),
                'stateID' => $canceled
            ]
        );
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
        $completed = self::getCompleteState();
        $notComplete = self::fastmerge(
            (array)self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $findWhere = [
            'id' => (array)$filedeletequeueids,
            'stateID' => $notComplete,
        ];
        $this->update(
            $findWhere,
            '',
            [
                'completedTime' => self::storageNow(),
                'stateID' => $completed
            ]
        );
    }
    /**
     * Marks a row in progress, only while it is still queued or in progress.
     * One statement, so a cancel and this claim cannot both win. A row that
     * is in progress already is one that a stopped worker left.
     *
     * @param int $id the queue row id
     *
     * @throws \PDOException when the row cannot be read: nothing is deleted
     *
     * @return bool whether the caller may delete the files of the row
     */
    public function claim($id)
    {
        $progress = (int)self::getProgressState();
        $statement = self::$DB->link()->prepare(
            'UPDATE `fileDeleteQueue` SET `fdqState` = ? WHERE `fdqID` = ? AND `fdqState` IN ('
            . implode(',', array_map('intval', (array)self::getQueuedStates())) . ')'
        );
        $statement->execute([$progress, (int)$id]);
        if (1 === $statement->rowCount()) {
            return true;
        }
        $statement = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqID` = ? AND `fdqState` = ?'
        );
        $statement->execute([(int)$id, $progress]);
        return 1 === (int)$statement->fetchColumn();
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
     * @param string[] $files      the file names the upload writes
     * @param int      $group      the storage group of the upload
     * @param string   $ip         the address of the upload's node
     * @param string   $snapinpath the snapin path of the upload's node
     *
     * @throws \PDOException when the queue cannot be read or written
     *
     * @return string|null the first file whose delete is in progress, or null
     */
    public function releaseSnapinFiles(
        array $files,
        int $group,
        string $ip,
        string $snapinpath
    ): ?string {
        // This file at this place. BINARY: the node's disk knows letter case
        // and the collation does not. The place is the one of
        // Snapin::fileNamedAtLocation().
        $where = "LOWER(`fdqPathType`) = 'snapin' "
            . "AND BINARY TRIM(LEADING '/' FROM `fdqPathName`) = BINARY :file "
            . 'AND (`fdqStorageGroupID` = :group OR EXISTS ('
            . 'SELECT 1 FROM `nfsGroupMembers` `n` '
            . 'WHERE `n`.`ngmGroupID` = `fdqStorageGroupID` '
            . 'AND `n`.`ngmHostname` = :ip '
            . "AND TRIM(BOTH '/' FROM `n`.`ngmSnapinPath`) = :path))";
        $place = [
            ':group' => $group,
            ':ip' => $ip,
            ':path' => trim($snapinpath, '/')
        ];
        foreach ($files as $file) {
            if ($this->_deleteRuns($where, $place + [':file' => $file])) {
                return $file;
            }
        }
        // The state is in the WHERE, so a row the worker just took is not
        // marked canceled here. The second look below finds it.
        $statement = self::$DB->link()->prepare(
            'UPDATE `fileDeleteQueue` SET `fdqState` = :canceled, '
            . '`fdqCompletedDate` = :completed WHERE `fdqState` IN ('
            . implode(',', array_map('intval', (array)self::getQueuedStates()))
            . ') AND ' . $where
        );
        foreach ($files as $file) {
            $statement->execute(
                $place + [
                    ':file' => $file,
                    ':canceled' => (int)self::getCancelledState(),
                    ':completed' => self::storageNow()
                ]
            );
        }
        foreach ($files as $file) {
            if ($this->_deleteRuns($where, $place + [':file' => $file])) {
                return $file;
            }
        }
        return null;
    }
    /**
     * Whether a row that matches is in progress. Impure: the worker changes
     * the answer between two calls.
     *
     * @param string $where the condition of releaseSnapinFiles()
     * @param array  $place its parameters
     *
     * @phpstan-impure
     *
     * @return bool
     */
    private function _deleteRuns(string $where, array $place): bool
    {
        $statement = self::$DB->link()->prepare(
            'SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqState` = '
            . (int)self::getProgressState() . ' AND ' . $where
        );
        $statement->execute($place);
        $count = (int)$statement->fetchColumn();
        $statement->closeCursor();
        return $count > 0;
    }
}
