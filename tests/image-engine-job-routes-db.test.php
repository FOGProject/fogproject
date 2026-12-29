<?php
/**
 * The change of the imaging engine of an image with data on the REST API
 * (#3643). tests/image-engine-routes-db.test.php has the change of an image
 * with no data.
 *
 * FOG_TEST_SERIAL: section 6 lets two requests race for a server-wide lock (GET_LOCK) that has a wait limit.
 *
 * THE RISK. The start deletes every file of an image. So a token without
 * image.edit or image.delete, or outside the scope of the image or of a host
 * that uses it, must delete nothing, and no storage node is even asked. A
 * client that sends the body of before must get the answers of before.
 *
 * Each request runs in its own process, through the real router, sign-in and
 * ImageEngineJob. The SSH session works on the local disk and counts its
 * connects, and the question if a port answers is a stand-in.
 *
 *  1. The permissions and the routes, by the real resolvers and dispatcher.
 *  2. Who asks: view, edit or delete only, another site, a host out of scope.
 *  3. The read: with and without image.delete, and while a job runs.
 *  4. The start: each kind of image and of deleteData, and a failed query.
 *  5. The retry and the cancel, and the way to the end of a job.
 *  6. Two at once, and the same Idempotency-Key twice.
 *  7. The other doors stay shut: a PUT of dataState and a DELETE.
 *  8. The three OpenAPI documents.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-job-routes-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

/**
 * The rig of a request in a child process.
 *
 * IEJR_CONNECTS names the file that gets a line for each SSH connect,
 * IEJR_DENY the objects that the user may not see, each as node:ID, and
 * IEJR_ZONE the zone of the stored times.
 *
 * @return void
 */
function apiRouteRigHook()
{
    require_once __DIR__ . '/lib/image-engine-job-ssh.php';
    /** Tells the parent about each connect. */
    class IejrSsh extends IejSsh
    {
        public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
        {
            file_put_contents((string)getenv('IEJR_CONNECTS'), "x\n", FILE_APPEND);
            return parent::connect($host, $port, $autologin, $connectmethod);
        }
    }
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new IejrSsh());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new IejProbe());
    if (getenv('IEJR_ZONE')) {
        FogTestHarness::setStatic('FOGBase', 'TimeZone', getenv('IEJR_ZONE'));
    }
    // No node is this server, so each one is asked for its SSH port.
    FogTestHarness::setStatic('FOGBase', 'ips', []);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) {
            if (in_array($arguments['node'] . ':' . $arguments['id'], explode(',', (string)getenv('IEJR_DENY')), true)) {
                $arguments['allowed'] = false;
            }
        }
    );
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine job routes DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Auth\Authorization;
use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\RouteImages;
use FOG\Router\RouteProblem;
use FOG\Router\RouteRequest;
use FOG\Router\V2Handler;
use FOG\Router\V2OpenAPI;
use FOG\Router\V2Routes;

$rig = new IejRig('enginejobroutes');
$root = $rig->root;
$t = new FogChecks();
$connects = "$root.connects";
register_shutdown_function('widRemove', $connects);

const TOKENS = [
    'full' => ['image.view', 'image.edit', 'image.delete', 'storagenode.view'],
    'edit' => ['image.view', 'image.edit', 'storagenode.view'],
    'delete' => ['image.view', 'image.delete', 'storagenode.view'],
    'view' => ['image.view', 'storagenode.view'],
    // It may delete, and sees no storage node.
    'blind' => ['image.view', 'image.edit', 'image.delete'],
    // Edit only, and sees no storage node.
    'plain' => ['image.view', 'image.edit'],
];
// The API settings, the users and the tokens. The rig clears the settings.
$seed = static function (bool $withData = true) use ($rig): void {
    $rig->seed();
    foreach (['users', 'os', 'apiTokens', 'sites', 'siteUserMembers', 'siteHostMembers'] as $table) {
        $rig->sql("DELETE FROM `$table`");
    }
    wsafeSeed($rig->db);
    $issue = $rig->db->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
    foreach (TOKENS as $who => $scopes) {
        $issue->execute([$who, hash('sha256', "fog_iejr_$who"), json_encode($scopes)]);
    }
    if ($withData) {
        $rig->put('n1/win11/d1p1.img');
    }
};
// A job of image 1, with these columns.
$job = static function (string $set = '') use ($rig, $seed): void {
    $seed();
    $rig->request();
    if ('' !== $set) {
        $rig->sql("UPDATE `imageEngineJobs` SET $set");
    }
};
$stopped = "`iejState` = 'failed', `iejStarted` = '2030-01-01 00:00:00', `iejReason` = '{\"code\":\"data_back\",\"nodeID\":1,\"what\":\"$root/n1/win11\"}'";
// Host 1 uses image 1. The user is in site 10, and the host in this one.
$sites = static function (int $ofHost) use ($rig): void {
    $rig->sql(
        "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'a'), (20, 'b')",
        'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)',
        "INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($ofHost, 1)"
    );
};
// The user has no full access, so the sites bound them.
$bounded = ['SNAP_PERMS' => implode(',', TOKENS['full'])];
// Every row but the audit log: each request writes an access row there.
$world = static function () use ($rig): array {
    return array_diff_key($rig->world(), ['auditLog' => 1]);
};
// The rows of the changes.
$audits = static function () use ($rig): array {
    return array_map(static function (array $row): string {
        return implode(' ', [$row[0], $row[1], $row[4]]) . ': ' . $row[5];
    }, $rig->audits());
};
$headers = static function (string $who, array $env = []) use ($connects): array {
    return $env + ['HTTPS' => 'on', 'IEJR_CONNECTS' => $connects, 'HTTP_AUTHORIZATION' => "Bearer fog_iejr_$who"];
};
// The operations of each API, with %s for the ID.
$apis = [
    'unversioned' => ['/fog/image/%s/engine', '/fog/image/%s/engine', '/fog/image/%s/engine/retry', '/fog/image/%s/engine/cancel'],
    'v1' => ['/fog/api/v1/image/%s/engine', '/fog/api/v1/image/%s/engine', '/fog/api/v1/image/%s/engine/retry', '/fog/api/v1/image/%s/engine/cancel'],
    'v2' => array_map(static function (string $action): string {
        return "/fog/api/v2/images/%s/actions/$action";
    }, ['preview-engine', 'change-engine', 'retry-engine-change', 'cancel-engine-change']),
];
/**
 * One request: [status, body, SSH connects, the raw body, the headers].
 */
