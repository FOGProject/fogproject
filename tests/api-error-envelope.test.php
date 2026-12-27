<?php
/**
 * Every REST error is a problem document that keeps the legacy keys
 * (ADR 0049).
 *
 * Route::sendResponse() is the one choke point. It ends the request, so each
 * case runs in a php-cgi child (tests/lib/problem-cgi.php) and the parent
 * reads the real status line, Content-Type and body. The cases drive the real
 * callers -- _testToken(), _testBearer(), Authorization::requireApiPermission(),
 * Route::indiv(), Authorization::requireApiObjectScope(), Route::create(),
 * CSRF::requireForStateChanging() -- and stub only the database.
 *
 * WHAT IS PINNED:
 *
 *  - 401 with no credential and with a bad token: a body, `code` auth.*,
 *    and the legacy `error` key.
 *  - 403 permission denial: auth.forbidden. Site scope: auth.out_of_scope,
 *    and on the versioned prefix (strict) a 404 whose body equals a real
 *    miss, member for member, except `instance`.
 *  - 404 for a missing object names `<class>.not_found`.
 *  - A required field is 400 with errors[] unversioned and 422 strict.
 *  - Content-Type: application/json by default, application/problem+json
 *    when the request asks for it, and always in strict mode.
 *  - The legacy keys (`conflicts`, `valid`) survive as extension members.
 *  - The CSRF refusal on an API request is JSON, not text/html.
 *
 * Usage: php tests/api-error-envelope.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\CSRF;
use FOG\Base\FOGCore;
use FOG\Router\Problem;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/read-scope.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/route-source.php';

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--case=')) {
        $childCase = substr($arg, 7);
    }
}
if (null === $childCase && isset($_GET['case'])) {
    $childCase = (string)$_GET['case'];
}
if (null !== $childCase) {
    runChild($childCase);
    exit(0);
}

/**
 * One case, in its own process. The real emitter ends it.
 *
 * @param string $case The case name.
 *
 * @return void
 */
