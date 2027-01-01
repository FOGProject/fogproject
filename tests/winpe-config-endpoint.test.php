<?php
/**
 * service/winpe/config.php: the fog.ini a WIM task's WinPE reads (#3029 U2, T1).
 *
 * iPXE injects the reply into WinPE as X:\Windows\System32\fog.ini. It holds
 * the web address and the TLS pin the FOS kernel line carries as web= and
 * fogpin=, from the same FosTlsPin::kernelWeb(), and the script protocol.
 * The endpoint needs no login. Its inputs are the boot token (#3576), or the
 * MAC and the task ID (#4563), that it returns
 * (tests/winpe-config-token.test.php), so the checks are:
 *
 *  - the body is an INI [fog] section with exactly web, pin and protocol,
 *    plus ip= when the request arrived on an IP address (#3029 U4: WinPE
 *    cannot resolve every name iPXE can);
 *  - a storage node that renders it gives the main server's https address
 *    and stored pin, as kernelWeb() does for the kernel line (#2906);
 *  - over http on the main server, the https form and its own pin (#2935);
 *  - fails open: a pin read that answers nothing, or throws, is a 503 with
 *    no web and no pin, never an empty pin; two node rows with two pins are
 *    a 503 too;
 *  - edge input: a web address with a control character is a 503; the
 *    posted boot token, MAC and task ID are all it reads; it declares
 *    FOG_MACHINE_REQUEST and sends no-store;
 *  - the web address formula is the boot menu's, for every web root shape.
 *
 * Needs no database.
 *
 * Usage: php tests/winpe-config-endpoint.test.php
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

FogTestHarness::boot('winpe-config-endpoint');

use FOG\Boot\WinpeConfig;
use FOG\Util\ImagingEngine;

$t = new FogChecks();

$pin = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
$pin2 = 'BBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB=';

/**
 * kernelWeb() seams: which hosts are this machine, the pin this machine
 * serves at a URL, and the stored pins of node rows at an address.
 */
$io = function (array $local, array $localPins, array $nodePins) {
    return [
        'isLocal' => function (string $ip) use ($local): bool {
            return in_array($ip, $local, true);
        },
        'localPin' => function (string $url) use ($localPins): string {
            return $localPins[$url] ?? '';
        },
        'nodePins' => function (string $ip) use ($nodePins): array {
            return $nodePins[$ip] ?? [];
        },
    ];
};

/**
 * The keys and values of an INI body's [fog] section, or null.
 */
$parse = function (string $body) {
    $ini = @parse_ini_string($body, true, INI_SCANNER_RAW);
    return is_array($ini) && isset($ini['fog']) && 1 === count($ini) ? $ini['fog'] : null;
};

// ----- the body

[$code, $body] = WinpeConfig::body(
    'https://10.0.0.1/fog/',
    $io(['10.0.0.1'], ['https://10.0.0.1/fog/' => $pin], [])
);
$t->check('main server over https: 200', 200 === $code);
$t->check(
    'the body is exactly the [fog] section with web, pin and protocol',
    "[fog]\nweb=https://10.0.0.1/fog/\npin=$pin\nprotocol=1\n" === $body
);
$fields = $parse($body);
$t->check('it parses as INI with exactly three keys', null !== $fields && ['web', 'pin', 'protocol'] === array_keys($fields));
$t->check('protocol is the one WinPE protocol this server speaks', ImagingEngine::WINPE_PROTOCOLS === [(string)($fields['protocol'] ?? '')]);

// #2935: the main server's menu over http; fog.ini gets the https form.
[$code, $body] = WinpeConfig::body(
    'http://10.0.0.1/fog/',
    $io(['10.0.0.1'], ['https://10.0.0.1/fog/' => $pin], [])
);
$t->check('main server over http: the https form and its own pin', 200 === $code && "[fog]\nweb=https://10.0.0.1/fog/\npin=$pin\nprotocol=1\n" === $body);

// #2906: a storage node renders it for the main server at 10.0.0.1.
[$code, $body] = WinpeConfig::body(
    'http://10.0.0.1/fog/',
    $io([], [], ['10.0.0.1' => [$pin]])
);
$t->check('a storage node gives the main server https address and stored pin', 200 === $code && "[fog]\nweb=https://10.0.0.1/fog/\npin=$pin\nprotocol=1\n" === $body);

// ----- ip=: the address iPXE fetched the file from (#3029 U4)

