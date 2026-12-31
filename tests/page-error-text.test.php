<?php
/**
 * The generic text of an internal error is for its reader (#4556).
 *
 * THE RISK. The API text names a field of its answer: "Quote the reference in
 * instance to the administrator." A page showed it to a person, who sees no
 * "instance". Problem::genericText() picks the text for every answer. The API
 * text is frozen (ADR 0050), so each API body here is pinned as it was.
 *
 * Usage: php tests/page-error-text.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\Problem;
use FOG\Router\Route;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const FOR_API = 'An internal error occurred. Quote the reference in instance to the administrator.';
const FOR_PAGE = 'An internal error occurred. Give the reference to your administrator.';

if (isset($_GET['case'])) {
    FogTestHarness::boot('page-error-text-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    FogTestHarness::fakeDb();
    // What the constructor of Route does. A page never makes one.
    if ('' !== (string)getenv('PROBE_API')) {
        FogTestHarness::setStatic('Route', 'apiRequest', true);
    }
    Problem::setStrict('strict' === getenv('PROBE_API'));
    switch ($_GET['case']) {
        case 'the read of a list':
            \FOG\Base\FOGManagerController::fatal('SQLSTATE[42S22]');
            break;
        case 'a database error in a route':
            FogTestHarness::callStatic('Route', '_sendCaught', [new \PDOException('SQLSTATE[42S22]')]);
            break;
        case 'a server fault in a route':
            Route::sendResponse(500, json_encode(['error' => 'failed to write /opt/fog/x']));
            break;
        case 'a page action':
            FogTestHarness::callStatic(
                'FOGPage',
                'sendFail',
                [new \FOG\Exception\ServerFault(Problem::genericText()), 'Save Failed']
            );
            break;
        case 'a page catch':
        case 'no page catch':
            // As management/index.php sets it, for the node and the sub.
            $index = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/index.php');
            $from = (int)strpos($index, "if ('client' !==");
            $node = (string)getenv('PROBE_NODE');
            $sub = (string)getenv('PROBE_SUB');
            FogTestHarness::setStatic('FOGBase', 'httpreqwith', $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '');
            eval('use FOG\Base\FOGPage; ' . substr($index, $from, strpos($index, '// Initialize required') - $from));
            $fail = static function () {
                Route::asValue(static function () {
                    switch (getenv('PROBE_FAIL')) {
                        case 'refused':
                            Route::sendResponse(404, json_encode(['error' => 'No <b>such</b> image.', 'code' => 'image.not_found']));
                            break;
                        case 'error':
                            throw new \TypeError('at /var/www/x.php');
                        default:
                            FogTestHarness::callStatic('Route', '_sendCaught', [new \PDOException('SQLSTATE[42S22]')]);
                    }
                });
            };
            echo 'the start of a page';
            ob_start();
            echo 'and a card';
            if ('no page catch' === $_GET['case']) {
                $fail();
            }
            ob_end_clean();
            ob_clean();
            try {
                $fail();
            } catch (\Exception $e) {
                FogTestHarness::callStatic('FOGPage', 'jsonSend', [400, json_encode(['error' => $e->getMessage(), 'title' => 'Fail'])]);
            }
            break;
    }
    exit(0);
}

$t = new FogChecks();

// ---- No other place has one of the two texts, so no page has its own copy.
$web = dirname(__DIR__) . '/packages/web';
$found = ['Quote the reference' => [], 'Give the reference to' => [], '$apiRequest = true' => []];
$routes = $inScripts = $noReference = [];
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = substr((string)$file, strlen($web) + 1);
    if (0 === strpos($path, 'vendor/') || 0 === strpos($path, 'lib/plugins/')) {
        continue;
    }
    if (0 === strpos($path, 'management/js/fog/') && 'js' === $file->getExtension()) {
        $source = (string)file_get_contents((string)$file);
        if (false !== strpos($source, 'urn:fog:request') || preg_match('/(Quote|Give) the reference/', $source)) {
            $inScripts[] = $path;
        }
        // Read for more than a condition: shown with no reference.
        foreach (explode("\n", $source) as $line) {
            if (preg_match('/response(JSON)?\.error\b/', $line) && !preg_match('/^\s*(\} else )?if \(.*\{$/', $line)) {
                $noReference[] = $path . ': ' . trim($line);
            }
        }
    }
    if ('php' !== $file->getExtension()) {
        continue;
    }
    // Without the comments, which may quote them.
    $source = '';
    foreach (token_get_all((string)file_get_contents((string)$file)) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            $source .= is_array($token) ? $token[1] : $token;
        }
    }
    // Also by its full name, and with no parentheses.
    if (preg_match('/\bnew\s+\\\\?(FOG\\\\Router\\\\)?Route\b(?!\\\\)/i', $source)) {
        $routes[] = $path;
    }
    foreach ($found as $text => $paths) {
        for ($i = substr_count($source, $text); $i > 0; $i--) {
            $found[$text][] = $path;
        }
    }
}
$problem = 'src/Router/Problem.php';
$t->check(
    'the page text is in Problem::genericText() alone, got ' . implode(', ', $found['Give the reference to']),
    [$problem] === $found['Give the reference to']
);
// The other one is the last answer of the API's own exception handler, which
// calls nothing that can throw again.
$rest = array_values(array_diff($found['Quote the reference'], [$problem]));
$t->check(
    'the API text is there, and in the exception handler of the API, got ' . implode(', ', $found['Quote the reference']),
    2 === count($found['Quote the reference']) && 1 === count($rest)
    && false !== strpos((string)file_get_contents("$web/{$rest[0]}"), 'set_exception_handler(')
);
$t->check(
    'one place marks a request of the API, got ' . implode(', ', $found['$apiRequest = true']),
    1 === count($found['$apiRequest = true'])
);
$t->check(
    'only the API entry point makes a Route, got ' . implode(', ', $routes),
    ['api/index.php'] === $routes
);
// The log viewer reads the file through a script that is not the API, and
// shows whatever that one says.
$t->check(
    'every other script shows an error with $.apiErrorText(), got ' . implode(' | ', $noReference),
    1 === count($noReference) && 0 === strpos($noReference[0], 'management/js/fog/logviewer/fog.logviewer.list.js: ')
);
// $.apiErrorText() has its sentence from the page shell.
$t->check(
    'the shell gives the page text to the scripts',
    1 === preg_match(
        "/makeInput\('internalErrorText', 'internalErrorText', '', 'hidden', 'internalErrorText', Problem::genericText\(\)\)/",
        (string)file_get_contents("$web/management/other/index.php")
    )
);
$t->check(
    'one script shows the reference, got ' . implode(', ', $inScripts),
    ['management/js/fog/fog.common.js'] === $inScripts
);

// ---- The answers.
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the answers were not read');
    $t->check('php-cgi is not installed: the answers were not read', true);
    $t->finish();
}
$database = ['server.database', 'Internal error'];
$internal = ['server.internal', 'Internal error'];
$cases = [
    // The status of the unversioned API, the one of v1, the code and title.
    'the read of a list' => [500, 500, $database],
    'a database error in a route' => [406, 500, $database],
    'a server fault in a route' => [500, 500, $internal],
];
foreach ($cases as $case => list($plain, $strict, list($code, $title))) {
    foreach (['' => $plain, 'plain' => $plain, 'strict' => $strict] as $api => $status) {
        $text = '' === $api ? FOR_PAGE : FOR_API;
        $got = problemCgi(__FILE__, $case, ['PROBE_API' => $api]);
        $body = (string)preg_replace('/[0-9a-f]{32}/', 'ID', $got['body'], 1, $ids);
        $want = '{"type":"https://docs.fogproject.org/en/latest/1.6/kb/integrations/api-problems#' . $code
            . '","title":"' . $title . '","status":' . $status . ',"detail":"' . $text
            . '","instance":"urn:fog:request:ID","code":"' . $code . '","error":"' . $text . '"}';
        $what = $case . ', ' . ('' === $api ? 'a page' : "the API, $api");
        $t->check("$what: $status, got {$got['status']}", $status === $got['status']);
        $t->check("$what: the exact answer, got $body, want $want", 1 === $ids && $want === $body);
    }
}
$got = problemCgi(__FILE__, 'a page action');
$body = (array)json_decode($got['body'], true);
$t->check(
    "a page action: the page text and its reference, got {$got['status']} {$got['body']}",
    500 === $got['status'] && FOR_PAGE === ($body['error'] ?? '') && 'server.internal' === ($body['code'] ?? '')
    && 1 === preg_match('/^urn:fog:request:[0-9a-f]{32}$/', $body['instance'] ?? '')
);

// ---- An error of the router below a page. The exception has the JSON body of
// the answer as its message (ADR 0011), and a page printed that.
$json = static function ($got) {
    return (string)preg_replace('/[0-9a-f]{32}/', 'ID', $got['body']);
};
$inLog = static function ($got) {
    return 1 === preg_match('/[0-9a-f]{32}/', $got['body'], $id) && false !== strpos($got['log'], $id[0]);
};
$got = problemCgi(__FILE__, 'a page catch');
$want = '{"error":"' . FOR_PAGE . '","title":"Fail","code":"server.database","instance":"urn:fog:request:ID"}';
$t->check('a page catch: the sentence and the reference, got ' . $got['body'], 400 === $got['status'] && $want === $json($got));
$t->check('a page catch: the log has the reference', $inLog($got));
$got = problemCgi(__FILE__, 'a page catch', ['PROBE_FAIL' => 'refused']);
$t->check(
    'a page catch of a refusal: its sentence alone, got ' . $got['body'],
    ['error' => 'No <b>such</b> image.', 'title' => 'Fail'] === json_decode($got['body'], true)
);

// ---- An exception that no page catches: it was a blank 500.
$want = '{"error":"' . FOR_PAGE . '","title":"Error","code":"server.internal","instance":"urn:fog:request:ID"}';
foreach (['XMLHttpRequest', 'AjaxPageLink'] as $script) {
    foreach (['', 'error'] as $fail) {
        $got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => 'host', 'PROBE_FAIL' => $fail, 'HTTP_X_REQUESTED_WITH' => $script]);
        $t->check(
            "no page catch, $script $fail: a 500 with the sentence and the reference, got {$got['status']} {$got['body']}",
            500 === $got['status'] && $want === $json($got) && $inLog($got)
            && 0 === strpos($got['headers']['content-type'] ?? '', 'application/json')
        );
    }
}
$got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => 'host', 'PROBE_FAIL' => 'refused', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
$t->check(
    "no page catch, a refusal: its status and its sentence, got {$got['status']} {$got['body']}",
    404 === $got['status'] && ['error' => 'No <b>such</b> image.', 'title' => 'Error'] === json_decode($got['body'], true)
);
$got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => 'host']);
$t->check(
    "no page catch, no script: a page with the sentence and the reference, got {$got['status']} {$got['body']}",
    500 === $got['status'] && $inLog($got) && false === strpos($got['body'], 'card')
    && false !== strpos($json($got), '<p>' . FOR_PAGE . '</p><p>Reference: ID</p>')
    && 0 === strpos($got['headers']['content-type'] ?? '', 'text/html')
);
$got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => 'host', 'PROBE_FAIL' => 'refused']);
$t->check("no page catch, a refusal, no script: it is escaped, got {$got['body']}", false !== strpos($got['body'], 'No &lt;b&gt;such&lt;/b&gt; image.'));
// The legacy client reads its own answers.
foreach ([['client', ''], ['', 'requestClientInfo'], ['', 'configure'], ['', 'authorize']] as list($node, $sub)) {
    $got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => $node, 'PROBE_SUB' => $sub, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $t->check("no page catch, the client $node$sub: as before", false === strpos($got['body'], FOR_PAGE . '","title":"Error"'));
}

$t->finish();
