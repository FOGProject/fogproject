<?php
/**
 * Active Tasks says when FOS never reported back after a boot (#4487).
 *
 * TaskBootArm::arm() stores when a computer got its boot files, and
 * service/hostinfo.php fills the report token hash when FOS starts. A queued
 * task with the first and not the second has a computer whose FOS did not
 * start. This runs the real getActiveTasks() on one task for each case, and
 * reads the `noReport` of each row.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/task-no-report-hint-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP no-report hint: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Items\TaskType;
use FOG\Pages\TaskManagement;

require_once __DIR__ . '/lib/edit-field-db.php';

/** Serves $body for php://input, which the CLI leaves empty. */
class NrhBody
{
    /** @var string the request body */
    public static $body = '';
    /** @var resource|null */
    public $context;
    /** @var int */
    private $_pos = 0;

    public function stream_open($path, $mode, $options, &$opened)
    {
        return 'php://input' === strtolower($path);
    }

    public function stream_read($count)
    {
        $chunk = substr(self::$body, $this->_pos, $count);
        $this->_pos += strlen($chunk);
        return $chunk;
    }

    public function stream_eof()
    {
        return $this->_pos >= strlen(self::$body);
    }

    public function stream_stat()
    {
        return [];
    }
}

$pdo = efdBoot('noreport');
class NrhTaskPage extends TaskManagement
{
    use EfdPageStub;
}

$t = new FogChecks();
$GLOBALS['node'] = 'task';
$page = new NrhTaskPage();
$grid = static function (string $method, array $request = []) use ($page): array {
    NrhBody::$body = http_build_query($request + ['draw' => 1, 'start' => 0, 'length' => 100]);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', NrhBody::class);
    try {
        $page->$method();
    } catch (EfdSent $e) {
        return $e->body;
    } finally {
        stream_wrapper_restore('php');
    }
    return [];
};

// ------------------------------------------------------------- the cases

