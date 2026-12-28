<?php
/**
 * service/firmware-cache.php sends a cached file byte for byte, and a 404
 * with an empty body to any caller without a Firmware Update task (#2465).
 *
 * THE RISK. base.inc.php buffers every response through
 * Initiator::sanitizeOutput(), which collapses whitespace. A CAB or the
 * metadata that passes through it changes, and FOS then refuses the
 * signature or the hash. firmware.php answers `##` on every path; this
 * endpoint must never. tests/firmware-cache.test.php drives the rules. This
 * test runs the real service.
 *
 * WHAT THIS PINS, by running the real service/firmware-cache.php in a
 * php-cgi child, as tests/firmware-endpoint-cgi.test.php does. The child
 * boots the harness with a fake database that answers the host, MAC and task
 * lookups the service really sends, opens the same sanitizing buffer
 * base.inc.php opens, and points FOG_BASE_DIR at a temp directory that holds
 * a cached CAB and a fresh metadata pair. Nothing is fetched: every case
 * either fails the gate or finds its file cached.
 *   - no MAC, an unknown MAC, a host with no task, a Firmware Inventory task,
 *     a Disk Diagnostics task, a bad file name, and mac=0 with the real MAC
 *     in a POST body: status 404, empty body.
 *   - the cached CAB and the cached metadata, for a host with a Firmware
 *     Update task in progress: status 200, application/octet-stream, the
 *     right Content-Length, and the body equal to the file byte for byte,
 *     with its `##` and its whitespace untouched.
 *   - the cached CAB for a Secure Boot dbx Update task in progress (ttID 32):
 *     status 200 and the same bytes (#2489).
 *
 * php-cgi is required. Without it this test FAILS rather than skips.
 *
 * Usage: php tests/firmware-cache-endpoint-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/firmware-task-fixture.php';

const FCE_MAC = '52:54:00:24:57:01';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    // Before the harness boots, so init.php keeps this base directory.
    define('FOG_BASE_DIR', (string)$case['base']);
    FogTestHarness::boot('firmware-cache-endpoint');
    $db = FogTestHarness::fakeDb();
    $taskResponder = firmwareTaskResponder(FCE_MAC, function () use ($case) {
        return $case;
    });
    // The approval setting and the decision rows (#2457, phase 3). The case
    // names them: 'mode' (default off) and 'decisions' (fdCab, fdSha256,
    // fdState rows, default none).
    $db->responder = function ($sql, $params) use ($taskResponder, $case) {
        $flat = (string)preg_replace('/\s+/', ' ', $sql);
        if (false !== strpos($flat, 'FROM `globalSettings`')) {
            return [[
                'settingKey' => 'FOG_FIRMWARE_APPROVAL',
                'settingValue' => $case['mode'] ?? 'off',
            ]];
        }
        if (false !== strpos($flat, 'FROM `firmwareDecision`')) {
            return array_values(array_filter(
                (array)($case['decisions'] ?? []),
                function ($row) use ($params) {
                    return $row['fdSha256'] === ($params[':sha'] ?? null);
                }
            ));
        }
        return $taskResponder($sql, $params);
    };
    \FOG\Base\FOGBase::$settingsCacheTTL = 0;
    // The buffer base.inc.php opens, which the service must close.
    ob_start(['Initiator', 'sanitizeOutput']);
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/firmware-cache.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param string $bin   the php-cgi binary
 * @param array  $case  the fake database: base, hasTask, state, type
 * @param array  $query mac, file, sha256
 * @param array  $post  a form body; empty sends a GET
 *
 * @return array status, headers (lowercase name => value), body
 */
