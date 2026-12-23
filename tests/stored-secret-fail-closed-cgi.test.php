<?php
/**
 * A sealed token or key that this server cannot open is refused, never
 * treated as "not set yet" (#3156).
 *
 * THE RISK. FOGPage::authorize() is the legacy FOG Client handshake. It
 * selects the host by the MAC the caller sends. A host whose sec_tok is
 * empty is on its first handshake: the key is accepted, pub_key is replaced
 * and a token is issued. When stored.key is missing or is another server's
 * key, a sealed sec_tok opens to '' (reads fail closed). Without a guard that
 * '' looked like a first handshake, so any LAN caller who knew the MAC was
 * accepted, replaced the host's key and rotated its token.
 *
 * WHAT THIS RUNS: the real authorize() in a php-cgi child (it reads the
 * request with filter_input(), which only a CGI request fills), with a real
 * RSA server key, a stored.key path that holds no key, and a fake database
 * that answers the host and records every write:
 *
 *   - a sealed sec_tok that does not open, and any token: refused as a wrong
 *     token is (error ist), and no write to the key or the tokens;
 *   - a sealed prev_sec_tok, and a sealed pub_key, the same;
 *   - a stored EMPTY sec_tok (nothing sealed) is still a first handshake:
 *     the key is stored. This control proves the cases above stop at the
 *     guard, not earlier.
 *
 * The cases SKIP without php-cgi.
 *
 * Usage: php tests/stored-secret-fail-closed-cgi.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGPage;
use FOG\Util\StoredSecret;

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const SFC_MARK = "\n@@SFC ";
// Sealed in shape, and under no key this test holds.
const SFC_SEALED = 'fogsec1:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa|bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $case = json_decode((string)($_GET['case'] ?? '{}'), true);
    define('FOG_BASE_DIR', $case['base']);
    define('FOG_PKI_DIR', $case['pki']);
    FogTestHarness::boot('stored-secret-fail-closed-child');
    error_reporting(E_ERROR | E_PARSE);
    $db = FogTestHarness::fakeDb();
    StoredSecret::useCanary('');
    $manifest = require dirname(__DIR__)
        . '/packages/web/commons/schema-expected.php';
    $hostRow = [];
    foreach ($manifest['tables']['hosts']['columns'] as $column => $type) {
        $hostRow[$column] = '';
    }
    $hostRow['hostID'] = 12;
    $hostRow['hostName'] = 'lab-12';
    foreach ((array)$case['row'] as $column => $value) {
        $hostRow[$column] = $value;
    }
    $writes = [];
    $db->responder = function ($sql, $params) use ($hostRow, &$writes) {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (false !== strpos($sql, 'SELECT `hmHostID` FROM `hostMAC`')) {
            return [['hmHostID' => 12]];
        }
        if (0 === strpos($sql, 'SELECT `hosts`.*')) {
            return $hostRow;
        }
        if (preg_match('/^(INSERT INTO|UPDATE) `(\w+)`/', $sql, $m)
            && 'hookEvents' !== $m[2]
        ) {
            $writes[] = [$m[2], $sql, $params];
        }
        return null;
    };
    $db->nextInsertId = 1;
    register_shutdown_function(function () use (&$writes) {
        echo SFC_MARK . json_encode($writes) . "\n";
    });
    $page = (new \ReflectionClass(new class extends FOGPage {
    }))->newInstanceWithoutConstructor();
    $page->authorize();
    exit;
}

/**
 * Runs one handshake in a php-cgi child.
 *
 * @param array  $row  Host row columns to set.
 * @param string $base A FOG_BASE_DIR that holds the server private key.
 * @param string $pki  A FOG_PKI_DIR with no stored.key.
 * @param array  $post The posted fields.
 *
 * @return array body and writes
 */
