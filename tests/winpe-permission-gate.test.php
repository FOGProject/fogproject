<?php
/**
 * Who may use the WinPE Boot Media page (#2914).
 *
 * THE RISK. A holder of the winpe node uploads files that a client boots with
 * no login. A sub missing from Authorization::SUB_OVERRIDES falls to the
 * naming convention and could land on a verb a role holds by accident. A node
 * that a schema step seeds would give every existing role the right to
 * upload on upgrade.
 *
 * WHAT THIS PINS.
 *  - the registry names the node `winpe` with view, create, edit and delete,
 *    and the label exists;
 *  - no schema file and no default list names a winpe permission, so no role
 *    gets it on upgrade (only a holder of '*' has it until an administrator
 *    grants it);
 *  - the sub map names every public sub the page adds;
 *  - through the real FOGPageManager::render() and the real permission and
 *    CSRF gates, in a php-cgi child per case: with no winpe permission, and
 *    with the permissions of the neighbor nodes (host.*, ipxe.*,
 *    hardwaremodel.*), every sub is refused with 403 and writes nothing;
 *    with winpe.view alone the reads answer and every write is 403; the
 *    create form and its dialog need winpe.create; a delete needs
 *    winpe.delete;
 *  - Delete selected (#3841) also needs a POST, the CSRF token, and scope on
 *    every ID, and deletes nothing when PHP dropped its body. What it deletes
 *    is in tests/winpe-list-actions-db.test.php;
 *  - the button "Turn on for WIM imaging" (#3670) needs winpe.edit AND
 *    storagenode.edit AND the CSRF token, and a GET of it is 405. The box
 *    needs winpe.view. tests/wim-readiness-button-db.test.php holds the rest;
 *  - the Overview (#3842): its four subs need winpe.view. The ID 0 and an
 *    unknown ID are 404, and the box answers a request with no ID. The box
 *    closes the session, so a slow check does not hold the list of the page.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/winpe-permission-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const WPG_NONE = 51;
const WPG_NEIGHBORS = 52;
const WPG_VIEW = 53;
const WPG_CREATE = 54;
const WPG_EDIT = 55;
const WPG_DELETE = 56;
const WPG_TURN_ON = 57;

/**
 * Child: one case, `<sub>:<user>:<method>:<hidden>:<id>`. The hidden ID is out
 * of scope for the user; 0 is none. The last one is the ID of the request, ''
 * for a request with none. Media 7 exists, and no other.
 *
 * @param string $case the case
 *
 * @return void
 */
function wpgChild($case)
{
    list($sub, $userID, $method, $hidden, $id) = explode(':', $case);
    $isPost = 'POST' === $method;
    FogTestHarness::boot('winpe-permission-gate-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $method);
    FogTestHarness::setStatic('FOGBase', 'post', $isPost);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        WPG_NONE => [],
        WPG_NEIGHBORS => [
            'host.view', 'host.create', 'host.edit', 'host.delete',
            'ipxe.view', 'ipxe.create', 'ipxe.edit', 'ipxe.delete',
            'hardwaremodel.view', 'hardwaremodel.create', 'hardwaremodel.edit', 'hardwaremodel.delete',
            'snapin.view', 'snapin.create', 'snapin.edit', 'snapin.delete',
        ],
        WPG_VIEW => ['winpe.view'],
        WPG_CREATE => ['winpe.view', 'winpe.create'],
        WPG_EDIT => ['winpe.view', 'winpe.edit'],
        WPG_DELETE => ['winpe.view', 'winpe.delete'],
        WPG_TURN_ON => ['winpe.view', 'winpe.edit', 'storagenode.view', 'storagenode.edit'],
    ]);
    if ('edit' === $sub && $isPost) {
        $GLOBALS['tab'] = 'winpe-general';
    }
    $db->responder = function ($sql, $params = []) use ($id) {
        if (false !== strpos($sql, 'FROM `winpeMedia`') && in_array($id, ['', '7'], true)) {
            $row = [
                'wpmID' => 7,
                'wpmName' => 'probe-media',
                'wpmDescription' => '',
            ];
            // The list of the Overview reads rows, a load reads one.
            return false === strpos($sql, 'LIMIT') ? $row : [
                $row + array_fill_keys(
                    ['wpmBcdSHA256', 'wpmBcdSize', 'wpmSdiSHA256', 'wpmSdiSize', 'wpmWimSHA256', 'wpmWimSize'],
                    ''
                )
            ];
        }
        return null;
    };
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'wpg-token';
    $GLOBALS['node'] = 'winpe';
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = $id;
    if ('' === $id) {
        unset($GLOBALS['id']);
    }
    if ((int)$hidden > 0) {
        FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
            'OBJECT_SCOPE_CHECK',
            static function ($arguments) use ($hidden) {
                if ('winpe' === $arguments['node'] && (int)$hidden === (int)$arguments['id']) {
                    $arguments['allowed'] = false;
                }
            }
        );
    }
    unset($GLOBALS['groupid']);
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = [];
        foreach (array_merge($db->log, $db->pdo->log) as $sql) {
            if (preg_match(
                '/^\s*(INSERT INTO|UPDATE|DELETE(?: \w+)? FROM|DELETE|REPLACE INTO)\s+`(winpeMedia|nfsGroupMembers)`/i',
                $sql
            )) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 100));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 300),
            'writes' => $writes,
            'session' => PHP_SESSION_ACTIVE === session_status(),
        ]) . "\n";
        // The box closes its session, and session_destroy() needs an open one.
        $sessionFile = session_save_path() . '/sess_' . session_id();
        if (is_file($sessionFile)) {
            unlink($sessionFile);
        }
    });
    if (PHP_SESSION_ACTIVE !== session_status()) {
        session_save_path(sys_get_temp_dir());
        @session_start();
        $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'wpg-token';
    }
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    wpgChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub    the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 * @param string $body   the body of a POST
 * @param int    $hidden an ID that is out of scope for the user, or 0
 * @param array  $server more of the CGI environment
 * @param array  $ini    more options of php-cgi
 * @param string $id     the ID of the request, '' for none
 *
 * @return array code, body, writes, session
 */
