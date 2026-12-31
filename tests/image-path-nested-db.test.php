<?php
/**
 * An image path cannot be inside the folder of another image, or around it
 * (#3531).
 *
 * THE RISK. A capture or a delete of the outer image takes its whole folder,
 * and the files of the inner image with it. The check is in Image::save(), so
 * this test goes through each writer of a path:
 *
 *  1. the model: a new image and a changed path, in both directions, in any
 *     spelling. A folder with the same start of its name is allowed;
 *  2. a stored nested path: another change saves, and so does a move out;
 *  3. the folder of another image, in any spelling, is refused too (#3629).
 *     Two stored images that share one still save, and keep their text;
 *  4. the REST API: create and edit answer 400 and write nothing;
 *  5. the edit page and the CSV import;
 *  6. the restore of a generation of an inner image: no new image is left.
 *     Also when the folder of the new image has the files of an image in
 *     Recently Deleted (#3781).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-path-nested-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image path nested DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';

use FOG\Items\Image;
use FOG\Router\Route;
use FOG\Util\ImageGenerations;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('image-path-nested-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $db);

/** The real image page, stubbed as EfdPageStub says. It needs the autoloader. */
class IpnPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`) VALUES (1, 'n1', 1, '1', '/images', '/images', '1', '10.9.0.1', 'u', 'p')"
);
$pdo->exec("INSERT IGNORE INTO `imageTypes` VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT IGNORE INTO `imagePartitionTypes` VALUES (1, 'Everything', 'all')");

// Image 1 is alone, 2 is inside 3 since before the check.
$seed = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `images`');
    $pdo->exec('DELETE FROM `imageGroupAssoc`');
    $pdo->exec(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`)'
        . " VALUES (1, 'Alone', 'office/w10', 1, 1, 1), (2, 'Inner', 'lab/win11', 1, 1, 1), (3, 'Outer', 'lab', 1, 1, 1)"
    );
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1), (2, 1, 1), (3, 1, 1)');
};
// Every path by image id. A new image has a name that sorts last.
$paths = static function () use ($pdo) {
    return $pdo->query('SELECT `imagePath` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_COLUMN);
};
$old = ['office/w10', 'lab/win11', 'lab'];
$save = static function (Image $image) {
    try {
        return $image->save() ? '' : 'not saved';
    } catch (\InvalidArgumentException $e) {
        return $e->getCode() . ' ' . $e->getMessage();
    }
};
$new = static function ($path) {
    return (new Image())->set('name', 'New')->set('path', $path)->set('imageTypeID', 1)
        ->set('imagePartitionTypeID', 1)->set('osID', 1);
};

// ------------------------------------------------------------ 1. the model

$inside = 'the folder of image Alone. A capture or a delete of that image would remove the files of this one.';
$around = 'the folder of image Alone. A capture or a delete of this image would remove the files of that one.';
foreach (['office/w10/x' => $inside, '/Office//W10/x/' => $inside, 'office' => $around, 'OFFICE/' => $around] as $path => $text) {
    $seed();
    $got = $save($new($path));
    $t->check("a new image at $path is refused ($got)", 0 === strpos($got, '400 ') && false !== strpos($got, $text) && $old === $paths());
    $got = $save((new Image(3))->set('path', $path));
    $t->check("a change to $path is refused ($got)", 0 === strpos($got, '400 ') && false !== strpos($got, $text) && $old === $paths());
}
// A path with no folder name is the image store (#3549). An older check
// refuses the first three: the overlap with a sync item, or the . folder.
foreach (['/' => '', '//' => '', './' => '', ' ' => 'names no folder', '\\' => 'names no folder'] as $path => $text) {
    $seed();
    $got = $save($new($path));
    $t->check(
        "a new image at \"$path\", the store itself, is refused ($got)",
        0 === strpos($got, '400 ') && ('' === $text || false !== strpos($got, $text)) && $old === $paths()
    );
    $got = $save((new Image(3))->set('path', $path));
    $t->check(
        "a change to \"$path\", the store itself, is refused ($got)",
        0 === strpos($got, '400 ') && ('' === $text || false !== strpos($got, $text)) && $old === $paths()
    );
}
$got = $save((new Image(3))->set('path', ''));
$t->check("a change to an empty path is refused ($got)", '' !== $got && $old === $paths());
$pdo->exec("DELETE FROM `images` WHERE `imageID` <> 1");
$got = $save((new Image(1))->set('path', '/'));
$t->check("the only image is refused there too ($got)", 0 === strpos($got, '400 ') && ['office/w10'] === $paths());
$pdo->exec("UPDATE `images` SET `imagePath` = '/' WHERE `imageID` = 1");
$got = $save((new Image(1))->set('description', 'changed'));
$t->check("a stored one: another change saves ($got)", '' === $got && ['/'] === $paths());
$got = $save((new Image(1))->set('path', 'moved'));
$t->check("a stored one: a move to a folder saves ($got)", '' === $got && ['moved'] === $paths());
foreach (['office2', 'office/w10x', 'office/w1', 'w10'] as $path) {
    $seed();
    $got = $save($new($path));
    $t->check("a new image at $path is allowed ($got)", '' === $got && in_array($path, $paths(), true));
}

// ------------------------------------------- 1b. who reads the other image

// The refusal and its code are the same for everyone. The name and the folder
// of the other image are only for a user who may view it; else the log has them.
require_once __DIR__ . '/lib/refusal-readers.php';
refusalReaders();
$seed();
$head = 'A capture or a delete of';
$full = [
    'office/w10/x' => "400 The image path office/w10/x is inside office/w10, the folder of image Alone. $head that image would remove the files of this one. Use a path outside that folder.",
    'office' => "400 The image path office contains office/w10, the folder of image Alone. $head this image would remove the files of that one. Use another path."
];
$unnamed = [
    'office/w10/x' => "400 The image path office/w10/x is inside the folder of another image. $head that image would remove the files of this one. Use a path outside that folder.",
    'office' => "400 The image path office contains the folder of another image. $head this image would remove the files of that one. Use another path."
];
foreach ([
    'an administrator' => [1, [], false, true],
    'a user without image.view' => [2, [], false, false],
    'a site-limited user, the image in its site' => [3, [1], false, true],
    'a site-limited user, the image outside it' => [3, [], false, false],
    'a scope check that fails' => [3, [1], true, false]
] as $who => list($user, RefusalScope::$images, RefusalScope::$broken, $named)) {
    refusalSignIn($user);
    foreach ($full as $path => $text) {
        refusalLog();
        $got = $save($new($path));
        $log = refusalLog();
        $t->check("$who, $path ($got)", ($named ? $text : $unnamed[$path]) === $got && $old === $paths());
        $t->check(
            "$who, $path: the log has the full text only when the answer does not ($log)",
            $named === (false === strpos($log, substr($text, 4)))
        );
    }
}
refusalSignIn(1);

// --------------------------------------------------- 2. a stored nested path

foreach ([2 => 'Inner', 3 => 'Outer'] as $id => $name) {
    $seed();
    $got = $save((new Image($id))->set('description', 'changed'));
    $t->check(
        "$name: another change saves ($got)",
        '' === $got && 'changed' === $pdo->query("SELECT `imageDesc` FROM `images` WHERE `imageID` = $id")->fetchColumn()
    );
    $got = $save((new Image($id))->set('path', 'moved'));
    $t->check("$name: a path outside saves ($got)", '' === $got && in_array('moved', $paths(), true));
}

// ------------------------------------------------------------ 3. one path

$used = 'The path requested is already in use by another image!';
$spellings = ['office/w10', 'office/w10/', '/office//w10', 'Office/W10'];
foreach ($spellings as $path) {
    $seed();
    $got = $save($new($path));
    $t->check("a new image at $path, the folder of another, is refused ($got)", "400 $used" === $got && $old === $paths());
    $got = $save((new Image(3))->set('path', $path));
    $t->check("a change to $path, the folder of another, is refused ($got)", "400 $used" === $got && $old === $paths());
}
$seed();
$got = $save((new Image(1))->set('path', 'office/w10/'));
$t->check("an image can change the spelling of its own path ($got)", '' === $got && 'office/w10/' === $paths()[0]);
$pdo->exec("UPDATE `images` SET `imagePath` = '/office/w10/' WHERE `imageID` = 2");
$got = $save((new Image(2))->set('description', 'changed'));
$t->check(
    "two stored images that share a folder: another change saves, and both paths keep their text ($got)",
    '' === $got && ['office/w10/', '/office/w10/', 'lab'] === $paths()
        && 'changed' === $pdo->query('SELECT `imageDesc` FROM `images` WHERE `imageID` = 2')->fetchColumn()
);

// -------------------------------------------------------------- 4. the API

$seed();
$body = ['name' => 'New', 'path' => 'office', 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'osID' => 1];
foreach ([
    'create' => ['POST', '/fog/image', $body],
    'create, v1' => ['POST', '/fog/api/v1/image', $body],
    'edit' => ['PUT', '/fog/image/3', ['path' => 'office']],
    'edit, v1' => ['PATCH', '/fog/api/v1/image/3', ['path' => 'office/w10/x']],
    'bulk edit' => ['PUT', '/fog/image/join', ['ids' => [3], 'path' => 'office']],
] as $what => list($method, $uri, $send)) {
    $r = wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($send));
    $t->check(
        "API $what: 400, and nothing is written: {$r['status']} " . substr($r['body'], 0, 300),
        400 === $r['status'] && false !== strpos($r['body'], 'the folder of image Alone') && $old === $paths()
    );
}
foreach ([
    'create' => ['POST', '/fog/image', ['path' => 'office/w10/'] + $body],
    'create, the same text' => ['POST', '/fog/image', ['path' => 'office/w10'] + $body],
    'create, v1' => ['POST', '/fog/api/v1/image', ['path' => 'office//w10'] + $body],
    'edit' => ['PUT', '/fog/image/3', ['path' => '/office/w10']],
    'edit, v1' => ['PATCH', '/fog/api/v1/image/3', ['path' => 'office/w10/']],
    'bulk edit' => ['PUT', '/fog/image/join', ['ids' => [3], 'path' => 'office/w10/']],
] as $what => list($method, $uri, $send)) {
    $r = wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($send));
    $t->check(
        "API $what, the folder of another image: 400, and nothing is written: {$r['status']} " . substr($r['body'], 0, 300),
        400 === $r['status'] && false !== strpos($r['body'], $used) && $old === $paths()
    );
}
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/image/2', (string)json_encode(['path' => 'lab/win11', 'description' => 'by API']));
$t->check(
    "API edit: the stored nested path sent back is accepted: {$r['status']} " . substr($r['body'], 0, 200),
    200 === $r['status'] && 'by API' === $pdo->query('SELECT `imageDesc` FROM `images` WHERE `imageID` = 2')->fetchColumn()
);

