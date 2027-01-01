<?php
/**
 * The records of the image stores, and the folders that lead to them (#4248,
 * ADR 0076).
 *
 * THE RISK. A later step skips a copy between two folders of one store. So a
 * copied disk, which has the same ID file, must never be attached to the store
 * of the original. Only a file that FOG makes through one folder and sees
 * through the other attaches a second one. And the pass runs before the delete
 * queue, so an error or a missing table in it must not stop the queue.
 *
 * The real StoreIdPass and FileDeleter run against a real database and a real
 * sshd, with the three nodes of tests/lib/store-pass-rig.php: node 2 has
 * mount/images, which is the folder nas/images of node 1.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), ext-ssh2 and sshd. A
 * run without them prints SKIP, but no sshd or ext-ssh2 fails in CI. Its
 * scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-attachments-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store attachments DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Items\User;
use FOG\Service\NodeWrites;
use FOG\Util\StoreAttachments;
use FOG\Util\StoreIdPass;
use FOG\Util\StoreNodes;
use FOG\Util\StorePlaces;
use FOG\Util\StoreStates;

[
    'pdo' => $pdo, 'port' => $port, 't' => $t, 'closed' => $closed, 'faults' => $faults, 'disk' => $disk, 'mark' => $mark, 'text' => $text,
    'addNode' => $addNode, 'addPool' => $addPool, 'setNode' => $setNode, 'reset' => $reset, 'record' => $record, 'isClean' => $isClean,
    'pass' => $pass, 'service' => $service, 'logged' => $logged
] = require __DIR__ . '/lib/store-pass-rig.php';

/** What the log says about a copy. */
const DIFFERENT = 'have the same image store ID, but they are different folders';

