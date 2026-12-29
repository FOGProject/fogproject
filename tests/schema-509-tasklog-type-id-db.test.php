<?php
/**
 * Schema step 509 adds taskLog.logTaskTypeID and backfills it (#2371).
 *
 * The dashboard splits imaging runs by job kind, and the type name cannot
 * decide that (a site can rename a type; the task row is deleted with its
 * host). This runs the REAL step 509 closure against a scratch database with
 * the pre-509 taskLog and checks:
 *   - the column is added as int(11) NULL DEFAULT NULL;
 *   - a row whose task still exists takes the task's type id;
 *   - a row whose task is gone takes the id of the one type with its name;
 *   - a name no type has, and an empty name, stay NULL (an unknown type
 *     is never guessed);
 *   - a row already holding an id is not overwritten;
 *   - a second run is harmless;
 *   - the manifest and FOG_SCHEMA agree with the step.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-509-tasklog-type-id-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 509 taskLog type id: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-509-tasklog-type-id-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema509_test_' . getmypid();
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
// pre-509 shape: the manifest's create minus the new column.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$oldTaskLog = str_replace(
    ' `logTaskTypeID` int(11) DEFAULT NULL,',
    '',
    $manifest['tables']['taskLog']['create']
);
$failures = [];
if ($oldTaskLog === $manifest['tables']['taskLog']['create']) {
    $failures[] = 'the manifest taskLog create has no logTaskTypeID to remove';
}
$pdo->exec(portableCreate($pdo, $oldTaskLog));
foreach (['tasks', 'taskTypes'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}

// Required AFTER boot, as the step 450 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    509
);
$step = $steps[508] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'taskLog records the task type by id (#2371)'
    )
) {
    fwrite(STDERR, "FAIL: schema 509 must be the logTaskTypeID closure at index 508\n");
    exit(1);
}

// The closure reaches the database as self::$DB. It reads one count with
// query()->fetch()->get('n') and runs the rest as statements.
class Schema509Db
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
SchemaCollector::$DB = new Schema509Db();
SchemaCollector::$DB->pdo = $pdo;

// Seeds. Types: 1 renamed 'Image It', 2 'Capture'. Tasks 1 and 2 still
// exist; 3 to 7 are gone.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec(
    "INSERT INTO `taskTypes` (`ttID`, `ttName`) VALUES "
    . "(1, 'Image It'), (2, 'Capture')"
);
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskTypeID`) VALUES (1, 8), (2, 2)"
);
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `logTaskTypeName`) VALUES "
    // task exists: its id wins, whatever the row's name says
    . "(1, 1, 'Deploy'), (2, 2, ''), "
    // task gone, name unique: resolved by name
    . "(3, 3, 'Capture'), "
    // task gone, name renamed since: unknown
    . "(4, 4, 'Deploy'), "
    // task gone, a name no type has ever had: unknown
    . "(5, 5, 'Nope'), "
    // task gone, no name at all (written before step 373)
    . "(6, 6, '')"
);
$pdo->exec(
    "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
    . "NO_ENGINE_SUBSTITUTION'"
);

$want = [1 => 8, 2 => 2, 3 => 2, 4 => null, 5 => null, 6 => null, 7 => 16];
foreach ([1, 2] as $run) {
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    if (1 === $run) {
        // Written after the first run, as a 1.6 writer would: a second run
        // must not overwrite it, though its task is gone and its name says
        // Capture.
        $pdo->exec(
            "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, "
            . "`logTaskTypeName`, `logTaskTypeID`) VALUES (7, 7, 4, 'Capture', 16)"
        );
    }
    $col = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'taskLog' "
        . "AND COLUMN_NAME = 'logTaskTypeID'"
    )->fetch(\PDO::FETCH_ASSOC);
    if (($col['COLUMN_TYPE'] ?? '') !== 'int(11)' || ($col['IS_NULLABLE'] ?? '') !== 'YES'
        || !in_array($col['COLUMN_DEFAULT'] ?? null, [null, 'NULL'], true) // MySQL reports NULL, MariaDB 'NULL'
    ) {
        $failures[] = "run $run: column is " . var_export($col, true);
    }
    $got = $pdo->query('SELECT `id`, `logTaskTypeID` FROM `taskLog` ORDER BY `id`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ($want as $id => $type) {
        if (1 === $run && 7 === $id) {
            continue;
        }
        $have = isset($got[$id]) ? (int)$got[$id] : null;
        if ($have !== $type) {
            $failures[] = "run $run: taskLog row $id: want "
                . var_export($type, true) . ', got ' . var_export($have, true);
        }
    }
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

// The manifest and FOG_SCHEMA move with the step.
$mCol = $manifest['tables']['taskLog']['columns']['logTaskTypeID'] ?? '';
if ($mCol !== 'int(11) DEFAULT NULL') {
    $failures[] = "manifest logTaskTypeID is '$mCol'";
}
$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 509) {
    $failures[] = 'FOG_SCHEMA is below 509';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 509 taskLog type id\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 509 adds taskLog.logTaskTypeID and backfills it by task id, then by recorded name, twice\n";
FogTestHarness::verdict(0);
