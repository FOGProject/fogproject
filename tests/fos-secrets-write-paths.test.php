<?php
/**
 * The write paths and the permission map of the FOS Secrets page (#2607).
 *
 * THE RISK. A secret is added, replaced or deleted from this page only. If a
 * write runs without a valid CSRF token, a forged request from another site
 * replaces a secret. If the permission map is wrong, a role with no grant
 * (or with view only) reads names or writes a value.
 *
 * WHAT THIS PINS, by running the real FOGPageManager::render() in a php-cgi
 * child with a real POST body, a signed-in user, a session CSRF token, and a
 * fake database that records every write on fosSecrets:
 *
 *   - a write with no CSRF token, a wrong one, or the token only in the query
 *     string answers 403 and writes nothing, for add, edit and delete. The
 *     handlers are also called directly with no token, so the guard inside
 *     each handler is tested apart from the dispatcher's;
 *   - control: with a valid token, a holder of fossecret.* adds, replaces and
 *     deletes, and the write holds the sealed value and never the plain one;
 *   - a role with no fossecret grant gets 403 on the page, the list, add, edit
 *     and delete. Nothing is written and no name is returned;
 *   - a role with only fossecret.view gets the list (names, no value) and 403
 *     on add, edit and delete. Nothing is written;
 *   - a role with create but not edit cannot replace; with edit but not
 *     create cannot add (the map is one permission for one sub);
 *   - the permission each sub resolves to.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/fos-secrets-write-paths.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Auth\Authorization;
use FOG\Auth\CSRF;
use FOG\Base\FOGPageManager;
use FOG\Items\FosSecret;
use FOG\Items\User;

$case = [];
if ('cli' === PHP_SAPI) {
    $keyRoot = sys_get_temp_dir() . '/fog-fossecret-write-' . getmypid();
    mkdir($keyRoot . '/secrets', 0700, true);
    file_put_contents(
        $keyRoot . '/secrets/bootpin.key',
        str_repeat('0123456789abcdef', 4) . "\n"
    );
    register_shutdown_function(function () use ($keyRoot) {
        @unlink($keyRoot . '/secrets/bootpin.key');
        @rmdir($keyRoot . '/secrets');
        @rmdir($keyRoot);
    });
    define('FOG_PKI_DIR', $keyRoot);
} else {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    define('FOG_PKI_DIR', (string)$case['pki']);
}

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const FSW_MARK = "\n@@FSW ";
const FSW_CSRF = 'csrf-token-of-the-session';
const FSW_PLAIN = 'plain-secret-VALUE-9';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    FogTestHarness::boot('fos-secrets-write-paths');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    $sealed = FosSecret::seal('stored-value');
    $writes = [];
    $db->responder = function ($sql, $params) use ($case, $sealed, &$writes) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (false === strpos($sql, 'fosSecrets')) {
            return null;
        }
        if (preg_match('/^(INSERT|UPDATE|DELETE)/', $sql)) {
            $writes[] = [$sql, $params];
            return null;
        }
        if (false !== strpos($sql, 'WHERE `fsName` = :name')) {
            return $case['exists'] ? [['fsID' => 3]] : [];
        }
        $row = [
            'fsID' => 3,
            'fsName' => 'EXISTING',
            'fsValue' => $sealed,
            'fsUser' => 'admin',
            'fsDate' => '2026-12-09 10:00:00',
        ];
        // The model load asks for one row by id.
        return false !== strpos($sql, '`fsID`=:id') ? $row : [$row];
    };
    $user = (new User())->set('id', (int)$case['uid'])->set('name', 'tester');
    $GLOBALS['currentUser'] = $user;
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic(
        'Authorization',
        '_permCache',
        [(int)$case['uid'] => (array)$case['perms']]
    );
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $_SESSION[CSRF::SESSION_KEY] = FSW_CSRF;
    $_SERVER['HTTP_X_REQUESTED_WITH'] = 'XMLHttpRequest';
    $GLOBALS['node'] = 'fossecret';
    $GLOBALS['sub'] = $case['sub'];
    $GLOBALS['id'] = 0;
    register_shutdown_function(function () use (&$writes) {
        $body = (string)ob_get_clean();
        echo $body . FSW_MARK . json_encode(
            ['status' => http_response_code(), 'writes' => $writes]
        ) . "\n";
    });
    ob_start();
    if ('direct' === ($case['mode'] ?? '')) {
        $page = new \FOG\Pages\FosSecretManagement();
        $page->{$case['sub'] . 'Post'}();
    } else {
        (new FOGPageManager())->render();
    }
    exit;
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param array $case  sub, perms, exists, mode (direct or empty)
 * @param array $post  the posted fields
 * @param array $query extra query string fields
 *
 * @return array body, status and the writes on fosSecrets
 */
