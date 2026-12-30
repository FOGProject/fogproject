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
 * One file over upload_max_filesize is the second limit. PHP then names the
 * file and stores nothing. The children set that limit to 1K, and the snapin
 * add and edit, the plugin upload and WinPE must say "too large". It also
 * checks that PHP reads upload_max_filesize = 0 as no limit, and that the
 * database import names its own 10M cap.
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
const UPL_ADMIN = 43;

/**
 * Child: one page request, `page:<sub>:<user>[:<node>[:<method>]]`. User 0 is
 * signed out.
 *
 * @param string $case the case
 *
 * @return void
 */
function uplPageChild($case)
{
    list(, $sub, $userID, $node, $method) = explode(':', $case) + [3 => 'winpe', 4 => 'POST'];
    FogTestHarness::boot('upload-over-post-max-size-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    $db = FogTestHarness::fakeDb();
    // The row the edit page loads before the dispatcher runs, and the setting
    // that allows a plugin upload.
    $db->responder = static function ($sql) {
        if (false !== strpos($sql, 'globalSettings')) {
            return [['settingKey' => 'FOG_PLUGIN_UI_INSTALL_ENABLED', 'settingValue' => '1']];
        }
        if (false !== strpos($sql, 'FROM `snapins`') && false !== strpos($sql, '`sID`')) {
            return ['sID' => 7, 'sName' => 'probe', 'sFilePath' => 'old.sh'];
        }
        return false !== strpos($sql, 'FROM `winpeMedia`')
            ? ['wpmID' => 7, 'wpmName' => 'probe-media']
            : null;
    };
    FogTestHarness::setStatic('FOGBase', 'reqmethod', $method);
    FogTestHarness::setStatic('FOGBase', 'post', 'POST' === $method);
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
        UPL_ADMIN => ['*'],
    ]);
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'upl-token';
    $GLOBALS['node'] = $node;
    $GLOBALS['sub'] = $sub;
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    if ('edit' === $sub) {
        $GLOBALS['id'] = 7;
        $GLOBALS['tab'] = $node . '-general';
    }
    ob_start();
    register_shutdown_function(static function () {
        $out = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => substr($out, 0, 600),
            'note' => preg_match('/Max Size: \w+/', $out, $m) ? $m[0] : '',
        ]) . "\n";
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if ('1' === getenv('SNAP_CHILD')) {
    apiRouteChild();
    exit(0);
}
// What PHP itself made of the file, with no FOG code in the way.
if ('probe' === ($_GET['case'] ?? '')) {
    echo 'MARKER ' . json_encode([
        'limit' => ini_get('upload_max_filesize'),
        'error' => $_FILES['f']['error'] ?? null,
        'size' => $_FILES['f']['size'] ?? null,
    ]) . "\n";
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
    $t->check('max file size: upload 0 is no limit', '8M' === UploadLimit::maxFileSize('8M', '0'));
    $t->check('max file size: both 0 is no limit', '' === UploadLimit::maxFileSize('0', '0'));
    $t->check('max file size: -1 is no limit', '8M' === UploadLimit::maxFileSize('8M', '-1') && '' === UploadLimit::maxFileSize('-1', '-1'));
    $t->check('no limit leaves the note out', '' === UploadLimit::maxSizeNote(''));
    $t->check('the note uses the existing msgid', '<br/>(' . _('Max Size') . ': 8M)' === UploadLimit::maxSizeNote('8M'));
    $t->check('a cap: PHP is lower', '2M' === UploadLimit::cappedFileSize('10M', '8M', '2M'));
    $t->check('a cap: the cap is lower', '10M' === UploadLimit::cappedFileSize('10M', '3000M', '3000M'));
    $t->check('a cap: no PHP limit', '10M' === UploadLimit::cappedFileSize('10M', '0', '0'));
    // PHP keeps the first max_file_uploads files, and only this warning tells.
    $t->check('files over max_file_uploads were dropped', UploadLimit::filesDropped('Maximum number of allowable file uploads has been exceeded'));
    $t->check('and so were they with this one', UploadLimit::filesDropped('PHP Request Startup: Multipart body parts limit exceeded 1020.'));
    $t->check('no warning, no file dropped', !UploadLimit::filesDropped('') && !UploadLimit::filesDropped('Undefined variable'));
    $entry = (string)file_get_contents(dirname(__DIR__) . '/packages/web/api/index.php');
    $t->check(
        'api/index.php keeps the warning before it loads any code',
        false !== strpos($entry, "define('FOG_STARTUP_ERROR'")
        && strpos($entry, "define('FOG_STARTUP_ERROR'") < strpos($entry, 'require ')
    );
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

// --- one file over upload_max_filesize -----------------------------------------
$iniDirs = [];
$limits = static function (string $post, string $upload) use (&$iniDirs) {
    $dir = sys_get_temp_dir() . '/fog-upl-ini-' . getmypid() . '-' . bin2hex(random_bytes(3));
    mkdir($dir, 0700);
    file_put_contents($dir . '/zz-limit.ini', "post_max_size = $post\nupload_max_filesize = $upload\n");
    $iniDirs[] = $dir;
    return ':' . $dir;
};
register_shutdown_function(static function () use (&$iniDirs) {
    foreach ($iniDirs as $dir) {
        @unlink($dir . '/zz-limit.ini');
        @rmdir($dir);
    }
});
$multipart = static function (string $field, int $bytes, array $fields = [], string $name_ = 'a.zip') {
    $out = '';
    foreach ($fields as $name => $value) {
        $out .= "--x\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
    }
    return $out . "--x\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"$name_\"\r\n\r\n"
        . str_repeat('a', $bytes) . "\r\n--x--\r\n";
};
$send = static function ($case, $scan, $body) {
    $env = [
        'REQUEST_METHOD' => '' === $body ? 'GET' : 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'HTTP_X_CSRF_TOKEN' => 'upl-token',
        'PHP_INI_SCAN_DIR' => $scan,
    ];
    $r = problemCgi(__FILE__, $case, $env, $body);
    foreach (preg_split('/\r?\n/', $r['body']) as $line) {
        if (0 === strpos(trim($line), 'MARKER ')) {
            return (array)json_decode(substr(trim($line), 7), true);
        }
    }
    return ['code' => 0, 'body' => 'NO MARKER: ' . $r['raw'], 'note' => ''];
};
$error = static function (array $r) {
    return (string)(((array)json_decode((string)($r['body'] ?? ''), true))['error'] ?? '');
};

$r = $send('probe', $limits('1M', '0'), $multipart('f', 4096));
$t->check(
    'PHP reads upload_max_filesize = 0 as no limit (' . json_encode($r) . ')',
    '0' === ($r['limit'] ?? null) && UPLOAD_ERR_OK === ($r['error'] ?? null) && 4096 === ($r['size'] ?? null)
);
$r = $send('probe', $limits('-1', '-1'), $multipart('f', 4096));
$t->check(
    'PHP reads -1 as no limit (' . json_encode($r) . ')',
    '-1' === ($r['limit'] ?? null) && UPLOAD_ERR_OK === ($r['error'] ?? null) && 4096 === ($r['size'] ?? null)
);
$low = $limits('1M', '1K');
$r = $send('probe', $low, $multipart('f', 4096));
$t->check('PHP refuses the same file at 1K', UPLOAD_ERR_INI_SIZE === ($r['error'] ?? null));

$admin = UPL_ADMIN;
$uploads = [
    'snapin add' => ["page:add:$admin:snapin", 'snapinfile', 'Snapin File', ['snapin' => 'new-probe', 'storagegroup' => '1']],
    'snapin edit' => ["page:edit:$admin:snapin", 'snapinfile', 'Snapin File', ['snapin' => 'probe']],
    'plugin upload' => ["page:installArchive:$admin:plugin", 'pluginarchive', 'Plugin archive', []],
    'winpe add' => ["page:add:$admin:winpe", 'winpewim', 'boot.wim', ['winpe' => 'new-probe']],
];
foreach ($uploads as $name => list($case, $field, $label, $fields)) {
    $r = $send($case, $low, $multipart($field, 4096, $fields));
    $want = "The file for $label is too large for this server (1K). Raise upload_max_filesize in php.ini.";
    $t->check("$name says the file is too large ({$r['code']} " . $error($r) . ')', $want === $error($r));
}

// The CSV or JSON import and the network profile share one upload reader.
$imports = [
    'CSV import' => ["page:import:$admin:user", []],
    'network profile import' => ["page:netprofiles:$admin:network", ['action' => 'preview']],
];
foreach ($imports as $name => list($case, $fields)) {
    $r = $send($case, $low, $multipart('file', 4096, $fields, 'a.csv'));
    $want = 'The file for Import CSV or JSON is too large for this server (1K). Raise upload_max_filesize in php.ini.';
    $t->check("$name says the file is too large ({$r['code']} " . $error($r) . ')', $want === $error($r));
}

// --- the database import cap ---------------------------------------------------
$r = $send(
    "page:config:$admin:about",
    $limits('20M', '20M'),
    $multipart('dbFile', 10 * 1024 * 1024 + 1)
);
$t->check(
    "the database import names its 10M cap ({$r['code']} " . $error($r) . ')',
    'The file is larger than the 10M limit for a database import.' === $error($r)
);
foreach ([['20M', '20M', '10M'], ['1M', '1K', '1K'], ['0', '0', '10M']] as list($post, $upload, $shown)) {
    $r = $send("page:config:$admin:about:GET", $limits($post, $upload), '');
    $t->check(
        "the import form shows $shown for post $post, upload $upload (" . ($r['note'] ?? '') . ')',
        "Max Size: $shown" === ($r['note'] ?? '')
    );
}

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
