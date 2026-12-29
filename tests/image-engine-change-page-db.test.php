<?php
/**
 * The image page of the imaging engine change (#3690).
 *
 * THE RISK. The change opens SSH sessions and stores a new engine. A user
 * without image.edit, or outside the scope of the image, must get neither.
 * The answer must not name a storage node or a schedule that the user may
 * not see.
 *
 * Runs the real ImageManagement page, ImageEngineChange, Authorization and
 * CSRF check. Only the SSH session and the request are doubles.
 *
 *  1. Both subs need image.edit. The real page gate refuses image.view.
 *  2. A GET, or a POST with no or a wrong CSRF token, changes nothing.
 *  3. An image outside the scope is a missing image. No SSH connect happens.
 *  4. The preview and the change: their answers, rows and audit row.
 *  5. The edit page: the button, the dialog and the banner.
 *  6. The names of storage nodes and schedules that the user may not see.
 *
 * Needs FOG_TEST_DSN (and FOG_TEST_USER / FOG_TEST_PASS); skips without it.
 * Its scratch database is per run: efdBoot() names it with getmypid().
 *
 * Usage: FOG_TEST_DSN='mysql:host=127.0.0.1;port=3306' php tests/image-engine-change-page-db.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

if (!getenv('FOG_TEST_DSN')) {
    echo "SKIP image engine change page DB: FOG_TEST_DSN not set\n";
    exit(0);
}

require_once __DIR__ . '/lib/edit-field-db.php';

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\Image;
use FOG\Util\ImagingEngine;

/**
 * Puts the SSH double in place, for a node that is this host.
 *
 * @return void
 */
function enpRig()
{
    require_once __DIR__ . '/lib/wim-import-ssh.php';
    /** sftpConnect() opens SFTP, which the local disk does not need. */
    class EnpSsh extends WidSsh
    {
        /** @var int the connects while the PHP session was open */
        public static $inSession = 0;

        public function sftp()
        {
        }
        public function connect($host = '', $port = 0, $autologin = true, $connectmethod = 'ssh2_connect')
        {
            self::$inSession += PHP_SESSION_ACTIVE === session_status() ? 1 : 0;
            return parent::connect($host, $port, $autologin, $connectmethod);
        }
    }
    FogTestHarness::setStatic('FOGBase', 'FOGSSH', new EnpSsh());
    // The node is this host, so no probe asks if it is up.
    FogTestHarness::setStatic('FOGBase', 'ips', ['127.0.0.1']);
}

/**
 * A request in another process, because the real gates end it with exit().
 *
 *   --gate <database> <sub> <permission,permission>
 *   --csrf <database> <sub> <none|wrong|right> <base64 of the POST as JSON>
 */
$mode = $argv[1] ?? '';
if ('--gate' === $mode || '--csrf' === $mode) {
    FogTestHarness::boot('edit-field-enginepage-db');
    error_reporting(E_ERROR | E_PARSE);
    ini_set('error_log', '/dev/null');
    $link = new \PDO(
        rtrim(preg_replace('/;?dbname=[^;]*/i', '', (string)getenv('FOG_TEST_DSN')), ';') . ';dbname=' . $argv[2],
        false === getenv('FOG_TEST_USER') ? 'root' : getenv('FOG_TEST_USER'),
        false === getenv('FOG_TEST_PASS') ? '' : getenv('FOG_TEST_PASS'),
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true]
    );
    efdBind($link, $argv[2]);
    enpRig();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    register_shutdown_function(static function () {
        echo "\nstatus=", (int)http_response_code(), ' connects=', WidSsh::$connects, "\n";
    });
    if ('--gate' === $mode) {
        FogTestHarness::setStatic('Authorization', '_permCache', [1 => explode(',', $argv[4])]);
        FogTestHarness::setStatic('FOGBase', 'ajax', true);
        Authorization::requirePagePermission('image', $argv[3]);
        echo 'passed';
        exit(0);
    }
    /** The real page with the real checkAuthAndCSRF(). */
    class EnpRealGatePage extends \FOG\Pages\ImageManagement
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
    $_SESSION['_csrf_token'] = 'enp-token';
    if ('none' !== $argv[4]) {
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'right' === $argv[4] ? 'enp-token' : 'another-token';
    }
    $GLOBALS['filter_input_fixture'][INPUT_POST] = json_decode(base64_decode($argv[5]), true);
    (new EnpRealGatePage())->{$argv[3] . 'Post'}();
    exit(0);
}

