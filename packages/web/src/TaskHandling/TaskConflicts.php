<?php
/**
 * Conflicts with live tasks and guarded native cancellation.
 *
 * PHP version 7.4+
 *
 * @category TaskConflicts
 * @package  FOGProject
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\TaskHandling;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Router\RouteProblem;
use FOG\Router\V2Scope;

/**
 * Conflict reporting and confirmation around the native task lifecycle.
 */
final class TaskConflicts extends FOGBase
{
    const CONFLICT = 'task.active_conflict';
    const CHANGED = 'task.confirmation_changed';

    /**
     * Creates a task for a set of hosts, or refuses the set when the native
     * create would refuse or skip one of them over a task in the way.
     *
     * The rule is the native one. A single host is refused over an imaging
     * task, and over a task that runs in FOS now, such as a wipe (#4696). A
     * deploy cancels its queued snapin task, as always. A group
     * skips a host by Group::activeTaskFilter(). A type that is not imaging
     * runs beside any task (#3583, #3524), so nothing is checked for it.
     *
     * $create gets a guard for its writes. The guard locks the hosts, checks
     * again and writes, so that no storage node is asked, no plugin decides
     * and no host is woken while the rows or the port lock are held.
     *
     * @param int[]    $hostIds The hosts, which the caller may task.
     * @param object   $type    The type, as Route::getItem('tasktype') gives it.
     * @param bool     $isGroup Whether Group::createImagePackage() creates.
     * @param callable $create  Creates the task. Gets the guard, or null.
     *
     * @throws RouteProblem The refusal: 400 with no host, 409 with the tasks
     * @throws \Exception   What $create threw
     *
     * @return mixed what $create returned
     */
    public static function admit(array $hostIds, $type, bool $isGroup, callable $create)
    {
        $hostIds = self::positiveIntIds($hostIds);
        if (!$hostIds) {
            throw RouteProblem::message(_('No hosts available to task'), 400);
        }
        if (!$type->isImagingTask) {
            return $create(null);
        }
        return TaskOrder::withHosts($hostIds, static function () use ($hostIds, $type, $isGroup, $create) {
            $busy = self::busy($hostIds, $type, $isGroup);
            if ($busy) {
                throw self::conflict($busy, $hostIds, $type);
            }
            return $create(static function (callable $write) use ($hostIds, $type, $isGroup): void {
                $busy = [];
                $work = static function () use ($hostIds, $type, $isGroup, $write, &$busy): void {
                    self::$DB->transaction(static function () use ($hostIds, $type, $isGroup, $write, &$busy): void {
                        Host::lockRows($hostIds);
                        // A plain read: with FOR UPDATE, two creates for hosts without
                        // a task lock the same gap and then stop each other. It sees
                        // all that was committed before the host rows were locked,
                        // because it is the first read of this transaction.
                        $busy = self::busy($hostIds, $type, $isGroup);
                        if (!$busy) {
                            $write();
                        }
                    });
                };
                // The port lock comes before the host rows, as everywhere.
                if ($type->isMulticast) {
                    MulticastSession::withPortLock($work);
                } else {
                    $work();
                }
                if ($busy) {
                    throw self::conflict($busy, $hostIds, $type);
                }
            });
        });
    }

    /** @return array The tasks that the native create refuses or skips a host over. */
    private static function busy(array $hostIds, $type, bool $isGroup): array
    {
        // For one host the native create looks at one task only. Here each imaging
        // task counts, so that the dialog never misses the one that images the disk.
        $tasks = Group::activeTasks($hostIds, $isGroup ? (array)$type->initIDs : []);
        $ids = self::positiveIntIds(array_column($tasks, 'id'));
        if (!$isGroup) {
            $ids = array_values(array_unique(array_merge($ids, Host::runningFosTaskIDs($hostIds))));
        }
        return $ids ? self::rows('taskID IN (' . implode(',', $ids) . ')') : [];
    }

    /**
     * The hosts that have no task in the way, for "leave out all busy hosts"
     * where the native create has no skip of its own.
     *
     * @param int[]  $hostIds As for admit().
     * @param object $type    As for admit().
     *
     * @return int[]
     */
    public static function freeHosts(array $hostIds, $type): array
    {
        return array_values(array_diff($hostIds, array_column(self::busy($hostIds, $type, false), 'hostId')));
    }

    private static function conflict(array $busy, array $hostIds, $type): RouteProblem
    {
        $details = self::details($busy);
        $visibleTargets = Authorization::can('host.view')
            ? array_filter($hostIds, static fn ($id) => V2Scope::has('host', $id)) : [];
        $extra = [];
        if ($details) {
            $extra = [
                'requestedTask' => ['typeId' => (int)$type->id, 'typeLabel' => (string)$type->name],
                'conflicts' => $details
            ];
            // No count, ID or name of a task the caller may not see.
            if (count($details) < count($busy)) {
                $extra['otherConflicts'] = true;
            }
            if (count($visibleTargets) === count($hostIds)) {
                $extra['targetHostIds'] = $hostIds;
            }
        }
        return RouteProblem::message(
            _('The requested task conflicts with existing work.'),
            409,
            ['code' => self::CONFLICT] + $extra,
            ['Cache-Control: no-store']
        );
    }

