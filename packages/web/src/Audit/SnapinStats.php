<?php
/**
 * Which snapins ran, where, and whether they worked.
 *
 * PHP version 7.4+
 *
 * @category SnapinStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Auth\Authorization;

/**
 * Which snapins ran, where, and whether they worked.
 *
 * ADR 0030's snapin subject. Simpler than the imaging one because
 * `snapinTasks` already holds one row per RUN -- there is no fold, and the
 * three counting rules imaging needs do not apply here.
 *
 * THE OUTCOME IS `stReturnCode`, NOT `stState`, and that is the one decision
 * in this class worth arguing about. ADR 0022 decision 2 says state is
 * authoritative for WHAT happened, and it is -- for the LIFECYCLE. It says
 * whether the run is queued, checked in, complete or canceled. It does not
 * say whether the software installed. `stReturnCode` is the exit code the
 * client reported, and SnapinClient sets both in the same save(), so a row
 * carrying a completion date carries the outcome beside it.
 *
 * The two can disagree, and when they do the disagreement is real rather
 * than a defect to hide: a job canceled after its tasks finished leaves
 * rows that ran successfully under a canceled job. The grid shows both
 * columns for exactly that reason. On the lab all 44 rows read Canceled
 * with 43 exit codes of 0.
 *
 * ZERO IS SUCCESS, everything else is not. That is the POSIX convention the
 * client already relies on -- SnapinClient defaults a non-numeric exit code
 * to 1 with "Invalid exit code received" in the details, so "not a number"
 * is already normalized to a failure before it reaches the column. -1 shows
 * up in practice and is a failure like any other.
 *
 * A RUN IS ONE WITH A COMPLETION DATE IN THE WINDOW. Bounding on
 * `stCompleteDate` rather than `stCheckinDate` is what makes this a report
 * about outcomes: a task that checked in and never came back has no outcome
 * to report yet, and BETWEEN excludes its NULL without a special case.
 * Task Management's own panes are where an in-flight snapin is watched.
 *
 * @category SnapinStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SnapinStats extends WindowedStats
{
    /**
     * How many snapins the failures chart names.
     *
     * @var int
     */
    const TOP_N = 8;

    /**
     * The condition of a run that failed. See the class docblock.
     *
     * @var string
     */
    const FAILED = '`st`.`stReturnCode` <> 0';

    /**
     * The name of a run's snapin: its id when the snapin is gone.
     *
     * @var string
     */
    const LABEL = "COALESCE(NULLIF(`snapins`.`sName`, ''), CONCAT('#', `st`.`stSnapinID`))";

    /**
     * The joins every statement here shares.
     *
     * A snapin task knows its snapin by id and its host only through the
     * job, so the names cost two joins and are worth them: a report whose
     * rows say "snapin 3 on host 12" is a report nobody reads. LEFT joins
     * throughout, because a snapin or host deleted since the run must not
     * delete the evidence that it ran.
     *
     * @return string
     */
    private static function _joins()
    {
        return "LEFT OUTER JOIN `snapins`
                       ON `snapins`.`sID` = `st`.`stSnapinID`
                LEFT OUTER JOIN `snapinJobs`
                       ON `snapinJobs`.`sjID` = `st`.`stJobID`
                LEFT OUTER JOIN `hosts`
                       ON `hosts`.`hostID` = `snapinJobs`.`sjHostID`";
    }

    /**
     * The site rule of the report: only the runs on hosts the person may see
     * (#3414), as the one-snapin statements below do. '' is no limit.
     *
     * @return string
     */
    private static function _siteSql()
    {
        $where = Authorization::scopedObjectWhere('host', '`snapinJobs`.`sjHostID`');
        return null === $where ? '' : " AND ($where)";
    }

    /**
     * The job of a run, for a statement whose only use of it is _siteSql().
     * '' when there is no limit.
     *
     * @return string
     */
    private static function _siteJoin()
    {
        return '' === self::_siteSql() ? '' : ' LEFT OUTER JOIN `snapinJobs`'
            . ' ON `snapinJobs`.`sjID` = `st`.`stJobID`';
    }

    /**
     * Runs per day across the window.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _runsPerDaySql()
    {
        return "SELECT " . self::daySlot('`st`.`stCompleteDate`') . " AS `d`, COUNT(*) AS `c`
                  FROM `snapinTasks` AS `st`" . self::_siteJoin() . "
                 WHERE `st`.`stCompleteDate` BETWEEN :start AND :end" . self::_siteSql() . "
                 GROUP BY " . self::daySlot('`st`.`stCompleteDate`');
    }

    /**
     * Failures per day across the window.
     *
     * A separate statement rather than a second column on the one above,
     * so each series is a plain day/count pair the shared zero fill can
     * take without either of them learning about the other.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _failuresPerDaySql()
    {
        return "SELECT " . self::daySlot('`st`.`stCompleteDate`') . " AS `d`, COUNT(*) AS `c`
                  FROM `snapinTasks` AS `st`" . self::_siteJoin() . "
                 WHERE `st`.`stCompleteDate` BETWEEN :start AND :end
                   AND " . self::FAILED . self::_siteSql() . "
                 GROUP BY " . self::daySlot('`st`.`stCompleteDate`');
    }

    /**
     * One snapin's runs per day, for one outcome.
     *
     * Same outcome rule as the fleet statements above: a return code of 0
     * is a success and anything else is a failure. The host is reached
     * through the job, with a LEFT join so a run whose job is gone still
     * counts for an unscoped viewer; a scoped viewer does not see it, as
     * NULL is in no site.
     *
     * @param bool        $failed    true for the failures, false for the
     *                               successes
     * @param string|null $hostWhere Authorization::scopedObjectWhere('host',
     *                               '`snapinJobs`.`sjHostID`'); null is none.
     *
     * @return string SQL taking :snapinID, :start and :end.
     */
    private static function _snapinRunsPerDaySql($failed, $hostWhere)
    {
        return "SELECT " . self::daySlot('`st`.`stCompleteDate`') . " AS `d`, COUNT(*) AS `c`
                  FROM `snapinTasks` AS `st`
                  LEFT OUTER JOIN `snapinJobs`
                         ON `snapinJobs`.`sjID` = `st`.`stJobID`
                 WHERE `st`.`stSnapinID` = :snapinID
                   AND `st`.`stCompleteDate` BETWEEN :start AND :end
                   AND `st`.`stReturnCode` " . ($failed ? '<>' : '=') . " 0"
                . (null === $hostWhere ? '' : " AND (" . $hostWhere . ")") . "
                 GROUP BY " . self::daySlot('`st`.`stCompleteDate`');
    }

    /**
     * When one snapin last completed a run.
     *
     * @param string|null $hostWhere The host scope fragment on
     *                               `snapinJobs`.`sjHostID`; null is none.
     *
     * @return string SQL taking :snapinID, :start and :end.
     */
    private static function _snapinLastRunSql($hostWhere)
    {
        return "SELECT MAX(`st`.`stCompleteDate`) AS `last`
                  FROM `snapinTasks` AS `st`
                  LEFT OUTER JOIN `snapinJobs`
                         ON `snapinJobs`.`sjID` = `st`.`stJobID`
                 WHERE `st`.`stSnapinID` = :snapinID
                   AND `st`.`stCompleteDate` BETWEEN :start AND :end"
                . (null === $hostWhere ? '' : " AND (" . $hostWhere . ")");
    }

    /**
     * One snapin's newest runs.
     *
     * @param int         $limit     How many rows; bound in the query.
     * @param string|null $hostWhere The host scope fragment on
     *                               `snapinJobs`.`sjHostID`; null is none.
     *
     * @return string SQL taking :snapinID, :start and :end.
     */
    private static function _snapinRecentRunsSql($limit, $hostWhere)
    {
        [$fields, $from, $where] = self::_recentRunSource($hostWhere, ':snapinID', ':start', ':end');
        return "SELECT {$fields['hostID']} AS `hostID`, {$fields['hostName']} AS `hostName`,
                       {$fields['completed']} AS `completed`, {$fields['code']} AS `code`
                  FROM $from WHERE $where
                 ORDER BY `st`.`stCompleteDate` DESC, `st`.`stID` DESC
                 LIMIT " . max(1, (int)$limit);
    }

    /**
     * The shared rows and window of a snapin's recent-run list.
     *
     * @return array{array<string, string>, string, string}
     */
    private static function _recentRunSource($hostWhere, string $snapin, string $start, string $end): array
    {
        return [
            [
                'id' => '`st`.`stID`',
                'hostID' => '`snapinJobs`.`sjHostID`',
                'hostName' => "COALESCE(`hosts`.`hostName`, '')",
                'hostExists' => '`hosts`.`hostID`',
                'completed' => '`st`.`stCompleteDate`',
                'code' => '`st`.`stReturnCode`'
            ],
            '`snapinTasks` AS `st` LEFT OUTER JOIN `snapinJobs` ON `snapinJobs`.`sjID` = `st`.`stJobID`'
                . ' LEFT OUTER JOIN `hosts` ON `hosts`.`hostID` = `snapinJobs`.`sjHostID`',
            "`st`.`stSnapinID` = $snapin AND `st`.`stCompleteDate` BETWEEN $start AND $end"
                . ($hostWhere === null ? '' : ' AND (' . $hostWhere . ')')
        ];
    }

    /**
     * The recent-run source for an Overview grid with server-side paging.
     *
     * @return array{array<string, string>, string, string}
     */
    public static function recentRunGridSource(
        int $snapinID,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        ?string $hostWhere
    ): array {
        [$start, $end] = self::clamp($start, $end);
        [$fields, $from, $where] = self::_recentRunSource(
            $hostWhere,
            (string)$snapinID,
            "'" . self::storageBound($start) . "'",
            "'" . self::storageBound($end) . "'"
        );
        $fields['host'] = "COALESCE(NULLIF({$fields['hostName']}, ''), CONCAT('#', {$fields['hostID']}), '')";
        $fields['completedOrder'] = "CONCAT({$fields['completed']}, LPAD({$fields['id']}, 12, '0'))";
        unset($fields['hostName']);
        return [$fields, $from, "$snapinID > 0 AND $where"];
    }

    /**
     * Failures grouped by snapin, biggest first.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _failuresBySnapinSql()
    {
        return "SELECT " . self::LABEL . " AS `snapin`,
                       COUNT(*) AS `c`
                  FROM `snapinTasks` AS `st`
                  " . self::_joins() . "
                 WHERE `st`.`stCompleteDate` BETWEEN :start AND :end
                   AND " . self::FAILED . self::_siteSql() . "
                 GROUP BY `snapin`
                 ORDER BY `c` DESC, `snapin` ASC";
    }

    /**
     * The runs themselves, newest first.
     *
     * Bounded in the query for the same reason ImagingStats' is: a slice
     * after the fetch caps what a caller sees and not what the server
     * reads. MAX_ROWS + 1 so "there were more" is answerable without a
     * second COUNT.
     *
     * @param string $where the condition of _graphWhere(), or ''
     *
     * @return string SQL taking :start and :end, and the binds of $where.
     */
    private static function _runsSql($where = '')
    {
        return "SELECT `st`.`stID` AS `id`,
                       " . self::LABEL . " AS `snapin`,
                       COALESCE(`hosts`.`hostName`, '') AS `hostName`,
                       `snapinJobs`.`sjHostID` AS `hostID`,
                       `st`.`stCompleteDate` AS `completed`,
                       `st`.`stReturnCode` AS `code`,
                       `st`.`stStatus` AS `status`,
                       `st`.`stReturnDetails` AS `details`,
                       `st`.`stState` AS `stateID`
                  FROM `snapinTasks` AS `st`
                  " . self::_joins() . "
                 WHERE `st`.`stCompleteDate` BETWEEN :start AND :end"
                . ('' === $where ? '' : " AND ($where)") . self::_siteSql() . "
                 ORDER BY `st`.`stCompleteDate` DESC, `st`.`stID` DESC
                 LIMIT " . (self::MAX_ROWS + 1);
    }

    /**
     * The condition for the runs behind a part of a graph.
     *
     * @param array              $graph the graph filter, see partWhere()
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array [SQL condition, binds]
     */
    private static function _graphWhere(
        array $graph,
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        switch ($graph['graph']) {
            case 'snapin-failures':
                list($snapin, $binds) = self::partWhere(
                    self::LABEL,
                    $graph,
                    $graph['other'] ? self::failuresBySnapin($start, $end) : []
                );
                return [self::FAILED . " AND $snapin", $binds];
            case 'snapin-per-day':
                return self::dayWhere(
                    '`st`.`stCompleteDate`',
                    $graph,
                    self::readWindow(self::_runsPerDaySql(), $start, $end),
                    $start,
                    $end
                );
            case 'snapin-failed-per-day':
                list($day, $binds) = self::dayWhere(
                    '`st`.`stCompleteDate`',
                    $graph,
                    self::readWindow(self::_failuresPerDaySql(), $start, $end),
                    $start,
                    $end
                );
                return [self::FAILED . " AND $day", $binds];
        }

        return self::NO_ROWS;
    }

    /**
     * The runs of a request, and one more when the limit cuts them.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     * @param array              $graph the graph filter, or []
     *
     * @return array
     */
    private static function _rows(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        list($where, $binds) = [] === $graph
            ? ['', []]
            : self::_graphWhere($graph, $start, $end);

        return self::readWindow(self::_runsSql($where), $start, $end, $binds);
    }

    /**
     * Runs per day, zero filled.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function runsPerDay(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::dailySeries(
            self::readWindow(self::_runsPerDaySql(), $start, $end),
            $start,
            $end
        );
    }

    /**
     * Failures per day, zero filled.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function failuresPerDay(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::dailySeries(
            self::readWindow(self::_failuresPerDaySql(), $start, $end),
            $start,
            $end
        );
    }

    /**
     * Failures grouped by snapin, biggest first.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it.
     */
    public static function failuresBySnapin(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::topN(
            self::readWindow(self::_failuresBySnapinSql(), $start, $end),
            'snapin',
            'c',
            self::TOP_N
        );
    }

    /**
     * The runs themselves, newest first.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     * @param array              $graph the graph filter, or []
     *
     * @return array Rows, capped at MAX_ROWS.
     */
    public static function runs(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        return array_slice(
            self::_rows($start, $end, $graph),
            0,
            self::MAX_ROWS
        );
    }

    /**
     * Whether a row of runs() is a failure, for the count and for its rows.
     *
     * @param array $row a row of runs()
     *
     * @return bool
     */
    public static function isFailure(array $row)
    {
        return 0 !== (int)($row['code'] ?? 0);
    }

    /**
     * One snapin's runs per day, split by outcome, zero filled.
     *
     * The snapin's own series for Snapins -> Overview. A success is a return
     * code of 0 and a failure is any other, as everywhere in this class.
     *
     * @param int                $snapinID  The snapin.
     * @param \DateTimeInterface $start     Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end       Inclusive upper bound, FOG's clock.
     * @param string|null        $hostWhere Authorization::scopedObjectWhere(
     *                                      'host', '`snapinJobs`.`sjHostID`');
     *                                      null is none.
     *
     * @return array ['success' => series, 'failed' => series], each an
     *               ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function runsPerDayOfSnapin(
        $snapinID,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $hostWhere = null
    ) {
        $out = [];
        foreach (['success' => false, 'failed' => true] as $key => $failed) {
            $out[$key] = self::dailySeries(
                self::readWindow(
                    self::_snapinRunsPerDaySql($failed, $hostWhere),
                    $start,
                    $end,
                    [':snapinID' => (int)$snapinID]
                ),
                $start,
                $end
            );
        }

        return $out;
    }

    /**
     * When one snapin last completed a run in the window.
     *
     * @param int                $snapinID  The snapin.
     * @param \DateTimeInterface $start     Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end       Inclusive upper bound, FOG's clock.
     * @param string|null        $hostWhere The host scope fragment on
     *                                      `snapinJobs`.`sjHostID`; null is
     *                                      none.
     *
     * @return string|null The stored completion date, or null for no run.
     */
    public static function lastRunOfSnapin(
        $snapinID,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $hostWhere = null
    ) {
        $rows = self::readWindow(
            self::_snapinLastRunSql($hostWhere),
            $start,
            $end,
            [':snapinID' => (int)$snapinID]
        );
        $row = $rows[0] ?? null;

        return (is_array($row) && !empty($row['last']))
            ? (string)$row['last']
            : null;
    }

    /**
     * One snapin's newest completed runs, with the host of each.
     *
     * @param int                $snapinID  The snapin.
     * @param \DateTimeInterface $start     Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end       Inclusive upper bound, FOG's clock.
     * @param int                $limit     How many runs.
     * @param string|null        $hostWhere The host scope fragment on
     *                                      `snapinJobs`.`sjHostID`; null is
     *                                      none.
     *
     * @return array List of [hostID, hostName, completed, code].
     */
    public static function recentRunsOfSnapin(
        $snapinID,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $limit = 10,
        $hostWhere = null
    ) {
        return self::readWindow(
            self::_snapinRecentRunsSql($limit, $hostWhere),
            $start,
            $end,
            [':snapinID' => (int)$snapinID]
        );
    }

    /**
     * The headline numbers, off the same rows the grid shows.
     *
     * Derived from the run rows rather than asked of the database
     * separately, so a tile cannot disagree with the grid under it.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     * @param array              $graph the graph filter of the table, or [].
     *                                  Only `truncated` depends on it.
     *
     * @return array runs, failures, snapins, hosts, truncated
     */
    public static function totals(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        $rows = self::_rows($start, $end);
        $shown = [] === $graph ? $rows : self::_rows($start, $end, $graph);
        $capped = array_slice($rows, 0, self::MAX_ROWS);

        $failures = 0;
        $snapins = [];
        $hosts = [];
        foreach ($capped as $row) {
            if (self::isFailure((array)$row)) {
                $failures++;
            }
            $snapins[(string)($row['snapin'] ?? '')] = true;
            // Keyed on the id where there is one and the name otherwise, so
            // a run whose host has since been deleted still counts as a
            // machine rather than collapsing every deleted host into one.
            $hosts[(string)($row['hostID'] ?? '') . '/'
                . (string)($row['hostName'] ?? '')] = true;
        }

        return [
            'runs' => count($capped),
            'failures' => $failures,
            'snapins' => count($snapins),
            'hosts' => count($hosts),
            'truncated' => count($shown) > self::MAX_ROWS
        ];
    }
}
