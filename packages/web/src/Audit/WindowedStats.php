<?php
/**
 * The parts every windowed rollup does the same way.
 *
 * PHP version 7.4+
 *
 * @category WindowedStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Base\FOGBase;

/**
 * The parts every windowed rollup does the same way.
 *
 * ADR 0030 decision 2 puts each subject's aggregation in its own class under
 * `src/`. Those classes differ in their SQL and in nothing else: they all
 * clamp the same window, bind it the same way, and turn a sparse GROUP BY
 * into a dense daily series. Extracted when the second one arrived rather
 * than the fifth, because two of the three are traps and copying a trap is
 * how it stops being fixed in one place.
 *
 * THE ZERO FILL IS THE TRAP. A day on which nothing happened produces no
 * row, and a chart library draws a line straight across a missing day -- so
 * an idle week reads as steady activity. Every series that leaves a subclass
 * has one entry per day in the window, in order, so a quiet day is a point
 * at zero. It is a contract, not a courtesy to one caller.
 *
 * THE CLAMP IS THE OTHER. A window is a filter, not a limit: "the last year"
 * on a server mid-rollout is every row it has. The cap moves the START, so a
 * caller asking for more gets the recent end of what it asked for; clipping
 * the other way would answer with the oldest window and give no sign it had.
 *
 * BOUNDS ARE BOUND IN THE STORAGE ZONE, which is the reason the bind lives
 * here rather than in each subclass. The columns being compared are stamped
 * by FOGController::save() through FOGBase::niceDate(), in the storage zone
 * (UTC once the boundary is crossed); a bound formatted in any other zone is
 * offset by however far apart the two are and does not error -- BETWEEN
 * just matches a shifted window and answers a question nobody asked. A
 * DateTimeInterface carries its own zone, so storageBound() moves each one
 * before formatting it, and a caller may build its window in either zone.
 *
 * DAYS ARE THE VIEWER'S. A per-day series groups on daySlot(), not DATE(),
 * and dailySeries() puts each slot on its display-zone day (#1935).
 *
 * @category WindowedStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class WindowedStats extends FOGBase
{
    /**
     * The longest window one call will read.
     *
     * 366 rather than 365 because the dashboard's widest view is a year and
     * a leap year is 366 days -- a cap that clips the widest shipped view
     * would be a bug reported as "the 1 Year graph is missing a day".
     *
     * @var int
     */
    const MAX_DAYS = 366;

    /**
     * The most rows a grid will carry back.
     *
     * Same stance as ActivityWindow::MAX_ROWS. A report says so on screen
     * when it truncates rather than quietly showing a prefix.
     *
     * @var int
     */
    const MAX_ROWS = 5000;

    /**
     * The condition and binds of a graph filter that matches nothing.
     *
     * @var array
     */
    const NO_ROWS = ['0 = 1', []];

    /**
     * Run one of a subclass' statements over a clamped window.
     *
     * ONLY THE PLACEHOLDERS THE STATEMENT ACTUALLY USES are bound. A
     * prepared statement handed a named parameter it does not mention fails
     * with SQLSTATE[HY093] Invalid parameter number, which is a fatal rather
     * than a wrong answer -- but it is a fatal that appears only for the
     * subset of statements that happen not to need one of the two bounds,
     * and every rollup here has at least one. A staleness question is
     * "as of :end" with no lower bound at all; a census question uses
     * neither. Filtering here is what lets a subclass write the statement
     * its question needs rather than padding it with a bound it ignores.
     *
     * @param string             $sql   a statement using any of :start, :end
     * @param \DateTimeInterface $start the lower bound as given
     * @param \DateTimeInterface $end   the upper bound as given
     * @param array              $binds any further placeholders the
     *                                  statement uses, already resolved;
     *                                  filtered the same way
     *
     * @return array
     */
    protected static function readWindow(
        $sql,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $binds = []
    ) {
        list($start, $end) = static::clamp($start, $end);

        $all = array_merge(
            $binds,
            [
                ':start' => self::storageBound($start),
                ':end' => self::storageBound($end)
            ]
        );
        $used = [];
        foreach ($all as $name => $value) {
            // Word boundary on the right, so :start does not match a
            // :started that a future statement introduces.
            if (preg_match('/' . preg_quote($name, '/') . '\b/', $sql)) {
                $used[$name] = $value;
            }
        }

        $rows = self::$DB->query($sql, [], $used)
            ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
            ->get();

        // A failed query answers false, and (array)false would be one row.
        return is_array($rows) ? $rows : [];
    }

    /**
     * A sparse day => count result turned into a dense daily series.
     *
     * @param array              $rows  rows carrying a date and a count
     * @param \DateTimeInterface $start the lower bound as given
     * @param \DateTimeInterface $end   the upper bound as given
     * @param string             $dateK the rows' date column
     * @param string             $countK the rows' count column
     * @param bool               $isDatetime whether the charted column is
     *                                  DATETIME rather than TIMESTAMP. It is
     *                                  passed to toDisplayStored(), which can
     *                                  only tell from the column type whether
     *                                  a value near the UTC boundary is UTC.
     *                                  A TIMESTAMP read as DATETIME there is
     *                                  taken for pre-boundary local time and
     *                                  lands on the wrong day, or past the
     *                                  end of the series (forum 18305).
     *
     * @return array Ordered list of ['date' => 'Y-m-d', 'count' => int].
     */
    protected static function dailySeries(
        array $rows,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $dateK = 'd',
        $countK = 'c',
        $isDatetime = true
    ) {
        // Clamped here as well as inside readWindow(), because this walks
        // the window itself -- an unclamped one would emit a point per day
        // for however long was asked for while the query answered for
        // MAX_DAYS, and the series would run off the data.
        list($start, $end) = static::clamp($start, $end);

        // Each row's date is a daySlot() value: a stored time, so in the
        // storage zone (UTC once the boundary is crossed). It is moved to the
        // display zone before its day is taken, and slots that land on the
        // same display day are summed. Taking DATE() of the stored value
        // instead counted runs by UTC day, so an evening run west of UTC
        // landed on the next day (#1935).
        $counts = [];
        foreach ($rows as $row) {
            if (!isset($row[$dateK])) {
                continue;
            }
            $day = self::_slotDay($row[$dateK], $isDatetime);
            $counts[$day] = (isset($counts[$day]) ? $counts[$day] : 0)
                + (int)$row[$countK];
        }

        // DatePeriod's end is EXCLUSIVE, so the last day of the window would
        // be dropped without this. The bound is moved rather than the period
        // extended, because $end carries a time of day the caller chose and
        // adding a day to it would reach into the day after. Both bounds are
        // already in the display zone (see clamp()), so these are the days
        // the viewer sees.
        $through = (new \DateTimeImmutable($end->format('Y-m-d')))
            ->modify('+1 day');
        $period = new \DatePeriod(
            new \DateTimeImmutable($start->format('Y-m-d')),
            new \DateInterval('P1D'),
            $through
        );

        $series = [];
        foreach ($period as $day) {
            $key = $day->format('Y-m-d');
            $series[] = [
                'date' => $key,
                'count' => isset($counts[$key]) ? $counts[$key] : 0
            ];
        }

        return $series;
    }

    /**
     * A grouped result capped to the biggest N, with the rest folded up.
     *
     * Folded into one "Other" entry rather than dropped, so the slices still
     * add up to the total on the tile above them -- a chart that silently
     * omits the tail is a chart that disagrees with its own headline.
     *
     * The label is for the page. `part` and `other` say what an entry is, so
     * a real value "Other" stays apart from the fold (#4296).
     *
     * @param array  $rows  rows ordered biggest first
     * @param string $labelK the rows' label column
     * @param string $countK the rows' count column
     * @param int    $limit  how many keep their own entry
     * @param string $blank  the label of the blank value
     *
     * @return array Ordered list of ['label' => string, 'count' => int,
     *               'part' => the raw value, 'other' => whether it is the
     *               fold].
     */
    protected static function topN(
        array $rows,
        $labelK,
        $countK = 'c',
        $limit = 10,
        $blank = ''
    ) {
        $out = [];
        $other = 0;
        $limit = (int)$limit;
        foreach (array_values($rows) as $i => $row) {
            $count = (int)($row[$countK] ?? 0);
            if ($limit > 0 && $i >= $limit) {
                $other += $count;
                continue;
            }
            $part = (string)($row[$labelK] ?? '');
            // SQL compares without the trailing spaces, so a value of only
            // spaces is in the group of the blank one.
            $part = '' === rtrim($part, ' ') ? '' : $part;
            $out[] = [
                'label' => '' === $part ? $blank : $part,
                'count' => $count,
                'part' => $part,
                'other' => false
            ];
        }
        if ($other > 0) {
            $out[] = [
                'label' => _('Other'),
                'count' => $other,
                'part' => '',
                'other' => true
            ];
        }

        return $out;
    }

    /**
     * The condition for the rows behind one part of a topN() graph.
     *
     * The graph filter is what ReportManagement::graphFilter() returns:
     * ['graph' => string, 'part' => string, 'other' => bool].
     *
     * @param string $column the expression the graph groups on, never input
     * @param array  $graph  the graph filter
     * @param array  $parts  the entries of the graph, needed only for the
     *                       fold: it is every value that has no entry
     *
     * @return array [SQL condition, binds]
     */
    protected static function partWhere($column, array $graph, array $parts = [])
    {
        // NOT IN drops NULL, so the blank value has its own test.
        $blank = "($column IS NULL OR $column = '')";
        if (!$graph['other']) {
            return '' === $graph['part']
                ? [$blank, []]
                : ["$column = :part", [':part' => $graph['part']]];
        }
        if (!in_array(true, array_column($parts, 'other'), true)) {
            return self::NO_ROWS;
        }
        $named = [];
        $blankIsNamed = false;
        foreach ($parts as $part) {
            if ($part['other']) {
                continue;
            }
            if ('' === $part['part']) {
                $blankIsNamed = true;
                continue;
            }
            $named[] = $part['part'];
        }
        $rest = '1 = 1';
        $binds = [];
        if ([] !== $named) {
            list($list, $binds) = self::_bindList('named', $named);
            $rest = "$column NOT IN ($list)";
        }

        return [
            $blankIsNamed ? "(NOT $blank AND $rest)" : "($blank OR $rest)",
            $binds
        ];
    }

    /**
     * The condition for the rows behind one day of a per-day graph.
     *
     * The bounds of the report stay as they are, and the day is a list of
     * daySlot() values beside them. Narrower bounds would give other rows: a
     * run would start in the middle, and a DATETIME from before the UTC
     * boundary would be read in the wrong zone (#4296).
     *
     * @param string             $column     the column the graph is drawn
     *                                       from, as daySlot() takes it
     * @param array              $graph      the graph filter
     * @param array              $rows       the rows of the graph's query
     * @param \DateTimeInterface $start      the lower bound as given
     * @param \DateTimeInterface $end        the upper bound as given
     * @param bool               $isDatetime as for dailySeries()
     *
     * @return array [SQL condition, binds]
     */
    protected static function dayWhere(
        $column,
        array $graph,
        array $rows,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $isDatetime = true
    ) {
        list($lo, $hi) = static::clamp($start, $end);
        $day = $graph['part'];
        $slots = [];
        // The graph has no point outside its dates.
        if (!$graph['other']
            && $day >= $lo->format('Y-m-d')
            && $day <= $hi->format('Y-m-d')
        ) {
            foreach ($rows as $row) {
                if (isset($row['d'])
                    && $day === self::_slotDay($row['d'], $isDatetime)
                ) {
                    $slots[] = (string)$row['d'];
                }
            }
        }
        if ([] === $slots) {
            return self::NO_ROWS;
        }
        list($list, $binds) = self::_bindList('slot', $slots);

        return [self::daySlot($column) . " IN ($list)", $binds];
    }

    /**
     * A placeholder for each value of a list.
     *
     * @param string   $name   the start of each placeholder
     * @param string[] $values the values, not []
     *
     * @return array [the placeholders for an IN (), binds]
     */
    private static function _bindList($name, array $values)
    {
        $binds = [];
        foreach (array_values($values) as $i => $value) {
            $binds[":$name$i"] = $value;
        }

        return [implode(', ', array_keys($binds)), $binds];
    }

    /**
     * The day a daySlot() value is on for the viewer.
     *
     * @param mixed $slot       the value
     * @param bool  $isDatetime as for dailySeries()
     *
     * @return string 'Y-m-d'
     */
    private static function _slotDay($slot, $isDatetime)
    {
        return self::toDisplayStored((string)$slot, $isDatetime)
            ->format('Y-m-d');
    }

    /**
     * The window, ordered and capped.
     *
     * Reversed rather than rejected when the bounds arrive the other way
     * round: somebody who passes the two dates backwards means the range
     * between them, and returning nothing looks exactly like "nothing
     * happened".
     *
     * @param \DateTimeInterface $start the lower bound as given
     * @param \DateTimeInterface $end   the upper bound as given
     *
     * Both come back in the display zone, whatever zone they arrived in, so
     * the day count below and dailySeries()' walk are in the viewer's days.
     * The instant is kept; only the zone it is read in changes.
     *
     * @return array [\DateTimeImmutable, \DateTimeImmutable]
     */
    protected static function clamp(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        $zone = self::displayTimeZone();
        $lo = (new \DateTimeImmutable('@' . $start->getTimestamp()))
            ->setTimezone($zone);
        $hi = (new \DateTimeImmutable('@' . $end->getTimestamp()))
            ->setTimezone($zone);
        if ($lo > $hi) {
            list($lo, $hi) = [$hi, $lo];
        }

        // Counted in whole days between the two dates, matching what the cap
        // is expressed in -- a window of "today 00:00 to today 23:59" is one
        // day, not zero.
        $span = (int)$lo->setTime(0, 0, 0)
            ->diff($hi->setTime(0, 0, 0))
            ->days + 1;
        if ($span > static::MAX_DAYS) {
            $lo = $hi->modify('-' . (static::MAX_DAYS - 1) . ' days')
                ->setTime(
                    (int)$lo->format('H'),
                    (int)$lo->format('i'),
                    (int)$lo->format('s')
                );
        }

        return [$lo, $hi];
    }

    /**
     * A window bound as the stored columns hold it.
     *
     * The columns are stamped in the storage zone, which is UTC once the
     * boundary is crossed, while clamp() hands back display-zone bounds.
     * Formatting a bound without moving it first compares a local wall
     * clock against UTC values, and BETWEEN then matches a shifted window.
     *
     * @param \DateTimeInterface $bound a window bound, in any zone
     *
     * @return string 'Y-m-d H:i:s' in the storage zone
     */
    protected static function storageBound(\DateTimeInterface $bound)
    {
        return (new \DateTimeImmutable('@' . $bound->getTimestamp()))
            ->setTimezone(self::storageTimeZone())
            ->format('Y-m-d H:i:s');
    }

    /**
     * The SQL for a stored time's 15-minute slot, for a per-day GROUP BY.
     *
     * A per-day query cannot group on DATE(): that is the day in the
     * storage zone, and the viewer's day starts at a different instant
     * (#1935). Converting in SQL is no better: CONVERT_TZ() with a zone
     * name needs the server's time-zone tables, which a default install
     * does not load, and a fixed offset is wrong across a DST change inside
     * the window. So the query groups on a slot, and dailySeries() moves
     * each slot to the display zone in PHP. Fifteen minutes because every
     * real zone offset is a multiple of it (India is +05:30, Nepal +05:45),
     * so no slot straddles a display-zone midnight.
     *
     * @param string $column a backquoted column, e.g. "`started`"
     *
     * @return string an expression giving 'Y-m-d H:i' at the slot start
     */
    protected static function daySlot($column)
    {
        return "CONCAT(DATE_FORMAT($column, '%Y-%m-%d %H:'),"
            . " LPAD(FLOOR(MINUTE($column) / 15) * 15, 2, '0'))";
    }
}
