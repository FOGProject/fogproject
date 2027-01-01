<?php
/**
 * Tasks > Logs shows one event at the same time as Tasks > Recent (#3732).
 *
 * Both lists run through DataTables CGI with a display zone that is not UTC.
 * The two events are on two days in UTC and on two other days in that zone.
 *
 * Set FOG_TEST_DSN and, if needed, FOG_TEST_USER and FOG_TEST_PASS.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Pages\TaskManagement;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task log display time: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/api-write-safety-db.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// Storage is UTC once the boundary is recorded. The viewer is in Chicago.
$zone = static function (): void {
    FogTestHarness::setStatic('StorageEpoch', '_row', false);
    // An earlier read found no row, and that starts a pause.
    FogTestHarness::setStatic('FOGBase', '_nextRead', []);
    FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');
};

if ($database = getenv('FOG_TASKLOG_TIME_DB')) {
    FogTestHarness::boot('task-log-display-time-child');
    $pdo = wsafePdo($database);
    $pdo->exec("SET SESSION time_zone = '+00:00'");
    efdBind($pdo, $database);
    $zone();
    $method = (string)getenv('FOG_TASKLOG_TIME_METHOD');
    (new \ReflectionClass(TaskManagement::class))->newInstanceWithoutConstructor()->{$method}();
    exit(0);
}

if (problemCgiBinary() === '') {
    FogTestHarness::failIfCiLacksCgi('task log display time');
    echo "SKIP task log display time: php-cgi not found\n";
    exit(0);
}

$pdo = efdBoot('tasklogtime');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$pdo->exec("SET SESSION time_zone = '+00:00'");
$pdo->exec("INSERT INTO storageEpoch (seBoundary, seZone) VALUES ('2000-01-01 00:00:00', 'UTC')");
$zone();
$pdo->exec("INSERT INTO taskStates (tsID, tsName) VALUES (4, 'Complete'), (5, 'Failed')");
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon) VALUES (1, 'Deploy', '')");
$pdo->exec("INSERT INTO hosts (hostID, hostName) VALUES (1, 'example-a')");
// Stored in UTC. In Chicago: March 1 at 20:30, and March 2 at 01:00.
$events = [11 => '2026-03-02 02:30:00', 12 => '2026-03-02 07:00:00'];
foreach ($events as $id => $stored) {
    $pdo->exec(
        'INSERT INTO tasks (taskID, taskName, taskHostID, taskStateID, taskTypeID, taskCreateTime, taskStateChangedTime) '
        . "VALUES ($id, 'example', 1, 4, 1, '$stored', '$stored')"
    );
    $pdo->exec(
        'INSERT INTO taskLog (id, taskID, taskStateID, logHostID, logHostName, logType, logText, createTime) '
        . "VALUES ($id, $id, 4, 1, 'example-a', 'error', 'example', '$stored')"
    );
}

$t = new FogChecks();
$call = static function (string $method, string $key, array $extras = []) use ($database): array {
    $column = ['data' => $key, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '']];
    $result = problemCgi(
        __FILE__,
        $method,
        wsafeEnv($database, [
            'FOG_TASKLOG_TIME_DB' => $database,
            'FOG_TASKLOG_TIME_METHOD' => $method,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        ]),
        http_build_query($extras + ['columns' => [$column], 'start' => 0, 'length' => 10, 'logtypes' => 'all'])
    );
    $payload = json_decode($result['body'], true);
    if (!is_array($payload) || !isset($payload['data'])) {
        fwrite(STDERR, "$method CGI status {$result['status']}: {$result['log']}\n");
        return [];
    }
    return $payload;
};
$order = static function (string $dir): array {
    return ['order' => [['column' => 0, 'dir' => $dir]]];
};

$logs = $call('getTaskLogs', 'logtime', $order('asc'));
$recent = $call('getRecentTasks', 'statechanged', $order('asc'));
$log = $logs['data'][0] ?? [];
$task = $recent['data'][0] ?? [];
$t->check('Logs shows the time in the display zone', ($log['logtime'] ?? null) === '2026-03-01 20:30:00');
$t->check(
    'Logs and Recent show one time for one event',
    isset($log['logtime'], $task['statechanged']) && $log['logtime'] === $task['statechanged']
);
$t->check(
    'Logs and Recent use one display format',
    isset($log['logtime__display'], $task['statechanged__display'])
    && $log['logtime__display'] === $task['statechanged__display']
);
$t->check('Logs sorts oldest first over a change of day', array_column($logs['data'] ?? [], 'id') == [11, 12]);
$desc = $call('getTaskLogs', 'logtime', $order('desc'));
$t->check('Logs sorts newest first over a change of day', array_column($desc['data'] ?? [], 'id') == [12, 11]);

$t->check('the filter panel treats the time as a date', ($logs['_searchtypes']['logtime'] ?? null) === 'date');
// A day the viewer picks is their day, not the UTC day.
foreach (['2026-03-01' => [11], '2026-03-02' => [12]] as $day => $ids) {
    $found = $call('getTaskLogs', 'logtime', ['searchBuilder' => [
        'logic' => 'AND',
        'criteria' => [['origData' => 'logtime', 'condition' => '=', 'value' => [$day]]]
    ]]);
    $t->check("a date filter on $day finds the event of that day", array_column($found['data'] ?? [], 'id') == $ids);
}

// The failure report of the multicast client list reads the same row.
$method = new \ReflectionMethod(TaskManagement::class, '_failureReports');
$method->setAccessible(true);
$fail = $method->invoke(null, [11])[11] ?? [];
$t->check(
    'the failure report shows the same time',
    isset($log['logtime__display'], $fail['failTime__display'])
    && $fail['failTime'] === $log['logtime']
    && $fail['failTime__display'] === $log['logtime__display']
);

$t->finish();