$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES (1, 'lab')");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageEngine`)"
    . " VALUES (1, 'clone', 'clone', 1, 1, 'partclone'), (2, 'wim', 'wim', 1, 1, 'wim')"
);
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES (1, 'Deploy', '', 'type=down'),"
    . " (2, 'Capture', '', 'type=up'), (4, 'Memtest', '', ''), (8, 'Multi-Cast', '', 'type=down mc=yes'),"
    . " (10, 'Inventory', '', 'mode=autoreg'), (200, 'My deploy', '', 'type=down'),"
    . " (201, 'My multicast', '', 'type=down mc=yes')"
);
$t->check(
    'the custom types are what the cases need',
    in_array(200, TaskType::imagingIDs(), true) && !in_array(200, TaskType::multicastIDs(), true)
        && in_array(201, TaskType::multicastIDs(), true)
);
$now = time();
$old = $now - 360;
// What differs from a queued deploy of a partclone image to a registered
// computer, with a boot 6 minutes ago and no report; and whether it has a hint.
$cases = [
    'a queued task, 6 minutes after the boot' => [[], true],
    '4 minutes after the boot' => [['taskBootTime' => $now - 240], false],
    'no boot' => [['taskBootTime' => 0], false],
    'FOS reported' => [['taskReportTokenHash' => str_repeat('a', 64)], false],
    'checked in' => [['taskStateID' => 2], false],
    'in progress' => [['taskStateID' => 3], false],
    'Memtest' => [['taskTypeID' => TaskType::MEMTEST, 'taskImageID' => null], false],
    'an unregistered computer' => [['taskHostID' => null, 'taskMAC' => 'aa:bb:cc:dd:ee:ff'], false],
    'a host ID of 0' => [['taskHostID' => 0], false],
    'a WinPE deployment' => [['taskImageID' => 2], false],
    'a WinPE capture' => [['taskTypeID' => 2, 'taskImageID' => 2], false],
    'a WinPE deployment of a custom type' => [['taskTypeID' => 200, 'taskImageID' => 2], false],
    'a restore of archived generation 0' => [['taskImageID' => 2, 'taskArchiveGeneration' => 0], true],
    'a restore of archived generation 3' => [['taskImageID' => 2, 'taskArchiveGeneration' => 3], true],
    'a multicast of a wim image' => [['taskTypeID' => 8, 'taskImageID' => 2], true],
    'a custom multicast of a wim image' => [['taskTypeID' => 201, 'taskImageID' => 2], true],
    'an inventory with no image' => [['taskTypeID' => 10, 'taskImageID' => null], true],
    'an inventory of a host with a wim image' => [['taskTypeID' => 10, 'taskImageID' => 2], true],
    'a deployment whose image is gone' => [['taskImageID' => null], true],
];
$add = static function (array $row) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`) VALUES ('
        . implode(', ', array_fill(0, count($row), '?')) . ')'
    )->execute(array_values($row));
    return (int)$pdo->lastInsertId();
};
$base = [
    'taskName' => 'task', 'taskHostID' => 1, 'taskStateID' => 1, 'taskTypeID' => 1,
    'taskImageID' => 1, 'taskBootTime' => $old
];
$ids = [];
foreach ($cases as $what => list($change)) {
    $ids[$what] = $add($change + $base);
}

// --------------------------------------------------------------- the rows

$reply = $grid('getActiveTasks');
$rows = array_column($reply['data'] ?? [], null, 'id');
$sentence = 'FOG sent the boot files at '
    . FogTestHarness::callStatic('FOGBase', 'formatTime', [
        '@' . $old, FogTestHarness::callStatic('FOGBase', 'displayFormat')
    ])
    . '. FOS has not reported back.';
foreach ($cases as $what => list(, $hint)) {
    $got = $rows[$ids[$what]]['noReport'] ?? null;
    $t->check(
        "$what: " . ($hint ? 'the hint' : 'no hint') . ', got ' . json_encode($got),
        ($hint ? $sentence : '') === $got
    );
}
$t->check(
    'the response has no reportTokenHash',
    [] !== $rows && false === stripos((string)json_encode($reply), 'reportTokenHash')
);
$t->check('the hint is no column that a request can filter by', !isset($reply['_searchtypes']['noReport']));

// The time is in the zone of the viewer, as the other times of the table are.
$zone = FogTestHarness::getStatic('FOGBase', '_displayTimeZone');
FogTestHarness::setStatic('FOGBase', '_displayTimeZone', new \DateTimeZone('Asia/Tokyo'));
$first = $ids['a queued task, 6 minutes after the boot'];
$tokyo = array_column($grid('getActiveTasks')['data'] ?? [], 'noReport', 'id')[$first] ?? '';
$t->check(
    "the time is in the zone of the viewer: $tokyo",
    false !== strpos($tokyo, (new \DateTime('@' . $old))->setTimezone(new \DateTimeZone('Asia/Tokyo'))
        ->format(FogTestHarness::callStatic('FOGBase', 'displayFormat')))
);
FogTestHarness::setStatic('FOGBase', '_displayTimeZone', $zone);

// ----------------------------------------------- the clock is a parameter

$hints = static function (array $taskIDs, int $at): array {
    return FogTestHarness::callStatic(TaskManagement::class, '_noReportHints', [$taskIDs, $at]);
};
$t->check('300 seconds after the boot: no hint', [] === $hints([$first], $old + 300));
$t->check('301 seconds after the boot: the hint', [$first] === array_keys($hints([$first], $old + 301)));
$t->check('only the tasks of the page are read', [$first] === array_keys($hints([$first], $now)));

$link = FogTestHarness::getStatic('FOGBase', 'DB');
$last = $link->lastSql ?? null;
$t->check('an empty page runs no query', [] === $hints([], $now) && $last === ($link->lastSql ?? null));

// --------------------------------------------- a user who can only view tasks

FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['task.view']]);
$viewed = array_column($grid('getActiveTasks')['data'] ?? [], 'noReport', 'id');
$t->check('a user who can only view tasks gets the hint', $sentence === ($viewed[$first] ?? null));
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);

// ------------------------------------------------------------ Recent Tasks

$add(['taskStateID' => 4] + $base);
$recent = $grid('getRecentTasks', ['typegroup' => 'all'])['data'] ?? [];
$t->check('Recent Tasks has no such field', 1 === count($recent) && !array_key_exists('noReport', $recent[0]));

$pdo->exec('DELETE FROM `tasks`');
$t->check('an empty table answers with no rows', [] === ($grid('getActiveTasks')['data'] ?? null));

$t->finish();
