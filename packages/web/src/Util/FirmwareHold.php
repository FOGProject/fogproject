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
 * The count and the save are not locked, so check-ins at the same moment can
 * exceed the cap by a few. The cap is a load guard, not a safety boundary.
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
     * Reads the settings on every call, so an empty window and a cap of 0
     * (the defaults) cost nothing and change nothing. A stored value that is
     * not valid reads as off, because the settings page refuses it.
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
        $window = self::parseWindow((string)self::getSetting(self::WINDOW));
        if (null !== $window) {
            // The display zone, not niceDate(), which is the storage zone:
            // an admin writes the window on the server's wall clock.
            $now = ($now ?? new \DateTimeImmutable('now'))
                ->setTimezone(self::defaultDisplayTimeZone());
            if (!self::inWindow($window, (int)$now->format('G') * 60 + (int)$now->format('i'))) {
                throw new \Exception(
                    self::PREFIX . sprintf(
                        _('Firmware updates start only between %s and %s (server time)'),
                        sprintf('%02d:%02d', intdiv($window[0], 60), $window[0] % 60),
                        sprintf('%02d:%02d', intdiv($window[1], 60), $window[1] % 60)
                    )
                );
            }
        }
        $cap = trim((string)self::getSetting(self::MAX));
        if (!self::isValidMax($cap) || (int)$cap < 1) {
            return;
        }
        $cutoff = self::niceDate()
            ->modify('-' . self::SLOT_SECONDS . ' seconds')
            ->format('Y-m-d H:i:s');
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `tasks` '
            . 'WHERE (`taskTypeID` IN (:fw, :dbx) '
            . 'OR (`taskTypeID` = :deploy AND `taskFirmwareFirst` = \'1\')) '
            . 'AND `taskStateID` = :state '
            . 'AND `taskID` <> :id AND `taskCheckIn` >= :cutoff',
            [],
            [
                ':fw' => self::TYPES[0],
                ':dbx' => self::TYPES[1],
                ':deploy' => FirmwareApproval::DEPLOY_TASK,
                ':state' => (int)self::getProgressState(),
                ':id' => (int)$Task->get('id'),
                ':cutoff' => $cutoff
            ]
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        if ((int)($rows[0]['n'] ?? 0) >= (int)$cap) {
            throw new \Exception(
                self::PREFIX . sprintf(
                    _('%d firmware updates are running; the limit is %d'),
                    (int)($rows[0]['n'] ?? 0),
                    (int)$cap
                )
            );
        }
    }
}
