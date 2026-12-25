<?php
/**
 * The version page shows the automatic update box, and only a user who may see
 * that page may download the update log (#3667).
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() with the real permission
 * gate, and the real management/index.php for the signed-out cases, in a
 * php-cgi child per case. So the status, the headers and the body are what a
 * browser gets.
 *
 *  - with settings.view: 200, plain text, an attachment with a fixed name,
 *    nosniff, and the bytes of the file, whitespace included;
 *  - no name or path from the request changes what is sent;
 *  - without settings.view: 403 for an XHR, a redirect for a browser, no log;
 *  - signed out: 401 JSON for an XHR, the sign-in page for a browser, no log;
 *  - the version page has the box, with the log in its closed section.
 *
 * UpdateStatus reads fixed paths that root owns. A child loads the real source
 * with those paths and that owner replaced, and nothing else.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/update-log-page.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const ULP_NONE = 61;
const ULP_VIEW = 62;
const ULP_LOG = " * Backing up database............Done\n   two   spaces\nResult: success.\n";

/**
 * Child: prepare one case, `<sub>:<user>:<xhr>`. User 0 is signed out.
 *
 * @param string $case the case
 *
 * @return bool true when the user is signed in
 */
function ulpPrepare($case)
{
    list($sub, $userID, $xhr) = explode(':', $case);
    FogTestHarness::boot('update-log-page-child');
    // What commons/base.inc.php and the System class define.
    foreach ([
        'FOG_CSP_NONCE' => 'ulp', 'FOG_VERSION' => '1.9.0-test', 'FOG_CHANNEL' => 'Beta',
        'FOG_COMMIT' => '', 'FOG_COMMIT_TIME' => '', 'FOG_BCACHE_VER' => 1,
    ] as $name => $value) {
        define($name, $value);
    }
    $db = FogTestHarness::fakeDb();
    $db->pdo->rowCount = 0;
    $db->pdo->countValue = 0;
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'GET');
    FogTestHarness::setStatic('FOGBase', 'post', false);
    FogTestHarness::setStatic('FOGBase', 'ajax', '1' === $xhr);

    $files = [
        'conf' => "channel=beta\nfos_channel=latest\nenabled=1\n",
        'json' => '{"ended": "2026-12-23T09:12:00Z", "result": "success", "version_after": "1.9.0-beta.11"}',
        'log' => ULP_LOG,
    ];
    foreach ($files as $name => $text) {
        file_put_contents(FOG_CACHE_DIR . "/$name", $text);
    }
    $source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Util/UpdateStatus.php');
    $source = str_replace(
        ["'/etc/fog/update.conf'", "'/var/lib/fog/update-status.json'", "'/var/lib/fog/update-log.txt'", 'int $owner = 0'],
        [
            var_export(FOG_CACHE_DIR . '/conf', true),
            var_export(FOG_CACHE_DIR . '/json', true),
            var_export(FOG_CACHE_DIR . '/log', true),
            'int $owner = ' . posix_geteuid(),
        ],
        $source,
        $count
    );
    if (4 !== $count) {
        echo "UpdateStatus.php does not name its three paths and its owner once each: $count";
        exit(1);
    }
    eval(substr($source, strlen('<?php')));

    $GLOBALS['node'] = 'about';
    $GLOBALS['sub'] = $sub;
    if ('0' !== $userID) {
        $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
        foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
            FogTestHarness::setStatic($cls, 'FOGUser', $user);
        }
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        ULP_NONE => ['host.view', 'task.view'],
        ULP_VIEW => ['settings.view'],
    ]);
    return '0' !== $userID;
}

if (isset($_GET['case'])) {
    if (ulpPrepare((string)$_GET['case'])) {
        // As commons/base.inc.php: the buffer that collapses whitespace.
        ob_start(['Initiator', 'sanitizeOutput']);
        (new \FOG\Base\FOGPageManager())->render();
        exit(0);
    }
    // Signed out. The harness did the work of the two requires.
    $HookManager = FogTestHarness::getStatic('FOGBase', 'HookManager');
    $index = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/index.php');
    eval(str_replace(
        ['<?php', 'declare(strict_types=1);', "require '../commons/base.inc.php';", "require '../commons/text.php';"],
        '',
        $index
    ));
    exit(0);
}

