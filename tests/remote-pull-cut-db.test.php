<?php
/**
 * THE cut-pull test: a pull from another FOG server that the network cuts
 * leaves the old copy whole, enabled and deployable (ADR 0055 D8 and D9,
 * #2810).
 *
 * THE RISK. The old pull wrote each new file into the live image folder as it
 * arrived, and kept the image disabled for the whole download. A cut half way
 * left a folder of two generations and an image nobody could deploy. The
 * staged swap fetches into <root>/.fog-pull/<id>/ and moves nothing until
 * every file is checked.
 *
 * WHAT THIS RUNS, against a scratch database, with the REAL pass, the REAL
 * remote source and the REAL child process (the source server is stubbed at
 * ImagePull::$fetcher, the one place the pull meets the network):
 *
 *  1. a cut: the source is at generation 2 and changes A and B; curl error 56
 *     comes after A is staged. After it: live A and B are the generation 1
 *     bytes, the image is enabled, the link is `pulling` with a "Paused:"
 *     message, A is staged (.ok), and the staged files survive the sweep;
 *  2. the image is still deployable: the gate Host::createImagePackage()
 *     applies (a valid, enabled image) passes;
 *  3. the resume: A is listed as staged and is not requested again, B is
 *     fetched, the moves run; live A and B are generation 2, the image's
 *     generation is 2, it is enabled again, its local master's row is
 *     Verified at it, the link is idle at the source's generation and the
 *     staged folder is gone;
 *  4. a kill after the first "moved" line (generation 3): the image stays
 *     disabled and `moving`, riWasEnabled is kept, and the next pass finishes
 *     the moves, enables the image again and goes idle.
 *
 * FOG_TEST_PULL_CHILD names another child script: the red proof runs this test
 * against the child before the staged swap (git show 754a99b684:...), where
 * "live A is gen 1 after the cut" must fail.
 *
 * Needs FOG_TEST_DSN; skips without it.
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=13503' php tests/remote-pull-cut-db.test.php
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
    echo "SKIP remote pull cut DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/remote-pull-fixture.php';

use FOG\Service\ImagePull;

$ctx = rpfBoot('rpcut');
$t = new FogChecks();
$pdo = $ctx['pdo'];
$root = $ctx['root'];
$world = $ctx['world'];
$childFile = (string)(getenv('FOG_TEST_PULL_CHILD') ?: RpfPull::$script);
RpfPull::$script = $childFile;
$launcher = $ctx['work'] . '/launch.php';
rpfWriteLauncher($launcher);

$gen1 = ['A.img' => str_repeat('a1', 40), 'B.img' => str_repeat('b1', 50)];
$gen2 = ['A.img' => str_repeat('a2', 40), 'B.img' => str_repeat('b2', 50)];
$gen3 = ['A.img' => str_repeat('a3', 40), 'B.img' => str_repeat('b3', 50)];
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
// What a deploy of the image needs (Host::createImagePackage() and
// resolveStorageTarget()): the group of the local master, the image in it, a
// host with the image, the Deploy task type and the task states.
$pdo->exec("INSERT INTO nfsGroups (ngID, ngName) VALUES (1, 'default')");
$pdo->exec(
    "INSERT INTO nfsGroupMembers (ngmID, ngmMemberName, ngmIsMasterNode, ngmGroupID, ngmRootPath, ngmFTPPath, "
    . "ngmIsEnabled, ngmHostname, ngmUser, ngmPass) VALUES (7, 'master', '1', 1, '$root', '$root', '1', '127.0.0.1', 'fog', 'x')"
);
$pdo->exec('INSERT INTO imageGroupAssoc (igaImageID, igaStorageGroupID, igaPrimary) VALUES (10, 1, 1)');
$pdo->exec(
    "INSERT INTO taskStates (tsID, tsName) VALUES (1, 'Queued'), (2, 'Checked in'), (3, 'In-Progress'), (4, 'Complete'), (5, 'Canceled')"
);
$pdo->exec("INSERT INTO taskTypes (ttID, ttName, ttIcon, ttType) VALUES (1, 'Deploy', 'download', 'fog')");
$pdo->exec("INSERT INTO hosts (hostID, hostName, hostImage) VALUES (1, 'rpfhost', 10)");
// The node is at an address of this machine, so it counts as online without a probe.
FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
/**
 * Deploys the image to the host through the real Host::createImagePackage(),
 * then removes the task it made so the pull below does not see a task.
 *
 * @param \PDO $pdo the connection
 *
 * @return string the refusal's message; '' when the deploy was accepted
 */
