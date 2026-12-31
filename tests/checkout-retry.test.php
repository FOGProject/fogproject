<?php
/**
 * TaskQueue::checkout() can be repeated by FOS without repeating its effects.
 *
 * FOS calls Post_Stage2, Post_Stage3 and Post_Wipe in a loop until the answer
 * is exactly '##' (fog.imgcomplete), so a throw from checkout() runs it again.
 * It used to run the steps that cannot be repeated before the task save, so a
 * failed save (#2458):
 *
 *   - took the multicast client count down on every try,
 *   - sent the completion email on every try,
 *   - moved a capture's upload on the first try, and failed every later one
 *     because dev/<mac> was gone, and
 *   - turned a task-log failure into a failed task that was already Complete.
 *
 * The order is now: check the host, commit (host update, task save), move a
 * capture's upload, then every other step once, logged when it fails. The
 * cases:
 *
 *   a. a failed Task save leaves the multicast client count and the mail alone,
 *      and the retry decrements once and mails once
 *   b. a capture whose move fails goes back to its state and answers the
 *      error; a retry whose move works completes it
 *   c. a capture is not moved before the commit, and is moved once
 *   d. a task-log failure after the commit still answers '##', marks PARTIAL
 *   f. a failed read of the generation of a kept copy stops a capture before
 *      the commit: no task save, no event, no newest-copy flag (#4516)
 *   e. an invalid host throws before any side effect
 *
 * checkout() is the real one, run against a fake database
 * (tests/lib/hostless-fixture.php, tests/lib/multicast-session-tables.php).
 * Only the outside world is stubbed: the database's answers, the storage
 * node's ssh and the mail command. The mail command is counted: this file
 * runs itself again under a sendmail_path that writes one line per message.
 *
 * Usage: php tests/checkout-retry.test.php
 * Exit status 0 = pass, 1 = fail.
 */

// Run again under a counting sendmail_path. mail() reads the ini value at
// call time and it cannot be set from inside the process.
if (false === getenv('CHECKOUT_RETRY_MAIL')) {
    $work = sys_get_temp_dir() . '/fog-checkout-retry-' . getmypid();
    if (!mkdir($work, 0700)) {
        fwrite(STDERR, "FAIL: cannot make $work\n");
        exit(1);
    }
    $count = $work . '/count';
    $capture = $work . '/capture.sh';
    if (false === file_put_contents(
        $capture,
        "#!/bin/sh\ncat > /dev/null\necho MSG >> \"$count\"\n"
    ) || !chmod($capture, 0700)) {
        fwrite(STDERR, "FAIL: cannot write $capture\n");
        exit(1);
    }
    $proc = proc_open(
        [
            // Quoted: PHP splits sendmail_path on spaces, so a temp dir
            // with a space would break the counter silently.
            PHP_BINARY, '-d', 'sendmail_path=' . escapeshellarg($capture) . ' -t -i',
            __FILE__
        ],
        [0 => STDIN, 1 => STDOUT, 2 => STDERR],
        $pipes,
        null,
        array_merge(getenv(), ['CHECKOUT_RETRY_MAIL' => $count])
    );
    if (!is_resource($proc)) {
        fwrite(STDERR, "FAIL: cannot start the test child\n");
        exit(1);
    }
    $status = proc_close($proc);
    @unlink($count);
    @unlink($capture);
    @rmdir($work);
    exit($status);
}

use FOG\Audit\Audit;
use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';
require __DIR__ . '/lib/multicast-session-tables.php';

FogTestHarness::boot('checkout-retry');
$db = FogTestHarness::fakeDb();
hostlessUsePdoImageLock($db);
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;
// Everything but deprecations: core's own dynamic-property deprecations
// (PHP 8.2) are not what this file tests. Warnings stay on, so a thin
// fixture row shows up as one.
error_reporting(E_ALL & ~E_DEPRECATED);

/**
 * The real hook manager, except that one named event can be made to throw,
 * as a failing listener does.
 */
class RetryHooks extends \FOG\Base\HookManager
{
    /** @var string */
    private $_throwOn = '';

    /**
     * @param string $event the event that throws; '' for none
     *
     * @return void
     */
    public function throwOn($event)
    {
        $this->_throwOn = $event;
    }

