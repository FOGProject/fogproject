<?php
/**
 * Firmware update hold: a time window and a concurrency cap.
 *
 * PHP version 7.4+
 *
 * @category FirmwareHold
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Util;

use FOG\Base\FOGBase;
use FOG\TaskHandling\MaintenanceInventory;

/**
 * Holds a Firmware Update or dbx Update task at check-in (#2457, phase 3).
 *
 * Two global settings, both off by default:
 *
 *  - FOG_FIRMWARE_WINDOW, `HH:MM-HH:MM` in the server's display time zone.
 *    Empty means any time. The start is inside the window and the end is
 *    outside. A window may cross midnight.
 *  - FOG_FIRMWARE_MAX_CONCURRENT, a whole number from 0 to 10000. 0 means no
 *    cap.
 *
 * TaskQueue::checkIn() calls assertMayStart() for the two flashing task
 * types. A hold is an exception whose message starts with `##@WAIT `, which
 * FOS reads as "ask again" and not as a failure. The hold delays a start. It
 * never stops a task that runs.
 *
 * A held task stays checked in, but takes no place in the image queue:
 * Task::getInFrontOfHostTasks() reads the same holdReasons() (#3479).
 *
 * The count and the save are not locked, so check-ins at the same moment can
 * exceed the cap by a few. A deploy that already ran its firmware step is not
 * held again after a reboot, and the running count does not see it while it
 * waits in line, so it can add one too (#3479). The cap is a load guard, not a
 * safety boundary.
 *
 * @category FirmwareHold
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareHold extends FOGBase
{
    /**
     * The globalSettings key of the window.
     *
     * @var string
     */
    const WINDOW = 'FOG_FIRMWARE_WINDOW';
    /**
     * The globalSettings key of the cap.
     *
     * @var string
     */
    const MAX = 'FOG_FIRMWARE_MAX_CONCURRENT';
    /**
     * The largest cap the setting may hold.
     *
     * @var int
     */
    const MAX_LIMIT = 10000;
    /**
     * The prefix FOS reads as a hold.
     *
     * @var string
     */
    const PREFIX = '##@WAIT ';
    /**
     * How long a task in progress holds a slot after its last check-in.
     * Nothing else expires a task in progress (Task.php), so a host that
     * died mid-flash would hold its slot for good.
     *
     * @var int
     */
    const SLOT_SECONDS = 7200;

    /**
     * The task types the hold applies to: Firmware Update and dbx Update.
     * They equal TaskType::FIRMWARE_UPDATE and TaskType::DBX_UPDATE, and a
     * test pins that. Literals, so a check-in test harness that has no task
     * type model still loads TaskQueue. Firmware Inventory writes nothing to
     * the device and is never held.
     *
     * @var array
     */
    const TYPES = [30, 32];

    /**
     * Whether the hold applies to a task: a Firmware Update or dbx Update
     * task, or a deploy with the firmware first flag (#2457, phase 4).
     *
     * @param object $Task the task that checks in
     *
     * @return bool
     */
    public static function appliesTo($Task): bool
    {
        // The firmware task types live in one predicate; dbx Update
        // (TYPES[1], 32) keeps its own handling and is held as well.
        return FirmwareApproval::isFirmwareTask($Task)
            || self::TYPES[1] === (int)$Task->get('typeID');
    }
    /**
     * Parses a window.
     *
     * @param mixed $value the setting value; anything but a string is not
     *                     a window
     *
     * @return array|null [start minute, end minute] of the day, or null when
     *                    the value is not a window
     */
    public static function parseWindow($value)
    {
        if (!is_string($value)
            || !preg_match(
                '/^([01]\d|2[0-3]):([0-5]\d)-([01]\d|2[0-3]):([0-5]\d)$/',
                $value,
                $m
            )
        ) {
            return null;
        }
        $start = (int)$m[1] * 60 + (int)$m[2];
        $end = (int)$m[3] * 60 + (int)$m[4];
        // Start equal to end is neither a whole day nor an empty one.
        return $start === $end ? null : [$start, $end];
    }
    /**
     * Whether a value is one the window setting may store.
     *
     * @param mixed $value the value
     *
     * @return bool
     */
    public static function isValidWindow($value): bool
    {
        return '' === $value || null !== self::parseWindow($value);
    }
    /**
     * Whether a value is one the cap setting may store.
     *
     * @param mixed $value the value
     *
     * @return bool
     */
    public static function isValidMax($value): bool
    {
        return is_string($value)
            && preg_match('/^\d{1,5}$/', $value)
            && (int)$value <= self::MAX_LIMIT;
    }
    /**
     * Whether a minute of the day is inside a window.
     *
     * @param array $window [start, end] from parseWindow()
     * @param int   $minute the minute of the day
     *
     * @return bool
     */
    public static function inWindow(array $window, int $minute): bool
    {
        list($start, $end) = $window;
        if ($start < $end) {
            return $minute >= $start && $minute < $end;
        }
        // Crosses midnight.
        return $minute >= $start || $minute < $end;
    }
    /**
     * Throws a hold when the task may not start now.
     *
     * @param \FOG\Items\Task         $Task the task that checks in
     * @param \DateTimeImmutable|null $now  the time, null for the current
     *                                      time; the seam a test uses
     *
     * @throws \Exception a message that starts with `##@WAIT `
     *
     * @return void
     */
    public static function assertMayStart($Task, ?\DateTimeImmutable $now = null)
    {
        $id = (int)$Task->get('id');
        $held = self::holdReasons([$id], $now);
        if (isset($held[$id])) {
            throw new \Exception(self::PREFIX . $held[$id]);
        }
    }
    /**
     * Rechecks the native window and cap before issuing a new write grant.
     * The caller must hold the shared admission lock while it checks and
     * reserves capacity. A prior check-in only authorizes continuing a task.
     */
    public static function assertMayGrantMaintenanceWrite(
        \FOG\Items\Task $task,
        ?\DateTimeImmutable $now = null
    ): void {
        $id = (int)$task->get('id');
        if ($id < 1 || (int)$task->get('typeID') !== FirmwareApproval::FIRMWARE_UPDATE_TASK
            || (int)$task->get('stateID') !== (int)self::getProgressState()
        ) {
            throw new \Exception(self::PREFIX . _('Firmware update is not in progress'));
        }
        $reason = self::_closedReason($id, $now, true);
        if (null !== $reason) {
            throw new \Exception(self::PREFIX . $reason);
        }
    }

    /**
     * Serialize admission while temporary updates use the native cap.
     * The same lock covers registered check-in and temporary grant issuance.
     *
     * @return bool Whether the operation acquired the lock and ran.
     */
    public static function withMaintenanceAdmission(callable $work): bool
    {
        if (self::_cap() < 1) {
            $work();
            return true;
        }
        $db = self::$DB->link();
        $name = 'fog_fw_admission.' . substr(hash('sha256', self::$DB->dbName()), 0, 40);
        $lock = $db->prepare('SELECT GET_LOCK(:name, 5)');
        $lock->execute([':name' => $name]);
        $held = (int)$lock->fetchColumn() === 1;
        $lock->closeCursor();
        if (!$held) {
            return false;
        }
        try {
            $work();
            return true;
        } finally {
            $release = $db->prepare('SELECT RELEASE_LOCK(:name)');
            $release->execute([':name' => $name]);
            $release->closeCursor();
        }
    }

    /**
     * Which of these tasks are held now, and why.
     *
     * The one rule: assertMayStart() and the image queue count both ask it
     * (#3479). The caller passes tasks that appliesTo() covers and that are
     * not in progress.
     *
     * A task that has started before is never held. FOS runs the firmware
     * step right after `##@GO`, and checkIn() writes the In-Progress row in
     * taskLog just before it sends that. The row survives taskCheckIn(),
     * which puts a host that rebooted for a capsule back to checked in. It
     * names the task, so an earlier task of the same host does not count.
     *
     * @param int[]                   $taskIDs the tasks
     * @param \DateTimeImmutable|null $now     the time, null for the current
     *                                         time; the seam a test uses
     *
     * @return array<int, string> task id => reason, the held tasks only
     */
    public static function holdReasons(array $taskIDs, ?\DateTimeImmutable $now = null): array
    {
        if ([] === $taskIDs) {
            return [];
        }
        // None of them is in progress, so one read answers for all.
        $reason = self::_closedReason((int)reset($taskIDs), $now);
        if (null === $reason) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT DISTINCT `taskID` FROM `taskLog` '
            . 'WHERE `taskID` IN (' . implode(',', array_map('intval', $taskIDs)) . ') '
            . 'AND `taskStateID` = :state',
            [],
            [':state' => (int)self::getProgressState()]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false.
        $started = array_column(is_array($rows) ? $rows : [], 'taskID');
        return array_fill_keys(array_diff($taskIDs, $started), $reason);
    }
    /**
     * Why no firmware update may start now, or null when one may.
     *
     * Reads the settings on every call, so an empty window and a cap of 0
     * (the defaults) cost nothing and change nothing. A stored value that is
     * not valid reads as off, because the settings page refuses it.
     *
     * @param int                     $taskID       the task to leave out
     * @param \DateTimeImmutable|null $now          the time, null for now
     * @param bool                    $requireCount whether a cap check must return a count
     *
     * @return string|null
     */
    private static function _closedReason(
        int $taskID,
        ?\DateTimeImmutable $now,
        bool $requireCount = false
    ): ?string {
        $window = self::parseWindow((string)self::getSetting(self::WINDOW));
        if (null !== $window) {
            // The display zone, not niceDate(), which is the storage zone:
            // an admin writes the window on the server's wall clock.
            $now = ($now ?? new \DateTimeImmutable('now'))
                ->setTimezone(self::defaultDisplayTimeZone());
            if (!self::inWindow($window, (int)$now->format('G') * 60 + (int)$now->format('i'))) {
                return sprintf(
                    _('Firmware updates start only between %s and %s (server time)'),
                    sprintf('%02d:%02d', intdiv($window[0], 60), $window[0] % 60),
                    sprintf('%02d:%02d', intdiv($window[1], 60), $window[1] % 60)
                );
            }
        }
        $cap = self::_cap();
        if ($cap < 1) {
            return null;
        }
        $running = self::_count($taskID, false, $requireCount);
        if ($running === null) {
            return _('Firmware update concurrency could not be verified');
        }
        return $running < $cap ? null : sprintf(
            _('%d firmware updates are running; the limit is %d'),
            $running,
            $cap
        );
    }
    /**
     * Whether the tasks that run and the tasks that wait to run fill the cap.
     *
     * For a caller that would add a task (#3147). A check-in must not ask
     * this: the waiting tasks would hold each other.
     *
     * @return bool
     */
    public static function isFull(): bool
    {
        $cap = self::_cap();
        return $cap > 0 && self::_count(0, true) >= $cap;
    }
    /**
     * The cap, 0 for none.
     *
     * @return int
     */
    private static function _cap(): int
    {
        $cap = trim((string)self::getSetting(self::MAX));
        return self::isValidMax($cap) ? (int)$cap : 0;
    }
    /**
     * How many tasks update firmware now.
     *
     * @param int  $taskID  the task to leave out
     * @param bool $waiting count the firmware tasks that have not started as
     *                      well. One that was made, and last checked in, more
     *                      than SLOT_SECONDS ago does not count: its host may
     *                      be off for good
     *
     * @param bool $requireCount whether a cap check must return a count
     *
     * @return int|null
     */
    private static function _count(int $taskID, bool $waiting, bool $requireCount = false): ?int
    {
        $cutoff = self::niceDate()
            ->modify('-' . self::SLOT_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
        $recovery = MaintenanceInventory::hasRecoverySchema();
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `tasks` '
            . 'WHERE (`taskTypeID` IN (:fw, :dbx) '
            . 'OR (`taskTypeID` IN (:deploy, :nosnapins) AND `taskFirmwareFirst` = \'1\') '
            // A multicast host holds a slot only until it joins its session
            // (#3147). The session is one stream, however many hosts it has.
            . 'OR (`taskTypeID` = :multicast AND `taskFirmwareStage` = :running)) '
            . 'AND `taskStateID` = :state '
            . 'AND `taskID` <> :id AND `taskCheckIn` >= :cutoff'
            // A temporary write with no known result keeps its slot. Cancel
            // gives the slot back: the limit is about load. The reservation
            // of the host does not read this count and stays.
            . ($recovery
                ? ' OR (`taskMaintenanceDeadline` > :recoveryNow AND `taskMaintenanceResult` IS NULL '
                    . 'AND `taskStateID` <> :canceled AND `taskID` <> :recoveryTask)'
                : '')
            . ($waiting
                ? ' OR `taskTypeID` IN (' . implode(',', self::TYPES) . ') '
                . 'AND `taskStateID` IN (' . implode(',', array_map('intval', self::getQueuedStates())) . ') '
                . "AND GREATEST(`taskCreateTime`, COALESCE(`taskCheckIn`, `taskCreateTime`)) >= '$cutoff'"
                : ''),
            [],
            [
                ':fw' => self::TYPES[0],
                ':dbx' => self::TYPES[1],
                ':deploy' => FirmwareApproval::DEPLOY_TASK,
                ':nosnapins' => FirmwareApproval::DEPLOY_NO_SNAPINS_TASK,
                ':multicast' => FirmwareApproval::MULTICAST_TASK,
                ':running' => FirmwareApproval::STAGE_RUNNING,
                ':state' => (int)self::getProgressState(),
                ':id' => $taskID,
                ':cutoff' => $cutoff
            ] + ($recovery ? [
                ':recoveryNow' => self::niceDate()->format('Y-m-d H:i:s'),
                ':recoveryTask' => $taskID,
                ':canceled' => (int)self::getCancelledState(),
            ] : [])
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if ($requireCount && !isset($rows[0]['n'])) {
            return null;
        }
        return (int)($rows[0]['n'] ?? 0);
    }
}
