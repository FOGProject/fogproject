<?php
/**
 * Image integrity (#2429): the routes, the permissions, and the derived state.
 *
 * The FOGImageVerify service writes `imageVerifications`. This is the read
 * and request side: the Integrity tab, the Verify Image sub, the two REST
 * routes and the Overview badge. The rules pinned:
 *
 *  1. GET /image/{id}/integrity needs image.view. POST /image/{id}/verify and
 *     the Verify Image sub need image.edit, on GET and POST alike (the GET is
 *     only a dispatch anchor). No new permission exists.
 *  2. A row is Stale when it is verified or failed at a generation other than
 *     the image's own. A node with no row, and an unknown state, are Not
 *     Verified. Pending, unavailable and notverified are never stale.
 *  3. rows() reads named columns only, never a node credential, and returns
 *     a node with no row as Not Verified.
 *  4. request() creates the row a node lacks and sets every enabled node to
 *     pending with ivRequested = 1, in one statement.
 *  5. Both routes are registered and described in the OpenAPI document, and
 *     the tab's script has no setTimeout chain.
 *  6. The list of the tab (getIntegrityList) needs image.view and the scope of
 *     the image, and a failed read is not an image with no storage node. This
 *     runs the real FOGPageManager::render() in a php-cgi child.
 *
 * Usage: php tests/image-integrity-routes.test.php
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
use FOG\Util\ImageIntegrity;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * Child: one GET of getIntegrityList, `<permission>:<image>:<read>`. A plugin
 * keeps image 8 from the user. The read is ok, empty or fail.
 *
 * @param string $case the case
 *
 * @return void
 */
function integrityListChild($case)
{
    list($permission, $image, $read) = explode(':', $case);
    FogTestHarness::boot('image-integrity-routes-child');
    $db = FogTestHarness::fakeDb();
    $user = (new \FOG\Items\User())->set('id', 3)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    FogTestHarness::setStatic('FOGBase', 'post', false);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'GET');
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => [$permission]]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) {
        if ('image' === $arguments['node'] && 8 === (int)$arguments['id']) {
            $arguments['allowed'] = false;
        }
    });
    $db->responder = static function ($sql, $params = []) use ($db, $read) {
        if (false !== strpos($sql, 'imageVerifications')) {
            header('X-Integrity-Read: ' . reset($params));
            if ('fail' === $read) {
                // As PDODB: it throws only when the caller asks for that.
                $db->error = 'SELECT secret';
                if (\FOG\Db\PDODB::$throwOnQueryError) {
                    throw new \PDOException($db->error);
                }
                return [];
            }
            return 'empty' === $read ? [] : [[
                'gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'master' => '1',
                'enabled' => '1', 'imggen' => '3', 'nid' => '10', 'nname' => 'a1',
                'ivid' => '7', 'state' => 'failed', 'gen' => '3', 'requested' => '0',
                'attempt' => null, 'success' => null, 'successgen' => '0', 'duration' => '12',
                'readat' => null, 'message' => "bad \xff name",
                'failures' => '{"count":1,"items":[{"path":"a/<b>","problem":"checksum"}]}'
            ]];
        }
        return false !== strpos($sql, 'FROM `images`')
            ? [
                'imageID' => (int)$GLOBALS['id'], 'imageName' => 'img', 'imagePath' => 'img',
                'imageTypeID' => 1, 'imageOSID' => 1
            ]
            : null;
    };
    // The waits of the image go through prepare(). There are none.
    $db->pdo->rowCount = 0;
    $GLOBALS['node'] = 'image';
    $GLOBALS['sub'] = 'getIntegrityList';
    $GLOBALS['id'] = (int)$image;
    (new \FOG\Base\FOGPageManager())->render();
}

if ('cli' !== PHP_SAPI) {
    integrityListChild((string)($_GET['case'] ?? ''));
    exit(0);
}

FogTestHarness::boot('image-integrity-routes');
$db = FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';
$src = function ($rel) use ($web) {
    return (string)file_get_contents($web . '/' . $rel);
};

// 1. Permissions, through the real resolvers.
$t->check(
    'GET /image/{id}/integrity needs image.view',
    'image.view' === Authorization::resolveApiPermission('imageintegrity')
);
$t->check(
    'POST /image/{id}/verify needs image.edit',
    'image.edit' === Authorization::resolveApiPermission('imageverify')
);
$t->check(
    'the Verify Image sub needs image.edit on POST',
    'image.edit' === Authorization::resolvePagePermission('image', 'verifyimage', true)
);
$t->check(
    'and on GET, so a viewer reaches nothing',
    'image.edit' === Authorization::resolvePagePermission('image', 'verifyimage', false)
);
$t->check(
    'the list of the tab needs image.view, as the tab does',
    'image.view' === Authorization::resolvePagePermission('image', 'getIntegrityList', false)
        && 'image.view' === Authorization::resolvePagePermission('image', 'getIntegrityList', true)
);

