<?php
/**
 * The #3643 named step adds images.imageDataState with the default 0 (#3690).
 *
 *  - every existing image reads 0 after the step, and no other column of its
 *    row changes;
 *  - a second run of the step changes nothing;
 *  - the column is NOT NULL with the default 0;
 *  - the #4049 step then makes the column a number and keeps every value;
 *  - a new Image saved without dataState reads 0.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/image-data-state-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image data state schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('datastate');
$t = new FogChecks();

$rows = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$shape = static function () use ($pdo, $rows) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($rows());
};

// ----- the step, on a database from before it

$pdo->exec('ALTER TABLE `images` DROP COLUMN `imageDataState`');
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec(
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
    . " VALUES (1, 'Single Disk', 'n')"
);
// Two old rows: a WIM image and a Partclone image that was never captured.
$pdo->exec(
    "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,"
    . " `imageOSID`, `imageEngine`, `imageCompress`, `imageGeneration`) VALUES"
    . " ('legacy-wim', 'legacywim', 1, 1, 1, 'wim', 6, 4),"
    . " ('legacy-pc', 'legacypc', 1, 1, 1, 'partclone', 9, 0)"
);
$before = $rows();
$step = array_column(Schema::namedSteps(), null, 'id')['gh3643-image-data-state'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$t->check('the step requires gh3029-image-engine', ['gh3029-image-engine'] === ($step['requires'] ?? null));
$statements = $step['run']();
$t->check('the step returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
$after = $rows();
$states = array_map('strval', array_column($after, 'imageDataState'));
$t->check('every existing image reads 0: ' . json_encode($states), ['0', '0'] === $states);
foreach ($after as &$row) {
    unset($row['imageDataState']);
}
unset($row);
$t->check('no other column of an existing image changes', 2 === count($before) && $before === $after);

$shapeOnce = $shape();
$again = $step['run']();
$t->check('a second run returns no statement: ' . json_encode($again), [] === $again);
foreach ($again as $statement) {
    $pdo->exec($statement);
}
$t->check('a second run changes nothing', $shapeOnce === $shape());

$column = $pdo->query(
    'SELECT `IS_NULLABLE` AS `n`, `COLUMN_DEFAULT` AS `d`, `COLUMN_TYPE` AS `t` FROM `information_schema`.`COLUMNS`'
    . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'images' AND `COLUMN_NAME` = 'imageDataState'"
)->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the column is a tinyint, NOT NULL, default 0: ' . json_encode($column),
    'NO' === ($column['n'] ?? null) && '0' === trim((string)($column['d'] ?? ''), "'")
    && 0 === strpos((string)($column['t'] ?? ''), 'tinyint')
);

// ----- the step that makes it a number (#4049)

$modes = array_column(Schema::namedSteps(), null, 'id')['gh4049-image-data-state-modes'] ?? null;
if (!$t->check('the #4049 step is registered', null !== $modes)) {
    $t->finish();
}
$pdo->exec("UPDATE `images` SET `imageDataState` = 2 WHERE `imageName` = 'legacy-wim'");
$pdo->exec("UPDATE `images` SET `imageDataState` = 1 WHERE `imageName` = 'legacy-pc'");
$before = $rows();
$statements = $modes['run']();
$t->check('it returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
$t->check('every stored value stays', $before === $rows());
$type = (string)$pdo->query(
    "SELECT CONCAT(`COLUMN_TYPE`, ' ', `IS_NULLABLE`, ' ', `COLUMN_DEFAULT`) FROM `information_schema`.`COLUMNS`"
    . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'images' AND `COLUMN_NAME` = 'imageDataState'"
)->fetchColumn();
// MySQL 8.0.19 and newer show no width.
$t->check("the column is no tinyint(1) after it: $type", 1 === preg_match('/^tinyint(\(4\))? NO 0$/D', $type));
$t->check('a second run of it returns no statement', [] === $modes['run']());

// ----- a new image

(new Image())
    ->set('name', 'fresh')
    ->set('path', 'fresh')
    ->set('imageTypeID', 1)
    ->set('imagePartitionTypeID', 1)
    ->set('osID', 1)
    ->save();
$fresh = $pdo->query("SELECT `imageID`, `imageDataState` FROM `images` WHERE `imageName` = 'fresh'")
    ->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'a new image saved without dataState reads 0: ' . json_encode($fresh),
    false !== $fresh && '0' === (string)$fresh['imageDataState']
);
if (false !== $fresh) {
    $read = (new Image((int)$fresh['imageID']))->get('dataState');
    $t->check('the model reads it as dataState 0: ' . json_encode($read), null !== $read && '0' === (string)$read);
}

$t->finish();