    public function processEvent($event, $arguments = [])
    {
        if ('' !== $this->_throwOn && $event === $this->_throwOn) {
            throw new \RuntimeException('listener failed');
        }
        parent::processEvent($event, $arguments);
    }
}

/**
 * A small record that answers get() and isValid().
 */
class RetryRecord
{
    /** @var array */
    private $_data;

    /** @var bool */
    private $_valid;

    public function __construct(array $data, $valid = true)
    {
        $this->_data = $data;
        $this->_valid = $valid;
    }

    public function get($key = '')
    {
        return $this->_data[$key] ?? '';
    }

    public function isValid()
    {
        return $this->_valid;
    }

    public function __toString()
    {
        return (string)($this->_data['mac'] ?? '');
    }
}

/**
 * A registered host, valid without a database row, with what _email() reads.
 */
class RetryHost extends Host
{
    public function isValid()
    {
        return true;
    }

    public function get($key = '')
    {
        switch ($key) {
            case 'id':
                return 12;
            case 'name':
                return 'labhost';
            case 'inventory':
                return new RetryRecord(
                    ['sysproduct' => 'Lab', 'sysserial' => '1', 'primaryUser' => 'pat']
                );
            case 'snapinjob':
                return new RetryRecord([], false);
            case 'mac':
                return new RetryRecord(['mac' => 'aa:bb:cc:dd:ee:ff']);
        }
        return parent::get($key);
    }
}

/**
 * The storage node a capture moves its upload on.
 */
class RetryNode extends StorageNode
{
    public function isValid()
    {
        return true;
    }

    public function sshPort()
    {
        return 22;
    }

    public function get($key = '')
    {
        $fixed = [
            'ftppath' => '/images',
            'user' => 'fog',
            'pass' => 'x',
            'ip' => '10.0.0.5',
            'name' => 'node1',
            // A capture lands on an enabled master (ImageSource::
            // assertLandable(), #2961), in the group the flag is set for.
            'isEnabled' => 1,
            'isMaster' => 1,
            'storagegroupID' => 1,
        ];
        return $fixed[$key] ?? parent::get($key);
    }
}

/**
 * The storage node's filesystem, as FOGSSH shows it (see
 * tests/uboot-tftp-sync.test.php for why a subclass can stand in).
 */
class RetryFs extends \FOG\Net\FOGSSH
{
    /** @var string */
    public $host = '';

    /** @var string */
    public $username = '';

    /** @var string */
    public $password = '';

    /** @var array path => true */
    public $tree = [];

    /** @var bool whether the move into place is refused */
    public $renameFails = false;

    /** @var int renames of the upload into place that worked */
    public $moves = 0;

    /** @var int renames of the upload into place that were tried */
    public $tries = 0;

    /**
     * Sets the files and the counters for the next case. A method rather
     * than property writes at the call site, because phpstan narrows the
     * property to what was written and reads every later check as constant.
     *
     * @param string[] $paths the files that exist
     * @param bool     $fails whether the move into place is refused
     *
     * @return void
     */
    public function reset(array $paths, $fails = false)
    {
        $this->tree = array_fill_keys($paths, true);
        $this->renameFails = $fails;
        $this->moves = 0;
        $this->tries = 0;
    }

    /**
     * @param bool $fails whether the move into place is refused
     *
     * @return void
     */
    public function refuseMoves($fails)
    {
        $this->renameFails = $fails;
    }

    /**
     * @param string $path the path
     *
     * @return bool
     */
    public function has($path)
    {
        return isset($this->tree[$path]);
    }

    /**
     * @return int renames into place that worked
     */
    public function moved()
    {
        return $this->moves;
    }

    /**
     * @return int renames into place that were tried
     */
    public function tried()
    {
        return $this->tries;
    }

    public function connect(
        $host = '',
        $port = 0,
        $autologin = true,
        $connectmethod = 'ssh2_connect'
    ) {
        return $this;
    }

    public function disconnect()
    {
        return true;
    }

    public function exists($path)
    {
        return isset($this->tree[$path]);
    }

    public function sftp_lstat($path)
    {
        return isset($this->tree[$path]) ? ['mode' => 0040775] : false;
    }

    public function isGone(string $path): bool
    {
        return !isset($this->tree[$path]);
    }

