<?php
/**
 * Existing imaging tasks authorize one directory operation.
 *
 * PHP version 7.4+
 *
 * @category DirectoryMembership
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
namespace FOG\Agent;

use FOG\Base\StorageEpoch;
use FOG\Items\Host;
use FOG\Items\TaskType;

/**
 * Reads a host's latest imaging and deploy tasks and says whether the latest
 * deploy task may trigger one directory operation. A task counts once: the
 * state keeps a high-water task id, and a task at or below it is consumed.
 *
 * @category DirectoryMembership
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DirectoryTask extends \FOG\Base\FOGBase
{
    /**
     * Pure decision over the two task rows, so tests need no database.
     *
     * @param array $imaging     the host's latest deploy or capture task row
     * @param array $deploy      the host's latest deploy task row, with the
     *                           Unix times taskCreated and taskEnded
     * @param array $state       the stored directory state
     * @param array $observation the agent's observation (its boot time matters)
     * @param int   $now         the current Unix time
     * @param int[] $deployTypes the ids of the deploy types, see
     *                           TaskType::deployIDs()
     * @param int   $customSince the Unix time since which the Deploy of a
     *                           custom type counts, see _customSince()
     *
     * @return array status (none, in_progress, consumed, baseline, unknown
     *               or eligible) and task_id
     */
    public static function decision(array $imaging, array $deploy, array $state, array $observation, $now, array $deployTypes, int $customSince)
    {
        $high = (int)($state['last_deploy_task_id'] ?? 0);
        $initial = !array_key_exists('last_deploy_task_id', $state)
            && (empty($state['attempt_id']) || 'verified' === ($state['phase'] ?? ''));
        $id = (int)($deploy['taskID'] ?? 0);
        $answer = static function ($status, $task = 0) {
            return ['status' => $status, 'task_id' => (int)$task];
        };
        if (!empty($imaging) && (int)($imaging['taskStateID'] ?? -1) >= 0
            && (int)$imaging['taskStateID'] <= 3) {
            return $answer('in_progress', $id);
        }
        if (!$deploy) {
            return $answer('none');
        }
        if ($id < 1 || !in_array((int)($deploy['taskTypeID'] ?? 0), $deployTypes, true)) {
            return $answer('unknown', $id);
        }
        if ($id <= $high) {
            return $answer('consumed', $id);
        }
        if ((int)($deploy['taskStateID'] ?? -1) >= 0 && (int)$deploy['taskStateID'] <= 3) {
            return $answer('in_progress', $id);
        }
        // A canceled (5) or failed (6) Deploy never authorizes an operation,
        // and plan() never recorded it. Answering unknown here blocked the
        // host and held placement for good. It is no trigger, so answer none.
        // plan() then records it as the baseline when none exists yet.
        if (in_array((int)($deploy['taskStateID'] ?? -1), [5, 6], true)) {
            return $answer('none', $id);
        }
        // FOG started no rejoin from a custom Deploy before the update
        // (#3854), and it cannot tell which of those hosts joined since. So
        // one that was created before it, and ended before it or in the 26
        // hours after it, starts nothing. An old end time can be in another
        // zone, so FOG cannot tell these two apart.
        if (!in_array((int)$deploy['taskTypeID'], TaskType::DEPLOYTASKS, true)
            && (int)($deploy['taskCreated'] ?? 0) < $customSince
            && (int)($deploy['taskEnded'] ?? 0) < $customSince + 3600 * StorageEpoch::BAND_HOURS) {
            return $answer('consumed', $id);
        }
        if (4 !== (int)($deploy['taskStateID'] ?? -1) || empty($deploy['taskStateChangedTime'])) {
            return $answer('unknown', $id);
        }
        try {
            $end = new \DateTimeImmutable($deploy['taskStateChangedTime'], self::storageTimeZone());
            $age = $now - $end->getTimestamp();
            if ($age < 0) {
                return $answer('unknown', $id);
            }
            // The 24-hour limit applies only before a baseline exists, so a
            // host's old Deploy history does not trigger an operation. After
            // that, a late first boot still counts (see the 7-day limit
            // below). Example: a Deploy ends Friday and the PC boots Monday.
            // Before, plan() blocked such a Deploy for good.
            if ($age > 86400 && $initial) {
                return $answer('baseline', $id);
            }
            $started = $observation['boot']['started'] ?? '';
            if (!is_string($started) || '' === $started) {
                return $answer('unknown', $id);
            }
            $boot = new \DateTimeImmutable($started);
            if ($boot->getTimestamp() < $end->getTimestamp() || $boot->getTimestamp() > $now + 60) {
                return $answer('unknown', $id);
            }
            // The current boot must start within 7 days of the Deploy, which
            // covers the first boot after imaging, even a late one. A boot
            // after that is a PC in daily use, and an old Deploy must not
            // rebind it. That Deploy is no trigger. Confirm Retry still
            // rebinds the PC when an admin asks for it.
            if ($boot->getTimestamp() - $end->getTimestamp() > 7 * 86400) {
                return $answer('none', $id);
            }
        } catch (\Throwable $e) {
            return $answer('unknown', $id);
        }
        return $answer('eligible', $id);
    }

    /**
     * When this server began to count the Deploys of custom types: when it
     * ran the schema step gh3854-custom-deploys-count.
     *
     * @return int Unix time
     *
     * @throws \RuntimeException custom_since_unreadable, or a database error
     */
    private static function _customSince(): int
    {
        $q = self::$DB->link()->prepare('SELECT UNIX_TIMESTAMP(snsAppliedAt) FROM schemaNamedSteps WHERE snsID = ?');
        $q->execute(['gh3854-custom-deploys-count']);
        $since = $q->fetchColumn();
        $q->closeCursor();
        // 0 is a date that the database cannot convert. It would let every old
        // Deploy count.
        if ((int)$since < 1) {
            throw new \RuntimeException('custom_since_unreadable');
        }
        return (int)$since;
    }

    /**
     * Reads the two task rows and decides.
     *
     * @param Host  $host        the host
     * @param array $state       the stored directory state
     * @param array $observation the agent's observation
     * @param bool  $lock        whether to lock the task rows (inside a claim)
     *
     * @return array see decision(), and unread when nothing could be read
     */
    public static function read(Host $host, array $state, array $observation, $lock = false)
    {
        // The types first, so no task row is locked while they are read. If
        // they, or the time since which a custom type counts, cannot be read,
        // FOG does not know which Deploy counts (#3854). Then nothing may
        // start, and none would say that there is no Deploy.
        try {
            $deployTypes = TaskType::deployIDs(TaskType::OR_THROW);
            $imagingTypes = TaskType::imagingIDs(TaskType::OR_THROW);
            $customSince = array_diff($deployTypes, TaskType::DEPLOYTASKS) ? self::_customSince() : 0;
        } catch (\RuntimeException $e) {
            return ['status' => 'unknown', 'task_id' => 0, 'unread' => true];
        }
        $db = self::$DB->link();
        $rows = [];
        foreach ([$imagingTypes, $deployTypes] as $types) {
            $q = $db->prepare('SELECT taskID,taskHostID,taskStateID,taskTypeID,taskStateChangedTime,UNIX_TIMESTAMP(taskCreateTime) AS taskCreated,UNIX_TIMESTAMP(taskStateChangedTime) AS taskEnded FROM tasks WHERE taskHostID=? AND taskTypeID IN ('
                .implode(',', array_map('intval', $types)).') ORDER BY taskID DESC LIMIT 1'.($lock ? ' FOR UPDATE' : ''));
            $q->execute([(int)$host->get('id')]);
            $rows[] = $q->fetch(\PDO::FETCH_ASSOC) ?: [];
            $q->closeCursor();
        }
        return self::decision($rows[0], $rows[1], $state, $observation, time(), $deployTypes, $customSince);
    }
}
