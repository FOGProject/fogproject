<?php
/**
 * A refused import answers 400 for the sender's fault, 500 for ours (#3972).
 *
 * THE BUG. FOGPage::openImportUpload() called every upload error a server
 * fault, so a file that is only too large answered 500. A POST with no file
 * part gave PHP warnings and a message about the file type.
 *
 * WHAT THIS DRIVES. The real FOGPageManager::render() and importPost() of the
 * host page, in php-cgi children. PHP itself makes the codes a request can
 * cause: too large, a form limit, no file chosen, no file part. The child puts
 * the other codes in $_FILES, because PHP makes them only on a broken server.
 *
 * DB-free. The request cases need php-cgi.
 *
 * Usage: php tests/import-upload-codes.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 */

use FOG\Util\UploadLimit;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

/**
 * Child: one import POST to the host page.
 *
 * @param string $case 'real' for the $_FILES that PHP made, or an error code
 *                     to put in it
 *
 * @return void
 */
function iucChild(string $case): void
{
    FogTestHarness::boot('import-upload-codes-child');
    require_once __DIR__ . '/lib/problem-server-shim.php';
    FogTestHarness::fakeDb();
    if ('real' !== $case) {
        $_FILES = ['file' => [
            'name' => 'hosts.csv', 'type' => '', 'tmp_name' => '',
            'error' => (int)$case, 'size' => 0,
        ]];
    }
    FogTestHarness::setStatic('FOGBase', 'reqmethod', 'POST');
    FogTestHarness::setStatic('FOGBase', 'post', true);
    FogTestHarness::setStatic('FOGBase', 'ajax', true);
    $user = (new \FOG\Items\User())->set('id', 43)->set('name', 'probe');
    foreach (['FOGBase', 'Authorization', 'Route'] as $cls) {
        FogTestHarness::setStatic($cls, 'FOGUser', $user);
    }
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [43 => ['*']]);
    $_SESSION[\FOG\Auth\CSRF::SESSION_KEY] = 'iuc-token';
    $GLOBALS['node'] = 'host';
    $GLOBALS['sub'] = 'import';
    unset($GLOBALS['id'], $GLOBALS['groupid']);
    // Every PHP warning of the request, whatever the error settings are.
    $warnings = [];
    set_error_handler(static function ($no, $text, $file) use (&$warnings) {
        if (false !== strpos($file, 'FOGPage.php')) {
            $warnings[] = $text;
        }
        return true;
    });
    ob_start();
    register_shutdown_function(static function () use (&$warnings) {
        $body = (string)ob_get_clean();
        echo 'MARKER ' . json_encode([
            'code' => http_response_code(),
            'body' => json_decode($body, true),
            'text' => substr($body, 0, 300),
            'warnings' => $warnings,
        ]) . "\n";
    });
    (new \FOG\Base\FOGPageManager())->render();
}

if (isset($_GET['case'])) {
    iucChild((string)$_GET['case']);
    exit(0);
}

$t = new FogChecks();
FogTestHarness::boot('import-upload-codes');

// The code test itself.
foreach (
    [
        UPLOAD_ERR_INI_SIZE => false,
        UPLOAD_ERR_FORM_SIZE => false,
        UPLOAD_ERR_PARTIAL => false,
        UPLOAD_ERR_NO_FILE => false,
        UPLOAD_ERR_NO_TMP_DIR => true,
        UPLOAD_ERR_CANT_WRITE => true,
        UPLOAD_ERR_EXTENSION => true,
        99 => true,
    ] as $code => $want
) {
    $t->check(
        "UploadLimit::isServerFault($code) is " . json_encode($want),
        $want === UploadLimit::isServerFault($code)
    );
}

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the import upload code cases did not run');
    echo "SKIP: no php-cgi binary; the request cases cannot be driven\n";
    $t->finish();
    exit(0);
}

