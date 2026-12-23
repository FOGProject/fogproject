<?php
/**
 * getKernels and getInitrds need settings.view.
 *
 * The Kernels & Inits pages ask for their release lists with
 * `?sub=getKernels` and `?sub=getInitrds` and no node, so the request
 * dispatches under the exempt `home` node. Nothing gated them: any signed-in
 * user could ask the server to fetch and list the downloadable kernels. Both
 * subs are in Authorization::GLOBAL_SUB_OVERRIDES now, on settings.view, the
 * permission of the pages that call them. This only narrows.
 *
 * WHAT THIS DRIVES. The real permission gate the dispatcher calls,
 * Authorization::requirePagePermission(), for the node a node-less request
 * lands on, in a php-cgi child per case. A refusal answers 403. The gate is
 * called directly and not through FOGPageManager::render() because an
 * allowed request would then run getKernels(), which fetches the release
 * list over the network.
 *
 * MUTATION CONTROL. A gate test that cannot fail proves nothing. The parent
 * re-runs the refused case in a child that loads a copy of Authorization.php
 * with the two override lines removed, and requires the user without
 * settings.view to get through.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/getkernels-getinitrds-need-settings-view.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const GKI_TASK = 51;
const GKI_SETTINGS = 52;

/**
 * Child: one case, `<sub>:<user>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function gkiChild($case)
{
    list($sub, $userID) = explode(':', $case);
    FogTestHarness::boot('getkernels-gate-child');
    // Mutation control: load a copy of Authorization after the autoloader is
    // up but before anything has loaded the real one.
    $mutant = getenv('FOG_GKI_MUTANT');
    if (false !== $mutant && '' !== $mutant) {
        require $mutant;
    }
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
        GKI_TASK => ['task.task'],
        GKI_SETTINGS => ['settings.view'],
    ]);
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    ob_start();
    register_shutdown_function(function () {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
        ]) . "\n";
    });
    // The node a request with no node lands on is `home`.
    \FOG\Auth\Authorization::requirePagePermission('home', $sub);
    echo 'ALLOWED';
}

if (isset($_GET['case'])) {
    gkiChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub     the sub
 * @param int    $user    the user id
 * @param string $mutant  a mutated Authorization.php to load, or ''
 *
 * @return array code, body
 */
function gkiRun($sub, $user, $mutant = '')
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => 'case=' . rawurlencode("$sub:$user"),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    if ('' !== $mutant) {
        $env['FOG_GKI_MUTANT'] = $mutant;
    }
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'gki-err-');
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

FogTestHarness::boot('getkernels-getinitrds-need-settings-view');
$t = new FogChecks();

// The resolver's answer, which needs no CGI.
foreach (['getKernels', 'getInitrds', 'getkernels'] as $sub) {
    $t->check(
        "the resolver answers settings.view for sub=$sub with no node",
        'settings.view' === \FOG\Auth\Authorization::resolvePagePermission('', $sub, false)
    );
}

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the request-level cases did not run');
    echo "SKIP: no php-cgi binary, so the request-level cases were not run\n";
    $t->finish();
}

foreach (['getKernels', 'getInitrds'] as $sub) {
    $r = gkiRun($sub, GKI_TASK);
    $t->check(
        "sub=$sub as a user without settings.view is refused (code {$r['code']}) {$r['body']}",
        403 === (int)$r['code'] && false === strpos((string)$r['body'], 'ALLOWED')
    );
    $r = gkiRun($sub, GKI_SETTINGS);
    $t->check(
        "sub=$sub as a user with settings.view is not refused (code {$r['code']}) {$r['body']}",
        200 === (int)$r['code'] && false !== strpos((string)$r['body'], 'ALLOWED')
    );
}

// Mutation control: the same refused request, on a copy of Authorization
// that lacks the two override lines, must get through.
$authPath = dirname(__DIR__) . '/packages/web/src/Auth/Authorization.php';
$authSrc = (string)file_get_contents($authPath);
$mutated = preg_replace(
    "/^\s*'(getkernels|getinitrds)' => 'settings\.view',\n/m",
    '',
    $authSrc,
    -1,
    $removed
);
$t->check('the mutant removes exactly the two override lines', 2 === $removed);
if (2 === $removed) {
    $tmp = tempnam(sys_get_temp_dir(), 'gki-mutant-');
    file_put_contents($tmp, $mutated);
    foreach (['getKernels', 'getInitrds'] as $sub) {
        $r = gkiRun($sub, GKI_TASK, $tmp);
        $t->check(
            "without the override lines, sub=$sub is NOT refused for a user without settings.view (so this test goes red)",
            200 === (int)$r['code'] && false !== strpos((string)$r['body'], 'ALLOWED')
        );
    }
    @unlink($tmp);
}

$t->finish();
