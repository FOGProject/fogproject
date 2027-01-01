<?php
/**
 * One image store in two storage groups is refused at a save (#4177).
 *
 * The REAL database, the REAL sshd and the REAL files. Node 1 (group 1) has the
 * store nas, node 2 (group 2) the store nas/images over a link, and node 3
 * (group 3) a folder of its own. Each test puts a node on the store of node 2.
 * It checks that:
 *  - each way to save a node refuses it: a new node, the edit, the group alone,
 *    REST create, edit and bulk edit, the import, the page of the storage group,
 *    and a new storage pool;
 *  - a refused save keeps the stored row and the pending edit;
 *  - with any doubt the change is saved. Each of these has a control beside it
 *    that is refused when only that one condition is taken away;
 *  - a user without full access never makes FOG sign in to a new target;
 *  - no file or server is asked for while a transaction is open.
 *
 * Needs FOG_TEST_DSN, sshd and ext-ssh2; skips without them.
 *
 * Usage: php tests/store-clash-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store clash DB: FOG_TEST_DSN not set\n";
    exit(0);
}

[
    'pdo' => $pdo, 'port' => $port, 'user' => $user, 't' => $t, 'disk' => $disk, 'mark' => $mark, 'addPool' => $addPool,
    'setNode' => $setNode, 'reset' => $reset, 'record' => $record, 'isClean' => $isClean, 'logged' => $logged
] = require __DIR__ . '/lib/store-pass-rig.php';
require_once __DIR__ . '/lib/pool-ssh-stub.php';
require_once __DIR__ . '/lib/read-scope.php';
require_once __DIR__ . '/lib/pages-filter-input-array-fixture.php';

use FOG\Base\FOGBase;
use FOG\Db\DatabaseManager;
use FOG\Items\User;
use FOG\Router\Route;
use FOG\Router\RouteEntityWrite;
use FOG\Router\RouteJoining;
use FOG\Router\RouteRequest;
use FOG\Service\NodeWrites;
use FOG\Util\StoragePools;
use FOG\Util\StoreClash;
use FOG\Util\StoreNodes;

const CLASH = 'This folder is the image store of the storage node node2, in the storage group g2. Two storage groups must not use one image store:'
    . ' a delete in one group removes the images of the other. Put both nodes in one storage group, or use another folder. To move both nodes,'
    . ' open the page of the storage group and add both at one time. If the storage node node2 is gone, delete it first.';
const CLASH_HIDDEN = 'This folder is the image store of another storage node, in another storage group. Two storage groups must not use one image store:'
    . ' a delete in one group removes the images of the other. Put both nodes in one storage group, or use another folder. To move both nodes,'
    . ' open the page of the storage group and add both at one time. If the other storage node is gone, delete it first.';

/** @var \FOG\Db\PDODB $db */
$db = FogTestHarness::getStatic('FOGBase', 'DB');
FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class {
    // The web server of a node: none answers here, and nothing waits for it.
    public function isAvailable($urls, $timeout = 1, $port = -1)
    {
        return [false];
    }
});
$dir = PoolSshStub::installWorld();
PoolSshStub::useWorld($dir);

