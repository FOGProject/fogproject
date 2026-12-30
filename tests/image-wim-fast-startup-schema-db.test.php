<?php
/**
 * The #3790 named step adds images.imageWimFastStartupOff with the default 0, and
 * Image::save() stores only 0 or 1.
 *
 *  - an existing image reads 0 after the step, and no other column of its
 *    row changes;
 *  - a second run of the step changes nothing;
 *  - a new Image saved without wimFastStartupOff reads back 0;
 *  - each allowed value is stored as 0 or 1; any other value throws and
 *    stores nothing, on a new image and on an existing one;
 *  - the create page stores the box, on and off, for both engines (#4014).
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: php tests/image-wim-fast-startup-schema-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Schema;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image WIM Fast Startup schema: FOG_TEST_DSN not set\n";
    exit(0);
}

require __DIR__ . '/lib/edit-field-db.php';

$pdo = efdBoot('wimfaststartup');
$t = new FogChecks();

/**
 * The real image page, stubbed as EfdPageStub says.
 */
class WimFastStartupPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

$row = static function (string $name) use ($pdo) {
    $q = $pdo->prepare('SELECT * FROM `images` WHERE `imageName` = ?');
    $q->execute([$name]);
    return $q->fetch(\PDO::FETCH_ASSOC);
};
$option = static function (string $name) use ($row) {
    $found = $row($name);
    return isset($found['imageWimFastStartupOff']) ? (string)$found['imageWimFastStartupOff'] : null;
};
$shape = static function () use ($pdo) {
    return $pdo->query('SHOW CREATE TABLE `images`')->fetch(\PDO::FETCH_NUM)[1]
        . json_encode($pdo->query('SELECT * FROM `images`')->fetchAll(\PDO::FETCH_NUM));
};

// ----- the step, on a database from before it

$pdo->exec('ALTER TABLE `images` DROP COLUMN `imageWimFastStartupOff`');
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
$step = array_column(Schema::namedSteps(), null, 'id')['gh3790-wim-fast-startup-off'] ?? null;
if (!$t->check('the named step is registered', null !== $step)) {
    $t->finish();
}
$statements = $step['run']();
$t->check('the step returns one statement', 1 === count($statements));
foreach ($statements as $statement) {
    $pdo->exec($statement);
}
$t->check('an existing image reads 0', '0' === $option('legacy'));
$after = $row('legacy');
unset($after['imageWimFastStartupOff']);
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
$t->check('a new image saved without wimFastStartupOff reads 0', '0' === $option('unset'));
foreach ([[0, '0'], [1, '1'], ['0', '0'], ['1', '1'], [false, '0'], [true, '1']] as $i => list($value, $want)) {
    $label = json_encode($value);
    $new("new-$i")->set('wimFastStartupOff', $value)->save();
    $t->check("a new image stores $label as $want", $want === $option("new-$i"));
    // From the other value, so the save has something to write.
    $pdo->exec("UPDATE `images` SET `imageWimFastStartupOff` = 1 - $want WHERE `imageName` = 'legacy'");
    (new Image((int)$before['imageID']))->set('wimFastStartupOff', $value)->save();
    $t->check("an existing image stores $label as $want", $want === $option('legacy'));
}
$pdo->exec("UPDATE `images` SET `imageWimFastStartupOff` = 1 WHERE `imageName` = 'legacy'");
foreach ([2, -1, 'yes', '', null, [1]] as $i => $bad) {
    $label = json_encode($bad);
    foreach ([
        'a new image' => [$new("bad-$i"), "bad-$i", null],
        'an existing image' => [new Image((int)$before['imageID']), 'legacy', '1'],
    ] as $which => list($image, $name, $want)) {
        $got = null;
        try {
            $image->set('wimFastStartupOff', $bad)->save();
        } catch (\InvalidArgumentException $e) {
            $got = $e->getCode() . ' ' . $e->getMessage();
        }
        $t->check(
            "$which refuses $label and stores nothing (" . json_encode($got)
            . ', stored ' . json_encode($option($name)) . ')',
            '400 The Fast Startup option must be 0 or 1.' === $got
            && $want === $option($name) && (null !== $want || false === $row($name))
        );
    }
}

// ----- the create page

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
foreach ([['wim', 'on', '1'], ['wim', 'off', '0'], ['partclone', 'on', '1'], ['partclone', 'off', '0']] as list($engine, $box, $want)) {
    $name = "page-$engine-$box";
    $post = [
        'image' => $name, 'path' => $name, 'os' => '1', 'imagetype' => '1',
        'imagepartitiontype' => '1', 'storagegroup' => '1', 'engine' => $engine,
        'imagemanage' => '0', 'compression' => '6',
    ];
    if ('on' === $box) {
        $post['wimFastStartupOff'] = '';
    }
    efdRequest('image', '', $post);
    $GLOBALS['sub'] = 'add';
    $status = null;
    try {
        (new WimFastStartupPage())->addPost();
    } catch (EfdSent $sent) {
        $status = $sent->status . ' ' . json_encode($sent->body);
    }
    $t->check("the create page, $engine, with the box $box stores $want (answered $status)", $want === $option($name));
}
$t->finish();
