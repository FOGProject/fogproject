<?php
/**
 * The pass of FOGFileDeleter that gives each image store its ID (#4177).
 *
 * THE RISK. The record of an ID is the evidence that a share is not mounted.
 * A pass that writes the ID of a share into the local folder below it, or that
 * replaces the record with what this folder shows, lets a delete take the files
 * of a live image. And a pass that stops at one node, or writes to the database
 * each time, harms a server with nothing to do.
 *
 * The real StoreIdPass and FileDeleter run against a real database and a real
 * sshd, with the three nodes of tests/lib/store-pass-rig.php.
 * tests/store-hang-db.test.php has a node that hangs.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), ext-ssh2 and sshd. A
 * run without them prints SKIP, but no sshd or ext-ssh2 fails in CI. Its
 * scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-id-pass-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store ID pass DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Service\FileDeleter;
use FOG\Service\NodeWrites;
use FOG\Util\StoreId;
use FOG\Util\StoreIdPass;
use FOG\Util\StoreNodes;
use FOG\Util\StoreUser;

[
    'pdo' => $pdo, 'port' => $port, 't' => $t, 'closed' => $closed, 'faults' => $faults, 'disk' => $disk, 'mark' => $mark, 'text' => $text,
    'copied' => $copied, 'addNode' => $addNode, 'addPool' => $addPool, 'addImage' => $addImage, 'setNode' => $setNode,
    'reset' => $reset, 'records' => $records, 'record' => $record, 'copy' => $copy, 'isClean' => $isClean, 'pass' => $pass,
    'service' => $service, 'logged' => $logged, 'delete' => $delete, 'image' => $image
] = require __DIR__ . '/lib/store-pass-rig.php';

/** Whether node 1 keeps the files of that image, asked for both folders above them. */
$keeps = static function (string $label) use ($t, $delete, $disk): void {
    foreach (['images', 'images/win'] as $folder) {
        $out = $delete(1, $folder);
        $t->check("$label: \"$folder\" of the other node stays: " . json_encode($out), FileDeleter::DELETED !== $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));
    }
};
/** The share of node 2 goes: its path is the local folder below, with this ID file. */
$unmount = static function (?string $have) use ($disk, $mark): void {
    unlink("$disk/mount/images");
    $mark('mount/images', $have);
    clearstatcache(true);
};

// ---- the first pass, and one with nothing to do ---------------------------------------------
$reset();
file_put_contents("$disk/nas/.mntcheck", "text of a person\n");
$pass();
$got = $records();
$t->check(
    'each store has its ID, and the record has the same one: ' . json_encode($got),
    $got === ['1 nas' => $text('nas'), '2 mount/images' => $text('nas/images'), '3 apart' => $text('apart')]
        && 3 === count(array_unique(array_filter($got, [StoreId::class, 'isId'])))
);
$t->check('and .mntcheck stays', "text of a person\n" === file_get_contents("$disk/nas/.mntcheck"));
$writes = static function (): string {
    $rows = FogTestHarness::getStatic('FOGBase', 'DB')->link()->query(
        "SHOW SESSION STATUS WHERE `Variable_name` IN ('Com_insert', 'Com_update', 'Com_delete', 'Com_replace')"
    )->fetchAll(\PDO::FETCH_KEY_PAIR);
    return json_encode($rows);
};
$t->check(
    'each store has a copy, others can read both files, and no probe file is left',
    $got === ['1 nas' => $copied('nas'), '2 mount/images' => $copied('nas/images'), '3 apart' => $copied('apart')]
        && 0644 === (fileperms("$disk/nas/.fog-store-id") & 0777) && 0644 === (fileperms("$disk/nas/.fog-store-id.copy") & 0777) && $isClean()
);
$t->check('and nothing is in the dev folder', ['.', '..', '.mntcheck'] === scandir("$disk/nas/dev"));
$before = $writes();
$pass();
$t->check('a pass with nothing to do writes nothing to the database: ' . $writes(), $before === $writes() && $got === $records());
$t->check('it signs in to each node once: ' . json_encode(StoreIdSsh::$signIns), ['10.9.0.1', '10.9.0.2', '10.9.0.3'] === StoreIdSsh::$signIns);
$t->check(
    'and it opens each ID file and each copy once: ' . json_encode(StoreIdSsh::$opened),
    [
        "$disk/nas/.fog-store-id", "$disk/nas/.fog-store-id.copy",
        "$disk/mount/images/.fog-store-id", "$disk/mount/images/.fog-store-id.copy",
        "$disk/apart/.fog-store-id", "$disk/apart/.fog-store-id.copy"
    ] === StoreIdSsh::$opened
);
$t->check('and logs nothing', '' === file_get_contents($faults));

// ---- no record -------------------------------------------------------------------------------
$reset();
$mark('nas', OLD);
$mark('apart', "text\n");
unlink("$disk/nas/images/.mntcheck");
$pass();
$got = $records();
$t->check('a valid ID is stored, other text gets a new ID, and neither file gives no record: ' . json_encode($got), ['1 nas', '3 apart'] === array_keys($got)
    && OLD === $got['1 nas'] && StoreId::isId($got['3 apart']) && $text('apart') === $got['3 apart']);
