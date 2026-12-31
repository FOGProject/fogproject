<?php
/**
 * Who may use the Hardware Manufacturers page (#2651, ADR 0056 D9).
 *
 * THE RISK. The manufacturers moved out of the Hardware Models page into a
 * node of their own. The node has no permission node: Authorization maps it
 * onto hardwaremodel, and every sub resolves in SUB_OVERRIDES['hardwaremodel'].
 * Each sub must take the verb the same action took on the old page: a rename
 * is edit, adding an alias is create, removing aliases and deleting a
 * manufacturer are delete. A role with hardwaremodel.view alone must not be
 * able to rename, add or delete.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real permission
 * and CSRF gates, in a php-cgi child per case, as a POST with a valid CSRF
 * token (a GET for the read subs). The fake database logs every statement.
 *
 *  - with no hardwaremodel permission, and with host.edit alone, every sub is
 *    refused with 403 and writes nothing;
 *  - with hardwaremodel.view alone, the read subs answer and every write sub
 *    is refused with 403;
 *  - with one verb added to view, only the subs of that verb are let through;
 *  - a delete and a delete selected of a manufacturer that a rule names
 *    answer 409 and the count, and delete nothing;
 *  - the alias delete names the manufacturer as well as the ids;
 *  - the sub map names every public sub the page adds.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/hardware-manufacturer-page-gate.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const HMF_NONE = 41;
const HMF_HOSTEDIT = 42;
const HMF_VIEW = 43;
const HMF_CREATE = 44;
const HMF_EDIT = 45;
const HMF_DELETE = 46;

/**
 * Child: one case, `<sub>:<user>:<method>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function hmfChild($case)
{
    list($sub, $userID, $method) = explode(':', $case);
    $isPost = 'POST' === $method;
    FogTestHarness::boot('hardware-manufacturer-page-gate-child');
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
        HMF_NONE => [],
        HMF_HOSTEDIT => ['host.edit', 'host.view'],
        HMF_VIEW => ['hardwaremodel.view'],
        HMF_CREATE => ['hardwaremodel.view', 'hardwaremodel.create'],
        HMF_EDIT => ['hardwaremodel.view', 'hardwaremodel.edit'],
        HMF_DELETE => ['hardwaremodel.view', 'hardwaremodel.delete'],
    ]);
    // The rule count of the manufacturer and the aliases it holds, per case.
    $x = (array)json_decode((string)($_GET['x'] ?? '[]'), true);
    if ('edit' === $sub && $isPost) {
        $GLOBALS['tab'] = 'hardwaremanufacturer-general';
    }
    // The statements that delete an alias, with their bound values.
    $GLOBALS['hmfAliasDeletes'] = [];
    $db->responder = function ($sql, $params = []) use ($x) {
        if (preg_match('/^\s*DELETE\b.*hardwareManufacturerAliases/is', $sql)) {
            $GLOBALS['hmfAliasDeletes'][] = [
                'sql' => preg_replace('/\s+/', ' ', $sql),
                'params' => array_values((array)$params),
            ];
        }
        // The id read of Route::deletemass(), which destroy() reaches
        // (#3158): a list of rows, where the row load below is one row.
        if (0 === strpos(ltrim($sql), 'SELECT `hwfID` FROM `hardwareManufacturers`')) {
            return [['hwfID' => 7]];
        }
        // The Recently Deleted arm locks the whole rows it copies (#3158,
        // unit 2): a list of rows too.
        if (preg_match('/^\s*SELECT \* FROM `hardwareManufacturers`.*FOR UPDATE/s', $sql)) {
            return [['hwfID' => 7, 'hwfName' => 'probe-maker']];
        }
        if (false !== strpos($sql, 'FROM `hardwareManufacturers`')) {
            return ['hwfID' => 7, 'hwfName' => 'probe-maker'];
        }
        if (false !== strpos($sql, 'FROM `hardwareManufacturerAliases`')
            && false === stripos($sql, 'DELETE')
        ) {
            return !empty($x['aliasRows']) ? [['hwaID' => 70]] : [];
        }
        return null;
    };
    // The page's own reads go through prepare(); the count is what
    // HardwareManufacturer::assertNoRulesLeft() reads.
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = (int)($x['rules'] ?? 0);
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'hmf-token';
    // The old Manufacturers URL of the Hardware Models node.
    $GLOBALS['node'] = empty($x['oldurl']) ? 'hardwaremanufacturer' : 'hardwaremodel';
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 7;
    if (!empty($x['oldurl'])) {
        // The old URL carries no id, and the hardwaremodel page binds one.
        unset($GLOBALS['id']);
    }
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
        $location = '';
        foreach (headers_list() as $header) {
            if (0 === stripos($header, 'Location:')) {
                $location = trim(substr($header, 9));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'location' => $location,
            'body' => substr($out, 0, 300),
            'aliasDeletes' => $GLOBALS['hmfAliasDeletes'],
            'writes' => $writes,
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}

if (isset($_GET['case'])) {
    hmfChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub    the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 * @param array  $x      case data: post fields, rules, aliasRows
 *
 * @return array code, body, writes
 */
