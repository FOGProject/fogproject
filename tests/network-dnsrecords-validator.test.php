<?php
/**
 * NetworkDnsRecords: the validator and the file text of /opt/fog/.fogdnsrecords.
 *
 * #2267, DNS Records. The same function runs on the page and in the root
 * daemon, so what it accepts is what reaches a root-owned file. Every rule and
 * every code is pinned here:
 *
 *   A  where records are available: DHCP on, the dnsmasq engine, --dnsmasq-dns
 *   B  the name rule, and the characters that must never get through
 *   C  host records: the addresses, the server's own names, a cname's name
 *   D  cname records: the target must be a host record or the server's name
 *   E  forwarders: the server address, the local domain, a loop
 *   F  duplicates, and the rows the daemon does not write
 *   G  render(): the exact bytes, the sort, the second wall
 *
 * Usage: php tests/network-dnsrecords-validator.test.php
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

use FOG\Net\NetworkDnsRecords as N;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkDnsRecords.php';

$t = new FogChecks();

$config = function (array $over = []) {
    return $over + [
        'NET_interface' => 'eth0',
        'NET_fog_server_ip' => '192.0.2.10',
        'NET_subnet_mask' => '255.255.255.0',
        'NET_hostname' => 'fogserver',
        'DHCP_enabled' => 'yes',
        'DHCP_engine' => 'dnsmasq',
        'DHCP_dnsmasq_dns' => 'yes',
        'DHCP_dnsmasq_domain' => 'lab.test',
    ];
};
$ifaces = [['name' => 'eth0', 'ipv4' => ['192.0.2.10/24', '192.0.2.11/24'], 'ipv6' => ['fd00::10/64']]];
$v = function (array $row, ?array $cfg = null, array $others = []) use ($config, $ifaces) {
    return N::validate($row, $cfg ?? $config(), $others, $ifaces);
};
$host = function (array $over = []) {
    return $over + ['type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => ''];
};
$cname = function (array $over = []) {
    return $over + ['type' => 'cname', 'name' => 'files.lab.test', 'value' => 'pc1.lab.test', 'value6' => ''];
};
$fwd = function (array $over = []) {
    return $over + ['type' => 'forward', 'name' => 'corp.example', 'value' => '198.51.100.53', 'value6' => ''];
};
$code = function (array $result, $field) {
    return $result['errors'][$field] ?? null;
};
$hostRow = ['type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => ''];

// ---- A: where records are available ----------------------------------------
$t->check('available: DHCP on, dnsmasq, --dnsmasq-dns', [] === N::unavailable($config()));
$t->check('DHCP not managed is dhcp_not_managed on DHCP_enabled', ['DHCP_enabled' => 'dhcp_not_managed'] === N::unavailable($config(['DHCP_enabled' => ''])));
$t->check('another engine is dns_engine on DHCP_engine', ['DHCP_engine' => 'dns_engine'] === N::unavailable($config(['DHCP_engine' => 'kea'])));
$t->check('--dnsmasq-dns off is dns_off on DHCP_dnsmasq_dns', ['DHCP_dnsmasq_dns' => 'dns_off'] === N::unavailable($config(['DHCP_dnsmasq_dns' => ''])));
$t->check('the word "no" is not "yes": DNS is off', ['DHCP_dnsmasq_dns' => 'dns_off'] === N::unavailable($config(['DHCP_dnsmasq_dns' => 'no'])));
$r = $v($host(), $config(['DHCP_dnsmasq_dns' => '']));
$t->check('validate refuses everything while DNS is off, and returns no values', [] === $r['values'] && ['DHCP_dnsmasq_dns' => 'dns_off'] === $r['errors']);
$t->check('an empty config is unavailable', ['DHCP_enabled' => 'dhcp_not_managed'] === N::unavailable([]));

// ---- B: the name rule ---------------------------------------------------------
$names = [
    'a' => true, 'pc1' => true, 'pc-1' => true, 'a.b' => true, '1pc' => true, 'pc1.lab.test' => true,
    str_repeat('a', 63) => true, str_repeat('a', 63) . '.b' => true,
    'PC1.Lab.Test' => true,   // upper case is made lower case
];
foreach ($names as $name => $ok) {
    $r = $v($host(['name' => (string)$name]));
    $t->check("name '" . substr((string)$name, 0, 30) . "' is accepted", [] === $r['errors'] && strtolower((string)$name) === $r['values']['name']);
}
$bad = [
    'empty' => '', 'trailing dot' => 'pc1.', 'leading dot' => '.pc1', 'double dot' => 'a..b',
    'leading hyphen' => '-pc', 'trailing hyphen' => 'pc-', 'label hyphen edge' => 'a.-b',
    'underscore' => 'pc_1', 'space' => 'pc 1', 'edge space' => ' pc1', 'edge space after' => 'pc1 ',
    'comma' => 'a,b', 'slash' => 'a/b', 'equals' => 'a=b', 'colon' => 'a:b', 'star' => '*.lab.test',
    'newline' => "pc1\nhost-record=evil,10.0.0.1", 'newline only after' => "pc1\n", 'carriage return' => "pc1\r",
    'tab' => "pc\t1", 'null byte' => "pc\0", 'hash' => 'a#b', 'semicolon' => 'a;b', 'dollar' => 'a$b',
    'backtick' => 'a`b', 'quote' => "a'b", 'double quote' => 'a"b', 'backslash' => 'a\\b', 'unicode' => "p\xc3\xa9",
    'a 64 character label' => str_repeat('a', 64), 'a 254 character name' => str_repeat('a.', 127),
    'an address' => '192.0.2.1', 'a number' => '1234', 'a last label of digits' => 'pc.123',
];
foreach ($bad as $label => $name) {
    $r = $v($host(['name' => $name]));
    $t->check("name refused: $label", [] === $r['values'] && isset($r['errors']['name']));
}
$long = rtrim(str_repeat('abcdefghi.', 25), '.') . '.abc';   // 25 * 10 - 1 + 4 = 253
$t->check('exactly 253 characters is accepted', 253 === strlen($long) && [] === $v($host(['name' => $long]))['errors']);
$t->check('254 characters is refused', isset($v($host(['name' => 'a' . $long]))['errors']['name']));
$t->check('a field over 400 bytes is too_long, not a regex run', 'too_long' === $code($v($host(['name' => str_repeat('a', 401)])), 'name'));
$t->check('a field that is not a string is invalid', 'invalid' === $code($v($host(['name' => ['a']])), 'name'));
$t->check('a missing name is missing', 'missing' === $code($v(['type' => 'host', 'value' => '192.0.2.5']), 'name'));
$t->check('an empty name is missing', 'missing' === $code($v($host(['name' => ''])), 'name'));
$t->check('a missing type is missing, and nothing else is checked', ['type' => 'missing'] === $v(['name' => 'a', 'value' => '192.0.2.5'])['errors']);
$t->check('an unknown type is invalid', ['type' => 'invalid'] === $v($host(['type' => 'mx']))['errors']);
$t->check('a type of another case is invalid', ['type' => 'invalid'] === $v($host(['type' => 'Host']))['errors']);

// ---- C: host records ----------------------------------------------------------------
$r = $v($host());
$t->check('host: an IPv4 only', [] === $r['errors'] && ['type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => ''] === $r['values']);
$r = $v($host(['value' => '', 'value6' => 'FD00:0:0::0050']));
$t->check('host: an IPv6 only, in canonical form', [] === $r['errors'] && 'fd00::50' === $r['values']['value6'] && '' === $r['values']['value']);
$r = $v($host(['value6' => 'fd00::50']));
$t->check('host: both addresses', [] === $r['errors'] && '192.0.2.50' === $r['values']['value'] && 'fd00::50' === $r['values']['value6']);
$t->check('host: no address is address_needed', 'address_needed' === $code($v($host(['value' => '', 'value6' => ''])), 'value'));
foreach (['999.1.1.1', '192.0.2', '192.0.2.050', '192.0.2.1,192.0.2.2', '192.0.2.1 ', ' 192.0.2.1', "192.0.2.1\n", 'abc', '::1', '1.2.3.4/24'] as $bad4) {
    $t->check('host: IPv4 refused: ' . json_encode($bad4), 'invalid' === $code($v($host(['value' => $bad4])), 'value'));
}
foreach (['gggg::1', '::ffff:1.2.3.4', 'fd00::1%eth0', '[fd00::1]', 'fd00::1,fd00::2', "fd00::1\n", '192.0.2.1', 'fd00::1/64'] as $bad6) {
    $t->check('host: IPv6 refused: ' . json_encode($bad6), 'invalid' === $code($v($host(['value' => '', 'value6' => $bad6])), 'value6'));
}
$t->check('host: a bad IPv4 does not hide the IPv6 error', ['value' => 'invalid', 'value6' => 'invalid'] === $v($host(['value' => 'x', 'value6' => 'y']))['errors']);
$t->check('host: the server name is refused (server_name)', 'server_name' === $code($v($host(['name' => 'fogserver'])), 'name'));
$t->check('host: the server name under the domain is refused', 'server_name' === $code($v($host(['name' => 'fogserver.lab.test'])), 'name'));
$t->check('host: the bare domain is refused (the server holds it)', 'server_name' === $code($v($host(['name' => 'lab.test'])), 'name'));
$t->check('host: the server name in upper case is refused too', 'server_name' === $code($v($host(['name' => 'FogServer'])), 'name'));
$t->check(
    'host: a server name that has a dot is not repeated under the domain',
    [] === $v($host(['name' => 'fog.other.example.lab.test']), $config(['NET_hostname' => 'fog.other.example']))['errors']
    && 'server_name' === $code($v($host(['name' => 'fog.other.example']), $config(['NET_hostname' => 'fog.other.example'])), 'name')
);
$t->check('host: with no domain set only the server name is its own', [] === $v($host(['name' => 'lab.test']), $config(['DHCP_dnsmasq_domain' => '']))['errors']);
$t->check('host: a name that is a cname alias is refused (host_is_alias)', 'host_is_alias' === $code($v($host(['name' => 'files.lab.test']), null, [$cname()]), 'name'));
$t->check('host: a DISABLED cname alias does not block the name', [] === $v($host(['name' => 'files.lab.test']), null, [['enabled' => false] + $cname()])['errors']);

// ---- D: cname records -------------------------------------------------------------
$r = $v($cname(), null, [$hostRow]);
$t->check('cname: the target is a host record of the page', [] === $r['errors'] && ['type' => 'cname', 'name' => 'files.lab.test', 'value' => 'pc1.lab.test', 'value6' => ''] === $r['values']);
$t->check('cname: the target is the server name', [] === $v($cname(['value' => 'fogserver']))['errors']);
$t->check('cname: the target is the server name under the domain', [] === $v($cname(['value' => 'fogserver.lab.test']))['errors']);
$t->check('cname: a target that no host record holds is target_unknown', 'target_unknown' === $code($v($cname()), 'value'));
$t->check('cname: a DISABLED host record is not a target', 'target_unknown' === $code($v($cname(), null, [['enabled' => false] + $hostRow]), 'value'));
$t->check('cname: another cname is not a target', 'target_unknown' === $code($v($cname(['name' => 'b.lab.test', 'value' => 'files.lab.test']), null, [$hostRow, $cname()]), 'value'));
$t->check('cname: a forwarded domain is not a target', 'target_unknown' === $code($v($cname(['value' => 'corp.example']), null, [$fwd()]), 'value'));
$t->check('cname: an alias equal to its target is alias_is_target', 'alias_is_target' === $code($v($cname(['name' => 'pc1.lab.test']), null, [$hostRow]), 'value'));
$t->check('cname: an alias that is a host name is alias_is_host', 'alias_is_host' === $code($v($cname(['name' => 'pc1.lab.test', 'value' => 'fogserver']), null, [$hostRow]), 'name'));
$t->check('cname: a DISABLED host with the alias name does not block it', [] === $v($cname(['name' => 'pc1.lab.test', 'value' => 'fogserver']), null, [['enabled' => false] + $hostRow])['errors']);
$t->check('cname: an alias that is the server name is refused', 'server_name' === $code($v($cname(['name' => 'fogserver'])), 'name'));
$t->check('cname: the target is lowercased', 'pc1.lab.test' === ($v($cname(['value' => 'PC1.LAB.TEST']), null, [$hostRow])['values']['value'] ?? ''));
$t->check('cname: a target with a comma is invalid (a second name for dnsmasq)', 'invalid' === $code($v($cname(['value' => 'pc1.lab.test,evil.lab.test']), null, [$hostRow]), 'value'));
$t->check('cname: a target with a newline is invalid', 'invalid' === $code($v($cname(['value' => "pc1.lab.test\ncname=x,y"]), null, [$hostRow]), 'value'));
$t->check('cname: a target that is an address is invalid', 'invalid' === $code($v($cname(['value' => '192.0.2.50']), null, [$hostRow]), 'value'));
$t->check('cname: no target is missing', 'missing' === $code($v($cname(['value' => ''])), 'value'));
$t->check('cname: an IPv6 value is invalid', 'invalid' === $code($v($cname(['value6' => 'fd00::1']), null, [$hostRow]), 'value6'));

// ---- E: forwarders ------------------------------------------------------------------
$r = $v($fwd());
$t->check('forward: a domain and an IPv4 server', [] === $r['errors'] && ['type' => 'forward', 'name' => 'corp.example', 'value' => '198.51.100.53', 'value6' => ''] === $r['values']);
$r = $v($fwd(['value' => '2001:DB8::53']));
$t->check('forward: an IPv6 server, in canonical form', [] === $r['errors'] && '2001:db8::53' === $r['values']['value']);
$t->check('forward: a single-label domain is accepted', [] === $v($fwd(['name' => 'corp']))['errors']);
foreach (['198.51.100.53,198.51.100.54', '198.51.100.53 ', 'corp.example', "198.51.100.53\nserver=/x/y", '198.51.100.256', 'fd00::1/64', ''] as $badServer) {
    $t->check('forward: server refused: ' . json_encode($badServer), isset($v($fwd(['value' => $badServer]))['errors']['value']));
}
$t->check('forward: the domain under the local domain is local_domain', 'local_domain' === $code($v($fwd(['name' => 'sub.lab.test'])), 'name'));
$t->check('forward: the local domain itself is local_domain', 'local_domain' === $code($v($fwd(['name' => 'lab.test'])), 'name'));
$t->check('forward: a domain that only ends in the same letters is not under it', [] === $v($fwd(['name' => 'xlab.test']))['errors'] && [] === $v($fwd(['name' => 'notlab.test']))['errors']);
$t->check('forward: with no local domain, lab.test is a plain domain', [] === $v($fwd(['name' => 'lab.test']), $config(['DHCP_dnsmasq_domain' => '']))['errors']);
$t->check('forward: the FOG server address is own_address', 'own_address' === $code($v($fwd(['value' => '192.0.2.10'])), 'value'));
$t->check('forward: another address of the server interface is own_address', 'own_address' === $code($v($fwd(['value' => '192.0.2.11'])), 'value'));
$t->check('forward: an IPv6 address of the server, in another spelling, is own_address', 'own_address' === $code($v($fwd(['value' => 'FD00:0:0:0:0:0:0:10'])), 'value'));
$t->check('forward: the server name may be forwarded (a domain of its own is not special)', [] === $v($fwd(['name' => 'fogserver']))['errors']);
$t->check('forward: an IPv6 value field is invalid', 'invalid' === $code($v($fwd(['value6' => 'fd00::1'])), 'value6'));

// ---- F: duplicates ------------------------------------------------------------------------
$t->check('a second host with the same name is dup_name', 'dup_name' === $code($v($host(), null, [$hostRow]), 'name'));
$t->check('the same name in another case is a duplicate too', 'dup_name' === $code($v($host(['name' => 'PC1.LAB.TEST']), null, [$hostRow]), 'name'));
$t->check('a DISABLED row is still a duplicate: the database key holds it', 'dup_name' === $code($v($host(), null, [['enabled' => false] + $hostRow]), 'name'));
$t->check('a host and a forwarder with one name do not collide', [] === $v($fwd(['name' => 'pc1.lab2.test']), null, [['name' => 'pc1.lab2.test'] + $hostRow])['errors']);
$t->check('a second forwarder for one domain is dup_name', 'dup_name' === $code($v($fwd(), null, [$fwd(['value' => '198.51.100.54'])]), 'name'));
$t->check('another name is not a duplicate', [] === $v($host(['name' => 'pc2.lab.test']), null, [$hostRow])['errors']);

// ---- the shape of the result ---------------------------------------------------------------------
$r = $v($host(['name' => '']));
$t->check('an error result has no values and a detail array', [] === $r['values'] && [] === $r['detail']);
$r = $v($host());
$t->check('a good result has no errors', [] === $r['errors'] && 4 === count($r['values']));
$t->check('the five-argument call of the daemon works', [] === N::validate($host(), $config(), [], [], [['network' => 'x']])['errors']);

// ---- G: render() ----------------------------------------------------------------------------------------
$h = "# FOG DNS records. Written by FOGNetworkServices. Do not edit.\n";
$t->check('no rows render the header only', $h === N::render([]));
$rows = [
    ['type' => 'forward', 'name' => 'corp.example', 'value' => '198.51.100.53', 'value6' => ''],
    ['type' => 'cname', 'name' => 'files.lab.test', 'value' => 'pc2.lab.test', 'value6' => ''],
    ['type' => 'host', 'name' => 'pc2.lab.test', 'value' => '', 'value6' => 'fd00::2'],
    ['type' => 'host', 'name' => 'pc1.lab.test', 'value' => '192.0.2.50', 'value6' => 'fd00::1'],
    ['type' => 'host', 'name' => 'pc3.lab.test', 'value' => '192.0.2.51', 'value6' => ''],
];
$text = $h . "host pc1.lab.test 192.0.2.50 fd00::1\nhost pc2.lab.test - fd00::2\nhost pc3.lab.test 192.0.2.51 -\n"
    . "cname files.lab.test pc2.lab.test\nforward corp.example 198.51.100.53\n";
$t->check('render: hosts, then cnames, then forwards, each by name, with - for no address', $text === N::render($rows));
$t->check('render: the same rows in another order give the same bytes', $text === N::render(array_reverse($rows)));
$t->check('render: the output ends in a line break and has no blank line', "\n" === substr(N::render($rows), -1) && false === strpos(N::render($rows), "\n\n"));
$t->check('render: a validated row is rendered whole', $h . "host pc1.lab.test 192.0.2.50 -\n" === N::render([$v($host())['values']]));

// Markup characters cannot be stored in any field, so the page never prints
// one from a type, a name or an address (it escapes them as well).
foreach (['<b>', '"', '&', "'", '<script>alert(1)</script>'] as $markup) {
    $t->check('markup is refused in a host name: ' . $markup, [] === $v($host(['name' => 'a' . $markup . '.lab.test']))['values']);
    $t->check('markup is refused in an IPv4 address: ' . $markup, [] === $v($host(['value' => '192.0.2.5' . $markup]))['values']);
    $t->check('markup is refused in an IPv6 address: ' . $markup, [] === $v($host(['value6' => 'fd00::5' . $markup]))['values']);
    $t->check('markup is refused in a type: ' . $markup, [] === $v($host(['type' => 'host' . $markup]))['values']);
}

$second = [
    'a name with a space' => ['type' => 'host', 'name' => 'a b', 'value' => '192.0.2.5', 'value6' => ''],
    'a name with a newline' => ['type' => 'host', 'name' => "a\nhost-record=evil,10.0.0.1", 'value' => '192.0.2.5', 'value6' => ''],
    'an upper case name' => ['type' => 'host', 'name' => 'PC1', 'value' => '192.0.2.5', 'value6' => ''],
    'a name with a comma' => ['type' => 'host', 'name' => 'a,b', 'value' => '192.0.2.5', 'value6' => ''],
    'a name with a trailing dot' => ['type' => 'host', 'name' => 'pc1.', 'value' => '192.0.2.5', 'value6' => ''],
    'a host with no address' => ['type' => 'host', 'name' => 'pc1', 'value' => '', 'value6' => ''],
    'a host with a bad IPv4' => ['type' => 'host', 'name' => 'pc1', 'value' => '192.0.2.5,10.0.0.1', 'value6' => ''],
    'a host with a leading-zero IPv4' => ['type' => 'host', 'name' => 'pc1', 'value' => '192.0.2.05', 'value6' => ''],
    'a host with an upper case IPv6' => ['type' => 'host', 'name' => 'pc1', 'value' => '', 'value6' => 'FD00::1'],
    'a host with an IPv6 not in canonical form' => ['type' => 'host', 'name' => 'pc1', 'value' => '', 'value6' => 'fd00:0:0::1'],
    'a cname with a comma target' => ['type' => 'cname', 'name' => 'a', 'value' => 'b,c', 'value6' => ''],
    'a cname with a newline target' => ['type' => 'cname', 'name' => 'a', 'value' => "b\nx", 'value6' => ''],
    'a cname with an IPv6 value' => ['type' => 'cname', 'name' => 'a', 'value' => 'b', 'value6' => 'fd00::1'],
    'a forward with a name for a server' => ['type' => 'forward', 'name' => 'corp.example', 'value' => 'dns.example', 'value6' => ''],
    'a forward with two servers' => ['type' => 'forward', 'name' => 'corp.example', 'value' => '1.2.3.4,5.6.7.8', 'value6' => ''],
    'an unknown type' => ['type' => 'mx', 'name' => 'a', 'value' => 'b', 'value6' => ''],
    'a missing type' => ['name' => 'a', 'value' => 'b'],
];
foreach ($second as $label => $row) {
    $t->check("render leaves out: $label", $h === N::render([$row]));
}
$t->check('render keeps the good row next to a bad one', $h . "host pc1.lab.test 192.0.2.50 -\n" === N::render([$second['a name with a space'], $v($host())['values']]));

$t->finish();