$t->check('nothing is written into a folder with neither file, and the log names it', OLD === $text('nas') && null === $text('nas/images')
    && !file_exists("$disk/nas/images/.mntcheck") && 1 === $logged("$disk/mount/images on the storage node node2 has no .mntcheck file"));
foreach (['40 bytes' => 40, '64 bytes' => 64, '100 bytes' => 100] as $label => $size) {
    $reset();
    $mark('apart', str_repeat('b', $size));
    $inode = fileinode("$disk/apart/.fog-store-id");
    $pass();
    $t->check("other text of $label has an ID after one pass, in the same file", StoreId::isId($text('apart')) && $text('apart') === $records()['3 apart']
        && $text('apart') === $copied('apart') && $inode === fileinode("$disk/apart/.fog-store-id") && '' === file_get_contents($faults));
}
foreach (['a link' => 'symlink', 'a folder' => 'mkdir'] as $label => $make) {
    $reset();
    unlink("$disk/nas/.mntcheck");
    'mkdir' === $make ? mkdir("$disk/nas/.mntcheck") : symlink("$disk/apart/.mntcheck", "$disk/nas/.mntcheck");
    $pass();
    $t->check("$label with the name .mntcheck: no ID, and the log names .mntcheck", null === $text('nas') && !isset($records()['1 nas'])
        && 1 === $logged("$disk/nas on the storage node node1 has no .mntcheck file, or a link or a folder"));
}
$reset();
mkdir("$disk/nas/.fog-store-id");
touch("$disk/nas/.fog-store-id/keep");
symlink("$disk/nas/.mntcheck", "$disk/apart/.fog-store-id");
$pass();
$t->check('a folder with the name of the ID file stays, and the log names it', !isset($records()['1 nas']) && is_file("$disk/nas/.fog-store-id/keep")
    && 1 === $logged("$disk/nas on the storage node node1"));
$t->check('a link with that name is replaced', StoreId::isId($text('apart')) && !is_link("$disk/apart/.fog-store-id") && $text('apart') === $records()['3 apart']);

// ---- a record, and no other place has the ID ------------------------------------------------------
foreach (['no ID file' => null, 'an empty file' => '', 'a part of the ID' => substr(OLD, 0, 9), 'other text' => 'a person', 'a link' => false] as $label => $have) {
    // What the second copy has.
    foreach ([OLD, OTHER, '', null] as $was) {
        $reset();
        $record(1, 'nas', OLD);
        $mark('nas', false === $have ? null : $have);
        if (null !== $was) {
            $copy('nas', $was);
        }
        if (false === $have) {
            symlink("$disk/apart/.mntcheck", "$disk/nas/.fog-store-id");
        }
        $start = $text('nas');
        $pass();
        if (OLD === $was) {
            $t->check(
                "a record, $label and the copy of the ID: the same ID is written again, with no warning",
                OLD === $text('nas') && !is_link("$disk/nas/.fog-store-id") && OLD === $records()['1 nas'] && '' === file_get_contents($faults)
            );
            continue;
        }
        $t->check(
            "a record, $label and the copy is " . json_encode($was) . ': nothing is written, and the copy stays',
            $start === $text('nas') && $was === $copied('nas') && OLD === $records()['1 nas'] && 1 === $logged("$disk/nas on the storage node node1")
        );
    }
}
$t->check('no probe file is left', $isClean());

// ---- the second copy -----------------------------------------------------------------------------
foreach (['no copy' => null, 'another ID in the copy' => OTHER, 'other text in the copy' => 'a client', 'a link as the copy' => false] as $label => $have) {
    $reset();
    $mark('nas', OLD);
    $record(1, 'nas', OLD);
    if (false === $have) {
        file_put_contents("$disk/apart/file", 'text');
        symlink("$disk/apart/file", "$disk/nas/.fog-store-id.copy");
    } elseif (null !== $have) {
        $copy('nas', $have);
    }
    $pass();
    $t->check(
        "the store shows the ID on record, and $label: the copy is written, with no warning",
        OLD === $copied('nas') && !is_link("$disk/nas/.fog-store-id.copy") && '' === file_get_contents($faults) && $isClean()
            && (false !== $have || 'text' === file_get_contents("$disk/apart/file"))
    );
}
foreach (['the store takes no file' => false, 'a folder has the name of the copy' => true] as $label => $isFolder) {
    if (!$isFolder && 0 === posix_geteuid()) {
        continue;
    }
    $reset();
    $mark('nas', OLD);
    $record(1, 'nas', OLD);
    $isFolder ? mkdir("$disk/nas/.fog-store-id.copy") : chmod("$disk/nas", 0500);
    $pass();
    $pass();
    $t->check(
        "$label: no copy, one line in the log for two passes, and nothing else changes",
        OLD === $text('nas') && OLD === $records()['1 nas'] && null === $copied('nas') && $isClean()
            && 1 === $logged(".fog-store-id.copy file in the image store $disk/nas on the storage node node1")
    );
}
// The share goes just before the copy is made.
$reset();
$pass();
unlink("$disk/nas/images/.fog-store-id.copy");
$hook = static function (string $path) use (&$hook, $unmount): void {
    if (false !== strpos($path, 'mount/images/.fog-store-id.copy')) {
        $unmount(null);
        return;
    }
    StoreIdSsh::$before = $hook;
};
StoreIdSsh::$before = $hook;
$pass();
$t->check('the share goes before the copy is made: the local folder below it keeps none', !is_link("$disk/mount/images")
    && null === $text('mount/images') && null === $copied('mount/images') && $isClean());
