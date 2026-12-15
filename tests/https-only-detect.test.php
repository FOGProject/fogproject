<?php
/**
 * HttpsOnly::requestIsHttps() truth table (RFC 6749 section 3.2, row 44).
 *
 * The function answers true only on positive evidence: the web server's
 * HTTPS variable, or an X-Forwarded-Proto of https from a listed proxy.
 * Everything else, including a missing variable, is "not HTTPS".
 *
 * Usage: php tests/https-only-detect.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\HttpsOnly;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('https-only-detect');
FogTestHarness::fakeDb();
$t = new FogChecks();

$proxy = '10.0.0.5';
$via = function ($proto, $addr = '10.0.0.5') {
    return ['REMOTE_ADDR' => $addr, 'HTTP_X_FORWARDED_PROTO' => $proto];
};

// The HTTPS variable: not empty and not "off", any case.
foreach (['on' => true, 'ON' => true, '1' => true, 'off' => false, 'OFF' => false, 'Off' => false, '' => false] as $value => $want) {
    $t->check(
        "HTTPS='$value' is " . ($want ? 'HTTPS' : 'not HTTPS'),
        $want === HttpsOnly::requestIsHttps(['HTTPS' => $value, 'REMOTE_ADDR' => '203.0.113.9'], '')
    );
}
$t->check('no variable at all is not HTTPS', false === HttpsOnly::requestIsHttps([], ''));
$t->check(
    'HTTPS off falls through to a trusted proxy header',
    true === HttpsOnly::requestIsHttps(['HTTPS' => 'off'] + $via('https'), $proxy)
);

// X-Forwarded-Proto from a listed proxy.
$t->check('https from a listed proxy', true === HttpsOnly::requestIsHttps($via('https'), $proxy));
$t->check('HTTPS in capitals', true === HttpsOnly::requestIsHttps($via(' HTTPS '), $proxy));
$t->check('every value https', true === HttpsOnly::requestIsHttps($via('https,https'), $proxy));
$t->check('every value https, with a space', true === HttpsOnly::requestIsHttps($via('https, https'), $proxy));
$t->check('https then http', false === HttpsOnly::requestIsHttps($via('https, http'), $proxy));
$t->check('http then https', false === HttpsOnly::requestIsHttps($via('http,https'), $proxy));
$t->check('a trailing empty value', false === HttpsOnly::requestIsHttps($via('https,'), $proxy));
$t->check('http', false === HttpsOnly::requestIsHttps($via('http'), $proxy));
$t->check('wss is not https', false === HttpsOnly::requestIsHttps($via('wss'), $proxy));
$t->check('an empty header', false === HttpsOnly::requestIsHttps($via(''), $proxy));
$t->check(
    'no header',
    false === HttpsOnly::requestIsHttps(['REMOTE_ADDR' => '10.0.0.5'], $proxy)
);

// Who counts as a proxy.
$t->check('an unlisted address', false === HttpsOnly::requestIsHttps($via('https', '10.0.0.6'), $proxy));
$t->check('an empty list trusts none', false === HttpsOnly::requestIsHttps($via('https'), ''));
$t->check('a CIDR entry', true === HttpsOnly::requestIsHttps($via('https', '10.0.0.77'), '10.0.0.0/24'));
$t->check('outside the CIDR entry', false === HttpsOnly::requestIsHttps($via('https', '10.0.1.77'), '10.0.0.0/24'));
$t->check('a list split by comma and space', true === HttpsOnly::requestIsHttps($via('https', '192.0.2.1'), '10.0.0.5, 192.0.2.1'));
$t->check('a list split by newline', true === HttpsOnly::requestIsHttps($via('https', '192.0.2.1'), "10.0.0.5\n192.0.2.1"));
$t->check('an IPv6 entry', true === HttpsOnly::requestIsHttps($via('https', '2001:db8::1'), '2001:db8::/32'));
$t->check(
    'an IPv4-mapped REMOTE_ADDR does not match an IPv4 entry',
    false === HttpsOnly::requestIsHttps($via('https', '::ffff:10.0.0.5'), '10.0.0.5')
);
$t->check(
    'an IPv4-mapped REMOTE_ADDR matches an entry in the same form',
    true === HttpsOnly::requestIsHttps($via('https', '::ffff:10.0.0.5'), '::ffff:10.0.0.5')
);
$t->check(
    'no REMOTE_ADDR',
    false === HttpsOnly::requestIsHttps(['HTTP_X_FORWARDED_PROTO' => 'https'], $proxy)
);
$t->check(
    'a garbage list entry trusts nothing',
    false === HttpsOnly::requestIsHttps($via('https'), 'not-an-address')
);

// What a client can send, or what proves nothing, is ignored.
$t->check(
    'SERVER_PORT 443 alone',
    false === HttpsOnly::requestIsHttps(['SERVER_PORT' => '443', 'REMOTE_ADDR' => '10.0.0.5'], $proxy)
);
$t->check(
    'REQUEST_SCHEME https alone',
    false === HttpsOnly::requestIsHttps(['REQUEST_SCHEME' => 'https', 'REMOTE_ADDR' => '10.0.0.5'], $proxy)
);
$t->check(
    'a Forwarded header from a listed proxy',
    false === HttpsOnly::requestIsHttps(['HTTP_FORWARDED' => 'proto=https', 'REMOTE_ADDR' => '10.0.0.5'], $proxy)
);
$t->check(
    'an X-Forwarded-For header does not make a client a proxy',
    false === HttpsOnly::requestIsHttps(
        ['HTTP_X_FORWARDED_FOR' => '10.0.0.5', 'HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.9'],
        $proxy
    )
);

// A bad entry must never widen trust: ipInCidr() casts the prefix with (int),
// so these used to become /0 and trust every client.
foreach (['10.0.0.0/abc', '10.0.0.0/', '0.0.0.0/0', '::/0', '10.0.0.0/33', '10.0.0.0/-1', '::/129'] as $bad) {
    $t->check(
        "list '$bad' trusts no client",
        false === HttpsOnly::requestIsHttps($via('https', '203.0.113.9'), $bad)
    );
}
$t->check(
    'a bad entry does not hide a good one',
    true === HttpsOnly::requestIsHttps($via('https', '10.0.0.5'), '10.0.0.0/abc 10.0.0.5')
);

$t->finish();
