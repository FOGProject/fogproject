<?php
/**
 * The remote pull pass against a scratch database (ADR 0055, slice 3b).
 *
 * The REAL pass (RemotePull::pass() through ImagePull::run()), the REAL remote
 * source and the REAL database; the source server is stubbed at
 * ImagePull::$fetcher. It pins what the pass decides before and around a pull:
 *
 *  - an auto image at the source's generation, idle: the list is the only
 *    request;
 *  - an unreachable source (curl error 7): the cause and the first time are
 *    recorded, the last contact is kept, the time of the first failure is not
 *    moved by the second;
 *  - a changed key (curl error 90): the new pin is kept as pending, the error
 *    is pin_mismatch, the images get a message, no grant is asked;
 *  - a refused token (401): the error is http_401;
 *  - an image the source no longer lists: gone;
 *  - a local generation or a local manifest that is not the one the last pull
 *    left: conflict, and no grant is asked;
 *  - a task on the image: beforeMove() disables the image BEFORE it looks for
 *    a task (a task queued in between would otherwise start on files that are
 *    about to move), then restores it and waits;
 *  - the sweep: staged files of an image that is pulling stay, those of an
 *    image nobody pulls go;
 *  - the folder of another local image inside the pulled one stays as it is,
 *    and the new local manifest does not name its files (#3549);
 *  - a first pull into a folder that holds files no pull put there: conflict,
 *    and the files stay until an admin accepts the source copy (#3647);
 *  - a repeat pull into a folder with the files of an image in Recently
 *    Deleted, or of a live image with the same folder: it waits (#3781);
 *  - Image::save() refuses isEnabled = 1 while the link is moving and before
 *    the first pull ever finished (decision 7);
 *  - a WIM image (#3577): a new generation sets the compression, the index and
 *    the applied size, never the engine; a row with a bad value or another
 *    engine moves no file; a renewed grant does not replace the checked row;
 *    an edition of the image (#3571) stops being current;
 *  - "Pull all images" (#3089): which images the pass adds, that an unlinked or
 *    deleted one stays away, the reason of one it cannot add, that it acts only
 *    with the current rights of the user who turned it on, and that a change
 *    while the source answers adds nothing.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13503' php tests/remote-pull-pass-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP remote pull pass DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/remote-pull-fixture.php';
require_once __DIR__ . '/lib/bin-read-hook.php';
require_once __DIR__ . '/lib/wim-file.php';

use FOG\Items\Image;
use FOG\Service\ImagePull;
use FOG\Util\ImageIntegrity;
use FOG\Util\WimImport;
use FOG\Util\StoragePaths;

$ctx = rpfBoot('rppass');
$t = new FogChecks();
$pdo = $ctx['pdo'];
$root = $ctx['root'];
$world = $ctx['world'];

$gen1 = ['A.img' => str_repeat('a1', 40), 'B.img' => str_repeat('b1', 50)];
$gen2 = ['A.img' => str_repeat('a2', 40), 'B.img' => str_repeat('b2', 50)];
rpfLocalImage($pdo, $root, 10, 'win11', $gen1, 1, 1);
rpfLink(
    $pdo,
    10,
    [
        'riRemoteGeneration' => 1, 'riLocalGeneration' => 1, 'riManifestSha256' => rpfLocalManifestSha(10, 1),
        'riLastSuccess' => '2026-01-01 00:00:00', 'riWasEnabled' => 1,
    ],
    $world
);
$sha1 = rpfLocalManifestSha(10, 1);
$pass = function () use ($world): string {
    $world->forget();
    $log = '';
    rpfPuller($log)->run([]);
    return $log;
};
$kinds = function () use ($world): array {
    return array_map(function ($e) {
        return $e[1];
    }, $world->log);
};
$link = function () use ($pdo) {
    return rpfRow($pdo, 'SELECT * FROM remoteImages WHERE riID = 1');
};
$server = function () use ($pdo) {
    return rpfRow($pdo, 'SELECT * FROM remoteServers WHERE rsID = 1');
};
$reset = function () use ($pdo, $world, $sha1) {
    $pdo->exec(
        "UPDATE remoteImages SET riState = 'idle', riMessage = '', riPullGeneration = NULL, riPullRequested = 0, "
        . "riAuto = 1, riRemoteGeneration = 1, riLocalGeneration = 1, riManifestSha256 = '$sha1', "
        . "riLastSuccess = '2026-01-01 00:00:00', riWasEnabled = 1"
    );
    $pdo->exec('UPDATE images SET imageEnabled = 1, imageGeneration = 1 WHERE imageID = 10');
    $pdo->exec("UPDATE remoteServers SET rsLastError = '', rsUnreachableSince = NULL, rsPendingPin = '', rsLastContact = NULL");
    $world->listErrno = 0;
    $world->listError = '';
    $world->listStatus = 200;
    $world->listed = true;
    $world->transferable = true;
    $world->grantStatus = 201;
};

// ---------------------------------------------------------------------------
// An auto image at the source's generation, idle: the list is all.
// ---------------------------------------------------------------------------
$reset();
$world->generation = 1;
$world->files = $gen1;
$pass();
$t->check('idle, same generation: the list is the only request', ['list'] === $kinds());
$t->check('idle, same generation: the server records a contact and no error', '' !== (string)$server()['rsLastContact'] && '' === (string)$server()['rsLastError']);
$t->check('idle, same generation: the link is untouched', 'idle' === $link()['riState'] && 1 === (int)$link()['riRemoteGeneration']);

$pdo->exec("UPDATE images SET imageDateTime = '', imageLastDeploy = '2025-03-05 00:00:00', imageProtect = 1 WHERE imageID = 10");
$imageRow = function () use ($pdo): array {
    return rpfRow($pdo, 'SELECT * FROM images WHERE imageID = 10');
};
$captureState = function () use ($pdo, $imageRow, $link, $root): array {
    $image = $imageRow();
    unset($image['imageDateTime']);
    return [
        $image,
        $link(),
        $pdo->query('SELECT * FROM imageManifestFiles ORDER BY imfID')->fetchAll(\PDO::FETCH_ASSOC),
        $pdo->query('SELECT * FROM imageVerifications ORDER BY ivID')->fetchAll(\PDO::FETCH_ASSOC),
        hash_file('sha256', $root . '/win11/A.img'),
        hash_file('sha256', $root . '/win11/B.img'),
    ];
};
$before = $captureState();
$missing = $imageRow()['imageDateTime'];
$world->listFields = ['createdTime' => '2025-03-04 05:06:07'];
$pass();
$t->check(
    'idle, same generation: the list backfills the original capture time',
    '2025-03-04 05:06:07' === $imageRow()['imageDateTime'] && ['list'] === $kinds()
);
$t->check('backfill updates only the capture date', $before === $captureState());
$world->listFields = ['createdTime' => '2025-03-06 07:08:09'];
$pass();
$t->check(
    'another pass keeps a valid capture time and asks only for the list',
    '2025-03-04 05:06:07' === $imageRow()['imageDateTime'] && $before === $captureState() && ['list'] === $kinds()
);
$pdo->exec("UPDATE images SET imageDateTime = '' WHERE imageID = 10");
foreach ([[], ['createdTime' => '2025-02-29 05:06:07'], ['createdTime' => '1900-01-01 00:00:00'], ['createdTime' => "2025-03-04 05:06:07\0"]] as $fields) {
    $world->listFields = $fields;
    $pass();
    $t->check('missing or invalid list date is skipped: ' . json_encode($fields), $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
}
$world->listFields = ['createdTime' => '2025-03-04 05:06:07'];
$world->listStatus = 403;
$pass();
$t->check('a source permission refusal prevents backfill', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
$world->listStatus = 200;
$world->listErrno = 90;
$pass();
$t->check('a TLS pin mismatch prevents backfill', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
$reset();
$world->transferable = false;
$pass();
$t->check('an unverified source copy cannot supply the capture time', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
$world->transferable = true;
$pdo->exec("UPDATE remoteImages SET riManifestSha256 = '' WHERE riID = 1");
$pass();
$t->check('a mismatched local manifest prevents backfill', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
$reset();
$pdo->exec('UPDATE images SET imageGeneration = 2 WHERE imageID = 10');
$pass();
$t->check('a changed local generation prevents backfill', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());
$reset();
$pdo->exec('UPDATE remoteImages SET riAuto = 0 WHERE riID = 1');
$pass();
$t->check('a manual-only link stays untouched without a request', $missing === $imageRow()['imageDateTime'] && ['list'] === $kinds());

// Pull now still checks the remote manifest, including on an older source.
$world->listFields = [];
$world->imageRow = ['createdTime' => '2025-03-04 05:06:07'];
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1 WHERE riID = 1');
$pass();
$t->check(
    'Pull now backfills from an older source grant without downloading the current files',
    '2025-03-04 05:06:07' === $imageRow()['imageDateTime'] && ['list', 'grant', 'manifest'] === $kinds()
    && 1 === (int)$imageRow()['imageGeneration'] && 1 === (int)$link()['riRemoteGeneration'] && 0 === (int)$link()['riPullRequested']
);
$world->imageRow = ['createdTime' => '2025-03-06 07:08:09'];
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1 WHERE riID = 1');
$pass();
$t->check('Pull now preserves a valid capture time at the same generation', '2025-03-04 05:06:07' === $imageRow()['imageDateTime']);
$world->imageRow = [];
$pdo->exec('UPDATE images SET imageProtect = 0, imageLastDeploy = NULL WHERE imageID = 10');

// ---------------------------------------------------------------------------
// Unreachable.
// ---------------------------------------------------------------------------
$reset();
$world->generation = 1;
$world->files = $gen1;
$pass();
$pdo->exec("UPDATE remoteServers SET rsLastContact = '2026-02-02 02:02:02'");
$world->listErrno = 7;
$world->listError = 'Failed to connect to src.example.test port 443';
$pass();
$s = $server();
$firstDown = (string)$s['rsUnreachableSince'];
$t->check(
    'unreachable (7): the cause and the first time are recorded, the last contact is kept, no grant is asked',
    '' !== $firstDown && 0 === strpos((string)$s['rsLastError'], 'Failed to connect') && '2026-02-02 02:02:02' === (string)$s['rsLastContact']
    && ['list'] === $kinds()
);
$pdo->exec("UPDATE remoteServers SET rsUnreachableSince = '2026-03-03 03:03:03'");
$pass();
$t->check('unreachable again: the time of the first failure does not move', '2026-03-03 03:03:03' === (string)$server()['rsUnreachableSince']);
foreach ([6, 28] as $errno) {
    $pdo->exec("UPDATE remoteServers SET rsUnreachableSince = NULL, rsLastError = ''");
    $world->listErrno = $errno;
    $pass();
    $t->check("unreachable ($errno) is recorded like 7", '' !== (string)$server()['rsUnreachableSince']);
}
$world->listErrno = 0;
$pass();
$t->check('the source answers again: the unreachable time is cleared', null === $server()['rsUnreachableSince'] && '' === (string)$server()['rsLastError']);

// ---------------------------------------------------------------------------
// A changed key.
// ---------------------------------------------------------------------------
$reset();
$newPin = str_repeat('N', 43) . '=';
RpfRemote::$livePin = $newPin;
$world->listErrno = 90;
$world->listError = 'SSL: public key does not match pinned public key';
$pass();
$s = $server();
$t->check(
    'a changed key (90): pin_mismatch, the new pin is kept as pending, the confirmed pin is not replaced, no grant is asked',
    'pin_mismatch' === $s['rsLastError'] && $newPin === $s['rsPendingPin'] && str_repeat('B', 43) . '=' === $s['rsPin'] && ['list'] === $kinds()
);
$t->check('a changed key: the linked image gets a message', '' !== (string)$link()['riMessage']);
RpfRemote::$livePin = '';

// ---------------------------------------------------------------------------
// A refused token and a vanished image.
// ---------------------------------------------------------------------------
$reset();
$world->listStatus = 401;
$pass();
$t->check('a refused token: the error is http_401 and a message is shown', 'http_401' === $server()['rsLastError'] && '' !== (string)$link()['riMessage'] && ['list'] === $kinds());
foreach ([403, 500] as $code) {
    $reset();
    $world->listStatus = $code;
    $pdo->exec("UPDATE remoteServers SET rsUnreachableSince = '2026-03-03 03:03:03'");
    $pass();
    $t->check(
        "a source that answers $code is not unreachable (#3451); got " . json_encode($server()['rsLastError']),
        'http_' . $code === $server()['rsLastError'] && null === $server()['rsUnreachableSince']
    );
}
$reset();
$world->listed = false;
$pass();
$t->check('an image the source no longer lists: gone', 'gone' === $link()['riState'] && ['list'] === $kinds());
// What the answer of a grant does to a linked image. The body of an answer that
// is not 201 is not read, so curl's text for it says nothing.
foreach ([
    401 => ['idle', 'The source server refused the API token (HTTP 401).'],
    403 => ['gone', 'The source refused a grant (HTTP 403).'],
    404 => ['gone', 'The source refused a grant (HTTP 404).'],
    409 => ['gone', 'The source refused a grant (HTTP 409).'],
    500 => ['idle', 'Paused: the grant request failed: HTTP 500'],
    503 => ['idle', 'Paused: the grant request failed: HTTP 503'],
    0 => ['idle', 'Paused: the grant request failed: Failure writing output to destination'],
] as $code => $want) {
    foreach (['idle', 'moving'] as $state) {
        $reset();
        $world->generation = 2;
        $world->files = $gen2;
        $world->grantStatus = $code;
        $pdo->exec("UPDATE remoteImages SET riState = '$state'");
        $pass();
        $got = [$link()['riState'], $link()['riMessage'], $server()['rsLastError']];
        $message = 'moving' === $state && 'gone' === $want[0]
            ? $want[1] . ' The image stays disabled until a pull finishes.'
            : $want[1];
        $t->check(
            "a grant that answers $code for a linked image that is $state: " . json_encode($got),
            ['moving' === $state ? 'moving' : $want[0], $message, 401 === $code ? 'http_401' : ''] === $got && ['list', 'grant'] === $kinds()
        );
    }
}
$world->grantStatus = 201;
$reset();
$world->generation = 2147483648;
$pass();
$world->generation = 2;
$t->check('a generation that the database cannot store: the grant is not used, and the message says so: ' . $link()['riMessage'],
    'idle' === $link()['riState'] && 'The source sent a grant that cannot be used.' === $link()['riMessage']);

// ---------------------------------------------------------------------------
// Conflicts: the local copy is not the one the last pull left.
// ---------------------------------------------------------------------------
$reset();
$world->generation = 2;
$world->files = $gen2;
$pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
$pass();
$t->check('a local generation that is not the last pull\'s: conflict, no grant', 'conflict' === $link()['riState'] && ['list'] === $kinds());
$reset();
$pdo->exec("UPDATE remoteImages SET riManifestSha256 = '" . str_repeat('0', 64) . "'");
$pass();
$t->check('a local manifest that is not the last pull\'s: conflict, no grant', 'conflict' === $link()['riState'] && ['list'] === $kinds());

// ---------------------------------------------------------------------------
// A task on the image: the order of beforeMove().
// ---------------------------------------------------------------------------
$reset();
$world->generation = 2;
$world->files = $gen2;
RpfSource::forget();
RpfSource::$taskHook = function () {
    return true;
};
$pass();
$l = $link();
$t->check(
    'a task uses the image: beforeMove() had disabled the image when it looked for the task',
    '0' === implode(',', RpfSource::$enabledAtCheck)
);
$t->check(
    'a task uses the image: the image is enabled again, the link is pulling, with a Waiting message, nothing moved',
    1 === (int)rpfRow($pdo, 'SELECT imageEnabled FROM images WHERE imageID = 10')['imageEnabled'] && 'pulling' === $l['riState']
    && 0 === strpos((string)$l['riMessage'], 'Waiting') && rpfLive($root . '/win11') === $gen1
);
$staging = $root . '/.fog-pull/10';
$t->check('a task uses the image: the staged files are kept for the next pass', is_dir($staging) && 2 === count(glob($staging . '/*.ok')));

// ---------------------------------------------------------------------------
// The sweep: a staged folder of an image nobody pulls goes; this one stays.
// ---------------------------------------------------------------------------
mkdir($root . '/.fog-pull/99', 0755, true);
file_put_contents($root . '/.fog-pull/99/' . hash('sha256', 'X.img') . '.ok', 'x');
$pass();
$t->check('the sweep keeps the staged folder of a pulling image and removes that of an image nobody pulls', is_dir($staging) && !file_exists($root . '/.fog-pull/99'));
RpfSource::$taskHook = null;

// ---------------------------------------------------------------------------
// A local capture while a pull waits or fetches is never overwritten.
// ---------------------------------------------------------------------------
$clearStaging = function () use ($root) {
    foreach (glob($root . '/.fog-pull/*/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob($root . '/.fog-pull/*') ?: [] as $d) {
        @rmdir($d);
    }
};
$restoreLocal = function () use ($pdo, $root, $gen1) {
    $pdo->exec('DELETE FROM imageManifestFiles WHERE imfImageID = 10');
    $gen1Manifest = [];
    foreach ($gen1 as $path => $bytes) {
        file_put_contents($root . '/win11/' . $path, $bytes);
        $gen1Manifest[$path] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
    }
    (new \FOG\Managers\ImageManifestFileManager())->replace(10, 1, $gen1Manifest);
};
$enabled = function () use ($pdo): int {
    return (int)rpfRow($pdo, 'SELECT imageEnabled FROM images WHERE imageID = 10')['imageEnabled'];
};
$pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
$pass();
$t->check(
    'a capture while the pull waited for its task: conflict, no grant, and the local files stay',
    'conflict' === $link()['riState'] && ['list'] === $kinds() && $gen1 === rpfLive($root . '/win11') && 1 === $enabled()
);
$clearStaging();
$reset();
$world->generation = 2;
$world->files = $gen2;
RpfSource::$taskHook = function () use ($pdo) {
    $pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
    return false;
};
$pass();
RpfSource::$taskHook = null;
$t->check(
    'a capture that ends while the files are fetched: conflict, the local files stay, and the image is enabled again',
    'conflict' === $link()['riState'] && $gen1 === rpfLive($root . '/win11') && 1 === $enabled()
    && 0 === strpos((string)$link()['riMessage'], 'The local copy was changed')
);
$clearStaging();
$reset();
$pdo->exec("UPDATE remoteImages SET riState = 'new', riRemoteGeneration = NULL, riLocalGeneration = NULL, riManifestSha256 = NULL, riLastSuccess = NULL");
$pass();
$t->check(
    'a picked image that was captured before its first pull: conflict, and the local files stay',
    'conflict' === $link()['riState'] && $gen1 === rpfLive($root . '/win11')
);
// An imported WIM file on a picked image is local content too (#3577).
$clearStaging();
$reset();
$pdo->exec("UPDATE remoteImages SET riState = 'new', riRemoteGeneration = NULL, riLocalGeneration = NULL, riManifestSha256 = NULL, riLastSuccess = NULL");
$pdo->exec("UPDATE images SET imageEngine = 'wim', imageWimIndex = 1, imageWimAppliedBytes = 7, imageGeneration = 1 WHERE imageID = 10");
file_put_contents($root . '/win11/image.wim', 'IMPORTED');
$world->imageRow = ['engine' => 'wim', 'wimCompress' => 'fast', 'wimIndex' => '1', 'wimAppliedBytes' => '9'];
$pass();
$t->check(
    'a picked image with an imported WIM file: conflict at the first pull, and the file stays',
    'conflict' === $link()['riState'] && ['list'] === $kinds() && 'IMPORTED' === file_get_contents($root . '/win11/image.wim')
);
$world->imageRow = [];
unlink($root . '/win11/image.wim');
$pdo->exec("UPDATE images SET imageEngine = 'partclone', imageWimAppliedBytes = 0 WHERE imageID = 10");
$pdo->exec("UPDATE remoteImages SET riState = 'idle', riLocalGeneration = 1, riManifestSha256 = '$sha1', riPullRequested = 1");
RpfSource::$taskHook = function () {
    return true;
};
$pass();
RpfSource::$taskHook = null;
$t->check('the source copy that an admin accepted is pulled', 'pulling' === $link()['riState'] && in_array('grant', $kinds(), true));
$clearStaging();
$reset();
$pdo->exec("UPDATE remoteImages SET riState = 'moving'");
$pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
RpfSource::$taskHook = function () {
    return true;
};
$pass();
RpfSource::$taskHook = null;
$t->check('a half-moved image is never a conflict', 'moving' === $link()['riState'] && in_array('grant', $kinds(), true));
$clearStaging();
$reset();
// A capture that lands holds the lock of the folder: its task has ended, and
// the new generation is not saved yet.
$other = new \PDO(
    preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')),
    (string)getenv('FOG_TEST_USER'),
    (string)getenv('FOG_TEST_PASS'),
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);
$hold = $other->prepare('SELECT GET_LOCK(?, 0)');
$dbName = $pdo->query('SELECT DATABASE()')->fetchColumn();
foreach ([
    'this folder' => '127.0.0.1|' . strtolower(ltrim($root . '/win11', '/')),
    'another storage group' => $dbName . '|image|10',
] as $where => $key) {
    $lockName = 'fog_landing_' . md5($key);
    $hold->execute([$lockName]);
    $t->check("the test holds the lock of $where", 1 === (int)$hold->fetchColumn());
    $hold->closeCursor();
    $pass();
    $t->check(
        "a capture is landing in $where: the pull waits, and nothing moves",
        'pulling' === $link()['riState']
        && 'Waiting: a capture, a WIM import or a remote pull is writing the files of this image' === $link()['riMessage']
        && $gen1 === rpfLive($root . '/win11') && 1 === $enabled()
    );
    $other->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
    $pass();
    $hold->execute([$lockName]);
    $t->check(
        "the pull runs after the capture in $where, and gives the lock back",
        'idle' === $link()['riState'] && 1 === (int)$hold->fetchColumn()
    );
    $hold->closeCursor();
    $other->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
    $restoreLocal();
    $clearStaging();
    $reset();
}
$other = $hold = null;
$restoreLocal();
$clearStaging();
$reset();
// The daemon stops, or the database fails, at the task check.
$atCheck = '';
RpfSource::$taskHook = function () use ($link, &$atCheck) {
    $atCheck = (string)$link()['riState'];
    throw new \RuntimeException('the database failed');
};
try {
    $pass();
} catch (\RuntimeException $e) {
    unset($e);
}
RpfSource::$taskHook = null;
$t->check('a pull that stops at the task check is not moving yet, and the image is enabled (' . $atCheck . ')', 'pulling' === $atCheck && 'pulling' === $link()['riState'] && 1 === $enabled());
$clearStaging();
$reset();
// The source has a new generation with the same files. A capture ended after
// the file list was read.
$world->files = $gen1;
$world->onRequest = function ($kind) use ($pdo) {
    if ('manifest' === $kind) {
        $pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
    }
};
$pass();
$world->onRequest = null;
$t->check(
    'a capture during a pull that moves no file: conflict, and the capture keeps its generation',
    'conflict' === $link()['riState'] && 5 === (int)rpfRow($pdo, 'SELECT imageGeneration FROM images WHERE imageID = 10')['imageGeneration']
);
// Something changed the generation after the gate: the lock went with a lost
// database connection, or a writer takes no lock.
foreach (['no file' => $gen1, 'files' => $gen2] as $what => $files) {
    $restoreLocal();
    $clearStaging();
    $reset();
    $world->files = $files;
    RpfSource::$doneHook = function () use ($pdo) {
        $pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
    };
    $pass();
    RpfSource::$doneHook = null;
    $t->check(
        "a new generation while a pull moves $what: conflict, the new generation stays, the image is enabled",
        'conflict' === $link()['riState'] && 1 === $enabled()
        && 5 === (int)rpfRow($pdo, 'SELECT imageGeneration FROM images WHERE imageID = 10')['imageGeneration']
    );
}
$restoreLocal();
$world->files = $gen2;
$clearStaging();
$reset();