foreach (['no ID file' => null, 'neither file' => false, 'another ID' => OTHER] as $label => $have) {
    $reset();
    $record(1, 'nas', OLD);
    $mark('nas', $have ?: null);
    if (false === $have) {
        unlink("$disk/nas/.mntcheck");
    }
    $pass();
    $pass();
    $t->check(
        "a record and $label: the record stays, and nothing is written: " . json_encode($records()),
        OLD === ($records()['1 nas'] ?? '') && ($have ?: null) === $text('nas')
    );
    $t->check("$label: one line in the log for two passes", 1 === $logged("$disk/nas on the storage node node1"));
    $lines = (string)file_get_contents($faults);
    file_put_contents($faults, preg_replace('/\d{4}-\d\d-\d\d/', '2020-01-01', $lines));
    $pass();
    $t->check("$label: one more on another day", 2 === $logged("$disk/nas on the storage node node1"));
}
// Node 1 has the store of node 2 inside its own one, and no record says so.
foreach (['no ID file' => null, 'an empty ID file' => '', 'other text' => 'a person'] as $label => $have) {
    $reset();
    $image();
    // The local folder is what the store was copied from (rsync -a), before the
    // store had an ID.
    exec('cp -a ' . escapeshellarg("$disk/nas/images") . ' ' . escapeshellarg("$disk/from"));
    $pass();
    $first = $records();
    unlink("$disk/mount/images");
    rename("$disk/from", "$disk/mount/images");
    $mark('mount/images', $have);
    clearstatcache(true);
    $pass();
    $t->check("the share of node 2 is off, and the local folder below it has $label: it does not get the ID", $have === $text('mount/images') && $first === $records());
    $keeps("the share of node 2 is off, and $label");
}
// The local folder is a copy of the whole store. A person deleted only the ID
// file in it, so it still has the second copy.
$reset();
$image();
$addPool(1, 'nas/images');
$pass();
$unmount(null);
$copy('mount/images', (string)$text('nas/images'));
$pass();
$t->check('the share of node 2 is off, and the local folder has the copy: another node shows the store, so it does not get the ID', null === $text('mount/images'));
$keeps('the share of node 2 is off, and the local folder has the copy');
// The same, and node 1 is silent for two passes. Then the queue runs.
$reset();
$image();
$addPool(1, 'nas/images');
$pass();
$first = $records();
$unmount(null);
$copy('mount/images', (string)$text('nas/images'));
$setNode(1, 'ngmSshPort', $closed);
$pass();
$pass();
$t->check('and node 1 is silent: the local folder does not get the ID', null === $text('mount/images') && $first === $records());
$t->check('and node 1 is silent: one line in the log for two passes names its store', 1 === $logged("$disk/mount/images on the storage node node2")
    && 1 === $logged("the image store $disk/nas/images on the storage node node1 had the same ID"));
$setNode(1, 'ngmSshPort', $port);
$keeps('and node 1 answers again');
$pass();
$t->check('and node 1 answers again: still no ID', null === $text('mount/images'));
// The same, and the share of node 1 is off too: node 1 answers from the local
// folder below its own share. Then that share comes back first.
foreach (['an empty folder' => false, 'a folder with .mntcheck' => null, 'other text' => 'a person', 'an ID of its own' => OTHER] as $label => $have) {
    $reset();
    $image();
    $addPool(1, 'nas/images');
    $pass();
    $first = $records();
    $unmount(null);
    $copy('mount/images', (string)$text('nas/images'));
    rename("$disk/nas/images", "$disk/share");
    mkdir("$disk/nas/images");
    if (false !== $have) {
        $mark('nas/images', $have);
    }
    $pass();
    $pass();
    $t->check("both shares are off, and node 1 has $label: the local folder of node 2 does not get the ID", null === $text('mount/images') && $first === $records());
    $t->check("both shares are off, and node 1 has $label: one line in the log for two passes", 1 === $logged("$disk/mount/images on the storage node node2")
        && 1 === $logged("the image store $disk/nas/images on the storage node node1 had the same ID, and "
            . (OTHER === $have ? 'it shows another image store now' : 'FOG cannot tell which store is there now')));
    rename("$disk/nas/images", "$disk/local");
    rename("$disk/share", "$disk/nas/images");
    clearstatcache(true);
    $keeps("both shares are off, node 1 has $label, and its share comes back");
}
$reset();
$image();
$pass();
$first = $text('nas/images');
unlink("$disk/nas/images/.fog-store-id");
$pass();
$t->check('a person deleted the ID file: FOG writes it again, with no warning', StoreId::isId($first) && $first === $text('nas/images') && '' === file_get_contents($faults));
$keeps('the ID file is back');

