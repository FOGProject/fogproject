<?php
/**
 * A delete finds an image that uses the folder through another node, by the ID
 * of the image store (#4177).
 *
 * THE RISK. Two nodes with other addresses can mount one NAS, one of them
 * deeper than the other. Then "win" on one node is "images/win" on the other,
 * and no path in the database shows it. A delete that misses this removes the
 * files of a live image. And a check that keeps too much stops every delete.
 *
 * The real FileDeleter::deleteOnNode() and ImageEngineChange run against a real
 * database and a real sshd (tests/lib/store-sshd-rig.php). The nodes have
 * addresses of their own, and each address is that sshd. One store at two
 * depths is a folder and a link to it.
 *
 * Node 1 (group 1) has the store nas. Node 2 (group 2) has the store
 * mount/images, which is a link to nas/images. Node 3 (group 3) is a separate
 * one.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), ext-ssh2 and sshd. A
 * run without them prints SKIP, but no sshd or ext-ssh2 fails in CI. Its
 * scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-user-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store user DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Exception\StoreUnread;
use FOG\Items\Image;
use FOG\Items\StorageNode;
use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;
use FOG\Util\ImageEngineChange;
use FOG\Util\ImageEngineJob;
use FOG\Util\StoreId;
use FOG\Util\StoreNodes;
use FOG\Util\StorePlaces;
use FOG\Util\StoreUser;

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
$pdo = efdBoot('store-user');
require_once __DIR__ . '/lib/store-sshd-rig.php';
[$work, $port, $user] = storeSshdStart('store user DB');
StoreId::$waitMicroseconds = 20000;
NodeWrites::useForTest(null, false);
// A node that is off makes FOGSSH::connect() write a notice.
error_reporting(E_ALL & ~E_USER_NOTICE);
ini_set('error_log', "$work/php.log");
$t = new FogChecks();

$pdo->exec("SET SESSION sql_mode = ''");
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3')");
$shared = new StoreIdSsh();
FogTestHarness::setStatic('FOGBase', 'FOGSSH', $shared);
$log = "$work/deleter.log";
FogTestHarness::setStatic('FOGService', 'log', $log);
$closed = storeSshdClosedPort();

const NAS = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const INNER = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
const APART = 'cccccccccccccccccccccccccccccccc';
const NOWHERE = 'dddddddddddddddddddddddddddddddd';

$disk = "$work/disk";
/**
 * Makes a folder a store: .mntcheck, and .fog-store-id with a text. None for
 * null. An ID has its copy beside it, and the dev folder has a .mntcheck too.
 */
