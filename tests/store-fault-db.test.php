<?php
/**
 * A storage node that fails at any one call, in the checks of the image store
 * IDs (#4177).
 *
 * THE RISK. FOG asks the other nodes whether an image needs a folder. When a
 * "cannot tell" is read as a "no", the delete runs and an image loses its
 * files. A test of a few chosen calls missed that twice. So this one counts the
 * calls to the other node, and lets each of them fail in turn.
 *
 * The real FileDeleter, StoreIdPass and FOGSSH run against a real database and
 * a real sshd (tests/lib/store-pass-rig.php). Only the fault is made up
 * (StoreIdSsh::$onCall), so no run waits. tests/store-hang-db.test.php has the
 * real hangs.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS), ext-ssh2 and sshd. A
 * run without them prints SKIP, but no sshd or ext-ssh2 fails in CI. Its
 * scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/store-fault-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP store fault DB: FOG_TEST_DSN not set\n";
    exit(0);
}

use FOG\Service\FileDeleter;
use FOG\Util\StoreId;
use FOG\Util\StoreNodes;
use FOG\Util\StorePlaces;
use FOG\Util\StoreUser;

[
    'pdo' => $pdo, 't' => $t, 'disk' => $disk, 'mark' => $mark, 'text' => $text, 'copied' => $copied, 'addNode' => $addNode,
    'addImage' => $addImage, 'setNode' => $setNode, 'reset' => $reset, 'records' => $records, 'copy' => $copy, 'pass' => $pass,
    'logged' => $logged, 'delete' => $delete, 'image' => $image, 'faults' => $faults, 'port' => $port
]= require __DIR__ . '/lib/store-pass-rig.php';

const FAULTS = ['hangs, and stays so', 'hangs once', 'is closed once', 'is closed, and the node refuses'];
/**
 * Runs something with a fault at one call to a node.
 *
 * @param string   $address the node
 * @param string   $fault   one of FAULTS
 * @param int      $at      the number of the call, 0 for no fault
 * @param callable $run     what runs
 *
 * @return array [what $run gave, how many calls there were]
 */
$with = static function (string $address, string $fault, int $at, callable $run): array {
    $calls = 0;
    FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
    StoreIdSsh::$onCall = static function (string $of) use (&$calls, $address, $fault, $at): ?string {
        if ($of !== $address) {
            return null;
        }
        $calls++;
        if (0 === $at || $calls < $at || ($calls > $at && FAULTS[0] !== $fault)) {
            return null;
        }
        if (FAULTS[3] === $fault) {
            StoreIdSsh::$refuse = [$address];
        }
        return in_array($fault, [FAULTS[0], FAULTS[1]], true) ? 'hangs' : 'closed';
    };
    $answer = $run();
    StoreIdSsh::$onCall = null;
    StoreIdSsh::$refuse = [];
    return [$answer, $calls];
};

// ---- a delete, and the other node fails -----------------------------------------------------------------------------
/**
 * Fails each call to the other node in one delete.
 *
 * @param string $label   what the other node has
 * @param int    $nodeID  the node that deletes
 * @param string $path    the folder, which an image on the other node needs
 * @param string $folder  the same folder below $disk
 * @param string $address the other node
 * @param string $shows   the ID file whose first look can show the store, ''
 *                        when the delete waits for each "cannot tell"
 */