// ---- a record, and other places have the ID ---------------------------------------------------------
$both = static function (?string $have, bool $hasCopy = true) use ($reset, $image, $mark, $copy, $record, $addPool): void {
    $reset();
    $image();
    $mark('nas/images', $have);
    $hasCopy && $copy('nas/images', OLD);
    $addPool(1, 'nas/images');
    $record(1, 'nas/images', OLD);
    $record(2, 'mount/images', OLD);
};
foreach (['no ID file' => null, 'an empty file' => '', 'other text' => 'a person'] as $label => $have) {
    $both($have);
    $pass();
    $t->check(
        "$label, and both nodes show one folder: the ID is written again, with no warning: " . json_encode($records()),
        OLD === $text('nas/images') && OLD === $records()['1 nas/images'] && OLD === $records()['2 mount/images'] && '' === file_get_contents($faults)
    );
    $keeps("$label, repaired");
    $both(OLD);
    $unmount($have);
    $pass();
    $pass();
    $t->check(
        "$label in the local folder below the share: the ID of the store is not written there",
        $have === $text('mount/images') && OLD === $records()['2 mount/images'] && 1 === $logged("$disk/mount/images on the storage node node2")
    );
    $keeps("$label in the local folder below the share");
    // Two paths of node 2 lead to the one share, so both show the local folder.
    $both(OLD);
    symlink("$disk/mount/images", "$disk/mount/again");
    $addPool(2, 'mount/again');
    $record(2, 'mount/again', OLD);
    $unmount($have);
    $pass();
    $t->check("$label, and a second path to the same local folder: not written either", $have === $text('mount/images'));
    $keeps("$label, and a second path to the same local folder");
    $both($have);
    $setNode(1, 'ngmSshPort', $closed);
    $pass();
    $t->check("$label, and the other node is off: FOG waits for it", $have === $text('nas/images') && OLD === $records()['2 mount/images']
        && 1 === $logged("the image store $disk/nas/images on the storage node node1 had the same ID"));
    $setNode(1, 'ngmSshPort', $port);
    $pass();
    $t->check("$label, and the other node is back: the ID is written again", OLD === $text('nas/images'));
    $both($have, false);
    $pass();
    $t->check("$label and no copy, and both nodes show one folder: that is no proof, so it is not written", $have === $text('nas/images')
        && null === $copied('nas/images') && OLD === $records()['1 nas/images'] && OLD === $records()['2 mount/images']);
}
// The other place does not see this folder. No answer of it allows the repair.
foreach (['is off' => null, 'has no such folder' => null, 'shows the ID in another folder' => OLD, 'shows another ID' => OTHER, 'shows no store' => false] as $label => $have) {
    $reset();
    $mark('pool', OLD);
    $addPool(3, 'pool');
    $record(3, 'pool', OLD);
    $record(1, 'nas', OLD);
    $copy('nas', OLD);
    if ('is off' === $label) {
        $setNode(3, 'ngmSshPort', $closed);
    } elseif ('has no such folder' === $label) {
        rename("$disk/pool", "$disk/moved");
    } elseif (false === $have) {
        array_map('unlink', ["$disk/pool/.fog-store-id", "$disk/pool/.mntcheck"]);
    } else {
        $mark('pool', $have);
    }
    $pass();
    $t->check("the copy has the ID, and the other node $label", null === $text('nas') && OLD === $records()['1 nas']
        && (int)(OLD !== $have) === $logged("the image store $disk/pool on the storage node node3 had the same ID")
        && (int)(OTHER === $have) === $logged('it shows another image store now'));
    if ('is off' === $label) {
        $t->check('and the log says what to do with that node', 1 === $logged('If the storage node node3 is off, switch it on. If it is gone, delete it in FOG.'));
    }
}
if (0 !== posix_geteuid()) {
    $reset();
    $mark('pool', OLD);
    $addPool(3, 'pool');
    $record(3, 'pool', OLD);
    $record(1, 'nas', OLD);
    $copy('nas', OLD);
    chmod("$disk/nas", 0500);
    $pass();
    $pass();
    $t->check('this folder takes no file: no ID, and one line in the log for two passes says so', null === $text('nas')
        && 0 === $logged('had the same ID') && 1 === $logged("$disk/nas on the storage node node1") && 1 === $logged('FOG cannot write a file there'));
}
// The first question allows the repair. At the second one, while the file is
// open, the share of node 2 is off.
foreach (['' => 1, ' and another pass writes the ID' => 0] as $label => $lines) {
    $both(null);
    StoreIdSsh::$onProbe = static function () use ($unmount, $mark, $lines): void {
        StoreIdSsh::$onProbe = static function () use ($unmount, $mark, $lines): void {
            $unmount(null);
            0 === $lines && $mark('nas/images', OLD);
        };
    };
    $pass();
    $t->check("the other place goes during the write$label: $lines lines in the log", null === StoreIdSsh::$onProbe
        && (0 === $lines ? OLD : null) === $text('nas/images') && OLD === $copied('nas/images') && null === $text('mount/images')
        && $lines === $logged("the image store $disk/mount/images on the storage node node2 had the same ID, and FOG cannot tell"));
}
// A new node for a damaged store. A new ID there would be another store for the
// nodes on record.
$both(null);
symlink("$disk/nas/images", "$disk/m5");
symlink("$disk/nas/images", "$disk/m6");
$addNode(5, 'm5');
$record(5, 'm5', OLD);
$setNode(5, 'ngmSshPort', $closed);
$addNode(6, 'm6');
$pass();
$pass();
$t->check('a new node, and one on record is off: nothing is written, and no record is made: ' . json_encode($records()), null === $text('nas/images')
    && OLD === $copied('nas/images') && !isset($records()['6 m6']));
