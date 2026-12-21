<?php
/**
 * A 5xx body never carries the cause, and the cause reaches the log
 * (ADR 0049 rule 5).
 *
 * WHAT BROKE: FOGManagerController::fatal() echoed the PDO message and the
 * SQL under HTTP 200. _sendCaught() sent getMessage() of every exception,
 * PDOException included. deletemass() sent driver text. The snapin upload
 * routes sent a storage node address and a remote path.
 *
 * Each case drives the real caller in a php-cgi child (tests/lib/problem-cgi.php)
 * and the child's PHP error log is captured, so the test reads the body the
 * client gets AND what the administrator gets:
 *
 *  - _sendCaught() with a PDOException, with an \Error, and in strict mode
 *    (a PDOException must answer 500 there, never 422);
 *  - FOGManagerController::fatal();
 *  - the delete path's non-refusal database error;
 *  - a 5xx whose call site still sends the cause (a snapin upload);
 *  - an agent route's 5xx message;
 *  - a 4xx keeps its message: a refusal is for the administrator to read.
 *
 * Usage: php tests/api-error-no-leak.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Problem;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

$childCase = null;
foreach (array_slice(isset($argv) ? $argv : [], 1) as $arg) {
    if (0 === strpos($arg, '--case=')) {
        $childCase = substr($arg, 7);
    }
}
if (null === $childCase && isset($_GET['case'])) {
    $childCase = (string)$_GET['case'];
}

/**
 * The text each case tries to leak. Every case must find it in the log and
 * must not find any marker in the body.
 */
const PROBE_SQL = 'SQLSTATE[42S22]: Column not found: 1054 Unknown column x in SELECT * FROM hosts';
const PROBE_PATH = 'Storage Node: 10.0.0.5: failed to write /opt/fog/snapin/x.php';

if (null !== $childCase) {
    runChild($childCase);
    exit(0);
}

/**
 * One case, in its own process.
 *
 * @param string $case The case name.
 *
 * @return void
 */
function runChild($case)
{
    FogTestHarness::boot('problem-leak-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    Problem::setStrict('1' === getenv('PROBE_STRICT'));
    FogTestHarness::setStatic('Route', 'apiRequest', true);
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    $admin = (new \FOG\Items\User())->set('id', 1)->set('name', 'fog');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $admin);
    }
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

    switch ($case) {
        case 'pdo':
            FogTestHarness::callStatic('RouteResponse', '_sendCaught', [new \PDOException(PROBE_SQL)]);
            break;
        case 'error':
            FogTestHarness::callStatic(
                'RouteResponse',
                '_sendCaught',
                [new \TypeError('Argument 1 passed to /opt/fog/x.php must be int ' . PROBE_SQL)]
            );
            break;
        case 'fatal':
            \FOG\Base\FOGManagerController::fatal(
                'An SQL error occurred: ' . PROBE_SQL . 'SQL: SELECT * FROM hosts'
            );
            break;
        case 'delete':
            // The refusal arm answers 409 and is allowed to say why. Any
            // other database error is the database failing.
            $db->error = PROBE_SQL;
            $classVars = FogTestHarness::callStatic('RouteRead', '_classVars', ['os']);
            try {
                FogTestHarness::callStatic(
                    'RouteEntityDelete',
                    '_deleteRows',
                    // The 5th argument is the event pre-read (#3216); an os
                    // row has no events.
                    [$classVars, ['id' => 1], 'AND', 'name', [null, [], []]]
                );
            } catch (\Exception $e) {
                // What deletemass()'s own catch does.
                FogTestHarness::callStatic('RouteResponse', '_sendCaught', [$e]);
            }
            break;
        case 'snapin':
            Route::sendResponse(500, json_encode(['error' => PROBE_PATH]));
            break;
        case 'snapin-bare':
            Route::sendResponse(500, PROBE_PATH);
            break;
        case 'agent':
            echo FogTestHarness::callStatic(
                'RouteAgent',
                '_agentMessage',
                [new \RuntimeException(PROBE_PATH, 503)]
            ) . "\n";
            break;
        case 'wildcard':
            // The URI only CONTAINS the agent segment. Route::__construct()
            // would not mark it an agent route, so the flag stays false.
            Route::sendResponse(500, json_encode(['error' => PROBE_PATH]));
            break;
        case 'agent-route':
            // What Route::__construct() does for a path under /agent/v1/.
            Problem::setAgentRoute(true);
            Route::sendResponse(500, json_encode(['status' => 'error', 'error' => 'agent shape']));
            break;
        case 'agent-pdo':
            // A driver error with a SQLSTATE code, caught on an agent route
            // that answers 400: internal at any status.
            $pdo = new \PDOException(PROBE_SQL);
            $code = new \ReflectionProperty(\Exception::class, 'code');
            if (PHP_VERSION_ID < 80100) {
                $code->setAccessible(true);
            }
            $code->setValue($pdo, 'HY000');
            echo FogTestHarness::callStatic('RouteAgent', '_agentMessage', [$pdo, 400]) . "\n";
            echo FogTestHarness::callStatic('RouteAgent', '_agentMessage', [$pdo, 404]) . "\n";
            break;
        case 'refusal':
            Route::sendResponse(409, json_encode(['error' => 'A storage node still refers to it.']));
            break;
    }
    echo "RETURNED\n";
}

$script = __FILE__;
$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the leak cases did not run');
    $t->skip("no php-cgi binary");
}

$generic = 'An internal error occurred. Quote the reference in instance to the administrator.';
$all = [];

