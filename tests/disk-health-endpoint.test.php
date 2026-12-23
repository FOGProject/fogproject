<?php
/**
 * service/diskhealth.php accepts a disk health report only from a host that
 * is running a task that may report one, and always answers `##` (#2354).
 *
 * THE RISK. The endpoint has no credential: FOS cannot present one. What
 * stops a stranger adding rows is the rule set in HostDiskHealth::refusal()
 * and the strict field checks. FOS retries on any body but `##`, and a
 * different body for a refusal would tell a caller which MACs have a task in
 * flight. So every path answers the same bytes.
 *
 * WHAT THIS PINS, by running the real service/diskhealth.php in a php-cgi
 * child with a real POST body, as tests/task-error-multicast-session.test.php
 * does. The child boots the harness with a fake database that answers the
 * host, MAC and task lookups the service really sends, then runs the
 * service's own source (its one `require` of the web boot file is the only
 * thing left out, and a check below pins that this is that line):
 *
 *   - a Disk Diagnostics task, each deploy type and each capture type, in
 *     progress, with the matching source: one row, with the host and task ids the server
 *     resolved. A posted hostID, taskID, fogtoken and date are ignored.
 *   - an unknown MAC, no task, a queued task, a checked-in task that has
 *     not started: no row.
 *   - the Performance Test, a wipe, a debug task: no row.
 *   - a source that does not fit the task type: no row.
 *   - the 17th disk of one task: no row. The 16th is stored.
 *   - a bad field: no row.
 *   - the report token (#2549): every accepted report carries the token
 *     whose hash the task holds. No token, an empty, wrong or non-hex token,
 *     another host's token, an earlier boot's token, and a task with no
 *     token issued: no row. Another host's token is the valid token of host
 *     13's task in progress (otherHostReportRows(), which the fake database
 *     answers), posted with host 12's MAC.
 *   - the response, headers and body, is byte-equal on every path.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/disk-health-endpoint.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const DHE_MAC = 'aa:bb:cc:dd:ee:ff';
const DHE_MARK = "\n@@DHE ";
// The report token of the host's task (#2549). The task row holds its hash.
const DHE_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    // The log directory is the test's own, defined before the harness boots
    // so its constant wins. The harness removes its own temp directory in a
    // shutdown function that runs before the probe below would read it.
    $logRoot = sys_get_temp_dir() . '/dhe-log-' . getmypid();
    @mkdir($logRoot, 0700, true);
    define('FOG_LOG_DIR', $logRoot);
    FogTestHarness::boot('disk-health-endpoint');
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
        'taskStateID' => $case['state'],
        'taskTypeID' => $case['type'],
        'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', DHE_TOKEN),
    ]);
    $inserts = [];
    // Both places a log line could go: the fault log directory, which
    // FOGBase::logFault() writes when it exists, and PHP's own error log,
    // which it falls back to. Both start empty.
    $faultDir = rtrim(FOG_LOG_DIR, '/') . '/'
        . (new \ReflectionClassConstant(
            \FOG\Base\FOGBase::class,
            'FAULT_LOG_SUBDIR'
        ))->getValue();
    @mkdir($faultDir, 0700, true);
    $errorLog = rtrim(FOG_LOG_DIR, '/') . '/php-error.log';
    ini_set('error_log', $errorLog);
    $db->responder = function ($sql, $params) use (
        $case,
        $hostRow,
        $task,
        &$inserts
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        // The second host and its task (#2549), before host 12's rows.
        $other = otherHostReportRows($sql, (array)$params, $case['type']);
        if (null !== $other) {
            return $other;
        }
        if (!empty($case['boom'])
            && false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')
        ) {
            throw new \RuntimeException('the database went away');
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
        if (false !== strpos($sql, 'FROM `hostDiskHealth`')
            && false !== strpos($sql, 'COUNT(*)')
        ) {
            if (!empty($case['boomCount'])) {
                throw new \RuntimeException('the count failed');
            }
            return ['c' => $case['existing']];
        }
        if (0 === strpos($sql, 'INSERT INTO `hostDiskHealth`')) {
            $inserts[] = $params;
        }
        return null;
    };
    $db->nextInsertId = 1;
    // Queued behind the service's own shutdown function, which sends the
    // answer, so the marker follows the response and never joins it.
    register_shutdown_function(function () use (&$inserts, $faultDir, $errorLog) {
        register_shutdown_function(function () use (&$inserts, $faultDir, $errorLog) {
            clearstatcache();
            $logged = is_file($errorLog) ? (int)filesize($errorLog) : 0;
            foreach ((array)glob($faultDir . '/*') as $file) {
                $logged += (int)filesize($file);
            }
            echo DHE_MARK . json_encode($inserts) . "\n";
            echo "@@DHELOG " . $logged . "\n";
            foreach ((array)glob($faultDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($faultDir);
            @unlink($errorLog);
            @rmdir(dirname($errorLog));
        });
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/diskhealth.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * A report FOS could have sent, with some fields replaced. It carries the
 * report token of the task; a null fogreporttoken sends none.
 *
 * @param array $over the fields to replace
 *
 * @return array
 */