    public function listDir($remote_dir)
    {
        return [];
    }

    public function captureDestinationExists(string $root, string $imagePath): bool
    {
        return $this->exists($root . '/' . $imagePath);
    }

    public function delete($path)
    {
        unset($this->tree[$path]);
        return true;
    }

    public function sftp_rename($from, $to)
    {
        if (0 === strpos($from, '/images/dev/')) {
            ++$this->tries;
            if ($this->renameFails || !isset($this->tree[$from])) {
                return false;
            }
            ++$this->moves;
        }
        if (!isset($this->tree[$from])) {
            return false;
        }
        unset($this->tree[$from]);
        $this->tree[$to] = true;
        return true;
    }

    public function sftp_chmod($path, $mode)
    {
        return true;
    }

    // What UbootTftpSync::remove() calls on the TFTP server.
    public function sftp_mkdir($path)
    {
        $this->tree[$path] = true;
        return true;
    }

    public function unlinkFile($path)
    {
        unset($this->tree[$path]);
        return true;
    }

    public function readFile($remote_file, $maxBytes = 65536)
    {
        return '';
    }

    public function size($path)
    {
        return 0;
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
        'StorageNode' => new RetryNode(),
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        $p->setAccessible(true);
        $p->setValue($tq, $value);
    }
    return $tq;
}

/**
 * The INSERTs into one table, as column => bound value maps.
 *
 * @param array  $seen  [sql, params] pairs
 * @param string $table the table name
 *
 * @return array
 */
function inserts(array $seen, $table)
{
    $out = [];
    foreach ($seen as $one) {
        // save() of a loaded row is UPDATE ... SET <changed columns> WHERE
        // <id>: the written columns, plus the id, as one map.
        if (0 === strpos($one[0], 'UPDATE `' . $table . '` SET')
            && preg_match_all('#`([^`]+)`=(:\w+)#', $one[0], $mm)
        ) {
            $written = [];
            foreach ($mm[1] as $i => $col) {
                $written[$col] = ((array)$one[1])[$mm[2][$i]] ?? null;
            }
            $out[] = $written;
            continue;
        }
        if (0 !== strpos($one[0], 'INSERT INTO `' . $table . '`')
            || !preg_match('#\(([^)]*)\)\s*VALUES#is', $one[0], $m)
        ) {
            continue;
        }
        preg_match_all('#`([^`]+)`#', $m[1], $names);
        $values = array_values($one[1]);
        if (count($names[1]) === count($values)) {
            $out[] = array_combine($names[1], $values);
        }
    }
    return $out;
}

/**
 * Is this statement FOGController::save() writing a row of the table?
 *
 * A new row is an INSERT ... ON DUPLICATE KEY UPDATE; a loaded one is an
 * UPDATE of its changed columns, keyed by the :fog_pk_id placeholder (a
 * manager's mass UPDATE has none).
 *
 * @param string $sql   the statement
 * @param string $table the table name
 *
 * @return bool
 */
function modelSave($sql, $table)
{
    return 0 === strpos($sql, 'INSERT INTO `' . $table . '`')
        || (0 === strpos($sql, 'UPDATE `' . $table . '` SET')
            && false !== strpos($sql, ':fog_pk_id'));
}

/**
 * Whether any statement writes to a table, by INSERT, UPDATE or DELETE.
 *
 * @param array  $seen  [sql, params] pairs
 * @param string $table the table name
 *
 * @return bool
 */
function writesTo(array $seen, $table)
{
    foreach ($seen as $one) {
        if (preg_match(
            '#^\s*(INSERT INTO|UPDATE|DELETE FROM)\s+`' . $table . '`#i',
            $one[0]
        )) {
            return true;
        }
    }
    return false;
}

/**
 * The messages mail() handed to the capturing sendmail so far.
 *
 * @return int
 */
function mailsSent()
{
    $file = (string)getenv('CHECKOUT_RETRY_MAIL');
    return is_file($file)
        ? substr_count((string)file_get_contents($file), "MSG\n")
        : 0;
}

/**
 * The webhook-relevant statements of a slice of the database log, in order:
 * the transaction brackets and every write to webhookEvents. A checkout runs
 * one transaction around the task save, so the brackets say where the event
 * insert sat.
 *
 * @param string[] $log the statements
 *
 * @return string[]
 */