// 2. The derived state.
$cases = [
    'a row with no state (no row) is not verified' => [null, 0, 3, 'notverified'],
    'an unknown state is not verified' => ['bogus', 3, 3, 'notverified'],
    'verified at the current generation' => ['verified', 3, 3, 'verified'],
    'verified at an older generation is stale' => ['verified', 2, 3, 'stale'],
    'failed at the current generation' => ['failed', 3, 3, 'failed'],
    'failed at an older generation is stale' => ['failed', 1, 3, 'stale'],
    'pending is never stale' => ['pending', 1, 3, 'pending'],
    'unavailable is never stale' => ['unavailable', 1, 3, 'unavailable'],
    'notverified is never stale' => ['notverified', 1, 3, 'notverified'],
    'generation 0 on both sides is current' => ['verified', 0, 0, 'verified']
];
foreach ($cases as $name => $c) {
    $t->check(
        $name,
        $c[3] === ImageIntegrity::derive($c[0], $c[1], $c[2])
    );
}
$t->check(
    'Stale and Not Verified have their own labels',
    'Stale' === ImageIntegrity::label('stale')
        && 'Not Verified' === ImageIntegrity::label('notverified')
);

// 3. rows(): named columns, a node with no row.
$sql = [];
$db->responder = function ($statement, $binds) use (&$sql) {
    if (false === strpos($statement, 'imageVerifications')) {
        return null;
    }
    $sql[] = $statement;
    $base = [
        'gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'master' => '1',
        'enabled' => '1', 'imggen' => '3',
        // ivReadAt (schema 524): none of these rows has one.
        'readat' => null
    ];
    return [
        $base + [
            'nid' => '10', 'nname' => 'a1', 'ivid' => '7', 'state' => 'failed',
            'gen' => '2', 'requested' => '0', 'attempt' => '0000-00-00 00:00:00',
            'success' => null, 'successgen' => '0', 'duration' => '12',
            'failures' => '{"count":250,"items":[{"path":"a/b","problem":"checksum"}]}',
            'message' => ''
        ],
        $base + [
            'nid' => '11', 'nname' => 'a2', 'ivid' => null, 'state' => null,
            'gen' => null, 'requested' => null, 'attempt' => null,
            'success' => null, 'successgen' => null, 'duration' => null,
            'failures' => null, 'message' => null
        ],
        // The replicator marked this one due (ivRequested = 2, #2429): it
        // keeps its last state and is not an administrator's request.
        $base + [
            'nid' => '12', 'nname' => 'a3', 'ivid' => '8', 'state' => 'verified',
            'gen' => '3', 'requested' => '2', 'attempt' => '0000-00-00 00:00:00',
            'success' => null, 'successgen' => '3', 'duration' => '1',
            'failures' => null, 'message' => ''
        ],
        // An administrator's request: Pending, and requested.
        $base + [
            'nid' => '13', 'nname' => 'a4', 'ivid' => '9', 'state' => 'pending',
            'gen' => '3', 'requested' => '1', 'attempt' => '0000-00-00 00:00:00',
            'success' => null, 'successgen' => '3', 'duration' => '1',
            'failures' => '{"count":1,"items":[{"path":"d1.img","problem":"checksum"}]}',
            'message' => '1 problem found.'
        ]
    ];
};
$rows = ImageIntegrity::rows(5);
$t->check(
    'a due row (ivRequested 2) keeps its state and is not shown as requested; only 1 is Pending',
    'verified' === $rows[2]['state'] && false === $rows[2]['requested']
        && 'pending' === $rows[3]['state'] && true === $rows[3]['requested']
);
$t->check(
    'a Pending row does not show the problems of the check before',
    0 === $rows[3]['failureCount'] && [] === $rows[3]['failures'] && '' === $rows[3]['message']
);
$t->check('one statement reads the rows', 1 === count($sql));
// The REST API's state enum has no Pulling (ADR 0055): the routes show a
// pulling row as Not Verified and leave every other row alone.
$api = ImageIntegrity::apiRows([
    ['nodeID' => 1, 'state' => ImageIntegrity::PULLING, 'label' => 'Pulling'],
    ['nodeID' => 2, 'state' => ImageIntegrity::VERIFIED, 'label' => 'Verified'],
]);
$t->check(
    'apiRows(): a Pulling row is Not Verified for the API, a Verified row is untouched',
    ImageIntegrity::NOT_VERIFIED === $api[0]['state'] && 'Not Verified' === $api[0]['label']
        && ImageIntegrity::VERIFIED === $api[1]['state']
);
// Read by reflection so the constant's value is not folded into the check.
$apiStates = (array)(new \ReflectionClass(ImageIntegrity::class))->getConstant('API_STATES');
$t->check(
    'the OpenAPI state enum is the old seven: no pulling',
    !in_array(ImageIntegrity::PULLING, array_keys($apiStates), true)
        && 7 === count($apiStates)
);
$t->check(
    'it selects no node credential',
    1 !== preg_match('/ngm(User|Pass|Key)/', $sql[0])
);
$t->check(
    'a failed row from an older generation shows Stale',
    'stale' === $rows[0]['state'] && 'checksum' === $rows[0]['failures'][0]['problem']
);
$t->check(
    'failureCount is the true total, not the length of the stored list (F3)',
    250 === $rows[0]['failureCount'] && 1 === count($rows[0]['failures'])
);
$many = [];
for ($i = 0; $i < 250; $i++) {
    $many[] = ['path' => "f$i", 'problem' => 'missing'];
}
list($n, $items) = ImageIntegrity::decodeFailures((string)ImageIntegrity::encodeFailures($many));
$t->check(
    'encode then decode keeps the true count and caps the list once, at MAX_FAILURES (F3)',
    250 === $n && ImageIntegrity::MAX_FAILURES === count($items)
        && 'f0' === $items[0]['path'] && null === ImageIntegrity::encodeFailures([])
        && [0, []] === ImageIntegrity::decodeFailures('')
);
// A file name on a disk is bytes. One that is not UTF-8 emptied the list (#3469).
list($n, $items) = ImageIntegrity::decodeFailures(
    (string)ImageIntegrity::encodeFailures(
        [['path' => "d\xff1.img", 'problem' => 'size'], ['path' => 'd2.img', 'problem' => 'missing']]
    )
);
$t->check(
    'a name that is not UTF-8 keeps the count and every problem, and shows a replacement character (#3469)',
    2 === $n && [
        ['path' => "d\u{FFFD}1.img", 'problem' => 'size'],
        ['path' => 'd2.img', 'problem' => 'missing']
    ] === $items
);
$t->check(
    'a zero date is no date',
    '' === $rows[0]['lastAttempt'] && '' === $rows[0]['lastSuccess']
);
// A real time stays the machine string in the row (REST and the sortable
// report), and the display sibling carries the viewer's format (#3154).
$shape = new \ReflectionMethod(ImageIntegrity::class, '_shape');
$shape->setAccessible(true);
$shaped = $shape->invoke(
    null,
    [
        'nid' => '10', 'nname' => 'a1', 'ivid' => '7', 'state' => 'verified',
        'gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'master' => '1',
        'enabled' => '1', 'imggen' => '3', 'gen' => '3', 'requested' => '0',
        'attempt' => '2026-12-04 14:37:10', 'success' => '2026-12-04 14:37:10',
        'readat' => '2026-12-04 14:37:10', 'successgen' => '3',
        'duration' => '1', 'failures' => null, 'message' => ''
    ],
    null
);
$t->check(
    'a non-empty integrity time stays Y-m-d H:i:s, with a __display sibling',
    1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $shaped['lastSuccess'])
        && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', (string)$shaped['readAt'])
        && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $shaped['lastAttempt'])
        && '' !== ($shaped['readAt__display'] ?? '')
);
$t->check(
    'a node with no row is Not Verified',
    'notverified' === $rows[1]['state'] && 'Not Verified' === $rows[1]['label']
        && 0 === $rows[1]['generation'] && [] === $rows[1]['failures']
);

