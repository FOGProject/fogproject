<?php
/**
 * The step gh3781-deleted-file-place: where the files of an image or a snapin
 * in Recently Deleted are, in two columns.
 *
 *  - it fills the entries that a delete before the step made, of both types;
 *  - a damaged one keeps NULL and does not stop the step, in front of the
 *    others too. So does an entry of a type that holds no files;
 *  - a place that is there stays as it is;
 *  - a second run changes nothing, and the step runs on an empty table.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: namedDbOpen() names it with getmypid().
 *
 * Usage: php tests/schema-named-gh3781-deleted-file-place-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP deleted file place schema: FOG_TEST_DSN not set\n";
    exit(0);
}
require __DIR__ . '/lib/named-schema-db.php';
FogTestHarness::boot('schema-named-gh3781-deleted-file-place-db');
$pdo = namedDbOpen();
$t = new FogChecks();
$manifest = (require dirname(__DIR__) . '/packages/web/commons/schema-expected.php')['tables'];
$create = portableCreate($pdo, $manifest['deletedObjects']['create']);

$step = array_column(\FOG\Items\Schema::namedSteps(), null, 'id')['gh3781-deleted-file-place'] ?? null;
if (!$t->check('the step is registered', null !== $step)) {
    $t->finish();
}
$sink = new NamedErrorSink();
$execute = namedExecutor($sink);
$run = static function () use ($step, $sink, $execute): ?string {
    \FOG\Db\DatabaseManager::forgetTableColumns();
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $sink->reset();
        if (!$execute($statement, $step['id'], $statements)) {
            return $sink->first();
        }
    }
    return null;
};
$columns = static function () use ($pdo) {
    return $pdo->query('SHOW COLUMNS FROM `deletedObjects`')->fetchAll(\PDO::FETCH_NUM);
};
$state = static function () use ($pdo): array {
    return namedTableStates($pdo, (string)$pdo->query('SELECT DATABASE()')->fetchColumn());
};

// An empty table from before the step.
$pdo->exec($create);
$want = $columns();
$old = 'ALTER TABLE `deletedObjects` DROP COLUMN `doFilePath`, DROP COLUMN `doFileGroups`';
$pdo->exec($old);
$error = $run();
$t->check("an empty table: the step runs, and the columns are those of the manifest ($error)", null === $error && $want === $columns());

// Entries from before the step.
$pdo->exec($old);
$add = $pdo->prepare(
    'INSERT INTO `deletedObjects` (`doID`, `doType`, `doObjectID`, `doName`, `doSnapshot`, `doDeletedAt`)'
    . " VALUES (?, ?, ?, 'x', ?, '2026-01-02 03:04:05')"
);
$image = static function ($path, array $groups): string {
    return (string)json_encode([
        'root' => ['row' => ['imagePath' => $path]],
        'tables' => ['imageGroupAssoc' => array_map(static function ($id) {
            return ['igaStorageGroupID' => (string)$id];
        }, $groups)]
    ]);
};
$snapin = json_encode([
    'root' => ['row' => ['sFilePath' => 'Setup.EXE']],
    'tables' => ['snapinGroupAssoc' => [['sgaStorageGroupID' => 3]]]
]);
/** @var array<int, array{string, string, array{string|null, string|null}}> $entries */
$entries = [
    1 => ['image', '{', [null, null]],
    2 => ['image', $image('win', [1, 2]), ['win', '[1,2]']],
    3 => ['image', $image('/Win\\Ünter//./', [2]), ['win/ünter', '[2]']],
    4 => ['image', '{"root":{"row":{"imagePath":"no groups"}},"tables":[]}', ['no groups', '[]']],
    5 => ['image', '"text"', [null, null]],
    6 => ['image', '{"root":{"row":{"imageID":6}}}', [null, null]],
    7 => ['snapin', $snapin, ['setup.exe', '[3]']],
    8 => ['snapin', '', [null, null]],
    9 => ['host', $image('a host has no files', [1]), [null, null]],
    10 => ['IMAGE', $image('not the type image', [1]), [null, null]],
    11 => ['image', $image('the last', [1]), ['the last', '[1]']],
];
foreach ($entries as $id => list($type, $copy)) {
    $add->execute([$id, $type, $id, $copy]);
}
$read = static function () use ($pdo): array {
    $rows = [];
    foreach ($pdo->query('SELECT `doID`, `doFilePath`, `doFileGroups` FROM `deletedObjects` ORDER BY `doID`')->fetchAll(\PDO::FETCH_NUM) as $row) {
        $rows[(int)$row[0]] = [$row[1], $row[2]];
    }
    return $rows;
};
$error = $run();
$got = $read();
$t->check("the step runs with damaged entries ($error)", null === $error);
foreach ($entries as $id => list($type, $copy, $place)) {
    $t->check("entry $id, $type $copy: " . json_encode($got[$id] ?? null), $place === ($got[$id] ?? null));
}
$once = $state();
$error = $run();
$t->check("a second run changes nothing ($error)", null === $error && $once === $state());

// The place that a delete stored is not read from the copy again.
$pdo->exec("UPDATE `deletedObjects` SET `doFilePath` = 'stored', `doFileGroups` = '[9]' WHERE `doID` = 2");
$error = $run();
$t->check("a place that is there stays ($error)", null === $error && ['stored', '[9]'] === $read()[2]);

$t->finish();
