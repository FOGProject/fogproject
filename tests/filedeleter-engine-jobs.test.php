<?php
/**
 * The FOGFileDeleter service runs the jobs of ImageEngineJob (#3643).
 *
 * THE RISK. The passes of the delete queue are hours apart, so a job that ran
 * only in them would seem to hang. And the queue and the jobs share one
 * service: an error in one of them must not stop the other. A storage node
 * must not open a connection each minute for nothing (forum 18345).
 *
 * Runs the real serviceRun() and waitUntilDue() on a fake database that
 * records each statement. The job that it answers is gone when the pass reads
 * it again, so nothing is deleted: tests/image-engine-job-run-db.test.php has
 * the passes.
 *
 *  1. serviceRun(): the jobs first, then the queue, also when the queue is
 *     empty or throws, and the queue also when the jobs throw.
 *  2. waitUntilDue(): a look each 60 seconds between two passes, and the
 *     queue does not run in it. The connection opens for it and closes.
 *  3. Not when the queue is turned off, and not on a storage node. A delete
 *     that a stopped service left is looked for with the queue off too.
 *  4. After a pass, the wait of FileDeleter and of SyncReplicator runs no
 *     query before it connects, with an empty settings cache (#4086).
 *
 * Usage: php tests/filedeleter-engine-jobs.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('filedeleter-engine-jobs');

use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;
use FOG\Service\SyncReplicator;
use FOG\Util\StoreNodes;

/** The answer to one read of the jobs. The code wants a real statement. */
class EngineJobStatement extends \PDOStatement
{
    /** @var array[] */
    private $_rows;

    public function __construct(array $rows)
    {
        $this->_rows = $rows;
    }
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        return true;
    }
    #[\ReturnTypeWillChange]
    public function fetchAll($mode = null, ...$args)
    {
        return $this->_rows;
    }
}

/** The handle: it records what is read of the jobs and of the queue. */
class EngineJobPdo extends FogFakePdo
{
    /** @var EngineJobDb */
    private $_db;

    public function __construct(EngineJobDb $db)
    {
        $this->_db = $db;
        $this->rowCount = 0;
    }
    public function prepare($sql)
    {
        if (false !== strpos($sql, '`imageEngineJobs`')) {
            // The look for a delete that a stopped service left.
            if (false !== strpos($sql, 'IS NOT NULL')) {
                $this->_db->note('left', $this->_db->leftFails);
                return new EngineJobStatement([]);
            }
            $isList = false !== strpos($sql, 'ORDER BY');
            $this->_db->note($isList ? 'jobs' : 'job', $this->_db->jobsFail);
            return new EngineJobStatement($isList ? [[
                'iejID' => '7', 'iejImageID' => '1', 'iejPlaces' => '{}', 'iejReason' => null, 'iejState' => 'queued', 'iejBusy' => null
            ]] : []);
        }
        return parent::prepare($sql);
    }
}

/** The database. link() is a connect when none is open, as in PDODB. */
class EngineJobDb extends FogFakeDb
{
    /** @var int the connects */
    public $connects = 0;
    /** @var \Throwable|null what a read of the jobs throws */
    public $jobsFail;
    /** @var \Throwable|null what the look for a delete that was left throws */
    public $leftFails;
    /** @var \Exception|null what a statement for the queue throws */
    public $queueFails;
    /** @var string[] the statements that ran while no link was open */
    private $_unlinked = [];
    /** @var string[] 'left', 'jobs', 'job' (one read again: its pass runs) and 'queue' */
    private $_events = [];

