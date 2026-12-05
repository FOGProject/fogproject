<?php
/**
 * The imaging speed history of a host.
 *
 * PHP version 7.4+
 *
 * @category HostImagingRate
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGBase;
use FOG\Managers\HostDiskHealthManager;

/**
 * One row per host per successful deploy (#2391), in hostImagingRates.
 *
 * TaskQueue::checkout() calls record() when a deploy completes. The rate is
 * the last tasks.taskBPM that FOS posted, in bytes per minute, and the link
 * speed is the one FOS reported on the task (tasks.taskLinkMbps). The newest
 * KEEP rows of a host stay, and record() removes the older ones.
 *
 * Raw SQL, like RecycleBin, because hostImagingRates is not a REST class.
 * A history that cannot be written must never fail a checkout, so the
 * caller catches what record() throws.
 *
 * @category HostImagingRate
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostImagingRate extends FOGBase
{
    /**
     * How many rows of one host are kept.
     *
     * @var int
     */
    const KEEP = 20;
    /**
     * Writes the history row of a task that just completed, then prunes.
     *
     * Writes nothing for a task that is not a deploy (a capture's rate is a
     * read rate), a task with no host, or a task with no rate that has a
     * unit.
     *
     * @param Task $task The task, with its state already Complete.
     *
     * @throws \Exception When the insert or the prune failed.
     *
     * @return bool True when a row was written.
     */
    public static function record(Task $task)
    {
        $hostID = (int)$task->get('hostID');
        if (!$task->isDeploy() || $hostID < 1) {
            return false;
        }
        $bytes = Task::rateBytes((string)$task->get('bpm'));
        if (null === $bytes) {
            return false;
        }
        $link = (int)$task->get('linkMbps');
        $session = (int)$task->get('multicastSessionID');
        $result = self::$DB->query(
            'INSERT INTO `hostImagingRates`'
            . ' (`hirHostID`,`hirTaskID`,`hirTaskTypeID`,'
            . '`hirMulticastSessionID`,`hirRateBytes`,`hirLinkMbps`,'
            . '`hirRecordedAt`)'
            . ' VALUES (:host, :task, :type, :session, :rate, :link, :at)',
            [],
            [
                ':host' => $hostID,
                ':task' => (int)$task->get('id'),
                ':type' => (int)$task->get('typeID'),
                ':session' => $session > 0 ? $session : null,
                ':rate' => (int)round($bytes),
                ':link' => $link > 0 ? $link : null,
                // The storage zone, as every stored time is written.
                ':at' => self::storageNow()
            ]
        );
        if (false !== $result->error) {
            throw new \Exception(_('Unable to record the imaging rate'));
        }
        self::_prune($hostID);
        return true;
    }
    /**
     * Deletes the rows of a host beyond the newest KEEP.
     *
     * @param int $hostID The host id.
     *
     * @throws \Exception When the read or the delete failed.
     *
     * @return void
     */
    private static function _prune($hostID)
    {
        $rows = self::_rows(
            'SELECT `hirID` FROM `hostImagingRates`'
            . ' WHERE `hirHostID` = :host'
            . ' ORDER BY `hirRecordedAt` DESC, `hirID` DESC',
            [':host' => $hostID]
        );
        if (null === $rows) {
            throw new \Exception(_('Unable to prune the imaging rates'));
        }
        $old = [];
        foreach (array_slice($rows, self::KEEP) as $row) {
            $old[] = (int)$row['hirID'];
        }
        if ([] === $old) {
            return;
        }
        $result = self::$DB->query(
            'DELETE FROM `hostImagingRates` WHERE `hirHostID` = :host'
            . ' AND `hirID` IN (' . implode(',', $old) . ')',
            [],
            [':host' => $hostID]
        );
        if (false !== $result->error) {
            throw new \Exception(_('Unable to prune the imaging rates'));
        }
    }
    /**
     * The newest row of a host.
     *
     * @param int $hostID The host id.
     *
     * @return array|null rate (bytes per minute), link (Mb/s or null),
     *                    recordedAt (storage zone), multicast (bool);
     *                    null with no row.
     */
    public static function latest($hostID)
    {
        $rows = self::_rows(
            'SELECT `hirRateBytes`,`hirLinkMbps`,`hirRecordedAt`,'
            . '`hirTaskTypeID`,`hirMulticastSessionID`'
            . ' FROM `hostImagingRates` WHERE `hirHostID` = :host'
            . ' ORDER BY `hirRecordedAt` DESC, `hirID` DESC LIMIT 1',
            [':host' => (int)$hostID]
        );
        if (empty($rows[0]) || !is_array($rows[0])) {
            return null;
        }
        return [
            'rate' => (float)$rows[0]['hirRateBytes'],
            'link' => null === $rows[0]['hirLinkMbps']
                ? null
                : (int)$rows[0]['hirLinkMbps'],
            'recordedAt' => (string)$rows[0]['hirRecordedAt'],
            'multicast' => self::_isMulticast($rows[0])
        ];
    }
    /**
     * Whether a row came from a multicast deploy.
     *
     * A multicast host writes at the speed of the slowest client in the
     * session, so its rate is not its own. The session id marks it, and the
     * task type backs that up for a task that never had a session id.
     *
     * @param array $row A row with hirTaskTypeID and hirMulticastSessionID.
     *
     * @return bool
     */
    private static function _isMulticast(array $row)
    {
        return (int)($row['hirMulticastSessionID'] ?? 0) > 0
            || TaskType::MULTICAST === (int)($row['hirTaskTypeID'] ?? 0);
    }
    /**
     * The rate each host had before a task, in one query.
     *
     * For each host, the newest row that an earlier task wrote. A row of
     * the task itself is not "before" it, and neither is a row of a later
     * task, so a live run never shows itself.
     *
     * @param array $hostByTask Host id by task id.
     *
     * @return array By task id: rate (bytes per minute) and multicast
     *               (bool). A task with no earlier row for its host is not
     *               in it.
     */
    public static function previousRates(array $hostByTask)
    {
        $hostIDs = [];
        foreach ($hostByTask as $hostID) {
            if ((int)$hostID > 0) {
                $hostIDs[(int)$hostID] = (int)$hostID;
            }
        }
        if ([] === $hostIDs) {
            return [];
        }
        $hostIDs = array_values($hostIDs);
        $rows = self::_rows(
            'SELECT `hirHostID`,`hirTaskID`,`hirRateBytes`,'
            . '`hirTaskTypeID`,`hirMulticastSessionID`'
            . ' FROM `hostImagingRates`'
            . ' WHERE `hirHostID` IN (' . implode(',', $hostIDs) . ')'
            . ' ORDER BY `hirHostID`, `hirRecordedAt` DESC, `hirID` DESC'
        );
        // The rows come newest first, so the first row of a host that an
        // earlier task wrote is the one to take.
        $tasksByHost = [];
        foreach ($hostByTask as $taskID => $hostID) {
            $tasksByHost[(int)$hostID][] = (int)$taskID;
        }
        $out = [];
        foreach ((array)$rows as $row) {
            foreach ($tasksByHost[(int)$row['hirHostID']] ?? [] as $taskID) {
                if (isset($out[$taskID])) {
                    continue;
                }
                // A row with no task id cannot be ordered. It is taken as
                // earlier.
                if (null !== $row['hirTaskID']
                    && (int)$row['hirTaskID'] >= (int)$taskID
                ) {
                    continue;
                }
                $out[$taskID] = [
                    'rate' => (float)$row['hirRateBytes'],
                    'multicast' => self::_isMulticast($row)
                ];
            }
        }
        return $out;
    }
    /**
     * Which hosts of one multicast session would hold the others back (#2391).
     *
     * A session moves at the speed of its slowest receiver. For each host it
     * takes the median of the unicast rates in its newest KEEP rows: a
     * multicast row is the session's speed, not the host's. A host is slow
     * when its median is below half of the fastest host's median, or when
     * its current disk report is failing. Every other host is standard, a
     * host with no unicast history included. There is a suggestion only when
     * both sets have a host.
     *
     * Reads hostImagingRates and hostDiskHealth, one query each. Writes
     * nothing. A read that fails (a missing table included) counts as no
     * history.
     *
     * @param array $hostIDs The hosts of one session.
     *
     * @return array hosts: host id => median (bytes per minute or null),
     *               failing (bool), slow (bool); split (bool).
     */
    public static function suggestSplit(array $hostIDs): array
    {
        $ids = array_values(
            array_unique(array_filter(array_map('intval', $hostIDs)))
        );
        if ([] === $ids) {
            return ['hosts' => [], 'split' => false];
        }
        $rows = self::_rows(
            'SELECT `hirHostID`,`hirRateBytes`,`hirTaskTypeID`,'
            . '`hirMulticastSessionID`'
            . ' FROM `hostImagingRates`'
            . ' WHERE `hirHostID` IN (' . implode(',', $ids) . ')'
            . ' ORDER BY `hirHostID`, `hirRecordedAt` DESC, `hirID` DESC'
        );
        // The rows come newest first per host. Keep the newest KEEP rows of
        // each host, then drop the multicast ones.
        $seen = [];
        $rates = [];
        foreach ((array)$rows as $row) {
            $hostID = (int)$row['hirHostID'];
            $seen[$hostID] = ($seen[$hostID] ?? 0) + 1;
            if ($seen[$hostID] > self::KEEP || self::_isMulticast($row)) {
                continue;
            }
            $rates[$hostID][] = (float)$row['hirRateBytes'];
        }
        $health = HostDiskHealthManager::currentWorst($ids);
        $hosts = [];
        $fastest = null;
        foreach ($ids as $hostID) {
            $median = isset($rates[$hostID])
                ? self::_median($rates[$hostID])
                : null;
            if (null !== $median && (null === $fastest || $median > $fastest)) {
                $fastest = $median;
            }
            $hosts[$hostID] = [
                'median' => $median,
                // Only a known failing result counts. passed, hot, unknown
                // and no report never make a host slow.
                'failing' => 'failing' === ($health[$hostID]['result'] ?? null),
                'slow' => false
            ];
        }
        $slow = 0;
        foreach ($hosts as &$host) {
            $host['slow'] = $host['failing']
                || (null !== $host['median'] && $host['median'] < $fastest / 2);
            $slow += $host['slow'] ? 1 : 0;
        }
        unset($host);
        return [
            'hosts' => $hosts,
            'split' => $slow > 0 && $slow < count($hosts)
        ];
    }
    /**
     * The median of a list of numbers.
     *
     * @param array $values At least one number.
     *
     * @return float With an even count, the mean of the two middle values.
     */
    private static function _median(array $values)
    {
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);
        return $n % 2
            ? (float)$values[$mid]
            : ((float)$values[$mid - 1] + (float)$values[$mid]) / 2;
    }
    /**
     * Reads rows.
     *
     * @param string $sql  The statement.
     * @param array  $bind The bound values.
     *
     * @return array|null The rows, null when the read failed (a missing
     *                    table included, before the schema step ran).
     */
    private static function _rows($sql, array $bind = [])
    {
        $result = self::$DB->query($sql, [], $bind);
        if (false !== $result->error) {
            return null;
        }
        $result = $result->fetch(\PDO::FETCH_ASSOC, 'fetch_all');
        if (false !== $result->error) {
            return null;
        }
        return (array)$result->get();
    }
}
