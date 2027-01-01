<?php
/**
 * Task manager class.
 *
 * PHP version 7.4+
 *
 * @category TaskManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;
use FOG\Boot\UbootTftpSync;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Items\MulticastSession;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\TaskHandling\BootToken;
use FOG\Webhook\Outbox;

/**
 * Task manager class.
 *
 * @category TaskManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class TaskManager extends FOGManagerController
{
    /**
     * Inserts task rows. The pool of a capture is no field of the model that
     * a caller can read (Task::__construct()), so its column is named here.
     *
     * @param array       $fields the field names
     * @param array       $values the rows
     * @param string|null $table  another table, null for tasks
     *
     * @return array as FOGManagerController::insertBatch()
     */
    public function insertBatch($fields, $values, $table = null)
    {
        $this->databaseFields['capturePathID'] = Task::CAPTURE_POOL_COLUMN;
        return parent::insertBatch($fields, $values, $table);
    }
    /**
     * Sets Shutdown after deploy for the selected tasks (#2286).
     *
     * Only live tasks of the imaging types change: Queued, Checked In and
     * In Progress (TaskState::getLiveStates()), deploy and capture, which
     * FOS completes through the reply that carries the flag. The ids are read
     * through the router, so a task outside the user's site scope is left
     * out. Each distinct type of the tasks that would change goes through the
     * task type gate, and one refused type changes nothing.
     *
     * @param array    $taskids  The selected task ids.
     * @param bool     $shutdown Shut the hosts down after the deploy.
     *
     * @throws \Exception 403 when a type may not be tasked by the user.
     *
     * @return int How many tasks changed.
     */
    public function setShutdown($taskids, $shutdown)
    {
        // With no id there is no task to change, so nothing is read.
        $ids = array_values(array_filter(array_map('intval', (array)$taskids)));
        if (count($ids) < 1) {
            return 0;
        }
        $rows = (array)Route::getIds(
            'task',
            [
                'id' => $ids,
                'stateID' => self::getLiveStates(),
                'typeID' => TaskType::imagingIDs()
            ],
            ['id', 'typeID']
        );
        $types = [];
        foreach ($rows as $row) {
            $types[(int)$row['typeID']] = true;
        }
        foreach (array_keys($types) as $typeID) {
            Authorization::assertTaskType($typeID, 'task');
        }
        $ids = array_map(
            function ($row) {
                return (int)$row['id'];
            },
            $rows
        );
        if (count($ids) < 1) {
            return 0;
        }
        $this->update(
            ['id' => $ids],
            '',
            ['shutdown' => $shutdown ? 1 : 0]
        );
        return count($ids);
    }
    /**
     * Cancels the specified tasks.
     *
     * Only a task that this call moved gets its host token reset (see
     * resetHostTokens()) and its snapin job canceled. A task that ended first,
     * by its checkout for example, keeps both, and its place in its session
     * (#3436).
     *
     * A snapin-only task takes its job with it, if no other task needs it
     * (SnapinTaskManager::jobsOfTasks()). A deploy takes every open snapin
     * job of its host, and the snapin-only tasks with them. A task of another
     * type has no snapins, and leaves those of the host alone.
     *
     * @param array $taskids The tasks to cancel.
     *
     * @return bool False when a task, or the snapin job or the session it
     *              leaves behind, could not be canceled. A task that already
     *              ended is not a failure.
     */
    public function cancel($taskids)
    {
        $notComplete = self::_liveStates();
        // Both before a task ends: a place is among the active ones.
        $jobsOfTasks = (new SnapinTaskManager())->jobsOfTasks($taskids);
        $allJobHosts = $this->_hostsOfDeploys($taskids);
        // A task that could not be canceled keeps its snapin job and its
        // session, so the next cancel finds all of them (#3409).
        // $hostIDs takes the hosts of the tasks this call moved. A hostless
        // task has none: no host to reset and no PXE file.
        $hostIDs = [];
        if (!$this->cancelTaskRows($taskids, $hostIDs)) {
            return false;
        }
        // A task an earlier call canceled is taken again here: the end of its
        // session can have failed then (#3409).
        $taskids = $this->_canceledAmong($taskids);
        if (count($taskids) < 1) {
            return true;
        }
        $this->resetHostTokens($hostIDs);
        $allJobHosts = array_values(array_intersect($hostIDs, $allJobHosts));
        // The jobs at the places of the snapin-only tasks.
        $pairedJobs = [];
        $isCanceled = array_flip($taskids);
        foreach (array_diff($hostIDs, $allJobHosts) as $hostID) {
            foreach (array_intersect_key($jobsOfTasks[$hostID] ?? [], $isCanceled) as $jobIDs) {
                foreach ($jobIDs as $jobID) {
                    $pairedJobs[] = $jobID;
                }
            }
        }
        $findWhere = [
            'hostID' => $allJobHosts,
            'stateID' => $notComplete
        ];
        $SnapinJobIDs = Route::getIds(
            'snapinjob',
            $findWhere
        );
        $findWhere = [
            'stateID' => $notComplete,
            'jobID' => $SnapinJobIDs
        ];
        $SnapinTaskIDs = Route::getIds(
            'snapintask',
            $findWhere
        );
        $findWhere = ['taskID' => $taskids];
        $MulticastSessionAssocIDs = Route::getIds(
            'multicastsessionassociation',
            $findWhere
        );
        $MulticastSessionIDs = Route::getIds(
            'multicastsessionassociation',
            $findWhere,
            'msID'
        );
        $findNew = [
            'stateID' => $notComplete,
            'id' => $MulticastSessionIDs
        ];
        $MulticastSessionIDs = Route::getIds(
            'multicastsession',
            $findNew
        );
        // How many hosts each session loses, counted before the rows go.
        $removedFrom = [];
        foreach ((array)$MulticastSessionIDs as $msID) {
            $removedFrom[$msID] = count(
                (array)Route::getIds(
                    'multicastsessionassociation',
                    [
                        'msID' => $msID,
                        'taskID' => $taskids
                    ],
                    'taskID'
                )
            );
        }
        if (count($MulticastSessionAssocIDs ?: [])) {
            Route::deletemass(
                'multicastsessionassociation',
                ['id' => $MulticastSessionAssocIDs]
            );
        }
        if (count($SnapinTaskIDs ?: [])) {
            (new SnapinTaskManager())->cancel($SnapinTaskIDs);
        }
        $done = (new SnapinTaskManager())->cancelJobs($pairedJobs);
        // The result of the job cancel covers the snapin tasks above: it
        // tries again what that one could not do.
        if (count($SnapinJobIDs ?: [])) {
            $done = (new SnapinJobManager())->cancel($SnapinJobIDs) && $done;
        }
        // Decided per session. One count across every session meant a bulk
        // cancel that emptied one session but not another canceled neither.
        // A session that keeps hosts, or still expects machines to join by
        // name, keeps running with fewer hosts -- the same rule as
        // Task::cancel(). Issues #1903, #1922.
        $emptied = [];
        foreach ((array)$MulticastSessionIDs as $msID) {
            $Session = new MulticastSession($msID);
            // A session that completed stays Complete (#3508).
            if (!MulticastSession::isActive($Session->get('stateID'))) {
                continue;
            }
            if ($Session->removeExpectedClients($removedFrom[$msID]) < 1
                && count($Session->getAssociatedTaskIDs()) < 1
            ) {
                $emptied[] = $msID;
            }
        }
        if (count($emptied)) {
            $done = (new MulticastSessionManager())->cancel($emptied) && $done;
        }
        self::_removeFiles($hostIDs);
        return $done;
    }
    /**
     * Gives the hosts of canceled tasks a new token and frees their lock.
     *
     * Every cancel of a task that FOS can run calls it, each only for the
     * hosts of the tasks that the call itself ended (#4701). Call it after
     * the transaction and the locks of the caller.
     *
     * A host that still has a live task that FOS can run keeps its token and
     * lock: that task can be between hostgetkey.php and hostinfo.php, and a
     * PXE capture then stops. A snapin-only task does not run in FOS.
     *
     * @param int[] $hostIDs The hosts. A hostless task has none.
     *
     * @return void
     */
    public function resetHostTokens(array $hostIDs): void
    {
        $hostIDs = self::positiveIntIds($hostIDs);
        if (count($hostIDs) < 1) {
            return;
        }
        // The tasks are canceled by now, so a refused reset does not fail the
        // cancel. The log names the host (#3436).
        $notReset = 'The host token was not reset after a cancel, host %s';
        try {
            // Plain SQL: Route::getIds() would add the caller's site scope,
            // and could miss the other task.
            $busy = self::$DB->query(
                'SELECT DISTINCT `taskHostID` FROM `tasks`'
                . ' WHERE `taskHostID` IN (' . implode(',', $hostIDs) . ')'
                . ' AND `taskStateID` IN ('
                . implode(',', array_map('intval', self::_liveStates())) . ')'
                . ' AND `taskTypeID` NOT IN ('
                . implode(',', TaskType::SNAPINTASKS) . ')'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            if (self::$DB->error) {
                throw new \PDOException((string)self::$DB->error);
            }
        } catch (\PDOException $e) {
            Outbox::notSaved($e, sprintf($notReset, implode(', ', $hostIDs)));
            return;
        }
        $hostIDs = array_diff(
            $hostIDs,
            self::positiveIntIds(array_column((array)$busy, 'taskHostID'))
        );
        foreach ($hostIDs as $hostID) {
            $fault = sprintf($notReset, $hostID);
            try {
                // One update for each host: update() writes every row that it
                // gets to every host that it finds.
                if (!(new HostManager())->update(
                    ['id' => $hostID],
                    '',
                    [
                        'token' => self::createSecToken(),
                        'tokenlock' => false,
                        'tokenlocktime' => 0
                    ]
                )) {
                    self::logFault($fault);
                }
            } catch (\PDOException $e) {
                // update() throws only inside a caller's transaction.
                Outbox::notSaved($e, $fault);
            }
        }
    }
    /**
     * Refreshes the U-Boot files of hosts. An image delete cancels inside its
     * transaction, so the files wait for the COMMIT (#3402).
     *
     * @param array $hostIDs The hosts.
     *
     * @return void
     */
    private static function _removeFiles(array $hostIDs): void
    {
        $removeFiles = static function () use ($hostIDs): void {
            UbootTftpSync::removeMany($hostIDs);
        };
        if (!PDODB::afterCommit($removeFiles)) {
            $removeFiles();
        }
    }
    /**
     * Cancels the task rows themselves, with what a canceled task owes.
     *
     * The state, one task.canceled event row per task (ADR 0051), one task
     * log row per task, and the U-Boot files of their hosts. It touches no
     * token, snapin job or multicast session: cancel() does that around it.
     * A caller that cancels a task FOS can run calls resetHostTokens().
     * Only the queued and in-progress tasks among $taskIDs are touched.
     *
     * A caller that closes a job or a session passes an array as $fileHosts.
     * The hosts are added to it, and the caller gives them to
     * UbootTftpSync::removeMany() after its own save: a TFTP host that does
     * not answer can end the request there (#3409).
     *
     * @param array       $taskIDs    The tasks to cancel.
     * @param array|null  $fileHosts  Takes the hosts whose U-Boot file the
     *                                caller refreshes. Null: done here.
     * @param string|null $authSource As for auditCancel().
     *
     * @return bool False when the write failed and a task is still active.
     */
    public function cancelTaskRows($taskIDs, &$fileHosts = null, $authSource = null)
    {
        // Not the caller's null: _endTaskRows() would then refresh the U-Boot
        // files, and a TFTP host that does not answer can end the request
        // before the audit rows are written.
        $hostIDs = [];
        $canceled = [];
        $done = $this->_endTaskRows(
            $taskIDs,
            (int)self::getCancelledState(),
            Outbox::TASK_CANCELED,
            $hostIDs,
            $canceled
        );
        $this->auditCancel($canceled, $authSource);
        if (is_array($fileHosts)) {
            $fileHosts = self::fastmerge($fileHosts, $hostIDs);
        } else {
            UbootTftpSync::removeMany($hostIDs);
        }
        return $done;
    }
    /**
     * Writes the audit row of each task that a cancel ended (#3465).
     *
     * One batched INSERT for all of them. Pass only the tasks this request
     * moved: a task that had already ended gets no row.
     *
     * @param array       $taskIDs    The tasks.
     * @param string|null $authSource For a cancel that a client caused:
     *                                Principal::AUTH_SOURCE for fog-agent,
     *                                Audit::SOURCE_ANONYMOUS for the legacy
     *                                client, as task.start stores. Null: the
     *                                source of the request.
     *
     * @return void
     */
    public function auditCancel($taskIDs, $authSource = null)
    {
        $taskIDs = self::positiveIntIds($taskIDs);
        if (count($taskIDs) < 1) {
            return;
        }
        $rows = self::$DB->query(
            'SELECT `taskID`, `taskHostID`, `taskMAC`, `hostName` FROM `tasks`'
            . ' LEFT OUTER JOIN `hosts` ON `hostID` = `taskHostID`'
            . ' WHERE `taskID` IN (' . implode(',', $taskIDs) . ')'
            . ' ORDER BY `taskID`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $audit = [];
        foreach ((array)$rows as $row) {
            $audit[] = [
                'type' => 'task.cancel',
                'subjectType' => 'task',
                'subjectID' => (int)$row['taskID'],
                'subjectLabel' => (int)$row['taskHostID'] > 0
                    ? (string)$row['hostName']
                    : BootToken::hostlessLabel((string)$row['taskMAC']),
                'renderable' => 1
            ] + (null === $authSource ? [] : ['authSource' => $authSource]);
        }
        Audit::recordMany($audit);
    }
    /**
     * Completes the task rows themselves, with what a completed task owes.
     *
     * The same as cancelTaskRows(), with the Complete state and one
     * task.completed event row per task (#3409). For a task that ends
     * without its own checkout: TaskQueue::checkout() writes its own.
     *
     * @param array      $taskIDs   The tasks to complete.
     * @param array|null $fileHosts As for cancelTaskRows().
     *
     * @return bool False when the write failed and a task is still active.
     */
    public function completeTaskRows($taskIDs, &$fileHosts = null)
    {
        return $this->_endTaskRows(
            $taskIDs,
            (int)self::getCompleteState(),
            Outbox::TASK_COMPLETED,
            $fileHosts
        );
    }
    /**
     * Fails the task rows themselves, with one task.failed event row per task
     * (#4571). For a task whose one step went wrong on the server. No cancel
     * audit row: nobody stopped it. See reapUnrunnable().
     *
     * @param array $taskIDs The tasks to fail.
     *
     * @return bool False when the write failed and a task is still active.
     */
    public function failTaskRows($taskIDs)
    {
        $failed = (int)self::getFailedState();
        // The database can be older than the web tree, as in reapUnrunnable().
        if (!(new TaskState($failed))->isValid()) {
            return $this->cancelTaskRows($taskIDs);
        }
        $fileHosts = null;
        return $this->_endTaskRows(
            $taskIDs,
            $failed,
            Outbox::TASK_FAILED,
            $fileHosts
        );
    }
    /**
     * The states a task can still end from: queued and in progress.
     *
     * @return array
     */
    private static function _liveStates()
    {
        return self::fastmerge(
            (array)self::getQueuedStates(),
            (array)self::getProgressState()
        );
    }
    /**
     * The hosts of the live deploys among $taskIDs.
     * Plain SQL, as _liveSql() is.
     *
     * @param mixed $taskIDs The task ids.
     *
     * @return int[]
     */
    private function _hostsOfDeploys($taskIDs)
    {
        $taskIDs = self::positiveIntIds($taskIDs);
        if (count($taskIDs) < 1) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT DISTINCT `taskHostID` FROM `tasks`'
            . ' WHERE `taskID` IN (' . implode(',', $taskIDs) . ')'
            . ' AND `taskStateID` IN (' . implode(',', self::_liveStates()) . ')'
            . ' AND `taskTypeID` IN (' . implode(',', TaskType::deployIDs()) . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return self::positiveIntIds(array_column((array)$rows, 'taskHostID'));
    }
    /**
     * The canceled tasks among $taskIDs. Plain SQL, as _liveSql() is.
     *
     * @param mixed $taskIDs The task ids.
     *
     * @return int[]
     */
    private function _canceledAmong($taskIDs)
    {
        $taskIDs = self::positiveIntIds($taskIDs);
        if (count($taskIDs) < 1) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `taskID` FROM `tasks`'
            . ' WHERE `taskID` IN (' . implode(',', $taskIDs) . ')'
            . ' AND `taskStateID` = ' . (int)self::getCancelledState()
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return self::positiveIntIds(array_column((array)$rows, 'taskID'));
    }
    /**
     * The query for the live tasks among $taskIDs.
     *
     * Plain SQL, not Route::getIds(): that adds the caller's site scope,
     * which never matches a hostless task, and a session cancel must reach
     * that one too. Who may do this is the caller's check.
     *
     * @param int[] $taskIDs The task ids, never empty.
     *
     * @return string
     */
    private static function _liveSql(array $taskIDs)
    {
        return 'SELECT `taskID`, `taskHostID` FROM `tasks`'
            . ' WHERE `taskID` IN (' . implode(',', $taskIDs) . ')'
            . ' AND `taskStateID` IN ('
            . implode(',', array_map('intval', self::_liveStates())) . ')';
    }
    /**
     * Reads and locks the live tasks among $taskIDs. Call it in the
     * transaction that writes them.
     *
     * FOR UPDATE: of two processes that end one task, the second waits here
     * and then finds it ended, so only the first ends it (#3409, #3436).
     *
     * @param mixed $taskIDs The task ids.
     *
     * @return array One row per live task: taskID and taskHostID.
     */
    public function lockLive($taskIDs)
    {
        $taskIDs = self::positiveIntIds($taskIDs);
        if (count($taskIDs) < 1) {
            return [];
        }
        return (array)self::$DB->query(self::_liveSql($taskIDs) . ' FOR UPDATE')
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();
    }
    /**
     * Moves the live tasks among $taskIDs to an end state, for
     * cancelTaskRows(), completeTaskRows() and reapUnrunnable().
     *
     * @param array      $taskIDs   The tasks to end.
     * @param int        $stateID   The state they move to.
     * @param string     $wire      The Outbox wire name of that move.
     * @param array|null $fileHosts As for cancelTaskRows().
     * @param array      $moved     Takes the ids of the tasks this call moved.
     *
     * @return bool False when the write failed and a task is still active.
     */
    private function _endTaskRows($taskIDs, $stateID, $wire, &$fileHosts, &$moved = [])
    {
        $moved = [];
        $taskIDs = self::positiveIntIds($taskIDs);
        // An empty id list is never passed to a filter.
        if (count($taskIDs) < 1) {
            return true;
        }
        $notComplete = self::_liveStates();
        $rows = [];
        // One transaction with one event row per task moved (ADR 0051
        // section 6), as Task::endOnce() writes for one task.
        $move = function () use (
            $taskIDs,
            $notComplete,
            $stateID,
            $wire,
            &$rows
        ) {
            // Read BEFORE the update, because the update selects on
            // the states being moved out of and matches nothing once
            // they are gone.
            $rows = $this->lockLive($taskIDs);
            $live = self::positiveIntIds(
                array_column($rows, 'taskID')
            );
            if (count($live) < 1) {
                return true;
            }
            return Outbox::transitionMany(
                $live,
                $wire,
                function () use ($live, $notComplete, $stateID) {
                    return $this->update(
                        ['id' => $live, 'stateID' => $notComplete],
                        '',
                        [
                            'stateID' => $stateID,
                            'stateChangedTime' => self::niceDate()
                                ->format('Y-m-d H:i:s')
                        ]
                    );
                },
                $stateID
            );
        };
        try {
            $updated = self::$DB->retryTransaction($move);
        } catch (\PDOException $e) {
            self::logFault(
                sprintf(
                    'Tasks were not saved for %s: %s',
                    $wire,
                    $e->getMessage()
                )
            );
            $updated = false;
        }
        if (!$updated) {
            // Another process can have ended them all in the meantime.
            $left = self::$DB->query(self::_liveSql($taskIDs))
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
            return !self::$DB->error && count((array)$left) < 1;
        }
        $taskIDs = self::positiveIntIds(array_column($rows, 'taskID'));
        if (count($taskIDs) < 1) {
            return true;
        }
        $moved = $taskIDs;
        $hostIDs = self::positiveIntIds(array_column($rows, 'taskHostID'));
        // Read back from `tasks` after the update, so each row records the
        // state the task is now in rather than the one it was moved out
        // of -- and in one SELECT plus one batched INSERT, because one call
        // can span a whole group and rebuilding a Task per id to write its
        // row cost five queries apiece.
        TaskLog::recordStates($taskIDs);
        if (is_array($fileHosts)) {
            $fileHosts = self::fastmerge($fileHosts, $hostIDs);
            return true;
        }
        // One SSH session for the batch, not one per host.
        self::_removeFiles($hostIDs);
        return true;
    }
    /**
     * Moves active tasks that can never run to Failed, and says why.
     *
     * THE ROWS THIS IS FOR. A task whose taskHostID, taskTypeID or -- for an
     * imaging type -- taskImageID matches no row is permanent and unreadable
     * at the same time. taskStateID still resolves, so every "is this task
     * live" test in the tree is an allowlist of getQueuedStates() plus
     * getProgressState() and counts it as active forever. The Active Tasks
     * list renders each cell from buildQuery()'s LEFT OUTER JOINs and guards
     * it with isset(), which is false for the NULL a non-matching join
     * returns, so the row draws as "() -" with no type icon and no MAC. No
     * host can complete it -- TaskingElement cannot build the Image or the
     * Host, so the machine is turned away at check-in -- and until now
     * nothing reaped it. Reported as "null tasks" in forum topics 18228 and
     * 18230.
     *
     * The write paths that produced them are closed separately; this is for
     * the rows an install is already carrying, which no code change can
     * reach. It runs from the task scheduler, so an install fixes itself
     * without anyone being told to run SQL.
     *
     * RESOLUTION, NOT ZERO. A dangling reference is found by asking whether
     * it joins, which is true of a 0 and of the id of something deleted
     * alike -- there is no need to know which, and matching on 0 would be
     * wrong twice over. It would miss every task pointing at a deleted row,
     * and it would sweep up perfectly good tasking: a wipe, snapin, hardware
     * inventory, password reset or Secure Boot task has no image by design
     * and stores taskImageID 0. Confirmed on a live install carrying three
     * such rows -- two All Snapins, one Enroll Secure Boot -- every one of
     * them correct. So the image is only asked about for an imaging type.
     *
     * FAILED, NOT CANCELED. Canceled means an administrator stopped it.
     * Losing the difference between "somebody stopped this" and "this broke"
     * is exactly the distinction an operator needs at the moment they are
     * looking at the task list. Same reasoning as TaskState::getFailedState()
     * and TaskError::_markFailed(), and the Recent Tasks pane already has a
     * Failed filter to show them in.
     *
     * NOTHING IS UNWOUND, unlike cancel(). A task that cannot resolve its
     * host or its task type cannot have got past check-in -- TaskingElement
     * builds both before anything else -- so there is no token to reissue, no
     * multicast session behind it and no snapin job riding on it. Reaping is
     * a state change plus its record, deliberately.
     *
     * @return array taskID => the reason it was reaped, empty if none were.
     */
    public function reapUnrunnable()
    {
        /*
         * Guarded on the row actually existing rather than assuming schema
         * 339 has run, exactly as TaskError::_markFailed() is. A web tree can
         * be updated ahead of its database -- the ordinary state of an
         * install between the files landing and the admin loading a page --
         * and this runs from a daemon, which reaches that window before any
         * person does. Pointing a task at a taskStates row that is not there
         * renders blank and cannot be filtered for, which is worse than
         * leaving it where it was for a few minutes.
         */
        $failed = (int)self::getFailedState();
        if (!(new TaskState($failed))->isValid()) {
            return [];
        }
        $active = self::fastmerge(
            (array)self::getQueuedStates(),
            (array)self::getProgressState()
        );
        $active = array_map('intval', $active);
        // Which type ids count as imaging, from the same place
        // TaskManagement's Recent Tasks pane groups on, so the two cannot
        // drift into disagreeing about what has an image.
        $imaging = TaskType::imagingIDs();
        /*
         * Interpolated rather than bound, as TaskLog::recordStates() does
         * with its task ids and sitescope.class.php with its site ids: every
         * element has been through (int) above, and a bound IN list needs a
         * placeholder per element.
         *
         * The three joins are the same three the Active Tasks list builds,
         * which is what makes "does this row draw as () -" and "does this
         * row get reaped" the same question rather than two that can drift.
         */
        $rows = self::$DB->query(
            "SELECT `tasks`.`taskID` AS `taskID`, "
            . "`tasks`.`taskHostID` AS `hostID`, "
            . "`tasks`.`taskTypeID` AS `typeID`, "
            . "`tasks`.`taskImageID` AS `imageID`, "
            . "`tasks`.`taskCreateBy` AS `createdBy`, "
            . "`tasks`.`taskStateID` AS `stateID`, "
            . "`tasks`.`taskMAC` AS `mac`, "
            . "`hosts`.`hostID` AS `hostFound`, "
            . "COALESCE(`hosts`.`hostName`, '') AS `hostName`, "
            . "`taskTypes`.`ttID` AS `typeFound`, "
            . "COALESCE(`taskTypes`.`ttName`, '') AS `taskTypeName`, "
            . "`images`.`imageID` AS `imageFound` "
            . "FROM `tasks` "
            . "LEFT OUTER JOIN `hosts` "
            . "ON `hosts`.`hostID` = `tasks`.`taskHostID` "
            . "LEFT OUTER JOIN `taskTypes` "
            . "ON `taskTypes`.`ttID` = `tasks`.`taskTypeID` "
            . "LEFT OUTER JOIN `images` "
            . "ON `images`.`imageID` = `tasks`.`taskImageID` "
            . "WHERE `tasks`.`taskStateID` IN (" . implode(',', $active) . ") "
            . "AND ("
            // A hostless task carrying a boot token has no host row by
            // design (forum 18086); reapSilentHostless() is its own sweep.
            // A hostless task with no token can never be found, so it is
            // still reaped here.
            . "(`hosts`.`hostID` IS NULL "
            . "AND (`tasks`.`taskHostID` IS NOT NULL "
            . "OR `tasks`.`taskTokenHash` = '')) "
            . "OR `taskTypes`.`ttID` IS NULL "
            . "OR ("
            . "`images`.`imageID` IS NULL "
            . "AND `tasks`.`taskTypeID` IN (" . implode(',', $imaging) . ")"
            . ")"
            . ")"
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!count((array)$rows ?: [])) {
            return [];
        }

        $reasons = [];
        $logRows = [];
        $now = self::niceDate()->format('Y-m-d H:i:s');
        foreach ((array)$rows as $row) {
            $why = [];
            if (null === $row['hostFound']) {
                $why[] = sprintf(
                    '%s (%d)',
                    _('host no longer exists'),
                    (int)$row['hostID']
                );
            }
            if (null === $row['typeFound']) {
                $why[] = sprintf(
                    '%s (%d)',
                    _('task type no longer exists'),
                    (int)$row['typeID']
                );
            }
            if (null === $row['imageFound']) {
                $why[] = sprintf(
                    '%s (%d)',
                    _('image no longer exists'),
                    (int)$row['imageID']
                );
            }
            $text = sprintf(
                '%s: %s',
                _('Task can never run and was marked failed'),
                implode(', ', $why)
            );
            $reasons[(int)$row['taskID']] = $text;
            /*
             * `ip` and `type` are set here because a batched INSERT never
             * runs TaskLog's constructor, which is where a singly-written row
             * gets both -- the same note recordStates() carries.
             *
             * TYPE_ERROR, not TYPE_STATE: the reason is the whole value of
             * this row, and the log pane's DEFAULT filter is error plus
             * warning. A state row saying only "Failed" against a task whose
             * host is gone tells an operator nothing they can act on. The
             * state transition itself is recorded separately, below, so the
             * state pane is not missing it either.
             *
             * stateID is the state the task is being moved TO, so the row
             * reads as the transition it accompanies.
             */
            $logRows[] = [
                (int)$row['taskID'],
                $failed,
                (string)self::$remoteaddr,
                $now,
                (string)$row['createdBy'],
                TaskLog::TYPE_ERROR,
                $text,
                (int)($row['hostFound'] ?: 0),
                (string)$row['hostName'],
                (string)$row['taskTypeName'],
                (int)$row['typeID'],
                // The MAC of a hostless task; '' for a task with a host.
                (string)$row['mac']
            ];
        }

        // Only the tasks still live move, each with one task.failed event row
        // and one state row: a task that ended after the SELECT keeps its
        // state and gets no reason (#3436). A reap removes no U-Boot file; the
        // empty array stops _endTaskRows() from doing it.
        $fileHosts = [];
        $moved = [];
        $this->_endTaskRows(
            array_keys($reasons),
            $failed,
            Outbox::TASK_FAILED,
            $fileHosts,
            $moved
        );
        if (count($moved) < 1) {
            return [];
        }
        $reasons = array_intersect_key($reasons, array_flip($moved));
        $logRows = array_values(array_filter(
            $logRows,
            function ($logRow) use ($moved) {
                return in_array($logRow[0], $moved, true);
            }
        ));
        /*
         * Caught, because the reap has already happened. insertBatch() THROWS
         * where save() returns false, and losing the reason is not worth
         * turning a daemon pass into an exception once the tasks are already
         * moved -- the same call recordStates() makes for the same reason.
         */
        try {
            (new TaskLogManager())->insertBatch(
                [
                    'taskID',
                    'stateID',
                    'ip',
                    'createdTime',
                    'createdBy',
                    'type',
                    'text',
                    'hostID',
                    'hostName',
                    'taskTypeName',
                    'taskTypeID',
                    'mac'
                ],
                $logRows
            );
        } catch (\Exception $e) {
            self::logFault(
                sprintf(
                    '%s: %s: %s',
                    _('Failed to record why tasks were reaped'),
                    _('Error'),
                    $e->getMessage()
                )
            );
        }

        return $reasons;
    }
    /**
     * Ends a hostless task FOS never reported on, 24 hours after it was made.
     *
     * Forum 18086: a deploy from the iPXE menu for an unregistered host is a
     * hostless task found by a boot token, and it stays Queued until FOS
     * checks in with that token. An init older than this server ignores the
     * token and never reports, so the task would stay Queued for ever.
     * reapUnrunnable() leaves such a task alone on purpose.
     *
     * The read-only firmware task of a temporary host (#3146) ends the same
     * way, for the same reason: it is found by a boot token only. Its host
     * goes with Host::reapEndedMaintenance(), which also ends one that
     * checked in and then went silent.
     *
     * The state is No Report, not Failed: nothing is known to have broken,
     * the server only never heard back. Only a task still Queued is taken.
     * One that left Queued has been reported on, and the 24 hours are not a
     * limit on how long an image takes.
     *
     * The state rows are written as reapUnrunnable() writes them: the
     * transition through TaskLog::recordStates(), and the reason as an error
     * row, which the log pane shows by default.
     *
     * @return array taskID => the reason, empty if none were ended.
     */
    public function reapSilentHostless()
    {
        // Guarded on the row existing, as reapUnrunnable() is: a web tree can
        // be updated ahead of its database, and this runs from a daemon.
        $noReport = (int)self::getNoReportState();
        if (!(new TaskState($noReport))->isValid()) {
            return [];
        }
        $cutoff = self::niceDate(BootToken::NO_REPORT_AGE)->format('Y-m-d H:i:s');
        // The mode column comes with a later schema step than this code.
        $temporary = in_array('taskmaintenancemode', DatabaseManager::tableColumns('tasks'), true)
            ? ' OR (`tasks`.`taskMaintenanceMode` IS NOT NULL AND `tasks`.`taskCheckIn` IS NULL)'
            : '';
        $rows = self::$DB->query(
            "SELECT `tasks`.`taskID` AS `taskID`, "
            . "`tasks`.`taskCreateBy` AS `createdBy`, "
            . "`tasks`.`taskHostID` AS `hostID`, "
            . "`tasks`.`taskMAC` AS `mac`, "
            . "`tasks`.`taskTypeID` AS `typeID`, "
            . "COALESCE(`taskTypes`.`ttName`, '') AS `taskTypeName` "
            . "FROM `tasks` "
            . "LEFT OUTER JOIN `taskTypes` "
            . "ON `taskTypes`.`ttID` = `tasks`.`taskTypeID` "
            . "WHERE (`tasks`.`taskHostID` IS NULL" . $temporary . ") "
            . "AND `tasks`.`taskTokenHash` <> '' "
            . "AND `tasks`.`taskStateID` = :state "
            . "AND `tasks`.`taskCreateTime` < :cutoff",
            [],
            [
                ':state' => (int)self::getQueuedState(),
                ':cutoff' => $cutoff
            ]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if (!count((array)$rows ?: [])) {
            return [];
        }
        $text = _('FOS sent no report within 24 hours; an init older than this server does not report for an unregistered host');
        $reasons = [];
        $logRows = [];
        $now = self::niceDate()->format('Y-m-d H:i:s');
        foreach ((array)$rows as $row) {
            $reasons[(int)$row['taskID']] = $text;
            // `ip` and `type`, as reapUnrunnable() sets them: a batched
            // INSERT never runs TaskLog's constructor.
            $logRows[] = [
                (int)$row['taskID'],
                $noReport,
                (string)self::$remoteaddr,
                $now,
                mb_substr((string)$row['createdBy'], 0, 30),
                TaskLog::TYPE_ERROR,
                $text,
                (int)($row['hostID'] ?? 0),
                '',
                (string)$row['taskTypeName'],
                (int)$row['typeID'],
                (string)$row['mac']
            ];
        }
        // Found on Queued as well as the id: a task that checked in between
        // the SELECT and this UPDATE is active, and is left alone.
        // One transaction with one task.failed event row per task moved
        // (ADR 0051 section 6). Only a task now in No Report gets one: a
        // task that checked in after the SELECT kept its state.
        $updated = Outbox::transitionMany(
            array_keys($reasons),
            Outbox::TASK_FAILED,
            function () use ($reasons, $noReport, $now) {
                return $this->update(
                    [
                        'id' => array_keys($reasons),
                        'stateID' => (int)self::getQueuedState()
                    ],
                    '',
                    [
                        'stateID' => $noReport,
                        'stateChangedTime' => $now
                    ]
                );
            },
            (int)$noReport
        );
        if (!$updated) {
            return [];
        }
        // update() reports that the statement ran, not which rows it moved.
        // Read back the ids that are in No Report now, and log only those:
        // a task that checked in after the SELECT kept its state, so it gets
        // no state row and no "no report" error row.
        $holders = [];
        $params = [':noreport' => $noReport];
        foreach (array_keys($reasons) as $i => $id) {
            $holders[] = ':id' . $i;
            $params[':id' . $i] = (int)$id;
        }
        $moved = self::$DB->query(
            "SELECT `taskID` FROM `tasks` "
            . "WHERE `taskStateID` = :noreport "
            . "AND `taskID` IN (" . implode(',', $holders) . ")",
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $movedIDs = [];
        foreach ((array)$moved as $row) {
            $movedIDs[(int)$row['taskID']] = true;
        }
        $reasons = array_intersect_key($reasons, $movedIDs);
        $logRows = array_values(array_filter(
            $logRows,
            function ($logRow) use ($movedIDs) {
                return isset($movedIDs[(int)$logRow[0]]);
            }
        ));
        if (!$reasons) {
            return [];
        }
        TaskLog::recordStates(array_keys($reasons));
        // Caught, because the tasks have already moved: see reapUnrunnable().
        try {
            (new TaskLogManager())->insertBatch(
                [
                    'taskID',
                    'stateID',
                    'ip',
                    'createdTime',
                    'createdBy',
                    'type',
                    'text',
                    'hostID',
                    'hostName',
                    'taskTypeName',
                    'taskTypeID',
                    'mac'
                ],
                $logRows
            );
        } catch (\Exception $e) {
            self::logFault(
                sprintf(
                    '%s: %s: %s',
                    _('Failed to record why tasks were reaped'),
                    _('Error'),
                    $e->getMessage()
                )
            );
        }
        return $reasons;
    }
    /**
     * The host ID of each active task (queued, checked in or in progress),
     * in one query on taskStateID (#2313).
     *
     * Not scoped: it carries a host ID and nothing else. The caller counts
     * only the hosts it may see.
     *
     * @return array one host ID per task
     */
    public function activeTaskHostIDs()
    {
        $states = array_merge(
            self::getQueuedStates(),
            [self::getProgressState()]
        );
        $stmt = self::$DB->link()->prepare(
            'SELECT `taskHostID` FROM `tasks` WHERE `taskStateID` IN ('
            . implode(',', array_fill(0, count($states), '?')) . ')'
            . ' AND `taskHostID` IS NOT NULL'
        );
        $stmt->execute(array_map('intval', $states));
        $out = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));
        $stmt->closeCursor();
        return $out;
    }
}
