<?php
/**
 * The per-snapin "Max reboot re-runs" limit (forum 18343).
 *
 * A snapin's reboot_rerun answers are capped by its own `rerunLimit`
 * (column sRerunLimit, schema 493), 1 to 20, default 5, instead of one fixed
 * number. Pinned by driving the real Snapins::close(), Snapin::rerunLimit()
 * and Snapin::parseRerunLimit() with in-memory objects:
 *
 *   - A limit of 2 fails the third reboot_rerun answer, "(2) reached".
 *   - A limit of 5 still caps at 5.
 *   - A limit of 8 allows 8 re-runs.
 *   - parseRerunLimit() rejects 0, 21, 'abc', '2.5' and accepts '', '1', '20'.
 *   - rerunLimit() holds a stored out-of-range value to 1..20.
 *
 * Usage: php tests/snapin-rerun-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-rerun-limit');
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
    public function save()
    {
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
            'reruns' => (int)$this->get('reruns'),
            'details' => (string)$this->get('details')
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
 * A host with one live snapin job and one task whose snapin has this limit.
 *
 * @param mixed $limit  the snapin's rerunLimit
 * @param int   $reruns how many times the task already went again
 *
 * @return array [StubHost, SpySnapinTask]
 */
function limitFixture($limit, $reruns)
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
        ->set('returnCodes', '11641=reboot_rerun')
        ->set('rerunLimit', $limit);
    $SnapinTask = (new SpySnapinTask())
        ->set('id', 7)
        ->set('jobID', 4)
        ->set('snapinID', 2)
        ->set('reruns', $reruns)
        ->set('stateID', $queued);
    $SnapinTask->snapin = $Snapin;
    $Host = (new StubHost())->set('id', 1)->set('name', 'host1');
    $Host->parts = ['task' => $Task, 'snapinjob' => $Job];
    return [$Host, $SnapinTask];
}

/**
 * Answers reboot_rerun until the task fails, at most 30 times.
 *
 * @param mixed $limit the snapin's rerunLimit
 *
 * @return array [answers that went again, the failed row]
 */
function runUntilFailed($limit)
{
    list($Host, $SnapinTask) = limitFixture($limit, 0);
    $again = 0;
    for ($i = 0; $i < 30; $i++) {
        $outcome = Snapins::close($Host, $SnapinTask, 11641, 'reboot needed');
        if ('reboot_rerun' !== $outcome) {
            return [$again, end($SnapinTask->saved)];
        }
        $again++;
        // The real task row carries the count; the spy only records it.
        $SnapinTask->set('reruns', $again);
    }
    return [$again, null];
}

/**
 * Whether Snapin::parseRerunLimit() throws for this value.
 *
 * @param mixed $value the posted value
 *
 * @return bool
 */
function rejects($value)
{
    try {
        Snapin::parseRerunLimit($value);
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
}

$t = new FogChecks();

/*
 * 1. A limit of 2: two re-runs, the third answer fails with "(2) reached".
 */
list($again, $row) = runUntilFailed(2);
$t->check('limit 2 allows two re-runs', 2 === $again);
$t->check(
    'limit 2 fails on the third answer with (2) in the details',
    0 === strpos((string)($row['details'] ?? ''), 'Reboot and run again limit (2) reached.')
);

/*
 * 2. A limit of 5 is the old fixed cap.
 */
list($again, $row) = runUntilFailed(5);
$t->check('limit 5 allows five re-runs', 5 === $again);
$t->check(
    'limit 5 fails with (5) in the details',
    0 === strpos((string)($row['details'] ?? ''), 'Reboot and run again limit (5) reached.')
);

/*
 * 3. A limit of 8 allows 8 re-runs (the TIA Portal case).
 */
list($again, $row) = runUntilFailed(8);
$t->check('limit 8 allows eight re-runs', 8 === $again);
$t->check(
    'limit 8 fails with (8) in the details',
    0 === strpos((string)($row['details'] ?? ''), 'Reboot and run again limit (8) reached.')
);

/*
 * 4. Validation: one helper for the forms and the REST routes.
 */
foreach ([0, '0', 21, '21', 'abc', '2.5', '-1', '1e1', true, [3]] as $bad) {
    $t->check('rejects ' . var_export($bad, true), rejects($bad));
}
$t->check('accepts empty as the default', Snapin::REBOOT_RERUNS_DEFAULT === Snapin::parseRerunLimit(''));
$t->check('accepts null as the default', Snapin::REBOOT_RERUNS_DEFAULT === Snapin::parseRerunLimit(null));
// The default is 5: an empty value parses to 5.
$t->check('the default is 5', 5 === Snapin::parseRerunLimit(''));
$t->check('accepts "1"', 1 === Snapin::parseRerunLimit('1'));
$t->check('accepts "20"', 20 === Snapin::parseRerunLimit('20'));
$t->check('accepts int 8', 8 === Snapin::parseRerunLimit(8));
$t->check('trims " 7 "', 7 === Snapin::parseRerunLimit(' 7 '));

/*
 * 5. A stored value outside 1..20 is held to the range; 0 or empty is the
 *    default.
 */
$clamp = function ($stored) {
    return (new Snapin())->set('rerunLimit', $stored)->rerunLimit();
};
$t->check('stored 99 is held to 20', 20 === $clamp(99));
$t->check('stored -3 is the default', Snapin::REBOOT_RERUNS_DEFAULT === $clamp(-3));
$t->check('stored 0 is the default', Snapin::REBOOT_RERUNS_DEFAULT === $clamp(0));
$t->check('stored "" is the default', Snapin::REBOOT_RERUNS_DEFAULT === $clamp(''));
$t->check('stored 12 is kept', 12 === $clamp(12));

$t->finish();