function dheReport(array $over = [])
{
    return array_merge(
        [
            'mac' => DHE_MAC,
            'disk' => '/dev/nvme0n1',
            'source' => 'diagnostics',
            'result' => 'passed',
            'model' => 'Samsung SSD 980 PRO 1TB',
            'serial' => 'S5GXNX0T123456A',
            'firmware' => '5B2QGXA7',
            'wwn' => '0x002538b1234567ab',
            'protocol' => 'NVMe',
            'sizebytes' => '1000204886016',
            'tempc' => '38',
            'wearpct' => '3',
            'mediaerrors' => '0',
            'reallocated' => '',
            'pending' => '',
            'poweronhours' => '4210',
            'selftest' => 'passed',
            'fogreporttoken' => DHE_TOKEN,
        ],
        $over
    );
}

/**
 * Runs one report in a php-cgi child.
 *
 * @param array $case   known, hasTask, state, type, existing
 * @param array $report the posted fields
 *
 * @return array raw (the response before the marker) and inserts
 */
function dheRun(array $case, array $report)
{
    $case = array_merge(
        [
            'known' => true,
            'hasTask' => true,
            'state' => TaskState::getProgressState(),
            'type' => TaskType::DISK_DIAGNOSTICS,
            'existing' => 0,
        ],
        $case
    );
    $body = http_build_query($report);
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
        return ['raw' => 'spawn failed', 'inserts' => null];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, DHE_MARK);
    if (false === $at) {
        return ['raw' => $out, 'inserts' => null];
    }
    $tail = substr($out, $at + strlen(DHE_MARK));
    $logAt = strpos($tail, "@@DHELOG ");
    return [
        'raw' => substr($out, 0, $at),
        'inserts' => json_decode(trim(substr($tail, 0, (int)$logAt)), true),
        'logged' => false === $logAt ? null : (int)substr($tail, $logAt + 9),
    ];
}

FogTestHarness::boot('disk-health-endpoint-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

$service = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/diskhealth.php'
);
$t->check(
    'the service is a machine request that boots through the web boot file',
    false !== strpos($service, "define('FOG_MACHINE_REQUEST', true);")
        && 1 === substr_count($service, "require '../commons/base.inc.php';")
);
$t->check(
    'the service reads no credential, token or request superglobal',
    1 !== preg_match('/fogtoken|BootToken|\$_REQUEST|\$_POST|\$_GET/', $service)
);

$progress = TaskState::getProgressState();
$every = [];

