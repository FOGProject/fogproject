<?php
/**
 * Only a node whose menu offers Import answers an import post (#2622).
 *
 * THE RISK. importPost() lives on FOGPage, so every page with objects
 * inherited it. A holder of `<node>.create` could post a CSV to
 * `?node=task&sub=import`, `?node=role&sub=import` or `?node=plugin&sub=import`,
 * nodes whose menus offer no Import, and write rows past the checks their own
 * create paths run (a task's tasktype.N, for one). importPost() now answers
 * 404 "This page has no import." unless the built sub menu carries `import`.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render(), the real page class and
 * the real CSRF and permission gates, in a php-cgi child per case. Each case is
 * a multipart POST to `?node=<node>&sub=import` with a valid CSRF token and a
 * one-row CSV upload, as a user that holds `<node>.create`. The fake database
 * logs every statement; a refusal must log no INSERT or UPDATE into the node's
 * table.
 *
 *  - task, role, plugin: 404 with the message and no write.
 *  - host, ipxe: not refused by the gate (they may fail later, for harness
 *    reasons; only the gate is asserted).
 *  - site, whose Import comes from a SUB_MENULINK_DATA listener the way a
 *    plugin adds one: not refused by the gate.
 *  - host without host.create: refused, and no write.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/import-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const IG_MSG = 'This page has no import.';

// Users: a holder of one node's create right, and one with no rights at all.
const IG_TASK = 11;
const IG_ROLE = 12;
const IG_PLUGIN = 13;
const IG_HOST = 14;
const IG_IPXE = 15;
const IG_SITE = 16;
const IG_NONE = 17;

/**
 * Child: one case, `<node>:<user>`.
 *
 * The shutdown function prints the marker, because the handlers end with exit.
 *
 * @param string $case the case
 *
 * @return void
 */
function igChild($case)
{
    list($node, $userID) = explode(':', $case);
    FogTestHarness::boot('import-gate-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        IG_TASK => ['task.create'],
        IG_ROLE => ['role.create'],
        IG_PLUGIN => ['plugin.create'],
        IG_HOST => ['host.create'],
        IG_IPXE => ['ipxe.create'],
        IG_SITE => ['site.create'],
        IG_NONE => [],
    ]);
    $db->pdo->rowCount = 1;
    $db->pdo->countValue = 0;
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'ig-token';
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = 'import';
    // No object id: an import addresses the node, not one object.
    unset($GLOBALS['id']);
    if ('site' === $node) {
        // What a plugin does: add the Import entry to a menu that has none.
        FogTestHarness::getStatic('FOG\Base\FOGBase', 'HookManager')->register(
            'SUB_MENULINK_DATA',
            function ($arguments) {
                if ('site' === $arguments['node']) {
                    $arguments['menu']['import'] = 'Import Site';
                }
            }
        );
    }
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $json = json_decode($out, true);
        $writes = [];
        foreach ($db->log as $sql) {
            if (preg_match('/^\s*(INSERT INTO|UPDATE|REPLACE INTO)\s+`(tasks|roles|plugins|hosts|ipxeMenuOptions|sites)`/i', $sql)) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 120));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'error' => is_array($json) ? ($json['error'] ?? '') : '',
            'body' => is_array($json) ? '' : substr($out, 0, 200),
            'writes' => $writes,
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    igChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi with a multipart CSV upload.
 *
 * @param string $case `<node>:<user>`
 * @param string $csv  the CSV text
 *
 * @return array code, error, body, writes
 */
function igRun($case, $csv)
{
    $boundary = 'igboundary7d1c';
    $raw = "--$boundary\r\nContent-Disposition: form-data; name=\"_csrf\"\r\n\r\nig-token\r\n"
        . "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"in.csv\"\r\n"
        . "Content-Type: text/csv\r\n\r\n$csv\r\n--$boundary--\r\n";
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=' . $boundary,
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'ig-err-');
    $proc = proc_open(
        array_merge(['php-cgi', '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        @unlink($errFile);
        return ['error' => 'SPAWN FAILED', 'code' => 0, 'writes' => null, 'body' => ''];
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
        'error' => 'NO MARKER: ' . trim(str_replace("\n", ' | ', $out . ' ' . $err)),
        'code' => 0, 'writes' => null, 'body' => '',
    ];
}

$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the import gate cases did not run');
    echo "SKIP: no php-cgi binary; the import gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

$csv = "name,hostID,typeID,stateID\nx,12,1,1\n";

// A node with no Import in its menu: 404, the message, no write.
foreach ([['task', IG_TASK], ['role', IG_ROLE], ['plugin', IG_PLUGIN]] as list($node, $user)) {
    $r = igRun("$node:$user", $csv);
    $t->check(
        "$node.create holder, node=$node: 404 \"" . IG_MSG . '" and no write (' . json_encode($r) . ')',
        404 === ($r['code'] ?? 0)
            && IG_MSG === ($r['error'] ?? '')
            && [] === ($r['writes'] ?? null)
    );
}

// A node whose menu offers Import: the gate lets the post through.
foreach ([['host', IG_HOST], ['ipxe', IG_IPXE], ['site', IG_SITE]] as list($node, $user)) {
    $r = igRun("$node:$user", $csv);
    $t->check(
        "$node.create holder, node=$node: not refused by the gate (" . json_encode($r) . ')',
        // The child answered at all, and not with the gate's refusal.
        (0 !== ($r['code'] ?? 0) || '' !== ($r['body'] ?? ''))
            && IG_MSG !== ($r['error'] ?? '')
            && 0 !== strpos((string)($r['error'] ?? ''), 'NO MARKER')
    );
}

// Without host.create the page gate or the menu gate refuses, and nothing is written.
$r = igRun('host:' . IG_NONE, $csv);
$t->check(
    'no rights, node=host: refused and no write (' . json_encode($r) . ')',
    [] === ($r['writes'] ?? null)
        && 0 !== strpos((string)($r['error'] ?? ''), 'NO MARKER')
        && !in_array($r['code'] ?? 0, [200, 0], true)
);

// The plugin menu no longer offers Import: a plugin arrives by archive upload.
// A user holding every right, so a missing key is the menu's doing and not a
// permission filter's.
FogTestHarness::boot('import-gate-menu');
FogTestHarness::fakeDb();
$menuUser = (new \FOG\Items\User())->set('id', IG_NONE)->set('name', 'probe');
foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $menuUser);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [IG_NONE => ['*']]);
$menu = (array)FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', ['plugin']);
// A lone `list` collapses to an empty menu, so the control is host, which
// offers Import to the same user: the build works and the filter lets it by.
$hostMenu = (array)FogTestHarness::callStatic('FOGPage', '_buildSubMenuItems', ['host']);
$t->check(
    'plugin menu offers no import, where host does (' . json_encode(array_keys($menu)) . ')',
    isset($hostMenu['import']) && !isset($menu['import'])
);

$t->finish();