// ---------------------------------------------------------------------------
// An image that waits for data (#3690): only a pull that done() records
// clears the state. The engine switch refuses a linked image, so the state is
// set by hand here.
// ---------------------------------------------------------------------------
$dataState = function () use ($pdo): int {
    return (int)rpfRow($pdo, 'SELECT imageDataState FROM images WHERE imageID = 10')['imageDataState'];
};
$generationNow = function () use ($pdo): int {
    return (int)rpfRow($pdo, 'SELECT imageGeneration FROM images WHERE imageID = 10')['imageGeneration'];
};
$world->generation = 2;
// First the pull that done() does not record: the generation moved on.
$pdo->exec('UPDATE images SET imageDataState = 1 WHERE imageID = 10');
$recorded = 0;
RpfSource::$doneHook = function () use ($pdo, &$recorded) {
    $recorded++;
    $pdo->exec('UPDATE images SET imageGeneration = 5 WHERE imageID = 10');
};
$pass();
RpfSource::$doneHook = null;
$t->check(
    'done() that does not land keeps the data state 1 (link ' . $link()['riState'] . ", state {$dataState()})",
    1 === $recorded && 'conflict' === $link()['riState'] && 5 === $generationNow() && 1 === $dataState()
);
$restoreLocal();
$clearStaging();
$reset();
$pdo->exec('UPDATE images SET imageDataState = 1 WHERE imageID = 10');
$pass();
$t->check(
    'done() of an image that waits for data sets the data state to 0 (link ' . $link()['riState'] . ", state {$dataState()})",
    'idle' === $link()['riState'] && 2 === $generationNow() && 0 === $dataState()
);
$pdo->exec('UPDATE images SET imageDataState = 0 WHERE imageID = 10');
$restoreLocal();
$clearStaging();
$reset();
// ---------------------------------------------------------------------------
// Image::save() lock (decision 7).
// ---------------------------------------------------------------------------
$reset();
$trySave = function () {
    $Image = new \FOG\Items\Image(10);
    $Image->set('isEnabled', 1);
    try {
        $Image->save();
        return 'saved';
    } catch (\InvalidArgumentException $e) {
        return 'refused ' . $e->getCode();
    }
};
$t->check('Image::save(): a pulled image with a finished first pull may be enabled', 'saved' === $trySave());
$pdo->exec("UPDATE remoteImages SET riState = 'moving'");
$t->check('Image::save(): refuses isEnabled = 1 while the link is moving', 'refused 400' === $trySave());
$pdo->exec("UPDATE remoteImages SET riState = 'idle', riLastSuccess = NULL");
$t->check('Image::save(): refuses isEnabled = 1 before the first pull finished', 'refused 400' === $trySave());
$pdo->exec("UPDATE remoteImages SET riLastSuccess = '2026-01-01 00:00:00'");
$Image = new \FOG\Items\Image(10);
$Image->set('isEnabled', 0)->set('name', 'renamed');
$pdo->exec("UPDATE remoteImages SET riState = 'moving'");
$t->check('Image::save(): disabling or renaming a moving image is not refused', false !== $Image->save());

// ---------------------------------------------------------------------------
// A pull at the generation the link records, after a local file changed: the
// moves ran, so done() must record them and enable the image again.
// ---------------------------------------------------------------------------
$clearStaging();
$reset();
file_put_contents($root . '/win11/A.img', 'changed locally');
$world->generation = 1;
$world->files = $gen1;
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1');
$pass();
$l = $link();
$img = rpfRow($pdo, 'SELECT imageEnabled, imageGeneration FROM images WHERE imageID = 10');
$live = rpfLive($root . '/win11');
$rows = [];
foreach ($pdo->query('SELECT imfPath, imfSha256 FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = ' . (int)$img['imageGeneration']) as $r) {
    $rows[$r['imfPath']] = $r['imfSha256'];
}
ksort($rows);
$t->check('a pull at the recorded generation that moved a file: A is the source\'s again', $gen1 === $live);
$t->check('a pull at the recorded generation that moved a file: the image is enabled again', 1 === (int)$img['imageEnabled']);
$t->check(
    'a pull at the recorded generation that moved a file: the local master row is Verified at the new generation',
    'verified' === rpfRow($pdo, 'SELECT ivState FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7')['ivState']
    && (int)$img['imageGeneration'] === (int)rpfRow($pdo, 'SELECT ivGeneration FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7')['ivGeneration']
    && 2 === (int)$img['imageGeneration']
);
$t->check(
    'a pull at the recorded generation that moved a file: the manifest rows match the files',
    array_map(function ($b) {
        return hash('sha256', $b);
    }, $gen1) === $rows
);
$t->check('a pull at the recorded generation that moved a file: the link is idle', 'idle' === $l['riState'] && 0 === (int)$l['riPullRequested']);