$http = static function (string $method, string $uri, string $body = '', string $who = 'full', array $env = []) use ($rig, $connects, $headers): array {
    file_put_contents($connects, '');
    $r = wsafeRequest(__FILE__, $rig->database, $method, $uri, $body, $headers($who, $env), false);
    return [$r['status'], json_decode($r['body'], true) ?: [], count((array)file($connects)), $r['body'], $r['headers']];
};
$ask = static function (string $api, string $what, $body = '', string $who = 'full', array $env = [], $id = 1) use ($apis, $http): array {
    $at = array_search($what, ['read', 'change', 'retry', 'cancel'], true);
    return $http(
        'read' === $what && 'v2' !== $api ? 'GET' : 'POST',
        sprintf($apis[$api][$at], $id),
        is_string($body) ? $body : (string)json_encode($body),
        $who,
        $env
    );
};
// The text of a refusal, on each API.
$why = static function (array $body): string {
    return (string)($body['errors'][0]['message'] ?? $body['error'] ?? $body['detail'] ?? '');
};
$good = static function () use ($rig): array {
    return ['engine' => 'wim', 'token' => $rig->preview()['token'], 'deleteData' => true];
};
// The job as an API sends it. v2 sends a time in UTC, and null for a value that
// is not there (ADR 0050).
$asSent = static function (string $api, array $view): array {
    foreach ('v2' === $api ? ['created', 'updated', 'createdBy'] : [] as $field) {
        $view[$field] = '' === $view[$field] ? null : $view[$field];
        if ('createdBy' !== $field && null !== $view[$field]) {
            $view[$field] = gmdate('Y-m-d\TH:i:s\Z', (new \DateTime($view[$field], \FOG\Base\FOGBase::storageTimeZone()))->getTimestamp());
        }
    }
    return $view;
};
$hasData = "This image has data: $root/n1/win11 on the storage node node1.";
$noData = 'This image has no data now. Open the preview again.';
$outside = '1 host outside your sites uses this image.';
$requested = 'image.engine.delete.requested allowed image.delete: partclone to wim';
$retried = 'image.engine.delete.retried allowed image.delete: partclone to wim, files deleted';
$jobKeys = ['from', 'to', 'state', 'started', 'message', 'needsHelp', 'createdBy', 'created', 'updated', 'canRetry', 'canCancel'];

// ------------------------------------------- 1. the permissions and the routes

