<?php
/**
 * service/perftest.php and service/secureboot.report.php write only for a
 * post that carries the report token of the host's task (#2549).
 *
 * THE RISK. Neither endpoint has a credential FOS could present, so before
 * #2549 anyone who knew a MAC could write a host's Performance Test row or
 * its Secure Boot enrollment while the host had the matching task. Now the
 * post must carry the token hostinfo.php minted for that task.
 *
 * WHAT THIS PINS, by running each real service in a php-cgi child with a real
 * POST body, as tests/firmware-endpoint-cgi.test.php does. The child boots
 * the harness with a fake database that answers the host, MAC and task
 * lookups the service really sends and records every write:
 *
 *   - a post with the valid token writes as before: one hostPerfTests row,
 *     or the hosts UPDATE of the enrollment;
 *   - no token, an empty, wrong or non-hex token, another host's token, an
 *     earlier boot's token, and a task with no token issued: no write.
 *     Another host's token is the valid token of host 13's task in progress
 *     (otherHostReportRows(), which the fake database answers), posted with
 *     host 12's MAC.
 *     perftest.php answers the reason as plain text, and
 *     secureboot.report.php answers ##notoken;
 *   - the refusal order: the existing host and task refusals come first,
 *     with the same answers as before. An unknown MAC answers ##unknownhost,
 *     a host with no enrollment task answers ##notasking, and perftest.php
 *     answers its no-task reason, with no token sent.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/report-token-endpoints-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const RTE_MAC = 'aa:bb:cc:dd:ee:ff';
const RTE_MARK = "\n@@RTE ";
// The report token of the host's task. The task row holds its hash.
const RTE_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('report-token-endpoints');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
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
        'taskTypeID' => $case['type'],
        'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', RTE_TOKEN),
    ]);
    // Every write the service sends: [table, params].
    $writes = [];
    $db->responder = function ($sql, $params) use (
        $case,
        $hostRow,
        $task,
        &$writes
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        // The second host and its task, before host 12's rows.
        $other = otherHostReportRows($sql, (array)$params, $case['type']);
        if (null !== $other) {
            return $other;
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return $case['known'] ? [['hmHostID' => 12]] : [];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return $case['hasTask'] ? [['taskID' => 7]] : [];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $task;
        }
        // hookEvents rows are the hook registry's own bookkeeping.
        if (preg_match('/^(INSERT INTO|UPDATE) `(\w+)`/', $sql, $m)
            && 'hookEvents' !== $m[2]
        ) {
            $writes[] = [$m[2], $params];
        }
        return null;
    };
    $db->nextInsertId = 1;
    // The services call exit, so the marker goes out from a shutdown function.
    register_shutdown_function(function () use (&$writes) {
        echo RTE_MARK . json_encode($writes) . "\n";
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/' . $case['service']
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * Runs one post in a php-cgi child.
 *
 * @param string $service the file under service/
 * @param array  $case    the fake database: known, hasTask, type, reportHash
 * @param array  $post    the posted fields; a null value is not sent
 *
 * @return array body (the response body before the marker) and writes
 */
function rteRun($service, array $case, array $post)
{
    $case = array_merge(
        [
            'service' => $service,
            'known' => true,
            'hasTask' => true,
            'type' => 'perftest.php' === $service
                ? TaskType::PERF_TEST
                : TaskType::ENROLL_SECUREBOOT,
        ],
        $case
    );
    $body = http_build_query($post);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=' . rawurlencode(json_encode($case)),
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
        return ['body' => 'spawn failed', 'writes' => null];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, RTE_MARK);
    if (false === $at) {
        return ['body' => $out, 'writes' => null];
    }
    $head = substr($out, 0, $at);
    $split = preg_split('/\r?\n\r?\n/', $head, 2);
    return [
        'body' => trim((string)($split[1] ?? $head)),
        'writes' => json_decode(trim(substr($out, $at + strlen(RTE_MARK))), true),
    ];
}

/**
 * A Performance Test report FOS could have sent.
 *
 * @param array $over the fields to replace; null drops one
 *
 * @return array
 */
function rtePerf(array $over = [])
{
    return array_merge(
        [
            'mac' => RTE_MAC,
            'disk' => '/dev/nvme0n1',
            'diskmbps' => '1800',
            'netmbps' => '110',
            'cpumbps' => '650',
            'ratio' => '250',
            'format' => 'zstd',
            'sample' => base64_encode('win11/d1p2.img'),
            'bottleneck' => 'network',
            'kernel' => '6.18.59',
            'initversion' => '20261027',
            'fogreporttoken' => RTE_TOKEN,
        ],
        $over
    );
}

/**
 * A Secure Boot enrollment report FOS could have sent.
 *
 * @param array $over the fields to replace; null drops one
 *
 * @return array
 */
function rteSb(array $over = [])
{
    return array_merge(
        [
            'mac' => RTE_MAC,
            'result' => 'db',
            'cert' => str_repeat('ab', 32),
            'fogreporttoken' => RTE_TOKEN,
        ],
        $over
    );
}

