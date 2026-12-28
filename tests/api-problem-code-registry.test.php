<?php
/**
 * The problem code registry (ADR 0049 section 4).
 *
 * Core codes are fixed. An entity code, `<class>.not_found`, is built from the
 * route class. A plugin adds codes through the API_PROBLEM_CODES hook, and
 * only inside `plugin.<name>.` for a plugin that is installed. The registry
 * refuses a code outside that namespace and a code that shadows a core one,
 * and logs each refusal.
 *
 * The hook is real: a listener is registered on the harness's HookManager and
 * ProblemCode fires the event itself. error_log is pointed at a tempnam()
 * file so the refusals can be read back.
 *
 * Usage: php tests/api-problem-code-registry.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Router\Problem;
use FOG\Router\ProblemCode;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('problem-code-registry');
FogTestHarness::fakeDb();
$t = new FogChecks();

$log = tempnam(sys_get_temp_dir(), 'fog-problem-registry-');
ini_set('error_log', $log);
register_shutdown_function(function () use ($log) {
    @unlink($log);
});

// Core.
$t->check('a core code is registered', ProblemCode::isRegistered('auth.out_of_scope'));
$t->check('the core table lists the brief\'s codes', [] === array_diff(
    [
        'request.invalid', 'auth.unauthenticated', 'auth.forbidden', 'route.not_found',
        'request.method_not_allowed', 'request.refused', 'request.conflict', 'request.too_large',
        'validation.failed', 'server.internal', 'server.not_implemented', 'server.unavailable',
        'auth.token_invalid', 'auth.token_revoked', 'auth.csrf_invalid', 'auth.out_of_scope',
        'auth.network_denied', 'validation.required', 'validation.invalid', 'validation.unknown_field',
        'request.body_not_object', 'request.unknown_filter', 'server.database',
        // Write safety (phase 4)
        'request.precondition_failed', 'idempotency.key_invalid', 'idempotency.key_reused',
        'idempotency.in_progress', 'rate_limit.exceeded', 'rate_limit.auth_failures', 'server.busy',
        // A duplicate create (#2756)
        'resource.duplicate',
        // An If-Match on an object with no ETag (ADR 0050)
        'request.if_match_refused'
    ],
    array_keys(ProblemCode::core())
));
$t->check('lookup answers [status, title]', [403, 'Forbidden'] === ProblemCode::lookup('auth.forbidden'));
$t->check('an entity code is registered without being listed', ProblemCode::isRegistered('host.not_found'));
$t->check('an unknown class is not an entity code', !ProblemCode::isRegistered('nosuchclass.not_found'));

// Plugins. `probeplug` is installed; `ghostplug` is not.
FOGBase::$pluginsinstalled = ['probeplug'];
$hooks = FogTestHarness::getStatic('FOGBase', 'HookManager');
$known = new \ReflectionProperty(FOG\Base\HookManager::class, 'knownEvents');
if (PHP_VERSION_ID < 80100) {
    $known->setAccessible(true);
}
$known->setValue(null, ['API_PROBLEM_CODES' => true]);
$fired = 0;
$hooks->register(
    'API_PROBLEM_CODES',
    function (array $args) use (&$fired) {
        $fired++;
        $args['codes']['plugin.probeplug.quota_full'] = [409, 'The quota is full'];
        $args['codes']['plugin.ghostplug.x'] = [400, 'Not installed'];
        $args['codes']['host.not_found'] = [404, 'A shadow'];
        $args['codes']['auth.forbidden'] = [200, 'A shadow of a core code'];
        $args['codes']['foo.bar'] = [400, 'Outside any namespace'];
        $args['codes']['plugin.probeplug.BAD'] = [400, 'Not snake case'];
    }
);
ProblemCode::reset();

$t->check(
    'a plugin code in its own namespace is accepted',
    [409, 'The quota is full'] === ProblemCode::lookup('plugin.probeplug.quota_full')
);
$t->check('a plugin code for a plugin that is not installed is refused', !ProblemCode::isRegistered('plugin.ghostplug.x'));
$t->check('a plugin code that shadows an entity code is refused', [404, 'Not found'] === ProblemCode::lookup('host.not_found'));
$t->check('a plugin code that shadows a core code does not change it', [403, 'Forbidden'] === ProblemCode::lookup('auth.forbidden'));
$t->check('a code outside any namespace is refused', !ProblemCode::isRegistered('foo.bar'));
$t->check('a plugin code that is not lowercase snake case is refused', !ProblemCode::isRegistered('plugin.probeplug.BAD'));
$t->check('the hook fires once for all the lookups', 1 === $fired);

$text = (string)file_get_contents($log);
foreach ([
    "plugin.ghostplug.x': plugin 'ghostplug' is not installed",
    "host.not_found': it shadows a core code",
    "auth.forbidden': it shadows a core code",
    "foo.bar': not in a plugin.<name>. namespace",
    "plugin.probeplug.BAD': not in a plugin.<name>. namespace"
] as $line) {
    $t->check("the refusal is logged: $line", false !== strpos($text, $line));
}
$t->check('an accepted code is not logged as refused', false === strpos($text, 'quota_full'));

// Through the emitter's builder: a registered plugin code is used, an
// unregistered one falls back to the generic code for the status.
$body = Problem::build(409, json_encode(['error' => 'full', 'code' => 'plugin.probeplug.quota_full']));
$t->check('build() keeps a registered plugin code', 'plugin.probeplug.quota_full' === $body['code']);
$t->check('build() titles it from the registry', 'The quota is full' === $body['title']);
$body = Problem::build(409, json_encode(['error' => 'full', 'code' => 'plugin.ghostplug.x']));
$t->check('build() falls back to the generic code for an unregistered one', 'request.conflict' === $body['code']);
$t->check('build() logs the unregistered code', false !== strpos((string)file_get_contents($log), "unregistered problem code 'plugin.ghostplug.x'"));

// A route names only a registered code. The server replaces any other one with
// the code of the status, so the client never sees it, and logs a line each
// time. A code that is built (`'area.' . $reason`) needs a code in that area.
$bad = [];
foreach ((array)glob(dirname(__DIR__) . '/packages/web/src/Router/*.php') as $file) {
    preg_match_all(
        "/::(?:coded|refuse)\\(\\s*[^,;]+,\\s*'([a-z0-9_.]+)'(\\s*\\.)?/",
        (string)file_get_contents((string)$file),
        $named,
        PREG_SET_ORDER
    );
    foreach ($named as $one) {
        $known = isset($one[2])
            ? [] !== preg_grep('/^' . preg_quote($one[1], '/') . '/', array_keys(ProblemCode::core()))
            : ProblemCode::isRegistered($one[1]);
        if (!$known) {
            $bad[] = basename((string)$file) . ': ' . $one[1];
        }
    }
}
$t->check('every code that a route names is registered: ' . implode(', ', $bad), [] === $bad);

// Default codes by status.
foreach ([
    400 => 'request.invalid', 401 => 'auth.unauthenticated', 403 => 'auth.forbidden',
    404 => 'route.not_found', 405 => 'request.method_not_allowed', 406 => 'request.refused',
    409 => 'request.conflict', 412 => 'request.precondition_failed', 413 => 'request.too_large',
    422 => 'validation.failed', 429 => 'rate_limit.exceeded',
    500 => 'server.internal', 501 => 'server.not_implemented', 503 => 'server.unavailable',
    418 => 'request.invalid', 502 => 'server.internal'
] as $status => $code) {
    $t->check("status $status defaults to $code", $code === Problem::build($status, false)['code']);
}
FogTestHarness::setStatic('Route', 'matches', ['params' => ['class' => 'host']]);
$t->check('a 404 on a class route defaults to <class>.not_found', 'host.not_found' === Problem::build(404, false)['code']);

// Daemon state: under the CLI one process serves many calls. Each log line
// gets its own request id, and a text is suppressed only if THAT text was
// logged, so a later different 5xx still reaches the log.
file_put_contents($log, '');
Problem::logInternal('first cause');
Problem::logInternal('second cause');
Problem::build(500, json_encode(['error' => 'second cause']));
Problem::build(500, json_encode(['error' => 'third cause']));
$text = (string)file_get_contents($log);
preg_match_all('/FOG API ([0-9a-f]{32}) /', $text, $ids);
$t->check('each CLI log line has its own request id', 3 === count($ids[1]) && 3 === count(array_unique($ids[1])));
$t->check('a text that was already logged is not logged again', 1 === substr_count($text, 'second cause'));
$t->check('a different 5xx later in the process still logs', 1 === substr_count($text, 'third cause'));

// Titles are translated literals. An entity title comes from the same path.
$t->check('an entity not-found title is the translated Not found', 'Not found' === ProblemCode::title('host.not_found'));
$t->check('bootpin is an entity the API can name', ProblemCode::isRegistered('bootpin.not_found'));

// The docs anchor of a code: its own for a core code, one shared anchor for
// the generated entity codes, one for every plugin code.
$t->check('a core code is its own anchor', 'auth.forbidden' === ProblemCode::typeAnchor('auth.forbidden'));
$t->check('an entity not-found code points at class.not_found', 'class.not_found' === ProblemCode::typeAnchor('host.not_found'));
$t->check('route.not_found keeps its own anchor', 'route.not_found' === ProblemCode::typeAnchor('route.not_found'));
$t->check('a plugin code points at plugin-codes', 'plugin-codes' === ProblemCode::typeAnchor('plugin.demo.thing'));
$t->check(
    'the type URL of an entity miss ends in #class.not_found',
    '#class.not_found' === substr(Problem::build(404, json_encode(['code' => 'host.not_found']))['type'], -16)
);

$t->finish();
