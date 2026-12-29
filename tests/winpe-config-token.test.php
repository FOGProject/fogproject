<?php
/**
 * service/winpe/config.php returns the boot token that a request posted, and
 * nothing else of the request (#3576).
 *
 * iPXE posts the boot token of an unregistered computer, and the file that it
 * injects into WinPE has the token in it. The endpoint has no login, so the
 * test runs the real file under php-cgi and compares whole bodies:
 *
 *  - who asks: the token is not looked up, so a caller gets back only what it
 *    sent, and the PHP error log does not have it;
 *  - fails open: a 503 has no token;
 *  - edge input: each value that is not exactly 64 lowercase hex characters,
 *    a token in the URL or in a cookie, and a GET give the file of a request
 *    with no token, byte for byte.
 *
 * Needs php-cgi and no database: the settings and the node row are faked.
 *
 * Usage: php tests/winpe-config-token.test.php
 * Exit status 0 = pass or skip, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/problem-cgi.php';

const PIN = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

FogTestHarness::boot('winpe-config-token');

// ---------------------------------------------------------------- child mode

if ('cli' !== PHP_SAPI) {
    $db = FogTestHarness::fakeDb();
    $db->responder = static function (string $sql): ?array {
        if (false === strpos($sql, 'globalSettings')) {
            return null;
        }
        return [
            ['settingKey' => 'FOG_WEB_HOST', 'settingValue' => '192.0.2.10'],
            ['settingKey' => 'FOG_WEB_ROOT', 'settingValue' => '/fog/'],
        ];
    };
    // The one storage node, with the pin that kernelWeb() reads.
    $db->pdo->rowCount = 1;
    $db->pdo->rowFactory = static function (array $columns, int $n): array {
        return array_merge(FogFakePdo::defaultRow($columns, $n), [
            'ngmHostname' => '192.0.2.10',
            'ngmIsEnabled' => '1',
            'ngmTlsPin' => (string)getenv('WINPE_PIN'),
        ]);
    };
    FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
    error_reporting(E_ERROR | E_PARSE);
    // The entry point requires commons/base.inc.php relative to the current
    // directory. The harness has booted already, so that file is empty here.
    $root = sys_get_temp_dir() . '/fog-winpe-config-' . getmypid();
    mkdir("$root/service/winpe", 0700, true);
    mkdir("$root/commons", 0700, true);
    file_put_contents("$root/commons/base.inc.php", "<?php\n");
    chdir("$root/service/winpe");
    register_shutdown_function(static function () use ($root) {
        unlink("$root/commons/base.inc.php");
        chdir(sys_get_temp_dir());
        rmdir("$root/service/winpe");
        rmdir("$root/service");
        rmdir("$root/commons");
        rmdir($root);
    });
    ob_start();
    require dirname(__DIR__) . '/packages/web/service/winpe/config.php';
    exit;
}

// ----------------------------------------------------------------------- test

$t = new FogChecks();

if ('' === problemCgiBinary()) {
    FogTestHarness::failIfCiLacksCgi('the config token cases did not run');
    echo "SKIP: no php-cgi binary, so the config token cases were not run\n";
    $t->finish();
}

$token = str_repeat('0123456789abcdef', 4);
$send = static function (string $body, array $env = []): array {
    return problemCgi(
        __FILE__,
        'run',
        $env + [
            'WINPE_PIN' => PIN,
            'REQUEST_METHOD' => 'POST',
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'SERVER_ADDR' => '192.0.2.10',
        ],
        $body
    );
};
$today = "[fog]\nweb=https://192.0.2.10/fog/\npin=" . PIN . "\nprotocol=1\nip=192.0.2.10\n";

$reply = $send('', ['REQUEST_METHOD' => 'GET']);
$t->check(
    'a GET, as iPXE sends it for a registered host: the file of today: ' . $reply['raw'] . $reply['log'],
    200 === $reply['status'] && $today === $reply['body']
);

$reply = $send("fogtoken=$token");
$t->check(
    'a posted token: the file of today and one line: ' . $reply['body'],
    200 === $reply['status'] && $today . "fogtoken=$token\n" === $reply['body']
);
$t->check('it is not stored on the way', 'no-store' === ($reply['headers']['cache-control'] ?? null));
$t->check('the error log does not have the token', false === strpos($reply['log'], $token));

foreach ([
    'no token' => '',
    'an empty token' => 'fogtoken=',
    '63 characters' => 'fogtoken=' . substr($token, 1),
    '65 characters' => "fogtoken={$token}0",
    '100,000 characters' => 'fogtoken=' . str_repeat('a', 100000),
    'uppercase' => 'fogtoken=' . strtoupper($token),
    'a letter that is not hex' => 'fogtoken=g' . substr($token, 1),
    'a space before it' => "fogtoken=+$token",
    'a space after it' => "fogtoken=$token+",
    'a line end after it' => "fogtoken=$token%0A",
    'a second line' => "fogtoken=$token%0Apin%3Dx",
    'a null byte after it' => "fogtoken=$token%00",
    'an array' => "fogtoken[]=$token",
    'an array with a key' => "fogtoken[a]=$token",
    'another field' => "token=$token&mac=02:00:00:00:00:01",
] as $label => $body) {
    $reply = $send($body);
    $t->check(
        "$label: the file of today: " . substr($reply['body'], 0, 300),
        200 === $reply['status'] && $today === $reply['body']
    );
}
foreach (['GET', 'POST'] as $method) {
    $reply = $send('', [
        'REQUEST_METHOD' => $method,
        'QUERY_STRING' => "fogtoken=$token",
        'HTTP_COOKIE' => "fogtoken=$token",
    ]);
    $t->check(
        "a $method with the token in the URL and in a cookie: the file of today: " . $reply['body'],
        200 === $reply['status'] && $today === $reply['body']
    );
}

$reply = $send("fogtoken=$token", ['WINPE_PIN' => '']);
$t->check(
    'no pin: a 503 with no token: ' . $reply['body'],
    503 === $reply['status'] && "error=no https address with a TLS pin\n" === $reply['body']
    && false === strpos($reply['raw'] . $reply['log'], $token)
);

$t->finish();