$t->check('and one line in the log for two passes says why', 1 === $logged("The image store $disk/m6 on the storage node node6 ")
    && 1 === $logged("$disk/m6 on the storage node node6 does not show the ID that it had, and FOG does not write it again now: the image store $disk/m5 on the storage node node5"));
$keeps('a new node, and one on record is off');
$setNode(5, 'ngmSshPort', $port);
$pass();
$t->check('and that node is back: the store gets its ID, and the new node a record: ' . json_encode($records()), OLD === $text('nas/images')
    && OLD === ($records()['6 m6'] ?? '') && OLD === $records()['1 nas/images'] && OLD === $records()['5 m5']);
$keeps('and that node is back');
// The new node comes first in the pass, so it writes the ID.
$both(null);
$pdo->exec('DELETE FROM `imageStorePlaces` WHERE `ispNodeID` = 1');
$pass();
$t->check('a new place repairs the store on record: ' . json_encode($records()), OLD === $text('nas/images') && OLD === ($records()['1 nas/images'] ?? '')
    && OLD === $records()['2 mount/images'] && '' === file_get_contents($faults));
// The folder is a copy of a store that is somewhere else.
$reset();
$mark('pool', OLD);
$addPool(3, 'pool');
$record(3, 'pool', OLD);
$copy('nas', OLD);
$pass();
$pass();
$t->check('a new place with the copy of a store that another node shows: nothing is written, and one line says why: ' . json_encode($records()),
    null === $text('nas') && OLD === $copied('nas') && !isset($records()['1 nas'])
    && 1 === $logged("The image store $disk/nas on the storage node node1 has no ID, and its .fog-store-id.copy file has the ID of a store on record"));
if (0 !== posix_geteuid()) {
    $reset();
    $copy('nas', OLD);
    chmod("$disk/nas/.fog-store-id.copy", 0000);
    $pass();
    $pass();
    chmod("$disk/nas/.fog-store-id.copy", 0600);
    $t->check('a new place, and its copy cannot be read: nothing is written, and one line says so', null === $text('nas') && OLD === $copied('nas')
        && !isset($records()['1 nas']) && 1 === $logged("FOG cannot read the .fog-store-id.copy file of the image store $disk/nas on the storage node node1"));
    // The share comes back during the write, with such a copy.
    $reset();
    $opened = '';
    StoreIdSsh::$before = static function (string $path) use ($disk, $copy, &$opened): void {
        $opened = $path;
        $copy('nas', OLD);
        chmod("$disk/nas/.fog-store-id.copy", 0000);
    };
    $pass();
    chmod("$disk/nas/.fog-store-id.copy", 0600);
    $t->check('a copy that cannot be read is there only during the write: nothing is written', "$disk/nas/.fog-store-id" === $opened && null === $text('nas') && OLD === $copied('nas')
        && !isset($records()['1 nas']));
}
foreach (['an ID that is on no record' => OLD, 'other text' => 'a person'] as $label => $have) {
    $reset();
    $copy('nas', $have);
    $pass();
    $t->check("a new place, and its copy has $label: a new ID", StoreId::isId($text('nas')) && OLD !== $text('nas') && $text('nas') === $copied('nas')
        && $text('nas') === $records()['1 nas'] && '' === file_get_contents($faults));
}
// The copy cannot be read at first. FOG asked no other node, so it does not
// repair, also when the copy can be read a moment later.
$reset();
$mark('pool', OLD);
$addPool(3, 'pool');
$record(3, 'pool', OLD);
$record(1, 'nas', OLD);
$copy('nas', OTHER);
StoreIdSsh::$onStat = static function (string $path) use ($disk, $copy): void {
    static $left = 2;
    if ("$disk/nas/.fog-store-id.copy" === $path && 0 === --$left) {
        $copy('nas', OLD);
    }
};
$pass();
StoreIdSsh::$onStat = null;
$t->check('the copy has the ID only at the second look: nothing is written', null === $text('nas') && OLD === $records()['1 nas']);
// Another node writes a valid ID between the look and the write.
$both('');
$hook = static function (string $path) use (&$hook, $mark): void {
    if ('.fog-store-id' === basename($path) && false !== strpos($path, '/images/')) {
        $mark('nas/images', OTHER);
        return;
    }
    StoreIdSsh::$before = $hook;
};
StoreIdSsh::$before = $hook;
$pass();
$t->check('a valid ID that comes in between stays', OTHER === $text('nas/images'));

// ---- another valid ID ----------------------------------------------------------------------------
$reset();
$mark('nas/images', OTHER);
$addPool(1, 'nas/images');
$record(1, 'nas/images', OTHER);
$record(2, 'mount/images', OLD);
$pass();
$pass();
$t->check('another node has the ID, and both show one folder: the record stays all the same: ' . json_encode($records()),
    OLD === $records()['2 mount/images'] && OTHER === $records()['1 nas/images'] && OTHER === $text('nas/images') && OTHER === $copied('nas/images'));