function webhookStatements(array $log)
{
    $out = [];
    $open = false;
    foreach ($log as $sql) {
        $sql = trim((string)$sql);
        if (0 === strpos($sql, 'START TRANSACTION')) {
            $out[] = 'START TRANSACTION';
            $open = true;
        } elseif (0 === strpos($sql, 'COMMIT') || 0 === strpos($sql, 'ROLLBACK')) {
            $out[] = strtok($sql, ' ');
            $open = false;
        } elseif (0 === strpos($sql, 'INSERT IGNORE INTO `webhookEvents`')) {
            $out[] = 'INSERT webhookEvents';
        } elseif (0 === strpos($sql, 'DELETE FROM `webhookEvents`')) {
            $out[] = 'DELETE webhookEvents';
        }
    }
    // A transaction with nothing about webhooks in it is not interesting.
    return in_array('INSERT webhookEvents', $out, true)
        || in_array('DELETE webhookEvents', $out, true)
        ? $out
        : [];
}

$hooks = new RetryHooks();
FogTestHarness::setStatic('FOGBase', 'HookManager', $hooks);

/** @var array what each table is told to refuse: table => bool */
$refuse = [
    'tasks' => false, 'hosts' => false, 'taskLog' => false, 'tasksAfter' => null,
];
/** @var int how many task writes worked since resetWorld() */
$taskSaves = 0;
/** @var array the model of the task and session tables */
$tasks = [];
/** @var array every [sql, params] the database saw */
$seen = [];
/** @var int[] the msClients value of each session write */
$sessionWrites = [];
$mc = new MulticastSessionTables();

/**
 * Puts the world back: one task, one session, nothing refused.
 *
 * @param int  $typeID the task type
 * @param bool $hostId whether the task belongs to a host
 *
 * @return void
 */
function resetWorld($typeID, $hostId = true)
{
    global $refuse, $tasks, $seen, $sessionWrites, $mc, $db, $taskSaves, $hooks;
    $refuse = [
        'tasks' => false,
        'hosts' => false,
        'taskLog' => false,
        // Refuse task writes once this many have worked; null: never.
        'tasksAfter' => null,
    ];
    $seen = [];
    $sessionWrites = [];
    $taskSaves = 0;
    $hooks->throwOn('');
    $db->error = false;
    // The columns the loaders read, so a warning means something is wrong
    // rather than the fixture being thin.
    $imageColumns = [
        'imageTypeValue' => 'single', 'imageTypeName' => 'Single Disk',
        'imageServerSize' => 0, 'imageSectorSize' => 0, 'imageReplicate' => 1,
        'imageProtect' => 0, 'imagePartitionTypeValue' => 'all',
        'imagePartitionTypeName' => 'Everything', 'imageMagnetUri' => '',
        'imageLastDeploy' => null, 'imageGeneration' => 0, 'imageFormat' => 0,
        'imageDesc' => '', 'imageDateTime' => '2026-11-27 10:00:00',
        'imageCreateBy' => 'fog', 'imageCompress' => 6, 'imageBuilding' => 0,
    ];
    $tasks = [
        7 => hostlessRow(array_merge($imageColumns, [
            'taskTypeID' => $typeID,
            'taskHostID' => $hostId ? 12 : null,
            'taskTokenHash' => '',
            'taskStateID' => TaskState::getProgressState(),
            // Not 0 and not 100, so a restore of them can be told from
            // either.
            'taskPCT' => 42,
            'taskPercentText' => '42',
            'taskMulticastSessionID' => null,
        ])),
    ];
    $mc = new MulticastSessionTables();
    $mc->rows = [
        'multicastSessionsAssoc' => [['msaID' => 1, 'msID' => 3, 'tID' => 7]],
        'multicastSessions' => [[
            'msID' => 3,
            'msName' => 'lab',
            'msClients' => 4,
            'msState' => TaskState::getProgressState(),
            'msBasePort' => 0, 'msLogPath' => '', 'msImage' => '5',
            'msSessClients' => 0, 'msInterface' => '',
            'msStartDateTime' => null, 'msPercent' => 0,
            'msCompleteDateTime' => null, 'msIsDD' => 0,
            'msNFSGroupID' => 2, 'msShutdown' => 0, 'msMaxwait' => 0,
            'msSenderPID' => 0, 'msSenderNode' => 0, 'msSenderStart' => null,
            'msAnon5' => '', 'msFamily' => 4, 'msTransferStart' => null,
            'msPredictedSecs' => null,
        ]],
    ];
}