$define = new \ReflectionMethod(Route::class, 'defineRoutes');
if (PHP_VERSION_ID < 80100) {
    $define->setAccessible(true);
}
$router = Route::newDispatcher(static function (\FastRoute\RouteCollector $r) use ($define) {
    $define->invoke(null, $r);
});
$actions = (array)(new \ReflectionClassConstant(V2Routes::class, 'ACTIONS'))->getValue();
$bodies = (array)(new \ReflectionClassConstant(V2Handler::class, 'WITH_BODY'))->getValue();
foreach ([
    'retry' => ['imageengineretry', 'imageEngineRetry', 'image.delete', 'retry-engine-change', 'retryEngineChange'],
    'cancel' => ['imageenginecancel', 'imageEngineCancel', 'image.edit', 'cancel-engine-change', 'cancelEngineChange']
] as $what => list($name, $target, $permission, $path, $op)) {
    $got = Authorization::resolveApiPermission($name);
    $t->check("$name needs $permission, got " . json_encode($got), $permission === $got);
    $hit = $router->dispatch('POST', "/image/5/engine/$what");
    $t->check(
        "POST /image/5/engine/$what is $name",
        \FastRoute\Dispatcher::FOUND === $hit[0] && $name === $hit[1]['name']
            && [Route::class, $target] === $hit[1]['target'] && ['id' => '5'] === $hit[2]
    );
    $t->check(
        "a GET of /image/5/engine/$what is refused",
        \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch('GET', "/image/5/engine/$what")[0]
    );
    $action = $actions["/images/{id}/actions/$path"] ?? [];
    $t->check(
        "v2 $path is the route $name, so it has the same permission, and takes no body",
        ['image', $name, $op] === [$action['class'] ?? '', $action['route'] ?? '', $action['op'] ?? ''] && !in_array($op, $bodies, true)
    );
}

// ------------------------------------------------------------- 2. who asks

foreach (['change' => $seed, 'retry' => static function () use ($job, $stopped) {
    $job($stopped);
}, 'cancel' => $job] as $what => $setup) {
    $setup();
    $body = 'change' === $what ? $good() : '';
    $before = $world();
    foreach (array_keys($apis) as $api) {
        foreach (['view', 'cancel' === $what ? 'delete' : 'edit', 'delete'] as $who) {
            list($status, , $ssh, $raw, $sent) = $ask($api, $what, $body, $who);
            $t->check("$api, the $what as '$who' is a 403 with no SSH session: $status $raw", 403 === $status && 0 === $ssh);
            $scope = 'cancel' === $what || 'delete' === $who ? 'image.edit' : 'image.delete';
            if ('view' !== $who) {
                $t->check(
                    "$api, the $what as '$who' names the scope $scope: " . ($sent['www-authenticate'] ?? ''),
                    false !== strpos($sent['www-authenticate'] ?? '', "scope=\"$scope\"")
                );
            }
        }
        // The user of a token with every scope has no image.delete.
        if ('cancel' !== $what) {
            list($status, , $ssh, $raw) = $ask($api, $what, $body, 'full', ['SNAP_PERMS' => implode(',', TOKENS['edit'])]);
            $t->check("$api, the $what of a user without image.delete is a 403: $status $raw", 403 === $status && 0 === $ssh);
        }
        // Before the body: the answer of a missing image.
        list($none, $absent, $ssh) = $ask($api, $what, $body, 'full', [], 99);
        $t->check("$api, the $what of a missing image: $none", 404 === $none && 0 === $ssh);
        foreach ('change' === $what ? [$body, '{no json'] : [$body] as $sent) {
            list($status, $hidden, $ssh, $raw) = $ask($api, $what, $sent, 'full', ['IEJR_DENY' => 'image:1']);
            unset($hidden['instance'], $absent['instance']);
            // The unversioned routes answer 403 for every class (ADR 0050).
            $t->check(
                "$api, the $what of an image of another site: $status $raw",
                0 === $ssh && false === strpos($raw, 'Win11')
                    && ('unversioned' === $api ? 403 === $status : 404 === $status && $absent === $hidden)
            );
        }
    }
    $t->check("no refused $what changes a thing, and none has an audit row", $before === $world() && [] === $audits());
    // A cancel deletes nothing, so the hosts do not count.
    $sites(20);
    foreach ('cancel' === $what ? ['v1'] : array_keys($apis) as $api) {
        list($status, $got, $ssh, $raw) = $ask($api, $what, $body, 'full', $bounded);
        $t->check(
            "$api, the $what with a host out of the scope: $status $raw",
            'cancel' === $what
                ? 200 === $status
                : 409 === $status && $outside === $why($got) && 0 === $ssh && $before === $world() && [] === $audits()
        );
    }
    if ('cancel' !== $what) {
        $rig->sql('UPDATE `siteHostMembers` SET `shmSiteID` = 10');
        list($status, , , $raw) = $ask('v1', $what, $body, 'full', $bounded);
        $t->check("v1, the $what with that host in the scope: $status $raw", 202 === $status);
    }
}

// ------------------------------------------------------------- 3. the read

