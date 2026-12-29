<?php
/**
 * GET /{class}/export and POST /{class}/import (#2279).
 *
 * The REST API reads and writes the same fog-export JSON and CSV as the
 * Import and Export pages, through the same code: FOGPage::exportJson() and
 * FOGPage::importText(). This drives the real router table, the real
 * permission resolver, the real menu builder, the real OpenAPI generator and
 * the real page classes, with a fake database behind them.
 *
 * Gates, each broken once to see it fail (see the PR for the list):
 *   - the two routes dispatch before the list and id routes;
 *   - permissions are {node}.view and {node}.create, and 'export' is still
 *     the SQL dump;
 *   - the eligible-class list is the menu's own Import/Export pages;
 *   - any other class answers 404;
 *   - the document lists both operations for an eligible class only;
 *   - the refusal paths of importText() and of the request;
 *   - the export never carries a secret and never reads a search.
 *
 * Usage: php tests/api-import-export.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

use FOG\Auth\Authorization;
use FOG\Router\OpenAPI;
use FOG\Router\Route;

FogTestHarness::boot('api-import-export');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

// The code under test can end the request: objectNotFound() redirects and
// exits. An exit that skips $t->finish() is a failure, whatever its status.
$GLOBALS['apiImportExportFinished'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['apiImportExportFinished']) {
        fwrite(STDERR, "FAIL: the test ended before its last check ran (an exit in the code under test)\n");
        exit(1);
    }
});

// Act as an administrator: the menu builder drops links the user lacks.
$admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $admin);
}
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// class => page node. The node is the class's permission entity, which is how
// Route::importExportPage() finds the page.
$eligible = [];
foreach (Route::IMPORT_EXPORT_CLASSES as $class) {
    $eligible[$class] = Authorization::API_CLASS_ENTITIES[$class];
}

// --- 1. Routes dispatch to the new handlers, ahead of list and id ---------
$define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
$define->setAccessible(true);
$router = Route::newDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);
$named = function ($method, $uri) use ($router) {
    $res = $router->dispatch($method, $uri);
    return \FastRoute\Dispatcher::FOUND === $res[0]
        ? [$res[1]['name'], $res[2]]
        : [null, []];
};
foreach (['host', 'pxemenuoptions', 'user'] as $class) {
    list($name, $vars) = $named('GET', "/$class/export");
    $t->check("GET /$class/export is classexport", 'classexport' === $name);
    $t->check(
        "GET /$class/export keeps its class",
        $class === ($vars['class'] ?? null)
    );
    list($name) = $named('POST', "/$class/import");
    $t->check("POST /$class/import is classimport", 'classimport' === $name);
}
list($name) = $named('GET', '/system/export');
$t->check('GET /system/export is still the SQL dump', 'export' === $name);
list($name) = $named('GET', '/host/5');
$t->check('GET /host/5 is still indiv', 'indiv' === $name);
list($name) = $named('GET', '/host/list/export');
$t->check('GET /host/list/export is still a list filter', 'list' === $name);
list($name) = $named('POST', '/host/export');
$t->check('POST /host/export is not routed', null === $name);
list($name) = $named('GET', '/host/import');
$t->check('GET /host/import is not routed', null === $name);

// The order the issue asks for, in the source: the table is read in order by
// a router whose static routes win anyway, so only the source pins it.
$src = fogRouteSource();
$posExport = strpos($src, "'classexport');");
$posImport = strpos($src, "'classimport');");
$posIndiv = strpos($src, "[__CLASS__, 'indiv'], 'indiv'");
$posList = strpos($src, "[__CLASS__, 'listem'], 'list'");
$t->check(
    'classexport and classimport are registered before indiv and list',
    false !== $posExport && false !== $posImport
    && $posExport < $posIndiv && $posImport < $posIndiv
    && $posExport < $posList && $posImport < $posList
);

// --- 2. Permissions -------------------------------------------------------
$perm = function ($route, $class) {
    return Authorization::resolveApiPermission($route, $class);
};
$t->check('export of host needs host.view', 'host.view' === $perm('classexport', 'host'));
$t->check('import of host needs host.create', 'host.create' === $perm('classimport', 'host'));
$t->check(
    'export of pxemenuoptions needs ipxe.view',
    'ipxe.view' === $perm('classexport', 'pxemenuoptions')
);
$t->check(
    'import of pxemenuoptions needs ipxe.create',
    'ipxe.create' === $perm('classimport', 'pxemenuoptions')
);
$t->check(
    'the SQL dump route keeps its own permission',
    'system.export' === $perm('export', '')
);
$reg = Authorization::coreRegistry();
$bad = [];
foreach ($eligible as $class => $node) {
    foreach (['classexport' => 'view', 'classimport' => 'create'] as $route => $action) {
        if ($perm($route, $class) !== "$node.$action") {
            $bad[] = "$route/$class resolves to " . $perm($route, $class);
        }
        if (!in_array($action, (array)($reg[$node] ?? []), true)) {
            $bad[] = "$node does not declare $action";
        }
    }
}
$t->check(
    'every eligible class resolves to its node and its node declares view and create'
    . ($bad ? ' (' . implode('; ', $bad) . ')' : ''),
    [] === $bad
);

// --- 3. The eligible list is the pages that have Import and Export --------
$subMenu = new \ReflectionMethod('FOG\\Base\\FOGPage', '_buildSubMenuItems');
$subMenu->setAccessible(true);
$bad = [];
foreach ($eligible as $class => $node) {
    // The client modules have no submenu, and their page does not import or
    // export (#4043). The REST API still does, with importText() of that page.
    if ('module' === $class) {
        if ([] !== $subMenu->invoke(null, $node)) {
            $bad[] = "$class (node $node) has a menu";
        }
        continue;
    }
    $keys = array_keys($subMenu->invoke(null, $node));
    if (!in_array('export', $keys, true) || !in_array('import', $keys, true)) {
        $bad[] = "$class (node $node) has no Import and Export in its menu";
    }
}
foreach (Route::$validClasses as $class) {
    // 'ipxe' is the boot-attempt table. The iPXE page is pxemenuoptions.
    if (isset($eligible[$class]) || 'ipxe' === $class) {
        continue;
    }
    // A class that is no permission node has no page, so no menu.
    if (!isset($reg[$class])) {
        continue;
    }
    $keys = array_keys($subMenu->invoke(null, $class));
    if (in_array('export', $keys, true) && in_array('import', $keys, true)) {
        $bad[] = "$class has Import and Export in its menu and no API route";
    }
}
$t->check(
    'IMPORT_EXPORT_CLASSES matches the menus that offer Import and Export'
    . ($bad ? ' (' . implode('; ', $bad) . ')' : ''),
    [] === $bad
);

// --- 4. Any other class is 404 --------------------------------------------
$t->check(
    'a class with no Import/Export page has no page to build',
    null === Route::importExportPage('task', 'export')
    && null === Route::importExportPage('usergroup', 'import')
    && null === Route::importExportPage('ipxe', 'export')
);
list($code, $body) = Route::importRequest('task', '{"rows":[]}', 'application/json');
$t->check(
    'POST /task/import answers 404',
    404 === $code && isset($body['error'])
);
// sendResponse() throws instead of exiting under a result wrapper, which
// puts the status in the exception: the way to read a handler that ends the
// request.
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$answer = function (callable $fn) {
    try {
        $fn();
    } catch (\RuntimeException $e) {
        return [$e->getCode(), $e->getMessage()];
    }
    return [null, ''];
};
list($code) = $answer(function () {
    Route::classExport('task');
});
$t->check('GET /task/export answers 404', 404 === $code);
list($code) = $answer(function () {
    Route::classExport('ipxe');
});
$t->check('GET /ipxe/export (the boot-attempt table) answers 404', 404 === $code);

// --- 5. OpenAPI -----------------------------------------------------------
$doc = OpenAPI::document();
$paths = $doc['paths'];
foreach (['host', 'pxemenuoptions'] as $class) {
    $get = $paths["/$class/export"]['get'] ?? null;
    $post = $paths["/$class/import"]['post'] ?? null;
    $t->check("document lists GET /$class/export", is_array($get));
    $t->check("document lists POST /$class/import", is_array($post));
    $node = $eligible[$class];
    $t->check(
        "the $class export documents the permission the router checks",
        ($get['x-fog-permission'] ?? '') === "$node.view"
    );
    $t->check(
        "the $class import documents the permission the router checks",
        ($post['x-fog-permission'] ?? '') === "$node.create"
    );
    $t->check(
        "the $class import takes JSON and CSV and documents 202, 400, 403, 404, 500",
        isset($post['requestBody']['content']['application/json'])
        && isset($post['requestBody']['content']['text/csv'])
        && [] === array_diff(
            ['202', '400', '403', '404', '500'],
            array_keys($post['responses'] ?? [])
        )
    );
    $t->check(
        "the $class export answers the document as application/json",
        isset($get['responses']['200']['content']['application/json'])
    );
    $t->check(
        "the $class import has the limit of the rows, and the export has none",
        \FOG\Router\RouteImportExport::MAX_IMPORT_ROWS
            === ($post['requestBody']['content']['application/json']['schema']['properties']['rows']['maxItems'] ?? null)
        && !isset($get['responses']['200']['content']['application/json']['schema']['properties']['rows']['maxItems'])
    );
}
$t->check(
    'the document has no export or import for a class without the pages',
    !isset($paths['/task/export']) && !isset($paths['/task/import'])
    && !isset($paths['/usergroup/export']) && !isset($paths['/usergroup/import'])
    && !isset($paths['/ipxe/export']) && !isset($paths['/ipxe/import'])
);
$bad = [];
foreach (array_keys($eligible) as $class) {
    foreach (['export' => 'get', 'import' => 'post'] as $leaf => $verb) {
        if (!isset($paths["/$class/$leaf"][$verb])) {
            $bad[] = "$verb /$class/$leaf";
        }
    }
}
$t->check(
    'the document lists both operations for every eligible class'
    . ($bad ? ' (missing ' . implode(', ', $bad) . ')' : ''),
    [] === $bad
);
$ids = [];
foreach ($paths as $item) {
    foreach ($item as $op) {
        if (is_array($op) && isset($op['operationId'])
            && preg_match('/_(Export|Import)$/', $op['operationId'])
        ) {
            $ids[] = $op['operationId'];
        }
    }
}
$t->check(
    'the new operation ids are unique, as Class_Export and Class_Import',
    count($ids) === count(array_unique($ids))
    && 'Host_Export' === ($paths['/host/export']['get']['operationId'] ?? '')
    && 'Host_Import' === ($paths['/host/import']['post']['operationId'] ?? '')
);

// --- 6. The refusal paths of the request and of importText() --------------
list($code, $body) = Route::importRequest('host', '', 'text/csv');
$t->check(
    'an empty CSV body answers 400 with an error and a title',
    400 === $code && isset($body['error'], $body['title'])
);
list($code) = Route::importRequest('host', '', 'application/json');
$t->check('an empty JSON body answers 400', 400 === $code);
list($code) = Route::importRequest('host', "  \r\n ", '');
$t->check('a blank body answers 400', 400 === $code);
list($code, $body) = Route::importRequest(
    'host',
    '{"format":"fog-export","version":1,"type":"image","rows":[{"name":"a"}]}',
    'application/json'
);
$t->check(
    'a document for another class answers 400 and names it',
    400 === $code && false !== strpos((string)($body['error'] ?? ''), 'image')
);
list($code, $body) = Route::importRequest('host', '{"rows":[', 'application/json');
$t->check(
    'invalid JSON answers 400',
    400 === $code && false !== strpos((string)($body['error'] ?? ''), 'not valid JSON')
);
list($code, $body) = Route::importRequest('host', '{"rows":[]}', 'application/json');
$t->check(
    'a document with no rows answers 400',
    400 === $code && isset($body['error'])
);
list($code, $body) = Route::importRequest('host', '[1,2]', 'application/json');
$t->check(
    'rows that are not objects answer 400',
    400 === $code && isset($body['error'])
);
// No Content-Type: a body that opens with "{" is JSON, so the same wrong
// document is refused as JSON and not read as a CSV header.
list($code, $body) = Route::importRequest(
    'host',
    '{"type":"image","rows":[{"name":"a"}]}',
    ''
);
$t->check(
    'a body that opens with { is JSON with no Content-Type',
    400 === $code && false !== strpos((string)($body['error'] ?? ''), 'image export')
);
// A CSV is never sniffed, even when its first cell opens with "[".
// (The iPXE page: its CSV needs a header, so this refuses before any row.)
list($code, $body) = Route::importRequest(
    'pxemenuoptions',
    "[Lab] base,x\n",
    'text/csv; charset=utf-8'
);
$t->check(
    'a text/csv body that opens with [ is read as CSV, not JSON',
    400 === $code && '' !== (string)($body['error'] ?? '')
    && false === strpos((string)$body['error'], 'JSON')
);
list($code, $body) = Route::importRequest(
    'pxemenuoptions',
    "[Lab] base,x\n",
    'text/plain'
);
$t->check(
    'the same body with another Content-Type is sniffed as JSON',
    400 === $code && false !== strpos((string)($body['error'] ?? ''), 'JSON')
);
// The page and the API share one method.
$page = Route::importExportPage('host', 'import');
$t->check(
    'the import page and the API both run FOGPage::importText()',
    $page instanceof \FOG\Pages\HostManagement
    && 'FOG\\Base\\FOGPage' === (new \ReflectionMethod($page, 'importText'))->class
);
$ipxePage = Route::importExportPage('pxemenuoptions', 'import');
$t->check(
    'the iPXE page overrides importText() for its all-or-nothing import',
    $ipxePage instanceof \FOG\Pages\IpxeManagement
    && 'FOG\\Pages\\IpxeManagement' === (new \ReflectionMethod($ipxePage, 'importText'))->class
);
list($code, $body) = Route::importRequest('pxemenuoptions', '{"rows":[]}', 'application/json');
$t->check(
    'the iPXE import refuses an empty document with 400',
    400 === $code && isset($body['error'], $body['title'])
);

// The page's own globals are put back after the API builds a page.
$before = [array_key_exists('node', $GLOBALS), $GLOBALS['node'] ?? null,
    array_key_exists('sub', $GLOBALS), $GLOBALS['sub'] ?? null];
Route::importExportPage('group', 'export');
$t->check(
    'building a page leaves $node and $sub as they were',
    $before === [array_key_exists('node', $GLOBALS), $GLOBALS['node'] ?? null,
        array_key_exists('sub', $GLOBALS), $GLOBALS['sub'] ?? null]
);

// --- 7. The export: all rows, no search, no secret ------------------------
$run = function ($class) use ($answer, $db) {
    // The statements this call prepared, as a slice of the fake's log.
    $from = count($db->pdo->log);
    list($code, $body) = $answer(function () use ($class) {
        Route::classExport($class);
    });
    return [$code, $body, array_slice($db->pdo->log, $from)];
};
list($code, $body, $log) = $run('host');
$docOut = json_decode($body, true);
$t->check(
    'GET /host/export answers 200 with the fog-export document itself',
    200 === $code && is_array($docOut)
    && 'fog-export' === ($docOut['format'] ?? null)
    && 1 === ($docOut['version'] ?? null)
    && 'host' === ($docOut['type'] ?? null)
    && is_array($docOut['rows'] ?? null) && count($docOut['rows']) > 0
);
$t->check(
    'the host export carries the primary mac column',
    isset($docOut['rows'][0]) && array_key_exists('primac', $docOut['rows'][0])
);
list($code, $body) = $run('pxemenuoptions');
$ipxeDoc = json_decode($body, true);
$t->check(
    'the iPXE export is typed "ipxe", the page node',
    200 === $code && 'ipxe' === ($ipxeDoc['type'] ?? null)
);

// No search is read, and the page is the unlimited one the Export page asks
// for (length -1, which FOGManagerController turns into its own
// MAX_ROWS cap): the same statements run whatever the request carries. The
// first run loads settings, so it is not compared.
$saveGet = $_GET;
$run('image');
list(, , $plain) = $run('image');
$_GET = [
    'search' => ['value' => 'zz-needle-zz'],
    'columns' => [
        [
            'data' => 'name',
            'searchable' => 'true',
            'search' => ['value' => 'zz-needle-zz']
        ]
    ],
    'length' => '5',
    'start' => '9'
];
list(, , $searched) = $run('image');
$_GET = $saveGet;
$joined = implode("\n", $searched);
$t->check(
    'a search in the request never reaches the export query',
    count($plain) > 0 && $plain === $searched
    && false === strpos($joined, 'zz-needle-zz')
);
$rowQueries = array_values(
    preg_grep('/FROM\s+`images`\s/', array_filter($plain, function ($sql) {
        return !preg_match('/^\s*SELECT\s+COUNT/i', $sql);
    }))
);
$t->check(
    'the export row query asks for every row from the start, not a requested page',
    1 === count($rowQueries)
    && (bool)preg_match('/LIMIT 0, 10000\s*$/', $rowQueries[0])
);

// Secrets: the keys Route strips from every API payload are not in the
// document of any eligible class.
$bad = [];
$sawSecret = false;
foreach ($eligible as $class => $node) {
    $page = Route::importExportPage($class, 'export');
    $childClass = new \ReflectionProperty('FOG\\Base\\FOGPage', 'childClass');
    $childClass->setAccessible(true);
    // Through call_user_func(): PHPStan reads the map as empty, and it is
    // not, once the sensitive-field hook has run.
    $secrets = call_user_func(
        [Route::class, 'unfilterableFields'],
        $childClass->getValue($page)
    );
    $sawSecret = $sawSecret || count($secrets) > 0;
    list($code, $body) = $run($class);
    $rows = json_decode($body, true)['rows'] ?? [];
    $keys = isset($rows[0]) ? array_keys($rows[0]) : [];
    if (200 !== $code || [] === $keys) {
        $bad[] = "$class answered $code with no columns";
        continue;
    }
    foreach (array_intersect($keys, $secrets) as $leak) {
        $bad[] = "$class exports $leak";
    }
}
$t->check(
    'no export carries a secret column' . ($bad ? ' (' . implode('; ', $bad) . ')' : ''),
    [] === $bad && $sawSecret
);
list($code, $body) = $run('user');
$userKeys = array_keys((json_decode($body, true)['rows'][0] ?? []));
$t->check(
    'the user export has no password hash and the page opt-in is not read',
    200 === $code && !in_array('password', $userKeys, true)
);
// The page's opt-in cannot reach the API: posting it changes nothing.
$savePost = $_POST;
$_POST = ['includehashes' => '1'];
list(, $body) = $run('user');
$_POST = $savePost;
$t->check(
    'posting includehashes to the API export still leaves the hash out',
    !in_array('password', array_keys((json_decode($body, true)['rows'][0] ?? [])), true)
);

// --- 8. A request's ?id= names no object ----------------------------------
// The page constructor loads the object in the global $id and redirects when
// it is not valid. The web request fills that global from ?id=. The API must
// build the page with none, and put the request's value back.
$objProp = new \ReflectionProperty('FOG\\Base\\FOGPage', 'obj');
$objProp->setAccessible(true);
$_GET['id'] = '5';
$GLOBALS['id'] = '5';
$page = Route::importExportPage('user', 'export');
$t->check(
    'GET /user/export?id=5 loads no user into the page',
    $page instanceof \FOG\Pages\UserManagement
    && !$objProp->getValue($page)->isValid()
);
$t->check(
    'the request id is put back after the page is built',
    '5' === $GLOBALS['id'] && '5' === $_GET['id']
);
// A junk id would reach objectNotFound(), which redirects and exits.
$_GET['id'] = 'abc';
$GLOBALS['id'] = 'abc';
$page = Route::importExportPage('user', 'export');
$t->check(
    'GET /user/export?id=abc builds the page with no redirect and no exit',
    $page instanceof \FOG\Pages\UserManagement
    && 'abc' === $GLOBALS['id']
);
unset($_GET['id'], $GLOBALS['id']);

// --- 9. The export honors the caller's site scope -------------------------
// The rule GET /host/list applies, through Route::siteScopedRows(). Rows 1-3
// come from the fake; the scenario below puts hosts 2 and 3 in the caller's
// site.
$siteScenario = function (array $tables, array $perms) use ($db) {
    $db->responder = function ($sql, $params) use ($tables) {
        $uid = (int)($params['uid'] ?? 0);
        if (false !== strpos($sql, 'IS NOT NULL AND `s`.`siteID` IN (')) {
            return ['cnt' => 0];
        }
        if (false !== strpos($sql, 'FROM `sites`')) {
            return ['cnt' => 2];
        }
        if (false !== strpos($sql, 'FROM `siteUserMembers` WHERE')) {
            $out = [];
            foreach ((array)($tables['userSites'][$uid] ?? []) as $s) {
                $out[] = ['siteID' => $s];
            }
            return $out;
        }
        if (isset($tables['members']) && false !== stripos($sql, 'Members')) {
            $out = [];
            foreach ((array)$tables['members'] as $oid) {
                $out[] = ['oid' => $oid];
            }
            return $out;
        }
        return null;
    };
    FogTestHarness::setStatic('Authorization', '_permCache', $perms);
    \FOG\Auth\SiteScope::forgetCaches();
};
$names = function ($body) {
    $rows = json_decode($body, true)['rows'] ?? [];
    return array_map(function ($r) {
        return $r['name'] ?? '';
    }, $rows);
};
$run('host');
$siteScenario(
    ['userSites' => [1 => [5]], 'members' => [2, 3]],
    [1 => ['host.view']]
);
list($code, $body, $log) = $run('host');
$t->check(
    'a site-scoped caller exports only the hosts in the site',
    200 === $code && ['hostName-2', 'hostName-3'] === $names($body)
);
// The boundary must be in the row query itself, as on GET /host/list. A
// filter applied after the query lets the 10,000-row cap fall on
// out-of-scope rows and drop in-scope ones. The fake answers rows 1-3
// whatever the SQL says, so only the logged SQL can show this.
$rowQuery = array_values(array_filter($log, function ($sql) {
    return false !== stripos($sql, 'FROM `hosts`')
        && false !== stripos($sql, 'LIMIT');
}));
$t->check(
    'the site boundary is in the export row query, before the row cap',
    count($rowQuery) > 0
    && false !== strpos($rowQuery[0], '`hosts`.`hostID` IN (')
);
$siteScenario(
    ['userSites' => [1 => []], 'members' => []],
    [1 => ['host.view']]
);
list($code, $body) = $run('host');
$t->check(
    'a caller with no site exports no host',
    200 === $code && [] === ($names($body))
);
$siteScenario(['userSites' => [1 => []]], [1 => ['*']]);
list($code, $body) = $run('host');
$t->check(
    'an unrestricted caller exports every host',
    200 === $code && 3 === count($names($body))
);
$db->responder = null;
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
\FOG\Auth\SiteScope::forgetCaches();
// The page's own export is scoped too (#2282); its behavior is pinned in
// tests/export-page-site-scope.test.php.

// --- 10. A cut-short export says so ---------------------------------------
$db->pdo->countValue = 10001;
list($code, $body) = $run('host');
$cut = json_decode($body, true);
$t->check(
    'an export past the row cap carries "truncated": true',
    200 === $code && true === ($cut['truncated'] ?? null)
);
$db->pdo->countValue = 3;
list($code, $body) = $run('host');
$t->check(
    'a whole export carries no "truncated" key',
    200 === $code && !array_key_exists('truncated', json_decode($body, true))
);
$t->check(
    'a cut-short export answers X-FOG-Truncated: 1 and a whole one answers none',
    ['X-FOG-Truncated: 1'] === Route::exportHeaders(true)
    && [] === Route::exportHeaders(false)
    && false !== strpos(
        fogRouteSource(),
        'foreach (self::exportHeaders($export[\'truncated\']) as $line)'
    )
);
// The importer ignores the key: the same answer with and without it.
list($c1, $b1) = Route::importRequest('host', '{"truncated":true,"rows":[]}', 'application/json');
list($c2, $b2) = Route::importRequest('host', '{"rows":[]}', 'application/json');
$t->check(
    'import ignores the "truncated" key',
    400 === $c1 && $c1 === $c2 && $b1 === $b2
);

// --- 11. An empty form upload says how to send the file ------------------
list($code, $body) = Route::importRequest('host', '', 'multipart/form-data; boundary=x');
$t->check(
    'an empty body from a form upload says to send the file as the body',
    400 === $code && false !== strpos((string)($body['error'] ?? ''), '--data-binary')
);
list($code, $body) = Route::importRequest('host', '', 'text/csv');
$t->check(
    'an empty CSV body does not mention a form upload',
    false === strpos((string)($body['error'] ?? ''), '--data-binary')
);

$GLOBALS['apiImportExportFinished'] = true;
$t->finish();
