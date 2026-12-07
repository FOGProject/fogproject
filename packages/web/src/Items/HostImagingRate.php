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
     * A multicast session runs at this share of its slowest link-bound
     * host's unicast rate (#2469). Lab batch 1, runs e-solo100 and e-mixed
     * (/images/claude-lab/smart-mc).
     *
     * @var float
     */
    const MULTICAST_EFFICIENCY = 0.88;
    /**
     * A disk-bound slowest host drags a session to this share of its own
     * unicast rate (#2469). Lab batch 1, run e-disk20.
     *
     * @var float
     */
    const DISK_BOUND_EFFICIENCY = 0.42;
    /**
     * A fixed start cost of one session, in seconds (#2469). The lab rig
     * could not measure it: in FOG the PXE boot of the clients dominates it.
     *
     * @var int
     */
    const SESSION_OVERHEAD_SECONDS = 60;
    /**
     * The image size a prediction uses when the image's size is 0 or
     * unknown: 1 GiB.
     *
     * @var int
     */
    const DEFAULT_IMAGE_BYTES = 1073741824;
    /**
     * A split must make the average host finish at least this share sooner
     * than one session (Tom, 2026-12-04).
     *
     * @var float
     */
    const MIN_AVERAGE_SAVING = 0.20;
    /**
     * A split must not make the last host finish more than this share later
     * than one session (Tom, 2026-12-04).
     *
     * @var float
     */
    const MAX_LAST_HOST_DELAY = 0.50;
    /**
     * A host whose median rate, in Mbit/s, is below this share of its link
     * speed is disk-bound: the link is not what holds it back.
     *
     * @var float
     */
    const DISK_BOUND_LINK_SHARE = 0.7;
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
     * The predicted time of one multicast session, in seconds (#2469).
     *
     * A session moves at the speed of its slowest receiver, so the lowest
     * multicast rate among the hosts with history sets it:
     * SESSION_OVERHEAD_SECONDS plus the image size over that rate. A host
     * with no history does not count.
     *
     * Reads hostImagingRates in one query. Writes nothing. A read that fails
     * (a missing table included) counts as no history.
     *
     * @param array $hostIDs    The hosts of the session.
     * @param int   $imageBytes The image size. 0 or less uses
     *                          DEFAULT_IMAGE_BYTES.
     *
     * @return int|null Null when no host has history.
     */
    public static function predictSeconds(array $hostIDs, int $imageBytes): ?int
    {
        // One rate model with predictedRateMbps(), so the two cannot drift.
        $mbps = self::predictedRateMbps($hostIDs);
        return $mbps > 0
            ? self::_seconds($mbps * 1e6 / 8 * 60, $imageBytes)
            : null;
    }
    /**
     * The rate one multicast session of these hosts runs at, in Mbit/s
     * (#2471).
     *
     * The rate predictSeconds() assumes: for each host with history, its
     * median converted to Mbit/s, times MULTICAST_EFFICIENCY when the host
     * is link-bound or DISK_BOUND_EFFICIENCY when it is disk-bound; then the
     * lowest of those. A host with no history does not count. The multicast
     * manager compares it with a node's bandwidth budget.
     *
     * Reads hostImagingRates in one query. Writes nothing. A read that fails
     * (a missing table included) counts as no history.
     *
     * @param array $hostIDs The hosts of the session.
     *
     * @return float 0.0 when no host has history.
     */
    public static function predictedRateMbps(array $hostIDs): float
    {
        $rates = [];
        foreach (self::_hostRates(self::_ids($hostIDs)) as $known) {
            $rates[] = $known['median'] * 8 / 60 / 1e6 * ($known['diskBound']
                ? self::DISK_BOUND_EFFICIENCY
                : self::MULTICAST_EFFICIENCY);
        }
        return [] === $rates ? 0.0 : (float)min($rates);
    }
    /**
     * The rate each host runs a unicast deploy at, in Mbit/s (#2506).
     *
     * The host's unicast median, converted to Mbit/s as predictedRateMbps()
     * converts it, with no efficiency factor: the factors scale a host to a
     * multicast session, and a unicast deploy runs at the host's own rate.
     * TaskQueue::checkIn() compares the sum with a node's bandwidth budget.
     *
     * Reads hostImagingRates in one query. Writes nothing. A read that fails
     * (a missing table included) counts as no history.
     *
     * @param array $hostIDs The hosts.
     *
     * @return array<int, float> host id => Mbit/s. A host with no history,
     *                           and a host id of 0, is not in it.
     */
    public static function unicastRatesMbps(array $hostIDs): array
    {
        $out = [];
        foreach (self::_hostRates(self::_ids($hostIDs)) as $hostID => $known) {
            $out[(int)$hostID] = (float)($known['median'] * 8 / 60 / 1e6);
        }
        return $out;
    }
    /**
     * Which hosts of one multicast session to put in a session of their own
     * (#2391, #2469).
     *
     * A host whose current disk report is failing is slow, and takes no part
     * in the cut below. A host with no unicast history is standard, and takes
     * no part in it either. The other hosts are sorted by multicast rate,
     * fastest first, and each cut between them is predicted: the fast hosts
     * in one session, the rest in another. A cut qualifies when the average
     * host finishes at least MIN_AVERAGE_SAVING sooner than in one session,
     * and the last host no more than MAX_LAST_HOST_DELAY later. The
     * qualifying cut with the lowest average makes its slow hosts slow.
     * There is a suggestion only when both sets have a host.
     *
     * Reads hostImagingRates and hostDiskHealth, one query each. Writes
     * nothing. A read that fails (a missing table included) counts as no
     * history.
     *
     * @param array $hostIDs    The hosts of one session.
     * @param int   $imageBytes The image size. 0 or less uses
     *                          DEFAULT_IMAGE_BYTES.
     *
     * @return array hosts: host id => median (bytes per minute or null),
     *               failing (bool), slow (bool), rate (the multicast rate,
     *               bytes per minute or null), diskBound (bool); split
     *               (bool); predicted: null without a split, else one,
     *               average and last, in seconds (see _predicted()).
     */
    public static function suggestSplit(array $hostIDs, int $imageBytes = 0): array
    {
        $ids = self::_ids($hostIDs);
        if ([] === $ids) {
            return ['hosts' => [], 'split' => false, 'predicted' => null];
        }
        $rates = self::_hostRates($ids);
        $health = HostDiskHealthManager::currentWorst($ids);
        $hosts = [];
        // The hosts the cut ranks: history, and no failing disk.
        $ranked = [];
        foreach ($ids as $hostID) {
            $known = $rates[$hostID] ?? null;
            // Only a known failing result counts. passed, hot, unknown and
            // no report never make a host slow.
            $failing = 'failing' === ($health[$hostID]['result'] ?? null);
            $hosts[$hostID] = [
                'median' => null === $known ? null : $known['median'],
                'failing' => $failing,
                'slow' => $failing,
                'rate' => null === $known ? null : $known['rate'],
                'diskBound' => null !== $known && $known['diskBound']
            ];
            if (null !== $known && !$failing) {
                $ranked[$hostID] = $known['rate'];
            }
        }
        foreach (self::_slowForSpeed($ranked, $imageBytes) as $hostID) {
            $hosts[$hostID]['slow'] = true;
        }
        $slow = count(array_filter(array_column($hosts, 'slow')));
        $split = $slow > 0 && $slow < count($hosts);
        return [
            'hosts' => $hosts,
            'split' => $split,
            'predicted' => $split
                ? self::_predicted($hosts, $imageBytes)
                : null
        ];
    }
    /**
     * The hosts the best qualifying cut puts in the slow session (#2469).
     *
     * @param array $ranked     host id => multicast rate, for the hosts that
     *                          take part in the cut.
     * @param int   $imageBytes The image size.
     *
     * @return array<int> The slow host ids; empty when no cut qualifies.
     */
    private static function _slowForSpeed(array $ranked, int $imageBytes)
    {
        $order = array_keys($ranked);
        // Fastest first. Equal rates keep the host id order, so the answer
        // does not depend on the read order.
        usort(
            $order,
            function ($a, $b) use ($ranked) {
                return [$ranked[$b], $a] <=> [$ranked[$a], $b];
            }
        );
        $count = count($order);
        if ($count < 2) {
            return [];
        }
        $t1 = self::_seconds(min($ranked), $imageBytes);
        $best = 0;
        $bestAverage = null;
        for ($k = 1; $k < $count; ++$k) {
            $fast = array_slice($order, 0, $k);
            $slow = array_slice($order, $k);
            $tf = self::_seconds(
                min(array_intersect_key($ranked, array_flip($fast))),
                $imageBytes
            );
            $ts = self::_seconds(
                min(array_intersect_key($ranked, array_flip($slow))),
                $imageBytes
            );
            $average = ($k * $tf + ($count - $k) * $ts) / $count;
            if ($average > (1 - self::MIN_AVERAGE_SAVING) * $t1
                || !self::_lastHostOk((float)max($tf, $ts), (float)$t1)
            ) {
                continue;
            }
            if (null === $bestAverage || $average < $bestAverage) {
                $bestAverage = $average;
                $best = $k;
            }
        }
        return null === $bestAverage ? [] : array_slice($order, $best);
    }
    /**
     * Whether the last host of a split finishes soon enough (#2469).
     *
     * The cap cannot bind yet. With no contention between the two sessions,
     * the slow session holds the slowest host, so its time equals one
     * session's time T1. The node bandwidth budget adds contention between
     * the sessions, and then the cap matters.
     *
     * @param float $last The later of the two sessions' times, in seconds.
     * @param float $t1   The time of one session, in seconds.
     *
     * @return bool True when $last is at most (1 + MAX_LAST_HOST_DELAY) * $t1.
     */
    private static function _lastHostOk(float $last, float $t1): bool
    {
        return $last <= (1 + self::MAX_LAST_HOST_DELAY) * $t1;
    }
    /**
     * The predicted times of a split, from its final sets (#2469).
     *
     * The slow session holds every slow host, failing ones included. The
     * standard session holds the rest, no-history hosts included. A session
     * with no host that has history has no time, and is left out of average
     * and last.
     *
     * @param array $hosts      suggestSplit()'s hosts, slow already set.
     * @param int   $imageBytes The image size.
     *
     * @return array|null one: one session of every host; average: the mean,
     *                    over the hosts, of the time of each host's own
     *                    session; last: the later session's time. Null when
     *                    no host has history.
     */
    private static function _predicted(array $hosts, int $imageBytes)
    {
        $all = [];
        $rates = ['standard' => [], 'slow' => []];
        $counts = ['standard' => 0, 'slow' => 0];
        foreach ($hosts as $host) {
            $kind = $host['slow'] ? 'slow' : 'standard';
            $counts[$kind]++;
            if (null !== $host['rate']) {
                $all[] = $host['rate'];
                $rates[$kind][] = $host['rate'];
            }
        }
        // No host with history: no time for one session, nor for either
        // session of the split.
        if ([] === $all) {
            return null;
        }
        $times = [];
        $sum = 0;
        $n = 0;
        foreach ($rates as $kind => $list) {
            if ([] === $list) {
                continue;
            }
            $time = self::_seconds(min($list), $imageBytes);
            $times[] = $time;
            $sum += $time * $counts[$kind];
            $n += $counts[$kind];
        }
        return [
            'one' => self::_seconds(min($all), $imageBytes),
            'average' => (int)round($sum / $n),
            'last' => max($times)
        ];
    }
    /**
     * The predicted time of a session whose slowest multicast rate is $rate.
     *
     * @param float $rate       Bytes per minute, above 0.
     * @param int   $imageBytes The image size. 0 or less uses
     *                          DEFAULT_IMAGE_BYTES.
     *
     * @return int Seconds.
     */
    private static function _seconds(float $rate, int $imageBytes): int
    {
        $bytes = $imageBytes > 0 ? $imageBytes : self::DEFAULT_IMAGE_BYTES;
        return (int)round(
            self::SESSION_OVERHEAD_SECONDS + $bytes / ($rate / 60)
        );
    }
    /**
     * The multicast rate of each host with unicast history (#2469).
     *
     * From the newest KEEP rows of each host: the median of the unicast
     * rates (a multicast row is the session's speed, not the host's), and
     * the newest known link speed, multicast rows included (the link is the
     * host's own). A host is disk-bound when its link is known and its
     * median, in Mbit/s, is below DISK_BOUND_LINK_SHARE of the link. An
     * unknown link counts as link-bound.
     *
     * @param array<int> $ids The host ids, already cleaned by _ids().
     *
     * @return array host id => median and rate (bytes per minute), link
     *               (Mb/s or null), diskBound (bool). A host with no
     *               unicast row, or a median of 0, is not in it.
     */
    private static function _hostRates(array $ids)
    {
        if ([] === $ids) {
            return [];
        }
        $rows = self::_rows(
            'SELECT `hirHostID`,`hirRateBytes`,`hirLinkMbps`,`hirTaskTypeID`,'
            . '`hirMulticastSessionID`'
            . ' FROM `hostImagingRates`'
            . ' WHERE `hirHostID` IN (' . implode(',', $ids) . ')'
            . ' ORDER BY `hirHostID`, `hirRecordedAt` DESC, `hirID` DESC'
        );
        // The rows come newest first per host. Keep the newest KEEP rows of
        // each host.
        $seen = [];
        $values = [];
        $links = [];
        foreach ((array)$rows as $row) {
            $hostID = (int)$row['hirHostID'];
            $seen[$hostID] = ($seen[$hostID] ?? 0) + 1;
            if ($seen[$hostID] > self::KEEP) {
                continue;
            }
            if (!isset($links[$hostID])
                && null !== ($row['hirLinkMbps'] ?? null)
            ) {
                $links[$hostID] = (int)$row['hirLinkMbps'];
            }
            if (self::_isMulticast($row)) {
                continue;
            }
            $values[$hostID][] = (float)$row['hirRateBytes'];
        }
        $out = [];
        foreach ($values as $hostID => $list) {
            $median = self::_median($list);
            // A median of 0 predicts nothing: the time would divide by it.
            if ($median <= 0) {
                continue;
            }
            $link = $links[$hostID] ?? null;
            $diskBound = null !== $link
                && $median * 8 / 60 / 1e6 < self::DISK_BOUND_LINK_SHARE * $link;
            $out[$hostID] = [
                'median' => $median,
                'link' => $link,
                'diskBound' => $diskBound,
                'rate' => $median * ($diskBound
                    ? self::DISK_BOUND_EFFICIENCY
                    : self::MULTICAST_EFFICIENCY)
            ];
        }
        return $out;
    }
    /**
     * A list of host ids, as ints, with no 0 and no repeat.
     *
     * @param array $hostIDs The ids.
     *
     * @return array<int>
     */
    private static function _ids(array $hostIDs)
    {
        return array_values(
            array_unique(array_filter(array_map('intval', $hostIDs)))
        );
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
