<?php
/**
 * Several images from one WIM file: who may do it, and what each user sees
 * (#3571).
 *
 * THE RISK. An edition is a second way to the file of its owner. A user who
 * may see the edition only must not reach the file, and must not learn the
 * name or the ID of the owner from any answer, filter, search or sort.
 *
 *  1. The permissions and the routes, by the real resolvers and dispatcher.
 *  2. Create, on the three APIs and on the page: the answer, the audit row,
 *     and each refusal before an SSH connect.
 *  3. Read the file and choose the index, on the edition.
 *  4. The WIM File tab of the owner, and the page of an edition.
 *  5. The hidden owner in each answer: image, host, task, list, grid, page.
 *  6. A filter, a search and a sort on wimSourceID are refused.
 *  7. A refused restore.
 *  8. The three OpenAPI documents.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/wim-edition-routes.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/wim-edition-rig.php';

/**
 * Gives a request in a child process the SSH double, and the scope listener.
 *
 * @return void
 */
function apiRouteRigHook()
{
    wedRig();
}

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition routes: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/filter-input-fixture.php';

use FOG\Auth\Authorization;
use FOG\Items\Image;
use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\RouteFieldPolicy;
use FOG\Router\V2Entity;
use FOG\Router\V2Handler;
use FOG\Router\V2OpenAPI;
use FOG\Router\V2Routes;
use FOG\Util\WimImport;

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('wim-edition-routes');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $database);
wedRig();
$root = wedRoot();
$pdo->exec("SET SESSION sql_mode = ''");
wedLookups($pdo);

/** The real image page. Only the request around it is a stand-in. */
class WerPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
    /** @var array [image, index, name, fileId] of the post */
    public static $posted = [0, 0, '', ''];

    public function __construct()
    {
    }
    protected function _postedImageID()
    {
        return self::$posted[0];
    }
    protected function _postedWimIndex()
    {
        return self::$posted[1];
    }
    protected function _postedWimName()
    {
        return self::$posted[2];
    }
    protected function _postedWimFileId()
    {
        return self::$posted[3];
    }
}

/** The same page with its constructor, to render the whole edit page. */
class WerEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** The real task page. */
class WerTaskPage extends \FOG\Pages\TaskManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

/** The real page of Recently Deleted. */
class WerBinPage extends \FOG\Pages\RecycleBinManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

$seed = static function () use ($pdo, $root) {
    wedSeed($pdo, $root);
    // Host 1 has the edition, and a stored task of it.
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 2)");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`, `hmPending`) VALUES (1, '02:00:00:00:92:11', 1, 0)");
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskNFSGroupID`, `taskNFSMemberID`)'
        . " VALUES (1, 'old', 1, 1, 1, 2, 1, 1), (2, 'done', 1, 4, 1, 2, 1, 1)"
    );
};
$one = static function ($statement) use ($pdo) {
    return implode(',', array_map('strval', $pdo->query($statement)->fetchAll(\PDO::FETCH_COLUMN)));
};
$world = static function () use ($pdo) {
    return [
        $pdo->query('SELECT * FROM `images` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM `imageGroupAssoc` ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC),
    ];
};
$audits = static function () use ($pdo) {
    return $pdo->query(
        "SELECT CONCAT_WS('|', `alType`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`)"
        . " FROM `auditLog` WHERE `alType` LIKE 'image.wim.%' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_COLUMN);
};
// [old, new, redacted] of each audited change of one field of an image.
$changed = static function ($imageID, $field) use ($pdo) {
    $query = $pdo->prepare(
        "SELECT `acOldValue`, `acNewValue`, `acRedacted` FROM `auditChange` WHERE `acSubjectType` = 'image' AND `acSubjectID` = ? AND `acField` = ?"
    );
    $query->execute([$imageID, $field]);
    return array_map(static function (array $row) {
        return [(string)$row[0], (string)$row[1], (int)$row[2]];
    }, $query->fetchAll(\PDO::FETCH_NUM));
};
$issue = $pdo->prepare('INSERT INTO `apiTokens` (`atUserID`, `atName`, `atHash`, `atEnabled`, `atScopes`) VALUES (1, ?, ?, 1, ?)');
$scopes = [
    'create' => ['image.view', 'image.create'],
    'edit' => ['image.view', 'image.edit'],
    'both' => ['image.view', 'image.create', 'image.edit'],
    'view' => ['image.view', 'host.view', 'task.view', 'group.view'],
];
foreach ($scopes as $who => $permissions) {
    $issue->execute([$who, hash('sha256', "fog_wer_$who"), json_encode($permissions)]);
}
$mark = tempnam(sys_get_temp_dir(), 'wer');
register_shutdown_function(static function () use ($mark) {
    @unlink($mark);
});
// One HTTP request: [status, body, was an SSH session opened, the raw body].
$http = static function ($method, $uri, $body = '', $who = 'both', array $deny = [], array $env = []) use ($database, $mark) {
    @unlink($mark);
    $r = wsafeRequest(
        __FILE__,
        $database,
        $method,
        $uri,
        $body,
        $env + [
            'HTTPS' => 'on', 'HTTP_AUTHORIZATION' => "Bearer fog_wer_$who", 'WID_CONNECTED' => $mark,
            'WED_DENY' => implode(',', $deny), 'WED_LISTS' => '1'
        ],
        false
    );
    clearstatcache();
    return [$r['status'], json_decode($r['body'], true) ?: [$r['body'], $r['log']], file_exists($mark), $r['body']];
};
$_SERVER['REQUEST_METHOD'] = 'POST';
// The page subs check it themselves, which EfdPageStub does not reach.
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wer-token';
// One page sub, with the same answer. With no $fileId it is of the file now.
$page = static function ($sub, $imageID, $index = 0, $name = '', $who = 'both', array $deny = [], ?string $fileId = null) use ($scopes) {
    clearstatcache();
    WerPage::$posted = [$imageID, $index, $name, $fileId ?? ('readwim' === $sub ? '' : WimImport::read(1)['fileId'])];
    WidSsh::$connects = 0;
    wedDeny($deny);
    wedCan(...$scopes[$who]);
    try {
        (new WerPage())->{$sub . 'Post'}();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body, WidSsh::connected()];
    } finally {
        wedDeny([]);
        wedCan('*');
    }
    return [0, [], false];
};
// The text and the field of a refusal, from each of the three APIs.
$why = static function (array $body) {
    return (string)($body['errors'][0]['message'] ?? $body['errors'][0]['detail'] ?? $body['error'] ?? $body['detail'] ?? '');
};

