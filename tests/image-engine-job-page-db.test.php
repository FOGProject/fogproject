<?php
/**
 * The image page of the change of an imaging engine that deletes the files of
 * the image first (#3643). tests/image-engine-change-page-db.test.php has the
 * change of an image with no data.
 *
 * THE RISK. The start deletes every file of an image. So a user without
 * image.delete, outside the scope of the image or of a host that uses it, or
 * who did not type the name, must delete nothing, and no storage node is even
 * asked. A refusal must leave no audit row that says that a delete was asked
 * for.
 *
 * Runs the real ImageManagement page, ImageEngineJob, ImageEngineChange,
 * Authorization and CSRF check. Only the SSH session and the request are
 * doubles.
 *
 *  1. The permission of each sub, and the real page gate.
 *  2. A GET, or a POST with no or a wrong CSRF token, changes nothing.
 *  3. An image outside the scope is a missing image.
 *  4. The preview: with image.delete, and without it.
 *  5. The start: who may, the typed name, two clicks, an error.
 *  6. The retry.
 *  7. The cancel, before and after the first delete.
 *  8. The status, and what a hidden storage node hides.
 *  9. The card in each state, for each kind of user.
 * 10. The dialog.
 * 11. The session, and the audit rows that name how the user signed in.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-job-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine job page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/image-engine-job-rig.php';

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;

const FULL = ['image.view', 'image.edit', 'image.delete', 'storagenode.view'];
const EDITOR = ['image.view', 'image.edit', 'storagenode.view'];
const REMOVER = ['image.view', 'image.delete', 'storagenode.view'];
const VIEWER = ['image.view'];

/**
 * A request in another process, because the real gates end it with exit().
 *
 *   --gate <database> <sub> <permission,permission>
 *   --csrf <database> <sub> <none|wrong|right> <base64 of the POST as JSON>
 */
$mode = $argv[1] ?? '';
if ('--gate' === $mode || '--csrf' === $mode) {
    $rig = new IejRig('image-engine-job-page-db', $argv[2]);
    FogTestHarness::markVerdict();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    register_shutdown_function(static function () {
        echo "\nstatus=", (int)http_response_code(), ' connects=', count(IejSsh::$hosts), "\n";
    });
    if ('--gate' === $mode) {
        $rig->may(...explode(',', $argv[4]));
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        Authorization::requirePagePermission('image', $argv[3]);
        echo 'passed';
        exit(0);
    }
    /** The real page with the real checkAuthAndCSRF(). */
    class IejRealGatePage extends \FOG\Pages\ImageManagement
    {
        public function __construct()
        {
        }
        protected static function jsonSend($code, $body)
        {
            http_response_code($code);
            echo "answer=$body";
            exit(0);
        }
    }
    $rig->may(...FULL);
    $_SESSION['_csrf_token'] = 'iej-token';
    if ('none' !== $argv[4]) {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'right' === $argv[4] ? 'iej-token' : 'another-token';
    }
    $GLOBALS['filter_input_fixture'][INPUT_POST] = json_decode(base64_decode($argv[5]), true);
    (new IejRealGatePage())->{$argv[3] . 'Post'}();
    exit(0);
}

$rig = new IejRig('enginejobpage');
$root = $rig->root;
$t = new FogChecks();

/** The real image page. Only the answer is caught. */
class IejPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

/** The same page with its constructor, to render the whole edit page. */
class IejEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

/** A listener as a site plugin has it. */
class IejScope
{
    /** @var array<string, int[]> node => the refused IDs */
    public static $deny = [];
}
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) {
        if (in_array((int)$arguments['id'], IejScope::$deny[$arguments['node']] ?? [], true)) {
            $arguments['allowed'] = false;
        }
    }
);

$fails = 'Change Imaging Engine Failed';
$isBusy = 'FOG deletes files of this image now. Try again in a minute.';
$missing = [404, ['error' => 'No such image.', 'title' => $fails]];
$forbidden = [403, ['error' => 'You do not have permission to perform this action.', 'title' => $fails]];
$refused = static function (int $code, string $text) use ($fails): array {
    return [$code, ['error' => $text, 'title' => $fails]];
};

// The page subs check CSRF themselves, which EfdPageStub does not reach.
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'iej-token';
/**
 * One page sub: [status, body]. The posted values are read by the real
 * methods of the page, through filter_input().
 */
