<?php
/**
 * A storage node asks the main server whether an image transfer still passes
 * (#2998, ADR 0055, ADR 0063).
 *
 * A node holds no API token, user or role table in its views, so the default
 * transferAllowed seam of content.php must not read them there. On a node
 * install it sends the signed operation transferCheck{token, image} and acts
 * on the answer. The child process is a node install (DATABASE_USERNAME is
 * fogstorage), with a fake database that logs every query and a fake
 * transport. It checks:
 *  - the main server's yes is a yes;
 *  - allowed false, a refusal, an answer that is not ok, an HTTP error and no
 *    answer at all are each a no;
 *  - the request holds the op, the token and the image, and nothing else;
 *  - no query reads apiTokens, users or roles;
 *  - the main server (DATABASE_USERNAME is fog) does not use the transport.
 *
 * Needs no database.
 *
 * Usage: php tests/node-transfer-check.test.php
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

$mode = $argv[1] ?? '';
if ('main' === $mode || 'node' === $mode) {
    define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
    require __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('node-transfer-check-' . $mode);
    $db = FogTestHarness::fakeDb();
    $dir = (string)tempnam(sys_get_temp_dir(), 'fog-xfer-node-');
    unlink($dir);
    mkdir($dir, 0700);
    register_shutdown_function(static function () use ($dir) {
        foreach ((array)glob($dir . '/*') as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    });
    $keyFile = $dir . '/identity.key';
    \FOG\Net\NodeIdentity::ensureKey($keyFile);
    $token = str_repeat('ab', 32);
    $scenario = (string)($argv[2] ?? 'yes');
    $sent = [];
    $client = new \FOG\Service\NodeReportClient(
        [],
        [
            'keyFile' => function () use ($keyFile) {
                return $keyFile;
            },
            'url' => function () {
                return 'https://main.example/fog/service/nodereport.php';
            },
            'pin' => function () {
                return 'pin';
            },
            'now' => function () {
                return 1800000000;
            },
            'nonce' => function () {
                return str_repeat('0', 64);
            },
            'log' => function (string $line) {
            },
            'post' => function (string $url, array $headers, string $body, string $pin) use (&$sent, $scenario) {
                $sent[] = json_decode($body, true);
                switch ($scenario) {
                    case 'yes':
                        return [200, json_encode(['results' => [['ok' => true, 'changed' => false, 'allowed' => true]]])];
                    case 'no':
                        return [200, json_encode(['results' => [['ok' => true, 'changed' => false, 'allowed' => false]]])];
                    case 'refused':
                        return [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused', 'allowed' => true]]])];
                    case 'http':
                        return [503, ''];
                    default:
                        return [0, ''];
                }
            },
        ]
    );
    \FOG\Net\ContentEndpoint::useClientForTest($client);
    $seam = \FOG\Net\ContentEndpoint::defaultIo()['transferAllowed'];
    echo 'RESULT=' . ($seam(77, 10, $token) ? 'yes' : 'no') . "\n";
    echo 'SENT=' . json_encode($sent) . "\n";
    $reads = 0;
    foreach ($db->log as $sql) {
        if (1 === preg_match('/`?(apiTokens|users|roles|userRoles|apiTokenScopes)`?/i', (string)$sql)) {
            ++$reads;
        }
    }
    echo 'TOKEN_TABLE_READS=' . $reads . "\n";
    // This child reports to the parent below, which decides pass or fail.
    FogTestHarness::verdict(0);
}

$fails = [];
$run = static function (string $mode, string $scenario = 'yes') {
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $mode . ' ' . $scenario . ' 2>&1', $out);
    return implode("\n", $out) . "\n";
};

$yes = $run('node', 'yes');
if (false === strpos($yes, "RESULT=yes\n")) {
    $fails[] = "the main server's yes is not a yes:\n" . $yes;
}
$want = '"ops":[{"op":"transferCheck","token":"' . str_repeat('ab', 32) . '","image":10}]';
if (false === strpos($yes, $want)) {
    $fails[] = "the request is not exactly op, token and image:\n" . $yes;
}
if (false === strpos($yes, "TOKEN_TABLE_READS=0\n")) {
    $fails[] = "the node read a token, user or role table:\n" . $yes;
}
foreach (['no', 'refused', 'http', 'none'] as $scenario) {
    $out = $run('node', $scenario);
    if (false === strpos($out, "RESULT=no\n")) {
        $fails[] = "scenario $scenario is not a no:\n" . $out;
    }
    if (false === strpos($out, "TOKEN_TABLE_READS=0\n")) {
        $fails[] = "scenario $scenario: the node read a token, user or role table:\n" . $out;
    }
}
// The main server checks the token itself and sends nothing.
$main = $run('main', 'yes');
if (false !== strpos($main, 'SENT=[{')) {
    $fails[] = "the main server asked itself over the signed channel:\n" . $main;
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: a node asks the main server for a transfer check, denies without a yes, and reads no token table\n";
exit(0);