    public function __construct()
    {
        $this->pdo = new EngineJobPdo($this);
    }
    /**
     * Notes one event, and fails when the test says so.
     *
     * @param string          $event the event
     * @param \Throwable|null $fault what to throw, or null
     *
     * @return void
     */
    public function note(string $event, ?\Throwable $fault): void
    {
        $this->_events[] = $event;
        if (null !== $fault) {
            throw $fault;
        }
    }
    /**
     * The events since the last call. One that repeats is there once.
     *
     * @return string the events, in order
     */
    public function take(): string
    {
        $events = implode(' ', array_unique($this->_events));
        $this->_events = [];
        return $events;
    }
    /**
     * The statements since the last call that ran while no link was open.
     *
     * @return string the statements, in order
     */
    public function takeUnlinked(): string
    {
        $unlinked = implode('; ', $this->_unlinked);
        $this->_unlinked = [];
        return $unlinked;
    }
    public function link()
    {
        if (!FogTestHarness::getStatic('PDODB', '_link')) {
            $this->connects++;
            FogTestHarness::setStatic('PDODB', '_link', $this->pdo);
        }
        return $this->pdo;
    }
    public function query($sql, $a = [], $params = [])
    {
        if (!FogTestHarness::getStatic('PDODB', '_link')) {
            $this->_unlinked[] = $sql;
        }
        if (false !== strpos($sql, 'fileDeleteQueue')) {
            $this->note('queue', $this->queueFails);
        }
        return parent::query($sql, $a, $params);
    }
}

/** The service, with no start-up. */
class EngineJobService extends FileDeleter
{
    public function __construct()
    {
    }
    /** One turn of the loop of run() between two passes. */
    public function idle(): void
    {
        // A time already past: the wait before the look is the short one.
        $this->waitUntilDue(new \DateTime('-1 hour'));
    }
}

/** The sync service, with no start-up. */
class IdleSyncService extends SyncReplicator
{
    public function __construct()
    {
    }
    /** One turn of the loop of run() between two passes. */
    public function idle(): void
    {
        $this->waitUntilDue(new \DateTime('-1 hour'));
    }
}

$t = new FogChecks();
$log = (string)tempnam(sys_get_temp_dir(), 'fej');
// The errors that this test causes go to a file, not between the results.
ini_set('error_log', "$log.php");
register_shutdown_function(static function () use ($log) {
    array_map('unlink', array_filter([$log, "$log.php"], 'is_file'));
});
FogTestHarness::setStatic('FOGService', 'log', $log);
NodeWrites::useForTest(null, false);

// A new service with nothing done yet, and its database.
$new = static function () use ($log): array {
    $db = new EngineJobDb();
    FogTestHarness::setStatic('FOGBase', 'DB', $db);
    FogTestHarness::setStatic('DatabaseManager', 'DB', $db);
    FogTestHarness::setStatic('PDODB', '_link', null);
    file_put_contents($log, '');
    return [new EngineJobService(), $db];
};
// The switch of the queue.
$setting = static function (string $enabled): void {
    FogTestHarness::setStatic('FOGBase', '_settingsCache', array_map(static function (string $value): array {
        return ['value' => $value, 'ts' => time() + 60];
    }, ['FILEDELETEQUEUEGLOBALENABLED' => $enabled, 'FILEDELETEQUEUESLEEPTIME' => '14400', 'SERVICE_LOG_SIZE' => '0']));
};
$tick = new \ReflectionProperty(FileDeleter::class, '_nextEngineTick');
$tick->setAccessible(true);

// ----- 1. in a pass

$setting('1');
list($service, $db) = $new();
$service->serviceRun();
$got = $db->take();
$t->check("an empty queue: the job runs, and before the queue: $got", 'left jobs job queue' === $got);

list($service, $db) = $new();
$db->queueFails = new \Exception('the queue is broken');
$service->serviceRun();
$got = $db->take();
$t->check(
    "a queue that throws: the job ran before it: $got",
    'left jobs job queue' === $got && false !== strpos((string)file_get_contents($log), 'the queue is broken')
);

foreach ([new \PDOException('no such table'), new \TypeError('a fault in the code')] as $fault) {
    list($service, $db) = $new();
    $db->jobsFail = $fault;
    $service->serviceRun();
    $got = $db->take();
    $t->check(
        get_class($fault) . " in the jobs: the queue runs, and the log says it: $got " . file_get_contents($log),
        'left jobs queue' === $got && '' !== trim((string)file_get_contents($log))
    );
}

list($service, $db) = $new();
$db->leftFails = new \Error('a fault in the look');
$service->serviceRun();
$got = $db->take();
$t->check(
    "an error in the look for a delete that was left: the queue runs, and the log says it: $got",
    'left jobs job queue' === $got && false !== strpos((string)file_get_contents($log), 'a fault in the look')
);

// ----- 2. between two passes