// --- accepted --------------------------------------------------------------
$run = dheRun([], dheReport([
    'hostID' => '999',
    'hostid' => '999',
    'taskID' => '888',
    'taskid' => '888',
    'hdhHostID' => '999',
    'hdhTaskID' => '888',
    'fogtoken' => 'ab12ab12',
    'date' => '2000-01-01 00:00:00',
    'hdhDate' => '2000-01-01 00:00:00',
]));
$every['accepted diagnostics'] = $run['raw'];
$ins = $run['inserts'];
$t->check(
    'a Disk Diagnostics report from a checked-in host writes exactly one row',
    is_array($ins) && 1 === count($ins)
);
$p = $ins[0] ?? [];
$t->check(
    'the row carries the host and task the server resolved, not the posted ids',
    12 === ($p[':hdhHostID_insert'] ?? null)
        && 7 === ($p[':hdhTaskID_insert'] ?? null)
);
$t->check(
    'the row date is the server time, not the posted date',
    isset($p[':hdhDate_insert'])
        && 1 === preg_match(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $p[':hdhDate_insert']
        )
        && '2000-01-01 00:00:00' !== $p[':hdhDate_insert']
);
$t->check(
    'the row carries the validated report',
    'diagnostics' === ($p[':hdhSource_insert'] ?? null)
        && '/dev/nvme0n1' === ($p[':hdhDisk_insert'] ?? null)
        && 'passed' === ($p[':hdhResult_insert'] ?? null)
        && 38 == ($p[':hdhTempC_insert'] ?? null)
);

foreach ([
    'a plain deploy' => TaskType::DEPLOY,
    'a multicast deploy' => TaskType::MULTICAST,
    'a debug deploy' => TaskType::DEPLOY_DEBUG,
    'a deploy without snapins' => TaskType::DEPLOY_NO_SNAPINS,
] as $what => $type) {
    $run = dheRun(['type' => $type], dheReport(['source' => 'deploy']));
    $every["accepted $what"] = $run['raw'];
    $t->check(
        "$what (type $type) reporting as deploy writes one row",
        is_array($run['inserts'])
            && 1 === count($run['inserts'])
            && 'deploy' === ($run['inserts'][0][':hdhSource_insert'] ?? null)
    );
}
foreach ([
    'a capture' => TaskType::CAPTURE,
    'a debug capture' => TaskType::CAPTURE_DEBUG,
] as $what => $type) {
    $run = dheRun(['type' => $type], dheReport(['source' => 'capture']));
    $every["accepted $what"] = $run['raw'];
    $t->check(
        "$what (type $type) reporting as capture writes one row",
        is_array($run['inserts'])
            && 1 === count($run['inserts'])
            && 'capture' === ($run['inserts'][0][':hdhSource_insert'] ?? null)
    );
}
$t->check(
    'the capture types are the numbers 2 and 16',
    '2,16' === implode(',', array_map(
        function ($name) {
            return (new \ReflectionClassConstant(TaskType::class, $name))
                ->getValue();
        },
        ['CAPTURE', 'CAPTURE_DEBUG']
    ))
);
$t->check(
    'the deploy types are the numbers 1, 8, 15 and 17',
    '1,8,15,17' === implode(',', array_map(
        function ($name) {
            return (new \ReflectionClassConstant(TaskType::class, $name))
                ->getValue();
        },
        ['DEPLOY', 'MULTICAST', 'DEPLOY_DEBUG', 'DEPLOY_NO_SNAPINS']
    ))
);