// ------------------------------------------- 1. the permissions and the routes

$got = Authorization::resolveApiPermission('imagewimedition');
$t->check('the route needs image.create, got ' . json_encode($got), 'image.create' === $got);
foreach ([true, false] as $post) {
    $got = Authorization::resolvePagePermission('image', 'createwimedition', $post);
    $t->check('the sub needs image.create on ' . ($post ? 'POST' : 'GET') . ', got ' . json_encode($got), 'image.create' === $got);
}
$define = new \ReflectionMethod(Route::class, 'defineRoutes');
if (PHP_VERSION_ID < 80100) {
    $define->setAccessible(true);
}
$router = Route::newDispatcher(static function (\FastRoute\RouteCollector $r) use ($define) {
    $define->invoke(null, $r);
});
$hit = $router->dispatch('POST', '/image/5/wim/editions');
$t->check(
    'POST /image/5/wim/editions is imagewimedition',
    \FastRoute\Dispatcher::FOUND === $hit[0] && 'imagewimedition' === $hit[1]['name']
        && [Route::class, 'imageWimEdition'] === $hit[1]['target'] && ['id' => '5'] === $hit[2]
);
foreach (['GET', 'PUT', 'DELETE'] as $method) {
    $t->check("$method /image/5/wim/editions is refused", \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch($method, '/image/5/wim/editions')[0]);
}
$action = ((array)(new \ReflectionClassConstant(V2Routes::class, 'ACTIONS'))->getValue())['/images/{id}/actions/create-wim-edition'] ?? [];
$t->check(
    'v2 create-wim-edition is the same route, so it has the same permission',
    ['image', 'imagewimedition', 'createWimEdition'] === [$action['class'] ?? '', $action['route'] ?? '', $action['op'] ?? '']
        && in_array('createWimEdition', (array)(new \ReflectionClassConstant(V2Handler::class, 'WITH_BODY'))->getValue(), true)
);

// ------------------------------------------------------------- 2. create

