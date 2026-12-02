<?php
/**
 * The DNS Names page reads two things: the installer's copies in
 * .fognetwork, and the names the served certificate carries.
 *
 * Each is one wrong split or one wrong comparison away from telling an
 * administrator the wrong thing: an IPv6 address listed under IPv4, a name
 * called "not in the certificate" when it is, or the reverse. The certificate
 * is a real self-signed one made here with openssl_*, with IPv4 and IPv6 IP
 * SANs, so the comparison runs over the text OpenSSL itself prints.
 *
 * Usage: php tests/network-dns-names.test.php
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

use FOG\Net\NetworkServices;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkNames.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkServices.php';

$t = new FogChecks();
$work = sys_get_temp_dir() . '/fog-dns-names-' . getmypid();
mkdir($work, 0700);

/**
 * A NetworkServices over a .fognetwork body.
 *
 * @param string $body the file content
 * @param string $work the scratch directory
 *
 * @return NetworkServices
 */
function dnsFixture($body, $work)
{
    static $n = 0;
    $file = $work . '/net' . (++$n);
    file_put_contents($file, $body);
    return new NetworkServices('/nonexistent', '/nonexistent', $file);
}

// ---- The .fognetwork reader -------------------------------------------
$names = dnsFixture(
    "## header\n"
    . "NET_hostname='fog.example.org'\n"
    . "PKI_san_dns_names='fog.example.org alias.example.org docs.example.org'\n"
    . "PKI_san_ip_addresses='192.0.2.10 2001:db8::10 192.0.2.11 fd00::1'\n"
    . "PKI_web_vhost_cert='/etc/fog/pki/web/leaf/.webLeaf.pem'\n",
    $work
)->serverNames();
$t->check('the copy is present', true === $names['present']);
$t->check('the server name is read', 'fog.example.org' === $names['hostname']);
$t->check(
    'the aliases drop the server name',
    ['alias.example.org', 'docs.example.org'] === $names['aliases']
);
$t->check(
    'IPv4 and IPv6 are split, in order',
    ['192.0.2.10', '192.0.2.11'] === $names['ipv4']
    && ['2001:db8::10', 'fd00::1'] === $names['ipv6']
);
$t->check(
    'a certificate path line is not read: the page reads the served certificate',
    !array_key_exists('certPath', $names)
);

$none = dnsFixture("NET_interface='eth0'\nDHCP_enabled='no'\n", $work)->serverNames();
$t->check(
    'a file with no copies is not present',
    false === $none['present'] && '' === $none['hostname']
    && [] === $none['aliases'] && [] === $none['ipv4'] && [] === $none['ipv6']
);
$missing = (new NetworkServices('/nonexistent', '/nonexistent', $work . '/absent'))
    ->serverNames();
$t->check('a missing file is not present', false === $missing['present']);

// The installer's free-text prompt can leave a double or trailing space; bash
// word splitting reads that list, so the page must too.
$spacey = dnsFixture(
    "PKI_san_dns_names='alias.example.org  docs.example.org '\n"
    . "PKI_san_ip_addresses='192.0.2.10 \t2001:db8::10'\n",
    $work
)->serverNames();
$t->check(
    'a double, tab or trailing space does not drop the list',
    ['alias.example.org', 'docs.example.org'] === $spacey['aliases']
    && ['192.0.2.10'] === $spacey['ipv4'] && ['2001:db8::10'] === $spacey['ipv6']
);