function runChild($case)
{
    FogTestHarness::boot('problem-child');
    // php-cgi answers NULL to filter_input(INPUT_SERVER); see the shim.
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    Problem::setStrict('1' === getenv('PROBE_STRICT'));
    FogTestHarness::setStatic('Route', 'apiRequest', true);
    // The class the dispatcher bound, as Problem::entity() reads it.
    Route::$matches = ['params' => ['class' => 'os', 'id' => 99]];
    // A fixed route (/image/{id}/integrity) has no :class segment.
    if (0 === strpos($case, 'fixed-')) {
        Route::$matches = ['params' => ['id' => 99]];
    }

    // The row an edit loads, built from $databaseFields so a schema change
    // cannot leave this describing a table that no longer exists.
    $row = [];
    $vars = FOGCore::getClass('OS', '', true);
    foreach ($vars['databaseFields'] as $column) {
        $row[$column] = '';
    }
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $db->responder = function ($sql, $params) {
        return null;
    };

    $admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
    $plain = (new \FOG\Items\User())->set('id', 2)->set('name', 'plain');
    $isAdmin = !in_array($case, ['forbidden', 'scope', 'fixed-scope'], true);
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $isAdmin ? $admin : $plain);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => []]);

    switch ($case) {
        case 'auth-none':
        case 'auth-badtoken':
            FogTestHarness::setStatic('RouteAuth', '_token', 'the-server-token');
            FogTestHarness::callStatic('RouteAuth', '_testToken');
            break;
        case 'auth-bearer':
            FogTestHarness::callStatic('RouteAuth', '_testBearer');
            break;
        case 'forbidden':
            Authorization::requireApiPermission('host.list', 'host', 0, 'probe');
            break;
        case 'notfound':
            Route::indiv('os', 99);
            break;
        case 'fixed-miss':
            Route::imageIntegrity(99);
            break;
        case 'scope':
        case 'fixed-scope':
            // A listener may deny past core, which is the shortest way to put
            // an object outside this user's scope without a sites fixture.
            $known = new \ReflectionProperty(FOG\Base\HookManager::class, 'knownEvents');
            if (PHP_VERSION_ID < 80100) {
                $known->setAccessible(true);
            }
            $known->setValue(null, ['OBJECT_SCOPE_CHECK' => true]);
            FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
                'OBJECT_SCOPE_CHECK',
                static function (array $args) {
                    $args['allowed'] = false;
                }
            );
            if ('fixed-scope' === $case) {
                Route::imageIntegrity(99);
            }
            Authorization::requireApiObjectScope('os', 5);
            break;
        case 'required':
            Route::create('os');
            break;
        case 'csrf':
            CSRF::requireForStateChanging();
            break;
        case 'conflict':
            Route::sendResponse(
                409,
                json_encode(['error' => 'Already running', 'conflicts' => [['id' => 7]]])
            );
            break;
        case 'filter':
            fogAnswer(static function () {
                return FogTestHarness::callStatic('RouteQuery', '_assertFilterKeys', [['bogus' => 1], 'os']);
            });
            break;
        case 'uncoded':
            Route::sendResponse(406, json_encode(['error' => 'Refused for a reason']));
            break;
        case 'idempotent':
            Route::sendResponse(
                400,
                json_encode(['type' => 'x', 'title' => 't', 'status' => 400, 'code' => 'request.unknown_filter'])
            );
            break;
        case 'passthroughUnregistered':
            // A pass-through code meets the registry like any other.
            Route::sendResponse(
                400,
                json_encode(['type' => 'x', 'title' => 't', 'status' => 400, 'code' => 'made.up'])
            );
            break;
        case 'passthroughLower':
            // A body claiming a lower status inside a 500 must not lower it.
            Route::sendResponse(
                500,
                json_encode(
                    [
                        'type' => 'x', 'title' => 't', 'status' => 404,
                        'detail' => 'SQLSTATE[42S22] SELECT * FROM hosts',
                        'instance' => 'urn:x:/var/www/fog/x.php', 'code' => 'host.not_found'
                    ]
                )
            );
            break;
        case 'title500':
            // classImport's 500 sends its own title.
            Route::sendResponse(
                500,
                json_encode(['error' => 'cause', 'title' => 'Import Failed'])
            );
            break;
        case 'passthrough500':
            // Already a problem document, and a 500 with call-site extras.
            Route::sendResponse(
                500,
                json_encode(
                    [
                        'type' => 'x', 'title' => 't', 'status' => 500, 'detail' => 'SELECT secret',
                        'code' => 'server.internal', 'errors' => [['field' => 'f']],
                        'error' => 'SELECT secret', 'node' => '10.0.0.5'
                    ]
                )
            );
            break;
        case 'passthrough406':
            Route::sendResponse(
                406,
                json_encode(['type' => 'x', 'title' => 't', 'status' => 406, 'code' => 'request.refused', 'detail' => 'no'])
            );
            break;
        case 'busy503':
            // A 503 with a code registered as a 503, and call-site text.
            Route::sendResponse(
                503,
                json_encode(
                    [
                        'error' => 'SELECT GET_LOCK failed on 10.0.0.5', 'code' => 'server.busy',
                        'node' => '10.0.0.5', 'errors' => [['field' => 'f']]
                    ]
                )
            );
            break;
        case 'unavailable503':
            Route::sendResponse(
                503,
                json_encode(['error' => 'SQLSTATE[HY000] apiIdempotencyKeys', 'code' => 'server.unavailable'])
            );
            break;
        case 'bare503':
            // No code at all: the default for a 503 is server.unavailable.
            Route::sendResponse(503, json_encode(['error' => 'SQLSTATE[HY000] secret text']));
            break;
        case 'wrongcode503':
            // A code registered for a 4xx inside a 503 is not trusted.
            Route::sendResponse(503, json_encode(['error' => 'cause', 'code' => 'host.not_found']));
            break;
        case 'busy500':
            // server.busy is registered as a 503. In a 500 it keeps the
            // generic sentence: only a 503 gets its code's title.
            Route::sendResponse(500, json_encode(['error' => 'cause', 'code' => 'server.busy']));
            break;
        case 'extras500':
            Route::sendResponse(
                500,
                json_encode(
                    [
                        'error' => 'cause', 'errors' => [['field' => 'f']],
                        'valid' => ['a'], 'node' => '10.0.0.5'
                    ]
                )
            );
            break;
    }
    echo "RETURNED\n";
}

$script = __FILE__;
$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the envelope cases did not run');
    $t->skip("no php-cgi binary");
}

$bodies = [];

/**
 * Runs a case and records its body for the no-leak sweep.
 *
 * @param string $case   The case.
 * @param array  $env    More environment.
 * @param string $body   The request body.
 *
 * @return array The child's answer, with `json` decoded.
 */
