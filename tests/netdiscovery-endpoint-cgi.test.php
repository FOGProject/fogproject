<?php
/**
 * service/netdiscovery.php replaces a host's network discovery rows only for
 * a host with a checked-in Network Discovery task, and always answers `##`
 * (#2480).
 *
 * THE RISK. The endpoint has no credential: FOS cannot present one. What
 * stops a stranger replacing a host's switch rows is
 * HostNetworkNeighbor::refusal() and the size limits. FOS expects `##`, so
 * every path answers the same bytes. tests/netdiscovery-endpoint.test.php
 * drives the static rules. This test runs the real service.
 *
 * WHAT THIS PINS, by running the real service/netdiscovery.php in a
 * php-cgi child with a real POST body, as tests/firmware-endpoint-cgi.test.php
 * does. The child boots the harness with a fake database that answers the
 * host, MAC and task lookups the service really sends, records every write
 * to hostNetworkNeighbor, and keeps a small table on disk that a commit
 * changes and a rollback does not:
 *
 *   - an accepted post (the base64 holds + and /, URL-encoded) deletes the
 *     host's rows and inserts one row per (interface, neighbor), with the
 *     host id the server resolved. An interface with no neighbor is one
 *     row with empty switch fields and NULL numbers. The same post with
 *     each + arriving as a space is accepted too.
 *   - a second post replaces the rows of the first, and leaves another
 *     host's rows alone.
 *   - an empty interface list clears the rows.
 *   - an unknown MAC, no task, ttID 29 or 30 or a deploy, a task not in
 *     progress: no write.
 *   - a field over MAX_RAW is refused before it is decoded; a body of
 *     MAX_BODY + 1 bytes is refused after it.
 *   - invalid base64, invalid JSON, and JSON with no Interfaces list: no
 *     write, so the old rows stay.
 *   - the report token (#2549): every accepted post carries the token whose
 *     hash the task holds. No token, an empty, wrong or non-hex token,
 *     another host's token, an earlier boot's token, and a task with no
 *     token issued: no write. Another host's token is the valid token of
 *     host 13's task in progress (otherHostReportRows(), which the fake
 *     database answers), posted with host 12's MAC.
 *   - every path answers exactly `##`, status 200, with nothing in a log
 *     except an exception.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/netdiscovery-endpoint-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\HostNetworkNeighbor;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const NDE_MAC = 'aa:bb:cc:dd:ee:ff';
const NDE_MARK = "\n@@NDE ";
// The report token of the host's task (#2549). The task row holds its hash.
const NDE_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    // The log directory is the test's own, defined before the harness boots
    // so its constant wins. The harness removes its own temp directory in a
    // shutdown function that runs before the probe below would read it.
    $logRoot = sys_get_temp_dir() . '/nde-log-' . getmypid();
    @mkdir($logRoot, 0700, true);
    define('FOG_LOG_DIR', $logRoot);
    FogTestHarness::boot('netdiscovery-endpoint');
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
    $hostRow['hostName'] = 'C0936-01';
    $task = hostlessRow([
        'taskID' => 7,
        'taskHostID' => 12,
        'taskStateID' => $case['state'],
        'taskTypeID' => $case['type'],
        'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', NDE_TOKEN),
    ]);
    // Every write to hostNetworkNeighbor, in order: 'DELETE' or the row.
    $writes = [];
    // The table on disk, when the case names one: a list of inserted rows.
    // Changes apply on COMMIT only, so a rollback leaves it as it was.
    $store = (string)($case['store'] ?? '');
    $table = '' === $store
        ? []
        : (array)json_decode((string)@file_get_contents($store), true);
    $pending = $table;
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
        $store,
        &$table,
        &$pending,
        &$writes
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
        if ('START TRANSACTION' === $sql) {
            $pending = $table;
        }
        if ('COMMIT' === $sql && '' !== $store) {
            $table = $pending;
            file_put_contents($store, json_encode($table));
        }
        if ('ROLLBACK' === $sql) {
            $pending = $table;
        }
        if (0 === strpos($sql, 'DELETE FROM `hostNetworkNeighbor`')) {
            if (!empty($case['boomDelete'])) {
                throw new \RuntimeException('the delete failed');
            }
            $writes[] = ['DELETE', $params];
            $pending = array_values(array_filter(
                $pending,
                function ($row) use ($params) {
                    return $row[':hnnHostID_insert'] !== $params[':host'];
                }
            ));
        }
        if (0 === strpos($sql, 'INSERT INTO `hostNetworkNeighbor`')) {
            $writes[] = ['INSERT', $params];
            $pending[] = $params;
        }
        return null;
    };
    $db->nextInsertId = 1;
    // Queued behind the service's own shutdown function, which sends the
    // answer, so the marker follows the response and never joins it.
    register_shutdown_function(function () use (&$writes, $faultDir, $errorLog) {
        register_shutdown_function(function () use (&$writes, $faultDir, $errorLog) {
            clearstatcache();
            $logged = is_file($errorLog) ? (int)filesize($errorLog) : 0;
            foreach ((array)glob($faultDir . '/*') as $file) {
                $logged += (int)filesize($file);
            }
            echo NDE_MARK . json_encode($writes) . "\n";
            echo "@@NDELOG " . $logged . "\n";
            foreach ((array)glob($faultDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($faultDir);
            @unlink($errorLog);
            @rmdir(dirname($errorLog));
        });
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/netdiscovery.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * A report: one interface per switch name, with that neighbor. An empty
 * name gives an interface with no neighbor.
 *
 * @param array $switches the switch name for each interface
 *
 * @return string
 */