// ---------------------------------------------------------------------------
// The pull lands on the master of group 1 (#2961). When group 1 is not the
// image's primary group, group 1 holds the newest copy, so replication copies
// from it. When group 1 is the primary group, no flag is set.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1'), (2, 'g2')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (10, 1, 0), (10, 2, 1)');
$flags = function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT `igaStorageGroupID`, `igaNewest` FROM `imageGroupAssoc` WHERE `igaImageID` = 10 ORDER BY 1')->fetchAll(\PDO::FETCH_KEY_PAIR));
};
// The pull above purged the generation 1 manifest; the link's conflict check
// needs it back, as $reset() puts the image at generation 1.
$gen1Manifest = [];
foreach ($gen1 as $path => $bytes) {
    $gen1Manifest[$path] = ['size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
}
$restoreManifest = function () use ($gen1Manifest) {
    (new \FOG\Managers\ImageManifestFileManager())->replace(10, 1, $gen1Manifest);
};
$restoreManifest();
$clearStaging();
$reset();
file_put_contents($root . '/win11/A.img', 'changed locally again');
$world->generation = 1;
$world->files = $gen1;
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1');
$pass();
$t->check(
    'a pull that lands on the master of a group that is not the primary group: that group holds the newest copy (' . json_encode($flags()) . ')',
    [1 => 1, 2 => 0] === $flags() && 'idle' === $link()['riState']
);
$pdo->exec('UPDATE `imageGroupAssoc` SET `igaPrimary` = (`igaStorageGroupID` = 1), `igaNewest` = 0 WHERE `igaImageID` = 10');
$restoreManifest();
$clearStaging();
$reset();
file_put_contents($root . '/win11/A.img', 'changed locally a third time');
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1');
$pass();
$t->check(
    'a pull that lands on the master of the primary group sets no flag (' . json_encode($flags()) . ')',
    [1 => 0, 2 => 0] === $flags() && 'idle' === $link()['riState']
);
$pdo->exec('DELETE FROM `imageGroupAssoc` WHERE `igaImageID` = 10');

// ---------------------------------------------------------------------------
// A first pull that waits for a task leaves the image disabled (it has no
// files of the source yet).
// ---------------------------------------------------------------------------
$clearStaging();
$reset();
$pdo->exec(
    "UPDATE remoteImages SET riState = 'new', riRemoteGeneration = NULL, riLocalGeneration = NULL, "
    . "riManifestSha256 = NULL, riLastSuccess = NULL, riWasEnabled = 1"
);
$pdo->exec('UPDATE images SET imageEnabled = 0, imageGeneration = 0 WHERE imageID = 10');
array_map('unlink', glob($root . '/win11/*'));
$world->generation = 2;
$world->files = $gen2;
RpfSource::forget();
RpfSource::$taskHook = function () {
    return true;
};
$pass();
RpfSource::$taskHook = null;
$l = $link();
$t->check(
    'a first pull that waits for a task: the image stays disabled and the link is pulling',
    0 === (int)rpfRow($pdo, 'SELECT imageEnabled FROM images WHERE imageID = 10')['imageEnabled'] && 'pulling' === $l['riState']
    && 0 === strpos((string)$l['riMessage'], 'Waiting')
);
$clearStaging();

// ---------------------------------------------------------------------------
// The sweep keys a root by its real path: a folder and a symlink to it are
// one root, and a cut image's staged files stay whichever of them is asked.
// ---------------------------------------------------------------------------
$linkPath = $ctx['work'] . '/images-link';
symlink($root, $linkPath);
class RpfSweepPull extends RpfPull
{
    /** @var list<array{0: string, 1: array}> the sweeps: ftppath, keep */
    public static $swept = [];

    public function sweep($node, array $keep): void
    {
        self::$swept[] = [(string)$node->ftppath, $keep];
    }

    /**
     * @return array the sweeps so far
     */
    public static function sweeps(): array
    {
        return self::$swept;
    }
}
$reset();
$pdo->exec("UPDATE remoteImages SET riState = 'pulling'");
$pdo->exec('UPDATE remoteServers SET rsEnabled = 0');
RpfSweepPull::$swept = [];
$sweepLog = '';
(new RpfSweepPull(
    ['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'],
    '/usr/bin/setpriv',
    [],
    RpfPull::$script,
    function ($line) use (&$sweepLog) {
        $sweepLog .= $line . "\n";
    }
))->run([
    (object)['id' => 7, 'name' => 'master', 'ip' => '127.0.0.1', 'ftppath' => $root, 'storagegroupID' => 1],
    (object)['id' => 8, 'name' => 'alias', 'ip' => '127.0.0.2', 'ftppath' => $linkPath, 'storagegroupID' => 1],
]);
$pdo->exec('UPDATE remoteServers SET rsEnabled = 1');
$t->check(
    'a folder and a symlink to it sweep once, and the cut image\'s id is kept',
    1 === count(RpfSweepPull::sweeps()) && [10] === RpfSweepPull::sweeps()[0][1]
);
$t->check(
    'the sweep key of a folder and of a symlink to it is the real path; a path that does not resolve keeps its own text',
    realpath($root) === ImagePull::sweepKey((object)['ftppath' => $linkPath])
    && realpath($root) === ImagePull::sweepKey((object)['ftppath' => $root . '/'])
    && '/no/such/root' === ImagePull::sweepKey((object)['ftppath' => '/no/such/root/'])
);

// ---------------------------------------------------------------------------
// A failed auto link waits for the source to change; Pull now still runs it.
// ---------------------------------------------------------------------------
// The pulls above moved the local copy on: put back generation 1 and its manifest rows.
$restoreLocal();
$clearStaging();
$reset();
$failNext = new \ArrayObject(['on' => false]);
$world->onRequest = function ($kind) use ($world, $failNext) {
    // A file that is not in the grant's manifest: the manifest check fails the image.
    if ($failNext['on'] && 'manifest' === $kind) {
        $world->files['Z.img'] = 'zz';
    }
};
$world->generation = 2;
$world->files = $gen2;
$failNext['on'] = true;
$pass();
$world->files = $gen2;
$failNext['on'] = false;
$l = $link();
$t->check(
    'an auto link that fails is failed, with the failed generation in riPullGeneration',
    'failed' === $l['riState'] && 2 === (int)$l['riPullGeneration'] && ['list', 'grant', 'manifest'] === $kinds()
);
$pass();
$t->check('a failed auto link at the same listed generation does not run again: the list is the only request', ['list'] === $kinds() && 'failed' === $link()['riState']);
$pdo->exec('UPDATE remoteImages SET riPullRequested = 1');
$pass();
$t->check('Pull now runs a failed link at the same listed generation', in_array('grant', $kinds(), true) && 'idle' === $link()['riState']);
$restoreLocal();
$clearStaging();
$reset();
$world->generation = 2;
$failNext['on'] = true;
$pass();
$world->files = $gen2;
$failNext['on'] = false;
$world->generation = 3;
$pass();
$t->check(
    'a failed auto link runs again when the listed generation changes',
    in_array('grant', $kinds(), true) && 'idle' === $link()['riState'] && 3 === (int)$link()['riRemoteGeneration']
);
$world->onRequest = null;

// ---------------------------------------------------------------------------
// The admin disabled an idle image; the source moves on with the same files.
// The pull moves and removes nothing, so done() records the generation and
// leaves the image as the admin set it.
// ---------------------------------------------------------------------------
$restoreLocal();
$clearStaging();
$reset();
$pdo->exec('UPDATE images SET imageEnabled = 0 WHERE imageID = 10');
$world->generation = 2;
$world->files = $gen1;
$pass();
$t->check(
    'an idle image the admin disabled stays disabled after a pull that changed no file',
    ['list', 'grant', 'manifest'] === $kinds() && 'idle' === $link()['riState'] && 2 === (int)$link()['riRemoteGeneration']
    && 0 === (int)rpfRow($pdo, 'SELECT imageEnabled FROM images WHERE imageID = 10')['imageEnabled']
);

// ---------------------------------------------------------------------------
// #3050: a pull that moves a new source generation copies the source's
// architecture (by name), sector size, size and capture time.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT IGNORE INTO `architectures` (`archName`) VALUES ('x86_64'), ('arm64')");
$arm = (int)$pdo->query("SELECT `archID` FROM `architectures` WHERE `archName` = 'arm64'")->fetchColumn();
$meta = function () use ($pdo) {
    return rpfRow($pdo, 'SELECT imageArchID, imageSectorSize, imageSize, imageDateTime FROM images WHERE imageID = 10');
};
$pullGen2 = function (array $row) use ($world, $gen1, $pdo, $restoreLocal, $clearStaging, $reset, $pass) {
    $restoreLocal();
    $clearStaging();
    $reset();
    $pdo->exec("UPDATE images SET imageArchID = NULL, imageSectorSize = NULL, imageSize = '', imageDateTime = '2020-01-01 00:00:00' WHERE imageID = 10");
    $world->generation = 2;
    $world->files = $gen1;
    $world->imageRow = $row;
    $pass();
    $world->imageRow = [];
};
$pullGen2([
    'archID' => 'ARM64', 'sectorsize' => '4096', 'size' => '1:2:3', 'createdTime' => '2026-03-04 05:06:07',
]);
$m = $meta();
$t->check(
    'a new source generation: the architecture (by name), sector size, size and capture time are copied (' . json_encode($m) . ')',
    $arm === (int)$m['imageArchID'] && 4096 === (int)$m['imageSectorSize'] && '1:2:3' === $m['imageSize']
    && '2026-03-04 05:06:07' === $m['imageDateTime'] && 'idle' === $link()['riState']
);
$pullGen2([
    'archID' => 'no-such-arch', 'sectorsize' => '999', 'size' => str_repeat('x', 300), 'createdTime' => 'not a date',
]);
$m = $meta();
$t->check(
    'bad values: an unknown architecture and a bad sector size are NULL, a long size and a bad date are skipped (' . json_encode($m) . ')',
    null === $m['imageArchID'] && null === $m['imageSectorSize'] && '' === $m['imageSize'] && '2020-01-01 00:00:00' === $m['imageDateTime']
    && 'idle' === $link()['riState']
);
$pullGen2(['archID' => '7']);
$m = $meta();
$t->check(
    'an older source sends an architecture id: it is skipped, and the keys it lacks leave the fields alone',
    null === $m['imageArchID'] && null === $m['imageSectorSize'] && '' === $m['imageSize'] && '2020-01-01 00:00:00' === $m['imageDateTime']
);

// ---------------------------------------------------------------------------
// #3577: a WIM image. The compression, the index and the applied size follow
// the source's new generation, and the engine never changes.
// ---------------------------------------------------------------------------
$wimRow = ['engine' => 'wim', 'wimCompress' => 'fast', 'wimIndex' => '6', 'wimAppliedBytes' => '20000000000'];
$wim = function () use ($pdo): array {
    return array_map('strval', rpfRow(
        $pdo,
        'SELECT imageEngine, imageWimCompress, imageWimIndex, imageWimAppliedBytes, imageGeneration, imageEnabled FROM images WHERE imageID = 10'
    ));
};
// The files of a WIM image: a file of $count editions, and for a capture its
// image.json.
$wimBytes = function (int $count, string $name = 'Windows'): string {
    $images = [];
    for ($i = 1; $i <= $count; $i++) {
        // Index 6 has the applied size of $wimRow, as an imported file has.
        $images[] = wimImage($i, "$name $i", 'Professional', 6 === $i ? ['bytes' => 20000000000] : []);
    }
    return wimFile($images);
};
$captureFiles = function (string $wimFile, ?int $bytes = null): array {
    return ['image.wim' => $wimFile, 'image.json' => json_encode(['format' => 1, 'wim_bytes' => $bytes ?? strlen($wimFile)])];
};
$wim2 = ['image.wim' => $wimBytes(6)];
$wim3 = $captureFiles($wimBytes(1));
$dropWim = function () use ($root) {
    @unlink($root . '/win11/image.wim');
    @unlink($root . '/win11/image.json');
};
$verified = function () use ($pdo): array {
    return rpfRow($pdo, 'SELECT ivState, ivMessage, ivGeneration FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7');
};
// The local copy at generation 1, as an earlier pull left it: index 2.
$localWim = function (string $engine = 'wim') use ($pdo, $restoreLocal, $clearStaging, $reset, $world, $wim2, $dropWim) {
    $dropWim();
    $restoreLocal();
    $clearStaging();
    $reset();
    $pdo->exec(
        "UPDATE images SET imageEngine = '$engine', imageWimCompress = 'max', imageWimIndex = 2, imageWimAppliedBytes = 7, "
        . 'imageCaptureSettings = NULL WHERE imageID = 10'
    );
    $world->generation = 2;
    $world->files = $wim2;
};
$captured = function (int $generation): array {
    $json = (new \FOG\Managers\ImageArchiveManager())->capturedSettings(10, $generation);
    $all = null === $json ? [] : (array)json_decode($json, true);
    return [$all['engine'] ?? null, $all['wimIndex'] ?? null, $all['wimAppliedBytes'] ?? null];
};
$localWim();
$world->imageRow = $wimRow;
// Image 11 is an edition of image 10, chosen from the file at generation 1
// (#3571). As after an import, the pull does not touch it, and it stops being
// current: index 2 of the new file can be another Windows edition.
$pdo->exec(
    'INSERT INTO images (imageID, imageName, imagePath, imageTypeID, imagePartitionTypeID, imageOSID, imageGeneration, '
    . "imageEngine, imageWimIndex, imageWimAppliedBytes, imageWimSourceID) VALUES (11, 'edition', 'wim-edition-00000000000000b1', "
    . "1, 1, 1, 1, 'wim', 2, 8, 10)"
);
$edition = function () use ($pdo): array {
    return rpfRow($pdo, 'SELECT * FROM images WHERE imageID = 11');
};
$editionBefore = $edition();
$t->check('WIM: an edition of the local image is current before the pull', 2 === WimImport::importedIndex(new Image(11)));
$pass();
$t->check('WIM: the pull does not write to the edition', $editionBefore === $edition());
$t->check('WIM: after the pull, the edition is not current', 0 === WimImport::importedIndex(new Image(11)));
$pdo->exec('DELETE FROM images WHERE imageID = 11');
$t->check(
    'WIM: a new generation sets the compression, the index and the applied size, and keeps the engine (' . json_encode($wim()) . ')',
    ['wim', 'fast', '6', '20000000000', '2', '1'] === array_values($wim()) && 'idle' === $link()['riState']
);
$t->check(
    'WIM: the list and the grant of a pass name the engines this server can pull',
    ['engines=partclone,wim', 'engines=partclone,wim'] === $world->queries
);
$t->check(
    'WIM: the new generation records its settings, so a restore of it gets the pulled index and size (' . json_encode($captured(2)) . ')',
    ['wim', 6, 20000000000] === $captured(2)
);
$t->check('WIM: an imported file is recorded as Verified (' . json_encode($verified()) . ')', 'verified' === $verified()['ivState']);
// The source imports again, now index 1 of a FOG capture.
$world->generation = 3;
$world->files = $wim3;
$world->imageRow = ['wimCompress' => 'none', 'wimIndex' => 1, 'wimAppliedBytes' => 0] + $wimRow;
$pass();
$t->check(
    'WIM: the next generation of the source changes the three values again (' . json_encode($wim()) . ')',
    ['wim', 'none', '1', '0', '3', '1'] === array_values($wim()) && ['wim', 1, 0] === $captured(3) && 'idle' === $link()['riState']
);
$t->check(
    'WIM: a FOG capture with its image.json is recorded as Verified (' . json_encode($verified()) . ')',
    'verified' === $verified()['ivState'] && 3 === (int)$verified()['ivGeneration']
);

// A file that was neither captured nor imported is pulled, but it is not
// Verified: the row is what a verification writes for it.
$captureRow = ['wimCompress' => 'none', 'wimIndex' => 1, 'wimAppliedBytes' => 0] + $wimRow;
foreach ([
    'no image.json' => ['image.wim' => $wimBytes(1)],
    'the image.json of another image.wim' => $captureFiles($wimBytes(1), 5)
] as $label => $files) {
    $localWim();
    $world->files = $files;
    $world->imageRow = $captureRow;
    $pass();
    $v = $verified();
    $t->check(
        "WIM, $label: pulled, and Not verified with the text of an unknown file (" . json_encode($v) . ')',
        'idle' === $link()['riState'] && 2 === (int)$v['ivGeneration']
        && ImageIntegrity::NOT_VERIFIED === $v['ivState'] && WimImport::unknownText() === $v['ivMessage']
    );
}

// The index of the grant must be in the file that is about to be live.
$noIndex = 'The pulled image.wim has no index 6. Nothing was changed.';
$unusable = 'The pulled image.wim cannot be used: ';
// An imported file: the edition must be one that FOG can deploy, with the
// applied size that the source names.
$importRow = ['wimIndex' => '1', 'wimAppliedBytes' => '1000'] + $wimRow;
$winpe = wimFile([wimImage(1, 'Setup', 'WindowsPE')]);
foreach ([
    'an edition that cannot be deployed' => [
        ['image.wim' => $winpe], $unusable . 'Index 1 has no Windows installation that FOG can deploy.', $importRow
    ],
    'another applied size' => [
        ['image.wim' => $wimBytes(1)],
        'Index 1 of the pulled image.wim has an applied size of 1000 bytes, but the source says 999. Nothing was changed.',
        ['wimAppliedBytes' => '999'] + $importRow
    ],
    'a file without the index' => [['image.wim' => $wimBytes(2)], $noIndex],
    'a file that is no WIM file' => [['image.wim' => str_repeat('x', 300)], $unusable . 'image.wim is not a WIM file.'],
    'no image.wim' => [['A.img' => 'x'], $unusable . 'the source sent no image.wim']
] as $label => $case) {
    list($files, $text) = $case;
    $localWim();
    $world->files = $files;
    $world->imageRow = $case[2] ?? $wimRow;
    $pass();
    $l = $link();
    $t->check(
        "WIM, $label: the link is failed with the text (" . $l['riMessage'] . ')',
        'failed' === $l['riState'] && $text === $l['riMessage'] && 2 === (int)$l['riPullGeneration']
    );
    $t->check(
        "WIM, $label: the local copy stays as it is, and nothing is staged (" . json_encode($wim()) . ')',
        $gen1 === rpfLive($root . '/win11') && ['wim', 'max', '2', '7', '1', '1'] === array_values($wim())
        && [] === (glob($root . '/.fog-pull/*') ?: [])
    );
    $pass();
    $t->check("WIM, $label: the next pass does not ask again", ['list'] === $kinds());
}

// A capture is not asked for either: its deploy takes index 1 and the size of
// its image.json.
$localWim();
$world->files = $captureFiles($winpe);
$world->imageRow = $captureRow;
$pass();
$t->check(
    'WIM: the edition and its size are not checked for a capture (' . $link()['riMessage'] . ')',
    'idle' === $link()['riState'] && 'verified' === $verified()['ivState']
);

// The file that is there already stays, and the new index is not in it.
$localWim();
file_put_contents($root . '/win11/image.wim', $wimBytes(2));
$world->files = ['image.wim' => $wimBytes(2)];
$world->imageRow = $wimRow;
$pass();
$t->check(
    'WIM: an unchanged live file is checked too (' . $link()['riMessage'] . ')',
    $noIndex === $link()['riMessage'] && 0 === $world->fileRequests('image.wim')
    && '2' === $wim()['imageWimIndex']
);

// A half-moved image keeps its state and its staged file, so the retries of
// the next passes do not download it again.
$localWim();
$world->files = ['image.wim' => $wimBytes(2)];
$world->imageRow = $wimRow;
$pdo->exec("UPDATE remoteImages SET riState = 'moving'");
$pdo->exec('UPDATE images SET imageEnabled = 0 WHERE imageID = 10');
$pass();
$first = $world->fileRequests('image.wim');
$pass();
$t->check(
    'WIM, moving: the refusal keeps the state and the staged file (' . $link()['riMessage'] . ')',
    'moving' === $link()['riState'] && $noIndex === $link()['riMessage'] && 1 === $first
    && 0 === $world->fileRequests('image.wim') && $gen1 === rpfLive($root . '/win11')
);
$clearStaging();
// The recovery partition option (#3578) and the Fast Startup option (#3790)
// are the choice of this server after the pick. So a pull changes them in
// neither direction.
foreach ([[0, '1'], [1, '0']] as list($here, $source)) {
    $localWim();
    $pdo->exec("UPDATE images SET imageWimRecovery = $here, imageWimFastStartupOff = $here WHERE imageID = 10");
    $world->imageRow = ['wimRecovery' => $source, 'wimFastStartupOff' => $source] + $wimRow;
    $pass();
    $after = rpfRow($pdo, 'SELECT imageWimRecovery, imageWimFastStartupOff, imageGeneration FROM images WHERE imageID = 10');
    $t->check(
        "WIM: a pull keeps the two local deploy options $here when the source sends $source (" . json_encode($after) . ')',
        [(string)$here, (string)$here, '2'] === array_map('strval', array_values($after))
    );
}
$pdo->exec('UPDATE images SET imageWimRecovery = 0, imageWimFastStartupOff = 0 WHERE imageID = 10');

// A row that cannot be used moves no file.
$unknownEngine = 'The source sent an imaging engine that this server does not know.';
$otherEngine = 'The source image uses another imaging engine than the local image. Pick the image again.';
$badWim = 'The source sent WIM settings that this server cannot use.';
$refusals = [
    'an index of 0' => ['wim', ['wimIndex' => '0'] + $wimRow, $badWim],
    'no applied size' => ['wim', array_diff_key($wimRow, ['wimAppliedBytes' => 0]), $badWim],
    'an unknown compression' => ['wim', ['wimCompress' => 'recovery'] + $wimRow, $badWim],
    'an unknown engine' => ['wim', ['engine' => 'dism'] + $wimRow, $unknownEngine],
    'a Partclone row for a local WIM image' => ['wim', ['engine' => 'partclone'], $otherEngine],
    'a row without an engine for a local WIM image' => ['wim', [], $otherEngine],
    'a WIM row for a local Partclone image' => ['partclone', $wimRow, $otherEngine],
];
foreach ($refusals as $label => list($engine, $row, $text)) {
    $localWim($engine);
    $world->imageRow = $row;
    $pdo->exec('UPDATE remoteImages SET riPullRequested = 1, riLastAttempt = NULL');
    $pass();
    $l = $link();
    $t->check(
        "WIM, $label: the link is failed at the grant's generation, with the text (" . $l['riMessage'] . ')',
        'failed' === $l['riState'] && $text === $l['riMessage'] && 2 === (int)$l['riPullGeneration']
        && 0 === (int)$l['riPullRequested'] && null !== $l['riLastAttempt'] && 1 === (int)$l['riRemoteGeneration']
    );
    $t->check(
        "WIM, $label: no manifest and no file is asked, and the local copy stays as it is",
        ['list', 'grant'] === $kinds() && $gen1 === rpfLive($root . '/win11')
        && [$engine, 'max', '2', '7', '1', '1'] === array_values($wim())
    );
}
$pass();
$t->check('WIM: a refused auto link does not ask again at the same generation', ['list'] === $kinds() && 'failed' === $link()['riState']);

// A daemon that stopped before the move leaves the link in pulling.
list($engine, $row, $text) = $refusals['an index of 0'];
$localWim($engine);
$world->imageRow = $row;
$pdo->exec("UPDATE remoteImages SET riState = 'pulling', riPullGeneration = 2");
$pass();
$l = $link();
$t->check(
    'WIM, pulling: a refused link is failed too, and no file is asked (' . json_encode([$l['riState'], $kinds()]) . ')',
    'failed' === $l['riState'] && $text === $l['riMessage'] && ['list', 'grant'] === $kinds() && $gen1 === rpfLive($root . '/win11')
);

// A half-moved image keeps its state: its folder holds files of two generations.
foreach (['an index of 0', 'an unknown engine', 'a WIM row for a local Partclone image'] as $label) {
    list($engine, $row, $text) = $refusals[$label];
    $localWim($engine);
    $world->imageRow = $row;
    $pdo->exec("UPDATE remoteImages SET riState = 'moving', riPullGeneration = 9, riPullRequested = 1");
    $pdo->exec('UPDATE images SET imageEnabled = 0 WHERE imageID = 10');
    $pass();
    $l = $link();
    $t->check(
        "WIM, moving, $label: the link stays moving, only the message is written, and no file is asked",
        'moving' === $l['riState'] && $text === $l['riMessage'] && 9 === (int)$l['riPullGeneration'] && 1 === (int)$l['riPullRequested']
        && ['list', 'grant'] === $kinds() && $gen1 === rpfLive($root . '/win11') && '0' === $wim()['imageEnabled']
    );
}

// The token ends during the pull, and the renewed grant holds another image
// row. The row of the first grant was checked, so its values are written.
$localWim();
$world->imageRow = $wimRow;
$renewed = new \ArrayObject(['done' => false]);
$world->onRequest = function ($kind) use ($world, $renewed) {
    if ('file' === $kind && !$renewed['done']) {
        $renewed['done'] = true;
        $world->token = 'ended';
        $world->imageRow = ['engine' => 'partclone', 'wimCompress' => 'none', 'wimAppliedBytes' => '5'];
    }
};
$pass();
$world->onRequest = null;
$t->check(
    'WIM: a renewed grant does not replace the checked image row (' . json_encode($wim()) . ')',
    2 === count(array_keys($kinds(), 'grant', true)) && 'idle' === $link()['riState'] && $wim2 === rpfLive($root . '/win11')
    && ['wim', 'fast', '6', '20000000000', '2', '1'] === array_values($wim()) && ['wim', 6, 20000000000] === $captured(2)
);
$t->check('WIM: the renewal names the engines too', array_fill(0, 3, 'engines=partclone,wim') === $world->queries);
$world->imageRow = [];
$localWim('partclone');
$dropWim();

// ---------------------------------------------------------------------------
// The folder of another local image inside the pulled one (#3549).
// ---------------------------------------------------------------------------
$pdo->exec(
    'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`)'
    . " VALUES (11, 'inner', 'win11/lab', 1, 1, 1)"
);
$restoreLocal();
$clearStaging();
$reset();
mkdir($root . '/win11/lab');
file_put_contents($root . '/win11/lab/i.img', 'INNER');
file_put_contents($root . '/win11/extra.img', 'x');
$world->generation = 2;
$world->files = $gen2 + ['lab/i.img' => 'FROM-THE-SOURCE', 'lab/more.img' => 'M'];
$log = $pass();
$generation = (int)$imageRow()['imageGeneration'];
$t->check(
    'an inner local image: its file stays, the source\'s files of that folder are not written, and the extra file goes: ' . $log,
    $gen2 + ['lab/i.img' => 'INNER'] === rpfLive($root . '/win11') && 'idle' === $link()['riState']
);
$t->check(
    'an inner local image: the new local manifest names the files of this image only',
    array_keys($gen2) === $pdo->query(
        "SELECT imfPath FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = $generation ORDER BY imfPath"
    )->fetchAll(\PDO::FETCH_COLUMN)
);

// ---------------------------------------------------------------------------
// Files that were put in the folder before the first pull (#3647). Image 11
// keeps its folder win11/lab inside this one.
// ---------------------------------------------------------------------------
$wipe = function (string $dir) use (&$wipe): void {
    if (is_link($dir) || !is_dir($dir)) {
        @unlink($dir);
        return;
    }
    foreach (array_diff((array)scandir($dir), ['.', '..']) as $name) {
        $wipe($dir . '/' . $name);
    }
    rmdir($dir);
};
// The state after a pick. $files are in the folder; [] is an empty folder and
// null is no folder. The next $pass() is the first pull.
$beforeFirstPull = function (?array $files) use ($pdo, $root, $world, $gen2, $wipe, $clearStaging, $reset): void {
    $wipe($root . '/win11');
    if (null !== $files) {
        mkdir($root . '/win11');
        foreach ($files as $path => $bytes) {
            file_put_contents($root . '/win11/' . $path, $bytes);
        }
    }
    $clearStaging();
    $reset();
    $pdo->exec('DELETE FROM imageManifestFiles WHERE imfImageID = 10');
    $pdo->exec('UPDATE images SET imageEnabled = 0, imageGeneration = 0 WHERE imageID = 10');
    $pdo->exec(
        "UPDATE remoteImages SET riState = 'new', riPullRequested = 1, riRemoteGeneration = NULL, "
        . "riLocalGeneration = NULL, riManifestSha256 = '', riLastSuccess = NULL"
    );
    $world->generation = 2;
    $world->files = $gen2;
    $world->fileCount = 0;
    $world->cutAfterFiles = null;
};
// What RemoteServerManagement::acceptPost() writes at generation 0
// (tests/remote-server-page-db.test.php pins it).
$accept = function () use ($pdo): void {
    $pdo->exec("UPDATE remoteImages SET riLocalGeneration = 0, riManifestSha256 = '', riState = 'idle', riPullRequested = 1, riMessage = ''");
};
$pulled = function () use ($link, $root, $gen2, $enabled): bool {
    return 'idle' === $link()['riState'] && $gen2 === rpfLive($root . '/win11') && 1 === $enabled();
};
$hand = ['A.img' => 'copied by hand', 'mine.txt' => 'an extra file'];
$beforeFirstPull($hand);
$log = $pass();
$t->check(
    'hand-copied files before the first pull: conflict, they stay, the extra file too, no file is fetched, the image stays disabled: ' . $log,
    'conflict' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'The image folder holds files')
    && $hand === rpfLive($root . '/win11') && 0 === $world->fileCount && 0 === $enabled()
);
$pass();
$t->check(
    'the next pass leaves that conflict alone and asks for no grant',
    'conflict' === $link()['riState'] && ['list'] === $kinds() && $hand === rpfLive($root . '/win11')
);
$world->transferable = false;
$pass();
$world->transferable = true;
$pass();
$t->check(
    'after a source error has replaced the reason, the next pass writes it again',
    'conflict' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'The image folder holds files')
);
$accept();
$pass();
$t->check('after Accept the first pull replaces the hand-copied files', $pulled());
$beforeFirstPull(['mine.txt' => 'an extra file']);
$pass();
$t->check('an extra file alone is a conflict and stays', 'conflict' === $link()['riState'] && ['mine.txt' => 'an extra file'] === rpfLive($root . '/win11'));
$beforeFirstPull($gen2);
$pass();
$t->check('hand-copied files that match the source are a conflict too', 'conflict' === $link()['riState'] && $gen2 === rpfLive($root . '/win11'));
// The listing deletes a symlink where the manifest names a file.
$beforeFirstPull([]);
symlink('/nowhere', $root . '/win11/A.img');
$pass();
$t->check('a symlink in the folder is a conflict and stays', 'conflict' === $link()['riState'] && is_link($root . '/win11/A.img'));
$beforeFirstPull(null);
mkdir($root . '/elsewhere');
file_put_contents($root . '/elsewhere/A.img', 'behind a link');
symlink($root . '/elsewhere', $root . '/win11');
// Out of this folder: a link with another image behind it is refused earlier.
$pdo->exec("UPDATE images SET imagePath = 'inner' WHERE imageID = 11");
$pass();
$pdo->exec("UPDATE images SET imagePath = 'win11/lab' WHERE imageID = 11");
$t->check('a symlink to a folder with files, in place of the image folder, is a conflict and stays', 'conflict' === $link()['riState'] && is_link($root . '/win11'));
$beforeFirstPull(null);
$pass();
$t->check('no folder: the first pull runs', $pulled());
$beforeFirstPull([]);
mkdir($root . '/win11/empty');
$pass();
$t->check('an empty folder, with an empty folder in it: the first pull runs', $pulled());
$beforeFirstPull([]);
mkdir($root . '/win11/lab');
file_put_contents($root . '/win11/lab/i.img', 'INNER');
$pass();
$t->check(
    'the files of another image in its own folder inside this one are no conflict, and stay',
    'idle' === $link()['riState'] && $gen2 + ['lab/i.img' => 'INNER'] === rpfLive($root . '/win11')
);
// root reads every folder, so this case needs another account.
if (0 !== posix_geteuid()) {
    $beforeFirstPull([]);
    mkdir($root . '/win11/closed');
    file_put_contents($root . '/win11/closed/a', 'a');
    chmod($root . '/win11/closed', 0);
    $pass();
    chmod($root . '/win11/closed', 0755);
    $t->check(
        'a folder that cannot be read: the pull fails and says so, and nothing changes: ' . $link()['riMessage'],
        'failed' === $link()['riState'] && false !== strpos((string)$link()['riMessage'], 'cannot be read')
        && ['closed/a' => 'a'] === rpfLive($root . '/win11')
    );
    // The closed folder sorts first; the file after it still counts.
    file_put_contents($root . '/win11/z.img', 'z');
    chmod($root . '/win11/closed', 0);
    $pdo->exec("UPDATE remoteImages SET riPullRequested = 1");
    $pass();
    $t->check('a folder that cannot be read beside a file: conflict', 'conflict' === $link()['riState'] && is_file($root . '/win11/z.img'));
    $accept();
    $pass();
    chmod($root . '/win11/closed', 0755);
    $t->check(
        'and after Accept the pull runs; the closed folder stays',
        'idle' === $link()['riState'] && $gen2 + ['closed/a' => 'a'] === rpfLive($root . '/win11')
    );
}
// The files arrive while the pull fetches.
$beforeFirstPull([]);
$world->onRequest = function ($kind) use ($root) {
    if ('file' === $kind) {
        file_put_contents($root . '/win11/mine.txt', 'late');
    }
};
$pass();
$world->onRequest = null;
$t->check(
    'files that arrive during the first pull: conflict, and nothing moves',
    'conflict' === $link()['riState'] && ['mine.txt' => 'late'] === rpfLive($root . '/win11') && 0 === $enabled()
);
// Cut while it fetches: only the temporary folder has files.
$beforeFirstPull([]);
$world->cutAfterFiles = 1;
$pass();
$world->cutAfterFiles = null;
$t->check('a first pull that the network cuts is pulling', 'pulling' === $link()['riState'] && [] === rpfLive($root . '/win11'));
$pass();
$t->check('and the next pass finishes it', $pulled());
// Killed after the first moved file: the files are the pull's own.
$beforeFirstPull([]);
$launcher = $ctx['work'] . '/launch.php';
rpfWriteLauncher($launcher);
RpfPull::$command = [PHP_BINARY, $launcher, RpfPull::$script, '-', 'kill'];
$pass();
RpfPull::$command = null;
$t->check('a first pull that stops half way is moving, with one file in place', 'moving' === $link()['riState'] && 1 === count(rpfLive($root . '/win11')));
$pass();
$t->check('and the next pass finishes it: its own files are no conflict', $pulled());

