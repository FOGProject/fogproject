<?php
/**
 * Schema step 516 adds taskLog.logStorageGroupID and logStorageNodeID and
 * backfills them.
 *
 * The Storage Group and Storage Node Overview pages chart a group's and a
 * node's imaging runs. tasks holds both ids, but a task row is deleted with
 * its host, so taskLog keeps its own copy. This runs the REAL step 516
 * closure against a scratch database with the pre-516 taskLog and checks:
 *   - both columns are added as int(11) NULL DEFAULT NULL, in order after
 *     logImageID;
 *   - an imaging state row takes the group and the node from its task;
 *   - a task with a group but node 0 gives the group only, and a task with
 *     both 0 gives neither;
 *   - a row whose task is gone stays NULL (there is no name-based pass);
 *   - a row with no image name (not an imaging run) stays NULL;
 *   - an error row stays NULL;
 *   - a row already holding an id is not overwritten;
 *   - a second run is harmless;
 *   - the manifest and FOG_SCHEMA agree with the step.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-516-tasklog-storage-ids-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 516 taskLog storage ids: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-516-tasklog-storage-ids-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema516_test_' . getmypid();
$user = getenv('FOG_TEST_USER');
$pass = getenv('FOG_TEST_PASS');
$pdo = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    false === $user ? 'root' : $user,
    false === $pass ? '' : $pass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("DROP DATABASE IF EXISTS `$db`");
$pdo->exec("CREATE DATABASE `$db`");
$pdo->exec("USE `$db`");

// The tables as the release ships them, with taskLog put back to its
// pre-516 shape: the manifest's create minus the two new columns.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$oldTaskLog = str_replace(
    [
        ' `logStorageGroupID` int(11) DEFAULT NULL,',
        ' `logStorageNodeID` int(11) DEFAULT NULL,'
    ],
    '',
    $manifest['tables']['taskLog']['create']
);
$failures = [];
if ($oldTaskLog === $manifest['tables']['taskLog']['create']) {
    $failures[] = 'the manifest taskLog create has no storage columns to remove';
}
$pdo->exec(portableCreate($pdo, $oldTaskLog));
$pdo->exec(portableCreate($pdo, $manifest['tables']['tasks']['create']));

// Required AFTER boot, as the step 450 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    516
);
$step = $steps[515] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'taskLog records the storage group and node'
    )
) {
    fwrite(STDERR, "FAIL: schema 516 must be the storage ids closure at index 515\n");
    exit(1);
}

// The closure reaches the database as self::$DB. It reads one count with
// query()->fetch()->get('n') and runs the rest as statements.
class Schema516Db
{
    public $pdo;
    private $row = [];
    public function query($sql, ...$rest)
    {
        $stmt = $this->pdo->query($sql);
        $this->row = $stmt->columnCount() > 0
            ? (array)$stmt->fetch(\PDO::FETCH_ASSOC)
            : [];
        return $this;
    }
    public function fetch(...$rest)
    {
        return $this;
    }
    public function get($key = '')
    {
        return $this->row[$key] ?? null;
    }
}
SchemaCollector::$DB = new Schema516Db();
SchemaCollector::$DB->pdo = $pdo;

// Seeds. Strict mode is off so the bare inserts need only the columns that
// matter.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskNFSGroupID`, `taskNFSMemberID`) VALUES "
    // group and node
    . "(1, 5, 6), "
    // a group, and node 0 (a task not yet checked in)
    . "(2, 5, 0), "
    // neither
    . "(3, 0, 0), "
    // group 0 but a node
    . "(4, 0, 7), "
    // the task of a row with no image name
    . "(5, 5, 6)"
);
// Tasks whose identity the guard checks against their log rows.
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskNFSGroupID`, `taskNFSMemberID`, "
    . "`taskHostID`, `taskTypeID`, `taskCreateTime`) VALUES "
    // a reused id: a newer task of another host now holds id 9
    . "(9, 5, 6, 40, 1, NOW()), "
    // a genuine run stamped hours after its own rows: a pre-#1491 beta
    // wrote taskCreateTime in UTC and createTime in FOG_TZ_INFO
    . "(10, 5, 6, 41, 1, '2020-01-01 15:00:00'), "
    // a reused id held by the same host, but another task type
    . "(11, 5, 6, 42, 2, NOW()), "
    // a hostless run (unregistered MAC): the task holds NULL, and
    // recordStates() wrote 0 on its cancel row
    . "(12, 5, 6, NULL, 1, NOW())"
);
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logImageName`) VALUES "
    . "(1, 1, 4, 'Lab'), "
    . "(2, 2, 4, 'Lab'), "
    . "(3, 3, 4, 'Lab'), "
    . "(4, 4, 4, 'Lab'), "
    // no image name: not an imaging run
    . "(5, 5, 4, ''), "
    // task row gone (deleted with its host): stays NULL
    . "(6, 6, 4, 'Lab')"
);
// An error row of task 1, named: the live writers record no group or node
// on an error row, so the backfill must not either.
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logType`, `logImageName`) "
    . "VALUES (7, 1, 5, 'error', 'Lab')"
);
// Rows checked by identity, not by clock. 9: its id was reused by a task
// of another host, so it stays NULL. 10: its task was stamped five hours
// after the row (clock skew), but host and type match, so it fills.
// 11: same host, but the task holding the id is another type: NULL.
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `createTime`, "
    . "`logImageName`, `logHostID`, `logTaskTypeID`) VALUES "
    . "(9, 9, 4, '2020-01-01 00:00:00', 'Lab', 30, 1), "
    . "(10, 10, 4, '2020-01-01 10:00:00', 'Lab', 41, 1), "
    . "(11, 11, 4, '2020-01-01 00:00:00', 'Lab', 42, 1), "
    . "(12, 12, 5, '2020-01-01 00:00:00', 'Lab', 0, 1)"
);
$pdo->exec(
    "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
    . "NO_ENGINE_SUBSTITUTION'"
);

$want = [
    // [group, node]
    1 => [5, 6],
    // 2: a group, and node 0 gives no node
    2 => [5, null],
    // 3: both 0 give neither
    3 => [null, null],
    // 4: group 0 gives no group; the node is still taken
    4 => [null, 7],
    // 5: not an imaging run; 6: its task is gone; 7: an error row
    5 => [null, null],
    6 => [null, null],
    7 => [null, null],
    // 9: its task id was reused by a task of another host
    9 => [null, null],
    // 10: host and type match; the skewed clock does not matter
    10 => [5, 6],
    // 11: same host, other task type
    11 => [null, null],
    // 12: hostless: logHostID 0 matches taskHostID NULL
    12 => [5, 6],
    // 8: written after the first run, as a 1.6 writer would, for task 1
    // (group 5, node 6): a second run must not overwrite it
    8 => [8, 9],
];
foreach ([1, 2] as $run) {
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    if (1 === $run) {
        $pdo->exec(
            "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, "
            . "`logImageName`, `logStorageGroupID`, `logStorageNodeID`) "
            . "VALUES (8, 1, 4, 'Lab', 8, 9)"
        );
    }
    foreach (['logStorageGroupID', 'logStorageNodeID'] as $column) {
        $col = $pdo->query(
            "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
            . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'taskLog' "
            . "AND COLUMN_NAME = '$column'"
        )->fetch(\PDO::FETCH_ASSOC);
        if (($col['COLUMN_TYPE'] ?? '') !== 'int(11)' || ($col['IS_NULLABLE'] ?? '') !== 'YES'
            || !in_array($col['COLUMN_DEFAULT'] ?? null, [null, 'NULL'], true) // MySQL reports NULL, MariaDB 'NULL'
        ) {
            $failures[] = "run $run: $column is " . var_export($col, true);
        }
    }
    $got = $pdo->query(
        'SELECT `id`, `logStorageGroupID` AS `g`, `logStorageNodeID` AS `n` '
        . 'FROM `taskLog` ORDER BY `id`'
    )->fetchAll(\PDO::FETCH_ASSOC);
    $byID = [];
    foreach ($got as $row) {
        $byID[(int)$row['id']] = [
            null === $row['g'] ? null : (int)$row['g'],
            null === $row['n'] ? null : (int)$row['n']
        ];
    }
    foreach ($want as $id => $pair) {
        if (1 === $run && 8 === $id) {
            continue;
        }
        if (($byID[$id] ?? 'missing') !== $pair) {
            $failures[] = "run $run: taskLog row $id: want "
                . json_encode($pair) . ', got ' . json_encode($byID[$id] ?? 'missing');
        }
    }
}
// The columns sit after logImageID, group first.
foreach (
    [
        'logImageID' => 'logStorageGroupID',
        'logStorageGroupID' => 'logStorageNodeID'
    ] as $before => $expect
) {
    $after = $pdo->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' "
        . "AND TABLE_NAME = 'taskLog' AND ORDINAL_POSITION = ("
        . "SELECT ORDINAL_POSITION + 1 FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'taskLog' "
        . "AND COLUMN_NAME = '$before')"
    )->fetchColumn();
    if ($expect !== $after) {
        $failures[] = "the column after $before is '$after', want '$expect'";
    }
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

// The manifest and FOG_SCHEMA move with the step.
foreach (['logStorageGroupID', 'logStorageNodeID'] as $column) {
    $mCol = $manifest['tables']['taskLog']['columns'][$column] ?? '';
    if ($mCol !== 'int(11) DEFAULT NULL') {
        $failures[] = "manifest $column is '$mCol'";
    }
}
$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 516) {
    $failures[] = 'FOG_SCHEMA is below 516';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 516 taskLog storage ids\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 516 adds taskLog.logStorageGroupID and logStorageNodeID and backfills them from the task, twice\n";
FogTestHarness::verdict(0);
