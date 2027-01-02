<?php
/**
 * The route table of /api/v2.
 *
 * PHP version 7.4+
 *
 * @category V2Routes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Webhook\Endpoints;

/**
 * Every operation of v2, in one table (ADR 0050).
 *
 * The dispatcher matches against all(), and V2OpenAPI describes all(), so a
 * route cannot exist without its document.
 *
 * Each entry names the v1 route it replaces. The permission, the token scope
 * and the site boundary come from that name.
 *
 * @category V2Routes
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Routes extends FOGBase
{
    /**
     * The core classes by resource group: group => class => path segment.
     *
     * The groups are the ones the freeze rule of ADR 0050 counts. A core
     * class that is in none of them has no v2 route, and
     * tests/api-v2-routes.test.php fails.
     */
    const CLASSES = [
        'tasks' => [
            'task' => 'tasks',
            'tasklog' => 'task-logs',
            'taskstate' => 'task-states',
            'tasktype' => 'task-types',
            'scheduledtask' => 'scheduled-tasks',
            'multicastsession' => 'multicast-sessions',
            'filedeletequeue' => 'file-deletions',
            'nodefailure' => 'node-failures',
        ],
        'groups' => [
            'group' => 'groups',
        ],
        'hosts' => [
            'host' => 'hosts',
            'inventory' => 'inventories',
            'macaddressassociation' => 'mac-address-associations',
            'hostautologout' => 'host-auto-logouts',
            'hostfactstate' => 'host-fact-states',
            'hostsoftware' => 'host-software',
            'hostdirectory' => 'host-directories',
            'hostnetwork' => 'host-networks',
            'hostprinter' => 'host-printers',
            'hostspooler' => 'host-spoolers',
            'hostusersession' => 'host-user-sessions',
            'powermanagement' => 'power-management-entries',
            'agentwake' => 'agent-wakes',
        ],
        'images' => [
            'image' => 'images',
            'imageassociation' => 'image-associations',
            'imagepartitiontype' => 'image-partition-types',
            'imagetype' => 'image-types',
            'os' => 'operating-systems',
            'architecture' => 'architectures',
        ],
        'snapins' => [
            'snapin' => 'snapins',
            'snapinassociation' => 'snapin-associations',
            'snapingroupassociation' => 'snapin-group-associations',
            'snapinjob' => 'snapin-jobs',
            'snapintask' => 'snapin-tasks',
        ],
        'printers' => [
            'printer' => 'printers',
            'printerassociation' => 'printer-associations',
        ],
        'modules' => [
            'module' => 'modules',
            'moduleassociation' => 'module-associations',
        ],
        'storage' => [
            'storagegroup' => 'storage-groups',
            'storagenode' => 'storage-nodes',
            'syncpath' => 'sync-paths',
            'syncpathassociation' => 'sync-path-associations',
        ],
        'software' => [
            'software' => 'software',
            'softwareassociation' => 'software-associations',
            'groupsoftwareassociation' => 'group-software-associations',
            'softwarestatus' => 'software-statuses',
            'bundle' => 'bundles',
            'bundleitem' => 'bundle-items',
            'bundleassociation' => 'bundle-associations',
            'groupbundleassociation' => 'group-bundle-associations',
            'hardwaremodelbundleassociation' => 'hardware-model-bundle-associations',
        ],
        'hardware' => [
            'hardwaremanufacturer' => 'hardware-manufacturers',
            'hardwaremanufactureralias' => 'hardware-manufacturer-aliases',
            'hardwaremodel' => 'hardware-models',
            'hardwaremodelrule' => 'hardware-model-rules',
            'hardwaremodelimageassociation' => 'hardware-model-image-associations',
        ],
        'users' => [
            'user' => 'users',
            'usergroup' => 'user-groups',
            'role' => 'roles',
            'rolepermission' => 'role-permissions',
            'site' => 'sites',
            'usertracking' => 'user-tracking-entries',
        ],
        'boot' => [
            'ipxe' => 'ipxe-entries',
            'keysequence' => 'key-sequences',
            'pxemenuoptions' => 'pxe-menu-options',
            'regprofile' => 'registration-profiles',
        ],
        'server' => [
            'setting' => 'settings',
            'plugin' => 'plugins',
            'hookevent' => 'hook-events',
            'notifyevent' => 'notify-events',
            'history' => 'history-entries',
            'oui' => 'ouis',
        ],
    ];
    /**
     * The join tables that are no resource: a row holds only its two ids, so
     * a list on a parent says all of it. Class => the class and the list. The
     * table leaves them out by not naming them, and tests/api-v2-routes.test.php
     * holds it to this list.
     */
    const LIST_ONLY = [
        'groupassociation' => ['group', 'hostIds'],
        'usergroupmember' => ['usergroup', 'userIds'],
        'roleusergroupassociation' => ['usergroup', 'roleIds'],
        'roleuserassociation' => ['role', 'userIds'],
        'multicastsessionassociation' => ['multicastsession', 'taskIds'],
    ];
    /**
     * The join tables whose rows hold data of their own, but whose link a
     * list on a parent writes. The resource changes only that data, so it has
     * no create and no delete, and its two ids are read-only.
     */
    const LINKED_BY_LIST = [
        'macaddressassociation',
        'snapinassociation',
        'printerassociation',
        'imageassociation',
        'snapingroupassociation',
    ];
    /**
     * The group of a class a plugin adds.
     */
    const PLUGIN_GROUP = 'plugins';
    /**
     * The classes whose rows are a fixed list in the code of FOG, so a client
     * makes and deletes none of them. A new client module does nothing, and
     * the hosts lose the links of a deleted one (#4044).
     */
    const FIXED_LIST = ['module'];
    /**
     * Where the class of a plugin lives. A plugin class can then never take a
     * path that core adds later.
     */
    const PLUGIN_PREFIX = '/ext/';
    /**
     * The classes v1 reads and writes but never creates
     * (RouteEntityWrite::assertCreatable()).
     */
    const NOT_CREATED = ['task', 'hostdirectory'];
    /**
     * The action sub-resources: v2 path => class, v1 route, operation and the
     * reason no resource fits. Every other operation is a resource.
     *
     * `secret` marks an action whose answer holds a secret.
     */
    const ACTIONS = [
        '/tasks/{id}/actions/cancel' => [
            'class' => 'task', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'A cancel keeps the task and moves it to a final state. It also cancels the snapin job and frees the multicast session, so it is not a write of stateId.',
        ],
        '/multicast-sessions/{id}/actions/cancel' => [
            'class' => 'multicastsession', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'It cancels the tasks of every host in the session.',
        ],
        '/snapin-jobs/{id}/actions/cancel' => [
            'class' => 'snapinjob', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'It cancels every snapin task of the job.',
        ],
        '/snapin-tasks/{id}/actions/cancel' => [
            'class' => 'snapintask', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'It can also finish the job the task belongs to.',
        ],
        '/file-deletions/{id}/actions/cancel' => [
            'class' => 'filedeletequeue', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'The row stays, in the canceled state.',
        ],
        '/hosts/{id}/actions/cancel-task' => [
            'class' => 'host', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'It cancels the active task of the host, whatever its id is.',
        ],
        '/groups/{id}/actions/cancel-tasks' => [
            'class' => 'group', 'route' => 'cancel', 'op' => 'cancel',
            'why' => 'It cancels the active task of every host of the group in one step.',
        ],
        '/webhooks/{id}/actions/test' => [
            'class' => 'webhookendpoint', 'route' => 'webhooktest', 'op' => 'test',
            'why' => 'It sends a test event to this webhook only. The server makes the event and the delivery, so a client has no fields to give. The answer is the delivery.',
        ],
        '/webhooks/{id}/actions/rotate-secret' => [
            'class' => 'webhookendpoint', 'route' => 'webhookrotate', 'op' => 'rotateSecret', 'secret' => true,
            'why' => 'The server makes a new signing secret, so a client has no fields to give. It is shown in this answer only. The old secret signs too for 24 hours. Never send this request again without the same Idempotency-Key: a second rotation drops the secret the receiver holds and ends those 24 hours.',
        ],
        '/webhook-deliveries/{id}/actions/redeliver' => [
            'class' => 'webhookdelivery', 'route' => 'webhookredeliver', 'op' => 'redeliver',
            'why' => 'It puts a finished delivery back in the queue and starts the retries again. The answer is a 409 when the delivery is still pending.',
        ],
        '/images/{id}/actions/verify' => [
            'class' => 'image', 'route' => 'imageverify', 'op' => 'verify',
            'why' => 'It asks every storage node that holds the image to check its copy. The rows of /image-verifications show the results.',
        ],
        '/images/{id}/actions/read-wim' => [
            'class' => 'image', 'route' => 'imagewim', 'op' => 'readWim',
            'why' => 'It opens the image.wim in the folder of the image on the storage node, and lists its editions. The server stores none of them, so they are no object to read. It needs the edit permission. The answer is a 409 when the file cannot be used.',
        ],
        '/images/{id}/actions/import-wim' => [
            'class' => 'image', 'route' => 'imagewimimport', 'op' => 'importWim',
            'why' => 'It reads the applied size and the architecture from the file, so a write of the fields would not do. The image can deploy after a storage node has verified the file. When the file changes before that, the image needs a new import. The answer is a 409 when the file or the image is not ready.',
        ],
        '/images/{id}/actions/create-wim-edition' => [
            'class' => 'image', 'route' => 'imagewimedition', 'op' => 'createWimEdition',
            'why' => 'It makes another image of one index of the WIM file of this image. The new image has no files of its own, so a create of /images would not do. It needs the create and the edit permission. Only a unicast deploy can use the new image. The answer is a 409 when the file or the image is not ready, or when the name is used.',
        ],
        '/images/{id}/actions/preview-engine' => [
            'class' => 'image', 'route' => 'imageengine', 'op' => 'previewEngine',
            'why' => 'It asks every enabled storage node if it holds data of the image. The server stores no answer, so it is no object to read. While FOG deletes the data of the image, `job` has the progress and no storage node is asked. It needs the edit permission. With the delete permission too, it names what a change with `deleteData` deletes.',
        ],
        '/images/{id}/actions/change-engine' => [
            'class' => 'image', 'route' => 'imageenginechange', 'op' => 'changeEngine',
            'why' => 'It resets the capture settings, revokes the boot PINs and ends open transfers, so a write of the engine field would not do. An image with data needs `deleteData`: FOG then deletes its files and its archived generations first, and the answer is a 202. That needs the edit and the delete permission. The answer is a 409 when the image has data and `deleteData` is not true, is in use, or changed after the preview.',
        ],
        '/images/{id}/actions/retry-engine-change' => [
            'class' => 'image', 'route' => 'imageengineretry', 'op' => 'retryEngineChange',
            'why' => 'It starts a stopped delete of the files again, also of files that came back, so a write of a field would not do. It needs the edit and the delete permission. The answer is a 409 when the change is not stopped.',
        ],
        '/images/{id}/actions/cancel-engine-change' => [
            'class' => 'image', 'route' => 'imageenginecancel', 'op' => 'cancelEngineChange',
            'why' => 'It ends the delete of the files. When files are gone already, the image keeps its engine and waits for a new capture. The answer is a 409 when a delete runs at this moment, or when no change is there.',
        ],
        '/images/{id}/actions/move-to-pool' => [
            'class' => 'image', 'route' => 'imagepoolmove', 'op' => 'moveToPool',
            'why' => 'FOG copies the files to another storage pool of the same storage node, changes the pool, and then removes the old files, so a write of a field would not do. Until the image is in its new pool, this storage node cannot deploy or capture it. The archived generations stay in the old pool. The answer is a 409 when the image cannot move now, also when it moves already.',
        ],
        '/images/{id}/actions/retry-pool-move' => [
            'class' => 'image', 'route' => 'imagepoolretry', 'op' => 'retryPoolMove',
            'why' => 'It starts a stopped move from the beginning. The answer is a 409 when no move is there, or when it is not stopped.',
        ],
        '/images/{id}/actions/cancel-pool-move' => [
            'class' => 'image', 'route' => 'imagepoolcancel', 'op' => 'cancelPoolMove',
            'why' => 'The image stays in the pool that it uses now, and FOG deletes no more files. The answer names the folders where files can stay. It is a 409 when no move is there, or when FOG works on the files at this moment.',
        ],
        '/plugins/{id}/actions/install' => [
            'class' => 'plugin', 'route' => 'pluginInstall', 'op' => 'install',
            'why' => 'It runs the schema steps of the plugin. A write of the installed field would not.',
        ],
        '/agent-enrollments/{id}/actions/approve' => [
            'class' => 'agentenrollment', 'route' => 'agentenrollmentdecide', 'op' => 'approve',
            'why' => 'It signs the request of the agent and binds its key to the host. `hostId` selects the host of a request that has none. The answer is a 409 when the request is not pending, when it has no host and the body names none, or when that host cannot be selected.',
        ],
        '/agent-enrollments/{id}/actions/deny' => [
            'class' => 'agentenrollment', 'route' => 'agentenrollmentdecide', 'op' => 'deny',
            'why' => 'It refuses enrollment requests with this key while the row is denied. The answer is a 409 when the request is not pending.',
        ],
        '/agent-enrollments/{id}/actions/allow-again' => [
            'class' => 'agentenrollment', 'route' => 'agentenrollmentdecide', 'op' => 'allowAgain',
            'why' => 'Returns the reviewed denial to Pending for manual approval. The decision version must match the denied row.',
        ],
        '/hosts/{id}/actions/remove-agent-seat' => [
            'class' => 'host', 'route' => 'agentseatremove', 'op' => 'removeAgentSeat',
            'why' => 'The certificate of that agent stops at once, and the agent has to enroll again. A seat has no id: the host and the operating system name it.',
        ],
    ];
    /**
     * The classes v1 serves by fixed routes: class => its group, its path and
     * the v1 route of each operation, which gives the permission. V2Service
     * holds their fields and their writes.
     *
     * `secret` names the operations whose answer holds a secret, as the key of
     * the same name does in ACTIONS. The stored answer of an
     * Idempotency-Key is then encrypted (Idempotency, SECRETS).
     */
    const SERVICES = [
        'webhookendpoint' => [
            'group' => 'webhooks',
            'path' => 'webhooks',
            'routes' => [
                'list' => 'webhooklist', 'get' => 'webhookget', 'create' => 'webhookcreate',
                'replace' => 'webhookupdate', 'patch' => 'webhookupdate', 'delete' => 'webhookdelete',
            ],
            'secret' => ['create'],
        ],
        'webhookdelivery' => [
            'group' => 'webhooks',
            'path' => 'webhook-deliveries',
            'routes' => ['list' => 'webhookdeliveries', 'get' => 'webhookdeliveries'],
        ],
        'webhookattempt' => [
            'group' => 'webhooks',
            'path' => 'webhook-attempts',
            'routes' => ['list' => 'webhookdeliveries', 'get' => 'webhookdeliveries'],
        ],
        'webhookevent' => [
            'group' => 'webhooks',
            'path' => 'webhook-events',
            'routes' => ['list' => 'webhookdeliveries', 'get' => 'webhookdeliveries'],
        ],
        'imagearchive' => [
            // The delete answers 202: the image service removes the row.
            'deletesLater' => true,
            'group' => 'images',
            'path' => 'image-generations',
            'routes' => [
                'list' => 'imagegenerations', 'get' => 'imagegenerations',
                'replace' => 'imagegenerationupdate', 'patch' => 'imagegenerationupdate',
                'delete' => 'imagegenerationdelete',
            ],
        ],
        'imagerestore' => [
            'group' => 'images',
            'path' => 'image-restores',
            'routes' => ['list' => 'imagegenerations', 'get' => 'imagegenerations', 'create' => 'imagerestore'],
        ],
        'imageverification' => [
            'group' => 'images',
            'path' => 'image-verifications',
            'routes' => ['list' => 'imageintegrity', 'get' => 'imageintegrity'],
        ],
        'bootpin' => [
            // Only the web page lists the PINs, so v2 has no read. The create
            // serves multicastsessionpin too, which has the same permission.
            'group' => 'boot',
            'path' => 'boot-pins',
            'routes' => ['create' => 'imagepin', 'delete' => 'bootpinrevoke'],
            'secret' => ['create'],
        ],
        'agentenrolltoken' => [
            'group' => 'agents',
            'path' => 'agent-tokens',
            'routes' => ['list' => 'agenttokens', 'create' => 'agenttokenmint', 'delete' => 'agenttokenrevoke'],
            'secret' => ['create'],
        ],
        'agentenrollment' => [
            // Pending by default, with a Denied view (V2Scope::where()).
            'group' => 'agents',
            'path' => 'agent-enrollments',
            'routes' => ['list' => 'agentenrollments'],
        ],
    ];
    /**
     * What the document adds to a noun to name the schemas of a class. ''
     * is the object itself. Issued is the one answer that holds its secret.
     */
    const NOUN_SUFFIXES = ['', 'List', 'Create', 'Replace', 'Patch', 'TaskStart', 'Field', 'SortField', 'Issued'];
    /**
     * The kinds of value a filter takes, and the operators of each besides the
     * equal test. The document has a <Kind>Filter and a <Kind>FilterOperators
     * for each, and no class may take those names. A Name is a value of
     * V2Entity::NAMED, and a Day is a date with no time.
     */
    const FILTER_KINDS = [
        'Text' => ['gt', 'gte', 'lt', 'lte', 'ne', 'like'],
        'Integer' => ['gt', 'gte', 'lt', 'lte', 'ne'],
        'Boolean' => ['ne'],
        'Name' => ['ne'],
        'Date' => ['gt', 'gte', 'lt', 'lte', 'ne'],
        'Day' => ['gt', 'gte', 'lt', 'lte', 'ne'],
    ];
    /**
     * The names of the webhook events in the document, besides the two of
     * each event (eventName()). No class may take them.
     */
    const EVENT_SCHEMAS = ['Event', 'WebhookEventType', 'WebhookSubscription'];
    /**
     * The method of each operation on a class, and whether its path has an id.
     */
    const OPERATIONS = [
        'list' => ['GET', false],
        'get' => ['GET', true],
        'create' => ['POST', false],
        'replace' => ['PUT', true],
        'patch' => ['PATCH', true],
        'delete' => ['DELETE', true],
    ];
    /**
     * An id in a path: a whole number above 0, written one way.
     */
    const ID_PATTERN = '[1-9][0-9]{0,18}';
    /**
     * What the table was built from. A change builds it again (see _fresh()).
     *
     * @var array|null
     */
    private static $_source = null;
    /**
     * The table of all(), or null until it is built.
     *
     * @var array<int, array{method: string, path: string, route: string, class: string, op: string, group: string, secret: bool}>|null
     */
    private static $_all = null;
    /**
     * The table of groups(), or null until it is built.
     *
     * @var array|null
     */
    private static $_groups = null;
    /**
     * The compiled table, or null until the first match.
     *
     * @var \FastRoute\Dispatcher|null
     */
    private static $_dispatcher = null;
    /**
     * The noun of each routed class, or null until it is built.
     *
     * @var array|null
     */
    private static $_nouns = null;
    /**
     * Every schema name those nouns take, as keys.
     *
     * @var array
     */
    private static $_schemaNames = [];
    /**
     * Every operation: a list of method, path, v1 route name, class,
     * operation, group and whether the answer holds a secret. Built once for a
     * request.
     *
     * @return array<int, array{method: string, path: string, route: string, class: string, op: string, group: string, secret: bool}>
     */
    public static function all()
    {
        self::_fresh();

        return self::$_all ?? (self::$_all = self::_build());
    }
    /**
     * Drops the tables when what they were built from changed.
     *
     * A plugin adds its classes and its policies through hooks, and a caller
     * can ask for a path before those hooks are loaded. A table kept from then
     * would miss the plugin for the rest of the request.
     *
     * @return void
     */
    private static function _fresh()
    {
        $source = [
            Route::$validClasses,
            Route::$readOnlyClasses,
            self::$HookManager->listenerCount('API_CLASS_POLICY')
        ];
        if ($source !== self::$_source) {
            self::$_source = $source;
            self::$_all = self::$_groups = self::$_dispatcher = self::$_nouns = null;
        }
    }
    /**
     * Builds the table of all().
     *
     * @return array<int, array{method: string, path: string, route: string, class: string, op: string, group: string, secret: bool}>
     */
    private static function _build()
    {
        $routes = [
            self::_entry('GET', '/openapi', 'openapi', '', 'openapi', 'meta'),
            self::_entry('GET', '/server-information', 'whoami', '', 'serverInformation', 'server')
        ];
        foreach (array_keys(V2PeerExport::KEYS) as $class) {
            $routes[] = self::_entry(
                'GET',
                V2PeerExport::pathOf($class),
                'list',
                $class,
                'peerExport',
                'remote-export'
            );
        }
        $create = Route::createEditClasses();
        $write = Route::writableClasses();
        $kept = array_merge(self::LINKED_BY_LIST, self::FIXED_LIST);
        foreach (self::groups() as $group => $classes) {
            foreach ($classes as $class => $base) {
                $one = $base . '/{id}';
                $routes[] = self::_entry('GET', $base, 'list', $class, 'list', $group);
                $routes[] = self::_entry('GET', $one, 'indiv', $class, 'get', $group);
                if (in_array($class, $create, true)) {
                    if (!in_array($class, self::NOT_CREATED, true) && !in_array($class, $kept, true)) {
                        $routes[] = self::_entry('POST', $base, 'create', $class, 'create', $group);
                    }
                    $routes[] = self::_entry('PUT', $one, 'update', $class, 'replace', $group);
                    $routes[] = self::_entry('PATCH', $one, 'update', $class, 'patch', $group);
                }
                if (in_array($class, $write, true) && !in_array($class, $kept, true)) {
                    $routes[] = self::_entry('DELETE', $one, 'delete', $class, 'delete', $group);
                }
                if ('host' === $class || 'group' === $class) {
                    $routes[] = self::_entry('POST', $one . '/tasks', 'task', $class, 'startTask', $group);
                }
                if ('task' === $class) {
                    $routes[] = self::_entry('GET', $one . '/bios-profile-result', 'indiv', $class, 'getBiosProfileResult', $group);
                }
                if ('storagegroup' === $class) {
                    $routes[] = self::_entry('POST', $one . '/snapin-files', 'uploadSnapinFiles', $class, 'uploadSnapinFiles', $group);
                }
                if ('image' === $class) {
                    $routes[] = self::_entry('GET', $one . '/pools', 'imagepools', $class, 'getPools', $group);
                }
                // The screen of FOS (#4012): a read of the task, so v2 only.
                if ('task' === $class) {
                    $routes[] = self::_entry('GET', $one . '/screen', 'indiv', $class, 'getScreen', $group);
                }
                if ('hardwaremodel' === $class) {
                    $minimums = $one . '/firmware-minimums';
                    $routes[] = self::_entry('GET', $minimums, 'indiv', $class, 'getFirmwareMinimums', $group);
                    $routes[] = self::_entry('POST', $minimums, 'update', $class, 'setFirmwareMinimum', $group);
                    $profiles = $one . '/bios-profiles';
                    $routes[] = self::_entry('GET', $profiles, 'indiv', $class, 'getBiosProfiles', $group);
                    $routes[] = self::_entry('POST', $profiles, 'biosprofileedit', $class, 'saveBiosProfile', $group);
                    $profile = $profiles . '/{profileId}';
                    $routes[] = self::_entry('PATCH', $profile, 'biosprofileedit', $class, 'renameBiosProfile', $group);
                    $routes[] = self::_entry('DELETE', $profile, 'biosprofileedit', $class, 'deleteBiosProfile', $group);
                    $routes[] = self::_entry('POST', $profile . '/revisions', 'biosprofileedit', $class, 'saveBiosProfileRevision', $group);
                    $routes[] = self::_entry('GET', $profile . '/revisions/{revisionId}', 'indiv', $class, 'getBiosProfileRevision', $group);
                    $routes[] = self::_entry('GET', $one . '/bios-profile-observations', 'indiv', $class, 'listBiosProfileObservations', $group);
                }
                $routes = array_merge($routes, self::_actions($class, $group));
            }
        }
        foreach (self::SERVICES as $class => $service) {
            foreach ($service['routes'] as $op => $route) {
                list($method, $hasId) = self::OPERATIONS[$op];
                $path = '/' . $service['path'] . ($hasId ? '/{id}' : '');
                $secret = in_array($op, $service['secret'] ?? [], true);
                $routes[] = self::_entry($method, $path, $route, $class, $op, $service['group'], $secret);
            }
            $routes = array_merge($routes, self::_actions($class, $service['group']));
        }
        foreach (V2LiveList::LISTS as $route => $list) {
            $routes[] = self::_entry('GET', $list['path'], $route, $list['class'], 'liveList', $list['group']);
        }

        return $routes;
    }
    /**
     * The entries of the actions of one class.
     *
     * @param string $class The lowercased class.
     * @param string $group Its resource group.
     *
     * @return array
     */
    private static function _actions($class, $group)
    {
        $routes = [];
        foreach (self::ACTIONS as $path => $action) {
            if ($action['class'] === $class) {
                $routes[] = self::_entry('POST', $path, $action['route'], $class, $action['op'], $group, isset($action['secret']));
            }
        }

        return $routes;
    }
    /**
     * The operations of a class.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function operations($class)
    {
        $ops = [];
        foreach (self::all() as $route) {
            if ($route['class'] === $class) {
                $ops[] = $route['op'];
            }
        }

        return $ops;
    }
    /**
     * Whether a caller can get the ETag of an object of a class. Only a read
     * of one object gives it first.
     *
     * @param string $class The lowercased class.
     *
     * @return bool
     */
    public static function hasTag($class)
    {
        return in_array('get', self::operations($class), true);
    }
    /**
     * The routed classes by group, plugin classes included: group => class
     * => path.
     *
     * @return array
     */
    public static function groups()
    {
        self::_fresh();

        return self::$_groups ?? (self::$_groups = self::_buildGroups());
    }
    /**
     * Builds the table of groups().
     *
     * @return array
     */
    private static function _buildGroups()
    {
        $valid = (array)Route::$validClasses;
        $groups = [];
        $seen = [];
        foreach (self::CLASSES as $group => $classes) {
            foreach ($classes as $class => $segment) {
                $seen[$class] = true;
                if (in_array($class, $valid, true)) {
                    $groups[$group][$class] = '/' . $segment;
                }
            }
        }
        $plugin = [];
        foreach ($valid as $class) {
            $class = strtolower((string)$class);
            if (!isset($seen[$class]) && !isset(Authorization::API_CLASS_ENTITIES[$class])) {
                $plugin[] = $class;
            }
        }
        foreach (self::_pluginSegments($plugin) as $class => $segment) {
            $groups[self::PLUGIN_GROUP][$class] = self::PLUGIN_PREFIX . $segment;
        }

        return $groups;
    }
    /**
     * The path segment of each plugin class: the plural of its name, or the
     * v2Path it declares through API_CLASS_POLICY.
     *
     * No class takes the segment of another. A default wins over a
     * declaration, so a new plugin cannot move the path of an installed one.
     *
     * @param array $classes The lowercased classes.
     *
     * @return array class => segment, in the order of $classes
     */
    private static function _pluginSegments(array $classes)
    {
        $defaults = [];
        $sorted = array_unique($classes);
        sort($sorted);
        foreach ($sorted as $class) {
            $segment = V2Name::segment(self::_declaredName($class));
            $defaults[$class] = in_array($segment, $defaults, true) ? $class : $segment;
        }
        $out = $defaults;
        foreach ($sorted as $class) {
            $declared = Route::apiClassPolicy($class)['v2Path'];
            if ('' === $declared || $declared === $defaults[$class]) {
                continue;
            }
            if (!V2Name::isSegment($declared)
                || in_array($declared, $defaults, true)
                || in_array($declared, $out, true)
            ) {
                error_log(
                    sprintf(
                        'FOG API v2: the v2Path of %s is not used: %s is not kebab-case, or another class has it.',
                        $class,
                        json_encode($declared)
                    )
                );
                continue;
            }
            $out[$class] = $declared;
        }

        return array_replace(array_flip(array_unique($classes)), $out);
    }
    /**
     * The name of a class as its file declares it. The route name is in
     * lowercase, so it has no word breaks.
     *
     * @param string $class The lowercased class.
     *
     * @return string The route name when no such class loads.
     */
    private static function _declaredName($class)
    {
        try {
            return (new \ReflectionClass(self::qualify($class)))->getShortName();
        } catch (\ReflectionException $e) {
            return $class;
        }
    }
    /**
     * The path of a class, or '' when it has none.
     *
     * @param string $class The lowercased class.
     *
     * @return string
     */
    public static function pathOf($class)
    {
        if (isset(self::SERVICES[$class])) {
            return '/' . self::SERVICES[$class]['path'];
        }
        foreach (self::groups() as $classes) {
            if (isset($classes[$class])) {
                return $classes[$class];
            }
        }

        return '';
    }
    /**
     * The noun of a routed class, which the document names its schemas and
     * operations by. A plugin class starts with Ext: /ext/ keeps a plugin
     * path apart from every core path, and the noun must keep that apart too.
     *
     * @param string $class The lowercased class.
     *
     * @return string '' when the class has no path.
     */
    public static function noun($class)
    {
        self::_fresh();
        if (null === self::$_nouns) {
            self::_buildNouns();
        }

        return self::$_nouns[$class] ?? '';
    }
    /**
     * The noun of a class in snake_case, which names it in a not-found code:
     * image_generation. A join table with no path has no noun, so its class
     * name gives the words.
     *
     * @param string $class The lowercased class.
     *
     * @return string
     */
    public static function codeName($class)
    {
        $noun = self::noun($class);
        if ('' === $noun) {
            $noun = self::_declaredName($class);
        }

        return strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', $noun));
    }
    /**
     * Whether a name is a schema of a class, so nothing else may take it.
     *
     * @param string $name The name.
     *
     * @return bool
     */
    public static function isSchemaName($name)
    {
        self::noun('');

        return isset(self::$_schemaNames[$name]);
    }
    /**
     * The schema of a webhook event body: host.created is EventHostCreated.
     * Its `data` is the same name and Data.
     *
     * @param string $wire The wire name.
     *
     * @return string
     */
    public static function eventName($wire)
    {
        return 'Event' . V2Name::pascal(str_replace('.', '-', $wire));
    }
    /**
     * Gives each routed class a noun that no other class has, nor a schema
     * name that another noun takes.
     *
     * Core classes go first, so core always wins. Plugin classes follow in
     * sorted order, and a later one that wants a taken name gets a number.
     *
     * @return void
     */
    private static function _buildNouns()
    {
        $paths = [];
        foreach (self::groups() as $group => $classes) {
            if (self::PLUGIN_GROUP !== $group) {
                $paths += $classes;
            }
        }
        foreach (self::SERVICES as $class => $service) {
            $paths[$class] = '/' . $service['path'];
        }
        $plugins = self::groups()[self::PLUGIN_GROUP] ?? [];
        ksort($plugins);
        self::$_nouns = self::$_schemaNames = [];
        foreach (array_keys(self::FILTER_KINDS) as $kind) {
            self::$_schemaNames[$kind . 'Filter'] = self::$_schemaNames[$kind . 'FilterOperators'] = true;
        }
        foreach (array_merge(self::EVENT_SCHEMAS, V2OpenAPI::BIOS_PROFILE_SCHEMAS) as $name) {
            self::$_schemaNames[$name] = true;
        }
        // The live lists have no class, so their names are taken here.
        foreach (V2LiveList::LISTS as $list) {
            self::$_schemaNames += self::_namesOf($list['schema']);
        }
        foreach (array_merge(Endpoints::WIRE_NAMES, [Endpoints::TEST_WIRE]) as $wire) {
            $name = self::eventName($wire);
            self::$_schemaNames[$name] = self::$_schemaNames[$name . 'Data'] = true;
        }
        foreach ($paths + $plugins as $class => $path) {
            $prefix = 0 === strpos($path, self::PLUGIN_PREFIX) ? 'Ext' : '';
            $wanted = $prefix . V2Name::noun((string)substr((string)strrchr($path, '/'), 1));
            $noun = $wanted;
            for ($i = 2; array_intersect_key(self::_namesOf($noun), self::$_schemaNames); $i++) {
                $noun = $wanted . $i;
            }
            if ($noun !== $wanted) {
                error_log(
                    sprintf(
                        'FOG API v2: the name %s of %s is taken, so its schemas are named %s.',
                        $wanted,
                        $class,
                        $noun
                    )
                );
            }
            self::$_nouns[$class] = $noun;
            self::$_schemaNames += self::_namesOf($noun);
        }
    }
    /**
     * The schema names of a noun, as keys.
     *
     * @param string $noun The noun.
     *
     * @return array
     */
    private static function _namesOf($noun)
    {
        $names = [];
        foreach (self::NOUN_SUFFIXES as $suffix) {
            $names[$noun . $suffix] = true;
        }

        return $names;
    }
    /**
     * Finds the operation of a request.
     *
     * An id is a whole number above 0, written one way: `07` is no path.
     *
     * @param string $method The HTTP method.
     * @param string $path   The path after /api/v2.
     *
     * @return array [the entry or null, the id, the methods of the path]
     */
    public static function match($method, $path)
    {
        self::_fresh();
        if (null === self::$_dispatcher) {
            self::$_dispatcher = Route::newDispatcher(
                static function (\FastRoute\RouteCollector $r) {
                    foreach (self::all() as $route) {
                        $r->addRoute(
                            $route['method'],
                            preg_replace('/\{(id|profileId|revisionId)\}/', '{${1}:' . self::ID_PATTERN . '}', $route['path']),
                            $route
                        );
                    }
                }
            );
        }
        // The pattern of FastRoute ends at `$`, which allows a last newline.
        if ("\n" === substr($path, -1)) {
            return [null, 0, []];
        }
        $found = self::$_dispatcher->dispatch('HEAD' === $method ? 'GET' : $method, $path);
        if (\FastRoute\Dispatcher::FOUND === $found[0]) {
            $route = $found[1];
            foreach (['profileId', 'revisionId'] as $parameter) {
                if (isset($found[2][$parameter])) {
                    $route[$parameter] = (int)$found[2][$parameter];
                }
            }
            return [$route, (int)($found[2]['id'] ?? 0), []];
        }
        $allowed = [];
        if (\FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $found[0]) {
            foreach ($found[1] as $verb) {
                $allowed[$verb] = self::$_dispatcher->dispatch($verb, $path)[1];
            }
        }

        return [null, 0, $allowed];
    }
    /**
     * One entry of all().
     *
     * @param string $method The HTTP method.
     * @param string $path   The path after /api/v2.
     * @param string $route  The v1 route name.
     * @param string $class  The class, or ''.
     * @param string $op     The operation.
     * @param string $group  The resource group.
     * @param bool   $secret Whether the answer holds a secret.
     *
     * @return array
     */
    private static function _entry($method, $path, $route, $class, $op, $group, $secret = false)
    {
        return compact('method', 'path', 'route', 'class', 'op', 'group', 'secret');
    }
}
