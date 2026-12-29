<?php
/**
 * Schema step 515 merges the image replicator's settings into the sync
 * replicator's (#2336).
 *
 * FOGImageReplicator is gone: FOGSyncReplicator runs the images as its third
 * pass, under one switch and one schedule. This runs the REAL step 515
 * closure against a scratch database and checks that each install keeps doing
 * what it did. S is the old sync switch, I the old image switch. Each reads
 * the way the daemon reads it ((int) of the value, 1 or more is on, a missing
 * row is off). sp and sn are the sync item and snapin kind rows, which the
 * daemon reads the other way (a missing row is on).
 *
 *   S on,  I on : service on,  sync items sp, snapins sn, images on
 *   S on,  I off: service on,  sync items sp, snapins sn, images off
 *   S off, I on : service on,  sync items off, snapins off, images on
 *   S off, I off: service off, sync kinds unchanged,        images on
 *
 * "S off, I on" is the one that matters: the old sync service copied
 * nothing, so both sync kinds are written 0. Without that the kinds, on by
 * default, would start copying sync items and snapins.
 *
 * The full table is S x I x sp x sn, each one of on, off or missing. Plus:
 * the sleep time is the smaller of the two old values (a missing, empty,
 * zero, negative or non-numeric value counts as 600), the four IMAGEREP*
 * rows are deleted and other settings are left alone, no item flag
 * (images.imageReplicate, snapins.sReplicate, syncPaths.spToReplicate)
 * changes in any case, the images kind row exists afterward, and a second
 * run changes nothing.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-515-images-into-sync-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 515 images into sync: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-515-images-into-sync-db');
FogTestHarness::fakeDb();

$db = 'reh_ci_imgsync_' . getmypid();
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
foreach (['globalSettings', 'images', 'snapins', 'syncPaths'] as $table) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}

// Required AFTER boot, as the step 511 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    515
);
$step = $steps[514] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'One sync service carries the images too (#2336)'
    )
) {
    fwrite(STDERR, "FAIL: schema 515 must be the one-sync-service closure alone at index 514\n");
    exit(1);
}

// The closure reaches the database as self::$DB: query()->fetch()->get().
class Schema515Db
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
SchemaCollector::$DB = new Schema515Db();
SchemaCollector::$DB->pdo = $pdo;

$failures = [];

/**
 * Runs the whole step, as the updater does: the step is one closure.
 */
$runStep = function () use ($step) {
    $step[0]();
};

/**
 * The settings table and every item flag, as one comparable array.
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
        'images' => $pdo->query('SELECT * FROM `images` ORDER BY `imageID`')
            ->fetchAll(\PDO::FETCH_ASSOC),
        'snapins' => $pdo->query('SELECT * FROM `snapins` ORDER BY `sID`')
            ->fetchAll(\PDO::FETCH_ASSOC),
        'syncPaths' => $pdo->query('SELECT * FROM `syncPaths` ORDER BY `spID`')
            ->fetchAll(\PDO::FETCH_ASSOC),
    ];
}

/**
 * Seeds the settings and the per-item flags, runs the step, returns the state.
 *
 * @param array $settings key => value; a key left out (or null) has no row.
 *
 * @return array [state before, state after]
 */
$scenario = function (array $settings) use ($pdo, $runStep, &$failures) {
    $pdo->exec('DELETE FROM `globalSettings`');
    $pdo->exec('DELETE FROM `images`');
    $pdo->exec('DELETE FROM `snapins`');
    $pdo->exec('DELETE FROM `syncPaths`');
    // The caller's values win, so a caller can drop a default row with null.
    $all = $settings + [
        'IMAGEREPLICATORLOGFILENAME' => 'fogreplicator.log',
        'IMAGEREPLICATORDEVICEOUTPUT' => '/dev/tty1',
        'SYNCREPLICATORLOGFILENAME' => 'fogsyncreplicator.log',
        'FOG_UNRELATED_SETTING' => '77',
    ];
    $ins = $pdo->prepare(
        'INSERT INTO `globalSettings` '
        . '(`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) '
        . "VALUES (?, '', ?, '')"
    );
    foreach ($all as $k => $v) {
        if (null !== $v) {
            $ins->execute([$k, $v]);
        }
    }
    // A mix of on and off, so a step that clears or sets a flag shows.
    $pdo->exec(
        "INSERT INTO `images` (`imageName`, `imageReplicate`) "
        . "VALUES ('i1', '1'), ('i2', '0'), ('i3', '1')"
    );
    $pdo->exec(
        "INSERT INTO `snapins` (`sName`, `sReplicate`) VALUES ('a', '1'), ('b', '0')"
    );
    $pdo->exec(
        "INSERT INTO `syncPaths` (`spName`, `spPath`, `spToReplicate`) "
        . "VALUES ('x', 'x', 1), ('y', 'y', 0)"
    );
    $before = snapshot($pdo);
    try {
        $runStep();
    } catch (\Throwable $e) {
        $failures[] = 'the step threw: ' . $e->getMessage();
    }
    return [$before, snapshot($pdo)];
};

