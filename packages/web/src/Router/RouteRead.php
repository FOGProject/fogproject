<?php
/**
 * The read core of the API: lists, single entities, ids, names and counts.
 *
 * Split out of Route (ADR 0066). Every method takes the ReadScope of the
 * read, returns the data, and throws on a failure. Nothing here writes
 * Route::$data or prints. Route's facades do both.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Base\FOGController;
use FOG\Base\FOGCore;
use FOG\Base\FOGManagerController;
use FOG\Boot\SecureBootState;
use FOG\Items\HardwareModelRule;
use FOG\Items\History;
use FOG\Items\Host;
use FOG\Items\Inventory;
use FOG\Items\MACAddress;
use FOG\Items\SnapinJob;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\UserTracking;
use FOG\Webhook\EntityEvents;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Net\Ping;
use FOG\Util\CaptureFacts;
use FOG\Util\FOGCron;
use FOG\Util\ImagingEngine;
use FOG\Util\StoredSecret;
use FOG\Util\WimEdition;

/**
 * The read core of the API: lists, single entities, ids, names and counts.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteRead extends FOGBase
{
    /**
     * The related ids a dispatched read may report, or the input (#2725).
     *
     * A relation to a site-scoped node (host, group, user, user group,
     * task) keeps only the ids in the caller's scope. A relation to any
     * other node, an in-process read other than listemGrid()'s, a '*'
     * holder and an install with no sites are unchanged.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $node The related node's class.
     * @param array  $ids  The related ids.
     *
     * @return array
     */
    private static function _narrowRelatedIDs(ReadScope $scope, $node, array $ids)
    {
        if (!$scope->isNarrow() || !SiteScope::isScopedNode($node)) {
            return $ids;
        }
        return RouteEntityWrite::_visibleMembers($node, $ids);
    }
    /**
     * Narrows the member count of each row of a dispatched group list.
     *
     * The count is a SQL COUNT over every member, so the rows are corrected
     * after the query, with one query for the page (#2725). The single
     * read's `hostcount` needs no such step: Group::getHostCount() counts
     * through Route::getCount(), whose host list already carries the
     * caller's host scope.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $data The list payload from complex().
     *
     * @return array
     */
    private static function _narrowGroupListCounts(ReadScope $scope, $data)
    {
        if (!$scope->isNarrow()
            || !isset($data['data'])
            || !is_array($data['data'])
        ) {
            return $data;
        }
        $scopeWhere = Authorization::scopedObjectWhere('host', '`gmHostID`');
        if (null === $scopeWhere) {
            return $data;
        }
        $ids = [];
        foreach ($data['data'] as $row) {
            if (is_array($row) && isset($row['id']) && (int)$row['id'] > 0) {
                $ids[(int)$row['id']] = (int)$row['id'];
            }
        }
        $counts = [];
        if (count($ids) > 0) {
            foreach (self::_rawRows(
                'SELECT `gmGroupID`,COUNT(`gmHostID`) AS `n`'
                . ' FROM `groupMembers` WHERE `gmGroupID` IN ('
                . implode(',', $ids) . ') AND ' . $scopeWhere
                . ' GROUP BY `gmGroupID`'
            ) as $r) {
                $counts[(int)$r['gmGroupID']] = (int)$r['n'];
            }
        }
        foreach ($data['data'] as $i => $row) {
            if (!is_array($row) || !array_key_exists('members', $row)) {
                continue;
            }
            $data['data'][$i]['members'] = $counts[(int)($row['id'] ?? 0)] ?? 0;
        }
        return $data;
    }
    /**
     * The WHERE items a list runs with, after validation and defaulting.
     *
     * Three steps, and the third is the one with teeth. handleWhereItems()
     * validates and normalizes whatever the caller passed; snapintask's
     * jobID is narrowed to positive integers (an invalid job filter must
     * return nothing, not everything); and only then, if the caller named no
     * filter at all, the request body is consulted.
     *
     * That last step is deliberately NOT under $inputoverride, which the
     * docblock defines as "override php://input to blank" -- and
     * getsearchbody() reads php://input and turns any class field it finds
     * there into a WHERE. The parse_str() branch in _listPageVars() was the
     * only thing the flag suppressed, so every internal Route::getList()
     * call was still silently filtered by the body of whatever request it
     * happened to run inside.
     *
     * That is not a tidiness point. Plugin::activationBlockers() lists
     * `plugin` this way to decide whether a plugin may be switched on, so
     * POST /plugin/{id}/install with an unrelated body -- {"name":"ldap"} --
     * listed one row, found the target was not in it, reported no blockers
     * and installed a plugin this server refuses to run. Any gate built on a
     * getList() is defeatable the same way.
     *
     * @param string $class         The class being listed.
     * @param mixed  $whereItems    What the caller asked to filter on.
     * @param bool   $inputoverride Whether php://input is to be ignored.
     *
     * @return mixed The where items to build the query from.
     */
    private static function _listWhereItems($class, $whereItems, $inputoverride)
    {
        $whereItems = RouteQuery::handleWhereItems($whereItems, $class);
        if ('snapintask' === strtolower($class)
            && isset($whereItems['jobID'])
        ) {
            $jobIDs = self::positiveIntIds($whereItems['jobID']);
            if (count($jobIDs) > 0) {
                $whereItems['jobID'] = $jobIDs;
            } else {
                // Force an empty result set for invalid job filters.
                $whereItems['jobID'] = [-1];
            }
        }
        if (!$inputoverride && count($whereItems ?: []) < 1) {
            $whereItems = RouteListing::getsearchbody($class);
        }
        // The route's own read has now taken the request's filter. A filter
        // still captured is the one a path filter outranked: drop it, so no
        // later pass can read it without the key checks.
        if (!$inputoverride) {
            RouteQuery::takeRequestFilter();
        }
        return $whereItems;
    }
    /**
     * The stored columns of a class, for a v2 list.
     *
     * No grid extras and no markup. The secrets are still in the row:
     * V2Entity::rows() strips them.
     *
     * @param array $classVars The class's reflected variables.
     * @param array $unread    The fields that the list does not read.
     *
     * @return array
     */
    private static function _modelColumns(array $classVars, array $unread = [])
    {
        $columns = [];
        foreach ($classVars['databaseFields'] as $key => $column) {
            if (in_array($key, $unread, true)) {
                continue;
            }
            $columns[] = ['db' => $column, 'dt' => $key];
        }

        return $columns;
    }
    /**
     * The DataTables column table for one list, with its two secret gates.
     *
     * Four steps, in an order that is load bearing and is written down in
     * docs/route-listem-access-control-map.md §2:
     *
     *   1. arrayRemove() drops user's password/token and the host secret set.
     *      A hard-coded switch, deliberately NOT read from
     *      sensitiveFieldMap() -- a second list that has to agree with the
     *      first.
     *   2. API_REMOVE_COLUMNS, by reference, so a plugin can re-add a column
     *      step 1 removed.
     *   3. _gridColumns() builds the table, then CUSTOMIZE_DT_COLUMNS, also
     *      by reference, so a plugin can append a column reading any db
     *      field.
     *   4. Every column whose `dt` is an unfilterable field is marked
     *      `nosearch`. AFTER the hook on purpose, so a column a plugin adds
     *      for its own declared secret is covered too.
     *
     * Step 4 is marked unsearchable rather than dropped, because these
     * columns are load bearing for callers that are not the API. listem() is
     * shared with the web tier: product_keys.report.php calls listem('host')
     * and has nothing to report without productKey. Removing the column
     * would break the report to close a search; stripSensitive() at the
     * emitter is what keeps it off the wire.
     *
     * Searching is the part with no legitimate use. The value never comes
     * back, so a match can only ever be read as an answer about a value the
     * caller is not allowed to see -- and DataTables filters are substring
     * LIKEs, so the answer is repeatable one character at a time.
     * host.sec_tok and user.token are stored in plaintext and matched
     * exactly at authentication, which is what makes this worth closing
     * rather than noting.
     *
     * $classname and $classman are by reference because CUSTOMIZE_DT_COLUMNS
     * receives both that way and listem() keeps using them afterward --
     * $classname reaches _applySiteScope() and the payload's `_lang` stamp.
     * A hook that rewrites either has always been able to redirect those,
     * and moving the fire behind a name must not quietly take that away.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname  The lowercased class being listed. By ref.
     * @param object $classman   The manager. By ref.
     * @param array  $tmpcolumns The manager's columns. Consumed here.
     * @param mixed  $tableID    Out. The database column holding the primary
     *                           key; see _gridColumns().
     *
     * @return array The column definitions.
     */
    private static function _listColumns(
        ReadScope $scope,
        &$classname,
        &$classman,
        $tmpcolumns,
        &$tableID,
        array $assetColumns = []
    ) {
        /**
         * Any custom fields that we need removed
         */
        switch ($classname) {
            case 'user':
                self::arrayRemove(
                    [
                        'password',
                        'token'
                    ],
                    $tmpcolumns
                );
                break;
            case 'host':
                self::arrayRemove(
                    [
                        'sec_tok',
                        'sec_time',
                        'sec_vouched',
                        'pub_key',
                        'ADUser',
                        'ADPass',
                        'ADPassLegacy',
                        'ADOU',
                        'ADDomain',
                        'useAD',
                        'token'
                    ],
                    $tmpcolumns
                );
                break;
        }
        self::$HookManager->processEvent(
            'API_REMOVE_COLUMNS',
            ['tmpcolumns' => &$tmpcolumns]
        );

        // The column table itself: see _gridColumns(). $tableID comes
        // back by reference because a class need not have an id column.
        $columns = self::_gridColumns($scope, $classname, $tmpcolumns, $tableID);
        $columns = array_merge($columns, $assetColumns);
        self::$HookManager->processEvent(
            'CUSTOMIZE_DT_COLUMNS',
            [
                'columns' => &$columns,
                'classman' => &$classman,
                'classname' => &$classname
            ]
        );

        // A field the emitter strips must not be searchable either. Keyed on
        // 'dt' because that is the name a DataTables request asks for.
        $columns = self::_flagColumns(
            $columns,
            RouteFieldPolicy::unfilterableFields($classname),
            'nosearch'
        );
        // The same for ordering: a DataTables order[] on a column whose value
        // is hidden for some rows, or that the emitter strips, ranks the
        // rows by it and so is a way to read it. Both lists are flagged.
        // See order().
        return self::_flagColumns(
            $columns,
            array_merge(
                RouteFieldPolicy::unfilterableFields($classname),
                RouteFieldPolicy::_hiddenValueFields($classname)
            ),
            'noorder'
        );
    }
    /**
     * Sets a flag on every grid column whose output name is in a list.
     *
     * @param array  $columns The grid columns.
     * @param array  $names   Output ('dt') names to flag.
     * @param string $flag    The flag: nosearch or noorder.
     *
     * @return array the columns
     */
    private static function _flagColumns($columns, array $names, $flag)
    {
        foreach ($columns as $ci => $col) {
            if (in_array($col['dt'] ?? '', $names, true)) {
                $columns[$ci][$flag] = true;
            }
        }
        return $columns;
    }
    /**
     * Inlines the requested relations onto a list payload's rows.
     *
     * Takes the payload and returns it, like every step of a list.
     * Serializing a row calls getter(), expandRelations() and plugin hooks,
     * which run reads of their own; a payload held in a shared buffer would
     * be overwritten by them.
     *
     * Returns its input untouched when there is nothing to expand, so the
     * caller has no condition to get wrong.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed  $listData  The list payload from complex().
     * @param string $class     The class being listed, as the caller spelled it.
     * @param string $classname The lowercased class being listed.
     *
     * @return mixed The payload, with the requested relations inlined.
     */
    private static function _listExpandRows(ReadScope $scope, $listData, $class, $classname)
    {
        if ($scope->getterDepth !== 0
            || !$scope->expandRequested()
            || !isset($listData['data'])
            || !is_array($listData['data'])
        ) {
            return $listData;
        }
        $rows = $listData['data'];
        // One query for the page's objects instead of one per row.
        // Same treatment the grid columns got for GH-707 -- rel() and
        // primeRel() exist for exactly this and the expand branch
        // never used them, so ?expand cost ~20 statements per row
        // where the plain path is flat at 4 for the whole page.
        //
        // rel() falls back to a load for anything the prime missed,
        // and caches an empty object carrying the id for an id with
        // no record -- which is the state a failed load() leaves
        // behind, so the isValid() test below behaves as it did.
        self::primeRel($scope, $class, array_column($rows, 'id'));
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rid = isset($row['id']) ? (int)$row['id'] : 0;
            if ($rid < 1) {
                continue;
            }
            $robj = self::rel($scope, $class, $rid);
            if (!$robj->isValid()) {
                continue;
            }
            // Inline ONLY the requested relations onto the flat grid
            // row. Merging the full getter() output here would drag in
            // every relation the entity's base serialization embeds
            // (for Host: inventory/image/hostalo/macs),
            // which defeats the selective contract of ?expand=token.
            $exp = self::expandRelations($scope, $classname, $robj, $row);
            $exp = self::enrichPluginItems($classname, $robj, $exp);
            // No strip here, and none anywhere else in listem().
            // listem() is shared with the web tier -- the LDAP login
            // path needs bindPwd to bind at all, the Product Keys
            // report needs productKey to report anything -- so it
            // hands the row back whole and the emitter removes
            // secrets on the way out, expanded relations included.
            // That was already how a PLAIN list behaved; stripping
            // here as well meant an ?expand= caller inside the server
            // got a redacted row where a plain one did not.
            $rows[$i] = $exp;
        }
        $listData['data'] = $rows;
        return $listData;
    }
    /**
     * Presents the equivalent of a page's list all.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Override php://input to blank.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return array The list payload
     */
    public static function listem(
        ReadScope $scope,
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name',
        bool $managementGrid = false
    ) {
        // First, before any nested read of the same class (#2719).
        $ownerScope = $scope->takeOwnerRead($class);
        // The related rows this read reports are narrowed too (#2725).
        $narrowSet = $scope->beginNarrow($ownerScope);
        // The dispatched search, active or pendingmacs read, once.
        $v1Listing = $scope->takeV1Listing($class);
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            $v2List = $ownerScope ? $scope->v2List() : null;
            if (empty($orderby)) {
                $orderby = 'name';
            }
            if (null !== $v2List) {
                // V2Handler read and checked the query already.
                $pass_vars = ['start' => 0, 'length' => $v2List['limit']];
                $whereItems = $v2List['filter'];
            } else {
                $pass_vars = RouteListing::_listPageVars($inputoverride);
                $scope->parseExpand(RouteRequest::queryParam('expand'));
                $pass_vars = RouteListing::_clampExpandPage($scope, $pass_vars);
                $whereItems = self::_listWhereItems(
                    $class,
                    $whereItems,
                    $inputoverride
                );
            }

            // Fresh per grid -- see ReadScope::$relCache and rel().
            $scope->resetGridCaches();
            $classname = strtolower($class);
            $classman = self::getClass("{$classname}manager");
            $table = $classman->getTable();
            $sqlstr = $classman->getQueryStr();
            $fltrstr = $classman->getFilterStr();
            $ttlstr = $classman->getTotalStr();
            $assetColumns = [];
            $historyGrids = ['usertracking', 'tasklog', 'snapintask', 'softwarestatus'];
            if ($managementGrid && in_array($classname, array_merge(['host', 'scheduledtask'], $historyGrids), true)) {
                $assetColumns = Host::assetGridColumns($pass_vars ?? []);
                // Asked only for a request that names an asset column.
                if ($assetColumns !== [] && 'host' !== $classname && !Authorization::can('host.view')) {
                    $assetColumns = [];
                }
            }
            if ($assetColumns !== []) {
                if ($classname === 'host') {
                    [$sqlstr, $fltrstr] = Host::assetListQueries();
                } else {
                    $hostJoin = '';
                    if ($classname === 'scheduledtask') {
                        // Group schedules can have the same numeric id as a host.
                        $hostJoin = ' LEFT JOIN `hosts` ON `stIsGroup` = 0 AND `stGroupHostID` = `hostID`';
                    } elseif ($classname === 'softwarestatus') {
                        $hostJoin = ' LEFT JOIN `hosts` ON `sstHostID` = `hostID`';
                    }
                    // The other history models already join the host by its stored id.
                    [$sqlstr, $fltrstr] = Host::assetGridQueries($sqlstr, $fltrstr, $hostJoin);
                }
            }
            $tmpcolumns = $classman->getColumns();
            if ('task' === $classname) {
                unset(
                    $tmpcolumns['archiveGeneration'],
                    $tmpcolumns['firmwareBySetting'],
                    $tmpcolumns['firmwareStage']
                );
                // The edition of a WIM file (#3571).
                $tmpcolumns = array_diff_key($tmpcolumns, WimEdition::TASK_FIELDS);
            }

            // A list shows and filters the shown value, also for a caller in
            // PHP. getIds() is the read of a stored one.
            $classVars = RouteFieldPolicy::withShownSql($classname, self::_classVars($class));

            // ?sort= and ?fields= of the dispatched list route only, and
            // checked here, before the first query is built or run.
            $querySort = null;
            $cursorRaw = null;
            if (null !== $v2List) {
                $querySort = $v2List['sort'];
                $cursorRaw = $v2List['cursor'];
            } elseif ($ownerScope
                && 'list' === $scope->queryRoute()
                && !$scope->countOnly
            ) {
                $querySort = RouteQuery::_requestSort($class);
                RoutePrefixShim::_armFields($scope, $class, 'list');
                $cursorRaw = RouteRequest::queryParam('cursor');
            }

            foreach ((array)$querySort as $si => $sortKey) {
                if (isset($classVars['shownSql'][$sortKey['key']])) {
                    $querySort[$si]['shown'] = $classVars['shownSql'][$sortKey['key']];
                }
            }

            // Operator maps (a[gte]=x) are compiled apart from the plain
            // filters: bound, and ANDed on. $whereItems itself stays whole,
            // because _applySettingValueScope() reads it.
            list($plainItems, $opItems) = RouteQuery::_splitOperatorItems($whereItems);
            $opBindings = [];
            $where = RouteQuery::_buildSql(
                '',
                $classVars,
                $plainItems,
                true,
                $operator,
                $orderby
            );
            $where = RouteQuery::_andWhere(
                $where,
                RouteQuery::_operatorWhere($classVars, $opItems, $opBindings)
            );
            // An explicit filter on a setting's value, in any form, never
            // counts or lists a sensitive setting: the exclusion is in the
            // SQL, so the rows, recordsFiltered and /count agree. A search
            // box is handled on the value column itself, below.
            if ('setting' === $classname) {
                $where = RouteQuery::_andWhere(
                    $where,
                    RouteFieldPolicy::_sensitiveSettingExclusion(
                        $classVars,
                        $whereItems,
                        $opBindings
                    )
                );
            }

            if (null !== $v2List) {
                $columns = $v2List['columns']
                    ?? self::_modelColumns($classVars, V2Service::UNREAD[$classname] ?? []);
                if ('task' === $classname && !isset($v2List['columns'])) {
                    // The computed health response uses the evidence from the same scoped row.
                    $columns[] = ['db' => Task::HEALTH_EVIDENCE_COLUMN, 'dt' => Task::HEALTH_EVIDENCE_FIELD];
                }
                $tableID = $classVars['databaseFields']['id'];
            } else {
                $columns = self::_listColumns(
                    $scope,
                    $classname,
                    $classman,
                    $tmpcolumns,
                    $tableID,
                    $assetColumns
                );
            }
            if ('setting' === $classname) {
                $columns = RouteFieldPolicy::_hideSensitiveValueSearch($columns, $classVars);
            }
            $columns = RouteFieldPolicy::_showColumns($columns, $classVars);
            // The v1 shaping of the dispatched list only, as ?fields= above.
            if ((($ownerScope && 'list' === $scope->queryRoute()) || $v1Listing)
                && !$scope->countOnly
            ) {
                RoutePrefixShim::_armV1(
                    $scope,
                    'list',
                    $classname,
                    RoutePrefixShim::_v1ColumnMap($columns),
                    (string)$table
                );
            }

            // ?cursor= : keyset paging. Plans the ORDER BY, the keyset clause
            // and the page size, and checks the cursor, before any query.
            $cursorPlan = null;
            if (null !== $cursorRaw) {
                $cursorPlan = RouteQuery::_cursorPlan(
                    $classVars,
                    $columns,
                    $querySort,
                    (string)$cursorRaw,
                    $pass_vars,
                    $opBindings,
                    null === $v2List ? null : serialize([$classname, $v2List['bind'] ?? null])
                );
                $querySort = $cursorPlan['sort'];
                $pass_vars = $cursorPlan['passVars'];
            }

            // The site boundary goes into the QUERY, not onto the rows.
            //
            // _applySiteScope() below still runs and still filters, but it
            // cannot be the enforcement on a paginated list: complex()
            // applies the LIMIT, so the database chooses the page before any
            // row filtering happens. A user scoped to one site of a 90-host
            // server therefore got an EMPTY first page -- their host was at
            // offset 75 -- with recordsTotal 0 and nextUrl null, so the grid
            // said "no records" while the rows existed two pages further on.
            // The counts have the same problem in the other direction:
            // computed by SQL over the unscoped set, they described objects
            // the user may not see.
            //
            // $whereAll is the parameter for this and already existed: it is
            // ANDed into the row query and the filter count, and appended to
            // the total count, which is exactly the three places the boundary
            // has to hold. Passed as a subquery rather than an id list so it
            // costs one expression whatever the fleet size.
            //
            // Qualified with the table name because these queries carry joins
            // and a bare id column can be ambiguous.
            $scopeWhere = Authorization::scopedObjectWhere(
                $classname,
                sprintf('`%s`.`%s`', $table, $tableID)
            );
            if ('host' === $classname) {
                $scopeWhere = RouteQuery::_andWhere(
                    $scopeWhere,
                    Host::regularHostWhere('`hosts`.`hostID`')
                );
            }
            // A list a person sees also hides rows on another site's host or
            // group (#2719, #3414). An internal read opts out by name.
            // V2Scope alone holds the rule of a v2 service class.
            if ($scope->ownerRuleOn($ownerScope) && (null === $v2List || !isset(V2Routes::SERVICES[$classname]))) {
                $scopeWhere = RouteQuery::_andWhere(
                    $scopeWhere,
                    RouteQuery::_ownerScopeWhere($classname, $classVars, $table)
                );
            }
            // v2 also bounds the classes that name no owner in a column.
            if (null !== $v2List) {
                $scopeWhere = RouteQuery::_andWhere($scopeWhere, V2Scope::where($classname));
                $scopeWhere = RouteQuery::_andWhere($scopeWhere, $v2List['where'] ?? null);
            }
            $data = FOGManagerController::complex(
                null !== $pass_vars ? $pass_vars : '',
                $table,
                $tableID,
                $columns,
                $sqlstr,
                $fltrstr,
                $ttlstr,
                $where,
                $scopeWhere,
                $orderby,
                $scope->countOnly,
                $querySort,
                $opBindings,
                null === $cursorPlan ? null : $cursorPlan['keyset']
            );
            if (null !== $cursorPlan) {
                $data = RouteQuery::_cursorTrim($data, $cursorPlan);
            }
            if (!isset($v2List['columns'])) {
                self::$HookManager->processEvent(
                    'API_MASSDATA_MAPPING',
                    [
                        'data' => &$data,
                        'pass_vars' => &$pass_vars,
                        'table' => &$table,
                        'tableID' => &$tableID,
                        'columns' => &$columns,
                        'sqlstr' => &$sqlstr,
                        'fltrstr' => &$fltrstr,
                        'ttlstr' => &$ttlstr,
                        'classname' => &$classname,
                        'classman' => &$classman
                    ]
                );
            }
            $data = RouteQuery::_applySiteScope($classname, $data);
            $data = self::_applySettingValueScope(
                $data,
                $classname,
                null !== $pass_vars ? $pass_vars : [],
                is_array($whereItems) ? $whereItems : []
            );
            $data['_lang'] = $classname;
            // A group's member count counts only the caller's hosts (#2725).
            if ('group' === $classname && !isset($v2List['columns'])) {
                $data = self::_narrowGroupListCounts($scope, $data);
            }
            $data = self::_listExpandRows(
                $scope,
                $data,
                $class,
                $classname
            );
            if (null !== $cursorPlan) {
                return RouteQuery::_cursorEnvelope($scope, $data, $cursorPlan);
            }
            return RouteListing::paginate(
                $scope,
                $data,
                null !== $pass_vars ? $pass_vars : []
            );
        } finally {
            if ($narrowSet) {
                $scope->endNarrow();
            }
        }
    }
    /**
     * Builds the DataTables column table for one class.
     *
     * This is the bulk of listem() by line count and none of it is policy: it
     * maps each of the manager's columns onto one or more output columns, and
     * then adds the per-class extras that have no database field behind them.
     * Every access-control decision listem() makes happens either before this
     * runs (arrayRemove, API_REMOVE_COLUMNS) or after it (CUSTOMIZE_DT_COLUMNS,
     * the nosearch pass, the row filters, the emitter), and all of those stay
     * where they are -- see docs/route-listem-access-control-map.md, which is
     * written against those positions.
     *
     * Moved out verbatim. The column table it produces is pinned line for line
     * by tests/route-column-contract.test.php, including each formatter's
     * `use (...)` list and what each primer actually primes, so "verbatim" is
     * checked rather than asserted.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname  The lowercased class being listed.
     * @param array  $tmpcolumns The manager's columns, already filtered by
     *                           arrayRemove() and API_REMOVE_COLUMNS.
     * @param mixed  $tableID    Out. The database column holding the primary
     *                           key, which listem() needs for its DT_RowId and
     *                           for the DataTables request. Set only if the
     *                           class still has an `id` column -- a plugin can
     *                           remove it on API_REMOVE_COLUMNS -- so it is
     *                           passed by reference rather than returned, and
     *                           left alone when there is nothing to say.
     *
     * @return array The column definitions.
     */
    private static function _gridColumns(ReadScope $scope, $classname, $tmpcolumns, &$tableID)
    {
        $columns = [];
        // Setup our columns to return
        foreach ((array)$tmpcolumns as $common => &$real) {
            switch ($common) {
                case 'id':
                    $tableID = $real;
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        // The page draws the schedule in this column.
                        'nogroup' => in_array(
                            $classname,
                            ['powermanagement', 'grouppowermanagement'],
                            true
                        )
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'DT_RowId',
                        'formatter' => function ($d, $row) {
                            return 'row_'.$d;
                        }
                    ];
                    break;
                case 'name':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'mainlink',
                        // `Name - (id)`, via the shared sink. This grid used to
                        // emit `(id) - Name` while every association tab emitted
                        // the other order; entityLink() settles it on the name
                        // first, so the two agree. The pxemenuoptions -> ipxe
                        // remap stays here: it is a quirk of how this class is
                        // named versus its node, not something a link formatter
                        // should know about.
                        'formatter' => function ($d, $row) use ($classname, $tmpcolumns) {
                            return self::entityLink(
                                ($classname == 'pxemenuoptions' ? 'ipxe' : $classname),
                                $row[$tmpcolumns['id']],
                                $d
                            );
                        }
                    ];
                    break;
                case 'start':
                case 'finish':
                case 'failureTime':
                case 'completetime':
                case 'starttime':
                case 'sec_time':
                case 'checkInTime':
                case 'scheduledStartTime':
                case 'deployed':
                case 'datetime':
                case 'createdTime':
                case 'completedTime':
                    // The two halves of "when was this host last seen" (schema
                    // step 353). They are plain datetimes here on purpose: no
                    // combined column is emitted, because a DataTables column
                    // has exactly one `db` binding, so a "last seen" cell
                    // formatted from both would sort and search on whichever
                    // one it was bound to and silently disagree with what it
                    // displays. Two honest columns beat one that lies when you
                    // click its header.
                case 'lastping':
                case 'lastcheckin':
                    // fog-agent's check-in is stamped by agentPoll() with the
                    // same niceDate() writer as lastcheckin, so it takes the
                    // same formatter. Without it the host list showed the raw
                    // stored UTC value beside a converted legacy one.
                case 'agentCheckin':
                    // The two Secure Boot datetimes ride the same formatter.
                    // sbstatetime is server-stamped, sbenrolled is
                    // hand-editable, and neither needs its own rendering --
                    // what distinguishes them is sbstate and sbenrollvia
                    // beside them, which are their own columns.
                case 'sbstatetime':
                case 'sbenrolled':
                    // Stamped with the same niceDate() writer as lastcheckin.
                case 'authFailSince':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        'formatter' => function ($d, $row) {
                            if (self::validDate($d)) {
                                return self::niceDate($d)->format('Y-m-d H:i:s');
                            }
                            // '' rather than EMPTY_CELL: these are data
                            // columns, and every escaping consumer printed
                            // the span as literal text instead of a dash.
                            // registerExportTable() escapes each of these
                            // (host, image, group, snapin and user exports
                            // all carry createdTime, and host carries
                            // deployed/lastping/lastcheckin), and the same
                            // value is what the CSV/Excel export hands back
                            // to importPost() -- which maps createdTime and
                            // deployed straight onto datetime columns, so a
                            // placeholder here is not round-trippable.
                            // It also silently defeated GH-1245: the host
                            // list blanks a never-deployed cell by testing
                            // !data, and a span is truthy.
                            //
                            // The placeholder is a display decision and is
                            // already made client-side, per column -- blank
                            // for 'deployed', "Not yet seen" for 'arch'.
                            return '';
                        }
                    ];
                    break;
                case 'sbstate':
                    // The raw stored word, alongside the rendered label
                    // below -- the same two-columns-from-one-db-field shape
                    // pingstatus uses. It carries no header, so it is data in
                    // the JSON rather than a visible column (primac_vendor
                    // rides along the same way), and it exists because the
                    // client needs the value to color the badge: a DataTables
                    // row is keyed by the `dt` names, so the db column is not
                    // reachable there, and deriving the state back out of a
                    // TRANSLATED label would break in every locale but one.
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'sbstatecode',
                        'formatter' => function ($d, $row) {
                            return SecureBootState::isKnown($d)
                                ? (string)$d
                                : '';
                        }
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        // An unknown word reads as "Never reported", so it
                        // sorts with the hosts that have none.
                        'order' => "IF(`$real` IN ('"
                            . implode("','", SecureBootState::all())
                            . "'), `$real`, '')",
                        'formatter' => function ($d, $row) {
                            // PLAIN TEXT, no badge, unlike pingstatus below.
                            // This column is in the host export, and
                            // registerExportTable() escapes each cell, so a
                            // <span> here is printed as literal markup in
                            // the CSV -- the GH-1446 failure exactly. The
                            // color is a display decision and is made
                            // client-side in fog.host.list.js, which is
                            // where the existing comment on the datetime
                            // formatter above says such decisions belong.
                            //
                            // label() renders NULL and any unrecognized
                            // value as "Never reported" rather than as a
                            // blank cell. A blank would read as "no Secure
                            // Boot", which is the one wrong answer that
                            // makes a host look like a valid enrollment
                            // target.
                            //
                            // Note the search box matches the STORED word
                            // ('disabled'), not this label, because the LIKE
                            // is applied to the column. That is deliberate:
                            // the stored words are FOS's own vocabulary and
                            // are what the Secure Boot configuration page
                            // and the logs use.
                            return SecureBootState::label($d);
                        }
                    ];
                    break;
                case 'sbenrollcert':
                    // A derived companion column, the same shape as
                    // sbstatecode above: no header, so it is data in the
                    // JSON rather than a visible column, and it exists
                    // because the client cannot work this out for itself --
                    // the row has the host's fingerprint but not the
                    // server's, and shipping the server's to the browser to
                    // be compared there would put the comparison in two
                    // places.
                    //
                    // This is what makes the stored fingerprint answer a
                    // question instead of merely being on file: on the grid,
                    // one glance tells you which hosts trust a superseded
                    // certificate. serverFingerprint() memoises, so the file
                    // is hashed once per request, not once per row.
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'sbenrollfresh',
                        'nogroup' => true,
                        'formatter' => function ($d, $row) {
                            return SecureBootState::enrollmentFreshness($d);
                        }
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        'formatter' => function ($d, $row) {
                            // The stored value verbatim. It is in the host
                            // export and round-trips through importPost(),
                            // so it must stay the exact string the column
                            // holds -- and per GH-1446 it must carry no
                            // markup, because every escaping consumer would
                            // print it as literal text.
                            return (string)$d;
                        }
                    ];
                    break;
                case 'pingstatus':
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'pingstatuscode',
                        'formatter' => function ($d, $row) {
                            return (int)$d;
                        }
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'pingstatustext',
                        'formatter' => function ($d, $row) {
                            return Ping::errorText($d);
                        }
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        // The badge of an answer names the probe too.
                        'order' => "CONCAT(COALESCE(`$real`, ''), ' ', "
                            . "COALESCE(`hostPingMethod`, ''))",
                        'formatter' => function ($d, $row) {
                            // hostPingCode is FOUR states, not two, and the
                            // third is the one this column used to get
                            // wrong:
                            //
                            //   NULL/''       never pinged
                            //   0             up, and the port answered
                            //   ECONNREFUSED  UP -- the host's own kernel
                            //                 sent a RST; nothing is
                            //                 listening on the port
                            //   anything else not reachable
                            //
                            // Ping::isAlive() owns which errnos mean the
                            // host answered, shared with the service that
                            // stamps hostLastPing, so the badge and the
                            // timestamp cannot disagree.
                            //
                            // Refused gets its own color rather than
                            // borrowing success: the machine is up, which
                            // is what was asked, but "the port is shut" is
                            // the fact behind every "why is my Linux host
                            // green now" question and is worth reading off
                            // the grid.
                            if ($d === null || $d === '') {
                                return '<span class="badge text-bg-secondary">'
                                    . _('Not pinged')
                                    . '</span>';
                            }
                            if ((int)$d === 0) {
                                // WHICH probe answered, from the sibling
                                // column -- an echo reply and a completed
                                // connect are both errno 0 and mean
                                // different things to whoever is asking
                                // "is the service running". Rows written
                                // before schema 356 carry no method and
                                // fall back to a bare "Online", which is
                                // exactly as much as is known about them.
                                $how = $row['hostPingMethod'] ?? '';
                                // The protocol names are not translated --
                                // they are protocol names. Only the word
                                // around them is, which also keeps an HTML
                                // entity out of the msgid.
                                if (Ping::METHOD_ICMP === $how) {
                                    return '<span class="badge text-bg-success">'
                                        . sprintf(
                                            '%s &middot; ICMP',
                                            _('Online')
                                        )
                                        . '</span>';
                                }
                                if (Ping::METHOD_TCP === $how) {
                                    return '<span class="badge text-bg-success">'
                                        . sprintf(
                                            '%s &middot; TCP',
                                            _('Online')
                                        )
                                        . '</span>';
                                }
                                return '<span class="badge text-bg-success">'
                                    . _('Online')
                                    . '</span>';
                            }
                            if (Ping::isAlive($d)) {
                                return '<span class="badge text-bg-info">'
                                    . _('Up, port closed')
                                    . '</span>';
                            }
                            return '<span class="badge text-bg-secondary">'
                                . _(Ping::errorText($d))
                                . '</span>';
                        }
                    ];
                    break;
                    // The five plain foreign-key columns, which differed only
                    // in the node, the dt name and the class. See
                    // ENTITY_LINK_COLUMNS and _entityLinkColumn().
                case 'groupID':
                case 'snapinID':
                case 'softwareID':
                case 'storagegroupID':
                case 'storagenodeID':
                case 'userID':
                    list($linkNode, $linkClass) = Route::ENTITY_LINK_COLUMNS[$common];
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = self::_entityLinkColumn(
                        $scope,
                        $real,
                        $linkNode,
                        $linkClass
                    );
                    break;
                case 'hostID':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = self::relColumn(
                        $scope,
                        $real,
                        'hostLink',
                        'host',
                        function ($d, $row) use ($scope, $classname) {
                            if (!$d) {
                                return Route::EMPTY_CELL;
                            }
                            // ADR 0020 phase 4: the stored name answers when
                            // the host is gone, so a deleted host's rows do
                            // not all render "(41) - " forever.
                            //
                            // Escaped HERE, unlike the plain-text columns
                            // around it, because this column IS markup: the
                            // reader has to write it as HTML, so it cannot
                            // escape the name itself. Same shape as the
                            // hostLink built for the login-history grids.
                            return '<a href="../management/index.php?node=host&'
                                . 'sub=edit&id='
                                . $d
                                . '">'
                                . '(' . $d . ') - '
                                . \Initiator::e(
                                    self::_hostLabel($scope, $d, $row, $classname)
                                )
                                . '</a>';
                        },
                        self::_hostNameOrder($classname)
                    );
                    break;
                case 'image':
                case 'imageID':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = self::relColumn(
                        $scope,
                        $real,
                        'imageLink',
                        'Image',
                        function ($d, $row) use ($scope, $classname) {
                            if (!$d) {
                                return Route::EMPTY_CELL;
                            }
                            // imaginglog stored the image NAME in this
                            // column and needed a lookup by name; it is gone
                            // (ADR 0022), and every remaining class stores an
                            // id. taskLog's own image name is a separate key
                            // and does not come through here.
                            $image = self::rel($scope, 'Image', $d);
                            $imageName = $image->get('name');
                            if ($image->isValid()) {
                                return '<a href="../management/index.php?node=image&'
                                    . 'sub=edit&id='
                                    . $d
                                    . '">'
                                    . '(' . $d . ') - ' . $imageName
                                    . '</a>';
                            }
                            return $imageName;
                        }
                    );
                    break;
                case 'archID':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    // Rendered as the NAME, under the `arch` key both grids
                    // already read (host and image list JS bind their render
                    // to data-col="arch"). No link: architectures have no
                    // management node to link to, and one row per instruction
                    // set is not a page anyone needs to reach from a list.
                    //
                    // No `order` override, so the column sorts by id rather
                    // than alphabetically. Ordering by name would need a
                    // scalar subquery -- `architectures` is not joined into
                    // hosts' or images' query string -- to reorder three
                    // rows, which buys nothing.
                    $columns[] = self::relColumn(
                        $scope,
                        $real,
                        'arch',
                        'Architecture',
                        function ($d, $row) use ($scope) {
                            // '' rather than EMPTY_CELL, and deliberately.
                            // Both grids already render an unrecorded
                            // architecture themselves -- "Not yet seen" on
                            // hosts, "Not recorded" on images -- which says
                            // something an em-dash does not: that the value is
                            // absent because nothing has observed it, not
                            // because it is empty. Those renders key off a
                            // falsy cell, so a muted dash here would suppress
                            // them and get wrapped in <code> as if it were an
                            // architecture called "-".
                            if (!$d) {
                                return '';
                            }

                            return (string)self::rel($scope, 'Architecture', $d)
                                ->get('name');
                        }
                    );
                    break;
                case 'siteScopeID':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    // The NAME of the scope a host is pinned to (#2959), under
                    // the `sitescope` key the host list reads. No link: the
                    // scope has no page of its own. A host with no pin
                    // renders '', and the list shows its own blank cell.
                    $columns[] = self::relColumn(
                        $scope,
                        $real,
                        'sitescope',
                        'NetworkScope',
                        function ($d, $row) use ($scope) {
                            if (!$d) {
                                return '';
                            }

                            return (string)self::rel($scope, 'NetworkScope', $d)
                                ->get('name');
                        }
                    );
                    break;
                case 'conditions':
                    // The column holds JSON text, and the answer is a list,
                    // as on a single GET (#3828).
                    $columns[] = 'hardwaremodelrule' === $classname
                        ? [
                            'db' => $real,
                            'dt' => $common,
                            'nogroup' => true,
                            'formatter' => function ($d, $row) {
                                return HardwareModelRule::otherConditions($d);
                            }
                        ]
                        : ['db' => $real, 'dt' => $common];
                    break;
                case 'mem':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
                        // It sorts by the reported text and shows it rounded.
                        'nogroup' => true,
                        'formatter' => function ($d, $row) {
                            if (!$d) {
                                // '' rather than EMPTY_CELL, same reason as
                                // the date arm above. The Inventory Report
                                // binds this column through
                                // render.text(), so a host that has never
                                // reported its memory printed the raw
                                // <span class="text-muted">&mdash;</span>
                                // in the cell -- and in the Copy/CSV/Excel
                                // exports beside it. Blank matches every
                                // other unreported inventory column on that
                                // report.
                                return '';
                            }
                            return Inventory::getMemory($d);
                        }
                    ];
                    break;
                case 'regMenu':
                    // GH-1953: the API row keeps the integer, as the single
                    // GET sends it. The grid shows the label from its own key.
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = [
                        'db' => $real,
                        'dt' => 'regMenuText',
                        // Every number with no label reads as blank.
                        'order' => "IF(`$real` BETWEEN 0 AND 7, `$real`, -1)",
                        'formatter' => function ($d, $row) {
                            return PXEMenuOptionsManager::regText($d);
                        }
                    ];
                    break;
                default:
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
            }
            unset($real);
        }
        // Any extra columns not in the db fields.
        switch ($classname) {
            case 'host':
                $columns[] = ['db' => 'imageName', 'dt' => 'imagename'];
                // The host's group memberships, and a filter that can find
                // them. ADR 0038 Decision 16a requirement 1: a group is a
                // label, and a label you cannot see on the list or search by
                // is not one.
                //
                // Deliberately NO 'db'. There is no scalar on `hosts` behind
                // this -- it is a many-to-many through `groupMembers` -- and
                // every path in FOGManagerController that interpolates a raw
                // identifier already skips a column that has none: the SELECT
                // list, ORDER BY, the plain LIKE. That is the fail-safe this
                // column relies on rather than works around, and it is why
                // the column is unsortable (there is no expression to sort by
                // that does not cost a correlated subquery per row before the
                // LIMIT). See relationFilter() for the 'sqlfilter' contract.
                //
                // The membership test is scoped, because a group IS a
                // site-scoped node (SiteScope::$_nodes). Without this a
                // site-bounded user could read the names of groups outside
                // their scope off a host they are allowed to see, and could
                // use the filter to ask which of their hosts are in one.
                $groupScope = Authorization::scopedObjectWhere(
                    'group',
                    '`groups`.`groupID`'
                );
                $columns[] = [
                    'dt' => 'groups',
                    'prime' => function ($rows) use ($scope, $groupScope) {
                        self::_primeHostGroups(
                            $scope,
                            array_column((array) $rows, 'hostID'),
                            $groupScope
                        );
                    },
                    'formatter' => function ($d, $row) use ($scope) {
                        // PLAIN TEXT, no markup, for the reason the sbstate
                        // column states: registerExportTable() escapes each
                        // cell, so a chip baked in here lands in the CSV as
                        // a literal <span> (GH-1446). fog.host.list.js
                        // renders the chips from groups_list below, and only
                        // for type === 'display'.
                        return implode(
                            ', ',
                            array_column(self::_hostGroups($scope, $row), 'name')
                        );
                    },
                    'sqlfilter' => [
                        'table' => 'groups',
                        'column' => 'groupName',
                        'match' => 'EXISTS (SELECT 1 FROM `groupMembers`'
                            . ' INNER JOIN `groups`'
                            . ' ON `groups`.`groupID`'
                            . ' = `groupMembers`.`gmGroupID`'
                            . ' WHERE `groupMembers`.`gmHostID`'
                            . ' = `hosts`.`hostID`'
                            . ($groupScope ? ' AND ' . $groupScope : '')
                            . ' AND (%s))'
                    ]
                ];
                // The same memberships as ids and names, for the renderer.
                // Rides along in the JSON with no header of its own, exactly
                // as primac_vendor and sbstatecode do, so it never reaches
                // the CSV export path.
                $columns[] = [
                    'dt' => 'groups_list',
                    'formatter' => function ($d, $row) use ($scope) {
                        return self::_hostGroups($scope, $row);
                    }
                ];
                $columns[] = ['db' => 'hmMAC', 'dt' => 'primac'];
                // Vendor name for the primary MAC; rides along in the JSON
                // and is rendered as a tooltip icon client-side. Not a
                // visible column and never reaches the CSV export path.
                $columns[] = [
                    'db' => 'hmMAC',
                    'dt' => 'primac_vendor',
                    'prime' => function ($rows) {
                        MACAddress::primeVendors(
                            array_column((array) $rows, 'hmMAC')
                        );
                    },
                    'formatter' => function ($d, $row) {
                        return MACAddress::getVendor($d);
                    }
                ];
                break;
            case 'macaddressassociation':
                // Vendor name for each MAC row (additional + pending MACs).
                $columns[] = [
                    'db' => 'hmMAC',
                    'dt' => 'mac_vendor',
                    'prime' => function ($rows) {
                        MACAddress::primeVendors(
                            array_column((array) $rows, 'hmMAC')
                        );
                    },
                    'formatter' => function ($d, $row) {
                        return MACAddress::getVendor($d);
                    }
                ];
                break;
            case 'group':
                $columns[] = [
                    'db' => 'gmMembers',
                    'dt' => 'members',
                    'removeFromQuery' => true
                ];
                // What the group grants. ADR 0038 Decision 16a requirement
                // 5: once a group is also a label, a list of forty rows that
                // all look identically consequential hides the one thing a
                // reader needs -- whether this row is a label or something
                // that will push software at every host in it.
                //
                // Counts rather than names on purpose. The question the
                // column answers is "is this heavy", and a group with twenty
                // snapins would answer it with twenty chips of noise.
                //
                // Deliberately NO 'db', for the same reason the host list's
                // groups column has none: there is no scalar on `groups`
                // behind it. Unlike that column it carries no 'sqlfilter'
                // either -- nobody has asked to filter groups by what they
                // grant, and the contract is there to be added to when they
                // do.
                //
                // Not folded into Group::$sqlQueryStr beside gmMembers,
                // although that would make it sortable. That query already
                // LEFT JOINs groupMembers and counts it; three more joins
                // multiply into a cartesian product per group row -- 500
                // hosts x 20 snapins x 10 printers is 100k intermediate rows
                // for one group -- and every count would have to become
                // COUNT(DISTINCT) to survive the fan-out. One indexed
                // GROUP BY per page is cheaper than that by orders of
                // magnitude, and it is the pattern the groups column on the
                // host list already set.
                //
                // No site boundary on the counts, and that is a finding
                // rather than an omission: snapin, printer and module are
                // not site-scoped nodes (SiteScope::$_nodes holds host,
                // user, group and usergroup). A caller who can see the group
                // row can see what it grants; there is nothing here to leak
                // across a boundary the way group NAMES can on the host
                // list.
                $columns[] = [
                    'dt' => 'grants',
                    'prime' => function ($rows) use ($scope) {
                        self::_primeGroupGrants(
                            $scope,
                            array_column((array) $rows, 'groupID')
                        );
                    },
                    'formatter' => function ($d, $row) use ($scope) {
                        // PLAIN TEXT, no markup: registerExportTable()
                        // escapes each cell, so a badge baked in here lands
                        // in the CSV as a literal <span> (GH-1446).
                        return implode(', ', self::_groupGrants($scope, $row));
                    }
                ];
                // The same strings as a list, for the renderer. Rides along
                // in the JSON with no header of its own, as groups_list and
                // primac_vendor do, so it never reaches the CSV export.
                $columns[] = [
                    'dt' => 'grants_list',
                    'formatter' => function ($d, $row) use ($scope) {
                        return self::_groupGrants($scope, $row);
                    }
                ];
                break;
            case 'pxemenuoptions':
                // The networks an entry is limited to (#2313), by name.
                // Deliberately NO 'db': the names live in pxeMenuScopes, so
                // the column is unsortable, and it is primed by one query
                // per page, as the group list's Grants column is.
                $columns[] = [
                    'dt' => 'networks',
                    'prime' => function ($rows) use ($scope) {
                        self::_primeMenuNetworks(
                            $scope,
                            array_column((array) $rows, 'pxeID')
                        );
                    },
                    'formatter' => function ($d, $row) use ($scope) {
                        // PLAIN TEXT, no markup: registerExportTable()
                        // escapes each cell (GH-1446).
                        $names = self::_menuNetworks($scope, $row);
                        return [] === $names ? _('All') : implode(', ', $names);
                    }
                ];
                break;
            case 'site':
                // The four member counts Site::$sqlQueryStr computes.
                // removeFromQuery because they are aggregates of the
                // JOINs, not columns of `sites` -- selecting them again
                // by name would be an unknown-column error.
                //
                // The dt names are the plugin's, unchanged: they are
                // the DataTables field names fog.site.list.js binds to,
                // and a tidier spelling here would leave every column
                // rendering empty with nothing to say why.
                $columns[] = [
                    'db' => 'shmMembers',
                    'dt' => 'hostcount',
                    'removeFromQuery' => true
                ];
                $columns[] = [
                    'db' => 'sumMembers',
                    'dt' => 'usercount',
                    'removeFromQuery' => true
                ];
                $columns[] = [
                    'db' => 'sgmMembers',
                    'dt' => 'groupcount',
                    'removeFromQuery' => true
                ];
                $columns[] = [
                    'db' => 'sugmMembers',
                    'dt' => 'usergroupcount',
                    'removeFromQuery' => true
                ];
                break;
            case 'inventory':
                $columns[] = ['db' => 'hostName', 'dt' => 'hostname'];
                $columns[] = [
                    'db' => 'hostID',
                    'dt' => 'hostLink',
                    'formatter' => function ($d, $row) {
                        if (!$d) {
                            return Route::EMPTY_CELL;
                        }
                        // Aisle 019: this column is an intentional anchor, so
                        // the Inventory Report cannot neutralise it with
                        // DataTables render.text() the way it now does for the
                        // other columns -- escape the host name here instead.
                        // Mirrors the 'mainlink' formatter above.
                        return '<a href="../management/index.php?node=host&'
                            . 'sub=edit&id='
                            . $d
                            . '">'
                            . '(' . $d . ') - ' . \Initiator::e($row['hostName'])
                            . '</a>';
                    }
                ];
                break;
            case 'scheduledtask':
                $columns[] = [
                    'db' => 'stGroupHostID',
                    'dt' => 'hostLink',
                    // A host and a group can have the same ID.
                    'order' => 'IF(`stIsGroup`, 1000000000, 0) + `stGroupHostID`',
                    'prime' => function ($rows) use ($scope) {
                        self::primeRel(
                            $scope,
                            'Group',
                            array_column((array) $rows, 'stGroupHostID')
                        );
                        self::primeRel(
                            $scope,
                            'Host',
                            array_column((array) $rows, 'stGroupHostID')
                        );
                    },
                    'formatter' => function ($d, $row) use ($scope) {
                        $linkName = $row['stIsGroup'] ? 'group' : 'host';
                        $capName = $row['stIsGroup'] ? 'Group' : 'Host';
                        $itemName = self::rel($scope, $capName, $d)->get('name');
                        return sprintf(
                            '<a href="../management/index.php?node=%s&sub=edit&id=%s">%s: (%s) - %s</a>',
                            $linkName,
                            $d,
                            _($capName),
                            $d,
                            $itemName
                        );
                    }
                ];
                $columns[] = [
                    'db' => 'stType',
                    'dt' => 'type',
                    // Every type but C reads as "Delayed".
                    'order' => "LOWER(`stType`) = 'c'",
                    'formatter' => function ($d, $row) {
                        $type = strtolower($d);
                        switch ($type) {
                            case 'c':
                                return _('Cron');
                            default:
                                return _('Delayed');
                        }
                    }
                ];
                // One closure for the value and for its viewer-format sibling,
                // so the two cannot disagree on the time (#3154).
                $startTime = function ($d, $row, $display) {
                    $type = strtolower($row['stType']);
                    switch ($type) {
                        case 'c':
                            $cronstr = sprintf(
                                '%s %s %s %s %s',
                                $row['stMinute'],
                                $row['stHour'],
                                $row['stDOM'],
                                $row['stMonth'],
                                $row['stDOW']
                            );
                            try {
                                $date = FOGCron::parse($cronstr);
                            } catch (\InvalidArgumentException $e) {
                                // One bad stored row must not break the grid.
                                return _('Invalid schedule');
                            }
                            break;
                        default:
                            $date = $row['stDateTime'];
                    }
                    $date = self::niceDate()->setTimestamp((int)$date);
                    // The grid shows the viewer's zone, as every other
                    // grid does through displayDates(). That pass skips
                    // this column: its db key is the integer stID. A
                    // delayed time is entered in the viewer's zone, so
                    // it now reads back as entered. REST stays in the
                    // storage zone (UTC past the boundary), like every
                    // other API date.
                    if (!Route::$apiRequest) {
                        $date = self::toDisplay($date);
                    }
                    return $date->format(
                        $display ? self::displayFormat('datetime') : 'Y-m-d H:i:s'
                    );
                };
                $columns[] = [
                    'db' => 'stID',
                    'dt' => 'starttime',
                    // It comes from the schedule and sorts by the ID.
                    'nogroup' => true,
                    'formatter' => function ($d, $row) use ($startTime) {
                        return $startTime($d, $row, false);
                    }
                ];
                if (!Route::$apiRequest) {
                    // Painted over the cell text by fog.common.js; the cell
                    // data stays the sortable machine string.
                    $columns[] = [
                        'do' => 'stID',
                        'dt' => 'starttime__display',
                        'removeFromQuery' => true,
                        'formatter' => function ($d, $row) use ($startTime) {
                            return $startTime($d, $row, true);
                        }
                    ];
                }
                $columns[] = self::relColumn(
                    $scope,
                    'stTaskTypeID',
                    'taskTypeName',
                    'TaskType',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'TaskType', $d)->get('name');
                    }
                );
                $columns[] = [
                    'db' => 'stActive',
                    'dt' => 'isActive',
                    'formatter' => function ($d, $row) {
                        return $d <= 0 ? _('No') : _('Yes');
                    }
                ];
                break;
            case 'filedeletequeue':
                $columns[] = self::relColumn(
                    $scope,
                    'fdqState',
                    'taskstateicon',
                    'taskstate',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'taskstate', $d)->get('icon');
                    }
                );
                $columns[] = self::relColumn(
                    $scope,
                    'fdqState',
                    'taskstatename',
                    'taskstate',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'taskstate', $d)->get('name');
                    }
                );
                break;
            case 'snapintask':
                // Every host column below is reached through the task's
                // job. When that job is not there -- deleted, or a stJobID
                // of 0 for a task that never had one -- get('host')
                // returns a STRING, and calling get() on it is a fatal,
                // not an empty cell. One such row took the entire snapin
                // task list down with "Call to a member function get() on
                // string". Resolve once, defensively, and let a row that
                // cannot name its host render blank instead of killing the
                // page for every other row.
                //
                // Schema step 318 sweeps the rows themselves; this is what
                // stops the next one being fatal.
                //
                // Refs https://github.com/FOGProject/fogproject/issues/895
                $snapinTaskHost = function ($jobID) use ($scope) {
                    $host = self::rel($scope, 'snapinjob', $jobID)
                        ->get('host');
                    return is_object($host) && $host->isValid()
                        ? $host
                        : null;
                };
                // Primed once for all three stJobID columns below -- they
                // share $snapinTaskHost, so the first primer to run fills
                // the cache the other two read. SnapinJob declares Host as
                // a class relationship, so the job's host is joined in by
                // the same query and costs nothing extra.
                $columns[] = self::relColumn(
                    $scope,
                    'stJobID',
                    'hostID',
                    'snapinjob',
                    function ($d, $row) use ($snapinTaskHost) {
                        $host = $snapinTaskHost($d);
                        return $host ? $host->get('id') : '';
                    },
                    '`hosts`.`hostID`'
                );
                $columns[] = [
                    'db' => 'stJobID',
                    'dt' => 'hostname',
                    'order' => self::_hostNameOrder($classname),
                    'formatter' => function ($d, $row) use ($snapinTaskHost) {
                        $host = $snapinTaskHost($d);
                        return $host ? $host->get('name') : '';
                    }
                ];
                $columns[] = [
                    'db' => 'stJobID',
                    'dt' => 'hostLink',
                    // Sorted by host name, not by stJobID: the group page's
                    // Snapin History tab groups on this column, so the sort
                    // key decides the order the hosts appear in.
                    'order' => self::_hostNameOrder($classname),
                    'formatter' => function ($d, $row) use ($snapinTaskHost) {
                        $tmphost = $snapinTaskHost($d);
                        if (!$tmphost) {
                            return '';
                        }
                        return '<a href="../management/index.php?node=host&'
                            . 'sub=edit&id='
                            . $tmphost->get('id')
                            . '">'
                            . '(' . $tmphost->get('id') . ') - ' . $tmphost->get('name')
                            . '</a>';
                    }
                ];
                $columns[] = self::relColumn(
                    $scope,
                    'stState',
                    'taskstateicon',
                    'taskstate',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'taskstate', $d)->get('icon');
                    }
                );
                $columns[] = self::relColumn(
                    $scope,
                    'stState',
                    'taskstatename',
                    'taskstate',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'taskstate', $d)->get('name');
                    }
                );
                $columns[] = self::relColumn(
                    $scope,
                    'stSnapinID',
                    'snapinID',
                    'Snapin',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'Snapin', $d)->get('id');
                    }
                );
                $columns[] = self::relColumn(
                    $scope,
                    'stSnapinID',
                    'snapinname',
                    'Snapin',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'Snapin', $d)->get('name');
                    },
                    // Every task of a deleted snapin reads as blank. The
                    // table is not joined, so the sort reads it.
                    '(SELECT `sName` FROM `snapins` '
                        . 'WHERE `sID` = `snapinTasks`.`stSnapinID`)'
                );
                $columns[] = self::relColumn(
                    $scope,
                    'stSnapinID',
                    'snapinLink',
                    'Snapin',
                    function ($d, $row) use ($scope) {
                        if (!$d) {
                            return Route::EMPTY_CELL;
                        }
                        return '<a href="../management/index.php?node=snapin&'
                            . 'sub=edit&id='
                            . $d
                            . '">'
                            . '(' . $d . ') - ' . self::rel($scope, 'Snapin', $d)->get('name')
                            . '</a>';
                    }
                );
                $columns[] = [
                    'db' => 'stCheckinDate',
                    'dt' => 'diff',
                    // It sorts by the start time, not by the duration.
                    'nogroup' => true,
                    'formatter' => function ($d, $row) {
                        $start = $d;
                        $end = $row['stCompleteDate'];
                        // An unfinished run has no duration (#3744).
                        if (!self::validDate($start) || !self::validDate($end)) {
                            return '';
                        }
                        return self::diff($start, $end);
                    }
                ];
                break;
            case 'tasklog':
                // The host and group imaging-history tabs read this class
                // since imagingLog was retired (ADR 0022 decision 3), and a
                // raw taskStateID is not something to put on a page.
                //
                // Resolved per id and memoized, the $storageGroups pattern
                // below: a row's state is one of a handful of values, so the
                // whole grid costs at most that many lookups.
                $taskStates = [];
                $columns[] = [
                    'db' => 'taskStateID',
                    'dt' => 'statename',
                    'formatter' => function ($d) use (&$taskStates) {
                        $id = (int)$d;
                        if (!isset($taskStates[$id])) {
                            $taskStates[$id] = (new TaskState($id))
                                ->get('name');
                        }
                        return $taskStates[$id] ?: Route::EMPTY_CELL;
                    }
                ];
                // ADR 0023 item 5: the one-line "what happened" the activity
                // viewer shows, in the same output column every source uses.
                $columns[] = [
                    'dt' => 'summary',
                    'formatter' => function ($d, $row) use (
                        $scope,
                        &$taskStates,
                        $classname
                    ) {
                        // An error or warning row already IS a sentence
                        // somebody wrote for a person to read (the FOS report
                        // endpoint's message), so it is used as it stands.
                        // Only a state row has to be assembled.
                        // The text of a completed state row is only the image
                        // source of a deploy (#3129): it names no host, image
                        // or state, so that row is assembled too.
                        $text = isset($row['logText']) ? (string)$row['logText'] : '';
                        $isState = TaskLog::TYPE_STATE === ($row['logType'] ?? '');
                        $completed = $isState
                            && (int)self::getCompleteState() === (int)($row['taskStateID'] ?? 0);
                        // Any other text of a state row (a firmware result, a
                        // copy that is not verified) follows the assembled line.
                        $detail = $isState && !$completed && '' !== $text ? '. ' . $text : '';
                        if ('' !== $text && !$isState) {
                            return $text;
                        }
                        $host = self::_hostLabel(
                            $scope,
                            isset($row['logHostID']) ? $row['logHostID'] : 0,
                            $row,
                            $classname
                        );
                        $what = isset($row['logTaskTypeName'])
                            ? (string)$row['logTaskTypeName']
                            : '';
                        $image = isset($row['logImageName'])
                            ? (string)$row['logImageName']
                            : '';
                        $stateId = isset($row['taskStateID'])
                            ? (int)$row['taskStateID']
                            : 0;
                        if (!isset($taskStates[$stateId])) {
                            $taskStates[$stateId] = (new TaskState($stateId))->get('name');
                        }
                        // An unresolvable state renders as a word, not as
                        // nothing. The `statename` column can afford an
                        // EMPTY_CELL because it sits beside other columns;
                        // this one IS the activity viewer's only content
                        // column for this source, so an empty string here is
                        // a row that renders and says nothing at all. Same
                        // stance as _userTrackingAction()'s unknown arm.
                        $state = (string)$taskStates[$stateId];
                        if ('' === $state) {
                            $state = _('Unknown');
                        }
                        if ('' === $what) {
                            // Nothing to say beyond the state. Rows written
                            // before schema 341 backfilled the type name are
                            // the case, and there is no way to recover it.
                            return $state . $detail;
                        }
                        // Spelled out per shape rather than assembled from
                        // fragments: a format string built from a variable
                        // never reaches the catalog.
                        if ('' !== $image && '' !== $host) {
                            return sprintf(
                                _('%1$s of %2$s on %3$s: %4$s'),
                                $what,
                                $image,
                                $host,
                                $state
                            ) . $detail;
                        }
                        if ('' !== $host) {
                            return sprintf(
                                _('%1$s on %2$s: %3$s'),
                                $what,
                                $host,
                                $state
                            ) . $detail;
                        }
                        return sprintf(_('%1$s: %2$s'), $what, $state) . $detail;
                    }
                ];
                break;
            case 'storagegroup':
                // Each formatter resolves the row's OWN group.
                //
                // They used to share one `new StorageGroup()` threaded
                // between them by reference: the enablednodes formatter did
                // ->set('id', $row['ngID'])->load(), and the masternode
                // formatter then called getMasterStorageNode() on whatever
                // that had left behind.
                //
                // That was not merely an ordering dependency. set()/load() on
                // an object that has already loaded a DIFFERENT group does
                // not clear what it resolved for the previous one, so from
                // the second row onwards both columns answered about the
                // FIRST group. On the lab, three groups whose real members
                // are [1], [3,2] and [] all reported enablednodes [1] and
                // DefaultMember as their master node. The wrong answer is a
                // real node name, so the grid looked right.
                //
                // Memoized per group id -- the $snapinTaskHost pattern a few
                // cases above -- with a fresh object per id, so each group is
                // loaded once and answers about itself. Same load() call as
                // before, deliberately: loadMany() through primeRel() leaves
                // a group in a state getMasterStorageNode() answers
                // differently on, so priming here would trade one wrong
                // answer for another.
                $storageGroups = [];
                $groupFor = function ($id) use (&$storageGroups) {
                    $id = (int) $id;
                    if (!isset($storageGroups[$id])) {
                        $storageGroups[$id] = (new StorageGroup())
                            ->set('id', $id)
                            ->load();
                    }
                    return $storageGroups[$id];
                };
                $columns[] = [
                    'dt' => 'enablednodes',
                    'formatter' => function ($d, $row) use ($groupFor) {
                        return $groupFor($row['ngID'])->get('enablednodes');
                    }
                ];
                $columns[] = [
                    'dt' => 'masternode',
                    'formatter' => function ($d, $row) use ($scope, $groupFor) {
                        try {
                            $sn = $groupFor($row['ngID'])
                                ->getMasterStorageNode();
                        } catch (\Exception $e) {
                            // A group with no nodes has no master, and the
                            // list must still show the group.
                            $sn = new StorageNode();
                        }
                        // embed(), not getter(): this is a nested entity on
                        // a storagegroup LIST row, and the emitter can only
                        // strip its FTP credential if it is told what class
                        // it is. This one is the reason the registry exists
                        // -- the node's password used to reach anyone with
                        // storagegroup.view through this column.
                        return self::embed($scope, 'storagegroup', 'masternode', $sn);
                    }
                ];
                $columns[] = [
                    'db' => 'totalclients',
                    'dt' => 'totalclients',
                    'removeFromQuery' => true
                ];
                break;
            case 'storagenode':
                $columns[] = ['db' => 'ngID', 'dt' => 'storagegroupID'];
                $columns[] = ['db' => 'ngName', 'dt' => 'storagegroupName'];
                $columns[] = self::relColumn(
                    $scope,
                    'ngmID',
                    'clientload',
                    'StorageNode',
                    function ($d, $row) use ($scope) {
                        return self::rel($scope, 'StorageNode', $d)->getClientLoad();
                    }
                ) + ['nogroup' => true];
                $columns[] = self::relColumn(
                    $scope,
                    'ngmID',
                    'location_url',
                    'StorageNode',
                    function ($d, $row) use ($scope) {
                        $node = self::rel($scope, 'StorageNode', $d);
                        return sprintf(
                            '%s://%s/%s',
                            self::$httpproto,
                            // Bracket an IPv6 literal: URL host part.
                            self::urlHost($node->get('ip')),
                            $node->get('webroot')
                        );
                    }
                ) + ['nogroup' => true];
                /*$columns[] = [
                    'db' => 'ngmID',
                    'dt' => 'online',
                    'formatter' => function ($d, $row) {
                        return self::getClass('StorageNode', $d)->get('online');
                    }
                ];*/
                /*$columns[] = [
                    'db' => 'ngmID',
                    'dt' => 'logfiles',
                    'formatter' => function ($d, $row) {
                        return self::getClass('StorageNode', $d)->get('logfiles');
                    }
                ];*/
                break;
            case 'history':
                // ADR 0020 phase 4: the readable line, built at RENDER from
                // the structured columns phase 3 fills, so a row reads in
                // the language of whoever is looking at it rather than the
                // language of whoever triggered it.
                //
                // A separate output column rather than a new formatter on
                // `info`: `info` is `hText` and stays exactly what it was,
                // so anything reading the REST list keeps getting the stored
                // string, the search filter keeps matching real column text,
                // and a legacy row's prose is still reachable beside the
                // summary in the detail pane. "Readers switch" is what this
                // phase is; rewriting a field's meaning underneath its
                // consumers is not.
                //
                // Not orderable and not searchable, because it is not a
                // column: there is nothing in the database to ORDER BY or
                // LIKE against. `info` and `subjectLabel` are both still
                // real columns and both still searchable, which is where a
                // search for a message or an object name lands.
                //
                // PLAIN TEXT, not HTML. It shipped htmlspecialchars()'d and
                // every reader escapes again, so a host called `- fos-nfs`
                // read as `Task &quot;- fos-nfs&quot; (ID 140) was saved` in
                // the grid and in the detail modal. `info`, `createdBy` and
                // `ip` beside it were never escaped here, so the escape was
                // also the odd one out. The contract for every data column
                // in this list is: the API returns text, the renderer
                // escapes -- which is what registerExportTable(), the audit
                // grid and the activity grid all already do. A column that
                // deliberately emits markup (hostLink above) escapes its own
                // interpolations instead.
                $columns[] = [
                    'dt' => 'summary',
                    'formatter' => function ($d, $row) {
                        return self::_historySummary($row);
                    }
                ];
                break;
            case 'usertracking':
                $columns[] = [
                    'db' => 'utUserName',
                    'dt' => 'username',
                    'formatter' => function ($d, $row) {
                        return (string)$d;
                    }
                ];
                $columns[] = self::relColumn(
                    $scope,
                    'utHostID',
                    'hostname',
                    'Host',
                    function ($d, $row) use ($scope, $classname) {
                        return self::_hostLabel($scope, $d, $row, $classname);
                    },
                    self::_hostNameOrder($classname)
                );
                $columns[] = [
                    'db' => 'utAction',
                    'dt' => 'action',
                    'formatter' => function ($d, $row) {
                        // An unrecognized code renders as itself, so this can
                        // carry a value written by an endpoint. Plain text
                        // like every other data column -- see the note on
                        // `summary` below.
                        return self::_userTrackingAction($d);
                    }
                ];
                // ADR 0023 item 5: the one-line "what happened" the activity
                // viewer shows, in the same output column every source uses.
                $columns[] = [
                    'dt' => 'summary',
                    'formatter' => function ($d, $row) use ($scope, $classname) {
                        $who = isset($row['utUserName'])
                            ? (string)$row['utUserName']
                            : '';
                        $host = self::_hostLabel(
                            $scope,
                            isset($row['utHostID']) ? $row['utHostID'] : 0,
                            $row,
                            $classname
                        );
                        $action = self::_userTrackingAction(
                            isset($row['utAction']) ? $row['utAction'] : ''
                        );
                        // Both halves are optional in practice: a service
                        // start has no person, and a row whose host was
                        // deleted before phase 3 has no name to fall back
                        // on. Each msgid is spelled out because a format
                        // string built from a variable never reaches the
                        // catalog.
                        if ('' !== $who && '' !== $host) {
                            return sprintf(
                                _('%1$s: %2$s on %3$s'),
                                $action,
                                $who,
                                $host
                            );
                        }
                        if ('' !== $host) {
                            return sprintf(_('%1$s on %2$s'), $action, $host);
                        }
                        if ('' !== $who) {
                            return sprintf(_('%1$s: %2$s'), $action, $who);
                        }
                        return $action;
                    }
                ];
                break;
            case 'plugin':
                $columns[] = [
                    'dt' => 'hash',
                    'formatter' => function ($d, $row) {
                        return md5($row['pName']);
                    }
                ];
        }
        return $columns;
    }
    /**
     * Presents the equivalent of a page's list all but only returns count.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Override php://input to blank.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return array `total`, the matching row count
     */
    public static function count(
        ReadScope $scope,
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // GH-707: only recordsFiltered is wanted, so tell listem() to
        // answer with the count queries alone.
        $scope->countOnly = true;
        try {
            $data = self::listem($scope, $class, $whereItems, $inputoverride, $operator, $orderby);
        } finally {
            $scope->countOnly = false;
        }
        return ['total' => $data['recordsFiltered']];
    }
    /**
     * Instantiates one of $validClasses by its bare route name.
     *
     * The route binds `:class` from a URL segment matched against
     * $validClasses, so what arrives here is a bare lowercase name -- 'host',
     * not 'FOG\Items\Host'. `new $string` resolves from the global namespace,
     * where core no longer is (ADR 0013 §2), so the name has to be qualified
     * before it is instantiated.
     *
     * Qualifying at DISPATCH instead would be wrong, which is why this sits
     * here and not in runMatches(). The same $class is an identifier as well
     * as a class reference: every caller below computes
     * `$classname = strtolower($class)` first, and that string feeds
     * listem()'s validation against $validClasses, the emit class, the HTML
     * name=/id= attributes, and Authorization::resolveApiPermission().
     * $validClasses holds bare lowercase names, and 'fog\items\host' is not
     * a member of it -- the same trap FOGManagerController's __construct
     * documents. So the bare name stays the identifier and only the
     * instantiation is qualified.
     *
     * Not used by the `new $class($id)` call in edit() that follows a
     * successful save(). By that point $class holds the saved OBJECT, not its
     * name, and `new $object` is alias-independent already.
     *
     * @param string $class the bare class name the route matched
     * @param mixed  $id    the id to construct with, or null for an empty one
     *
     * @return object
     */
    public static function _newEntity(string $class, $id = null)
    {
        $fqcn = self::qualify($class);

        return null === $id ? new $fqcn() : new $fqcn($id);
    }
    /**
     * Displays the individual item.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return mixed The serialized entity
     */
    public static function indiv(ReadScope $scope, $class, $id)
    {
        // First, before any nested read of the same class (#2719).
        $ownerScope = $scope->takeOwnerRead($class);
        // The related rows this read reports are narrowed too (#2725).
        $narrowSet = $scope->beginNarrow($ownerScope);
        try {
            $classname = strtolower($class);
            // Recorded for printer(): a single-entity payload is flat and does
            // not name its own class.
            $scope->emitAs($classname);
            // ?fields= of the dispatched single GET only. Checked before the
            // entity is loaded, so an unknown key never reaches the database.
            if ($ownerScope && 'indiv' === $scope->queryRoute()) {
                RoutePrefixShim::_armFields($scope, $classname, 'single');
                // And the v1 shaping of the same dispatched read.
                RoutePrefixShim::_armV1($scope, 'single', $classname);
            }
            $class = self::_newEntity($class, $id);
            if ($class instanceof Host && $class->isMaintenanceOnly()) {
                $class = new Host();
            }
            RouteTasking::_requireFound($class, $ownerScope);
            // A row on another site's host or group reads as missing (#2719).
            if ($ownerScope) {
                RouteQuery::_assertReadRowInScope(
                    $class,
                    $classname,
                    self::_classVars($classname)
                );
            }
            RouteEntityWrite::_recordETag($scope, $class, $classname);
            // Before getter(), not after: getter() now asks wantsExpand()
            // whether to build storagenode's images/snapinfiles, and reading
            // that before it is parsed answers "no" on every request. Nothing
            // else in getter() consults expansion state, and expandRelations()
            // below is unaffected by the move.
            $scope->parseExpand(RouteRequest::queryParam('expand'));
            $data = self::getter(
                $scope,
                $classname,
                $class
            );
            $data = self::expandRelations(
                $scope,
                $classname,
                $class,
                $data
            );
            $data = self::enrichPluginItems(
                $classname,
                $class,
                $data
            );
            // Here and not in getter(), which also makes an embedded image.
            if ('image' === $classname) {
                $id = (int)$class->get('id');
                $data['captureFacts'] = self::_captureFacts([$id => $class->get('engine')])[$id];
                $data['storagePoolID'] = $class->storagePoolID();
            }
            self::$HookManager->processEvent(
                'API_INDIVDATA_MAPPING',
                [
                    'data' => &$data,
                    'classname' => &$classname,
                    'class' => &$class
                ]
            );
            return $data;
        } finally {
            if ($narrowSet) {
                $scope->endNarrow();
            }
        }
    }
    /**
     * What the last capture of some images stored, as every API version answers
     * it. The schema is OpenAPI::captureFacts().
     *
     * @param array $engines The imaging engine of each image: id => engine.
     *
     * @return array id => facts
     */
    public static function _captureFacts(array $engines)
    {
        // An image that changed its engine can still have the facts of the old one.
        $disks = CaptureFacts::forImages(array_keys(array_diff($engines, [ImagingEngine::WIM])));
        $facts = [];
        foreach (array_keys($engines) as $id) {
            $facts[$id] = ['known' => isset($disks[$id]), 'disks' => $disks[$id] ?? []];
        }

        return $facts;
    }
    /**
     * Flattens Plugin::activationBlockers() into one readable sentence.
     *
     * Shared by the two places that refuse an activation -- this route and
     * the plugin arm of edit() -- so a caller turning a plugin on gets the
     * same reason whichever way it asked. PluginManagementPage does the
     * identical join in _refuseBlocked(); it stays there because it throws
     * rather than answering, and this is the HTTP boundary.
     *
     * @param array $blockers name => reason, as activationBlockers returns.
     *
     * @return string
     */
    public static function _blockerReasons(array $blockers)
    {
        $reasons = [];
        foreach ($blockers as $name => $reason) {
            $reasons[] = sprintf('%s %s', $name, $reason);
        }
        return implode('; ', $reasons);
    }
    /**
     * Serializes one embedded entity and records what class it is.
     *
     * Every nested object in a payload goes through here. The recording is
     * the point: stripSensitivePayload() strips secrets at the emitter, and
     * to do that on a NESTED object it has to know that class. getter() is
     * the only code that knows -- so it says so here, once, beside the
     * embed itself, and the emitter reads it back out of the scope.
     *
     * The class is derived from the object rather than passed in, so an
     * embed cannot be registered under the wrong name and a new one cannot
     * be added without registering it at all.
     *
     * Non-objects answer [] rather than fataling. Several call sites here
     * guard the same case by hand today -- a snapin task whose job row is
     * gone resolves get('snapinjob') to a STRING and get() on that is fatal
     * (#895) -- and one guard in one place is easier to keep right than
     * five.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $parentClass Class of the entity being built.
     * @param string $key         Key the child is stored under.
     * @param mixed  $obj         The related object, possibly not one.
     * @param bool   $useGetter   Shape the child with getter() rather than
     *                            its plain get(); matches what each call
     *                            site did before.
     *
     * @return array The serialized child.
     */
    protected static function embed(ReadScope $scope, $parentClass, $key, $obj, $useGetter = false)
    {
        if (!is_object($obj) || !$obj instanceof FOGController) {
            return [];
        }
        $child = strtolower(FOGCore::shortName($obj));
        $scope->nest($parentClass, $key, $child);
        if (!$useGetter) {
            return (array) $obj->get();
        }
        $data = self::getter($scope, $child, $obj);
        return is_array($data) ? $data : [];
    }
    /**
     * This is a commonizing element so list/search/getinfo
     * will operate in the same fashion.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname The name of the class.
     * @param object $class     The class to work with.
     *
     * @return object|array|null null when $class is not of $classname -- the
     *                           bare `return;` in the type guard below. The
     *                           docblock said object|array until GH-1442,
     *                           which is why nothing downstream ever tested
     *                           for the null it has always been able to
     *                           return.
     */
    public static function getter(ReadScope $scope, $classname, $class)
    {
        $scope->getterDepth++;
        try {
            // qualify() before the test, because $classname is the BARE
            // lowercase name ('storagenode') everything on this router speaks,
            // while the entity is FOG\Items\StorageNode. A class name held in
            // a string resolves from the GLOBAL namespace, so this guard only
            // ever passed while each file under src/ re-exported itself there
            // with class_alias(). Those aliases were retired (ADR 0013 §2) and
            // this guard was missed, so from that commit it was false for every
            // class: getter() returned null, and indiv() emitted `null` with a
            // 200 for EVERY single-entity GET. Silent, because returning null
            // from a serializer is indistinguishable from a serializer that ran.
            //
            // qualify() passes an unknown name through unchanged, so a plugin
            // class -- global-namespace by design (ADR 0009) -- still matches
            // itself, and so does an already-qualified name.
            $fqcn = self::qualify($classname);
            if (!$class instanceof $fqcn) {
                return null;
            }
            // The extras only. Every arm below used to end in an identical
            // `$data = FOGCore::fastmerge($class->get(), [...])`, fifteen
            // copies of the same two lines wrapped around the one part that
            // differs, and the default arm was the same call with nothing to
            // add. Each arm now names only what it contributes and the merge
            // happens once, so an arm cannot forget to merge, cannot merge
            // the wrong object, and reads as the list of extra keys it is.
            //
            // The switch STAYS a switch. Turning fifteen arms into fifteen
            // per-class methods is the shape docs/route-listem-plan.md
            // rejected for the column table -- "abstraction for its own
            // sake" -- and the reasoning carries over unchanged: they are
            // single-call-site bodies dispatched on one variable.
            // Read the object BEFORE the switch, not after it. Each arm
            // used to call fastmerge($class->get(), [...]), and PHP
            // evaluates that first argument before the extras -- so the
            // snapshot was taken before the arm's own accessors ran. Some of
            // those accessors populate the object as a side effect:
            // Group::getHostCount() leaves `hosts` on it, Snapin's arm
            // leaves `storagegroups`, and reading afterward silently added
            // both to the payload. Two extra keys on two entities, from a
            // change that only moved a merge.
            $base = $class->get();
            $serialExtras = [];
            switch ($classname) {
                case 'host':
                    // One decoder for every stored shape (#2831).
                    $pass = FOGCore::decodeStoredText($class->get('ADPass'));
                    $productKey = FOGCore::decodeStoredText(
                        $class->get('productKey')
                    );
                    $serialExtras = [
                        'ADPass' => $pass,
                        'productKey' => $productKey,
                        'hostalo' => self::embed(
                            $scope,
                            $classname,
                            'hostalo',
                            $class->get('hostalo')
                        ),
                        'inventory' => self::embed(
                            $scope,
                            $classname,
                            'inventory',
                            $class->get('inventory'),
                            true
                        ),
                        'image' => self::embed(
                            $scope,
                            $classname,
                            'image',
                            $class->get('imagename')
                        ),
                        'imagename' => $class->getImageName(),
                        // Both spellings, for the same reason imagename
                        // sits beside image: a caller wanting to know
                        // what a host IS should not have to reach into a
                        // nested object for a one-word answer, and a
                        // caller wanting the row can still have it.
                        'arch' => self::embed(
                            $scope,
                            $classname,
                            'arch',
                            $class->get('arch')
                        ),
                        'archname' => $class->getArch()->get('name'),
                        'primac' => $class->get('mac')->__toString(),
                        'macs' => $class->getMyMacs(),
                    ];
                    break;
                case 'inventory':
                    $serialExtras = ['memory' => $class->getMem()];
                    break;
                case 'group':
                    $serialExtras = ['hostcount' => $class->getHostCount()];
                    break;
                case 'hardwaremodelrule':
                    $serialExtras = [
                        'conditions' => HardwareModelRule::otherConditions($base['conditions'] ?? null)
                    ];
                    break;
                case 'image':
                    $serialExtras = [
                        'os' => self::embed(
                            $scope,
                            $classname,
                            'os',
                            $class->get('os')
                        ),
                        'imagepartitiontype' => self::embed(
                            $scope,
                            $classname,
                            'imagepartitiontype',
                            $class->get('imagepartitiontype')
                        ),
                        'imagetype' => self::embed(
                            $scope,
                            $classname,
                            'imagetype',
                            $class->get('imagetype')
                        ),
                        'imagetypename' => $class->getImageType()->get('name'),
                        'imageparttypename' => $class->getImagePartitionType()->get(
                            'name'
                        ),
                        'arch' => self::embed(
                            $scope,
                            $classname,
                            'arch',
                            $class->get('arch')
                        ),
                        'archname' => $class->getArch()->get('name'),
                        'osname' => $class->getOS()->get('name'),
                        'storagegroupname' => $class->getStorageGroup()->get('name')
                    ];
                    break;
                case 'snapin':
                    $serialExtras = ['storagegroupname' => $class->getStorageGroup()->get('name')];
                    break;
                case 'storagenode':
                    $extra = [
                        'online' => $class->get('online'),
                        //'logfiles' => $class->get('logfiles'),
                        'storagegroup' => self::embed(
                            $scope,
                            $classname,
                            'storagegroup',
                            $class->get('storagegroup')
                        ),
                        'location_url' => sprintf(
                            '%s://%s/%s',
                            self::$httpproto,
                            // An IPv6 node address needs brackets in a URL.
                            self::urlHost($class->get('ip')),
                            $class->get('webroot')
                        )
                    ];
                    /*
                     * images/snapinfiles/logfiles are not columns. Each one
                     * is an outbound HTTP GET to status/getfiles.php on that
                     * node, so serializing a node used to cost two round
                     * trips to a machine that may be down -- paid by every
                     * caller, including ones that never look at the answer.
                     * FOGMulticastManager re-reads its master nodes every
                     * MULTICASTSLEEPTIME (10s), and the storagegroup grid
                     * serializes a master node per row.
                     *
                     * logfiles was already commented out for exactly this
                     * cost, which is the tell that the other two should have
                     * been opt-in rather than deleted a third time. Left
                     * commented as it was; making it an expand token is a
                     * separate decision from stopping the fan-out.
                     *
                     * images and snapinfiles are still reachable, by
                     * ?expand=images,snapinfiles or ?expand=all. Callers that
                     * want the objects rather than the payload are unaffected:
                     * the UI reads them off StorageNode itself
                     * ($StorageNode->get('snapinfiles') in
                     * snapinmanagement.page.php), which never went through
                     * this serializer.
                     */
                    if ($scope->wantsExpand('images')) {
                        $extra['images'] = $class->get('images');
                    }
                    if ($scope->wantsExpand('snapinfiles')) {
                        $extra['snapinfiles'] = $class->get('snapinfiles');
                    }
                    $serialExtras = $extra;
                    break;
                case 'storagegroup':
                    $serialExtras = [
                        'totalsupportedclients' => $class->getTotalSupportedClients(),
                        'enablednodes' => $class->get('enablednodes'),
                        'allnodes' => $class->get('allnodes')
                    ];
                    break;
                case 'task':
                    // The edition of a task of one, never the image that
                    // holds its WIM file (#3571). The host that is loaded
                    // with a task has the image of the task too: the query
                    // joins the images table once.
                    $shownImage = WimEdition::shownImage($class);
                    $taskHost = $class->get('host');
                    if (WimEdition::isTask($class) && is_object($taskHost)) {
                        $taskHost = (clone $taskHost)->set('imagename', $shownImage);
                    }
                    $serialExtras = [
                        'imageID' => RouteFieldPolicy::shownValue($classname, $class, 'imageID'),
                        'image' => self::embed(
                            $scope,
                            $classname,
                            'image',
                            $shownImage
                        ),
                        'host' => self::embed(
                            $scope,
                            $classname,
                            'host',
                            $taskHost,
                            true
                        ),
                        'type' => self::embed(
                            $scope,
                            $classname,
                            'type',
                            $class->get('type')
                        ),
                        'state' => self::embed(
                            $scope,
                            $classname,
                            'state',
                            $class->get('state')
                        ),
                        'storagenode' => self::embed(
                            $scope,
                            $classname,
                            'storagenode',
                            $class->get('storagenode')
                        ),
                        'storagegroup' => self::embed(
                            $scope,
                            $classname,
                            'storagegroup',
                            $class->get('storagegroup')
                        )
                    ];
                    break;
                case 'plugin':
                    $serialExtras = ['hash' => md5($class->get('name'))];
                    break;
                case 'snapintask':
                    // Same trap as the snapin task LIST (see the snapintask
                    // case in the column setup above): a task whose job is
                    // gone resolves get('snapinjob') to a STRING, and get()
                    // on that is a fatal. Here it takes out the single-record
                    // GET -- and, because create() returns the new record
                    // through this same expansion, the create response too,
                    // which is how it was found.
                    //
                    // The relation is dropped entirely when the job is not there, rather
                    // than substituted with an empty SnapinJob. An empty one is
                    // still an instanceof, so getter() accepts it and runs the
                    // 'snapinjob' expansion below -- which dereferences that
                    // job's own state and fatals in turn. Guarding here and
                    // handing the failure downstream just moves it.
                    //
                    // Same for the snapin: a task can outlive it (one whose job
                    // is intact is deliberately not swept by schema step 318).
                    //
                    // Refs https://github.com/FOGProject/fogproject/issues/895
                    $snapinjob = $class->get('snapinjob');
                    $hasJob = is_object($snapinjob) && $snapinjob->isValid();
                    $sj = $hasJob
                        ? new SnapinJob($snapinjob->get('id'))
                        : null;
                    $host = $hasJob
                        ? new Host($snapinjob->get('hostID'))
                        : null;
                    $snapin = $class->get('snapin');
                    $serialExtras = [
                        'snapin' => self::embed(
                            $scope,
                            $classname,
                            'snapin',
                            $snapin
                        ),
                        'snapinjob' => self::embed(
                            $scope,
                            $classname,
                            'snapinjob',
                            $sj,
                            true
                        ),
                        'host' => self::embed(
                            $scope,
                            $classname,
                            'host',
                            $host,
                            true
                        ),
                        'state' => self::embed(
                            $scope,
                            $classname,
                            'state',
                            $class->get('state')
                        )
                    ];
                    break;
                case 'snapinjob':
                    // Reached through getter() from the snapintask case above
                    // as well as directly, so it has to stand up to a job that
                    // does not resolve: an unloadable state comes back as a
                    // string, and this was the fatal left over once the
                    // snapintask case stopped throwing on its own.
                    // Refs https://github.com/FOGProject/fogproject/issues/895
                    $sjState = $class->get('state');
                    $serialExtras = [
                        'host' => self::embed(
                            $scope,
                            $classname,
                            'host',
                            $class->get('host'),
                            true
                        ),
                        'state' => self::embed(
                            $scope,
                            $classname,
                            'state',
                            $sjState
                        )
                    ];
                    break;
                case 'usertracking':
                    // getter() is safe on its own -- it returns early unless
                    // it is handed the right kind of object -- but the bare
                    // hostname dereference beside it is not, and a login
                    // record can outlive the host it was recorded against.
                    // No such row exists on the box this was written against,
                    // so this is the guard being made consistent rather than a
                    // reproduced failure.
                    // Refs https://github.com/FOGProject/fogproject/issues/895
                    $utHost = $class->get('host');
                    $serialExtras = [
                        'host' => self::embed(
                            $scope,
                            $classname,
                            'host',
                            $utHost,
                            true
                        ),
                        'hostname' => is_object($utHost)
                            ? $utHost->get('name')
                            : ''
                    ];
                    break;
                case 'multicastsession':
                    $mcImage = self::embed(
                        $scope,
                        $classname,
                        'image',
                        $class->get('imagename')
                    );
                    // A session with no image, or one whose image row is gone,
                    // embedded an Image with every field null, which the
                    // document does not describe. v1 sends the empty string
                    // the list sends: the test is whether the embedded image
                    // exists (its id), not what the session's image id says.
                    // Unversioned keeps the embedded object.
                    if (Problem::$strict && empty($mcImage['id'])) {
                        $mcImage = '';
                    }
                    $serialExtras = [
                        'imageID' => $class->get('image'),
                        'image' => $mcImage,
                        'state' => self::embed(
                            $scope,
                            $classname,
                            'state',
                            $class->get('state')
                        )
                    ];
                    // From the SNAPSHOT, not from the merged payload: this
                    // used to run after the merge, and there is no merged
                    // payload inside the switch any more. Equivalent because
                    // `imagename` comes from the object's own fields and no
                    // arm puts it back -- the embed above reads the object,
                    // not this array -- so dropping it before the merge and
                    // dropping it after reach the same payload.
                    unset($base['imagename']);
                    break;
                case 'scheduledtask':
                    // Lifted out of the nested ternaries it used to be: the
                    // key and the object have to agree, and embed() has to be
                    // told the key it is registering under.
                    $stGroupBased = $class->isGroupBased();
                    $stKey = $stGroupBased ? 'group' : 'host';
                    $stObj = $stGroupBased
                        ? $class->getGroup()
                        : $class->getHost();
                    $serialExtras = [
                        $stKey => self::embed(
                            $scope,
                            $classname,
                            $stKey,
                            $stObj,
                            true
                        ),
                        'tasktype' => self::embed(
                            $scope,
                            $classname,
                            'tasktype',
                            $class->getTaskType()
                        )
                    ];
                    // getTime() runs FOGCron::parse(), which throws on a bad
                    // stored row; report no run time rather than fail the
                    // call. Evaluated after the embeds, as it always was.
                    try {
                        $stRuntime = $class->getTime();
                    } catch (\InvalidArgumentException $e) {
                        $stRuntime = null;
                    }
                    $serialExtras['runtime'] = $stRuntime;
                    break;
                case 'tasktype':
                    $serialExtras = [
                        'isSnapinTasking' => $class->isSnapinTasking(),
                        'isSnapinTask' => $class->isSnapinTask(),
                        'isImagingTask' => $class->isImagingTask(),
                        'isCapture' => $class->isCapture(),
                        'isDeploy' => $class->isDeploy(),
                        'isInitNeeded' => $class->isInitNeededTasking(),
                        'initIDs' => $class->isInitNeededTasking(true),
                        'isMulticast' => $class->isMulticast(),
                        'isDebug' => $class->isDebug()
                    ];
                    break;
            }
            // count(), not a truthiness test: the default path has no extras
            // and must stay a bare get(), byte for byte. fastmerge() with an
            // empty second operand is not asserted anywhere to be identical
            // to not calling it, and this is not the commit to find out.
            $data = count($serialExtras)
                ? FOGCore::fastmerge($base, $serialExtras)
                : $base;
            self::$HookManager->processEvent(
                'API_GETTER',
                [
                    'data' => &$data,
                    'classname' => &$classname,
                    'class' => &$class
                ]
            );
            // NOTHING is stripped here. Secrets come out at the emitter,
            // once, and that is the whole of the rule -- printer() says so
            // for lists and it now holds for single entities and for every
            // nested object as well.
            //
            // It used to strip tier 2 here, because the emitter keyed off
            // the payload's '_lang' stamp and so read a storagenode nested
            // in a storagegroup row as a storagegroup, which is to say not
            // at all. That fixed the nesting in the wrong layer and cost
            // twice:
            //
            //   - it only ever covered embeds built by recursing into
            //     getter(). The 14 that were a plain ->get() -- task's
            //     storagenode among them -- were stripped at no level, and
            //     GET /task/{id} returned the node's FTP password and the
            //     host's client token in the clear.
            //   - it made getItem() and getList() disagree. getList() reads
            //     listem()'s rows before the emitter and so sees everything;
            //     getItem() came through here and saw a redacted object. The
            //     replicator asked getItem() for the node it was about to
            //     send to and got no password, so every transfer was refused
            //     at login and blamed on the admin's stored credential.
            //
            // embed() records what class each nested object is instead, and
            // stripSensitivePayload() walks that on the way out. Internal
            // callers -- the daemons, the LDAP bind, the Product Keys report
            // -- get the whole object, consistently, whichever wrapper they
            // used to ask for it.
            return $data;
        } finally {
            $scope->getterDepth--;
        }
    }
    /**
     * Declarative per-class relation map driving ?expand. Each entry:
     *   token => ['class' => <target>, 'many' => bool, 'field' => <accessor>]
     * where <accessor> is a get() key returning either a related object
     * (many=false) or an array of integer ids (many=true).
     *
     * Only relations whose target getter does NOT re-embed the parent are
     * listed, so expansion is inherently free of back-references.
     *
     * Public so OpenAPI::document() can offer ?expand only where a map
     * exists (GH-1953).
     *
     * @param string $classname The entity being serialized.
     *
     * @return array
     */
    public static function relationMap($classname)
    {
        $maps = [
            'host' => [
                'image' => [
                    'class' => 'image',
                    'many' => false,
                    'field' => 'imagename',
                ],
                'snapins' => [
                    'class' => 'snapin',
                    'many' => true,
                    'field' => 'snapins',
                ],
                'printers' => [
                    'class' => 'printer',
                    'many' => true,
                    'field' => 'printers',
                ],
                'groups' => [
                    'class' => 'group',
                    'many' => true,
                    'field' => 'groups',
                ],
                'modules' => [
                    'class' => 'module',
                    'many' => true,
                    'field' => 'modules',
                ],
            ],
        ];
        return $maps[$classname] ?? [];
    }
    /**
     * Additively inlines requested related objects onto an already
     * serialized entity. Scalar foreign keys are preserved; expanded
     * objects are added under their relation token. One-to-many relations
     * become a capped array plus companion `<token>_total`/`<token>_truncated`
     * keys. Related objects are serialized one level deep (no further
     * expansion). Their secrets are removed at the emitter like every other
     * nested object's, via the class this records in the scope.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname The entity classname.
     * @param object $class      The loaded entity object.
     * @param array  $data       The serialized entity data.
     *
     * @return array
     */
    public static function expandRelations(ReadScope $scope, $classname, $class, $data)
    {
        if (!is_array($data) || !$scope->expandRequested()) {
            return $data;
        }
        if ($scope->expandDepth >= Route::EXPAND_MAX_DEPTH) {
            return $data;
        }
        $map = self::relationMap($classname);
        if (empty($map)) {
            return $data;
        }
        $scope->expandDepth++;
        foreach ($map as $token => $rel) {
            if (!$scope->wantsExpand($token)) {
                continue;
            }
            if (empty($rel['many'])) {
                $obj = $class->get($rel['field']);
                // A related object outside the caller's sites is left out
                // of a dispatched read (#2725).
                $id = $obj instanceof FOGController ? (int)$obj->get('id') : 0;
                if ($obj instanceof FOGController
                    && $obj->isValid()
                    && in_array(
                        $id,
                        self::_narrowRelatedIDs($scope, $rel['class'], [$id]),
                        true
                    )
                ) {
                    $g = self::getter($scope, $rel['class'], $obj);
                    if (is_array($g)) {
                        // Registered, not stripped. Same rule as embed():
                        // the emitter removes secrets, and it can only do
                        // that on a related object if it knows the class.
                        $scope->nest($classname, $token, $rel['class']);
                        $data[$token] = $g;
                    }
                }
                continue;
            }
            // Before the count and the cap, so `<token>_total` does not
            // tell how many were left out (#2725).
            $ids = self::_narrowRelatedIDs(
                $scope,
                $rel['class'],
                self::positiveIntIds((array)$class->get($rel['field']))
            );
            $total = count($ids);
            $truncated = false;
            if ($total > Route::EXPAND_MAX_ITEMS) {
                $ids = array_slice($ids, 0, Route::EXPAND_MAX_ITEMS);
                $truncated = true;
            }
            $items = [];
            // As above: the whole collection in one query rather than one per
            // member. This is the inner half of the cost -- a host expanded
            // with its macs, snapins and modules resolves every one of them
            // here.
            self::primeRel($scope, $rel['class'], $ids);
            foreach ($ids as $rid) {
                $robj = self::rel($scope, $rel['class'], $rid);
                if (!$robj->isValid()) {
                    continue;
                }
                $g = self::getter($scope, $rel['class'], $robj);
                if (is_array($g)) {
                    $scope->nest($classname, $token, $rel['class']);
                    $items[] = $g;
                }
            }
            $data[$token] = $items;
            $data[$token . '_total'] = $total;
            $data[$token . '_truncated'] = $truncated;
        }
        $scope->expandDepth--;
        return $data;
    }
    /**
     * Fires the API_PLUGIN_ITEMS event so plugins can inject their
     * associations into a namespaced `pluginItems` envelope without
     * clobbering core fields. Only invoked at the top level of a single
     * GET or of each list row (never on nested/related objects), which is
     * what keeps plugin back-references out of expanded children.
     *
     * @param string $classname The entity classname.
     * @param object $class      The loaded entity object.
     * @param array  $data       The serialized entity data.
     *
     * @return array
     */
    public static function enrichPluginItems($classname, $class, $data)
    {
        if (!is_array($data)) {
            return $data;
        }
        $pluginItems = [];
        self::$HookManager->processEvent(
            'API_PLUGIN_ITEMS',
            [
                'data' => &$data,
                'pluginItems' => &$pluginItems,
                'classname' => &$classname,
                'class' => &$class
            ]
        );
        if (!empty($pluginItems)) {
            $data['pluginItems'] = $pluginItems;
        }
        return $data;
    }
    /**
     * Returns only the ids of the class.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string      $class      The class to get list of.
     * @param array|false $whereItems The items to filter. On the /ids route
     *                                an empty array reads the filter from
     *                                the request body. Under getIds() it
     *                                means no filter. false always means no
     *                                filter and no body read.
     * @param string $getField   The field to get.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return array The ids under `data`
     */
    public static function ids(
        ReadScope $scope,
        $class,
        $whereItems = [],
        $getField = 'id',
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // First, before any nested read of the same class (#2719).
        $ownerScope = $scope->takeOwnerRead($class);
        if (empty($operator)) {
            $operator = 'AND';
        }
        $data = [];
        $classname = strtolower($class);
        $classVars = self::_classVars($class);
        // An internal getIds() call gets exactly the filter and column it
        // asked for. Only the /ids route reads them from the body. GH-2203.
        $fromRequest = !$scope->isInternalRead();
        $vars = $fromRequest ? RouteRequest::_requestBody() : null;
        if ($fromRequest) {
            $classVars = RouteFieldPolicy::withShownSql($classname, $classVars);
        }

        if (empty($orderby)) {
            $orderby = 'name';
        }

        $whereItems = RouteQuery::handleWhereItems($whereItems, $class);
        RouteQuery::_refuseOperators($whereItems);
        if ($fromRequest
            && false !== $whereItems
            && count($whereItems ?: []) < 1
        ) {
            $whereItems = RouteListing::getsearchbody($classname);
        }
        // The value oracle again -- see names(). Refused here rather
        // than dropped per row, because this route projects $getField
        // and nothing else: on the default /setting/ids the setting NAME
        // is not in the result at all, so there is no row to ask
        // isSensitiveSetting() about. Refusing costs a caller nothing --
        // /setting?filter=value=<x> still answers, with the credential
        // rows removed.
        //
        // Run on the FINAL filter, after the body is merged: a body
        // {"value":"a*","getField":"name"} is a LIKE prefix oracle that
        // reads a credential one character at a time if it is only
        // checked on the URL filter.
        //
        // SAPI-gated exactly like the sensitive-getField refusal below:
        // the answer to a throw exits, and a daemon that exits is a restart
        // loop. Off-request this returns no rows and logs, fail-closed.
        if ('setting' === $classname
            && is_array($whereItems)
            && array_key_exists('value', $whereItems)
        ) {
            if ('cli' === PHP_SAPI) {
                self::error(
                    'Route::ids: refusing a setting filter on value.'
                    . ' Returning no rows.'
                );
                // The same `data` envelope the success path emits, so
                // ids() has exactly one output shape and getIds() has
                // exactly one thing to unwrap.
                return ['data' => []];
            }
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    [
                        'error' => _('Cannot filter setting ids on: value')
                    ]
                )
            );
        }
        if (isset($vars->getField) && $vars->getField) {
            $getField = $vars->getField;
        }
        // Same empty-identifier trap as an unknown filter key, but on the
        // selected column: getField is a URL segment ("/ids/id=1/name")
        // or a JSON body field, so an unrecognized value compiled to
        // `SELECT `` FROM ...` and returned HTTP 200 with [].
        //
        // Only answered when actually serving a request. Unlike a filter
        // key -- which handleWhereItems() vets on the string form alone,
        // so only ever for request input -- getField reaches here from
        // the services and from FOGController's association helper,
        // which passes it in a variable. The answer to a throw exits, so
        // refusing unconditionally would turn a bad field into a dead
        // daemon (cf. 2d199fa4b). Off-request, log and leave the
        // pre-existing rejected-query behavior alone.
        // $getField may be an array, in which case each row comes back as
        // a map of friendly name => value instead of a bare scalar. Only
        // ever passed internally -- a URL segment or JSON body can only
        // name one field -- but it is what lets a caller that needs two
        // columns together read them in one query rather than one query
        // per row. Refs GH-707.
        $getFields = (array)$getField;
        // A field the emitter would strip must not be SELECTable either.
        //
        // getField is request-supplied -- it is the last segment of
        // "/ids/id=1/name" -- and it names a column outright, so the only
        // check standing between a caller and any column of any class in
        // $validClasses was the databaseFields test below. That test says
        // the column exists, not that the caller may read it, and
        // stripSensitivePayload() cannot make up the difference: this
        // route answers with a bare array of scalars carrying no '_lang'
        // stamp, so the emitter resolves an empty classname and returns
        // the payload untouched. GET /host/ids/id=1/sec_tok therefore
        // handed a host's plaintext fog-client token -- and ADPass,
        // productKey, user.password, user.token -- to any caller holding
        // <entity>.view, the same permission as reading the list.
        //
        // Refused rather than dropped, matching _assertNoSensitiveFilter()
        // exactly: silently substituting a different column would answer a
        // question the caller did not ask. Same list, read the same way,
        // so a plugin's own declared secret is covered by construction.
        //
        // Deliberately before the existence test, so a sensitive field is
        // named as forbidden rather than as valid-but-refused, and so the
        // 'valid' hint below cannot advertise it.
        //
        // Gated on SAPI for the same reason the unknown-field branch
        // below is: the answer to a throw exits, and a daemon that exits is a
        // systemd restart loop (cf. 2d199fa4b). Both arms refuse -- what
        // differs is how. Serving a request answers 400. Off-request the
        // call returns an EMPTY result and logs, which is fail-closed
        // without ending the process; falling through the way the
        // unknown-field branch does would hand the secret back, and that
        // is the one outcome this must not have.
        //
        // No in-repo caller is affected. Every getIds()/ids() call site
        // was checked and the fields asked for are id, name, path,
        // snapinpath, hostID, ip, mac, userID, usergroupID, siteID,
        // storagegroupID, imageID, groupID, msID, isMaster, pending,
        // sslpath, trustedcidrs, grantroleID, clientIgnore, imageIgnore,
        // lastcheckin.
        //   grep -rn 'getIds(' --include=*.php packages/ /path/to/fog-plugins
        $blocked = array_intersect(
            $getFields,
            RouteFieldPolicy::unfilterableFields($classname)
        );
        if (count($blocked) > 0) {
            if ('cli' === PHP_SAPI) {
                self::error(
                    sprintf(
                        'Route::ids: refusing sensitive field(s) for %s: %s.'
                        . ' Returning no rows.',
                        $classname,
                        implode(', ', $blocked)
                    )
                );
                // The same `data` envelope the success path emits, so
                // ids() has exactly one output shape and getIds() has
                // exactly one thing to unwrap.
                return ['data' => []];
            }
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    [
                        'error' => sprintf(
                            _('Cannot select %s field(s): %s'),
                            $classname,
                            implode(', ', $blocked)
                        )
                    ]
                )
            );
        }
        foreach ($getFields as $field) {
            if (isset($classVars['databaseFields'][$field])) {
                continue;
            }
            if ('cli' === PHP_SAPI) {
                self::error(
                    sprintf(
                        'Route::ids: unknown field for %s: %s',
                        $classname,
                        $field
                    )
                );
            } else {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        [
                            'error' => sprintf(
                                _('Unknown field for %s: %s'),
                                $classname,
                                $field
                            ),
                            'valid' => array_keys(
                                (array)$classVars['databaseFields']
                            )
                        ]
                    )
                );
            }
        }

        $realFields = [];
        foreach ($getFields as $field) {
            $realFields[$field] = $classVars['databaseFields'][$field];
        }
        // A setting secret is per ROW, not per column, so `value` cannot
        // be refused above the way a host's sec_tok is. Select the
        // setting NAME beside it, drop every row isSensitiveSetting()
        // matches, then project only the fields the caller asked for.
        // The output shape is unchanged and an ordinary value still
        // answers. Off-request does the same: the row is dropped, and
        // the drop is logged. No sendResponse(), so a daemon never exits.
        $dropSensitive = 'setting' === $classname
            && isset($realFields['value']);
        $selectCols = array_values($realFields);
        if ($dropSensitive) {
            $selectCols[] = $classVars['databaseFields']['name'];
        }
        $select = [];
        foreach (array_unique($selectCols) as $column) {
            $select[$column] = '`' . $column . '`';
        }
        // The request reads another value than the column holds.
        foreach (array_intersect_key($classVars['shownSql'] ?? [], $realFields) as $field => $shown) {
            $select[$realFields[$field]] = $shown . ' AS `' . $realFields[$field] . '`';
        }
        $sql = 'SELECT '
            . implode(',', $select)
            . ' FROM `'
            . $classVars['databaseTable']
            . '`';

        // Object scope, in the query. This route answered server-wide
        // to anyone holding <entity>.view -- the same permission as
        // reading the list, which IS scoped -- so a site-scoped user
        // could enumerate every host id and name on the server in one
        // request.
        //
        // In the WHERE rather than over the results, and that is what
        // makes it work at all here: the boundary constrains ROWS, so it
        // is independent of which COLUMN the caller asked for. Filtering
        // the results would need the id, and this route need not return
        // one -- `/host/ids/id=1/name` answers with bare names.
        $sqlResult = RouteQuery::_buildSql(
            $sql,
            $classVars,
            $whereItems,
            false,
            $operator,
            $orderby,
            RouteQuery::_andWhere(
                RouteQuery::_requestScopeWhere(
                    $classname,
                    '`' . $classVars['databaseFields']['id'] . '`'
                ),
                // Not for getIds() (#2719, #3414). Qualified, so a hop
                // subquery cannot bind the column to its own table.
                $scope->ownerRuleOn($ownerScope)
                    ? RouteQuery::_ownerScopeWhere(
                        $classname,
                        $classVars,
                        $classVars['databaseTable']
                    )
                    : null
            )
        );

        // get() answers false when the query fails (a fresh database
        // during the schema step has no tables yet). `?: []` reads that
        // as an empty list; (array)false would be [false].
        $vals = self::$DB->query($sqlResult['sql'], [], $sqlResult['params'])->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        $dropped = 0;
        foreach ($vals as &$val) {
            if ($dropSensitive
                && RouteFieldPolicy::isSensitiveSetting(
                    (string)($val[$classVars['databaseFields']['name']] ?? '')
                )
            ) {
                $dropped++;
                unset($val);
                continue;
            }
            if (is_array($getField)) {
                $row = [];
                foreach ($realFields as $field => $real) {
                    $row[$field] = $val[$real];
                }
                $data[] = $row;
            } else {
                $data[] = $val[$realFields[$getField]];
            }
            unset($val);
        }
        if ($dropped > 0 && 'cli' === PHP_SAPI) {
            self::error(
                sprintf(
                    'Route::ids: dropped %d sensitive setting value(s).',
                    $dropped
                )
            );
        }
        // Wrapped in `data`, like every list route already is. See
        // OpenAPI::_rawArrayResponse() for why a bare top-level array
        // cannot be described to a code generator.
        // /api/v1 types each scalar by the column it came from
        // (scorecard row 13). The LAST statement, so it runs only after
        // the setting-value drop and both refusals above, and only for
        // the dispatched route: getIds() runs inside another read. A
        // two-column call answers rows, not scalars, and is internal.
        if ($ownerScope && !is_array($getField)) {
            RoutePrefixShim::_armV1(
                $scope,
                'ids',
                $classname,
                ['value' => $realFields[$getField] ?? ''],
                $classVars['databaseTable']
            );
        }
        return ['data' => $data];
    }
    /**
     * Resolves a related object for a grid cell, once per grid.
     *
     * GH-707: the per-row formatters in listem() each build a related object
     * from an id -- the host's image, a task's host, a snapin task's snapin,
     * a task state's icon. One object per row is one query per row, so a
     * 1000-row grid ran a thousand extra queries on top of its own, which is
     * what made a large task list hang the page. The same ids repeat over and
     * over down a column, so resolve each distinct one once.
     *
     * The cache lives only for the current listem() call -- see ReadScope::$relCache.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to resolve.
     * @param mixed  $id    The id to resolve it by.
     *
     * @return object
     */
    protected static function rel(ReadScope $scope, $class, $id)
    {
        $key = strtolower($class) . ':' . $id;
        if (!array_key_exists($key, $scope->relCache)) {
            $scope->relCache[$key] = self::getClass($class, $id);
        }
        return $scope->relCache[$key];
    }
    /**
     * Resolves a whole column's worth of related objects up front.
     *
     * rel() collapses repeats, but a column of distinct ids -- the host on
     * every row of a task list, say -- still costs one query per row. This is
     * the column's 'prime' callback: dataOutput() hands it the entire result
     * set before any formatter runs, so every id the column will ask for can
     * be fetched in a single query. Ids with no matching record are cached as
     * an empty object carrying the id, which is exactly the state a failed
     * load() leaves behind, so a stale reference still renders as it did and
     * still costs nothing. Refs GH-707.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to resolve.
     * @param array  $ids   The ids appearing in the column.
     *
     * @return void
     */
    protected static function primeRel(ReadScope $scope, $class, $ids)
    {
        $missing = [];
        foreach ((array) $ids as $id) {
            if (null === $id || '' === $id || (int) $id < 1) {
                continue;
            }
            $key = strtolower($class) . ':' . $id;
            if (array_key_exists($key, $scope->relCache)) {
                continue;
            }
            $missing[$key] = $id;
        }
        if (count($missing ?: []) < 1) {
            return;
        }
        $objects = self::getClass($class)->loadMany(array_values($missing));
        foreach ($missing as $key => $id) {
            $scope->relCache[$key] = isset($objects[$id]) ?
                $objects[$id] :
                self::getClass($class)->set('id', $id);
        }
    }
    /**
     * Loads the group memberships for a page of host rows.
     *
     * Two queries for the whole page: the membership rows, then the groups
     * themselves in the order assignment resolution walks them. Chips read
     * left to right in that order on purpose -- it is the order that decides
     * which group's grant lands first (ADR 0038 Decision 6), so the list
     * shows the precedence rather than hiding it behind alphabetical.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array  $hostIDs    The page's host ids, unsanitized.
     * @param string $scopeWhere The caller's group boundary as SQL, or ''.
     *
     * @return void
     */
    private static function _primeHostGroups(ReadScope $scope, $hostIDs, $scopeWhere = '')
    {
        $scope->hostGroupCache = [];
        $ids = [];
        foreach ((array) $hostIDs as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (!count($ids)) {
            return;
        }
        $rows = self::_rawRows(
            'SELECT `gmHostID`,`gmGroupID` FROM `groupMembers`'
            . ' WHERE `gmHostID` IN (' . implode(',', $ids) . ')'
        );
        $byHost = [];
        $groupIDs = [];
        foreach ($rows as $row) {
            $groupID = (int) $row['gmGroupID'];
            $byHost[(int) $row['gmHostID']][$groupID] = true;
            $groupIDs[$groupID] = $groupID;
        }
        if (!count($groupIDs)) {
            return;
        }
        $named = self::_rawRows(
            'SELECT `groupID`,`groupName` FROM `groups`'
            . ' WHERE `groupID` IN (' . implode(',', $groupIDs) . ')'
            . ($scopeWhere ? ' AND ' . $scopeWhere : '')
            // The order Assign\Resolver::_orderedGroupIDs() uses, stated the
            // same way for the same reason: groupID last so the sequence is
            // deterministic whether or not groupName's UNIQUE index is
            // actually on the disk (schema step 401).
            . ' ORDER BY `groupOrder`,`groupName`,`groupID`'
        );
        foreach ($named as $row) {
            $groupID = (int) $row['groupID'];
            foreach ($byHost as $hostID => $memberships) {
                if (!isset($memberships[$groupID])) {
                    continue;
                }
                $scope->hostGroupCache[$hostID][] = [
                    'id' => $groupID,
                    'name' => (string) $row['groupName']
                ];
            }
        }
    }
    /**
     * The primed memberships for one grid row.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $row The raw database row.
     *
     * @return array list of ['id' => int, 'name' => string]
     */
    private static function _hostGroups(ReadScope $scope, $row)
    {
        $hostID = isset($row['hostID']) ? (int) $row['hostID'] : 0;

        return $hostID > 0 && isset($scope->hostGroupCache[$hostID])
            ? $scope->hostGroupCache[$hostID]
            : [];
    }
    /**
     * Counts what every group on the grid page grants, in one query.
     *
     * ADR 0038 Decision 16a requirement 5. The four tables are the four
     * things a group grants under this ADR and the four FOG\Assign\Resolver
     * resolves -- snapins, printers, modules and power schedules. An image is
     * NOT among them: a group pushes an image onto its hosts imperatively
     * (Group::addImage), it does not grant one, so it is not a property of
     * the group to show.
     *
     * Power arrived after the other three and has to be counted DISTINCT.
     * The other three assoc tables hold one row per granted thing; a power
     * grant is one row per schedule, and two schedules on the same group are
     * two rows that mean two things -- so the count is of rows either way,
     * but the arm is written the same shape as its siblings deliberately, so
     * the next grant added here has an obvious template to copy.
     *
     * The strings are composed here rather than client-side because they are
     * translated, and the browser has no catalog. The renderer's job is to
     * escape them and wrap them in a badge.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $groupIDs The page's group ids, unsanitized.
     *
     * @return void
     */
    private static function _primeGroupGrants(ReadScope $scope, $groupIDs)
    {
        $scope->groupGrantCache = [];
        $ids = [];
        foreach ((array) $groupIDs as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (!count($ids)) {
            return;
        }
        $in = implode(',', $ids);
        // One UNION ALL rather than three round trips. Each arm is a plain
        // GROUP BY on the assoc table's leading index column, so none of
        // them reads a row it does not count.
        $kinds = [
            'snapin' => ['groupSnapinAssoc', 'gsaGroupID'],
            'software' => ['groupSoftwareAssoc', 'gswaGroupID'],
            // Bundles (#2707), after software: a bundle grants software,
            // snapins and printers as one unit.
            'bundle' => ['groupBundleAssoc', 'gbaGroupID'],
            'printer' => ['groupPrinterAssoc', 'gpaGroupID'],
            'module' => ['groupModuleAssoc', 'gmaGroupID'],
            'power' => ['groupPowerManagement', 'gpmGroupID']
        ];
        $selects = [];
        foreach ($kinds as $kind => $spec) {
            list($table, $col) = $spec;
            $selects[] = 'SELECT \'' . $kind . '\' AS `kind`,'
                . '`' . $col . '` AS `gid`,COUNT(*) AS `n`'
                . ' FROM `' . $table . '`'
                . ' WHERE `' . $col . '` IN (' . $in . ')'
                . ' GROUP BY `' . $col . '`';
        }
        $rows = self::_rawRows(implode(' UNION ALL ', $selects));
        // Bucketed by kind first so the badges come out in a fixed order --
        // snapins, printers, modules, power schedules -- whatever order the
        // UNION returns.
        $byKind = [];
        foreach ($rows as $row) {
            $gid = (int) $row['gid'];
            $n = (int) $row['n'];
            if ($gid > 0 && $n > 0) {
                $byKind[(string) $row['kind']][$gid] = $n;
            }
        }
        foreach ($kinds as $kind => $spec) {
            if (!isset($byKind[$kind])) {
                continue;
            }
            foreach ($byKind[$kind] as $gid => $n) {
                $scope->groupGrantCache[$gid][] = sprintf(
                    self::_grantLabel($kind, $n),
                    $n
                );
            }
        }
    }
    /**
     * The translated "%d snapins" label for one kind of grant.
     *
     * Split out because ngettext needs its two forms as literals for the
     * catalog extractor to find them; building the msgid from $kind would
     * leave every one of these untranslated in every language.
     *
     * @param string $kind One of snapin, software, bundle, printer, module, power.
     * @param int    $n    How many, for the plural form.
     *
     * @return string A format string taking one %d.
     */
    private static function _grantLabel($kind, $n)
    {
        switch ($kind) {
            case 'snapin':
                return ngettext('%d snapin', '%d snapins', $n);
            case 'software':
                // Had no case and fell through to the module label, so a
                // group's software count read "N modules".
                return ngettext('%d software', '%d software', $n);
            case 'bundle':
                return ngettext('%d bundle', '%d bundles', $n);
            case 'printer':
                return ngettext('%d printer', '%d printers', $n);
            case 'power':
                // "schedule" rather than "power", because the column already
                // reads as a list of what the group hands out and a bare
                // "2 power" is not a thing anyone would say.
                return ngettext(
                    '%d power schedule',
                    '%d power schedules',
                    $n
                );
            default:
                return ngettext('%d module', '%d modules', $n);
        }
    }
    /**
     * The primed grants for one grid row.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $row The raw database row.
     *
     * @return array list of translated strings, empty for a plain label
     *               group that grants nothing.
     */
    private static function _groupGrants(ReadScope $scope, $row)
    {
        $groupID = isset($row['groupID']) ? (int) $row['groupID'] : 0;

        return $groupID > 0 && isset($scope->groupGrantCache[$groupID])
            ? $scope->groupGrantCache[$groupID]
            : [];
    }
    /**
     * Reads the network names of a page of iPXE menu entries in one query.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $menuIDs The page's entry ids, unsanitized.
     *
     * @return void
     */
    private static function _primeMenuNetworks(ReadScope $scope, $menuIDs)
    {
        $scope->menuNetworkCache = [];
        $ids = [];
        foreach ((array) $menuIDs as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if (!count($ids)) {
            return;
        }
        $rows = self::_rawRows(
            'SELECT `pmsMenuID` AS `mid`,`nsName` AS `name`'
            . ' FROM `pxeMenuScopes`'
            . ' INNER JOIN `networkScopes` ON `nsID` = `pmsScopeID`'
            . ' WHERE `pmsMenuID` IN (' . implode(',', $ids) . ')'
            . ' ORDER BY `nsName`'
        );
        foreach ($rows as $row) {
            $scope->menuNetworkCache[(int) $row['mid']][] = (string) $row['name'];
        }
    }
    /**
     * The primed network names for one menu grid row.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $row The raw database row.
     *
     * @return array the names, empty for an entry shown on every network
     */
    private static function _menuNetworks(ReadScope $scope, $row)
    {
        $menuID = isset($row['pxeID']) ? (int) $row['pxeID'] : 0;

        return $menuID > 0 && isset($scope->menuNetworkCache[$menuID])
            ? $scope->menuNetworkCache[$menuID]
            : [];
    }
    /**
     * Runs one read and returns its rows.
     *
     * A failure returns no rows rather than throwing: this feeds a grid CELL,
     * and a column that cannot answer should leave itself blank rather than
     * take the whole list down. That is the opposite of Assign\Resolver,
     * which throws on the same shape of query -- and deliberately so, because
     * there a missing row is a grant silently not applied.
     *
     * @param string $sql The query. Built here, never from a request.
     *
     * @return array
     */
    private static function _rawRows($sql)
    {
        return self::_rowsOrNull($sql) ?? [];
    }
    /**
     * Runs one read for a caller that must tell a failure from no rows.
     *
     * @param string $sql The query. Built here, never from a request.
     *
     * @return array|null The rows, or null when the read failed.
     */
    public static function _rowsOrNull($sql)
    {
        $res = self::$DB->query($sql);
        if (false !== $res->error) {
            return null;
        }

        // A failed fetch makes get() answer false.
        $rows = $res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        return is_array($rows) ? $rows : null;
    }
    /**
     * Builds a grid column whose formatter resolves a related object.
     *
     * Pairs the formatter with the matching primeRel() call so the two can
     * never drift apart -- a formatter that reaches for a relation without a
     * primer is exactly the per-row query storm this exists to stop.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string   $real      The database column holding the id.
     * @param string   $dt        The output name for the column.
     * @param string   $relclass  The class the ids refer to.
     * @param callable $formatter The per-row formatter.
     * @param string   $order     Optional SQL to sort this column by, for
     *                            the case where sorting by the id sorts by
     *                            something the reader cannot see. Only ever
     *                            set from code in this file; see
     *                            FOGManagerController::orderRef().
     *
     * @return array The column definition.
     */
    protected static function relColumn(
        ReadScope $scope,
        $real,
        $dt,
        $relclass,
        $formatter,
        $order = null
    ) {
        $column = [
            'db' => $real,
            'dt' => $dt,
            'prime' => function ($rows) use ($scope, $real, $relclass) {
                self::primeRel(
                    $scope,
                    $relclass,
                    array_column((array) $rows, $real)
                );
            },
            'formatter' => $formatter
        ];
        if (null !== $order) {
            $column['order'] = $order;
        }
        return $column;
    }
    /**
     * Builds the id/link column pair for a plain foreign-key field.
     *
     * groupID, snapinID, storagegroupID, storagenodeID and userID were five
     * arms of _gridColumns()'s switch that differed in three strings and
     * nothing else: the management node the anchor points at, the `dt` name,
     * and the class handed to rel(). 105 lines of copy, and the copies had
     * already started to drift -- which is the same failure relColumn() was
     * written to stop one level down, so it gets the same treatment. A sixth
     * foreign key is now a line in ENTITY_LINK_COLUMNS rather than a sixth
     * copy of this markup.
     *
     * Deliberately NOT extended to hostID, imageID or archID. Those three
     * look like members of this family and are not: hostID resolves its label
     * through _hostLabel() and escapes it, carries an `order` clause from
     * _hostNameOrder(), and answers from the stored name when the host is
     * gone (ADR 0020); imageID falls back to the bare name when the image no
     * longer validates; archID renders a plain string with no anchor at all.
     * Folding them in would mean parameterising this on three more axes to
     * serve one caller each, which is the abstraction-for-its-own-sake the
     * column table's plan already rejected once.
     *
     * The `(id) - Name` order is preserved exactly, including for the empty
     * case. It disagrees with entityLink()'s `Name - (id)`, which the 'name'
     * arm uses; that disagreement is pre-existing and visible on screen, so
     * settling it is a change to what a reader sees rather than part of this
     * deduplication.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $real     The database column holding the id.
     * @param string $node     The management node the anchor links to, which
     *                         is also the `dt` name's prefix.
     * @param string $relclass The class the ids refer to, in the spelling
     *                         rel() is called with today -- 'Snapin' rather
     *                         than 'snapin' -- so the cache keys and the
     *                         column contract fixture are unchanged.
     *
     * @return array The column definition.
     */
    private static function _entityLinkColumn(ReadScope $scope, $real, $node, $relclass)
    {
        return self::relColumn(
            $scope,
            $real,
            $node . 'Link',
            $relclass,
            function ($d, $row) use ($scope, $node, $relclass) {
                if (!$d) {
                    return Route::EMPTY_CELL;
                }
                return '<a href="../management/index.php?node=' . $node . '&'
                    . 'sub=edit&id='
                    . $d
                    . '">'
                    . '(' . $d . ') - ' . self::rel($scope, $relclass, $d)->get('name')
                    . '</a>';
            }
        );
    }
    /**
     * A userTracking action code as its label.
     *
     * Shared by the grid's own Action column and by the activity viewer's
     * summary, so the two can never disagree about what a code means.
     *
     * @param mixed $code The stored utAction value.
     *
     * @return string
     */
    private static function _userTrackingAction($code)
    {
        switch ((string) $code) {
            case (string) UserTracking::ACTION_LOGOUT:
                return _('Logout');
            case (string) UserTracking::ACTION_LOGIN:
                return _('Login');
            case (string) UserTracking::ACTION_SERVICE_START:
                return _('Service Start');
        }
        // A code this does not know renders as itself, not as an empty
        // cell. utAction has no lookup table and nothing constrains the
        // column to the three codes UserTracking declares, so an
        // unrecognized one is a real possibility (a plugin writing its own,
        // or the '' that save() wrote into every unset column before
        // GH-1245). Falling out of the switch returned null, so the row
        // still listed with a blank Action and nothing said why.
        return '' === (string) $code ? _('Unknown') : (string) $code;
    }
    /**
     * One history row as a sentence, in the READER's language.
     *
     * Delegates to History::summary(), which is where the renderer lives
     * now. It moved there when the dashboard's Recent Activity card became a
     * second reader (ADR 0020 decision 5, writer half); that card has since
     * been removed, but the reason to keep the renderer on the item stands --
     * the sentence is a property of a history row, not of the router, and a
     * reader reaching into the router for it is how the two drift apart.
     *
     * Kept as a wrapper rather than inlined at the call site so the grid
     * column's formatter still reads like every other formatter here.
     *
     * @param array $row The raw database row.
     *
     * @return string
     */
    private static function _historySummary($row)
    {
        return History::summary($row);
    }
    /**
     * The row column holding a denormalized copy of the host's name.
     *
     * ADR 0020 phase 4, and the reason phase 2 added the column at all: a
     * grid that resolves the host name live from an id renders a blank cell
     * forever once the host is deleted, and `Route::deletemass('host')`
     * leaves both of these tables' rows in place. The row survives and
     * becomes unreadable, which is the worst of both policies.
     *
     * The live name is still preferred where the host exists, so a renamed
     * host reads as its current name; the stored copy answers only when
     * there is nothing left to look up.
     *
     * @param string $classname The lowercased class being listed.
     *
     * @return string|null The row key, or null if the class has no copy.
     */
    private static function _hostNameColumn($classname)
    {
        switch ($classname) {
            case 'tasklog':
                return 'logHostName';
            case 'usertracking':
                return 'utHostName';
        }
        return null;
    }
    /**
     * The host's name for a grid row: live if it still exists, else stored.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed  $id        The host id from the row.
     * @param array  $row       The raw database row.
     * @param string $classname The lowercased class being listed.
     *
     * @return string
     */
    private static function _hostLabel(ReadScope $scope, $id, $row, $classname)
    {
        $name = $id ? (string)self::rel($scope, 'host', $id)->get('name') : '';
        if ('' !== $name) {
            return $name;
        }
        $key = self::_hostNameColumn($classname);
        if (null !== $key && isset($row[$key])) {
            return (string)$row[$key];
        }
        return $name;
    }
    /**
     * The SQL to sort a class's host column by host NAME rather than id.
     *
     * Only available to the classes whose model declares a join to `hosts`
     * in its list query -- TaskLog, UserTracking and SnapinTask, which are
     * the three the group page's history tabs list. Every other class using
     * the generic hostID column keeps ordering by the raw id, because the
     * name is not in its query and naming it would be an unknown column.
     *
     * Why it is a CONCAT rather than just the name: these grids sort by
     * host first, so that the rows of one host stay together. Two hosts
     * sharing a name would interleave on the name alone, so the id follows
     * it as a tie-break. The separator is a space, which sorts below every
     * alphanumeric, so "ab 9" still comes before "abc 1" -- the name
     * remains the primary key of the sort.
     *
     * The stored name answers for a deleted host, as in _hostLabel(), so the
     * rows that show the same name are next to each other (#4303).
     *
     * @param string $classname The lowercased class being listed.
     *
     * @return string|null The ORDER BY expression, or null if unavailable.
     */
    private static function _hostNameOrder($classname)
    {
        switch ($classname) {
            case 'tasklog':
                $id = '`taskLog`.`logHostID`';
                break;
            case 'usertracking':
                $id = '`userTracking`.`utHostID`';
                break;
            case 'snapintask':
                // Reached through the job, so it is null when the job is gone.
                $id = '`snapinJobs`.`sjHostID`';
                break;
            default:
                return null;
        }
        // The id is COALESCEd too, and not for tidiness: CONCAT returns NULL
        // if any argument is NULL, so a row with no host id -- taskLog wrote
        // none on a state row before ADR 0022, and 53 such rows exist on the
        // development server -- would get a NULL key. Those rows all render
        // an empty host cell and belong in one group, which is what a shared
        // non-NULL key gives them.
        $stored = self::_hostNameColumn($classname);
        $name = null === $stored
            ? '`hosts`.`hostName`'
            : "NULLIF(`hosts`.`hostName`, ''), `$stored`";
        return "CONCAT(COALESCE($name, ''), ' ', COALESCE({$id}, 0))";
    }
    /**
     * Strips the `data` envelope off a route payload.
     *
     * Tolerates both shapes deliberately. The internal wrappers are the only
     * callers and they run against whatever the route in front of them
     * emits, so a route that has not been given an envelope -- or a plugin
     * still shipping the old shape -- keeps working rather than returning a
     * one-element list nobody notices.
     *
     * @param mixed $data The payload as the route left it.
     *
     * @return array
     */
    public static function unwrapData($data)
    {
        if (!is_array($data)) {
            return [];
        }
        if (array_key_exists('data', $data)) {
            return is_array($data['data']) ? $data['data'] : [];
        }
        return $data;
    }
    /**
     * Opens the sealed fields of one row an internal caller reads (#3156).
     *
     * @param string $class The class the row belongs to.
     * @param mixed  $row   The row, keyed by the friendly names.
     *
     * @return mixed the row, with its sealed fields open
     */
    public static function _openSealedRow($class, $row)
    {
        if (!is_array($row)) {
            return $row;
        }
        if ('setting' === strtolower((string)$class)) {
            if (isset($row['value'], $row['name'])
                && StoredSecret::isSecretSetting(trim((string)$row['name']))
            ) {
                $row['value'] = StoredSecret::open($row['value']);
            }
            return $row;
        }
        try {
            $vars = self::_classVars((string)$class);
        } catch (\Throwable $e) {
            // The fields stay sealed, so no plain secret goes out.
            return $row;
        }
        foreach ((array)($vars['sealedFields'] ?? []) as $field) {
            if (isset($row[$field])) {
                $row[$field] = StoredSecret::open($row[$field]);
            }
        }
        return $row;
    }
    /**
     * Builds the object graph json_decode() would have produced, without the
     * encode/decode round-trip.
     *
     * The idiom these wrappers replace ends in json_decode(), so its rows
     * arrive as stdClass and every one of the ~190 call sites reads
     * `$row->field`. Handing back raw arrays would make migrating them a
     * rewrite rather than a swap, and a `$row->id` left behind on an array is
     * a null read, not an error -- the same silent shape as the envelope bug
     * this is meant to end.
     *
     * Mirrors json_decode()'s rule exactly: a list stays a list, an
     * associative array becomes stdClass, scalars pass through untouched. An
     * empty array stays an array, as json_decode('[]') does.
     *
     * @param mixed $value The value to convert.
     *
     * @return mixed
     */
    public static function objectify($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        // array_is_list() is PHP 8.1; the floor here is 7.4.
        $isList = $value === []
            || array_keys($value) === range(0, count($value) - 1);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = self::objectify($item);
        }
        return $isList ? $out : (object)$out;
    }
    /**
     * The ids a delete is about to remove, and who could see them, for the
     * `*.deleted` webhook event of a host, an image or a snapin (#3216).
     *
     * Read while the rows and their site membership exist. Best effort: a
     * failed read answers no ids, so no event is sent and the DELETE goes on.
     *
     * @param array  $classVars  The class's reflected variables.
     * @param array  $whereItems The filter the rows are chosen by.
     * @param string $operator   AND or OR between the filter terms.
     * @param string $orderby    The order the filter is applied in.
     *
     * @return array [class key or null, ids, [id => owner ids]]
     */
    public static function _eventPreRead(
        $classVars,
        $whereItems,
        $operator,
        $orderby
    ) {
        if (null === EntityEvents::keyOfTable($classVars['databaseTable'])) {
            return [null, [], []];
        }
        // retWhere: the condition text alone, values quoted, no WHERE.
        $where = RouteQuery::_buildSql(
            '',
            $classVars,
            $whereItems,
            true,
            $operator,
            $orderby
        );
        return self::_eventPreReadIds(
            $classVars['databaseTable'],
            EntityEvents::idsBefore(
                $classVars['databaseTable'],
                $classVars['databaseFields']['id'],
                $where,
                []
            )
        );
    }
    /**
     * The tuple RouteEntityDelete::_deleteRows() reads, for ids already known.
     *
     * The archive arm has the ids from its FOR UPDATE read, and
     * _eventPreRead() from its own read. Both build the tuple here.
     *
     * @param string $table The database table.
     * @param int[]  $ids   The rows the DELETE removes.
     *
     * @return array [class key or null, ids, [id => owner ids]]
     */
    public static function _eventPreReadIds($table, array $ids)
    {
        $eventKey = EntityEvents::keyOfTable($table);
        if (null === $eventKey) {
            return [null, [], []];
        }
        return [$eventKey, $ids, EntityEvents::audienceBefore($eventKey, $ids)];
    }
    /**
     * A class's reflected variables: databaseTable, databaseFields and the
     * required/ignored lists.
     *
     * getClass($class, '', true) with a name on it. The third argument is
     * FOGBase::getClass()'s $props flag, and nothing about `'', true` at a
     * call site says "give me the schema description rather than an object"
     * -- which is what eleven sites in this file were asking for, in two
     * different formattings.
     *
     * @param string $class The class name.
     *
     * @return array the class's reflected variables
     */
    public static function _classVars($class)
    {
        return self::getClass($class, '', true);
    }
    /**
     * Drops credential settings that a grid search could only have matched
     * on their value.
     *
     * The grid half of what unisearch() does inline. A setting's value stays
     * searchable, because that is what searching settings is FOR -- finding
     * FOG_TFTP_PXE_KERNEL by "bzImage" is the everyday case and a key-only
     * search can never do it. What must not happen is a hit confirming a
     * substring of a value maskSensitiveSetting() has blanked: the row comes
     * back with an empty value, and its mere presence is the answer.
     *
     * This is the second line of defense. The first is in the SQL: the value
     * column of the settings grid is searched as CASE WHEN key IN (the
     * sensitive keys) THEN NULL ELSE value END (_hideSensitiveValueSearch()),
     * and an explicit filter on value adds key NOT IN (...)
     * (_sensitiveSettingExclusion()). Both take their keys from
     * isSensitiveSetting() over the table, so the rule stays in one place and
     * the rows, recordsFiltered and /count already agree. This pass drops
     * whatever such a query could still return, on the rows, by calling the
     * predicate again.
     *
     * Three properties worth stating because each is load bearing:
     *
     *   - With NO search term this does nothing. A plain listing must still
     *     return every setting with its value masked, exactly as before.
     *   - A sensitive row matched on any VISIBLE field is kept. Searching
     *     "PASSWORD" should still find FOG_TFTP_FTP_PASSWORD; the key was
     *     never the secret.
     *   - recordsTotal is rewritten as well as recordsFiltered. Leaving the
     *     SQL count in place would answer the question the dropped row was
     *     dropped for.
     *
     * @param mixed  $payload   The list payload.
     * @param string $classname The entity listed.
     * @param array  $vars      The DataTables request body.
     *
     * @return mixed The payload, with those rows dropped.
     */
    private static function _applySettingValueScope(
        $payload,
        $classname,
        $vars,
        $whereItems = []
    ) {
        if ('setting' !== strtolower((string)$classname)) {
            return $payload;
        }
        // ?filter=value=<guess> is the same oracle asked as an equality
        // rather than a substring, and it arrives by a different door:
        // handleWhereItems(), not the DataTables search box. It is not
        // refused per FIELD -- unfilterableFields() deliberately leaves
        // settings out so ?filter=value=/images keeps working -- so it is
        // answered per ROW here, like everything else in this function.
        //
        // Stricter than the search arm, and deliberately so. A search term
        // is ORed across the columns, so a sensitive row that matched on
        // its NAME is kept. Filter terms are ANDed, so `value=x&name=y`
        // matching on name does not make the value any less load bearing --
        // the row's presence still confirms the guess. Once a request
        // filters on value at all, every sensitive row goes.
        $valueFiltered = array_key_exists('value', (array)$whereItems);
        $terms = [];
        if ('' !== trim((string)($vars['search']['value'] ?? ''))) {
            $terms[] = (string)$vars['search']['value'];
        }
        foreach ((array)($vars['columns'] ?? []) as $col) {
            if ('' !== trim((string)($col['search']['value'] ?? ''))) {
                $terms[] = (string)$col['search']['value'];
            }
        }
        if (!count($terms) && !$valueFiltered) {
            return $payload;
        }
        if (empty($payload['data']) || !is_array($payload['data'])) {
            return $payload;
        }
        $kept = [];
        foreach ($payload['data'] as $row) {
            $arr = (array)$row;
            if (!RouteFieldPolicy::isSensitiveSetting((string)($arr['name'] ?? ''))) {
                $kept[] = $row;
                continue;
            }
            if ($valueFiltered) {
                continue;
            }
            // Every field EXCEPT the value, rather than a list of the four
            // this class has today, so a column added later is covered by
            // default instead of by remembering.
            $visible = false;
            foreach ($arr as $field => $cell) {
                if ('value' === $field || !is_scalar($cell)) {
                    continue;
                }
                foreach ($terms as $term) {
                    if (false !== stripos((string)$cell, $term)) {
                        $visible = true;
                        break 2;
                    }
                }
            }
            if ($visible) {
                $kept[] = $row;
            }
        }
        if (count($kept) === count($payload['data'])) {
            return $payload;
        }
        $payload['data'] = array_values($kept);
        $payload['recordsFiltered'] = count($kept);
        $payload['recordsTotal'] = count($kept);
        return $payload;
    }
    /**
     * Returns only the ids and names of the class.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class      The class to get list of.
     * @param string $whereItems If we want to filter items.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return array The rows under `data`
     */
    public static function names(
        ReadScope $scope,
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // First, before any nested read of the same class (#2719).
        $ownerScope = $scope->takeOwnerRead($class);
        if (empty($operator)) {
            $operator = 'AND';
        }
        if (empty($orderby)) {
            $orderby = 'name';
        }
        $data = [];
        $classname = strtolower($class);
        $classVars = self::_classVars($class);
        if (!$scope->isInternalRead()) {
            $classVars = RouteFieldPolicy::withShownSql($classname, $classVars);
        }

        // Scorecard row 40: a class with no `name` field answers
        // {"data": []}, as it always did, but without reading the
        // missing key and without the query that read made fail. The
        // filter is still validated below first, so a refused filter
        // answers exactly as it did before (frozen route, ADR 0050).
        $nameColumn = $classVars['databaseFields']['name'] ?? null;
        $sql = 'SELECT `'
            . $classVars['databaseFields']['id']
            . '`,`'
            . (string)$nameColumn
            . '` FROM `'
            . $classVars['databaseTable']
            . '`';
        
        $whereItems = RouteQuery::handleWhereItems($whereItems, $classname);
        RouteQuery::_refuseOperators($whereItems);
        // Only the /names route reads a filter from the body. GH-2203.
        if (!$scope->isInternalRead()
            && count($whereItems ?: []) < 1
        ) {
            $whereItems = RouteListing::getsearchbody($classname);
        }

        // Object scope, in the query -- see ids(). This route answered
        // the id and name of every object of the class to any caller
        // holding <entity>.view.
        $sqlResult = RouteQuery::_buildSql(
            $sql,
            $classVars,
            $whereItems,
            false,
            $operator,
            $orderby,
            RouteQuery::_andWhere(
                RouteQuery::_requestScopeWhere(
                    $classname,
                    '`' . $classVars['databaseFields']['id'] . '`'
                ),
                // Not for getNames() (#2719, #3414). Qualified, as in ids().
                $scope->ownerRuleOn($ownerScope)
                    ? RouteQuery::_ownerScopeWhere(
                        $classname,
                        $classVars,
                        $classVars['databaseTable']
                    )
                    : null
            )
        );
        if (null === $nameColumn) {
            // No name column: nothing to select (scorecard row 40).
            return ['data' => []];
        }
        // false from get() (a failed query) reads as an empty list. See ids().
        $vals = self::$DB->query($sqlResult['sql'], [], $sqlResult['params'])->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        // Same value oracle listem() answers per row, and worse here:
        // this route returns only id and name, so there is no value for
        // maskSensitiveSetting() to strip and the row's mere presence IS
        // the whole answer. `?filter=value=<guess>` against a credential
        // key would confirm the guess outright.
        //
        // Dropped rather than refused because the name is right here in
        // the projection, so the real predicate can be asked. Only when
        // the request filtered on value at all -- a plain /setting/names
        // must still list every key.
        $dropSensitive = 'setting' === $classname
            && is_array($whereItems)
            && array_key_exists('value', $whereItems);
        foreach ($vals as &$val) {
            $name = $val[$classVars['databaseFields']['name']];
            if ($dropSensitive && RouteFieldPolicy::isSensitiveSetting((string)$name)) {
                unset($val);
                continue;
            }
            $data[] = [
                'id' => $val[$classVars['databaseFields']['id']],
                'name' => $name
            ];
            unset($val);
        }

        // Wrapped in `data`, like every list route already is. See
        // OpenAPI::_rawArrayResponse() for why a bare top-level array
        // cannot be described to a code generator.
        // /api/v1 types the id and the name by their columns (scorecard
        // row 13). Only the dispatched route: getNames() runs inside
        // another read and must not replace that read's own arm.
        if ($ownerScope) {
            RoutePrefixShim::_armV1($scope, 'names', $classname);
        }
        return ['data' => $data];
    }
}
