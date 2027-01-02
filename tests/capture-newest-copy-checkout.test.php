<?php
/**
 * A capture that completes marks the group of its node as the newest copy
 * (#2961, ADR 0060).
 *
 * THE RISK. The replicator copies an image from the group that holds the
 * newest copy. If checkout() flags the wrong group, or flags it outside the
 * transaction that completes the task, or leaves the flag after the upload
 * could not be moved, replication copies old files over the new capture, or
 * stops copying it. The cases:
 *
 *   a. a capture on a node of group 2 sets the flag for group 2, inside the
 *      transaction that saves the task as Complete, before its COMMIT, and
 *      the upload moves after the commit
 *   b. a capture on a node of the primary group clears every flag
 *   c. a capture on a node whose group the image lacks (a Location node)
 *      changes no flag, completes, and marks the run PARTIAL
 *   d. a node that is not a master, or is disabled, is refused before
 *      anything is written: FOS gets the reason, the task stays in progress,
 *      the upload stays in dev/
 *   e. a failed move puts the flag back and then the task
 *   f. a failed task save writes no flag
 *   g. a deploy touches no flag
 *
 * checkout() is the real one, run against a fake database
 * (tests/lib/hostless-fixture.php), with a model of imageGroupAssoc behind
 * it. Only the outside world is stubbed: the database's answers and the
 * storage node's ssh. Built on tests/checkout-retry.test.php.
 *
 * Usage: php tests/capture-newest-copy-checkout.test.php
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

use FOG\Audit\Audit;
use FOG\Items\Host;
use FOG\Items\StorageNode;
use FOG\Items\Task;
use FOG\Items\TaskState;
use FOG\Items\TaskType;

require __DIR__ . '/lib/fog-test-harness.php';
require __DIR__ . '/lib/hostless-fixture.php';
require __DIR__ . '/lib/no-rand-wait.php';

FogTestHarness::boot('capture-newest-copy-checkout');
$db = FogTestHarness::fakeDb();

/** The raw connection. It also knows the storage pool of the pool cases. */
class NewestPdo extends FogFakePdo
{
    /** @var string the folder of pool 7 of node 3, '' for a node with no pool */
    public static $pool = '';

    public function prepare($sql)
    {
        if ('' === self::$pool) {
            return parent::prepare($sql);
        }
        $pool = ['snpPath' => self::$pool, 'snpFtpPath' => self::$pool, 'snpFilesystemUUID' => 'pool-uuid'];
        // StoragePaths::capturePool()
        if (0 === strpos($sql, 'SELECT p.snpPath, p.snpFtpPath, p.snpFilesystemUUID FROM storageNodePaths')) {
            return new FogFakeStatement([$pool]);
        }
        // StoragePaths::selection(): image 5 is on pool 7.
        if (false !== strpos($sql, 'LEFT JOIN imageOnNode i ON i.ionNodeID = n.ngmID AND i.ionImageID = ?')) {
            return new FogFakeStatement([[
                'legacyPath' => '/images', 'legacyFtpPath' => '/images', 'isExternal' => 0,
                'imageID' => 5, 'moving' => 0, 'poolID' => 7, 'poolPath' => self::$pool,
                'poolFtpPath' => self::$pool, 'poolEnabled' => 1, 'poolUuid' => 'pool-uuid',
                'defaultID' => null, 'defaultPath' => null, 'defaultFtpPath' => null,
                'defaultEnabled' => null, 'defaultUuid' => null,
            ]]);
        }
        return parent::prepare($sql);
    }
}

$db->pdo = new NewestPdo();
hostlessUsePdoImageLock($db);
$db->pdo->countValue = 0;
$db->pdo->rowCount = 0;
error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);

/** A small record that answers get() and isValid(). */
class NewestRecord
{
    private $_data;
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

/** A registered host, valid without a database row. */
class NewestHost extends Host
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
                return new NewestRecord(['primaryUser' => 'pat']);
            case 'snapinjob':
                return new NewestRecord([], false);
            case 'mac':
                return new NewestRecord(['mac' => 'aa:bb:cc:dd:ee:ff']);
        }
        return parent::get($key);
    }
}

/** The storage node a capture moves its upload on. */
class NewestNode extends StorageNode
{
    /** @var array what the next node answers, set by a case */
    public static $fields = [];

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
        $fixed = array_merge(
            [
                'id' => 31,
                'ftppath' => '/images',
                'user' => 'fog',
                'pass' => 'x',
                'ip' => '10.0.0.5',
                'name' => 'node31',
                'isEnabled' => 1,
                'isMaster' => 1,
                'storagegroupID' => 2,
            ],
            self::$fields
        );
        return $fixed[$key] ?? parent::get($key);
    }
}

/** The storage node's filesystem, as FOGSSH shows it. */
class NewestFs extends \FOG\Net\FOGSSH
{
    public const ROOT_MOUNT = "25 20 8:1 / / rw - ext4 /dev/root rw\n";
    public const STORAGE_MOUNT = "26 25 8:2 / /images rw - ext4 /dev/storage rw\n";

    public $host = '';
    public $username = '';
    public $password = '';
    public $tree = [];
    public $renameFails = false;
    public $moves = 0;
    public $tries = 0;
    public $mountInfo = self::ROOT_MOUNT;
    public $symlinks = [];
    public $lookupDenied = false;
    /** @var string where realpath() puts /images; '' leaves it as is */
    public $realRoot = '';
    /** @var array path => the time the node says it changed */
    public $mtimes = [];
    /** @var bool the disk of the pool is mounted */
    public $isPoolMounted = true;
    /** @var int how many times checkout asked for the mount of the pool */
    public $mountChecks = 0;

    /** The tree path of a path the node reports under its real root. */
    private function _local($path)
    {
        return '' !== $this->realRoot && 0 === strpos($path, $this->realRoot)
            ? '/images' . substr($path, strlen($this->realRoot))
            : $path;
    }

    public function reset(array $paths, $fails = false)
    {
        $this->tree = array_fill_keys($paths, true);
        $this->renameFails = $fails;
        $this->moves = 0;
        $this->tries = 0;
        $this->mountInfo = self::ROOT_MOUNT;
        $this->symlinks = [];
        $this->lookupDenied = false;
        $this->realRoot = '';
        $this->mtimes = [];
        $this->mountChecks = 0;
    }

