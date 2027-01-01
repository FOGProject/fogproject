<?php
/** Registered Firmware Update checkout through Post_Wipe and the API (#4245). */

use FOG\Base\FOGCore;
use FOG\Items\TaskType;
use FOG\Service\NodeWrites;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit;
}
if ('1' === (string)getenv('FIRMWARE_CHECKOUT_CHILD')) {
    FogTestHarness::boot('registered-firmware-checkout');
    FogTestHarness::fakeDb();
    apiRouteBindRealDb((string)getenv('SNAP_REAL_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGCore', new FOGCore());
    if ('1' === getenv('FIRMWARE_CHECKOUT_NODE')) {
        NodeWrites::useForTest(null, true);
    }
    if ('cancel' === getenv('FIRMWARE_EVIDENCE_ACTION')) {
        $id = (int)filter_input(INPUT_POST, 'taskid');
        echo (new \FOG\Managers\TaskManager())->cancelTaskRows([$id]) ? '##' : 'error';
        exit;
    }
    $script = 'report' === getenv('FIRMWARE_EVIDENCE_ACTION') ? 'firmware.php' : 'Post_Wipe.php';
    $src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/' . $script);
    eval('?>' . str_replace("require '../commons/base.inc.php';", '', $src));
    exit;
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP registered firmware checkout: FOG_TEST_DSN not set\n";
    exit(0);
}
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the registered firmware checkout cases did not run');
    echo "SKIP registered firmware checkout: no php-cgi binary\n";
    exit(0);
}

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'registered'), (2, 'other host')");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary) VALUES (1, '02:00:00:00:01:01', 1), (2, '02:00:00:00:01:02', 1)");
$pdo->exec(
    "INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType, ttKernelArgs) VALUES "
    . "(29, 'Firmware Inventory', 'microchip', 'fog', 'mode=firmware'), "
    . "(30, 'Firmware Update', 'microchip', 'fog', 'mode=fwupdate')"
);
foreach ([1 => 'Queued', 3 => 'In-Progress', 4 => 'Complete', 5 => 'Canceled', 6 => 'Failed'] as $id => $state) {
    $pdo->prepare("INSERT INTO taskStates (tsID, tsName, tsDescription, tsOrder, tsIcon) VALUES (?, ?, '', ?, 'x')")
        ->execute([$id, $state, $id]);
}
$checkout = static function (array $who, array $fields, array $env = []) use ($db): array {
    return problemCgi(__FILE__, '', wsafeEnv($db, $env + [
        'FIRMWARE_CHECKOUT_CHILD' => '1',
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
    ]), http_build_query($who + $fields, '', '&', PHP_QUERY_RFC3986));
};
$get = static function (string $path) use ($db): array {
    return wsafeRequest(__FILE__, $db, 'GET', '/fog/' . $path);
};
$count = static function (string $table, string $where) use ($pdo): int {
    return (int)$pdo->query("SELECT COUNT(*) FROM $table WHERE $where")->fetchColumn();
};
$show = static function (array $reply): string {
    return ' [' . $reply['status'] . ' ' . substr($reply['body'], 0, 400) . ']';
};

