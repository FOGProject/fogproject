<?php
/**
 * A plugin declares the policy of a REST class it adds (API_CLASS_POLICY).
 *
 * WHY: a plugin class that matches no permission node falls to
 * 'unmapped.<class>' (only a '*' holder passes) and logs "API class is not
 * mapped to a permission node" on EVERY request. The LDAP and OIDC plugins
 * add three such classes on purpose, so the log carried three lines per
 * request (fog-plugins#56). A plugin can now say what it means:
 *
 *   adminOnly      a permission no role can hold, and no log line.
 *   readDeleteOnly create, update, join and import answer 405. List, get,
 *                  search, count, names, ids and delete still work.
 *
 * A class that declares nothing keeps the old fallback, warning included.
 *
 * Each case goes through the real router: defineRoutes() builds the table
 * and runMatches() runs the permission gate and the refusal handler, the
 * way the dispatcher does. DB-free: FogTestHarness::fakeDb().
 *
 * Usage: php tests/api-class-policy.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;
use FOG\Base\Hook;
use FOG\Base\HookManager;
use FOG\Items\User;
use FOG\Router\OpenAPI;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-class-policy');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * A plugin's hook: three classes, three policies, and one that says nothing.
 */
class PolicyPluginHook extends Hook
{
    public $name = 'PolicyPluginHook';
    public $description = 'test double';
    public $active = true;

    /**
     * Declares the policies.
     *
     * @param mixed $arguments the policy map
     *
     * @return void
     */
    public function declarePolicy($arguments)
    {
        $arguments['policies']['plugadmin'] = ['adminOnly' => true];
        $arguments['policies']['plugledger'] = [
            'adminOnly' => true,
            'readDeleteOnly' => true
        ];
        $arguments['policies']['plugreadonlywrites'] = [
            'readDeleteOnly' => true
        ];
        // A core class. The seam must ignore it.
        $arguments['policies']['host'] = [
            'adminOnly' => true,
            'readDeleteOnly' => true
        ];
        // A truthy string is not a declaration.
        $arguments['policies']['plugloose'] = ['adminOnly' => 'yes'];
    }
}

$hooks = new HookManager();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);
FogTestHarness::setStatic('Route', '_classPolicies', null);
FogTestHarness::setStatic('Route', '_classPoliciesListeners', null);
FogTestHarness::setStatic('Authorization', '_registry', null);

$errorLog = tempnam(sys_get_temp_dir(), 'fog-policy-log-');
ini_set('error_log', $errorLog);
$logged = function () use ($errorLog) {
    clearstatcache();
    return (string)file_get_contents($errorLog);
};
$clearLog = function () use ($errorLog) {
    file_put_contents($errorLog, '');
};

$plugin = ['plugadmin', 'plugledger', 'plugreadonlywrites', 'plugundeclared', 'plugloose'];
FogTestHarness::setStatic(
    'Route',
    'validClasses',
    array_merge((array)Route::$validClasses, $plugin)
);

// ---------------------------------------------------- before any declaration

// Boot builds the policy before a plugin hook registers. A late listener
// must still be seen (the memo is keyed on the listener count).
$t->check(
    'before the hook registers, no class has a policy',
    false === Route::apiClassPolicy('plugadmin')['adminOnly']
);
$hook = new PolicyPluginHook();
$hooks->register('API_CLASS_POLICY', [$hook, 'declarePolicy']);
$t->check(
    'a listener that registers late is seen',
    true === Route::apiClassPolicy('plugadmin')['adminOnly']
);

// ------------------------------------------------------------- permissions