    public function has($path)
    {
        return isset($this->tree[$path]);
    }

    public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
    {
        return $this;
    }

    public function disconnect()
    {
        return true;
    }

    public function exists($path)
    {
        if (array_key_exists($path, $this->symlinks)) {
            return $this->symlinks[$path];
        }
        return isset($this->tree[$path]);
    }

    public function sftp_realpath($path)
    {
        return '' !== $this->realRoot && 0 === strpos($path, '/images')
            ? $this->realRoot . substr($path, strlen('/images'))
            : $path;
    }

    public function sftp_lstat($path)
    {
        $path = $this->_local($path);
        if ($this->lookupDenied) {
            return false;
        }
        if (array_key_exists($path, $this->symlinks)) {
            return ['mode' => 0120777];
        }
        return in_array($path, ['/images/.', '/pools/fast/.'], true) || isset($this->tree[$path])
            ? ['mode' => 0040775, 'mtime' => $this->mtimes[rtrim($path, '/')] ?? 0]
            : false;
    }

    public function listDir($remote_dir)
    {
        $remote_dir = $this->_local($remote_dir);
        if (($this->lookupDenied && '/images' === $remote_dir)
            || (preg_match('#^(/images|/pools/fast)/dev#', $remote_dir) && !isset($this->tree[$remote_dir]))
        ) {
            return null;
        }
        $names = [];
        foreach (array_keys($this->tree) as $path) {
            if (dirname($path) === $remote_dir) {
                $names[] = basename($path);
            }
        }
        return $names;
    }

    public function sftpUrl($path)
    {
        return '/proc/self/mountinfo' === $path
            ? 'data://text/plain;base64,' . base64_encode($this->mountInfo)
            : '';
    }

    public function delete($path)
    {
        unset($this->tree[$path]);
        return true;
    }

    public function sftp_rename($from, $to)
    {
        if (preg_match('#^(/images|/pools/fast)/dev(-https)?/#', $from)) {
            ++$this->tries;
            if ($this->renameFails || !isset($this->tree[$from])) {
                return false;
            }
            ++$this->moves;
            // The upload moved: a marker in the statement log, so a test can
            // read the order of the move against the flag writes.
            $GLOBALS['db']->log[] = 'FS UPLOAD MOVED';
        }
        if (!isset($this->tree[$from])) {
            return false;
        }
        $this->tree[$to] = $this->tree[$from];
        unset($this->tree[$from]);
        return true;
    }

    public function matchesCapturePool(string $root, string $alias, string $uuid): bool
    {
        ++$this->mountChecks;
        return $this->isPoolMounted && ['/pools/fast', '/pools/fast', 'pool-uuid'] === [$root, $alias, $uuid];
    }

