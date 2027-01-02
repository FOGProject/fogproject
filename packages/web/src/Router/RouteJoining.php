<?php
/**
 * Joining rows: the association routes that add, update and remove the links between two entities.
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
use FOG\Exception\DuplicateKey;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Site;

/**
 * Joining rows: the association routes that add, update and remove the links between two entities.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteJoining extends FOGBase
{
    /**
     * Whether a request value is a whole number: an int, or a string of
     * digits only (#2843).
     *
     * @param mixed $id The value from the request body.
     *
     * @return bool
     */
    public static function _isWholeId($id)
    {
        return is_int($id) || (is_string($id) && ctype_digit($id));
    }
    /**
     * The ids a PUT join body names, as ints (#2843).
     *
     * _buildSql() compiles a '%' in a scalar filter value to LIKE, so an id
     * of '%' would name every row of the class and the bulk edit would write
     * them all. Every input that matched correctly before still does:
     * - an absent ids, or a scalar '' or null, is an empty list: nothing
     *   matches;
     * - a bare whole id (int or digit string) is the list of that one id;
     * - an element or scalar that is a float with no fraction (7.0) is that
     *   int, because the equality filter matched it before;
     * - an int of 0 or less is kept and matches nothing.
     * Any other element or scalar (_isWholeId() and the float above are the
     * whole numbers) answers 400, with nothing read or written. The
     * exception reaches joining()'s caller, as the other join
     * refusals do.
     *
     * @param object $vars The decoded request body.
     *
     * @throws \Exception 400 when ids holds a value that is not a whole number.
     *
     * @return array The ids as ints.
     */
    private static function _joinIds($vars)
    {
        // `??` turns an absent or null ids into [] already.
        $raw = $vars->ids ?? [];
        if ('' === $raw) {
            $raw = [];
        } elseif (!is_array($raw)) {
            $raw = [$raw];
        }
        $ids = [];
        foreach ($raw as $id) {
            if (is_float($id)
                && is_finite($id)
                && floor($id) === $id
                && abs($id) < PHP_INT_MAX
            ) {
                $id = (int)$id;
            }
            if (!self::_isWholeId($id)) {
                $ids = null;
                break;
            }
            $ids[] = (int)$id;
        }
        if (null === $ids) {
            throw new \Exception(
                _('Each id must be a whole number.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $ids;
    }
    /**
     * The rows a bulk update writes: the named ids that a GET of the list
     * shows the caller, with the same two site rules (#3427). A row of the
     * acting person is judged by every reference, as in
     * Route::_assertTargetVisible().
     *
     * Its own query and not listem(): a list takes ?start= and ?length= from
     * the request, so a write left rows out, and it builds every column of
     * every row, so many ids ran out of memory (#3434).
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param int[]  $ids       The ids the body names.
     *
     * @return object `data`: one object with an `id` for each row
     */
    private static function _joinRows($classname, $classVars, array $ids)
    {
        $table = $classVars['databaseTable'];
        $column = $classVars['databaseFields']['id'];
        $rows = [];
        // An id named twice is one row, also when a chunk lies between.
        foreach (array_chunk(array_unique($ids), 1000) as $chunk) {
            $sql = RouteQuery::_buildSql(
                sprintf('SELECT `%s` FROM `%s`', $column, $table),
                $classVars,
                ['id' => $chunk],
                false,
                'AND',
                'id',
                RouteQuery::_andWhere(
                    RouteQuery::_requestScopeWhere($classname, "`$column`"),
                    RouteQuery::_ownerScopeWhere($classname, $classVars, $table, true)
                )
            );
            $res = self::$DB->query($sql['sql'], [], $sql['params']);
            // No rows would answer 202 for a write that did nothing.
            if (false !== $res->error) {
                throw new \RuntimeException('bulk update: the row query failed');
            }
            foreach ((array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
                $rows[] = (object)['id' => (int)$row[$column]];
            }
        }

        return (object)['data' => $rows];
    }
    /**
     * Applies one PUT body to every item the join names.
     *
     * The bulk half of joining(): re-reads the named ids through _joinRows()
     * rather than loading them directly, then copies the body onto each and
     * saves it. That indirection is load-bearing -- _joinRows() applies the
     * site rules, so a PUT naming an id outside the caller's site scope
     * simply gets a shorter list back rather than writing to it.
     *
     * Each object then goes through the same guards and field copy as
     * edit(), in the same order: the name check, the task-type check on
     * both ends, and _applyEditFields(). This loop used to copy the fields
     * itself. It re-set every field the body did not name to its own
     * stored value, so User::set() re-hashed the stored password hash and
     * locked the account out, and it skipped the server-owned refusal and
     * both assertions. GH-1950.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _joiningUpdate($classname, $classVars, $vars)
    {
        // Whole numbers only, before anything else reads the body:
        // _buildSql() compiles a '%' in a scalar id to LIKE, so '%' named
        // every row of the class (#2843). '*' and '+' are not rewritten on
        // this path (expandSearchWildcards() runs only for URL and search
        // input), so they would have matched nothing.
        $ids = self::_joinIds($vars);
        RouteFieldPolicy::assertListSize('ids', $vars->ids ?? null);
        RouteEntityWrite::_assertListSizes($classname, $vars);
        // The join of a host or a group writes no certificate grant, so a
        // body that names one is refused and not answered with success
        // (#4440).
        if (('host' === $classname || 'group' === $classname)
            && property_exists($vars, 'certificates')
        ) {
            RouteEntityWrite::_refuseUnwrittenLists(
                $classname,
                (object)['certificates' => $vars->certificates]
            );
        }
        // Before _assertEditReferences() below reads it.
        RouteEntityWrite::_normalizeGroupFlag($classname, $vars);
        // Before the first object is touched (#2295).
        RouteEntityWrite::_assertListsInScope($vars);
        if ('group' === $classname && isset($vars->imageID)) {
            foreach ($ids as $id) {
                RouteEntityWrite::_assertGroupImageInScope(
                    $vars,
                    array_merge(
                        (new Group($id))->targetHostIDs(),
                        (array)($vars->hosts ?? [])
                    )
                );
            }
        }
        RouteEntityWrite::_assertGrantIdsWhole($classname, $vars);
        $classes = self::_joinRows($classname, $classVars, $ids);
        // Every id looked up before anything is written (#3392). Only the rows
        // found: a hidden object is answered as a missing one (#4165).
        RouteEntityWrite::_assertListIdsExist($classname, $vars, null, false, array_column($classes->data, 'id'));
        // One MAC belongs to one host: a MAC list for two or more hosts
        // would give the same MAC to each, moving it from the first to the
        // next. Refused before any write (#2763).
        if ('host' === $classname
            && isset($vars->macs)
            && count(Host::parseMacList((array)$vars->macs)) > 0
            && count($classes->data) > 1
        ) {
            throw DuplicateKey::hostMac('macs');
        }
        // A rename or a description change of sites the caller may not
        // manage is refused once, for every site the loop below will save,
        // before the first one is saved: Site::save() would refuse the second
        // site only after the first was renamed (#2748). It checks the ids
        // _joinRows() found, not the raw body ids. The body ids are whole
        // numbers (_joinIds()), so they no longer resolve to many sites.
        if ('site' === $classname
            && (isset($vars->name) || isset($vars->description))
        ) {
            Site::assertCanManage(
                array_column((array)$classes->data, 'id'),
                'site.edit'
            );
        }
        // Every object's references, before the first one is saved: a
        // refusal on the second object must not leave the first changed.
        foreach ($classes->data as $row) {
            $copy = self::getClass($classname, $row->id);
            // A row deleted since _joinRows() answers 404 before anything is
            // written (#2929).
            RouteTasking::_requireFound($copy, true);
            RouteEntityWrite::_assertEditReferences(
                $copy,
                $classname,
                $classVars,
                $vars
            );
            RouteEntityWrite::_assertNewHostsOfEdition($copy, $classname, $vars);
            // A MAC another host owns refuses the whole bulk edit with 409,
            // before the first object is written (#2763).
            if ('host' === $classname && isset($vars->macs)) {
                $copy->assertMacsFree((array)$vars->macs, 'macs');
            }
            if ('storagenode' === $classname) {
                RouteEntityWrite::askStoreClash((int)$row->id, array_column($classes->data, 'id'));
            }
        }
        // The task-type gate and the storage-group rule read the values
        // after the body is applied, so they run on an unsaved copy of every
        // object first, in edit()'s order: a refusal on the second object
        // must not leave the first saved (#2313). The save loop repeats the
        // task-type gate; it can no longer refuse there.
        // The #2384 refusals (a scheduled task, a grant) and the deploy
        // policy of a multicast session (#4643) run here too, for the
        // classes they apply to, so they are not met after the first object
        // is saved.
        if (in_array(
            $classname,
            [
                'task',
                'scheduledtask',
                'multicastsession',
                'group',
                'bundleitem',
                'groupbundleassociation',
                'hardwaremodelbundleassociation',
                'hardwaremodelimageassociation',
                'hardwaremodelrule',
                'hardwaremanufacturer',
                'hardwaremanufactureralias'
            ],
            true
        )
            || RouteEntityWrite::_isGroupGrantClass($classname)
        ) {
            foreach ($classes->data as $row) {
                $copy = self::getClass($classname, $row->id);
                RouteTasking::_requireFound($copy, true);
                if ('group' === $classname) {
                    // The body's hosts in memory, so the members are the
                    // ones the group will hold.
                    if (isset($vars->hosts)) {
                        $copy->addHost($vars->hosts);
                    }
                    RouteEntityWrite::_assertGroupGrantInScope($copy, $vars);
                    continue;
                }
                $grantBefore = RouteEntityWrite::_groupGrantKey($copy, $classname);
                $bundleItemBefore = RouteEntityWrite::_bundleItemKey($copy, $classname);
                $groupBundleBefore = RouteEntityWrite::_groupBundleKey($copy, $classname);
                $schedBefore = RouteEntityWrite::_scheduledKey(
                    $copy,
                    $classname,
                    $classVars
                );
                RouteEntityWrite::_assertEditName($copy, $classname, $vars);
                RouteEntityWrite::_assertTaskTypeOf($copy, $classname);
                $policyBefore = RouteEntityWrite::_firmwarePolicyBefore($copy, $classname);
                $captureBefore = RouteEntityWrite::_captureKey($copy, $classname);
                $sessionBefore = RouteEntityWrite::_sessionKey($copy, $classname);
                RouteEntityWrite::_applyEditFields($copy, $classname, $classVars, $vars);
                RouteEntityWrite::_assertTaskTypeOf($copy, $classname);
                RouteEntityWrite::_assertCaptureAllowed($copy, $classname, $captureBefore);
                RouteEntityWrite::_assertSessionVerified($copy, $classname, $sessionBefore);
                RouteEntityWrite::_assertFirmwarePolicyOf($copy, $classname, $policyBefore);
                RouteEntityWrite::_assertScheduledMulticastOneGroup($copy, $classname);
                RouteEntityWrite::_assertScheduledEditInScope(
                    $copy,
                    $classname,
                    $classVars,
                    $schedBefore
                );
                RouteEntityWrite::_assertScheduledDeployInScope($copy, $classname, $schedBefore);
                RouteEntityWrite::_assertGroupGrantRowInScope(
                    $copy,
                    $classname,
                    $grantBefore
                );
                RouteEntityWrite::_assertBundleItemGrantInScope(
                    $copy,
                    $classname,
                    $bundleItemBefore
                );
                RouteEntityWrite::_assertGroupBundleGrantInScope(
                    $copy,
                    $classname,
                    $groupBundleBefore
                );
            }
        }
        // One transaction for every object (scorecard row 66): a clash, or
        // any other failure, on object N rolls back objects 1 to N-1, so a
        // 409 means nothing changed. The history and audit rows save() writes
        // are rows in the same database, so they roll back with it. A refusal
        // (_assertEditName() and the checks in _applyEditFields()) is a
        // thrown RouteProblem, so transaction() rolls it back too.
        $saveFailed = false;
        $endedTasks = [];
        try {
            self::$DB->retryTransaction(
                static function () use (
                    $classes,
                    $classname,
                    $classVars,
                    $vars,
                    &$saveFailed,
                    &$endedTasks
                ) {
                    $endedTasks = [];
                    foreach ($classes->data as $row) {
                        $c = self::getClass($classname, $row->id);
                        // A row deleted after _joinRows() is not found here, and
                        // save() would re-create it, or overwrite another row
                        // that holds the body's unique value. Answer 404
                        // instead; transaction() rolls back every row, as
                        // for the refusals below (#2929).
                        RouteTasking::_requireFound($c, true);
                        // Mirrors edit(), so one object behaves the same
                        // through PUT /{class}/join as through
                        // PUT /{class}/{id}. GH-1950.
                        RouteEntityWrite::_assertEditName($c, $classname, $vars);
                        RouteEntityWrite::_assertTaskTypeOf($c, $classname);
                        $policyBefore = RouteEntityWrite::_firmwarePolicyBefore($c, $classname);
                        $stateBefore = RouteEntityWrite::_editState($c);
                        $placed = RouteEntityWrite::_placedItems($c, $classname);
                        RouteEntityWrite::_applyEditFields(
                            $c,
                            $classname,
                            $classVars,
                            $vars
                        );
                        RouteEntityWrite::_assertTaskTypeOf($c, $classname);
                        RouteEntityWrite::_assertFirmwarePolicyOf($c, $classname, $policyBefore);
                        RouteEntityWrite::_assertNodeComplete($c);
                        RouteEntityWrite::_assertReplicationAddress($c);
                        self::_applyJoiningAssociations(
                            $c,
                            $classname,
                            $vars
                        );
                        $placesBefore = RouteEntityWrite::_places(
                            $classname,
                            array_merge($placed, RouteEntityWrite::_placedItems($c, $classname))
                        );
                        // Store the data and recreate.
                        // If failed present so.
                        if (!RouteEntityWrite::_saveEdited($c, $endedTasks, $stateBefore)) {
                            $saveFailed = true;
                            throw new \RuntimeException('save failed');
                        }
                        RouteEntityWrite::_assertPlacesSeen($classname, $placesBefore, $vars);
                        unset($c);
                    }
                }
            );
            RouteEntityWrite::_finishEndedTasks($endedTasks);
        } catch (\RuntimeException $e) {
            // Rolled back. Any other failure (DuplicateKey, a PDOException)
            // is rolled back by transaction() and reaches joining() as it
            // did before.
            if (!$saveFailed) {
                throw $e;
            }
            RouteEntityWrite::_refuseBadReference($classname, $classVars, $vars);
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * Applies the join-table changes a joining PUT body asks for.
     *
     * Reads almost identically to _applyCreateAssociations() and is NOT the
     * same thing, which is the reason it has a name of its own. Three arms
     * differ, and each difference is what the verb means:
     *
     * - host takes `macs` through addMAC(), adding secondaries to a host
     *   that already exists, where create() has to shift the first off the
     *   list into addPriMAC() before the row has an id;
     * - host takes `modules` through addModule() rather than
     *   set('modules'), because the object is loaded and the create is
     *   assigning a column on an unsaved one;
     * - group takes `imageID` unconditionally, where create() only honors it
     *   alongside `hosts`.
     *
     * image, snapin and printer are byte-identical to create's. Folding the
     * whole switch together for those three would mean a flag parameter
     * selecting between the other three, which hides the distinctions above
     * rather than removing them.
     *
     * @param object $c         The loaded item being joined to.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _applyJoiningAssociations($c, $classname, $vars)
    {
        switch ($classname) {
            case 'host':
                if (isset($vars->macs)) {
                    $c->addMAC($vars->macs);
                }
                if (isset($vars->snapins)) {
                    $c->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $c->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $c->addModule($vars->modules);
                }
                if (isset($vars->groups)) {
                    $c->addGroup($vars->groups);
                }
                break;
            case 'group':
                if (isset($vars->hosts)) {
                    $c->addHost($vars->hosts);
                }
                if (isset($vars->snapins)) {
                    $c->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $c->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $c->addModule($vars->modules);
                }
                // isset(), like every sibling guard: a group
                // join without an imageID otherwise emits an
                // "Undefined property" warning, which would
                // become a fatal under an ErrorException
                // converter. Only reachable at all since the
                // route stopped answering 501 (#919).
                if (isset($vars->imageID)) {
                    // See RouteEntityWrite::_addGroupImage().
                    if ('' === $vars->imageID || false === $vars->imageID) {
                        throw new \Exception(_('Select a valid image'));
                    }
                    $c->addImage($vars->imageID);
                }
                break;
            case 'image':
            case 'snapin':
                if (isset($vars->hosts)) {
                    $c->addHost($vars->hosts);
                }
                if (isset($vars->storagegroups)) {
                    $c->addGroup($vars->storagegroups);
                }
                break;
            case 'printer':
                if (isset($vars->hosts)) {
                    $c->addHost($vars->hosts);
                }
        }
    }
    /**
     * Creates the named groups a POST body asks for, then attaches hosts.
     *
     * Name-addressed rather than id-addressed: each name is created if it
     * does not exist and reused if it does, so the route is idempotent on
     * the names it is given. joining() refuses this verb for every class but
     * `group` before reaching here.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $classname The lowercased class name.
     * @param object $classman  The class's manager.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _joiningCreate(ReadScope $scope, $classname, $classman, $vars)
    {
        // `hosts` is a list or it is not sent. A scalar or an object made
        // count() throw a TypeError on PHP 8, after the first group had
        // been created. Refused here, before any write. A falsy value
        // (null, false, "", 0, "0") stays the no-op it always was.
        if (isset($vars->hosts) && $vars->hosts && !is_array($vars->hosts)) {
            $message = _('hosts must be a list of host ids');
            throw RouteProblem::message(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                RouteEntityWrite::_fieldProblem('hosts', 'validation.invalid', $message)
            );
        }
        // `names` is a list of strings or it is not sent, as `hosts` above.
        // A scalar, an object or a list with a non-string reached the
        // foreach below unchecked. Refused here, before any write. null,
        // absent and [] are unchanged; so is a falsy scalar, as for `hosts`.
        if (isset($vars->names) && $vars->names) {
            $namesOk = is_array($vars->names);
            if ($namesOk) {
                foreach ($vars->names as $raw) {
                    if (!is_string($raw)) {
                        $namesOk = false;
                        break;
                    }
                }
            }
            if (!$namesOk) {
                $message = _('names must be a list of strings');
                throw RouteProblem::message(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    RouteEntityWrite::_fieldProblem('names', 'validation.invalid', $message)
                );
            }
        }
        // No certificate grant is written here, so the body that names one is
        // refused (#4440).
        if (('host' === $classname || 'group' === $classname)
            && property_exists($vars, 'certificates')
        ) {
            RouteEntityWrite::_refuseUnwrittenLists(
                $classname,
                (object)['certificates' => $vars->certificates]
            );
        }
        // Before any group is created (#2295).
        RouteFieldPolicy::assertListSize('hosts', $vars->hosts ?? null);
        RouteFieldPolicy::assertListSize('names', $vars->names ?? null, null, Route::NAMES_MAX_ITEMS);
        RouteEntityWrite::_assertListsInScope($vars);
        // Only `hosts` is applied here. A bad id refuses before the first
        // group is made (#3392).
        RouteEntityWrite::_assertListIdsExist(
            $classname,
            (object)['hosts' => ($vars->hosts ?? null) ?: []]
        );
        // Every name as the writer stores it (see _requestName()), all of
        // them before the first save, so a bad name refuses the request with
        // nothing written. " lab" is saved as "lab", so an untrimmed lookup
        // would miss the existing group and skip the group.edit check below.
        $names = [];
        $classVars = RouteRead::_classVars($classname);
        foreach ($vars->names as $raw) {
            $name = RouteEntityWrite::_requestName($raw);
            // A name the column cannot hold (#3392).
            $problems = [];
            RouteEntityWrite::_assertFieldLengths(
                $classname,
                $classVars,
                (object)['name' => $name],
                $problems
            );
            if (isset($problems['name'])) {
                $message = $problems['name']['message'];
                throw RouteProblem::message(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    RouteEntityWrite::_fieldProblem('names', 'validation.invalid', $message)
                );
            }
            $names[] = $name;
        }
        $ids = [];
        // The site of the groups made here (#3414), read for the first one.
        $site = null;
        foreach ($names as &$name) {
            $exists = $classman->exists($name);
            // A one-element list compiles to IN, an exact match. A scalar
            // '%' in the name would compile to LIKE and match every group
            // (#2843), where exists() above compares the name exactly.
            $id = Route::getIds(
                $classname,
                ['name' => [$name]]
            );
            if ($exists) {
                // An existing group is not net new: the hosts added below
                // edit it, so it needs group.edit, not only the route's
                // group.create (GH-1950). The refusal writes a DENIED audit
                // row (#2559).
                Authorization::assertPermission(
                    $classname . '.edit',
                    _('You do not have permission to edit an existing group')
                );
                foreach ($id as &$i) {
                    $ids[] = $i;
                    unset($i);
                }
                continue;
            }
            $site = $site ?? RouteEntityWrite::_newObjectSite($classname, $vars);
            $c = self::getClass($classname)
                ->set('name', $name);
            // #2756: the name was found missing above. A request that
            // created it first is a duplicate, never an overwrite: 409.
            $c->plainInsert();
            if (!$c->save()) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // Before the list below, which holds only what the caller sees.
            Site::addNewMember($classname, $c->get('id'), $site);
            $ids[] = $c->get('id');
            unset($name);
        }
        $classes = json_decode(json_encode(
            // Every group of the request: a page of them would leave the
            // others without their hosts (#4407).
            RouteRead::listem($scope, $classname, ['id' => $ids], true),
            JSON_UNESCAPED_UNICODE
        ));
        foreach ($classes->data as &$c) {
            $c = self::getClass($classname, $c->id);
            // `?? null` keeps a missing key quiet; `?: []` keeps the old
            // handling of a falsy value (false, "", 0): no hosts, still 201.
            if (count(($vars->hosts ?? null) ?: [])) {
                $c->addHost($vars->hosts);
            }
            // Store the data and recreate.
            // If failed present so.
            if (!$c->save()) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            unset($c);
        }
    }
    /**
     * Allows joining items.
     *
     * Static because runMatches() dispatches routed targets through
     * is_callable([Route::class, 'method']), which PHP 8 evaluates to false for
     * a non-static method reference. This was the only non-static target of
     * the 27 registered, so it was the only route that fell through to the
     * 501 at the bottom of runMatches() -- the join endpoint answered 501 for
     * every class and both verbs, and nothing it writes had ever executed
     * over HTTP.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string $class The class to join items to.
     *
     * @return void
     */
    public static function joining(ReadScope $scope, $class)
    {
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = RouteRead::_classVars($class);
            if ('POST' == self::$reqmethod) {
                if ($classname != 'group') {
                    throw new RouteProblem(
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
            }
            // Only PUT and POST read the body, and both read properties off
            // it, so a body that is not an object is refused here rather
            // than failing inside the handler. GH-1952.
            $vars = in_array(self::$reqmethod, ['PUT', 'POST'], true)
                ? RouteRequest::_requestObject()
                : null;
            $classman = self::getClass($class.'Manager');
            switch (self::$reqmethod) {
                case 'PUT':
                    self::_joiningUpdate($classname, $classVars, $vars);
                    break;
                case 'POST':
                    // One transaction: a refusal or a failure for one name
                    // leaves no group (#3392).
                    self::$DB->retryTransaction(
                        static function () use ($scope, $classname, $classman, $vars) {
                            self::_joiningCreate($scope, $classname, $classman, $vars);
                        }
                    );
                    break;
                default:
                    throw new RouteProblem(HTTPResponseCodes::HTTP_BAD_REQUEST);
            }
        } catch (DuplicateKey $e) {
            throw RouteEntityWrite::_duplicate($e);
        } catch (\Exception $e) {
            RouteEntityWrite::_refuseBadReference($classname, $classVars, $vars, $e);
            // PUT was in a transaction before, and keeps its answer.
            throw 'POST' === self::$reqmethod
                ? RouteProblem::caughtWrite($e)
                : RouteProblem::caught($e);
        }
    }
}
