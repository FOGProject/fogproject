<?php
/**
 * Inherited FOGPage subs that change hosts take a host permission (#2627).
 *
 * THE RISK. clearAES() and clearPMTasks() live on FOGPage, so every page node
 * inherits them as ?sub=. Their permission resolved from the requesting node:
 * a role holding only printer.edit could post
 * `?node=printer&sub=clearAES&id=N` and reset host N's client key. They now
 * map to host.edit and host.task whatever the node
 * (Authorization::GLOBAL_SUB_OVERRIDES).
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real
 * permission and CSRF gates, in a php-cgi child per case, as a POST with a
 * valid CSRF token. The fake database logs every statement.
 *
 *  - printer.edit + printer.task only, node=printer: clearAES and
 *    clearPMTasks are refused with 403 and run no UPDATE hosts and no DELETE
 *    from the power management table.
 *  - host.edit holder, node=host, sub=clearAES: runs the UPDATE hosts.
 *  - host.task holder, node=host, sub=clearPMTasks: not refused.
 *  - host.edit (without host.task) on clearPMTasks, and host.task (without
 *    host.edit) on clearAES: refused. The two are separate permissions.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/inherited-sub-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

const ISG_PRINTER = 21;
const ISG_HOSTEDIT = 22;
const ISG_HOSTTASK = 23;

/**
 * Child: one case, `<node>:<sub>:<user>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function isgChild($case)
{
    list($node, $sub, $userID) = explode(':', $case);
    FogTestHarness::boot('inherited-sub-gate-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        ISG_PRINTER => ['printer.edit', 'printer.task', 'printer.view'],
        ISG_HOSTEDIT => ['host.edit', 'host.view'],
        ISG_HOSTTASK => ['host.task', 'host.view'],
    ]);
    // The page constructor loads the addressed object and answers 404 for a
    // row that does not exist, before the permission gate. Give host 7 and
    // printer 7 a row so the request reaches the gate.
    $db->responder = function ($sql) {
        if (false !== strpos($sql, 'FROM `hosts`')) {
            return ['hostID' => 7, 'hostName' => 'probe-host'];
        }
        if (false !== strpos($sql, 'FROM `printers`')) {
            return ['pID' => 7, 'pAlias' => 'probe-printer', 'pConfig' => 'local'];
        }
        return null;
    };
    $db->pdo->rowCount = 1;
    $db->pdo->countValue = 0;
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'isg-token';
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 7;
    unset($GLOBALS['groupid']);
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = [];
        foreach ($db->log as $sql) {
            if (preg_match('/^\s*(UPDATE\s+`hosts`\s+SET\s+`hosts`.`hostPubKey`|DELETE FROM\s+`powerManagement`)/i', $sql)) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 100));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
            'writes' => $writes,
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    isgChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $case `<node>:<sub>:<user>`
 *
 * @return array code, body, writes
 */
function isgRun($case)
{
    $raw = '_csrf=isg-token';
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        // The partial rows the fake database serves make PHP warn a lot, and
        // a full stderr pipe would block the child while this reads stdout.
        ['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['body' => 'SPAWN FAILED', 'code' => 0, 'writes' => null];
    }
    fwrite($pipes[0], $raw);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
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

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the inherited sub gate cases did not run');
    echo "SKIP: no php-cgi binary; the inherited sub gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// Refused: 403 and nothing written.
foreach ([
    ['printer', 'clearAES', ISG_PRINTER, 'printer.edit holder, node=printer, clearAES'],
    ['printer', 'clearPMTasks', ISG_PRINTER, 'printer.task holder, node=printer, clearPMTasks'],
    ['host', 'clearPMTasks', ISG_HOSTEDIT, 'host.edit without host.task, clearPMTasks'],
    ['host', 'clearAES', ISG_HOSTTASK, 'host.task without host.edit, clearAES'],
] as list($node, $sub, $user, $label)) {
    $r = isgRun("$node:$sub:$user");
    $t->check(
        "$label: 403 and no write (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}

// Allowed: the host page keeps its behavior.
$r = isgRun('host:clearAES:' . ISG_HOSTEDIT);
$t->check(
    'host.edit holder, node=host, clearAES: resets the key (' . json_encode($r) . ')',
    403 !== ($r['code'] ?? 0)
        && 1 === count(preg_grep('/^UPDATE `hosts`/i', (array)($r['writes'] ?? [])))
);
$r = isgRun('host:clearPMTasks:' . ISG_HOSTTASK);
$t->check(
    'host.task holder, node=host, clearPMTasks: not refused (' . json_encode($r) . ')',
    403 !== ($r['code'] ?? 0)
        && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
);

// The resolution itself, on a node that owns no hosts.
FogTestHarness::boot('inherited-sub-gate-map');
FogTestHarness::fakeDb();
foreach (['printer', 'group', 'image', 'host'] as $node) {
    foreach (['clearAES' => 'host.edit', 'clearPMTasks' => 'host.task'] as $sub => $perm) {
        foreach ([true, false] as $isPost) {
            $t->check(
                "resolvePagePermission($node, $sub, " . ($isPost ? 'POST' : 'GET') . ") is $perm",
                $perm === \FOG\Auth\Authorization::resolvePagePermission($node, $sub, $isPost)
            );
        }
    }
}

$t->finish();
