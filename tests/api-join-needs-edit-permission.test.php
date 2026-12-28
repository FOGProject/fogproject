<?php
/**
 * PUT /{class}/join is a bulk EDIT and needs {class}.edit (GH-1950).
 *
 * Both verbs of /{class}/join shared the route name 'join', which
 * API_ROUTE_ACTIONS mapped to 'create'. So a role that may create hosts but
 * not edit them could still rewrite every existing host through the bulk
 * edit. Create means net new.
 *
 * Pinned here:
 *   - the router names PUT /{class}/join 'joinupdate' and POST 'join';
 *   - 'joinupdate' resolves to {class}.edit, 'join' to {class}.create;
 *   - POST /group/join naming an EXISTING group (it adds hosts to it, which
 *     edits it) is refused without group.edit, and allowed with it.
 *
 * Usage: php tests/api-join-needs-edit-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('api-join-edit-permission');
FogTestHarness::fakeDb();

use FOG\Auth\Authorization;
use FOG\Items\User;
use FOG\Router\Route;

$t = new FogChecks();

// The route names the router hands the permission check.
$define = new \ReflectionMethod(Route::class, 'defineRoutes');
$define->setAccessible(true);
$router = Route::newDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);
$put = $router->dispatch('PUT', '/host/join');
$post = $router->dispatch('POST', '/group/join');
$t->check('PUT /host/join is named joinupdate', 'joinupdate' === ($put[1]['name'] ?? null));
$t->check('POST /group/join is named join', 'join' === ($post[1]['name'] ?? null));

// The permission each name requires.
$t->check(
    'PUT /host/join needs host.edit',
    'host.edit' === Authorization::resolveApiPermission('joinupdate', 'host')
);
$t->check(
    'POST /group/join needs group.create',
    'group.create' === Authorization::resolveApiPermission('join', 'group')
);

// POST /group/join on a name that already exists edits that group.
$user = (new User())->set('id', 7)->set('name', 'creator');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
$existing = new class {
    public function exists($name)
    {
        return true;
    }
};

/**
 * Run _joiningCreate() for one existing group name with the given grants.
 *
 * @param array  $perms    the permissions user 7 holds
 * @param object $existing a manager whose exists() says which names are taken
 * @param string $name     the group name the request sends
 *
 * @return string the refusal message, or '' when the permission check passed
 */
function joinExisting(array $perms, $existing, $name = 'lab')
{
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
    try {
        // asValue() turns sendResponse()'s exit into a throw, so a request
        // that gets past the check and fails later on the fake DB returns.
        Route::asValue(
            function () use ($existing, $name) {
                FogTestHarness::callStatic(
                    'RouteJoining',
                    '_joiningCreate',
                    [new \FOG\Router\ReadScope(), 'group', $existing, (object)['names' => [$name], 'hosts' => []]]
                );
            }
        );
    } catch (\Throwable $e) {
        if (false !== stripos($e->getMessage(), 'permission')) {
            return $e->getMessage();
        }
    }
    return '';
}

$t->check(
    'existing group with only group.create: refused',
    '' !== joinExisting(['group.create'], $existing)
);
$t->check(
    'existing group with group.create and group.edit: allowed',
    '' === joinExisting(['group.create', 'group.edit'], $existing)
);

// The writer trims the name, so " lab " is stored as "lab" and lands on the
// existing group. The lookup must use the trimmed name, or the group.edit
// check never runs. This manager answers exactly as bound, as the database
// does for a leading space.
$exact = new class {
    public function exists($name)
    {
        return 'lab' === $name;
    }
};
$t->check(
    'existing group sent padded, with only group.create: refused',
    '' !== joinExisting(['group.create'], $exact, ' lab ')
);

// A name that is not a string refuses the whole request before the first
// save: a 400 after "newlab" was created would tell the client nothing
// happened.
$none = new class {
    public function exists($name)
    {
        return false;
    }
};
FogTestHarness::setStatic('Authorization', '_permCache', [7 => ['group.create']]);
$db = FogTestHarness::fakeDb();
$status = 0;
try {
    Route::asValue(
        function () use ($none) {
            FogTestHarness::callStatic(
                'RouteJoining',
                '_joiningCreate',
                [new \FOG\Router\ReadScope(), 'group', $none, (object)['names' => ['newlab', ['x']], 'hosts' => []]]
            );
        }
    );
} catch (\Throwable $e) {
    $status = (int)$e->getCode();
}
$writes = array_filter($db->log, function ($sql) {
    return 1 === preg_match('/^\s*INSERT/i', (string)$sql);
});
$t->check('a non-string name in the list answers 400', 400 === $status);
$t->check('a non-string name in the list writes no group', array() === $writes);

$t->finish();
