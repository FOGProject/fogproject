<?php
/**
 * Replay authenticated deployment reports through the FOS route against a
 * scratch database and read the results through the Task routes and grid.
 * Needs FOG_TEST_DSN and php-cgi.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';
if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task health: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

$t = new FogChecks();
$database = wsafeSetup();
$pdo = wsafePdo($database);
FogTestHarness::boot('task-health-db');
efdBind($pdo, $database);

class TaskHealthTestPage extends \FOG\Pages\TaskManagement
{
    use EfdPageStub;
}

$t->check('fresh schema has the observation column', false !== $pdo->query("SHOW COLUMNS FROM tasks LIKE 'taskHealthEvidence'")->fetch());
$pdo->exec('ALTER TABLE tasks DROP COLUMN taskHealthEvidence');
$pdo->exec("INSERT INTO tasks (taskID, taskName, taskStateID, taskTypeID) VALUES (9, 'prior task', 4, 1)");
$step = require dirname(__DIR__) . '/packages/web/commons/schema-named/gh4017-task-health.php';
foreach ($step['run']() as $sql) {
    $pdo->exec($sql);
}
$t->check('upgrade preserves existing rows and is repeatable', [] === $step['run']()
    && null === $pdo->query('SELECT taskHealthEvidence FROM tasks WHERE taskID=9')->fetchColumn());

$pdo->exec("INSERT INTO imageTypes (imageTypeID, imageTypeName, imageTypeValue) VALUES (1, 'Fixture type', 'n')");
$pdo->exec("INSERT INTO imagePartitionTypes (imagePartitionTypeID, imagePartitionTypeName, imagePartitionTypeValue)
    VALUES (1, 'All partitions', 'all')");
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageDateTime,
    imageEnabled, imageEngine) VALUES (1, 'sample', 'sample', 1, 1, 1, NOW(), '1', 'partclone')");
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (1, 1, 1)');
$pdo->exec("INSERT INTO multicastSessions (msID, msName, msImage, msState, msNFSGroupID) VALUES (5, 'fixture', '1', 3, 1)");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttKernelArgs, ttType) VALUES (8, 'Multicast', 'tasks', 'type=8', 'fog')");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage, hostPending) VALUES (1, 'one', 1, 0), (2, 'two', 1, 0), (3, 'three', 1, 0)");
$pdo->exec("INSERT INTO hostMAC (hmHostID, hmMAC, hmPrimary, hmPending) VALUES
    (1, '02:00:00:00:01:01', 1, 0), (2, '02:00:00:00:01:02', 1, 0), (3, '02:00:00:00:01:03', 1, 0)");
$attempt = str_repeat('a', 32);
$token = str_repeat('c', 64);
$insert = $pdo->prepare('INSERT INTO tasks
    (taskID, taskName, taskHostID, taskImageID, taskStateID, taskTypeID, taskNFSGroupID,
        taskMulticastSessionID, taskReportTokenHash, taskHealthEvidence)
    VALUES (?, ?, ?, 1, ?, 8, 1, 5, ?, ?)');
foreach ([1 => 3, 2 => 3, 3 => 2] as $id => $state) {
    $insert->execute([$id, 'participant ' . $id, $id, $state, hash('sha256', $token), json_encode(['attempt' => $attempt])]);
}
if (!(new \FOG\Items\Task(1))->getImage()->isValid()) {
    throw new \RuntimeException('The synthetic task image must be valid before sending reports.');
}
$payload = static function (int $id, int $sequence, ?int $bytes = null, int $segment = 1, bool $ended = false) use ($attempt, $token): array {
    $body = [
        'mac' => sprintf('02:00:00:00:01:%02d', $id),
        'fogreporttoken' => $token,
        'transfer' => ['attempt' => $attempt, 'segment' => $segment, 'sequence' => $sequence, 'ended' => $ended],
    ];
    if (null !== $bytes) {
        $body += ['bytes_done' => $bytes, 'bytes_total' => 1000, 'rate_bps' => 3, 'elapsed_s' => 10, 'remaining_s' => 600];
    }
    return $body;
};
$fos = '/fog/fos/v1/task/progress';
$send = static function (array $body) use ($database, $fos): int {
    $result = wsafeRequest(__FILE__, $database, 'POST', $fos, json_encode($body), [], false);
    if (!in_array((int)$result['status'], [200, 422], true)) {
        fwrite(STDERR, 'Unexpected FOS response ' . $result['status'] . ' ' . $result['body'] . "\n");
    }
    return (int)$result['status'];
};
$headers = ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . WSAFE_BEARER];
$read = static function ($path, $method = 'GET', array $body = []) use ($database, $headers): array {
    $response = wsafeRequest(__FILE__, $database, $method, '/fog/' . $path, 'GET' === $method ? '' : json_encode($body), $headers);
    return [(int)$response['status'], json_decode($response['body'], true)];
};
$evidence = static function (int $id) use ($pdo): array {
    return json_decode($pdo->query('SELECT taskHealthEvidence FROM tasks WHERE taskID=' . $id)->fetchColumn(), true);
};
$health = static function (int $id) use ($read): array {
    return $read('api/v2/tasks/' . $id)[1]['health'] ?? [];
};
$age = static function (int $id) use ($pdo, $evidence): void {
    $row = $evidence($id);
    $row['lastReport'] = $row['lastProgress'] = time() - 610;
    $pdo->prepare('UPDATE tasks SET taskHealthEvidence=? WHERE taskID=?')->execute([json_encode($row), $id]);
};

$t->check('FOS accepts separate multicast participant samples', 200 === $send($payload(1, 1, 10))
    && 200 === $send($payload(2, 1, 15)) && ($evidence(1)['bytes'] ?? null) === 10 && ($evidence(2)['bytes'] ?? null) === 15);
$age(1);
$first = $health(1);
$second = $health(2);
$t->check('complete telemetry loss warns only for that participant', 'no_progress' === ($first['warning'] ?? null)
    && array_key_exists('warning', $second) && null === $second['warning'] && array_key_exists('warning', $health(3))
    && null === $health(3)['warning'] && null === $health(3)['lastProgressReportAt']);
$t->check('Active Tasks feeds the Dashboard the same stale warning', (static function (): bool {
    try {
        (new TaskHealthTestPage())->getActiveTasks();
    } catch (EfdSent $sent) {
        $rows = array_column($sent->body['data'] ?? [], null, 'id');
        return false !== strpos($rows[1]['healthWarning'] ?? '', 'No report since')
            && '' === ($rows[2]['healthWarning'] ?? null) && !isset($rows[1]['healthEvidence']);
    }
    return false;
})());
[$projectionStatus, $projection] = $read('api/v2/tasks/1?fields=health');
$t->check('v2 projection and legacy response shape', 200 === $projectionStatus && !isset($projection['name'])
    && 'no_progress' === ($projection['health']['warning'] ?? null)
    && !isset($read('api/v1/task/1')[1]['health']) && !isset($read('api/v1/task/1')[1]['healthEvidence']));
$t->check('user API cannot write the observation', 422 === $read('api/v2/tasks/1', 'PATCH', ['health' => ['warning' => null]])[0]);
$t->check('anonymous request cannot read the Task API',
    200 !== (int)wsafeRequest(__FILE__, $database, 'GET', '/fog/api/v2/tasks/1', '', [], false)['status']);
$t->check('in-order reconnect without advancement preserves warning', 200 === $send($payload(1, 2, 10))
    && 'no_progress' === ($health(1)['warning'] ?? null) && $evidence(1)['lastReport'] > $evidence(1)['lastProgress']);
$t->check('invalid partial report is rejected', 422 === $send($payload(1, 3) + ['rate_bps' => -1]));
$parallel = [];
foreach ([3 => 11, 4 => 12] as $sequence => $bytes) {
    $parallel[] = ['POST', $fos, json_encode($payload(1, $sequence, $bytes)), []];
}
$responses = wsafeConcurrent(__FILE__, $database, $parallel);
$t->check('concurrent ingress keeps the higher sequence and clears the warning', [200, 200] === array_column($responses, 'status')
    && 12 === $evidence(1)['bytes'] && 4 === $evidence(1)['sequence'] && null === $health(1)['warning']);
$t->check('late and replayed samples preserve stored evidence', 200 === $send($payload(1, 3, 22))
    && 200 === $send($payload(1, 4, 22)) && 12 === $evidence(1)['bytes']);
$t->check('closing a partition and opening another resets its counter', 200 === $send($payload(1, 5, null, 1, true))
    && 200 === $send($payload(1, 6, 1, 2)) && 1 === $evidence(1)['bytes']);
$t->check('health reading cannot change native task or session states',
    [3, 3, 2] === array_map('intval', $pdo->query('SELECT taskStateID FROM tasks WHERE taskID < 9 ORDER BY taskID')->fetchAll(\PDO::FETCH_COLUMN))
    && 3 === (int)$pdo->query('SELECT msState FROM multicastSessions WHERE msID=5')->fetchColumn());

$pdo->exec("INSERT INTO sites (siteID, siteName) VALUES (1, 'fixture')");
$pdo->exec('INSERT INTO siteUserMembers (sumSiteID, sumUserID) VALUES (1, 1)');
$pdo->exec('INSERT INTO siteHostMembers (shmSiteID, shmHostID) VALUES (1, 1)');
$bounded = $headers + ['SNAP_PERMS' => 'task.view'];
$scoped = wsafeRequest(__FILE__, $database, 'GET', '/fog/api/v2/tasks/2', '', $bounded, false);
$t->check('a scoped user cannot read a different site participant', 404 === (int)$scoped['status']);
$list = wsafeRequest(__FILE__, $database, 'GET', '/fog/api/v2/tasks?fields=id,health', '', $bounded, false);
$rows = json_decode($list['body'], true)['data'] ?? [];
$t->check('the scoped collection includes health for the visible participant only', 200 === (int)$list['status']
    && [1] === array_map('intval', array_column($rows, 'id')) && isset($rows[0]['health']));
$t->finish();