foreach (array_keys($apis) as $api) {
    $seed();
    $rig->put('n5/win11/f');
    $rig->archive(2);
    $rig->archive(3, 3);
    $before = $world();
    list($status, $body, $ssh, $raw) = $ask($api, 'read');
    $t->check(
        "$api, with image.delete the read is allowed, and names what goes: $status $raw",
        200 === $status && $ssh > 0 && true === $body['allowed'] && $rig->preview()['token'] === $body['token'] && [] === $body['refusals']
            && true === $body['hasData'] && [2, 3] === $body['generations'] && null === $body['job'] && !isset($body['name'])
            && [
                ['node' => 'node1', 'folder' => "$root/n1/win11", 'outside' => false],
                ['node' => 'node5', 'folder' => "$root/n5/win11", 'outside' => true]
            ] === $body['willDelete']
    );
    list($status, $body, , $raw) = $ask($api, 'read', '', 'edit');
    $t->check(
        "$api, without it the read is the one of before, and says that there is data: $status $raw",
        200 === $status && [false, ''] === [$body['allowed'], $body['token']]
            && ['generations', 'data', 'data'] === array_column($body['refusals'], 'code')
            && ['code' => 'data', 'text' => $hasData] === $body['refusals'][1]
            && [true, [], [], null] === [$body['hasData'], $body['willDelete'], $body['generations'], $body['job']]
    );
    foreach (['plain', 'blind'] as $who) {
        list($status, $body, , $raw) = $ask($api, 'read', '', $who);
        $t->check(
            "$api, the read as '$who' names no folder and no storage node: $raw",
            200 === $status && [false, true, []] === [$body['allowed'], $body['hasData'], $body['willDelete']]
                && false === strpos($raw, 'node1') && false === strpos(str_replace('\\/', '/', $raw), $root)
        );
    }
    $t->check("$api, a read changes nothing", $before === $world() && [] === $audits());
    $seed(false);
    list($status, $body, , $raw) = $ask($api, 'read');
    $t->check(
        "$api, the read of an image with no data: $status $raw",
        200 === $status && [true, false, [], [], null]
            === [$body['allowed'], $body['hasData'], $body['willDelete'], $body['generations'], $body['job']]
    );
    foreach (['queued' => '', 'failed' => $stopped] as $state => $set) {
        $job($set);
        $before = $world();
        list($status, $body, $ssh, $raw) = $ask($api, 'read');
        $view = $rig->call('view');
        $t->check(
            "$api, the read of a $state job asks no storage node: $status, $ssh connects, $raw",
            200 === $status && 0 === $ssh && $state === $view['state'] && $jobKeys === array_keys($view) && [
                'from' => 'partclone', 'to' => 'wim', 'allowed' => false, 'token' => '',
                'refusals' => [['code' => 'state', 'text' => 'This image cannot be used now. Its imaging engine is being changed.']],
                'warnings' => [], 'schedules' => [], 'notChecked' => [],
                'hasData' => true, 'willDelete' => [], 'generations' => [], 'job' => $asSent($api, $view)
            ] === $body && $before === $world()
        );
    }
    list(, $body, $ssh, $raw) = $ask($api, 'read', '', 'plain');
    $t->check(
        "$api, a job does not name a storage node that the user may not see: $raw",
        0 === $ssh && false !== strpos($body['job']['message'], 'cannot see') && false === strpos($raw, 'node1')
            && false === strpos(str_replace('\\/', '/', $raw), $root)
    );
}
$seed();
$rig->sql('UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 1');
foreach (['unversioned' => '', 'v1' => '', 'v2' => null] as $api => $none) {
    list($status, $body, $ssh, $raw) = $ask($api, 'read');
    $t->check(
        "$api, a change that FOG has no record of can be canceled: $status $raw",
        200 === $status && 0 === $ssh && [true, false, true, $none, $none, $none] === [
            $body['job']['needsHelp'], $body['job']['canRetry'], $body['job']['canCancel'],
            $body['job']['createdBy'], $body['job']['created'], $body['job']['updated']
        ]
    );
}

// The times, on a server that stores them in its own zone (5:30 ahead of UTC).
$job("`iejCreated` = '2026-06-01 03:00:00', `iejUpdated` = '2026-06-01 12:30:00'");
foreach ([
    'unversioned' => ['2026-06-01 03:00:00', '2026-06-01 12:30:00'],
    'v1' => ['2026-06-01 03:00:00', '2026-06-01 12:30:00'],
    'v2' => ['2026-05-31T21:30:00Z', '2026-06-01T07:00:00Z']
] as $api => $times) {
    $body = $ask($api, 'read', '', 'full', ['IEJR_ZONE' => 'Asia/Kolkata'])[1];
    $t->check("$api, the times of a job: " . json_encode($body['job']), $times === [$body['job']['created'], $body['job']['updated']]);
}

// ------------------------------------------------------------- 4. the start