function hmfRun($sub, $user, $method = 'POST', array $x = [])
{
    $case = "$sub:$user:$method";
    $get = 'GET' === $method;
    $raw = $get ? '' : '_csrf=hmf-token'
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
    $errFile = tempnam(sys_get_temp_dir(), 'hmf-err-');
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
FogTestHarness::boot('hardware-manufacturer-page-gate');
FogTestHarness::fakeDb();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the hardware manufacturer page gate cases did not run');
    echo "SKIP: no php-cgi binary; the hardware manufacturer page gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// The node maps onto the hardwaremodel gate and has no node of its own.
$aliases = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'NODE_ALIASES'))->getValue();
$t->check(
    'hardwaremanufacturer is an alias of hardwaremodel',
    'hardwaremodel' === ($aliases['hardwaremanufacturer'] ?? null)
);

// The verb of every sub, from the real resolver, as GET and as POST.
$verbs = [
    '' => ['view', 'view'],
    'list' => ['view', 'view'],
    'getList' => ['view', 'view'],
    'getAliasList' => ['view', 'view'],
    'getRuleList' => ['view', 'view'],
    'add' => ['create', 'create'],
    'addModal' => ['create', 'create'],
    'edit' => ['view', 'edit'],
    'addalias' => ['create', 'create'],
    'deletealias' => ['delete', 'delete'],
    'delete' => ['delete', 'delete'],
    'deletemulti' => ['delete', 'delete'],
];
foreach ($verbs as $sub => $pair) {
    foreach ([false => $pair[0], true => $pair[1]] as $post => $verb) {
        $got = \FOG\Auth\Authorization::resolvePagePermission('hardwaremanufacturer', $sub, (bool)$post);
        $t->check(
            "'$sub' as " . ($post ? 'POST' : 'GET') . " resolves to hardwaremodel.$verb (got $got)",
            "hardwaremodel.$verb" === $got
        );
    }
}

