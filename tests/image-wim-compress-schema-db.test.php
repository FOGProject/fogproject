<?php
/**
 * The #3384 named step adds images.imageWimCompress with the default max, and
 * Image::save() stores only none, fast or max.
 *
 *  - an existing image reads max after the step, and no other column of its
 *    row changes;
 *  - a second run of the step changes nothing;
 *  - a new Image saved without wimCompress reads back max;
 *  - each listed level is stored; any other value throws and stores nothing,
 *    on a new image and on an existing one.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/image-wim-compress-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image WIM compress schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('wimcompress');
$t = new FogChecks();

$row = static function (string $name) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `images` WHERE `imageName` = ?');
    $q->execute([$name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$level = static function (string $name) use ($row) {
    $found = $row($name);
    return is_array($found) ? ($found['imageWimCompress'] ?? null) : null;
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `images`')->fetchAll(\PDO::FETCH_NUM));
};

// ----- the step, on a database from before it

$pdo->exec('ALTER TABLE `images` DROP COLUMN IF EXISTS `imageWimCompress`');
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows')");
$pdo->exec(
    "INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`)"
    . " VALUES (1, 'Single Disk', 'n')"
);
$pdo->exec(
    "INSERT INTO `images` (`imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`,"
    . " `imageOSID`, `imageEngine`, `imageCompress`) VALUES ('legacy', 'legacy', 1, 1, 1, 'wim', 6)"
);
$before = $row('legacy');
$step = array_column(Schema::namedSteps(), null, 'id')['gh3384-wim-capture-compression'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$statements = $step['run']();
$t->check('the step returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
$after = $row('legacy');
$t->check('an existing image reads max', 'max' === ($after['imageWimCompress'] ?? null));
unset($after['imageWimCompress']);
$t->check('no other column of the existing image changes', $before === $after);
$shapeOnce = $shape();
foreach ($step['run']() as $statement) {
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
$t->check('a new image saved without wimCompress reads max', 'max' === $level('unset'));
foreach (['none', 'fast', 'max'] as $value) {
    $new("new-$value")->set('wimCompress', $value)->save();
    $t->check("a new image stores $value", $value === $level("new-$value"));
}
$id = (int)$row('new-fast')['imageID'];
foreach (['lzms', 'recovery', 'FAST', 'fast ', '', null, 0, ['fast']] as $i => $bad) {
    $label = json_encode($bad);
    foreach ([
        'a new image' => [$new("bad-$i"), "bad-$i", null],
        'an existing image' => [new Image($id), 'new-fast', 'fast'],
    ] as $which => [$image, $name, $want]) {
        $code = null;
        try {
            $image->set('wimCompress', $bad)->save();
        } catch (\InvalidArgumentException $e) {
            $code = $e->getCode();
        }
        $t->check(
            "$which refuses $label and stores nothing (code " . json_encode($code)
            . ', stored ' . json_encode($level($name)) . ')',
            400 === $code && $want === $level($name) && (null !== $want || false === $row($name))
        );
    }
}
$t->finish();
