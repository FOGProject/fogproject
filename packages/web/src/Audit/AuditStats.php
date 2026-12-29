<?php
/**
 * Who changed what, who was refused, and when.
 *
 * PHP version 7.4+
 *
 * @category AuditStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Router\Route;

/**
 * Who changed what, who was refused, and when.
 *
 * ADR 0030's change-and-access subject. The Audit Log page shows the rows;
 * this counts them. "Are we being probed", "who has been editing storage
 * nodes this month", "did the refusals start when we rolled that role out"
 * are all shape questions, and a paged list of 40,000 rows cannot answer a
 * shape question no matter how well it filters.
 *
 * IT AGGREGATES, IT DOES NOT RE-LIST. The grid here is the same rows the
 * Audit Log page serves and is deliberately narrower: the prose sentence,
 * the change detail and the correlation chain stay there. This grid exists
 * so a spike in the chart above it can be read as events.
 *
 * DENIED AND FAILED ARE NOT THE SAME THING and are never added together.
 * `denied` is authorization refusing an action; `failed` is an action that
 * was permitted and then went wrong. One is a security signal and the
 * other is an operational one, and a single "errors" number that mixed
 * them would be actionable as neither. They are separate tiles and
 * separate series.
 *
 * ITS OWN READS ARE NOT AUDITED, and that is a property of the table
 * rather than a decision here -- `auditLog` records actions, and reading a
 * report is not one. Worth stating because a reader will wonder whether
 * opening the page moves the numbers. It does not.
 *
 * @category AuditStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class AuditStats extends WindowedStats
{
    /**
     * How many slices the actor and type charts show.
     *
     * @var int
     */
    const TOP_N = 8;

    /**
     * The outcomes that a tile counts and that filter the rows.
     *
     * @return array key of totals() => SQL condition
     */
    private static function _conditions()
    {
        return [
            'denied' => "`alOutcome` = 'denied'",
            'failed' => "`alOutcome` = 'failed'"
        ];
    }

    /**
     * Events per day across the window.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _perDaySql()
    {
        return "SELECT " . self::daySlot('`alCreatedTime`') . " AS `d`, COUNT(*) AS `c`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end" . Route::visibleSql('auditlog') . "
                 GROUP BY " . self::daySlot('`alCreatedTime`');
    }

    /**
     * Refusals per day across the window.
     *
     * Its own statement rather than a second column on _perDaySql(),
     * because the two series are drawn on one chart and both must be zero
     * filled across the SAME days. dailySeries() does that from the window,
     * not from the rows, so two statements produce two aligned series and
     * one statement with two columns would not.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _deniedPerDaySql()
    {
        return "SELECT " . self::daySlot('`alCreatedTime`') . " AS `d`, COUNT(*) AS `c`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end
                   AND `alOutcome` = 'denied'" . Route::visibleSql('auditlog') . "
                 GROUP BY " . self::daySlot('`alCreatedTime`');
    }

    /**
     * Who is generating the events.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _byActorSql()
    {
        return "SELECT `alCreatedBy` AS `label`, COUNT(*) AS `c`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end" . Route::visibleSql('auditlog') . "
                 GROUP BY `alCreatedBy`
                 ORDER BY `c` DESC, `label` ASC";
    }

    /**
     * What kind of events they are.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _byTypeSql()
    {
        return "SELECT `alType` AS `label`, COUNT(*) AS `c`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end" . Route::visibleSql('auditlog') . "
                 GROUP BY `alType`
                 ORDER BY `c` DESC, `label` ASC";
    }

    /**
     * The headline counts, in one pass.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _totalsSql()
    {
        $is = self::_conditions();

        return "SELECT COUNT(*) AS `events`,
                       COUNT(DISTINCT NULLIF(`alCreatedBy`, '')) AS `actors`,
                       COUNT(DISTINCT NULLIF(`alIP`, '')) AS `addresses`,
                       SUM({$is['denied']}) AS `denied`,
                       SUM({$is['failed']}) AS `failed`,
                       SUM(`alOutcome` = 'partial') AS `partial`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end"
            . Route::visibleSql('auditlog');
    }

    /**
     * The events themselves, newest first.
     *
     * `alText` IS NOT SELECTED. It is a longtext holding the stored prose
     * for a row, it is what the Audit Log page is for, and pulling it into
     * a 5000-row grid would carry the whole detail of every change through
     * a JSON response nobody reads it in.
     *
     * @param string $filter a key of _conditions(), or '' for every event
     * @param string $where  the condition of _graphWhere(), which wins, or ''
     *
     * @return string SQL taking :start and :end, and the binds of $where.
     */
    private static function _eventsSql($filter = '', $where = '')
    {
        $is = '' === $where ? (self::_conditions()[$filter] ?? '') : $where;

        return "SELECT `alID` AS `id`,
                       `alCreatedTime` AS `at`,
                       `alCreatedBy` AS `actor`,
                       `alAuthSource` AS `source`,
                       `alIP` AS `ip`,
                       `alType` AS `type`,
                       `alSubjectType` AS `subjectType`,
                       `alSubjectLabel` AS `subjectLabel`,
                       `alPermission` AS `permission`,
                       `alOutcome` AS `outcome`,
                       `alAffectedCount` AS `affected`
                  FROM `auditLog`
                 WHERE `alCreatedTime` BETWEEN :start AND :end"
                . ('' === $is ? '' : " AND ($is)") . Route::visibleSql('auditlog') . "
                 ORDER BY `alCreatedTime` DESC, `alID` DESC
                 LIMIT " . (self::MAX_ROWS + 1);
    }

    /**
     * The condition for the events behind a part of a graph.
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
            case 'audit-by-type':
                return self::partWhere(
                    '`alType`',
                    $graph,
                    $graph['other'] ? self::byType($start, $end) : []
                );
            case 'audit-by-actor':
                return self::partWhere(
                    '`alCreatedBy`',
                    $graph,
                    $graph['other'] ? self::byActor($start, $end) : []
                );
            case 'audit-per-day':
                return self::dayWhere(
                    '`alCreatedTime`',
                    $graph,
                    self::readWindow(self::_perDaySql(), $start, $end),
                    $start,
                    $end
                );
            case 'audit-denied-per-day':
                list($day, $binds) = self::dayWhere(
                    '`alCreatedTime`',
                    $graph,
                    self::readWindow(self::_deniedPerDaySql(), $start, $end),
                    $start,
                    $end
                );
                return [self::_conditions()['denied'] . " AND $day", $binds];
        }

        return self::NO_ROWS;
    }

    /**
     * The events of a request, and one more when the limit cuts them.
     *
     * @param \DateTimeInterface $start  Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end    Inclusive upper bound, FOG's clock.
     * @param string             $filter a key of _conditions(), or ''
     * @param array              $graph  the graph filter, or []
     *
     * @return array
     */
    private static function _rows(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $filter,
        array $graph
    ) {
        list($where, $binds) = [] === $graph
            ? ['', []]
            : self::_graphWhere($graph, $start, $end);

        return self::readWindow(
            self::_eventsSql($filter, $where),
            $start,
            $end,
            $binds
        );
    }

    /**
     * Events per day, zero filled.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function eventsPerDay(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::dailySeries(
            self::readWindow(self::_perDaySql(), $start, $end),
            $start,
            $end
        );
    }

    /**
     * Refusals per day, zero filled and aligned with eventsPerDay().
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function deniedPerDay(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::dailySeries(
            self::readWindow(self::_deniedPerDaySql(), $start, $end),
            $start,
            $end
        );
    }

    /**
     * Who generated the events, biggest first.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it.
     */
    public static function byActor(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::topN(
            self::readWindow(self::_byActorSql(), $start, $end),
            'label',
            'c',
            self::TOP_N,
            // An unauthenticated attempt has no actor.
            _('Unattributed')
        );
    }

    /**
     * What kind of events they were, biggest first.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it.
     */
    public static function byType(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::topN(
            self::readWindow(self::_byTypeSql(), $start, $end),
            'label',
            'c',
            self::TOP_N,
            // A row from before a type existed has none.
            _('Unattributed')
        );
    }

    /**
     * The events themselves, newest first.
     *
     * @param \DateTimeInterface $start  Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end    Inclusive upper bound, FOG's clock.
     * @param string             $filter 'denied' or 'failed' for the rows that
     *                                   totals() counts under that key
     * @param array              $graph  the graph filter, or []
     *
     * @return array Rows, capped at MAX_ROWS.
     */
    public static function events(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $filter = '',
        array $graph = []
    ) {
        return array_slice(
            self::_rows($start, $end, $filter, $graph),
            0,
            self::MAX_ROWS
        );
    }

    /**
     * The headline numbers.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     * @param array              $graph the graph filter of the table, or [].
     *                                  Only `truncated` depends on it.
     *
     * @return array events, actors, addresses, denied, failed, partial,
     *               truncated
     */
    public static function totals(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        $rows = self::readWindow(self::_totalsSql(), $start, $end);
        $row = (array)($rows[0] ?? []);

        $out = [];
        foreach (['events', 'actors', 'addresses', 'denied', 'failed',
            'partial'] as $k
        ) {
            $out[$k] = (int)($row[$k] ?? 0);
        }
        $shown = [] === $graph
            ? $out['events']
            : count(self::_rows($start, $end, '', $graph));
        $out['truncated'] = $shown > self::MAX_ROWS;

        return $out;
    }
}