$mark = static function (string $folder, ?string $text) use ($disk): void {
    @mkdir("$disk/$folder/dev", 0700, true);
    touch("$disk/$folder/.mntcheck");
    touch("$disk/$folder/dev/.mntcheck");
    @unlink("$disk/$folder/.fog-store-id");
    if (null !== $text) {
        file_put_contents("$disk/$folder/.fog-store-id", $text);
        if (StoreId::isId($text)) {
            file_put_contents("$disk/$folder/.fog-store-id.copy", $text);
        }
    }
};
/** Takes both files away, as for a disk that is not mounted. */
$unmark = static function (string $folder) use ($disk): void {
    unlink("$disk/$folder/.mntcheck");
    unlink("$disk/$folder/.fog-store-id");
};
/** Makes a folder with an image file. */
$files = static function (string ...$folders) use ($disk): void {
    foreach ($folders as $folder) {
        @mkdir("$disk/$folder", 0700, true);
        file_put_contents("$disk/$folder/d1p1.img", 'data');
    }
};
/** Adds a node, ID as its group and the last number of its address. */
$addNode = static function (int $id, string $path, int $sshport, int $enabled = 1) use ($pdo, $disk, $user): void {
    $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmSnapinPath`, `ngmIsEnabled`, `ngmHostname`, `ngmUser`, `ngmPass`, `ngmSshPort`)'
        . " VALUES (?, ?, ?, '1', ?, ?, '/snapins', ?, ?, ?, 'p', ?)"
    )->execute([$id, "node$id", $id, "$disk/$path", "$disk/$path", (string)$enabled, "10.9.0.$id", $user, $sshport]);
};
/** Adds an image, in the groups or in none. */
$addImage = static function (int $id, string $path, int ...$groups) use ($pdo): void {
    $pdo->prepare('INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (?, ?, ?)')
        ->execute([$id, "image$id", $path]);
    foreach ($groups as $group) {
        $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, $group, 1)");
    }
};
/** Puts the three nodes back, with no image. */
$reset = static function () use ($pdo, $disk, $mark, $addNode, $port): void {
    exec('chmod -R u+rwX ' . escapeshellarg($disk) . ' 2>/dev/null; rm -rf ' . escapeshellarg($disk));
    foreach ([
        'nfsGroupMembers', 'storageNodePaths', 'images', 'imageGroupAssoc', 'imageOnNode', 'deletedObjects', 'imageStorePlaces'
    ] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    StoreUser::clear();
    StoreIdSsh::forget();
    StoreIdSsh::$refuse = [];
    StoreIdSsh::$onSignIn = null;
    $mark('nas', NAS);
    $mark('nas/images', INNER);
    $mark('apart', APART);
    mkdir("$disk/mount");
    symlink("$disk/nas/images", "$disk/mount/images");
    foreach ([1 => ['nas', NAS], 2 => ['mount/images', INNER], 3 => ['apart', APART]] as $id => list($path, $storeID)) {
        $addNode($id, $path, $port);
        StorePlaces::store($id, "$disk/$path", $storeID);
    }
};
/** Deletes a folder on a node, as the service does. $address: the one that the service read, when it is an old one. */
$delete = static function (int $nodeID, string $path, int $except = 0, string $address = '') use ($pdo, $log): array {
    $row = $pdo->query("SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = $nodeID")->fetch(\PDO::FETCH_ASSOC);
    file_put_contents($log, '');
    $binNeeds = [];
    return FileDeleter::deleteOnNode('Image', $path, (int)$row['ngmGroupID'], (object)[
        'id' => $nodeID, 'name' => $row['ngmMemberName'], 'ip' => $address ?: $row['ngmHostname'], 'user' => $row['ngmUser'],
        'pass' => $row['ngmPass'], 'ftppath' => $row['ngmFTPPath'], 'snapinpath' => $row['ngmSnapinPath'],
        'sshport' => $row['ngmSshPort']
    ], $binNeeds, $except);
};
/** What the engine preview says about a folder on a node: 'image', 'deleted', '' or 'unknown'. */
$preview = static function (int $nodeID, string $path): string {
    $binNeeds = [];
    $Node = new StorageNode($nodeID);
    $root = (string)$Node->get('ftppath');
    try {
        return ImageEngineChange::userOf(new Image(0), $Node, $root, "$root/$path", $binNeeds, true);
    } catch (\DomainException $e) {
        return 'unknown ' . $e->getCode();
    }
};
/** The probe files of StoreId::isShared() that are left. */
$probes = static function () use ($disk): array {
    exec('find ' . escapeshellarg($disk) . " -name '.fogstore-*'", $found);
    return $found;
};
$isThere = static function (string $folder) use ($disk): bool {
    clearstatcache();
    return is_file("$disk/$folder/d1p1.img");
};
/** The folder is still there, for this reason. */
$stays = static function (string $label, array $out, string $folder, string $result, bool $retry, string $says) use ($t, $isThere): void {
    $t->check(
        "$label: the files stay (" . json_encode($out) . ')',
        $isThere($folder) && $result === $out['result'] && $retry === $out['retry'] && !$out['touched']
            && false !== strpos($out['text'], $says)
    );
};
$goes = static function (string $label, array $out, string $folder) use ($t, $isThere): void {
    $t->check("$label: deleted (" . json_encode($out) . ')', !$isThere($folder) && FileDeleter::DELETED === $out['result']);
};

// ---- one share at two depths ---------------------------------------------------
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
// Only a probe file can tell this from a copied ID, and a preview writes none.
$t->check('preview: "win" on the inner store', 'unknown 1' === $preview(2, 'win'));
$stays('"win" on the inner store, needed as "images/win"', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5) still uses it');
$reset();
$files('nas/images/win');
$addImage(5, 'win', 2);
$t->check('preview: "images/win" on the outer store', 'image' === $preview(1, 'images/win'));
$stays('"images/win" on the outer store, needed as "win"', $delete(1, 'images/win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5) still uses it');
$t->check('a kept copy with no ID too', 'image' === $preview(1, 'images/WIN.movetmp'));
$files('nas/images/other');
$t->check('preview: another folder in the inner store', '' === $preview(1, 'images/other'));
$goes('another folder in the inner store', $delete(1, 'images/other'), 'nas/images/other');

// ---- an image whose folder is the root of the store ------------------------------
$reset();
$files('nas/images/win');
$addImage(5, 'images', 1);
// Only the job looks for this: it needs the folder of each image on each node.
$t->check('the preview leaves this one to the job', '' === $preview(2, 'win'));
$stays('an image has the whole inner store as its folder', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- the folder is the root of the smaller store, or holds it --------------------
$reset();
$files('nas/images/win');
$addImage(5, 'win', 2);
$t->check('preview: the root of the smaller store', 'image' === $preview(1, 'images'));
$stays('the root of the smaller store', $delete(1, 'images'), 'nas/images/win', FileDeleter::USED, true, "it holds the image store $disk/mount/images of the storage node node2");
$reset();
rename("$disk/nas/images", "$disk/images");
mkdir("$disk/nas/old");
rename("$disk/images", "$disk/nas/old/images");
unlink("$disk/mount/images");
symlink("$disk/nas/old/images", "$disk/mount/images");
$files('nas/old/images/win');
$stays('a folder around the smaller store', $delete(1, 'old'), 'nas/old/images/win', FileDeleter::USED, true, 'it holds the image store');

// ---- an ID that a client planted, and one with no place ---------------------------
foreach ([NAS, INNER, APART] as $planted) {
    $reset();
    $files('nas/gone/sub');
    $mark('nas/gone', $planted);
    $mark('nas/gone/sub', $planted);
    $goes("a planted ID ($planted) keeps nothing", $delete(1, 'gone'), 'nas/gone/sub');
    $t->check('and no probe file stays', [] === $probes());
}
$reset();
$files('nas/gone');
$mark('nas/gone', APART);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
$stays('a planted ID, and the node of that store is off', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');
$reset();
$files('nas/gone');
$mark('nas/gone', APART);
rename("$disk/apart", "$disk/away");
$stays('a planted ID, and that store is not there', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');

// ---- the smaller store has another folder name on its node -------------------------
$reset();
$files('nas/images/win');
symlink("$disk/nas/images", "$disk/mount/x");
$pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmRootPath` = ?, `ngmFTPPath` = ? WHERE `ngmID` = 2')->execute(["$disk/mount/x", "$disk/mount/x"]);
$pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
StorePlaces::store(2, "$disk/mount/x", INNER);
$t->check('preview: nobody can tell', 'unknown 2' === $preview(1, 'images'));
$t->check('and the preview wrote nothing', [] === StoreIdSsh::$probes);
$stays('the smaller store has another name', $delete(1, 'images'), 'nas/images/win', FileDeleter::USED, true, "it holds the image store $disk/mount/x of the storage node node2");
$t->check('the delete wrote a probe file, and took it away', 1 === count(StoreIdSsh::$probes) && [] === $probes());
$binNeeds = [];
$Node = new StorageNode(1);
$text = '';
try {
    ImageEngineChange::userOf(new Image(0), $Node, "$disk/nas", "$disk/nas/images", $binNeeds, true);
} catch (\DomainException $e) {
    $text = FogTestHarness::callStatic(ImageEngineChange::class, '_unsure', ['node1', "$disk/nas/images", $e])['what'];
}
$t->check(
    "the preview says which folder has the ID, and names no other node: $text",
    false !== strpos($text, "$disk/nas/images") && false !== strpos($text, 'delete the .fog-store-id file')
        && false === strpos($text, '.mntcheck') && false === strpos($text, 'node2')
        && false === strpos($text, 'same machine')
);
$reset();
$files('nas/a/gone');
$mark('nas/a', NOWHERE);
$mark('nas/a/gone', NOWHERE);
$goes('an ID with no place keeps nothing', $delete(1, 'a/gone'), 'nas/a/gone');
foreach (['nas/a', 'nas/a/gone'] as $folder) {
    $t->check(
        "and the log names $folder once",
        1 === substr_count((string)file_get_contents("$work/php.log"), "The folder $disk/$folder on the storage node node1 has the ID")
    );
}
foreach (['no ID in this text', '', null] as $text) {
    $reset();
    $files('nas/a/gone');
    $mark('nas/a', $text);
    $goes('a .fog-store-id with ' . json_encode($text) . ' keeps nothing', $delete(1, 'a/gone'), 'nas/a/gone');
}
if (0 !== posix_geteuid()) {
    $reset();
    $files('nas/a/gone');
    $mark('nas/a', INNER);
    chmod("$disk/nas/a/.fog-store-id", 0);
    $stays('an ID file above it that cannot be read', $delete(1, 'a/gone'), 'nas/a/gone', FileDeleter::FAILED, true, 'node1');
}

// ---- a node that does not answer --------------------------------------------------
$reset();
$files('nas/images/win');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
$addImage(6, 'x/win', 3);
$t->check('preview: a silent node with an image that can need it', 'unknown 3' === $preview(2, 'win'));
$stays('a silent node with an image that can need it', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
$goes('but not for a folder that it cannot need', (static function () use ($files, $delete): array {
    $files('nas/images/linux');
    return $delete(2, 'linux');
})(), 'nas/images/linux');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $port WHERE `ngmID` = 3");
StoreUser::clear();
$goes('the node answers again, and its files are others', $delete(2, 'win'), 'nas/images/win');
$reset();
$files('nas/images/win');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
$addImage(6, 'office', 3);
$goes('a silent node with only other images', $delete(2, 'win'), 'nas/images/win');
$t->check(
    'and the log names the silent node',
    false !== strpos((string)file_get_contents("$work/php.log"), 'The storage node node3 does not say which image store')
);
// Its disk is not mounted: the folder of the image is not there to ask.
$reset();
$files('nas/images/win');
$unmark('apart');
$addImage(6, 'x/win', 3);
$stays('the disk of the other node is not mounted', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
// The node of the folder answers the delete, but not the check.
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
StoreIdSsh::$refuse = ['10.9.0.2'];
$stays('the check gets no session to the node itself', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node2');

// ---- what the preview may name ------------------------------------------------------
$unsure = static function (array $permissions) use ($reset, $files, $pdo, $closed, $addImage): string {
    $reset();
    $files('nas/images/win');
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
    $addImage(6, 'x/win', 3);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $permissions]);
    $binNeeds = [];
    $Node = new StorageNode(2);
    $root = (string)$Node->get('ftppath');
    try {
        ImageEngineChange::userOf(new Image(0), $Node, $root, "$root/win", $binNeeds, true);
        return '';
    } catch (\DomainException $e) {
        return FogTestHarness::callStatic(ImageEngineChange::class, '_unsure', ['node2', "$root/win", $e])['what'];
    } finally {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
    }
};
$text = $unsure(['*']);
$t->check("the preview names the silent node: $text", false !== strpos($text, 'node3') && false === strpos($text, 'same machine'));
$text = $unsure(['image.view']);
$t->check(
    "but not to a user who may not see it: $text",
    '' !== $text && false === strpos($text, 'node3') && false !== strpos($text, 'you cannot see')
);

// ---- an engine job ------------------------------------------------------------------
$reset();
$files('nas/win');
$addImage(5, 'win', 1);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 1');
$goes('an engine job on a server with one node', $delete(1, 'win', 5), 'nas/win');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
$goes('the image of the job does not count through another node either', $delete(2, 'win', 5), 'nas/images/win');

// ---- a store with no ID ----------------------------------------------------------------
foreach (['an empty file' => '', 'no ID file' => null, 'neither file' => false] as $label => $have) {
    $reset();
    $files('nas/images/win');
    $addImage(5, 'images/win', 1);
    false === $have ? $unmark('nas/images') : $mark('nas/images', $have);
    $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
    $goes("a store that never had an ID, with $label: the answer of today", $delete(2, 'win'), 'nas/images/win');
}
// The store had an ID, and it does not show it now. Damaged, or a new store:
// only a folder with another ID is surely another store.
foreach (['an empty file' => '', 'no ID file' => null, 'neither file' => false, 'other text' => 'text'] as $label => $have) {
    $damage = static function () use ($reset, $files, $mark, $unmark, $have): void {
        $reset();
        $files('nas/images/win');
        false === $have ? $unmark('nas/images') : $mark('nas/images', $have);
    };
    $damage();
    $addImage(5, 'images/win', 1);
    $t->check("preview: a store that had an ID, with $label", 'unknown ' === substr($preview(2, 'win'), 0, 8));
    $stays("a store that had an ID, with $label", $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'cannot read which image store');
    $damage();
    $addImage(5, 'images/live', 1);
    $addImage(6, 'office', 3);
    $addImage(7, 'x/win', 2);
    $goes("a store that had an ID, with $label, and only other images", $delete(2, 'win'), 'nas/images/win');
    $damage();
    $mark('apart/x', NOWHERE);
    $addImage(6, 'x/win', 3);
    $goes("a store that had an ID, with $label, and an image in a store with another ID", $delete(2, 'win'), 'nas/images/win');
    $damage();
    $mark('apart', '');
    $addImage(6, 'x/win', 3);
    $stays("a store that had an ID, with $label, and a node that does not show its ID", $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'cannot read which image store');
}
// The other node still shows the ID that this one had.
$reset();
$files('nas/images/win', 'apart/foo/win');
$mark('nas/images', '');
$mark('apart/foo', INNER);
$addImage(5, 'foo/win', 3);
$stays('another node shows the ID that this store had', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
$pdo->exec('DELETE FROM `imageStorePlaces`');
$goes('no store has an ID yet: the answer of today', $delete(2, 'win'), 'nas/images/win');
$t->check('and no sign-in for it', [] === StoreIdSsh::$signIns);

// ---- an image that comes in between ---------------------------------------------------------
$reset();
$files('nas/images/win');
$addImage(6, 'office', 3);
// At the second sign-in, to node 3: the check has read the images by then.
$late = static function () use ($addImage): void {
    StoreIdSsh::$onSignIn = static function () use ($addImage): void {
        $addImage(5, 'win', 2);
    };
};
StoreIdSsh::$onSignIn = $late;
$stays('an image made after the first look', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- Recently Deleted --------------------------------------------------------------------------
$reset();
$files('nas/images/win');
binImage($pdo, 9, 'binned', 'images/win', 1);
$t->check('preview: an image in Recently Deleted', 'unknown 1' === $preview(2, 'win'));
$stays('an image in Recently Deleted, inner store', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, true, 'image binned (id 9) in Recently Deleted');
$reset();
$files('nas/images/win');
binImage($pdo, 9, 'binned', 'win', 2);
$stays('an image in Recently Deleted, outer store', $delete(1, 'images/win'), 'nas/images/win', FileDeleter::USED, true, 'image binned (id 9) in Recently Deleted');

// ---- where an image can have files ------------------------------------------------------------
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 3);
$goes('an image of a separate node', $delete(2, 'win'), 'nas/images/win');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 3);
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (5, 1, 1)');
$stays('an image that is assigned to a node of another group', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win');
$stays('an image with no group is on the lowest one', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '0' WHERE `ngmID` = 1");
$stays('a disabled node counts', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 3);
$pdo->prepare('INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (3, ?, ?)')->execute(["$disk/nas", "$disk/nas"]);
$stays('a pool of a node counts', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- the shared session ----------------------------------------------------------------------------
$reset();
$files('nas/images/win');
$addImage(5, 'images/win', 1);
$shared->__set('host', '10.9.0.2');
$shared->connect('', $port);
$used = $preview(2, 'win');
$t->check(
    'the shared session is still open, on its own node',
    'unknown 1' === $used && '10.9.0.2' === $shared->address() && false !== @$shared->sftp_stat("$disk/mount/images/win")
);
$shared->disconnect();

// ---- the cache of a pass ---------------------------------------------------------------------------
$reset();
$paths = [];
for ($i = 1; $i <= 10; $i++) {
    $files($paths[] = "nas/images/old$i");
}
foreach ([1 => 'nas/images/live', 2 => 'nas/images/new', 3 => 'apart/office'] as $group => $path) {
    $files($path);
    $addImage(10 + $group, [1 => 'images/live', 2 => 'new', 3 => 'office'][$group], $group);
}
$results = [];
foreach ($paths as $path) {
    $results[] = $delete(2, basename($path))['result'];
}
$signIns = StoreIdSsh::$signIns;
sort($signIns);
$t->check('ten deletes: ' . json_encode($results), array_fill(0, 10, FileDeleter::DELETED) === $results);
$t->check('ten deletes make one sign-in for each node: ' . json_encode($signIns), ['10.9.0.1', '10.9.0.2', '10.9.0.3'] === $signIns);
$files('nas/images/more');
StoreUser::clear();
$delete(2, 'more');
$t->check('a new pass signs in again', 6 === count(StoreIdSsh::$signIns));

// A session that the node closed is opened again.
$files('nas/images/late');
foreach (FogTestHarness::getStatic(StoreNodes::class, '_sessions') as $sessions) {
    foreach ($sessions as $ssh) {
        $ssh->disconnect();
    }
}
$goes('after the node closed the sessions', $delete(2, 'late'), 'nas/images/late');

// A hit is read again: the folder of the image is another store since.
$reset();
symlink("$disk/nas/images", "$disk/apart/images");
$files('nas/images/win');
$addImage(5, 'images/win', 3);
$stays('the image is on the same store', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
unlink("$disk/apart/images");
$mark('apart/images', APART);
$goes('it is on another store now, in the same pass', $delete(2, 'win'), 'nas/images/win');

// ---- a folder that is too large to look through --------------------------------------------------------
$reset();
$files('nas/deep/1/2/3/4/5');
$stays('more than 4 levels', $delete(1, 'deep'), 'nas/deep/1/2/3/4/5', FileDeleter::USED, false, 'too many folders');
$reset();
$files('nas/deep/1/2/3/4');
$goes('4 levels', $delete(1, 'deep'), 'nas/deep/1/2/3/4');
$reset();
for ($i = 0; $i < 1000; $i++) {
    mkdir("$disk/nas/wide/$i", 0700, true);
}
$files('nas/wide/0');
$stays('more than 1000 folders', $delete(1, 'wide'), 'nas/wide/0', FileDeleter::USED, false, 'too many folders');

// ---- a mount that is missing is not "another store" ------------------------------------------------------
// Rule b): node 2 has the store under another name, and it is not mounted now.
foreach (['neither file' => false, 'no ID file' => null, 'an empty ID file' => '', 'another ID' => NOWHERE] as $label => $have) {
    $reset();
    $files('nas/images/win');
    mkdir("$disk/mount/x");
    $pdo->prepare('UPDATE `nfsGroupMembers` SET `ngmRootPath` = ?, `ngmFTPPath` = ? WHERE `ngmID` = 2')->execute(["$disk/mount/x", "$disk/mount/x"]);
    $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
    StorePlaces::store(2, "$disk/mount/x", INNER);
    if (false !== $have) {
        $mark('mount/x', $have);
    }
    $stays("the known place of the ID has $label now", $delete(1, 'images'), 'nas/images/win', FileDeleter::FAILED, true, 'node2');
}
foreach (['the known place' => 'apart', 'the folder' => 'nas/gone'] as $label => $lost) {
    $reset();
    $files('nas/gone');
    $mark('nas/gone', APART);
    StoreIdSsh::$onProbe = static function () use ($unmark, $lost): void {
        $unmark($lost);
    };
    $stays("the disk of $label goes during the probe", $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');
}
$reset();
$files('nas/gone');
$mark('nas/gone', APART);
$unmark('apart');
StoreIdSsh::$onProbe = static function () use ($mark): void {
    $mark('apart', APART);
};
// With a second place, so there is a probe at all.
$mark('m4', APART);
$addNode(4, 'm4', $port);
StorePlaces::store(4, "$disk/m4", APART);
$stays('the disk of the known place comes back during the probe', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');
// The disk of node 3 was away when this pass read the folder, and is back.
$reset();
$files('nas/images/win');
$unmark('apart');
$addImage(6, 'x/win', 3);
StoreNodes::look(3, "$disk/apart/x");
$mark('apart', APART);
symlink("$disk/nas/images", "$disk/apart/x");
$stays('an old answer of a disk that was away', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image6 (id 6)');
// Rule c): the root of node 3 had an ID, and the folder of the image is not there.
foreach (['is empty' => '', 'is not there' => null, 'has other text' => 'text', 'has another ID' => NOWHERE] as $label => $have) {
    $reset();
    $files('nas/images/win');
    $mark('apart', $have);
    $addImage(6, 'x/win', 3);
    $stays("the ID file of the other node $label now", $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
}
if (0 !== posix_geteuid()) {
    $reset();
    $files('nas/images/win');
    chmod("$disk/apart/.fog-store-id", 0);
    $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 3');
    $addImage(6, 'x/win', 3);
    $stays('the ID file of the other node cannot be read', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
    // The node of the folder answers, but its own ID file does not.
    $reset();
    $files('nas/images/win');
    $addImage(5, 'images/win', 1);
    chmod("$disk/nas/images/.fog-store-id", 0);
    $stays('the ID file of the store itself cannot be read', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node2');
}
// Rule a): a pool of the node around the folder had an ID.
$reset();
$files('nas/images/win');
$addImage(5, 'win', 2);
StorePlaces::store(1, "$disk/nas/images", INNER);
$mark('nas/images', '');
$stays('a pool around the folder has an empty ID file now', $delete(1, 'images/win'), 'nas/images/win', FileDeleter::FAILED, true, 'node1');

// ---- the store around the folder, at another depth on a third node ----------------------------------------
foreach (['has a place' => true, 'has no place' => false] as $label => $isKnown) {
    $reset();
    rename("$disk/nas/images", "$disk/nas/bar");
    unlink("$disk/mount/images");
    symlink("$disk/nas/bar", "$disk/mount/images");
    symlink("$disk/nas/bar", "$disk/apart/foo");
    $files('nas/bar/win');
    $addImage(5, 'foo/win', 3);
    if (!$isKnown) {
        // The foreign key does this on a real server.
        $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
        $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2');
    }
    $stays("an inner store that $label", $delete(1, 'bar/win'), 'nas/bar/win', FileDeleter::USED, false, 'image image5 (id 5)');
}
// The folder is that store, or holds it, and FOG has no place for the ID.
foreach (['bar' => 'nas/bar', 'old' => 'nas/old/bar'] as $folder => $at) {
    foreach (['foo/win', 'foo'] as $image) {
        $reset();
        @mkdir(dirname("$disk/$at"));
        rename("$disk/nas/images", "$disk/$at");
        symlink("$disk/$at", "$disk/apart/foo");
        // The foreign key does this on a real server.
        $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
        $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 2');
        $files("$at/win");
        $addImage(5, $image, 3);
        $t->check("preview: \"$folder\" and the image $image", 'unknown 3' === $preview(1, $folder) && [] === StoreIdSsh::$probes);
        $stays("\"$folder\" and the image $image of another node", $delete(1, $folder), "$at/win", FileDeleter::USED, false, 'image image5 (id 5)');
    }
}
$reset();
$files('nas/gone', 'apart/office');
$mark('nas/gone', NOWHERE);
$addImage(6, 'office', 3);
$addImage(7, 'live', 1);
$goes('an ID with no place that nobody else shows', $delete(1, 'gone'), 'nas/gone');
$reset();
$files('nas/gone');
$mark('nas/gone', NOWHERE);
$mark('apart/foo', NOWHERE);
$addImage(5, 'foo/win', 3);
$goes('an ID with no place, and a copy of it on another node', $delete(1, 'gone'), 'nas/gone');
$t->check('after one probe file', 1 === count(StoreIdSsh::$probes) && [] === $probes());
$reset();
$files('nas/gone');
$mark('nas/gone', NOWHERE);
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
$addImage(6, 'office', 3);
$stays('an ID with no place, and a silent node with an image', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');
$reset();
$files('nas/gone', 'apart/foo');
$mark('nas/gone', NOWHERE);
$mark('apart/foo', NOWHERE);
chmod("$disk/apart/foo/.fog-store-id", 0);
$addImage(5, 'foo', 3);
$stays('an ID with no place, and an image folder that cannot be read', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node3');
foreach ([5, 6] as $count) {
    $reset();
    for ($i = 1; $i <= $count; $i++) {
        $files("nas/gone/$i");
        $mark("nas/gone/$i", str_repeat((string)$i, 32));
    }
    $out = $delete(1, 'gone');
    if (5 === $count) {
        $goes('five folders with an ID that has no place', $out, 'nas/gone/5');
    } else {
        $stays('six folders with an ID that has no place', $out, 'nas/gone/6', FileDeleter::FAILED, true, 'More than 5 folders');
    }
}
// Its root is the store itself, and FOG has no place for it yet.
$reset();
$files('nas/images/win');
$addImage(5, 'win', 2);
$pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
$stays('an inner store that is the root of a node with no place', $delete(1, 'images/win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- a copied ID in the folder of an image -----------------------------------------------------------------
$reset();
$files('nas/gone', 'apart/foo');
$mark('apart/foo', NAS);
$addImage(5, 'foo', 3);
$goes('the folder of an image has a copy of the ID', $delete(1, 'gone'), 'nas/gone');
$t->check('and no probe file stays there: ' . count(StoreIdSsh::$probes), 1 === count(StoreIdSsh::$probes) && [] === $probes());
$reset();
$files('nas/gone', 'apart/foo');
$mark('apart/foo', NAS);
$addImage(5, 'foo/gone', 3);
$t->check('preview: nobody can tell, and it writes nothing', 'unknown 3' === $preview(1, 'gone') && [] === StoreIdSsh::$probes);
if (0 !== posix_geteuid()) {
    chmod("$disk/apart/foo", 0500);
    chmod("$disk/nas", 0500);
    $stays('the probe file cannot be written on both nodes', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, "in $disk/nas on the storage node node1 or in $disk/apart/foo on the storage node node3");
    chmod("$disk/apart/foo", 0700);
    chmod("$disk/nas", 0700);
}
$goes('the same, and it can be written', $delete(1, 'gone'), 'nas/gone');

// ---- how many folders are checked ---------------------------------------------------------------------------
$reset();
$files('nas/sub');
$mark('nas/sub', INNER);
for ($i = 4; $i <= 8; $i++) {
    $mark("m$i", INNER);
    $addNode($i, "m$i", $port);
    StorePlaces::store($i, "$disk/m$i", INNER);
}
$goes('an ID that six nodes have', $delete(1, 'sub'), 'nas/sub');
$t->check('one probe file for all six: ' . count(StoreIdSsh::$probes), 1 === count(StoreIdSsh::$probes));
foreach ([5, 6] as $count) {
    $reset();
    for ($i = 1; $i <= $count; $i++) {
        $files("nas/gone/$i");
        $mark("nas/gone/$i", APART);
    }
    $out = $delete(1, 'gone');
    $t->check("$count planted IDs: five probe files: " . count(StoreIdSsh::$probes), 5 === count(StoreIdSsh::$probes));
    if (5 === $count) {
        $goes('five planted IDs', $out, 'nas/gone/5');
    } else {
        $stays('six planted IDs', $out, 'nas/gone/6', FileDeleter::FAILED, true, 'More than 5 folders');
        $t->check('one line in the log', 1 === substr_count((string)file_get_contents($log), 'More than 5 folders'));
    }
}

// ---- the address of the node -----------------------------------------------------------------------------------
$reset();
$files('nas/win');
$stays('the node has another address now', $delete(1, 'win', 0, '10.9.0.77'), 'nas/win', FileDeleter::FAILED, true, 'node1');
StoreUser::clear();
StoreNodes::refresh();
StoreNodes::look(3, "$disk/apart");
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.9.0.99' WHERE `ngmID` = 3");
StoreIdSsh::forget();
StoreNodes::refresh();
StoreNodes::look(3, "$disk/apart");
$t->check('a node with another address is asked again', ['10.9.0.99'] === StoreIdSsh::$signIns && 2 === count(FogTestHarness::getStatic(StoreNodes::class, '_answers')));

// ---- the checks that keep files, one by one ----------------------------------------------------------------------
$reset();
$files('nas/images/win');
$addImage(5, 'win', 3);
$goes('the inner store is not on the node of the image', $delete(1, 'images/win'), 'nas/images/win');
$reset();
$files('nas/images/win', 'nas/images/other');
$addImage(5, 'win', 2);
$goes('a folder in the inner store', $delete(1, 'images/other'), 'nas/images/other');
$mark('nas/images', 'text');
$pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 2');
$goes('its ID is gone since, in the same pass', $delete(1, 'images/win'), 'nas/images/win');
$reset();
$files('nas/images/win');
$mark('apart/x', 'text');
$addImage(6, 'x/win', 3);
$stays('other text around the folder of an image', $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'node3');
$reset();
$files('nas/gone');
$mark('nas/gone', NOWHERE);
StorePlaces::store(2, '/', NOWHERE);
$t->check('preview: a store with the path "/"', 'image' === $preview(1, 'gone'));
$stays('a store with the path "/" that does not show its ID', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'node2');
if (0 !== posix_geteuid()) {
    $reset();
    $files('nas/gone');
    $mark('nas/gone', APART);
    chmod("$disk/nas/gone/.fog-store-id", 0);
    $stays('an ID file in the folder that cannot be read', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'cannot read which image store');
    $reset();
    $files('nas/gone', 'nas/gone/sub');
    chmod("$disk/nas/gone/sub", 0);
    $stays('a folder in it that cannot be listed', $delete(1, 'gone'), 'nas/gone', FileDeleter::FAILED, true, 'cannot read which image store');
}
// A restore that ends between the read of the images and Recently Deleted.
$reset();
$files('nas/images/win');
binImage($pdo, 9, 'binned', 'images/win', 1);
$link = FogTestHarness::getStatic('FOGBase', 'DB')->link();
BinReadStatement::arm($link, 0, static function () use ($pdo, $addImage): void {
    $pdo->exec('DELETE FROM `deletedObjects`');
    $addImage(9, 'images/win', 1);
});
$binNeeds = [];
$used = StoreUser::folderUser(2, '10.9.0.2', $port, "$disk/mount/images", 'win', 0, $binNeeds);
$t->check('an image that is restored during the check: ' . json_encode($used), BinReadStatement::disarm() && 9 === ($used['id'] ?? 0));
// The engine job asks the database again at the end too.
$reset();
$files('nas/images/win');
$addImage(6, 'office', 3);
StoreIdSsh::$onSignIn = $late;
$binNeeds = [];
$used = ImageEngineChange::userOf(new Image(0), new StorageNode(2), "$disk/mount/images", "$disk/mount/images/win", $binNeeds);
$t->check("an engine job, and an image made after the first look: $used", 'image' === $used);

// ---- an inner store whose ID file is damaged -----------------------------------------------------------------------
foreach (['an empty file' => '', 'no ID file' => null, 'other text' => 'hello'] as $label => $have) {
    $damage = static function () use ($reset, $files, $mark, $addImage, $have): void {
        $reset();
        $files('nas/images/win', 'nas/images/a/win');
        $mark('nas/images', $have);
        $addImage(5, 'win', 2);
    };
    $damage();
    $t->check("preview: a damaged inner store, $label", 'unknown 2' === $preview(1, 'images') && 'unknown 2' === $preview(1, 'images/win')
        && [] === StoreIdSsh::$probes);
    $stays("the folder is a damaged inner store, $label", $delete(1, 'images'), 'nas/images/win', FileDeleter::USED, true, "it holds the image store $disk/mount/images of the storage node node2");
    $stays("an image in a damaged inner store, $label", $delete(1, 'images/win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
    $stays("another folder in a damaged inner store, $label", $delete(1, 'images/a/win'), 'nas/images/a/win', FileDeleter::FAILED, true, 'node2');
    $files('nas/old/x/win');
    $mark('nas/old/x', $have);
    foreach (['old', 'old/x', 'old/x/win'] as $folder) {
        $stays("$folder has $label, and node 2 does not show its store", $delete(1, $folder), 'nas/old/x/win', FileDeleter::FAILED, true, 'node2');
    }
    for ($i = 1; $i <= 5; $i++) {
        $mark("nas/gone/$i", APART);
    }
    // Its node does not show its store, and that would answer first.
    $pdo->exec('DELETE FROM `images`');
    $files('nas/gone/6');
    $mark('nas/gone/6', $have);
    $stays("$label in the sixth folder", $delete(1, 'gone'), 'nas/gone/6', FileDeleter::FAILED, true, 'More than 5 folders');
    $reset();
    $files('nas/old/x/win');
    $mark('nas/old/x', $have);
    $goes("$label, and each store shows its ID", $delete(1, 'old'), 'nas/old/x/win');
    // The store of the folder itself had an ID, and an image has all of it as its folder.
    $reset();
    $files('nas/images/win');
    $mark('nas/images', $have);
    $addImage(5, 'images', 1);
    $stays("the whole store is an image, and it has $label", $delete(2, 'win'), 'nas/images/win', FileDeleter::FAILED, true, 'cannot read which image store');
}
$reset();
$files('nas/images/win');
$unmark('nas/images');
$addImage(5, 'images', 1);
$goes('the whole store is an image, and it has neither file: the answer of today', $delete(2, 'win'), 'nas/images/win');

// ---- a node with no store on record, with and without the argument of a move (#3128) ---------------------------------
/** What the check says about "win" on node 1: 'nobody', 'image5' or 'unknown'. */
$needs = static function (?array $move) use ($disk, $port): string {
    StoreUser::clear();
    $binNeeds = [];
    try {
        $found = StoreUser::folderUser(1, '10.9.0.1', $port, "$disk/nas", 'win', 0, $binNeeds, false, $move);
        return null === $found ? 'nobody' : $found['name'];
    } catch (StoreUnread $error) {
        return 'unknown';
    }
};
$move = ['imageID' => 9, 'nodeID' => 1];
foreach ([true, false] as $isOnRecord) {
    $reset();
    $files('nas/win');
    // Node 3 shows another ID. When FOG never read it before, that can be the
    // local folder below a share that is not mounted.
    $addImage(5, 'win', 3);
    if (!$isOnRecord) {
        $pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 3');
    }
    $said = [$needs(null), $needs($move)];
    $t->check(
        'a node ' . ($isOnRecord ? 'with a' : 'with no') . ' store on record, for a delete and for a move: ' . implode(', ', $said),
        ['nobody', $isOnRecord ? 'nobody' : 'unknown'] === $said
    );
    $stays('...and a normal delete has one answer for both', $delete(1, 'win'), 'nas/win', FileDeleter::USED, false, 'image image5 (id 5) has the image path win');
}

// ---- a change during the check, at another depth -------------------------------------------------------------------
$changes = [
    'a new image' => [true, static function () use ($addImage): void {
        $addImage(5, 'images/win', 1);
    }],
    'a new image that is the whole store' => [true, static function () use ($addImage): void {
        $addImage(5, 'images', 1);
    }],
    'an image that moved' => [true, static function () use ($pdo): void {
        $pdo->exec("UPDATE `images` SET `imagePath` = 'images/win' WHERE `imageID` = 7");
    }],
    'an image in one more group' => [true, static function () use ($pdo): void {
        $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (8, 1, 0)');
    }],
    'a new pool' => [true, static function () use ($pdo, $disk): void {
        $pdo->prepare('INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`) VALUES (3, ?, ?)')->execute(["$disk/nas", "$disk/nas"]);
    }],
    'a new image with another path' => [false, static function () use ($addImage): void {
        $addImage(5, 'images/linux', 1);
    }],
    'an image with another name' => [false, static function () use ($pdo): void {
        $pdo->exec("UPDATE `images` SET `imageName` = 'renamed' WHERE `imageID` = 8");
    }]
];
foreach ($changes as $label => list($isKept, $change)) {
    $reset();
    $files('nas/images/win');
    $addImage(6, 'office', 3);
    $addImage(7, 'other', 1);
    $addImage(8, 'images/win', 3);
    // Not at the first sign-in: the check has not read the images by then.
    StoreIdSsh::$onSignIn = static function () use ($change): void {
        StoreIdSsh::$onSignIn = $change;
    };
    $out = $delete(2, 'win');
    $t->check("$label came in between", null === StoreIdSsh::$onSignIn);
    if ($isKept) {
        $stays("$label during the check", $out, 'nas/images/win', FileDeleter::FAILED, true, 'during the check');
    } else {
        $goes("$label during the check", $out, 'nas/images/win');
    }
}

// ---- a name that is not UTF-8 --------------------------------------------------------------------------------------
// On PHP 7.4 ext-ssh2 lists \xe91 as 1. FOG cannot look into it then, and the
// files stay. With a real folder 1 beside it, the list has that name twice.
list($result, $says) = PHP_VERSION_ID < 80000 ? [FileDeleter::FAILED, 'cannot read which image store'] : [FileDeleter::USED, 'it holds the image store'];
foreach (['' => false, ', beside a folder with the rest of the name' => true] as $label => $hasTwin) {
    $reset();
    mkdir("$disk/nas/gone");
    rename("$disk/nas/images", "$disk/nas/gone/\xe92");
    unlink("$disk/mount/images");
    symlink("$disk/nas/gone/\xe92", "$disk/mount/images");
    $files("nas/gone/\xe92/win");
    // The planted one comes first, and its answer is not the one of the store.
    $mark("nas/gone/\xe91", INNER);
    if ($hasTwin) {
        unlink("$disk/nas/gone/\xe91/.fog-store-id");
        $files('nas/gone/1', 'nas/gone/2');
    }
    $stays("a planted ID and a store, both with a name that is not UTF-8$label", $delete(1, 'gone'), "nas/gone/\xe92/win", $result, true, $says);
}

// ---- the SSH port of the node --------------------------------------------------------------------------------------
$reset();
$files('nas/win');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 1");
$binNeeds = [];
$out = FileDeleter::deleteOnNode('Image', 'win', 1, (object)[
    'id' => 1, 'name' => 'node1', 'ip' => '10.9.0.1', 'user' => $user, 'pass' => 'p', 'ftppath' => "$disk/nas", 'snapinpath' => '/snapins', 'sshport' => $port
], $binNeeds);
$stays('the node has another SSH port now', $out, 'nas/win', FileDeleter::FAILED, true, 'another address or SSH port');

// The ID counts with no .mntcheck beside it: a person took that file away.
$reset();
$files('nas/images/win');
unlink("$disk/nas/images/.mntcheck");
$addImage(5, 'win', 2);
$stays('an ID with no .mntcheck, outer store', $delete(1, 'images/win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');
$reset();
$files('nas/images/win');
unlink("$disk/nas/images/.mntcheck");
$addImage(5, 'images/win', 1);
$stays('an ID with no .mntcheck, inner store', $delete(2, 'win'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- a copy of a store, with its ID --------------------------------------------------------------------------------
$copy = static function () use ($reset, $files, $mark, $disk): void {
    $reset();
    unlink("$disk/mount/images");
    $mark('mount/images', INNER);
    $files('nas/images/win', 'mount/images/win');
};
$copy();
$addImage(5, 'win', 2);
$t->check('preview: a copy looks as the store', 'image' === $preview(1, 'images') && 'image' === $preview(1, 'images/win'));
$goes('a folder in a copy of the inner store', $delete(1, 'images/win'), 'nas/images/win');
$t->check('after one probe file, on the node that deletes: ' . implode(' ', StoreIdSsh::$probes), 1 === count(StoreIdSsh::$probes)
    && false !== strpos(StoreIdSsh::$probes[0], "$disk/nas/images/.fogstore-") && [] === $probes());
$files('nas/images/win');
$goes('a copy of the inner store', $delete(1, 'images'), 'nas/images/win');
foreach (['images', 'images/win'] as $folder) {
    $copy();
    $addImage(5, 'win', 2);
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 2");
    $stays("a copy, and the node of the store is off: $folder", $delete(1, $folder), 'nas/images/win', FileDeleter::FAILED, true, 'node2');
}
$copy();
$addImage(5, 'foo/win', 3);
symlink("$disk/nas/images", "$disk/apart/foo");
$stays('a copy that a third node has in a larger store', $delete(1, 'images'), 'nas/images/win', FileDeleter::USED, false, 'image image5 (id 5)');

// ---- where the probe file goes -------------------------------------------------------------------------------------
$foreign = static function () use ($reset, $files, $mark, $addImage): void {
    $reset();
    $files('nas/gone', 'apart/foo');
    $mark('apart/foo', NAS);
    $addImage(5, 'foo/gone', 3);
};
$foreign();
$goes('the folder of an image on another node has a copy of the ID', $delete(1, 'gone'), 'nas/gone');
$t->check('the probe file is on the node that deletes: ' . implode(' ', StoreIdSsh::$probes), 1 === count(StoreIdSsh::$probes)
    && false !== strpos(StoreIdSsh::$probes[0], "$disk/nas/.fogstore-") && [] === $probes());
if (0 !== posix_geteuid()) {
    $foreign();
    chmod("$disk/nas", 0500);
    $binNeeds = [];
    $t->check(
        'it is on the other node when the first one takes no file',
        null === StoreUser::folderUser(1, '10.9.0.1', $port, "$disk/nas", 'gone', 0, $binNeeds) && 2 === count(StoreIdSsh::$probes)
            && false !== strpos(StoreIdSsh::$probes[1], "$disk/apart/foo/.fogstore-")
    );
}

// ---- what the log and the preview say --------------------------------------------------------------------------------
$t->check('the log says nothing of an ID that kept the files', false === strpos((string)file_get_contents("$work/php.log"), "The folder $disk/nas/bar on"));
$why = static function (string $path, string $ip = '') use ($disk): string {
    $binNeeds = [];
    $Node = new StorageNode(1);
    if ('' !== $ip) {
        $Node->set('ip', $ip);
    }
    try {
        ImageEngineChange::userOf(new Image(0), $Node, "$disk/nas", "$disk/nas/$path", $binNeeds, true);
        return '';
    } catch (\DomainException $e) {
        return FogTestHarness::callStatic(ImageEngineChange::class, '_unsure', ['node1', "$disk/nas/$path", $e])['what'];
    }
};
$reset();
for ($i = 1; $i <= 6; $i++) {
    $mark("nas/gone/$i", str_repeat((string)$i, 32));
}
$text = $why('gone');
$t->check("the preview says that too many folders have an ID: $text", false !== strpos($text, 'too many folders') && false === strpos($text, 'two folders'));
$text = $why('win', '10.9.0.77');
$t->check("the preview of a node with another address: $text", false !== strpos($text, 'The FOG log has the reason') && false === strpos($text, 'disk is mounted'));

// ---- the pages and the job of an engine change ----------------------------------------------------------------------
$reset();
$files('nas/win', 'nas/win.movetmp.img99.gen3');
$mark('nas/win.movetmp.img99.gen3', APART);
$addImage(5, 'win', 1);
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class () {
    /** Each node answers. */
    public function isAvailable(): array
    {
        return [true];
    }
});
$survey = ImageEngineChange::survey(new Image(5));
/** @var array[] $data */
$data = [];
$codes = array_column(FogTestHarness::callStatic(ImageEngineChange::class, '_nodeRefusals', [new Image(5), $survey['nodes'], true, &$data]), 'code');
$t->check('the page writes nothing for a copy beside the folder: ' . json_encode($codes), ['unknown'] === $codes && [] === StoreIdSsh::$probes);
$t->check('and it found the files', 1 === count($data));
$mark('nas/win', APART);
$codes = array_column(FogTestHarness::callStatic(ImageEngineChange::class, '_deleteRefusals', [new Image(5), $survey, $data, []]), 'code');
$t->check('nor for the folder: ' . json_encode($codes), in_array('unknown', $codes, true) && [] === StoreIdSsh::$probes);
$unmark('nas/win');
$pdo->exec("UPDATE `nfsGroupMembers` SET `ngmSshPort` = $closed WHERE `ngmID` = 3");
StoreUser::clear();
$key = array_keys($survey['nodes'][1]['places'])[0];
$seen = FogTestHarness::callStatic(ImageEngineJob::class, '_look', [
    ['iejImageID' => 5, 'iejPath' => 'win', 'iejPlaces' => [$key => ['nodeIDs' => [1], 'state' => 'delete']]]
]);
$t->check(
    'the job waits, and names the node that does not answer: ' . json_encode([$seen['stop'], $seen['wait']]),
    null === $seen['stop'] && 'unknown' === ($seen['wait']['code'] ?? '') && 3 === $seen['wait']['nodeID']
);

$t->finish();