function fceRun($bin, array $case, array $query, array $post = [])
{
    $case = array_merge(
        [
            'hasTask' => true,
            'state' => TaskState::getProgressState(),
            'type' => TaskType::FIRMWARE_UPDATE,
        ],
        $case
    );
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => http_build_query(
            ['case' => json_encode($case)] + $query
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $body = http_build_query($post);
    if ([] !== $post) {
        $env['REQUEST_METHOD'] = 'POST';
        $env['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $env['CONTENT_LENGTH'] = (string)strlen($body);
    }
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['status' => 0, 'headers' => [], 'body' => 'spawn failed'];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $split = strpos($out, "\r\n\r\n");
    if (false === $split) {
        return ['status' => 0, 'headers' => [], 'body' => $out];
    }
    $headers = [];
    foreach (explode("\r\n", substr($out, 0, $split)) as $line) {
        $pair = explode(':', $line, 2);
        if (2 === count($pair)) {
            $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
        }
    }
    $status = 200;
    if (isset($headers['status'])) {
        $status = (int)$headers['status'];
    }
    return [
        'status' => $status,
        'headers' => $headers,
        'body' => substr($out, $split + 4),
    ];
}

FogTestHarness::boot('firmware-cache-endpoint-cgi-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

$bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if ('' === $bin) {
    // Required, not optional: the byte-for-byte answer is the point.
    fwrite(STDERR, "FAIL: no php-cgi binary, so the endpoint cases cannot run\n");
    exit(1);
}

$service = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/firmware-cache.php'
);
$t->check(
    'the service is a machine request that boots through the web boot file',
    false !== strpos($service, "define('FOG_MACHINE_REQUEST', true);")
        && 1 === substr_count($service, "require '../commons/base.inc.php';")
);
// The code without its comments, which name `##` to say it is never sent.
$code = '';
foreach (token_get_all($service) as $token) {
    if (is_array($token)
        && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)
    ) {
        continue;
    }
    $code .= is_array($token) ? $token[1] : $token;
}
$t->check(
    'the service reads a boot proof only from the metadata POST body',
    1 === substr_count($code, "filter_input(INPUT_POST, \\FOG\\TaskHandling\\BootToken::FIELD)")
        && 1 !== preg_match('/fogtoken|\$_REQUEST|\$_POST|\$_GET/', $code)
        && false !== strpos($code, 'openMaintenanceMetadata(')
);
$t->check(
    'the service code has no echo, no print and no ##: the open file is the body',
    1 !== preg_match('/\becho\b|\bprint\b|##/', $code)
        && 1 === substr_count($code, 'fpassthru($fh);')
);

// The base directory the child's FOG_BASE_DIR points at.
$base = sys_get_temp_dir() . '/fce-' . getmypid();
$dir = $base . '/firmware';
mkdir($dir, 0700, true);
// The child's init.php also makes FOG_BASE_DIR/sessions.
register_shutdown_function(function () use ($base, $dir) {
    foreach ([$dir, $base . '/sessions'] as $sub) {
        foreach ((array)@scandir($sub) as $f) {
            if (is_file($sub . '/' . $f)) {
                @unlink($sub . '/' . $f);
            }
        }
        @rmdir($sub);
    }
    @rmdir($base);
});
// Every byte sanitizeOutput() would touch: runs of spaces, tabs, CR LF,
// a NUL, high bytes, and `##`.
$cab = "MSCF\x00\x00##\n  \t\t  \r\n\r\n" . str_repeat("\xff\x00  ##  \n", 200)
    . random_bytes(4096) . "\n\n\n   ";
$name = '3f1c9e-KIOXIA_AGGA4104.cab';
file_put_contents($dir . '/' . $name, $cab);
$sha = hash('sha256', $cab);
$xml = "(\xb5/\xfd  \n\n##" . random_bytes(512);
$jcat = "JCAT  \n\t{}\n";
file_put_contents($dir . '/firmware.xml.zst', $xml);
file_put_contents($dir . '/firmware.xml.zst.jcat', $jcat);

$good = ['mac' => FCE_MAC, 'file' => $name, 'sha256' => $sha];
$notFound = [
    'no MAC' => [[], ['file' => $name, 'sha256' => $sha]],
    'an unknown MAC' => [[], ['mac' => '52:54:00:99:99:99'] + $good],
    'a host with no task' => [['hasTask' => false], $good],
    'a Firmware Inventory task' => [['type' => TaskType::FIRMWARE_INVENTORY], $good],
    'a Disk Diagnostics task' => [['type' => TaskType::DISK_DIAGNOSTICS], $good],
    'a queued Firmware Update task' => [['state' => TaskState::getQueuedState()], $good],
    'a bad file name' => [[], ['file' => '../firmware/' . $name] + $good],
];
foreach ($notFound as $what => list($case, $query)) {
    $run = fceRun($bin, ['base' => $base] + $case, $query);
    $t->check(
        "$what: status 404 and an empty body",
        404 === $run['status'] && '' === $run['body']
    );
}
// getHostItem() reads the request's own `mac` when its argument is falsy,
// and '0' is falsy in PHP. So mac=0 must not let a POSTed MAC through.
$run = fceRun($bin, ['base' => $base], ['mac' => '0'] + $good, ['mac' => FCE_MAC]);
$t->check(
    'mac=0 in the query and the real MAC in a POST body: status 404 and an empty body',
    404 === $run['status'] && '' === $run['body']
);

$run = fceRun($bin, ['base' => $base], $good);
$t->check(
    'the cached CAB: status 200, application/octet-stream, its Content-Length',
    200 === $run['status']
        && 'application/octet-stream' === ($run['headers']['content-type'] ?? '')
        && (string)strlen($cab) === ($run['headers']['content-length'] ?? '')
);
$t->check(
    'and the body is the file byte for byte: no ## added, no whitespace changed',
    $cab === $run['body']
);
// Firmware approval (#2457, phase 3), through the real service: the gate
// reads the decision rows by the CAB name and SHA-256 of the request. The
// CAB is in the cache, so a refusal is the gate and not a missing file.
$row = function ($state) use ($good) {
    return ['fdCab' => $good['file'], 'fdSha256' => $good['sha256'], 'fdState' => $state];
};
foreach ([
    'off with an excluded row' => [['mode' => 'off', 'decisions' => [$row('excluded')]], 404],
    'required with an excluded row' => [['mode' => 'required', 'decisions' => [$row('excluded')]], 404],
    'required with no decision row' => [['mode' => 'required'], 404],
    'a stored value that is not off or required, with no decision row' => [['mode' => 'maybe'], 404],
    'required with an approved row' => [['mode' => 'required', 'decisions' => [$row('approved')]], 200],
    'off with no decision row' => [['mode' => 'off'], 200],
    // The firmware policy of the host's hardware model (#2651, ADR 0057),
    // for an automatic host (manual 0) and a pinned one (manual 1).
    'model policy none, off, approved row, an automatic host' => [['mode' => 'off', 'firmwarePolicy' => 'none', 'manual' => 0, 'decisions' => [$row('approved')]], 404],
    'model policy none, off, approved row, a pinned host' => [['mode' => 'off', 'firmwarePolicy' => 'none', 'manual' => 1, 'decisions' => [$row('approved')]], 404],
    'model policy required, off, no decision row, an automatic host' => [['mode' => 'off', 'firmwarePolicy' => 'required', 'manual' => 0], 404],
    'model policy required, off, no decision row, a pinned host' => [['mode' => 'off', 'firmwarePolicy' => 'required', 'manual' => 1], 404],
    'model policy off, required, an approved row' => [['mode' => 'required', 'firmwarePolicy' => 'off', 'decisions' => [$row('approved')]], 200],
    'model policy off, required, no decision row (cannot loosen)' => [['mode' => 'required', 'firmwarePolicy' => 'off'], 404],
] as $what => list($over, $status)) {
    $run = fceRun($bin, ['base' => $base] + $over, $good);
    $t->check(
        "approval, $what: status $status" . (404 === $status ? ' and an empty body' : ''),
        $status === $run['status'] && (200 === $status || '' === $run['body'])
    );
}
$run = fceRun(
    $bin,
    ['base' => $base, 'type' => TaskType::DBX_UPDATE, 'mode' => 'required', 'decisions' => [$row('excluded')]],
    $good
);
$t->check(
    'approval: a dbx task gets the CAB whatever the decision rows say',
    200 === $run['status'] && $cab === $run['body']
);
// A Secure Boot dbx Update task in progress is served the same cached file (#2489).
$run = fceRun($bin, ['base' => $base, 'type' => TaskType::DBX_UPDATE], $good);
$t->check(
    'a Secure Boot dbx Update task: status 200 and the body is the cached CAB byte for byte',
    200 === $run['status'] && $cab === $run['body']
);
foreach (['firmware.xml.zst' => $xml, 'firmware.xml.zst.jcat' => $jcat] as $file => $bytes) {
    $run = fceRun($bin, ['base' => $base], ['mac' => FCE_MAC, 'file' => $file]);
    $t->check(
        "the cached $file is sent byte for byte with its Content-Length",
        200 === $run['status']
            && $bytes === $run['body']
            && (string)strlen($bytes) === ($run['headers']['content-length'] ?? '')
    );
}

$t->finish();
