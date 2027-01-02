<?php
/**
 * Creates our routes for api configuration.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org/
 */

namespace FOG\Router;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\FileDeleteQueue;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\MulticastSession;
use FOG\Items\SnapinJob;
use FOG\Items\SnapinTask;
use FOG\Items\Task;
use FOG\Managers\NetworkLeaseManager;
use FOG\Net\LeaseImport;
use FOG\Util\ImageIntegrity;
use FOG\Util\ImagingEngine;

class Route extends FOGBase
{
    /**
     * Muted em-dash used to render an empty list cell (no value / no
     * associated entity) consistently across every entity list.
     *
     * MARKUP -- so it belongs only in a column that already emits markup
     * and escapes its own interpolations (the *Link anchors). A plain data
     * column must return '' instead: its consumers escape, so the span
     * arrives on screen as literal text, and it is the value the CSV/Excel
     * export writes back out. See the 'mem' and date arms below.
     *
     * @var string
     */
    const EMPTY_CELL = '<span class="text-muted">&mdash;</span>';
    /**
     * Foreign-key fields whose grid cell is a plain link to the related
     * record, as `field => [management node, rel() class]`.
     *
     * The node doubles as the `dt` name's prefix ('group' -> 'groupLink'),
     * because that is what the five hand-written arms this replaces all did.
     * The class spelling is carried verbatim rather than normalized: rel()
     * lowercases for its cache key but hands the string to getClass(), and
     * tests/fixtures/route-column-contract.txt records what each primer
     * primed, so changing the spelling here would be a fixture diff that
     * says nothing.
     *
     * See _entityLinkColumn() for why hostID, imageID and archID are absent.
     *
     * @var array
     */
    const ENTITY_LINK_COLUMNS = [
        'groupID' => ['group', 'group'],
        'snapinID' => ['snapin', 'Snapin'],
        'softwareID' => ['software', 'Software'],
        'storagegroupID' => ['storagegroup', 'storagegroup'],
        'storagenodeID' => ['storagenode', 'storagenode'],
        'userID' => ['user', 'user']
    ];
    /**
     * The configured webroot in '/x/' form, e.g. '/fog/'.
     *
     * GH-529: every API route is registered under this, and it used to be the
     * literal '/fog', so at a custom webroot no route matched at all -- the
     * API answered 501 for endpoints that exist.
     *
     * @var string
     */
    public static $_webrootbase = '/fog/';
    /**
     * The dispatcher's NOT_FOUND / METHOD_NOT_ALLOWED result for the request,
     * kept so runMatches() can tell the two apart (GH-1953).
     *
     * @var array|null
     */
    private static $_unmatched = null;
    /**
     * The path segment every fog-agent API route lives under.
     *
     * A constant because TWO places have to agree on it and they cannot
     * share the anchoring. This class anchors it to the configured webroot;
     * DatabaseManager::init() runs before a webroot setting can be read (it
     * is a globalSettings lookup, and the schema may be mid-upgrade), so it
     * matches the segment anywhere in the path. Two anchorings, one
     * definition -- the same drift the iPXE blocklist was fixed for.
     *
     * @var string
     */
    const AGENT_ROUTE_SEGMENT = 'agent/v1/';
    /**
     * The path segment of FOS's own channel, after the webroot. It has its
     * own version. It answers under api/v1 too, so both documents list it.
     *
     * @var string
     */
    const FOS_ROUTE_SEGMENT = 'fos/v1/';
    /**
     * The path segment of the versioned REST API (ADR 0050), after the
     * webroot. <webroot>api/v1/host/list is <webroot>host/list.
     */
    const API_V1_SEGMENT = 'api/v1';

