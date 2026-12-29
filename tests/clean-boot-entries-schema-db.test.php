<?php
/**
 * The #3567 named step adds images.imageCleanBootEntries with the default 0,
 * and Image stores the option.
 *
 *  - an existing image reads 0 after the step, and no other column of its
 *    row changes;
 *  - a second run of the step changes nothing;
 *  - the #3989 step then makes the column a number: 0, 1 and 2 stay, any
 *    other value becomes 0, and a second run changes nothing;
 *  - a new Image saved without cleanBootEntries reads back 0;
 *  - 1 and 2 are stored and read back, and 0 turns it off again;
 *  - any other value throws and stores nothing.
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

// ----- the step that makes room for a third value (#3989)

$type = static function () use ($pdo) {
    return (string)$pdo->query(
        "SELECT CONCAT(`COLUMN_TYPE`, ' ', `IS_NULLABLE`, ' ', `COLUMN_DEFAULT`) FROM `information_schema`.`COLUMNS`"
        . " WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'images' AND `COLUMN_NAME` = 'imageCleanBootEntries'"
    )->fetchColumn();
};
$t->check('the column is tinyint(1) before it: ' . $type(), 'tinyint(1) NO 0' === $type());
$stored = ['0' => '0', '1' => '1', '2' => '2', '3' => '0', '-1' => '0'];
foreach ($stored as $value => $want) {
    $pdo->exec(
        "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,"
        . " `imageCompress`, `imageCleanBootEntries`) VALUES ('was$value', 'was$value', 1, 1, 1, 6, $value)"
    );
}
$modes = array_column(Schema::namedSteps(), null, 'id')['gh3989-clean-boot-entries-modes'] ?? null;
if (!$t->check('the #3989 step is registered', null !== $modes)) {
    $t->finish();
}
foreach ($modes['run']() as $statement) {
    $pdo->exec($statement);
}
// MySQL 8.0.19 and newer show no width.
$t->check('the column is an unsigned tinyint: ' . $type(), 1 === preg_match('/^tinyint(\(3\))? unsigned NO 0$/D', $type()));
foreach ($stored as $value => $want) {
    $t->check("a stored $value is $want after it (got " . $option("was$value") . ')', $want === $option("was$value"));
}
$shapeOnce = $shape();
$t->check('a second run of it returns no statement', [] === $modes['run']());
$t->check('and changes nothing', $shapeOnce === $shape());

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
(new Image($id))->set('cleanBootEntries', 2)->save();
$t->check('an existing image stores 2', '2' === $option('on'));
foreach ([3, -1, '2abc', '', null, true] as $bad) {
    $got = null;
    try {
        (new Image($id))->set('cleanBootEntries', $bad)->save();
    } catch (\InvalidArgumentException $e) {
        $got = $e->getCode() . ' ' . $e->getMessage();
    }
    $t->check(
        json_encode($bad) . ' is refused and stores nothing (' . json_encode($got) . ')',
        '400 The boot entry cleanup must be 0, 1 or 2.' === $got && '2' === $option('on')
    );
}

$t->finish();
