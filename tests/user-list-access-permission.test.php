<?php
/**
 * Who may turn accounts and API access on or off from the user list, and who
 * sees the buttons.
 *
 * THE RISK. The user list has a new way to a change that only the edit page
 * made. It must need what the edit page needs: user.edit, the CSRF token, and
 * a user in scope. The permission comes from the naming rule,
 * Authorization::_subToAction(), and not from an entry in SUB_OVERRIDES. And a
 * post that names no user has an empty user as its object, which a save would
 * write as a new row.
 *
 * WHAT THIS PINS.
 *  - a POST of access needs user.edit, under each spelling of the name, and
 *    the user page is the only one with the sub and with the buttons;
 *  - through the real FOGPageManager::render() and the real permission, CSRF
 *    and scope gates, in a php-cgi child per case: no token and a wrong token
 *    are 403; user.view, and the edit right of another page, are 403; a user
 *    out of scope is 403; a GET is 405; an ID with no user is 404 from the
 *    page constructor; no ID is 404 from the handler. None of them writes;
 *  - the list draws the four buttons, off, for a user whose post is accepted;
 *  - Disable selected and Turn off API access carry a question, the other two
 *    do not.
 *
 * tests/user-list-access-db.test.php holds what the post does.
 *
 * DB-free. The dispatch cases need php-cgi.
 *
 * Usage: php tests/user-list-access-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Items\User;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * Child: one request through the real dispatch. User 7 is the only user that
 * the database has, and is disabled.
 *
 * @param array $case sub, method, perms, id (null for none), hidden (an ID
 *                    out of scope)
 *
 * @return void
 */
function ulapChild(array $case)
{
    $isPost = 'POST' === $case['method'];
    FogTestHarness::boot('user-list-access-permission-child');
    $db = FogTestHarness::fakeDb();
    $db->responder = static function ($sql, $params) {
        if (1 !== preg_match('/^\s*SELECT\b.*FROM\s+`users`/is', $sql) || !in_array('7', array_map('strval', $params), true)) {
            return null;
        }
        $row = ['uId' => '7', 'uName' => 'ben', 'uDisabled' => '1', 'uAllowAPI' => '0', 'uAPIOnly' => '0', 'uType' => '0'];
        // load() reads one row, the guards of save() read a list.
        return array_key_exists('value', $params) ? [$row] : $row;
    };
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $case['method']);
    FogTestHarness::setStatic('FOGBase', 'post', $isPost);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new User())->set('id', 3)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $class) {
        FogTestHarness::setStatic($class, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $case['perms'], 7 => []]);
    FogTestHarness::getStatic('FOGBase', 'HookManager')->register(
        'OBJECT_SCOPE_CHECK',
        static function ($arguments) use ($case) {
            if ($case['hidden'] === (int)$arguments['id']) {
                $arguments['allowed'] = false;
            }
        }
    );
    $GLOBALS['node'] = 'user';
    $GLOBALS['sub'] = $case['sub'];
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    if (null !== $case['id']) {
        $GLOBALS['id'] = $case['id'];
    }
    session_save_path(sys_get_temp_dir());
    @session_start();
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'ulap-token';
    ob_start();
    register_shutdown_function(static function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = preg_grep(
            '/^\s*(INSERT INTO|UPDATE|DELETE|REPLACE INTO)\b.*`users`/is',
            array_merge($db->log, $db->pdo->log)
        );
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 300),
            'writes' => count($writes)
        ]) . "\n";
        session_destroy();
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if (isset($_GET['case'])) {
    ulapChild((array)json_decode((string)base64_decode((string)$_GET['case']), true));
    exit(0);
}

/**
 * Runs one request under php-cgi.
 *
 * @param array  $perms  the permissions of the user
 * @param string $body   the body of the POST
 * @param array  $more   method (POST), sub (access), id ('7'), hidden (0)
 *
 * @return array code, body, writes
 */
function ulapRun(array $perms, $body, array $more = [])
{
    $case = $more + ['method' => 'POST', 'sub' => 'access', 'id' => '7', 'hidden' => 0, 'perms' => $perms];
    $raw = 'GET' === $case['method'] ? '' : $body;
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'ulap-err-');
    $process = proc_open(
        array_merge(['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        [
            'REDIRECT_STATUS' => '200',
            'SCRIPT_FILENAME' => __FILE__,
            'REQUEST_METHOD' => $case['method'],
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string)strlen($raw),
            'QUERY_STRING' => 'case=' . rawurlencode(base64_encode((string)json_encode($case))),
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        ]
    );
    if (!is_resource($process)) {
        @unlink($errFile);
        return ['code' => 0, 'body' => 'SPAWN FAILED', 'writes' => -1];
    }
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    $err = (string)file_get_contents($errFile);
    @unlink($errFile);
    if (preg_match('/^MARKER (.*)$/m', $out, $m)) {
        return (array)json_decode($m[1], true);
    }
    return ['code' => 0, 'body' => 'NO MARKER: ' . $out . ' ' . $err, 'writes' => -1];
}

