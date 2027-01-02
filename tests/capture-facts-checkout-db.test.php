<?php
/**
 * A capture stores what FOS says about its partitions, and nothing in the
 * report can stop the capture (#4025).
 *
 * Each checkout is one php-cgi process that does what Post_Stage2.php does,
 * with a real POST, because ReportToken::posted() reads the request itself.
 * Only the SSH session to the node is a double: it works on the local disk.
 *
 *  1. The report token of the task and a good document: stored with the new
 *     generation and the path, and forImages() gives it.
 *  2. No token, a malformed one, a wrong one, a task with none, or a bad
 *     document: nothing is stored, no log line, and the answer is '##'.
 *  3. A move that fails keeps the old facts. The retry stores the new ones.
 *  4. forImages() gives nothing after the generation or the path changes, and
 *     record() writes nothing for a generation that is not the current one.
 *  5. A facts write that fails leaves the capture complete.
 *  6. A WIM capture and a deploy store nothing.
 *  7. The schema step adds the column, and a second run changes nothing.
 *  8. The partition sizes of a capture (#4188): the checkout moves them from
 *     the task to the image, after the new files are in place. A move that
 *     fails, or a list that cannot be read, leaves the size of the image.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/capture-facts-checkout-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

use FOG\Boot\ClientCapture;
use FOG\Items\Image;
use FOG\Items\Schema;
use FOG\Items\Task;
use FOG\TaskHandling\FosProgress;
use FOG\TaskHandling\TaskQueue;
use FOG\Util\CaptureFacts;

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP capture facts checkout DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';
require_once __DIR__ . '/lib/no-rand-wait.php';
require_once __DIR__ . '/lib/problem-cgi.php';
require_once __DIR__ . '/lib/local-disk-ssh.php';

// One request of FOS: ?case=checkin or ?case=checkout.
if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('capture-facts-child');
    $link = efdConnect((string)getenv('CFC_DB'));
    $link->exec("SET SESSION sql_mode = ''");
    efdBind($link, (string)getenv('CFC_DB'));
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new LocalDiskSsh());
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new \FOG\Net\FOGURLRequests());
    FogTestHarness::setStatic('FOGBase', 'ips', ['10.9.0.2']);
    FogTestHarness::markVerdict();
    if ('checkin' === $_GET['case']) {
        (new TaskQueue())->checkIn();
        exit;
    }
    TaskQueue::ackIfAlreadyComplete();
    (new TaskQueue())->checkout();
    exit;
}

const CFC_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

$pdo = efdBoot('capturefacts');
$database = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the checkout cases did not run');
    $t->skip('no php-cgi binary');
}
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");
$root = tempnam(sys_get_temp_dir(), 'cfc');
unlink($root);
mkdir($root);
register_shutdown_function([LocalDiskSsh::class, 'remove'], $root);

foreach ([1 => 'Queued', 2 => 'Checked In', 3 => 'In-Progress', 4 => 'Complete',
    5 => 'Canceled', 6 => 'Failed'] as $id => $label) {
    $pdo->exec("INSERT INTO `taskStates` (`tsID`, `tsName`) VALUES ($id, '$label')");
}
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES'
    . " (1, 'Deploy', 'bug', 'type=down'), (2, 'Capture', 'bug', 'type=up')"
);
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`, `ngmFTPPath`,'
    . " `ngmHostname`, `ngmUser`, `ngmPass`, `ngmMaxClients`, `ngmIsEnabled`) VALUES (2, 'master', 1, '1', ?, ?, '10.9.0.2', 'u', 'p', 10, '1')"
)->execute([$root, $root]);
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`) VALUES (1, 'Single Disk')");

$number = 0;
$mac = static function (int $id): string {
    return sprintf('02:00:00:00:00:%02x', $id);
};
/**
 * One host with its image of generation 4 and one running task. The number is
 * the id of all. The image has facts of that generation.
 *
 * @return int the number
 */
