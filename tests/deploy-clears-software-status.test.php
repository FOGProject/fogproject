<?php
/**
 * An image deploy clears the host's software results at checkout.
 *
 * Forum 18340: the `softwareStatus` rows (the agent's converged, installed and
 * failed results) survived a deploy, so a freshly imaged machine still showed
 * the results of its previous life, and a new failure could not be told from
 * an old success. TaskQueue::checkout() now deletes the host's rows when a
 * Deploy task completes. The cases:
 *
 *   Deploy checkout, registered host -> DELETE on softwareStatus, scoped to
 *                                       sstHostID = that host
 *   Capture checkout                 -> no write to softwareStatus
 *   Deploy checkout, hostless        -> no write to softwareStatus
 *
 * It runs against a fake database (tests/lib/hostless-fixture.php reads the
 * SQL it is sent), as tests/hostless-checkin-checkout.test.php does.
 *
 * Usage: php tests/deploy-clears-software-status.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Host;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';

FogTestHarness::boot('deploy-clears-software-status');
$db = FogTestHarness::fakeDb();
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;
// Fatals only: the fixture rows are thinner than a real database's, and the
// missing-column warnings would bury the verdict.
error_reporting(E_ERROR | E_PARSE);

/**
 * A registered host, valid without a database row.
 */
class SoftwareStatusHost extends Host
{
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        $fixed = ['id' => 12, 'name' => 'labhost'];
        return $fixed[$key] ?? parent::get($key);
    }
}

/**
 * Builds a TaskQueue around a loaded task without running its constructor,
 * which would read the token from a request.
 *
 * @param Task $Task the task
 *
 * @return object
 */
function queueFor(Task $Task)
{
    $tq = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))
        ->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        $p->setAccessible(true);
        $p->setValue($tq, $value);
    }
    return $tq;
}

/**
 * Runs one checkout and returns every [sql, params] the database saw.
 *
 * @param int  $typeID  the task type id
 * @param bool $hostless whether the task has no host
 *
 * @return array
 */
function checkoutSeen($typeID, $hostless)
{
    global $db;
    $tasks = [
        7 => hostlessRow([
            'taskTypeID' => $typeID,
            'taskHostID' => $hostless ? null : 12,
            'taskTokenHash' => $hostless ? hash('sha256', str_repeat('a', 64)) : '',
            'taskStateID' => TaskState::getProgressState(),
        ]),
    ];
    $seen = [];
    $base = hostlessResponder($tasks, $seen);
    $db->responder = function ($sql, $params) use ($base) {
        $answer = $base($sql, $params);
        if (null !== $answer) {
            return $answer;
        }
        if (false !== strpos($sql, 'FROM `taskStates`')
            && false !== strpos($sql, ':id')
        ) {
            return ['tsID' => (int)$params[':id'], 'tsName' => 'state'];
        }
        return null;
    };
    FogTestHarness::setStatic(
        'FOGBase',
        'Host',
        $hostless ? new Host() : new SoftwareStatusHost()
    );
    $tq = queueFor(new Task(7));
    ob_start();
    try {
        $tq->checkout();
    } catch (\Throwable $e) {
        // A capture checkout moves an upload that the fake has no files for.
        // What it wrote before that point is what this test reads.
    }
    ob_end_clean();
    // Route::getList() and deletemass() may go through the raw handle.
    foreach ($db->pdo->log as $sql) {
        $seen[] = [$sql, []];
    }
    return $seen;
}

/**
 * The statements that delete from softwareStatus.
 *
 * @param array $seen [sql, params] pairs
 *
 * @return array
 */
function softwareDeletes(array $seen)
{
    $out = [];
    foreach ($seen as $one) {
        if (preg_match('#^\s*DELETE FROM\s+`softwareStatus`#i', $one[0])) {
            $out[] = $one;
        }
    }
    return $out;
}

$t = new FogChecks();

$seen = checkoutSeen(TaskType::DEPLOY, false);
$del = softwareDeletes($seen);
$t->check(
    'a Deploy checkout deletes from softwareStatus (saw '
    . count($del) . ' DELETE)',
    1 === count($del)
);
// The WHERE names the column and binds the host's id (12), nothing else.
$scoped = $del
    && false !== strpos($del[0][0], 'WHERE `sstHostID` = :where_0')
    && [12] === array_map('intval', array_values($del[0][1]));
$t->check(
    'the DELETE is scoped to sstHostID of that host (got: '
    . ($del ? $del[0][0] . ' ' . json_encode($del[0][1]) : 'none') . ')',
    (bool)$scoped
);

$seen = checkoutSeen(TaskType::CAPTURE, false);
$t->check(
    'a Capture checkout does not touch softwareStatus',
    [] === softwareDeletes($seen)
);

$seen = checkoutSeen(TaskType::DEPLOY, true);
$t->check(
    'a hostless Deploy checkout does not touch softwareStatus',
    [] === softwareDeletes($seen)
);

$t->finish();
