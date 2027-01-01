<?php
/**
 * A new storage pool on the folder of an image store is attached at once (#4248).
 *
 * THE RISK. A copied disk has the ID of the original. Attached to its store, it
 * would count as the same disk. A node that is off must not stop the add, and
 * the answer must not tell a user of a store that they cannot see.
 *
 * The REAL database, sshd and files of tests/lib/store-pass-rig.php. Node 2 has
 * the store nas/images over a link, attached. Node 3 gets a pool. It checks:
 *  - the same folder: attached, with the largest minimum on both pools;
 *  - a copied disk: not attached, and the answer says so;
 *  - a node that does not answer, the new one or the other one: the pool is there;
 *  - no other folder attached, no ID or no store: nothing happens, no answer;
 *  - who gets the name of the store, on the page too;
 *  - nothing on a storage node, and no connection in a transaction.
 *
 * Needs FOG_TEST_DSN, sshd and ext-ssh2; skips without them.
 *
 * Usage: php tests/store-attach-on-add-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store attach on add DB: FOG_TEST_DSN not set\n";
    exit(0);
}

// rawRequestParam() reads filter_input(), which the CLI answers with null.
require_once __DIR__ . '/lib/filter-input-fixture.php';
[
    'pdo' => $pdo, 't' => $t, 'disk' => $disk, 'mark' => $mark, 'addPool' => $addPool, 'setNode' => $setNode, 'reset' => $reset,
    'record' => $record, 'isClean' => $isClean, 'pass' => $pass
] = require __DIR__ . '/lib/store-pass-rig.php';
require_once __DIR__ . '/lib/pool-ssh-stub.php';

use FOG\Items\User;
use FOG\Service\NodeWrites;
use FOG\Util\StoragePools;
use FOG\Util\StoreAttachments;
use FOG\Util\StoreClash;
use FOG\Util\StoreNodes;

const LATER = ' FOG tries again when the FOGFileDeleter service runs.';
const NO_CHECK = 'FOG could not check now whether the folder is an image store that it knows.' . LATER;

/** @var \FOG\Db\PDODB $db */
$db = FogTestHarness::getStatic('FOGBase', 'DB');
$dir = PoolSshStub::installWorld();
PoolSshStub::useWorld($dir);
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got) . ', want ' . json_encode($want)), $want === $got);
};
/** What was asked for over SSH while a transaction was open. */
$inside = [];
$watch = static function (string $address, string $path) use ($db, &$inside): ?string {
    if ($db->hasActiveTransaction()) {
        $inside[] = "$address $path";
    }
    return null;
};
/** Another request. */
$request = static function () use ($watch): void {
    FogTestHarness::setStatic(StoreClash::class, '_answers', []);
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreNodes::clear();
    StoreIdSsh::forget();
    StoreIdSsh::$refuse = [];
    StoreIdSsh::$onCall = $watch;
};
/** Signs in user 2 with these permissions, or user 1 with full access. */
$signIn = static function (?array $perms = null): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
};
/** The folder of node 2 is attached to a store, and its pool has a minimum of 9. */
$start = static function () use ($reset, $request, $signIn, $pdo, $disk, $mark, $addPool, $record, $setNode, $dir): void {
    $reset();
    $pdo->exec('DELETE FROM `nodeIdentities`');
    $pdo->prepare('INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`, `niSshHostKeys`) VALUES (3, ?, ?, ?)')
        ->execute(['k', str_repeat('a', 64), PoolSshStub::hostKey()]);
    // One storage group: else the add is refused as a clash.
    $setNode(3, 'ngmGroupID', 2);
    PoolSshStub::world($dir, [], [$disk => 'abcd-1234']);
    $mark('nas/images', OLD . "\n");
    $addPool(2, 'mount/images');
    $pdo->exec('UPDATE `storageNodePaths` SET `snpMinFree` = 9');
    $record(2, 'mount/images', OLD);
    $pdo->exec("INSERT INTO `imageStores` (`istID`, `istName`, `istStoreID`, `istCreatedTime`) VALUES (5, 'Main NAS', '" . OLD . "', NOW())");
    $pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 5');
    $request();
    $signIn();
};
/** The store that each folder is attached to. */
$attached = static function () use ($pdo, $disk): array {
    $attached = [];
    foreach ($pdo->query('SELECT * FROM `imageStorePlaces` ORDER BY `ispNodeID`, `ispID`') as $row) {
        $attached[$row['ispNodeID'] . ' ' . str_replace("$disk/", '', $row['ispPath'])] = null === $row['ispAttachedStoreID'] ? null : (int)$row['ispAttachedStoreID'];
    }
    return $attached;
};
/** The minimum of the pool of node 2, and of nas/images on node 3. */
$minimums = static function () use ($pdo): array {
    return array_map('intval', $pdo->query("SELECT `snpMinFree` FROM `storageNodePaths` WHERE `snpFtpPath` LIKE '%/images' ORDER BY `snpNodeID`")->fetchAll(\PDO::FETCH_COLUMN));
};
/** Adds a pool as the route and the page do: [the answer, its minimum]. */
$add = static function (int $nodeID, string $folder, int $minFree = 0) use ($pdo, $disk): array {
    $poolID = StoragePools::add($nodeID, "$disk/$folder", $minFree, true);
    $notice = StoreAttachments::attachPool($nodeID, $poolID);
    return [$notice, (int)$pdo->query("SELECT `snpMinFree` FROM `storageNodePaths` WHERE `snpID` = $poolID")->fetchColumn()];
};
$beside = ['2 mount/images' => 5, '3 nas/images' => 5];