$expect = function ($label, $got, $want) use (&$failures) {
    if ($got !== $want) {
        $failures[] = "$label: want " . var_export($want, true)
            . ', got ' . var_export($got, true);
    }
};

$gone = [
    'IMAGEREPLICATORGLOBALENABLED', 'IMAGEREPSLEEPTIME',
    'IMAGEREPLICATORLOGFILENAME', 'IMAGEREPLICATORDEVICEOUTPUT',
];

// The four named combinations, written out by hand with both kinds on:
// S, I, then the expected service, sync items, snapins, images.
$named = [
    'S on / I on' => ['1', '1', '1', '1', '1', '1'],
    'S on / I off' => ['1', '0', '1', '1', '1', '0'],
    'S off / I on' => ['0', '1', '1', '0', '0', '1'],
    'S off / I off' => ['0', '0', '0', '1', '1', '1'],
];
foreach ($named as $name => $c) {
    list($before, $got) = $scenario([
        'SYNCREPLICATORGLOBALENABLED' => $c[0],
        'IMAGEREPLICATORGLOBALENABLED' => $c[1],
        'SYNCREPLICATORSYNCPATHSENABLED' => '1',
        'SYNCREPLICATORSNAPINSENABLED' => '1',
        'SYNCREPSLEEPTIME' => '600',
        'IMAGEREPSLEEPTIME' => '600',
    ]);
    $s = $got['settings'];
    $expect("$name service switch", $s['SYNCREPLICATORGLOBALENABLED'] ?? null, $c[2]);
    $expect("$name sync items kind", $s['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, $c[3]);
    $expect("$name snapins kind", $s['SYNCREPLICATORSNAPINSENABLED'] ?? null, $c[4]);
    $expect("$name images kind", $s['SYNCREPLICATORIMAGESENABLED'] ?? null, $c[5]);
}

// The full truth table, S x I x sp x sn. A model of the rule, written from
// the table above and not from the step: with the service on, a sync kind is
// on only when S is on and its own row is on (a missing row is on); with the
// service off, a sync kind row is left as it was (a missing row stays
// missing); the images kind is I when the service is on and 1 when it is off.
$levels = ['1', '0', null];
$on = function ($v) {
    return null !== $v && (int)$v >= 1;
};
$kindOn = function ($v) {
    return null === $v || (int)$v >= 1;
};
$rows = 0;
foreach ($levels as $S) {
    foreach ($levels as $I) {
        foreach ($levels as $sp) {
            foreach ($levels as $sn) {
                $rows++;
                $label = sprintf(
                    'S=%s I=%s sp=%s sn=%s',
                    var_export($S, true),
                    var_export($I, true),
                    var_export($sp, true),
                    var_export($sn, true)
                );
                $service = $on($S) || $on($I);
                if ($service) {
                    $wantSp = $on($S) && $kindOn($sp) ? '1' : '0';
                    $wantSn = $on($S) && $kindOn($sn) ? '1' : '0';
                    $wantImg = $on($I) ? '1' : '0';
                } else {
                    $wantSp = $sp;
                    $wantSn = $sn;
                    $wantImg = '1';
                }
                list($before, $got) = $scenario([
                    'SYNCREPLICATORGLOBALENABLED' => $S,
                    'IMAGEREPLICATORGLOBALENABLED' => $I,
                    'SYNCREPLICATORSYNCPATHSENABLED' => $sp,
                    'SYNCREPLICATORSNAPINSENABLED' => $sn,
                    'SYNCREPSLEEPTIME' => '600',
                    'IMAGEREPSLEEPTIME' => '600',
                ]);
                $s = $got['settings'];
                $expect("$label service", $s['SYNCREPLICATORGLOBALENABLED'] ?? null, $service ? '1' : '0');
                $expect("$label sync items kind", $s['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, $wantSp);
                $expect("$label snapins kind", $s['SYNCREPLICATORSNAPINSENABLED'] ?? null, $wantSn);
                $expect("$label images kind", $s['SYNCREPLICATORIMAGESENABLED'] ?? null, $wantImg);
                foreach ($gone as $k) {
                    $expect("$label $k deleted", array_key_exists($k, $s), false);
                }
                $expect("$label unrelated row kept", $s['FOG_UNRELATED_SETTING'] ?? null, '77');
                $expect("$label sync log kept", $s['SYNCREPLICATORLOGFILENAME'] ?? null, 'fogsyncreplicator.log');
                // No item flag changes, byte for byte, in any case.
                foreach (['images', 'snapins', 'syncPaths'] as $t) {
                    $expect("$label $t flags byte-identical", $got[$t], $before[$t]);
                }
                // A second run (the closure finds the images kind row and
                // returns early) leaves everything as it was.
                $runStep();
                $expect("$label second run", snapshot($pdo), $got);
            }
        }
    }
}
$expect('the truth table has every combination', $rows, 81);

// A value of 2 is on, as the daemon reads it ((int) >= 1); text is off.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '2',
    'IMAGEREPLICATORGLOBALENABLED' => 'abc',
    'SYNCREPLICATORSYNCPATHSENABLED' => '2',
    'SYNCREPLICATORSNAPINSENABLED' => 'abc',
]);
$s = $got['settings'];
$expect('2 is on, text is off: service', $s['SYNCREPLICATORGLOBALENABLED'] ?? null, '1');
$expect('2 is on, text is off: sync items', $s['SYNCREPLICATORSYNCPATHSENABLED'] ?? null, '1');
$expect('2 is on, text is off: snapins', $s['SYNCREPLICATORSNAPINSENABLED'] ?? null, '0');
$expect('2 is on, text is off: images', $s['SYNCREPLICATORIMAGESENABLED'] ?? null, '0');

// Rows are written with the category and descriptions that name images.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'IMAGEREPLICATORGLOBALENABLED' => '1',
]);
$meta = $pdo->query(
    'SELECT `settingKey`, `settingDesc` FROM `globalSettings` '
    . "WHERE `settingKey` IN ('SYNCREPLICATORIMAGESENABLED','SYNCREPLICATORGLOBALENABLED',"
    . "'SYNCREPSLEEPTIME')"
)->fetchAll(\PDO::FETCH_ASSOC);
$expect('three rows carry the new descriptions', count($meta), 3);
foreach ($meta as $m) {
    $expect($m['settingKey'] . ' description names images', false !== stripos($m['settingDesc'], 'image'), true);
}
// The seeded rows had an empty category and the UPDATE path keeps it; the
// row the step inserts carries one.
$expect(
    'images kind row is inserted with its category and a whole-sentence text',
    $pdo->query(
        "SELECT CONCAT(`settingCategory`, '|', `settingDesc`) FROM `globalSettings` "
        . "WHERE `settingKey` = 'SYNCREPLICATORIMAGESENABLED'"
    )->fetchColumn(),
    'FOG Linux Service Enabled|This setting defines if the sync replicator copies the images (Default is enabled)'
);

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
foreach ($sleeps as $sl) {
    list($before, $got) = $scenario([
        'SYNCREPLICATORGLOBALENABLED' => '1',
        'IMAGEREPLICATORGLOBALENABLED' => '1',
        'SYNCREPSLEEPTIME' => $sl[0],
        'IMAGEREPSLEEPTIME' => $sl[1],
    ]);
    $expect(
        "sleep sync=$sl[0] image=$sl[1]",
        $got['settings']['SYNCREPSLEEPTIME'] ?? null,
        $sl[2]
    );
}
// A missing image sleep row runs at 600, as the daemon does.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SYNCREPSLEEPTIME' => '900',
]);
$expect('missing image sleep row is 600', $got['settings']['SYNCREPSLEEPTIME'] ?? null, '600');
// A missing sync sleep row is inserted with the merged value.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'IMAGEREPSLEEPTIME' => '300',
]);
$expect('missing sync sleep row is inserted', $got['settings']['SYNCREPSLEEPTIME'] ?? null, '300');
$count = (int)$pdo->query(
    "SELECT COUNT(*) FROM `globalSettings` WHERE `settingKey` = 'SYNCREPSLEEPTIME'"
)->fetchColumn();
$expect('missing sync sleep row: exactly one row', $count, 1);