$creates = [
    'unversioned' => '/fog/image/%d/wim/editions',
    'v1' => '/fog/api/v1/image/%d/wim/editions',
    'v2' => '/fog/api/v2/images/%d/actions/create-wim-edition',
];
$good = '{"name": "Win11 Education", "index": 5}';
foreach ($creates as $api => $format) {
    $uri = sprintf($format, 1);
    $isV2 = 'v2' === $api;
    $seed();
    list($status, $body) = $http('POST', $uri, $good);
    $id = (int)($body['id'] ?? 0);
    $t->check("$api makes the image with 201 and its ID only: " . json_encode([$status, $body]), 201 === $status && $id > 4 && ['id' => $id] === $body);
    $t->check(
        "$api: the row has the owner, the index, its size and the generation",
        "Win11 Education:1:5:5000:4" === $one(
            "SELECT CONCAT_WS(':', `imageName`, `imageWimSourceID`, `imageWimIndex`, `imageWimAppliedBytes`, `imageGeneration`) FROM `images` WHERE `imageID` = $id"
        ) && 0 === wedGroupRows($pdo)
    );
    $t->check("$api writes one audit row: " . json_encode($audits()), ["image.wim.edition.created|image|$id|Win11 Education|image.create|allowed|index 5"] === $audits());
    // A reader of the audit log may see the edition and not its owner.
    $t->check(
        "$api: the audit log says that the owner was set, and not which image it is: " . json_encode($changed($id, 'wimSourceID')),
        [['', '', 1]] === $changed($id, 'wimSourceID')
    );
    $t->check("$api: another field keeps its value: " . json_encode($changed($id, 'wimIndex')), [['', '5', 0]] === $changed($id, 'wimIndex'));

    $seed();
    $before = $world();
    $refuse = static function ($what, $body, $code, $text, $ssh = false, $imageID = 1, $who = 'both', array $deny = []) use ($t, $http, $api, $format, $why) {
        list($status, $answer, $connected) = $http('POST', sprintf($format, $imageID), $body, $who, $deny);
        $t->check(
            "$api, $what: $code " . json_encode([$status, $answer]),
            $code === $status && ('' === $text || false !== strpos($why($answer), $text)) && ($ssh || !$connected)
        );
        return $answer;
    };
    foreach (['0', '-1', '"6"', '1.5', 'null', 'true', '[1]'] as $bad) {
        $refuse("index $bad", "{\"name\": \"New\", \"index\": $bad}", $isV2 ? 422 : 400, $isV2 ? '' : 'index must be a whole number, 1 or more.');
    }
    $refuse('no index', '{"name": "New"}', $isV2 ? 422 : 400, $isV2 ? '' : 'index must be a whole number, 1 or more.');
    foreach ([
        '""' => 'An image name is required', '"   "' => 'An image name is required', 'null' => '', '5' => '', '["a"]' => '',
        '"' . str_repeat('a', 300) . '"' => 'The image name must be 1 to', '"a\\u0007b"' => 'has a control character.'
    ] as $bad => $text) {
        $answer = $refuse('name ' . substr($bad, 0, 12), "{\"name\": $bad, \"index\": 5}", $isV2 ? 422 : 400, $text);
        if ($isV2) {
            $t->check("v2, name " . substr($bad, 0, 12) . ': the error is on name', 'name' === ($answer['errors'][0]['field'] ?? ''));
        }
    }
    $answer = $refuse('no name', '{"index": 5}', $isV2 ? 422 : 400, $isV2 ? '' : 'An image name is required');
    $t->check("$api, no name: the field", !$isV2 || 'name' === ($answer['errors'][0]['field'] ?? ''));
    $refuse('no body', '', 400, '');
    $refuse('a used name', '{"name": "Linux", "index": 5}', 409, 'An image already exists with this name!');
    $refuse('an index over the count', '{"name": "New", "index": 6}', $isV2 ? 422 : 400, 'image.wim has no index 6.', true);
    $refuse('an index that cannot be deployed', '{"name": "New", "index": 3}', 409, 'Index 3 has no Windows', true);
    $refuse('another architecture', '{"name": "New", "index": 4}', 409, 'Index 4 is for another processor architecture than this image.', true);
    $refuse('an edition as the owner', $good, 409, 'This image uses the WIM file of another image. Create the edition from that image.', false, 2);
    $refuse('a Partclone image', $good, 409, 'Only a WIM image can import a WIM file.', false, 3);
    $refuse('a captured image', $good, 409, 'The image that holds the WIM file of Win11 Education has no imported file.', false, 4);
    // Each missing permission, and an owner out of scope.
    $refuse('no image.edit', $good, 403, '', false, 1, 'create');
    $refuse('no image.create', $good, 403, '', false, 1, 'edit');
    $missing = 'unversioned' === $api ? 403 : 404;
    $hidden = $refuse('an owner out of scope', $good, $missing, '', false, 1, 'both', [1]);
    if (404 === $missing) {
        foreach ([$good, '{"index": 0}'] as $body) {
            $none = $refuse('no such image', $body, $missing, '', false, 99);
            $t->check("$api: an owner out of scope is a missing image", $hidden === $none);
        }
    }
    $t->check("$api: a refusal changes nothing and writes no audit row", $before === $world() && [] === $audits());

    // The same key twice makes one image.
    list($first, $body) = $http('POST', $uri, $good, 'both', [], ['HTTP_IDEMPOTENCY_KEY' => "wer-$api"]);
    list($again, $same) = $http('POST', $uri, $good, 'both', [], ['HTTP_IDEMPOTENCY_KEY' => "wer-$api"]);
    $t->check(
        "$api: the same Idempotency-Key makes one image: " . json_encode([$first, $again, $same]),
        201 === $first && 201 === $again && $body === $same && '1' === $one("SELECT COUNT(*) FROM `images` WHERE `imageName` = 'Win11 Education'")
    );
}