function wpgRun($sub, $user, $method = 'POST', $body = '_csrf=wpg-token', $hidden = 0, array $server = [], array $ini = [], $id = '7')
{
    $case = "$sub:$user:$method:$hidden:$id";
    $get = 'GET' === $method;
    $raw = $get ? '' : $body;
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ] + $server;
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'wpg-err-');
    $proc = proc_open(
        array_merge(['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], $ini, problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['body' => 'SPAWN FAILED', 'code' => 0, 'writes' => null];
    }
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    foreach (preg_split('/\r?\n/', $out) as $line) {
        if (0 === strpos(trim($line), 'MARKER ')) {
            return (array)json_decode(substr(trim($line), 7), true);
        }
    }
    return [
        'body' => 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err)),
        'code' => 0, 'writes' => null,
    ];
}

$t = new FogChecks();
FogTestHarness::boot('winpe-permission-gate');
FogTestHarness::fakeDb();
$web = dirname(__DIR__) . '/packages/web';

// --- the registry --------------------------------------------------------------
$registry = \FOG\Auth\Authorization::coreRegistry();
$t->check(
    'the core registry names the winpe node with view, create, edit and delete',
    ['view', 'create', 'edit', 'delete'] === ($registry['winpe'] ?? null)
);
$t->check('the node has a label', isset(\FOG\Auth\Authorization::permNodeLabels()['winpe']));
$t->check(
    'the class map puts the model class on the winpe node',
    'winpe' === (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'API_CLASS_ENTITIES'))->getValue()['winpemedia']
);

// --- no role gets it on upgrade ------------------------------------------------
// Every file that seeds or defaults a permission, read as text. The table
// name winpeMedia is not a permission, so only the permission shapes count.
$seeds = [];
foreach (
    array_merge(
        glob($web . '/commons/schema*.php') ?: [],
        [$web . '/src/Items/Schema.php', $web . '/src/Items/Role.php']
    ) as $file
) {
    if (!is_file($file)) {
        continue;
    }
    $text = (string)file_get_contents($file);
    if (preg_match('/winpe\.(view|create|edit|delete|\*)|[\'"]winpe[\'"]\s*=>/', $text)) {
        $seeds[] = basename($file);
    }
}
$t->check('no schema file or role default names a winpe permission: ' . implode(',', $seeds), [] === $seeds);

