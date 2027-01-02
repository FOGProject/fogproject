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
use FOG\Router\RouteProblem;
use FOG\Base\FOGBase;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/read-scope.php';

const FOR_API = 'An internal error occurred. Quote the reference in instance to the administrator.';
const FOR_PAGE = 'An internal error occurred. Give the reference to your administrator.';
const DRIVER = "SQLSTATE[42S02]: Table 'x.snapinAssoc' doesn't exist";

/**
 * Runs a statement that the database refuses. The fake keeps the error, as
 * PDODB does outside a transaction.
 *
 * @param string $what which writer or reader
 *
 * @return void
 */
function refusedStatement($what)
{
    $db = FogTestHarness::getStatic('FOGBase', 'DB');
    $db->responder = static function ($sql) use ($db) {
        $db->error = false;
        if (preg_match('/^(INSERT INTO `taskLog`|SELECT `x`|SELECT `gpmID`|DROP TABLE)/', $sql)) {
            $db->error = 'Failed to query: Error: ' . DRIVER . "\nSQL: $sql\nParams: bound-value";
            $db->lastErrorInfo = ['40001', 1213, DRIVER];
        }
        return null;
    };
    switch ($what) {
        case 'batch':
            (new \FOG\Managers\TaskLogManager())->insertBatch(['taskID'], [[1]]);
            break;
        case 'resolver':
            FogTestHarness::callStatic('Resolver', '_rows', ['SELECT `x`']);
            break;
        case 'wake':
            (new \FOG\Managers\GroupPowerManagementManager())->wakeGrants();
            break;
        case 'mac list':
            FogTestHarness::callStatic('FOGConfigurationPage', '_queryMacList', ['DROP TABLE `x`']);
            break;
    }
}

