<?php
/**
 * An image with a stored path that the checks of today refuse can still be
 * captured (#3494).
 *
 * THE RISK. Image::save() checks a new or a changed path. The image of a task
 * comes from the task's own query (FOGController::setQuery()), which sets no
 * original values. So each save of it looked like a changed path, and a path
 * from before a check failed the capture at the check-in, and again after the
 * upload.
 *
 *  1. A stored path with a last folder name that is too long, and one with the
 *     name of a replaced copy: the saves of the check-in and of the landing
 *     work, and the path in the row does not change.
 *  2. A changed path on the same object is still refused, and so is a new
 *     image with such a path.
 *
 * Needs FOG_TEST_DSN. Skips without it. The database name carries the pid.
 *
 * Usage: php tests/image-save-stored-path-db.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\Image;
use FOG\Items\Task;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image save stored path DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
$pdo = efdBoot('storedpath');
$t = new FogChecks();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1)");
$save = static function (callable $change) {
    try {
        return $change()->save() ? '' : 'not saved';
    } catch (\InvalidArgumentException $e) {
        return $e->getMessage();
    }
};
$row = static function ($column) use ($pdo) {
    return (string)$pdo->query("SELECT `$column` FROM `images` WHERE `imageID` = 1")->fetchColumn();
};
$paths = ['a last folder name of 250 bytes' => str_repeat('x', 250), 'the name of a replaced copy' => 'win11.movetmp'];
foreach ($paths as $what => $path) {
    $pdo->exec('DELETE FROM `images`');
    $pdo->exec('DELETE FROM `tasks`');
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageSize`, `imageGeneration`)'
        . " VALUES (1, 'win11', ?, 1, 9, 'old', 4)"
    )->execute([$path]);
    $pdo->exec(
        'INSERT INTO `tasks` (`taskID`, `taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`, `taskCheckIn`,'
        . " `taskScheduledStartTime`) VALUES (1, 't1', 1, 1, 2, 1, NOW(), NOW())"
    );
    $got = $save(static function () {
        return (new Task(1))->getImage()->set('size', '');
    });
    $t->check("$what: the save of the check-in works (got '$got')", '' === $got && '' === $row('imageSize'));
    $got = $save(static function () {
        return (new Task(1))->getImage()->set('srvsize', 7)->set('generation', 5);
    });
    $t->check(
        "$what: the save of the landing works, and the path is as it was (got '$got')",
        '' === $got && '5' === $row('imageGeneration') && $path === $row('imagePath')
    );
    $got = $save(static function () use ($path) {
        return (new Task(1))->getImage()->set('path', 'lab/' . $path);
    });
    $t->check("$what: a changed path is refused", '' !== $got && $path === $row('imagePath'));
    $got = $save(static function () use ($path) {
        return (new Image())->set('name', 'new')->set('path', $path)->set('imageTypeID', 1)->set('osID', 9);
    });
    $t->check("$what: a new image is refused", '' !== $got && '1' === (string)$pdo->query('SELECT COUNT(*) FROM `images`')->fetchColumn());
}

$t->finish();
