<?php
/**
 * Search and paging answers: the search and count handlers and the page links they return.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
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
use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;

/**
 * Search and paging answers: the search and count handlers and the page links they return.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteListing extends FOGBase
{
    /**
     * The DataTables page request, or null when the caller supplied none.
     *
     * `$inputoverride` is documented as "override php://input to blank", and
     * this is the only thing it suppresses. The return distinguishes the two
     * states the rest of listem() branches on: null means no request was
     * parsed (an internal caller), an array -- possibly empty -- means one
     * was. That distinction used to ride on whether $pass_vars was declared
     * at all, which is why every downstream test was an isset() and why this
     * returns null rather than [].
     *
     * @param bool $inputoverride Whether php://input is to be ignored.
     *
     * @return array|null
     */
    public static function _listPageVars($inputoverride)
    {
        if ($inputoverride) {
            return null;
        }
        parse_str(
            file_get_contents('php://input'),
            $pass_vars
        );
        // DataTables POSTs carry pagination in the request body, but a
        // plain GET (?length=3&start=0) carries it in the query string,
        // which FOG's rewrite drops from $_GET. Fold ?length/?start in
        // so GET clients get real pagination too. Only fill fields the
        // body didn't already set.
        $qsLen = RouteRequest::queryParam('length');
        if ($qsLen !== null && $qsLen !== ''
            && !isset($pass_vars['length'])
        ) {
            $pass_vars['length'] = (int)$qsLen;
            $qsStart = RouteRequest::queryParam('start');
            // Default start=0 so complex()'s LIMIT is well-formed; a
            // length without a start would otherwise LIMIT start,0 and
            // return zero rows.
            $pass_vars['start'] = ($qsStart !== null && $qsStart !== '')
                ? (int)$qsStart
                : 0;
        }
        return $pass_vars;
    }
    /**
     * Bounds the page size when ?expand is in play.
     *
     * Expansion materializes a full object per row, so an unbounded or
     * oversized page is bounded to EXPAND_MAX_ITEMS.
     *
     * The `null !== $pageVars` test is carried over verbatim, and with it the
     * defect it causes: an internal caller passing $inputoverride = true has
     * no page request, so the clamp cannot fire for it at all. That is DEAD-2
     * in docs/route-listem-defects.md and it is left exactly as it was --
     * closing it changes how much memory an internal ?expand caller is
     * allowed to use, which is a behavior decision and not part of moving
     * this block behind a name.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array|null $pageVars The parsed page request, or null.
     *
     * @return array|null The same, clamped where it applies.
     */
    public static function _clampExpandPage(ReadScope $scope, $pageVars)
    {
        if ($scope->getterDepth !== 0
            || !$scope->expandRequested()
            || null === $pageVars
        ) {
            return $pageVars;
        }
        $len = isset($pageVars['length'])
            ? (int)$pageVars['length']
            : 0;
        if ($len <= 0 || $len > Route::EXPAND_MAX_ITEMS) {
            $pageVars['length'] = Route::EXPAND_MAX_ITEMS;
            if (!isset($pageVars['start'])) {
                $pageVars['start'] = 0;
            }
        }
        return $pageVars;
    }
    /**
     * Annotates a list envelope with pagination metadata so a client can see
     * that a response is a page and walk the pages without recomputing offsets.
     *
     * Always adds recordsReturned (rows actually in this response). When the
     * response is a page against a non-empty result set -- because the request
     * asked for one with ?length, or because limit() capped an unbounded one --
     * also adds first/prev/next/last page URLs; each is null when it does not
     * apply (e.g. prevUrl on the first page). recordsTotal/recordsFiltered
     * keep their existing full-count meaning — the DataTables UI depends on it.
     *
     * @param ReadScope $scope The scope of the read.
     * @param array $pass_vars The resolved pagination request (start/length).
     *
     * @return void
     */
    public static function paginate(ReadScope $scope, $pass_vars)
    {
        if (!isset(Route::$data['data']) || !is_array(Route::$data['data'])) {
            return;
        }
        Route::$data['recordsReturned'] = count(Route::$data['data']);
        $length = isset($pass_vars['length']) ? (int)$pass_vars['length'] : 0;
        $start = isset($pass_vars['start']) ? (int)$pass_vars['start'] : 0;
        $filtered = isset(Route::$data['recordsFiltered'])
            ? (int)Route::$data['recordsFiltered']
            : 0;
        // An unpaginated caller no longer gets the whole table -- limit() caps
        // it at MAX_ROWS so a million-row log cannot exhaust PHP mid-fetch. It
        // therefore did receive a page, even though it never asked for one, so
        // it needs the URLs to walk the rest; without them the cap is a wall
        // and the rows behind it are unreachable by that client. The cap is the
        // page size it was served at.
        if ($length <= 0 && !empty(Route::$data['truncated'])) {
            $length = FOGManagerController::MAX_ROWS;
        }
        // For the v1 `page` block: where this page starts, and its size when
        // one applies (an unpaginated, uncapped list has none).
        $scope->v1Page = [
            'start' => max(0, $start),
            'length' => $length > 0 ? $length : null
        ];
        if ($length <= 0 || $filtered <= 0) {
            Route::$data['firstUrl'] = null;
            Route::$data['prevUrl'] = null;
            Route::$data['nextUrl'] = null;
            Route::$data['lastUrl'] = null;
            return;
        }
        if ($start < 0) {
            $start = 0;
        }
        $lastStart = intdiv(max(0, $filtered - 1), $length) * $length;
        Route::$data['firstUrl'] = self::pageUrl(0, $length);
        Route::$data['prevUrl'] = $start > 0
            ? self::pageUrl(max(0, $start - $length), $length)
            : null;
        Route::$data['nextUrl'] = ($start + $length) < $filtered
            ? self::pageUrl($start + $length, $length)
            : null;
        Route::$data['lastUrl'] = self::pageUrl($lastStart, $length);
    }
    /**
     * Builds a request-relative URL for a given pagination window, preserving
     * every other query parameter of the current request.
     *
     * @param int $start  The row offset for the page.
     * @param int $length The page size.
     *
     * @return string
     */
    public static function pageUrl($start, $length)
    {
        return self::_requestUrlWith(
            ['start' => (int)$start, 'length' => (int)$length],
            []
        );
    }
    /**
     * The request's own URL with some query parameters set and some removed.
     * Every other parameter is kept.
     *
     * @param array $set    Parameters to set, name => value.
     * @param array $remove Parameter names to remove.
     *
     * @return string
     */
    public static function _requestUrlWith(array $set, array $remove)
    {
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        $path = $uri;
        $query = '';
        $qpos = strpos($uri, '?');
        if ($qpos !== false) {
            $path = substr($uri, 0, $qpos);
            $query = substr($uri, $qpos + 1);
        }
        $params = [];
        if ($query !== '') {
            parse_str($query, $params);
        }
        foreach ($remove as $name) {
            unset($params[$name]);
        }
        foreach ($set as $name => $value) {
            $params[$name] = $value;
        }
        return $path . '?' . http_build_query($params);
    }
    /**
     * Returns the count of matching records directly as an int.
     *
     * Wraps the count()/getData() pair callers repeat throughout the
     * codebase: count() stashes ['total' => N] in self::$data, getData()
     * JSON-encodes it, and the caller decodes and plucks ->total.
     *
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Ignored. An internal count never reads
     *                              php://input (GH-2203); kept so existing
     *                              callers keep working.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return int
     */
    public static function getCount(
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // true, as getList() does: an internal count gets exactly the
        // filter it asked for, never one from the request body. GH-2203.
        Route::count($class, $whereItems, true, $operator, $orderby);
        $result = json_decode(RouteResponse::getData());
        return (int)($result->total ?? 0);
    }
    /**
     * Presents the equivalent of a universal search.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string   $item  The "search" term.
     * @param bool|int $limit Limit the results?
     *
     * @return void
     */
    public static function unisearch(ReadScope $scope, $item = null, $limit = 0)
    {
        try {
            if (null === $item) {
                // The query form. queryParam() rather than filter_input():
                // on a routed path the latter sees nothing (see queryParam).
                // The POST body is the fallback because the sidebar box
                // sends its fields there.
                $item = RouteRequest::queryParam('q');
                if (null === $item) {
                    $item = filter_input(INPUT_POST, 'q');
                }
                $item = (string)$item;
                $limit = RouteRequest::queryParam('limit');
                if (null === $limit) {
                    $limit = filter_input(INPUT_POST, 'limit');
                }
                $limit = (int)$limit;
            }
            if (empty(trim($limit))) {
                $limit = 0;
            }
            $item = trim($item);

            $data = [];
            $data['_query'] = $item;
            $data['_lang']['AllResults'] = _('See all results');
            // Heading for the sidebar-page matches that the search box adds
            // client-side (setupUniversalSearch()). Only the label is sent:
            // the pages come from the menu the browser already rendered.
            $data['_lang']['Pages'] = _('Pages');
            // Scorecard row 13: bucket => the class it queried, so /api/v1
            // types the rows of each bucket by that class's columns.
            $queried = [];
            self::$HookManager->processEvent(
                'SEARCH_PAGES',
                ['searchPages' => &self::$searchPages]
            );
            foreach (self::$searchPages as &$search) {
                if (in_array($search, Route::UNSEARCHABLE, true)) {
                    continue;
                }
                // Skip entities the acting user may not view; unknown
                // (plugin-added) entries resolve to null = allowed.
                if (!Authorization::can(
                    Authorization::resolveApiPermission('list', $search)
                )
                ) {
                    continue;
                }
                // The search BOX labels a bucket `ipxe` and fills it from
                // pxeMenu, which is what that box has always linked to.
                // The remap stays here rather than moving into
                // _searchRows(), because it is a property of this bucket
                // and not of the class: Route::search('ipxe') asking for
                // ipxeTable rows and being handed pxeMenu ids is exactly
                // the GH-1290 defect, and search() no longer reads these
                // buckets at all.
                $searchfor = $search;
                if ($search === 'ipxe') {
                    $searchfor = 'pxemenuoptions';
                }
                $rows = self::_searchRows($searchfor, $item, $limit);
                // null = the entity has no name to search. Skipped BEFORE
                // the _lang stamp, so it does not leave a heading behind
                // for results it will never contribute.
                if (null === $rows) {
                    continue;
                }
                $data['_lang'][$search] = (
                    $search != 'setting' ?
                    _($search) :
                    _('settings')
                );
                foreach ($rows as $row) {
                    if (!self::$ajax) {
                        $api = stripos($row['name'], '_api');
                        if (false !== $api) {
                            continue;
                        }
                    }
                    $data[$search][] = $row;
                }
                if (array_key_exists($search, $data)) {
                    $data['_results'][$search] = count(isset($data[$search]) ? $data[$search] : []);
                    $queried[$search] = $searchfor;
                }
                unset($search);
            }
            self::$HookManager->processEvent(
                'API_UNISEARCH_RESULTS',
                ['data' => &$data]
            );
            Route::$data = $data;
            // /api/v1 types the ids and names (scorecard row 13). The LAST
            // statement, so it wins over a hook listener. Only for the
            // dispatched route: FOGPage::unisearch() calls this in process.
            if ('unisearch' === (string)(Route::$matches['name'] ?? '')) {
                RoutePrefixShim::_armV1($scope, 'unisearch', '', $queried);
            }
        } catch (\Exception $e) {
            RouteResponse::_sendCaught($e);
        }
    }
    /**
     * The id/name rows of ONE class whose id or name matches a term.
     *
     * Extracted from unisearch()'s loop body so that search() can use it
     * too. GH-1290: search() used to call unisearch() and then read the
     * bucket keyed by its own class name out of the result, which made two
     * separate defects inevitable.
     *
     *  - unisearch() iterates $searchPages (16 entries), not $validClasses
     *    (51). A class with no bucket produced no ids, listem() matched
     *    nothing, and the route answered 200 with recordsFiltered 0 --
     *    indistinguishable from "no matches exist", for 17 classes.
     *  - unisearch() remaps the MODEL for `ipxe` to `pxemenuoptions` but
     *    keys the bucket `ipxe`, so search('ipxe') fed pxeMenu ids into a
     *    lookup against ipxeTable. Those tables share nothing but an
     *    integer, so it returned real rows that were not the rows asked
     *    for -- wrong data presented as a match, silently, which is worse
     *    than the empty case.
     *
     * Sharing the body rather than giving search() its own query is the
     * point: THE GUARDS ARE IN HERE. A second implementation would need a
     * second copy of the object-scope boundary and of the credential rule
     * below, and the day the two drift nothing fails -- the rows just
     * quietly become visible again.
     *
     * Returns NULL for a class that cannot be searched at all, and an empty
     * array for one that can and matched nothing. Callers need the
     * difference: unisearch() must not stamp a heading for results that
     * can never arrive, and search() must not report "no matches" for a
     * question it never asked.
     *
     * The `_api` filter is deliberately NOT applied here. Its two callers
     * have different policies today -- unisearch() drops those names only
     * when the request is not XHR, search() drops them always -- and
     * folding that difference into a shared helper would change one of
     * them silently.
     *
     * @param string $class The lowercase class to query.
     * @param string $item  The term.
     * @param int    $limit Row cap, 0 for none.
     *
     * @return array|null Rows of ['id' => , 'name' => ], or null if the
     *                    class has no name field to search.
     */
    private static function _searchRows($class, $item, $limit = 0)
    {
        $classVars = Route::_classVars($class);
        // An entity with no `name` field has nothing to match on or to
        // label a result with. Not ours alone to enumerate, either:
        // SEARCH_PAGES hands $searchPages to plugins BY REFERENCE and they
        // append to it, so no amount of reading the core list tells you
        // what arrives here. The live example is the ntfy plugin, whose
        // model is id/serverURL/topicEndpoint/credentials -- every
        // unisearch emitted two "Undefined array key: name" warnings,
        // built a SELECT with an empty backtick pair, got false back, and
        // then foreach()ed over the false.
        if (!isset($classVars['databaseFields']['name'])) {
            return null;
        }
        $item = trim($item);
        // LIKE's own metacharacters, escaped so the term is matched
        // literally: "100%" must not match everything and "a_c" must not
        // match "abc". The escape character is '!' rather than the
        // backslash default because under NO_BACKSLASH_ESCAPES a backslash
        // is not an escape at all, and spelling ESCAPE '\\' is then two
        // characters, which MySQL rejects.
        $escaped = strtr($item, ['!' => '!!', '%' => '!%', '_' => '!_']);
        $like = '%' . $escaped . '%';
        $idCol = $classVars['databaseFields']['id'];
        $nameCol = $classVars['databaseFields']['name'];

        $j = $w = $g = '';
        // :prefix ranks: a name that STARTS with the term sorts before one
        // that merely contains it, so the five rows a LIMIT keeps are the
        // five a person typing that term meant.
        $params = ['item2' => $like, 'prefix' => $escaped . '%'];
        // The id is matched only by a term that could be one, and then
        // exactly. `id LIKE '%lab%'` cast every row's id to a string to
        // fail, on every keystroke, on the largest tables.
        $idArm = '';
        if (ctype_digit($item)) {
            $idArm = "`{$idCol}` = :item1 OR ";
            $params['item1'] = $item;
        }
        switch ($class) {
            case 'host':
                $j = "LEFT OUTER JOIN `hostMAC`
                ON `hosts`.`hostID` = `hostMAC`.`hmHostID`";
                $w = " OR `hostMAC`.`hmMAC` LIKE :item3 ESCAPE '!'";
                $params['item3'] = $like;
                $g = "GROUP BY `hosts`.`hostName`";
                break;
            case 'setting':
                // The value IS matched -- searching "bzImage" to find
                // FOG_TFTP_PXE_KERNEL is the point of searching settings
                // at all, and a key-only search can never do it.
                //
                // What must not happen is confirming a CREDENTIAL value.
                // globalSettings is also where FOG keeps its passwords,
                // maskSensitiveSetting() strips their value from this same
                // user's API reads, and a hit here would answer the
                // question that masking refuses -- repeatedly, a few
                // characters at a time. So a credential row that matched
                // ONLY on its value is dropped below, after the query.
                //
                // Dropped after rather than excluded in the WHERE on
                // purpose: an SQL-side exclusion needs a second copy of
                // isSensitiveSetting()'s rule (pattern, include list,
                // exempt list) written in a different dialect, and the day
                // the two drift nothing fails -- the values just quietly
                // become findable again. Calling the real predicate keeps
                // one rule in one place.
                //
                // The category is matched too: "Rebranding" lists every
                // setting in that category. A category is not a secret, so
                // a credential row it matches is kept (see below).
                $w = " OR `settingValue` LIKE :item3 ESCAPE '!'"
                    . " OR `settingCategory` LIKE :item4 ESCAPE '!'";
                $params['item3'] = $like;
                $params['item4'] = $like;
                break;
            case 'storagenode':
                $w = " OR `ngmHostname` LIKE :item3 ESCAPE '!'";
                $params['item3'] = $like;
        }

        // Object scope, in the query.
        //
        // Both routes that reach here take an entity permission and no
        // object scope, so without this any authenticated api user could
        // read the id and name of every match on the server. The
        // per-entity Authorization::can() check in unisearch() is about
        // WHICH ENTITIES may be searched, not which objects of them.
        //
        // PARENTHESISED, and that is the whole of the risk here: the match
        // clause is a chain of ORs, so ANDing a boundary onto the end of it
        // binds to the last OR arm only and every other arm keeps matching
        // server-wide. The boundary has to wrap the disjunction, not join
        // it.
        $scopeWhere = RouteQuery::_requestScopeWhere(
            $class,
            "`{$classVars['databaseTable']}`.`{$idCol}`"
        );
        // A setting row also returns its category, so the credential
        // check below can tell a category match from a value match.
        $catSel = 'setting' === $class ? ',`settingCategory`' : '';
        $sql = "SELECT `{$idCol}`,`{$nameCol}`{$catSel}
            FROM `{$classVars['databaseTable']}`
        {$j}
        WHERE ({$idArm}`{$nameCol}` LIKE :item2 ESCAPE '!'
        {$w})"
        . (null === $scopeWhere ? '' : " AND {$scopeWhere}")
        . "
        {$g}
        ORDER BY (`{$nameCol}` LIKE :prefix ESCAPE '!') DESC, `{$nameCol}` ASC";
        if ($limit > 0) {
            $sql .= " LIMIT " . (int)$limit;
        }
        $vals = self::$DB->query(
            $sql,
            [],
            $params
        )->fetch(
            \PDO::FETCH_ASSOC,
            'fetch_all'
        )->get();

        $rows = [];
        foreach ((array)$vals as $val) {
            // Skip if the fields don't exist
            if (!($val[$idCol] ?? '')) {
                continue;
            }
            if (!($val[$nameCol] ?? '')) {
                continue;
            }
            // A credential setting that matched only on its VALUE is
            // dropped: returning it would confirm a substring of a value
            // maskSensitiveSetting() refuses to show. Matching its key
            // still returns it -- searching "PASSWORD" should find
            // FOG_TFTP_FTP_PASSWORD, that is not a secret.
            //
            // Recomputed here rather than asked of the query, because SQL
            // cannot say which OR arm matched. stripos is the same
            // substring test the bound '%term%' performs now that LIKE's
            // metacharacters are escaped above; before that a term with %
            // or _ made the two disagree.
            if ('setting' === $class) {
                $sid = (string)$val[$idCol];
                $skey = (string)$val[$nameCol];
                $visible = false !== stripos($sid, $item)
                    || false !== stripos($skey, $item)
                    || false !== stripos((string)($val['settingCategory'] ?? ''), $item);
                if (!$visible && RouteFieldPolicy::isSensitiveSetting($skey)) {
                    continue;
                }
            }
            $rows[] = [
                'id' => $val[$idCol],
                'name' => $val[$nameCol]
            ];
        }

        return $rows;
    }
    /**
     * Presents the equivalent of a page's search.
     *
     * @param string $class The class to work with.
     * @param string $item  The "search".
     *
     * @return void
     */
    public static function search($class, $item)
    {
        try {
            $classname = strtolower($class);
            $classman = $classname . 'manager';
            Route::$data = [];
            // GH-1290: searches THIS class, rather than running the
            // universal search and reading a bucket out of its result.
            //
            // The old shape could only ever answer for a class that
            // unisearch() happened to have populated a bucket for -- and
            // unisearch() iterates $searchPages (16), not $validClasses
            // (51), and skips `task` outright. For the other 17 named
            // classes $ids came back empty, listem() matched nothing, and
            // this route answered 200 with recordsFiltered 0. Nothing
            // errored and nothing was logged, so from the caller's side it
            // was indistinguishable from "no matches exist" -- which is
            // how a client ends up shipping code against a route that has
            // never worked. It also fed `ipxe` searches a set of pxeMenu
            // ids to look up in ipxeTable, returning real rows that were
            // not the ones asked for.
            //
            // A null answer means the class has no name field to search
            // on. That is left as an empty result rather than an error:
            // the route is generic over every class, OpenAPI stopped
            // ADVERTISING it for those classes in GH-1285, and turning a
            // documented-as-absent operation into a new error response is
            // a separate decision from making the working ones work.
            $rows = (array)self::_searchRows($classname, $item);
            $ids = [];
            foreach ($rows as $row) {
                // Dropped unconditionally here, unlike unisearch(), which
                // only drops them for a non-XHR request. Preserved as it
                // was rather than unified -- see _searchRows().
                if (false != stripos($row['name'], '_api')) {
                    continue;
                }
                $ids[] = $row['id'];
            }
            // An empty id list is NOT an unbounded query: filter() turns an
            // empty array into `id = ''`, which matches no row. Worth
            // knowing, because the alternative reading of an empty IN list
            // is "return the whole table".
            Route::listem($classname, ['id' => $ids]);
            self::$HookManager->processEvent(
                'API_MASSDATA_MAPPING',
                [
                    'data' => &Route::$data,
                    'classname' => &$classname,
                    'classman' => &$classman
                ]
            );
            RouteQuery::_applySiteScope($classname);
        } catch (\Exception $e) {
            RouteResponse::_sendCaught($e);
        }
    }
    /**
     * Gets the json body and sets our vars.
     *
     * @param string $class The class to get vars for/from.
     *
     * @return array
     */
    public static function getsearchbody($class)
    {
        try {
            $vars = RouteRequest::_requestBody();
            $classVars = Route::_classVars($class);
            $find = [];
            $classname = $class;
            $class = Route::_newEntity($class);
            foreach ($classVars['databaseFields'] as &$key) {
                $key = $class->key($key);
                if (isset($vars->$key)) {
                    $find[$key] = $vars->$key;
                }
                unset($key);
            }
            // The other request-facing filter entry point. Intersecting with
            // the class's own fields, which is all this used to do, admits
            // every sensitive field -- they ARE the class's fields. Only
            // _assertNoSensitiveFilter() is called, not the full key check:
            // this body has always ignored keys it does not recognize, and
            // starting to 400 on them would be a separate behavior change.
            RouteFieldPolicy::_assertNoSensitiveFilter($find, $classname);

            // Request-supplied, so the caller-facing '*'/'+' wildcards apply
            // here (they used to be expanded down in _buildSql, which also
            // caught internally-built filters -- see expandSearchWildcards).
            return RouteQuery::expandSearchWildcards($find);
        } catch (\Exception $e) {
            RouteResponse::_sendCaught($e);
        }
    }
    /**
     * Gets current/active tasks.
     *
     * @param string $class The class to use.
     *
     * @return void
     */
    public static function active($class)
    {
        try {
            $classname = strtolower($class);
            $states = self::getQueuedStates();
            $states[] = self::getProgressState();
            switch ($classname) {
                case 'scheduledtask':
                    $find = ['isActive' => 1];
                    break;
                case 'powermanagement':
                    $find = [
                        'action' => 'wol',
                        'onDemand' => [0, '']
                    ];
                    break;
                case 'filedeletequeue':
                    $find = ['stateID' => $states];
                    break;
                default:
                    $find = ['stateID' => $states];
            }
            Route::listem($class, $find);
        } catch (\Exception $e) {
            RouteResponse::_sendCaught($e);
        }
    }
}
