<?php
/**
 * The #3574 named step adds images.imageWimIndex (1) and
 * images.imageWimAppliedBytes (0).
 *
 *  - an existing image reads 1 and 0 after the step, and no other column of
 *    its row changes;
 *  - with one of the two columns there already, the step adds the other one;
 *  - a second run changes nothing;
 *  - Image reads and writes both columns.
 *
 * Needs FOG_TEST_DSN; skips without it. Its scratch database is per run:
 * efdBoot() names it with getmypid().
 *
 * Usage: php tests/wim-import-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM import schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

const WIS_COLUMNS = ['imageWimIndex' => 1, 'imageWimAppliedBytes' => 0];

$pdo = efdBoot('wimimportstep');
$t = new FogChecks();

$row = static function () use ($pdo) {
    return $pdo->query("SELECT * FROM `images` WHERE `imageName` = 'legacy'")->fetch(\PDO::FETCH_ASSOC);
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `images`')->fetchAll(\PDO::FETCH_NUM));
};
$run = static function (array $step) use ($pdo) {
    $statements = $step['run']();
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
    return count($statements);
};

$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,'
    . " `imageOSID`, `imageEngine`, `imageCompress`) VALUES ('legacy', 'legacy', 1, 1, 1, 'wim', 6)"
);
$step = array_column(Schema::namedSteps(), null, 'id')['gh3574-wim-import'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$t->check('it requires the engine step, and nothing else', ['gh3029-image-engine'] === $step['requires']);

foreach ([
    'neither column is there' => ['imageWimIndex', 'imageWimAppliedBytes'],
    'only imageWimAppliedBytes is there' => ['imageWimIndex'],
    'only imageWimIndex is there' => ['imageWimAppliedBytes'],
] as $case => $missing) {
    foreach ($missing as $column) {
        $pdo->exec("ALTER TABLE `images` DROP COLUMN `$column`");
    }
    $before = array_diff_key($row(), WIS_COLUMNS);
    $count = $run($step);
    $after = $row();
    $t->check("$case: one statement for each missing column ($count)", count($missing) === $count);
    // Loose: the order of the two columns depends on which was missing.
    $t->check("$case: an existing image reads 1 and 0", WIS_COLUMNS == array_map('intval', array_intersect_key($after, WIS_COLUMNS)));
    $t->check("$case: no other column changes", $before === array_diff_key($after, WIS_COLUMNS));
    $once = $shape();
    $t->check("$case: a second run changes nothing", 0 === $run($step) && $once === $shape());
}

$id = (int)$row()['imageID'];
$big = 9007199254740993;
(new Image($id))->set('wimIndex', 6)->set('wimAppliedBytes', $big)->save();
$Image = new Image($id);
$t->check(
    'Image stores and reads both values',
    6 === (int)$Image->get('wimIndex') && $big === (int)$Image->get('wimAppliedBytes')
);
$t->finish();