$t->check('one line in the log for two passes, and it names the way for a new disk', 1 === $logged("$disk/mount/images on the storage node node2")
    && 1 === $logged('click "Use as a new image store" for this folder'));

// ---- one node must not stop the others ---------------------------------------------------------------
$reset();
$setNode(1, 'ngmSshPort', $closed);
$record(1, 'nas', OLD);
$said = $service();
$t->check(
    'a node that is off: it keeps its record, and the others get an ID: ' . json_encode($records()),
    OLD === $records()['1 nas'] && $text('nas/images') === ($records()['2 mount/images'] ?? '') && $text('apart') === ($records()['3 apart'] ?? '')
);
$t->check('the queue runs after it', false !== strpos($said, 'to delete found'));
$t->check('the log names the node', 1 === $logged('node1'));
if (0 !== posix_geteuid()) {
    $reset();
    chmod("$disk/nas", 0500);
    $pass();
    $t->check('a read-only store has no record, the others have one: ' . json_encode($records()), ['2 mount/images', '3 apart'] === array_keys($records()));
    $t->check('and the log names it', 1 === $logged("$disk/nas on the storage node node1") && null === $text('nas'));
}
$reset();
$setNode(1, 'ngmIsEnabled', '0');
$record(1, 'nas', OLD);
$pass();
$t->check(
    'a disabled node keeps its record, and FOG does not ask it',
    OLD === $records()['1 nas'] && null === $text('nas') && !in_array('10.9.0.1', StoreIdSsh::$signIns, true) && 3 === count($records())
);

// ---- pools and paths -------------------------------------------------------------------------------------
$reset();
$mark('pool', null);
$addPool(3, 'pool');
$addPool(3, 'apart/');
$pass();
$t->check(
    'a pool has an ID too, and one folder is one place: ' . json_encode($records()),
    ['1 nas', '2 mount/images', '3 apart', '3 pool'] === array_keys($records()) && $text('pool') === $records()['3 pool']
);
$t->check('one sign-in for a node with a pool', 3 === count(StoreIdSsh::$signIns));
$pdo->exec('DELETE FROM `storageNodePaths`');
$mark('apart2', null);
$setNode(3, 'ngmFTPPath', "$disk/apart2");
$pass();
$t->check(
    'the records of a pool that is gone and of an old path are removed: ' . json_encode($records()),
    ['1 nas', '2 mount/images', '3 apart2'] === array_keys($records()) && $text('apart2') === $records()['3 apart2']
);
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3');
$pass();
$t->check('those of a node that is gone too', ['1 nas', '2 mount/images'] === array_keys($records()));

// ---- two passes at once -------------------------------------------------------------------------------------
$twice = static function () use ($reset, $disk, $addNode): void {
    $reset();
    symlink("$disk/nas", "$disk/m4");
    $addNode(4, 'm4');
};
$twice();
StoreUser::clear();
// Just before the first pass makes the file: it read that there is none.
StoreIdSsh::$before = static function (): void {
    StoreIdPass::run();
};
StoreIdPass::run();
$t->check(
    'a second pass that ends inside the first one: ' . json_encode($records()),
    StoreId::isId($text('nas')) && $text('nas') === $records()['1 nas'] && $text('nas') === $records()['4 m4']
);
$twice();
StoreUser::clear();
// The other one wrote later than this one, after this one stored its ID.
$hook = static function () use (&$hook, $records, $mark): void {
    if (isset($records()['1 nas'])) {
        // With the end of the line, as a pass writes it.
        $mark('nas', OTHER . "\n");
        return;
    }
    StoreIdSsh::$before = $hook;
};
StoreIdSsh::$before = $hook;
StoreIdPass::run();
$t->check(
    'another pass wrote its ID over the one of this pass: ' . json_encode($records()),
    OTHER === $text('nas') && OTHER === $records()['1 nas'] && OTHER === $records()['4 m4']
);
$twice();
StoreUser::clear();
// The other one made the file, and its ID comes a moment later.
StoreIdSsh::$before = static function () use ($mark): void {
    $mark('nas', '');
    StoreIdSsh::$before = static function () use ($mark): void {
        $mark('nas', OTHER);
    };
};
StoreIdPass::run();
$t->check(
    'the file of the other pass had no text yet: ' . json_encode($records()),
    OTHER === $text('nas') && OTHER === $records()['1 nas'] && OTHER === $records()['4 m4'] && 0 === $logged('node1')
);

