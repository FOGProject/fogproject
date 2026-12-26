<?php
/**
 * The #3567 named step adds images.imageCleanBootEntries with the default 0,
 * and Image stores the option.
 *
 *  - an existing image reads 0 after the step, and no other column of its
 *    row changes;
 *  - a second run of the step changes nothing;
 *  - a new Image saved without cleanBootEntries reads back 0;
 *  - 1 is stored and read back, and 0 turns it off again.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/clean-boot-entries-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP clean boot entries schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('cleanbootentries');
$t = new FogChecks();

$row = static function (string $name) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `images` WHERE `imageName` = ?');
    $q->execute([$name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
// A string, so the result does not depend on the PDO driver's number type.
$option = static function (string $name) use ($row) {
    $found = $row($name);
    return isset($found['imageCleanBootEntries']) ? (string)$found['imageCleanBootEntries'] : null;
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `images`')->fetchAll(\PDO::FETCH_NUM));
};

// ----- the step, on a database from before it

$pdo->exec('ALTER TABLE `images` DROP COLUMN `imageCleanBootEntries`');
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec(
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
    . " VALUES (1, 'Single Disk', 'n')"
);
$pdo->exec(
    "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,"
    . " `imageOSID`, `imageCompress`) VALUES ('legacy', 'legacy', 1, 1, 1, 6)"
);
$before = $row('legacy');
$step = array_column(Schema::namedSteps(), null, 'id')['gh3567-clean-boot-entries'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$statements = $step['run']();
$t->check('the step returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
$after = $row('legacy');
$t->check('an existing image reads 0', '0' === $option('legacy'));
unset($after['imageCleanBootEntries']);
$t->check('no other column of the existing image changes', $before === $after);
$shapeOnce = $shape();
$again = $step['run']();
$t->check('a second run returns no statement', [] === $again);
foreach ($again as $statement) {
    $pdo->exec($statement);
}
$t->check('a second run changes nothing', $shapeOnce === $shape());

// ----- Image::save()

$new = static function (string $name) {
    return (new Image())
        ->set('name', $name)
        ->set('path', $name)
        ->set('imageTypeID', 1)
        ->set('imagePartitionTypeID', 1)
        ->set('osID', 1);
};
$new('unset')->save();
$t->check('a new image saved without cleanBootEntries reads 0', '0' === $option('unset'));
$new('on')->set('cleanBootEntries', 1)->save();
$t->check('a new image stores 1', '1' === $option('on'));
$id = (int)$row('on')['imageID'];
$t->check('the model reads 1 back', 1 === (int)(new Image($id))->get('cleanBootEntries'));
(new Image($id))->set('cleanBootEntries', 0)->save();
$t->check('an existing image stores 0', '0' === $option('on'));

$t->finish();