// 3b. Expired (#2429, phase 3) on the Integrity tab: with the validity period
// on, a Verified row read before the cutoff, or at an unknown time, is Expired.
FogTestHarness::setStatic(
    'FOGBase',
    '_settingsCache',
    ['IMAGEVERIFYVALIDDAYS' => ['value' => '30', 'ts' => time()]]
);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
$verifiedRow = function ($nid, $readat) {
    return [
        'gid' => '1', 'gname' => 'A', 'isprimary' => '1', 'master' => '1',
        'enabled' => '1', 'imggen' => '3', 'nid' => $nid, 'nname' => 'n' . $nid,
        'ivid' => '5', 'state' => 'verified', 'gen' => '3', 'requested' => '0',
        'attempt' => null, 'success' => null, 'successgen' => '3',
        'duration' => '1', 'failures' => null, 'message' => '',
        'readat' => $readat
    ];
};
$db->responder = function ($statement, $binds) use ($verifiedRow) {
    if (false === strpos($statement, 'imageVerifications')) {
        return null;
    }
    return [
        $verifiedRow('20', date('Y-m-d H:i:s')),
        $verifiedRow('21', '2001-01-01 00:00:00'),
        $verifiedRow('22', null)
    ];
};
$exp = ImageIntegrity::rows(5);
$t->check(
    'with the validity period on, an old read and an unknown read are Expired, a fresh read Verified',
    'verified' === $exp[0]['state'] && 'expired' === $exp[1]['state']
        && 'expired' === $exp[2]['state'] && 'Expired' === $exp[1]['label']
);
FogTestHarness::setStatic('FOGBase', '_settingsCache', []);

