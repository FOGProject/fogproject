<?php
/**
 * The v2 route table and names, without a database (ADR 0050).
 *
 * - every core class v1 routes is in a resource group, or in V2R_PENDING;
 * - every v1 route has a decision in V2R_DECISIONS: in v2, covered by a rule of
 *   v2, or v1 only. A new v1 route fails until it has one;
 * - no path is there twice, and every path is plural kebab-case;
 * - an action sub-resource is one V2Routes::ACTIONS lists, with its reason;
 * - a class v1 does not write has no v2 write;
 * - every field of every core class has its pinned v2 name, and no two fields
 *   of a class share one (tests/fixtures/api-v2-names.txt);
 * - every reader of Problem::$strict is one the ADR lists, so a rule for v1
 *   does not reach v2, or miss it, unseen.
 *
 * `php tests/api-v2-routes.test.php --write` writes the names file again.
 *
 * Usage: php tests/api-v2-routes.test.php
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

use FOG\Router\Route;
use FOG\Router\V2Entity;
use FOG\Router\V2Name;
use FOG\Router\V2Routes;
use FOG\Router\V2Service;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

/** Core classes with no v2 route yet. Empty before v2 is frozen. */
const V2R_PENDING = [];
/**
 * Every v1 route by name: `v2` when a v2 operation has its permission, `rule`
 * when another v2 path answers the same question, `v1` when it stays on v1.
 * The path or the reason of each is in ADR 0050, "Every v1 route has a
 * decision".
 */
const V2R_DECISIONS = [
    'v2' => [
        'list', 'indiv', 'create', 'update', 'delete', 'task', 'cancel', 'openapi', 'whoami',
        'webhooklist', 'webhookget', 'webhookupdate', 'webhookdelete', 'webhooktest',
        'webhookdeliveries', 'webhookredeliver',
        'imageintegrity', 'imageverify', 'imagegenerations', 'imagerestore',
        'imagegenerationdelete', 'imagegenerationupdate', 'imagewim', 'imagewimimport', 'imagewimedition',
        'imageengine', 'imageenginechange', 'imageengineretry', 'imageenginecancel',
        'imagepools', 'imagepoolmove', 'imagepoolretry', 'imagepoolcancel',
        'uploadSnapinFiles', 'pluginInstall', 'webhookcreate', 'webhookrotate',
        'imagepin', 'bootpinrevoke', 'agenttokens', 'agenttokenmint', 'agenttokenrevoke',
        'agentenrollments', 'agentenrollmentdecide', 'agentseatremove',
        // The live lists (V2LiveList).
        'kernelUpdate', 'initrdUpdate', 'logfiles',
    ],
    'rule' => [
        // POST /boot-pins, with the permission of imagepin.
        'multicastsessionpin',
        'status', 'openapiSwaggerAlias', 'count', 'names', 'ids', 'search', 'active',
        'pendingmacs', 'snapinCreateWithFile', 'join', 'joinupdate',
    ],
    'v1' => [
        'export', 'metrics', 'openapiForUi', 'oauthtoken',
        'agentenroll', 'agentfeatures', 'agentidentitycheck', 'agentrejoinstart', 'agentpoll',
        'agentrenew', 'agentresult', 'agentpayload', 'fostaskprogress', 'fostaskscreen',
        'imagetransferlist', 'imagetransfergrant', 'snapintransferlist', 'snapintransfergrant', 'printercataloglist', 'peerversioninformation', 'peersharedsettings', 'agentpeerapproval',
        'peerfirmwarecache',
        'networkleaseimport', 'userprefs', 'userpref', 'savedfilters', 'savedfilter',
        'savedfiltertargets', 'unisearch', 'bandwidth',
        'classexport', 'classimport',
        'settingsCacheView', 'settingsCacheFlush', 'settingsCacheRefresh',
        'storagepools', 'storagepoolstate', 'storagepoolcreate', 'storagepoolupdate', 'storagepooldelete',
        'imagestores', 'imagestore', 'imagestorerename',
    ],
];
/** Files that read Problem::$strict, and how many times. ADR 0050, "How it is built". */
const V2R_STRICT = [
    'OpenAPI.php' => 1,
    'Problem.php' => 2,
    'Route.php' => 4,
    'RouteAuth.php' => 1,
    'RouteEntityWrite.php' => 3,
    'RouteFieldPolicy.php' => 1,
    'RouteImages.php' => 1,
    'RoutePreferences.php' => 1,
    'RoutePrefixShim.php' => 3,
    'RouteQuery.php' => 3,
    'RouteRead.php' => 1,
    'RouteWebhooks.php' => 3,
    'ApiVersion.php' => 1,
];