// ---------------------------------------------------------------------------
// The path of a linked image is now that of an image in Recently Deleted, or
// around it (#3781). A pull would replace the files that a restore needs.
// ---------------------------------------------------------------------------
$pdo->exec("INSERT INTO `images` (`imageID`, `imageName`, `imagePath`) VALUES (51, 'Back', 'elsewhere')");
$pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (51, 1, 1)');
$old = ['A.img' => 'old A', 'd1p1.img' => 'old d1p1'];
$text = 'An image in Recently Deleted still has its files in the folder oldpath. ';
// A repeat pull of image 10 into oldpath, where another image has its files
// in $folder. $sql changes the link before it. The files below oldpath after it.
$repeat = function (string $folder, string $sql = '') use ($root, $old, $wipe, $restoreLocal, $clearStaging, $reset, $world, $gen2, $pdo, $pass): array {
    $wipe($root . '/win11');
    $wipe($root . '/oldpath');
    mkdir($root . '/win11', 0755, true);
    mkdir("$root/$folder", 0755, true);
    foreach ($old as $name => $bytes) {
        file_put_contents("$root/$folder/$name", $bytes);
    }
    $restoreLocal();
    $clearStaging();
    $reset();
    $world->generation = 2;
    $world->files = $gen2;
    $pdo->exec("UPDATE `images` SET `imagePath` = 'oldpath' WHERE `imageID` = 10");
    '' === $sql || $pdo->exec($sql);
    $pass();
    return rpfLive($root . '/oldpath');
};
foreach (['oldpath' => $old, 'oldpath/inner' => ['inner/A.img' => 'old A', 'inner/d1p1.img' => 'old d1p1']] as $path => $want) {
    binImage($pdo, 50, 'Old', $path);
    $live = $repeat($path);
    $l = $link();
    $t->check(
        "a repeat pull into oldpath, $path in Recently Deleted: nothing moves, and the message names no image (" . $l['riMessage'] . ')',
        $want === $live && 'pulling' === $l['riState'] && 1 === $enabled() && 0 === strpos((string)$l['riMessage'], $text)
    );
    $pdo->exec('DELETE FROM `deletedObjects`');
}
// The admin restores it after the refusal: the next passes must not take it.
// Nor the first pull, when the admin accepted the source copy before that.
$back = 'Another image now has its files in the folder oldpath. ';
$pdo->exec("UPDATE `images` SET `imagePath` = '/OldPath/' WHERE `imageID` = 51");
foreach (['a repeat pull' => '', 'an accepted first pull' => 'UPDATE `remoteImages` SET `riLastSuccess` = NULL, `riLocalGeneration` = 1'] as $what => $sql) {
    $live = $repeat('oldpath', $sql);
    $t->check(
        "$what, an image that came back has the folder: nothing moves (" . $link()['riMessage'] . ')',
        $old === $live && 0 === strpos((string)$link()['riMessage'], $back)
    );
}
// Inside the folder it is left out of the pull (#3549), also when it came back
// after the last pull. When it comes back during a pull, that one stops.
$inner = ['lab/A.img' => 'old A', 'lab/d1p1.img' => 'old d1p1'];
$restored = "INSERT INTO `auditLog` (`alType`, `alSubjectID`, `alCreatedTime`) VALUES ('image.restored', 51, '%s')";
$pdo->exec("UPDATE `images` SET `imagePath` = 'oldpath/lab' WHERE `imageID` = 51");
$pdo->exec(sprintf($restored, '2026-01-02 00:00:00'));
$live = $repeat('oldpath/lab');
$t->check(
    'an inner image that came back after the last pull: the pull runs, and its files stay (' . $link()['riMessage'] . ')',
    $gen2 + $inner === $live && 'idle' === $link()['riState']
);
$pdo->exec("UPDATE `images` SET `imagePath` = 'elsewhere' WHERE `imageID` = 51");
$world->onRequest = function ($kind) use ($pdo, $restored) {
    if ('file' === $kind) {
        $pdo->exec("UPDATE `images` SET `imagePath` = 'oldpath/lab' WHERE `imageID` = 51");
        $pdo->exec(sprintf($restored, \FOG\Base\FOGBase::storageNow()));
    }
};
$live = $repeat('oldpath/lab');
$world->onRequest = null;
$t->check(
    'an inner image that comes back during the pull: nothing moves (' . $link()['riMessage'] . ')',
    $inner === $live && 0 === strpos((string)$link()['riMessage'], $back)
);
// The next pass, later than the second of the restore.
$pdo->exec("UPDATE `auditLog` SET `alCreatedTime` = '2026-01-02 00:00:00' WHERE `alType` = 'image.restored'");
$pass();
$t->check(
    '...and the next pass runs without it (' . $link()['riMessage'] . ')',
    $gen2 + $inner === rpfLive($root . '/oldpath') && 'idle' === $link()['riState']
);
$pdo->exec("UPDATE `images` SET `imagePath` = 'elsewhere' WHERE `imageID` = 51");
$live = $repeat('oldpath');
$t->check('no image needs the folder: the pull runs (' . $link()['riState'] . ')', $gen2 === $live && 'idle' === $link()['riState']);