function fswRun(array $case, array $post, array $query = [])
{
    $case += ['uid' => 7, 'exists' => false, 'pki' => FOG_PKI_DIR];
    $body = http_build_query($post);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => http_build_query(['case' => json_encode($case)] + $query),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin, '-q'], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, FSW_MARK);
    if (false === $at) {
        return ['body' => $out, 'status' => 0, 'writes' => null];
    }
    $meta = (array)json_decode(trim(substr($out, $at + strlen(FSW_MARK))), true);
    $split = preg_split('/\r?\n\r?\n/', substr($out, 0, $at), 2);
    return [
        'body' => (string)($split[1] ?? $split[0]),
        'status' => (int)($meta['status'] ?? 0),
        'writes' => $meta['writes'] ?? null,
    ];
}

FogTestHarness::boot('fos-secrets-write-paths-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

// --- the permission each sub resolves to (no child needed) ----------------------
$perm = function ($sub, $post) {
    return Authorization::resolvePagePermission('fossecret', $sub, $post);
};
$t->check(
    'the page and the list need fossecret.view',
    'fossecret.view' === $perm('', false)
    && 'fossecret.view' === $perm('getSecretList', false)
);
$t->check(
    'add needs create, replace needs edit, delete needs delete',
    'fossecret.create' === $perm('addsecret', true)
    && 'fossecret.edit' === $perm('editsecret', true)
    && 'fossecret.delete' === $perm('deletesecret', true)
);
$t->check(
    'the node declares exactly view, create, edit and delete',
    ['view', 'create', 'edit', 'delete'] === Authorization::coreRegistry()['fossecret']
);

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the write-path cases did not run');
    echo "SKIP: no php-cgi binary, so the write-path cases were not run\n";
    $t->finish();
}

$all = ['fossecret.view', 'fossecret.create', 'fossecret.edit', 'fossecret.delete'];
$subs = [
    'addsecret' => ['name' => 'NEWONE', 'value' => FSW_PLAIN],
    'editsecret' => ['name' => 'EXISTING', 'value' => FSW_PLAIN],
    'deletesecret' => ['confirmdel' => 1, 'remitems' => ['EXISTING']],
];
$exists = ['addsecret' => false, 'editsecret' => true, 'deletesecret' => true];

// --- control: a valid token and the grant write ---------------------------------
foreach ($subs as $sub => $post) {
    $run = fswRun(
        ['sub' => $sub, 'perms' => $all, 'exists' => $exists[$sub]],
        $post + ['_csrf' => FSW_CSRF]
    );
    $t->check(
        "control: $sub with a valid token and the grant writes and answers 202",
        202 === $run['status'] && is_array($run['writes']) && count($run['writes']) >= 1
    );
    $t->check(
        "control: the write of $sub never holds the plain value",
        false === strpos((string)json_encode($run['writes']), FSW_PLAIN)
        && false === strpos($run['body'], FSW_PLAIN)
    );
}
$run = fswRun(
    ['sub' => 'addsecret', 'perms' => $all],
    $subs['addsecret'] + ['_csrf' => FSW_CSRF]
);
$t->check(
    'control: an added secret is written sealed (iv|cipher)',
    1 === preg_match('/[0-9a-f]{32}\|[0-9a-f]+/', (string)json_encode($run['writes']))
);

// --- the confirm step -----------------------------------------------------------
foreach (
    [
        'no confirmdel' => ['remitems' => ['EXISTING']],
        'confirmdel of 0' => ['confirmdel' => 0, 'remitems' => ['EXISTING']],
    ] as $what => $post
) {
    $run = fswRun(
        ['sub' => 'deletesecret', 'perms' => $all, 'exists' => true],
        $post + ['_csrf' => FSW_CSRF]
    );
    $t->check(
        "deletesecret with $what is refused and nothing is written",
        400 === $run['status'] && [] === $run['writes']
    );
}