// --- the sub map -----------------------------------------------------------------
$source = (string)file_get_contents($web . '/src/Pages/WinpeManagement.php');
preg_match_all('/^    public function ([a-zA-Z]+)\(/m', $source, $m);
$map = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'SUB_OVERRIDES'))->getValue();
$missing = [];
foreach ($m[1] as $method) {
    $base = strtolower(preg_replace('/(Post|Ajax)$/', '', $method));
    // __construct is not a sub. winpeGeneral is a tab method that only
    // edit() reaches. index is the '' sub.
    if (in_array($base, ['__construct', 'winpegeneral', 'index'], true)) {
        continue;
    }
    if (!isset($map['winpe'][$base])) {
        $missing[] = $base;
    }
}
$t->check('SUB_OVERRIDES names every sub the page adds, missing: ' . implode(', ', $missing), [] === $missing);

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the WinPE page gate cases did not run');
    echo "SKIP: no php-cgi binary; the WinPE page gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

$overview = ['overview', 'overviewPane', 'getOverview', 'getOverviewMedia'];
$reads = array_merge(['', 'list', 'getWinpeList', 'edit', 'add', 'addModal', 'getWimReadiness'], $overview);
$writes = ['add', 'edit', 'delete', 'deletemulti', 'wimturnon'];

