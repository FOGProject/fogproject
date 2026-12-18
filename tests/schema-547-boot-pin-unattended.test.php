<?php
/**
 * Schema step 547 adds bootPins.bpUnattended (#2639).
 *
 * An image Boot PIN can be issued as unattended: Deploy Image by PIN then
 * starts the deploy with no confirm screen. The flag lives in this column.
 *
 * Two parts:
 *   - static, always: the step exists, FOG_SCHEMA is not below it, it is a
 *     closure guarded by an information_schema existence check, and the
 *     manifest carries the column after bpSecret with the same definition;
 *   - live, when FOG_TEST_DSN is set: the REAL step 547 closure runs twice
 *     against a scratch database with the pre-547 bootPins table. The column
 *     is added once, right after bpSecret, as tinyint(1) NOT NULL DEFAULT 0;
 *     a PIN row that exists before the step reads 0; a second run is a
 *     no-op and keeps a value that was set.
 *
 * Usage:
 *   php tests/schema-547-boot-pin-unattended.test.php
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-547-boot-pin-unattended.test.php
 *
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/schema-step-text.php';

$root = dirname(__DIR__);
$schemaFile = $root . '/packages/web/commons/schema.php';
$failures = [];

// ---- static ---------------------------------------------------------------
$step = fogSchemaStepText((string)file_get_contents($schemaFile), 547);
$code = (string)preg_replace('/^\s*\/\/.*$/m', '', $step);
if ('' === $step) {
    $failures[] = 'step 547 does not exist';
}
$sys = (string)file_get_contents($root . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 547) {
    $failures[] = 'FOG_SCHEMA is below 547';
}
if (1 !== preg_match(
    "/information_schema`\.`COLUMNS`.*?`TABLE_NAME` = 'bootPins'.*?`COLUMN_NAME` = 'bpUnattended'"
    // fogSchemaStepText() has already joined the "..." . "..." pieces.
    . ".*?if \(\(int\)\\\$have < 1\) \{\s*self::\\\$DB->query\(\s*\"ALTER TABLE `bootPins` ADD COLUMN "
    . "`bpUnattended` tinyint\(1\) NOT NULL DEFAULT 0 AFTER `bpSecret`\"/s",
    $code
)) {
    $failures[] = 'step 547 is not the guarded ADD COLUMN bpUnattended AFTER bpSecret';
}
if (1 !== substr_count($code, 'ALTER TABLE')) {
    $failures[] = 'step 547 holds more than the one ALTER';
}
$manifest = require $root . '/packages/web/commons/schema-expected.php';
$pins = $manifest['tables']['bootPins'] ?? [];
if (($pins['columns']['bpUnattended'] ?? '') !== 'tinyint(1) NOT NULL DEFAULT 0') {
    $failures[] = 'the manifest bpUnattended is ' . var_export($pins['columns']['bpUnattended'] ?? null, true);
}
if (array_slice(array_keys($pins['columns'] ?? []), -2) !== ['bpSecret', 'bpUnattended']) {
    $failures[] = 'the manifest columns do not end bpSecret, bpUnattended';
}
if (false === strpos(
    (string)($pins['create'] ?? ''),
    '`bpSecret` text DEFAULT NULL, `bpUnattended` tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY'
)) {
    $failures[] = 'the manifest bootPins create does not hold bpUnattended after bpSecret';
}

if ($failures || !getenv('FOG_TEST_DSN')) {
    if ($failures) {
        fwrite(STDERR, "FAIL: schema 547 boot PIN unattended\n  - " . implode("\n  - ", $failures) . "\n");
        exit(1);
    }
    echo "PASS  schema 547 static checks (live run skipped: FOG_TEST_DSN not set)\n";
    exit(0);
}

// ---- live -----------------------------------------------------------------
require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-547-boot-pin-unattended');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema547_test_' . getmypid();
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

// The table as the release ships it, put back to its pre-547 shape: the
// manifest's create minus the new column.
$create = (string)($pins['create'] ?? '');
$old = str_replace(' `bpUnattended` tinyint(1) NOT NULL DEFAULT 0,', '', $create);
if ($old === $create) {
    $failures[] = 'the manifest bootPins create has no bpUnattended to remove';
}
$pdo->exec($old);

// Required AFTER boot, as the step 518 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps($schemaFile, $db, 547);
$closure = $steps[546] ?? null;
if (!is_array($closure) || 1 !== count($closure) || !($closure[0] instanceof \Closure)) {
    $pdo->exec("DROP DATABASE IF EXISTS `$db`");
    fwrite(STDERR, "FAIL: schema 547 must be one closure at index 546\n");
    exit(1);
}

// The closure reaches the database as self::$DB. It reads one count with
// query()->fetch()->get('n') and runs the rest as statements.
class Schema547Db
{
    public $pdo;
    public $alters = 0;
    private $row = [];
    public function query($sql, ...$rest)
    {
        if (0 === stripos(ltrim($sql), 'ALTER')) {
            $this->alters++;
        }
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
SchemaCollector::$DB = new Schema547Db();
SchemaCollector::$DB->pdo = $pdo;

// A PIN row that exists before the step.
$pdo->exec(
    "INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`) "
    . "VALUES (1, 'x', 'image', 21, 3)"
);

foreach ([1, 2] as $run) {
    try {
        $closure[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    if (1 === $run) {
        // Read the row the step found, then set it: the second run must
        // keep the value.
        $before = (string)$pdo->query('SELECT `bpUnattended` FROM `bootPins` WHERE `bpID` = 1')->fetchColumn();
        if ('0' !== $before) {
            $failures[] = "a PIN row from before the step reads '$before', want 0";
        }
        $pdo->exec('UPDATE `bootPins` SET `bpUnattended` = 1 WHERE `bpID` = 1');
    }
    $col = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'bootPins' "
        . "AND COLUMN_NAME = 'bpUnattended'"
    )->fetch(\PDO::FETCH_ASSOC);
    if (($col['COLUMN_TYPE'] ?? '') !== 'tinyint(1)' || ($col['IS_NULLABLE'] ?? '') !== 'NO'
        || (string)($col['COLUMN_DEFAULT'] ?? 'x') !== '0'
    ) {
        $failures[] = "run $run: bpUnattended is " . var_export($col, true);
    }
}
if (1 !== SchemaCollector::$DB->alters) {
    $failures[] = 'the step ran ' . SchemaCollector::$DB->alters . ' ALTERs over two runs, want 1';
}
$kept = (string)$pdo->query('SELECT `bpUnattended` FROM `bootPins` WHERE `bpID` = 1')->fetchColumn();
if ('1' !== $kept) {
    $failures[] = "the second run changed a set value to '$kept'";
}

// A row written without the column gets 0.
$pdo->exec(
    "INSERT INTO `bootPins` (`bpID`, `bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`) "
    . "VALUES (2, 'y', 'session', 7, 3)"
);
$new = (string)$pdo->query('SELECT `bpUnattended` FROM `bootPins` WHERE `bpID` = 2')->fetchColumn();
if ('0' !== $new) {
    $failures[] = "a new PIN row defaults to '$new', want 0";
}

// The column sits right after bpSecret.
$after = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' "
    . "AND TABLE_NAME = 'bootPins' AND ORDINAL_POSITION = ("
    . "SELECT ORDINAL_POSITION + 1 FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'bootPins' "
    . "AND COLUMN_NAME = 'bpSecret')"
)->fetchColumn();
if ('bpUnattended' !== $after) {
    $failures[] = "the column after bpSecret is '$after', want 'bpUnattended'";
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

if ($failures) {
    fwrite(STDERR, "FAIL: schema 547 boot PIN unattended\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 547 adds bootPins.bpUnattended after bpSecret, default 0, once over two runs\n";
FogTestHarness::verdict(0);