// The same endpoint also accepts the authenticated result of a normal
// registered Firmware Update task. The task type, identity and token are
// independent of the temporary maintenance proof.
$normalToken = str_repeat('a', 64);
$normalMac = '02:00:00:00:01:01';
$normal = $pdo->prepare(
    'INSERT INTO tasks (taskName, taskHostID, taskTypeID, taskMAC, taskStateID, taskReportTokenHash)'
    . " VALUES ('registered firmware fixture', 1, ?, ?, 3, ?)"
);
$addNormal = static function (int $type = TaskType::FIRMWARE_UPDATE) use ($pdo, $normal, $normalMac, $normalToken): array {
    $normal->execute([$type, $normalMac, hash('sha256', $normalToken)]);
    return ['taskid' => (int)$pdo->lastInsertId(), 'mac' => $normalMac, 'fogreporttoken' => $normalToken];
};
foreach ([
    ['complete', '', 4, 'task.completed', 'state'],
    ['complete', 'System Firmware: every release is excluded', 4, 'task.completed', 'state'],
    ['failed', "System Firmware 1.0 -> 2.0: skipped because of BitLocker", 6, 'task.failed', 'error'],
    ['warning', "Controller A 1.0 -> 2.0: verified\nController B 3.0 -> 4.0: not applied", 4, 'task.completed', 'warning'],
] as [$outcome, $text, $state, $wire, $logType]) {
    $who = $addNormal();
    $id = $who['taskid'];
    $fields = ['firmware_result' => $outcome, 'firmware_text' => $text];
    if ('failed' === $outcome) {
        $fields['unwritten'] = 'refused';
    }
    $r = $checkout(['fogreporttoken' => str_repeat('b', 64)] + $who, $fields);
    $t->check('wrong report token cannot end the registered task', 403 === $r['status']);
    $r = $checkout(['mac' => '02:00:00:00:01:02'] + $who, $fields);
    $t->check('a different host cannot end the registered task', 403 === $r['status']);
    $r = $checkout($who, $fields);
    $t->check("registered $outcome commits through Post_Wipe" . $show($r), 200 === $r['status'] && '##' === trim($r['body']));
    $r = $checkout($who, $fields);
    $t->check("registered $outcome acknowledges the same result twice", 200 === $r['status'] && '##' === trim($r['body']));
    $t->check("registered $outcome has one matching history row and outbox event",
        1 === $count('taskLog', "taskID = $id AND taskStateID = $state AND logType = 'state'")
        && 1 === $count('webhookEvents', "wevTaskID = $id AND wevWireName = '$wire'")
        && 1 === $count('webhookEvents', "wevTaskID = $id"));
    $event = json_decode((string)$pdo->query("SELECT wevPayload FROM webhookEvents WHERE wevTaskID = $id")->fetchColumn(), true);
    $t->check("registered $outcome webhook identifies the confirmed task and state", [
        'taskID' => $id,
        'hostID' => 1,
        'taskTypeID' => TaskType::FIRMWARE_UPDATE,
        'stateID' => $state,
    ] === ($event['data'] ?? null));
    $r = $get("api/v1/task/$id");
    $api = json_decode($r['body'], true);
    $t->check("registered $outcome is visible through the API" . $show($r),
        200 === $r['status'] && $state === (int)($api['stateID'] ?? 0));
    if ('' !== $text) {
        $row = $pdo->query("SELECT id, logText FROM taskLog WHERE taskID = $id AND logType = '$logType'")->fetch(\PDO::FETCH_ASSOC);
        $r = $get('api/v1/tasklog/' . ($row['id'] ?? 0));
        $t->check("registered $outcome retains its diagnostics through the task-log API" . $show($r),
            ($row['logText'] ?? '') === $text
            && 200 === $r['status'] && false !== strpos($r['body'], substr($text, 0, 20)));
    }
}
$who = $addNormal(TaskType::FIRMWARE_INVENTORY);
$t->check('a registered inventory task cannot use firmware checkout', 403 === $checkout($who, [
    'firmware_result' => 'failed', 'unwritten' => 'refused', 'firmware_text' => 'wrong type',
])['status']);
$who = $addNormal();
$id = $who['taskid'];
$r = $checkout($who, ['firmware_result' => 'complete'], ['FIRMWARE_CHECKOUT_NODE' => '1']);
$t->check('a storage node cannot end a registered firmware task',
    403 === $r['status']
    && 1 === $count('tasks', "taskID = $id AND taskStateID = 3")
    && 0 === $count('taskLog', "taskID = $id")
    && 0 === $count('webhookEvents', "wevTaskID = $id"));
$who = $addNormal();
$id = $who['taskid'];
$pdo->exec("UPDATE tasks SET taskStateID = 5 WHERE taskID = $id");
$t->check('a canceled task cannot be completed by late firmware checkout',
    409 === $checkout($who, ['firmware_result' => 'complete'])['status']
    && 1 === $count('tasks', "taskID = $id AND taskStateID = 5")
    && 0 === $count('webhookEvents', "wevTaskID = $id"));

$pdo->exec('UPDATE tasks SET taskStateID = 5 WHERE taskStateID = 3');
$pack = static function (array $components): string {
    return base64_encode(json_encode(['version' => 1, 'components' => $components]));
};
$a = ['device' => str_repeat('a', 40), 'name' => 'Controller A', 'previous' => '1.0',
    'target' => '2.0', 'checked' => '2.0', 'result' => 'updated', 'reason' => '', 'time' => time()];
$b = ['device' => str_repeat('b', 40), 'name' => 'Controller B', 'previous' => '3.0',
    'target' => '4.0', 'checked' => '', 'result' => 'pending', 'reason' => 'pending reboot', 'time' => time()];
