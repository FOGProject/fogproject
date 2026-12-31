<?php
/**
 * Who may use the Hardware Models page, and who may run Apply rules now
 * (#2651, ADR 0056 D9).
 *
 * THE RISK. The page edits the catalog that gives every host its model. Each
 * of its subs must take the permission of the same action on the REST class,
 * and a sub missing from Authorization::SUB_OVERRIDES would fall to the
 * naming convention and could land on a verb a role holds by accident. Apply
 * rules now writes the model of hosts, so it needs hardwaremodel.edit at the
 * gate and host.edit in the handler: a user with one of the two must not run
 * it.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real permission
 * and CSRF gates, in a php-cgi child per case, as a POST with a valid CSRF
 * token (a GET for the read subs). The fake database logs every statement.
 *
 *  - with no hardwaremodel permission, and with host.edit alone, every sub is
 *    refused with 403 and writes nothing;
 *  - with hardwaremodel.view alone, the read subs answer and every write sub
 *    is refused with 403;
 *  - Apply rules now: hardwaremodel.edit alone is refused by the handler
 *    (403, no write), host.edit alone by the gate, and both together run;
 *  - the sub map names every public sub the page adds.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/hardware-model-page-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const HMG_NONE = 31;
const HMG_HOSTEDIT = 32;
const HMG_VIEW = 33;
const HMG_MODELEDIT = 34;
const HMG_BOTH = 35;
const HMG_VIEWHOST = 36;
// A model editor who may approve firmware, a creator, and a creator who may
// approve firmware (#2651, ADR 0057).
const HMG_APPROVER = 37;
const HMG_CREATE = 38;
const HMG_CREATEAPPROVE = 39;
// A caller who may remove a rule and not edit one (#3827).
const HMG_DELETE = 40;

/**
 * Child: one case, `<sub>:<user>:<method>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function hmgChild($case)
{
    list($sub, $userID, $method) = explode(':', $case);
    $isPost = 'POST' === $method;
    FogTestHarness::boot('hardware-model-page-gate-child');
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
        HMG_NONE => [],
        HMG_HOSTEDIT => ['host.edit', 'host.view'],
        HMG_VIEW => ['hardwaremodel.view'],
        HMG_MODELEDIT => ['hardwaremodel.view', 'hardwaremodel.edit'],
        HMG_BOTH => ['hardwaremodel.view', 'hardwaremodel.edit', 'host.edit', 'host.view'],
        HMG_VIEWHOST => ['hardwaremodel.view', 'host.view'],
        HMG_APPROVER => ['hardwaremodel.view', 'hardwaremodel.edit', 'firmware.approve'],
        HMG_CREATE => ['hardwaremodel.view', 'hardwaremodel.create'],
        HMG_CREATEAPPROVE => ['hardwaremodel.view', 'hardwaremodel.create', 'firmware.approve'],
        HMG_DELETE => ['hardwaremodel.view', 'hardwaremodel.delete'],
    ]);
    // The stored policy of the model and the posted fields of one case.
    $x = (array)json_decode((string)($_GET['x'] ?? '[]'), true);
    if ('edit' === $sub && $isPost) {
        $GLOBALS['tab'] = 'hardwaremodel-general';
    }
    // The page constructor loads the addressed object and answers 404 for a
    // row that does not exist, before the permission gate.
    // The audit rows the request writes, as their bound values, so a
    // refusal can be checked for its DENIED row (#2559).
    $GLOBALS['hmgAudit'] = [];
    $db->responder = function ($sql, $params = []) use ($x) {
        if (preg_match('/^\s*INSERT INTO\s+`auditLog`/i', $sql)) {
            $GLOBALS['hmgAudit'][] = json_encode(array_values((array)$params));
        }
        if (false !== strpos($sql, 'FROM `hardwareModels`')) {
            return [
                'hwmID' => 7,
                'hwmName' => 'probe-model',
                'hwmDescription' => '',
                'hwmFirmwarePolicy' => (string)($x['stored'] ?? '')
            ];
        }
        return null;
    };
    // The page's own reads go through prepare(); no row answers them.
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmg-token';
    $GLOBALS['node'] = 'hardwaremodel';
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 7;
    unset($GLOBALS['groupid']);
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = [];
        foreach (array_merge($db->log, $db->pdo->log) as $sql) {
            // The catalog and the hosts. The audit and hook-event rows every
            // request writes are not what a refusal must keep out.
            if (preg_match(
                '/^\s*(INSERT INTO|UPDATE|DELETE(?: \w+)? FROM|DELETE|REPLACE INTO)\s+`(hosts|hardware\w*)`/i',
                $sql
            )) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 100));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 300),
            // The edit page draws the Hosts tab only with host.view.
            'hosttab' => false !== strpos($out, 'hardwaremodel-hosts-tab'),
            // The Rules tab draws Edit selected only with hardwaremodel.edit.
            'ruleedit' => 1 === preg_match('/<button id="hardwaremodel-rule-edit" class="btn btn-secondary float-start"/', $out),
            // The policy select of the edit page, to check its disabled state.
            'select' => preg_match('/<select[^>]*id="firmwarePolicy"[^>]*>/', $out, $sel)
                ? $sel[0] : '',
            'audit' => $GLOBALS['hmgAudit'],
            'writes' => $writes,
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    hmgChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub    the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 *
 * @return array code, body, writes
 */
