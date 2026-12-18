<?php
/**
 * Schema step 511 merges the snapin replicator's settings into the sync
 * replicator's (#2336).
 *
 * FOGSnapinReplicator is gone: FOGSyncReplicator runs the snapins as its
 * second pass, under one switch and one schedule. This runs the REAL step 511
 * closure against a scratch database and checks, for each of the four old
 * switch combinations, that the install keeps doing what it did:
 *
 *   sync on,  snapin on : service on,  sync items on,  snapins on
 *   sync on,  snapin off: service on,  sync items on,  snapins off
 *   sync off, snapin on : service on,  sync items off, snapins on
 *   sync off, snapin off: service off, sync items on,  snapins on
 *
 * No item flag (snapins.sReplicate, syncPaths.spToReplicate) changes in any
 * case: clearing them loses each item's own choice, and nothing restores it.
 * The kind switches (SYNCREPLICATORSYNCPATHSENABLED and
 * SYNCREPLICATORSNAPINSENABLED) carry the old per-service choice instead.
 *
 * plus: the sleep time is the smaller of the two old values, a missing,
 * empty, zero, negative or non-numeric sleep value counts as 600, a missing
 * switch row counts as off, the four SNAPINREP* rows are deleted, other
 * settings are left alone, and a second run changes nothing.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-511-one-sync-service-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 511 one sync service: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-511-one-sync-service-db');
FogTestHarness::fakeDb();

$db = 'reh_ci_onesync_' . getmypid();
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
// The seed rows set only the columns the step reads.
$pdo->exec("SET SESSION sql_mode = ''");

$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
foreach (['globalSettings', 'snapins', 'syncPaths'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}

// Required AFTER boot, as the step 509 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    512
);
$step = $steps[510] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'One sync service carries the snapins too (#2336)'
    )
) {
    fwrite(STDERR, "FAIL: schema 511 must be the one-sync-service closure at index 510\n");
    exit(1);
}

// The closure reaches the database as self::$DB: query()->fetch()->get().
class Schema511Db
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
SchemaCollector::$DB = new Schema511Db();
SchemaCollector::$DB->pdo = $pdo;

$failures = [];

/**
 * Seeds the settings and the per-item flags, runs the step, returns the state.
 *
 * @param array $settings key => value; a key left out has no row.
 *
 * @return array
 */
$scenario = function (array $settings) use ($pdo, $step, &$failures) {
    $pdo->exec('DELETE FROM `globalSettings`');
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `syncPaths`');
    $all = [
        'SNAPINREPLICATORLOGFILENAME' => 'fogsnapinrep.log',
        'SNAPINREPLICATORDEVICEOUTPUT' => '/dev/tty5',
        'SYNCREPLICATORLOGFILENAME' => 'fogsyncreplicator.log',
        'IMAGEREPSLEEPTIME' => '77',
    ] + $settings;
    $ins = $pdo->prepare(
        'INSERT INTO `globalSettings` '
        . '(`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) '
        . "VALUES (?, '', ?, '')"
    );
    foreach ($all as $k => $v) {
        $ins->execute([$k, $v]);
    }
    $pdo->exec(
        "INSERT INTO `snapins` (`sName`, `sReplicate`) VALUES ('a', '1'), ('b', '1')"
    );
    $pdo->exec(
        "INSERT INTO `syncPaths` (`spName`, `spPath`, `spToReplicate`) "
        . "VALUES ('x', 'x', 1), ('y', 'y', 1)"
    );
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = 'the step threw: ' . $e->getMessage();
    }
    return snapshot($pdo);
};

/**
 * The settings table and the flag counts, as one comparable array.
 *
 * @param \PDO $pdo The connection.
 *
 * @return array
 */
function snapshot($pdo)
{
    return [
        'settings' => $pdo->query(
            'SELECT `settingKey`, `settingValue` FROM `globalSettings` '
            . 'ORDER BY `settingKey`'
        )->fetchAll(\PDO::FETCH_KEY_PAIR),
        'snapinsOn' => (int)$pdo->query(
            "SELECT COUNT(*) FROM `snapins` WHERE `sReplicate` = '1'"
        )->fetchColumn(),
        'syncOn' => (int)$pdo->query(
            'SELECT COUNT(*) FROM `syncPaths` WHERE `spToReplicate` = 1'
        )->fetchColumn(),
    ];
}

$expect = function ($label, $got, $want) use (&$failures) {
    if ($got !== $want) {
        $failures[] = "$label: want " . var_export($want, true)
            . ', got ' . var_export($got, true);
    }
};