// 4. request(): one statement, every enabled node, ON DUPLICATE KEY.
$sql = [];
$bound = [];
$db->responder = function ($statement, $binds) use (&$sql, &$bound) {
    $sql[] = $statement;
    $bound = $binds;
    return null;
};
ImageIntegrity::request(5);
$t->check('one statement for every node', 1 === count($sql));
$t->check(
    'it inserts the row a node lacks and updates one it has',
    false !== strpos($sql[0], 'INSERT INTO `imageVerifications`')
        && false !== strpos($sql[0], 'ON DUPLICATE KEY UPDATE')
        && 'pending' === ($bound[':pending'] ?? null)
        && 'pending' === ($bound[':pendingagain'] ?? null)
        && false !== strpos($sql[0], '`ivRequested` = 1')
);
$t->check(
    'it stamps the request time on the database clock, on insert and on update (R6)',
    2 === substr_count($sql[0], 'NOW()')
        && false !== strpos($sql[0], '`ivRequestedAt` = NOW()')
);
$t->check(
    'it reaches the nodes of every group of the image, enabled ones only',
    false !== strpos($sql[0], '`imageGroupAssoc`.`igaImageID` = :imagematch')
        && false !== strpos($sql[0], '`ngmIsEnabled` = 1')
);

// 5. Wiring.
// The route table, dispatched by the real FastRoute dispatcher (S2).
$define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
$define->setAccessible(true);
$router = \FOG\Router\Route::newDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);
$hit = $router->dispatch('GET', '/image/5/integrity');
$t->check(
    'GET /image/5/integrity resolves to imageIntegrity under the name the permission table knows',
    \FastRoute\Dispatcher::FOUND === $hit[0]
        && 'imageintegrity' === $hit[1]['name']
        && [\FOG\Router\Route::class, 'imageIntegrity'] === $hit[1]['target']
        && ['id' => '5'] === $hit[2]
);
$hit = $router->dispatch('POST', '/image/5/verify');
$t->check(
    'POST /image/5/verify resolves to imageVerify under the name the permission table knows',
    \FastRoute\Dispatcher::FOUND === $hit[0]
        && 'imageverify' === $hit[1]['name']
        && [\FOG\Router\Route::class, 'imageVerify'] === $hit[1]['target']
        && ['id' => '5'] === $hit[2]
);
$t->check(
    'a GET of /image/5/verify and a POST of /image/5/integrity are refused',
    \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch('GET', '/image/5/verify')[0]
        && \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch('POST', '/image/5/integrity')[0]
);

// Doubles for the collaborators of the lifted methods below. They live in a
// namespace of their own, so the lifted code resolves Authorization, Image
// and ImageIntegrity to them, and everything else to the real classes.
eval(
    'namespace FOG\IntegrityStub;'
    . 'class Authorization {'
    . '  public static $calls = []; public static $can = false; public static $inScope = true;'
    . '  public static function objectInScope($c, $id) { return self::$inScope; }'
    . '  public static function requireApiObjectScope($c, $id) { self::$calls[] = "scope:$c:$id"; }'
    . '  public static function can($p) { return self::$can; }'
    . '}'
    . 'class Image {'
    . '  public static $valid = true; public static $loaded = 0; public static $state = 0;'
    . '  public function __construct($id) { self::$loaded++; }'
    . '  public function isValid() { return self::$valid; }'
    . '  public function get($k) { return "dataState" === $k ? self::$state : "img-name"; }'
    . '}'
    // The audit writer: the real constants, and a record() that keeps the
    // row (#2429, the image.verify.requested row).
    . 'class Audit extends \FOG\Audit\Audit {'
    . '  public static $rows = [];'
    . '  public static function record(array $row) { self::$rows[] = $row; return true; }'
    . '}'
    . 'class ImageIntegrity {'
    . '  const VERIFIED = \FOG\Util\ImageIntegrity::VERIFIED; const EXPIRED = \FOG\Util\ImageIntegrity::EXPIRED;'
    . '  public static $row = ["nodeID" => 1];'
    . '  public static $requested = [];'
    . '  public static function request($id) { self::$requested[] = (int)$id; \FOG\IntegrityStub\Authorization::$calls[] = "request:$id"; if (class_exists("FOG\\\\IntegrityStub\\\\PageStub", false)) { \FOG\IntegrityStub\PageStub::$order[] = "request"; } }'
    // As PDODB: a failed read throws only when the caller asks for that.
    . '  public static $fail = false;'
    . '  public static function rows($id) {'
    . '    if (self::$fail && \FOG\Db\PDODB::$throwOnQueryError) { throw new \PDOException("rows gone"); }'
    . '    return self::$fail ? [] : [self::$row];'
    . '  }'
    . '  public static function timeDisplay($v) { return "<" . $v . ">"; }'
    // The REST routes map a Pulling row through the real apiRows() (its own
    // check is below); the stub passes the rows through.
    . '  public static function apiRows(array $rows) { return $rows; }'
    // The real audit row of a request, shared by the page and the route.
    . FogTestHarness::liftMethod($web . '/src/Util/ImageIntegrity.php', 'requestAuditRow')
    . '}'
);