// The page.
$fail = 'Image Create Fail';
$_SERVER['REQUEST_METHOD'] = 'GET';
try {
    (new WerPage())->createwimedition();
    $got = [];
} catch (EfdSent $sent) {
    $got = [$sent->status, $sent->body];
}
$_SERVER['REQUEST_METHOD'] = 'POST';
$t->check('a GET of the sub answers 405: ' . json_encode($got), [405, ['error' => 'This endpoint only accepts POST.', 'title' => $fail]] === $got);
$seed();
list($status, $body) = $page('createwimedition', 1, 5, ' Win11 Education ');
$id = (int)($body['id'] ?? 0);
$t->check(
    'the page makes the image with 201: ' . json_encode([$status, $body]),
    201 === $status && 'Image added!' === $body['msg'] && ['Win11 Education', 5] === [$body['name'], $body['index']]
        && '1' === $one("SELECT `imageWimSourceID` FROM `images` WHERE `imageID` = $id")
);
$t->check('the page writes the same audit row', ["image.wim.edition.created|image|$id|Win11 Education|image.create|allowed|index 5"] === $audits());
$seed();
$before = $world();
foreach ([
    'no index' => [1, 0, 'New', 'both', [], 400, 'index must be a whole number, 1 or more.', false],
    'no name' => [1, 5, '  ', 'both', [], 400, 'An image name is required', false],
    'a used name' => [1, 5, 'Linux', 'both', [], 409, 'An image already exists with this name!', false],
    'an index that cannot be deployed' => [1, 3, 'New', 'both', [], 409, 'Index 3 has no Windows installation that FOG can deploy.', true],
    'an edition as the owner' => [2, 5, 'New', 'both', [], 409, 'This image uses the WIM file of another image. Create the edition from that image.', false],
    'no image.edit' => [1, 5, 'New', 'create', [], 403, '', false],
    'an owner out of scope' => [1, 5, 'New', 'both', [1], 404, 'No such image.', false],
    'no such image' => [99, 5, 'New', 'both', [], 404, 'No such image.', false],
] as $what => list($imageID, $index, $name, $who, $deny, $code, $text, $ssh)) {
    list($status, $body, $connected) = $page('createwimedition', $imageID, $index, $name, $who, $deny);
    $t->check(
        "the page, $what: " . json_encode([$status, $body]),
        $code === $status && $fail === $body['title'] && ('' === $text || $text === $body['error']) && ($ssh || !$connected)
    );
}
$t->check('the page: a refusal changes nothing and writes no audit row', $before === $world() && [] === $audits());

// ---------------------------- 3. read the file and choose, on the edition