$run = function ($case, array $env = [], $body = '') use ($script, &$bodies) {
    $r = problemCgi($script, $case, $env, $body);
    $r['json'] = json_decode($r['body'], true);
    $bodies[$case . ' ' . json_encode($env)] = $r['body'];

    return $r;
};

/**
 * The members every problem document carries.
 *
 * @param FogChecks $t     The checker.
 * @param string    $label What the case is.
 * @param array     $r     The child's answer.
 * @param int       $status The status expected.
 * @param string    $code  The `code` expected.
 *
 * @return void
 */
$expect = function ($t, $label, $r, $status, $code) {
    $j = $r['json'];
    $t->check("$label answers $status (got {$r['status']}: {$r['raw']})", $status === $r['status']);
    $t->check("$label body is a problem document", is_array($j)
        && isset($j['type'], $j['title'], $j['status'], $j['instance'], $j['code']));
    $t->check("$label status member equals the HTTP status", is_array($j) && $status === ($j['status'] ?? null));
    $t->check("$label code is $code (got " . json_encode($j['code'] ?? null) . ')', is_array($j) && $code === ($j['code'] ?? null));
    $t->check("$label keeps the legacy error key", is_array($j) && isset($j['error']) && is_string($j['error']) && '' !== $j['error']);
    $t->check("$label error mirrors detail", is_array($j) && ($j['error'] ?? null) === ($j['detail'] ?? false));
    $t->check(
        "$label instance is a request urn",
        is_array($j) && 1 === preg_match('/^urn:fog:request:[0-9a-f]{32}$/', (string)($j['instance'] ?? ''))
    );
    // The anchor is the code, except an entity not-found code, whose docs
    // anchor is the one shared `class.not_found` (ADR 0050 docs, phase 3).
    $anchor = 1 === preg_match('/^[a-z0-9_]+\.not_found$/', $code)
        && 'route.not_found' !== $code ? 'class.not_found' : $code;
    $t->check(
        "$label type ends in the anchor of the code",
        is_array($j) && substr((string)($j['type'] ?? ''), -strlen($anchor) - 1) === '#' . $anchor
    );
};

// 1. 401: nothing presented, a bad token, a bad bearer.
$r = $run('auth-none');
$expect($t, '401 with no credential', $r, 401, 'auth.unauthenticated');
$r = $run('auth-badtoken', ['HTTP_FOG_API_TOKEN' => base64_encode('wrong')]);
$expect($t, '401 with a bad API token', $r, 401, 'auth.token_invalid');
$r = $run('auth-bearer', ['HTTP_AUTHORIZATION' => 'Bearer fog_not_a_real_token']);
$expect($t, '401 with a bad Bearer token', $r, 401, 'auth.token_invalid');
$t->check('a 401 sends no WWW-Authenticate header', !isset($r['headers']['www-authenticate']));

// 2. 403: the role lacks the permission.
$r = $run('forbidden');
$expect($t, '403 permission denial', $r, 403, 'auth.forbidden');

// 3. 404: a missing object.
$notFound = $run('notfound');
$expect($t, '404 missing object', $notFound, 404, 'os.not_found');

// 4. Site scope: 403 unversioned, the body of a miss when strict.
$scope = $run('scope');
$expect($t, 'out-of-scope object, unversioned', $scope, 403, 'auth.out_of_scope');
$scopeStrict = $run('scope', ['PROBE_STRICT' => '1']);
$notFoundStrict = $run('notfound', ['PROBE_STRICT' => '1']);
$expect($t, 'out-of-scope object, strict', $scopeStrict, 404, 'os.not_found');
$a = (array)$scopeStrict['json'];
$b = (array)$notFoundStrict['json'];
unset($a['instance'], $b['instance']);
$t->check(
    'strict out-of-scope body equals a real miss, member for member, except instance',
    [] !== $a && $a === $b
);
$t->check(
    'strict out-of-scope body keeps its members in the same order as a real miss',
    array_keys((array)$scopeStrict['json']) === array_keys((array)$notFoundStrict['json'])
);

