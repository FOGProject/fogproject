<?php
/**
 * service/progress.php records a capture's partition size only for a post
 * that carries the report token of the host's task (#2549).
 *
 * THE RISK. progress.php has no credential FOS could present. Field 7 of the
 * status line is a partition size, which ends up in the image record (#4188),
 * so anyone who knew a MAC could write text into the image that the host was
 * capturing.
 *
 * WHAT THIS PINS, by running the real service in a php-cgi child with a real
 * POST body, as tests/report-token-endpoints-cgi.test.php does:
 *
 *   - a capture post with the valid token saves the progress fields and
 *     appends the partition size to the sizes on the task;
 *   - no token, a wrong token, another host's token, an earlier boot's token,
 *     and a task with no token issued: the progress fields are still saved,
 *     and no partition size is written. A FOS that does not send the token keeps
 *     showing progress;
 *   - a deploy writes no partition size, token or not;
 *   - a type that an administrator made does as its Kernel Arguments say
 *     (#3759).
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/progress-report-token-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const PRT_MAC = 'aa:bb:cc:dd:ee:ff';
const PRT_MARK = "\n@@PRT ";
const PRT_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
const PRT_SIZE = '47458910208';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('progress-report-token');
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
        'taskTokenHash' => '',
        'taskStateID' => TaskState::getProgressState(),
        'taskTypeID' => $case['type'],
        'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', PRT_TOKEN),
    ]);
    // Every write the service sends: [table, params].
    $writes = [];
    $db->responder = function ($sql, $params) use (
        $db,
        $case,
        $hostRow,
        $task,
        &$writes
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        $other = otherHostReportRows($sql, (array)$params, $case['type']);
        if (null !== $other) {
            return $other;
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return [['taskID' => 7]];
        }
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            return $task;
        }
        if (0 === strpos($sql, 'SELECT `taskTypes`.*')) {
            return [
                'ttID' => $case['type'],
                'ttName' => 'type',
                'ttIcon' => 'hdd',
                'ttKernelArgs' => $case['args'] ?? '',
            ];
        }
        if (0 === strpos($sql, 'SELECT `images`.*')) {
            return ['imageID' => 5, 'imageName' => 'win11-base', 'imageSize' => ''];
        }
        $db->affected = 0;
        if (preg_match('/^(INSERT INTO|UPDATE) `(\w+)`/', $sql, $m)
            && 'hookEvents' !== $m[2]
        ) {
            $writes[] = [$m[2], $params];
            // The task takes the size: it is not in its list yet.
            $db->affected = (int)(false !== strpos($sql, '`taskCapturedSize` = CONCAT('));
        }
        return null;
    };
    $db->nextInsertId = 1;
    register_shutdown_function(function () use (&$writes) {
        echo PRT_MARK . json_encode($writes) . "\n";
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/progress.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * Runs one post in a php-cgi child.
 *
 * @param array $case the fake database: type, args, reportHash
 * @param array $post the posted fields; a null value is not sent
 *
 * @return array|null the tables written, in order, or null when the child failed
 */
function prtRun(array $case, array $post)
{
    $case = array_merge(['type' => TaskType::CAPTURE], $case);
    $post = array_filter(
        array_merge(
            [
                'mac' => PRT_MAC,
                'status' => base64_encode(
                    '108.53MB/min@00:01:23@00:04:17@12.50 GiB@44.20 GiB@ 28.28@'
                    . PRT_SIZE
                ),
                'fogreporttoken' => PRT_TOKEN,
            ],
            $post
        ),
        function ($v) {
            return null !== $v;
        }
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
        return null;
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, PRT_MARK);
    if (false === $at) {
        return null;
    }
    $writes = json_decode(trim(substr($out, $at + strlen(PRT_MARK))), true);
    return [
        'tables' => array_column((array)$writes, 0),
        'json' => json_encode($writes),
    ];
}

FogTestHarness::boot('progress-report-token-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

$run = prtRun([], []);
$t->check(
    'a capture with the valid token saves the progress and the partition size',
    null !== $run
    && ['tasks', 'tasks'] === $run['tables']
    && false !== strpos($run['json'], PRT_SIZE)
);
// The bare size, and no other column: the list is put together by the
// UPDATE, not from a list this request read earlier (#4085).
$t->check(
    'the write of the size carries only the reported size and the task',
    null !== $run
    && false !== strpos(
        $run['json'],
        '["tasks",{":size":"' . PRT_SIZE . '",":entry":"' . PRT_SIZE . '",":id":7}]'
    )
);

$bad = [
    'no report token' => [[], ['fogreporttoken' => null]],
    'a wrong report token' => [[], ['fogreporttoken' => str_repeat('0', 64)]],
    'another host\'s report token' => [[], ['fogreporttoken' => OTHER_HOST_REPORT_TOKEN]],
    'the report token of an earlier boot' => [
        ['reportHash' => hash('sha256', str_repeat('c', 64))],
        [],
    ],
    'a task with no report token issued' => [['reportHash' => ''], []],
];
foreach ($bad as $what => $spec) {
    $run = prtRun($spec[0], $spec[1]);
    $t->check(
        "a capture with $what saves the progress and not the partition size",
        null !== $run && ['tasks'] === $run['tables']
    );
}

$run = prtRun(['type' => TaskType::DEPLOY], []);
$t->check(
    'a deploy with the valid token never writes the image',
    null !== $run && ['tasks'] === $run['tables']
);

$run = prtRun(['type' => 101, 'args' => 'type=up my=arg'], []);
$t->check(
    'a custom type=up with the valid token saves the partition size',
    null !== $run
    && ['tasks', 'tasks'] === $run['tables']
    && false !== strpos($run['json'], PRT_SIZE)
);
$run = prtRun(['type' => 101, 'args' => 'type=up my=arg'], ['fogreporttoken' => null]);
$t->check(
    'a custom type=up with no report token does not',
    null !== $run && ['tasks'] === $run['tables']
);
$run = prtRun(['type' => 102, 'args' => 'type=down my=arg'], []);
$t->check(
    'a custom type=down never writes the image',
    null !== $run && ['tasks'] === $run['tables']
);

$t->finish();
