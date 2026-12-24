<?php
/**
 * An upload over post_max_size says that it is too large (#3662).
 *
 * THE BUG. PHP drops the body of a POST over post_max_size and runs the script
 * anyway, so $_POST and $_FILES are empty. Each upload form then reported an
 * empty form: WinPE said "Choose all three files" for three chosen files.
 *
 * WHAT THIS DRIVES. php-cgi children whose post_max_size is 1K, so PHP itself
 * drops the body:
 *
 *  - the real FOGPageManager::render(), with its sign-in, CSRF and permission
 *    gates: an upload answers 413; no CSRF token or no permission still
 *    answers 403, and a signed-out caller gets no 413;
 *  - the real Route: the two snapin upload routes answer 413.
 *
 * It also checks the helper and the OpenAPI document. DB-free. The child
 * cases need php-cgi.
 *
 * Usage: php tests/upload-over-post-max-size.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

use FOG\Util\UploadLimit;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/api-route-cgi.php';

const UPL_CREATE = 41;
const UPL_VIEW = 42;

/**
 * Child: one page request, `page:<sub>:<user>`. User 0 is signed out.
 *
 * @param string $case the case
 *
 * @return void
 */
function uplPageChild($case)
{
    list(, $sub, $userID) = explode(':', $case);
    FogTestHarness::boot('upload-over-post-max-size-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    // The row the edit page loads before the dispatcher runs.
    $db->responder = static function ($sql) {
        return false !== strpos($sql, 'FROM `winpeMedia`')
            ? ['wpmID' => 7, 'wpmName' => 'probe-media']
            : null;
    };
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    if ((int)$userID) {
        $user = (new \FOG\Items\User())->set('id', (int)$userID)->set('name', 'probe');
        foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
            FogTestHarness::setStatic($cls, 'FOGUser', $user);
        }
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [
        UPL_CREATE => ['winpe.view', 'winpe.create', 'winpe.edit'],
        UPL_VIEW => ['winpe.view'],
    ]);
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'upl-token';
    $GLOBALS['node'] = 'winpe';
    $GLOBALS['sub'] = $sub;
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    if ('edit' === $sub) {
        $GLOBALS['id'] = 7;
        $GLOBALS['tab'] = 'winpe-general';
    }
    ob_start();
    register_shutdown_function(static function () {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 600),
        ]) . "\n";
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if ('1' === getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
if (isset($_GET['case'])) {
    uplPageChild((string)$_GET['case']);
    exit(0);
}

$t = new FogChecks();
FogTestHarness::boot('upload-over-post-max-size');
FogTestHarness::fakeDb();

// --- the helper ---------------------------------------------------------------
if (class_exists(UploadLimit::class)) {
    $sizes = ['0' => 0, '2048' => 2048, '8M' => 8388608, '1g' => 1073741824,
        '2K' => 2048, ' 3000M ' => 3145728000, '' => 0, 'lots' => 0, '-1' => 0];
    foreach ($sizes as $text => $bytes) {
        $t->check('bytes(' . json_encode((string)$text) . ')', $bytes === UploadLimit::bytes((string)$text));
    }
    $server = ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'CONTENT_LENGTH' => '2000'];
    $dropped = static function (array $change, string $limit = '1K', array $post = [], array $files = []) use ($server) {
        return UploadLimit::postDropped(array_merge($server, $change), $post, $files, $limit);
    };
    $t->check('over the limit is dropped', $dropped([]));
    $t->check('under the limit is not', !$dropped(['CONTENT_LENGTH' => '900']));
    $t->check('exactly the limit is not', !$dropped(['CONTENT_LENGTH' => '1024']));
    $t->check('a limit of 0 is no limit', !$dropped([], '0'));
    $t->check('no length is not', !$dropped(['CONTENT_LENGTH' => '']));
    $t->check('not multipart is not', !$dropped(['CONTENT_TYPE' => 'application/json']));
    $t->check('a GET is not', !$dropped(['REQUEST_METHOD' => 'GET']));
    $t->check('a form with fields is not', !$dropped([], '1K', ['name' => '']));
    $t->check('a form with a file is not', !$dropped([], '1K', [], ['f' => []]));
    $t->check('a normal empty form is not', !$dropped(['CONTENT_LENGTH' => '40']));
    $t->check('max file size: the upload limit is lower', '2M' === UploadLimit::maxFileSize('8M', '2M'));
    $t->check('max file size: the post limit is lower', '8M' === UploadLimit::maxFileSize('8M', '1G'));
    $t->check('max file size: post 0 is no limit', '2M' === UploadLimit::maxFileSize('0', '2M'));
} else {
    $t->check('FOG\Util\UploadLimit exists', false);
}