$isOpen = static function (): bool {
    return (bool)FogTestHarness::getStatic('PDODB', '_link');
};
$t->check('a look each 60 seconds', 60 === (new \ReflectionClassConstant(FileDeleter::class, 'ENGINE_JOB_TICK'))->getValue());
list($service, $db) = $new();
$service->idle();
$got = $db->take();
$t->check("between two passes the job runs, and the queue does not: $got", 'left jobs job' === $got);
$t->check('the look opens one connection, and closes it', 1 === $db->connects && !$isOpen());
$due = $tick->getValue($service) - time();
$t->check("the next look is due in 60 seconds: $due", 59 <= $due && $due <= 60);
$service->idle();
$t->check('no look before that, and no connection', '' === $db->take() && 1 === $db->connects);
$tick->setValue($service, time());
$service->idle();
$t->check('then the next look', 'left jobs job' === $db->take() && 2 === $db->connects);

list($service, $db) = $new();
$service->serviceRun();
$db->take();
$service->idle();
$t->check('a pass counts as a look', '' === $db->take());

list($service, $db) = $new();
$db->jobsFail = new \Error('a fault in the code');
$service->idle();
$got = $db->take();
$t->check(
    "an error between two passes is logged, and the connection closes: $got " . file_get_contents($log),
    'left jobs' === $got && !$isOpen() && false !== strpos((string)file_get_contents($log), 'a fault in the code')
);

// What a pass read about the image stores decides about no later delete (#4177).
$answers = static function (): array {
    return FogTestHarness::getStatic(StoreNodes::class, '_answers');
};
$old = ['1 10.0.0.1 22' => ['/images' => null]];
list($service) = $new();
FogTestHarness::setStatic(StoreNodes::class, '_answers', $old);
$service->idle();
$t->check('a look with a job forgets what was read before', [] === $answers());
$setting('0');
FogTestHarness::setStatic(StoreNodes::class, '_answers', $old);
$tick->setValue($service, 0);
$service->idle();
$t->check('a look with no job keeps it', $old === $answers());
$service->serviceRun();
$t->check('a pass forgets it', [] === $answers());
$setting('1');

// ----- 3. where no job runs

foreach (['0', '', '-1'] as $off) {
    $setting($off);
    list($service, $db) = $new();
    $service->serviceRun();
    $tick->setValue($service, 0);
    $service->idle();
    $t->check('no job runs when the queue is ' . json_encode($off), 'left' === $db->take());
}
$setting('1');
list($service, $db) = $new();
$setting('0');
$service->idle();
$setting('1');
$tick->setValue($service, 0);
$service->idle();
$t->check('the setting is read again at each look', 'left jobs job' === $db->take());

NodeWrites::useForTest(null, true);
list($service, $db) = $new();
$service->idle();
$t->check('a storage node never looks, and opens no connection', '' === $db->take() && 0 === $db->connects);
NodeWrites::useForTest();

// ----- 4. no query on the closed connection, with the real answer of active()

define('DATABASE_USERNAME', 'fog');
$ticks = [EngineJobService::class => $tick, IdleSyncService::class => new \ReflectionProperty(SyncReplicator::class, '_nextApplyTick')];
foreach ($ticks as $class => $nextTick) {
    $nextTick->setAccessible(true);
    // The user of the storage nodes: another one, then the one of this install.
    foreach (['fogstorage' => 1, 'fog' => 0] as $nodeUser => $connects) {
        list(, $db) = $new();
        $db->responder = static function (string $sql) use ($nodeUser): ?array {
            return false === strpos($sql, 'FOG_STORAGENODE_MYSQLUSER') ? null
                : [['settingKey' => 'FOG_STORAGENODE_MYSQLUSER', 'settingValue' => $nodeUser]];
        };
        FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
        $service = new $class();
        // As run() does it: connect, one pass, and release.
        $service->waitDbReady();
        $service->serviceRun();
        FogTestHarness::setStatic('PDODB', '_link', null);
        FogTestHarness::setStatic('FOGBase', '_settingsCache', []);
        $nextTick->setValue($service, 0);
        $db->connects = 0;
        $db->takeUnlinked();
        $service->idle();
        $got = $db->takeUnlinked();
        $t->check("$class, node user $nodeUser: the wait runs no query before it connects: $got", '' === $got);
        $t->check("$class, node user $nodeUser: the wait opens $connects connections: $db->connects", $connects === $db->connects);
    }
}

$t->finish();
