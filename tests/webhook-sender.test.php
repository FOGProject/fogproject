<?php
/**
 * The webhook sender's parts: signature, retry schedule, URL guard, owner
 * filter and the HTTP send.
 *
 * ADR 0051 section 6. No database. The passes that read and write the
 * webhook tables are in tests/webhook-sender-pass.test.php. This checks:
 *
 *   - the signature: one literal vector (computed with openssl, not with the
 *     code under test), the format, and the signing string order
 *   - the header: two signatures while the old secret is valid, one after
 *   - the retry schedule: the five delays within 10 percent, dead after the
 *     5th retry, and the pause limit
 *   - the URL guard: each refused class in more than one spelling, a name
 *     with two addresses where the second is refused, private allowed by
 *     default and refused at ALLOW_PRIVATE=0, this server refused and
 *     allowed at ALLOW_SELF=1. DNS is a table: no real lookup runs
 *   - the owner filter: restricted owner, hostless event, owner without
 *     webhook.view, owner that no longer exists, and the event list match
 *   - the HTTP send against a real listener on 127.0.0.1 (port 0): the
 *     headers and the body arrive, a 302 is not followed, a long answer is
 *     cut at 1 KiB, a refused connection is status 0 and the options hold
 *     the 10 second timeout, the pin, the TLS verification and no proxy
 *
 * The send test calls Transport::send() directly. The guard always refuses
 * loopback, and the guard is not part of Transport.
 *
 * Usage: php tests/webhook-sender.test.php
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

use FOG\Webhook\Matcher;
use FOG\Webhook\RetrySchedule;
use FOG\Webhook\Signer;
use FOG\Webhook\Transport;
use FOG\Webhook\UrlGuard;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('webhook-sender');
FogTestHarness::fakeDb();
$t = new FogChecks();

// ---------------------------------------------------------- the signature

$eventID = '11111111-2222-4333-8444-555555555555';
$body = '{"id":"11111111-2222-4333-8444-555555555555","type":"task.failed"}';
// The literal comes from: printf '%s' "<ts>.<id>.<body>" | openssl dgst
// -sha256 -hmac <secret>. The code under test did not make it.
$vector = 'v1=1a071200824765f6ef58f9fad3f106202b19fd8e1d97e71b4339c989be52f156';
$t->check(
    'sign() matches the openssl vector',
    $vector === Signer::sign('whsec_vector_secret', 1700000000, $eventID, $body)
);
$t->check(
    'and is v1= plus lowercase hex of HMAC-SHA256 over "<ts>.<id>.<body>"',
    'v1=' . hash_hmac(
        'sha256',
        '1700000000.' . $eventID . '.' . $body,
        'whsec_vector_secret'
    ) === $vector
    && 1 === preg_match('/^v1=[0-9a-f]{64}$/', $vector)
);
$t->check(
    'a different timestamp changes it',
    $vector !== Signer::sign('whsec_vector_secret', 1700000001, $eventID, $body)
);
$t->check(
    'a different body changes it',
    $vector !== Signer::sign('whsec_vector_secret', 1700000000, $eventID, $body . ' ')
);
$t->check(
    'a different event id changes it',
    $vector !== Signer::sign('whsec_vector_secret', 1700000000, 'x' . $eventID, $body)
);

// ------------------------------------------------- dual secret (rotation)

$old = 'v1=8f764d07b5212dce0645cc1982f44ca0aeebd2551611ac0712c8c1aba2cce8e6';
$t->check(
    'during a rotation the header carries the current signature, then the old',
    $vector . ',' . $old === Signer::header(
        ['whsec_vector_secret', 'whsec_vector_old'],
        1700000000,
        $eventID,
        $body
    )
);
$t->check(
    'after the old secret expires the header carries one signature',
    $vector === Signer::header(['whsec_vector_secret'], 1700000000, $eventID, $body)
);

// ------------------------------------------------------ the retry schedule

// Read through reflection: phpstan folds a class constant compared with its
// own literal and reports the check as always true.
$retryConst = (new \ReflectionClass(RetrySchedule::class))->getConstants();
$sendConst = (new \ReflectionClass(Transport::class))->getConstants();
$t->check(
    'the delays are 30 s, 2 min, 10 min, 1 h and 6 h',
    [30, 120, 600, 3600, 21600] === $retryConst['DELAYS']
);
foreach (RetrySchedule::DELAYS as $i => $base) {
    $attempts = $i + 1;
    $lo = RetrySchedule::delayAfter($attempts, static function () {
        return -1;
    });
    $hi = RetrySchedule::delayAfter($attempts, static function () {
        return 1;
    });
    $mid = RetrySchedule::delayAfter($attempts, static function () {
        return 0;
    });
    $t->check(
        "after attempt $attempts the delay is $base s, within 10 percent",
        $mid === $base
        && $lo === (int)round($base * 0.9)
        && $hi === (int)round($base * 1.1)
    );
    $real = [];
    for ($n = 0; $n < 50; $n++) {
        $real[] = RetrySchedule::delayAfter($attempts);
    }
    $t->check(
        "the real random source stays inside the bounds for retry $attempts",
        min($real) >= (int)round($base * 0.9) && max($real) <= (int)round($base * 1.1)
    );
}
$t->check(
    'after the 6th attempt (the 5th retry) there is no delay: the delivery is dead',
    null === RetrySchedule::delayAfter(6)
);
$t->check('and attempt 0 or less has none', null === RetrySchedule::delayAfter(0));
$t->check('an endpoint pauses at 50 dead deliveries', 50 === $retryConst['PAUSE_AT']);

// --------------------------------------------------------- the URL guard

UrlGuard::$settings = [
    'FOG_WEBHOOK_ALLOW_SELF' => '0',
    'FOG_WEBHOOK_ALLOW_PRIVATE' => '1',
    'FOG_WEB_HOST' => 'fog.lan'
];
$dns = [
    'fog.lan' => ['10.9.8.7'],
    'good.example' => ['93.184.216.34'],
    'b.example' => ['93.184.216.34'],
    'two.example' => ['93.184.216.34', '127.0.0.1'],
    'two-first.example' => ['127.0.0.1', '93.184.216.34'],
    'two6.example' => ['93.184.216.34', '::1'],
    'meta.example' => ['169.254.169.254'],
    'lan.example' => ['192.168.77.5'],
    'dual.example' => ['93.184.216.34', '2001:db8::5'],
    'self.example' => ['192.168.1.50'],
    'alias.example' => ['203.0.113.9'],
    'san.example' => ['203.0.113.21'],
    'host.example' => ['203.0.113.22'],
    // A wildcard SAN entry names no host: the guard must not look it up.
    '*.wild.example' => ['203.0.113.30']
];
// The guard reads .fognetwork: none here unless a check sets one.
UrlGuard::$networkFile = '/nonexistent/.fognetwork';
UrlGuard::$resolver = static function ($host) use ($dns) {
    // S2: a host spelled in a way only the guard's own name check can
    // refuse still "resolves" to a public address here. Otherwise the fake
    // resolver would refuse it for a different reason and the test would
    // pass with the name check removed.
    if (1 === preg_match('/[%@ _\x80-\xff]|^-|-\.|-$|\.\.|[a-z0-9]{64}|^(?:[^.]+\.){50}/i', $host)) {
        return ['93.184.216.34'];
    }
    return $dns[$host] ?? [];
};
UrlGuard::$interfaces = static function () {
    return ['192.168.1.50', 'fe80::9%eth0', '2001:db8::99'];
};
$ok = function ($url) {
    return UrlGuard::check($url)['ok'];
};

$refused = [
    'loopback 127.0.0.1' => 'http://127.0.0.1/hook',
    'loopback 127.1' => 'http://127.1/hook',
    'loopback 127.255.255.254' => 'http://127.255.255.254/',
    'loopback as one decimal number' => 'http://2130706433/',
    'loopback in hex' => 'http://0x7f000001/',
    'loopback in dotted hex' => 'http://0x7f.0.0.1/',
    'loopback in octal' => 'http://0177.0.0.1/',
    'loopback ::1' => 'http://[::1]/hook',
    'loopback ::1 in long form' => 'http://[0:0:0:0:0:0:0:1]:8080/',
    'mapped loopback, dotted' => 'http://[::ffff:127.0.0.1]/',
    'mapped loopback, hex' => 'http://[::ffff:7f00:1]/',
    'unspecified 0.0.0.0' => 'http://0.0.0.0/',
    'unspecified 0' => 'http://0/',
    'unspecified ::' => 'http://[::]/',
    'mapped unspecified' => 'http://[::ffff:0.0.0.0]/',
    'link-local metadata address' => 'http://169.254.169.254/latest/meta-data/',
    'link-local 169.254.0.1' => 'http://169.254.0.1/',
    'link-local fe80::1' => 'http://[fe80::1]/',
    'link-local febf::1' => 'http://[febf::1]/',
    'mapped link-local' => 'http://[::ffff:169.254.169.254]/',
    'compatible-form loopback ::7f00:1' => 'http://[::7f00:1]/',
    'a name that resolves to link-local' => 'http://meta.example/',
    'two addresses, the second loopback' => 'http://two.example/',
    'two addresses, the first loopback' => 'http://two-first.example/',
    'two addresses, the second ::1' => 'http://two6.example/',
    'a name that does not resolve' => 'http://nowhere.example/',
    'a scheme that is not http(s): ftp' => 'ftp://good.example/',
    'a scheme that is not http(s): file' => 'file:///etc/passwd',
    'no host' => 'http:///path',
    'not a URL' => 'just text',
    'a bad numeric host' => 'http://0x/',
    // S2: spellings curl reads differently from the resolver.
    'a percent-encoded host (%6clocalhost)' => 'http://%6clocalhost:9/',
    'a percent sign after an address (127.0.0.1%2f)' => 'http://127.0.0.1%2f/',
    'userinfo' => 'http://a@b.example/',
    'userinfo with a password' => 'http://a:b@good.example/',
    'a space in the host' => 'http://bad host.example/',
    'a space in the path' => 'http://good.example/a b',
    'an IDN that is not punycode' => "http://b\xc3\xbccher.example/",
    'a label with a leading hyphen' => 'http://-a.example/',
    'a label with a trailing hyphen' => 'http://a-.example/',
    'an empty label' => 'http://a..example/',
    'a label of 64 characters' => 'http://' . str_repeat('a', 64) . '.example/',
    'a name over 253 characters' => 'http://' . implode('.', array_fill(0, 60, 'abcd')) . '/',
    'an underscore in the host' => 'http://a_b.example/'
];
foreach ($refused as $label => $url) {
    $r = UrlGuard::check($url);
    $t->check("refused: $label", false === $r['ok'] && '' !== $r['reason']);
}
$t->check(
    'the refusal of "two addresses" names both checked addresses',
    ['93.184.216.34', '127.0.0.1'] === UrlGuard::check('http://two.example/')['addresses']
);

$t->check('a public name is allowed', $ok('https://good.example/hook'));
$t->check('a punycode IDN is a valid name (it then resolves or not)', 'The URL name does not resolve' === UrlGuard::check('http://xn--bcher-kva.example/')['reason']);
$t->check('a trailing dot on a name is valid (the fake resolver has no such key, so it reaches the lookup)', 'The URL name does not resolve' === UrlGuard::check('https://good.example./hook')['reason']);
$bracketed = UrlGuard::check('http://[2001:db8::1]:8080/');
$t->check(
    'a bracketed IPv6 literal with a port parses, and is allowed with that one address',
    true === $bracketed['ok'] && '' === $bracketed['reason']
    && ['2001:db8::1'] === $bracketed['addresses']
);
$t->check(
    'and the checked addresses are returned',
    ['93.184.216.34'] === UrlGuard::check('https://good.example/hook')['addresses']
);
$t->check('a public IPv4 literal is allowed', $ok('http://93.184.216.34:8080/x'));
$t->check('a public IPv6 literal is allowed', $ok('http://[2001:db8::1]/x'));
$t->check('172.32.0.1 is public, not RFC 1918', $ok('http://172.32.0.1/'));
$t->check('a name with an IPv4 and an IPv6 address is allowed', $ok('http://dual.example/'));

$private = [
    'http://10.1.2.3/' => '10/8',
    'http://172.16.0.1/' => '172.16/12',
    'http://172.31.255.254/' => '172.16/12, top',
    'http://192.168.1.1/' => '192.168/16',
    'http://100.64.0.1/' => '100.64/10',
    'http://[fd00::1]/' => 'fc00::/7 (fd)',
    'http://[fc00::1]/' => 'fc00::/7 (fc)',
    'http://[::ffff:10.0.0.1]/' => 'mapped 10/8',
    'http://lan.example/' => 'a name on 192.168/16'
];
foreach ($private as $url => $label) {
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '1';
    $allowed = $ok($url);
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '0';
    $refusedNow = !$ok($url);
    $t->check("private $label: allowed by default, refused at ALLOW_PRIVATE=0", $allowed && $refusedNow);
}
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '0';
$t->check('a public address still passes at ALLOW_PRIVATE=0', $ok('http://good.example/'));
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '1';

// This server: the address FOG_WEB_HOST names and every interface address.
$selfUrls = [
    'the FOG_WEB_HOST address' => 'http://10.9.8.7/',
    'the FOG_WEB_HOST name' => 'http://fog.lan/',
    'an interface address' => 'http://192.168.1.50:8080/',
    'an interface address, mapped' => 'http://[::ffff:192.168.1.50]/',
    'an interface IPv6 address' => 'http://[2001:db8::99]/',
    'a name that resolves to an interface address' => 'http://self.example/'
];
foreach ($selfUrls as $label => $url) {
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '0';
    $r = UrlGuard::check($url);
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '1';
    $allowed = $ok($url);
    $t->check("self: $label is refused, and allowed at ALLOW_SELF=1", !$r['ok'] && $allowed);
}
// The addresses only .fognetwork knows: NET_extra_server_ips (IPv4 and IPv6),
// and the names of NET_extra_server_names, PKI_san_dns_names (a "*." wildcard
// entry skipped) and NET_hostname, resolved. They are on no interface and are
// not FOG_WEB_HOST: before the installer published them, a URL to them passed.
$netDir = (string)tempnam(sys_get_temp_dir(), 'fog-whsender-net-');
unlink($netDir);
mkdir($netDir, 0700, true);
$netFile = $netDir . '/.fognetwork';
register_shutdown_function(function () use ($netDir, $netFile) {
    @unlink($netFile);
    @rmdir($netDir);
});
file_put_contents(
    $netFile,
    "NET_extra_server_ips='198.51.100.7 2001:db8::77'\n"
    . "NET_extra_server_names='alias.example'\n"
    . "PKI_san_dns_names='san.example *.wild.example'\n"
    . "NET_hostname='host.example'\n"
);
UrlGuard::$networkFile = $netFile;
// The guard keeps its own-address set until a reset (the sender resets it each
// pass), so every change of the file or the resolver is followed by one.
UrlGuard::resetCache();
$extraUrls = [
    'a NET_extra_server_ips IPv4 address' => 'http://198.51.100.7/',
    'a NET_extra_server_ips IPv6 address' => 'http://[2001:db8::77]/',
    'the address a NET_extra_server_names name resolves to' => 'http://203.0.113.9/',
    'a NET_extra_server_names name' => 'http://alias.example/',
    'the address a PKI_san_dns_names name resolves to' => 'http://203.0.113.21/',
    'a PKI_san_dns_names name' => 'http://san.example/',
    'the address NET_hostname resolves to' => 'http://203.0.113.22/',
    'the NET_hostname name' => 'http://host.example/'
];
foreach ($extraUrls as $label => $url) {
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '0';
    $r = UrlGuard::check($url);
    UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '1';
    $allowed = $ok($url);
    $t->check("self (.fognetwork): $label is refused, and allowed at ALLOW_SELF=1", !$r['ok'] && $allowed);
}
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '0';
$t->check('self (.fognetwork): a wildcard PKI_san_dns_names entry is skipped, not looked up', $ok('http://203.0.113.30/'));
// With no readable .fognetwork the same URLs pass, as before this key.
UrlGuard::$networkFile = $netDir . '/missing';
UrlGuard::resetCache();
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '0';
$t->check('self (.fognetwork): a missing file adds nothing', $ok('http://198.51.100.7/') && $ok('http://alias.example/'));
UrlGuard::$networkFile = $netFile;
// One bad entry in a list skips that entry only: the good ones still guard.
// The CA prompt writes free text, so a comma and a trailing dot are real.
file_put_contents(
    $netFile,
    "NET_extra_server_ips='198.51.100.7 nonsense 2001:db8::77'\n"
    . "NET_extra_server_names='alias.example, bad_name! san.example.'\n"
    . "PKI_san_dns_names='*.wild.example host.example'\n"
);
UrlGuard::resetCache();
$t->check(
    'self (.fognetwork): a list with one bad entry still guards the good ones',
    !$ok('http://198.51.100.7/') && !$ok('http://[2001:db8::77]/')
    && !$ok('http://203.0.113.9/') && !$ok('http://203.0.113.21/')
    && !$ok('http://203.0.113.22/') && $ok('http://203.0.113.30/')
);
// The memo: a name resolves once per pass, not once per URL. The counting
// resolver wraps the fake one and the cache is reset like runPass() does.
$calls = [];
$fake = UrlGuard::$resolver;
UrlGuard::$resolver = static function ($host) use (&$calls, $fake) {
    $calls[$host] = ($calls[$host] ?? 0) + 1;
    return $fake($host);
};
UrlGuard::resetCache();
UrlGuard::check('http://good.example/');
UrlGuard::check('http://198.51.100.9/');
$t->check(
    'self memo: across two checks in one pass each self name resolves once',
    1 === ($calls['alias.example'] ?? 0) && 1 === ($calls['san.example'] ?? 0)
    && 1 === ($calls['host.example'] ?? 0) && 1 === ($calls['fog.lan'] ?? 0)
);
UrlGuard::resetCache();
UrlGuard::check('http://good.example/');
$t->check('self memo: a reset resolves them again', 2 === ($calls['alias.example'] ?? 0));
// A self name that resolves to nothing is noted for the sender's log, and
// adds no address.
file_put_contents($netFile, "NET_extra_server_names='ghost.example'\n");
UrlGuard::resetCache();
UrlGuard::check('http://good.example/');
$t->check('self: a name that resolves to nothing is listed as unresolved', ['ghost.example'] === UrlGuard::unresolvedNames());
UrlGuard::$resolver = $fake;
// The installer writes a quote inside a value as '\'' (settingLine). One quote
// typed at the CA prompt spoils its own entry and not the whole list.
file_put_contents($netFile, "PKI_san_dns_names='san.example o'\\''brien.example'\n");
UrlGuard::resetCache();
$t->check('self (.fognetwork): an entry with an escaped quote is skipped alone, the good one still guards', !$ok('http://203.0.113.21/'));
unlink($netFile);
rmdir($netDir);
// The other tests of the guard do not read the installed .fognetwork.
UrlGuard::$networkFile = '/nonexistent/.fognetwork';
UrlGuard::resetCache();
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '1';
$t->check('ALLOW_SELF=1 does not allow loopback', !$ok('http://127.0.0.1/') && !$ok('http://[::1]/'));
$t->check('ALLOW_SELF=1 does not allow link-local', !$ok('http://169.254.169.254/'));
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '0';
$t->check('ALLOW_SELF=1 with ALLOW_PRIVATE=0 still refuses a private self address', !$ok('http://192.168.1.50/'));
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_PRIVATE'] = '1';
UrlGuard::$settings['FOG_WEBHOOK_ALLOW_SELF'] = '0';
$t->check('a public address is not "self"', $ok('http://good.example/'));

// ---------------------------------------------------------- the owner filter

$t->check('empty list: all events', Matcher::eventMatches([], 'task.failed'));
$t->check('exact name', Matcher::eventMatches(['task.failed'], 'task.failed'));
$t->check('another exact name does not match', !Matcher::eventMatches(['task.completed'], 'task.failed'));
$t->check('prefix task.* matches task.canceled', Matcher::eventMatches(['task.*'], 'task.canceled'));
$t->check('prefix host.* does not match task.failed', !Matcher::eventMatches(['host.*'], 'task.failed'));
$t->check('a bare star is not a prefix', !Matcher::eventMatches(['*'], 'task.failed'));
$t->check(
    'a list matches when any entry does',
    Matcher::eventMatches(['task.completed', 'task.failed'], 'task.failed')
);

// The owners: 1 holds '*'; 2 holds webhook.view and sees host 7 only; 3
// holds no webhook.view; 4 is unscoped (catch-all site) with view; 9 is gone.
$policy = [
    'exists' => static function ($o) {
        return 9 !== $o;
    },
    'can' => static function ($perm, $o) {
        return 'webhook.view' === $perm && in_array($o, [1, 2, 4, 9], true);
    },
    'inScope' => static function ($h, $o) {
        return 1 === $o || 4 === $o || (2 === $o && 7 === $h);
    },
    'unrestricted' => static function ($o) {
        return 1 === $o;
    },
    'unscoped' => static function ($o) {
        return 4 === $o;
    }
];
Matcher::$policy = $policy;
$t->check('unrestricted owner: host event', Matcher::ownerMayReceive(1, 7));
$t->check('restricted owner: a host in scope', Matcher::ownerMayReceive(2, 7));
$t->check('restricted owner: a host out of scope gets nothing', !Matcher::ownerMayReceive(2, 8));
$t->check('unrestricted owner: hostless event', Matcher::ownerMayReceive(1, null));
$t->check('unscoped (catch-all) owner: hostless event', Matcher::ownerMayReceive(4, null));
$t->check('restricted owner: hostless event gets nothing (fails closed)', !Matcher::ownerMayReceive(2, null));
$t->check('a host id of 0 is hostless', !Matcher::ownerMayReceive(2, 0) && Matcher::ownerMayReceive(1, 0));
$t->check('owner without webhook.view gets nothing, in scope or not', !Matcher::ownerMayReceive(3, 7) && !Matcher::ownerMayReceive(3, null));
$t->check('an owner that no longer exists gets nothing', !Matcher::ownerMayReceive(9, 7));
$t->check('owner id 0 gets nothing', !Matcher::ownerMayReceive(0, 7));
Matcher::$policy = null;
// The default policy is the real Authorization and SiteScope, named with an
// explicit owner id each time. A daemon has no signed-in user, so a call
// without the id would answer for nobody.
$matcher = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Webhook/Matcher.php');
$matcher = (string)preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $matcher);
$t->check(
    'the default policy asks Authorization::can, objectInScope, isUnrestricted and SiteScope::isUnscoped with the owner',
    false !== strpos($matcher, "Authorization::can(\$perm, \$owner)")
    && false !== strpos($matcher, "Authorization::objectInScope(\$class, \$id, \$owner)")
    && false !== strpos($matcher, "self::_realObjectInScope('host', \$host, \$owner)")
    && false !== strpos($matcher, 'Authorization::isUnrestricted($owner)')
    && false !== strpos($matcher, 'SiteScope::isUnscoped($owner)')
    && false !== strpos($matcher, "'webhook.view'")
);

// ----------------------------------------------------- the transport options

$opts = Transport::options('https://hook.example:8443/a?b=1', 'BODY', ['X-A: 1'], '93.184.216.34');
$t->check('the connection is pinned to the checked address', ['hook.example:8443:93.184.216.34'] === $opts[CURLOPT_RESOLVE]);
$t->check(
    'an IPv6 address is bracketed in the pin',
    ['hook.example:80:[2001:db8::1]'] === Transport::options('http://hook.example/', '', [], '2001:db8::1')[CURLOPT_RESOLVE]
);
// S2: CONNECT_TO pins by address for whatever name curl parses from the URL.
$t->check('CONNECT_TO pins any host and the URL port to the checked address', ['::93.184.216.34:8443'] === $opts[CURLOPT_CONNECT_TO]);
$t->check(
    'an IPv6 address is bracketed in CONNECT_TO',
    ['::[2001:db8::1]:80'] === Transport::options('http://hook.example/', '', [], '2001:db8::1')[CURLOPT_CONNECT_TO]
);
$t->check('redirects are not followed', false === $opts[CURLOPT_FOLLOWLOCATION] && 0 === $opts[CURLOPT_MAXREDIRS]);
$t->check('only http and https', (CURLPROTO_HTTP | CURLPROTO_HTTPS) === $opts[CURLOPT_PROTOCOLS]);
$t->check('the certificate and host name are verified', true === $opts[CURLOPT_SSL_VERIFYPEER] && 2 === $opts[CURLOPT_SSL_VERIFYHOST]);
$t->check('the timeout is 10 seconds', 10 === $opts[CURLOPT_TIMEOUT] && 10 === $sendConst['TIMEOUT']);
$t->check('the connect timeout is not above 10 seconds', $opts[CURLOPT_CONNECTTIMEOUT] > 0 && $opts[CURLOPT_CONNECTTIMEOUT] <= 10);
$t->check('no proxy', '' === $opts[CURLOPT_PROXY] && '*' === $opts[CURLOPT_NOPROXY]);
$t->check('the body is sent as given', 'BODY' === $opts[CURLOPT_POSTFIELDS] && true === $opts[CURLOPT_POST]);
$t->check('the answer is capped at 1 KiB', 1024 === $sendConst['BODY_CAP']);

// ------------------------------------------------- the send, on a real socket

// The listener is a child PHP process on 127.0.0.1, port 0. It writes each
// request it reads to a file and answers by path. It stops itself after 60
// seconds, and the test kills it at the end.
$work = sys_get_temp_dir() . '/fog-wh-listener-' . getmypid();
mkdir($work, 0700, true);
$serverFile = $work . '/server.php';
$logFile = $work . '/requests.log';
file_put_contents(
    $serverFile,
    <<<'PHP'
<?php
$srv = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
fwrite(STDOUT, stream_socket_get_name($srv, false) . "\n");
fflush(STDOUT);
$log = $argv[1];
$until = time() + 60;
while (time() < $until) {
    $r = [$srv];
    $w = $e = null;
    if (!stream_select($r, $w, $e, 1)) {
        continue;
    }
    $c = stream_socket_accept($srv, 1);
    if (!$c) {
        continue;
    }
    $head = '';
    while (false === strpos($head, "\r\n\r\n")) {
        $chunk = fread($c, 8192);
        if ('' === $chunk || false === $chunk) {
            break;
        }
        $head .= $chunk;
    }
    list($h, $b) = array_pad(explode("\r\n\r\n", $head, 2), 2, '');
    $len = 0;
    if (preg_match('/^content-length:\s*(\d+)/mi', $h, $m)) {
        $len = (int)$m[1];
    }
    while (strlen($b) < $len) {
        $chunk = fread($c, 8192);
        if ('' === $chunk || false === $chunk) {
            break;
        }
        $b .= $chunk;
    }
    $path = preg_match('#^POST (\S+)#', $h, $m) ? $m[1] : '?';
    file_put_contents($log, json_encode(['path' => $path, 'head' => $h, 'body' => $b]) . "\n", FILE_APPEND);
    if ('/redir' === $path) {
        $out = "HTTP/1.1 302 Found\r\nLocation: /after\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    } elseif ('/fail' === $path) {
        $text = str_repeat('E', 5000);
        $out = "HTTP/1.1 500 Internal Server Error\r\nContent-Length: " . strlen($text) . "\r\nConnection: close\r\n\r\n" . $text;
    } elseif ('/bigok' === $path) {
        $text = str_repeat('K', 5000);
        $out = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($text) . "\r\nConnection: close\r\n\r\n" . $text;
    } else {
        $out = "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n";
    }
    fwrite($c, $out);
    fclose($c);
}
PHP
);
$proc = proc_open(
    [PHP_BINARY, $serverFile, $logFile],
    [1 => ['pipe', 'w'], 2 => ['file', $work . '/server.err', 'w']],
    $pipes
);
$name = is_resource($proc) ? trim((string)fgets($pipes[1])) : '';
register_shutdown_function(static function () use ($proc, $work) {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    foreach ((array)glob($work . '/*') as $f) {
        @unlink($f);
    }
    @rmdir($work);
});
$t->check('the test listener started on 127.0.0.1', 1 === preg_match('/^127\.0\.0\.1:\d+$/', $name));
$requests = static function () use ($logFile) {
    $rows = [];
    foreach ((array)file($logFile, FILE_IGNORE_NEW_LINES) as $line) {
        $rows[] = json_decode($line, true);
    }
    return array_filter($rows);
};
if (1 === preg_match('/^127\.0\.0\.1:(\d+)$/', $name, $m)) {
    $port = (int)$m[1];
    // The URL names a host that does not resolve here. Only the pin can
    // reach the listener, which is the pin working.
    $base = 'http://hook.invalid:' . $port;
    $ts = 1700000000;
    $sig = Signer::header(['whsec_vector_secret'], $ts, $eventID, $body);
    $headers = [
        'Content-Type: application/json',
        'X-FOG-Event: task.failed',
        'X-FOG-Delivery: ' . $eventID,
        'X-FOG-Timestamp: ' . $ts,
        'X-FOG-Signature: ' . $sig
    ];
    $r = Transport::send($base . '/ok', $body, $headers, '127.0.0.1');
    $t->check('a 204 answer is status 204 with no error', 204 === $r['status'] && '' === $r['error']);
    $seen = array_values($requests());
    $t->check('the listener got one request on the pinned address', 1 === count($seen));
    $head = $seen ? $seen[0]['head'] : '';
    $t->check('the body arrives as sent', $seen && $body === $seen[0]['body']);
    $t->check('Content-Type is application/json', 1 === preg_match('/^content-type: application\/json\r?$/mi', $head));
    $t->check('X-FOG-Event arrives', 1 === preg_match('/^x-fog-event: task\.failed\r?$/mi', $head));
    $t->check('X-FOG-Delivery is the event id', 1 === preg_match('/^x-fog-delivery: ' . preg_quote($eventID, '/') . '\r?$/mi', $head));
    $t->check('X-FOG-Timestamp arrives', 1 === preg_match('/^x-fog-timestamp: 1700000000\r?$/mi', $head));
    $t->check('X-FOG-Signature is the vector', 1 === preg_match('/^x-fog-signature: ' . preg_quote($vector, '/') . '\r?$/mi', $head));
    $t->check('the Host header names the URL host, not the address', 1 === preg_match('/^host: hook\.invalid:' . $port . '\r?$/mi', $head));
    $t->check('no Expect header is sent', 0 === preg_match('/^expect:/mi', $head));

    $before = count($requests());
    $r = Transport::send($base . '/redir', $body, $headers, '127.0.0.1');
    $t->check('a 302 answer is status 302', 302 === $r['status']);
    $t->check('and the redirect is not followed: one more request, not two', $before + 1 === count($requests()));
    $paths = array_column(array_values($requests()), 'path');
    $t->check('and nothing asked for /after', !in_array('/after', $paths, true));

    // S2: the URL host is percent-encoded, so the RESOLVE key ("%68ook...")
    // does not match the name curl decodes ("hook.invalid"). Only CONNECT_TO
    // can carry the request to the pinned address.
    $before = count($requests());
    $r = Transport::send('http://%68ook.invalid:' . $port . '/enc', $body, $headers, '127.0.0.1');
    $t->check('a URL host that differs from the pin still reaches the pinned address (CONNECT_TO)', 204 === $r['status'] && '' === $r['error'] && $before + 1 === count($requests()));

    $r = Transport::send($base . '/fail', $body, $headers, '127.0.0.1');
    $t->check('a 500 answer is status 500 with no transport error', 500 === $r['status'] && '' === $r['error']);
    $t->check('and only the first 1 KiB of its body is kept', 1024 === strlen($r['body']) && str_repeat('E', 1024) === $r['body']);

    $r = Transport::send($base . '/bigok', $body, $headers, '127.0.0.1');
    $t->check('a long 200 answer is still status 200, cut at 1 KiB, with no error', 200 === $r['status'] && '' === $r['error'] && 1024 === strlen($r['body']));
}
// A port nothing listens on: status 0 and a short error, no header text.
$free = stream_socket_server('tcp://127.0.0.1:0');
$deadPort = (int)substr((string)strrchr((string)stream_socket_get_name($free, false), ':'), 1);
fclose($free);
$r = Transport::send('http://hook.invalid:' . $deadPort . '/', $body, ['X-FOG-Signature: ' . $vector], '127.0.0.1');
$t->check('a refused connection is status 0 with an error name', 0 === $r['status'] && 0 === strpos($r['error'], 'curl error '));
$t->check('and the error holds no signature', false === strpos($r['error'], 'v1='));

$t->finish();