    public function sftp_chmod($path, $mode)
    {
        return true;
    }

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
 * Builds a TaskQueue around a loaded task without running its constructor.
 *
 * @param Task $Task the task
 *
 * @return object
 */
function newestQueue(Task $Task)
{
    $tq = (new \ReflectionClass('FOG\TaskHandling\TaskQueue'))
        ->newInstanceWithoutConstructor();
    foreach ([
        'Task' => $Task,
        'imagingTask' => true,
        'Image' => $Task->getImage(),
        'StorageNode' => new NewestNode(),
    ] as $name => $value) {
        $p = new \ReflectionProperty('FOG\TaskHandling\TaskingElement', $name);
        $p->setAccessible(true);
        $p->setValue($tq, $value);
    }
    return $tq;
}

/**
 * The INSERTs and UPDATEs of one table, as column => bound value maps.
 *
 * @param array  $seen  [sql, params] pairs
 * @param string $table the table name
 *
 * @return array
 */
function newestWrites(array $seen, $table)
{
    $out = [];
    foreach ($seen as $one) {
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
 * @param string $sql   the statement
 * @param string $table the table name
 *
 * @return bool
 */
function newestModelSave($sql, $table)
{
    return 0 === strpos($sql, 'INSERT INTO `' . $table . '`')
        || (0 === strpos($sql, 'UPDATE `' . $table . '` SET')
            && false !== strpos($sql, ':fog_pk_id'));
}

/** @var array what each table is told to refuse; hash: the clear of the upload token hash */
$refuse = ['tasks' => false, 'images' => false, 'hash' => false];
/** @var array the model of the task table */
$tasks = [];
/** @var array every [sql, params] the database saw */
$seen = [];
/** @var array the model of imageGroupAssoc: group id => [primary, newest] */
$assoc = [];

/**
 * Puts the world back: one task of a type, an image in groups 1 and 2.
 *
 * @param int   $typeID the task type
 * @param array $fields the fields of the node
 *
 * @return void
 */
function newestWorld($typeID, array $fields = [])
{
    global $refuse, $tasks, $seen, $assoc, $db;
    $refuse = ['tasks' => false, 'images' => false, 'hash' => false];
    $seen = [];
    $db->error = false;
    $db->log = [];
    NewestNode::$fields = $fields;
    $assoc = [1 => ['primary' => 1, 'newest' => 0], 2 => ['primary' => 0, 'newest' => 0]];
    $imageColumns = [
        'imageTypeValue' => 'single', 'imageTypeName' => 'Single Disk',
        'imageServerSize' => 0, 'imageSectorSize' => 0, 'imageReplicate' => 1,
        'imageProtect' => 0, 'imagePartitionTypeValue' => 'all',
        'imagePartitionTypeName' => 'Everything', 'imageMagnetUri' => '',
        'imageLastDeploy' => null, 'imageGeneration' => 0, 'imageFormat' => 0,
        'imageDesc' => '', 'imageDateTime' => '2026-11-27 10:00:00',
        'imageCreateBy' => 'fog', 'imageCompress' => 6, 'imageBuilding' => 0,
        'imageAllowRemotePull' => 0, 'imageArchiveKeep' => 0,
    ];
    $tasks = [
        7 => hostlessRow(array_merge($imageColumns, [
            'taskTypeID' => $typeID,
            'taskHostID' => 12,
            'taskTokenHash' => '',
            'taskStateID' => TaskState::getProgressState(),
            'taskPCT' => 42,
            'taskPercentText' => '42',
            'taskMulticastSessionID' => null,
        ])),
    ];
}

$base = null;
$db->responder = function ($sql, $params) use (&$base, &$refuse, &$tasks, &$seen, &$assoc, $db) {
    $params = (array)$params;
    // Task::pinnedCaptureNode() reads the node of a pool case. Its own folder
    // is /images, and the pool is another folder.
    if ('' !== NewestPdo::$pool && 0 === strpos($sql, 'SELECT `nfsGroupMembers`.*')) {
        $db->error = false;
        return [
            'ngmID' => 3, 'ngmMemberName' => 'node3', 'ngmIsMasterNode' => 1,
            'ngmGroupID' => 2, 'ngmIsEnabled' => 1, 'ngmRootPath' => '/images',
            'ngmFTPPath' => '/images', 'ngmHostname' => '10.0.0.5', 'ngmUser' => 'fog',
            'ngmPass' => 'x', 'ngmSshPort' => 22, 'ngmIsExternal' => 0,
        ];
    }
    if (null === $base) {
        $base = hostlessResponder($tasks, $seen);
    }
    $db->error = false;
    // ImageSource, on the model of imageGroupAssoc.
    if (0 === strpos($sql, 'SELECT `igaStorageGroupID` AS `gid`')) {
        $seen[] = [$sql, $params];
        $rows = [];
        ksort($assoc);
        foreach ($assoc as $gid => $row) {
            $rows[] = ['gid' => $gid, 'isprimary' => $row['primary'], 'newest' => $row['newest']];
        }
        return $rows;
    }
    if (0 === strpos($sql, 'UPDATE `imageGroupAssoc`')) {
        $seen[] = [$sql, $params];
        foreach ($assoc as $gid => &$row) {
            if (false !== strpos($sql, '`igaNewest` = 1 WHERE')) {
                // landed(): only the row that is still 2 becomes 1.
                if ((int)$params[':group'] === $gid && 2 === $row['newest']) {
                    $row['newest'] = 1;
                }
            } elseif (false !== strpos($sql, 'IF(')) {
                // promote() uses 2. revert() restores the previous flag.
                $flag = false !== strpos($sql, 'IF(`igaStorageGroupID` = :group, 1, 0)') ? 1 : 2;
                $row['newest'] = (int)$params[':group'] === $gid ? $flag : 0;
            } else {
                $row['newest'] = 0;
            }
        }
        unset($row);
        return [];
    }
    // The mark of a later boot, and the clear of the hash (#4130).
    if (0 === strpos($sql, 'SELECT `taskUploadIP` FROM `tasks`')) {
        return [['taskUploadIP' => $tasks[7]['taskUploadIP'] ?? '']];
    }
    if (0 === strpos($sql, 'UPDATE `tasks` SET `taskUploadTokenHash` = :hash')) {
        if ($refuse['hash']) {
            $db->error = 'refused';
            return [];
        }
        $tasks[7]['taskUploadTokenHash'] = $params[':hash'];
        return [];
    }
    // The image row save (the new generation) fails without a throw, as
    // FOGController::save() does on a database error.
    if (newestModelSave($sql, 'images') && $refuse['images']) {
        $db->error = 'refused';
        $seen[] = [$sql, $params];
        return [];
    }
    // The locked read before a failed move puts the task back (#3447).
    if (0 === strpos($sql, 'SELECT `taskID` FROM `tasks` WHERE `taskID` = :id AND `taskStateID`')) {
        $seen[] = [$sql, $params];
        return (int)$tasks[7]['taskStateID'] === (int)$params[':state'] ? [['taskID' => 7]] : [];
    }
    if (newestModelSave($sql, 'tasks') && $refuse['tasks']) {
        $db->error = 'refused';
        $seen[] = [$sql, $params];
        return [];
    }
    if (newestModelSave($sql, 'tasks')) {
        foreach (newestWrites([[$sql, $params]], 'tasks') as $row) {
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
    if (false !== strpos($sql, 'FROM `taskStates`')
        && false !== strpos($sql, ':id')
    ) {
        $seen[] = [$sql, $params];
        return ['tsID' => (int)$params[':id'], 'tsName' => 'state'];
    }
    return $base($sql, $params);
};

$fs = new NewestFs();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $fs);
$_POST['mac'] = 'aa:bb:cc:dd:ee:ff';

/**
 * Runs one checkout of task 7 and returns what it answered.
 *
 * @return string
 */
function newestCheckout($step = 'checkout')
{
    FogTestHarness::setStatic('FOGBase', 'Host', new NewestHost());
    $tq = newestQueue(new Task(7));
    ob_start();
    try {
        if ('checkIn' === $step) {
            // This fixture supplies the selected task to test storage admission.
            $checkIn = new \ReflectionMethod(\FOG\TaskHandling\TaskQueue::class, '_checkInSelectedTask');
            $checkIn->setAccessible(true);
            $checkIn->invoke($tq);
        } else {
            $tq->$step();
        }
    } catch (\Throwable $e) {
        echo 'THROWN ' . $e->getMessage();
    }
    return (string)ob_get_clean();
}

/**
 * The flags of the model, group id => newest.
 *
 * @return array
 */
function newestFlags()
{
    global $assoc;
    return array_map(static function ($row) {
        return $row['newest'];
    }, $assoc);
}

/**
 * The position of the first statement of the log that starts with a prefix,
 * from an offset; -1 for none.
 *
 * @param array  $log    the statements
 * @param string $prefix the start of the statement
 * @param int    $from   where to begin
 *
 * @return int
 */
function newestAt(array $log, $prefix, $from = 0)
{
    foreach ($log as $i => $sql) {
        if ($i >= $from && 0 === strpos(trim((string)$sql), $prefix)) {
            return $i;
        }
    }
    return -1;
}

/**
 * Whether an audit row of this request carries a value.
 *
 * @param string $value the value
 *
 * @return bool
 */
function newestAudit($value)
{
    global $seen;
    foreach (newestWrites($seen, 'auditLog') as $row) {
        if (in_array($value, $row, true)) {
            return true;
        }
    }
    return false;
}

/**
 * Whether one audit row of this request carries every given column value.
 *
 * @param array $want auditLog column (alType, alOutcome, ...) => value
 *
 * @return bool
 */
function newestAuditRow(array $want)
{
    global $seen;
    foreach (newestWrites($seen, 'auditLog') as $row) {
        if ($want === array_intersect_key($row, $want)) {
            return true;
        }
    }
    return false;
}

$t = new FogChecks();
$progress = TaskState::getProgressState();
$complete = TaskState::getCompleteState();
$dev = '/images/dev/aabbccddeeff';
$dest = '/images/win11-base';

// ----- a. the flag is written in the transaction that completes the task

newestWorld(TaskType::CAPTURE);
$fs->reset([$dev]);
$out = newestCheckout();
$t->check("a. the capture completes: '##' (got: $out)", '##' === $out);
$t->check(
    'a. the flag is on group 2 and only there, and it is 1 (landed) at the end (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 1] === newestFlags()
);
$start = newestAt($db->log, 'START TRANSACTION');
$taskSave = newestAt($db->log, 'INSERT INTO `tasks`', $start);
if (-1 === $taskSave) {
    $taskSave = newestAt($db->log, 'UPDATE `tasks`', $start);
}
$flagWrite = newestAt($db->log, 'UPDATE `imageGroupAssoc` SET `igaNewest` = IF(', $start);
$commit = newestAt($db->log, 'COMMIT', $start);
$t->check(
    "a. the flag is written (as 2, landing) after the task save and before the COMMIT (start $start, task $taskSave, flag $flagWrite, commit $commit)",
    $start >= 0 && $taskSave > $start && $flagWrite > $taskSave && $commit > $flagWrite
);
// The flag becomes 1 (landed) only after the upload moved and the new
// generation is saved, so handBack() cannot clear it in between.
$moved = newestAt($db->log, 'FS UPLOAD MOVED', $commit);
$generationSave = newestAt($db->log, 'UPDATE `images` SET', $moved);
$landedWrite = newestAt($db->log, 'UPDATE `imageGroupAssoc` SET `igaNewest` = 1 WHERE', $commit);
$t->check(
    "a. the flag turns 1 only after the move and the generation save, both after the COMMIT (commit $commit, move $moved, generation $generationSave, landed $landedWrite)",
    $commit > 0 && $moved > $commit && $generationSave > $moved && $landedWrite > $generationSave
);
$t->check(
    'a. two flag writes in all: the 2 and the 1',
    2 === count(array_filter($db->log, static function ($sql) {
        return 0 === strpos(trim((string)$sql), 'UPDATE `imageGroupAssoc`');
    }))
);
$t->check(
    'a. the upload moves after the commit, into place',
    1 === $fs->moves && $fs->has($dest) && !$fs->has($dev)
);
$t->check('a. the task is Complete', $complete === (int)$tasks[7]['taskStateID']);

// ----- b. a capture on the primary group's node clears the flag

newestWorld(TaskType::CAPTURE, ['storagegroupID' => 1]);
$assoc[2]['newest'] = 1;
$fs->reset([$dev]);
$out = newestCheckout();
$t->check("b. the capture completes: '##' (got: $out)", '##' === $out);
$t->check(
    'b. every flag is cleared (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 0] === newestFlags()
);

// ----- c. a node whose group the image lacks

newestWorld(TaskType::CAPTURE, ['storagegroupID' => 9]);
$assoc[2]['newest'] = 1;
$fs->reset([$dev]);
$out = newestCheckout();
$t->check("c. the capture completes: '##' (got: $out)", '##' === $out);
$t->check(
    'c. no flag moved (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 1] === newestFlags()
        && [] === newestWrites(
            array_filter($seen, static function ($one) {
                return 0 === strpos($one[0], 'UPDATE `imageGroupAssoc`');
            }),
            'imageGroupAssoc'
        )
);
$t->check('c. the upload still moves into place', $fs->has($dest));
$t->check('c. the run is marked PARTIAL', newestAudit(Audit::PARTIAL));

// ----- d. a node that cannot take a capture

foreach ([
    'not a master' => ['isMaster' => 0],
    'disabled' => ['isEnabled' => 0],
] as $label => $fields) {
    newestWorld(TaskType::CAPTURE, $fields);
    $fs->reset([$dev]);
    $out = newestCheckout();
    $t->check(
        "d. a node that is $label: FOS gets the reason, not '##' (got: $out)",
        '##' !== $out && false !== strpos($out, 'has no enabled master node')
    );
    $t->check(
        "d. $label: no task write, no flag write, no move",
        [] === newestWrites($seen, 'tasks')
            && [1 => 0, 2 => 0] === newestFlags()
            && 0 === $fs->tries && $fs->has($dev)
            && $progress === (int)$tasks[7]['taskStateID']
    );
    $t->check("d. $label: the run is marked FAILED", newestAudit(Audit::FAILED));
    // The check-in asks the same, before the computer uploads (#4429).
    newestWorld(TaskType::CAPTURE, $fields);
    $before = $tasks[7];
    $out = newestCheckout('checkIn');
    $t->check(
        "d. $label: the check-in refuses the upload, and the task keeps its state (got: $out)",
        false !== strpos($out, 'has no enabled master node') && $before === $tasks[7]
            && [] === newestWrites($seen, 'tasks')
    );
}

// ----- e. a failed move puts the flag back, then the task

newestWorld(TaskType::CAPTURE);
$assoc[1]['newest'] = 0;
$fs->reset([$dev], true);
$out = newestCheckout();
$t->check(
    "e. the move fails: FOS gets the error (got: $out)",
    0 === strpos($out, 'Unable to move the captured image into place')
);
$t->check(
    'e. the flag is back where it was (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 0] === newestFlags()
);
$flagWrites = [];
foreach ($db->log as $i => $sql) {
    if (0 === strpos(trim((string)$sql), 'UPDATE `imageGroupAssoc`')) {
        $flagWrites[] = $i;
    }
}
$restore = -1;
foreach ($db->log as $i => $sql) {
    if ($i > ($flagWrites[1] ?? PHP_INT_MAX) && newestModelSave(trim((string)$sql), 'tasks')) {
        $restore = $i;
        break;
    }
}
$t->check(
    'e. the flag is set, put back, and only then is the task put back ('
    . json_encode($flagWrites) . ', restore ' . $restore . ')',
    2 === count($flagWrites) && $restore > $flagWrites[1]
);
$t->check(
    'e. the task is back in progress',
    $progress === (int)$tasks[7]['taskStateID']
);

// ----- f. a failed task save writes no flag

newestWorld(TaskType::CAPTURE);
$fs->reset([$dev]);
$refuse['tasks'] = true;
$out = newestCheckout();
$t->check(
    "f. a failed Task save answers its error (got: $out)",
    'Failed to update Task' === $out
);
$t->check(
    'f. no flag was written (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 0] === newestFlags() && 0 === $fs->tries
);

// ----- h. a failed generation save keeps the flag at 2 (landing)

newestWorld(TaskType::CAPTURE);
$fs->reset([$dev]);
$refuse['images'] = true;
$out = newestCheckout();
$t->check(
    'h. the generation save fails: the flag stays 2, never 1, so handBack() cannot match the old generation (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 2] === newestFlags()
        && -1 === newestAt($db->log, 'UPDATE `imageGroupAssoc` SET `igaNewest` = 1 WHERE')
);
$t->check('h. the run is marked PARTIAL', newestAudit('Image captured; the newest-copy flag stays landing: the image generation was not saved'));

// ----- g. a deploy touches no flag

newestWorld(TaskType::DEPLOY);
$assoc[2]['newest'] = 1;
$out = newestCheckout();
$t->check("g. the deploy completes (got: $out)", '##' === $out);
$t->check(
    'g. the flag is where it was (' . json_encode(newestFlags()) . ')',
    [1 => 0, 2 => 1] === newestFlags()
        && -1 === newestAt($db->log, 'UPDATE `imageGroupAssoc`')
);

$httpsDev = '/images/dev-https/aabbccddeeff';
$recovery = $dest . '.movetmp';
$mountedRoot = NewestFs::ROOT_MOUNT . NewestFs::STORAGE_MOUNT;
foreach ([
    'symbolic link' => ['symbolic link', [$dest => true], $mountedRoot, false],
    'dangling symbolic link' => ['symbolic link', [$dest => false], $mountedRoot, false],
    'mount point' => ['mount point', [], $mountedRoot . "27 26 8:3 / $dest rw - ext4 /dev/other rw\n", false],
    'same-device bind mount' => [
        'mount point', [], $mountedRoot . "27 26 8:2 /another $dest rw - ext4 /dev/storage rw\n", false,
    ],
    'mount below the destination' => [
        'mount point', [], $mountedRoot . "27 26 8:2 /another $dest/child rw - ext4 /dev/storage rw\n", false,
    ],
    'permission denied' => ['Unable to verify the capture destination', [], $mountedRoot, true],
] as $case => [$reason, $links, $mountInfo, $denied]) {
    foreach ([$dev, $httpsDev] as $staging) {
        newestWorld(TaskType::CAPTURE);
        $assoc[3] = ['primary' => 0, 'newest' => 1];
        if ($staging === $httpsDev) {
            $tasks[7]['taskUploadTokenHash'] = str_repeat('a', 64);
        }
        $fs->reset([$dest, $recovery, $staging, $staging . '/image.img']);
        $fs->tree[$dest] = 'old image';
        $fs->tree[$staging] = 'new capture';
        $fs->tree[$recovery] = 'previous recovery';
        $fs->mountInfo = $mountInfo;
        $fs->lookupDenied = $denied;
        $fs->symlinks = $links;
        $before = $fs->tree;
        $label = $case . ' over ' . ($staging === $dev ? 'NFS' : 'HTTPS');
        $attempts = 'symbolic link' === $case ? 2 : 1;
        for ($attempt = 1; $attempt <= $attempts; ++$attempt) {
            $out = newestCheckout();
            $t->check("$label ($attempt): checkout reports $reason (got: $out)", false !== strpos($out, $reason));
            $t->check(
                "$label ($attempt): image, staging, recovery, task and replication source are preserved",
                $before === $fs->tree && 0 === $fs->tries
                    && $progress === (int)$tasks[7]['taskStateID']
                    && [1 => 0, 2 => 0, 3 => 1] === newestFlags()
                    && [] === newestWrites($seen, 'images')
            );
        }
    }
}

// A node whose SFTP cannot read a full Linux mount table (a FreeBSD NAS, a
// chrooted SFTP user) skips the mount check: the capture lands as it did
// before the check existed. The symbolic-link refusal still applies there.
foreach (['mount table unavailable' => '', 'mount table truncated' => rtrim($mountedRoot, "\n")] as $case => $mountInfo) {
    foreach ([$dev, $httpsDev] as $staging) {
        newestWorld(TaskType::CAPTURE);
        if ($staging === $httpsDev) {
            $tasks[7]['taskUploadTokenHash'] = str_repeat('a', 64);
        }
        $fs->reset([$dest, $staging, $staging . '/image.img']);
        $fs->tree[$dest] = 'old image';
        $fs->tree[$staging] = 'new capture';
        $fs->mountInfo = $mountInfo;
        $fs->symlinks = [];
        $out = newestCheckout();
        $t->check(
            "$case over " . ($staging === $dev ? 'NFS' : 'HTTPS') . ': the mount check is skipped and the capture lands',
            '##' === $out && 'new capture' === ($fs->tree[$dest] ?? null) && !$fs->has($staging)
        );
        $fs->symlinks = [$dest => true];
        $fs->tree[$staging] = 'new capture';
        // The next capture: a task that has ended moves nothing (#3436).
        $tasks[7]['taskStateID'] = $progress;
        $t->check(
            "$case over " . ($staging === $dev ? 'NFS' : 'HTTPS') . ': a symbolic link is still refused',
            false !== strpos(newestCheckout(), 'symbolic link')
        );
    }
}

foreach ([$dev, $httpsDev] as $staging) {
    newestWorld(TaskType::CAPTURE);
    if ($staging === $httpsDev) {
        $tasks[7]['taskUploadTokenHash'] = str_repeat('a', 64);
    }
    $fs->reset([$dest, $staging, $staging . '/image.img']);
    $fs->tree[$staging] = 'new capture';
    $fs->mountInfo = $mountedRoot;
    $fs->symlinks = [$dest => true];
    $refused = newestCheckout();
    $fs->symlinks = [];
    $out = newestCheckout();
    $t->check(
        'retry after path correction: a regular directory on the mounted storage root is replaced from ' . $staging,
        false !== strpos($refused, 'symbolic link') && '##' === $out && 1 === $fs->moves
            && 'new capture' === ($fs->tree[$dest] ?? null)
            && !$fs->has($staging) && !$fs->has($recovery)
            && [1 => 0, 2 => 1] === newestFlags() && $complete === (int)$tasks[7]['taskStateID']
    );
}

// Which folder lands (#4130). The task has a hash, except in the last case.
// The mark says that the PC called hostinfo.php again. The times are the
// node's: 5000 is any clock, and a time of 0 is unknown. The HTTPS folder has
// a committed file, so without the compare a partial upload would land.
$pcAddress = '10.0.0.50';
$mark = \FOG\Net\UploadToken::ASKED_AGAIN;
$partial = [$httpsDev => 5000, "$httpsDev/image.img" => 4900, "$httpsDev/next.img.part" => 5000];
$newer = [$dev => 5100, "$dev/image.img" => 5200];
$older = [$dev => 1000, "$dev/image.img" => 1001];
$unsure = 'FOG cannot tell which upload is the new capture';
$notUsed = 'No file was uploaded over HTTPS';
foreach ([
    'no NFS folder' => [[], $partial, $mark, 'HTTPS files'],
    'an NFS folder with no files' => [[$dev => 9000], $partial, $mark, 'HTTPS files'],
    'older NFS files, a normal HTTPS capture' => [$older, $partial, $pcAddress, 'HTTPS files'],
    'older NFS files, a post-init script set the mark' => [$older, $partial, $mark, 'HTTPS files'],
    'a second boot over NFS' => [$newer, $partial, $mark, 'NFS files'],
    'a second boot over NFS, a file with an old time' => [[$dev => 5100, "$dev/image.img" => 12], $partial, $mark, 'NFS files'],
    'a second boot over NFS, an empty HTTPS folder' => [$newer, [$httpsDev => 5000], $mark, 'NFS files'],
    'newer NFS files without the mark' => [$newer, $partial, $pcAddress, $unsure],
    'newer NFS files, a token with no address' => [$newer, $partial, '', $unsure],
    'the same time' => [[$dev => 5000, "$dev/image.img" => 4000], $partial, $mark, $unsure],
    'an unknown time over NFS' => [[$dev => 5100, "$dev/image.img" => 0], $partial, $mark, $unsure],
    'an unknown time over HTTPS' => [$newer, [$httpsDev => 0] + $partial, $mark, $unsure],
    'a second boot over NFS, the hash cannot be cleared' => [$newer, $partial, $mark, $unsure, 'refuse'],
    'newer NFS files, the HTTPS folder landed before' => [$newer, [], $mark, $notUsed],
    'no hash, an old HTTPS folder' => [$older, $partial, '', 'NFS files', 'no hash'],
] as $case => $row) {
    [$nfs, $https, $from, $result] = $row;
    $extra = $row[4] ?? '';
    newestWorld(TaskType::CAPTURE);
    $assoc[3] = ['primary' => 0, 'newest' => 1];
    $refuse['hash'] = 'refuse' === $extra;
    $tasks[7]['taskUploadTokenHash'] = 'no hash' === $extra ? '' : str_repeat('a', 64);
    $tasks[7]['taskUploadIP'] = $from;
    $fs->reset(array_merge([$dest], array_keys($nfs), array_keys($https)));
    $fs->tree[$dest] = 'old image';
    if ($nfs) {
        $fs->tree[$dev] = 'NFS files';
    }
    if ($https) {
        $fs->tree[$httpsDev] = 'HTTPS files';
    }
    $fs->mountInfo = $mountedRoot;
    $fs->mtimes = $nfs + $https;
    $before = $fs->tree;
    $out = newestCheckout();
    if ('HTTPS files' === $result || 'NFS files' === $result) {
        $t->check("$case: the $result land (got: $out)", '##' === $out && $result === ($fs->tree[$dest] ?? null));
        if ('NFS files' === $result) {
            // The same checkout again, as after a lost answer.
            $tasks[7]['taskStateID'] = $progress;
            newestCheckout();
            $t->check("$case: a retry does not put the HTTPS folder over it", 'NFS files' === ($fs->tree[$dest] ?? null));
        }
        continue;
    }
    $t->check("$case: checkout says why (got: $out)", false !== strpos($out, $result));
    $t->check(
        "$case: the image, both folders, the task and the replication source stay",
        $before === $fs->tree && 0 === $fs->tries && $progress === (int)$tasks[7]['taskStateID']
            && [1 => 0, 2 => 0, 3 => 1] === newestFlags()
    );
}

// A capture into a storage pool: the two folders are those of the pool. The
// folders of the same PC in the node's own folder would give the other result,
// and they stay.
$poolRoot = '/pools/fast';
$inPool = static function (array $times) use ($poolRoot): array {
    $out = [];
    foreach ($times as $path => $time) {
        $out[$poolRoot . substr($path, strlen('/images'))] = $time;
    }
    return $out;
};
foreach ([
    'a second boot over NFS' => [$newer, $older, $mark, 'NFS files'],
    'older NFS files' => [$older, $newer, $mark, 'HTTPS files'],
    'newer NFS files without the mark' => [$newer, $older, $pcAddress, $unsure],
] as $case => [$nfs, $nodeNfs, $from, $result]) {
    newestWorld(TaskType::CAPTURE);
    NewestPdo::$pool = $poolRoot;
    $tasks[7]['taskCapturePathID'] = 7;
    $tasks[7]['taskUploadTokenHash'] = str_repeat('a', 64);
    $tasks[7]['taskUploadIP'] = $from;
    $times = $inPool($nfs + $partial) + $nodeNfs + $partial;
    $fs->reset(array_merge(["$poolRoot/win11-base", $dest], array_keys($times)));
    $fs->tree["$poolRoot/win11-base"] = 'old image';
    $fs->tree[$dest] = 'node image';
    $fs->tree["$poolRoot/dev/aabbccddeeff"] = 'NFS files';
    $fs->tree["$poolRoot/dev-https/aabbccddeeff"] = 'HTTPS files';
    $fs->tree[$dev] = $fs->tree[$httpsDev] = 'files of the node folder';
    $fs->mountInfo = $mountedRoot . "28 25 8:4 / /pools/fast rw - ext4 /dev/pool rw\n";
    $fs->mtimes = $times;
    $before = $fs->tree;
    $out = newestCheckout();
    NewestPdo::$pool = '';
    $t->check(
        "a pool, $case: nothing in the node's own folder changes",
        'node image' === ($fs->tree[$dest] ?? null)
            && 'files of the node folder' === ($fs->tree[$dev] ?? null)
            && 'files of the node folder' === ($fs->tree[$httpsDev] ?? null)
    );
    if ($unsure === $result) {
        $t->check(
            "a pool, $case: checkout names the folder of the pool, and nothing moves (got: $out)",
            false !== strpos($out, $result) && false !== strpos($out, "$poolRoot/dev/aabbccddeeff")
                && $before === $fs->tree && 0 === $fs->tries
        );
        continue;
    }
    $t->check(
        "a pool, $case: the $result of the pool land in the pool (got: $out)",
        '##' === $out && $result === ($fs->tree["$poolRoot/win11-base"] ?? null)
    );
}

// The disk of the pool is not mounted at checkout. The folders below the mount
// point say nothing about the upload, so checkout looks at none of them. The
// same checkout lands after the disk is mounted again.
$poolHttps = "$poolRoot/dev-https/aabbccddeeff";
$onDisk = $inPool($partial);
foreach ([
    'an empty mount point' => [],
    'an empty HTTPS folder below the mount point' => [$poolHttps => 5000],
    'old folders below the mount point' => $inPool($newer + $partial),
] as $case => $below) {
    newestWorld(TaskType::CAPTURE);
    NewestPdo::$pool = $poolRoot;
    $hash = str_repeat('a', 64);
    $tasks[7]['taskCapturePathID'] = 7;
    $tasks[7]['taskUploadTokenHash'] = $hash;
    $tasks[7]['taskUploadIP'] = $mark;
    $fs->reset(array_keys($below));
    $fs->isPoolMounted = false;
    $fs->mountInfo = $mountedRoot;
    $fs->mtimes = $below;
    $before = $fs->tree;
    $out = newestCheckout();
    $t->check(
        "no mount, $case: checkout names the mount and the folders of the pool (got: $out)",
        "The capture pool mount or its SFTP alias is unavailable. The upload remains in $poolRoot/dev-https or $poolRoot/dev"
            . ' for at least 7 days after the upload.' === $out
    );
    $t->check(
        "no mount, $case: the token hash, the task and the folders stay",
        $hash === $tasks[7]['taskUploadTokenHash'] && $progress === (int)$tasks[7]['taskStateID']
            && $before === $fs->tree && 0 === $fs->tries && [1 => 0, 2 => 0] === newestFlags()
    );
    $fs->reset(array_merge(["$poolRoot/win11-base"], array_keys($onDisk)));
    $fs->isPoolMounted = true;
    $fs->tree["$poolRoot/win11-base"] = 'old image';
    $fs->tree[$poolHttps] = 'HTTPS files';
    $fs->mountInfo = $mountedRoot . "28 25 8:4 / /pools/fast rw - ext4 /dev/pool rw\n";
    $fs->mtimes = $onDisk;
    $out = newestCheckout();
    NewestPdo::$pool = '';
    $t->check(
        "no mount, $case: the capture lands after the mount is back (got: $out)",
        '##' === $out && 'HTTPS files' === ($fs->tree["$poolRoot/win11-base"] ?? null)
    );
}
// A capture into the node's own folder has no pool, so nothing asks for a mount.
newestWorld(TaskType::CAPTURE);
$fs->reset([$dest, $dev, "$dev/image.img"]);
$fs->tree[$dev] = 'NFS files';
$fs->mountInfo = $mountedRoot;
$fs->isPoolMounted = false;
$out = newestCheckout();
$fs->isPoolMounted = true;
$t->check(
    "no pool: the capture lands, and no mount of a pool is asked for (got: $out)",
    '##' === $out && 'NFS files' === ($fs->tree[$dest] ?? null) && 0 === $fs->mountChecks
);

// The skipped mount check is visible: the capture's audit row is PARTIAL
// with the reason as its text.
newestWorld(TaskType::CAPTURE);
$fs->reset([$dest, $dev, $dev . '/image.img']);
$fs->tree[$dest] = 'old image';
$fs->tree[$dev] = 'new capture';
$fs->mountInfo = '';
$out = newestCheckout();
$t->check(
    "an unreadable mount table: the capture lands and the audit row is PARTIAL (got: $out)",
    '##' === $out && 'new capture' === ($fs->tree[$dest] ?? null)
        && newestAuditRow(['alType' => 'capture.mountcheck', 'alOutcome' => Audit::PARTIAL, 'alText' => 'The storage node mount table could not be read, so mount points under /images were not checked.'])
);
// The skipped check is a side row, so a move that fails afterward still
// marks the checkout FAILED with its own reason, not the mount-check text.
newestWorld(TaskType::CAPTURE);
$fs->reset([$dest, $dev, $dev . '/image.img'], true);
$fs->tree[$dest] = 'old image';
$fs->tree[$dev] = 'new capture';
$fs->mountInfo = '';
$out = newestCheckout();
$t->check(
    "an unreadable mount table, then a failed move: FAILED keeps its own reason (got: $out)",
    'old image' === ($fs->tree[$dest] ?? null)
        && newestAudit(Audit::FAILED)
        && newestAuditRow(['alType' => 'capture.mountcheck', 'alOutcome' => Audit::PARTIAL])
        && !newestAuditRow(['alOutcome' => Audit::FAILED, 'alText' => 'The storage node mount table could not be read, so mount points under /images were not checked.'])
);

// A mount at the storage root itself is allowed, even when the node's
// realpath() puts the configured root somewhere else.
newestWorld(TaskType::CAPTURE);
$fs->reset([$dest, $dev, $dev . '/image.img']);
$fs->tree[$dest] = 'old image';
$fs->tree[$dev] = 'new capture';
$fs->realRoot = '/data/images';
$fs->mountInfo = NewestFs::ROOT_MOUNT . "26 25 8:2 / /data/images rw - ext4 /dev/storage rw\n";
$out = newestCheckout();
$t->check(
    "a mount at the real storage root does not block the capture (got: $out)",
    '##' === $out && 'new capture' === ($fs->tree[$dest] ?? null)
);

// A mount point with a space is escaped as \040 in mountinfo. It is still
// the destination's mount point, so the capture is refused.
newestWorld(TaskType::CAPTURE);
$tasks[7]['imagePath'] = 'my img';
$spaced = '/images/my img';
$fs->reset([$spaced, $dev, $dev . '/image.img']);
$fs->tree[$spaced] = 'old image';
$fs->tree[$dev] = 'new capture';
$fs->mountInfo = $mountedRoot . "27 26 8:3 / /images/my\\040img rw - ext4 /dev/other rw\n";
$before = $fs->tree;
$out = newestCheckout();
$t->check(
    "an escaped mount point is refused with the checkout error (got: $out)",
    false !== strpos($out, 'overlaps a mount point: /images/my img')
);
$t->check(
    'an escaped mount point: the old image and the upload are untouched',
    $before === $fs->tree && 0 === $fs->tries
);

// ----- a WIM capture checks out only for the WinPE runner (#3029 phase 2, U3)
//
// The FOG WinPE script uploads into dev-https/<mac> with the upload token, as
// FOS does over HTTPS, and calls Post_Stage2.php with engine=wim. The move,
// the empty-folder refusal and the new generation are the same code as for
// FOS; only the admission reads the runner.

$winpePost = ['mac' => 'aa:bb:cc:dd:ee:ff', 'engine' => 'wim', 'winpever' => '1'];
$fosPost = ['mac' => 'aa:bb:cc:dd:ee:ff'];

/**
 * One capture checkout of a staged upload, with an engine and a POST body.
 *
 * @param string $engine the image engine
 * @param array  $post   the POST body
 * @param bool   $empty  whether the staging folder holds no committed file
 *
 * @return string the answer
 */
function newestWimCheckout($engine, array $post, $empty = false)
{
    global $tasks, $fs, $dest, $httpsDev;
    newestWorld(TaskType::CAPTURE);
    $tasks[7]['imageEngine'] = $engine;
    $tasks[7]['taskUploadTokenHash'] = str_repeat('a', 64);
    $fs->reset($empty ? [$dest, $httpsDev] : [$dest, $httpsDev, $httpsDev . '/image.wim']);
    $fs->tree[$dest] = 'old image';
    $fs->tree[$httpsDev] = 'new capture';
    $fs->mountInfo = NewestFs::ROOT_MOUNT . NewestFs::STORAGE_MOUNT;
    $_POST = $post;
    $out = newestCheckout();
    $_POST = ['mac' => 'aa:bb:cc:dd:ee:ff'];
    return $out;
}

/**
 * The generation the image row was saved with, or null for no image save.
 *
 * @return int|null
 */
function newestSavedGeneration()
{
    global $seen;
    $generation = null;
    foreach (newestWrites($seen, 'images') as $row) {
        if (array_key_exists('imageGeneration', $row)) {
            $generation = (int)$row['imageGeneration'];
        }
    }
    return $generation;
}

$out = newestWimCheckout('wim', $winpePost);
$t->check(
    "WinPE: a WIM capture completes from dev-https, moves once and saves generation 1 (got: $out)",
    '##' === $out && 1 === $fs->moves
        && 'new capture' === ($fs->tree[$dest] ?? null) && !$fs->has($httpsDev)
        && $complete === (int)$tasks[7]['taskStateID']
        && 1 === newestSavedGeneration()
);
$out = newestWimCheckout('wim', $fosPost);
$t->check(
    "FOS: a WIM capture is refused; the upload, the image and the task stay (got: $out)",
    false !== strpos($out, 'This task is a WIM image; it boots WinPE, not FOS.')
        && 0 === $fs->tries && $fs->has($httpsDev) && 'old image' === ($fs->tree[$dest] ?? null)
        && $progress === (int)$tasks[7]['taskStateID'] && null === newestSavedGeneration()
);
$out = newestWimCheckout('partclone', $winpePost);
$t->check(
    "WinPE: a Partclone capture is refused; nothing moves (got: $out)",
    false !== strpos($out, 'Partclone') && 0 === $fs->tries
        && $progress === (int)$tasks[7]['taskStateID'] && null === newestSavedGeneration()
);
$out = newestWimCheckout('wim', ['engine' => 'wim', 'winpever' => '999'] + $fosPost);
$t->check(
    "WinPE with an unknown protocol: refused; nothing moves (got: $out)",
    false !== strpos($out, 'protocol') && 0 === $fs->tries
        && $progress === (int)$tasks[7]['taskStateID']
);
$out = newestWimCheckout('wim', $winpePost, true);
$t->check(
    "WinPE: an empty staging folder is refused; the old image stays (got: $out)",
    false !== strpos($out, 'No file was uploaded over HTTPS; the previous image is kept')
        && 0 === $fs->moves && 'old image' === ($fs->tree[$dest] ?? null)
        && $progress === (int)$tasks[7]['taskStateID'] && null === newestSavedGeneration()
);
// FOS is unchanged: a Partclone capture with no engine still lands.
$out = newestWimCheckout('partclone', $fosPost);
$t->check(
    "FOS: a Partclone capture still completes from dev-https (got: $out)",
    '##' === $out && 1 === $fs->moves && 1 === newestSavedGeneration()
);

$t->finish();
