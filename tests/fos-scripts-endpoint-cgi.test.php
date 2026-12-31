<?php
/**
 * service/fosscripts.php sends a script byte for byte (#18354).
 *
 * THE RISK. base.inc.php buffers every response through
 * Initiator::sanitizeOutput(), which collapses whitespace in any body that is
 * not application/json. A script with a blank line or an indented line then
 * reaches FOS altered, its sha256 no longer matches the listing, and FOS
 * fails with "the script fog.postdownload differs from the listing".
 *
 * WHAT THIS PINS, by running the real service/fosscripts.php in a php-cgi
 * child, as tests/firmware-cache-endpoint-cgi.test.php does. The child boots
 * the harness with a fake database that answers the storage group lookup,
 * points the script store at a temp directory with group 1 marked imported,
 * and opens the same sanitizing buffer base.inc.php opens. The script holds a
 * blank line, an indented line and a double space inside a line.
 *   - op=scripts: status 200, application/json, a listing that names
 *     fog.postdownload with the real size and sha256 of the file.
 *   - op=script: status 200, application/octet-stream, the body equal to the
 *     file byte for byte, with the size and sha256 of the listing.
 *   - both, when the read of the group or of its set fails: status 500,
 *     text/plain, "unavailable", and no script (#4530).
 *
 * php-cgi is required. Without it this test FAILS rather than skips.
 *
 * Usage: php tests/fos-scripts-endpoint-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    // Before the harness boots, so init.php keeps this base directory.
    define('FOG_BASE_DIR', (string)$case['base']);
    FogTestHarness::boot('fos-scripts-endpoint');
    $db = FogTestHarness::fakeDb();
    // Storage group 1 exists: the endpoint reads its row from nfsGroups.
    $db->responder = function ($sql, $params) {
        if (isset($_GET['unread']) && false !== strpos($sql, '`' . $_GET['unread'] . '`')) {
            // As PDODB answers for a failed read: no rows, and it is counted.
            \FOG\Db\PDODB::$failedQueries++;
            return null;
        }
        if (false !== strpos($sql, 'FROM `nfsGroups`')) {
            return [
                'ngID' => 1,
                'ngName' => 'default',
                'ngDesc' => '',
                'ngTrustedCIDRs' => '',
            ];
        }
        return null;
    };
    \FOG\Base\FOGBase::$settingsCacheTTL = 0;
    \FOG\Util\FosScriptStore::useRoot((string)$case['base'] . '/fos-scripts');
    // The buffer base.inc.php opens, which the service must close.
    ob_start(['Initiator', 'sanitizeOutput']);
    $src = (string)file_get_contents(
        dirname(__DIR__) . '/packages/web/service/fosscripts.php'
    );
    $src = str_replace("require '../commons/base.inc.php';", '', $src);
    eval('?>' . $src);
    exit;
}

/**
 * Runs one request in a php-cgi child.
 *
 * @param string $bin   the php-cgi binary
 * @param string $base  the FOG_BASE_DIR of the child
 * @param array  $query op, tree, group, path
 *
 * @return array status, headers (lowercase name => value), body
 */
function fsRun($bin, $base, array $query)
{
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'GET',
        'QUERY_STRING' => http_build_query(
            ['case' => json_encode(['base' => $base])] + $query
        ),
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
    ];
    $pipes = [];
    $proc = proc_open(
        array_merge([$bin], problemCgiCacheOptions()),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        return ['status' => 0, 'headers' => [], 'body' => 'spawn failed'];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $split = strpos($out, "\r\n\r\n");
    if (false === $split) {
        return ['status' => 0, 'headers' => [], 'body' => $out];
    }
    $headers = [];
    foreach (explode("\r\n", substr($out, 0, $split)) as $line) {
        $pair = explode(':', $line, 2);
        if (2 === count($pair)) {
            $headers[strtolower(trim($pair[0]))] = trim($pair[1]);
        }
    }
    $status = 200;
    if (isset($headers['status'])) {
        $status = (int)$headers['status'];
    }
    return [
        'status' => $status,
        'headers' => $headers,
        'body' => substr($out, $split + 4),
    ];
}

FogTestHarness::boot('fos-scripts-endpoint-cgi-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

$bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
if ('' === $bin) {
    // Required, not optional: the byte-for-byte answer is the point.
    fwrite(STDERR, "FAIL: no php-cgi binary, so the endpoint cases cannot run\n");
    exit(1);
}

$base = sys_get_temp_dir() . '/fse-' . getmypid() . '-' . bin2hex(random_bytes(4));
$dir = $base . '/fos-scripts/1/postdownload';
mkdir($dir, 0700, true);
register_shutdown_function(function () use ($base, $dir) {
    foreach ([$dir, $base . '/sessions'] as $sub) {
        foreach ((array)@scandir($sub) as $f) {
            if (is_file($sub . '/' . $f)) {
                @unlink($sub . '/' . $f);
            }
        }
    }
    foreach ([
        $dir,
        $base . '/fos-scripts/1/postinit',
        $base . '/fos-scripts/1',
        $base . '/fos-scripts',
        $base . '/sessions',
        $base,
    ] as $sub) {
        @rmdir($sub);
    }
});
// Every run sanitizeOutput() would collapse: a blank line, an indent, two
// spaces inside a line.
$script = "#!/bin/bash\n\nif true; then\n    echo  two  spaces\nfi\n";
file_put_contents($dir . '/fog.postdownload', $script);
// Both folders: the group is imported.
mkdir($base . '/fos-scripts/1/postinit', 0700);
$sha = hash('sha256', $script);

$run = fsRun($bin, $base, ['op' => 'scripts', 'tree' => 'postdownload', 'group' => '1']);
$list = json_decode($run['body'], true);
$names = [];
foreach ((array)($list['files'] ?? []) as $f) {
    $names[$f['path']] = $f;
}
$t->check(
    'op=scripts: status 200 and application/json',
    200 === $run['status']
        && 0 === strpos($run['headers']['content-type'] ?? '', 'application/json')
);
$t->check(
    'op=scripts: the listing names fog.postdownload with the real size and sha256',
    isset($names['fog.postdownload'])
        && strlen($script) === $names['fog.postdownload']['size']
        && $sha === $names['fog.postdownload']['sha256']
);

$run = fsRun(
    $bin,
    $base,
    ['op' => 'script', 'tree' => 'postdownload', 'group' => '1', 'path' => 'fog.postdownload']
);
$t->check(
    'op=script: status 200 and application/octet-stream',
    200 === $run['status']
        && 'application/octet-stream' === ($run['headers']['content-type'] ?? '')
);
$t->check(
    'op=script: the body is the file byte for byte, blank line and indent kept',
    $script === $run['body']
);
$t->check(
    'op=script: the size and sha256 of the body equal the listing',
    isset($names['fog.postdownload'])
        && strlen($run['body']) === $names['fog.postdownload']['size']
        && hash('sha256', $run['body']) === $names['fog.postdownload']['sha256']
);

foreach (['nfsGroups', 'syncPaths'] as $unread) {
    foreach (['scripts', 'script'] as $op) {
        $run = fsRun(
            $bin,
            $base,
            ['op' => $op, 'tree' => 'postdownload', 'group' => '1', 'path' => 'fog.postdownload', 'unread' => $unread]
        );
        $t->check(
            "op=$op: 500, text/plain, unavailable when $unread could not be read",
            500 === $run['status']
                && 0 === strpos($run['headers']['content-type'] ?? '', 'text/plain')
                && 'unavailable' === $run['body']
        );
    }
}

$t->finish();
