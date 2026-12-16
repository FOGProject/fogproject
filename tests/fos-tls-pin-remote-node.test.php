<?php
/**
 * FosTlsPin::kernelWeb(): the FOS kernel line of a storage node (#2906).
 *
 * A storage node renders the boot menu over http for a web host that is the
 * main server. FOS refuses to fetch the scripts it runs as root from an http
 * web= with no pin. kernelWeb() gives https and the main server's stored
 * tlsPin when the web host is an IP literal, is not this machine, is not
 * loopback, and enabled node rows at it give exactly one pin.
 *
 * Driven through its seams (isLocal, localPin, nodePins); no network.
 *
 * Usage: php tests/fos-tls-pin-remote-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once dirname(__DIR__) . '/packages/web/src/Boot/FosTlsPin.php';

use FOG\Boot\FosTlsPin;

$pinA = str_repeat('A', 43) . '=';
$pinB = str_repeat('B', 43) . '=';
$checks = 0;
$failures = 0;
$check = function ($label, $ok, $detail = '') use (&$checks, &$failures) {
    $checks++;
    if ($ok) {
        echo "ok   $label\n";
        return;
    }
    $failures++;
    echo "FAIL $label" . ('' === $detail ? '' : " ($detail)") . "\n";
};

/**
 * Build the seams. $pins maps a packed address to its rows' tlsPin values,
 * so IPv6 spellings of one address match the way the real seam compares.
 */
$io = function (array $pins, array $local = [], array $localPins = []) {
    return [
        'isLocal' => function (string $ip) use ($local) {
            return in_array($ip, $local, true);
        },
        'localPin' => function (string $url) use ($localPins) {
            return $localPins[$url] ?? '';
        },
        'nodePins' => function (string $ip) use ($pins) {
            return $pins[bin2hex((string)inet_pton($ip))] ?? [];
        },
    ];
};
$key = function ($ip) {
    return bin2hex(inet_pton($ip));
};
$show = function ($r) {
    return json_encode($r);
};

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => [$pinA]])
);
$check(
    '1. remote IPv4 host with one pin: https URL, path kept, pin',
    ['https://192.0.2.7/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7:8080/apps/fog/',
    $io([$key('192.0.2.7') => [$pinA]])
);
$check(
    '2. an explicit port is kept',
    ['https://192.0.2.7:8080/apps/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://[2001:db8::7]/fog/',
    $io([$key('2001:db8::7') => [$pinA]])
);
$check(
    '3. an IPv6 literal stays bracketed',
    ['https://[2001:db8::7]/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://[2001:DB8:0:0:0:0:0:7]/fog/',
    $io([$key('2001:db8::7') => [$pinA]])
);
$check(
    '3b. another spelling of the same IPv6 address matches the row',
    ['https://[2001:DB8:0:0:0:0:0:7]/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb('http://192.0.2.7/fog/', $io([]));
$check(
    '4. no row: unchanged, no pin',
    ['http://192.0.2.7/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => [$pinA, $pinB]])
);
$check(
    '5. two rows with different pins: unchanged, no pin',
    ['http://192.0.2.7/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => [$pinA, $pinA]])
);
$check(
    '5b. two rows with the same pin count as one pin',
    ['https://192.0.2.7/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => ['', 'not a pin', $pinA . "\n"]])
);
$check(
    '6. rows with a non-pin value are ignored',
    ['http://192.0.2.7/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => ['not a pin', $pinA]])
);
$check(
    '6b. a non-pin row beside one pin leaves that pin',
    ['https://192.0.2.7/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://main.example/fog/',
    $io([$key('192.0.2.7') => [$pinA]])
);
$check(
    '7. a host NAME is unchanged, no pin',
    ['http://main.example/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'https://192.0.2.9/fog/',
    $io([$key('192.0.2.9') => [$pinB]], ['192.0.2.9'], ['https://192.0.2.9/fog/' => $pinA])
);
$check(
    '8. a local host keeps today\'s local pin',
    ['https://192.0.2.9/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.9/fog/',
    $io([$key('192.0.2.9') => [$pinB]], ['192.0.2.9'])
);
$check(
    '8b. an http local host with a row is unchanged (not rewritten to a node pin)',
    ['http://192.0.2.9/fog/', ''] === $r,
    $show($r)
);

// #2935: the main server's own line, boot.php fetched over http.
$r = FosTlsPin::kernelWeb(
    'http://192.0.2.9/fog/',
    $io([], ['192.0.2.9'], ['https://192.0.2.9/fog/' => $pinA])
);
$check(
    '10. an http local host that serves a key: https form and its own pin',
    ['https://192.0.2.9/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.9:80/fog/',
    $io([], ['192.0.2.9'], ['https://192.0.2.9/fog/' => $pinA])
);
$check(
    '10b. an explicit :80 maps to the https default port',
    ['https://192.0.2.9/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://[2001:db8::9]/fog/',
    $io([], ['2001:db8::9'], ['https://[2001:db8::9]/fog/' => $pinA])
);
$check(
    '10c. an http local IPv6 host stays bracketed',
    ['https://[2001:db8::9]/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://fog.example/fog/',
    $io([], [], ['https://fog.example/fog/' => $pinA])
);
$check(
    '10d. a host name localPin() pins on https: https form and its pin',
    ['https://fog.example/fog/', " fogpin=$pinA"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.9:8080/fog/',
    $io([], ['192.0.2.9'], ['https://192.0.2.9:8080/fog/' => $pinA, 'https://192.0.2.9/fog/' => $pinA])
);
$check(
    '10e. a non-default http port is unchanged, no pin',
    ['http://192.0.2.9:8080/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://192.0.2.7/fog/',
    $io([$key('192.0.2.7') => [$pinA]], [], ['https://192.0.2.7/fog/' => $pinB])
);
$check(
    '10f. a local pin on the https form wins over a node row pin',
    ['https://192.0.2.7/fog/', " fogpin=$pinB"] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://127.0.0.1/fog/',
    $io([], ['127.0.0.1'], ['https://127.0.0.1/fog/' => $pinA])
);
$check(
    '10g. a loopback IPv4 host that serves a key is unchanged',
    ['http://127.0.0.1/fog/', ''] === $r,
    $show($r)
);
$r = FosTlsPin::kernelWeb(
    'http://[::1]/fog/',
    $io([], ['::1'], ['https://[::1]/fog/' => $pinA])
);
$check(
    '10h. a loopback IPv6 host that serves a key is unchanged',
    ['http://[::1]/fog/', ''] === $r,
    $show($r)
);

$r = FosTlsPin::kernelWeb(
    'http://127.0.0.1/fog/',
    $io([$key('127.0.0.1') => [$pinA]])
);
$check('9. a loopback IPv4 host is unchanged', ['http://127.0.0.1/fog/', ''] === $r, $show($r));
$r = FosTlsPin::kernelWeb(
    'http://[::1]/fog/',
    $io([$key('::1') => [$pinA]])
);
$check('9b. a loopback IPv6 host is unchanged', ['http://[::1]/fog/', ''] === $r, $show($r));

echo "\nfos-tls-pin-remote-node: $checks checks, $failures failed\n";
exit($failures ? 1 : 0);