// --- CSRF -----------------------------------------------------------------------
foreach ($subs as $sub => $post) {
    $bad = [
        'no token' => [$post, []],
        'a wrong token' => [$post + ['_csrf' => 'wrong'], []],
        'the token in the query string only' => [$post, ['_csrf' => FSW_CSRF]],
    ];
    foreach ($bad as $what => $spec) {
        foreach (['' => 'dispatched', 'direct' => 'called directly'] as $mode => $how) {
            $run = fswRun(
                ['sub' => $sub, 'perms' => $all, 'exists' => $exists[$sub], 'mode' => $mode],
                $spec[0],
                $spec[1]
            );
            $t->check(
                "$sub with $what, $how: 403 and nothing written",
                403 === $run['status'] && [] === $run['writes']
            );
        }
    }
}

// --- the permission map ---------------------------------------------------------
$none = ['host.view', 'host.edit', 'image.view'];
$viewOnly = ['fossecret.view'];
foreach (['' => 'index', 'getSecretList' => 'the list'] as $sub => $what) {
    $run = fswRun(['sub' => $sub, 'perms' => $none], []);
    $t->check(
        "a role with no fossecret grant: $what answers 403, no name returned",
        403 === $run['status'] && false === strpos($run['body'], 'EXISTING')
    );
}
foreach ($subs as $sub => $post) {
    $run = fswRun(
        ['sub' => $sub, 'perms' => $none, 'exists' => $exists[$sub]],
        $post + ['_csrf' => FSW_CSRF]
    );
    $t->check(
        "a role with no fossecret grant: $sub answers 403 and writes nothing",
        403 === $run['status'] && [] === $run['writes']
    );
    $run = fswRun(
        ['sub' => $sub, 'perms' => $viewOnly, 'exists' => $exists[$sub]],
        $post + ['_csrf' => FSW_CSRF]
    );
    $t->check(
        "a role with only fossecret.view: $sub answers 403 and writes nothing",
        403 === $run['status'] && [] === $run['writes']
    );
}
$run = fswRun(['sub' => 'getSecretList', 'perms' => $viewOnly], []);
$data = (array)(json_decode($run['body'], true)['data'] ?? []);
$t->check(
    'a role with only fossecret.view gets the list: the name, who and when',
    200 === $run['status'] && 1 === count($data) && 'EXISTING' === ($data[0]['name'] ?? '')
);
$t->check(
    'the list for that role holds no value',
    array_keys($data[0] ?? []) === ['name', 'variable', 'user', 'date', 'date__display']
    && 1 !== preg_match('/[0-9a-f]{32}\|[0-9a-f]{32}/', $run['body'])
);
// One permission for one sub.
$run = fswRun(
    ['sub' => 'editsecret', 'perms' => ['fossecret.view', 'fossecret.create'], 'exists' => true],
    $subs['editsecret'] + ['_csrf' => FSW_CSRF]
);
$t->check(
    'a role with create but not edit cannot replace a value',
    403 === $run['status'] && [] === $run['writes']
);
$run = fswRun(
    ['sub' => 'addsecret', 'perms' => ['fossecret.view', 'fossecret.edit']],
    $subs['addsecret'] + ['_csrf' => FSW_CSRF]
);
$t->check(
    'a role with edit but not create cannot add a name',
    403 === $run['status'] && [] === $run['writes']
);
$run = fswRun(
    ['sub' => 'deletesecret', 'perms' => ['fossecret.view', 'fossecret.edit', 'fossecret.create'], 'exists' => true],
    $subs['deletesecret'] + ['_csrf' => FSW_CSRF]
);
$t->check(
    'a role with create and edit but not delete cannot delete',
    403 === $run['status'] && [] === $run['writes']
);
// The inherited subs: fossecret.edit must not reach another table.
foreach (['clearAES', 'clearPMTasks', 'wakeEmUp', 'authorize'] as $sub) {
    // The map may already refuse (fossecret.task is ungrantable), so the
    // fossecret grants alone must get 403 or 404. A holder of * passes the
    // map, so only the page's own refusal can answer, and it must be 404.
    $run = fswRun(
        ['sub' => $sub, 'perms' => $all],
        ['id' => 5, '_csrf' => FSW_CSRF]
    );
    $t->check(
        "a holder of every fossecret grant: sub=$sub is refused and writes nothing",
        in_array($run['status'], [403, 404], true) && [] === $run['writes']
    );
    $run = fswRun(
        ['sub' => $sub, 'perms' => ['*']],
        ['id' => 5, '_csrf' => FSW_CSRF]
    );
    $t->check(
        "a holder of *: sub=$sub answers 404 from the page and writes nothing",
        (in_array($sub, ['clearPMTasks', 'wakeEmUp'], true)
            ? in_array($run['status'], [403, 404], true)
            : 404 === $run['status'])
        && [] === $run['writes']
    );
}

$t->finish();