// --- refused: no row, same answer --------------------------------------------
$refused = [
    'an unknown MAC' => [['known' => false], []],
    'a host with no active task' => [['hasTask' => false], []],
    'a queued task' => [['state' => TaskState::getQueuedState()], []],
    'a checked-in task that has not started' => [
        ['state' => TaskState::getCheckedInState()],
        [],
    ],
    'a complete task' => [['state' => TaskState::getCompleteState()], []],
    'a capture reporting as deploy' => [
        ['type' => TaskType::CAPTURE],
        ['source' => 'deploy'],
    ],
    'a debug capture reporting as diagnostics' => [
        ['type' => TaskType::CAPTURE_DEBUG],
        [],
    ],
    'a deploy reporting as capture' => [
        ['type' => TaskType::DEPLOY],
        ['source' => 'capture'],
    ],
    'diagnostics reporting as capture' => [[], ['source' => 'capture']],
    'a debug task' => [['type' => TaskType::DEBUG], ['source' => 'deploy']],
    'the Performance Test' => [['type' => TaskType::PERF_TEST], []],
    'a wipe task' => [
        ['type' => TaskType::FAST_WIPE],
        ['source' => 'deploy'],
    ],
    'a deploy reporting as diagnostics' => [['type' => TaskType::DEPLOY], []],
    'diagnostics reporting as deploy' => [[], ['source' => 'deploy']],
    'a source outside the list' => [[], ['source' => 'upload']],
    'a bad disk' => [[], ['disk' => '/dev/sda; rm -rf /']],
    'a bad number' => [[], ['tempc' => 'hot']],
    'a bad result' => [[], ['result' => 'fine']],
    'a bad self-test' => [[], ['selftest' => 'pass']],
    'no MAC at all' => [[], ['mac' => '']],
    'an exception while looking the host up' => [['boom' => true], []],
    // The report token (#2549).
    'no report token' => [[], ['fogreporttoken' => null]],
    'an empty report token' => [[], ['fogreporttoken' => '']],
    'a wrong report token' => [[], ['fogreporttoken' => str_repeat('0', 64)]],
    'a report token that is not hex' => [[], ['fogreporttoken' => str_repeat('z', 64)]],
    // Host 13's valid token, for its own task in progress, posted with host
    // 12's MAC.
    'another host\'s report token' => [[], ['fogreporttoken' => OTHER_HOST_REPORT_TOKEN]],
    // A later hostinfo.php call replaced the hash: the earlier boot's token.
    'the report token of an earlier boot' => [
        ['reportHash' => hash('sha256', str_repeat('c', 64))],
        [],
    ],
    'a task with no report token issued' => [['reportHash' => ''], []],
];
foreach ($refused as $what => $spec) {
    $run = dheRun($spec[0], dheReport($spec[1]));
    $every["refused $what"] = $run['raw'];
    $t->check(
        "$what writes no row",
        is_array($run['inserts']) && [] === $run['inserts']
    );
    // An exception is logged (checked below); a plain refusal is not, or an
    // unauthenticated caller could fill the log.
    if (empty($spec[0]['boom'])) {
        $t->check(
            "$what writes nothing to the fault log or the error log",
            0 === ($run['logged'] ?? -1)
        );
    }
}
// An exception that reaches the service's own catch: the count query fails.
$run = dheRun(['boomCount' => true], dheReport());
$every['exception in the service'] = $run['raw'];
$t->check(
    'a real exception is logged, so the log probe can see a write',
    ($run['logged'] ?? 0) > 0
);
$t->check(
    'and it still writes no row',
    is_array($run['inserts']) && [] === $run['inserts']
);
$run = dheRun([], dheReport());
$t->check(
    'an accepted report writes nothing to the logs either',
    0 === ($run['logged'] ?? -1)
);

// --- the per-task cap ----------------------------------------------------------
$run = dheRun(['existing' => 15], dheReport());
$every['the 16th disk'] = $run['raw'];
$t->check(
    'the 16th disk of a task is stored',
    is_array($run['inserts']) && 1 === count($run['inserts'])
);
$run = dheRun(['existing' => 16], dheReport());
$every['the 17th disk'] = $run['raw'];
$t->check(
    'the 17th disk of a task is refused',
    is_array($run['inserts']) && [] === $run['inserts']
);
$run = dheRun(['existing' => 40], dheReport());
$t->check(
    'a task already over the cap stores nothing more',
    is_array($run['inserts']) && [] === $run['inserts']
);

// --- the answer is the same everywhere ----------------------------------------
$first = reset($every);
$same = true;
$odd = '';
foreach ($every as $what => $raw) {
    if ($raw !== $first) {
        $same = false;
        $odd = $what . ' => ' . json_encode($raw);
        break;
    }
}
$t->check(
    "the response is byte-equal on all " . count($every)
        . " paths (first odd: $odd)",
    $same
);
$t->check(
    'and it is HTTP 200 with the body exactly ##',
    1 === preg_match('/\r?\n\r?\n##$/', (string)$first)
        && false === stripos((string)$first, 'Status:')
);

$t->finish();