// 5. A required field: 400 unversioned, 422 strict, both with errors[].
$body = json_encode(['description' => 'x']);
$post = ['REQUEST_METHOD' => 'POST'];
$r = $run('required', $post, $body);
$expect($t, 'required field, unversioned', $r, 400, 'validation.required');
$field = $r['json']['errors'][0] ?? [];
$t->check(
    'the 400 carries errors[] naming the field',
    'name' === ($field['field'] ?? null) && 'validation.required' === ($field['code'] ?? null)
    && is_string($field['message'] ?? null)
);
$r = $run('required', $post + ['PROBE_STRICT' => '1'], $body);
$expect($t, 'required field, strict', $r, 422, 'validation.required');
$t->check('the 422 carries the same errors[]', ($r['json']['errors'][0] ?? null) === $field);

// 6. An uncoded refusal: 406 today, 422 on the versioned prefix.
$r = $run('uncoded');
$expect($t, 'a refusal thrown with no code, unversioned', $r, 406, 'request.refused');
$r = $run('uncoded', ['PROBE_STRICT' => '1']);
$expect($t, 'a refusal thrown with no code, strict', $r, 422, 'request.refused');

// 7. Content-Type.
$t->check(
    'the default Content-Type is application/json',
    'application/json' === ($notFound['headers']['content-type'] ?? '')
);
$r = $run('notfound', ['HTTP_ACCEPT' => 'application/problem+json, application/json;q=0.5']);
$t->check(
    'Accept: application/problem+json gets application/problem+json',
    'application/problem+json' === ($r['headers']['content-type'] ?? '')
);
$t->check(
    'strict mode always answers application/problem+json',
    'application/problem+json' === ($notFoundStrict['headers']['content-type'] ?? '')
);
$r = $run('notfound', ['HTTP_ACCEPT' => 'text/html']);
$t->check(
    'another Accept keeps application/json',
    'application/json' === ($r['headers']['content-type'] ?? '')
);

// 8. Legacy keys survive as extension members.
$r = $run('conflict');
$expect($t, 'a 409 with extra keys', $r, 409, 'request.conflict');
$t->check(
    '`conflicts` survives on a 409',
    [['id' => 7]] === ($r['json']['conflicts'] ?? null)
);
$r = $run('filter');
$expect($t, 'an unknown filter key', $r, 400, 'request.unknown_filter');
$t->check(
    '`valid` survives on the unknown-filter 400',
    is_array($r['json']['valid'] ?? null) && in_array('name', $r['json']['valid'], true)
);
$keys = array_keys((array)$r['json']);
$t->check(
    'members come in the documented order, then the legacy extras',
    ['type', 'title', 'status', 'detail', 'instance', 'code', 'error', 'valid'] === $keys
);

// 9. A body that is already a problem document passes through.
$r = $run('idempotent');
$t->check(
    'an existing problem document is not wrapped again',
    'request.unknown_filter' === ($r['json']['code'] ?? null) && 'x' === ($r['json']['type'] ?? null)
    && 400 === $r['status']
);
$r = $run('passthroughUnregistered');
$t->check(
    'a pass-through unregistered code falls back to the default',
    'request.invalid' === ($r['json']['code'] ?? null)
);
$r = $run('passthroughLower');
$t->check(
    'a pass-through body cannot lower a 500',
    500 === $r['status'] && 500 === ($r['json']['status'] ?? null)
);
$t->check(
    'a 500 never carries a code registered for a 4xx',
    'server.internal' === ($r['json']['code'] ?? null)
);
$t->check(
    'a pass-through 500 loses its detail, type and instance',
    false === strpos($r['raw'] ?? json_encode($r['json']), 'SQLSTATE')
    && false === strpos(json_encode($r['json']), '/var/www')
    && 0 === strpos((string)($r['json']['instance'] ?? ''), 'urn:fog:request:')
);
$r = $run('title500');
$t->check(
    'a 500 carries the registry title, not the call site title',
    'Import Failed' !== ($r['json']['title'] ?? null) && '' !== (string)($r['json']['title'] ?? '')
);
// ... but it still meets the redaction and the status rules.
$redacted = ['type', 'title', 'status', 'detail', 'instance', 'code', 'error'];
$generic = 'An internal error occurred. Quote the reference in instance to the administrator.';
foreach (['passthrough500', 'extras500'] as $case) {
    $r = $run($case);
    $t->check("$case keeps only the problem members (" . implode(',', array_keys((array)$r['json'])) . ')', $redacted === array_keys((array)$r['json']));
    $t->check("$case carries the generic detail", $generic === ($r['json']['detail'] ?? null));
}
// A 503 whose code is registered as a 503 says that code's registry title, not
// "an internal error occurred": the client is told to retry, not that the
// server is broken. It is still the registry's text, never the call site's.
foreach (
    [
        'busy503' => ['server.busy', 'The server is busy'],
        'unavailable503' => ['server.unavailable', 'Service unavailable'],
        'bare503' => ['server.unavailable', 'Service unavailable'],
        'wrongcode503' => ['server.unavailable', 'Service unavailable'],
    ] as $case => $want
) {
    $r = $run($case);
    $t->check("$case answers 503 with code {$want[0]}", 503 === $r['status'] && $want[0] === ($r['json']['code'] ?? null));
    $t->check("$case detail and error are the title \"{$want[1]}\", not the generic sentence", $want[1] === ($r['json']['detail'] ?? null) && $want[1] === ($r['json']['error'] ?? null));
    $t->check("$case carries no call-site text", false === strpos(json_encode($r['json']), 'SELECT') && false === strpos(json_encode($r['json']), 'SQLSTATE') && false === strpos(json_encode($r['json']), '10.0.0.5') && false === strpos(json_encode($r['json']), 'secret text'));
    $t->check("$case keeps only the problem members", $redacted === array_keys((array)$r['json']));
}
$r = $run('busy500');
$t->check('a 500 with a code registered as a 503 keeps the generic sentence', 500 === $r['status'] && $generic === ($r['json']['detail'] ?? null));
$r = $run('passthrough406', ['PROBE_STRICT' => '1']);
$t->check(
    'a pass-through 406 becomes 422 in strict mode',
    422 === $r['status'] && 422 === ($r['json']['status'] ?? null)
);
$r = $run('passthrough406');
$t->check('a pass-through 406 stays 406 unversioned', 406 === $r['status']);