$pdo = efdBoot('enginepage');
$t = new FogChecks();
error_reporting(E_ERROR | E_PARSE);
enpRig();
$database = $pdo->query('SELECT DATABASE()')->fetchColumn();
// The fixture rows give only the columns that matter here.
$pdo->exec("SET SESSION sql_mode = ''");

/** The real image page. Only the answer is caught. */
class EnpPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;

    public function __construct()
    {
    }
}

/** The same page with its constructor, to render the whole edit page. */
class EnpEditPage extends \FOG\Pages\ImageManagement
{
    use EfdPageStub;
}

$root = tempnam(sys_get_temp_dir(), 'enp');
unlink($root);
mkdir($root);
ini_set('error_log', "$root.log");
register_shutdown_function(static function () use ($root) {
    if (function_exists('widRemove')) {
        widRemove($root);
        widRemove("$root.log");
    }
});

/** A listener as a site plugin has it. */
class EnpScope
{
    /** @var array<string, int[]> node => the refused IDs */
    public static $deny = [];
}
FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
    'OBJECT_SCOPE_CHECK',
    static function ($arguments) {
        if (in_array((int)$arguments['id'], EnpScope::$deny[$arguments['node']] ?? [], true)) {
            $arguments['allowed'] = false;
        }
    }
);

$pdo->exec("INSERT INTO `nfsGroups` (`ngID`, `ngName`) VALUES (1, 'g1')");
$pdo->exec("INSERT INTO `os` (`osID`, `osName`) VALUES (1, 'Windows 11')");
$pdo->exec("INSERT INTO `imageTypes` (`imageTypeID`, `imageTypeName`, `imageTypeValue`) VALUES (1, 'Single Disk', 'n')");
$pdo->exec(
    'INSERT INTO `imagePartitionTypes` (`imagePartitionTypeID`, `imagePartitionTypeName`, `imagePartitionTypeValue`)'
    . " VALUES (1, 'Everything', 'all')"
);
$pdo->exec(
    'INSERT INTO `taskTypes` (`ttID`, `ttName`, `ttIcon`, `ttKernelArgs`) VALUES'
    . " (1, 'Deploy', 'x', 'type=down'), (2, 'Capture', 'x', 'type=up'), (8, 'Multicast', 'x', 'type=down mc=yes'),"
    . " (15, 'Deploy Debug', 'x', 'type=down mode=debug'), (18, 'Fast Wipe', 'x', 'mode=wipe')"
);

/**
 * The storage nodes: ID => [name, enabled, folder below $root, has .mntcheck].
 */
