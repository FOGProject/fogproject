<?php
/**
 * Who may use the webhook edit page (?node=webhooks&sub=edit&id=N).
 *
 * THE RISK. The row buttons Edit, Rotate, Test and Deliveries moved to an
 * edit page. A GET of sub=edit resolves to webhook.view, as every edit page
 * does, so the page asks for webhook.edit itself. A viewer with webhook.view
 * alone must see no form, no id lookup and no secret, and every action the
 * page posts must keep the gate its row button had.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and the real permission
 * and CSRF gates, in a php-cgi child per case. The fake database serves one
 * endpoint (id 7, owned by user 51 or by a stranger).
 *
 *  - webhook.view alone: GET sub=edit shows the permission box and no form;
 *    POST sub=webhookedit, webhooktest, webhookrotate and webhookredeliver
 *    are 403; POST sub=edit is 403;
 *  - with no webhook permission, GET sub=edit is 403;
 *  - webhook.view + webhook.edit: GET sub=edit draws the three tabs, the
 *    form data and no secret column; another owner's endpoint answers 404;
 *  - the sub=webhookdelete gate (webhook.delete) is unchanged.
 *
 * DB-free. Needs php-cgi.
 *
 * Usage: php tests/webhook-edit-page-gate.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const WEP_NONE = 51;
const WEP_VIEW = 52;
const WEP_EDIT = 53;
const WEP_DELETE = 54;
const WEP_CREATE = 55;

/**
 * Child: one case, `<sub>:<user>:<method>`.
 *
 * @param string $case the case
 *
 * @return void
 */
function wepChild($case)
{
    list($sub, $userID, $method) = explode(':', $case);
    $isPost = 'POST' === $method;
    FogTestHarness::boot('webhook-edit-page-gate-child');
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
        WEP_NONE => [],
        WEP_VIEW => ['webhook.view'],
        WEP_EDIT => ['webhook.view', 'webhook.edit'],
        WEP_DELETE => ['webhook.view', 'webhook.delete'],
        WEP_CREATE => ['webhook.view', 'webhook.create'],
    ]);
    $x = (array)json_decode((string)($_GET['x'] ?? '[]'), true);
    $owner = empty($x['stranger']) ? (int)$userID : 99;
    // Every statement that writes a webhook table, to prove a refusal wrote
    // nothing.
    $db->responder = function ($sql, $params = []) use ($owner) {
        if (false !== strpos($sql, 'FROM `webhookEndpoints`')
            && !preg_match('/^\s*(DELETE|UPDATE|INSERT)/i', $sql)
        ) {
            return [
                'wepID' => 7,
                'wepOwnerID' => $owner,
                'wepName' => 'probe&amp;hook',
                'wepURL' => 'https://probe.example/hook',
                'wepEvents' => '["task.failed"]',
                'wepEnabled' => 1,
                'wepPaused' => 1,
                'wepDeadCount' => 3,
                'wepSecretHash' => 'HASHVALUE',
                'wepSecretEnc' => 'ENCVALUE',
                'wepPrevSecretEnc' => '',
                'wepPrevSecretExpires' => '',
                'wepCreatedTime' => '2026-01-01 00:00:00',
                'wepCreatedBy' => 'probe',
                'wepApiVersion' => 'v1',
            ];
        }
        return null;
    };
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'wep-token';
    $GLOBALS['node'] = 'webhooks';
    $GLOBALS['sub'] = $sub;
    $GLOBALS['id'] = 7;
    unset($GLOBALS['groupid']);
    ob_start();
    register_shutdown_function(function () use ($db) {
        $out = (string)ob_get_clean();
        $writes = [];
        foreach (array_merge($db->log, $db->pdo->log) as $sql) {
            if (preg_match(
                '/^\s*(INSERT INTO|UPDATE|DELETE(?: \w+)? FROM|DELETE|REPLACE INTO)\s+`webhook\w*`/i',
                $sql
            )) {
                $writes[] = preg_replace('/\s+/', ' ', substr($sql, 0, 100));
            }
        }
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 60000),
            'writes' => $writes,
        ]) . "\n";
    });
    $manager = new \FOG\Base\FOGPageManager();
    $manager->render();
}
if (isset($_GET['case'])) {
    wepChild((string)$_GET['case']);
    exit(0);
}

/**
 * Runs one case under php-cgi.
 *
 * @param string $sub    the sub
 * @param int    $user   the user id
 * @param string $method GET or POST
 * @param array  $x      case data: stranger, form (more POST text)
 *
 * @return array code, body, writes
 */