/** Signs in user 2 with these permissions, or user 1 with full access. */
$signIn = static function (?array $perms = null): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*'], 2 => (array)$perms]);
    foreach (['FOGBase', 'Authorization'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', new User(null === $perms ? 1 : 2));
    }
};
$pdo->exec("INSERT INTO `users` (`uId`, `uName`, `uPass`) VALUES (2, 'limited', 'x')");
/** What was asked for over SSH while a transaction was open. */
$inside = new \ArrayObject();
$watch = static function (string $address, string $path) use ($db, $inside): ?string {
    if ($db->hasActiveTransaction()) {
        $inside->append("$address $path");
    }
    return null;
};
/** Another request: it has no answers and no sessions. */
$request = static function () use ($signIn, $inside, $watch): void {
    FogTestHarness::setStatic(StoreClash::class, '_answers', []);
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreNodes::clear();
    StoreIdSsh::forget();
    StoreIdSsh::$refuse = [];
    StoreIdSsh::$onCall = $watch;
    $inside->exchangeArray([]);
    $signIn();
};
/** Node 2 has its store on record. Node 3 has the settings of $third. */
$start = static function (array $third = []) use ($reset, $request, $mark, $record, $setNode, $pdo): void {
    $reset();
    // Normal nodes: a group takes no second master (#4582), and that refusal
    // comes first.
    $pdo->exec("UPDATE `nfsGroupMembers` SET `ngmIsMasterNode` = '0'");
    $pdo->exec('DELETE FROM `nodeIdentities`');
    $mark('nas/images', OLD . "\n");
    $record(2, 'mount/images', OLD);
    foreach ($third as $column => $value) {
        $setNode(3, $column, $value);
    }
    $request();
};
/** The columns of node 3 when it uses the store of node 2 by its own path. */
$onStore = ['ngmFTPPath' => "$disk/nas/images", 'ngmRootPath' => "$disk/nas/images"];
$row = static function (int $id) use ($pdo): array {
    return (array)$pdo->query("SELECT * FROM `nfsGroupMembers` WHERE `ngmID` = $id")->fetch(\PDO::FETCH_ASSOC);
};
$count = static function () use ($pdo): int {
    return (int)$pdo->query('SELECT COUNT(*) FROM `nfsGroupMembers`')->fetchColumn();
};
/** 'saved', or [the code, the text] of the refusal. */
$try = static function (callable $work) {
    try {
        $answer = $work();
    } catch (\Exception $e) {
        $body = json_decode($e->getMessage(), true);
        return [(int)$e->getCode(), is_array($body) ? (string)($body['error'] ?? $body['detail'] ?? '') : $e->getMessage()];
    }
    return false === $answer ? 'failed' : 'saved';
};
/** A record. By a name in a variable: other tests declare a class with this name, and PHPStan reads that one. */
$item = static function (string $class, int ...$id) {
    return FOGBase::getClass($class, ...$id);
};
/** A new node on a folder, not saved. */
$new = static function (string $folder, int $group, array $more = []) use ($disk, $user, $port, $item) {
    $node = $item('StorageNode');
    foreach ($more + [
        'name' => 'new', 'ip' => '10.9.0.9', 'path' => "$disk/$folder", 'ftppath' => "$disk/$folder", 'snapinpath' => '/snapins',
        'user' => $user, 'pass' => 'p', 'sshport' => $port, 'storagegroupID' => $group, 'isEnabled' => 1
    ] as $key => $value) {
        $node->set($key, $value);
    }
    return $node;
};
$is = static function (string $label, $want, $got) use ($t): void {
    $t->check($label . ($want === $got ? '' : ': got ' . json_encode($got) . ', want ' . json_encode($want)), $want === $got);
};
$refused = [409, CLASH];

// ---- a new node ---------------------------------------------------------------
$start();
$node = $new('nas/images', 3);
$is('a new node on the store of another group is refused, with both names', $refused, $try([$node, 'save']));
$is('and there is no row', 3, $count());
$is('no probe file is left', true, $isClean());
$is('it asked for the greeting before the sign-in, on both nodes', [['10.9.0.9', '10.9.0.2'], ['10.9.0.9', '10.9.0.2']], [StoreIdSsh::$greetings, StoreIdSsh::$signIns]);
StoreIdSsh::forget();
$is('the same object is refused again, from the answer of this request', [$refused, []], [$try([$node, 'save']), StoreIdSsh::$connects]);
$node->set('storagegroupID', 2);
$is('in the group of the other node it is saved', ['saved', 4], [$try([$node, 'save']), $count()]);
$start();
file_put_contents("$disk/apart/.fog-store-id", OLD . "\n");
$is('a copy of the store with the same ID is saved', 'saved', $try([$new('apart', 3, ['ip' => '10.9.0.8']), 'save']));
$request();
$is('control: the store itself is refused', $refused, $try([$new('nas/images', 3), 'save']));
$start();
unlink("$disk/nas/images/.fog-store-id");
$is('a store that shows no ID is saved', 'saved', $try([$new('nas/images', 3), 'save']));