$setNodes = static function (array $nodes) use ($pdo, $root) {
    $pdo->exec('DELETE FROM `nfsGroupMembers`');
    $add = $pdo->prepare(
        'INSERT INTO `nfsGroupMembers` (`ngmID`, `ngmMemberName`, `ngmGroupID`, `ngmIsMasterNode`, `ngmRootPath`,'
        . ' `ngmFTPPath`, `ngmIsEnabled`, `ngmMaxClients`, `ngmHostname`, `ngmUser`, `ngmPass`)'
        . " VALUES (?, ?, 1, ?, ?, ?, ?, 10, '127.0.0.1', 'u', 'p')"
    );
    foreach ($nodes as $id => list($name, $enabled, $folder, $mounted)) {
        $path = "$root/$folder";
        if (!is_dir($path)) {
            mkdir($path);
        }
        if ($mounted) {
            touch("$path/.mntcheck");
        }
        $add->execute([$id, $name, 1 === $id ? '1' : '0', $path, $path, $enabled ? '1' : '0']);
    }
};
// Image 1 is a Partclone image that was never captured.
$seed = static function (string $name = 'Win11', int $state = 0, string $engine = 'partclone') use ($pdo, $root, $setNodes) {
    foreach (array_diff(scandir($root), ['.', '..']) as $entry) {
        widRemove("$root/$entry");
    }
    foreach (['images', 'imageGroupAssoc', 'auditLog', 'scheduledTasks', 'hosts', 'groups', 'groupMembers'] as $table) {
        $pdo->exec("DELETE FROM `$table`");
    }
    $pdo->prepare(
        'INSERT INTO `images` (`imageID`, `imageName`, `imagePath`, `imageTypeID`, `imagePartitionTypeID`, `imageOSID`,'
        . ' `imageEngine`, `imageGeneration`, `imageDataState`, `imageEnabled`) VALUES (1, ?, ?, 1, 1, 1, ?, 4, ?, 1)'
    )->execute([$name, 'win11', $engine, $state]);
    $pdo->exec('INSERT INTO `imageGroupAssoc` (`igaImageID`, `igaStorageGroupID`, `igaPrimary`) VALUES (1, 1, 1)');
    $setNodes([1 => ['node1', true, 'store', true]]);
    EnpScope::$deny = [];
    WidSsh::$fail = '';
    WidSsh::$connects = WidSsh::$open = 0;
};
// A file in the image folder of a node.
$putData = static function (string $store = 'store') use ($root) {
    mkdir("$root/$store/win11");
    file_put_contents("$root/$store/win11/d1p1.img", 'x');
};
$rows = static function () use ($pdo) {
    return $pdo->query('SELECT * FROM `images` ORDER BY `imageID`')->fetchAll(\PDO::FETCH_ASSOC);
};
$stored = static function () use ($pdo) {
    $row = $pdo->query('SELECT `imageEngine`, `imageDataState` FROM `images` WHERE `imageID` = 1')->fetch(\PDO::FETCH_NUM);
    return [$row[0], (int)$row[1]];
};
$audits = static function () use ($pdo) {
    return $pdo->query(
        'SELECT `alType`, `alSubjectType`, `alSubjectID`, `alSubjectLabel`, `alPermission`, `alOutcome`, `alText`'
        . " FROM `auditLog` WHERE `alType` = 'image.engine.changed' ORDER BY `alID`"
    )->fetchAll(\PDO::FETCH_NUM);
};
$allAudits = static function () use ($pdo) {
    return (int)$pdo->query('SELECT COUNT(*) FROM `auditLog`')->fetchColumn();
};
$perms = static function (array $list) {
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => $list]);
    SiteScope::forgetCaches();
};
$editor = ['image.view', 'image.edit'];

// The page subs check CSRF themselves, which EfdPageStub does not reach.
$_SESSION['_csrf_token'] = $_SERVER['HTTP_X_CSRF_TOKEN'] = 'enp-token';
/**
 * One page sub: [status, body]. The posted values are read by the real
 * methods of the page, through filter_input().
 */
$page = static function (string $method, array $post = [], ?array $can = null) use ($perms, $editor) {
    $_SERVER['REQUEST_METHOD'] = 'Post' === substr($method, -4) ? 'POST' : 'GET';
    $GLOBALS['filter_input_fixture'][INPUT_POST] = $post + ['imageid' => '1'];
    $_POST = $post + ['imageid' => '1'];
    $perms($can ?? $editor);
    WidSsh::$connects = 0;
    try {
        (new EnpPage())->{$method}();
    } catch (EfdSent $sent) {
        return [$sent->status, $sent->body];
    }
    return [0, []];
};
$preview = static function (?array $can = null) use ($page) {
    return $page('enginepreviewPost', [], $can);
};
$change = static function ($engine, $token, ?array $can = null) use ($page) {
    return $page('changeenginePost', ['engine' => $engine, 'token' => $token], $can);
};

// ------------------------------------------------------------ 1. permission