function ndeJson(array $switches)
{
    $interfaces = [];
    foreach ($switches as $i => $switch) {
        $interfaces[] = [
            'Name' => 'eth' . $i,
            'Mac' => sprintf('52:54:00:24:77:%02x', $i + 1),
            'SpeedMbps' => '' === $switch ? null : 1000,
            'Duplex' => 'full',
            'Neighbors' => '' === $switch ? [] : [[
                'Protocol' => 'LLDP',
                'ChassisId' => '00:11:22:33:44:55',
                'SysName' => $switch,
                'MgmtIp' => '10.0.30.2',
                'PortId' => 'Gi1/0/' . ($i + 1),
                'PortDescr' => 'C0936-01',
                'Pvid' => 30,
                'Vlans' => '30,40',
                'Autoneg' => true,
            ]],
        ];
    }
    return json_encode(['Interfaces' => $interfaces]);
}

/**
 * Runs one post in a php-cgi child.
 *
 * @param array  $case the fake database: known, hasTask, state, type, store
 * @param string $body the raw POST body, already form encoded
 *
 * @return array raw (the response before the marker), writes, logged
 */
function ndeRun(array $case, $body)
{
    $case = array_merge(
        [
            'known' => true,
            'hasTask' => true,
            'state' => TaskState::getProgressState(),
            'type' => TaskType::NETWORK_DISCOVERY,
        ],
        $case
    );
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
        return ['raw' => 'spawn failed', 'writes' => null];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, NDE_MARK);
    if (false === $at) {
        return ['raw' => $out, 'writes' => null];
    }
    $tail = substr($out, $at + strlen(NDE_MARK));
    $logAt = strpos($tail, "@@NDELOG ");
    return [
        'raw' => substr($out, 0, $at),
        'writes' => json_decode(trim(substr($tail, 0, (int)$logAt)), true),
        'logged' => false === $logAt ? null : (int)substr($tail, $logAt + 9),
    ];
}

/**
 * A POST body as FOS sends it: the base64 of the report, form encoded.
 *
 * @param string      $report the report JSON, or any text
 * @param string      $mac    the posted MAC
 * @param string|null $token  the posted report token; null sends none
 *
 * @return string
 */
function ndeBody($report, $mac = NDE_MAC, $token = NDE_TOKEN)
{
    $post = ['mac' => $mac, 'netdiscovery' => base64_encode($report)];
    if (null !== $token) {
        $post['fogreporttoken'] = $token;
    }
    return http_build_query($post);
}