function hmgRun($sub, $user, $method = 'POST', array $x = [])
{
    $case = "$sub:$user:$method";
    $get = 'GET' === $method;
    $raw = $get ? '' : '_csrf=hmg-token'
        . ('' === http_build_query((array)($x['post'] ?? [])) ? '' : '&' . http_build_query($x['post']));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => $method,
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($raw),
        'QUERY_STRING' => 'case=' . rawurlencode($case)
            . ([] === $x ? '' : '&x=' . rawurlencode((string)json_encode($x))),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $errFile = tempnam(sys_get_temp_dir(), 'hmg-err-');
    $proc = proc_open(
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
FogTestHarness::boot('hardware-model-page-gate');
FogTestHarness::fakeDb();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the hardware model page gate cases did not run');
    echo "SKIP: no php-cgi binary; the hardware model page gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// The read subs (GET) and the write subs (POST) of the page, by the sub the
// browser names. The sub map must carry each one.
// The manufacturer subs moved to the hardwaremanufacturer node
// (hardware-manufacturer-page-gate.test.php). `manufacturers` stays here as
// the redirect for a bookmark, and `deletemulti` is the bulk delete this page
// inherits from FOGPage.
$reads = [
    '', 'list', 'getModelList', 'getRuleList', 'getMinimumList', 'getModelHosts',
    'edit', 'add', 'manufacturers', 'unassigned', 'getUnassignedList', 'ruleorder',
];
$writes = [
    'addrule', 'editrule', 'deleterule', 'applyrules', 'edit', 'add', 'delete',
    'deletemulti', 'saveruleorder',
];

// The map names every public sub the page itself adds (not the ones FOGPage
// gives every page). Read from the source, so a new sub with no map entry
// fails here.
$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/HardwareModelManagement.php'
);
preg_match_all('/^    public function ([a-zA-Z]+)\(/m', $source, $m);
$named = [];
foreach ($m[1] as $method) {
    $base = preg_replace('/(Post|Ajax)$/', '', $method);
    if (!in_array($base, ['__construct', 'canApply', 'canSeeHosts', 'reasonLabel'], true)) {
        $named[strtolower($base)] = true;
    }
}
$map = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'SUB_OVERRIDES'))->getValue();
$missing = [];
foreach (array_keys($named) as $sub) {
    // The page-section methods (hardwaremodelGeneral and its tabs) are not
    // subs a request names: the dispatcher reaches them only through edit().
    if (0 === strpos($sub, 'hardwaremodel') || 'index' === $sub) {
        continue;
    }
    if (!isset($map['hardwaremodel'][$sub])) {
        $missing[] = $sub;
    }
}
$t->check(
    'SUB_OVERRIDES names every sub the page adds, missing: ' . implode(', ', $missing),
    [] === $missing
);