    /**
     * Swagger UI's v1 definition, relative to the versioned API base.
     */
    const OPENAPI_UI_PATH = '/system/openapi/ui';
    /**
     * Body keys a model's save() drops or rewrites, so the type check
     * (#2698) does not judge them as sent. RegProfile::save() never writes
     * menuID, nor nextNumber on an edit (a bad nextNumber on a create goes
     * to the database, as before). Setting::save() strips comment
     * lines from FOG_DEBUG_SSH_KEYS before it stores the value.
     */
    const SAVE_REWRITES = [
        'regprofile' => ['menuID', 'nextNumber'],
        'setting' => ['value'],
    ];
    /**
     * When a column-spelled body key was deprecated: 2026-12-10T00:00:00Z.
     */
    const COLUMN_KEYS_DEPRECATED_SINCE = 1796860800;
    /**
     * The migration page for a column-spelled body key.
     */
    const COLUMN_KEYS_DOCS = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-versioning#column-names';
    /**
     * The unversioned routes over plain HTTP are deprecated from this Unix
     * time (2026-12-14T00:00:00Z), sent as the RFC 9745 Deprecation date.
     */
    const PLAIN_HTTP_DEPRECATED_SINCE = 1797206400;
    /**
     * The page that says why and how to move to HTTPS.
     */
    const PLAIN_HTTP_DOCS = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api#https';
    /**
     * Basic auth and the legacy token pair are deprecated from this Unix
     * time (2026-12-21T00:00:00Z), sent as the RFC 9745 Deprecation date
     * (#3216).
     */
    const LEGACY_AUTH_DEPRECATED_SINCE = 1797811200;
    /**
     * The page that names the replacement: a fog_ Bearer token or an OAuth
     * client.
     */
    const LEGACY_AUTH_DOCS = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api#bearer-token-recommended';
    /**
     * The alias spellings of a route (/create, /edit, /remove, /all, a
     * path-encoded filter...) are deprecated from this Unix time
     * (2026-12-21T00:00:00Z), sent as the RFC 9745 Deprecation date (#3216).
     */
    const DUPLICATE_PATHS_DEPRECATED_SINCE = 1797811200;
    /**
     * The page that lists each alias and its canonical path.
     */
    const DUPLICATE_PATHS_DOCS = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-versioning#duplicate-paths';
    /**
     * The unversioned prefix is deprecated on every scheme from this Unix
     * time (2026-12-21T00:00:00Z) (#3216). Over plain HTTP the earlier
     * PLAIN_HTTP_DEPRECATED_SINCE stands.
     */
    const UNVERSIONED_DEPRECATED_SINCE = 1797811200;
    /**
     * The page that explains /api/v1 and how to move to it.
     */
    const UNVERSIONED_DOCS = 'https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-versioning';
    /**
     * The POST routes, by route name, that read Idempotency-Key in the
     * dispatcher (#3216). create and task read it themselves.
     *
     * Every core POST route name is in this list or in
     * IDEMPOTENT_POST_EXCLUDED, and tests/api-idempotency-coverage.test.php
     * fails a new one that is in neither.
     *
     * The value is the class of the object that the ID in the path names. It
     * is '' for a route with none. Idempotency checks that the caller may see
     * that object before it sends a stored answer (#4143).
     *
     * @var array<string, string>
     */
    const IDEMPOTENT_POST_ROUTES = [
        'join' => '',
        'classimport' => '',
        'snapinCreateWithFile' => '',
        'uploadSnapinFiles' => 'storagegroup',
        'pluginInstall' => 'plugin',
        'imagerestore' => 'image',
        'imageverify' => 'image',
        'imagewimimport' => 'image',
        'imagewimedition' => 'image',
        'imageenginechange' => 'image',
        'imageengineretry' => 'image',
        'imageenginecancel' => 'image',
        'imagepoolmove' => 'image',
        'imagepoolretry' => 'image',
        'imagepoolcancel' => 'image',
        'storagepoolcreate' => 'storagenode',
        'networkleaseimport' => '',
        'webhooktest' => 'webhookendpoint',
        'webhookredeliver' => 'webhookdelivery',
        'agentenrollmentdecide' => 'agentenrollment',
        'agentseatremove' => 'host',
        'savedfilters' => '',
        'userpref' => '',
        'settingsCacheFlush' => '',
        'settingsCacheRefresh' => '',
    ];
    /**
     * The POST routes that do not read Idempotency-Key in the dispatcher,
     * and why. A replay stores the answer body, so a route whose answer
     * carries a secret is never replayed.
     *
     * Core routes only. A plugin registers its routes under its own names,
     * so a plugin POST route is in neither list and does not read the key.
     *
     * @var array<string, string>
     */
    const IDEMPOTENT_POST_EXCLUDED = [
        'create' => 'reads it in Route::create()',
        'task' => 'reads it in Route::task()',
        'oauthtoken' => 'answers an access token',
        'agenttokenmint' => 'answers a token',
        'imagepin' => 'answers a boot PIN',
        'multicastsessionpin' => 'answers a boot PIN',
        'imagetransfergrant' => 'answers a transfer credential',
        'snapintransfergrant' => 'answers a transfer credential',
        'webhookcreate' => 'answers the signing secret (ADR 0051)',
        'webhookrotate' => 'answers the signing secret (ADR 0051)',
        'agentpeerapproval' => 'read-only',
        'unisearch' => 'read-only search',
        'agentenroll' => 'agent channel (/agent/v1), its own protocol',
        'agentidentitycheck' => 'agent channel (/agent/v1), its own protocol',
        'agentrejoinstart' => 'agent channel (/agent/v1), its own protocol',
        'agentpoll' => 'agent channel (/agent/v1), its own protocol',
        'agentrenew' => 'agent channel (/agent/v1), its own protocol',
        'agentresult' => 'agent channel (/agent/v1), its own protocol',
        'fostaskprogress' => 'FOS channel (/fos/v1), its own protocol',
        'fostaskscreen' => 'FOS channel (/fos/v1), its own protocol',
    ];
    /**
     * The logical request path, with the webroot and no query: the path
     * after the /api/v1 prefix is removed, or the raw path when the request
     * is not versioned. Computed once in the constructor. Every auth test
     * and setMatches() read this value, so the gate and the dispatch never
     * disagree about what was requested.
     *
     * @var string
     */
    public static $_logicalRequestPath = '/';
    /**
     * Where a plugin-contributed route must live.
     *
     * A reserved mount point rather than "anywhere core is not currently
     * using" (ADR 0009, Phase 2). Core mints new top-level paths from
     * $validClasses, so today's free path is not tomorrow's, and a plugin
     * route that silently started shadowing -- or worse, being shadowed by --
     * a core one on upgrade would be a very quiet failure. Under /ext/ the
     * two namespaces cannot meet, which also means declaring a plugin route
     * public can never open a core path by exact-match coincidence.
     *
     * 'ext' and not 'plugin': 'plugin' is already an API class, so /plugin/
     * belongs to core's CRUD routes for it.
     *
     * @var string
     */
    const PLUGIN_ROUTE_PREFIX = '/ext/';
    /**
     * The body fields that name a site-scoped object, by its node (#2295).
     *
     * A create or edit that sets one of these is checked against the
     * caller's scope with Authorization::objectInScope(), the same check
     * GET /{class}/{id} makes, so a caller can reference only an object it
     * could open. Keyed by FOG's field-name convention, so a plugin model
     * with a hostID is covered too. Four classes need more than the name, and
     * _referenceNode() handles them: ScheduledTask's hostID holds a group id
     * for a group task, AgentWake keeps host ids in targetID and senderID,
     * MulticastSession keeps an image id in image, and the settings
     * FOG_QUICKREG_IMG_ID and FOG_QUICKREG_GROUP_ASSOC keep an image and a
     * group id in value.
     *
     * Core does not scope images; a plugin can. An image is what a row uses,
     * not its owner, so a row's stored image is checked only when a write
     * changes the storage groups of that image. It never hides a row that
     * stores it (RouteQuery::_ownerScopeWhere(), _assertReadRowInScope()).
     */
    const REFERENCE_SCOPE_FIELDS = [
        'hostID' => 'host',
        'groupID' => 'group',
        'userID' => 'user',
        'usergroupID' => 'usergroup',
        'taskID' => 'task',
        'imageID' => 'image',
    ];
    /**
     * The classes whose run ends once: every class with a task state, except
     * the task log, which is a record of states. By API name: the model, and
     * the table, id column and state column that hold the state. OpenAPI
     * reads the names.
     *
     * It is a rule for an edit only. The server itself starts a completed
     * multicast session again for a host that joins (TaskQueue::checkIn()).
     *
     * @var array
     */
    const ENDS_ONCE = [
        'task' => [Task::class, 'tasks', 'taskID', 'taskStateID'],
        'snapintask' => [SnapinTask::class, 'snapinTasks', 'stID', 'stState'],
        'snapinjob' => [SnapinJob::class, 'snapinJobs', 'sjID', 'sjStateID'],
        'multicastsession' => [MulticastSession::class, 'multicastSessions', 'msID', 'msState'],
        'filedeletequeue' => [FileDeleteQueue::class, 'fileDeleteQueue', 'fdqID', 'fdqState'],
    ];
    /**
     * The REST classes whose row grants an item to a host or a group (#2708).
     *
     * Keyed by the lowercased class name: [the owner's node, the owner
     * field, the item field]. A group-keyed row reaches every member of its
     * group, so a new grant is refused when the group has a member outside
     * the user's sites (#2384, Group::assertNewGrantInScope(); the class
     * name is the association class it reads). A host-keyed row grants to
     * one host, so a change to a row whose stored host is outside the
     * user's sites is refused. Both first need whole-number ids. A class
     * that is not in Route::$validClasses has no REST route, and is listed
     * so a plugin that adds it is covered.
     *
     * groupbundleassociation is left out on purpose: its own helper checks
     * a stored group with Group::assertUnlinkInScope() (404 when hidden, the
     * unlink text when mixed), which this map's group path does not (#2727).
     */
    const GRANT_CLASS_FIELDS = [
        'groupsoftwareassociation' => ['group', 'groupID', 'softwareID'],
        'groupsnapinassociation' => ['group', 'groupID', 'snapinID'],
        'groupprinterassociation' => ['group', 'groupID', 'printerID'],
        'groupcertificateassociation' => ['group', 'groupID', 'certificateID'],
        'certificateassociation' => ['host', 'hostID', 'certificateID'],
        'groupmoduleassociation' => ['group', 'groupID', 'moduleID'],
        'softwareassociation' => ['host', 'hostID', 'softwareID'],
        'snapinassociation' => ['host', 'hostID', 'snapinID'],
        'printerassociation' => ['host', 'hostID', 'printerID'],
        'moduleassociation' => ['host', 'hostID', 'moduleID'],
        'bundleassociation' => ['host', 'hostID', 'bundleID'],
        'powermanagement' => ['host', 'hostID', null],
    ];
    /**
     * The REST classes whose row stores no host but a job or task that does
     * (#2708): class => the field that holds the job or task id. A snapin
     * task names a snapin job (snapinJobs.sjHostID); a multicast session
     * association names a task (tasks.taskHostID). The create, edit and delete
     * rules read the host through it, as they read a stored hostID. Each value is
     * [the field that holds the id, the class that owns the host].
     */
    const HOST_HOP_FIELDS = [
        'snapintask' => ['jobID', 'SnapinJob'],
        'multicastsessionassociation' => ['taskID', 'Task'],
    ];
    /**
     * The classes whose row is about a subject, in subjectType and subjectID
     * (RouteQuery::_subjectScopeWhere()).
     */
    const SUBJECT_ROW_CLASSES = ['auditlog', 'auditchange', 'history'];
    /**
     * The fields that put a task in a multicast session: class => field. A
     * session belongs to the hosts of its tasks (_sessionHostIDs()), so a
     * write of one follows the site rule of the session.
     */
    const SESSION_FIELDS = [
        'multicastsessionassociation' => 'msID',
        'task' => 'multicastSessionID',
    ];
    /**
     * The fields a create may name and an edit may not change: class =>
     * fields. A session keeps the site it was made for (#3535). No such class
     * has a CSV import.
     */
    const CREATE_ONLY_FIELDS = [
        'multicastsession' => ['siteID'],
        // The certificate of an entry never changes (ADR 0073).
        'certificate' => ['der'],
    ];
    /**
     * The host id RouteTasking::_rowHosts() names for a row it cannot trace to any host: a
     * group task whose group is deleted or empty, a session with no task
     * host. No site holds it (member tables are int(11)), so a bounded
     * caller is refused, and a caller with no bound passes as before.
     */
    const UNPROVABLE_HOST = PHP_INT_MAX;
    /**
     * Prefix stamped on a plugin route's name before it is registered.
     *
     * The route NAME is what resolveApiPermission() keys on, so an
     * unprefixed plugin name could land on a core mapping: a route called
     * 'status' would inherit API_ROUTE_PERMISSIONS['status'] = null and skip
     * the permission check entirely. Core owns the namespace; plugins get
     * their own.
     *
     * @var string
     */
    const PLUGIN_ROUTE_NAME_PREFIX = 'ext:';
    /**
     * Prefix for a FastRoute placeholder name synthesized for an AltoRouter-
     * syntax bracket that carried no name of its own (a no-colon literal or
     * alternation, e.g. [status|info]). FastRoute requires every placeholder
     * to be named; AltoRouter's own match() strips these from $params before
     * a handler ever sees them (they come back as numeric-keyed captures),
     * so setMatches() strips anything with this prefix the same way -- the
     * name exists only to satisfy FastRoute's grammar, never to be read.
     *
     * @var string
     */
    const IGNORED_PARAM_PREFIX = '_ignore';
    /**
     * Entries of $searchPages that unisearch() does not query.
     *
     * $searchPages is the list of nodes that render a list page, and it is
     * what plugins register into; "searchable" rides on it because a node
     * with a grid is, with one exception, a node worth a search bucket. The
     * exception is spelled here rather than as a second list plugins would
     * also have to know about: a task's name is its host's, so every hit
     * would duplicate the host bucket with rows that disappear when the
     * task completes.
     *
     * @var array
     */
    const UNSEARCHABLE = ['task'];
    /**
     * Validated plugin routes, or null before the hook has been fired.
     *
     * @var array|null
     */
    private static $_pluginRoutes = null;
    /**
     * The compiled FastRoute dispatcher.
     *
     * @var \FastRoute\Dispatcher
     */
    public static $router = null;
    /**
     * Matched route data: ['target'=>callable, 'params'=>array, 'name'=>string],
     * or false when nothing matched.
     *
     * @var array|false
     */
    public static $matches = [];
    /**
     * Stores the data to print.
     *
     * @var mixed
     */
    public static $data = [];
    /**
     * The scope of the read this request is running (ADR 0066).
     *
     * The only static that still holds read state, and private. The facades
     * below pass it in, because plugins and pages call Route::getter() and
     * Route::wantsExpand() with no scope to give. There is no public way to
     * reach it: whoever holds it could widen a read or misdirect the
     * secret strip (D3).
     *
     * @var ReadScope|null
     */
    private static $_scope = null;
    /**
     * The scope of the read this request is running, made on first use.
     *
     * @return ReadScope
     */
    private static function _scope()
    {
        if (null === self::$_scope) {
            self::$_scope = new ReadScope();
        }
        return self::$_scope;
    }
    /**
     * Runs a service and sends the problem it throws.
     *
     * Any other exception passes: the caller, or the uncaught handler,
     * answers it. The service returns data; the caller shapes and prints it
     * (ADR 0066).
     *
     * @param callable $service Calls the service and returns its data.
     *
     * @return mixed What the service returned, or null after a problem.
     */
    private static function _handle(callable $service)
    {
        try {
            return $service();
        } catch (RouteProblem $e) {
            RouteResponse::sendProblem(self::_scope(), $e);
        }
        return null;
    }
    /**
     * _handle() for a service whose every exception is an answer.
     *
     * RouteProblem::caught() picks the status and the body, as the services
     * did when they printed.
     *
     * @param callable $service Calls the service and returns its data.
     *
     * @return mixed What the service returned, or null after a problem.
     */
    private static function _answer(callable $service)
    {
        try {
            return $service();
        } catch (\Exception $e) {
            RouteResponse::sendProblem(self::_scope(), RouteProblem::caught($e));
        }
        return null;
    }
    /**
     * Sends an agent channel answer and ends the request.
     *
     * Not through sendResponse(): the agent channel keeps its own body shape
     * (ADR 0049 section 3).
     *
     * @param array $answer [int $httpStatus, array $body]
     *
     * @return void
     */
    private static function _sendAgent(array $answer)
    {
        HTTPResponseCodes::breakHead($answer[0], json_encode($answer[1]));
    }
    /**
     * True only for requests that entered through the REST API
     * (api/index.php constructs a Route; the web UI calls the static
     * helpers). Lets listeners tell a genuine REST call apart from a web
     * AJAX list without trusting the client-set X-Requested-With header.
     *
     * @var bool
     */
    public static $apiRequest = false;
    /**
     * The host behind the verified fog-agent client certificate, set
     * before dispatch for every /agent/v1/ route except enroll. Handlers
     * under that prefix can rely on it: a request with no bound host
     * never reaches them.
     *
     * @var \FOG\Items\Host|null
     */
    public static $agentHost = null;
    /**
     * Why _agentPrincipal() refused, carried into the 401 body.
     *
     * The agent drops its certificate and re-enrolls on exactly one of
     * these -- `unknown_certificate` -- and re-enrolling needs an admin to
     * approve the host again. Every other reason here is a condition on
     * the SERVER: no certificate reached PHP, the database was unreachable,
     * or two hosts carry one fingerprint. Answering all of them the same
     * way made a rolled-back webroot enough to make every agent in a fleet
     * discard its identity at once (lab, 2026-09-04: the agent logged
     * "body is not JSON" and dropped the certificate anyway).
     *
     * @var string
     */
    public static $agentAuthReason = 'unknown_certificate';
    /**
     * Maximum relation-expansion depth. Related objects are serialized with
     * plain getter() (no further expansion), so expansion is one level deep
     * and cannot recurse back onto the parent entity.
     */
    const EXPAND_MAX_DEPTH = 1;
    /**
     * How far stripEntity() will walk into a payload's nesting.
     *
     * Well above the three levels anything reaches today (task -> host ->
     * inventory). See stripEntity() for why this is a backstop rather than a
     * real bound.
     *
     * @var int
     */
    const STRIP_MAX_DEPTH = 8;
    /**
     * Hard cap on how many items a single expanded relation (or an expanded
     * list) will materialize, to bound memory. Overflow is truncated and
     * flagged with a companion `<relation>_truncated` key.
     *
     * Also the most ids that a list in a request body may have. A longer one
     * is refused, not truncated (ADR 0050).
     */
    const EXPAND_MAX_ITEMS = 2500;
    /**
     * The most MAC addresses in the `macs` of a host, in a request body.
     */
    const MACS_MAX_ITEMS = 2500;
    /**
     * The most names in the body of POST /group/join.
     */
    const NAMES_MAX_ITEMS = 2500;
    /**
     * The most keys ?sort= may name. More answers 400 validation.invalid.
     */
    const SORT_MAX_KEYS = 5;
    /**
     * The most names ?fields= may have. More answers 400 validation.invalid.
     * It must be more than the fields of the largest class (a host).
     */
    const FIELDS_MAX_KEYS = 100;
    /**
     * The longest cursor, in bytes. The encoder refuses to emit more and the
     * decoder refuses to read more, so the two cannot disagree.
     */
    const CURSOR_MAX_BYTES = 4096;
    /**
     * Nesting depth of the getX() result wrappers.
     *
     * Non-zero means a caller below the HTTP boundary is on the stack, so
     * failed() rethrows instead of ending the response. A counter rather than
     * a flag because listem() fires hooks that may re-enter Route, and the
     * inner call must inherit the outer caller's context.
     *
     * @var int
     */
    public static $_rethrowDepth = 0;
    /**
     * Fields stripped from list payloads only. A direct single-entity GET
     * still carries them.
     *
     * Only state that is not a secret belongs here: things kept out of
     * grids, CSV export and filters, but harmless to show on one record.
     * A host's secrets used to be here, on the claim that fog-client read
     * ADPass back through GET /host/{id}. It never did: the legacy client
     * gets ADPass on its MAC-authenticated client channel, and fog-agent
     * has no REST host read. The carve-out handed the domain-join password,
     * the product key and the client tokens to any holder of host.view
     * (GHSA-q38j-qx5x-w25v). They are in $sensitiveAlwaysFields now.
     *
     * @var array
     */
    public static $sensitiveFields = [
        'host' => [
            'sec_time',
            // Client-protocol state like sec_time: kept out of grids, CSV
            // export and filters. The host page's AD tab shows it.
            'sec_vouched',
        ],
    ];
    /**
     * Fields stripped from EVERY API payload, a direct single-entity GET
     * included.
     *
     * A secret belongs here, so it never leaves the server at all. Put a
     * field in $sensitiveFields instead only when some client legitimately
     * reads it back over the API, and name that client.
     *
     * Anything listed here is also stripped from lists; the two tiers are
     * unioned for list payloads.
     *
     * Read both tiers via sensitiveFieldMap(), never these properties
     * directly, or plugin-declared fields (API_SENSITIVE_FIELDS) are
     * skipped.
     *
     * @var array
     */
    public static $sensitiveAlwaysFields = [
        // A host's domain-join password, product key and fog-client
        // credentials. Every consumer reads them server-side: the client
        // channel (service/hostname.php) and the Product Keys report
        // (listem(), which never reaches the emitter). The host AD tab is
        // set-only for ADPass, so the API does not read it back either.
        // Write access is a separate question: see $serverOwnedFields.
        'host' => [
            'ADPass',
            'ADPassLegacy',
            'productKey',
            'pub_key',
            'sec_tok',
            'prev_sec_tok',
            'token',
        ],
        // A storage node's FTP credential. It reaches the root-running
        // replicator's lftp invocation and the SSH helpers in
        // Snapin/TaskQueue, so holding it is holding the node -- the same
        // credential class as GHSA-2hqx-5ffg-w4c3.
        //
        // Tier 2 rather than tier 1 because nothing reads it back over the
        // API: every consumer is server-side PHP with the object already
        // in hand (snapin.class.php, taskqueue.class.php,
        // snapinclient.class.php, the node edit page), and the FOS handoff
        // in service/hostinfo.php sends the node's IP and path only. So
        // there is no legitimate reader to carve out for.
        //
        // Found leaking through the storage GROUP list, not the node list:
        // the group's `masternode` column embeds the whole node object,
        // password included, to anyone holding storagegroup.view.
        // A user's API token and password hash. Tier 2 rather than tier 1
        // because nothing reads either back over the API.
        //
        // token: the API tab renders it server-side from the object
        // (UserManagement::userAPI) and the reset button posts to
        // management/status/newtoken.php -- neither goes through a REST
        // payload. It is a complete standalone credential now that
        // Authorization: Bearer accepts it, so a single-entity GET handing
        // it to any holder of user.view was the whole account.
        //
        // password: the bcrypt hash. Every consumer of a password is
        // INBOUND -- service/checkcredentials.php and the iPXE advanced
        // menu read a submitted parameter, never the stored value -- so
        // there is nothing to carve out for. A hash is not a credential
        // you can present, but it is offline-crackable, and it has no
        // business leaving the server at all.
        'user' => [
            'token',
            'password',
        ],
        // A hostless task's boot token hash (forum 18086). The hash finds
        // the task for whoever holds the raw token, and FOS is the only
        // reader, server-side, so no API reader needs it.
        'task' => [
            'tokenHash',
            // The per-task read token's hash for service/content.php.
            'readTokenHash',
            // The per-task report token's hash for the report endpoints.
            'reportTokenHash',
            // The per-task upload token's hash for a capture upload (#3028).
            'uploadTokenHash',
            // Internal binding until the archive delivery history surface lands.
            'archiveGeneration',
            // Internal: who set firmwareFirst, and the firmware step of a
            // multicast deploy (#3147).
            'firmwareBySetting',
            'firmwareStage',
            // Internal: the edition of a WIM file that the task applies
            // (#3571). imageID shows the edition already.
            'wimIndex',
            'wimAppliedBytes',
            'wimGeneration',
            'wimEditionID',
        ],
        'multicastsession' => ['archiveGeneration'],
        // Internal: the hash of `conditions`, for the unique key (#3828).
        'hardwaremodelrule' => ['conditionsKey'],
        'storagenode' => [
            'pass',
            'key',
        ],
        // The remember-me validator hash. userauth is not in $validClasses,
        // so no route emits it and this changes no API behavior -- it is
        // here because the registry is now read by the audit trail as well
        // as the emitter (ADR 0021 Decision 6), and a credential column that
        // no route happens to expose is still a credential column.
        //
        // uaSelectorHash is deliberately absent: the selector is the LOOKUP
        // half of the pair and is not secret by design. Withholding it would
        // suggest it is.
        'userauth' => [
            'password',
        ],
        // A FOS secret's sealed value (#2607). fossecret is not in
        // $validClasses, so no route emits it. The entry is here because the
        // audit trail reads this registry too, and a credential column that
        // no route happens to expose is still a credential column.
        'fossecret' => [
            'secretValue',
        ],
        // A remote server's API token, sealed (ADR 0055, slice 3b).
        // remoteserver is not in $validClasses, so no route emits it. The
        // entry is here because the audit trail reads this registry too, and
        // a credential column that no route happens to expose is still a
        // credential column.
        'remoteserver' => [
            'tokenCipher',
            'peerApprovalTokenID',
        ],
        // A webhook endpoint's signing secret, as a hash and as ciphertext
        // (ADR 0051 section 6). webhookendpoint is not in $validClasses
        // (the webhook routes are a fixed set that shows a secret once, on
        // create and rotate), so no generic route emits it. The entry is
        // here because the audit trail reads this registry too, and a
        // credential column that no route happens to expose is still a
        // credential column.
        'webhookendpoint' => [
            'secretHash',
            'secretEnc',
            'prevSecretEnc',
        ],
        // An OAuth client's secret hash (ADR 0054). oauthclient is not in
        // $validClasses either: no generic route emits it. The entry is here
        // for the same reason as webhookendpoint's, the audit trail reads
        // this registry too.
        'oauthclient' => [
            'secretHash',
        ],
    ];
    /**
     * Fields the SERVER maintains: class => [friendly keys].
     *
     * edit() and create() copy a JSON body straight into a model's
     * databaseFields, so before this list every column of every class in
     * $validClasses was settable by anyone who could reach the route --
     * and the route's own auth is thin: an api-enabled non-admin passes.
     * Reported by Aisle Research alongside 020.
     *
     * A field belongs here when the server is its only legitimate writer
     * AND it is a credential or telemetry. That is narrower than "looks
     * important" on purpose:
     *
     *   - task telemetry is written by service/progress.php through the
     *     ORM, never through this router, so nothing legitimate loses a
     *     write. Left open, an api user can rewrite another host's
     *     imaging progress -- and on dev-branch three of those five
     *     fields reach the page unescaped.
     *   - the host token set is what the fog-client protocol
     *     authenticates with. Choosing a host's sec_tok is impersonating
     *     that host. Every in-repo writer is server-side ORM
     *     (fogpage.class.php, taskqueue.class.php).
     *   - user.token is the API credential itself; writing it is taking
     *     over that account's API access. Written by the UI reset and by
     *     Route's own issue path, both server-side.
     *
     * Deliberately NOT here: host.ADPass, ADPassLegacy and productKey.
     * They are secrets, and they are also things an admin legitimately
     * sets through the API -- the emitter strips them from every payload,
     * which is a different question from who may write them. Nor
     * user.password: User::set() hashes it, so a supplied one is a real
     * and supported write.
     *
     * Read through serverOwnedFields(), never this property directly, or
     * plugin-declared entries are skipped.
     *
     * @var array
     */
    public static $serverOwnedFields = [
        // How many times the image was captured (#2429). Only TaskQueue::
        // _moveUpload() raises it. A manifest and a verification are tied to
        // it, so a caller choosing it, over the API or by CSV import, would
        // mismatch the manifest.
        'image' => [
            'generation',
            // The index and the applied size of an imported WIM file
            // (#3574). WimImport reads both from the file.
            'wimIndex',
            'wimAppliedBytes',
            // The image that holds the WIM file of an edition (#3571). Only
            // WimEdition writes it.
            'wimSourceID',
            // Whether the image waits for data after its imaging engine was
            // changed (#3690). A caller that clears it would let FOG deploy
            // an image with no files.
            'dataState',
        ],
        // The group that holds the newest copy of an image (#2961). Only a
        // capture landing (ImageSource::promote()) sets it. A caller choosing
        // it, over the API or by CSV import, would point replication at a
        // group that never received the capture, and the next pass would
        // copy old files over the new ones.
        'imageassociation' => [
            'newest',
            'newestSince',
        ],
        // The pin FOS checks a node's web certificate against (ADR 0046).
        // Only service/nodecert.php sets it, from the key it certified, so a
        // caller choosing it, over the API or by CSV import, could name a key
        // that FOS then trusts as the node's.
        'storagenode' => [
            'tlsPin',
        ],
        // FOG reads these from the certificate (ADR 0073). A caller choosing
        // one could show another fingerprint than the computers get.
        'certificate' => [
            'kind',
            'subject',
            'issuer',
            'serial',
            'sha256',
            'validFrom',
            'validTo',
            'createdBy',
            'createdTime',
        ],
        // A site child session and the node that sends it (#2892). Only
        // MulticastSession::childFor() makes one, under the port lock and
        // the UNIQUE(msParentID, msNodeID) key. A caller setting them, over
        // the API or by CSV import, would make a child no boot path claims.
        'multicastsession' => [
            'archiveGeneration',
            'nodeID',
            'parentID',
        ],
        // The hash of `conditions` (#3828). Only HardwareModelRule::save()
        // makes it. Another value would let the same rule be stored twice.
        'hardwaremodelrule' => [
            'conditionsKey',
        ],
        'task' => [
            'pct',
            'bpm',
            'timeElapsed',
            'timeRemaining',
            'dataCopied',
            'dataTotal',
            'percent',
            // The link speed FOS reports (service/progress.php). Checkout
            // copies it into the imaging history, so REST cannot set it.
            'linkMbps',
            // Only BootToken::issue() sets these. A REST caller choosing
            // tokenHash could mint a hostless task that FOS then finds;
            // mac names the machine that task belongs to.
            'tokenHash',
            // Only service/hostinfo.php sets it. A REST caller choosing it
            // could name a token hash that service/content.php accepts.
            'readTokenHash',
            // Only service/hostinfo.php sets it. A REST caller choosing it
            // could name a token hash that the report endpoints accept.
            'reportTokenHash',
            // Only service/hostinfo.php sets it. A REST caller choosing it
            // could name a token hash that a capture upload accepts (#3028).
            'uploadTokenHash',
            // Only FOG\Net\TaskBootArm and FosSecretsEndpoint set them
            // (#2607). A REST caller choosing bootIP could own a task's
            // secrets, and one resetting secretsServed could release them
            // a second time.
            'bootIP',
            'bootTime',
            'secretsServed',
            'mac',
            // Only native archived task admission assigns this marker.
            'archiveGeneration',
            // Only the server sets it. A caller choosing it could change
            // firmwareFirst without the Firmware Update permission (#3147).
            'firmwareBySetting',
            // Only TaskQueue::checkIn() sets it. A caller choosing it could
            // let a host rejoin a multicast session that runs (#3147).
            'firmwareStage',
            // Only task creation sets them, from WimEdition::forTask()
            // (#3571). A caller choosing them could deploy an index that no
            // edition has, or a file that changed since.
            'wimIndex',
            'wimAppliedBytes',
            'wimGeneration',
            'wimEditionID',
        ],
        'host' => [
            'pub_key',
            'sec_tok',
            'prev_sec_tok',
            'sec_time',
            // Decides whether the legacy client is sent the domain join
            // password. Set by the handshake and by the host page's Approve
            // client action, never by a host edit.
            'sec_vouched',
            'token',
            // Written by FOGPingHosts and by the client's own check-in. The
            // host form has always disabled these two inputs and its comment
            // has always called them server-owned, but the API never
            // refused them, so "server-owned" was a property of one form
            // rather than of the field. Two enforcement points for one rule
            // is how they drift.
            'lastping',
            'lastcheckin',
            // The fog-agent's poll heartbeat, written by agentPoll() only
            // after a certificate authenticated the caller. It belongs here
            // for the same reason lastcheckin does, and for one more:
            // WakeRelay picks which hosts are fresh enough to relay a wake
            // by this column, so a host that could write it could nominate
            // itself as a relay for a subnet it is not on.
            'agentCheckin',
            // The agent's own verdict on the version it was told to run
            // (schema 435). Server-owned for the sbstate reason directly
            // below: it is a REPORT of what a machine did, so a caller
            // asserting it would be asserting an observation nobody made.
            // A host that could write it could also claim to have arrived
            // at a version it refused, which is precisely the fact the
            // column exists to make visible.
            'agentUpdateState',
            // The observed half of the Secure Boot ledger (schema step 376).
            // This is the field the HARD constraint in ADR 0029 is about: it
            // is a REPORT of what a machine said, so a caller asserting it
            // would be asserting an observation nobody made. The enrollment
            // record next to it -- sbenrolled, sbenrollcert, sbenrollvia --
            // is deliberately NOT here, because a technician who enrolled a
            // certificate from a USB stick is the only source for that fact
            // and has to be able to type it.
            'sbstate',
            'sbstatetime',
            // The legacy client's failed handshakes (schema 460). A report
            // of what the server answered, written by authorize() only.
            'authFailSince',
            'authFailCode',
            'authFailCount',
            'authFailIP',
        ],
        'user' => [
            'token',
            // Whether a sign-in turned API access off (#4226). Only User sets
            // it. A caller that wrote 'signin' could make a later sign-in
            // give back the access that an administrator took.
            'apiOffBy',
        ],
        // The rejoin config and state are written only by DirectoryRejoin
        // and DirectoryOperation, under a row lock. A generic edit that
        // could set them would bypass the claim and report checks. hostID
        // is the row's identity and is never rebound by a client.
        'hostdirectory' => [
            'hostID',
            'rejoinConfig',
            'rejoinState',
        ],
        // Both record what the installer DID, and are written by it only
        // after it succeeded. PluginManagementPage::installPost() sets
        // state, then runs Plugin::installdb() to create the tables, and
        // writes installed=1 last; Plugin::installdb() writes schema to
        // the number of migration steps it applied.
        //
        // Accepting them over the generic edit route lets a client assert
        // an install that never happened. Measured: PUT /plugin/{id}/edit
        // with installed=1 on an uninstalled plugin registers the plugin's
        // classes -- so its routes and schemas appear in GET
        // system/openapi -- while no table is ever created, and every one
        // of those routes then answers
        //
        //   406  SQLSTATE[42S02]: Base table or view not found
        //
        // A client generated from that document gets commands guaranteed
        // to fail. It also hides from the repair path most admins would
        // reach for: installPost() only calls installdb() for plugins
        // filtered on installed IN ('', 0, '0'), so the Install button
        // skips a row that already claims to be installed. upgradePost()
        // is what fixes it, and nothing says so.
        //
        // state is deliberately NOT here. Activating is a column write and
        // nothing else -- installPost() and the Activate action both just
        // set state=1 -- so a client writing it does the whole job rather
        // than half of it.
        'plugin' => [
            'installed',
            'schema',
        ],
    ];
    /**
     * globalSettings rows whose VALUE is a credential.
     *
     * Settings are the odd one out: they are key/value rows, so the secret is
     * the value of a particular *row* rather than a column present on every
     * row. A setting matched here has its 'value' removed from API output
     * while its name, description and category stay, so a consumer can still
     * see the setting exists.
     *
     * Matching is a pattern plus a short explicit list rather than a hand
     * maintained enumeration of every key, so a credential setting added
     * later is masked by default instead of silently leaking until someone
     * remembers to add it. The pattern deliberately requires PASSWORD/PASSWD/
     * PWD and not a bare "PASS": FOG_USER_MINPASSLENGTH,
     * FOG_USER_VALIDPASSCHARS and FOG_USER_VALIDPASSHELPMSG are password
     * *policy* and must stay readable for the UI to describe its own rules.
     *
     * @var string
     */
    const SENSITIVE_SETTING_PATTERN = '#(PASSWORD|PASSWD|PWD|SECRET|TOKEN)#i';
    /**
     * Credential settings the pattern does not catch.
     *
     * @var array
     */
    public static $sensitiveSettings = [
        'FOG_STORAGENODE_MYSQLPASS',
        // FOGBase::NODE_API_KEY_SETTING, as a literal: a class constant here
        // would autoload FOGCore while Route's own class body is still being
        // built. SENSITIVE_SETTING_PATTERN does not cover it -- adding KEY to
        // that pattern would mask unrelated settings -- and it is a shared
        // HMAC secret, so it must not be readable over REST.
        'FOG_NODE_API_KEY',
        // ETag::KEY_SETTING, as a literal for the same reason. The key of the
        // entity tags: a reader who held it could compute the tag of a guessed
        // password offline, which is what keying the tag prevents.
        // SENSITIVE_SETTING_PATTERN does not cover the name.
        'FOG_API_ETAG_KEY',
        // StoredSecret::CANARY_SETTING (#3156), as a literal for the same
        // reason: a sealed known text, so it is never offered over REST.
        'FOG_STORED_SECRET_CHECK',
    ];
    /**
     * Settings the pattern catches that are not credentials.
     *
     * FOG_ENABLE_SHOW_PASSWORDS is a boolean toggle whose name merely
     * contains "PASSWORDS"; masking it would hide a UI preference.
     *
     * @var array
     */
    public static $sensitiveSettingsExempt = [
        'FOG_ENABLE_SHOW_PASSWORDS',
    ];
    /**
     * The classes whose create takes an optional siteID (#3414): the objects
     * that belong to a site through a membership table.
     *
     * @var array
     */
    const SITE_CREATE_CLASSES = ['host', 'group', 'user', 'usergroup'];
    /**
     * The classes that have GET /{class}/export and POST /{class}/import
     * (#2279): the classes whose management page offers Import and Export.
     * The page node is not always the class (the iPXE menu items are
     * pxemenuoptions, on the ipxe page); it is
     * Authorization::API_CLASS_ENTITIES[$class].
     *
     * The one list Route and OpenAPI both read. A test pins it to the menu
     * FOGPage builds, so a page that gains or loses Import/Export moves this
     * list too. Any other class answers 404 on these two routes.
     *
     * @var array
     */
    const IMPORT_EXPORT_CLASSES = [
        'group',
        'host',
        'image',
        'module',
        'printer',
        'pxemenuoptions',
        'snapin',
        'software',
        'storagegroup',
        'storagenode',
        'user'
    ];
    /**
     * Stores the valid classes.
     *
     * @var array
     */
    public static $validClasses = [
        'agentwake',
        'architecture',
        'certificate',
        'filedeletequeue',
        'group',
        'groupassociation',
        'hardwaremanufacturer',
        'hardwaremanufactureralias',
        'hardwaremodel',
        'hardwaremodelrule',
        'history',
        'hookevent',
        'host',
        'hostautologout',
        'hostfactstate',
        'hostsoftware',
        'hostdirectory',
        'hostnetwork',
        'hostprinter',
        'hostspooler',
        'hostusersession',
        'image',
        'imageassociation',
        'imagepartitiontype',
        'imagetype',
        'inventory',
        'ipxe',
        'keysequence',
        'macaddressassociation',
        'module',
        'moduleassociation',
        'multicastsession',
        'multicastsessionassociation',
        'nodefailure',
        'notifyevent',
        'os',
        'oui',
        'plugin',
        'powermanagement',
        'printer',
        'printerassociation',
        'pxemenuoptions',
        'regprofile',
        'role',
        'rolepermission',
        'roleuserassociation',
        'roleusergroupassociation',
        'scheduledtask',
        'setting',
        'site',
        'snapin',
        'snapinassociation',
        'snapingroupassociation',
        'snapinjob',
        'snapintask',
        'software',
        'softwareassociation',
        'groupsoftwareassociation',
        'softwarestatus',
        'bundle',
        'bundleitem',
        'groupbundleassociation',
        'bundleassociation',
        'hardwaremodelbundleassociation',
        'hardwaremodelimageassociation',
        'certificateassociation',
        'groupcertificateassociation',
        'certificatestatus',
        'storagegroup',
        'storagenode',
        'syncpath',
        'syncpathassociation',
        'task',
        'tasklog',
        'taskstate',
        'tasktype',
        'user',
        'usergroup',
        'usergroupmember',
        'usertracking',
    ];
    /**
     * Valid Tasking classes.
     *
     * @var array
     */
    public static $validTaskingClasses = [
        'filedeletequeue',
        'group',
        'host',
        'multicastsession',
        'scheduledtask',
        'snapinjob',
        'snapintask',
        'task'
    ];
    /**
     * Classes whose `name` the database does not make unique.
     *
     * create() and edit() refuse a body whose `name` any EXISTING row of
     * that class already holds, unless the class is listed here. The
     * question that check is really asking is whether the name identifies
     * a row on its own -- and the authority on that is the schema, not
     * this list. Where the two disagree the API refuses a write the
     * database would have accepted, with a 500 reading `Already created`.
     *
     * The test is "a UNIQUE index covering the name column ALONE". A name
     * that appears only inside a COMPOSITE unique key is not unique by
     * itself, and that is the case the original list missed:
     * rolePermissions is keyed `(rpRoleID, rpName)`, so two roles are
     * meant to hold `plugin.view` -- but the API answered `Already
     * created` to the second one, which made granting a permission to a
     * second role impossible over REST. Measured on a real server:
     * `image.task`, `report.view` and `task.view` were each held by three
     * roles at the time.
     *
     * The others earn their place the same way:
     *
     *   - oui           the manufacturer repeats by design; a live server
     *                   holds 1533 rows reading `Apple, Inc.`, and the
     *                   unique key is `(ouiMACPrefix, ouiMan)`.
     *   - the three association classes, whose name column is '' on every
     *     row that exists -- so a client PUTting an object back verbatim,
     *     `"name":""` included, was refused.
     *   - multicastsession, which has no unique key on msName and holds
     *     '' for every session created without one.
     *
     * NOT added, deliberately: imagetype, keysequence, module and
     * pxemenuoptions. Nothing indexes their names either, but nothing
     * shows duplicates are INTENDED there, and quietly allowing them is
     * the riskier direction to be wrong in. Refusing a duplicate the
     * schema would accept is an inconvenience; accepting one the product
     * meant to reject is a data problem. Those four stay strict until
     * somebody wants them otherwise.
     *
     * tests/nonunique-names-match-schema.test.php holds the other end: it
     * reads the same CREATE TABLE statements out of the schema manifest,
     * so a table that gains or loses a unique key on its name cannot
     * leave this list quietly stale.
     *
     * @var array
     */
    public static $nonUniqueNameClasses = [
        'filedeletequeue',
        'multicastsession',
        'oui',
        'rolepermission',
        'roleuserassociation',
        'roleusergroupassociation',
        'scheduledtask',
        'task',
        'usergroupmember'
    ];
    /**
     * Valid active tasking classes.
     *
     * @var array
     */
    public static $validActiveTasks = [
        'filedeletequeue',
        'multicastsession',
        'powermanagement',
        'scheduledtask',
        'snapinjob',
        'snapintask',
        'task'
    ];
    /**
     * Classes the API serves for reading only.
     *
     * ADR 0020 decision 7: the three event tables lose their write routes.
     * These are the records of what happened, and a record of what happened
     * that can be edited through the same API that produced it is not a
     * record. Retention pruning, if it is ever wanted, is a named operation
     * with its own permission -- not `DELETE /api/history/{id}`.
     *
     * Listed here rather than removed from $validClasses, because the read
     * side of each is legitimate and used: the Hosts And Users report and
     * the Login History tabs go through usertracking.view, Task Management's
     * log pane and the activity viewer read tasklog, and the activity viewer
     * and History_Report read history.
     *
     * WHAT EACH ONE WAS EXPOSING. None of these were reachable by accident;
     * they were all grantable permissions that worked.
     *
     *  - `usertracking` -> the node has no `create` at all in
     *    coreRegistry(): rows come from the fog-client's own endpoint, which
     *    is node `client` and permission-exempt, so nothing legitimate POSTs
     *    one. The generic routes offered create, join, update and delete
     *    anyway, on movement records for named people.
     *  - `history` -> resolves to `report`, whose node declares
     *    view/create/edit/delete. So a `report.delete` grant could remove
     *    rows from the administrative audit trail, and REST DELETE funnels
     *    through deletemass() rather than destroy(), so it did not even pass
     *    the model.
     *  - `tasklog` -> resolves to `task`. A `task.delete` grant could rewrite
     *    or remove the imaging and task reports that GH-1206 exists to keep
     *    findable after the fact.
     *
     * Nothing in FOG calls the write routes of those three -- no page, no JS,
     * no service. They existed because the route map expanded over every
     * class without asking whether each one should be writable.
     *
     * `syncpath` and `syncpathassociation` (#2322) are read-only for a
     * different reason. A sync path names the folder that replication copies
     * to other storage nodes, root-run scripts included. The Storage Sync
     * page is the one place an item is created, changed or deleted, and the
     * one place its groups change (#2336). SyncPath::save() checks the path
     * of every row it writes, so opening REST later needs no second copy of
     * the rules.
     *
     * `certificatestatus` (#4440) is what the agents reported about client
     * certificates. Only a report of the computer writes it.
     *
     * An unmatched route is a 404, not a 403, and that is the honest answer:
     * the operation does not exist rather than being withheld.
     *
     * OpenAPI::_classPaths() reads this too, through writableClasses(), so
     * the document stops advertising the four verbs in the same commit that
     * stops answering them -- it is generated from this list rather than
     * from a second copy of it.
     *
     * @var array
     */
    public static $readOnlyClasses = [
        'history',
        'tasklog',
        'usertracking',
        'syncpath',
        'syncpathassociation',
        'certificatestatus'
    ];
    /**
     * $validClasses minus the read-only ones, for the write routes.
     *
     * @return array
     */
    public static function writableClasses()
    {
        return array_values(
            array_diff(
                (array)self::$validClasses,
                (array)self::$readOnlyClasses
            )
        );
    }
    /**
     * Memoized API_CLASS_POLICY declarations, class => policy. Null until
     * first built.
     *
     * @var array|null
     */
    private static $_classPolicies = null;
    /**
     * How many API_CLASS_POLICY listeners $_classPolicies was built with.
     * See $_sensitiveMapListeners: the first call can come before plugin
     * hooks load, and a map kept from then would hold no declaration.
     *
     * @var int|null
     */
    private static $_classPoliciesListeners = null;
    /**
     * The policy a plugin declared for one of its REST classes.
     *
     * A plugin declares through API_CLASS_POLICY, with the class name as the
     * key and an array of two optional booleans as the value:
     *
     *   adminOnly      every route of the class needs a permission no role
     *                  can hold, so only a '*' holder passes. Resolved by
     *                  Authorization::resolveApiPermission() without the
     *                  "not mapped to a permission node" log line, because
     *                  the choice is on purpose.
     *   readDeleteOnly the class has no create, update, join, import or
     *                  task route: every route of the class that is not a
     *                  GET or a DELETE. Each answers 405. List, get,
     *                  search, count, names, ids, export, delete and
     *                  cancel still work. Import covers core classes only
     *                  today, so for a plugin class it is a 405 for
     *                  consistency.
     *
     * Four more optional keys describe the class on /api/v2 (ADR 0050):
     *
     *   v2Path         the path segment under /ext/, in kebab-case. The
     *                  default is the plural of the class name. Checked by
     *                  V2Routes, which knows the other paths.
     *   v2Fields       the model's key => its v2 name, for a key whose words
     *                  run together or that is spelled wrong. Checked by V2Entity, which knows the
     *                  model.
     *   v2Added        the v2 names of the writable fields that a later
     *                  release of the plugin added. A PUT may leave them
     *                  out, so a client of the older release still works.
     *   v2Values       the model's key => the name v2 uses for a value => the
     *                  stored texts it stands for, for a column that holds a
     *                  code. Checked by V2Entity.
     *
     * A class that declares nothing keeps the unmapped fallback: admin-only,
     * with the log line. A core class (a key of
     * Authorization::API_CLASS_ENTITIES) cannot be redeclared. The seam is
     * for a class the plugin adds. An older core never fires the event, so
     * the declaration is ignored there and the class behaves as if it
     * declared nothing.
     *
     * @param string $class The class name (any case).
     *
     * @return array ['adminOnly' => bool, 'readDeleteOnly' => bool,
     *               'v2Path' => string, 'v2Fields' => array,
     *               'v2Added' => string[], 'v2Values' => array]
     */
    public static function apiClassPolicy($class)
    {
        $listeners = self::$HookManager->listenerCount('API_CLASS_POLICY');
        if (null === self::$_classPolicies
            || $listeners !== self::$_classPoliciesListeners
        ) {
            self::$_classPoliciesListeners = $listeners;
            /** @var array $declared */
            $declared = [];
            // Pre-set before the event, then again after: see the long note
            // in sensitiveFieldMap().
            self::$_classPolicies = [];
            try {
                self::$HookManager->processEvent(
                    'API_CLASS_POLICY',
                    ['policies' => &$declared]
                );
            } catch (\Throwable $e) {
                // As in sensitiveFieldMap(): an empty map must not stay.
                self::$_classPolicies = null;
                throw $e;
            }
            $policies = [];
            foreach ((array)$declared as $name => $policy) {
                $name = strtolower(trim((string)$name));
                if ('' === $name
                    || !is_array($policy)
                    || isset(Authorization::API_CLASS_ENTITIES[$name])
                ) {
                    continue;
                }
                $policies[$name] = [
                    'adminOnly' => true === ($policy['adminOnly'] ?? false),
                    'readDeleteOnly' => true === ($policy['readDeleteOnly'] ?? false),
                    'v2Path' => is_string($policy['v2Path'] ?? null) ? $policy['v2Path'] : '',
                    'v2Fields' => is_array($policy['v2Fields'] ?? null) ? $policy['v2Fields'] : [],
                    'v2Added' => array_filter((array)($policy['v2Added'] ?? []), 'is_string'),
                    'v2Values' => is_array($policy['v2Values'] ?? null) ? $policy['v2Values'] : [],
                ];
            }
            self::$_classPolicies = $policies;
        }
        $class = strtolower(trim((string)$class));
        return self::$_classPolicies[$class]
            ?? ['adminOnly' => false, 'readDeleteOnly' => false, 'v2Path' => '', 'v2Fields' => [], 'v2Added' => [], 'v2Values' => []];
    }
    /**
     * The classes whose create, update, join and import routes are refused.
     *
     * Read from API_CLASS_POLICY. Only a class in $validClasses and not in
     * $readOnlyClasses counts: the first has no routes to refuse, and the
     * second is already refused whole.
     *
     * @return array
     */
    public static function readDeleteOnlyClasses()
    {
        $classes = [];
        foreach (self::writableClasses() as $class) {
            if (self::apiClassPolicy($class)['readDeleteOnly']) {
                $classes[] = $class;
            }
        }
        return $classes;
    }
    /**
     * The classes the create, update and join routes answer for:
     * writableClasses() minus readDeleteOnlyClasses().
     *
     * @return array
     */
    public static function createEditClasses()
    {
        return array_values(
            array_diff(
                self::writableClasses(),
                self::readDeleteOnlyClasses()
            )
        );
    }
    /**
     * The verbs a path still routes, found by asking the router.
     *
     * Split out of refuseClassWrite() because the CLI keeps no header to
     * read back. A verb counts when the router answers it with a handler
     * other than the refusal. So /{class} lists GET and HEAD, and
     * /{class}/{id} lists GET, HEAD and DELETE. The other refused paths
     * (/create, /new, /join, /import, /{id}/edit, /{id}/update, /{id}/task)
     * have no other route: GET reads them as nothing, so the list is empty.
     *
     * @param string $path The request path, as the router sees it.
     * @param array|null $verbs The verbs to test. Null tests the usual six.
     *                          The unmatched-405 branch passes the verbs
     *                          FastRoute listed, so no verb is added to them.
     *
     * @return string The value of the Allow header.
     */
    public static function refusedWriteAllow($path, $verbs = null)
    {
        $allowed = [];
        if (null === $verbs) {
            $verbs = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'];
        }
        foreach ($verbs as $verb) {
            $result = self::$router->dispatch($verb, (string)$path);
            if (\FastRoute\Dispatcher::FOUND === $result[0]
                && [__CLASS__, 'refuseClassWrite'] !== $result[1]['target']
            ) {
                $allowed[] = $verb;
            }
        }
        return implode(', ', $allowed);
    }
    /**
     * Answers 405 for a write verb on a read-and-delete-only class.
     *
     * Registered over the paths the create, update, join, import and task
     * routes would take, so every spelling of them (/update, /edit, /new)
     * answers 405 and not 404. The route name is the real route's name, so
     * the permission gate runs first: a caller without the permission is told
     * 403 and learns nothing about the route.
     *
     * The Allow header is what the path really routes: see
     * refusedWriteAllow().
     *
     * @return void
     */
    public static function refuseClassWrite()
    {
        header('Allow: ' . self::refusedWriteAllow((string)self::_requestPath()));
        self::sendResponse(
            HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
            json_encode(['error' => _('Method not allowed.')])
        );
    }
    /**
     * Initialize element.
     *
     * @return void
     */
    public function __construct()
    {
        // First, so a request that a gate refuses is counted too.
        HttpMetrics::start();
        parent::__construct();
        RouteAuth::_openRequest();
        /**
         * Ensure api has unlimited time.
         */
        ignore_user_abort(true);
        set_time_limit(0);
        /**
         * Define the event so plugins/hooks can modify what/when/where.
         */
        self::$HookManager->processEvent(
            'API_VALID_CLASSES',
            ['validClasses' => &self::$validClasses]
        );
        self::$HookManager->processEvent(
            'API_TASKING_CLASSES',
            ['validTaskingClasses' => &self::$validTaskingClasses]
        );
        self::$HookManager->processEvent(
            'API_ACTIVE_TASK_CLASSES',
            ['validActiveTasks' => &self::$validActiveTasks]
        );
        /**
         * If the router is already defined,
         * don't re-instantiate it.
         */
        if (self::$router) {
            return;
        }
        // v2 has its own route table.
        if (ApiVersion::isV2()) {
            V2Router::run();
            return;
        }
        /**
         * GH-529: the base path was the literal '/fog', so every route was
         * registered somewhere the request could never reach on a custom
         * webroot. The base path is stripped from the request URI before
         * dispatch, below; an install served from the document root itself
         * wants that prefix empty.
         */
        self::$router = self::newDispatcher(
            static function (\FastRoute\RouteCollector $r) {
                self::defineRoutes($r);
            }
        );
        self::setMatches();
        self::runMatches();
        self::printer(self::$data);
    }
    /**
     * Builds the dispatcher every route in this file is matched by.
     *
     * One place, so the tests dispatch through the same parser production
     * does: the route table is written in AltoRouter's syntax and its
     * optional segments assume a greedy optional group, which FastRoute's
     * default parser does not give -- see LongestFirstRouteParser.
     *
     * @param callable $define Receives the RouteCollector to register into.
     *
     * @return \FastRoute\Dispatcher
     */
    public static function newDispatcher(callable $define)
    {
        return \FastRoute\simpleDispatcher(
            $define,
            ['routeParser' => LongestFirstRouteParser::class]
        );
    }
    /**
     * Forwards to RoutePrefixShim::webrootbase().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return string
     *
     * @route-split-forwarder
     */
    public static function webrootbase()
    {
        return RoutePrefixShim::webrootbase();
    }
    /**
     * Forwards to RouteQuery::captureRequestFilter().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $routeName The matched route's name.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function captureRequestFilter($routeName)
    {
        RouteQuery::captureRequestFilter($routeName);
    }
    /**
     * Forwards to RouteQuery::takeRequestFilter().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return string|null
     *
     * @route-split-forwarder
     */
    public static function takeRequestFilter()
    {
        return RouteQuery::takeRequestFilter();
    }
    /**
     * Records the class of a REST read route about to run (#2719).
     *
     * @param string $routeName The matched route's name.
     * @param string $class     The class the path names.
     *
     * @return void
     *
     * @route-split-forwarder
     */
    public static function captureOwnerScopeRead($routeName, $class)
    {
        self::_scope()->beginRoute($routeName, $class);
    }
    /**
     * The web UI grid's list read: listem(), with a group's `members` count
     * narrowed to the caller's hosts (#2725).
     *
     * The grid reads in-process, so no REST capture is behind it. For the
     * group class this sets the narrowing flag around that one read. The
     * host grid adds the joined asset columns to its DataTables response.
     *
     * @param string $class      The class to list.
     * @param mixed  $whereItems Any special things to search for.
     *
     * @return void
     */
    public static function listemGrid($class, $whereItems = false)
    {
        $set = self::_scope()->beginNarrow(
            'group' === strtolower((string)$class)
        );
        try {
            self::$data = self::_answer(static function () use ($class, $whereItems) {
                return RouteRead::listem(self::_scope(), $class, $whereItems, false, 'AND', 'name', true);
            });
        } finally {
            if ($set) {
                self::_scope()->endNarrow();
            }
        }
    }
    /**
     * Forwards to RouteQuery::handleWhereItems().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed       $whereItems What the caller filters on: false or an
     *                                empty array for none, a query string, or
     *                                an array. A string passed in is decoded
     *                                once here (the raw path segment). The
     *                                captured ?filter= is already decoded by
     *                                PHP, so it is not decoded again.
     * @param string|null $class      The class, for the key checks. Null skips
     *                                them.
     * @param bool        $resolved   True when the caller already took and
     *                                checked the request's filter, so this
     *                                pass must not take it again.
     * @return mixed The normalized filter.
     */
    public static function handleWhereItems($whereItems, $class = null, $resolved = false)
    {
        return self::_handle(static function () use ($whereItems, $class, $resolved) {
            return RouteQuery::handleWhereItems($whereItems, $class, $resolved);
        });
    }
    /**
     * Forwards to RouteQuery::cursorUrl().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $cursor The cursor.
     * @return string
     *
     * @route-split-forwarder
     */
    public static function cursorUrl($cursor)
    {
        return RouteQuery::cursorUrl($cursor);
    }
    /**
     * Forwards to RouteFieldPolicy::unfilterableFields().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The entity being filtered.
     * @return array friendly field names
     *
     * @route-split-forwarder
     */
    public static function unfilterableFields($class)
    {
        return RouteFieldPolicy::unfilterableFields($class);
    }
    /**
     * Forwards to RouteQuery::expandSearchWildcards().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param array $whereItems the parsed filters
     * @return array
     *
     * @route-split-forwarder
     */
    public static function expandSearchWildcards($whereItems)
    {
        return RouteQuery::expandSearchWildcards($whereItems);
    }
    /**
     * Routes contributed by plugins, validated and normalized.
     *
     * Closes ADR 0009's first gap: every plugin-facing router hook until now
     * mutated a CLASS LIST, so a plugin could add a resource but never a
     * path. An OIDC callback is not a CRUD shape on any class, and neither is
     * most of what a provider needs.
     *
     * Fired once and memoised, because the answer is needed twice and in two
     * different phases -- before authentication, to know which paths are
     * declared public, and again at defineRoutes() to register them.
     *
     * Shape of an entry, as a plugin supplies it:
     *
     *   [
     *     'name'       => 'oidcCallback',
     *     'method'     => 'GET',                     // default GET
     *     'path'       => '/ext/oidc/callback',      // must be under /ext/
     *     'handler'    => [OidcRoutes::class, 'callback'],
     *     'auth'       => 'public',                  // default 'required'
     *     'permission' => 'oidc.view'                // when auth is required
     *   ]
     *
     * Everything about the validation below fails closed. A malformed entry
     * is dropped, an unrecognized 'auth' becomes 'required', and a route that
     * declares no permission is still registered but resolves to a
     * permission no role can hold (see Authorization::resolveApiPermission),
     * so it answers 403 with a log line naming the fix rather than 404 with
     * nothing. Silence is the one outcome not on offer.
     *
     * @return array
     */
    public static function pluginRoutes()
    {
        if (self::$_pluginRoutes !== null) {
            return self::$_pluginRoutes;
        }
        $declared = [];
        self::$HookManager->processEvent(
            'API_PLUGIN_ROUTES',
            ['routes' => &$declared]
        );
        $routes = [];
        $seen = [];
        foreach ((array)$declared as $entry) {
            $route = self::_validatePluginRoute((array)$entry, $seen);
            if ($route === null) {
                continue;
            }
            $seen[$route['name']] = true;
            $routes[] = $route;
        }
        self::$_pluginRoutes = $routes;
        return self::$_pluginRoutes;
    }
    /**
     * Check one plugin route declaration, or reject it.
     *
     * @param array $entry The declaration as the plugin supplied it.
     * @param array $seen  Names already taken, as name => true.
     *
     * @return array|null The normalized route, or null to drop it.
     */
    private static function _validatePluginRoute(array $entry, array $seen)
    {
        $reject = function ($why) use ($entry) {
            error_log(
                sprintf(
                    'FOG plugin route: ignoring %s -- %s',
                    isset($entry['path']) && is_string($entry['path'])
                        ? $entry['path']
                        : '(no path)',
                    $why
                )
            );
            return null;
        };
        $name = isset($entry['name']) ? (string)$entry['name'] : '';
        $path = isset($entry['path']) ? (string)$entry['path'] : '';
        if ('' === $name || !preg_match('#^[A-Za-z][A-Za-z0-9_]*$#', $name)) {
            return $reject('the name must be a bare identifier');
        }
        $name = self::PLUGIN_ROUTE_NAME_PREFIX . $name;
        if (isset($seen[$name])) {
            return $reject(sprintf('another plugin already registered %s', $name));
        }
        if (0 !== strpos($path, self::PLUGIN_ROUTE_PREFIX)
            || false !== strpos($path, '..')
        ) {
            return $reject(
                sprintf('a plugin route must live under %s', self::PLUGIN_ROUTE_PREFIX)
            );
        }
        /*
         * Qualify the handler's class before testing it.
         *
         * A plugin declares its handler as [class, method] and the class is
         * routinely the BARE name -- that is the spelling the plugin guide
         * promises core will resolve, and what every getClass() literal in
         * FOG already relies on. is_callable() does NOT resolve it: a class
         * name inside a string is looked up in the GLOBAL namespace, and
         * since ADR 0035 the class is really
         * FOG\Plugins\OIDC\Util\OIDCFlow.
         *
         * So the test failed for a handler that was perfectly valid, and the
         * route was dropped with nothing but an error_log line to say so.
         * That took OIDC's /ext/oidc/start and /ext/oidc/callback off the
         * router: a signed-out browser was redirected to start by
         * LOGIN_PAGE_REDIRECT, got 401 because the route no longer existed,
         * and the sign-in loop had no exit but management/login.php.
         *
         * Qualifying here rather than at dispatch fixes both halves at once
         * -- the stored handler is what _registerRoute() is later called
         * with -- and matches how Authorization::_pageClassFor() and
         * Plugin::installdb() already treat a class name they were handed as
         * a string.
         */
        if (isset($entry['handler'])
            && is_array($entry['handler'])
            && 2 === count($entry['handler'])
            && isset($entry['handler'][0])
            && is_string($entry['handler'][0])
        ) {
            $entry['handler'][0] = self::qualify($entry['handler'][0]);
        }
        if (!isset($entry['handler']) || !is_callable($entry['handler'])) {
            return $reject('the handler is not callable');
        }
        if (null === self::_toFastRoutePattern($path)) {
            return $reject(
                'a mandatory path segment follows an optional one -- '
                . 'FastRoute can only express optional segments at the end '
                . 'of a route'
            );
        }
        $method = strtoupper(
            isset($entry['method']) ? (string)$entry['method'] : 'GET'
        );
        if (!preg_match('#^(GET|POST|PUT|PATCH|DELETE|HEAD)(\|(GET|POST|PUT|PATCH|DELETE|HEAD))*$#', $method)) {
            return $reject(sprintf('unsupported method %s', $method));
        }
        // Anything but the exact string 'public' is 'required'. A typo must
        // not open a route, and neither must a truthy value someone thought
        // meant "needs auth".
        $auth = (isset($entry['auth']) && 'public' === $entry['auth'])
            ? 'public'
            : 'required';
        if ('public' === $auth && false !== strpos($path, '[')) {
            // The unauthenticated test is an exact string comparison against
            // the request URI, so a path with router parameters in it cannot
            // be matched there -- it would be declared public and then still
            // demand auth, which is worse than refusing.
            error_log(
                sprintf(
                    'FOG plugin route: %s cannot be public because it has URL '
                    . 'parameters; treating it as authenticated. Split the '
                    . 'literal part into its own route if it must be reachable '
                    . 'before login.',
                    $path
                )
            );
            $auth = 'required';
        }
        $permission = null;
        if ('required' === $auth
            && isset($entry['permission'])
            && is_string($entry['permission'])
            && '' !== $entry['permission']
        ) {
            $permission = $entry['permission'];
        }
        return [
            'name' => $name,
            'method' => $method,
            'path' => $path,
            'handler' => $entry['handler'],
            'auth' => $auth,
            'permission' => $permission,
        ];
    }
    /**
     * Defines our standard routes.
     *
     * @param \FastRoute\RouteCollector $r The collector being built. Passed
     *                                      in rather than read from
     *                                      self::$router because FastRoute
     *                                      only hands one back once every
     *                                      route is already registered --
     *                                      simpleDispatcher() builds the
     *                                      collector, invokes this as its
     *                                      callback, then compiles the
     *                                      dispatcher from it.
     *
     * @return void
     */
    protected static function defineRoutes(\FastRoute\RouteCollector $r)
    {
        $expanded = sprintf(
            '/[%s:class]',
            implode('|', self::$validClasses)
        );
        $expandedt = sprintf(
            '/[%s:class]',
            implode('|', self::$validTaskingClasses)
        );
        $expandeda = sprintf(
            '/[%s:class]',
            implode('|', self::$validActiveTasks)
        );
        // The four write verbs below expand over this, not $expanded: see
        // $readOnlyClasses.
        $expandedw = sprintf(
            '/[%s:class]',
            implode('|', self::writableClasses())
        );
        // Create, update, join and import leave out a class that declared
        // itself read-and-delete-only (API_CLASS_POLICY). Delete keeps
        // $expandedw. The refused verbs are registered again at the end, so
        // they answer 405 and not 404.
        $expandedc = sprintf(
            '/[%s:class]',
            implode('|', self::createEditClasses())
        );
        // The task route is a write too, so it leaves out the same classes.
        // Cancel is a DELETE and keeps $expandedt.
        $expandedk = sprintf(
            '/[%s:class]',
            implode(
                '|',
                array_diff(
                    (array)self::$validTaskingClasses,
                    self::readDeleteOnlyClasses()
                )
            )
        );
        $expandedi = sprintf(
            '/[%s:class]',
            implode(
                '|',
                array_diff(
                    (array)self::$validClasses,
                    self::readDeleteOnlyClasses()
                )
            )
        );
        self::_registerRoute($r, 'HEAD|GET', '/system/[status|info]', [__CLASS__, 'status'], 'status');
        self::_registerRoute($r, 'GET', '/system/openapi', [__CLASS__, 'openapi'], 'openapi');
        if (Problem::$strict) {
            self::_registerRoute($r, 'GET', self::OPENAPI_UI_PATH, [__CLASS__, 'openapiForUi'], 'openapiForUi');
        }
        // ADR 0054: the OAuth 2.0 token endpoint, client credentials only.
        // Public on /api/v1 only: the constructor makes the exact versioned
        // path unauthenticated and answers the unversioned spelling 404
        // before this table is read. POST only, so another method answers 405.
        self::_registerRoute($r, 'POST', '/oauth/token', [__CLASS__, 'oauthToken'], 'oauthtoken');
        // fog-agent (protocol v1). The enroll route is public, listed in
        // $unauthexact above. GET on the same path is public too: a static
        // probe of the directory features this server understands. The other
        // /agent/v1/* routes, identity/check among them, need the agent's
        // client certificate; /agent/enrollment* and /agent/token* are the
        // admin's side of enrollment.
        self::_registerRoute($r, 'POST', '/agent/v1/enroll', [__CLASS__, 'agentEnroll'], 'agentenroll');
        self::_registerRoute($r, 'GET', '/agent/v1/enroll', [__CLASS__, 'agentFeatures'], 'agentfeatures');
        self::_registerRoute($r, 'POST', '/agent/v1/identity/check', [__CLASS__, 'agentIdentityCheck'], 'agentidentitycheck');
        self::_registerRoute($r, 'POST', '/agent/v1/directory/rejoin/start', [__CLASS__, 'agentRejoinStart'], 'agentrejoinstart');
        self::_registerRoute($r, 'POST', '/agent/v1/poll', [__CLASS__, 'agentPoll'], 'agentpoll');
        self::_registerRoute($r, 'POST', '/agent/v1/renew', [__CLASS__, 'agentRenew'], 'agentrenew');
        self::_registerRoute($r, 'POST', '/agent/v1/result', [__CLASS__, 'agentResult'], 'agentresult');
        self::_registerRoute($r, 'GET', '/agent/v1/payload/[a:capability]/[i:id]', [__CLASS__, 'agentPayload'], 'agentpayload');
        // FOS imaging progress as numbers. Public in the router, gated by
        // the report token in the handler (FosProgress).
        self::_registerRoute($r, 'POST', '/fos/v1/task/progress', [__CLASS__, 'fosTaskProgress'], 'fostaskprogress');
        self::_registerRoute($r, 'POST', '/fos/v1/task/screen', [__CLASS__, 'fosTaskScreen'], 'fostaskscreen');
        self::_registerRoute($r, 'GET', '/agent/enrollments', [__CLASS__, 'agentEnrollments'], 'agentenrollments');
        self::_registerRoute($r, 'POST', '/agent/enrollment/[i:id]/[*:action]', [__CLASS__, 'agentEnrollmentDecide'], 'agentenrollmentdecide');
        // Revokes one of a host's agent seats. The OS is in the JSON body,
        // not the path, because a seat migration left blank has an empty OS.
        self::_registerRoute($r, 'POST', '/host/[i:id]/seat/remove', [__CLASS__, 'agentSeatRemove'], 'agentseatremove');
        self::_registerRoute($r, 'GET', '/agent/tokens', [__CLASS__, 'agentTokens'], 'agenttokens');
        self::_registerRoute($r, 'POST', '/agent/token', [__CLASS__, 'agentTokenMint'], 'agenttokenmint');
        self::_registerRoute($r, 'DELETE', '/agent/token/[i:id]', [__CLASS__, 'agentTokenRevoke'], 'agenttokenrevoke');
        // Boot PINs (#2213). Not generic CRUD, and BootPin is not in
        // $validClasses (see its docblock): a caller may request a PIN for one
        // session and revoke one, and may not write a row.
        self::_registerRoute($r, 'POST', '/multicastsession/[i:id]/pin', [__CLASS__, 'multicastSessionPin'], 'multicastsessionpin');
        self::_registerRoute($r, 'POST', '/image/[i:id]/pin', [__CLASS__, 'imagePin'], 'imagepin');
        self::_registerRoute($r, 'DELETE', '/bootpin/[i:id]', [__CLASS__, 'bootPinRevoke'], 'bootpinrevoke');
        // An independent server's pull (ADR 0055, D3). `imagetransfer` is a
        // route class no unversioned route owns, and it is not in
        // $validClasses. Both handlers answer 404 unless the request is on
        // /api/v1, so the frozen unversioned answers do not change.
        self::_registerRoute($r, 'GET', '/snapintransfer', [__CLASS__, 'snapinTransferList'], 'snapintransferlist');
        self::_registerRoute($r, 'GET', '/printercatalog', [__CLASS__, 'printerCatalogList'], 'printercataloglist');
        self::_registerRoute($r, 'POST', '/snapintransfer/[i:id]', [__CLASS__, 'snapinTransferGrant'], 'snapintransfergrant');
        self::_registerRoute($r, 'GET', '/imagetransfer', [__CLASS__, 'imageTransferList'], 'imagetransferlist');
        self::_registerRoute($r, 'POST', '/imagetransfer/[i:id]', [__CLASS__, 'imageTransferGrant'], 'imagetransfergrant');
        self::_registerRoute(
            $r,
            'GET',
            '/imagetransfer/versions',
            [__CLASS__, 'peerVersionInformation'],
            'peerversioninformation'
        );
        self::_registerRoute(
            $r,
            'GET',
            '/imagetransfer/firmware',
            [__CLASS__, 'peerFirmwareCache'],
            'peerfirmwarecache'
        );
        self::_registerRoute(
            $r,
            'GET',
            '/imagetransfer/settings',
            [__CLASS__, 'peerSharedSettings'],
            'peersharedsettings'
        );
        self::_registerRoute(
            $r,
            'POST',
            '/agent-peer-approval',
            [__CLASS__, 'agentPeerApproval'],
            'agentpeerapproval'
        );
        // Outbound webhooks (ADR 0051 section 6). A fixed set of routes on
        // one class, not generic CRUD, and `webhook` is not in
        // $validClasses: create and rotate return a signing secret once, and
        // the generic routes would expose the stored hash fields. A caller
        // sees and acts on only the endpoints it owns (a '*' holder sees all),
        // and another owner's endpoint answers 404. PUT and PATCH are one
        // route, as for the generic update (ADR 0050 section 9).
        self::_registerRoute($r, 'GET', '/webhook', [__CLASS__, 'webhookList'], 'webhooklist');
        self::_registerRoute($r, 'POST', '/webhook', [__CLASS__, 'webhookCreate'], 'webhookcreate');
        self::_registerRoute($r, 'GET', '/webhook/[i:id]', [__CLASS__, 'webhookGet'], 'webhookget');
        self::_registerRoute($r, 'PUT|PATCH', '/webhook/[i:id]', [__CLASS__, 'webhookUpdate'], 'webhookupdate');
        self::_registerRoute($r, 'DELETE', '/webhook/[i:id]', [__CLASS__, 'webhookDelete'], 'webhookdelete');
        self::_registerRoute($r, 'POST', '/webhook/[i:id]/rotate', [__CLASS__, 'webhookRotate'], 'webhookrotate');
        self::_registerRoute($r, 'POST', '/webhook/[i:id]/test', [__CLASS__, 'webhookTest'], 'webhooktest');
        self::_registerRoute($r, 'GET', '/webhook/[i:id]/deliveries', [__CLASS__, 'webhookDeliveries'], 'webhookdeliveries');
        self::_registerRoute($r, 'POST', '/webhook/delivery/[i:id]/redeliver', [__CLASS__, 'webhookRedeliver'], 'webhookredeliver');
        // Image integrity (#2429). The per-node results of the FOGImageVerify
        // service, and the request that makes every node check the image
        // again. Neither route writes a result: the service does.
        self::_registerRoute($r, 'GET', '/image/[i:id]/integrity', [__CLASS__, 'imageIntegrity'], 'imageintegrity');
        self::_registerRoute($r, 'POST', '/image/[i:id]/verify', [__CLASS__, 'imageVerify'], 'imageverify');
        // A WIM file in the folder of an image (#3574): read its editions, or
        // import the one to deploy. #3571: make another image of one edition.
        self::_registerRoute($r, 'GET', '/image/[i:id]/wim', [__CLASS__, 'imageWim'], 'imagewim');
        self::_registerRoute($r, 'POST', '/image/[i:id]/wim', [__CLASS__, 'imageWimImport'], 'imagewimimport');
        self::_registerRoute($r, 'POST', '/image/[i:id]/wim/editions', [__CLASS__, 'imageWimEdition'], 'imagewimedition');
        // Change the imaging engine of an image (#3691): ask what stops it,
        // or do it. For an image with data it is a job (#3643) that a user
        // can retry or cancel.
        self::_registerRoute($r, 'GET', '/image/[i:id]/engine', [__CLASS__, 'imageEngine'], 'imageengine');
        self::_registerRoute($r, 'POST', '/image/[i:id]/engine', [__CLASS__, 'imageEngineChange'], 'imageenginechange');
        self::_registerRoute($r, 'POST', '/image/[i:id]/engine/retry', [__CLASS__, 'imageEngineRetry'], 'imageengineretry');
        self::_registerRoute($r, 'POST', '/image/[i:id]/engine/cancel', [__CLASS__, 'imageEngineCancel'], 'imageenginecancel');
        // The storage pools of an image (#3128): where its files are, and the
        // move to another pool of the same storage node.
        self::_registerRoute($r, 'GET', '/image/[i:id]/pools', [__CLASS__, 'imagePools'], 'imagepools');
        self::_registerRoute($r, 'POST', '/image/[i:id]/pools/move', [__CLASS__, 'imagePoolMove'], 'imagepoolmove');
        self::_registerRoute($r, 'POST', '/image/[i:id]/pools/retry', [__CLASS__, 'imagePoolRetry'], 'imagepoolretry');
        self::_registerRoute($r, 'POST', '/image/[i:id]/pools/cancel', [__CLASS__, 'imagePoolCancel'], 'imagepoolcancel');
        // The archive tier (#2331, S3). The archived generations of an
        // image: list them, ask for one to be deleted, or ask for one to be
        // restored as a new image. The service does the work. ImageArchive
        // and ImageRestore are not in $validClasses: these are the only
        // entry points.
        self::_registerRoute($r, 'GET', '/image/[i:id]/generations', [__CLASS__, 'imageGenerations'], 'imagegenerations');
        self::_registerRoute($r, 'POST', '/image/[i:id]/generations/[i:gen]/restore', [__CLASS__, 'imageRestore'], 'imagerestore');
        self::_registerRoute($r, 'DELETE', '/image/[i:id]/generations/[i:gen]', [__CLASS__, 'imageGenerationDelete'], 'imagegenerationdelete');
        // Protect a generation from the trim, or name it (S5).
        self::_registerRoute($r, 'PATCH', '/image/[i:id]/generations/[i:gen]', [__CLASS__, 'imageGenerationUpdate'], 'imagegenerationupdate');
        // The storage pools of a node (#4095). Not a class in $validClasses:
        // the generic create, import and mass delete know none of the rules
        // for a pool.
        self::_registerRoute($r, 'GET', '/storagenode/[i:id]/pools', [__CLASS__, 'storagePools'], 'storagepools');
        self::_registerRoute($r, 'GET', '/storagenode/[i:id]/pools/state', [__CLASS__, 'storagePoolState'], 'storagepoolstate');
        self::_registerRoute($r, 'POST', '/storagenode/[i:id]/pools', [__CLASS__, 'storagePoolCreate'], 'storagepoolcreate');
        self::_registerRoute($r, 'PATCH', '/storagenode/[i:id]/pools/[i:poolID]', [__CLASS__, 'storagePoolUpdate'], 'storagepoolupdate');
        self::_registerRoute($r, 'DELETE', '/storagenode/[i:id]/pools/[i:poolID]', [__CLASS__, 'storagePoolDelete'], 'storagepooldelete');
        // The image stores (#4248). Not a class in $validClasses: FOG makes and
        // removes the stores, and a user can only name one.
        self::_registerRoute($r, 'GET', '/imagestore', [__CLASS__, 'imageStoreList'], 'imagestores');
        self::_registerRoute($r, 'GET', '/imagestore/[i:id]', [__CLASS__, 'imageStore'], 'imagestore');
        self::_registerRoute($r, 'PATCH', '/imagestore/[i:id]', [__CLASS__, 'imageStoreRename'], 'imagestorerename');
        // Leases pushed by an external DHCP server (forum 18347). FOG never
        // connects to that server; a script there sends its leases. Its own
        // permission, network.leaseimport, so a script account needs nothing
        // broader.
        self::_registerRoute($r, 'POST', '/network/leases/import', [__CLASS__, 'networkLeaseImport'], 'networkleaseimport');
        // Alias. swagger.json is the filename people and tooling reach
        // for first -- Swagger UI predates the OpenAPI rename and the
        // habit stuck. Same handler, same document, so neither name is
        // the one that goes stale.
        self::_registerRoute($r, 'GET', '/swagger.json', [__CLASS__, 'openapi'], 'openapiSwaggerAlias');
        self::_registerRoute($r, 'GET', '/system/export', [__CLASS__, 'export'], 'export');
        // The Prometheus metrics (ADR 0067). The handler answers 404 unless
        // the request is on /api/v1.
        self::_registerRoute($r, 'GET', '/system/metrics', [__CLASS__, 'metrics'], 'metrics');
        // Every preference the CALLER holds, in one request. The saved
        // state of a dozen grids is a dozen keys, and a page that had to
        // ask for them one at a time would spend a round trip per table
        // before it could draw any of them.
        self::_registerRoute($r, 'GET', '/system/userprefs', [__CLASS__, 'userprefs'], 'userprefs');
        // One preference of the CALLER's. Note there is no user in the
        // path and no way to put one there: the id comes from the
        // session, so this route cannot address anybody else's row. That
        // is what lets it carry no permission beyond being signed in.
        self::_registerRoute($r, 'GET|POST|PUT|DELETE', '/system/userpref/[*:key]', [__CLASS__, 'userpref'], 'userpref');
        // The CALLER's saved filters for one grid, and saving a new one.
        // Like userpref above there is no user in the path: the id comes
        // from the session, and the manager filters every read and write
        // on it. Saving a GLOBAL filter is the one privileged operation
        // and is checked inside the handler, because it is a property of
        // the request body rather than of the route.
        self::_registerRoute($r, 'GET|POST', '/system/savedfilters', [__CLASS__, 'savedfilters'], 'savedfilters');
        self::_registerRoute($r, 'GET|PUT|DELETE', '/system/savedfilter/[i:id]', [__CLASS__, 'savedfilter'], 'savedfilter');
        // Who a filter can be shared WITH. A separate route rather than a
        // reuse of /user, /usergroup and /role because it returns id and
        // name only, and because it answers all three in one request --
        // the share editor needs every list before it can draw anything.
        //
        // Each section is gated on that entity's own view permission and
        // omitted when the caller lacks it, so this route discloses
        // nothing they could not already list.
        self::_registerRoute($r, 'GET', '/system/savedfiltertargets', [__CLASS__, 'savedfiltertargets'], 'savedfiltertargets');
        // The term as ?q= (or a POST body field), with ?limit=. The path
        // form below needs a capture that may contain a slash -- which is
        // what made #1673 possible -- and leaves `?`, `#` and `%` in a term
        // to the URL parser. This form has neither problem and is what the
        // sidebar search box sends; the path form stays for callers that
        // already use it.
        self::_registerRoute($r, 'GET|POST', '/[search|unisearch]', [__CLASS__, 'unisearch'], 'unisearch');
        self::_registerRoute($r, 'GET|POST', '/[search|unisearch]/[*:item]/[i:limit]?', [__CLASS__, 'unisearch'], 'unisearch');
        // Two names for one handler, so each verb carries its own permission
        // (GH-1950): PUT edits existing objects and needs .edit; POST makes
        // net-new groups and needs .create.
        self::_registerRoute($r, 'PUT', "{$expandedc}/join", [__CLASS__, 'joining'], 'joinupdate');
        self::_registerRoute($r, 'POST', "{$expandedc}/join", [__CLASS__, 'joining'], 'join');
        self::_registerRoute($r, 'GET', '/availablekernels', [__CLASS__, 'availablekernels'], 'kernelUpdate');
        self::_registerRoute($r, 'GET', '/availableinitrds', [__CLASS__, 'availableinitrds'], 'initrdUpdate');
        self::_registerRoute($r, 'GET', "{$expandeda}/[current|active]", [__CLASS__, 'active'], 'active');
        self::_registerRoute($r, 'GET', "{$expanded}/count/[*:whereItems]?", [__CLASS__, 'count'], 'count');
        self::_registerRoute($r, 'GET', "{$expanded}/names/[*:whereItems]?", [__CLASS__, 'names'], 'names');
        self::_registerRoute($r, 'GET', "{$expanded}/ids/[*:whereItems]?/[*:getField]?", [__CLASS__, 'ids'], 'ids');
        self::_registerRoute($r, 'GET', '/bandwidth/[*:dev]', [__CLASS__, 'bandwidth'], 'bandwidth');
        // Export and import of a class's rows (#2279). Before the id and the
        // list routes below, which would take /host/export as a filter. The
        // names are not 'export' and 'import': 'export' is the SQL dump
        // above, with its own permission. Both expand over every class and
        // answer 404 for one the Import/Export pages do not cover.
        self::_registerRoute($r, 'GET', "{$expanded}/export", [__CLASS__, 'classExport'], 'classexport');
        self::_registerRoute($r, 'POST', "{$expandedi}/import", [__CLASS__, 'classImport'], 'classimport');
        self::_registerRoute($r, 'GET', "{$expanded}/search/[*:item]", [__CLASS__, 'search'], 'search');
        self::_registerRoute($r, 'GET', "{$expanded}/[i:id]", [__CLASS__, 'indiv'], 'indiv');
        self::_registerRoute($r, 'GET', "{$expanded}/[list|all]?/[*:whereItems]?", [__CLASS__, 'listem'], 'list');
        self::_registerRoute($r, 'GET', '/pendingmacs', [__CLASS__, 'pendingmacs'], 'pendingmacs');
        self::_registerRoute($r, 'GET', '/whoami', [__CLASS__, 'whoami'], 'whoami');
        self::_registerRoute($r, 'GET', '/logfiles/[i:id]', [__CLASS__, 'logfiles'], 'logfiles');
        // PATCH is the same route as PUT (ADR 0050 section 9): one handler and
        // one route name, so the permission, the token scope, If-Match and the
        // impersonation gate are the ones PUT has. A PUT here is already a
        // partial update, which RFC 9110 does not allow; PATCH is the verb
        // that says so.
        self::_registerRoute($r, 'PUT|PATCH', "{$expandedc}/[i:id]/[update|edit]?", [__CLASS__, 'edit'], 'update');
        self::_registerRoute($r, 'POST', "{$expandedk}/[i:id]/[task]", [__CLASS__, 'task'], 'task');
        self::_registerRoute($r, 'POST', '/snapin/createwithfile', [__CLASS__, 'createSnapinWithFile'], 'snapinCreateWithFile');
        self::_registerRoute($r, 'POST', '/storagegroup/[i:id]/uploadsnapinfiles', [__CLASS__, 'uploadSnapinFiles'], 'uploadSnapinFiles');
        self::_registerRoute($r, 'POST', '/plugin/[i:id]/install', [__CLASS__, 'pluginInstall'], 'pluginInstall');
        self::_registerRoute($r, 'POST', "{$expandedc}/[create|new]?", [__CLASS__, 'create'], 'create');
        self::_registerRoute($r, 'GET', '/settings/cache', [__CLASS__, 'settingsCacheView'], 'settingsCacheView');
        self::_registerRoute($r, 'POST', '/settings/cache/flush', [__CLASS__, 'settingsCacheFlush'], 'settingsCacheFlush');
        self::_registerRoute($r, 'POST', '/settings/cache/refresh', [__CLASS__, 'settingsCacheRefresh'], 'settingsCacheRefresh');
        // Cancel always names one object. The id-less DELETE {class}/cancel
        // canceled every active row that matched the body -- all of them on
        // an empty body -- and is gone (GH-1949).
        self::_registerRoute($r, 'DELETE', "{$expandedt}/[i:id]/cancel", [__CLASS__, 'cancel'], 'cancel');
        self::_registerRoute($r, 'DELETE', "{$expandedw}/[i:id]/[delete|remove]?", [__CLASS__, 'delete'], 'delete');
        // The write verbs of a read-and-delete-only class answer 405. The
        // route names are the real ones, so the permission gate runs first.
        $refused = self::readDeleteOnlyClasses();
        if (count($refused) > 0) {
            $expandedr = sprintf('/[%s:class]', implode('|', $refused));
            self::_registerRoute($r, 'PUT', "{$expandedr}/join", [__CLASS__, 'refuseClassWrite'], 'joinupdate');
            self::_registerRoute($r, 'POST', "{$expandedr}/join", [__CLASS__, 'refuseClassWrite'], 'join');
            self::_registerRoute($r, 'POST', "{$expandedr}/import", [__CLASS__, 'refuseClassWrite'], 'classimport');
            self::_registerRoute($r, 'PUT|PATCH', "{$expandedr}/[i:id]/[update|edit]?", [__CLASS__, 'refuseClassWrite'], 'update');
            self::_registerRoute($r, 'POST', "{$expandedr}/[create|new]?", [__CLASS__, 'refuseClassWrite'], 'create');
        }
        $refusedTask = array_values(
            array_intersect((array)self::$validTaskingClasses, $refused)
        );
        if (count($refusedTask) > 0) {
            $expandedrt = sprintf('/[%s:class]', implode('|', $refusedTask));
            self::_registerRoute($r, 'POST', "{$expandedrt}/[i:id]/[task]", [__CLASS__, 'refuseClassWrite'], 'task');
        }
        /**
         * Plugin routes go on LAST, so a core path always matches first --
         * FastRoute's data structure is keyed by method and static/variable
         * shape rather than "first registered wins", and the /ext/ mount
         * point means the two sets cannot overlap anyway. Belt and braces on
         * purpose: this is a seam that lets third-party code answer a URL,
         * and it should be safe for two independent reasons.
         *
         * The permission each declares is handed to Authorization here rather
         * than read from the route later, so there is exactly one moment at
         * which a route and its permission are decided together.
         */
        foreach (self::pluginRoutes() as $route) {
            $handler = $route['handler'];
            if ('public' === $route['auth']) {
                // A public route answers for itself and not for the account
                // in the browser session. The OIDC callback stores roles
                // while another account can still be signed in.
                $handler = static function (...$args) use ($route) {
                    return Authorization::asSignIn(
                        static function () use ($route, $args) {
                            return call_user_func_array($route['handler'], $args);
                        }
                    );
                };
            }
            self::_registerRoute($r, $route['method'], $route['path'], $handler, $route['name']);
            if ('public' === $route['auth']) {
                // Declared public: no permission, because there is no
                // authenticated user to hold one.
                Authorization::declareRoutePermission($route['name'], null);
            } elseif (null !== $route['permission']) {
                Authorization::declareRoutePermission(
                    $route['name'],
                    $route['permission']
                );
            }
            // No third branch, and the absence is the point. A route that
            // declared no permission is registered but NOT declared here, so
            // resolveApiPermission() finds nothing and denies it. Passing null
            // through instead would read as "public" and hand an undeclared
            // route a free pass -- which is precisely the inversion this seam
            // must not have, and is what the gate test caught when this code
            // did exactly that.
        }
    }
    /**
     * Registers one route with the FastRoute collector, translating FOG's
     * AltoRouter-style bracket syntax on the way in.
     *
     * FastRoute has no concept of a route NAME (its reverse-routing feature
     * would be AltoRouter's generate(), which has zero callers anywhere in
     * this tree -- confirmed before this migration), but
     * Authorization::resolveApiPermission() and the OpenAPI route-coverage
     * test both key off the name string, so it rides along inside the
     * handler value instead of being dropped. setMatches() destructures it
     * back out.
     *
     * @param \FastRoute\RouteCollector $r      The collector being built.
     * @param string                    $method One or more '|'-joined verbs.
     * @param string                    $path   An AltoRouter-syntax path.
     * @param callable                  $target The route's handler.
     * @param string                    $name   The route's name.
     *
     * @return void
     */
    private static function _registerRoute(
        \FastRoute\RouteCollector $r,
        $method,
        $path,
        $target,
        $name
    ) {
        $r->addRoute(
            explode('|', $method),
            self::_toFastRoutePattern($path),
            ['target' => $target, 'name' => $name]
        );
    }
    /**
     * Translates one of FOG's AltoRouter-syntax route strings into FastRoute
     * syntax.
     *
     * AltoRouter: (/|.|)[type:name](?) -- e.g. /[i:id], /[*:key]?,
     * /[literal|literal] (no colon: a plain alternation, not a named
     * capture). FastRoute: {name:regex}, with optional segments expressed as
     * a trailing, NESTED [...] wrapper rather than a per-segment suffix.
     *
     * Returns null if the pattern can't be expressed in FastRoute's grammar
     * -- specifically, a mandatory segment following an optional one, which
     * FastRoute's own parser rejects ("Optional segments can only occur at
     * the end of a route"). Every route in FOG's own table that hits this
     * (there is exactly one: `cancel`) is registered by hand instead of
     * calling this method; a plugin-declared path that hits it is rejected
     * by _validatePluginRoute(), the same as any other malformed plugin
     * route, rather than silently mis-registered.
     *
     * @param string $route An AltoRouter-syntax route string.
     *
     * @return string|null
     */
    private static function _toFastRoutePattern($route)
    {
        $bracket = '`(/|\.|)\[([^:\]]*+)(?::([^:\]]*+))?\](\?|)`';
        if (!preg_match_all($bracket, $route, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            // No AltoRouter bracket tokens at all -- a pure literal path.
            return $route;
        }
        $shorthand = [
            'i'  => '[0-9]++',
            'a'  => '[0-9A-Za-z]++',
            'h'  => '[0-9A-Fa-f]++',
            '*'  => '.+?',
            '**' => '.++',
        ];
        $tokens = [];
        $cursor = 0;
        $ignoreN = 0;
        foreach ($m as $set) {
            $whole = $set[0][0];
            $offset = $set[0][1];
            $pre = $set[1][0];
            $type = $set[2][0];
            // An unmatched optional group (no colon in the bracket) still
            // has an offset-capture entry -- PCRE fills it with '' rather
            // than omitting it -- so a plain read already gives the '' this
            // needs, with no isset() to check an offset that always exists.
            $param = $set[3][0];
            $optional = '' !== $set[4][0];
            // No colon in the original bracket ($param === '') means
            // AltoRouter treated it as an unnamed literal/alternation, not a
            // capture -- give it a throwaway name so FastRoute's grammar
            // accepts it, and mark it for stripping in setMatches().
            $name = '' !== $param
                ? $param
                : (self::IGNORED_PARAM_PREFIX . $ignoreN++);
            $regex = isset($shorthand[$type]) ? $shorthand[$type] : $type;
            $tokens[] = [
                'gap' => substr($route, $cursor, $offset - $cursor),
                'segment' => $pre . "{{$name}:{$regex}}",
                'optional' => $optional,
            ];
            $cursor = $offset + strlen($whole);
        }
        $tail = substr($route, $cursor);
        $seenOptional = false;
        foreach ($tokens as $token) {
            if ($seenOptional && ('' !== $token['gap'] || !$token['optional'])) {
                return null;
            }
            $seenOptional = $seenOptional || $token['optional'];
        }
        if ($seenOptional && '' !== $tail) {
            return null;
        }
        // Gap text (literal, non-bracket) is always mandatory, no matter
        // which token follows it -- only the bracket ITSELF is optional. A
        // gap can only be non-empty on the FIRST optional token (the
        // validation above rejects a non-empty gap on any later one), so
        // folding it into $mandatory before opening the chain is always
        // correct: it is the literal text between the mandatory run and the
        // optional one, e.g. "/count" in "{class}/count/[*:whereItems]?".
        $mandatory = '';
        $optionalChain = [];
        foreach ($tokens as $token) {
            $mandatory .= $token['gap'];
            if ($token['optional']) {
                $optionalChain[] = $token['segment'];
            } else {
                $mandatory .= $token['segment'];
            }
        }
        $nested = '';
        foreach (array_reverse($optionalChain) as $segment) {
            $nested = '[' . $segment . $nested . ']';
        }
        return $mandatory . $nested . $tail;
    }
    /**
     * Sets the matches variable
     *
     * A completely unmatched path and a matched path with the wrong verb
     * both leave `false` in $matches, as AltoRouter's match() did. GH-1953:
     * the distinction FastRoute's dispatch() makes is kept in $_unmatched,
     * so runMatches() can answer 404 or 405 instead of 501 for both.
     *
     * It dispatches the logical path the constructor stored and tested, never
     * a second reading of REQUEST_URI. A path outside the webroot is not
     * found.
     *
     * @return void
     */
    public static function setMatches()
    {
        // Dispatch exactly the logical path the constructor computed and
        // authenticated. A path outside the webroot is not found.
        $requestUri = self::_requestPath();
        if (null === $requestUri) {
            self::$matches = false;
            self::$_unmatched = [\FastRoute\Dispatcher::NOT_FOUND];
            return;
        }
        $requestMethod = (string)filter_input(INPUT_SERVER, 'REQUEST_METHOD');
        if ('' === $requestMethod) {
            $requestMethod = 'GET';
        }
        $result = self::$router->dispatch($requestMethod, $requestUri);
        if (\FastRoute\Dispatcher::FOUND !== $result[0]) {
            self::$matches = false;
            self::$_unmatched = $result;
            return;
        }
        $params = array_filter(
            $result[2],
            static function ($key) {
                return 0 !== strpos((string)$key, self::IGNORED_PARAM_PREFIX);
            },
            ARRAY_FILTER_USE_KEY
        );
        self::$matches = [
            'target' => $result[1]['target'],
            'params' => $params,
            'name' => $result[1]['name'],
        ];
    }
    /**
     * The path of this request, as the router sees it: the webroot and the
     * query string are stripped. Null when the path is outside the webroot.
     *
     * @return string|null
     */
    private static function _requestPath()
    {
        // The logical path the constructor stored and tested (no query).
        // Strip the webroot only when the path starts with it: the old blind
        // length strip dispatched /abc/agent/v1/poll as /agent/v1/poll after
        // the constructor's path tests had seen no agent route, which skipped
        // the agent certificate gate (#2686). Null means outside the webroot.
        $requestUri = self::$_logicalRequestPath;
        if ('' === $requestUri) {
            $requestUri = '/';
        }
        $base = rtrim(self::$_webrootbase, '/');
        if (0 !== strpos($requestUri, $base . '/')) {
            return null;
        }
        return (string)substr($requestUri, strlen($base));
    }
    /**
     * Signals a deprecated alias spelling of the matched route (#3216).
     *
     * The route table keeps every alias (none is removed). Each operation
     * has one canonical spelling, the one the OpenAPI document describes:
     *
     *   POST /{class}            not /create, /new
     *   PUT|PATCH /{class}/{id}  not /update, /edit
     *   DELETE /{class}/{id}     not /delete, /remove
     *   GET /{class}             not /list, /all
     *   ?filter=                 not a filter in the path (list, count, names)
     *   GET /{class}/current     not /active
     *   /unisearch?q=            not /search, not /unisearch/{item}/{limit}
     *
     * An alias gets the RFC 9745 Deprecation header, the Link
     * rel="deprecation" to the page that lists them, and a Link
     * rel="successor-version" (RFC 5829) to the canonical path on the
     * prefix the request used. The answer is unchanged. /{class}/ids keeps
     * its path filter: its trailing field name has no query spelling.
     *
     * @return void
     */
    private static function _signalDuplicatePath()
    {
        if (!self::$apiRequest) {
            return;
        }
        $name = (string)(self::$matches['name'] ?? '');
        $params = (array)(self::$matches['params'] ?? []);
        $segments = explode('/', trim((string)self::_requestPath(), '/'));
        $class = (string)($params['class'] ?? '');
        $id = (int)($params['id'] ?? 0);
        $last = (string)end($segments);
        $second = (string)($segments[1] ?? '');
        $filtered = '' !== (string)($params['whereItems'] ?? '');
        $canonical = null;
        switch ($name) {
            case 'create':
                if (in_array($last, ['create', 'new'], true)) {
                    $canonical = '/' . $class;
                }
                break;
            case 'update':
                if (in_array($last, ['update', 'edit'], true)) {
                    $canonical = '/' . $class . '/' . $id;
                }
                break;
            case 'delete':
                if (in_array($last, ['delete', 'remove'], true)) {
                    $canonical = '/' . $class . '/' . $id;
                }
                break;
            case 'list':
                if ($filtered || in_array($second, ['list', 'all'], true)) {
                    $canonical = '/' . $class;
                }
                break;
            case 'count':
            case 'names':
                if ($filtered) {
                    $canonical = '/' . $class . '/' . $name;
                }
                break;
            case 'active':
                if ('active' === $second) {
                    $canonical = '/' . $class . '/current';
                }
                break;
            case 'unisearch':
                if ('search' === (string)$segments[0] || count($segments) > 1) {
                    $canonical = '/unisearch';
                }
                break;
        }
        if (null === $canonical) {
            return;
        }
        Deprecation::signal(
            'alias path ' . self::$reqmethod . ' ' . implode('/', $segments),
            self::DUPLICATE_PATHS_DEPRECATED_SINCE,
            null,
            self::DUPLICATE_PATHS_DOCS
        );
        // Always the /api/v1 spelling: on the unversioned prefix this
        // replaces the prefix's same-path successor, which would name the
        // alias again (#3216).
        Deprecation::successor(
            rtrim(self::$_webrootbase, '/') . '/' . self::API_V1_SEGMENT
            . $canonical
        );
    }
    /**
     * Gets the matches.
     *
     * @return array
     */
    public static function getMatches()
    {
        return self::$matches;
    }

    /**
     * Runs the matches
     *
     * @return void
     */
    public static function runMatches()
    {
        if (self::$matches
            && is_callable(self::$matches['target'])
        ) {
            Authorization::requireApiPermission(
                Authorization::resolveApiPermission(
                    self::$matches['name'] ?? '',
                    self::$matches['params']['class'] ?? ''
                ),
                // The class and id the route addressed, so the audit header
                // says WHAT was acted on and not only which permission was
                // consulted. Resolution itself is unchanged.
                self::$matches['params']['class'] ?? '',
                self::$matches['params']['id'] ?? 0,
                // The matched route name, for the impersonation gate. The
                // routes a span may still write resolve to a null
                // permission, so the name is the only thing that separates
                // them from the exempt ones it must refuse.
                self::$matches['name'] ?? ''
            );
            // Object-scope boundary (optional, plugin-enforced): a per-object
            // REST call carries the target id; confirm it is within the acting
            // user's scope. Inert unless a listener registers.
            Authorization::requireApiObjectScope(
                self::$matches['params']['class'] ?? '',
                self::$matches['params']['id'] ?? 0
            );
            self::_assertTargetVisible(
                self::$matches['target'],
                self::$matches['params']['class'] ?? '',
                self::$matches['params']['id'] ?? 0
            );
            // After the permission and scope gates, so a refused caller is
            // not told about a canonical path (#3216).
            self::_signalDuplicatePath();
            // The add of a storage pool needs more than its permission in the
            // map. Before the key: a stored answer must not go to a caller who
            // cannot add a pool now, and a refusal must not be stored (#4095).
            if ('storagepoolcreate' === (self::$matches['name'] ?? '')) {
                self::_answer(static function () {
                    RouteStoragePools::assertCanCreate((int)(self::$matches['params']['id'] ?? 0));
                });
            }
            // #3216: Idempotency-Key on every state-changing POST, not only
            // create and task (which call it themselves).
            if ('POST' === self::$reqmethod
                && array_key_exists(
                    (string)(self::$matches['name'] ?? ''),
                    self::IDEMPOTENT_POST_ROUTES
                )
            ) {
                RouteEntityWrite::_idempotencyBegin();
            }
            $args = array_values(self::$matches['params']);
            // Capture ?filter= for the route about to run. Done HERE, in
            // the dispatcher, because this is the only place that knows the
            // request matched a filterable route -- see handleWhereItems().
            self::captureRequestFilter(self::$matches['name'] ?? '');
            // And which class a REST read route reads, so the row-owner
            // boundary applies to that read only (#2719).
            self::captureOwnerScopeRead(
                self::$matches['name'] ?? '',
                self::$matches['params']['class'] ?? ''
            );
            // Splitting call to get closure from 'target' index of self::$matches
            // from the execution of the closure.
            // For some reason this trips up some versions of PHP, thus breaking search.
            $target = self::$matches['target'];
            $target(...$args);
            return;
        }
        // #2691: a caller who may not view the class the path names is told
        // 403 before 404 or 405, so the answer does not reveal which routes
        // exist on that class. A matched route already refuses that caller.
        self::_refuseUnmatchedClassWithoutView();
        // GH-1953: a path no route owns is 404 and a known path with the
        // wrong verb is 405, not 501. 501 means the server lacks a feature;
        // here the client asked for something that does not exist.
        if (\FastRoute\Dispatcher::METHOD_NOT_ALLOWED === (self::$_unmatched[0] ?? null)) {
            // FastRoute lists every verb registered on the path, including
            // the refuseClassWrite 405 stubs. Drop those so Allow names only
            // verbs that do not answer 405 (same rule as refuseClassWrite).
            header(
                'Allow: ' . self::refusedWriteAllow(
                    (string)self::_requestPath(),
                    (array)self::$_unmatched[1]
                )
            );
            self::sendResponse(
                HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
                json_encode(['error' => _('Method not allowed.')])
            );
        }
        if (\FastRoute\Dispatcher::NOT_FOUND === (self::$_unmatched[0] ?? null)) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('')
            );
        }
        self::sendResponse(
            HTTPResponseCodes::HTTP_NOT_IMPLEMENTED
        );
    }
    /**
     * The two site rules of a class as one SQL fragment, or null for none:
     * the object's own site, and the site of the row's owner (#3414).
     *
     * For a query that does not go through listem(). A '*' holder and an
     * install with no sites get null.
     *
     * @param string      $class The class to read.
     * @param string|null $table The table to qualify columns with, or null
     *                           for the class's own table.
     * @param bool        $write True for the rows a write changes.
     *
     * @return string|null
     */
    public static function visibleWhere($class, $table = null, $write = false)
    {
        return RouteQuery::visibleWhere(self::_scope(), $class, $table, $write);
    }
    /**
     * visibleWhere() as text to append to a statement, or '' for no limit, so
     * a statement with no limit keeps its text (#3414).
     *
     * @param string $class The class to read. The fragment names its table.
     * @param string $join  AND, or WHERE for a statement that has none.
     *
     * @return string
     */
    public static function visibleSql($class, $join = 'AND')
    {
        $where = self::visibleWhere($class);
        return null === $where ? '' : " $join ($where)";
    }
    /**
     * Ends the request with a 404 unless the caller may see and change every
     * row a bulk action names (#3414).
     *
     * Call it before the first write. One id that fails refuses the whole
     * batch. A hidden id and a missing id get the same answer. A row is
     * judged by visibleWhere() and by each host it reaches (rowHostIDs()),
     * where a plugin's OBJECT_SCOPE_CHECK has its say too. It sends the
     * response itself, so a page's catch cannot change the status. For a
     * caller with no boundary, a missing id passes.
     *
     * @param string $class The class of the rows.
     * @param array  $ids   The ids the request names.
     *
     * @return void
     */
    public static function assertRowsVisible($class, array $ids)
    {
        if (count($ids) < 1) {
            return;
        }
        if (!RouteQuery::rowsVisible(self::_scope(), $class, $ids)) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'error' => _('An item in this request was not found. Nothing was changed.'),
                        'title' => _('Not found')
                    ]
                )
            );
        }
    }
    /**
     * Refuses an update, a delete, a task start or a cancel of a row the
     * caller may not see, as a GET does (#3427). A row of the acting person
     * that names another site's object can be read, but not changed.
     *
     * The dispatcher calls it, before the object lock and the If-Match
     * compare: a wait or a 412 would show that the row exists. Not in edit()
     * and delete(), which code with no signed-in user calls too. A missing
     * row passes, and the route answers its 404.
     *
     * @param callable $target The target of the matched route.
     * @param string   $class  The class the path names.
     * @param int      $id     The id the path names.
     *
     * @return void
     */
    private static function _assertTargetVisible($target, $class, $id)
    {
        $writes = [
            [__CLASS__, 'edit'],
            [__CLASS__, 'delete'],
            [__CLASS__, 'task'],
            [__CLASS__, 'cancel']
        ];
        if (!in_array($target, $writes, true)) {
            return;
        }
        self::_handle(static function () use ($class, $id) {
            $classname = strtolower($class);
            RouteQuery::_assertReadRowInScope(
                RouteRead::_newEntity($classname, $id),
                $classname,
                RouteRead::_classVars($classname),
                true
            );
        });
    }
    /**
     * Answers 403 for an unmatched path on a class the caller may not view.
     *
     * The first path segment names the class (/host/1/edit). When it is a
     * routed class and the caller does not hold that class's view
     * permission (the one GET /{class} requires), the gate refuses the
     * request the way a matched route does: an audit row and 403. A caller
     * who may view the class still gets 404 or 405. Any other path (no
     * class segment, or a segment that is not a class) is left to the
     * 404 and 405 answers.
     *
     * @return void
     */
    private static function _refuseUnmatchedClassWithoutView()
    {
        $class = (string)strtok(ltrim((string)self::_requestPath(), '/'), '/');
        if ('' === $class
            || !in_array($class, (array)self::$validClasses, true)
        ) {
            return;
        }
        $perm = Authorization::resolveApiPermission('list', $class);
        // can() first, so a permitted caller leaves no "allowed" audit row
        // for a request that then answers 404 or 405.
        if (Authorization::can($perm)) {
            return;
        }
        Authorization::requireApiPermission($perm, $class, 0, 'list');
    }
    /**
     * Forwards to RouteRequest::requestHeader().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $key The $_SERVER key, e.g. HTTP_IF_MATCH.
     * @return string|null The trimmed value, or null when the request sent
     *                     no such header. A header sent blank is '', so a
     *                     caller can tell the two apart.
     *
     * @route-split-forwarder
     */
    public static function requestHeader($key)
    {
        return RouteRequest::requestHeader($key);
    }
    /**
     * Forwards to RouteResponse::refuse().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int      $status  The status.
     * @param string   $code    The problem code.
     * @param string   $text    The message.
     * @param string[] $headers Extra header lines, e.g. 'Retry-After: 1'.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function refuse($status, $code, $text, array $headers = [])
    {
        RouteResponse::refuse($status, $code, $text, $headers);
    }
    /**
     * Forwards to RouteAuth::bearerCredential().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return string|null The decoded token, or null when no Bearer
     *                     credential was presented at all. An empty string
     *                     means the Bearer scheme was named with no token:
     *                     the scheme still decides the request (a 401, no
     *                     fall-through to the other schemes), but nothing is
     *                     audited or counted.
     *
     * @route-split-forwarder
     */
    public static function bearerCredential()
    {
        return RouteAuth::bearerCredential();
    }
    /**
     * Forwards to RouteResponse::sendResponse().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int          $code The code to break head on.
     * @param string|false $msg  The response body, already encoded. Callers
     *                           that have a message to send build a JSON
     *                           object for it -- `{"error": "..."}` is the
     *                           shape the UI reads -- because breakHead()
     *                           echoes this verbatim under a Content-Type of
     *                           application/json, so a bare sentence arrives
     *                           as a body no client can parse. false sends
     *                           no body at all.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function sendResponse($code, $msg = false)
    {
        RouteResponse::sendResponse($code, $msg);
    }
    /**
     * Forwards to RoutePreferences::userprefs().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function userprefs()
    {
        self::$data = RoutePreferences::userprefs();
    }
    /**
     * The handler of RoutePreferences::savedfilters() (ADR 0066).
     *
     * @return void
     */
    public static function savedfilters()
    {
        self::$data = self::_handle(static function () {
            return RoutePreferences::savedfilters();
        });
        // /api/v1 types `modified` as a list types a datetime
        // (scorecard row 13).
        RoutePrefixShim::_armV1(
            self::_scope(),
            'savedfilters',
            'savedfilter',
            ['modified' => 'sfModifiedTime'],
            'savedFilters'
        );
    }
    /**
     * Forwards to RoutePreferences::savedfilter().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id the filter
     * @return void
     */
    public static function savedfilter($id)
    {
        self::$data = self::_handle(static function () use ($id) {
            return RoutePreferences::savedfilter($id);
        });
    }
    /**
     * Forwards to RoutePreferences::savedfiltertargets().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function savedfiltertargets()
    {
        self::$data = RoutePreferences::savedfiltertargets();
    }
    /**
     * The largest JSON body accepted, plain or after decompression.
     *
     * A compressed body's expansion ratio is the caller's to choose, so
     * the limit web servers put on the upload is no limit at all on what
     * decoding it costs: a megabyte of zeroes gzips to about a kilobyte.
     * 8 MB is roughly 60,000 reported programs, well past the ~2,800 a
     * package-managed host actually sends.
     */
    const MAX_DECOMPRESSED_BODY = 8388608;
    /**
     * Forwards to RoutePreferences::userpref().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $key the preference key
     * @return void
     */
    public static function userpref($key)
    {
        self::$data = self::_handle(static function () use ($key) {
            return RoutePreferences::userpref($key);
        });
    }
    /**
     * Forwards to RouteSystem::status().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function status()
    {
        self::$data = RouteSystem::status();
    }
    /**
     * Forwards to RouteAuth::oauthToken().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     *
     * @route-split-forwarder
     */
    public static function oauthToken()
    {
        RouteAuth::oauthToken();
    }
    /**
     * The handler of RouteAgent::agentEnroll() (ADR 0066).
     *
     * @return void
     */
    public static function agentEnroll()
    {
        self::_sendAgent(RouteAgent::agentEnroll());
    }
    /**
     * The handler of RouteAgent::agentFeatures() (ADR 0066).
     *
     * @return void
     */
    public static function agentFeatures()
    {
        $features = RouteAgent::agentFeatures();
        header('X-FOG-Agent-Features: ' . implode(', ', $features));
        self::_sendAgent([HTTPResponseCodes::HTTP_SUCCESS, ['status' => 'ok', 'features' => $features]]);
    }
    /**
     * The handler of RouteAgent::agentRejoinStart() (ADR 0066).
     *
     * @return void
     */
    public static function agentRejoinStart()
    {
        self::_sendAgent(RouteAgent::agentRejoinStart());
    }
    /**
     * The handler of RouteAgent::agentIdentityCheck() (ADR 0066).
     *
     * @return void
     */
    public static function agentIdentityCheck()
    {
        self::_sendAgent(RouteAgent::agentIdentityCheck());
    }
    /**
     * The handler of RouteAgent::fosTaskProgress() (ADR 0066).
     *
     * @return void
     */
    public static function fosTaskProgress()
    {
        $answer = self::_handle(static function () {
            return RouteAgent::fosTaskProgress();
        });
        self::_sendAgent([HTTPResponseCodes::HTTP_SUCCESS, $answer]);
    }
    /**
     * The handler of RouteAgent::fosTaskScreen() (ADR 0066).
     *
     * @return void
     */
    public static function fosTaskScreen()
    {
        $answer = self::_handle(static function () {
            return RouteAgent::fosTaskScreen();
        });
        self::_sendAgent([HTTPResponseCodes::HTTP_SUCCESS, $answer]);
    }
    /**
     * The handler of RouteAgent::agentPoll() (ADR 0066).
     *
     * @return void
     */
    public static function agentPoll()
    {
        self::_sendAgent(RouteAgent::agentPoll());
    }
    /**
     * The handler of RouteAgent::agentResult() (ADR 0066).
     *
     * @return void
     */
    public static function agentResult()
    {
        self::_sendAgent(RouteAgent::agentResult());
    }
    /**
     * The handler of RouteAgent::agentPayload() (ADR 0066).
     *
     * @param string $capability the capability
     * @param int    $id         the row under it
     * @return void
     */
    public static function agentPayload($capability, $id)
    {
        $answer = RouteAgent::agentPayload($capability, $id);
        if (null !== $answer) {
            self::_sendAgent($answer);
        }
    }
    /**
     * The handler of RouteAgent::agentRenew() (ADR 0066).
     *
     * @return void
     */
    public static function agentRenew()
    {
        self::_sendAgent(RouteAgent::agentRenew());
    }
    /**
     * The handler of RouteAgent::pendingEnrollments() (ADR 0066). The answer
     * is made in blocks, as the rows are read, and it ends the request.
     *
     * @return void
     */
    public static function agentEnrollments()
    {
        $state = ApiVersion::typed() ? (self::queryParam('state') ?? 'pending') : 'pending';
        if (!in_array($state, ['pending', 'denied'], true)) {
            self::sendResponse(400, json_encode(['error' => _('Invalid enrollment state.')]));
            return;
        }
        // Not printer(): it needs the whole list in memory, and none of its
        // steps apply here (no secret fields, ?fields=, v1 shape, Link).
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_SUCCESS,
            HTTPResponseCodes::spoolRows(RouteAgent::pendingEnrollments($state))
        );
    }
    /**
     * Forwards to RouteAgent::agentEnrollmentDecide().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int    $id     the enrollment row
     * @param string $action approve, deny, or allow-again on the versioned API
     * @return void
     */
    public static function agentEnrollmentDecide($id, $action)
    {
        self::$data = self::_handle(static function () use ($id, $action) {
            return RouteAgent::agentEnrollmentDecide($id, $action);
        });
    }
    /**
     * Forwards to RouteAgent::agentSeatRemove().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id the host
     * @return void
     */
    public static function agentSeatRemove($id)
    {
        self::$data = self::_handle(static function () use ($id) {
            return RouteAgent::agentSeatRemove($id);
        });
    }
    /**
     * Forwards to RouteAgent::agentTokens().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function agentTokens()
    {
        self::$data = RouteAgent::agentTokens();
    }
    /**
     * Forwards to RouteAgent::agentTokenMint().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function agentTokenMint()
    {
        self::$data = self::_handle(static function () {
            return RouteAgent::agentTokenMint();
        });
    }
    /**
     * Forwards to RouteAgent::agentTokenRevoke().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id the token row
     * @return void
     */
    public static function agentTokenRevoke($id)
    {
        self::$data = self::_handle(static function () use ($id) {
            return RouteAgent::agentTokenRevoke($id);
        });
    }
    /**
     * The handler of RouteImages::multicastSessionPin() (ADR 0066).
     *
     * @param int $id the multicast session
     * @return void
     */
    public static function multicastSessionPin($id)
    {
        $issued = self::_handle(static function () use ($id) {
            return RouteImages::multicastSessionPin($id);
        });
        // The code goes through printer(), which ends the response. Setting
        // the status by hand and leaving self::$data to the dispatcher does
        // not work: the dispatcher's own printer() call then sends 200 over
        // it.
        self::printer($issued, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * The handler of RouteImages::imagePin() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imagePin($id)
    {
        $issued = self::_handle(static function () use ($id) {
            return RouteImages::imagePin($id);
        });
        // Through printer(), as multicastSessionPin() does.
        self::printer($issued, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * The handler of RouteImages::imageIntegrity() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageIntegrity($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageIntegrity($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * Asks every enabled storage node of one image to verify it. The service
     * does the work on its next pass, so the answer is 202 and the rows are
     * Pending.
     *
     * @param int $id the image
     *
     * @return void
     */
    public static function imageVerify($id)
    {
        Authorization::requireApiObjectScope('image', (int)$id);
        $Image = new Image((int)$id);
        if (!$Image->isValid()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        // No files to verify (#3690).
        $reason = ImagingEngine::dataRefusal($Image, false);
        if ('' !== $reason) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_CONFLICT,
                json_encode(['error' => $reason, 'code' => 'request.conflict'])
            );
        }
        ImageIntegrity::request((int)$id);
        // As the page does (ImageManagement::verifyimagePost()): the request
        // gets its own row, with the API caller as the actor (#2429).
        Audit::record(
            ImageIntegrity::requestAuditRow((int)$id, $Image->get('name'))
        );
        self::printer(
            ['rows' => ImageIntegrity::apiRows(ImageIntegrity::rows((int)$id))],
            HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
    /**
     * The handler of RouteImages::imageWim() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageWim($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageWim($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imageWimImport() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageWimImport($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageWimImport($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imageWimEdition() (ADR 0066).
     *
     * @param int $id the image that holds the WIM file
     * @return void
     */
    public static function imageWimEdition($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageWimEdition($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * The handler of RouteImages::imageEngine() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageEngine($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageEngine($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imageEngineChange() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageEngineChange($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageEngineChange($id);
        });
        // A job: the change is not done yet.
        self::printer(
            $body,
            isset($body['job']) ? HTTPResponseCodes::HTTP_ACCEPTED : HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * The handler of RouteImages::imageEngineRetry() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageEngineRetry($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageEngineRetry($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imageEngineCancel() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageEngineCancel($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageEngineCancel($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imagePools() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imagePools($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imagePools($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imagePoolMove() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imagePoolMove($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imagePoolMove($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imagePoolRetry() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imagePoolRetry($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imagePoolRetry($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imagePoolCancel() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imagePoolCancel($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imagePoolCancel($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imageGenerations() (ADR 0066).
     *
     * @param int $id the image
     * @return void
     */
    public static function imageGenerations($id)
    {
        $body = self::_handle(static function () use ($id) {
            return RouteImages::imageGenerations($id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imageRestore() (ADR 0066).
     *
     * @param int $id  the image
     * @param int $gen the generation
     * @return void
     */
    public static function imageRestore($id, $gen)
    {
        $body = self::_handle(static function () use ($id, $gen) {
            return RouteImages::imageRestore($id, $gen);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imageGenerationDelete() (ADR 0066).
     *
     * @param int $id  the image
     * @param int $gen the generation
     * @return void
     */
    public static function imageGenerationDelete($id, $gen)
    {
        $body = self::_handle(static function () use ($id, $gen) {
            return RouteImages::imageGenerationDelete($id, $gen);
        });
        self::printer($body, HTTPResponseCodes::HTTP_ACCEPTED);
    }
    /**
     * The handler of RouteImages::imageGenerationUpdate() (ADR 0066).
     *
     * @param int $id  the image
     * @param int $gen the generation
     * @return void
     */
    public static function imageGenerationUpdate($id, $gen)
    {
        $body = self::_handle(static function () use ($id, $gen) {
            return RouteImages::imageGenerationUpdate($id, $gen);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteStoragePools::pools(). The five pool handlers use
     * _answer(), because a 403 comes as the exception of Authorization.
     *
     * @param int $id the storage node
     * @return void
     */
    public static function storagePools($id)
    {
        $body = self::_answer(static function () use ($id) {
            return RouteStoragePools::pools((int)$id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteStoragePools::states().
     *
     * @param int $id the storage node
     * @return void
     */
    public static function storagePoolState($id)
    {
        $body = self::_answer(static function () use ($id) {
            return RouteStoragePools::states((int)$id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteStoragePools::create().
     *
     * @param int $id the storage node
     * @return void
     */
    public static function storagePoolCreate($id)
    {
        $body = self::_answer(static function () use ($id) {
            return RouteStoragePools::create((int)$id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * The handler of RouteStoragePools::update().
     *
     * @param int $id     the storage node
     * @param int $poolID the pool
     * @return void
     */
    public static function storagePoolUpdate($id, $poolID)
    {
        $body = self::_answer(static function () use ($id, $poolID) {
            return RouteStoragePools::update((int)$id, (int)$poolID);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteStoragePools::delete().
     *
     * @param int $id     the storage node
     * @param int $poolID the pool
     * @return void
     */
    public static function storagePoolDelete($id, $poolID)
    {
        $body = self::_answer(static function () use ($id, $poolID) {
            return RouteStoragePools::delete((int)$id, (int)$poolID);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImageStores::stores(). The three image store handlers
     * use _answer(), as the pool handlers do.
     *
     * @return void
     */
    public static function imageStoreList()
    {
        $body = self::_answer(static function () {
            return RouteImageStores::stores();
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImageStores::store().
     *
     * @param int $id the image store
     * @return void
     */
    public static function imageStore($id)
    {
        $body = self::_answer(static function () use ($id) {
            return RouteImageStores::store((int)$id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImageStores::rename().
     *
     * @param int $id the image store
     * @return void
     */
    public static function imageStoreRename($id)
    {
        $body = self::_answer(static function () use ($id) {
            return RouteImageStores::rename((int)$id);
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * Replaces the leases of one external DHCP server.
     *
     * The body is JSON: source and a list of leases (see LeaseImport). It
     * does not use _requestBody(), which has no size limit: the size is
     * checked before json_decode() sees the body. A lease that fails its
     * checks is skipped and counted. Only that source's rows are replaced.
     *
     * @return void
     */
    public static function networkLeaseImport()
    {
        $raw = LeaseImport::readBody();
        if (null === $raw) {
            self::setErrorMessage(
                _('Request body is too large'),
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE
            );
        }
        $vars = json_decode((string)$raw, true);
        if (!is_array($vars) || !isset($vars['leases'])
            || !is_array($vars['leases'])
        ) {
            self::setErrorMessage(
                _('Request body must be a JSON object with source and leases'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $manager = new NetworkLeaseManager();
        // FOG's own rows carry gethostname() of the master, so that name is
        // reserved even when FOG runs no DHCP server and has no rows. So is
        // the name and hostname of every storage node: the master is one of
        // them, and this request may run on a node that is not the master.
        $problem = LeaseImport::sourceProblem(
            $vars['source'] ?? null,
            array_merge(
                [(string)gethostname()],
                $manager->ownServerNames(),
                $manager->storageNodeNames()
            )
        );
        if ('' !== $problem) {
            self::setErrorMessage(
                $problem,
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        if (count($vars['leases']) > LeaseImport::MAX_LEASES) {
            self::setErrorMessage(
                _('Too many leases in one request'),
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE
            );
        }
        list($rows, $skipped) = LeaseImport::rows($vars['leases']);
        $stored = $manager->replaceImported((string)$vars['source'], $rows);
        self::$data = [
            'source' => (string)$vars['source'],
            'stored' => $stored,
            'skipped' => $skipped,
        ];
    }
    /**
     * Forwards to RouteImages::bootPinRevoke().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id the PIN row
     * @return void
     */
    public static function bootPinRevoke($id)
    {
        self::$data = self::_handle(static function () use ($id) {
            return RouteImages::bootPinRevoke($id);
        });
    }
    /**
     * How long a transfer token lives, in seconds (ADR 0055, D4).
     *
     * @var int
     */
    const IMAGE_TRANSFER_TTL = 3600;
    /**
     * The handler of RouteAgent::peerVersionInformation() (ADR 0066).
     *
     * @return void
     */
    public static function peerVersionInformation()
    {
        $versions = self::_handle(static function () {
            return RouteAgent::peerVersionInformation();
        });
        header('Cache-Control: no-store');
        self::sendResponse(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode($versions, JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    /**
     * The handler of RouteAgent::peerFirmwareCache() (ADR 0066).
     *
     * @return void
     */
    public static function peerFirmwareCache()
    {
        header('Cache-Control: no-store');
        $answer = self::_handle(static function () {
            return RouteAgent::peerFirmwareCache();
        });
        if (is_string($answer)) {
            self::sendResponse(HTTPResponseCodes::HTTP_SUCCESS, $answer);
            return;
        }
        $info = fstat($answer);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/octet-stream');
        header('Content-Length: ' . $info['size']);
        fpassthru($answer);
        fclose($answer);
        exit;
    }

    /**
     * The handler of RouteAgent::peerSharedSettings().
     *
     * @return void
     */
    public static function peerSharedSettings()
    {
        header('Cache-Control: no-store');
        $settings = self::_handle(static function () {
            return RouteAgent::peerSharedSettings();
        });
        self::sendResponse(HTTPResponseCodes::HTTP_SUCCESS, $settings);
    }
    /**
     * The handler of RouteAgent::agentPeerApproval() (ADR 0066).
     *
     * @return void
     */
    public static function agentPeerApproval()
    {
        $approval = self::_handle(static function () {
            return RouteAgent::agentPeerApproval();
        });
        header('Cache-Control: no-store');
        self::sendResponse(HTTPResponseCodes::HTTP_SUCCESS, json_encode($approval));
    }
    /** @return void */
    public static function snapinTransferList()
    {
        $body = self::_handle([RouteSnapinTransfer::class, 'catalog']);
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }

    /** @return void */
    public static function printerCatalogList()
    {
        $body = self::_handle([RoutePrinterCatalog::class, 'catalog']);
        header('Cache-Control: no-store');
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }

    /** @return void */
    public static function snapinTransferGrant($id)
    {
        $body = self::_handle(static fn () => RouteSnapinTransfer::grant((int)$id));
        header('Cache-Control: no-store');
        self::printer($body, HTTPResponseCodes::HTTP_CREATED);
    }

    /**
     * The handler of RouteImages::imageTransferList() (ADR 0066).
     *
     * @return void
     */
    public static function imageTransferList()
    {
        $body = self::_handle(static function () {
            return RouteImages::imageTransferList();
        });
        self::printer($body, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * The handler of RouteImages::imageTransferGrant() (ADR 0066).
     *
     * @param int $id The image.
     * @return void
     */
    public static function imageTransferGrant($id)
    {
        $grant = self::_handle(static function () use ($id) {
            return RouteImages::imageTransferGrant($id);
        });
        // The grant holds a credential: no cache may keep it.
        if (!headers_sent()) {
            header('Cache-Control: no-store');
        }
        self::printer($grant, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * Forwards to RouteWebhooks::webhookList().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookList()
    {
        RouteWebhooks::webhookList(self::_scope());
    }
    /**
     * Forwards to RouteWebhooks::webhookCreate().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function webhookCreate()
    {
        self::_handle(static function () {
            RouteWebhooks::webhookCreate(self::_scope());
        });
    }
    /**
     * Forwards to RouteWebhooks::webhookGet().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookGet($id)
    {
        RouteWebhooks::webhookGet(self::_scope(), $id);
    }
    /**
     * Forwards to RouteWebhooks::webhookUpdate().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     */
    public static function webhookUpdate($id)
    {
        self::_handle(static function () use ($id) {
            RouteWebhooks::webhookUpdate(self::_scope(), $id);
        });
    }
    /**
     * Forwards to RouteWebhooks::webhookDelete().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookDelete($id)
    {
        RouteWebhooks::webhookDelete(self::_scope(), $id);
    }
    /**
     * Forwards to RouteWebhooks::webhookRotate().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookRotate($id)
    {
        RouteWebhooks::webhookRotate(self::_scope(), $id);
    }
    /**
     * Forwards to RouteWebhooks::webhookTest().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookTest($id)
    {
        RouteWebhooks::webhookTest(self::_scope(), $id);
    }
    /**
     * Forwards to RouteWebhooks::webhookDeliveries().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The endpoint.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookDeliveries($id)
    {
        RouteWebhooks::webhookDeliveries(self::_scope(), $id);
    }
    /**
     * Forwards to RouteWebhooks::webhookRedeliver().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $id The delivery.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function webhookRedeliver($id)
    {
        RouteWebhooks::webhookRedeliver(self::_scope(), $id);
    }
    /**
     * Forwards to RouteSystem::openapi().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function openapi()
    {
        self::$data = RouteSystem::openapi();
    }
    /**
     * Forwards to RouteSystem::openapiForUi().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function openapiForUi()
    {
        self::$data = RouteSystem::openapiForUi();
    }
    /**
     * The handler of RouteSystem::metrics() (ADR 0066, ADR 0067).
     *
     * Not through sendResponse(): a metrics body is text, not JSON.
     *
     * @return void
     */
    public static function metrics()
    {
        list($type, $body) = self::_handle(static function () {
            return RouteSystem::metrics();
        });
        header('Cache-Control: no-store');
        header('Vary: Accept');
        HTTPResponseCodes::breakHead(HTTPResponseCodes::HTTP_SUCCESS, $body, $type);
    }
    /**
     * The handler of RouteImportExport::export() (ADR 0066).
     *
     * @return void
     */
    public static function export()
    {
        RouteImportExport::export();
        exit;
    }
    /**
     * Forwards to RouteImportExport::importExportPage().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class  A route class from IMPORT_EXPORT_CLASSES.
     * @param string $action 'export' or 'import'.
     * @return \FOG\Base\FOGPage|null Null when the class has no such page.
     *
     * @route-split-forwarder
     */
    public static function importExportPage($class, $action)
    {
        return RouteImportExport::importExportPage($class, $action);
    }
    /**
     * Forwards to RouteImportExport::siteScopedRows().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The route class the rows belong to.
     * @param array  $rows  Rows that each carry their object `id`.
     * @return array The rows the caller may see.
     *
     * @route-split-forwarder
     */
    public static function siteScopedRows($class, array $rows)
    {
        return RouteImportExport::siteScopedRows($class, $rows);
    }
    /**
     * Forwards to RouteImportExport::exportHeaders().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param bool $truncated True when the row cap cut the export short.
     * @return string[]
     *
     * @route-split-forwarder
     */
    public static function exportHeaders($truncated)
    {
        return RouteImportExport::exportHeaders($truncated);
    }
    /**
     * The handler of RouteImportExport::classExport() (ADR 0066).
     *
     * @param string $class The class to export.
     * @return void
     */
    public static function classExport($class)
    {
        $export = self::_handle(static function () use ($class) {
            return RouteImportExport::classExport($class);
        });
        foreach (self::exportHeaders($export['truncated']) as $line) {
            header($line);
        }
        self::sendResponse(HTTPResponseCodes::HTTP_SUCCESS, $export['document']);
    }
    /**
     * The handler of RouteImportExport::classImport() (ADR 0066).
     *
     * @param string $class The class to import into.
     * @return void
     */
    public static function classImport($class)
    {
        list($code, $answer) = self::_handle(static function () use ($class) {
            return RouteImportExport::classImport($class);
        });
        self::sendResponse($code, json_encode($answer));
    }
    /**
     * Forwards to RouteImportExport::importRequest().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class       The route class.
     * @param string $body        The request body.
     * @param string $contentType The Content-Type header, '' for none.
     * @return array [int $httpStatus, array $body]
     *
     * @route-split-forwarder
     */
    public static function importRequest($class, $body, $contentType)
    {
        return RouteImportExport::importRequest($class, $body, $contentType);
    }
    /**
     * Forwards to RouteSystem::settingsCacheFlush().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function settingsCacheFlush()
    {
        self::$data = RouteSystem::settingsCacheFlush();
    }
    /**
     * Forwards to RouteSystem::settingsCacheView().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function settingsCacheView()
    {
        self::$data = RouteSystem::settingsCacheView();
    }
    /**
     * Forwards to RouteSystem::settingsCacheRefresh().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function settingsCacheRefresh()
    {
        self::$data = RouteSystem::settingsCacheRefresh();
    }
    /**
     * Forwards to RouteRead::listem().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Override php://input to blank.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return void
     */
    public static function listem(
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::$data = self::_answer(static function () use ($class, $whereItems, $inputoverride, $operator, $orderby) {
            return RouteRead::listem(self::_scope(), $class, $whereItems, $inputoverride, $operator, $orderby);
        });
    }
    /**
     * Forwards to RouteListing::paginate().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param array $pass_vars The resolved pagination request (start/length).
     * @return void
     */
    public static function paginate($pass_vars)
    {
        self::$data = RouteListing::paginate(self::_scope(), self::$data, $pass_vars);
    }
    /**
     * Forwards to RouteListing::pageUrl().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param int $start  The row offset for the page.
     * @param int $length The page size.
     * @return string
     *
     * @route-split-forwarder
     */
    public static function pageUrl($start, $length)
    {
        return RouteListing::pageUrl($start, $length);
    }
    /**
     * Forwards to RouteRead::count().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Override php://input to blank.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     *
     * @return void
     */
    public static function count(
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::$data = self::_answer(static function () use ($class, $whereItems, $inputoverride, $operator, $orderby) {
            return RouteRead::count(self::_scope(), $class, $whereItems, $inputoverride, $operator, $orderby);
        });
    }
    /**
     * Forwards to RouteListing::getCount().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class         The class to work with.
     * @param mixed  $whereItems    Any special things to search for.
     * @param bool   $inputoverride Ignored. An internal count never reads
     *                              php://input (GH-2203); kept so existing
     *                              callers keep working.
     * @param string $operator      The operator for the SQL. AND is default.
     * @param string $orderby       How to order the returned values.
     * @return int
     */
    public static function getCount(
        $class,
        $whereItems = false,
        $inputoverride = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        return self::_answer(static function () use ($class, $whereItems, $inputoverride, $operator, $orderby) {
            return RouteListing::getCount(self::_scope(), $class, $whereItems, $inputoverride, $operator, $orderby);
        });
    }
    /**
     * getCount() for a check that must count the rows of every owner.
     *
     * Only the row-owner rule is off. A host, group, user, user group or task
     * is still limited to the caller's sites, as in getCount(). Equal to
     * getCount() for as long as getCount() opts out itself.
     *
     * @param string $class      The class to work with.
     * @param mixed  $whereItems Any special things to search for.
     * @param string $operator   The operator for the SQL. AND is default.
     *
     * @return int
     */
    public static function everyCount($class, $whereItems = false, $operator = 'AND')
    {
        return self::_scope()->everyOwner(
            static function () use ($class, $whereItems, $operator) {
                return self::getCount($class, $whereItems, true, $operator);
            }
        );
    }
    /**
     * getCount(), without the rows of another site's host or group.
     *
     * For a number a user sees. getCount() counts every row, because the
     * checks that look for rows outside the caller's sites need them. A '*'
     * holder and an install with no sites get the same number from both.
     *
     * @param string $class      The class to work with.
     * @param mixed  $whereItems Any special things to search for.
     *
     * @return int
     */
    public static function getVisibleCount($class, $whereItems = false)
    {
        // The scope of the REST count of the class (#2719).
        return self::_answer(static function () use ($class, $whereItems) {
            return RouteListing::getCount(ReadScope::forRoute('count', $class), $class, $whereItems);
        });
    }
    /**
     * Forwards to RouteListing::unisearch().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string   $item  The "search" term.
     * @param bool|int $limit Limit the results?
     * @return void
     */
    public static function unisearch($item = null, $limit = 0)
    {
        self::$data = self::_answer(static function () use ($item, $limit) {
            return RouteListing::unisearch(self::_scope(), $item, $limit);
        });
    }
    /**
     * Forwards to RouteListing::search().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The class to work with.
     * @param string $item  The "search".
     * @return void
     */
    public static function search($class, $item)
    {
        self::$data = self::_answer(static function () use ($class, $item) {
            return RouteListing::search(self::_scope(), $class, $item);
        });
    }
    /**
     * The handler of RouteRead::indiv() (ADR 0066).
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    public static function indiv($class, $id)
    {
        try {
            self::$data = self::_answer(static function () use ($class, $id) {
                return RouteRead::indiv(self::_scope(), $class, $id);
            });
        } finally {
            // A PHP \Error passes _answer(), and its 500 keeps the tag.
            RouteResponse::sendEntityTag(self::_scope());
        }
    }

    /**
     * The handler of RouteEntityWrite::edit() (ADR 0066).
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     * @return void
     */
    public static function edit($class, $id)
    {
        try {
            self::$data = self::_answer(static function () use ($class, $id) {
                return RouteEntityWrite::edit(self::_scope(), $class, $id);
            });
        } finally {
            // A PHP \Error passes _answer(), and its 500 keeps the tag.
            RouteResponse::sendEntityTag(self::_scope());
        }
        // The body of an update is the saved object, shaped as a v1 read.
        RoutePrefixShim::_armV1(self::_scope(), 'single', $class);
    }
    /**
     * The handler of RouteTasking::task() (ADR 0066).
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     * @return void
     */
    public static function task($class, $id)
    {
        // An Idempotency-Key makes a retry of this task create safe: the
        // same key and request replays the first answer (see Idempotency).
        RouteEntityWrite::_idempotencyBegin();
        $result = self::_handle(static function () use ($class, $id) {
            return RouteTasking::task(self::_scope(), $class, $id);
        });
        // v1 only (ADR 0050 section 9): the answer names the tasks. The
        // unversioned route keeps its 200 and the placeholder body.
        if (!Problem::$strict) {
            return;
        }
        // 201 when a task was made, and Location when it was exactly one.
        // No task made, or only a held one reused, is still a success: 200.
        $handles = RouteTasking::taskHandles($result);
        $created = $handles['created'];
        if ($created && 1 === count($handles['tasks'])) {
            RoutePrefixShim::_v1Location('task', $handles['tasks'][0]['id']);
        }
        self::sendResponse(
            $created
                ? HTTPResponseCodes::HTTP_CREATED
                : HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['tasks' => $handles['tasks']], JSON_UNESCAPED_SLASHES)
        );
    }
    /**
     * Forwards to RouteTasking::createdTaskIDs().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param object $class The Host or Group the task was made for.
     * @param mixed  $made  What createImagePackage() returned.
     * @return array<int> The task ids, in the order made.
     *
     * @route-split-forwarder
     */
    public static function createdTaskIDs($class, $made)
    {
        return RouteTasking::createdTaskIDs($class, $made);
    }
    /**
     * Forwards to RouteTasking::heldTaskID().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param object $class The Host or Group.
     * @return int
     *
     * @route-split-forwarder
     */
    public static function heldTaskID($class)
    {
        return RouteTasking::heldTaskID($class);
    }
    /**
     * Forwards to RouteTasking::tasksWereCreated().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param array<int> $ids The ids from createdTaskIDs().
     * @param int        $had The id heldTaskID() read before the call.
     * @return bool
     *
     * @route-split-forwarder
     */
    public static function tasksWereCreated(array $ids, $had)
    {
        return RouteTasking::tasksWereCreated($ids, $had);
    }
    /**
     * The handler of RouteEntityWrite::create() (ADR 0066).
     *
     * @param string $class The class to work with.
     * @return void
     */
    public static function create($class)
    {
        self::_handle(static function () use ($class) {
            RouteEntityWrite::assertCreatable($class);
        });
        // An Idempotency-Key makes a retry of this create safe: the same
        // key and request replays the first answer (see Idempotency).
        RouteEntityWrite::_idempotencyBegin();
        $id = self::_answer(static function () use ($class) {
            return RouteEntityWrite::create($class);
        });
        // The body of a create is the new object, shaped as a v1 read.
        RoutePrefixShim::_armV1(self::_scope(), 'single', $class);
        // The related rows are the ones a GET shows the caller (#3427).
        $narrow = self::_scope()->beginNarrow(true);
        try {
            self::indiv(strtolower($class), $id);
        } finally {
            if ($narrow) {
                self::_scope()->endNarrow();
            }
        }
        // v1 only: 201 and where the new object lives. Printed here, which
        // ends the request, because the dispatcher's own print sends 200.
        if (Problem::$strict) {
            // The id the read just loaded, so the Location names the object
            // the body describes.
            $newId = is_array(self::$data) ? (string)(self::$data['id'] ?? '') : '';
            RoutePrefixShim::_v1Location(strtolower($class), $newId);
            self::printer(self::$data, HTTPResponseCodes::HTTP_CREATED);
        }
    }
    /**
     * The handler of RouteEntityWrite::createSnapinWithFile() (ADR 0066).
     *
     * @return void
     */
    public static function createSnapinWithFile()
    {
        $id = self::_handle(static function () {
            return RouteEntityWrite::createSnapinWithFile();
        });
        // Printed here with the code, which ends the request: the
        // dispatcher's own print sends 200.
        RoutePrefixShim::_armV1(self::_scope(), 'single', 'snapin');
        self::indiv('Snapin', $id);
        if (Problem::$strict) {
            RoutePrefixShim::_v1Location('snapin', $id);
        }
        self::printer(self::$data, HTTPResponseCodes::HTTP_CREATED);
    }
    /**
     * The handler of RouteEntityWrite::uploadSnapinFiles() (ADR 0066).
     *
     * @param int $id Storage Group ID
     * @return void
     */
    public static function uploadSnapinFiles($id)
    {
        self::_handle(static function () use ($id) {
            RouteEntityWrite::uploadSnapinFiles($id);
        });
        // Ends the request, so the dispatcher's print cannot replace the
        // status or send a null body.
        self::sendResponse(HTTPResponseCodes::HTTP_NO_CONTENT);
    }
    /**
     * The handler of RouteSystem::pluginInstall() (ADR 0066).
     *
     * @param int $id The plugin id.
     * @return void
     */
    public static function pluginInstall($id)
    {
        self::_handle(static function () use ($id) {
            RouteSystem::pluginInstall($id);
        });
        self::sendResponse(HTTPResponseCodes::HTTP_NO_CONTENT);
    }
    /**
     * Forwards to RouteTasking::rowHostIDs().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname the class, such as snapintask, scheduledtask,
     *                          multicastsession, macaddressassociation or
     *                          agentenrollment
     * @param array  $ids       the ids the request names
     * @return int[] host ids to judge, 0 left out
     *
     * @route-split-forwarder
     */
    public static function rowHostIDs($classname, array $ids)
    {
        return RouteTasking::rowHostIDs($classname, $ids);
    }
    /**
     * The handler of RouteTasking::cancel() (ADR 0066).
     *
     * @param string $class The class to cancel tasks of.
     * @param int    $id    The id of the item.
     * @return void
     */
    public static function cancel($class, $id)
    {
        self::_handle(static function () use ($class, $id) {
            RouteTasking::cancel($class, $id);
        });
    }
    /**
     * Forwards to RouteListing::getsearchbody().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The class to get vars for/from.
     * @return array
     */
    public static function getsearchbody($class)
    {
        return self::_handle(static function () use ($class) {
            return RouteListing::getsearchbody($class);
        });
    }
    /**
     * Forwards to RouteListing::active().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The class to use.
     * @return void
     */
    public static function active($class)
    {
        self::$data = self::_answer(static function () use ($class) {
            return RouteListing::active(self::_scope(), $class);
        });
    }
    /**
     * Forwards to RouteEntityDelete::delete().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of class to remove.
     * @return object|null whatever deletemass() gave back; it is this
     *                     method's own return statement, not a side effect
     */
    public static function delete($class, $id)
    {
        return self::_handle(static function () use ($class, $id) {
            return RouteEntityDelete::delete($class, $id);
        });
    }
    /**
     * Forwards to RouteResponse::setErrorMessage().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string   $message The error message to pass.
     * @param bool|int $code    Send custom error code.
     * @param array    $extra   More body members, such as the problem `code`
     *                          and `errors` (ADR 0049). Merged after `error`.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function setErrorMessage($message, $code = false, $extra = [])
    {
        RouteResponse::setErrorMessage(self::_scope(), $message, $code, $extra);
    }
    /**
     * Forwards to RouteResponse::emitLinkHeader().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed $data The response payload.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function emitLinkHeader($data)
    {
        RouteResponse::emitLinkHeader($data);
    }
    /**
     * Forwards to RouteResponse::getData().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return string
     *
     * @route-split-forwarder
     */
    public static function getData()
    {
        return RouteResponse::getData();
    }
    /**
     * Forwards to RouteResponse::printer().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed    $data The data to print.
     * @param bool|int $code Send custom error code.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function printer($data, $code = false)
    {
        RouteResponse::printer(self::_scope(), $data, $code);
    }
    /**
     * Forwards to RouteFieldPolicy::stripSensitivePayload().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed $data The payload about to be encoded.
     * @return mixed
     *
     * @route-split-forwarder
     */
    public static function stripSensitivePayload($data)
    {
        return RouteFieldPolicy::stripSensitivePayload(self::_scope(), $data);
    }
    /**
     * Forwards to RouteRead::getter().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The name of the class.
     * @param object $class     The class to work with.
     *
     * @return object|array|null
     */
    public static function getter($classname, $class)
    {
        return self::_answer(static function () use ($classname, $class) {
            return RouteRead::getter(self::_scope(), $classname, $class);
        });
    }
    /**
     * Parses the ?expand=a,b,c[,all] query parameter into the scope of the
     * request.
     *
     * @return void
     *
     * @route-split-forwarder
     */
    public static function parseExpand()
    {
        self::_scope()->parseExpand(self::queryParam('expand'));
    }
    /**
     * Forwards to RouteRequest::queryParam().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $key The parameter name to read.
     * @return string|null The raw value, or null when absent.
     *
     * @route-split-forwarder
     */
    public static function queryParam($key)
    {
        return RouteRequest::queryParam($key);
    }
    /**
     * True when the client asked for any relation expansion.
     *
     * @return bool
     *
     * @route-split-forwarder
     */
    public static function expandRequested()
    {
        return self::_scope()->expandRequested();
    }
    /**
     * True when a specific relation token was requested (or ?expand=all).
     *
     * @param string $token The relation token to test.
     *
     * @return bool
     *
     * @route-split-forwarder
     */
    public static function wantsExpand($token)
    {
        return self::_scope()->wantsExpand($token);
    }
    /**
     * Forwards to RouteFieldPolicy::sensitiveFieldMap().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return array ['fields' => tier-1, 'always' => tier-2, 'exempt' => map]
     *
     * @route-split-forwarder
     */
    public static function sensitiveFieldMap()
    {
        return RouteFieldPolicy::sensitiveFieldMap();
    }
    /**
     * Forwards to RouteFieldPolicy::serverOwnedFields().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class The class name (any case).
     * @return array friendly keys
     *
     * @route-split-forwarder
     */
    public static function serverOwnedFields($class)
    {
        return RouteFieldPolicy::serverOwnedFields($class);
    }
    /**
     * Forwards to RouteFieldPolicy::createReferenceFields().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return string[] The field names.
     *
     * @route-split-forwarder
     */
    public static function createReferenceFields($classname, $classVars)
    {
        return RouteFieldPolicy::createReferenceFields($classname, $classVars);
    }
    /**
     * Forwards to RouteFieldPolicy::checkedReferenceFields().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return array Field names.
     *
     * @route-split-forwarder
     */
    public static function checkedReferenceFields($classname, $classVars)
    {
        return RouteFieldPolicy::checkedReferenceFields($classname, $classVars);
    }
    /**
     * Forwards to RouteFieldPolicy::stripSensitive().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The class the data belongs to.
     * @param mixed  $data      The serialized object (assoc array).
     * @return mixed
     *
     * @route-split-forwarder
     */
    public static function stripSensitive($classname, $data, $alwaysOnly = false)
    {
        return RouteFieldPolicy::stripSensitive($classname, $data, $alwaysOnly);
    }
    /**
     * Forwards to RouteFieldPolicy::maskSensitiveSetting().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed $data A serialized setting row.
     * @return mixed
     *
     * @route-split-forwarder
     */
    public static function maskSensitiveSetting($data)
    {
        return RouteFieldPolicy::maskSensitiveSetting($data);
    }
    /**
     * Forwards to RouteFieldPolicy::isSensitiveSetting().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $key The settingKey to test.
     * @return bool
     *
     * @route-split-forwarder
     */
    public static function isSensitiveSetting($key)
    {
        return RouteFieldPolicy::isSensitiveSetting($key);
    }
    /**
     * Forwards to RouteRead::relationMap().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The entity classname.
     *
     * @return array
     *
     * @route-split-forwarder
     */
    public static function relationMap($classname)
    {
        return RouteRead::relationMap($classname);
    }
    /**
     * Forwards to RouteRead::expandRelations().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The entity classname.
     * @param object $class     The loaded entity object.
     * @param array  $data      The serialized entity data.
     *
     * @return array
     */
    public static function expandRelations($classname, $class, $data)
    {
        return self::_answer(static function () use ($classname, $class, $data) {
            return RouteRead::expandRelations(self::_scope(), $classname, $class, $data);
        });
    }
    /**
     * Forwards to RouteRead::enrichPluginItems().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $classname The entity classname.
     * @param object $class     The loaded entity object.
     * @param array  $data      The serialized entity data.
     *
     * @return array
     *
     * @route-split-forwarder
     */
    public static function enrichPluginItems($classname, $class, $data)
    {
        return RouteRead::enrichPluginItems($classname, $class, $data);
    }
    /**
     * The handler of RouteSystem::bandwidth() (ADR 0066).
     *
     * @param string $dev The device to get bandwidth from.
     * @return void Prints and ends the request.
     */
    public static function bandwidth($dev)
    {
        echo json_encode(RouteSystem::bandwidth($dev));
        exit;
    }
    /**
     * Forwards to RouteRead::ids().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string      $class      The class to get list of.
     * @param array|false $whereItems The items to filter; see RouteRead::ids().
     * @param mixed       $getField   The field to get, or an array of fields.
     * @param string      $operator   The operator for the SQL. AND is default.
     * @param string      $orderby    How to order the returned values.
     *
     * @return void
     */
    public static function ids(
        $class,
        $whereItems = [],
        $getField = 'id',
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::$data = self::_answer(static function () use ($class, $whereItems, $getField, $operator, $orderby) {
            return RouteRead::ids(self::_scope(), $class, $whereItems, $getField, $operator, $orderby);
        });
    }
    /**
     * Returns the matching ids directly as a PHP array.
     *
     * Convenience wrapper around ids() that skips the
     * json_encode/json_decode round-trip getData() incurs, for the
     * common `Route::ids(...); json_decode(Route::getData())` idiom.
     *
     * Unwraps the `data` envelope ids() now emits, exactly as getList()
     * unwraps listem()'s. The envelope is the WIRE format -- it exists so a
     * code generator can name the response schema -- and an internal caller
     * wants the rows, not the shape they are posted in. Without this every
     * one of the ~220 call sites walks a one-element array whose single
     * member is the list it asked for: no error, just null for every field.
     * That is the failure getRows() below was written to end, and it has now
     * shipped four times.
     *
     * @param string      $class      The class to get list of.
     * @param array|false $whereItems The items to filter. Never read from
     *                                the request body: an empty array and
     *                                false both mean no filter. GH-2203.
     * @param mixed  $getField   The field to get, or an array of fields, in
     *                           which case each element is a map of field
     *                           name => value rather than a bare value.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return array
     */
    public static function getIds(
        $class,
        $whereItems = [],
        $getField = 'id',
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::_scope()->beginInternalRead();
        try {
            self::_scope()->everyOwner(static function () use ($class, $whereItems, $getField, $operator, $orderby) {
                self::ids($class, $whereItems, $getField, $operator, $orderby);
            });
        } finally {
            self::_scope()->endInternalRead();
        }
        $data = self::$data;
        self::$data = '';
        return RouteRead::unwrapData($data);
    }
    /**
     * getIds() for a check or a save that must see the rows of every owner:
     * uniqueness, members outside the caller's sites, a cascade.
     *
     * Only the row-owner rule is off. A host, group, user, user group or task
     * is still limited to the caller's sites, as in getIds(). A check that
     * needs every one of those reads its table with plain SQL, as
     * RouteTasking::_sessionHostIDs() does. Equal to getIds() for as long as getIds() opts
     * out itself.
     *
     * @param string      $class      The class to get list of.
     * @param array|false $whereItems The items to filter.
     * @param mixed       $getField   The field or fields to get.
     * @param string      $operator   The operator for the SQL. AND is default.
     * @param string      $orderby    How to order the returned values.
     *
     * @return array
     */
    public static function everyIds(
        $class,
        $whereItems = [],
        $getField = 'id',
        $operator = 'AND',
        $orderby = 'name'
    ) {
        return self::_scope()->everyOwner(
            static function () use ($class, $whereItems, $getField, $operator, $orderby) {
                return self::getIds($class, $whereItems, $getField, $operator, $orderby);
            }
        );
    }
    /**
     * Returns the matching names directly as a PHP object list.
     *
     * The names() counterpart of getIds(), and it exists for the same reason
     * getIds() does: names() answers on the wire with a `data` envelope, and
     * every internal caller wants the rows. Nine call sites used to reach
     * names() through asValue() with a comment saying there was no envelope
     * to unwrap; that stopped being true the moment the wire format changed,
     * and one wrapper is what stops it silently becoming untrue again.
     *
     * Rows come back as stdClass, as asValue() gave them, so the callers'
     * `$row->id` / `$row->name` reads are unchanged.
     *
     * Failures rethrow rather than ending the response; see asValue().
     *
     * @param string $class      The class to get the names of.
     * @param array  $whereItems The items to filter.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return array
     */
    public static function getNames(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::_scope()->beginInternalRead();
        try {
            $data = self::_scope()->everyOwner(static function () use ($class, $whereItems, $operator, $orderby) {
                return self::asValue(
                    function () use ($class, $whereItems, $operator, $orderby) {
                        self::names($class, $whereItems, $operator, $orderby);
                    }
                );
            });
        } finally {
            self::_scope()->endInternalRead();
        }
        if (is_object($data) && isset($data->data)) {
            $data = $data->data;
        }
        return is_array($data) ? $data : [];
    }
    /**
     * getNames() for a check that must see the rows of every owner.
     *
     * Only the row-owner rule is off. A host, group, user, user group or task
     * is still limited to the caller's sites, as in getNames(). Equal to
     * getNames() for as long as getNames() opts out itself.
     *
     * @param string $class      The class to get the names of.
     * @param array  $whereItems The items to filter.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return array
     */
    public static function everyNames(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        return self::_scope()->everyOwner(
            static function () use ($class, $whereItems, $operator, $orderby) {
                return self::getNames($class, $whereItems, $operator, $orderby);
            }
        );
    }
    /**
     * Returns a list's rows directly as a PHP array.
     *
     * The listem() counterpart of getIds(), and the reason it exists is the
     * same: `Route::listem(...); json_decode(Route::getData());` encodes the
     * result to JSON only to decode it straight back, and leaves every caller
     * holding the paginated envelope.
     *
     * That envelope is the DataTables and pagination contract and is not going
     * anywhere -- but the rows live under its `data` key, and a caller that
     * iterates the envelope instead walks its eleven scalar members (draw,
     * recordsTotal, the page URLs...) and gets null for every field. It does
     * not error, it warns. That mistake has shipped three times: the ou
     * plugin never set ADOU on any client check-in, canceling a group's tasks
     * canceled nothing, and the iPXE menu never applied its fog.local label.
     *
     * This returns the rows, so there is no envelope for a caller to hold
     * wrongly. Every permission filter, hook, expand and pluginItems step
     * still runs -- listem() does the work and this adds no policy.
     *
     * The imageID of a task is the image that a person sees, in a row and in
     * a filter: for the task of an edition (#3571) the edition. getIds() has
     * the stored one.
     *
     * Failures rethrow rather than ending the response; see failed().
     *
     * @param string $class      The class to list.
     * @param mixed  $whereItems The items to filter on.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned rows.
     *
     * @throws \Exception When the underlying query fails.
     *
     * @return array The rows, or an empty array. Never null, so a foreach
     *               over the result is always safe.
     */
    public static function getList(
        $class,
        $whereItems = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        self::$_rethrowDepth++;
        try {
            // inputoverride stays true: an internal caller is not answering a
            // DataTables POST, and without it listem() would read pagination
            // out of php://input and silently page a result the caller asked
            // for in full.
            self::_scope()->everyOwner(static function () use ($class, $whereItems, $operator, $orderby) {
                self::listem($class, $whereItems, true, $operator, $orderby);
            });
            $data = self::$data;
            self::$data = '';
        } finally {
            self::$_rethrowDepth--;
        }
        if (is_array($data) && isset($data['data'])) {
            $rows = is_array($data['data']) ? $data['data'] : [];
        } else {
            $rows = is_array($data) ? $data : [];
        }
        // An internal caller reads the plain credential (#3156). The API
        // emitters (listem(), indiv()) stay sealed and stripped.
        foreach ($rows as $at => $row) {
            $rows[$at] = RouteRead::_openSealedRow($class, $row);
        }
        return RouteRead::objectify($rows);
    }
    /**
     * getList() for a check or a save that must see the rows of every owner.
     *
     * Only the row-owner rule is off. A host, group, user, user group or task
     * is still limited to the caller's sites, as in getList(). Equal to
     * getList() for as long as getList() opts out itself.
     *
     * @param string $class      The class to list.
     * @param mixed  $whereItems The items to filter on.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned rows.
     *
     * @throws \Exception When the underlying query fails.
     *
     * @return array The rows, or an empty array.
     */
    public static function everyList(
        $class,
        $whereItems = false,
        $operator = 'AND',
        $orderby = 'name'
    ) {
        return self::_scope()->everyOwner(
            static function () use ($class, $whereItems, $operator, $orderby) {
                return self::getList($class, $whereItems, $operator, $orderby);
            }
        );
    }
    /**
     * Returns one entity directly as a PHP object.
     *
     * The indiv() counterpart of getIds(). indiv()'s payload is flat -- there
     * is no envelope on a single entity -- so this exists for the round-trip
     * and for the not-found behavior rather than for unwrapping.
     *
     * Existence is established first with an id-only query, deliberately.
     * indiv() answers a row it cannot find with sendResponse(404), which
     * reaches breakHead() and exits, and that is the right answer at the HTTP
     * boundary. Rather than change it, this asks a cheap indexed question
     * first so the wrapper can return null the way its callers need. One
     * extra id-only query is the price of not making indiv() ambiguous.
     *
     * Failures rethrow rather than ending the response; see failed().
     *
     * @param string $class The class to fetch.
     * @param mixed  $id    The id to fetch.
     *
     * @throws \Exception When the underlying query fails.
     *
     * @return object|null The entity, or null when no such row exists or the
     *                     caller may not see it.
     */
    public static function getItem($class, $id)
    {
        self::$_rethrowDepth++;
        try {
            if (count(self::getIds($class, ['id' => $id])) === 0) {
                return null;
            }
            self::indiv($class, $id);
            $data = self::$data;
            self::$data = '';
        } finally {
            self::$_rethrowDepth--;
        }
        // getter() builds an associative array; hand back the object graph so
        // call sites read the same as the json_decode() form they replace.
        return RouteRead::objectify(RouteRead::_openSealedRow($class, $data));
    }
    /**
     * Runs any router call as a value rather than as a response.
     *
     * getList() and getItem() cover listem() and indiv(), which is most of the
     * tree, and they drop the envelope because their callers only ever wanted
     * the rows. Some callers want the envelope: taskscheduler reads
     * `->recordsFiltered` off active() for its task count and then iterates
     * `->data`, so unwrapping would change what it does.
     *
     * This is the escape hatch for those, and for the helpers no wrapper
     * covers -- active(), names(), availablekernels(), logfiles(). It returns
     * exactly what `json_decode(Route::getData())` returned, envelope and all,
     * so adopting it is a swap with no semantic change at all. What it adds is
     * the part the daemons need: inside the callable, a failure raises instead
     * of ending the process.
     *
     *     $tasks = Route::asValue(function () { Route::active('scheduledtask'); });
     *     $tasks->recordsFiltered;   // reads exactly as before
     *
     * Prefer getList()/getItem() where they fit; they say more about intent
     * and they remove the envelope that has now caused three silent bugs.
     *
     * @param callable $call Makes the router call. Its return value is
     *                       ignored; the result is read from Route::$data,
     *                       which is how every helper reports.
     *
     * @throws \Exception Whatever the call raised, rather than exiting.
     *
     * @return mixed
     */
    public static function asValue(callable $call)
    {
        // A helper that is also an API endpoint, such as names(), sets a
        // JSON Content-Type. Run as a value, it must not change the type of
        // the response around it. Before this rule, an HTML page went out
        // as JSON, and the browser showed its source.
        $keep = RouteResponse::_contentType();
        self::$_rethrowDepth++;
        try {
            $call();
            $data = self::$data;
            self::$data = '';
        } finally {
            self::$_rethrowDepth--;
            if (!headers_sent() && RouteResponse::_contentType() !== $keep) {
                header($keep ?? RouteResponse::_defaultContentType());
            }
        }
        return RouteRead::objectify($data);
    }

    /**
     * Forwards to RouteEntityDelete::deletemass().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class      The class we're to remove items.
     * @param array  $whereItems The items we're removing.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    The order the filter is applied in.
     * @param bool   $archiveTopLevel false only for internal rollback cleanup.
     * @return object|null the query result
     */
    public static function deletemass(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name',
        $archiveTopLevel = true
    ) {
        return self::_handle(static function () use ($class, $whereItems, $operator, $orderby, $archiveTopLevel) {
            return RouteEntityDelete::deletemass($class, $whereItems, $operator, $orderby, $archiveTopLevel);
        });
    }

    /**
     * Forwards to RouteEntityDelete::hostRemoved().
     *
     * @param Host  $Host     The host, with its id.
     * @param array $audience EntityEvents::audienceBefore() of the host.
     * @return void
     *
     * @route-split-forwarder
     */
    public static function hostRemoved(Host $Host, array $audience = [])
    {
        RouteEntityDelete::hostRemoved($Host, $audience);
    }

    /**
     * Forwards to RouteRead::names().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param string $class      The class to get list of.
     * @param mixed  $whereItems If we want to filter items.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return void
     */
    public static function names(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        header('Content-type: application/json');
        self::$data = self::_answer(static function () use ($class, $whereItems, $operator, $orderby) {
            return RouteRead::names(self::_scope(), $class, $whereItems, $operator, $orderby);
        });
    }
    /**
     * The handler of RouteJoining::joining() (ADR 0066).
     *
     * @param string $class The class to join items to.
     * @return void
     */
    public static function joining($class)
    {
        self::_answer(static function () use ($class) {
            RouteJoining::joining(self::_scope(), $class);
        });
        self::sendResponse(
            'POST' === self::$reqmethod
                ? HTTPResponseCodes::HTTP_CREATED
                : HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
    /**
     * Forwards to RouteSystem::pendingmacs().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function pendingmacs()
    {
        self::$data = self::_answer(static function () {
            return RouteSystem::pendingmacs(self::_scope());
        });
    }
    /**
     * Forwards to RouteSystem::kernelOrInitJson().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param array  $data   The releases from GitHub
     * @param string $type   Kernel or initrd
     * @param bool   $pinned Require a download URL bound to its FOS release tag
     * @return array The parsed data to present in the frontend
     *
     * @route-split-forwarder
     */
    public static function kernelOrInitJson($data, $type, $pinned = false)
    {
        return RouteSystem::kernelOrInitJson($data, $type, $pinned);
    }
    /**
     * Forwards to RouteSystem::availablekernels().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed $channel Optional web catalog selection
     * @return void
     */
    public static function availablekernels($channel = null)
    {
        self::$data = RouteSystem::availablekernels($channel);
    }
    /**
     * Forwards to RouteSystem::availableinitrds().
     * Route keeps this public entry point (ADR 0066).
     *
     * @param mixed $channel Optional web catalog selection
     * @return void
     */
    public static function availableinitrds($channel = null)
    {
        self::$data = RouteSystem::availableinitrds($channel);
    }

    /**
     * Forwards to RouteSystem::logfiles().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function logfiles($id)
    {
        self::$data = self::_handle(static function () use ($id) {
            return RouteSystem::logfiles($id);
        });
    }
    /**
     * Forwards to RouteSystem::imagefiles().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function imagefiles($id)
    {
        self::$data = RouteSystem::imagefiles($id);
    }
    /**
     * Forwards to RouteSystem::snapinfiles().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function snapinfiles($id)
    {
        self::$data = RouteSystem::snapinfiles($id);
    }
    /**
     * The five server facts this route publishes, in the order they are
     * returned. Also the exact key list the installer writes into
     * .fogsettings.pub -- keep the two in step.
     *
     * GH-1120 renamed these along with every other .fogsettings key, and the
     * response keys move with them rather than being mapped back. That is a
     * BREAKING change to /api/whoami, taken deliberately on the way to 1.6
     * stable: a shim would have frozen the old spellings into the API for the
     * life of the release, to keep a name like 'osid' that is itself a
     * second encoding of 'osname' and has already changed meaning once.
     *
     * @var array
     */
    const WHOAMI_KEYS = [
        'NET_fog_server_ip',
        'NET_hostname',
        'FOG_os_id',
        'FOG_os_name',
        'FOG_install_type'
    ];

    /**
     * Forwards to RouteSystem::whoami().
     * Route keeps this public entry point (ADR 0066).
     *
     * @return void
     */
    public static function whoami()
    {
        self::$data = RouteSystem::whoami();
    }
}