// ---------------------------------------------------------------------------
// The storage pool of one image is not there for a while (#3128). The real
// receiverRoot() reads the placement of each image. That image waits, with
// its live and staged files, and the other images are pulled.
// ---------------------------------------------------------------------------
/**
 * The puller with the real placement check, and a node side that a test can
 * switch on.
 */
class RpfPoolPull extends RpfPull
{
    // Another disk than the master: see tests/image-pull-same-store-db.test.php.
    protected function askMaster($target, \FOG\Service\ImagePullSource $src, int $imageID, string $folder): array
    {
        return [\FOG\Util\StoreProof::UNSEEN, ''];
    }

    /** @var int[] the images the node pulls */
    public static $ids = [];
    /** @var int the image whose pool goes away at the next file request; 0 for none */
    public static $breakAt = 0;
    /** @var bool the node's master sends B.img with other bytes than its manifest says */
    public static $corrupt = false;
    /** @var string|null another root that every image is on now */
    public static $placed = null;
    /** @var bool the read of the other images fails */
    public static $nestedFails = false;
    /** @var string[] each receiverRoot() call: "node:image" */
    private static $_asked = [];
    /** @var string[] the lines of the last pass */
    private static $_lines = [];

    /** The receiverRoot() calls since the last call of this. */
    public static function takeAsked(): string
    {
        $asked = implode(' ', self::$_asked);
        self::$_asked = [];
        return $asked;
    }
    public static function logLine(string $line): void
    {
        self::$_lines[] = $line;
    }
    public static function newLog(): void
    {
        self::$_lines = [];
    }
    public static function logged(string $line): bool
    {
        return in_array($line, self::$_lines, true);
    }
    public static function loggedLike(string $regex): bool
    {
        return [] !== preg_grep($regex, self::$_lines);
    }
    public function receiverRoot($node, int $imageID): string
    {
        self::$_asked[] = $node->id . ':' . $imageID;
        return self::$placed ?? ImagePull::receiverRoot($node, $imageID);
    }
    protected function copySpaceRefusal($node, int $imageID): ?array
    {
        return ImagePull::copySpaceRefusal($node, $imageID);
    }
    protected function nestedFolders(int $imageID, string $path): array
    {
        if (self::$nestedFails) {
            throw new \PDOException('SQLSTATE[HY000] raw text');
        }
        return parent::nestedFolders($imageID, $path);
    }
    public function sources(object $node, int $imageID, string $path): array
    {
        return $this->chunkSources($node, $imageID, $path);
    }
    protected function imageIDs(int $groupID): array
    {
        return self::$ids;
    }
    protected function eligible(int $nodeID, int $imageID): bool
    {
        return true;
    }
    protected function secret(): string
    {
        return '';
    }
    protected function masterRow(int $groupID): ?array
    {
        return ['ngmID' => 7, 'ngmHostname' => '127.0.0.1', 'ngmWebroot' => 'fog', 'ngmTlsPin' => str_repeat('P', 43) . '='];
    }
}
$poolPuller = static function (): RpfPoolPull {
    RpfPoolPull::newLog();
    return new RpfPoolPull(
        ['uid' => 4242, 'gid' => 4343, 'name' => 'a', 'dir' => '/'],
        '/usr/bin/setpriv',
        [],
        RpfPull::$script,
        [RpfPoolPull::class, 'logLine']
    );
};
$replica = $ctx['work'] . '/replica';
$gonePool = $ctx['work'] . '/gone-pool';
// The link has no path in its message (#4423), the log has it.
$waits = 'Waiting: The storage path of the image is unavailable.';
$waitsLog = "Waiting: Storage path $gonePool is unavailable";
mkdir($replica);
$addNode = $pdo->prepare(
    'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmRootPath`, `ngmFTPPath`, `ngmHostname`, `ngmIsExternal`, `ngmUser`) '
    . "VALUES (?, ?, 1, ?, ?, ?, 0, 'test')"
);
$addPool = $pdo->prepare('INSERT INTO `storageNodePaths` (`snpID`, `snpNodeID`, `snpPath`, `snpFtpPath`, `snpFilesystemUUID`) VALUES (?, ?, ?, ?, ?)');
foreach ([7 => $root, 8 => $replica] as $id => $dir) {
    $addNode->execute([$id, 'pool-node' . $id, $dir, $dir, '127.0.0.' . $id]);
    // The pool is enabled, but its folder is not there: nothing is mounted.
    $addPool->execute([$id, $id, $gonePool, $gonePool, 'abcd-1234']);
}
$wipe($root . '/win11');
$wipe($root . '/oldpath');
mkdir($root . '/win11');
$restoreLocal();
$clearStaging();
$pdo->exec("UPDATE images SET imagePath = 'win11', imageName = 'first' WHERE imageID = 10");
rpfLocalImage($pdo, $root, 12, 'second', $gen1, 1, 1);
$reset();
// Link 1 is the image on the missing pool, so the pass meets it first.
$pdo->exec('UPDATE remoteImages SET riRemoteImageID = 42 WHERE riID = 1');
$pdo->prepare(
    'INSERT INTO `remoteImages` (`riID`, `riRemoteServerID`, `riRemoteImageID`, `riLocalImageID`, `riAuto`, `riWasEnabled`, `riState`, '
    . '`riRemoteGeneration`, `riLocalGeneration`, `riManifestSha256`, `riLastSuccess`) '
    . "VALUES (2, 1, 41, 12, 1, 1, 'idle', 1, 1, ?, '2026-01-01 00:00:00')"
)->execute([rpfLocalManifestSha(12, 1)]);
$world->generation = 2;
$world->files = $gen2;
$world->listMore = [['id' => 42, 'name' => 'first', 'generation' => 2, 'size' => 90, 'transferable' => true]];
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (10, 7, 7)');
$stage = static function (string $dir, string $id): string {
    // The child refuses a temporary folder with another mode.
    @mkdir("$dir/.fog-pull/$id", 0700, true);
    $file = "$dir/.fog-pull/$id/" . hash('sha256', 'A.img') . '.ok';
    file_put_contents($file, 'staged');
    return $file;
};
$other = static function () use ($pdo): array {
    return rpfRow($pdo, 'SELECT * FROM remoteImages WHERE riID = 2');
};
$verified = static function (int $imageID, int $nodeID) use ($pdo): string {
    $row = rpfRow($pdo, "SELECT ivState, ivGeneration FROM imageVerifications WHERE ivImageID = $imageID AND ivNodeID = $nodeID");
    return ($row['ivState'] ?? '') . ' ' . ($row['ivGeneration'] ?? '');
};
$kept = $stage($root, '10');
$nobody = $stage($root, '99');
$poolPuller()->run([]);
$t->check(
    'remote, a pool that is not there: the link still pulls and shows why (' . $link()['riState'] . ': ' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && $waits === $link()['riMessage'] && $gen1 === rpfLive($root . '/win11')
);
$t->check(
    'remote, a pool that is not there: the next image is pulled',
    'idle' === $other()['riState'] && $gen2 === rpfLive($root . '/second')
);
$t->check(
    'remote, a pool that is not there: the sweep keeps its staged files and removes those of an image nobody pulls',
    is_file($kept) && !file_exists($nobody)
);
// The query of the pulling links fails: no sweep at all.
$nobody = $stage($root, '99');
$pdo->exec('RENAME TABLE `remoteImages` TO `remoteImagesGone`');
$poolPuller()->run([]);
$pdo->exec('RENAME TABLE `remoteImagesGone` TO `remoteImages`');
$t->check(
    'the query of the pulling links fails: the cleanup is skipped',
    is_file($nobody) && is_file($kept)
    && RpfPoolPull::logged(' * The staged pulls could not be checked. The cleanup was skipped.')
);
// An engine change is a wait too.
$pdo->exec('DELETE FROM `imageOnNode`');
$pdo->exec('UPDATE images SET imageDataState = 2 WHERE imageID = 10');
$poolPuller()->run([]);
$t->check(
    'remote, FOG changes the engine: the link still pulls and shows why, and the staged files stay (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'Waiting: This image cannot be used now.')
    && is_file($kept)
);
$pdo->exec('UPDATE images SET imageDataState = 0 WHERE imageID = 10');
$world->remoteID = 42;
$world->listMore = [];
$poolPuller()->run([]);
$t->check(
    'remote, the pool is back: the next pass finishes the pull with no Pull now (' . $link()['riState'] . ' ' . $link()['riMessage'] . ')',
    'idle' === $link()['riState'] && $gen2 === rpfLive($root . '/win11')
);
// The child fails during the download, because B.img is not what the manifest
// says. $during runs at the first file request.
$gen3 = ['A.img' => str_repeat('a3', 40), 'B.img' => str_repeat('b3', 50)];
$badDownload = static function (callable $during) use ($pdo, $world, $gen3, $poolPuller): void {
    $pdo->exec('UPDATE remoteImages SET riPullRequested = 1 WHERE riID = 1');
    $world->generation = 3;
    $world->files = $gen3;
    $world->onRequest = static function ($kind) use ($world, $during): void {
        if ('file' === $kind) {
            $world->onRequest = null;
            $world->files['B.img'] = str_repeat('xx', 50);
            $during();
        }
    };
    $poolPuller()->run([]);
    $world->onRequest = null;
    $world->files = $gen3;
};
$badDownload(static function () use ($pdo): void {
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (10, 7, 7)');
});
$t->check(
    'remote, the pool goes away while the child works: the link still pulls and shows why (' . $link()['riState'] . ': ' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && $waits === $link()['riMessage'] && $gen2 === rpfLive($root . '/win11')
);
$pdo->exec('DELETE FROM `imageOnNode`');
foreach ([
    'the pool is there' => static function (): void {
    },
    'the image is on another pool now' => static function () use ($ctx): void {
        RpfPoolPull::$placed = $ctx['work'] . '/another';
    }
] as $label => $during) {
    $badDownload($during);
    RpfPoolPull::$placed = null;
    $t->check(
        "remote, the child fails and $label: the pull failed (" . $link()['riState'] . ': ' . $link()['riMessage'] . ')',
        'failed' === $link()['riState'] && 0 !== strpos((string)$link()['riMessage'], 'Waiting')
    );
}
// A database error: the link shows a fixed sentence, the log has the detail.
$fixed = 'the database could not be read';
$pullNow = static function () use ($pdo, $poolPuller): void {
    $pdo->exec('UPDATE remoteImages SET riPullRequested = 1 WHERE riID = 1');
    $poolPuller()->run([]);
};
$pdo->exec('RENAME TABLE `storageNodePaths` TO `storageNodePathsGone`');
$pullNow();
$pdo->exec('RENAME TABLE `storageNodePathsGone` TO `storageNodePaths`');
$t->check(
    'remote, the placement query fails: no database text in the message (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && "Waiting: $fixed" === $link()['riMessage'] && RpfPoolPull::loggedLike('/SQLSTATE.*storageNodePaths/')
);
RpfPoolPull::$nestedFails = true;
$pullNow();
RpfPoolPull::$nestedFails = false;
$t->check(
    'remote, the read of the other images fails: the link shows why, with no database text (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState']
    && "Waiting: could not check whether the folder of another image is inside its folder" === $link()['riMessage']
    && RpfPoolPull::loggedLike('/raw text/')
);
RpfSource::$taskHook = static function () {
    throw new \PDOException('SQLSTATE[HY000] raw text');
};
$pullNow();
RpfSource::$taskHook = null;
$t->check(
    'remote, a query fails at the move: no database text in the message (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && "Stopped: $fixed" === $link()['riMessage'] && RpfPoolPull::loggedLike('/raw text/')
);
RpfSource::$taskHook = static function () use ($pdo): void {
    RpfSource::$taskHook = null;
    $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (10, 7, 7)');
};
$pullNow();
RpfSource::$taskHook = null;
$pdo->exec('DELETE FROM `imageOnNode`');
$t->check(
    'remote, the pool goes away during the move: no path in the message, and the log has it (' . $link()['riState'] . ': ' . $link()['riMessage'] . ')',
    'moving' === $link()['riState'] && 'Stopped: The storage path of the image is unavailable.' === $link()['riMessage']
    && RpfPoolPull::loggedLike('/stopped: Storage path ' . preg_quote($gonePool, '/') . ' is unavailable/')
);

