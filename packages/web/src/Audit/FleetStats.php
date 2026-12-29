<?php
/**
 * How current the fleet is, and which machines have fallen behind.
 *
 * PHP version 7.4+
 *
 * @category FleetStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Router\Route;

/**
 * How current the fleet is, and which machines have fallen behind.
 *
 * ADR 0030's fleet subject, and the first one where the window means
 * something different. Everywhere else it selects EVENTS: rows that happened
 * between two dates. Staleness is not an event, it is a state -- "this
 * machine has not been imaged since March" is true of a machine that did
 * nothing at all in the window. So here the window's END is an AS-OF date
 * and its START is what counts as current: a host deployed inside the window
 * is up to date, and everything else is bucketed by how far behind it is.
 *
 * That is a real difference and it is stated on the page, because a window
 * control that means two different things on two reports is worse than no
 * control at all.
 *
 * NEVER IS ITS OWN ANSWER, not a very large age. A host that has never been
 * imaged and one imaged three years ago are different problems -- the first
 * is usually a registration that never went anywhere, the second is a
 * machine in service running something old. Bucketing them together hides
 * whichever is rarer. On the lab, 83 of 86 hosts have never been deployed,
 * which is what a test fleet looks like and is exactly the number a real
 * one wants to see separated out.
 *
 * BOTH FORMS OF "NO DATE" COUNT AS NEVER. `hostLastDeploy` is NULL on a host
 * that has never been imaged, but installs upgraded across the zero-date
 * schema work carry '0000-00-00 00:00:00' instead, and a comparison that
 * checks only one of them silently reports the other as imaged in the year
 * zero. Both are tested for everywhere a date is read here.
 *
 * @category FleetStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FleetStats extends WindowedStats
{
    /**
     * The age buckets, in days, as upper bounds.
     *
     * Ordered, and the last one is open ended. Chosen to match how people
     * already talk about a fleet -- a month, a quarter, a year -- rather
     * than to divide the range evenly.
     *
     * @var array
     */
    const AGE_BUCKETS = [30, 90, 365];

    /**
     * The host states that a tile counts and that filter the rows.
     *
     * :through is a second name for :end, which _hostsSql() already uses.
     *
     * @return array key of totals() => SQL condition
     */
    private static function _conditions()
    {
        $never = self::noDateSql('`hosts`.`hostLastDeploy`');

        return [
            'never' => $never,
            'current' => "NOT $never
                           AND `hosts`.`hostLastDeploy`
                               BETWEEN :start AND :through",
            'noInventory' => '`inventory`.`iID` IS NULL'
        ];
    }

    /**
     * Deploy age counted in whole days back from the as-of date.
     *
     * @param string $asOf the placeholder of the as-of date
     *
     * @return string
     */
    private static function _ageExpr($asOf = ':end')
    {
        return "DATEDIFF($asOf, `hosts`.`hostLastDeploy`)";
    }

    /**
     * Hosts per age bucket, as of the window's end.
     *
     * A CASE rather than one query per bucket: five round trips to place
     * every host into exactly one of five groups is five chances for the
     * groups to overlap or to leave a gap, and the numbers would still add
     * up to something.
     *
     * THE AGE IS COMPUTED IN A DERIVED TABLE so that :end is written once.
     * The obvious shape puts DATEDIFF(:end, ...) in each WHEN, and a named
     * placeholder cannot be repeated in a statement under native prepares
     * -- which FOG uses. That does not raise here: PDODB logs the failure
     * and hands back false, dailySeries-style zero filling turns the empty
     * result into a full set of buckets, and the chart draws five zeros
     * next to tiles saying 86 hosts. Caught by the shared placeholder gate
     * in tests/lib/report-wiring.php, which is there because of this.
     *
     * Bucketing off a NULL ageDays also matches _hostsSql(), so "never" is
     * expressed the same way in both.
     *
     * @return string SQL taking :end.
     */
    private static function _ageBucketSql()
    {
        $never = self::noDateSql('`hosts`.`hostLastDeploy`');
        $age = self::_ageExpr();
        $cases = '';
        foreach (self::AGE_BUCKETS as $i => $days) {
            $cases .= " WHEN `a`.`ageDays` <= " . (int)$days
                . " THEN " . ($i + 1);
        }
        $last = count(self::AGE_BUCKETS) + 1;

        return "SELECT CASE WHEN `a`.`ageDays` IS NULL THEN 0$cases
                            ELSE $last END AS `b`,
                       COUNT(*) AS `c`
                  FROM (SELECT CASE WHEN $never THEN NULL
                                    ELSE $age END AS `ageDays`
                          FROM `hosts`" . Route::visibleSql('host', 'WHERE') . ") AS `a`
                 GROUP BY `b`
                 ORDER BY `b` ASC";
    }

    /**
     * Hosts registered per day across the window.
     *
     * `hostCreateDate`, not `hostLastDeploy` -- this is the other half of
     * the staleness picture. A fleet whose age profile is drifting older
     * because nothing is being re-imaged looks identical, on the buckets
     * alone, to one that is drifting older because it keeps growing.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _addedPerDaySql()
    {
        return "SELECT " . self::daySlot('`hostCreateDate`') . " AS `d`, COUNT(*) AS `c`
                  FROM `hosts`
                 WHERE `hostCreateDate` BETWEEN :start AND :end" . Route::visibleSql('host') . "
                 GROUP BY " . self::daySlot('`hostCreateDate`');
    }

    /**
     * The headline counts, in one pass over `hosts`.
     *
     * @return string SQL taking :start and :through.
     */
    private static function _totalsSql()
    {
        $is = self::_conditions();
        // Never checked in means neither client has: the legacy client
        // writes hostLastCheckin, the fog-agent writes hostAgentCheckin.
        $noCheckin = self::noDateSql('`hosts`.`hostLastCheckin`')
            . ' AND ' . self::noDateSql('`hosts`.`hostAgentCheckin`');

        return "SELECT COUNT(*) AS `hosts`,
                       SUM({$is['never']}) AS `never`,
                       SUM({$is['current']}) AS `current`,
                       SUM({$is['noInventory']}) AS `noInventory`,
                       SUM($noCheckin) AS `noCheckin`,
                       SUM(`hosts`.`hostPending` = 1) AS `pending`
                  FROM `hosts`
                  LEFT OUTER JOIN `inventory`
                         ON `inventory`.`iHostID` = `hosts`.`hostID`"
            . Route::visibleSql('host', 'WHERE');
    }

    /**
     * The hosts themselves, stalest first.
     *
     * ORDERED BY AGE DESCENDING WITH NEVER FIRST, which is the whole point
     * of the grid: the rows somebody has to act on are the ones at the top,
     * and a default sort by name would bury them among machines that are
     * fine. A descending order puts NULL last, so never needs its own sort
     * key, or the row limit drops those hosts first.
     *
     * @param string $filter a key of _conditions(), or '' for every host
     * @param string $where  the condition of _graphWhere(), which wins, or ''
     *
     * @return string SQL taking :end, and the binds of its condition.
     */
    private static function _hostsSql($filter = '', $where = '')
    {
        $is = '' === $where ? (self::_conditions()[$filter] ?? '') : $where;
        $where = '' === $is
            ? Route::visibleSql('host', 'WHERE')
            : " WHERE ($is)" . Route::visibleSql('host');
        $age = self::_ageExpr();
        // The newer of the two clients' check-ins. GREATEST() answers NULL
        // when any argument is NULL, so a no-date column becomes '' first
        // (sorts below every date) and an all-empty result goes back to NULL.
        $checkin = "NULLIF(GREATEST("
            . "IF(" . self::noDateSql('`hosts`.`hostLastCheckin`')
            . ", '', `hosts`.`hostLastCheckin`), "
            . "IF(" . self::noDateSql('`hosts`.`hostAgentCheckin`')
            . ", '', `hosts`.`hostAgentCheckin`)), '')";

        return "SELECT `hosts`.`hostID` AS `hostID`,
                       `hosts`.`hostName` AS `hostName`,
                       COALESCE(`images`.`imageName`, '') AS `imageName`,
                       `hosts`.`hostLastDeploy` AS `lastDeploy`,
                       $checkin AS `lastCheckin`,
                       `hosts`.`hostCreateDate` AS `created`,
                       CASE WHEN " . self::noDateSql('`hosts`.`hostLastDeploy`')
                           . " THEN NULL ELSE $age END AS `ageDays`,
                       (`inventory`.`iID` IS NOT NULL) AS `hasInventory`
                  FROM `hosts`
                  LEFT OUTER JOIN `images`
                         ON `images`.`imageID` = `hosts`.`hostImage`
                  LEFT OUTER JOIN `inventory`
                         ON `inventory`.`iHostID` = `hosts`.`hostID`" . $where . "
                 ORDER BY `ageDays` IS NULL DESC, `ageDays` DESC, `hosts`.`hostName` ASC
                 LIMIT " . (self::MAX_ROWS + 1);
    }

    /**
     * The condition for the hosts of one age bucket.
     *
     * The same split as _ageBucketSql(), with the age written once.
     *
     * @param string $bucket the number of the bucket, as the URL gave it
     *
     * @return array [SQL condition, binds]
     */
    private static function _bucketWhere($bucket)
    {
        if (!array_key_exists($bucket, self::bucketLabels())) {
            return self::NO_ROWS;
        }
        $never = self::noDateSql('`hosts`.`hostLastDeploy`');
        $bucket = (int)$bucket;
        if (0 === $bucket) {
            return [$never, []];
        }
        $age = self::_ageExpr(':through');
        $after = self::AGE_BUCKETS[$bucket - 2] ?? null;
        $until = self::AGE_BUCKETS[$bucket - 1] ?? null;
        if (null === $after) {
            $is = "$age <= $until";
        } elseif (null === $until) {
            $is = "$age > $after";
        } else {
            $is = "$age BETWEEN " . ($after + 1) . " AND $until";
        }

        return ["NOT $never AND $is", []];
    }

    /**
     * The condition for the hosts behind a part of a graph.
     *
     * @param array              $graph the graph filter, see partWhere()
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     *
     * @return array [SQL condition, binds]
     */
    private static function _graphWhere(
        array $graph,
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        if ('fleet-age' === $graph['graph'] && !$graph['other']) {
            return self::_bucketWhere($graph['part']);
        }
        if ('fleet-added' === $graph['graph']) {
            list($day, $binds) = self::dayWhere(
                '`hosts`.`hostCreateDate`',
                $graph,
                self::readWindow(self::_addedPerDaySql(), $start, $end),
                $start,
                $end,
                // A TIMESTAMP, as in addedPerDay().
                false
            );
            return [
                "`hosts`.`hostCreateDate` BETWEEN :start AND :through AND $day",
                $binds
            ];
        }

        return self::NO_ROWS;
    }

    /**
     * The hosts of a request, and one more when the limit cuts them.
     *
     * @param \DateTimeInterface $start  Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end    The as-of date, FOG's clock.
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

        return self::_read(
            self::_hostsSql($filter, $where),
            $start,
            $end,
            $binds
        );
    }

    /**
     * Runs a statement that can hold a condition of _conditions() or of
     * _graphWhere().
     *
     * :through is the end that readWindow() binds, so it is clamped here in
     * the same way.
     *
     * @param string             $sql   the statement
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     * @param array              $binds more binds of the statement
     *
     * @return array
     */
    private static function _read(
        $sql,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $binds = []
    ) {
        list($lo, $hi) = self::clamp($start, $end);

        return self::readWindow(
            $sql,
            $lo,
            $hi,
            $binds + [':through' => self::storageBound($hi)]
        );
    }

    /**
     * Human labels for the buckets, in the order _ageBucketSql() numbers.
     *
     * A method rather than a constant so the labels can be wrapped in _().
     * xgettext extracts from the literal call site only, so a runtime-built
     * msgid never reaches the catalog.
     *
     * @return array bucket number => label
     */
    public static function bucketLabels()
    {
        return [
            0 => _('Never imaged'),
            1 => _('Within 30 days'),
            2 => _('31 to 90 days'),
            3 => _('91 to 365 days'),
            4 => _('Over a year')
        ];
    }

    /**
     * Hosts per age bucket, as of the window's end.
     *
     * Zero filled across every bucket, for the same reason a daily series
     * is: a bucket that is missing from a chart reads as a bucket that does
     * not apply, when it means nothing is in it -- which is usually the
     * good news somebody wanted to see.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     *
     * @return array Ordered list of ['label' => string, 'count' => int,
     *               'part' => the number of the bucket].
     */
    public static function ageBuckets(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        $rows = self::readWindow(self::_ageBucketSql(), $start, $end);

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int)$row['b']] = (int)$row['c'];
        }

        $out = [];
        foreach (self::bucketLabels() as $b => $label) {
            $out[] = [
                'label' => $label,
                'count' => isset($counts[$b]) ? $counts[$b] : 0,
                'part' => (string)$b
            ];
        }

        return $out;
    }

    /**
     * Hosts registered per day, zero filled.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    public static function addedPerDay(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        // hosts.hostCreateDate is a TIMESTAMP, so it is UTC for every row.
        return self::dailySeries(
            self::readWindow(self::_addedPerDaySql(), $start, $end),
            $start,
            $end,
            'd',
            'c',
            false
        );
    }

    /**
     * The hosts themselves, stalest first.
     *
     * @param \DateTimeInterface $start  Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end    The as-of date, FOG's clock.
     * @param string             $filter 'never', 'current' or 'noInventory' for
     *                                   the hosts that totals() counts under
     *                                   that key
     * @param array              $graph  the graph filter, or []
     *
     * @return array Rows, capped at MAX_ROWS.
     */
    public static function hosts(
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
     * Asked of the database rather than derived from hosts(), which is the
     * opposite of what the imaging and snapin rollups do -- and deliberately.
     * Those two count rows the grid also shows, so deriving is what stops a
     * tile disagreeing with it. Here the grid is capped at MAX_ROWS while
     * the tiles describe the WHOLE fleet: a site with more hosts than the
     * cap would otherwise be told it has exactly MAX_ROWS machines, which is
     * a wrong answer rather than a truncated one.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     * @param array              $graph the graph filter of the table, or [].
     *                                  Only `truncated` depends on it.
     *
     * @return array hosts, never, current, noInventory, noCheckin,
     *               pending, truncated
     */
    public static function totals(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        $rows = self::_read(self::_totalsSql(), $start, $end);
        $row = (array)($rows[0] ?? []);

        $out = [];
        foreach (['hosts', 'never', 'current', 'noInventory', 'noCheckin',
            'pending'] as $k) {
            $out[$k] = (int)($row[$k] ?? 0);
        }
        // The tiles describe the whole fleet; hosts() is capped at MAX_ROWS.
        // Saying so here is what lets the page warn, and what keeps a CSV
        // export from looking complete when it is not. `hosts` is a true
        // count off the database, so the comparison is exact.
        $shown = [] === $graph
            ? $out['hosts']
            : count(self::_rows($start, $end, '', $graph));
        $out['truncated'] = $shown > self::MAX_ROWS;

        return $out;
    }
}