// The names the page added are read by the installer's rule, which refuses the
// WHOLE list on one entry that is uppercase, a wildcard, doubled or repeated
// (_extraServerNamesValid). A page that listed them would show a name the
// installer drops, and "Applied" would rest on nothing.
$extra = function ($value) use ($work) {
    return dnsFixture("NET_hostname='fog.example.org'\nNET_extra_server_names='$value'\n", $work)->serverNames()['extra'];
};
$t->check('the added names are read', ['a.example.org', 'b.example.org'] === $extra('a.example.org b.example.org'));
$t->check('an uppercase entry drops the whole list', [] === $extra('a.example.org B.example.org'));
$t->check('a wildcard entry drops the whole list', [] === $extra('a.example.org *.example.org'));
$t->check('a doubled space drops the whole list', [] === $extra('a.example.org  b.example.org'));
$t->check('a trailing space drops the whole list', [] === $extra('a.example.org '));
$t->check('a tab drops the whole list', [] === $extra("a.example.org\tb.example.org"));
$t->check('a repeated name drops the whole list', [] === $extra('a.example.org a.example.org'));
$t->check('an address entry drops the whole list', [] === $extra('a.example.org 192.0.2.5'));

$ipv4only = dnsFixture("PKI_san_ip_addresses='192.0.2.10'\n", $work)->serverNames();
$t->check(
    'an IPv4-only list has no IPv6 entry',
    ['192.0.2.10'] === $ipv4only['ipv4'] && [] === $ipv4only['ipv6']
    && true === $ipv4only['present']
);

$bad = dnsFixture(
    "NET_hostname='fog.example.org'\n"
    . "PKI_san_dns_names='bad name;rm -rf'\n"
    . "this line is not a setting\n"
    . "PKI_san_ip_addresses='192.0.2.10 not-an-ip'\n"
    . "PKI_san_ip_addresses=unquoted\n",
    $work
)->serverNames();
$t->check(
    'a malformed line or a bad value is skipped, the good line stays',
    'fog.example.org' === $bad['hostname'] && [] === $bad['aliases']
    && [] === $bad['ipv4']
);

// ---- The certificate comparison ---------------------------------------
$cnf = $work . '/openssl.cnf';
file_put_contents(
    $cnf,
    "[req]\ndistinguished_name=dn\nprompt=no\nreq_extensions=v3\ndefault_md=sha256\n"
    . "x509_extensions=v3\n[dn]\nCN=fog.example.org\n"
    . "[v3]\nsubjectAltName=DNS:fog.example.org,DNS:*.wild.example.org,"
    . "IP:192.0.2.10,IP:2001:db8:0:0:0:0:0:10\n"
);
$opts = ['config' => $cnf, 'x509_extensions' => 'v3', 'req_extensions' => 'v3'];
$key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => $cnf]);
$csr = openssl_csr_new(['commonName' => 'fog.example.org'], $key, $opts);
$x509 = openssl_csr_sign($csr, null, $key, 1, $opts);
openssl_x509_export($x509, $pem);
$certFile = $work . '/cert.pem';
file_put_contents($certFile, $pem);
openssl_pkey_export($key, $keyPem);
file_put_contents($work . '/key.pem', $keyPem);

$cert = NetworkServices::certificateNames($pem);
$t->check('the certificate parses', is_array($cert));
$t->check('the CN is read', 'fog.example.org' === ($cert['cn'] ?? null));
$t->check(
    'the DNS SANs are read',
    ['fog.example.org', '*.wild.example.org'] === ($cert['dns'] ?? null)
);
$t->check(
    'the IP SANs are split by family, IPv6 in compressed form',
    ['192.0.2.10'] === ($cert['ipv4'] ?? null)
    && ['2001:db8::10'] === ($cert['ipv6'] ?? null)
);