$clearLog();
$t->check(
    'a declared admin-only class resolves to the admin-only permission',
    'adminonly.plugadmin' === Authorization::resolveApiPermission('list', 'plugadmin')
);
$t->check(
    'and so does a write route of it',
    'adminonly.plugledger' === Authorization::resolveApiPermission('delete', 'plugledger')
);
$t->check(
    'a declared admin-only class logs no warning',
    '' === $logged()
);
$clearLog();
$t->check(
    'an undeclared plugin class is still admin-only',
    'unmapped.plugundeclared' === Authorization::resolveApiPermission('list', 'plugundeclared')
);
$t->check(
    'and still logs the warning',
    false !== strpos($logged(), 'API class is not mapped to a permission node: plugundeclared')
);
$clearLog();
$t->check(
    'adminOnly must be boolean true: a truthy string is not a declaration',
    'unmapped.plugloose' === Authorization::resolveApiPermission('list', 'plugloose')
);
$t->check(
    'a class that is read-delete-only but not admin-only keeps the unmapped fallback',
    'unmapped.plugreadonlywrites' === Authorization::resolveApiPermission('list', 'plugreadonlywrites')
);
$t->check(
    'a core class cannot be redeclared: host.view is unchanged',
    'host.view' === Authorization::resolveApiPermission('list', 'host')
        && false === Route::apiClassPolicy('host')['adminOnly']
        && false === Route::apiClassPolicy('host')['readDeleteOnly']
);

// No role can hold the sentinel.
$perm = 'adminonly.plugadmin';
$refused = false;
try {
    Authorization::assertCanGrant($perm);
} catch (\Exception $e) {
    $refused = true;
}
$t->check('assertCanGrant refuses the admin-only permission', $refused);
$t->check(
    'the registry has no admin-only node',
    !isset(Authorization::registry()['adminonly'])
);
// A plugin that registers the node anyway does not make it grantable.
$greedy = new class extends Hook {
    public $name = 'GreedyHook';
    public $description = 'test double';
    public $active = true;

    public function grab($arguments)
    {
        $arguments['registry']['adminonly'] = ['plugadmin'];
    }
};
$hooks->register('PERMISSION_REGISTRY_DATA', [$greedy, 'grab']);
FogTestHarness::setStatic('Authorization', '_registry', null);
$t->check(
    'a plugin cannot register the admin-only node',
    !isset(Authorization::registry()['adminonly'])
);
$refused = false;
try {
    Authorization::assertCanGrant($perm);
} catch (\Exception $e) {
    $refused = true;
}
$t->check('and assertCanGrant still refuses the permission', $refused);

// ------------------------------------------------------------ the router

$actor = (new User())->set('id', 7)->set('name', 'policy-test');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $actor);
}
$define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
$define->setAccessible(true);
$router = Route::newDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);

/**
 * Dispatch one request, run the gate and the handler, answer the status.
 *
 * @param string $method the verb
 * @param string $uri    the path
 * @param array  $perms  the account's permissions
 *
 * @return string "NOROUTE", "FOUND <route name>" (an admin GET or DELETE
 *                stops there: the handler needs a model), or "STATUS <n>"
 */