// -------------------------------------------------- 5. the page, the import

$seed();
$post = ['image' => 'Alone', 'path' => 'lab/win11/x', 'os' => 1, 'imagetype' => 1, 'imagepartitiontype' => 1, 'imagemanage' => 0];
list($status, $error) = efdPost(IpnPage::class, 'image', 'image-general', $post);
$t->check("the edit page refuses it ($status $error)", $status >= 400 && false !== strpos($error, 'the folder of image Inner') && $old === $paths());

list($status, $error) = efdPost(IpnPage::class, 'image', 'image-general', ['path' => 'lab/win11/'] + $post);
$t->check("the edit page refuses the folder of another image ($status $error)", 400 === $status && $used === $error && $old === $paths());

foreach (['office/w10/x' => 'the folder of image Alone', 'office/w10/' => $used, 'office/w10' => $used] as $path => $text) {
    $fh = fopen('php://temp', 'r+');
    $row = ['name' => 'New', 'path' => $path, 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1];
    fputcsv($fh, array_keys($row), ',', '"', '');
    fputcsv($fh, array_values($row), ',', '"', '');
    rewind($fh);
    list(, $answer) = Route::importExportPage('image', 'import')->importText(stream_get_contents($fh), false);
    $t->check(
        "the import refuses the row with $path: " . json_encode($answer),
        false !== strpos((string)json_encode($answer), $text) && $old === $paths()
    );
}