FogTestHarness::boot('api-v2-routes');
FogTestHarness::fakeDb();
$t = new FogChecks();

$routed = [];
foreach (V2Routes::CLASSES as $classes) {
    $routed = array_merge($routed, array_keys($classes));
}
$valid = array_map('strtolower', Route::$validClasses);
$listOnly = array_keys(V2Routes::LIST_ONLY);
$missing = array_values(array_diff($valid, $routed, $listOnly, V2R_PENDING));
$t->check('every core class is in a resource group: missing ' . implode(',', $missing), !$missing);
$t->check('no group names a class v1 does not route', !array_diff($routed, $valid));
$t->check('no class is in two groups', count($routed) === count(array_unique($routed)));
$t->check('no pending class has a route', !array_intersect($routed, V2R_PENDING));

// ---- every v1 route has a decision.
$source = fogRouteSource();
$start = strpos($source, 'protected static function defineRoutes(');
$body = substr($source, $start, strpos($source, "\n    }", $start) - $start);
preg_match_all('/\[__CLASS__,\s*\'\w+\'\]\s*,\s*\'(\w+)\'/', $body, $found);
$t->check('every registration was read', count($found[1]) > 50 && count($found[1]) === substr_count($body, '[__CLASS__,'));
$served = array_values(array_unique($found[1]));
$decided = array_merge(...array_values(V2R_DECISIONS));
$open = array_diff($served, $decided);
$t->check('no v1 route is undecided: ' . implode(',', $open), !$open);
$gone = array_diff($decided, $served);
$t->check('every decision names a v1 route: ' . implode(',', $gone), !$gone);
$t->check('no route has two decisions', count($decided) === count(array_unique($decided)));
$used = array_values(array_unique(array_column(V2Routes::all(), 'route')));
$v2Only = ['biosprofileedit'];
$v2Decisions = array_merge(V2R_DECISIONS['v2'], $v2Only);
$wrong = array_merge(array_diff($used, $v2Decisions), array_diff($v2Decisions, $used));
$t->check('v2 has the routes the decisions say: ' . implode(',', $wrong), !$wrong);

// ---- the service classes. Read by reflection, so the checks stay checks for
// phpstan, which knows the value of a constant.
$constant = static function ($class, $name) {
    return (array)(new \ReflectionClass($class))->getConstant($name);
};
$services = $constant(V2Routes::class, 'SERVICES');
$allowed = $constant(V2Service::class, 'SHOWN');
$apiRoutes = $constant(\FOG\Auth\Authorization::class, 'API_ROUTE_PERMISSIONS');
foreach ($services as $class => $service) {
    $t->check("$class is not a generic class", !in_array($class, $valid, true) && !in_array($class, $routed, true));
    $keys = array_keys((array)\FOG\Base\FOGCore::getClass($class, '', true)['databaseFields']);
    $shown = array_keys($allowed[$class] ?? []);
    $t->check("$class shows fields of its model", $shown && !array_diff($shown, $keys));
    $secret = array_intersect($shown, \FOG\Router\RouteFieldPolicy::unfilterableFields($class));
    $t->check("$class shows no secret: " . implode(',', $secret), !$secret);
    // v1 has no read of a PIN, and reads a token and an enrollment in its
    // list only.
    $reads = array_values(array_intersect(['list', 'get'], array_keys($service['routes'])));
    $t->check(
        "$class has a list and a read",
        (['bootpin' => [], 'agentenrolltoken' => ['list'], 'agentenrollment' => ['list']][$class] ?? ['list', 'get']) === $reads
    );
    foreach ($service['routes'] as $op => $name) {
        $t->check("$class.$op names a route with a permission", isset($apiRoutes[$name]));
    }
    foreach (array_keys(V2Service::computed($class)) as $key) {
        $name = V2Name::field($key);
        $t->check(
            "$class.$name is no filter and no sort",
            !in_array($name, V2Entity::filterable($class), true) && !in_array($name, V2Entity::sortable($class), true)
        );
    }
}
$t->check('no service without its fields', array_keys($services) === array_keys($allowed));
// A secret answer is never kept for a retry, on v1 and here.
$both = $constant(\FOG\Auth\Authorization::class, 'API_ROUTE_PERMISSIONS');
$t->check('the multicast PIN has the permission of the image one', $both['multicastsessionpin'] === $both['imagepin']);
$unkeyed = $constant(Route::class, 'IDEMPOTENT_POST_EXCLUDED');
$secretRoutes = [];
foreach (V2Routes::all() as $route) {
    if ('POST' === $route['method']) {
        $t->check(
            "$route[path] takes an Idempotency-Key where v1 does",
            $route['secret'] === (0 === strpos((string)($unkeyed[$route['route']] ?? ''), 'answers '))
        );
    }
    if ($route['secret']) {
        $secretRoutes[] = "$route[method] $route[path]";
    }
}
$t->check(
    'the operations that answer a secret: ' . implode(', ', $secretRoutes),
    ['POST /webhooks', 'POST /webhooks/{id}/actions/rotate-secret', 'POST /boot-pins', 'POST /agent-tokens'] === $secretRoutes
);