$request = function ($method, $uri, array $perms) use ($router) {
    $_SERVER['REQUEST_METHOD'] = $method;
    $result = $router->dispatch($method, $uri);
    if (\FastRoute\Dispatcher::FOUND !== $result[0]) {
        return \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $result[0]
            ? 'NOROUTE 405'
            : 'NOROUTE 404';
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    $name = $result[1]['name'];
    $params = array_filter(
        $result[2],
        function ($k) {
            return 0 !== strpos((string)$k, 'ignored');
        },
        ARRAY_FILTER_USE_KEY
    );
    $target = $result[1]['target'];
    // The refusal handler is run for real. Every other handler needs a model
    // and a database, so the request stops at the gate for those, which is
    // where the permission is decided.
    if ([Route::class, 'refuseClassWrite'] !== $target) {
        try {
            Route::asValue(
                function () use ($name, $params) {
                    Authorization::requireApiPermission(
                        Authorization::resolveApiPermission($name, $params['class'] ?? ''),
                        $params['class'] ?? '',
                        $params['id'] ?? 0,
                        $name
                    );
                }
            );
        } catch (\Throwable $e) {
            return 'STATUS ' . $e->getCode();
        }
        return 'FOUND ' . $name . ' ' . (is_array($target) ? $target[1] : '?');
    }
    FogTestHarness::setStatic(
        'Route',
        'matches',
        ['target' => $target, 'params' => $params, 'name' => $name]
    );
    try {
        Route::asValue(
            function () {
                Route::runMatches();
            }
        );
    } catch (\Throwable $e) {
        return 'STATUS ' . $e->getCode();
    }
    return 'STATUS 200';
};

$admin = ['*'];
$plain = ['host.view', 'host.create', 'host.edit', 'host.delete', 'settings.view'];

// Declared admin-only (full CRUD): a non-admin is refused, an admin passes.
$clearLog();
$t->check(
    'admin-only class: a non-admin GET list is 403',
    'STATUS 403' === $request('GET', '/plugadmin', $plain)
);
$t->check(
    'admin-only class: a non-admin POST is 403',
    'STATUS 403' === $request('POST', '/plugadmin', $plain)
);
$t->check(
    'admin-only class: an admin GET list reaches the list handler',
    'FOUND list listem' === $request('GET', '/plugadmin', $admin)
);
$t->check(
    'admin-only class: an admin POST reaches create (it is not read-delete-only)',
    'FOUND create create' === $request('POST', '/plugadmin', $admin)
);
$t->check(
    'admin-only class: an admin PUT reaches update',
    'FOUND update edit' === $request('PUT', '/plugadmin/5', $admin)
);
$t->check(
    'admin-only class: no warning was logged by any of those requests',
    '' === $logged()
);

// Declared admin-only and read-delete-only.
$t->check(
    'ledger: a non-admin GET list is 403',
    'STATUS 403' === $request('GET', '/plugledger', $plain)
);
$t->check(
    'ledger: a non-admin DELETE is 403',
    'STATUS 403' === $request('DELETE', '/plugledger/5', $plain)
);
$t->check(
    'ledger: an admin GET list reaches the list handler',
    'FOUND list listem' === $request('GET', '/plugledger', $admin)
);
$t->check(
    'ledger: an admin GET one reaches the get handler',
    'FOUND indiv indiv' === $request('GET', '/plugledger/5', $admin)
);
foreach (['count', 'names', 'ids'] as $read) {
    $t->check(
        "ledger: an admin GET /$read passes the gate",
        "FOUND $read $read" === $request('GET', '/plugledger/' . $read, $admin)
    );
}
$t->check(
    'ledger: an admin GET search passes the gate',
    'FOUND search search' === $request('GET', '/plugledger/search/abc', $admin)
);
$t->check(
    'ledger: an admin DELETE reaches the delete handler',
    'FOUND delete delete' === $request('DELETE', '/plugledger/5', $admin)
);
$t->check(
    'ledger: an admin DELETE by the /delete alias reaches the delete handler',
    'FOUND delete delete' === $request('DELETE', '/plugledger/5/delete', $admin)
);
foreach ([
    ['POST', '/plugledger'],
    ['POST', '/plugledger/create'],
    ['POST', '/plugledger/new'],
    ['PUT', '/plugledger/5'],
    ['PUT', '/plugledger/5/update'],
    ['PUT', '/plugledger/5/edit'],
    ['PUT', '/plugledger/join'],
    ['POST', '/plugledger/join'],
    ['POST', '/plugledger/import']
] as $w) {
    $t->check(
        "ledger: an admin $w[0] $w[1] is 405",
        'STATUS 405' === $request($w[0], $w[1], $admin)
    );
    $t->check(
        "ledger: a non-admin $w[0] $w[1] is 403, not told the route exists",
        'STATUS 403' === $request($w[0], $w[1], $plain)
    );
}
$t->check(
    'ledger: no warning was logged by any of those requests',
    '' === $logged()
);

// Read-delete-only without admin-only: the permission is the unmapped
// fallback (so '*' only), the writes are still refused.
$t->check(
    'read-delete-only alone: an admin POST is 405',
    'STATUS 405' === $request('POST', '/plugreadonlywrites', $admin)
);
$t->check(
    'read-delete-only alone: an admin DELETE still reaches delete',
    'FOUND delete delete' === $request('DELETE', '/plugreadonlywrites/5', $admin)
);

// Undeclared plugin class: admin-only fallback with the warning, full CRUD.
$clearLog();
$t->check(
    'undeclared: a non-admin GET is 403',
    'STATUS 403' === $request('GET', '/plugundeclared', $plain)
);
$t->check(
    'undeclared: an admin POST reaches create',
    'FOUND create create' === $request('POST', '/plugundeclared', $admin)
);
$t->check(
    'undeclared: an admin PUT reaches update',
    'FOUND update edit' === $request('PUT', '/plugundeclared/5', $admin)
);
$t->check(
    'undeclared: the warning is still logged',
    false !== strpos($logged(), 'API class is not mapped to a permission node: plugundeclared')
);

// Control: a core class keeps every route, so a router that matched nothing
// cannot pass this file.
$t->check(
    'control: an admin POST /host reaches create',
    'FOUND create create' === $request('POST', '/host', $admin)
);
$t->check(
    'control: an admin PUT /host/5 reaches update',
    'FOUND update edit' === $request('PUT', '/host/5', $admin)
);
$t->check(
    'control: a core class on the plugin list is untouched even when a plugin declares it',
    'FOUND create create' === $request('POST', '/host', $admin)
);

// ---------------------------------------------------------------- OpenAPI

// The document skips a class whose model does not resolve, so each plugin
// class gets a model. An unqualified name resolves as it does for a plugin.
class PlugAdmin extends \FOG\Base\FOGController
{
    protected $databaseTable = 'plugAdmin';
    protected $databaseFields = ['id' => 'paID', 'name' => 'paName'];
}
class PlugLedger extends \FOG\Base\FOGController
{
    protected $databaseTable = 'plugLedger';
    protected $databaseFields = ['id' => 'plID', 'name' => 'plName'];
}
$doc = OpenAPI::document();
$paths = $doc['paths'];
$t->check(
    'OpenAPI: the ledger class keeps list, get, search, count and delete',
    isset($paths['/plugledger']['get'])
        && isset($paths['/plugledger/{id}']['get'])
        && isset($paths['/plugledger/{id}']['delete'])
        && isset($paths['/plugledger/count']['get'])
);
$t->check(
    'OpenAPI: the ledger class has no create',
    !isset($paths['/plugledger']['post'])
);
$t->check(
    'OpenAPI: the ledger class has no update',
    !isset($paths['/plugledger/{id}']['put'])
);
$t->check(
    'OpenAPI: the ledger class has no join',
    !isset($paths['/plugledger/join'])
);
$t->check(
    'OpenAPI: the ledger class has no import',
    !isset($paths['/plugledger/import'])
);
$t->check(
    'OpenAPI: the admin-only class with full CRUD keeps create, update and join',
    isset($paths['/plugadmin']['post'])
        && isset($paths['/plugadmin/{id}']['put'])
        && isset($paths['/plugadmin/join']['put'])
);
$t->check(
    'OpenAPI control: a core class keeps create, update and delete',
    isset($paths['/host']['post'])
        && isset($paths['/host/{id}']['put'])
        && isset($paths['/host/{id}']['delete'])
);

// ----------------------------------------------------- the cascade is internal

// DELETEMASS_API cleanup calls Route::deletemass() directly. It never goes
// through a route, and it does not consult the policy, so a plugin's
// removeItems target on a read-delete-only class still works.
$route = file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Router/Route.php'
);
$start = strpos($route, 'foreach ((array)$removeItems as $item => &$vals)');
$t->check('found the removeItems cascade loop', false !== $start);
$loop = substr($route, (int)$start, 200);
$t->check(
    'the cascade deletes through Route::deletemass(), not through a route',
    false !== strpos($loop, 'Route::deletemass(')
);
$deletemass = (string)substr(
    $route,
    (int)strpos($route, 'public static function deletemass('),
    6000
);
$t->check(
    'and deletemass() does not consult the class policy',
    false === strpos($deletemass, 'apiClassPolicy')
        && false === strpos($deletemass, 'readDeleteOnlyClasses')
);

@unlink($errorLog);
$t->finish();