$t->check(
    'a name the certificate carries is covered, in any case',
    NetworkServices::certificateCoversName($cert, 'fog.example.org')
    && NetworkServices::certificateCoversName($cert, 'FOG.Example.ORG')
);
$t->check(
    'a name it does not carry is not covered',
    !NetworkServices::certificateCoversName($cert, 'alias.example.org')
);
$t->check(
    'a wildcard covers one label and not the bare domain or two labels',
    NetworkServices::certificateCoversName($cert, 'a.wild.example.org')
    && !NetworkServices::certificateCoversName($cert, 'wild.example.org')
    && !NetworkServices::certificateCoversName($cert, 'a.b.wild.example.org')
);
$t->check(
    'an IPv4 IP SAN is covered',
    NetworkServices::certificateCoversIp($cert, '192.0.2.10')
    && !NetworkServices::certificateCoversIp($cert, '192.0.2.11')
);
$t->check(
    'an IPv6 address is covered in any written form',
    NetworkServices::certificateCoversIp($cert, '2001:db8::10')
    && NetworkServices::certificateCoversIp($cert, '2001:0DB8:0:0:0:0:0:10')
    && !NetworkServices::certificateCoversIp($cert, '2001:db8::11')
);
$t->check(
    'an address named only as a DNS name is not an IP SAN',
    !NetworkServices::certificateCoversIp(
        ['cn' => '192.0.2.99', 'dns' => ['192.0.2.99'], 'ipv4' => [], 'ipv6' => []],
        '192.0.2.99'
    )
);
$t->check(
    'with no DNS SAN the CN covers a name',
    NetworkServices::certificateCoversName(
        ['cn' => 'old.example.org', 'dns' => [], 'ipv4' => [], 'ipv6' => []],
        'old.example.org'
    )
);
$t->check(
    'with a DNS SAN the CN alone does not cover a name',
    !NetworkServices::certificateCoversName(
        ['cn' => 'cn-only.example.org', 'dns' => ['san.example.org'], 'ipv4' => [], 'ipv6' => []],
        'cn-only.example.org'
    )
);

// ---- One value, name or address, as the page's badge decides it ---------
$t->check(
    'a server name that is an address is matched against the IP SANs',
    NetworkServices::certificateCovers($cert, '192.0.2.10')
    && NetworkServices::certificateCovers($cert, '2001:db8:0::10')
    && !NetworkServices::certificateCovers($cert, '192.0.2.99')
);
$t->check(
    'a name is matched against the DNS names',
    NetworkServices::certificateCovers($cert, 'fog.example.org')
    && !NetworkServices::certificateCovers($cert, 'alias.example.org')
);

$t->check(
    'text that is not a certificate is null',
    null === NetworkServices::certificateNames("not a certificate\n")
    && null === NetworkServices::certificateNames('')
);

// ---- The served certificate, read over TLS as a client reads it ---------
// A real TLS server (openssl s_server) serves the test certificate; the page's
// reader must get the same names back from the connection.
$port = 0;
$server = null;
for ($try = 0; $try < 5 && null === $server; $try++) {
    $port = random_int(40000, 59999);
    $proc = proc_open(
        ['openssl', 's_server', '-quiet', '-accept', (string)$port,
            '-cert', $certFile, '-key', $work . '/key.pem'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes
    );
    for ($i = 0; $i < 50 && is_resource($proc); $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if ($probe) {
            fclose($probe);
            $server = $proc;
            break;
        }
        usleep(100000);
    }
    if (null === $server && is_resource($proc)) {
        proc_terminate($proc);
    }
}
$t->check('a test TLS server started', null !== $server);
$served = null === $server ? null : NetworkServices::servedCertificate('fog.example.org', '127.0.0.1', $port);
$servedNames = null === $served ? null : NetworkServices::certificateNames($served);
$t->check(
    'the served certificate is read over TLS, with its names and both IP families',
    is_array($servedNames)
    && ['fog.example.org', '*.wild.example.org'] === $servedNames['dns']
    && ['192.0.2.10'] === $servedNames['ipv4'] && ['2001:db8::10'] === $servedNames['ipv6']
);
if (null !== $server) {
    proc_terminate($server);
    proc_close($server);
}
$t->check(
    'nothing serving TLS there gives null',
    null === NetworkServices::servedCertificate('fog.example.org', '127.0.0.1', $port)
);

foreach (glob($work . '/*') as $f) {
    unlink($f);
}
rmdir($work);
$t->finish();