foreach ([
    'unversioned' => [['GET', '/fog/image/%d/wim'], '/fog/image/%d/wim'],
    'v1' => [['GET', '/fog/api/v1/image/%d/wim'], '/fog/api/v1/image/%d/wim'],
    'v2' => [['POST', '/fog/api/v2/images/%d/actions/read-wim'], '/fog/api/v2/images/%d/actions/import-wim'],
] as $api => list($read, $import)) {
    $seed();
    list($status, $body) = $http($read[0], sprintf($read[1], 2), '', 'edit');
    $t->check("$api reads the file of the owner: $status", 200 === $status && 5 === count($body['editions']) && 2 === $body['index']);
    list($status, $body) = $http('POST', sprintf($import, 2), '{"index": 5}', 'edit');
    $t->check(
        "$api chooses the index of the edition: " . json_encode([$status, $body]),
        202 === $status && ['index' => 5, 'name' => 'Windows 11 Education', 'appliedBytes' => 5000, 'generation' => 4] === $body
            && '1:4:1,5:4:2' === $one("SELECT CONCAT_WS(':', `imageWimIndex`, `imageGeneration`, `imageID`) FROM `images` WHERE `imageID` < 3 ORDER BY `imageID`")
    );
    $t->check("$api writes the audit row of an import: " . json_encode($audits()), ['image.wim.imported|image|2|Win11 Pro|image.edit|allowed|index 5'] === $audits());
    $seed();
    $before = $world();
    foreach (['read' => [$read[0], $read[1], ''], 'choice' => ['POST', $import, '{"index": 5}']] as $what => list($method, $uri, $post)) {
        list($status, , $ssh) = $http($method, sprintf($uri, 2), $post, 'create');
        $t->check("$api, $what without image.edit: $status", 403 === $status && !$ssh);
        list($status, , $ssh) = $http($method, sprintf($uri, 2), $post, 'edit', [2]);
        $t->check("$api, $what of an edition out of scope: $status", ('unversioned' === $api ? 403 : 404) === $status && !$ssh);
        // The owner out of scope: as for a missing image, before SSH.
        list($status, $answer, $ssh, $raw) = $http($method, sprintf($uri, 2), $post, 'edit', [1]);
        list($none, $absent) = $http($method, sprintf($uri, 99), $post, 'edit');
        unset($answer['instance'], $absent['instance']);
        $t->check(
            "$api, $what with the owner out of scope: $status $raw",
            404 === $status && !$ssh && false === strpos($raw, 'Win11 Home') && ('unversioned' === $api || [$none, $absent] === [$status, $answer])
        );
    }
    $t->check("$api: a refusal changes nothing", $before === $world() && [] === $audits());
}
$seed();
list($status, $body) = $page('importwim', 2, 5, '', 'edit');
$t->check('the page chooses the index of the edition: ' . json_encode([$status, $body]), 202 === $status && 'Image updated!' === $body['msg'] && '5' === $one('SELECT `imageWimIndex` FROM `images` WHERE `imageID` = 2'));
foreach (['readwim', 'importwim'] as $sub) {
    foreach ([[1], [2]] as $deny) {
        list($status, $body, $ssh) = $page($sub, 2, 5, '', 'edit', $deny);
        $t->check("the page, $sub, image $deny[0] out of scope: a missing image", [404, 'No such image.', false] === [$status, $body['error'] ?? '', $ssh]);
    }
}
// The index is of the file that Read file showed (#3619). The same size at
// another time is another file, and the manifest cannot tell.
$other = 'The folder or the file changed after Read file. Click Read file again, then select the index.';
$touch = static function () use ($root) {
    touch("$root/win11/image.wim", time() + 60);
};
foreach ([
    'unversioned' => ['GET', '/fog/image/2/wim', '/fog/image/2/wim'],
    'v1' => ['GET', '/fog/api/v1/image/2/wim', '/fog/api/v1/image/2/wim'],
    'v2' => ['POST', '/fog/api/v2/images/2/actions/read-wim', '/fog/api/v2/images/2/actions/import-wim'],
] as $api => list($method, $read, $import)) {
    $seed();
    $fileId = (string)($http($method, $read, '', 'edit')[1]['fileId'] ?? '');
    $touch();
    $before = $world();
    list($status, $body) = $http('POST', $import, "{\"index\": 5, \"fileId\": \"$fileId\"}", 'edit');
    $t->check(
        "$api refuses a choice for an edition with the fileId of an older file: " . json_encode([$status, $body]),
        '' !== $fileId && 409 === $status && false !== strpos((string)json_encode($body), $other) && $before === $world() && [] === $audits()
    );
    $fileId = (string)($http($method, $read, '', 'edit')[1]['fileId'] ?? '');
    list($status, $body) = $http('POST', $import, "{\"index\": 5, \"fileId\": \"$fileId\"}", 'edit');
    $t->check("$api takes the fileId of the file now: " . json_encode([$status, $body]), 202 === $status && 5 === ($body['index'] ?? 0));
}
foreach (['importwim' => 2, 'createwimedition' => 1] as $sub => $imageID) {
    foreach (['an older file' => $touch, 'no file' => null] as $what => $change) {
        $seed();
        $fileId = '';
        if (null !== $change) {
            $fileId = (string)($page('readwim', $imageID, 0, '', 'edit')[1]['fileId'] ?? '');
            $change();
        }
        $before = $world();
        list($status, $body) = $page($sub, $imageID, 5, 'New', 'both', [], $fileId);
        $t->check(
            "the page, $sub, the fileId of $what: " . json_encode([$status, $body]),
            (null === $change || '' !== $fileId) && [409, $other] === [$status, $body['error'] ?? ''] && $before === $world() && [] === $audits()
        );
    }
}

// ------------------------------------------------------------- 4. the pages