$seed();
foreach (['enginepreview', 'changeengine'] as $sub) {
    foreach ([true, false] as $isPost) {
        $got = Authorization::resolvePagePermission('image', $sub, $isPost);
        $t->check("$sub needs image.edit for " . ($isPost ? 'POST' : 'GET') . ": $got", 'image.edit' === $got);
    }
}
$child = static function (array $args) {
    $process = proc_open(
        array_merge([PHP_BINARY, __FILE__], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);
    return $out;
};
foreach (['enginepreview', 'changeengine'] as $sub) {
    $out = $child(['--gate', $database, $sub, 'image.view']);
    $t->check(
        "$sub: the page gate refuses image.view with 403: " . json_encode($out),
        false !== strpos($out, 'status=403 ') && false === strpos($out, 'passed')
            && false !== strpos($out, 'You do not have permission to perform this action.')
    );
    $out = $child(['--gate', $database, $sub, 'image.view,image.edit']);
    $t->check("$sub: the page gate passes image.edit: " . json_encode($out), false !== strpos($out, 'passed'));
}

// ------------------------------------------------------------ 2. GET and CSRF

$seed();
$token = $preview()[1]['token'] ?? '';
$t->check('the fixture image can change: the preview gives a token', 64 === strlen($token));
$before = $rows();
$pdo->exec('DELETE FROM `auditLog`');
foreach (['enginepreview', 'changeengine'] as $sub) {
    list($status, $body) = $page($sub, ['engine' => 'wim', 'token' => $token]);
    $t->check(
        "a GET of $sub is refused: " . json_encode([$status, $body]),
        405 === $status && 'This endpoint only accepts POST.' === ($body['error'] ?? '')
            && 'Change Imaging Engine Failed' === ($body['title'] ?? '') && 0 === WidSsh::$connects
    );
}
$t->check('and a GET changes nothing', $before === $rows() && [] === $audits());

// The POST is valid in all but the CSRF token, so only that check stops it.
$post = base64_encode((string)json_encode(['imageid' => '1', 'engine' => 'wim', 'token' => $token]));
foreach (['enginepreview', 'changeengine'] as $sub) {
    foreach (['none', 'wrong'] as $csrf) {
        $out = $child(['--csrf', $database, $sub, $csrf, $post]);
        $t->check(
            "$sub with CSRF token '$csrf' is 403, with no SSH connect: " . json_encode($out),
            false !== strpos($out, 'Forbidden (invalid CSRF token)') && false !== strpos($out, 'status=403 connects=0')
                && false === strpos($out, 'answer=')
        );
        $t->check("$sub with CSRF token '$csrf' changes nothing, no audit row", $before === $rows() && [] === $audits());
    }
}
// The control: with the right token the same process does the work.
$out = $child(['--csrf', $database, 'enginepreview', 'right', $post]);
$t->check(
    'enginepreview with the right CSRF token answers 200: ' . json_encode(substr($out, 0, 80)),
    false !== strpos($out, 'status=200 ') && false !== strpos($out, '"allowed":true')
);

// ------------------------------------------------------------ 3. scope

foreach (['enginepreviewPost', 'changeenginePost'] as $method) {
    $seed();
    $token = $preview()[1]['token'] ?? '';
    $before = $rows();
    $missing = $page($method, ['imageid' => '999', 'engine' => 'wim', 'token' => $token]);
    $missingConnects = WidSsh::$connects;
    EnpScope::$deny = ['image' => [1]];
    $outside = $page($method, ['engine' => 'wim', 'token' => $token]);
    $t->check(
        "$method: an image outside the scope is 404 No such image.: " . json_encode($outside),
        [404, ['error' => 'No such image.', 'title' => 'Change Imaging Engine Failed']] === $outside
    );
    $t->check("$method: a missing image has the same answer: " . json_encode($missing), $missing === $outside);
    $t->check("$method: neither makes an SSH connect", 0 === $missingConnects && 0 === WidSsh::$connects);
    $t->check("$method: neither changes anything", $before === $rows() && [] === $audits());
    EnpScope::$deny = [];
}

// ------------------------------------------------------------ 4. preview

$htmlName = 'A <b>&amp; "B"</b> \'C\' & D';
$seed($htmlName);
$before = $rows();
$pdo->exec('DELETE FROM `auditLog`');
list($status, $body) = $preview();
$t->check('the preview answers 200: ' . json_encode([$status, $body]), 200 === $status);
$t->check('the preview opens an SSH session, so the connect count can see one', WidSsh::$connects > 0);
$t->check(
    'from, to and their names',
    ['partclone', 'wim', 'Partclone', 'WIM (WinPE)']
        === [$body['from'] ?? null, $body['to'] ?? null, $body['fromName'] ?? null, $body['toName'] ?? null]
);
$t->check('the stored name is plain text, escaped no time: ' . json_encode($body['name'] ?? null), $htmlName === ($body['name'] ?? null));
$t->check(
    'allowed, with a token and no refusal',
    true === ($body['allowed'] ?? null) && 1 === preg_match('/\A[0-9a-f]{64}\z/', (string)($body['token'] ?? ''))
        && [] === ($body['refusals'] ?? null)
);
// $.notifyFromAPI() reads these five.
$toast = ['title' => 1, 'msg' => 1, 'error' => 1, 'info' => 1, 'warning' => 1];
$t->check('no toast text (#3773): ' . json_encode($body), [] === array_intersect_key($body, $toast));
$t->check('the preview changes no row and writes no audit row', $before === $rows() && 0 === $allAudits());
$aboutWinpe = static function (array $body) {
    return count(array_filter($body['warnings'] ?? [], static function ($text) {
        return false !== strpos($text, 'set to "Use for WIM imaging"');
    }));
};
$t->check('no WinPE media: one warning names the setting', 1 === $aboutWinpe($body) && 2 === count($body['warnings']));
$pdo->exec(
    'INSERT INTO `winpeMedia` (`wpmID`, `wpmName`, `wpmBcdSHA256`, `wpmBcdSize`, `wpmSdiSHA256`, `wpmSdiSize`,'
    . ' `wpmWimSHA256`, `wpmWimSize`, `wpmWimImaging`)'
    . " VALUES (1, 'pe', REPEAT('a', 64), 1, REPEAT('b', 64), 1, REPEAT('c', 64), 1, 1)"
);
$body = $preview()[1];
$t->check('with WinPE media: only the HTTPS warning', 0 === $aboutWinpe($body) && 1 === count($body['warnings'] ?? []));
$pdo->exec('DELETE FROM `winpeMedia`');
$seed('Win11', 0, 'wim');
$body = $preview()[1];
$t->check('to Partclone: no WinPE warning', 'partclone' === ($body['to'] ?? '') && 0 === $aboutWinpe($body));

$seed();
$putData();
$before = $rows();
list($status, $body) = $preview();
$t->check(
    'a file in the image folder: 200, not allowed, no token: ' . json_encode([$status, $body]),
    200 === $status && false === ($body['allowed'] ?? null) && '' === ($body['token'] ?? null)
);
$t->check('no toast text beside a refusal', [] === array_intersect_key($body, $toast));
// The second one is for a user with no image.delete (#3643).
$t->check('with one refusal of code data', ['data', 'permission'] === array_column($body['refusals'] ?? [], 'code'));
$t->check('and nothing changed', $before === $rows() && 0 === $allAudits());

// ------------------------------------------------------------ 4. change

$seed();
list($status, $body) = $change('wim', $preview()[1]['token'] ?? '');
$t->check(
    'the change to WIM answers 200 with title and message: ' . json_encode([$status, $body]),
    200 === $status && 'Change Imaging Engine' === ($body['title'] ?? '')
        && 'Imaging engine changed. Capture or import the image before you deploy it.' === ($body['msg'] ?? '')
);
$t->check('it stores wim and state 1: ' . json_encode($stored()), ['wim', 1] === $stored());
$toWim = ['image.engine.changed', 'image', '1', 'Win11', 'image.edit', 'allowed', 'partclone to wim'];
$got = array_map(static function (array $row) {
    return array_map('strval', $row);
}, $audits());
$t->check('it writes one audit row: ' . json_encode($got), [$toWim] === $got);

list($status, $body) = $change('partclone', $preview()[1]['token'] ?? '');
$t->check(
    'the way back answers 200 with its message: ' . json_encode([$status, $body]),
    200 === $status && 'Change Imaging Engine' === ($body['title'] ?? '')
        && 'Imaging engine changed. Capture the image before you deploy it.' === ($body['msg'] ?? '')
);
$t->check('it stores partclone and state 1: ' . json_encode($stored()), ['partclone', 1] === $stored());
$got = $audits();
$t->check(
    'and one more audit row, wim to partclone: ' . json_encode($got),
    2 === count($got) && 'wim to partclone' === $got[1][6]
);

$seed();
$token = $preview()[1]['token'] ?? '';
$before = $rows();
$pdo->exec('DELETE FROM `auditLog`');
$changedText = 'The image or a storage node changed after the preview. Open the preview again.';
$engineText = 'Imaging engine must be partclone or wim.';
foreach ([
    'a wrong token' => ['wim', str_repeat('0', 64), 409, $changedText],
    'an empty token' => ['wim', '', 400, 'Open the preview first.'],
    'the engine WIM' => ['WIM', $token, 400, $engineText],
    'an empty engine' => ['', $token, 400, $engineText],
    // filter_input() answers false for an array.
    'an array as the engine' => [false, $token, 400, $engineText],
    'the same engine' => ['partclone', $token, 409, 'This image already uses this imaging engine. Reload the page.'],
] as $what => list($engine, $sent, $code, $text)) {
    list($status, $body) = $change($engine, $sent);
    $t->check(
        "$what: $code with its text and the failure title: " . json_encode([$status, $body]),
        [$code, ['error' => $text, 'title' => 'Change Imaging Engine Failed']] === [$status, $body]
    );
    $t->check("$what: no audit row and nothing stored", [] === $audits() && $before === $rows());
}
$putData();
list($status, $body) = $change('wim', $token);
$t->check(
    'data that came after the preview: 409 with the failure title: ' . json_encode([$status, $body]),
    409 === $status && 'Change Imaging Engine Failed' === ($body['title'] ?? '')
        // This editor has no storagenode.view.
        && 'This image has data on a storage node that you cannot see. Ask an administrator.' === ($body['error'] ?? '')
        && [] === $audits() && $before === $rows()
);

// A node that answers late must not hold the session, or every other page of
// this user waits for it.
$keep = $_SESSION;
$store = "$root.sessions";
mkdir($store, 0700);
session_save_path($store);
$inSession = static function (callable $post) use ($keep): array {
    @session_start(['use_cookies' => 0, 'cache_limiter' => '']);
    $_SESSION = ['FOG_AUTH_SOURCE' => 'local'] + $keep;
    $started = PHP_SESSION_ACTIVE === session_status();
    EnpSsh::$inSession = 0;
    list($status) = $post();
    return [$started, $status, WidSsh::connected(), EnpSsh::$inSession];
};
$seed();
$got = $inSession($preview);
$t->check('the preview frees the session before it opens SSH: ' . json_encode($got), [true, 200, true, 0] === $got);
// The change keeps the session: its audit rows say how the user signed in.
$token = $preview()[1]['token'] ?? '';
$pdo->exec(
    'INSERT INTO `bootPins` (`bpHash`, `bpScope`, `bpTargetID`, `bpCreatedBy`, `bpExpires`, `bpRevoked`)'
    . " VALUES ('h1', 'image', 1, 1, '2099-01-01 00:00:00', 0)"
);
$pdo->exec('DELETE FROM `auditLog`');
list($started, $status) = $inSession(static function () use ($change, $token) {
    return $change('wim', $token);
});
$got = $pdo->query('SELECT `alType`, `alAuthSource` FROM `auditLog` ORDER BY `alID`')->fetchAll(\PDO::FETCH_NUM);
$t->check(
    'each audit row of the change has the sign-in source: ' . json_encode([$started, $status, $got]),
    $started && 200 === $status && [['bootpin.revoked', 'local'], ['image.engine.changed', 'local']] === $got
);
$pdo->exec('DELETE FROM `bootPins`');
session_destroy();
$_SESSION = $keep;
widRemove($store);

// ------------------------------------------------------------ 5. the edit page

$render = static function (array $can) use ($perms) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $perms($can);
    return efdRender(EnpEditPage::class, 'image');
};
// Where the General tab form starts and ends in the markup.
$formAt = static function (string $html) {
    $tab = strpos($html, 'tab=image-general');
    if (false === $tab) {
        return [false, false];
    }
    return [strrpos(substr($html, 0, $tab), '<form'), strpos($html, '</form>', $tab)];
};
$handlers = static function (\DOMElement $root) {
    $found = [];
    $all = array_merge([$root], iterator_to_array($root->getElementsByTagName('*')));
    foreach ($all as $element) {
        foreach ($element->attributes as $attribute) {
            if (0 === stripos($attribute->name, 'on')) {
                $found[] = $attribute->name;
            }
        }
    }
    return $found;
};
$classes = static function (\DOMElement $element) {
    return preg_split('/\s+/', trim($element->getAttribute('class')));
};

