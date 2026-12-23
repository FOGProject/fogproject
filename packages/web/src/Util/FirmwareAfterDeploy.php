<?php
/**
 * Firmware updates after a deploy.
 *
 * PHP version 7.4+
 *
 * @category FirmwareAfterDeploy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\Items\ScheduledTask;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskType;
use FOG\Router\Route;
use FOG\TaskHandling\TaskError;

/**
 * Follows a deploy with a Firmware Update task (#3147).
 *
 * FOG_FIRMWARE_WITH_DEPLOY on `after` gives a host a Firmware Update task of
 * its own when its deploy ends, complete or failed. The two results stay
 * apart: nothing here changes the deploy.
 *
 *  - Firmware may start now: the task is queued. FOS runs it in the same
 *    boot, before the final reboot or shutdown, when sameBoot() says
 *    so. Any other FOS reboots into it.
 *  - The window is closed or the limit is reached: a one-time scheduled task
 *    is saved instead. A queued task would hold the new host in FOS, without
 *    its snapins, until the window opens.
 *
 * The firmware task carries the shutdown flag of the deploy, so the final
 * action runs once, after the firmware step.
 *
 * @category FirmwareAfterDeploy
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareAfterDeploy extends FOGBase
{
    /**
     * How long to wait, in seconds, when only the limit is reached.
     *
     * @var int
     */
    const RETRY_SECONDS = 1800;
    /**
     * The deploys that are followed. Deploy - Debug is not one: a person is
     * at the client and ends the task by hand.
     *
     * @var array
     */
    const TYPES = [
        TaskType::DEPLOY,
        TaskType::MULTICAST,
        TaskType::DEPLOY_NO_SNAPINS
    ];
    /**
     * The kernel arguments of the Firmware Update type as FOG ships it.
     *
     * @var string
     */
    const KERNEL_ARGS = 'mode=fwupdate';

    /**
     * Whether a firmware update follows this deploy.
     *
     * Not when the deploy already updated firmware first, and not for a model
     * whose policy allows no firmware updates. A WIM image runs in WinPE,
     * which `before` skips as well.
     *
     * @param Task $Task the deploy that ended
     * @param Host $Host its host
     *
     * @return bool
     */
    public static function appliesTo($Task, $Host): bool
    {
        return FirmwareApproval::afterEveryDeploy()
            && in_array((int)$Task->get('typeID'), self::TYPES, true)
            && !$Task->get('isDebug')
            && !FirmwareApproval::isFirmwareFirst($Task)
            && $Host->isValid()
            && !$Host->get('pending')
            && ImagingEngine::WIM !== $Task->getImage()->get('engine')
            && FirmwareApproval::NONE !== FirmwareApproval::modeForHost((int)$Host->get('id'));
    }
    /**
     * Queues or schedules the firmware update of a deploy that ended.
     *
     * Call it last. Host::createImagePackage() ends a web request when it
     * cannot save the task. FOS then posts its completion again, and
     * TaskQueue::ackIfAlreadyComplete() answers that.
     *
     * @param Task                    $Task the deploy that ended
     * @param Host                    $Host its host
     * @param \DateTimeImmutable|null $now  the time, null for the current
     *                                      time; the seam a test uses
     *
     * @throws \Exception when the update could not be queued or scheduled
     *
     * @return void
     */
    public static function follow($Task, $Host, ?\DateTimeImmutable $now = null): void
    {
        if (!self::appliesTo($Task, $Host)) {
            return;
        }
        $hostID = (int)$Host->get('id');
        $active = Route::getIds(
            'task',
            [
                'hostID' => $hostID,
                'stateID' => self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                )
            ]
        );
        if (count($active) > 0) {
            throw new \Exception(_('Host is already a member of an active task'));
        }
        $runAt = self::runAt($now);
        if (null !== $runAt) {
            self::_schedule($Task, $hostID, $runAt);
            return;
        }
        $type = Route::getItem('tasktype', TaskType::FIRMWARE_UPDATE);
        if (!$type) {
            throw new \Exception(_('Invalid tasking type passed'));
        }
        // A new Host: the one of this request still holds the ended deploy.
        (new Host($hostID))->createImagePackage(
            $type,
            _('Firmware update after deploy'),
            (bool)$Task->get('shutdown'),
            false,
            false,
            false,
            (string)$Task->get('createdBy')
        );
    }
    /**
     * When a firmware update may start.
     *
     * @param \DateTimeImmutable|null $now the time, null for the current time
     *
     * @throws \Exception when the settings or the running tasks cannot be read
     *
     * @return int|null null for now, else a time stamp inside the window
     */
    public static function runAt(?\DateTimeImmutable $now = null): ?int
    {
        // FirmwareHold reads the window in this time zone.
        $now = ($now ?? new \DateTimeImmutable('now'))
            ->setTimezone(self::defaultDisplayTimeZone());
        try {
            // An empty task: it leaves no running task out of the count.
            FirmwareHold::assertMayStart(new Task(), $now);
            return null;
        } catch (\Exception $e) {
            if (0 !== strpos($e->getMessage(), FirmwareHold::PREFIX)) {
                throw $e;
            }
        }
        $later = $now->modify('+' . self::RETRY_SECONDS . ' seconds');
        $window = FirmwareHold::parseWindow(
            (string)self::getSetting(FirmwareHold::WINDOW)
        );
        if (null === $window) {
            return $later->getTimestamp();
        }
        $open = static function (\DateTimeImmutable $at) use ($window): bool {
            return FirmwareHold::inWindow(
                $window,
                (int)$at->format('G') * 60 + (int)$at->format('i')
            );
        };
        // The limit is reached: later in the same window, if it is still open.
        if ($open($now)) {
            if ($open($later)) {
                return $later->getTimestamp();
            }
            $now = $later;
        }
        $next = $now->setTime(intdiv($window[0], 60), $window[0] % 60);
        return ($next > $now ? $next : $next->modify('+1 day'))->getTimestamp();
    }
    /**
     * Whether FOS may run the queued firmware task in the boot that ran the
     * deploy.
     *
     * Not when the task type names its own kernel, init or kernel arguments:
     * only a new boot applies those.
     *
     * @return bool
     */
    public static function sameBoot(): bool
    {
        $type = new TaskType(TaskType::FIRMWARE_UPDATE);
        return $type->isValid()
            && '' === trim((string)$type->get('kernel'))
            && '' === trim((string)$type->get('initrd'))
            && self::KERNEL_ARGS === trim((string)$type->get('kernelArgs'));
    }
    /**
     * Whether a firmware update is queued behind a deploy that ended.
     *
     * Read from the tasks each time, so a completion that FOS posts again,
     * because the first answer was lost, gets the same answer.
     *
     * @param Task $Task the deploy that ended
     * @param Host $Host its host
     *
     * @return bool
     */
    public static function isQueued($Task, $Host): bool
    {
        return FirmwareApproval::afterEveryDeploy()
            && in_array((int)$Task->get('typeID'), self::TYPES, true)
            && $Host->isValid()
            && count(
                Route::getIds(
                    'task',
                    [
                        'hostID' => (int)$Host->get('id'),
                        'typeID' => TaskType::FIRMWARE_UPDATE,
                        'stateID' => self::getQueuedStates()
                    ]
                )
            ) > 0;
    }
    /**
     * Saves the one-time scheduled update, and says so in the task log of the
     * deploy. A host that already has one keeps it.
     *
     * @param Task $Task   the deploy that ended
     * @param int  $hostID its host
     * @param int  $runAt  the time stamp
     *
     * @throws \Exception when it could not be saved
     *
     * @return void
     */
    private static function _schedule($Task, int $hostID, int $runAt): void
    {
        $waiting = Route::getIds(
            'scheduledtask',
            [
                'hostID' => $hostID,
                'isGroupTask' => 0,
                'taskTypeID' => TaskType::FIRMWARE_UPDATE,
                'type' => 'S',
                'isActive' => 1
            ]
        );
        if (count($waiting) > 0) {
            return;
        }
        $saved = (new ScheduledTask())
            ->set('taskTypeID', TaskType::FIRMWARE_UPDATE)
            ->set('name', _('Firmware update after deploy'))
            ->set('hostID', $hostID)
            ->set('isGroupTask', 0)
            ->set('shutdown', (int)(bool)$Task->get('shutdown'))
            ->set('type', 'S')
            ->set('scheduleTime', $runAt)
            ->set('isActive', 1)
            ->set('other3', (string)$Task->get('createdBy'))
            // Wake the host: it can be off when the window opens.
            ->set('other4', 1)
            ->save();
        if (!$saved) {
            throw new \Exception(_('Failed to create scheduled task'));
        }
        TaskError::_logRow(
            $Task,
            TaskLog::TYPE_WARNING,
            sprintf(
                _('Firmware updates cannot start now. They are scheduled for %s (server time).'),
                (new \DateTimeImmutable('@' . $runAt))
                    ->setTimezone(self::defaultDisplayTimeZone())
                    ->format('Y-m-d H:i')
            )
        );
    }
}
