<?php
/**
 * A Wake-up task must leave the host's other tasks alone (#2744).
 *
 * THE FAILURE. Host::createImagePackage() reused the host's live task for a
 * Wake-up (type 14), marked it in progress and then complete. For a host with
 * a queued snapin task, that ended the snapin task without running it.
 *
 * THE RULE. A Wake-up sends Wake-on-LAN and logs itself as its own completed
 * row, as it does on a host with no task. It never changes the state, type or
 * fields of another task. Group::createImagePackage() writes no task row for
 * a Wake-up, so it cannot touch one; the group case pins that.
 *
 * Drives the real methods against the suite's fake database (the same
 * fixture shape as deploy-cancels-leftover-snapins.test.php). The captured
 * INSERT and UPDATE statements are what the assertions read.
 *
 * Usage: php tests/wakeup-keeps-queued-task.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGCore;
use FOG\Items\Group;
use FOG\Items\Host;
use FOG\Router\Route;

require __DIR__ . '/lib/fog-test-harness.php';

// A code path under test can end the process with exit status 0. CI would
// read that as a pass, so a run that ends before its final report fails.
$GLOBALS['reported'] = false;
register_shutdown_function(function () {
    if (!$GLOBALS['reported']) {
        fwrite(STDERR, "FAIL: test ended before its final report\n");
        exit(1);
    }
});

FogTestHarness::boot('wakeup-keeps-queued-task');
$db = FogTestHarness::fakeDb();

/**
 * Stands in for FOGURLRequests so no socket is opened.
 */
class AlwaysOnline
{
    public function isAvailable($ip, $timeout = 1, $port = -1)
    {
        return [true];
    }