/** The database, with something that runs once after the pass read the records or the folders of the nodes. */
class StorePassDb
{
    /** @var object */
    public $db;
    /** @var \PDO */
    public $pdo;
    /** @var callable|null */
    public $after = null;
    public function link(): self
    {
        return $this;
    }
    public function prepare(string $sql)
    {
        return $this->pdo->prepare($sql);
    }
    public function query(...$args)
    {
        // The ORM calls query() of the handle, and the pass the one of the link.
        if (0 !== strpos((string)$args[0], 'SELECT `isp') && 0 !== strpos((string)$args[0], 'SELECT `ngm')) {
            return $this->db->query(...$args);
        }
        // Buffered: $after writes while the pass still has these rows to read.
        $this->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        $rows = $this->pdo->query($args[0]);
        $this->pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $run = $this->after;
        if ($run && preg_match('/^SELECT `isp| UNION /', $args[0])) {
            $this->after = null;
            $run();
        }
        return $rows;
    }
    public function __call($name, $args)
    {
        return $this->db->$name(...$args);
    }
}
$reset();
$pass();
$real = FogTestHarness::getStatic('FOGBase', 'DB');
$between = new StorePassDb();
$between->db = $real;
$between->pdo = $real->link();
// An admin sets another path, and another pass makes the record of it.
$between->after = static function () use ($mark, $setNode, $record, $disk): void {
    $mark('apart2', OLD);
    $setNode(3, 'ngmFTPPath', "$disk/apart2");
    $record(3, 'apart2', OLD);
};
FogTestHarness::setStatic('FOGBase', 'DB', $between);
$pass();
FogTestHarness::setStatic('FOGBase', 'DB', $real);
$t->check('a record that another pass makes for a new path in between stays: ' . json_encode($records()), OLD === ($records()['3 apart2'] ?? '')
    && null === $between->after);

// ---- from the pass to the delete ------------------------------------------------------------------------------
foreach ([[1, 'images/win', 2, 'win'], [2, 'win', 1, 'images/win']] as list($group, $path, $nodeID, $folder)) {
    $reset();
    mkdir("$disk/nas/images/win");
    file_put_contents("$disk/nas/images/win/d1p1.img", 'data');
    $addImage(5, $path, $group);
    $service();
    $out = $delete($nodeID, $folder);
    $t->check(
        "an image \"$path\" keeps \"$folder\" of the other node: " . json_encode($out),
        FileDeleter::USED === $out['result'] && is_file("$disk/nas/images/win/d1p1.img")
    );
}

// ---- a share that was off at the first pass ----------------------------------------------------------------------
foreach (['an ID of its own' => OTHER, 'no ID file' => null] as $label => $have) {
    $reset();
    $image();
    $mark('nas/images', $have);
    $unmount(null);
    $pass();
    $first = $records()['2 mount/images'];
    rename("$disk/mount/images", "$disk/mount/below");
    symlink("$disk/nas/images", "$disk/mount/images");
    $pass();
    $t->check("the share comes back with $label: the record stays", StoreId::isId($first) && $first === $records()['2 mount/images'] && $have === $text('nas/images'));
    $keeps("the share comes back with $label");
}

// ---- how a pass could give a delete the files of a live image ----------------------------------------------------
// The share of node 2 is off, and a client writes the ID into its dev folder.
foreach (['.fog-store-id', '.fog-store-id.copy'] as $file) {
    // A client cannot write in the folder above it.
    $reset();
    $image();
    $pass();
    $first = $records();
    $unmount(null);
    file_put_contents("$disk/mount/images/dev/$file", $first['2 mount/images']);
    $pass();
    $t->check("a client writes the ID in dev/$file while the share is off: the local folder does not get it", null === $text('mount/images') && $first === $records());
    $keeps("a client writes dev/$file");
}
// Two records of one machine: a pool that is a second path, or a second node.
foreach (['a pool' => 2, 'a second node record' => 4] as $label => $nodeID) {
    $reset();
    $image();
    symlink("$disk/mount/images", "$disk/mount/again");
    2 === $nodeID ? $addPool(2, 'mount/again') : $addNode(4, 'mount/again');
    $pass();
    $first = $records();
    $unmount(null);
    $pass();
    $t->check(
        "the share is off, and $label shows the same local folder: it does not get the ID: " . json_encode($first),
        4 === count($first) && null === $text('mount/images') && $first === $records()
    );
    $keeps("the share is off, and $label shows the same local folder");
}
// While the share is off, an admin adds a second record of that machine. The
// local folder is a new store for it, so it gets an ID of its own.
$reset();
$image();
$pass();
$first = $records()['2 mount/images'];
$unmount(null);
$addNode(4, 'mount/images');
$pass();
$pass();
$t->check('a second record of the machine is new: the record of the first one stays', StoreId::isId($text('mount/images'))
    && $first !== $text('mount/images') && $first === $records()['2 mount/images']);
$keeps('a second record of the machine is new');
// Each disk is there. The pass writes a lost ID again, and the queue of the same
// run must not use what the pass read before that.
$reset();
$addPool(1, 'nas/images');
mkdir("$disk/nas/images/win");
file_put_contents("$disk/nas/images/win/d1p1.img", 'data');
$addImage(6, 'images', 1);
$pass();
unlink("$disk/nas/images/.fog-store-id");
$pass();
$out = $delete(2, 'win', false);
$t->check('the queue after a repair: the image that has the whole store keeps "win": ' . json_encode($out), StoreId::isId($text('nas/images'))
    && FileDeleter::USED === $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));