    /**
     * Restricts a reviewed group subset to its currently reachable members.
     *
     * @param int[]        $members  Current native member list.
     * @param mixed[]|null $selected Requested subset before ID validation.
     *
     * @return int[]
     */
    public static function targets(array $members, ?array $selected): array
    {
        if (null === $selected) {
            return $members;
        }
        foreach ($selected as $id) {
            if (!is_int($id) || $id < 1) {
                throw RouteProblem::message(_('Select valid host IDs.'), 400);
            }
        }
        if (!$selected || array_diff($selected, $members)) {
            throw RouteProblem::message(_('The selected hosts are unavailable. Review the selection and try again.'), 400);
        }
        return array_values(array_unique($selected));
    }

    /**
     * Adds the labels used by the shared management-page conflict dialog.
     *
     * @param RouteProblem $problem The refusal.
     * @param bool         $isGroup Whether the group form asked. It can leave
     *                              out or replace all busy hosts at once.
     * @param bool         $isList  Whether the host list asked, for more than
     *                              one host. Its dialog leaves out the hosts
     *                              that it shows. It cannot name a hidden one,
     *                              so then the server leaves out all of them.
     *
     * @return string
     */
    public static function webReply(RouteProblem $problem, bool $isGroup = false, bool $isList = false): string
    {
        $payload = (array)$problem->payload();
        if (self::CONFLICT !== ($payload['code'] ?? '')) {
            return (string)json_encode(['error' => $problem->text(), 'title' => _('Create Task Fail')]);
        }
        $conflicts = $payload['conflicts'] ?? [];
        // A hidden task can be a queued one, so the choice stays then.
        $isReplaceable = $hasHidden = !$conflicts || isset($payload['otherConflicts']);
        foreach ($conflicts as $conflict) {
            $isReplaceable = $isReplaceable
                || (int)self::getQueuedState() === $conflict['existingTask']['stateId'];
        }
        return (string)json_encode($payload + [
            'title' => _('Task Conflict'),
            'canExcludeAll' => $isGroup || ($isList && $hasHidden),
            'canReplaceAll' => $isGroup && $isReplaceable && Authorization::can('task.task'),
            'labels' => [
                'requested' => _('Requested task'),
                'host' => _('Host'),
                'task' => _('Task'),
                'type' => _('Type'),
                'state' => _('State'),
                'created' => _('Created'),
                'noAnswer' => _('The server gave no answer.'),
                'selectFirst' => _('Select one or more rows first'),
                'onlyHosts' => _('At least one host must stay in the task'),
                'pick' => _('Select the tasks to cancel, or the hosts to leave out.'),
                'pickCancel' => _('Select the task to cancel it.'),
                'cancel' => _('Cancel selected tasks'),
                'leaveOut' => _('Leave selected hosts out'),
                'close' => _('Close'),
                'retry' => _('Retry task creation'),
                'excludeAll' => _('Leave out all busy hosts'),
                'replaceAll' => _('Cancel their queued tasks and include them'),
                'others' => _('Other tasks that you cannot see are also in the way.'),
                'canceled' => _('Canceled tasks: %d. Review the form and submit it again.'),
                'kept' => _('Hosts that get this task: %d. The other hosts are left out.'),
                'selection' => _('Selection updated. Review the form and submit it again.')
            ]
        ]);
    }

    /**
     * Cancels one task, if it is still what the operator confirmed.
     *
     * @param int      $id           Exact task to cancel.
     * @param string   $confirmation Revision shown to the operator.
     * @param callable $cancel       Native cancel of this task. It throws when
     *                               the cancel did not finish, and can run
     *                               again after a deadlock.
     *
     * @throws RouteProblem 404, or 409 when the task changed
     *
     * @return void
     */
    public static function cancel(int $id, string $confirmation, callable $cancel): void
    {
        Authorization::assertPermission('task.task', _('You may not cancel tasks'));
        if (!self::visible($id)) {
            throw RouteProblem::message(_('Task not found'), 404);
        }
        // Before the transaction: a plain read in it makes MariaDB refuse a
        // row that changed since (error 1020).
        $hostId = (int)(self::rows('taskID = ' . $id)[0]['hostId'] ?? 0);
        try {
            $isSame = TaskOrder::withHosts([$hostId], static function () use ($id, $hostId, $confirmation, $cancel): bool {
                return self::$DB->retryTransaction(static function () use ($id, $hostId, $confirmation, $cancel): bool {
                    Host::lockRows([$hostId]);
                    $current = self::rows('taskID = ' . $id, true)[0] ?? null;
                    if (!$current || !hash_equals(self::revision($current, true), $confirmation) || !self::visible($id)) {
                        return false;
                    }
                    try {
                        $cancel();
                    } catch (\Throwable $e) {
                        // The native cancel reports a deadlock as its own failure.
                        throw PDODB::lostTransaction() ?? $e;
                    }
                    return true;
                });
            });
        } catch (\PDOException $e) {
            if (!PDODB::askedToRestart($e)) {
                throw $e;
            }
            $isSame = false;
        }
        if (!$isSame) {
            throw RouteProblem::message(
                _('The task changed. Refresh its details and confirm again.'),
                409,
                ['code' => self::CHANGED]
            );
        }
    }

