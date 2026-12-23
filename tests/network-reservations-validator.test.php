<?php
/**
 * NetworkReservations: the validator and the file text of /opt/fog/.fogreservations.
 *
 * #2267 phase 4b. The same function runs on the page and in the root daemon, so
 * what it accepts is what reaches a root-owned file. Every rule and every code
 * is pinned here:
 *
 *   A  the family, the MAC and the DUID, in the contract's canonical form
 *   B  the IPv4 address: the subnet, network, broadcast, server, router, and
 *      the ISC pool
 *   C  the IPv6 address: the engine, the range, the /64
 *   D  the hostname, the duplicates, the servers where nothing can be reserved
 *   E  render(): the exact bytes, the sort, the "-" hostname, the second wall
 *
 * Usage: php tests/network-reservations-validator.test.php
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

use FOG\Net\NetworkReservations as N;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkScopes.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkReservations.php';

$t = new FogChecks();

$config = function (array $over = []) {
    return $over + [
        'NET_interface' => 'eth0',
        'NET_fog_server_ip' => '192.0.2.10',
        'NET_subnet_mask' => '255.255.255.0',
        'DHCP_enabled' => 'yes',
        'DHCP_engine' => 'dnsmasq',
        'DHCP_proxy' => '',
        'DHCP_router' => '192.0.2.1',
        'DHCP_range_start' => '192.0.2.100',
        'DHCP_range_end' => '192.0.2.200',
        'DHCP6_range_start' => 'fd00::100',
        'DHCP6_range_end' => 'fd00::1ff',
    ];
};
$row = function (array $over = []) {
    return $over + [
        'family' => 'v4',
        'client' => 'aa:bb:cc:dd:ee:01',
        'address' => '192.0.2.50',
        'hostname' => 'pc-01',
    ];
};
$v = function (array $over, ?array $cfg = null, array $others = []) use ($row, $config) {
    return N::validate($row($over), null === $cfg ? $config() : $cfg, $others, []);
};
$err = function (array $r) {
    return $r['errors'];
};

// ---- A: family, MAC, DUID ----------------------------------------------
$ok = $v([]);
$t->check('a good v4 row passes and has no error', [] === $err($ok) && 'v4' === $ok['values']['family']);
$t->check(
    'the canonical row is family, client, address, hostname',
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => 'pc-01'] === $ok['values']
);
$t->check('an error leaves values empty', [] === $v(['address' => 'x'])['values']);
$t->check('a family that is not v4 or v6 is invalid, and nothing else is said', ['family' => 'invalid'] === $err($v(['family' => 'v5', 'client' => 'x'])));
$t->check('a missing family is missing', 'missing' === ($err(N::validate(['client' => 'a', 'address' => 'b'], $config(), []))['family'] ?? ''));
$t->check('a family that is an array is invalid', 'invalid' === ($err($v(['family' => ['v4']]))['family'] ?? ''));
$t->check('a missing client is missing', 'missing' === ($err(N::validate(['family' => 'v4', 'address' => '192.0.2.50'], $config(), []))['client'] ?? ''));
foreach (['AA:BB:CC:DD:EE:01', 'aa-bb-cc-dd-ee-01', 'AA-BB-CC-DD-EE-01'] as $mac) {
    $r = $v(['client' => $mac]);
    $t->check("MAC $mac canonicalizes to lowercase with colons", [] === $err($r) && 'aa:bb:cc:dd:ee:01' === $r['values']['client']);
}
foreach (['aa:bb:cc:dd:ee', 'aa:bb:cc:dd:ee:01:02', 'aa:bb-cc:dd:ee:01', 'aabbccddee01', 'gg:bb:cc:dd:ee:01', "aa:bb:cc:dd:ee:01\n", ' aa:bb:cc:dd:ee:01', ''] as $mac) {
    $t->check('MAC ' . json_encode($mac) . ' is invalid', 'invalid' === ($err($v(['client' => $mac]))['client'] ?? ''));
}
$t->check('a client over the length cap is too_long', 'too_long' === ($err($v(['client' => str_repeat('a', 401)]))['client'] ?? ''));
$v6cfg = $config();
$duid = '00:01:00:01:2a:2b:3c:4d:aa:bb:cc:dd:ee:01';
$r = $v(['family' => 'v6', 'client' => strtoupper(str_replace(':', '-', $duid)), 'address' => 'fd00::150']);
$t->check('a DUID in upper case with dashes canonicalizes to lowercase with colons', [] === $err($r) && $duid === $r['values']['client']);
$t->check('a DUID of 3 bytes passes', [] === $err($v(['family' => 'v6', 'client' => '00:01:02', 'address' => 'fd00::150'])));
$t->check('a DUID of 2 bytes is invalid', 'invalid' === ($err($v(['family' => 'v6', 'client' => '00:01', 'address' => 'fd00::150']))['client'] ?? ''));
$t->check('a DUID of 130 bytes passes', [] === $err($v(['family' => 'v6', 'client' => implode(':', array_fill(0, 130, 'ab')), 'address' => 'fd00::150'])));
$t->check('a DUID of 131 bytes is invalid', 'invalid' === ($err($v(['family' => 'v6', 'client' => implode(':', array_fill(0, 131, 'ab')), 'address' => 'fd00::150']))['client'] ?? ''));
$t->check('six bytes are a valid DUID (the length is the only test)', [] === $err($v(['family' => 'v6', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => 'fd00::150'])));

// ---- B: the IPv4 address -----------------------------------------------
$code = function (array $over, ?array $cfg = null, array $others = []) use ($v) {
    return $v($over, $cfg, $others)['errors']['address'] ?? '';
};
$t->check('an address that is not IPv4 is invalid', 'invalid' === $code(['address' => 'fd00::1']));
$t->check('an address with a leading zero is invalid', 'invalid' === $code(['address' => '192.0.2.050']));
$t->check('an address with a trailing line break is invalid', 'invalid' === $code(['address' => "192.0.2.50\n"]));
$t->check('an address outside the saved subnet is outside_subnet', 'outside_subnet' === $code(['address' => '198.51.100.5']));
$t->check('the network address is network_address', 'network_address' === $code(['address' => '192.0.2.0']));
$t->check('the broadcast address is broadcast_address', 'broadcast_address' === $code(['address' => '192.0.2.255']));
$t->check('the server address is server_address', 'server_address' === $code(['address' => '192.0.2.10']));
$t->check('the router address is router_address', 'router_address' === $code(['address' => '192.0.2.1']));
$t->check(
    'a router that is the installer placeholder comment is not an address, so nothing is refused for it',
    '' === $code(['address' => '192.0.2.1'], $config(['DHCP_router' => '#   No router address added']))
);
$t->check('an address inside the pool is fine on dnsmasq', '' === $code(['address' => '192.0.2.150']));
$t->check('an address inside the pool is fine on kea', '' === $code(['address' => '192.0.2.150'], $config(['DHCP_engine' => 'kea'])));
$isc = $config(['DHCP_engine' => 'isc']);
$t->check('an address inside the pool is in_pool_isc on isc', 'in_pool_isc' === $code(['address' => '192.0.2.150'], $isc));
$t->check('the first address of the pool is in_pool_isc on isc', 'in_pool_isc' === $code(['address' => '192.0.2.100'], $isc));
$t->check('the last address of the pool is in_pool_isc on isc', 'in_pool_isc' === $code(['address' => '192.0.2.200'], $isc));
$t->check('just outside the pool is fine on isc', '' === $code(['address' => '192.0.2.201'], $isc) && '' === $code(['address' => '192.0.2.99'], $isc));
// A reservation in the subnet of an enabled scope (#2313).
$scopeRow = ['id' => 2, 'name' => 'lab-a-net', 'network' => '172.18.0.0', 'prefix' => 24,
    'rangeStart' => '172.18.0.100', 'rangeEnd' => '172.18.0.200', 'router' => '172.18.0.1'];
$sv = function (array $over, ?array $cfg = null, ?array $scopes = null) use ($row, $config, $scopeRow) {
    return N::validate(
        $row($over),
        null === $cfg ? $config() : $cfg,
        [],
        [],
        null === $scopes ? [$scopeRow] : $scopes
    )['errors']['address'] ?? '';
};
$t->check('a scope address is accepted', '' === $sv(['address' => '172.18.0.50']));
$t->check('a scope address is outside_subnet when no scope is passed', 'outside_subnet' === $sv(['address' => '172.18.0.50'], null, []));
$t->check('an address in neither subnet is outside_subnet with a scope', 'outside_subnet' === $sv(['address' => '198.51.100.5']));
$t->check('the scope network address is network_address', 'network_address' === $sv(['address' => '172.18.0.0']));
$t->check('the scope broadcast address is broadcast_address', 'broadcast_address' === $sv(['address' => '172.18.0.255']));
$t->check('the scope router is router_address', 'router_address' === $sv(['address' => '172.18.0.1']));
$t->check('the server address is server_address in a scope too', 'server_address' === $sv(['address' => '172.18.0.50'], $config(['NET_fog_server_ip' => '172.18.0.50'])));
$t->check('a scope range address is fine on dnsmasq', '' === $sv(['address' => '172.18.0.150']));
$t->check('a scope range address is fine on kea', '' === $sv(['address' => '172.18.0.150'], $config(['DHCP_engine' => 'kea'])));
$t->check('a scope range address is in_pool_isc_scope on isc', 'in_pool_isc_scope' === $sv(['address' => '172.18.0.150'], $isc));
$t->check('the scope range ends are in_pool_isc_scope on isc', 'in_pool_isc_scope' === $sv(['address' => '172.18.0.100'], $isc) && 'in_pool_isc_scope' === $sv(['address' => '172.18.0.200'], $isc));
$full = function (array $over, ?array $cfg = null, ?array $scopes = null) use ($row, $config, $scopeRow) {
    return N::validate($row($over), null === $cfg ? $config() : $cfg, [], [], null === $scopes ? [$scopeRow] : $scopes);
};
$t->check(
    'in_pool_isc_scope names the scope and its range',
    ['scope' => 'lab-a-net', 'start' => '172.18.0.100', 'end' => '172.18.0.200'] === $full(['address' => '172.18.0.150'], $isc)['detail']
);
$t->check('the primary in_pool_isc keeps its code and names nothing', 'in_pool_isc' === $code(['address' => '192.0.2.150'], $isc) && [] === $full(['address' => '192.0.2.150'], $isc)['detail']);
$t->check('outside_subnet names the primary subnet', ['subnet' => '192.0.2.0/24'] === $full(['address' => '198.51.100.5'])['detail']);
$t->check('a good row has no detail', [] === $full(['address' => '172.18.0.50'])['detail']);
// A disabled scope is not in the list the save and the daemon pass (the
// manager's enabled(), pinned in network-scopes-db.test.php), so its address
// is refused while another scope stays usable.
$other = ['id' => 3, 'name' => 'lab-b-net', 'network' => '172.19.0.0', 'prefix' => 24,
    'rangeStart' => '172.19.0.100', 'rangeEnd' => '172.19.0.200', 'router' => ''];
$t->check(
    'an address of a disabled scope (not in the list) is outside_subnet, another scope still works',
    'outside_subnet' === $sv(['address' => '172.18.0.50'], null, [$other]) && '' === $sv(['address' => '172.19.0.50'], null, [$other])
);
// The Network column (networkOf): the primary only inside the primary subnet.
$subnets = [[ip2long('192.0.2.0'), 0xFFFFFF00]];
$net = function (string $family, string $addr, array $scopes) use ($subnets) {
    return N::networkOf($family, $addr, $scopes, $subnets);
};
$t->check('network column: an address in the primary subnet is primary', 'primary' === $net('v4', '192.0.2.50', [$scopeRow])['kind']);
$t->check('network column: an address in a scope is the scope, by name', ['kind' => 'scope', 'name' => 'lab-a-net'] === $net('v4', '172.18.0.50', [$scopeRow]));
$t->check('network column: a disabled scope in the list still names its rows', 'scope' === $net('v4', '172.18.0.50', [$scopeRow + ['enabled' => false]])['kind']);
$t->check('network column: a deleted scope leaves none, not primary', 'none' === $net('v4', '172.18.0.50', [])['kind']);
$t->check('network column: a v6 row has no network', 'v6' === $net('v6', 'fd00::150', [$scopeRow])['kind']);
$t->check('just outside the scope range is fine on isc', '' === $sv(['address' => '172.18.0.201'], $isc) && '' === $sv(['address' => '172.18.0.99'], $isc));
$t->check('a scope with no router refuses no router address', '' === $sv(['address' => '172.18.0.1'], null, [['router' => ''] + $scopeRow]));
$t->check('the primary rules are unchanged beside a scope', 'router_address' === $sv(['address' => '192.0.2.1']) && '' === $sv(['address' => '192.0.2.50']));
$nosub = $config(['NET_fog_server_ip' => '', 'NET_subnet_mask' => '', 'NET_interface' => 'nope']);
$t->check('with no known subnet the address is subnet_unknown', 'subnet_unknown' === $code([], $nosub));
$ifc = [['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => [], 'fog' => true]];
$t->check(
    'the subnet falls back to the FOG interface, as NetworkSettings does',
    [] === N::validate($row(), $config(['NET_fog_server_ip' => '', 'NET_subnet_mask' => '']), [], $ifc)['errors']
);
$t->check('a /31 has no network or broadcast address', '' === $code(['address' => '192.0.2.8'], $config(['NET_fog_server_ip' => '192.0.2.9', 'NET_subnet_mask' => '255.255.255.254', 'DHCP_router' => '']))
    && '' === $code(['address' => '192.0.2.9'], $config(['NET_fog_server_ip' => '192.0.2.8', 'NET_subnet_mask' => '255.255.255.254', 'DHCP_router' => ''])));

// ---- B2: suggestV4(), what Reserve on a lease prefills -------------------
// Subnet 192.0.2.0/24: .0 network, .1 router, .10 server, pool .100-.200.
// The memo check passes .201 as taken on the second call: a hit is not rescanned.
$t->check('a pool address on dnsmasq is prefilled as it is', '192.0.2.150' === N::suggestV4('192.0.2.150', $config(), [], []));
$t->check('a pool address on kea is prefilled as it is', '192.0.2.150' === N::suggestV4('192.0.2.150', $config(['DHCP_engine' => 'kea']), [], []));
$t->check('an address outside the pool on isc is prefilled as it is', '192.0.2.50' === N::suggestV4('192.0.2.50', $isc, [], []));
$t->check('a pool address on isc gets the first free address after the pool', '192.0.2.201' === N::suggestV4('192.0.2.150', $isc, [], []));
$t->check('the pick passes validate() on isc', '' === $code(['address' => N::suggestV4('192.0.2.150', $isc, [], [])], $isc));
$t->check(
    'an address held by a reservation or a lease is skipped',
    '192.0.2.203' === N::suggestV4('192.0.2.150', $isc, [], ['192.0.2.201', '192.0.2.202'])
);
$high = $isc;
$high['DHCP_range_end'] = '192.0.2.254';
$t->check(
    'with nothing free after the pool, the nearest free address before it (not the router at .1)',
    '192.0.2.99' === N::suggestV4('192.0.2.150', $high, [], [])
);
$full = $isc;
$full['DHCP_range_start'] = '192.0.2.2';
$full['DHCP_range_end'] = '192.0.2.254';
// Outside .2-.254 are only the network, the router and the broadcast address.
$t->check(
    'with no free address the lease address stays, so the save names the rule',
    '192.0.2.150' === N::suggestV4('192.0.2.150', $full, [], [])
);
$memo = [];
N::suggestV4('192.0.2.150', $isc, [], [], $memo);
$t->check(
    'the memo keeps one pick per subnet, reused for the next pool lease',
    1 === count($memo) && '192.0.2.201' === N::suggestV4('192.0.2.160', $isc, [], ['192.0.2.201'], $memo)
);
$t->check('a lease that is not IPv4 text is prefilled as it is', 'nope' === N::suggestV4('nope', $isc, [], []));

// ---- C: the IPv6 address -----------------------------------------------
$c6 = function (array $over, ?array $cfg = null, array $others = []) use ($v) {
    return $v(['family' => 'v6', 'client' => '00:01:02:03:04'] + $over, $cfg, $others)['errors'];
};
$r = $v(['family' => 'v6', 'client' => '00:01:02:03:04', 'address' => 'FD00:0:0:0:0:0:0:150']);
$t->check('a v6 address is stored in canonical lowercase form', [] === $err($r) && 'fd00::150' === $r['values']['address']);
$t->check('a v4 address is not a v6 address', 'invalid' === ($c6(['address' => '192.0.2.50'])['address'] ?? ''));
$t->check('an IPv4-mapped v6 address is invalid', 'invalid' === ($c6(['address' => '::ffff:192.0.2.1'])['address'] ?? ''));
$t->check('isc has no v6 reservations: the family is v6_engine', 'v6_engine' === ($c6(['address' => 'fd00::150'], $isc)['family'] ?? ''));
$t->check(
    'without a DHCPv6 range the family is v6_no_pool',
    'v6_no_pool' === ($c6(['address' => 'fd00::150'], $config(['DHCP6_range_start' => '', 'DHCP6_range_end' => '']))['family'] ?? '')
);
$t->check(
    'with only one end of the range the family is v6_no_pool',
    'v6_no_pool' === ($c6(['address' => 'fd00::150'], $config(['DHCP6_range_end' => '']))['family'] ?? '')
);
$t->check('an address in the /64 of the range passes, even outside the range itself', [] === $c6(['address' => 'fd00::5']));
$t->check('an address outside the /64 of the range is outside_subnet', 'outside_subnet' === ($c6(['address' => 'fd01::150'])['address'] ?? ''));
$t->check('kea takes v6 reservations too', [] === $c6(['address' => 'fd00::150'], $config(['DHCP_engine' => 'kea'])));

// ---- D: hostname, duplicates, where nothing can be reserved ---------------
$head0 = "# FOG DHCP reservations. Written by FOGNetworkServices. Do not edit.\n";
$h = function ($name) use ($v) {
    return $v(['hostname' => $name]);
};
$t->check('an empty hostname is fine, and stays empty', [] === $err($h('')) && '' === $h('')['values']['hostname']);
$t->check('a hostname without the key is fine', [] === $err(N::validate(['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50'], $config(), [])));
$t->check('a hostname in upper case is lowered', 'pc-01' === $h('PC-01')['values']['hostname']);
$t->check('a hostname of one character passes', [] === $err($h('a')));
$t->check('a hostname of 63 characters passes', [] === $err($h(str_repeat('a', 63))));
// dnsmasq reads a bare dhcp-host field as a keyword or a lease time.
foreach (['ignore', 'IGNORE', 'infinite', '600', '10m', '1host'] as $name) {
    $t->check('hostname ' . json_encode($name) . ' is invalid (dnsmasq would read it as a keyword or a lease time)', 'invalid' === ($err($h($name))['hostname'] ?? ''));
    $t->check('render() writes no line for the hostname ' . json_encode($name), $head0 === N::render([['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => strtolower($name)]]));
}
foreach ([str_repeat('a', 64), '-pc', 'pc-', 'pc_01', 'pc.example', 'pc 01', "pc\n", 'pc;x', 'pc=1', '-'] as $name) {
    $t->check('hostname ' . json_encode($name) . ' is invalid', 'invalid' === ($err($h($name))['hostname'] ?? ''));
}
$t->check('a hostname that is an array is invalid', 'invalid' === ($err($v(['hostname' => ['a']]))['hostname'] ?? ''));
$others = [['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.77']];
$t->check('the same client in another row is dup_client', 'dup_client' === ($v([], null, $others)['errors']['client'] ?? ''));
$t->check('the same client in another row is dup_client when the new text is upper case', 'dup_client' === ($v(['client' => 'AA-BB-CC-DD-EE-01'], null, $others)['errors']['client'] ?? ''));
$others = [['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.50']];
$t->check('the same address in another row is dup_address', 'dup_address' === ($v([], null, $others)['errors']['address'] ?? ''));
$others = [['family' => 'v6', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50']];
$t->check('a row of the other family is not a duplicate', [] === $err($v([], null, $others)));
$others = [['family' => 'v6', 'client' => '00:01:02:03:04', 'address' => 'fd00::150']];
$t->check('the same v6 address is dup_address', 'dup_address' === ($c6(['address' => 'FD00::150'], null, $others)['address'] ?? ''));
$t->check('the same DUID is dup_client', 'dup_client' === ($c6(['address' => 'fd00::151'], null, $others)['client'] ?? ''));
$t->check(
    'a bad address is not also called a duplicate',
    'invalid' === ($v(['address' => 'x'], null, [['family' => 'v4', 'client' => 'zz', 'address' => 'x']])['errors']['address'] ?? '')
);
$t->check('DHCP not managed refuses everything, with its code', ['DHCP_enabled' => 'dhcp_not_managed'] === $err($v([], $config(['DHCP_enabled' => ''])))
    && [] === $v([], $config(['DHCP_enabled' => '']))['values']);
$t->check('an unknown engine refuses everything', ['DHCP_engine' => 'engine_unknown'] === $err($v([], $config(['DHCP_engine' => 'bind']))));
$t->check('dnsmasq in proxy mode refuses everything', ['DHCP_proxy' => 'proxy_mode'] === $err($v([], $config(['DHCP_proxy' => 'yes']))));
$t->check('and v6 too', ['DHCP_proxy' => 'proxy_mode'] === $err($v(['family' => 'v6', 'client' => '00:01:02', 'address' => 'fd00::150'], $config(['DHCP_proxy' => 'yes']))));
$t->check('the proxy flag does not matter to kea', [] === $err($v([], $config(['DHCP_engine' => 'kea', 'DHCP_proxy' => 'yes']))));
$t->check('unavailable() is empty on a server that can reserve', [] === N::unavailable($config()));
$t->check(
    'several errors are all reported, each under its field',
    ['client' => 'invalid', 'address' => 'invalid', 'hostname' => 'invalid'] === $err($v(['client' => 'x', 'address' => 'y', 'hostname' => '-']))
);

// ---- E: render() -----------------------------------------------------------
$head = "# FOG DHCP reservations. Written by FOGNetworkServices. Do not edit.\n";
$t->check('no rows render the header line alone', $head === N::render([]));
$rows = [
    ['family' => 'v6', 'client' => '00:01:02:03:04', 'address' => 'fd00::200', 'hostname' => ''],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:03', 'address' => '192.0.2.9', 'hostname' => 'pc-3'],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:02', 'address' => '192.0.2.100', 'hostname' => ''],
    ['family' => 'v6', 'client' => '00:01:02:03:05', 'address' => 'fd00::20', 'hostname' => 'srv'],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '10.0.0.5', 'hostname' => 'a'],
];
$expect = $head
    . "v4 aa:bb:cc:dd:ee:01 10.0.0.5 a\n"
    . "v4 aa:bb:cc:dd:ee:03 192.0.2.9 pc-3\n"
    . "v4 aa:bb:cc:dd:ee:02 192.0.2.100 -\n"
    . "v6 00:01:02:03:05 fd00::20 srv\n"
    . "v6 00:01:02:03:04 fd00::200 -\n";
$t->check('the file text is byte exact: v4 then v6, each by address as a number, "-" for no hostname', $expect === N::render($rows));
$t->check('the same set in any order gives the same bytes', $expect === N::render(array_reverse($rows)));
$t->check('the file ends in one line break and has no trailing space', "\n" === substr(N::render($rows), -1) && 1 !==preg_match('/ \n/', N::render($rows)));
$t->check(
    'every line matches the shell contract',
    (function () use ($rows) {
        foreach (explode("\n", rtrim(N::render($rows), "\n")) as $i => $line) {
            if (0 === $i) {
                continue;
            }
            if (1 !== preg_match('/^(v4 ([0-9a-f]{2}:){5}[0-9a-f]{2} [0-9.]+|v6 ([0-9a-f]{2}:){2,129}[0-9a-f]{2} [0-9a-f:]+) ([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?|-)$/D', $line)) {
                return false;
            }
        }
        return true;
    })()
);
$bad = [
    ['family' => 'v4', 'client' => "aa:bb:cc:dd:ee:01\nv4 aa:bb:cc:dd:ee:09", 'address' => '192.0.2.50', 'hostname' => ''],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => "192.0.2.50\n", 'hostname' => ''],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => "x\ndhcp-script=/bin/sh"],
    ['family' => 'v4', 'client' => 'AA:BB:CC:DD:EE:01', 'address' => '192.0.2.50', 'hostname' => 'x'],
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.050', 'hostname' => 'x'],
    ['family' => 'v6', 'client' => '00:01:02', 'address' => 'FD00::1', 'hostname' => 'x'],
    ['family' => 'v7', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '192.0.2.50', 'hostname' => 'x'],
];
$t->check('the second wall: a field that fails the contract writes no line at all', $head === N::render($bad));

// A server with two addresses holds 10.0.1.255 in both 10.0.0.0/16 and
// 10.0.1.0/24. It is the broadcast address of the /24, so it is refused even
// though the /16, listed first, holds it as an ordinary address.
$multiCfg = [
    'NET_interface' => 'eth0', 'NET_fog_server_ip' => '10.0.1.5', 'NET_subnet_mask' => '',
    'DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'DHCP_proxy' => '', 'DHCP_router' => '',
    'DHCP_range_start' => '10.0.2.100', 'DHCP_range_end' => '10.0.2.200',
];
$multiIfs = [['name' => 'eth0', 'ipv4' => ['10.0.0.5/16', '10.0.1.5/24'], 'ipv6' => []]];
$multi = N::validate(
    ['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '10.0.1.255', 'hostname' => 'x'],
    $multiCfg,
    [],
    $multiIfs,
    []
);
$t->check('a broadcast address of any subnet that holds the address is refused, not only the first', 'broadcast_address' === ($multi['errors']['address'] ?? null));

// ---- E: an IPv6 address in an IPv6 scope (#2313) -------------------------------
$scope6 = ['id' => 7, 'name' => 'branch-six', 'family' => 'v6', 'network' => '2001:db8:50::', 'prefix' => 64,
    'rangeStart' => '2001:db8:50::100', 'rangeEnd' => '2001:db8:50::200', 'router' => ''];
$if6 = [
    ['name' => 'eth0', 'mac' => '', 'up' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => ['fd00::1/64', 'fe80::1/64'], 'fog' => true],
    ['name' => 'eth0.20', 'mac' => '', 'up' => true, 'ipv4' => [], 'ipv6' => ['2001:db8:50::1/64'], 'fog' => false],
];
$r6 = function (array $over, ?array $scopes = null, ?array $cfg = null) use ($config, $scope6, $if6) {
    return N::validate(
        $over + ['family' => 'v6', 'client' => '00:01:02:03:04', 'address' => 'fd00::5', 'hostname' => ''],
        null === $cfg ? $config() : $cfg,
        [],
        $if6,
        null === $scopes ? [$scope6] : $scopes
    );
};
$a6 = function (array $over, ?array $scopes = null, ?array $cfg = null) use ($r6) {
    return $r6($over, $scopes, $cfg)['errors']['address'] ?? '';
};
$t->check('an address in the /64 of an IPv6 scope passes', [] === $r6(['address' => '2001:db8:50::77'])['errors']);
$t->check('the address is stored in canonical form', '2001:db8:50::77' === $r6(['address' => '2001:0DB8:50:0:0:0:0:77'])['values']['address']);
$t->check('an address in the /64 of an IPv6 scope, outside its range, passes', [] === $r6(['address' => '2001:db8:50::ffff'])['errors']);
$t->check('an address in the pool /64 still passes beside a scope', '' === $a6(['address' => 'fd00::5']));
$t->check('an address in no /64 is outside_subnet, with the primary /64 in the detail', 'outside_subnet' === $a6(['address' => '2001:db8:99::5']) && ['subnet' => 'fd00::/64'] === $r6(['address' => '2001:db8:99::5'])['detail']);
$t->check('a scope address is outside_subnet when no scope is passed', 'outside_subnet' === $a6(['address' => '2001:db8:50::77'], []));
$t->check('the network address of the scope /64 is network_address', 'network_address' === $a6(['address' => '2001:db8:50::']));
$t->check('an address this server holds in the scope /64 is server_address', 'server_address' === $a6(['address' => '2001:db8:50::1']));
$t->check('the server address is compared in canonical form', 'server_address' === $a6(['address' => '2001:DB8:50:0:0:0:0:1']));
$t->check('another IPv6 scope is not the first: the second /64 passes too', '' === $a6(['address' => '2001:db8:51::9'], [$scope6, ['id' => 8, 'name' => 'two', 'family' => 'v6', 'network' => '2001:db8:51::', 'prefix' => 64]]));
$t->check('an IPv4 scope row does not hold an IPv6 address', 'outside_subnet' === $a6(['address' => '2001:db8:50::77'], [['id' => 2, 'name' => 'v4', 'network' => '10.0.0.0', 'prefix' => 24]]));
$t->check('ISC still refuses an IPv6 reservation in a scope: v6_engine on the family', 'v6_engine' === ($r6(['address' => '2001:db8:50::77'], null, $config(['DHCP_engine' => 'isc']))['errors']['family'] ?? ''));
$t->check('no DHCPv6 range still refuses it: v6_no_pool on the family', 'v6_no_pool' === ($r6(['address' => '2001:db8:50::77'], null, $config(['DHCP6_range_start' => '', 'DHCP6_range_end' => '']))['errors']['family'] ?? ''));
$t->check('an IPv4 address is still checked as IPv4 beside an IPv6 scope', 'outside_subnet' === (N::validate(['family' => 'v4', 'client' => 'aa:bb:cc:dd:ee:01', 'address' => '172.18.0.50'], $config(), [], [], [$scope6])['errors']['address'] ?? ''));
$t->check('network column: an IPv6 address in an IPv6 scope names the scope', ['kind' => 'scope', 'name' => 'branch-six'] === N::networkOf('v6', '2001:db8:50::77', [$scope6], []));
$t->check('network column: a disabled IPv6 scope still names its rows', 'scope' === N::networkOf('v6', '2001:db8:50::77', [$scope6 + ['enabled' => false]], [])['kind']);
$t->check('network column: an IPv6 address in no scope has no network', 'v6' === N::networkOf('v6', 'fd00::5', [$scope6], [])['kind']);
$t->check('network column: an IPv6 address after its scope was deleted has no network', 'v6' === N::networkOf('v6', '2001:db8:50::77', [], [])['kind']);

$t->finish();