// The map names every public sub the page itself adds (not the ones FOGPage
// gives every page). Read from the source, so a new sub with no map entry
// fails here.
$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/HardwareManufacturerManagement.php'
);
preg_match_all('/^    public function ([a-zA-Z]+)\(/m', $source, $m);
$named = [];
foreach ($m[1] as $method) {
    $base = preg_replace('/(Post|Ajax)$/', '', $method);
    if ('__construct' !== $base) {
        $named[strtolower($base)] = true;
    }
}
$map = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'SUB_OVERRIDES'))->getValue();
$missing = [];
foreach (array_keys($named) as $sub) {
    // The page-section methods (hardwaremanufacturerGeneral and its tabs) are
    // not subs a request names: the dispatcher reaches them only through
    // edit().
    if (0 === strpos($sub, 'hardwaremanufacturer') || 'index' === $sub) {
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

// What each case sends. A post that reaches the handler is not a 403 whatever
// the handler then answers.
$reads = ['', 'list', 'edit', 'getList', 'getAliasList', 'getRuleList', 'add', 'addModal'];
$writes = ['add', 'edit', 'addalias', 'deletealias', 'delete', 'deletemulti'];
$post = [
    'add' => ['hardwaremanufacturer' => 'probe-new'],
    'edit' => ['hardwaremanufacturer' => 'probe-renamed'],
    'addalias' => ['alias' => 'probe-alias'],
    'deletealias' => ['remitems' => [70]],
    'delete' => [],
    'deletemulti' => ['remitems' => [7]],
];

// Refused: no hardwaremodel permission, and host.edit alone.
foreach ([HMF_NONE => 'no permission', HMF_HOSTEDIT => 'host.edit alone'] as $user => $who) {
    foreach ($reads as $sub) {
        $r = hmfRun($sub, $user, 'GET');
        $t->check(
            "$who: GET '$sub' is 403 (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
    foreach ($writes as $sub) {
        $r = hmfRun($sub, $user, 'POST', ['post' => $post[$sub]]);
        $t->check(
            "$who: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
        );
    }
}

// hardwaremodel.view alone: the reads answer, the creates are refused, and
// no write goes through.
foreach ($reads as $sub) {
    $r = hmfRun($sub, HMF_VIEW, 'GET');
    if (in_array($sub, ['add', 'addModal'], true)) {
        $t->check(
            "view alone: GET '$sub' is 403, it needs create (" . json_encode($r) . ')',
            403 === ($r['code'] ?? 0)
        );
        continue;
    }
    $t->check(
        "view alone: GET '$sub' is not 403 (" . json_encode($r) . ')',
        403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
    );
}
foreach ($writes as $sub) {
    $r = hmfRun($sub, HMF_VIEW, 'POST', ['post' => $post[$sub]]);
    $t->check(
        "view alone: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}

// One verb on top of view lets through the subs of that verb and no other.
$byVerb = [
    HMF_CREATE => ['create', ['add', 'addalias']],
    HMF_EDIT => ['edit', ['edit']],
    HMF_DELETE => ['delete', ['deletealias', 'delete', 'deletemulti']],
];
foreach ($byVerb as $user => list($verb, $allowed)) {
    foreach ($writes as $sub) {
        $r = hmfRun($sub, $user, 'POST', ['post' => $post[$sub], 'aliasRows' => true]);
        if (in_array($sub, $allowed, true)) {
            $t->check(
                "hardwaremodel.$verb: POST '$sub' is let through (" . json_encode($r) . ')',
                403 !== ($r['code'] ?? 0) && 0 !== strpos((string)($r['body'] ?? ''), 'NO MARKER')
            );
        } else {
            $t->check(
                "hardwaremodel.$verb: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
                403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
            );
        }
    }
}

// The 409 of a manufacturer that a rule names, on delete. (Delete selected
// goes through Route::deletemass(), which the fake database cannot drive:
// hardware-manufacturer-page-db.test.php reads its 409.)
$r = hmfRun('delete', HMF_DELETE, 'POST', ['post' => [], 'rules' => 3]);
$t->check(
    "'delete' of a manufacturer that 3 rules name is 409 with the count, no write ("
    . json_encode($r) . ')',
    409 === ($r['code'] ?? 0)
        && false !== strpos((string)($r['body'] ?? ''), '3 rule(s) still name')
        && [] === ($r['writes'] ?? null)
);
// With no rule the delete reaches the table.
$r = hmfRun('delete', HMF_DELETE, 'POST', ['post' => [], 'rules' => 0]);
$t->check(
    "'delete' of a manufacturer no rule names deletes the row (" . json_encode($r) . ')',
    [] !== ($r['writes'] ?? [])
        && false !== strpos(implode(' ', (array)$r['writes']), 'DELETE FROM `hardwareManufacturers`')
);
// An empty selection never reaches the delete as a filter.
$r = hmfRun('deletemulti', HMF_DELETE, 'POST', ['post' => ['remitems' => []]]);
$t->check(
    "'deletemulti' with nothing selected is 400 and writes nothing (" . json_encode($r) . ')',
    400 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
);

// The alias delete is scoped by the manufacturer of the URL (id 7) and by the
// ids, in the same statement, so another manufacturer's alias is not removed.
$r = hmfRun('deletealias', HMF_DELETE, 'POST', ['post' => ['remitems' => [70]], 'aliasRows' => true]);
$scoped = array_filter(
    (array)($r['aliasDeletes'] ?? []),
    function ($d) {
        return false !== strpos($d['sql'], 'hwaManufacturerID')
            && false !== strpos($d['sql'], 'hwaID')
            && in_array(7, array_map('intval', $d['params']), true)
            && in_array(70, array_map('intval', $d['params']), true);
    }
);
$t->check(
    'deletealias deletes by the alias ids and the manufacturer (' . json_encode($r['aliasDeletes'] ?? null) . ')',
    count($scoped) >= 1
);
// An id that is not an alias of this manufacturer: nothing is deleted.
$r = hmfRun('deletealias', HMF_DELETE, 'POST', ['post' => ['remitems' => [99]], 'aliasRows' => false]);
$t->check(
    'deletealias of an id that is no alias of the manufacturer is 404 and deletes nothing ('
    . json_encode($r) . ')',
    404 === ($r['code'] ?? 0) && [] === ($r['aliasDeletes'] ?? null)
);

// The old Manufacturers URL of the Hardware Models node redirects to the list
// of the new node, for a holder of hardwaremodel.view and for nobody else.
$r = hmfRun('manufacturers', HMF_VIEW, 'GET', ['oldurl' => true]);
$t->check(
    '?node=hardwaremodel&sub=manufacturers redirects to node=hardwaremanufacturer&sub=list ('
    . json_encode($r) . ')',
    in_array($r['code'] ?? 0, [301, 302, 303, 307, 308], true)
        && false !== strpos((string)($r['location'] ?? ''), 'node=hardwaremanufacturer&sub=list')
        && false === strpos((string)($r['location'] ?? ''), 'node=hardwaremodel')
);
$r = hmfRun('manufacturers', HMF_NONE, 'GET', ['oldurl' => true]);
$t->check(
    'the old Manufacturers URL is 403 without hardwaremodel.view (' . json_encode($r) . ')',
    403 === ($r['code'] ?? 0) && '' === (string)($r['location'] ?? '')
);

// The sidebar: the Manufacturers item of Hardware Models links to the new
// node, and is the active one while that node is shown.
$sideUser = (new \FOG\Items\User())->set('id', HMF_VIEW)->set('name', 'probe');
foreach (['FOGBase', 'Authorization'] as $cls) {
    FogTestHarness::setStatic($cls, 'FOGUser', $sideUser);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [HMF_VIEW => ['hardwaremodel.view']]);
$menu = new \ReflectionMethod(\FOG\Base\FOGPage::class, '_renderMenuNode');
$menu->setAccessible(true);
$sidebar = static function ($onNode, $onSub) use ($menu) {
    $GLOBALS['node'] = $onNode;
    $GLOBALS['sub'] = $onSub;
    ob_start();
    $menu->invoke(null, 'hardwaremodel', 'Hardware Models');
    return (string)ob_get_clean();
};
$html = $sidebar('hardwaremanufacturer', 'list');
$t->check(
    'sidebar: the Manufacturers item links to node=hardwaremanufacturer&sub=list',
    1 === preg_match('/<a class="nav-link ajax-page-link[^"]*" href="[^"]*node=hardwaremanufacturer&sub=list"[^>]*>/', $html)
);
$t->check(
    'sidebar: no item still links to node=hardwaremodel&sub=manufacturers',
    false === strpos($html, 'node=hardwaremodel&sub=manufacturers')
);
$t->check(
    'sidebar: the Manufacturers item is active on the new node, and the Models item is not',
    1 === preg_match('/<a class="nav-link ajax-page-link active" href="[^"]*node=hardwaremanufacturer&sub=list"[^>]*>/', $html)
        && 0 === preg_match('/<a class="nav-link ajax-page-link active" href="[^"]*node=hardwaremodel&sub=list"[^>]*>/', $html)
);
$html = $sidebar('hardwaremodel', 'list');
$t->check(
    'sidebar: on the models list the Manufacturers item is not active',
    0 === preg_match('/<a class="nav-link ajax-page-link active" href="[^"]*node=hardwaremanufacturer&sub=list"[^>]*>/', $html)
);

$t->finish();
