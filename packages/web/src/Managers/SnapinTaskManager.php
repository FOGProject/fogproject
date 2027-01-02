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
use FOG\Items\SnapinTask;
use FOG\Items\Task;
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
     * Moves a live run on: the host task, its job and, when it is given, the
     * snapin task (#3447).
     *
     * @param Task            $Task       The task of the host. Only a
     *                                    snapin-only one is moved.
     * @param SnapinJob       $SnapinJob  The job.
     * @param int             $stateID    The live state they move to.
     * @param SnapinTask|null $SnapinTask The snapin task.
     * @param array           $fields     More fields of the snapin task.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return bool|null As for whileLive().
     */
    public function advance(
        Task $Task,
        SnapinJob $SnapinJob,
        $stateID,
        ?SnapinTask $SnapinTask = null,
        array $fields = []
    ) {
        $date = self::niceDate()->format('Y-m-d H:i:s');
        $taskID = $Task->isSnapinTasking() ? (int)$Task->get('id') : 0;
        return $this->whileLive(
            null === $SnapinTask ? 0 : (int)$SnapinTask->get('id'),
            (int)$SnapinJob->get('id'),
            $taskID,
            static function () use ($Task, $taskID, $SnapinJob, $stateID, $SnapinTask, $fields, $date) {
                if ($taskID > 0
                    && true !== $Task->saveLive(['stateID' => $stateID, 'checkInTime' => $date])
                ) {
                    return false;
                }
                $SnapinJob->load();
                if (!$SnapinJob->set('stateID', $stateID)->save()) {
                    return false;
                }
                if (null === $SnapinTask) {
                    return true;
                }
                $SnapinTask->load();
                foreach ($fields as $key => $value) {
                    $SnapinTask->set($key, $value);
                }
                return (bool)$SnapinTask
                    ->set('checkin', $date)
                    ->set('stateID', $stateID)
                    ->save();
            }
        );
    }
    /**
     * The snapin-only tasks that no job needs when some snapin jobs end
     * (#3447).
     *
     * A task does not name its job, and a host can have several of both: a
     * group tasking adds one of each. So the rule is a count. A host keeps
     * as many active snapin-only tasks as it has open jobs without
     * $jobIDs, and the surplus is the answer. Call it before the jobs end:
     * they stay open when their tasks could not be ended (#3409).
     *
     * The surplus is the task at the place of each job that ends, in the
     * order of _queues(), else the last one. So the task that the host runs
     * now does not end for a job that waits.
     *
     * @param array $jobIDs The jobs that end, of any number of hosts.
     *
     * @return int[] The task ids.
     */
    public function surplusTasks($jobIDs)
    {
        $jobIDs = self::positiveIntIds($jobIDs);
        if (count($jobIDs) < 1) {
            return [];
        }
        list($tasks, $jobs) = $this->_queues(
            'SELECT `sjHostID` AS `host` FROM `snapinJobs`'
            . ' WHERE `sjID` IN (' . implode(',', $jobIDs) . ')'
        );
        $ending = array_flip($jobIDs);
        $surplus = [];
        foreach ($this->_linked('sjID', $jobIDs) as $row) {
            $task = new Task((int)$row['sjTaskID']);
            if ($task->isSnapinTasking() && (int)$task->get('hostID') === (int)$row['sjHostID']) {
                $surplus[] = (int)$row['sjTaskID'];
            }
        }
        foreach ($tasks as $hostID => $hostTasks) {
            $open = $jobs[$hostID] ?? [];
            // The jobs that end, by their place.
            $ends = array_flip(array_intersect_key(array_flip($open), $ending));
            $count = count($hostTasks) - (count($open) - count($ends));
            if ($count < 1) {
                continue;
            }
            $first = array_intersect_key($hostTasks, $ends);
            $rest = array_reverse(array_diff_key($hostTasks, $ends));
            foreach (array_slice(array_merge($first, $rest), 0, $count) as $taskID) {
                $surplus[] = $taskID;
            }
        }
        return $surplus;
    }
    /**
     * The snapin jobs that end when some snapin-only tasks are canceled
     * (#3447): the other direction of surplusTasks().
     *
     * A task ends at most the open job at its own place, and only while the
     * open jobs outnumber the snapin-only tasks that remain: each of those
     * keeps a job. When none remains, every job of _queues() ends. Call it
     * before the tasks end, and give the jobs to cancelJobs() after.
     *
     * The places here go by id: the first task made is for the first job
     * made, so a cancel ends the snapins that the person picked.
     * surplusTasks() goes by name, as Host::loadTask() does: it chooses a
     * task, and that must not be the one the host runs now.
     *
     * @param array $taskIDs The tasks to cancel. Other types are left out.
     *
     * @return array The job ids by host id and task id.
     */
    public function jobsOfTasks($taskIDs)
    {
        $taskIDs = self::positiveIntIds($taskIDs);
        if (count($taskIDs) < 1) {
            return [];
        }
        list($tasks, $jobs) = $this->_queues(
            'SELECT `taskHostID` AS `host` FROM `tasks`'
            . ' WHERE `taskID` IN (' . implode(',', $taskIDs) . ')'
        );
        $canceled = array_flip($taskIDs);
        $ends = [];
        foreach ($this->_linked('sjTaskID', $taskIDs) as $row) {
            $ends[(int)$row['sjHostID']][(int)$row['sjTaskID']][] = (int)$row['sjID'];
        }
        foreach ($tasks as $hostID => $hostTasks) {
            sort($hostTasks);
            $open = $jobs[$hostID] ?? [];
            $places = array_intersect_key(array_flip($hostTasks), $canceled);
            $remain = count($hostTasks) - count($places);
            $room = count($open) - $remain;
            foreach ($places as $taskID => $place) {
                $ends[$hostID][$taskID] = $room > 0 ? array_slice($open, $place, 1) : [];
                $room -= count($ends[$hostID][$taskID]);
            }
            if ($remain < 1) {
                // With the jobs that have no task of their own.
                $last = count($hostTasks) - 1;
                $ends[$hostID][$hostTasks[$last]] = array_slice($open, $last);
            }
        }
        return $ends;
    }
    /**
     * Reads active job associations for exact job or task IDs.
     *
     * @param int[] $ids IDs already normalized by the caller.
     * @return array[]
     */
    private function _linked(string $field, array $ids): array
    {
        $column = $field === 'sjID' ? 'sjID' : 'sjTaskID';
        $live = implode(',', self::getLiveStates());
        return (array)self::$DB->query(
            'SELECT `sjID`, `sjHostID`, `sjTaskID` FROM `snapinJobs`'
            . " WHERE `$column` IN (" . implode(',', $ids) . ')'
            . " AND `sjTaskID` IS NOT NULL AND `sjStateID` IN ($live)"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
    }

    /**
     * Resolves the job of a deploy made before jobs recorded the task ID.
     * A checked-in job belongs to the OS client, and linked jobs are exact.
     */
    public function legacyDeployJob(Task $task, SnapinJob $job): bool
    {
        if ((int)$job->get('stateID') !== (int)self::getQueuedState()) {
            return false;
        }
        $hostID = (int)$task->get('hostID');
        [$tasks, $jobs] = $this->_queues('SELECT ' . $hostID . ' AS `host`');
        if (!$tasks) {
            return true;
        }
        $open = $jobs[$hostID] ?? [];
        return count($open) > count($tasks[$hostID] ?? [])
            && (int)reset($open) === (int)$job->get('id');
    }

    /**
     * The active snapin-only tasks and the open snapin jobs of hosts, each in
     * the order in which the host takes them, as Host::loadTask() and
     * Host::loadSnapinjob() read them.
     *
     * The job of a live deploy is left out: no snapin-only task is for it. A
     * deploy cancels all older jobs before it makes its own, so its job is
     * the oldest one. A job does not name its task, so a deploy counts as
     * having one only when there are more open jobs than snapin-only tasks.
     *
     * @param string $hostSql The query for the hosts, in a column `host`.
     *
     * @return array [task ids by host id, job ids by host id]
     */
    private function _queues($hostSql)
    {
        $read = static function ($sql) {
            return (array)self::$DB->query($sql)
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
        };
        $hosts = self::positiveIntIds(array_column($read($hostSql), 'host'));
        if (count($hosts) < 1) {
            return [[], []];
        }
        $hosts = implode(',', $hosts);
        $live = implode(',', self::getLiveStates());
        $tasks = [];
        foreach ($read(
            'SELECT `taskID`, `taskHostID` FROM `tasks`'
            . " WHERE `taskHostID` IN ($hosts) AND `taskStateID` IN ($live)"
            . ' AND `taskTypeID` IN (' . implode(',', TaskType::SNAPINTASKS) . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM `snapinJobs` WHERE `sjTaskID` = `taskID`)'
            . ' ORDER BY `taskCreateTime`, `taskID`'
        ) as $row) {
            $tasks[(int)$row['taskHostID']][] = (int)$row['taskID'];
        }
        $jobs = [];
        if (count($tasks) > 0) {
            foreach ($read(
                'SELECT `sjID`, `sjHostID` FROM `snapinJobs`'
                . " WHERE `sjHostID` IN ($hosts) AND `sjStateID` IN ($live)"
                . ' AND `sjTaskID` IS NULL ORDER BY `sjID`'
            ) as $row) {
                $jobs[(int)$row['sjHostID']][] = (int)$row['sjID'];
            }
        }
        if (count($jobs) > 0) {
            foreach ($read(
                'SELECT DISTINCT `taskHostID` FROM `tasks`'
                . " WHERE `taskHostID` IN ($hosts) AND `taskStateID` IN ($live)"
                . ' AND `taskTypeID` IN (' . implode(',', TaskType::deployIDs()) . ')'
                . ' AND NOT EXISTS (SELECT 1 FROM `snapinJobs` WHERE `sjTaskID` = `taskID`)'
            ) as $row) {
                $hostID = (int)$row['taskHostID'];
                if (count($jobs[$hostID] ?? []) > count($tasks[$hostID] ?? [])) {
                    array_shift($jobs[$hostID]);
                }
            }
        }
        return [$tasks, $jobs];
    }
    /**
     * Cancels snapin jobs and their snapin tasks, and no task of a host.
     *
     * For a cancel that starts at the task: cancel() would look for a task to
     * end with each job. What had already ended keeps its state (#3447).
     *
     * @param array $jobIDs The jobs.
     *
     * @return bool False when a write failed.
     */
    public function cancelJobs($jobIDs)
    {
        $jobIDs = self::positiveIntIds($jobIDs);
        if (count($jobIDs) < 1) {
            return true;
        }
        $live = self::getLiveStates();
        $canceled = self::getCancelledState();
        $done = $this->update(
            ['jobID' => $jobIDs, 'stateID' => $live],
            '',
            ['complete' => self::storageNow(), 'stateID' => $canceled]
        );
        return (new SnapinJobManager())->update(
            ['id' => $jobIDs, 'stateID' => $live],
            '',
            ['stateID' => $canceled]
        ) && $done;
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
            unset($jobID, $jobCount);
        }
        /**
         * Cancel tasks if they are snapin only tasks. First, so that a job
         * stays open while its task could not be canceled (#3409).
         */
        $fileHosts = [];
        if (!(new TaskManager())->cancelTaskRows(
            $this->surplusTasks($snapinJobIDs),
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
