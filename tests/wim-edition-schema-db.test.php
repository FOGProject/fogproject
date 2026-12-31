<?php
/**
 * The #3571 named step adds images.imageWimSourceID, and the key on it.
 *
 *  - an existing image reads NULL after the step, and no other column of its
 *    row changes;
 *  - the step checks the column and the key each on its own;
 *  - a second run changes nothing;
 *  - the key refuses an owner that is not there, and a delete of an owner;
 *  - Image reads and writes the column.
 *
 * Needs FOG_TEST_DSN; skips without it. Its scratch database is per run:
 * efdBoot() names it with getmypid().
 *
 * Usage: php tests/wim-edition-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP WIM edition schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

const WES_KEY = 'fk_images_imageWimSourceID';

$pdo = efdBoot('wimeditionstep');
$t = new FogChecks();

$row = static function () use ($pdo) {
    return $pdo->query("SELECT * FROM `images` WHERE `imageName` = 'legacy'")->fetch(\PDO::FETCH_ASSOC);
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `images`')->fetchAll(\PDO::FETCH_NUM));
};
$keys = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `REFERENCED_TABLE_NAME`, `DELETE_RULE` FROM `information_schema`.`REFERENTIAL_CONSTRAINTS`'
        . " WHERE `CONSTRAINT_SCHEMA` = DATABASE() AND `CONSTRAINT_NAME` = '" . WES_KEY . "'"
    )->fetchAll(\PDO::FETCH_NUM);
};
$refused = static function ($statement) use ($pdo) {
    try {
        $pdo->exec($statement);
    } catch (\PDOException $e) {
        return (int)$e->errorInfo[1];
    }
    return 0;
};

$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,'
    . " `imageOSID`, `imageEngine`, `imageCompress`) VALUES ('legacy', 'legacy', 1, 1, 1, 'wim', 6)"
);
$step = array_column(Schema::namedSteps(), null, 'id')['gh3571-wim-editions'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$t->check('it requires the import step, and nothing else', ['gh3574-wim-import'] === $step['requires']);
// As the updater runs them: true, or the text of an error.
$run = static function () use ($step) {
    $answers = [];
    foreach ($step['run']() as $callback) {
        $answers[] = $callback();
    }
    return $answers;
};

foreach ([
    'no column and no key' => ['ALTER TABLE `images` DROP COLUMN `imageWimSourceID`'],
    'the column with no key' => [],
    'the column and the key' => [
        'ALTER TABLE `images` ADD CONSTRAINT `' . WES_KEY . '` FOREIGN KEY (`imageWimSourceID`)'
        . ' REFERENCES `images` (`imageID`) ON DELETE RESTRICT'
    ],
] as $case => $statements) {
    if ([] !== $keys()) {
        $pdo->exec('ALTER TABLE `images` DROP FOREIGN KEY `' . WES_KEY . '`');
    }
    foreach ($statements as $statement) {
        $pdo->exec($statement);
    }
    $before = array_diff_key($row(), ['imageWimSourceID' => 1]);
    $answers = $run();
    $t->check("$case: the step works: " . json_encode($answers), [true, true] === $answers);
    $after = $row();
    $t->check("$case: an existing image is no edition", array_key_exists('imageWimSourceID', $after) && null === $after['imageWimSourceID']);
    $t->check("$case: no other column changes", $before === array_diff_key($after, ['imageWimSourceID' => 1]));
    $t->check("$case: one key to images, RESTRICT: " . json_encode($keys()), [['images', 'RESTRICT']] === $keys());
    $once = $shape();
    $t->check("$case: a second run changes nothing", [true, true] === $run() && $once === $shape());
}
$column = $pdo->query("SHOW COLUMNS FROM `images` LIKE 'imageWimSourceID'")->fetch(\PDO::FETCH_ASSOC);
$t->check(
    'the column is INT and NULL by default: ' . json_encode($column),
    0 === strpos($column['Type'], 'int') && 'YES' === $column['Null'] && null === $column['Default']
);

$id = (int)$row()['imageID'];
$pdo->exec(
    'INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`, `imageEngine`)'
    . " VALUES ('second', 'second', 1, 1, 1, 'wim')"
);
$second = (int)$pdo->lastInsertId();
$t->check('an owner that is not there is refused', 1452 === $refused("UPDATE `images` SET `imageWimSourceID` = 999 WHERE `imageID` = $second"));
$t->check('Image reads NULL as no owner', 1 > (int)(new Image($second))->get('wimSourceID'));
(new Image($second))->set('wimSourceID', $id)->save();
$t->check(
    'Image stores and reads the owner',
    $id === (int)(new Image($second))->get('wimSourceID')
        && $id === (int)$pdo->query("SELECT `imageWimSourceID` FROM `images` WHERE `imageID` = $second")->fetchColumn()
);
$t->check('a delete of the owner is refused', 1451 === $refused("DELETE FROM `images` WHERE `imageID` = $id"));
$t->check('a delete of the edition works, and then of the owner', 0 === $refused("DELETE FROM `images` WHERE `imageID` = $second")
    && 0 === $refused("DELETE FROM `images` WHERE `imageID` = $id"));
$t->finish();
