<?php
/**
 * The imaging engine change on the REST API (#3691).
 *
 * FOG_TEST_SERIAL: section 8 lets two requests race for a server-wide lock (GET_LOCK) that has a wait limit.
 *
 * THE RISK. The API is a second door to the change of the image page. A
 * check that is missing here hides the files of an image, or tells a user
 * about an image or a storage node that they may not see.
 *
 * Each request runs in its own process, through the real router, sign-in and
 * ImageEngineChange. The SSH session works on the local disk, and the
 * question if a port answers is a stand-in.
 *
 *  1. The permissions and the routes, by the real resolvers and dispatcher.
 *  2. Who asks: no token, no image.edit, a scoped token, another site.
 *  3. The preview: every field, a refusal, and what it must not name.
 *  4. The change: the answer, the rows, the audit row, and the way back.
 *  5. Edge input, the ID included.
 *  6. PUT, PATCH and an import still refuse another engine.
 *  7. A dead node, enabled and disabled, and a failed query.
 *  8. Two at once, and the same Idempotency-Key twice.
 *  9. The three OpenAPI documents.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-routes-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * Puts the doubles of the storage nodes and the scope listener in place.
 *
 * IER_SILENT names the addresses with an SSH port that is silent, and
 * IER_DENY the objects that the user may not see, each as node:ID.
 *
 * @return void
 */
function ierRig()
{
    require_once __DIR__ . '/lib/wim-import-ssh.php';
    /** sftpConnect() opens SFTP, which the local disk does not need. */
    class IerSsh extends WidSsh
    {
        public function sftp()
        {
        }
    }
    /** Says if the SSH port of a node answers. */
    class IerProbe extends \FOG\Net\FOGURLRequests
    {
        public function isAvailable($urls, $timeout = 30, $port = -1, $machineurl = '')
        {
            return [!in_array($urls, explode(',', (string)getenv('IER_SILENT')), true)];
        }
    }
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new IerSsh());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IerProbe());
    // No node is this server, so each one is asked for its SSH port.
    FogTestHarness::setStatic('FOGBase', 'ips', []);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if (in_array($arguments['node'] . ':' . $arguments['id'], explode(',', (string)getenv('IER_DENY')), true)) {
                $arguments['allowed'] = false;
            }
        }
    );
}

/**
 * The rig of a request in a child process.
 *
 * @return void
 */
