<?php
/**
 * Schema step 514 adds taskLog.logImageID and backfills it (#2402).
 *
 * The Images Overview found an image's runs by name, so a rename hid its
 * earlier runs. This runs the REAL step 514 closure against a scratch
 * database with the pre-514 taskLog and checks:
 *   - the column is added as int(11) NULL DEFAULT NULL;
 *   - a unicast run takes tasks.taskImageID;
 *   - a multicast run (taskImageID 0 or NULL) takes its session's image,
 *     by the task's lasting link and by the session assoc row;
 *   - a run no exact source reaches (its task is gone, or its session
 *     holds no usable id) is linked by its name to the one image of that
 *     name (images.imageName is UNIQUE), and stays NULL when no image has
 *     the name;
 *   - an exact source always wins: passes 1-3 do not join images, so a run
 *     whose image was deleted since still gets the id it recorded, and the
 *     name pass runs last and fills only rows still NULL;
 *   - a legacy multicast run, logged with no image name, gets its session's
 *     image id, and then that image's name; one whose image is gone keeps
 *     an empty name;
 *   - a unicast row with no image name, and an error row (named or not),
 *     stay NULL;
 *   - a session image that is not an id ('', text, '0', a trailing
 *     newline) stays NULL with no error under strict mode;
 *   - a row already holding an id is not overwritten;
 *   - a second run is harmless;
 *   - the manifest and FOG_SCHEMA agree with the step.
 *
 * Usage:
 *   FOG_TEST_DSN='mysql:host=127.0.0.1;port=33118' \
 *   FOG_TEST_USER=root FOG_TEST_PASS= \
 *   php tests/schema-514-tasklog-image-id-db.test.php
 *
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP schema 514 taskLog image id: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-514-tasklog-image-id-db');
FogTestHarness::fakeDb();

// Per-run name (#2532).
$db = 'fog_schema514_test_' . getmypid();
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
// pre-514 shape: the manifest's create minus the new column.
$manifest = require dirname(__DIR__) . '/packages/web/commons/schema-expected.php';
$oldTaskLog = str_replace(
    ' `logImageID` int(11) DEFAULT NULL,',
    '',
    $manifest['tables']['taskLog']['create']
);
$failures = [];
if ($oldTaskLog === $manifest['tables']['taskLog']['create']) {
    $failures[] = 'the manifest taskLog create has no logImageID to remove';
}
$pdo->exec(portableCreate($pdo, $oldTaskLog));
foreach (
    ['tasks', 'images', 'multicastSessions', 'multicastSessionsAssoc'] as $table
) {
    $pdo->exec(portableCreate($pdo, $manifest['tables'][$table]['create']));
}

// Required AFTER boot, as the step 450 test does.
require __DIR__ . '/lib/fog-schema-collector.php';
$steps = fogCollectSchemaSteps(
    dirname(__DIR__) . '/packages/web/commons/schema.php',
    $db,
    514
);
$step = $steps[513] ?? null;
if (!is_array($step) || 1 !== count($step) || !($step[0] instanceof \Closure)
    || false === strpos(
        file_get_contents((new \ReflectionFunction($step[0]))->getFileName()),
        'taskLog records the image by id (#2402)'
    )
) {
    fwrite(STDERR, "FAIL: schema 514 must be the logImageID closure at index 513\n");
    exit(1);
}

// The closure reaches the database as self::$DB. It reads one count with
// query()->fetch()->get('n') and runs the rest as statements.
class Schema514Db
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
SchemaCollector::$DB = new Schema514Db();
SchemaCollector::$DB->pdo = $pdo;

// Seeds. Images: 1 'Renamed Now' (its runs were logged as 'Old Name'),
// 2 'Lab'; 99 does not exist. Session 1 sends image 2; session 2 holds a
// value that is not an id. Strict mode is off so the bare inserts need only
// the columns that matter.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec(
    "INSERT INTO `images` (`imageID`, `imageName`) VALUES "
    . "(1, 'Renamed Now'), (2, 'Lab')"
);
$pdo->exec(
    "INSERT INTO `multicastSessions` (`msID`, `msImage`) VALUES "
    // 3 is '' (1.5 data), 4 an image deleted since, 5 is '0', 6 a digit
    // with a trailing newline (the REGEXP `$` alone would let it through)
    . "(1, '2'), (2, 'abc'), (3, ''), (4, '77'), (5, '0'), (6, '2\n')"
);
$pdo->exec(
    "INSERT INTO `multicastSessionsAssoc` (`msID`, `tID`) VALUES "
    . "(1, 4), (3, 13), (4, 14)"
);
$pdo->exec(
    "INSERT INTO `tasks` (`taskID`, `taskImageID`, `taskMulticastSessionID`) VALUES "
    // unicast
    . "(1, 1, NULL), "
    // multicast, image 0, linked to session 1
    . "(2, 0, 1), "
    // multicast, image NULL, linked to session 1
    . "(3, NULL, 1), "
    // unicast whose image is gone
    . "(5, 99, NULL), "
    // not an imaging row (no image name below)
    . "(6, 1, NULL), "
    // multicast linked to a session whose image is not an id
    . "(9, 0, 2), "
    // multicast linked to a session whose image is '', and one with '0'
    . "(10, 0, 3), "
    . "(12, 0, 5), "
    // multicast linked to a session whose image was deleted since
    . "(11, 0, 4), "
    // legacy multicast runs, logged with no image name (taskImageID 0):
    // session 1 (image 2), session 4 (image 77, deleted since)
    . "(15, 0, 1), "
    . "(16, 0, 4), "
    // multicast linked to the session whose value has a trailing newline
    . "(17, 0, 6)"
);
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logImageName`) VALUES "
    . "(1, 1, 4, 'Old Name'), "
    . "(2, 2, 4, 'Lab'), "
    . "(3, 3, 4, 'Lab'), "
    // task row gone; the assoc row finds the session
    . "(4, 4, 4, 'Lab'), "
    . "(5, 5, 4, 'Gone'), "
    // no image name: not an imaging run
    . "(6, 6, 4, ''), "
    // task gone (deleted with its host), no assoc row: pass 5 links it to
    // image 2 by its name 'Lab', the one image of that name
    . "(7, 7, 4, 'Lab'), "
    // 8, 10, 12, 13, 17: sessions that hold no usable id. Named 'Unlisted',
    // which no image has, so pass 5 cannot fill them and the check shows
    // what passes 2 and 3 did on their own.
    . "(8, 9, 4, 'Unlisted'), "
    . "(10, 10, 4, 'Unlisted'), "
    . "(11, 11, 4, 'Lab'), "
    . "(12, 12, 4, 'Unlisted'), "
    // task row gone; the assoc row finds a '' session, then a deleted image
    . "(13, 13, 4, 'Unlisted'), "
    . "(14, 14, 4, 'Lab'), "
    . "(15, 15, 4, ''), "
    . "(16, 16, 4, ''), "
    . "(17, 17, 4, 'Unlisted'), "
    // task 5 says image 99 (gone) and the name says 'Lab' (image 2): the
    // exact source wins
    . "(19, 5, 4, 'Lab'), "
    // task gone, and no image has the name any more: stays NULL
    . "(20, 20, 4, 'Gone')"
);
// An error row whose task is gone, named 'Lab': pass 5 fills 'state' rows
// only, as the live writers record no image on an error row.
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logType`, `logImageName`) "
    . "VALUES (21, 21, 5, 'error', 'Lab')"
);
// An error row of legacy multicast task 15: the live writers record no
// image on it (TaskError::_logRow()), so the backfill must not either.
$pdo->exec(
    "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, `logType`, `logImageName`) "
    . "VALUES (18, 15, 5, 'error', '')"
);
$pdo->exec(
    "SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,"
    . "NO_ENGINE_SUBSTITUTION'"
);

$want = [
    // 5: the task's image 99 is gone; the run still gets the id it recorded
    // 7: task gone, linked by its unique name (pass 5)
    1 => 1, 2 => 2, 3 => 2, 4 => 2, 5 => 99, 6 => null, 7 => 2,
    8 => null, 9 => 2,
    // 10, 12, 13: '' and '0' sessions; 11, 14: session image 77 is gone
    10 => null, 11 => 77, 12 => null, 13 => null, 14 => 77,
    // 15, 16: legacy multicast runs with no name still get the session's
    // image id; 17: a trailing newline is not an id
    15 => 2, 16 => 77, 17 => null,
    // 18: an error row of task 15 takes no image
    18 => null,
    // 19: the exact source (99) beats the name (2); 20: no image of that
    // name; 21: an error row takes no image by name either
    19 => 99, 20 => null, 21 => null
];
// Names after the step: a legacy multicast run takes the name of the image
// its id points at (pass 4); one whose image is gone keeps ''; a unicast
// row with no name is not an imaging run and stays ''.
$wantName = [15 => 'Lab', 16 => '', 6 => '', 1 => 'Old Name', 18 => ''];
foreach ([1, 2] as $run) {
    try {
        $step[0]();
    } catch (\Throwable $e) {
        $failures[] = "run $run: the step threw: " . $e->getMessage();
        break;
    }
    if (1 === $run) {
        // Written after the first run, as a 1.6 writer would: a second run
        // must not overwrite it, though its task says image 1.
        $pdo->exec(
            "INSERT INTO `taskLog` (`id`, `taskID`, `taskStateID`, "
            . "`logImageName`, `logImageID`) VALUES (9, 1, 4, 'Lab', 2)"
        );
    }
    $col = $pdo->query(
        "SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'taskLog' "
        . "AND COLUMN_NAME = 'logImageID'"
    )->fetch(\PDO::FETCH_ASSOC);
    if (($col['COLUMN_TYPE'] ?? '') !== 'int(11)' || ($col['IS_NULLABLE'] ?? '') !== 'YES'
        || !in_array($col['COLUMN_DEFAULT'] ?? null, [null, 'NULL'], true) // MySQL reports NULL, MariaDB 'NULL'
    ) {
        $failures[] = "run $run: column is " . var_export($col, true);
    }
    $got = $pdo->query('SELECT `id`, `logImageID` FROM `taskLog` ORDER BY `id`')
        ->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach ($want as $id => $image) {
        if (1 === $run && 9 === $id) {
            continue;
        }
        $have = isset($got[$id]) ? (int)$got[$id] : null;
        if ($have !== $image) {
            $failures[] = "run $run: taskLog row $id: want "
                . var_export($image, true) . ', got ' . var_export($have, true);
        }
    }
}
$names = $pdo->query('SELECT `id`, `logImageName` FROM `taskLog` ORDER BY `id`')
    ->fetchAll(\PDO::FETCH_KEY_PAIR);
foreach ($wantName as $id => $name) {
    if (($names[$id] ?? null) !== $name) {
        $failures[] = "taskLog row $id: want name " . var_export($name, true)
            . ', got ' . var_export($names[$id] ?? null, true);
    }
}
// The column sits after logImageName.
$after = $pdo->query(
    "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$db' "
    . "AND TABLE_NAME = 'taskLog' AND ORDINAL_POSITION = ("
    . "SELECT ORDINAL_POSITION + 1 FROM information_schema.COLUMNS "
    . "WHERE TABLE_SCHEMA = '$db' AND TABLE_NAME = 'taskLog' "
    . "AND COLUMN_NAME = 'logImageName')"
)->fetchColumn();
if ('logImageID' !== $after) {
    $failures[] = "the column after logImageName is '$after'";
}

$pdo->exec("DROP DATABASE IF EXISTS `$db`");

// The manifest and FOG_SCHEMA move with the step.
$mCol = $manifest['tables']['taskLog']['columns']['logImageID'] ?? '';
if ($mCol !== 'int(11) DEFAULT NULL') {
    $failures[] = "manifest logImageID is '$mCol'";
}
$sys = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Base/System.php');
if (!preg_match("/define\('FOG_SCHEMA', (\d+)\)/", $sys, $m) || (int)$m[1] < 514) {
    $failures[] = 'FOG_SCHEMA is below 514';
}

if ($failures) {
    fwrite(STDERR, "FAIL: schema 514 taskLog image id\n  - " . implode("\n  - ", $failures) . "\n");
    FogTestHarness::verdict(1);
}
echo "PASS  schema 514 adds taskLog.logImageID and backfills it by task image, then by session image, then by unique name, twice\n";
FogTestHarness::verdict(0);