foreach ([WPG_NONE => 'no permission', WPG_NEIGHBORS => 'host, ipxe, hardwaremodel and snapin rights'] as $user => $who) {
    foreach ($reads as $sub) {
        $r = wpgRun($sub, $user, 'GET');
        $t->check(
            "$who: GET '$sub' is 403 (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
    foreach ($writes as $sub) {
        $r = wpgRun($sub, $user, 'POST');
        $t->check(
            "$who: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
}

// winpe.view alone: reads answer, the create forms and every write are refused.
foreach ($reads as $sub) {
    $r = wpgRun($sub, WPG_VIEW, 'GET');
    if (in_array($sub, ['add', 'addModal'], true)) {
        $t->check("view alone: GET '$sub' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
        continue;
    }
    $t->check(
        "view alone: GET '$sub' is not 403 (" . json_encode($r) . ')',
        403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
    );
}
foreach ($writes as $sub) {
    $r = wpgRun($sub, WPG_VIEW, 'POST');
    $t->check(
        "view alone: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}

// Each verb opens its own sub and no other.
foreach (['add', 'addModal'] as $sub) {
    $r = wpgRun($sub, WPG_CREATE, 'GET');
    $t->check("create: GET '$sub' is not 403 (" . json_encode($r) . ')', 403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER'));
}
foreach ([WPG_EDIT => 'edit', WPG_DELETE => 'delete'] as $user => $who) {
    $r = wpgRun('addModal', $user, 'GET');
    $t->check("$who alone: GET 'addModal' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
}
foreach (['edit', 'delete', 'deletemulti'] as $sub) {
    $r = wpgRun($sub, WPG_CREATE, 'POST');
    $t->check("create alone: POST '$sub' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
}
foreach (['add', 'delete', 'deletemulti'] as $sub) {
    $r = wpgRun($sub, WPG_EDIT, 'POST');
    $t->check("edit alone: POST '$sub' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
}
$r = wpgRun('edit', WPG_EDIT, 'POST');
$t->check("edit: POST 'edit' is not 403 (" . json_encode($r) . ')', 403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER'));
foreach (['add', 'edit'] as $sub) {
    $r = wpgRun($sub, WPG_DELETE, 'POST');
    $t->check("delete alone: POST '$sub' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
}

// --- Delete selected (#3841) --------------------------------------------------
$two = 'remitems%5B%5D=7&remitems%5B%5D=9';
// The control: the request passes every gate and the page names the media. The
// stand-in database gives no lock, so nothing is deleted.
$r = wpgRun('deletemulti', WPG_DELETE, 'POST', '_csrf=wpg-token&' . $two);
$t->check(
    'delete: Delete selected passes the gates (' . json_encode($r) . ')',
    500 === ($r['code'] ?? 0) && false !== strpos((string)($r['body'] ?? ''), 'Not deleted: probe-media.')
);
$r = wpgRun('deletemulti', WPG_DELETE, 'POST', '_csrf=wpg-token&' . $two, 9);
$t->check(
    'delete: one ID out of scope refuses the whole request (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    && false === strpos((string)($r['body'] ?? ''), 'probe-media')
);
foreach (['no token' => '', 'a wrong token' => '_csrf=other&'] as $what => $token) {
    $r = wpgRun('deletemulti', WPG_DELETE, 'POST', $token . $two);
    $t->check(
        "delete: Delete selected with $what is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}
$r = wpgRun('deletemulti', WPG_DELETE, 'GET');
$t->check(
    'delete: a GET of Delete selected is 405 and writes nothing (' . json_encode($r) . ')',
    405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
// PHP drops a body over post_max_size. The token is in the header, as the
// script sends it, so the request reaches the page with no ID.
$r = wpgRun(
    'deletemulti',
    WPG_DELETE,
    'POST',
    $two . str_repeat('&remitems%5B%5D=7', 100),
    0,
    ['HTTP_X_CSRF_TOKEN' => 'wpg-token'],
    ['-d', 'post_max_size=1K']
);
$t->check(
    'delete: a body over post_max_size is 400 and writes nothing (' . json_encode($r) . ')',
    400 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

// --- the Overview (#3842) -----------------------------------------------------
$asked = static function (string $sub, string $id): array {
    return wpgRun($sub, WPG_VIEW, 'GET', '', 0, [], [], $id);
};
foreach ($overview as $sub) {
    foreach (['0', '99'] as $id) {
        $r = $asked($sub, $id);
        $t->check("view: GET '$sub' with the ID $id is 404 (" . json_encode($r) . ')', 404 === ($r['code'] ?? 0));
    }
}
foreach (['overview' => 200, 'getOverviewMedia' => 200, 'overviewPane' => 404, 'getOverview' => 404] as $sub => $code) {
    $r = $asked($sub, '');
    $t->check("view: GET '$sub' with no ID is $code (" . json_encode($r) . ')', $code === ($r['code'] ?? 0));
}
$r = $asked('getOverview', '7');
$t->check(
    'view: the summary of a media (' . json_encode($r) . ')',
    200 === ($r['code'] ?? 0) && false !== strpos((string)($r['body'] ?? ''), 'probe-media')
);
$r = wpgRun('getOverview', WPG_VIEW, 'GET', '', 7);
$t->check(
    'view: the summary of a media out of scope is 403 (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && false === strpos((string)($r['body'] ?? ''), 'probe-media')
);
$r = $asked('getOverviewMedia', '');
$t->check('the control: a request holds its session', true === ($r['session'] ?? null));
foreach (['' => 200, '7' => 200, '0' => 404, '99' => 404] as $id => $code) {
    $r = $asked('getWimReadiness', (string)$id);
    $t->check("view: the box with the ID '$id' is $code (" . json_encode($r) . ')', $code === ($r['code'] ?? 0));
    if (200 === $code) {
        $t->check("the box with the ID '$id' closes its session first", false === ($r['session'] ?? null));
    }
}
$r = wpgRun('wimturnon', WPG_VIEW, 'POST', '_csrf=wpg-token&plan=' . rawurlencode('1:serveHttps'), 0, [], [], '');
$t->check(
    'view: the button with no ID is 403 and writes nothing (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
$r = wpgRun('wimturnon', WPG_EDIT, 'POST', '_csrf=wpg-token&plan=' . rawurlencode('1:serveHttps'), 0, [], [], '');
$t->check(
    'winpe.edit without storagenode.edit: the button with no ID is 403 (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

$r = wpgRun('wimturnon', WPG_TURN_ON, 'POST', '_csrf=wpg-token&plan=' . rawurlencode('1:serveHttps'), 0, [], [], '');
$t->check(
    'both permissions: the button with no ID passes the gates (' . json_encode($r) . ')',
    409 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

// --- the button "Turn on for WIM imaging" (#3670) ---------------------------------
$plan = '&plan=' . rawurlencode('1:serveHttps');
$r = wpgRun('getWimReadiness', WPG_VIEW, 'GET');
$t->check('view alone: the box answers (' . json_encode($r) . ')', 200 === ($r['code'] ?? 0));
$r = wpgRun('wimturnon', WPG_EDIT, 'POST', '_csrf=wpg-token' . $plan);
$t->check(
    'winpe.edit without storagenode.edit: the button is 403 and writes nothing (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
// The control: with both permissions and the token the request passes every
// gate. The stand-in database has no storage node, so the plan is out of date.
$r = wpgRun('wimturnon', WPG_TURN_ON, 'POST', '_csrf=wpg-token' . $plan);
$t->check(
    'both permissions and the token: the button passes the gates (' . json_encode($r) . ')',
    409 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
foreach (['no token' => '', 'a wrong token' => '_csrf=other'] as $what => $token) {
    $r = wpgRun('wimturnon', WPG_TURN_ON, 'POST', $token . $plan);
    $t->check(
        "both permissions and $what: the button is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}
$r = wpgRun('wimturnon', WPG_TURN_ON, 'GET');
$t->check(
    'a GET of the button is 405 and writes nothing (' . json_encode($r) . ')',
    405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

$t->finish();
