<?php
/**
 * The reboot_rerun return-code class for snapins (forum 18343).
 *
 * An installer that answers "not complete, reboot needed" (11641 from
 * Siemens TIA Portal, -125071 from NI Package Manager) needs the host to
 * reboot and then run the same task again. The class reboot_rerun puts the
 * task back in the queue and counts it. Past the snapin's limit (default
 * Snapin::REBOOT_RERUNS_DEFAULT) the next answer fails the task, so an
 * installer that always asks for a reboot cannot loop forever.
 *
 * Pinned by driving the real Snapins::close() and Snapins::parseReturnCodes()
 * with in-memory objects, not by reading the source:
 *
 *   - close() on a reboot_rerun code queues the task again and counts it.
 *   - close() at the cap fails the task, with the limit in its details.
 *   - A negative code parses.
 *   - A table with the default (software) class list ignores the class.
 *
 * Usage: php tests/snapin-reboot-rerun.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-reboot-rerun');
$db = FogTestHarness::fakeDb();
// No snapin task left in the job: a completed task takes the "last one" branch.
$db->pdo->countValue = 0;
// The locked reads of a live task, snapin job and snapin task (#3447).
$db->responder = function ($sql, $params) {
    if (false !== strpos($sql, 'SELECT `taskID`, `taskHostID` FROM `tasks`')) {
        return [['taskID' => 9, 'taskHostID' => 1]];
    }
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
    public function save()
    {
        return $this;
    }
}
class SpySnapinJob extends SnapinJob
{
    public $saved = [];
    public function save()
    {
        $this->saved[] = (int)$this->get('stateID');
        return $this;
    }
}
class SpySnapinTask extends SnapinTask
{
    public $snapin;
    // The row as each save() would have written it.
    public $saved = [];
    public function getSnapin()
    {
        return $this->snapin;
    }
    public function save()
    {
        $this->saved[] = [
            'stateID' => (int)$this->get('stateID'),
            'status' => (string)$this->get('status'),
            'reruns' => (int)$this->get('reruns'),
            'return' => (int)$this->get('return'),
            'details' => (string)$this->get('details'),
            'complete' => (string)$this->get('complete')
        ];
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
 * A host with one live snapin job and one task whose snapin has this table.
 *
 * @param string $returnCodes the snapin's return-code table
 * @param int    $reruns      how many times the task already went again
 *
 * @return array [StubHost, SpySnapinJob, SpySnapinTask]
 */
function rerunFixture($returnCodes, $reruns)
{
    $queued = Snapins::getQueuedState();
    $Task = (new SpyTask())
        ->set('id', 9)
        ->set('typeID', TaskType::ALL_SNAPINS)
        ->set('hostID', 1)
        ->set('stateID', $queued);
    $Job = (new SpySnapinJob())
        ->set('id', 4)
        ->set('hostID', 1)
        ->set('stateID', $queued);
    $Snapin = (new Snapin())
        ->set('id', 2)
        ->set('name', 'probe')
        ->set('file', 'probe.exe')
        ->set('returnCodes', $returnCodes);
    $SnapinTask = (new SpySnapinTask())
        ->set('id', 7)
        ->set('jobID', 4)
        ->set('snapinID', 2)
        ->set('reruns', $reruns)
        ->set('stateID', $queued);
    $SnapinTask->snapin = $Snapin;
    $Host = (new StubHost())->set('id', 1)->set('name', 'host1');
    $Host->parts = ['task' => $Task, 'snapinjob' => $Job];
    return [$Host, $Job, $SnapinTask];
}

$t = new FogChecks();
$queued = (int)Snapins::getQueuedState();
$complete = (int)Snapins::getCompleteState();

/*
 * 1. Under the cap: back in the queue, counted, not complete.
 */
list($Host, $Job, $SnapinTask) = rerunFixture('11641=reboot_rerun', 0);
$outcome = Snapins::close($Host, $SnapinTask, 11641, 'reboot needed');
$row = end($SnapinTask->saved);
$t->check('reboot_rerun is the outcome', 'reboot_rerun' === $outcome);
$t->check('the task is saved once', 1 === count($SnapinTask->saved));
$t->check('the task goes back to the queue', $queued === ($row['stateID'] ?? null));
$t->check('the count goes 0 to 1', 1 === ($row['reruns'] ?? null));
$t->check('the status is reboot_rerun', 'reboot_rerun' === ($row['status'] ?? null));
$t->check('the exit code is kept', 11641 === ($row['return'] ?? null));
$t->check('the task has no complete date', '' === ($row['complete'] ?? null));
$t->check('the job is not completed', [] === $Job->saved);

/*
 * 2. The count carries: a task at one below the cap still goes again, and
 *    reaches the cap.
 */
list($Host, $Job, $SnapinTask) = rerunFixture(
    '11641=reboot_rerun',
    Snapin::REBOOT_RERUNS_DEFAULT - 1
);
$outcome = Snapins::close($Host, $SnapinTask, 11641, 'reboot needed');
$row = end($SnapinTask->saved);
$t->check('one below the cap still goes again', 'reboot_rerun' === $outcome);
$t->check(
    'the count reaches the cap',
    Snapin::REBOOT_RERUNS_DEFAULT === ($row['reruns'] ?? null)
);

/*
 * 3. At the cap: failed and complete, with the limit in the details.
 */
list($Host, $Job, $SnapinTask) = rerunFixture(
    '11641=reboot_rerun',
    Snapin::REBOOT_RERUNS_DEFAULT
);
$outcome = Snapins::close($Host, $SnapinTask, 11641, 'reboot needed');
$row = end($SnapinTask->saved);
$t->check('at the cap the outcome is failed', 'failed' === $outcome);
$t->check('at the cap the task is complete', $complete === ($row['stateID'] ?? null));
$t->check('at the cap the status is failed', 'failed' === ($row['status'] ?? null));
$t->check(
    'at the cap the details start with the limit message',
    0 === strpos((string)($row['details'] ?? ''), 'Reboot and run again limit (5) reached.')
);
$t->check(
    'at the cap the installer output is kept',
    false !== strpos((string)($row['details'] ?? ''), 'reboot needed')
);
$t->check('at the cap the task has a complete date', '' !== ($row['complete'] ?? ''));
$t->check('at the cap the count is not raised', Snapin::REBOOT_RERUNS_DEFAULT === ($row['reruns'] ?? null));
$t->check('at the cap the last task completes the job', [$complete] === $Job->saved);

/*
 * 4. A negative installer code parses.
 */
$table = Snapins::parseReturnCodes(
    '-125071=reboot_rerun',
    Snapins::DEFAULT_RETURN_CODES,
    Snapins::SNAPIN_OUTCOMES
);
$t->check(
    'a negative code parses to reboot_rerun',
    [-125071 => 'reboot_rerun'] === $table
);

/*
 * 5. The default class list (a software table) ignores the class, and a
 *    table with only that line falls back to the defaults.
 */
$table = Snapins::parseReturnCodes(
    '11641=reboot_rerun',
    Snapins::DEFAULT_RETURN_CODES
);
$t->check(
    'a software table ignores reboot_rerun and uses the defaults',
    Snapins::DEFAULT_RETURN_CODES === $table
);
$table = Snapins::parseReturnCodes(
    "11641=reboot_rerun\n3010=reboot",
    Snapins::DEFAULT_RETURN_CODES
);
$t->check(
    'a software table keeps its other lines',
    [3010 => 'reboot'] === $table
);

$t->finish();
