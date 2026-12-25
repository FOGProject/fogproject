<?php
/**
 * The passes of the job that deletes the files of an image and then changes
 * its engine (#3643). tests/image-engine-job-request-db.test.php has the
 * request, the retry and the cancel.
 *
 * FOG_TEST_SERIAL: starts processes that cancel a job or end in the middle of a delete, and waits for a held server-wide GET_LOCK; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. A pass deletes files that nobody can get back. It must not delete
 * before every storage node answered, nor a folder that the admin did not
 * confirm, nor one that another image needs. And the engine may change only
 * when every place is proven clean: an image that FOG deploys with the files
 * of the other engine leaves a computer that does not boot.
 *
 * Runs the real ImageEngineJob::runAll() and FileDeleter::deleteOnNode() on
 * real folders. The SSH session works on the local disk, with the real
 * FOGSSH::isGone(). The clock is never waited for: the row moves. The test
 * plays FOGImageVerify: it deletes the row of an archive.
 *
 *  1. A whole job, in both directions.
 *  2. What stops or delays a pass before the first delete.
 *  3. The answers of deleteOnNode(), and the look after it.
 *  4. The start is stored before the delete.
 *  5. The lock, a cancel, and a new job of the same image.
 *  6. Files that come back.
 *  7. The archived generations.
 *  8. The last look and the final transaction.
 *  9. An error in one job, and the log.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-job-run-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine job run DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Db\PDODB;
use FOG\Service\FileDeleter;

// Another process: --child <database> <what>. 'die' runs a pass that ends in
// its first delete. Each other word is a method to call, in order.
if ('--child' === ($argv[1] ?? '')) {
    $rig = new IejRig('image-engine-job-run-db', $argv[2]);
    FogTestHarness::markVerdict();
    if ('die' === $argv[3]) {
        IejSsh::$onDelete = static function () {
            fwrite(STDOUT, "in the delete\n");
            posix_kill(getmypid(), SIGKILL);
        };
        $rig->pass();
        exit(1);
    }
    foreach (explode(' ', $argv[3]) as $method) {
        // 'again' is a request with an old token.
        $calls = ['request' => [$rig, 'request'], 'again' => static function () use ($rig) {
            return $rig->request('old');
        }];
        fwrite(STDOUT, json_encode(isset($calls[$method]) ? $calls[$method]() : $rig->call($method)) . "\n");
    }
    exit(0);
}

$rig = new IejRig('enginejobrun');
$root = $rig->root;
$t = new FogChecks();

$child = static function (string $what) use ($rig): array {
    $proc = proc_open([PHP_BINARY, __FILE__, '--child', $rig->database, $what], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    $said = explode("\n", trim((string)stream_get_contents($pipes[1])));
    array_map('fclose', $pipes);
    proc_close($proc);
    return $said;
};
// The paths of the deletes, without the root folder.
$deletes = static function () use ($root): array {
    return array_map(static function (string $path) use ($root): string {
        return substr($path, strlen($root) + 1);
    }, IejSsh::$deletes);
};
// A job for image 1 with these files.
$start = static function (string ...$files) use ($rig, $t): void {
    $rig->seed();
    $rig->put(...$files);
    $got = $rig->request();
    if (!is_array($got)) {
        $t->check('the job starts: ' . json_encode($got), false);
    }
};
$engine = static function () use ($rig): string {
    $image = $rig->image();
    return $image['imageEngine'] . ' ' . $image['imageDataState'];
};
$gone = static function (int $generation) use ($rig): void {
    $rig->sql("DELETE FROM `imageArchive` WHERE `iaGeneration` = $generation");
};
// The view says that no cancel is possible, and why.
$refused = static function (string $says) use ($rig): bool {
    $got = $rig->call('view');
    return false === $got['canCancel'] && false !== strpos($got['message'], substr($says, 4));
};
// One look of the service for the jobs, as between two passes.
$look = static function (): void {
    $service = (new \ReflectionClass(FileDeleter::class))->newInstanceWithoutConstructor();
    $run = new \ReflectionMethod(FileDeleter::class, '_runEngineJobs');
    $run->setAccessible(true);
    $run->invoke($service);
};
$three = ['n1/win11/d1p1.img', 'n3/win11/d1p1.img', 'n5/win11/d1p1.img'];
$stopped = ['image.engine.delete.stopped', 'failed', '(system)', 'file-deleter', ''];
$changed = ['image.engine.changed', 'allowed', '(system)', 'file-deleter', ''];
// What image 1 is while FOG deletes, and after it.
const BUSY = 'partclone 2';
const DONE = 'wim 1';
const RUNS = '409 FOG deletes files of this image now. Try again in a minute.';
const STUCK = '409 FOG was deleting files of this image and has not finished. If the FOGFileDeleter service is stopped, start it.';

// ----- 1. a whole job

$start('n1/win11/d1p1.img', 'n1/win11.movetmp.img1.gen3/f', 'n1/win11.movetmp/f', 'n1/win11.movetmp.img2.gen3/f', 'n2/win11/f', 'n3/win11/f', 'n4/win11/f', 'n5/win11/f');
$rig->call('cancel');
$rig->pass();
$t->check('a canceled job deletes nothing', 'partclone 0' === $engine() && [] === IejSsh::$hosts);
$rig->archive(2);
$rig->archive(3, 4);
$rig->request();
$before = $rig->image();
$world = $rig->world();
$t->check('a pass gives no error', null === $rig->pass());
$t->check(
    'the source of the replication goes first, then the masters, then the rest: ' . json_encode($deletes()),
    ['n3/win11', 'n1/win11', 'n1/win11.movetmp', 'n1/win11.movetmp.img1.gen3', 'n5/win11', 'n2/win11'] === $deletes()
);
$t->check(
    'the files and the copies of the image are gone, those of another image and of a disabled node are not',
    !$rig->has('n1/win11') && !$rig->has('n5/win11') && $rig->has('n1/win11.movetmp.img2.gen3/f') && $rig->has('n4/win11/f')
    && $rig->has('n1/.mntcheck')
);
$t->check('each place is clean: ' . json_encode($rig->places()), [1 => 'clean', 2 => 'clean', 3 => 'clean', 5 => 'clean'] === $rig->places());
$t->check('then it waits for the generation of an enabled node only: ' . $rig->now(), 'archives archives  2' === $rig->now());
$t->check(
    'and marks only that one',
    ['deleting', 'archived'] === array_column($rig->world()['imageArchive'], 'iaState')
);
$t->check('the start is stored, the image keeps its engine', null !== $rig->job()['iejStarted'] && BUSY === $engine());
$rig->pass();
$t->check('it waits for as long as the generation is there', 'archives archives  2' === $rig->now() && [] === IejSsh::$deletes);
$gone(2);
$rig->pass();
$job = $rig->job();
$t->check('then it settles: ' . $rig->now(), 'settling -' === $rig->now() && null !== $job['iejCleaned'] && BUSY === $engine());
$rig->pass();
$t->check('the time does not start again', $job['iejCleaned'] === $rig->job()['iejCleaned'] && BUSY === $engine());
$rig->settled(115);
$rig->pass();
$t->check('less than 120 seconds is too early', 'settling -' === $rig->now() && BUSY === $engine());
$rig->settled(121);
$t->check('no audit row before the end', [] === $rig->audits());
$rig->pass();
$after = $rig->world();
$t->check('after 120 seconds the engine changes and the job goes: ' . $engine(), DONE === $engine() && null === $rig->job());
$t->check('the image is as after a change of an empty one: ' . json_encode(array_diff_assoc($rig->image(), $before)), array_merge($before, [
    'imageEngine' => 'wim', 'imageDataState' => '1', 'imageGeneration' => '5', 'imageFormat' => '5', 'imageCompress' => '6',
    'imageWimIndex' => '1', 'imageWimAppliedBytes' => '0', 'imageSize' => '', 'imageServerSize' => '0', 'imageCaptureSettings' => null
]) === $rig->image());
$t->check('the other image is as it was', $world['images'][1] === $after['images'][1]);
$t->check('no group has the newest copy', [0, 0, 1] === array_map('intval', array_column($after['imageGroupAssoc'], 'igaNewest')));
$t->check(
    'the generation of the disabled node is gone, and all old checksums',
    [] === $after['imageArchive'] && [$world['imageManifestFiles'][1]['imfID']] === array_column($after['imageManifestFiles'], 'imfID')
);
$t->check(
    'the audit row names who asked: ' . json_encode($rig->audits()),
    [array_merge($changed, ['partclone to wim, files deleted, requested by field-tester'])] === $rig->audits()
);
$rig->pass();
$t->check('nothing is left to do', DONE === $engine() && [] === IejSsh::$hosts);

$rig->seed();
$rig->sql("UPDATE `images` SET `imageEngine` = 'wim', `imageDataState` = 1 WHERE `imageID` = 1");
$rig->put('n2/win11/image.wim');
$rig->request(null, 'partclone');
$rig->pass();
$t->check('from WIM: the files go: ' . $rig->now(), !$rig->has('n2/win11') && 'settling -' === $rig->now());
$rig->settled();
$rig->pass();
$t->check('from WIM to Partclone: ' . $engine(), 'partclone 1' === $engine());

// ----- 2. before the first delete

$node = static function (int $id, string $set) use ($rig) {
    return static function () use ($rig, $id, $set) {
        $rig->node($id, $set);
    };
};
$put = $rig->step('put');
$sql = $rig->step('sql');
$archive = $rig->step('archive');
$both = \Closure::fromCallable([IejRig::class, 'steps']);
$silent = static function (string $address) {
    return static function () use ($address) {
        IejProbe::$silent = [$address];
    };
};
$unmount = static function (int $id) use ($root) {
    return static function () use ($root, $id) {
        unlink("$root/n$id/.mntcheck");
    };
};
$task = "INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES ('t', 1, 1, 1, 1)";
$restore = "INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`) VALUES (1, 2, 2, 'queued')";
$enable = $node(4, "`ngmIsEnabled` = '1'");
// what happens between the request and the first pass => the job after it, and
// the text of a refusal. No file goes in any of them.
foreach ([
    'one node of three is silent' => [$silent('10.0.0.5'), 'queued unknown 5'],
    'one disk of three is not mounted' => [$unmount(3), 'queued unknown 3'],
    'a node that had no data is silent' => [$silent('10.0.0.2'), 'queued unknown 2'],
    'a folder cannot be listed' => [static function () use ($root) {
        IejSsh::$fault['list'] = ["$root/n1/win11"];
    }, 'queued unknown 1'],
    'a folder cannot be read' => [static function () use ($root) {
        IejSsh::$fault['lstat'] = ["$root/n1/win11"];
    }, 'queued unknown 1'],
    // The delete would take the first one too, and keep the second one.
    'a kept copy of a deleted image is beside the folder' => [
        $put('n1/win11.movetmp.img99.gen3/f'), 'failed other_copy 1 n1/win11.movetmp.img99.gen3'
    ],
    'a kept copy of an image in Recently Deleted is beside the folder' => [
        $both($put('n1/win11.movetmp.img7.gen3/f'), static function () use ($rig) {
            binImage($rig->db, 7, 'secret-binned', 'win12');
        }),
        'failed used 1 n1/win11.movetmp.img7.gen3'
    ],
    // Whether a copy of another image is in it cannot be told.
    'a folder in the folder of the image cannot be listed' => [$both($put('n1/win11/sub/f'), static function () use ($root) {
        IejSsh::$fault['list'] = ["$root/n1/win11/sub"];
    }), 'queued unknown 1'],
    'a kept copy of a live image is in a folder' => [$put('n5/win11/sub/office.movetmp.img2.gen3/f'), 'failed copy_inside 5 n5/win11'],
    'no storage node is left' => [$sql('DELETE FROM `nfsGroupMembers`'), 'queued unknown'],
    'a disabled node with files is enabled' => [$both($put('n4/win11/f'), $enable), 'failed new_data 4 n4/win11'],
    'files on a node that had none' => [$put('n2/win11/f'), 'failed new_data 2 n2/win11'],
    'files on a node that had none, and a silent node' => [$both($put('n2/win11/f'), $silent('10.0.0.1')), 'failed new_data 2 n2/win11'],
    'files in a new store of a node' => [
        $both($put('p2/win11/f', 'p2/.mntcheck'), $sql(
            "INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, '$root/p2', '$root/p2', 1)"
        )),
        'failed new_data 1 p2/win11'
    ],
    'the FTP path of a node is another one now' => [
        $both($put('p2/.mntcheck'), $node(1, "`ngmFTPPath` = '$root/p2'")), 'failed node_changed 1 n1/win11'
    ],
    'the address of a node is another one now' => [$node(5, "`ngmHostname` = '10.0.0.55'"), 'failed node_changed 5 n5/win11'],
    'a node is a second name of another one now' => [
        $node(5, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1'"), 'failed node_changed 5 n5/win11'
    ],
    'the store of a node is another pool of it now' => [
        $both($put('p2/.mntcheck'), $node(1, "`ngmFTPPath` = '$root/p2'"), $sql(
            "INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, '$root/n1', '$root/n1', 1)"
        )),
        'failed node_changed 1 n1/win11'
    ],
    'another path' => [$sql("UPDATE `images` SET `imagePath` = 'win12' WHERE `imageID` = 1"), 'failed changed'],
    'another engine' => [$sql("UPDATE `images` SET `imageEngine` = 'wim' WHERE `imageID` = 1"), 'failed changed'],
    'another state' => [$sql('UPDATE `images` SET `imageDataState` = 0 WHERE `imageID` = 1'), 'failed changed'],
    'a task' => [$sql($task), 'failed refused', 'This image has an active task. Wait for it or cancel it.'],
    'a restore' => [$sql($restore), 'failed refused', 'A generation is being restored. Wait until it is done.'],
    'a protection' => [$sql('UPDATE `images` SET `imageProtect` = 1'), 'failed refused', 'This image is protected. Turn off Image Protected first.'],
    'another image with the folder' => [
        $sql("UPDATE `images` SET `imagePath` = 'win11' WHERE `imageID` = 2"), 'failed refused',
        'Another image uses the folder of this image, or a folder inside it. Give each image a folder of its own.'
    ],
] as $what => $case) {
    $start(...$three);
    $case[0]();
    $rig->pass();
    $job = $rig->job();
    $t->check("$what: " . $rig->now() . ' ' . $job['iejReason']['text'], $case[1] === $rig->now() && ($case[2] ?? '') === $job['iejReason']['text']);
    $t->check("$what: no delete on any node: " . json_encode($deletes()), [] === IejSsh::$deletes && null === $job['iejStarted'] && null === $job['iejCleaned']);
    $rows = $rig->audits();
    $isStop = 0 === strpos($case[1], 'failed');
    $t->check(
        "$what: a stop has one audit row, a wait has none: " . json_encode($rows),
        ($isStop ? [array_merge($stopped, ['partclone to wim, requested by field-tester'])] : []) === $rows
    );
    $rig->pass();
    $t->check("$what: the next pass does the same, and writes no more", $case[1] === $rig->now() && $rows === $rig->audits() && [] === IejSsh::$deletes);
}
// What does not stop it.
foreach ([
    'an empty disabled node is enabled' => [$enable, [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'clean', 4 => 'empty']],
    'an empty folder on a node that had no files' => [static function () use ($root) {
        mkdir("$root/n2/win11");
    }, [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'clean']],
    'a kept copy of a deleted image on a node that had no files' => [
        $put('n2/win11.movetmp.img99.gen3/f'), [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'clean']
    ],
    'the files of one node are gone already' => [static function () use ($root) {
        widRemove("$root/n3/win11");
    }, [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'clean']],
    'a node with files was disabled' => [$node(5, "`ngmIsEnabled` = '0'"), [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'delete']],
    'a node with files was removed' => [$sql('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 5'), [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'delete']],
] as $what => list($step, $want)) {
    $start(...$three);
    $step();
    $rig->pass();
    $t->check("$what: the job goes on: " . $rig->now() . json_encode($rig->places()), 'settling -' === $rig->now() && $want === $rig->places());
    $rig->settled();
    $rig->pass();
    $t->check("$what: the engine changes", DONE === $engine());
}
$start(...$three);
$rig->put('n2/win11.movetmp.img99.gen3/f');
$rig->pass();
$t->check('a copy of a deleted image on a node that had no files stays', $rig->has('n2/win11.movetmp.img99.gen3/f') && !$rig->has('n1/win11'));
// The consent for a node that was disabled is still known.
$start(...$three);
$rig->node(5, "`ngmIsEnabled` = '0'");
$rig->pass();
$rig->node(5, "`ngmIsEnabled` = '1'");
$rig->pass();
$t->check('a confirmed node that is enabled again is deleted then: ' . $rig->now(), ['n5/win11'] === $deletes() && 'settling -' === $rig->now());
// So is the one for a node whose values are the old ones again.
$start(...$three);
$rig->node(5, "`ngmHostname` = '10.0.0.55'");
$rig->pass();
$rig->node(5, "`ngmHostname` = '10.0.0.5'");
$rig->call('retry');
$rig->pass();
$t->check('a node with its old address again is deleted then: ' . $rig->now(), 'settling -' === $rig->now() && !$rig->has('n5/win11'));
// A place that was seen clean does not hold the job.
$start(...$three);
$rig->pass();
$rig->node(5, "`ngmHostname` = '10.0.0.55'");
$rig->settled();
$rig->pass();
$t->check('a node gets another address after it was clean: ' . $engine(), DONE === $engine());
// Nor does it hold a retry, which would ask for the old address for ever.
$start(...$three);
$rig->pass();
$rig->node(5, "`ngmHostname` = '10.0.0.55'");
$rig->put('n1/win11/f');
$rig->pass();
$t->check('files came back on another node: ' . $rig->now(), 'failed data_back 1 n1/win11' === $rig->now());
$rig->call('retry');
$t->check(
    'a retry is no order for a place that is not asked any more: ' . json_encode($rig->places()),
    'clean' === ($rig->job()['iejPlaces']["10.0.0.5|22|$root/n5"]['state'] ?? '') && 'delete' === $rig->places()[1]
);
$rig->pass();
$rig->settled();
$rig->pass();
$t->check('and the job ends: ' . $rig->now(), DONE === $engine() && !$rig->has('n1/win11'));
// Two nodes have the place. The first one goes, the second one gets another
// path, so nobody asks for the files any more.
foreach (['the first node' => [1, 2], 'the second node' => [2, 1]] as $what => list($goes, $moves)) {
    $rig->seed();
    $rig->node(2, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1'");
    $rig->put('n1/win11/f', 'p2/.mntcheck');
    $rig->request();
    $rig->sql("DELETE FROM `nfsGroupMembers` WHERE `ngmID` = $goes");
    $rig->node($moves, "`ngmFTPPath` = '$root/p2'");
    $rig->pass();
    $t->check(
        "a place of two nodes, $what is removed and the other one gets another path: " . $rig->now(),
        "failed node_changed $moves n1/win11" === $rig->now() && [] === IejSsh::$deletes && $rig->has('n1/win11/f')
    );
}
// A node that got the place after the request counts too.
$start(...$three);
IejProbe::$silent = ['10.0.0.3'];
$rig->node(2, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1'");
$rig->pass();
IejProbe::$silent = [];
$rig->sql('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
$rig->put('p2/.mntcheck');
$rig->node(2, "`ngmFTPPath` = '$root/p2'");
$rig->pass();
$t->check('a node that got the place later: ' . $rig->now(), 'failed node_changed 2 n1/win11' === $rig->now() && $rig->has('n1/win11/d1p1.img'));
// A disabled node is asked when its group has no other one. It gets the place
// of node 1, which is asked for node 1 only.
$rig->seed();
$rig->node(3, "`ngmIsEnabled` = '0'");
$rig->put('n3/win11/f');
$rig->request();
$rig->node(3, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1'");
$rig->pass();
$t->check(
    'a disabled node gets the place of another node: ' . $rig->now(),
    'failed node_changed 3 n3/win11' === $rig->now() && $rig->has('n3/win11/f')
);
$rig->settled();
$rig->pass();
$t->check('and the engine stays: ' . $engine(), BUSY === $engine());
// New files that something else needs: the admin must not remove them.
// The same when nobody can tell whether that node is this machine.
foreach (['10.0.0.2', 'gone.invalid'] as $host) {
    $rig->seed();
    $rig->put('n1/win11/f');
    $rig->request();
    $rig->put('n2/win11/f');
    $rig->sql(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
        . " VALUES (6, 'node6', 3, '$root/n2/win11', '0', '$host')"
    );
    $rig->pass();
    $t->check(
        "new files that something else needs ($host): " . $rig->now(),
        'failed used 2 n2/win11' === $rig->now() && [] === $deletes() && $rig->has('n2/win11/f')
    );
}
// Two nodes with one address and one store are one place.
$rig->seed();
$rig->node(2, "`ngmHostname` = '10.0.0.1', `ngmFTPPath` = '$root/n1/'");
$rig->put('n1/win11/f');
$rig->request();
$rig->pass();
$t->check(
    'two nodes with one address and one store are one place: ' . json_encode([$deletes(), $rig->places()]),
    ['n1/win11'] === $deletes() && [1 => 'clean', 3 => 'empty', 5 => 'empty'] === $rig->places()
);

// ----- 3. the answer of deleteOnNode(), and the look after it

$bin = static function () use ($rig) {
    binImage($rig->db, 7, 'secret-binned', 'win11');
};
$fault = static function (string $what, string $path) use ($root) {
    return static function () use ($what, $path, $root) {
        IejSsh::$fault[$what] = ["$root/$path"];
    };
};
// Runs when the first look is done, before the first delete.
$late = static function (callable $step) {
    return static function () use ($step) {
        IejSsh::$onClose[4] = $step;
    };
};
// what => [setup, the job after a pass, the places, the deletes]. Node 3 is
// asked to delete first, then 1, then 5.
$clean = [1 => 'clean', 2 => 'empty', 3 => 'clean', 5 => 'clean'];
foreach ([
    'USED: Recently Deleted needs the folder' => [$bin, 'failed used 1 n1/win11', [1 => 'delete', 3 => 'clean', 5 => 'delete'], ['n3/win11']],
    'USED with retry false: a kept copy of a live image is in it' => [
        $late($put('n3/win11/sub/office.movetmp.img2.gen3/f')), 'failed used 3 n3/win11', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'USED with retry false: an image took the folder just now' => [
        $sql("CREATE TRIGGER `iej_take` AFTER UPDATE ON `imageEngineJobs` FOR EACH ROW UPDATE `images` SET `imagePath` = 'win11' WHERE `imageID` = 2 AND NEW.`iejStarted` IS NOT NULL"),
        'failed used 1 n1/win11', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'USED: a disabled record has its store in the folder now' => [
        $sql(
            'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
            . " VALUES (6, 'node6', 3, '$root/n1/win11', '0', '10.0.0.1')"
        ),
        'failed used 1 n1/win11', [1 => 'delete', 3 => 'clean', 5 => 'delete'], ['n3/win11']
    ],
    'FAILED with retry false: a path that it does not take' => [
        $both($sql("UPDATE `images` SET `imagePath` = './win11' WHERE `imageID` = 1", "UPDATE `imageEngineJobs` SET `iejPath` = './win11'")),
        'files delete_failed 3 n3/./win11', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'FAILED: the delete is refused on one node' => [
        $fault('delete', 'n3/win11'), 'files delete_failed 3 n3/win11', [1 => 'clean', 3 => 'delete', 5 => 'clean'], ['n3/win11', 'n1/win11', 'n5/win11']
    ],
    'FAILED: Recently Deleted cannot be read' => [
        $sql('RENAME TABLE `deletedObjects` TO `deletedObjects_gone`'),
        'files delete_failed 3 n3/win11', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'FAILED: the node went down after the look' => [
        $late(static function () {
            IejSsh::$fault['login'] = ['10.0.0.1'];
        }),
        'files delete_failed 1 n1/win11', [1 => 'delete', 3 => 'clean', 5 => 'clean'], ['n3/win11', 'n5/win11']
    ],
    'DELETED with files left' => [
        $fault('delete in part', 'n3/win11'), 'failed left 3 n3/win11', [1 => 'delete', 3 => 'delete', 5 => 'delete'], ['n3/win11']
    ],
    'DELETED, and an image uses a kept copy' => [
        $both($put('n3/win11.movetmp/f'), $sql(
            "UPDATE `images` SET `imagePath` = 'win11.movetmp' WHERE `imageID` = 2",
            'INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (2, 2)'
        )),
        'failed left 3 n3/win11.movetmp', [1 => 'delete', 3 => 'delete', 5 => 'delete'], ['n3/win11']
    ],
    'DELETED, then the node is silent' => [
        static function () {
            IejSsh::$afterDelete = static function ($path) {
                IejProbe::$silent = false === strpos($path, '/n3/') ? IejProbe::$silent : ['10.0.0.3'];
            };
        },
        'files unknown 3', [1 => 'clean', 3 => 'delete', 5 => 'clean'], ['n3/win11', 'n1/win11', 'n5/win11']
    ],
    'GONE' => [
        $late(static function () use ($root) {
            widRemove("$root/n3/win11");
        }),
        'settling -', $clean, ['n1/win11', 'n5/win11']
    ],
    // The folder goes with its disk. deleteOnNode() still sees .mntcheck.
    'GONE, and the disk is not mounted any more' => [
        static function () use ($root) {
            IejSsh::$onClose[4] = static function () use ($root) {
                widRemove("$root/n3/win11");
            };
            IejSsh::$onClose[5] = static function () use ($root) {
                unlink("$root/n3/.mntcheck");
            };
        },
        'files unknown 3', [1 => 'clean', 3 => 'delete', 5 => 'clean'], ['n1/win11', 'n5/win11']
    ],
    'the disk is not mounted any more before the delete' => [
        $late(static function () use ($root) {
            widRemove("$root/n3/win11");
            unlink("$root/n3/.mntcheck");
        }),
        'files delete_failed 3 n3/win11', [1 => 'clean', 3 => 'delete', 5 => 'clean'], ['n1/win11', 'n5/win11']
    ],
    // The next pass asks the new folder.
    'the FTP path of a node changes after the look' => [
        $late($node(3, "`ngmFTPPath` = '$root/n2'")), 'queued -', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'the node goes after the look' => [
        $late($sql('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 3')), 'queued -', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'the image is protected after the look' => [
        $late($sql('UPDATE `images` SET `imageProtect` = 1')), 'failed refused', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
    'the path of the image changes after the look' => [
        $late($sql("UPDATE `images` SET `imagePath` = 'win12' WHERE `imageID` = 1")),
        'failed changed', [1 => 'delete', 3 => 'delete', 5 => 'delete'], []
    ],
] as $what => list($setup, $want, $places, $tried)) {
    $start(...$three);
    if (0 === strpos($what, 'USED with retry false: an image')) {
        // Image 2 is in group 1 only, so node 1 is asked to delete first.
        $rig->sql('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 1 AND `igaStorageGroupID` = 2');
    }
    $setup();
    $rig->pass();
    $rig->sql('DROP TRIGGER IF EXISTS `iej_take`');
    if ([] !== $rig->db->query("SHOW TABLES LIKE 'deletedObjects_gone'")->fetchAll()) {
        $rig->sql('RENAME TABLE `deletedObjects_gone` TO `deletedObjects`');
    }
    $t->check(
        "$what: " . json_encode([$rig->now(), $rig->places(), $deletes()]),
        $want === $rig->now() && $places + [2 => 'empty'] == $rig->places() && $tried === $deletes()
    );
    $t->check("$what: the engine stays", BUSY === $engine());
    $t->check("$what: the job does not say that a delete runs", null === ($rig->job()['iejBusy'] ?? null));
    $isStop = 0 === strpos($want, 'failed');
    $t->check("$what: a stop has an audit row, a wait has none", $isStop === ([] !== $rig->audits()));
    if (0 === strpos($want, 'files')) {
        // The cause goes, and the job ends.
        IejSsh::reset();
        IejProbe::$silent = [];
        touch("$root/n3/.mntcheck");
        if (false !== strpos($what, 'it does not take')) {
            $rig->sql("UPDATE `images` SET `imagePath` = 'win11' WHERE `imageID` = 1");
            $rig->sql("UPDATE `imageEngineJobs` SET `iejPath` = 'win11'");
        }
        $rig->pass();
        $rig->settled();
        $rig->pass();
        $t->check("$what: the next pass goes on: " . $rig->now(), DONE === $engine());
    }
}
// After a start, a silent node does not hold the others, and it holds the end.
$start(...$three);
$rig->sql('UPDATE `imageEngineJobs` SET `iejStarted` = NOW()');
IejProbe::$silent = ['10.0.0.3'];
$rig->pass();
$t->check(
    'after the start one silent node does not hold the others: ' . json_encode([$rig->now(), $deletes()]),
    'files unknown 3' === $rig->now() && ['n1/win11', 'n5/win11'] === $deletes()
);
$rig->pass();
$t->check('and the job waits for it', 'files unknown 3' === $rig->now() && BUSY === $engine() && $rig->has('n3/win11'));
// The reason of a wait that is over must not have an admin disable the node.
$start(...$three);
IejProbe::$silent = ['10.0.0.5'];
$rig->pass();
IejProbe::$silent = [];
$seen = [$rig->now()];
IejSsh::$onDelete = static function () use ($rig, &$seen) {
    $seen[] = $rig->now();
};
$rig->pass();
$t->check('an old reason to wait goes when a delete starts: ' . json_encode($seen), ['queued unknown 5', 'files -', 'files -', 'files -'] === $seen);

// ----- 4. the start is stored before the delete

$start(...$three);
$seen = [];
IejSsh::$onDelete = static function () use ($rig, &$seen) {
    $seen[] = $rig->job()['iejStarted'];
    $seen[] = $rig->job()['iejBusy'] ?? null;
};
$rig->pass();
$t->check(
    'the start, and that a delete runs, are committed before each delete: ' . json_encode($seen),
    6 === count($seen) && [] === array_filter($seen, 'is_null')
);
$start(...$three);
$rig->failing('UPDATE', 'imageEngineJobs', 'NEW.`iejStarted` IS NOT NULL', [$rig, 'pass']);
$t->check(
    'the start is not stored: no delete: ' . json_encode([$rig->now(), $deletes()]),
    [] === IejSsh::$deletes && 'queued internal' === $rig->now() && null === $rig->job()['iejStarted']
);
$rig->sql('CREATE TRIGGER `iej_keep` BEFORE UPDATE ON `imageEngineJobs` FOR EACH ROW SET NEW.`iejStarted` = OLD.`iejStarted`');
$rig->pass();
$rig->sql('DROP TRIGGER `iej_keep`');
$t->check('the start is not stored, with no error: no delete', [] === IejSsh::$deletes && null === $rig->job()['iejStarted']);
$rig->pass();
$t->check('the next pass deletes', ['n3/win11', 'n1/win11', 'n5/win11'] === $deletes());
$start(...$three);
$t->check('a process ends in the delete', ['in the delete'] === $child('die'));
$t->check(
    'the job knows that it started, and the place is still to delete: ' . json_encode($rig->places()),
    null !== $rig->job()['iejStarted'] && 'delete' === $rig->places()[3] && 0 === strpos($rig->now(), 'files')
);
$t->check('nobody knows that it ended, so a cancel is refused: ' . json_encode($rig->call('cancel')), RUNS === $rig->call('cancel') && BUSY === $engine());
$t->check('the view says why: ' . json_encode($rig->call('view')), $refused(RUNS));
// Long after it, the admin reads what to do.
foreach ([9 => RUNS, 11 => STUCK] as $minutes => $says) {
    $rig->sql("UPDATE `imageEngineJobs` SET `iejBusy` = NOW() - INTERVAL $minutes MINUTE");
    foreach (['cancel', 'retry'] as $method) {
        $got = $rig->call($method);
        $t->check("a $method $minutes minutes after the start of the delete: " . json_encode($got), $says === $got);
    }
    $got = $rig->request('old');
    $t->check("a request $minutes minutes after the start of the delete: " . json_encode($got), $says === $got);
    $t->check("the view $minutes minutes after the start of the delete", $refused($says));
}
// The service starts again. With the queue turned off no pass runs, and the
// admin can cancel all the same.
$rig->setting(['FILEDELETEQUEUEGLOBALENABLED' => '0']);
$rig->busy($look);
$t->check('another worker has the lock of the image: it can delete now', null !== $rig->job()['iejBusy']);
$look();
$t->check('no worker has the lock: the job is not busy any more', null === $rig->job()['iejBusy']);
$t->check('that look deletes nothing and starts nothing', 'delete' === $rig->places()[3] && 0 === strpos($rig->now(), 'files'));
$t->check('the view lets the admin cancel', true === $rig->call('view')['canCancel']);
$t->check('a cancel works with the queue turned off', ['state' => 1, 'deleted' => true] === $rig->call('cancel'));
$start(...$three);
$child('die');
$rig->pass();
$t->check('the next pass goes on: ' . $rig->now(), 'settling -' === $rig->now() && null === ($rig->job()['iejBusy'] ?? null));
$t->check('a cancel then gives an image that waits for data', ['state' => 1, 'deleted' => true] === $rig->call('cancel') && 'partclone 1' === $engine());
$start(...$three);
$rig->sql("UPDATE `imageEngineJobs` SET `iejStarted` = '2030-01-01 00:00:00'");
$rig->pass();
$t->check('a later delete does not change the time', '2030-01-01 00:00:00' === $rig->job()['iejStarted'] && 3 === count(IejSsh::$deletes));

// ----- 5. the lock, a cancel, a new job

$start(...$three);
$rig->busy([$rig, 'pass']);
$t->check('the lock is busy: ' . $rig->now(), 'queued busy' === $rig->now() && [] === IejSsh::$deletes);
$rig->pass();
$t->check('the next pass goes on', 'settling -' === $rig->now());
// The capture took the lock after the first look.
$start(...$three);
$name = $rig->db->quote('fog_landing_' . md5($rig->database . '|image|1'));
IejStatement::arm($rig->link, 'GET_LOCK', 2, static function () use ($rig, $name) {
    $rig->one("SELECT GET_LOCK($name, 0)");
});
$rig->pass();
$t->check('the lock is busy before a delete: ' . $rig->now(), IejStatement::disarm() && 'queued busy' === $rig->now() && [] === IejSsh::$deletes);
$rig->one("SELECT RELEASE_LOCK($name)");
// Another image can have the folder of a node: its capture has the lock of
// the folder, and not that of image 1.
$start(...$three);
$name = $rig->db->quote('fog_landing_' . md5('10.0.0.5|' . strtolower(trim("$root/n5/win11", '/'))));
$rig->one("SELECT GET_LOCK($name, 0)");
$rig->pass();
$t->check(
    'the folder of one node is busy: ' . json_encode([$rig->now(), $deletes()]),
    'files busy' === $rig->now() && ['n3/win11', 'n1/win11'] === $deletes() && $rig->has('n5/win11')
);
$rig->one("SELECT RELEASE_LOCK($name)");

$start(...$three);
$said = null;
IejSsh::$onDelete = static function () use ($child, &$said) {
    $said = $said ?? $child('cancel');
};
$rig->pass();
$t->check(
    'a cancel while a delete runs is refused: ' . json_encode($said),
    ['"409 FOG deletes files of this image now. Try again in a minute."'] === $said && 3 === count(IejSsh::$deletes)
);
// Each place takes two locks, and the step before the first delete two.
$start(...$three);
$said = null;
IejStatement::arm($rig->link, 'GET_LOCK', 4, static function () use ($child, &$said) {
    $said = $child('cancel request');
});
$first = $rig->job()['iejID'];
$rig->pass();
$job = $rig->job();
$t->check(
    'a cancel and a new request between two places both work: ' . json_encode($said),
    IejStatement::disarm() && '{"state":1,"deleted":true}' === $said[0] && 'queued' === (json_decode($said[1], true)['state'] ?? '')
    && $first !== $job['iejID']
);
$t->check(
    'the old pass ends, and touches nothing more: ' . json_encode([$deletes(), $rig->places()]),
    ['n3/win11'] === $deletes() && $rig->has('n1/win11') && $rig->has('n5/win11') && null === $job['iejStarted']
    && 'queued -' === $rig->now() && [1 => 'delete', 2 => 'empty', 3 => 'empty', 5 => 'delete'] === $rig->places()
);
$start(...$three);
IejStatement::arm($rig->link, 'GET_LOCK', 4, static function () use ($child) {
    $child('cancel');
});
$rig->pass();
$t->check(
    'a cancel between two places ends the pass: ' . json_encode($deletes()),
    IejStatement::disarm() && ['n3/win11'] === $deletes() && null === $rig->job() && 'partclone 1' === $engine() && [] === $rig->audits()
);

// ----- 6. files that come back

$settling = static function () use ($start, $three, $rig) {
    $start(...$three);
    $rig->pass();
};
foreach ([
    'a file' => ['n1/win11/d1p1.img', 'n1/win11'], 'a hidden file' => ['n1/win11/.x', 'n1/win11'],
    'a kept copy' => ['n1/win11.movetmp.img1.gen4/f', 'n1/win11.movetmp.img1.gen4']
] as $what => list($file, $folder)) {
    $settling();
    $rig->put($file);
    $rig->pass();
    $t->check(
        "$what comes back in the 120 seconds: " . $rig->now(),
        "failed data_back 1 $folder" === $rig->now() && [] === IejSsh::$deletes && null === $rig->job()['iejCleaned'] && BUSY === $engine()
    );
    $t->check(
        "$what comes back: the audit row: " . json_encode($rig->audits()),
        [array_merge($stopped, ['partclone to wim, files deleted, requested by field-tester'])] === $rig->audits()
    );
    $rig->pass();
    $t->check("$what comes back: a stopped job does nothing", $rig->has($file) && [] === IejSsh::$hosts && 1 === count($rig->audits()));
    $rig->call('retry');
    $rig->pass();
    $t->check(
        "$what comes back: a retry deletes it, and the time starts again: " . $rig->now(),
        !$rig->has($file) && 'settling -' === $rig->now() && null !== $rig->job()['iejCleaned'] && BUSY === $engine()
    );
    $rig->pass();
    $t->check("$what comes back: 120 seconds after the retry are not over", BUSY === $engine());
    $rig->settled();
    $rig->pass();
    $t->check("$what comes back: then the engine changes", DONE === $engine());
}
// A pull or a push that writes after the first look of the last pass.
$settling();
$rig->settled();
IejSsh::$onClose[4] = $put('n1/win11/f');
$rig->pass();
$t->check('a file just before the last look: ' . $rig->now(), 'failed data_back 1 n1/win11' === $rig->now() && BUSY === $engine() && $rig->has('n1/win11/f'));
$settling();
$rig->settled();
IejSsh::$onClose[4] = $put('n2/win11/f');
$rig->pass();
$t->check('a file just before the last look, on a node that had none: ' . $rig->now(), 'failed new_data 2 n2/win11' === $rig->now() && BUSY === $engine());
$settling();
$rig->settled();
IejSsh::$onClose[4] = $silent('10.0.0.5');
$rig->pass();
$t->check(
    'a node that is silent at the last look: ' . $rig->now(),
    'settling unknown 5' === $rig->now() && BUSY === $engine() && null === $rig->job()['iejCleaned']
);
IejProbe::$silent = [];
$rig->pass();
$t->check('the 120 seconds start again after it', 'settling -' === $rig->now() && BUSY === $engine());
// A confirmed node that was disabled is enabled just before the last look. The
// first look has three sessions then.
$start(...$three);
$rig->node(5, "`ngmIsEnabled` = '0'");
$rig->pass();
$rig->settled();
IejSsh::$onClose[3] = $node(5, "`ngmIsEnabled` = '1'");
$rig->pass();
$t->check(
    'files that may go are there at the last look: ' . json_encode([$rig->now(), $deletes()]),
    BUSY === $engine() && null === $rig->job()['iejCleaned'] && $rig->has('n5/win11') && [] === $deletes()
);
$rig->pass();
$t->check('the next pass deletes them', ['n5/win11'] === $deletes() && BUSY === $engine());
$settling();
mkdir("$root/n1/win11");
$rig->settled();
$rig->pass();
$t->check('an empty folder is no data', DONE === $engine());

// ----- 7. the archived generations

$source = 'INSERT INTO `imageDeploySources` (`idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`, `idsState`)'
    . " SELECT `iaID`, 'task', 99, 'x', '{}', 'preparing' FROM `imageArchive`";
$none = $both();
// what => [before the request, after it, the job after a pass, its text, the states]
foreach ([
    'an archived one' => [$archive(2), $none, 'archives archives  2', '', ['deleting']],
    'a broken one' => [$archive(2, 1, 'broken'), $none, 'archives archives  2', '', ['deleting']],
    'one whose delete runs' => [$archive(2, 1, 'deleting'), $none, 'archives archives  2', '', ['deleting']],
    'one that is pending now' => [$none, $archive(5, 1, 'pending'), 'archives archives  5', '', ['pending']],
    'two on two nodes' => [$both($archive(2), $archive(3, 5)), $none, 'archives archives  2, 3', '', ['deleting', 'deleting']],
    'one on a disabled node' => [$archive(2, 4), $none, 'settling -', '', ['archived']],
    'one on a disabled node that FOG uses now' => [
        $archive(2, 4), $sql('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0 WHERE `ngmID` < 3'), 'archives archives  2', '', ['archived']
    ],
    'one that is protected now' => [
        $archive(2), $sql('UPDATE `imageArchive` SET `iaProtected` = 1'), 'failed refused',
        'Generation 2 is protected. Remove the protection first.', ['archived']
    ],
    'one that a deploy holds now' => [
        $archive(2), $sql($source), 'failed refused', 'A deploy of an archived generation uses this image. Wait for it or cancel it.', ['archived']
    ],
] as $what => list($first, $then, $want, $text, $states)) {
    $rig->seed();
    $rig->put('n1/win11/f');
    $first();
    $rig->request();
    $then();
    $rig->pass();
    $t->check(
        "generation, $what: " . json_encode([$rig->now(), $rig->job()['iejReason']['text'] ?? '', array_column($rig->world()['imageArchive'], 'iaState')]),
        $want === $rig->now() && $text === ($rig->job()['iejReason']['text'] ?? '')
        && $states === array_column($rig->world()['imageArchive'], 'iaState')
    );
    if ('archives' === substr($want, 0, 8)) {
        for ($i = 0; $i < 3; $i++) {
            $rig->settled();
            $rig->pass();
        }
        $t->check("generation, $what: the engine never changes while it is there", BUSY === $engine() && $want === $rig->now());
    }
}
$rig->seed();
$rig->archive(2);
$rig->request();
$rig->failing('UPDATE', 'imageEngineJobs', 'NEW.`iejStarted` IS NOT NULL', [$rig, 'pass']);
$t->check(
    'the start is not stored: no generation is marked: ' . $rig->now(),
    'queued internal' === $rig->now() && ['archived'] === array_column($rig->world()['imageArchive'], 'iaState')
);
// What happens to the second generation after the first one was marked.
foreach ([
    'protected' => ['UPDATE `imageArchive` SET `iaProtected` = 1 WHERE `iaGeneration` = 3', 'failed refused', ['deleting', 'archived']],
    'gone' => ['DELETE FROM `imageArchive` WHERE `iaGeneration` = 3', 'archives archives  2', ['deleting']],
    'marked by somebody else' => ["UPDATE `imageArchive` SET `iaState` = 'deleting' WHERE `iaGeneration` = 3", 'archives archives  2, 3', ['deleting', 'deleting']]
] as $what => list($statement, $want, $states)) {
    $rig->seed();
    $rig->archive(2);
    $rig->archive(3);
    $rig->request();
    IejStatement::arm($rig->link, "SET `iaState` = 'deleting'", 1, $sql($statement));
    $rig->pass();
    $t->check(
        "the second generation is $what after the first one was marked: " . json_encode([$rig->now(), $rig->job()['iejReason']['text']]),
        IejStatement::disarm() && $want === $rig->now() && $states === array_column($rig->world()['imageArchive'], 'iaState')
        && ('protected' !== $what || 'Generation 3 is protected. Remove the protection first.' === $rig->job()['iejReason']['text'])
    );
    $t->check("the second generation is $what: the start is stored for a job with no files", null !== $rig->job()['iejStarted']);
}

// ----- 8. the last look and the final transaction

// After the last session of the second look, before the transaction.
foreach ([
    'a node is enabled' => [$enable, 'settling -'],
    'a node is disabled' => [$node(5, "`ngmIsEnabled` = '0'"), 'settling -'],
    'a node gets one more store' => [
        $sql("INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, '$root/p2', '$root/p2', 1)"), 'settling -'
    ],
    'a generation on a node that was asked' => [$archive(9), 'archives archives  9'],
    'a task' => [$sql($task), 'failed refused'],
    'a restore' => [$sql($restore), 'failed refused'],
    'another path' => [$sql("UPDATE `images` SET `imagePath` = 'win12' WHERE `imageID` = 1"), 'failed changed'],
    'another state' => [$sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1'), 'failed changed'],
    'the job was stopped' => [$sql("UPDATE `imageEngineJobs` SET `iejState` = 'failed'"), 'failed -'],
    'the job is another one' => [$sql('UPDATE `imageEngineJobs` SET `iejID` = `iejID` + 1000'), 'settling -'],
] as $what => list($step, $want)) {
    $settling();
    $rig->settled();
    $before = null;
    IejSsh::$onClose[8] = static function () use ($step, $rig, &$before) {
        $step();
        $before = $rig->image();
    };
    $rig->pass();
    $t->check(
        "$what between the last look and the transaction: the engine stays: " . $rig->now(),
        null !== $before && $before === $rig->image() && $want === $rig->now()
    );
}
$settling();
$rig->settled();
IejSsh::$onClose[8] = $both($put('n4/win11/f'), $enable);
$rig->pass();
$rig->pass();
$t->check('and the next pass asks the new node: ' . $rig->now(), 'failed new_data 4 n4/win11' === $rig->now() && $rig->has('n4/win11/f'));

foreach ([
    'the state of a skipped generation' => ['UPDATE', 'imageArchive', '1'],
    'its checksums' => ['DELETE', 'imageManifestFiles', 'OLD.`imfGeneration` = 2'],
    'its row' => ['DELETE', 'imageArchive', '1'],
    'the engine' => ['UPDATE', 'images', 'NEW.`imageEngine` <> OLD.`imageEngine`'],
    'the fields' => ['UPDATE', 'images', 'NEW.`imageGeneration` <> OLD.`imageGeneration`'],
    'the newest copy' => ['UPDATE', 'imageGroupAssoc', '1'],
    'the old checksums' => ['DELETE', 'imageManifestFiles', 'OLD.`imfGeneration` = 4'],
    'the transfers' => ['DELETE', 'contentTransfers', '1'],
    'the job' => ['DELETE', 'imageEngineJobs', '1'],
] as $what => list($verb, $table, $when)) {
    $rig->seed();
    $rig->put('n1/win11/f');
    $rig->archive(2, 4);
    $rig->request();
    $rig->pass();
    $rig->sql(
        'INSERT INTO `contentTransfers` (`ctTokenHash`, `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`)'
        . " VALUES ('c', 1, 4, 1, 1, '2099-01-01')"
    );
    $rig->settled();
    $before = $rig->world();
    $rig->failing($verb, $table, $when, [$rig, 'pass']);
    $after = $rig->world();
    $jobs = [array_pop($before['imageEngineJobs']), array_pop($after['imageEngineJobs'])];
    $t->check("$what is not stored: all of it is rolled back: " . $rig->now(), $before === $after && 'settling internal' === $rig->now());
    $t->check("$what is not stored: the job is still there", $jobs[0]['iejID'] === $jobs[1]['iejID'] && $jobs[0]['iejPlaces'] === $jobs[1]['iejPlaces']);
    $rig->pass();
    $t->check("$what is not stored: the next pass does it again", DONE === $engine() && null === $rig->job() && [] === $rig->world()['imageArchive']);
}

// ----- 9. an error in one job, and the log

$start(...$three);
$rig->put('n1/office/f');
$rig->sql(
    'INSERT INTO `imageEngineJobs` (`iejImageID`, `iejFrom`, `iejTo`, `iejPath`, `iejPlaces`, `iejCreatedBy`, `iejCreated`, `iejUpdated`)'
    . ' SELECT 2, \'partclone\', \'wim\', \'office\', `iejPlaces`, \'jane\', NOW(), NOW() FROM `imageEngineJobs`'
);
$rig->sql('UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 2');
file_put_contents($rig->log, '');
$got = $rig->failing('UPDATE', 'imageEngineJobs', 'OLD.`iejImageID` = 1 AND NEW.`iejStarted` IS NOT NULL', [$rig, 'pass']);
$second = $rig->db->query('SELECT `iejState`, `iejReason` FROM `imageEngineJobs` WHERE `iejImageID` = 2')->fetch(\PDO::FETCH_NUM);
$t->check(
    'an error in one job does not stop the next one: ' . json_encode([$got, $rig->now(), $second, $deletes()]),
    null === $got && 'queued internal' === $rig->now() && ['settling', null] === $second && ['n1/office'] === $deletes()
);
$log = (string)file_get_contents($rig->log);
$t->check('the log of the queue says why: ' . $log, 1 === preg_match('/An error stopped this try to change the imaging engine of image 1: .*1644/', $log));
$start(...$three);
$rig->db->exec("UPDATE `imageEngineJobs` SET `iejPlaces` = 'no JSON'");
$rig->pass();
$t->check('places that cannot be read are no consent: ' . $rig->now(), 'failed new_data 1 n1/win11' === $rig->now() && [] === IejSsh::$deletes);
$start(...$three);
IejProbe::$silent = ['10.0.0.1'];
file_put_contents($rig->log, '');
$rig->pass();
$rig->pass();
$rig->pass();
$log = (string)file_get_contents($rig->log);
$t->check('the log has one line for a reason that stays: ' . $log, 1 === substr_count($log, 'image 1 waits: unknown, storage node 1'));
$t->check('no name of another image is in the log or the job', false === strpos($log . json_encode($rig->job()), 'secret-'));

// The database ends the connection in a long delete. The next pass has a new
// one, as run() opens it. Not $rig->link: efdBoot() drops the database on it.
$connect = static function () use ($rig): \PDO {
    $link = efdConnect($rig->database);
    $link->exec("SET SESSION sql_mode = ''");
    FogTestHarness::setStatic(PDODB::class, '_link', $link);
    return $link;
};
$start(...$three);
$id = (int)$connect()->query('SELECT CONNECTION_ID()')->fetchColumn();
IejSsh::$onDelete = static function () use ($rig, $id) {
    $rig->sql("KILL $id");
    IejSsh::$onDelete = null;
};
$got = $rig->pass();
$t->check(
    'the connection is lost in a delete: ' . json_encode([$got, $rig->now(), $deletes()]),
    null === $got && ['n3/win11'] === $deletes() && null !== $rig->job()['iejStarted'] && 'delete' === $rig->places()[3] && BUSY === $engine()
);
$connect();
$rig->pass();
$t->check('the next pass goes on: ' . json_encode([$rig->now(), $deletes()]), 'settling -' === $rig->now() && ['n1/win11', 'n5/win11'] === $deletes());
// The locks go with the connection, and the delete goes on without it.
foreach (['is lost' => false, 'is another one now' => true] as $what => $isNew) {
    $start(...$three);
    $id = (int)$connect()->query('SELECT CONNECTION_ID()')->fetchColumn();
    $said = $seen = null;
    IejSsh::$onDelete = static function () use ($rig, $id, $isNew, $connect, $child, &$said, &$seen) {
        IejSsh::$onDelete = null;
        $rig->sql("KILL $id");
        if ($isNew) {
            $connect();
        }
        $said = $child('cancel retry again');
        $seen = $rig->job();
    };
    $rig->pass();
    $t->check(
        "the connection $what in a delete: a cancel, a retry and a request are refused: " . json_encode($said),
        array_fill(0, 3, json_encode(RUNS)) === $said
    );
    if (!$t->check("the connection $what: the job is still there", null !== $rig->job())) {
        continue;
    }
    $t->check(
        "the connection $what: the worker has no lock, so it writes no more: " . json_encode([$rig->job(), $deletes()]),
        $seen === $rig->job() && null !== $seen['iejBusy'] && 'delete' === $rig->places()[3] && ['n3/win11'] === $deletes()
    );
    $connect();
    $t->check("the connection $what: a cancel is refused until the next pass", RUNS === $rig->call('cancel') && RUNS === $rig->call('retry'));
    $rig->pass();
    $t->check(
        "the connection $what: the next pass goes on: " . json_encode([$rig->now(), $deletes()]),
        'settling -' === $rig->now() && ['n1/win11', 'n5/win11'] === $deletes() && null === $rig->job()['iejBusy']
    );
    $t->check("the connection $what: a cancel works then", ['state' => 1, 'deleted' => true] === $rig->call('cancel'));
}

$t->finish();
