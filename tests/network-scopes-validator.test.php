<?php
/**
 * NetworkScopes: the validator and the file text of /opt/fog/.fogscopes.
 *
 * #2313. The same function runs on the page and in the root daemon, so what it
 * accepts is what reaches a root-owned file. Every rule and every code is
 * pinned here:
 *
 *   A  the canonical row, the required fields, the name and the description
 *   B  the numbers: VLAN, prefix, lease time; the network and its mask
 *   C  the overlap with the primary subnet and with another scope
 *   D  the range and the router
 *   E  the DNS list
 *   F  a direct scope: the interface
 *   G  a relay scope: no interface, and no local network
 *   H  the servers where no scope can be made, and the limit
 *   I  render(): the exact bytes, the order, the "-" fields, the second wall
 *   J  validateSite(), siteRow(), isSiteOnly(): a scope with no DHCP data
 *
 * Usage: php tests/network-scopes-validator.test.php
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

use FOG\Net\NetworkScopes as N;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkScopes.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkVlans.php';

$t = new FogChecks();

$config = function (array $over = []) {
    return $over + [
        'NET_interface' => 'eth0',
        'NET_fog_server_ip' => '192.0.2.10',
        'NET_subnet_mask' => '255.255.255.0',
        'DHCP_enabled' => 'yes',
        'DHCP_engine' => 'dnsmasq',
        'DHCP_proxy' => '',
    ];
};
$ifaces = [
    ['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => [], 'fog' => true],
    ['name' => 'eth0.20', 'mac' => '', 'up' => true, 'ipv4' => ['198.51.100.1/24'], 'ipv6' => [], 'fog' => false],
    ['name' => 'eth0.30', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => [], 'fog' => false],
    ['name' => 'eth1', 'mac' => '', 'up' => true, 'ipv4' => ['203.0.113.5/24'], 'ipv6' => [], 'fog' => false],
];
$relay = function (array $over = []) {
    return $over + [
        'name' => 'Branch',
        'description' => 'Branch office',
        'vlan' => '20',
        'kind' => 'relay',
        'interface' => '',
        'network' => '10.20.0.0',
        'prefix' => '24',
        'rangeStart' => '10.20.0.100',
        'rangeEnd' => '10.20.0.200',
        'router' => '10.20.0.1',
        'dns' => '10.20.0.2, 10.20.0.3',
        'leaseTime' => '3600',
    ];
};
$direct = function (array $over = []) {
    return $over + [
        'name' => 'Lab VLAN',
        'description' => '',
        'vlan' => '',
        'kind' => 'direct',
        'interface' => 'eth0.20',
        'network' => '198.51.100.0',
        'prefix' => '24',
        'rangeStart' => '198.51.100.100',
        'rangeEnd' => '198.51.100.200',
        'router' => '',
        'dns' => '',
        'leaseTime' => '',
    ];
};
$v = function (array $in, ?array $cfg = null, array $others = [], ?array $if = null) use ($config, $ifaces) {
    return N::validate($in, null === $cfg ? $config() : $cfg, $others, null === $if ? $ifaces : $if);
};
$err = function (array $r) {
    return $r['errors'];
};
$code = function (array $r, string $field) {
    return $r['errors'][$field] ?? '';
};

// ---- A: the canonical row, required fields, name, description ----------
$ok = $v($relay());
$t->check('a good relay scope passes and has no error', [] === $err($ok));
$t->check(
    'the canonical row has the thirteen keys, the numbers as int, the DNS list without spaces, the family v4',
    [
        'name' => 'Branch', 'description' => 'Branch office', 'vlan' => 20, 'kind' => 'relay',
        'interface' => '', 'network' => '10.20.0.0', 'prefix' => 24, 'rangeStart' => '10.20.0.100',
        'rangeEnd' => '10.20.0.200', 'router' => '10.20.0.1', 'dns' => '10.20.0.2,10.20.0.3',
        'leaseTime' => 3600, 'family' => 'v4',
    ] === $ok['values']
);
$okd = $v($direct());
$t->check('a good direct scope passes, with no VLAN, no router, no DNS and no lease as null or empty', [] === $err($okd) && null === $okd['values']['vlan'] && null === $okd['values']['leaseTime'] && '' === $okd['values']['router'] && '' === $okd['values']['dns']);
$t->check('an error leaves values empty', [] === $v($relay(['network' => 'x']))['values']);
$t->check('an int VLAN, prefix and lease are accepted', [] === $err($v($relay(['vlan' => 20, 'prefix' => 24, 'leaseTime' => 3600]))));
foreach (['name', 'kind', 'network', 'prefix', 'rangeStart', 'rangeEnd'] as $key) {
    $in = $relay();
    unset($in[$key]);
    $t->check("a missing $key is missing", 'missing' === $code($v($in), $key));
}
$in = $relay();
foreach (['description', 'vlan', 'interface', 'router', 'dns', 'leaseTime'] as $key) {
    unset($in[$key]);
}
$t->check('the optional fields may be left out', [] === $err($v($in)));
$t->check('a name that is an array is invalid', 'invalid' === $code($v($relay(['name' => ['x']])), 'name'));
$t->check('a text of more than 1024 bytes is too_long', 'too_long' === $code($v($relay(['description' => str_repeat('a', 1025)])), 'description'));
$t->check('a name is trimmed', 'Branch' === $v($relay(['name' => "  Branch \t"]))['values']['name']);
$t->check('an empty name is invalid', 'invalid' === $code($v($relay(['name' => '   '])), 'name'));
$t->check('a name of 64 characters passes', [] === $err($v($relay(['name' => str_repeat('a', 64)]))));
$t->check('a name of 65 characters is invalid', 'invalid' === $code($v($relay(['name' => str_repeat('a', 65)])), 'name'));
$t->check('64 multibyte characters pass: the length is in characters', [] === $err($v($relay(['name' => str_repeat("\u{00e9}", 64)]))));
$t->check('a name with a control character is invalid', 'invalid' === $code($v($relay(['name' => "a\nb"])), 'name'));
$t->check('a name with a NUL byte is invalid', 'invalid' === $code($v($relay(['name' => "a\0b"])), 'name'));
$t->check('a name with a character above U+FFFF is invalid (the column is utf8mb3)', 'invalid' === $code($v($relay(['name' => "a\u{1F600}"])), 'name'));
$t->check('a name that is not UTF-8 is invalid', 'invalid' === $code($v($relay(['name' => "a\xff"])), 'name'));
$t->check('a duplicate name is duplicate, whatever the case', 'duplicate' === $code($v($relay(['name' => 'BRANCH', 'network' => '10.30.0.0', 'rangeStart' => '10.30.0.100', 'rangeEnd' => '10.30.0.200', 'router' => '', 'dns' => '']), null, [['name' => 'branch', 'network' => '10.40.0.0', 'prefix' => 24]]), 'name'));
$t->check('a description of 255 characters passes', [] === $err($v($relay(['description' => str_repeat('d', 255)]))));
$t->check('a description of 256 characters is invalid', 'invalid' === $code($v($relay(['description' => str_repeat('d', 256)])), 'description'));
$t->check('a description with a line break is invalid', 'invalid' === $code($v($relay(['description' => "a\nb"])), 'description'));

// ---- B: kind, VLAN, prefix, lease, network ------------------------------
$t->check('a kind that is not relay or direct is invalid', 'invalid' === $code($v($relay(['kind' => 'both'])), 'kind'));
foreach (['0', '4095', '01', '-1', '1.5', 'x', ' 5'] as $bad) {
    $t->check("VLAN '$bad' is invalid", 'invalid' === $code($v($relay(['vlan' => $bad])), 'vlan'));
}
foreach (['1', '4094'] as $good) {
    $t->check("VLAN $good passes", [] === $err($v($relay(['vlan' => $good]))));
}
foreach (['7', '31', '024', '', 'x', '8.0', '-24'] as $bad) {
    $t->check("prefix '$bad' is invalid", 'invalid' === $code($v($relay(['prefix' => $bad])), 'prefix'));
}
foreach ([['8', '10.0.0.0'], ['30', '10.20.0.0']] as [$bits, $net]) {
    $in = $relay(['prefix' => $bits, 'network' => $net, 'rangeStart' => '10.0.0.1', 'rangeEnd' => '10.0.0.2', 'router' => '', 'dns' => '']);
    if ('8' === $bits) {
        $in['rangeEnd'] = '10.0.0.2';
    } else {
        $in['rangeStart'] = '10.20.0.1';
        $in['rangeEnd'] = '10.20.0.2';
    }
    $t->check("prefix $bits passes", [] === $err($v($in)));
}
foreach (['299', '2592001', '0300', '1e3', 'x', '-300'] as $bad) {
    $t->check("lease '$bad' is invalid", 'invalid' === $code($v($relay(['leaseTime' => $bad])), 'leaseTime'));
}
foreach (['300', '2592000'] as $good) {
    $t->check("lease $good passes", [] === $err($v($relay(['leaseTime' => $good]))));
}
foreach (['10.20.0', '10.20.0.0.0', '10.020.0.0', '010.20.0.0', '10.20.0.256', '10.20.0.x', ' 10.20.0.0', '10.20.0.0 ', '::1', '', '1.2.3.4/24'] as $bad) {
    $t->check("network '$bad' is invalid", 'invalid' === $code($v($relay(['network' => $bad])), 'network'));
}
$t->check('an address that is not the network of the prefix is notnetwork', 'notnetwork' === $code($v($relay(['network' => '10.20.0.5'])), 'network'));
$t->check('a /23 with the odd third octet is notnetwork', 'notnetwork' === $code($v($relay(['network' => '10.20.1.0', 'prefix' => '23'])), 'network'));

// ---- C: overlap ---------------------------------------------------------
$primaryRange = ['rangeStart' => '192.0.2.100', 'rangeEnd' => '192.0.2.200', 'router' => '', 'dns' => ''];
$t->check('the primary subnet itself is overlapsprimary', 'overlapsprimary' === $code($v($relay(['network' => '192.0.2.0'] + $primaryRange)), 'network'));
$t->check('a subnet inside the primary is overlapsprimary', 'overlapsprimary' === $code($v($relay(['network' => '192.0.2.128', 'prefix' => '25', 'rangeStart' => '192.0.2.130', 'rangeEnd' => '192.0.2.140', 'router' => '', 'dns' => ''])), 'network'));
$t->check('a subnet that contains the primary is overlapsprimary', 'overlapsprimary' === $code($v($relay(['network' => '192.0.0.0', 'prefix' => '16', 'rangeStart' => '192.0.1.1', 'rangeEnd' => '192.0.1.9', 'router' => '', 'dns' => ''])), 'network'));
$t->check('the next subnet after the primary is not an overlap', [] === $err($v($relay(['network' => '192.0.3.0', 'rangeStart' => '192.0.3.100', 'rangeEnd' => '192.0.3.200', 'router' => '', 'dns' => '']))));
$other = [['name' => 'Other', 'network' => '10.20.0.0', 'prefix' => 24]];
$t->check('the same subnet as another scope is overlaps', 'overlaps' === $code($v($relay(['name' => 'Two']), null, $other), 'network'));
$t->check('a subnet inside another scope is overlaps', 'overlaps' === $code($v($relay(['name' => 'Two', 'network' => '10.20.0.128', 'prefix' => '25', 'rangeStart' => '10.20.0.130', 'rangeEnd' => '10.20.0.140', 'router' => '', 'dns' => '']), null, $other), 'network'));
$t->check('a subnet that contains another scope is overlaps', 'overlaps' === $code($v($relay(['name' => 'Two', 'network' => '10.20.0.0', 'prefix' => '16', 'rangeStart' => '10.20.1.1', 'rangeEnd' => '10.20.1.9', 'router' => '', 'dns' => '']), null, $other), 'network'));
$t->check('a neighbor of another scope is not an overlap', [] === $err($v($relay(['name' => 'Two', 'network' => '10.20.1.0', 'rangeStart' => '10.20.1.100', 'rangeEnd' => '10.20.1.200', 'router' => '', 'dns' => '']), null, $other)));
$noAddr = $config(['NET_fog_server_ip' => '', 'NET_subnet_mask' => '']);
$t->check('a primary subnet that cannot be known is subnet_unknown', 'subnet_unknown' === $code($v($relay(), $noAddr, [], []), 'network'));
$fromIf = $config(['NET_fog_server_ip' => '', 'NET_subnet_mask' => '']);
$t->check('a primary subnet read from the FOG interface still overlaps', 'overlapsprimary' === $code($v($relay(['network' => '192.0.2.0'] + $primaryRange), $fromIf), 'network'));

// ---- D: range and router ------------------------------------------------
foreach (['rangeStart', 'rangeEnd', 'router'] as $key) {
    $t->check("$key outside the subnet is outside_subnet", 'outside_subnet' === $code($v($relay([$key => '10.21.0.5'])), $key));
    $t->check("$key that is not an address is invalid", 'invalid' === $code($v($relay([$key => '10.20.0.x'])), $key));
    $t->check("$key with a leading zero is invalid", 'invalid' === $code($v($relay([$key => '10.20.0.050'])), $key));
    $t->check("$key that is the network address is network_address", 'network_address' === $code($v($relay([$key => '10.20.0.0'])), $key));
    $t->check("$key that is the broadcast address is broadcast_address", 'broadcast_address' === $code($v($relay([$key => '10.20.0.255'])), $key));
}
$t->check('a start after the end is range_order, on the end', 'range_order' === $code($v($relay(['rangeStart' => '10.20.0.200', 'rangeEnd' => '10.20.0.100'])), 'rangeEnd'));
$t->check('a range of one address passes', [] === $err($v($relay(['rangeStart' => '10.20.0.100', 'rangeEnd' => '10.20.0.100']))));
$t->check('a router inside the range is in_range', 'in_range' === $code($v($relay(['router' => '10.20.0.150'])), 'router'));
$t->check('a router on the first address of the range is in_range', 'in_range' === $code($v($relay(['router' => '10.20.0.100'])), 'router'));
$t->check('a router on the last address of the range is in_range', 'in_range' === $code($v($relay(['router' => '10.20.0.200'])), 'router'));
$t->check('a router just outside the range passes', [] === $err($v($relay(['router' => '10.20.0.201']))));
$t->check('an empty router passes and stays empty', '' === $v($relay(['router' => '']))['values']['router']);

// ---- E: DNS --------------------------------------------------------------
$t->check('an empty DNS list passes', [] === $err($v($relay(['dns' => '']))));
$t->check('four DNS addresses pass', '1.1.1.1,8.8.8.8,9.9.9.9,8.8.4.4' === $v($relay(['dns' => '1.1.1.1,8.8.8.8,9.9.9.9,8.8.4.4']))['values']['dns']);
foreach (['1.1.1.1,8.8.8.8,9.9.9.9,8.8.4.4,4.4.4.4', '1.1.1.1,1.1.1.1', '1.1.1.1,', ',1.1.1.1', '1.1.1.1,,8.8.8.8', 'x', '1.1.1.01', '::1', '1.1.1.1;8.8.8.8', "1.1.1.1\n8.8.8.8", '1.1.1.1 8.8.8.8'] as $bad) {
    $t->check('DNS ' . json_encode($bad) . ' is invalid', 'invalid' === $code($v($relay(['dns' => $bad])), 'dns'));
}

// ---- F: a direct scope ----------------------------------------------------
$t->check('a direct scope with no interface is missing', 'missing' === $code($v($direct(['interface' => '']), null, [], $ifaces), 'interface'));
foreach (['eth 0', 'eth0;x', 'a/b', str_repeat('a', 16), "eth0\n"] as $bad) {
    $t->check('a direct interface name ' . json_encode($bad) . ' is invalid', 'invalid' === $code($v($direct(['interface' => $bad])), 'interface'));
}
$t->check('the primary interface is primaryinterface', 'primaryinterface' === $code($v($direct(['interface' => 'eth0'])), 'interface'));
$t->check('an interface that does not exist is nointerface', 'nointerface' === $code($v($direct(['interface' => 'eth0.99'])), 'interface'));
$t->check('an interface with no IPv4 address is noaddress', 'noaddress' === $code($v($direct(['interface' => 'eth0.30'])), 'interface'));
$t->check('an interface whose address is in another subnet is noaddress', 'noaddress' === $code($v($direct(['interface' => 'eth1'])), 'interface'));
$t->check('an interface name of 15 characters is not refused for its length', 'nointerface' === $code($v($direct(['interface' => str_repeat('a', 15)])), 'interface'));
$t->check('the interface address inside the range is interface_in_range', 'interface_in_range' === $code($v($direct(['rangeStart' => '198.51.100.1', 'rangeEnd' => '198.51.100.50'])), 'interface'));
// On a direct network with no other router, the FOG server's own address on
// the interface is the router the clients need.
$t->check('the interface address may be the router', [] === $err($v($direct(['router' => '198.51.100.1']))));
$t->check('a router that is not the interface address passes', [] === $err($v($direct(['router' => '198.51.100.254']))));
$withTwo = $ifaces;
$withTwo[1]['ipv4'] = ['198.51.100.1/24', '198.51.100.150/24'];
$t->check('a second address of the interface in the range is interface_in_range', 'interface_in_range' === $code($v($direct(), null, [], $withTwo), 'interface'));
$t->check('a direct scope with the interface is stored with it', 'eth0.20' === $okd['values']['interface']);
$t->check('a direct scope may not overlap another scope', 'overlaps' === $code($v($direct(['name' => 'Two']), null, [['name' => 'Lab', 'network' => '198.51.100.0', 'prefix' => 24]]), 'network'));

// ---- G: a relay scope -------------------------------------------------------
$t->check('a relay scope with an interface is invalid', 'invalid' === $code($v($relay(['interface' => 'eth0.20'])), 'interface'));
$t->check('a relay network that a local interface holds is islocal', 'islocal' === $code($v($relay(['network' => '198.51.100.0', 'rangeStart' => '198.51.100.100', 'rangeEnd' => '198.51.100.200', 'router' => '', 'dns' => '', 'name' => 'Local'])), 'network'));
$t->check('islocal holds for an interface that has no VLAN name', 'islocal' === $code($v($relay(['network' => '203.0.113.0', 'rangeStart' => '203.0.113.100', 'rangeEnd' => '203.0.113.200', 'router' => '', 'dns' => ''])), 'network'));
$t->check('a relay network in a subnet where an interface has no address passes', [] === $err($v($relay())));

// ---- H: unavailable, the limit -----------------------------------------------
$t->check('DHCP that FOG does not manage is dhcp_not_managed', ['DHCP_enabled' => 'dhcp_not_managed'] === N::unavailable($config(['DHCP_enabled' => 'no'])));
$t->check('an engine FOG does not know is engine_unknown', ['DHCP_engine' => 'engine_unknown'] === N::unavailable($config(['DHCP_engine' => 'kea2'])));
$t->check('proxyDHCP is proxy_mode', ['DHCP_proxy' => 'proxy_mode'] === N::unavailable($config(['DHCP_proxy' => 'yes'])));
$t->check('ISC with DHCP_proxy=yes is not proxy_mode', [] === N::unavailable($config(['DHCP_engine' => 'isc', 'DHCP_proxy' => 'yes'])));
$t->check('a managed server has no reason', [] === N::unavailable($config()));
foreach ([['DHCP_enabled' => 'no'], ['DHCP_engine' => 'x'], ['DHCP_proxy' => 'yes']] as $over) {
    $r = $v($relay(), $config($over));
    $t->check('validate() on an unavailable server says why and nothing else: ' . key($over), [] === $r['values'] && $r['errors'] === N::unavailable($config($over)));
}
$many = [];
for ($i = 0; $i < 256; $i++) {
    $many[] = ['name' => 'n' . $i, 'network' => '172.16.' . $i . '.0', 'prefix' => 24];
}
$t->check('a 257th scope is refused: too_many', 'too_many' === $code($v($relay(), null, $many), 'scopes'));
$t->check('a 256th scope is accepted', [] === $err($v($relay(), null, array_slice($many, 0, 255))));

// ---- I: render -----------------------------------------------------------------
$rowsOut = [
    ['id' => 3, 'network' => '198.51.100.0', 'prefix' => 24, 'rangeStart' => '198.51.100.100', 'rangeEnd' => '198.51.100.200', 'router' => '', 'dns' => '', 'leaseTime' => null, 'interface' => 'eth0.20'],
    ['id' => 2, 'network' => '10.20.0.0', 'prefix' => 24, 'rangeStart' => '10.20.0.100', 'rangeEnd' => '10.20.0.200', 'router' => '10.20.0.1', 'dns' => '10.20.0.2,10.20.0.3', 'leaseTime' => 3600, 'interface' => ''],
];
$t->check('render() of no rows is the header', N::HEADER . "\n" === N::render([]));
$t->check('the header is the contract text', 0 === strcmp('# FOG DHCP scopes. Written by FOGNetworkServices. Do not edit.', N::HEADER));
$t->check(
    'render() writes the exact lines, ordered by id, with "-" for an empty router, DNS, lease and interface',
    N::HEADER . "\n"
    . "v4 2 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 10.20.0.2,10.20.0.3 3600 -\n"
    . "v4 3 198.51.100.0 24 198.51.100.100 198.51.100.200 - - - eth0.20\n" === N::render($rowsOut)
);
$t->check('render() gives the same bytes whatever the order of the rows', N::render($rowsOut) === N::render(array_reverse($rowsOut)));
$t->check('render() orders ids as numbers, not text', 1 === preg_match('/v4 9 .*\nv4 10 /s', N::render([['id' => 10] + $rowsOut[1], ['id' => 9] + $rowsOut[1]])));
$t->check('render() takes the values of validate() as they are', 1 === substr_count(N::render([['id' => 1] + $ok['values']]), "\nv4 1 10.20.0.0 24 10.20.0.100 10.20.0.200 10.20.0.1 10.20.0.2,10.20.0.3 3600 -\n"));
$line = function (array $over) use ($rowsOut) {
    return substr_count(N::render([$over + $rowsOut[1]]), "\nv4 ");
};
$t->check('render() keeps a good row', 1 === $line([]));
$t->check('render() keeps an id of 9 digits', 1 === $line(['id' => 999999999]));
foreach ([
    'an id of 0' => ['id' => 0],
    'an id of 10 digits' => ['id' => 1000000000],
    'a text id' => ['id' => '2 x'],
    'a network with a leading zero' => ['network' => '10.020.0.0'],
    'a network with a space' => ['network' => '10.20.0.0 # x'],
    'a prefix of 7' => ['prefix' => 7],
    'a prefix of 31' => ['prefix' => 31],
    'a start that is not an address' => ['rangeStart' => '10.20.0.x'],
    'an end with a line break' => ['rangeEnd' => "10.20.0.200\nv4 9 1.1.1.1 24 1.1.1.2 1.1.1.3 - - - -"],
    'a router that is not an address' => ['router' => 'abc'],
    'a DNS list of five' => ['dns' => '1.1.1.1,8.8.8.8,9.9.9.9,8.8.4.4,4.4.4.4'],
    'a DNS list with a space' => ['dns' => '1.1.1.1, 8.8.8.8'],
    'a DNS list with a trailing comma' => ['dns' => '1.1.1.1,'],
    'a lease of 299' => ['leaseTime' => 299],
    'a lease of 2592001' => ['leaseTime' => 2592001],
    'a lease that is text' => ['leaseTime' => '3600s'],
    'an interface with a space' => ['interface' => 'eth 0'],
    'an interface of 16 characters' => ['interface' => str_repeat('a', 16)],
    'an interface with a semicolon' => ['interface' => 'eth0;x'],
] as $what => $over) {
    $t->check("render() drops a row with $what", 0 === $line($over));
}
$t->check('render() drops only the bad row', 1 === substr_count(N::render([['id' => 5, 'prefix' => 99] + $rowsOut[1], $rowsOut[0]]), "\nv4 "));
$t->check('render() writes the line even when the row carries extra keys', 1 === $line(['name' => 'x', 'state' => 'pending']));

// ---- a direct scope may not name a FOG VLAN that is not confirmed (#2313) ----
// The fifth argument is the VLAN rows. The page and the daemon both pass them.
$ifVlan = array_merge($ifaces, [
    ['name' => 'eth1.40', 'mac' => '', 'up' => true, 'ipv4' => ['198.51.100.1/24'], 'ipv6' => [], 'fog' => false],
]);
$vlanScope = $direct(['interface' => 'eth1.40']);
$vrow = function ($state) {
    return ['id' => 3, 'parent' => 'eth1', 'vid' => 40, 'address' => '198.51.100.1/24', 'state' => $state, 'action' => 'add'];
};
// A failed row is not back to what it was: it still owns the name.
foreach (['pending', 'applying', 'awaiting', 'removing', 'failed'] as $state) {
    $r = N::validate($vlanScope, $config(), [], $ifVlan, [$vrow($state)]);
    $t->check("a direct scope on a VLAN that is $state is refused (vlan_unconfirmed)", 'vlan_unconfirmed' === $code($r, 'interface'));
}
// A row rolled back or removed no longer owns the name. The interface, if it
// is there, exists outside FOG, and the scope is judged like any other.
foreach (['rolledback', 'removed'] as $state) {
    $r = N::validate($vlanScope, $config(), [], $ifVlan, [$vrow($state)]);
    $t->check("a direct scope on an interface whose FOG VLAN row is $state is not refused as vlan_unconfirmed", 'vlan_unconfirmed' !== $code($r, 'interface'));
}
$t->check(
    'a direct scope on a VLAN that is confirmed passes',
    [] === N::validate($vlanScope, $config(), [], $ifVlan, [$vrow('confirmed')])['errors']
);
$t->check(
    'with no VLAN rows given, an interface that is no FOG VLAN is not judged',
    [] === N::validate($vlanScope, $config(), [], $ifVlan)['errors']
);
$t->check(
    'a relay scope is not judged by the VLAN rows',
    [] === N::validate($relay(), $config(), [], $ifVlan, [$vrow('awaiting')])['errors']
);

// ---- J: an IPv6 scope (#2313) -------------------------------------------
// The server holds fd00:f06:0:1::1 on eth0 and serves the pool in that /64.
// eth0.20 holds an address in 2001:db8:20::/64.
$config6 = function (array $over = []) use ($config) {
    // Kea by default: dnsmasq serves no relayed IPv6 scope (v6_relay_engine).
    return $over + ['DHCP_engine' => 'kea'] + $config() + [
        'DHCP6_range_start' => 'fd00:f06:0:1::100',
        'DHCP6_range_end' => 'fd00:f06:0:1::200',
    ];
};
$if6 = [
    ['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => ['fd00:f06:0:1::1/64', 'fe80::1/64'], 'fog' => true],
    ['name' => 'eth0.20', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => ['2001:db8:20::1/64'], 'fog' => false],
    ['name' => 'eth0.30', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => [], 'fog' => false],
];
$relay6 = function (array $over = []) {
    return $over + [
        'family' => 'v6', 'name' => 'Branch 6', 'description' => '', 'vlan' => '',
        'kind' => 'relay', 'interface' => '', 'network' => '2001:db8:50::',
        'prefix' => '64', 'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:DB8:50::200',
        'router' => '', 'dns' => '2001:db8:ffff::53, 2001:db8:ffff::54', 'leaseTime' => '3600',
    ];
};
$direct6 = function (array $over = []) {
    return $over + [
        'family' => 'v6', 'name' => 'Lab 6', 'description' => '', 'vlan' => '',
        'kind' => 'direct', 'interface' => 'eth0.20', 'network' => '2001:db8:20::',
        'prefix' => '64', 'rangeStart' => '2001:db8:20::100', 'rangeEnd' => '2001:db8:20::200',
        'router' => '', 'dns' => '', 'leaseTime' => '',
    ];
};
$v6 = function (array $in, ?array $cfg = null, array $others = [], ?array $if = null) use ($config6, $if6) {
    return N::validate($in, null === $cfg ? $config6() : $cfg, $others, null === $if ? $if6 : $if);
};
$r = $v6($relay6());
$t->check('a good IPv6 relay scope passes', [] === $r['errors']);
$t->check(
    'its canonical row: family v6, prefix 64, lower case addresses, the DNS list without spaces, no router',
    [
        'name' => 'Branch 6', 'description' => '', 'vlan' => null, 'kind' => 'relay',
        'interface' => '', 'network' => '2001:db8:50::', 'prefix' => 64,
        'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::200', 'router' => '',
        'dns' => '2001:db8:ffff::53,2001:db8:ffff::54', 'leaseTime' => 3600, 'family' => 'v6',
    ] === $r['values']
);
$t->check('a good IPv6 direct scope passes', [] === $v6($direct6())['errors']);
$t->check('a network written in full is read in canonical form', '2001:db8:50::' === $v6($relay6(['network' => '2001:0db8:0050:0000:0000:0000:0000:0000']))['values']['network']);
$t->check('no family is IPv4: the IPv4 relay row still passes with no family key', [] === $v($relay())['errors']);
$t->check('a family of v5 is refused', 'invalid' === $code($v6($relay6(['family' => 'v5'])), 'family'));
$t->check('an empty family is IPv4', 'v4' === $v($relay(['family' => '']))['values']['family']);
foreach (['56', '48', '65', '128', '', '064'] as $p) {
    $t->check("an IPv6 prefix of '$p' is refused", in_array($code($v6($relay6(['prefix' => $p])), 'prefix'), ['prefix64', 'invalid'], true));
}
$t->check('a prefix other than 64 is the code prefix64', 'prefix64' === $code($v6($relay6(['prefix' => '48'])), 'prefix'));
$t->check('an IPv6 prefix given as int 64 passes', [] === $v6($relay6(['prefix' => 64]))['errors']);
$t->check('a network with host bits is notnetwork', 'notnetwork' === $code($v6($relay6(['network' => '2001:db8:50::1'])), 'network'));
$t->check('a /48 written as a network is notnetwork', 'notnetwork' === $code($v6($relay6(['network' => '2001:db8:50:1::5'])), 'network'));
foreach (['::', 'fe80::', 'fe80:0:0:1::', 'febf::', 'ff00::', 'ff02::', '::1', '1000::', '4000::', 'fbff::', 'fe00::'] as $n) {
    $t->check('the network ' . $n . ' is not global or unique local: notglobal', 'notglobal' === $code($v6($relay6(['network' => $n])), 'network'));
}
foreach (['2000::', '2001:db8:50::', '3fff::', 'fc00::', 'fd00:1:2:3::'] as $n) {
    $t->check('the network ' . $n . ' is global or unique local: no notglobal', 'notglobal' !== $code($v6($relay6(['network' => $n])), 'network'));
}
foreach (['192.0.2.0', 'zz::', '2001:db8:50::/64', '[2001:db8:50::]', '2001:db8:50::%eth0', '::ffff:192.0.2.0', ''] as $n) {
    $t->check("an IPv6 network of '$n' is invalid", 'invalid' === $code($v6($relay6(['network' => $n])), 'network'));
}
$t->check('a network that is the primary /64 overlaps the primary', 'overlapsprimary' === $code($v6($relay6(['network' => 'fd00:f06:0:1::', 'rangeStart' => 'fd00:f06:0:1::500', 'rangeEnd' => 'fd00:f06:0:1::600'])), 'network'));
$t->check('the primary /64 is also the /64 of the saved pool when the interface holds no address', 'overlapsprimary' === $code($v6($relay6(['network' => 'fd00:f06:0:1::']), $config6(), [], [['name' => 'eth0', 'ipv4' => [], 'ipv6' => []]]), 'network'));
$others6 = [['name' => 'Other', 'network' => '2001:db8:50::', 'prefix' => 64, 'family' => 'v6']];
$t->check('a second scope on the same /64 overlaps', 'overlaps' === $code($v6($relay6(['name' => 'Two']), null, $others6), 'network'));
$t->check('a /64 that differs passes beside another scope', [] === $v6($relay6(['name' => 'Two', 'network' => '2001:db8:51::', 'rangeStart' => '2001:db8:51::100', 'rangeEnd' => '2001:db8:51::200']), null, $others6)['errors']);
$t->check('an IPv4 scope with the same name is a duplicate name', 'duplicate' === $code($v6($relay6(['name' => 'branch']), null, [['name' => 'Branch', 'network' => '10.20.0.0', 'prefix' => 24, 'family' => 'v4']]), 'name'));
$t->check('an IPv4 scope beside an IPv6 one is not an overlap', [] === $v($relay(), null, $others6)['errors']);
$t->check('a range start outside the /64', 'outside_subnet' === $code($v6($relay6(['rangeStart' => '2001:db8:51::100'])), 'rangeStart'));
$t->check('a range end outside the /64', 'outside_subnet' === $code($v6($relay6(['rangeEnd' => '2001:db8:51::200'])), 'rangeEnd'));
$t->check('a range start on the network address', 'network_address' === $code($v6($relay6(['rangeStart' => '2001:db8:50::'])), 'rangeStart'));
$t->check('a range start after its end', 'range_order' === $code($v6($relay6(['rangeStart' => '2001:db8:50::300'])), 'rangeEnd'));
$t->check('a range of one address passes', [] === $v6($relay6(['rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::100']))['errors']);
$t->check('a range written with an IPv4 address is invalid', 'invalid' === $code($v6($relay6(['rangeStart' => '10.0.0.1'])), 'rangeStart'));
$t->check('the range is compared in the low 64 bits, whatever the text length', [] === $v6($relay6(['rangeStart' => '2001:db8:50::9', 'rangeEnd' => '2001:db8:50::a']))['errors']);
$t->check('an IPv6 scope has no router', 'invalid' === $code($v6($relay6(['router' => '2001:db8:50::1'])), 'router'));
foreach ([
    'a v4 address in the list' => '192.0.2.1',
    'five addresses' => '2001:db8::1,2001:db8::2,2001:db8::3,2001:db8::4,2001:db8::5',
    'a repeated address' => '2001:db8::1,2001:DB8::1',
    'an empty entry' => '2001:db8::1,,2001:db8::2',
    'a name' => 'dns.example',
] as $what => $dnsText) {
    $t->check("an IPv6 DNS list with $what is refused", 'invalid' === $code($v6($relay6(['dns' => $dnsText])), 'dns'));
}
$t->check('four IPv6 DNS servers pass', [] === $v6($relay6(['dns' => '2001:db8::1,2001:db8::2,2001:db8::3,2001:db8::4']))['errors']);
$t->check('an IPv4 DNS list is refused on an IPv6 scope', 'invalid' === $code($v6($relay6(['dns' => '1.1.1.1'])), 'dns'));
$t->check('an IPv6 DNS list is refused on an IPv4 scope', 'invalid' === $code($v($relay(['dns' => '2001:db8::1'])), 'dns'));
$t->check('ISC DHCP is refused (v6_engine) on the family', 'v6_engine' === $code($v6($relay6(), $config6(['DHCP_engine' => 'isc'])), 'family'));
$t->check('Kea is accepted', [] === $v6($relay6(), $config6(['DHCP_engine' => 'kea']))['errors']);
$t->check('dnsmasq refuses an IPv6 relay scope (v6_relay_engine) on the kind', 'v6_relay_engine' === $code($v6($relay6(), $config6(['DHCP_engine' => 'dnsmasq'])), 'kind'));
$t->check('dnsmasq accepts an IPv6 direct scope', [] === $v6($direct6(), $config6(['DHCP_engine' => 'dnsmasq']))['errors']);
$t->check('dnsmasq accepts an IPv4 relay scope as before', [] === $v($relay(), $config(['DHCP_engine' => 'dnsmasq']))['errors']);
$t->check('no DHCPv6 range is v6_no_pool on the family', 'v6_no_pool' === $code($v6($relay6(), $config6(['DHCP6_range_start' => '', 'DHCP6_range_end' => ''])), 'family'));
$t->check('an IPv4 scope needs no DHCPv6 range', [] === $v($relay(), $config())['errors']);
$t->check('an IPv4 scope is accepted on ISC as before', [] === $v($relay(), $config(['DHCP_engine' => 'isc']))['errors']);
$t->check('proxy mode refuses an IPv6 scope as it refuses an IPv4 one', 'proxy_mode' === ($v6($relay6(), $config6(['DHCP_proxy' => 'yes', 'DHCP_engine' => 'dnsmasq']))['errors']['DHCP_proxy'] ?? ''));
// A relay scope: no interface, and no local /64.
$t->check('a relay IPv6 scope with an interface is invalid', 'invalid' === $code($v6($relay6(['interface' => 'eth0.20'])), 'interface'));
$t->check('a relay IPv6 scope in a /64 that an interface holds is islocal', 'islocal' === $code($v6($relay6(['network' => '2001:db8:20::', 'rangeStart' => '2001:db8:20::100', 'rangeEnd' => '2001:db8:20::200'])), 'network'));
// A direct scope: the interface.
$t->check('a direct IPv6 scope with no interface is missing', 'missing' === $code($v6($direct6(['interface' => ''])), 'interface'));
$t->check('a direct IPv6 scope on the primary interface', 'primaryinterface' === $code($v6($direct6(['interface' => 'eth0'])), 'interface'));
$t->check('a direct IPv6 scope on an interface that does not exist', 'nointerface' === $code($v6($direct6(['interface' => 'eth9'])), 'interface'));
$t->check('a direct IPv6 scope on an interface with no IPv6 address', 'noaddress' === $code($v6($direct6(['interface' => 'eth0.30'])), 'interface'));
$t->check('a direct IPv6 scope on an interface with only an IPv4 address in an IPv4 /24 is noaddress', 'noaddress' === $code($v6($direct6(['interface' => 'eth0.30']), null, [], [['name' => 'eth0', 'ipv4' => [], 'ipv6' => []], ['name' => 'eth0.30', 'ipv4' => ['2001:db8::1/24'], 'ipv6' => []]]), 'interface'));
$t->check('a direct IPv6 scope whose interface address is in the range', 'interface_in_range' === $code($v6($direct6(['rangeStart' => '2001:db8:20::1', 'rangeEnd' => '2001:db8:20::200'])), 'interface'));
$t->check('the interface address is outside the range when the range starts above it', [] === $v6($direct6(['rangeStart' => '2001:db8:20::2']))['errors']);
$t->check('a direct IPv6 scope names a VLAN that is not confirmed (vlan_unconfirmed)', 'vlan_unconfirmed' === $code(N::validate($direct6(['interface' => 'eth0.20']), $config6(), [], $if6, [['id' => 3, 'parent' => 'eth0', 'vid' => 20, 'address' => '2001:db8:20::1/64', 'state' => 'awaiting', 'action' => 'add']]), 'interface'));

// ---- K: render() of an IPv6 scope --------------------------------------------
$row6 = ['id' => 7, 'family' => 'v6', 'network' => '2001:db8:50::', 'prefix' => 64, 'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::200', 'router' => '', 'dns' => '2001:db8:ffff::53', 'leaseTime' => 3600, 'interface' => ''];
$t->check(
    'render() writes a v6 line with eight fields, after the v4 lines, whatever the ids',
    N::HEADER . "\n"
    . "v4 9 198.51.100.0 24 198.51.100.100 198.51.100.200 - - - eth0.20\n"
    . "v6 7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 2001:db8:ffff::53 3600 -\n"
    === N::render([$row6, ['id' => 9] + $rowsOut[0]])
);
$t->check('a v6 line with an empty DNS list, lease and interface has the "-" fields', "v6 7 2001:db8:50:: 64 2001:db8:50::100 2001:db8:50::200 - - -\n" === substr(N::render([['dns' => '', 'leaseTime' => null] + $row6]), strlen(N::HEADER) + 1));
$t->check('a v6 line orders by id as numbers', 1 === preg_match('/v6 9 .*\nv6 10 /s', N::render([['id' => 10] + $row6, ['id' => 9, 'network' => '2001:db8:51::', 'rangeStart' => '2001:db8:51::1', 'rangeEnd' => '2001:db8:51::2'] + $row6])));
$line6 = function (array $over) use ($row6) {
    return substr_count(N::render([$over + $row6]), "\nv6 ");
};
$t->check('render() keeps a good v6 row', 1 === $line6([]));
foreach ([
    'an id of 0' => ['id' => 0],
    'a prefix of 48' => ['prefix' => 48],
    'a network with host bits' => ['network' => '2001:db8:50::1'],
    'an upper case network' => ['network' => '2001:DB8:50::'],
    'a network that is not canonical' => ['network' => '2001:db8:50:0::'],
    'a network that is IPv4' => ['network' => '10.20.0.0'],
    'a start that is not an address' => ['rangeStart' => '2001:db8:50::zz'],
    'a start that is not canonical' => ['rangeStart' => '2001:0db8:50::100'],
    'an end with a line break' => ['rangeEnd' => "2001:db8:50::200\nv6 9 x"],
    'a DNS list with an IPv4 address' => ['dns' => '1.1.1.1'],
    'a DNS list with a space' => ['dns' => '2001:db8::1, 2001:db8::2'],
    'a DNS list of five' => ['dns' => '2001:db8::1,2001:db8::2,2001:db8::3,2001:db8::4,2001:db8::5'],
    'a DNS list that repeats' => ['dns' => '2001:db8::1,2001:db8::1'],
    'a lease of 299' => ['leaseTime' => 299],
    'an interface with a semicolon' => ['interface' => 'eth0;x'],
] as $what => $over) {
    $t->check("render() drops a v6 row with $what", 0 === $line6($over));
}
foreach (['::', 'fe80::', 'ff00::'] as $n) {
    $t->check('render() writes no v6 line for the network ' . $n, 0 === $line6(['network' => $n, 'rangeStart' => $n . '1', 'rangeEnd' => $n . '2']));
}
$t->check('render() writes no v6 line for an IPv4 row that has a v6 network', 0 === substr_count(N::render([['family' => 'v4'] + $row6]), "\nv6 "));
$t->check('render() of a row with no family is still v4', 1 === substr_count(N::render([$rowsOut[1]]), "\nv4 "));

// ---- J  validateSite(): a scope that names a site and hands out nothing ----
// A server that does not manage DHCP saves these. The check needs no settings
// and no interfaces, and reads only the site fields.
$site = function (array $over = []) {
    return $over + [
        'name' => 'Site B',
        'description' => 'Branch B',
        'vlan' => '',
        'network' => '172.16.2.0',
        'prefix' => '24',
        'family' => 'v4',
    ];
};
$siteErr = function (array $over, array $others = []) use ($site) {
    return N::validateSite($site($over), $others)['errors'];
};
$good = N::validateSite($site(), []);
$t->check(
    'validateSite() gives the canonical site-only row: kind relay, no interface, no range, no router, no DNS, no lease',
    [] === $good['errors']
    && [
        'name' => 'Site B', 'description' => 'Branch B', 'vlan' => null,
        'kind' => 'relay', 'interface' => '', 'network' => '172.16.2.0',
        'prefix' => 24, 'rangeStart' => '', 'rangeEnd' => '', 'router' => '',
        'dns' => '', 'leaseTime' => null, 'family' => 'v4',
    ] === $good['values']
);
$t->check(
    'validateSite() works with DHCP off: validate() refuses the same row with dhcp_not_managed, validateSite() takes it',
    ['DHCP_enabled' => 'dhcp_not_managed'] === N::validate($relay(), $config(['DHCP_enabled' => 'no']), [], $ifaces)['errors']
    && [] === $siteErr([])
);
$t->check(
    'validateSite() does not read the DHCP fields: a bad range, router, DNS, kind or lease in the input is ignored',
    [] === N::validateSite(
        $site(['rangeStart' => ['x'], 'rangeEnd' => 'nope', 'router' => 7, 'dns' => 'zz', 'kind' => 'direct', 'leaseTime' => '1', 'interface' => 'eth9']),
        []
    )['errors']
);
foreach (['name', 'network', 'prefix'] as $key) {
    $in = $site();
    unset($in[$key]);
    $t->check("validateSite() requires $key", $key === key(N::validateSite($in, [])['errors']) && 'missing' === N::validateSite($in, [])['errors'][$key]);
}
$t->check('validateSite() refuses a blank name', ['name' => 'invalid'] === $siteErr(['name' => '   ']));
$t->check(
    'validateSite() refuses a name another scope has, whatever the case, and takes the same name for the row being edited (it is not in $others)',
    ['name' => 'duplicate'] === $siteErr(['name' => 'branch'], [['name' => 'Branch', 'network' => '10.0.0.0', 'prefix' => 24]])
    && [] === $siteErr(['name' => 'branch'], [])
);
foreach (['7' => 'invalid', '8' => '', '30' => '', '31' => 'invalid', '024' => 'invalid', 'x' => 'invalid'] as $p => $code) {
    $err = $siteErr(['prefix' => $p, 'network' => '10.0.0.0']);
    $t->check(
        "validateSite() prefix $p " . ('' === $code ? 'is accepted' : 'is refused'),
        '' === $code ? [] === $err : (isset($err['prefix']) && $code === $err['prefix'])
    );
}
$t->check('validateSite() refuses a network with host bits', ['network' => 'notnetwork'] === $siteErr(['network' => '172.16.2.5']));
$t->check('validateSite() refuses a network that is not an address', ['network' => 'invalid'] === $siteErr(['network' => '172.16.2']));
$other = ['name' => 'Other', 'network' => '172.16.0.0', 'prefix' => 16, 'family' => 'v4'];
$t->check(
    'validateSite() refuses a network inside another scope, and one that holds another scope',
    ['network' => 'overlaps'] === $siteErr([], [$other])
    && ['network' => 'overlaps'] === $siteErr(['network' => '172.0.0.0', 'prefix' => '8'], [$other])
);
$t->check(
    'validateSite() takes a network no other scope has',
    [] === $siteErr(['network' => '172.17.2.0'], [$other])
);
$t->check(
    'validateSite() does not know the primary network of the server: a subnet validate() calls overlapsprimary is taken',
    'overlapsprimary' === (N::validate($relay(['network' => '192.0.2.0', 'rangeStart' => '192.0.2.100', 'rangeEnd' => '192.0.2.200', 'router' => '']), $config(), [], $ifaces)['errors']['network'] ?? '')
    && [] === $siteErr(['network' => '192.0.2.0'])
);
foreach (['0', '4095', 'x'] as $v) {
    $t->check("validateSite() refuses VLAN $v", ['vlan' => 'invalid'] === $siteErr(['vlan' => $v]));
}
$t->check('validateSite() takes VLAN 20 as an int', 20 === N::validateSite($site(['vlan' => 20]), [])['values']['vlan']);
$t->check('validateSite() refuses a family that is neither v4 nor v6', ['family' => 'invalid'] === $siteErr(['family' => 'v5']));
$t->check(
    'validateSite() refuses the 257th scope',
    ['scopes' => 'too_many'] === $siteErr([], array_fill(0, N::MAX_SCOPES, ['name' => 'x', 'network' => '10.0.0.0', 'prefix' => 8]))
);
$v6 = ['network' => '2001:db8:50::', 'prefix' => '64', 'family' => 'v6'];
$t->check(
    'validateSite() takes an IPv6 /64 and stores kind relay, no range',
    [] === $siteErr($v6)
    && 64 === N::validateSite($site($v6), [])['values']['prefix']
    && 'v6' === N::validateSite($site($v6), [])['values']['family']
    && '' === N::validateSite($site($v6), [])['values']['rangeStart']
);
$t->check('validateSite() refuses an IPv6 prefix other than 64', ['prefix' => 'prefix64'] === $siteErr(['prefix' => '48'] + $v6));
$t->check('validateSite() refuses an IPv6 link-local network', ['network' => 'notglobal'] === $siteErr(['network' => 'fe80::'] + $v6));
$t->check('validateSite() refuses an IPv6 network with host bits', ['network' => 'notnetwork'] === $siteErr(['network' => '2001:db8:50::1'] + $v6));
$t->check(
    'validateSite() refuses an IPv6 /64 another scope has, and takes another one',
    ['network' => 'overlaps'] === $siteErr($v6, [['name' => 'O', 'network' => '2001:db8:50::', 'prefix' => 64, 'family' => 'v6']])
    && [] === $siteErr($v6, [['name' => 'O', 'network' => '2001:db8:51::', 'prefix' => 64, 'family' => 'v6']])
);
// siteRow(): what a save stores.
$stored = [
    'id' => 3, 'name' => 'Old', 'description' => '', 'vlan' => 30, 'kind' => 'direct',
    'interface' => 'eth1', 'network' => '203.0.113.0', 'prefix' => 24,
    'rangeStart' => '203.0.113.100', 'rangeEnd' => '203.0.113.200',
    'router' => '203.0.113.1', 'dns' => '203.0.113.2', 'leaseTime' => 7200,
    'enabled' => true, 'family' => 'v4',
];
$edited = N::siteRow(N::validateSite($site(['name' => 'New', 'network' => '203.0.113.0']), [])['values'], $stored);
$t->check(
    'siteRow() of an existing scope takes the site fields and keeps kind, interface, range, router, DNS and lease time',
    'New' === $edited['name'] && 'Branch B' === $edited['description'] && null === $edited['vlan']
    && 'direct' === $edited['kind'] && 'eth1' === $edited['interface']
    && '203.0.113.100' === $edited['rangeStart'] && '203.0.113.200' === $edited['rangeEnd']
    && '203.0.113.1' === $edited['router'] && '203.0.113.2' === $edited['dns']
    && 7200 === $edited['leaseTime'] && !array_key_exists('enabled', $edited)
);
$t->check(
    'siteRow() of a new scope is the validateSite() row, unchanged',
    $good['values'] === N::siteRow($good['values'], null)
);
$t->check(
    'isSiteOnly() is true for an empty or blank range and false for a range, or half of one',
    N::isSiteOnly(['rangeStart' => '', 'rangeEnd' => ''])
    && N::isSiteOnly([])
    && !N::isSiteOnly(['rangeStart' => '10.0.0.5', 'rangeEnd' => '10.0.0.9'])
    && !N::isSiteOnly(['rangeStart' => '10.0.0.5', 'rangeEnd' => ''])
);
// siteSave(): the one site-only save of the page and the profile import.
$ss = N::siteSave($site(['name' => 'New', 'network' => '203.0.113.0']) +['rangeStart' => 'ignored', 'kind' => 'direct'], [], $stored);
$t->check(
    'siteSave() of an existing scope with the same network and prefix is siteRow() of validateSite(): site fields taken, DHCP data kept, other keys not read',
    [] === $ss['errors'] && 'New' === $ss['values']['name'] && 'direct' === $ss['values']['kind']
    && '203.0.113.100' === $ss['values']['rangeStart']
);
$t->check(
    'siteSave() of a new scope is the validateSite() row',
    $good['values'] === N::siteSave($site(), [], null)['values'] && [] === N::siteSave($site(), [], null)['errors']
);
$t->check(
    'siteSave() refuses a new network for a stored scope with a range, on the network field, with no row',
    ['network' => 'has_range'] === N::siteSave($site(['network' => '203.0.114.0']), [], $stored)['errors']
    && [] === N::siteSave($site(['network' => '203.0.114.0']), [], $stored)['values']
);
$t->check(
    'siteSave() refuses a new prefix for a stored scope with a range',
    ['network' => 'has_range'] === N::siteSave($site(['network' => '203.0.113.0', 'prefix' => '25']), [], $stored)['errors']
);
$storedSite = ['rangeStart' => '', 'rangeEnd' => ''] + $stored;
$t->check(
    'siteSave() lets a stored site-only scope (no range) change its network and prefix',
    [] === N::siteSave($site(['network' => '203.0.114.0', 'prefix' => '25']), [], $storedSite)['errors']
    && '203.0.114.0' === N::siteSave($site(['network' => '203.0.114.0', 'prefix' => '25']), [], $storedSite)['values']['network']
);
$t->check(
    'siteSave() reports a validateSite() error as it is, not has_range',
    ['network' => 'notnetwork'] === N::siteSave($site(['network' => '203.0.113.5']), [], $stored)['errors']
);
// validate() is unchanged by the shared helpers: the overlap with another
// scope still wins over nothing else, and the name rule is the same.
$t->check(
    'validate() still refuses a duplicate name and an overlap with another scope after the shared helpers moved',
    ['name' => 'duplicate'] === (N::validate($relay(['name' => 'branch']), $config(), [['name' => 'Branch', 'network' => '10.99.0.0', 'prefix' => 24]], $ifaces)['errors'])
    && 'overlaps' === (N::validate($relay(), $config(), [['name' => 'x', 'network' => '10.20.0.0', 'prefix' => 16]], $ifaces)['errors']['network'] ?? '')
);

$t->finish();