$gone = [
    'SNAPINREPLICATORGLOBALENABLED', 'SNAPINREPSLEEPTIME',
    'SNAPINREPLICATORLOGFILENAME', 'SNAPINREPLICATORDEVICEOUTPUT',
];
$combos = [
    // sync, snapin => service, snapins still on, sync paths still on,
    // sync items kind, snapins kind
    'on/on' => ['1', '1', '1', 2, 2, '1', '1'],
    'on/off' => ['1', '0', '1', 2, 2, '1', '0'],
    'off/on' => ['0', '1', '1', 2, 2, '0', '1'],
    'off/off' => ['0', '0', '0', 2, 2, '1', '1'],
];
foreach ($combos as $name => $c) {
    $got = $scenario([
        'SYNCREPLICATORGLOBALENABLED' => $c[0],
        'SNAPINREPLICATORGLOBALENABLED' => $c[1],
        'SYNCREPSLEEPTIME' => '600',
        'SNAPINREPSLEEPTIME' => '600',
    ]);
    $expect("$name switch", $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, $c[2]);
    $expect("$name snapins still replicating", $got['snapinsOn'], $c[3]);
    $expect("$name sync paths still replicating", $got['syncOn'], $c[4]);
    $expect("$name sync items kind switch", $got['settings']['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, $c[5]);
    $expect("$name snapins kind switch", $got['settings']['SYNCREPLICATORSNAPINSENABLED'] ?? null, $c[6]);
    foreach ($gone as $k) {
        $expect("$name $k deleted", array_key_exists($k, $got['settings']), false);
    }
    $expect("$name unrelated rows kept", $got['settings']['IMAGEREPSLEEPTIME'] ?? null, '77');
    $expect("$name sync log kept", $got['settings']['SYNCREPLICATORLOGFILENAME'] ?? null, 'fogsyncreplicator.log');
    // The rows existed (seeded with an empty description), so the UPDATE
    // path must write the new text: the settings now cover snapins too.
    $desc = $pdo->query(
        "SELECT `settingKey`, `settingDesc` FROM `globalSettings` WHERE `settingKey` "
        . "IN ('SYNCREPLICATORGLOBALENABLED','SYNCREPSLEEPTIME')"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ($desc as $k => $d) {
        $expect("$name $k description names snapins", false !== stripos($d, 'snapin'), true);
    }
    // The kind rows are inserted with a category and a whole-sentence text.
    $kinds = $pdo->query(
        "SELECT `settingKey`, `settingCategory` FROM `globalSettings` WHERE `settingKey` "
        . "IN ('SYNCREPLICATORSYNCPATHSENABLED','SYNCREPLICATORSNAPINSENABLED')"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    $expect("$name kind rows category", array_values($kinds), ['FOG Linux Service Enabled', 'FOG Linux Service Enabled']);
    // A second run reads the merged switch and changes nothing.
    $step[0]();
    $expect("$name second run", snapshot($pdo), $got);
}

// Kind rows that already exist take the UPDATE path and get the new value.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SNAPINREPLICATORGLOBALENABLED' => '0',
    'SYNCREPSLEEPTIME' => '600',
    'SNAPINREPSLEEPTIME' => '600',
    'SYNCREPLICATORSYNCPATHSENABLED' => '0',
    'SYNCREPLICATORSNAPINSENABLED' => '1',
]);
$expect('existing sync items kind row is updated', $got['settings']['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, '1');
$expect('existing snapins kind row is updated', $got['settings']['SYNCREPLICATORSNAPINSENABLED'] ?? null, '0');
// A fresh install has both switches on: both kinds stay on.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SNAPINREPLICATORGLOBALENABLED' => '1',
]);
$expect('fresh install: sync items on', $got['settings']['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, '1');
$expect('fresh install: snapins on', $got['settings']['SYNCREPLICATORSNAPINSENABLED'] ?? null, '1');

// Sleep time: the smaller wins, from either side.
$sleeps = [
    ['600', '300', '300'],
    ['120', '900', '120'],
    // The daemon runs an empty, zero, negative or non-numeric value at 600,
    // so that is the side's value, and the smaller of the two wins.
    ['600', '', '600'],
    ['', '300', '300'],
    ['0', '300', '300'],
    ['-5', '300', '300'],
    ['abc', '300', '300'],
    ['900', '', '600'],
    ['900', '0', '600'],
    ['900', '-5', '600'],
    ['900', 'abc', '600'],
    ['', '900', '600'],
    ['', '', '600'],
];
foreach ($sleeps as $s) {
    $got = $scenario([
        'SYNCREPLICATORGLOBALENABLED' => '1',
        'SNAPINREPLICATORGLOBALENABLED' => '1',
        'SYNCREPSLEEPTIME' => $s[0],
        'SNAPINREPSLEEPTIME' => $s[1],
    ]);
    $expect(
        "sleep sync=$s[0] snapin=$s[1]",
        $got['settings']['SYNCREPSLEEPTIME'] ?? null,
        $s[2]
    );
}
// A missing snapin sleep row runs at 600, as the daemon does.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SYNCREPSLEEPTIME' => '900',
]);
$expect('missing snapin sleep row is 600', $got['settings']['SYNCREPSLEEPTIME'] ?? null, '600');
// A missing sync sleep row is inserted with the merged value.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SNAPINREPSLEEPTIME' => '300',
]);
$expect('missing sync sleep row is inserted', $got['settings']['SYNCREPSLEEPTIME'] ?? null, '300');
// The daemon reads a missing switch row as null, which is 0: OFF. A missing
// snapin switch next to a sync switch that is off keeps everything off.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '0',
]);
$expect('missing snapin switch row is off: switch stays off', $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, '0');
$expect('missing snapin switch row is off: sync paths untouched', $got['syncOn'], 2);
$expect('missing snapin switch row is off: snapins untouched', $got['snapinsOn'], 2);
$expect('missing snapin switch row is off: kinds stay on', [
    $got['settings']['SYNCREPLICATORSYNCPATHSENABLED'] ?? null,
    $got['settings']['SYNCREPLICATORSNAPINSENABLED'] ?? null,
], ['1', '1']);
// A missing snapin switch next to a sync switch that is on: the snapins kind
// goes off, and no snapin flag changes.
$got = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
]);
$expect('missing snapin switch row is off, sync on: switch on', $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, '1');
$expect('missing snapin switch row is off, sync on: snapins flags untouched', $got['snapinsOn'], 2);
$expect('missing snapin switch row is off, sync on: snapins kind off', $got['settings']['SYNCREPLICATORSNAPINSENABLED'] ?? null, '0');
// A missing sync switch row is off. With the snapin switch on, the merged
// value is on, so the row is INSERTed (an UPDATE writes nothing) and the
// sync items kind goes off.
$got = $scenario([
    'SNAPINREPLICATORGLOBALENABLED' => '1',
]);
$expect('missing sync switch row is inserted as on', $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, '1');
$expect('missing sync switch row: sync path flags untouched', $got['syncOn'], 2);
$expect('missing sync switch row: sync items kind off', $got['settings']['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, '0');
$expect('missing sync switch row: snapins untouched', $got['snapinsOn'], 2);
$count = (int)$pdo->query(
    "SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'SYNCREPLICATORGLOBALENABLED'"
)->fetchColumn();
$expect('missing sync switch row: exactly one row', $count, 1);
// A second run does not change the merged result.
$before = snapshot($pdo);
$step[0]();
$expect('missing sync switch row: second run', snapshot($pdo), $before);

// Step 512 adds the two kind rows for servers that ran the first version of
// step 511 (no rows). It is a list of SQL statements.
$step512 = $steps[511] ?? null;
if (!is_array($step512) || 2 !== count($step512) || !is_string($step512[0])) {
    $failures[] = 'schema 512 must be the two kind-row INSERT statements at index 511';
    $step512 = [];
}
$run512 = function () use ($pdo, $step512) {
    foreach ($step512 as $sql) {
        $pdo->exec($sql);
    }
};
$kindRows = function () use ($pdo) {
    return $pdo->query(
        "SELECT `settingKey`, CONCAT(`settingValue`, '|', `settingCategory`) "
        . 'FROM `globalSettings` WHERE `settingKey` IN '
        . "('SYNCREPLICATORSYNCPATHSENABLED','SYNCREPLICATORSNAPINSENABLED') "
        . 'ORDER BY `settingKey`'
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
// Missing rows are inserted as 1 with the category.
$pdo->exec('DELETE FROM `globalSettings`');
$run512();
$expect('512 inserts missing kind rows as 1 with the category', $kindRows(), [
    'SYNCREPLICATORSNAPINSENABLED' => '1|FOG Linux Service Enabled',
    'SYNCREPLICATORSYNCPATHSENABLED' => '1|FOG Linux Service Enabled',
]);
// An existing row is never changed, and a re-run is a no-op.
$pdo->exec(
    "UPDATE `globalSettings` SET `settingValue` = '0' "
    . "WHERE `settingKey` = 'SYNCREPLICATORSNAPINSENABLED'"
);
$before = snapshot($pdo);
$run512();
$expect('512 leaves an existing 0 row at 0', $kindRows()['SYNCREPLICATORSNAPINSENABLED'] ?? null, '0|FOG Linux Service Enabled');
$expect('512 re-run is a no-op', snapshot($pdo), $before);

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 512) {
    $failures[] = 'FOG_SCHEMA is below 512';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 511 one sync service\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 511 merges the snapin replicator settings into the sync replicator's, all four switch combinations\n";
FogTestHarness::verdict(0);