FogTestHarness::boot('report-token-endpoints-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

$badTokens = [
    'no report token' => [[], ['fogreporttoken' => null]],
    'an empty report token' => [[], ['fogreporttoken' => '']],
    'a wrong report token' => [[], ['fogreporttoken' => str_repeat('0', 64)]],
    'a report token that is not hex' => [[], ['fogreporttoken' => str_repeat('z', 64)]],
    'uppercase hex of the right token' => [[], ['fogreporttoken' => strtoupper(RTE_TOKEN)]],
    // Host 13's valid token, for its own task in progress, posted with host
    // 12's MAC.
    'another host\'s report token' => [[], ['fogreporttoken' => OTHER_HOST_REPORT_TOKEN]],
    // A later hostinfo.php call replaced the hash.
    'the report token of an earlier boot' => [
        ['reportHash' => hash('sha256', str_repeat('c', 64))],
        [],
    ],
    'a task with no report token issued' => [['reportHash' => ''], []],
];

// --- perftest.php ---------------------------------------------------------------
$run = rteRun('perftest.php', [], rtePerf());
$t->check(
    'perftest: a post with the valid token answers ## and writes one hostPerfTests row',
    '##' === $run['body']
    && is_array($run['writes']) && 1 === count($run['writes'])
    && 'hostPerfTests' === $run['writes'][0][0]
);
foreach ($badTokens as $what => $spec) {
    $run = rteRun('perftest.php', $spec[0], rtePerf($spec[1]));
    $t->check(
        "perftest: $what writes nothing and answers a reason",
        is_array($run['writes']) && [] === $run['writes']
        && (
            0 === strpos((string)$run['body'], 'The report token')
            || 'No report token was issued for this task' === $run['body']
        )
    );
}
// The order: the existing refusals answer first, with no token sent.
$run = rteRun('perftest.php', ['hasTask' => false], rtePerf(['fogreporttoken' => null]));
$t->check(
    'perftest: a host with no task and no token gets the no-task reason',
    'No active Performance Test task for this host' === $run['body']
    && [] === $run['writes']
);
$run = rteRun('perftest.php', ['type' => TaskType::DEPLOY], rtePerf(['fogreporttoken' => null]));
$t->check(
    'perftest: a host with another task and no token gets the no-task reason',
    'No active Performance Test task for this host' === $run['body']
    && [] === $run['writes']
);
$run = rteRun('perftest.php', [], rtePerf(['diskmbps' => 'abc', 'fogreporttoken' => null]));
$t->check(
    'perftest: a bad field and no token gets the field reason',
    'Invalid field: diskmbps' === $run['body'] && [] === $run['writes']
);
$run = rteRun('perftest.php', ['known' => false], rtePerf(['fogreporttoken' => null]));
$t->check(
    'perftest: an unknown MAC and no token writes nothing and is not the token reason',
    [] === $run['writes'] && false === strpos((string)$run['body'], 'report token')
);

// --- secureboot.report.php ---------------------------------------------------------
$run = rteRun('secureboot.report.php', [], rteSb());
$t->check(
    'secureboot: a post with the valid token answers ##ok and updates the host',
    '##ok' === $run['body']
    && is_array($run['writes']) && 1 === count($run['writes'])
    && 'hosts' === $run['writes'][0][0]
);
foreach ($badTokens as $what => $spec) {
    $run = rteRun('secureboot.report.php', $spec[0], rteSb($spec[1]));
    $t->check(
        "secureboot: $what writes nothing and answers ##notoken",
        '##notoken' === $run['body']
        && is_array($run['writes']) && [] === $run['writes']
    );
}
// The order: unknownhost, then notasking, then notoken, then badresult.
$run = rteRun('secureboot.report.php', ['known' => false], rteSb(['fogreporttoken' => null]));
$t->check(
    'secureboot: an unknown MAC with no token answers ##unknownhost',
    '##unknownhost' === $run['body'] && [] === $run['writes']
);
$run = rteRun('secureboot.report.php', ['hasTask' => false], rteSb(['fogreporttoken' => null]));
$t->check(
    'secureboot: a host with no task and no token answers ##notasking, not ##notoken',
    '##notasking' === $run['body'] && [] === $run['writes']
);
$run = rteRun(
    'secureboot.report.php',
    ['type' => TaskType::DEPLOY],
    rteSb(['fogreporttoken' => null])
);
$t->check(
    'secureboot: a host with another task and no token answers ##notasking',
    '##notasking' === $run['body'] && [] === $run['writes']
);
$run = rteRun('secureboot.report.php', [], rteSb(['result' => 'nope', 'fogreporttoken' => null]));
$t->check(
    'secureboot: a bad result with no token answers ##notoken first',
    '##notoken' === $run['body'] && [] === $run['writes']
);
$run = rteRun('secureboot.report.php', [], rteSb(['result' => 'nope']));
$t->check(
    'secureboot: a bad result with the valid token still answers ##badresult',
    '##badresult' === $run['body'] && [] === $run['writes']
);
$run = rteRun('secureboot.report.php', [], rteSb(['cert' => 'x']));
$t->check(
    'secureboot: a bad cert with the valid token still answers ##badcert',
    '##badcert' === $run['body'] && [] === $run['writes']
);

$t->finish();