function wepRun($sub, $user, $method = 'POST', array $x = [])
{
    $case = "$sub:$user:$method";
    $get = 'GET' === $method;
    $raw = $get ? '' : '_csrf=wep-token&webhookid=7' . (string)($x['form'] ?? '');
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
    $errFile = tempnam(sys_get_temp_dir(), 'wep-err-');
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
FogTestHarness::boot('webhook-edit-page-gate');
FogTestHarness::fakeDb();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the webhook edit page gate cases did not run');
    echo "SKIP: no php-cgi binary; the webhook edit page gate cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// The resolver: a GET of sub=edit is a read, a POST of it is an edit, and the
// subs the page posts to keep the gates they had.
$expect = [
    ['edit', false, 'webhook.view'],
    ['edit', true, 'webhook.edit'],
    ['webhookedit', true, 'webhook.edit'],
    ['webhooktest', true, 'webhook.edit'],
    ['webhookrotate', true, 'webhook.edit'],
    ['webhookredeliver', true, 'webhook.edit'],
    ['webhookdeliveries', true, 'webhook.view'],
    ['webhookdelete', true, 'webhook.delete'],
];
foreach ($expect as list($sub, $post, $perm)) {
    $got = \FOG\Auth\Authorization::resolvePagePermission('webhooks', $sub, $post);
    $t->check("'$sub' as " . ($post ? 'POST' : 'GET') . " resolves to $perm (got $got)", $perm === $got);
}

// No webhook permission: the page is refused.
$r = wepRun('edit', WEP_NONE, 'GET');
$t->check('no permission: GET edit is 403 (' . json_encode($r) . ')', 403 === ($r['code'] ?? 0));

// webhook.view alone: the page says so and shows nothing of the endpoint.
$r = wepRun('edit', WEP_VIEW, 'GET');
$body = (string)($r['body'] ?? '');
$t->check(
    'view alone: GET edit shows the permission box and no form (' . substr($body, 0, 200) . ')',
    false !== strpos($body, 'You do not have permission to edit webhooks')
    && false === strpos($body, 'webhook-general')
    && false === strpos($body, 'probe-hook')
    && false === strpos($body, 'probe.example')
);
$r = wepRun('edit', WEP_VIEW, 'GET', ['stranger' => true]);
$t->check(
    'view alone: another owner\'s id answers the same box, so the id is not probed',
    false !== strpos((string)($r['body'] ?? ''), 'You do not have permission to edit webhooks')
);
foreach (['edit', 'webhookedit', 'webhooktest', 'webhookrotate', 'webhookredeliver', 'webhookdelete'] as $sub) {
    $r = wepRun($sub, WEP_VIEW, 'POST');
    $t->check(
        "view alone: POST '$sub' is 403 and writes nothing (" . json_encode($r) . ')',
        403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null)
    );
}
// webhook.delete alone cannot rotate, test or edit.
foreach (['webhookedit', 'webhooktest', 'webhookrotate', 'webhookredeliver'] as $sub) {
    $r = wepRun($sub, WEP_DELETE, 'POST');
    $t->check("delete alone: POST '$sub' is 403 (" . json_encode($r) . ')', 403 === ($r['code'] ?? 0));
}

// webhook.edit: the page is drawn from the endpoint of this owner.
$r = wepRun('edit', WEP_EDIT, 'GET');
$body = (string)($r['body'] ?? '');
$t->check(
    'edit: GET edit draws General, Secret and Deliveries (' . substr($body, 0, 200) . ')',
    false !== strpos($body, 'id="webhook-general"')
    && false !== strpos($body, 'id="webhook-secret"')
    && false !== strpos($body, 'id="webhook-deliveries"')
    && false !== strpos($body, 'id="webhookRedeliverSelected"')
    && false !== strpos($body, 'id="webhook-edit-update"')
    && false !== strpos($body, 'id="webhook-rotate"')
);
$t->check(
    'edit: the form data carries the endpoint, and no secret column is in the page',
    false !== strpos($body, 'probe.example')
    && false === strpos($body, 'HASHVALUE')
    && false === strpos($body, 'ENCVALUE')
);
// A stored name that already holds an entity (probe&amp;hook) must reach the
// form as that text: the data attribute encodes it again, so the browser
// decodes it back to the stored text and not to "probe&hook".
$t->check(
    'edit: an entity in a stored name is encoded again in the fill data',
    false !== strpos($body, 'probe&amp;amp;hook')
);
$t->check(
    'edit: a paused endpoint offers Resume',
    false !== strpos($body, 'id="webhook-edit-resume-row"')
    && false === strpos($body, 'row mb-3 d-none" id="webhook-edit-resume-row"')
);
// The data format (ADR 0051), on both forms.
$options = '<option value="v1" selected>API v1</option><option value="v2">API v2 (preview)</option></select>';
$t->check(
    'edit: the form has the data format, and the fill data its value',
    false !== strpos($body, 'id="webhook-edit-api-version"') && false !== strpos($body, $options)
    && false !== strpos($body, '&quot;apiVersion&quot;:&quot;v1&quot;')
);
$list = (string)(wepRun('index', WEP_CREATE, 'GET')['body'] ?? '');
$t->check(
    'create: the form has the data format, with v1 selected (' . substr($list, 0, 200) . ')',
    false !== strpos($list, 'id="webhook-create-api-version"') && false !== strpos($list, $options)
);
$r = wepRun('webhookedit', WEP_EDIT, 'POST', ['form' => '&apiVersion=v2']);
$t->check(
    'edit: a POST of v2 writes the column and no other (' . json_encode($r) . ')',
    200 === ($r['code'] ?? 0) && 1 === count((array)$r['writes'])
    && false !== strpos($r['writes'][0], '`wepApiVersion`') && false === strpos($r['writes'][0], '`wepURL`')
);
$r = wepRun('webhookedit', WEP_EDIT, 'POST', ['form' => '&apiVersion=v3']);
$t->check('edit: a POST of v3 is refused and writes nothing (' . json_encode($r) . ')', 400 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null));
$r = wepRun('webhookedit', WEP_VIEW, 'POST', ['form' => '&apiVersion=v2']);
$t->check('view alone: a POST of v2 is 403 and writes nothing', 403 === ($r['code'] ?? 0) && [] === ($r['writes'] ?? null));
$r = wepRun('edit', WEP_EDIT, 'GET', ['stranger' => true]);
$t->check(
    'edit: another owner\'s endpoint is 404 and not drawn (' . json_encode($r) . ')',
    404 === ($r['code'] ?? 0) && false === strpos((string)($r['body'] ?? ''), 'probe.example')
);

$t->finish();