// The REST route, the real method: scope first, then the request, then 202.
eval(
    'namespace FOG\IntegrityStub;'
    . 'use FOG\Router\HTTPResponseCodes;'
    . 'use FOG\Router\Problem;'
    . 'use FOG\Util\ImagingEngine;'
    . 'class RouteStub {'
    . '  public static $sent = [];'
    . '  public static function sendResponse($code, $body) { self::$sent[] = [$code, $body]; throw new \RuntimeException("sent"); }'
    . '  public static function printer($data, $code) { self::$sent[] = [$code, $data]; }'
    . FogTestHarness::liftMethod(fogRouteFileOf('imageVerify'), 'imageVerify')
    . '}'
);
\FOG\IntegrityStub\RouteStub::imageVerify(5);
$t->check(
    'the verify route checks object scope, then asks, then answers 202',
    ['scope:image:5', 'request:5'] === \FOG\IntegrityStub\Authorization::$calls
        && [[202, ['rows' => [['nodeID' => 1]]]]] === \FOG\IntegrityStub\RouteStub::$sent
);
// The audit row of the request (#2429, ADR 0021): the image, the permission,
// and no createdBy (the actor is the user, which record() fills in).
$t->check(
    'the verify route writes one image.verify.requested row for the image, with image.edit and an allowed outcome',
    1 === count(\FOG\IntegrityStub\Audit::$rows)
        && 'image.verify.requested' === \FOG\IntegrityStub\Audit::$rows[0]['type']
        && 'image' === \FOG\IntegrityStub\Audit::$rows[0]['subjectType']
        && 5 === \FOG\IntegrityStub\Audit::$rows[0]['subjectID']
        && 'img-name' === \FOG\IntegrityStub\Audit::$rows[0]['subjectLabel']
        && 'image.edit' === \FOG\IntegrityStub\Audit::$rows[0]['permission']
        && 'allowed' === \FOG\IntegrityStub\Audit::$rows[0]['outcome']
        && !isset(\FOG\IntegrityStub\Audit::$rows[0]['createdBy'])
);
\FOG\IntegrityStub\Audit::$rows = [];
\FOG\IntegrityStub\Authorization::$calls = [];
\FOG\IntegrityStub\Image::$valid = false;
\FOG\IntegrityStub\RouteStub::$sent = [];
try {
    \FOG\IntegrityStub\RouteStub::imageVerify(6);
} catch (\RuntimeException $e) {
}
$t->check(
    'the verify route answers 404 for an image that does not exist and asks for nothing',
    ['scope:image:6'] === \FOG\IntegrityStub\Authorization::$calls
        && 404 === \FOG\IntegrityStub\RouteStub::$sent[0][0]
);
\FOG\IntegrityStub\Image::$valid = true;
// An image whose engine was changed has no files to verify (#3690).
foreach ([1, 2] as $state) {
    \FOG\IntegrityStub\Image::$state = $state;
    \FOG\IntegrityStub\Audit::$rows = [];
    \FOG\IntegrityStub\Authorization::$calls = [];
    \FOG\IntegrityStub\RouteStub::$sent = [];
    try {
        \FOG\IntegrityStub\RouteStub::imageVerify(5);
    } catch (\RuntimeException $e) {
    }
    list($code, $body) = \FOG\IntegrityStub\RouteStub::$sent[0];
    $t->check(
        "the verify route answers 409 for an image in data state $state, after the scope check, and asks for nothing",
        409 === $code && 'request.conflict' === json_decode($body, true)['code']
            && ['scope:image:5'] === \FOG\IntegrityStub\Authorization::$calls
            && [] === \FOG\IntegrityStub\Audit::$rows
    );
}
\FOG\IntegrityStub\Image::$state = 0;
// The OpenAPI document, built for real (F6).
$doc = \FOG\Router\OpenAPI::document();
$t->check(
    'the OpenAPI document describes GET /image/{id}/integrity and POST /image/{id}/verify, each with its one method',
    ['get'] === array_keys($doc['paths']['/image/{id}/integrity'] ?? [])
        && ['post'] === array_keys($doc['paths']['/image/{id}/verify'] ?? [])
        && isset($doc['paths']['/image/{id}/integrity']['get']['responses']['200'])
        && isset($doc['paths']['/image/{id}/verify']['post']['responses']['202'])
);

