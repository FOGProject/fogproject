<?php
/**
 * How many machines were imaged, and when.
 *
 * PHP version 7.4+
 *
 * @category ImagingStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

use FOG\Items\TaskType;
use FOG\Router\Route;

/**
 * How many machines were imaged, and when.
 *
 * ADR 0030 decisions 2 and 3. Counting an imaging run out of `taskLog` takes
 * three rules that are not obvious from the schema, and every one of them
 * fails SILENTLY -- the query still returns a number, and a wrong count is
 * indistinguishable from a right one by looking at it. They lived as a
 * comment inside DashboardPage::get30day(); this is the one place they live
 * now, and get30day() is a caller.
 *
 * WHY THE RULES EXIST. ADR 0022 decision 3 retired `imagingLog` and made
 * `taskLog` the record of what was imaged. imagingLog held one row per RUN;
 * taskLog holds one row per state TRANSITION. So:
 *
 *   fold to one row per task     a task that moved through three states
 *                                is otherwise counted as three images
 *   exclude the canceled state   TaskLog::recordState() writes logImageName
 *                                on every transition of an imaging task,
 *                                cancellation included, so a deploy that
 *                                was queued and then canceled without ever
 *                                starting carries an image name on its only
 *                                row. Counting it says a machine was imaged
 *                                when none was touched. A task canceled MID
 *                                image still has its In-Progress row and
 *                                still counts, which is the answer wanted
 *   attribute to MIN(createTime) a run that starts before midnight and
 *                                finishes after it writes rows on two days,
 *                                and would otherwise be counted on both
 *
 * `logImageName <> ''` is what makes a row an imaging one, rather than a
 * task type name -- a site can rename a task type, and several do.
 *
 * BOUNDS MUST BE ON FOG'S CLOCK. `taskLog.createTime` is stamped by
 * FOGController::save() through FOGBase::niceDate(), which uses the
 * configured FOG timezone. A bound built with PHP's own date() is offset by
 * however far apart the two are, and it does not error -- BETWEEN just
 * matches a shifted window and the answer is to a question nobody asked.
 * Run History was caught by exactly this in a lab five hours out, where a
 * task created seconds earlier did not appear in a window ending "now". Get
 * bounds from FOGBase::niceDate(), which is what every caller here does.
 *
 * The window is the only filter, so it is also the only bound -- see
 * MAX_DAYS. Schema step 379 indexes `taskLog.createTime` so finding the
 * range is a range scan rather than a scan of the whole table.
 *
 * @category ImagingStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImagingStats extends WindowedStats
{
    /*
     * MAX_DAYS and MAX_ROWS are WindowedStats'. Both were written here
     * first and moved when the second rollup needed the same two numbers
     * for the same two reasons.
     */

    /**
     * How many images the runs-by-image chart names.
     *
     * @var int
     */
    const TOP_N = 8;

    /**
     * readWindow() with the canceled-state bind this class' fold needs.
     *
     * Written once here rather than at each of the four call sites, where
     * one could drift from the others without anything noticing.
     *
     * @param string             $sql   one of the _*Sql() statements
     * @param \DateTimeInterface $start the lower bound as given
     * @param \DateTimeInterface $end   the upper bound as given
     * @param array              $extra more binds, for a statement that
     *                                  takes one (:imageID, :image)
     *
     * @return array
     */
    private static function _read(
        $sql,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $extra = []
    ) {
        return self::readWindow(
            $sql,
            $start,
            $end,
            array_merge([':canceled' => self::getCancelledState()], $extra)
        );
    }

    /**
     * The fold: one row per imaging RUN, out of a table of transitions.
     *
     * THE SINGLE DEFINITION OF "A RUN". Every panel on the imaging report
     * and the dashboard's own graph read through this, so a chart and the
     * grid beneath it cannot disagree about what they are counting. Two
     * near-identical folds is how that disagreement gets in: it is not a
     * conflict anyone sees, just a total that does not match the rows.
     *
     * All three rules from the class docblock are here and nowhere else:
     *
     *   GROUP BY `taskID`     the fold itself
     *   HAVING SUM(...) > 0   at least one non-canceled row, which is the
     *                         canceled rule stated over the RUN rather than
     *                         row by row. A deploy whose only rows are
     *                         cancellations drops out; one canceled part way
     *                         through keeps its In-Progress row and stays
     *   MIN(`createTime`)     the run's day is the day it started
     *
     * WHY `HAVING` AND NOT A `WHERE` ON THE STATE, which is the change from
     * the first cut of this class. Filtering canceled rows out before the
     * fold gets the same set of runs, but every aggregate is then computed
     * over a subset of the run's rows -- so `MAX(id)` is the last row that
     * was not a cancellation, and a grid built on it reports a canceled
     * deploy as still In-Progress. Stating the rule as a HAVING keeps the
     * run's whole history in the group and asks the question about the run.
     *
     * Kept as a method so a test can run the real statement rather than a
     * copy -- the same reason TaskManagement has _logQueryFrom(). A test
     * that cannot reach this can only pin that the rules were once written
     * down.
     *
     * @param bool $byImage Also take :imageID and :image, and keep only that
     *                      image's runs (the Images Overview). A run is the
     *                      image's by the id it recorded (schema 514, #2402),
     *                      so a renamed image keeps its runs. Only a run with
     *                      no id falls back to the name it recorded.
     *
     * @param string|null $hostWhere The host scope, a
     *                      fragment from Authorization::scopedObjectWhere()
     *                      on `taskLog`.`logHostID`. Null adds nothing. It is
     *                      SQL the scope code built, never user input.
     *
     * @param array|null $storage Keep the runs of one storage group
     *                      (['group' => id], the Storage Group Overview) or
     *                      one storage node (['node' => id], the Storage Node
     *                      Overview). A run is the group's or node's when ANY
     *                      of its rows names it, and that is stated in the
     *                      HAVING, over the whole run. A WHERE on the row would
     *                      keep only the rows that name it, and a run would
     *                      count on the day of its first row with a node
     *                      instead of its start: the queued rows carry no
     *                      node, which is set at check-in. A run from before
     *                      schema 516 whose task was gone has NULL ids and
     *                      matches nothing. Already checked by
     *                      runsPerDayByKind().
     *
     * @return string SQL taking :start, :end and :canceled (and :imageID and
     *                :image when $byImage, and :storageID when $storage).
     *                Columns: taskID, started, ended, lastID.
     */
    private static function _foldSql(
        $byImage = false,
        $hostWhere = null,
        $storage = null
    ) {
        return "SELECT `taskID`,
                       MIN(`createTime`) AS `started`,
                       MAX(`createTime`) AS `ended`,
                       MAX(`id`) AS `lastID`
                  FROM `taskLog`
                 WHERE `createTime` BETWEEN :start AND :end
                   AND `logImageName` <> ''"
                . ($byImage ? "
                   AND (`logImageID` = :imageID
                        OR (`logImageID` IS NULL AND `logImageName` = :image))" : "")
                // Applied whenever given, image or not: a scope passed in must
                // never be dropped silently.
                . (null !== $hostWhere ? "
                   AND (" . $hostWhere . ")" : "") . "
                 GROUP BY `taskID`
                HAVING SUM(`taskStateID` <> :canceled) > 0"
                . (null !== $storage ? "
                   AND SUM(`" . (array_key_exists('group', $storage)
                        ? 'logStorageGroupID' : 'logStorageNodeID')
                . "` = :storageID) > 0" : "");
    }

    /**
     * The runs of the Imaging Report: every image, and only the task log rows
     * the person may see (#3414). The rule is the one of the task log list.
     *
     * @return string SQL taking :start, :end and :canceled.
     */
    private static function _reportFoldSql()
    {
        return self::_foldSql(false, Route::visibleWhere('tasklog'));
    }

    /**
     * Runs per day, counted off the fold.
     *
     * @return string SQL taking :start, :end and :canceled.
     */
    private static function _runsPerDaySql()
    {
        return "SELECT " . self::daySlot('`started`') . " AS `d`, COUNT(*) AS `c`
                  FROM (" . self::_reportFoldSql() . ") AS `runs`
                 GROUP BY " . self::daySlot('`started`');
    }

    /**
     * The job kinds the per-type series reports, in stacking order.
     *
     * 'other' catches any type outside the three named ones, and a run whose
     * type cannot be resolved, so the kinds still add up to runsPerDay().
     */
    const KINDS = ['deploy', 'capture', 'multicast', 'other'];

    /**
     * Runs per day and job kind, counted off the fold.
     *
     * THE TYPE IS THE RUN'S OWN `logTaskTypeID` (schema 509), read off its
     * last row like the image name. Not logTaskTypeName: a site can rename a
     * task type (the class docblock), and a renamed "Deploy" must still count
     * as a deploy. Not a join to `tasks`: the task row is deleted with its
     * host (Route::deletemass('host') cascades to `tasks`). Step 509
     * backfilled what history could still be resolved; a run it could not
     * resolve is NULL here and counts as 'other'.
     *
     * The kind is computed in a derived table before the per-day GROUP BY, so
     * the outer query groups on two plain columns.
     *
     * @param bool        $byImage   Keep one image's runs; see _foldSql().
     * @param string|null $hostWhere The host scope; see _foldSql().
     * @param array|null  $storage   One storage group's or node's runs; see
     *                               _foldSql().
     *
     * @return string SQL taking :start, :end and :canceled (and :imageID and
     *                :image when $byImage, and :storageID when $storage).
     */
    private static function _runsPerDayByKindSql(
        $byImage = false,
        $hostWhere = null,
        $storage = null
    ) {
        return "SELECT " . self::daySlot('`started`') . " AS `d`,
                       `kind` AS `k`, COUNT(*) AS `c`
                  FROM (" . self::_kindedRunsSql($byImage, $hostWhere, $storage) . ") AS `kinds`
                 GROUP BY " . self::daySlot('`started`') . ", `kind`";
    }

    /**
     * One row per run with its kind: the derived table under the per-kind
     * statements. Split out of _runsPerDayByKindSql() so the Images Overview's
     * last-run query counts a kind exactly as the chart does.
     *
     * @param bool        $byImage   Keep one image's runs; see _foldSql().
     * @param string|null $hostWhere The host scope; see _foldSql().
     * @param array|null  $storage   One storage group's or node's runs; see
     *                               _foldSql().
     *
     * @return string SQL taking :start, :end and :canceled (and :imageID and
     *                :image when $byImage, and :storageID when $storage).
     *                Columns: started, kind.
     */
    private static function _kindedRunsSql(
        $byImage = false,
        $hostWhere = null,
        $storage = null
    ) {
        // Integers, inlined rather than bound: they are type ids, and
        // binding a list needs one placeholder per member.
        $capture = implode(',', TaskType::captureIDs());
        $multicast = implode(',', TaskType::multicastIDs());
        // deployIDs() includes the multicast types. The CASE tests multicast
        // first, so a multicast run never reaches the deploy branch.
        $deploy = implode(',', TaskType::deployIDs());
        $typeID = "`l`.`logTaskTypeID`";

        return "SELECT `runs`.`started` AS `started`,
                           CASE
                             WHEN $typeID IN ($capture) THEN 'capture'
                             WHEN $typeID IN ($multicast) THEN 'multicast'
                             WHEN $typeID IN ($deploy) THEN 'deploy'
                             ELSE 'other'
                           END AS `kind`
                      FROM (" . self::_foldSql($byImage, $hostWhere, $storage) . ") AS `runs`
                      JOIN `taskLog` AS `l` ON `l`.`id` = `runs`.`lastID`";
    }

    /**
     * The newest run of each kind, one image's.
     *
     * @param string|null $hostWhere The host scope; see _foldSql().
     *
     * @return string SQL taking :start, :end, :canceled, :imageID and :image.
     *                Columns: kind, last.
     */
    private static function _lastRunByKindSql($hostWhere = null)
    {
        return "SELECT `kind` AS `k`, MAX(`started`) AS `last`
                  FROM (" . self::_kindedRunsSql(true, $hostWhere) . ") AS `kinds`
                 GROUP BY `kind`";
    }

    /**
     * Runs per image, counted off the fold.
     *
     * The image name comes from the run's LAST row rather than from the
     * group, because `logImageName` is not in the GROUP BY -- and a task
     * cannot change image mid-run, so the last row's name is the run's.
     * Selecting it bare would be an aggregate-free non-grouped column,
     * which MySQL 5.7+ and MariaDB with ONLY_FULL_GROUP_BY reject and
     * older servers silently answer with an arbitrary row.
     *
     * @return string SQL taking :start, :end and :canceled.
     */
    private static function _runsByImageSql()
    {
        return "SELECT `l`.`logImageName` AS `image`, COUNT(*) AS `c`
                  FROM (" . self::_reportFoldSql() . ") AS `runs`
                  JOIN `taskLog` AS `l` ON `l`.`id` = `runs`.`lastID`
                 GROUP BY `l`.`logImageName`
                 ORDER BY `c` DESC, `image` ASC";
    }

    /**
     * The runs themselves, newest first, for the grid under the charts.
     *
     * Every identifying column is taken from the run's last row, which is
     * the row taskLog denormalized the identity onto (schema 341/373). That
     * is what lets a run still name its host and image after both have been
     * deleted -- the same property tests/tasklog-report-retention.test.php
     * pins for the task log pane.
     *
     * BOUNDED IN THE QUERY, not in PHP. A slice after the fetch still
     * materializes every row a wide window matched -- which on a fleet with
     * years of taskLog is the "grid All -> blank 500" this codebase has
     * already fixed once, arriving through a report instead of a grid.
     *
     * MAX_ROWS + 1, so that "there were more" is answerable without a second
     * COUNT query over the same fold. The extra row is dropped by the
     * callers, which is what makes `truncated` mean it.
     *
     * @param string $where the condition of _graphWhere(), or ''. It is
     *                      outside the fold, so it asks about whole runs.
     *
     * @return string SQL taking :start, :end and :canceled, and the binds of
     *                $where.
     */
    private static function _runsSql($where = '')
    {
        return "SELECT `runs`.`taskID` AS `taskID`,
                       `runs`.`started` AS `started`,
                       `runs`.`ended` AS `ended`,
                       `l`.`logHostID` AS `hostID`,
                       `l`.`logHostName` AS `hostName`,
                       `l`.`logMAC` AS `mac`,
                       `l`.`logImageName` AS `imageName`,
                       `l`.`logTaskTypeName` AS `taskTypeName`,
                       `l`.`taskStateID` AS `stateID`,
                       `l`.`createdBy` AS `createdBy`
                  FROM (" . self::_reportFoldSql() . ") AS `runs`
                  JOIN `taskLog` AS `l` ON `l`.`id` = `runs`.`lastID`"
                . ('' === $where ? '' : " WHERE ($where)") . "
                 ORDER BY `runs`.`started` DESC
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
            case 'imaging-by-image':
                return self::partWhere(
                    '`l`.`logImageName`',
                    $graph,
                    $graph['other'] ? self::runsByImage($start, $end) : []
                );
            case 'imaging-per-day':
                return self::dayWhere(
                    '`runs`.`started`',
                    $graph,
                    self::_read(self::_runsPerDaySql(), $start, $end),
                    $start,
                    $end,
                    // A TIMESTAMP, as in runsPerDay().
                    false
                );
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

        return self::_read(self::_runsSql($where), $start, $end, $binds);
    }

    /**
     * Imaging runs per day across a window, with no gaps.
     *
     * ZERO FILLED, which is part of the contract rather than a courtesy to
     * one caller. A day on which nothing was imaged produces no row, and a
     * series with a missing day is drawn by every chart library as a line
     * straight across it -- so an idle week reads as steady activity. The
     * series returned here always has one entry per day in the window, in
     * order, so a quiet day is a point at zero.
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
        $rows = self::_read(self::_runsPerDaySql(), $start, $end);

        // taskLog.createTime is a TIMESTAMP, so it is UTC for every row.
        return self::dailySeries($rows, $start, $end, 'd', 'c', false);
    }

    /**
     * Imaging runs per day, split by job kind, with no gaps.
     *
     * Zero filled per kind, for the same reason as runsPerDay(). Each kind is
     * a full series over the same days, so a stacked chart can draw them
     * index for index, and the kinds of one day add up to that day's
     * runsPerDay() count.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @param string|null $imageName Only this image's runs (the Images
     *                               Overview). Null counts every image, as
     *                               the dashboard does. A run with no image
     *                               id matches by the name it recorded.
     * @param int|null    $imageID   The image's id; matches a run by the id
     *                               it recorded. Required with $imageName
     *                               and null without it, so the two are
     *                               given together.
     * @param string|null $hostWhere The host scope,
     *                               Authorization::scopedObjectWhere('host',
     *                               '`taskLog`.`logHostID`'). Null is no scope.
     * @param array|null  $storage   Only one storage group's runs
     *                               (['group' => id], the Storage Group
     *                               Overview) or one storage node's
     *                               (['node' => id], the Storage Node
     *                               Overview). A run is theirs when any of its
     *                               rows names it; see _foldSql(). Null is
     *                               every run.
     *
     * @return array kind => ordered list of ['date' => 'Y-m-d',
     *               'count' => int], one entry per kind in KINDS order.
     *
     * @throws \InvalidArgumentException when an image name has no image id,
     *                                   or $storage is not exactly one of the
     *                                   keys 'group' and 'node'
     */
    public static function runsPerDayByKind(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $imageName = null,
        $imageID = null,
        $hostWhere = null,
        $storage = null
    ) {
        $byImage = null !== $imageName;
        // A default id of 0 would match no id-recorded run and return a
        // short series with no error.
        if ($byImage && null === $imageID) {
            throw new \InvalidArgumentException(
                'runsPerDayByKind() takes an image id with an image name'
            );
        }
        $binds = $byImage
            ? [':imageID' => (int)$imageID, ':image' => (string)$imageName]
            : [];
        if (null !== $storage) {
            // One of the two, never both: no page needs the AND, and the
            // statement takes one id.
            $keys = array_keys($storage);
            if (1 !== count($keys)
                || !in_array($keys[0], ['group', 'node'], true)
            ) {
                throw new \InvalidArgumentException(
                    "runsPerDayByKind() takes a storage filter of exactly one "
                    . "of 'group' and 'node'"
                );
            }
            // A null, non-numeric or non-positive id would filter on nothing
            // real, so it is refused like the other bad shapes.
            $id = $storage[$keys[0]];
            if (!is_numeric($id) || (int)$id < 1) {
                throw new \InvalidArgumentException(
                    "runsPerDayByKind() takes a positive id for the storage "
                    . "filter '" . $keys[0] . "'"
                );
            }
            $binds[':storageID'] = (int)$id;
        }
        $rows = self::_read(
            self::_runsPerDayByKindSql($byImage, $hostWhere, $storage),
            $start,
            $end,
            $binds
        );

        $byKind = array_fill_keys(self::KINDS, []);
        foreach ($rows as $row) {
            $kind = (string)($row['k'] ?? '');
            $byKind[isset($byKind[$kind]) ? $kind : 'other'][] = $row;
        }
        $out = [];
        foreach ($byKind as $kind => $kindRows) {
            // taskLog.createTime is a TIMESTAMP, as in runsPerDay().
            $out[$kind] = self::dailySeries(
                $kindRows,
                $start,
                $end,
                'd',
                'c',
                false
            );
        }

        return $out;
    }

    /**
     * When one image was last captured and last deployed, inside a window.
     *
     * The newest run's START of each kind, off the same fold and kind rule
     * as runsPerDayByKind(). Multicast is a deploy here, as it is for
     * TaskType::deployIDs() and the image's own last-deploy stamp.
     *
     * @param string             $imageName The image's name.
     * @param int                $imageID   The image's id, as in
     *                                      runsPerDayByKind(). Required.
     * @param \DateTimeInterface $start     Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end       Inclusive upper bound, FOG's clock.
     * @param string|null        $hostWhere The host scope, as in
     *                                      runsPerDayByKind(). Null is none.
     *
     * @return array ['capture' => string|null, 'deploy' => string|null], the
     *               taskLog timestamp, or null when no run is in the window.
     */
    public static function lastRunsOfImage(
        $imageName,
        $imageID,
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        $hostWhere = null
    ) {
        $rows = self::_read(
            self::_lastRunByKindSql($hostWhere),
            $start,
            $end,
            [':imageID' => (int)$imageID, ':image' => (string)$imageName]
        );
        $last = ['capture' => null, 'deploy' => null];
        foreach ($rows as $row) {
            $kind = (string)($row['k'] ?? '');
            // A multicast run is a deploy; the later of the two wins.
            $kind = 'multicast' === $kind ? 'deploy' : $kind;
            if (!array_key_exists($kind, $last) || empty($row['last'])) {
                continue;
            }
            if (null === $last[$kind] || (string)$row['last'] > $last[$kind]) {
                $last[$kind] = (string)$row['last'];
            }
        }

        return $last;
    }

    /**
     * Runs grouped by image, biggest first.
     *
     * Past TOP_N images, the rest are folded into one "Other" entry rather
     * than dropped, so the slices still add up to the total on the tile above.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it.
     */
    public static function runsByImage(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::topN(
            self::_read(self::_runsByImageSql(), $start, $end),
            'image',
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
     * The headline numbers, off the same fold the charts use.
     *
     * Derived from runs() rather than asked of the database separately, so
     * a tile cannot disagree with the grid under it -- which is the failure
     * this class exists to prevent, one level up. The row cap is the only
     * thing that could make them differ, and `truncated` says when it has.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   Inclusive upper bound, FOG's clock.
     * @param array              $graph the graph filter of the table, or [].
     *                                  Only `truncated` depends on it.
     *
     * @return array runs, hosts, images, truncated
     */
    public static function totals(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        $rows = self::_rows($start, $end);
        $shown = [] === $graph ? $rows : self::_rows($start, $end, $graph);
        $capped = array_slice($rows, 0, self::MAX_ROWS);

        $hosts = [];
        $images = [];
        foreach ($capped as $row) {
            // Keyed on the id where there is one and the name otherwise, so
            // a run whose host has since been deleted still counts as a
            // machine rather than collapsing every deleted host into one.
            // An unregistered run has neither id nor name, so it is keyed on
            // its MAC; without that every unregistered machine is one. Only
            // then: a pending host imaged before and after approval keeps
            // one key, and is one machine.
            $hostID = (int)($row['hostID'] ?? 0);
            $hostName = (string)($row['hostName'] ?? '');
            $key = (0 === $hostID && '' === $hostName)
                ? 'mac/' . (string)($row['mac'] ?? '')
                : $hostID . '/' . $hostName;
            $hosts[$key] = true;
            $images[(string)($row['imageName'] ?? '')] = true;
        }

        return [
            'runs' => count($capped),
            'hosts' => count($hosts),
            'images' => count($images),
            'truncated' => count($shown) > self::MAX_ROWS
        ];
    }
}