$deploy = function (\PDO $pdo): string {
    \FOG\Router\Route::indiv('tasktype', 1);
    $taskType = json_decode(\FOG\Router\Route::getData());
    try {
        (new \FOG\Items\Host(1))->createImagePackage($taskType, 'rpf deploy', false, false, false, false, 'rpf');
        $made = (int)rpfRow($pdo, 'SELECT COUNT(*) AS n FROM tasks')['n'];
        $pdo->exec('DELETE FROM tasks');
        return $made > 0 ? '' : 'accepted, but no task row';
    } catch (\Throwable $e) {
        return $e->getMessage() . ' at ' . basename($e->getFile()) . ':' . $e->getLine();
    }
};
$link = function () use ($pdo) {
    return rpfRow($pdo, 'SELECT * FROM remoteImages WHERE riID = 1');
};
$image = function () use ($pdo) {
    return rpfRow($pdo, 'SELECT imageEnabled, imageGeneration FROM images WHERE imageID = 10');
};
$staging = $root . '/.fog-pull/10';
$okA = $staging . '/' . hash('sha256', 'A.img') . '.ok';

// ---------------------------------------------------------------------------
// 1. The cut.
// ---------------------------------------------------------------------------
$world->generation = 2;
$world->files = $gen2;
$world->cutAfterFiles = 1;
$log = '';
rpfPuller($log)->run([]);
$t->check('the cut pull asked the source for the list, a grant and the manifest', [['GET', 'list'], ['POST', 'grant'], ['GET', 'manifest']] === array_map(function ($e) {
    return [$e[0], $e[1]];
}, array_slice($world->log, 0, 3)));
$live = rpfLive($root . '/win11');
$t->check('after the cut: live A is gen 1', $gen1['A.img'] === ($live['A.img'] ?? null));
$t->check('after the cut: live B is gen 1', $gen1['B.img'] === ($live['B.img'] ?? null));
$t->check('after the cut: the live folder holds exactly the generation 1 files', array_keys($gen1) === array_keys($live));
$t->check('after the cut: the image is enabled', 1 === (int)$image()['imageEnabled'] && 1 === (int)$image()['imageGeneration']);
$l = $link();
$t->check(
    'after the cut: the link is pulling, with a message, and the pull generation is the source\'s',
    'pulling' === $l['riState'] && '' !== $l['riMessage'] && 2 === (int)$l['riPullGeneration']
    && 1 === (int)$l['riRemoteGeneration'] && 1 === (int)$l['riLocalGeneration']
);
$t->check(
    'after the cut: the message says the pull is paused and resumes',
    0 === strpos((string)$l['riMessage'], 'Paused: the request for ')
    && false !== strpos((string)$l['riMessage'], 'The next pass resumes the pull.')
);
$t->check('after the cut: A is staged (A.ok), the file is checked', is_file($okA) && $gen2['A.img'] === file_get_contents($okA));
$t->check('after the cut: no part file is left, and the staged files survive the sweep', [] === glob($staging . '/*.part') && is_dir($staging));
$t->check(
    'after the cut: the local master row is still Verified at generation 1',
    'verified' === rpfRow($pdo, 'SELECT ivState FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7')['ivState']
);

// ---------------------------------------------------------------------------
// 2. A deploy is still accepted: the gate of Host::createImagePackage().
// ---------------------------------------------------------------------------
$Image = new \FOG\Items\Image(10);
$t->check(
    'the image is valid and enabled after the cut (the check createImagePackage() makes)',
    $Image->isValid() && (bool)$Image->get('isEnabled')
);
$refusal = $deploy($pdo);
$t->check('a deploy of the image to a host is accepted after the cut (Host::createImagePackage(): ' . $refusal . ')', '' === $refusal);

