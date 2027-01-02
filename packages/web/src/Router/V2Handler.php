<?php
/**
 * The operations of /api/v2, over the services v1 uses.
 *
 * PHP version 7.4+
 *
 * @category V2Handler
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\Host;
use FOG\TaskHandling\FosScreen;

/**
 * Reads a v2 request, calls the service and shapes its answer (ADR 0050).
 *
 * Each operation returns [status, body or null, header lines] and throws a
 * RouteProblem to refuse. Nothing here prints.
 *
 * @category V2Handler
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Handler extends FOGBase
{
    /**
     * The page size of a list that names none, and the largest one.
     */
    const LIMIT_DEFAULT = 100;
    const LIMIT_MAX = 1000;
    /**
     * The query parameters of each operation. Any other one is refused.
     */
    const QUERY = [
        'list' => ['limit', 'cursor', 'filter', 'sort', 'fields'],
        'peerExport' => ['limit', 'cursor', 'observations', 'imageAssignments', 'snapinAssignments', 'hostSettings', 'printerAssignments'],
        'get' => ['fields'],
        'listBiosProfileObservations' => ['limit', 'cursor'],
        'liveList' => ['limit', 'cursor', 'filter', 'sort', 'fields'],
    ];
    /**
     * The operations that take a body. Any other one refuses a body that is
     * more than an empty object, so a new action does too.
     */
    const WITH_BODY = [
        'create',
        'replace',
        'patch',
        'startTask',
        'removeAgentSeat',
        'approve',
        'allowAgain',
        'setFirmwareMinimum',
        'saveBiosProfile',
        'saveBiosProfileRevision',
        'renameBiosProfile',
        'uploadSnapinFiles',
        'importWim',
        'createWimEdition',
        'changeEngine',
        'moveToPool'
    ];
    /**
     * The body of a task start: v1 key => JSON types. The keys of GROUP_TASK
     * are for a group only.
     */
    const TASK_FIELDS = [
        'taskTypeID' => ['integer'],
        'biosProfileRevisionID' => ['integer'],
        'taskName' => ['string'],
        'shutdown' => ['boolean'],
        'debug' => ['boolean'],
        'wol' => ['boolean'],
        'deploySnapins' => ['boolean', 'integer'],
        'snapinAbortOnFailure' => ['boolean'],
        'cancelSnapins' => ['boolean'],
        'firmwareFirst' => ['boolean'],
        'passreset' => ['string'],
        'sessionjoin' => ['boolean'],
        'generation' => ['integer'],
        'imageID' => ['integer'],
        'conflicts' => ['string'],
        'splitByStorageGroup' => ['boolean'],
        'reportTaskConflicts' => ['boolean'],
        'targetHostIds' => ['array'],
    ];
    const GROUP_TASK = ['imageID', 'conflicts', 'splitByStorageGroup', 'targetHostIds'];

    /** @return array Task start fields applicable to this target. */
    public static function taskFields(string $class): array
    {
        return 'group' === $class ? self::TASK_FIELDS : array_diff_key(self::TASK_FIELDS, array_flip(self::GROUP_TASK));
    }
    /**
     * The fields of a task start that name an object: table and id column.
     */
    const TASK_REFERENCES = ['taskTypeID' => ['taskTypes', 'ttID'], 'imageID' => ['images', 'imageID']];
    /**
     * What a group task start does with a host that already has a task.
     */
    const CONFLICTS = ['exclude', 'replace'];
    /**
     * Fields that a model sorts together on a save, so a value can move from
     * one to another: HardwareModelRule::save() and the conditions (#3828). A
     * write of some of them could mix two conditions, so they go in together
     * (_withSorted()).
     */
    const SORTED = ['hardwaremodelrule' => ['source', 'mode', 'pattern', 'conditions']];
    /**
     * The 404 of a path whose object is not there, or is one the caller may
     * not see. Null when the operation can run.
     *
     * The dispatcher asks before it reads the key, the query and the body, so
     * a malformed request gives one answer for both (#3769). The operation
     * asks again: the object can go away in between.
     *
     * V2Scope::has() decides for the rows no v2 list shows the caller, in one
     * query. The checks of the operation come after it, for a boot PIN and for a
     * plugin that bounds the object and not the list.
     *
     * It is one transaction, in which a statement that fails throws, so an
     * object that cannot be read is a 500 and not a missing one.
     *
     * The transaction can run again (#3437). The first use of a hook event
     * writes its name, and the database can refuse that write.
     *
     * @param array $route An entry of V2Routes::all() with an id in its path.
     * @param int   $id    The id.
     *
     * @throws \PDOException when a read fails.
     *
     * @return RouteProblem|null
     */
    public static function missing(array $route, $id)
    {
        $class = $route['class'];
        try {
            self::$DB->retryTransaction(static function () use ($route, $class, $id) {
                if (!V2Scope::has($class, $id)) {
                    throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound($class));
                }
                $entity = RouteRead::_newEntity($class, $id);
                // load() keeps its error to itself, and an object that was not
                // read names no owner, so it would pass as visible.
                if (self::$DB->error) {
                    throw new \PDOException('The object of the path could not be read.');
                }
                if ('agentenrollment' === $class) {
                    // V2Scope shows the pending ones only, and the actions
                    // answer 409 for another. The host of the row decides, as
                    // in RouteAgent::agentEnrollmentDecide().
                    RouteQuery::_assertReadRowInScope($entity, $class, RouteRead::_classVars($class), true);

                    return;
                }
                self::_assertVisible($class, $entity, $id, 'GET' !== $route['method']);
            });
        } catch (RouteProblem $e) {
            return $e;
        }

        return null;
    }
    /**
     * Runs one operation.
     *
     * @param ReadScope $scope The scope of the read, armed for the route.
     * @param array     $route An entry of V2Routes::all().
     * @param int       $id    The id the path names, or 0.
     *
     * @return array [status, body or null, header lines]. A body is an array,
     *               or a stream that holds the JSON.
     */
    public static function handle(ReadScope $scope, array $route, $id)
    {
        $query = self::_query($route['op']);
        // A GET has no use for a body, so it ignores one, as HTTP says.
        if ('GET' !== $route['method'] && !in_array($route['op'], self::WITH_BODY, true)) {
            self::_refuseBody();
        }
        $class = $route['class'];
        if ('delete' === $route['op'] && !V2Routes::hasTag($class)) {
            self::_refuseMatch();
        }
        switch ($route['op']) {
            case 'openapi':
                return [HTTPResponseCodes::HTTP_SUCCESS, V2OpenAPI::document(), []];
            case 'list':
                return self::_list($scope, $class, $query);
            case 'peerExport':
                $observations = self::_text($query, 'observations');
                $assignments = self::_text($query, 'imageAssignments');
                $snapins = self::_text($query, 'snapinAssignments');
                $printers = self::_text($query, 'printerAssignments');
                if (array_key_exists('printerAssignments', $query) && ('host' !== $class || '1' !== $printers)) {
                    throw V2Entity::refuse([V2Entity::fieldError(
                        'printerAssignments',
                        'validation.invalid',
                        _('Printer assignments must be requested on the host export with printerAssignments=1.')
                    )]);
                }
                if (array_key_exists('snapinAssignments', $query) && ('host' !== $class || '1' !== $snapins)) {
                    throw V2Entity::refuse([V2Entity::fieldError(
                        'snapinAssignments',
                        'validation.invalid',
                        _('Snapin assignments must be requested on the host export with snapinAssignments=1.')
                    )]);
                }
                if (array_key_exists('imageAssignments', $query) && ('host' !== $class || '1' !== $assignments)) {
                    throw V2Entity::refuse([V2Entity::fieldError(
                        'imageAssignments',
                        'validation.invalid',
                        _('Image assignments must be requested on the host export with imageAssignments=1.')
                    )]);
                }
                $settings = self::_text($query, 'hostSettings');
                if (array_key_exists('hostSettings', $query) && ('host' !== $class || '1' !== $settings)) {
                    throw V2Entity::refuse([V2Entity::fieldError(
                        'hostSettings',
                        'validation.invalid',
                        _('Host settings must be requested on the host export with hostSettings=1.')
                    )]);
                }
                if (array_key_exists('observations', $query) && ('inventory' !== $class || '1' !== $observations)) {
                    throw V2Entity::refuse([V2Entity::fieldError(
                        'observations',
                        'validation.invalid',
                        _('Inventory observations must be requested with observations=1.')
                    )]);
                }
                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    V2PeerExport::read(
                        $scope,
                        $class,
                        self::_limit($query),
                        self::_text($query, 'cursor'),
                        '1' === $observations,
                        '1' === $assignments,
                        '1' === $snapins,
                        '1' === $settings,
                        '1' === $printers
                    ),
                    ['Cache-Control: no-store'],
                ];
            case 'get':
                return self::_get($scope, $class, $id, $query);
            case 'liveList':
                $node = null;
                // The log files belong to a node, which the caller has to see.
                // missing() asked already; the node can go away in between.
                if ('' !== $class) {
                    $node = RouteRead::_newEntity($class, $id);
                    RouteTasking::_requireFound($node);
                    self::_assertVisible($class, $node, $id, false);
                }

                return V2LiveList::answer($route, $id, $query, $node);
            case 'getScreen':
                // The router asked for the sites already. It is asked again
                // here, because this answer shows what a computer shows.
                $screen = Authorization::objectInScope('task', $id) ? FosScreen::view($id) : null;
                // A task with no screen answers as one that is not there.
                if (null === $screen) {
                    throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound($class));
                }

                return [HTTPResponseCodes::HTTP_SUCCESS, $screen, []];
            case 'approve':
                // The body is optional: an approval needs no host as a rule.
                return V2Service::decide($id, 'approve', self::_noBody() ? null : RouteRequest::_requestObject());
            case 'deny':
                return V2Service::decide($id, 'deny');
            case 'allowAgain':
                self::_refuseMatch();
                return V2Service::decide($id, 'allow-again', RouteRequest::_requestObject());
            case 'create':
                if ($route['secret']) {
                    return V2Service::issue($class, RouteRequest::_requestObject());
                }
                $body = V2Entity::body($class, RouteRequest::_requestObject());
                $newId = isset(V2Routes::SERVICES[$class])
                    ? V2Service::create($class, $body)
                    : self::_create($class, $body);

                return [
                    HTTPResponseCodes::HTTP_CREATED,
                    V2Entity::answer($class, $newId),
                    ['Location: ' . V2Router::base() . V2Routes::pathOf($class) . '/' . $newId]
                ];
            case 'replace':
            case 'patch':
                return self::_update($scope, $class, $id, 'replace' === $route['op']);
            case 'delete':
                if (isset(V2Routes::SERVICES[$class])) {
                    return self::_deleteService($class, $id);
                }
                // Before the lock and the If-Match compare of delete().
                self::_assertVisible($class, RouteRead::_newEntity($class, $id), $id);
                RouteEntityDelete::delete($class, $id);

                return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
            case 'startTask':
                return self::_startTask($scope, $class, $id);
            case 'getBiosProfiles':
                return RouteBiosProfiles::read($id);
            case 'listBiosProfileObservations':
                return RouteBiosProfiles::observations($id, self::_limit($query), self::_text($query, 'cursor'));
            case 'getBiosProfileRevision':
                return RouteBiosProfiles::revision($id, $route['profileId'], $route['revisionId']);
            case 'saveBiosProfile':
            case 'saveBiosProfileRevision':
                return RouteBiosProfiles::save($id, $route['profileId'] ?? null);
            case 'renameBiosProfile':
            case 'deleteBiosProfile':
                self::_refuseMatch();
                return RouteBiosProfiles::change($id, $route['profileId'], $route['op'] === 'deleteBiosProfile');
            case 'getBiosProfileResult':
                self::_load($class, $id);
                return RouteBiosProfiles::result($id);
            case 'cancel':
                self::_load($class, $id);
                $confirmation = 'task' === $class ? ($_SERVER['HTTP_FOG_TASK_CONFIRMATION'] ?? null) : null;
                if (null === $confirmation) {
                    RouteTasking::cancel($class, $id);
                } else {
                    RouteTasking::cancelConfirmed((int)$id, (string)$confirmation);
                }

                return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
            case 'serverInformation':
                return [HTTPResponseCodes::HTTP_SUCCESS, V2Service::serverInformation(), []];
        }

        return V2Service::action($route['op'], self::_load($class, $id));
    }
    /**
     * Refuses an If-Match on an object that v2 gives no tag of.
     *
     * No caller can have the tag, so there is no condition to check. A delete
     * that ignored the header would look as if it was checked, and a 412
     * would ask for a read that does not exist.
     *
     * @throws RouteProblem 422.
     *
     * @return void
     */
    private static function _refuseMatch()
    {
        if (null !== RouteRequest::requestHeader('HTTP_IF_MATCH')) {
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                'request.if_match_refused',
                _('No operation gives the ETag of this object, so an If-Match cannot be checked. Send the request without it.')
            );
        }
    }
    /**
     * Whether the request has no body.
     *
     * PHP gives php://input no bytes of a multipart form. That form is a body
     * that is no object, and _requestObject() refuses the empty text.
     *
     * @return bool
     */
    private static function _noBody()
    {
        return '' === trim(RouteRequest::_rawRequestBody()) && empty($_POST) && empty($_FILES);
    }
    /**
     * Refuses the body of an operation that takes none: 400 when it is not an
     * object, 422 for each field. No body and an empty object are the same.
     *
     * @throws RouteProblem 400 or 422.
     *
     * @return void
     */
    private static function _refuseBody()
    {
        if (self::_noBody()) {
            return;
        }
        $errors = [];
        foreach (get_object_vars(RouteRequest::_requestObject()) as $name => $value) {
            $errors[] = V2Entity::typeError($name, $value, []);
        }
        if (count($errors)) {
            throw V2Entity::refuse($errors);
        }
    }
    /**
     * Deletes an object of a service class, under its lock.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @return array
     */
    private static function _deleteService($class, $id)
    {
        $lock = self::_lock($class, $id);
        try {
            $entity = self::_load($class, $id);
            self::_requireMatch($class, $entity);

            return V2Service::delete($class, $entity);
        } finally {
            ETag::unlock($lock);
        }
    }
    /**
     * Takes the lock of an object that the caller may see. The check comes
     * first: a wait for the lock would show that a hidden object exists. The
     * caller loads the object again under the lock.
     *
     * @param string $class  The lowercased class.
     * @param int    $id     The id.
     * @param bool   $toOpen as _load()
     *
     * @return string The lock name, for ETag::unlock().
     */
    private static function _lock($class, $id, bool $toOpen = false)
    {
        self::_load($class, $id, $toOpen);

        return ETag::lock(RouteRead::_classVars($class)['databaseTable'], $id);
    }
    /**
     * Refuses with 412 when If-Match names another version. The generic
     * services do this themselves.
     *
     * @param string $class  The lowercased class.
     * @param object $entity The stored object.
     *
     * @return void
     */
    private static function _requireMatch($class, $entity)
    {
        $ifMatch = RouteEntityWrite::_ifMatch();
        if ('' !== $ifMatch) {
            RouteEntityWrite::_requirePrecondition($entity, $class, $ifMatch);
        }
    }
    /**
     * Refuses a row the caller may not see, with the 404 of a missing one.
     *
     * @param string $class  The lowercased class.
     * @param object $entity The object as it was read.
     * @param int    $id     The id.
     * @param bool   $write  False for a GET, which also shows a row of the
     *                       acting person.
     *
     * @return void
     */
    private static function _assertVisible($class, $entity, $id, $write = true)
    {
        // V2Scope alone holds the rule of a service class.
        if (!isset(V2Routes::SERVICES[$class])) {
            // A row on another site's host or group reads as missing (#2719).
            RouteQuery::_assertReadRowInScope($entity, $class, RouteRead::_classVars($class), $write);
        }
        V2Scope::assertVisible($class, $id);
    }
    /**
     * Makes an object, with its member lists.
     *
     * @param string $class The lowercased class.
     * @param object $body  What V2Entity::body() answered.
     *
     * @return int The new id.
     */
    private static function _create($class, $body)
    {
        $lists = V2Members::take($class, $body);
        RouteRequest::useBody($body);
        if (!count($lists)) {
            return RouteEntityWrite::create($class);
        }
        V2Members::authorize($class, 0, $lists);

        return self::_transaction(static function () use ($class, $body, $lists) {
            // First: V2Members::write() replaces the body, and a second run
            // would create from an empty one (#3437).
            RouteRequest::useBody($body);
            $id = RouteEntityWrite::create($class);
            V2Members::write($class, $id, $lists);

            return $id;
        });
    }
    /**
     * The transaction of a write and its member lists, run again when another
     * request ended it (#3437). The services inside let that error through,
     * so the answer for a last run that lost is made here.
     *
     * @param callable $work does the writes; its return value is returned
     *
     * @throws RouteProblem 500 when the database refused the last run
     *
     * @return mixed
     */
    private static function _transaction(callable $work)
    {
        try {
            return self::$DB->retryTransaction($work);
        } catch (\PDOException $e) {
            throw RouteProblem::caughtWrite($e);
        }
    }
    /**
     * Loads an object the caller may see, or refuses with 404.
     *
     * @param string $class  The lowercased class.
     * @param int    $id     The id.
     * @param bool   $toOpen The request edits this object: see
     *                       RouteTasking::_requireFound().
     *
     * @return object
     */
    private static function _load($class, $id, bool $toOpen = false)
    {
        $entity = RouteRead::_newEntity($class, $id);
        RouteTasking::_requireFound($entity, $toOpen);
        self::_assertVisible($class, $entity, $id);

        return $entity;
    }
    /**
     * One object.
     *
     * Read by the query a list uses, so the two answers are the same. A model
     * can change a field when it loads: TaskLog sets `ip` to the caller's.
     *
     * @param ReadScope $scope The scope of the request, for its entity tag.
     * @param string    $class The lowercased class.
     * @param int       $id    The id.
     * @param array     $query The checked query.
     *
     * @return array
     */
    private static function _get(ReadScope $scope, $class, $id, array $query)
    {
        $only = self::_fieldList($class, $query);
        // The tag first, and only for a row the caller may see. A change
        // between the two reads then gives an old tag, which If-Match
        // refuses. The other order gives an old body with a new tag.
        $entity = RouteRead::_newEntity($class, $id);
        // By count, not isValid(): a stored row with an empty required field is
        // in the list, so its own path answers it too.
        if (!Route::getCount($class, ['id' => $id])) {
            throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound($class));
        }
        self::_assertVisible($class, $entity, $id, false);
        RouteEntityWrite::_recordETag($scope, $entity, $class, 'indiv');
        $list = ReadScope::forRoute('list', $class);
        $list->useV2List(['filter' => ['id' => [$id]], 'sort' => null, 'cursor' => '', 'limit' => 1]);
        $rows = V2Entity::rows($class, (array)RouteRead::listem($list, $class)['data'], $only, [$id => $scope->entityTag]);
        if (!count($rows)) {
            $scope->entityTag = null;
            throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound($class));
        }

        return [HTTPResponseCodes::HTTP_SUCCESS, $rows[0], []];
    }
    /**
     * What a cursor belongs to, besides its list: the filter and the fields.
     * The order in which a client writes them says nothing.
     *
     * @param array      $filter The checked filter.
     * @param array|null $only   The fields of the answer, or null for all.
     *
     * @return array
     */
    public static function cursorBind(array $filter, $only)
    {
        $bind = [$filter, array_unique((array)$only)];
        ksort($bind[0]);
        foreach ($bind[0] as &$test) {
            if (is_array($test)) {
                ksort($test);
            }
        }
        unset($test);
        sort($bind[1]);

        return $bind;
    }
    /**
     * One page of a list.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string    $class The lowercased class.
     * @param array     $query The checked query.
     *
     * @return array
     */
    private static function _list(ReadScope $scope, $class, array $query)
    {
        $limit = self::_limit($query);
        $only = self::_fieldList($class, $query);
        $filter = self::_filter($class, $query['filter'] ?? []);
        $enrollmentState = 'pending';
        if ('agentenrollment' === $class) {
            $enrollmentState = $filter['state']['in'][0]
                ?? (('pending' === ($filter['state']['notIn'][0] ?? null)) ? 'denied' : 'pending');
        }
        $scope->useV2List([
            'filter' => $filter,
            'sort' => self::_sort($class, $query),
            'cursor' => self::_text($query, 'cursor'),
            'bind' => self::cursorBind($filter, $only),
            'enrollmentState' => $enrollmentState,
            'limit' => (int)$limit,
        ]);
        $tagged = V2Routes::hasTag($class) && (null === $only || in_array(V2Entity::TAG_FIELD, $only, true));
        // Outside the transaction: a run that is rolled back would keep a new
        // tag key in memory, and it signs the cursors and the tags.
        ETag::key();
        // One snapshot, so each tag is the one of the row beside it. It can
        // run again (#3799): the first use of a hook event writes its name,
        // and the database can refuse that write.
        list($page, $body) = self::$DB->retryTransaction(static function () use ($scope, $class, $only, $tagged, $limit) {
            // listem() takes the route's own read from the scope once, so
            // each run reads with a copy.
            $page = RouteRead::listem(clone $scope, $class);
            $stored = (array)$page['data'];
            $rest = [
                'page' => [
                    'limit' => (int)$limit,
                    'returned' => count($stored),
                    'total' => (int)$page['recordsFiltered'],
                    'nextCursor' => $page['nextCursor'],
                    'prevCursor' => $page['prevCursor'],
                ],
                'links' => [
                    'next' => $page['nextUrl'],
                    'prev' => $page['prevUrl'],
                ],
            ];
            if ('agentenrollment' === $class) {
                // Anyone can make these rows large (#4560).
                return [$page, HTTPResponseCodes::spoolRows(V2Service::enrollments($stored, $only), $rest, V2Router::JSON)];
            }
            $tags = $tagged ? V2Entity::tags($class, array_column($stored, 'id')) : [];

            return [$page, ['data' => V2Entity::rows($class, $stored, $only, $tags)] + $rest];
        });
        RouteResponse::emitLinkHeader($page);

        return [HTTPResponseCodes::HTTP_SUCCESS, $body, []];
    }

    /** @return int The validated standard v2 page size. */
    public static function _limit(array $query): int
    {
        $limit = $query['limit'] ?? (string)self::LIMIT_DEFAULT;
        if (!is_string($limit)
            || 1 !== preg_match('/^[1-9][0-9]{0,3}$/D', $limit)
            || (int)$limit > self::LIMIT_MAX
        ) {
            throw self::_refuse('limit', sprintf(_('limit is a whole number from 1 to %d.'), self::LIMIT_MAX));
        }
        return (int)$limit;
    }
    /**
     * Replaces or changes one object and answers it.
     *
     * @param ReadScope $scope   The scope of the read.
     * @param string    $class   The lowercased class.
     * @param int       $id      The id.
     * @param bool      $replace Whether the body is the whole object.
     *
     * @return array
     */
    private static function _update(ReadScope $scope, $class, $id, $replace)
    {
        // Two writes of one object run one after the other: the body check,
        // the write and the answer are one step. The edit service takes the
        // same lock again for If-Match, which the database counts.
        $lock = self::_lock($class, $id, true);
        try {
            return self::_updateLocked($scope, $class, $id, $replace);
        } finally {
            ETag::unlock($lock);
        }
    }
    /**
     * The work of _update(), under the lock of the object.
     *
     * @param ReadScope $scope   The scope of the read.
     * @param string    $class   The lowercased class.
     * @param int       $id      The id.
     * @param bool      $replace Whether the body is the whole object.
     *
     * @return array
     */
    private static function _updateLocked(ReadScope $scope, $class, $id, $replace)
    {
        $given = RouteRequest::_requestObject();
        $before = self::_load($class, $id, true);
        // The tag in the body is a second place for If-Match (Google AIP-154).
        $conditional = '' !== RouteEntityWrite::_ifMatch();
        if (V2Routes::hasTag($class) && is_string($given->{V2Entity::TAG_FIELD} ?? null)) {
            RouteEntityWrite::_requirePrecondition($before, $class, $given->{V2Entity::TAG_FIELD});
            $given = clone $given;
            unset($given->{V2Entity::TAG_FIELD});
            $conditional = true;
        }
        $read = $replace ? V2Entity::one($class, $before) : [];
        $body = V2Entity::body($class, $given, $before, $replace);
        // body() drops an unchanged value. A flag that the setting
        // FOG_FIRMWARE_WITH_DEPLOY added reads as true, but a true from a
        // PATCH is a person's request for it (#3147). A PUT sends every field
        // back, so there it says nothing.
        if (!$replace
            && 'task' === $class
            && true === ($given->firmwareFirst ?? null)
            && 1 === (int)$before->get('firmwareBySetting')
        ) {
            $body->firmwareFirst = 1;
        }
        // An off for a user is the decision of an administrator, also when a
        // sign-in turned API access off before (#4226). User::save() stores
        // that. A PUT too: it can only take access away.
        if ('user' === $class && false === ($given->api ?? null)) {
            $body->api = 0;
        }
        $body = self::_withSorted($class, $given, $body);
        self::_write($scope, $class, $id, $before, $body);
        // Only the changed fields were written. A writer that does not take
        // the lock (the web interface) can have changed another field since
        // $before was read, and a PUT says what every field is. Write those
        // too. A field written once is left alone: some models normalize it.
        // Not a SORTED one: the model sorts what the body says once more.
        if ($replace && !$conditional) {
            $now = RouteRead::_newEntity($class, $id);
            $again = (object)array_diff_key(
                (array)V2Entity::body($class, $given, $now, true, $read),
                array_diff_key((array)$body, array_flip(self::SORTED[$class] ?? []))
            );
            if ((array)$again) {
                $again = self::_withSorted($class, $given, $again);
                try {
                    self::_write($scope, $class, $id, $now, $again);
                } catch (RouteProblem $e) {
                    // The first write is committed, so do not refuse now. A
                    // hidden storage group that another writer took away stays
                    // away (#4165).
                    $rest = array_diff_key((array)$again, ['storagegroups' => 1, 'storagegroupID' => 1, 'primary' => 1]);
                    if (HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY !== $e->getCode()
                        || !isset(RouteEntityWrite::PLACED[$class])
                        || count($rest) === count((array)$again)
                    ) {
                        throw $e;
                    }
                    if ($rest) {
                        self::_write($scope, $class, $id, $now, (object)$rest);
                    }
                }
            }
        }
        // Read again, the tag first: see V2Entity::tags().
        RouteEntityWrite::_recordETag($scope, $before, $class, 'update');

        return [
            HTTPResponseCodes::HTTP_SUCCESS,
            V2Entity::one($class, RouteRead::_newEntity($class, $id), [$id => $scope->entityTag]),
            [],
        ];
    }
    /**
     * Adds the SORTED fields that the client sent to a body that changes one of
     * them. V2Entity::body() leaves out a value that is the stored one, and
     * another writer can change that one before this write locks the row.
     *
     * @param string $class The lowercased class.
     * @param object $given What the client sent.
     * @param object $body  What V2Entity::body() answered.
     *
     * @return object
     */
    private static function _withSorted($class, $given, $body)
    {
        $sorted = array_flip(self::SORTED[$class] ?? []);
        if (!array_intersect_key((array)$body, $sorted)) {
            return $body;
        }
        foreach (array_keys(array_diff_key($sorted, (array)$body)) as $name) {
            // A null stays out. A client reads it for conditions that cannot be
            // read, and must not remove those by sending it back.
            if (isset($given->$name)) {
                $body->$name = $given->$name;
            }
        }

        return $body;
    }
    /**
     * Writes a checked body through the edit service.
     *
     * @param ReadScope $scope  The scope of the read.
     * @param string    $class  The lowercased class.
     * @param int       $id     The id.
     * @param object    $before The object as it was read.
     * @param object    $body   What V2Entity::body() answered.
     *
     * @return void
     */
    private static function _write(ReadScope $scope, $class, $id, $before, $body)
    {
        if (isset(V2Routes::SERVICES[$class])) {
            self::_requireMatch($class, $before);
            if ((array)$body) {
                V2Service::update($class, $before, $body);
            }

            return;
        }
        $oldPrimary = isset($body->primac) ? (string)$before->get('mac') : '';
        $edit = clone $body;
        $lists = V2Members::take($class, $edit);
        V2Members::keepHidden($class, $id, $edit);
        RouteRequest::useBody($edit);
        // The edit service adds the old primary MAC back as an extra one,
        // whatever the list says. The v2 list is the whole set.
        $dropsPrimary = '' !== $oldPrimary && !in_array(strtolower($oldPrimary), $body->macs, true);
        $setsFlag = V2Members::setsOneFlag($class, $body);
        if (!count($lists) && !$dropsPrimary && !$setsFlag) {
            RouteEntityWrite::edit($scope, $class, $id);

            return;
        }
        if (count($lists)) {
            V2Members::authorize($class, $id, $lists);
        }
        self::_transaction(
            static function () use ($scope, $class, $id, $before, $edit, $lists, $oldPrimary, $dropsPrimary, $setsFlag) {
                // As in _create().
                RouteRequest::useBody($edit);
                RouteEntityWrite::edit($scope, $class, $id);
                if (count($lists)) {
                    V2Members::write($class, $id, $lists);
                }
                if ($setsFlag) {
                    V2Members::keepOneFlag($class, $before);
                }
                if ($dropsPrimary) {
                    (new Host($id))->removeMAC([$oldPrimary]);
                }
            }
        );
    }
    /**
     * Starts a task on a host or a group.
     *
     * 201 when it made a task, else 200: a snapin task can reuse the task a
     * host holds, and a wake-up makes none.
     *
     * @param ReadScope $scope The scope of the read.
     * @param string    $class `host` or `group`.
     * @param int       $id    The id.
     *
     * @return array
     */
    private static function _startTask(ReadScope $scope, $class, $id)
    {
        RouteRequest::useBody(self::_taskBody($class, RouteRequest::_requestObject()));
        $made = RouteTasking::taskHandles(RouteTasking::task($scope, $class, $id));
        $base = V2Router::base() . V2Routes::pathOf('task') . '/';
        $tasks = [];
        foreach ($made['tasks'] as $task) {
            $tasks[] = ['id' => (int)$task['id'], 'url' => $base . (int)$task['id']];
        }

        return [
            $made['created'] ? HTTPResponseCodes::HTTP_CREATED : HTTPResponseCodes::HTTP_SUCCESS,
            ['tasks' => $tasks],
            $made['created'] && 1 === count($tasks) ? ['Location: ' . $tasks[0]['url']] : []
        ];
    }
    /**
     * Checks the body of a task start and gives it its v1 keys.
     *
     * @param string $class `host` or `group`.
     * @param object $body  The decoded body.
     *
     * @return object
     */
    private static function _taskBody($class, $body)
    {
        $keys = [];
        foreach (array_keys(self::taskFields($class)) as $key) {
            $keys[V2Name::field($key)] = $key;
        }
        $vars = new \stdClass();
        $errors = [];
        foreach (get_object_vars($body) as $name => $value) {
            $error = V2Entity::typeError($name, $value, isset($keys[$name]) ? self::TASK_FIELDS[$keys[$name]] : []);
            if (null !== $error) {
                $errors[] = $error;
                continue;
            }
            $reference = self::TASK_REFERENCES[$keys[$name]] ?? null;
            if (null !== $reference && null !== V2Entity::missing($reference, [$value])) {
                $errors[] = V2Entity::noReference($name, $value);
                continue;
            }
            if ('conflicts' === $name && !in_array($value, self::CONFLICTS, true)) {
                $errors[] = V2Entity::fieldError(
                    $name,
                    'validation.invalid',
                    sprintf(_('This field takes one of these values: %s.'), implode(', ', self::CONFLICTS))
                );
                continue;
            }
            $vars->{$keys[$name]} = $value;
        }
        if (!isset($vars->taskTypeID) && !property_exists($body, 'taskTypeId')) {
            $errors[] = V2Entity::fieldError('taskTypeId', 'validation.required', _('This field is required.'));
        }
        if (count($errors)) {
            throw V2Entity::refuse($errors);
        }

        return $vars;
    }
    /**
     * The query parameters of the request, with an unknown one refused.
     *
     * Parsed from the request URI: a web server rewrite can add to
     * QUERY_STRING or drop it.
     *
     * @param string $op The operation.
     *
     * @return array
     */
    private static function _query($op)
    {
        $query = [];
        $uri = (string)self::$requesturi;
        $at = strpos($uri, '?');
        if (false !== $at) {
            parse_str((string)substr($uri, $at + 1), $query);
        }
        $known = self::QUERY[$op] ?? [];
        // PHP keeps the last of two equal names, and drops filter[a] for a
        // filter[a][gt] after it. A dropped filter answers too many rows.
        $errors = [];
        $names = [];
        foreach (explode('&', false === $at ? '' : (string)substr($uri, $at + 1)) as $pair) {
            $name = urldecode(explode('=', $pair, 2)[0]);
            $bare = (string)preg_replace('/^(filter\[[^\]]*\])\[.*$/', '$1', $name);
            if ('' !== $name && (isset($names[$name]) || ($bare !== $name && isset($names[$bare])) || isset($names[$name . '[']))) {
                $errors[] = V2Entity::fieldError(
                    explode('[', $name)[0],
                    'validation.invalid',
                    sprintf(_('%s is there twice, or with and without an operator.'), $bare)
                );
            }
            $names[$name] = true;
            if ($bare !== $name) {
                $names[$bare . '['] = true;
            }
        }
        foreach (array_diff(array_map('strval', array_keys($query)), $known) as $name) {
            $errors[] = V2Entity::fieldError($name, 'validation.unknown_field', _('There is no such query parameter.'));
        }
        if (count($errors)) {
            throw V2Entity::refuse($errors);
        }

        return $query;
    }
    /**
     * A query parameter that is one string, or '' when absent.
     *
     * @param array  $query The query.
     * @param string $name  The parameter.
     *
     * @return string
     */
    public static function _text(array $query, $name)
    {
        $value = $query[$name] ?? '';
        if (!is_string($value)) {
            throw self::_refuse($name, _('This parameter takes one value.'));
        }

        return $value;
    }
    /**
     * The fields the answer is narrowed to, or null for all. The id is always
     * one of them.
     *
     * @param string $class The lowercased class.
     * @param array  $query The query.
     *
     * @return array|null
     */
    private static function _fieldList($class, array $query)
    {
        if (!isset($query['fields'])) {
            return null;
        }
        $valid = array_merge(V2Entity::readable($class), array_keys(V2Entity::relations($class)));

        return self::fieldNames($valid, $query, 'id');
    }
    /**
     * The fields the answer is narrowed to, or null for all. The key of the
     * list is always one of them.
     *
     * @param array  $valid The names the query may use.
     * @param array  $query The query.
     * @param string $key   The key field.
     *
     * @return array|null
     */
    public static function fieldNames(array $valid, array $query, $key)
    {
        if (!isset($query['fields'])) {
            return null;
        }
        $names = explode(',', self::_text($query, 'fields'));
        foreach ($names as $name) {
            if (!in_array($name, $valid, true)) {
                throw self::_unknown('fields', $name, $valid);
            }
        }
        if (count($names) > Route::FIELDS_MAX_KEYS) {
            throw self::_refuse('fields', sprintf(_('fields takes at most %d names'), Route::FIELDS_MAX_KEYS));
        }

        return array_merge([$key], $names);
    }
    /**
     * The sort, as RouteQuery::_requestSort() answers it, or null.
     *
     * @param string $class The lowercased class.
     * @param array  $query The query.
     *
     * @return array|null
     */
    private static function _sort($class, array $query)
    {
        $names = self::sortNames(V2Entity::sortable($class), $query);
        if (null === $names) {
            return null;
        }
        $vars = RouteRead::_classVars($class);
        $fields = V2Entity::fields($class);
        $sort = [];
        foreach ($names as $name => $dir) {
            $key = $fields[$name]['key'];
            $sort[] = [
                'key' => $key,
                'table' => $vars['databaseTable'],
                'column' => $vars['databaseFields'][$key],
                'dir' => $dir,
                'as' => V2Entity::sortKind($fields[$name]['definition'])
            ];
        }

        return $sort;
    }
    /**
     * The names of the sort and their directions, checked, or null.
     *
     * @param array $valid The names a list may be sorted by.
     * @param array $query The query.
     *
     * @return array|null name => ASC or DESC
     */
    public static function sortNames(array $valid, array $query)
    {
        if (!isset($query['sort'])) {
            return null;
        }
        $sort = [];
        foreach (explode(',', self::_text($query, 'sort')) as $item) {
            $name = ltrim($item, '-');
            if (!in_array($name, $valid, true) || strlen($item) - strlen($name) > 1) {
                throw self::_unknown('sort', $item, $valid);
            }
            if (isset($sort[$name])) {
                throw self::_refuse('sort', _('sort names a field twice.'));
            }
            $sort[$name] = $item === $name ? 'ASC' : 'DESC';
        }
        if (count($sort) > Route::SORT_MAX_KEYS) {
            throw self::_refuse('sort', sprintf(_('sort takes at most %d different fields'), Route::SORT_MAX_KEYS));
        }

        return $sort;
    }
    /**
     * The filter, keyed by the model's names, with stored values.
     *
     * @param string $class  The lowercased class.
     * @param mixed  $filter The `filter` parameter.
     *
     * @return array
     */
    private static function _filter($class, $filter)
    {
        return self::filterTests(V2Entity::fields($class), V2Entity::filterable($class), $filter);
    }
    /**
     * A filter over a field table, checked, keyed by the field keys.
     *
     * A field has a key, a definition, a flag and names, as
     * V2Entity::fields() gives. One with a `context` reads its times in it.
     *
     * @param array $fields The field table.
     * @param array $valid  The names the filter may use.
     * @param mixed $filter The `filter` parameter.
     *
     * @return array
     */
    public static function filterTests(array $fields, array $valid, $filter)
    {
        if (!is_array($filter)) {
            throw self::_refuse('filter', _('Write a filter as filter[field]=value or filter[field][operator]=value.'));
        }
        $out = [];
        foreach ($filter as $name => $test) {
            if (!in_array((string)$name, $valid, true)) {
                throw self::_unknown('filter', (string)$name, $valid);
            }
            $field = $fields[$name];
            $operators = V2Routes::FILTER_KINDS[V2Entity::filterKind($field)];
            foreach (is_string($test) ? ['' => $test] : (array)$test as $operator => $value) {
                if (('' !== $operator && !in_array($operator, $operators, true)) || !is_string($value)) {
                    throw self::_refuse(
                        'filter',
                        sprintf(_('%s takes these filter operators: %s.'), $name, implode(', ', $operators))
                    );
                }
                if ($field['flag'] || null !== $field['names']) {
                    $out[$field['key']] = self::_storedTest($name, $field, 'ne' === $operator, $value);
                } elseif ('' === $operator) {
                    // As a list: a plain string with a % in it is a LIKE there.
                    $out[$field['key']] = [self::_operand($name, $field, '', $value)];
                } else {
                    $out[$field['key']][$operator] = self::_operand($name, $field, $operator, $value);
                }
            }
        }

        return $out;
    }
    /**
     * The test of a V2Entity::FLAGS or NAMED field, over every stored text
     * that means the value.
     *
     * @param string $name  The v2 name.
     * @param array  $field The entry of V2Entity::fields().
     * @param bool   $not   Whether the test is `ne`.
     * @param string $value The value.
     *
     * @return array The operator map RouteQuery::_operatorWhere() reads.
     */
    private static function _storedTest($name, array $field, $not, $value)
    {
        if ($field['flag']) {
            // On is any text that is not off.
            return [('false' === self::_boolean($name, $value)) !== $not ? 'in' : 'notIn' => V2Entity::FLAG_OFF];
        }
        if (!isset($field['names'][$value])) {
            throw self::_refuse(
                'filter',
                sprintf(_('%s takes one of these values: %s.'), $name, implode(', ', array_keys($field['names'])))
            );
        }

        return [$not ? 'notIn' : 'in' => $field['names'][$value]];
    }
    /**
     * The value of a boolean filter, checked.
     *
     * @param string $name  The v2 name.
     * @param string $value The value.
     *
     * @return string `true` or `false`.
     */
    private static function _boolean($name, $value)
    {
        if (!in_array($value, ['true', 'false'], true)) {
            throw self::_refuse('filter', sprintf(_('%s takes true or false.'), $name));
        }

        return $value;
    }
    /**
     * One filter value, checked against its column and converted.
     *
     * @param string $name     The v2 name.
     * @param array  $field    The entry of V2Entity::fields().
     * @param string $operator The operator, or '' for equal.
     * @param string $value    The value.
     *
     * @return string
     */
    private static function _operand($name, array $field, $operator, $value)
    {
        $kind = V1Shape::kind($field['definition']);
        if ('like' === $operator) {
            // `*` is the only wildcard. The query turns it into %.
            return addcslashes($value, '\\%_');
        }
        if (V1Shape::BOOL === $kind) {
            return 'true' === self::_boolean($name, $value) ? '1' : '0';
        }
        if (V1Shape::INT === $kind && 1 !== preg_match('/^-?[0-9]{1,19}$/D', $value)) {
            throw self::_refuse('filter', sprintf(_('%s takes a whole number.'), $name));
        }
        if (isset($field['context'])) {
            list($ok, $stored) = V1Shape::operandIn($value, $field['definition'], $field['context']);
            $stored = $ok ? $stored : null;
        } else {
            $stored = V2Entity::instant($value, $field['definition']);
        }
        if (null === $stored) {
            throw self::_refuse(
                'filter',
                V1Shape::DATE === $kind
                    ? sprintf(_('%s takes a day as YYYY-MM-DD.'), $name)
                    : sprintf(_('%s takes a date and time with a zone, for example 2026-12-12T14:03:00Z.'), $name)
            );
        }

        return (string)$stored;
    }
    /**
     * A 422 for one query parameter.
     *
     * @param string $name The parameter.
     * @param string $text The text.
     *
     * @return RouteProblem
     */
    private static function _refuse($name, $text)
    {
        return V2Entity::refuse([V2Entity::fieldError($name, 'validation.invalid', $text)]);
    }
    /**
     * A 422 for a field name a query parameter may not use.
     *
     * @param string $parameter The parameter.
     * @param string $name      The name it holds.
     * @param array  $valid     The names it may hold.
     *
     * @return RouteProblem
     */
    private static function _unknown($parameter, $name, array $valid)
    {
        return V2Entity::refuse(
            [
                V2Entity::fieldError(
                    $parameter,
                    'validation.unknown_field',
                    sprintf(_('%s is not one of: %s'), $name, implode(', ', $valid))
                )
            ]
        );
    }
}