$render = static function ($imageID, array $can, array $deny = []) {
    wedDeny($deny);
    wedCan(...$can);
    $keep = [WerEditPage::class, 'image'];
    efdRequest('image', '', []);
    $GLOBALS['id'] = $imageID;
    $GLOBALS['tab'] = '';
    ob_start();
    try {
        (new $keep[0]())->edit();
    } finally {
        $html = (string)ob_get_clean();
        wedDeny([]);
        wedCan('*');
    }
    return $html;
};
$has = static function ($html, $text) {
    return false !== strpos($html, $text);
};
$after = 'After an import, choose the edition of each of these images again.';
$row = static function ($id, $name, $index, $again) {
    return '<tr><td><a href="?node=image&sub=edit&id=' . $id . '">' . $name . '</a></td><td>' . $index
        . '</td><td class="image-wim-again">' . ($again ? 'Choose the edition again' : '') . '</td></tr>';
};
$seed();
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageEngine`, `imageGeneration`, `imageWimIndex`,'
    . " `imageWimAppliedBytes`, `imageWimSourceID`) VALUES (7, 'Old <b>one</b>', 'wim-edition-7', 1, 1, 'wim', 3, 5, 5000, 1)"
);
$html = $render(1, ['*']);
$t->check(
    'the tab of the owner: Import is first and primary, the new image and Read file are secondary',
    1 === preg_match(
        '/<div class="card-footer"><button id="image-wim-import" class="btn btn-primary float-end" type="button" disabled>Import<\/button>'
        . '<button id="image-wim-new" class="btn btn-secondary float-end image-wim-imported" type="button" disabled>New image from this edition<\/button>'
        . '<button id="image-wim-read" class="btn btn-secondary float-end" type="button">Read file<\/button><\/div>/',
        $html
    )
);
$t->check('the tab of the owner: it has the name field', $has($html, 'Name of the new image') && $has($html, 'id="image-wim-name"'));
$t->check('the tab of the owner: no text says that a task cannot run', !$has($html, 'cannot run a task'));
$t->check('the tab of the owner: a current edition is a link', $has($html, $row(2, 'Win11 Pro', 2, false)));
$t->check('the tab of the owner: one that is not current says so, and its name is escaped', $has($html, $row(7, 'Old &lt;b&gt;one&lt;/b&gt;', 5, true)));
$t->check('the tab of the owner: the list says what an import does', $has($html, $after) && !$has($html, 'outside your scope'));
$t->check('the tab of the owner: it keeps its other tabs', $has($html, 'id="image-storagegroup"') && $has($html, 'id="image-integrity"') && $has($html, 'id="image-generations"') && $has($html, 'id="image-bootpin"'));
$html = $render(1, ['image.*'], [7]);
$t->check(
    'an edition out of scope is a count with no name',
    $has($html, '1 image outside your scope uses this file too.') && !$has($html, 'Old &lt;b&gt;') && $has($html, $row(2, 'Win11 Pro', 2, false))
);
$html = $render(1, ['image.view', 'image.edit']);
$t->check('a user who cannot create images has no button and no field for it', $has($html, 'id="image-wim-import"') && !$has($html, 'image-wim-new') && !$has($html, 'image-wim-name') && $has($html, $row(2, 'Win11 Pro', 2, false)));
$pdo->exec('DELETE FROM `images` WHERE `imageWimSourceID` = 1');
$html = $render(1, ['*']);
$t->check('an owner with no edition: the list is hidden', 1 === preg_match('/<div id="image-wim-editions" class="[^"]*d-none">/', $html) && $has($html, 'image-wim-new'));
$html = $render(4, ['*']);
$t->check(
    'an image with no imported file: the field and the button for a new image are hidden, for an import to show',
    $has($html, 'id="image-wim-import"') && $has($html, '<div class="mt-3 image-wim-imported d-none">')
        && $has($html, 'id="image-wim-new" class="btn btn-secondary float-end image-wim-imported d-none"')
);

$seed();
$html = $render(2, ['*']);
$t->check('the page of an edition names its owner', $has($html, 'Uses the WIM file of image Win11 Home.') && !$has($html, 'cannot run a task'));
foreach (['image-storagegroup', 'image-integrity', 'image-generations', 'image-bootpin'] as $tab) {
    $t->check("the page of an edition has no tab $tab", !$has($html, "id=\"$tab\""));
}
$t->check('the page of an edition has its hosts', $has($html, 'id="image-host"') && $has($html, 'id="image-wimfile"'));
$fields = [];
foreach (efdForms(efdParse($html), 'image') as list($tab, $form)) {
    if ('image-general' === $tab) {
        $fields = array_column(efdElements($form), 'name');
    }
}
sort($fields);
// andFile is the check box of the Delete dialog.
$fields = array_values(array_diff($fields, ['andFile']));
$t->check('General has the four fields only: ' . json_encode($fields), ['description', 'image', 'isEnabled', 'isProtected'] === $fields);
$t->check(
    'the tab of an edition: Use this edition, and nothing to make another image',
    1 === preg_match('/<button id="image-wim-import" class="btn btn-primary float-end" type="button" disabled>Use this edition<\/button>/', $html)
        && !$has($html, 'image-wim-new') && !$has($html, 'image-wim-editions') && $has($html, 'This image uses index 2 of the imported file.')
        && $has($html, "Folder: <code>$root/win11</code>")
);
$html = $render(2, ['image.*', 'task.*'], [1]);
$t->check('with the owner out of scope the page says another image', $has($html, 'Uses the WIM file of another image.') && $has($html, 'Use this edition'));
$t->check('and has neither the name nor the folder of the owner', !$has($html, 'Win11 Home') && !$has($html, 'win11') && !$has($html, 'Folder:'));
$pdo->exec('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1');
$html = $render(2, ['*']);
$t->check('an edition that is not current: choose again', 1 === preg_match('/<p id="image-wim-status">Choose the edition again<\/p>|Choose the edition again<\/p>/', $html));

// --------------------------------------------------- 5. the hidden owner

// Every value of the field in an answer, at any depth.
$values = static function ($body) use (&$values) {
    $found = [];
    foreach ((array)$body as $key => $value) {
        if ('_searchtypes' === $key) {
            // Which columns a list can search: no value of a row.
            continue;
        }
        if (is_array($value)) {
            $found = array_merge($found, $values($value));
        } elseif (in_array((string)$key, ['wimSourceID', 'wimSourceId'], true)) {
            $found[] = $value;
        }
    }
    return $found;
};
$seed();
foreach ([
    '/fog/image/2' => true, '/fog/image' => true, '/fog/host/1' => true, '/fog/host' => false, '/fog/task/1' => true, '/fog/task' => false,
    '/fog/task/active' => false, '/fog/api/v1/image/2' => true, '/fog/api/v1/image' => true, '/fog/api/v1/host/1' => true, '/fog/api/v1/task/1' => true,
    '/fog/api/v1/image?fields=id,name' => false, '/fog/api/v2/images/2' => true, '/fog/api/v2/images' => true, '/fog/api/v2/hosts/1' => false,
    '/fog/api/v2/images?fields=wimSourceId' => true, '/fog/api/v2/tasks/1' => false
] as $uri => $shows) {
    list($status, $body, , $raw) = $http('GET', $uri, '', 'view');
    $seen = $values($body);
    $t->check("GET $uri, owner in scope: $status " . json_encode($seen), 200 === $status && (!$shows || in_array(1, $seen, true)));
    list($status, $body, , $raw) = $http('GET', $uri, '', 'view', [1]);
    $seen = $values($body);
    $t->check(
        "GET $uri, owner out of scope: $status " . json_encode($seen),
        200 === $status && (!$shows || count($seen) > 0) && [] === array_filter($seen, static function ($value) {
            return null !== $value;
        }) && false === strpos($raw, 'Win11 Home') && !preg_match('#"win11"#', $raw)
    );
}
// v2 shows the field, read-only and nullable.
$field = V2Entity::fields('image')['wimSourceId'] ?? [];
$t->check('v2: wimSourceId is read-only: ' . json_encode($field['mode'] ?? null), isset($field['mode']) && V2Entity::READ_ONLY === $field['mode']);
list($status, $body) = $http('PATCH', '/fog/api/v2/images/2', '{"wimSourceId": 3}', 'both');
$t->check("v2 refuses a write of it: $status " . json_encode($body), 422 === $status && '1' === $one('SELECT `imageWimSourceID` FROM `images` WHERE `imageID` = 2'));
foreach (['/fog/image/3' => 'PUT', '/fog/api/v1/image/3' => 'PATCH'] as $uri => $method) {
    list($status) = $http($method, $uri, '{"wimSourceID": 1}', 'both');
    $t->check("$method $uri writes no wimSourceID: $status", '' === $one('SELECT COALESCE(`imageWimSourceID`, \'\') FROM `images` WHERE `imageID` = 3'));
}
// The task grids of the page read the tables themselves.
foreach (['getActiveTasks', 'getRecentTasks'] as $grid) {
    wedDeny([1]);
    wedCan('task.*', 'image.*', 'host.*');
    try {
        (new WerTaskPage())->$grid();
        $body = [];
    } catch (EfdSent $sent) {
        $body = $sent->body;
    }
    wedDeny([]);
    wedCan('*');
    $keys = array_keys($body['data'][0] ?? []);
    $t->check(
        "$grid has the image, and not the ID of its owner",
        in_array('imagewimIndex', $keys, true) && in_array('imagename', $keys, true) && [] === preg_grep('/wimSource/i', $keys)
    );
}
$t->check('the field is not in a CSV', in_array('wimSourceID', RouteFieldPolicy::unfilterableFields('image'), true));

// ------------------------------------------- 6. a filter, a search, a sort

// An owner with an ID that no other value holds.
$pdo->exec("UPDATE `images` SET `imageWimSourceID` = NULL WHERE `imageID` = 2");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageEngine`) VALUES (777333, 'Big', 'big', 1, 1, 'wim')");
$pdo->exec('UPDATE `images` SET `imageWimSourceID` = 777333 WHERE `imageID` = 2');
foreach ([
    '/fog/image?filter=' . rawurlencode('wimSourceID=777333') => 400, '/fog/image?filter=' . rawurlencode('wimSourceID[gt]=1') => 400,
    '/fog/image?sort=wimSourceID' => 400, '/fog/image?fields=wimSourceID' => 400, '/fog/image/count/' . rawurlencode('wimSourceID=777333') => 400,
    '/fog/image/ids/' . rawurlencode('wimSourceID=777333') => 400, '/fog/image/ids/*/wimSourceID' => 400,
    '/fog/api/v1/image?filter=' . rawurlencode('wimSourceID=777333') => 400, '/fog/api/v1/image?sort=-wimSourceID' => 422,
    '/fog/api/v2/images?filter[wimSourceId]=777333' => 422, '/fog/api/v2/images?filter[wimSourceId][gt]=1' => 422, '/fog/api/v2/images?sort=wimSourceId' => 422
] as $uri => $code) {
    foreach ([[], [777333]] as $deny) {
        list($status, $body, , $raw) = $http('GET', $uri, '', 'view', $deny);
        $t->check("GET $uri is refused with $code: $status " . substr($raw, 0, 200), $code === $status && !isset($body['data']));
    }
}
foreach (['/fog/image/search/777333', '/fog/search/777333', '/fog/unisearch/777333', '/fog/api/v1/unisearch?q=777333', '/fog/api/v1/image?q=777333'] as $uri) {
    list($status, , , $raw) = $http('GET', $uri, '', 'view', [777333]);
    $t->check("GET $uri does not find the edition: $status " . substr($raw, 0, 200), false === strpos($raw, 'Win11 Pro') || false !== strpos($raw, '"Linux"'));
}
$t->check('v2 lists no filter and no sort on it', !in_array('wimSourceId', V2Entity::filterable('image'), true) && !in_array('wimSourceId', V2Entity::sortable('image'), true));