$add = static function (int $type = 2, array $task = [], string $engine = 'partclone') use ($pdo, $mac, $root, &$number): int {
    $id = ++$number;
    $pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`) VALUES ($id, 'h$id')");
    $pdo->exec("INSERT INTO `hostMAC` (`hmHostID`, `hmMAC`, `hmPrimary`) VALUES ($id, '" . $mac($id) . "', '1')");
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imageOSID`, `imageGeneration`,'
        . ' `imageEngine`, `imageCaptureFacts`) VALUES (?, ?, ?, 1, 9, 4, ?, ?)'
    )->execute([$id, "image$id", "image$id", $engine, "{\"generation\":4,\"path\":\"image$id\",\"disks\":[\"old\"]}"]);
    $pdo->exec("INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES ($id, 1, 1)");
    $row = $task + [
        'taskID' => $id,
        'taskName' => "t$id",
        'taskHostID' => $id,
        'taskStateID' => 3,
        'taskTypeID' => $type,
        'taskImageID' => $id,
        'taskNFSGroupID' => 1,
        'taskNFSMemberID' => 2,
        'taskReportTokenHash' => hash('sha256', CFC_TOKEN),
        'taskScheduledStartTime' => '2026-01-02 00:00:00'
    ];
    $pdo->prepare(
        'INSERT INTO `tasks` (`' . implode('`, `', array_keys($row)) . '`)'
        . ' VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')'
    )->execute(array_values($row));
    $dev = $root . '/dev/' . str_replace(':', '', $mac($id));
    mkdir($dev, 0777, true);
    file_put_contents("$dev/d1p1.img", "upload $id");
    return $id;
};
$disks = [[
    'number' => 1,
    'size' => 512110190592,
    'partitions' => [
        ['number' => 1, 'size' => 104857600, 'fs' => 'vfat', 'encryption' => 'none', 'method' => 'used',
            'reason' => '', 'resize' => false, 'encrypted' => false],
        ['number' => 3, 'size' => 510000000000, 'fs' => null, 'encryption' => 'luks', 'method' => 'raw',
            'reason' => 'it is LUKS version 1', 'resize' => false, 'encrypted' => true]
    ]
]];
$facts = base64_encode((string)json_encode(['v' => 1, 'disks' => $disks]));
// The answer and the log of one request. A null in $more is a field not sent.
$request = static function (string $case, int $id, array $more = [], string $kind = 'up') use ($mac, $database, $facts): array {
    $env = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded', 'CFC_DB' => $database];
    foreach (['FOG_TEST_DSN', 'FOG_TEST_USER', 'FOG_TEST_PASS', 'TMPDIR'] as $name) {
        if (false !== getenv($name)) {
            $env[$name] = getenv($name);
        }
    }
    $post = $more + ['mac' => $mac($id), 'type' => $kind, 'capturefacts' => $facts, 'fogreporttoken' => CFC_TOKEN];
    return problemCgi(__FILE__, $case, $env, http_build_query($post));
};
$checkout = static function (int $id, array $more = [], string $kind = 'up') use ($request): array {
    return $request('checkout', $id, $more, $kind);
};
// The document of an image, the state of its task and its generation.
$stored = static function (int $id) use ($pdo): array {
    $row = $pdo->query(
        'SELECT `imageCaptureFacts`, `taskStateID`, `imageGeneration` FROM `images`'
        . " JOIN `tasks` ON `taskImageID` = `imageID` WHERE `imageID` = $id"
    )->fetch(\PDO::FETCH_NUM);
    return [json_decode((string)$row[0], true), (int)$row[1], (int)$row[2]];
};
$old = static function (int $id): array {
    return ['generation' => 4, 'path' => "image$id", 'disks' => ['old']];
};

// ---------------------------------------------------- 1. A good token and post

$id = $add();
$got = $checkout($id);
$t->check("a capture with facts checks out ({$got['body']})", '##' === trim($got['body']));
$found = $stored($id);
$t->check(
    'the facts are stored with the new generation and the path: ' . json_encode($found),
    [['generation' => 5, 'path' => "image$id", 'disks' => $disks], 4, 5] === $found
);
$t->check('forImages() gives them', [$id => $disks] === CaptureFacts::forImages([$id]));
$good = $id;