/** The stores: ID => name, '' until a person sets one. */
$stores = static function () use ($pdo): array {
    return $pdo->query('SELECT `istStoreID`, `istName` FROM `imageStores` ORDER BY `istID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
/** The attachments: 'node path' => the ID of the store, null for none. */
$attached = static function () use ($pdo, $disk): array {
    $attached = [];
    foreach ($pdo->query(
        'SELECT `ispNodeID`, `ispPath`, `istStoreID` FROM `imageStorePlaces` LEFT JOIN `imageStores` ON `istID` = `ispAttachedStoreID`'
        . ' ORDER BY `ispNodeID`, `ispID`'
    )->fetchAll(\PDO::FETCH_NUM) as list($nodeID, $path, $id)) {
        $attached[$nodeID . ' ' . str_replace("$disk/", '', $path)] = $id;
    }
    return $attached;
};
/** Everything in the two tables. */
$all = static function () use ($pdo): array {
    return [
        $pdo->query('SELECT * FROM `imageStores` ORDER BY `istID`')->fetchAll(\PDO::FETCH_NUM),
        $pdo->query('SELECT `ispID`, `ispStoreID`, `ispAttachedStoreID` FROM `imageStorePlaces` ORDER BY `ispID`')->fetchAll(\PDO::FETCH_NUM)
    ];
};
/** Attaches a folder by hand, with a store for its ID. */
$attach = static function (int $nodeID, string $path) use ($pdo, $disk): void {
    $pdo->prepare(
        'INSERT IGNORE INTO `imageStores` (`istName`, `istStoreID`, `istCreatedTime`)'
        . " SELECT 'by hand', `ispStoreID`, NOW() FROM `imageStorePlaces` WHERE `ispNodeID` = ? AND `ispPath` = ?"
    )->execute([$nodeID, "$disk/$path"]);
    $pdo->prepare(
        'UPDATE `imageStorePlaces` JOIN `imageStores` ON `istStoreID` = `ispStoreID` SET `ispAttachedStoreID` = `istID`'
        . ' WHERE `ispNodeID` = ? AND `ispPath` = ?'
    )->execute([$nodeID, "$disk/$path"]);
};
/** Nodes 1 and 3 have different folders with one ID. */
$clone = static function () use ($reset, $mark): void {
    $reset();
    $mark('nas', OLD);
    $mark('apart', OLD);
};
/** One pass with a closed port for a node. */
$passWithout = static function (int $nodeID) use ($setNode, $pass, $port, $closed): void {
    $setNode($nodeID, 'ngmSshPort', $closed);
    $pass();
    $setNode($nodeID, 'ngmSshPort', $port);
};

// ---- one folder, and two folders of one share ----------------------------------------------------
$reset();
$pass();
$got = $stores();
$t->check('each folder with an ID makes one store, with no name: ' . json_encode($got), [
    $text('nas') => '', $text('nas/images') => '', $text('apart') => ''
] === $got);
$t->check('and each folder is attached to its own store: ' . json_encode($attached()), [
    '1 nas' => $text('nas'), '2 mount/images' => $text('nas/images'), '3 apart' => $text('apart')
] === $attached());
$t->check('with no probe file, and no line in the log', [] === StoreIdSsh::$probes && '' === file_get_contents($faults));

foreach (['one pass' => false, 'two passes' => true] as $label => $isLate) {
    $reset();
    $addPool(1, 'nas/images');
    if ($isLate) {
        $passWithout(2);
        $t->check('node 2 is off: only the folder of node 1 is attached', !isset($attached()['2 mount/images']) && '' === $stores()[$text('nas/images')]);
        file_put_contents($faults, '');
    }
    $pass();
    $id = $text('nas/images');
    $t->check("two folders of one share give one store with two attachments in $label: " . json_encode($attached()), 3 === count($stores())
        && '' === $stores()[$id] && [$id, $id] === [$attached()['1 nas/images'], $attached()['2 mount/images']]);
    $t->check("$label: one probe file, that is gone, and no line in the log", 1 === count(StoreIdSsh::$probes) && $isClean() && '' === file_get_contents($faults));
}

// ---- nothing to do ---------------------------------------------------------------------------------
$before = $all();
$writes = static function () use ($pdo): array {
    return $pdo->query(
        "SHOW SESSION STATUS WHERE `Variable_name` IN ('Com_insert', 'Com_update', 'Com_update_multi', 'Com_delete', 'Com_delete_multi', 'Com_begin')"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$count = $writes();
$pass();
$t->check('every folder is attached: a second pass writes nothing and makes no probe file: ' . json_encode($writes()), $count === $writes()
    && $before === $all() && [] === StoreIdSsh::$probes);

// A storage node has the code too. There is a folder to attach and an unused store.
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL WHERE `ispNodeID` = 3');
$pdo->exec("INSERT INTO `imageStores` (`istName`, `istStoreID`, `istCreatedTime`) VALUES ('unused', '" . OTHER . "', NOW())");
$before = $all();
NodeWrites::useForTest(null, true);
StoreAttachments::run();
NodeWrites::useForTest(null, false);
$isSame = $before === $all();
StoreAttachments::run();
$t->check('on a storage node it does nothing', $isSame && $before !== $all() && '' === file_get_contents($faults));

// ---- the name, and a store that is there ---------------------------------------------------------------
$reset();
$pass();
$t->check('a new store has an empty name', [''] === array_values(array_unique($stores())) && 3 === count($stores()));
// As a person does it on the Image Stores page.
$before = $attached();
$pdo->exec("UPDATE `imageStores` SET `istName` = 'Main NAS' WHERE `istStoreID` = '" . $text('apart') . "'");
$pass();
$t->check('a pass keeps the name that a person set, and each attachment', 'Main NAS' === $stores()[$text('apart')] && $before === $attached());
$reset();
$mark('nas', OLD);
$pdo->exec("INSERT INTO `imageStores` (`istName`, `istStoreID`, `istCreatedTime`) VALUES ('of another pass', '" . OLD . "', NOW())");
$pass();
$t->check('a store with the ID and no folder takes the folder: no second store', 'of another pass' === ($stores()[OLD] ?? '') && 3 === count($stores())
    && OLD === $attached()['1 nas'] && '' === file_get_contents($faults));

// ---- a copy with the same ID -----------------------------------------------------------------------------
$clone();
$pass();
$pass();
$t->check('two different folders with one ID give one store with one attachment: ' . json_encode($attached()), '' === $stores()[OLD]
    && OLD === $attached()['1 nas'] && null === $attached()['3 apart'] && 2 === count($stores()));
$t->check('and one line in the log for two passes, with both nodes and both folders', 1 === $logged(DIFFERENT)
    && 1 === $logged("The folder $disk/apart of the storage node node3 and the folder $disk/nas of the storage node node1 " . DIFFERENT) && $isClean());
file_put_contents($faults, preg_replace('/\d{4}-\d\d-\d\d/', '2020-01-01', (string)file_get_contents($faults)));
$pass();
$t->check('and one more on another day', 2 === $logged(DIFFERENT));
if (0 !== posix_geteuid()) {
    $clone();
    $pass();
    file_put_contents($faults, '');
    chmod("$disk/apart", 0500);
    $pass();
    $t->check('the copy takes no probe file: the attached folder gets it, and the answer is the same', null === $attached()['3 apart'] && 1 === $logged(DIFFERENT)
        && 2 === count(StoreIdSsh::$probes) && 0 === strpos(StoreIdSsh::$probes[1], "$disk/nas/"));
    // One folder, and the first probe file finds it read-only.
    $reset();
    $addPool(1, 'nas/images');
    $passWithout(2);
    StoreIdSsh::$onProbe = static function () use ($disk): void {
        chmod("$disk/nas/images", 0500);
        StoreIdSsh::$onProbe = static function () use ($disk): void {
            chmod("$disk/nas/images", 0700);
        };
    };
    $pass();
    $t->check('a folder that takes no probe file is attached by the one of the other folder', 2 === count(StoreIdSsh::$probes)
        && $text('nas/images') === $attached()['2 mount/images'] && 0 === $logged(DIFFERENT));
}

// ---- two passes at the same time ---------------------------------------------------------------------------
$clone();
$passWithout(3);
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL');
$pdo->exec('DELETE FROM `imageStores`');
$record(3, 'apart', OLD);
unlink("$disk/nas/.fog-store-id");
// Without the second copy, the pass itself does not put the ID back.
unlink("$disk/nas/.fog-store-id.copy");
$inner = null;
StoreIdSsh::$onStat = static function (string $path) use ($disk, $mark, $attached, &$inner): void {
    $isAttaching = in_array(StoreAttachments::class, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'class'), true);
    if (!$isAttaching || "$disk/apart/.fog-store-id" !== $path) {
        return;
    }
    StoreIdSsh::$onStat = null;
    $before = $attached();
    $mark('nas', OLD);
    StoreIdPass::run();
    $inner = [$before, $attached()];
};
$pass();
StoreIdSsh::$onStat = null;
$t->check('a second pass runs during the look at the copy, and attaches the other folder: ' . json_encode($inner), null !== $inner
    && null === $inner[0]['1 nas'] && null === $inner[0]['3 apart'] && OLD === $inner[1]['1 nas'] && null === $inner[1]['3 apart']);
$t->check('so the first pass does not attach the copy: ' . json_encode($attached()), OLD === $attached()['1 nas'] && null === $attached()['3 apart']
    && '' === $stores()[OLD] && 1 === $logged(DIFFERENT));
// The same, but the other pass attaches its folder after the first pass found none
// and before it has the lock. A trigger is that other pass.
$clone();
$passWithout(3);
$record(3, 'apart', OLD);
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL');
$pdo->exec(
    'CREATE TRIGGER other_pass BEFORE INSERT ON `imageStores` FOR EACH ROW UPDATE `imageStorePlaces`'
    . ' SET `ispAttachedStoreID` = (SELECT `istID` FROM `imageStores` WHERE `istStoreID` = NEW.`istStoreID`)'
    . ' WHERE `ispNodeID` = 1 AND `ispStoreID` = NEW.`istStoreID`'
);
$setNode(2, 'ngmSshPort', $closed);
$passWithout(1);
$pdo->exec('DROP TRIGGER other_pass');
$t->check('another pass attaches a folder just before the lock: the copy is not attached: ' . json_encode($attached()), OLD === $attached()['1 nas']
    && null === $attached()['3 apart'] && 1 === count(array_keys(array_keys($stores()), OLD, true)));

// ---- more than one attached folder ---------------------------------------------------------------------------
// Node 5 has the folder of node 1 under another path. Node 1 and node 3 are
// attached by hand, as two disks that were one store before.
foreach (['first' => [1, 3], 'last' => [3, 1]] as $label => $order) {
    $clone();
    symlink("$disk/nas", "$disk/link");
    $addNode(5, 'link');
    foreach ($order as $nodeID) {
        $path = 1 === $nodeID ? 'nas' : 'apart';
        $record($nodeID, $path, OLD);
        $attach($nodeID, $path);
    }
    $pass();
    $t->check("a true that comes $label and a false: the folder is not attached, and the log names the false one", null === $attached()['5 link'] && 1 === $logged(DIFFERENT)
        && 1 === $logged("$disk/link of the storage node node5 and the folder $disk/apart of the storage node node3") && OLD === $attached()['1 nas'] && OLD === $attached()['3 apart']);
    $setNode(3, 'ngmSshPort', $closed);
    $pass();
    $t->check("a true that comes $label and no answer: the folder is attached", OLD === $attached()['5 link'] && OLD === $attached()['3 apart'] && 1 === $logged(DIFFERENT));
}
$clone();
$mark('nas/images', OLD);
foreach ([3 => 'apart', 1 => 'nas'] as $nodeID => $path) {
    $record($nodeID, $path, OLD);
    $attach($nodeID, $path);
}
$pass();
$t->check('two false answers: one line, and it names the folder that was on record first', null === $attached()['2 mount/images'] && 1 === $logged(DIFFERENT)
    && 1 === $logged("$disk/mount/images of the storage node node2 and the folder $disk/apart of the storage node node3"));

// ---- the ID goes between the look and the probe -----------------------------------------------------------------
foreach (['no ID' => null, 'another ID' => OTHER] as $label => $have) {
    foreach (['the new folder' => 'apart', 'the attached folder' => 'nas'] as $which => $folder) {
        $clone();
        $passWithout(3);
        $record(3, 'apart', OLD);
        StoreIdSsh::$onProbe = static function () use ($mark, $folder, $have): void {
            $mark($folder, $have);
        };
        $pass();
        $t->check("$which shows $label at the probe: the folder is not attached, and no line says that it is a copy", null === StoreIdSsh::$onProbe
            && null === $attached()['3 apart'] && OLD === $attached()['1 nas'] && 0 === $logged(DIFFERENT) && $isClean());
    }
}
$reset();
$addPool(1, 'nas/images');
$passWithout(2);
StoreIdSsh::$onProbe = static function () use ($mark): void {
    $mark('nas/images', OTHER);
};
$record(2, 'mount/images', (string)$text('nas/images'));
$pass();
$t->check('one folder that shows another ID at the probe: a true does not count either', null === StoreIdSsh::$onProbe && null === $attached()['2 mount/images']);

// ---- another ID on record ---------------------------------------------------------------------------------------
$reset();
$pass();
$old = (string)$text('apart');
// As a service from before the update does it.
$pdo->exec("UPDATE `imageStorePlaces` SET `ispStoreID` = '" . OTHER . "' WHERE `ispNodeID` = 3");
$passWithout(3);
$t->check('an attachment to a store with another ID is cleared, also while the node is off', null === $attached()['3 apart'] && !isset($stores()[$old])
    && $text('nas') === $attached()['1 nas']);
$mark('apart', OTHER);
$pass();
$t->check('and the folder goes to the store of its ID', OTHER === $attached()['3 apart'] && '' === $stores()[OTHER]);
StorePlaces::store(3, "$disk/apart", OTHER);
$t->check('store() with the same ID keeps the attachment', OTHER === $attached()['3 apart']);
StorePlaces::store(3, "$disk/apart", OLD);
$t->check('store() with another ID clears it at once', null === $attached()['3 apart'] && $text('nas') === $attached()['1 nas']);

// ---- a node that is off, disabled or hangs ------------------------------------------------------------------------
/** @var array<string, callable> $down */
$down = [
    'is off' => static function () use ($setNode, $closed): void {
        $setNode(3, 'ngmSshPort', $closed);
    },
    'is disabled' => static function () use ($setNode): void {
        $setNode(3, 'ngmIsEnabled', '0');
    },
    'hangs' => static function (): void {
        StoreIdSsh::$onCall = static function (string $address): ?string {
            return '10.9.0.3' === $address ? 'hangs' : null;
        };
    },
    'hangs at the probe' => static function (): void {
        StoreIdSsh::$onProbe = static function (): void {
            StoreIdSsh::$onCall = static function (string $address): ?string {
                return '10.9.0.3' === $address ? 'hangs' : null;
            };
        };
    },
];
foreach ($down as $label => $set) {
    $clone();
    $passWithout(3);
    $record(3, 'apart', OLD);
    $set();
    $pass();
    StoreIdSsh::$onCall = StoreIdSsh::$onProbe = null;
    $t->check("a node that $label: its folder is not attached, and no line says that it is a copy", OLD === $attached()['1 nas']
        && null === $attached()['3 apart'] && 0 === $logged(DIFFERENT));
    $reset();
    $pass();
    $before = $attached();
    $set();
    $pass();
    StoreIdSsh::$onCall = StoreIdSsh::$onProbe = null;
    $t->check("a node that $label: its attachment stays", $before === $attached() && $text('apart') === $before['3 apart'] && 3 === count($stores()));
}
$reset();
$pass();
$before = $attached();
unlink("$disk/apart/.fog-store-id");
unlink("$disk/apart/.fog-store-id.copy");
$pass();
$t->check('a folder that does not show its ID keeps its attachment', null === $text('apart') && null !== $before['3 apart'] && $before === $attached());

// ---- "Use as a new image store" ---------------------------------------------------------------------------------------
FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['*']]);
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', new User(1));
}
$reset();
$pass();
$old = (string)$text('apart');
$mark('apart', OTHER);
$pass();
$t->check('a folder with another ID keeps its record and its attachment', $old === $attached()['3 apart']);
StoreStates::renew(3, "$disk/apart", $old, OTHER);
$t->check('renew() clears the attachment of the folder, and of no other', null === $attached()['3 apart'] && $text('nas') === $attached()['1 nas']
    && $text('nas/images') === $attached()['2 mount/images']);
