<?php
/**
 * A sub that is not a method falls back to the node's index page, and the
 * index page needs the node's own permission (#3035).
 *
 * THE GAP. FOGPageManager::render() rewrites a sub that is not a public
 * method of the page to `index`, but the permission gate asked about the
 * REQUESTED sub. Authorization::GLOBAL_SUB_OVERRIDES gives a sub the same
 * permission on every node, so a role holding only that permission passed the
 * gate on any node and was shown that node's index page. Example: a role with
 * only task.task asked for ?node=network&sub=bootpinlist, `bootpinlist` is
 * not a Network method, the gate said task.task, and the Network overview
 * (settings.view) rendered.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real permission
 * gate, in a php-cgi child per case, as a GET. A refusal answers 403.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/dispatch-fallback-requires-default-permission.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const DFP_TASK = 41;
const DFP_APITOKEN = 42;
const DFP_WEBHOOK = 43;
const DFP_SETTINGS = 44;
const DFP_TOKENDEL = 45;

/**
 * Child: one case, `<node>:<sub>:<user>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function dfpChild($case)
{
    list($node, $sub, $userID, $method, $ajax) = explode(':', $case);
    FogTestHarness::boot('dispatch-fallback-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $method);
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $method);
    FogTestHarness::setStatic('FOGBase', 'ajax', '1' === $ajax);
    $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        DFP_TASK => ['task.task'],
        DFP_APITOKEN => ['apitoken.view'],
        DFP_WEBHOOK => ['webhook.view'],
        DFP_SETTINGS => ['settings.view'],
        DFP_TOKENDEL => ['apitoken.delete'],
    ]);
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 0;
    // Record the values bound to every auditLog write, so the parent can see
    // which permissions the gate recorded. Returning null leaves the fake's
    // default answer in place.
    $audited = [];
    $db->responder = function ($sql, $params) use (&$audited) {
        if (false !== stripos((string)$sql, 'auditLog')) {
            $audited[] = $params;
        }
        return null;
    };
    ob_start();
    register_shutdown_function(function () use (&$audited) {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
            // Where a redirect points: the page arm of a refusal goes home.
            'location' => implode(' ', preg_grep('/^Location:/i', headers_list())),
            // Every value bound to an auditLog write.
            'binds' => json_encode($audited),
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    dfpChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $node the node
 * @param string $sub  the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 * @param bool   $ajax   whether the request is an AJAX one
 *
 * @return array code, body, binds
 */
function dfpRun($node, $sub, $user, $method, $ajax)
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        // The real method: Authorization::resolvePagePermission() and the
        // dispatcher's POST-only checks read $_SERVER['REQUEST_METHOD'].
        // The case still travels in the query string, which php-cgi parses
        // into $_GET for a POST too.
        'REQUEST_METHOD' => $method,
        'QUERY_STRING' => 'case=' . rawurlencode(
            "$node:$sub:$user:$method:" . ($ajax ? '1' : '0')
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'dfp-err-');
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

FogTestHarness::boot('dispatch-fallback-requires-default-permission');
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request-level cases did not run');
    echo "SKIP: no php-cgi binary, so the request-level cases were not run\n";
    $t->finish();
}

// Each row: node, sub, user, method, AJAX, whether the request must be
// refused. The AJAX arm of a refusal answers 403. The page arm redirects to
// ?node=home, which no row here would reach otherwise.
$rows = [
    // The report's own example: task.task is all it holds, and
    // `bootpinlist` is a global override that is not a Network method.
    ['network', 'bootpinlist', DFP_TASK, 'GET', true, true],
    // Two more overrides, on nodes that are not theirs.
    ['network', 'apitokenlist', DFP_APITOKEN, 'GET', true, true],
    ['logviewer', 'webhooklist', DFP_WEBHOOK, 'GET', true, true],
    // The same request as a plain page load, not AJAX.
    ['logviewer', 'webhooklist', DFP_WEBHOOK, 'GET', false, true],
    // A POST that falls back. apitokendelete needs apitoken.delete, which is
    // all this user holds, and is not a Network method.
    ['network', 'apitokendelete', DFP_TOKENDEL, 'POST', true, true],
    // The API Tokens node's own override subs are real methods there, so the
    // request does not fall back and is unchanged.
    ['apitokens', 'apitokenlist', DFP_APITOKEN, 'GET', true, false],
    ['webhooks', 'webhooklist', DFP_WEBHOOK, 'GET', true, false],
    // The old About URL of those subs is gone with the move: it is no longer
    // a method there, so it falls back and needs settings.view, which this
    // user does not hold. A cached old script gets a refusal, not a page.
    ['about', 'apitokenlist', DFP_APITOKEN, 'GET', true, true],
    // Whoever holds the node's own permission still reaches the index page,
    // with an empty sub and with a sub that is not a method.
    ['network', '', DFP_SETTINGS, 'GET', true, false],
    ['network', 'nosuchsub', DFP_SETTINGS, 'GET', true, false],
    // The Boot group nodes. bootpinlist is a global override that only the
    // bootpins node has as a method, so on kernels, secureboot and about it
    // falls back and the node's own permission decides.
    ['kernels', 'bootpinlist', DFP_TASK, 'GET', true, true],
    ['secureboot', 'bootpinlist', DFP_TASK, 'GET', true, true],
    ['about', 'bootpinlist', DFP_TASK, 'GET', true, true],
    ['bootpins', 'bootpinlist', DFP_TASK, 'GET', true, false],
    ['bootpins', '', DFP_TASK, 'GET', true, false],
    ['bootpins', 'list', DFP_TASK, 'GET', true, false],
    // settings.view reaches the Kernels & Inits index, but not through a
    // sub that needs a permission it does not hold.
    ['kernels', '', DFP_SETTINGS, 'GET', true, false],
    ['kernels', 'bootpinlist', DFP_SETTINGS, 'GET', true, true],
];
foreach ($rows as $row) {
    list($node, $sub, $user, $method, $ajax, $refused) = $row;
    $r = dfpRun($node, $sub, $user, $method, $ajax);
    $code = (int)$r['code'];
    $sentHome = false !== strpos((string)($r['location'] ?? ''), 'node=home');
    $t->check(
        sprintf(
            '%s ?node=%s&sub=%s%s as user %d is %s (code %s) %s',
            $method,
            $node,
            $sub,
            $ajax ? ' (AJAX)' : '',
            $user,
            $refused ? 'refused' : 'not refused',
            $code,
            $r['body']
        ),
        // A request that is not refused renders (200) or redirects (3xx);
        // a 500 or a missing marker is a failure, not a pass.
        $refused
            ? ($ajax ? 403 === $code : $sentHome)
            : ($code >= 200 && $code < 400 && !$sentHome)
    );
}

// A refused fallback must not first record that the requested sub's
// permission was ALLOWED. The default-permission check runs first, so the
// refusal happens before the gate ever resolves apitoken.delete.
$r = dfpRun('network', 'apitokendelete', DFP_TOKENDEL, 'POST', true);
$t->check(
    'a refused POST fallback writes no audit row allowing apitoken.delete',
    403 === (int)$r['code']
        && false === strpos((string)$r['binds'], 'apitoken.delete')
);

$t->finish();