$seed();
$html = $render($editor);
$doc = efdParse($html);
$button = $doc->getElementById('image-engine-change');
$t->check('an editor has the button', null !== $button);
if (null !== $button) {
    $t->check(
        'the button says Change engine, class btn btn-secondary btn-sm, type button',
        'Change engine' === trim($button->textContent) && 'btn btn-secondary btn-sm' === $button->getAttribute('class')
            && 'button' === $button->getAttribute('type')
    );
    $t->check('the button has no inline handler', [] === $handlers($button));
}
$modal = $doc->getElementById('image-engine-modal');
$t->check('an editor has the dialog', null !== $modal);
list($formStart, $formEnd) = $formAt($html);
$modalAt = strpos($html, 'id="image-engine-modal"');
$t->check(
    'the dialog comes after the form of the General tab',
    false !== $formStart && false !== $formEnd && false !== $modalAt && $modalAt > $formEnd
);
if (null !== $modal) {
    $inForm = false;
    for ($up = $modal->parentNode; $up instanceof \DOMElement; $up = $up->parentNode) {
        $inForm = $inForm || 'form' === $up->nodeName;
    }
    $t->check('the dialog is in no form', !$inForm);
    $t->check('the dialog has no inline handler', [] === $handlers($modal));
    $send = $doc->getElementById('image-engine-send');
    $t->check('the send button is hidden at first', null !== $send && in_array('d-none', $classes($send), true));
}
$i18n = $doc->getElementById('image-engine-text');
$i18n = null === $i18n ? [] : (array)json_decode($i18n->getAttribute('data-i18n'), true);
$t->check(
    'the dialog says what happens to the copies of other FOG servers: ' . json_encode($i18n['reset'] ?? null),
    false !== strpos(
        (string)($i18n['reset'] ?? ''),
        'stops the copies of this image that other FOG servers make now.'
    )
);
$t->check('state 0 has no banner', null === $doc->getElementById('image-no-data'));