foreach (array_keys($apis) as $api) {
    $isV2 = 'v2' === $api;
    $seed(false);
    $body = $good();
    $before = $world();
    list($status, $got) = $ask($api, 'change', $body);
    $t->check(
        "$api, no data and deleteData true: $status " . json_encode($got),
        409 === $status && $noData === $why($got) && 'request.conflict' === ($got['code'] ?? '') && $before === $world() && [] === $audits()
    );
    foreach (['false' => ['deleteData' => false], 'missing' => []] as $what => $given) {
        $seed(false);
        list($status, $got) = $ask($api, 'change', $given + array_diff_key($good(), ['deleteData' => 1]), 'edit');
        $t->check(
            "$api, no data and deleteData $what: $status " . json_encode($got),
            200 === $status && ['engine' => 'wim', 'from' => 'partclone', 'generation' => 5] === $got
                && ['image.engine.changed allowed image.edit: partclone to wim'] === $audits() && null === $rig->job()
        );
    }

    $seed();
    $body = $good();
    $before = $world();
    foreach (['false' => ['deleteData' => false], 'missing' => []] as $what => $given) {
        list($status, $got) = $ask($api, 'change', $given + array_diff_key($body, ['deleteData' => 1]));
        $t->check(
            "$api, data and deleteData $what: $status " . json_encode($got),
            409 === $status && $hasData === $why($got) && 'request.conflict' === ($got['code'] ?? '')
        );
    }
    foreach (['null' => null, 'a text' => 'true', '1' => 1, 'a list' => []] as $what => $value) {
        list($status, $got, $ssh, $raw) = $ask($api, 'change', ['deleteData' => $value] + $body);
        $t->check(
            "$api, deleteData is $what: $status $raw",
            0 === $ssh && ($isV2
                ? 422 === $status && ['deleteData'] === array_column($got['errors'] ?? [], 'field')
                : 400 === $status && 'request.invalid' === ($got['code'] ?? '') && 'deleteData must be true or false.' === $why($got))
        );
    }
    foreach (['engine' => 'WIM', 'token' => ''] as $field => $value) {
        list($status, , $ssh, $raw) = $ask($api, 'change', [$field => $value] + $body);
        $t->check("$api, a bad $field with deleteData: $status $raw", ($isV2 ? 422 : 400) === $status && 0 === $ssh);
    }
    if ($isV2) {
        list($status, $got) = $ask($api, 'change', $body + ['confirmName' => 'Win11']);
        $t->check("v2, an unknown field: $status", 422 === $status && ['confirmName'] === array_column($got['errors'] ?? [], 'field'));
    }
    list($status, $got) = $ask($api, 'change', ['token' => str_repeat('0', 64)] + $body);
    $t->check(
        "$api, a token of another state: $status " . json_encode($got),
        409 === $status && 'The image or a storage node changed after the preview. Open the preview again.' === $why($got)
    );
    list($status, , , $raw) = $rig->failing('INSERT', 'imageEngineJobs', '1', static function () use ($ask, $api, $body) {
        return $ask($api, 'change', $body);
    });
    $t->check(
        "$api, the job is not stored: $status $raw",
        500 === $status && false === stripos($raw, 'imageEngineJobs') && false === strpos($raw, 'SQLSTATE')
    );
    $t->check("$api, none of them changes a thing", $before === $world() && [] === $audits());

    list($status, $got, , $raw) = $ask($api, 'change', $body);
    $t->check(
        "$api, data and deleteData true: $status $raw",
        202 === $status && ['job' => $asSent($api, $rig->call('view'))] === $got && 'queued' === $got['job']['state'] && 'snapshot' === $got['job']['createdBy']
    );
    $t->check(
        "$api, the image cannot be used, and its files are still there: " . json_encode($audits()),
        '2' === $rig->image()['imageDataState'] && $rig->has('n1/win11/d1p1.img') && [$requested] === $audits()
    );
    $before = $world();
    foreach ([$body, array_diff_key($body, ['deleteData' => 1])] as $again) {
        list($status, $got) = $ask($api, 'change', $again);
        $t->check(
            "$api, a job is there already: $status " . json_encode($got),
            409 === $status && $before === $world() && [$requested] === $audits()
        );
    }
}
// The question about the hosts fails. SiteScope reads a list of sites that it
// cannot read as no host in scope, so that one refuses.
$seed();
$sites(10);
$body = $good();
$before = $world();
foreach (['siteHostMembers' => 409, 'tasks' => 500] as $table => $refused) {
    $rig->sql("RENAME TABLE `$table` TO `iejr_off`");
    foreach (array_keys($apis) as $api) {
        list($status, , $ssh, $raw) = $ask($api, 'change', $body, 'full', $bounded);
        $t->check(
            "$api, $table cannot be read: $status $raw",
            $refused === $status && 0 === $ssh && false === stripos($raw, $table) && false === strpos($raw, 'SQLSTATE')
        );
    }
    $rig->sql("RENAME TABLE `iejr_off` TO `$table`");
}
$t->check('and no job is there', $before === $world() && [] === $audits());

// ------------------------------------------------- 5. the retry and the cancel

