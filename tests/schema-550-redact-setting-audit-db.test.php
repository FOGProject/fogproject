<?php
/**
 * Schema step 550 redacts the secret-setting rows already in auditChange
 * (#2672).
 *
 * Before the fix a save of a secret setting wrote its old and new value in
 * plain text into auditChange. This runs the REAL step 550 closure against a
 * scratch database and checks:
 *   - a sensitive setting's row, found by its label, loses both values and
 *     gets acRedacted = 1;
 *   - an empty-label row is redacted, unless its acSubjectID matches an
 *     ordinary setting in globalSettings;
 *   - an ordinary setting, an exempt setting, a non-setting subject with a
 *     field named value, a field other than value, an already redacted row,
 *     and an empty-label row for an ordinary setting are untouched;
 *   - a failed query makes the step return a message, not true;
 *   - every other column of every row is intact, and a second run changes
 *     nothing more;
 *   - an empty auditChange table and a missing one are both harmless.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-550-redact-setting-audit-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 550 redact setting audit: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-550-redact-setting-audit-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema550_test_' . getmypid();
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

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$failures = [];

// Required AFTER boot, as the step 518 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    550
);
$step = $steps[549] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'Redact the secret settings that audit rows already hold (#2672)'
    )
) {
    fwrite(STDERR, "FAIL: schema 550 must be the redaction closure at index 549\n");
    exit(1);
}
// A stub made by the collector's autoloader is eval'd, so it has no file.
if (!class_exists('FOG\Router\Route')
    || false === (new \ReflectionClass('FOG\Router\Route'))->getFileName()
) {
    fwrite(STDERR, "FAIL: the real Route class is not loaded, only a stub\n");
    exit(1);
}

// The closure reaches the database as self::$DB: query() then fetch() then
// get(), plus escape(). A query that returns rows keeps them for get().
class Schema550Db
{
    public $pdo;
    // Like PDODB: false after a good query, a message after a failed one.
    // A failed query does not throw.
    public $error = false;
    // A statement containing this text fails, as PDODB::query() would.
    public $failOn = null;
    private $rows = [];
    public function query($sql, ...$rest)
    {
        if (null !== $this->failOn && false !== strpos($sql, $this->failOn)) {
            $this->error = 'simulated failure';
            $this->rows = [];
            return $this;
        }
        $this->error = false;
        $stmt = $this->pdo->query($sql);
        $this->rows = $stmt->columnCount() > 0
            ? $stmt->fetchAll(\PDO::FETCH_ASSOC)
            : [];
        return $this;
    }
    public function fetch(...$rest)
    {
        return $this;
    }
    public function get($key = '')
    {
        return '' === $key ? $this->rows : ($this->rows[0][$key] ?? null);
    }
    public function escape($data)
    {
        return $this->pdo->quote(trim($data));
    }
}
SchemaCollector::$DB = new Schema550Db();
SchemaCollector::$DB->pdo = $pdo;

// A missing table: the step returns true and creates nothing.
try {
    $ok = $step[0]();
    if (true !== $ok) {
        $failures[] = 'no table: the step did not return true';
    }
} catch (\Throwable $e) {
    $failures[] = 'no table: the step threw: ' . $e->getMessage();
}

$pdo->exec(portableCreate($pdo, (string)$manifest['tables']['auditChange']['create']));
$pdo->exec(portableCreate($pdo, (string)$manifest['tables']['globalSettings']['create']));

// An empty table: nothing to do, no error.
try {
    if (true !== $step[0]()) {
        $failures[] = 'empty table: the step did not return true';
    }
} catch (\Throwable $e) {
    $failures[] = 'empty table: the step threw: ' . $e->getMessage();
}

foreach ([
    [1, 'FOG_NODE_API_KEY'],
    [3, 'FOG_SOME_PASSWORD'],
    [4, 'FOG_PAGE_SIZE'],
    [5, 'FOG_ENABLE_SHOW_PASSWORDS'],
    [6, 'FOG_OTHER_ORDINARY'],
] as $s) {
    $pdo->prepare(
        'INSERT INTO `globalSettings` (`settingID`, `settingKey`) VALUES (?, ?)'
    )->execute($s);
}

// id => [auditID, type, subjectID, label, field, old, new, redacted, redact?]
$rows = [
    1 => [10, 'setting', 3, 'FOG_SOME_PASSWORD', 'value', 'oldpw', 'newpw', 0, true],
    2 => [11, 'setting', 1, '', 'value', 'oldkey', 'newkey', 0, true],
    3 => [12, 'setting', 4, 'FOG_PAGE_SIZE', 'value', '10', '20', 0, false],
    4 => [13, 'host', 3, 'FOG_SOME_PASSWORD', 'value', 'a', 'b', 0, false],
    5 => [14, 'setting', 3, 'FOG_SOME_PASSWORD', 'value', null, null, 1, false],
    6 => [15, 'setting', 4, '', 'value', '5', '6', 0, false],
    // No key to tell by: redacted, since a secret must never be left.
    7 => [16, 'setting', 999, '', 'value', 'x', 'y', 0, true],
    8 => [17, 'setting', 5, 'FOG_ENABLE_SHOW_PASSWORDS', 'value', '0', '1', 0, false],
    9 => [18, 'setting', 3, 'FOG_SOME_PASSWORD', 'name', 'n1', 'n2', 0, false],
    10 => [19, 'setting', 0, "O'x_PASSWORD", 'value', 'q1', 'q2', 0, true],
    11 => [20, 'setting', 3, 'FOG_SOME_PASSWORD', 'value', 'p1', 'p2', 0, true],
    // Keys the list names, not the pattern, found by label.
    12 => [21, 'setting', 1, 'FOG_NODE_API_KEY', 'value', 'k1', 'k2', 0, true],
    13 => [22, 'setting', 2, 'FOG_STORAGENODE_MYSQLPASS', 'value', 'm1', 'm2', 0, true],
    // Empty label, id of an ordinary setting: left alone.
    14 => [23, 'setting', 6, '', 'value', 'o1', 'o2', 0, false],
    // Labels are tested as stored, byte for byte. A lowercase variant of a
    // pattern key is a secret (the pattern ignores case), and so is a
    // lowercase variant of a list key: the key column ignores case, so both
    // spellings name one setting (1.7.2). A leading space must not stop the
    // UPDATE from reaching a row the predicate called secret.
    15 => [24, 'setting', 0, 'fog_some_password', 'value', 'c1', 'c2', 0, true],
    16 => [25, 'setting', 0, 'fog_node_api_key', 'value', 'l1', 'l2', 0, true],
    17 => [26, 'setting', 0, ' FOG_X_PASSWORD', 'value', 's1', 's2', 0, true],
];
$ins = $pdo->prepare(
    'INSERT INTO `auditChange` (`acID`, `acAuditID`, `acSubjectType`, '
    . '`acSubjectID`, `acSubjectLabel`, `acField`, `acOldValue`, '
    . '`acNewValue`, `acRedacted`) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
foreach ($rows as $id => $r) {
    $ins->execute([$id, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5], $r[6], $r[7]]);
}

foreach ([1, 2] as $run) {
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    $got = $pdo->query('SELECT * FROM `auditChange` ORDER BY `acID`')
        ->fetchAll(\PDO::FETCH_ASSOC);
    if (count($got) !== count($rows)) {
        $failures[] = "run $run: " . count($got) . ' rows, want ' . count($rows);
        continue;
    }
    foreach ($got as $g) {
        $id = (int)$g['acID'];
        $r = $rows[$id];
        // Every column but the values and the flag is as seeded.
        $same = (int)$g['acAuditID'] === $r[0] && $g['acSubjectType'] === $r[1]
            && (int)$g['acSubjectID'] === $r[2] && $g['acSubjectLabel'] === $r[3]
            && $g['acField'] === $r[4];
        if (!$same) {
            $failures[] = "run $run: row $id changed a column besides the values";
        }
        if ($r[8]) {
            if ('' !== $g['acOldValue'] || '' !== $g['acNewValue']
                || '1' !== (string)$g['acRedacted']
            ) {
                $failures[] = "run $run: row $id is not redacted: "
                    . json_encode($g);
            }
        } else {
            $same = $g['acOldValue'] === $r[5] && $g['acNewValue'] === $r[6]
                && (int)$g['acRedacted'] === $r[7];
            if (!$same) {
                $failures[] = "run $run: row $id should be untouched: "
                    . json_encode($g);
            }
        }
    }
}

// A failed query must not mark the step done: the step returns a message
// (so the updater stops and the step runs again) and changes nothing.
$pdo->exec(
    "INSERT INTO `auditChange` (`acID`, `acAuditID`, `acSubjectType`, "
    . "`acSubjectID`, `acSubjectLabel`, `acField`, `acOldValue`, "
    . "`acNewValue`, `acRedacted`) VALUES "
    . "(100, 100, 'setting', 3, 'FOG_SOME_PASSWORD', 'value', 'z1', 'z2', 0), "
    . "(101, 101, 'setting', 9, '', 'value', 'e1', 'e2', 0)"
);
foreach ([
    'information_schema' => 'the table check',
    'SELECT DISTINCT' => 'the label SELECT',
    "AS BINARY) = X'" => 'the named-row UPDATE',
    'FROM `globalSettings`' => 'the settings SELECT',
    "`acSubjectLabel` = ''" => 'the unnamed-row UPDATE',
] as $needle => $what) {
    SchemaCollector::$DB->failOn = $needle;
    try {
        $res = $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "failure of $what: the step threw: " . $e->getMessage();
        continue;
    }
    if (!is_string($res) || '' === $res) {
        $failures[] = "failure of $what: the step returned "
            . var_export($res, true) . ', want a message string';
    }
}
SchemaCollector::$DB->failOn = null;
// Row 100 may be redacted by a run that failed later; row 101 (empty label)
// is reached only by the last UPDATE, which never succeeded.
$left = (int)$pdo->query(
    'SELECT COUNT(*) FROM `auditChange` WHERE `acID` = 101 '
    . 'AND `acRedacted` = 0'
)->fetchColumn();
if (1 !== $left) {
    $failures[] = 'failed runs redacted the empty-label row, want it untouched';
}
if (true !== $step[0]()) {
    $failures[] = 'rerun after the failure did not return true';
}
$left = (int)$pdo->query(
    'SELECT COUNT(*) FROM `auditChange` WHERE `acID` IN (100, 101) '
    . 'AND `acRedacted` = 1'
)->fetchColumn();
if (2 !== $left) {
    $failures[] = "rerun after the failure redacted $left of 2 rows, want 2";
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 550) {
    $failures[] = 'FOG_SCHEMA is below 550';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 550 redact setting audit\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 550 redacts secret-setting auditChange rows by label and by id, twice\n";
FogTestHarness::verdict(0);