$sweep = static function (string $label, int $nodeID, string $path, string $folder, string $address, string $shows) use ($t, $delete, $with, $disk): void {
    /** @var \ArrayObject<string, true> $texts what the deletes that wait say, since the last fault */
    $texts = new \ArrayObject();
    $run = static function () use ($delete, $nodeID, $path, $disk, $folder, $texts): string {
        @mkdir("$disk/$folder");
        file_put_contents("$disk/$folder/d1p1.img", 'data');
        ['result' => $result, 'text' => $said] = $delete($nodeID, $path);
        if (FileDeleter::FAILED === $result) {
            $texts[$said] = true;
        }
        clearstatcache();
        return $result . (is_file("$disk/$folder/d1p1.img") ? '' : ', and the files are gone');
    };
    // How many calls end before the second look at that ID file.
    /** @var \ArrayObject<int, int> $at the calls at each look at it */
    $at = new \ArrayObject();
    $counted = static function () use ($run, $address, $shows, $disk, $at): string {
        $real = StoreIdSsh::$onCall;
        $count = 0;
        StoreIdSsh::$onCall = static function (string $of) use ($real, &$count, $address): ?string {
            $count += $of === $address ? 1 : 0;
            return $real($of);
        };
        StoreIdSsh::$onStat = static function (string $file) use (&$count, $shows, $disk, $at): void {
            if ("$disk/$shows" === $file) {
                $at[] = $count;
            }
        };
        return $run();
    };
    [$result, $calls] = $with($address, FAULTS[0], 0, $counted);
    StoreIdSsh::$onStat = null;
    $before = (int)($at[1] ?? 0);
    $t->check("$label: with no fault the image needs the folder ($calls calls, $before before the store shows)", FileDeleter::USED === $result
        && $calls > 4 && ('' === $shows || ($before > 3 && $before < $calls)));
    foreach (FAULTS as $fault) {
        $got = [];
        $texts->exchangeArray([]);
        for ($at = 1; $at <= $calls; $at++) {
            $got[$at] = $with($address, $fault, $at, $run)[0];
        }
        // A node that is off is only logged, also when it closes the first call,
        // which is the sign-in. But once the folder showed the ID of the store,
        // the delete waits.
        $off = '' === $shows ? 0 : ([FAULTS[2] => 1, FAULTS[3] => $before][$fault] ?? 0);
        $wrong = [];
        foreach ($got as $at => $result) {
            $isRight = $at <= $off ? 0 === strpos($result, FileDeleter::DELETED) : in_array($result, [FileDeleter::USED, FileDeleter::FAILED], true);
            if (!$isRight) {
                $wrong[$at] = $result;
            }
        }
        $t->check("$label, and a call to its node $fault: " . json_encode($wrong), [] === $wrong);
        // The log names the node, or its folder, and says whether it hangs.
        $says = [
            FAULTS[0] => '/on the storage node node\d does not answer|The storage node node\d does not answer/',
            // The second one is for a session that closes during the probe.
            FAULTS[3] => '/FOG cannot read which image store is at \S+ on the storage node node\d, so an image|FOG cannot tell whether \S+ on the storage node node\d and /'
        ];
        $says[FAULTS[1]] = $says[FAULTS[0]];
        if (isset($says[$fault])) {
            $other = preg_grep($says[$fault], array_map('strval', array_keys($texts->getArrayCopy())), PREG_GREP_INVERT);
            $t->check("$label, and a call to its node $fault: the text says so: " . json_encode($other), 0 < count($texts) && [] === $other);
        }
        if (FAULTS[2] === $fault) {
            // A node closes a session that waits. FOG signs in again.
            $first = array_unique(array_slice($got, 1, max(1, $before - 1)));
            $t->check("$label: FOG signs in again to a node that closed the session: " . json_encode($first), '' === $shows || [FileDeleter::USED] === array_values($first));
        }
    }
};
// Node 4 shows the store of node 3 as root2/whole, and that is an image there.
$reset();
$mark('root2', null);
symlink("$disk/apart", "$disk/root2/whole");
$addNode(4, 'root2');
$addImage(40, 'whole', 4);
$pass();
$sweep('an image is the whole store', 3, 'gone', 'apart/gone', '10.9.0.4', 'root2/whole/.fog-store-id');
// The node answers, but FOG cannot read the folder of another image. Root reads
// each folder.
if (0 !== posix_geteuid()) {
    mkdir("$disk/root2/closed", 0000);
    $addImage(41, 'closed', 4);
    unlink("$disk/root2/whole");
    mkdir("$disk/apart/mine");
    $out = $delete(3, 'mine');
    $t->check('a folder of an image cannot be read: it is only logged, and the delete runs: ' . json_encode($out), FileDeleter::DELETED === $out['result']
        && 1 === $logged("The storage node node4 does not say which image store is at $disk/root2/closed."
            . " The delete in the image store $disk/apart on the storage node node3 runs all the same."));
    // The line says that the delete runs, so only a delete that runs writes it.
    file_put_contents($faults, '');
    mkdir("$disk/apart/mine");
    symlink("$disk/apart", "$disk/root2/whole");
    $addImage(42, 'whole', 4);
    $pdo->exec('DELETE FROM `images` WHERE `imageID` = 40');
    $out = $delete(3, 'mine');
    $t->check('a folder of an image cannot be read, and the next image needs the files: no line: ' . json_encode($out), FileDeleter::USED === $out['result']
        && is_dir("$disk/apart/mine") && 0 === $logged('runs all the same'));
    // A preview looks only at an image with such a name in its path.
    $pdo->exec('DELETE FROM `images`');
    mkdir("$disk/root2/a/mine/closed", 0700, true);
    chmod("$disk/root2/a/mine/closed", 0000);
    $addImage(43, 'a/mine/closed', 4);
    StoreUser::clear();
    StoreIdSsh::forget();
    $binNeeds = [];
    $isAsked = false;
    StoreIdSsh::$onStat = static function (string $file) use (&$isAsked, $disk): void {
        $isAsked = $isAsked || 0 === strpos($file, "$disk/root2/a/mine/closed/");
    };
    $user = StoreUser::folderUser(3, '10.9.0.3', $port, "$disk/apart", 'mine', 0, $binNeeds, true);
    StoreIdSsh::$onStat = null;
    $t->check('a preview finds nobody, and a folder cannot be read: no line', null === $user && $isAsked && 0 === $logged('runs all the same'));
    $out = $delete(3, 'mine');
    $t->check('and the delete that runs: one line: ' . json_encode($out), FileDeleter::DELETED === $out['result'] && 1 === $logged('runs all the same'));
}
// A call that names no path says nothing about a folder.
FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
$ssh = StoreNodes::session(4, "$disk/root2");
StoreIdSsh::$onCall = static function (): string {
    return 'hangs';
};
$isAsked = null !== $ssh && false === $ssh->within('time', false);
StoreIdSsh::$onCall = null;
$t->check('a call with no path hangs: the whole node waits', $isAsked && '' === StoreNodes::hungFolder(4, '/other'));
// Node 2 has the store below the one of node 1.
$reset();
$image();
$pass();
$sweep('an image in a store below', 1, 'images/win', 'nas/images/win', '10.9.0.2', '');