$notStopped = 'This change is not stopped.';
$notChanging = 'The imaging engine of this image is not being changed.';
$isBusy = 'FOG deletes files of this image now. Try again in a minute.';
foreach (array_keys($apis) as $api) {
    $seed();
    foreach (['retry' => $notStopped, 'cancel' => $notChanging] as $what => $text) {
        list($status, $got) = $ask($api, $what);
        $t->check(
            "$api, the $what with no job: $status " . json_encode($got),
            409 === $status && $text === $why($got) && 'request.conflict' === ($got['code'] ?? '') && [] === $audits()
        );
    }
    $job();
    $before = $world();
    list($status, $got) = $ask($api, 'retry');
    $t->check("$api, the retry of a job that runs: $status " . json_encode($got), 409 === $status && $notStopped === $why($got) && $before === $world());

    $job($stopped);
    $before = $world();
    list($status, $got) = $ask($api, 'retry', '', 'blind');
    $t->check(
        "$api, the retry with files on a hidden storage node: $status " . json_encode($got),
        409 === $status && 'This image has data on a storage node that you cannot see. Ask an administrator.' === $why($got)
    );
    if ('v2' === $api) {
        foreach (['retry', 'cancel'] as $what) {
            list($status) = $ask($api, $what, '{"a": 1}');
            $t->check("v2, the $what refuses a body: $status", 422 === $status);
        }
    }
    foreach (['retry' => 'UPDATE', 'cancel' => 'DELETE'] as $what => $verb) {
        list($status, , , $raw) = $rig->failing($verb, 'imageEngineJobs', '1', static function () use ($ask, $api, $what) {
            return $ask($api, $what);
        });
        $t->check("$api, the $what is not stored: $status $raw", 500 === $status && false === stripos($raw, 'imageEngineJobs'));
    }
    $t->check("$api, none of them changes a thing", $before === $world() && [] === $audits());
    // The other APIs read no body for a retry, as for every such route.
    list($status, $got, $ssh, $raw) = $ask($api, 'retry', 'v2' === $api ? '' : '{"a": 1}');
    $t->check(
        "$api, the retry of a stopped job: $status $raw",
        202 === $status && ['job' => $asSent($api, $rig->call('view'))] === $got && 'queued' === $got['job']['state'] && 0 === $ssh && [$retried] === $audits()
    );

    foreach ([
        'before the first delete' => ['', ['state' => 0, 'deleted' => false], ''],
        'after the first delete' => [$stopped, ['state' => 1, 'deleted' => true], ', files deleted']
    ] as $when => list($set, $answer, $more)) {
        $job($set);
        $rig->sql('UPDATE `imageEngineJobs` SET `iejBusy` = NOW()');
        $before = $world();
        list($status, $got) = $ask($api, 'cancel', '', 'edit');
        $t->check(
            "$api, the cancel $when while a delete runs: $status " . json_encode($got),
            409 === $status && $isBusy === $why($got) && $before === $world() && [] === $audits()
        );
        $rig->sql('UPDATE `imageEngineJobs` SET `iejBusy` = NULL');
        list($status, $got, $ssh) = $ask($api, 'cancel', '', 'edit');
        $image = $rig->image();
        $t->check(
            "$api, the cancel $when: $status " . json_encode($got),
            200 === $status && $answer === $got && 0 === $ssh && null === $rig->job()
                && ['partclone', (string)$answer['state']] === [$image['imageEngine'], $image['imageDataState']]
        );
        $row = "image.engine.delete.canceled allowed image.edit: partclone to wim$more";
        list($status, $got) = $ask($api, 'cancel', '', 'edit');
        $t->check(
            "$api, a second cancel $when, with one audit row: $status " . json_encode($audits()),
            409 === $status && $notChanging === $why($got) && [$row] === $audits()
        );
    }
}
// From the start to the end, with the passes of the service.
$seed();
list($status) = $ask('v1', 'change', $good());
$rig->pass();
$body = $ask('v1', 'read')[1];
$t->check("after a pass the files are gone, and the read says so: $status " . json_encode($body['job']), 'settling' === ($body['job']['state'] ?? '') && !$rig->has('n1/win11'));
$rig->settled();
$rig->pass();
$body = $ask('v1', 'read')[1];
$t->check(
    'after the last pass the engine is changed, and there is no job: ' . json_encode($body),
    ['wim', 'partclone', true, false, null] === [$body['from'], $body['to'], $body['allowed'], $body['hasData'], $body['job']]
);
// The code of each refusal, as the service throws it. The answer has the
// generic code of its status, as for the change of an image with no data.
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
    } catch (\Error $e) {
        return $e->getMessage();
    }
    return 'an answer';
};
$start = static function (array $body) use ($code): string {
    return $code(static function () use ($body) {
        RouteRequest::useBody(json_decode((string)json_encode($body)));
        return RouteImages::imageEngineChange(1);
    });
};
$retry = static function () use ($code): string {
    return $code(static function () {
        return RouteImages::imageEngineRetry(1);
    });
};
$cancel = static function () use ($code): string {
    return $code(static function () {
        return RouteImages::imageEngineCancel(1);
    });
};
$seed(false);
$got = [$start($good()), $start(['deleteData' => 1] + $good()), $retry(), $cancel()];
$t->check(
    'the codes of the refusals: ' . json_encode($got),
    ['409 request.conflict', '400 request.invalid', '409 request.conflict', '409 request.conflict'] === $got
);
$seed();
$body = $good();
$got = [$rig->failing('INSERT', 'imageEngineJobs', '1', static function () use ($start, $body) {
    return $start($body);
})];
$job($stopped);
$got[] = $rig->failing('UPDATE', 'imageEngineJobs', '1', $retry);
$got[] = $rig->failing('DELETE', 'imageEngineJobs', '1', $cancel);
$t->check('the code of a failed query: ' . json_encode($got), array_fill(0, 3, '500 server.internal') === $got);

