<?php
/**
 * service/inventory.php writes only for a post that carries the report token
 * of the host's task, or a tokenless post in the registration window
 * (#2549).
 *
 * THE RISK. inventory.php writes sysuuid, sysserial and mbserial, which feed
 * host identification at boot (FOG_HOST_IDENTIFY_SMBIOS). Before #2549 it
 * needed no task at all: anyone who knew a MAC could rewrite a host's
 * inventory. Now a post must carry the token hostinfo.php minted for the
 * host's active task. The one exception is the post right after a
 * registration, which an older FOS sends with no token: the host is
 * HOST_TOKEN_TTL (120) seconds old or less, and no active task of it is
 * older than the host.
 *
 * WHAT THIS PINS, in two parts:
 *
 *   - Pure: ReportToken::registrationWindow() with a fixed now. A host with
 *     no task created 0 s and 120 s ago is in the window. 121 s ago, an
 *     empty date and an invalid date are not. Registration plus imaging
 *     (host 5 s ago, deploy task 4 s ago) is in. A task created 1 s before
 *     the host is not. Two tasks, one older than the host, are not.
 *   - CGI: the real service/inventory.php in a php-cgi child, as
 *     tests/firmware-endpoint-cgi.test.php runs firmware.php. The fake
 *     database answers the host, MAC and task lookups, the active task list,
 *     and records every write to inventory and to auditLog. A tokenless post
 *     for a new host with no task writes the row. Registration plus imaging
 *     writes the row. An old host (10 minutes) with a task queued just now
 *     writes nothing and no audit row. A post with a wrong token inside the
 *     window writes nothing. A post with the valid token writes the row, and
 *     with no token, an empty, wrong or another host's token it writes
 *     nothing and no audit row. Another host's token is the valid token of
 *     host 13's task in progress (otherHostReportRows(), which the fake
 *     database answers).
 *
 * The service compares the stored dates: the host's hostCreateDate and each
 * active task's own taskCreateTime, both in the storage zone. A case past
 * the UTC storage boundary with FOG_TZ_INFO=America/Chicago pins that: a
 * task date read through Route::getList() is in the display zone, six hours
 * off, and refuses a registration that is in the window.
 *
 * The CGI cases SKIP without php-cgi.
 *
 * Usage: php tests/inventory-registration-window.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Items\TaskState;
use FOG\Items\TaskType;
use FOG\Net\ReportToken;
use FOG\Service\NodeReportClient;
use FOG\Service\NodeWrites;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require __DIR__ . '/lib/hostless-fixture.php';

const IRW_MAC = 'aa:bb:cc:dd:ee:ff';
const IRW_MARK = "\n@@IRW ";
// The report token of the host's task. The task row holds its hash.
const IRW_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

/**
 * A storage-zone date, $ago seconds before now.
 *
 * @param int $ago seconds
 *
 * @return string
 */