// Equal relative paths are only a live ownership conflict on the same pool.
$selectedPool = $ctx['work'] . '/selected-pool';
mkdir($selectedPool . '/win11', 0755, true);
$addPool->execute([70, 7, $selectedPool, '/selected-alias', 'abcd-1234']);
$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (10, 7, 70)');
$pdo->exec("UPDATE images SET imagePath = 'win11' WHERE imageID = 51");
// Keep the local mount check deterministic on CI filesystems without a UUID.
RpfPoolPull::$placed = $selectedPool;
$world->generation = 2;
$world->files = $gen2;
$world->remoteID = 42;
$world->listMore = [];
$resetPoolCase = static function () use ($reset, $restoreLocal, $selectedPool, $gen1, $root): void {
    $restoreLocal();
    $reset();
    foreach ($gen1 as $name => $bytes) {
        file_put_contents("$selectedPool/win11/$name", $bytes);
    }
    file_put_contents($root . '/win11/A.img', 'legacy owner');
};
$resetPoolCase();
$pullNow();
$t->check(
    'remote, an image with the same path on the legacy root does not block the selected pool (' . $link()['riMessage'] . ')',
    'idle' === $link()['riState'] && $gen2 === rpfLive($selectedPool . '/win11')
        && 'legacy owner' === file_get_contents($root . '/win11/A.img')
);

$pdo->exec('INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID) VALUES (51, 7, 70)');
$resetPoolCase();
$pullNow();
$t->check(
    'remote, an image assigned to the same pool and path prevents publication (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'Another image now has its files')
        && $gen1 === rpfLive($selectedPool . '/win11')
);
// One folder can have two names: the path of one pool, the FTP alias of another.
$addPool->execute([71, 7, $ctx['work'] . '/other-name', '/selected-alias', 'abcd-1234']);
$pdo->exec('UPDATE imageOnNode SET ionPathID = 71 WHERE ionImageID = 51');
$resetPoolCase();
$pullNow();
$t->check(
    'remote, an image on the same folder under its other name prevents publication (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'Another image now has its files')
        && $gen1 === rpfLive($selectedPool . '/win11')
);
$pdo->exec("UPDATE images SET imagePath = 'elsewhere' WHERE imageID = 51");
// A deleted image has no pool assignment left. Its group has this pool too.
$addNode->execute([9, 'pool-node9', $ctx['work'] . '/node9', $ctx['work'] . '/node9', '127.0.0.1']);
$pdo->exec('UPDATE nfsGroupMembers SET ngmGroupID = 2 WHERE ngmID = 9');
$addPool->execute([72, 9, $selectedPool, '/selected-alias', 'abcd-1234']);
binImage($pdo, 50, 'Old', 'win11', 2);
$resetPoolCase();
$pullNow();
$t->check(
    'remote, an image of another group in Recently Deleted on the same pool prevents publication (' . $link()['riMessage'] . ')',
    'pulling' === $link()['riState'] && 0 === strpos((string)$link()['riMessage'], 'An image in Recently Deleted still has its files')
        && $gen1 === rpfLive($selectedPool . '/win11')
);
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = 72');
$resetPoolCase();
$pullNow();
$t->check(
    'remote, that group without this pool does not block it (' . $link()['riMessage'] . ')',
    'idle' === $link()['riState'] && $gen2 === rpfLive($selectedPool . '/win11')
);
$pdo->exec('DELETE FROM `deletedObjects`');
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 9');
// The owners that the pull must find, by the read that it uses.
$owners = static function () use ($selectedPool, $root): array {
    $target = (object)['id' => 7, 'ip' => '127.0.0.1', 'storagegroupID' => 1, 'ftppath' => $root];
    return array_column(StoragePaths::imagesAtRoot($target, $selectedPool, 'win11', 10), 'id');
};
$pdo->exec("UPDATE images SET imagePath = 'win11' WHERE imageID = 51");
$place = static function (int $nodeID, int $pathID, int $moving = 0) use ($pdo): void {
    $pdo->exec('DELETE FROM imageOnNode WHERE ionImageID = 51');
    $pdo->exec("INSERT INTO imageOnNode (ionImageID, ionNodeID, ionPathID, ionMoving) VALUES (51, $nodeID, $pathID, $moving)");
};
$addPool->execute([73, 7, $ctx['work'] . '/third-pool', '/third-alias', 'abcd-1234']);
$place(7, 73);
$t->check('an image on another pool is no owner', [] === $owners());
$place(7, 73, 1);
$t->check('an image that moves is an owner on every pool', [51] === $owners());
$place(7, 70);
$pdo->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 2 WHERE igaImageID = 51');
$t->check('an image placed on the node, but not in its group, is an owner', [51] === $owners());
$pdo->exec('UPDATE imageGroupAssoc SET igaStorageGroupID = 1 WHERE igaImageID = 51');
// One machine with a record by address and one by name.
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.1' WHERE ngmID = 7");
$addNode->execute([9, 'pool-node9', $ctx['work'] . '/node9', $ctx['work'] . '/node9', 'localhost']);
$addPool->execute([72, 9, $selectedPool, '/selected-alias', 'abcd-1234']);
$place(9, 72);
$t->check('an image on the same pool through the other name of the machine is an owner', [51] === $owners());
// One with another address of this server.
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.9' WHERE ngmID = 9");
$t->check('and so through another address of the machine', [51] === $owners());
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '10.9.9.9' WHERE ngmID = 9");
$t->check('and not on another machine', [] === $owners());
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = 'localhost' WHERE ngmID = 9");
// A node of another group, with this folder as its own path and no pool row.
$pdo->exec('DELETE FROM imageOnNode WHERE ionImageID = 51');
$pdo->exec('DELETE FROM storageNodePaths WHERE snpNodeID = 9');
$pdo->prepare('UPDATE nfsGroupMembers SET ngmGroupID = 2, ngmRootPath = ?, ngmFTPPath = ? WHERE ngmID = 9')->execute([$selectedPool, '/']);
$target = (object)['id' => 7, 'ip' => '127.0.0.1', 'storagegroupID' => 1, 'ftppath' => $root];
$t->check(
    'a deleted image: the group of a node with this path and no pool row counts',
    in_array(2, array_column(StoragePaths::deletedPlaces($target, $selectedPool, 10), 0), true)
);
$pdo->exec('DELETE FROM nfsGroupMembers WHERE ngmID = 9');
$pdo->exec("UPDATE nfsGroupMembers SET ngmHostname = '127.0.0.7' WHERE ngmID = 7");
$pdo->exec('DELETE FROM storageNodePaths WHERE snpID = 73');
$pdo->exec("DELETE FROM imageOnNode WHERE ionImageID IN (10, 51)");
$pdo->exec("UPDATE images SET imagePath = 'elsewhere' WHERE imageID = 51");
RpfPoolPull::$placed = null;

