<?php
/**
 * A busy multicast port lock answers 503 (#2892).
 *
 * MulticastSession::withPortLock() throws PORT_LOCK_BUSY when it waits 5
 * seconds for the lock. Nothing is created and the same request can succeed,
 * so the API answers 503 with Retry-After, the way ETag answers its own busy
 * lock -- not the 500 that Route::task() gives any other exception, and not
 * the 400 that Host::createImagePackage() gives a refusal.
 *
 * Pinned (the 503 itself is MulticastSession::PORT_LOCK_BUSY):
 *  - Route::task() refuses PORT_LOCK_BUSY with 503 `server.busy` and
 *    Retry-After, before its generic 500 branch.
 *  - Host::createImagePackage() answers 503 with Retry-After for it.
 *  - The OpenAPI document says so on the host and group task routes only.
 *
 * Usage: php tests/multicast-port-lock-busy.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/route-source.php';

FogTestHarness::boot('multicast-port-lock-busy');
FogTestHarness::fakeDb();
$t = new FogChecks();

$root = dirname(__DIR__) . '/packages/web/src';

// Route::task(): the busy branch sits inside the generic catch, before the
// 500.
$route = fogRouteSource();
$task = (string)substr($route, (int)strpos($route, 'public static function task('));
$task = (string)substr($task, 0, (int)strpos($task, 'public static function createdTaskIDs') ?: 12000);
$t->check(
    'Route::task() refuses a busy port lock with 503 server.busy and Retry-After',
    1 === preg_match(
        '/catch \(\\\\Exception \$e\) \{.*?MulticastSession::PORT_LOCK_BUSY === \$e->getCode\(\).*?'
        . 'throw RouteProblem::coded\(\s*HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,\s*\'server\.busy\','
        . '.*?\[\'Retry-After: 1\'\]\s*\);\s*\}.*?HTTP_INTERNAL_SERVER_ERROR/s',
        $task
    )
);

// Host::createImagePackage(): its own catch answers the API itself.
$host = (string)file_get_contents($root . '/Items/Host.php');
$create = (string)substr($host, (int)strpos($host, 'public function createImagePackage('));
$t->check(
    'Host answers a busy port lock with 503 and Retry-After',
    1 === preg_match(
        '/\$busy = MulticastSession::PORT_LOCK_BUSY === \$e->getCode\(\);\s*'
        . 'if \(\$busy\) \{\s*\$errcode = HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE;'
        . '.*?if \(\$busy && !headers_sent\(\)\) \{\s*header\(\'Retry-After: 1\'\);/s',
        $create
    )
);

// The retry Retry-After invites must be able to succeed: the host takes the
// lock before it cancels anything or writes its task row, or a busy lock
// leaves a queued task behind and the retry answers "already in a task".
$lockAt = strpos($create, 'MulticastSession::withPortLock(');
$t->check(
    'Host takes the port lock before any cancel or task save',
    false !== $lockAt
    && $lockAt < (int)strpos($create, '$staleTask->cancel()')
    && $lockAt < (int)strpos($create, 'self::cancelQueuedSnapins(')
    && $lockAt < (int)strpos($create, "_('Failed to create task')")
);
$t->check(
    'a session no task joined is destroyed with the failed request',
    1 === preg_match(
        '/catch \(\\\\Exception \$e\) \{.*?\$newSession instanceof MulticastSession && \$newSession->isValid\(\)\) \{\s*\$newSession->destroy\(\);/s',
        $create
    )
    && false !== strpos($create, "_('Unable to create association'), HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR);\n                    }\n                    \$newSession = null;")
);

// The document, built for real.
$doc = \FOG\Router\OpenAPI::document();
$busy503 = function ($class) use ($doc) {
    return (string)($doc['paths']['/' . $class . '/{id}/task']['post']['responses']['503']['description'] ?? '');
};
$t->check(
    'the host and group task routes document the busy 503',
    false !== strpos($busy503('host'), 'port lock')
    && false !== strpos($busy503('group'), 'port lock')
);
$other = '';
foreach (array_keys($doc['paths']) as $path) {
    if (preg_match('#^/([a-z]+)/\{id\}/task$#', $path, $m)
        && !in_array($m[1], ['host', 'group'], true)
    ) {
        $other .= $busy503($m[1]);
    }
}
$t->check(
    'no other class documents it, and at least one other class was read',
    '' !== $other && false === strpos($other, 'port lock')
);

$t->finish();
