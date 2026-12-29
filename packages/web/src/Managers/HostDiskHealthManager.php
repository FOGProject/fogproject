<?php
/**
 * The hostDiskHealth manager.
 *
 * PHP version 7.4+
 *
 * @category DiskHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * The hostDiskHealth manager.
 *
 * @category DiskHealth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostDiskHealthManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostDiskHealth';
    /**
     * How bad each result is. The worst one wins for a host.
     *
     * A result this version does not know ranks as unknown, the same way
     * HostDiskHealth::resultLabel() shows it.
     *
     * @var array
     */
    const RANK = [
        'passed' => 0,
        'unknown' => 1,
        'hot' => 2,
        'failing' => 3
    ];
    /**
     * The results that need attention.
     *
     * @var string[]
     */
    const ISSUES = ['failing', 'hot'];
    /**
     * Whether a result needs attention: failing or hot.
     *
     * @param string $result the worst result of a host
     *
     * @return bool
     */
    public static function isIssue($result)
    {
        return in_array($result, self::ISSUES, true);
    }
    /**
     * The current disk health of the given hosts, one answer per host.
     *
     * "Current" is the host's most recent report: the rows of its highest
     * hdhTaskID. It is NOT the latest row per disk path. A replaced or
     * removed disk keeps its last row forever, so "latest per /dev/sdb"
     * would show a failing disk the host no longer has. The most recent
     * task reports every disk the host has now.
     *
     * One query for all the hosts. The caller passes ids that are already
     * scoped to the user's sites: this method applies no scope of its own,
     * so it cannot widen what the caller may see. Every id is cast to int
     * before it is written into the IN list. No ids runs no query.
     *
     * A host with no report is absent from the answer.
     *
     * @param array $hostIds the host ids, already site-scoped
     *
     * @return array host id => ['result' => worst result (failing, hot,
     *               unknown or passed), 'date' => the report date, 'disks' =>
     *               how many disks the report holds, 'issues' => the list of
     *               ['disk', 'result', 'model', 'serial'] whose result is
     *               failing or hot]
     */
    public static function currentWorst(array $hostIds)
    {
        $ids = array_values(
            array_unique(array_filter(array_map('intval', $hostIds)))
        );
        if (!$ids) {
            return [];
        }
        $rows = self::$DB->query(
            'SELECT `h`.`hdhHostID` AS `hostID`, `h`.`hdhResult` AS `result`, '
            . '`h`.`hdhDisk` AS `disk`, `h`.`hdhModel` AS `model`, '
            . '`h`.`hdhSerial` AS `serial`, `h`.`hdhDate` AS `date` '
            . self::_currentRows('WHERE `hdhHostID` IN (' . implode(',', $ids) . ') ')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        // PDODB answers no rows with false, and (array)false is [false].
        if (!is_array($rows)) {
            return [];
        }
        // One entry per (host, disk) inside the latest task. FOS can post
        // the same disk twice in one task, and it must count and list once,
        // at its worst result. A row with an empty disk path has no key to
        // dedupe on, so each such row stays its own entry.
        $disks = [];
        foreach ($rows as $row) {
            $hostID = (int)$row['hostID'];
            $row['result'] = isset(self::RANK[$row['result']])
                ? $row['result']
                : 'unknown';
            $key = '' !== (string)$row['disk']
                ? 'd' . $row['disk']
                : 'n' . count($disks[$hostID] ?? []);
            if (isset($disks[$hostID][$key])
                && self::RANK[$row['result']]
                <= self::RANK[$disks[$hostID][$key]['result']]
            ) {
                continue;
            }
            $disks[$hostID][$key] = $row;
        }
        $out = [];
        foreach ($disks as $hostID => $hostDisks) {
            foreach ($hostDisks as $row) {
                $result = $row['result'];
                if (!isset($out[$hostID])) {
                    $out[$hostID] = [
                        'result' => $result,
                        'date' => (string)$row['date'],
                        'disks' => 0,
                        'issues' => []
                    ];
                }
                $host = &$out[$hostID];
                ++$host['disks'];
                if (self::RANK[$result] > self::RANK[$host['result']]) {
                    $host['result'] = $result;
                }
                // The rows of one task share a date, but take the latest.
                if (strcmp((string)$row['date'], $host['date']) > 0) {
                    $host['date'] = (string)$row['date'];
                }
                if (self::isIssue($result)) {
                    $host['issues'][] = [
                        'disk' => (string)$row['disk'],
                        'result' => $result,
                        'model' => (string)$row['model'],
                        'serial' => (string)$row['serial']
                    ];
                }
                unset($host);
            }
        }
        return $out;
    }
    /**
     * Only the hosts whose current result is failing or hot.
     *
     * One definition of "has an issue" for the group Overview, the Hosts
     * Overview and the Disk Health report.
     *
     * @param array $worst the currentWorst() answer
     *
     * @return array host id => the same entry, issues only
     */
    public static function issues(array $worst)
    {
        return array_filter(
            $worst,
            function ($health) {
                return self::isIssue($health['result']);
            }
        );
    }
    /**
     * How many non-pending hosts issues() would list, counted in SQL (#4370).
     *
     * currentWorst() brings back a row for each disk, which is too much for a
     * count that the Dashboard reads each minute. One row that is failing or
     * hot in the current report makes the host's worst result an issue.
     *
     * @param string|null $where the Authorization::scopedObjectWhere('host',
     *                           '`hosts`.`hostID`') fragment, or null
     *
     * @return int|null null when the query failed
     */
    public static function issueHostCount($where)
    {
        $total = self::$DB->query(
            'SELECT COUNT(DISTINCT `h`.`hdhHostID`) AS `total` '
            . self::_currentRows()
            . ' JOIN `hosts` ON `hosts`.`hostID` = `h`.`hdhHostID` '
            . 'WHERE `hosts`.`hostPending` = 0 '
            . "AND `h`.`hdhResult` IN ('" . implode("','", self::ISSUES) . "')"
            . (null === $where ? '' : ' AND (' . $where . ')')
        )->fetch()->get('total');

        return self::$DB->error ? null : (int)$total;
    }
    /**
     * The FROM of the current rows, as `h`: those of each host's highest
     * hdhTaskID. See currentWorst().
     *
     * @param string $where a WHERE that limits the hosts, or ''
     *
     * @return string
     */
    private static function _currentRows($where = '')
    {
        return 'FROM `hostDiskHealth` AS `h` '
            . 'JOIN (SELECT `hdhHostID`, MAX(`hdhTaskID`) AS `task` '
            . 'FROM `hostDiskHealth` '
            . $where
            . 'GROUP BY `hdhHostID`) AS `m` '
            . 'ON `m`.`hdhHostID` = `h`.`hdhHostID` '
            . 'AND `m`.`task` = `h`.`hdhTaskID`';
    }
    /**
     * The ids of the non-pending hosts that have any disk report.
     *
     * For a page that has no id list of its own (the Hosts Overview and the
     * report). It ANDs the caller's host scope fragment, so the answer is
     * only hosts the user may see, and it keeps the list handed to
     * currentWorst() to the hosts that can have an answer.
     *
     * @param string|null $where the Authorization::scopedObjectWhere('host',
     *                           '`hosts`.`hostID`') fragment, or null
     *
     * @return int[]
     */
    public static function reportedHostIds($where)
    {
        $rows = self::$DB->query(
            'SELECT `hosts`.`hostID` AS `id` FROM `hosts` '
            . 'WHERE `hosts`.`hostPending` = 0 '
            . 'AND `hosts`.`hostID` IN '
            . '(SELECT `hdhHostID` FROM `hostDiskHealth`)'
            . (null === $where ? '' : ' AND (' . $where . ')')
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($rows)
            ? array_map('intval', array_column($rows, 'id'))
            : [];
    }
}