$html = $render(['image.view']);
$doc = efdParse($html);
$t->check('the page renders for a viewer', false !== strpos($html, 'tab=image-general'));
$t->check(
    'a viewer has no button and no dialog',
    null === $doc->getElementById('image-engine-change') && null === $doc->getElementById('image-engine-modal')
);

foreach ([
    'state 1, Partclone' => [1, 'partclone', 'This image has no data. Capture it before you deploy it. For files that you copied by hand, make a new image with this path.'],
    'state 1, WIM' => [1, 'wim', 'This image has no data. Capture or import it before you deploy it.'],
] as $what => list($state, $engine, $text)) {
    $seed('Win11', $state, $engine);
    foreach (['editor' => $editor, 'viewer' => ['image.view']] as $who => $can) {
        $html = $render($can);
        // As \Initiator::e() writes it.
        $banner = '<div class="alert alert-warning" id="image-no-data">'
            . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false) . '</div>';
        $at = strpos($html, $banner);
        list($formStart) = $formAt($html);
        $t->check("$what, $who: the banner is there, before the form", false !== $at && false !== $formStart && $at < $formStart);
    }
    $t->check("$what: the banner text is the rule of ImagingEngine", $text === ImagingEngine::dataRefusal(new Image(1), false));
}
$seed('Win11', 2);
$t->check(
    'state 2 has the card of tests/image-engine-job-page-db.test.php, and no banner',
    null === efdParse($render($editor))->getElementById('image-no-data')
);

