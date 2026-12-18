<?php
/**
 * Schema step 518 adds tasks.taskDiskSelect (#2419).
 *
 * The Deploy option "Choose the target disk at the client" is stored on the
 * task. This runs the REAL step 518 closure against a scratch database with
 * the pre-518 `tasks` table and checks:
 *   - the column is added, defined exactly as the manifest says, directly
 *     after taskBypassBitlocker;
 *   - a task row that exists before the step gets 0, and so does a row
 *     written later without the column;
 *   - a second run is harmless and keeps a value that was set;
 *   - the manifest and FOG_SCHEMA agree with the step.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-518-task-disk-select-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 518 task disk select: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-518-task-disk-select-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema518_test_' . getmypid();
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

// The table as the release ships it, put back to its pre-518 shape: the
// manifest's create minus the new column.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$create = (string)($manifest['tables']['tasks']['create'] ?? '');
$old = str_replace(
    ' `taskDiskSelect` tinyint(1) NOT NULL DEFAULT 0,',
    '',
    $create
);
$failures = [];
if ($old === $create) {
    $failures[] = 'the manifest tasks create has no taskDiskSelect to remove';
}
$pdo->exec(portableCreate($pdo, $old));

// Required AFTER boot, as the step 516 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    518
);
$step = $steps[517] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'the Deploy option "Choose the target disk at the client"'
    )
) {
    fwrite(STDERR, "FAIL: schema 518 must be the taskDiskSelect closure at index 517\n");
    exit(1);
}

// The closure reaches the database as self::$DB. It reads one count with
// query()->fetch()->get('n') and runs the rest as statements.
class Schema518Db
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
SchemaCollector::$DB = new Schema518Db();
SchemaCollector::$DB->pdo = $pdo;

// A task row that exists before the step.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskStateID`) VALUES (1, 1)');
$pdo->exec(
    "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
    . "NO_ENGINE_SUBSTITUTION'"
);

foreach ([1, 2] as $run) {
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    if (1 === $run) {
        // Set on the first run's column: the second run must keep it.
        $pdo->exec('UPDATE `tasks` SET `taskDiskSelect` = 1 WHERE `taskID` = 1');
    }
    $col = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'tasks' "
        . "AND COLUMN_NAME = 'taskDiskSelect'"
    )->fetch(\PDO::FETCH_ASSOC);
    if (($col['COLUMN_TYPE'] ?? '') !== 'tinyint(1)' || ($col['IS_NULLABLE'] ?? '') !== 'NO'
        || (string)($col['COLUMN_DEFAULT'] ?? 'x') !== '0'
    ) {
        $failures[] = "run $run: taskDiskSelect is " . var_export($col, true);
    }
}
$kept = (string)$pdo->query('SELECT `taskDiskSelect` FROM `tasks` WHERE `taskID` = 1')->fetchColumn();
if ('1' !== $kept) {
    $failures[] = "the second run changed a set value to '$kept'";
}

// A row written without the column gets 0.
$pdo->exec('INSERT INTO `tasks` (`taskID`, `taskStateID`, `taskTypeID`) VALUES (2, 1, 1)');
$new = (string)$pdo->query('SELECT `taskDiskSelect` FROM `tasks` WHERE `taskID` = 2')->fetchColumn();
if ('0' !== $new) {
    $failures[] = "a new task row defaults to '$new', want 0";
}

// The column sits right after taskBypassBitlocker.
$after = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' "
    . "AND TABLE_NAME = 'tasks' AND ORDINAL_POSITION = ("
    . "SELECT ORDINAL_POSITION + 1 FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'tasks' "
    . "AND COLUMN_NAME = 'taskBypassBitlocker')"
)->fetchColumn();
if ('taskDiskSelect' !== $after) {
    $failures[] = "the column after taskBypassBitlocker is '$after', want 'taskDiskSelect'";
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

// The manifest and FOG_SCHEMA move with the step.
$mCol = $manifest['tables']['tasks']['columns']['taskDiskSelect'] ?? '';
if ($mCol !== 'tinyint(1) NOT NULL DEFAULT 0') {
    $failures[] = "manifest taskDiskSelect is '$mCol'";
}
$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 518) {
    $failures[] = 'FOG_SCHEMA is below 518';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 518 task disk select\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 518 adds tasks.taskDiskSelect after taskBypassBitlocker, default 0, twice\n";
FogTestHarness::verdict(0);
