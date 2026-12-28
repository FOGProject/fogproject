<?php
/**
 * The time in a new task name is in the install's display zone (#4078).
 *
 * Host::createImagePackage() and Group::createImagePackage() append
 * " - <host or group> <time>" to the task name. Storage is in UTC, and the
 * name used the storage zone, so an America/Chicago server named a task of
 * 12:00 "... 18:00:00". Every user reads the same stored name, so it uses
 * FOG_TZ_INFO and not the zone of the user who made the task.
 *
 * Rules pinned:
 *
 *   - the name ends with the FOG_TZ_INFO time;
 *   - the date columns written beside it stay in UTC;
 *   - a session join by name appends no time.
 *
 * The real methods run; only the database is faked.
 *
 * Usage: php tests/task-name-time-zone.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Items\Image;
use FOG\Items\Task;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-name-time-zone');
$db = FogTestHarness::fakeDb();

/** Every INSERT the fake database saw: [table, bound values]. */
$inserts = [];
$db->responder = function ($sql, $params) use (&$inserts) {
    // The boundary row: this install stores dates in UTC.
    if (false !== strpos($sql, 'FROM `storageEpoch`')) {
        return [
            'seBoundary' => '2026-01-01 00:00:00',
            'seZone' => 'America/Chicago',
            'seDbZone' => 'UTC',
            'seSchema' => 396
        ];
    }
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = [$m[1], $params];
        return [];
    }
    return null;
};
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'America/Chicago');

/**
 * A task type, as the callers pass it: the tasktype getter's result.
 *
 * @param int  $id     the type's id
 * @param bool $snapin true for a snapin tasking
 *
 * @return object
 */
function taskType($id, $snapin)
{
    return (object)[
        'id' => $id,
        'name' => 'type',
        'initIDs' => [$id],
        'isImagingTask' => false,
        'isSnapinTasking' => $snapin,
        'isDeploy' => false,
        'isCapture' => false,
        'isMulticast' => false,
        'isSnapinTask' => $snapin
    ];
}

/**
 * Runs one tasking and collects what it wrote.
 *
 * @param callable $work the tasking
 *
 * @return array rows (the INSERTs), chicago and utc (every second the
 *               tasking could have used, in each zone)
 */
function tasking(callable $work)
{
    global $inserts;
    $inserts = [];
    $from = time();
    $work();
    $to = time();
    $out = ['rows' => $inserts, 'chicago' => [], 'utc' => []];
    $zone = new \DateTimeZone('America/Chicago');
    for ($at = $from; $at <= $to; ++$at) {
        $out['utc'][] = gmdate('Y-m-d H:i:s', $at);
        $out['chicago'][] = (new \DateTime('@' . $at))
            ->setTimezone($zone)
            ->format('Y-m-d H:i:s');
    }
    return $out;
}

/**
 * The values one tasking bound for one column of one table.
 *
 * @param array  $run    what tasking() returned
 * @param string $table  the table
 * @param string $column the placeholder's name, without its row suffix
 *
 * @return array
 */
function written(array $run, $table, $column)
{
    $out = [];
    foreach ($run['rows'] as list($name, $params)) {
        if ($table !== $name) {
            continue;
        }
        foreach ($params as $key => $value) {
            if (preg_match('/^:?' . $column . '_(\d+|insert)$/', $key)) {
                $out[] = $value;
            }
        }
    }
    return $out;
}

/**
 * Whether there are values, and each one is a prefix plus one of the times.
 *
 * @param array  $values the values
 * @param string $prefix the text before the time
 * @param array  $times  the times it can end with
 *
 * @return bool
 */
function allEndWith(array $values, $prefix, array $times)
{
    foreach ($values as $value) {
        $time = substr((string)$value, strlen($prefix));
        if (0 !== strncmp((string)$value, $prefix, strlen($prefix)) || !in_array($time, $times, true)) {
            return false;
        }
    }
    return count($values) > 0;
}

$host = function () {
    $h = new Host();
    return $h->set('id', 1)
        ->set('name', 'pc1')
        ->set('task', new Task())
        ->set('imagename', new Image());
};

$t = new FogChecks();

// --- Host::createImagePackage() ---------------------------------------------

$run = tasking(function () use ($host) {
    $host()->createImagePackage(taskType(99, false), 'inv');
});
$t->check(
    'a host task name ends with the FOG_TZ_INFO time',
    allEndWith(written($run, 'tasks', 'taskName'), 'inv - pc1 ', $run['chicago'])
);
$t->check(
    'the created time of a host task stays UTC',
    allEndWith(written($run, 'tasks', 'taskCreateTime'), '', $run['utc'])
);

// A join by session name: the name is the session's, with no time.
$run = tasking(function () use ($host) {
    $host()->createImagePackage(
        taskType(99, false),
        'room 5',
        false,
        false,
        false,
        false,
        '',
        '',
        true
    );
});
$t->check(
    'a session join appends no time to the name',
    ['room 5'] === written($run, 'tasks', 'taskName')
);

// --- Group::createImagePackage() --------------------------------------------

// A single snapin: the arm that writes a date column beside the task rows.
$run = tasking(function () {
    (new Group())
        ->set('id', 9)
        ->set('name', 'lab')
        ->set('hosts', [1, 2])
        ->createImagePackage(taskType(13, true), 'snap', false, false, 5);
});
$names = written($run, 'tasks', 'name');
$t->check(
    'every task name of a group ends with the FOG_TZ_INFO time',
    2 === count($names) && allEndWith($names, 'snap - lab ', $run['chicago'])
);
$times = written($run, 'snapinJobs', 'createdTime');
$t->check(
    'the created time of a group snapin job stays UTC',
    2 === count($times) && allEndWith($times, '', $run['utc'])
);

$t->finish();