// ------------------------------------------------------------ 6. node names

$hidden = 'a storage node that you cannot see';
$hiddenData = 'This image has data on a storage node that you cannot see. Ask an administrator.';
$hiddenUnknown = 'FOG cannot check a storage node that you cannot see. Ask an administrator.';
$seed();
$setNodes([
    1 => ['secretdata1', true, 'store', true],
    2 => ['secretdata2', true, 'store2', true],
    3 => ['secretmount1', true, 'nomount', false],
    4 => ['secretmount2', true, 'nomount2', false],
    5 => ['secretoff1', false, 'off1', true],
    6 => ['secretoff2', false, 'off2', true],
]);
$putData();
$putData('store2');
$names = ['secretdata1', 'secretdata2', 'secretmount1', 'secretmount2', 'secretoff1', 'secretoff2'];
$leaks = static function (array $body) use ($names, $root) {
    $json = (string)json_encode($body, JSON_UNESCAPED_SLASHES);
    return array_values(array_filter(array_merge($names, [$root]), static function ($secret) use ($json) {
        return false !== strpos($json, $secret);
    }));
};
$texts = static function (array $body) {
    $texts = array_column($body['refusals'] ?? [], 'text');
    sort($texts);
    return $texts;
};
$generic = [$hiddenUnknown, $hiddenData];
sort($generic);

list($status, $body) = $preview();
$t->check('no storagenode.view: 200, not allowed', 200 === $status && false === ($body['allowed'] ?? null));
$t->check('each generic text shows once: ' . json_encode($texts($body)), $generic === $texts($body));
$t->check('notChecked names the hidden nodes once: ' . json_encode($body['notChecked'] ?? null), [$hidden] === ($body['notChecked'] ?? null));
$t->check('the answer has no node name and no folder: ' . json_encode($leaks($body)), [] === $leaks($body));
list($status, $body) = $change('wim', str_repeat('0', 64));
$t->check(
    'the refused change has no node name and no folder: ' . json_encode([$status, $body]),
    409 === $status && [] === $leaks($body)
);

