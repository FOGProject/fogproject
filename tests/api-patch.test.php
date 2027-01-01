<?php
/**
 * PATCH on /{class}/{id} (ADR 0050 section 9, phase 4).
 *
 * PATCH is the same route as PUT: one handler (Route::edit()), one route name
 * (`update`), so one permission, one token scope, one If-Match rule and one
 * impersonation refusal. A PUT here is already a partial update, which RFC
 * 9110 does not allow, so PATCH is the verb that says what it does.
 *
 * WHAT IS PINNED:
 *
 *  - The route table: PATCH /{class}/{id}, /update and /edit reach edit() with
 *    the route name PUT has, and that name resolves to the edit permission.
 *    PATCH is not added to the collection, /join, /create or /task.
 *  - Through the real Route in a php-cgi child, on both prefixes and all
 *    three spellings: PATCH answers what PUT answers and writes what PUT
 *    writes. The v1 body is shaped as a v1 read.
 *  - A user without the edit permission is refused on PATCH exactly as on PUT,
 *    and nothing is written. A user with it passes.
 *  - A verb the path does not route answers 405 with an Allow header that
 *    lists PATCH beside PUT.
 *  - The OpenAPI document has a patch operation wherever it has a put
 *    operation, with the same responses, and says PUT is a known deviation.
 *
 * The If-Match 412 on PATCH is in tests/api-etag.test.php (it needs a real
 * database). The read-and-delete-only 405 is in
 * tests/api-class-policy-versioned.test.php. The impersonation refusal is in
 * tests/impersonation-read-only-gate.test.php.
 *
 * Usage: php tests/api-patch.test.php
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

require_once __DIR__ . '/lib/api-v1-rig.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

// ------------------------------------------------------------ route table

FogTestHarness::boot('api-patch-table');
FogTestHarness::fakeDb();
$define = new \ReflectionMethod('FOG\Router\Route', 'defineRoutes');
$define->setAccessible(true);
$router = \FOG\Router\Route::newDispatcher(
    function (\FastRoute\RouteCollector $r) use ($define) {
        $define->invoke(null, $r);
    }
);
foreach (['host', 'image', 'group', 'snapin', 'task'] as $class) {
    foreach (['', '/update', '/edit'] as $suffix) {
        $uri = "/$class/5$suffix";
        $put = $router->dispatch('PUT', $uri);
        $patch = $router->dispatch('PATCH', $uri);
        $t->check("PATCH $uri is routed", \FastRoute\Dispatcher::FOUND === $patch[0]);
        $t->check(
            "PATCH $uri reaches edit()",
            \FastRoute\Dispatcher::FOUND === $patch[0]
            && ['FOG\Router\Route', 'edit'] === $patch[1]['target']
        );
        $t->check(
            "PATCH $uri has the route name PUT has",
            \FastRoute\Dispatcher::FOUND === $patch[0]
            && \FastRoute\Dispatcher::FOUND === $put[0]
            && 'update' === $patch[1]['name']
            && $put[1]['name'] === $patch[1]['name']
            && $put[2] === $patch[2]
        );
    }
}
$t->check(
    'the route name PATCH shares resolves to the edit permission',
    'image.edit' === \FOG\Auth\Authorization::resolveApiPermission('update', 'image')
);
foreach (['/host', '/host/join', '/host/create', '/host/import', '/host/5/task', '/host/5/cancel', '/host/5/delete', '/system/status'] as $uri) {
    $t->check(
        "PATCH $uri is not routed",
        \FastRoute\Dispatcher::FOUND !== $router->dispatch('PATCH', $uri)[0]
    );
}
$t->check(
    'PUT /group/join is still routed (PATCH was not added to it)',
    \FastRoute\Dispatcher::FOUND === $router->dispatch('PUT', '/group/join')[0]
);
// The default verbs of an Allow built from the router name PATCH.
$prop = new \ReflectionProperty('FOG\Router\Route', 'router');
$prop->setAccessible(true);
$prop->setValue(null, $router);
$allow = array_map('trim', explode(',', \FOG\Router\Route::refusedWriteAllow('/host/5')));
$t->check(
    'the default Allow of /host/5 lists PUT and PATCH (got [' . implode(', ', $allow) . '])',
    in_array('PUT', $allow, true) && in_array('PATCH', $allow, true)
);
$allow = array_map('trim', explode(',', \FOG\Router\Route::refusedWriteAllow('/host')));
$t->check('the default Allow of /host lists neither (got [' . implode(', ', $allow) . '])', !in_array('PUT', $allow, true) && !in_array('PATCH', $allow, true));

// ------------------------------------------------------- through the router

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the PATCH cases did not run');
    $t->skip("no php-cgi binary");
}

$env = ['SNAP_V1_CLASS' => 'image', 'SNAP_V1_WRITES' => '1'];
$run = function ($method, $uri, $body = '', array $more = []) use ($env) {
    return apiRouteRun(__FILE__, $method, $uri, '' === $body ? '' : json_encode($body), true, $more + $env);
};
$imageWrite = function ($r) {
    preg_match_all('/WRITE (\{.*\})/', $r['log'], $m);
    foreach ($m[1] as $w) {
        if (false !== strpos($w, 'imageLastDeploy') || false !== strpos($w, 'imageEnabled')) {
            return (array)json_decode($w, true);
        }
    }

    return null;
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};

$change = ['isEnabled' => false];
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    foreach (['', '/update', '/edit'] as $suffix) {
        $uri = $prefix . 'image/1' . $suffix;
        $put = $run('PUT', $uri, $change);
        $patch = $run('PATCH', $uri, $change);
        $t->check("PATCH $uri is 200 (got {$patch['status']})", 200 === $patch['status']);
        $t->check("PATCH $uri answers the status PUT answers", $put['status'] === $patch['status']);
        $t->check("PATCH $uri answers the body PUT answers", $put['body'] === $patch['body']);
        $t->check(
            "PATCH $uri writes what PUT writes, and writes something",
            null !== $imageWrite($patch) && $imageWrite($put) === $imageWrite($patch)
        );
        $t->check("PATCH $uri sends no Location", !isset($patch['headers']['location']));
    }
}
$b = json_decode($run('PATCH', '/fog/api/v1/image/1', $change)['body'], true);
$t->check('v1 PATCH body is shaped as a v1 read', is_array($b) && '2026-11-01T09:15:30Z' === ($b['createdTime'] ?? ''));
$b = json_decode($run('PATCH', '/fog/image/1', $change)['body'], true);
$t->check('unversioned PATCH body is not reshaped', is_array($b) && '2026-11-01 09:15:30' === ($b['createdTime'] ?? ''));

// Permission: one enforcement point, because the route name is the same.
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    foreach (['PUT', 'PATCH'] as $verb) {
        $r = $run($verb, $prefix . 'image/1', $change, ['SNAP_PERMS' => 'image.view']);
        $t->check("$verb {$prefix}image/1 without image.edit is 403 (got {$r['status']})", 403 === $r['status']);
        $t->check("$verb {$prefix}image/1 without image.edit is auth.forbidden", 'auth.forbidden' === $code($r));
        $t->check("$verb {$prefix}image/1 without image.edit writes nothing", null === $imageWrite($r));
        $r = $run($verb, $prefix . 'image/1', $change, ['SNAP_PERMS' => 'image.edit']);
        $t->check("$verb {$prefix}image/1 with image.edit is 200 (got {$r['status']})", 200 === $r['status']);
    }
    // Another class's edit permission does not help.
    $r = $run('PATCH', $prefix . 'image/1', $change, ['SNAP_PERMS' => 'host.edit,image.view']);
    $t->check("PATCH {$prefix}image/1 with only host.edit is 403 (got {$r['status']})", 403 === $r['status']);
}

// Allow lists PATCH where PUT is allowed.
foreach (['/fog/', '/fog/api/v1/'] as $prefix) {
    $r = $run('POST', $prefix . 'image/1');
    $t->check("POST {$prefix}image/1 is 405 (got {$r['status']})", 405 === $r['status']);
    $t->check(
        "POST {$prefix}image/1 Allow lists PUT and PATCH (got [" . ($r['headers']['allow'] ?? '-') . '])',
        'GET, DELETE, PUT, PATCH' === ($r['headers']['allow'] ?? null)
    );
    $r = $run('PATCH', $prefix . 'image');
    $t->check("PATCH {$prefix}image (the collection) is 405 (got {$r['status']})", 405 === $r['status']);
    $t->check(
        "PATCH {$prefix}image Allow does not list PATCH or PUT (got [" . ($r['headers']['allow'] ?? '-') . '])',
        false === strpos((string)($r['headers']['allow'] ?? ''), 'PATCH')
        && false === strpos((string)($r['headers']['allow'] ?? ''), 'PUT')
    );
}

// ------------------------------------------------------------- OpenAPI

foreach ([false, true] as $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $doc = \FOG\Router\OpenAPI::document($v1);
    $withPut = 0;
    $bad = [];
    foreach ($doc['paths'] as $path => $ops) {
        if (!isset($ops['put']) || !isset($ops['parameters']) || 1 !== preg_match('#^/[a-z]+/\{id\}$#', $path)) {
            continue;
        }
        ++$withPut;
        $patch = $ops['patch'] ?? null;
        if (!is_array($patch)) {
            $bad[] = "$path has no patch";
            continue;
        }
        if ($patch['responses'] !== $ops['put']['responses']
            || ($patch['requestBody'] ?? null) !== ($ops['put']['requestBody'] ?? null)
            || ($patch['parameters'] ?? null) !== ($ops['put']['parameters'] ?? null)
            || ($patch['x-fog-permission'] ?? null) !== ($ops['put']['x-fog-permission'] ?? null)
        ) {
            $bad[] = "$path patch differs from put";
        }
        if ($patch['operationId'] === $ops['put']['operationId'] || 1 !== preg_match('/_Patch$/', $patch['operationId'])) {
            $bad[] = "$path patch operationId " . $patch['operationId'];
        }
        if (false === strpos($patch['description'], 'known deviation from RFC 9110')
            || false === strpos($ops['put']['description'], 'known deviation from RFC 9110')
        ) {
            $bad[] = "$path lacks the deviation sentence";
        }
    }
    $t->check("$label document: put exists on many /{class}/{id} paths ($withPut)", $withPut > 20);
    $t->check("$label document: every put has an identical patch (" . implode('; ', array_slice($bad, 0, 3)) . ')', [] === $bad);
    foreach ($doc['paths'] as $path => $ops) {
        // The exemptions: the updates of a generation (S5) and of a storage pool (#4095), and the name of an image store (#4248), are their own PATCH operations, not a PUT alias.
        if (in_array($path, ['/image/{id}/generations/{gen}', '/storagenode/{id}/pools/{poolID}', '/imagestore/{id}'], true)) {
            continue;
        }
        if (isset($ops['patch']) && !isset($ops['put'])) {
            $bad[] = "$path has patch and no put";
        }
    }
    $t->check("$label document: no patch without a put", [] === $bad);
}

$t->finish();