// The Integrity tab and the Images Overview pane, rendered by the real
// methods of the real page class (no constructor: it needs a request). The
// image is a stub with an id; Authorization is the real one, and a user
// holds image.edit only when the test grants it.
$pageClass = new \ReflectionClass('FOG\Pages\ImageManagement');
$render = function ($method) use ($pageClass) {
    $page = $pageClass->newInstanceWithoutConstructor();
    $obj = new class {
        public function get($k)
        {
            return 'id' === $k ? 5 : 'img5';
        }
        public function isValid()
        {
            return true;
        }
    };
    $prop = new \ReflectionProperty('FOG\Base\FOGPage', 'obj');
    $prop->setAccessible(true);
    $prop->setValue($page, $obj);
    ob_start();
    $page->$method();
    return (string)ob_get_clean();
};
$grant = function (array $perms) {
    $user = new class extends \FOG\Items\User {
        public function isValid()
        {
            return true;
        }
        public function get($k = '')
        {
            return 'id' === $k ? 7 : parent::get($k);
        }
    };
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    FogTestHarness::setStatic('Authorization', '_permCache', [7 => $perms]);
};
$button = '/<div class="card-footer"><button id="%s" class="btn btn-primary float-end" type="button">Verify Image<\/button>%s<\/div>/';
// The Overview footer also holds the Enabled and Replicate buttons (#3843).
$switches = '(<button id="itemswitch-[^>]*>[^<]*<\/button>)+';
$grant(['image.view']);
$tab = $render('imageIntegrity');
$pane = $render('overviewPane');
$t->check(
    'a viewer sees the integrity table and no Verify Image button, on the tab or the Overview',
    false !== strpos($tab, 'id="image-integrity-table"')
        && false === strpos($tab, 'Verify Image</button>')
        && false === strpos($pane, 'Verify Image</button>')
);
$t->check(
    'the tab holds the text and no rows, and it reads none',
    false !== strpos($tab, ' data-i18n="') && false === strpos($tab, 'data-rows')
);
$grant(['image.edit']);
$tab = $render('imageIntegrity');
$pane = $render('overviewPane');
$t->check(
    'an editor sees Verify Image as a primary button on the right of the tab card footer',
    1 === preg_match(sprintf($button, 'image-verify', ''), $tab)
);
$t->check(
    'an editor sees Verify Image in the Storage card of the Overview pane (R11), after the node table',
    1 === preg_match(sprintf($button, 'image-overview-verify', $switches), $pane)
        && strpos($pane, 'id="image-overview-nodes"') < strpos($pane, 'id="image-overview-verify"')
);
$t->check(
    'neither render carries an inline event handler',
    0 === preg_match('/\bon(click|change|submit|load)\s*=/i', $tab . $pane)
);