// ---- an edit ------------------------------------------------------------------
$start();
$before = $row(3);
$node = $item('StorageNode', 3)->set('path', "$disk/nas/images")->set('ftppath', "$disk/nas/images")->set('description', 'mine');
$is('a new folder of a node is refused', $refused, $try([$node, 'save']));
$is('the stored row is the old one', $before, $row(3));
$node->set('storagegroupID', 2);
$is('the edit is still pending: after a correction the same object is saved with each field', ['saved', "$disk/nas/images", 'mine'], [
    $try([$node, 'save']), $row(3)['ngmFTPPath'], $row(3)['ngmMemberDescription']
]);

$start($onStore + ['ngmGroupID' => 2]);
$node = $item('StorageNode', 3)->set('storagegroupID', 3);
$is('the storage group alone: refused', $refused, $try([$node, 'save']));
$is('the node is in its old group', 2, (int)$row(3)['ngmGroupID']);
$request();
$is('another field alone asks nothing', ['saved', []], [
    $try([$item('StorageNode', 3)->set('storagegroupID', 2)->set('ftppath', "$disk/nas/images")->set('description', 'x'), 'save']), StoreIdSsh::$connects
]);

// The page loaded with group 3, and another user moved the node to group 2.
$start($onStore);
$base = $item('StorageNode', 3)->editBaselineData()['fields'];
foreach (['an old page that posts its old group: saved, because save() keeps the group of now' => [$base, 'saved', '2'],
    'control: a group that this user chose is refused' => [array_diff_key($base, ['storagegroupID' => 1]), $refused, '2']] as $label => [$fields, $want, $group]) {
    $start($onStore + ['ngmGroupID' => 2]);
    $is($label, [$want, $group], [
        $try([$item('StorageNode', 3)->setEditBaseline($fields)->set('storagegroupID', 3)->set('description', 'x'), 'save']), (string)$row(3)['ngmGroupID']
    ]);
}

// The record of the old folder goes with the node (syncLegacyDefault()).
$start($onStore + ['ngmGroupID' => 2]);
$addPool(3, 'nas/images');
$pdo->exec('UPDATE `storageNodePaths` SET `snpDefault` = 1');
$is('a node that leaves the store and the group at once is saved', 'saved', $try([
    $item('StorageNode', 3)->set('storagegroupID', 3)->set('path', "$disk/apart")->set('ftppath', "$disk/apart"), 'save'
]));
$start(['ngmGroupID' => 2]);
$addPool(3, 'nas/images');
$is('control: a pool on the store does not leave with it', $refused, $try([$item('StorageNode', 3)->set('storagegroupID', 3), 'save']));

$start($onStore);
$record(3, 'nas/images', OLD);
$is('a pair that shared the store before can get a new address', 'saved', $try([$item('StorageNode', 3)->set('ip', '10.9.0.7')->set('pass', 'q'), 'save']));
$start($onStore);
$is('control: with no record of this node it is refused', $refused, $try([$item('StorageNode', 3)->set('ip', '10.9.0.7')->set('pass', 'q'), 'save']));
$start($onStore + ['ngmGroupID' => 2]);
$record(3, 'nas/images', OLD);
$is('control: with a record, but in one group before, it is refused', $refused, $try([$item('StorageNode', 3)->set('storagegroupID', 3), 'save']));

// The record of a folder that a node left stays until the next pass.
$start();
$setNode(2, 'ngmFTPPath', "$disk/apart");
$is('the store that the other node left: saved', 'saved', $try([$new('nas/images', 3), 'save']));
$start();
$setNode(2, 'ngmFTPPath', "$disk/apart");
$addPool(2, 'mount//images');
$is('control: the other node still has it as a pool, spelled in another way: refused', $refused, $try([$new('nas/images', 3), 'save']));
$request();
$pdo->exec('RENAME TABLE `storageNodePaths` TO `zz_paths`');
$got = StoreClash::poolRefusal(3, "$disk/nas/images");
$pdo->exec('RENAME TABLE `zz_paths` TO `storageNodePaths`');
$is('FOG cannot read the folders of the nodes: still refused', CLASH, $got);

// ---- doubt --------------------------------------------------------------------
foreach (['10.9.0.9' => 'the new node is off', '10.9.0.2' => 'the other node is off'] as $address => $label) {
    $start();
    StoreIdSsh::$refuse = [$address];
    $is("$label: saved", 'saved', $try([$new('nas/images', 3), 'save']));
    $is("$label: no line in the log", 0, $logged('did not answer in time'));
}
$start();
$is('control: both on: refused', $refused, $try([$new('nas/images', 3), 'save']));
$start();
unlink("$disk/mount/images");
$is('the folder of the other node is not there, so nobody can tell: saved', 'saved', $try([$new('nas/images', 3), 'save']));