$pass();
$t->check('and the next pass attaches it to the store of the new ID, and removes the old store: ' . json_encode($stores()), OTHER === $attached()['3 apart']
    && !isset($stores()[$old]) && 3 === count($stores()));

// ---- a store that nothing leads to ----------------------------------------------------------------------------------------
$reset();
$pass();
$id = (string)$text('apart');
$pdo->exec('UPDATE `imageStorePlaces` SET `ispAttachedStoreID` = NULL WHERE `ispNodeID` = 3');
$passWithout(3);
$t->check('a store whose folder is not attached now, but has its ID on record, stays', null === $attached()['3 apart'] && '' === ($stores()[$id] ?? null));
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
$pass();
$t->check('a store with no folder left is deleted: ' . json_encode($stores()), !isset($stores()[$id]) && 2 === count($stores()));

FogTestHarness::setStatic('FOGService', 'zzz', 0);
// ---- an error ------------------------------------------------------------------------------------------------------------------
$queue = static function (string $path) use ($pdo, $disk): void {
    mkdir("$disk/apart/$path");
    $pdo->exec("INSERT INTO `fileDeleteQueue` (`fdqPathName`, `fdqPathType`, `fdqStorageGroupID`, `fdqState`, `fdqCreateDate`) VALUES ('$path', 'Image', 3, 1, NOW() - INTERVAL 2 DAY)");
};
$reset();
$pdo->exec('ALTER TABLE `imageStores` CHANGE `istName` `istOther` varchar(250) NOT NULL');
$queue('gone1');
$service();
$pdo->exec('ALTER TABLE `imageStores` CHANGE `istOther` `istName` varchar(250) NOT NULL');
clearstatcache();
$t->check('an error is in the log once, and the delete queue runs after it', 1 === $logged('FOG cannot record which folders lead to an image store') && !is_dir("$disk/apart/gone1")
    && [null] === array_values(array_unique($attached())) && 3 === count($attached()));
