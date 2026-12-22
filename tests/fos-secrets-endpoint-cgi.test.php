<?php
/**
 * service/fossecrets.php sends a secret only to a boot that holds its task's
 * token, from a caller inside FOG_HOSTKEY_ALLOWED_SOURCES (#2607).
 *
 * THE RISK. A secret in a script is readable by every machine that reaches
 * the server. The store keeps the value on the server, and this endpoint is
 * the one reader. A task token comes from status/hostgetkey.php, which is
 * MAC-resolved and open, so the token alone is not a proof: the endpoint
 * applies the source rule of the join password in service/hostinfo.php too.
 *
 * WHAT THIS PINS, by running the real service in a php-cgi child with a real
 * POST body, as tests/report-token-endpoints-cgi.test.php does. The child
 * boots the harness with a fake database that answers the host, the task,
 * the setting and the fosSecrets rows the service really asks for:
 *
 *   - a valid report token, the setting set, the caller inside: the values,
 *     one NAME=BASE64 line each, and every byte of a value survives;
 *   - a valid boot token with the task's MAC, a hostless deploy: the same;
 *   - no token, a wrong token, a malformed token, a boot token with another
 *     MAC: an empty body;
 *   - a valid token with the setting empty, and with the caller outside the
 *     sources: an empty body;
 *   - the token or the MAC in the query string only: an empty body;
 *   - every refusal answers one shape: status 200, no body.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/fos-secrets-endpoint-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\FosSecret;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

// Before boot, so init.php's own default does not take the name: the key
// file lives in a directory this test owns. A child gets the directory from
// its case.
$case = [];
if ('cli' === PHP_SAPI) {
    $keyRoot = sys_get_temp_dir() . '/fog-fossecrets-' . getmypid();
    mkdir($keyRoot . '/secrets', 0700, true);
    file_put_contents(
        $keyRoot . '/secrets/bootpin.key',
        str_repeat('0123456789abcdef', 4) . "\n"
    );
    register_shutdown_function(function () use ($keyRoot) {
        @unlink($keyRoot . '/boot-arm-state.json');
        @unlink($keyRoot . '/secrets/bootpin.key');
        @rmdir($keyRoot . '/secrets');
        @rmdir($keyRoot);
    });
    define('FOG_PKI_DIR', $keyRoot);
} else {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    define('FOG_PKI_DIR', (string)$case['pki']);
}

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';
require __DIR__ . '/lib/boot-arm-table.php';

const FSE_MAC = 'aa:bb:cc:dd:ee:ff';
const FSE_MARK = "\n@@FSE ";
// The report token of the host's task. The task row holds its hash.
const FSE_REPORT = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
// The boot token of a hostless deploy.
const FSE_BOOT = 'c0c1c2c3c4c5c6c7c8c9cacbcccdcecfc0c1c2c3c4c5c6c7c8c9cacbcccdcecf';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('fos-secrets-endpoint');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = [];
    foreach ($manifest['tables']['hosts']['columns'] as $column => $type) {
        $hostRow[$column] = '';
    }
    $hostRow['hostID'] = 12;
    $hostRow['hostName'] = 'lab-12';
    $task = hostlessRow([
        'taskID' => 7,
        'taskHostID' => 12,
        'taskStateID' => TaskState::getProgressState(),
        'taskTypeID' => TaskType::DEPLOY,
        'taskReportTokenHash' => hash('sha256', FSE_REPORT),
    ]);
    // The hostless deploy: no host, the boot token's hash on the row.
    $tasks = [
        8 => hostlessRow([
            'taskID' => 8,
            'taskHostID' => null,
            'taskStateID' => TaskState::getProgressState(),
            'taskMAC' => FSE_MAC,
            'taskTokenHash' => hash('sha256', FSE_BOOT),
        ]),
    ];
    $seen = [];
    $hostless = hostlessResponder($tasks, $seen);
    // The boot-arm columns (#2607): both tasks were armed by the caller's IP
    // before the request, as getTasking() and BootToken::issue() arm them.
    // The release rules have their own test, fos-secrets-release-cgi.
    $armTable = new BootArmTable((string)$case['state']);
    $db->responder = function ($sql, $params) use (
        $case,
        $hostRow,
        $task,
        $hostless,
        $armTable,
        $db
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        $armed = $armTable->answer($sql, $params, $db);
        if (null !== $armed) {
            return $armed;
        }
        if (false !== strpos($sql, 'FROM `globalSettings`')) {
            return [
                [
                    'settingKey' => 'FOG_HOSTKEY_ALLOWED_SOURCES',
                    'settingValue' => (string)$case['sources'],
                ],
            ];
        }
        if (false !== strpos($sql, 'FROM `fosSecrets`')) {
            $rows = [];
            foreach ((array)$case['secrets'] as $name => $sealed) {
                $rows[] = ['fsName' => $name, 'fsValue' => $sealed];
            }
            return $rows;
        }
        if ('boot' === $case['mode']) {
            // A hostless deploy: no MAC belongs to a host.
            if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
                return [];
            }
            return $hostless($sql, $params);
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return ($case['hasTask'] ?? true) ? [['taskID' => 7]] : [];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $task;
        }
        return null;
    };
    $db->nextInsertId = 1;
    // The service answers by echo, so the marker goes out from a shutdown
    // function, after the body.
    register_shutdown_function(function () {
        echo FSE_MARK . json_encode(headers_list()) . "\n";
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/fossecrets.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    // php-cgi answers null to filter_input(INPUT_SERVER), which Apache and
    // FPM do not, so the child reads the same SAPI value from $_SERVER. The
    // source rule is tested without a SAPI in tests/fos-secrets-sources.test.php.
    $src = str_replace(
        "filter_input(INPUT_SERVER, 'REMOTE_ADDR')",
        "\$_SERVER['REMOTE_ADDR']",
        $src
    );
    eval('?>' . $src);
    exit;
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param array $case  mode (report|boot), sources, remote, pki, secrets
 * @param array $post  the posted fields; a null value is not sent
 * @param array $query extra query string fields (the token, in a bad case)
 *
 * @return array body, status and headers of the answer
 */
