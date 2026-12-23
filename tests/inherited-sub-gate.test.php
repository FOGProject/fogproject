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
require_once __DIR__ . '/lib/problem-cgi.php';

const ISG_PRINTER = 21;
const ISG_HOSTEDIT = 22;
const ISG_HOSTTASK = 23;
const ISG_NONE = 24;
const ISG_SETTINGS = 25;

/**
 * Child: one case, `<node>:<sub>:<user>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function isgChild($case)
{
    $parts = explode(':', $case);
    list($node, $sub, $userID) = $parts;
    $isPost = 'GET' !== ($parts[3] ?? 'POST');
    // '-' is a request with no node at all, which is what the Reset
    // Encryption buttons send (index.php?sub=clearAES).
    $node = '-' === $node ? '' : $node;
    FogTestHarness::boot('inherited-sub-gate-child');
    $db = FogTestHarness::fakeDb();
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $isPost ? 'POST' : 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', $isPost);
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
        ISG_NONE => [],
        ISG_SETTINGS => ['settings.edit'],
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
    if ('' === $node) {
        unset($GLOBALS['node']);
    } else {
        $GLOBALS['node'] = $node;
    }
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 7;
    unset($GLOBALS['groupid']);
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = [];
        foreach ($db->log as $sql) {
            if (preg_match('/^\s*(UPDATE\s+`hosts`\s+SET\s+`hosts`.`hostPubKey`|DELETE FROM\s+`powerManagement`|TRUNCATE TABLE)/i', $sql)) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 100));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 200),
            'writes' => $writes,
        ]) . "\n";
    });
    if ('direct' === $node) {
        // Not through the dispatcher: the guard inside the method itself.
        \FOG\Base\FOGBase::clearMACLookupTable();
        exit;
    }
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
 * @param string $case `<node>:<sub>:<user>[:GET]`
 *
 * @return array code, body, writes
 */
function isgRun($case)
{
    $get = ':GET' === substr($case, -4);
    $raw = $get ? '' : '_csrf=isg-token';
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $get ? 'GET' : 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => 'case=' . rawurlencode($case),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    // stderr goes to a file, not a pipe: reading stdout to the end first
    // deadlocks once the child's stderr fills a small pipe.
    $errFile = tempnam(sys_get_temp_dir(), 'isg-err-');
    $proc = proc_open(
        // The partial rows the fake database serves make PHP warn a lot; the
        // flags keep those warnings out of the output this test parses.
        array_merge(['php-cgi', '-q', '-d', 'display_errors=0', '-d', 'log_errors=0'], problemCgiCacheOptions()),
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

// The Reset Encryption buttons post index.php?sub=clearAES with no node, and
// the same sub under node=home: both resolve through the exempt node.
foreach (['-', 'home'] as $n) {
    foreach ([ISG_NONE => 'no roles', ISG_PRINTER => 'printer.edit only'] as $u => $who) {
        $r = isgRun("$n:clearAES:$u");
        $t->check(
            "$who, node=$n, clearAES: 403 and no write (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
    $r = isgRun("$n:clearAES:" . ISG_HOSTEDIT);
    $t->check(
        "host.edit holder, node=$n, clearAES: resets the key (" . json_encode($r) . ')',
        403 !== ($r['code'] ?? 0)
            && 1 === count((array)($r['writes'] ?? []))
    );
}

// A GET with the right permission writes nothing: 405, no CSRF check runs on
// a GET, so the handler itself refuses it.
foreach ([
    ['host', 'clearAES', ISG_HOSTEDIT],
    ['host', 'clearPMTasks', ISG_HOSTTASK],
    ['-', 'clearAES', ISG_HOSTEDIT],
    ['direct', 'clearMACLookupTable', ISG_SETTINGS],
] as list($node, $sub, $user)) {
    $r = isgRun("$node:$sub:$user:GET");
    $t->check(
        "GET node=$node $sub with the right permission: 405 and no write (" . json_encode($r) . ')',
        405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}

// clearMACLookupTable is a static FOGBase method no page offers as a sub, so
// the dispatcher answers it like an unknown sub (no TRUNCATE, not 200).
$r = isgRun('home:clearMACLookupTable:' . ISG_NONE);
$t->check(
    'POST home clearMACLookupTable: not dispatched, no TRUNCATE (' . json_encode($r) . ')',
    [] === ($r['writes'] ?? null) && 200 !== ($r['code'] ?? 0)
);

// A protected FOGBase method is not a sub: it answers like an unknown sub
// (the page index), and the dispatcher never calls it. checkAuthAndCSRF() is
// protected-callable from FOGPageManager and would be reachable otherwise;
// requirePostMethod() answers 405 on a GET, which it must not here.
$r = isgRun('host:requirePostMethod:' . ISG_HOSTEDIT . ':GET');
$t->check(
    'protected FOGBase method as a sub: not called, no 405 (' . json_encode($r) . ')',
    405 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
);

// The resolution itself, on a node that owns no hosts.
FogTestHarness::boot('inherited-sub-gate-map');
FogTestHarness::fakeDb();
// The override sits ABOVE the exempt-node bail-out: with no node, or the
// exempt node home, the sub still needs its permission. Moved below the
// bail-out these resolve to null (no check) and fail here.
foreach (['', 'home'] as $node) {
    foreach (['clearAES' => 'host.edit', 'clearPMTasks' => 'host.task', 'clearMACLookupTable' => 'settings.edit'] as $sub => $perm) {
        $t->check(
            "resolvePagePermission('$node', $sub) is $perm, not exempt",
            $perm === \FOG\Auth\Authorization::resolvePagePermission($node, $sub, true)
        );
    }
}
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