FogTestHarness::boot('netdiscovery-endpoint-cgi-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

$service = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/service/netdiscovery.php'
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

$every = [];

// A switch name whose base64 holds both + and /: '>' encodes to + and '?'
// to /.
$tricky = null;
foreach (['', 'a', 'ab'] as $pad) {
    $candidate = ndeJson([$pad . '>>>???>>>???']);
    $enc = base64_encode($candidate);
    if (false !== strpos($enc, '+') && false !== strpos($enc, '/')) {
        $tricky = $candidate;
        break;
    }
}
$t->check('the test report encodes to base64 with + and /', null !== $tricky);

// --- accepted ----------------------------------------------------------------
$run = ndeRun([], ndeBody(ndeJson(['SW-C0936', ''])));
$every['accepted'] = $run['raw'];
$w = $run['writes'];
$t->check(
    'an accepted post deletes the host rows, then inserts one row per interface and neighbor',
    is_array($w) && 3 === count($w)
        && 'DELETE' === $w[0][0] && 'INSERT' === $w[1][0] && 'INSERT' === $w[2][0]
);
$t->check(
    'the delete and the rows carry the host the server resolved, and the report date',
    12 === ($w[0][1][':host'] ?? null)
        && 12 === ($w[1][1][':hnnHostID_insert'] ?? null)
        && 12 === ($w[2][1][':hnnHostID_insert'] ?? null)
        && 1 === preg_match(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            (string)($w[1][1][':hnnDate_insert'] ?? '')
        )
);
$t->check(
    'the neighbor row stores every field',
    'eth0' === ($w[1][1][':hnnInterface_insert'] ?? null)
        && '52:54:00:24:77:01' === ($w[1][1][':hnnMAC_insert'] ?? null)
        && 1000 == ($w[1][1][':hnnSpeed_insert'] ?? null)
        && 'full' === ($w[1][1][':hnnDuplex_insert'] ?? null)
        && 'LLDP' === ($w[1][1][':hnnProtocol_insert'] ?? null)
        && '00:11:22:33:44:55' === ($w[1][1][':hnnChassisID_insert'] ?? null)
        && 'SW-C0936' === ($w[1][1][':hnnSysName_insert'] ?? null)
        && '10.0.30.2' === ($w[1][1][':hnnMgmtIP_insert'] ?? null)
        && 'Gi1/0/1' === ($w[1][1][':hnnPortID_insert'] ?? null)
        && 'C0936-01' === ($w[1][1][':hnnPortDescr_insert'] ?? null)
        && 30 == ($w[1][1][':hnnPVID_insert'] ?? null)
        && '30,40' === ($w[1][1][':hnnVLANs_insert'] ?? null)
        && 1 == ($w[1][1][':hnnAutoneg_insert'] ?? null)
);
$t->check(
    'the interface with no neighbor stores empty text and NULL numbers',
    'eth1' === ($w[2][1][':hnnInterface_insert'] ?? null)
        && array_key_exists(':hnnSpeed_insert', $w[2][1])
        && null === $w[2][1][':hnnSpeed_insert']
        && array_key_exists(':hnnPVID_insert', $w[2][1])
        && null === $w[2][1][':hnnPVID_insert']
        && array_key_exists(':hnnAutoneg_insert', $w[2][1])
        && null === $w[2][1][':hnnAutoneg_insert']
        && '' === ($w[2][1][':hnnSysName_insert'] ?? null)
        && '' === ($w[2][1][':hnnProtocol_insert'] ?? null)
);
$post = ndeBody((string)$tricky);
$t->check(
    'the encoded post holds %2B and %2F',
    false !== strpos($post, '%2B') && false !== strpos($post, '%2F')
);
$run = ndeRun([], $post);
$every['accepted with + and /'] = $run['raw'];
$t->check(
    'a post whose base64 holds + and / stores the neighbor',
    is_array($run['writes']) && 2 === count($run['writes'])
        && '>>>???>>>???' === substr(
            (string)($run['writes'][1][1][':hnnSysName_insert'] ?? ''),
            -12
        )
);
$spaced = str_replace('%2B', '+', $post);
$run = ndeRun([], $spaced);
$every['accepted with + as space'] = $run['raw'];
$t->check(
    'a post where each + arrived as a space stores the same neighbor',
    is_array($run['writes']) && 2 === count($run['writes'])
        && '>>>???>>>???' === substr(
            (string)($run['writes'][1][1][':hnnSysName_insert'] ?? ''),
            -12
        )
);
$run = ndeRun([], ndeBody('{"Interfaces":[]}'));
$every['accepted empty list'] = $run['raw'];
$t->check(
    'an empty interface list deletes the rows and inserts none',
    is_array($run['writes']) && 1 === count($run['writes'])
        && 'DELETE' === $run['writes'][0][0]
);
$run = ndeRun([], http_build_query([
    'mac' => NDE_MAC,
    'netdiscovery' => base64_encode(ndeJson(['SW-C0936'])),
    'fogreporttoken' => NDE_TOKEN,
    'hostID' => '999',
    'hnnHostID' => '999',
    'date' => '2000-01-01 00:00:00',
]));
$t->check(
    'a posted host id and date are ignored',
    is_array($run['writes']) && 2 === count($run['writes'])
        && 12 === ($run['writes'][1][1][':hnnHostID_insert'] ?? null)
        && '2000-01-01 00:00:00' !== ($run['writes'][1][1][':hnnDate_insert'] ?? null)
);

// --- a second post replaces the first --------------------------------------------
$store = tempnam(sys_get_temp_dir(), 'nde-table-');
// Host 13's row is there first, and must survive host 12's posts.
file_put_contents($store, json_encode([
    [':hnnHostID_insert' => 13, ':hnnSysName_insert' => 'OTHER HOST SWITCH'],
]));
$table = function () use ($store) {
    $rows = (array)json_decode((string)file_get_contents($store), true);
    $out = [];
    foreach ($rows as $row) {
        $out[] = $row[':hnnHostID_insert'] . ':' . $row[':hnnSysName_insert'];
    }
    return $out;
};
$run = ndeRun(['store' => $store], ndeBody(ndeJson(['SW-A', 'SW-B'])));
$every['first post'] = $run['raw'];
$t->check(
    'the first post stores its two rows beside the other host row',
    ['13:OTHER HOST SWITCH', '12:SW-A', '12:SW-B'] === $table()
);
$run = ndeRun(['store' => $store], ndeBody(ndeJson(['SW-C'])));
$every['second post'] = $run['raw'];
$t->check(
    'the second post replaces the first post rows, and leaves the other host row',
    ['13:OTHER HOST SWITCH', '12:SW-C'] === $table()
);
$run = ndeRun(
    ['store' => $store, 'type' => TaskType::FIRMWARE_INVENTORY],
    ndeBody(ndeJson(['SW-D']))
);
$t->check(
    'a refused post leaves the stored rows as they were',
    ['13:OTHER HOST SWITCH', '12:SW-C'] === $table()
);
@unlink($store);

// --- refused: no write, same answer ---------------------------------------------
$good = ndeBody(ndeJson(['SW-C0936']));
$maxBody = ndeJson(['SW-C0936']);
$maxBody .= str_repeat(' ', HostNetworkNeighbor::MAX_BODY + 1 - strlen($maxBody));
$refused = [
    'an unknown MAC' => [['known' => false], $good],
    'a host with no active task' => [['hasTask' => false], $good],
    'a Firmware Inventory task (ttID 29)' => [['type' => TaskType::FIRMWARE_INVENTORY], $good],
    'a Firmware Update task (ttID 30)' => [['type' => TaskType::FIRMWARE_UPDATE], $good],
    'a deploy task' => [['type' => TaskType::DEPLOY], $good],
    'a queued task' => [['state' => TaskState::getQueuedState()], $good],
    'a task checked in but not started' => [
        ['state' => TaskState::getCheckedInState()],
        $good,
    ],
    'a complete task' => [['state' => TaskState::getCompleteState()], $good],
    'no MAC at all' => [[], ndeBody(ndeJson(['SW-C0936']), '')],
    'a field over MAX_RAW, refused before the decode' => [
        [],
        http_build_query([
            'mac' => NDE_MAC,
            // A small valid report padded with newlines past MAX_RAW. Strict
            // base64_decode skips whitespace, so this decodes to a body far
            // under MAX_BODY: only the length check before the decode
            // refuses it. A field of plain 'A's would also fail the check
            // after the decode, and so would pass with the first check gone.
            'netdiscovery' => base64_encode(ndeJson(['SW-C0936']))
                . str_repeat("\n", HostNetworkNeighbor::MAX_RAW),
            'fogreporttoken' => NDE_TOKEN,
        ]),
    ],
    'a body of MAX_BODY + 1 bytes, refused after the decode' => [
        [],
        ndeBody($maxBody),
    ],
    'invalid base64' => [
        [],
        http_build_query([
            'mac' => NDE_MAC,
            'netdiscovery' => '!!not base64!!',
            'fogreporttoken' => NDE_TOKEN,
        ]),
    ],
    'no netdiscovery field' => [
        [],
        http_build_query(['mac' => NDE_MAC, 'fogreporttoken' => NDE_TOKEN]),
    ],
    'invalid JSON' => [[], ndeBody('{nope')],
    'JSON with no Interfaces' => [[], ndeBody('{"Other":[]}')],
    'JSON where Interfaces is not a list' => [[], ndeBody('{"Interfaces":"x"}')],
    'an exception while looking the host up' => [['boom' => true], $good],
    // The report token (#2549).
    'no report token' => [[], ndeBody(ndeJson(['SW-C0936']), NDE_MAC, null)],
    'an empty report token' => [[], ndeBody(ndeJson(['SW-C0936']), NDE_MAC, '')],
    'a wrong report token' => [[], ndeBody(ndeJson(['SW-C0936']), NDE_MAC, str_repeat('0', 64))],
    'a report token that is not hex' => [[], ndeBody(ndeJson(['SW-C0936']), NDE_MAC, str_repeat('z', 64))],
    // Host 13's valid token, for its own task in progress, posted with host
    // 12's MAC.
    'another host\'s report token' => [
        [],
        ndeBody(ndeJson(['SW-C0936']), NDE_MAC, OTHER_HOST_REPORT_TOKEN),
    ],
    // A later hostinfo.php call replaced the hash: the earlier boot's token.
    'the report token of an earlier boot' => [
        ['reportHash' => hash('sha256', str_repeat('c', 64))],
        $good,
    ],
    'a task with no report token issued' => [['reportHash' => ''], $good],
];
foreach ($refused as $what => $spec) {
    $run = ndeRun($spec[0], $spec[1]);
    $every["refused $what"] = $run['raw'];
    $t->check(
        "$what writes nothing, so the old rows stay",
        is_array($run['writes']) && [] === $run['writes']
    );
    // An exception is logged; a plain refusal is not, or an unauthenticated
    // caller could fill the log.
    if (empty($spec[0]['boom'])) {
        $t->check(
            "$what writes nothing to the fault log or the error log",
            0 === ($run['logged'] ?? -1)
        );
    }
}
// A body of exactly MAX_BODY bytes is accepted: the limit is inclusive.
$exact = ndeJson(['SW-C0936']);
$exact .= str_repeat(' ', HostNetworkNeighbor::MAX_BODY - strlen($exact));
$run = ndeRun([], ndeBody($exact));
$every['accepted MAX_BODY bytes'] = $run['raw'];
$t->check(
    'a body of exactly MAX_BODY bytes is accepted',
    is_array($run['writes']) && 2 === count($run['writes'])
);
// An exception inside the replace: the delete fails and the answer holds.
$run = ndeRun(['boomDelete' => true], $good);
$every['exception in the service'] = $run['raw'];
$t->check(
    'a real exception is logged, so the log probe can see a write',
    ($run['logged'] ?? 0) > 0
);
$t->check(
    'and it writes nothing',
    is_array($run['writes']) && [] === $run['writes']
);
$run = ndeRun([], $good);
$t->check(
    'an accepted post writes nothing to the logs either',
    0 === ($run['logged'] ?? -1)
);

// --- the answer is the same everywhere ------------------------------------------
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
    'the response is byte-equal on all ' . count($every)
        . " paths (first odd: $odd)",
    $same
);
$t->check(
    'and it is HTTP 200 with the body exactly ##',
    1 === preg_match('/\r?\n\r?\n##$/', (string)$first)
        && false === stripos((string)$first, 'Status:')
);

$t->finish();