// ---- one writer for each relation.
$t->check('a join row of two ids has no route', !array_intersect($routed, $listOnly) && !array_diff($listOnly, $valid));
$written = [];
foreach ($routed as $class) {
    foreach (V2Entity::relations($class) as $name => $relation) {
        $readOnly = V2Entity::READ_ONLY === ($relation['mode'] ?? '');
        $t->check("$class.$name says who writes it", $readOnly === isset(V2Entity::READ_ONLY_LISTS[$class][$name]));
        if (!$readOnly) {
            $written[$relation['class']][] = "$class.$name";
        }
    }
}
foreach ($written as $join => $lists) {
    $t->check("one list writes $join: " . implode(', ', $lists), 1 === count($lists));
    $t->check(
        "$join has no second writer",
        // The grants of a group have no v1 route, so v2 has none to leave out.
        !in_array($join, $valid, true)
        || (in_array($join, $listOnly, true) xor in_array($join, V2Routes::LINKED_BY_LIST, true))
    );
}
$t->check('every linked join has its list', !array_diff(V2Routes::LINKED_BY_LIST, array_keys($written)));
foreach (V2Routes::LIST_ONLY as $join => list($parent, $name)) {
    $t->check("$parent.$name shows $join", $join === (V2Entity::relations($parent)[$name]['class'] ?? ''));
    // A join table that gains a column of its own has to become a resource.
    $keys = array_keys((array)\FOG\Base\FOGCore::getClass($join, '', true)['databaseFields']);
    $relation = V2Entity::relations($parent)[$name];
    $own = array_diff($keys, ['id', 'name', $relation['owner'], $relation['value']]);
    $t->check("$join holds no data of its own: " . implode(',', $own), !$own);
}

$seen = [];
$verbs = [];
foreach (V2Routes::all() as $route) {
    $key = $route['method'] . ' ' . $route['path'];
    $t->check("$key is there once", !isset($seen[$key]));
    $seen[$key] = true;
    $verbs[$route['class']][] = $route['method'];
    $t->check("$key is kebab-case", 1 === preg_match('#^(/([a-z0-9]+(-[a-z0-9]+)*|\{(id|profileId|revisionId)\}))+$#', $route['path']));
    if (false !== strpos($route['path'], '/actions/')) {
        $t->check("$key has a reason", '' !== (string)(V2Routes::ACTIONS[$route['path']]['why'] ?? ''));
    }
}
foreach (array_keys(V2Routes::ACTIONS) as $path) {
    $t->check("the action $path is a route", isset($seen['POST ' . $path]));
}
foreach (Route::$readOnlyClasses as $class) {
    $t->check("$class is read-only", isset($verbs[$class]) && ['GET'] === array_values(array_unique($verbs[$class])));
}
foreach (array_merge(V2Routes::LINKED_BY_LIST, V2Routes::FIXED_LIST) as $class) {
    $t->check("$class changes and is not made or deleted", ['GET', 'PATCH', 'PUT'] === (static function (array $v) {
        $v = array_values(array_unique($v));
        sort($v);

        return $v;
    })($verbs[$class]));
}
foreach (V2Routes::NOT_CREATED as $class) {
    $t->check("$class has no create", !isset($seen['POST ' . V2Routes::pathOf($class)]));
}
list($found, $id) = V2Routes::match('GET', '/hosts/12');
$t->check('a path gives its route and id', 'indiv' === ($found['route'] ?? '') && 12 === $id);
$t->check('HEAD is GET', 'get' === (V2Routes::match('HEAD', '/hosts/12')[0]['op'] ?? ''));
foreach (['/hosts/', '/hosts/012', '/hosts/0', '/hosts/1/', '/hosts/1%20', "/hosts/1\n", '/Hosts', '/host/1', ''] as $path) {
    $t->check('not a path: ' . json_encode($path), [null, 0, []] === V2Routes::match('GET', $path));
}