// --------------------------------------------------- 2. What stores nothing

foreach ([
    'no report token' => [[], ['fogreporttoken' => null]],
    'a malformed report token' => [[], ['fogreporttoken' => strtoupper(CFC_TOKEN)]],
    'a wrong report token' => [[], ['fogreporttoken' => str_repeat('0', 64)]],
    'a task with no report token' => [['taskReportTokenHash' => ''], []],
    'no facts, as an older FOS' => [[], ['capturefacts' => null]],
    'an array of facts' => [[], ['capturefacts' => [$facts]]],
    'facts that cannot be read' => [[], ['capturefacts' => 'x' . $facts]],
] as $what => list($task, $post)) {
    $id = $add(2, $task);
    $got = $checkout($id, $post);
    $t->check("a capture with $what checks out ({$got['body']})", '##' === trim($got['body']));
    $found = $stored($id);
    $t->check("$what stores nothing: " . json_encode($found), [$old($id), 4, 5] === $found);
    $t->check("$what: the facts of generation 4 do not show", [] === CaptureFacts::forImages([$id]));
    $t->check(
        "$what writes nothing about it in the log",
        false === stripos($got['log'], 'facts') && false === strpos($got['log'], CFC_TOKEN)
    );
}

// ------------------------------------------------------ 3. A move that fails

$id = $add();
$dev = $root . '/dev/' . str_replace(':', '', $mac($id));
rename($dev, $dev . '-away');
$got = $checkout($id);
$t->check("a move that fails is not a completion ({$got['body']})", '##' !== trim($got['body']));
$t->check('it keeps the old facts: ' . json_encode($stored($id)), [$old($id), 3, 4] === $stored($id));
$t->check('and they still show', [$id => ['old']] === CaptureFacts::forImages([$id]));
rename($dev . '-away', $dev);
$got = $checkout($id);
$t->check("the retry of FOS checks out ({$got['body']})", '##' === trim($got['body']));
$found = $stored($id);
$t->check('and it stores the new facts: ' . json_encode($found), $disks === ($found[0]['disks'] ?? null) && 5 === $found[2]);

// ------------------------------------------------- 4. When facts are current

$t->check('forImages() of no image is empty', [] === CaptureFacts::forImages([]));
$t->check(
    'forImages() gives each image its own',
    [$good => $disks, $id => $disks] === CaptureFacts::forImages([$good, $id, $good + 1, 9999])
);
$pdo->exec("UPDATE `images` SET `imagePath` = '/image$good/' WHERE `imageID` = $good");
$t->check('the outer slashes of a path do not matter', [$good => $disks] === CaptureFacts::forImages([$good]));
$pdo->exec("UPDATE `images` SET `imagePath` = 'other' WHERE `imageID` = $good");
$t->check('another path: nothing', [] === CaptureFacts::forImages([$good]));
$pdo->exec("UPDATE `images` SET `imagePath` = 'image$good', `imageGeneration` = 6 WHERE `imageID` = $good");
$t->check('another generation: nothing', [] === CaptureFacts::forImages([$good]));
CaptureFacts::record($good, 5, "image$good", ['disks' => ['late']]);
$t->check('record() of a generation that is gone writes nothing', $disks === ($stored($good)[0]['disks'] ?? null));
foreach (['', 'x', '5', '{"generation":6}'] as $bad) {
    $pdo->prepare('UPDATE `images` SET `imageCaptureFacts` = ? WHERE `imageID` = ?')->execute([$bad, $good]);
    $t->check("a stored '$bad' gives nothing", [] === CaptureFacts::forImages([$good]));
}

// ------------------------------------------- 5 and 6. A failed write, WIM, deploy

