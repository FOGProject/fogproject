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
$t = new FogChecks();
$db = wsafeSetup();
$pdo = wsafePdo($db);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'default')");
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
    $body = ['path' => 'folder', 'pathtype' => $type, 'storagegroupID' => 1];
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
$reset();
$seed(5, 'Image');
$seed(6, 'Snapin');
$r = $call('PUT', 'filedeletequeue/join', ['ids' => [5, 6], 'path' => 'else'], "$task,image.delete");
$t->check(
    'a bulk edit with one row out of reach changes none and keeps its audit row, got ' . $r['status'],
    403 === $r['status'] && [['Image', 'stored'], ['Snapin', 'stored']] === $rows() && 1 === $denied('snapin.delete')
);

// --- the model, as core calls it ---------------------------------------------
// The rows leave out columns that have no default.
$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (1, 'img', 'imgfolder')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
$pdo->exec("INSERT INTO `snapins` (`sID`, `sName`, `sFilePath`) VALUES (1, 'snap', 'file.exe')");
$pdo->exec('INSERT INTO `snapinGroupAssoc` (`sgaSnapinID`, `sgaStorageGroupID`, `sgaPrimary`) VALUES (1, 1, 1)');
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
$t->check("an image delete queues its folder for an image.delete holder, got $got", 0 === $got && [['Image', 'imgfolder']] === $rows());
$as('snapin.delete');
$got = $code($snapin);
$t->check("a snapin delete queues its file for a snapin.delete holder, got $got", 0 === $got && 2 === count($rows()));

$odd = static function () {
    (new FileDeleteQueue())->set('path', 'x')->set('pathtype', 'other')->set('storagegroupID', 1)->save();
};
$as('image.delete,snapin.delete,task.create');
$got = $code($odd);
$t->check("an unknown type needs full access, got $got", 403 === $got && 1 === $denied('*'));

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
