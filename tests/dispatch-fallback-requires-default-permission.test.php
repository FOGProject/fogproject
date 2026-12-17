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

const DFP_TASK = 41;
const DFP_APITOKEN = 42;
const DFP_WEBHOOK = 43;
const DFP_SETTINGS = 44;

/**
 * Child: one case, `<node>:<sub>:<user>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function dfpChild($case)
{
    list($node, $sub, $userID) = explode(':', $case);
    FogTestHarness::boot('dispatch-fallback-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', false);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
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
    ]);
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 0;
    ob_start();
    register_shutdown_function(function () {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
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
 * @param int    $user the user id
 *
 * @return array code, body
 */
function dfpRun($node, $sub, $user)
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => 'case=' . rawurlencode("$node:$sub:$user"),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'dfp-err-');
    $proc = proc_open(
        ['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'],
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

// Each row: node, sub, user, whether the request must be refused.
$rows = [
    // The report's own example: task.task is all it holds, and
    // `bootpinlist` is a global override that is not a Network method.
    ['network', 'bootpinlist', DFP_TASK, true],
    // Two more overrides, on nodes that are not theirs.
    ['network', 'apitokenlist', DFP_APITOKEN, true],
    ['logviewer', 'webhooklist', DFP_WEBHOOK, true],
    // The About node's own override subs are real methods there, so the
    // request does not fall back and is unchanged.
    ['about', 'apitokenlist', DFP_APITOKEN, false],
    // Whoever holds the node's own permission still reaches the index page,
    // with an empty sub and with a sub that is not a method.
    ['network', '', DFP_SETTINGS, false],
    ['network', 'nosuchsub', DFP_SETTINGS, false],
];
foreach ($rows as $row) {
    list($node, $sub, $user, $refused) = $row;
    $r = dfpRun($node, $sub, $user);
    $t->check(
        sprintf(
            '?node=%s&sub=%s as user %d is %s (code %s) %s',
            $node,
            $sub,
            $user,
            $refused ? 'refused' : 'not refused',
            $r['code'],
            $r['body']
        ),
        $refused ? 403 === $r['code'] : (0 !== $r['code'] && 403 !== $r['code'])
    );
}

$t->finish();