// ---- a repair, and the other node fails -----------------------------------------------------------------------------
// The share of node 2 is off. The local folder below has the second copy of the
// ID and no ID file. Only node 1 can say that it is not the store.
$reset();
$setNode(1, 'ngmFTPPath', "$disk/nas/images");
$setNode(1, 'ngmRootPath', "$disk/nas/images");
$setNode(3, 'ngmIsEnabled', '0');
$pass();
$had = $records();
$id = (string)$text('nas/images');
unlink("$disk/mount/images");
$mark('mount/images', null);
$copy('mount/images', $id);
$run = static function () use ($pass, $text, $copied, $records, $had, $id, $disk): string {
    $pass();
    $isRight = null === $text('mount/images') && $id === $copied('mount/images') && $id === $text('nas/images') && $had === $records();
    @unlink("$disk/mount/images/.fog-store-id");
    return $isRight ? '' : 'the local folder got the ID';
};
[$result, $calls] = $with('10.9.0.1', FAULTS[0], 0, $run);
$t->check("a repair: node 1 shows the store in another folder, so nothing is written ($calls calls)", '' === $result && $calls > 8 && 2 === count($had));
foreach (FAULTS as $fault) {
    $wrong = [];
    for ($at = 1; $at <= $calls; $at++) {
        $wrong[$at] = $with('10.9.0.1', $fault, $at, $run)[0];
    }
    $wrong = array_filter($wrong);
    $t->check("a repair, and a call to node 1 $fault: " . json_encode($wrong), [] === $wrong);
}
// From one call on, the share of node 1 is off too, and node 1 answers from the
// local folder below it.
foreach (['is empty' => false, 'has .mntcheck' => null, 'has other text' => 'a person', 'has an ID of its own' => OTHER] as $label => $have) {
    $wrong = [];
    for ($at = 1; $at <= $calls; $at++) {
        @mkdir("$disk/local");
        if (false !== $have) {
            $mark('local', $have);
        }
        $count = 0;
        FogTestHarness::setStatic(StoreNodes::class, '_hangs', []);
        StoreIdSsh::$onCall = static function (string $of) use (&$count, $at, $disk): ?string {
            if ('10.9.0.1' === $of && ++$count === $at) {
                rename("$disk/nas/images", "$disk/share");
                rename("$disk/local", "$disk/nas/images");
                clearstatcache(true);
            }
            return null;
        };
        $pass();
        StoreIdSsh::$onCall = null;
        $isRight = is_dir("$disk/share") && null === $text('mount/images') && $id === $copied('mount/images') && $had === $records();
        @unlink("$disk/mount/images/.fog-store-id");
        if (is_dir("$disk/share")) {
            rename("$disk/nas/images", "$disk/local");
            rename("$disk/share", "$disk/nas/images");
        }
        clearstatcache(true);
        if (!$isRight || $id !== $text('nas/images')) {
            $wrong[] = $at;
        }
    }
    $t->check("a repair, and node 1 answers from a local folder that $label, from one call on: " . json_encode($wrong), [] === $wrong);
    exec('rm -rf ' . escapeshellarg("$disk/local"));
}
// The same folder with node 1 gone from FOG: the copy is the proof.
$pdo->exec('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$pass();
$t->check('a repair: with no other place on record the ID is written', $id === $text('mount/images'));

// ---- the share of the node goes or comes during its own check -------------------------------------------------------
// The store lost its ID file, and node 2 sees it too. Node 1 has it as a share,
// and below that is a local folder.
$reset();
foreach ([1 => 'mount/images', 2 => 'nas/images'] as $nodeID => $path) {
    $setNode($nodeID, 'ngmFTPPath', "$disk/$path");
    $setNode($nodeID, 'ngmRootPath', "$disk/$path");
}
$setNode(3, 'ngmIsEnabled', '0');
$pass();
$had = $records();
$id = (string)$text('nas/images');
$turn = static function (bool $isOn) use ($disk): void {
    if ($isOn !== is_link("$disk/mount/images")) {
        $isOn ? rename("$disk/mount/images", "$disk/local") : unlink("$disk/mount/images");
        $isOn ? symlink("$disk/nas/images", "$disk/mount/images") : rename("$disk/local", "$disk/mount/images");
    }
    clearstatcache(true);
};
/**
 * One pass, and the share of node 1 changes at some of the calls.
 *
 * @param bool  $isNew   whether node 1 has no record yet
 * @param bool  $isOn    whether the share is there at the start
 * @param bool  $hasCopy whether the local folder is a copy of the store
 * @param int[] $at      the numbers of the calls where it goes or comes
 *
 * @return array [what is in the ID file of the local folder, of the store, and
 *               with no change the number of the first call after the write,
 *               the number of all calls]
 */
$flip = static function (bool $isNew, bool $isOn, bool $hasCopy, array $at) use ($turn, $mark, $copy, $text, $pass, $disk, $id): array {
    $turn(true);
    foreach (['local' => $hasCopy, 'nas/images' => true] as $folder => $isCopy) {
        $mark($folder, null);
        @unlink("$disk/$folder/.fog-store-id.copy");
        $isCopy && $copy($folder, $id);
    }
    StorePlaces::store(1, "$disk/mount/images", $id);
    $isNew && StorePlaces::remove(1, "$disk/mount/images");
    $turn($isOn);
    $calls = 0;
    // The fault of $with(), when there is one.
    $real = StoreIdSsh::$onCall;
    $written = 0;
    StoreIdSsh::$onCall = static function (string $of) use (&$calls, &$written, &$isOn, $at, $turn, $real, $text): ?string {
        $calls++;
        if (0 === $written && [] === $at && StoreId::isId($text('nas/images'))) {
            $written = $calls;
        }
        if (in_array($calls, $at, true)) {
            $turn($isOn = !$isOn);
        }
        return $real ? $real($of) : null;
    };
    $pass();
    StoreIdSsh::$onCall = null;
    $turn(true);
    return [$text('local'), $text('nas/images'), $written, $calls];
};
foreach (['a repair' => false, 'a new place of a store on record' => true] as $label => $isNew) {
    [$local, $store, $calls] = $flip($isNew, true, true, []);
    $t->check("$label: with no change the store gets its ID again ($calls calls)", null === $local && $id === $store && $had === $records() && $calls > 20);
    foreach (['goes' => 0, 'goes, and is back at the next call' => 1] as $how => $more) {
        $wrong = [];
        for ($at = 1; $at <= $calls; $at++) {
            [$local, $store] = $flip($isNew, true, true, 0 === $more ? [$at] : [$at, $at + 1]);
            if (StoreId::isId($local) || (StoreId::isId($store) && $id !== $store) || $id !== $copied('nas/images')) {
                $wrong[] = $at;
            }
        }
        $t->check("$label, and the share $how, at each call: the local folder never gets the ID: " . json_encode($wrong), [] === $wrong);
    }
}
// The share was off, and the local folder has no copy, so it can get a new ID.
// The store must not, and it keeps its second copy: the calls after the write
// of the new ID write the copy of the local folder.
$wrong = [];
$calls = $flip(true, false, false, [])[3];
for ($at = 1; $at <= $calls; $at++) {
    $store = $flip(true, false, false, [$at])[1];
    if ((StoreId::isId($store) && $id !== $store) || $id !== $copied('nas/images')) {
        $wrong[] = $at;
    }
}
$t->check('a new place, and its share comes back at each call: the store gets no new ID and keeps its copy: ' . json_encode($wrong), [] === $wrong && $calls > 32);
// Nobody can tell whether there is a copy. Only the faults that end: after the
// others the node takes no write at all.
foreach ([FAULTS[1], FAULTS[2]] as $fault) {
    $wrong = [];
    for ($at = 1; $at <= $calls; $at++) {
        $store = $with('10.9.0.1', $fault, $at, static function () use ($flip): ?string {
            return $flip(true, true, true, [])[1];
        })[0];
        if ((StoreId::isId($store) && $id !== $store) || $id !== $copied('nas/images')) {
            $wrong[] = $at;
        }
    }
    $t->check("a new place, and a call to its node $fault: the store gets no new ID: " . json_encode($wrong), [] === $wrong);
}

$t->finish();