foreach (['no user' => static function (): void {
    FogTestHarness::setStatic('FOGBase', 'FOGUser', null);
}, 'a storage node' => static function (): void {
    NodeWrites::useForTest(null, true);
}, 'no table yet' => static function () use ($pdo): void {
    $pdo->exec('RENAME TABLE `imageStorePlaces` TO `zz_places`');
    DatabaseManager::forgetTableColumns();
}] as $label => $change) {
    $start($onStore + ['ngmGroupID' => 2]);
    $change();
    $is("$label: no refusal, no connection and no error", [null, null, null, [], 0], [
        StoreClash::refusal(0, ['ip' => '10.9.0.9', 'sshport' => $port, 'ftppath' => "$disk/nas/images", 'storagegroupID' => 3]),
        StoreClash::moveRefusal(3, [3]), StoreClash::poolRefusal(1, "$disk/nas/images"), StoreIdSsh::$greetings, $logged('could not check')
    ]);
    if ('no user' === $label || 'no table yet' === $label) {
        $is("$label: saved", 'saved', $try([$new('nas/images', 3), 'save']));
    }
    if ('no table yet' === $label) {
        $pdo->exec('RENAME TABLE `zz_places` TO `imageStorePlaces`');
        DatabaseManager::forgetTableColumns();
    }
    NodeWrites::useForTest(null, false);
    $pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` > 3');
    $request();
    $is("$label, control: without it, each is refused", [$refused, CLASH, CLASH], [
        $try([$new('nas/images', 3), 'save']), StoreClash::moveRefusal(3, [3]), StoreClash::poolRefusal(1, "$disk/nas/images")
    ]);
}

// Each call of each node hangs once, with no real wait.
foreach (['10.9.0.9', '10.9.0.2'] as $address) {
    $at = -1;
    do {
        $at++;
        $start();
        $calls = 0;
        $hasHung = false;
        StoreIdSsh::$onCall = static function (string $called) use ($address, $at, &$calls, &$hasHung): ?string {
            if ($called !== $address || $calls++ !== $at) {
                return null;
            }
            $hasHung = true;
            return 'hangs';
        };
        $got = $try([$new('nas/images', 3), 'save']);
        // The last calls remove the probe file, after the answer.
        $isLate = 1 === $logged('did not answer in time');
        if ($hasHung && !('saved' === $got && $isLate || $refused === $got)) {
            $t->check("$address hangs at call $at: saved with one line in the log, or refused: " . json_encode([$got, $isLate]), false);
        }
        if (0 === $at) {
            $is("$address hangs at the greeting: saved", ['saved', true], [$got, $isLate]);
        }
    } while ($hasHung && $at < 50);
    $t->check("$address: each call was one that hangs ($at)", $at > 3 && $at < 50 && $refused === $got);
}

$start();
$addPool(3, 'nas/images');
FogTestHarness::setStatic(StoreClash::class, '_seconds', 0);
$is('no time left: saved, with no connection and one line', ['saved', [], 1], [
    $try([$item('StorageNode', 3)->set('ip', '10.9.0.7')->set('pass', 'q'), 'save']), StoreIdSsh::$connects, $logged('did not answer in time')
]);
$start();
$addPool(3, 'nas/images');
FogTestHarness::setStatic(StoreClash::class, '_seconds', 30);
$is('control: with time it is refused', $refused, $try([$item('StorageNode', 3)->set('ip', '10.9.0.7')->set('pass', 'q'), 'save']));

$start();
$pdo->exec('DELETE FROM `imageStorePlaces`');
$is('no store of another group on record: saved with no connection', ['saved', []], [$try([$new('nas/images', 3), 'save']), StoreIdSsh::$connects]);

// ---- who asks -----------------------------------------------------------------
$start($onStore + ['ngmGroupID' => 2]);
$signIn(['storagenode.edit']);
$is('a user who cannot see the other node gets no names', [409, CLASH_HIDDEN], $try([$item('StorageNode', 3)->set('storagegroupID', 3), 'save']));
$request();
$signIn(['storagenode.edit', 'storagenode.view']);
$is('control: one who sees it gets them', $refused, $try([$item('StorageNode', 3)->set('storagegroupID', 3), 'save']));

$start($onStore + ['ngmGroupID' => 2]);
$signIn(['storagenode.edit', 'storagenode.view']);
[$foreign] = storeSshdSecond();
$is('a new port of a user without full access: saved, and FOG connects to nothing', ['saved', [], []], [
    $try([$item('StorageNode', 3)->set('storagegroupID', 3)->set('sshport', $foreign), 'save']), StoreIdSsh::$connects, StoreIdSsh::$greetings
]);
foreach (['ip' => '10.9.0.66', 'user' => 'root', 'pass' => 'new'] as $field => $value) {
    $start($onStore + ['ngmGroupID' => 2]);
    $signIn(['storagenode.edit', 'storagenode.view']);
    $is("nor for a new $field, which the save itself refuses", [403, []], [
        $try([$item('StorageNode', 3)->set('storagegroupID', 3)->set($field, $value), 'save'])[0], StoreIdSsh::$greetings
    ]);
}
$request();
$is('control: with full access it asks at the new port', [$refused, '10.9.0.3'], [
    $try([$item('StorageNode', 3)->set('storagegroupID', 3)->set('sshport', $foreign), 'save']), StoreIdSsh::$connects[0] ?? null
]);

// ---- in a transaction ---------------------------------------------------------
$start();
$is('a save in an open transaction with no answer yet: saved, and nothing is asked', ['saved', []], [
    $try(static function () use ($db, $new) {
        return $db->transaction(static function () use ($new) {
            return $new('nas/images', 3)->save();
        });
    }), StoreIdSsh::$greetings
]);
$start();
$is('the caller asks first', CLASH, StoreClash::refusal(0, [
    'ip' => ' 10.9.0.9', 'sshport' => (string)$port, 'ftppath' => "$disk/nas/images/", 'path' => "$disk/nas/images", 'storagegroupID' => '3', 'user' => $user, 'pass' => 'p'
]));
$is('then the save in the transaction is refused, and nothing is asked in it', [$refused, []], [
    $try(static function () use ($db, $new) {
        return $db->transaction(static function () use ($new) {
            return $new('nas/images', 3)->save();
        });
    }), $inside->getArrayCopy()
]);

// ---- REST ---------------------------------------------------------------------
$_SERVER['REQUEST_URI'] = '/fog/storagenode';
$body = static function (array $fields): void {
    RouteRequest::useBody((object)$fields);
};
$create = [
    'name' => 'new', 'ip' => '10.9.0.9', 'path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images", 'snapinpath' => '/snapins',
    'user' => $user, 'pass' => 'p', 'sshport' => $port, 'storagegroupID' => 3
];
$start();
$body($create);
$is('REST create: refused, and nothing is asked in the transaction', [$refused, [], 3], [
    $try(static function () {
        return RouteEntityWrite::create('storagenode');
    }), $inside->getArrayCopy(), $count()
]);
$t->check('and it did ask', [] !== StoreIdSsh::$signIns);
$start();
$body(['storagegroupID' => 2] + $create);
$is('control: in the group of the other node it is made', 'saved', $try(static function () {
    return RouteEntityWrite::create('storagenode');
}));
$edit = static function () use ($try) {
    return $try(static function () {
        RouteEntityWrite::edit(fogRequestScope(), 'storagenode', 3);
        return true;
    });
};
$start();
$before = $row(3);
$body(['path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images"]);
$is('REST edit: refused, and nothing is asked in the transaction', [$refused, [], $before], [$edit(), $inside->getArrayCopy(), $row(3)]);
$t->check('and it did ask', [] !== StoreIdSsh::$signIns);
$request();
$body(['path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images", 'storagegroupID' => 2]);
$is('control: with the group of the other node it is saved', 'saved', $edit());
$start($onStore);
$body(['ip' => '10.9.0.7']);
$is('REST: a new address with no password is refused, and the stored one goes nowhere', [400, [], []], [
    $edit()[0], StoreIdSsh::$greetings, StoreIdSsh::$connects
]);
$request();
$body(['ip' => '10.9.0.7', 'pass' => 'p']);
$is('control: with the password it asks there', [$refused, '10.9.0.7'], [$edit(), StoreIdSsh::$connects[0] ?? null]);

$start($onStore + ['ngmGroupID' => 2]);
FogTestHarness::setStatic('FOGBase', 'reqmethod', 'PUT');
$body(['ids' => [1, 3], 'storagegroupID' => 3]);
$join = static function () use ($try) {
    return $try(static function () {
        RouteJoining::joining(fogRequestScope(), 'storagenode');
        return true;
    });
};
$is('REST bulk edit: refused, nothing is asked in the transaction, and no node moved', [$refused, [], '1', '2'], [
    $join(), $inside->getArrayCopy(), (string)$row(1)['ngmGroupID'], (string)$row(3)['ngmGroupID']
]);
$t->check('and it did ask', [] !== StoreIdSsh::$signIns);
$start($onStore + ['ngmGroupID' => 2]);
unlink("$disk/nas/images/.fog-store-id");
$body(['ids' => [1, 3], 'storagegroupID' => 3]);
$is('control: with no ID both move', ['saved', '3', '3'], [$join(), (string)$row(1)['ngmGroupID'], (string)$row(3)['ngmGroupID']]);
$start($onStore + ['ngmGroupID' => 2]);
// With no store on record in another group FOG asks nothing.
$record(1, 'nas', OTHER);
$body(['ids' => [2, 3], 'storagegroupID' => 4]);
$is('REST bulk edit: both nodes of a store move together, and nothing is asked in the transaction', ['saved', [], '4', '4'], [
    $join(), $inside->getArrayCopy(), (string)$row(2)['ngmGroupID'], (string)$row(3)['ngmGroupID']
]);
$t->check('and it did ask', [] !== StoreIdSsh::$signIns);
$start($onStore + ['ngmGroupID' => 2]);
$body(['ids' => [3], 'storagegroupID' => 4]);
$is('control: one of the two alone is refused', [$refused, [], '2'], [$join(), $inside->getArrayCopy(), (string)$row(3)['ngmGroupID']]);

// A node with an empty required setting opens for its repair (#4571).
$broken = ['ngmPass' => ''];
$start($broken);
$body(['pass' => 'p', 'path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images"]);
$is('REST: the repair of a broken node is refused too, and nothing is asked in the transaction', [$refused, [], ''], [
    $edit(), $inside->getArrayCopy(), $row(3)['ngmPass']
]);
$start($broken);
$body(['pass' => 'p', 'path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images", 'storagegroupID' => 2]);
$is('control: with the group of the other node it is repaired', ['saved', true], [$edit(), '' !== $row(3)['ngmPass']]);
$start($broken + ['ngmIsMasterNode' => '1']);
$setNode(2, 'ngmIsMasterNode', '1');
$body(['pass' => 'p', 'path' => "$disk/nas/images", 'ftppath' => "$disk/nas/images", 'storagegroupID' => 2]);
$got = $edit();
$t->check('a repair that makes a second master is refused, and no node is asked (#4582): ' . json_encode($got), is_array($got) && 409 === $got[0]
    && false !== strpos($got[1], 'node2 is the master node') && [] === StoreIdSsh::$signIns && '' === $row(3)['ngmPass']);
$start($broken + $onStore + ['ngmGroupID' => 2]);
$body(['ids' => [3], 'storagegroupID' => 3, 'pass' => 'p']);
$is('REST bulk edit: the same', [$refused, [], '2'], [$join(), $inside->getArrayCopy(), (string)$row(3)['ngmGroupID']]);
// The page sends only the fields that changed, so the address is the stored one.
$start($broken + $onStore + ['ngmGroupID' => 2]);
$base = $item('StorageNode', 3)->editBaselineData()['fields'];
$is('a save of the page: the same, with the stored address', [$refused, '10.9.0.3'], [
    $try([$item('StorageNode', 3)->setEditBaseline($base)->set('pass', 'p')->set('storagegroupID', 3), 'save']), StoreIdSsh::$connects[0] ?? null
]);
$body([]);

// ---- the import ---------------------------------------------------------------
$import = static function (int $group) use ($create): array {
    unset($create['storagegroupID']);
    return Route::importExportPage('storagenode', 'import')->importText((string)json_encode([
        'format' => 'fog-export', 'version' => 1, 'type' => 'storagenode', 'rows' => [$create + ['storagegroupID' => $group]]
    ]), true);
};
$start();
$text = (string)json_encode($import(3)[1]);
$t->check("the import: the row is refused with the text: $text", false !== strpos($text, 'Two storage groups must not use one image store') && 3 === $count());
$start();
$import(2);
$is('control: in the group of the other node the row is imported', 4, $count());

// ---- the storage group ----------------------------------------------------------
$start($onStore + ['ngmGroupID' => 2]);
$is('a move to another group is refused', $refused, $try(static function () use ($item) {
    return $item('StorageGroup', 3)->addNode([3]);
}));
$is('the node did not move', '2', (string)$row(3)['ngmGroupID']);
$is('both nodes move together', ['saved', '4', '4'], [$try(static function () use ($item) {
    return $item('StorageGroup', 4)->addNode(['2', '3']);
}), (string)$row(2)['ngmGroupID'], (string)$row(3)['ngmGroupID']]);
$request();
$is('a node that is in the group already asks nothing', ['saved', []], [$try(static function () use ($item) {
    return $item('StorageGroup', 4)->addNode([2]);
}), StoreIdSsh::$greetings]);
$start($onStore + ['ngmGroupID' => 2]);
$is('with another node beside it, one of the two is still refused', $refused, $try(static function () use ($item) {
    return $item('StorageGroup', 4)->addNode([1, 3]);
}));

$groupPage = static function (int $group, array $nodes): array {
    $fields = ['confirmadd' => '1', 'additems' => $nodes];
    efdRequest('storagegroup', 'storagegroup-storagenode', $fields);
    $GLOBALS['filter_input_array_fixture'] = $fields;
    $GLOBALS['id'] = $group;
    $page = new class extends \FOG\Pages\StorageGroupManagement {
        use EfdPageStub;
    };
    try {
        $page->editPost();
    } catch (EfdSent $sent) {
        return [(int)$sent->status, $sent->body['error'] ?? null];
    }
    return [0, null];
};
$start($onStore + ['ngmGroupID' => 2]);
$is('the page of the storage group: refused, and nothing is asked in the transaction', [[400, CLASH], [], '2'], [
    $groupPage(3, ['3']), $inside->getArrayCopy(), (string)$row(3)['ngmGroupID']
]);
$t->check('and it did ask', [] !== StoreIdSsh::$signIns);
$request();
$is('control: both nodes at one time', [[202, null], [], '4'], [$groupPage(4, ['2', '3']), $inside->getArrayCopy(), (string)$row(3)['ngmGroupID']]);

// ---- a new storage pool ---------------------------------------------------------
$pool = static function (int $group) use ($start, $pdo, $dir, $disk): void {
    $start(['ngmGroupID' => $group]);
    $pdo->prepare('INSERT INTO `nodeIdentities` (`niNodeID`, `niPublicKey`, `niFingerprint`, `niSshHostKeys`) VALUES (3, ?, ?, ?)')
        ->execute(['k', str_repeat('a', 64), PoolSshStub::hostKey()]);
    PoolSshStub::world($dir, [], [$disk => 'abcd-1234']);
};
$pool(3);
$folder = "$disk/nas/images";
$is('the check of a new pool says it', true, in_array(['code' => 409, 'text' => CLASH], StoragePools::check(3, $folder)['problems'], true));
$is('and the add is refused', $refused, $try(static function () use ($folder) {
    return StoragePools::add(3, $folder, 0, true);
}));
$is('with no record', 0, (int)$pdo->query('SELECT COUNT(*) FROM `storageNodePaths`')->fetchColumn());
$pool(2);
$is('control: in the group of the other node there is no such problem', false, in_array(CLASH, array_column(StoragePools::check(3, $folder)['problems'], 'text'), true));
$is('and it is added', 'saved', $try(static function () use ($folder) {
    return StoragePools::add(3, $folder, 0, true);
}));

StoreIdSsh::$onCall = null;
$t->finish();
