<?php
/**
 * The storage pool routes of the REST API (#4095).
 *
 * tests/storage-pool-rules-db.test.php has the rules for a pool. This test has
 * what a client of the API meets: who may ask, what each route answers on the
 * unversioned prefix and on /api/v1, and that a refused request changes nothing.
 *
 * Each request runs in its own process, through the real router, sign-in and
 * StoragePools. A stub stands in place of ssh, and counts how often it starts.
 *
 *  1. The routes, their permissions and the class list, by the real resolvers.
 *  2. Full access: all five routes.
 *  3. Who asks: view, edit, hidden node, no token, a token with fewer scopes.
 *  4. The refusals: another node, images, a bad body, the audit table.
 *  5. The same request twice, one after the other and at the same time.
 *  6. The two OpenAPI documents.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * FOG_TEST_SERIAL: forces two requests to race for one pool; CPU load from tests running beside it makes the timing flaky.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/api-storage-pools-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/pool-ssh-stub.php';

/**
 * The rig of a request in a child process.
 *
 * ASP_DIR names the folder with the stub of ssh and its key. ASP_HIDDEN names
 * the node that a plugin hides from the user.
 *
 * @return void
 */
function apiRouteRigHook()
{
    PoolSshStub::useWorld((string)getenv('ASP_DIR'));
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if ('storagenode' === $arguments['node'] && (string)$arguments['id'] === (string)getenv('ASP_HIDDEN')) {
                $arguments['allowed'] = false;
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    // The answer of a node is kept between two requests.
    define('FOG_CACHE_DIR', getenv('ASP_DIR') . '/cache');
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP API storage pools DB: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the storage pool routes were not tested');
    echo "SKIP API storage pools DB: no php-cgi binary\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Router\OpenAPI;
use FOG\Router\Route;

$pdo = efdBoot('api_pools');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();

// The pool tables as an update makes them, with their foreign keys.
$pdo->exec('DROP TABLE imageOnNode');
$pdo->exec('DROP TABLE storageNodePaths');
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh3128-storage-paths.php';
foreach ($step['run']() as $statement) {
    is_callable($statement) ? $statement() : $pdo->exec($statement);
}
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'first'), (2, 'second')");
$pdo->exec('DELETE FROM users');
wsafeSeed($pdo);
$issue = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
foreach ([
    'full' => null,
    'star' => ['*'],
    'edit' => ['storagenode.view', 'storagenode.edit'],
    'view' => ['storagenode.view'],
    'host' => ['host.view', 'host.edit']
] as $name => $scopes) {
    $issue->execute([$name, hash('sha256', "fog_asp_$name"), null === $scopes ? null : json_encode($scopes)]);
}

// ---- The stub of ssh.
$dir = PoolSshStub::installWorld();
mkdir($dir . '/cache', 0700);

// ---- The database.
/** The nodes 1 and 3 with no pool record, and no kept answer. */
$reset = static function () use ($pdo, $dir): void {
    foreach (['imageOnNode', 'storageNodePaths', 'nodeIdentities', 'imageGroupAssoc', 'images', 'nfsGroupMembers', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach ([1 => ['main', 1, '/images'], 3 => ['store2', 2, '/images']] as $id => [$name, $group, $root]) {
        $pdo->prepare('INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmGroupID, ngmRootPath, ngmFTPPath, ngmSnapinPath, ngmSSLPath, '
            . 'ngmHostname, ngmIsExternal, ngmUser, ngmPass) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)')
            ->execute([$id, $name, $group, $root, $root, "/snapins$id", "/ssl$id", "192.0.2.$id", 'USER-CANARY', 'PASS-CANARY']);
        $pdo->prepare('INSERT INTO nodeIdentities (niNodeID, niPublicKey, niFingerprint, niSshHostKeys) VALUES (?, ?, ?, ?)')
            ->execute([$id, 'key', hash('sha256', (string)$id),
                'ssh-ed25519 ' . base64_encode(pack('N', 11) . 'ssh-ed25519' . str_repeat(chr(64 + $id), 32))]);
    }
    PoolSshStub::world($dir);
    array_map('unlink', (array)glob("$dir/cache/*pool-facts-*"));
};
$rows = static function () use ($pdo): array {
    return [
        $pdo->query('SELECT * FROM storageNodePaths ORDER BY snpID')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query("SELECT alText FROM auditLog WHERE alType LIKE 'storagenode.pool.%' ORDER BY alID")->fetchAll(\PDO::FETCH_COLUMN)
    ];
};
$lastID = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT MAX(snpID) FROM storageNodePaths')->fetchColumn();
};

// ---- The requests.
$canaries = [];
/**
 * One request: [status, body, ssh starts, headers, raw body].
 *
 * @param string $api   '' for the unversioned prefix, or /api/v1.
 * @param string $path  What comes after /storagenode/.
 * @param mixed  $body  The body, or null for none. A text is sent as it is.
 * @param string $token The token, '' for none.
 * @param array  $env   More environment.
 */
$ask = static function (string $api, string $method, string $path, $body = null, string $token = 'full', array $env = []) use ($database, $dir, &$canaries): array {
    @unlink("$dir/starts");
    $env += ['HTTPS' => 'on', 'ASP_DIR' => $dir];
    if ('' !== $token) {
        $env += ['HTTP_AUTHORIZATION' => "Bearer fog_asp_$token"];
    }
    $raw = null === $body ? '' : (is_string($body) ? $body : (string)json_encode($body));
    $r = wsafeRequest(__FILE__, $database, $method, "/fog$api/storagenode/$path", $raw, $env, false);
    if (false !== strpos($r['body'], 'CANARY')) {
        $canaries[] = "$method $api $path";
    }
    return [$r['status'], json_decode($r['body'], true), count(@file("$dir/starts") ?: []), $r['headers'], $r['body']];
};
$apis = ['unversioned' => '', 'v1' => '/api/v1'];
$userOf = static function (string ...$permissions): array {
    return ['SNAP_PERMS' => implode(',', $permissions)];
};
$viewer = $userOf('storagenode.view');
$editor = $userOf('storagenode.view', 'storagenode.edit');
$size = 53687091200;
$notice = 'The folder stays exported over NFS until you run the FOG installer again on this node. Do that before you unmount the disk.';
$noState = ['key' => 'unknown', 'why' => null, 'problem' => null, 'detail' => null, 'at' => null, 'total' => null, 'used' => null, 'free' => null, 'exported' => null];
$poolKeys = ['id', 'nodeID', 'path', 'ftppath', 'own', 'filesystemUUID', 'default', 'enabled', 'minFree', 'images', 'generations', 'state'];

// ==== 1. The routes and their permissions.
$define = new \ReflectionMethod(Route::class, 'defineRoutes');
if (PHP_VERSION_ID < 80100) {
    $define->setAccessible(true);
}
$router = Route::newDispatcher(static function (\FastRoute\RouteCollector $r) use ($define) {
    $define->invoke(null, $r);
});
$routes = [
    'storagepools' => ['GET', '/storagenode/3/pools', 'storagenode.view'],
    'storagepoolstate' => ['GET', '/storagenode/3/pools/state', 'storagenode.edit'],
    'storagepoolcreate' => ['POST', '/storagenode/3/pools', 'storagenode.edit'],
    'storagepoolupdate' => ['PATCH', '/storagenode/3/pools/7', 'storagenode.edit'],
    'storagepooldelete' => ['DELETE', '/storagenode/3/pools/7', 'storagenode.edit']
];
foreach ($routes as $name => [$method, $path, $permission]) {
    $hit = $router->dispatch($method, $path);
    $t->check("$method $path is $name", \FastRoute\Dispatcher::FOUND === $hit[0] && $name === $hit[1]['name']);
    $t->check("$name needs $permission", $permission === Authorization::resolveApiPermission($name));
}
$t->check('a pool is no generic class', [] === preg_grep('/^storage.*(pool|path)/i', (array)Route::$validClasses));

// ==== 2. Full access.
foreach ($apis as $label => $api) {
    $reset();
    [$status, $got, $starts] = $ask($api, 'GET', '3/pools');
    $t->check("$label, the list before the first read: $status " . json_encode($got), 200 === $status && 0 === $starts && ['pools' => [[
        'id' => null, 'nodeID' => 3, 'path' => '/images', 'ftppath' => '/images', 'own' => true, 'filesystemUUID' => null,
        'default' => true, 'enabled' => true, 'minFree' => 0, 'images' => 0, 'generations' => 0, 'state' => $noState
    ]]] === $got);

    [$status, $pool] = $ask($api, 'POST', '3/pools', ['path' => '/data/images', 'minFree' => $size]);
    $t->check("$label, add answers the pool: $status " . json_encode($pool), 201 === $status && array_merge($poolKeys, ['notice']) === array_keys($pool)
        // With no image store there is nothing to say about one.
        && null === $pool['notice']
        && [$lastID(), 3, '/data/images', '/data/images', false, 'abcd-1234', false, true, $size, 0, 0] === array_slice(array_values($pool), 0, 11)
        && array_keys($noState) === array_keys($pool['state']) && is_int($pool['state']['at']) && 'unknown' !== $pool['state']['key']);
    $id = (int)($pool['id'] ?? 0);
    unset($pool['notice']);

    [$status, $got, $starts] = $ask($api, 'GET', '3/pools');
    $t->check("$label, the list signs in nowhere, and gives the state of the last read: $status", 200 === $status && 0 === $starts
        && 2 === count($got['pools']) && $pool === $got['pools'][array_search($id, array_column($got['pools'], 'id'), true)]);

    array_map('unlink', (array)glob("$dir/cache/*pool-facts-*"));
    [$status, $got, $starts] = $ask($api, 'GET', '3/pools/state');
    $t->check("$label, the state asks the node: $status, $starts starts", 200 === $status && 1 === $starts
        && [700, 700] === array_column(array_column($got['pools'], 'state'), 'free'));
    [$status, , $starts] = $ask($api, 'GET', '3/pools/state');
    $t->check("$label, a second read in the same minute does not", 200 === $status && 0 === $starts);

    [$status, $got] = $ask($api, 'PATCH', "3/pools/$id", ['minFree' => 7]);
    $t->check("$label, a change of the minimum has no notice: $status", 200 === $status && 7 === $got['minFree']
        && array_merge($poolKeys, ['notice']) === array_keys($got) && null === $got['notice']);
    [$status, $got] = $ask($api, 'PATCH', "3/pools/$id", ['enabled' => false]);
    $t->check("$label, a pool that is turned off has the notice: $status", 200 === $status && false === $got['enabled']
        && 'disabled' === $got['state']['key'] && $notice === $got['notice']);
    [$status, $got] = $ask($api, 'PATCH', "3/pools/$id", ['enabled' => true, 'default' => true]);
    $t->check("$label, two changes at once: $status", 200 === $status && $got['enabled'] && $got['default'] && null === $got['notice']);
    $own = (int)$pdo->query("SELECT snpID FROM storageNodePaths WHERE snpNodeID = 3 AND snpPath = '/images'")->fetchColumn();
    [$status] = $ask($api, 'PATCH', "3/pools/$own", ['default' => true]);
    $t->check("$label, the own folder is the default again: $status", 200 === $status);
    [$status, $got] = $ask($api, 'DELETE', "3/pools/$id");
    $t->check("$label, remove answers the notice only: $status", 200 === $status && ['notice'] === array_keys($got) && 0 === strpos($got['notice'], $notice) && 1 === count($rows()[0]));
    // The add, four changes and the remove.
    $t->check("$label, each change has its audit row", 6 === count($rows()[1]));

    // The minimum is not required.
    [$status, $got] = $ask($api, 'POST', '3/pools', ['path' => '/more/a']);
    $t->check("$label, add with no minimum: $status", 201 === $status && 0 === $got['minFree']);
    [$status, $got] = $ask($api, 'POST', '3/pools', ['path' => '/srv/pool', 'sharedFilesystem' => false]);
    $t->check("$label, a folder on the disk of /: $status", 409 === $status && false !== strpos($got['error'], 'disk of /'));
    [$status] = $ask($api, 'POST', '3/pools', ['path' => '/srv/pool', 'sharedFilesystem' => true]);
    $t->check("$label, the same one, confirmed: $status", 201 === $status);

    // A node that does not answer is no error.
    $reset();
    PoolSshStub::world($dir, null);
    [$status, $got] = $ask($api, 'GET', '3/pools/state');
    $t->check("$label, a node that does not answer: $status " . json_encode($got), 200 === $status
        && ['unknown', 'unreachable'] === [$got['pools'][0]['state']['key'], $got['pools'][0]['state']['why']]);
    [$status, $got] = $ask($api, 'POST', '3/pools', ['path' => '/data/images']);
    $t->check("$label, add to such a node: $status", 409 === $status && 'storage_pool.conflict' === $got['code']);
}

// ==== 3. Who asks.
$reset();
[, $pool] = $ask('/api/v1', 'POST', '3/pools', ['path' => '/data/images', 'minFree' => $size]);
$id = (int)$pool['id'];
$calls = [
    'list' => ['GET', '/pools', null],
    'state' => ['GET', '/pools/state', null],
    'add' => ['POST', '/pools', ['path' => '/more/a']],
    'change' => ['PATCH', "/pools/$id", ['minFree' => 9]],
    'remove' => ['DELETE', "/pools/$id", null]
];
$before = $rows();
/** Calls a route on a node: as $ask(). */
$call = static function (string $api, string $what, string $token = 'full', array $env = [], int $nodeID = 3) use ($ask, $calls): array {
    return $ask($api, $calls[$what][0], $nodeID . $calls[$what][1], $calls[$what][2], $token, $env);
};
foreach ($apis as $label => $api) {
    [$status, $got, $starts] = $call($api, 'list', 'full', $viewer);
    $at = $got['pools'][array_search($id, array_column($got['pools'] ?? [], 'id'), true)]['state']['at'] ?? null;
    $t->check("$label, a user with storagenode.view can list, with the time of the state: $status", 200 === $status && 0 === $starts
        && $pool['state']['at'] === $at);
    foreach (['state', 'add', 'change', 'remove'] as $what) {
        [$status, $got, $starts] = $call($api, $what, 'full', $viewer);
        $t->check("$label, that user and '$what': $status", 403 === $status && 0 === $starts && 'auth.forbidden' === $got['code']);
    }
    foreach (['add', 'remove'] as $what) {
        [$status, $got, $starts] = $call($api, $what, 'full', $editor);
        $t->check("$label, a user with storagenode.edit and '$what': $status", 403 === $status && 0 === $starts && 'auth.forbidden' === $got['code']);
    }
    foreach (array_keys($calls) as $what) {
        [$status, , $starts] = $call($api, $what, '');
        $t->check("$label, no token and '$what': $status", 401 === $status && 0 === $starts);
        [$status, , $starts, $headers] = $call($api, $what, 'host');
        $scope = $routes[['list' => 'storagepools', 'state' => 'storagepoolstate', 'add' => 'storagepoolcreate',
            'change' => 'storagepoolupdate', 'remove' => 'storagepooldelete'][$what]][2];
        $t->check("$label, a token with other scopes and '$what' names the scope $scope: $status", 403 === $status && 0 === $starts
            && false !== strpos($headers['www-authenticate'] ?? '', "scope=\"$scope\""));
    }
    // The user has full access, the token has less.
    [$status] = $call($api, 'list', 'view');
    $t->check("$label, a token with storagenode.view can list: $status", 200 === $status);
    [$status] = $call($api, 'state', 'view');
    $t->check("$label, that token and the state: $status", 403 === $status);
    foreach (['add', 'remove'] as $what) {
        [$status, , $starts, $headers] = $call($api, $what, 'edit');
        $t->check("$label, a token with storagenode.edit and '$what' keeps the scope that it lacks: $status "
            . ($headers['www-authenticate'] ?? ''), 403 === $status && 0 === $starts
            && false !== strpos($headers['www-authenticate'] ?? '', 'scope="*"'));
    }
    // A hidden node reads as one that is not there.
    foreach (array_keys($calls) as $what) {
        [$status, $hidden, $starts] = $call($api, $what, 'full', $editor + ['ASP_HIDDEN' => '3']);
        [$none, $absent] = $call($api, $what, 'full', $editor, 99);
        unset($hidden['instance'], $absent['instance']);
        $t->check("$label, '$what' on a hidden node: $status " . json_encode($hidden), 0 === $starts && $none === $status && $absent === $hidden
            && (in_array($what, ['add', 'remove'], true) ? 403 : 404) === $status
            && (403 === $status || 'storage_pool.not_found' === $hidden['code']));
        [$status, $got] = $call($api, $what, 'full', [], 99);
        $t->check("$label, '$what' with full access on a node that is not there: $status", 404 === $status && 'storage_pool.not_found' === $got['code']);
    }
}
$t->check('no refused request changes a thing', $before === $rows());
foreach ($apis as $label => $api) {
    [$status, $got] = $ask($api, 'PATCH', "3/pools/$id", ['minFree' => strlen($label)], 'full', $editor);
    $t->check("$label, a user with storagenode.edit can change: $status", 200 === $status && strlen($label) === $got['minFree']);
    [$status] = $call($api, 'state', 'full', $editor);
    $t->check("$label, and read the state: $status", 200 === $status);
}
[$status, $got] = $ask('/api/v1', 'POST', '3/pools', ['path' => '/more/star'], 'star');
$t->check("a token with the scope * can add: $status", 201 === $status);
[$status] = $ask('/api/v1', 'DELETE', '3/pools/' . (int)($got['id'] ?? 0), null, 'star');
$t->check("...and remove: $status", 200 === $status);

// ==== 4. The refusals.
foreach ($apis as $label => $api) {
    $reset();
    [, $pool] = $ask($api, 'POST', '3/pools', ['path' => '/data/images']);
    $id = (int)$pool['id'];
    $before = $rows();
    foreach (['PATCH' => ['minFree' => 1], 'DELETE' => null] as $method => $body) {
        [$status, $got] = $ask($api, $method, "1/pools/$id", $body);
        $t->check("$label, $method of a pool of another node: $status", 404 === $status && 'storage_pool.not_found' === $got['code']);
    }
    foreach ([1 => '1 image uses', 2 => '2 images use'] as $count => $text) {
        $pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID) VALUES ($count, 'i$count', 'i$count', 1, 1)");
        $pdo->exec("INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID) VALUES ($count, 2)");
        $pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES ($count, 3, $id)");
        [$status, $got] = $ask($api, 'DELETE', "3/pools/$id");
        $t->check("$label, remove of a pool with $count images: $status " . json_encode($got), 409 === $status
            && 'storage_pool.conflict' === $got['code'] && false !== strpos($got['error'], $text));
    }
    $pdo->exec('DELETE FROM imageOnNode');

    $path = ['path' => '/more/a'];
    foreach ([
        ['POST', '[]'], ['POST', '"x"'], ['POST', 'null'], ['POST', ''], ['POST', '{no json'],
        ['PATCH', '[]'], ['PATCH', '7'], ['PATCH', 'null'], ['PATCH', ''], ['PATCH', '{no json']
    ] as [$method, $body]) {
        [$status, $got, $starts] = $ask($api, $method, 'POST' === $method ? '3/pools' : "3/pools/$id", $body);
        $t->check("$label, $method with the body " . json_encode($body) . ": $status", 400 === $status && 0 === $starts
            && 'request.body_not_object' === $got['code']);
    }
    foreach ([
        ['POST', new \stdClass()], ['POST', ['path' => null]], ['POST', ['path' => ['/more/a']]], ['POST', ['path' => 7]],
        ['POST', ['path' => 'more/a']], ['POST', ['path' => '/etc/x']],
        ['POST', $path + ['minFree' => '7']], ['POST', $path + ['minFree' => null]], ['POST', $path + ['minFree' => 1.5]],
        ['POST', $path + ['minFree' => -1]], ['POST', $path + ['sharedFilesystem' => null]], ['POST', $path + ['sharedFilesystem' => 'true']],
        ['POST', $path + ['filesystemUUID' => 'abcd-1234']], ['POST', $path + ['enabled' => true]], ['POST', $path + ['0' => 1]],
        ['PATCH', new \stdClass()], ['PATCH', ['minFree' => '7']], ['PATCH', ['minFree' => null]], ['PATCH', ['minFree' => -1]],
        ['PATCH', ['enabled' => null]], ['PATCH', ['enabled' => 0]], ['PATCH', ['default' => false]], ['PATCH', ['default' => null]],
        ['PATCH', ['filesystemUUID' => 'abcd-1234']], ['PATCH', ['minFree' => 3, 'path' => '/more/a']]
    ] as [$method, $body]) {
        [$status, $got] = $ask($api, $method, 'POST' === $method ? '3/pools' : "3/pools/$id", $body);
        $t->check("$label, $method with " . json_encode($body) . ": $status " . json_encode($got), 400 === $status
            && 'storage_pool.invalid' === $got['code'] && '' !== $got['error']);
    }

    // The audit table refuses the row, or is not there.
    foreach (['a trigger' => [
        "CREATE TRIGGER asp_no BEFORE INSERT ON auditLog FOR EACH ROW BEGIN IF NEW.alType LIKE 'storagenode.pool.%' THEN "
            . "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF; END",
        'DROP TRIGGER asp_no'
    ], 'no table' => ['RENAME TABLE auditLog TO asp_off', 'RENAME TABLE asp_off TO auditLog']] as $how => [$break, $mend]) {
        $pdo->exec($break);
        $failed = [];
        foreach ([['POST', '3/pools', $path], ['PATCH', "3/pools/$id", ['minFree' => 5]], ['DELETE', "3/pools/$id", null]] as [$method, $to, $body]) {
            $failed[$method] = $ask($api, $method, $to, $body);
        }
        $pdo->exec($mend);
        foreach ($failed as $method => [$status, $got, , , $raw]) {
            $t->check("$label, $method with no audit row ($how): $status $raw", 500 === $status && 'server.internal' === $got['code']
                && false === strpos($raw, 'SQLSTATE') && false === stripos($raw, 'auditLog'));
        }
    }

    // The database refuses the pool itself. The add comes last: it is the one
    // that would leave a row.
    foreach (['UPDATE' => ['PATCH', "3/pools/$id", ['minFree' => 5]], 'DELETE' => ['DELETE', "3/pools/$id", null],
        'INSERT' => ['POST', '3/pools', $path]] as $event => [$method, $to, $body]) {
        $pdo->exec("CREATE TRIGGER asp_no BEFORE $event ON storageNodePaths FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'CANARY-SQL'");
        [$status, $got, , , $raw] = $ask($api, $method, $to, $body);
        $pdo->exec('DROP TRIGGER asp_no');
        $t->check("$label, $method that the database refuses: $status $raw", 500 === $status && 'server.database' === $got['code']
            && false === strpos($raw, 'SQLSTATE') && false === strpos($raw, 'CANARY'));
    }
    $t->check("$label, none of them changes a thing", $before === $rows());
}

// ==== 5. The same request twice.
foreach ($apis as $label => $api) {
    $reset();
    $add = ['path' => '/data/images'];
    [$first, $pool] = $ask($api, 'POST', '3/pools', $add);
    [$status, $got] = $ask($api, 'POST', '3/pools', $add);
    $t->check("$label, a repeated add: $first, $status", [201, 409] === [$first, $status] && 'storage_pool.conflict' === $got['code']);
    [$first] = $ask($api, 'DELETE', "3/pools/{$pool['id']}");
    [$status, $got] = $ask($api, 'DELETE', "3/pools/{$pool['id']}");
    $t->check("$label, a repeated remove: $first, $status", [200, 404] === [$first, $status] && 'storage_pool.not_found' === $got['code']);

    // With a key, the answer of the first one comes again.
    $key = ['HTTP_IDEMPOTENCY_KEY' => "asp-$label"];
    $one = $ask($api, 'POST', '3/pools', $add, 'full', $key);
    $two = $ask($api, 'POST', '3/pools', $add, 'full', $key);
    $t->check("$label, a repeated add with an Idempotency-Key: $one[0], $two[0]", [201, 201] === [$one[0], $two[0]] && $one[1] === $two[1]
        && 'true' === ($two[3]['idempotent-replayed'] ?? '') && 2 === count($rows()[0]));
    // There is no route to read one pool.
    $t->check("$label, neither names a Location", !isset($one[3]['location']) && !isset($two[3]['location']));

    // The stored answer is only for a caller who could add the pool now.
    $before = $rows();
    // No node is hidden from a user with full access (objectInScope()), so a
    // hidden one comes with the loss of access, and the node check is about a
    // node that is gone.
    $moveNode = static function (int $from, int $to) use ($pdo): void {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0; UPDATE nfsGroupMembers SET ngmID = $to WHERE ngmID = $from; SET FOREIGN_KEY_CHECKS = 1");
    };
    foreach ([
        'a token with storagenode.edit' => ['edit', [], 403, 'auth.forbidden'],
        'the user with no full access now' => ['full', $editor, 403, 'auth.forbidden'],
        'that user, with the node hidden now' => ['full', $editor + ['ASP_HIDDEN' => '3'], 403, 'auth.forbidden'],
        'the user, with the node gone' => ['full', [], 404, 'storage_pool.not_found']
    ] as $who => [$token, $env, $want, $code]) {
        404 === $want && $moveNode(3, 9);
        [$status, $got, $starts, $headers, $raw] = $ask($api, 'POST', '3/pools', $add, $token, $env + $key);
        404 === $want && $moveNode(9, 3);
        $t->check("$label, $who gets no stored answer: $status $raw", $want === $status && $code === $got['code'] && 0 === $starts
            && !isset($headers['idempotent-replayed']) && false === strpos($raw, '/data/images'));
    }
    $t->check("$label, ...and adds nothing", $before === $rows());

    // A refusal is not stored, so it cannot stop a caller who may add it.
    foreach (['edit' => 403, 'full' => 404] as $token => $want) {
        $path = ['path' => "/more/$token", 'sharedFilesystem' => true];
        $refused = ['HTTP_IDEMPOTENCY_KEY' => "asp-refused-$token-$label"];
        404 === $want && $moveNode(3, 9);
        [$first] = $ask($api, 'POST', '3/pools', $path, $token, $refused);
        404 === $want && $moveNode(9, 3);
        [$status, $got, , $headers] = $ask($api, 'POST', '3/pools', $path, 'full', $refused);
        $t->check("$label, a refusal ($first), then the same key with full access: $status", $want === $first
            && 201 === $status && "/more/$token" === $got['path'] && !isset($headers['idempotent-replayed']));
    }

    $both = static function (string $method, string $path, string $body) use ($api, $database, $dir): array {
        $request = [$method, "/fog$api/storagenode/$path", $body, []];
        $codes = array_column(wsafeConcurrent(__FILE__, $database, [$request, $request], ['HTTPS' => 'on', 'ASP_DIR' => $dir]), 'status');
        sort($codes);
        return $codes;
    };
    $reset();
    $codes = $both('POST', '3/pools', (string)json_encode($add));
    $t->check("$label, two adds at the same time: " . implode(', ', $codes), [201, 409] === $codes && 2 === count($rows()[0]));
    $codes = $both('DELETE', '3/pools/' . (int)$pdo->query("SELECT snpID FROM storageNodePaths WHERE snpPath = '/data/images'")->fetchColumn(), '');
    $t->check("$label, two removes at the same time: " . implode(', ', $codes), [200, 404] === $codes && 1 === count($rows()[0]));
}
$t->check('no answer has the user name or the password of a node: ' . implode(', ', $canaries), [] === $canaries);

// ==== 6. The documents.
$operations = [
    ['/storagenode/{id}/pools', 'get', 'Storagenode_ListPools', 'storagenode.view'],
    ['/storagenode/{id}/pools', 'post', 'Storagenode_CreatePool', 'storagenode.edit'],
    ['/storagenode/{id}/pools/state', 'get', 'Storagenode_GetPoolStates', 'storagenode.edit'],
    ['/storagenode/{id}/pools/{poolID}', 'patch', 'Storagenode_UpdatePool', 'storagenode.edit'],
    ['/storagenode/{id}/pools/{poolID}', 'delete', 'Storagenode_DeletePool', 'storagenode.edit']
];
foreach (['unversioned' => false, 'v1' => true] as $label => $isV1) {
    $document = json_decode((string)json_encode(OpenAPI::document($isV1)), true);
    foreach ($operations as [$path, $verb, $name, $permission]) {
        $operation = $document['paths'][$path][$verb] ?? [];
        $t->check("$label, the document has $verb $path", $name === ($operation['operationId'] ?? '') && ['storagenode'] === $operation['tags']
            && $permission === ($operation['x-fog-permission'] ?? ''));
        if (in_array($verb, ['post', 'delete'], true)) {
            $t->check("$label, $verb $path says full access", false !== strpos($operation['description'] ?? '', 'full access'));
        }
    }
    $schema = $document['paths']['/storagenode/{id}/pools']['get']['responses']['200']['content']['application/json']['schema']['properties']['pools']['items'];
    $t->check("$label, the schema has the keys of a pool", $poolKeys === array_keys($schema['properties'])
        && array_keys($noState) === array_keys($schema['properties']['state']['properties']));
    $t->check("$label, the state keys are an enum", ['disabled', 'unknown', 'notmounted', 'notready', 'notexported', 'belowminimum', 'ready']
        === $schema['properties']['state']['properties']['key']['enum']);
}

$t->finish();