    /** @return array Task revisions, without credentials or boot tokens. */
    private static function rows(string $where, bool $lock = false): array
    {
        return (array)self::$DB->query(
            'SELECT taskID AS id, taskHostID AS hostId, taskTypeID AS typeId, '
            . 'taskStateID AS stateId, taskCreateTime AS createdAt, '
            . 'taskStateChangedTime AS stateChanged, taskCheckIn AS checkedIn, '
            . 'taskForce AS forced, taskBootTime AS bootTime, '
            . 'taskFirmwareStage AS firmwareStage, taskFirmwareFirst AS firmwareFirst, '
            . 'taskFirmwareBySetting AS firmwareBySetting, '
            . 'taskName AS name, taskImageID AS imageId, taskArchiveGeneration AS generation, '
            . 'taskIsDebug AS debug, taskDiskSelect AS diskSelect, taskShutdown AS shutdown, '
            . 'taskNFSMemberID AS nodeId, taskCapturePathID AS capturePathId, '
            . 'taskMulticastSessionID AS sessionId FROM tasks'
            . ' WHERE ' . $where . ' ORDER BY taskHostID, taskID'
            . ($lock ? ' FOR UPDATE' : '')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
    }

    private static function visible(int $id): bool
    {
        return $id > 0 && Authorization::can('task.view')
            && Authorization::objectInScope('task', $id)
            && V2Scope::has('task', $id);
    }

    private static function revision(array $row, bool $lock = false): string
    {
        $session = (int)$row['sessionId'];
        $sessionState = $session > 0 ? self::$DB->query(
            'SELECT msState, msClients, msSessClients, msTransferStart FROM multicastSessions WHERE msID = :id'
            . ($lock ? ' FOR UPDATE' : ''),
            [],
            [':id' => $session]
        )->fetch(\PDO::FETCH_ASSOC)->get() : null;
        return hash('sha256', serialize([$row, $sessionState]));
    }

    /** @return array Only the blockers this caller may read. */
    private static function details(array $rows): array
    {
        $details = [];
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $hostId = (int)$row['hostId'];
            if (!self::visible($id) || !V2Scope::has('host', $hostId)
                || !Authorization::objectInScope('host', $hostId)
            ) {
                continue;
            }
            $type = new TaskType((int)$row['typeId']);
            $state = new TaskState((int)$row['stateId']);
            $actions = ['cancel' => Authorization::can('task.task')];
            if ($actions['cancel']) {
                $actions['cancelConfirmation'] = self::revision($row);
                $actions['cancelWarning'] = self::warning($type, $row);
            }
            $details[] = [
                'host' => ['id' => $hostId, 'name' => (string)(new Host($hostId))->get('name')],
                'existingTask' => [
                    'id' => $id,
                    'typeId' => (int)$row['typeId'],
                    'typeLabel' => (string)$type->get('name'),
                    'stateId' => (int)$row['stateId'],
                    'stateLabel' => (string)$state->get('name'),
                    'createdAt' => self::validDate((string)$row['createdAt'])
                        ? self::toDisplayStored((string)$row['createdAt'], false)
                            ->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM)
                        : null
                ],
                'actions' => $actions
            ];
        }
        return $details;
    }

    private static function warning(TaskType $type, array $row): string
    {
        $firmwareStarted = (int)$row['firmwareStage'] > 0;
        // The native boot path can register a handoff before FOS checks in.
        if ((int)$row['stateId'] === (int)self::getQueuedState()
            && !$row['checkedIn'] && (int)$row['bootTime'] === 0 && !$firmwareStarted
        ) {
            return $type->isMulticast()
                ? _('Remove this queued computer from its multicast session? The session can end if this is its last participant.')
                : _('Cancel this queued task before it starts?');
        }
        $firmware = $firmwareStarted || (int)$row['typeId'] === TaskType::FIRMWARE_UPDATE
            || (int)$row['firmwareFirst'] || (int)$row['firmwareBySetting'];
        $firmwareWarning = $firmware
            ? _('This task involves firmware. Canceling cannot undo or safely interrupt firmware writes already in progress.')
            : '';
        if ($type->isMulticast()) {
            return trim(
                _('This stops this computer’s multicast task. Its disk may be unusable. The session can end if this is its last participant.')
                . ' ' . $firmwareWarning
            );
        }
        if ($type->isCapture()) {
            return _('This computer is capturing an image. Stopping now can leave the capture incomplete.');
        }
        if ($type->isDeploy()) {
            return trim(
                _('This computer is being imaged. Its disk may be unusable if the task is canceled.')
                . ' ' . $firmwareWarning
            );
        }
        return $firmware ? $firmwareWarning : _('This task may already be running. Cancel it?');
    }
}