FogTestHarness::boot('user-list-access-permission');
FogTestHarness::fakeDb();
$user = (new User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$t = new FogChecks();

// --- the permission ------------------------------------------------------------
foreach (['access', 'ACCESS', 'accessPost', 'accesspostPost'] as $sub) {
    $t->check(
        "a POST of $sub on user needs user.edit",
        'user.edit' === Authorization::resolvePagePermission('user', $sub, true)
    );
}
$pages = [];
foreach (glob(dirname(__DIR__) . '/packages/web/src/Pages/*.php') ?: [] as $file) {
    $class = 'FOG\\Pages\\' . basename($file, '.php');
    if (!class_exists($class)) {
        continue;
    }
    $has = array_filter(['accessActions', 'access', 'accessPost'], static function ($method) use ($class) {
        return method_exists($class, $method);
    });
    if ($has) {
        $pages[] = basename($file, '.php') . ': ' . implode(', ', $has);
    }
}
$t->check(
    'only the user page has the buttons and the sub: ' . implode('; ', $pages),
    ['UserManagement: accessActions, access, accessPost'] === $pages
);

// --- the buttons of the list -----------------------------------------------------
$draw = static function (array $perms) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $GLOBALS['node'] = 'user';
    $GLOBALS['sub'] = 'list';
    unset($GLOBALS['id']);
    return (new \FOG\Pages\UserManagement())->process();
};
foreach ([
    'user.view' => [['user.view'], 0],
    'user.view and user.delete' => [['user.view', 'user.delete'], 0],
    'user.view, and the edit right of the hosts' => [['user.view', 'host.edit'], 0],
    'user.view and user.edit' => [['user.view', 'user.edit'], 4],
    'full access' => [['*'], 4]
] as $who => list($perms, $count)) {
    $html = $draw($perms);
    $t->check("list, $who: $count buttons", $count === substr_count($html, ' data-field="'));
    $t->check("list, $who: the dialog is there with the buttons", ($count ? 1 : 0) === substr_count($html, 'id="userAccessModal"'));
}
$found = [];
$dom = new \DOMDocument();
@$dom->loadHTML('<?xml encoding="utf-8"?><body>' . $draw(['user.view', 'user.edit']) . '</body>');
foreach ($dom->getElementsByTagName('button') as $button) {
    if ($button->hasAttribute('data-field')) {
        $found[trim($button->textContent)] = [
            $button->getAttribute('data-field'),
            $button->getAttribute('data-value'),
            $button->hasAttribute('disabled'),
            $button->getAttribute('data-question')
        ];
    }
}
$t->check(
    'what each button sends and asks, and all are off until a row is selected: ' . json_encode($found),
    [
        'Enable selected' => ['enabled', '1', true, ''],
        'Disable selected' => ['enabled', '0', true, 'These users are signed out at their next request.'
            . ' Their API tokens stop until you enable the accounts again.'],
        'Turn on API access' => ['api', '1', true, ''],
        'Turn off API access' => ['api', '0', true, 'The User API Token and Basic sign-in of these users stop.'
            . ' Bearer tokens that start with fog_ keep working. To stop those, disable the accounts or the tokens.'
            . ' API access stays off when a directory user signs in again.']
    ] === $found
);

// --- through the dispatch ------------------------------------------------------------
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the user list access dispatch cases did not run');
    echo "SKIP: no php-cgi binary; the dispatch cases cannot be driven\n";
    $t->finish();
    exit(0);
}
$fields = 'field=enabled&value=1';
$token = '_csrf=ulap-token&';
$edit = ['user.view', 'user.edit'];
$is = static function ($what, array $got, $code, $text = '') use ($t) {
    $t->check(
        "$what: $code, and nothing is written (" . json_encode($got) . ')',
        $code === ($got['code'] ?? 0) && 0 === ($got['writes'] ?? -1)
        && ('' === $text || false !== strpos((string)($got['body'] ?? ''), $text))
    );
};
// The control: it passes every gate and changes the user.
foreach (['access', 'accessPost'] as $sub) {
    $got = ulapRun($edit, $token . $fields, ['sub' => $sub]);
    $t->check(
        "user.edit, $sub: the user is changed (" . json_encode($got) . ')',
        202 === ($got['code'] ?? 0) && 1 === ($got['writes'] ?? 0)
    );
    $is("user.view, $sub", ulapRun(['user.view'], $token . $fields, ['sub' => $sub]), 403);
    $is("the edit right of the hosts, $sub", ulapRun(['user.view', 'host.edit'], $token . $fields, ['sub' => $sub]), 403);
    $is("no token, $sub", ulapRun($edit, $fields, ['sub' => $sub]), 403);
    $is("a wrong token, $sub", ulapRun($edit, '_csrf=other&' . $fields, ['sub' => $sub]), 403);
    $is("a user out of scope, $sub", ulapRun($edit, $token . $fields, ['sub' => $sub, 'hidden' => 7]), 403);
    $is("a GET of $sub", ulapRun($edit, '', ['sub' => $sub, 'method' => 'GET']), 405);
    // From the constructor of the page.
    $is("an ID with no user, $sub", ulapRun($edit, $token . $fields, ['sub' => $sub, 'id' => '99']), 404, 'No user exists with ID 99');
    $is("an ID that is no number, $sub", ulapRun($edit, $token . $fields, ['sub' => $sub, 'id' => '7x']), 404, 'No user exists with ID 7x');
    // From the handler: the page has an empty user.
    $is("no ID, $sub", ulapRun($edit, $token . $fields, ['sub' => $sub, 'id' => null]), 404, 'This user no longer exists.');
    $is("no ID, API access, $sub", ulapRun(['*'], $token . 'field=api&value=1', ['sub' => $sub, 'id' => null]), 404, 'This user no longer exists.');
    $is("another field, $sub", ulapRun($edit, $token . 'field=apionly&value=1', ['sub' => $sub]), 400, 'Nothing was changed.');
}

$t->finish();
