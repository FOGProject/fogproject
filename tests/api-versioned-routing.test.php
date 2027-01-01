<?php
/**
 * The /api/v1 prefix routes through the real Route constructor and cannot be
 * used to get around a gate (ADR 0050 section 1).
 *
 * Route::__construct() computes one logical path (the webroot plus what
 * follows api/v1) and every path test reads it. Each case runs the real
 * constructor in a php-cgi child (tests/lib/api-route-cgi.php).
 *
 * WHAT IS PINNED:
 *
 *  - SECURITY: /fog/api/v1/system/export needs auth, as /fog/system/export
 *    does. Both contracts and the v1 display document also require auth.
 *  - SECURITY: /fog/api/v1/agent/v1/poll and .../enroll answer 404
 *    route.not_found. They never reach the agent certificate gate (the
 *    gate's 401 has a `reason`), with the API switch on or off.
 *  - /fog/api/v1x/... and /fog/api/v10/... are NOT versioned: no strict mode,
 *    no problem+json.
 *  - A versioned list answers like the unversioned one, and its pagination
 *    links and Link header keep the prefix (Route::pageUrl reads the request).
 *  - A versioned path with the API switch off is redirected, as the
 *    unversioned one is.
 *
 * Usage: php tests/api-versioned-routing.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/api-route-cgi.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the versioned routing cases did not run');
    $t->skip("no php-cgi binary");
}

$run = function ($method, $uri, $body = '', $authed = false, array $env = []) {
    return apiRouteRun(__FILE__, $method, $uri, $body, $authed, $env);
};
$code = function ($r) {
    $j = json_decode($r['body'], true);

    return is_array($j) ? (string)($j['code'] ?? '') : '';
};

// The auth gate: the prefix must not make a protected route look public.
$plain = $run('GET', '/fog/system/export');
$v1 = $run('GET', '/fog/api/v1/system/export');
$t->check('unversioned system/export needs auth (401)', 401 === $plain['status']);
$t->check('v1 system/export needs auth (401)', 401 === $v1['status']);
$t->check('v1 system/export 401 is a problem document', 'auth.unauthenticated' === $code($v1));
$t->check('v1 system/export 401 is application/problem+json', 0 === strpos($v1['type'], 'application/problem+json'));
$t->check('v1 system/export is not served to a bearer-less caller', false === strpos($v1['body'], '"rows"'));

// A route that is public stays public under the prefix.
$status = $run('GET', '/fog/api/v1/system/status');
$t->check('v1 system/status needs no auth (200)', 200 === $status['status']);

// The OpenAPI document needs a login under either spelling: it names the
// server's installed plugins, its build and its address. A signed-in
// caller reads it.
foreach ([
    '/fog/system/openapi' => ['3.0.3', '/fog', false],
    '/fog/swagger.json' => ['3.0.3', '/fog', false],
    '/fog/api/v1/system/openapi' => ['3.1.0', '/fog/api/v1', true],
    '/fog/api/v1/swagger.json' => ['3.1.0', '/fog/api/v1', true],
    '/fog/api/v1/system/openapi/ui' => ['3.0.3', '/fog/api/v1', false],
] as $path => [$format, $base, $webhooks]) {
    $anon = $run('GET', $path);
    $t->check("$path without a login is 401", 401 === $anon['status']);
    $t->check("$path without a login carries no document", false === strpos($anon['body'], '"openapi"'));
    $authed = $run('GET', $path, '', true);
    $t->check("$path with tokens is 200", 200 === $authed['status']);
    $doc = json_decode($authed['body'], true);
    $t->check("$path serves OpenAPI $format", $format === ($doc['openapi'] ?? null));
    $servers = $doc['servers'] ?? [];
    // The CGI test SAPI does not populate filter_input(INPUT_SERVER).
    $t->check("$path points Try it out at the correct base", 1 === count($servers)
        && $base === substr((string)($servers[0]['url'] ?? ''), -strlen($base)));
    $t->check("$path has the expected webhook definitions", $webhooks === isset($doc['webhooks']));
}
$displayUnversioned = $run('GET', '/fog/system/openapi/ui', '', true);
$t->check('the display route is exclusive to v1', 404 === $displayUnversioned['status']);

// The agent channel does not nest.
$agent = $run('GET', '/fog/api/v1/agent/v1/poll');
$t->check('v1 agent/v1/poll is 404', 404 === $agent['status']);
$t->check('v1 agent/v1/poll is route.not_found', 'route.not_found' === $code($agent));
$t->check('v1 agent/v1/poll never reached the agent certificate gate', false === strpos($agent['body'], 'reason'));
$gate = $run('GET', '/fog/agent/v1/poll');
$t->check('the unversioned agent poll still meets the certificate gate (401 with a reason)', 401 === $gate['status'] && false !== strpos($gate['body'], 'no_client_certificate'));
$enroll = $run('POST', '/fog/api/v1/agent/v1/enroll', '{}');
$t->check('v1 agent/v1/enroll is 404, the public enroll exception is not reachable', 404 === $enroll['status'] && 'route.not_found' === $code($enroll));
$off = $run('POST', '/fog/api/v1/agent/v1/enroll', '{}', false, ['SNAP_API_ENABLED' => '0']);
$t->check('v1 agent/v1/enroll with the API off is still 404', 404 === $off['status'] && 'route.not_found' === $code($off));

$agentList = $run('GET', '/fog/api/v1/agent/enrollments?state=denied');
$t->check('v1 enrollment administration needs API authentication', 401 === $agentList['status']
    && 'auth.unauthenticated' === $code($agentList));
$allow = $run('POST', '/fog/api/v1/agent/enrollment/42/allow-again', '{"decisionVersion":"42:"}');
$t->check('v1 Allow Again needs API authentication', 401 === $allow['status']
    && 'auth.unauthenticated' === $code($allow));
$agentTokens = $run('GET', '/fog/api/v1/agent/tokens');
$t->check('v1 does not expose the unversioned Agent token routes', 404 === $agentTokens['status']
    && 'route.not_found' === $code($agentTokens));

// Look-alike prefixes are not versioned.
foreach (['/fog/api/v1x/os', '/fog/api/v10/os', '/fog/api/v1os'] as $uri) {
    $r = $run('GET', $uri, '', true);
    $t->check("$uri is not versioned: 404 (got {$r['status']})", 404 === $r['status']);
    $t->check("$uri is not strict: application/json, not problem+json", 0 === strpos($r['type'], 'application/json'));
}
$bare = $run('GET', '/fog/api/v1', '', true);
$t->check('/fog/api/v1 alone is versioned (problem+json 404)', 404 === $bare['status'] && 0 === strpos($bare['type'], 'application/problem+json'));

// Dispatch: the remainder reaches the route table.
$list = $run('GET', '/fog/os', '', true);
$vlist = $run('GET', '/fog/api/v1/os', '', true);
$t->check('v1 list answers 200', 200 === $vlist['status']);
// The v1 list has the v1 shape (ADR 0050 section 9): the same rows, and an
// envelope of data, page and links. The rows are pinned in api-v1-golden.
$plainRows = json_decode($list['body'], true)['data'] ?? [];
$v1Body = json_decode($vlist['body'], true);
$t->check('v1 list body is data, page, links', is_array($v1Body) && ['data', 'page', 'links'] === array_keys($v1Body));
$t->check('v1 list has the unversioned rows', is_array($v1Body) && count($plainRows) === count($v1Body['data'] ?? []) && array_column($plainRows, 'name') === array_column($v1Body['data'] ?? [], 'name'));
$t->check('v1 is strict: a missing object is a problem+json 404', 0 === strpos($run('GET', '/fog/api/v1/os/99999', '', true)['type'], 'application/problem+json'));

// Pagination links keep the prefix the request arrived on.
$page = $run('GET', '/fog/api/v1/os?start=0&length=2', '', true);
$j = json_decode($page['body'], true);
$t->check('a v1 page has links.next', is_array($j) && !empty($j['links']['next']));
$t->check('links.next keeps /api/v1', is_array($j) && 0 === strpos((string)$j['links']['next'], '/fog/api/v1/os?'));
$t->check('the Link header keeps /api/v1', false !== strpos((string)($page['headers']['link'] ?? ''), '</fog/api/v1/os?'));
$plainPage = json_decode($run('GET', '/fog/os?start=0&length=2', '', true)['body'], true);
$t->check('an unversioned page keeps no prefix', is_array($plainPage) && 0 === strpos((string)$plainPage['nextUrl'], '/fog/os?'));

// The gate and the dispatch read ONE logical path. A request URI that does not
// start with the webroot is not versioned, so the prefix cannot be stripped by
// the dispatch alone (a wrong webroot used to skip the agent 404 and the
// certificate gate, then dispatch the agent route with no bound host).
$wrongRoot = $run('POST', '/FOG/api/v1/agent/v1/poll', '{}', true);
$t->check(
    "wrong-case webroot agent poll never dispatches the agent route (got {$wrongRoot['status']})",
    404 === $wrongRoot['status'] && 'route.not_found' === $code($wrongRoot)
);
$t->check('wrong-case webroot agent poll logs no TypeError', false === strpos($wrongRoot['log'], 'TypeError'));
$offRoot = $run('GET', '/xyz/api/v1/system/export', '', true);
$t->check(
    "a path outside the webroot is not versioned and not found (got {$offRoot['status']})",
    404 === $offRoot['status'] && 'route.not_found' === $code($offRoot)
);
// An unversioned path outside the webroot is not found either. The old blind
// length strip dispatched /abc/agent/v1/poll as /agent/v1/poll after the
// gate had seen no agent route, so the certificate gate never ran.
$offRootPlain = $run('GET', '/xyz/system/info', '', true);
$inRootPlain = $run('GET', '/fog/system/info', '', true);
$t->check('an unversioned path inside the webroot still answers 200', 200 === $inRootPlain['status']);
$t->check(
    "an unversioned path outside the webroot is not found (got {$offRootPlain['status']})",
    404 === $offRootPlain['status'] && 'route.not_found' === $code($offRootPlain)
);
$offRootAgent = $run('POST', '/abc/agent/v1/poll', '{}', true);
$t->check(
    "an agent path outside the webroot never dispatches the agent route (got {$offRootAgent['status']})",
    404 === $offRootAgent['status'] && 'route.not_found' === $code($offRootAgent)
    && false === strpos($offRootAgent['log'], 'TypeError')
);
// The empty-base install (webroot '/'): every path is inside the webroot, so
// the gate still sees the agent route, and the v1 agent path is still 404.
$rootWeb = ['SNAP_WEBROOT' => '/'];
$rootAgent = $run('POST', '/agent/v1/poll', '{}', true, $rootWeb);
$t->check(
    "webroot '/': an agent poll meets the certificate gate (got {$rootAgent['status']})",
    401 === $rootAgent['status'] && false === strpos($rootAgent['log'], 'TypeError')
);
$rootV1Agent = $run('POST', '/api/v1/agent/v1/poll', '{}', true, $rootWeb);
$t->check(
    "webroot '/': a v1 agent path is not found (got {$rootV1Agent['status']})",
    404 === $rootV1Agent['status'] && 'route.not_found' === $code($rootV1Agent)
);
$rootInfo = $run('GET', '/api/v1/system/info', '', true, $rootWeb);
$t->check("webroot '/': a v1 route still dispatches (got {$rootInfo['status']})", 200 === $rootInfo['status']);

// The API switch governs the versioned path like the unversioned one.
$disabled = $run('GET', '/fog/api/v1/os', '', true, ['SNAP_API_ENABLED' => '0']);
$t->check('v1 with the API off is redirected (308)', 308 === $disabled['status']);

$t->finish();