function apiRouteRigHook()
{
    ierRig();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine routes DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\RouteImages;
use FOG\Router\RouteProblem;
use FOG\Router\V2Handler;
use FOG\Router\V2OpenAPI;
use FOG\Router\V2Routes;

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('image-engine-routes-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
ierRig();
$pdo->exec("SET SESSION sql_mode = ''");

$root = (string)tempnam(sys_get_temp_dir(), 'ier');
unlink($root);
mkdir($root);
$mark = "$root.ssh";
ini_set('error_log', "$root.log");
register_shutdown_function(static function () use ($root, $mark) {
    foreach ([$root, "$root.log", $mark] as $path) {
        widRemove($path);
    }
});

foreach ([
    "INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')",
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')",
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
        . " VALUES (1, 'Everything', 'all')",
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`, `ttType`) VALUES'
        . " (1, 'Deploy', 'x', 'type=down', 'user'), (15, 'Deploy debug', 'x', 'type=down', 'user')",
] as $sql) {
    $pdo->exec($sql);
}
$issue = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
foreach ([
    'all' => ['image.view', 'image.edit', 'storagenode.view', 'task.view', 'host.view'],
    'edit' => ['image.view', 'image.edit'],
    'view' => ['image.view', 'storagenode.view'],
    // Every permission of an image but the one that the routes need.
    'other' => ['image.create', 'image.delete', 'image.task', 'host.edit'],
    'import' => ['image.view', 'image.create', 'image.edit'],
] as $who => $scopes) {
    $issue->execute([$who, hash('sha256', "fog_ier_$who"), json_encode($scopes)]);
}

// Image 1 is a Partclone image with no file, image 2 has one. Node 1 is
// enabled, node 3 is not.
$seed = static function (string $engine = 'partclone') use ($pdo, $root, $mark) {
    foreach (array_diff(scandir($root), ['.', '..']) as $name) {
        widRemove("$root/$name");
    }
    @unlink($mark);
    foreach ([
        'nfsGroupMembers', 'images', 'imageGroupAssoc', 'tasks', 'bootPins', 'contentTransfers', 'scheduledTasks',
        'hosts', 'auditLog',
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $node = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`)'
        . " VALUES (?, ?, 1, ?, ?, ?, ?, ?, 'u', 'p', 10)"
    );
    foreach ([1 => ['Main node', '1'], 3 => ['Old node', '0']] as $id => list($name, $enabled)) {
        mkdir("$root/n$id");
        touch("$root/n$id/.mntcheck");
        $node->execute([$id, $name, $enabled, "$root/n$id", "$root/n$id", $enabled, "10.0.0.$id"]);
    }
    $image = $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEngine`, `imageGeneration`, `imageDataState`, `imageEnabled`) VALUES (?, ?, ?, 1, 1, 1, ?, 7, 0, 1)'
    );
    $image->execute([1, 'Win11', 'win11', $engine]);
    $image->execute([2, 'Linux', 'linux', 'partclone']);
    mkdir("$root/n1/linux");
    touch("$root/n1/linux/d1p1.img");
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1)');
    $pdo->exec("INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpExpires`) VALUES (1, 'a', 'image', 1, '2099-01-01')");
};
// The rows that a refusal must not change. The API writes an access.api row
// for each request, a refused one too.
$world = static function () use ($pdo) {
    $all = [];
    foreach (['images' => '1', 'bootPins' => '1', 'auditLog' => "`alType` <> 'access.api'"] as $table => $where) {
        $all[$table] = $pdo->query("SELECT * FROM `$table` WHERE $where ORDER BY 1")->fetchAll(\PDO::FETCH_ASSOC);
    }
    return $all;
};
// engine:generation:state of image 1.
$stored = static function () use ($pdo) {
    return (string)$pdo->query(
        "SELECT CONCAT_WS(':', `imageEngine`, `imageGeneration`, `imageDataState`) FROM `images` WHERE `imageID` = 1"
    )->fetchColumn();
};
$audits = static function () use ($pdo) {
    return $pdo->query(
        "SELECT CONCAT_WS('|', `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`)"
        . " FROM `auditLog` WHERE `alType` = 'image.engine.changed' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
$headers = static function (string $who, array $env = []) use ($mark): array {
    return $env + [
        'HTTPS' => 'on', 'WID_CONNECTED' => $mark,
        'HTTP_AUTHORIZATION' => '' === $who ? '' : "Bearer fog_ier_$who"
    ];
};
// One HTTP request: [status, body, was an SSH session opened, the raw body].
$http = static function (string $method, string $uri, string $body = '', string $who = 'all', array $env = []) use ($database, $mark, $headers): array {
    @unlink($mark);
    $r = wsafeRequest(__FILE__, $database, $method, $uri, $body, $headers($who, $env), false);
    clearstatcache();
    return [$r['status'], json_decode($r['body'], true) ?: [], file_exists($mark), $r['body']];
};
// The preview and the change of each API, with %s for the ID.
$apis = [
    'unversioned' => [['GET', '/fog/image/%s/engine'], ['POST', '/fog/image/%s/engine']],
    'v1' => [['GET', '/fog/api/v1/image/%s/engine'], ['POST', '/fog/api/v1/image/%s/engine']],
    'v2' => [['POST', '/fog/api/v2/images/%s/actions/preview-engine'], ['POST', '/fog/api/v2/images/%s/actions/change-engine']],
];
$preview = static function (string $api, $id = 1, string $who = 'all', array $env = []) use ($apis, $http): array {
    list($method, $uri) = $apis[$api][0];
    return $http($method, sprintf($uri, $id), '', $who, $env);
};
$change = static function (string $api, $body, $id = 1, string $who = 'all', array $env = []) use ($apis, $http): array {
    return $http('POST', sprintf($apis[$api][1][1], $id), is_string($body) ? $body : (string)json_encode($body), $who, $env);
};
// The text of a refusal, on each API.
$why = static function (array $body): string {
    return (string)($body['errors'][0]['message'] ?? $body['error'] ?? $body['detail'] ?? '');
};
$data = "This image has data: $root/n1/linux on the storage node Main node.";
$changed = 'The image or a storage node changed after the preview. Open the preview again.';
$same = 'This image already uses this imaging engine. Reload the page.';
$https = 'A WIM image needs HTTPS: turn on "Serve images over HTTPS" on its storage nodes, and "Accept captures over HTTPS" on the node that takes the capture.';
$winpe = 'A WIM image needs WinPE boot media, and FOG found no complete one that is set to "Use for WIM imaging". Turn on that setting for one on the WinPE Boot Media page.';
$dead = 'FOG cannot connect to the storage node Main node, so it cannot check it for data. Start the node, or disable it in FOG if it is retired.';

// ------------------------------------------- 1. the permissions and the routes

$define = new \ReflectionMethod(Route::class, 'defineRoutes');
if (PHP_VERSION_ID < 80100) {
    $define->setAccessible(true);
}
$router = Route::newDispatcher(static function (\FastRoute\RouteCollector $r) use ($define) {
    $define->invoke(null, $r);
});
$actions = (array)(new \ReflectionClassConstant(V2Routes::class, 'ACTIONS'))->getValue();
foreach ([
    'GET' => ['imageengine', 'imageEngine', 'preview-engine', 'previewEngine'],
    'POST' => ['imageenginechange', 'imageEngineChange', 'change-engine', 'changeEngine']
] as $method => list($name, $target, $path, $op)) {
    $got = Authorization::resolveApiPermission($name);
    $t->check("$name needs image.edit, got " . json_encode($got), 'image.edit' === $got);
    $hit = $router->dispatch($method, '/image/5/engine');
    $t->check(
        "$method /image/5/engine is $name",
        \FastRoute\Dispatcher::FOUND === $hit[0] && $name === $hit[1]['name']
            && [Route::class, $target] === $hit[1]['target'] && ['id' => '5'] === $hit[2]
    );
    $action = $actions["/images/{id}/actions/$path"] ?? [];
    $t->check(
        "v2 $path is the route $name, so it has the same permission",
        ['image', $name, $op] === [$action['class'] ?? '', $action['route'] ?? '', $action['op'] ?? '']
    );
}
foreach (['PUT', 'PATCH', 'DELETE'] as $method) {
    $t->check("$method /image/5/engine is refused", \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch($method, '/image/5/engine')[0]);
}
$bodies = (array)(new \ReflectionClassConstant(V2Handler::class, 'WITH_BODY'))->getValue();
$t->check('only the change takes a body', in_array('changeEngine', $bodies, true) && !in_array('previewEngine', $bodies, true));

// ------------------------------------------------------------- 2. who asks

$seed();
$token = (string)($preview('v1')[1]['token'] ?? '');
$t->check("the fixture image can change: the preview gives a token: $token", 1 === preg_match('/\A[0-9a-f]{64}\z/', $token));
$good = ['engine' => 'wim', 'token' => $token];
$before = $world();
foreach (array_keys($apis) as $api) {
    $asks = [
        'the preview' => static function ($id, string $who, array $env = []) use ($api, $preview): array {
            return $preview($api, $id, $who, $env);
        },
        'the change' => static function ($id, string $who, array $env = [], $body = null) use ($api, $change, $good): array {
            return $change($api, $body ?? $good, $id, $who, $env);
        }
    ];
    foreach ($asks as $what => $ask) {
        foreach (['' => 401, 'view' => 403, 'other' => 403] as $who => $code) {
            list($status, , $ssh, $raw) = $ask(1, $who);
            $t->check("$api, $what as '$who' is a $code with no SSH session: $status $raw", $code === $status && !$ssh);
        }
        // Before the body is read: a body that is no JSON changes nothing.
        list($none, $absent, $ssh) = $ask(99, 'all', [], '{no json');
        $t->check("$api, $what of a missing image: $none " . json_encode($absent), 404 === $none && !$ssh);
        // The bodies of the preview are in the next block: only v2 reads one.
        foreach ('the change' === $what ? [$good, '{no json'] : [null] as $body) {
            list($status, $hidden, $ssh, $raw) = $ask(1, 'all', ['IER_DENY' => 'image:1'], $body);
            unset($hidden['instance'], $absent['instance']);
            $t->check("$api, $what of an image of another site: $status $raw", ('unversioned' === $api ? 403 : 404) === $status && !$ssh);
            if ('unversioned' !== $api) {
                // The unversioned routes answer 403 for every class (ADR 0050).
                $t->check("$api, $what of an image of another site is the answer of a missing one", $absent === $hidden);
            }
            $t->check("$api, $what of an image of another site does not name it", false === strpos($raw, 'Win11'));
        }
    }
}
// The preview of v2 is a POST, so a client can send a body. An image out of
// scope is a 404 before that. For a missing ID v2 refuses such a body first,
// as on each of its routes (openapi-contract-v2 pins it).
foreach (['{"a": 1}' => 422, '{no json' => 400] as $body => $code) {
    $uri = sprintf($apis['v2'][0][1], 1);
    list($status, , $ssh, $raw) = $http('POST', $uri, $body, 'all', ['IER_DENY' => 'image:1']);
    $t->check("v2, the preview of an image of another site with the body $body: $status $raw", 404 === $status && !$ssh);
    list($status, , $ssh, $raw) = $http('POST', $uri, $body);
    $t->check("v2, the preview with the body $body is a $code: $status $raw", $code === $status && !$ssh);
}
$t->check('no refused caller changes a thing', $before === $world());

// ------------------------------------------------------------- 3. the preview

foreach (array_keys($apis) as $api) {
    $seed();
    // Schedule 1 is for a host with this image, and WIM has no debug deploy.
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1)");
    $pdo->exec(
        'INSERT INTO `scheduledTasks` (`stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`, `stImageID`, `stActive`)'
        . " VALUES ('Nightly lab', 'C', 15, 0, 1, 0, '1')"
    );
    $before = $world();
    list($status, $body, $ssh) = $preview($api);
    $want = [
        'from' => 'partclone', 'to' => 'wim', 'allowed' => true, 'token' => $body['token'] ?? null, 'refusals' => [],
        'warnings' => [$https, $winpe],
        'schedules' => ['Nightly lab'], 'notChecked' => ['Old node'],
        'hasData' => false, 'willDelete' => [], 'generations' => [], 'job' => null
    ];
    $t->check("$api, the preview: $status " . json_encode($body), 200 === $status && $want === $body && $ssh);
    $pdo->exec(
        'INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`,'
        . ' `wpmWimSHA256`, `wpmWimSize`, `wpmWimImaging`)'
        . " VALUES (1, 'pe', REPEAT('a', 64), 1, REPEAT('b', 64), 1, REPEAT('c', 64), 1, 1)"
    );
    $with = $preview($api)[1];
    $t->check(
        "$api, with WinPE media only that warning is gone: " . json_encode($with),
        array_merge($want, ['warnings' => [$https]]) === $with
    );
    $pdo->exec('DELETE FROM `winpeMedia`');
    $t->check("$api, the token names the state", $token === ($body['token'] ?? ''));
    list($status, $body, , $raw) = $preview($api, 1, 'edit');
    $t->check(
        "$api, the preview names no storage node and no schedule to a user who may not see them: $raw",
        200 === $status && ['a storage node that you cannot see'] === ($body['notChecked'] ?? null) && [] === ($body['schedules'] ?? null)
            && false === strpos($raw, 'Old node') && false === strpos($raw, 'Nightly lab')
    );
    list(, $body, , $raw) = $preview($api, 1, 'all', ['IER_DENY' => 'storagenode:3,host:1']);
    $t->check(
        "$api, nor when they are of another site: $raw",
        ['a storage node that you cannot see'] === ($body['notChecked'] ?? null) && [] === ($body['schedules'] ?? null)
    );
    list($status, $body) = $preview($api, 2);
    $t->check(
        "$api, the preview of an image with data is a 200 that says why: $status " . json_encode($body),
        200 === $status && [false, '', [['code' => 'data', 'text' => $data]]] === [$body['allowed'], $body['token'], $body['refusals']]
            && ['Old node'] === $body['notChecked']
    );
    list(, $body, , $raw) = $preview($api, 2, 'edit');
    $t->check(
        "$api, a refusal does not name a storage node that the user may not see: $raw",
        ['data'] === array_column($body['refusals'] ?? [], 'code') && false === strpos($raw, 'Main node') && false === strpos($raw, $root)
    );
    $t->check("$api, a preview changes nothing", $before === $world());
    // The one preview that is no answer: an engine of a newer FOG.
    $pdo->exec("UPDATE `images` SET `imageEngine` = 'foo' WHERE `imageID` = 1");
    list($status, $body) = $preview($api);
    $t->check("$api, the preview of an unknown engine: $status " . json_encode($body), 409 === $status && 'Unknown imaging engine.' === $why($body));
}
list($status) = $http('POST', sprintf($apis['v2'][0][1], 2), '{"engine": "wim"}');
$t->check("v2, the preview takes no body: $status", 422 === $status);

// ------------------------------------------------------------- 4. the change

foreach (array_keys($apis) as $api) {
    foreach (['partclone' => 'wim', 'wim' => 'partclone'] as $from => $to) {
        $seed($from);
        $body = ['engine' => $to, 'token' => $preview($api)[1]['token'] ?? ''];
        list($status, $got, $ssh) = $change($api, $body, 1, 'edit');
        $t->check(
            "$api, $from to $to: $status " . json_encode($got),
            200 === $status && ['engine' => $to, 'from' => $from, 'generation' => 8] === $got && $ssh
        );
        $t->check("$api, $from to $to is stored, and the image waits for data: " . $stored(), "$to:8:1" === $stored());
        $t->check("$api, $from to $to revokes the boot PIN", '1' === (string)$pdo->query('SELECT `bpRevoked` FROM `bootPins`')->fetchColumn());
        $rows = ["image|1|Win11|image.edit|allowed|$from to $to"];
        $t->check("$api, $from to $to writes one audit row: " . json_encode($audits()), $rows === $audits());
        $before = $world();
        list($status, $got) = $change($api, $body);
        $t->check("$api, the same request again: $status " . json_encode($got), 409 === $status && $same === $why($got));
        list($status, $got) = $change($api, ['engine' => $from] + $body);
        $t->check("$api, the old token for the way back: $status " . json_encode($got), 409 === $status && $changed === $why($got));
        $t->check("$api, neither changes a thing", $before === $world());
    }
    $seed();
    $pdo->exec('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 2');
    $before = $world();
    list($status, $got) = $change($api, $good, 2);
    $t->check(
        "$api, the change of an image with data gives every reason: $status " . json_encode($got),
        409 === $status && "This image is protected. Turn off Image Protected first. $data" === $why($got) && $before === $world()
    );
}

// ------------------------------------------------------------- 5. edge input

$seed();
$before = $world();
$badEngine = 'Imaging engine must be partclone or wim.';
$badToken = 'token must be the text that the preview gave.';
foreach (array_keys($apis) as $api) {
    $isV2 = 'v2' === $api;
    foreach ([
        'engine' => ['missing' => null, 'null' => 'null', 'a number' => '7', 'a list' => '[]', 'upper case' => '"WIM"', 'empty' => '""'],
        'token' => ['missing' => null, 'null' => 'null', 'a number' => '7', 'a list' => '["x"]', 'empty' => '""']
    ] as $field => $values) {
        foreach ($values as $what => $json) {
            $given = array_filter([$field => $json] + ['engine' => '"wim"', 'token' => "\"$token\""], 'is_string');
            $sent = '{' . implode(', ', array_map(static function (string $key, string $value): string {
                return "\"$key\": $value";
            }, array_keys($given), $given)) . '}';
            // The empty token is a string, so ImageEngineChange refuses it.
            $text = 'engine' === $field ? $badEngine : ('empty' === $what ? 'Open the preview first.' : $badToken);
            list($status, $got, $ssh, $raw) = $change($api, $sent);
            $t->check(
                "$api, $field, $what: $status $raw",
                $isV2
                    ? 422 === $status && [$field] === array_column($got['errors'] ?? [], 'field')
                    : 400 === $status && $text === $why($got)
            );
            $t->check("$api, $field, $what: no SSH session", !$ssh);
        }
    }
    foreach (['no body' => '', 'a list' => '[]', 'no JSON' => '{no json'] as $what => $sent) {
        list($status) = $change($api, $sent);
        $t->check("$api, $what: $status", 400 === $status);
    }
    foreach ([str_repeat('0', 64), 'x', strtoupper($token)] as $wrong) {
        list($status, $got) = $change($api, ['engine' => 'wim', 'token' => $wrong]);
        $t->check("$api, a wrong token: $status " . json_encode($got), 409 === $status && $changed === $why($got));
    }
    list($status, $got) = $change($api, ['engine' => 'partclone', 'token' => $token]);
    $t->check("$api, the engine that it has: $status " . json_encode($got), 409 === $status && $same === $why($got));
    foreach ([0, 'x', '-1', '1.5'] as $id) {
        foreach ([$preview($api, $id), $change($api, $good, $id)] as list($status, , $ssh)) {
            $t->check("$api, the ID $id: $status", 404 === $status && !$ssh);
        }
    }
}
list($status, $got) = $change('v2', $good + ['confirmName' => 'Win11']);
$t->check("v2 refuses a field that it does not know: $status " . json_encode($got), 422 === $status && ['confirmName'] === array_column($got['errors'] ?? [], 'field'));
$t->check('no bad request changes a thing', $before === $world());

// ----------------------------------------------- 6. the other doors stay shut

$text = 'A save cannot change the imaging engine of an image.';
foreach ([
    ['PUT', '/fog/image/1'], ['PATCH', '/fog/image/1'], ['PUT', '/fog/api/v1/image/1'], ['PATCH', '/fog/api/v1/image/1'],
    ['PATCH', '/fog/api/v2/images/1'], ['PUT', '/fog/api/v2/images/1']
] as list($method, $uri)) {
    list($status, $got) = $http($method, $uri, '{"engine": "wim", "token": "' . $token . '"}');
    // v2 refuses the token as a field that an image does not have, and a PUT
    // of v2 needs the whole object.
    if (0 === strpos($uri, '/fog/api/v2/')) {
        $t->check("$method $uri has no field token: $status", 422 === $status);
        $whole = 'PUT' === $method ? $http('GET', $uri)[1] : [];
        list($status, $got) = $http($method, $uri, (string)json_encode(['engine' => 'wim'] + $whole));
    }
    $t->check("$method $uri with another engine: $status " . json_encode($got), 400 === $status && $text === $why($got));
}
// An import leaves an image that this server has alone, in both formats.
foreach ([
    'text/csv' => "name,path,osID,imageTypeID,engine\nWin11,win11,1,1,wim\n",
    'application/json' => '[{"name": "Win11", "path": "win11", "osID": 1, "imageTypeID": 1, "engine": "wim"}]'
] as $type => $sent) {
    foreach (['/fog/image/import', '/fog/api/v1/image/import'] as $uri) {
        list($status, $got) = $http('POST', $uri, $sent, 'import', ['CONTENT_TYPE' => $type]);
        $t->check(
            "POST $uri ($type) with another engine: $status " . json_encode($got),
            202 === $status && 0 === strpos((string)($got['warning'] ?? ''), 'Imported: 0. Already exist: 1. Failed: 0.')
        );
    }
}
$t->check('they change nothing', $before === $world());

// --------------------------------------------- 7. a dead node, a failed query

foreach (array_keys($apis) as $api) {
    $seed();
    $before = $world();
    $env = ['IER_SILENT' => '10.0.0.1'];
    list($status, $got) = $preview($api, 1, 'all', $env);
    $t->check(
        "$api, the preview with a dead enabled node: $status " . json_encode($got),
        200 === $status && [false, '', [['code' => 'unknown', 'text' => $dead]]] === [$got['allowed'], $got['token'], $got['refusals']]
    );
    list($status, $got) = $change($api, $good, 1, 'all', $env);
    $t->check("$api, the change with it: $status " . json_encode($got), 409 === $status && $dead === $why($got) && $before === $world());

    $pdo->exec('RENAME TABLE `imageRestore` TO `imageRestore_off`');
    foreach ([$preview($api), $change($api, $good)] as list($status, $got, , $raw)) {
        $t->check(
            "$api, a failed query is a 500 with no detail: $status $raw",
            500 === $status && false === stripos($raw, 'imageRestore') && false === strpos($raw, 'SQLSTATE') && 0 === strpos($why($got), 'An internal error occurred.')
        );
    }
    $pdo->exec('RENAME TABLE `imageRestore_off` TO `imageRestore`');
    $t->check("$api, a failed query changes nothing", $before === $world());

    $env = ['IER_SILENT' => '10.0.0.3'];
    list($status, $got) = $preview($api, 1, 'all', $env);
    $t->check(
        "$api, the preview with a dead disabled node names it: $status " . json_encode($got),
        200 === $status && true === $got['allowed'] && ['Old node'] === $got['notChecked']
    );
    list($status) = $change($api, ['engine' => 'wim', 'token' => $got['token']], 1, 'all', $env);
    $t->check("$api, the change with it: $status " . $stored(), 200 === $status && 'wim:8:1' === $stored());
}
// The code of each refusal, as the handler throws it.
$code = static function (callable $work): string {
    try {
        $work();
    } catch (RouteProblem $e) {
        $own = json_decode((string)$e->body(), true)['code'] ?? null;
        // The server logs an unregistered code and answers another one.
        if (null !== $own && !\FOG\Router\ProblemCode::isRegistered($own)) {
            return "unregistered $own";
        }
        return $e->getCode() . ' ' . \FOG\Router\Problem::build($e->getCode(), (string)$e->body())['code'];
    }
    return 'an answer';
};
$ask = static function (?string $body) use ($code): string {
    return $code(static function () use ($body) {
        if (null === $body) {
            return RouteImages::imageEngine(1);
        }
        \FOG\Router\RouteRequest::useBody(json_decode($body));
        return RouteImages::imageEngineChange(1);
    });
};
$seed();
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
$t->check('the code of a bad request: ' . $ask('{"engine": "foo", "token": "x"}'), '400 request.invalid' === $ask('{"engine": "foo", "token": "x"}'));
$t->check('the code of a missing token: ' . $ask('{"engine": "wim"}'), '400 request.invalid' === $ask('{"engine": "wim"}'));
$t->check('the code of an empty token: ' . $ask('{"engine": "wim", "token": ""}'), '400 request.invalid' === $ask('{"engine": "wim", "token": ""}'));
$t->check('the code of a refusal: ' . $ask('{"engine": "wim", "token": "x"}'), '409 request.conflict' === $ask('{"engine": "wim", "token": "x"}'));
$pdo->exec('RENAME TABLE `imageRestore` TO `imageRestore_off`');
$got = [$ask(null), $ask('{"engine": "wim", "token": "x"}')];
$pdo->exec('RENAME TABLE `imageRestore_off` TO `imageRestore`');
$t->check('the code of a failed query: ' . json_encode($got), ['500 server.internal', '500 server.internal'] === $got);

// ------------------------------------------------------------- 8. two at once

foreach (array_keys($apis) as $api) {
    $uri = sprintf($apis[$api][1][1], 1);
    $seed();
    $env = $headers('all', ['HTTP_FOG_API_TOKEN' => '', 'HTTP_FOG_USER_TOKEN' => '']);
    $both = wsafeConcurrent(__FILE__, $database, array_fill(0, 2, ['POST', $uri, (string)json_encode($good), $env]));
    $codes = array_column($both, 'status');
    sort($codes);
    $t->check(
        "$api, two changes at once: one is done, one is refused: " . json_encode(array_column($both, 'body')),
        [200, 409] === $codes && 'wim:8:1' === $stored() && 1 === count($audits())
    );
    $seed();
    $key = ['HTTP_IDEMPOTENCY_KEY' => "ier-$api"];
    list($first, $body) = $change($api, $good, 1, 'all', $key);
    list($again, $replay, $ssh) = $change($api, $good, 1, 'all', $key);
    $t->check(
        "$api, the same Idempotency-Key gets the stored answer: " . json_encode([$first, $again, $replay]),
        200 === $first && 200 === $again && $body === $replay && !$ssh && 'wim:8:1' === $stored() && 1 === count($audits())
    );
}

// ------------------------------------------------------------- 9. the documents

$fields = ['from', 'to', 'allowed', 'token', 'refusals', 'warnings', 'schedules', 'notChecked', 'hasData', 'willDelete', 'generations', 'job'];
foreach (['unversioned' => false, 'v1' => true] as $which => $versioned) {
    $path = OpenAPI::document($versioned)['paths']['/image/{id}/engine'] ?? [];
    $properties = static function (string $verb) use ($path): array {
        return array_keys($path[$verb]['responses']['200']['content']['application/json']['schema']['properties'] ?? []);
    };
    $t->check("the $which document has the preview", $fields === $properties('get') && 'Image_GetEngineChange' === $path['get']['operationId']);
    $t->check(
        "the $which document has the change",
        ['engine', 'from', 'generation'] === $properties('post') && 'Image_ChangeEngine' === $path['post']['operationId']
            && ['engine', 'token'] === $path['post']['requestBody']['content']['application/json']['schema']['required']
    );
    foreach (['get', 'post'] as $verb) {
        $t->check(
            "the $which document, $verb: 404, 409, 500 and image.edit",
            isset($path[$verb]['responses']['404'], $path[$verb]['responses']['409'], $path[$verb]['responses']['500'])
                && 'image.edit' === $path[$verb]['x-fog-permission']
        );
    }
}
$document = V2OpenAPI::document();
$schemas = $document['components']['schemas'];
$t->check('the v2 document has the schema of the preview', $fields === array_keys($schemas['ImageEnginePreview']['properties'] ?? []));
$t->check('and of a refusal, a change and its answer', [['code', 'text'], ['engine', 'token'], ['engine', 'from', 'generation']] === [
    $schemas['ImageEngineRefusal']['required'], $schemas['ImageEngineChange']['required'], $schemas['ImageEngineChanged']['required']
]);
$t->check('the preview has no request body, the change has one', [false, true] === [
    isset($document['paths']['/images/{id}/actions/preview-engine']['post']['requestBody']),
    isset($document['paths']['/images/{id}/actions/change-engine']['post']['requestBody'])
]);
$t->check('the v2 document names no v1 path for the engine', false === strpos($schemas['Image']['properties']['engine']['description'], '/image/{id}'));

$t->finish();
