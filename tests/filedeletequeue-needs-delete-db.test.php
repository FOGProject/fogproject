<?php
/**
 * A caller queues the delete of a file only with the delete permission of
 * what the file belongs to: image.delete or snapin.delete, by the row's type.
 *
 * FileDeleteQueue::save() holds the rule. The REST half drives the real
 * router; the model half drives the writes of core (Image::deleteFile(),
 * Snapin::deleteFile(), the FOGFileDeleter service).
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/filedeletequeue-needs-delete-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Items\FileDeleteQueue;
use FOG\Items\Image;
use FOG\Items\Snapin;
use FOG\Items\User;

require_once __DIR__ . '/lib/api-write-safety-db.php';

if ('1' === (string)getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP file delete queue needs delete: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/base-filter-input-array-fixture.php';
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
// The rows leave out columns that have no default. Object 5 is protected.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT IGNORE INTO `os` (`osID`, `osName`) VALUES (1, 'Linux')");
$pdo->exec("INSERT IGNORE INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT IGNORE INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'Everything', 'all')"
);
foreach (['imgfolder', 'folder', 'stored', 'else', 'guarded'] as $i => $path) {
    $id = $i + 1;
    $protected = 'guarded' === $path ? 1 : 0;
    $pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageProtect`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`) VALUES ($id, 'img$id', '$path', $protected, 1, 1, 1)");
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
    $pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`, `snapinProtect`) VALUES ($id, 'snap$id', '$path', $protected)");
    $pdo->exec("INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES ($id, 1, 1)");
}
$reset = static function () use ($pdo) {
    $pdo->exec('DELETE FROM `fileDeleteQueue`');
    $pdo->exec('DELETE FROM `auditLog`');
};
$seed = static function ($id, $type) use ($pdo) {
    $pdo->prepare(
        'INSERT INTO `fileDeleteQueue` (`fdqID`, `fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`)'
        . " VALUES (?, 'stored', ?, 1, 1)"
    )->execute([$id, $type]);
};
$rows = static function () use ($pdo) {
    return $pdo->query('SELECT `fdqPathType`, `fdqPathName` FROM `fileDeleteQueue` ORDER BY `fdqID`')
        ->fetchAll(\PDO::FETCH_NUM);
};
$denied = static function ($permission) use ($pdo) {
    $row = $pdo->prepare("SELECT COUNT(*) FROM `auditLog` WHERE `alType` = 'access.inline' AND `alPermission` = ?");
    $row->execute([$permission]);
    return (int)$row->fetchColumn();
};
$task = 'task.view,task.create,task.edit,task.delete';
$call = static function ($method, $path, $body, $perms) use ($db) {
    return wsafeRequest(__FILE__, $db, $method, '/fog/' . $path, json_encode($body), ['SNAP_PERMS' => $perms]);
};

// --- the REST routes ---------------------------------------------------------
foreach (['image' => 'snapin', 'snapin' => 'image'] as $type => $other) {
    // stateID: a create must send it (#3392).
    $body = ['path' => 'folder', 'pathtype' => $type, 'storagegroupID' => 1, 'stateID' => 1];
    $reset();
    $r = $call('POST', 'filedeletequeue', $body, "$task,$other.delete");
    $t->check(
        "POST of an $type path without $type.delete is 403, stores nothing and is audited, got " . $r['status'],
        403 === $r['status'] && [] === $rows() && 1 === $denied("$type.delete")
    );
    $r = $call('POST', 'filedeletequeue', $body, "$task,$type.delete");
    $t->check(
        "POST of an $type path with $type.delete is stored, got " . $r['status'],
        $r['status'] >= 200 && $r['status'] < 300 && [[ucfirst($type), 'folder']] === $rows()
    );
    // The guards of the object's own delete.
    $reset();
    $r = $call('POST', 'filedeletequeue', ['path' => 'guarded'] + $body, "$task,$type.delete");
    $t->check("POST of the path of a protected $type is 409, got " . $r['status'], 409 === $r['status'] && [] === $rows());
    foreach (['nothing', 'folder/part', './folder', 'FOLDER'] as $path) {
        $reset();
        $r = $call('POST', 'filedeletequeue', ['path' => $path] + $body, "$task,$type.delete");
        $t->check(
            "POST of '$path', the path of no $type, is 403 and is audited, got " . $r['status'],
            403 === $r['status'] && [] === $rows() && 1 === $denied('*')
        );
    }
    $r = $call('POST', 'filedeletequeue', ['path' => 'nothing'] + $body, '*');
    $t->check(
        "POST of the path of no $type with full access is stored, got " . $r['status'],
        $r['status'] >= 200 && $r['status'] < 300 && [[ucfirst($type), 'nothing']] === $rows()
    );
}
// Host 1 uses image 2 and is in site 3. The caller is in site 2.
$reset();
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 2)");
$pdo->exec("INSERT INTO `sites` (`siteID`, `siteName`) VALUES (2, 'A'), (3, 'B')");
$pdo->exec('INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (2, 1)');
$pdo->exec('INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES (3, 1)');
$body = ['path' => 'folder', 'pathtype' => 'image', 'storagegroupID' => 1, 'stateID' => 1];
$r = $call('POST', 'filedeletequeue', $body, "$task,image.delete");
$t->check('POST of an image that a host of another site uses is 409, got ' . $r['status'], 409 === $r['status'] && [] === $rows());
$r = $call('POST', 'filedeletequeue', ['path' => 'else'] + $body, "$task,image.delete");
$t->check(
    'POST of an image that no other site uses is stored, got ' . $r['status'],
    $r['status'] >= 200 && $r['status'] < 300 && 1 === count($rows())
);
foreach (['hosts', 'sites', 'siteUserMembers', 'siteHostMembers'] as $table) {
    $pdo->exec("DELETE FROM `$table`");
}
$reset();
$seed(5, 'Image');
$r = $call('PUT', 'filedeletequeue/5', ['path' => 'else'], "$task,snapin.delete");
$t->check(
    'PUT of an image row without image.delete is 403, got ' . $r['status'],
    403 === $r['status'] && [['Image', 'stored']] === $rows()
);
$r = $call('PUT', 'filedeletequeue/5', ['path' => 'else', 'pathtype' => 'snapin'], "$task,snapin.delete");
$t->check(
    'PUT that changes the type is judged by the stored type too, got ' . $r['status'],
    403 === $r['status'] && [['Image', 'stored']] === $rows()
);
$r = $call('PUT', 'filedeletequeue/5', ['path' => 'else'], "$task,image.delete");
$t->check(
    'PUT of an image row with image.delete is stored, got ' . $r['status'],
    200 === $r['status'] && [['Image', 'else']] === $rows()
);
$r = $call('PUT', 'filedeletequeue/5', ['path' => 'guarded'], "$task,image.delete");
$t->check('PUT of the path of a protected image is 409, got ' . $r['status'], 409 === $r['status'] && [['Image', 'else']] === $rows());
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathName` = 'guarded'");
$r = $call('PUT', 'filedeletequeue/5', ['path' => 'else'], "$task,image.delete");
$t->check('PUT judges the stored path too, got ' . $r['status'], 409 === $r['status'] && [['Image', 'guarded']] === $rows());
// The image of the row is gone.
$pdo->exec("UPDATE `fileDeleteQueue` SET `fdqPathName` = 'gone'");
$r = $call('PUT', 'filedeletequeue/5', ['stateID' => 5], "$task,image.delete");
$t->check('PUT of a row whose image is gone needs full access, got ' . $r['status'], 403 === $r['status']);
$r = $call('DELETE', 'filedeletequeue/5/cancel', [], "$task,task.task");
$t->check(
    'the cancel route cancels that row, got ' . $r['status'],
    200 === $r['status'] && 5 === (int)$pdo->query('SELECT `fdqState` FROM `fileDeleteQueue`')->fetchColumn()
);
$reset();
$seed(5, 'Image');
$seed(6, 'Snapin');
$r = $call('PUT', 'filedeletequeue/join', ['ids' => [5, 6], 'path' => 'else'], "$task,image.delete");
$t->check(
    'a bulk edit with one row out of reach changes none and keeps its audit row, got ' . $r['status'],
    403 === $r['status'] && [['Image', 'stored'], ['Snapin', 'stored']] === $rows() && 1 === $denied('snapin.delete')
);

// --- the model, as core calls it ---------------------------------------------
FogTestHarness::boot('filedeletequeue-needs-delete-db');
$bound = wsafePdo($db);
$bound->setAttribute(\PDO::ATTR_EMULATE_PREPARES, false);
$bound->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
efdBind($bound, $db);
$as = static function ($perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $perms)]);
};
$code = static function (callable $save) {
    try {
        $save();
    } catch (\Exception $e) {
        return (int)$e->getCode();
    }
    return 0;
};
$image = static function () {
    (new Image(1))->deleteFile();
};
$snapin = static function () {
    (new Snapin(1))->deleteFile();
};
$reset();
$as('image.delete');
$got = $code($image);
$t->check(
    "an image delete queues its folder, and the copies a capture kept beside it (#3494), for an image.delete holder, got $got",
    0 === $got && [['Image', 'imgfolder'], ['Image', 'imgfolder.movetmp'], ['Image', 'imgfolder.movetmp.old']] === $rows()
);
// The column holds 255 characters. A longer name would be cut, and could name
// another folder: a kept copy with such a name is not queued, and an image with
// such a path is refused. 247 + 8 fits, 247 + 12 does not (#3494).
// A server that is not strict cuts without an error, a strict one refuses the
// row after the image is gone. $bound is the connection of the model.
$bound->exec("SET SESSION sql_mode = ''");
foreach ([247 => 2, 248 => 1, 243 => 3, 255 => 1] as $length => $want) {
    $reset();
    $long = str_repeat('é', $length);
    $pdo->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = 1')->execute([$long]);
    $got = $code($image);
    $t->check(
        "an image path of $length characters: $want rows, each whole, got " . count($rows()),
        0 === $got && array_slice(
            [['Image', $long], ['Image', $long . '.movetmp'], ['Image', $long . '.movetmp.old']],
            0,
            $want
        ) === $rows()
    );
}
$reset();
$pdo->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = 1')->execute([str_repeat('é', 256)]);
$refused = '';
try {
    $image();
} catch (\Exception $e) {
    $refused = $e->getMessage();
}
$t->check(
    "an image path of 256 characters: the delete is refused with a reason, and nothing is queued (got '$refused')",
    false !== strpos($refused, 'The path is too long') && [] === $rows()
        && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `images` WHERE `imageID` = 1')->fetchColumn()
);
$pdo->exec("UPDATE `images` SET `imagePath` = 'imgfolder' WHERE `imageID` = 1");
$reset();
$code($image);
$as('snapin.delete');
$got = $code($snapin);
$t->check("a snapin delete queues its file for a snapin.delete holder, got $got", 0 === $got && 4 === count($rows()));

$odd = static function () {
    (new FileDeleteQueue())->set('path', 'x')->set('pathtype', 'other')->set('storagegroupID', 1)->save();
};
$as('image.delete,snapin.delete,task.create');
$got = $code($odd);
$t->check("an unknown type needs full access, got $got", 403 === $got && 1 === $denied('*'));

// The mass delete with "and file", and a snapin file that a new one replaces,
// queue through FileDeleteQueueManager::insertBatch(). Neither asks for more
// than the page's own permission,
// and neither needs task.create.
class FdqImagePage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}
class FdqSnapinPage extends \FOG\Pages\SnapinManagement
{
    use EfdPageStub;
}
FogTestHarness::setStatic('Route', '_rethrowDepth', 1);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_csrf_token'] = 'fdq-token';
$_SERVER['HTTP_X_CSRF_TOKEN'] = 'fdq-token';
$reset();
$as('image.view,image.delete');
efdRequest('image', '', ['andFile' => '1']);
$GLOBALS['filter_input_array_fixture'] = ['remitems' => ['3', '4']];
$_POST = ['andFile' => '1', 'remitems' => ['3', '4']];
$status = 0;
try {
    (new FdqImagePage())->deletemulti();
} catch (EfdSent $sent) {
    $status = $sent->status;
}
$t->check(
    "a mass delete of images queues their folders for an image.delete holder, got $status",
    200 === $status
    && [
        ['Image', 'stored'], ['Image', 'stored.movetmp'], ['Image', 'stored.movetmp.old'],
        ['Image', 'else'], ['Image', 'else.movetmp'], ['Image', 'else.movetmp.old'],
    ] === $rows()
    && 0 === (int)$pdo->query('SELECT COUNT(*) FROM `images` WHERE `imageID` IN (3, 4)')->fetchColumn()
);
$reset();
$as('snapin.view,snapin.edit');
FogTestHarness::setStatic('FOGBase', 'FOGSSH', new class {
    public function __call($name, $args)
    {
        return true;
    }
});
efdRequest('snapin', '', []);
$page = new FdqSnapinPage();
$class = new \ReflectionClass(\FOG\Pages\SnapinManagement::class);
$pending = $class->getProperty('_pendingSnapinFile');
$pending->setAccessible(true);
$pending->setValue(
    $page,
    ['tmp' => '/t', 'dest' => '/d', 'old' => null, 'nameChanged' => true, 'oldfile' => 'replaced.exe', 'storagegroups' => [1]]
);
$finish = $class->getMethod('_finishSnapinUpload');
$finish->setAccessible(true);
$finish->invoke($page);
$t->check('a replaced snapin file is queued for a snapin.edit holder', [['Snapin', 'replaced.exe']] === $rows());

FogTestHarness::setStatic('FOGBase', 'FOGUser', new User(0));
$got = $code(static function () use ($pdo) {
    $id = (int)$pdo->query('SELECT MIN(`fdqID`) FROM `fileDeleteQueue`')->fetchColumn();
    (new FileDeleteQueue($id))->set('stateID', 3)->save();
});
$t->check(
    "the service, with no user, still moves a row on, got $got",
    0 === $got && 1 === (int)$pdo->query('SELECT COUNT(*) FROM `fileDeleteQueue` WHERE `fdqState` = 3')->fetchColumn()
);

$t->finish();