list($none, , $allowed) = V2Routes::match('DELETE', '/hosts');
$t->check('a known path names its methods', null === $none && ['GET', 'POST'] === array_keys($allowed) && 'create' === $allowed['POST']['op']);
// Every route finds itself, so none hides another.
foreach (V2Routes::all() as $route) {
    $parameters = ['{id}' => '7', '{profileId}' => '8', '{revisionId}' => '9'];
    list($found, $id) = V2Routes::match($route['method'], strtr($route['path'], $parameters));
    $expected = $route;
    foreach (['profileId' => 8, 'revisionId' => 9] as $name => $value) {
        if (strpos($route['path'], '{' . $name . '}') !== false) {
            $expected[$name] = $value;
        }
    }
    $t->check("$route[method] $route[path] matches itself", $found === $expected);
}
// A class a hook adds after the first match is in the table.
$t->check('a path no class has', null === V2Routes::match('GET', '/ext/latecomers')[0]);
Route::$validClasses[] = 'latecomer';
$t->check('a late class has its path', 'latecomer' === (V2Routes::match('GET', '/ext/latecomers')[0]['class'] ?? ''));
array_pop(Route::$validClasses);
$t->check('and loses it', null === V2Routes::match('GET', '/ext/latecomers')[0]);

// ---- the names.
$lines = [];
foreach (array_merge($routed, array_keys(V2Routes::SERVICES)) as $class) {
    $vars = \FOG\Base\FOGCore::getClass($class, '', true);
    $names = [];
    $keys = array_keys((V2Service::SHOWN[$class] ?? (array)$vars['databaseFields']) + V2Service::computed($class));
    $hidden = $constant(V2Entity::class, 'HIDDEN')[$class] ?? [];
    $t->check("$class hides fields of its model", !array_diff($hidden, $keys));
    foreach (array_diff($keys, $hidden) as $key) {
        $name = V2Name::field($key);
        $t->check("$class.$key: $name is camelCase", 1 === preg_match('/^[a-z][a-z0-9]*([A-Z][a-z0-9]*)*$/', $name) && 1 !== preg_match('/[A-Z]{2}/', $name));
        $names[] = $name;
        $lines[] = "$class.$key $name";
    }
    $names = array_merge($names, array_keys(V2Entity::relations($class)));
    $t->check("$class: no two fields share a name", count($names) === count(array_unique($names)));
}
$file = __DIR__ . '/fixtures/api-v2-names.txt';
if (in_array('--write', $argv, true)) {
    file_put_contents($file, implode("\n", $lines) . "\n");
}
$pinned = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
$t->check(
    'the names are the pinned ones: ' . implode('; ', array_slice(array_merge(array_diff($lines, $pinned), array_diff($pinned, $lines)), 0, 6)),
    $lines === $pinned
);
$t->check('the archived task binding is internal', !isset(V2Entity::fields('task')['archiveGeneration']));
$t->check('the archived session binding is internal', !isset(V2Entity::fields('multicastsession')['archiveGeneration']));
$reopen = \FOG\Router\V2OpenAPI::document()['paths']['/agent-enrollments/{id}/actions/allow-again']['post'] ?? [];
$t->check('the reopening action requires the native scope and reviewed decision version', ($reopen['x-fog-permission'] ?? null) === 'host.edit'
    && ($reopen['x-fog-token-scope'] ?? null) === 'agent.approve'
    && ($reopen['requestBody']['required'] ?? null) === true
    && isset($reopen['responses']['404'], $reopen['responses']['409']));
$t->check('the v2 enrollment list can filter by state', in_array('state', V2Entity::filterable('agentenrollment'), true));

// ---- the readers of the v1 flag.
$readers = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/Router/*.php') as $source) {
    $code = '';
    foreach (token_get_all((string)file_get_contents($source)) as $token) {
        if (!is_array($token)) {
            $code .= $token;
        } elseif (!in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
            $code .= $token[1];
        }
    }
    $class = 'Problem.php' === basename($source) ? '(?:Problem|self)' : 'Problem';
    $count = preg_match_all('/\b' . $class . '::\$strict\b/', $code);
    if ($count) {
        $readers[basename($source)] = $count;
    }
}
$known = V2R_STRICT;
ksort($known);
ksort($readers);
$t->check('the readers of Problem::$strict are the listed ones, got ' . json_encode($readers), $known === $readers);
$t->finish();
