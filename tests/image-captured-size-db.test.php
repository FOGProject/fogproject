<?php
/**
 * What Image::addCapturedSize() stores in `images`.`imageSize` (#4085).
 *
 * The size list holds one entry per captured partition, each closed by a
 * colon. The old code looked for the size anywhere in the text, so "00" was
 * taken for present in "100:200:" and the partition was dropped.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid
 * (efdBoot()).
 *
 * Usage: php tests/image-captured-size-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Image;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image captured size DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('capturedsize');
$t = new FogChecks();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageSize`)'
    . " VALUES (1, 'one', 'one', ''), (2, 'two', 'two', '300:')"
);
$cases = [
    'a size that is only part of an entry is added' => ['100:200:', '00', '100:200:00:'],
    'a size the list holds changes nothing' => ['100:200:', '200', '100:200:'],
    'the first entry counts as held' => ['100:200:', '100', '100:200:'],
    'a list with no last colon gets one first' => ['100', '200', '100:200:'],
    'an entry with no last colon counts as held' => ['100', '100', '100'],
    'an empty list gets no leading colon' => ['', '100', '100:'],
];
$write = $pdo->prepare('UPDATE `images` SET `imageSize` = ? WHERE `imageID` = 1');
$read = static function (int $id) use ($pdo): string {
    return (string)$pdo->query("SELECT `imageSize` FROM `images` WHERE `imageID` = $id")->fetchColumn();
};
foreach ($cases as $what => list($stored, $size, $want)) {
    $write->execute([$stored]);
    Image::addCapturedSize(1, $size);
    $got = $read(1);
    $t->check("$what: '$stored' plus '$size' (got '$got')", $want === $got);
}
$t->check('another image keeps its list', '300:' === $read(2));

$t->finish();