// 9b. A fixed route has no :class segment. The strict 404 for an
//     out-of-scope object equals that route's real miss, except instance.
$fixedMiss = $run('fixed-miss');
$expect($t, 'a fixed route miss', $fixedMiss, 404, 'image.not_found');
$fixedScope = $run('fixed-scope');
$expect($t, 'a fixed route out-of-scope object, unversioned', $fixedScope, 403, 'auth.out_of_scope');
$fixedScopeStrict = $run('fixed-scope', ['PROBE_STRICT' => '1']);
$fixedMissStrict = $run('fixed-miss', ['PROBE_STRICT' => '1']);
$expect($t, 'a fixed route out-of-scope object, strict', $fixedScopeStrict, 404, 'image.not_found');
$a = (array)$fixedScopeStrict['json'];
$b = (array)$fixedMissStrict['json'];
unset($a['instance'], $b['instance']);
$t->check(
    'the strict out-of-scope body on a fixed route equals that route\'s real miss',
    [] !== $a && $a === $b
);

// 10. CSRF on an API request answers JSON.
$r = $run('csrf', ['REQUEST_METHOD' => 'POST']);
$expect($t, 'the CSRF refusal', $r, 403, 'auth.csrf_invalid');
$t->check(
    'the CSRF refusal is JSON, not text/html',
    0 === strpos((string)($r['headers']['content-type'] ?? ''), 'application/json')
);

// 11. Nothing internal reaches any body the cases produced.
foreach ($bodies as $name => $text) {
    $leaks = problemLeaks($text);
    $t->check("the body of [$name] carries no internal text (" . implode(',', $leaks) . ')', [] === $leaks);
}

// 12. The router sends the request id on every response and answers an
//     uncaught Throwable. Route::__construct() cannot run without a server,
//     so these two are pinned by shape.
$web = dirname(__DIR__) . '/packages/web';
$routeSrc = fogRouteSource();
// ADR 0066: the constructor runs the request gate, RouteAuth::_openRequest().
$ctor = substr($routeSrc, (int)strpos($routeSrc, 'static function _openRequest()'), 2500);
$t->check(
    'Route::__construct() sends FOG-Request-Id',
    false !== strpos($ctor, "header('FOG-Request-Id: ' . Problem::requestId())")
);
$t->check(
    'Route::__construct() installs an exception handler that logs and answers 500',
    false !== strpos($ctor, 'set_exception_handler(')
    && false !== strpos($ctor, 'Problem::logInternal($e')
    && false !== strpos($ctor, 'HTTP_INTERNAL_SERVER_ERROR')
);

$t->finish();