$base = null;
$db->responder = function ($sql, $params) use (&$base, &$refuse, &$tasks, &$seen, &$sessionWrites, &$mc, &$taskSaves, $db) {
    $params = (array)$params;
    if (null === $base) {
        $base = hostlessResponder($tasks, $seen);
    }
    $db->error = false;
    // Task writes are refused from the Nth on, to fail a restore save only.
    if (modelSave($sql, 'tasks')
        && null !== $refuse['tasksAfter']
        && $taskSaves >= $refuse['tasksAfter']
    ) {
        $db->error = 'refused';
        $seen[] = [$sql, $params];
        return [];
    }
    foreach (['tasks' => 'UPDATE', 'hosts' => 'UPDATE', 'taskLog' => 'INSERT INTO'] as $table => $verb) {
        // The task save is an upsert, so it is an INSERT; the host update is
        // an UPDATE.
        $isWrite = 'hosts' === $table
            ? 0 === strpos($sql, 'UPDATE `hosts`')
            : modelSave($sql, $table);
        if ($isWrite && $refuse[$table]) {
            $db->error = 'refused';
            $seen[] = [$sql, $params];
            return [];
        }
    }
    // A save of the session is an upsert; apply it to the model.
    if (modelSave($sql, 'multicastSessions')) {
        $seen[] = [$sql, $params];
        foreach (inserts([[$sql, $params]], 'multicastSessions') as $row) {
            $sessionWrites[] = (int)$row['msClients'];
            $mc->rows['multicastSessions'][0]['msClients'] = (int)$row['msClients'];
        }
        return [];
    }
    // The locked read before a failed move puts the task back (#3447).
    if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks` WHERE `taskID` = :id AND `taskStateID`')) {
        $seen[] = [$sql, $params];
        return (int)$tasks[7]['taskStateID'] === (int)$params[':state'] ? [['taskID' => 7]] : [];
    }
    // A task save persists the new state, so a retry finds it.
    if (modelSave($sql, 'tasks')) {
        ++$taskSaves;
        foreach (inserts([[$sql, $params]], 'tasks') as $row) {
            foreach (['taskStateID', 'taskPCT', 'taskPercentText'] as $col) {
                if (array_key_exists($col, $row)) {
                    $tasks[7][$col] = 'taskPercentText' === $col
                        ? $row[$col]
                        : (int)$row[$col];
                }
            }
        }
        $seen[] = [$sql, $params];
        return [];
    }
    if (false !== strpos($sql, 'FROM `globalSettings`')) {
        $seen[] = [$sql, $params];
        return [
            ['settingKey' => 'FOG_EMAIL_ACTION', 'settingValue' => '1'],
            ['settingKey' => 'FOG_EMAIL_ADDRESS', 'settingValue' => 'ops@example.com'],
            ['settingKey' => 'FOG_FROM_EMAIL', 'settingValue' => 'fog@example.com'],
        ];
    }
    if (false !== strpos($sql, 'FROM `taskStates`')
        && false !== strpos($sql, ':id')
    ) {
        $seen[] = [$sql, $params];
        return ['tsID' => (int)$params[':id'], 'tsName' => 'state'];
    }
    $answer = $mc->answer($sql, $params);
    if (null !== $answer) {
        $seen[] = [$sql, $params];
        return $answer;
    }
    return $base($sql, $params);
};

$fs = new RetryFs();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $fs);
$_POST['mac'] = 'aa:bb:cc:dd:ee:ff';

/**
 * Runs one checkout of task 7 and returns what it answered.
 *
 * @param Host $host the host the request resolved
 *
 * @return string
 */
function runCheckout(Host $host)
{
    FogTestHarness::setStatic('FOGBase', 'Host', $host);
    $tq = queueFor(new Task(7));
    ob_start();
    try {
        $tq->checkout();
    } catch (\Throwable $e) {
        echo 'THROWN ' . $e->getMessage();
    }
    return (string)ob_get_clean();
}

/**
 * The task state the last task write carried, or -1.
 *
 * @return int
 */
function lastTaskWrite()
{
    global $seen;
    $rows = inserts($seen, 'tasks');
    return $rows ? (int)$rows[count($rows) - 1]['taskStateID'] : -1;
}

/**
 * Whether an audit row of this request carries a value.
 *
 * @param string $value the value
 *
 * @return bool
 */
function auditHas($value)
{
    global $seen;
    foreach (inserts($seen, 'auditLog') as $row) {
        if (in_array($value, $row, true)) {
            return true;
        }
    }
    return false;
}

$t = new FogChecks();
$progress = TaskState::getProgressState();
$complete = TaskState::getCompleteState();

// ----- the mail counter works: "sends no email" below means something

$t->check('the mail counter starts at 0', 0 === mailsSent());
$t->check(
    'one mail() call reaches the counting sendmail',
    \FOG\Util\Mailer::send('ops@example.com', 'probe', 'probe', 'fog@example.com')
);
$t->check(
    'one test mail is exactly one count line (got: ' . mailsSent() . ')',
    1 === mailsSent()
);

// ----- a. a failed Task save repeats nothing

resetWorld(TaskType::MULTICAST);
$refuse['tasks'] = true;
$mailsBefore = mailsSent();
$logAt = count($db->log);
$out = runCheckout(new RetryHost());
$t->check(
    "a. a failed Task save answers its error, not '##' (got: $out)",
    'Failed to update Task' === $out
);
// ADR 0051 section 6: the task.completed event is written with the save, in
// one transaction, and not at all when the save fails.
$t->check(
    'a. a failed Task save writes no webhook event',
    [] === webhookStatements(array_slice($db->log, $logAt))
);
$t->check(
    'a. a failed Task save leaves the multicast client count at 4 (writes: '
    . json_encode($sessionWrites) . ')',
    [] === $sessionWrites
    && 4 === $mc->rows['multicastSessions'][0]['msClients']
);
$t->check(
    'a. a failed Task save sends no email',
    mailsSent() === $mailsBefore
);
$t->check(
    'a. a failed Task save leaves the stored task active',
    $progress === (int)$tasks[7]['taskStateID']
);
$refuse['tasks'] = false;
$logAt = count($db->log);
$out = runCheckout(new RetryHost());
$t->check("a. the retry answers '##' (got: $out)", '##' === $out);
$trace = webhookStatements(array_slice($db->log, $logAt));
$t->check(
    'a. the retry writes one task.completed event, inside the save\'s '
    . 'transaction (' . json_encode($trace) . ')',
    ['START TRANSACTION', 'INSERT webhookEvents', 'COMMIT'] === $trace
    && 1 === preg_match(
        '/START TRANSACTION.*UPDATE `tasks`.*INSERT IGNORE INTO `webhookEvents`'
        . '.*COMMIT/s',
        implode("\n", array_slice($db->log, $logAt))
    )
);
$t->check(
    'a. the retry decrements the client count exactly once (writes: '
    . json_encode($sessionWrites) . ')',
    [3] === $sessionWrites
    && 3 === $mc->rows['multicastSessions'][0]['msClients']
);
$t->check(
    'a. the retry sends the email exactly once',
    mailsSent() === $mailsBefore + 1
);
$t->check(
    'a. the retry saves the task as Complete',
    $complete === lastTaskWrite()
);
$t->check(
    'a. the commit saved the task exactly once (saves: ' . $taskSaves . ')',
    1 === $taskSaves
);

// A failed host update is the other throw before the task save.
resetWorld(TaskType::MULTICAST);
$refuse['hosts'] = true;
$mailsBefore = mailsSent();
$logAt = count($db->log);
$out = runCheckout(new RetryHost());
$t->check(
    "a. a failed host update answers its error (got: $out)",
    'Failed to update host' === $out
);
$t->check(
    'a. a failed host update leaves the client count and the mail alone',
    [] === $sessionWrites && mailsSent() === $mailsBefore
);
// One transaction since #3436, so the task save goes with it.
$trace = webhookStatements(array_slice($db->log, $logAt));
$t->check(
    'a. a failed host update rolls the task save back (' . json_encode($trace) . ')',
    ['START TRANSACTION', 'INSERT webhookEvents', 'ROLLBACK'] === $trace
);

// ----- b and c. a capture

$dev = '/images/dev/aabbccddeeff';
$dest = '/images/win11-base';

// c. The commit fails: nothing moved yet.
resetWorld(TaskType::CAPTURE);
$fs->reset([$dev]);
$refuse['tasks'] = true;
$out = runCheckout(new RetryHost());
$t->check(
    "c. a capture whose Task save failed answers its error (got: $out)",
    'Failed to update Task' === $out
);
$t->check(
    'c. a capture is not moved before the commit (tries: ' . $fs->tried() . ')',
    0 === $fs->tried() && $fs->has($dev)
);
$refuse['tasks'] = false;
$out = runCheckout(new RetryHost());
$t->check("c. the retry answers '##' (got: $out)", '##' === $out);
$t->check(
    'c. the upload is moved once, into place (moves: ' . $fs->moved() . ')',
    1 === $fs->moved() && $fs->has($dest) && !$fs->has($dev)
);
$t->check(
    'c. the retry saves the task as Complete',
    $complete === lastTaskWrite()
);
$t->check(
    'c. the commit saved the task exactly once (saves: ' . $taskSaves . ')',
    1 === $taskSaves
);

// b. The commit works and the move fails.
resetWorld(TaskType::CAPTURE);
$fs->reset([$dev], true);
$logAt = count($db->log);
$out = runCheckout(new RetryHost());
$t->check(
    "b. a capture whose move fails answers the error, not '##' (got: $out)",
    0 === strpos($out, 'Unable to move the captured image into place')
);
// The task went back to its state, so the event written with the Complete
// save must not stand: the retry would announce a completion twice.
$trace = webhookStatements(array_slice($db->log, $logAt));
$t->check(
    'b. the task.completed event is retracted when the task is put back ('
    . json_encode($trace) . ')',
    // The second transaction puts the task back, under a lock (#3447).
    ['START TRANSACTION', 'INSERT webhookEvents', 'COMMIT', 'START TRANSACTION', 'COMMIT', 'DELETE webhookEvents']
    === $trace
);
$t->check(
    'b. the task is put back to its state (stored: '
    . $tasks[7]['taskStateID'] . ', last write: ' . lastTaskWrite() . ')',
    $progress === (int)$tasks[7]['taskStateID']
    && $progress === lastTaskWrite()
);
$t->check(
    'b. the task is put back to its percent as well (stored: '
    . $tasks[7]['taskPCT'] . ' / ' . $tasks[7]['taskPercentText'] . ')',
    42 === $tasks[7]['taskPCT'] && '42' === $tasks[7]['taskPercentText']
);
$t->check(
    'b. the commit and the restore are the only task writes (saves: '
    . $taskSaves . ')',
    2 === $taskSaves
);
$t->check('b. the upload is still in dev/', $fs->has($dev));
$t->check('b. the audit row is marked failed', auditHas(Audit::FAILED));
$fs->refuseMoves(false);
$out = runCheckout(new RetryHost());
$t->check("b. the retry answers '##' (got: $out)", '##' === $out);
$t->check(
    'b. the retry moves the upload and completes the task',
    1 === $fs->moved() && $fs->has($dest)
    && $complete === (int)$tasks[7]['taskStateID']
);

// b2. The move fails and so does the save that puts the task back.
resetWorld(TaskType::CAPTURE);
$fs->reset([$dev], true);
$refuse['tasksAfter'] = 1;
$out = runCheckout(new RetryHost());
$t->check(
    "b2. the answer is not '##' and names both failures (got: $out)",
    '##' !== $out
    && false !== strpos($out, 'still in the dev folder')
    && false !== strpos($out, 'task could not be put back')
    && false !== strpos($out, 'Unable to move the captured image into place')
    && false !== strpos($out, 'task save failed: Failed to update Task')
);
$t->check('b2. the upload is still in dev/', $fs->has($dev));
$t->check('b2. the audit row is marked failed', auditHas(Audit::FAILED));
$t->check(
    'b2. the task could not be put back: it stays Complete (stored: '
    . $tasks[7]['taskStateID'] . ')',
    $complete === (int)$tasks[7]['taskStateID']
);

// ----- f. the generation of a kept copy cannot be read (#4516)

resetWorld(TaskType::CAPTURE);
$tasks[7]['imageGeneration'] = 2;
$fs->reset([$dev, $dest, $dest . '.movetmp']);
$link = $db->rawConnection;
$db->rawConnection = new class($db->pdo) extends \PDO {
    /** @var FogFakePdo */
    private $_fake;

    public function __construct(FogFakePdo $fake)
    {
        $this->_fake = $fake;
    }

    public function query($query, ?int $fetchMode = null, ...$args): HostlessImageLockStatement
    {
        return new HostlessImageLockStatement($this->_fake->query($query));
    }

    public function prepare($query, $options = []): HostlessImageLockStatement
    {
        if (0 === strpos($query, 'SELECT COUNT(*) FROM `imageArchive`')) {
            throw new \PDOException('server has gone away');
        }
        return new HostlessImageLockStatement($this->_fake->prepare($query));
    }
};
$logAt = count($db->log);
$out = runCheckout(new RetryHost());
$db->rawConnection = $link;
$t->check(
    "f. the capture answers the failed read (got: $out)",
    0 === strpos($out, 'Unable to look up the generation of an older kept copy of the image')
);
$t->check(
    "f. the task was never saved, so nothing had to go back (saves: $taskSaves)",
    0 === $taskSaves && $progress === (int)$tasks[7]['taskStateID']
);
$t->check(
    'f. no event was written or retracted, and no newest-copy flag was set',
    [] === webhookStatements(array_slice($db->log, $logAt)) && !writesTo($seen, 'imageGroupAssoc')
);
$t->check(
    'f. nothing moved',
    0 === $fs->tried() && $fs->has($dev) && $fs->has($dest) && $fs->has($dest . '.movetmp')
);
$out = runCheckout(new RetryHost());
$t->check(
    "f. the retry lands the capture, and the older copy gets its number (got: $out)",
    '##' === $out && 1 === $fs->moved() && $complete === (int)$tasks[7]['taskStateID']
);

// ----- d2. a step after the commit throws

resetWorld(TaskType::DEPLOY);
$hooks->throwOn('HOST_TASKING_COMPLETE');
$mailsBefore = mailsSent();
$out = runCheckout(new RetryHost());
$t->check(
    "d2. a listener that throws after the commit still answers '##' (got: $out)",
    '##' === $out
);
$t->check(
    'd2. the task is Complete and was saved once (saves: ' . $taskSaves . ')',
    $complete === (int)$tasks[7]['taskStateID'] && 1 === $taskSaves
);
$t->check('d2. the audit row is marked partial', auditHas(Audit::PARTIAL));
$t->check(
    'd2. the steps after it still ran: the email and the task log row',
    mailsSent() === $mailsBefore + 1
    && 1 === count(inserts($seen, 'taskLog'))
);
$hooks->throwOn('');

// ----- d. the task log fails after the commit

resetWorld(TaskType::DEPLOY);
$refuse['taskLog'] = true;
$mailsBefore = mailsSent();
$out = runCheckout(new RetryHost());
$t->check(
    "d. a task-log failure after the commit still answers '##' (got: $out)",
    '##' === $out
);
$t->check(
    'd. the task is Complete',
    $complete === (int)$tasks[7]['taskStateID']
);
$t->check('d. the audit row is marked partial', auditHas(Audit::PARTIAL));
$t->check(
    'd. the audit row is not marked failed',
    !auditHas(Audit::FAILED)
);
$t->check(
    'd. the email still went out once',
    mailsSent() === $mailsBefore + 1
);

// ----- e. an invalid host throws before any side effect

resetWorld(TaskType::MULTICAST);
$mailsBefore = mailsSent();
$out = runCheckout(new Host());
$t->check(
    "e. an invalid host answers its error, not '##' (got: $out)",
    'Host is not valid; the task cannot be completed' === $out
);
$t->check(
    'e. an invalid host changes no client count, sends no mail, writes no task'
    . ' or host',
    [] === $sessionWrites && mailsSent() === $mailsBefore
    && -1 === lastTaskWrite() && !writesTo($seen, 'hosts')
);

$t->finish();