if (isset($_GET['case'])) {
    if ('correlated write' === $_GET['case'] && '1' === getenv('PROBE_FILE')) {
        register_shutdown_function(static function () {
            // Read the original records before the harness removes its directory.
            $lines = file(FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR . '/faults-web.log', FILE_IGNORE_NEW_LINES);
            foreach ($lines ?: [] as $line) {
                error_log('Fault file ' . $line);
            }
        });
    }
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
            fogSendCaught(new \PDOException('SQLSTATE[42S22]'));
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
        case 'same router text':
            $busy = new RouteProblem(503, 'shared diagnostic');
            Problem::noteThrown(500, 'shared diagnostic');
            echo \FOG\Base\FOGPage::errorSentence($busy);
            break;
        case 'correlated write':
            $marker = (string)getenv('PROBE_MARKER');
            $dir = FOG_LOG_DIR . '/' . FOGBase::FAULT_LOG_SUBDIR;
            if ('1' === getenv('PROBE_FILE')) {
                mkdir($dir, 0700, true);
            }
            FOGBase::logFault('Earlier operation');
            FOGBase::logFault("Write $marker\r\n\t\0\x1b\x7f\xff request=ffffffffffffffffffffffffffffffff");
            FOGBase::logFault('Cleanup operation');
            FogTestHarness::callStatic('FOGPage', 'sendFail', [
                new \FOG\Exception\ServerFault('Host update failed!', 400, new \PDOException("SQLSTATE[45000] $marker")),
                'Save Failed'
            ]);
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
                        case 'no code':
                            Route::sendResponse(500, json_encode(['error' => 'ssh 192.0.2.9: refused']));
                            break;
                        case 'another code':
                            Route::sendResponse(502, json_encode(['error' => 'ssh 192.0.2.9: refused', 'code' => 'image.not_found']));
                            break;
                        case 'plain text':
                            Route::sendResponse(503, 'ssh 192.0.2.9: refused');
                            break;
                        case 'busy':
                            throw RouteProblem::coded(503, 'server.busy', 'internal lock', ['Retry-After: 1']);
                        case 'batch':
                        case 'resolver':
                        case 'wake':
                        case 'mac list':
                            refusedStatement((string)getenv('PROBE_FAIL'));
                            break;
                        case 'transaction':
                            // The real transaction() on a double that refuses
                            // the statement, as query() does inside one.
                            FogTestHarness::setStatic('PDODB', '_link', new class () {
                                public function exec($sql)
                                {
                                    return 0;
                                }
                            });
                            $db = new class () extends \FOG\Db\PDODB {
                                public $error = false;
                                public function __construct()
                                {
                                }
                                public function query($sql, $data = [], $paramvals = [])
                                {
                                    if (0 === strpos($sql, 'INSERT')) {
                                        throw new \PDOException(DRIVER);
                                    }
                                    return $this;
                                }
                            };
                            $db->transaction(static function () use ($db) {
                                $db->query('INSERT INTO `x`');
                            });
                            break;
                        default:
                            fogSendCaught(new \PDOException('SQLSTATE[42S22]'));
                    }
                });
            };
            ob_start();
            echo 'the start of a page';
            ob_start();
            echo 'and a card';
            if ('no page catch' === $_GET['case']) {
                if ('' !== (string)getenv('PROBE_OPEN')) {
                    // A download in a transaction, after its audit row. Both
                    // doubles say in the log that they were asked.
                    FogTestHarness::setStatic('FOGBase', 'DB', new class () extends \FOG\Db\PDODB {
                        public function __construct()
                        {
                        }
                        public function rollBackOpen(): bool
                        {
                            error_log('PROBE rolled back');
                            return true;
                        }
                    });
                    FogTestHarness::setStatic('Audit', '_current', new class () extends \FOG\Items\AuditLog {
                        public function isValid()
                        {
                            return true;
                        }
                        public function save(): object
                        {
                            error_log('PROBE saved ' . $this->get('outcome') . ' ' . $this->get('text'));
                            return $this;
                        }
                    });
                    header('Content-Disposition: attachment; filename=hosts.csv');
                }
                $fail();
            }
            ob_end_clean();
            ob_clean();
            try {
                $fail();
            } catch (\Exception $e) {
                if ('' !== (string)getenv('PROBE_JOIN')) {
                    echo 'Row #2: ' . \FOG\Base\FOGPage::errorSentence($e);
                    break;
                }
                FogTestHarness::callStatic('FOGPage', 'jsonSend', [400, json_encode(['error' => $e->getMessage(), 'title' => 'Fail'])]);
            }
            break;
        case 'a legacy client':
            FogTestHarness::getStatic('FOGBase', 'DB')->responder = static function ($sql) {
                // Each of the nine modules is on.
                return false !== strpos($sql, 'globalSettings')
                    ? array_fill(0, 9, ['settingValue' => '1'])
                    : null;
            };
            new class (false, false, true) extends \FOG\Client\FOGClient {
                public $shortName = 'printermanager';

                /**
                 * The answer of a module.
                 *
                 * @return void
                 */
                public function json()
                {
                    throw new \PDOException(DRIVER);
                }
            };
            break;
        case 'the module status':
            FogTestHarness::getStatic('FOGBase', 'DB')->responder = static function ($sql) {
                return false !== strpos($sql, 'globalSettings')
                    ? array_fill(0, 9, ['settingValue' => '1'])
                    : null;
            };
            new class (false, false, true) extends \FOG\Client\ServiceModule {
                public $shortName = 'printermanager';

                /**
                 * The read of the modules of the host fails.
                 *
                 * @return void
                 */
                public function send()
                {
                    throw new \PDOException(DRIVER);
                }
            };
            break;
        case 'refused statements':
            // What each one throws, and what a computer at the end of a
            // registration and the legacy client show for it.
            $answer = [];
            foreach (['batch', 'resolver', 'wake', 'mac list'] as $what) {
                try {
                    refusedStatement($what);
                } catch (\Exception $e) {
                    $answer[$what] = [
                        get_class($e),
                        \FOG\Db\PDODB::askedToRestart($e),
                        $e->getMessage()
                    ];
                }
            }
            FogTestHarness::setStatic('FOGBase', 'Host', new \FOG\Items\Host());
            $answer['registration'] = FogTestHarness::callStatic('Registration', '_failureText', [new \PDOException(DRIVER)]);
            $answer['a refusal'] = FogTestHarness::callStatic('Registration', '_failureText', [new \Exception('No.')]);
            echo json_encode($answer);
            break;
        case 'an import':
            // Row 1 names a host, and the read of the list of hosts fails.
            // Then the write of an association fails.
            $user = (new \FOG\Items\User())->set('id', 43)->set('name', 'probe');
            foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
                FogTestHarness::setStatic($class, 'FOGUser', $user);
            }
            FogTestHarness::setStatic('Authorization', '_permCache', [43 => ['*']]);
            $page = Route::importExportPage('printer', 'import');
            FogTestHarness::getStatic('FOGBase', 'DB')->pdo->rowFactory = static function ($columns, $n) {
                if (in_array('hostName', $columns, true)) {
                    throw new \PDOException('SQLSTATE[42S22]');
                }
                return FogFakePdo::defaultRow($columns, $n);
            };
            list($code, $answer) = $page->importText("name,associations\nprobe,hosts:probe\n", false);
            FogTestHarness::setStatic('FOGPage', 'associationMaps', ['Host|name' => [['5' => true], [], []]]);
            $warnings = [];
            \FOG\Base\FOGPage::applyAssociations(
                ['hosts' => ['class' => 'Host', 'namefield' => 'name', 'apply' => static function () {
                    Route::asValue(static function () {
                        Route::sendResponse(500, json_encode(['error' => 'ssh 192.0.2.9: refused']));
                    });
                }]],
                new \stdClass(),
                'hosts:5',
                $warnings
            );
            echo json_encode([$code, $answer, $warnings]);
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
    $path = str_replace('\\', '/', substr((string)$file, strlen($web) + 1));
    if (0 === strpos($path, 'vendor/') || 0 === strpos($path, 'lib/plugins/')) {
        continue;
    }
    if (0 === strpos($path, 'management/js/fog/') && 'js' === $file->getExtension()) {
        $source = (string)file_get_contents((string)$file);
        if (false !== strpos($source, 'urn:fog:request') || preg_match('/(Quote|Give) the reference/', $source)) {
            $inScripts[] = $path;
        }
        // Read for more than a condition: shown with no reference. The one
        // exact line is in $.apiErrorText() itself.
        foreach (explode("\n", $source) as $line) {
            if (preg_match('/\b(response(JSON)?|answer|data|res)\.error\b/', $line)
                && false === strpos($line, '$.apiErrorText(')
                && !preg_match('/^\s*((\} else )?if \(.*\{$|\/\/)/', $line)
                && !('management/js/fog/fog.common.js' === $path && 'var text = res.error,' === trim($line))
            ) {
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
$t->check(
    'each script shows an error with $.apiErrorText() (#4617), got ' . implode(' | ', $noReference),
    [] === $noReference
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

// A 500 without a problem code is still an internal error.
foreach (['no code'] as $fail) {
    $got = problemCgi(__FILE__, 'a page catch', ['PROBE_FAIL' => $fail]);
    $t->check(
        "a page catch of a 5xx, $fail: the generic text and the reference, got {$got['body']}",
        '{"error":"' . FOR_PAGE . '","title":"Fail","code":"server.internal","instance":"urn:fog:request:ID"}' === $json($got)
    );
    $t->check(
        "a page catch of a 5xx, $fail: the log has the reference and the full text",
        $inLog($got) && false !== strpos($got['log'], 'ssh 192.0.2.9: refused')
    );
}
foreach (['another code' => [502, 'Server unreachable.'], 'plain text' => [503, 'Service unavailable']] as $fail => [$status, $text]) {
    $got = problemCgi(__FILE__, 'a page catch', ['PROBE_FAIL' => $fail]);
    $t->check("$status through a catch keeps a safe sentence", 400 === $got['status']
        && ['error' => $text, 'title' => 'Fail'] === json_decode($got['body'], true));
    $got = problemCgi(__FILE__, 'no page catch', [
        'PROBE_FAIL' => $fail, 'PROBE_NODE' => 'host', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'
    ]);
    $t->check("$status through the uncaught handler keeps its status and safe sentence", $status === $got['status']
        && ['error' => $text, 'title' => 'Error'] === json_decode($got['body'], true));
}
$got = problemCgi(__FILE__, 'no page catch', [
    'PROBE_FAIL' => 'busy', 'PROBE_NODE' => 'host', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'
]);
$t->check('an uncaught busy answer keeps its Retry-After header and omits the lock detail', 503 === $got['status']
    && '1' === ($got['headers']['retry-after'] ?? null)
    && ['error' => 'The server is busy', 'title' => 'Error'] === json_decode($got['body'], true));
$got = problemCgi(__FILE__, 'same router text');
$t->check('the exception keeps its own kind when a later router error has the same text',
    'Service unavailable' === $got['body']);

$ids = [];
foreach (['fallback' => '0', 'file' => '1'] as $sink => $file) {
    $marker = "cause-$sink";
    $got = problemCgi(__FILE__, 'correlated write', [
        'PROBE_MARKER' => $marker, 'PROBE_FILE' => $file,
        'HTTP_X_REQUEST_ID' => 'ffffffffffffffffffffffffffffffff'
    ]);
    $body = (array)json_decode($got['body'], true);
    $id = substr((string)($body['instance'] ?? ''), strlen('urn:fog:request:'));
    $ids[] = $id;
    $t->check("$sink: a 400 carries the safe page text and actual database fault", 400 === $got['status']
        && 'Host update failed!' === ($body['error'] ?? null) && 'server.database' === ($body['code'] ?? null));
    $t->check("$sink: the ID belongs to the original write, including its marker",
        1 === preg_match('/^[a-f0-9]{32}$/D', $id)
        && preg_match('/request=' . $id . ' Write ' . $marker . ' [^\r\n]+(?=\r?$)/m', $got['log'], $entry)
        && 0 === preg_match('/[\x00-\x1f\x7f]/', $entry[0])
        && 1 === preg_match('//u', $entry[0]));
    $t->check("$sink: uses the expected sink",
        ('file' === $sink) === (false !== strpos($got['log'], 'Fault file [')));
    foreach (['Earlier operation', 'Cleanup operation'] as $operation) {
        $t->check("$sink: the $operation has its own record under that ID",
            '' !== $id && false !== strpos($got['log'], 'request=' . $id . ' ' . $operation));
    }
}
$t->check('independent requests have distinct server IDs', 2 === count(array_unique($ids)));

// The text of the database driver, outside a transaction and inside one.
foreach (['batch', 'resolver', 'wake', 'mac list', 'transaction'] as $fail) {
    $got = problemCgi(__FILE__, 'a page catch', ['PROBE_FAIL' => $fail]);
    $t->check(
        "a page catch of a refused statement, $fail: the generic text and the reference, got {$got['body']}",
        '{"error":"' . FOR_PAGE . '","title":"Fail","code":"server.database","instance":"urn:fog:request:ID"}' === $json($got)
    );
    $t->check(
        "a page catch of a refused statement, $fail: the log has the reference and the full text",
        $inLog($got) && false !== strpos($got['log'], DRIVER)
    );
    $got = problemCgi(__FILE__, 'no page catch', ['PROBE_FAIL' => $fail, 'PROBE_NODE' => 'host']);
    $t->check(
        "no page catch of a refused statement, $fail: a 500 without its text, got {$got['status']} {$got['body']}",
        500 === $got['status'] && false === strpos($got['body'], 'SQLSTATE') && false !== strpos($got['log'], DRIVER)
    );
}
$got = problemCgi(__FILE__, 'a legacy client');
$t->check(
    "the legacy client: the sentence and the reference, got {$got['body']}",
    FOR_PAGE . ' Reference: ID' === $json($got) && $inLog($got)
);
$got = problemCgi(__FILE__, 'the module status');
$t->check(
    "the module status of the legacy client: the same, got {$got['body']}",
    FOR_PAGE . ' Reference: ID' === $json($got) && $inLog($got)
);
$got = problemCgi(__FILE__, 'refused statements');
$answer = (array)json_decode($got['body'], true);
foreach (['batch', 'resolver', 'wake', 'mac list'] as $what) {
    list($class, $again, $text) = ($answer[$what] ?? []) + ['', false, ''];
    $t->check(
        "a refused statement, $what: a PDOException with the code of the server and no bound value, got $class $text",
        'PDOException' === $class && true === $again
        && false !== strpos($text, DRIVER) && false === strpos($text, 'bound-value')
    );
}
$t->check(
    'the end of a registration: the sentence and the reference, got ' . ($answer['registration'] ?? $got['body']),
    FOR_PAGE . ' Reference: ID' === preg_replace('/[0-9a-f]{32}/', 'ID', (string)($answer['registration'] ?? ''))
    && 'No.' === ($answer['a refusal'] ?? '')
);

// ---- A page that puts the text in a text of its own.
$joined = FOR_PAGE . ' Reference: ID';
foreach (['' => $joined, 'batch' => $joined, 'transaction' => $joined,'no code' => $joined, 'plain text' => 'Service unavailable', 'refused' => 'No <b>such</b> image.'] as $fail => $want) {
    $got = problemCgi(__FILE__, 'a page catch', ['PROBE_FAIL' => $fail, 'PROBE_JOIN' => '1']);
    $t->check(
        "a joined text, $fail: the sentence, got {$got['body']}",
        "Row #2: $want" === $json($got) && (in_array($fail, ['refused', 'plain text'], true) || $inLog($got))
    );
}
$got = problemCgi(__FILE__, 'an import');
list($code, $answer, $warnings) = (array)json_decode($got['body'], true) + [0, [], []];
$text = (string)preg_replace('/[0-9a-f]{32}/', 'ID', (string)($answer['warning'] ?? ''));
$t->check(
    "an import: the row has the sentence and the reference, got $code $text",
    202 === $code && false !== strpos($text, "Row #2: $joined\n") && $inLog($got)
);
$text = (string)preg_replace('/[0-9a-f]{32}/', 'ID', implode("\n", $warnings));
$t->check(
    "an import: an association that fails has them too, got $text",
    "Could not apply hosts: $joined" === $text && false !== strpos($got['log'], 'ssh 192.0.2.9: refused')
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
$got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => 'host', 'PROBE_OPEN' => '1']);
$undone = strpos($got['log'], 'PROBE rolled back');
$saved = strpos($got['log'], 'PROBE saved failed {"error":');
$t->check('no page catch: the open transaction is rolled back', false !== $undone);
$t->check('no page catch: the audit row says that the request failed', false !== $saved);
$t->check('no page catch: in that order, or the audit row is undone too', false !== $undone && $undone < $saved);
$t->check(
    'no page catch: the answer is not a download, got ' . json_encode($got['headers']),
    500 === $got['status'] && !isset($got['headers']['content-disposition'])
);
// The legacy client reads its own answers.
foreach ([['client', ''], ['', 'requestClientInfo'], ['', 'configure'], ['', 'authorize']] as list($node, $sub)) {
    $got = problemCgi(__FILE__, 'no page catch', ['PROBE_NODE' => $node, 'PROBE_SUB' => $sub, 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $t->check("no page catch, the client $node$sub: as before", false === strpos($got['body'], FOR_PAGE . '","title":"Error"'));
}

$t->finish();
