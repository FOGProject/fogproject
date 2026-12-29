<?php
/**
 * Saving Client Settings needs service.edit (#3069).
 *
 * THE GAP. ServiceConfigurationPage saves from its main view: indexPost()
 * and listPost() both call editPost(), and the page's forms post to
 * ?node=service&sub=list (FOGPage turns an empty sub into 'list'). The gate
 * resolves '' and 'list' to the view action on a POST as well as a GET, so a
 * role with only service.view could save every module's settings.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real permission
 * gate, in a php-cgi child per case, as dispatch-fallback-requires-default-
 * permission.test.php does. The child carries a valid CSRF token, so a POST
 * reaches the gate. "Refused" means the gate's own 403, matched by its
 * message, so a CSRF refusal can never pass for one.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/service-settings-save-needs-edit.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Auth\Authorization;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const SSE_VIEW = 51;
const SSE_EDIT = 52;
const SSE_VIEW_TASK = 53;

/**
 * Child: one case, `<sub>:<user>:<method>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function sseChild($case)
{
    list($sub, $userID, $method) = explode(':', $case);
    FogTestHarness::boot('service-settings-save-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $method);
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $method);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        SSE_VIEW => ['service.view'],
        SSE_EDIT => ['service.view', 'service.edit'],
        SSE_VIEW_TASK => ['service.view', 'task.task'],
    ]);
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $GLOBALS['node'] = 'service';
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 0;
    // The page's constructor reads every module's FOG_CLIENT_*_ENABLED
    // setting and pairs the answers with the module names, so it needs one
    // row per module. Every other query falls through to the fake's default.
    $db->responder = function ($sql, $params) {
        $names = preg_grep('/^FOG_CLIENT_\w+_ENABLED$/', array_map('strval', (array)$params));
        if (!$names) {
            return null;
        }
        return array_map(function () {
            return ['settingValue' => '1', 'value' => '1'];
        }, array_values($names));
    };
    // A valid CSRF token, so a POST reaches the permission gate. Without it
    // every POST stops at the CSRF check, which also answers 403.
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'sse-token';
    $_SERVER['HTTP_X_CSRF_TOKEN'] = 'sse-token';
    ob_start();
    register_shutdown_function(function () {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
        ]) . "\n";
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if (isset($_GET['case'])) {
    sseChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub    the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 *
 * @return array code, body
 */
function sseRun($sub, $user, $method)
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'QUERY_STRING' => 'case=' . rawurlencode("$sub:$user:$method"),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'sse-err-');
    $proc = proc_open(
        array_merge(['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['body' => 'SPAWN FAILED', 'code' => 0];
    }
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
        'code' => 0,
    ];
}

FogTestHarness::boot('service-settings-save-needs-edit');
FogTestHarness::fakeDb();
$t = new FogChecks();

// The map itself, executed: what the router asks.
foreach (['', 'list'] as $sub) {
    $t->check(
        "GET ?node=service&sub=$sub resolves to service.view",
        'service.view' === Authorization::resolvePagePermission('service', $sub, false)
    );
    $t->check(
        "POST ?node=service&sub=$sub resolves to service.edit",
        'service.edit' === Authorization::resolvePagePermission('service', $sub, true)
    );
}
$t->check(
    'POST ?node=service&sub=edit is unchanged: service.edit',
    'service.edit' === Authorization::resolvePagePermission('service', 'edit', true)
);

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request-level cases did not run');
    echo "SKIP: no php-cgi binary, so the request-level cases were not run\n";
    $t->finish();
}

$gateRefusal = 'You do not have permission to perform this action.';
// Each row: sub, user, method, whether the gate must refuse it.
$rows = [
    // The page's own save, and the same save through indexPost().
    ['list', SSE_VIEW, 'POST', true],
    ['', SSE_VIEW, 'POST', true],
    // A fallback POST (#3035's shape): bootpinlist is task.task and not a
    // method here, so it reaches indexPost(). Holding service.view and
    // task.task is not enough to save.
    ['bootpinlist', SSE_VIEW_TASK, 'POST', true],
    // Reading the page is unchanged.
    ['', SSE_VIEW, 'GET', false],
    ['list', SSE_VIEW, 'GET', false],
    // service.edit passes the gate and reaches editPost().
    ['list', SSE_EDIT, 'POST', false],
    ['', SSE_EDIT, 'POST', false],
];
foreach ($rows as $row) {
    list($sub, $user, $method, $refused) = $row;
    $r = sseRun($sub, $user, $method);
    $code = (int)$r['code'];
    $byGate = 403 === $code
        && false !== strpos((string)$r['body'], json_encode($gateRefusal));
    $t->check(
        sprintf(
            '%s ?node=service&sub=%s as user %d is %s by the gate (code %s) %s',
            $method,
            $sub,
            $user,
            $refused ? 'refused' : 'not refused',
            $code,
            $r['body']
        ),
        // A missing marker or a 500 fails either way.
        $code > 0 && $code < 500 && $byGate === $refused
    );
}

$t->finish();
