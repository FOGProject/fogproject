<?php
/**
 * No image can take a folder that FOG uses in the image store (#3695).
 *
 * THE RISK. `/images/dev` holds the captures in progress, and
 * `postdownloadscripts` and `postinitscripts` hold the scripts of the
 * administrator. A capture or a delete of an image with such a path would
 * replace or remove that folder. The check is in Image::save(), so this test
 * goes through each writer of a path, with each name:
 *
 *  1. the model: a new image and a changed path, in any spelling, and a path
 *     inside such a folder. A name that only contains one of them is allowed;
 *  2. a stored image with such a path: another change saves, and so does a
 *     move out. Another spelling of the same folder does not;
 *  3. the REST API: create, edit and bulk edit;
 *  4. the edit page, New Image and the CSV import.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: wsafeSetup() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-reserved-path-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image reserved path DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Items\Image;
use FOG\Router\Route;

$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);
FogTestHarness::boot('image-reserved-path-db');
error_reporting(E_ERROR | E_PARSE);
efdBind($pdo, $db);

/** The real image page, stubbed as EfdPageStub says. It needs the autoloader. */
class IrpPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec("INSERT IGNORE INTO `imageTypes` VALUES (1, 'Single Disk', 'n')");
$pdo->exec("INSERT IGNORE INTO `imagePartitionTypes` VALUES (1, 'Everything', 'all')");

$text = 'Please choose a different filename/path as this is reserved';
$names = ['dev', 'postdownloadscripts', 'postinitscripts'];

// One image, id 1, at the given path. No check runs: it is a stored row.
$seed = static function ($path = 'win10') use ($pdo) {
    $pdo->exec('DELETE FROM `images`');
    $pdo->exec('DELETE FROM `imageGroupAssoc`');
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`)'
        . " VALUES (1, 'Alone', ?, 1, 1, 1)"
    )->execute([$path]);
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
};
// Every path by image id, so a new row shows too.
$paths = static function () use ($pdo) {
    return $pdo->query('SELECT `imagePath` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_COLUMN);
};
$desc = static function () use ($pdo) {
    return (string)$pdo->query('SELECT `imageDesc` FROM `images` WHERE `imageID` = 1')->fetchColumn();
};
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

$refused = [];
foreach ($names as $name) {
    array_push($refused, $name, "/$name/", "//$name", "\\$name", ucfirst($name), strtoupper($name), "$name/x", "/$name//x/y");
}
foreach ($refused as $path) {
    $seed();
    $got = $save($new($path));
    $t->check("a new image at $path is refused ($got)", "400 $text" === $got && ['win10'] === $paths());
    $seed();
    $got = $save((new Image(1))->set('path', $path));
    $t->check("a change to $path is refused ($got)", "400 $text" === $got && ['win10'] === $paths());
}
foreach (['developer', 'dev2', 'win-dev', 'lab/dev', 'postinitscripts.old', 'ssl'] as $path) {
    $seed();
    $got = $save($new($path));
    $t->check("a new image at $path is allowed ($got)", '' === $got && ['win10', $path] === $paths());
}
$seed();
$got = $save($new(''));
$t->check("an empty path: the text is not the one of a reserved folder ($got)", '' !== $got && "400 $text" !== $got && ['win10'] === $paths());

// ------------------------------------------------- 2. a stored reserved path

foreach ($names as $name) {
    foreach ([$name, "$name/x"] as $path) {
        $seed($path);
        $got = $save((new Image(1))->set('description', 'changed'));
        $t->check("stored at $path: another change saves ($got)", '' === $got && 'changed' === $desc() && [$path] === $paths());
        $got = $save((new Image(1))->set('path', "/$path/"));
        $t->check("stored at $path: another spelling is refused ($got)", "400 $text" === $got && [$path] === $paths());
        $got = $save((new Image(1))->set('path', 'moved'));
        $t->check("stored at $path: a move out saves ($got)", '' === $got && ['moved'] === $paths());
    }
}

// -------------------------------------------------------------- 3. the API

$body = ['name' => 'New', 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'osID' => 1];
foreach ($names as $name) {
    foreach ([
        'create' => ['POST', '/fog/image', ['path' => $name] + $body],
        'create, v1' => ['POST', '/fog/api/v1/image', ['path' => "$name/x"] + $body],
        'edit' => ['PUT', '/fog/image/1', ['path' => $name]],
        'edit, v1' => ['PATCH', '/fog/api/v1/image/1', ['path' => "/$name/"]],
        'bulk edit' => ['PUT', '/fog/image/join', ['ids' => [1], 'path' => $name]],
    ] as $what => list($method, $uri, $send)) {
        $seed();
        $r = wsafeRequest(__FILE__, $db, $method, $uri, (string)json_encode($send));
        $t->check(
            "API $what, {$send['path']}: 400, and nothing is written: {$r['status']} " . substr($r['body'], 0, 300),
            400 === $r['status'] && false !== strpos(stripslashes($r['body']), $text) && ['win10'] === $paths()
        );
    }
}
$seed('dev');
$r = wsafeRequest(__FILE__, $db, 'PUT', '/fog/image/1', (string)json_encode(['path' => 'dev', 'description' => 'by API']));
$t->check(
    "API edit: the stored path sent back is accepted: {$r['status']} " . substr($r['body'], 0, 200),
    200 === $r['status'] && 'by API' === $desc() && ['dev'] === $paths()
);

// ------------------------------------------------- 4. the pages, the import

$post = ['image' => 'Alone', 'os' => 1, 'imagetype' => 1, 'imagepartitiontype' => 1, 'imagemanage' => 0];
foreach ($names as $name) {
    foreach ([$name, strtoupper($name), "$name/x"] as $path) {
        $seed();
        list($status, $error) = efdPost(IrpPage::class, 'image', 'image-general', ['path' => $path] + $post);
        $t->check("the edit page refuses $path ($status $error)", 400 === $status && $text === $error && ['win10'] === $paths());

        $seed();
        efdRequest('image', '', ['image' => 'New', 'path' => $path, 'storagegroup' => 1] + $post);
        $GLOBALS['sub'] = 'add';
        $status = 0;
        $error = '';
        try {
            (new IrpPage())->addPost();
        } catch (EfdSent $sent) {
            $status = $sent->status;
            $error = (string)($sent->body['error'] ?? '');
        }
        $t->check("New Image refuses $path ($status $error)", 400 === $status && $text === $error && ['win10'] === $paths());

        $seed();
        $fh = fopen('php://temp', 'r+');
        $row = ['name' => 'New', 'path' => $path, 'osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1];
        fputcsv($fh, array_keys($row), ',', '"', '');
        fputcsv($fh, array_values($row), ',', '"', '');
        rewind($fh);
        list(, $answer) = Route::importExportPage('image', 'import')->importText(stream_get_contents($fh), false);
        $answer = (string)json_encode($answer, JSON_UNESCAPED_SLASHES);
        $t->check("the import refuses the row with $path: $answer", false !== strpos($answer, $text) && ['win10'] === $paths());
    }
}
$seed('dev/x');
list($status, $error) = efdPost(IrpPage::class, 'image', 'image-general', ['path' => 'dev/x', 'description' => 'by page'] + $post);
$t->check("the edit page saves another change of an image stored at dev/x ($status $error)", $status < 300 && 'by page' === $desc() && ['dev/x'] === $paths());

$t->finish();
