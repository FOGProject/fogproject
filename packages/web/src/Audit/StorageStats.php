<?php
/**
 * How much the image estate weighs, and where it is meant to live.
 *
 * PHP version 7.4+
 *
 * @category StorageStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Audit;

/**
 * How much the image estate weighs, and where it is meant to live.
 *
 * ADR 0030's storage subject. Image Management shows one image's size on
 * one line; nothing has ever added them up, so "what is this actually
 * costing us in disk", "which images are we replicating that nobody has
 * deployed in a year" and "what is the biggest thing we keep on every
 * node" were questions you answered with a spreadsheet.
 *
 * `imageServerSize` IS THE MASTER NODE'S BYTES, and this report says so on
 * the page. FOG stores one size per image -- what it measured on the node
 * it was captured to -- and replication copies that to every other member
 * of the group. So the group totals here are what the group is SUPPOSED to
 * hold, not what any node currently does. Reporting them as actual usage
 * would need a live call to every node, which is the dashboard's job and
 * not a report's; reporting them without saying which they are would be a
 * number that is wrong in a way nobody could see.
 *
 * AN IMAGE IN TWO GROUPS COUNTS IN BOTH, deliberately. The bytes really are
 * on both sets of nodes, so a per-group total that divided them would
 * understate every group. It does mean the group totals sum to more than
 * the estate total, which is why the estate total is its own query rather
 * than the sum of the chart.
 *
 * AN EDITION OF A WIM FILE IS NOT AN IMAGE HERE (#3571). It has no files and
 * no storage group: its owner holds the one copy, and the owner is counted.
 *
 * THE WINDOW IS AS-OF, matching Fleet and Hardware. Size is a state. The
 * range selects images ADDED inside it, which is the growth half.
 *
 * NO NODE CREDENTIALS ARE SELECTED HERE. `nfsGroupMembers` carries
 * `ngmUser`, `ngmPass` and `ngmKey` in the same row as the node name, and
 * a rollup that took SELECT * would put them one JSON response away from a
 * report grid. Every column is named.
 *
 * @category StorageStats
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class StorageStats extends WindowedStats
{
    /**
     * How many images the largest-images chart shows.
     *
     * @var int
     */
    const TOP_IMAGES = 10;

    /**
     * The image states that a tile counts and that filter the rows.
     *
     * @return array key of totals() => SQL condition
     */
    private static function _conditions()
    {
        $never = self::noDateSql('`imageLastDeploy`');

        return [
            'stale' => "$never
                           OR `imageLastDeploy` < :staleBefore"
        ];
    }

    /**
     * Bytes the group is meant to hold, per storage group.
     *
     * @return string SQL taking no window.
     */
    private static function _sizeByGroupSql()
    {
        // NULLIF: a deleted group and a group with no name are one blank part.
        return "SELECT NULLIF(`nfsGroups`.`ngName`, '') AS `label`,
                       SUM(`images`.`imageServerSize`) AS `c`
                  FROM `imageGroupAssoc`
                  LEFT OUTER JOIN `images`
                         ON `images`.`imageID` = `imageGroupAssoc`.`igaImageID`
                  LEFT OUTER JOIN `nfsGroups`
                         ON `nfsGroups`.`ngID`
                            = `imageGroupAssoc`.`igaStorageGroupID`
                 GROUP BY `label`
                 ORDER BY `c` DESC, `label` ASC";
    }

    /**
     * The largest images.
     *
     * @return string SQL taking no window.
     */
    private static function _largestSql()
    {
        return "SELECT `imageName` AS `label`,
                       `imageServerSize` AS `c`
                  FROM `images`
                 WHERE `imageWimSourceID` IS NULL
                 ORDER BY `imageServerSize` DESC
                 LIMIT " . self::TOP_IMAGES;
    }

    /**
     * Images added per day across the window.
     *
     * @return string SQL taking :start and :end.
     */
    private static function _addedPerDaySql()
    {
        return "SELECT " . self::daySlot('`imageDateTime`') . " AS `d`, COUNT(*) AS `c`
                  FROM `images`
                 WHERE `imageDateTime` BETWEEN :start AND :end
                   AND `imageWimSourceID` IS NULL
                 GROUP BY " . self::daySlot('`imageDateTime`');
    }

    /**
     * The headline counts, in one pass over `images`.
     *
     * `stale` counts images that have never been deployed OR were last
     * deployed before the window opened -- the two together, because the
     * question the tile answers is "what are we keeping for nothing" and a
     * never-deployed image is the strongest case of it. The grid shows
     * which is which.
     *
     * IT NEEDS THE START DATE TWICE, so the second use gets its own name.
     * A named placeholder cannot be repeated in one statement under native
     * prepares and the failure is silent -- see FleetStats::_ageBucketSql()
     * and the gate in tests/lib/report-wiring.php. `_read()` binds
     * it, from the CLAMPED start, so the two can never drift apart.
     *
     * @return string SQL taking :start, :end and :staleBefore.
     */
    private static function _totalsSql()
    {
        $never = self::noDateSql('`imageLastDeploy`');
        $is = self::_conditions();

        return "SELECT COUNT(*) AS `images`,
                       COALESCE(SUM(`imageServerSize`), 0) AS `bytes`,
                       SUM(`imageReplicate` = 0) AS `notReplicated`,
                       SUM($never) AS `neverDeployed`,
                       SUM({$is['stale']}) AS `stale`,
                       SUM(`imageDateTime` BETWEEN :start AND :end) AS `added`
                  FROM `images`
                 WHERE `imageWimSourceID` IS NULL";
    }

    /**
     * How many storage groups and nodes there are.
     *
     * Two counts over two tables, so a subquery rather than a join: a join
     * would multiply groups by their members and count each group once per
     * node. Named columns only -- see the class docblock.
     *
     * @return string SQL taking no window.
     */
    private static function _estateSql()
    {
        return "SELECT (SELECT COUNT(*) FROM `nfsGroups`) AS `groups`,
                       (SELECT COUNT(*) FROM `nfsGroupMembers`) AS `nodes`,
                       (SELECT COUNT(*) FROM `nfsGroupMembers`
                         WHERE `ngmIsEnabled` = '1') AS `enabledNodes`";
    }

    /**
     * The images themselves, largest first.
     *
     * @param string $filter a key of _conditions(), or '' for every image
     * @param string $where  the condition of _graphWhere(), which wins, or ''
     *
     * @return string SQL taking no window, or the binds of its condition.
     */
    private static function _imagesSql($filter = '', $where = '')
    {
        $is = '' === $where ? (self::_conditions()[$filter] ?? '') : $where;

        return "SELECT `images`.`imageID` AS `imageID`,
                       `images`.`imageName` AS `imageName`,
                       `images`.`imageServerSize` AS `bytes`,
                       `images`.`imageDateTime` AS `created`,
                       `images`.`imageLastDeploy` AS `lastDeploy`,
                       `images`.`imageReplicate` AS `replicate`,
                       `images`.`imageEnabled` AS `enabled`,
                       COUNT(`imageGroupAssoc`.`igaID`) AS `groups`
                  FROM `images`
                  LEFT OUTER JOIN `imageGroupAssoc`
                         ON `imageGroupAssoc`.`igaImageID` = `images`.`imageID`
                 WHERE `images`.`imageWimSourceID` IS NULL"
                . ('' === $is ? '' : " AND ($is)") . "
                 GROUP BY `images`.`imageID`
                 ORDER BY `images`.`imageServerSize` DESC
                 LIMIT " . (self::MAX_ROWS + 1);
    }

    /**
     * The condition for the images behind a part of a graph.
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
        switch ($graph['graph']) {
            case 'storage-group':
                list($name, $binds) = self::partWhere(
                    '`g`.`ngName`',
                    $graph,
                    $graph['other'] ? self::sizeByGroup($start, $end) : []
                );
                // EXISTS, so an image in two folded groups is one row. An
                // image in no group matches nothing: it is not in the graph.
                return [
                    "EXISTS (SELECT 1 FROM `imageGroupAssoc` AS `a`
                              LEFT OUTER JOIN `nfsGroups` AS `g`
                                     ON `g`.`ngID` = `a`.`igaStorageGroupID`
                              WHERE `a`.`igaImageID` = `images`.`imageID`
                                AND $name)",
                    $binds
                ];
            case 'storage-largest':
                return self::partWhere('`images`.`imageName`', $graph);
            case 'storage-added':
                list($day, $binds) = self::dayWhere(
                    '`images`.`imageDateTime`',
                    $graph,
                    self::readWindow(self::_addedPerDaySql(), $start, $end),
                    $start,
                    $end,
                    // A TIMESTAMP, as in addedPerDay().
                    false
                );
                return [
                    "`images`.`imageDateTime` BETWEEN :start AND :end AND $day",
                    $binds
                ];
        }

        return self::NO_ROWS;
    }

    /**
     * The images of a request, and one more when the limit cuts them.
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
            self::_imagesSql($filter, $where),
            $start,
            $end,
            $binds
        );
    }

    /**
     * Runs a statement that can hold a condition of _conditions() or of
     * _graphWhere().
     *
     * Clamped here rather than left to readWindow(), so that :staleBefore
     * carries exactly the start readWindow() will bind and not the one the
     * caller asked for. A window wider than MAX_DAYS is moved forward, and
     * a stale cutoff still sitting on the original start would count a
     * year of images as fresh with nothing to show for it.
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
            $binds + [':staleBefore' => self::storageBound($lo)]
        );
    }

    /**
     * Bytes per storage group, biggest first.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it.
     */
    public static function sizeByGroup(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        $rows = self::readWindow(self::_sizeByGroupSql(), $start, $end);

        // An association pointing at a group that has since been deleted
        // leaves a NULL name. The bytes are still allocated somewhere, so
        // the row is kept and named rather than dropped.
        return self::topN($rows, 'label', 'c', self::TOP_IMAGES, _('Unassigned'));
    }

    /**
     * The largest images.
     *
     * @param \DateTimeInterface $start Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     *
     * @return array Ordered list, as topN() returns it. The query has the
     *               limit, so there is no fold.
     */
    public static function largest(
        \DateTimeInterface $start,
        \DateTimeInterface $end
    ) {
        return self::topN(
            self::readWindow(self::_largestSql(), $start, $end),
            'label',
            'c',
            self::TOP_IMAGES
        );
    }

    /**
     * Images added per day, zero filled.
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
        // images.imageDateTime is a TIMESTAMP, so it is UTC for every row.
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
     * The images themselves, largest first.
     *
     * @param \DateTimeInterface $start  Inclusive lower bound, FOG's clock.
     * @param \DateTimeInterface $end    The as-of date, FOG's clock.
     * @param string             $filter 'stale' for the images that totals()
     *                                   counts under that key
     * @param array              $graph  the graph filter, or []
     *
     * @return array Rows, capped at MAX_ROWS.
     */
    public static function images(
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
     * @param \DateTimeInterface $end   The as-of date, FOG's clock.
     * @param array              $graph the graph filter of the table, or [].
     *                                  Only `truncated` depends on it.
     *
     * @return array images, bytes, notReplicated, neverDeployed, stale,
     *               added, groups, nodes, enabledNodes, truncated
     */
    public static function totals(
        \DateTimeInterface $start,
        \DateTimeInterface $end,
        array $graph = []
    ) {
        $rows = self::_read(self::_totalsSql(), $start, $end);
        $row = (array)($rows[0] ?? []);

        $estate = self::readWindow(self::_estateSql(), $start, $end);
        $row += (array)($estate[0] ?? []);

        $out = [];
        foreach (['images', 'bytes', 'notReplicated', 'neverDeployed',
            'stale', 'added', 'groups', 'nodes', 'enabledNodes'] as $k
        ) {
            $out[$k] = (int)($row[$k] ?? 0);
        }
        // images() is capped at MAX_ROWS while `images` here is a true
        // count off the database, so the grid can be short of the tiles.
        // Said out loud for the same reason the imaging report says it.
        $shown = [] === $graph
            ? $out['images']
            : count(self::_rows($start, $end, '', $graph));
        $out['truncated'] = $shown > self::MAX_ROWS;

        return $out;
    }
}