// ------------------------------------------------------ 7. a refused restore

$seed();
$pdo->exec('DELETE FROM `tasks`');
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
Route::deletemass('image', ['id' => [2]]);
$entry = (int)$one("SELECT MAX(`doID`) FROM `deletedObjects` WHERE `doType` = 'image'");
$GLOBALS['filter_input_array_fixture'] = ['remitems' => [$entry]];
$GLOBALS['filter_input_fixture'][INPUT_POST] = ['remitems' => [$entry]];
wedDeny([1]);
wedCan('image.*');
$got = wedAsk(static function () use ($entry) {
    \FOG\Items\RecycleBin::changeObject($entry, true);
    return 'restored';
});
wedDeny([]);
wedCan('*');
$t->check(
    "a restore with the owner out of scope is refused, with no ID: $got",
    '409 Not restored: the image that holds its WIM file no longer exists or is outside your scope.' === $got
        && '1,3,4' === $one('SELECT `imageID` FROM `images` ORDER BY 1')
);

// ------------------------------------------------------- 8. the documents

foreach (['unversioned' => false, 'v1' => true] as $which => $versioned) {
    $document = OpenAPI::document($versioned);
    $post = $document['paths']['/image/{id}/wim/editions']['post'] ?? [];
    $t->check(
        "the $which document has the create, with 201 and both fields",
        isset($post['responses']['201'], $post['responses']['409'], $post['responses']['404'])
            && ['name', 'index'] === ($post['requestBody']['content']['application/json']['schema']['required'] ?? null)
    );
    $t->check("the $which document says that it needs image.create and image.edit", $has((string)json_encode($post), 'image.create') && $has((string)json_encode($post), 'image.edit'));
    $schema = $document['components']['schemas']['Image']['properties']['wimSourceID'] ?? $document['components']['schemas']['image']['properties']['wimSourceID'] ?? [];
    $t->check(
        "the $which document has wimSourceID, nullable: " . json_encode($schema),
        ($versioned ? in_array('null', (array)($schema['type'] ?? []), true) : true === ($schema['nullable'] ?? false))
            && $has((string)($schema['description'] ?? ''), 'Read-only')
    );
}
$document = V2OpenAPI::document();
$post = $document['paths']['/images/{id}/actions/create-wim-edition']['post'] ?? [];
$t->check('the v2 document: the action answers 201 and takes a body', isset($post['responses']['201'], $post['requestBody']));
$t->check(
    'the v2 document has both schemas',
    ['name', 'index'] === array_keys($document['components']['schemas']['ImageWimEditionCreate']['properties'] ?? [])
        && ['id'] === array_keys($document['components']['schemas']['ImageWimEditionCreated']['properties'] ?? [])
);
$schema = $document['components']['schemas']['Image']['properties']['wimSourceId'] ?? [];
$t->check('the v2 document: wimSourceId is read-only and nullable: ' . json_encode($schema), true === ($schema['readOnly'] ?? false) && in_array('null', (array)($schema['type'] ?? []), true));

// ---------------------------------------------------------- the script

$js = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/image/fog.image.edit.js');
$from = (int)strpos($js, 'WIM FILE TAB');
$js = substr($js, $from, (int)strpos($js, '// ------', $from) - $from);
$t->check(
    'the script posts the index, the name and the file, and escapes the name that it draws',
    $has($js, "wimCall('createwimedition', {index: wimSelected(), name: wimName.val(), fileId: wimFileId}") && $has($js, '$.escapeHtml(answer.name)')
        && 0 === preg_match('/\+ answer\.name|setTimeout|setInterval/', $js)
);

$t->finish();