$pass();
$t->check('and the next pass attaches', 3 === count(array_filter($attached())));

// ---- before the schema step -------------------------------------------------------------------------------------------------------
$step = array_column(\FOG\Items\Schema::namedSteps(), null, 'id')['gh4248-image-store-records'];
foreach (['the table and the column are' => true, 'only the column is' => false] as $label => $isTable) {
    $reset();
    // The first turn ends with the foreign key of the step.
    $isTable || $pdo->exec('ALTER TABLE `imageStorePlaces` DROP FOREIGN KEY `fk_imageStorePlaces_ispAttachedStoreID`');
    $pdo->exec('ALTER TABLE `imageStorePlaces` DROP COLUMN `ispAttachedStoreID`');
    $isTable && $pdo->exec('DROP TABLE `imageStores`');
    // A service that started before the update: it never saw the column.
    FogTestHarness::setStatic(StorePlaces::class, '_hasAttachments', false);
    \FOG\Db\DatabaseManager::forgetTableColumns();
    $queue($isTable ? 'gone2' : 'gone3');
    $service();
    clearstatcache();
    $ids = array_column($pdo->query('SELECT `ispNodeID`, `ispStoreID` FROM `imageStorePlaces` ORDER BY `ispNodeID`')->fetchAll(\PDO::FETCH_NUM), 1, 0);
    $t->check("$label missing: the pass stores the IDs, the queue runs, and the log is empty: " . file_get_contents($faults), [
        1 => $text('nas'), 2 => $text('nas/images'), 3 => $text('apart')
    ] === $ids && !is_dir("$disk/apart/gone2") && !is_dir("$disk/apart/gone3") && '' === file_get_contents($faults));
    $mark('apart', OTHER);
    StoreNodes::clear();
    StoreStates::renew(3, "$disk/apart", $ids[3], OTHER);
    StorePlaces::store(1, "$disk/nas", OLD);
    $mark('nas', OLD);
    $ids = array_column($pdo->query('SELECT `ispNodeID`, `ispStoreID` FROM `imageStorePlaces` ORDER BY `ispNodeID`')->fetchAll(\PDO::FETCH_NUM), 1, 0);
    $t->check("$label missing: renew() and store() replace the ID", OTHER === $ids[3] && OLD === $ids[1]);
    \Closure::bind(static function () use ($pdo, $step): void {
        foreach ($step['run']() as $do) {
            is_string($do) ? $pdo->exec(portableCreate($pdo, $do)) : $do();
        }
    }, null, \FOG\Items\Schema::class)();
    $pass();
    $t->check("$label missing, and then the step runs: the next pass of the same process attaches: " . json_encode($attached()), [
        '1 nas' => OLD, '2 mount/images' => $text('nas/images'), '3 apart' => OTHER
    ] === $attached());
    StorePlaces::store(3, "$disk/apart", OLD);
    $t->check("$label missing, and then the step runs: store() clears an old attachment", null === $attached()['3 apart']);
}

// ---- who reads the records -----------------------------------------------------------------------------------------------------------
// On purpose a stop for the next step of ADR 0076: a new reader must prove an
// attachment again with a live probe file before it skips a copy or a job. Add
// the file here when it does. ImageStores only shows and names the records: it
// decides nothing about a copy or a job. StoreMinimum gives the pools of a store
// one minimum: with a wrong attachment, that only refuses a capture sooner.
$web = dirname(__DIR__) . '/packages/web';
$readers = [];
foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS)) as $file) {
    $path = substr($file->getPathname(), strlen($web) + 1);
    if ('php' === $file->getExtension() && 0 !== strpos($path, 'vendor/') && 0 !== strpos($path, 'commons/schema')
        && 1 === preg_match('/\bimageStores\b|ispAttachedStoreID/', (string)file_get_contents($file->getPathname()))
    ) {
        $readers[] = $path;
    }
}
sort($readers);
$t->check('no other file reads the records: ' . json_encode($readers), [
    'src/Util/ImageStores.php', 'src/Util/StoreAttachments.php', 'src/Util/StoreMinimum.php', 'src/Util/StorePlaces.php'
] === $readers);

$t->finish();
