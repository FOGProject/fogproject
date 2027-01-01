<?php
/**
 * The import of a WIM file (#3574): permissions, routes, page and documents.
 *
 * tests/wim-import-db.test.php sends the requests. This test needs no
 * database, and pins what decides who may send them:
 *
 *  1. Both routes and both page subs need image.edit, the read too, on GET
 *     and on POST. No new permission exists.
 *  2. Both v1 routes resolve, and only their own method does. The import
 *     reads the Idempotency-Key header.
 *  3. v2 has both as actions, and only the import takes a body.
 *  4. A GET of a page sub answers 405 and does no work.
 *  5. The tab: the buttons, their order, and no inline handler. The script
 *     posts imageid, escapes every value, and does not poll.
 *  6. All three OpenAPI documents describe both.
 *
 * Usage: php tests/wim-import-routes.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

use FOG\Auth\Authorization;
use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\V2Handler;
use FOG\Router\V2OpenAPI;
use FOG\Router\V2Routes;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('wim-import-routes');
FogTestHarness::fakeDb();
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// ----- 1. permissions, through the real resolvers

foreach (['imagewim', 'imagewimimport'] as $route) {
    $got = Authorization::resolveApiPermission($route);
    $t->check("the route $route needs image.edit, got " . json_encode($got), 'image.edit' === $got);
}
foreach (['readwim', 'importwim'] as $sub) {
    foreach ([true, false] as $post) {
        $got = Authorization::resolvePagePermission('image', $sub, $post);
        $t->check("the sub $sub needs image.edit on " . ($post ? 'POST' : 'GET') . ', got ' . json_encode($got), 'image.edit' === $got);
    }
}

// ----- 2. the v1 routes, by the real dispatcher

$define = new \ReflectionMethod(Route::class, 'defineRoutes');
if (PHP_VERSION_ID < 80100) {
    $define->setAccessible(true);
}
$router = Route::newDispatcher(static function (\FastRoute\RouteCollector $r) use ($define) {
    $define->invoke(null, $r);
});
foreach (['GET' => ['imagewim', 'imageWim'], 'POST' => ['imagewimimport', 'imageWimImport']] as $method => list($name, $target)) {
    $hit = $router->dispatch($method, '/image/5/wim');
    $t->check(
        "$method /image/5/wim is $name",
        \FastRoute\Dispatcher::FOUND === $hit[0] && $name === $hit[1]['name']
            && [Route::class, $target] === $hit[1]['target'] && ['id' => '5'] === $hit[2]
    );
}
foreach (['PUT', 'DELETE'] as $method) {
    $t->check("$method /image/5/wim is refused", \FastRoute\Dispatcher::METHOD_NOT_ALLOWED === $router->dispatch($method, '/image/5/wim')[0]);
}
$t->check('/image/x/wim is no route of an image', 'imagewim' !== ($router->dispatch('GET', '/image/x/wim')[1]['name'] ?? ''));
$keyed = (array)(new \ReflectionClassConstant(Route::class, 'IDEMPOTENT_POST_ROUTES'))->getValue();
$t->check('the import reads the Idempotency-Key', isset($keyed['imagewimimport']));

// ----- 3. the v2 actions

$actions = (array)(new \ReflectionClassConstant(V2Routes::class, 'ACTIONS'))->getValue();
foreach (['read-wim' => ['imagewim', 'readWim'], 'import-wim' => ['imagewimimport', 'importWim']] as $path => list($route, $op)) {
    $action = $actions["/images/{id}/actions/$path"] ?? [];
    $t->check(
        "v2 $path is the route $route, so it has the same permission",
        ['image', $route, $op] === [$action['class'] ?? '', $action['route'] ?? '', $action['op'] ?? '']
    );
}
$bodies = (array)(new \ReflectionClassConstant(V2Handler::class, 'WITH_BODY'))->getValue();
$t->check('only the import takes a body', in_array('importWim', $bodies, true) && !in_array('readWim', $bodies, true));

// ----- 4 and 5. the page

/** What the page answers, in place of the end of the request. */
class WirSent extends \RuntimeException
{
}