$page = static function (string $method, array $can, array $post = []) use ($rig): array {
    $_SERVER['REQUEST_METHOD'] = 'Post' === substr($method, -4) ? 'POST' : 'GET';
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post + ['imageid' => '1'];
    $_POST = $post + ['imageid' => '1'];
    $rig->may(...$can);
    SiteScope::forgetCaches();
    IejSsh::$hosts = [];
    try {
        (new IejPage())->{$method}();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
$seed = static function (bool $withData = true) use ($rig): void {
    $rig->seed();
    $rig->sql('DELETE FROM `sites`', 'DELETE FROM `siteUserMembers`', 'DELETE FROM `siteHostMembers`');
    IejScope::$deny = [];
    if ($withData) {
        $rig->put('n1/win11/d1p1.img');
    }
};
$token = static function () use ($page): string {
    return (string)($page('enginepreviewPost', FULL)[1]['token'] ?? '');
};
// What the delete button of the dialog posts.
$form = static function (string $token, array $other = []): array {
    return $other + ['engine' => 'wim', 'token' => $token, 'deletedata' => '1', 'confirmname' => 'Win11'];
};
// Every row but the audit log: a refused permission writes one there.
$world = static function () use ($rig): array {
    return array_diff_key($rig->world(), ['auditLog' => 1]);
};
// The rows of the changes, without the ones of the service.
$audits = static function () use ($rig): array {
    return array_map(static function (array $row): string {
        return implode(' ', [$row[0], $row[1], $row[4]]) . ': ' . $row[5];
    }, $rig->audits());
};
// A job of image 1, in this state.
$job = static function (string $set = '') use ($rig, $seed): void {
    $seed();
    $rig->request();
    if ('' !== $set) {
        $rig->sql("UPDATE `imageEngineJobs` SET $set");
    }
};
$stopped = "`iejState` = 'failed', `iejStarted` = '2030-01-01 00:00:00', `iejReason` = '{\"code\":\"data_back\",\"nodeID\":1,\"what\":\"$root/n1/win11\"}'";
// Host 1 uses image 1. The user is in site 10, and the host in this one.
$sites = static function (int $ofHost) use ($rig): void {
    $rig->sql(
        "INSERT INTO `sites` (`siteID`, `siteName`) VALUES (10, 'a'), (20, 'b')",
        'INSERT INTO `siteUserMembers` (`sumSiteID`, `sumUserID`) VALUES (10, 1)',
        "INSERT INTO `siteHostMembers` (`shmSiteID`, `shmHostID`) VALUES ($ofHost, 1)"
    );
};
$subs = ['changeengine', 'retryengine', 'cancelengine', 'enginestatus'];

// ------------------------------------------------------------ 1. permission

foreach (['retryengine' => 'image.delete', 'cancelengine' => 'image.edit', 'enginestatus' => 'image.view'] as $sub => $want) {
    foreach ([true, false] as $isPost) {
        $got = Authorization::resolvePagePermission('image', $sub, $isPost);
        $t->check("$sub needs $want for " . ($isPost ? 'POST' : 'GET') . ": $got", $want === $got);
    }
}
$child = static function (array $args): string {
    $process = proc_open(
        array_merge([PHP_BINARY, __FILE__], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);
    return $out;
};
$seed();
foreach ([
    ['changeengine', 'image.view', false],
    ['retryengine', 'image.view,image.edit', false],
    ['retryengine', 'image.view,image.delete', true],
    ['cancelengine', 'image.view', false],
    ['cancelengine', 'image.view,image.edit', true],
    ['enginestatus', 'host.view', false],
    ['enginestatus', 'image.view', true],
] as list($sub, $may, $passes)) {
    $out = $child(['--gate', $rig->database, $sub, $may]);
    $t->check(
        "$sub: the page gate " . ($passes ? 'passes' : 'refuses') . " $may: " . json_encode($out),
        $passes === (false !== strpos($out, 'passed')) && $passes === (false === strpos($out, 'status=403 '))
    );
}

// ------------------------------------------------------------ 2. GET and CSRF

$seed();
$post = $form($token());
foreach (array_slice($subs, 1) as $sub) {
    list($status, $body) = $page($sub, FULL, $post);
    $t->check(
        "a GET of $sub is refused: " . json_encode([$status, $body]),
        405 === $status && 'This endpoint only accepts POST.' === ($body['error'] ?? '') && $fails === ($body['title'] ?? '')
    );
}
// Each POST is valid in all but the CSRF token, so only that check stops it.
$ready = [
    'changeengine' => [$seed, 202],
    'retryengine' => [static function () use ($job, $stopped) {
        $job($stopped);
    }, 202],
    'cancelengine' => [$job, 200],
    'enginestatus' => [$job, 200]
];
foreach ($ready as $sub => list($setup, $code)) {
    $setup();
    $post = base64_encode((string)json_encode($form('changeengine' === $sub ? $token() : '') + ['imageid' => '1']));
    $before = $world();
    foreach (['none', 'wrong'] as $csrf) {
        $out = $child(['--csrf', $rig->database, $sub, $csrf, $post]);
        $t->check(
            "$sub with CSRF token '$csrf' is 403, with no SSH connect: " . json_encode($out),
            false !== strpos($out, 'Forbidden (invalid CSRF token)') && false !== strpos($out, 'status=403 connects=0')
                && false === strpos($out, 'answer=')
        );
        $t->check("$sub with CSRF token '$csrf' changes nothing, no audit row", $before === $world() && [] === $audits());
    }
    // The control: with the right token the same process does the work.
    $out = $child(['--csrf', $rig->database, $sub, 'right', $post]);
    $t->check("$sub with the right CSRF token answers $code: " . json_encode($out), false !== strpos($out, "status=$code "));
}

// ------------------------------------------------------------ 3. scope

foreach ($ready as $sub => list($setup)) {
    $setup();
    $post = $form('changeengine' === $sub ? $token() : '');
    $before = $world();
    $absent = $page($sub . 'Post', FULL, ['imageid' => '999'] + $post);
    IejScope::$deny = ['image' => [1]];
    $outside = $page($sub . 'Post', FULL, $post);
    $t->check("$sub: an image of another site is 404 No such image.: " . json_encode($outside), $missing === $outside);
    $t->check("$sub: a missing image has the same answer: " . json_encode($absent), $missing === $absent);
    $t->check("$sub: neither asks a storage node or changes a row", [] === IejSsh::$hosts && $before === $world() && [] === $audits());
}

// ------------------------------------------------------------ 4. preview

$alsoNeeds = ['code' => 'permission', 'text' => 'You also need the permission to delete images.'];
$seed();
$rig->put('n5/win11/f');
$rig->archive(2);
$rig->archive(3, 3);
$before = $world();
list($status, $body) = $page('enginepreviewPost', FULL);
$t->check(
    'with image.delete the preview is allowed, and names what goes: ' . json_encode([$status, $body]),
    200 === $status && true === ($body['allowed'] ?? null) && true === ($body['hasData'] ?? null)
        && [
            ['node' => 'node1', 'folder' => "$root/n1/win11", 'outside' => false],
            ['node' => 'node5', 'folder' => "$root/n5/win11", 'outside' => true]
        ] === ($body['willDelete'] ?? null)
        && [2, 3] === ($body['generations'] ?? null) && ['Partclone', 'WIM (WinPE)'] === [$body['fromName'], $body['toName']]
);
list($status, $body) = $page('enginepreviewPost', EDITOR);
$t->check(
    'without it the preview is the one of today, and says what is missing: ' . json_encode([$status, $body]),
    200 === $status && false === ($body['allowed'] ?? null) && '' === ($body['token'] ?? null)
        && !array_key_exists('willDelete', $body) && !array_key_exists('hasData', $body)
        && ['generations', 'data', 'data', 'permission'] === array_column($body['refusals'], 'code')
        && $alsoNeeds === end($body['refusals'])
        && ['code' => 'data', 'text' => "This image has data: $root/n1/win11 on the storage node node1."] === $body['refusals'][1]
);
$t->check('a preview changes nothing, and writes no audit row', $before === $world() && [] === $audits());
foreach ([
    'files only' => [static function () {
    }, ['data', 'permission']],
    'generations only' => [static function () use ($seed, $rig) {
        $seed(false);
        $rig->archive(2);
    }, ['generations', 'permission']],
    'files and a protected image' => [$rig->step('sql')('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1'), ['protected', 'data']],
    'no data and a protected image' => [static function () use ($seed, $rig) {
        $seed(false);
        $rig->sql('UPDATE `images` SET `imageProtect` = 1 WHERE `imageID` = 1');
    }, ['protected']],
    'no data' => [static function () use ($seed) {
        $seed(false);
    }, []],
] as $what => list($setup, $codes)) {
    $seed();
    $setup();
    $got = array_column($page('enginepreviewPost', EDITOR)[1]['refusals'] ?? [['code' => 'none']], 'code');
    $t->check("$what, without image.delete: the stops are " . json_encode($got), $codes === $got);
}
$seed();
list(, $body) = $page('enginepreviewPost', ['image.view', 'image.edit', 'image.delete']);
$t->check(
    'data on a node that the user may not see refuses, and is not named: ' . json_encode($body),
    ['data'] === array_column($body['refusals'], 'code') && [] === $body['willDelete']
        && false === strpos((string)json_encode($body, JSON_UNESCAPED_SLASHES), 'node1')
        && false === strpos((string)json_encode($body, JSON_UNESCAPED_SLASHES), $root)
);

// ------------------------------------------------------------ 5. start

$seed();
$old = $token();
$before = $world();
$hasData = "This image has data: $root/n1/win11 on the storage node node1.";
// filter_input() answers false for a list.
foreach (['missing' => null, '0' => '0', 'true' => 'true', 'a list' => false, 'empty' => '', '01' => '01'] as $what => $value) {
    $got = $page('changeenginePost', FULL, ['deletedata' => $value] + $form($old));
    $t->check(
        "deletedata $what is the change of today, which refuses data: " . json_encode($got),
        $refused(409, $hasData) === $got && $before === $world() && [] === $audits()
    );
}
$got = $page('changeenginePost', EDITOR, $form($old));
$t->check('image.edit only: 403, and no storage node is asked: ' . json_encode($got), $forbidden === $got && [] === IejSsh::$hosts);
$t->check('and nothing changed', $before === $world() && [] === $audits());
$denied = $rig->db->query("SELECT `alPermission`, `alOutcome` FROM `auditLog` WHERE `alType` = 'access.inline'")->fetchAll(\PDO::FETCH_NUM);
$t->check('the refusal is in the audit log: ' . json_encode($denied), [['image.delete', 'denied']] === $denied);
$noName = $refused(400, 'Type the name of the image to confirm the delete.');
foreach (['missing' => null, 'empty' => '', 'spaces' => '  ', 'wrong' => 'Win10', 'in other letters' => 'win11', 'longer' => 'Win11 x', 'a list' => false] as $what => $name) {
    $got = $page('changeenginePost', FULL, ['confirmname' => $name] + $form($old));
    $t->check(
        "the typed name is $what: 400, and no storage node is asked: " . json_encode($got),
        $noName === $got && [] === IejSsh::$hosts && $before === $world() && [] === $audits()
    );
}
$sites(20);
$got = $page('changeenginePost', FULL, $form($old, ['confirmname' => 'wrong']));
$t->check(
    'a host outside the scope uses the image: 409 before the name is read, and no storage node is asked: ' . json_encode($got),
    $refused(409, '1 host outside your sites uses this image.') === $got && [] === IejSsh::$hosts
        && $before === $world() && [] === $audits()
);
$rig->sql('UPDATE `siteHostMembers` SET `shmSiteID` = 10');
$got = $page('changeenginePost', FULL, $form(str_repeat('0', 64)));
$t->check(
    'a token of another state: 409: ' . json_encode($got),
    $refused(409, 'The image or a storage node changed after the preview. Open the preview again.') === $got
        && $before === $world() && [] === $audits()
);
$got = $rig->failing('INSERT', 'imageEngineJobs', '1', static function () use ($page, $form, $old) {
    return $page('changeenginePost', FULL, $form($old));
});
$t->check(
    'the job is not stored: 500 and no audit row: ' . json_encode($got),
    500 === $got[0] && $before === $world() && [] === $audits()
);
list($status, $body) = $page('changeenginePost', FULL, $form($old, ['confirmname' => "  Win11\t"]));
$view = $rig->call('view');
$t->check(
    'the host is in the scope, and the name has spaces around it: 202 and the job: ' . json_encode([$status, $body]),
    202 === $status && $view === ($body['job'] ?? null) && 'queued' === $view['state'] && 'Change Imaging Engine' === ($body['title'] ?? '')
        && 'FOG deletes the files of this image now. The page shows the progress.' === ($body['msg'] ?? '')
);
$t->check('the image cannot be used, and its files are still there', '2' === $rig->image()['imageDataState'] && $rig->has('n1/win11/d1p1.img'));
$asked = 'image.engine.delete.requested allowed image.delete: partclone to wim';
$t->check('one audit row says so: ' . json_encode($audits()), [$asked] === $audits());
$after = $world();
$got = $page('changeenginePost', FULL, $form($old));
$t->check(
    'a second click is a 409, with one job and one audit row: ' . json_encode($got),
    409 === $got[0] && $after === $world() && 1 === count($after['imageEngineJobs']) && [$asked] === $audits()
);
// A stored name with spaces around it is the same rule.
$seed();
$rig->sql("UPDATE `images` SET `imageName` = ' Win 11 <b>' WHERE `imageID` = 1");
$got = $page('changeenginePost', FULL, $form($token(), ['confirmname' => 'Win 11 <b>']));
$t->check('both names are trimmed: ' . json_encode($got), 202 === $got[0]);
// The way of today still works with the permission to delete.
$seed(false);
$got = $page('changeenginePost', FULL, ['deletedata' => null] + $form($token()));
$t->check(
    'an image with no data changes at once: ' . json_encode($got),
    200 === $got[0] && 'wim' === $rig->image()['imageEngine'] && ['image.engine.changed allowed image.edit: partclone to wim'] === $audits()
);

// ------------------------------------------------------------ 6. retry

$seed();
$t->check('no job: the retry is a 409', $refused(409, 'This change is not stopped.') === $page('retryenginePost', FULL) && [] === $audits());
$job($stopped);
$before = $world();
$got = $page('retryenginePost', REMOVER);
$t->check('image.delete without image.edit: 403: ' . json_encode($got), $forbidden === $got && $before === $world() && [] === $audits());
$got = $page('retryenginePost', EDITOR);
$t->check('image.edit without image.delete: 403: ' . json_encode($got), $forbidden === $got && $before === $world() && [] === $audits());
$hidden = $refused(409, 'This image has data on a storage node that you cannot see. Ask an administrator.');
$got = $page('retryenginePost', array_diff(FULL, ['storagenode.view']));
$t->check('the files are on a node that the user may not see: 409: ' . json_encode($got), $hidden === $got && $before === $world() && [] === $audits());
IejScope::$deny = ['storagenode' => [1]];
$got = $page('retryenginePost', FULL);
$t->check('the node is outside the scope of the user: 409: ' . json_encode($got), $hidden === $got && $before === $world() && [] === $audits());
IejScope::$deny = [];
// The place of node 1 is the place of another node now.
$job($stopped);
$rig->sql("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.0.0.77' WHERE `ngmID` = 1");
$rig->addNode(9, 1, 0, 1);
$rig->sql("UPDATE `nfsGroupMembers` SET `ngmHostname` = '10.0.0.1', `ngmRootPath` = '$root/n1', `ngmFTPPath` = '$root/n1' WHERE `ngmID` = 9");
$with = $world();
IejScope::$deny = ['storagenode' => [9]];
$got = $page('retryenginePost', FULL);
$t->check('a hidden node has the place now: 409: ' . json_encode($got), $hidden === $got && $with === $world() && [] === $audits());
IejScope::$deny = ['storagenode' => [1]];
$got = $page('retryenginePost', FULL);
$t->check('only the old node of the place is hidden: 202: ' . json_encode($got), 202 === $got[0]);
$job($stopped);
$rig->sql('DELETE FROM `nfsGroupMembers` WHERE `ngmID` = 1');
IejScope::$deny = ['storagenode' => [1]];
$got = $page('retryenginePost', FULL);
$t->check('the node of the place is gone: 202: ' . json_encode($got), 202 === $got[0]);
$job($stopped);
IejScope::$deny = [];
$rig->archive(2, 3);
$with = $world();
IejScope::$deny = ['storagenode' => [3]];
$got = $page('retryenginePost', FULL);
$t->check('a generation on a hidden node: 409: ' . json_encode($got), $hidden === $got && $with === $world() && [] === $audits());
IejScope::$deny = [];
$job($stopped);
$before = $world();
$sites(20);
$got = $page('retryenginePost', FULL);
$t->check(
    'a host outside the scope uses the image: 409: ' . json_encode($got),
    $refused(409, '1 host outside your sites uses this image.') === $got && $before === $world() && [] === $audits()
);
$rig->sql('UPDATE `siteHostMembers` SET `shmSiteID` = 10');
$got = $rig->failing('UPDATE', 'imageEngineJobs', '1', static function () use ($page) {
    return $page('retryenginePost', FULL);
});
$t->check('the retry is not stored: 500 and no audit row: ' . json_encode($got), 500 === $got[0] && $before === $world() && [] === $audits());
list($status, $body) = $page('retryenginePost', FULL);
$t->check(
    'a retry of a stopped job is a 202 with the job: ' . json_encode([$status, $body]),
    202 === $status && $rig->call('view') === ($body['job'] ?? null) && 'queued' === $body['job']['state'] && [] === IejSsh::$hosts
        && ['Partclone', 'WIM (WinPE)'] === [$body['fromName'] ?? '', $body['toName'] ?? ''] && '' !== ($body['msg'] ?? '')
);
$retried = 'image.engine.delete.retried allowed image.delete: partclone to wim, files deleted';
$t->check('one audit row says so: ' . json_encode($audits()), [$retried] === $audits());
$got = $page('retryenginePost', FULL);
$t->check('a second click is a 409, with no other row: ' . json_encode($got), $refused(409, 'This change is not stopped.') === $got && [$retried] === $audits());

// ------------------------------------------------------------ 7. cancel

$notChanging = $refused(409, 'The imaging engine of this image is not being changed.');
$seed();
$t->check('no job: the cancel is a 409', $notChanging === $page('cancelenginePost', EDITOR) && [] === $audits());
foreach ([
    'before the first delete' => ['', false, '0', 'The change is canceled. The image is as it was. Its boot PINs stay revoked.'],
    'after the first delete' => [$stopped, true, '1', 'The change is canceled. Files were deleted already, so capture the image again before you deploy it.'],
] as $what => list($set, $deleted, $state, $says)) {
    $job($set);
    $before = $world();
    $got = $rig->busy(static function () use ($page) {
        return $page('cancelenginePost', EDITOR);
    });
    $t->check("$what, while a delete runs: 409: " . json_encode($got), $refused(409, $isBusy) === $got && $before === $world() && [] === $audits());
    $got = $rig->failing('DELETE', 'imageEngineJobs', '1', static function () use ($page) {
        return $page('cancelenginePost', EDITOR);
    });
    $t->check("$what, not stored: 500 and no audit row: " . json_encode($got), 500 === $got[0] && $before === $world() && [] === $audits());
    // image.edit is enough, also for a job that another user started.
    list($status, $body) = $page('cancelenginePost', EDITOR);
    $t->check(
        "$what: 200 and its message: " . json_encode([$status, $body]),
        200 === $status && $says === ($body['msg'] ?? '') && 'Change Imaging Engine' === ($body['title'] ?? '')
            && $deleted === ($body['deleted'] ?? null)
    );
    $image = $rig->image();
    $t->check("$what: the engine stays, and the state is $state", ['partclone', $state] === [$image['imageEngine'], $image['imageDataState']] && null === $rig->job());
    $row = 'image.engine.delete.canceled allowed image.edit: partclone to wim' . ($deleted ? ', files deleted' : '');
    $t->check("$what: one audit row: " . json_encode($audits()), [$row] === $audits());
    $got = $page('cancelenginePost', EDITOR);
    $t->check("$what: a second click is a 409, with no other row: " . json_encode($got), $notChanging === $got && [$row] === $audits());
}
$seed();
$rig->sql("UPDATE `images` SET `imageDataState` = 2, `imageEngine` = 'wim' WHERE `imageID` = 1");
$got = $page('cancelenginePost', EDITOR);
$t->check(
    'a change with no record: the cancel ends it, and its row names both engines: ' . json_encode([$got, $audits()]),
    200 === $got[0] && ['image.engine.delete.canceled allowed image.edit: wim to partclone, files deleted'] === $audits()
);

// ------------------------------------------------------------ 8. status

$seed();
$t->check('no job: 200 and null', [200, ['job' => null]] === $page('enginestatusPost', VIEWER));
$job($stopped);
$before = $world();
list($status, $body) = $page('enginestatusPost', EDITOR);
$t->check(
    'a job: 200 and what view() says, with no SSH session: ' . json_encode([$status, $body]),
    200 === $status && $rig->call('view') === ($body['job'] ?? null) && [] === IejSsh::$hosts
        && ['Partclone', 'WIM (WinPE)'] === [$body['fromName'] ?? '', $body['toName'] ?? '']
        && '' !== ($body['created'] ?? '') && '' !== ($body['updated'] ?? '')
        && false !== strpos($body['job']['message'], "$root/n1/win11") && false !== strpos($body['job']['message'], 'node1')
);
$t->check('and no text for a toast', [] === array_intersect_key($body, ['title' => 1, 'msg' => 1, 'error' => 1, 'info' => 1, 'warning' => 1]));
$names = static function (string $text) use ($root): bool {
    return false !== strpos($text, 'node1') || false !== strpos($text, $root);
};
$hidden = (string)json_encode($page('enginestatusPost', VIEWER), JSON_UNESCAPED_SLASHES);
$t->check("a user who may not see the node gets no name and no path: $hidden", !$names($hidden) && false !== strpos($hidden, 'cannot see'));
IejScope::$deny = ['storagenode' => [1]];
$hidden = (string)json_encode($page('enginestatusPost', FULL), JSON_UNESCAPED_SLASHES);
$t->check("nor does a user of another site: $hidden", !$names($hidden) && false !== strpos($hidden, 'cannot see'));
$t->check('the status changes nothing', $before === $world() && [] === $audits());

// ------------------------------------------------------------ 9. the card

$render = static function (array $can) use ($rig): string {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $rig->may(...$can);
    SiteScope::forgetCaches();
    return efdRender(IejEditPage::class, 'image');
};
$text = static function (\DOMDocument $doc, string $id): ?string {
    $element = $doc->getElementById($id);
    return null === $element ? null : trim($element->textContent);
};
$classes = static function (?\DOMElement $element): array {
    return null === $element ? [] : preg_split('/\s+/', trim($element->getAttribute('class')));
};
$inForm = static function (\DOMElement $element): bool {
    for ($up = $element->parentNode; $up instanceof \DOMElement; $up = $up->parentNode) {
        if ('form' === $up->nodeName) {
            return true;
        }
    }
    return false;
};
$users = [
    'viewer' => [VIEWER, false, false], 'editor' => [EDITOR, true, false], 'remover' => [REMOVER, false, false], 'full' => [FULL, true, true]
];
foreach ([
    ['queued', 'Waiting to start'], ['files', 'Deleting files'], ['archives', 'Deleting archived generations'],
    ['settling', 'Last check'], ['failed', 'Stopped'],
] as list($state, $step)) {
    $started = 'queued' !== $state;
    $job("`iejState` = '$state', `iejCreatedBy` = '<b>al</b> {time}', `iejCreated` = '2030-01-02 03:04:05', `iejUpdated` = '2031-02-03 04:05:06'"
        . ($started ? ", `iejStarted` = '2030-01-02 04:04:05'" : ''));
    foreach ($users as $who => list($can, $mayCancel, $mayRetry)) {
        $html = $render($can);
        $doc = efdParse($html);
        $card = $doc->getElementById('image-engine-job');
        if (!$t->check("$state, $who: the card is there", null !== $card)) {
            continue;
        }
        list(, $said) = $page('enginestatusPost', $can);
        $t->check(
            "$state, $who: it is red when it needs help: " . $card->getAttribute('class'),
            ['alert', 'failed' === $state ? 'alert-danger' : 'alert-warning'] === $classes($card)
        );
        $t->check(
            "$state, $who: its texts: " . json_encode($card->textContent),
            'Imaging engine change: Partclone to WIM (WinPE)' === $text($doc, 'image-engine-job-title')
                && $step === $text($doc, 'image-engine-job-step')
                && $said['job']['message'] === $text($doc, 'image-engine-job-message')
                && 'Started by <b>al</b> {time}, ' . $said['created'] === $text($doc, 'image-engine-job-by')
                && 'Last change: ' . $said['updated'] === $text($doc, 'image-engine-job-updated')
                && false !== strpos($said['created'], '2030') && false !== strpos($said['updated'], '2031')
        );
        $t->check("$state, $who: a user name is text", 0 === $card->getElementsByTagName('b')->length);
        $t->check("$state, $who: it says if files can be gone", ($started ? '1' : '0') === $card->getAttribute('data-started'));
        $cancel = $doc->getElementById('image-engine-job-cancel');
        $retry = $doc->getElementById('image-engine-job-retry');
        $t->check(
            "$state, $who: Cancel is there for image.edit",
            $mayCancel === (null !== $cancel)
                && (!$mayCancel || (['btn', 'btn-danger', 'float-start'] === $classes($cancel) && 'Cancel change' === trim($cancel->textContent)))
        );
        // A job can stop while the page is open, so the button is hidden.
        $t->check(
            "$state, $who: Retry is there for image.edit and image.delete, and shows for a stopped job",
            $mayRetry === (null !== $retry)
                && (!$mayRetry || (array_merge(['btn', 'btn-primary', 'float-end'], 'failed' === $state ? [] : ['d-none']) === $classes($retry)
                && 'Retry' === trim($retry->textContent)))
        );
        $t->check(
            "$state, $who: no other button, no banner, no Change engine",
            (int)$mayCancel + (int)$mayRetry === $card->getElementsByTagName('button')->length
                && null === $doc->getElementById('image-no-data') && null === $doc->getElementById('image-engine-change')
                && null === $doc->getElementById('image-engine-modal')
        );
        $t->check(
            "$state, $who: the card is above the General form",
            !$inForm($card) && strpos($html, 'id="image-engine-job"') < strrpos(substr($html, 0, (int)strpos($html, 'tab=image-general')), '<form')
        );
    }
}
$i18n = (array)json_decode($doc->getElementById('image-engine-job')->getAttribute('data-i18n'), true);
$t->check('the questions of the card: ' . json_encode($i18n), [
    'Cancel the change? No file is deleted yet, so the image stays as it is.',
    'Cancel the change? FOG deleted files already. The image keeps its engine, and you must capture it again.',
    'Retry? FOG deletes the files that are still in the folders confirmed at the start, also files that came back.'
] === [$i18n['cancel'] ?? '', $i18n['cancelStarted'] ?? '', $i18n['retry'] ?? '']);
$job(str_replace('/n1/win11', '/n1/<b>win11<\\/b>', $stopped));
$card = efdParse($render(FULL))->getElementById('image-engine-job');
$t->check(
    'a folder name in the message is text: ' . json_encode($card->textContent),
    false !== strpos($card->textContent, '/n1/<b>win11</b>') && 0 === $card->getElementsByTagName('b')->length
);
$job($stopped);
$html = (string)$text(efdParse($render(VIEWER)), 'image-engine-job');
$t->check("the card names no hidden node: $html", !$names($html) && false !== strpos($html, 'cannot see'));
$seed();
$rig->sql('UPDATE `images` SET `imageDataState` = 2 WHERE `imageID` = 1');
$doc = efdParse($render(FULL));
$t->check(
    'a change with no record has a card with Cancel only, and no empty times',
    'Stopped' === $text($doc, 'image-engine-job-step') && '' === $text($doc, 'image-engine-job-by') && '' === $text($doc, 'image-engine-job-updated')
        && null !== $doc->getElementById('image-engine-job-cancel') && in_array('d-none', $classes($doc->getElementById('image-engine-job-retry')), true)
        && in_array('alert-danger', $classes($doc->getElementById('image-engine-job')), true)
);

// The whole way: the start on the page, the service, and the page after it.
$seed();
$page('changeenginePost', FULL, $form($token()));
$rig->pass();
$running = $page('enginestatusPost', VIEWER)[1]['job'] ?? [];
$doc = efdParse($render(VIEWER));
$t->check(
    'after the first pass the files are gone, and the card says so: ' . json_encode($running),
    !$rig->has('n1/win11/d1p1.img') && true === ($running['started'] ?? null) && 'settling' === $running['state']
        && 'Last check' === $text($doc, 'image-engine-job-step') && '1' === $doc->getElementById('image-engine-job')->getAttribute('data-started')
);
$rig->settled();
$rig->pass();
$doc = efdParse($render(FULL));
$t->check(
    'at the end the status has no job, and the page has the new engine, the banner and the button',
    [200, ['job' => null]] === $page('enginestatusPost', VIEWER) && null === $doc->getElementById('image-engine-job')
        && 'WIM (WinPE)' === $text($doc, 'engine') && null !== $doc->getElementById('image-no-data')
        && null !== $doc->getElementById('image-engine-change')
);
$t->check('and the audit log has the request and the change: ' . json_encode($audits()), [
    $asked, 'image.engine.changed allowed : partclone to wim, files deleted, requested by field-tester'
] === $audits());

// ------------------------------------------------------------ 10. the dialog

$seed();
$html = $render(EDITOR);
$doc = efdParse($html);
$t->check('no job: no card', null === $doc->getElementById('image-engine-job') && null !== $doc->getElementById('image-engine-change'));
$i18n = (array)json_decode($doc->getElementById('image-engine-text')->getAttribute('data-i18n'), true);
$t->check('the texts of the dialog for an image with data: ' . json_encode($i18n), [
    'Change the imaging engine of {name} from {from} to {to}? FOG first deletes the files of this image. You cannot undo this.',
    'FOG deletes these folders:',
    '{folder} on {node}',
    '{folder} on {node} (this storage node is not in a storage group of the image)',
    'FOG deletes these archived generations: {numbers}',
    [
        'Boot PINs of this image are revoked now, also when you cancel later. Until the change is done, nobody can deploy or capture this image.',
        'FOG does not find files that are still at an older path of this image. Copies on Remote FOG servers are not changed.',
        'Do not copy files into the folder of this image while the change runs. FOG can delete them.',
        'FOG deletes archived generations on a disabled storage node when that node is enabled again.'
    ]
] === array_map(static function (string $key) use ($i18n) {
    return $i18n[$key] ?? null;
}, ['delete', 'folders', 'folder', 'folderOutside', 'generations', 'deleteNotes']));
$t->check('the text for an image with no data is as before', [
    'Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture or import before you can deploy it.',
    'Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture before you can deploy it.'
] === [$i18n['toWim'] ?? '', $i18n['toPartclone'] ?? '']);
$name = $doc->getElementById('image-engine-name');
$label = null;
foreach ($doc->getElementsByTagName('label') as $found) {
    $label = 'image-engine-name' === $found->getAttribute('for') ? trim($found->textContent) : $label;
}
$t->check(
    "the name field is empty, with its label, and hidden at first: $label",
    null !== $name && 'text' === $name->getAttribute('type') && '' === $name->getAttribute('value') && !$inForm($name)
        && 'Type the name of the image' === $label && in_array('d-none', $classes($doc->getElementById('image-engine-confirm')), true)
);
$buttons = [];
foreach ($doc->getElementById('image-engine-modal')->getElementsByTagName('button') as $button) {
    $buttons[$button->getAttribute('id')] = [trim($button->textContent), $button->getAttribute('class'), $button->hasAttribute('disabled')];
}
$t->check('the buttons of the dialog, in this order: ' . json_encode($buttons), [
    'image-engine-cancel' => ['Cancel', 'btn btn-outline-secondary float-start', false],
    'image-engine-send' => ['Change engine', 'btn btn-primary float-end d-none', false],
    'image-engine-delete' => ['Delete files and change engine', 'btn btn-danger float-end d-none', true]
] === $buttons);

// ------------------------------------------------------------ 11. the session

// The three that write keep the session open: their audit rows say how the
// user signed in.
$keep = $_SESSION;
$store = "$root.sessions";
mkdir($store, 0700);
session_save_path($store);
$isOpen = static function (): bool {
    return PHP_SESSION_ACTIVE === session_status();
};
foreach ([
    'changeengine' => $seed,
    'retryengine' => static function () use ($job, $stopped) {
        $job($stopped);
    },
    'cancelengine' => $job
] as $sub => $setup) {
    $setup();
    $post = $form('changeengine' === $sub ? $token() : '');
    @session_start(['use_cookies' => 0, 'cache_limiter' => '']);
    $_SESSION = ['FOG_AUTH_SOURCE' => 'local'] + $keep;
    $wasOpen = $isOpen();
    list($status) = $page($sub . 'Post', FULL, $post);
    $t->check("$sub: the session is open to the end", $wasOpen && $isOpen());
    $got = array_column($rig->audits(), 3);
    $t->check("$sub: the audit row has the sign-in source: " . json_encode([$status, $got]), $status < 300 && ['local'] === $got);
}
// The preview frees it: a storage node can answer late.
$seed();
$wasOpen = $isOpen();
$page('enginepreviewPost', FULL);
$t->check('the preview frees the session', $wasOpen && !$isOpen() && [] !== IejSsh::$hosts);
@session_start(['use_cookies' => 0, 'cache_limiter' => '']);
session_destroy();
$_SESSION = $keep;
widRemove($store);

$t->finish();
