<?php
/**
 * Native host task selection.
 *
 * PHP version 7.4+
 */

declare(strict_types=1);

namespace FOG\TaskHandling;

use FOG\Base\FOGBase;
use FOG\Boot\UbootTftpSync;
use FOG\Db\PDODB;
use FOG\Items\Host;
use FOG\Items\SnapinJob;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Router\Route;

/**
 * Selects what registered hosts may start for deployment, capture and snapins.
 *
 * This is independent of the task a request already named or authenticated.
 */
final class TaskOrder extends FOGBase
{
    /**
     * Serializes admission and native client handoff on the owner database.
     * Ordered host IDs also cover the overlapping part of two group requests.
     *
     * @param int[] $hostIDs The already authorized host IDs.
     * @template T
     * @param callable(): T $work
     * @return T
     */
    public static function withHosts(array $hostIDs, callable $work)
    {
        $ids = array_unique(self::positiveIntIds($hostIDs));
        sort($ids, SORT_NUMERIC);
        if (!$ids) {
            return $work();
        }
        $db = self::$DB->link();
        $prefix = 'fog_tasks.' . substr(hash('sha256', self::$DB->dbName()), 0, 32) . '.';
        $held = [];
        UbootTftpSync::hold();
        try {
            foreach ($ids as $id) {
                $name = $prefix . $id;
                $lock = $db->prepare('SELECT GET_LOCK(:name, 5)');
                $lock->execute([':name' => $name]);
                $got = (int)$lock->fetchColumn();
                $lock->closeCursor();
                if ($got !== 1) {
                    throw new \RuntimeException(_('Task selection is busy. Retry in a moment.'), 409);
                }
                $held[] = $name;
            }
            return $work();
        } finally {
            try {
                foreach (array_reverse($held) as $name) {
                    $release = $db->prepare('SELECT RELEASE_LOCK(:name)');
                    $release->execute([':name' => $name]);
                    $release->closeCursor();
                }
            } finally {
                UbootTftpSync::release();
            }
        }
    }

    /**
     * Selects from the full live queue, without the FOS up/down request filter.
     */
    public static function next(Host $host): Task
    {
        return PDODB::readOrFail(static function () use ($host): Task {
            return self::select(self::liveTasks($host), self::jobStarted($host->get('snapinjob')));
        });
    }

    /**
     * Reads active tasks independently of any task bound to this request.
     *
     * @return Task[]
     */
    public static function liveTasks(Host $host): array
    {
        $id = (int)$host->get('id');
        if ($id < 1) {
            return [];
        }
        return PDODB::readOrFail(static function () use ($id): array {
            $states = TaskState::getLiveStates();
            $ids = Route::getIds('task', ['hostID' => $id, 'stateID' => $states]);
            $tasks = [];
            foreach ($ids as $taskID) {
                $task = new Task((int)$taskID);
                if ($task->isValid() && in_array((int)$task->get('stateID'), $states, true)) {
                    $tasks[] = $task;
                }
            }
            return $tasks;
        });
    }

    /**
     * Orders tasks of the three coordinated kinds. The other native kinds
     * retain their existing selection when they are already first.
     *
     * @param Task[] $tasks Native name-ordered live tasks.
     */
    public static function select(array $tasks, bool $snapinStarted): Task
    {
        $first = $tasks[0] ?? new Task();
        if ($first->isValid() && !self::participates($first)) {
            return $first;
        }
        $selected = new Task();
        $best = null;
        foreach ($tasks as $task) {
            if (!self::participates($task)) {
                continue;
            }
            $started = self::started($task);
            $rank = $started ? 0 : ($task->isSnapinTasking() ? 2 : 1);
            $order = [$rank, (string)$task->get('createdTime'), (int)$task->get('id')];
            if (null === $best || $order < $best) {
                $best = $order;
                $selected = $task;
            }
        }
        // A deployment may have left a live snapin job without a snapin-only
        // task row. Its already issued work has the same protection.
        if ($snapinStarted && $selected->isValid()
            && !$selected->isSnapinTasking() && !self::started($selected)
        ) {
            return new Task();
        }
        return $selected;
    }

    /**
     * An already handed out task keeps its turn across requests.
     */
    public static function started(Task $task): bool
    {
        return in_array((int)$task->get('stateID'), [
            (int)TaskState::getCheckedInState(),
            (int)TaskState::getProgressState()
        ], true) || (int)$task->get('bootTime') > 0;
    }

