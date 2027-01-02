<?php
/**
 * The agent's snapin path leaves a deploy task alone (#1875).
 *
 * A deploy queued with snapins creates its snapin job when the task is
 * created, because those snapins run on the system the image puts down. The
 * legacy client refuses them until then ('it', SnapinClient::json()). The
 * agent path did not: State handed the queue out next to the deploy, the
 * agent ran a snapin on the OLD system, and close() then completed the
 * host's active task -- the deploy. The task left Active Tasks before the
 * machine PXE booted, and the machine fell through to the iPXE menu.
 *
 * Pinned by driving the real methods with in-memory objects, not by reading
 * the source:
 *
 *   - close() on the last snapin leaves a deploy task's state unchanged,
 *     and still completes a snapin-only task (the control).
 *   - queue() hands out nothing while a deploy task is active.
 *
 * Usage: php tests/agent-snapins-leave-deploy-task.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('agent-snapins-leave-deploy-task');
$db = FogTestHarness::fakeDb();
// No snapin task left in the job: close() takes its "last one" branch.
$db->pdo->countValue = 0;
// The host's active task, which TaskManager looks up before it moves the row.
$taskUpdates = [];
$activeType = 0;
$db->responder = function ($sql, $params) use (&$taskUpdates, &$activeType) {
    // The reads of SnapinTaskManager::surplusTasks(): the host of the job, and
    // its active tasks of the types that the query names.
    if (0 === strpos($sql, 'SELECT `sjHostID` AS `host`')) {
        return [['host' => 1]];
    }
    if (preg_match('/^SELECT `taskID`, `taskHostID` FROM `tasks`.*`taskTypeID` IN \(([\d,]+)\)/', $sql, $m)
        && !in_array((string)$activeType, explode(',', $m[1]), true)
    ) {
        return [];
    }
    if (preg_match('/^\s*UPDATE `tasks`/', $sql)) {
        $taskUpdates[] = array_map('intval', array_values($params));
        return [];
    }
    if (false !== strpos($sql, 'SELECT `taskID`, `taskHostID` FROM `tasks`')) {
        return [['taskID' => 9, 'taskHostID' => 1]];
    }
    // The locked reads of a live snapin job and snapin task (#3447).
    if (preg_match('/^SELECT `(sjID|stID)` FROM .* FOR UPDATE$/', $sql, $m)) {
        return [[$m[1] => (int)$params[':id']]];
    }
    return null;
};

use FOG\Agent\Snapins;
use FOG\Items\Host;
use FOG\Items\Snapin;
use FOG\Items\SnapinJob;
use FOG\Items\SnapinTask;
use FOG\Items\Task;
use FOG\Items\TaskType;

/**
 * Records what would be written instead of writing it.
 */
class SpyTask extends Task
{
    public $saved = [];
    public function save()
    {
        $this->saved[] = (int)$this->get('stateID');
        return $this;
    }
}
class SpySnapinJob extends SnapinJob
{
    public function save()
    {
        return $this;
    }
}
class SpySnapinTask extends SnapinTask
{
    public $snapin;
    public function getSnapin()
    {
        return $this->snapin;
    }
    public function save()
    {
        return $this;
    }
}
class StubHost extends Host
{
    public $parts = [];
    public function get($key = '')
    {
        if (array_key_exists($key, $this->parts)) {
            return $this->parts[$key];
        }
        return parent::get($key);
    }
}

/**
 * A host whose active task has the given type, with one live snapin job.
 *
 * @param int $typeID the active task's type
 *
 * @return array [StubHost, SpyTask, SpySnapinTask]
 */
function snapinFixture($typeID)
{
    $queued = Snapins::getQueuedState();
    $Task = (new SpyTask())
        ->set('id', 9)
        ->set('typeID', $typeID)
        ->set('hostID', 1)
        ->set('stateID', $queued);
    $Job = (new SpySnapinJob())
        ->set('id', 4)
        ->set('hostID', 1)
        ->set('stateID', $queued);
    $Snapin = (new Snapin())
        ->set('id', 2)
        ->set('name', 'probe')
        ->set('file', 'probe.exe');
    $SnapinTask = (new SpySnapinTask())
        ->set('id', 7)
        ->set('jobID', 4)
        ->set('snapinID', 2)
        ->set('stateID', $queued);
    $SnapinTask->snapin = $Snapin;
    $Host = (new StubHost())->set('id', 1)->set('name', 'host1');
    $Host->parts = ['task' => $Task, 'snapinjob' => $Job];
    return [$Host, $Task, $SnapinTask];
}

$t = new FogChecks();
$queued = (int)Snapins::getQueuedState();
$complete = (int)Snapins::getCompleteState();

/*
 * 1. The control: a snapin-only task completes with its last snapin. If
 *    this fails, the fixture does not reach the branch, and check 2 proves
 *    nothing.
 */
$activeType = TaskType::ALL_SNAPINS;
list($Host, $Task, $SnapinTask) = snapinFixture($activeType);
$t->check('the fixture task is valid', $Task->isValid());
Snapins::close($Host, $SnapinTask, 0, 'ok');
$t->check(
    'the last snapin completes a snapin-only task',
    1 === count($taskUpdates)
    && in_array($complete, $taskUpdates[0], true)
    && in_array(9, $taskUpdates[0], true)
);

/*
 * 2. The bug: the same close with a deploy active leaves the deploy alone.
 */
$activeType = TaskType::DEPLOY;
list($Host, $Task, $SnapinTask) = snapinFixture($activeType);
$before = count($taskUpdates);
Snapins::close($Host, $SnapinTask, 0, 'ok');
$t->check(
    'close() writes nothing to a deploy task',
    [] === $Task->saved && $before === count($taskUpdates)
);
$t->check(
    'the deploy task is still queued',
    $queued === (int)$Task->get('stateID')
);

/*
 * 3. And the agent is not handed the deploy's snapins in the first place:
 *    queue() answers empty without reading the job's snapin tasks. Reading
 *    them is the failure, so it is caught and counted, not left to fatal.
 */
list($Host, $selected) = snapinFixture(TaskType::DEPLOY);
$db->pdo->log = $db->log = [];
try {
    $queue = Snapins::queue($Host, false, '', $selected);
} catch (\Throwable $e) {
    $queue = null;
}
$read = preg_grep('/`snapinTasks`/', array_merge($db->pdo->log, $db->log));
$t->check('queue() is empty while a deploy is active', [] === $queue);
$t->check('queue() never reads the snapin tasks of a deploy', [] === $read);

$t->finish();
