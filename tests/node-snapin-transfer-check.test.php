<?php
/**
 * A storage node asks the main server whether a snapin grant still passes
 * (#3089, ADR 0055, ADR 0063). The twin of node-transfer-check.test.php.
 *
 * A node holds no API token, user or role table in its views, so
 * SnapinTransfer::downloadGrant() must not read them there. On a node install
 * it sends the signed operation snapinTransferCheck{token} and acts on the
 * answer. The child process is a node install (DATABASE_USERNAME is
 * fogstorage), with a fake database that logs every query and a fake
 * transport. It checks:
 *  - the grant of the main server is the grant;
 *  - no grant, a refusal, a grant that is not an object, an HTTP error, a
 *    transport that throws and no answer at all each give the client a 401;
 *  - the request holds the op and the token, and nothing else;
 *  - no query reads apiTokens, users, roles or snapinTransfers;
 *  - the main server (DATABASE_USERNAME is fog) does not use the transport.
 *
 * Needs no database.
 *
 * Usage: php tests/node-snapin-transfer-check.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$mode = $argv[1] ?? '';
if ('main' === $mode || 'node' === $mode) {
    define('DATABASE_USERNAME', 'node' === $mode ? 'fogstorage' : 'fog');
    require __DIR__ . '/lib/fog-test-harness.php';
    FogTestHarness::boot('node-snapin-transfer-check-' . $mode);
    $db = FogTestHarness::fakeDb();
    $dir = (string)tempnam(sys_get_temp_dir(), 'fog-snapin-node-');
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
    $token = \FOG\Net\SnapinTransfer::PREFIX . str_repeat('ab', 32);
    $scenario = (string)($argv[2] ?? 'yes');
    $grant = ['node' => 9, 'file' => 'sample.bin', 'sha512' => str_repeat('0', 128), 'size' => 7, 'slot' => 'x'];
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
            'post' => function (string $url, array $headers, string $body, string $pin) use (&$sent, $scenario, $grant) {
                $sent[] = json_decode($body, true);
                switch ($scenario) {
                    case 'yes':
                        return [200, json_encode(['results' => [['ok' => true, 'changed' => false, 'grant' => $grant]]])];
                    case 'no':
                        return [200, json_encode(['results' => [['ok' => true, 'changed' => false, 'grant' => null]]])];
                    case 'refused':
                        return [200, json_encode(['results' => [['ok' => false, 'changed' => false, 'error' => 'refused', 'grant' => $grant]]])];
                    case 'shape':
                        return [200, json_encode(['results' => [['ok' => true, 'changed' => false, 'grant' => true]]])];
                    case 'http':
                        return [503, ''];
                    case 'throws':
                        throw new \RuntimeException('no route to the main server');
                    default:
                        return [0, ''];
                }
            },
        ]
    );
    \FOG\Net\ContentEndpoint::useClientForTest($client);
    // The whole answer of content.php: a grant gets past the 401, to a node
    // record that the fake database does not have.
    $asked = null;
    $status = \FOG\Net\ContentEndpoint::handle($token, ['kind' => 'peer-snapin'], [
        'method' => static function (): string {
            return 'GET';
        },
        'peerSnapinHttps' => static function (): bool {
            return true;
        },
        'rows' => static function (string $sql, array $binds) use (&$asked): array {
            $asked = $binds;
            return [];
        },
    ])['status'];
    echo 'RESULT=' . (null === $asked ? 'no' : 'yes ' . json_encode($asked)) . ' ' . $status . "\n";
    echo 'SENT=' . json_encode($sent) . "\n";
    $reads = 0;
    foreach ($db->log as $sql) {
        if (1 === preg_match('/`?(apiTokens|users|roles|userRoles|apiTokenScopes|snapinTransfers)`?/i', (string)$sql)) {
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
if (false === strpos($yes, 'RESULT=yes {":id":9} 401' . "\n")) {
    $fails[] = "the grant of the main server is not used:\n" . $yes;
}
$want = '"ops":[{"op":"snapinTransferCheck","token":"fogsnapin_' . str_repeat('ab', 32) . '"}]';
if (false === strpos($yes, $want)) {
    $fails[] = "the request is not exactly op and token:\n" . $yes;
}
if (false === strpos($yes, "TOKEN_TABLE_READS=0\n")) {
    $fails[] = "the node read a token, user, role or grant table:\n" . $yes;
}
foreach (['no', 'refused', 'shape', 'http', 'throws', 'none'] as $scenario) {
    $out = $run('node', $scenario);
    if (false === strpos($out, "RESULT=no 401\n")) {
        $fails[] = "scenario $scenario is not a 401:\n" . $out;
    }
    if (false === strpos($out, 'snapinTransferCheck')) {
        $fails[] = "scenario $scenario: the node did not ask:\n" . $out;
    }
    if (false === strpos($out, "TOKEN_TABLE_READS=0\n")) {
        $fails[] = "scenario $scenario: the node read a token, user, role or grant table:\n" . $out;
    }
}
// The main server checks the grant itself and sends nothing.
$main = $run('main', 'yes');
if (false === strpos($main, "SENT=[]\n") || false !== strpos($main, "TOKEN_TABLE_READS=0\n")) {
    $fails[] = "the main server did not check the grant itself:\n" . $main;
}

if (count($fails) > 0) {
    fwrite(STDERR, 'FAIL: ' . count($fails) . " problem(s):\n");
    foreach ($fails as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "ok: a node asks the main server for a snapin grant, denies without one, and reads no token table\n";
exit(0);