// ---- the same folder ------------------------------------------------------------
$start();
$is('a folder that is seen: the answer has the store and its minimum', [
    'The folder is attached to the image store Main NAS. Each storage pool of this store has the minimum of free space 9.00 B.', 9
], $add(3,'nas/images'));
$is('and it is attached now', $beside, $attached());
$is('no probe file is left, and no node was asked in a transaction', [true, []], [$isClean(), $inside]);
$t->check('each sign-in has the time limit of StoreClash', [] !== StoreIdSsh::$greetings);
$start();
$add(3,'nas/images', 20);
$is('a larger minimum of the new pool goes to the other one', [20, 20], $minimums());
$start();
$pdo->exec('UPDATE `storageNodePaths` SET `snpMinFree` = 0');
$is('with no minimum the answer has none', 'The folder is attached to the image store Main NAS.', $add(3,'nas/images')[0]);

// The own folder of a node can be attached with no record of its pool.
$start();
$record(3, 'nas/images', OLD);
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = 5');
$is('a folder that is attached already takes the minimum of the store', 9, $add(3,'nas/images')[1]);

// ---- a copied disk ---------------------------------------------------------------
$start();
$mark('nas/copied', OLD . "\n");
$is('a copied disk: the pool is added, and the answer says that it is another folder', [
    'The folder has the ID of the image store Main NAS, but it is a different folder, so FOG did not attach it. It is possibly a copy.'
    . ' To make it a store of its own, delete .fog-store-id and .fog-store-id.copy in it.'
    . ' Then click "Use as a new image store" for it on the page of this storage node.', 0
], $add(3,'nas/copied'));
$is('it is not attached', ['2 mount/images' => 5, '3 nas/copied' => null], $attached());

// A pool that was removed leaves no attachment for the next folder there.
$start();
$add(3,'nas/images');
StoragePools::remove(3, (int)$pdo->query('SELECT `snpID` FROM `storageNodePaths` WHERE `snpNodeID` = 3')->fetchColumn());
$is('a pool is removed: its folder is attached no more', ['2 mount/images' => 5], $attached());