function sfcRun(array $row, $base, $pki, array $post)
{
    $case = ['row' => $row, 'base' => $base, 'pki' => $pki];
    $body = http_build_query($post);
    $bin = trim((string)@shell_exec('command -v php-cgi 2>/dev/null'));
    $env = [
        'REDIRECT_STATUS' => '200',
        'SCRIPT_FILENAME' => __FILE__,
        'REQUEST_METHOD' => 'POST',
        'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
        'CONTENT_LENGTH' => (string)strlen($body),
        'QUERY_STRING' => 'case=' . rawurlencode(json_encode($case)),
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
    if (!is_resource($proc)) {
        return ['body' => 'spawn failed', 'writes' => null];
    }
    fwrite($pipes[0], $body);
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($proc);
    $at = strpos($out, SFC_MARK);
    if (false === $at) {
        return ['body' => $out, 'writes' => null];
    }
    $head = substr($out, 0, $at);
    $split = preg_split('/\r?\n\r?\n/', $head, 2);
    return [
        'body' => trim((string)($split[1] ?? $head)),
        'writes' => json_decode(trim(substr($out, $at + strlen(SFC_MARK))), true),
    ];
}

FogTestHarness::boot('stored-secret-fail-closed-parent');
FogTestHarness::fakeDb();
$t = new FogChecks();

if ('' === trim((string)@shell_exec('command -v php-cgi 2>/dev/null'))) {
    FogTestHarness::failIfCiLacksCgi('the handshake cases did not run');
    echo "SKIP: no php-cgi binary, so the handshake cases were not run\n";
    $t->finish();
}

// A server key pair in a temporary FOG_BASE_DIR, and a PKI dir with no key.
$base = (string)tempnam(sys_get_temp_dir(), 'fog-sfc-base-');
unlink($base);
mkdir($base . '/pki/client', 0700, true);
$pki = (string)tempnam(sys_get_temp_dir(), 'fog-sfc-pki-');
unlink($pki);
mkdir($pki . '/secrets', 0700, true);
register_shutdown_function(function () use ($base, $pki) {
    @unlink($base . '/pki/client/.srvprivate.key');
    @rmdir($base . '/pki/client');
    @rmdir($base . '/pki');
    @rmdir($base);
    @rmdir($pki . '/secrets');
    @rmdir($pki);
});
$pair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
openssl_pkey_export($pair, $privatePem);
file_put_contents($base . '/pki/client/.srvprivate.key', $privatePem);
$publicPem = openssl_pkey_get_details($pair)['key'];

$encrypt = function (string $plain) use ($publicPem) {
    openssl_public_encrypt($plain, $cipher, $publicPem, OPENSSL_PKCS1_PADDING);
    return bin2hex($cipher);
};
$post = function () use ($encrypt) {
    return [
        'mac' => 'aa:bb:cc:dd:ee:ff',
        'sym_key' => $encrypt(random_bytes(32)),
        'token' => $encrypt('any-token-at-all'),
    ];
};
// The writes that touch the key or a token. The failure counter a refusal
// records (hostAuthFail*) is advisory and is the same for a wrong token.
$hostWrites = function (array $run) {
    return array_values(array_filter(
        (array)$run['writes'],
        function ($w) {
            return 'hosts' === $w[0]
                && 1 === preg_match('/hostPubKey|hostSecToken/', (string)$w[1]);
        }
    ));
};

// The control: nothing sealed, an empty sec_tok is a first handshake.
$run = sfcRun([], $base, $pki, $post());
$t->check(
    'control: a stored empty sec_tok is still a first handshake that stores the key',
    is_array($run['writes']) && count($hostWrites($run)) >= 1
        && 0 === strpos($run['body'], '#!en=')
);

$cases = [
    'a sealed sec_tok that does not open' => ['hostSecToken' => SFC_SEALED],
    // With an empty sec_tok, each of these is a first handshake without the
    // guard: the key is replaced.
    'a sealed prev_sec_tok that does not open' => [
        'hostSecTokenPrev' => SFC_SEALED,
    ],
    'a sealed pub_key that does not open' => [
        'hostPubKey' => SFC_SEALED,
    ],
];
foreach ($cases as $what => $row) {
    $run = sfcRun($row, $base, $pki, $post());
    // The refusal a wrong token gets: the JSON error body, code ist.
    $t->check(
        "$what: refused as a wrong token is",
        '{"error":"ist"}' === $run['body']
    );
    $t->check(
        "$what: the host row is not written",
        is_array($run['writes']) && [] === $hostWrites($run)
    );
}

$t->finish();