$io1 = $io(['10.0.0.1'], ['https://10.0.0.1/fog/' => $pin], []);
[$code, $body] = WinpeConfig::body('https://10.0.0.1/fog/', $io1, '10.0.0.5');
$t->check('with an arrival address the body adds ip= last', 200 === $code && "[fog]\nweb=https://10.0.0.1/fog/\npin=$pin\nprotocol=1\nip=10.0.0.5\n" === $body);
$fields = $parse($body);
$t->check('it parses as INI with exactly web, pin, protocol and ip', null !== $fields && ['web', 'pin', 'protocol', 'ip'] === array_keys($fields));
[$code, $body] = WinpeConfig::body('https://10.0.0.1/fog/', $io1, 'fd00::5');
$t->check('an IPv6 arrival address is written bare', 200 === $code && false !== strpos($body, "\nip=fd00::5\n"));
[$code, $body] = WinpeConfig::body('https://10.0.0.1/fog/', $io1, '::ffff:10.0.0.5');
$t->check('a mapped IPv4 arrival address is written as IPv4', 200 === $code && false !== strpos($body, "\nip=10.0.0.5\n"));
foreach (['', 'fogserver', "10.0.0.5\nx=1", '10.0.0.256', ' 10.0.0.5'] as $bad) {
    [$code, $body] = WinpeConfig::body('https://10.0.0.1/fog/', $io1, $bad);
    $t->check('no ip= for the value ' . json_encode($bad), 200 === $code && false === strpos($body, 'ip='));
}
$t->check('address() gives the IPv4 form of a mapped address', '10.0.0.5' === WinpeConfig::address('::ffff:10.0.0.5'));
$t->check('address() keeps an IPv6 address', 'fd00::5' === WinpeConfig::address('fd00::5'));
foreach ([null, false, '', 'fogserver', "10.0.0.5\n", '10.0.0.5/24', ['10.0.0.5']] as $bad) {
    $t->check('address() refuses ' . json_encode($bad), '' === WinpeConfig::address($bad));
}
$t->check('a refused body has no ip= either', 503 === WinpeConfig::body('', $io([], [], []), '10.0.0.5')[0]
    && false === strpos(WinpeConfig::body('', $io([], [], []), '10.0.0.5')[1], 'ip='));

// ----- fogtoken=: the boot token the request posted (#3576)

$token = str_repeat('0123456789abcdef', 4);
[$code, $body] = WinpeConfig::body('https://10.0.0.1/fog/', $io1, '10.0.0.5', $token);
$t->check('a boot token is the last line', 200 === $code && "[fog]\nweb=https://10.0.0.1/fog/\npin=$pin\nprotocol=1\nip=10.0.0.5\nfogtoken=$token\n" === $body);
$fields = $parse($body);
$t->check('it parses as INI, and the token is as it was', null !== $fields && $token === $fields['fogtoken']);
$t->check('body() writes no value that is not a token', false === strpos(WinpeConfig::body('https://10.0.0.1/fog/', $io1, '', "$token\nx=1")[1], 'x=1'));
foreach ([null, false, '', [$token], strtoupper($token), substr($token, 1), $token . '0', "$token\n", " $token"] as $bad) {
    $t->check('postedToken() refuses ' . json_encode($bad), '' === WinpeConfig::postedToken($bad));
}
$t->check('postedToken() keeps a token', $token === WinpeConfig::postedToken($token));
$t->check('a refused body has no token', false === strpos(WinpeConfig::body('', $io([], [], []), '', $token)[1], 'fogtoken'));

// ----- fails open

$refused = function (array $r) {
    return 503 === $r[0]
        && false === strpos($r[1], 'pin=')
        && false === strpos($r[1], 'web=')
        && false === strpos($r[1], '[fog]');
};
$t->check('a pin read that answers nothing is a 503 with no pin', $refused(WinpeConfig::body(
    'https://10.0.0.1/fog/',
    $io(['10.0.0.1'], [], [])
)));
$t->check('plain http with no pin anywhere is a 503', $refused(WinpeConfig::body(
    'http://10.0.0.1/fog/',
    $io([], [], [])
)));
$t->check('two node rows with two pins is a 503', $refused(WinpeConfig::body(
    'http://10.0.0.1/fog/',
    $io([], [], ['10.0.0.1' => [$pin, $pin2]])
)));
$t->check('a pin read that throws is a 503', $refused(WinpeConfig::body(
    'https://10.0.0.1/fog/',
    [
        'isLocal' => function () {
            return true;
        },
        'localPin' => function () {
            throw new \RuntimeException('tls');
        },
        'nodePins' => function () {
            return [];
        },
    ]
)));
$t->check('a malformed stored pin is a 503', $refused(WinpeConfig::body(
    'http://10.0.0.1/fog/',
    $io([], [], ['10.0.0.1' => ['not-a-pin']])
)));

// ----- edge input

$t->check('a web address with a newline is a 503', $refused(WinpeConfig::body(
    "https://10.0.0.1/fog/\nx=1",
    $io(['10.0.0.1'], ["https://10.0.0.1/fog/\nx=1" => $pin], [])
)));
$t->check('an empty web address is a 503', $refused(WinpeConfig::body('', $io([], [], []))));