// The node pull: a replica on node 8.
$pdo->exec('UPDATE remoteServers SET rsEnabled = 0');
RpfPoolPull::$ids = [10, 12];
ImagePull::$fetcher = static function (string $url, array $options, callable $onBody) use ($pdo, $gen2): array {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
    $body = '';
    if ('manifest' === $q['op']) {
        $files = [];
        foreach ($gen2 as $path => $bytes) {
            $files[] = ['path' => $path, 'size' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        }
        $body = (string)json_encode(['generation' => 2, 'files' => $files]);
    } elseif ('file' === $q['op']) {
        if (RpfPoolPull::$breakAt > 0) {
            // While image 10 downloads, the pool of this image goes away.
            $pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (' . RpfPoolPull::$breakAt . ', 8, 8)');
            RpfPoolPull::$breakAt = 0;
        }
        $body = RpfPoolPull::$corrupt && 'B.img' === $q['path'] ? str_repeat('xx', 50) : $gen2[$q['path']];
    }
    $status = '' === $body ? 404 : 200;
    $onBody($body, $status);
    return ['status' => $status, 'error' => '', 'errno' => 0, 'headers' => []];
};
$pullNode = (object)['id' => 8, 'name' => 'replica', 'ip' => '127.0.0.8', 'ftppath' => $replica, 'storagegroupID' => 1];
$t->check(
    'a remote pull asks for its folder in its own source, under its locks, and not in the puller too (#3834)',
    0 === RpfPull::$folderAsked
);
$nodeScene = static function () use ($pdo, $replica, $wipe, $gen1): void {
    $pdo->exec('DELETE FROM `imageOnNode`');
    $pdo->exec('DELETE FROM `imageVerifications` WHERE `ivNodeID` = 8');
    foreach (['.fog-pull', 'win11', 'second'] as $dir) {
        $wipe("$replica/$dir");
    }
    foreach ([10 => 'win11', 12 => 'second'] as $id => $dir) {
        mkdir("$replica/$dir");
        foreach ($gen1 as $path => $bytes) {
            file_put_contents("$replica/$dir/$path", $bytes);
        }
        (new \FOG\Managers\ImageVerificationManager())->record($id, 8, ['generation' => 1, 'state' => 'verified']);
    }
};
$runNode = static function () use ($poolPuller, $pullNode): string {
    try {
        $poolPuller()->run([$pullNode]);
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    }
    return '';
};
$nodeScene();
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (10, 8, 8)');
$kept = $stage($replica, '10.8');
$nobody = $stage($replica, '99.8');
$ended = $runNode();
$t->check(
    'node, a pool that is not there: the Verified copy stays Verified, and the log says why (' . $verified(10, 8) . ')',
    '' === $ended && 'verified 1' === $verified(10, 8) && $gen1 === rpfLive($replica . '/win11')
    && RpfPoolPull::logged(" * Image first: $waitsLog")
);
$t->check(
    'node, a pool that is not there: the next image is pulled (' . $verified(12, 8) . ')',
    'verified 2' === $verified(12, 8) && $gen2 === rpfLive($replica . '/second')
);
$t->check(
    'node, a pool that is not there: the sweep keeps its staged files and removes those of an image nobody pulls',
    is_file($kept) && !file_exists($nobody)
);
// The pool goes away while its image downloads.
$nodeScene();
RpfPoolPull::$breakAt = 10;
$ended = $runNode();
$t->check(
    'node, the pool goes away before the move: the pass goes on, and the live and staged files stay (' . $ended . ')',
    '' === $ended && 'verified 1' === $verified(10, 8) && $gen1 === rpfLive($replica . '/win11')
    && 2 === count(glob($replica . '/.fog-pull/10.8/*.ok') ?: [])
);
$t->check('node, the pool goes away before the move: the next image is pulled', 'verified 2' === $verified(12, 8));
// The same, and the child fails on the files.
$nodeScene();
RpfPoolPull::$breakAt = 10;
RpfPoolPull::$corrupt = true;
$ended = $runNode();
RpfPoolPull::$corrupt = false;
$t->check(
    'node, the pool goes away while the child works: the Verified copy stays Verified (' . $verified(10, 8) . '); a failure with the pool there is a failure ('
    . $verified(12, 8) . ')',
    '' === $ended && 'verified 1' === $verified(10, 8) && 'failed 2' === $verified(12, 8)
);
// Image 10 looked up the pool of image 12 for its chunks. The pull of image
// 12 must not use that answer.
$nodeScene();
RpfPoolPull::$breakAt = 12;
$ended = $runNode();
$t->check(
    'node, the pool of the next image goes away: its pull does not use the answer kept for the chunk list',
    '' === $ended && 'verified 2' === $verified(10, 8) && 'verified 1' === $verified(12, 8)
    && $gen1 === rpfLive($replica . '/second')
);
// The chunk list asks for each other image once in a pass.
$nodeScene();
$pdo->exec("UPDATE images SET imageName = 'second' WHERE imageID = 12");
rpfLocalImage($pdo, $root, 14, 'third', $gen1, 1, 1);
$pdo->exec('INSERT INTO `imageOnNode` (`ionImageID`, `ionNodeID`, `ionPathID`) VALUES (14, 8, 8)');
RpfPoolPull::$ids = [10, 12, 14];
$counted = $poolPuller();
RpfPoolPull::takeAsked();
$lists = [];
foreach ([10 => 'win11', 12 => 'second', 14 => 'third'] as $id => $path) {
    $lists[] = array_column($counted->sources($pullNode, $id, $path), 'folder');
}
$asked = RpfPoolPull::takeAsked();
$t->check(
    'the chunk lists of three images look up each image once, an unavailable one too: ' . $asked,
    '8:12 8:14 8:10' === $asked
    && [['win11', 'second'], ['second', 'win11'], ['third', 'win11', 'second']] === $lists
);
$counted->run([]);
RpfPoolPull::takeAsked();
$counted->sources($pullNode, 10, 'win11');
$t->check('a new pass looks them up again', '8:12 8:14' === RpfPoolPull::takeAsked());

// ---------------------------------------------------------------------------
// "Pull all images that this server offers" (#3089). The user of the option is
// user 5, with the permissions of role 5, read from the database as in the
// service. The source offers win11 (41), Ubuntu (42) and Debian (43).
// ---------------------------------------------------------------------------
$pdo->exec('INSERT IGNORE INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, \'g1\')');
$pdo->exec("INSERT INTO `roles` (`rID`, `rName`) VALUES (5, 'Image operator'), (6, 'Viewer')");
$pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (6, 'remoteserver.view')");
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (5, 5), (6, 6)');
$hiding = '';
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('OBJECT_SCOPE_CHECK', static function ($arguments) use (&$hiding) {
    /** @var string $hiding */
    if ($hiding === $arguments['node'] . ':' . $arguments['id']) {
        $arguments['allowed'] = false;
    }
});
$allow = static function (string ...$names) use ($pdo): void {
    $pdo->exec('DELETE FROM `rolePermissions` WHERE `rpRoleID` = 5');
    foreach ($names as $name) {
        $pdo->exec("INSERT INTO `rolePermissions` (`rpRoleID`, `rpName`) VALUES (5, '$name')");
    }
};
$offer = static function (int $id, string $name, array $more = []): array {
    return $more + ['id' => $id, 'name' => $name, 'generation' => 2, 'size' => 1, 'transferable' => true];
};
$service = FogTestHarness::getStatic('FOGBase', 'FOGUser');
/** A clean server with the option on, and the source with its three images. */
$offers = static function () use ($pdo, $world, $wipe, $root, $gen2, $allow, $offer, $service, &$hiding): void {
    foreach (['images', 'imageGroupAssoc', 'remoteImages', 'remoteImageOffers', 'imageManifestFiles', 'imageVerifications',
        'imageOnNode', 'storageNodePaths', 'nfsGroupMembers', 'deletedObjects', 'auditLog'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    foreach (['win11', 'Ubuntu', 'Debian', '.fog-pull'] as $dir) {
        $wipe("$root/$dir");
    }
    $pdo->exec("REPLACE INTO `users` (`uId`, `uName`, `uPass`) VALUES (5, 'puller', 'x'), (6, 'other', 'x')");
    $allow('remoteserver.edit', 'image.create');
    $pdo->exec(
        "UPDATE `remoteServers` SET `rsEnabled` = 1, `rsURL` = 'https://src.example.test/fog', `rsPin` = '" . str_repeat('B', 43) . "=', "
        . "`rsTokenCipher` = 'cipher', `rsStorageGroupID` = 1, `rsPullAll` = 1, `rsPullAllUser` = 5, `rsLastError` = '', `rsPullAllError` = '' WHERE `rsID` = 1"
    );
    $hiding = '';
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $service);
    $world->onRequest = null;
    $world->listStatus = 200;
    $world->grantStatus = 201;
    $world->listErrno = 0;
    $world->listed = $world->transferable = true;
    $world->generation = 2;
    $world->files = $gen2;
    $world->name = 'win11';
    $world->remoteID = 41;
    $world->listFields = [];
    $world->listMore = [$offer(42, 'Ubuntu'), $offer(43, 'Debian')];
    $world->imageRow = [
        'name' => 'win11', 'description' => 'from the source', 'osID' => 'Linux', 'imageTypeID' => 'Single Disk',
        'imagePartitionTypeID' => 'Everything', 'format' => '0', 'compress' => '6', 'isEnabled' => '1', 'engine' => 'partclone',
    ];
    RpfPull::$timeChecks = null;
    ImagePull::$fetcher = [$world, 'handle'];
};
$names = static function () use ($pdo): array {
    return $pdo->query('SELECT `imageName` FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_COLUMN);
};
$linkedIDs = static function () use ($pdo): array {
    return array_map('intval', $pdo->query('SELECT `riRemoteImageID` FROM `remoteImages` ORDER BY `riRemoteImageID`')->fetchAll(\PDO::FETCH_COLUMN));
};
$handled = static function () use ($pdo): array {
    return $pdo->query('SELECT `rioRemoteImageID`, `rioReason` FROM `remoteImageOffers` ORDER BY `rioRemoteImageID`')->fetchAll(\PDO::FETCH_KEY_PAIR);
};
$grantsAsked = static function () use ($world): array {
    return array_map('intval', array_column(array_filter($world->log, static function (array $e): bool {
        return 'grant' === $e[1];
    }), 2));
};
$refusal = static function () use ($server): string {
    return (string)$server()['rsPullAllError'];
};
/** Runs $do once, while the source answers the grant request number $at. */
$duringGrant = static function (callable $do, int $at = 1) use ($world): void {
    $world->onRequest = static function (string $kind) use ($do, $world, &$at): void {
        if ('grant' === $kind && 0 === --$at) {
            $world->onRequest = null;
            $do();
        }
    };
};
$all = ['win11', 'Ubuntu', 'Debian'];

$offers();
$pdo->exec('UPDATE remoteServers SET rsPullAll = 0, rsPullAllUser = 0');
$pass();
$t->check('pull all, off: the pass adds nothing and asks for no grant', [] === $names() && [] === $handled() && ['list'] === $kinds());

$offers();
$pass();
$t->check('pull all, on: one pass adds each image: ' . json_encode($names()), $all === $names() && [41, 42, 43] === $linkedIDs());
$t->check('each image that was added has a row with an empty reason', [41 => '', 42 => '', 43 => ''] === $handled());
$added = rpfRow(
    $pdo,
    'SELECT imageEnabled, imageAllowRemotePull, imagePath, imageDesc, imageOSID, imageTypeID, imagePartitionTypeID, '
    . 'riAuto, riWasEnabled, igaStorageGroupID, igaPrimary FROM images '
    . "JOIN remoteImages ON riLocalImageID = imageID JOIN imageGroupAssoc ON igaImageID = imageID WHERE imageName = 'Ubuntu'"
);
$t->check(
    'an added image has the values of a pick, with Auto on, and waits disabled for its first pull: ' . json_encode($added),
    [
        'imageEnabled' => 0, 'imageAllowRemotePull' => 0, 'imagePath' => 'Ubuntu', 'imageDesc' => 'from the source',
        'imageOSID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1, 'riAuto' => 1, 'riWasEnabled' => 1,
        'igaStorageGroupID' => 1, 'igaPrimary' => 1
    ] == $added
);
$win11 = rpfRow($pdo, "SELECT imageEnabled, riState FROM images JOIN remoteImages ON riLocalImageID = imageID WHERE imageName = 'win11'");
$t->check('the pull of an added image runs in the same pass and enables it: ' . json_encode($win11), ['imageEnabled' => 1, 'riState' => 'idle'] == $win11);
$audits = $pdo->query("SELECT * FROM auditLog WHERE alType = 'remote.image.pick' ORDER BY alID")->fetchAll(\PDO::FETCH_ASSOC);
$t->check(
    'each added image has one audit row with the user, the server and the image: ' . json_encode($audits[1] ?? null),
    3 === count($audits) && 'puller' === $audits[1]['alCreatedBy'] && 1 === (int)$audits[1]['alSubjectID']
    && 'remoteserver' === $audits[1]['alSubjectType'] && 'src' === $audits[1]['alSubjectLabel'] && false !== strpos($audits[1]['alText'], 'Ubuntu')
);
$t->check('the pass gives the old user back', $service === FogTestHarness::getStatic('FOGBase', 'FOGUser'));
$pass();
$t->check('a second pass adds nothing', $all === $names() && [41, 42, 43] === $linkedIDs());
$world->listMore[] = $offer(44, 'Fedora');
$pass();
$t->check('an image that the source adds later is added by the next pass', array_merge($all, ['Fedora']) === $names());

// Unlinked, and deleted here.
$pdo->exec('DELETE FROM remoteImages WHERE riRemoteImageID = 42');
$pdo->exec("DELETE FROM images WHERE imageName = 'Debian'");
$pdo->exec('DELETE FROM remoteImages WHERE riRemoteImageID = 43');
$world->listMore[] = $offer(45, 'Arch');
$pass();
$t->check(
    'an unlinked image and a deleted image are not added again, and a new image beside them is: ' . json_encode($names()),
    [41, 44, 45] === $linkedIDs() && !in_array('Debian', $names(), true) && !in_array('Ubuntu (2)', $names(), true)
);
$t->check('and no grant is asked for them: ' . json_encode($grantsAsked()), [] === array_intersect([42, 43], $grantsAsked()) && in_array(45, $grantsAsked(), true));

// A name that is taken.
$offers();
$pdo->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES (900, 'Ubuntu', 'mine')");
$pass();
$t->check(
    'a taken name adds no image and no "(2)" copy, and does not stop the next image: ' . json_encode($names()),
    ['Ubuntu', 'win11', 'Debian'] === $names() && [41, 43] === $linkedIDs()
);
$t->check('and its reason is stored: ' . json_encode($handled()), [41 => '', 42 => 'An image named Ubuntu exists already.', 43 => ''] === $handled());
$t->check('and no grant is asked for it', !in_array(42, $grantsAsked(), true));
$pdo->exec("UPDATE images SET imageName = 'mine' WHERE imageID = 900");
$pass();
$t->check('when the name is free, the next pass adds the image and empties the reason', [41, 42, 43] === $linkedIDs() && '' === $handled()[42]);

// Other reasons.
$offers();
$world->listMore = [$offer(42, str_repeat('n', 41)), $offer(43, 'Debian')];
$pass();
$t->check('a name of 41 characters is not added', [41, 43] === $linkedIDs() && 'The image name must be 1 to 40 characters.' === $handled()[42]);
$offers();
$world->imageRow['osID'] = str_repeat('Plan 9 ', 60);
$pass();
$t->check(
    'an operating system that is not here: the reason is cut to 255 characters',
    [] === $names() && 3 === count($handled()) && 255 === mb_strlen($handled()[41]) && 0 === strpos($handled()[41], 'This server has no operating system named Plan 9')
);
foreach ([403, 409, 500] as $refused) {
    $offers();
    $world->grantStatus = $refused;
    $pass();
    $t->check("a grant that answers $refused adds nothing and stores a reason: " . json_encode($handled()), [] === $names()
        && 3 === count(array_filter($handled(), static function (string $reason) use ($refused): bool {
            return false !== strpos($reason, "HTTP $refused") && false !== strpos($reason, 'FOG tries again in the next pass.');
        })));
}
$offers();
$world->grantStatus = 0;
$pass();
$t->check('a source that stops answering: the reason has the error of the connection and the next step: ' . json_encode($handled()[41]), [] === $names()
    && false !== strpos($handled()[41], 'Failure writing') && false !== strpos($handled()[41], 'FOG tries again in the next pass.'));
$offers();
$world->grantStatus = 401;
$pass();
$t->check('a grant that answers 401 ends the loop: ' . json_encode($handled()), [] === $handled() && [41] === $grantsAsked() && 'http_401' === $server()['rsLastError']);
$offers();
$world->imageRow = [];
$pass();
$t->check('a grant with no image definition adds nothing', [] === $names() && 'The source sent a grant that cannot be used.' === $handled()[41]);

// Values that the database cannot store, in the strict mode of a new server.
$strict = static function () use ($pdo, $pass): string {
    $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
    try {
        return $pass();
    } finally {
        $pdo->exec("SET SESSION sql_mode = ''");
    }
};
$emoji = "\u{1F4BB}";
$offers();
$world->listMore = [$offer(0, 'zero'), $offer(-1, 'minus'), $offer(2147483648, 'high'), $offer(2147483647, 'last')];
$strict();
$t->check('a source ID outside 1 to 2147483647 is skipped, and no grant is asked for it: ' . json_encode($handled()),
    ['win11', 'last'] === $names() && [41 => '', 2147483647 => ''] === $handled() && [] === array_diff($grantsAsked(), [41, 2147483647]));
$offers();
$world->listMore = [$offer(42, "Ubuntu $emoji"), $offer(43, 'Debian')];
$strict();
$t->check('a name with an emoji is not added, and the reason says so before a grant is asked: ' . json_encode($handled()),
    ['win11', 'Debian'] === $names() && false !== strpos((string)$handled()[42], 'Use another name') && !in_array(42, $grantsAsked(), true));
$offers();
$world->imageRow['osID'] = "Plan 9 $emoji";
$strict();
$t->check('an operating system with an emoji: the reason is stored: ' . json_encode($handled()), [] === $names()
    && "This server has no operating system named Plan 9 \u{FFFD}." === ($handled()[41] ?? ''));
$offers();
$world->imageRow = ['description' => "my $emoji", 'size' => "1$emoji"] + $world->imageRow;
$strict();
$t->check('a description and a size with an emoji: the image is added: ' . json_encode($handled()), $all === $names()
    && ['imageDesc' => "my \u{FFFD}", 'imageSize' => ''] == rpfRow($pdo, "SELECT imageDesc, imageSize FROM images WHERE imageName = 'Ubuntu'"));
$offers();
$world->generation = 2147483648;
$strict();
$t->check('a generation out of range: nothing is added, and the reason says that the grant cannot be used: ' . json_encode($handled()),
    [] === $names() && 'The source sent a grant that cannot be used.' === ($handled()[41] ?? ''));

// Not transferable.
$offers();
$world->listMore = [$offer(42, 'Ubuntu', ['transferable' => false]), $offer(43, 'Debian')];
$pass();
$t->check('an image that is not transferable is not added and gets no row', [41, 43] === $linkedIDs() && [41 => '', 43 => ''] === $handled());
$world->listMore[0]['transferable'] = true;
$pass();
$t->check('and it is added when it becomes transferable', [41, 42, 43] === $linkedIDs());

// The list.
$offers();
$world->listStatus = 500;
$pass();
$t->check('a list that cannot be read adds and changes nothing', [] === $names() && [] === $handled() && 'http_500' === $server()['rsLastError']);

// The time, and the images with no reason first.
$offers();
$pdo->exec("INSERT INTO remoteImageOffers VALUES (1, 41, 'why')");
RpfPull::$timeChecks = 2;
$pass();
$t->check('the loop stops when the time is up, and an image with no reason goes first: ' . json_encode($names()), ['Ubuntu'] === $names() && [42] === $grantsAsked());
$t->check('and the next pass pulls it', ['riState' => 'new', 'riPullRequested' => 1] == rpfRow($pdo, 'SELECT riState, riPullRequested FROM remoteImages'));

// What changes while the source answers. Each case changes one thing during the
// first grant; $names() stays empty. The first case changes nothing that counts.
// Group 2 has a master here too and user 6 has the rights too, so only the
// change itself can stop the pass.
RpfRemote::$groups = [1, 2];
$pdo->exec('INSERT INTO `roleUserAssoc` (`ruaRoleID`, `ruaUserID`) VALUES (5, 6)');
$changes = [
    'nothing that counts' => ["UPDATE remoteServers SET rsReceiveBandwidth = 0, rsName = 'src'", true],
    'the option' => ['UPDATE remoteServers SET rsPullAll = 0', false],
    'the server' => ['UPDATE remoteServers SET rsEnabled = 0', false],
    'the address' => ["UPDATE remoteServers SET rsURL = 'https://new.example.test/fog'", false],
    'the pin' => ["UPDATE remoteServers SET rsPin = 'other'", false],
    'the token' => ["UPDATE remoteServers SET rsTokenCipher = 'other'", false],
    'the storage group' => ['UPDATE remoteServers SET rsStorageGroupID = 2', false],
    'the user of the option' => ['UPDATE remoteServers SET rsPullAllUser = 6', false],
];
foreach ($changes as $what => [$sql, $adds]) {
    foreach (['Linux', 'Plan 9'] as $system) {
        $offers();
        $world->imageRow['osID'] = $system;
        $duringGrant(static function () use ($pdo, $sql): void {
            $pdo->exec($sql);
        });
        $pass();
        $t->check(
            "while the source answers, $what changes ($system): " . json_encode([$names(), $handled()]),
            $adds ? ('Linux' === $system ? $all === $names() : 3 === count($handled())) : [] === $names() && [] === $handled()
        );
    }
}
foreach (['rsStorageGroupID' => 2, 'rsPullAllUser' => 6] as $column => $value) {
    $offers();
    $pdo->exec("UPDATE remoteServers SET $column = $value");
    $pass();
    $t->check("and with $column at $value from the start, the pass adds the images", $all === $names());
}
RpfRemote::$groups = [1];
$pdo->exec('DELETE FROM `roleUserAssoc` WHERE `ruaRoleID` = 5 AND `ruaUserID` = 6');

// The user of the option, before the pass and while the source answers.
$gone = [
    'is disabled' => ['UPDATE users SET uDisabled = 1 WHERE uId = 5', 'disabled or no longer exists'],
    'is deleted' => ['DELETE FROM users WHERE uId = 5', 'disabled or no longer exists'],
    'loses image.create' => ["DELETE FROM rolePermissions WHERE rpRoleID = 5 AND rpName = 'image.create'", 'no longer has the permissions'],
    'loses remoteserver.edit' => ["DELETE FROM rolePermissions WHERE rpRoleID = 5 AND rpName = 'remoteserver.edit'", 'no longer has the permissions'],
];
foreach ($gone as $what => [$sql, $why]) {
    $offers();
    $pdo->exec("INSERT INTO images (imageID, imageName, imagePath) VALUES (900, 'kept', 'kept')");
    $pdo->exec('INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID, riAuto) VALUES (1, 99, 900, 1)');
    $pdo->exec($sql);
    $pass();
    $error = $refusal();
    $t->check(
        "the user $what: no image is added, and the server card says why and what to do: $error",
        ['kept'] === $names() && [] === $handled() && false !== strpos($error, $why) && false === strpos($error, 'puller') && ['list'] === $kinds()
        && false !== strpos($error, 'urn the option off') && 255 >= mb_strlen($error) && '' === $server()['rsLastError']
    );
    \FOG\Service\RemotePull::recordContact(1);
    $t->check("the user $what: a contact that works keeps the refusal", $error === $refusal());
    $pass();
    $t->check("the user $what: and so does the next pass", $error === $refusal());
    $t->check("the user $what: a linked image is still looked at", 'gone' === rpfRow($pdo, 'SELECT riState FROM remoteImages WHERE riRemoteImageID = 99')['riState']);
    $offers();
    $duringGrant(static function () use ($pdo, $sql): void {
        $pdo->exec($sql);
    }, 2);
    $pass();
    $t->check(
        "the user $what while the source answers: that image and the later ones are not added: " . json_encode($names()),
        ['win11'] === $names() && [41 => ''] === $handled() && false !== strpos($refusal(), $why)
    );
}
foreach (['storagegroup:1' => 'cannot use the storage group', 'remoteserver:1' => 'no longer has the permissions'] as $what => $why) {
    $offers();
    $hiding = $what;
    $pass();
    $t->check("the user cannot see $what: no image is added", [] === $names() && false !== strpos($refusal(), $why)
        && false !== strpos($refusal(), 'urn the option off'));
    $hiding = '';
    $world->listed = false;
    $world->listMore = [];
    $pass();
    $t->check("the user can see $what again: the refusal is gone, also when the source offers nothing", [] === $names() && '' === $refusal());
    $offers();
    $pass();
    $t->check("the user can see $what again: the images are added", $all === $names());
}
$offers();
$pdo->exec('RENAME TABLE rolePermissions TO rolePermissions_away');
$pass();
$pdo->exec('RENAME TABLE rolePermissions_away TO rolePermissions');
$t->check('the permissions cannot be read: no image is added, and the card says so: ' . $refusal(), [] === $names() && [] === $handled()
    && false !== strpos($refusal(), 'could not be read'));
$pass();
$t->check('and the next pass tries again', $all === $names() && '' === $refusal());

// A person picks and unlinks while the source answers.
$offers();
$duringGrant(static function () use ($pdo): void {
    $pdo->exec("INSERT INTO remoteImageOffers VALUES (1, 41, '')");
});
$pass();
$t->check('an image that is picked and unlinked while the source answers is not added: ' . json_encode($names()), ['Ubuntu', 'Debian'] === $names() && [42, 43] === $linkedIDs());
$offers();
$world->imageRow['osID'] = 'Plan 9';
$duringGrant(static function () use ($pdo): void {
    $pdo->exec("INSERT INTO remoteImageOffers VALUES (1, 41, '')");
});
$pass();
$t->check('and no reason replaces its empty one: ' . json_encode($handled()[41]), '' === $handled()[41] && '' !== $handled()[42]);

// Two passes at the same time: the second runs while the source answers the first.
$offers();
$duringGrant(static function () use ($pass): void {
    $pass();
});
$pass();
$t->check(
    'two passes at the same time make one link and one image each: ' . json_encode($names()),
    $all === $names() && [41, 42, 43] === $linkedIDs() && [41 => '', 42 => '', 43 => ''] === $handled()
    && 3 === (int)$pdo->query("SELECT COUNT(*) FROM auditLog WHERE alType = 'remote.image.pick'")->fetchColumn()
);
// Without the lock, the unique key still allows one link only.
$offers();
$pdo->exec("INSERT INTO remoteImages (riRemoteServerID, riRemoteImageID, riLocalImageID) VALUES (1, 41, 901)");
$twice = null;
try {
    FogTestHarness::getStatic('FOGBase', 'DB')->transaction(static function () use ($server, $world): void {
        \FOG\Service\RemoteImagePick::create($server(), 41, 'win11', 'win11', 'win11', 1, $world->imageRow, ['osID' => 1, 'imageTypeID' => 1, 'imagePartitionTypeID' => 1]);
    });
} catch (\Throwable $e) {
    $twice = $e;
}
$t->check('a second link of one source image is a DuplicateKey, moves no link and leaves no image', $twice instanceof \FOG\Exception\DuplicateKey
    && [] === $names() && 901 === (int)$pdo->query('SELECT riLocalImageID FROM remoteImages')->fetchColumn());

// An error in the middle, and an audit row that cannot be stored.
foreach (['remoteImages' => '', 'auditLog' => "IF NEW.alType = 'remote.image.pick' THEN "] as $table => $only) {
    $offers();
    $pdo->exec("CREATE TRIGGER pull_all_stop BEFORE INSERT ON `$table` FOR EACH ROW BEGIN $only SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'secret text'; "
        . ('' === $only ? '' : 'END IF; ') . 'END');
    $log = $pass();
    $pdo->exec('DROP TRIGGER pull_all_stop');
    $t->check(
        "an insert into $table fails: no image and no link stay, and the reason has no text of the database: " . json_encode([$names(), $handled()]),
        [] === $names() && [] === $linkedIDs() && [] === $pdo->query('SELECT * FROM imageGroupAssoc')->fetchAll()
        && 3 === count($handled()) && false === strpos((string)json_encode($handled()), 'secret text')
        && 3 === count(array_filter($handled(), static function (string $reason): bool {
            return 0 === strpos($reason, 'Add image failed!') && false !== strpos($reason, 'Sync Path Replicator')
                && false !== strpos($reason, 'FOG tries again in the next pass.') && 255 > mb_strlen($reason);
        }))
    );
    $t->check("an insert into $table fails: the log of the pass has one line for each image, and no bound value: $log", 3 === preg_match_all(
        '/^ \* Image (win11|Ubuntu|Debian) of the remote server src was not added: .*faults-service\.log/m',
        $log
    ) && false === strpos($log, 'Params:'));
}
// A database error that comes as an exception: the log has its text.
$offers();
$duringGrant(static function () use ($pdo): void {
    $pdo->exec('RENAME TABLE remoteImageOffers TO remoteImageOffers_away');
});
$log = $pass();
$pdo->exec('RENAME TABLE remoteImageOffers_away TO remoteImageOffers');
$t->check("a database error: the log of the pass has its text and no bound value: $log", [] === $names()
    && 1 === preg_match('/^ \* Image win11 of the remote server src was not added: .*remoteImageOffers/m', $log) && false === strpos($log, 'Params:'));

// The names in the texts above are the ones that the pages show.
$t->check('the Log Viewer names the log of the pass as the reason does', false !== strpos(
    (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/LogViewerManagement.php'),
    "_('Sync Path Replicator')"
));

ImagePull::$fetcher = null;
$t->finish();