// ---- no answer --------------------------------------------------------------------
$start();
StoreIdSsh::$refuse = ['10.9.0.3'];
$is('the new node does not answer: the pool is there', [[NO_CHECK, 0], ['2 mount/images' => 5]], [$add(3,'nas/images'), $attached()]);
$start();
StoreIdSsh::$refuse = ['10.9.0.2'];
$is('the other node does not answer: the pool is there, and not attached', [
    ['FOG could not compare the folder with the image store Main NAS now.' . LATER, 0], null
], [$add(3,'nas/images'), $attached()['3 nas/images'] ?? null]);
StoreIdSsh::$refuse = [];
$pass();
$is('the next pass attaches it, with the minimum', [5, 9], [$attached()['3 nas/images'] ?? null, $minimums()[1]]);
foreach (['10.9.0.3', '10.9.0.2'] as $address) {
    $start();
    StoreIdSsh::$onCall = static function (string $called) use ($address): ?string {
        return $called === $address ? 'hangs' : null;
    };
    list($notice) = $add(3,'nas/images');
    $t->check("$address hangs: the pool is there: " . json_encode($notice), null !== $notice && false !== strpos($notice, LATER) && 2 === count($minimums()));
}

// ---- nothing to do ------------------------------------------------------------------
$start();
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL');
$is('no folder is attached: no answer, and no node is asked for its ID', [[null, 0], []], [$add(3,'nas/images'), StoreIdSsh::$signIns]);
$is('and the pass does it', $beside, (static function () use ($pass, $attached, $beside): array {
    $pass();
    return array_intersect_key($attached(), $beside);
})());
$start();
$mark('nas/empty', null);
$is('a folder with no ID', [[null, 0], ['2 mount/images' => 5]], [$add(3,'nas/empty'), $attached()]);
$start();
$mark('nas/new', OTHER . "\n");
$is('a folder with the ID of no store', [[null, 0], ['2 mount/images' => 5]], [$add(3,'nas/new'), $attached()]);
$start();
NodeWrites::useForTest(null, true);
$got = StoreAttachments::attachPool(2, 1);
NodeWrites::useForTest(null, false);
$is('on a storage node it asks nothing', [null, []], [$got, StoreIdSsh::$connects]);
$start();
$poolID = StoragePools::add(3,"$disk/nas/images", 0, true);
$request();
$is('in a transaction it asks nothing', [null, []], [$db->transaction(static function () use ($poolID) {
    return StoreAttachments::attachPool(3, $poolID);
}), StoreIdSsh::$connects]);

// ---- who gets the name ----------------------------------------------------------------
// attachPool() is called only for full access. The rule holds for any other user.
$texts = [];
foreach (['the same folder' => 'nas/images', 'a copied disk' => 'nas/copied', 'no answer' => 'nas/images'] as $label => $folder) {
    foreach (['a user who sees no store' => [], 'a user who sees it' => ['storagenode.view']] as $who => $perms) {
        $start();
        $mark('nas/copied', OLD . "\n");
        $poolID = StoragePools::add(3,"$disk/$folder", 0, true);
        $request();
        StoreIdSsh::$refuse = 'no answer' === $label ? ['10.9.0.2'] : [];
        $signIn($perms);
        $text = (string)StoreAttachments::attachPool(3, $poolID);
        $t->check("$label, $who: $text", '' !== $text && ([] !== $perms) === (false !== strpos($text, 'Main NAS')) && false === strpos($text, 'node2'));
    }
}

// ---- the page ---------------------------------------------------------------------------
$start();
efdRequest('storagenode', '', ['poolpath' => "$disk/nas/images", 'minfree' => '', 'unit' => 'GB', 'poolshared' => '1']);
$GLOBALS['id'] = 3;
$_SERVER['REQUEST_METHOD'] = 'POST';
$answer = [];
ob_start();
try {
    (new class extends \FOG\Pages\StorageNodeManagement {
        use EfdPageStub;
    })->pooladdPost();
} catch (EfdSent $sent) {
    $answer = [(int)$sent->status, $sent->body['msg'] ?? null, strpos((string)($sent->body['warning'] ?? ''), 'The folder is attached to the image store Main NAS.')];
} finally {
    ob_end_clean();
}
$is('the page says it with the add', [200, 'Storage pool added.', 0], $answer);

StoreIdSsh::$onCall = null;
$t->finish();