// ------------------------------------------------------------- 6. two at once

foreach (array_keys($apis) as $api) {
    foreach (['change' => [202, $seed, $requested], 'retry' => [202, static function () use ($job, $stopped) {
        $job($stopped);
    }, $retried], 'cancel' => [200, $job, 'image.engine.delete.canceled allowed image.edit: partclone to wim']] as $what => list($done, $setup, $row)) {
        $setup();
        $body = 'change' === $what ? $good() : '';
        $request = [
            'POST',
            sprintf($apis[$api][['change' => 1, 'retry' => 2, 'cancel' => 3][$what]], 1),
            '' === $body ? '' : (string)json_encode($body),
            $headers('full', ['HTTP_FOG_API_TOKEN' => '', 'HTTP_FOG_USER_TOKEN' => ''])
        ];
        $both = wsafeConcurrent(__FILE__, $rig->database, [$request, $request]);
        $codes = array_column($both, 'status');
        sort($codes);
        $t->check(
            "$api, two at once, the $what: one is done, one is refused: " . json_encode(array_column($both, 'body')),
            [$done, 409] === $codes && [$row] === $audits() && ('cancel' === $what) === (null === $rig->job())
        );
        $setup();
        $body = 'change' === $what ? $good() : '';
        $key = ['HTTP_IDEMPOTENCY_KEY' => "iejr-$api-$what"];
        list($first, $answer) = $ask($api, $what, $body, 'full', $key);
        $before = $world();
        list($again, $replay, $ssh) = $ask($api, $what, $body, 'full', $key);
        $t->check(
            "$api, the same Idempotency-Key twice, the $what: " . json_encode([$first, $again, $replay]),
            [$done, $done] === [$first, $again] && $answer === $replay && 0 === $ssh && $before === $world() && [$row] === $audits()
        );
    }
}

// The stored preview of a token with image.delete names the folder. A token of
// the same user without it gets a refusal and no part of that answer.
$seed();
$key = ['HTTP_IDEMPOTENCY_KEY' => 'iejr-preview'];
$first = $ask('v2', 'read', '', 'full', $key);
$narrow = $ask('v2', 'read', '', 'edit', $key);
$again = $ask('v2', 'read', '', 'full', $key);
$t->check(
    "v2, the preview: a narrower token does not get the stored answer: $narrow[0] $narrow[3]",
    200 === $first[0] && [] !== $first[1]['willDelete'] && 422 === $narrow[0] && 'idempotency.key_reused' === ($narrow[1]['code'] ?? '')
        && false === strpos($narrow[3], 'win11') && false === strpos($narrow[3], (string)$first[1]['token'])
);
$t->check('v2, the preview: the same token gets it again', 200 === $again[0] && $first[1] === $again[1]);

// ------------------------------------------------ 7. the other doors stay shut

$job();
$before = $world();
foreach (['/fog/image/1', '/fog/api/v1/image/1', '/fog/api/v2/images/1'] as $uri) {
    list($status, $got) = $http('DELETE', $uri);
    $t->check(
        "DELETE $uri while a job runs: $status " . json_encode($got),
        409 === $status
            && 'The imaging engine of an image is being changed. Wait until it is done, or cancel the change, then delete the image.' === $why($got)
    );
    foreach (['PUT', 'PATCH'] as $method) {
        // A PUT of v2 needs the whole object.
        $whole = 'PUT' === $method && false !== strpos($uri, '/v2/') ? $http('GET', $uri)[1] : [];
        list($status, $got) = $http($method, $uri, (string)json_encode(['dataState' => 0] + $whole));
        $t->check("$method $uri with dataState: $status " . json_encode($got), $status >= 400 && $status < 500);
    }
}
$t->check('they change nothing', $before === $world());

// ------------------------------------------------------------- 8. the documents