// Refused: no hardwaremodel permission, and host.edit alone.
foreach ([HMG_NONE => 'no permission', HMG_HOSTEDIT => 'host.edit alone'] as $user => $who) {
    foreach ($reads as $sub) {
        $r = hmgRun($sub, $user, 'GET');
        $t->check(
            "$who: GET '$sub' is 403 (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
    foreach ($writes as $sub) {
        $r = hmgRun($sub, $user, 'POST');
        $t->check(
            "$who: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
}

// hardwaremodel.view alone: the reads answer, the writes are refused.
foreach ($reads as $sub) {
    if ('add' === $sub) {
        // The create form needs hardwaremodel.create.
        $r = hmgRun($sub, HMG_VIEW, 'GET');
        $t->check("view alone: GET 'add' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
        continue;
    }
    $r = hmgRun($sub, HMG_VIEW, 'GET');
    if (in_array($sub, ['getModelHosts', 'unassigned', 'getUnassignedList'], true)) {
        // These list hosts, so they also need host.view.
        // The cases run as XHR, so the page's own refusal (the dispatcher's
        // page gate) answers 403 here too; a browser page load goes home.
        $t->check(
            "view alone: GET '$sub' is 403, it lists hosts (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0)
                && false === strpos((string)($r['body'] ?? ''), 'card')
        );
        // The refusal is recorded: the page gate's row for the page, the
        // inline row for the data calls.
        $surface = 'unassigned' === $sub ? 'access.page' : 'access.inline';
        $denied = array_filter(
            (array)($r['audit'] ?? []),
            function ($row) use ($surface) {
                return false !== strpos($row, '"' . $surface . '"')
                    && false !== strpos($row, '"host.view"')
                    && false !== stripos($row, '"denied"');
            }
        );
        $t->check(
            "view alone: GET '$sub' writes one $surface DENIED row for host.view ("
            . json_encode($r['audit'] ?? null) . ')',
            1 === count($denied)
        );
        $r = hmgRun($sub, HMG_VIEWHOST, 'GET');
        $t->check(
            "view and host.view: GET '$sub' is not 403 (" . json_encode($r) . ')',
            403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
        );
        continue;
    }
    $t->check(
        "view alone: GET '$sub' is not 403 (" . json_encode($r) . ')',
        403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
    );
    if ('edit' === $sub) {
        // The page answers, but without host.view it has no Hosts tab.
        $t->check('view alone: the edit page has no Hosts tab', false === ($r['hosttab'] ?? null));
        $r = hmgRun($sub, HMG_VIEWHOST, 'GET');
        $t->check('view and host.view: the edit page has the Hosts tab', true === ($r['hosttab'] ?? null));
    }
}
foreach ($writes as $sub) {
    $r = hmgRun($sub, HMG_VIEW, 'POST');
    $t->check(
        "view alone: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}

// Apply rules now.
$r = hmgRun('applyrules', HMG_MODELEDIT, 'POST');
$t->check(
    'hardwaremodel.edit alone: Apply is refused by the handler, 403, no write ('
        . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        && false !== strpos((string)($r['body'] ?? ''), 'permission to edit hosts')
);
$r = hmgRun('applyrules', HMG_HOSTEDIT, 'POST');
$t->check(
    'host.edit alone: Apply is refused by the gate, 403, no write (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
$r = hmgRun('applyrules', HMG_BOTH, 'POST');
$t->check(
    'both permissions: Apply runs and answers its counts (' . json_encode($r) . ')',
    200 === ($r['code'] ?? 0) && false !== strpos((string)($r['body'] ?? ''), '"counts"')
);
// A GET never runs it, even with both.
$r = hmgRun('applyrules', HMG_BOTH, 'GET');
$t->check(
    'both permissions: GET Apply is 405 and writes nothing (' . json_encode($r) . ')',
    405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

// Edit a rule (#3827): hardwaremodel.edit alone. This fake database holds no
// rule, so a caller the gate lets in gets the 404 of the handler.
foreach ([HMG_CREATE => 'create', HMG_DELETE => 'delete'] as $user => $verb) {
    $r = hmgRun('editrule', $user, 'POST', ['post' => ['ruleID' => 5, 'manufacturerID' => '0']]);
    $t->check(
        "hardwaremodel.$verb alone: editrule is refused by the gate, 403, no write (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
    $r = hmgRun('edit', $user, 'GET');
    $t->check("hardwaremodel.$verb alone: the Rules tab has no Edit selected", false === ($r['ruleedit'] ?? null));
}
$r = hmgRun('editrule', HMG_MODELEDIT, 'POST', ['post' => ['ruleID' => 5, 'manufacturerID' => '0']]);
$t->check(
    'hardwaremodel.edit: editrule reaches the handler (' . json_encode($r) . ')',
    404 === ($r['code'] ?? 0) && false !== strpos((string)($r['body'] ?? ''), 'The rule does not exist.')
);
$r = hmgRun('editrule', HMG_MODELEDIT, 'GET');
$t->check(
    'hardwaremodel.edit: GET editrule is 405 and writes nothing (' . json_encode($r) . ')',
    405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);
$r = hmgRun('edit', HMG_MODELEDIT, 'GET');
$t->check('hardwaremodel.edit: the Rules tab has Edit selected', true === ($r['ruleedit'] ?? null));

// The order of the rules (#3829): Save order needs hardwaremodel.edit. This
// fake database holds no rule, so an id is one too many.
foreach ([HMG_VIEW => 'view', HMG_CREATE => 'create', HMG_DELETE => 'delete'] as $user => $verb) {
    $r = hmgRun('saveruleorder', $user, 'POST', ['post' => ['ids' => '5']]);
    $t->check(
        "hardwaremodel.$verb alone: Save order is refused by the gate, 403, no write (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}
$r = hmgRun('saveruleorder', HMG_MODELEDIT, 'POST', ['post' => ['ids' => '5']]);
$t->check(
    'hardwaremodel.edit: Save order reaches the handler, 409 (' . json_encode($r) . ')',
    409 === ($r['code'] ?? 0) && false !== strpos((string)($r['body'] ?? ''), 'Somebody added or removed a rule')
);
$r = hmgRun('saveruleorder', HMG_MODELEDIT, 'GET');
$t->check(
    'hardwaremodel.edit: GET Save order is 405 and writes nothing (' . json_encode($r) . ')',
    405 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

// The firmware policy (#2651, ADR 0057): the page copy of
// RouteEntityWrite::_assertFirmwarePolicyOf. A CHANGED value needs firmware.approve on
// top of hardwaremodel.edit; the same value, and a create with '', need
// nothing extra. A refusal is a 403, one inline DENIED row for
// firmware.approve, and no write.
$fwDenied = function ($r) {
    return count(array_filter(
        (array)($r['audit'] ?? []),
        function ($row) {
            return false !== strpos($row, '"access.inline"')
                && false !== strpos($row, '"firmware.approve"')
                && false !== stripos($row, '"denied"');
        }
    ));
};
$hmWrites = function ($r) {
    return array_values(array_filter(
        (array)($r['writes'] ?? []),
        function ($w) {
            return 0 === strpos($w, 'UPDATE `hardwareModels`')
                || 0 === strpos($w, 'INSERT INTO `hardwareModels`');
        }
    ));
};
$name = ['hardwaremodel' => 'probe-model', 'description' => ''];
$r = hmgRun('edit', HMG_MODELEDIT, 'POST', ['stored' => '', 'post' => $name + ['firmwarePolicy' => 'none']]);
$t->check(
    'edit without firmware.approve: a changed policy is 403, one DENIED row, no write (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && 1 === $fwDenied($r) && [] === $hmWrites($r)
);
$r = hmgRun('edit', HMG_MODELEDIT, 'POST', ['stored' => 'none', 'post' => $name + ['firmwarePolicy' => 'off']]);
$t->check(
    'edit without firmware.approve: loosening a stored policy is 403 too (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && 1 === $fwDenied($r) && [] === $hmWrites($r)
);
$r = hmgRun('edit', HMG_MODELEDIT, 'POST', ['stored' => 'none', 'post' => $name + ['firmwarePolicy' => 'none']]);
$t->check(
    'edit without firmware.approve: the same policy is accepted, no DENIED row (' . json_encode($r) . ')',
    202 === ($r['code'] ?? 0) && 0 === $fwDenied($r)
);
$r = hmgRun('edit', HMG_MODELEDIT, 'POST', ['stored' => 'none', 'post' => $name]);
$t->check(
    'edit without firmware.approve: a post with no policy (a disabled select) is accepted (' . json_encode($r) . ')',
    202 === ($r['code'] ?? 0) && 0 === $fwDenied($r)
);
$r = hmgRun('edit', HMG_APPROVER, 'POST', ['stored' => '', 'post' => $name + ['firmwarePolicy' => 'none']]);
$t->check(
    'edit with both permissions: a changed policy is accepted and written (' . json_encode($r) . ')',
    202 === ($r['code'] ?? 0) && 0 === $fwDenied($r) && 1 === count($hmWrites($r))
);
$r = hmgRun('add', HMG_CREATE, 'POST', ['post' => ['hardwaremodel' => 'new-model', 'description' => '', 'firmwarePolicy' => '']]);
$t->check(
    'create without firmware.approve: a policy of "" is accepted (' . json_encode($r) . ')',
    0 === $fwDenied($r) && 403 !== ($r['code'] ?? 0)
);
$r = hmgRun('add', HMG_CREATE, 'POST', ['post' => ['hardwaremodel' => 'new-model', 'description' => '', 'firmwarePolicy' => 'none']]);
$t->check(
    'create without firmware.approve: a policy of none is 403, one DENIED row, no write (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && 1 === $fwDenied($r) && [] === $hmWrites($r)
);
$r = hmgRun('add', HMG_CREATEAPPROVE, 'POST', ['post' => ['hardwaremodel' => 'new-model', 'description' => '', 'firmwarePolicy' => 'none']]);
$t->check(
    'create with firmware.approve: a policy of none is accepted (' . json_encode($r) . ')',
    0 === $fwDenied($r) && 403 !== ($r['code'] ?? 0)
);
// Shut down after deploy (#3584) and the network driver of iPXE (#4477):
// hardwaremodel.edit sets them, as the name.
foreach (['shutdown' => 'Shut down after deploy', 'ipxeDriver' => 'Use the network driver of iPXE'] as $field => $words) {
    $r = hmgRun('edit', HMG_MODELEDIT, 'POST', ['stored' => '', 'post' => $name + [$field => 'on']]);
    $t->check(
        "edit with hardwaremodel.edit: $words is written (" . json_encode($r) . ')',
        202 === ($r['code'] ?? 0) && 1 === count($hmWrites($r)) && false !== strpos($hmWrites($r)[0], 'hardwareModels')
    );
    $r = hmgRun('edit', HMG_VIEW, 'POST', ['stored' => '', 'post' => $name + [$field => 'on']]);
    $t->check(
        "edit without hardwaremodel.edit: $words is 403, no write (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}
$r = hmgRun('edit', HMG_MODELEDIT, 'GET', ['stored' => 'none']);
$t->check(
    'the General tab disables the policy select without firmware.approve (' . json_encode($r) . ')',
    false !== strpos((string)($r['select'] ?? ''), 'disabled')
);
$r = hmgRun('edit', HMG_APPROVER, 'GET', ['stored' => 'none']);
$t->check(
    'the General tab leaves the policy select live with firmware.approve (' . json_encode($r) . ')',
    '' !== (string)($r['select'] ?? '') && false === strpos((string)$r['select'], 'disabled')
);

// The button is drawn only for both permissions.
$user =(new \FOG\Items\User())->set('id', HMG_MODELEDIT)->set('name', 'probe');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
foreach ([
    [HMG_MODELEDIT, ['hardwaremodel.edit'], false, 'hardwaremodel.edit alone'],
    [HMG_HOSTEDIT, ['host.edit'], false, 'host.edit alone'],
    [HMG_BOTH, ['hardwaremodel.edit', 'host.edit'], true, 'both'],
] as list($id, $perms, $expect, $label)) {
    $user->set('id', $id);
    FogTestHarness::setStatic('Authorization', '_permCache', [$id => $perms]);
    $t->check(
        "canApply() is " . ($expect ? 'true' : 'false') . " for $label",
        $expect === \FOG\Pages\HardwareModelManagement::canApply()
    );
}

// The Hosts tab and the unassigned view need host.view as well.
foreach ([
    [HMG_VIEW, ['hardwaremodel.view'], false, 'hardwaremodel.view alone'],
    [HMG_VIEWHOST, ['hardwaremodel.view', 'host.view'], true, 'view and host.view'],
] as list($id, $perms, $expect, $label)) {
    $user->set('id', $id);
    FogTestHarness::setStatic('Authorization', '_permCache', [$id => $perms]);
    $t->check(
        'canSeeHosts() is ' . ($expect ? 'true' : 'false') . " for $label",
        $expect === \FOG\Pages\HardwareModelManagement::canSeeHosts()
    );
    // The sub-menu drops "Hosts With No Model" without host.view.
    $subMenu = new \ReflectionMethod('FOG\\Base\\FOGPage', '_buildSubMenuItems');
    $subMenu->setAccessible(true);
    $keys = array_keys((array)$subMenu->invoke(null, 'hardwaremodel'));
    $t->check(
        'the sub-menu ' . ($expect ? 'has' : 'has no') . " 'unassigned' for $label ("
        . implode(',', $keys) . ')',
        $expect === in_array('unassigned', $keys, true)
    );
}

$t->finish();