function irwAgo($ago)
{
    return FOGBase::niceDate()
        ->modify(sprintf('%+d seconds', -$ago))
        ->format('Y-m-d H:i:s');
}

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('inventory-registration-window');
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new \FOG\Base\FOGCore());
    error_reporting(E_ERROR | E_PARSE);
    ini_set('display_errors', '1');
    $db = FogTestHarness::fakeDb();
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    $service = $case['service'] ?? 'inventory.php';
    // An install past the UTC storage boundary with a non-UTC FOG_TZ_INFO:
    // stored dates are UTC, and the display zone is the named one.
    if (!empty($case['tz'])) {
        FogTestHarness::setStatic(
            'StorageEpoch',
            '_row',
            ['seBoundary' => '2026-01-01 00:00:00', 'seZone' => $case['tz']]
        );
        FogTestHarness::setStatic('StorageEpoch', '_boundary', null);
        FogTestHarness::setStatic('FOGBase', 'TimeZone', $case['tz']);
    }
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = [];
    foreach ($manifest['tables']['hosts']['columns'] as $column => $type) {
        $hostRow[$column] = '';
    }
    $hostRow['hostID'] = 12;
    $hostRow['hostName'] = 'lab-12';
    $hostRow['primac'] = IRW_MAC;
    $hostRow['hostCreateDate'] = irwAgo((int)$case['hostAgo']);
    // When the host's hardware was replaced from PXE (#3049), '' for never.
    $hostRow['hostReplacedTime'] = isset($case['replacedAgo'])
        ? irwAgo((int)$case['replacedAgo'])
        : '';
    // The active tasks of the host, newest first, as [age in seconds].
    $tasks = [];
    foreach ((array)$case['taskAgos'] as $i => $ago) {
        $tasks[] = hostlessRow([
            'taskID' => 7 + $i,
            'taskHostID' => 12,
            'taskStateID' => TaskState::getQueuedState(),
            'taskTypeID' => $service === 'inventory.php' ? TaskType::DEPLOY : TaskType::INVENTORY,
            'taskCreateTime' => irwAgo((int)$ago),
            'taskTokenHash' => '',
            'taskReportTokenHash' => $case['reportHash'] ?? hash('sha256', IRW_TOKEN),
        ]);
    }
    // Inventory, check-in and advisory host writes: [table, params].
    $writes = [];
    $forwarded = [];
    if (!empty($case['node'])) {
        $client = new class([]) extends NodeReportClient {
            public $forwarded = [];

            public function send(array $ops, array $ok = []): array
            {
                array_push($this->forwarded, ...$ops);
                return array_fill(0, count($ops), ['ok' => true]);
            }
        };
        $forwarded = &$client->forwarded;
        NodeWrites::useForTest($client, true);
    }
    $db->responder = function ($sql, $params) use (
        $case,
        $db,
        $hostRow,
        $tasks,
        &$writes
    ) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (!empty($case['selectOnly'])) {
            $db->error = false;
            $db->errorCode = false;
        }
        // The second host and its task, before host 12's rows.
        $other = otherHostReportRows($sql, (array)$params, TaskType::DEPLOY);
        if (null !== $other) {
            return $other;
        }
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        if (0 === strpos($sql, 'SELECT `hostReplacedTime` FROM `hosts`')) {
            return [['hostReplacedTime' => $hostRow['hostReplacedTime']]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks`')) {
            return array_map(function ($row) {
                return ['taskID' => $row['taskID']];
            }, $tasks);
        }
        // TaskManager::lockLive(): every task here is live (#3436).
        if (0 === strpos($sql, 'SELECT `taskID`, `taskHostID` FROM `tasks`')) {
            return array_map(function ($row) {
                return ['taskID' => $row['taskID'], 'taskHostID' => $row['taskHostID']];
            }, $tasks);
        }
        // One task's own row, by the id the load binds.
        if (0 === strpos($sql, 'SELECT `tasks`.*')) {
            foreach ($tasks as $row) {
                if (in_array($row['taskID'], array_values((array)$params), false)) {
                    return $row;
                }
            }
            return $tasks ? $tasks[0] : [];
        }
        if (preg_match('/^(INSERT INTO|UPDATE) `(inventory|auditLog|hosts)`/', $sql, $m)) {
            $writes[] = [$m[2], $params];
        }
        // The CGI endpoints normally run at web= on the main server. If
        // called directly on an ADR 0062 node, SELECT works and DML fails.
        if (!empty($case['selectOnly'])
            && preg_match('/^(INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql)
        ) {
            $db->error = 'Command denied to the SELECT-only database user';
            $db->errorCode = 1142;
            if (preg_match('/^(INSERT INTO|UPDATE) `tasks`/', $sql)) {
                $writes[] = ['tasks', $params];
            }
            return [];
        }
        return null;
    };
    $db->nextInsertId = 1;
    // A grid read (Route::getList()) goes through the raw handle. It gets
    // the same task rows, so a service that read the task dates that way
    // would fail the zone case on the zone, not on missing rows.
    $db->pdo->rowCount = count($tasks);
    $db->pdo->countValue = count($tasks);
    $db->pdo->rowFactory = function (array $columns, $n) use ($tasks) {
        if (!isset($tasks[$n - 1])) {
            return null;
        }
        $row = [];
        foreach ($columns as $column) {
            $row[$column] = $tasks[$n - 1][$column] ?? ($column === 'hmMAC' ? IRW_MAC : '');
        }
        return $row;
    };
    register_shutdown_function(function () use (&$writes, &$forwarded) {
        echo IRW_MARK . json_encode([$writes, $forwarded]) . "\n";
    });
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/' . $service
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * Runs one inventory post in a php-cgi child.
 *
 * @param array $case hostAgo, taskAgos, reportHash
 * @param array $post the posted fields; a null value is not sent
 *
 * @return array body and writes
 */
function irwRun(array $case, array $post)
{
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
    $at = strpos($out, IRW_MARK);
    if (false === $at) {
        return ['body' => $out, 'writes' => null];
    }
    $head = substr($out, 0, $at);
    $split = preg_split('/\r?\n\r?\n/', $head, 2);
    $result = json_decode(trim(substr($out, $at + strlen(IRW_MARK))), true);
    return [
        'body' => trim((string)($split[1] ?? $head)),
        'writes' => $result[0] ?? null,
        'forwarded' => $result[1] ?? null,
    ];
}

/**
 * An inventory post as FOS sends it: each value base64 encoded, the token
 * plain.
 *
 * @param string|null $token the report token; null sends none
 *
 * @return array
 */
function irwPost($token)
{
    $post = [
        'mac' => IRW_MAC,
        'sysman' => base64_encode('ACME'),
        'sysserial' => base64_encode('SER-1234'),
        'sysuuid' => base64_encode('11111111-2222-3333-4444-555555555555'),
    ];
    if (null !== $token) {
        $post['fogreporttoken'] = $token;
    }
    return $post;
}

/**
 * The tables a run wrote, in order.
 *
 * @param array $run the run
 *
 * @return array|null
 */
function irwTables(array $run)
{
    if (!is_array($run['writes'])) {
        return null;
    }
    return array_map(function ($w) {
        return $w[0];
    }, $run['writes']);
}

FogTestHarness::boot('inventory-registration-window-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

// --- pure: registrationWindow() ---------------------------------------------
$base = '2026-12-08 10:00:00';
$now = FOGBase::niceDate($base)->getTimestamp();
$at = function ($ago) use ($base) {
    return FOGBase::niceDate($base)
        ->modify(sprintf('%+d seconds', -$ago))
        ->format('Y-m-d H:i:s');
};
$window = [
    'a host with no task, created 0 s ago' => [$at(0), [], true],
    'a host with no task, created 120 s ago' => [$at(120), [], true],
    'a host with no task, created 121 s ago' => [$at(121), [], false],
    'an empty host date' => ['', [], false],
    'a zero host date' => ['0000-00-00 00:00:00', [], false],
    'an invalid host date' => ['not a date', [], false],
    'a host created after now' => [$at(-5), [], false],
    'registration plus imaging (host 5 s, task 4 s ago)' => [$at(5), [$at(4)], true],
    'a task created in the same second as the host' => [$at(5), [$at(5)], true],
    'a task created 1 s before the host' => [$at(5), [$at(6)], false],
    'two tasks, one older than the host' => [$at(5), [$at(4), $at(30)], false],
    'a task with an invalid date' => [$at(5), ['not a date'], false],
    'a task with an empty date' => [$at(5), [''], false],
];
foreach ($window as $label => list($hostCreated, $taskTimes, $expect)) {
    $t->check(
        sprintf('%s is %s the window', $label, $expect ? 'in' : 'not in'),
        $expect === ReportToken::registrationWindow($hostCreated, $taskTimes, $now)
    );
}

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the endpoint cases did not run');
    echo "SKIP: no php-cgi binary, so the endpoint cases were not run\n";
    $t->finish();
}

// --- CGI: service/inventory.php -----------------------------------------------
$run = irwRun(['hostAgo' => 5, 'taskAgos' => []], irwPost(null));
$t->check(
    'a tokenless post for a new host with no task writes the inventory row',
    ['auditLog', 'inventory'] === irwTables($run) && 'Done' === $run['body']
);
$run = irwRun(['hostAgo' => 5, 'taskAgos' => [4]], irwPost(null));
$t->check(
    'registration plus imaging: a tokenless post writes the inventory row',
    ['auditLog', 'inventory'] === irwTables($run)
);
// Past the UTC storage boundary, with FOG_TZ_INFO six hours behind UTC. The
// host and task dates are both stored in UTC. A task date read in the
// display zone would look six hours older than the host.
$run = irwRun(['hostAgo' => 5, 'taskAgos' => [4], 'tz' => 'America/Chicago'], irwPost(null));
$t->check(
    'past the UTC boundary with a non-UTC FOG_TZ_INFO, registration plus imaging writes the row',
    ['auditLog', 'inventory'] === irwTables($run)
);
$run = irwRun(['hostAgo' => 5, 'taskAgos' => [30], 'tz' => 'America/Chicago'], irwPost(null));
$t->check(
    'past the UTC boundary, a task older than the host is still refused',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [0]], irwPost(null));
$t->check(
    'an old host with a task queued just now: a tokenless post writes nothing and no audit row',
    [] === irwTables($run) && 'Done' !== $run['body'] && '' !== $run['body']
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => []], irwPost(null));
$t->check(
    'an old host with no task: a tokenless post writes nothing',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 5, 'taskAgos' => [30]], irwPost(null));
$t->check(
    'a new host with a task older than it: a tokenless post writes nothing',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 5, 'taskAgos' => [4]], irwPost(str_repeat('0', 64)));
$t->check(
    'a wrong token inside the window writes nothing',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 5, 'taskAgos' => []], irwPost(str_repeat('0', 64)));
$t->check(
    'a wrong token inside the window with no task writes nothing',
    [] === irwTables($run)
);

// A host whose hardware was replaced from PXE (#3049) opens the same window
// again, from the time of the replace.
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [], 'replacedAgo' => 5], irwPost(null));
$t->check(
    'an old host replaced 5 s ago: a tokenless post writes the inventory row',
    ['auditLog', 'inventory'] === irwTables($run) && 'Done' === $run['body']
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [4], 'replacedAgo' => 5], irwPost(null));
$t->check(
    'an old host replaced 5 s ago, then a deploy queued: a tokenless post writes the row',
    ['auditLog', 'inventory'] === irwTables($run)
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [], 'replacedAgo' => 121], irwPost(null));
$t->check(
    'an old host replaced 121 s ago: a tokenless post writes nothing',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [30], 'replacedAgo' => 5], irwPost(null));
$t->check(
    'an old host replaced 5 s ago with a task queued before the replace: nothing is written',
    [] === irwTables($run)
);
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [], 'replacedAgo' => -30], irwPost(null));
$t->check(
    'a replace dated in the future opens no window',
    [] === irwTables($run)
);

// The token rule, on an old host with a task.
$run = irwRun(['hostAgo' => 600, 'taskAgos' => [0]], irwPost(IRW_TOKEN));
$t->check(
    'the valid token writes the inventory row and its audit row',
    ['auditLog', 'inventory'] === irwTables($run) && 'Done' === $run['body']
);

// The observation is independent of the enrollment ledger. The two host
// update parameters and the host ID are the entire write.
$task = ['hostAgo' => 600, 'taskAgos' => [0]];
foreach (['setup', 'enforcing', 'disabled', 'nonefi', 'noefivars'] as $state) {
    $start = irwAgo(0);
    $run = irwRun($task, irwPost(IRW_TOKEN) + [
        'sbstate' => $state,
        'sbstatetime' => '2000-01-01 00:00:00',
        'sbenrollcert' => 'ignored',
    ]);
    $params = $run['writes'][2][1] ?? [];
    $time = $params['update_sbstatetime'] ?? '';
    $t->check(
        "$state updates only the observation and uses the server clock",
        'Done' === $run['body']
        && ['auditLog', 'inventory', 'hosts'] === irwTables($run)
        && [
            'update_sbstate' => $state,
            'update_sbstatetime' => $time,
            'id' => 12,
        ] == $params
        && $time >= $start && $time <= irwAgo(0)
    );
}
foreach (['unknown', 'bad', '', ['setup'], base64_encode('setup'), "set\0up"] as $state) {
    $run = irwRun($task, irwPost(IRW_TOKEN) + ['sbstate' => $state]);
    $t->check(
        'invalid observation leaves the host alone: ' . json_encode($state),
        'Done' === $run['body'] && ['auditLog', 'inventory'] === irwTables($run)
    );
}
$run = irwRun($task, irwPost(null) + ['sbstate' => 'setup']);
$t->check('refused inventory cannot report state', [] === irwTables($run));

$forwarded = static function (array $run): array {
    return array_values(array_filter($run['forwarded'] ?? [], function ($op) {
        return 'hostBoot' === $op['op'];
    }));
};
$run = irwRun($task + ['node' => true], irwPost(IRW_TOKEN) + ['sbstate' => 'setup']);
$t->check(
    'accepted inventory routes the observation without a direct host write',
    'Done' === $run['body'] && ['auditLog', 'inventory'] === irwTables($run)
    && [['op' => 'hostBoot', 'host' => 12, 'sbstate' => 'setup']] === $forwarded($run)
);
$readOnlyNode = ['node' => true, 'selectOnly' => true];
$run = irwRun($task + $readOnlyNode, irwPost(IRW_TOKEN) + ['sbstate' => 'setup']);
$t->check(
    'inventory sent directly to a SELECT-only node fails before reporting the observation',
    false !== strpos($run['body'], 'Failed to create inventory for this host')
    && in_array('inventory', irwTables($run) ?? [], true)
    && [] === $run['forwarded']
);

foreach (['Pre_Stage1.php', 'mc_checkin.php'] as $service) {
    $checkIn = $task + ['service' => $service];
    $run = irwRun($checkIn, ['mac' => IRW_MAC, 'sbstate' => 'enforcing']);
    $params = $run['writes'][1][1] ?? [];
    $t->check(
        "$service records state after check-in: " . json_encode($run),
        '##@GO' === $run['body']
        && ['auditLog', 'hosts'] === irwTables($run)
        && ($params['update_sbstate'] ?? '') === 'enforcing'
    );
    $run = irwRun($checkIn, ['mac' => IRW_MAC]);
    $t->check(
        "$service accepts older FOS without a host write",
        '##@GO' === $run['body'] && ['auditLog'] === irwTables($run)
    );
    $run = irwRun($checkIn + ['node' => true], ['mac' => IRW_MAC, 'sbstate' => 'nonefi']);
    $t->check(
        "$service routes the observation without a direct host write: " . json_encode($run),
        '##@GO' === $run['body']
        && !in_array('hosts', irwTables($run) ?? [], true)
        && [['op' => 'hostBoot', 'host' => 12, 'sbstate' => 'nonefi']] === $forwarded($run)
    );
    $run = irwRun($checkIn + $readOnlyNode, ['mac' => IRW_MAC, 'sbstate' => 'nonefi']);
    $t->check(
        "$service sent directly to a SELECT-only node fails before reporting the observation: "
        . json_encode($run),
        'Failed to update task' === $run['body']
        && in_array('tasks', irwTables($run) ?? [], true)
        && [] === $run['forwarded']
    );
}

$refused = [
    'an empty token' => [[], ''],
    'a wrong token' => [[], str_repeat('0', 64)],
    'a token that is not hex' => [[], str_repeat('z', 64)],
    // Host 13's valid token, for its own task in progress.
    'another host\'s token' => [[], OTHER_HOST_REPORT_TOKEN],
    'the token of an earlier boot' => [['reportHash' => hash('sha256', str_repeat('c', 64))], IRW_TOKEN],
    'a task with no token issued' => [['reportHash' => ''], IRW_TOKEN],
];
foreach ($refused as $what => list($over, $token)) {
    $run = irwRun(['hostAgo' => 600, 'taskAgos' => [0]] + $over, irwPost($token));
    $t->check(
        "$what writes no inventory row and no audit row",
        [] === irwTables($run)
    );
}

$t->finish();
