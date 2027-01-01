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
use FOG\Auth\CSRF;
use FOG\Auth\Identity;
use FOG\Auth\Redaction;
use FOG\Auth\ScopeMissException;
use FOG\Auth\SiteScope;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Base\FOGController;
use FOG\Base\FOGCore;
use FOG\Base\FOGManagerController;
use FOG\Base\FOGPage;
use FOG\Base\StorageEpoch;
use FOG\Boot\FosTlsPin;
use FOG\Boot\SecureBootState;
use FOG\Boot\UbootTftpSync;
use FOG\Db\ConstraintViolation;
use FOG\Db\DatabaseManager;
use FOG\Db\PDODB;
use FOG\Db\SchemaReconciler;
use FOG\Exception\DeployRefused;
use FOG\Exception\DuplicateKey;
use FOG\Exception\ImageProtected;
use FOG\Exception\MulticastSplitRequired;
use FOG\Exception\WebhookProblem;
use FOG\Items\APIToken;
use FOG\Items\BootPin;
use FOG\Items\Bundle;
use FOG\Items\BundleItem;
use FOG\Items\FileDeleteQueue;
use FOG\Items\Group;
use FOG\Items\HardwareManufacturer;
use FOG\Items\HardwareModel;
use FOG\Items\History;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Inventory;
use FOG\Items\MACAddress;
use FOG\Items\MulticastSession;
use FOG\Items\NodeAddress;
use FOG\Items\PXEMenuOptions;
use FOG\Items\Plugin;
use FOG\Items\RecycleBin;
use FOG\Items\Printer;
use FOG\Items\RegProfile;
use FOG\Items\ScheduledTask;
use FOG\Items\Schema;
use FOG\Items\Setting;
use FOG\Items\Site;
use FOG\Items\Snapin;
use FOG\Items\SnapinJob;
use FOG\Items\SnapinTask;
use FOG\Items\StorageGroup;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskLog;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Items\User;
use FOG\Items\UserTracking;
use FOG\Managers\BootPinManager;
use FOG\Managers\HostManager;
use FOG\Managers\NetworkLeaseManager;
use FOG\Managers\PXEMenuOptionsManager;
use FOG\Managers\SavedFilterManager;
use FOG\Managers\SnapinJobManager;
use FOG\Managers\TaskManager;
use FOG\Managers\UserPrefManager;
use FOG\Net\ContentEndpoint;
use FOG\Net\ContentToken;
use FOG\Net\LeaseImport;
use FOG\Net\Ping;
use FOG\Service\RemotePull;
use FOG\Util\DebugSshKeys;
use FOG\Util\DeployPolicy;
use FOG\Util\FOGCron;
use FOG\Util\ImageGenerations;
use FOG\Util\ImageIntegrity;
use FOG\Util\PasswordPolicy;
use FOG\Util\UploadLimit;
use FOG\Webhook\Endpoints;
use FOG\Webhook\Outbox;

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
     * The api setup is enabled?
     *
     * @var bool
     */
    private static $_enabled = false;
    /**
     * The currently defined token.
     *
     * @var string
     */
    private static $_token = '';
    /**
     * The configured webroot in '/x/' form, e.g. '/fog/'.
     *
     * GH-529: every API route is registered under this, and it used to be the
     * literal '/fog', so at a custom webroot no route matched at all -- the
     * API answered 501 for endpoints that exist.
     *
     * @var string
     */
    private static $_webrootbase = '/fog/';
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
     * The path segment of the versioned REST API (ADR 0050), after the
     * webroot. <webroot>api/v1/host/list is <webroot>host/list.
     */
    const API_V1_SEGMENT = 'api/v1';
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
     * The logical request path, with the webroot and no query: the path
     * after the /api/v1 prefix is removed, or the raw path when the request
     * is not versioned. Computed once in the constructor. Every auth test
     * and setMatches() read this value, so the gate and the dispatch never
     * disagree about what was requested.
     *
     * @var string
     */
    private static $_logicalRequestPath = '/';
    /**
     * Where bandwidth() looks for interfaces. A test points it at a fixture.
     *
     * @var string
     */
    private static $_sysClassNet = '/sys/class/net';
    /**
     * The rate limit bucket id of the Bearer token that authenticated the
     * request: b: and the first 32 hex characters of the token's stored
     * hash. '' for any other credential. Set only by _testBearer(), after the
     * token resolved to a user, so a refused token never makes a bucket.
     *
     * @var string
     */
    private static $_bearerPrincipal = '';
    /**
     * The apiTokens row id of the Bearer token that authenticated the
     * request, or 0 for any other credential. Set only by _testBearer(),
     * beside $_bearerPrincipal. The image transfer grant needs it, so the
     * transfer token names the API token that minted it (ADR 0055, D4). It
     * only records the row id: no auth decision reads it here.
     *
     * @var int
     */
    private static $_bearerTokenID = 0;
    /**
     * The identities this request presents, for the failed sign-in limit.
     * Set once in the constructor by _presentedIdentities(), read by the
     * gate and by every failure count.
     *
     * @var array
     */
    private static $_identities = [];
    /**
     * Is this request for the OAuth token endpoint, on either spelling of the
     * path? Set once in the constructor, before _presentedIdentities() reads
     * it. ADR 0054.
     *
     * @var bool
     */
    private static $_oauthTokenPath = false;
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
     * stores it (_ownerScopeWhere(), _assertReadRowInScope()).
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
     * (_subjectScopeWhere()).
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
    ];
    /**
     * The host id _rowHosts() names for a row it cannot trace to any host: a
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
     * Requested relation-expansion tokens (lowercased) from ?expand=a,b,c.
     *
     * @var array
     */
    public static $expand = [];
    /**
     * True when ?expand=all was requested (expand every known relation).
     *
     * @var bool
     */
    public static $expandAll = false;
    /**
     * Re-entrancy guard so relation expansion stays depth-limited.
     *
     * @var int
     */
    protected static $expandDepth = 0;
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
    protected static $getterDepth = 0;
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
    protected static $nestedClasses = [];
    /**
     * Set while count() is borrowing listem() to reach recordsFiltered. The
     * row query and every per-row formatter are then skipped -- see the note
     * in FOGManagerController::complex(). Refs GH-707.
     *
     * @var bool
     */
    protected static $countOnly = false;
    /**
     * Related objects already resolved while formatting the current grid.
     *
     * Keyed 'class:id'. Emptied at the top of every listem() call so it can
     * never outlive one grid render: the services hold this class for their
     * whole lifetime, and a cache that persisted between calls would keep
     * serving an image or host by its old name until the daemon restarted.
     *
     * @var array
     */
    protected static $relCache = [];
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
    protected static $hostGroupCache = [];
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
    protected static $groupGrantCache = [];
    /**
     * The names of the networks each iPXE menu entry is limited to (#2313),
     * by entry id, for the Networks column of the menu grid. An entry with
     * none has no key. Filled by ONE query in the column's primer, and
     * emptied at the top of every listem() call, as $groupGrantCache is.
     *
     * @var array
     */
    protected static $menuNetworkCache = [];
    /**
     * The class the current API route is serving, recorded so printer() can
     * strip secrets from a payload that does not name its own class.
     *
     * A list payload carries a '_lang' stamp, but a single-entity GET is a
     * flat object with no such marker. Rather than add one -- which would
     * change the documented response shape for every consumer -- the class is
     * kept alongside the payload and read back at the emitter.
     *
     * @var string
     */
    protected static $emitClassname = '';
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
     */
    const EXPAND_MAX_ITEMS = 2500;
    /**
     * The most keys ?sort= may name. More answers 400 validation.invalid.
     */
    const SORT_MAX_KEYS = 5;
    /**
     * The longest cursor, in bytes. The encoder refuses to emit more and the
     * decoder refuses to read more, so the two cannot disagree.
     */
    const CURSOR_MAX_BYTES = 4096;
    /**
     * The route being dispatched, when it is one that takes ?sort= and
     * ?fields=: 'list' or 'indiv'. Null for every other route, so a nested
     * in-process read never picks the request's sort or fields up. Set by
     * captureOwnerScopeRead(), and only honored together with the
     * $ownerScope answer of _takeOwnerScopeRead().
     *
     * @var string|null
     */
    private static $_queryRoute = null;
    /**
     * The ?fields= trim armed for the emitter, or null. Keys: kind
     * ('list' or 'single'), class (lowercased) and keys (friendly names
     * asked for). Consumed by printer().
     *
     * @var array|null
     */
    private static $_emitFields = null;
    /**
     * The /api/v1 data-layer shaping armed for the emitter, or null (ADR 0050
     * section 9). Keys: kind ('list' or 'single'), class (lowercased), table
     * and columns (a list's output key => database column). Only the
     * dispatched list and single GET arm it, and the body after a create or
     * an update; printer() applies it and clears it.
     *
     * @var array|null
     */
    private static $_v1Arm = null;
    /**
     * The class whose listem() the dispatched search, active or pendingmacs
     * route is about to run, or null. listem() takes it once to arm the v1
     * shaping of that read.
     *
     * @var string|null
     */
    private static $_v1Listing = null;
    /**
     * Where the list page the emitter is about to send starts and how long
     * it is, for the v1 `page` block. Written by paginate() and
     * _cursorEnvelope(); read only when $_v1Arm is armed.
     *
     * @var array
     */
    private static $_v1Page = ['start' => null, 'length' => null];
    /**
     * Fields stripped from any host/user object serialized as a related or
     * list item, so decrypted secrets are never exposed outside a direct
     * single-entity GET.
     *
     * @var array
     */
    /**
     * Recursion depth of deletemass(), so the lockout guard runs once per
     * operation rather than once per cascaded table.
     *
     * @var int
     */
    private static $_deleteDepth = 0;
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
    private static $_rethrowDepth = 0;
    /**
     * Nesting depth of getIds() and getNames().
     *
     * Non-zero means ids() or names() serves an internal caller, so it reads
     * neither the filter nor the column from the request body. Only the /ids
     * and /names routes take them from the body. Without this, a body sent
     * to any endpoint steered every such call made while serving it, such
     * as the storage node path and address lists on the status endpoints
     * and the client printer and group listings (GH-2203). A counter for the
     * same re-entry reason as $_rethrowDepth.
     *
     * @var int
     */
    private static $_internalReadDepth = 0;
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
        ],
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
     * Memoized union of the core tiers above and what plugins declare
     * through API_SENSITIVE_FIELDS. Null until first built.
     *
     * @var array|null
     */
    private static $_sensitiveMap = null;
    /**
     * How many API_SENSITIVE_FIELDS listeners $_sensitiveMap was built with.
     *
     * The map is first built at boot, inside getActivePlugins(), before
     * HookManager::load() registers any plugin hook. Kept forever, that
     * first map held the core tiers only, and the API emitted every
     * plugin-declared secret. A different count means a rebuild.
     *
     * @var int|null
     */
    private static $_sensitiveMapListeners = null;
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
        // A site child session and the node that sends it (#2892). Only
        // MulticastSession::childFor() makes one, under the port lock and
        // the UNIQUE(msParentID, msNodeID) key. A caller setting them, over
        // the API or by CSV import, would make a child no boot path claims.
        'multicastsession' => [
            'nodeID',
            'parentID',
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
     * Memoized union of the list above and what plugins declare through
     * API_SERVER_OWNED_FIELDS. Null until first built.
     *
     * @var array|null
     */
    private static $_serverOwnedMap = null;
    /**
     * How many API_SERVER_OWNED_FIELDS listeners $_serverOwnedMap was built
     * with. See $_sensitiveMapListeners.
     *
     * @var int|null
     */
    private static $_serverOwnedMapListeners = null;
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
        'syncpathassociation'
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
     * A class that declares nothing keeps the unmapped fallback: admin-only,
     * with the log line. A core class (a key of
     * Authorization::API_CLASS_ENTITIES) cannot be redeclared. The seam is
     * for a class the plugin adds. An older core never fires the event, so
     * the declaration is ignored there and the class behaves as if it
     * declared nothing.
     *
     * @param string $class The class name (any case).
     *
     * @return array ['adminOnly' => bool, 'readDeleteOnly' => bool]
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
            self::$HookManager->processEvent(
                'API_CLASS_POLICY',
                ['policies' => &$declared]
            );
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
                ];
            }
            self::$_classPolicies = $policies;
        }
        $class = strtolower(trim((string)$class));
        return self::$_classPolicies[$class]
            ?? ['adminOnly' => false, 'readDeleteOnly' => false];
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
     * The version a request path carries and the path without the version.
     *
     * Only <webroot>api/v1 itself, or <webroot>api/v1/..., is versioned.
     * /fog/api/v1x/... and /fog/api/v10/... are not: they are ordinary
     * unversioned paths that no route owns.
     *
     * @param string $path        The request path, with the webroot, no query.
     * @param string $webrootbase The webroot in '/x/' form.
     *
     * @return array [int version, string logical path]. The logical path is
     *               the webroot plus the remainder after api/v1/, or $path
     *               unchanged for an unversioned request.
     */
    private static function _logicalPath($path, $webrootbase)
    {
        $path = (string)$path;
        $prefix = $webrootbase . self::API_V1_SEGMENT;
        if ($path !== $prefix && 0 !== strpos($path, $prefix . '/')) {
            return [0, $path];
        }
        // One slash only: /api/v1//x is /<webroot>/x, which no route owns,
        // exactly as the unversioned //x does not match either.
        $rest = (string)substr($path, strlen($prefix));
        if (0 === strpos($rest, '/')) {
            $rest = substr($rest, 1);
        }

        return [1, $webrootbase . $rest];
    }
    /**
     * The answer while FOG_API_ENABLED is off: a 308 to the management page,
     * and the end of the request. Both switch gates in the constructor give
     * it.
     *
     * @return void
     */
    private static function _redirectApiDisabled()
    {
        header(
            sprintf(
                'Location: %s://%s%smanagement/index.php',
                self::$httpproto,
                self::$httphost,
                self::$_webrootbase
            ),
            true,
            308
        );
        exit;
    }
    /**
     * Initialize element.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        self::$apiRequest = true;
        // ADR 0049 rule 6: every API response names its request, so a 5xx
        // support case starts from an id the admin can grep in the log.
        if (!headers_sent()) {
            header('FOG-Request-Id: ' . Problem::requestId());
        }
        // ADR 0049 rule 5: an uncaught \Throwable on an API request answers
        // a 500 problem document. Without this, a TypeError becomes a PHP
        // fatal whose body depends on display_errors and can carry the
        // file path and the line.
        set_exception_handler(
            function ($e) {
                Problem::logInternal($e, 'uncaught');
                if (headers_sent()) {
                    return;
                }
                // A getX() wrapper on the stack would re-raise inside this
                // handler. Nothing is left to catch it, so answer instead.
                self::$_rethrowDepth = 0;
                try {
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                        Problem::internalBody('server.internal')
                    );
                } catch (\Throwable $second) {
                    // The answer itself failed (the audit write, the hook,
                    // the translation). A handler that throws ends in the
                    // PHP fatal this exists to prevent, so send a fixed
                    // minimal problem straight out, with no audit row.
                    $generic = 'An internal error occurred. Quote the reference in instance to the administrator.';
                    HTTPResponseCodes::breakHead(
                        HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                        json_encode(
                            [
                                'type' => Problem::TYPE_BASE . 'server.internal',
                                'title' => 'Internal error',
                                'status' => HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                                'detail' => $generic,
                                'instance' => Problem::instance(),
                                'code' => 'server.internal',
                                'error' => $generic
                            ]
                        ),
                        Problem::contentType()
                    );
                }
            }
        );
        list(
            self::$_enabled,
            self::$_token,
            $webrootsetting,
            $allowHttp,
            $trustedProxies
        ) = self::getSetting(
            [
                'FOG_API_ENABLED',
                'FOG_API_TOKEN',
                'FOG_WEB_ROOT',
                'FOG_API_ALLOW_HTTP',
                'FOG_API_TRUSTED_PROXIES'
            ]
        );
        /**
         * GH-529: the paths below were written as literal '/fog/...', so at a
         * custom webroot none of them matched. Anchor them to the configured
         * webroot instead, normalized the same way IpxeBootMenu does since the
         * setting turns up with and without either slash.
         *
         * Every mismatch here fails closed -- a wrong or empty setting makes
         * the prefixes stop matching, so an endpoint reverts to requiring
         * auth. There is no value of FOG_WEB_ROOT that opens anything the
         * literal '/fog/' did not already open.
         */
        $webrootbase = trim((string)$webrootsetting, '/');
        $webrootbase = '/' . ($webrootbase === '' ? '' : $webrootbase . '/');
        self::$_webrootbase = $webrootbase;

        /**
         * ADR 0050: <webroot>api/v1/<route> is the versioned spelling of
         * <webroot><route>. The logical path is computed ONCE, here, and
         * every path test below reads it: the API switch, the public routes,
         * the agent certificate gate and the agent-route flag. A test that
         * read the raw path would see /fog/api/v1/system/export as a path no
         * list names, and a test that read the raw path for one check and
         * the logical one for another could let a prefix skip a gate.
         */
        list($apiVersion, $requripath) = self::_logicalPath(
            strtok((string)self::$requesturi, '?'),
            $webrootbase
        );
        self::$_logicalRequestPath = $requripath;
        // ADR 0054: the OAuth token endpoint. An answer from it must never be
        // cached, whatever the status and whichever layer sends it, so the
        // header is set here, before any of them can answer.
        self::$_oauthTokenPath = rtrim($requripath, '/')
            === $webrootbase . 'oauth/token';
        if (self::$_oauthTokenPath) {
            header('Cache-Control: no-store');
            header('Pragma: no-cache');
            // The route exists on /api/v1 only (ADR 0050). The unversioned
            // spelling is a path no route owns. Answered here because the
            // endpoint is the one route that is reachable without a login:
            // an unversioned request would otherwise be asked to sign in
            // first and answer 401 where every other unknown path says 404.
            if (!$apiVersion) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('')
                );
            }
        }
        if ($apiVersion) {
            // Versioned requests get the ADR 0049 status rules and
            // application/problem+json.
            Problem::setStrict(true);
            // The agent channel has its own version (/agent/v1/) and does
            // not nest under the REST one. Answered before any agent or
            // auth logic runs, so the prefix is never a way to reach it.
            if (0 === strpos($requripath, $webrootbase . 'agent/')) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('')
                );
            }
        }
        /**
         * If API is not enabled redirect to home page.
         *
         * Not the agent routes. FOG_API_ENABLED switches off the REST API
         * that people and API tokens use; /agent/v1/ is FOG's client
         * channel, which the setting never governed for the legacy client
         * (service/*.php) either. Caught here, every fog-agent on a server
         * with the API off was sent a 308 to the login page and could never
         * enroll or poll (forum topic 18241). The agent routes keep their
         * own gate below: enroll issues nothing without an approval, and
         * everything else needs a certificate bound to a host.
         *
         * Not a plugin route that declares itself public either. Those are
         * the pages a browser signs in through (OpenID Connect, Kerberos),
         * so the switch must not take the sign-in with it. The exact path
         * only, and not its /api/v1 spelling. A plugin route that needs a
         * login stays behind the switch. The plugins are asked last, so a
         * request with the API on runs none of their code here.
         */
        $isAgentRoute = 0 === strpos(
            $requripath,
            $webrootbase . self::AGENT_ROUTE_SEGMENT
        );
        // The emitter keeps the agent body shape for exactly this test, and
        // not for a path that merely contains the segment (ADR 0049 s3).
        Problem::setAgentRoute($isAgentRoute);
        if (!self::$ajax
            && !self::$_enabled
            && !$isAgentRoute
            && ($apiVersion || !in_array($requripath, self::_publicPluginPaths(), true))
        ) {
            self::_redirectApiDisabled();
        }
        /**
         * DatabaseManager lets a plugin route through while a schema update is
         * pending, so that a sign-in page works (#3547). Only an exact path
         * that the plugin declares public goes on, and not its /api/v1
         * spelling. The database is not ready for the others.
         */
        if (false !== strpos($requripath, self::PLUGIN_ROUTE_PREFIX)
            && !self::schemaIsCurrent()
            && ($apiVersion || !in_array($requripath, self::_publicPluginPaths(), true))
        ) {
            // Not sendResponse(): it replaces the text of a 503.
            HTTPResponseCodes::breakHead(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                json_encode([
                    'status' => 'schema_update_pending',
                    'error' => _('A database update is pending. Try again when it is done.')
                ])
            );
        }
        /**
         * RFC 6749 section 3.2: a token and its secret must not cross the
         * network in clear text. The test reads the connection only, never a
         * credential, and runs before _presentedIdentities(), RateLimit and
         * every credential test below, so a refusal here looks up no token,
         * writes no audit row and counts no failed sign-in. Not the agent
         * routes (their own certificate channel).
         *
         * - v1 oauth/token over plain HTTP: always refused, whatever
         *   FOG_API_ALLOW_HTTP says. The setting is for a Bearer token, not
         *   for the client secret exchange.
         * - any other v1 route over plain HTTP that carries an API
         *   credential (a Bearer token, Basic auth, or a fog-api-token or
         *   fog-user-token header; see _presentsApiCredential()), or a
         *   session cookie (see _presentsSession()): 403
         *   auth.tls_required, unless FOG_API_ALLOW_HTTP is exactly '1'.
         * - an unversioned route over plain HTTP: the same answer as
         *   before, with a Deprecation header and a Link to the docs, sent
         *   here so it is on every response including an error.
         */
        if (!$isAgentRoute
            && !HttpsOnly::requestIsHttps($_SERVER, (string)$trustedProxies)
        ) {
            if ($apiVersion) {
                if (self::$_oauthTokenPath) {
                    OAuthToken::refuseInsecure();
                }
                if ((self::_presentsApiCredential() || self::_presentsSession())
                    && '1' !== (string)$allowHttp
                ) {
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_FORBIDDEN,
                        json_encode(
                            [
                                'error' => _('An API credential is accepted over HTTPS only.'),
                                'code' => 'auth.tls_required'
                            ]
                        )
                    );
                }
            } elseif (!headers_sent()) {
                // Keep a Deprecation header another layer already set: two
                // would be ambiguous. The Link below is still appended.
                $hasDeprecation = false;
                foreach (headers_list() as $line) {
                    if (0 === stripos($line, 'Deprecation:')) {
                        $hasDeprecation = true;
                        break;
                    }
                }
                if (!$hasDeprecation) {
                    header(
                        'Deprecation: @' . self::PLAIN_HTTP_DEPRECATED_SINCE
                    );
                }
                header(
                    sprintf(
                        'Link: <%s>; rel="deprecation"; type="text/html"',
                        self::PLAIN_HTTP_DOCS
                    ),
                    false
                );
            }
        }
        /**
         * Routes reachable without API auth. The wildcard routes below
         * vary in their trailing segment, so they are matched on their
         * parent path via dirname(). The /system endpoints are matched
         * exactly instead: status/info are public (dashboard polling),
         * but privileged siblings like /system/export must NOT be swept
         * in by a shared parent-path match.
         */
        $unauthprefixes = [
            $webrootbase . 'bandwidth'
        ];
        $unauthexact = [
            $webrootbase . 'system/status',
            $webrootbase . 'system/info',
            // system/openapi and swagger.json are not here: they need a
            // login. The document names this server's installed plugins,
            // its build and its address, which fingerprint the server.
            // fog-agent enrollment. The caller has no certificate yet -- that
            // is what it is asking for -- so it cannot authenticate. The
            // handler issues nothing on its own authority: see
            // FOG\Agent\Enrollment for the three approvals.
            $webrootbase . 'agent/v1/enroll'
        ];
        /**
         * A plugin may declare one of its /ext/ routes reachable without API
         * auth -- an IdP redirecting a browser back to a callback carries no
         * token and no session, so the request must be answerable before
         * either exists. Only an exact literal path can be declared this way
         * (see _validatePluginRoute), matching how the /system endpoints are
         * handled rather than the parent-path rule the wildcard routes use.
         *
         * Being unauthenticated here does NOT mean unguarded: the handler
         * still runs behind whatever it checks for itself, and the route
         * carries no permission, so nothing in FOG's data is reachable
         * through it that the plugin did not deliberately expose.
         */
        $unauthexact = array_merge($unauthexact, self::_publicPluginPaths());
        $requribase = dirname($requripath);
        $isunauth = in_array($requribase, $unauthprefixes)
            || in_array(rtrim($requripath, '/'), $unauthexact);
        // ADR 0054 D1: the token endpoint is public, on /api/v1 only. The
        // unversioned spelling was answered 404 above and never reaches here,
        // so this exact match cannot open /fog/oauth/token.
        if (self::$_oauthTokenPath && $apiVersion) {
            $isunauth = true;
        }
        /**
         * Snapshot auth state BEFORE running the token/basic-auth tests.
         * At this point FOGUser is valid only when the request arrived
         * already-authenticated via the browser session cookie (populated
         * by loadglobals). Token/basic-auth API clients arrive invalid and
         * become valid inside the block below, so they are excluded here.
         * That distinction is what lets us enforce CSRF on session-cookie
         * traffic (the CSRF-able surface) without touching headless clients.
         */
        $sessionAuthed = self::$FOGUser->isValid();
        /**
         * fog-agent past enrollment authenticates with the client
         * certificate the web server verified -- never a token, never a
         * session (design 0001 5.2). Decided HERE, before any route
         * matches, so a handler under the prefix cannot be reached
         * without a bound host whatever it forgets to check. Enroll is
         * the one exception and it is in $unauthexact above.
         */
        if (!$isunauth
            && 0 === strpos($requripath, $webrootbase . self::AGENT_ROUTE_SEGMENT)
        ) {
            self::$agentHost = self::_agentPrincipal();
            if (!self::$agentHost) {
                HTTPResponseCodes::breakHead(
                    HTTPResponseCodes::HTTP_UNAUTHORIZED,
                    json_encode([
                        'status' => 'unauthorized',
                        'reason' => self::$agentAuthReason,
                        // Kept so an agent built before the reason existed
                        // reads the same message it always did.
                        'error' => 'client certificate required',
                    ])
                );
            }
            // A bound agent is a machine principal. The site boundary
            // answers "which objects may THIS USER see", and this request
            // has no user by design, so without the declaration every
            // scoped read under the prefix -- the host's own task, its
            // group grants -- answers empty on a server with sites
            // configured (Authorization::_hasNoPrincipal). Declared here,
            // AFTER the certificate bound a host, for the reason
            // service/*.php declare it at the top of the file: it is a
            // positive statement about the entry point, never an
            // inference from a missing user, so a route that lost its 401
            // still would not get it. Every handler under the prefix
            // reads through self::$agentHost and nothing else.
            define('FOG_MACHINE_REQUEST', true);
            // Authenticated by certificate: the token and session tests
            // below are for humans and API tokens and would only 401 it.
            $isunauth = true;
        }
        // The limits that a plugin adds are not there (#3909). Before
        // RateLimit and every credential test, so the fault counts no failed
        // sign-in. A 500, which every route documents for a database fault.
        // LoadGlobals signed nobody in, so a session is refused here too.
        if (self::$pluginsUnread && (!$isunauth || self::$_oauthTokenPath)) {
            Problem::logInternal('The list of plugins could not be read.', 'plugins');
            self::sendResponse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                Problem::internalBody('server.database')
            );
        }
        /**
         * The API switch gate near the top lets an AJAX request through, for
         * the web interface, which reads the API with its browser session.
         * X-Requested-With is set by the client, so with the API off a
         * request with no session must not reach a token or password sign-in
         * through it. A route that needs no sign-in (and a bound agent) tests
         * no credential, so it keeps its answer whatever the request carries,
         * such as Basic auth for a proxy. The token endpoint is such a route
         * but is itself a sign-in, so it is refused whatever the request
         * presents. A request with no credential keeps its answer, which the
         * web interface relies on when a session ends. Refused before
         * RateLimit and every credential test: nothing is looked up or
         * counted.
         */
        if (!self::$_enabled
            && !$sessionAuthed
            && (!$isunauth || self::$_oauthTokenPath)
            && (self::$_oauthTokenPath || self::_presentsApiCredential())
        ) {
            self::_redirectApiDisabled();
        }
        /**
         * Rate limits (see RateLimit). Not for /agent/v1/* (certificate
         * machine traffic at fleet scale) and not for a session cookie (a
         * person in the web interface). A route that needs no sign-in counts
         * against the IP. A route that does first checks the failed sign-ins
         * of this IP AND each identity the request presents, and refuses if
         * ANY of them is at the limit (one script with a stale token behind
         * a proxy must not lock out every other caller of that address, and
         * a password guess must not escape its account's bucket by
         * carrying a fresh token), BEFORE any credential is tested. The
         * identities are computed once here and read by every failure
         * count below. Both can only answer 429: they never skip a
         * credential test below.
         */
        self::$_identities = self::_presentedIdentities();
        if (!$sessionAuthed && !$isAgentRoute) {
            if ($isunauth) {
                RateLimit::countAnonymous(User::requestAddress());
            } else {
                RateLimit::refuseBlockedSource(
                    User::requestAddress(),
                    array_values(self::$_identities)
                );
            }
        }
        if (!$sessionAuthed
            && !$isunauth
        ) {
            /**
             * A Bearer token authenticates on its own -- see _testBearer for
             * why it does not additionally need the server-wide token. The
             * legacy schemes apply only when no Bearer credential is offered,
             * so every existing client is unaffected.
             */
            if (!self::_testBearer()) {
                /**
                 * Test our token.
                 */
                self::_testToken();
                /**
                 * Test our authentication.
                 */
                self::_testAuth();
            }
            /**
             * Role network restriction (#2107) for token and basic-auth
             * clients, which have no session and so never reach the check
             * in User::_isLoggedIn(). By here one of the three tests above
             * has bound the acting user or ended the request. REMOTE_ADDR
             * only; see User::requestAddress().
             */
            if (self::$FOGUser->isValid()
                && !self::$FOGUser->networkAllows(User::requestAddress())
            ) {
                Audit::record(
                    [
                        'type' => Audit::API_DENIED,
                        'outcome' => Audit::DENIED,
                        'subjectType' => 'user',
                        'subjectID' => (int)self::$FOGUser->get('id'),
                        'subjectLabel' => (string)self::$FOGUser->get('name'),
                        'createdBy' => (string)self::$FOGUser->get('name'),
                        'authSource' => 'network',
                        'renderable' => 1
                    ]
                );
                self::sendResponse(
                    HTTPResponseCodes::HTTP_FORBIDDEN,
                    json_encode(
                        [
                            'error' => self::$FOGUser->networkRefusalText(
                                _('Your role does not allow API access from this network.')
                            ),
                            'code' => 'auth.network_denied'
                        ]
                    )
                );
            }
            // The caller is signed in: one request on its own bucket. A
            // Bearer token has its own bucket; a user has one for the legacy
            // headers and basic auth.
            if (self::$FOGUser->isValid()) {
                RateLimit::countPrincipal(
                    '' !== self::$_bearerPrincipal
                        ? self::$_bearerPrincipal
                        : 'u:' . (int)self::$FOGUser->get('id')
                );
            }
        }
        /**
         * A valid session cookie authenticates API calls with no token,
         * so state-changing routes reached that way are CSRF-able. The web
         * UI already sends X-CSRF-Token on every same-origin request
         * (bootstrap-csrf.js); headless clients use a token instead of a
         * session cookie and are exempt via $sessionAuthed above.
         */
        if ($sessionAuthed) {
            CSRF::requireForStateChanging();
        }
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
     * The configured webroot, normalized with a leading and trailing slash.
     *
     * Exposed so OpenAPI can build servers[].url from the same value the
     * router anchors its paths to, rather than reconstructing it from the
     * setting and risking the two disagreeing (GH-529).
     *
     * @return string
     */
    public static function webrootbase()
    {
        return self::$_webrootbase;
    }
    /**
     * Just ensures the where items are consistent for later use
     *
     * A STRING argument is request-supplied (the `[*:whereItems]` URL
     * segment), so its values get the caller-facing wildcard convenience --
     * see expandSearchWildcards(). An ARRAY argument came from PHP code and
     * is left exactly as passed, so a value is matched literally.
     *
     * A STRING argument is also the only way an arbitrary filter key can
     * reach _buildSql: parse_str() takes whatever the URL segment spells.
     * Pass $class to have those keys checked against the class before they
     * get that far, so a caller is told its filter key is wrong instead of
     * silently receiving a match-nothing result. The JSON search body needs
     * no such check -- getsearchbody() already intersects with the class's
     * own fields. Internal callers pass arrays and are not validated here;
     * a bad key from PHP code is a programming error, handled in _buildSql.
     *
     * A caller may also send the same string as `?filter=`, which is the
     * only form a generated client can use. OpenAPI cannot mark a PATH
     * parameter optional, so documenting the trailing segment would mean a
     * second path per operation per class -- 204 of them -- and every
     * generator would emit a separate operation for each. A query parameter
     * documents as one optional argument on the operation that already
     * exists. The segment keeps working and still wins when both are sent;
     * nothing that relied on it changes. Encoding: both forms take the same
     * bytes. Encode a value that holds & = % or +, then encode the whole
     * string. PHP decodes `?filter=` once; the raw path segment is decoded
     * once in handleWhereItems() to match.
     *
     * @param string|array $whereItems The test item.
     * @param string       $class      Class to validate request keys against.
     * @return array $whereItems The normalized structure
     */
    /**
     * ?filter= belonging to the route currently being dispatched.
     *
     * Null except between runMatches() capturing it and the route handler
     * consuming it. See handleWhereItems() for why it is not simply read
     * from the query string at the point of use.
     *
     * @var string|null
     */
    private static $_requestFilter = null;
    /**
     * Records the dispatched route's ?filter=, if it takes one.
     *
     * Named routes only, so a filter cannot be smuggled into a route that
     * does not advertise one -- search in particular, which builds its own
     * where clause and would otherwise be overridable from the request.
     *
     * @param string $routeName The matched route's name.
     *
     * @return void
     */
    public static function captureRequestFilter($routeName)
    {
        self::$_requestFilter = null;
        if (!in_array($routeName, ['list', 'count', 'names', 'ids'], true)) {
            return;
        }
        $filter = self::queryParam('filter');
        if (null !== $filter && '' !== $filter) {
            self::$_requestFilter = $filter;
        }
    }
    /**
     * Returns the captured filter and clears it.
     *
     * @return string|null
     */
    public static function takeRequestFilter()
    {
        $filter = self::$_requestFilter;
        self::$_requestFilter = null;
        return $filter;
    }
    /**
     * The class of the REST read route being dispatched, or null (#2719).
     *
     * Set by the dispatcher for the list, count, names, ids, active, search
     * and single-row GET routes, and consumed once by the first handler that reads that
     * class. It turns on the parts that only the route's own read has: ?sort=,
     * ?fields=, the cursor, the v1 shape and the narrowing of related rows.
     * The row-owner boundary (_ownerScopeWhere()) is wider: _ownerScopeOn()
     * applies it to each read a signed-in person makes, unless the code opts
     * out by name. A group's member check and the bundle lock's grantor count
     * opt out, or the check that counts rows outside the caller's sites would
     * never find one. _assertTargetVisible() applies the same
     * boundary to the row that a write names, and _joinRows() to the rows of a
     * bulk update.
     *
     * @var string|null
     */
    private static $_ownerScopeClass = null;
    /**
     * Nesting depth of the reads that opted out of the row-owner boundary:
     * the every*() reads and the get*() wrappers.
     *
     * @var int
     */
    private static $_everyOwnerDepth = 0;
    /**
     * True while the dispatched REST read of listem() or indiv(), or the web
     * UI's group grid read (listemGrid()), builds its payload (#2725).
     *
     * listem() and indiv() set it from the same capture as the row-owner
     * boundary, so only the route's own read narrows what it reports about
     * related rows; listemGrid() sets it for the one grid read. It
     * narrows two things: the ids expandRelations() adds, and the group
     * list's `members` count. It narrows nothing else. In-process checks
     * such as Group::hasMembersOutsideScope() and targetHostIDs() read
     * get('hosts'), which is never narrowed. (Group::getHostCount() is
     * narrowed for a bounded caller through count() and listem(), with or
     * without this flag, and no site check uses it.)
     *
     * Only listem(), indiv(), listemGrid() and _answerWritten() set it,
     * because only they build a payload with related rows. The other two
     * _takeOwnerScopeRead() callers, ids() and names(), return flat lists of the class's own ids and names and
     * have no relation or count to narrow. The row-owner boundary they
     * apply is separate.
     *
     * @var bool
     */
    private static $_narrowRead = false;
    /**
     * Records the class of a REST read route about to run (#2719).
     *
     * @param string $routeName The matched route's name.
     * @param string $class     The class the path names.
     *
     * @return void
     */
    public static function captureOwnerScopeRead($routeName, $class)
    {
        self::$_ownerScopeClass = null;
        self::$_queryRoute = in_array($routeName, ['list', 'indiv'], true)
            ? $routeName
            : null;
        self::$_emitFields = null;
        self::$_v1Arm = null;
        self::$_v1Page = ['start' => null, 'length' => null];
        // The other list-envelope routes also get the v1 shape, but not
        // sort, fields or cursor (ADR 0050 section 9). pendingmacs lists
        // macaddressassociation, whatever class the path names.
        self::$_v1Listing = in_array(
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
            self::$_ownerScopeClass = strtolower((string)$class);
        }
    }
    /**
     * Whether this read is the dispatched REST read of $classname, once.
     *
     * @param string $classname The lowercased class name.
     *
     * @return bool
     */
    private static function _takeOwnerScopeRead($classname)
    {
        // getIds()/getNames() are in-process reads, never the route's own.
        if (0 !== self::$_internalReadDepth
            || null === self::$_ownerScopeClass
            || strtolower((string)$classname) !== self::$_ownerScopeClass
        ) {
            return false;
        }
        self::$_ownerScopeClass = null;
        return true;
    }
    /**
     * Whether a list read shows only the rows of the caller's sites (#3414).
     *
     * Yes for the dispatched REST read, and for each other read a signed-in
     * person makes: a page list, a total, a report. No for code that opted
     * out by name (every*(), getList(), getIds(), getNames(), getCount()),
     * for a machine request (a daemon, FOS, iPXE, the client, the agent) and
     * for a process with no signed-in user (the installer, a script).
     *
     * @param bool $ownerScope What _takeOwnerScopeRead() answered.
     *
     * @return bool
     */
    private static function _ownerScopeOn($ownerScope = false)
    {
        return $ownerScope
            || (0 === self::$_everyOwnerDepth
                && !defined('FOG_MACHINE_REQUEST')
                && self::_actingUserID() > 0);
    }
    /**
     * Runs a read that must see the rows of every owner.
     *
     * @param callable $read The read.
     *
     * @return mixed What the read returns.
     */
    private static function _everyOwner(callable $read)
    {
        self::$_everyOwnerDepth++;
        try {
            return $read();
        } finally {
            self::$_everyOwnerDepth--;
        }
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
        $classname = strtolower((string)$class);
        $classVars = self::_classVars($classname);
        $table = $table ?? $classVars['databaseTable'];
        return self::_andWhere(
            Authorization::scopedObjectWhere(
                $classname,
                sprintf('`%s`.`%s`', $table, $classVars['databaseFields']['id'])
            ),
            self::_ownerScopeOn()
                ? self::_ownerScopeWhere($classname, $classVars, $table, $write)
                : null
        );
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
        $where = self::visibleWhere($class, null, true);
        $rows = self::_positiveIds(array_filter($ids, 'is_scalar'));
        $visible = true;
        if (null !== $where || null !== Authorization::scopedObjectWhere('host', '0')) {
            $whole = array_filter(
                $ids,
                static function ($id) {
                    return self::_isWholeId($id);
                }
            );
            $visible = count($whole) === count($ids)
                && self::_rowsMatch($class, $rows, $where);
        }
        if ($visible) {
            $node = SiteScope::isScopedNode($class) ? $class : 'host';
            $objects = $node === $class ? $rows : self::rowHostIDs($class, $rows);
            foreach ($objects as $id) {
                if (!Authorization::objectInScope($node, $id)) {
                    $visible = false;
                    break;
                }
            }
        }
        if (!$visible) {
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
     * Whether each id is a row of the class that meets the fragment. A failed
     * read answers no.
     *
     * @param string      $class The class of the rows.
     * @param int[]       $ids   The row ids, each once.
     * @param string|null $where The fragment, or null for none.
     *
     * @return bool
     */
    private static function _rowsMatch($class, array $ids, $where)
    {
        if (count($ids) < 1) {
            return false;
        }
        $classVars = self::_classVars($class);
        $res = self::$DB->query(
            sprintf(
                'SELECT COUNT(*) AS `cnt` FROM `%1$s` WHERE `%1$s`.`%2$s` IN (%3$s)%4$s',
                $classVars['databaseTable'],
                $classVars['databaseFields']['id'],
                implode(',', $ids),
                null === $where ? '' : ' AND (' . $where . ')'
            )
        );
        if (false !== $res->error) {
            return false;
        }
        $row = $res->fetch(\PDO::FETCH_ASSOC)->get();
        return is_array($row) && count($ids) === (int)($row['cnt'] ?? 0);
    }
    /**
     * Starts the narrowing of the related rows a dispatched read reports
     * (#2725).
     *
     * It returns false when the flag is already on, so a nested read never
     * clears the outer read's flag.
     *
     * @param bool $ownerScope What _takeOwnerScopeRead() answered.
     *
     * @return bool true when this call set it, so the caller clears it
     */
    private static function _beginNarrowRead($ownerScope)
    {
        if (!$ownerScope || self::$_narrowRead) {
            return false;
        }
        self::$_narrowRead = true;
        return true;
    }
    /**
     * The related ids a dispatched read may report, or the input (#2725).
     *
     * A relation to a site-scoped node (host, group, user, user group,
     * task) keeps only the ids in the caller's scope. A relation to any
     * other node, an in-process read other than listemGrid()'s and
     * _answerWritten()'s, a '*' holder and an install with no sites are unchanged.
     *
     * @param string $node The related node's class.
     * @param array  $ids  The related ids.
     *
     * @return array
     */
    private static function _narrowRelatedIDs($node, array $ids)
    {
        if (!self::$_narrowRead || !SiteScope::isScopedNode($node)) {
            return $ids;
        }
        return self::_visibleMembers($node, $ids);
    }
    /**
     * The web UI grid's list read: listem(), with a group's `members` count
     * narrowed to the caller's hosts (#2725).
     *
     * The grid reads in-process, so no REST capture is behind it. For the
     * group class this sets the narrowing flag around that one read. Any
     * other class is a plain listem(). A '*' holder and an install with no
     * sites are unchanged.
     *
     * @param string $class      The class to list.
     * @param mixed  $whereItems Any special things to search for.
     *
     * @return void
     */
    public static function listemGrid($class, $whereItems = false)
    {
        $set = self::_beginNarrowRead(
            'group' === strtolower((string)$class)
        );
        try {
            self::listem($class, $whereItems);
        } finally {
            if ($set) {
                self::$_narrowRead = false;
            }
        }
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
     * @param array $data The list payload from complex().
     *
     * @return array
     */
    private static function _narrowGroupListCounts($data)
    {
        if (!self::$_narrowRead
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
     * The site boundary on a row's stored owner, as SQL, or null (#2719).
     *
     * A row that names a host, group, user, user group or task (by the
     * same field map the write checks use, REFERENCE_SCOPE_FIELDS and
     * _referenceNode()) is visible only when that object is in the caller's
     * scope. A row whose host is one hop away (HOST_HOP_FIELDS) is judged by
     * its job's or task's host. A class that is itself a site-scoped node
     * already carries its own boundary and is left alone. An unset
     * reference (NULL or 0) names nothing and does not hide the row. A
     * group scheduled task keeps its group's id in hostID, so that column
     * is judged by the row's isGroupTask flag. When a row stores a host, the
     * host decides, and its task counts only when the host is unset: a task
     * can go while its host stays. A row of the acting person is theirs: only
     * a stored host can hide it, because a person who reaches a site through
     * a role or a user group is in no site's user list. Both are rules for
     * reads. A write is judged by every reference.
     *
     * A multicast session has its own rule (#3535), and so has an agent
     * request (_enrollmentScopeWhere()). An audit or a history row follows its
     * subject (_subjectScopeWhere()).
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with. Always
     *                          qualified: a hop subquery would otherwise
     *                          bind a bare column to its own table.
     * @param bool   $write     True for the rows a write changes.
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    private static function _ownerScopeWhere($classname, $classVars, $table, $write = false)
    {
        if (SiteScope::isScopedNode($classname)) {
            return null;
        }
        if ('multicastsession' === $classname) {
            return MulticastSession::scopeWhere();
        }
        if (in_array($classname, self::SUBJECT_ROW_CLASSES, true)) {
            return self::_subjectScopeWhere($classname, $classVars, $table);
        }
        if ('agentenrollment' === $classname) {
            return self::_enrollmentScopeWhere($classVars, $table);
        }
        $fields = (array)($classVars['databaseFields'] ?? []);
        $col = function ($column) use ($table) {
            return sprintf('`%s`.`%s`', $table, $column);
        };
        // NULL or 0 names nothing; otherwise the scope decides.
        $ref = function ($node, $expr) {
            $where = Authorization::scopedObjectWhere($node, $expr);
            if (null === $where) {
                return null;
            }
            return sprintf('(%1$s IS NULL OR %1$s = 0 OR %2$s)', $expr, $where);
        };
        $parts = [];
        $others = [];
        $own = null;
        foreach ($fields as $key => $column) {
            if ('scheduledtask' === $classname && 'hostID' === $key) {
                $flag = $col($fields['isGroupTask'] ?? 'stIsGroup');
                $asGroup = $ref('group', $col($column));
                $asHost = $ref('host', $col($column));
                if (null !== $asGroup || null !== $asHost) {
                    $parts[] = sprintf(
                        '((%1$s = 1 AND %2$s) OR (%1$s <> 1 AND %3$s))',
                        $flag,
                        $asGroup ?? '1=1',
                        $asHost ?? '1=1'
                    );
                }
                continue;
            }
            $node = self::_referenceNode($classname, $key, (object)[]);
            // An image does not own the row.
            if (null === $node || 'image' === $node) {
                continue;
            }
            $part = $ref($node, $col($column));
            if (null === $part) {
                continue;
            }
            if ('host' === $node) {
                $parts[] = $part;
                continue;
            }
            if ('task' === $node && isset($fields['hostID']) && !$write) {
                $part = sprintf('(%s > 0 OR %s)', $col($fields['hostID']), $part);
            }
            if ('user' === $node && !$write) {
                $own = sprintf('%s = %d', $col($column), self::_actingUserID());
            }
            $others[] = $part;
        }
        if (null !== $own) {
            $others = [sprintf('(%s OR (%s))', $own, implode(' AND ', $others))];
        }
        $parts = array_merge($parts, $others);
        $hop = self::HOST_HOP_FIELDS[$classname] ?? null;
        if (null !== $hop && isset($fields[$hop[0]])) {
            $owner = self::_classVars($hop[1]);
            $part = $ref(
                'host',
                sprintf(
                    '(SELECT `%s` FROM `%s` WHERE `%s` = %s)',
                    $owner['databaseFields']['hostID'],
                    $owner['databaseTable'],
                    $owner['databaseFields']['id'],
                    $col($fields[$hop[0]])
                )
            );
            if (null !== $part) {
                $parts[] = $part;
            }
        }
        return count($parts) ? implode(' AND ', $parts) : null;
    }
    /**
     * The longest identity text of an agent's request that is read in full.
     *
     * The text of a real agent is far shorter. The column takes 64 KB.
     */
    const ENROLLMENT_TEXT = 16384;
    /**
     * The most values, and the most levels, of an identity that the Pending
     * Agents list shows in full. A real agent sends far fewer.
     */
    const ENROLLMENT_VALUES = 512;
    const ENROLLMENT_DEPTH = 8;
    /**
     * About how many bytes of memory all identities in one list may use
     * before the rest are cut. 10000 usual ones fit. The cut ones may use as
     * much again before the rest of them lose their MACs.
     */
    const ENROLLMENT_LIST = 33554432;
    /**
     * The site rule of an agent's request for a certificate (#4519).
     *
     * The host of a request decides. A request with no host names machines
     * only by the MACs the agent sent, so it is of the caller's sites when a
     * host there holds one of them and no host outside does.
     *
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with.
     *
     * @return string|null The fragment in parentheses, or null for no limit.
     */
    private static function _enrollmentScopeWhere($classVars, $table)
    {
        $fields = $classVars['databaseFields'];
        $host = sprintf('`%s`.`%s`', $table, $fields['hostID']);
        $where = Authorization::scopedObjectWhere('host', $host);
        if (null === $where) {
            return null;
        }
        $ids = self::_ownUnboundEnrollments($classVars);
        return sprintf(
            '((%1$s > 0 AND %2$s) OR ((%1$s IS NULL OR %1$s = 0) AND %3$s))',
            $host,
            $where,
            count($ids) > 0
                ? sprintf('`%s`.`%s` IN (%s)', $table, $fields['id'], implode(',', $ids))
                : '1=0'
        );
    }
    /**
     * The requests with no host that are of the limited caller's sites.
     *
     * The MACs are inside the identity JSON, which the oldest supported
     * MariaDB cannot join to a table. So the rows are read in blocks, with one
     * query for the owners of all MACs of a block. A MAC counts for its host
     * also while it waits for approval. A read that fails answers no request.
     *
     * Anyone can send a request to the enroll route, so a large one is of no
     * site: a text over ENROLLMENT_TEXT, or more MACs than enrollment takes.
     * Only the ids are kept from one block to the next.
     *
     * @param array $classVars The class's field definitions.
     *
     * @return int[] The request ids.
     */
    private static function _ownUnboundEnrollments($classVars)
    {
        $fields = $classVars['databaseFields'];
        $owner = self::_classVars('macaddressassociation');
        $column = $owner['databaseFields']['hostID'];
        $own = Authorization::scopedObjectWhere(
            'host',
            sprintf('`%s`.`%s`', $owner['databaseTable'], $column)
        );
        $block = 250;
        $last = 0;
        $ids = [];
        do {
            $rows = self::_rowsOrNull(
                sprintf(
                    'SELECT `%1$s` AS `id`, `%2$s` AS `identity` FROM `%3$s`'
                    . ' WHERE (`%4$s` IS NULL OR `%4$s` = 0) AND `%1$s` > %5$d'
                    . ' AND LENGTH(`%2$s`) <= %7$d'
                    . ' ORDER BY `%1$s` LIMIT %6$d',
                    $fields['id'],
                    $fields['identity'],
                    $classVars['databaseTable'],
                    $fields['hostID'],
                    $last,
                    $block,
                    self::ENROLLMENT_TEXT
                )
            );
            if (null === $rows) {
                return [];
            }
            // Request id => [MAC => null], and the MACs of the whole block.
            $requests = [];
            $macs = [];
            foreach ($rows as $row) {
                $last = (int)$row['id'];
                $identity = json_decode((string)$row['identity'], true);
                foreach (\FOG\Agent\MachineIdentity::sentMacs($identity['macs'] ?? []) ?? [] as $mac) {
                    $mac = \FOG\Agent\MachineIdentity::normalMac($mac);
                    if (null !== $mac) {
                        $requests[$last][$mac] = $macs[$mac] = null;
                    }
                }
            }
            if (count($macs) > 0) {
                $owners = self::_rowsOrNull(
                    sprintf(
                        'SELECT `%1$s` AS `mac`, (%2$s) AS `own` FROM `%3$s`'
                        . " WHERE `%4\$s` > 0 AND `%1\$s` IN ('%5\$s')",
                        $owner['databaseFields']['mac'],
                        $own ?? '1=0',
                        $owner['databaseTable'],
                        $column,
                        implode("','", array_keys($macs))
                    )
                );
                if (null === $owners) {
                    return [];
                }
                // MAC => whether its host is of the caller's sites.
                $held = [];
                foreach ($owners as $row) {
                    $held[strtolower($row['mac'])] = (bool)$row['own'];
                }
                foreach ($requests as $id => $sent) {
                    $hosts = array_intersect_key($held, $sent);
                    if (count($hosts) > 0 && !in_array(false, $hosts, true)) {
                        $ids[] = $id;
                    }
                }
            }
        } while (count($rows) === $block);
        return $ids;
    }
    /**
     * The site rule of an audit row, an audit change and a history row: each
     * follows its subject (#3414).
     *
     * A subject class that has an owner is judged by the rule of that class,
     * so the row is hidden when the subject is gone and its owner is unknown.
     * A class with no owner stays visible. A row that names no subject, such
     * as the header of a bulk action, or a subject that is deleted, is shown
     * to the person who made it. The user name decides: these tables store no
     * user id. A change also needs its audit row to be visible.
     *
     * NetworkAuditRows stores a DHCP reservation as a setting, so an audit row
     * of a netreservation.* event is judged as a reservation.
     *
     * @param string $classname One of SUBJECT_ROW_CLASSES.
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with.
     *
     * @return string|null The fragment in parentheses, or null for no limit.
     */
    private static function _subjectScopeWhere($classname, $classVars, $table)
    {
        // Nothing limits this person, so no class has a rule.
        if (Authorization::isUnrestricted()
            || (null === MulticastSession::limitedSites() && !MulticastSession::pluginLimitsHosts())
        ) {
            return null;
        }
        $fields = $classVars['databaseFields'];
        $type = sprintf('`%s`.`%s`', $table, $fields['subjectType']);
        $id = sprintf('`%s`.`%s`', $table, $fields['subjectID']);
        $audit = self::_classVars('auditlog');
        $change = 'auditchange' === $classname;
        $header = sprintf(
            '`%s`.`%s` = `%s`.`%s`',
            $audit['databaseTable'],
            $audit['databaseFields']['id'],
            $table,
            $fields['auditID'] ?? ''
        );
        // A field of the audit row; a change reads it from its header.
        $entry = static function ($field) use ($audit, $change, $header, $table) {
            $column = $audit['databaseFields'][$field];
            return $change
                ? sprintf('(SELECT `%s` FROM `%s` WHERE %s)', $column, $audit['databaseTable'], $header)
                : sprintf('`%s`.`%s`', $table, $column);
        };
        if ('history' !== $classname) {
            $type = sprintf(
                "(CASE WHEN %1\$s = 'setting' AND LEFT(%2\$s, 15) = 'netreservation.'"
                . " THEN 'networkreservation' ELSE %1\$s END)",
                $type,
                $entry('type')
            );
        }
        // A plugin adds its classes here, as it does for the API.
        $classes = self::$validClasses;
        self::$HookManager->processEvent(
            'API_VALID_CLASSES',
            ['validClasses' => &$classes]
        );
        $classes = array_unique(
            array_map('strtolower', array_merge($classes, SiteScope::OWNED_CLASSES))
        );
        $known = ["''"];
        $rules = [];
        $gone = [sprintf("%1\$s IS NULL OR %1\$s = '' OR %2\$s IS NULL OR %2\$s = 0", $type, $id)];
        foreach (array_diff($classes, self::SUBJECT_ROW_CLASSES) as $class) {
            if (!preg_match('/^\w+$/D', $class) || !class_exists(self::qualify($class))) {
                continue;
            }
            $vars = self::_classVars($class);
            $from = $vars['databaseTable'];
            $key = sprintf('`%s`.`%s`', $from, $vars['databaseFields']['id'] ?? 'id');
            if (SiteScope::isScopedNode($class)) {
                $rule = Authorization::scopedObjectWhere($class, $id);
                if (null !== $rule && 'user' === $class) {
                    // A person is in no site's user list when they reach the
                    // site through a role or a user group.
                    $rule = sprintf('(%s OR %s = %d)', $rule, $id, self::_actingUserID());
                }
            } else {
                $rule = self::_andWhere(
                    Authorization::scopedObjectWhere($class, $key),
                    self::_ownerScopeWhere($class, $vars, $from)
                );
                if (null !== $rule) {
                    $rule = sprintf('%s IN (SELECT %s FROM `%s` WHERE %s)', $id, $key, $from, $rule);
                }
            }
            if (null !== $rule) {
                $known[] = "'" . $class . "'";
                $rules[] = sprintf("(%s = '%s' AND (%s))", $type, $class, $rule);
                $gone[] = sprintf(
                    "(%s = '%s' AND NOT EXISTS (SELECT 1 FROM `%s` WHERE %s = %s))",
                    $type,
                    $class,
                    $from,
                    $key,
                    $id
                );
            }
        }
        if (count($rules) < 1) {
            return null;
        }
        $actor = 'history' === $classname
            ? sprintf('`%s`.`%s`', $table, $fields['createdBy'])
            : $entry('createdBy');
        array_unshift($rules, sprintf('%s NOT IN (%s)', $type, implode(', ', $known)));
        $rules[] = sprintf(
            '(%s = (SELECT `uName` FROM `users` WHERE `uId` = %d) AND (%s))',
            $actor,
            self::_actingUserID(),
            implode(' OR ', $gone)
        );
        $where = '(' . implode(' OR ', $rules) . ')';
        if ($change) {
            $where = sprintf(
                '(%s AND EXISTS (SELECT 1 FROM `%s` WHERE %s AND %s))',
                $where,
                $audit['databaseTable'],
                $header,
                self::_subjectScopeWhere('auditlog', $audit, $audit['databaseTable'])
            );
        }
        return $where;
    }
    /**
     * The id of the acting person, or -1 when there is none, which no row
     * holds.
     *
     * @return int
     */
    private static function _actingUserID()
    {
        return self::$FOGUser instanceof User && self::$FOGUser->isValid()
            ? (int)self::$FOGUser->get('id')
            : -1;
    }
    /**
     * Joins two optional WHERE fragments with AND; null means none.
     *
     * @param mixed       $first  A fragment, or null. listem() passes what
     *                            _buildSql() answers with $retWhere set.
     * @param string|null $second A fragment, or null.
     *
     * @return string|null
     */
    private static function _andWhere($first, $second)
    {
        if (null === $first || '' === $first) {
            return $second;
        }
        if (null === $second || '' === $second) {
            return $first;
        }
        return sprintf('(%s) AND (%s)', $first, $second);
    }
    /**
     * Answers a single-row read or write of a row whose stored owner is
     * outside the caller's scope with 404 (#2719).
     *
     * The single-row form of _ownerScopeWhere(): the same fields, the same
     * hop, the same rule for a group scheduled task, and for a read the same
     * rules for the task of a row that stores a host and for a row of the
     * acting person. The same body _requireFound() sends for a missing row, so
     * a hidden row is not confirmed to exist. An unset reference names nothing.
     * A class that is itself a site-scoped node is already judged by the
     * dispatcher and is left alone.
     *
     * @param object $class     The loaded row.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param bool   $write     True for a row a write changes.
     *
     * @return void
     */
    private static function _assertReadRowInScope($class, $classname, $classVars, $write = false)
    {
        // A setting belongs to the server, not to the object it names.
        if (SiteScope::isScopedNode($classname) || 'setting' === $classname) {
            return;
        }
        // These rules are SQL only, so the row is matched with the list's own.
        if (in_array($classname, ['multicastsession', 'agentenrollment'], true)
            || in_array($classname, self::SUBJECT_ROW_CLASSES, true)
        ) {
            $where = self::_ownerScopeWhere(
                $classname,
                $classVars,
                $classVars['databaseTable'],
                $write
            );
            if (null !== $where
                && !self::_rowsMatch($classname, self::_positiveIds([$class->get('id')]), $where)
            ) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound(Problem::entity())
                );
            }
            return;
        }
        $owners = [];
        $fields = (array)$classVars['databaseFields'];
        foreach (array_keys($fields) as $key) {
            $node = self::_referenceNode($classname, $key, (object)[], $class);
            // An image does not own the row.
            if (null !== $node && 'image' !== $node) {
                $owners[$node][] = $class->get($key);
            }
        }
        if (!$write && isset($fields['hostID']) && (int)$class->get('hostID') > 0) {
            unset($owners['task']);
        }
        if (!$write && self::_actingUserID() === (int)($owners['user'][0] ?? 0)) {
            $owners = array_intersect_key($owners, ['host' => 1]);
        }
        $hop = self::HOST_HOP_FIELDS[$classname][0] ?? null;
        if (null !== $hop) {
            foreach (self::_hopHostIDs($classname, [$class->get($hop)]) as $id) {
                $owners['host'][] = $id;
            }
        }
        foreach ($owners as $node => $ids) {
            foreach (self::_positiveIds($ids) as $id) {
                if (!Authorization::objectInScope($node, $id)) {
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        Problem::notFound(Problem::entity())
                    );
                }
            }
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
        $classname = strtolower($class);
        self::_assertReadRowInScope(
            self::_newEntity($classname, $id),
            $classname,
            self::_classVars($classname),
            true
        );
    }
    /**
     * Reads the object a write answers. The related rows are the ones a GET
     * shows the caller (#3427).
     *
     * @param string $classname The lowercased class name.
     * @param int    $id        The id of the object.
     *
     * @return void
     */
    private static function _answerWritten($classname, $id)
    {
        $set = self::_beginNarrowRead(true);
        try {
            self::indiv($classname, $id);
        } finally {
            if ($set) {
                self::$_narrowRead = false;
            }
        }
    }
    /**
     * Normalizes a filter and checks its keys against the class.
     *
     * Takes the request's captured ?filter= when the caller passed none, parses
     * a string filter, and refuses unknown keys, secret fields and bad
     * operators with a 400.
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
     *
     * @return mixed The normalized filter.
     */
    public static function handleWhereItems($whereItems, $class = null, $resolved = false)
    {
        // $resolved: the caller has already taken and validated the request's
        // filter, and this is a second pass over what it produced (_buildSql()
        // does that). Such a pass must never take the captured ?filter= --
        // it has no class to check the keys against.
        // ?filter= from the dispatched route, consumed once. Only when
        // there is NO filter already -- false from listem()'s default, or an
        // empty array from names()/ids(); a NON-EMPTY array is a filter built
        // in PHP and must never be replaceable from the request, because
        // search() hands its matched ids down this way.
        //
        // Consumed rather than read, and captured in runMatches() rather than
        // read from the query string here, because this helper is shared by
        // the routes and by a great deal of internal code that legitimately
        // passes no filter at all. Reading the request directly made every
        // one of those calls pick the caller's filter up -- including
        // getActivePlugins(), which lists `hookevent` during LoadGlobals
        // before any route has been dispatched, so ?filter=hostID=1 turned
        // the whole API into a 500 at boot. Taking it once means the
        // dispatched handler gets it and every nested call sees null.
        $fromQuery = false;
        if (!$resolved
            && (false === $whereItems || (is_array($whereItems) && count($whereItems) < 1))
        ) {
            $filter = self::takeRequestFilter();
            if (null !== $filter && '' !== $filter) {
                $whereItems = $filter;
                $fromQuery = true;
            }
        }
        if (is_string($whereItems)) {
            // A ?filter= value was already HTTP-decoded once when PHP read the
            // query string, so a second urldecode() would turn an encoded %XX,
            // & or = in a value into syntax. The trailing path segment arrives
            // raw, so it keeps its one decode here.
            parse_str($fromQuery ? $whereItems : urldecode($whereItems), $whereItems);

            // Process comma-separated values
            foreach ($whereItems as $key => $val) {
                // An array here is a[]=x or an operator map, a[gte]=x. A
                // comma inside an operator value stays a comma.
                if (is_string($val) && !empty($val) && strpos($val, ',') !== false) {
                    $whereItems[$key] = explode(',', $val);
                }
            }
            // v1: a plain or IN filter on a date column follows the operator
            // rule (zone required, converted to the storage zone). Taken out
            // before the wildcard expansion, which would turn the `+` of a
            // zone into `%`, and put back after it.
            $v1Dates = $class ? self::_v1PlainDateFilters($whereItems, $class) : [];
            $whereItems = self::expandSearchWildcards($whereItems);
            foreach ($v1Dates as $key => $converted) {
                $whereItems[$key] = $converted;
            }
            if ($class) {
                self::_assertFilterKeys($whereItems, $class);
            }
            self::_assertFilterOperators($whereItems, $class);
        }
        return $whereItems;
    }
    /**
     * Rejects request-supplied filter keys the class does not declare.
     *
     * Without this an unknown key reached _buildSql, which mapped it to an
     * empty column identifier and emitted `WHERE `` = :where_0`. The DB
     * rejected that outright, so /count and /list answered with a raw
     * SQLSTATE string and /ids and /names answered HTTP 200 with [] --
     * indistinguishable from "your filter matched nothing".
     *
     * Names the offending key deliberately: the caller is already
     * authenticated, and a filter error the caller cannot see the cause of
     * is the thing being fixed. Only the key is echoed, never the SQL.
     *
     * @param array  $whereItems The parsed request filters.
     * @param string $class      The class being queried.
     *
     * @return void
     */
    private static function _assertFilterKeys($whereItems, $class)
    {
        if (count($whereItems ?: []) < 1) {
            return;
        }
        self::_assertNoSensitiveFilter($whereItems, $class);
        $valid = self::_queryableKeys($class);
        $unknown = array_diff(array_keys($whereItems), $valid);
        if (count($unknown) < 1) {
            return;
        }
        self::_sendUnknownKeys(
            _('Unknown filter field(s) for %s: %s'),
            'request.unknown_filter',
            $class,
            $unknown,
            $valid
        );
    }
    /**
     * The filter operators and their SQL. The one place the mapping lives.
     * ne is <>, so SQL leaves out rows where the column is NULL.
     *
     * @var array
     */
    private static $_filterOps = [
        'gt' => '>',
        'gte' => '>=',
        'lt' => '<',
        'lte' => '<=',
        'ne' => '<>',
        'like' => 'LIKE'
    ];
    /**
     * Whether one filter value is an operator map, a[gte]=x.
     *
     * parse_str turns that into ['a' => ['gte' => 'x']]. A list (a[]=x, or a
     * comma) has only numeric keys and stays on the IN path.
     *
     * @param mixed $value One value of the parsed filter.
     *
     * @return bool
     */
    private static function _isOperatorMap($value)
    {
        if (!is_array($value)) {
            return false;
        }
        foreach (array_keys($value) as $key) {
            if (is_string($key)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Refuses a malformed operator map in a request filter.
     *
     * Unknown operator, an empty value, or an array value is 400
     * validation.invalid, naming the key and the operator. On a date column
     * (datetime, timestamp, date in the schema manifest) every value must be
     * Y-m-d or Y-m-d H:i:s exactly. Runs before any SQL. Keys are already
     * checked by _assertFilterKeys().
     *
     * @param array       $whereItems The parsed request filters.
     * @param string|null $class      The class being queried, for the types.
     *
     * @return void
     */
    private static function _assertFilterOperators($whereItems, $class)
    {
        foreach ((array)$whereItems as $key => $value) {
            if (!self::_isOperatorMap($value)) {
                continue;
            }
            $dateColumn = false;
            $definition = '';
            if ($class) {
                $classVars = self::_classVars($class);
                $column = $classVars['databaseFields'][$key] ?? '';
                $definition = self::columnType($classVars['databaseTable'], $column);
                $dateColumn = 1 === preg_match(
                    '/^(datetime|timestamp|date)\b/i',
                    $definition
                );
            }
            foreach ($value as $op => $operand) {
                $problem = '';
                if (!is_string($op) || !isset(self::$_filterOps[$op])) {
                    $problem = sprintf(
                        _('Unknown filter operator %s on %s. Use gt, gte, lt, lte, ne or like.'),
                        (string)$op,
                        $key
                    );
                } elseif (!is_string($operand) || '' === trim($operand)) {
                    $problem = sprintf(
                        _('The %s operator on %s needs one non-empty value.'),
                        $op,
                        $key
                    );
                } elseif ($dateColumn && Problem::$strict) {
                    // v1 (ADR 0050 section 9): a date and time takes RFC 3339
                    // with a zone, a date column takes Y-m-d.
                    list($accepted) = V1Shape::operandIn(
                        $operand,
                        $definition,
                        self::_v1Context()
                    );
                    if (!$accepted) {
                        $problem = V1Shape::DATE === V1Shape::kind($definition)
                            ? sprintf(
                                _('The %s operator on %s needs a date as Y-m-d.'),
                                $op,
                                $key
                            )
                            : sprintf(
                                _('The %s operator on %s needs a date and time with a zone, for example 2026-12-12T14:03:00Z.'),
                                $op,
                                $key
                            );
                    }
                } elseif ($dateColumn && !self::_validFilterDate($operand)) {
                    $problem = sprintf(
                        _('The %s operator on %s needs a date as Y-m-d or Y-m-d H:i:s.'),
                        $op,
                        $key
                    );
                }
                if ('' !== $problem) {
                    self::_sendInvalid($problem);
                }
            }
        }
    }
    /**
     * Checks and converts the plain and IN filters on date columns (v1 only).
     *
     * A datetime or timestamp operand needs a zone and is converted to the
     * column's storage zone; a date column takes Y-m-d. A bad operand is 422
     * validation.invalid, as for the operator maps. Off v1 it does nothing,
     * so the unversioned filter is unchanged.
     *
     * @param array  $whereItems The parsed request filters.
     * @param string $class      The class being queried.
     *
     * @return array The converted values by key, for the date columns only.
     */
    private static function _v1PlainDateFilters($whereItems, $class)
    {
        $converted = [];
        if (!Problem::$strict) {
            return $converted;
        }
        $classVars = self::_classVars($class);
        foreach ((array)$whereItems as $key => $value) {
            if (self::_isOperatorMap($value)) {
                continue;
            }
            $column = $classVars['databaseFields'][$key] ?? '';
            $definition = self::columnType($classVars['databaseTable'], $column);
            if (1 !== preg_match('/^(datetime|timestamp|date)\b/i', $definition)) {
                continue;
            }
            $operands = is_array($value) ? $value : [$value];
            $out = [];
            foreach ($operands as $idx => $operand) {
                list($accepted, $stored) = is_string($operand)
                    ? V1Shape::operandIn($operand, $definition, self::_v1Context())
                    : [false, $operand];
                if (!$accepted) {
                    self::_sendInvalid(
                        V1Shape::DATE === V1Shape::kind($definition)
                            ? sprintf(
                                _('The filter on %s needs a date as Y-m-d.'),
                                $key
                            )
                            : sprintf(
                                _('The filter on %s needs a date and time with a zone, for example 2026-12-12T14:03:00Z.'),
                                $key
                            )
                    );
                }
                $out[$idx] = $stored;
            }
            $converted[$key] = is_array($value) ? $out : $out[0];
        }
        return $converted;
    }
    /**
     * Whether a value is exactly Y-m-d or Y-m-d H:i:s, and a real date.
     *
     * @param string $value The operand.
     *
     * @return bool
     */
    private static function _validFilterDate($value)
    {
        foreach (['!Y-m-d', '!Y-m-d H:i:s'] as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if (false !== $date
                && $date->format(substr($format, 1)) === $value
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * Separates the plain filters from the operator maps.
     *
     * @param mixed $whereItems The normalized filter.
     *
     * @return array [plain filters, operator maps]
     */
    private static function _splitOperatorItems($whereItems)
    {
        $plain = $whereItems;
        $ops = [];
        if (is_array($whereItems)) {
            foreach ($whereItems as $key => $value) {
                if (self::_isOperatorMap($value)) {
                    $ops[$key] = $value;
                    unset($plain[$key]);
                }
            }
        }
        return [$plain, $ops];
    }
    /**
     * Compiles operator maps to one AND-ed clause with bound values.
     *
     * Values go through FOGManagerController::bind(), so they reach the
     * database as :binding_N and never appear in the SQL text. Column and
     * table come from the class's own databaseFields, never the request.
     * The caller passes the result to complex() as part of $whereResult and
     * $bindings as its $seedBindings.
     *
     * @param array $classVars The class's reflected variables.
     * @param array $ops       Operator maps by friendly key, validated.
     * @param array $bindings  Out: the bindings made.
     *
     * @return string the clause, or '' for none
     */
    private static function _operatorWhere($classVars, $ops, &$bindings)
    {
        // Made on a copy and committed only with the clause that uses them: a
        // binding with no placeholder in the SQL is HY093 on a real server.
        $local = $bindings;
        $parts = [];
        foreach ($ops as $key => $map) {
            $column = $classVars['databaseFields'][$key] ?? '';
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/', (string)$column)) {
                // Not a declared field: match nothing rather than drop it.
                return '1=0';
            }
            foreach ($map as $op => $operand) {
                if ('like' === $op) {
                    $operand = str_replace('*', '%', $operand);
                }
                // v1: a date and time was checked to be RFC 3339 with a zone
                // (_assertFilterOperators()); it is compared as stored.
                if (Problem::$strict) {
                    list(, $operand) = V1Shape::operandIn(
                        $operand,
                        self::columnType($classVars['databaseTable'], $column),
                        self::_v1Context()
                    );
                }
                $parts[] = sprintf(
                    '`%s`.`%s` %s %s',
                    $classVars['databaseTable'],
                    $column,
                    self::$_filterOps[$op],
                    FOGManagerController::bind($local, $operand, \PDO::PARAM_STR)
                );
            }
        }
        $bindings = $local;
        return implode(' AND ', $parts);
    }
    /**
     * The keys of the sensitive settings, read from the table.
     *
     * isSensitiveSetting() is the one rule; this only lists the rows it
     * names.
     *
     * @param array $classVars The setting class's reflected variables.
     *
     * @return array the keys
     */
    private static function _sensitiveSettingKeys($classVars)
    {
        // One read per request: the search mark and the filter exclusion
        // both ask, and the table does not change between the two.
        static $memo = [];
        $memoKey = (string)$classVars['databaseTable'];
        if (isset($memo[$memoKey])) {
            return $memo[$memoKey];
        }
        $keyColumn = (string)$classVars['databaseFields']['name'];
        $rows = self::$DB->query(
            'SELECT `' . $keyColumn . '` FROM `' . $classVars['databaseTable'] . '`'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        $keys = [];
        foreach ((array)$rows as $row) {
            $key = (string)((array)$row)[$keyColumn];
            if (self::isSensitiveSetting($key)) {
                $keys[] = $key;
            }
        }
        return $memo[$memoKey] = $keys;
    }
    /**
     * Marks the setting value column so a search cannot match a masked value.
     *
     * The grid column gets 'searchHide': the key column and the sensitive
     * keys. FOGManagerController searches that column as
     * CASE WHEN key IN (the keys) THEN NULL ELSE value END, so a sensitive
     * row can match a search on its key, description or category, and never
     * on its value. This is in the SQL, so rows, recordsFiltered and /count
     * agree. The DataTables column search, the global search and SearchBuilder
     * all go through that one expression.
     *
     * @param array $columns   The grid columns.
     * @param array $classVars The setting class's reflected variables.
     *
     * @return array the columns
     */
    private static function _hideSensitiveValueSearch($columns, $classVars)
    {
        $keys = self::_sensitiveSettingKeys($classVars);
        if (count($keys) < 1) {
            return $columns;
        }
        foreach ($columns as $ci => $col) {
            if ('value' === ($col['dt'] ?? '')) {
                $columns[$ci]['searchHide'] = [
                    'keyColumn' => (string)$classVars['databaseFields']['name'],
                    'keys' => $keys
                ];
            }
        }
        return $columns;
    }
    /**
     * `key` NOT IN (the sensitive settings), values bound.
     *
     * For an explicit filter on value (equality, a list, like, an operator),
     * where a match can only be a match on the value. A guess about a
     * sensitive setting's value must not change a count, a list or a
     * recordsFiltered. A search box is not this: it may match the key, and
     * is handled by _hideSensitiveValueSearch().
     *
     * Added only when the filter has a value key, so a plain listing still
     * returns every setting with its value masked.
     *
     * @param array $classVars  The setting class's reflected variables.
     * @param mixed $whereItems The normalized filter.
     * @param array $bindings   The bindings; the keys are added.
     *
     * @return string the clause, or '' when it is not needed
     */
    private static function _sensitiveSettingExclusion(
        $classVars,
        $whereItems,
        &$bindings
    ) {
        if (!is_array($whereItems) || !array_key_exists('value', $whereItems)) {
            return '';
        }
        $keyColumn = (string)$classVars['databaseFields']['name'];
        $local = $bindings;
        $marks = [];
        foreach (self::_sensitiveSettingKeys($classVars) as $key) {
            $marks[] = FOGManagerController::bind($local, $key, \PDO::PARAM_STR);
        }
        if (count($marks) < 1) {
            return '';
        }
        $bindings = $local;
        return sprintf(
            '`%s`.`%s` NOT IN (%s)',
            $classVars['databaseTable'],
            $keyColumn,
            implode(',', $marks)
        );
    }
    /**
     * Refuses an operator map on a route that cannot bind it.
     *
     * names() and ids() build their SQL with _buildSql() and its own
     * placeholders. Operators are compiled in one place only
     * (_operatorWhere()), so these routes refuse them.
     *
     * @param mixed $whereItems The normalized filter.
     *
     * @return void
     */
    private static function _refuseOperators($whereItems)
    {
        foreach ((array)$whereItems as $key => $value) {
            if (self::_isOperatorMap($value)) {
                self::_sendInvalid(
                    sprintf(
                        _('Filter operators on %s are not supported on this route. Use the list or count route.'),
                        $key
                    )
                );
            }
        }
    }
    /**
     * The friendly field names a request may name in filter, sort and fields.
     *
     * Blocked fields are dropped from the advertised list as well as
     * refused -- an error that names them as valid alternatives would be
     * telling the caller to retry with the one thing this refuses. One
     * function for all three, so a secret field is equally unknown to each.
     *
     * @param string $class The class being queried.
     *
     * @return array friendly field names
     */
    private static function _queryableKeys($class)
    {
        $classVars = self::_classVars($class);
        return array_values(
            array_diff(
                array_keys((array)$classVars['databaseFields']),
                self::unfilterableFields($class)
            )
        );
    }
    /**
     * Validates a comma list of field names from the request.
     *
     * Used by ?sort= (signed, a leading '-' means descending) and ?fields=
     * (unsigned). An unknown name answers 400 validation.unknown_field with
     * the valid list, which the versioned prefix turns into 422. Empty items
     * are ignored. Nothing is read from the database before this runs.
     *
     * @param string $raw    The raw parameter value.
     * @param string $class  The class being queried.
     * @param bool   $signed Whether a leading '-' is a direction.
     *
     * @return array list of ['key' => friendly name, 'desc' => bool]
     */
    private static function _checkedKeyList($raw, $class, $signed)
    {
        $valid = self::_queryableKeys($class);
        if ($signed) {
            // A sort key whose value is hidden for some rows would let a
            // caller re-sort to read what the response masks.
            $valid = array_values(
                array_diff($valid, self::_hiddenValueFields($class))
            );
        } else {
            // The envelope plugins add to a row. Not a column, so it is
            // never a sort or filter key; a fields list may ask for it.
            $valid[] = 'pluginItems';
        }
        $items = [];
        $unknown = [];
        foreach (explode(',', (string)$raw) as $item) {
            $item = trim($item);
            if ('' === $item) {
                continue;
            }
            $desc = false;
            if ($signed && '-' === $item[0]) {
                $desc = true;
                $item = trim(substr($item, 1));
            }
            if (!in_array($item, $valid, true)) {
                $unknown[] = $item;
                continue;
            }
            $items[] = ['key' => $item, 'desc' => $desc];
        }
        if (count($unknown) > 0) {
            self::_sendUnknownKeys(
                _('Unknown field(s) for %s: %s'),
                'validation.unknown_field',
                $class,
                $unknown,
                $valid
            );
        }
        return $items;
    }
    /**
     * Fields whose value is hidden for some rows, so a request may not sort
     * by them. A sensitive setting's value is removed from the response
     * (maskSensitiveSetting()), and its row position would give it away.
     *
     * @param string $class The class being listed.
     *
     * @return array friendly field names
     */
    private static function _hiddenValueFields($class)
    {
        return 'setting' === strtolower((string)$class) ? ['value'] : [];
    }
    /**
     * Sends the 400 for request keys the class does not offer.
     *
     * One sender for filter, sort and fields. The caller passes the message
     * as a whole translated phrase with two %s (class, keys) and the code.
     *
     * @param string $format  The translated message, from a literal _().
     * @param string $code    The problem code.
     * @param string $class   The class being queried.
     * @param array  $unknown The refused keys.
     * @param array  $valid   The keys the request may use.
     *
     * @return void
     */
    private static function _sendUnknownKeys($format, $code, $class, $unknown, $valid)
    {
        self::sendResponse(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => sprintf(
                        $format,
                        strtolower($class),
                        implode(', ', $unknown)
                    ),
                    'code' => $code,
                    'valid' => $valid
                ]
            )
        );
    }
    /**
     * The ORDER BY keys of ?sort=, as table, column and direction.
     *
     * Table and column come from the class's own databaseTable and
     * databaseFields, never from the request text. At most SORT_MAX_KEYS
     * keys, and no key twice (a and -a count as twice).
     *
     * @param string $class The class being listed.
     *
     * @return array|null list of ['table', 'column', 'dir'], or null if the
     *                    request has no sort
     */
    private static function _requestSort($class)
    {
        $raw = self::queryParam('sort');
        if (null === $raw || '' === trim($raw)) {
            return null;
        }
        $items = self::_checkedKeyList($raw, $class, true);
        if (count($items) < 1) {
            return null;
        }
        $keys = array_column($items, 'key');
        if (count($items) > self::SORT_MAX_KEYS
            || count(array_unique($keys)) !== count($keys)
        ) {
            self::_sendInvalid(
                sprintf(
                    _('sort takes at most %d different fields'),
                    self::SORT_MAX_KEYS
                )
            );
        }
        $classVars = self::_classVars($class);
        $sort = [];
        foreach ($items as $item) {
            $sort[] = [
                'key' => $item['key'],
                'table' => $classVars['databaseTable'],
                'column' => $classVars['databaseFields'][$item['key']],
                'dir' => $item['desc'] ? 'DESC' : 'ASC'
            ];
        }
        return $sort;
    }
    /**
     * Sends a 400 validation.invalid with a message.
     *
     * @param string $message The translated message.
     *
     * @return void
     */
    private static function _sendInvalid($message)
    {
        self::sendResponse(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(['error' => $message, 'code' => 'validation.invalid'])
        );
    }
    /**
     * Encodes a cursor: base64url, no padding, of a small JSON object.
     *
     * Not signed. It carries only values a client could already filter on
     * (plan P2-8). A forged cursor can only start a page somewhere else in
     * the caller's own result.
     *
     * @param string $spec   The canonical sort spec, e.g. -createdTime,id.
     * @param array  $values The raw value of each sort key, the id last.
     * @param string $dir    'n' for the rows after, 'p' for the rows before.
     *
     * @return string
     */
    private static function _cursorEncode($spec, array $values, $dir)
    {
        $cursor = rtrim(
            strtr(
                base64_encode(
                    json_encode(
                        ['v' => 1, 's' => $spec, 'k' => array_values($values), 'd' => $dir],
                        JSON_UNESCAPED_UNICODE
                    )
                ),
                '+/',
                '-_'
            ),
            '='
        );
        // The decoder refuses a longer cursor, so never emit one.
        if (strlen($cursor) > self::CURSOR_MAX_BYTES) {
            self::_sendInvalid(
                _('The sort values are too long to make a cursor for this page.')
            );
        }
        return $cursor;
    }
    /**
     * Decodes a cursor strictly. Any defect is 400 validation.invalid.
     *
     * Checks the alphabet, that the base64 round-trips, that the JSON is an
     * object with exactly v, s, k and d, v is 1, s equals the request's
     * canonical sort spec, k has one scalar per sort key, and d is n or p.
     *
     * @param string $raw   The cursor parameter.
     * @param string $spec  The canonical sort spec of this request.
     * @param int    $count The number of sort keys, the id included.
     *
     * @return array ['k' => values, 'd' => 'n'|'p']
     */
    private static function _cursorDecode($raw, $spec, $count)
    {
        $bad = _('The cursor is not valid for this request.');
        if (strlen($raw) > self::CURSOR_MAX_BYTES || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $raw)) {
            self::_sendInvalid($bad);
        }
        $json = base64_decode(strtr($raw, '-_', '+/'), true);
        if (false === $json
            || rtrim(strtr(base64_encode($json), '+/', '-_'), '=') !== $raw
        ) {
            self::_sendInvalid($bad);
        }
        $decoded = json_decode($json, true);
        $members = is_array($decoded) ? array_keys($decoded) : [];
        sort($members);
        if (['d', 'k', 's', 'v'] !== $members
            || 1 !== $decoded['v']
            || $spec !== $decoded['s']
            || !in_array($decoded['d'], ['n', 'p'], true)
            || !is_array($decoded['k'])
            || array_keys($decoded['k']) !== range(0, $count - 1)
        ) {
            self::_sendInvalid($bad);
        }
        // The size of the whole cursor is capped above; a value has no cap of
        // its own.
        foreach ($decoded['k'] as $value) {
            if (!(is_int($value) || is_string($value))) {
                self::_sendInvalid($bad);
            }
        }
        return ['k' => $decoded['k'], 'd' => $decoded['d']];
    }
    /**
     * Plans a cursor page: the ORDER BY, the keyset clause, the page size.
     *
     * The sort is the request's ?sort= or, with none, the id. It stops at the
     * first id key (the id is unique, so keys after it never matter) and ends
     * with the id, ascending, when it has none. Every key but the id must be
     * NOT NULL, from the schema manifest or, for a plugin table, from
     * information_schema (columnType() reads both): a keyset over NULLs skips
     * rows. A NOT NULL plugin column is therefore accepted. A column the
     * type lookup cannot find has no NOT NULL and is refused. A TEXT or BLOB
     * key and an enum key are refused too. Every key must be in the grid's
     * select list, because the cursor takes its values from the raw row.
     *
     * The keyset clause is the expanded row comparison, with each direction
     * its own: for (a DESC, id ASC) it is (a < v0) OR (a = v0 AND id > v1).
     * Each value is bound with bind() into $bindings, marked rowOnly, so the
     * filtered count never sees it. A previous page (d=p) flips every
     * direction in the ORDER BY and in the comparison; _cursorTrim() puts the
     * rows back in order.
     *
     * @param array      $classVars The class's reflected variables.
     * @param array      $columns   The grid columns.
     * @param array|null $sort      The validated ?sort= keys, or null.
     * @param string     $raw       The cursor parameter, '' for the first page.
     * @param array|null $passVars  The page request.
     * @param array      $bindings  The bindings; the keyset values are added.
     *
     * @return array sort, keyset, passVars, len, d, spec, first
     */
    private static function _cursorPlan(
        $classVars,
        $columns,
        $sort,
        $raw,
        $passVars,
        &$bindings
    ) {
        $start = self::queryParam('start');
        if (null !== $start && '' !== $start) {
            self::_sendInvalid(_('The cursor parameter cannot be used with start.'));
        }
        $table = $classVars['databaseTable'];
        $idColumn = (string)($classVars['databaseFields']['id'] ?? '');
        $selected = FOGManagerController::pluck($columns, 'db');
        $keys = [];
        foreach ((array)$sort as $item) {
            $keys[] = $item;
            if ($item['column'] === $idColumn) {
                break;
            }
        }
        if (count($keys) < 1 || end($keys)['column'] !== $idColumn) {
            $keys[] = [
                'key' => 'id', 'table' => $table, 'column' => $idColumn, 'dir' => 'ASC'
            ];
        }
        $spec = [];
        foreach ($keys as $item) {
            if ('' === $item['column'] || !in_array($item['column'], $selected, true)) {
                self::_sendInvalid(
                    sprintf(_('Cannot page by %s with a cursor.'), $item['key'])
                );
            }
            $type = (string)self::columnType($table, $item['column']);
            if ($item['column'] !== $idColumn
                && false === stripos($type, 'NOT NULL')
            ) {
                self::_sendInvalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column can be NULL.'),
                        $item['key']
                    )
                );
            }
            // A TEXT or BLOB value has no bound on its length, and a cursor
            // that carries it cannot be size checked. Refuse the family.
            if (1 === preg_match('/^(tiny|medium|long)?(text|blob)\b/i', $type)) {
                self::_sendInvalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column is a text or blob type.'),
                        $item['key']
                    )
                );
            }
            // An enum sorts by its index but compares to a bound value as
            // text, so a keyset over it skips and repeats rows.
            if (1 === preg_match('/^(enum|set)\b/i', $type)) {
                self::_sendInvalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column is an enum.'),
                        $item['key']
                    )
                );
            }
            $spec[] = ('DESC' === $item['dir'] ? '-' : '') . $item['key'];
        }
        $spec = implode(',', $spec);
        $decoded = '' === $raw ? ['k' => [], 'd' => 'n'] : self::_cursorDecode($raw, $spec, count($keys));
        $flip = 'p' === $decoded['d'];
        $order = [];
        foreach ($keys as $item) {
            $dir = $item['dir'];
            if ($flip) {
                $dir = 'ASC' === $dir ? 'DESC' : 'ASC';
            }
            $order[] = ['dir' => $dir] + $item;
        }
        $where = '';
        if ('' !== $raw) {
            $any = [];
            foreach ($order as $i => $item) {
                $all = [];
                foreach ($order as $j => $prior) {
                    if ($j > $i) {
                        break;
                    }
                    $all[] = sprintf(
                        '`%s`.`%s` %s %s',
                        $table,
                        $prior['column'],
                        $j < $i ? '=' : ('ASC' === $prior['dir'] ? '>' : '<'),
                        self::_bindRowOnly($bindings, (string)$decoded['k'][$j])
                    );
                }
                $any[] = count($order) > 1
                    ? '(' . implode(' AND ', $all) . ')'
                    : implode(' AND ', $all);
            }
            $where = implode(' OR ', $any);
        }
        $len = (int)($passVars['length'] ?? 0);
        if ($len <= 0 || $len > FOGManagerController::MAX_ROWS) {
            $len = FOGManagerController::MAX_ROWS;
        }
        $passVars = (array)$passVars;
        $passVars['start'] = 0;
        $passVars['length'] = $len + 1;
        return [
            'sort' => $order,
            'keyset' => [
                'where' => $where,
                'columns' => array_column($keys, 'column')
            ],
            'passVars' => $passVars,
            'len' => $len,
            'd' => $decoded['d'],
            'spec' => $spec,
            'first' => '' === $raw
        ];
    }
    /**
     * Binds one value with bind() and marks it for the row query only.
     *
     * @param array  $bindings The bindings.
     * @param string $value    The value.
     *
     * @return string the placeholder
     */
    private static function _bindRowOnly(&$bindings, $value)
    {
        $key = FOGManagerController::bind($bindings, $value, \PDO::PARAM_STR);
        $bindings[count($bindings) - 1]['rowOnly'] = true;
        return $key;
    }
    /**
     * Cuts the extra row, puts a previous page back in order, and keeps the
     * values the next and previous cursors need.
     *
     * The query fetched len + 1 rows: the extra one only says there is more.
     *
     * @param array $data The complex() payload, with `_cursorKeys`.
     * @param array $plan The _cursorPlan() answer.
     *
     * @return array the payload with `_cursor` in place of `_cursorKeys`
     */
    private static function _cursorTrim($data, $plan)
    {
        $rows = array_values((array)($data['data'] ?? []));
        $keys = array_values((array)($data['_cursorKeys'] ?? []));
        unset($data['_cursorKeys']);
        if (count($keys) !== count($rows)) {
            $keys = [];
        }
        $more = count($rows) > $plan['len'];
        if ($more) {
            $rows = array_slice($rows, 0, $plan['len']);
            $keys = array_slice($keys, 0, $plan['len']);
        }
        if ('p' === $plan['d']) {
            $rows = array_reverse($rows);
            $keys = array_reverse($keys);
        }
        $data['data'] = $rows;
        $data['_cursor'] = [
            'more' => $more,
            'first' => $keys[0] ?? null,
            'last' => count($keys) ? $keys[count($keys) - 1] : null
        ];
        return $data;
    }
    /**
     * Writes the cursor members of the list envelope.
     *
     * nextCursor is null when no row follows; prevCursor is null on the first
     * page. nextUrl and prevUrl carry the cursor and no start, firstUrl and
     * lastUrl are null, and the Link header follows from them.
     *
     * @param array $plan The _cursorPlan() answer.
     *
     * @return void
     */
    private static function _cursorEnvelope($plan)
    {
        $state = (array)(self::$data['_cursor'] ?? []);
        unset(self::$data['_cursor']);
        $rowCount = count((array)(self::$data['data'] ?? []));
        $first = $state['first'] ?? null;
        $last = $state['last'] ?? null;
        $more = !empty($state['more']);
        if ('n' === $plan['d']) {
            $next = $more && null !== $last ? self::_cursorEncode($plan['spec'], $last, 'n') : null;
            $prev = !$plan['first'] && $rowCount > 0 && null !== $first
                ? self::_cursorEncode($plan['spec'], $first, 'p')
                : null;
        } else {
            $prev = $more && null !== $first ? self::_cursorEncode($plan['spec'], $first, 'p') : null;
            $next = $rowCount > 0 && null !== $last ? self::_cursorEncode($plan['spec'], $last, 'n') : null;
        }
        // Cursor paging has no offset, so the v1 `page.start` is null.
        self::$_v1Page = ['start' => null, 'length' => (int)$plan['len']];
        self::$data['recordsReturned'] = $rowCount;
        self::$data['nextCursor'] = $next;
        self::$data['prevCursor'] = $prev;
        self::$data['firstUrl'] = null;
        self::$data['lastUrl'] = null;
        self::$data['nextUrl'] = null === $next ? null : self::cursorUrl($next);
        self::$data['prevUrl'] = null === $prev ? null : self::cursorUrl($prev);
    }
    /**
     * The request's URL with a cursor, and no start. Every other parameter is
     * kept, as pageUrl() does.
     *
     * @param string $cursor The cursor.
     *
     * @return string
     */
    public static function cursorUrl($cursor)
    {
        return self::_requestUrlWith(['cursor' => $cursor], ['start']);
    }
    /**
     * Reads ?fields= for the emitter, once the keys are known to be valid.
     *
     * Records the trim for printer() to apply after the secret strip. The
     * trim is only ever armed for the dispatched list or single GET; see
     * $_queryRoute.
     *
     * @param string $class The class being read.
     * @param string $kind  'list' or 'single'.
     *
     * @return void
     */
    private static function _armFields($class, $kind)
    {
        self::$_emitFields = null;
        $raw = self::queryParam('fields');
        if (null === $raw || '' === trim($raw)) {
            return;
        }
        $items = self::_checkedKeyList($raw, $class, false);
        if (count($items) < 1) {
            return;
        }
        self::$_emitFields = [
            'kind' => $kind,
            'class' => strtolower((string)$class),
            'keys' => array_column($items, 'key')
        ];
    }
    /**
     * Arms the /api/v1 data-layer shaping for the emitter (ADR 0050
     * section 9). A request that is not on the v1 prefix arms nothing, so
     * every unversioned body is untouched.
     *
     * @param string $kind      'list', 'single', or one of the value-only
     *                          kinds: 'names', 'ids', 'unisearch',
     *                          'savedfilters' (scorecard row 13).
     * @param string $classname The class being read.
     * @param array  $columns   A list's output key => database column. For
     *                          'ids' the selected column under 'value'; for
     *                          'unisearch' bucket => class; for
     *                          'savedfilters' key => column.
     * @param string $table     A list's table.
     *
     * @return void
     */
    private static function _armV1($kind, $classname, array $columns = [], $table = '')
    {
        self::$_v1Arm = null;
        if (!Problem::$strict) {
            return;
        }
        self::$_v1Arm = [
            'kind' => $kind,
            'class' => strtolower((string)$classname),
            'table' => (string)$table,
            'columns' => $columns
        ];
    }
    /**
     * The output key => database column map of a list's grid columns.
     *
     * A column with no `db` (a computed one) has no stored type and is left
     * out, so its value is never reshaped.
     *
     * @param array $columns The grid columns after the CUSTOMIZE_DT_COLUMNS
     *                       hook.
     *
     * @return array
     */
    private static function _v1ColumnMap($columns)
    {
        $map = [];
        foreach ((array)$columns as $column) {
            if (isset($column['dt'], $column['db'])
                && is_string($column['dt'])
                && is_string($column['db'])
            ) {
                $map[$column['dt']] = $column['db'];
            }
        }
        return $map;
    }
    /**
     * The zone context V1Shape reads, from the storage boundary.
     *
     * @return array
     */
    private static function _v1Context()
    {
        $active = StorageEpoch::active();
        // An active epoch with no usable boundary or prior zone cannot say
        // what a DATETIME meant: V1Shape fails closed (null), rather than
        // reading priorZone()'s UTC fallback.
        return V1Shape::context(
            $active,
            $active ? StorageEpoch::boundary() : null,
            $active && StorageEpoch::priorZoneKnown()
                ? StorageEpoch::priorZone()
                : null,
            self::storageTimeZone()
        );
    }
    /**
     * Shapes one entity of a known class, and the entities nested in it.
     *
     * The nesting comes from $nestedClasses, as in stripEntity(): embed()
     * and expandRelations() record the class of every nested object, so an
     * expanded relation is shaped by its own class's table (P3-4). The keys
     * of a single object are property names, so the map is the class's
     * databaseFields.
     *
     * @param string $classname The class this data is.
     * @param mixed  $data      The serialized entity.
     * @param array  $ctx       V1Shape::context().
     * @param int    $depth     Recursion guard.
     * @param array|null $columns key => column; the class's own when null.
     * @param string     $table   The table of $columns; the class's own when ''.
     *
     * @return mixed
     */
    private static function _v1Entity(
        $classname,
        $data,
        array $ctx,
        $depth = 0,
        $columns = null,
        $table = ''
    ) {
        return self::_walkNested(
            $classname,
            $data,
            static function ($class, $entity, $top) use ($ctx, $columns, $table) {
                // The caller's columns are for the top-level entity only;
                // a nested entity is shaped by its own class's table.
                if (!$top || null === $columns || '' === $table) {
                    $vars = self::_classVars($class);
                    $columns = (array)($vars['databaseFields'] ?? []);
                    $table = (string)($vars['databaseTable'] ?? '');
                }
                return V1Shape::entity(
                    $entity,
                    $columns,
                    static function ($column) use ($table) {
                        return self::columnType($table, $column);
                    },
                    $ctx
                );
            },
            $depth
        );
    }
    /**
     * Applies the armed /api/v1 shaping to a payload on its way out.
     *
     * Runs in printer() after the secret strip, ?fields= and the Link header,
     * so those see the stored shapes. Only for a v1 request, a status under
     * 400 and a route that armed it (P3-1). A list becomes
     * {data, page, links} with `DT_RowId` gone; a single object keeps its
     * keys. Consumed on use.
     *
     * @param mixed    $data The payload after the secret strip and the trim.
     * @param bool|int $code The status the caller will send.
     *
     * @return mixed
     */
    private static function _v1Shape($data, $code)
    {
        $arm = self::$_v1Arm;
        if (null === $arm || !Problem::$strict || !is_array($data)
            || (false !== $code && (int)$code >= 400)
        ) {
            return $data;
        }
        self::$_v1Arm = null;
        $ctx = self::_v1Context();
        if ('single' === $arm['kind']) {
            return self::_v1Entity($arm['class'], $data, $ctx);
        }
        // Scorecard row 13: these four re-type stored values in place. They
        // add no key, drop no key and wrap nothing.
        if (in_array(
            $arm['kind'],
            ['names', 'ids', 'unisearch', 'savedfilters'],
            true
        )) {
            return self::_v1ValuesOnly($arm, $data, $ctx);
        }
        if (!isset($data['data']) || !is_array($data['data'])) {
            return $data;
        }
        $rows = [];
        foreach ($data['data'] as $row) {
            if (is_array($row)) {
                unset($row['DT_RowId']);
                $row = self::_v1Entity(
                    $arm['class'],
                    $row,
                    $ctx,
                    0,
                    $arm['columns'],
                    $arm['table']
                );
            }
            $rows[] = $row;
        }
        return V1Shape::envelope(
            $rows,
            self::$_v1Page['start'],
            self::$_v1Page['length'],
            $data['nextUrl'] ?? null,
            $data['prevUrl'] ?? null
        );
    }
    /**
     * The definition of a table's column, as V1Shape reads it.
     *
     * @param string $table The table.
     *
     * @return callable column => manifest definition ('' if not known)
     */
    private static function _v1DefinitionOf($table)
    {
        return static function ($column) use ($table) {
            return self::columnType((string)$table, (string)$column);
        };
    }
    /**
     * One {id, name} row of a class, with both values typed by the class's
     * own columns. A class or a row it cannot read is left as it is.
     *
     * Direct, not through _walkNested(): the row holds no nested class.
     *
     * @param string $classname The class the row came from.
     * @param mixed  $row       The row.
     * @param array  $ctx       V1Shape::context().
     *
     * @return mixed
     */
    private static function _v1NamedRow($classname, $row, array $ctx)
    {
        if (!is_array($row) || '' === (string)$classname) {
            return $row;
        }
        $vars = self::_classVars($classname);
        $id = $vars['databaseFields']['id'] ?? null;
        $name = $vars['databaseFields']['name'] ?? null;
        if (null === $id || null === $name) {
            return $row;
        }
        return V1Shape::entity(
            $row,
            ['id' => $id, 'name' => $name],
            self::_v1DefinitionOf($vars['databaseTable'] ?? ''),
            $ctx
        );
    }
    /**
     * Shapes the routes that only re-type stored values (scorecard row 13).
     *
     * names: each {id, name} row. ids: each scalar, by the selected column.
     * unisearch: each bucket's rows, by the class that bucket queried.
     * savedfilters: the `modified` of each filter. The keys and the
     * envelope stay as the unversioned body has them.
     *
     * @param array $arm  The armed shaping.
     * @param array $data The payload.
     * @param array $ctx  V1Shape::context().
     *
     * @return array
     */
    private static function _v1ValuesOnly(array $arm, array $data, array $ctx)
    {
        switch ($arm['kind']) {
            case 'names':
                foreach ((array)($data['data'] ?? []) as $i => $row) {
                    $data['data'][$i] = self::_v1NamedRow($arm['class'], $row, $ctx);
                }
                break;
            case 'ids':
                $definitionOf = self::_v1DefinitionOf($arm['table']);
                $column = (string)($arm['columns']['value'] ?? '');
                foreach ((array)($data['data'] ?? []) as $i => $value) {
                    $data['data'][$i] = V1Shape::value(
                        $value,
                        (string)call_user_func($definitionOf, $column),
                        $ctx
                    );
                }
                break;
            case 'unisearch':
                foreach ($arm['columns'] as $bucket => $class) {
                    if (!isset($data[$bucket]) || !is_array($data[$bucket])) {
                        continue;
                    }
                    foreach ($data[$bucket] as $i => $row) {
                        $data[$bucket][$i] = self::_v1NamedRow($class, $row, $ctx);
                    }
                }
                break;
            case 'savedfilters':
                $definitionOf = self::_v1DefinitionOf($arm['table']);
                foreach ((array)($data['filters'] ?? []) as $i => $row) {
                    if (is_array($row)) {
                        $data['filters'][$i] = V1Shape::entity(
                            $row,
                            $arm['columns'],
                            $definitionOf,
                            $ctx
                        );
                    }
                }
                break;
        }
        return $data;
    }
    /**
     * The keys an ?expand= request names, with their companions.
     *
     * By token, not by what a row gained: an expanded relation can replace a
     * key the row already had (a host row has `groups`). A token is kept as
     * a key, with <token>_total and <token>_truncated. expand=all names
     * every relation of the class.
     *
     * @param string $classname The lowercased class.
     *
     * @return array keys
     */
    private static function _expandKeys($classname)
    {
        $tokens = self::$expandAll
            ? array_keys(self::relationMap($classname))
            : self::$expand;
        $keys = [];
        foreach ($tokens as $token) {
            $keys[] = $token;
            $keys[] = $token . '_total';
            $keys[] = $token . '_truncated';
        }
        return $keys;
    }
    /**
     * Applies ?fields= to a payload that has been through the secret strip.
     *
     * Keeps the requested keys, 'id', and the keys expand= asked for (see
     * _expandKeys()). Everything else goes, grid-only keys such as DT_RowId
     * and mainlink and the pluginItems envelope included. The
     * list envelope (recordsTotal and the rest) is not touched. Consumed on
     * use, so a later emit in the same process is never trimmed.
     *
     * @param mixed    $data The payload after stripSensitivePayload().
     * @param bool|int $code The status the caller will send.
     *
     * @return mixed
     */
    private static function _trimFields($data, $code)
    {
        $spec = self::$_emitFields;
        if (null === $spec || !is_array($data)
            || (false !== $code && (int)$code >= 400)
        ) {
            return $data;
        }
        $keep = array_flip(
            array_merge($spec['keys'], self::_expandKeys($spec['class']), ['id'])
        );
        if ('list' === $spec['kind']) {
            if (!isset($data['data']) || !is_array($data['data'])) {
                return $data;
            }
            self::$_emitFields = null;
            foreach ($data['data'] as $i => $row) {
                if (is_array($row)) {
                    $data['data'][$i] = array_intersect_key($row, $keep);
                }
            }
            return $data;
        }
        self::$_emitFields = null;
        return array_intersect_key($data, $keep);
    }
    /**
     * Fields a REQUEST may never filter or search on.
     *
     * The same list the emitter strips, read from the same place, because
     * two lists that must agree are two lists that will not. Plugin secrets
     * declared through API_SENSITIVE_FIELDS are included by construction --
     * sensitiveFieldMap() fires that event -- so a plugin gets this
     * protection without knowing the rule exists.
     *
     * Both tiers, deliberately. 'always' is never returned at all; 'fields'
     * is returned on a direct single-entity GET and stripped everywhere
     * else. Filtering is neither: it is a question asked of every row at
     * once, which is exactly the shape a single-GET exemption is not meant
     * to cover.
     *
     * NOT the place for globalSettings values. A setting's value is
     * ordinary configuration for all but a handful of keys, so it is
     * filtered per ROW against isSensitiveSetting() rather than blocked
     * per FIELD -- blocking the field would take "which setting holds
     * bzImage" away to protect four passwords.
     *
     * @param string $class The entity being filtered.
     *
     * @return array friendly field names
     */
    public static function unfilterableFields($class)
    {
        $map = self::sensitiveFieldMap();
        $classname = strtolower(trim((string)$class));
        return array_values(
            array_unique(
                array_merge(
                    (array)($map['always'][$classname] ?? []),
                    (array)($map['fields'][$classname] ?? [])
                )
            )
        );
    }
    /**
     * Refuses a request that filters on a field the emitter would strip.
     *
     * Rejected rather than silently ignored. Dropping the key would answer
     * with the UNFILTERED set, which is a worse surprise than an error --
     * a caller asking for one host would get all of them. The field names
     * are in the OpenAPI document, which any signed-in caller may read, so
     * naming them here tells the caller nothing new.
     *
     * @param array  $whereItems The request-supplied filter.
     * @param string $class      The entity being filtered.
     *
     * @return void
     */
    private static function _assertNoSensitiveFilter($whereItems, $class)
    {
        $blocked = array_intersect(
            array_keys((array)$whereItems),
            self::unfilterableFields($class)
        );
        if (count($blocked) < 1) {
            return;
        }
        self::sendResponse(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => sprintf(
                        _('Cannot filter %s on: %s'),
                        strtolower($class),
                        implode(', ', $blocked)
                    )
                ]
            )
        );
    }
    /**
     * Turn the caller-facing wildcards '*' and '+' into the SQL '%'.
     *
     * This USED to live in _buildSql(), where it ran against every filter
     * value including ones built in PHP -- so any internal lookup whose
     * value could legitimately contain '*' or '+' silently became a LIKE
     * against a wildcard. Authorization::adminExistsGiven() looked up the
     * holders of the RBAC global permission with ['name' => '*'], which
     * compiled to `rpName LIKE '%'` and matched every permission row; the
     * lockout guard consequently believed an administrator always remained
     * and let an install delete its last one.
     *
     * The convenience is real, but it belongs to values that came from the
     * request -- a URL where-string or the JSON search body -- not to
     * values assembled by code. Applying it at those two entry points
     * instead of in the builder keeps the feature and removes the trap.
     *
     * _buildSql() still switches to LIKE when a value contains '%', so a
     * caller that genuinely wants a pattern (the capone plugin looks up
     * 'FOG_PLUGIN_CAPONE_%') passes one and is unaffected.
     *
     * @param array $whereItems the parsed filters
     *
     * @return array
     */
    public static function expandSearchWildcards($whereItems)
    {
        foreach ((array)$whereItems as $key => $val) {
            if (is_array($val)) {
                // Array values compile to IN (...) and were never wildcarded.
                continue;
            }
            if (!is_string($val)) {
                continue;
            }
            $whereItems[$key] = str_replace(['+', '*'], '%', $val);
        }
        return $whereItems;
    }
    /**
     * The request paths of the plugin routes that declare themselves public.
     *
     * @return string[]
     */
    private static function _publicPluginPaths()
    {
        $paths = [];
        foreach (self::pluginRoutes() as $route) {
            if ('public' === $route['auth']) {
                $paths[] = self::$_webrootbase . ltrim($route['path'], '/');
            }
        }
        return $paths;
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
        self::_registerRoute($r, 'GET', '/imagetransfer', [__CLASS__, 'imageTransferList'], 'imagetransferlist');
        self::_registerRoute($r, 'POST', '/imagetransfer/[i:id]', [__CLASS__, 'imageTransferGrant'], 'imagetransfergrant');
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
     * Test token information.
     *
     * @return void
     */
    private static function _testToken()
    {
        $passtoken = self::_headerToken('HTTP_FOG_API_TOKEN');
        if (hash_equals((string)self::$_token, (string)$passtoken)) {
            return;
        }
        // Only when something was actually presented. An absent header is
        // not an attempt, which is the rule _testAuth() already applies to
        // the user token one method below -- this method did not, and it
        // runs FIRST, so every unauthenticated API request wrote a rejection
        // row. On the lab server that was 73 api-token rows against 1
        // user-token row, which is not a difference in traffic: it is this
        // method recording the ordinary case of nobody presenting anything.
        // Rejections matter because they are rare, and burying the real ones
        // under the routine ones is how a log stops being read.
        //
        // Before sendResponse(), which exits. The presented token is NOT
        // recorded -- a rejected credential is still a credential, and
        // #1261/#1262 was exactly this mistake in the SQL fault log.
        if ('' !== $passtoken) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'system',
                    'authSource' => 'api-token',
                    'renderable' => 1
                ]
            );
            // The failure counts against the caller's IP (RateLimit), under
            // the same rule as the audit row: only a credential that was
            // presented. A request with no credential is a 401 but not an
            // attempt, so it must not fill the bucket and lock out the
            // sign-in of a caller that sent nothing wrong. Counting changes
            // nothing about the answer below. The bucket is the address and
            // the api-token identity the gate already read.
            RateLimit::authFailed(self::_failIdentity('api-token'));
        }
        // 401, not 403. Nothing here has authenticated anybody: this method
        // runs before _testAuth() and its failure means the credential was
        // missing or wrong, which is precisely what 401 is for. 403 says
        // "I know who you are and you may not", and answering it to a caller
        // who presented nothing sends whoever is debugging that client
        // looking for a permission they do not have rather than for the
        // credential they did not send.
        //
        // It also made the router disagree with itself. _testBearer() and
        // _testAuth() both answer 401 for a missing or bad credential; this
        // was the one arm that did not, and because it runs first it decided
        // the response for EVERY unauthenticated request -- so an API call
        // with no headers at all came back 403 while a merely wrong Bearer
        // token came back 401.
        //
        // Deliberately no WWW-Authenticate header, which RFC 7235 would
        // otherwise want on a 401: it is what makes a browser throw up a
        // native basic-auth prompt, and the management UI reaches these same
        // routes over XHR. That is a real regression traded against a header
        // no FOG client reads.
        //
        // ADR 0049: the body names the reason without saying which part of
        // the credential failed, so it is no oracle. A presented token is
        // `auth.token_invalid`; nothing presented is `auth.unauthenticated`.
        self::sendResponse(
            HTTPResponseCodes::HTTP_UNAUTHORIZED,
            json_encode(
                '' !== $passtoken
                    ? [
                        'error' => _('The API token is not valid.'),
                        'code' => 'auth.token_invalid'
                    ]
                    : [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
            )
        );
    }
    /**
     * Reads a $_SERVER value, preferring filter_input.
     *
     * filter_input(INPUT_SERVER) reads the SAPI's original request table,
     * not the live $_SERVER array. Keys PHP synthesises after startup --
     * PHP_AUTH_USER/PHP_AUTH_PW among them -- can therefore come back null
     * under FPM even though $_SERVER holds them. Falling back to $_SERVER
     * is the only way to see them reliably; the value is treated as
     * untrusted either way (see _basicAuthCredentials).
     *
     * @param string $key The $_SERVER key to read.
     *
     * @return string
     */
    private static function _serverVar($key)
    {
        $val = filter_input(INPUT_SERVER, $key);
        if ($val === null || $val === false) {
            $val = $_SERVER[$key] ?? '';
        }
        return (string)$val;
    }
    /**
     * Reads one request header from the server table, trimmed.
     *
     * The one reader of the write-safety headers (If-Match, If-None-Match,
     * Idempotency-Key). filter_input(INPUT_SERVER) reads the SAPI's original
     * table and does not see a value set at run time, so $_SERVER is the
     * fallback.
     *
     * @param string $key The $_SERVER key, e.g. HTTP_IF_MATCH.
     *
     * @return string|null The trimmed value, or null when the request sent
     *                     no such header. A header sent blank is '', so a
     *                     caller can tell the two apart.
     */
    public static function requestHeader($key)
    {
        $value = filter_input(INPUT_SERVER, $key);
        if (null === $value || false === $value) {
            if (!array_key_exists($key, $_SERVER)) {
                return null;
            }
            $value = $_SERVER[$key];
        }

        return trim((string)$value);
    }
    /**
     * Refuses the request with an error body that names a code, and ends it.
     *
     * The one builder of a hand-made refusal in the write-safety classes
     * (ETag, Idempotency, RateLimit) and Route::_requirePrecondition(). Each
     * extra header is sent only while headers can still be sent, so a refusal
     * that comes late never turns into a warning.
     *
     * @param int      $status  The status.
     * @param string   $code    The problem code.
     * @param string   $text    The message.
     * @param string[] $headers Extra header lines, e.g. 'Retry-After: 1'.
     *
     * @return void
     */
    public static function refuse($status, $code, $text, array $headers = [])
    {
        if (!headers_sent()) {
            foreach ($headers as $line) {
                header($line);
            }
        }
        self::sendResponse(
            $status,
            json_encode(['error' => $text, 'code' => $code])
        );
    }
    /**
     * Resolves HTTP basic auth credentials for the current request.
     *
     * PHP only populates PHP_AUTH_USER/PHP_AUTH_PW when the Authorization
     * header actually reaches it. Under FastCGI it does not arrive on its
     * own: nginx passes only the fastcgi_params whitelist, and Apache's
     * proxy_fcgi strips it unless CGIPassAuth/SetEnvIf puts it back. FOG's
     * installer now emits that config, but every install that predates the
     * fix still has webserver config without it, and those must keep
     * working without a reinstall -- so decode the header ourselves when
     * PHP_AUTH_USER is absent.
     *
     * REDIRECT_HTTP_AUTHORIZATION is checked too: the Apache vhost rewrites
     * /fog/* into /fog/api/index.php, and Apache prefixes REDIRECT_ onto
     * environment variables that survive an internal redirect.
     *
     * This only recovers a credential the client already sent. It is not a
     * second way in: the caller still has to clear passwordValidate() and
     * the uAllowAPI test below.
     *
     * @return array The username and password, empty strings if absent.
     */
    private static function _basicAuthCredentials()
    {
        $user = self::_serverVar('PHP_AUTH_USER');
        if ($user !== '') {
            return [$user, self::_serverVar('PHP_AUTH_PW')];
        }
        $keys = [
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION'
        ];
        foreach ($keys as $key) {
            $header = trim(self::_serverVar($key));
            if (stripos($header, 'basic ') !== 0) {
                continue;
            }
            // strict base64 decode: a malformed header is not a credential.
            $decoded = base64_decode(substr($header, 6), true);
            if ($decoded === false || strpos($decoded, ':') === false) {
                continue;
            }
            // Split on the first colon only -- colons are legal in a
            // password, but not in a username.
            return explode(':', $decoded, 2);
        }
        return ['', ''];
    }
    /**
     * Reads an RFC 6750 Bearer credential from the Authorization header.
     *
     * The value is an APIToken -- a `fog_`-prefixed string shown once at
     * creation -- sent EXACTLY as issued, with no encoding applied.
     *
     * It is deliberately not base64, and this is the one place the two token
     * systems visibly differ. users.uAPIToken is base64 in its header
     * because the UI displays it that way and always has. An APIToken is
     * displayed once, by us, so the string the user copies can simply be the
     * string the server wants -- there is nothing to encode and nothing to
     * get wrong. Since Bearer accepts only APITokens (ADR 0027), no
     * ambiguity arises from the two spellings.
     *
     * REDIRECT_HTTP_AUTHORIZATION is read for the reason _basicAuthCredentials
     * explains -- under FastCGI the Authorization header does not arrive on
     * its own, and Apache prefixes REDIRECT_ onto what survives the vhost's
     * internal rewrite. That plumbing is why Bearer needs no new webserver
     * config: it rides the header basic auth already had to recover by hand.
     *
     * Public because service/content.php (ADR 0046) reads its own token with
     * the same parse: the scheme is case-insensitive (RFC 7235).
     *
     * @return string|null The decoded token, or null when no Bearer
     *                     credential was presented at all. An empty string
     *                     means the Bearer scheme was named with no token:
     *                     the scheme still decides the request (a 401, no
     *                     fall-through to the other schemes), but nothing is
     *                     audited or counted.
     */
    public static function bearerCredential()
    {
        $keys = [
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION'
        ];
        foreach ($keys as $key) {
            $header = trim(self::_serverVar($key));
            if (stripos($header, 'bearer') !== 0) {
                continue;
            }
            $rest = substr($header, 6);
            // The scheme must be followed by whitespace or by nothing at all.
            // 'Bearertoken' is not a Bearer credential and must fall through
            // to the other schemes; a bare 'Bearer' with no value IS one --
            // it is what a client that built the header from an unset config
            // value sends, and answering 401 tells them that, where falling
            // through answers 403 about a server token they never heard of.
            if ('' !== $rest && !preg_match('/^\s/', $rest)) {
                continue;
            }
            // Returned as sent. An empty value is still an ATTEMPT -- ''
            // rather than null -- so the caller refuses it instead of
            // falling through to another scheme.
            return trim($rest);
        }
        return null;
    }
    /**
     * Whether the request carries an API credential of any type.
     *
     * The plain-HTTP gate on /api/v1 reads this, so one test covers every
     * credential the router accepts: a Bearer token (a bare `Bearer` too,
     * as bearerCredential() counts it), Basic auth, and either legacy
     * header. It reads the headers as sent, not decoded: a value that does
     * not decode still crossed the network in clear text. A blank header is
     * not a credential. It never reads the database, so a refusal still
     * looks up nothing. A session cookie is _presentsSession()'s.
     *
     * @return bool
     */
    private static function _presentsApiCredential()
    {
        if (null !== self::bearerCredential()) {
            return true;
        }
        foreach (['HTTP_FOG_API_TOKEN', 'HTTP_FOG_USER_TOKEN', 'PHP_AUTH_USER', 'PHP_AUTH_PW'] as $key) {
            if ('' !== trim(self::_serverVar($key))) {
                return true;
            }
        }
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (1 === preg_match('/^basic(\s|$)/i', trim(self::_serverVar($key)))) {
                return true;
            }
        }

        return false;
    }
    /**
     * Whether the request carries a PHP session cookie.
     *
     * The plain-HTTP gate on /api/v1 reads this. It reads the cookie name
     * only and never loads the session, so a refusal starts no session and
     * writes no audit row. An empty cookie is not a session, as init.php
     * counts it.
     *
     * @return bool
     */
    private static function _presentsSession()
    {
        return '' !== (string)($_COOKIE[session_name()] ?? '');
    }
    /**
     * A legacy token header, base64-decoded and trimmed.
     *
     * The one reader of fog-api-token and fog-user-token, so the credential
     * tests and the failed sign-in identity decode the same bytes.
     *
     * @param string $server The $_SERVER key, e.g. HTTP_FOG_API_TOKEN.
     *
     * @return string '' when the header is absent.
     */
    private static function _headerToken($server)
    {
        return trim(
            base64_decode((string)filter_input(INPUT_SERVER, $server))
        );
    }
    /**
     * The identities a request presents, for the failed sign-in limit.
     *
     * Read from the request headers alone, with no database lookup, and
     * computed ONCE per request (the constructor stores the result in
     * $_identities), so the gate and every failure count read the same
     * values and cannot disagree. A Bearer token decides the request alone
     * (_testBearer does not test the legacy schemes), so it is the only
     * identity when present. Otherwise each legacy credential that is
     * present is an identity of its own, keyed `api-token`, `user-token`
     * and `basic`: a request can carry all three, and each one that fails is
     * counted in its own bucket (see _failIdentity).
     *
     * Passwords are capped per address and account name: the `basic` bucket
     * is the same for every request that names that account, whatever other
     * headers it carries. Tokens are NOT capped per guess, since each guess
     * is its own bucket. That is accepted: a Bearer token and a user token
     * are 512-bit random values (createSecToken), so guessing one is
     * impractical, and fog-api-token is one server-wide value that
     * authenticates nobody alone (it must pair with a user token or a
     * basic-auth password, and those are capped or unguessable).
     *
     * The basic name is normalized to match what the `uName` lookup in
     * passwordValidate() treats as one account on a utf8mb3_general_ci
     * column: trailing spaces are dropped and case is folded. Accents are
     * folded too when the intl extension is loaded (Normalizer); FOG does
     * not require intl, so without it `admín` and `admin` keep two buckets.
     * RateLimit stores only a hash of each value.
     *
     * @return array The identity of each presented credential, keyed
     *               `bearer`, or `api-token`, `user-token` and `basic`;
     *               or `oauth` alone on the token endpoint.
     *               Empty when nothing was presented.
     */
    private static function _presentedIdentities()
    {
        // ADR 0054 D7: the token endpoint's own identity kind, `oauth`:
        // the client id the request presents, from the Basic header or the
        // body. It is the only identity there, because the endpoint reads no
        // other credential, and OAuthToken::handle() is what reads it (this
        // route is unauthenticated, so the gate below never does).
        if (self::$_oauthTokenPath) {
            $identity = OAuthToken::identity(self::_oauthTokenRequest());
            return '' === $identity ? [] : ['oauth' => $identity];
        }
        $bearer = self::bearerCredential();
        if (null !== $bearer && '' !== $bearer) {
            return ['bearer' => 'bearer:' . $bearer];
        }
        $out = [];
        $apitoken = self::_headerToken('HTTP_FOG_API_TOKEN');
        if ('' !== $apitoken) {
            $out['api-token'] = 'api-token:' . $apitoken;
        }
        $usertoken = self::_headerToken('HTTP_FOG_USER_TOKEN');
        if ('' !== $usertoken) {
            $out['user-token'] = 'user-token:' . $usertoken;
        }
        list($authUser, $authPass) = self::_basicAuthCredentials();
        // A password with no user name is still an attempt (_testAuth counts
        // it), so it is the identity `basic:` with an empty name.
        if ('' !== $authUser || '' !== $authPass) {
            $name = mb_strtolower(rtrim($authUser, ' '), 'UTF-8');
            if (class_exists('Normalizer')) {
                $folded = \Normalizer::normalize($name, \Normalizer::FORM_D);
                if (is_string($folded)) {
                    $stripped = preg_replace('/\p{Mn}+/u', '', $folded);
                    $name = is_string($stripped) ? $stripped : $name;
                }
            }
            $out['basic'] = 'basic:' . $name;
        }

        return $out;
    }
    /**
     * The identity to count a failure against, from the one computed for
     * this request. '' (nothing is counted) when that credential was not
     * presented.
     *
     * @param string $kind bearer, api-token, user-token, basic or oauth.
     *
     * @return string
     */
    private static function _failIdentity($kind)
    {
        return self::$_identities[$kind] ?? '';
    }
    /**
     * Test Bearer authentication.
     *
     * The ONLY credential accepted here is an APIToken (ADR 0027): a 512-bit
     * CSPRNG secret, stored hashed, shown once, individually revocable. It
     * stands on its own, so a Bearer request does NOT additionally need the
     * server-wide fog-api-token. HTTP basic auth still does: its credential
     * is a human-chosen password, and that server-wide gate is the only
     * thing keeping every FOG password from being a standalone API
     * credential. The asymmetry is deliberate, and it is also forced -- one
     * Authorization header carries one credential, so the legacy two-header
     * pair has no Bearer spelling.
     *
     * users.uAPIToken is NOT accepted here, in any encoding. #1324 shipped
     * an interim shape that did accept it; that is withdrawn deliberately
     * rather than by oversight. It stays plaintext in the database and
     * visible in the UI, which is exactly what a Bearer credential must not
     * be -- so the two are separate credentials with separate properties,
     * not two spellings of one. uAPIToken keeps working unchanged as
     * fog-user-token beside fog-api-token, so nothing has to migrate.
     *
     * Once a Bearer credential is PRESENTED it decides the request. Falling
     * through to the other schemes would let a bad Bearer plus good legacy
     * headers still authenticate, which no real client does and which makes
     * a failure impossible to reason about from the status code.
     *
     * @return bool Whether the request authenticated. False means no Bearer
     *              credential was offered -- a presented one that failed
     *              does not return at all.
     */
    private static function _testBearer()
    {
        $token = self::bearerCredential();
        if (null === $token) {
            return false;
        }
        $reason = null;
        $row = APIToken::lookup($token, $reason);
        if (null !== $row) {
            // Bind the token's owner as the acting user so role-based
            // authorization applies, exactly as the fog-user-token path does.
            $user = new User((int)$row->get('userID'));
            self::$FOGUser = $user;
            // ADR 0052: the token's scope list narrows the owner's
            // permissions for this request. NULL narrows nothing.
            // ADR 0054 D3: a token an OAuth client issued carries the flag
            // that Authorization::can() reads to refuse the credential-
            // management nodes. Set here from the row, per request.
            TokenScope::bind(
                (int)$user->get('id'),
                $row->scopes(),
                (int)$row->get('clientID') > 0
            );
            self::$_bearerPrincipal = 'b:' . substr(APIToken::hashToken($token), 0, 32);
            self::$_bearerTokenID = (int)$row->get('id');
            return true;
        }
        // Presented and refused. Recorded for the same reason the
        // fog-user-token rejection is, and the presented token is NOT
        // written down -- a rejected credential is still a credential,
        // which is the mistake #1261/#1262 fixed in the SQL fault log.
        //
        // No subject: a refused token resolved to no owner, by definition of
        // having been refused. Naming the account whose DISABLED token was
        // tried would be useful, but it would mean a second lookup path that
        // reports why a credential failed, and that is an oracle. "A bearer
        // token was refused" is the honest fact.
        //
        // A bare "Bearer" header carries no token. It is not a presented
        // credential, so it writes no audit row and never counts toward the
        // failed sign-in limit -- the rule _testToken() applies to an absent
        // header. Auditing it would let one IP add audit rows without limit,
        // because nothing counts it toward the 429.
        if ('' !== $token) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    'authSource' => 'bearer',
                    'renderable' => 1
                ]
            );
            RateLimit::authFailed(self::_failIdentity('bearer'));
        }
        if ('expired' === $reason) {
            // Same audit row and failure count as any refused token. Only
            // the answer differs: a client can tell "renew it" from "wrong".
            self::refuse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                'auth.token_expired',
                _('The bearer token expired.'),
                [
                    'WWW-Authenticate: Bearer error="invalid_token", '
                    . 'error_description="The access token expired"'
                ]
            );
        }
        self::sendResponse(
            HTTPResponseCodes::HTTP_UNAUTHORIZED,
            json_encode(
                [
                    'error' => _('The bearer token is not valid.'),
                    'code' => 'auth.token_invalid'
                ]
            )
        );
    }
    /**
     * Test authentication.
     *
     * @return void
     */
    private static function _testAuth()
    {
        $usertoken = self::_headerToken('HTTP_FOG_USER_TOKEN');
        $pwtoken = (new User())
            ->set('token', $usertoken)
            ->load('token');
        if ($pwtoken->isValid() && $pwtoken->get('api')) {
            // Bind the token's owner as the acting user so role-based
            // authorization applies to token-authenticated requests.
            self::$FOGUser = $pwtoken;
            return;
        }
        // A user token was PRESENTED and did not work. Falling through to
        // basic auth is correct -- a client may send neither, or both --
        // but the rejection is a fact, and until now it left no trace at
        // all. Only recorded when something was actually presented: an
        // empty header is not an attempt.
        if ('' !== $usertoken) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    // The token is a credential and is not written down. If
                    // it resolved to an account at all, that account's name
                    // is the fact worth keeping; if it did not, there is
                    // nothing to say beyond "a token was refused".
                    'subjectID' => (int)$pwtoken->get('id'),
                    'subjectLabel' => (string)$pwtoken->get('name'),
                    'authSource' => 'user-token',
                    'renderable' => 1
                ]
            );
        }
        list($authUser, $authPass) = self::_basicAuthCredentials();
        $auth = self::$FOGUser->passwordValidate(
            $authUser,
            $authPass
        );
        if (!$auth) {
            // Counts only when a credential was presented: a user token (the
            // audit row above) or a basic-auth user or password. A request
            // that sent none of them is a 401 but not an attempt. Each
            // credential that failed counts in its own bucket: the user
            // token was rejected (or the request would have returned above),
            // and the basic credential failed here. So a password guess
            // always reaches its account's bucket, whatever token it carries.
            // A password with no user name counts as the bucket `basic:`.
            if ('' !== $usertoken) {
                RateLimit::authFailed(self::_failIdentity('user-token'));
            }
            if ('' !== $authUser || '' !== $authPass) {
                RateLimit::authFailed(self::_failIdentity('basic'));
            }
            self::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(
                    [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
                )
            );
        }
        // passwordValidate() proves the credential; it says nothing about
        // whether this account may use the API. The token branch above
        // tests uAllowAPI, so without the same test here turning "Allow
        // API" off left basic auth as an unaffected way in.
        //
        // Reloading also gives the acting user a fully populated object,
        // matching what the token branch binds -- passwordValidate() only
        // fills in id, name and type on the object it was called against.
        $apiUser = new User((int)self::$FOGUser->get('id'));
        if (!$apiUser->isValid() || !$apiUser->get('api')) {
            // A correct password for an account that may not use the API.
            // Distinct from a bad credential and worth telling apart: this
            // one says somebody's real credential is being used somewhere
            // it is not meant to be.
            Audit::record(
                [
                    'type' => Audit::API_DENIED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    'subjectID' => (int)$apiUser->get('id'),
                    'subjectLabel' => (string)self::$FOGUser->get('name'),
                    'createdBy' => (string)self::$FOGUser->get('name'),
                    'authSource' => 'basic',
                    'renderable' => 1
                ]
            );
            RateLimit::authFailed(self::_failIdentity('basic'));
            self::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(
                    [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
                )
            );
        }
        self::$FOGUser = $apiUser;
    }
    /**
     * Sends the response code through break head as needed.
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
     *
     * @return void
     */
    public static function sendResponse($code, $msg = false)
    {
        // The router is the HTTP boundary and is entitled to end the response:
        // breakHead() sets the status and exits. That is still exactly what
        // happens for every caller that reaches here normally.
        //
        // It is the wrong answer below that boundary, and this is called from
        // well below it -- eleven classes under lib/service back the CLI
        // daemons, where the exit ends the daemon process after writing an
        // HTTP status line to stdout, and the client endpoints, where a
        // non-2xx is invisible to the client and reads as a transport failure
        // rather than an answer. multicasttask.class.php already carries a
        // hand-rolled guard against exactly this (see #907); it had to
        // duplicate indiv()'s own validity test to avoid calling it.
        //
        // So when a getX() result wrapper is on the stack, report the failure
        // as an exception and let the caller decide. Those callers can catch
        // and log; they cannot un-exit. See ADR 0011.
        //
        // The guard lives here rather than in the individual catch blocks
        // because this is the single choke point -- 44 call sites in this
        // class funnel through it, and paths like getsearchbody() end the
        // response without ever reaching listem()'s own catch.
        if (self::$_rethrowDepth > 0) {
            $message = is_string($msg) && $msg !== '' ? $msg : (string)$code;
            Problem::noteThrown((int)$code, $message);
            throw new \RuntimeException($message, (int)$code);
        }
        // The gate could only say the action was ALLOWED. Whether it then
        // worked is known here, and "allowed, and it failed" is a different
        // fact from "allowed" -- particularly to somebody reading the trail
        // to find out why a change did not stick (ADR 0021 merge 4).
        //
        // 401 and 403 are excluded because they are already recorded, as
        // denials, by the gate and by the token tests. Re-marking them would
        // overwrite the row that says somebody was turned away with one that
        // says something went wrong. markOutcome() refuses that anyway; this
        // is the same rule stated where a reader will look for it.
        //
        // A refusal inside PDODB::transaction() ends the request with exit
        // and leaves it open. Roll it back for every error, 401 and 403
        // included, or a write after this point (the audit outcome, the
        // idempotency record) is discarded with it.
        // self::$DB is null on a path with no database connection.
        if ((int)$code >= 400 && self::$DB instanceof PDODB) {
            self::$DB->rollBackOpen();
        }
        if ((int)$code >= 400
            && !in_array(
                (int)$code,
                [
                    HTTPResponseCodes::HTTP_UNAUTHORIZED,
                    HTTPResponseCodes::HTTP_FORBIDDEN
                ],
                true
            )
        ) {
            // The code and the message are both in hand here and both used
            // to be dropped, so every `failed` row in the trail read
            // "something went wrong" with no way to find out what. A delete
            // of an id that is already gone and a delete that hit a
            // constraint are the same row without this.
            $why = 'HTTP ' . (int)$code;
            if (is_string($msg) && '' !== $msg) {
                $why .= ': ' . $msg;
            }
            Audit::markOutcome(Audit::FAILED, $why);
        }
        // ADR 0049: every REST error body is a problem document that keeps
        // the legacy keys. Built here, after the re-raise above and after the
        // audit row, so both still see the body the call site built. The
        // fog-agent channel keeps its own shape (ADR 0049 section 3).
        $contentType = 'application/json';
        if ((int)$code >= 400 && !Problem::isAgentRoute()) {
            $problem = Problem::build((int)$code, $msg);
            // Strict mode can change the status (406 to 422, 403 to 404).
            $code = $problem['status'];
            $msg = json_encode(
                $problem,
                JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
            );
            $contentType = Problem::contentType();
        }
        // A request that owns an Idempotency-Key stores the answer now: the
        // problem body is built, and nothing changes it after this line.
        // No-op for every other request.
        Idempotency::finish((int)$code, (string)$msg, $contentType);
        HTTPResponseCodes::breakHead(
            $code,
            $msg,
            $contentType
        );
    }
    /**
     * Ends the response for an exception caught in a route handler.
     *
     * DEC-5. Every one of these catches used to answer HTTP 406 and discard
     * the code the inner failure chose. Over plain HTTP that was invisible:
     * the inner sendResponse() exits inside breakHead(), so the wire status
     * was whatever that inner call picked and the catch never ran. Under a
     * getX()/asValue() result wrapper it is not -- there sendResponse()
     * throws rather than exiting (see above), the catch below it does run,
     * and a caller reading through the wrapper saw 406 for a refusal the
     * source raised as 400.
     *
     * So re-raise the inner code when it is one, and keep 406 for everything
     * else. "Is one" means 400-599 and nothing wider: a PDOException carries
     * a SQLSTATE ('42S22'), which casts to a plausible-looking 42, and a
     * hand-thrown Exception defaults to 0.
     *
     * ADR 0049 rule 5: a \PDOException and a PHP \Error are internal at any
     * status. Their text goes to the server log and the body carries the
     * generic sentence and a code. The callers still catch \Exception, so an
     * \Error reaches here only from a caller that widens its catch.
     *
     * @param \Throwable $e The caught exception.
     *
     * @return void
     */
    private static function _sendCaught(\Throwable $e)
    {
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_NOT_ACCEPTABLE;
        }
        if ($e instanceof \PDOException || $e instanceof \Error) {
            Problem::logInternal($e, '_sendCaught');
            // The versioned prefix would turn a 406 into a 422. This is not a
            // refusal, so it goes out as the 500 it is.
            if (Problem::$strict) {
                $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            }
            self::sendResponse(
                $code,
                Problem::internalBody(
                    $e instanceof \PDOException
                        ? 'server.database'
                        : 'server.internal'
                )
            );
            return;
        }
        // JSON, not the bare message. breakHead() echoes whatever it is
        // given under a Content-Type of application/json, so a plain string
        // arrives as a body no client can parse: jQuery leaves responseJSON
        // undefined, notifyFromAPI() falls into its unreadable-response
        // guard, and every one of the nineteen catches in this class draws
        // "The server answered 406 with no readable message" over a message
        // that was right there.
        //
        // `error` rather than `msg` is the shape the rest of the router
        // already emits -- five sendResponse() call sites build exactly this
        // -- and it is what the DataTables error handler reads first
        // (fog.common.js, xhr.responseJSON.error). It is also what makes the
        // toast red: notifyFromAPI() types a body carrying `msg` as a
        // SUCCESS, which is the wrong color for anything reaching here.
        //
        // Encoded here rather than in sendResponse() for two reasons. Six
        // callers already pass their own encoded body and would be
        // double-encoded. And sendResponse() re-raises rather than emitting
        // when a result wrapper is on the stack (ADR 0011): encoding there
        // would wrap every re-raise, including the inner ones that carry a
        // plain sentence and are handled in this class rather than sent, so
        // a daemon reading a failure through asValue() would get a JSON
        // document where it used to get the reason. Anything that reaches
        // THIS function is on its way out as a response, which is the point
        // at which a body is the right shape.
        // ...unless the message IS already an encoded body. sendResponse()
        // re-raises rather than emitting when a result wrapper is on the
        // stack (ADR 0011), and it does that by putting the BODY into a
        // RuntimeException's MESSAGE. So an inner refusal that built its own
        // JSON -- _assertFilterKeys() sends {error, valid} -- arrives here
        // as a message that is really a document, and wrapping it again
        // buries the structure inside a string: the caller then sees
        // {"error":"{\"error\":...,\"valid\":[...]}"} and every field
        // below `error` is gone.
        //
        // Decided on SHAPE, not by guessing from content: a body built by
        // this class is a JSON *object*, and a human-readable sentence never
        // decodes to an array. A message that happens to be "404" decodes to
        // an int and is still wrapped, which is correct.
        // JSON_INVALID_UTF8_SUBSTITUTE because json_encode() returns FALSE
        // on a byte sequence it cannot represent, and sendResponse() reads
        // false as "send no body" -- so a message carrying one raw byte
        // would be dropped entirely, which is worse than the bare string
        // this replaces. A database error quoting a binary column value is
        // exactly how that arrives. The flag substitutes U+FFFD for the bad
        // bytes and keeps the rest of the sentence.
        $body = $e->getMessage();
        $decoded = json_decode($body, true);
        // Row 75: a handler's own 403 for a scope its token lacks. Not
        // while re-entered (getList/getItem/asValue): sendResponse() then
        // throws, and the outer caller may answer something else.
        if (HTTPResponseCodes::HTTP_FORBIDDEN === $code
            && $e instanceof ScopeMissException
            && 0 === self::$_rethrowDepth
        ) {
            Authorization::sendScopeHeader($e->getScope());
        }
        self::sendResponse(
            $code,
            is_array($decoded)
                ? $body
                : json_encode(
                    ['error' => $body],
                    JSON_INVALID_UTF8_SUBSTITUTE
                )
        );
    }
    /**
     * _sendCaught() for a route with no :class segment that names one object.
     *
     * A 404 from the object's own lookup answers the not-found body of that
     * class, the one an out-of-scope object gets on the versioned prefix.
     * Without the class the emitter could only call it a missing route.
     *
     * @param \Throwable $e     The caught exception.
     * @param string     $class The class of the object the route names.
     *
     * @return void
     */
    private static function _sendCaughtFor(\Throwable $e, $class)
    {
        if (HTTPResponseCodes::HTTP_NOT_FOUND === (int)$e->getCode()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound($class)
            );
        }
        self::_sendCaught($e);
    }
    /**
     * Ends the response for a \RuntimeException from an agent admin route.
     *
     * The exception's own 4xx/5xx code is the status; anything else is a 500.
     * A 5xx text goes to the log first, because the emitter redacts it
     * (ADR 0049 rule 5) and the text can carry a helper's raw output.
     *
     * @param \RuntimeException $e The caught exception.
     *
     * @return void
     */
    private static function _sendRuntime(\RuntimeException $e)
    {
        $code = (int)$e->getCode();
        if ($code < 400 || $code > 599) {
            $code = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if ($code >= 500) {
            Problem::logInternal($e, 'agent admin route');
        }
        self::sendResponse(
            $code,
            json_encode(['error' => $e->getMessage()])
        );
    }
    /**
     * _sendCaught() for a write that runs in a transaction. A statement the
     * database refuses throws there, where it used to fail the save(), and
     * that answered 500. It still does (#3392).
     *
     * @param \Throwable $e The caught exception.
     *
     * @return void
     */
    private static function _sendWriteCaught(\Throwable $e)
    {
        if (!$e instanceof \PDOException) {
            self::_sendCaught($e);
            return;
        }
        Problem::logInternal($e, '_sendWriteCaught');
        self::sendResponse(
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            Problem::internalBody('server.database')
        );
    }
    /**
     * Answers with every preference the calling user holds.
     *
     * @return void
     */
    public static function userprefs()
    {
        $prefs = (new UserPrefManager())->fetchAll(
            (int)self::$FOGUser->get('id')
        );
        // The document says `prefs` is an object (key => value). PHP encodes
        // an empty map as [], so a user with no preference got an array. v1
        // sends {}. The unversioned answer stays as it was.
        if (Problem::$strict && !count((array)$prefs)) {
            $prefs = new \stdClass();
        }
        self::$data = [
            'prefs' => $prefs,
            'msg' => _('success')
        ];
    }
    /**
     * The permission that governs GLOBAL saved filters.
     *
     * Private filters, and filters shared with named people, need no
     * permission at all: they reach only the person who made them and the
     * people they named, and the route derives the actor from the session.
     * A GLOBAL filter puts an entry in EVERY user's picker on that grid, so
     * it is the one operation that is an administrative act.
     *
     * @param string $action create, edit or delete.
     *
     * @return bool
     */
    private static function _mayManageGlobalFilters($action)
    {
        return Authorization::can('savedfilter.' . $action);
    }
    /**
     * Lists the caller's saved filters for one grid, or saves one.
     *
     * @return void
     */
    public static function savedfilters()
    {
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            // Same fail-closed stance as userpref(): unreachable, because the
            // router authenticates first, but acting as user 0 would pool
            // every anonymous write into one shared pile.
            self::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );

            return;
        }
        $manager = new SavedFilterManager();
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ('GET' === $method) {
            self::$data = [
                'table' => (string)filter_input(INPUT_GET, 'table'),
                'filters' => $manager->listFor(
                    $userID,
                    (string)filter_input(INPUT_GET, 'table')
                ),
                // So the client knows whether to offer the "everyone" option
                // at all, rather than offering it and failing on save.
                'mayShareGlobally' => self::_mayManageGlobalFilters('create'),
                'msg' => _('success')
            ];
            // /api/v1 types `modified` as a list types a datetime
            // (scorecard row 13).
            self::_armV1(
                'savedfilters',
                'savedfilter',
                ['modified' => 'sfModifiedTime'],
                'savedFilters'
            );

            return;
        }
        $body = self::_jsonBody();
        $global = !empty($body['global']);
        list($ok, $error, $status) = $manager->store(
            $userID,
            (string)($body['table'] ?? ''),
            (string)($body['name'] ?? ''),
            (string)($body['value'] ?? ''),
            $global,
            self::_mayManageGlobalFilters('create')
        ) + [2 => null];
        if (!$ok) {
            $code = null !== $status
                ? $status
                : ($global && !self::_mayManageGlobalFilters('create')
                    ? HTTPResponseCodes::HTTP_FORBIDDEN
                    : HTTPResponseCodes::HTTP_BAD_REQUEST);
            self::_filterScopeHeader($code, 'create');
            self::sendResponse($code, json_encode(['error' => $error]));

            return;
        }
        self::$data = [
            'filters' => $manager->listFor(
                $userID,
                (string)($body['table'] ?? '')
            ),
            'msg' => _('success')
        ];
        self::_armV1(
            'savedfilters',
            'savedfilter',
            ['modified' => 'sfModifiedTime'],
            'savedFilters'
        );
    }
    /**
     * Reads, renames, re-shares or deletes one saved filter.
     *
     * @param int $id the filter
     *
     * @return void
     */
    public static function savedfilter($id)
    {
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );

            return;
        }
        $manager = new SavedFilterManager();
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ('GET' === $method) {
            $filter = $manager->fetch((int)$id, $userID);
            if (!$filter) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    json_encode(['error' => _('No such filter')])
                );

                return;
            }
            self::$data = [
                'id' => (int)$filter['sfID'],
                'name' => (string)$filter['sfName'],
                'value' => (string)($filter['sfValue'] ?? ''),
                'global' => null === $filter['sfUserID'],
                // null when the caller does not own it. Being shared WITH a
                // filter does not entitle you to see who else it went to.
                'shares' => $manager->shares(
                    (int)$id,
                    $userID,
                    self::_mayManageGlobalFilters('edit')
                ),
                'msg' => _('success')
            ];

            return;
        }
        if ('DELETE' === $method) {
            list($ok, $error, $status) = $manager->remove(
                (int)$id,
                $userID,
                self::_mayManageGlobalFilters('delete')
            ) + [2 => null];
            if (!$ok) {
                self::_filterDenied($error, $status, 'delete');

                return;
            }
            self::$data = ['id' => (int)$id, 'msg' => _('success')];

            return;
        }
        $body = self::_jsonBody();
        $mayGlobal = self::_mayManageGlobalFilters('edit');
        // A PUT may carry either half, or both. Absent is not empty: a body
        // with no `shares` key must leave the share list alone, while one
        // carrying an empty list means "shared with nobody" and has to clear
        // it. Reading them the same way would make renaming a filter silently
        // unshare it.
        if (array_key_exists('name', $body)) {
            list($ok, $error, $status) = $manager->rename(
                (int)$id,
                $userID,
                (string)$body['name'],
                $mayGlobal
            ) + [2 => null];
            if (!$ok) {
                self::_filterDenied($error, $status, 'edit');

                return;
            }
        }
        if (array_key_exists('shares', $body)) {
            list($ok, $error, $status) = $manager->setShares(
                (int)$id,
                $userID,
                (array)$body['shares'],
                $mayGlobal
            ) + [2 => null];
            if (!$ok) {
                self::_filterDenied($error, $status, 'edit');

                return;
            }
        }
        self::$data = ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * The users, groups and roles a filter can be shared with.
     *
     * Each section is gated on that entity's own view permission and omitted
     * entirely when the caller lacks it, so this route can disclose nothing
     * they could not already list through /user, /usergroup or /role. A
     * caller who holds none of the three gets three empty lists and can still
     * save private filters -- there is simply nobody they may name. The users
     * and groups are only those of the caller's sites (#3414).
     *
     * @return void
     */
    public static function savedfiltertargets()
    {
        $sets = [
            'users' => ['users', 'uId', 'uName'],
            'groups' => ['userGroups', 'ugID', 'ugName'],
            'roles' => ['roles', 'rID', 'rName']
        ];
        $out = [];
        foreach ($sets as $key => $spec) {
            list($table, $idCol, $nameCol) = $spec;
            $out[$key] = [];
            if (!Authorization::can(SavedFilterManager::TARGET_PERMISSIONS[$key])) {
                continue;
            }
            $where = SavedFilterManager::targetWhere($key, $table, $idCol);
            $rows = self::$DB
                ->query(
                    sprintf(
                        'SELECT `%s`, `%s` FROM `%s`%s ORDER BY `%s` ASC',
                        $idCol,
                        $nameCol,
                        $table,
                        null === $where ? '' : ' WHERE ' . $where,
                        $nameCol
                    )
                )
                ->fetch('', 'fetch_all')
                ->get();
            // get() is false on a failed query; (array)false is [false], a
            // phantom id-0 row. `?: []` reads it as no rows.
            foreach (($rows ?: []) as $row) {
                $out[$key][] = [
                    'id' => (int)$row[$idCol],
                    'name' => (string)$row[$nameCol]
                ];
            }
        }
        self::$data = $out + ['msg' => _('success')];
    }
    /**
     * Answers a refused filter mutation.
     *
     * 404 and 403 say different things and the manager already decided which:
     * "no such filter" covers both a row that is absent and one belonging to
     * somebody else, deliberately, so that an id cannot be used to probe for
     * other people's filters. Only the global case is a true 403, and it is
     * safe to admit because the filter is visible to the caller anyway.
     *
     * @param string   $error  the manager's message
     * @param int|null $status the manager's status, or null to derive it
     * @param string   $action create, edit or delete, for the scope header
     *
     * @return void
     */
    private static function _filterDenied($error, $status, $action)
    {
        $code = null !== $status ? $status : (false === stripos($error, 'everyone')
            ? HTTPResponseCodes::HTTP_NOT_FOUND
            : HTTPResponseCodes::HTTP_FORBIDDEN);
        self::_filterScopeHeader($code, $action);
        self::sendResponse($code, json_encode(['error' => $error]));
    }
    /**
     * A saved filter 403 a token's scope list caused names the scope (row 75).
     *
     * @param int    $code   the status about to be sent
     * @param string $action create, edit or delete
     *
     * @return void
     */
    private static function _filterScopeHeader($code, $action)
    {
        if (HTTPResponseCodes::HTTP_FORBIDDEN !== (int)$code) {
            return;
        }
        Authorization::sendScopeHeader(
            Authorization::scopeMissFor('savedfilter.' . $action)
        );
    }
    /**
     * The request body, decoded, for the routes that take JSON.
     *
     * A body over MAX_DECOMPRESSED_BODY reads as empty, compressed or plain.
     *
     * @return array
     */
    private static function _jsonBody()
    {
        // One byte past the limit, so a body over it is seen.
        $raw = (string)file_get_contents('php://input', false, null, 0, self::MAX_DECOMPRESSED_BODY + 1);
        if (strlen($raw) > self::MAX_DECOMPRESSED_BODY) {
            return [];
        }
        if ('gzip' === strtolower((string)($_SERVER['HTTP_CONTENT_ENCODING'] ?? ''))
            && '' !== $raw
        ) {
            $raw = self::_gunzip($raw);
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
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
     * Decompresses a gzip request body, or returns nothing.
     *
     * Returning '' rather than a truncated body is the point: a body cut
     * off at the limit could still parse as valid JSON describing a
     * different, smaller request, and the caller would never know it had
     * been trimmed. Empty decodes to no request at all, which every route
     * here already handles.
     *
     * @param string $raw the compressed body
     *
     * @return string the decoded body, or '' if it could not be read
     */
    private static function _gunzip($raw)
    {
        if (!function_exists('gzdecode')) {
            return '';
        }
        // One byte past the limit, so an oversized body is detectable
        // rather than silently arriving at exactly the cap.
        $out = @gzdecode($raw, self::MAX_DECOMPRESSED_BODY + 1);
        if (false === $out || strlen($out) > self::MAX_DECOMPRESSED_BODY) {
            return '';
        }

        return $out;
    }
    /**
     * Reads, writes or clears one preference of the calling user's.
     *
     * The user is taken from the session and never from the request, so
     * there is no addressable way to reach another user's row -- which is
     * why the route needs no permission beyond authentication, the same
     * shape as whoami.
     *
     * The value is stored uninterpreted. It comes from a browser and the
     * only thing that ever reads it is the same browser code that wrote it,
     * so parsing it here would buy nothing and would couple the server to a
     * client library's internals. It is bounded instead: an oversized value
     * is refused rather than truncated, because a truncated saved state is
     * indistinguishable from a corrupt one at the point it is read back.
     *
     * @param string $key the preference key
     *
     * @return void
     */
    public static function userpref($key)
    {
        $key = trim((string)$key);
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            // Belt and braces: the router authenticates before dispatching,
            // so this is unreachable. Storing against user 0 if it ever were
            // reachable would make one shared pile of preferences visible to
            // everybody, so it fails closed rather than defaulting.
            self::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );

            return;
        }
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ($method === 'GET') {
            self::$data = [
                'key' => $key,
                'value' => (new UserPrefManager())
                    ->fetch($userID, $key),
                'msg' => _('success')
            ];

            return;
        }
        $value = '';
        if ($method !== 'DELETE') {
            // Accept both spellings a browser might send: a JSON body, which
            // is what fetch() sends by default, and a form field, which is
            // what jQuery sends.
            //
            // ABSENT AND EMPTY ARE NOT THE SAME THING. An empty value is the
            // documented way to clear a preference, so a request that carries
            // no value at all must not be read as one: PHP populates $_POST
            // only for a form-encoded POST, so a form-encoded PUT arrives with
            // nothing in either spelling and would otherwise DELETE the
            // preference it was sent to update, and answer 200 having done it.
            $supplied = false;
            $body = file_get_contents('php://input');
            $decoded = json_decode((string)$body, true);
            if (is_array($decoded) && array_key_exists('value', $decoded)) {
                $value = (string)$decoded['value'];
                $supplied = true;
            } elseif (null !== filter_input(INPUT_POST, 'value')) {
                $value = (string)filter_input(INPUT_POST, 'value');
                $supplied = true;
            }
            if (!$supplied) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        ['error' => _('No value supplied; use DELETE to clear')]
                    )
                );

                return;
            }
        }
        // The language preference is the one key the server acts on, so it
        // must name a language FOG offers. Any other code would be stored
        // and then quietly shown as English.
        $isLanguage = (User::LANGUAGE_PREF === $key);
        if ($isLanguage
            && '' !== $value
            && !array_key_exists($value, \Initiator::LANGUAGES)
        ) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Unknown language')])
            );

            return;
        }
        // Same stance for the date and time format: an unknown key would be
        // stored and then quietly ignored.
        if (self::TIME_FORMAT_PREF === $key
            && '' !== $value
            && self::TIME_FORMAT_AUTO !== $value
            && !isset(self::TIME_FORMATS[$value])
        ) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Unknown date and time format')])
            );

            return;
        }
        if (!(new UserPrefManager())->store($userID, $key, $value)) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    ['error' => _('Preference key or value is not storable')]
                )
            );

            return;
        }
        // Into the session now, so the reload after Save is already in the
        // new language. Cleared means the install default again.
        //
        // Not while impersonating: the preference was stored for the
        // TARGET, but the session is the administrator's, and it would keep
        // the target's language after the impersonation ends.
        if ($isLanguage && Identity::impersonatedUserID() < 1) {
            self::$FOGUser->applyLanguagePref();
        }
        self::$data = [
            'key' => $key,
            'msg' => _('success')
        ];
    }
    /**
     * Presents status to show up or down state.
     *
     * @return void
     */
    public static function status()
    {
        self::$data = [
            'version' => FOG_VERSION,
            // The paging bounds ride along here as well as in the OpenAPI
            // document, because this is the endpoint a client can afford to
            // call. The document is several hundred kilobytes and a client
            // that wants to know how large a page it may ask for should not
            // have to fetch all of it. Same source either way, so the two
            // cannot disagree.
            'paging' => OpenAPI::pagingLimits(),
            'msg' => _('success')
        ];
    }
    /**
     * The OAuth 2.0 token endpoint (ADR 0054). Everything that decides lives
     * in OAuthToken; this only hands it the request.
     *
     * @return void
     */
    public static function oauthToken()
    {
        OAuthToken::handle(
            self::_oauthTokenRequest(),
            self::_failIdentity('oauth')
        );
    }
    /**
     * The token request as OAuthToken reads it: the Authorization header, the
     * content type, the raw query string and the raw body.
     *
     * A Basic header PHP already decoded into PHP_AUTH_USER is put back into
     * header form, the same recovery _basicAuthCredentials() does. The body is
     * read raw and capped, since this route is open to anyone.
     *
     * @return array
     */
    private static function _oauthTokenRequest()
    {
        $header = '';
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $value = trim(self::_serverVar($key));
            if ('' !== $value) {
                $header = $value;
                break;
            }
        }
        if ('' === $header && '' !== self::_serverVar('PHP_AUTH_USER')) {
            $header = 'Basic ' . base64_encode(
                self::_serverVar('PHP_AUTH_USER')
                . ':' . self::_serverVar('PHP_AUTH_PW')
            );
        }
        return [
            'authorization' => $header,
            'contentType' => self::_serverVar('CONTENT_TYPE'),
            'query' => self::_serverVar('QUERY_STRING'),
            'body' => (string)file_get_contents(
                'php://input',
                false,
                null,
                0,
                OAuthToken::MAX_BODY + 1
            )
        ];
    }
    /**
     * fog-agent enrollment, protocol v1.
     *
     * Public: the agent is asking for the credential it would otherwise
     * present. Everything that decides lives in FOG\Agent\Enrollment; this
     * only moves bytes. The status codes are the contract the agent was
     * written against (its docs/design/protocol-v1.md): 200 issued, 202
     * pending, 403 denied, 426 wrong protocol.
     *
     * @return void
     */
    public static function agentEnroll()
    {
        $remoteIP = filter_var((string)self::$remoteaddr, FILTER_VALIDATE_IP)
            ? (string)self::$remoteaddr
            : '';
        try {
            list($code, $payload) = \FOG\Agent\Enrollment::handle(self::_jsonBody(), $remoteIP);
        } catch (\RuntimeException $e) {
            // A refusal the handler throws: 400, 403 or 409 as thrown.
            $thrown = (int)$e->getCode();
            $status = in_array($thrown, [400, 403, 409], true) ? $thrown : HTTPResponseCodes::HTTP_BAD_REQUEST;
            HTTPResponseCodes::breakHead(
                $status,
                json_encode(['status' => 'error', 'reason' => self::_agentMessage($e, $status)])
            );
            return;
        }
        HTTPResponseCodes::breakHead($code, json_encode($payload));
    }
    /**
     * The directory features this server's enroll route understands.
     *
     * Public and read-only, so an agent can probe before it enrolls.
     *
     * @return void
     */
    public static function agentFeatures()
    {
        $features = [\FOG\Agent\MachineIdentity::FEATURE, \FOG\Agent\DirectoryOperation::FEATURE];
        header('X-FOG-Agent-Features: ' . implode(', ', $features));
        HTTPResponseCodes::breakHead(200, json_encode(['status' => 'ok', 'features' => $features]));
    }
    /**
     * fog-agent's claim of one planned directory operation.
     *
     * Returns the join credential only after the claim commits, so one
     * plan releases it once.
     *
     * @return void
     */
    public static function agentRejoinStart()
    {
        try {
            $answer = \FOG\Agent\DirectoryRejoin::start(self::$agentHost, self::_jsonBody());
            HTTPResponseCodes::breakHead(200, json_encode($answer));
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(self::_agentErrorCode($e), json_encode(['status' => 'blocked', 'reason' => self::_agentMessage($e)]));
        }
    }
    /**
     * fog-agent's check that its live identity still resolves to its host.
     *
     * @return void
     */
    public static function agentIdentityCheck()
    {
        try {
            $answer = \FOG\Agent\MachineIdentity::check(self::$agentHost, self::_jsonBody());
            HTTPResponseCodes::breakHead('ok' === $answer['status'] ? 200 : 409, json_encode($answer));
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(self::_agentErrorCode($e), json_encode(['status' => 'blocked', 'reason' => self::_agentMessage($e)]));
        }
    }
    /**
     * The host behind this request's client certificate, or null.
     *
     * Principal::verify() does the cryptography; this is the binding: the
     * certificate's key must be the key enrollment stored on exactly one
     * agent seat (one per OS on a host) of a live, non-pending host. A
     * deleted host or a re-enrolled key both come back null, which the gate
     * turns into a 401 -- and a 401 is what tells the agent to drop its
     * certificate and enroll again.
     *
     * @return \FOG\Items\Host|null
     */
    private static function _agentPrincipal()
    {
        $verified = \FOG\Agent\Principal::verify(
            $_SERVER,
            FOG_WEB_DIR . '/management/other/agent-ca-bundle.pem'
        );
        if (null === $verified) {
            // No client certificate reached PHP at all, or it does not
            // chain to the agent CA. That is a TLS or proxy condition, not
            // a statement about this agent's binding.
            self::$agentAuthReason = 'no_client_certificate';
            return null;
        }
        // A direct statement, NOT getIds('host'): that lookup puts the
        // calling user's site scope into the WHERE, and this request has
        // no user -- the agent IS the host -- so the scope resolves to
        // 1=0 and every agent on the server gets 401. Proved live
        // 2026-09-03: verify() passed, getIds() returned [], poll failed.
        // One indexed column, so this is as cheap as the scoped path.
        //
        // The key is matched to one SEAT (hostAgents: a host holds one per
        // OS). LIMIT 2 in Seat::principal(), because exactly one seat may
        // carry this key. Two would mean the binding is ambiguous, and an
        // ambiguous principal is no principal.
        try {
            $rows = \FOG\Agent\Seat::principal($verified['fingerprint']);
        } catch (\RuntimeException $e) {
            // The database is the thing that is broken. Telling agents to
            // re-enroll would turn one outage into a fleet-wide
            // re-approval.
            self::$agentAuthReason = 'server_error';
            return null;
        }
        if (1 !== count($rows)) {
            // Zero rows is a certificate bound to no live host, which IS
            // this agent's problem to fix. Two is an ambiguous binding,
            // which re-enrolling cannot resolve and would only add to.
            self::$agentAuthReason = (count($rows) > 1)
                ? 'ambiguous_certificate'
                : 'unknown_certificate';
            return null;
        }
        $Host = new \FOG\Items\Host((int)$rows[0]['hostID']);
        if (!$Host->isValid()) {
            self::$agentAuthReason = 'unknown_certificate';
            return null;
        }
        // The request runs as this seat: its OS, and its values in the
        // in-memory host.
        \FOG\Agent\Seat::load($Host, $rows[0]);
        return $Host;
    }
    /**
     * fog-agent's poll: "I am here, this version; anything for me?"
     *
     * The hard floor of protocol 1 (design 0001 5.1). Records the check-in
     * and answers with what this server can do, so a feature the server
     * lacks is simply not listed and the agent leaves it idle. Nothing
     * secret rides this answer. Written through the manager rather than
     * Host::save() because a save re-writes the MAC association on every
     * call, and this is called every few minutes by every host.
     *
     * @return void
     */
    public static function agentPoll()
    {
        $Host = self::$agentHost;
        $body = self::_jsonBody();
        try {
            \FOG\Agent\DirectoryRejoin::beforePoll($Host, $body);
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(self::_agentErrorCode($e), json_encode(['status' => 'blocked', 'reason' => self::_agentMessage($e)]));
            return;
        }
        // Canonical form on the way in: the agent stamps itself from the
        // release tag and so reports `v0.1.6`, while every version the
        // server is given is written `0.1.6`. Storing the spelling the
        // agent used split the dashboard's version card in two and left
        // reconcile() comparing `v0.1.6` with `0.1.6` forever.
        $version = \FOG\Agent\Update::normalize(
            substr(
                preg_replace('/[^A-Za-z0-9.+_-]/', '', (string)($body['agent_version'] ?? '')),
                0,
                50
            )
        );
        $fields = ['agentCheckin' => self::niceDate()->format('Y-m-d H:i:s')];
        if ('' !== $version) {
            $fields['agentVersion'] = $version;
            // In memory as well. The update below writes the row, not this
            // object, and Latest mode resolves from the running version: on
            // the poll right after an update, a stale one could name a
            // version below the one the agent now runs.
            $Host->set('agentVersion', $version);
        }
        // Close the update loop on the poll rather than only on a result
        // report (design 0015 section 12). Arrival is the common case and it
        // is silent: an agent that updated successfully says so once, then
        // simply keeps polling as the new version, and nothing else would
        // ever turn the column green. This also puts a host back to "not
        // asked" when its desired version is withdrawn, so a refusal from a
        // rollout that was called off does not sit on the list forever.
        $state = \FOG\Agent\Update::reconcile(
            $Host,
            '' !== $version ? $version : (string)$Host->get('agentVersion')
        );
        if ($state !== (string)$Host->get('agentUpdateState')) {
            $fields['agentUpdateState'] = $state;
        }
        // Through the seat: it writes this OS's row and mirrors it to the
        // host, so a second OS's poll never overwrites this OS's version.
        // Liveness and IP are host facts, written the way the legacy client
        // writes them, so the Hosts Overview and PingHosts see an agent host
        // as up. They ride the seat's one host write: a second update here
        // would double the host-row writes on the busiest client path.
        \FOG\Agent\Seat::record($Host, $fields, Host::checkinFields());
        // The machine's own name, when the admin opted in. Before desired(),
        // so the answer below carries the new name. Never fails the poll.
        \FOG\Agent\ReportedName::apply($Host, (array)$body);
        $desired = \FOG\Agent\State::desired(
            $Host,
            $body,
            (string)filter_input(INPUT_SERVER, 'REMOTE_ADDR')
        );
        $answer = [
            'status' => 'ok',
            'protocol' => \FOG\Agent\Enrollment::PROTOCOL,
            'host' => [
                'id' => (int)$Host->get('id'),
                'name' => (string)$Host->get('name'),
            ],
            // The revision of the host's desired state. Opaque to the
            // agent: compared for equality with what it applied, never
            // parsed (protocol-v1.md), so how it is computed can change.
            'revision' => $desired['revision'],
            // The same check-in setting the legacy client obeys, so an
            // admin tunes both from one place. It was a fixed 300, which
            // made a reboot task wait up to five minutes (fog-agent#22).
            // The agent keeps its own default when this is not positive.
            'poll_interval' => (int)self::getSetting('FOG_CLIENT_CHECKIN_TIME'),
            'server_time' => self::niceDate()->format('c'),
        ];
        // The state rides the answer only when what the agent applied is
        // not current, or when it asked (a drift check wants the set
        // without the revision having moved). Same computation either
        // way; what changes is what goes on the wire.
        $applied = (string)($body['applied_revision'] ?? '');
        if ($applied !== $desired['revision'] || !empty($body['want_state'])) {
            $answer['state'] = $desired;
        }
        // Facts travel the other way on the same route (design 0006): the
        // request may carry what the host observed, and the answer says
        // which kinds the server still has nothing for. A bad block fails
        // this call and no other -- the agent retries, and meanwhile the
        // host has still checked in above.
        try {
            $answer += \FOG\Agent\State::facts($Host, $body);
            $answer += \FOG\Agent\State::sessions($Host, $body);
            // Only the directory seat gets the directory blocks, and only it
            // may note a blocked reason on the shared row (design 0019).
            if (\FOG\Agent\MachineIdentity::requested($body)
                && \FOG\Agent\Seat::isDirectorySeat($Host)
            ) {
                try {
                    $answer['directory_rejoin'] = \FOG\Agent\DirectoryRejoin::plan($Host, $body);
                } catch (\RuntimeException $rejoinError) {
                    // plan() reads the database, so a PDOException lands here
                    // too. _agentMessage() keeps a deliberate refusal's reason
                    // and swaps driver text, or a 5xx such as a failed seat
                    // query, for the generic sentence and a log line, both for
                    // the agent's body and for the row the UI shows (ADR 0049
                    // rule 5). No code passed: the exception's own code decides.
                    $rejoinReason = self::_agentMessage($rejoinError);
                    // Only a host with directory membership on has a row to note it on.
                    if ($Host->get('useAD')) {
                        \FOG\Agent\DirectoryRejoin::blocked($Host, $rejoinReason);
                    }
                    $answer['directory_rejoin'] = ['phase' => 'blocked', 'reason' => $rejoinReason];
                }
                if (\FOG\Agent\DirectoryOperation::requested($body)) {
                    $answer['directory_check'] = \FOG\Agent\DirectoryOperation::check($Host);
                    try {
                        $directorySaved = \FOG\Agent\DirectoryRejoin::settings($Host);
                        $answer['directory_hold'] = !empty($directorySaved['state']['placement_hold']);
                    } catch (\RuntimeException $holdError) {
                        // Unreadable state: hold placement rather than fail the poll.
                        $answer['directory_hold'] = true;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(
                self::_agentErrorCode($e),
                json_encode(['status' => 'error', 'error' => self::_agentMessage($e)])
            );
            return;
        }
        HTTPResponseCodes::breakHead(HTTPResponseCodes::HTTP_OK, json_encode($answer));
    }
    /**
     * fog-agent's report of what it did with one capability.
     *
     * @return void
     */
    public static function agentResult()
    {
        $body = self::_jsonBody();
        try {
            $outcome = \FOG\Agent\State::result(self::$agentHost, (array)$body);
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(
                self::_agentErrorCode($e),
                json_encode(['status' => 'error', 'error' => self::_agentMessage($e)])
            );
            return;
        }
        // An item report is answered with the server's reading of the
        // exit code against the return-code table; the agent acts on it.
        $answer = ['status' => 'ok'];
        if (null !== $outcome) {
            $answer['outcome'] = $outcome;
        }
        HTTPResponseCodes::breakHead(HTTPResponseCodes::HTTP_OK, json_encode($answer));
    }
    /**
     * fog-agent's payload: the bytes behind one thing under a capability,
     * today a snapin task's file. One route for every kind of payload:
     * the capability picks the class (Agent\State::PAYLOADS), which checks
     * the row is the host's own and streams (protocol-v1.md rule).
     *
     * @param string $capability the capability
     * @param int    $id         the row under it
     *
     * @return void
     */
    public static function agentPayload($capability, $id)
    {
        try {
            $class = \FOG\Agent\State::PAYLOADS[(string)$capability] ?? null;
            if (null === $class) {
                throw new \RuntimeException('capability has no payloads', 404);
            }
            $class::payload(self::$agentHost, (int)$id);
        } catch (\RuntimeException $e) {
            HTTPResponseCodes::breakHead(
                self::_agentErrorCode($e),
                json_encode(['status' => 'error', 'error' => self::_agentMessage($e)])
            );
        }
    }
    /**
     * The HTTP status for an agent-side RuntimeException: its code when it
     * is one of the statuses these routes answer with, else 400. 500 is one
     * of them: a result that could not be stored must not read as a bad
     * request (forum 18340).
     *
     * @param \RuntimeException $e the exception
     *
     * @return int
     */
    private static function _agentErrorCode(\RuntimeException $e)
    {
        // A refused statement is the server's fault and worth retrying, not
        // a bad request. Its code is a SQLSTATE ('23000'), never an HTTP one.
        if ($e instanceof \PDOException) {
            return HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;
        }
        $code = (int)$e->getCode();
        return in_array($code, [404, 409, 500, 503], true) ? $code : HTTPResponseCodes::HTTP_BAD_REQUEST;
    }
    /**
     * The message an agent route sends for a RuntimeException.
     *
     * The agent channel keeps its own body shape (ADR 0049 section 3), but
     * rule 5 still applies: at 500 and above the text can carry a helper's
     * raw output or a database message, and a \PDOException or an \Error is
     * internal at ANY status, so each goes to the log and the agent gets the
     * generic sentence.
     *
     * @param \Throwable $e    The exception.
     * @param int|null   $code The status being sent. Default: the one
     *                         _agentErrorCode() picks.
     *
     * @return string
     */
    private static function _agentMessage(\Throwable $e, $code = null)
    {
        if (null === $code) {
            $code = $e instanceof \RuntimeException
                ? self::_agentErrorCode($e)
                : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        if ($code < 500 && !$e instanceof \PDOException && !$e instanceof \Error) {
            return $e->getMessage();
        }
        Problem::logInternal($e, 'agent');

        return Problem::genericText();
    }
    /**
     * fog-agent's certificate renewal, over the certificate being renewed.
     *
     * The gate has already bound the caller to a host; the body carries a
     * request for the same key and the answer is the enroll "issued" shape,
     * so the agent stores it exactly as it stored the first one. Refusals
     * are JSON with the reason: 400 for a request that is not for the bound
     * key, 503 when the signing helper is not available.
     *
     * @return void
     */
    public static function agentRenew()
    {
        $Host = self::$agentHost;
        $body = self::_jsonBody();
        try {
            $cert = \FOG\Agent\Enrollment::renew($Host, (string)($body['csr_pem'] ?? ''));
        } catch (\RuntimeException $e) {
            $code = (int)$e->getCode();
            $code = $code >= 400 && $code <= 599 ? $code : HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
            HTTPResponseCodes::breakHead(
                $code,
                json_encode(['status' => 'error', 'error' => self::_agentMessage($e, $code)])
            );
            return;
        }
        // Re-read: renew() wrote the new expiry through the manager.
        $Host = new Host((int)$Host->get('id'));
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_OK,
            json_encode(
                [
                    'status' => 'issued',
                    'host_id' => (int)$Host->get('id'),
                    'certificate_pem' => $cert,
                    'not_after' => (string)$Host->get('agentNotAfter')
                ]
            )
        );
    }
    /**
     * The pending fog-agent enrollments, for the admin's list.
     *
     * The CSR is left out: it is large and the admin decides on the
     * identity, the hostname and where the request came from, not on the
     * key bytes.
     *
     * A request that is not of the caller's sites is left out, as
     * agentEnrollmentDecide() refuses it (_enrollmentScopeWhere()).
     *
     * A CSR and an identity can each fill 64 KB, and the enroll route is
     * public. So the rows are read in blocks, and an identity that is larger
     * than a real agent sends is cut (_cutIdentity()). The answer is made in
     * the same blocks, and it ends the request.
     *
     * @return void
     */
    public static function agentEnrollments()
    {
        // Not printer(): it needs the whole list in memory, and none of its
        // steps apply here (no secret fields, ?fields=, v1 shape, Link).
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_SUCCESS,
            HTTPResponseCodes::spoolRows(self::pendingEnrollments())
        );
    }
    /**
     * The rows of agentEnrollments(), up to 100 at a time.
     *
     * @throws \RuntimeException When a read fails.
     *
     * @return \Generator lists of rows
     */
    public static function pendingEnrollments()
    {
        $classVars = self::_classVars('agentenrollment');
        $table = $classVars['databaseTable'];
        $where = self::_ownerScopeWhere('agentenrollment', $classVars, $table);
        if (null === $where) {
            $ids = self::getIds('agentenrollment', ['state' => 'pending']);
        } else {
            // A failed read gives no row, so nothing is shown.
            $ids = array_column(self::_rawRows(
                sprintf(
                    "SELECT `%s` AS `id` FROM `%s` WHERE `%s` = 'pending' AND %s",
                    $classVars['databaseFields']['id'],
                    $table,
                    $classVars['databaseFields']['state'],
                    $where
                )
            ), 'id');
        }
        $ids = array_map('intval', $ids);
        sort($ids);
        $room = $cutRoom = self::ENROLLMENT_LIST;
        // The oldest rows. HostManagement::pendingAgents() says when more wait.
        foreach (array_chunk(array_slice($ids, 0, FOGManagerController::MAX_ROWS), 100) as $some) {
            $pending = self::getList('agentenrollment', ['id' => $some, 'state' => 'pending'], 'AND', 'id');
            $rows = [];
            // Position in $rows => the MACs of an identity conflict.
            $conflicts = [];
            foreach ($pending as $row) {
                $row = (array)$row;
                $text = (string)($row['identity'] ?? '');
                $identity = json_decode($text, true);
                $identity = is_array($identity) ? $identity : [];
                if (\FOG\Agent\Enrollment::REASON_CONFLICT === (string)($row['reason'] ?? '')) {
                    $conflicts[count($rows)] = (array)\FOG\Agent\MachineIdentity::validMacs($identity['macs'] ?? []);
                }
                $size = self::_identitySize($text, $identity);
                if ($size > $room) {
                    $identity = self::_cutIdentity($identity);
                    $size = self::_identitySize((string)json_encode($identity), $identity);
                    if ($size > $cutRoom) {
                        // The MACs are the largest part of a cut identity.
                        unset($identity['macs']);
                    } else {
                        $cutRoom -= $size;
                    }
                } else {
                    $room -= $size;
                }
                $rows[] = [
                    'id' => (int)($row['id'] ?? 0),
                    'hostID' => (int)($row['hostID'] ?? 0),
                    'conflictHosts' => [],
                    'hostname' => (string)($row['hostname'] ?? ''),
                    'os' => (string)($row['os'] ?? ''),
                    'arch' => (string)($row['arch'] ?? ''),
                    'agentVersion' => (string)($row['agentVersion'] ?? ''),
                    'remoteIP' => (string)($row['remoteIP'] ?? ''),
                    'reason' => (string)($row['reason'] ?? ''),
                    'fingerprint' => (string)($row['fingerprint'] ?? ''),
                    'identity' => $identity,
                    'created' => (string)($row['created'] ?? ''),
                    'updated' => (string)($row['updated'] ?? '')
                ];
            }
            foreach (self::_enrollmentConflictHosts($conflicts) as $at => $hosts) {
                // The Host column shows the bound host.
                unset($hosts[$rows[$at]['hostID']]);
                $rows[$at]['conflictHosts'] = array_values($hosts);
            }
            unset($pending);
            yield $rows;
        }
    }
    /**
     * About how many bytes a decoded identity uses in the admin's list.
     *
     * @param string $text     the identity text
     * @param array  $identity the same, decoded
     *
     * @return int PHP_INT_MAX for one that no real agent sends
     */
    private static function _identitySize($text, array $identity)
    {
        if (strlen($text) > self::ENROLLMENT_TEXT) {
            return PHP_INT_MAX;
        }
        $values = $arrays = $depth = 0;
        // One level of the identity at a time.
        for ($level = [$identity]; count($level) > 0; $level = $next) {
            $next = [];
            $arrays += count($level);
            foreach ($level as $array) {
                $values += count($array);
                foreach ($array as $value) {
                    if (is_array($value)) {
                        $next[] = $value;
                    }
                }
            }
            if (++$depth > self::ENROLLMENT_DEPTH || $values > self::ENROLLMENT_VALUES) {
                return PHP_INT_MAX;
            }
        }
        // PHP uses up to 376 bytes for a small array, and 48 for a short text.
        return strlen($text) + 400 * $arrays + 48 * $values;
    }
    /**
     * The part of a very large identity that the admin's list shows: the
     * fields that enrollment reads, each cut. The limits are in bytes, because
     * one character can use four. A MAC is 17 bytes. Control characters go,
     * because one can use six bytes in the answer.
     *
     * @param array $identity the decoded identity the agent sent
     *
     * @return array
     */
    private static function _cutIdentity(array $identity)
    {
        $short = [];
        foreach (array_merge(array_keys(\FOG\Agent\Enrollment::IDENTITY_MAP), ['macs']) as $key) {
            if (isset($identity[$key])) {
                $isMac = 'macs' === $key;
                $most = $isMac ? \FOG\Agent\MachineIdentity::MAX_MACS : \FOG\Base\SmbiosIdentity::MEMORY_INSTANCES;
                $cut = static function ($value) use ($isMac) {
                    return is_string($value)
                        ? (string)preg_replace('/[\x00-\x1f]/', '', mb_strcut($value, 0, $isMac ? 17 : 64))
                        : '';
                };
                // A list the agent sent as an object has keys of any length.
                $short[$key] = is_array($identity[$key])
                    ? array_map($cut, array_values(array_slice($identity[$key], 0, $most)))
                    : $cut($identity[$key]);
            }
        }
        return $short;
    }
    /**
     * The hosts that identity-conflict requests name by MAC (forum 18319), so
     * the admin can see who the conflict is with before a decision. A host
     * outside the caller's sites is left out, and so is a MAC that waits for
     * approval.
     *
     * One query for all of them: anyone can send a request with many MACs.
     *
     * @param array $requests key => the MACs of one request, normalized
     *
     * @throws \RuntimeException When the read fails.
     *
     * @return array key => host id => [id => int, name => string], in the
     *               order of the MACs
     */
    private static function _enrollmentConflictHosts(array $requests)
    {
        $macs = [];
        foreach ($requests as $sent) {
            $macs += array_flip($sent);
        }
        if (count($macs) < 1) {
            return [];
        }
        $held = \FOG\Agent\MachineIdentity::macOwners(array_keys($macs));
        if (null === $held) {
            throw new \RuntimeException(
                'the hosts of the MAC addresses could not be read',
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        $seen = array_flip(self::_visibleMembers('host', array_column($held, 'id')));
        $named = [];
        foreach ($requests as $key => $sent) {
            foreach ($sent as $mac) {
                if (isset($held[$mac], $seen[$held[$mac]['id']])) {
                    $named[$key][$held[$mac]['id']] = $held[$mac];
                }
            }
        }
        return $named;
    }
    /**
     * Approve or deny one pending fog-agent enrollment.
     *
     * Approving signs the stored request and binds the key to the host; the
     * agent collects the certificate on its next poll. Denying pins the key
     * as refused so its repeats are answered without re-deciding.
     *
     * @param int    $id     the enrollment row
     * @param string $action approve or deny
     *
     * @return void
     */
    public static function agentEnrollmentDecide($id, $action)
    {
        $by = (string)self::$FOGUser->get('name');
        // An enrollment is bound to a host: one out of the caller's sites is
        // not theirs to decide (site scope). 404, as delete(). A plugin can
        // also hide the enrollment itself (#4153). One with no host follows
        // the rule of the list (#4519).
        try {
            self::_assertReferencesInScope('agentenrollment', [$id]);
            self::_assertReferencesInScope(
                'host',
                self::rowHostIDs('agentenrollment', [$id])
            );
            $classVars = self::_classVars('agentenrollment');
            $where = self::_ownerScopeWhere(
                'agentenrollment',
                $classVars,
                $classVars['databaseTable'],
                true
            );
            if (null !== $where
                && !self::_rowsMatch('agentenrollment', self::_positiveIds([$id]), $where)
            ) {
                throw new \RuntimeException('no such enrollment', HTTPResponseCodes::HTTP_NOT_FOUND);
            }
        } catch (\Exception $e) {
            // One answer for a hidden and a missing enrollment.
            if (HTTPResponseCodes::HTTP_NOT_FOUND === (int)$e->getCode()) {
                self::_sendRuntime(new \RuntimeException('no such enrollment', 404));
                return;
            }
            self::_sendCaught($e);
            return;
        }
        try {
            switch ((string)$action) {
                case 'approve':
                    $Row = \FOG\Agent\Enrollment::approve((int)$id, $by);
                    break;
                case 'deny':
                    $Row = \FOG\Agent\Enrollment::deny((int)$id, $by);
                    break;
                default:
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        json_encode(['error' => _('unknown action')])
                    );
                    return;
            }
        } catch (\RuntimeException $e) {
            self::_sendRuntime($e);
            return;
        }
        self::$data = [
            'id' => (int)$Row->get('id'),
            'hostID' => (int)$Row->get('hostID'),
            'state' => (string)$Row->get('state'),
            'msg' => _('success')
        ];
    }
    /**
     * Removes one agent seat of a host. The agent's key stops
     * authenticating, and its enrollment row waits for an admin.
     *
     * @param int $id the host
     *
     * @return void
     */
    public static function agentSeatRemove($id)
    {
        $body = self::_jsonBody();
        // The OS must be sent, as a string. An empty string names the seat a
        // migration left blank. A missing key or a non-string is refused.
        if (!isset($body['os']) || !is_string($body['os'])) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('os is required, as a string')])
            );
            return;
        }
        // The host must be one this caller can see (site scope).
        if (!count(self::getIds('host', ['id' => (int)$id], 'id'))) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('host')
            );
            return;
        }
        // Plugin OBJECT_SCOPE_CHECK listeners are consulted here.
        Authorization::requireApiObjectScope('host', (int)$id);
        try {
            \FOG\Agent\Seat::remove(
                (int)$id,
                $body['os'],
                (string)self::$FOGUser->get('name')
            );
        } catch (\RuntimeException $e) {
            self::_sendRuntime($e);
            return;
        }
        self::$data = ['hostID' => (int)$id, 'msg' => _('success')];
    }
    /**
     * The enrollment tokens, for the admin's list. Never the hash.
     *
     * @return void
     */
    public static function agentTokens()
    {
        self::$data = ['data' => \FOG\Agent\Token::rows(), 'msg' => _('success')];
    }
    /**
     * Mints an enrollment token. The token is in this answer and nowhere
     * else, ever: only its hash is stored.
     *
     * @return void
     */
    public static function agentTokenMint()
    {
        $body = self::_jsonBody();
        try {
            $minted = \FOG\Agent\Token::mint(
                (string)($body['name'] ?? ''),
                (int)($body['uses'] ?? 1),
                (string)($body['expires'] ?? ''),
                (string)self::$FOGUser->get('name')
            );
        } catch (\RuntimeException $e) {
            self::_sendRuntime($e);
            return;
        }
        self::$data = [
            'id' => (int)$minted['row']->get('id'),
            'name' => (string)$minted['row']->get('name'),
            'token' => $minted['token'],
            'expires' => (string)$minted['row']->get('expires'),
            'msg' => _('success')
        ];
    }
    /**
     * Revokes an enrollment token.
     *
     * @param int $id the token row
     *
     * @return void
     */
    public static function agentTokenRevoke($id)
    {
        try {
            \FOG\Agent\Token::revoke((int)$id, (string)self::$FOGUser->get('name'));
        } catch (\RuntimeException $e) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                json_encode(
                    [
                        'error' => self::_agentMessage(
                            $e,
                            HTTPResponseCodes::HTTP_NOT_FOUND
                        )
                    ]
                )
            );
            return;
        }
        self::$data = ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * The optional JSON body of the two boot PIN routes, decoded once.
     *
     * The one parse _pinMinutes() and _pinUnattended() share, so the two
     * cannot disagree on what an empty or a malformed body is.
     *
     * @param bool $malformed Set true when the body is not valid JSON.
     *
     * @return object|null The body object, or null for a missing, empty or
     *                     whitespace-only body, one that is not a JSON
     *                     object, or one that is not valid JSON.
     */
    private static function _pinBody(&$malformed)
    {
        $malformed = false;
        $raw = trim(self::_rawRequestBody());
        if ('' === $raw) {
            return null;
        }
        $vars = json_decode($raw);
        if (JSON_ERROR_NONE !== json_last_error()) {
            $malformed = true;
            return null;
        }
        return is_object($vars) ? $vars : null;
    }
    /**
     * The PIN lifetime a request body asks for, or null for the default.
     *
     * The body is optional. A missing, empty or whitespace-only body, or one
     * without a `minutes` key, means the default. A `minutes` key is always
     * handed on, so BootPin refuses a value that is not an int in range with
     * 400. An explicit null counts as present, so it becomes false and is
     * refused. A body that is not valid JSON is refused the same way: a
     * typo must not issue a PIN with a lifetime nobody asked for.
     *
     * @return mixed An int to validate, false to be refused, or null.
     */
    private static function _pinMinutes()
    {
        $vars = self::_pinBody($malformed);
        if ($malformed) {
            return false;
        }
        if (null === $vars || !property_exists($vars, 'minutes')) {
            return null;
        }
        return $vars->minutes ?? false;
    }
    /**
     * Whether an image PIN request body asks for an unattended PIN (#2639).
     *
     * The sibling of _pinMinutes(), for POST /image/{id}/pin only. A missing
     * or empty body, or one without an `unattended` key, means false. A body
     * that is not valid JSON also gives false here: _pinMinutes() already
     * hands that body on to be refused with 400. Only JSON true or false is
     * accepted; anything else ("yes", 1, "true", null) is refused with 400,
     * as a bad `minutes` is, so a typo never issues a PIN that skips the
     * confirm screen.
     *
     * @throws \Exception With code 400 for a value that is not a boolean.
     *
     * @return bool
     */
    private static function _pinUnattended()
    {
        $vars = self::_pinBody($malformed);
        if (null === $vars || !property_exists($vars, 'unattended')) {
            return false;
        }
        if (!is_bool($vars->unattended)) {
            throw new \Exception(
                _('unattended must be true or false.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return $vars->unattended;
    }
    /**
     * Requests a boot PIN for one multicast session. The PIN is in this
     * answer and nowhere else, ever: only its hash is stored.
     *
     * @param int $id the multicast session
     *
     * @return void
     */
    public static function multicastSessionPin($id)
    {
        // BootPin::issueForSession() answers 404 for a session this caller
        // cannot see (site scope); a plugin scope listener is consulted here.
        Authorization::requireApiObjectScope('multicastsession', (int)$id);
        try {
            $issued = BootPin::issueForSession(
                (int)$id,
                (int)self::$FOGUser->get('id'),
                self::_pinMinutes()
            );
        } catch (\Exception $e) {
            self::_sendCaughtFor($e, 'multicastsession');
            return;
        }
        // The code goes through printer(), which ends the response. Setting
        // the status by hand and leaving self::$data to the dispatcher does
        // not work: the dispatcher's own printer() call then sends 200 over
        // it.
        self::printer(
            [
                'id' => $issued['id'],
                'pin' => $issued['pin'],
                'expires' => $issued['expires']
            ],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * Requests a boot PIN for one image. The PIN is in this answer and
     * nowhere else, ever: only its hash is stored.
     *
     * @param int $id the image
     *
     * @return void
     */
    public static function imagePin($id)
    {
        // BootPin::issueForImage() answers 404 for an image this caller
        // cannot see (site scope); a plugin scope listener is consulted here.
        Authorization::requireApiObjectScope('image', (int)$id);
        try {
            // Read before the PIN is issued, so a bad value stores nothing.
            $minutes = self::_pinMinutes();
            $unattended = self::_pinUnattended();
            $issued = BootPin::issueForImage(
                (int)$id,
                (int)self::$FOGUser->get('id'),
                $minutes,
                $unattended
            );
        } catch (\Exception $e) {
            self::_sendCaughtFor($e, 'image');
            return;
        }
        // Through printer(), as multicastSessionPin() does, for the same
        // reason: it ends the response, and a status set by hand is
        // overwritten by the dispatcher's own.
        self::printer(
            [
                'id' => $issued['id'],
                'pin' => $issued['pin'],
                'expires' => $issued['expires']
            ],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * The integrity result of one image on each of its storage nodes.
     *
     * @param int $id the image
     *
     * @return void
     */
    public static function imageIntegrity($id)
    {
        Authorization::requireApiObjectScope('image', (int)$id);
        if (!(new Image((int)$id))->isValid()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        self::printer(
            ['rows' => ImageIntegrity::apiRows(ImageIntegrity::rows((int)$id))],
            HTTPResponseCodes::HTTP_SUCCESS
        );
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
     * The archived generations of one image, and its restore requests.
     *
     * @param int $id the image
     *
     * @return void
     */
    public static function imageGenerations($id)
    {
        Authorization::requireApiObjectScope('image', (int)$id);
        if (!(new Image((int)$id))->isValid()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        self::printer(
            ImageGenerations::listFor((int)$id),
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Asks for one archived generation to be restored as a new image.
     *
     * The new image is disabled until the service has rebuilt and checked
     * every file. The answer is 202.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return void
     */
    public static function imageRestore($id, $gen)
    {
        // As the page does (ImageManagement::restoregenerationPost()).
        self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($gen) {
                return ImageGenerations::requestRestore($Image, (int)$gen);
            },
            [ImageGenerations::class, 'restoreAuditRow']
        );
    }
    /**
     * Asks for one archived generation to be deleted. The service removes it
     * on its next pass. The answer is 202.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return void
     */
    public static function imageGenerationDelete($id, $gen)
    {
        // As the page does (ImageManagement::deletegenerationPost()).
        self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($id, $gen) {
                return ImageGenerations::requestDelete((int)$id, (int)$gen);
            },
            [ImageGenerations::class, 'deleteAuditRow']
        );
    }
    /**
     * Protects or unprotects one generation, or names it. The answer is 200
     * with the updated row.
     *
     * @param int $id  the image
     * @param int $gen the generation
     *
     * @return void
     */
    public static function imageGenerationUpdate($id, $gen)
    {
        // As the page does (ImageManagement::updategenerationPost()).
        self::_generationRequest(
            $id,
            $gen,
            function ($Image) use ($id, $gen) {
                return ImageGenerations::requestUpdate(
                    (int)$id,
                    (int)$gen,
                    self::_jsonBody()
                );
            },
            [ImageGenerations::class, 'updateAuditRow'],
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * The shared body of imageRestore(), imageGenerationDelete() and
     * imageGenerationUpdate(): scope check, load the image (404), run the
     * work, audit it, answer with the status (202 unless given).
     *
     * @param int      $id     the image
     * @param int      $gen    the generation
     * @param callable $work   takes the Image, returns the body
     * @param callable $audit  builds the audit row from (id, name, generation)
     * @param int      $status the status of the answer
     *
     * @return void
     */
    private static function _generationRequest(
        $id,
        $gen,
        callable $work,
        callable $audit,
        $status = HTTPResponseCodes::HTTP_ACCEPTED
    ) {
        Authorization::requireApiObjectScope('image', (int)$id);
        $Image = new Image((int)$id);
        if (!$Image->isValid()) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
        }
        try {
            $body = $work($Image);
        } catch (\Exception $e) {
            self::_generationRefusal($e);
            return;
        }
        Audit::record($audit((int)$id, $Image->get('name'), (int)$gen));
        self::printer($body, $status);
    }
    /**
     * Answers a refusal of ImageGenerations: its exception code is the status.
     * A 400 (Image::save() refusing the derived name or path) stays a 400. It
     * names no problem code, so the answer has the code of its status.
     *
     * @param \Exception $e the refusal
     *
     * @return void
     */
    private static function _generationRefusal(\Exception $e)
    {
        $status = (int)$e->getCode();
        if (!in_array($status, [
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            HTTPResponseCodes::HTTP_NOT_FOUND,
            HTTPResponseCodes::HTTP_CONFLICT
        ], true)) {
            $status = HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR;
        }
        self::sendResponse($status, json_encode(['error' => $e->getMessage()]));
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
     * Revokes a boot PIN.
     *
     * @param int $id the PIN row
     *
     * @return void
     */
    public static function bootPinRevoke($id)
    {
        // Through the manager, which only acts on a PIN whose target this
        // caller can see: the id arrives from the URL.
        if (!(new BootPinManager())->revokeMany([(int)$id])) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('bootpin')
            );
            return;
        }
        self::$data = ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * How long a transfer token lives, in seconds (ADR 0055, D4).
     *
     * @var int
     */
    const IMAGE_TRANSFER_TTL = 3600;
    /**
     * Ends the request with a 404 unless it is on /api/v1, and ends it with a
     * 401 unless a Bearer API token authenticated it (ADR 0055, D3).
     *
     * The permission gate runs before a handler, so an unversioned caller
     * without imagetransfer.pull sees its 403 first.
     *
     * @return bool True when the handler must stop (the answer is sent).
     */
    private static function _imageTransferRefused()
    {
        if (!Problem::$strict) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('imagetransfer')
            );
            return true;
        }
        // The grant names the API token that minted it, so content.php can
        // check that token on every request. A session, basic auth or the
        // legacy token pair has no such row.
        if (self::$_bearerTokenID < 1) {
            self::refuse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                'auth.bearer_required',
                _('This route needs a Bearer API token.'),
                ['WWW-Authenticate: Bearer']
            );
            return true;
        }
        return false;
    }
    /**
     * Chooses the node that serves an image to a pull (ADR 0055, D3a).
     *
     * The candidates are the enabled nodes of the image's storage groups. The
     * master of the image's primary group goes first, when
     * ContentToken::nodeOffer() gives an offer for it. Otherwise the lowest
     * node id that gives one is chosen. The source chooses, not the puller.
     *
     * @param int $imageID    The image.
     * @param int $generation The image's current generation.
     *
     * @return array ['offer' => nodeOffer() result, 'nodeID' => int], or
     *               ['reason' => 'not_verified' or 'no_serving_node']
     */
    private static function _imageTransferNode($imageID, $generation)
    {
        $rows = self::_imageTransferCandidates(
            [(int)$imageID => (int)$generation]
        );
        $nodes = [];
        $pins = [];
        return self::_imageTransferChoose(
            $imageID,
            $generation,
            $rows[(int)$imageID] ?? [],
            $nodes,
            $pins
        );
    }
    /**
     * Loads the candidate nodes of many images in one query (ADR 0055, D3a).
     *
     * Only a node with a verified row for the image's generation is a
     * candidate, so the query starts at the verified rows. The list asks for
     * every listed image at once, and the grant for one: the data loading is
     * the only thing that differs between them.
     *
     * @param array $generations Image id => the image's current generation.
     *
     * @return array Image id => rows of ngmID, ngmIsMasterNode and igaPrimary.
     */
    private static function _imageTransferCandidates(array $generations)
    {
        if (count($generations) < 1) {
            return [];
        }
        $binds = [];
        $marks = [];
        foreach (array_keys($generations) as $i => $imageID) {
            $marks[] = ':i' . $i;
            $binds[':i' . $i] = (int)$imageID;
        }
        $out = [];
        foreach (ContentToken::rows(
            'SELECT DISTINCT `ivImageID`, `ivGeneration`, `ngmID`, '
            . '`ngmIsMasterNode`, `igaPrimary` '
            . 'FROM `imageVerifications` '
            . 'JOIN `nfsGroupMembers` ON `ngmID` = `ivNodeID` '
            . 'JOIN `imageGroupAssoc` ON `igaImageID` = `ivImageID` '
            . 'AND `igaStorageGroupID` = `ngmGroupID` '
            . 'WHERE `ivImageID` IN (' . implode(',', $marks) . ') '
            . 'AND `ivState` = \'verified\' AND `ngmIsEnabled` = \'1\'',
            $binds
        ) as $row) {
            $imageID = (int)$row['ivImageID'];
            // The generation is matched here so one query serves every image.
            if ((int)$row['ivGeneration'] === ($generations[$imageID] ?? null)) {
                $out[$imageID][] = $row;
            }
        }
        return $out;
    }
    /**
     * Picks the serving node from an image's candidates (ADR 0055, D3a).
     *
     * The one rule both the list and the grant use. The primary group's
     * master first, then the lowest node id, the first whose
     * ContentToken::nodeOffer() gives an offer.
     *
     * @param int   $imageID    The image.
     * @param int   $generation The image's current generation.
     * @param array $rows       The image's rows from _imageTransferCandidates().
     * @param array $nodes      StorageNode objects by id, filled as used, so a
     *                          list loads each node once.
     * @param array $pins       Live pins by URL, filled as used, so a list
     *                          probes this machine's TLS key once per URL.
     *
     * @return array ['offer' => nodeOffer() result, 'nodeID' => int], or
     *               ['reason' => 'not_verified' or 'no_serving_node']
     */
    private static function _imageTransferChoose(
        $imageID,
        $generation,
        array $rows,
        array &$nodes,
        array &$pins
    ) {
        if (count($rows) < 1) {
            return ['reason' => 'not_verified'];
        }
        $order = [];
        foreach ($rows as $row) {
            $first = '1' === (string)$row['ngmIsMasterNode']
                && '1' === (string)$row['igaPrimary'];
            $nodeID = (int)$row['ngmID'];
            // A node in two groups is first if it is the master in either.
            $order[$nodeID] = min($order[$nodeID] ?? 1, $first ? 0 : 1);
        }
        // The primary group's master first, then by node id.
        uksort(
            $order,
            function ($a, $b) use ($order) {
                return [$order[$a], $a] <=> [$order[$b], $b];
            }
        );
        // The offer reads only the image's id and generation.
        $image = (new Image())
            ->set('id', (int)$imageID)
            ->set('generation', (int)$generation);
        // Every candidate is a verified row already, so nodeOffer()'s own
        // verified lookup is answered without another query. Only that
        // lookup is answered: any other query nodeOffer() might make gets
        // no row, so a check added there later fails closed, not open.
        // The live pin is a TLS probe of this machine; it is cached by URL,
        // so a list of many images on one local node probes once.
        $io = [
            'rows' => function (string $sql): array {
                return false !== strpos($sql, 'imageVerifications')
                    ? [['ivID' => 1]]
                    : [];
            },
            'livePin' => function (string $url) use (&$pins): string {
                if (!isset($pins[$url])) {
                    $pins[$url] = (string)FosTlsPin::localPin($url);
                }
                return $pins[$url];
            },
        ];
        foreach (array_keys($order) as $nodeID) {
            if (!isset($nodes[$nodeID])) {
                $nodes[$nodeID] = new StorageNode($nodeID);
            }
            $offer = ContentToken::nodeOffer($image, $nodes[$nodeID], $io);
            if (null !== $offer) {
                return ['offer' => $offer, 'nodeID' => (int)$nodeID];
            }
        }
        return ['reason' => 'no_serving_node'];
    }
    /**
     * GET /imagetransfer: the images the caller may pull (ADR 0055, D3).
     *
     * v1 only, Bearer only. The images are the ones whose Allow remote pull
     * box is ticked and that the acting user's object scope allows, by the
     * fragment GET /image/list applies (Authorization::scopedObjectWhere()).
     * Core does not scope images by site; a plugin's listener can narrow
     * them (ADR 0055, D2).
     *
     * @return void
     */
    public static function imageTransferList()
    {
        if (self::_imageTransferRefused()) {
            return;
        }
        // Only an image whose Allow remote pull box is ticked is listed, in
        // the query. The scope is the fragment GET /image/list applies; it
        // folds in a plugin's API_SCOPE_WHERE and API_SCOPE_IDS.
        $where = ' WHERE `imageAllowRemotePull` = 1';
        $scope = Authorization::scopedObjectWhere('image', '`imageID`');
        if (null !== $scope && '' !== $scope) {
            $where .= ' AND (' . $scope . ')';
        }
        $images = ContentToken::rows(
            'SELECT `imageID`, `imageName`, `imageGeneration`, `imageDateTime` FROM `images`'
            . $where . ' ORDER BY `imageID`',
            []
        );
        // One query for every size, at each image's current generation.
        $sizes = [];
        foreach (ContentToken::rows(
            'SELECT `imfImageID`, SUM(`imfSize`) AS `total` '
            . 'FROM `imageManifestFiles` JOIN `images` '
            . 'ON `imageID` = `imfImageID` '
            . 'AND `imageGeneration` = `imfGeneration` '
            . 'GROUP BY `imfImageID`',
            []
        ) as $row) {
            $sizes[(int)$row['imfImageID']] = (int)$row['total'];
        }
        // One query for every candidate node, then the shared choice rule.
        $generations = [];
        foreach ($images as $row) {
            $generations[(int)$row['imageID']] = (int)$row['imageGeneration'];
        }
        $candidates = self::_imageTransferCandidates($generations);
        $nodes = [];
        $pins = [];
        $out = [];
        foreach ($images as $row) {
            $id = (int)$row['imageID'];
            $generation = (int)$row['imageGeneration'];
            $node = self::_imageTransferChoose(
                $id,
                $generation,
                $candidates[$id] ?? [],
                $nodes,
                $pins
            );
            $item = [
                'id' => $id,
                'name' => (string)$row['imageName'],
                'generation' => $generation,
                'size' => $sizes[$id] ?? 0,
                'transferable' => isset($node['offer']),
            ];
            $createdTime = RemotePull::captureTime($row['imageDateTime']);
            if ($item['transferable'] && null !== $createdTime) {
                $item['createdTime'] = $createdTime;
            }
            $out[] = $item;
        }
        self::printer(
            V1Shape::envelope($out, 0, count($out), null, null),
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * POST /imagetransfer/{id}: a transfer grant for one image (ADR 0055, D4).
     *
     * v1 only, Bearer only. The grant names one node, the generation, the
     * sha256 of the manifest that node serves, the node's URL and pin, and a
     * transfer token. Only the token's sha256 is stored, with the API token
     * that minted it. The answer is never cached.
     *
     * @param int $id The image.
     *
     * @return void
     */
    public static function imageTransferGrant($id)
    {
        if (self::_imageTransferRefused()) {
            return;
        }
        $id = (int)$id;
        $image = ContentToken::rows(
            'SELECT `imageGeneration` FROM `images` WHERE `imageID` = :id '
            . 'AND `imageAllowRemotePull` = 1',
            [':id' => $id]
        )[0] ?? null;
        // A missing image, one without the Allow remote pull box and one
        // outside the caller's scope answer alike.
        if (null === $image || !Authorization::objectInScope('image', $id)) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
            return;
        }
        $generation = (int)$image['imageGeneration'];
        $node = self::_imageTransferNode($id, $generation);
        $manifest = isset($node['offer'])
            ? ContentEndpoint::manifestBody(
                $id,
                $generation,
                ['rows' => [ContentToken::class, 'rows']]
            )
            : null;
        if (!isset($node['offer']) || null === $manifest) {
            // No manifest rows is "not verified" too: nothing is pullable.
            $reason = isset($node['reason']) ? $node['reason'] : 'not_verified';
            self::refuse(
                HTTPResponseCodes::HTTP_CONFLICT,
                'imagetransfer.' . $reason,
                'no_serving_node' === $reason
                    ? _('No server that holds this image can serve it over HTTPS.')
                    : _('No server holds a verified copy of this image.')
            );
            return;
        }
        $definition = self::importExportPage('image', 'export');
        $row = null === $definition ? null : $definition->exportRow($id);
        if (null === $row) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('image')
            );
            return;
        }
        // 64 hex characters, as the task token is. Only the hash is stored.
        $token = bin2hex(random_bytes(32));
        // The storage zone is the clock APIToken uses for atExpires, so
        // content.php compares ctExpires against the same clock.
        $expires = self::niceDate('now')
            ->modify('+' . self::IMAGE_TRANSFER_TTL . ' seconds');
        $stored = self::$DB->query(
            'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, '
            . '`ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`) '
            . 'VALUES (:hash, :image, :gen, :node, :api, :expires)',
            [],
            [
                ':hash' => hash('sha256', $token),
                ':image' => $id,
                ':gen' => $generation,
                ':node' => $node['nodeID'],
                ':api' => self::$_bearerTokenID,
                ':expires' => $expires->format('Y-m-d H:i:s'),
            ]
        );
        // query() returns its object also when the statement failed.
        if (!empty($stored->error)) {
            self::refuse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                'server.internal',
                _('The transfer grant could not be saved.')
            );
            return;
        }
        // The grant holds a credential: no cache may keep it.
        if (!headers_sent()) {
            header('Cache-Control: no-store');
        }
        self::printer(
            [
                'image' => $row,
                'generation' => $generation,
                'manifest' => hash('sha256', $manifest),
                'url' => $node['offer']['url'],
                'pin' => $node['offer']['pin'],
                'token' => $token,
                'expires' => gmdate('Y-m-d\TH:i:s\Z', $expires->getTimestamp()),
            ],
            HTTPResponseCodes::HTTP_CREATED
        );
    }
    /**
     * Answers a webhook refusal and ends the request.
     *
     * The caller cannot tell another owner's endpoint from a missing one: both
     * are 404 with the body of a real miss. Every other refusal carries its
     * stable problem code, and a field refusal also names the field.
     *
     * @param WebhookProblem $e The refusal.
     *
     * @return void
     */
    private static function _sendWebhookProblem(WebhookProblem $e)
    {
        if (HTTPResponseCodes::HTTP_NOT_FOUND === $e->status) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound('webhook')
            );
            return;
        }
        $extra = '' !== $e->field
            ? self::_fieldProblem($e->field, $e->problemCode, $e->getMessage())
            : ['code' => $e->problemCode];
        self::setErrorMessage($e->getMessage(), $e->status, $extra);
    }
    /**
     * Prints one webhook endpoint, or a delivery, as a single object.
     *
     * Through printer(), so the secret strip and the v1 shaping run. The
     * endpoint class is stamped for the strip: the row is built without the
     * stored secret fields, and the strip is the second guard. A `secret` key
     * is the plaintext of create and rotate, and is not a stored field.
     *
     * @param array $row  The response object.
     * @param int   $code The status.
     *
     * @return void
     */
    private static function _webhookPrintOne(array $row, $code)
    {
        self::_armV1('single', 'webhookendpoint');
        self::$emitClassname = 'webhookendpoint';
        self::printer($row, $code);
    }
    /**
     * Prints one page of webhook rows in the list shape.
     *
     * @param array  $rows      The response rows.
     * @param int    $total     The count over every page.
     * @param int    $start     The first row of this page.
     * @param int    $length    The page size.
     * @param string $classname The class that shapes the rows' columns.
     *
     * @return void
     */
    private static function _webhookPrintList(array $rows, $total, $start, $length, $classname)
    {
        self::$data = [
            'data' => $rows,
            'recordsTotal' => (int)$total,
            'recordsFiltered' => (int)$total
        ];
        self::paginate(['start' => $start, 'length' => $length]);
        $vars = self::_classVars($classname);
        self::_armV1(
            'list',
            $classname,
            (array)$vars['databaseFields'],
            (string)$vars['databaseTable']
        );
        self::$emitClassname = $classname;
        self::printer(self::$data, HTTPResponseCodes::HTTP_SUCCESS);
    }
    /**
     * Lists the webhook endpoints the caller owns, or all for a '*' holder.
     *
     * @return void
     */
    public static function webhookList()
    {
        list($start, $length) = Endpoints::page(
            self::queryParam('start'),
            self::queryParam('length')
        );
        list($rows, $total) = Endpoints::rows($start, $length);
        self::_webhookPrintList($rows, $total, $start, $length, 'webhookendpoint');
    }
    /**
     * Creates a webhook endpoint. The signing secret is in this answer and
     * nowhere else, ever: only its hash and its ciphertext are stored.
     *
     * Idempotency-Key is not read here, on purpose. The replay store keeps
     * the body of the first answer for 24 hours, and that body holds the
     * plaintext secret. A client that must not create twice lists the
     * endpoints first.
     *
     * @return void
     */
    public static function webhookCreate()
    {
        $vars = self::_requestObject();
        try {
            list($endpoint, $secret) = Endpoints::create(get_object_vars($vars));
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        $row = Endpoints::present($endpoint) + ['secret' => $secret];
        // v1 only: 201 and where the new object lives, as for a generic
        // create (ADR 0050 section 9). Unversioned answers 200.
        if (Problem::$strict) {
            self::_v1Location('webhook', $row['id']);
        }
        self::_webhookPrintOne(
            $row,
            Problem::$strict
                ? HTTPResponseCodes::HTTP_CREATED
                : HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Reads one webhook endpoint.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookGet($id)
    {
        try {
            $endpoint = Endpoints::findOrFail($id);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::_webhookPrintOne(
            Endpoints::present($endpoint),
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Edits a webhook endpoint. PUT and PATCH are this one route.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookUpdate($id)
    {
        $vars = self::_requestObject();
        try {
            $endpoint = Endpoints::update($id, get_object_vars($vars));
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::_webhookPrintOne(
            Endpoints::present($endpoint),
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Deletes a webhook endpoint with its deliveries and attempts.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookDelete($id)
    {
        try {
            Endpoints::delete($id);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::printer(
            ['id' => (int)$id, 'msg' => _('success')],
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Rotates the signing secret. The new secret is in this answer and
     * nowhere else, ever. The old one keeps working for 24 hours.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookRotate($id)
    {
        try {
            list($endpoint, $secret) = Endpoints::rotate($id);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::_webhookPrintOne(
            Endpoints::present($endpoint) + ['secret' => $secret],
            HTTPResponseCodes::HTTP_SUCCESS
        );
    }
    /**
     * Queues one test delivery for one endpoint. The sender sends it on its
     * next pass, so the answer is 202 and the delivery is pending.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookTest($id)
    {
        try {
            $deliveryID = Endpoints::testSend($id);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::printer(
            ['id' => $deliveryID, 'state' => 'pending'],
            HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
    /**
     * One page of an endpoint's deliveries, newest first.
     *
     * @param int $id The endpoint.
     *
     * @return void
     */
    public static function webhookDeliveries($id)
    {
        list($start, $length) = Endpoints::page(
            self::queryParam('start'),
            self::queryParam('length')
        );
        try {
            list($rows, $total) = Endpoints::deliveries($id, $start, $length);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        // v1 only: attempts[].time leaves as zoned RFC 3339, like every other
        // v1 date-time. The unversioned wire keeps the stored string (ADR 0050).
        if (Problem::$strict) {
            $rows = self::_v1DeliveryTimes($rows);
        }
        self::_webhookPrintList($rows, $total, $start, $length, 'webhookdelivery');
    }
    /**
     * Rewrites attempts[].time of delivery rows to v1 spelling.
     *
     * webhookAttempts.watTime is a DATETIME, so V1Shape::dateTimeOut() reads
     * it with the same zone context every other v1 date-time uses. A value it
     * cannot place (the boundary window) answers null, as elsewhere on v1.
     * nextAttempt is not done here: _v1Shape() already shapes it, because it
     * is a databaseFields key of WebhookDelivery (wdlNextAttempt).
     *
     * @param array $rows The rows Endpoints::deliveries() built.
     *
     * @return array
     */
    private static function _v1DeliveryTimes(array $rows)
    {
        $ctx = self::_v1Context();
        foreach ($rows as &$row) {
            // Endpoints::deliveries() always sets 'attempts' to an array.
            foreach ($row['attempts'] as $i => $attempt) {
                $row['attempts'][$i]['time'] = V1Shape::dateTimeOut(
                    $attempt['time'],
                    V1Shape::DATETIME,
                    $ctx
                );
            }
        }
        unset($row);
        return $rows;
    }
    /**
     * Puts a dead or delivered delivery back to pending. The sender sends it
     * on its next pass, so the answer is 202.
     *
     * @param int $id The delivery.
     *
     * @return void
     */
    public static function webhookRedeliver($id)
    {
        try {
            Endpoints::redeliver($id);
        } catch (WebhookProblem $e) {
            self::_sendWebhookProblem($e);
            return;
        }
        self::printer(
            ['id' => (int)$id, 'state' => 'pending'],
            HTTPResponseCodes::HTTP_ACCEPTED
        );
    }
    /**
     * Serves an OpenAPI description of this server's API.
     *
     * Needs a login. It carries no data, but it names this server's
     * installed plugins, its build and its address, so it is not served to
     * an anonymous caller. Any signed-in caller may read it.
     *
     * Built per request rather than read from a shipped file, because
     * $validClasses and the sensitive-field lists are both mutated at
     * runtime by plugin hooks; a static file would describe the classes FOG
     * ships with rather than the ones this server actually exposes. See
     * OpenAPI for what the generator can and cannot derive.
     *
     * @return void
     */
    public static function openapi()
    {
        self::$data = OpenAPI::document();
    }
    /**
     * Streams a full SQL backup of the FOG database.
     *
     * Token-authenticated, headless equivalent of the management
     * "Export Database" button (management/export.php?type=sql), which
     * requires a logged-in session and CSRF token and so cannot be used
     * by scripts. This endpoint relies only on the standard API auth
     * already enforced in the constructor (a Bearer token, or fog-api-token
     * plus an api-enabled fog-user-token, or HTTP basic auth) and reuses
     * Schema::exportdb() so the dump matches the web UI byte-for-byte.
     *
     * The dump is streamed as an attachment; we exit afterward to keep
     * printer() from appending JSON to the SQL body.
     *
     * @return void
     */
    public static function export()
    {
        /**
         * Belt-and-suspenders: this streams the entire database, so never
         * serve it to an unauthenticated caller even if the routing
         * whitelist is ever mis-scoped again. A valid session bypasses
         * the token checks exactly as the constructor does.
         */
        if (!self::$FOGUser->isValid()) {
            self::_testToken();
            self::_testAuth();
        }
        $backup_name = sprintf(
            'fog_backup_%s.sql',
            self::formatTime('now', 'Ymd_His')
        );
        (new Schema())->exportdb($backup_name);
        exit;
    }
    /**
     * Builds the management page of a class, the way the UI builds it for
     * sub=export and sub=import, so the API runs the page's own code (#2279).
     *
     * The page constructor reads the globals $node and $sub, which the web
     * dispatcher sets and the API does not. They are set for the build and put
     * back after, even when the build throws.
     *
     * It also reads the global $id, which the web request fills from ?id=.
     * With one set, the constructor loads that object (and some write to it)
     * or redirects when it is not valid. The API names no object here, so
     * $id is null for the build, and a request's id is hidden from
     * $_GET and $_POST for the same time.
     *
     * @param string $class  A route class from IMPORT_EXPORT_CLASSES.
     * @param string $action 'export' or 'import'.
     *
     * @return \FOG\Base\FOGPage|null Null when the class has no such page.
     */
    public static function importExportPage($class, $action)
    {
        $class = strtolower((string)$class);
        if (!in_array($class, self::IMPORT_EXPORT_CLASSES, true)) {
            return null;
        }
        $pageNode = Authorization::API_CLASS_ENTITIES[$class];
        $pageClass = FOGBase::qualify(ucfirst($pageNode) . 'Management');
        if (!class_exists($pageClass)) {
            return null;
        }
        $saved = [];
        foreach (['node', 'sub', 'id'] as $name) {
            $saved[$name] = [
                array_key_exists($name, $GLOBALS),
                $GLOBALS[$name] ?? null
            ];
        }
        $hadGet = array_key_exists('id', $_GET);
        $hadPost = array_key_exists('id', $_POST);
        $oldGet = $_GET['id'] ?? null;
        $oldPost = $_POST['id'] ?? null;
        $GLOBALS['node'] = $pageNode;
        $GLOBALS['sub'] = $action;
        $GLOBALS['id'] = null;
        unset($_GET['id'], $_POST['id']);
        try {
            return new $pageClass();
        } finally {
            foreach ($saved as $name => $was) {
                if ($was[0]) {
                    $GLOBALS[$name] = $was[1];
                } else {
                    unset($GLOBALS[$name]);
                }
            }
            if ($hadGet) {
                $_GET['id'] = $oldGet;
            }
            if ($hadPost) {
                $_POST['id'] = $oldPost;
            }
        }
    }
    /**
     * The body of the 404 for a class that has no Import/Export page.
     *
     * @return array
     */
    private static function _noSuchRoute()
    {
        return json_decode(Problem::notFound(''), true);
    }
    /**
     * Narrows export rows to the acting user's site scope, by the rule
     * GET /{class}/list applies (_applySiteScope()).
     *
     * @param string $class The route class the rows belong to.
     * @param array  $rows  Rows that each carry their object `id`.
     *
     * @return array The rows the caller may see.
     */
    public static function siteScopedRows($class, array $rows)
    {
        $saved = self::$data;
        self::$data = [
            'data' => $rows,
            'recordsTotal' => count($rows),
            'recordsFiltered' => count($rows)
        ];
        try {
            self::_applySiteScope(strtolower((string)$class));
            $kept = (array)self::$data['data'];
        } finally {
            self::$data = $saved;
        }
        return $kept;
    }
    /**
     * The response headers of an export.
     *
     * @param bool $truncated True when the row cap cut the export short.
     *
     * @return string[]
     */
    public static function exportHeaders($truncated)
    {
        return $truncated ? ['X-FOG-Truncated: 1'] : [];
    }
    /**
     * GET /{class}/export: the fog-export JSON document for every row of the
     * class (#2279).
     *
     * The same document "JSON (All)" writes on the class's Export page, from
     * the same code (FOGPage::exportJson()). It is the document itself, not
     * wrapped in the usual envelope. It never carries a password hash. Auth
     * is the Route constructor's, and the permission is {class}.view.
     *
     * Only the rows the caller's site scope allows, as GET /{class}/list.
     * Up to the row cap; past it the document says "truncated": true and the
     * response carries X-FOG-Truncated: 1.
     *
     * @param string $class The class to export.
     *
     * @return void
     */
    public static function classExport($class)
    {
        try {
            $page = self::importExportPage($class, 'export');
            if (null === $page) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    json_encode(self::_noSuchRoute())
                );
                return;
            }
            $truncated = false;
            $scope = strtolower((string)$class);
            // ?group=<name> narrows a host export to the group's hosts and a
            // group export to the group (ADR 0055 D10). An unknown name is a
            // 404, never an export of every row.
            $groupName = trim((string)self::queryParam('group'));
            if ('' !== $groupName && in_array($scope, ['host', 'group'], true)) {
                $st = self::$DB->link()->prepare(
                    'SELECT `groupID` FROM `groups` WHERE `groupName` = :n LIMIT 1'
                );
                $st->execute([':n' => $groupName]);
                $groupID = (int)$st->fetchColumn();
                // The link is unbuffered: an open cursor fails the next query (2014).
                $st->closeCursor();
                // A group outside the caller's site scope answers as unknown,
                // so the name of a group cannot be probed.
                $inScope = Authorization::scopedObjectIDs('group');
                if (is_array($inScope) && !in_array($groupID, array_map('intval', $inScope), true)) {
                    $groupID = 0;
                }
                if ($groupID < 1) {
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        json_encode(['error' => _('No group has this name.')])
                    );
                    return;
                }
                $document = FOGPage::exportGroupJson($page, $scope, $groupID, $truncated);
            } else {
                $document = $page->exportJson($scope, $truncated);
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
            return;
        }
        foreach (self::exportHeaders($truncated) as $line) {
            header($line);
        }
        self::sendResponse(HTTPResponseCodes::HTTP_SUCCESS, $document);
    }
    /**
     * POST /{class}/import: imports the request body, a fog-export JSON
     * document or a CSV (#2279).
     *
     * Answers what the Import page answers: 202 with msg or warning and a
     * title, 400 or 500 with error and a title. The permission is
     * {class}.create.
     *
     * @param string $class The class to import into.
     *
     * @return void
     */
    public static function classImport($class)
    {
        list($code, $answer) = self::importRequest(
            $class,
            (string)file_get_contents('php://input'),
            (string)filter_input(INPUT_SERVER, 'CONTENT_TYPE')
        );
        self::sendResponse($code, json_encode($answer));
    }
    /**
     * Decides what an import request answers.
     *
     * Split from classImport() so a test can run it without a web server.
     * The body is JSON for a JSON Content-Type, CSV for a CSV one, and is
     * sniffed (first non-blank byte "{" or "[") for any other, as the Import
     * page does for a name it does not know. A CSV is never sniffed: its
     * first cell may start with "[".
     *
     * @param string $class       The route class.
     * @param string $body        The request body.
     * @param string $contentType The Content-Type header, '' for none.
     *
     * @return array [int $httpStatus, array $body]
     */
    public static function importRequest($class, $body, $contentType)
    {
        try {
            $page = self::importExportPage($class, 'import');
            if (null === $page) {
                return [
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    self::_noSuchRoute()
                ];
            }
            if ('' === trim($body)) {
                // A form upload leaves php://input empty: PHP moves the file
                // to $_FILES. Say how to send it.
                $form = 0 === strpos(
                    strtolower(trim($contentType)),
                    'multipart/form-data'
                );
                return [
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    [
                        'error' => $form
                            ? _('The request body is empty. Send the file as '
                                . 'the request body, not as a form upload: '
                                . 'curl --data-binary @file.csv with a '
                                . 'Content-Type of text/csv.')
                            : _('The request body is empty.'),
                        'title' => _('Import Failed')
                    ]
                ];
            }
            $type = strtolower(trim((string)strtok($contentType, ';')));
            if (false !== strpos($type, 'json')) {
                $isJson = true;
            } elseif (false !== strpos($type, 'csv')) {
                $isJson = false;
            } else {
                $first = substr(ltrim($body, " \t\r\n\xEF\xBB\xBF"), 0, 1);
                $isJson = '{' === $first || '[' === $first;
            }
            return $page->importText($body, $isJson);
        } catch (\Exception $e) {
            // An exception from outside importText(), such as building the
            // page: a generic message, because that text can name tables and
            // columns. What importText() answers, a per-row message
            // included, is what the Import page shows, and passes through.
            // The cause is logged with the request id, so the generic
            // message below can be traced (ADR 0049 rule 5).
            Problem::logInternal($e, 'import');
            return [
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                [
                    'error' => _('The import failed.'),
                    'title' => _('Import Failed')
                ]
            ];
        }
    }
    /**
     * Flushes the per-process settings cache and raises the cross-process
     * flush signal. Auth is enforced by the constructor.
     *
     * @return void
     */
    public static function settingsCacheFlush()
    {
        FOGBase::clearSettingsCache();
        self::$data = ['status' => 'flushed'];
    }
    /**
     * Read-only view of the settings cache (counters + cached key names and
     * ages, never values). Auth is enforced by the constructor.
     *
     * @return void
     */
    public static function settingsCacheView()
    {
        self::$data = FOGBase::getSettingsCacheStats();
    }
    /**
     * Reloads every global setting into the cache in a single query and
     * raises the cross-process flush signal. Auth is enforced by the
     * constructor.
     *
     * @return void
     */
    public static function settingsCacheRefresh()
    {
        self::$data = [
            'status' => 'refreshed',
            'count' => FOGBase::refreshSettingsCache(),
        ];
    }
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
    private static function _listPageVars($inputoverride)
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
        $qsLen = self::queryParam('length');
        if ($qsLen !== null && $qsLen !== ''
            && !isset($pass_vars['length'])
        ) {
            $pass_vars['length'] = (int)$qsLen;
            $qsStart = self::queryParam('start');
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
     * @param array|null $pageVars The parsed page request, or null.
     *
     * @return array|null The same, clamped where it applies.
     */
    private static function _clampExpandPage($pageVars)
    {
        if (self::$getterDepth !== 0
            || !self::expandRequested()
            || null === $pageVars
        ) {
            return $pageVars;
        }
        $len = isset($pageVars['length'])
            ? (int)$pageVars['length']
            : 0;
        if ($len <= 0 || $len > self::EXPAND_MAX_ITEMS) {
            $pageVars['length'] = self::EXPAND_MAX_ITEMS;
            if (!isset($pageVars['start'])) {
                $pageVars['start'] = 0;
            }
        }
        return $pageVars;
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
        $whereItems = self::handleWhereItems($whereItems, $class);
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
            $whereItems = self::getsearchbody($class);
        }
        // The route's own read has now taken the request's filter. A filter
        // still captured is the one a path filter outranked: drop it, so no
        // later pass can read it without the key checks.
        if (!$inputoverride) {
            self::takeRequestFilter();
        }
        return $whereItems;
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
     * @param string $classname  The lowercased class being listed. By ref.
     * @param object $classman   The manager. By ref.
     * @param array  $tmpcolumns The manager's columns. Consumed here.
     * @param mixed  $tableID    Out. The database column holding the primary
     *                           key; see _gridColumns().
     *
     * @return array The column definitions.
     */
    private static function _listColumns(
        &$classname,
        &$classman,
        $tmpcolumns,
        &$tableID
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
        $columns = self::_gridColumns($classname, $tmpcolumns, $tableID);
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
            self::unfilterableFields($classname),
            'nosearch'
        );
        // The same for ordering: a DataTables order[] on a column whose value
        // is hidden for some rows, or that the emitter strips, ranks the
        // rows by it and so is a way to read it. Both lists are flagged.
        // See order().
        return self::_flagColumns(
            $columns,
            array_merge(
                self::unfilterableFields($classname),
                self::_hiddenValueFields($classname)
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
     * Takes the payload and returns it rather than reading and writing
     * self::$data, and that is the whole reason this is a function at all.
     * Serializing a row calls getter()/expandRelations()/plugin hooks, which
     * reach helpers like getIds() that overwrite the shared static
     * self::$data -- getIds even leaves it an empty string. The old inline
     * form had to snapshot the payload into a local, enrich that, and put it
     * back; passing it in and out says the same thing in the signature, and
     * makes it impossible to forget the restore.
     *
     * Returns its input untouched when there is nothing to expand, so the
     * caller has no condition to get wrong.
     *
     * @param mixed  $listData  The list payload from complex().
     * @param string $class     The class being listed, as the caller spelled it.
     * @param string $classname The lowercased class being listed.
     *
     * @return mixed The payload, with the requested relations inlined.
     */
    private static function _listExpandRows($listData, $class, $classname)
    {
        if (self::$getterDepth !== 0
            || !self::expandRequested()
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
        self::primeRel($class, array_column($rows, 'id'));
        foreach ($rows as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $rid = isset($row['id']) ? (int)$row['id'] : 0;
            if ($rid < 1) {
                continue;
            }
            $robj = self::rel($class, $rid);
            if (!$robj->isValid()) {
                continue;
            }
            // Inline ONLY the requested relations onto the flat grid
            // row. Merging the full getter() output here would drag in
            // every relation the entity's base serialization embeds
            // (for Host: inventory/image/hostalo/macs),
            // which defeats the selective contract of ?expand=token.
            $exp = self::expandRelations($classname, $robj, $row);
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
        // First, before any nested read of the same class (#2719).
        $ownerScope = self::_takeOwnerScopeRead($class);
        // The related rows this read reports are narrowed too (#2725).
        $narrowSet = self::_beginNarrowRead($ownerScope);
        // The dispatched search, active or pendingmacs read, once.
        $v1Listing = null !== self::$_v1Listing
            && 0 === self::$_internalReadDepth
            && strtolower((string)$class) === self::$_v1Listing;
        if ($v1Listing) {
            self::$_v1Listing = null;
        }
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            $pass_vars = self::_listPageVars($inputoverride);
            self::parseExpand();
            $pass_vars = self::_clampExpandPage($pass_vars);
            if (empty($orderby)) {
                $orderby = 'name';
            }
            $whereItems = self::_listWhereItems(
                $class,
                $whereItems,
                $inputoverride
            );

            self::$data = [];
            // Fresh per grid -- see $relCache and rel().
            self::$relCache = [];
            self::$hostGroupCache = [];
            self::$groupGrantCache = [];
            self::$menuNetworkCache = [];
            $classname = strtolower($class);
            $classman = self::getClass("{$classname}manager");
            $table = $classman->getTable();
            $sqlstr = $classman->getQueryStr();
            $fltrstr = $classman->getFilterStr();
            $ttlstr = $classman->getTotalStr();
            $tmpcolumns = $classman->getColumns();

            $classVars = self::_classVars($class);

            // ?sort= and ?fields= of the dispatched list route only, and
            // checked here, before the first query is built or run.
            $querySort = null;
            $cursorRaw = null;
            if ($ownerScope
                && 'list' === self::$_queryRoute
                && !self::$countOnly
            ) {
                $querySort = self::_requestSort($class);
                self::_armFields($class, 'list');
                $cursorRaw = self::queryParam('cursor');
            }

            // Operator maps (a[gte]=x) are compiled apart from the plain
            // filters: bound, and ANDed on. $whereItems itself stays whole,
            // because _applySettingValueScope() reads it.
            list($plainItems, $opItems) = self::_splitOperatorItems($whereItems);
            $opBindings = [];
            $where = self::_buildSql(
                '',
                $classVars,
                $plainItems,
                true,
                $operator,
                $orderby
            );
            $where = self::_andWhere(
                $where,
                self::_operatorWhere($classVars, $opItems, $opBindings)
            );
            // An explicit filter on a setting's value, in any form, never
            // counts or lists a sensitive setting: the exclusion is in the
            // SQL, so the rows, recordsFiltered and /count agree. A search
            // box is handled on the value column itself, below.
            if ('setting' === $classname) {
                $where = self::_andWhere(
                    $where,
                    self::_sensitiveSettingExclusion(
                        $classVars,
                        $whereItems,
                        $opBindings
                    )
                );
            }

            $columns = self::_listColumns(
                $classname,
                $classman,
                $tmpcolumns,
                $tableID
            );
            if ('setting' === $classname) {
                $columns = self::_hideSensitiveValueSearch($columns, $classVars);
            }
            // The v1 shaping of the dispatched list only, as ?fields= above.
            if ((($ownerScope && 'list' === self::$_queryRoute) || $v1Listing)
                && !self::$countOnly
            ) {
                self::_armV1(
                    'list',
                    $classname,
                    self::_v1ColumnMap($columns),
                    (string)$table
                );
            }

            // ?cursor= : keyset paging. Plans the ORDER BY, the keyset clause
            // and the page size, and checks the cursor, before any query.
            $cursorPlan = null;
            if (null !== $cursorRaw) {
                $cursorPlan = self::_cursorPlan(
                    $classVars,
                    $columns,
                    $querySort,
                    (string)$cursorRaw,
                    $pass_vars,
                    $opBindings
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
            // A list a person sees also hides rows on another site's host or
            // group (#2719, #3414). An internal read opts out by name.
            if (self::_ownerScopeOn($ownerScope)) {
                $scopeWhere = self::_andWhere(
                    $scopeWhere,
                    self::_ownerScopeWhere($classname, $classVars, $table)
                );
            }
            self::$data = FOGManagerController::complex(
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
                self::$countOnly,
                $querySort,
                $opBindings,
                null === $cursorPlan ? null : $cursorPlan['keyset']
            );
            if (null !== $cursorPlan) {
                self::$data = self::_cursorTrim(self::$data, $cursorPlan);
            }
            self::$HookManager->processEvent(
                'API_MASSDATA_MAPPING',
                [
                    'data' => &self::$data,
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
            self::_applySiteScope($classname);
            self::_applySettingValueScope(
                $classname,
                null !== $pass_vars ? $pass_vars : [],
                is_array($whereItems) ? $whereItems : []
            );
            self::$data['_lang'] = $classname;
            // A group's member count counts only the caller's hosts (#2725).
            if ('group' === $classname) {
                self::$data = self::_narrowGroupListCounts(self::$data);
            }
            self::$data = self::_listExpandRows(
                self::$data,
                $class,
                $classname
            );
            if (null !== $cursorPlan) {
                self::_cursorEnvelope($cursorPlan);
            } else {
                self::paginate(null !== $pass_vars ? $pass_vars : []);
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
        } finally {
            if ($narrowSet) {
                self::$_narrowRead = false;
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
    private static function _gridColumns($classname, $tmpcolumns, &$tableID)
    {
        $columns = [];
        // Setup our columns to return
        foreach ((array)$tmpcolumns as $common => &$real) {
            switch ($common) {
                case 'id':
                    $tableID = $real;
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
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
                    list($linkNode, $linkClass) = self::ENTITY_LINK_COLUMNS[$common];
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common
                    ];
                    $columns[] = self::_entityLinkColumn(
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
                        $real,
                        'hostLink',
                        'host',
                        function ($d, $row) use ($classname) {
                            if (!$d) {
                                return self::EMPTY_CELL;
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
                                    self::_hostLabel($d, $row, $classname)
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
                        $real,
                        'imageLink',
                        'Image',
                        function ($d, $row) use ($classname) {
                            if (!$d) {
                                return self::EMPTY_CELL;
                            }
                            // imaginglog stored the image NAME in this
                            // column and needed a lookup by name; it is gone
                            // (ADR 0022), and every remaining class stores an
                            // id. taskLog's own image name is a separate key
                            // and does not come through here.
                            $image = self::rel('Image', $d);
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
                        $real,
                        'arch',
                        'Architecture',
                        function ($d, $row) {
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

                            return (string)self::rel('Architecture', $d)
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
                        $real,
                        'sitescope',
                        'NetworkScope',
                        function ($d, $row) {
                            if (!$d) {
                                return '';
                            }

                            return (string)self::rel('NetworkScope', $d)
                                ->get('name');
                        }
                    );
                    break;
                case 'mem':
                    $columns[] = [
                        'db' => $real,
                        'dt' => $common,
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
                    'prime' => function ($rows) use ($groupScope) {
                        self::_primeHostGroups(
                            array_column((array) $rows, 'hostID'),
                            $groupScope
                        );
                    },
                    'formatter' => function ($d, $row) {
                        // PLAIN TEXT, no markup, for the reason the sbstate
                        // column states: registerExportTable() escapes each
                        // cell, so a chip baked in here lands in the CSV as
                        // a literal <span> (GH-1446). fog.host.list.js
                        // renders the chips from groups_list below, and only
                        // for type === 'display'.
                        return implode(
                            ', ',
                            array_column(self::_hostGroups($row), 'name')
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
                    'formatter' => function ($d, $row) {
                        return self::_hostGroups($row);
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
                    'prime' => function ($rows) {
                        self::_primeGroupGrants(
                            array_column((array) $rows, 'groupID')
                        );
                    },
                    'formatter' => function ($d, $row) {
                        // PLAIN TEXT, no markup: registerExportTable()
                        // escapes each cell, so a badge baked in here lands
                        // in the CSV as a literal <span> (GH-1446).
                        return implode(', ', self::_groupGrants($row));
                    }
                ];
                // The same strings as a list, for the renderer. Rides along
                // in the JSON with no header of its own, as groups_list and
                // primac_vendor do, so it never reaches the CSV export.
                $columns[] = [
                    'dt' => 'grants_list',
                    'formatter' => function ($d, $row) {
                        return self::_groupGrants($row);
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
                    'prime' => function ($rows) {
                        self::_primeMenuNetworks(
                            array_column((array) $rows, 'pxeID')
                        );
                    },
                    'formatter' => function ($d, $row) {
                        // PLAIN TEXT, no markup: registerExportTable()
                        // escapes each cell (GH-1446).
                        $names = self::_menuNetworks($row);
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
                            return self::EMPTY_CELL;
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
                    'prime' => function ($rows) {
                        self::primeRel(
                            'Group',
                            array_column((array) $rows, 'stGroupHostID')
                        );
                        self::primeRel(
                            'Host',
                            array_column((array) $rows, 'stGroupHostID')
                        );
                    },
                    'formatter' => function ($d, $row) {
                        $linkName = $row['stIsGroup'] ? 'group' : 'host';
                        $capName = $row['stIsGroup'] ? 'Group' : 'Host';
                        $itemName = self::rel($capName, $d)->get('name');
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
                    if (!self::$apiRequest) {
                        $date = self::toDisplay($date);
                    }
                    return $date->format(
                        $display ? self::displayFormat('datetime') : 'Y-m-d H:i:s'
                    );
                };
                $columns[] = [
                    'db' => 'stID',
                    'dt' => 'starttime',
                    'formatter' => function ($d, $row) use ($startTime) {
                        return $startTime($d, $row, false);
                    }
                ];
                if (!self::$apiRequest) {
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
                    'stTaskTypeID',
                    'taskTypeName',
                    'TaskType',
                    function ($d, $row) {
                        return self::rel('TaskType', $d)->get('name');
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
                    'fdqState',
                    'taskstateicon',
                    'taskstate',
                    function ($d, $row) {
                        return self::rel('taskstate', $d)->get('icon');
                    }
                );
                $columns[] = self::relColumn(
                    'fdqState',
                    'taskstatename',
                    'taskstate',
                    function ($d, $row) {
                        return self::rel('taskstate', $d)->get('name');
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
                $snapinTaskHost = function ($jobID) {
                    $host = self::rel('snapinjob', $jobID)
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
                    'stJobID',
                    'hostID',
                    'snapinjob',
                    function ($d, $row) use ($snapinTaskHost) {
                        $host = $snapinTaskHost($d);
                        return $host ? $host->get('id') : '';
                    }
                );
                $columns[] = [
                    'db' => 'stJobID',
                    'dt' => 'hostname',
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
                    'stState',
                    'taskstateicon',
                    'taskstate',
                    function ($d, $row) {
                        return self::rel('taskstate', $d)->get('icon');
                    }
                );
                $columns[] = self::relColumn(
                    'stState',
                    'taskstatename',
                    'taskstate',
                    function ($d, $row) {
                        return self::rel('taskstate', $d)->get('name');
                    }
                );
                $columns[] = self::relColumn(
                    'stSnapinID',
                    'snapinID',
                    'Snapin',
                    function ($d, $row) {
                        return self::rel('Snapin', $d)->get('id');
                    }
                );
                $columns[] = self::relColumn(
                    'stSnapinID',
                    'snapinname',
                    'Snapin',
                    function ($d, $row) {
                        return self::rel('Snapin', $d)->get('name');
                    }
                );
                $columns[] = self::relColumn(
                    'stSnapinID',
                    'snapinLink',
                    'Snapin',
                    function ($d, $row) {
                        if (!$d) {
                            return self::EMPTY_CELL;
                        }
                        return '<a href="../management/index.php?node=snapin&'
                            . 'sub=edit&id='
                            . $d
                            . '">'
                            . '(' . $d . ') - ' . self::rel('Snapin', $d)->get('name')
                            . '</a>';
                    }
                );
                $columns[] = [
                    'db' => 'stCheckinDate',
                    'dt' => 'diff',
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
                        return $taskStates[$id] ?: self::EMPTY_CELL;
                    }
                ];
                // ADR 0023 item 5: the one-line "what happened" the activity
                // viewer shows, in the same output column every source uses.
                $columns[] = [
                    'dt' => 'summary',
                    'formatter' => function ($d, $row) use (
                        &$taskStates,
                        $classname
                    ) {
                        // An error or warning row already IS a sentence
                        // somebody wrote for a person to read (the FOS report
                        // endpoint's message), so it is used as it stands.
                        // Only a state row has to be assembled.
                        $text = isset($row['logText']) ? (string)$row['logText'] : '';
                        if ('' !== $text) {
                            return $text;
                        }
                        $host = self::_hostLabel(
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
                            return $state;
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
                            );
                        }
                        if ('' !== $host) {
                            return sprintf(
                                _('%1$s on %2$s: %3$s'),
                                $what,
                                $host,
                                $state
                            );
                        }
                        return sprintf(_('%1$s: %2$s'), $what, $state);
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
                    'formatter' => function ($d, $row) use ($groupFor) {
                        try {
                            $sn = $groupFor($row['ngID'])
                                ->getMasterStorageNode();
                        } catch (\Exception $e) {
                            $sn = new StorageNode();
                        }
                        // embed(), not getter(): this is a nested entity on
                        // a storagegroup LIST row, and the emitter can only
                        // strip its FTP credential if it is told what class
                        // it is. This one is the reason the registry exists
                        // -- the node's password used to reach anyone with
                        // storagegroup.view through this column.
                        return self::embed('storagegroup', 'masternode', $sn);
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
                    'ngmID',
                    'clientload',
                    'StorageNode',
                    function ($d, $row) {
                        return self::rel('StorageNode', $d)->getClientLoad();
                    }
                );
                $columns[] = self::relColumn(
                    'ngmID',
                    'location_url',
                    'StorageNode',
                    function ($d, $row) {
                        $node = self::rel('StorageNode', $d);
                        return sprintf(
                            '%s://%s/%s',
                            self::$httpproto,
                            // Bracket an IPv6 literal: URL host part.
                            self::urlHost($node->get('ip')),
                            $node->get('webroot')
                        );
                    }
                );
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
                    'utHostID',
                    'hostname',
                    'Host',
                    function ($d, $row) use ($classname) {
                        return self::_hostLabel($d, $row, $classname);
                    }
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
                    'formatter' => function ($d, $row) use ($classname) {
                        $who = isset($row['utUserName'])
                            ? (string)$row['utUserName']
                            : '';
                        $host = self::_hostLabel(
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
     * @param array $pass_vars The resolved pagination request (start/length).
     *
     * @return void
     */
    public static function paginate($pass_vars)
    {
        if (!isset(self::$data['data']) || !is_array(self::$data['data'])) {
            return;
        }
        self::$data['recordsReturned'] = count(self::$data['data']);
        $length = isset($pass_vars['length']) ? (int)$pass_vars['length'] : 0;
        $start = isset($pass_vars['start']) ? (int)$pass_vars['start'] : 0;
        $filtered = isset(self::$data['recordsFiltered'])
            ? (int)self::$data['recordsFiltered']
            : 0;
        // An unpaginated caller no longer gets the whole table -- limit() caps
        // it at MAX_ROWS so a million-row log cannot exhaust PHP mid-fetch. It
        // therefore did receive a page, even though it never asked for one, so
        // it needs the URLs to walk the rest; without them the cap is a wall
        // and the rows behind it are unreachable by that client. The cap is the
        // page size it was served at.
        if ($length <= 0 && !empty(self::$data['truncated'])) {
            $length = FOGManagerController::MAX_ROWS;
        }
        // For the v1 `page` block: where this page starts, and its size when
        // one applies (an unpaginated, uncapped list has none).
        self::$_v1Page = [
            'start' => max(0, $start),
            'length' => $length > 0 ? $length : null
        ];
        if ($length <= 0 || $filtered <= 0) {
            self::$data['firstUrl'] = null;
            self::$data['prevUrl'] = null;
            self::$data['nextUrl'] = null;
            self::$data['lastUrl'] = null;
            return;
        }
        if ($start < 0) {
            $start = 0;
        }
        $lastStart = intdiv(max(0, $filtered - 1), $length) * $length;
        self::$data['firstUrl'] = self::pageUrl(0, $length);
        self::$data['prevUrl'] = $start > 0
            ? self::pageUrl(max(0, $start - $length), $length)
            : null;
        self::$data['nextUrl'] = ($start + $length) < $filtered
            ? self::pageUrl($start + $length, $length)
            : null;
        self::$data['lastUrl'] = self::pageUrl($lastStart, $length);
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
    private static function _requestUrlWith(array $set, array $remove)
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
     * Presents the equivalent of a page's list all but only returns count.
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
        try {
            // GH-707: only recordsFiltered is wanted, so tell listem() to
            // answer with the count queries alone.
            self::$countOnly = true;
            try {
                self::listem($class, $whereItems, $inputoverride, $operator, $orderby);
            } finally {
                self::$countOnly = false;
            }
            self::$data = ['total' => self::$data['recordsFiltered']];
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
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
        self::_everyOwner(
            static function () use ($class, $whereItems, $operator, $orderby) {
                self::count($class, $whereItems, true, $operator, $orderby);
            }
        );
        $result = json_decode(self::getData());
        return (int)($result->total ?? 0);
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
        return self::_everyOwner(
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
        // The rule of the REST read of the class (#2719).
        self::$_ownerScopeClass = strtolower((string)$class);
        try {
            return self::getCount($class, $whereItems);
        } finally {
            self::$_ownerScopeClass = null;
        }
    }
    /**
     * Presents the equivalent of a universal search.
     *
     * @param string   $item  The "search" term.
     * @param bool|int $limit Limit the results?
     *
     * @return void
     */
    public static function unisearch($item = null, $limit = 0)
    {
        try {
            if (null === $item) {
                // The query form. queryParam() rather than filter_input():
                // on a routed path the latter sees nothing (see queryParam).
                // The POST body is the fallback because the sidebar box
                // sends its fields there.
                $item = self::queryParam('q');
                if (null === $item) {
                    $item = filter_input(INPUT_POST, 'q');
                }
                $item = (string)$item;
                $limit = self::queryParam('limit');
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
                if (in_array($search, self::UNSEARCHABLE, true)) {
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
            self::$data = $data;
            // /api/v1 types the ids and names (scorecard row 13). The LAST
            // statement, so it wins over a hook listener. Only for the
            // dispatched route: FOGPage::unisearch() calls this in process.
            if ('unisearch' === (string)(self::$matches['name'] ?? '')) {
                self::_armV1('unisearch', '', $queried);
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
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
        $classVars = self::_classVars($class);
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
        $scopeWhere = self::_requestScopeWhere(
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
                if (!$visible && self::isSensitiveSetting($skey)) {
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
            self::$data = [];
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
            self::listem($classname, ['id' => $ids]);
            self::$HookManager->processEvent(
                'API_MASSDATA_MAPPING',
                [
                    'data' => &self::$data,
                    'classname' => &$classname,
                    'classman' => &$classman
                ]
            );
            self::_applySiteScope($classname);
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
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
     * listem()'s validation against $validClasses, $emitClassname, the HTML
     * name=/id= attributes, and Authorization::resolveApiPermission().
     * $validClasses holds bare lowercase names, and 'fog\items\host' is not
     * a member of it -- the same trap FOGManagerController's __construct
     * documents. So the bare name stays the identifier and only the
     * instantiation is qualified.
     *
     * Not used by the two `new $class($id)` calls in edit() and create()
     * that follow a successful save(). By that point $class holds the saved
     * OBJECT, not its name, and `new $object` is alias-independent already.
     *
     * @param string $class the bare class name the route matched
     * @param mixed  $id    the id to construct with, or null for an empty one
     *
     * @return object
     */
    private static function _newEntity(string $class, $id = null)
    {
        $fqcn = self::qualify($class);

        return null === $id ? new $fqcn() : new $fqcn($id);
    }
    /**
     * Displays the individual item.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    public static function indiv($class, $id)
    {
        // First, before any nested read of the same class (#2719).
        $ownerScope = self::_takeOwnerScopeRead($class);
        // The related rows this read reports are narrowed too (#2725).
        $narrowSet = self::_beginNarrowRead($ownerScope);
        try {
            $classname = strtolower($class);
            // Recorded for printer(): a single-entity payload is flat and does
            // not name its own class.
            self::$emitClassname = $classname;
            // ?fields= of the dispatched single GET only. Checked before the
            // entity is loaded, so an unknown key never reaches the database.
            if ($ownerScope && 'indiv' === self::$_queryRoute) {
                self::_armFields($classname, 'single');
                // And the v1 shaping of the same dispatched read.
                self::_armV1('single', $classname);
            }
            $class = self::_newEntity($class, $id);
            self::_requireFound($class, $ownerScope);
            // A row on another site's host or group reads as missing (#2719).
            if ($ownerScope) {
                self::_assertReadRowInScope(
                    $class,
                    $classname,
                    self::_classVars($classname)
                );
            }
            self::_advertiseETag($class, $classname);
            self::$data = [];
            // Before getter(), not after: getter() now asks wantsExpand()
            // whether to build storagenode's images/snapinfiles, and reading
            // that before it is parsed answers "no" on every request. Nothing
            // else in getter() consults expansion state, and expandRelations()
            // below is unaffected by the move.
            self::parseExpand();
            self::$data = self::getter(
                $classname,
                $class
            );
            self::$data = self::expandRelations(
                $classname,
                $class,
                self::$data
            );
            self::$data = self::enrichPluginItems(
                $classname,
                $class,
                self::$data
            );
            self::$HookManager->processEvent(
                'API_INDIVDATA_MAPPING',
                [
                    'data' => &self::$data,
                    'classname' => &$classname,
                    'class' => &$class
                ]
            );
        } catch (\Exception $e) {
            self::_sendCaught($e);
        } finally {
            if ($narrowSet) {
                self::$_narrowRead = false;
            }
        }
    }
    /**
     * Starts the Idempotency-Key protocol for the request, when it is a REST
     * request that sent the header.
     *
     * The hash input is the logical path (ADR 0050), so /fog/host and
     * /fog/api/v1/host are the same request, and the raw body.
     *
     * @return void
     */
    private static function _idempotencyBegin()
    {
        if (!self::$apiRequest) {
            return;
        }
        // v1 only: the collection URL of the logical path's class, which
        // marks the fingerprint and rebuilds Location on a replayed 201.
        $v1Base = null;
        if (Problem::$strict) {
            $rest = (string)substr(
                self::$_logicalRequestPath,
                strlen(self::$_webrootbase)
            );
            $v1Base = self::$_webrootbase . self::API_V1_SEGMENT . '/'
                . rawurlencode((string)strtok($rest, '/'));
        }
        Idempotency::begin(
            'POST',
            self::$_logicalRequestPath,
            self::_rawRequestBody(),
            $v1Base
        );
    }
    /**
     * The If-Match header of a REST request, or '' for none.
     *
     * Route::delete() is also called by the web tier (the login page, the
     * node-failure clean-up). Those calls are not REST requests and take no
     * precondition, whatever header the page request carried.
     *
     * @return string
     */
    private static function _ifMatch()
    {
        return self::$apiRequest ? ETag::ifMatch() : '';
    }
    /**
     * The entity tag of a loaded object (see ETag).
     *
     * @param object $entity    The loaded object.
     * @param string $classname The lowercased class name.
     *
     * @return string The tag with its quotes.
     */
    private static function _entityTag($entity, $classname)
    {
        return ETag::forEntity(
            $entity,
            array_keys((array)self::_classVars($classname)['databaseFields'])
        );
    }
    /**
     * Sends the ETag of the object the request is about to answer with, and
     * answers 304 when the caller already holds that version.
     *
     * Only the two routes that answer with the object's own state send it:
     * the single GET (`indiv`) and the PUT (`update`), whose answer is the
     * saved object, so its tag is the NEW tag. indiv() also runs inside
     * create(), task() and the web tier's getItem(), none of which is a
     * response about one stored object, so they send nothing. The matched
     * route name tells them apart.
     *
     * The tag is computed right after load(), before getter() and the
     * expansions, so it describes the stored row and nothing the response
     * adds to it.
     *
     * @param object $entity    The loaded object.
     * @param string $classname The lowercased class name.
     *
     * @return void
     */
    private static function _advertiseETag($entity, $classname)
    {
        $route = (string)(self::$matches['name'] ?? '');
        if ('indiv' !== $route && 'update' !== $route) {
            return;
        }
        $tag = self::_entityTag($entity, $classname);
        ETag::send($tag);
        if ('indiv' === $route
            && ETag::matches(ETag::ifNoneMatch(), $tag)
        ) {
            // No body. The headers set so far (ETag, FOG-Request-Id, the
            // rate limit headers) go out with the 304.
            HTTPResponseCodes::breakHead(
                HTTPResponseCodes::HTTP_NOT_MODIFIED,
                ''
            );
        }
    }
    /**
     * Refuses a PUT or a single DELETE whose If-Match does not name the
     * stored version, with 412 and the current tag.
     *
     * Answers through sendResponse(), which ends the request, so this either
     * returns having found the tag in the list or does not return at all.
     *
     * @param object $entity    The loaded object.
     * @param string $classname The lowercased class name.
     * @param string $ifMatch   The If-Match header, not blank.
     *
     * @return void
     */
    private static function _requirePrecondition($entity, $classname, $ifMatch)
    {
        $tag = self::_entityTag($entity, $classname);
        if (ETag::matches($ifMatch, $tag)) {
            return;
        }
        ETag::send($tag);
        self::refuse(
            HTTPResponseCodes::HTTP_PRECONDITION_FAILED,
            'request.precondition_failed',
            _('The object changed since you read it. Read it again and retry the change.')
        );
    }
    /**
     * A request name as the writer stores it, or a 400 for a non-scalar.
     *
     * FOGController::save() trims every string before it writes, so " x" is
     * stored as "x" and would overwrite that row through the unique name
     * index. A duplicate check must test the trimmed name. An array or an
     * object is refused: (string) turns an array into "Array".
     *
     * @param mixed $value the name from the decoded request body
     *
     * @return string the trimmed name
     */
    private static function _requestName($value)
    {
        if (null !== $value && !is_scalar($value)) {
            self::setErrorMessage(
                _('A name must be a string'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return trim((string)$value);
    }
    /**
     * Refuses an edit whose `name` is empty or already taken.
     *
     * Two separate refusals, and the second one is narrower than it looks.
     * A name that already exists is only a collision when it belongs to a
     * DIFFERENT object -- PUTting an object back under its own name is
     * ordinary REST -- so the stored name is compared before refusing.
     * Classes in $nonUniqueNameClasses are exempt entirely.
     *
     * Both answer through setErrorMessage(), which throws, so this either
     * returns having found nothing wrong or does not return at all.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertEditName($class, $classname, $vars)
    {
        $exists = false;
        $var_name = false;
        if (property_exists($vars, 'name')) {
            // The name the writer stores (see _requestName()).
            $name = self::_requestName($vars->name);
            $exists = self::_nameExists($classname, $name);
            $var_name = strtolower($name);
            if (!$var_name) {
                self::setErrorMessage(
                    _('A name must be defined if using the "name" property'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
        }
        $uniqueNames = !in_array($classname, self::$nonUniqueNameClasses);
        if ($uniqueNames
            && $exists
            && $var_name
            && strtolower($class->get('name')) != $var_name
        ) {
            self::setErrorMessage(
                _('Already created'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Refuses a new name for a setting.
     *
     * FOG finds a setting by its name, so the name is its identity and not a
     * label. The stored name is accepted, so a GET then PUT still works.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertSettingName($class, $classname, $vars)
    {
        if ('setting' !== $classname
            || !isset($vars->name)
            || self::_requestName($vars->name) === trim((string)$class->get('name'))
        ) {
            return;
        }
        $message = _('The name of a setting cannot be changed');
        self::setErrorMessage(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('name', 'validation.invalid', $message)
        );
    }
    /**
     * Refuses a value for the key of the entity tags.
     *
     * The server makes that key (ETag::key()). On an edit and on a create, so
     * a deleted key cannot come back with a chosen value.
     *
     * @param string $classname The lowercased class name.
     * @param mixed  $name      The name of the setting.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertTagKeyUnset($classname, $name, $vars)
    {
        // The column compares without case.
        if ('setting' !== $classname
            || !isset($vars->value)
            || !is_scalar($name)
            || 0 !== strcasecmp(trim((string)$name), ETag::KEY_SETTING)
        ) {
            return;
        }
        $message = sprintf(
            _('%s is maintained by the server and cannot be set'),
            ETag::KEY_SETTING
        );
        self::setErrorMessage(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('value', 'validation.invalid', $message)
        );
    }
    /**
     * The scoped node a body field names, or null when it names none.
     *
     * @param string      $classname The lowercased class name.
     * @param string      $key       The field.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit, else null.
     *
     * @return string|null
     */
    private static function _referenceNode($classname, $key, $vars, $class = null)
    {
        if ('agentwake' === $classname
            && in_array($key, ['targetID', 'senderID'], true)
        ) {
            return 'host';
        }
        if ('multicastsession' === $classname && 'image' === $key) {
            return 'image';
        }
        // The column of the name compares without case.
        if ('setting' === $classname && 'value' === $key) {
            $name = null !== $class ? $class->get('name') : ($vars->name ?? '');
            return [
                'FOG_QUICKREG_IMG_ID' => 'image',
                'FOG_QUICKREG_GROUP_ASSOC' => 'group',
            ][is_scalar($name) ? strtoupper(trim((string)$name)) : ''] ?? null;
        }
        if (!isset(self::REFERENCE_SCOPE_FIELDS[$key])) {
            return null;
        }
        // A group task keeps its group's id in hostID.
        if ('scheduledtask' === $classname && 'hostID' === $key) {
            // isset, not property_exists: _applyEditFields() skips a null
            // field, so a null isGroupTask leaves the stored flag in force.
            $isGroup = isset($vars->isGroupTask)
                ? $vars->isGroupTask
                : (null !== $class ? $class->get('isGroupTask') : 0);
            return $isGroup ? 'group' : 'host';
        }
        return self::REFERENCE_SCOPE_FIELDS[$key];
    }
    /**
     * Refuses the object of a fixed route when the caller may not see it.
     *
     * The unversioned API gets the 403 of the generic routes. On /api/v1 the
     * route must answer as for a missing object, in its own words. Another
     * text would tell the caller that the object exists.
     *
     * @param string $class The class of the object.
     * @param int    $id    The id from the path.
     *
     * @return bool True when the route must answer that nothing is there.
     */
    private static function _refuseHidden($class, $id)
    {
        if (Authorization::objectInScope($class, (int)$id)) {
            return false;
        }
        if (!Problem::$strict) {
            Authorization::requireApiObjectScope($class, (int)$id);
        }

        return true;
    }
    /**
     * Refuses a body that names an object outside the caller's scope.
     *
     * 404, as for an id the caller cannot open, so the answer does not say
     * whether the object exists (TaskManagement::retryhostsPost() does the
     * same). One id out of scope refuses the whole request (#2295).
     *
     * @param string $node The scoped node.
     * @param array  $ids  The ids the body names.
     *
     * @throws \Exception 400 for a value that is not an id (bounded callers
     *                    only), 404 when any id is out of scope.
     *
     * @return void
     */
    private static function _assertReferencesInScope($node, array $ids)
    {
        foreach ($ids as $id) {
            // Empty means "no reference".
            if (null === $id || '' === $id) {
                continue;
            }
            // A caller whose scope is bounded must send a whole number: the
            // check casts to int, and a value such as 5.9 or an array would
            // be checked as one id and stored as another. A caller with no
            // bound (mayRefuseObject() false) keeps the old behavior, so an
            // admin or a site-less install sees no change.
            if (!self::_isWholeId($id)
                && Authorization::mayRefuseObject($node)
            ) {
                throw new \Exception(
                    _('A referenced id must be a whole number.'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $id = (int)$id;
            if ($id > 0 && !Authorization::objectInScope($node, $id)) {
                throw new \Exception(
                    _('A referenced object does not exist.'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
        }
    }
    /**
     * Refuses a body whose hosts or groups list names an object outside the
     * caller's scope (#2295).
     *
     * For the add-only paths: create and both joins. Called before anything
     * is written, so a refusal leaves nothing half done. `groups` is the
     * host's FOG groups; storage groups come as `storagegroups`.
     *
     * @param object $vars The decoded request body.
     *
     * @throws \Exception 404 when any id is out of scope.
     *
     * @return void
     */
    private static function _assertListsInScope($vars)
    {
        if (isset($vars->hosts)) {
            self::_assertReferencesInScope('host', (array)$vars->hosts);
        }
        if (isset($vars->groups)) {
            self::_assertReferencesInScope('group', (array)$vars->groups);
        }
    }
    /**
     * Refuses a group body that gives its hosts an image outside the caller's
     * scope.
     *
     * A group stores no image: imageID is written to its hosts. An image that
     * every one of them has already is not a new reference. '' and false
     * change nothing, see _addGroupImage().
     *
     * @param object $vars  The decoded request body.
     * @param array  $hosts The ids of the hosts that get the image.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertGroupImageInScope($vars, array $hosts)
    {
        $image = $vars->imageID ?? '';
        if ('' === $image
            || false === $image
            || (self::_isWholeId($image) && !Image::isNewFor((int)$image, $hosts))
        ) {
            return;
        }
        self::_assertReferencesInScope('image', [$image]);
    }
    /**
     * Refuses an edit that would point a field at an object outside the
     * caller's scope (#2295).
     *
     * Runs before any field is set. A field is checked when its value
     * changes, or when the node it names changes: flipping a scheduled
     * task's isGroupTask turns the stored hostID from a group id into a
     * host id without sending hostID at all. Re-sending a stored value is
     * not a new reference.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertEditReferences($class, $classname, $classVars, $vars)
    {
        // A change to a row of a host out of scope is refused (#2708).
        self::_assertStoredHostInScope($class, $classname, $classVars, $vars);
        // A new image or storage group takes the stored image out of its
        // group, and primary moves its primary group, so that image is
        // checked as for a delete of the row.
        if ('imageassociation' === $classname) {
            foreach (['imageID', 'storagegroupID', 'primary'] as $key) {
                $val = $vars->$key ?? null;
                // JSON false is 0, not ''.
                $val = is_bool($val) ? (int)$val : $val;
                if (null !== $val
                    && !(is_scalar($val)
                    && (string)$val === (string)$class->get($key))
                ) {
                    self::_assertReferencesInScope('image', [$class->get('imageID')]);
                }
            }
        }
        $stored = (object)[];
        foreach (array_keys($classVars['databaseFields']) as $key) {
            $node = self::_referenceNode($classname, $key, $vars, $class);
            if (null === $node) {
                continue;
            }
            $val = property_exists($vars, $key)
                ? $vars->$key
                : $class->get($key);
            if (is_scalar($val)
                && (string)$val === (string)$class->get($key)
                && $node === self::_referenceNode($classname, $key, $stored, $class)
            ) {
                continue;
            }
            self::_assertReferencesInScope($node, [$val]);
        }
        // After the scope check above (#3392).
        $bad = [];
        foreach (array_keys($classVars['databaseFields']) as $key) {
            $isTaskTarget = 'scheduledtask' === $classname && 'hostID' === $key;
            if (!isset($vars->$key) && !$isTaskTarget) {
                continue;
            }
            $val = isset($vars->$key) ? $vars->$key : $class->get($key);
            // A task target sent back unchanged is not a new reference, even
            // when the host it named is gone.
            if ($isTaskTarget
                && is_scalar($val)
                && !is_bool($val)
                && (string)$val === (string)$class->get($key)
                && self::_referenceNode($classname, $key, $vars, $class)
                === self::_referenceNode($classname, $key, $stored, $class)
            ) {
                continue;
            }
            if (self::_refusedReference($classname, $classVars, $key, $val, $vars, $class)) {
                $bad[] = $key;
            }
        }
        self::_sendBadReferences($bad);
    }
    /**
     * Refuses an edit whose hosts or groups list adds an object outside the
     * caller's scope (#2295).
     *
     * Runs before _applyEditAssociations() writes anything: its arms add
     * snapins, printers and MACs as they go, so a check inside an arm would
     * refuse a request that has already been partly written. Only ADDED
     * members are checked. A member already stored stays, seen or not.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 or 404, as _assertReferencesInScope().
     *
     * @return void
     */
    private static function _assertEditListsInScope($class, $classname, $vars)
    {
        if ('host' === $classname && isset($vars->groups)) {
            self::_assertReferencesInScope(
                'group',
                array_diff((array)$vars->groups, (array)$class->get('groups'))
            );
        }
        if (in_array($classname, ['group', 'image', 'snapin', 'printer'], true)
            && isset($vars->hosts)
        ) {
            self::_assertReferencesInScope(
                'host',
                array_diff((array)$vars->hosts, (array)$class->get('hosts'))
            );
        }
        if ('group' === $classname) {
            self::_assertGroupImageInScope(
                $vars,
                isset($vars->hosts) ? (array)$vars->hosts : $class->targetHostIDs()
            );
        }
    }
    /**
     * The members of an association the caller may see: for an edit diff,
     * and for the related ids a narrowed read reports (#2725).
     *
     * An edit's hosts or groups list is the whole new membership, and a
     * member it leaves out is removed. A site-scoped caller cannot list a
     * member it cannot see, so without this the edit would remove every
     * hidden member. Only visible members are removed; hidden ones stay
     * (#2295).
     *
     * @param string $node    The scoped node.
     * @param array  $members The current member ids.
     *
     * @return array The member ids the caller may see.
     */
    private static function _visibleMembers($node, array $members)
    {
        $scope = Authorization::scopedObjectIDs($node);
        if (null === $scope) {
            return $members;
        }
        return array_values(
            array_intersect(
                array_map('intval', $members),
                array_map('intval', $scope)
            )
        );
    }
    /**
     * Copies the request body onto a loaded object, field by field.
     *
     * Deliberately NOT shared with create()'s loop, which looks almost
     * identical and differs in three ways that all matter: create tests
     * property_exists() so an explicit null reads as absent, passes null to
     * _refuseServerOwned() because there is no stored value to compare a
     * create against, and has no object to leave untouched. One flag
     * parameter doing those three jobs would hide exactly the distinctions
     * the comments here exist to explain.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _applyEditFields($class, $classname, $classVars, $vars)
    {
        // The bulk edit (_joiningUpdate()) reaches here too, so one call
        // covers every body-to-fields path of the generic routes.
        self::_signalColumnKeys($classVars, $vars);
        // v1: dates need a zone and booleans arrive as JSON booleans. Before
        // the checks below, which judge what is stored.
        $vars = self::_v1NormalizeBody($classVars, $vars);
        // These lists of links write nothing here: refuse them (#2691).
        self::_refuseUnwrittenLists($classname, $vars);
        self::_normalizeFirmwareFirst($classname, $vars);
        self::_normalizeGroupFlag($classname, $vars);
        // A string that cannot fit its column is a 400, not a 500 (#2694).
        self::_assertFieldLengths($classname, $classVars, $vars);
        // Before any field is set (#2295).
        self::_assertSettingName($class, $classname, $vars);
        self::_assertTagKeyUnset($classname, $class->get('name'), $vars);
        self::_assertEditReferences($class, $classname, $classVars, $vars);
        // Here, not in edit(), so the bulk edit (_joiningUpdate()) is
        // checked too (#2514).
        self::_assertUserPassword($classname, $vars);
        // The bulk edit is checked too: a node edit that moves the node
        // needs a new password, as on the edit page.
        self::_assertStorageNodePassword($class, $classname, $vars);
        // Another node's address is refused here too (#2965).
        self::_assertStorageNodeAddress($class, $classname, $vars);
        // Max reboot re-runs has a fixed range (Snapin::REBOOT_RERUNS_*);
        // set() would store any value. An empty value becomes the default.
        if ('snapin' === $classname && isset($vars->rerunLimit)) {
            $vars->rerunLimit = Snapin::parseRerunLimit($vars->rerunLimit);
        }
        $serverOwned = self::serverOwnedFields($classname);
        // A create may name these; an edit never changes them.
        $createOnly = self::CREATE_ONLY_FIELDS[$classname] ?? [];
        // The pair that puts a host in a multicast session, before the body.
        $joinKeys = isset(self::SESSION_FIELDS[$classname])
            ? [
                self::SESSION_FIELDS[$classname],
                'task' === $classname ? 'hostID' : 'taskID'
            ]
            : [];
        $joined = [];
        foreach ($joinKeys as $joinKey) {
            $joined[] = (int)$class->get($joinKey);
        }
        // The loop below rewrites the column names in $classVars into keys;
        // the datetime check needs the columns as declared.
        $columnVars = $classVars;
        foreach ($classVars['databaseFields'] as &$key) {
            $key = $class->key($key);
            if ($key == 'id') {
                unset($key);
                continue;
            }
            // A field the body did not mention is left exactly as
            // loaded. It used to be re-set to its own current value,
            // which looks like a no-op and is not: set() may
            // transform, and User::set() hashes any non-override
            // write to 'password'. So every PUT to a user re-hashed
            // the stored hash and locked that account out for good.
            // save() writes only the dirty columns whose value differs from
            // the loaded row, so a skipped key is simply not written.
            if (!isset($vars->$key)) {
                unset($key);
                continue;
            }
            // A create stores the catch-all site as none (#3535), so an edit
            // that sends the same body again changes nothing.
            if ('siteID' === $key
                && in_array($key, $createOnly, true)
                && !$class->get($key)
                && self::_isWholeId($vars->$key)
                && SiteScope::sitesInUse()
                && (int)$vars->$key === SiteScope::catchAllID()
            ) {
                unset($key);
                continue;
            }
            if (in_array($key, $serverOwned, true)
                || in_array($key, $createOnly, true)
            ) {
                self::_refuseServerOwned($class, $key, $vars->$key, $columnVars);
                unset($key);
                continue;
            }
            $class->set($key, $vars->$key);
            unset($key);
        }
        // A body that moves a task or a host into a session (#3535).
        foreach ($joinKeys as $index => $joinKey) {
            if ((int)$class->get($joinKey) !== $joined[$index]) {
                self::_assertSessionAccepts($class, $classname);
                break;
            }
        }
        // The bulk edit reaches this before its transaction opens too.
        if ('filedeletequeue' === $classname) {
            $class->assertObjectDeletable();
        }
    }
    /**
     * Applies the association changes an edit's body asks for.
     *
     * The associations are not columns, so the databaseFields loop above
     * cannot reach them: `snapins`, `printers`, `modules`, `hosts`,
     * `groups`, `macs` and `storagegroups` each mean a join table, and each
     * class supports a different subset. This is the DIFF form -- what the
     * body names becomes the whole membership, so anything missing from it
     * is removed -- which is what makes it different from create()'s
     * add-only version and from joining()'s, and why the three are not one
     * function.
     *
     * Stays a switch, dispatched on one variable. Fifteen per-class methods
     * is the shape docs/route-listem-plan.md rejected for the column table
     * and the reasoning is unchanged here.
     *
     * $id rather than $class->get('id') for the plugin arm, which has to
     * read the STORED state rather than the object it has just mutated.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     * @param int    $id        The id being edited.
     *
     * @return void
     */
    private static function _applyEditAssociations($class, $classname, $vars, $id)
    {
        // Before any arm writes (#2295).
        self::_assertEditListsInScope($class, $classname, $vars);
        // Every new id looked up before anything is written (#3392).
        self::_assertListIdsExist($classname, $vars, $class);
        switch ($classname) {
            case 'host':
                // Before any write below: a MAC another host owns refuses
                // the edit with 409 and leaves the host as it was (#2763).
                if (isset($vars->macs)) {
                    $class->assertMacsFree(
                        array_diff((array)$vars->macs, $class->getMyMacs()),
                        'macs'
                    );
                }
                if (isset($vars->primac)
                    && $vars->primac != $class->get('mac')
                ) {
                    $class->assertMacsFree((array)$vars->primac, 'primac');
                }
                if (isset($vars->macs)) {
                    $macsToAdd = array_diff(
                        (array)$vars->macs,
                        $class->getMyMacs()
                    );
                    $macsToRem = array_diff(
                        $class->getMyMacs(),
                        (array)$vars->macs
                    );
                    $class
                        ->addMAC($macsToAdd)
                        ->removeMAC($macsToRem);
                }
                if (isset($vars->primac)) {
                    $oldMac = $class->get('mac');
                    if ($vars->primac != $oldMac) {
                        $class
                            ->removeMAC([$oldMac])
                            ->addMAC([$oldMac])
                            ->addPriMAC($vars->primac);

                    }
                }
                if (isset($vars->snapins)) {
                    $snapinsToAdd = array_diff(
                        (array)$vars->snapins,
                        $class->get('snapins')
                    );
                    $snapinsToRem = array_diff(
                        $class->get('snapins'),
                        (array)$vars->snapins
                    );
                    $class
                        ->removeSnapin($snapinsToRem)
                        ->addSnapin($snapinsToAdd);
                }
                if (isset($vars->printers)) {
                    $printersToAdd = array_diff(
                        (array)$vars->printers,
                        $class->get('printers')
                    );
                    $printersToRem = array_diff(
                        $class->get('printers'),
                        (array)$vars->printers
                    );
                    $class
                        ->removePrinter($printersToRem)
                        ->addPrinter($printersToAdd);
                }
                if (isset($vars->modules)) {
                    $modulesToAdd = array_diff(
                        (array)$vars->modules,
                        $class->get('modules')
                    );
                    $modulesToRem = array_diff(
                        $class->get('modules'),
                        (array)$vars->modules
                    );
                    $class
                        ->removeModule($modulesToRem)
                        ->addModule($modulesToAdd);
                }
                if (isset($vars->groups)) {
                    $groupsToAdd = array_diff(
                        (array)$vars->groups,
                        $class->get('groups')
                    );
                    // A hidden member is never removed (#2295).
                    $groupsToRem = array_diff(
                        self::_visibleMembers('group', (array)$class->get('groups')),
                        (array)$vars->groups
                    );
                    $class
                        ->removeGroup($groupsToRem)
                        ->addGroup($groupsToAdd);
                }
                break;
            case 'group':
                // The hosts first, in memory (save() writes them later), so
                // the grant check below sees the members the group will
                // hold after this request (#2384). The grants and removals
                // write at once, so nothing may refuse after them.
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                self::_assertGroupGrantInScope($class, $vars);
                if (isset($vars->snapins)) {
                    $snapins = Route::getIds('snapin', false);
                    $snapinsToRem = array_diff(
                        $snapins,
                        (array)$vars->snapins
                    );
                    $class
                        ->removeSnapin($snapinsToRem)
                        ->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $printers = Route::getIds('printer', false);
                    $printersToRem = array_diff(
                        $printers,
                        (array)$vars->printers
                    );
                    $class
                        ->removePrinter($printersToRem)
                        ->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $modules = Route::getIds('module', false);
                    $modulesToRem = array_diff(
                        $modules,
                        (array)$vars->modules
                    );
                    $class
                        ->removeModule($modulesToRem)
                        ->addModule($vars->modules);
                }
                if (isset($vars->imageID)) {
                    self::_addGroupImage($class, $vars->imageID);
                }
                break;
            case 'image':
            case 'snapin':
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                if (isset($vars->storagegroups)) {
                    $storageGroups = $class->ownStorageGroups();
                    $storageGroupsToAdd = array_diff(
                        (array)$vars->storagegroups,
                        $storageGroups
                    );
                    $storageGroupsToRem = array_diff(
                        $storageGroups,
                        (array)$vars->storagegroups
                    );
                    $class
                        ->removeGroup($storageGroupsToRem)
                        ->addGroup($storageGroupsToAdd);
                }
                break;
            case 'printer':
                if (isset($vars->hosts)) {
                    $hostsToAdd = array_diff(
                        (array)$vars->hosts,
                        $class->get('hosts')
                    );
                    // A hidden member is never removed (#2295).
                    $hostsToRem = array_diff(
                        self::_visibleMembers('host', (array)$class->get('hosts')),
                        (array)$vars->hosts
                    );
                    $class
                        ->removeHost($hostsToRem)
                        ->addHost($hostsToAdd);
                }
                break;
            case 'plugin':
                // installed and schema are server-owned, but state is
                // deliberately not: activating is a plain column write
                // and doing it over the API is legitimate. What is NOT
                // legitimate is using it to switch on a plugin the
                // server refuses to run -- an installed plugin left
                // deactivated because a FOG upgrade moved past its
                // fog_max is exactly the case activationBlockers()
                // exists for, and without this it is one PUT away from
                // loading on every boot (installed=1 AND state=1 is
                // what getActivePlugins() selects on).
                //
                // Gated on the TRANSITION to active, read from the
                // stored row rather than the mutated object, for the
                // same reason _refuseServerOwned() compares values: a
                // client that reads a plugin and PUTs it back
                // unchanged is asking for nothing, and an ordinary
                // description edit on an already-active plugin must
                // not start failing the day it becomes blocked.
                if (isset($vars->state)
                    && (int)$vars->state === 1
                    && !(int)(new Plugin($id))->get('state')
                ) {
                    $blockers = Plugin::activationBlockers([(int)$id]);
                    if (count($blockers)) {
                        self::setErrorMessage(
                            self::_blockerReasons($blockers),
                            HTTPResponseCodes::HTTP_BAD_REQUEST
                        );
                    }
                }
                break;
        }
    }
    /**
     * Turns a task body's firmwareFirst into int 0 or 1, or refuses it (#2457).
     *
     * Only 0, 1, '0', '1', true and false are accepted, strictly. A spelling
     * such as "01", " 1", "+1" or "1.0" would pass a string comparison as
     * not 1 and still be stored by MySQL as 1, past the tasktype.30 gate.
     * Runs before the fields are applied, so the gate reads the normalized
     * value. Other classes and bodies without the field pass through.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 for any other value
     *
     * @return void
     */
    private static function _normalizeFirmwareFirst($classname, $vars)
    {
        if ('task' !== $classname || !property_exists($vars, 'firmwareFirst')) {
            return;
        }
        // A null is skipped by the field loops, as for every field.
        if (null === $vars->firmwareFirst) {
            return;
        }
        $flag = '' === $vars->firmwareFirst
            ? null
            : Task::normalizeFirmwareFirst($vars->firmwareFirst);
        if (null === $flag) {
            $message = _('firmwareFirst must be 0 or 1');
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('firmwareFirst', 'validation.invalid', $message)
            );
        }
        $vars->firmwareFirst = $flag;
    }
    /**
     * Turns a scheduled task body's isGroupTask into int 0 or 1, or refuses
     * it (#3697).
     *
     * Runs before every check that asks whether hostID names a host or a
     * group, so the checks judge the value that is stored. The refusal is not
     * collected with the other problems of a create: without this answer
     * hostID cannot be judged. Other classes, and bodies without the field or
     * with a null, pass through.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 for any other value
     *
     * @return void
     */
    private static function _normalizeGroupFlag($classname, $vars)
    {
        if ('scheduledtask' !== $classname || !isset($vars->isGroupTask)) {
            return;
        }
        $flag = ScheduledTask::groupFlag($vars->isGroupTask);
        if (null === $flag) {
            $message = _('isGroupTask must be true or false');
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('isGroupTask', 'validation.invalid', $message)
            );
        }
        $vars->isGroupTask = $flag;
    }
    /**
     * The lists of links the generic create and edit paths do not write.
     *
     * Class => list => the class whose route writes the link, or '' when
     * no route does. A list a GET sends back (a storage group's
     * nodes) is not here, so a client can send back what it read.
     *
     * @var array
     */
    private static $_unwrittenLists = [
        'host' => [
            'softwares' => 'softwareassociation',
            'bundles' => 'bundleassociation',
            'powermanagementtasks' => 'powermanagement',
        ],
        'module' => ['hosts' => 'moduleassociation'],
        'powermanagement' => ['hosts' => ''],
        'regprofile' => ['groups' => ''],
        'role' => [
            'permissions' => 'rolepermission',
            'users' => 'roleuserassociation',
            'usergroups' => 'roleusergroupassociation',
        ],
        'site' => [
            'users' => '',
            'hosts' => '',
            'groups' => '',
            'usergroups' => '',
            'grantroles' => '',
            'grantusergroups' => '',
        ],
        'software' => ['hosts' => 'softwareassociation'],
        'storagegroup' => [
            'images' => 'imageassociation',
            'snapins' => 'snapingroupassociation',
        ],
        'user' => [
            'roles' => 'roleuserassociation',
            'usergroups' => 'usergroupmember',
        ],
        'usergroup' => [
            'roles' => 'roleusergroupassociation',
            'users' => 'usergroupmember',
        ],
    ];
    /**
     * Refuse a body that carries a list of links this route does not write.
     *
     * The generic create and edit paths have no case for these keys in the
     * association switch, so they answered 200 and wrote nothing (#2691).
     * Making them write would add a second way to grant access, so the
     * generic route refuses them and names the route that does the work.
     * Runs before any write, for create and edit alike.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @throws \Exception 400 when one of the keys is present
     *
     * @return void
     */
    private static function _refuseUnwrittenLists($classname, $vars)
    {
        foreach (self::$_unwrittenLists[$classname] ?? [] as $key => $route) {
            if (!property_exists($vars, $key)) {
                continue;
            }
            $message = '' === $route
                ? sprintf(_('%s cannot be set here. Nothing was written.'), $key)
                : sprintf(_('%1$s cannot be set here. Use the %2$s route.'), $key, $route);
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem($key, 'validation.invalid', $message)
            );
        }
    }
    /**
     * Refuse a body string that is longer than its column (#2694).
     *
     * The OpenAPI document publishes maxLength for every char(N) and
     * varchar(N) column, but the server never held a client to it: strict
     * SQL mode refused the write (1406 Data too long) and the route
     * answered 500 for what is a bad value. Runs before the fields are
     * applied, for create and edit alike.
     *
     * Only a body key spelled as a property name is checked, because that is
     * the only spelling the generic routes write. A null and a non-scalar
     * value are left to the field loops. The length is counted in characters,
     * as the column counts it, not in bytes.
     *
     * An image's `format` also has a fixed range, 0 to 6 (the options of the
     * image pages); a one character column would store "9" or "x" without
     * error, so the length check alone does not cover it.
     *
     * The create passes $problems: each refused field is added to it, by
     * field, and the check goes on, so the create can name every problem in
     * one answer (#3294). Without it the first problem is answered at once.
     *
     * @param string     $classname The lowercased class name.
     * @param array      $classVars The class's reflected variables.
     * @param object     $vars      The decoded request body.
     * @param array|null $problems  Collects the problems instead, field =>
     *                              errors[] entry.
     *
     * @throws \Exception 400 for a value that does not fit
     *
     * @return void
     */
    private static function _assertFieldLengths($classname, $classVars, $vars, &$problems = null)
    {
        $collect = is_array($problems);
        $fields = (array)($classVars['databaseFields'] ?? []);
        $table = (string)($classVars['databaseTable'] ?? '');
        foreach ($fields as $property => $column) {
            if (!property_exists($vars, $property)) {
                continue;
            }
            $value = $vars->$property;
            if (null === $value || !is_scalar($value)) {
                continue;
            }
            // save() trims every string before it writes, so measure and
            // match what it would store, not the raw body value.
            $stored = is_string($value) ? trim($value) : $value;
            if ('image' === $classname && 'format' === $property) {
                // '' stays allowed: an image with no format reads back as
                // '', and a client that PUTs back what it read must not fail.
                // A whole float such as 3.0 stored '3' before, so it still
                // does.
                // Range first: (int) of INF or of a float past 2^63 is 0.
                if (is_float($value)
                    && floor($value) === $value
                    && $value >= Image::FORMAT_MIN
                    && $value <= Image::FORMAT_MAX
                ) {
                    $stored = (int)$value;
                }
                $ok = is_int($stored)
                    ? $stored >= Image::FORMAT_MIN && $stored <= Image::FORMAT_MAX
                    : is_string($stored)
                        && ('' === $stored
                            || (ctype_digit($stored)
                                && (int)$stored >= Image::FORMAT_MIN
                                && (int)$stored <= Image::FORMAT_MAX));
                if (!$ok) {
                    $message = _('format must be a number from 0 to 6');
                    if ($collect) {
                        $problems[$property] = self::_fieldProblem(
                            $property,
                            'validation.invalid',
                            $message
                        )['errors'][0];
                        continue;
                    }
                    self::setErrorMessage(
                        $message,
                        HTTPResponseCodes::HTTP_BAD_REQUEST,
                        self::_fieldProblem($property, 'validation.invalid', $message)
                    );
                }
            }
            // The other types the database refuses (#2698), judged on the
            // value the model's set() leaves, not the raw body value. A key
            // the model's save() drops or rewrites is not stored as sent,
            // so it is not judged here.
            $problem = in_array(
                $property,
                self::SAVE_REWRITES[$classname] ?? [],
                true
            ) ? '' : self::_columnValueProblem(
                $property,
                $table,
                (string)$column,
                self::_valueAfterSet($classname, $property, $value, $stored),
                $classVars
            );
            if ('' !== $problem) {
                if ($collect) {
                    $problems[$property] = self::_fieldProblem(
                        $property,
                        'validation.invalid',
                        $problem
                    )['errors'][0];
                    continue;
                }
                self::setErrorMessage(
                    $problem,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    self::_fieldProblem($property, 'validation.invalid', $problem)
                );
            }
            if (!preg_match(
                '/^(?:var)?char\((\d+)\)/i',
                self::columnType($table, (string)$column),
                $m
            )) {
                continue;
            }
            $max = (int)$m[1];
            if (mb_strlen((string)$stored, 'UTF-8') <= $max) {
                continue;
            }
            $message = sprintf(
                _('%1$s is longer than %2$d characters'),
                $property,
                $max
            );
            if ($collect) {
                $problems[$property] = self::_fieldProblem(
                    $property,
                    'validation.invalid',
                    $message
                )['errors'][0];
                continue;
            }
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem($property, 'validation.invalid', $message)
            );
        }
    }

    /**
     * Refuses a printer of a type that does not load: its row would be stored
     * and read back as "No such printer" (#3392).
     *
     * @param object $class The object about to be saved.
     *
     * @return void
     */
    private static function _assertPrinterType($class)
    {
        if (!$class instanceof Printer || $class->hasKnownType()) {
            return;
        }
        $message = sprintf(
            _('config must be one of: %s'),
            implode(', ', Printer::TYPES)
        );
        self::setErrorMessage(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem('config', 'validation.invalid', $message)
        );
    }

    /**
     * The value the model will store for a body key, or $stored.
     *
     * Some models change a value in set(): User hashes a password and Task
     * turns a 10-digit epoch into a date. The column checks must judge that
     * result, not the raw body value. A scratch object with no id takes the
     * set(); a set() that throws leaves the trimmed raw value.
     *
     * @param string $classname The lowercased class name.
     * @param string $property  The body key.
     * @param mixed  $value     The scalar body value.
     * @param mixed  $stored    The trimmed body value.
     *
     * @return mixed
     */
    private static function _valueAfterSet($classname, $property, $value, $stored)
    {
        try {
            $scratch = self::getClass($classname);
            $scratch->set($property, $value);
            $after = $scratch->get($property);
        } catch (\Throwable $e) {
            // Deliberate: the real set() later in this request throws the
            // same error and answers it. This check only judges what set()
            // would leave, so it falls back to the raw value.
            return $stored;
        }
        if (!is_scalar($after) || false === $after) {
            return $stored;
        }

        return is_string($after) ? trim($after) : $after;
    }

    /**
     * Why the database would refuse this value for its column, or '' (#2698).
     *
     * The same manifest question as the length check, for the other types:
     * an integer out of range or not a number, an enum outside its list, a
     * date that is not one, a text over its byte limit, and a 4-byte
     * character in a utf8mb3 column. Strict SQL mode refuses each of these
     * and the route answered 500 for a bad value. A value the ORM already
     * turns into a valid one is left alone: '' (save() writes NULL, 0 or the
     * first enum member for it), and a non-number in a key that ends in "id"
     * (save() writes NULL or 0 for it).
     *
     * @param string $property  The body key.
     * @param string $table     The database table.
     * @param string $column    The database column.
     * @param mixed  $stored    The value the model will store (trimmed).
     * @param array  $classVars The class's reflected variables.
     *
     * @return string the problem, naming the field, or ''
     */
    private static function _columnValueProblem(
        $property,
        $table,
        $column,
        $stored,
        $classVars
    ) {
        $type = self::columnType($table, $column);
        // The type name is parsed once: the helpers take its parts.
        if (!preg_match('/^\w+/', $type, $m)) {
            return '';
        }
        $kind = strtolower($m[0]);
        $intSizes = ['tinyint' => 'tiny', 'smallint' => 'small', 'mediumint' => 'medium', 'int' => '', 'bigint' => 'big'];
        if (isset($intSizes[$kind])) {
            return self::_intProblem(
                $property,
                $intSizes[$kind],
                (bool)preg_match('/\bunsigned\b/i', $type),
                $stored,
                (array)($classVars['databaseFieldsNotInt'] ?? [])
            );
        }
        if (in_array($kind, ['date', 'datetime', 'timestamp'], true)) {
            // createdTime falls back to now() in save() when it is not a date.
            return 'createdTime' === $property
                ? ''
                : self::_dateProblem($property, $kind, $stored);
        }
        if (!in_array($kind, ['enum', 'char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext'], true)) {
            return '';
        }
        if ('enum' === $kind) {
            $problem = self::_enumProblem($property, $type, $stored);
        } else {
            $problem = self::_textBytesProblem($property, $kind, $stored);
        }
        if ('' !== $problem) {
            return $problem;
        }
        // A 4-byte character needs utf8mb4. Counted by lead byte, as the
        // column refuses it, so a body string with one fails here and not as
        // an incorrect string value (error 1366).
        if (is_string($stored)
            && preg_match('/[\xF0-\xF4]/', $stored)
            && in_array(self::columnCharset($table, $column), ['utf8', 'utf8mb3'], true)
        ) {
            return sprintf(
                _('%s contains a character this field cannot store'),
                $property
            );
        }

        return '';
    }

    /**
     * An integer column's problem with a value, or ''.
     *
     * @param string $property The body key.
     * @param string $size     tiny, small, medium, big or ''.
     * @param bool   $unsigned Whether the column is unsigned.
     * @param mixed  $stored   The value as save() would store it.
     * @param array  $notInt   The model's keys that end in "id" and are strings.
     *
     * @return string
     */
    private static function _intProblem($property, $size, $unsigned, $stored, $notInt)
    {
        if (is_bool($stored) || '' === $stored) {
            return '';
        }
        $lower = strtolower($property);
        if ('id' === $lower) {
            // save() keeps a positive integer and leaves the column out
            // for anything else.
            return '';
        }
        if ('id' === substr($lower, -2) && !in_array($property, $notInt, true)) {
            // save() turns anything but an integer of 1 or more into NULL or
            // 0, so only an integer can be out of range. Mirrors the "id"
            // key rule in FOGController::save(); change both together.
            $whole = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (false === $whole) {
                return '';
            }
            $stored = (string)$whole;
        }
        // [max, |min|, unsigned max] of each size, as digits: bigint is past
        // PHP's int.
        $limits = [
            'tiny' => ['127', '128', '255'],
            'small' => ['32767', '32768', '65535'],
            'medium' => ['8388607', '8388608', '16777215'],
            '' => ['2147483647', '2147483648', '4294967295'],
            'big' => ['9223372036854775807', '9223372036854775808', '18446744073709551615'],
        ][$size];
        $max = $unsigned ? $limits[2] : $limits[0];
        // Built only for a refusal: most values fit.
        $message = function () use ($property, $unsigned, $limits, $max) {
            return sprintf(
                _('%1$s must be a whole number from %2$s to %3$s'),
                $property,
                $unsigned ? '0' : '-' . $limits[1],
                $max
            );
        };
        if (is_float($stored) || (is_string($stored) && !preg_match('/^[+-]?\d+$/', $stored))) {
            // The server rounds a numeric string such as '3.5' or '1e3'
            // and refuses a non-number.
            if (!is_numeric($stored) || !is_finite((float)$stored)) {
                return $message();
            }
            $rounded = round((float)$stored);
            $low = $unsigned ? 0.0 : -(float)$limits[1];

            return $rounded > (float)$max || $rounded < $low ? $message() : '';
        }
        $digits = (string)$stored;
        $negative = '-' === $digits[0];
        $digits = ltrim($digits, '+-');
        $digits = ltrim($digits, '0');
        if ('' === $digits) {
            $digits = '0';
            $negative = false;
        }
        $bound = $negative ? $limits[1] : $max;
        $fits = strlen($digits) !== strlen($bound)
            ? strlen($digits) < strlen($bound)
            : strcmp($digits, $bound) <= 0;
        if ($negative && $unsigned) {
            $fits = false;
        }

        return $fits ? '' : $message();
    }

    /**
     * A date column's problem with a value, or ''.
     *
     * Refuses only what strict SQL mode is known to refuse: a value with no
     * digit, and the canonical Y-m-d[ H:i:s] spelling naming a day or time
     * that does not exist (or a timestamp before 1970). Every other spelling
     * goes to the database, which reads many more forms than a pattern here
     * can list (any punctuation, compact digits, two-digit years). A
     * spelling the database refuses still answers 500, as before. A zero
     * date passes: the server stores it. '' passes: save() writes NULL.
     *
     * @param string $property The body key.
     * @param string $kind     date, datetime or timestamp.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _dateProblem($property, $kind, $stored)
    {
        $text = trim((string)$stored);
        if ('' === $text) {
            return '';
        }
        $ok = true;
        if (!preg_match('/\d/', $text)) {
            $ok = false;
        } elseif (preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}):(\d{2})(?:\.\d+)?)?$/',
            $text,
            $m
        )) {
            $year = (int)$m[1];
            $month = (int)$m[2];
            $day = (int)$m[3];
            $zero = 0 === $year && 0 === $month && 0 === $day;
            $ok = ($zero || ($month <= 12 && $day <= 31
                    && (0 === $month || 0 === $day || checkdate($month, $day, $year))))
                && (int)($m[4] ?? 0) <= 23
                && (int)($m[5] ?? 0) <= 59
                && (int)($m[6] ?? 0) <= 59
                && ('timestamp' !== $kind || $zero || $year >= 1970);
        }
        if ($ok) {
            return '';
        }

        return sprintf(_('%1$s is not a valid %2$s'), $property, $kind);
    }

    /**
     * An enum column's problem with a value, or ''.
     *
     * The server matches a member without regard to case or trailing
     * spaces, and takes a number from 1 to the member count as its position.
     * '' passes: save() writes the first member for it.
     *
     * @param string $property The body key.
     * @param string $type     The column type from the manifest.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _enumProblem($property, $type, $stored)
    {
        $text = trim((string)$stored);
        if ('' === $text
            || !preg_match("/^enum\\s*\\(\\s*((?:'(?:[^']|'')*'\\s*,?\\s*)+)\\)/i", $type, $list)
            || !preg_match_all("/'((?:[^']|'')*)'/", $list[1], $members)
        ) {
            return '';
        }
        $names = [];
        foreach ($members[1] as $member) {
            $names[] = mb_strtolower(rtrim(str_replace("''", "'", $member)), 'UTF-8');
        }
        if (in_array(mb_strtolower($text, 'UTF-8'), $names, true)
            || (ctype_digit($text) && (int)$text >= 1 && (int)$text <= count($names))
        ) {
            return '';
        }

        return sprintf(
            _('%1$s must be one of: %2$s'),
            $property,
            implode(', ', $names)
        );
    }

    /**
     * A text column's problem with a value's length in bytes, or ''.
     *
     * Only text, mediumtext and longtext have a byte limit; char and varchar
     * are counted in characters by the check above.
     *
     * @param string $property The body key.
     * @param string $kind     The lowercased column type name.
     * @param mixed  $stored   The value as save() would store it.
     *
     * @return string
     */
    private static function _textBytesProblem($property, $kind, $stored)
    {
        $limits = ['text' => 65535, 'mediumtext' => 16777215, 'longtext' => 4294967295];
        if (!isset($limits[$kind]) || strlen((string)$stored) <= $limits[$kind]) {
            return '';
        }

        return sprintf(
            _('%1$s is longer than %2$d bytes'),
            $property,
            $limits[$kind]
        );
    }

    /**
     * Refuse a task or scheduled task row of a type the user may not start.
     *
     * The generic create and update routes write these rows directly, so
     * without this a role could schedule a Deploy and then edit its type
     * into a wipe. Other classes pass through.
     *
     * A task row that sets firmwareFirst to '1' (#2457) also needs the
     * Firmware Update permission, tasktype.30, and must be a Deploy: the
     * flag on any other type is refused with 400, as a bad field value is.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @throws \Exception code 403 when the type is not permitted
     *
     * @return void
     */
    private static function _assertTaskTypeOf($class, $classname)
    {
        $fields = ['task' => 'typeID', 'scheduledtask' => 'taskTypeID'];
        if (!isset($fields[$classname])) {
            return;
        }
        Authorization::assertTaskType(
            $class->get($fields[$classname]),
            $classname,
            (int)$class->get('id')
        );
        if ('task' === $classname
            && 1 === (int)$class->get('firmwareFirst')
        ) {
            self::_assertFirmwareFirstFor(
                $class->get('typeID'),
                $classname,
                (int)$class->get('id')
            );
        }
    }
    /**
     * What a task or a scheduled task would capture: its type, and its image
     * or host. For a task also whether it is active. Read before the body is
     * applied, for _assertCaptureAllowed().
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [] for another class
     */
    private static function _captureKey($class, $classname)
    {
        $fields = [
            'task' => ['typeID', 'imageID'],
            'scheduledtask' => ['taskTypeID', 'hostID', 'isGroupTask']
        ];
        $key = [];
        foreach ($fields[$classname] ?? [] as $field) {
            $key[$field] = (int)$class->get($field);
        }
        if ('task' === $classname) {
            $key['active'] = in_array(
                (int)$class->get('stateID'),
                array_merge(self::getQueuedStates(), [self::getProgressState()])
            );
        }
        return $key;
    }
    /**
     * Refuse a write that makes a task a capture of a protected image.
     *
     * createImagePackage() refuses such a task, so an edit must not make one
     * either, or make a finished one active again. An edit that leaves the
     * type and the image alone and does not do that passes: a capture that
     * was queued before the image was protected goes on, and any task can be
     * finished or canceled. A scheduled task has the check the host page has
     * when it schedules one; a group schedule is refused when it runs. With
     * no such host or image there is nothing to check: the other checks of
     * the write answer that.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $before    _captureKey() before that; [] on a create
     *
     * @throws ImageProtected code 400
     *
     * @return void
     */
    private static function _assertCaptureAllowed($class, $classname, $before)
    {
        $after = self::_captureKey($class, $classname);
        // Free: nothing changed, or an active task was finished or canceled
        // and nothing else changed ($before is $after, but active).
        if ($before == $after || $before == ['active' => true] + $after) {
            return;
        }
        $scheduled = 'scheduledtask' === $classname;
        $type = new TaskType((int)$class->get($scheduled ? 'taskTypeID' : 'typeID'));
        if (!$type->isCapture() || ($scheduled && $class->isGroupBased())) {
            return;
        }
        // By id: getImage() of a host that does not exist is no object.
        $imageID = $scheduled
            ? (new Host((int)$class->get('hostID')))->get('imageID')
            : $class->get('imageID');
        (new Image((int)$imageID))->assertCapturable();
    }
    /**
     * What a multicast session sends: its image, and the storage group whose
     * master sends it when no site node does. Read before the body is
     * applied, for _assertSessionVerified().
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array the two ids; [] for another class
     */
    private static function _sessionKey($class, $classname)
    {
        if ('multicastsession' !== $classname) {
            return [];
        }
        // The id that save() stores: the first entry of a list, and trimmed
        // text. The object that a read embeds is no id: a cast makes it 1.
        $image = $class->get('image');
        if (is_array($image)) {
            $image = $image[0] ?? '';
        }
        $image = is_scalar($image) ? trim((string)$image) : '';
        return [
            is_numeric($image) ? (int)$image : 0,
            (int)$class->get('storagegroupID')
        ];
    }
    /**
     * Refuse a multicast session whose image is not verified on the node that
     * sends it, under the deploy policy Require Verified (#4643).
     *
     * The sender would refuse such a session on each pass. An edit that
     * leaves the image and the storage group alone passes, so a waiting
     * session can still be canceled. A session with no image has nothing to
     * check, and the save answers a storage group that does not exist.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $before    _sessionKey() before that; [] on a create
     *
     * @throws \FOG\Exception\DeployRefused when the copy is not verified
     * @throws \Exception when the storage group has no node
     *
     * @return void
     */
    private static function _assertSessionVerified($class, $classname, $before)
    {
        $after = self::_sessionKey($class, $classname);
        // The policy before the node: the master lookup probes the nodes.
        if ($before === $after || !DeployPolicy::isRequired()) {
            return;
        }
        list($imageID, $groupID) = $after;
        $Image = new Image($imageID);
        $StorageGroup = new StorageGroup($groupID);
        if (!$Image->isValid() || !$StorageGroup->isValid()) {
            return;
        }
        DeployPolicy::assertSessionVerified(
            $Image,
            $class->siteNode() ?: $StorageGroup->getMasterStorageNode()
        );
    }
    /**
     * The stored firmware policy of a hardware model, read before the body is
     * applied, for _assertFirmwarePolicyOf().
     *
     * @param object $class     the entity, before the body is applied
     * @param string $classname the lowercased class name
     *
     * @return string the stored policy; '' for another class
     */
    private static function _firmwarePolicyBefore($class, $classname)
    {
        return 'hardwaremodel' === $classname
            ? (string)$class->get('firmwarePolicy')
            : '';
    }
    /**
     * Refuse a change of a hardware model's firmware policy without
     * firmware.approve (#2651, ADR 0057).
     *
     * hardwaremodel.edit alone may rename a model or change its description,
     * but a policy decides which firmware a host flashes, so changing it also
     * needs firmware.approve. The check fires only when the value differs from
     * the stored one, so a PUT that repeats the value passes. A create is
     * compared with '' (use the global setting), so a create with '' needs
     * nothing extra. The refusal is a 403 with a DENIED audit row, written by
     * Authorization::assertPermission(). Other classes pass through.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param string $before    the value _firmwarePolicyBefore() read; '' on
     *                          a create
     *
     * @throws \Exception code 403 when the value changed and the user lacks
     *                    firmware.approve
     *
     * @return void
     */
    private static function _assertFirmwarePolicyOf($class, $classname, $before)
    {
        if ('hardwaremodel' !== $classname
            || (string)$class->get('firmwarePolicy') === (string)$before
        ) {
            return;
        }
        Authorization::assertPermission(
            'firmware.approve',
            _('You do not have permission to change a firmware policy.')
        );
    }
    /**
     * Refuse firmwareFirst on a type other than Deploy, or without tasktype.30.
     *
     * The one gate for every route that accepts the flag (#2457): the
     * generic task routes and the host and group task routes.
     *
     * @param mixed  $typeID    the task type id
     * @param string $classname the lowercased class name, for the audit row
     * @param int    $id        the entity id, for the audit row
     *
     * @throws \Exception 400 for a type other than Deploy, 403 without
     *                    the Firmware Update permission
     *
     * @return void
     */
    private static function _assertFirmwareFirstFor($typeID, $classname, $id)
    {
        if (TaskType::DEPLOY !== (int)$typeID) {
            $message = _('firmwareFirst applies only to a Deploy task');
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('firmwareFirst', 'validation.invalid', $message)
            );
        }
        Authorization::assertTaskType(
            TaskType::FIRMWARE_UPDATE,
            $classname,
            $id
        );
    }
    /**
     * Refuse an active scheduled group multicast whose hosts use two or more
     * storage groups (#2313).
     *
     * A schedule has nobody to confirm a split, so the scheduler would skip it
     * at every run. The body field splitByStorageGroup does not apply here.
     * Answers through setErrorMessage(), which throws, so this either returns
     * having found nothing wrong or does not return at all. Other classes, a
     * host schedule, and an inactive row pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @return void
     */
    private static function _assertScheduledMulticastOneGroup($class, $classname)
    {
        if ('scheduledtask' !== $classname
            || !$class->isGroupBased()
            || !$class->isActive()
            || !$class->isMulticast()
        ) {
            return;
        }
        try {
            $class->getGroup()->assertScheduledMulticastUsesOneGroup(
                self::getItem('tasktype', $class->get('taskTypeID')),
                (int)$class->get('imageID')
            );
        } catch (MulticastSplitRequired $e) {
            self::setErrorMessage(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuse a scheduled group task for a group with a member outside the
     * user's sites (#2384).
     *
     * The task runs later on every member, with no user. A host schedule and
     * other classes pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    private static function _assertScheduledGroupInScope($class, $classname)
    {
        if ('scheduledtask' !== $classname || !$class->isGroupBased()) {
            return;
        }
        $class->getGroup()->assertScheduleInScope();
    }
    /**
     * Every field of a scheduled task, as text, to tell what an edit changed.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     * @param array  $classVars the reflected class variables
     *
     * @return array field => value, or [] for another class
     */
    private static function _scheduledKey($class, $classname, array $classVars)
    {
        if ('scheduledtask' !== $classname) {
            return [];
        }
        $key = [];
        foreach (array_keys($classVars['databaseFields']) as $field) {
            $key[$field] = (string)$class->get($field);
        }
        return $key;
    }
    /**
     * Refuse a scheduled task edit that changes what a mixed group's task
     * does (#2384).
     *
     * The task runs later on every member, with no user. On a group task
     * for a group with a member outside the user's sites (the stored group
     * or the one the edit names), an edit passes only when every changed
     * field is the name or the description. Any other change is refused with
     * 403 and the #2384 message, and writes nothing: isActive in either
     * direction, the schedule fields, the type, the image, the task
     * parameters, hostID and isGroupTask. A group that is empty, deleted or
     * unloadable counts as mixed for a bounded caller. A field sent with its
     * stored value is not a change. A task that touches no group, and a
     * caller with no bound, pass.
     *
     * @param object $class     the entity, after the body is applied
     * @param string $classname the lowercased class name
     * @param array  $classVars the reflected class variables
     * @param array  $before    _scheduledKey() before the body was applied
     *
     * @throws \Exception code 403 when a mixed group's task changes a field
     *                    other than name or description
     *
     * @return void
     */
    private static function _assertScheduledEditInScope(
        $class,
        $classname,
        array $classVars,
        array $before
    ) {
        $now = self::_scheduledKey($class, $classname, $classVars);
        if ([] === $now) {
            return;
        }
        $changed = false;
        foreach ($now as $field => $value) {
            if (($before[$field] ?? null) !== $value
                && !in_array($field, ['name', 'description'], true)
            ) {
                $changed = true;
                break;
            }
        }
        if (!$changed) {
            return;
        }
        // A caller with no bound is not judged.
        if (null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        // The stored group counts as well as the one the edit names: moving
        // a mixed group's task to another group is a change to it.
        $groups = [];
        if ($class->isGroupBased()) {
            $groups[] = (int)$class->get('hostID');
        }
        if (!empty($before['isGroupTask'])) {
            $groups[] = (int)($before['hostID'] ?? 0);
        }
        foreach ($groups as $groupID) {
            $group = new Group($groupID);
            // A group that is empty, deleted or unloadable cannot be shown
            // to be in scope, so it counts as mixed (as _rowHosts() does).
            if ($group->isValid() && [] !== $group->memberHostIDs()
                && !$group->hasMembersOutsideScope()
            ) {
                continue;
            }
            throw new \Exception(
                $group->scheduleRefusalMessage(),
                HTTPResponseCodes::HTTP_FORBIDDEN
            );
        }
    }
    /**
     * Whether a class is a group-keyed grant row (GRANT_CLASS_FIELDS).
     *
     * @param string $classname the lowercased class name
     *
     * @return bool
     */
    private static function _isGroupGrantClass($classname)
    {
        return 'group' === (self::GRANT_CLASS_FIELDS[$classname][0] ?? null);
    }
    /**
     * The group and item a group-keyed grant row names.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [groupID, item id], or [] for another class
     */
    private static function _groupGrantKey($class, $classname)
    {
        if (!self::_isGroupGrantClass($classname)) {
            return [];
        }
        $spec = self::GRANT_CLASS_FIELDS[$classname];
        return [
            (int)$class->get($spec[1]),
            (int)$class->get($spec[2])
        ];
    }
    /**
     * Refuse a group grant on a group with a member outside the user's
     * sites (#2384).
     *
     * Only a row that names a group or item it did not name before is a
     * new grant. An edit that keeps both (sequence, state) only orders or
     * flags a grant that exists, and passes. A changed key is also refused
     * when the STORED group has a member outside the sites (#2708), and
     * answers 404 first when the stored group is outside the user's group
     * scope, so a hidden group is never confirmed (#2727). Other classes
     * pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _groupGrantKey() before the edit, or []
     *
     * @throws \Exception code 404 when the stored group is outside the
     *                    user's group scope, or 403 when a member is
     *                    outside the user's sites
     *
     * @return void
     */
    private static function _assertGroupGrantRowInScope(
        $class,
        $classname,
        array $before = []
    ) {
        $key = self::_groupGrantKey($class, $classname);
        if ([] === $key) {
            return;
        }
        // An edit that keeps the key (sequence, state) still writes a grant
        // of its stored group, so a group outside the caller's group scope is
        // a 404 here too (#2727). A mixed group in scope passes, as before.
        if ($key === $before) {
            if ($before[0] > 0) {
                (new Group($before[0]))->assertVisibleInScope();
            }
            return;
        }
        // A changed key also takes the row off its STORED group: moving a
        // grant off a group with an outside member, or swapping its item,
        // is refused with the same 403 (#2708).
        // A group outside the caller's group scope is a 404 first, so a
        // hidden group is not confirmed by the 403 (#2727).
        if ([] !== $before && $before[0] > 0) {
            $stored = new Group($before[0]);
            $stored->assertVisibleInScope();
            $stored->assertGrantInScope();
        }
        (new Group($key[0]))->assertNewGrantInScope(
            $classname,
            self::GRANT_CLASS_FIELDS[$classname][2],
            [$key[1]]
        );
    }
    /**
     * The bundle, type and item a bundleitem row names (#2707).
     *
     * The key is never the row id: an edit that re-points any of the three
     * is a new item, so it cannot pass as a re-save.
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [bundleID, type, itemID], or [] for another class
     */
    private static function _bundleItemKey($class, $classname)
    {
        if ('bundleitem' !== $classname) {
            return [];
        }
        return [
            (int)$class->get('bundleID'),
            (string)$class->get('type'),
            (int)$class->get('itemID')
        ];
    }
    /**
     * Refuse a new bundle item when a grantor of the bundle reaches a host
     * outside the user's sites (#2707).
     *
     * Only a row whose key differs from the key before the edit is a new
     * item. A state or sequence change on a held item passes. After a
     * re-point of bundleID the check runs on the NEW bundle (key[0] after).
     * Other classes pass through.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _bundleItemKey() before the edit, or []
     *
     * @throws \Exception code 403 when a grantor is outside the user's sites
     *
     * @return void
     */
    private static function _assertBundleItemGrantInScope(
        $class,
        $classname,
        array $before = []
    ) {
        if ('bundleitem' === $classname) {
            // The raw ids, before the key casts them: see
            // Bundle::assertWholeIds().
            Bundle::assertWholeIds(
                [$class->get('bundleID'), $class->get('itemID')]
            );
        }
        $key = self::_bundleItemKey($class, $classname);
        // An edit of a held row (a state, a sequence, a re-point) changes
        // what every grantor's hosts get: refuse it for the bundle the row
        // was in, even when its key did not change.
        if ([] !== $before) {
            (new Bundle($before[0]))->assertItemsChangeable();
        }
        if ([] === $key || $key === $before) {
            return;
        }
        (new Bundle($key[0]))->assertNewItemInScope($key[1], $key[2]);
    }
    /**
     * Refuse deleting a bundle, bundle items, or a bundle grant when that
     * would shed or use the lock on a bundle shared outside the user's
     * sites (#2707).
     *
     * Runs before any write: from the outermost deletemass() for a bundle,
     * and from delete() for the REST delete of a bundle item or a grant.
     * deletemass() does not judge those row classes, because
     * Software::destroy() and Snapin::destroy() delete bundle items there
     * for a caller whose own delete permission governs. A cascade from a
     * bundle delete (depth above 0) never reaches it.
     *
     * A bundle or bundleitem delete is refused when a grantor of the bundle
     * is outside the user's sites. A grant delete is judged by the STORED
     * owner: unlinking an out-of-scope grantor would defeat that lock. A
     * grant on a host or group out of the user's scope is a 404, so the
     * answer does not confirm it exists; a grant on a group in scope with a
     * member outside their sites is a 403 with the unlink refusal.
     *
     * The rows are chosen by the same filter deletemass() deletes by: a
     * mass delete carries its filter in the body, not in $whereItems.
     *
     * @param string $classname  the lowercased class name
     * @param array  $whereItems the filter the rows are chosen by
     * @param string $operator   AND or OR between the filter terms
     *
     * @throws \Exception code 403 or 404, as above
     *
     * @return void
     */
    private static function _assertBundleDeleteInScope(
        $classname,
        $whereItems,
        $operator
    ) {
        if (!in_array(
            $classname,
            [
                'bundle',
                'bundleitem',
                'groupbundleassociation',
                'bundleassociation'
            ],
            true
        )) {
            return;
        }
        if (count($whereItems ?: []) < 1) {
            $whereItems = self::getsearchbody($classname);
        }
        if ('groupbundleassociation' === $classname
            || 'bundleassociation' === $classname
        ) {
            $isGroup = 'groupbundleassociation' === $classname;
            $ownerIDs = (array)self::getIds(
                $classname,
                $whereItems,
                $isGroup ? 'groupID' : 'hostID',
                $operator,
                'id'
            );
            foreach (array_unique(array_map('intval', $ownerIDs)) as $ownerID) {
                if ($isGroup) {
                    (new Group($ownerID))->assertUnlinkInScope();
                } else {
                    (new Host($ownerID))->assertUnlinkInScope();
                }
            }
            return;
        }
        $bundleIDs = (array)self::getIds(
            $classname,
            $whereItems,
            'bundle' === $classname ? 'id' : 'bundleID',
            $operator,
            'id'
        );
        foreach (array_unique(array_map('intval', $bundleIDs)) as $bundleID) {
            (new Bundle($bundleID))->assertItemsChangeable();
        }
    }
    /**
     * The group and bundle a groupbundleassociation row names (#2707).
     *
     * @param object $class     the entity
     * @param string $classname the lowercased class name
     *
     * @return array [groupID, bundleID], or [] for another class
     */
    private static function _groupBundleKey($class, $classname)
    {
        if ('groupbundleassociation' !== $classname) {
            return [];
        }
        return [
            (int)$class->get('groupID'),
            (int)$class->get('bundleID')
        ];
    }
    /**
     * Refuse a bundle grant on a group with a member outside the user's
     * sites (#2707), as _assertGroupGrantRowInScope() does for the other
     * group grant classes.
     *
     * @param object $class     the entity being written
     * @param string $classname the lowercased class name
     * @param array  $before    _groupBundleKey() before the edit, or []
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    private static function _assertGroupBundleGrantInScope(
        $class,
        $classname,
        array $before = []
    ) {
        if ('groupbundleassociation' === $classname) {
            // The raw id, before the key casts it: see
            // Bundle::assertWholeIds().
            Bundle::assertWholeIds([$class->get('bundleID')]);
        }
        $key = self::_groupBundleKey($class, $classname);
        if ([] === $key || $key === $before) {
            return;
        }
        // A re-point leaves the STORED group: judge it as an unlink, so the
        // lock cannot be shed by moving a grant off an outside group.
        if ([] !== $before) {
            (new Group($before[0]))->assertUnlinkInScope();
        }
        (new Group($key[0]))->assertNewGrantInScope(
            'groupbundleassociation',
            'bundleID',
            [$key[1]]
        );
    }
    /**
     * Refuses a grant row whose owner or item id is not a whole number (#2708).
     *
     * The key compare of _assertGroupGrantRowInScope() casts to int, so
     * "5.6" would be checked as item 5. The model's required-id check
     * already refuses "5.6" at save (500, no row), so this is not an open
     * path. This 400 is a clean refusal earlier, with the same rule and
     * message as _assertReferencesInScope(). A caller with no bound keeps
     * the old behavior. Runs on the body, before any key compare.
     *
     * @param string $classname the lowercased class name
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 400 when an id is not a whole number
     *
     * @return void
     */
    private static function _assertGrantIdsWhole($classname, $vars)
    {
        if (!isset(self::GRANT_CLASS_FIELDS[$classname])) {
            return;
        }
        $spec = self::GRANT_CLASS_FIELDS[$classname];
        if (null === Authorization::scopedObjectIDs($spec[0])) {
            return;
        }
        foreach ([$spec[1], $spec[2]] as $field) {
            if (null === $field || !property_exists($vars, $field)) {
                continue;
            }
            $id = $vars->$field;
            if (null === $id || '' === $id || self::_isWholeId($id)) {
                continue;
            }
            throw new \Exception(
                _('A referenced id must be a whole number.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * The whole, positive ids in a list, each once (#2708).
     *
     * @param array $ids the raw values
     *
     * @return array the ids as ints
     */
    private static function _positiveIds(array $ids)
    {
        return array_values(
            array_unique(
                array_filter(array_map('intval', $ids))
            )
        );
    }
    /**
     * The hosts the jobs or tasks of a hop class name (#2708).
     *
     * The create, edit and delete rules share this. The read loads each owner row by
     * its own id, with no site-scope fragment: a scoped read would drop
     * another site's job or task, and then nothing would refuse.
     *
     * @param string $classname the lowercased class name (a HOST_HOP_FIELDS key)
     * @param array  $ownerIDs  the stored or sent job or task ids
     *
     * @return array the host ids, 0 left out
     */
    private static function _hopHostIDs($classname, array $ownerIDs)
    {
        $owner = self::HOST_HOP_FIELDS[$classname][1];
        $hosts = [];
        foreach (self::_positiveIds(array_filter($ownerIDs, 'is_scalar')) as $id) {
            $hosts[] = (int)self::_newEntity($owner, $id)->get('hostID');
        }
        return self::_positiveIds($hosts);
    }
    /**
     * Refuses a job or task a body names when its host is outside the
     * caller's scope (#2708).
     *
     * For a hop class, on a create and on an edit that changes the field. An
     * id that names no host is refused the same way, so the answer does not
     * say whether the job or task exists. A caller with no bound passes.
     *
     * @param string $classname the lowercased class name (a HOST_HOP_FIELDS key)
     * @param mixed  $id        the job or task id the body names
     *
     * @throws \Exception 400 for a value that is not an id, 404 when the host
     *                    is out of scope
     *
     * @return void
     */
    private static function _assertHopInScope($classname, $id)
    {
        if (null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        self::_assertWholeId($id);
        $hosts = self::_hopHostIDs($classname, [$id]);
        self::_assertReferencesInScope(
            'host',
            count($hosts) > 0 ? $hosts : [self::UNPROVABLE_HOST]
        );
    }
    /**
     * Refuses a multicast session a body names, unless every host in it is in
     * the caller's scope.
     *
     * For the SESSION_FIELDS, on a create and on an edit that changes the
     * field. A session with no task host is refused too, as its own edit and
     * delete are. 0 names no session: it takes a task out of one. A caller
     * with no bound passes.
     *
     * @param mixed $id the session id the body names
     *
     * @throws \Exception 400 for a value that is not an id, 404 when a host is
     *                    out of scope
     *
     * @return void
     */
    private static function _assertSessionInScope($id)
    {
        // Empty means "no session", as for any other reference.
        if ('' === $id || null === Authorization::scopedObjectIDs('host')) {
            return;
        }
        self::_assertWholeId($id);
        if ((int)$id > 0) {
            self::_assertReferencesInScope('host', self::_sessionHostIDs((int)$id));
        }
    }
    /**
     * Refuses a multicast task that joins a session by name, when the session
     * has a host outside the caller's scope.
     *
     * The sessions are the ones Host::createImagePackage() would pick from:
     * this whole name, in any case, the host's image, not finished, in the
     * storage group the host is served from. Both use
     * Host::namedSessionFilter().
     * Another site can use the same name in its own group. A group task never
     * joins by name.
     *
     * @param Host     $Host     the host the task is for
     * @param object   $TaskType the task type, as the REST read answers it
     * @param object   $task     the decoded request body
     *
     * @throws \Exception 404 when a host of the session is out of scope
     *
     * @return void
     */
    private static function _assertNamedSessionInScope($Host, $TaskType, $task)
    {
        if (empty($task->sessionjoin)
            || !$TaskType->isMulticast
            || null === Authorization::scopedObjectIDs('host')
        ) {
            return;
        }
        try {
            $target = $Host->resolveStorageTarget($Host->getImage(), $TaskType, true);
        } catch (\Exception $e) {
            // createImagePackage() refuses it for the same reason, and joins
            // nothing.
            return;
        }
        $sessions = self::getList(
            'multicastsession',
            Host::namedSessionFilter(
                $task->taskName ?? '',
                $Host->getImage()->get('id'),
                self::fastmerge(
                    self::getQueuedStates(),
                    (array)self::getProgressState()
                ),
                $target['node']->get('storagegroupID')
            )
        );
        foreach (array_filter($sessions) as $session) {
            // createImagePackage() never joins one that does not take the
            // host (#3535).
            if (MulticastSession::acceptsHost((int)$session->id, (int)$Host->get('id'))) {
                self::_assertSessionInScope((int)$session->id);
            }
        }
    }
    /**
     * Refuses a task or an association that puts a host in a session of
     * another site (#3535). The rule holds for every caller, not only for one
     * who is limited to sites.
     *
     * @param object $class     the row with the body applied
     * @param string $classname a SESSION_FIELDS key
     *
     * @throws \Exception 400
     *
     * @return void
     */
    private static function _assertSessionAccepts($class, $classname)
    {
        $sessionID = (int)$class->get(self::SESSION_FIELDS[$classname]);
        if ($sessionID < 1) {
            return;
        }
        $hostID = 'task' === $classname
            ? (int)$class->get('hostID')
            : (int)self::_newEntity('task', (int)$class->get('taskID'))->get('hostID');
        if (!MulticastSession::acceptsHost($sessionID, $hostID)) {
            throw new \Exception(
                _('That session belongs to another site'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuses a site for a new session that a user limited to sites does not
     * have (#3535). 404, as for another reference out of scope.
     *
     * @param mixed $siteID the site the body names
     *
     * @throws \Exception 404
     *
     * @return void
     */
    private static function _assertSessionSite($siteID)
    {
        $mine = MulticastSession::writerSites();
        if ('' === $siteID || null === $mine) {
            return;
        }
        if (!self::_isWholeId($siteID) || !in_array((int)$siteID, $mine, true)) {
            throw new \Exception(
                _('A referenced object does not exist.'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
    }
    /**
     * Sets the site of a session that a create makes (#3535). A body that
     * names none gets the only site of a user who is limited to one, and a
     * user limited to several or to none is refused. The catch-all is every
     * site, so it is stored as none.
     *
     * @param object $Session the session with the body applied
     * @param object $vars    the decoded request body
     *
     * @return void
     */
    private static function _setSessionSite($Session, $vars)
    {
        $posted = $vars->siteID ?? '';
        if ('' === $posted) {
            $site = MulticastSession::unnamedSite();
            if (null !== $site) {
                $Session->set('siteID', $site);
            }
        } elseif (SiteScope::sitesInUse()
            && (int)$posted === SiteScope::catchAllID()
        ) {
            $Session->set('siteID', null);
        }
    }
    /**
     * The site of a host, group, user or user group that a create makes
     * (#3414). The class has no siteID field: the caller stores the answer
     * with Site::addNewMember(), in the transaction of the create. A named
     * site is also held to the rule of the create page
     * (Site::assertCanManage()).
     *
     * @param string $classname the lowercased class
     * @param object $vars      the decoded request body
     *
     * A body with no siteID, or an empty one (0, null, ''), is never refused:
     * a client that knows no sites sends none.
     *
     * @throws \Exception for a named site only: 400 when it does not exist,
     *                    404 when it is not the user's, 403 when the create
     *                    page refuses it
     *
     * @return int The site id, or 0 for none.
     */
    private static function _newObjectSite($classname, $vars)
    {
        if (!in_array($classname, self::SITE_CREATE_CLASSES, true)) {
            return 0;
        }
        $posted = $vars->siteID ?? '';
        if (in_array($posted, ['', 0, '0'], true)) {
            return Site::onlySite();
        }
        self::_assertSessionSite($posted);
        if (!self::_isWholeId($posted) || !(new Site((int)$posted))->isValid()) {
            self::_sendBadReferences(['siteID']);
        }
        Site::assertCanManage([$posted], $classname . '.create');
        return (int)$posted;
    }
    /**
     * Refuses a value that is not a whole number. A check casts to int and
     * the column can round, so "5.9" would be judged as one id and stored as
     * another.
     *
     * @param mixed $id the id the body names
     *
     * @throws \Exception 400
     *
     * @return void
     */
    private static function _assertWholeId($id)
    {
        if (!self::_isWholeId($id)) {
            throw new \Exception(
                _('A referenced id must be a whole number.'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Refuses a change to a row whose stored host is outside the caller's
     * scope (#2708).
     *
     * _assertEditReferences() skips a field the edit leaves unchanged, so a
     * new softwareID on a row whose hostID stays put was never checked. The
     * stored host decides: a row of a host the caller cannot open is not
     * the caller's to change. Every class counts, by what _referenceNode()
     * says the stored field names, and the two classes whose host is one hop
     * away (HOST_HOP_FIELDS) count through the job or task they store. A
     * multicast session counts through every task host in it (_rowHosts()).
     * A group scheduled task is not judged here: _assertScheduledEditInScope()
     * decides what a PUT may change on it (name and description only, when
     * the group has a member out of scope). Same status and
     * message as a reference to such a host. Re-sending a stored value is
     * not a change.
     *
     * @param object $class     the loaded row
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $vars      the decoded request body
     *
     * @throws \Exception 404 when the stored host is out of scope
     *
     * @return void
     */
    private static function _assertStoredHostInScope(
        $class,
        $classname,
        $classVars,
        $vars
    ) {
        foreach (array_keys($classVars['databaseFields']) as $key) {
            // _applyEditFields() skips a null field and never sets the id.
            if ('id' === $key
                || !property_exists($vars, $key)
                || null === $vars->$key
            ) {
                continue;
            }
            $val = $vars->$key;
            if (is_scalar($val)
                && (string)$val === (string)$class->get($key)
            ) {
                continue;
            }
            // A change. The stored host decides, not the one the body names.
            // _rowHosts() names them all: a stored host, every member of a
            // stored group (a group scheduled task), the host of a stored
            // job or task, and every task host of a multicast session.
            // A group task is judged by _assertScheduledEditInScope(): a
            // mixed group's task changes only name and description. Its
            // group is left out here, so a rename still passes.
            $hosts = self::_rowHosts($classname, $classVars, $class, false);
            // The one a changed hop field would move the row to counts too.
            $changes = static function ($field) use ($class, $vars) {
                return null !== $field
                    && isset($vars->$field)
                    && !(is_scalar($vars->$field)
                    && (string)$vars->$field === (string)$class->get($field));
            };
            $hop = self::HOST_HOP_FIELDS[$classname][0] ?? null;
            if ($changes($hop)) {
                self::_assertHopInScope($classname, $vars->$hop);
            }
            // Another task in the same session joins it too.
            $session = self::SESSION_FIELDS[$classname] ?? null;
            if ($changes($session)) {
                self::_assertSessionInScope($vars->$session);
            } elseif (null !== $session && $changes($hop)) {
                self::_assertSessionInScope($class->get($session));
            }
            self::_assertReferencesInScope('host', $hosts);
            return;
        }
    }
    /**
     * Refuses a REST delete of a row that references a host or group outside
     * the caller's scope (#2708).
     *
     * A delete is a change, so it follows the edit rules: a row whose stored
     * host (or, one hop away, the host of its job or task) is out of scope
     * gives 404, and a group grant row whose stored group has a member
     * outside the caller's sites gives 403. Called only from delete(), the
     * REST entry, before anything is written. deletemass() does not call it:
     * the in-process callers (the legacy client, a model's destroy(), a
     * group's remove methods) run with no bound user and must not be judged.
     * The row is loaded by its own id and its stored fields are read, with no
     * site-scope fragment. A group scheduled task counts through every member
     * of its group, and a multicast session through every task host in it
     * (_rowHosts()). The host or group object itself is not judged here: its
     * own node is already scope-gated. A caller with no bound is not changed.
     *
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $row       the loaded row the delete takes
     *
     * @throws \Exception 404 for an out-of-scope host or group (#2727), 403
     *                    for a mixed group
     *
     * @return void
     */
    private static function _assertDeleteRowInScope(
        $classname,
        $classVars,
        $row
    ) {
        self::_assertReferencesInScope(
            'host',
            self::_rowHosts($classname, $classVars, $row)
        );
        // The delete takes the image out of its storage group.
        if ('imageassociation' === $classname) {
            self::_assertReferencesInScope('image', [$row->get('imageID')]);
        }
        if (self::_isGroupGrantClass($classname)) {
            $groupID = (int)$row->get(self::GRANT_CLASS_FIELDS[$classname][1]);
            if ($groupID > 0) {
                // A hidden stored group is a 404 before the 403 (#2727).
                $stored = new Group($groupID);
                $stored->assertVisibleInScope();
                $stored->assertGrantInScope();
            }
        }
    }
    /**
     * Refuse a group body that grants a printer, snapin or module when the
     * group has a member outside the user's sites (#2384).
     *
     * Called with the body's hosts already applied to $group in memory, so
     * the members are the ones the group will hold after the request. It
     * runs before the first grant or removal is written, so a refusal
     * leaves nothing changed. Only an id the group does not hold yet adds
     * reach, so a list of held ids, or an empty one, passes.
     *
     * @param Group  $group the group, with the body's hosts applied
     * @param object $vars  the decoded request body
     *
     * @throws \Exception code 403 when a member is outside the user's sites
     *
     * @return void
     */
    private static function _assertGroupGrantInScope($group, $vars)
    {
        $grants = [
            'snapins' => ['groupsnapinassociation', 'snapinID'],
            'printers' => ['groupprinterassociation', 'printerID'],
            'modules' => ['groupmoduleassociation', 'moduleID']
        ];
        foreach ($grants as $key => $spec) {
            if (isset($vars->{$key})) {
                $group->assertNewGrantInScope(
                    $spec[0],
                    $spec[1],
                    $vars->{$key}
                );
            }
        }
    }
    /**
     * Enables editing/updating a specified object.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    public static function edit($class, $id)
    {
        $lock = null;
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            // If-Match: hold the object lock from before the load until the
            // save is done, so the compare below and the write are one step
            // (see ETag). No If-Match: no lock, the behavior of old.
            $ifMatch = self::_ifMatch();
            if ('' !== $ifMatch) {
                $lock = ETag::lock($classVars['databaseTable'], $id);
            }
            // One transaction for every write: a refusal at any step leaves
            // the database as it was (#3392). sendResponse() rolls back a
            // refusal that ends the request inside it.
            $endedTasks = [];
            self::$DB->retryTransaction(
                static function () use (
                    $class,
                    $classname,
                    $classVars,
                    $id,
                    $ifMatch,
                    &$vars,
                    &$endedTasks
                ) {
                    $endedTasks = [];
                    $class = self::_newEntity($class, $id);
                    self::_requireFound($class, true);
                    if ('' !== $ifMatch) {
                        self::_requirePrecondition($class, $classname, $ifMatch);
                    }
                    $vars = self::_requestObject();
                    self::_assertEditName($class, $classname, $vars);
                    // Before any key compare (#2708).
                    self::_assertGrantIdsWhole($classname, $vars);
                    $grantBefore = self::_groupGrantKey($class, $classname);
                    $bundleItemBefore = self::_bundleItemKey($class, $classname);
                    $groupBundleBefore = self::_groupBundleKey($class, $classname);
                    $schedBefore = self::_scheduledKey($class, $classname, $classVars);
                    // Both ends: editing a task of a type the role may not start
                    // is refused, and so is changing one into such a type.
                    self::_assertTaskTypeOf($class, $classname);
                    $policyBefore = self::_firmwarePolicyBefore($class, $classname);
                    $captureBefore = self::_captureKey($class, $classname);
                    $sessionBefore = self::_sessionKey($class, $classname);
                    $stateBefore = self::_editState($class);
                    self::_applyEditFields($class, $classname, $classVars, $vars);
                    self::_assertTaskTypeOf($class, $classname);
                    self::_assertCaptureAllowed($class, $classname, $captureBefore);
                    self::_assertSessionVerified($class, $classname, $sessionBefore);
                    self::_assertFirmwarePolicyOf($class, $classname, $policyBefore);
                    self::_assertScheduledMulticastOneGroup($class, $classname);
                    self::_assertScheduledEditInScope(
                        $class,
                        $classname,
                        $classVars,
                        $schedBefore
                    );
                    self::_assertGroupGrantRowInScope(
                        $class,
                        $classname,
                        $grantBefore
                    );
                    self::_assertBundleItemGrantInScope(
                        $class,
                        $classname,
                        $bundleItemBefore
                    );
                    self::_assertGroupBundleGrantInScope(
                        $class,
                        $classname,
                        $groupBundleBefore
                    );
                    self::_applyEditAssociations($class, $classname, $vars, $id);
                    // A bad slug or mask is a refused field value: 400 (v1: 422),
                    // as on create, not the 406 save() would answer (ADR 0049 §7).
                    if ($class instanceof RegProfile) {
                        $formatErrors = [];
                        foreach ($class->formatProblems() as $field => $message) {
                            $formatErrors[] = self::_fieldProblem(
                                $field,
                                'validation.invalid',
                                $message
                            )['errors'][0];
                        }
                        self::_sendFieldProblems($formatErrors);
                    }
                    self::_assertPrinterType($class);
                    self::_assertNodeComplete($class);
                    // Store the data and recreate.
                    // If failed present so.
                    if (self::_saveEdited($class, $endedTasks, $stateBefore)) {
                        // An object that does not read back answers 404 below, so it
                        // is checked before the COMMIT.
                        self::_requireFound(new $class($id));
                    } else {
                        self::_refuseBadReference($classname, $classVars, $vars);
                        self::sendResponse(
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }
                }
            );
            self::_finishEndedTasks($endedTasks);
            // The body of an update is the saved object, shaped as a v1 read.
            self::_armV1('single', $classname);
            self::_answerWritten($classname, $id);
        } catch (DuplicateKey $e) {
            // A MAC another host owns (#2763): nothing was written.
            self::_sendDuplicate($e);
        } catch (\Exception $e) {
            self::_refuseBadReference($classname, $classVars, $vars, $e);
            self::_sendWriteCaught($e);
        } finally {
            ETag::unlock($lock);
        }
    }
    /**
     * Refuses an edit that leaves a required setting of a storage node empty.
     *
     * Such a node opens for an edit, so that it can be repaired (#4571). The
     * edit must fill in every empty setting, as on create. The full access rule
     * of the model goes first: a user who cannot repair the node is told so.
     *
     * @param object $class The object, with the body applied.
     *
     * @return void
     */
    private static function _assertNodeComplete($class)
    {
        if (!$class instanceof StorageNode) {
            return;
        }
        $class->assertAssignable();
        $errors = [];
        foreach ($class->emptySettings() as $field) {
            $errors[] = self::_fieldProblem(
                $field,
                'validation.required',
                _('Required database field is empty') . ': ' . $field
            )['errors'][0];
        }
        self::_sendFieldProblems($errors);
    }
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
     * The ENDS_ONCE columns of an object.
     *
     * @param object $class The edited object.
     *
     * @return array|null Table, id column and state column; null for others.
     */
    private static function _stateColumns($class)
    {
        foreach (self::ENDS_ONCE as $columns) {
            if ($class instanceof $columns[0]) {
                return array_slice($columns, 1);
            }
        }
        return null;
    }
    /**
     * The state of an object before an edit applies its fields.
     *
     * @param object $class The loaded object.
     *
     * @return int The state id, or 0 for a class that _stateColumns() skips.
     */
    private static function _editState($class)
    {
        return null === self::_stateColumns($class)
            ? 0
            : (int)$class->get('stateID');
    }
    /**
     * Saves the object of an edit. A task the edit moves to Complete,
     * Canceled or Failed also gets its webhook event, in the transaction of
     * the save (ADR 0051 section 6, #3409).
     *
     * An object of _stateColumns() that is in one of getTerminalStates() does
     * not change its state: 409 (#3448). The same state, or no state, is not
     * a change. A state that an administrator added is not an end state.
     *
     * Only the task row is written, as before: its snapin job and its
     * multicast session are not touched. The cancel route does that.
     *
     * @param object $class       The edited object.
     * @param array  $endedTasks  Takes the host id and the new state of each
     *                            task that moved, by task id, for
     *                            _finishEndedTasks().
     * @param int    $stateBefore The _editState() before the edit's fields.
     *
     * @throws DuplicateKey when a unique value is taken, as save() does
     *
     * @return bool Whether the object was saved.
     */
    private static function _saveEdited($class, array &$endedTasks, $stateBefore)
    {
        $columns = self::_stateColumns($class);
        $stateID = self::_editState($class);
        // save() writes only the fields that changed, so the stored state
        // is not touched here.
        if (null === $columns || $stateID === $stateBefore) {
            return (bool)$class->save();
        }
        $wires = [
            (int)self::getCompleteState() => Outbox::TASK_COMPLETED,
            (int)self::getCancelledState() => Outbox::TASK_CANCELED,
            (int)self::getFailedState() => Outbox::TASK_FAILED
        ];
        $wire = $class instanceof Task ? ($wires[$stateID] ?? null) : null;
        $ends = self::getTerminalStates();
        $moved = false;
        $save = static function () use ($class) {
            return (bool)$class->save();
        };
        try {
            $saved = self::$DB->transaction(
                static function () use ($class, $columns, $ends, $wire, $stateID, $save, &$moved) {
                    // The stored state, locked: another process can have
                    // ended the task since the edit loaded it.
                    list($table, $idColumn, $stateColumn) = $columns;
                    $rows = self::$DB->query(
                        "SELECT `$stateColumn` FROM `$table`"
                        . " WHERE `$idColumn` = :id FOR UPDATE",
                        [],
                        [':id' => (int)$class->get('id')]
                    )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
                    $stored = array_column((array)$rows, $stateColumn);
                    if ($stateID === (int)($stored[0] ?? 0)) {
                        return $save();
                    }
                    if (isset($stored[0]) && in_array((int)$stored[0], $ends, true)) {
                        // Ends the request, which rolls back the edit.
                        self::setErrorMessage(
                            $class instanceof Task
                                ? _('It has ended, so its state cannot change. Create a new task instead.')
                                : _('It has ended, so its state cannot change.'),
                            HTTPResponseCodes::HTTP_CONFLICT
                        );
                    }
                    if (null === $wire) {
                        return $save();
                    }
                    $moved = true;
                    return Outbox::transition($class, $wire, $save);
                }
            );
        } catch (\PDOException $e) {
            // The whole edit is gone, and runs again (#3437).
            if (PDODB::askedToRestart($e)) {
                throw $e;
            }
            // Rolled back, and PDODB logged the statement. In a bulk edit
            // the caller rolls back the other objects on this false.
            $saved = false;
        }
        if ($saved && $moved) {
            $endedTasks[(int)$class->get('id')] = [(int)$class->get('hostID'), $stateID];
        }
        return $saved;
    }
    /**
     * Writes the log row of each task an edit ended, and the audit row of
     * each one it canceled (#3465), and refreshes the U-Boot files of their
     * hosts. Call it after the COMMIT.
     *
     * @param array $endedTasks [host id, state id] by task id, of
     *                          _saveEdited().
     *
     * @return void
     */
    private static function _finishEndedTasks(array $endedTasks)
    {
        TaskLog::recordStates(array_keys($endedTasks));
        $canceled = array_filter(
            $endedTasks,
            static function ($ended) {
                return (int)self::getCancelledState() === $ended[1];
            }
        );
        (new TaskManager())->auditCancel(array_keys($canceled));
        UbootTftpSync::removeMany(array_column($endedTasks, 0));
    }
    /**
     * Generates our task element.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    public static function task($class, $id)
    {
        // An Idempotency-Key makes a retry of this task create safe: the
        // same key and request replays the first answer (see Idempotency).
        self::_idempotencyBegin();
        $classname = strtolower($class);
        $class = self::_newEntity($class, $id);
        self::_requireFound($class);
        $tids = Route::getIds('tasktype', false);
        $task = self::_requestObject();
        try {
            Authorization::assertTaskType(
                $task->taskTypeID ?? 0,
                $classname,
                $id
            );
        } catch (\Exception $e) {
            self::_sendCaught($e);
            return;
        }
        // The other tasking classes have a cancel but nothing to image
        // (#3429). Before this check the call below was a fatal error.
        if (!method_exists($class, 'createImagePackage')) {
            self::setErrorMessage(
                _('Only a host or a group can start a task'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        // Group only (#2213): `conflicts` is absent, "exclude" or "replace".
        // Both refusals sit out here with the check above, so no result
        // wrapper (ADR 0011) can turn them into a 500.
        if ($class instanceof Group && isset($task->conflicts)) {
            if (!in_array($task->conflicts, ['exclude', 'replace'], true)) {
                self::_sendCaught(
                    new \Exception(
                        _('Invalid choice for hosts that already have a task'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    )
                );
                return;
            }
            // Replacing cancels tasks: the permission Task Management's
            // cancel needs. The refusal writes a DENIED audit row (#2559).
            if ('replace' === $task->conflicts) {
                try {
                    Authorization::assertPermission(
                        'task.task',
                        _('You may not cancel tasks')
                    );
                } catch (\Exception $e) {
                    self::_sendCaught($e);
                    return;
                }
            }
        }
        // Group only (#2313): `splitByStorageGroup` is absent or a boolean.
        // The check sits out here with the one above, for the same reason.
        $splitByStorageGroup = false;
        if ($class instanceof Group && isset($task->splitByStorageGroup)) {
            $splitByStorageGroup = filter_var(
                $task->splitByStorageGroup,
                FILTER_VALIDATE_BOOLEAN,
                FILTER_NULL_ON_FAILURE
            );
            if (null === $splitByStorageGroup) {
                self::_sendCaught(
                    new \Exception(
                        _('Invalid value for splitByStorageGroup'),
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    )
                );
                return;
            }
        }
        // A host that joins by name (#3431): `taskName` is one name, not a
        // list or an object. Out here with the two above, for the same reason.
        if ($class instanceof Host
            && !empty($task->sessionjoin)
            && isset($task->taskName)
            && !is_scalar($task->taskName)
        ) {
            self::_sendCaught(
                new \Exception(
                    _('Invalid value for taskName'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                )
            );
            return;
        }
        Route::indiv('tasktype', $task->taskTypeID);
        $TaskType = json_decode(Route::getData());
        // A snapin task has snapins to run, or it is refused (#3801). Out
        // here with the checks above, for the same reason. An All Snapins
        // task with no `deploySnapins` means every snapin.
        $typeID = (int)$TaskType->id;
        if (TaskType::ALL_SNAPINS === $typeID && !isset($task->deploySnapins)) {
            $task->deploySnapins = true;
        }
        if (in_array($typeID, TaskType::SNAPINTASKS, true)
            && !self::_isUsableDeploySnapins($task->deploySnapins ?? null)
        ) {
            self::_sendCaught(
                new \Exception(
                    TaskType::SINGLE_SNAPIN === $typeID
                        ? _('Invalid value for deploySnapins: it must name one snapin')
                        : _('Invalid value for deploySnapins'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                )
            );
            return;
        }
        // `firmwareFirst` (#2457): absent, or 0 or 1; a Deploy only. A 1
        // needs the Firmware Update permission, as the UI forms and the
        // generic task routes do. Checked here, outside the try below, so
        // no refusal can turn into a 500. Nothing is created on a refusal.
        $firmwareFirst = false;
        try {
            // The helper only acts on the 'task' class name.
            self::_normalizeFirmwareFirst('task', $task);
            $firmwareFirst = 1 === ($task->firmwareFirst ?? 0);
            if ($firmwareFirst) {
                self::_assertFirmwareFirstFor(
                    $task->taskTypeID,
                    $classname,
                    $id
                );
            }
            if ($class instanceof Host) {
                self::_assertNamedSessionInScope($class, $TaskType, $task);
            }
            if ($class instanceof Group) {
                // The image the task names is checked like the image itself.
                self::_assertReferencesInScope(
                    'image',
                    [($task->imageID ?? null) ?: null]
                );
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
            return;
        }
        // A failed read can look like a refusal: no hosts, no image (#4704).
        $failedQueries = PDODB::$failedQueries;
        try {
            $deploySnapins = false;
            $snapinAbortOnFailure = false;
            if (isset($task->deploySnapins)) {
                $deploySnapins = $task->deploySnapins;
                if ($deploySnapins === true) {
                    $deploySnapins = -1;
                } elseif (
                    !is_numeric($deploySnapins) || (
                        $deploySnapins < 0 && $deploySnapins != -1
                    )
                ) {
                    $deploySnapins = false;
                }
            }
            if (isset($task->snapinAbortOnFailure)) {
                $snapinAbortOnFailure = (bool)$task->snapinAbortOnFailure;
            }
            // Opt-in for a capture: createImagePackage() cancels the target's
            // queued snapins once the task is certain, instead of refusing
            // the capture over them (forum 18325).
            $cancelSnapins = !empty($task->cancelSnapins);
            // Group only (#2213): `conflicts: "replace"` cancels the QUEUED
            // tasks of member hosts that already hold one, so those hosts
            // are tasked too. Absent or "exclude" keeps the old behavior:
            // such hosts are skipped. The API never answers 409 for this.
            // createImagePackage() cancels them itself, past its checks, and
            // only while they are still queued.
            $replaceTaskIDs = [];
            if ($class instanceof Group
                && 'replace' === ($task->conflicts ?? '')
            ) {
                $replaceTaskIDs = Group::replaceableTaskIDs(
                    $class->getTaskConflicts((array)$TaskType->initIDs)
                );
            }
            $packageArgs = [
                $TaskType,
                ($task->taskName ?? ''),
                ($task->shutdown ?? false),
                ($task->debug ?? false),
                $deploySnapins,
                $class instanceof Group,
                (self::_basicAuthCredentials()[0] ?: 'API'),
                $task->passreset ?? '',
                $task->sessionjoin ?? '',
                $task->wol ?? 1,
                false,
                $snapinAbortOnFailure,
                0,
                0,
                $cancelSnapins,
                NodeAddress::FAMILY_AUTO,
                // Group only: the image every host receives (#2213). 0 keeps
                // the old choice. A host ignores it.
                (int)($task->imageID ?? 0),
            ];
            if ($class instanceof Host) {
                // Slots 18 and 19: taskImageID and diskSelect, which this
                // route leaves at their defaults, then firmwareFirst.
                $packageArgs[] = 0;
                $packageArgs[] = false;
                $packageArgs[] = $firmwareFirst;
            }
            if ($class instanceof Group) {
                // Group only: slot 18 is $replaceTaskIDs on a Group but
                // $taskImageID on a Host, so a Host never receives it.
                $packageArgs[] = $replaceTaskIDs;
                // Slots 19 and 20: the left-out out-parameter, which this
                // route has no use for, then the split confirmation (#2313).
                $leftOut = [];
                $packageArgs[] = &$leftOut;
                $packageArgs[] = $splitByStorageGroup;
                // Slots 21 and 22: the two arguments after the split
                // confirmation, left at their defaults, then firmwareFirst.
                $packageArgs[] = 'keep';
                $packageArgs[] = [];
                $packageArgs[] = $firmwareFirst;
            }
            // A host may already hold a task, and a snapin task converts it
            // and makes none. Read its id before the call to tell the two.
            $had = self::heldTaskID($class);
            $made = $class->createImagePackage(...$packageArgs);
            // v1 only (ADR 0050 section 9): the answer names the tasks. The
            // unversioned route keeps its 200 and the placeholder body.
            if (Problem::$strict) {
                $ids = self::createdTaskIDs($class, $made);
                self::_sendTasksCreated(
                    $ids,
                    self::tasksWereCreated($ids, $had)
                );
            }
        } catch (MulticastSplitRequired $e) {
            // The hosts span storage groups and the body did not confirm.
            // Nothing was created. A 400 that names the groups, so an API
            // caller never gets a session that cannot reach some of its
            // hosts (#2313). Not a 409: this route answers none for tasks.
            self::setErrorMessage(
                sprintf(
                    /* translators: %s is the sentence that names the storage
                       groups */
                    _('%s Send splitByStorageGroup as true to start one session for each group.'),
                    $e->getMessage()
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        } catch (ImageProtected | DeployRefused $e) {
            // The image may not be captured, or the task is refused. Nothing
            // was created. Only a group gets here:
            // Host::createImagePackage() sends its own 400.
            // A query that failed meanwhile makes the reason doubtful: that
            // is a server fault, answered as the last catch does (#4704).
            if ($failedQueries !== PDODB::$failedQueries) {
                Problem::logInternal($e, 'task create');
                self::setErrorMessage(
                    $e->getMessage(),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            self::setErrorMessage(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        } catch (\Exception $e) {
            // The multicast port lock stayed busy (#2892). Nothing was
            // created and the same request can succeed: answer it the way
            // ETag answers its own busy lock.
            if (MulticastSession::PORT_LOCK_BUSY === $e->getCode()) {
                self::refuse(
                    HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                    'server.busy',
                    $e->getMessage(),
                    ['Retry-After: 1']
                );
            }
            // The emitter redacts a 5xx body (ADR 0049 rule 5), so the text
            // is logged here with the exception's class, file and trace.
            Problem::logInternal($e, 'task create');
            self::setErrorMessage(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * Whether `deploySnapins` of a snapin task gives it snapins to run
     * (#3801): true or -1 for every snapin, or the ID of a snapin that exists.
     *
     * @param mixed $value The value from the request body.
     *
     * @return bool
     */
    private static function _isUsableDeploySnapins($value)
    {
        if (true === $value) {
            return true;
        }
        // Loose on purpose: "7" and 7.0 are the ID 7, and 7.5 is none.
        if (!is_numeric($value) || (int)$value != $value) {
            return false;
        }
        $id = (int)$value;
        return -1 === $id
            || ($id > 0 && count(self::getIds('snapin', ['id' => $id])) > 0);
    }
    /**
     * The ids of the tasks a task create made, from what it returned.
     *
     * A Host keeps the task it holds after the call in its `task` relation: a
     * new one, or the one it had when the call converted it (see
     * tasksWereCreated()). A Group returns `sessions` for a multicast deploy,
     * each with the `taskIDs` of its session. Any other group task returns
     * the batch insert's exact `ids`, read from the server for every chunk,
     * so a concurrent insert or an auto_increment_increment above 1 cannot
     * skew them. A task type that makes no task, such as a group wake-up,
     * gives no id.
     *
     * @param object $class The Host or Group the task was made for.
     * @param mixed  $made  What createImagePackage() returned.
     *
     * @return array<int> The task ids, in the order made.
     */
    public static function createdTaskIDs($class, $made)
    {
        $ids = [];
        if ($class instanceof Host) {
            $ids[] = self::heldTaskID($class);
        } elseif (is_array($made) && isset($made['sessions'])) {
            foreach ((array)$made['sessions'] as $session) {
                foreach ((array)($session['taskIDs'] ?? []) as $taskID) {
                    $ids[] = (int)$taskID;
                }
            }
        } elseif (is_array($made)) {
            foreach ((array)($made['ids'] ?? []) as $taskID) {
                $ids[] = (int)$taskID;
            }
        }

        return array_values(array_filter($ids, static function ($id) {
            return $id > 0;
        }));
    }
    /**
     * The id of the valid task a Host holds, or 0 for none (or a Group).
     *
     * @param object $class The Host or Group.
     *
     * @return int
     */
    public static function heldTaskID($class)
    {
        if (!($class instanceof Host)) {
            return 0;
        }
        $task = $class->get('task');

        return ($task instanceof Task && $task->isValid())
            ? (int)$task->get('id')
            : 0;
    }
    /**
     * Did a task create make its tasks, or only reuse one?
     *
     * A snapin task on a host that already holds a task converts that task
     * and keeps its id. The id after the call is then the id before it, and
     * nothing was created.
     *
     * @param array<int> $ids The ids from createdTaskIDs().
     * @param int        $had The id heldTaskID() read before the call.
     *
     * @return bool
     */
    public static function tasksWereCreated(array $ids, $had)
    {
        if (count($ids) < 1) {
            return false;
        }

        return !(1 === count($ids) && (int)$had > 0 && $ids[0] === (int)$had);
    }
    /**
     * Ends a v1 task create (ADR 0050 section 9).
     *
     * 201 with `{"tasks": [{"id", "url"}, ...]}`, one entry for each task
     * made. `Location` names the task only when exactly one was made. When no
     * task was made the request still succeeded, as it does unversioned, so
     * the answer is 200 with an empty `tasks`. When the call only reused a
     * task the host held, the answer is 200 with that task, and no Location:
     * the handle is useful, but nothing was created.
     *
     * @param array<int> $ids     The ids from createdTaskIDs().
     * @param bool       $created False when the call reused a held task.
     *
     * @return void
     */
    private static function _sendTasksCreated(array $ids, $created = true)
    {
        $tasks = [];
        foreach ($ids as $id) {
            $tasks[] = ['id' => $id, 'url' => self::_v1Url('task', $id)];
        }
        if ($created && 1 === count($ids)) {
            self::_v1Location('task', $ids[0]);
        }
        self::sendResponse(
            ($created && count($ids) > 0)
                ? HTTPResponseCodes::HTTP_CREATED
                : HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(['tasks' => $tasks], JSON_UNESCAPED_SLASHES)
        );
    }
    /**
     * Refuses a create whose `name` is already taken.
     *
     * Narrower than _assertEditName(): there is no stored object to compare
     * against, so any existing name is a collision, and an empty name is not
     * refused here -- the databaseFieldsRequired pass below is what catches a
     * missing one. Classes in $nonUniqueNameClasses are exempt entirely.
     *
     * Answers through setErrorMessage(), which throws, so this either returns
     * having found nothing wrong or does not return at all.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertCreateName($classname, $vars)
    {
        $exists = false;
        if (property_exists($vars, 'name')) {
            // The name the writer stores (see _requestName()).
            $exists = self::_nameExists(
                $classname,
                self::_requestName($vars->name)
            );
        }
        $uniqueNames = !in_array($classname, self::$nonUniqueNameClasses);
        if ($exists && $uniqueNames) {
            self::setErrorMessage(
                _('Already created'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Whether a row of the class has this name. A class with no name field
     * has none: exists() would build a query on an empty column, which the
     * database refuses, and in a transaction that fails the request (#3392).
     *
     * @param string $classname The lowercased class name.
     * @param string $name      The name, as the writer stores it.
     *
     * @return bool
     */
    private static function _nameExists($classname, $name)
    {
        if (!isset(self::_classVars($classname)['databaseFields']['name'])) {
            return false;
        }
        return (bool)self::getClass($classname)->getManager()->exists($name);
    }
    /**
     * Sets the image of a group's hosts for an edit or a create.
     *
     * '' and false are not ids and change nothing. The foreign key refused
     * them, so a database without that key lost the images (#3392).
     * PUT /group/join answers an error for them and does not use this.
     *
     * @param Group $class   The group.
     * @param mixed $imageID The sent value.
     *
     * @return void
     */
    private static function _addGroupImage($class, $imageID)
    {
        if ('' !== $imageID && false !== $imageID) {
            $class->addImage($imageID);
        }
    }
    /**
     * Refuses a user password that breaks the password rules (#2514).
     *
     * FOG_USER_MINPASSLENGTH and FOG_USER_VALIDPASSCHARS were checked only by
     * the browser, so the API set any password. Runs before any field is
     * set: from create(), and from _applyEditFields(), which both edit() and
     * the bulk edit use. A body that does not name a password changes none,
     * so it is not checked.
     *
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertUserPassword($classname, $vars)
    {
        if ('user' !== $classname || !isset($vars->password)) {
            return;
        }
        $error = PasswordPolicy::error((string)$vars->password);
        if (null !== $error) {
            self::setErrorMessage(
                $error,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('password', 'validation.invalid', $error)
            );
        }
    }
    /**
     * Refuses a storage node edit that moves the node with no new password.
     *
     * The same rule as the edit page (StorageNode::targetChangeRefusal()):
     * a changed address, user, SSH port or FTP port needs a new non-empty
     * password, or the stored one would go to the new target. A field the
     * body does not name keeps its stored value.
     *
     * @param object $class     The loaded object being edited.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertStorageNodePassword($class, $classname, $vars)
    {
        if ('storagenode' !== $classname || !$class instanceof StorageNode) {
            return;
        }
        $pass = isset($vars->pass) ? trim((string)$vars->pass) : '';
        $error = $class->targetChangeRefusal(
            '' === $pass,
            isset($vars->ip) ? trim((string)$vars->ip) : $class->get('ip'),
            isset($vars->user) ? trim((string)$vars->user) : $class->get('user'),
            isset($vars->sshport) ? $vars->sshport : $class->get('sshport'),
            isset($vars->ftpport) ? $vars->ftpport : $class->get('ftpport')
        );
        if (null !== $error) {
            self::setErrorMessage(
                $error,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('pass', 'validation.invalid', $error)
            );
        }
    }
    /**
     * Refuses a storage node create or edit that sets another node's address.
     *
     * The same rule as the pages (StorageNode::addressRefusal()), answered
     * 409 like a name that is already taken. A body with no `ip` sets none.
     * The full access rule of the model goes first, for a free address too: the
     * answer must not tell that another node uses the address (#4688).
     *
     * @param object $class     The loaded object, or the new one on a create.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _assertStorageNodeAddress($class, $classname, $vars)
    {
        if ('storagenode' !== $classname || !isset($vars->ip)) {
            return;
        }
        (clone $class)->set('ip', (string)$vars->ip)->assertAssignable();
        $error = StorageNode::addressRefusal(
            (string)$vars->ip,
            (int)$class->get('id')
        );
        if (null !== $error) {
            // The API never names the other node: addressRefusal() searches
            // every node, and a caller may not be allowed to read them all.
            // The UI message, for an admin on the storage pages, keeps it.
            $error = _('Another storage node already uses this address.');
            // The errors[] entry in the shape _sendDuplicate() uses, so a
            // client that reads errors[].field on resource.duplicate finds
            // `ip` here too.
            self::setErrorMessage(
                $error,
                HTTPResponseCodes::HTTP_CONFLICT,
                [
                    'code' => 'resource.duplicate',
                    'errors' => [[
                        'field' => 'ip',
                        'code' => 'resource.duplicate',
                        'message' => _('This value is already in use')
                    ]]
                ]
            );
        }
    }
    /**
     * Copies the request body onto a new object, field by field.
     *
     * Deliberately NOT shared with _applyEditFields(); see the note there
     * for the three differences, all of which live in this loop.
     *
     * @param object $class     The new object being populated.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return array The fields refused for length or type, field => errors[]
     *               entry. Not set on the object; create() answers them with
     *               the required fields (#3294).
     */
    private static function _applyCreateFields($class, $classname, $classVars, $vars)
    {
        self::_signalColumnKeys($classVars, $vars);
        // Collected, so the create names every problem at once (#3294).
        $problems = [];
        // v1: dates need a zone and booleans arrive as JSON booleans. Before
        // the checks below, which judge what is stored. A date without a
        // zone is collected too.
        $vars = self::_v1NormalizeBody($classVars, $vars, $problems);
        // These lists of links write nothing here: refuse them (#2691).
        self::_refuseUnwrittenLists($classname, $vars);
        self::_normalizeFirmwareFirst($classname, $vars);
        self::_normalizeGroupFlag($classname, $vars);
        self::_assertTagKeyUnset($classname, $vars->name ?? '', $vars);
        // A string that cannot fit its column is a 400, not a 500 (#2694).
        self::_assertFieldLengths($classname, $classVars, $vars, $problems);
        // Max reboot re-runs has a fixed range (Snapin::REBOOT_RERUNS_*);
        // set() would store any value. An empty value becomes the default.
        if ('snapin' === $classname && isset($vars->rerunLimit)) {
            $vars->rerunLimit = Snapin::parseRerunLimit($vars->rerunLimit);
        }
        $serverOwned = self::serverOwnedFields($classname);
        // The loop below rewrites the column names in $classVars into keys;
        // the reference check needs the columns as declared.
        $columnVars = $classVars;
        foreach ($classVars['databaseFields'] as &$key) {
            $key = $class->key($key);
            if (property_exists($vars, $key)) {
                $val = $vars->$key;
            } else {
                $val = null;
            }
            // A refused value is never set.
            if ('id' == $key
                || null === $val
                || isset($problems[$key])
            ) {
                continue;
            }
            // Null passed above rather than the object: there is no
            // stored value to compare a create against, so the test
            // is whether a value was asked for at all.
            if (in_array($key, $serverOwned, true)) {
                self::_refuseServerOwned(null, $key, $val);
                unset($key);
                continue;
            }
            // A reference to a scoped object must be one the caller may
            // see (#2295).
            $node = self::_referenceNode($classname, $key, $vars);
            if (null !== $node) {
                self::_assertReferencesInScope($node, [$val]);
            }
            if ($key === (self::HOST_HOP_FIELDS[$classname][0] ?? null)) {
                self::_assertHopInScope($classname, $val);
            }
            if ($key === (self::SESSION_FIELDS[$classname] ?? null)) {
                self::_assertSessionInScope($val);
            }
            // Before the reference check, so another site and a missing one
            // answer alike for a limited user (#3535).
            if ('multicastsession' === $classname && 'siteID' === $key) {
                self::_assertSessionSite($val);
            }
            // After the scope check, so a hidden object and a missing one
            // answer alike for a bounded caller (#3392). '' stays "required".
            if ('' !== $val
                && self::_refusedReference($classname, $columnVars, $key, $val, $vars)
            ) {
                $problems[$key] = self::_badReference($key);
                continue;
            }
            $class->set($key, $val);
            unset($key);
        }
        // GH-1946: save() now lets an omitted field take its column DEFAULT.
        // uAllowAPI's DEFAULT is 1, which would grant API access to every
        // user created without the field. Held at the old 0 until that
        // access change is decided on its own.
        if ('user' === $classname && !property_exists($vars, 'api')) {
            $class->set('api', 0);
        }
        return $problems;
    }
    /**
     * Signals a body key that is spelled as a COLUMN of the class (ADR 0050
     * section 6).
     *
     * The REST layer reads and writes property names only. A key that is a
     * column name and not a property name (`hostName` for `name`) is ignored,
     * as it always was, so a script that sends it believes it wrote a field
     * and did not. Behavior stays the same on both prefixes; the response
     * gains the Deprecation headers and the log gains one line, which finds
     * those scripts.
     *
     * @param array  $classVars The class's reflected variables.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _signalColumnKeys($classVars, $vars)
    {
        $fields = (array)($classVars['databaseFields'] ?? []);
        $found = [];
        foreach (array_keys(get_object_vars($vars)) as $key) {
            if (array_key_exists($key, $fields)) {
                // A property name: accepted.
                continue;
            }
            if (in_array($key, $fields, true)) {
                $found[] = $key;
            }
        }
        if ([] === $found) {
            return;
        }
        Deprecation::signal(
            'column-name body keys: ' . implode(',', $found),
            self::COLUMN_KEYS_DEPRECATED_SINCE,
            null,
            self::COLUMN_KEYS_DOCS
        );
    }
    /**
     * Turns the v1 spellings in a create or update body into what is stored
     * (ADR 0050 section 9). Only on the v1 prefix.
     *
     * A datetime or timestamp field must carry `Z` or `+hh:mm`; it is stored
     * in the storage zone. A naive value is 422 validation.invalid naming the
     * field. A JSON true or false in a boolean column is stored as 1 or 0.
     * Runs before the length and type checks, which judge the stored form.
     * Returns a clone: the bulk edit applies one shared body to many
     * objects, and a second pass over a converted value would refuse it.
     *
     * The create passes $problems: each refused field is added to it, by
     * field, and left out of the returned body, so the create can name every
     * problem in one answer (#3294). Without it the first problem is
     * answered at once.
     *
     * @param array      $classVars The class's reflected variables.
     * @param object     $vars      The decoded request body.
     * @param array|null $problems  Collects the problems instead, field =>
     *                              errors[] entry.
     *
     * @return object The body to use: the same object off v1, a clone on v1.
     */
    private static function _v1NormalizeBody($classVars, $vars, &$problems = null)
    {
        if (!Problem::$strict) {
            return $vars;
        }
        $vars = clone $vars;
        $table = (string)($classVars['databaseTable'] ?? '');
        $ctx = self::_v1Context();
        foreach ((array)($classVars['databaseFields'] ?? []) as $property => $column) {
            if (!property_exists($vars, $property)) {
                continue;
            }
            list($ok, $stored) = V1Shape::valueIn(
                $vars->$property,
                self::columnType($table, (string)$column),
                $ctx
            );
            if (!$ok) {
                $message = sprintf(
                    _('%s must be a date and time with a zone, for example 2026-12-12T14:03:00Z'),
                    $property
                );
                if (is_array($problems)) {
                    $problems[$property] = self::_fieldProblem(
                        (string)$property,
                        'validation.invalid',
                        $message
                    )['errors'][0];
                    // Not judged again by the checks that follow.
                    unset($vars->$property);
                    continue;
                }
                self::setErrorMessage(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    self::_fieldProblem((string)$property, 'validation.invalid', $message)
                );
            }
            $vars->$property = $stored;
        }
        return $vars;
    }
    /**
     * Applies the join-table changes a create body asks for.
     *
     * A switch on one variable, for the same reason _applyEditAssociations()
     * is: per-class methods here would each have a single call site.
     *
     * Two things it does that are not associations, and both have to stay
     * here rather than move to the caller. The host arm folds `mac` and
     * `primac` into `$vars->macs` and shifts the primary off the front, and
     * create() reads what is left of that list after save() to add the
     * secondaries -- so the mutation has to be visible to the caller, which
     * it is because $vars is an object handle rather than a copied array.
     *
     * @param object $class     The new object being populated.
     * @param string $classname The lowercased class name.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _applyCreateAssociations($class, $classname, $vars)
    {
        self::_assertListsInScope($vars);
        // A new group reads imageID only with hosts.
        if ('group' === $classname && isset($vars->hosts)) {
            self::_assertGroupImageInScope($vars, (array)$vars->hosts);
        }
        // Every id looked up before anything is written (#3392).
        self::_assertListIdsExist($classname, $vars, null, true);
        switch ($classname) {
            case 'host':
                // A MAC another host owns refuses the create with 409,
                // before the host row is written and with the field that
                // carried it, since the three are merged below (#2763).
                foreach (['primac', 'mac', 'macs'] as $macField) {
                    if (isset($vars->$macField)) {
                        $class->assertMacsFree(
                            (array)$vars->$macField,
                            $macField
                        );
                    }
                }
                // A MAC that another request stores after this check stays
                // with its host too (#4508).
                $class->keepMacOwners();
                if (isset($vars->mac)) {
                    $vars->macs = array_merge(
                        (array)$vars->mac,
                        isset($vars->macs) ? (array)$vars->macs : []
                    );
                }
                // edit() honors 'primac' but create() did not, and 'primac'
                // is an additionalFields entry derived from the
                // MACAddressAssociation join rather than a real column, so
                // the databaseFields loop above skips it too. The result was
                // a create that named its primary MAC returning 200 with a
                // host that had no MAC at all -- which then never matches a
                // PXE request, so the host silently reads as unregistered.
                // Prepended rather than appended: 'primac' says explicitly
                // which MAC is primary, so it must win the array_shift below
                // over the positional 'mac'/'macs' forms.
                if (isset($vars->primac)) {
                    $vars->macs = array_merge(
                        (array)$vars->primac,
                        isset($vars->macs) ? (array)$vars->macs : []
                    );
                }
                if (isset($vars->macs)) {
                    // Set the primary MAC now (deferred via the 'mac' key
                    // and persisted by save() once the host id exists).
                    // Secondaries are added after save() below, when
                    // $this->get('id') is valid — otherwise they would be
                    // inserted with hmHostID=0 and orphaned.
                    $vars->macs = array_unique((array)$vars->macs);
                    $class->addPriMAC(array_shift($vars->macs));
                }
                if (isset($vars->snapins)) {
                    $class->addSnapin($vars->snapins);
                }
                if (isset($vars->printers)) {
                    $class->addPrinter($vars->printers);
                }
                if (isset($vars->modules)) {
                    $class->set('modules', $vars->modules);
                }
                if (isset($vars->groups)) {
                    $class->addGroup($vars->groups);
                }
                break;
            case 'group':
                // snapins, printers and modules are NOT applied here: the
                // Group add methods write their join rows at once, keyed on
                // the group id, and a new group has no id until save(). They
                // returned early and the grants were dropped while the
                // create answered 200 (#2395). create() applies them after
                // save(), like a host's secondary MACs.
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                    if (isset($vars->imageID)) {
                        self::_addGroupImage($class, $vars->imageID);
                    }
                }
                break;
            case 'image':
            case 'snapin':
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                }
                if (isset($vars->storagegroups)) {
                    $class->addGroup($vars->storagegroups);
                }
                break;
            case 'printer':
                if (isset($vars->hosts)) {
                    $class->addHost($vars->hosts);
                }
                break;
        }
    }
    /**
     * The body lists that write a link row, by the table each one names.
     *
     * @var array
     */
    private static $_listsByParent = [
        'groups' => 'groups',
        'hosts' => 'hosts',
        'modules' => 'modules',
        'nfsgroups' => 'storagegroups',
        'printers' => 'printers',
        'snapins' => 'snapins',
    ];
    /**
     * The body lists of link ids, by class: list field => the class each id
     * names.
     *
     * @var array
     */
    private static $_listReferences = [
        'group' => [
            'hosts' => 'host',
            'modules' => 'module',
            'printers' => 'printer',
            'snapins' => 'snapin',
        ],
        'host' => [
            'groups' => 'group',
            'modules' => 'module',
            'printers' => 'printer',
            'snapins' => 'snapin',
        ],
        'image' => ['hosts' => 'host', 'storagegroups' => 'storagegroup'],
        'printer' => ['hosts' => 'host'],
        'snapin' => ['hosts' => 'host', 'storagegroups' => 'storagegroup'],
    ];
    /**
     * Refuses a body whose list, or a group's imageID, names no object
     * (#3392).
     *
     * Runs before anything of the request is written: the list writes are
     * separate statements, so a failure on one of them left the earlier ones
     * done. It comes after the scope check, which answers for an object out of
     * scope and a missing one alike. So the query here asks only whether the
     * row is there.
     *
     * @param string      $classname The lowercased class name.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit: an id it
     *                               already links is not looked up.
     * @param bool        $create    A group create reads imageID only with
     *                               hosts.
     *
     * @return void
     */
    private static function _assertListIdsExist($classname, $vars, $class = null, $create = false)
    {
        $problems = [];
        foreach (self::$_listReferences[$classname] ?? [] as $field => $node) {
            if (!isset($vars->$field)) {
                continue;
            }
            // The ids the writers keep: they drop 0 and blanks.
            $ids = self::positiveIntIds((array)$vars->$field);
            if (null !== $class && count($ids) > 0) {
                $ids = array_diff(
                    $ids,
                    self::positiveIntIds(self::_linkedIds($class, $classname, $field))
                );
            }
            if (!self::_idsExist($node, $ids)) {
                $problems[] = $field;
            }
        }
        if ('group' === $classname
            && isset($vars->imageID)
            && (!$create || isset($vars->hosts))
        ) {
            $image = $vars->imageID;
            // '' and false are not ids. See _addGroupImage().
            if ('' !== $image
                && false !== $image
                && !((is_int($image) || (is_scalar($image) && ctype_digit((string)$image)))
                && self::_idsExist('image', [(int)$image]))
            ) {
                $problems[] = 'imageID';
            }
        }
        self::_sendBadReferences($problems);
    }
    /**
     * The ids an object already links in one of its lists.
     *
     * @param object $class     The stored object.
     * @param string $classname The lowercased class name.
     * @param string $field     The list field.
     *
     * @return array
     */
    private static function _linkedIds($class, $classname, $field)
    {
        // A group's grants are not fields of the group.
        $grants = [
            'modules' => ['groupmoduleassociation', 'moduleID'],
            'printers' => ['groupprinterassociation', 'printerID'],
            'snapins' => ['groupsnapinassociation', 'snapinID'],
        ];
        if ('group' === $classname && isset($grants[$field])) {
            return (array)self::getIds(
                $grants[$field][0],
                ['groupID' => $class->get('id')],
                $grants[$field][1]
            );
        }
        return (array)$class->get($field);
    }
    /**
     * Whether every id names a row of the class. One query.
     *
     * Not a scoped read: the scope check has answered before this.
     *
     * @param string $node The class.
     * @param array  $ids  Integer ids.
     *
     * @return bool
     */
    private static function _idsExist($node, array $ids)
    {
        $ids = array_values(array_unique($ids));
        if (count($ids) < 1) {
            return true;
        }
        $classVars = self::_classVars($node);
        $column = $classVars['databaseFields']['id'];
        $params = [];
        foreach ($ids as $i => $id) {
            $params['ref_' . $i] = $id;
        }
        $rows = self::$DB->query(
            'SELECT `' . $column . '` FROM `' . $classVars['databaseTable']
            . '` WHERE `' . $column . '` IN (:' . implode(',:', array_keys($params)) . ')',
            [],
            $params
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() ?: [];
        return count($rows) === count($ids);
    }
    /**
     * The validation answer for fields that name no object. Returns when the
     * list is empty.
     *
     * @param array $fields The field names.
     *
     * @return void
     */
    private static function _sendBadReferences(array $fields)
    {
        $errors = [];
        foreach ($fields as $field) {
            $errors[] = self::_badReference($field);
        }
        self::_sendFieldProblems($errors);
    }
    /**
     * One errors[] entry for a field that names no object.
     *
     * @param string $field The field name.
     *
     * @return array
     */
    private static function _badReference($field)
    {
        return self::_fieldProblem(
            $field,
            'validation.invalid',
            _('A referenced object does not exist.')
        )['errors'][0];
    }
    /**
     * Whether a sent reference is refused before the write (#3392).
     *
     * A scheduled task's hostID names a host, or a group when isGroupTask is
     * set, so it has no foreign key and a wrong id was stored. A boolean in a
     * required reference stored 1.
     *
     * @param string      $classname The lowercased class name.
     * @param array       $classVars The class's field definitions.
     * @param string      $key       The field.
     * @param mixed       $value     The value sent, or the stored one.
     * @param object      $vars      The decoded request body.
     * @param object|null $class     The stored object on an edit, else null.
     *
     * @return bool
     */
    private static function _refusedReference($classname, $classVars, $key, $value, $vars, $class = null)
    {
        if ('scheduledtask' === $classname && 'hostID' === $key) {
            return !self::_isReferenceId($value)
                || !self::_idsExist(
                    self::_referenceNode($classname, $key, $vars, $class),
                    [(int)$value]
                );
        }
        return is_bool($value)
            && in_array($key, self::_requiredReferenceFields($classname, $classVars), true);
    }
    /**
     * Whether a value is a whole number of 1 or more, as save() reads a
     * required reference. A boolean is not one.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    private static function _isReferenceId($value)
    {
        return !is_bool($value)
            && false !== filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    }
    /**
     * The reference fields a row cannot do without: NOT NULL ones, and the
     * ones the model requires.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return array Field names.
     */
    private static function _requiredReferenceFields($classname, $classVars)
    {
        $columns = self::_referenceColumns((string)$classVars['databaseTable']);
        return array_merge(
            self::createReferenceFields($classname, $classVars),
            array_filter(
                (array)$classVars['databaseFieldsRequired'],
                function ($key) use ($classVars, $columns) {
                    return isset($columns[$classVars['databaseFields'][$key] ?? '']);
                }
            )
        );
    }
    /**
     * Every body field of a class that answers validation.invalid when it
     * names no object. The API document lists them.
     *
     * Three of them answer request.invalid instead, from a rule of their own
     * with no field list: host.hardwareModelID, host.siteScopeID and
     * pxemenuoptions.winpeID.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     *
     * @return array Field names.
     */
    public static function checkedReferenceFields($classname, $classVars)
    {
        $columns = self::_referenceColumns((string)($classVars['databaseTable'] ?? ''));
        $server = array_merge(
            ['id'],
            (array)($classVars['databaseFieldsToIgnore'] ?? []),
            self::serverOwnedFields($classname),
            // A rule of the class answers these first, with another status.
            [
                'pxemenuoptions' => ['parent'],
                'rolepermission' => ['roleID'],
                'scheduledtask' => ['taskTypeID'],
                'task' => ['typeID'],
            ][$classname] ?? []
        );
        $fields = [];
        foreach ((array)($classVars['databaseFields'] ?? []) as $field => $column) {
            if (isset($columns[$column]) && !in_array($field, $server, true)) {
                $fields[] = $field;
            }
        }
        if ('scheduledtask' === $classname) {
            $fields[] = 'hostID';
        }
        if ('group' === $classname) {
            $fields[] = 'imageID';
        }
        return array_merge($fields, array_keys(self::$_listReferences[$classname] ?? []));
    }
    /**
     * Answers a failed write whose cause is a bad id that the client sent
     * (#3392). Returns when the cause is anything else, so the caller's own
     * answer stands.
     *
     * The database says which column it refused (PDODB), so no lookup is made
     * before a write. A zero id in a required reference fails in save()
     * before the database, so the sent value is read for that one.
     * The scope checks have already run: a caller bound to sites never gets
     * here with an id it may not see.
     *
     * @param string          $classname The lowercased class name.
     * @param array           $classVars The class's reflected variables.
     * @param object|null     $vars      The decoded request body.
     * @param \Throwable|null $e         What was caught, if anything.
     *
     * @return void
     */
    private static function _refuseBadReference($classname, $classVars, $vars, ?\Throwable $e = null)
    {
        // A refusal with a status of its own keeps it.
        if (null !== $e && $e->getCode() >= 400 && $e->getCode() < 500) {
            return;
        }
        if (!is_object($vars)) {
            return;
        }
        $field = null;
        $violation = PDODB::$foreignKeyViolation;
        if (null !== $violation) {
            if (0 === strcasecmp($violation['table'], (string)$classVars['databaseTable'])) {
                $key = array_search($violation['column'], $classVars['databaseFields'], true);
            } else {
                $key = self::$_listsByParent[strtolower($violation['parent'])] ?? false;
            }
            if (false !== $key && isset($vars->$key)) {
                $field = $key;
            }
        }
        if (null === $field) {
            // save() refuses a required reference that is no whole number of
            // 1 or more, where the column takes NULL too (images.imageOSID).
            foreach (self::_requiredReferenceFields($classname, $classVars) as $key) {
                if (isset($vars->$key) && !self::_isReferenceId($vars->$key)) {
                    $field = $key;
                    break;
                }
            }
        }
        if (null !== $field) {
            self::_sendBadReferences([$field]);
        }
    }
    /**
     * The columns of a table that have a declared foreign key.
     *
     * @param string $table The database table.
     *
     * @return array column => true
     */
    private static function _referenceColumns($table)
    {
        $columns = [];
        foreach (SchemaReconciler::constraints() as $key) {
            if (!empty($key['enabled']) && $key['child'] === $table) {
                $columns[$key['column']] = true;
            }
        }
        return $columns;
    }
    /**
     * The fields of a class that are NOT NULL references (#3392).
     *
     * A create that leaves one out writes a 0 that no parent row has, and the
     * foreign key answers 500. So a create requires it. Not in
     * $databaseFieldsRequired: save() and the pages read that list too. A
     * field the server writes is left out, because a client cannot send it.
     * Core tables only: the manifest has no plugin table.
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     *
     * @return string[] The field names.
     */
    public static function createReferenceFields($classname, $classVars)
    {
        $table = (string)($classVars['databaseTable'] ?? '');
        $manifest = SchemaReconciler::manifest();
        $columns = (array)($manifest['tables'][$table]['columns'] ?? []);
        $references = self::_referenceColumns($table);
        $server = array_merge(
            ['id'],
            (array)($classVars['databaseFieldsToIgnore'] ?? []),
            self::serverOwnedFields($classname)
        );
        $fields = [];
        foreach ((array)($classVars['databaseFields'] ?? []) as $field => $column) {
            if (isset($references[$column])
                && !in_array($field, $server, true)
                && isset($columns[$column])
                && !V1Shape::nullable($columns[$column])
            ) {
                $fields[] = $field;
            }
        }
        return $fields;
    }
    /**
     * Refuses a create that leaves a required column null.
     *
     * Required is $databaseFieldsRequired and createReferenceFields().
     *
     * create() calls it at two points. When _applyCreateFields() refused a
     * field, it runs straight after the field loop, before the checks on the
     * populated object and the associations, with those $problems: the
     * create is refused there, so nothing after it runs. A scope or
     * server-owned refusal in the field loop still answers first, alone.
     * Otherwise it runs after the
     * associations, with no $problems, because an arm such as host's
     * `modules` sets a column of its own -- so a body that only names it
     * there would otherwise be refused for a field it did in fact supply.
     * At the early call such a field can be named missing beside the
     * refused ones.
     *
     * $problems are the fields _applyCreateFields() refused for length,
     * type or (v1) a date without a zone. They lead errors[], and a field
     * among them is not also called missing.
     *
     * @param object $class     The populated object, not yet saved.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's reflected variables.
     * @param array  $problems  Refused fields, field => errors[] entry.
     *
     * @return void
     */
    private static function _assertCreateRequired($class, $classname, $classVars, array $problems = [])
    {
        // Every problem in one answer, so a client fixes the payload once
        // (#3294). One missing field answers exactly as it always did.
        $errors = $problems;
        $needed = array_merge(
            (array)$classVars['databaseFieldsRequired'],
            self::createReferenceFields($classname, $classVars)
        );
        foreach ($needed as $required) {
            $key = (string)$class->key($required);
            if (isset($errors[$key])) {
                continue;
            }
            $val = $class->get($key);
            // get() answers '' for a field nobody set, never null, so a
            // null-only test never fired and save() failed later as a 500.
            // A missing required field is the client's error: 400. GH-1952.
            if (null === $val || (is_string($val) && '' === trim($val))) {
                $errors[$key] = [
                    'field' => $key,
                    'code' => 'validation.required',
                    'message' => _('Required database field is empty') . ": " . $key
                ];
            }
        }
        // A registration profile's slug and mask have a format of their
        // own, which save() would refuse one at a time.
        if ($class instanceof RegProfile) {
            foreach ($class->formatProblems() as $field => $message) {
                if (isset($errors[$field])) {
                    continue;
                }
                $errors[$field] = [
                    'field' => $field,
                    'code' => 'validation.invalid',
                    'message' => $message
                ];
            }
        }
        self::_sendFieldProblems($errors);
    }
    /**
     * Answers 400 (v1: 422) naming every refused field, or returns if none.
     *
     * One field answers the body _fieldProblem() builds. More fields answer
     * one body: the shared code when every field has it, else
     * validation.invalid, and the messages joined with "; " (ADR 0049).
     *
     * @param array $errors errors[] entries, keyed by field or not.
     *
     * @return void
     */
    private static function _sendFieldProblems(array $errors)
    {
        if (0 === count($errors)) {
            return;
        }
        $errors = array_values($errors);
        if (1 === count($errors)) {
            $message = $errors[0]['message'];
            $code = $errors[0]['code'];
        } else {
            $codes = array_unique(array_column($errors, 'code'));
            $code = 1 === count($codes) ? $codes[0] : 'validation.invalid';
            // Every field is named in the text, as in errors[].
            $message = implode('; ', array_column($errors, 'message'));
        }
        self::setErrorMessage(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            ['code' => $code, 'errors' => $errors]
        );
    }
    /**
     * The problem members for a refusal that names one field (ADR 0049).
     *
     * @param string $field   The field the client sent, by its API name.
     * @param string $code    The problem code, for the body and for the field.
     * @param string $message The text for the field.
     *
     * @return array `code` and `errors`, ready for setErrorMessage().
     */
    private static function _fieldProblem($field, $code, $message)
    {
        return [
            'code' => $code,
            'errors' => [
                [
                    'field' => $field,
                    'code' => $code,
                    'message' => $message
                ]
            ]
        ];
    }
    /**
     * Creates an item.
     *
     * @param string $class The class to work with.
     *
     * @return void
     */
    public static function create($class)
    {
        // v1: a Task and a HostDirectory row cannot be made by the generic
        // create. Task requires an `id` that only the insert assigns. The
        // router refuses hostID on a HostDirectory as server-owned, and the
        // model requires it. Every request answered a validation.* code. A
        // task starts from a host or a group. The FOG Client reports a
        // directory row (DirectoryFacts::report()). Before the idempotency
        // record, the body and any save. The route's permission has run
        // already (401 and 403 come first). The unversioned route keeps its
        // frozen answer.
        $refusedCreates = [
            'task' => _('A task is not created here. Start one with POST /api/v1/{host,group}/{id}/task.'),
            'hostdirectory' => _('A host directory row is not created here. The server writes these rows from FOG Client reports and directory rejoins.'),
        ];
        $refusedKey = strtolower((string)$class);
        if (Problem::$strict && isset($refusedCreates[$refusedKey])) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }
            $message = $refusedCreates[$refusedKey];
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_METHOD_NOT_ALLOWED,
                ['code' => 'request.method_not_allowed']
            );
        }
        // An Idempotency-Key makes a retry of this create safe: the same
        // key and request replays the first answer (see Idempotency).
        self::_idempotencyBegin();
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            // One transaction for every write: a refusal at any step leaves
            // nothing stored (#3392). sendResponse() rolls back a refusal
            // that ends the request inside it.
            $id = self::$DB->retryTransaction(
                static function () use (
                    $class,
                    $classname,
                    $classVars,
                    &$vars
                ) {
                    $class = self::_newEntity($class);
                    // #2756: a create never overwrites. A duplicate unique key
                    // throws DuplicateKey, answered below as 409 resource.duplicate.
                    $class->plainInsert();

                    $vars = self::_requestObject();

                    self::_assertCreateName($classname, $vars);
                    self::_assertUserPassword($classname, $vars);
                    // Before any key compare (#2708).
                    self::_assertGrantIdsWhole($classname, $vars);
                    $problems = self::_applyCreateFields($class, $classname, $classVars, $vars);
                    // A value that cannot be stored is answered now, with every
                    // missing or invalid field beside it (#3294). The checks below
                    // would judge an object that lacks the refused value.
                    if ([] !== $problems) {
                        self::_assertCreateRequired($class, $classname, $classVars, $problems);
                    }
                    self::_assertTaskTypeOf($class, $classname);
                    if ('multicastsession' === $classname) {
                        self::_setSessionSite($class, $vars);
                    }
                    if (isset(self::SESSION_FIELDS[$classname])) {
                        self::_assertSessionAccepts($class, $classname);
                    }
                    self::_assertCaptureAllowed($class, $classname, []);
                    self::_assertFirmwarePolicyOf($class, $classname, '');
                    self::_assertScheduledMulticastOneGroup($class, $classname);
                    self::_assertScheduledGroupInScope($class, $classname);
                    self::_assertGroupGrantRowInScope($class, $classname);
                    self::_assertBundleItemGrantInScope($class, $classname);
                    self::_assertGroupBundleGrantInScope($class, $classname);
                    self::_applyCreateAssociations($class, $classname, $vars);
                    self::_assertCreateRequired($class, $classname, $classVars);
                    // After the missing fields, which every caller may read. The
                    // address is for full access only (#4688).
                    self::_assertStorageNodeAddress($class, $classname, $vars);
                    self::_assertSessionVerified($class, $classname, []);
                    if ('filedeletequeue' === $classname) {
                        $class->assertObjectDeletable();
                    }
                    self::_assertPrinterType($class);
                    $site = self::_newObjectSite($classname, $vars);
                    // Store the data and recreate.
                    // If failed present so.
                    try {
                        $saved = $class->save();
                    } catch (DuplicateKey $e) {
                        // The primary MAC, taken after the check.
                        if ('host' === $classname && $e->isHostMac()) {
                            throw DuplicateKey::hostMac(self::_macField($vars, $class->get('mac')));
                        }
                        throw $e;
                    }
                    if ($saved) {
                        $id = $class->get('id');
                        Site::addNewMember($classname, $id, $site);
                        $class = new $class($id);
                        if ('host' === $classname && !empty($vars->macs)) {
                            $class->addMacsOrRefuse(
                                (array)$vars->macs,
                                function ($mac) use ($vars) {
                                    return self::_macField($vars, $mac);
                                }
                            );
                        }
                        // A group's grants need its id; see the group arm of
                        // _applyCreateAssociations() (#2395).
                        if ('group' === $classname) {
                            if (isset($vars->snapins)) {
                                $class->addSnapin($vars->snapins);
                            }
                            if (isset($vars->printers)) {
                                $class->addPrinter($vars->printers);
                            }
                            if (isset($vars->modules)) {
                                $class->addModule($vars->modules);
                            }
                        }
                        // An object that does not read back answers 404 below,
                        // so it is checked before the COMMIT.
                        self::_requireFound(self::_newEntity($classname, $id));
                    } else {
                        self::_refuseBadReference($classname, $classVars, $vars);
                        self::sendResponse(
                            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                        );
                    }

                    return $id;
                }
            );
            // The body of a create is the new object, shaped as a v1 read.
            self::_armV1('single', $classname);
            self::_answerWritten($classname, $id);
            // v1 only: 201 and where the new object lives. Printed here,
            // which ends the request, because the dispatcher's own print
            // sends 200 (see createSnapinWithFile()).
            if (Problem::$strict) {
                // The id the read just loaded, so the Location names the
                // object the body describes.
                $newId = is_array(self::$data) ? (string)(self::$data['id'] ?? '') : '';
                self::_v1Location($classname, $newId);
                self::printer(self::$data, HTTPResponseCodes::HTTP_CREATED);
            }
        } catch (DuplicateKey $e) {
            self::_sendDuplicate($e);
        } catch (\Exception $e) {
            self::_refuseBadReference($classname, $classVars, $vars, $e);
            self::_sendWriteCaught($e);
        }
    }
    /**
     * The field of a create that carried a MAC.
     *
     * For the refusal of a MAC that another request stored between the check
     * and the write (#4508): it names the field, as the check does.
     *
     * @param object $vars The body, after _applyCreateAssociations().
     * @param mixed  $mac  The taken MAC.
     *
     * @return string
     */
    private static function _macField($vars, $mac)
    {
        // `macs` holds the MACs of the other two by now, so it is not asked.
        foreach (['primac', 'mac'] as $name) {
            $sent = array_map('strval', Host::parseMacList((array)($vars->$name ?? [])));
            if (in_array(Host::macToLower((string)$mac), $sent, true)) {
                return $name;
            }
        }
        return 'macs';
    }
    /**
     * Answers a create that hit a unique key: 409 resource.duplicate (#2756).
     *
     * One errors[] entry per clashing field, in the shape of _fieldProblem().
     * The text names fields and never the value the client sent. The legacy
     * `error` key is the same text as `detail` on both prefixes (ADR 0049).
     * Nothing was written.
     *
     * @param DuplicateKey $e The refused insert.
     *
     * @return void
     */
    private static function _sendDuplicate(DuplicateKey $e)
    {
        $code = 'resource.duplicate';
        $errors = [];
        foreach ($e->fields() as $field) {
            $errors[] = [
                'field' => $field,
                'code' => $code,
                'message' => _('This value is already in use')
            ];
        }
        $extra = ['code' => $code];
        if (count($errors) > 0) {
            $extra['errors'] = $errors;
        }
        self::setErrorMessage(
            $e->sentence(),
            HTTPResponseCodes::HTTP_CONFLICT,
            $extra
        );
    }
    /**
     * Sends the Location header of a v1 create (ADR 0050 section 9).
     *
     * `<webroot>api/v1/<class>/<id>`, from the same webroot the router
     * anchors its paths to.
     *
     * @param string $classname The lowercased class.
     * @param mixed  $id        The new object's id.
     *
     * @return void
     */
    private static function _v1Location($classname, $id)
    {
        if (headers_sent()) {
            return;
        }
        header('Location: ' . self::_v1Url($classname, $id));
    }
    /**
     * The v1 URL of one object: `<webroot>api/v1/<class>/<id>`.
     *
     * @param string $classname The lowercased class.
     * @param mixed  $id        The object's id.
     *
     * @return string
     */
    private static function _v1Url($classname, $id)
    {
        return self::$_webrootbase . self::API_V1_SEGMENT . '/'
            . rawurlencode((string)$classname) . '/' . rawurlencode((string)$id);
    }
    /**
     * Answers 413 when PHP dropped the body of an upload over post_max_size,
     * so the handler does not report that no file was sent (#3662).
     *
     * @return void
     */
    private static function _refuseDroppedUpload()
    {
        $limit = (string)ini_get('post_max_size');
        if (UploadLimit::postDropped($_SERVER, $_POST, $_FILES, $limit)) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_PAYLOAD_TOO_LARGE,
                json_encode(['error' => UploadLimit::tooLargeMessage($limit)])
            );
        }
    }
    /**
     * Creates a Snapin from a multipart/form-data POST that includes
     * the snapin file. The UI's snapin add flow accepts an uploaded
     * file; the generic JSON `create` endpoint does not, so this is
     * the API-side counterpart for that flow.
     *
     * Maps the same exception types as the helper but with REST-
     * conventional codes: validation -> 400, transport/save -> 500.
     * The UI page deliberately preserves the legacy 400 for SSH/SFTP
     * RuntimeExceptions. See
     * docs/adr/0001-api-ui-http-status-divergence.md.
     *
     * @return void
     */
    public static function createSnapinWithFile()
    {
        try {
            self::_refuseDroppedUpload();
            if (empty($_FILES['snapinfile']['name'])
                || (int)($_FILES['snapinfile']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE
            ) {
                self::setErrorMessage(
                    _('A file must be uploaded via the "snapinfile" multipart field'),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
                return;
            }
            $Snapin = Snapin::uploadAndCreate($_POST, $_FILES);
            // indiv() only fills self::$data. The dispatcher then prints it
            // through printer(), whose sendResponse() sets 200 and overwrote
            // an http_response_code(201) set here, so the documented 201
            // never reached the client. Print it here with the code, which
            // ends the request.
            self::_armV1('single', 'snapin');
            self::indiv('Snapin', $Snapin->get('id'));
            if (Problem::$strict) {
                self::_v1Location('snapin', $Snapin->get('id'));
            }
            self::printer(self::$data, HTTPResponseCodes::HTTP_CREATED);
        } catch (DuplicateKey $e) {
            // #2756: the create lost a race on a unique key. Nothing was
            // written and the uploaded file was taken back off the node.
            self::_sendDuplicate($e);
        } catch (\InvalidArgumentException $e) {
            // JSON, not bare text: ADR 0049 rule 5. The 400 text is a
            // deliberate refusal and stays in the body.
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => $e->getMessage()])
            );
        } catch (\RuntimeException $e) {
            // 409: FOG deletes an old file of this name now. Nothing was
            // written, and the text names only the file that was sent.
            if (HTTPResponseCodes::HTTP_CONFLICT === $e->getCode()) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_CONFLICT,
                    json_encode(['error' => $e->getMessage()])
                );
                return;
            }
            // Covers SnapinSaveException (subclass) and any SSH/SFTP failure.
            // The text names a storage node address and a remote path, so
            // it goes to the log and the emitter redacts the body.
            Problem::logInternal($e, 'snapin upload');
            self::sendResponse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                json_encode(['error' => $e->getMessage()])
            );
        }
    }
    /**
     * Uploads one or more snapin files to a Storage Group's Master
     * Node over SFTP. Pure transport — does not create or modify any
     * Snapin DB row. After upload, the FOGSyncReplicator daemon
     * propagates the files to the group's other nodes on its normal
     * cycle.
     *
     * Closes #823.
     *
     * Multi-file: pass files as snapinfiles[]=@file1 snapinfiles[]=@file2.
     * Collision: a file that a snapin row names at the same place is
     * refused with 409 resource.duplicate, field snapinfiles, and nothing is
     * written (scorecard row 62), by the rule createwithfile uses (row 22).
     * A file at that name that no snapin row names is overwritten.
     * A queued delete of one of the names is canceled first; one that is
     * running refuses the upload with 409, and nothing is written.
     *
     * @param int $id Storage Group ID
     *
     * @return void
     */
    public static function uploadSnapinFiles($id)
    {
        try {
            self::_refuseDroppedUpload();
            $StorageGroup = new StorageGroup((int)$id);
            if (self::_refuseHidden('storagegroup', $id)
                || !$StorageGroup->isValid()
            ) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('storagegroup')
                );
                return;
            }
            if (empty($_FILES['snapinfiles']['name'])
                || !is_array($_FILES['snapinfiles']['name'])
            ) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        [
                            'error' => _('One or more files must be uploaded'
                                . ' via the "snapinfiles[]" multipart field')
                        ]
                    )
                );
                return;
            }
            $StorageNode = $StorageGroup->getMasterStorageNode();
            if (!$StorageNode || !$StorageNode->isValid()) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                    json_encode(
                        [
                            'error' => _('Storage Group has no reachable'
                                . ' Master Node')
                        ]
                    )
                );
                return;
            }
            Snapin::uploadFilesToNode(
                $StorageNode,
                $_FILES['snapinfiles'],
                (int)$StorageGroup->get('id')
            );
            // sendResponse exits, so printer() doesn't run and override
            // the status / emit a null body. 204 = success, no body.
            self::sendResponse(HTTPResponseCodes::HTTP_NO_CONTENT);
        } catch (DuplicateKey $e) {
            // Scorecard row 62: a snapin names one of the files here.
            self::_sendDuplicate($e);
        } catch (\InvalidArgumentException $e) {
            self::sendResponse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => $e->getMessage()])
            );
        } catch (\RuntimeException $e) {
            // 409: a queued delete of one of the names is running. Nothing
            // was written and the caller can try again, so it is not a
            // server fault and the text stays in the body.
            if (HTTPResponseCodes::HTTP_CONFLICT === $e->getCode()) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_CONFLICT,
                    json_encode(['error' => $e->getMessage()])
                );
                return;
            }
            Problem::logInternal($e, 'snapin upload');
            self::sendResponse(
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                json_encode(['error' => $e->getMessage()])
            );
        }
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
    private static function _blockerReasons(array $blockers)
    {
        $reasons = [];
        foreach ($blockers as $name => $reason) {
            $reasons[] = sprintf('%s %s', $name, $reason);
        }
        return implode('; ', $reasons);
    }
    /**
     * Installs a plugin: activate, create its tables, then record it.
     *
     * POST /plugin/{id}/install.
     *
     * The same three steps PluginManagementPage::installPost() performs,
     * in the same order, because the order is the contract: state first,
     * then Plugin::installdb() to apply the plugin's schema migrations,
     * and installed=1 LAST so the column only ever claims an install that
     * actually happened.
     *
     * installdb() is called without the install-state filter the web
     * Install button applies. Migration steps are append-only and
     * idempotent by contract (docs/PLUGIN_SCHEMA_MIGRATIONS.md) and
     * Schema::applyUpdates() resumes from the stored count, so calling it
     * on an installed plugin applies only steps it has not seen -- which
     * is what the Upgrade action does. One route therefore installs, and
     * brings a plugin whose code ships newer schema() steps up to date,
     * without a drop and recreate.
     *
     * That contract holds only for a plugin that adopted schema(). One
     * that did not is refused a SECOND install, because installdb() would
     * fall back to its legacy install() and drop its tables; see the
     * guard below.
     *
     * That also makes it the repair for a row whose installed flag was set
     * without the tables ever being created. The web Install action cannot
     * do it: installPost() filters on installed IN ('', 0, '0'), so it
     * skips a plugin that already claims to be installed.
     *
     * @param int $id The plugin id.
     *
     * @return void
     */
    public static function pluginInstall($id)
    {
        try {
            $Plugin = new Plugin((int)$id);
            if (self::_refuseHidden('plugin', $id) || !$Plugin->isValid()) {
                // setErrorMessage(), not sendResponse(): every error this
                // route can answer with is documented as the Error schema,
                // and sendResponse() writes the bare string into a body
                // labeled application/json. A generated client parses
                // that and gets a syntax error instead of the reason.
                self::setErrorMessage(
                    _('Plugin not found'),
                    HTTPResponseCodes::HTTP_NOT_FOUND
                );
            }
            // Same gate the page applies. A blocked plugin is one the
            // server has a reason to refuse -- a conflict with a core
            // feature that replaced it, for instance -- and the API must
            // not be the way around it. The generic edit route carries
            // the other half of this, on `state`; see Route::edit().
            $blockers = Plugin::activationBlockers([$Plugin->get('id')]);
            if (count($blockers)) {
                self::setErrorMessage(
                    self::_blockerReasons($blockers),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            // installdb() is idempotent only for a manager that adopted
            // the schema() contract. Without one it falls back to the
            // legacy install(), whose 1.5 shape opens with uninstall() --
            // a DROP -- and rebuilds; wolbroadcast destroyed its own
            // table on every install that way until fog-plugins#24. The
            // web Install button never met that because it filters on
            // installed IN ('', 0, '0'), and this route deliberately does
            // not filter, so the protection has to be restored here or
            // "install an installed plugin" silently means "empty it".
            //
            // A FIRST install of such a plugin is still allowed: there is
            // nothing to lose, and it is how a legacy plugin has always
            // been installed. A plugin with no manager at all (hooks
            // only) has neither method and re-installs as a no-op, which
            // is correct and must not be refused.
            $manager = $Plugin->getManager();
            if ($Plugin->get('installed')
                && !method_exists($manager, 'schema')
                && method_exists($manager, 'install')
            ) {
                self::setErrorMessage(
                    sprintf(
                        // translators: %s is the plugin name.
                        _('%s does not declare schema() migrations, so '
                            . 're-installing it would drop and recreate its '
                            . 'tables. Uninstall it first if that is what '
                            . 'you want.'),
                        $Plugin->get('name')
                    ),
                    HTTPResponseCodes::HTTP_BAD_REQUEST
                );
            }
            $Plugin->set('state', 1)->save();
            if (!$Plugin->installdb()) {
                self::setErrorMessage(
                    sprintf(
                        // translators: %s is the plugin name.
                        _('Failed to install %s'),
                        $Plugin->get('name')
                    ),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // Written here, by the server, having done the work. The
            // generic edit route refuses this column for exactly that
            // reason -- see Route::$serverOwnedFields.
            $Plugin->set('installed', 1)->save();
            self::sendResponse(HTTPResponseCodes::HTTP_NO_CONTENT);
        } catch (\Exception $e) {
            Problem::logInternal($e, 'plugin install');
            self::setErrorMessage(
                $e->getMessage(),
                HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }
    /**
     * Cancels a task element.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of the item.
     *
     * @return void
     */
    /**
     * Answers 404 unless the named item exists.
     *
     * Eight call sites: indiv(), edit(), task(), and all five of cancel()'s
     * arms. A cancel always names one object (GH-1949).
     *
     * Answers through sendResponse(), which throws, so this either returns
     * having found the item or does not return at all.
     *
     * @param object $class  The item addressed by the request.
     * @param bool   $toOpen The request reads or edits this item, so a row
     *                       that is not valid counts too when its class says
     *                       so (canOpen(), #4571). Never for a caller in PHP:
     *                       it uses the item, and takes 404 for "not usable".
     *
     * @return void
     */
    private static function _requireFound($class, bool $toOpen = false)
    {
        // isValid() alone passes any positive id for a class with no
        // required fields (ipxe, multicastsession, tasklog), so also ask
        // that load() found a row.
        if (!($toOpen ? $class->canOpen() : $class->isValid()) || !$class->wasFound()) {
            // ADR 0049: a body naming `<class>.not_found`. It is the same
            // body an out-of-scope object gets on the versioned prefix.
            self::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound(Problem::entity())
            );
        }
    }
    /**
     * The host ids a write on these rows reaches.
     *
     * A bulk cancel, approve or delete is a write, so the caller's scope
     * decides it, as for a REST delete (#2708). The management pages pass
     * the result to Authorization::requirePageObjectScopeMass('host', ...),
     * and cancel() to _assertReferencesInScope(). The resolver is _rowHosts().
     *
     * @param string $classname the class, such as snapintask, scheduledtask,
     *                          multicastsession, macaddressassociation or
     *                          agentenrollment
     * @param array  $ids       the ids the request names
     *
     * @return int[] host ids to judge, 0 left out
     */
    public static function rowHostIDs($classname, array $ids)
    {
        $classname = strtolower($classname);
        $classVars = self::_classVars($classname);
        $hosts = [];
        foreach (self::_positiveIds(array_filter($ids, 'is_scalar')) as $id) {
            $hosts = array_merge(
                $hosts,
                self::_rowHosts(
                    $classname,
                    $classVars,
                    self::_newEntity($classname, $id)
                )
            );
        }
        return self::_positiveIds($hosts);
    }
    /**
     * The host ids one loaded row reaches.
     *
     * The one resolver that rowHostIDs() (the bulk pages), delete(), the PUT
     * edit rules and cancel() share. The row is loaded by its own id with no
     * site-scope fragment, so another site's row is still read and judged.
     * It names:
     *  - each stored field that _referenceNode() says holds a host;
     *  - for a group scheduled task, every member of its group;
     *  - for a class whose host is one hop away (HOST_HOP_FIELDS), the host
     *    of the stored job or task;
     *  - for a multicast session, the host of every task in it.
     * A group task whose group is deleted or empty, and a session with no
     * task host, name UNPROVABLE_HOST: a bounded caller cannot be shown to
     * reach them, and unprovable is denied, as SiteScope::inScope() does for
     * a task. A caller with no bound passes it.
     *
     * @param string $classname the lowercased class name
     * @param array  $classVars the class's field definitions
     * @param object $row       the loaded row
     * @param bool   $groups    false leaves a group task's group out: the PUT
     *                          judges it in _assertScheduledEditInScope()
     *
     * @return int[] host ids, 0 left out
     */
    private static function _rowHosts($classname, $classVars, $row, $groups = true)
    {
        $hosts = [];
        foreach (array_keys($classVars['databaseFields']) as $ref) {
            if ('id' === $ref) {
                continue;
            }
            $node = self::_referenceNode($classname, $ref, (object)[], $row);
            if ('host' === $node) {
                $hosts[] = (int)$row->get($ref);
            } elseif ($groups && 'group' === $node && 'scheduledtask' === $classname) {
                // A group task's hostID names a group: every member counts.
                $group = new Group((int)$row->get($ref));
                $members = $group->isValid() ? $group->memberHostIDs() : [];
                $hosts = array_merge(
                    $hosts,
                    count($members) > 0 ? $members : [self::UNPROVABLE_HOST]
                );
            }
        }
        // A host one hop away: the stored job or task names it.
        $hop = self::HOST_HOP_FIELDS[$classname][0] ?? null;
        if (null !== $hop) {
            $hosts = array_merge(
                $hosts,
                self::_hopHostIDs($classname, [$row->get($hop)])
            );
        }
        if ('multicastsession' === $classname) {
            $hosts = array_merge(
                $hosts,
                self::_sessionHostIDs((int)$row->get('id'))
            );
        }
        return self::_positiveIds($hosts);
    }
    /**
     * The host of every task in a multicast session.
     *
     * A session stores no host. Its tasks are linked by taskMulticastSessionID
     * and by multicastSessionsAssoc rows, and both are read here. Read with
     * plain SQL by the session id, not through getIds(): that read applies
     * the caller's scope (and a plugin's API_SCOPE_WHERE), which could drop
     * another site's task and leave nothing to refuse, as _hopHostIDs()
     * explains. A session with no task host, or a read that fails, names
     * UNPROVABLE_HOST. The exception is a session of one of the acting user's
     * sites (#3535, MulticastSession::userSiteHosts()): its hosts in no site
     * are left out, and it may name nothing at all, so nothing refuses.
     *
     * @param int $sessionID the multicast session
     *
     * @return int[] host ids
     */
    private static function _sessionHostIDs($sessionID)
    {
        $res = self::$DB->query(
            'SELECT DISTINCT `taskHostID` AS `hid` FROM `tasks` '
            . 'WHERE `taskMulticastSessionID` = :ms OR `taskID` IN ('
            . 'SELECT `tID` FROM `multicastSessionsAssoc` WHERE `msID` = :ms2)',
            [],
            ['ms' => $sessionID, 'ms2' => $sessionID]
        );
        if (false !== $res->error) {
            return [self::UNPROVABLE_HOST];
        }
        $hosts = [];
        foreach ((array)$res->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get() as $row) {
            if ((int)($row['hid'] ?? 0) > 0) {
                $hosts[] = (int)$row['hid'];
            }
        }
        $own = MulticastSession::userSiteHosts((int)$sessionID, $hosts);
        if (null !== $own) {
            return $own;
        }
        return count($hosts) > 0 ? $hosts : [self::UNPROVABLE_HOST];
    }
    public static function cancel($class, $id)
    {
        try {
            $classname = strtolower($class);
            // The hosts the row reaches decide, as for delete() (#2708): a
            // row out of scope answers 404 with the class's not-found body.
            self::_assertReferencesInScope(
                'host',
                self::rowHostIDs($classname, [$id])
            );
            $class = self::_newEntity($class, $id);
            // The states a task can be canceled FROM. This is the same
            // allowlist every "is this task live" test in the tree uses --
            // Host::loadTask() and getActiveTaskCount() both ask for exactly
            // it -- so anything outside it is already finished: Complete,
            // Canceled, and Failed since schema 339.
            $states = self::fastmerge(
                (array)self::getQueuedStates(),
                (array)self::getProgressState()
            );
            $done = true;
            switch ($classname) {
                case 'group':
                    self::_requireFound($class);
                    // Read ids, filtered by state, rather than paging through
                    // listem(). Two separate faults lived in that call:
                    //
                    //  - It passed NO state filter, and every row that came
                    //    back was canceled regardless of state. The listing
                    //    is not state-scoped either: the same host filter
                    //    matches 29 rows for group 2 on the development
                    //    server, none of them active. How much of that a real
                    //    bodyless DELETE actually reached could not be
                    //    reproduced outside a browser session -- listem()
                    //    returns nothing at all to a CLI harness -- so treat
                    //    29 as the exposure, not as a measured outcome.
                    //  - listem() returns a PAGINATED envelope, so the work
                    //    was bounded by a page either way. (Iterating the
                    //    envelope rather than ->data once canceled nothing at
                    //    all -- that half was already fixed.)
                    //
                    // TaskManager::cancel() is the established bulk path and
                    // re-applies the same state filter itself.
                    //
                    // Only the members the user can reach (#2384). An empty
                    // hostID filter would match every active task, so no
                    // target means no ids.
                    $targets = $class->targetHostIDs();
                    $taskIDs = count($targets) > 0 ? self::getIds(
                        'task',
                        [
                            'hostID' => $targets,
                            'stateID' => $states
                        ]
                    ) : [];
                    if (count($taskIDs) < 1) {
                        self::_notCancellable(
                            _('No active tasks to cancel for this group')
                        );
                    }
                    $done = (new TaskManager())->cancel($taskIDs);
                    break;
                case 'host':
                    self::_requireFound($class);
                    // isValid(), not instanceof. Host::loadTask() sets this
                    // field to `new Task(null)` when the host has nothing
                    // running, and that IS `instanceof Task` -- so the old
                    // test was true unconditionally. Task::cancel() then opens
                    // with getHost()->get('snapinjob'), and getHost() on an
                    // empty task returns the empty STRING, so the call raised
                    // "Call to a member function get() on string": an Error,
                    // not an \Exception, so the catch below never saw it and
                    // an idle host answered a bodyless 500. Reproduced against
                    // a copy of the live database, host 154.
                    $Task = $class->get('task');
                    if (!($Task instanceof Task) || !$Task->isValid()) {
                        self::_notCancellable(
                            _('Host has no active task to cancel')
                        );
                    }
                    $done = $Task->cancel();
                    break;
                case 'scheduledtask':
                    // Has no stateID at all -- it carries isActive -- so it
                    // fell into the default arm below, failed the state test
                    // and returned 200 having done nothing. The endpoint has
                    // therefore never canceled a scheduled task. Its model
                    // cancel() is a destroy(), which is what the management
                    // page does too, and there is no state to be wrong about.
                    self::_requireFound($class);
                    $class->cancel();
                    break;
                case 'filedeletequeue':
                    // FileDeleteQueue is the one tasking class with no model
                    // cancel(); only the manager implements one. So a valid id
                    // reached $class->cancel() and raised an Error -- which is
                    // not an \Exception, so the catch below never saw it and
                    // the caller got a bodyless 500. The daemon does set these
                    // rows to the progress state (filedeleter.class.php), so
                    // that is reachable, not theoretical.
                    self::_requireFound($class);
                    if (!in_array($class->get('stateID'), $states)) {
                        self::_notCancellable(
                            _('Queued deletion is not active and cannot be canceled')
                        );
                    }
                    $class->getManager()->cancel([$class->get('id')]);
                    break;
                default:
                    // A cancel names one object, and one that does not load
                    // is a 404. This arm used to read an invalid object as
                    // "no id given" and cancel every active row matching the
                    // body, so DELETE /task/999999/cancel canceled every
                    // active task (GH-1949).
                    self::_requireFound($class);
                    // Falling out of this test used to be silent: the
                    // method returned normally and the router answered 200
                    // "canceled" with the state untouched. That is how a
                    // Failed task came back from the API reporting success
                    // and stayed Failed.
                    if (!in_array($class->get('stateID'), $states)) {
                        $stateName = (new TaskState($class->get('stateID')))->get('name');
                        self::_notCancellable(
                            sprintf(
                                '%s: %s',
                                _('Task is not active and cannot be canceled'),
                                ($stateName ?: $class->get('stateID'))
                            )
                        );
                    }
                    $done = $class->cancel();
            }
            // Only false is a failure: the cancel() of a plugin's class can
            // return nothing.
            if (false === $done) {
                throw new \Exception(
                    _('The cancel did not finish. Try again.'),
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
        } catch (\Exception $e) {
            // A 404 from the scope check answers the class's own not-found
            // body.
            self::_sendCaughtFor($e, $classname);
        }
    }
    /**
     * Refuses a cancel the named resource is not in a state to accept.
     *
     * The body is a JSON object keyed on `error`, like every other non-2xx
     * this class emits since the bare reason strings were retired.
     *
     * It used to be `{"msg": ...}`, chosen to match the shape the 200
     * already used on the reasoning that $.notifyFromAPI() reads it either
     * way. It does read it -- and then types it as a SUCCESS: `if (res.msg)
     * { type = 'success'; }`. So a 409 explaining that a task had already
     * finished drew a GREEN toast, and a caller who asked to cancel nothing
     * was told it worked. That is the failure this route exists to prevent,
     * reintroduced one layer further out, and it is the same shape as the
     * signed-out-save bug in GH-1370.
     *
     * `error` is what colors it red. Nothing else reads these two keys
     * differently, so this is a display fix, not a contract change -- but it
     * IS visible: the cancel route's refusal toast changes color.
     *
     * @param string $msg Why the resource cannot be canceled.
     *
     * @return void
     */
    private static function _notCancellable($msg)
    {
        self::sendResponse(
            HTTPResponseCodes::HTTP_CONFLICT,
            json_encode(['error' => $msg])
        );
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
            $vars = self::_requestBody();
            $classVars = self::_classVars($class);
            $find = [];
            $classname = $class;
            $class = self::_newEntity($class);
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
            self::_assertNoSensitiveFilter($find, $classname);

            // Request-supplied, so the caller-facing '*'/'+' wildcards apply
            // here (they used to be expanded down in _buildSql, which also
            // caught internally-built filters -- see expandSearchWildcards).
            return self::expandSearchWildcards($find);
        } catch (\Exception $e) {
            self::_sendCaught($e);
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
            self::listem($class, $find);
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
    }
    /**
     * Deletes an element.
     *
     * @param string $class The class to work with.
     * @param int    $id    The id of class to remove.
     *
     * @return object|null whatever deletemass() gave back; it is this
     *                     method's own return statement, not a side effect
     */
    public static function delete($class, $id)
    {
        $lock = null;
        try {
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            $vars = self::_requestBody();
            $whereItems = ['id' => $id];
            // If-Match: hold the object lock from before the existence test
            // until the delete is done (see ETag). deletemass() ends the
            // request, so the lock is freed with the connection.
            $ifMatch = self::_ifMatch();
            if ('' !== $ifMatch) {
                $lock = ETag::lock($classVars['databaseTable'], $id);
            }
            $count = self::getCount($classname, $whereItems);
            if (!$count) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound($classname)
                );
            }
            if ('' !== $ifMatch) {
                self::_requirePrecondition(
                    self::_newEntity($class, $id),
                    $classname,
                    $ifMatch
                );
            }
            // A delete is a change: the row's stored host or group (#2708).
            // Here and not in deletemass(), which in-process callers reach.
            self::_assertDeleteRowInScope(
                $classname,
                $classVars,
                self::_newEntity($class, $id)
            );
            // The bundle lock on a bundle item or grant row (#2707). Not the
            // same check as the one above: that one hides another site's
            // stored host or group; this one refuses a change to a bundle a
            // grantor outside the caller's sites holds. Also not in
            // deletemass(), for the same reason.
            if (in_array(
                $classname,
                ['bundleitem', 'groupbundleassociation', 'bundleassociation'],
                true
            )) {
                self::_assertBundleDeleteInScope($classname, $whereItems, 'AND');
            }
            self::assertNoneProtected($classname, $whereItems);
            // Funnel REST single-delete through the shared cascade authority so it
            // runs the same removeItems map and fires DELETEMASS_API for plugins,
            // instead of a bare row delete that orphaned every association.
            return self::deletemass($class, $whereItems);
        } catch (\Exception $e) {
            // A 404 answers the class's own not-found body, so a row the
            // caller cannot see reads the same as a row that is missing.
            self::_sendCaughtFor($e, $classname);
        } finally {
            ETag::unlock($lock);
        }
        // See deletemass(): only reachable if _sendCaught() stops throwing.
        return null;
    }
    /**
     * Sets an error message.
     *
     * @param string   $message The error message to pass.
     * @param bool|int $code    Send custom error code.
     * @param array    $extra   More body members, such as the problem `code`
     *                          and `errors` (ADR 0049). Merged after `error`.
     *
     * @return void
     */
    public static function setErrorMessage($message, $code = false, $extra = [])
    {
        self::$data = ['error' => $message] + (array)$extra;
        self::printer(self::$data, $code);
        exit;
    }
    /**
     * Emits an RFC 5988 Link header from a paginated list envelope so clients
     * that prefer headers over the body can walk pages. No-op unless the
     * payload carries the pagination *Url fields paginate() adds.
     *
     * @param mixed $data The response payload.
     *
     * @return void
     */
    public static function emitLinkHeader($data)
    {
        if (!is_array($data) || headers_sent()) {
            return;
        }
        $rels = [
            'first' => $data['firstUrl'] ?? null,
            'prev' => $data['prevUrl'] ?? null,
            'next' => $data['nextUrl'] ?? null,
            'last' => $data['lastUrl'] ?? null,
        ];
        $parts = [];
        foreach ($rels as $rel => $url) {
            if ($url) {
                $parts[] = sprintf('<%s>; rel="%s"', $url, $rel);
            }
        }
        if (count($parts) > 0) {
            // Appended, not replaced: Deprecation::signal() may already have
            // sent a Link of its own (rel="deprecation"), and it appends too,
            // so the two coexist whichever runs first.
            header('Link: ' . implode(', ', $parts), false);
        }
    }
    /**
     * Gets json data
     *
     * @return string
     */
    public static function getData()
    {
        $message = json_encode(
            self::$data,
            JSON_UNESCAPED_UNICODE
        );
        self::$data = '';
        return $message;
    }
    /**
     * Generates a default means to print data to screen.
     *
     * @param mixed    $data The data to print.
     * @param bool|int $code Send custom error code.
     *
     * @return void
     */
    public static function printer($data, $code = false)
    {
        // Masking happens HERE and must not move into indiv()/getData(). The
        // web tier reads through getData() and depends on it staying unmasked:
        // FOGConfigurationPage::settingsPost() compares $Setting->value against
        // the posted value to decide whether to write, so an absent 'value'
        // would leave $val empty, defeat the short-circuit and fall through to
        // writing. See fogconfigurationpage.page.php.
        $data = self::stripSensitivePayload($data);
        // ?fields=, after the strip so it can only remove, never add back.
        $data = self::_trimFields($data, $code);
        self::emitLinkHeader($data);
        // /api/v1 only: the data-layer shapes of ADR 0050 section 9. After
        // the Link header, which is built from the unversioned list keys.
        $data = self::_v1Shape($data, $code);
        $message = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE
        );
        if (false !== $code) {
            self::sendResponse(
                $code,
                $message
            );
        }
        self::sendResponse(
            HTTPResponseCodes::HTTP_SUCCESS,
            $message
        );
    }
    /**
     * Removes sensitive columns from a list payload on its way out of the API.
     *
     * Stripping used to happen only inside listem()'s ?expand branch, so a
     * PLAIN list -- overwhelmingly the common call -- returned the raw grid row
     * untouched and handed ldap.bindPwd (and host.productKey wherever one is
     * set) to any API caller. Whether a row was decorated with ?expand has
     * nothing to do with whether it may carry a secret, so the guard has to be
     * unconditional or it is not a guard.
     *
     * It belongs HERE, in the single emitter every API route returns through,
     * and deliberately not in listem(). listem() is shared with the web tier:
     * the LDAP login path calls Route::listem('ldap') and needs bindPwd to
     * bind at all, and the Product Keys report calls Route::listem('host') and
     * needs productKey to have anything to report. Both read the result with
     * getData() and never reach printer(), so stripping at the emitter closes
     * the API surface without breaking the internal callers that legitimately
     * want the value. Stripping inside listem() would have broken LDAP
     * authentication outright.
     *
     * Only list-shaped payloads are touched -- those carrying both the '_lang'
     * classname stamp and a 'data' array. A single-entity GET is a flat object
     * with neither, so it loses only the $sensitiveAlwaysFields tier. Every
     * secret is in that tier, so a single GET carries none of them.
     *
     * @param mixed $data The payload about to be encoded.
     *
     * @return mixed
     */
    public static function stripSensitivePayload($data)
    {
        if (!is_array($data)) {
            return $data;
        }
        // is_scalar, because '_lang' is not always the classname stamp this
        // was written for. unisearch() builds it as an ARRAY -- a heading per
        // entity plus 'AllResults' -- so the cast produced the literal string
        // "Array", a PHP "Array to string conversion" warning on every
        // universal search, and a classname of "array" that matches nothing
        // in the sensitive map. Stripping therefore did nothing at all on
        // that path while appearing to run.
        //
        // Falling through to $emitClassname is right for it: a multi-entity
        // payload has no single classname, and guessing one would strip the
        // wrong entity's fields. What keeps that safe is upstream -- the
        // unisearch query selects exactly two columns and each row is rebuilt
        // as ['id' => ..., 'name' => ...], so no secret can reach here. If
        // that ever selects more, this needs a per-entity pass, not a cast.
        $classname = isset($data['_lang']) && is_scalar($data['_lang'])
            ? strtolower((string)$data['_lang'])
            : self::$emitClassname;
        if ('' === $classname) {
            return $data;
        }
        if (isset($data['data']) && is_array($data['data'])) {
            // List payload: both tiers, every row, and every entity nested
            // inside a row.
            foreach ($data['data'] as $i => $row) {
                $data['data'][$i] = self::stripEntity($classname, $row, false);
            }
            return $data;
        }
        // Single-entity payload: tier 2 at the top level. Its nested
        // entities lose both tiers -- see stripEntity().
        return self::stripEntity($classname, $data, true);
    }
    /**
     * Strips one serialized entity, then everything nested inside it.
     *
     * The nesting comes from self::$nestedClasses, which embed() and
     * expandRelations() fill in as they build the payload, so this knows what
     * class each nested object is without a hand-kept table to fall out of
     * date. Both the one-object and the many-objects shapes are handled: an
     * expanded to-many relation is a list of entities under a single key.
     *
     * $alwaysOnly is TRUE only for the payload's top-level object on a direct
     * single-entity GET, and never propagates into the nesting. Tier 1 is
     * list-only state, not secrets, so it survives on the record a caller
     * asked for -- but a host nested inside a task is not that request, and
     * GET /task/{id} was handing out the host's client token and the storage
     * node's FTP password because nothing walked into it.
     *
     * Depth is capped rather than tracked by identity. The recursion follows
     * the DATA, which is finite and already built, so it terminates on its
     * own; the cap is there so a future embed that does contain a cycle
     * degrades into an unstripped inner object rather than an exhausted
     * stack, and it sits well above the three levels anything reaches today
     * (task -> host -> inventory).
     *
     * @param string $classname  The class this data is.
     * @param mixed  $data       The serialized entity.
     * @param bool   $alwaysOnly Tier 2 only, for the top-level single GET.
     * @param int    $depth      Recursion guard.
     *
     * @return mixed
     */
    protected static function stripEntity(
        $classname,
        $data,
        $alwaysOnly = false,
        $depth = 0
    ) {
        return self::_walkNested(
            $classname,
            $data,
            static function ($class, $entity, $top) use ($alwaysOnly) {
                // Tier 2 only for the top-level object, never nested.
                return self::stripSensitive($class, $entity, $top && $alwaysOnly);
            },
            $depth
        );
    }
    /**
     * Applies one per-entity step to an entity and to the entities nested in
     * it, as $nestedClasses records them.
     *
     * The one walk behind stripEntity() and _v1Entity(): the registry lookup,
     * the list test and the depth cap live here only.
     *
     * @param string   $classname The class this data is.
     * @param mixed    $data      The serialized entity.
     * @param callable $each      (class, entity, isTop) => the entity.
     * @param int      $depth     Recursion guard.
     *
     * @return mixed
     */
    private static function _walkNested($classname, $data, $each, $depth = 0)
    {
        if (!is_array($data) || $depth > self::STRIP_MAX_DEPTH) {
            return $data;
        }
        $data = $each($classname, $data, 0 === $depth);
        $nested = (array)(self::$nestedClasses[strtolower((string)$classname)]
            ?? self::$nestedClasses[$classname]
            ?? []);
        foreach ($nested as $key => $child) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                continue;
            }
            $value = $data[$key];
            // A to-many relation is a list of entities; a to-one is the
            // entity itself. An entity is an associative array, so a list
            // is the case where the keys are 0..n-1.
            $isList = $value === []
                || array_keys($value) === range(0, count($value) - 1);
            if ($isList) {
                foreach ($value as $j => $item) {
                    $value[$j] = self::_walkNested(
                        $child,
                        $item,
                        $each,
                        $depth + 1
                    );
                }
                $data[$key] = $value;
                continue;
            }
            $data[$key] = self::_walkNested($child, $value, $each, $depth + 1);
        }
        return $data;
    }
    /**
     * Serializes one embedded entity and records what class it is.
     *
     * Every nested object in a payload goes through here. The recording is
     * the point: stripSensitivePayload() strips secrets at the emitter, and
     * to do that on a NESTED object it has to know that class. getter() is
     * the only code that knows -- so it says so here, once, beside the
     * embed itself, and the emitter reads it back out of $nestedClasses.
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
     * @param string $parentClass Class of the entity being built.
     * @param string $key         Key the child is stored under.
     * @param mixed  $obj         The related object, possibly not one.
     * @param bool   $useGetter   Shape the child with getter() rather than
     *                            its plain get(); matches what each call
     *                            site did before.
     *
     * @return array The serialized child.
     */
    protected static function embed($parentClass, $key, $obj, $useGetter = false)
    {
        if (!is_object($obj) || !$obj instanceof FOGController) {
            return [];
        }
        $child = strtolower(FOGCore::shortName($obj));
        self::$nestedClasses[$parentClass][$key] = $child;
        if (!$useGetter) {
            return (array) $obj->get();
        }
        $data = self::getter($child, $obj);
        return is_array($data) ? $data : [];
    }
    /**
     * This is a commonizing element so list/search/getinfo
     * will operate in the same fashion.
     *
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
    public static function getter($classname, $class)
    {
        self::$getterDepth++;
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
                            $classname,
                            'hostalo',
                            $class->get('hostalo')
                        ),
                        'inventory' => self::embed(
                            $classname,
                            'inventory',
                            $class->get('inventory'),
                            true
                        ),
                        'image' => self::embed(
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
                case 'image':
                    $serialExtras = [
                        'os' => self::embed(
                            $classname,
                            'os',
                            $class->get('os')
                        ),
                        'imagepartitiontype' => self::embed(
                            $classname,
                            'imagepartitiontype',
                            $class->get('imagepartitiontype')
                        ),
                        'imagetype' => self::embed(
                            $classname,
                            'imagetype',
                            $class->get('imagetype')
                        ),
                        'imagetypename' => $class->getImageType()->get('name'),
                        'imageparttypename' => $class->getImagePartitionType()->get(
                            'name'
                        ),
                        'arch' => self::embed(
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
                    if (self::wantsExpand('images')) {
                        $extra['images'] = $class->get('images');
                    }
                    if (self::wantsExpand('snapinfiles')) {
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
                    $serialExtras = [
                        'image' => self::embed(
                            $classname,
                            'image',
                            $class->get('image')
                        ),
                        'host' => self::embed(
                            $classname,
                            'host',
                            $class->get('host'),
                            true
                        ),
                        'type' => self::embed(
                            $classname,
                            'type',
                            $class->get('type')
                        ),
                        'state' => self::embed(
                            $classname,
                            'state',
                            $class->get('state')
                        ),
                        'storagenode' => self::embed(
                            $classname,
                            'storagenode',
                            $class->get('storagenode')
                        ),
                        'storagegroup' => self::embed(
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
                            $classname,
                            'snapin',
                            $snapin
                        ),
                        'snapinjob' => self::embed(
                            $classname,
                            'snapinjob',
                            $sj,
                            true
                        ),
                        'host' => self::embed(
                            $classname,
                            'host',
                            $host,
                            true
                        ),
                        'state' => self::embed(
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
                            $classname,
                            'host',
                            $class->get('host'),
                            true
                        ),
                        'state' => self::embed(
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
                            $classname,
                            $stKey,
                            $stObj,
                            true
                        ),
                        'tasktype' => self::embed(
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
        } catch (\Exception $e) {
            self::_sendCaught($e);
            // Reached only when sendResponse() does not end the request --
            // an internal caller running under _rethrowDepth. Explicit,
            // because falling off the end here is the same silent null the
            // type guard above used to produce.
            return null;
        } finally {
            self::$getterDepth--;
        }
    }
    /**
     * Parses the ?expand=a,b,c[,all] query parameter into the static
     * expansion state used by expandRelations()/enrichPluginItems().
     *
     * Called once at the entry of indiv()/listem(). Resets any prior state
     * so a single PHP request that serves multiple entities stays clean.
     *
     * @return void
     */
    public static function parseExpand()
    {
        self::$expand = [];
        self::$expandAll = false;
        self::$expandDepth = 0;
        $raw = self::queryParam('expand');
        if ($raw === null || $raw === false || $raw === '') {
            return;
        }
        $tokens = array_filter(
            array_map('trim', explode(',', strtolower((string)$raw)))
        );
        if (in_array('all', $tokens, true)) {
            self::$expandAll = true;
        }
        self::$expand = array_values($tokens);
    }
    /**
     * Reads a query-string parameter for the API.
     *
     * FOG's API is served through an nginx/apache internal rewrite to
     * api/index.php that does not propagate the request's query string into
     * QUERY_STRING/$_GET (the API otherwise takes every input from the request
     * body). The original request line still carries the query string, so fall
     * back to parsing REQUEST_URI when $_GET has not been populated.
     *
     * Apache's rewrite carries QSA and never had the problem; nginx's
     * try_files fallback did, and the installer now appends $is_args$args to
     * fix it at the source. This stays because a server that has not re-run
     * the installer keeps its old vhost, and because a handler cannot tell
     * which of the two it is running under.
     *
     * Public, not protected, because plugins register handlers on this same
     * router and hit the same problem the moment they read a query parameter
     * -- the OIDC plugin's ?provider= is how this was found. A plugin calling
     * filter_input(INPUT_GET, ...) on a routed path silently sees nothing, so
     * the working answer has to be reachable rather than re-invented.
     *
     * @param string $key The parameter name to read.
     *
     * @return string|null The raw value, or null when absent.
     */
    public static function queryParam($key)
    {
        $val = filter_input(INPUT_GET, $key);
        if ($val !== null && $val !== false) {
            return $val;
        }
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        if ($qs === '') {
            $uri = $_SERVER['REQUEST_URI'] ?? '';
            $pos = strpos($uri, '?');
            if ($pos !== false) {
                $qs = substr($uri, $pos + 1);
            }
        }
        if ($qs === '') {
            return null;
        }
        parse_str($qs, $parsed);
        return isset($parsed[$key]) ? (string)$parsed[$key] : null;
    }
    /**
     * True when the client asked for any relation expansion.
     *
     * @return bool
     */
    public static function expandRequested()
    {
        return self::$expandAll || !empty(self::$expand);
    }
    /**
     * True when a specific relation token was requested (or ?expand=all).
     *
     * @param string $token The relation token to test.
     *
     * @return bool
     */
    public static function wantsExpand($token)
    {
        return self::$expandAll || in_array($token, self::$expand, true);
    }
    /**
     * Both secret-field tiers, with what plugins declare folded in.
     *
     * A plugin's own table can hold a credential just as core's can -- an
     * API token, a webhook URL, a bind password -- and before this hook the
     * only way to keep one out of REST output was to hand-write it into the
     * core arrays above, which is exactly what the LDAP plugin's bindPwd
     * needed and no third-party plugin could ever do. Listeners append to
     * either tier by class name, e.g.
     *
     *   $arguments['always']['ldap'][] = 'bindPwd';
     *
     * A third bucket, 'exempt', carries the opposite declaration: a friendly
     * key that matches Redaction::CREDENTIAL_PATTERN and is NOT a credential.
     * Without it a plugin could only ever say "this is a secret", so a name
     * like capone's 'key' -- a DMI string to match an image on, submitted in
     * the clear by the unauthenticated capone endpoint -- had nowhere to be
     * classified. Core's own answers live in Redaction::$patternExempt and
     * seed this bucket; a plugin appends to it the same way:
     *
     *   $arguments['exempt']['capone'][] = 'key';
     *
     * It rides this event rather than one of its own because it is read by
     * the same call, and because a second event would fire every listener
     * twice for one question.
     *
     * Memoized per request: the tiers are read on every serialized object,
     * so firing the event each time would put a hook pass in the middle of
     * every list payload's inner loop.
     *
     * @return array ['fields' => tier-1, 'always' => tier-2, 'exempt' => map]
     */
    public static function sensitiveFieldMap()
    {
        $listeners = self::$HookManager->listenerCount('API_SENSITIVE_FIELDS');
        if (null !== self::$_sensitiveMap
            && $listeners === self::$_sensitiveMapListeners
        ) {
            return self::$_sensitiveMap;
        }
        self::$_sensitiveMapListeners = $listeners;
        $fields = self::$sensitiveFields;
        $always = self::$sensitiveAlwaysFields;
        $exempt = Redaction::$patternExempt;
        // Memoized with the CORE tiers BEFORE the event fires, and again with
        // the plugin-augmented ones after. The pre-set is what makes this
        // re-entrant, and it has to be: HookManager::processEvent() populates
        // its $knownEvents list by calling Route::getIds('hookevent'), so
        // firing ANY event can re-enter Route -- and any Route path that
        // consults this map then arrives here with $_sensitiveMap still null
        // and fires the event again, forever. That is not hypothetical; it is
        // an OOM in ~40 frames, and today only the accident that ids() never
        // asked for the map keeps the cycle finite:
        //
        //   sensitiveFieldMap -> processEvent -> getIds -> ids
        //     -> unfilterableFields -> sensitiveFieldMap -> ...
        //
        // A re-entrant caller sees the core tiers, never a smaller set, so it
        // can only ever miss a PLUGIN-declared field for the duration of that
        // one nested call -- and the only re-entrant caller is the hookevent
        // name lookup, whose class declares no secrets at all. Losing a
        // plugin field for that is the safe side of the trade; the unsafe
        // side is the process dying.
        //
        // Same shape, same fix, in serverOwnedFields() below.
        self::$_sensitiveMap = [
            'fields' => (array)$fields,
            'always' => (array)$always,
            'exempt' => (array)$exempt
        ];
        self::$HookManager->processEvent(
            'API_SENSITIVE_FIELDS',
            [
                'fields' => &$fields,
                'always' => &$always,
                'exempt' => &$exempt
            ]
        );
        return self::$_sensitiveMap = [
            'fields' => (array)$fields,
            'always' => (array)$always,
            'exempt' => (array)$exempt
        ];
    }
    /**
     * The fields of a class that only the server may write.
     *
     * @param string $class The class name (any case).
     *
     * @return array friendly keys
     */
    public static function serverOwnedFields($class)
    {
        $listeners = self::$HookManager->listenerCount('API_SERVER_OWNED_FIELDS');
        if (null === self::$_serverOwnedMap
            || $listeners !== self::$_serverOwnedMapListeners
        ) {
            self::$_serverOwnedMapListeners = $listeners;
            $fields = self::$serverOwnedFields;
            // Pre-set before the event, then again after -- see the long note
            // in sensitiveFieldMap(). Not currently reachable re-entrantly
            // (no path from processEvent() consults this map), but it is the
            // same construction one call site away from the same OOM.
            self::$_serverOwnedMap = (array)$fields;
            self::$HookManager->processEvent(
                'API_SERVER_OWNED_FIELDS',
                ['fields' => &$fields]
            );
            self::$_serverOwnedMap = (array)$fields;
        }
        $classname = strtolower((string)$class);
        return isset(self::$_serverOwnedMap[$classname])
            ? (array)self::$_serverOwnedMap[$classname]
            : [];
    }
    /**
     * Refuses a write to a server-maintained field.
     *
     * Answers 400 rather than dropping the field, so a caller that meant
     * to set it learns that it did not happen -- silently ignoring a
     * requested write is how a client ends up believing state it never
     * achieved.
     *
     * But it refuses only an actual CHANGE. Reading an object and PUTting
     * the whole thing back is ordinary REST, a single-entity GET returns
     * these fields, and a body that carries a value identical to the
     * stored one is asking for nothing. Rejecting that would break every
     * round-tripping client to close a hole none of them are in.
     *
     * @param object $class The loaded object, or null on create.
     * @param string $key   The friendly key being written.
     * @param mixed  $value The value the body supplied.
     * @param array  $classVars The class's reflected variables (edit only).
     *
     * @return void
     */
    private static function _refuseServerOwned($class, $key, $value, $classVars = null)
    {
        if (null !== $class) {
            $stored = $class->get($key);
            // v1: a datetime is judged by instant. The body value was
            // converted to the storage form; the stored value is shaped the
            // way a GET showed it, so a GET then PUT round trip is unchanged
            // even for a value written in the prior zone before the epoch.
            if (Problem::$strict && null !== $classVars) {
                $definition = self::columnType(
                    (string)($classVars['databaseTable'] ?? ''),
                    (string)($classVars['databaseFields'][$key] ?? '')
                );
                $kind = V1Shape::kind($definition);
                if (V1Shape::DATETIME === $kind || V1Shape::TIMESTAMP === $kind) {
                    if (null === $value
                        || V1Shape::sameInstant(
                            $value,
                            $stored,
                            $definition,
                            self::_v1Context()
                        )
                    ) {
                        return;
                    }
                    $message = sprintf(
                        _('%s is maintained by the server and cannot be set'),
                        $key
                    );
                    self::setErrorMessage(
                        $message,
                        HTTPResponseCodes::HTTP_BAD_REQUEST,
                        self::_fieldProblem((string)$key, 'validation.invalid', $message)
                    );
                }
            }
            // Scalars only: a non-scalar can never equal a column value,
            // and casting an array to string is a fatal.
            if (is_scalar($value) || null === $value) {
                if ((string)$value === (string)$stored) {
                    return;
                }
            }
        } elseif (null === $value
            || (is_scalar($value) && '' === trim((string)$value))
        ) {
            // On create there is nothing to compare against, so the test
            // is "did you ask for a value". An empty one is what the
            // server was going to store anyway.
            return;
        }
        $message = sprintf(
            _('%s is maintained by the server and cannot be set'),
            $key
        );
        self::setErrorMessage(
            $message,
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            self::_fieldProblem((string)$key, 'validation.invalid', $message)
        );
    }
    /**
     * Removes decrypted secrets from a related/list object so they are only
     * ever exposed on a direct single-entity GET.
     *
     * @param string $classname The class the data belongs to.
     * @param mixed  $data      The serialized object (assoc array).
     *
     * @return mixed
     */
    public static function stripSensitive($classname, $data, $alwaysOnly = false)
    {
        if (!is_array($data)) {
            return $data;
        }
        $map = self::sensitiveFieldMap();
        $fields = (array)($map['always'][$classname] ?? []);
        if (!$alwaysOnly) {
            $fields = array_merge(
                $fields,
                (array)($map['fields'][$classname] ?? [])
            );
        }
        foreach ($fields as $field) {
            unset($data[$field]);
        }
        if ('setting' === $classname) {
            $data = self::maskSensitiveSetting($data);
        }
        return $data;
    }
    /**
     * Blanks the value of a globalSettings row that holds a credential.
     *
     * Unlike every other class the sensitive part of a setting is not a
     * column but the value of a particular key, so this keys off the row's
     * name. The name/description/category stay, so the setting is still
     * visible -- only its value goes.
     *
     * @param mixed $data A serialized setting row.
     *
     * @return mixed
     */
    public static function maskSensitiveSetting($data)
    {
        if (!is_array($data) || !isset($data['name'])) {
            return $data;
        }
        if (self::isSensitiveSetting((string)$data['name'])) {
            unset($data['value']);
        }
        return $data;
    }
    /**
     * Whether a globalSettings key holds a credential.
     *
     * @param string $key The settingKey to test.
     *
     * @return bool
     */
    public static function isSensitiveSetting($key)
    {
        if (in_array($key, self::$sensitiveSettingsExempt, true)) {
            return false;
        }
        // Case-insensitive, like the pattern below.
        if (in_array(
            strtoupper($key),
            array_map('strtoupper', self::$sensitiveSettings),
            true
        )) {
            return true;
        }
        if (1 === preg_match(self::SENSITIVE_SETTING_PATTERN, $key)) {
            return true;
        }
        // The settings cache's own rule (pass, minus valid/min; privkey,
        // private_key, apikey, etag_key). Union, fail closed: a key either
        // rule calls a credential is one here.
        return self::_isSensitiveSettingKey($key);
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
     * nested object's, via the class this records in $nestedClasses.
     *
     * @param string $classname The entity classname.
     * @param object $class      The loaded entity object.
     * @param array  $data       The serialized entity data.
     *
     * @return array
     */
    public static function expandRelations($classname, $class, $data)
    {
        if (!is_array($data) || !self::expandRequested()) {
            return $data;
        }
        if (self::$expandDepth >= self::EXPAND_MAX_DEPTH) {
            return $data;
        }
        $map = self::relationMap($classname);
        if (empty($map)) {
            return $data;
        }
        self::$expandDepth++;
        foreach ($map as $token => $rel) {
            if (!self::wantsExpand($token)) {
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
                        self::_narrowRelatedIDs($rel['class'], [$id]),
                        true
                    )
                ) {
                    $g = self::getter($rel['class'], $obj);
                    if (is_array($g)) {
                        // Registered, not stripped. Same rule as embed():
                        // the emitter removes secrets, and it can only do
                        // that on a related object if it knows the class.
                        self::$nestedClasses[$classname][$token]
                            = $rel['class'];
                        $data[$token] = $g;
                    }
                }
                continue;
            }
            // Before the count and the cap, so `<token>_total` does not
            // tell how many were left out (#2725).
            $ids = self::_narrowRelatedIDs(
                $rel['class'],
                self::positiveIntIds((array)$class->get($rel['field']))
            );
            $total = count($ids);
            $truncated = false;
            if ($total > self::EXPAND_MAX_ITEMS) {
                $ids = array_slice($ids, 0, self::EXPAND_MAX_ITEMS);
                $truncated = true;
            }
            $items = [];
            // As above: the whole collection in one query rather than one per
            // member. This is the inner half of the cost -- a host expanded
            // with its macs, snapins and modules resolves every one of them
            // here.
            self::primeRel($rel['class'], $ids);
            foreach ($ids as $rid) {
                $robj = self::rel($rel['class'], $rid);
                if (!$robj->isValid()) {
                    continue;
                }
                $g = self::getter($rel['class'], $robj);
                if (is_array($g)) {
                    self::$nestedClasses[$classname][$token] = $rel['class'];
                    $items[] = $g;
                }
            }
            $data[$token] = $items;
            $data[$token . '_total'] = $total;
            $data[$token . '_truncated'] = $truncated;
        }
        self::$expandDepth--;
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
     * Returns the current bandwidth.
     *
     * @param string $dev The device to get bandwidth from.
     *
     * @return mixed
     */
    public static function bandwidth($dev)
    {
        // Only a name /sys/class/net lists as an interface. The old pattern
        // check let '.' and '..' through (#2685), and any unknown name read
        // files that do not exist. status/bandwidth.php allow-lists the same
        // way.
        $interfaces = array_diff(
            (array)@scandir(self::$_sysClassNet),
            ['.', '..']
        );
        if (!in_array((string)$dev, $interfaces, true)) {
            echo json_encode(
                [
                    'dev' => _('Unknown'),
                    'rx' => 0,
                    'tx' => 0
                ]
            );
            exit;
        }
        $stats = self::$_sysClassNet . "/$dev/statistics";
        $txlast = (int)@file_get_contents("$stats/tx_bytes");
        $rxlast = (int)@file_get_contents("$stats/rx_bytes");
        usleep(200000);
        $txcurr = (int)@file_get_contents("$stats/tx_bytes");
        $rxcurr = (int)@file_get_contents("$stats/rx_bytes");
        $tx = round(ceil(($txcurr - $txlast)) / 1024 * 8 / 200, 2);
        $rx = round(ceil(($rxcurr - $rxlast)) / 1024 * 8 / 200, 2);
        echo json_encode(
            [
                'dev' => $dev,
                'rx' => $rx,
                'tx' => $tx
            ]
        );
        exit;
    }
    /**
     * Returns only the ids of the class.
     *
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
     * @return void
     */
    public static function ids(
        $class,
        $whereItems = [],
        $getField = 'id',
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // First, before any nested read of the same class (#2719).
        $ownerScope = self::_takeOwnerScopeRead($class);
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            $data = [];
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            // An internal getIds() call gets exactly the filter and column it
            // asked for. Only the /ids route reads them from the body. GH-2203.
            $fromRequest = 0 === self::$_internalReadDepth;
            $vars = $fromRequest ? self::_requestBody() : null;

            if (empty($orderby)) {
                $orderby = 'name';
            }

            $whereItems = self::handleWhereItems($whereItems, $class);
            self::_refuseOperators($whereItems);
            if ($fromRequest
                && false !== $whereItems
                && count($whereItems ?: []) < 1
            ) {
                $whereItems = self::getsearchbody($classname);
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
            // sendResponse() exits, and a daemon that exits is a restart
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
                    self::$data = ['data' => []];
                    return;
                }
                self::sendResponse(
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
            // which passes it in a variable. sendResponse() exits, so
            // answering unconditionally would turn a bad field into a dead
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
            // below is: sendResponse() exits, and a daemon that exits is a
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
                self::unfilterableFields($classname)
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
                    self::$data = ['data' => []];
                    return;
                }
                self::sendResponse(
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
                    self::sendResponse(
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
            $sql = 'SELECT `'
                . implode('`,`', array_unique($selectCols))
                . '` FROM `'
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
            $sqlResult = self::_buildSql(
                $sql,
                $classVars,
                $whereItems,
                false,
                $operator,
                $orderby,
                self::_andWhere(
                    self::_requestScopeWhere(
                        $classname,
                        '`' . $classVars['databaseFields']['id'] . '`'
                    ),
                    // Not for getIds() (#2719, #3414). Qualified, so a hop
                    // subquery cannot bind the column to its own table.
                    self::_ownerScopeOn($ownerScope)
                        ? self::_ownerScopeWhere(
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
                    && self::isSensitiveSetting(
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
            self::$data = ['data' => $data];
            // /api/v1 types each scalar by the column it came from
            // (scorecard row 13). The LAST statement, so it runs only after
            // the setting-value drop and both refusals above, and only for
            // the dispatched route: getIds() runs inside another read. A
            // two-column call answers rows, not scalars, and is internal.
            if ($ownerScope && !is_array($getField)) {
                self::_armV1(
                    'ids',
                    $classname,
                    ['value' => $realFields[$getField] ?? ''],
                    $classVars['databaseTable']
                );
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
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
     * The cache lives only for the current listem() call -- see $relCache.
     *
     * @param string $class The class to resolve.
     * @param mixed  $id    The id to resolve it by.
     *
     * @return object
     */
    protected static function rel($class, $id)
    {
        $key = strtolower($class) . ':' . $id;
        if (!array_key_exists($key, self::$relCache)) {
            self::$relCache[$key] = self::getClass($class, $id);
        }
        return self::$relCache[$key];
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
     * @param string $class The class to resolve.
     * @param array  $ids   The ids appearing in the column.
     *
     * @return void
     */
    protected static function primeRel($class, $ids)
    {
        $missing = [];
        foreach ((array) $ids as $id) {
            if (null === $id || '' === $id || (int) $id < 1) {
                continue;
            }
            $key = strtolower($class) . ':' . $id;
            if (array_key_exists($key, self::$relCache)) {
                continue;
            }
            $missing[$key] = $id;
        }
        if (count($missing ?: []) < 1) {
            return;
        }
        $objects = self::getClass($class)->loadMany(array_values($missing));
        foreach ($missing as $key => $id) {
            self::$relCache[$key] = isset($objects[$id]) ?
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
     * @param array  $hostIDs    The page's host ids, unsanitized.
     * @param string $scopeWhere The caller's group boundary as SQL, or ''.
     *
     * @return void
     */
    private static function _primeHostGroups($hostIDs, $scopeWhere = '')
    {
        self::$hostGroupCache = [];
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
                self::$hostGroupCache[$hostID][] = [
                    'id' => $groupID,
                    'name' => (string) $row['groupName']
                ];
            }
        }
    }
    /**
     * The primed memberships for one grid row.
     *
     * @param array $row The raw database row.
     *
     * @return array list of ['id' => int, 'name' => string]
     */
    private static function _hostGroups($row)
    {
        $hostID = isset($row['hostID']) ? (int) $row['hostID'] : 0;

        return $hostID > 0 && isset(self::$hostGroupCache[$hostID])
            ? self::$hostGroupCache[$hostID]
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
     * @param array $groupIDs The page's group ids, unsanitized.
     *
     * @return void
     */
    private static function _primeGroupGrants($groupIDs)
    {
        self::$groupGrantCache = [];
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
                self::$groupGrantCache[$gid][] = sprintf(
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
     * @param array $row The raw database row.
     *
     * @return array list of translated strings, empty for a plain label
     *               group that grants nothing.
     */
    private static function _groupGrants($row)
    {
        $groupID = isset($row['groupID']) ? (int) $row['groupID'] : 0;

        return $groupID > 0 && isset(self::$groupGrantCache[$groupID])
            ? self::$groupGrantCache[$groupID]
            : [];
    }
    /**
     * Reads the network names of a page of iPXE menu entries in one query.
     *
     * @param array $menuIDs The page's entry ids, unsanitized.
     *
     * @return void
     */
    private static function _primeMenuNetworks($menuIDs)
    {
        self::$menuNetworkCache = [];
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
            self::$menuNetworkCache[(int) $row['mid']][] = (string) $row['name'];
        }
    }
    /**
     * The primed network names for one menu grid row.
     *
     * @param array $row The raw database row.
     *
     * @return array the names, empty for an entry shown on every network
     */
    private static function _menuNetworks($row)
    {
        $menuID = isset($row['pxeID']) ? (int) $row['pxeID'] : 0;

        return $menuID > 0 && isset(self::$menuNetworkCache[$menuID])
            ? self::$menuNetworkCache[$menuID]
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
    private static function _rowsOrNull($sql)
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
        $real,
        $dt,
        $relclass,
        $formatter,
        $order = null
    ) {
        $column = [
            'db' => $real,
            'dt' => $dt,
            'prime' => function ($rows) use ($real, $relclass) {
                self::primeRel(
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
    private static function _entityLinkColumn($real, $node, $relclass)
    {
        return self::relColumn(
            $real,
            $node . 'Link',
            $relclass,
            function ($d, $row) use ($node, $relclass) {
                if (!$d) {
                    return self::EMPTY_CELL;
                }
                return '<a href="../management/index.php?node=' . $node . '&'
                    . 'sub=edit&id='
                    . $d
                    . '">'
                    . '(' . $d . ') - ' . self::rel($relclass, $d)->get('name')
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
     * @param mixed  $id        The host id from the row.
     * @param array  $row       The raw database row.
     * @param string $classname The lowercased class being listed.
     *
     * @return string
     */
    private static function _hostLabel($id, $row, $classname)
    {
        $name = $id ? (string)self::rel('host', $id)->get('name') : '';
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
     * Why it is a CONCAT rather than just the name: these grids group their
     * rows by host, and RowGroup repeats a group header whenever a group's
     * rows are not contiguous. Two hosts sharing a name would interleave on
     * the name alone, so the id follows it as a tie-break. The separator is
     * a space, which sorts below every alphanumeric, so "ab 9" still comes
     * before "abc 1" -- the name remains the primary key of the sort.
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
        return "CONCAT(COALESCE(`hosts`.`hostName`, ''), ' ', COALESCE({$id}, 0))";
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
        self::$_internalReadDepth++;
        self::$_everyOwnerDepth++;
        try {
            self::ids($class, $whereItems, $getField, $operator, $orderby);
        } finally {
            self::$_everyOwnerDepth--;
            self::$_internalReadDepth--;
        }
        $data = self::$data;
        self::$data = '';
        return self::unwrapData($data);
    }
    /**
     * getIds() for a check or a save that must see the rows of every owner:
     * uniqueness, members outside the caller's sites, a cascade.
     *
     * Only the row-owner rule is off. A host, group, user, user group or task
     * is still limited to the caller's sites, as in getIds(). A check that
     * needs every one of those reads its table with plain SQL, as
     * _sessionHostIDs() does. Equal to getIds() for as long as getIds() opts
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
        return self::_everyOwner(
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
        self::$_internalReadDepth++;
        self::$_everyOwnerDepth++;
        try {
            $data = self::asValue(
                function () use ($class, $whereItems, $operator, $orderby) {
                    self::names($class, $whereItems, $operator, $orderby);
                }
            );
        } finally {
            self::$_everyOwnerDepth--;
            self::$_internalReadDepth--;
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
        return self::_everyOwner(
            static function () use ($class, $whereItems, $operator, $orderby) {
                return self::getNames($class, $whereItems, $operator, $orderby);
            }
        );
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
    private static function unwrapData($data)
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
        self::$_everyOwnerDepth++;
        try {
            // inputoverride stays true: an internal caller is not answering a
            // DataTables POST, and without it listem() would read pagination
            // out of php://input and silently page a result the caller asked
            // for in full.
            self::listem($class, $whereItems, true, $operator, $orderby);
            $data = self::$data;
            self::$data = '';
        } finally {
            self::$_everyOwnerDepth--;
            self::$_rethrowDepth--;
        }
        if (is_array($data) && isset($data['data'])) {
            $rows = is_array($data['data']) ? $data['data'] : [];
        } else {
            $rows = is_array($data) ? $data : [];
        }
        return self::objectify($rows);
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
        return self::_everyOwner(
            static function () use ($class, $whereItems, $operator, $orderby) {
                return self::getList($class, $whereItems, $operator, $orderby);
            }
        );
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
    private static function objectify($value)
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
        return self::objectify($data);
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
        $keep = self::_contentType();
        self::$_rethrowDepth++;
        try {
            $call();
            $data = self::$data;
            self::$data = '';
        } finally {
            self::$_rethrowDepth--;
            if (!headers_sent() && self::_contentType() !== $keep) {
                header($keep ?? self::_defaultContentType());
            }
        }
        return self::objectify($data);
    }

    /**
     * The Content-Type header this request will send, or null if none is set.
     *
     * @return string|null the whole header line
     */
    private static function _contentType()
    {
        // Initiator::sanitizeOutput() reads the header the same way; a fix
        // to one belongs in both.
        $type = null;
        foreach (headers_list() as $line) {
            if (0 === stripos($line, 'content-type:')) {
                $type = $line;
            }
        }

        return $type;
    }

    /**
     * The Content-Type header PHP sends when the code sets none.
     *
     * Not header_remove(): after it, PHP sends no type at all, and with
     * nosniff the browser shows the page as text.
     *
     * @return string the whole header line
     */
    private static function _defaultContentType()
    {
        $charset = (string)ini_get('default_charset');

        return 'Content-Type: '
            . (ini_get('default_mimetype') ?: 'text/html')
            . ('' === $charset ? '' : '; charset=' . $charset);
    }

    /**
     * Announces each object about to be destroyed.
     *
     * Fired here rather than from Host::destroy()/Image::destroy(), which
     * is where these two events used to live: Route::delete() funnels the
     * REST single-delete straight into deletemass() and deliberately never
     * builds the object, so the override -- and with it the event -- never
     * ran, and a plugin watching for a host being removed simply did not
     * hear about it when the host went out over the API.
     *
     * Called BEFORE the cascade so a listener still sees the row and its
     * associations intact, which is the order destroy() used.
     *
     * Building an object per id is the whole cost of doing this, and
     * deletemass() is the mass path, so it is only paid when a hook is
     * actually registered. With nothing listening the event name is still
     * announced -- that is what records it in the hook catalog, and is
     * unchanged -- just without a payload nobody would read.
     *
     * Refs https://github.com/FOGProject/fogproject/issues/895
     *
     * @param string $classname The lowercased class name.
     * @param array  $itemIDs   The ids about to be deleted.
     *
     * @return void
     */
    private static function _fireDestroyEvents($classname, $itemIDs)
    {
        // Per-object destroy events.
        //
        // DESTROY_HOST and DESTROY_IMAGE used to be fired by
        // Host::destroy()/Image::destroy(), which meant they only ever
        // reached a listener on the UI path: Route::delete() funnels the
        // REST single-delete straight into here and deliberately never
        // builds the object, so the override -- and with it the event --
        // never ran. A plugin watching for a host being removed simply
        // did not hear about it when the host went out over the API.
        //
        // Firing here instead puts the announcement on the one path every
        // delete already shares, so it happens exactly once per object no
        // matter which door the delete came in. It is fired BEFORE the
        // switch below so a listener still sees the row and its
        // associations intact, which is the order destroy() used.
        //
        // Building an object per id is the whole cost of doing this, and
        // deletemass() is the mass path, so it is only paid when a hook is
        // actually registered. With nothing listening the event name is
        // still announced -- that is what records it in the hook catalog,
        // and is unchanged -- just without a payload nobody would read.
        //
        // Refs https://github.com/FOGProject/fogproject/issues/895
        $destroyEvents = [
            'host' => ['DESTROY_HOST', 'Host'],
            'image' => ['DESTROY_IMAGE', 'Image']
        ];
        if (isset($destroyEvents[$classname])) {
            list($destroyEvent, $destroyKey) = $destroyEvents[$classname];
            if (count($itemIDs ?: [])
                && self::$HookManager->hasListeners($destroyEvent)
            ) {
                foreach ((array) $itemIDs as $destroyID) {
                    $destroyObj = self::getClass($classname, $destroyID);
                    self::$HookManager->processEvent(
                        $destroyEvent,
                        [$destroyKey => &$destroyObj]
                    );
                    unset($destroyObj);
                }
            } else {
                self::$HookManager->processEvent($destroyEvent);
            }
        }
    }
    /**
     * The cascade: what else has to go when these ids do.
     *
     * Returns a table => where map that deletemass() re-enters itself with,
     * one entry per dependent table. A class with nothing depending on it
     * returns an empty map, which is the `default:` arm.
     *
     * Three arms do work of their own as well as building the map, and it
     * has to happen here rather than in the caller because it is part of
     * what deleting THAT class means: image cancels the tasks that were
     * still going to use it and nulls the hosts that pointed at it, and
     * snapin deletes its snapintask rows inline -- before the map is
     * processed, not through it -- so the job counts below can mean
     * "anything OTHER than what we just removed".
     *
     * ADR 0031 is gradually moving this into the schema as declared foreign
     * keys. Until every group in that series lands, this map is still what
     * does it.
     *
     * @param string $classname The lowercased class name.
     * @param array  $itemIDs   The ids about to be deleted.
     *
     * @return array table => where map
     */
    private static function _removeItemsFor($classname, $itemIDs)
    {
        switch ($classname) {
            case 'host':
                $snapinjobIDs = ['jobID' => Route::getIds('snapinjob', ['hostID' => $itemIDs])];
                $findWhere = ['hostID' => $itemIDs];
                $removeItems = [
                    'nodefailure' => $findWhere,
                    'snapintask' => $snapinjobIDs,
                    'snapinjob' => $findWhere,
                    'task' => $findWhere,
                    // stGroupHostID holds a group ID when stIsGroup is 1,
                    // so match host schedules only. Without the filter,
                    // deleting host N deleted group N's schedules (#3206).
                    'scheduledtask' => $findWhere + ['isGroupTask' => 0],
                    'hostautologout' => $findWhere,
                    'groupassociation' => $findWhere,
                    'snapinassociation' => $findWhere,
                    'printerassociation' => $findWhere,
                    'moduleassociation' => $findWhere,
                    'inventory' => $findWhere,
                    'macaddressassociation' => $findWhere,
                    'powermanagement' => $findWhere,
                    // Network Discovery rows (#2546). Neither table has a
                    // foreign key in effect, so they outlived the host.
                    'hostnetworkneighbor' => $findWhere,
                    'hostnetworkconnection' => $findWhere,
                    // The bundles the host grants (#2707).
                    'bundleassociation' => $findWhere
                ];
                break;
            case 'group':
                $findWhere = ['groupID' => $itemIDs];
                $removeItems = [
                    'groupassociation' => $findWhere,
                    // The bundles the group grants (#2707).
                    'groupbundleassociation' => $findWhere,
                    // The group's own schedules. stGroupHostID holds a host
                    // ID when stIsGroup is 0, so match group schedules only,
                    // or deleting group N would delete host N's (#3208).
                    'scheduledtask' => ['hostID' => $itemIDs, 'isGroupTask' => 1]
                ];
                break;
            case 'image':
                $findWhere = ['imageID' => $itemIDs];
                (new HostManager())->update(
                    $findWhere,
                    '',
                    // NULL, not 0 -- see schema step 386.
                    ['imageID' => null]
                );
                // Cancel the tasks that were still going to use it.
                //
                // A queued or in-progress task pointing at an image that
                // no longer exists can never finish: TaskingElement
                // cannot build the Image, so the host is turned away at
                // check-in and the task sits in Active Tasks forever.
                // Worse, it is unreadable while it sits there -- the
                // list renders from buildQuery()'s LEFT OUTER JOINs, so
                // the dead imageID yields NULL for every image column
                // and the row shows "() -" with no name to act on.
                // Reported as "null tasks" in forum topics 18228/18230.
                //
                // Canceled rather than added to $removeItems, which is
                // where the host case puts its tasks. Deleting a host
                // takes its history with it because the subject of that
                // history is gone; deleting an image does not -- the
                // HOSTS survive, and their finished tasks are still
                // their imaging record. Only the live ones are stuck.
                //
                // TaskManager::cancel() rather than a state update: it
                // is what already reissues the host token, unwinds any
                // multicast session behind the task and records the
                // state change in the task log.
                $activeImageTaskIDs = self::getIds(
                    'task',
                    [
                        'imageID' => $itemIDs,
                        'stateID' => self::fastmerge(
                            (array)self::getQueuedStates(),
                            (array)self::getProgressState()
                        )
                    ]
                );
                if (count($activeImageTaskIDs ?: [])) {
                    (new TaskManager())
                        ->cancel($activeImageTaskIDs);
                }
                // Boot PINs for the image (#2213): revoked here, while the
                // image row still exists for the audit label. Redemption
                // refuses a deleted image anyway; this keeps the PIN from
                // looking active and from opening a reused image id.
                BootPin::revokeForImages((array)$itemIDs);
                $removeItems = [
                    'imageassociation' => $findWhere
                ];
                break;
            case 'module':
                $findWhere = ['moduleID' => $itemIDs];
                $removeItems = [
                    'moduleassociation' => $findWhere
                ];
                break;
            case 'printer':
                $findWhere = ['printerID' => $itemIDs];
                $removeItems = [
                    'printerassociation' => $findWhere,
                    // Its items in bundles (#2707). The type filter keeps
                    // software 5 and snapin 5 apart: biItemID has no FK.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_PRINTER]
                ];
                break;
            case 'software':
                // Design 0003: an entry's assignments, grants and the
                // status rows hosts reported for it go with it. No tasks
                // to cancel; software is state, not a job.
                $findWhere = ['softwareID' => $itemIDs];
                $removeItems = [
                    'softwareassociation' => $findWhere,
                    'groupsoftwareassociation' => $findWhere,
                    'softwarestatus' => $findWhere,
                    // Its items in bundles (#2707), by type: see printer.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_SOFTWARE]
                ];
                break;
                // hardwaremodel and hardwaremanufacturer (#2651) have no case
                // here. Their rules and aliases go with them through the
                // foreign keys (ON DELETE CASCADE), in the same statement as
                // the parent row; deletemass() sweeps any left over after the
                // delete lands, for a server without those keys. A separate
                // delete first would leave them gone when the parent delete
                // then fails.
            case 'bundle':
                // A bundle's items and every grant of it (#2707).
                $findWhere = ['bundleID' => $itemIDs];
                $removeItems = [
                    'bundleitem' => $findWhere,
                    'groupbundleassociation' => $findWhere,
                    'bundleassociation' => $findWhere
                ];
                break;
            case 'regprofile':
                // The menu entry a profile owns goes with it (#2201). Here
                // and not only in RegProfile::destroy(), which is the UI
                // path: the REST delete funnels to deletemass() without
                // building the object. Only the ids the profiles hold in
                // rpMenuID, and never an empty list, which would match
                // every entry.
                $menuIDs = array_values(
                    array_filter(
                        (array)Route::getIds(
                            'regprofile',
                            ['id' => $itemIDs],
                            'menuID'
                        )
                    )
                );
                $removeItems = (
                    count($menuIDs) ?
                    ['pxemenuoptions' => ['id' => $menuIDs]] :
                    []
                );
                break;
            case 'snapin':
                $findWhere = ['snapinID' => $itemIDs];
                $snapinjobIDs = Route::getIds(
                    'snapintask',
                    $findWhere,
                    'jobID'
                );
                $removeItems = [
                    'snapinassociation' => $findWhere,
                    'snapingroupassociation' => $findWhere,
                    // Its items in bundles (#2707), by type: see printer.
                    'bundleitem' => ['itemID' => $itemIDs, 'type' => BundleItem::TYPE_SNAPIN]
                ];
                // Drop this snapin's tasks HERE, inline, and not by adding
                // 'snapintask' to $removeItems above.
                //
                // Two things depend on it, and both were broken:
                //
                //  - $removeItems is not processed until after this switch
                //    returns, so a snapin deleted over the REST path left
                //    its snapintask rows behind pointing at a snapin that
                //    no longer exists. Snapin::destroy() deletes them, so
                //    the UI path was clean and only the API orphaned them.
                //  - The loop below cancels any queued job this snapin was
                //    the last remaining task of, which it decides by
                //    counting the tasks still on each job. With those tasks
                //    still present every count came back non-zero, every
                //    job hit the `continue`, and the cancel was unreachable
                //    -- the job stayed queued forever against a deleted
                //    snapin. Deleting first is what makes the count mean
                //    "anything OTHER than what we just removed", which is
                //    the order Snapin::destroy() already used.
                //
                // Refs https://github.com/FOGProject/fogproject/issues/885
                Route::deletemass('snapintask', $findWhere);
                $queuedStates = self::getQueuedStates();
                $queuedStates[] = self::getProgressState();
                $snapinjobIDs = Route::getIds(
                    'snapinjob',
                    [
                        'id' => $snapinjobIDs,
                        'stateID' => $queuedStates
                    ]
                );
                $sjIDs = [];
                foreach ((array)$snapinjobIDs as &$sjID) {
                    $jobCount = self::getCount(
                        'snapintask',
                        ['jobID' => $sjID]
                    );
                    if ($jobCount) {
                        continue;
                    }
                    $sjIDs[] = $sjID;
                    unset($sjID);
                }
                if (count($sjIDs ?: [])) {
                    (new SnapinJobManager())->cancel($sjIDs);
                }
                break;
            case 'user':
                $findWhere = ['userID' => $itemIDs];
                $removeItems = [
                    'roleuserassociation' => $findWhere,
                    'usergroupmember' => $findWhere,
                    // A token outlives its owner as a WORKING credential
                    // if this is missed, which is why it goes here rather
                    // than in User::destroy(): destroy() is only the UI
                    // path, and the REST delete funnels to deletemass()
                    // without ever calling it. That split is what left
                    // orphans before (see the snapintask note below), and
                    // an orphaned API token is a live way in belonging to
                    // an account that no longer exists.
                    //
                    // APIToken::lookup() also refuses a token whose
                    // owner will not load, so a future miss here fails
                    // closed rather than authenticating as nobody. Both,
                    // deliberately: this is the fix and that is the net.
                    'apitoken' => $findWhere,
                    // ADR 0054 D6: a client is bound to this user and goes
                    // with the account. The tokens it issued go with it
                    // (apiTokens.atClientID, ON DELETE CASCADE), and
                    // APIToken::lookup() refuses one whose client is gone.
                    'oauthclient' => $findWhere
                ];
                break;
            case 'role':
                $findWhere = ['roleID' => $itemIDs];
                $removeItems = [
                    'rolepermission' => $findWhere,
                    'roleuserassociation' => $findWhere,
                    'roleusergroupassociation' => $findWhere
                ];
                break;
            case 'usergroup':
                $findWhere = ['usergroupID' => $itemIDs];
                $removeItems = [
                    'usergroupmember' => $findWhere,
                    'roleusergroupassociation' => $findWhere
                ];
                break;
            case 'site':
                // Deleting a site clears its four membership lists.
                // The CATCH-ALL site may be deleted, but only by an
                // unrestricted user: deleting it clears the flag, and
                // deletemass() refuses the call for anyone else
                // (Site::assertCatchAllDeletable()). What it costs is
                // real -- every user who relied on it for blanket
                // access falls back to their own sites, and a user
                // with none then sees nothing. It is audited.
                $findWhere = ['siteID' => $itemIDs];
                $removeItems = [
                    'sitehostmember' => $findWhere,
                    'siteusermember' => $findWhere,
                    'sitegroupmember' => $findWhere,
                    'siteusergroupmember' => $findWhere,
                    // ...and the two grant lists. A grant naming a
                    // site that no longer exists would keep putting
                    // its holders "in scope" for an id that resolves
                    // to nothing, which reads as deny-all.
                    'siterolegrant' => $findWhere,
                    'siteusergroupgrant' => $findWhere
                ];
                break;
            case 'storagegroup':
                // The records of file deletions that ended (#3727). One that
                // must still run stays, and its RESTRICT key refuses the
                // delete: the files are on the nodes of this group.
                $removeItems = [
                    'filedeletequeue' => [
                        'storagegroupID' => $itemIDs,
                        'stateID' => TaskState::getTerminalStates()
                    ]
                ];
                break;
            default:
                $findWhere = [];
                $removeItems = [];
        }

        return $removeItems;
    }
    /**
     * Adds the site membership and grant rows these ids leave behind.
     *
     * Appended to the cascade map rather than repeated across six of its
     * arms, and before DELETEMASS_API so a listener still sees the full map.
     *
     * @param array  $removeItems The cascade map so far.
     * @param string $classname   The lowercased class name.
     * @param array  $itemIDs     The ids about to be deleted.
     *
     * @return array the map, with the site cleanup in it
     */
    private static function _withSiteCleanup($removeItems, $classname, $itemIDs)
    {
        // Core site membership cleanup. Added after the switch rather
        // than repeated across four of its cases, and before
        // DELETEMASS_API so a listener still sees the full map.
        //
        // A leftover membership row is not merely untidy: if the id it
        // names is ever handed to a different object, the row silently
        // puts that object into a site nobody put it in.
        //
        // The mechanism this comment used to name -- "InnoDB recomputes
        // AUTO_INCREMENT as MAX(id)+1 on restart" -- is NOT true of the
        // servers FOG runs on today, and was measured rather than
        // reasoned about while surveying for ADR 0031: MariaDB 10.5.29
        // and 11.8.8 both keep the counter across a clean restart and a
        // SIGKILL. MariaDB has persisted it since 10.2.4 and MySQL since
        // 8.0. The hazard is real anyway and does not depend on that
        // path: MySQL 5.7 and older do recompute, and a table rebuilt
        // from a dump takes its counter from the rows it was given, so
        // ids above the surviving maximum come back after a restore.
        // The row is wrong the moment its object is gone, whichever
        // server is underneath.
        //
        // ADR 0031 makes this cleanup a property of the schema instead
        // of a thing this function has to remember -- but the site
        // tables are group 2 of that series and are not constrained
        // yet, so this code is still what does it.
        $siteMemberTables = [
            'host' => 'sitehostmember',
            'user' => 'siteusermember',
            'group' => 'sitegroupmember',
            'usergroup' => 'siteusergroupmember'
        ];
        if (isset($siteMemberTables[$classname])) {
            $removeItems[$siteMemberTables[$classname]] = [
                $classname . 'ID' => $itemIDs
            ];
        }

        // The grant side of the same cleanup, and the same id-reuse
        // hazard with a sharper edge: a grant row left behind by a
        // deleted role can later put every holder of an unrelated NEW
        // role into the site the old one granted. Membership leaks one
        // object into a site; a stale grant leaks a whole population.
        //
        // Its own map rather than an entry in the one above because
        // that one derives the column as "{$classname}ID", and these
        // columns are grantroleID and grantusergroupID -- the "grant"
        // prefix being what keeps them distinct from the membership
        // sense of the same two ids.
        $siteGrantTables = [
            'role' => ['siterolegrant', 'grantroleID'],
            'usergroup' => ['siteusergroupgrant', 'grantusergroupID']
        ];
        if (isset($siteGrantTables[$classname])) {
            list($grantTable, $grantCol) = $siteGrantTables[$classname];
            $removeItems[$grantTable] = [$grantCol => $itemIDs];
        }

        return $removeItems;
    }
    /**
     * Deletes the rows that belong to these ids, with DELETEMASS_API.
     *
     * Inside a delete: the caller raises $_deleteDepth.
     *
     * @param string $classname The lowercased class name; a listener can change it.
     * @param array  $itemIDs   The ids about to be deleted; a listener can change them.
     *
     * @return void
     */
    private static function _deleteDependents(&$classname, &$itemIDs)
    {
        $removeItems = self::_withSiteCleanup(
            self::_removeItemsFor($classname, $itemIDs),
            $classname,
            $itemIDs
        );

        self::$HookManager->processEvent(
            'DELETEMASS_API',
            [
                'classname' => &$classname,
                'itemIDs' => &$itemIDs,
                'removeItems' => &$removeItems
            ]
        );
        foreach ((array)$removeItems as $item => &$vals) {
            Route::deletemass(
                $item,
                $vals
            );
            unset($vals);
        }
    }
    /**
     * The rest of deletemass() for a host whose row is gone already (#4508).
     *
     * Host::removeHalfMade() deletes the row under a lock. Then this fires the
     * events of a host delete, and deletes what a server without the foreign
     * keys still has of the host. The DESTROY_HOST listener gets the object
     * with the fields it holds; its rows are gone.
     *
     * A host whose row is still there, or cannot be read, keeps everything.
     *
     * @param Host $Host The host, with its id.
     *
     * @throws \Exception when a delete fails or a listener throws
     *
     * @return void
     */
    public static function hostRemoved(Host $Host)
    {
        $classname = 'host';
        $itemIDs = [(int)$Host->get('id')];
        $rows = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `hosts` WHERE `hostID` = :id',
            [],
            [':id' => $itemIDs[0]]
        )->fetch()->get('n');
        if (!is_numeric($rows) || (int)$rows > 0) {
            self::logFault(
                sprintf('Host %d is not deleted, so its rows stay', $itemIDs[0])
            );
            return;
        }
        self::asValue(static function () use (&$classname, &$itemIDs, &$Host) {
            self::$_deleteDepth++;
            try {
                self::$HookManager->processEvent('DESTROY_HOST', ['Host' => &$Host]);
                self::_deleteDependents($classname, $itemIDs);
            } finally {
                self::$_deleteDepth--;
            }
        });
    }
    /**
     * Issues the DELETE itself, and turns a refusal into a 409.
     *
     * @param array  $classVars  The class's reflected variables.
     * @param array  $whereItems The filter the rows are chosen by.
     * @param string $operator   AND or OR between the filter terms.
     * @param string $orderby    The order the filter is applied in.
     *
     * @return object the query result
     */
    private static function _deleteRows(
        $classVars,
        $whereItems,
        $operator,
        $orderby
    ) {
        $sql = 'DELETE FROM `'
            . $classVars['databaseTable']
            . '`';

        $sqlResult = self::_buildSql(
            $sql,
            $classVars,
            $whereItems,
            false,
            $operator,
            $orderby
        );

        $result = self::$DB->query(
            $sqlResult['sql'],
            [],
            $sqlResult['params']
        );
        // A rejected DELETE is swallowed by PDODB -- it records the
        // failure on ->error and returns ITSELF, which is truthy. This
        // arm used to `return` that object directly, so a delete the
        // server refused answered 200 with the row still there, and the
        // UI drew a success toast over it. Unreachable until ADR 0031
        // gave the database something to refuse with; reachable now.
        //
        // 409, not the default 406: the request was well formed and the
        // caller may legitimately retry it once whatever is referring to
        // the record is gone. _sendCaught() honors a 4xx/5xx code on
        // the exception and falls back to 406 otherwise.
        //
        // The status keys off isRefusal(), NOT off whether explain()
        // found words for it -- those are separate questions. A refusal
        // naming a constraint the map does not describe is still a
        // conflict and still retryable; only its wording degrades. Any
        // OTHER error here (a lock timeout, a lost connection) is not a
        // conflict and correctly falls through to 406.
        if (self::$DB->error) {
            $error = (string)self::$DB->error;
            $explained = ConstraintViolation::explain(
                $error,
                ConstraintViolation::label($classVars['databaseTable'])
            );
            // ADR 0049 rule 5: anything that is not a refusal is the
            // database failing, not the client's request. Its driver text
            // never reaches the body. _sendCaught() logs a PDOException with
            // the request id and answers the generic sentence.
            if (!ConstraintViolation::isRefusal($error)) {
                throw new \PDOException(self::stripQueryDebug($error));
            }
            if (null === $explained) {
                // A constraint of a plugin, or one made by hand. The text of
                // the driver names the tables, so it goes to the log.
                Problem::logInternal(self::stripQueryDebug($error), 'delete refused');
                $explained = _('Cannot delete this record because another record still refers to it. Reassign or remove it first.');
            }
            throw new \Exception($explained, HTTPResponseCodes::HTTP_CONFLICT);
        }

        // The query result, not self::$DB -- they are the same object,
        // PDODB::query() returning $this, but returning what the call
        // gave back keeps this arm's value identical to what it was
        // before the check above was added.
        return $result;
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
    private static function _classVars($class)
    {
        return self::getClass($class, '', true);
    }
    /**
     * The decoded JSON request body, or null when there is not one.
     *
     * Every write route opens by reading php://input, and this is the one
     * place that names what that stream is. json_decode() returns null both
     * for an absent body and for a malformed one, which is why every caller
     * tests with property_exists()/isset() rather than trusting the object
     * -- a guard that would have to be added in eight places without this.
     *
     * @return mixed whatever json_decode() made of the body -- an object for
     *               the JSON objects every caller here expects, null for an
     *               absent or malformed one, and in principle any other JSON
     *               scalar. Deliberately not narrowed: pretending it is
     *               always an object would move the callers' isset() guards
     *               from "checking the body" to "silencing the analyzer".
     */
    private static function _requestBody()
    {
        return json_decode(self::_rawRequestBody());
    }
    /**
     * The raw request body, as _requestBody() and _pinMinutes() read it.
     * A caller that must tell an empty body from a malformed one reads this,
     * because json_decode() answers null for both.
     *
     * @return string
     */
    private static function _rawRequestBody()
    {
        return (string)file_get_contents('php://input');
    }
    /**
     * The decoded request body, refused with a 400 unless it is an object.
     *
     * For the write routes that read properties off the body. Without this a
     * body that is absent or not a JSON object reached property_exists() as
     * null, which throws a TypeError the routes' \Exception catches miss, and
     * the client got a 500 with no body. GH-1952.
     *
     * Answers through setErrorMessage(), so this either returns an object or
     * does not return at all. Routes whose body is optional keep calling
     * _requestBody().
     *
     * @return object
     */
    private static function _requestObject()
    {
        $vars = self::_requestBody();
        if (!is_object($vars)) {
            self::setErrorMessage(
                _('Request body must be a JSON object'),
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                ['code' => 'request.body_not_object']
            );
        }
        return $vars;
    }
    /**
     * Refuses to delete a host whose directory operation may have changed the
     * computer or its account, or whose state is unreadable. An operator
     * clears it first on the host's Active Directory tab.
     *
     * @param string $classname lower-case class being deleted
     * @param array  $itemIDs   ids being deleted
     *
     * @throws \Exception 409 when a host is protected
     *
     * @return void
     */
    private static function _assertNoDirectoryReview($classname, array $itemIDs)
    {
        if (!in_array($classname, ['host', 'hostdirectory'], true) || !$itemIDs) {
            return;
        }
        $hostIDs = array_map('intval', $itemIDs);
        if ('hostdirectory' === $classname) {
            $marks = implode(',', array_fill(0, count($hostIDs), '?'));
            $q = self::$DB->link()->prepare(
                'SELECT hdHostID FROM hostDirectory WHERE hdID IN (' . $marks . ')'
            );
            $q->execute($hostIDs);
            $hostIDs = array_map('intval', $q->fetchAll(\PDO::FETCH_COLUMN));
            $q->closeCursor();
        }
        $protected = \FOG\Agent\DirectoryRejoin::protectedHosts($hostIDs);
        if (!$protected) {
            return;
        }
        $q = self::$DB->link()->prepare(
            'SELECT hostName FROM hosts WHERE hostID = ?'
        );
        $q->execute([(int)$protected[0]]);
        $name = (string)$q->fetchColumn();
        $q->closeCursor();
        throw new \Exception(
            sprintf(
                _('Host %s has a directory operation in progress or awaiting review. Clear it on the Active Directory tab before deleting.'),
                $name
            ),
            HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * Refuses the delete when an item is protected (an image or a snapin).
     *
     * FOGPage::deletemulti() and delete() call it. Not deletemass(), which a
     * cascade, a rollback and a service with no user reach.
     *
     * @param string $class      the class of the items
     * @param array  $whereItems the filter that the delete itself uses
     *
     * @throws \Exception code 409 when one is protected, or cannot be read
     *
     * @return void
     */
    public static function assertNoneProtected($class, $whereItems)
    {
        $classVars = self::_classVars($class);
        if (!isset($classVars['databaseFields']['protected'])) {
            return;
        }
        $protected = self::getIds($class, $whereItems, 'protected');
        // getIds() answers [] for a failed read, so ask the database too.
        if (self::$DB->error || count(array_filter((array)$protected)) > 0) {
            throw new \Exception(
                _('Unable to remove protected items'),
                HTTPResponseCodes::HTTP_CONFLICT
            );
        }
    }
    /**
     * Delete items in mass.
     *
     * Four phases, in order: announce what is going, work out what else has
     * to go with it, hand that map to a plugin, then delete. The cascade
     * re-enters this function once per dependent table, which is what
     * $_deleteDepth is counting.
     *
     * @param string $class      The class we're to remove items.
     * @param array  $whereItems The items we're removing.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    The order the filter is applied in.
     *
     * @return object|null the query result, or null when _sendCaught() has
     *                     already answered the request
     */
    public static function deletemass(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // The Recently Deleted copies this call made, so a failure below can
        // take them out again: the items are still there.
        $binned = [];
        // Set when this call deletes the catch-all site, so the ALLOWED
        // audit row is written only once the delete has landed.
        $catchAllDeleted = null;
        // Set when this call holds the last-administrator guard lock. A site
        // delete holds it too: Site::assertCatchAllDeletable() counts the
        // sites that remain, so two deletes must not count each other's.
        $adminLocked = false;
        $adminClass = in_array(strtolower($class), Authorization::ADMIN_GUARD_CLASSES, true);
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            if (empty($orderby)) {
                $orderby = 'name';
            }
            $data = [];
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            // #3351: the lockout guard and the DELETE it judges run under one
            // named lock, so two deletes of the last two administrators
            // cannot each see the other one. Taken before the ids are read;
            // released in the finally below. A site at every depth, as for
            // the last-site check below; a nested lock only counts.
            if ('site' === $classname
                || ($adminClass && self::$_deleteDepth < 1)
            ) {
                Authorization::lockAdminGuard();
                $adminLocked = true;
            }
            $vars = self::_requestBody();

            // getIds(), not ids()+getData(): the payload carries a `data`
            // envelope now, and decoding it whole leaves $itemIDs holding
            // the envelope rather than the ids -- which every cascade below
            // then uses as a WHERE value.
            $itemIDs = self::getIds($classname, $whereItems);
            // #3351: getIds() turns a rejected query into [], and the guard
            // then judges an empty delete and allows it. For a class the
            // guard judges, a failed read refuses. A read that matches no
            // row is not an error and keeps its result. ->error, not the
            // rows: query() sets it, and fetch() only ever adds to it, so a
            // fetch that answers [] for a failed statement cannot hide it.
            if ($adminLocked && $adminClass && self::$DB->error) {
                Authorization::refuseGuardUnreadable($classVars['databaseTable']);
            }
            // Lockout guard. Only at the outermost call: the cascade below
            // re-enters deletemass() for each dependent table, and those
            // intermediate states are part of one operation that has
            // already been judged as a whole -- checking them individually
            // would refuse deletes that are actually fine.
            if (self::$_deleteDepth < 1) {
                Authorization::assertAdminRemainsAfterDelete(
                    $classname,
                    $itemIDs
                );
                self::_assertNoDirectoryReview($classname, (array)$itemIDs);
                // Only a bundle delete is judged here. The row classes
                // (bundleitem and the two grants) are deleted at depth 0 by
                // Software::destroy() and Snapin::destroy(), which a scoped
                // caller may run on an item in a shared bundle; their REST
                // delete is judged in delete(), and the model paths
                // (Bundle::removeItems(), Group::removeBundles(),
                // Host::removeBundles()) judge their own.
                if ('bundle' === $classname) {
                    self::_assertBundleDeleteInScope(
                        $classname,
                        $whereItems,
                        $operator
                    );
                }
                if ('group' === $classname) {
                    // A bounded caller cannot delete a group that reaches a
                    // host outside their sites (#2713). Over exactly the ids
                    // this call deletes, before any write. A caller with no
                    // principal gets a null scope and passes, as today.
                    // $itemIDs is resolved from the caller's filter only; the
                    // delete itself falls back to the request body below, so
                    // resolve the same filter here.
                    $groupWhere = count($whereItems ?: []) < 1
                        ? self::getsearchbody($classname)
                        : $whereItems;
                    Group::assertDeleteInScope(
                        (array)self::getIds(
                            $classname,
                            $groupWhere,
                            'id',
                            $operator,
                            $orderby
                        )
                    );
                }
                if ('image' === $classname) {
                    // A bounded caller cannot delete an image that a host
                    // outside their sites uses (#3299): the cascade below
                    // clears hostImage on every host and cancels its tasks
                    // and boot PINs. Before any write, over the ids the
                    // delete itself resolves, as the group case does.
                    $imageWhere = count($whereItems ?: []) < 1
                        ? self::getsearchbody($classname)
                        : $whereItems;
                    Image::assertDeleteInScope(
                        (array)self::getIds(
                            $classname,
                            $imageWhere,
                            'id',
                            $operator,
                            $orderby
                        )
                    );
                }
                if ('nodeaddress' === $classname) {
                    // At the outermost call only: the delete of a node takes
                    // its addresses with it.
                    NodeAddress::assertMayChange();
                }
                if ('hardwaremanufacturer' === $classname) {
                    // A rule that still names the manufacturer refuses the
                    // delete with a 409 that counts them (#2651). The
                    // foreign key is RESTRICT, so it would refuse too, with
                    // no count.
                    HardwareManufacturer::assertNoRulesLeft((array)$itemIDs);
                }
                if ('pxemenuoptions' === $classname) {
                    // A submenu's items would fall to the top menu (#2254).
                    PXEMenuOptions::assertNoItemsLeftBehind((array)$itemIDs);
                    // Recently Deleted (#2445): copy each item BEFORE its
                    // rows go. Only here, at the outermost call: a menu entry
                    // removed by the cascade of a registration profile
                    // (depth > 0) is made again by the profile.
                    $binned = RecycleBin::captureMenus((array)$itemIDs);
                }
            }
            $debugKeys = null;
            $pinnedHosts = [];
            // Everything from the catch-all check to the DELETE. A site
            // delete runs it in one transaction (#3377), so the check and
            // the DELETE see the same locked rows.
            $deleteWork = static function () use (
                &$catchAllDeleted,
                &$debugKeys,
                &$pinnedHosts,
                &$classname,
                &$classVars,
                &$itemIDs,
                &$whereItems,
                $operator,
                $orderby
            ) {
                if ('site' === $classname) {
                    // Deleting the catch-all site clears the flag, so only an
                    // unrestricted user may. The whole call is refused when its
                    // ids include it, before any write. At every depth, not only
                    // the outermost: a plugin's DELETEMASS_API listener can add
                    // 'site' to removeItems, and that cascade deletes sites too.
                    // Every site delete funnels here: REST DELETE, the UI single
                    // and mass delete, and Site::destroy(). The ids come from the
                    // same filter the delete itself uses, read FOR UPDATE inside
                    // the delete's transaction (#3377): a concurrent change of
                    // the catch-all flag waits for this delete, or is seen here.
                    $siteWhere = count($whereItems ?: []) < 1
                        ? self::getsearchbody($classname)
                        : $whereItems;
                    $selection = self::_buildSql(
                        'SELECT `'
                        . $classVars['databaseFields']['id']
                        . '` FROM `' . $classVars['databaseTable'] . '`',
                        $classVars,
                        $siteWhere,
                        false,
                        $operator,
                        $orderby
                    );
                    $lockRead = self::$DB->query(
                        $selection['sql'] . ' FOR UPDATE',
                        [],
                        $selection['params']
                    );
                    $locked = false === $lockRead->error
                        ? $lockRead->fetch(\PDO::FETCH_COLUMN, 'fetch_all')->get()
                        : null;
                    // Fails closed: a locking read that failed (a lock wait
                    // timeout, MariaDB error 1020) refuses the delete. An
                    // empty answer would judge no site and allow it.
                    if (false !== $lockRead->error || !is_array($locked)) {
                        throw new \PDOException(
                            self::stripQueryDebug(
                                (string)($lockRead->error ?: 'locking read failed')
                            )
                        );
                    }
                    $catchAllDeleted = Site::assertCatchAllDeletable($locked);
                }
                self::$_deleteDepth++;

                // Deleting the FOG_DEBUG_SSH_KEYS row removes every debug SSH key,
                // and _deleteRows() is a raw DELETE that never reaches
                // Setting::save(). Read the keys now, while the row exists, so the
                // audit row below can name the fingerprints that were removed.
                $debugKeys = 'setting' === $classname
                    ? Setting::storedDebugSshKeys((array)$itemIDs)
                    : null;

                // The hosts a person pinned to a model about to go (#2651), read
                // while the id is still on the host. Here and not only in
                // HardwareModel::destroy(), which is the UI path: the REST
                // delete funnels to deletemass() without building the object.
                $pinnedHosts = 'hardwaremodel' === $classname
                    ? HardwareModel::pinnedHostIDs((array)$itemIDs)
                    : [];
                self::_fireDestroyEvents($classname, $itemIDs);
                if (count($whereItems ?: []) < 1) {
                    $whereItems = self::getsearchbody($classname);
                }
                self::_deleteDependents($classname, $itemIDs);

                return self::_deleteRows(
                    $classVars,
                    $whereItems,
                    $operator,
                    $orderby
                );
            };
            // PDODB::transaction() joins a transaction that is already open,
            // so a nested site delete (a plugin cascade) does not open a
            // second top-level one. A storage group runs in one too: a node
            // can refuse the delete, and the cascade must then come back
            // (#3727).
            // transaction() makes every query in it throw. The cascade, the
            // DELETEMASS_API listeners and _deleteRows() keep the error
            // handling they had outside it (a refused DELETE is a 409 with
            // its explained text), so the closure puts the caller's value
            // back and restores transaction()'s own on the way out.
            $priorThrow = PDODB::$throwOnQueryError;
            $deleted = in_array($classname, ['site', 'storagegroup'], true)
                ? self::$DB->transaction(
                    static function () use ($deleteWork, $priorThrow) {
                        $inTx = PDODB::$throwOnQueryError;
                        PDODB::$throwOnQueryError = $priorThrow;
                        try {
                            return $deleteWork();
                        } finally {
                            PDODB::$throwOnQueryError = $inTx;
                        }
                    }
                )
                : $deleteWork();
            // After the delete: _deleteRows() throws when the DELETE fails,
            // so an audit row is written only for a change that landed.
            // $binned is empty below depth 0, so a cascade writes none.
            // The pinned hosts return to automatic for the same reason.
            if (count($pinnedHosts)) {
                HardwareModel::releaseHosts($pinnedHosts);
            }
            // The rules and aliases left behind on a server without the
            // cascade keys (#2651); with the keys there is nothing to sweep.
            if ('hardwaremodel' === $classname) {
                HardwareModel::dropOrphanRules();
            } elseif ('hardwaremanufacturer' === $classname) {
                HardwareManufacturer::dropOrphanAliases();
            }
            RecycleBin::recordDeleted($binned);
            if (null !== $catchAllDeleted) {
                Site::auditCatchAllDeleted($catchAllDeleted);
            }
            // A deleted setting must not linger in other processes' cache
            // (#2684): the same flush Setting::save() does after a write.
            if ('setting' === $classname) {
                FOGBase::clearSettingsCache();
            }
            if (null !== $debugKeys) {
                DebugSshKeys::recordChange($debugKeys, '', 'settings.delete');
            }
            return $deleted;
        } catch (\Exception $e) {
            // The delete did not finish, so the copies are not "deleted".
            RecycleBin::discard($binned);
            // #3437: an edit deletes links in its own transaction, which is
            // gone. retryTransaction() runs that edit again.
            if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
                throw $e;
            }
            self::_sendCaught($e);
        } finally {
            // max() because the guard above can throw before the increment.
            self::$_deleteDepth = max(0, self::$_deleteDepth - 1);
            if ($adminLocked) {
                Authorization::unlockAdminGuard();
            }
        }
        // Only reachable if _sendCaught() ever stops throwing. Explicit
        // because the method now declares what it hands back, and falling
        // off the end of a typed return is the shape that made delete()
        // look like it returned nothing for years.
        return null;
    }
    /**
     * Builds the sql query with the where.
     *
     * When $retWhere is false, returns ['sql' => string, 'params' => array]
     * where params contains named PDO placeholders (e.g. 'where_0' => value).
     * When $retWhere is true, returns only the WHERE clause string with values
     * safely escaped via PDO::quote() for use with the DataTables complex() path.
     *
     * @param string $sql        The sql string we need to adjust.
     * @param array  $classVars  The current class variables.
     * @param mixed  $whereItems The where items to build up.
     * @param bool   $retWhere   Only return where element.
     * @param string $operator   The logical operator between conditions.
     * @param string $orderby    How to order the returned values.
     *
     * @return string|array
     */
    /**
     * Narrows a REST list/search payload to the acting user's site scope.
     *
     * The web UI path re-lists with the in-scope ids, which keeps the row
     * counts honest. This path cannot: the payload has already been built
     * by FOGManagerController::complex() from a SQL statement assembled
     * from the request, so the boundary is applied to the rows that came
     * back. The counts are rewritten to what survived, because leaving the
     * unscoped totals in place would tell a site-restricted user how many
     * objects exist outside their scope.
     *
     * On a payload capped by MAX_ROWS (flagged `truncated`) the rows are
     * one page of the result set, so the rewritten count is a FLOOR on the
     * in-scope total rather than the total. The flag rides along and says
     * which of the two the consumer is holding. A true scoped count needs
     * the boundary pushed into the query's WHERE clause, which is a larger
     * change than this.
     *
     * @param string $classname the class being listed
     *
     * @return void
     */
    private static function _applySiteScope($classname)
    {
        $node = strtolower((string)$classname);
        if (!SiteScope::isScopedNode($node)) {
            return;
        }
        $scopeIDs = Authorization::scopedObjectIDs($node);
        if (null === $scopeIDs) {
            return;
        }
        // Snapshot by value rather than working through self::$data. The
        // scope lookups issue their own queries, and anything that touches
        // self::$data mid-method would otherwise blank out the payload
        // being filtered.
        $payload = self::$data;
        if (empty($payload['data']) || !is_array($payload['data'])) {
            return;
        }
        $allowed = array_flip(array_map('intval', $scopeIDs));
        $kept = [];
        foreach ($payload['data'] as $row) {
            $id = (int)(
                is_array($row) ?
                ($row['id'] ?? 0) :
                ($row->id ?? 0)
            );
            if (isset($allowed[$id])) {
                $kept[] = $row;
            }
        }
        if (count($kept) === count($payload['data'])) {
            self::$data = $payload;
            return;
        }
        // Reaching here means this filter REMOVED something, which since the
        // boundary moved into the query should not happen on the listem()
        // path -- the database was told to exclude those rows before it chose
        // the page. Removing them is still correct and this stays as the
        // fail-closed backstop; what is worth knowing is that the two
        // disagreed.
        //
        // Not every removal is a fault. search() runs this a second time
        // AFTER API_MASSDATA_MAPPING, and hooks receive `data` by reference,
        // so a plugin appending an out-of-scope row lands here by design --
        // which is also something an administrator should be able to find out
        // about.
        //
        // One line per list rather than per row, and through error() rather
        // than error_log(): a diagnostic for someone already looking, not a
        // condition to shout about on a server that is working.
        self::error(
            sprintf(
                'Route::_applySiteScope: removed %d of %d %s row(s) the query'
                . ' should already have excluded. Either the boundary did not'
                . ' reach the SQL, or something added rows after it ran.',
                count($payload['data']) - count($kept),
                count($payload['data']),
                $node
            )
        );
        $payload['data'] = array_values($kept);
        $payload['recordsFiltered'] = count($kept);
        $payload['recordsTotal'] = count($kept);
        self::$data = $payload;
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
     * @param string $classname The entity listed.
     * @param array  $vars      The DataTables request body.
     *
     * @return void
     */
    private static function _applySettingValueScope(
        $classname,
        $vars,
        $whereItems = []
    ) {
        if ('setting' !== strtolower((string)$classname)) {
            return;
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
            return;
        }
        $payload = self::$data;
        if (empty($payload['data']) || !is_array($payload['data'])) {
            return;
        }
        $kept = [];
        foreach ($payload['data'] as $row) {
            $arr = (array)$row;
            if (!self::isSensitiveSetting((string)($arr['name'] ?? ''))) {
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
            return;
        }
        $payload['data'] = array_values($kept);
        $payload['recordsFiltered'] = count($kept);
        $payload['recordsTotal'] = count($kept);
        self::$data = $payload;
    }
    /**
     * The site boundary for a read that is SERVING A REQUEST, or null.
     *
     * listem() carries the boundary unconditionally, because its row filter
     * always did. The single-purpose read routes -- names(), ids() -- cannot,
     * and the difference is not a matter of taste: getIds() and getNames()
     * are called from ~90 places in core and the services, and a daemon has
     * no FOGUser. Asking the boundary about a userless caller is answered
     * correctly and uselessly with '1=0' -- that user is in no site, so they
     * reach nothing -- and every replicator, scheduler and multicast manager
     * on a site-configured server would quietly stop finding its work.
     *
     * So the boundary applies to a request and not to a process. Same
     * predicate ids() already uses to decide whether it may answer 400 or
     * must return empty and log (sendResponse() exits, and a daemon that
     * exits is a systemd restart loop), which keeps one notion of "am I
     * serving a request" in this file rather than two.
     *
     * That predicate is load bearing. If PHP_SAPI ever stopped separating
     * these two worlds, this would fail OPEN -- a request-side caller would
     * be treated as a daemon and get no boundary. It is worth stating rather
     * than leaving to be discovered, and it is why the boundary belongs in
     * the query for a route that ALSO has an unauthenticated caller, instead
     * of a blanket filter over self::$data.
     *
     * @param string $classname the entity being read
     * @param string $idExpr    the object-id column, quoted
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    private static function _requestScopeWhere($classname, $idExpr)
    {
        if ('cli' === PHP_SAPI) {
            return null;
        }
        return Authorization::scopedObjectWhere($classname, $idExpr);
    }
    /**
     * Builds the sql statement.
     *
     * @return array
     */
    private static function _buildSql(
        $sql,
        $classVars,
        $whereItems = '',
        $retWhere = false,
        $operator = 'AND',
        $orderby = 'name',
        $extraWhere = null
    ) {
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            if (empty($orderby)) {
                $orderby = 'name';
            }

            $whereItems = self::handleWhereItems($whereItems, null, true);
            // If the caller passed any filter as an empty array, they mean
            // "value IN ()" — logically match nothing. Stripping the empty key
            // and letting the rest of the WHERE run would silently broaden
            // the query, returning rows the caller never asked for.
            $hadFilters = is_array($whereItems) && count($whereItems) > 0;
            $emptyArrayFilter = false;
            if ($hadFilters) {
                foreach ($whereItems as $v) {
                    // An operator map is compiled by listem() alone. Here it
                    // would be quoted as an IN list, so it matches nothing.
                    if (is_array($v) && (count($v) < 1 || self::_isOperatorMap($v))) {
                        $emptyArrayFilter = true;
                        break;
                    }
                }
            }
            $whereItems = array_filter(
                $whereItems ?: [],
                function ($v) {
                    return !is_array($v) || count($v) > 0;
                }
            );

            // A key the class does not declare used to compile to an empty
            // column identifier -- `WHERE `` = :where_0` -- which the DB
            // rejects outright, so the caller got a failed query instead of
            // an answer, and deletemass() callers never noticed because the
            // return is not checked. Request-supplied keys are already
            // refused by handleWhereItems(), so reaching here means PHP code
            // named a field that does not exist: a programming error.
            //
            // Match nothing rather than drop the key, for the same reason as
            // the empty IN-set above -- dropping it broadens the query. Log
            // rather than throw: the catch at the foot of this method calls
            // sendResponse(), which exits, and in a CLI service that turns a
            // typo into a systemd restart loop (cf. 2d199fa4b).
            $unknownKeys = array_diff(
                array_keys($whereItems),
                array_keys((array)$classVars['databaseFields'])
            );
            if (count($unknownKeys) > 0) {
                self::error(
                    sprintf(
                        'Route::_buildSql: unknown filter field(s) for `%s`: %s',
                        $classVars['databaseTable'],
                        implode(', ', $unknownKeys)
                    )
                );
            }

            // Filters were supplied but nothing survived (an empty IN-set, or
            // a field the class does not declare) → match nothing.
            if ($hadFilters
                && ($emptyArrayFilter
                || count($unknownKeys) > 0
                || count($whereItems) < 1)
            ) {
                if ($retWhere) {
                    return '1=0';
                }
                $sql .= ' WHERE 1=0 ORDER BY `'
                    . (
                        isset($classVars['databaseFields'][$orderby]) ?
                        $classVars['databaseFields'][$orderby] :
                        $classVars['databaseFields']['id']
                    )
                    . '` ASC';
                return ['sql' => $sql, 'params' => []];
            }

            $params = [];
            if (count($whereItems) > 0) {
                $where = '';
                $paramIdx = 0;
                foreach ($whereItems as $key => &$field) {
                    if (!$where) {
                        $where = (!$retWhere ? ' WHERE `' : ' `')
                            . $classVars['databaseFields'][$key]
                            . '`';
                    } else {
                        $where .= ' ' . $operator . ' `'
                            . $classVars['databaseFields'][$key]
                            . '`';
                    }
                    if (is_array($field)) {
                        if ($retWhere) {
                            $db = DatabaseManager::getLink();
                            $escaped = array_map([$db, 'quote'], $field);
                            $where .= ' IN (' . implode(',', $escaped) . ')';
                        } else {
                            $placeholders = [];
                            foreach ($field as $idx => $val) {
                                $pname = 'where_' . $paramIdx . '_' . $idx;
                                $placeholders[] = ':' . $pname;
                                $params[$pname] = $val;
                            }
                            $where .= ' IN (' . implode(',', $placeholders) . ')';
                        }
                    } else {
                        // No wildcard rewriting here. '*'/'+' are expanded at
                        // the request-facing entry points only (see
                        // expandSearchWildcards); a value assembled in PHP is
                        // matched literally, so a permission string like '*'
                        // or a path containing '+' cannot turn itself into a
                        // LIKE that matches far more than the caller meant. A
                        // caller wanting a pattern passes '%' explicitly.
                        $oper = false !== strpos((string)$field, '%')
                            ? 'LIKE'
                            : '=';
                        if ($retWhere) {
                            $db = DatabaseManager::getLink();
                            $where .= ' ' . $oper . ' ' . $db->quote($field);
                        } else {
                            $pname = 'where_' . $paramIdx;
                            $params[$pname] = $field;
                            $where .= ' ' . $oper . ' :' . $pname;
                        }
                    }
                    $paramIdx++;
                }
                $sql .= $where;
            }
            if ($retWhere) {
                return isset($where) ? $where : '';
            }
            // A condition the CALLER could not express as a filter -- today
            // only the site boundary, which is a subquery. ANDed after the
            // request's own filters so it can only ever narrow the result,
            // never widen it, whatever the caller passed.
            //
            // Not folded into $whereItems: those are field => value pairs
            // that get parameterised, and this is a fragment. Not applied
            // inside handleWhereItems() either, because that runs for
            // retWhere callers too and listem() already carries the boundary
            // by a different route.
            if (null !== $extraWhere && '' !== $extraWhere) {
                $sql .= (
                    count($whereItems) > 0 ?
                    ' AND ' :
                    ' WHERE '
                ) . $extraWhere;
            }
            $sql .= ' ORDER BY `'
                . (
                    isset($classVars['databaseFields'][$orderby]) ?
                    $classVars['databaseFields'][$orderby] :
                    $classVars['databaseFields']['id']
                )
                . '` ASC';

            return ['sql' => $sql, 'params' => $params];
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
    }
    /**
     * Returns only the ids and names of the class.
     *
     * @param string $class      The class to get list of.
     * @param string $whereItems If we want to filter items.
     * @param string $operator   The operator for the SQL. AND is default.
     * @param string $orderby    How to order the returned values.
     *
     * @return mixed
     */
    public static function names(
        $class,
        $whereItems = [],
        $operator = 'AND',
        $orderby = 'name'
    ) {
        // First, before any nested read of the same class (#2719).
        $ownerScope = self::_takeOwnerScopeRead($class);
        try {
            header('Content-type: application/json');
            if (empty($operator)) {
                $operator = 'AND';
            }
            if (empty($orderby)) {
                $orderby = 'name';
            }
            $data = [];
            $classname = strtolower($class);
            $classVars = self::_classVars($class);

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
            
            $whereItems = self::handleWhereItems($whereItems, $classname);
            self::_refuseOperators($whereItems);
            // Only the /names route reads a filter from the body. GH-2203.
            if (0 === self::$_internalReadDepth
                && count($whereItems ?: []) < 1
            ) {
                $whereItems = self::getsearchbody($classname);
            }

            // Object scope, in the query -- see ids(). This route answered
            // the id and name of every object of the class to any caller
            // holding <entity>.view.
            $sqlResult = self::_buildSql(
                $sql,
                $classVars,
                $whereItems,
                false,
                $operator,
                $orderby,
                self::_andWhere(
                    self::_requestScopeWhere(
                        $classname,
                        '`' . $classVars['databaseFields']['id'] . '`'
                    ),
                    // Not for getNames() (#2719, #3414). Qualified, as in ids().
                    self::_ownerScopeOn($ownerScope)
                        ? self::_ownerScopeWhere(
                            $classname,
                            $classVars,
                            $classVars['databaseTable']
                        )
                        : null
                )
            );
            if (null === $nameColumn) {
                // No name column: nothing to select (scorecard row 40).
                self::$data = ['data' => []];
                return;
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
                if ($dropSensitive && self::isSensitiveSetting((string)$name)) {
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
            self::$data = ['data' => $data];
            // /api/v1 types the id and the name by their columns (scorecard
            // row 13). Only the dispatched route: getNames() runs inside
            // another read and must not replace that read's own arm.
            if ($ownerScope) {
                self::_armV1('names', $classname);
            }
        } catch (\Exception $e) {
            self::_sendCaught($e);
        }
    }
    /**
     * Whether a request value is a whole number: an int, or a string of
     * digits only (#2843).
     *
     * @param mixed $id The value from the request body.
     *
     * @return bool
     */
    private static function _isWholeId($id)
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
     * exception reaches joining()'s _sendCaught(), as the other join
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
     * acting person is judged by every reference, as in _assertTargetVisible().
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
            $sql = self::_buildSql(
                sprintf('SELECT `%s` FROM `%s`', $column, $table),
                $classVars,
                ['id' => $chunk],
                false,
                'AND',
                'id',
                self::_andWhere(
                    self::_requestScopeWhere($classname, "`$column`"),
                    self::_ownerScopeWhere($classname, $classVars, $table, true)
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
        // Before _assertEditReferences() below reads it.
        self::_normalizeGroupFlag($classname, $vars);
        // Before the first object is touched (#2295).
        self::_assertListsInScope($vars);
        if ('group' === $classname && isset($vars->imageID)) {
            foreach ($ids as $id) {
                self::_assertGroupImageInScope(
                    $vars,
                    array_merge(
                        (new Group($id))->targetHostIDs(),
                        (array)($vars->hosts ?? [])
                    )
                );
            }
        }
        self::_assertGrantIdsWhole($classname, $vars);
        // Every id looked up before anything is written (#3392).
        self::_assertListIdsExist($classname, $vars);
        $classes = self::_joinRows($classname, $classVars, $ids);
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
            self::_requireFound($copy, true);
            self::_assertEditReferences(
                $copy,
                $classname,
                $classVars,
                $vars
            );
            // A MAC another host owns refuses the whole bulk edit with 409,
            // before the first object is written (#2763).
            if ('host' === $classname && isset($vars->macs)) {
                $copy->assertMacsFree((array)$vars->macs, 'macs');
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
                'groupbundleassociation'
            ],
            true
        )
            || self::_isGroupGrantClass($classname)
        ) {
            foreach ($classes->data as $row) {
                $copy = self::getClass($classname, $row->id);
                self::_requireFound($copy);
                if ('group' === $classname) {
                    // The body's hosts in memory, so the members are the
                    // ones the group will hold.
                    if (isset($vars->hosts)) {
                        $copy->addHost($vars->hosts);
                    }
                    self::_assertGroupGrantInScope($copy, $vars);
                    continue;
                }
                $grantBefore = self::_groupGrantKey($copy, $classname);
                $bundleItemBefore = self::_bundleItemKey($copy, $classname);
                $groupBundleBefore = self::_groupBundleKey($copy, $classname);
                $schedBefore = self::_scheduledKey(
                    $copy,
                    $classname,
                    $classVars
                );
                self::_assertEditName($copy, $classname, $vars);
                self::_assertTaskTypeOf($copy, $classname);
                $policyBefore = self::_firmwarePolicyBefore($copy, $classname);
                $captureBefore = self::_captureKey($copy, $classname);
                $sessionBefore = self::_sessionKey($copy, $classname);
                self::_applyEditFields($copy, $classname, $classVars, $vars);
                self::_assertTaskTypeOf($copy, $classname);
                self::_assertCaptureAllowed($copy, $classname, $captureBefore);
                self::_assertSessionVerified($copy, $classname, $sessionBefore);
                self::_assertFirmwarePolicyOf($copy, $classname, $policyBefore);
                self::_assertScheduledMulticastOneGroup($copy, $classname);
                self::_assertScheduledEditInScope(
                    $copy,
                    $classname,
                    $classVars,
                    $schedBefore
                );
                self::_assertGroupGrantRowInScope(
                    $copy,
                    $classname,
                    $grantBefore
                );
                self::_assertBundleItemGrantInScope(
                    $copy,
                    $classname,
                    $bundleItemBefore
                );
                self::_assertGroupBundleGrantInScope(
                    $copy,
                    $classname,
                    $groupBundleBefore
                );
            }
        }
        // A grant the caller may not make is refused here, before the
        // transaction: the rollback would discard the audit row of the
        // refusal. A class with such a rule declares assertAssignable(), a
        // plugin's class too. The name is checked first, as in edit().
        if (method_exists(self::qualify($classname), 'assertAssignable')) {
            foreach ($classes->data as $row) {
                $copy = self::getClass($classname, $row->id);
                self::_requireFound($copy, true);
                self::_assertEditName($copy, $classname, $vars);
                self::_applyEditFields($copy, $classname, $classVars, $vars);
                $copy->assertAssignable();
                self::_assertNodeComplete($copy);
            }
        }
        // One transaction for every object (scorecard row 66): a clash, or
        // any other failure, on object N rolls back objects 1 to N-1, so a
        // 409 means nothing changed. The history and audit rows save() writes
        // are rows in the same database, so they roll back with it. A refusal
        // that ends the request with exit (_assertEditName() and the checks
        // in _applyEditFields() call setErrorMessage()) leaves the
        // transaction open; sendResponse() rolls it back through
        // PDODB::rollBackOpen() before it writes the audit row.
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
                        // instead; sendResponse() rolls back every row, as
                        // for the refusals below (#2929).
                        self::_requireFound($c, true);
                        // Mirrors edit(), so one object behaves the same
                        // through PUT /{class}/join as through
                        // PUT /{class}/{id}. GH-1950.
                        self::_assertEditName($c, $classname, $vars);
                        self::_assertTaskTypeOf($c, $classname);
                        $policyBefore = self::_firmwarePolicyBefore($c, $classname);
                        $stateBefore = self::_editState($c);
                        self::_applyEditFields(
                            $c,
                            $classname,
                            $classVars,
                            $vars
                        );
                        self::_assertTaskTypeOf($c, $classname);
                        self::_assertFirmwarePolicyOf($c, $classname, $policyBefore);
                        self::_applyJoiningAssociations(
                            $c,
                            $classname,
                            $vars
                        );
                        // Store the data and recreate.
                        // If failed present so.
                        if (!self::_saveEdited($c, $endedTasks, $stateBefore)) {
                            $saveFailed = true;
                            throw new \RuntimeException('save failed');
                        }
                        unset($c);
                    }
                }
            );
            self::_finishEndedTasks($endedTasks);
        } catch (\RuntimeException $e) {
            // Rolled back. Any other failure (DuplicateKey, a PDOException)
            // is rolled back by transaction() and reaches joining() as it
            // did before.
            if (!$saveFailed) {
                throw $e;
            }
            self::_refuseBadReference($classname, $classVars, $vars);
            self::sendResponse(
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
                    // See _addGroupImage().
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
     * @param string $classname The lowercased class name.
     * @param object $classman  The class's manager.
     * @param object $vars      The decoded request body.
     *
     * @return void
     */
    private static function _joiningCreate($classname, $classman, $vars)
    {
        // `hosts` is a list or it is not sent. A scalar or an object made
        // count() throw a TypeError on PHP 8, after the first group had
        // been created. Refused here, before any write. A falsy value
        // (null, false, "", 0, "0") stays the no-op it always was.
        if (isset($vars->hosts) && $vars->hosts && !is_array($vars->hosts)) {
            $message = _('hosts must be a list of host ids');
            self::setErrorMessage(
                $message,
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                self::_fieldProblem('hosts', 'validation.invalid', $message)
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
                self::setErrorMessage(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    self::_fieldProblem('names', 'validation.invalid', $message)
                );
            }
        }
        // Before any group is created (#2295).
        self::_assertListsInScope($vars);
        // Only `hosts` is applied here. A bad id refuses before the first
        // group is made (#3392).
        self::_assertListIdsExist(
            $classname,
            (object)['hosts' => ($vars->hosts ?? null) ?: []]
        );
        // Every name as the writer stores it (see _requestName()), all of
        // them before the first save, so a bad name refuses the request with
        // nothing written. " lab" is saved as "lab", so an untrimmed lookup
        // would miss the existing group and skip the group.edit check below.
        $names = [];
        $classVars = self::_classVars($classname);
        foreach ($vars->names as $raw) {
            $name = self::_requestName($raw);
            // A name the column cannot hold (#3392).
            $problems = [];
            self::_assertFieldLengths(
                $classname,
                $classVars,
                (object)['name' => $name],
                $problems
            );
            if (isset($problems['name'])) {
                $message = $problems['name']['message'];
                self::setErrorMessage(
                    $message,
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    self::_fieldProblem('names', 'validation.invalid', $message)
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
            $site = $site ?? self::_newObjectSite($classname, $vars);
            $c = self::getClass($classname)
                ->set('name', $name);
            // #2756: the name was found missing above. A request that
            // created it first is a duplicate, never an overwrite: 409.
            $c->plainInsert();
            if (!$c->save()) {
                self::sendResponse(
                    HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR
                );
            }
            // Before the list below, which holds only what the caller sees.
            Site::addNewMember($classname, $c->get('id'), $site);
            $ids[] = $c->get('id');
            unset($name);
        }
        Route::listem(
            $classname,
            ['id' => $ids],
            // Every group of the request: a page of them would leave the
            // others without their hosts.
            true
        );
        $classes = json_decode(
            Route::getData()
        );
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
                self::sendResponse(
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
     * is_callable([__CLASS__, 'method']), which PHP 8 evaluates to false for
     * a non-static method reference. This was the only non-static target of
     * the 27 registered, so it was the only route that fell through to the
     * 501 at the bottom of runMatches() -- the join endpoint answered 501 for
     * every class and both verbs, and nothing it writes had ever executed
     * over HTTP.
     *
     * @param string $class The class to join items to.
     *
     * @return void
     */
    public static function joining($class)
    {
        // Read by the catch below (#3392).
        $classname = '';
        $classVars = [];
        $vars = null;
        try {
            $classname = strtolower($class);
            $classVars = self::_classVars($class);
            if ('POST' == self::$reqmethod) {
                if ($classname != 'group') {
                    self::sendResponse(
                        HTTPResponseCodes::HTTP_BAD_REQUEST
                    );
                }
            }
            // Only PUT and POST read the body, and both read properties off
            // it, so a body that is not an object is refused here rather
            // than failing inside the handler. GH-1952.
            $vars = in_array(self::$reqmethod, ['PUT', 'POST'], true)
                ? self::_requestObject()
                : null;
            $classman = self::getClass($class.'Manager');
            switch (self::$reqmethod) {
                case 'PUT':
                    self::_joiningUpdate($classname, $classVars, $vars);
                    $code = HTTPResponseCodes::HTTP_ACCEPTED;
                    break;
                case 'POST':
                    // One transaction: a refusal or a failure for one name
                    // leaves no group (#3392).
                    self::$DB->retryTransaction(
                        static function () use ($classname, $classman, $vars) {
                            self::_joiningCreate($classname, $classman, $vars);
                        }
                    );
                    $code = HTTPResponseCodes::HTTP_CREATED;
                    break;
                default:
                    $code = HTTPResponseCodes::HTTP_BAD_REQUEST;
            }
            self::sendResponse($code);
        } catch (DuplicateKey $e) {
            self::_sendDuplicate($e);
        } catch (\Exception $e) {
            self::_refuseBadReference($classname, $classVars, $vars, $e);
            // PUT was in a transaction before, and keeps its answer.
            'POST' === self::$reqmethod
                ? self::_sendWriteCaught($e)
                : self::_sendCaught($e);
        }
    }
    /**
     * Presents pending mac addresses.
     *
     * @return void
     */
    public static function pendingmacs()
    {
        Route::listem(
            'macaddressassociation',
            ['pending' => [1]]
        );
    }
    /**
     * Presents the kernel or initrd listing from github
     * @param array $data The data from github to parse.
     * @param string $type The type of data to parse, either kernel or initrd
     *
     * @return array The parsed data to present in the frontend
     */
    public static function kernelOrInitJson($data, $type)
    {
        if ($type != 'kernel' && $type != 'initrd') {
            return [];
        }
        $jsonData = [];
        foreach ($data as &$release) {
            if ($type == 'kernel') {
                $patt = '/Linux kernel (.*)?/';
            } elseif ($type == 'initrd') {
                $patt = '/Buildroot (.*)?/';
            }
            $found_match = preg_match(
                $patt,
                $release->body,
                $release_version,
                PREG_OFFSET_CAPTURE
            );
            if (!$found_match) {
                continue;
            }
            $rel_ver = $release->tag_name;
            foreach ($release->assets as &$asset) {
                if ($type == 'kernel' && !in_array($asset->name, ['arm_Image', 'bzImage', 'bzImage32'])) {
                    continue;
                }
                if ($type == 'initrd' && !in_array($asset->name, ['arm_init.cpio.gz', 'init.xz', 'init_32.xz'])) {
                    continue;
                }
                $k_i_ver = $release_version[1][0];
                $arch_short = '';
                $arch = '';
                switch ($asset->name) {
                    case 'arm_Image':
                    case 'arm_init.cpio.gz':
                        $arch_short = 'arm64';
                        $arch = _('ARM 64 Bit');
                        break;
                    case 'bzImage':
                    case 'init.xz':
                        $arch_short = '64';
                        $arch = _('Intel 64 Bit');
                        break;
                    case 'bzImage32':
                    case 'init_32.xz':
                        $arch_short = '32';
                        $arch = _('Intel 32 Bit');
                        break;
                }
                if ($arch_short) {
                    $download_url = base64_encode($asset->browser_download_url);
                    // Lowercased before matching. The feed carries a release
                    // named "EXPERIMENTAL test kernels for issue #108 (do not
                    // use in production)", and a case-sensitive 'Exp' test
                    // drops it into default -- so the one build that says in
                    // its own title not to use it is the one whose Type column
                    // comes out blank.
                    switch (strtolower(substr($release->name, 0, 3))) {
                        case 'fog':
                            $_fogParts = explode(' ', $release->name);
                            $k_hint = ' (FOG ' . ($_fogParts[1] ?? '?') . ')';
                            break;
                        case 'lat':
                            $k_hint = ' (devel)';
                            break;
                        case 'exp':
                            $k_hint = ' (experimental)';
                            break;
                        default:
                            $k_hint = '';
                            break;

                    }
                    $id = ucfirst($type)
                        . '_'
                        . str_replace(
                            '.',
                            '_',
                            $k_i_ver
                        )
                        . '_'
                        . $arch_short;
                    // `date` is display text ("December 3, 2026") and sorts
                    // alphabetically. `created` is the same instant as a Unix
                    // timestamp, so the grid can sort by it chronologically.
                    $created = (int)strtotime((string)$asset->created_at);
                    $date = date('F j, Y', $created);
                    $version = $k_i_ver;
                    // $k_hint carries a leading space and parentheses from its
                    // old use as an inline label appended to a title; in a
                    // column of its own that is just noise.
                    $k_i_type = trim($k_hint, ' ()');
                    if ($k_i_type === '') {
                        // The default arm of the switch above means "prefix not
                        // recognized", which is an unknown, not a promise of
                        // stability -- so show the release's own name rather
                        // than an empty cell. It filters and sorts usefully too.
                        $k_i_type = $release->name;
                    }
                    // Escaped because this is text straight out of the GitHub
                    // feed and DataTables renders cell data as HTML.
                    $k_i_type = \Initiator::e($k_i_type);
                    if ($k_hint === ' (experimental)') {
                        // The badge replaces the plain text rather than sitting
                        // next to it -- appending one leaves the cell reading
                        // "experimental experimental". Plain type text is easy
                        // to skim past on a page whose whole purpose is picking
                        // the build every client will boot from.
                        $k_i_type = '<span class="badge text-bg-warning">'
                            . $k_i_type
                            . '</span>';
                    }
                    $download = "../management/index.php?node=kernels&sub=$type"
                        . "&file=$download_url&arch=$arch_short";
                    $jsonData[] = [
                        'id' => $id,
                        'date' => $date,
                        'created' => $created,
                        'version' => $version,
                        'type' => $k_i_type,
                        'arch' => $arch,
                        'download' => $download,
                        'tag_name' => $rel_ver
                    ];
                }
            }
        }

        return $jsonData;
    }
    /**
     * Presents the kernel listing from fogproject.org
     *
     * @return void
     */
    public static function availablekernels()
    {
        $assetsInfo = self::$FOGURLRequests->process(
            //'https://fogproject.org/kernels/kernelupdate_datatables_fog2.php'
            // GitHub answers 30 without per_page, and 100 at most.
            'https://api.github.com/repos/FOGProject/fos/releases?per_page=100'
        );

        // Wrapped in `data`, like every list route already is. See
        // OpenAPI::_rawArrayResponse().
        self::$data = [
            'data' => self::kernelOrInitJson(
                json_decode($assetsInfo[0]),
                'kernel'
            )
        ];
    }
    /**
     * Presents the Initrd listing from github
     *
     * @return void
     */
    public static function availableinitrds()
    {
        $assetsInfo = self::$FOGURLRequests->process(
            //'https://fogproject.org/kernels/kernelupdate_datatables_fog2.php'
            // GitHub answers 30 without per_page, and 100 at most.
            'https://api.github.com/repos/FOGProject/fos/releases?per_page=100'
        );

        // Wrapped in `data`, like every list route already is. See
        // OpenAPI::_rawArrayResponse().
        self::$data = [
            'data' => self::kernelOrInitJson(
                json_decode($assetsInfo[0]),
                'initrd'
            )
        ];
    }
    /**
     * Return node's log files.
     *
     * @return void
     */
    public static function logfiles($id)
    {
        $node = new StorageNode($id);
        // A missing node read as 200 with an empty body. GH-1952.
        if (self::_refuseHidden('storagenode', $id) || !$node->isValid()) {
            self::setErrorMessage(
                _('Not found'),
                HTTPResponseCodes::HTTP_NOT_FOUND
            );
        }
        self::$data = $node->get('logfiles');
    }
    /**
     * Return node's image files.
     *
     * @return void
     */
    public static function imagefiles($id)
    {
        self::$data = (new StorageNode($id))->get('images');
    }
    /**
     * Return node's snapin files.
     *
     * @return void
     */
    public static function snapinfiles($id)
    {
        self::$data = (new StorageNode($id))->get('snapinfiles');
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
     * Returns this server's own identity facts.
     *
     * Reads .fogsettings.pub, NOT .fogsettings. The latter holds the
     * $SVC_password and $DB_password cleartext credentials and is now 0600
     * root:root; this route reading it directly was the reason it had to be
     * world-readable, which meant every local account on the server could
     * read the database password and the fleet-wide replication FTP one.
     * The installer publishes just these five keys separately so the route
     * keeps working with the secrets shut away.
     *
     * Per server, deliberately, rather than from globalSettings: a storage
     * node serves this route too and its database is the MASTER's, so a
     * table-backed answer would have every node reporting the master's
     * hostname, IP and install type.
     *
     * @return void
     */
    public static function whoami()
    {
        $base = FOG_BASE_DIR . DS;
        $data = false;
        // .fogsettings is still tried, second, for the window where the web
        // tree has been updated but the installer has not been re-run --
        // copybacktrunk.sh and any other web-only deploy produce exactly
        // that. It is unreadable once the installer has run, so this costs
        // nothing on a fully updated server and stops the route going blank
        // on a partially updated one.
        //
        // GH-1120 narrows that safety net once: a server whose web tree is new
        // but whose installer has not re-run still has PRE-rename keys in
        // .fogsettings, which these names no longer match, so the route answers
        // with empty strings until the installer runs. Deliberate -- reading
        // both spellings would mean carrying the retired names in code that
        // exists only to cover a deploy ordering the installer fixes anyway.
        foreach (['.fogsettings.pub', '.fogsettings'] as $file) {
            if (!is_readable($base . $file)) {
                continue;
            }
            $parsed = @parse_ini_file($base . $file);
            if (is_array($parsed)) {
                $data = $parsed;
                break;
            }
        }
        // Answer with empty strings rather than dying when neither file can
        // be read. The old code extract()ed the parse result unchecked, so a
        // missing or unparsable file raised undefined-variable warnings and,
        // on a false return, a TypeError -- a 500 on a route whose whole job
        // is to let a client find out what it is talking to.
        self::$data = [];
        foreach (self::WHOAMI_KEYS as $key) {
            self::$data[$key] = is_array($data) && isset($data[$key])
                ? $data[$key]
                : '';
        }
    }
}