$stage = ['firmware_history' => $pack([$a, $b])];
$who = $addNormal();
$id = $who['taskid'];
$report = ['FIRMWARE_EVIDENCE_ACTION' => 'report'];
$r = $checkout(['fogreporttoken' => str_repeat('b', 64)] + $who, $stage, $report);
$t->check('a wrong boot token cannot stage component results', 403 === $r['status']);
$r = $checkout($who, $stage, $report);
$t->check('the registered task stores a pending component without ending the task' . $show($r),
    200 === $r['status'] && 2 === $count('firmwareUpdateResult', "taskID = $id AND endedAt IS NULL")
    && 1 === $count('tasks', "taskID = $id AND taskStateID = 3"));
$tokenAfterBoot = str_repeat('f', 64);
$pdo->prepare('UPDATE tasks SET taskReportTokenHash = ? WHERE taskID = ?')
    ->execute([hash('sha256', $tokenAfterBoot), $id]);
$fields = ['firmware_result' => 'warning', 'firmware_text' => 'Controller B did not apply',
    'firmware_history' => $pack([$a, ['checked' => '3.0', 'result' => 'failed', 'reason' => 'version mismatch'] + $b])];
$r = $checkout($who, $fields);
$t->check('the first boot token cannot verify after restart', 403 === $r['status']);
$who['fogreporttoken'] = $tokenAfterBoot;
$r = $checkout($who, $fields);
$t->check('the current boot finalizes the original task and both component results' . $show($r),
    200 === $r['status'] && 2 === $count('firmwareUpdateResult', "taskID = $id AND endedAt IS NOT NULL")
    && 1 === $count('firmwareUpdateResult', "taskID = $id AND result = 'updated' AND checkedVersion = '2.0'")
    && 1 === $count('firmwareUpdateResult', "taskID = $id AND result = 'failed' AND checkedVersion = '3.0'"));
$r = $checkout($who, $fields);
$t->check('an identical structured checkout replay is acknowledged' . $show($r),
    200 === $r['status'] && 1 === $count('webhookEvents', "wevTaskID = $id"));
$r = $checkout($who, ['firmware_history' => $pack([['checked' => '2.1'] + $a])] + $fields);
$t->check('the terminal result cannot be changed by a conflicting replay',
    409 === $r['status'] && 1 === $count('firmwareUpdateResult', "taskID = $id AND checkedVersion = '2.0'"));

$who = $addNormal();
$id = $who['taskid'];
$r = $checkout($who, $stage, $report);
$cancel = $checkout($who, [], ['FIRMWARE_EVIDENCE_ACTION' => 'cancel']);
$t->check('bulk task cancellation closes pending history and retains first-pass verified evidence' . $show($cancel),
    200 === $r['status'] && trim($cancel['body']) === '##'
    && 1 === $count('firmwareUpdateResult', "taskID = $id AND result = 'unverified' AND reason = 'task-canceled' AND endedAt IS NOT NULL")
    && 1 === $count('firmwareUpdateResult', "taskID = $id AND result = 'updated' AND endedAt IS NOT NULL"));

$who = $addNormal(TaskType::FIRMWARE_INVENTORY);
$payload = ['Discovery' => ['result' => 'failed', 'reason' => 'fixture catalog unavailable', 'time' => time()],
    'Devices' => [['DeviceId' => str_repeat('b', 40), 'Name' => 'Controller B', 'Version' => '3.0']]];
$r = $checkout($who, ['firmware' => base64_encode(json_encode($payload))], $report);
$t->check('a failed discovery commits its result and still saves the installed observation' . $show($r),
    200 === $r['status'] && 1 === $count('firmwareDiscovery', "hostID = 1 AND result = 'failed' AND checkedTime IS NULL")
    && 1 === $count('hostFirmware', "hfHostID = 1 AND hfVersion = '3.0'"));
if ($file = getenv('FOG_TEST_FIRMWARE_RESULT')) {
    $pdo->exec('UPDATE tasks SET taskStateID = 5 WHERE taskStateID = 3');
    $who = $addNormal();
    $id = $who['taskid'];
    $r = $checkout($who, [
        'firmware_result' => 'warning',
        'firmware_text' => 'Mixed result from the isolated FOS reboot case',
        'firmware_history' => base64_encode((string)file_get_contents($file)),
    ]);
    $t->check('Core stores the actual FOS fixture wire payload' . $show($r),
        200 === $r['status']
        && $count('firmwareUpdateResult', "taskID = $id AND result = 'updated'") > 0
        && $count('firmwareUpdateResult', "taskID = $id AND result = 'failed'") > 0);
}
$t->finish();