/** The real page, without the constructor, which needs a request. */
class WirPage extends \FOG\Pages\ImageManagement
{
    public function __construct()
    {
    }
    public static function jsonSend($code, $body)
    {
        throw new WirSent($code . ' ' . $body);
    }
}
foreach (['readwim' => 'Read WIM File Failed', 'importwim' => 'Import WIM File Failed'] as $sub => $title) {
    $got = '';
    try {
        (new WirPage())->$sub();
    } catch (WirSent $sent) {
        $got = $sent->getMessage();
    }
    $t->check(
        "a GET of $sub answers 405: $got",
        '405 {"error":"This endpoint only accepts POST.","title":"' . $title . '"}' === $got
    );
    $t->check("$sub has a POST method", method_exists(\FOG\Pages\ImageManagement::class, $sub . 'Post'));
}
$tab = static function (array $values) {
    $page = new WirPage();
    $obj = new \FOG\Items\Image();
    foreach ($values as $key => $value) {
        $obj->set($key, $value);
    }
    $prop = new \ReflectionProperty(\FOG\Base\FOGPage::class, 'obj');
    if (PHP_VERSION_ID < 80100) {
        $prop->setAccessible(true);
    }
    $prop->setValue($page, $obj);
    ob_start();
    $page->imageWimFile();
    return (string)ob_get_clean();
};
$html = $tab(['id' => 5, 'engine' => 'wim', 'wimIndex' => 6, 'wimAppliedBytes' => 500]);
$t->check('the tab names the index in use', false !== strpos($html, 'This image uses index 6 of the imported file.'));
$t->check(
    'Import is first and primary, and disabled; Read file is secondary',
    1 === preg_match(
        '/<div class="card-footer"><button id="image-wim-import" class="btn btn-primary float-end" type="button" disabled>Import<\/button>'
        . '<button id="image-wim-read" class="btn btn-secondary float-end" type="button">Read file<\/button><\/div>/',
        $html
    )
);
$t->check('no inline handler', 0 === preg_match('/\bon(click|change|submit|load)\s*=/i', $html));
$html = $tab(['id' => 5, 'engine' => 'wim', 'wimIndex' => 1, 'wimAppliedBytes' => 0]);
$t->check('a captured image has no imported file', false !== strpos($html, 'This image has no imported file.</p>'));

$js = (string)file_get_contents($web . '/management/js/fog/image/fog.image.edit.js');
$from = strpos($js, 'WIM FILE TAB');
$js = substr($js, (int)$from, (int)strpos($js, '// ------', (int)$from) - (int)$from);
$t->check(
    'the script posts imageid to both subs, and starts no timer',
    $from > 0 && false !== strpos($js, 'imageid: Common.id') && false !== strpos($js, "'readwim'") && false !== strpos($js, "'importwim'")
        && 0 === preg_match('/setTimeout|setInterval/', $js)
);
foreach (['name', 'edition', 'arch', 'size', 'refusal'] as $field) {
    $t->check(
        "the script escapes $field everywhere it draws it",
        substr_count($js, "+ r.$field") === 0 && false !== strpos($js, "\$.escapeHtml(r.$field)")
    );
}

// ----- 6. the documents

foreach (['unversioned' => false, 'v1' => true] as $which => $versioned) {
    $item = OpenAPI::document($versioned)['paths']['/image/{id}/wim'] ?? [];
    $t->check(
        "the $which document has the read (200) and the import (202)",
        ['get', 'post'] === array_values(array_intersect(array_keys($item), ['get', 'post']))
            && isset($item['get']['responses']['200'], $item['post']['responses']['202'], $item['post']['requestBody'])
    );
    $answer = $item['get']['responses']['200']['content']['application/json']['schema'] ?? [];
    $asked = $item['post']['requestBody']['content']['application/json']['schema'] ?? [];
    $t->check(
        "the $which document has fileId in the read, and as an optional field of the import",
        'string' === ($answer['properties']['fileId']['type'] ?? '') && 'string' === ($asked['properties']['fileId']['type'] ?? '')
            && ['index'] === ($asked['required'] ?? [])
    );
    foreach (['get', 'post'] as $method) {
        $t->check(
            "the $which document says that $method needs image.edit",
            false !== strpos((string)json_encode($item[$method] ?? []), 'image.edit')
        );
    }
}
$doc = V2OpenAPI::document();
$read = $doc['paths']['/images/{id}/actions/read-wim']['post'] ?? [];
$import = $doc['paths']['/images/{id}/actions/import-wim']['post'] ?? [];
$t->check('the v2 document: the read answers 200 and takes no body', isset($read['responses']['200']) && !isset($read['requestBody']));
$t->check('the v2 document: the import answers 202 and takes a body', isset($import['responses']['202'], $import['requestBody']));
$t->check(
    'the v2 document has the four schemas, with the names of the answer',
    ['folder', 'nodeName', 'fileBytes', 'fileId', 'index', 'editions'] === array_keys($doc['components']['schemas']['ImageWimFile']['properties'] ?? [])
        && ['index', 'name', 'edition', 'architecture', 'appliedBytes', 'refusal'] === array_keys($doc['components']['schemas']['ImageWimEdition']['properties'] ?? [])
        && ['index', 'fileId'] === array_keys($doc['components']['schemas']['ImageWimImport']['properties'] ?? [])
        && ['index'] === ($doc['components']['schemas']['ImageWimImport']['required'] ?? [])
        && ['index', 'name', 'appliedBytes', 'generation'] === array_keys($doc['components']['schemas']['ImageWimImported']['properties'] ?? [])
);

$t->finish();