$id = $add(2, [], 'wim');
$got = $checkout($id, ['engine' => 'wim', 'winpever' => '1']);
$t->check("a WIM capture checks out ({$got['body']})", '##' === trim($got['body']));
$t->check('and stores no facts: ' . json_encode($stored($id)), [$old($id), 4, 5] === $stored($id));
$id = $add(1);
$got = $checkout($id, [], 'down');
$t->check("a deploy checks out ({$got['body']})", '##' === trim($got['body']));
$t->check('and stores no facts: ' . json_encode($stored($id)), [$old($id), 4, 4] === $stored($id));

$id = $add();
$pdo->exec('ALTER TABLE `images` DROP COLUMN `imageCaptureFacts`');
$got = $checkout($id);
$t->check("a capture whose facts cannot be stored checks out ({$got['body']})", '##' === trim($got['body']));
$t->check('and the log says so', false !== strpos($got['log'], "The partition facts of image $id were not stored"));
$row = $pdo->query(
    'SELECT `taskStateID`, `imageGeneration` FROM `images` JOIN `tasks` ON `taskImageID` = `imageID`'
    . " WHERE `imageID` = $id"
)->fetch(\PDO::FETCH_NUM);
$t->check('and it is complete: ' . json_encode($row), [4, 5] === array_map('intval', $row));
$t->check('the image has its new files', "upload $id" === @file_get_contents("$root/image$id/d1p1.img"));

// -------------------------------------------------------- 7. The schema step

$step = array_column(Schema::namedSteps(), null, 'id')['gh4025-image-capture-facts'] ?? null;
if ($t->check('the named step is registered', null !== $step)) {
    foreach ($step['run']() as $statement) {
        $pdo->exec($statement);
    }
    $t->check('the step adds the column, and an existing image has no facts', null === $stored($id)[0]);
    $t->check('a second run returns no statement', [] === $step['run']());
}

// ------------------------------------------------- 8. The partition sizes

// A capture of an image that has a size, and its task as $sizes says.
$sized = static function (?string $sizes) use ($add, $pdo): int {
    $id = $add(2, ['taskCapturedSize' => $sizes]);
    $pdo->exec("UPDATE `images` SET `imageSize` = '1000:2000:' WHERE `imageID` = $id");
    return $id;
};
$checkin = static function (int $id) use ($request): string {
    return trim($request('checkin', $id)['body']);
};
$report = static function (int $id, int ...$sizes): void {
    foreach ($sizes as $bytes) {
        FosProgress::apply(new Task($id), (array)FosProgress::parse([
            'bytes_done' => 1, 'bytes_total' => 2, 'rate_bps' => 1, 'elapsed_s' => 1, 'remaining_s' => 1, 'partition_bytes' => $bytes,
        ]));
    }
};
// [size of the image, its generation, the state of the task]
$now = static function (int $id) use ($pdo): array {
    return array_map('strval', $pdo->query(
        'SELECT `imageSize`, `imageGeneration`, `taskStateID` FROM `images`'
        . " JOIN `tasks` ON `taskImageID` = `imageID` WHERE `imageID` = $id"
    )->fetch(\PDO::FETCH_NUM));
};

$id = $sized(null);
$got = $checkin($id);
$report($id, 1500, 2500, 1500);
$t->check("a capture checks in and reports: the image keeps its size ($got) " . json_encode($now($id)), '##@GO' === $got && ['1000:2000:', '4', '3'] === $now($id));
$dev = $root . '/dev/' . str_replace(':', '', $mac($id));
rename($dev, $dev . '-away');
$got = $checkout($id);
$t->check("a checkout that is refused leaves the size ({$got['body']}) " . json_encode($now($id)), '##' !== trim($got['body']) && ['1000:2000:', '4', '3'] === $now($id));
rename($dev . '-away', $dev);
$got = $checkout($id);
$t->check("the retry stores the sizes of this capture ({$got['body']}) " . json_encode($now($id)), ['1500:2500:', '5', '4'] === $now($id));