// ---------------------------------------------------------------------------
// 3. The resume.
// ---------------------------------------------------------------------------
$world->cutAfterFiles = null;
$world->forget();
$log = '';
rpfPuller($log)->run([]);
$t->check('resume: A is not requested again (it is staged); B is', 0 === $world->fileRequests('A.img') && 1 === $world->fileRequests('B.img'));
$live = rpfLive($root . '/win11');
$t->check('resume: live A and B are generation 2, and nothing else is there', $gen2 === $live);
$t->check('resume: the image generation is 2 and the image is enabled again', 2 === (int)$image()['imageGeneration'] && 1 === (int)$image()['imageEnabled']);
$row = rpfRow($pdo, 'SELECT ivState, ivGeneration FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7');
$t->check('resume: the local master row is Verified at generation 2', 'verified' === $row['ivState'] && 2 === (int)$row['ivGeneration']);
$l = $link();
$t->check(
    'resume: the link is idle at the source generation, the local generation is 2, the pull is clear',
    'idle' === $l['riState'] && 2 === (int)$l['riRemoteGeneration'] && 2 === (int)$l['riLocalGeneration']
    && null === $l['riPullGeneration'] && 0 === (int)$l['riPullRequested'] && '' === $l['riMessage']
    && rpfLocalManifestSha(10, 2) === $l['riManifestSha256']
);
$t->check('resume: the staged folder is gone', !file_exists($staging));
$t->check(
    'resume: the manifest rows of generation 1 are purged and generation 2 holds both files',
    0 === (int)rpfRow($pdo, 'SELECT COUNT(*) AS n FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 1')['n']
    && 2 === (int)rpfRow($pdo, 'SELECT COUNT(*) AS n FROM imageManifestFiles WHERE imfImageID = 10 AND imfGeneration = 2')['n']
);

// ---------------------------------------------------------------------------
// 4. A kill after the first "moved" line.
// ---------------------------------------------------------------------------
$world->generation = 3;
$world->files = $gen3;
$world->forget();
RpfPull::$command = [PHP_BINARY, $launcher, $childFile, '-', 'kill'];
$log = '';
rpfPuller($log)->run([]);
RpfPull::$command = null;
$l = $link();
$t->check(
    'a kill after the first moved: the image stays disabled and moving, riWasEnabled is kept',
    0 === (int)$image()['imageEnabled'] && 'moving' === $l['riState'] && 1 === (int)$l['riWasEnabled']
    && 2 === (int)$image()['imageGeneration']
);
$live = rpfLive($root . '/win11');
$t->check(
    'a kill after the first moved: one file is generation 3 and the other still generation 2 (a folder of two generations)',
    1 === count(array_filter([$live['A.img'] === $gen3['A.img'], $live['B.img'] === $gen3['B.img']]))
);
$t->check(
    'a kill after the first moved: the local master row says Pulling and the staged folder is kept',
    'pulling' === rpfRow($pdo, 'SELECT ivState FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7')['ivState']
    && is_dir($staging)
);
$world->forget();
$log = '';
rpfPuller($log)->run([]);
$live = rpfLive($root . '/win11');
$l = $link();
$fileRequests = array_filter($world->log, function ($e) {
    return 'file' === $e[1];
});
$t->check('the next pass finishes: live A and B are generation 3, no file was requested', $gen3 === $live && 0 === count($fileRequests));
$t->check(
    'the next pass finishes: the image is enabled, generation 3, verified, the link idle',
    1 === (int)$image()['imageEnabled'] && 3 === (int)$image()['imageGeneration'] && 'idle' === $l['riState']
    && 3 === (int)$l['riRemoteGeneration'] && 1 === (int)$l['riWasEnabled']
    && 'verified' === rpfRow($pdo, 'SELECT ivState FROM imageVerifications WHERE ivImageID = 10 AND ivNodeID = 7')['ivState']
    && !file_exists($staging)
);

ImagePull::$fetcher = null;
$t->finish();
