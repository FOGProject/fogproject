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
     * Checks the exact target set before any native create-side effects.
     *
     * @param int[]    $hostIds Authorized targets.
     * @param object   $type    Native task type projection.
     * @param callable $create  Native create with the same targets.
     *
     * @return mixed
     */
    public static function admit(array $hostIds, $type, callable $create)
    {
        $hostIds = self::positiveIntIds($hostIds);
        if (!$hostIds) {
            throw RouteProblem::message(_('No hosts available to task'), 400);
        }
        // Wake-on-LAN is an independent action. It can coexist with a task.
        if (TaskType::WAKE_UP === (int)$type->id) {
            return $create();
        }
        $work = static function () use ($hostIds, $type, $create) {
            return self::$DB->transaction(static function () use ($hostIds, $type, $create) {
                Host::lockRows($hostIds);
                $live = array_map('intval', array_merge(self::getQueuedStates(), [(int)self::getProgressState()]));
                $busy = self::rows(
                    'taskHostID IN (' . implode(',', $hostIds) . ') AND taskStateID IN (' . implode(',', $live) . ')',
                    true,
                    true
                );
                if ($busy) {
                    $details = self::details($busy);
                    $visibleTargets = Authorization::can('host.view')
                        ? array_filter($hostIds, static fn ($id) => V2Scope::has('host', $id)) : [];
                    throw RouteProblem::message(
                        _('The requested task conflicts with existing work.'),
                        409,
                        ['code' => self::CONFLICT] + ($details ? [
                            'requestedTask' => ['typeId' => (int)$type->id, 'typeLabel' => (string)$type->name],
                            'conflicts' => $details
                        ] + (count($visibleTargets) === count($hostIds) ? [
                            'targetHostIds' => $hostIds
                        ] : []) : []),
                        ['Cache-Control: no-store']
                    );
                }
                return $create();
            });
        };
        // Native multicast paths acquire the port lock before host rows.
        return $type->isMulticast ? MulticastSession::withPortLock($work) : $work();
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
     * @return string
     */
    public static function webReply(RouteProblem $problem): string
    {
        return (string)json_encode((array)$problem->payload() + [
            'title' => _('Task Conflict'),
            'labels' => [
                'requested' => _('Requested task'),
                'view' => _('View active task'),
                'cancel' => _('Cancel existing task'),
                'close' => _('Close'),
                'retry' => _('Retry task creation'),
                'exclude' => _('Leave this host out'),
                'remaining' => _('Use the remaining hosts'),
                'canceled' => _('Task canceled. Review the form and submit it again.'),
                'selection' => _('Selection updated. Review the form and submit it again.')
            ]
        ]);
    }

    /**
     * Rechecks an explicit confirmation under the native lifecycle locks.
     *
     * @param int      $id           Exact task to cancel.
     * @param string   $confirmation Revision shown to the operator.
     * @param callable $cancel       Native exact-task cancel.
     *
     * @return void
     */
    public static function cancel(int $id, string $confirmation, callable $cancel): void
    {
        Authorization::assertPermission('task.task', _('You may not cancel tasks'));
        if (!self::visible($id)) {
            throw RouteProblem::message(_('Task not found'), 404);
        }
        self::$DB->transaction(static function () use ($id, $confirmation, $cancel): void {
            $before = self::rows('taskID = ' . $id)[0] ?? null;
            if ($before) {
                Host::lockRows([(int)$before['hostId']]);
            }
            $current = self::rows('taskID = ' . $id, true)[0] ?? null;
            if (!$current || !self::visible($id)
                || !hash_equals(self::revision($current, true), $confirmation)
            ) {
                throw RouteProblem::message(
                    _('The task changed. Refresh its details and confirm again.'),
                    409,
                    ['code' => self::CHANGED]
                );
            }
            $cancel();
        });
    }

    /** @return array Task revisions, without credentials or boot tokens. */
    private static function rows(string $where, bool $lock = false, bool $byHost = false): array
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
            . ($byHost ? ' FORCE INDEX (new_index)' : '')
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
            $actions = ['view' => true, 'cancel' => Authorization::can('task.task')];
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