// The same, but node 1 cannot write in the pool, and node 2 gives the store its
// ID after node 1 read that there is none.
if (0 !== posix_geteuid()) {
    $reset();
    $addPool(1, 'nas/images');
    mkdir("$disk/nas/images/win");
    file_put_contents("$disk/nas/images/win/d1p1.img", 'data');
    $addImage(6, 'images', 1);
    $record(1, 'nas/images', OLD);
    chmod("$disk/nas/images", 0500);
    StoreIdSsh::$onSignIn = static function () use ($disk): void {
        StoreIdSsh::$onSignIn = static function () use ($disk): void {
            chmod("$disk/nas/images", 0700);
            file_put_contents("$disk/nas/images/.fog-store-id", OLD);
        };
    };
    $pass();
    $out = $delete(2, 'win', false);
    $t->check('the queue after the other node wrote the ID: "win" stays: ' . json_encode($out), OLD === $records()['2 mount/images']
        && FileDeleter::USED === $out['result'] && is_file("$disk/nas/images/win/d1p1.img"));
}

// ---- an error at the end of a pass ---------------------------------------------------------------------------------
// The first record is an INSERT, and the second look at a new store updates it.
$reset();
$pdo->exec("CREATE TRIGGER `store_pass` BEFORE UPDATE ON `imageStorePlaces` FOR EACH ROW BEGIN IF NEW.`ispNodeID` = 1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'broken'; END IF; END");
$error = '';
try {
    $pass();
} catch (\Throwable $e) {
    $error = $e->getMessage();
}
$pdo->exec('DROP TRIGGER `store_pass`');
$t->check("an error at the second look at one store does not stop the others: $error", '' === $error
    && null !== $copied('nas/images') && $text('nas/images') === $copied('nas/images') && $text('apart') === $copied('apart'));
$t->check('and the log names the store', 1 === $logged("$disk/nas on the storage node node1"));
$t->check('and the queue gets no old answer', [] === FogTestHarness::getStatic(StoreNodes::class, '_answers'));
// No database at the end of the pass.
$reset();
$pdo->exec('RENAME TABLE `storageNodePaths` TO `away`');
$isBroken = false;
StoreUser::clear();
FogTestHarness::setStatic(StoreNodes::class, '_answers', ['old' => ['/old' => OLD]]);
try {
    StoreIdPass::run();
} catch (\Throwable $e) {
    $isBroken = true;
}
$pdo->exec('RENAME TABLE `away` TO `storageNodePaths`');
$t->check('a pass that ends with an error leaves no old answer', $isBroken && [] === FogTestHarness::getStatic(StoreNodes::class, '_answers'));

// ---- probe files that were left ------------------------------------------------------------------------------------
$name = static function (int $i): string {
    return '.fogstore-' . str_pad(dechex($i), 32, '0', STR_PAD_LEFT);
};
$left = static function () use ($disk): array {
    return array_values(preg_grep('/^\.fogstore-/', scandir("$disk/nas")));
};
$old = static function (string ...$names) use ($disk): void {
    foreach ($names as $file) {
        exec('touch -h -d "2 days ago" ' . escapeshellarg("$disk/nas/$file"));
    }
};
$reset();
$pass();
touch("$disk/nas/" . $name(1));
touch("$disk/nas/" . $name(2));
symlink("$disk/apart/.mntcheck", "$disk/nas/" . $name(3));
mkdir("$disk/nas/" . $name(4));
touch("$disk/nas/" . $name(5) . '0');
touch("$disk/nas/.fogstore-text");
$old($name(1), $name(3), $name(4), $name(5) . '0', '.fogstore-text');
$pass();
$t->check(
    'an old probe file goes. A new one, a link, a folder and other names stay: ' . json_encode($left()),
    [$name(2), $name(3), $name(4), $name(5) . '0', '.fogstore-text'] === $left()
);
$reset();
$pass();
for ($i = 1; $i <= StoreIdPass::PROBES + 2; $i++) {
    touch("$disk/nas/" . $name($i));
    $old($name($i));
}
$pass();
$t->check('a pass removes ' . StoreIdPass::PROBES . ' of them: ' . count($left()), 2 === count($left()));
$pass();
$t->check('and the next pass the others', [] === $left());
// The clock of the file server is ten days behind the one of this server.
touch("$disk/nas/" . $name(1), time() - 10 * 86400 - 3600);
StoreIdSsh::$onStat = static function (string $path) use ($name): void {
    if (StoreId::isProbeName(basename($path)) && $name(1) !== basename($path)) {
        touch($path, time() - 10 * 86400);
    }
};
$pass();
StoreIdSsh::$onStat = null;
$t->check('a probe file that is new for the clock of the file server stays', [$name(1)] === $left());
if (0 !== posix_geteuid()) {
    touch("$disk/nas/" . $name(1));
    $old($name(1));
    chmod("$disk/nas", 0500);
    $pass();
    $t->check('nothing in a folder that takes no file: its clock is not known', [$name(1)] === $left());
}

// ---- a storage node, and a pass that fails ------------------------------------------------------------------------------
$reset();
NodeWrites::useForTest(null, true);
$pass();
NodeWrites::useForTest(null, false);
$t->check('a storage node does nothing', [] === $records() && null === $text('nas') && [] === StoreIdSsh::$signIns);
$pdo->exec('DROP TABLE `imageStorePlaces`');
$said = $service();
$t->check('a pass that fails: the log says it, and the queue runs', false !== strpos($said, 'imageStorePlaces') && false !== strpos($said, 'to delete found'));

$t->finish();
