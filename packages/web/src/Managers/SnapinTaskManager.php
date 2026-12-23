<?php
/**
 * Snapin Task Manager mass management class
 *
 * PHP version 7.4+
 *
 * @category SnapinTaskManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Boot\UbootTftpSync;
use FOG\Items\SnapinJob;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\Webhook\Outbox;

/**
 * Snapin Task Manager mass management class
 *
 * @category SnapinTaskManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinTaskManager extends FOGManagerController
{
    /**
     * Runs $save while a snapin run is locked and live (#3447).
     *
     * For a write that a client's request makes: it must not bring back what
     * a cancel ended after the request loaded it. The rows are read under a
     * row lock, in the transaction of $save. The host task is first, because
     * a cancel ends it first. An id of 0 is a row that is not part of the run.
     *
     * The transaction can run more than once (PDODB::retryTransaction()), so
     * $save loads each object again before it sets a field, and it may only
     * write to the database.
     *
     * @param int      $snapinTaskID The snapin task.
     * @param int      $jobID        Its snapin job.
     * @param int      $taskID       The host task that runs the job.
     * @param callable $save         Does the saves; returns true when they worked.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null True when $save worked, false when a row had already
     *                   ended, null when the write failed.
     */
    public function whileLive($snapinTaskID, $jobID, $taskID, callable $save)
    {
        $live = implode(',', self::getLiveStates());
        $run = static function () use ($snapinTaskID, $jobID, $taskID, $save, $live) {
            if ($taskID > 0
                && count((new TaskManager())->lockLive($taskID)) < 1
            ) {
                return false;
            }
            $locks = [
                'SELECT `sjID` FROM `snapinJobs` WHERE `sjID` = :id'
                . " AND `sjStateID` IN ($live) FOR UPDATE" => (int)$jobID,
                'SELECT `stID` FROM `snapinTasks` WHERE `stID` = :id'
                . " AND `stState` IN ($live) FOR UPDATE" => (int)$snapinTaskID
            ];
            foreach ($locks as $sql => $id) {
                if ($id < 1) {
                    continue;
                }
                $rows = self::$DB->query($sql, [], [':id' => $id])
                    ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                    ->get();
                if (count((array)$rows) < 1) {
                    return false;
                }
            }
            if (!$save()) {
                // Thrown, so that nothing of this run is committed.
                throw new \PDOException('the save was refused');
            }
            return true;
        };
        try {
            return self::$DB->retryTransaction($run);
        } catch (\PDOException $e) {
            Outbox::notSaved(
                $e,
                sprintf(
                    'Snapin job %d, snapin task %d was not saved',
                    (int)$jobID,
                    (int)$snapinTaskID
                )
            );
            return null;
        }
    }
    /**
     * Ends a snapin job, unless it has already ended (#3447).
     *
     * @param SnapinJob $SnapinJob The job. It holds the stored state after.
     * @param int       $stateID   The end state.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null As for whileLive().
     */
    public function endJob(SnapinJob $SnapinJob, $stateID)
    {
        $ended = $this->whileLive(
            0,
            (int)$SnapinJob->get('id'),
            0,
            static function () use ($SnapinJob, $stateID) {
                $SnapinJob->load();
                return (bool)$SnapinJob->set('stateID', $stateID)->save();
            }
        );
        if (false === $ended) {
            $SnapinJob->load();
        }
        return $ended;
    }
    /**
     * The active snapin-only task of a host that runs a snapin job.
     *
     * A host runs its active job (Host::loadSnapinjob()). For a job that has
     * ended, or that is not the one the host runs, the task belongs to
     * another job, and the answer is 0 (#3447). Call it before the job ends.
     *
     * @param int $jobID The snapin job.
     *
     * @return int The task id, or 0.
     */
    public function hostTask($jobID)
    {
        // get('host') is a string when the host row is gone.
        $Host = (new SnapinJob($jobID))->get('host');
        if (!is_object($Host) || !$Host->isValid()
            || (int)$Host->get('snapinjob')->get('id') !== (int)$jobID
        ) {
            return 0;
        }
        $Task = $Host->get('task');
        if (!is_object($Task) || !$Task->isValid()
            || !in_array($Task->get('typeID'), TaskType::SNAPINTASKS)
        ) {
            return 0;
        }
        return (int)$Task->get('id');
    }
    /**
     * Cancels the passed tasks
     *
     * A snapin task or a job that had already ended keeps its state (#3447).
     *
     * @param mixed       $snapintaskids the ids to cancel
     * @param string|null $authSource    As for TaskManager::auditCancel().
     *
     * @return bool
     */
    public function cancel($snapintaskids, $authSource = null)
    {
        /**
         * Setup our finders
         */
        $findWhere = [
            'id' => (array)$snapintaskids
        ];
        /**
         * Get our canceled state id
         */
        $canceled = self::getCancelledState();
        /**
         * Get any snapin job IDs
         */
        $snapinJobIDs = Route::getIds(
            'snapintask',
            $findWhere,
            'jobID'
        );
        /**
         * Get our queued/in progress states
         */
        $queuedStates = self::fastmerge(
            (array) self::getQueuedStates(),
            (array) self::getProgressState()
        );
        /**
         * Update our entry to be canceled
         */
        $this->update(
            $findWhere + ['stateID' => $queuedStates],
            '',
            [
                'stateID' => $canceled,
                'complete'=> self::storageNow()
            ]
        );
        $hostTasksToCancel = [];
        /**
         * Iterate our jobID's to find out if
         * the job needs to be canceled or not
         */
        foreach ((array)$snapinJobIDs as $i => &$jobID) {
            /**
             * Get the snapin task count
             */
            $jobCount = Route::getCount(
                'snapintask',
                [
                    'jobID' => $jobID,
                    'stateID' => $queuedStates
                ]
            );
            /**
             * If we still have tasks start with the next job ID.
             */
            if ($jobCount > 0) {
                unset($snapinJobIDs[$i]);
                continue;
            }
            $hostTask = $this->hostTask($jobID);
            if ($hostTask > 0) {
                $hostTasksToCancel[] = $hostTask;
            }
            unset($jobID, $jobCount);
        }
        /**
         * Cancel tasks if they are snapin only tasks. First, so that a job
         * stays open while its task could not be canceled (#3409).
         */
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows(
            $hostTasksToCancel,
            $fileHosts,
            $authSource
        )) {
            return false;
        }
        /**
         * Only remove snapin jobs if we have any to remove
         */
        $saved = true;
        if (count($snapinJobIDs ?: []) > 0) {
            $saved = (new SnapinJobManager())
                ->update(
                    [
                        'id' => (array)$snapinJobIDs,
                        'stateID' => $queuedStates
                    ],
                    '',
                    ['stateID' => $canceled]
                );
        }
        UbootTftpSync::removeMany($fileHosts);
        return $saved;
    }
}