$seer = array_merge($editor, ['storagenode.view']);
list($status, $body) = $preview($seer);
$joined = implode("\n", $texts($body));
$t->check(
    'with storagenode.view the refusals name the nodes and folders: ' . json_encode($texts($body)),
    false !== strpos($joined, 'secretdata1') && false !== strpos($joined, 'secretdata2')
        && false !== strpos($joined, 'secretmount1') && false !== strpos($joined, 'secretmount2')
        && false !== strpos($joined, "$root/store/win11") && false === strpos($joined, 'you cannot see')
);
$t->check(
    'and notChecked names the disabled nodes: ' . json_encode($body['notChecked'] ?? null),
    ['secretoff1', 'secretoff2'] === ($body['notChecked'] ?? null)
);

EnpScope::$deny = ['storagenode' => [1, 2, 3, 4, 5, 6]];
list($status, $body) = $preview($seer);
$t->check(
    'a node outside the scope is not named: ' . json_encode([$texts($body), $body['notChecked'] ?? null]),
    200 === $status && $generic === $texts($body) && [$hidden] === ($body['notChecked'] ?? null) && [] === $leaks($body)
);
// One node in scope and one not: the scope is asked for each node.
EnpScope::$deny = ['storagenode' => [2, 4, 6]];
list($status, $body) = $preview($seer);
$joined = implode("\n", $texts($body));
$t->check(
    'with nodes 2, 4 and 6 out of scope, only 1, 3 and 5 are named: ' . json_encode([$texts($body), $body['notChecked'] ?? null]),
    false !== strpos($joined, 'secretdata1') && false !== strpos($joined, 'secretmount1')
        && false === strpos($joined, 'secretdata2') && false === strpos($joined, 'secretmount2')
        && ['secretoff1', $hidden] === ($body['notChecked'] ?? null)
);
EnpScope::$deny = [];

// ------------------------------------------------------------ 6. schedules

$seed();
$pdo->exec("INSERT INTO `hosts` (`hostID`, `hostName`, `hostImage`) VALUES (1, 'h1', 1)");
$pdo->exec("INSERT INTO `groups` (`groupID`, `groupName`) VALUES (1, 'lab')");
$pdo->exec('INSERT INTO `groupMembers` (`gmHostID`, `gmGroupID`) VALUES (1, 1)');
$add = $pdo->prepare(
    'INSERT INTO `scheduledTasks` (`stName`, `stType`, `stTaskTypeID`, `stIsGroup`, `stGroupHostID`, `stImageID`,'
    . " `stDateTime`, `stActive`) VALUES (?, 'S', ?, ?, 1, ?, 4102444800, '1')"
);
foreach ([
    ['night-deploy', 1, '0', null],
    ['night-capture', 2, '0', null],
    ['night-multicast', 8, '1', 1],
    ['night-debug', 15, '0', null],
    ['night-wipe', 18, '0', null],
] as $schedule) {
    $add->execute($schedule);
}
$scheduled = static function (array $body) {
    $list = $body['schedules'] ?? null;
    if (is_array($list)) {
        sort($list);
    }
    return $list;
};
list($status, $body) = $preview(array_merge($editor, ['task.view']));
$t->check(
    'with task.view the multicast and debug schedules are named: ' . json_encode([$status, $body]),
    200 === $status && ['night-debug', 'night-multicast'] === $scheduled($body)
);
list($status, $body) = $preview();
$t->check(
    'without task.view no schedule is named: ' . json_encode($body['schedules'] ?? null),
    200 === $status && [] === $scheduled($body) && false === strpos((string)json_encode($body), 'night-')
);
EnpScope::$deny = ['host' => [1]];
list($status, $body) = $preview(array_merge($editor, ['task.view']));
$t->check(
    'a schedule of a host outside the scope is not named: ' . json_encode($body['schedules'] ?? null),
    ['night-multicast'] === $scheduled($body)
);
EnpScope::$deny = ['group' => [1]];
list($status, $body) = $preview(array_merge($editor, ['task.view']));
$t->check(
    'a schedule of a group outside the scope is not named: ' . json_encode($body['schedules'] ?? null),
    ['night-debug'] === $scheduled($body)
);
EnpScope::$deny = [];

$t->finish();