// ---------------------------------------------------------- 6. a restore

$seed();
$pdo->exec(
    'INSERT INTO `imageArchive` (`iaImageID`, `iaGeneration`, `iaNodeID`, `iaState`, `iaBytes`, `iaCreated`)'
    . " VALUES (2, 3, 1, 'archived', 10, '2026-12-14 08:00:00')"
);
$got = '';
try {
    ImageGenerations::requestRestore(new Image(2), 3);
} catch (\Exception $e) {
    $got = $e->getCode() . ' ' . $e->getMessage();
}
$t->check(
    "a restore beside an inner image is refused, and no image is left ($got)",
    0 === strpos($got, '400 ') && false !== strpos($got, 'the folder of image Outer') && $old === $paths()
);

// The new image of a restore gets the folder <path>_gen<n>. Another image has
// it, in another spelling.
$seed();
$pdo->exec("UPDATE `images` SET `imagePath` = 'w10' WHERE `imageID` = 2");
$pdo->exec("UPDATE `images` SET `imagePath` = 'w10_gen3/' WHERE `imageID` = 3");
$got = '';
try {
    ImageGenerations::requestRestore(new Image(2), 3);
} catch (\Exception $e) {
    $got = $e->getCode() . ' ' . $e->getMessage();
}
$t->check(
    "a restore into the folder of another image is a 409, and no image is left ($got)",
    "409 $used" === $got && ['office/w10', 'w10', 'w10_gen3/'] === $paths()
);

// An image in Recently Deleted has it, or a folder in it (#3781).
foreach (['W10_gen3/' => true, 'w10_gen3/x' => true, 'w10_gen30' => false] as $path => $refused) {
    $seed();
    $pdo->exec("UPDATE `images` SET `imagePath` = 'w10' WHERE `imageID` = 2");
    $pdo->exec('DELETE FROM `deletedObjects`');
    binImage($pdo, 50, 'Old', $path);
    $got = '';
    try {
        ImageGenerations::requestRestore(new Image(2), 3);
    } catch (\Exception $e) {
        $got = $e->getCode() . ' ' . $e->getMessage();
    }
    $t->check(
        "a restore into w10_gen3 with $path in Recently Deleted ($got)",
        $refused
            ? 0 === strpos($got, '409 The image "Old" in Recently Deleted still has its files in the folder w10_gen3. ')
                && ['office/w10', 'w10', 'lab'] === $paths()
            : '' === $got && ['office/w10', 'w10', 'lab', 'w10_gen3'] === $paths()
    );
}

$t->finish();