$cases = [
    ['http', '10.0.0.1', '/fog/', 'http://10.0.0.1/fog/'],
    ['https', '10.0.0.1', 'fog', 'https://10.0.0.1/fog/'],
    ['http', '10.0.0.1', '/apps/fog/', 'http://10.0.0.1/apps/fog/'],
    ['http', '10.0.0.1', '', 'http://10.0.0.1/'],
    ['http', 'fd00::1', '/fog/', 'http://[fd00::1]/fog/'],
];
foreach ($cases as [$proto, $host, $webroot, $want]) {
    $t->check("webUrl($proto, $host, '$webroot') is $want", $want === WinpeConfig::webUrl($proto, $host, $webroot));
}

// ----- the service file

$file = dirname(__DIR__) . '/packages/web/service/winpe/config.php';
$src = is_readable($file) ? (string)file_get_contents($file) : '';
$t->check('service/winpe/config.php exists', '' !== $src);
$t->check('it declares FOG_MACHINE_REQUEST', 1 === preg_match("/define\(\s*'FOG_MACHINE_REQUEST'\s*,\s*true\s*\)/", $src));
$t->check('it boots FOG', 1 === preg_match('#require\s+.{0,40}commons/base\.inc\.php#', $src));
$t->check('it answers through WinpeConfig::serve()', false !== strpos($src, 'WinpeConfig::serve()'));
foreach (['requestParam', 'rawRequestParam', 'hasRequestParam', '$_GET', '$_POST', '$_REQUEST', '$_COOKIE', 'filter_input', 'php://input'] as $input) {
    $t->check("it reads no request value ($input)", false === strpos($src, $input));
}
$class = dirname(__DIR__) . '/packages/web/src/Boot/WinpeConfig.php';
$classSrc = is_readable($class) ? (string)file_get_contents($class) : '';
$t->check(
    'WinpeConfig reads the posted boot token, once, through postedToken()',
    1 === substr_count($classSrc, "self::postedToken(filter_input(INPUT_POST, 'fogtoken'))")
);
// The MAC of the host and its task ID (#4563), only through postedTask().
$named = 'filter_input(INPUT_POST, self::MAC_FIELD), filter_input(INPUT_POST, self::TASK_FIELD)';
$t->check(
    'WinpeConfig reads the posted MAC and task ID, once, and body() writes them only through postedTask()',
    1 === substr_count($classSrc, "[$named]")
    && 1 === substr_count($classSrc, 'elseif ($task = self::postedTask($task[0] ?? null, $task[1] ?? null))')
);
$rest = str_replace(["filter_input(INPUT_POST, 'fogtoken')", $named], '', $classSrc);
foreach (['requestParam', '$_GET', '$_POST', '$_REQUEST', '$_COOKIE', 'filter_input', 'INPUT_', 'php://input'] as $input) {
    $t->check("WinpeConfig reads no other request value ($input)", '' !== $classSrc && false === strpos($rest, $input));
}
$t->check('it sends no-store', false !== strpos($classSrc, 'Cache-Control: no-store'));
$t->check(
    'serve() passes SERVER_ADDR to body(), which writes ip= only through address()',
    1 === preg_match("/\\(string\\)\\(\\\$_SERVER\\['SERVER_ADDR'\\] \\?\\? ''\\)/", $classSrc)
);

// ----- the static winpeshl.ini beside it (T2)

$shl = dirname(__DIR__) . '/packages/web/service/winpe/winpeshl.ini';
$shlSrc = is_readable($shl) ? (string)file_get_contents($shl) : '';
$apps = @parse_ini_string($shlSrc, true, INI_SCANNER_RAW);
$t->check('winpeshl.ini is one [LaunchApps] section', is_array($apps) && ['LaunchApps'] === array_keys($apps));
$lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $shlSrc)), function ($l) {
    return '' !== $l && ';' !== $l[0] && '[' !== $l[0];
}));
$t->check(
    'winpeshl.ini runs wpeinit, then the FOG script with PowerShell, and nothing else',
    [
        '%SYSTEMROOT%\System32\wpeinit.exe',
        '%SYSTEMROOT%\System32\WindowsPowerShell\v1.0\powershell.exe, -NoProfile -ExecutionPolicy Bypass -File %SYSTEMROOT%\System32\fogwinpe.ps1',
    ] === $lines
);

// ----- the folder never lists its files

$index = (string)@file_get_contents(dirname(__DIR__) . '/packages/web/service/winpe/index.php');
$t->check(
    'service/winpe/index.php redirects, so the folder is never listed',
    false !== strpos($index, "header('Location: ../../management/index.php', true, 308);")
    && false !== strpos($index, 'exit;')
);

$t->finish();