/**
 * Asserts one case answered a clean 5xx and logged the cause.
 *
 * @param FogChecks $t      The checker.
 * @param string    $label  What the case is.
 * @param array     $r      The child's answer.
 * @param int       $status The status expected.
 * @param string    $code   The `code` expected.
 * @param string    $logged What the log must hold.
 *
 * @return void
 */
$expect = function ($t, $label, $r, $status, $code, $logged) use ($generic) {
    $j = json_decode($r['body'], true);
    $t->check("$label answers $status (got {$r['status']}: {$r['raw']})", $status === $r['status']);
    $t->check("$label code is $code", is_array($j) && $code === ($j['code'] ?? null));
    $t->check(
        "$label detail and error are the generic sentence",
        is_array($j) && $generic === ($j['detail'] ?? null) && $generic === ($j['error'] ?? null)
    );
    $leaks = problemLeaks($r['body']);
    $t->check("$label body carries no internal text (" . implode(',', $leaks) . ')', [] === $leaks);
    $t->check("$label log holds the cause", false !== strpos($r['log'], $logged));
    $id = is_array($j) ? substr((string)($j['instance'] ?? ''), strlen('urn:fog:request:')) : '';
    $t->check(
        "$label log line starts with the request id from instance",
        1 === preg_match('/^[0-9a-f]{32}$/', $id) && false !== strpos($r['log'], "FOG API $id ")
    );
};

// _sendCaught(): a PDOException keeps today's 406 unversioned, 500 strict.
$r = problemCgi($script, 'pdo');
$all['pdo'] = $r['body'];
$expect($t, 'a PDOException through _sendCaught', $r, 406, 'server.database', 'SQLSTATE[42S22]');
$t->check('the log carries the PDOException class', false !== strpos($r['log'], 'PDOException'));
$t->check('the log carries a trace', false !== strpos($r['log'], '#0 '));
$r = problemCgi($script, 'pdo', ['PROBE_STRICT' => '1']);
$all['pdo strict'] = $r['body'];
$expect($t, 'a PDOException through _sendCaught, strict', $r, 500, 'server.database', 'SQLSTATE[42S22]');

$r = problemCgi($script, 'error');
$all['error'] = $r['body'];
$expect($t, 'a PHP \Error through _sendCaught', $r, 406, 'server.internal', 'TypeError');
$r = problemCgi($script, 'error', ['PROBE_STRICT' => '1']);
$all['error strict'] = $r['body'];
$expect($t, 'a PHP \Error through _sendCaught, strict', $r, 500, 'server.internal', 'TypeError');

// fatal(): it answered 200 with the SQL.
$r = problemCgi($script, 'fatal');
$all['fatal'] = $r['body'];
$expect($t, 'FOGManagerController::fatal()', $r, 500, 'server.database', 'SELECT * FROM hosts');
$t->check('fatal() no longer answers 200', 200 !== $r['status']);

// The delete path's non-refusal database error.
$r = problemCgi($script, 'delete');
$all['delete'] = $r['body'];
$expect($t, 'a non-refusal database error on delete', $r, 406, 'server.database', 'SQLSTATE[42S22]');

// A 5xx whose call site still sends the cause is redacted by the emitter.
$r = problemCgi($script, 'snapin');
$all['snapin'] = $r['body'];
$expect($t, 'a snapin upload 500', $r, 500, 'server.internal', '10.0.0.5');
$r = problemCgi($script, 'snapin-bare');
$all['snapin-bare'] = $r['body'];
$expect($t, 'a bare-text 500', $r, 500, 'server.internal', '10.0.0.5');

// The agent channel keeps its shape; its 5xx text is still generic.
$r = problemCgi($script, 'agent');
$t->check(
    'an agent route 503 message is the generic sentence',
    false !== strpos($r['body'], $generic) && [] === problemLeaks($r['body'])
);
$t->check('the agent 503 cause is logged', false !== strpos($r['log'], '10.0.0.5'));

// A \PDOException with a SQLSTATE code is internal below 500 as well.
$r = problemCgi($script, 'agent-pdo');
$t->check(
    'a PDOException on an agent route at 400 and 404 sends no driver text',
    2 === substr_count($r['body'], $generic) && [] === problemLeaks($r['body'])
);
$t->check('the driver text is logged', false !== strpos($r['log'], 'SQLSTATE[42S22]'));

// The agent segment must be at the START of the path. A REST route that only
// contains it keeps the problem body and the redaction.
$r = problemCgi($script, 'wildcard', ['REQUEST_URI' => '/fog/host/list/agent/v1/x']);
$all['wildcard'] = $r['body'];
$expect($t, 'a REST path that contains /agent/v1/', $r, 500, 'server.internal', '10.0.0.5');
$r = problemCgi($script, 'agent-route', ['REQUEST_URI' => '/fog/agent/v1/poll']);
$j = json_decode($r['body'], true);
$t->check(
    'a real agent route keeps its own shape',
    500 === $r['status'] && 'error' === ($j['status'] ?? null) && !isset($j['instance'])
);

// A 4xx keeps its message.
$r = problemCgi($script, 'refusal');
$j = json_decode($r['body'], true);
$t->check(
    'a 4xx detail keeps the message',
    409 === $r['status'] && 'A storage node still refers to it.' === ($j['detail'] ?? null)
);

// The sweep: nothing any case produced carries a marker.
foreach ($all as $name => $text) {
    $leaks = problemLeaks($text);
    $t->check("the body of [$name] carries no internal text (" . implode(',', $leaks) . ')', [] === $leaks);
}

$t->finish();