$state = '2: FOG deletes the files of this image and then changes its engine. No deploy and no capture can run.';
$allowed = 'True when the change can run. When hasData is true, the POST also needs deleteData.';
$fields = ['hasData', 'willDelete', 'generations', 'job'];
$json = static function (array $operation, string $status): array {
    return $operation['responses'][$status]['content']['application/json']['schema'] ?? [];
};
foreach (['unversioned' => false, 'v1' => true] as $which => $versioned) {
    $document = OpenAPI::document($versioned);
    $paths = $document['paths'];
    $read = $json($paths['/image/{id}/engine']['get'], '200')['properties'];
    $change = $paths['/image/{id}/engine']['post'];
    $sent = $change['requestBody']['content']['application/json']['schema'];
    $t->check(
        "the $which document has the new fields of the read",
        $fields === array_slice(array_keys($read), -4) && $allowed === $read['allowed']['description']
            && $jobKeys === array_keys($read['job']['properties'] ?? [])
    );
    $t->check(
        "the $which document has deleteData, which is optional, and the 202 with the job",
        ['boolean', false] === [$sent['properties']['deleteData']['type'], $sent['properties']['deleteData']['default']]
            && ['engine', 'token'] === $sent['required'] && $jobKeys === array_keys($json($change, '202')['properties']['job']['properties'] ?? [])
    );
    foreach (['retry' => ['Image_RetryEngineChange', 'image.delete', '202', ['job']], 'cancel' => ['Image_CancelEngineChange', 'image.edit', '200', ['state', 'deleted']]] as $what => list($id, $permission, $status, $keys)) {
        $post = $paths["/image/{id}/engine/$what"]['post'] ?? [];
        $t->check(
            "the $which document has the $what",
            [$id, $permission, ['image'], $keys] === [
                $post['operationId'] ?? '', $post['x-fog-permission'] ?? '', $post['tags'] ?? [], array_keys($json($post, $status)['properties'] ?? [])
            ] && !isset($post['requestBody']) && isset($post['responses']['404'], $post['responses']['409'], $post['responses']['500'])
        );
    }
    $image = $document['components']['schemas']['Image']['properties'];
    $t->check(
        "the $which document says what dataState 2 is, and names deleteData",
        false !== strpos($image['dataState']['description'], $state) && false !== strpos($image['engine']['description'], 'deleteData')
    );
    $t->check("the $which document says when a delete is refused", false !== strpos($paths['/image/{id}']['delete']['description'], '`dataState` is 2'));
}
$document = V2OpenAPI::document();
$schemas = $document['components']['schemas'];
$paths = $document['paths'];
$t->check(
    'the v2 document has the schemas',
    $jobKeys === $schemas['ImageEngineJob']['required'] && ['job'] === $schemas['ImageEngineJobAnswer']['required']
        && ['node', 'folder', 'outside'] === $schemas['ImageEngineDelete']['required'] && ['state', 'deleted'] === $schemas['ImageEngineCanceled']['required']
        && $fields === array_slice($schemas['ImageEnginePreview']['required'], -4) && ['engine', 'token'] === $schemas['ImageEngineChange']['required']
        && $allowed === $schemas['ImageEnginePreview']['properties']['allowed']['description']
        && false !== strpos($schemas['ImageEngineJob']['properties']['state']['description'], 'A client must accept a state it does not know.')
);
$types = array_map(static function (array $field): array {
    return [$field['type'] ?? '', $field['format'] ?? ''];
}, array_intersect_key($schemas['ImageEngineJob']['properties'], ['createdBy' => 1, 'created' => 1, 'updated' => 1]));
$t->check(
    'the v2 document says that a time of the job is a date-time or null: ' . json_encode($types),
    ['createdBy' => [['string', 'null'], ''], 'created' => [['string', 'null'], 'date-time'], 'updated' => [['string', 'null'], 'date-time']] === $types
);
foreach ([
    'change-engine' => ['202' => 'ImageEngineJobAnswer', '200' => 'ImageEngineChanged'],
    'retry-engine-change' => ['202' => 'ImageEngineJobAnswer'],
    'cancel-engine-change' => ['200' => 'ImageEngineCanceled']
] as $action => $answers) {
    $post = $paths["/images/{id}/actions/$action"]['post'] ?? [];
    foreach ($answers as $status => $schema) {
        $t->check(
            "the v2 document, $action: a $status is $schema",
            "#/components/schemas/$schema" === ($json($post, (string)$status)['$ref'] ?? '')
                && isset($post['responses']['400'], $post['responses']['404'], $post['responses']['409'])
        );
    }
}
$t->check(
    'the v2 document names both scopes of the retry',
    ['clientCredentials' => ['image.delete', 'image.edit']] === ($paths['/images/{id}/actions/retry-engine-change']['post']['security'][1] ?? [])
);
$t->check(
    'the v2 document says what dataState 2 is, names deleteData, and says when a delete is refused',
    false !== strpos($schemas['Image']['properties']['dataState']['description'], $state)
        && false !== strpos($schemas['Image']['properties']['engine']['description'], 'deleteData')
        && false !== strpos($paths['/images/{id}']['delete']['description'] ?? '', '`dataState` is 2')
);

$t->finish();