    // wakeUp() posts to each node; the test sends nothing.
    public function process($urls, $method = 'GET', $data = null, $sendAsJSON = false, $auth = false, $callback = false, $file = false, $timeout = false, $headers = false)
    {
        return [];
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new AlwaysOnline());

$fails = [];
$checks = 0;
// Named for this file: PHPStan reads tests/ as one program, and another
// test's global check() has a different signature.
function wakeCheck($what, $ok, &$fails, &$checks)
{
    $checks++;
    if (!$ok) {
        $fails[] = $what;
    }
}

/**
 * One database row for $class: every column the model declares, '' unless
 * $values names it.
 */
function row($class, array $values)
{
    $obj = FOGCore::getClass($class);
    $p = new \ReflectionProperty($obj, 'databaseFields');
    $p->setAccessible(true);
    $row = [];
    foreach ($p->getValue($obj) as $column) {
        $row[$column] = '';
    }
    return array_merge($row, $values);
}

// The active task rows the `tasks` reads answer with.
$GLOBALS['activeTasks'] = [];
$macRow = row('MACAddressAssociation', ['hmID' => 1, 'hmHostID' => 1,
    'hmMAC' => '00:11:22:33:44:55', 'hmPrimary' => 1]);
$fixture = [
    'hosts' => [
        array_merge($macRow, row('Host', ['hostID' => 1,
            'hostName' => 'host1', 'hostPending' => 0])),
    ],
    'hostMAC' => [$macRow],
    'taskTypes' => [
        row('TaskType', ['ttID' => 1, 'ttName' => 'Deploy', 'ttIcon' => 'd.png',
            'ttType' => 'fog', 'ttIsAccess' => 'both']),
        row('TaskType', ['ttID' => 12, 'ttName' => 'All Snapins', 'ttIcon' => 's.png',
            'ttType' => 'snapin', 'ttIsAccess' => 'both']),
        row('TaskType', ['ttID' => 14, 'ttName' => 'Wake-up', 'ttIcon' => 'w.png',
            'ttType' => 'fog', 'ttIsAccess' => 'both']),
    ],
];
$db->pdo = new class($fixture) extends FogFakePdo {
    private $fx;
    public function __construct(array $fx)
    {
        $this->fx = $fx;
    }
    public function prepare($sql)
    {
        $this->log[] = $sql;
        $lock = $this->lockStatement($sql);
        if (null !== $lock) {
            return $lock;
        }
        preg_match('/FROM `(\w+)`/', $sql, $m);
        $rows = $this->fx[$m[1] ?? ''] ?? [];
        if (preg_match('/^\s*SELECT\s+COUNT/i', $sql)) {
            $n = count($rows);
            return new FogFakeStatement([[0 => $n, 'cnt' => $n, 'total' => $n]]);
        }
        return new FogFakeStatement($rows);
    }
};

$inserts = [];
$updates = [];
$db->responder = function ($sql, $params) use ($fixture, &$inserts, &$updates) {
    if (preg_match('/^\s*INSERT INTO `(\w+)`/i', $sql, $m)) {
        $inserts[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        return [];
    }
    if (preg_match('/^\s*UPDATE `(\w+)`/i', $sql, $m)) {
        $updates[] = ['table' => $m[1], 'sql' => $sql, 'params' => $params];
        return [];
    }
    if (false !== stripos($sql, 'information_schema')) {
        return [];
    }
    if (false !== strpos($sql, 'FROM `sites` WHERE `siteCatchAll` IS NULL')) {
        return ['cnt' => 0];
    }
    if (!preg_match('/FROM `(\w+)`/i', $sql, $m)) {
        return null;
    }
    $table = $m[1];
    if (preg_match('/SELECT\s+COUNT/i', $sql)) {
        $n = count($fixture[$table] ?? []);
        return [['total' => $n, 'cnt' => $n, 0 => $n]];
    }
    if ('globalSettings' === $table) {
        return [];
    }
    if ('tasks' === $table) {
        $rows = $GLOBALS['activeTasks'];
        // A read by id gets only the rows it names.
        if (preg_match('/`taskID` IN \(([\d,]+)\)/', $sql, $in)) {
            $ids = explode(',', $in[1]);
            $rows = array_values(array_filter($rows, function ($row) use ($ids) {
                return in_array((string)$row['taskID'], $ids, true);
            }));
        }
    } else {
        $rows = $fixture[$table] ?? [];
    }
    if (preg_match('/WHERE `(\w+)`=:id\b/', $sql, $m)) {
        $id = $params[':id'] ?? $params['id'] ?? null;
        foreach ($rows as $row) {
            if ((string)($row[$m[1]] ?? '') === (string)$id) {
                return $row;
            }
        }
        return [];
    }
    return $rows;
};

/**
 * The object the callers pass: the tasktype getter's output.
 */
function taskTypeObject($id)
{
    Route::indiv('tasktype', $id);
    return json_decode(Route::getData());
}

/**
 * Every statement written to $table, of the given list.
 */
function writesTo(array $list, $table)
{
    return array_values(array_filter($list, function ($w) use ($table) {
        return $table === $w['table'];
    }));
}

/**
 * True when a write binds the given task id as its key.
 */
function bindsTaskId(array $write, $id)
{
    return in_array($id, array_map('intval', array_values($write['params'])), true);
}

$wakeup = taskTypeObject(14);
wakeCheck('fixture: tasktype 14 is a wake-up', $wakeup && 14 === (int)$wakeup->id, $fails, $checks);

/**
 * Wake host 1 through Host::createImagePackage().
 */
function wakeHost($wakeup)
{
    global $inserts, $updates;
    $inserts = [];
    $updates = [];
    $error = '';
    try {
        (new Host(1))->createImagePackage(
            $wakeup, 'Wake', false, false, false, false, 'tester'
        );
    } catch (\Exception $e) {
        $error = $e->getMessage();
    }
    return $error;
}

// 1. A host with NO task: the Wake-up writes its own row and completes it.
$error = wakeHost($wakeup);
wakeCheck('wake-up with no task throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
// The fake database returns no insert id, so each save() of the new row is
// another INSERT: assert "its own row", not an exact count.
wakeCheck('wake-up with no task inserts its own task row', count(writesTo($inserts, 'tasks')) >= 1, $fails, $checks);

// 2. A host with a queued All Snapins task (id 77): that task is untouched.
$GLOBALS['activeTasks'] = [array_merge($fixture['taskTypes'][1],
    row('Task', ['taskID' => 77, 'taskHostID' => 1,
    'taskTypeID' => 12, 'taskStateID' => 1]))];
$error = wakeHost($wakeup);
wakeCheck('wake-up over a queued snapin task throws nothing (got: ' . $error . ')', '' === $error, $fails, $checks);
$touched = array_filter(
    array_merge(writesTo($inserts, 'tasks'), writesTo($updates, 'tasks')),
    function ($w) {
        return bindsTaskId($w, 77);
    }
);
wakeCheck('wake-up never writes the queued snapin task (task 77)', 0 === count($touched), $fails, $checks);
wakeCheck('wake-up over a queued snapin task writes its own task row', count(writesTo($inserts, 'tasks')) >= 1, $fails, $checks);
$GLOBALS['activeTasks'] = [];

// 3. Group Wake-up (WOL on): no task row is written at all.
$Group = (new Group())->set('name', 'selection')->set('hosts', [1]);
$GLOBALS['activeTasks'] = [array_merge($fixture['taskTypes'][1],
    row('Task', ['taskID' => 77, 'taskHostID' => 1,
    'taskTypeID' => 12, 'taskStateID' => 1]))];
$inserts = [];
$updates = [];
$error = '';
try {
    $Group->createImagePackage(
        $wakeup, 'Wake', false, false, false, true, 'tester', '',
        false, true
    );
} catch (\Exception $e) {
    $error = $e->getMessage();
}
wakeCheck('group wake-up writes no task row and updates none', 0 === count(writesTo($inserts, 'tasks')) && 0 === count(writesTo($updates, 'tasks')), $fails, $checks);

// 4. Every member holds a queued Deploy (id 78). A Wake-up still runs (#3583);
//    a second Deploy is still refused.
$GLOBALS['activeTasks'] = [array_merge($fixture['taskTypes'][0],
    row('Task', ['taskID' => 78, 'taskHostID' => 1,
    'taskTypeID' => 1, 'taskStateID' => 1]))];
$groupTask = function ($taskType) use ($Group) {
    try {
        $Group->createImagePackage(
            $taskType, 'Busy', false, false, false, true, 'tester', '',
            false, true
        );
    } catch (\Exception $e) {
        return $e->getMessage();
    }
    return '';
};
$inserts = [];
$updates = [];
$error = $groupTask($wakeup);
wakeCheck('group wake-up of a busy group is not refused (got: ' . $error . ')', '' === $error, $fails, $checks);
wakeCheck('group wake-up of a busy group writes no task', 0 === count(writesTo($inserts, 'tasks')) && 0 === count(writesTo($updates, 'tasks')), $fails, $checks);
$error = $groupTask(taskTypeObject(1));
wakeCheck('group deploy of a busy group is refused (got: ' . $error . ')', 'No hosts available to task' === $error, $fails, $checks);
$GLOBALS['activeTasks'] = [];

$GLOBALS['reported'] = true;
if (count($fails)) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    echo count($fails) . " of $checks checks failed\n";
    FogTestHarness::verdict(1);
}
echo "PASS: $checks checks\n";
FogTestHarness::verdict(0);