// The Verify Image POST: the real method, lifted into a stub whose own
// checkAuthAndCSRF, jsonSend and posted id stand in for the web request.
eval(
    'namespace FOG\IntegrityStub;'
    . 'use FOG\Db\PDODB;'
    . 'use FOG\Router\HTTPResponseCodes;'
    . 'use FOG\Util\ImagingEngine;'
    . 'class PageStub {'
    . '  public static $order = []; public static $posted = 0; public $sent = [];'
    . '  public static function checkAuthAndCSRF() { self::$order[] = "auth"; }'
    . '  protected function _postedImageID() { return self::$posted; }'
    . '  public function jsonSend($code, $body) { $this->sent[] = [$code, json_decode($body, true)]; }'
    . '  public static $faults = [];'
    . '  public static function logFault($s) { self::$faults[] = $s; }'
    . FogTestHarness::liftMethod($web . '/src/Pages/ImageManagement.php', 'verifyimagePost')
    . FogTestHarness::liftMethod($web . '/src/Pages/ImageManagement.php', '_integrityRows')
    . '}'
    // The waits of an image (#4190): node ID => since, reason and refusal, or an
    // exception. The SQL runs in tests/image-copy-wait-db.test.php.
    . 'class ImageCopyWaitManager {'
    . '  public static $waits = [];'
    . '  public function forImage($id) { if (self::$waits instanceof \Throwable) { throw self::$waits; } return self::$waits; }'
    . '  public static function reasonText($c) { return \FOG\Managers\ImageCopyWaitManager::reasonText($c); }'
    . '}'
    // The pools that are off (#4353): node ID => path, or an exception. The SQL
    // runs in tests/image-replication-overview-db.test.php.
    . 'class StoragePaths {'
    . '  public static $off = []; public static $canName = true;'
    . '  public static function offPools($id) { if (self::$off instanceof \Throwable) { throw self::$off; } return self::$off; }'
    . '  public static $asked = [];'
    . '  public static function canName(...$ids) { self::$asked[] = $ids; return self::$canName; }'
    . '}'
);
$post = function ($id) {
    \FOG\IntegrityStub\PageStub::$order = [];
    \FOG\IntegrityStub\PageStub::$posted = $id;
    \FOG\IntegrityStub\ImageIntegrity::$requested = [];
    $stub = new \FOG\IntegrityStub\PageStub();
    $stub->verifyimagePost();
    return $stub->sent[0];
};
list($code, $body) = $post(5);
$t->check(
    'the verify POST checks the session and CSRF first, then asks (in that order), and answers 202 with the rows',
    ['auth', 'request'] === \FOG\IntegrityStub\PageStub::$order
        && [5] === \FOG\IntegrityStub\ImageIntegrity::$requested
        && 202 === $code && [['nodeID' => 1]] === $body['rows']
);
$auditRows = \FOG\IntegrityStub\Audit::$rows;
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [
    1 => ['since' => 'T1', 'reason' => 'reading', 'refusal' => null], 2 => ['since' => 'T2', 'reason' => 'pin', 'refusal' => null]
];
$t->check(
    'its rows say since when the newest copy waits, and why (#4190)',
    [['nodeID' => 1, 'wait' => 'Waits for the newest copy since <T1>: the target is still reading its files']] === $post(5)[1]['rows']
);
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [1 => ['since' => 'T1', 'reason' => 'deleted', 'refusal' => 'why']];
$t->check(
    'or since when FOG refuses the copy, and why (#4338)',
    [['nodeID' => 1, 'wait' => 'Not copied to this storage node since <T1>: why']] === $post(5)[1]['rows']
);
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = new \RuntimeException('no table');
list($code, $body) = $post(5);
$t->check(
    'waits that cannot be read: the rows arrive without them, and the fault is logged',
    202 === $code && [['nodeID' => 1]] === $body['rows'] && ['Integrity tab: no table'] === \FOG\IntegrityStub\PageStub::$faults
);
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [];
\FOG\IntegrityStub\PageStub::$faults = [];
\FOG\IntegrityStub\StoragePaths::$off = [1 => '/images2', 2 => '/other'];
$t->check(
    'a storage pool that is turned off: the row of the node says so, with the path (#4353)',
    [['nodeID' => 1, 'wait' => 'The storage pool /images2 is turned off.']] === $post(5)[1]['rows']
);
\FOG\IntegrityStub\StoragePaths::$canName = false;
$t->check(
    'and with no path for a user who may not see the storage node',
    [['nodeID' => 1, 'wait' => 'The storage pool of the image is turned off.']] === $post(5)[1]['rows']
        && [[1], [1]] === \FOG\IntegrityStub\StoragePaths::$asked
);
\FOG\IntegrityStub\StoragePaths::$canName = true;
foreach (['reading' => null, 'deleted' => 'why'] as $reason => $refusal) {
    \FOG\IntegrityStub\ImageCopyWaitManager::$waits = [1 => ['since' => 'T1', 'reason' => $reason, 'refusal' => $refusal]];
    $t->check(
        'it replaces a stored ' . (null === $refusal ? 'wait' : 'refusal'),
        [['nodeID' => 1, 'wait' => 'The storage pool /images2 is turned off.']] === $post(5)[1]['rows']
    );
}
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [];
foreach (array_keys(\FOG\Util\ImageIntegrity::STATES) as $state) {
    $row = \FOG\IntegrityStub\ImageIntegrity::$row = ['nodeID' => 1, 'state' => $state];
    $isCopy = in_array($state, ['verified', 'expired'], true);
    $t->check(
        "a row in the state $state " . ($isCopy ? 'is the current copy, so it does not wait' : 'waits for the pool'),
        [$isCopy ? $row : $row + ['wait' => 'The storage pool /images2 is turned off.']] === $post(5)[1]['rows']
    );
}
\FOG\IntegrityStub\ImageIntegrity::$row = ['nodeID' => 1];
\FOG\IntegrityStub\StoragePaths::$off = new \RuntimeException('no pools');
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [1 => ['since' => 'T1', 'reason' => 'deleted', 'refusal' => 'why']];
list($code, $body) = $post(5);
$t->check(
    'pools that cannot be read: the rows arrive with their stored waits, and the fault is logged',
    202 === $code && [['nodeID' => 1, 'wait' => 'Not copied to this storage node since <T1>: why']] === $body['rows']
        && ['Integrity tab: no pools'] === \FOG\IntegrityStub\PageStub::$faults
);
\FOG\IntegrityStub\StoragePaths::$off = [];
\FOG\IntegrityStub\ImageCopyWaitManager::$waits = [];
\FOG\IntegrityStub\PageStub::$faults = [];
\FOG\IntegrityStub\ImageIntegrity::$fail = true;
list($code, $body) = $post(5);
\FOG\IntegrityStub\ImageIntegrity::$fail = false;
$t->check(
    'rows that cannot be read after the request: it is still accepted, with no list, not with an empty one',
    202 === $code && [5] === \FOG\IntegrityStub\ImageIntegrity::$requested && !isset($body['rows'])
        && 'Verification requested.' === $body['msg']
        && ['Integrity tab: rows gone'] === \FOG\IntegrityStub\PageStub::$faults
        && false === \FOG\Db\PDODB::$throwOnQueryError
);
\FOG\IntegrityStub\Audit::$rows = $auditRows;
$t->check(
    'the verify POST writes one image.verify.requested row for the image, with image.edit and an allowed outcome',
    1 === count(\FOG\IntegrityStub\Audit::$rows)
        && 'image.verify.requested' === \FOG\IntegrityStub\Audit::$rows[0]['type']
        && 5 === \FOG\IntegrityStub\Audit::$rows[0]['subjectID']
        && 'img-name' === \FOG\IntegrityStub\Audit::$rows[0]['subjectLabel']
        && 'image.edit' === \FOG\IntegrityStub\Audit::$rows[0]['permission']
        && 'allowed' === \FOG\IntegrityStub\Audit::$rows[0]['outcome']
        && !isset(\FOG\IntegrityStub\Audit::$rows[0]['createdBy'])
);
\FOG\IntegrityStub\Audit::$rows = [];
\FOG\IntegrityStub\Authorization::$inScope = false;
\FOG\IntegrityStub\Image::$loaded = 0;
list($code, $body) = $post(5);
$t->check(
    'an image out of the user\'s scope is refused as one that does not exist, and nothing is requested (R2)',
    404 === $code && 'No such image.' === $body['error']
        && [] === \FOG\IntegrityStub\ImageIntegrity::$requested
);
$t->check(
    'the scope gate runs before the image is loaded (no Image is built for an image out of scope)',
    0 === \FOG\IntegrityStub\Image::$loaded
);
\FOG\IntegrityStub\Authorization::$inScope = true;
\FOG\IntegrityStub\Image::$valid = false;
list($code, $body) = $post(5);
$t->check(
    'an image that does not exist is refused the same way',
    404 === $code && 'No such image.' === $body['error']
        && [] === \FOG\IntegrityStub\ImageIntegrity::$requested
);
\FOG\IntegrityStub\Image::$valid = true;
list($code, $body) = $post(0);
$t->check(
    'no posted id is refused and nothing is requested',
    404 === $code && [] === \FOG\IntegrityStub\ImageIntegrity::$requested
);
foreach ([1, 2] as $state) {
    \FOG\IntegrityStub\Image::$state = $state;
    list($code, $body) = $post(5);
    $t->check(
        "an image in data state $state is refused with 409 and nothing is requested (#3690)",
        409 === $code && '' !== $body['error'] && [] === \FOG\IntegrityStub\ImageIntegrity::$requested
    );
    \FOG\IntegrityStub\Authorization::$inScope = false;
    $t->check(
        "an image in data state $state out of the user's scope is still one that does not exist",
        404 === $post(5)[0]
    );
    \FOG\IntegrityStub\Authorization::$inScope = true;
}
\FOG\IntegrityStub\Image::$state = 0;
$t->check(
    'a refused verify POST (scope, no image, no id, no data) writes no audit row',
    [] === \FOG\IntegrityStub\Audit::$rows
);