$id = $sized(null);
$checkin($id);
$report($id, 1500);
$checkin($id);
$report($id, 1500, 2500);
$checkout($id);
$t->check('a computer that checks in twice stores each size once: ' . json_encode($now($id)), ['1500:2500:', '5', '4'] === $now($id));

$id = $sized(null);
$checkin($id);
$checkout($id);
$t->check('a capture that reported no size stores an empty one: ' . json_encode($now($id)), ['', '5', '4'] === $now($id));

// Checked in before the upgrade, which had cleared the size of the image.
$id = $sized(null);
$pdo->exec("UPDATE `images` SET `imageSize` = '1500:' WHERE `imageID` = $id");
$report($id, 2500);
$checkout($id);
$t->check('a capture from before the upgrade keeps all its sizes: ' . json_encode($now($id)), ['1500:2500:', '5', '4'] === $now($id));

$pdo->exec("INSERT INTO os (osID,osName,osFamily) VALUES (50,'Linux','linux')");
$id = $add();
$pdo->exec("UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = $id");
$capture = [
    'capturetask' => $id,
    'capturesource' => '/dev/vda',
    'capturediskseq' => '81',
];
$detected = [
    'schema_version' => 1, 'disk' => '/dev/vda', 'status' => 'detected', 'issues' => [],
    'candidates' => [[
        'name' => 'Debian GNU/Linux 12', 'family' => 'linux', 'distribution_id' => 'debian',
        'distribution' => 'Debian GNU/Linux', 'version' => '12'
    ]]
];
$storedOS = static function (int $id) use ($pdo): array {
    $row = $pdo->query("SELECT imageOSID, imageDetectedOS, imageGeneration FROM images WHERE imageID = $id")
        ->fetch(\PDO::FETCH_ASSOC);
    return [
        null === $row['imageOSID'] ? null : (int)$row['imageOSID'],
        json_decode((string)$row['imageDetectedOS'], true),
        (int)$row['imageGeneration'],
    ];
};
$oldFos = $request('checkin', $id);
$t->check('an old FOS is refused for an automatic image', 0 === strpos(trim($oldFos['body']), '##@FAIL '));
$preflight = $request('checkin', $id, [
    'captureos' => 'prepare',
    'capturereport' => json_encode($detected)
] + $capture);
$t->check('an authorized preflight returns the native ID', '##@OS 50' === trim($preflight['body']));
$t->check('a preflight does not set the image OS', [null, null, 4] === $storedOS($id));
$unadmitted = $checkout($id, ['captureos' => 'checkout'] + $capture);
$t->check('a prepared response alone cannot publish an automatic capture', '##' !== trim($unadmitted['body']));
$admitted = $request('checkin', $id, ['captureos' => 'admit'] + $capture);
$t->check("the normal capture check-in admits the prepared source ({$admitted['body']})", '##@GO' === trim($admitted['body']));
$moved = $checkout($id, ['captureos' => 'checkout', 'capturediskseq' => '82'] + $capture);
$t->check('checkout with a changed source does not publish', '##' !== trim($moved['body']));
$t->check('checkout with a changed source keeps the prior generation', [null, null, 4] === $storedOS($id));
$accepted = $checkout($id, ['captureos' => 'checkout'] + $capture);
$t->check("checkout with the bound source publishes ({$accepted['body']})", '##' === trim($accepted['body']));
$imageOS = $storedOS($id);
$t->check('the new generation has the native ID and the detailed Linux name',
    50 === $imageOS[0] && 'Debian GNU/Linux 12' === ($imageOS[1]['name'] ?? null) && 5 === $imageOS[2]);

$pdo->exec("INSERT INTO os (osID,osName,osFamily) VALUES (9,'Windows 10','windows')");
$id = $add();
$pdo->prepare('UPDATE images SET imageOSID = 50, imageDetectedOS = ? WHERE imageID = ?')
    ->execute([json_encode($imageOS[1]), $id]);