// --- the OpenAPI document ------------------------------------------------------
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-upload-limit-test');
}
foreach (['/snapin/createwithfile', '/storagegroup/{id}/uploadsnapinfiles'] as $path) {
    $v1 = json_decode((string)json_encode(\FOG\Router\OpenAPI::document(true)), true);
    $t->check("v1 documents 413 on $path", isset($v1['paths'][$path]['post']['responses']['413']));
}

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the upload over post_max_size cases did not run');
    echo "SKIP: no php-cgi binary; the request cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// --- a 1K post_max_size for the children --------------------------------------
$iniDir = sys_get_temp_dir() . '/fog-upl-ini-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($iniDir, 0700);
file_put_contents($iniDir . '/zz-limit.ini', "post_max_size = 1K\n");
register_shutdown_function(static function () use ($iniDir) {
    @unlink($iniDir . '/zz-limit.ini');
    @rmdir($iniDir);
});
// The leading ':' keeps the default scan folder, so the extensions still load.
$scan = ':' . $iniDir;
$body = "--x\r\nContent-Disposition: form-data; name=\"winpe\"\r\n\r\n"
    . str_repeat('a', 4096) . "\r\n--x--\r\n";

$page = static function ($sub, $user, $token = 'upl-token') use ($scan, $body) {
    $env = [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'PHP_INI_SCAN_DIR' => $scan,
    ];
    if ('' !== $token) {
        $env['HTTP_X_CSRF_TOKEN'] = $token;
    }
    $r = problemCgi(__FILE__, "page:$sub:$user", $env, $body);
    foreach (preg_split('/\r?\n/', $r['body']) as $line) {
        if (0 === strpos(trim($line), 'MARKER ')) {
            return (array)json_decode(substr(trim($line), 7), true);
        }
    }
    return ['code' => 0, 'body' => 'NO MARKER: ' . $r['raw']];
};
$show = static function (array $r) {
    return ' (' . $r['code'] . ' ' . $r['body'] . ')';
};

foreach (['add', 'edit'] as $sub) {
    $r = $page($sub, UPL_CREATE);
    $said = (array)json_decode($r['body'], true);
    $t->check(
        "the $sub upload answers 413 with the limit" . (413 === $r['code'] ? '' : $show($r)),
        413 === $r['code']
            && false !== strpos((string)($said['error'] ?? ''), 'larger than this server accepts (1K)')
            && '' !== (string)($said['title'] ?? '')
    );
}
$r = $page('add', UPL_CREATE, '');
$t->check('no CSRF token still answers 403' . (403 === $r['code'] ? '' : $show($r)), 403 === $r['code']);
$r = $page('list', UPL_CREATE, '');
$t->check('no token on a sub with no handler suffix answers 403' . (403 === $r['code'] ? '' : $show($r)), 403 === $r['code']);
$r = $page('add', UPL_VIEW);
$t->check('no create permission still answers 403' . (403 === $r['code'] ? '' : $show($r)), 403 === $r['code']);
$r = $page('add', 0);
$t->check('a signed-out caller gets no 413' . (413 !== $r['code'] ? '' : $show($r)), 413 !== $r['code']);

// --- REST ----------------------------------------------------------------------
$env = ['CONTENT_TYPE' => 'multipart/form-data; boundary=x', 'PHP_INI_SCAN_DIR' => $scan];
foreach (['snapin/createwithfile', 'storagegroup/1/uploadsnapinfiles'] as $route) {
    foreach (['/fog/', '/fog/api/v1/'] as $base) {
        $r = apiRouteRun(__FILE__, 'POST', $base . $route, $body, true, $env);
        $t->check(
            "POST $base$route answers 413 with the limit"
                . (413 === $r['status'] ? '' : " ({$r['status']} {$r['body']})"),
            413 === $r['status']
                && false !== strpos($r['body'], 'larger than this server accepts (1K)')
        );
    }
}

$t->finish();
