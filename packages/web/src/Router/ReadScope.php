<?php
/**
 * What one API read knows about itself while it runs.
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

/**
 * What one API read knows about itself while it runs.
 *
 * The read core takes it as an argument, so none of this is static (ADR
 * 0066). A nested read passes the scope it was given, and so inherits the
 * narrowing, the expansion state and the nested class map of the outer read.
 *
 * The state that decides what a caller may see or what the emitter strips is
 * private, and each piece has one narrow way to change. The rest (the grid
 * caches, the ?expand= tokens, the armed shaping) is public working state.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ReadScope
{
    /**
     * The class of the dispatched REST read route, until its own read takes
     * it (#2719).
     *
     * The first listem(), ids(), names(), count or indiv() of the class the
     * path names takes it: that read is the route's own. It turns on the
     * parts that only that read has: ?sort=, ?fields=, the cursor, the v1
     * shape and the narrowing of related rows. The row-owner boundary
     * (RouteQuery::_ownerScopeWhere()) is wider: see ownerRuleOn().
     * Route::_assertTargetVisible() applies the same boundary to the row that
     * a write names, and a bulk update reads its rows with it.
     *
     * @var string|null
     */
    private $ownerClass = null;
    /**
     * Nesting depth of the reads that opted out of the row-owner boundary:
     * the every*() reads and the get*() wrappers of Route.
     *
     * @var int
     */
    private $everyOwner = 0;
    /**
     * The route being dispatched, when it is one that takes ?sort= and
     * ?fields=: 'list' or 'indiv'. Null for every other route, so a nested
     * in-process read never picks the request's sort or fields up. Only
     * honored together with the answer of takeOwnerRead().
     *
     * @var string|null
     */
    private $queryRoute = null;
    /**
     * The class whose list the dispatched search, active or pendingmacs
     * route is about to read, or null. The list takes it once to arm the v1
     * shaping of that read.
     *
     * @var string|null
     */
    private $v1Listing = null;
    /**
     * True while the dispatched REST list or single read, or the web UI's
     * group grid read, builds its payload (#2725).
     *
     * It narrows two things: the ids expandRelations() adds, and the group
     * list's `members` count. It narrows nothing else. In-process checks
     * such as Group::hasMembersOutsideScope() and targetHostIDs() read
     * get('hosts'), which is never narrowed. (Group::getHostCount() is
     * narrowed for a bounded caller through count() and listem(), with or
     * without this flag, and no site check uses it.)
     *
     * ids() and names() never set it: they return flat lists of the class's
     * own ids and names and have no relation or count to narrow.
     *
     * @var bool
     */
    private $narrow = false;
    /**
     * Nesting depth of getIds() and getNames().
     *
     * Non-zero means ids() or names() serves an internal caller, so it reads
     * neither the filter nor the column from the request body. Only the /ids
     * and /names routes take them from the body. Without this, a body sent
     * to any endpoint steered every such call made while serving it, such
     * as the storage node path and address lists on the status endpoints
     * and the client printer and group listings (GH-2203). A counter, because
     * a hook may re-enter the router and the inner call must inherit the
     * outer caller's context.
     *
     * @var int
     */
    private $internalReads = 0;
    /**
     * The class the current read is serving, recorded so the emitter can
     * strip secrets from a payload that does not name its own class.
     *
     * A list payload carries a '_lang' stamp, but a single-entity GET is a
     * flat object with no such marker. Rather than add one -- which would
     * change the documented response shape for every consumer -- the class is
     * kept alongside the payload and read back at the emitter.
     *
     * @var string
     */
    private $emitClass = '';
    /**
     * Which serialized key of which class holds another entity.
     *
     * `parent class => [ key => child class ]`, recorded by embed() at the
     * moment it serializes a nested object. It is not hand-maintained on
     * purpose: the emitter has to know what class every nested object is in
     * order to strip its secrets, and a table someone must remember to update
     * whenever getter() gains an embed is a credential leak waiting for the
     * one time they forget. Deriving it from the object being embedded means
     * it cannot drift from the code that creates the nesting.
     *
     * Keyed by class rather than by path, so it stays small and applies
     * wherever that parent appears -- a list row, a single GET, or nested
     * inside something else.
     *
     * @var array
     */
    private $nestedClasses = [];
    /**
     * Requested relation-expansion tokens (lowercased) from ?expand=a,b,c.
     *
     * @var array
     */
    public $expand = [];
    /**
     * True when ?expand=all was requested (expand every known relation).
     *
     * @var bool
     */
    public $expandAll = false;
    /**
     * Re-entrancy guard so relation expansion stays depth-limited.
     *
     * @var int
     */
    public $expandDepth = 0;
    /**
     * Depth of the current getter() serialization stack. Non-zero means we are
     * serializing an object (or one of its sub-objects) and any listem()/getter
     * call is INTERNAL, not the entity the API route targeted. Expansion is
     * gated on this being 0 so it only decorates the top-level request and
     * never leaks into the many internal list/getter calls fired while
     * serializing relations.
     *
     * @var int
     */
    public $getterDepth = 0;
    /**
     * Set while count() is borrowing listem() to reach recordsFiltered. The
     * row query and every per-row formatter are then skipped -- see the note
     * in FOGManagerController::complex(). Refs GH-707.
     *
     * @var bool
     */
    public $countOnly = false;
    /**
     * Related objects already resolved while formatting the current grid.
     *
     * Keyed 'class:id'. Emptied at the top of every listem() call so it can
     * never outlive one grid render: the services hold one scope for their
     * whole lifetime, and a cache that persisted between calls would keep
     * serving an image or host by its old name until the daemon restarted.
     *
     * @var array
     */
    public $relCache = [];
    /**
     * Group memberships for the hosts on the grid page being rendered.
     *
     * Keyed host id => list of ['id' => int, 'name' => string], in the order
     * assignment resolution walks the groups. Filled by ONE pair of queries
     * in the Groups column's primer and read by its formatter -- the same
     * per-page batching $relCache does for the foreign-key columns, and for
     * the same reason: a lookup per row here is GH-707 again.
     *
     * Emptied at the top of every listem() call, exactly as $relCache is.
     *
     * @var array
     */
    public $hostGroupCache = [];
    /**
     * What each group on the grid page being rendered grants.
     *
     * Keyed group id => list of already-translated strings, one per kind of
     * grant the group carries and none for a kind it does not. Filled by ONE
     * query in the Grants column's primer and read by its formatter, on the
     * same per-page batching rule as $relCache and $hostGroupCache.
     *
     * Emptied at the top of every listem() call, exactly as those are.
     *
     * @var array
     */
    public $groupGrantCache = [];
    /**
     * The names of the networks each iPXE menu entry is limited to (#2313),
     * by entry id, for the Networks column of the menu grid. An entry with
     * none has no key. Filled by ONE query in the column's primer, and
     * emptied at the top of every listem() call, as $groupGrantCache is.
     *
     * @var array
     */
    public $menuNetworkCache = [];
    /**
     * The ?fields= trim armed for the emitter, or null. Keys: kind
     * ('list' or 'single'), class (lowercased) and keys (friendly names
     * asked for). Consumed by RouteResponse::printer().
     *
     * @var array|null
     */
    public $emitFields = null;
    /**
     * The /api/v1 data-layer shaping armed for the emitter, or null (ADR 0050
     * section 9). Keys: kind ('list' or 'single'), class (lowercased), table
     * and columns (a list's output key => database column). Only the
     * dispatched list and single GET arm it, and the body after a create or
     * an update; RouteResponse::printer() applies it and clears it.
     *
     * @var array|null
     */
    public $v1Arm = null;
    /**
     * Where the list page the emitter is about to send starts and how long
     * it is, for the v1 `page` block. Written by RouteListing::paginate() and
     * RouteQuery::_cursorEnvelope(); read only when $v1Arm is armed.
     *
     * @var array
     */
    public $v1Page = ['start' => null, 'length' => null];
    /**
     * The list a v2 handler asks for, or null when the request's own query
     * says it (ADR 0050). Keys: `filter` (model key => value, or a map of
     * operators), `sort` (as RouteQuery::_requestSort() answers), `cursor`
     * and `limit`. `bind` is what the cursor belongs to, besides the class and
     * the sort (RouteQuery::_cursorSeal()). The rows then carry the model's own columns only.
     *
     * @var array|null
     */
    private $_v2List = null;

    /**
     * The entity tag of the object the request answers with, or null when
     * the route sends none. RouteResponse sends it.
     *
     * @var string|null
     */
    public $entityTag = null;
    /**
     * The scope of a REST read route.
     *
     * @param string $routeName The matched route's name.
     * @param string $class     The class the path names.
     *
     * @return self
     */
    public static function forRoute($routeName, $class)
    {
        $scope = new self();
        $scope->beginRoute($routeName, $class);

        return $scope;
    }
    /**
     * Records the class of a REST read route about to run (#2719).
     *
     * Only what belongs to the dispatched route is reset. The emit class and
     * the nested class map stay: a read that authentication made is part of
     * the same request.
     *
     * @param string $routeName The matched route's name.
     * @param string $class     The class the path names.
     *
     * @return void
     */
    public function beginRoute($routeName, $class)
    {
        $this->ownerClass = null;
        $this->queryRoute = in_array($routeName, ['list', 'indiv'], true)
            ? $routeName
            : null;
        $this->emitFields = null;
        $this->v1Arm = null;
        $this->v1Page = ['start' => null, 'length' => null];
        // The other list-envelope routes also get the v1 shape, but not
        // sort, fields or cursor (ADR 0050 section 9). pendingmacs lists
        // macaddressassociation, whatever class the path names.
        $this->v1Listing = in_array(
            $routeName,
            ['active', 'search', 'pendingmacs'],
            true
        )
            ? ('pendingmacs' === $routeName
                ? 'macaddressassociation'
                : strtolower((string)$class))
            : null;
        // active and search answer through listem() too.
        if (in_array(
            $routeName,
            ['list', 'count', 'names', 'ids', 'indiv', 'active', 'search'],
            true
        )) {
            $this->ownerClass = strtolower((string)$class);
        }
    }
    /**
     * Whether this read is the dispatched REST read of $classname, once.
     *
     * @param string $classname The class name.
     *
     * @return bool
     */
    public function takeOwnerRead($classname)
    {
        // getIds()/getNames() are in-process reads, never the route's own.
        if (0 !== $this->internalReads
            || null === $this->ownerClass
            || strtolower((string)$classname) !== $this->ownerClass
        ) {
            return false;
        }
        $this->ownerClass = null;

        return true;
    }
    /**
     * Whether a list read shows only the rows of the caller's sites (#3414).
     *
     * Yes for the dispatched REST read, and for each other read a signed-in
     * person makes: a page list, a total, a report. No for code that opted
     * out by name (every*(), getList(), getIds(), getNames(), getCount()),
     * for a machine request (a daemon, FOS, iPXE, the client, the agent) and
     * for a process with no signed-in user (the installer, a script). A
     * group's member check and the bundle lock's grantor count opt out, or
     * the check that counts rows outside the caller's sites would never find
     * one.
     *
     * @param bool $ownerRead What takeOwnerRead() answered.
     *
     * @return bool
     */
    public function ownerRuleOn($ownerRead = false)
    {
        return $ownerRead
            || (0 === $this->everyOwner
                && !defined('FOG_MACHINE_REQUEST')
                && RouteQuery::_actingUserID() > 0);
    }
    /**
     * Runs a read that must see the rows of every owner.
     *
     * @param callable $read The read.
     *
     * @return mixed What the read returns.
     */
    public function everyOwner(callable $read)
    {
        $this->everyOwner++;
        try {
            return $read();
        } finally {
            $this->everyOwner--;
        }
    }
    /**
     * Whether this list is the dispatched search, active or pendingmacs
     * read, once.
     *
     * @param string $classname The class name.
     *
     * @return bool
     */
    public function takeV1Listing($classname)
    {
        if (null === $this->v1Listing
            || 0 !== $this->internalReads
            || strtolower((string)$classname) !== $this->v1Listing
        ) {
            return false;
        }
        $this->v1Listing = null;

        return true;
    }
    /**
     * The dispatched route when it takes ?sort= and ?fields=, or null.
     *
     * @return string|null 'list', 'indiv' or null
     */
    public function queryRoute()
    {
        return $this->queryRoute;
    }
    /**
     * Starts the narrowing of the related rows a dispatched read reports
     * (#2725).
     *
     * It returns false when the narrowing is already on, so a nested read
     * never ends the outer read's.
     *
     * @param bool $ownerRead What takeOwnerRead() answered.
     *
     * @return bool true when this call set it, so the caller ends it
     */
    public function beginNarrow($ownerRead)
    {
        if (!$ownerRead || $this->narrow) {
            return false;
        }
        $this->narrow = true;

        return true;
    }
    /**
     * Ends the narrowing. Only for the caller beginNarrow() answered true.
     *
     * @return void
     */
    public function endNarrow()
    {
        $this->narrow = false;
    }
    /**
     * Whether the related rows of this read are narrowed.
     *
     * @return bool
     */
    public function isNarrow()
    {
        return $this->narrow;
    }
    /**
     * Enters a getIds() or getNames() read.
     *
     * @return void
     */
    public function beginInternalRead()
    {
        $this->internalReads++;
    }
    /**
     * Leaves a getIds() or getNames() read.
     *
     * @return void
     */
    public function endInternalRead()
    {
        $this->internalReads--;
    }
    /**
     * Whether an internal caller is behind this read.
     *
     * @return bool
     */
    public function isInternalRead()
    {
        return 0 !== $this->internalReads;
    }
    /**
     * Records the class a flat, single-entity payload belongs to.
     *
     * @param string $classname The lowercased class name.
     *
     * @return void
     */
    public function emitAs($classname)
    {
        $this->emitClass = $classname;
    }
    /**
     * The class the payload in flight belongs to, for the field policy.
     *
     * @return string
     */
    public function emitClass()
    {
        return $this->emitClass;
    }
    /**
     * Records that $key of $parent holds an entity of class $child.
     *
     * @param string $parent The class of the entity being built.
     * @param string $key    The key the child is stored under.
     * @param string $child  The child's class.
     *
     * @return void
     */
    public function nest($parent, $key, $child)
    {
        $this->nestedClasses[$parent][$key] = $child;
    }
    /**
     * The nested-object class map, for the field policy's nested walk.
     *
     * @return array
     */
    public function nestedClasses()
    {
        return $this->nestedClasses;
    }
    /**
     * Reads the ?expand=a,b,c[,all] parameter into the expansion state.
     *
     * Called once at the entry of a list or a single read. Resets any prior
     * state, so one request that serves several entities stays clean.
     *
     * @param mixed $raw The parameter, or null when absent.
     *
     * @return void
     */
    public function parseExpand($raw)
    {
        $this->expand = [];
        $this->expandAll = false;
        $this->expandDepth = 0;
        if ($raw === null || $raw === false || $raw === '') {
            return;
        }
        $tokens = array_filter(
            array_map('trim', explode(',', strtolower((string)$raw)))
        );
        if (in_array('all', $tokens, true)) {
            $this->expandAll = true;
        }
        $this->expand = array_values($tokens);
    }
    /**
     * True when the client asked for any relation expansion.
     *
     * @return bool
     */
    public function expandRequested()
    {
        return $this->expandAll || !empty($this->expand);
    }
    /**
     * True when a specific relation token was requested (or ?expand=all).
     *
     * @param string $token The relation token to test.
     *
     * @return bool
     */
    public function wantsExpand($token)
    {
        return $this->expandAll || in_array($token, $this->expand, true);
    }
    /**
     * Empties the per-grid caches, at the top of every list.
     *
     * @return void
     */
    public function resetGridCaches()
    {
        $this->relCache = [];
        $this->hostGroupCache = [];
        $this->groupGrantCache = [];
        $this->menuNetworkCache = [];
    }
    /**
     * Makes this scope read a list for a v2 handler.
     *
     * The ordinary entity list uses V2Entity::rows() to shape and hide
     * secrets. The peer export supplies its own closed column projection
     * and additional ownership predicate. Neither comes from the request.
     *
     * @param array $list See $_v2List.
     *
     * @return void
     */
    public function useV2List(array $list)
    {
        $this->_v2List = $list;
    }
    /**
     * The list a v2 handler asked for, or null.
     *
     * @return array|null
     */
    public function v2List()
    {
        return $this->_v2List;
    }
}
