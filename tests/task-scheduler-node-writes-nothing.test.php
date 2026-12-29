<?php
/**
 * The task scheduler of a storage node writes nothing (#2988, ADR 0062).
 *
 * Runs the real TaskScheduler::_commonOutput() against a scratch database.
 * A subclass answers "this is a storage node install" or "this is the main
 * server" from onStorageNodeInstall(). The test counts the INSERT, UPDATE,
 * DELETE and REPLACE statements that the application's own connection sent,
 * from that connection's session status. It checks that:
 *  - on a node the pass sends none;
 *  - on the main server the same pass sends at least one (the sweeps of
 *    tasks that can never run), so the count proves something;
 *  - only the main server connects to the TFTP host for the U-Boot files.
 *
 * Needs FOG_TEST_DSN. A run without it prints SKIP. The database is
 * fog_nodereport_ts_<pid>.
 *
 * Usage: php tests/task-scheduler-node-writes-nothing.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP task scheduler on a node: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/node-report-rig.php';

use FOG\Base\FOGBase;
use FOG\Service\NodeWrites;
use FOG\Service\TaskScheduler;

$pdo = nodeReportRigOpen('ts');
$t = new FogChecks();

/** The scheduler, told what kind of install it is. */
class TsNodeScheduler extends TaskScheduler
{
    /** @var bool */
    public static $node = true;

    /**
     * @return bool
     */
    public static function onStorageNodeInstall()
    {
        return self::$node;
    }
}

// The pass reads these.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`, `settingValue`) VALUES"
    . " ('SCHEDULERGLOBALENABLED', '1'), ('FOG_USED_TASKS', '1,2,3'), ('SCHEDULERSLEEPTIME', '60')"
    . " ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)"
);

// A queued task with no host: the sweep of tasks that can never run marks it
// failed, which is a write. The failed state must exist for the sweep to run.
$failed = (int)FOGBase::getFailedState();
$queued = (int)FOGBase::getQueuedState();
$pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($failed, 'Failed'), ($queued, 'Queued')");
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`)"
    . " VALUES (1, 'orphan', 4242, $queued, 1)"
);

// A scheduled task that is not due: without one the pass ends before the TFTP
// files.
$pdo->exec(
    'INSERT INTO `scheduledTasks` (`stID`, `stName`, `stType`, `stTaskTypeID`, `stGroupHostID`, `stDateTime`)'
    . " VALUES (1, 'later', 'S', 1, 4242, " . (time() + 86400) . ')'
);
/** Counts the connects, and refuses them. */
class TsSsh extends \FOG\Net\FOGSSH
{
    /** @var int */
    public static $connects = 0;

    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        self::$connects++;
        return false;
    }
}
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new TsSsh());
/** The connects since the start. */
function tsConnects(): int
{
    return TsSsh::$connects;
}

/**
 * Writes the application's connection has sent: its own session status.
 */
function tsWrites(): int
{
    $prop = new \ReflectionProperty(FOGBase::class, 'DB');
    $prop->setAccessible(true);
    $total = 0;
    $st = $prop->getValue()->link()->query(
        "SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert', 'Com_update', 'Com_delete', 'Com_replace')"
    );
    foreach ($st->fetchAll(\PDO::FETCH_NUM) as $row) {
        $total += (int)$row[1];
    }
    return $total;
}

/**
 * Runs one pass; returns the writes it sent.
 */
function tsPass(bool $node): int
{
    TsNodeScheduler::$node = $node;
    // The hook registry asks NodeWrites, which asks the same question.
    NodeWrites::useForTest(null, $node);
    $sched = new TsNodeScheduler();
    $m = new \ReflectionMethod(TaskScheduler::class, '_commonOutput');
    $m->setAccessible(true);
    $before = tsWrites();
    ob_start();
    $m->invoke($sched);
    ob_end_clean();
    return tsWrites() - $before;
}

$onNode = tsPass(true);
$t->check('a pass on a storage node sends no INSERT, UPDATE, DELETE or REPLACE', 0 === $onNode);
$t->check(
    'and left the orphan task alone',
    $queued === (int)$pdo->query('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 1')->fetchColumn()
);
$t->check('and did not connect to the TFTP host', 0 === tsConnects());
$onMaster = tsPass(false);
$t->check('the main server does connect to it', 1 === tsConnects());
$t->check('a pass on the main server sends writes (the sweeps)', $onMaster > 0);
$t->check(
    'and marks the orphan task failed',
    $failed === (int)$pdo->query('SELECT `taskStateID` FROM `tasks` WHERE `taskID` = 1')->fetchColumn()
);

$t->finish();