// 6. The list of the tab, through the real dispatcher.
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the cases of getIntegrityList did not run');
    $t->skip('no php-cgi binary; the cases of getIntegrityList cannot run');
}
$list = static function ($case) {
    $answer = problemCgi(__FILE__, $case, ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    return [
        $answer['status'],
        $answer['headers']['x-integrity-read'] ?? null,
        json_decode($answer['body'], true),
        $answer['raw'] ?? ''
    ];
};
list($code, $read, $body, $raw) = $list('image.view:5:ok');
$t->check(
    'getIntegrityList answers a viewer with the rows of the image: ' . $raw,
    200 === $code && '5' === $read && ['data'] === array_keys((array)$body) && 1 === count($body['data'])
        && 10 === $body['data'][0]['nodeID'] && 'failed' === $body['data'][0]['state']
        && [['path' => 'a/<b>', 'problem' => 'checksum']] === $body['data'][0]['failures']
);
$t->check(
    'a message that is not UTF-8 does not empty the list',
    "bad \u{FFFD} name" === ($body['data'][0]['message'] ?? null)
);
list($code, $read, $body, $raw) = $list('image.view:5:empty');
$t->check('an image with no storage node has no rows: ' . $raw, 200 === $code && ['data' => []] === $body);
list($code, $read, $body, $raw) = $list('image.view:5:fail');
$t->check(
    'a failed read is an error, not an image with no storage node, and it shows no SQL: ' . $raw,
    500 === $code && '' !== ($body['error'] ?? '') && !isset($body['data']) && false === strpos($raw, 'secret')
);
list($code, $read, $body, $raw) = $list('image.view:8:ok');
$t->check(
    'an image out of the scope of the user is refused, and nothing is read: ' . $raw,
    403 === $code && null === $read && isset($body['error']) && !isset($body['data'])
);
list($code, $read, $body, $raw) = $list('host.view:5:ok');
$t->check(
    'a user without image.view is refused, and nothing is read: ' . $raw,
    403 === $code && null === $read && !isset($body['data'])
);

$js = $src('management/js/fog/image/fog.image.edit.js');
// Only this tab, from its heading to the next one: the move of an image (#3128)
// has a timer.
$tab = 1 === preg_match('~// INTEGRITY TAB.*?// -{20}~s', $js, $found) ? $found[0] : '';
$t->check(
    'the tab script posts imageid and starts no timer',
    false !== strpos($js, "{imageid: Common.id}")
        && false !== strpos($tab, 'sub=verifyimage')
        && false !== strpos($tab, '#image-verify')
        && 1 !== preg_match('/set(Timeout|Interval)/', $tab)
);
$t->check(
    'the tab script shows the wait of a row, escaped, and only there (#4190)',
    1 === substr_count($js, '$.escapeHtml(r.wait)') && 2 === substr_count($js, 'r.wait')
);

$t->finish();