    /**
     * Checked in legacy snapin jobs may already have handed off work.
     */
    public static function jobStarted(SnapinJob $job): bool
    {
        return $job->isValid() && in_array((int)$job->get('stateID'), [
            (int)TaskState::getCheckedInState(),
            (int)TaskState::getProgressState()
        ], true);
    }

    /**
     * Selects the current job from a host's native, ID-ordered job list.
     * Exact standalone associations can use their owning task's order. Queues
     * with unbound jobs or deployment jobs retain their existing FIFO order.
     *
     * @param array $jobIDs Live snapin job IDs for one host in native order.
     */
    public static function snapinJob(array $jobIDs): SnapinJob
    {
        $jobs = array_map(static function ($id): SnapinJob {
            return new SnapinJob((int)$id);
        }, array_values($jobIDs));
        $first = $jobs[0] ?? new SnapinJob();
        if (count($jobs) < 2) {
            return $first;
        }
        foreach ($jobs as $job) {
            if (self::jobStarted($job)) {
                return $job;
            }
        }
        $tasks = [];
        $byTask = [];
        foreach ($jobs as $job) {
            $taskID = (int)$job->get('taskID');
            $task = new Task($taskID);
            if (!$task->isSnapinTasking()
                || (int)$task->get('hostID') !== (int)$job->get('hostID')
                || !in_array((int)$task->get('stateID'), TaskState::getLiveStates(), true)
            ) {
                return $first;
            }
            $tasks[] = $task;
            $byTask[$taskID] = $byTask[$taskID] ?? $job;
        }
        return $byTask[(int)self::select($tasks, false)->get('id')] ?? $first;
    }

    /** Checks the exact parent again before handing a job to a client. */
    public static function mayHandOffSnapinJob(SnapinJob $job): bool
    {
        if (!$job->isValid()) {
            return false;
        }
        $id = (int)$job->get('taskID');
        if ($id < 1) {
            return true;
        }
        return PDODB::readOrFail(static function () use ($id, $job): bool {
            $task = new Task($id);
            if (!$task->isValid() || (int)$task->get('hostID') !== (int)$job->get('hostID')) {
                return false;
            }
            $state = (int)$task->get('stateID');
            return $task->isSnapinTasking()
                ? in_array($state, TaskState::getLiveStates(), true)
                : $state === (int)TaskState::getCompleteState();
        });
    }

    /**
     * Gets the snapin-only task of this job for its native state updates.
     * Deploy-owned jobs never finish a standalone snapin beside them.
     */
    public static function snapinParent(SnapinJob $job, Task $legacy): Task
    {
        $id = (int)$job->get('taskID');
        if ($id < 1) {
            return $legacy->isSnapinTasking() ? $legacy : new Task();
        }
        $task = new Task($id);
        if ($task->isSnapinTasking() && (int)$task->get('hostID') === (int)$job->get('hostID')) {
            return $task;
        }
        return new Task();
    }

    /**
     * The OS clients hand off an imaging task once it has the next turn.
     */
    public static function requestsReboot(Task $task): bool
    {
        return $task->isInitNeededTasking() && (
            !($task->isDeploy() || $task->isCapture()) || !self::started($task)
        );
    }

    /**
     * A native start must still be the selected task at the writing boundary.
     */
    public static function mayStartImaging(Task $task): bool
    {
        if (!($task->isDeploy() || $task->isCapture())) {
            return true;
        }
        $hostID = (int)$task->get('hostID');
        return $hostID < 1
            || (int)self::next(new Host($hostID))->get('id') === (int)$task->get('id');
    }

    /**
     * Explains a wait caused by another task, without disclosing its identity.
     */
    public static function waitingReason(Task $task, Task $next, SnapinJob $job): string
    {
        if (!self::participates($task) || self::started($task) || $task->get('id') === $next->get('id')) {
            return '';
        }
        if ($task->isSnapinTasking()) {
            if ($next->isDeploy()) {
                return _('Waiting for deployment');
            }
            if ($next->isCapture()) {
                return _('Waiting for capture');
            }
        } elseif (self::jobStarted($job) || ($next->isSnapinTasking() && self::started($next))) {
            return _('Waiting for a running snapin');
        }
        return $next->isValid() ? _('Waiting for another task') : '';
    }

    /**
     * Checks whether this contribution coordinates the task.
     */
    private static function participates(Task $task): bool
    {
        return $task->isSnapinTasking() || $task->isDeploy() || $task->isCapture();
    }
}