// An admin deleted all four IMAGEREP* rows by hand. The old daemon read the
// missing image switch as off and copied no image, so a sync service that
// was on keeps the images off. The step still runs: the guard is the images
// kind row, not the four old rows.
$noImageRows = [
    'IMAGEREPLICATORLOGFILENAME' => null,
    'IMAGEREPLICATORDEVICEOUTPUT' => null,
];
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'SYNCREPLICATORSYNCPATHSENABLED' => '1',
    'SYNCREPLICATORSNAPINSENABLED' => '1',
    'SYNCREPSLEEPTIME' => '900',
] + $noImageRows);
$expect('no IMAGEREP* rows, sync on: images kind off', $got['settings']['SYNCREPLICATORIMAGESENABLED'] ?? null, '0');
$expect('no IMAGEREP* rows, sync on: service on', $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, '1');
// The missing image sleep row counts as 600, so the smaller value is 600.
$expect('no IMAGEREP* rows, sync on: sleep is the min rule', $got['settings']['SYNCREPSLEEPTIME'] ?? null, '600');
// The same with the sync service off: the service stays off, images kind on.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '0',
] + $noImageRows);
$expect('no IMAGEREP* rows, sync off: images kind on', $got['settings']['SYNCREPLICATORIMAGESENABLED'] ?? null, '1');
$expect('no IMAGEREP* rows, sync off: service off', $got['settings']['SYNCREPLICATORGLOBALENABLED'] ?? null, '0');