$manualCapture = ['capturetask' => $id] + $capture;
$windows = [
    'family' => 'windows', 'kind' => 'client', 'generation' => '10',
    'name' => 'Windows 10 Enterprise LTSC 21H2', 'product_name' => 'Windows 10 Enterprise LTSC Evaluation',
    'edition_id' => 'EnterpriseSEval', 'build' => 19044, 'version' => '21H2',
];
$preflight = $request('checkin', $id, [
    'captureos' => 'prepare',
    'capturereport' => json_encode(['candidates' => [$windows]] + $detected)
] + $manualCapture);
$t->check('a Windows report keeps the explicitly selected Linux ID', '##@OS 50' === trim($preflight['body']));
$admitted = $request('checkin', $id, ['captureos' => 'admit'] + $manualCapture);
$t->check('the explicit choice admits the capture', '##@GO' === trim($admitted['body']));
$log = $pdo->query("SELECT logText FROM taskLog WHERE taskID = $id ORDER BY id DESC LIMIT 1")->fetchColumn();
$t->check('the task log names the configured and observed OS',
    'Image operating system: Linux. Detected on the source: Windows 10 Enterprise LTSC 21H2.' === $log);
$moved = $checkout($id, ['captureos' => 'checkout', 'capturediskseq' => '82'] + $manualCapture);
$t->check('a failed manual recapture retains the OS, existing metadata, and generation',
    '##' !== trim($moved['body']) && [50, $imageOS[1], 4] === $storedOS($id));
$accepted = $checkout($id, ['captureos' => 'checkout'] + $manualCapture);
$manualOS = $storedOS($id);
$t->check('a successful manual recapture stores Windows metadata separately',
    '##' === trim($accepted['body']) && 50 === $manualOS[0] && 5 === $manualOS[2]
    && 9 === ($manualOS[1]['osID'] ?? null)
    && $windows['product_name'] === ($manualOS[1]['productName'] ?? null)
    && $windows['edition_id'] === ($manualOS[1]['editionID'] ?? null)
    && 19044 === ($manualOS[1]['build'] ?? null));

// A person edits the image while the capture runs. The capture still lands.
$id = $add();
$pdo->exec("UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = $id");
$edited = ['capturetask' => $id] + $capture;
$request('checkin', $id, ['captureos' => 'prepare', 'capturereport' => json_encode($detected)] + $edited);
$request('checkin', $id, ['captureos' => 'admit'] + $edited);
$pdo->exec("UPDATE images SET imageDetectOS = 0, imageOSID = 9 WHERE imageID = $id");
$silent = $checkout($id);
$t->check('a checkout that leaves out its admission does not publish', '##' !== trim($silent['body']) && 4 === $storedOS($id)[2]);
$landed = $checkout($id, ['captureos' => 'checkout'] + $edited);
$t->check("an operating system that a person picks during the capture stays ({$landed['body']})",
    '##' === trim($landed['body']) && 9 === $storedOS($id)[0] && 5 === $storedOS($id)[2]);
$id = $add();
$pdo->exec("UPDATE images SET imageDetectOS = 0, imageOSID = 50 WHERE imageID = $id");
$edited = ['capturetask' => $id] + $capture;
$request('checkin', $id, ['captureos' => 'prepare', 'capturereport' => json_encode($detected)] + $edited);
$request('checkin', $id, ['captureos' => 'admit'] + $edited);
$pdo->exec("UPDATE images SET imageDetectOS = 1, imageOSID = NULL WHERE imageID = $id");
$landed = $checkout($id, ['captureos' => 'checkout'] + $edited);
$t->check("a capture whose image lost its system lands with the one it was captured as ({$landed['body']})",
    '##' === trim($landed['body']) && 50 === $storedOS($id)[0] && 5 === $storedOS($id)[2]);
$id = $add();
$pdo->exec("UPDATE images SET imageDetectOS = 1, imageOSID = 50 WHERE imageID = $id");
$waiting = $request('checkin', $id);
$t->check("nor does it stop one that waits ({$waiting['body']})", false === strpos($waiting['body'], '##@FAIL'));
$landed = $checkout($id);
$t->check("the detection turned on during a plain capture does not lose it ({$landed['body']})",
    '##' === trim($landed['body']) && 50 === $storedOS($id)[0] && 5 === $storedOS($id)[2]);
