<?php
/**
 * A job that deletes the files of an image and then changes its engine: the
 * preview, and what an admin can do with a job (#3643). The passes of the
 * service are in tests/image-engine-job-run-db.test.php.
 *
 * FOG_TEST_SERIAL: starts a second process that posts the same token at the same time, and waits for a held server-wide GET_LOCK; CPU load from tests running beside it makes the timing flaky.
 *
 * THE RISK. A job deletes every file of an image. So the admin must have
 * seen each folder and each generation that goes, on the state that is stored
 * now, and a cancel after the first delete must not give an image that FOG
 * deploys. The image page may start a job (tests/image-engine-job-page-db.test.php),
 * and so may the REST API (tests/image-engine-job-routes-db.test.php).
 *
 * Runs the real ImageEngineJob, ImageEngineChange, Image, BootPin and
 * managers. The SSH session works on the local disk.
 *
 *  1. preview($id) is as before: for an empty image and for one with data.
 *  2. preview($id, true): what it names, and each new refusal.
 *  3. request(): what it stores, and what refuses it.
 *  4. Two at once, and a change between the checks and the transaction.
 *  5. A failure in each statement rolls all of it back.
 *  6. view(): each message, and what a hidden storage node hides.
 *  7. retry() and cancel().
 *  8. Only the service, the image page and the image routes name the class.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-job-request-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine job request DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Audit\Audit;
use FOG\Util\ImageEngineChange;
use FOG\Util\ImageEngineJob;

// A second admin with the same token: --request <database> <token>.
if ('--request' === ($argv[1] ?? '')) {
    $rig = new IejRig('image-engine-job-request-db', $argv[2]);
    fwrite(STDOUT, "ready\n");
    fwrite(STDOUT, json_encode($rig->request($argv[3])) . "\n");
    // The parent gives the verdict.
    FogTestHarness::markVerdict();
    exit(0);
}

$rig = new IejRig('enginejobreq');
$root = $rig->root;
$t = new FogChecks();

const CHANGED = '409 The image or a storage node changed after the preview. Open the preview again.';
const NO_DATA = '409 This image has no data now. Open the preview again.';
const FAILS = '500 An internal error occurred. Quote the reference in instance to the administrator.';
const RESERVED = 'FOG keeps the folder of this image for itself, so it does not delete it. Move the files to another folder on each storage node, and change the path of the image first.';
const NOT_STOPPED = '409 This change is not stopped.';
const HTTPS = 'A WIM image needs HTTPS: turn on "Serve images over HTTPS" on its storage nodes, and "Accept captures over HTTPS" on the node that takes the capture.';
const WINPE = 'A WIM image needs WinPE boot media, and FOG found no complete one that is set to "Use for WIM imaging". Turn on that setting for one on the WinPE Boot Media page.';

// The token of an image with no data, written out as it was before this job
// existed. The rows are those of IejRig::seed().
$oldToken = static function () use ($root): string {
    return hash('sha256', (string)json_encode([
        1, 'partclone', 'wim', 'win11', 4, 0,
        ["10.0.0.1|22|$root/n1", "10.0.0.2|22|$root/n2", "10.0.0.3|22|$root/n3", "10.0.0.5|22|$root/n5"],
        [4]
    ]));
};
$old = static function () use ($rig) {
    return $rig->ask(static function () {
        return ImageEngineChange::preview(1);
    });
};
// Steps that change the rig, for the tables below.
$put = $rig->step('put');
$sql = $rig->step('sql');
$archive = $rig->step('archive');
$both = \Closure::fromCallable([IejRig::class, 'steps']);
$off = static function (string $key) use ($rig) {
    return static function () use ($rig, $key) {
        $rig->setting([$key => '0']);
    };
};
$source = static function (string $state) use ($sql) {
    return $sql(
        'INSERT INTO `imageDeploySources` (`idsArchiveID`, `idsOwnerType`, `idsOwnerID`, `idsRoot`, `idsSettings`, `idsState`)'
        . " SELECT `iaID`, 'task', 99, 'x', '{}', '$state' FROM `imageArchive`"
    );
};

// ----- 1. the preview of today

$answer = [
    'from' => 'partclone', 'to' => 'wim', 'name' => 'Win11', 'allowed' => true, 'token' => $oldToken(),
    'refusals' => [], 'warnings' => [HTTPS, WINPE], 'schedules' => [], 'notChecked' => ['node4']
];
$refused = static function (string $code, string $text) use ($answer): array {
    return array_merge($answer, ['allowed' => false, 'token' => '', 'refusals' => [['code' => $code, 'text' => $text]]]);
};
$rig->seed();
$got = $old();
$t->check('preview($id) of an empty image is as before: ' . json_encode($got), $answer === $got);
$rig->put('n1/win11/d1p1.img');
$got = $old();
$t->check('preview($id) of an image with data is as before: ' . json_encode($got), $refused(
    'data',
    "This image has data: $root/n1/win11 on the storage node node1."
) === $got);
$rig->seed();
$rig->archive(2);
$got = $old();
$t->check('preview($id) still refuses an archived generation: ' . json_encode($got), $refused(
    'generations',
    'This image has archived generations. Delete them on the Generations tab first.'
) === $got);

// ----- 2. the preview with data

$rig->seed();
$got = $rig->preview();
$t->check(
    'with no data the preview has the token of an empty image: ' . json_encode($got),
    $answer + ['hasData' => false, 'willDelete' => [], 'generations' => []] === $got
);
$rig->put('n1/win11/d1p1.img', 'n1/win11.movetmp.img1.gen3/f', 'n3/win11/.x', 'n4/win11/f', 'n5/win11/f');
$rig->archive(3, 3);
$rig->archive(2, 1, 'broken');
$before = $rig->world();
$got = $rig->preview();
$t->check('files and generations do not refuse: ' . json_encode($got), true === $got['allowed'] && [] === $got['refusals']);
$t->check('and the answer says that there is data', true === $got['hasData']);
$t->check('each folder that goes is named, with its node: ' . json_encode($got['willDelete']), [
    ['node' => 'node1', 'folder' => "$root/n1/win11", 'outside' => false],
    ['node' => 'node1', 'folder' => "$root/n1/win11.movetmp.img1.gen3", 'outside' => false],
    ['node' => 'node3', 'folder' => "$root/n3/win11", 'outside' => false],
    ['node' => 'node5', 'folder' => "$root/n5/win11", 'outside' => true]
] === $got['willDelete']);
$t->check('each generation that goes is named: ' . json_encode($got['generations']), [2, 3] === $got['generations']);
$t->check('a disabled node is named as not checked', ['node4'] === $got['notChecked']);
$t->check('the token is another one', '' !== $got['token'] && $oldToken() !== $got['token']);
$t->check('the same state gives the same token', $got['token'] === $rig->preview()['token']);
$t->check('the preview changes nothing', $before === $rig->world() && [] === IejSsh::$deletes);
foreach ([
    'files on one more node' => $put('n2/win11/f'),
    'one more generation' => $archive(1),
    'the same generation number in another row' => $sql('UPDATE `imageArchive` SET `iaID` = `iaID` + 50 WHERE `iaGeneration` = 2'),
] as $what => $step) {
    $token = $rig->preview()['token'];
    $step();
    $t->check("$what gives another token", $token !== $rig->preview()['token']);
}
$rig->seed();
$rig->archive(2);
$got = $rig->preview();
$t->check('generations alone are data too: ' . json_encode($got), $got['allowed'] && $got['hasData'] && [] === $got['willDelete']);

// An image in Recently Deleted that needs a folder on group 1.
$bin = static function (string $path) use ($rig) {
    return static function () use ($rig, $path) {
        binImage($rig->db, 7, 'secret-binned', $path);
    };
};
$text = [
    'queue_off' => 'The file delete queue is turned off, so FOG cannot delete the files. Turn it on in FOG Settings first.',
    'verify_off' => 'Image verification is turned off, and it deletes archived generations. Turn it on in FOG Settings first.',
    'archive_deploy' => 'A deploy of an archived generation uses this image. Wait for it or cancel it.',
    'path' => 'The path of this image is not a folder inside the image store. Correct the path first.',
    'generation_pending' => 'Generation 2 is still being archived. Try again when it is done.',
    'generation_node' => 'Generation 2 is on a disabled storage node, so FOG cannot delete it. Enable the node first.',
    'generation_protected' => 'Generation 2 is protected. Remove the protection first.',
    'pool' => "$root/p2/win11 on the storage node node1 is in another storage pool. FOG can delete only below the FTP path of the node. Delete that folder on the node first.",
    'needed' => "Another image, or an image in Recently Deleted, still needs $root/n1/win11 on the storage node node1. FOG also counts a path of another storage node, because two storage nodes can use the same folder.",
    'copy_inside' => "$root/n1/win11 on the storage node node1 holds a kept copy of another image. Move that copy out first.",
    'copy_beside' => "$root/n1/win11.movetmp.img99.gen3 on the storage node node1 is an old copy of another image, and the delete would take it too. Move or delete that copy on the node first.",
    'unknown' => "FOG cannot read $root/n1/win11 on the storage node node1. Check its permissions.",
];
$reason = static function (string ...$codes) use ($text): array {
    return array_intersect_key($text, array_flip($codes));
};
$rename = static function (string $path) use ($rig) {
    return static function () use ($rig, $path) {
        $rig->db->prepare('UPDATE `images` SET `imagePath` = ? WHERE `imageID` = 1')->execute([$path]);
    };
};
// A disabled record in group 3, with the address of node 1 by default.
$record = static function (string $store, string $host = '10.0.0.1') use ($sql) {
    return $sql(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmFTPPath`, `ngmIsEnabled`, `ngmHostname`)'
        . " VALUES (6, 'node6', 3, '$store', '0', '$host')"
    );
};
// what => [setup, the code of each refusal => its text]. Image 1 has a file.
$cases = [
    'the delete queue is off' => [$off('FILEDELETEQUEUEGLOBALENABLED'), $reason('queue_off')],
    'image verification is off, with a generation' => [$both($off('IMAGEVERIFYGLOBALENABLED'), $archive(2)), $reason('verify_off')],
    'image verification is off, with no generation' => [$off('IMAGEVERIFYGLOBALENABLED'), []],
    'a pending generation' => [$archive(2, 1, 'pending'), $reason('generation_pending')],
    'a generation whose delete runs' => [$archive(2, 1, 'deleting'), []],
    'a generation on a disabled node' => [$archive(2, 4), []],
    'a generation on a disabled node that FOG still uses' => [
        $both($archive(2, 4), $sql('UPDATE `nfsGroupMembers` SET `ngmMaxClients` = 0 WHERE `ngmID` < 3')), $reason('generation_node')
    ],
    'a protected generation' => [$archive(2, 1, 'archived', 1), $reason('generation_protected')],
    'a deploy of a generation that is prepared' => [$both($archive(2), $source('preparing')), $reason('archive_deploy')],
    'a deploy of a generation that is ready' => [$both($archive(2), $source('ready')), $reason('archive_deploy')],
    'a deploy of a generation that ended' => [$both($archive(2), $source('failed')), []],
    'files in another storage pool' => [
        $both($put('p2/win11/f', 'p2/.mntcheck'), $sql(
            "INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, '$root/p2', '$root/p2', 1)"
        )),
        $reason('pool')
    ],
    'an image in Recently Deleted with the same folder' => [$bin('win11'), $reason('needed')],
    'an image in Recently Deleted with another folder' => [$bin('win12'), []],
    // Group 3 has node 5 only, which is another machine (#4176).
    'an image of another machine with a folder around it' => [
        $both($rename('branch/win'), $put('n1/branch/win/f'), $sql(
            "UPDATE `images` SET `imagePath` = 'branch' WHERE `imageID` = 2",
            'UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 3 WHERE `igaImageID` = 2'
        )),
        ['needed' => str_replace('win11 on', 'branch/win on', $text['needed'])]
    ],
    'an image of another machine in Recently Deleted with the same folder' => [static function () use ($rig) {
        binImage($rig->db, 7, 'secret-binned', 'win11', 3);
    }, $reason('needed')],
    // Record 6 is a second one of the machine of node 1.
    'an image store in the folder' => [$record("$root/n1/win11"), $reason('needed')],
    'another image has the folder through a second record of the machine' => [
        $both($rename('branch/win'), $put('n1/branch/win/f'), $record("$root/n1/branch"), $sql(
            "UPDATE `images` SET `imagePath` = 'win' WHERE `imageID` = 2",
            'UPDATE `imageGroupAssoc` SET `igaStorageGroupID` = 3 WHERE `igaImageID` = 2'
        )),
        ['needed' => str_replace('win11 on', 'branch/win on', $text['needed'])]
    ],
    'an image in Recently Deleted has the folder through a second record of the machine' => [
        $both($record("$root/n1"), static function () use ($rig) {
            binImage($rig->db, 7, 'secret-binned', 'win11', 3);
        }),
        $reason('needed')
    ],
    'only this image has the folder through a second record of the machine' => [
        $both($record("$root/n1"), $sql('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`) VALUES (1, 3)')), []
    ],
    'an image store in the folder, through a record that nobody can place' => [
        $record("$root/n1/win11", 'gone.invalid'),
        ['unknown' => 'FOG cannot tell whether another storage node is the same machine as node1 and still needs '
            . "$root/n1/win11. The FOG log names that storage node. Correct its address first."]
    ],
    'a record that nobody can place, with another folder' => [$record("$root/n1/win12", 'gone.invalid'), []],
    // Not the text for 'pool', which has the admin delete the folder.
    'files in another storage pool that someone needs' => [
        $both($put('p2/win11/f', 'p2/.mntcheck'), $record("$root/p2/win11"), $sql(
            "INSERT INTO `storageNodePaths` (`snpNodeID`, `snpPath`, `snpFtpPath`, `snpEnabled`) VALUES (1, '$root/p2', '$root/p2', 1)"
        )),
        ['needed' => str_replace('n1/win11', 'p2/win11', $text['needed'])]
    ],
    'an image whose path is a kept copy' => [
        $both($put('n1/win11.movetmp/f'), $sql("UPDATE `images` SET `imagePath` = 'win11.movetmp' WHERE `imageID` = 2")),
        ['needed' => str_replace('win11 on', 'win11.movetmp on', $text['needed'])]
    ],
    'Recently Deleted cannot be read' => [$sql('RENAME TABLE `deletedObjects` TO `deletedObjects_gone`'), null],
    'a kept copy of another image in the folder' => [$put('n1/win11/sub/office.movetmp.img2.gen3/f'), $reason('copy_inside')],
    'a kept copy of this image in the folder' => [$put('n1/win11/sub/win11.movetmp.img1.gen3/f'), []],
    'a kept copy that names no image in the folder' => [$put('n1/win11/sub/office.movetmp/f'), []],
    'a kept copy of another image beside the folder' => [$put('n1/win11.movetmp.img2.gen3/f'), []],
    'a kept copy of a deleted image beside the folder' => [$put('n1/win11.movetmp.img99.gen3/f'), $reason('copy_beside')],
    'a kept copy of a deleted image on a node with no files' => [$put('n2/win11.movetmp.img99.gen3/f'), []],
    'a kept copy of an image in Recently Deleted beside the folder' => [
        $both($bin('win12'), $put('n1/win11.movetmp.img7.gen3/f')),
        ['needed' => str_replace('win11 on', 'win11.movetmp.img7.gen3 on', $text['needed'])]
    ],
    'a folder that cannot be read' => [static function () use ($root) {
        IejSsh::$fault['lstat'] = ["$root/n1/win11"];
    }, $reason('unknown')],
    'a path that the delete reads in another way' => [$both($rename('a\\b'), $put('n1/a\\b/f')), $reason('path')],
    'a path with a . folder' => [$both($rename('a/./b'), $put('n1/a/b/f')), $reason('path')],
    'a path with a slash at both ends' => [$rename('/win11/'), []],
    'a path in a folder that FOG keeps' => [$both($rename('dev/win10'), $put('n1/dev/win10/f')), ['reserved' => RESERVED]],
    'a path that is a kept name' => [$both($rename('free.movetmp'), $put('n1/free.movetmp/f')), ['reserved' => RESERVED]],
    'an FTP path with a .. part' => [
        $sql("UPDATE `nfsGroupMembers` SET `ngmFTPPath` = '$root/n2/../n1' WHERE `ngmID` = 1"),
        ['node_path' => 'The FTP path of the storage node node1 has a .. part, so FOG deletes nothing there. Correct that path first.']
    ],
    'two reasons at once' => [
        $both($off('FILEDELETEQUEUEGLOBALENABLED'), $archive(2, 1, 'pending')), $reason('queue_off', 'generation_pending')
    ],
];
$folder = 'n1/win11/d1p1.img';
foreach ($cases as $what => list($setup, $want)) {
    $rig->seed();
    $rig->put($folder);
    $token = $rig->preview()['token'];
    $setup();
    $before = $rig->world();
    $got = $rig->preview();
    if (null === $want) {
        // Fail closed: no check, no job.
        $done = $rig->request($token);
        $rig->sql('RENAME TABLE `deletedObjects_gone` TO `deletedObjects`');
        $t->check("$what: nothing is allowed: " . json_encode([$got, $done]), FAILS === $got && FAILS === $done && $before === $rig->world());
        continue;
    }
    $t->check(
        "$what: " . json_encode($got['refusals'] ?? $got),
        $want === array_column($got['refusals'], 'text', 'code') && ([] === $want) === $got['allowed']
        && ([] === $want) === ('' !== $got['token'])
    );
    $t->check("$what: names no other image", false === strpos(json_encode($got), 'secret-'));
    if ([] === $want) {
        $t->check("$what: it can start", is_array($rig->request($got['token'])));
        continue;
    }
    $done = $rig->request($token);
    $t->check(
        "$what: a job is refused, and changes nothing: " . json_encode($done),
        '409 ' . implode(' ', $want) === $done && $before === $rig->world() && [] === IejSsh::$deletes
    );
}
// What refuses with data does not refuse an image that has none.
$rig->seed();
$rig->setting(['FILEDELETEQUEUEGLOBALENABLED' => '0', 'IMAGEVERIFYGLOBALENABLED' => '0']);
$t->check('an empty image needs no delete queue', true === $rig->preview()['allowed']);
$rig->put('n1/win11.movetmp.img99.gen3/f');
$got = $rig->preview();
$t->check('a kept copy of a deleted image is no data: ' . json_encode($got), $got['allowed'] && !$got['hasData'] && $got['token'] === $oldToken());

// A storage node that the user may not see.
$hidden = 'This image has data on a storage node that you cannot see. Ask an administrator.';
foreach (['files' => $put($folder), 'a generation' => $archive(2)] as $what => $setup) {
    $rig->seed();
    $setup();
    $token = $rig->preview()['token'];
    $rig->may('image.view', 'image.edit', 'image.delete');
    $before = $rig->world();
    $got = $rig->preview();
    $t->check(
        "$what on a hidden node refuse, with no name: " . json_encode($got),
        [['code' => 'data', 'text' => $hidden]] === $got['refusals'] && [] === $got['willDelete']
        && ['a storage node that you cannot see'] === $got['notChecked']
        && false === strpos(json_encode($got), 'node1') && false === strpos(json_encode($got), $root)
    );
    $got = $rig->request($token);
    $t->check("$what on a hidden node: a job is refused: " . json_encode($got), "409 $hidden" === $got && $before === $rig->world());
}
$rig->seed();
$rig->put($folder);
IejProbe::$silent = ['10.0.0.1'];
$rig->may('image.view');
$got = $rig->preview();
$t->check(
    'a hidden node that is silent refuses, with no name: ' . json_encode($got['refusals']),
    [['code' => 'unknown', 'text' => 'FOG cannot check a storage node that you cannot see. Ask an administrator.']] === $got['refusals']
);

// ----- 3. the request

foreach ([0, 1] as $prior) {
    $what = "state $prior";
    $rig->seed();
    $rig->sql("UPDATE `images` SET `imageDataState` = $prior WHERE `imageID` = 1");
    $rig->put($folder, 'n5/win11/f');
    $rig->archive(2);
    $before = $rig->world();
    $token = $rig->preview()['token'];
    $got = $rig->request($token);
    $t->check("$what: the answer: " . json_encode($got), is_array($got) && [
        'from' => 'partclone', 'to' => 'wim', 'state' => 'queued', 'started' => false,
        'message' => 'FOG starts to delete the files of this image within a few minutes.', 'needsHelp' => false,
        'createdBy' => 'field-tester', 'created' => $got['created'], 'updated' => $got['created'], 'canRetry' => false, 'canCancel' => true
    ] === $got && 1 === preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D', $got['created']));
    $t->check("$what: view() gives the same", $got === $rig->call('view'));
    $job = $rig->job();
    $t->check("$what: the row: " . json_encode($job), [
        'partclone', 'wim', (string)$prior, 'win11', 'queued', null, null, null
    ] === [
        $job['iejFrom'], $job['iejTo'], (string)$job['iejPriorState'], $job['iejPath'], $job['iejState'],
        $job['iejStarted'], $job['iejCleaned'], $job['iejReason']
    ]);
    $t->check("$what: the state of each place: " . json_encode($job['iejPlaces']), [
        "10.0.0.1|22|$root/n1" => ['nodeIDs' => [1], 'state' => 'delete'],
        "10.0.0.2|22|$root/n2" => ['nodeIDs' => [2], 'state' => 'empty'],
        "10.0.0.3|22|$root/n3" => ['nodeIDs' => [3], 'state' => 'empty'],
        "10.0.0.5|22|$root/n5" => ['nodeIDs' => [5], 'state' => 'delete']
    ] === $job['iejPlaces']);
    $after = $rig->world();
    $t->check(
        "$what: only the data state of the image changes",
        array_merge($before['images'][0], ['imageDataState' => $after['images'][0]['imageDataState']]) === $after['images'][0]
        && 2 === (int)$after['images'][0]['imageDataState'] && $before['images'][1] === $after['images'][1]
    );
    $t->check("$what: the boot PINs of the image are revoked", [1, 0] === array_map('intval', array_column($after['bootPins'], 'bpRevoked')));
    $t->check("$what: its open transfers end", [$before['contentTransfers'][1]] === $after['contentTransfers']);
    $t->check(
        "$what: nothing else changes, and no file goes",
        $before['imageArchive'] === $after['imageArchive'] && $before['imageGroupAssoc'] === $after['imageGroupAssoc']
        && $before['imageManifestFiles'] === $after['imageManifestFiles'] && [] === IejSsh::$deletes && $rig->has($folder)
    );
    $t->check("$what: the caller writes the audit row, not the request", [] === $rig->audits());
    $again = $rig->request($token);
    $t->check(
        "$what: a second request is refused: " . json_encode($again),
        '409 This image cannot be used now. Its imaging engine is being changed.' === $again && $after === $rig->world()
    );
}

$rig->seed();
$rig->put($folder);
$token = $rig->preview()['token'];
$before = $rig->world();
foreach (['WIM', '', 'foo'] as $bad) {
    $t->check('the engine ' . json_encode($bad) . ' is refused', '400 Imaging engine must be partclone or wim.' === $rig->request($token, $bad));
}
$t->check('the engine that it has is refused', '409 This image already uses this imaging engine. Reload the page.' === $rig->request($token, 'partclone'));
$t->check('no token is refused', '400 Open the preview first.' === $rig->request(''));
$t->check('a wrong token is refused', CHANGED === $rig->request(str_repeat('0', 64)));
$t->check('the token of an empty image is refused', CHANGED === $rig->request($oldToken()));
$t->check('none of them changes a thing', $before === $rig->world());
$t->check('a missing image: 404', '404 No such image.' === $rig->ask(static function () use ($token) {
    return ImageEngineJob::request(99, 'wim', $token);
}));
widRemove("$root/n1/win11");
foreach (['the token of the data' => $token, 'a new token' => $rig->preview()['token']] as $what => $of) {
    $t->check("an image that became empty is refused with $what", NO_DATA === $rig->request($of) && $before === $rig->world());
}
foreach ([
    'another path' => $rename('win12'),
    'another generation' => $sql('UPDATE `images` SET `imageGeneration` = 5 WHERE `imageID` = 1'),
    'another state' => $sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1'),
    'a node that was enabled' => $sql("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 4"),
    'files on one more node' => $put('n2/win11/f'),
    'a new generation' => $archive(2),
] as $what => $step) {
    $rig->seed();
    $rig->put($folder, 'n1/win12/f');
    $token = $rig->preview()['token'];
    $step();
    $before = $rig->world();
    $got = $rig->request($token);
    $t->check("the token is old after $what: " . json_encode($got), CHANGED === $got && $before === $rig->world());
}

// The admin confirms folders, not nodes. The image folder comes to a node that
// had only a kept copy.
$rig->seed();
$rig->put('n1/win11.movetmp.img1.gen3/f');
$token = $rig->preview()['token'];
$rig->put($folder);
$before = $rig->world();
$got = $rig->request($token);
$t->check(
    'the token is old after one more folder on the same node: ' . json_encode($got),
    CHANGED === $got && $before === $rig->world() && [] === IejSsh::$deletes
);
$t->check('a new token has both folders', is_array($rig->request()));

// ----- 4. two at once

// After the checks of the nodes and before the transaction: the last of the
// four sessions of the second preview is closed.
$window = [
    'a new task' => [
        $sql("INSERT INTO `tasks` (`taskName`, `taskHostID`, `taskStateID`, `taskTypeID`, `taskImageID`) VALUES ('t', 1, 1, 1, 1)"),
        '409 This image has an active task. Wait for it or cancel it.'
    ],
    'a new restore' => [
        $sql("INSERT INTO `imageRestore` (`irSourceImageID`, `irGeneration`, `irNewImageID`, `irState`) VALUES (1, 2, 2, 'queued')"),
        '409 A generation is being restored. Wait until it is done.'
    ],
    'a new deploy of a generation' => [$source('preparing'), '409 ' . $text['archive_deploy']],
    'a protected generation' => [$sql('UPDATE `imageArchive` SET `iaProtected` = 1'), '409 ' . $text['generation_protected']],
    'a new generation' => [$archive(3), CHANGED],
    'a node that is enabled' => [$sql("UPDATE `nfsGroupMembers` SET `ngmIsEnabled` = '1' WHERE `ngmID` = 4"), CHANGED],
    'another path' => [$rename('win12'), CHANGED],
    'another state' => [$sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1'), CHANGED],
    'a protection' => [$sql('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1'), CHANGED],
];
foreach ($window as $what => list($step, $want)) {
    $rig->seed();
    $rig->put($folder);
    $rig->archive(2);
    $token = $rig->preview()['token'];
    $before = null;
    IejSsh::$closes = 0;
    IejSsh::$onClose = [4 => static function () use ($step, $rig, &$before) {
        $step();
        $before = $rig->world();
    }];
    $got = $rig->request($token);
    $t->check(
        "$what between the checks and the transaction refuses the job: " . json_encode($got),
        $want === $got && null !== $before && $before === $rig->world()
    );
}
$rig->seed();
$rig->put($folder);
$token = $rig->preview()['token'];
$before = $rig->world();
$got = $rig->busy(static function () use ($rig, $token) {
    return $rig->request($token);
});
$t->check(
    'another process has the lock: ' . json_encode($got),
    '409 Another process writes the files of this image. Try again.' === $got && $before === $rig->world()
);
// Two admins with one token.
$proc = proc_open([PHP_BINARY, __FILE__, '--request', $rig->database, $token], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
do {
    $line = fgets($pipes[1]);
} while (false !== $line && 'ready' !== trim($line));
$mine = $rig->request($token);
$theirs = json_decode((string)fgets($pipes[1]), true);
array_map('fclose', $pipes);
proc_close($proc);
$t->check(
    'of two requests at once one makes the job, and the other is refused: ' . json_encode([$mine, $theirs]),
    1 === count(array_filter([$mine, $theirs], 'is_array'))
    && in_array('409 This image cannot be used now. Its imaging engine is being changed.', [$mine, $theirs], true)
    && 1 === (int)$rig->one('SELECT COUNT(*) FROM `imageEngineJobs`')
);

// ----- 5. a failure in each statement

foreach ([
    'the job' => ['INSERT', 'imageEngineJobs', '1'],
    'the state' => ['UPDATE', 'images', 'NEW.`imageDataState` = 2'],
    'the transfers' => ['DELETE', 'contentTransfers', '1'],
    'a boot PIN' => ['UPDATE', 'bootPins', 'OLD.`bpID` = 1'],
] as $what => list($verb, $table, $when)) {
    $rig->seed();
    $rig->put($folder);
    $token = $rig->preview()['token'];
    $before = $rig->world();
    $got = $rig->failing($verb, $table, $when, static function () use ($rig, $token) {
        return $rig->request($token);
    });
    $t->check("$what is not stored: the request fails: " . json_encode($got), FAILS === $got);
    $t->check("$what is not stored: nothing is changed", $before === $rig->world());
    $t->check("$what is not stored: the next request works", is_array($rig->request($token)));
}
// A statement that works and changes nothing.
foreach ([
    'the state' => ['images', 'SET NEW.`imageDataState` = OLD.`imageDataState`', CHANGED],
    'a boot PIN' => ['bootPins', 'SET NEW.`bpRevoked` = OLD.`bpRevoked`', FAILS],
] as $what => list($table, $body, $want)) {
    $rig->seed();
    $rig->put($folder);
    $before = $rig->world();
    $rig->sql("CREATE TRIGGER `iej_keep` BEFORE UPDATE ON `$table` FOR EACH ROW $body");
    $got = $rig->request();
    $rig->sql('DROP TRIGGER `iej_keep`');
    $t->check("$what stays with no error: " . json_encode($got), $want === $got && $before === $rig->world());
}

// ----- 6. the view

$rig->seed();
$t->check('no job, state 0: null', null === $rig->call('view'));
$rig->sql('UPDATE `images` SET `imageDataState` = 1 WHERE `imageID` = 1');
$t->check('no job, state 1: null', null === $rig->call('view'));
$t->check('a missing image: 404', '404 No such image.' === $rig->ask(static function () {
    return ImageEngineJob::view(99);
}));
foreach ([2, 3] as $state) {
    $rig->sql("UPDATE `images` SET `imageDataState` = $state WHERE `imageID` = 1");
    $got = $rig->call('view');
    $t->check("state $state with no job is a failed change: " . json_encode($got), [
        'from' => 'partclone', 'to' => 'wim', 'state' => 'failed', 'started' => true,
        'message' => 'FOG has no record of this change. Cancel it, then capture the image again.', 'needsHelp' => true,
        'createdBy' => '', 'created' => '', 'updated' => '', 'canRetry' => false, 'canCancel' => true
    ] === $got);
}
$rig->seed();
$rig->put($folder);
$rig->request();
$store = static function (string $state, ?array $reason) use ($rig): void {
    $rig->db->prepare('UPDATE `imageEngineJobs` SET `iejState` = ?, `iejReason` = ?')->execute([
        $state, null === $reason ? null : json_encode(array_combine(['code', 'nodeID', 'what', 'text'], $reason))
    ]);
};
// state, code => the text. %1$s is the node, %2$s the folder.
foreach ([
    ['queued', '', 'FOG starts to delete the files of this image within a few minutes.'],
    ['settling', '', 'All files are deleted. FOG checks the storage nodes once more, then it changes the engine.'],
    ['files', '', 'FOG deletes the files of this image now.'],
    ['files', 'unknown', 'FOG cannot check %1$s for data. Start the node and look at its disk, or disable the node in FOG if it is retired. FOG tries again each minute.'],
    ['files', 'delete_failed', 'FOG could not delete %2$s on %1$s. The log of the file delete queue says why. FOG tries again each minute.'],
    ['files', 'busy', 'Another process holds the files of this image. FOG tries again each minute.'],
    ['files', 'internal', 'An error stopped the last try. The log of the file delete queue says why. FOG tries again each minute.'],
    ['failed', 'changed', 'The image changed while FOG deleted its files. Cancel this change.'],
    ['failed', 'new_data', 'FOG found files in %2$s on %1$s. They were not there when the change was confirmed, so FOG did not delete them. Remove them and retry, or cancel this change.'],
    ['failed', 'data_back', 'Files came back in %2$s on %1$s after FOG deleted them. Find what writes them. A retry deletes them too.'],
    ['failed', 'left', 'Files are left in %2$s on %1$s after the delete. Look at the folder on the node, then retry.'],
    ['failed', 'used', 'Another image, or an image in Recently Deleted, needs %2$s on %1$s, so FOG did not delete it. FOG also counts a path of another storage node, because two storage nodes can use the same folder. Correct that, then retry.'],
    ['failed', 'other_copy', 'FOG found an old copy of another image, %2$s on %1$s. The delete would take it too, so FOG did not delete the files there. Move or delete that copy on the node, then retry.'],
    ['failed', 'copy_inside', '%2$s on %1$s holds a kept copy of another image, so FOG did not delete it. Move that copy out, then retry.'],
    ['failed', 'node_changed', 'FOG cannot delete %2$s on %1$s, because the address, the SSH port or the FTP path of that node changed. Set the old values and retry, or cancel this change.'],
    ['failed', 'refused', 'This image is protected.'],
    ['failed', 'of a later version', 'This change stopped. The log of the file delete queue says why. Retry it, or cancel this change.'],
] as list($state, $code, $want)) {
    $store($state, '' === $code ? null : [$code, 1, "$root/n1/win11", 'refused' === $code ? 'This image is protected.' : '']);
    foreach ([
        'sees the node' => ['*', 'node1', "$root/n1/win11"],
        'does not see it' => ['image.view', 'a storage node that you cannot see', 'a folder']
    ] as $who => list($may, $node, $what)) {
        $rig->may($may);
        $got = $rig->call('view');
        $t->check(
            "$state $code, a user who $who: " . json_encode($got),
            sprintf($want, $node, $what) === $got['message'] && ('failed' === $state) === $got['needsHelp']
            && ('failed' === $state) === $got['canRetry'] && true === $got['canCancel']
        );
    }
}
$rig->may('*');
foreach ([
    ['archives', ['archives', 0, '2, 3', ''], 'FOG waits until the storage nodes delete these archived generations: 2, 3. FOGImageVerify does this in its next pass, which can take an hour or more.'],
    ['files', ['unknown', 0, '', ''], 'FOG cannot check any storage node for data.'],
    ['files', ['unknown', 77, '', ''], 'FOG cannot check a storage node that you cannot see for data.'],
] as list($state, $reason, $want)) {
    $store($state, $reason);
    $got = $rig->call('view');
    $t->check('the text for ' . json_encode($reason) . ': ' . json_encode($got), 0 === strpos($got['message'], $want));
}
$store('queued', null);
$rig->setting(['FILEDELETEQUEUEGLOBALENABLED' => '0']);
$got = $rig->call('view');
$t->check(
    'the queue is off: ' . json_encode($got),
    'FOG starts to delete the files of this image within a few minutes. The file delete queue is turned off, so nothing happens now.'
    === $got['message']
);

// ----- 7. retry and cancel

$rig->seed();
$rig->put($folder);
$t->check('no job: nothing to retry', NOT_STOPPED === $rig->call('retry'));
$rig->request();
foreach (['queued', 'files', 'archives', 'settling'] as $state) {
    $rig->sql("UPDATE `imageEngineJobs` SET `iejState` = '$state'");
    $before = $rig->world();
    $t->check("no retry in state $state", NOT_STOPPED === $rig->call('retry') && $before === $rig->world());
}
$places = $rig->job()['iejPlaces'];
$places["10.0.0.1|22|$root/n1"]['state'] = 'clean';
$places["10.0.0.3|22|$root/n3"]['state'] = 'delete';
$rig->db->prepare(
    "UPDATE `imageEngineJobs` SET `iejState` = 'failed', `iejStarted` = '2030-01-01 00:00:00', `iejCleaned` = '2030-01-01 00:00:00',"
    . " `iejReason` = '{\"code\":\"data_back\"}', `iejPlaces` = ?"
)->execute([json_encode($places)]);
$before = $rig->job();
$got = $rig->busy(static function () use ($rig) {
    return $rig->call('retry');
});
$t->check(
    'a retry waits for the lock: ' . json_encode($got),
    '409 Another process writes the files of this image. Try again.' === $got && $before === $rig->job()
);
$got = $rig->call('retry');
$job = $rig->job();
$t->check('a retry queues the job again: ' . json_encode($got), 'queued' === ($got['state'] ?? '') && true === $got['started'] && false === $got['canRetry']);
$t->check(
    'a retry is the consent for a clean place, not for an empty one: ' . json_encode($rig->places()),
    [1 => 'delete', 2 => 'empty', 3 => 'delete', 5 => 'empty'] === $rig->places()
);
$t->check(
    'a retry clears the reason and the time, and keeps the start and the ID',
    [null, null, '2030-01-01 00:00:00', $before['iejID']] === [$job['iejReason'], $job['iejCleaned'], $job['iejStarted'], $job['iejID']]
);
$t->check('a second retry is refused', NOT_STOPPED === $rig->call('retry'));

foreach ([0, 1] as $prior) {
    $rig->seed();
    $rig->sql("UPDATE `images` SET `imageDataState` = $prior WHERE `imageID` = 1");
    $rig->put($folder);
    $before = $rig->world();
    $rig->request();
    $got = $rig->busy(static function () use ($rig) {
        return $rig->call('cancel');
    });
    $t->check(
        "state $prior: a cancel waits for the lock: " . json_encode($got),
        '409 FOG deletes files of this image now. Try again in a minute.' === $got && null !== $rig->job()
    );
    $got = $rig->call('cancel');
    $after = $rig->world();
    $t->check(
        "state $prior: a cancel before the start gives the image back: " . json_encode($got),
        ['state' => $prior, 'deleted' => false] === $got && $before['images'] === $after['images']
        && $before['imageGroupAssoc'] === $after['imageGroupAssoc'] && [] === $after['imageEngineJobs'] && $rig->has($folder)
    );
    $t->check("state $prior: its boot PINs stay revoked", 1 === (int)$after['bootPins'][0]['bpRevoked']);
    $got = $rig->call('cancel');
    $t->check(
        "state $prior: a second cancel is refused: " . json_encode($got),
        '409 The imaging engine of this image is not being changed.' === $got && $after === $rig->world()
    );
}
$request = static function (string $set) use ($rig, $folder) {
    return static function () use ($rig, $folder, $set) {
        $rig->put($folder);
        $rig->request();
        $rig->sql("UPDATE `imageEngineJobs` SET $set");
    };
};
foreach ([
    'after the start' => $request('`iejStarted` = NOW()'),
    'after the start of a stopped job' => $request("`iejStarted` = NOW(), `iejState` = 'failed'"),
    'with no job' => $sql('UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 1'),
] as $what => $setup) {
    $rig->seed();
    $rig->archive(2, 1, 'deleting');
    $rig->archive(3);
    $before = $rig->image();
    $world = $rig->world();
    $setup();
    $got = $rig->call('cancel');
    $after = $rig->world();
    $t->check("a cancel $what gives an image that waits for data: " . json_encode($got), ['state' => 1, 'deleted' => true] === $got && [] === $after['imageEngineJobs']);
    $t->check("a cancel $what keeps the engine and the settings: " . json_encode(array_diff_assoc($rig->image(), $before)), array_merge($before, [
        'imageDataState' => '1', 'imageGeneration' => '5', 'imageWimIndex' => '1', 'imageWimAppliedBytes' => '0',
        'imageSize' => '', 'imageServerSize' => '0'
    ]) === $rig->image() && $world['images'][1] === $after['images'][1]);
    $t->check(
        "a cancel $what: no group has the newest copy",
        [0, 0, 1] === array_map('intval', array_column($after['imageGroupAssoc'], 'igaNewest'))
        && [null, null] === array_slice(array_column($after['imageGroupAssoc'], 'igaNewestSince'), 0, 2)
    );
    $t->check("a cancel $what leaves the generations", $world['imageArchive'] === $after['imageArchive']);
    $left = array_map(static function (array $row): string {
        return $row['imfImageID'] . ' ' . $row['imfGeneration'];
    }, $after['imageManifestFiles']);
    sort($left);
    $t->check(
        "a cancel $what drops the checksums of the files, and keeps those of the generations: " . json_encode($left),
        ['1 2', '1 3', '2 4'] === $left
    );
}
foreach ([
    'the image' => ['UPDATE', 'images', 'OLD.`imageID` = 1'],
    'the newest copy' => ['UPDATE', 'imageGroupAssoc', '1'],
    'the checksums' => ['DELETE', 'imageManifestFiles', '1'],
    'the job' => ['DELETE', 'imageEngineJobs', '1'],
] as $what => list($verb, $table, $when)) {
    $rig->seed();
    $request('`iejStarted` = NOW()')();
    $before = $rig->world();
    $got = $rig->failing($verb, $table, $when, static function () use ($rig) {
        return $rig->call('cancel');
    });
    $t->check("$what is not stored: the cancel is rolled back: " . json_encode($got), FAILS === $got && $before === $rig->world());
    $t->check("$what is not stored: the next cancel works", ['state' => 1, 'deleted' => true] === $rig->call('cancel'));
}
// The audit rows that the callers of parts 3c and 3d write.
foreach ([
    [Audit::IMAGE_ENGINE_DELETE_REQUESTED, false, 'image.engine.delete.requested', 'image.delete', 'partclone to wim'],
    [Audit::IMAGE_ENGINE_DELETE_RETRIED, false, 'image.engine.delete.retried', 'image.delete', 'partclone to wim'],
    [Audit::IMAGE_ENGINE_DELETE_CANCELED, true, 'image.engine.delete.canceled', 'image.edit', 'partclone to wim, files deleted'],
] as list($type, $deleted, $stored, $permission, $said)) {
    $got = ImageEngineJob::auditRow($type, 1, 'Win11', 'partclone', 'wim', $deleted);
    $want = [
        'type' => $stored, 'subjectType' => 'image', 'subjectID' => 1, 'subjectLabel' => 'Win11', 'permission' => $permission,
        'outcome' => 'allowed', 'renderable' => 1, 'text' => $said
    ];
    $t->check("the audit row $stored: " . json_encode($got), $want === $got);
}

// ----- 8. who names the class

// It checks no permission, so a page or a route that calls it must come with
// its checks and its own review (#3643). RouteImages does, and
// tests/image-engine-job-routes-db.test.php has its checks. V2OpenAPI only
// has a schema with this name, and ImageMoveJob reads SETTLE_SECONDS.
$web = dirname(__DIR__) . '/packages/web';
$named = [];
$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($web, \FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    // php_strip_whitespace() takes the comments out.
    if ('php' === $file->getExtension() && false !== strpos((string)file_get_contents($path), 'ImageEngineJob')
        && false !== strpos(php_strip_whitespace($path), 'ImageEngineJob')
    ) {
        $named[] = substr($path, strlen($web) + 1);
    }
}
sort($named);
$t->check('only the service, the image page, the image routes and the move name the class in their code: ' . json_encode($named), [
    'src/Pages/ImageManagement.php', 'src/Router/RouteImages.php', 'src/Router/V2OpenAPI.php',
    'src/Service/FileDeleter.php', 'src/Util/ImageEngineJob.php', 'src/Util/ImageMoveJob.php',
    'vendor/composer/autoload_classmap.php', 'vendor/composer/autoload_static.php'
] === $named);

$t->finish();