function fseRun(array $case, array $post, array $query = [])
{
    $body = http_build_query($post);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => http_build_query(
            ['case' => json_encode($case)] + $query
        ),
        'REMOTE_ADDR' => (string)$case['remote'],
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['body' => null, 'status' => 0, 'headers' => []];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, FSE_MARK);
    if (false === $at) {
        return ['body' => null, 'status' => 0, 'headers' => [], 'raw' => $out];
    }
    $head = substr($out, 0, $at);
    $split = preg_split('/\r?\n\r?\n/', $head, 2);
    $headers = (array)json_decode(
        trim(substr($out, $at + strlen(FSE_MARK))),
        true
    );
    $status = 200;
    foreach (explode("\n", (string)($split[0] ?? '')) as $line) {
        if (1 === preg_match('/^Status:\s*(\d+)/i', $line, $m)) {
            $status = (int)$m[1];
        }
    }
    return [
        'body' => (string)($split[1] ?? ''),
        'status' => $status,
        'headers' => $headers,
    ];
}

FogTestHarness::boot('fos-secrets-endpoint-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

// The secrets the fake database holds, sealed the way the page seals them. A
// value with a newline, a quote, a NUL, an equals sign and white space at both
// ends is the point of the format.
$awkward = " lead\n\"quote\" 'q' =eq\0nul trail \t";
$plain = ['SMB_PASS' => 'hunter2', 'API_KEY' => $awkward];
$sealed = [];
foreach ($plain as $name => $value) {
    $sealed[$name] = FosSecret::seal($value);
}
$t->check(
    'the fixture sealed every value',
    !in_array(null, $sealed, true)
);
$expectBody = FosSecret::wireLine('API_KEY', $awkward)
    . FosSecret::wireLine('SMB_PASS', 'hunter2');

// Task 7 (the host's) and task 8 (hostless) are armed by the caller's IP.
$stateFile = FOG_PKI_DIR . '/boot-arm-state.json';
$armTable = new BootArmTable($stateFile);
$armTable->addTask(7, '10.1.2.3');
$armTable->addTask(8, '10.1.2.3');

$base = [
    'mode' => 'report',
    'sources' => '10.0.0.0/8',
    'remote' => '10.1.2.3',
    'pki' => FOG_PKI_DIR,
    'secrets' => $sealed,
    'state' => $stateFile,
];

// --- valid ----------------------------------------------------------------------
$run = fseRun($base, ['mac' => FSE_MAC, 'fogreporttoken' => FSE_REPORT]);
$t->check(
    'a valid report token, the setting set, the caller inside: the values',
    $expectBody === $run['body'] && 200 === $run['status']
);
$lines = array_filter(
    explode("\n", (string)$run['body']),
    function (string $line): bool {
        return '' !== $line;
    }
);
$decoded = [];
foreach ($lines as $line) {
    $at = strpos($line, '=');
    $decoded[substr($line, 0, $at)] = base64_decode(substr($line, $at + 1), true);
}
ksort($plain);
$t->check(
    'the reply decodes to the exact bytes of each value, NUL and white space too',
    $decoded === $plain
);
$t->check(
    'the reply is marked no-store',
    in_array('Cache-Control: no-store', (array)$run['headers'], true)
);
$run = fseRun(
    ['mode' => 'boot'] + $base,
    ['mac' => FSE_MAC, 'fogtoken' => FSE_BOOT]
);
$t->check(
    'a valid boot token with the task MAC (a hostless deploy): the values',
    $expectBody === $run['body']
);

// --- refused: one shape ---------------------------------------------------------
$refused = [
    'no token' => [$base, ['mac' => FSE_MAC], []],
    'an empty token' => [$base, ['mac' => FSE_MAC, 'fogreporttoken' => ''], []],
    'a wrong report token' => [
        $base,
        ['mac' => FSE_MAC, 'fogreporttoken' => str_repeat('0', 64)],
        [],
    ],
    'a report token that is not hex' => [
        $base,
        ['mac' => FSE_MAC, 'fogreporttoken' => str_repeat('z', 64)],
        [],
    ],
    'a wrong boot token' => [
        ['mode' => 'boot'] + $base,
        ['mac' => FSE_MAC, 'fogtoken' => str_repeat('0', 64)],
        [],
    ],
    'a valid boot token with another MAC' => [
        ['mode' => 'boot'] + $base,
        ['mac' => '11:22:33:44:55:66', 'fogtoken' => FSE_BOOT],
        [],
    ],
    'a valid token and no MAC' => [
        $base,
        ['fogreporttoken' => FSE_REPORT],
        [],
    ],
    'a valid token, the setting empty' => [
        ['sources' => ''] + $base,
        ['mac' => FSE_MAC, 'fogreporttoken' => FSE_REPORT],
        [],
    ],
    'a valid boot token, the setting empty' => [
        ['sources' => '', 'mode' => 'boot'] + $base,
        ['mac' => FSE_MAC, 'fogtoken' => FSE_BOOT],
        [],
    ],
    // Inside, outside and no address: tests/fos-secrets-sources.test.php.
    'a report token of a task that is no longer active' => [
        ['hasTask' => false] + $base,
        ['mac' => FSE_MAC, 'fogreporttoken' => FSE_REPORT],
        [],
    ],
    'the report token in the query string only' => [
        $base,
        ['mac' => FSE_MAC],
        ['fogreporttoken' => FSE_REPORT],
    ],
    'the boot token in the query string only' => [
        ['mode' => 'boot'] + $base,
        ['mac' => FSE_MAC],
        ['fogtoken' => FSE_BOOT],
    ],
    'the MAC in the query string only' => [
        $base,
        ['fogreporttoken' => FSE_REPORT],
        ['mac' => FSE_MAC],
    ],
];
foreach ($refused as $what => $spec) {
    $run = fseRun($spec[0], $spec[1], $spec[2]);
    $t->check(
        "$what: status 200 and an empty body",
        null !== $run['body'] && '' === $run['body'] && 200 === $run['status']
    );
}

$t->finish();