$id = $add();
$pdo->prepare('UPDATE tasks SET taskCaptureOS = ? WHERE taskID = ?')->execute(['{"boot":"earlier","admitted":true}', $id]);
$landed = $checkout($id);
$t->check("the decision of an earlier boot does not stop a plain capture ({$landed['body']})", '##' === trim($landed['body']));

// A capture that a person started from the boot menu (#4495): always with a
// decision, also for an image that has an operating system.
$pdo->exec("INSERT INTO users (uId,uName,uPass) VALUES (900,'menu','x')");
$pdo->exec("INSERT INTO roles (rID,rName) VALUES (900,'menu')");
$pdo->exec("INSERT INTO rolePermissions (rpRoleID,rpName) VALUES (900,'host.task'),(900,'tasktype.2')");
$pdo->exec('INSERT INTO roleUserAssoc (ruaRoleID,ruaUserID) VALUES (900,900)');
$menu = static function () use ($add, $pdo): int {
    $id = $add();
    $pdo->exec("UPDATE images SET imageOSID = 50 WHERE imageID = $id");
    $pdo->exec("UPDATE hosts SET hostImage = $id WHERE hostID = $id");
    $pdo->prepare('INSERT INTO clientCaptureRequests (ccToken,ccHost,ccUser,ccSelection,ccStage,ccExpires,ccTask)'
        . " VALUES (?, ?, 900, ?, 1, '2026-01-02 00:00:00', ?)")
        ->execute([hash('sha256', "menu$id"), $id, ClientCapture::fingerprint(new Image($id)), $id]);
    return $id;
};
$id = $menu();
$field = ['clientcapture' => $id];
$report = ['captureos' => 'prepare', 'capturereport' => json_encode($detected)];
$edited = ['capturetask' => $id] + $capture;
$got = $request('checkin', $id, $report + $edited);
$t->check("a menu capture without clientcapture is refused ({$got['body']})", 0 === strpos(trim($got['body']), '##@FAIL'));
$got = $request('checkin', $id, $field);
$t->check("a menu capture without a report is refused ({$got['body']})", 0 === strpos(trim($got['body']), '##@FAIL'));
$got = $request('checkin', $id, ['fogreporttoken' => str_repeat('0', 64)] + $field + $report + $edited);
$t->check("a menu capture of another boot is refused ({$got['body']})", 0 === strpos(trim($got['body']), '##@FAIL'));
$got = $checkout($id);
$t->check("a menu capture without a decision does not publish ({$got['body']})", '##' !== trim($got['body']) && 4 === $storedOS($id)[2]);
$got = $request('checkin', $id, $field + $report + $edited);
$t->check("a menu capture with its report goes on ({$got['body']})", '##@OS 50' === trim($got['body']));
$pdo->exec("UPDATE images SET imageDesc = 'corrected' WHERE imageID = $id");
$got = $request('checkin', $id, $field + ['captureos' => 'admit'] + $edited);
$t->check("and an edit of the description does not stop it ({$got['body']})", '##@GO' === trim($got['body']));
$got = $checkout($id, ['captureos' => 'checkout'] + $edited);
$t->check("and it publishes ({$got['body']})", '##' === trim($got['body']) && 5 === $storedOS($id)[2]);

$id = $sized('1500:');
$pdo->exec('ALTER TABLE `tasks` DROP COLUMN `taskCapturedSize`');
$got = $checkout($id);
$t->check(
    "sizes that cannot be read stop the checkout ({$got['body']}) " . json_encode($now($id)),
    'Could not read the partition sizes of this capture.' === trim($got['body']) && ['1000:2000:', '4', '3'] === $now($id)
);
$t->check(
    'and nothing was moved',
    is_file($root . '/dev/' . str_replace(':', '', $mac($id)) . '/d1p1.img') && !file_exists("$root/image$id")
);

$t->finish();