$t = new FogChecks();
if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the update log page cases did not run');
    $t->skip('no php-cgi binary; the update log page cases cannot be driven');
}

/**
 * Runs one case.
 *
 * @param string $sub   the sub
 * @param int    $user  the user id, 0 for signed out
 * @param bool   $xhr   whether it is an XHR
 * @param string $query more query string
 *
 * @return array status, headers, body, log, raw
 */
function ulpRun($sub, $user, $xhr, $query = '')
{
    $case = "$sub:$user:" . (int)$xhr;
    return problemCgi(__FILE__, $case, [
        'QUERY_STRING' => 'case=' . rawurlencode($case) . $query,
        'HTTP_ACCEPT' => $xhr ? '*/*' : 'text/html',
    ]);
}
$secret = 'Backing up database';

// Without an entry, the naming convention decides, and a new sub can change it.
FogTestHarness::boot('update-log-page');
$map = (new \ReflectionClassConstant(\FOG\Auth\Authorization::class, 'SUB_OVERRIDES'))->getValue();
$t->check('the permission map names the download', 'settings.view' === ($map['settings']['updatelog'] ?? null));

// ---------------------------------------------------------- with settings.view
foreach ([
    'the download' => '',
    'a download with a path in the request' => '&log=/etc/passwd&file=/etc/passwd&id=../../etc/passwd',
] as $label => $query) {
    $r = ulpRun('updatelog', ULP_VIEW, false, $query);
    $t->check("$label answers 200 (got {$r['status']}: " . substr($r['raw'], 0, 300) . ')', 200 === $r['status']);
    $t->check("$label is the file, byte for byte", ULP_LOG === $r['body']);
    $t->check("$label is plain text", 'text/plain; charset=utf-8' === ($r['headers']['content-type'] ?? ''));
    $t->check(
        "$label is an attachment with a fixed name",
        'attachment; filename="fog-update-log.txt"' === ($r['headers']['content-disposition'] ?? '')
    );
    $t->check("$label is not sniffed", 'nosniff' === ($r['headers']['x-content-type-options'] ?? ''));
}

$r = ulpRun('version', ULP_VIEW, true);
$t->check(
    'the version page has the box and the closed log section',
    200 === $r['status'] && false !== strpos($r['body'], 'Automatic updates')
    && 1 === preg_match('#<details><summary>Update log</summary>.*' . $secret . '#s', $r['body'])
);
foreach (['Installed FOS boot files', 'id="nodekernvers"'] as $box) {
    $t->check("the version page still has $box", false !== strpos($r['body'], $box));
}

$r = ulpRun('home', ULP_VIEW, true);
$t->check(
    'the address of the menu entry, sub=home, still shows the version page',
    200 === $r['status'] && false !== strpos($r['body'], 'id="fog-update-information"')
);

// ------------------------------------------------------- without settings.view
foreach (['updatelog', 'version'] as $sub) {
    $r = ulpRun($sub, ULP_NONE, true);
    $t->check(
        "$sub: an XHR without the permission is refused (got {$r['status']})",
        403 === $r['status'] && false === strpos($r['raw'], $secret)
    );
    $r = ulpRun($sub, ULP_NONE, false);
    $t->check(
        "$sub: a browser without the permission is sent away (got {$r['status']})",
        in_array($r['status'], [302, 303, 307, 308], true) && false === strpos($r['raw'], $secret)
    );
}

// ----------------------------------------------------------------- signed out
$r = ulpRun('updatelog', 0, true);
$t->check(
    "signed out, an XHR gets the 401 of every page (got {$r['status']})",
    401 === $r['status'] && isset(json_decode($r['body'], true)['error']) && false === strpos($r['raw'], $secret)
);
$r = ulpRun('updatelog', 0, false);
$t->check(
    'signed out, a browser gets the sign-in page: ' . substr($r['raw'], 0, 300) . $r['log'],
    false !== strpos($r['body'], 'type="password"') && false === strpos($r['raw'], $secret)
    && !isset($r['headers']['content-disposition'])
);

$t->finish();