// A server that already ran the step has the images kind row. A re-run
// changes nothing, even with the row at 0.
$pdo->exec('DELETE FROM `globalSettings`');
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) "
    . "VALUES ('SYNCREPLICATORGLOBALENABLED','','1',''),"
    . "('SYNCREPLICATORIMAGESENABLED','','0','')"
);
$before = snapshot($pdo);
$runStep();
$expect('re-run keeps an existing images kind row at 0', snapshot($pdo), $before);

// A run that died after the guard row but before the DELETE: the re-run
// removes the four old rows and changes no other value.
$pdo->exec(
    "INSERT INTO `globalSettings` (`settingKey`,`settingDesc`,`settingValue`,`settingCategory`) "
    . "VALUES ('IMAGEREPLICATORGLOBALENABLED','','1',''),"
    . "('IMAGEREPSLEEPTIME','','300',''),"
    . "('IMAGEREPLICATORLOGFILENAME','','fogreplicator.log',''),"
    . "('IMAGEREPLICATORDEVICEOUTPUT','','/dev/tty1','')"
);
$runStep();
$expect('re-run after a crash before the DELETE removes the four rows', snapshot($pdo), $before);

// The re-run guard, through the real path: after the first run the four rows
// are gone and the image switch is missing, which reads as off. Without the
// guard a second run turns the images off.
list($before, $got) = $scenario([
    'SYNCREPLICATORGLOBALENABLED' => '1',
    'IMAGEREPLICATORGLOBALENABLED' => '1',
]);
$runStep();
$expect(
    'second run does not turn the images off',
    snapshot($pdo)['settings']['SYNCREPLICATORIMAGESENABLED'] ?? null,
    '1'
);

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 515) {
    $failures[] = 'FOG_SCHEMA is below 515';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 515 images into sync\n  - " . implode("\n  - ", array_slice($failures, 0, 40)) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 515 merges the image replicator settings into the sync replicator's, all 81 switch combinations\n";
FogTestHarness::verdict(0);