// Room for the request, but not for a file over 1K.
$iniDir = sys_get_temp_dir() . '/fog-iuc-ini-' . getmypid() . '-' . bin2hex(random_bytes(3));
mkdir($iniDir, 0700);
file_put_contents($iniDir . '/zz-limit.ini', "post_max_size = 1M\nupload_max_filesize = 1K\n");
register_shutdown_function(static function () use ($iniDir) {
    unlink($iniDir . '/zz-limit.ini');
    rmdir($iniDir);
});

$part = static function (string $head, string $body): string {
    return "--x\r\nContent-Disposition: form-data; $head\r\n\r\n$body\r\n";
};
$send = static function (string $case, string $body) use ($iniDir): array {
    $r = problemCgi(__FILE__, $case, [
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
        'HTTP_X_CSRF_TOKEN' => 'iuc-token',
        // The leading ':' keeps the default scan folder and its extensions.
        'PHP_INI_SCAN_DIR' => ':' . $iniDir,
    ], $body . "--x--\r\n");
    return preg_match('/^MARKER (.*)$/m', $r['body'], $m)
        ? (array)json_decode($m[1], true)
        : ['code' => 0, 'text' => 'NO MARKER: ' . $r['raw']];
};

$field = $part('name="other"', 'x');
$file = static function (string $name, int $bytes) use ($part): string {
    return $part('name="file"; filename="' . $name . '"', str_repeat('a', $bytes));
};
$tooLarge = 'The file for Import CSV or JSON is too large for this server (1K). '
    . 'Raise upload_max_filesize in php.ini.';
$form = 'The uploaded file exceeds the max_file_size directive specified in the HTML form';
$cases = [
    // what => [case, body, code, error]
    'a file over upload_max_filesize' => ['real', $file('a.csv', 4096), 400, $tooLarge],
    'a file over the form limit' => [
        'real', $part('name="MAX_FILE_SIZE"', '10') . $file('a.csv', 100), 400, $form
    ],
    'no file chosen' => ['real', $file('', 0), 400, 'No file was uploaded.'],
    'no file part' => ['real', $field, 400, 'No file was uploaded.'],
    'a list of files' => [
        'real', $part('name="file[]"; filename="a.csv"', 'a'), 400, 'No file was uploaded.'
    ],
    'a file that is not CSV or JSON' => [
        'real', $file('a.pdf', 10), 400, 'Only a CSV or JSON file can be imported.'
    ],
    'UPLOAD_ERR_INI_SIZE' => [(string)UPLOAD_ERR_INI_SIZE, $field, 400, $tooLarge],
    'UPLOAD_ERR_FORM_SIZE' => [(string)UPLOAD_ERR_FORM_SIZE, $field, 400, $form],
    'UPLOAD_ERR_PARTIAL' => [
        (string)UPLOAD_ERR_PARTIAL, $field, 400, 'The uploaded file was only partially uploaded'
    ],
    'UPLOAD_ERR_NO_FILE' => [(string)UPLOAD_ERR_NO_FILE, $field, 400, 'No file was uploaded.'],
    'UPLOAD_ERR_NO_TMP_DIR' => [
        (string)UPLOAD_ERR_NO_TMP_DIR, $field, 500, 'Missing a temporary folder'
    ],
    'UPLOAD_ERR_CANT_WRITE' => [
        (string)UPLOAD_ERR_CANT_WRITE, $field, 500, 'Failed to write file to disk'
    ],
    'UPLOAD_ERR_EXTENSION' => [
        (string)UPLOAD_ERR_EXTENSION, $field, 500, 'File upload stopped by an extension'
    ],
    'an unknown code' => ['99', $field, 500, 'Unknown upload error occurred. Return code: 99'],
];
foreach ($cases as $what => list($case, $body, $code, $error)) {
    $r = $send($case, $body);
    $got = " (got {$r['code']} {$r['text']})";
    $t->check("$what answers $code$got", $code === $r['code']);
    $t->check(
        "$what: the body has the error and the title",
        ['error' => $error, 'title' => 'Import Failed'] === ($r['body'] ?? null)
    );
    $t->check(
        "$what gives no PHP warning, got " . json_encode($r['warnings'] ?? null),
        [] === ($r['warnings'] ?? null)
    );
}

$t->finish();
