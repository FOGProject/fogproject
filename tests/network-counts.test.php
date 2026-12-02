<?php
/**
 * The per-network counts of the DHCP Scopes page.
 *
 * #2313 phase 6. NetworkCounts::count() is a pure function, so every branch
 * runs here with plain arrays: IPv4 and IPv6 rows, the Primary row, an
 * address that two networks hold, an empty or invalid hostIP, an IPv4-mapped
 * IPv6 address, and a host outside every network.
 *
 * Usage: php tests/network-counts.test.php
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

use FOG\Net\NetworkCounts as C;
use FOG\Net\NetworkScopes as N;
use FOG\Net\NetworkSettings as S;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkScopes.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkCounts.php';

$t = new FogChecks();

$nets = [
    // The Primary rows come first, as on the page.
    ['key' => 'p4', 'network' => '10.0.0.0', 'prefix' => 24,
        'rangeStart' => '10.0.0.100', 'rangeEnd' => '10.0.0.199'],
    ['key' => 'p6', 'network' => '2001:db8:1::', 'prefix' => 64,
        'rangeStart' => '2001:db8:1::100', 'rangeEnd' => '2001:db8:1::1ff'],
    ['key' => 's4', 'network' => '10.0.1.0', 'prefix' => 24,
        'rangeStart' => '10.0.1.10', 'rangeEnd' => '10.0.1.19'],
    // Overlaps s4 on purpose: 10.0.1.128/25 is inside 10.0.1.0/24.
    ['key' => 's4b', 'network' => '10.0.1.128', 'prefix' => 25,
        'rangeStart' => '10.0.1.130', 'rangeEnd' => '10.0.1.140'],
    ['key' => 's6', 'network' => '2001:db8:2::', 'prefix' => 64,
        'rangeStart' => '2001:db8:2::10', 'rangeEnd' => '2001:db8:2::1f'],
    ['key' => 'norange', 'network' => '192.168.5.0', 'prefix' => 24],
];

$hosts = [
    1 => '10.0.0.5',
    2 => '10.0.0.6',
    3 => '10.0.1.20',
    4 => '10.0.1.200',       // in s4 and s4b: counts once, in s4
    5 => '2001:db8:1::5',
    6 => '2001:db8:2::77',
    7 => '::ffff:10.0.0.9',  // IPv4-mapped: the IPv4 address it wraps
    8 => '',                 // no address
    9 => 'not-an-ip',        // text that is no address
    10 => '172.31.9.9',      // outside every network
    11 => ' 192.168.5.4 ',   // padded, still counts
];
$tasks = [1, 1, 3, 5, 8, 10, 99, 7];
$leases4 = ['10.0.0.100', '10.0.0.100', '10.0.0.150', '10.0.0.10', '10.0.1.15',
    '10.0.1.135', '10.0.1.250', '172.31.9.9', 'junk'];
$leases6 = ['2001:db8:1::150', '2001:db8:2::11', '2001:db8:2::99', 'fe80::1'];

$r = C::count($hosts, $tasks, $leases4, $leases6, $nets);

$t->check('every network has a row, in key order of input', ['p4', 'p6', 's4', 's4b', 's6', 'norange'] === array_keys($r));
$t->check('Primary IPv4 hosts: two direct and the mapped one', 3 === $r['p4']['hosts']);
$t->check('Primary IPv6 hosts', 1 === $r['p6']['hosts']);
$t->check('an address in two networks counts in the first only (s4 not s4b)', 2 === $r['s4']['hosts'] && 0 === $r['s4b']['hosts']);
$t->check('IPv6 scope hosts', 1 === $r['s6']['hosts']);
$t->check('a padded address counts', 1 === $r['norange']['hosts']);
$t->check('the sum of hosts is 8: eleven less empty, invalid and outside', 8 === array_sum(array_column($r, 'hosts')));
$t->check('tasks follow the host: host 1 twice, host 7 once', 3 === $r['p4']['tasks']);
$t->check('a task of an IPv6 host', 1 === $r['p6']['tasks']);
$t->check('a task of a host in s4', 1 === $r['s4']['tasks']);
$t->check('tasks of an unaddressed, outside or unknown host count nowhere', 5 === array_sum(array_column($r, 'tasks')));
$t->check('Primary IPv4 leases count each lease row', 4 === $r['p4']['leases']);
$t->check('Primary IPv4 pool counts distinct addresses in the range', 2 === $r['p4']['pool']);
$t->check('Primary IPv4 pool size is the range size', 100 === $r['p4']['size']);
$t->check('Primary IPv4 percent', 2 === $r['p4']['percent']);
$t->check('a lease outside the range counts as a lease, not in the pool', 4 === $r['p4']['leases'] && 2 === $r['p4']['pool']);
$t->check('s4 holds the three leases of its /24 and pools the one in range', 3 === $r['s4']['leases'] && 1 === $r['s4']['pool']);
$t->check('s4b gets none of the overlapping leases', 0 === $r['s4b']['leases'] && 0 === $r['s4b']['pool']);
$t->check('IPv6 pool is a count with no size and no percent', 1 === $r['p6']['pool'] && null === $r['p6']['size'] && null === $r['p6']['percent']);
$t->check('IPv6 scope leases: the in-range and the out-of-range one', 2 === $r['s6']['leases'] && 1 === $r['s6']['pool']);
$t->check('the lease total is 10 of 13 addresses: outside, junk and link-local count nowhere', 10 === array_sum(array_column($r, 'leases')));
$t->check('a row with no range has a null pool', null === $r['norange']['pool'] && null === $r['norange']['percent']);
$t->check('a tiny nonzero use shows at least 1 percent', 1 === C::count([], [], ['10.0.0.100'], [], [
    ['key' => 'x', 'network' => '10.0.0.0', 'prefix' => 8, 'rangeStart' => '10.0.0.1', 'rangeEnd' => '10.255.255.254'],
])['x']['percent']);
$t->check(
    'a reversed range has no pool',
    null === C::count([], [], [], [], [
        ['key' => 'x', 'network' => '10.0.0.0', 'prefix' => 24, 'rangeStart' => '10.0.0.9', 'rangeEnd' => '10.0.0.1'],
    ])['x']['pool']
);
$t->check('no data gives zero rows, not an error', 0 === C::count([], [], [], [], $nets)['p4']['hosts']);
$t->check('no networks gives no rows', [] === C::count($hosts, $tasks, $leases4, $leases6, []));

// ---- A hostIP that varchar(25) may have cut short ----------------------------
$net6 = [['key' => 'a', 'network' => '2001:db8:1::', 'prefix' => 64]];
$h24 = '2001:db8:1::aaaa:bbbb:cc';
$h25 = '2001:db8:1::aaaa:bbbb:ccc';
$t->check('the test addresses are 24 and 25 characters', 24 === strlen($h24) && 25 === strlen($h25));
$t->check('an IPv6 hostIP of 24 characters counts', 1 === C::count([1 => $h24], [], [], [], $net6)['a']['hosts']);
$t->check('an IPv6 hostIP of 25 characters may be cut, so it counts nowhere', 0 === C::count([1 => $h25], [], [], [], $net6)['a']['hosts']);
$t->check(
    'a longer one counts nowhere, and its task goes with it',
    0 === C::count([1 => $h25 . 'dd'], [1], [], [], $net6)['a']['hosts']
    && 0 === C::count([1 => $h25 . 'dd'], [1], [], [], $net6)['a']['tasks']
);
$t->check(
    'an IPv4 hostIP is never cut by the 25-character rule (padded to 25 still counts)',
    1 === C::count([1 => '10.0.0.5' . str_repeat(' ', 17)], [], [], [], [['key' => 'a', 'network' => '10.0.0.0', 'prefix' => 24]])['a']['hosts']
);

// ---- The one binary reader both functions use ---------------------------------
$t->check(
    'addressBinary unwraps an IPv4-mapped address, keeps IPv6, and refuses junk',
    "\x0a\x00\x00\x09" === N::addressBinary('::ffff:10.0.0.9')
    && 16 === strlen((string)N::addressBinary('2001:db8::1'))
    && null === N::addressBinary('nope')
    && null === N::addressBinary('')
);

// ---- The Primary subnet comes from NetworkSettings::subnets() -----------------
$eth0 = ['name' => 'eth0', 'mac' => '', 'up' => true, 'fog' => true, 'ipv4' => ['192.0.2.10/24'], 'ipv6' => []];
$sub = function (array $config) use ($eth0) {
    return C::primarySubnet4(S::subnets($config, [$eth0]));
};
$t->check(
    'a valid server address and mask give the subnet',
    '198.51.100.0/24' === $sub(['NET_fog_server_ip' => '198.51.100.7', 'NET_subnet_mask' => '255.255.255.0', 'NET_interface' => 'eth0'])
);
$t->check(
    'a missing NET_subnet_mask falls back to the FOG interface address',
    '192.0.2.0/24' === $sub(['NET_fog_server_ip' => '192.0.2.10', 'NET_interface' => 'eth0'])
);
$t->check(
    'a mask that is not contiguous falls back to the FOG interface address too',
    '192.0.2.0/24' === $sub(['NET_fog_server_ip' => '192.0.2.10', 'NET_subnet_mask' => '255.0.255.0', 'NET_interface' => 'eth0'])
);
$t->check('no mask and no interface gives no subnet', '' === $sub(['NET_fog_server_ip' => '192.0.2.10', 'NET_interface' => 'nope']));
$t->check('no subnets gives an empty string', '' === C::primarySubnet4([]));
$t->check(
    'the Primary IPv6 subnet is the /64 of the DHCPv6 range start, and empty without one',
    '2001:db8:1::/64' === C::primarySubnet6(['DHCP6_range_start' => '2001:db8:1::100'])
    && '' === C::primarySubnet6(['DHCP6_range_start' => '']) && '' === C::primarySubnet6([])
);

// ---- networks(): the order and the pool gate ----------------------------------
$cfg = [
    'DHCP_enabled' => 'yes', 'DHCP_range_start' => '10.0.0.100', 'DHCP_range_end' => '10.0.0.199',
    'DHCP6_range_start' => '2001:db8:1::100', 'DHCP6_range_end' => '2001:db8:1::1ff',
];
$subnets = [[ip2long('10.0.0.0'), ip2long('255.255.255.0')]];
$scopes = [
    ['id' => 7, 'network' => '10.0.1.0', 'prefix' => 24, 'rangeStart' => '10.0.1.10', 'rangeEnd' => '10.0.1.19'],
    ['id' => 3, 'network' => '2001:db8:2::', 'prefix' => 64, 'rangeStart' => '2001:db8:2::10', 'rangeEnd' => '2001:db8:2::1f'],
];
$rows = C::networks($cfg, $subnets, $scopes);
$t->check('networks(): Primary IPv4, Primary IPv6, then the scopes in their order', ['primary4', 'primary6', 'scope7', 'scope3'] === array_column($rows, 'key'));
$t->check('networks(): the Primary IPv4 row has the subnet and the DHCP range', '10.0.0.0' === $rows[0]['network'] && 24 === $rows[0]['prefix'] && '10.0.0.100' === $rows[0]['rangeStart'] && '10.0.0.199' === $rows[0]['rangeEnd']);
$t->check('networks(): the Primary IPv6 row is the /64 with its range', '2001:db8:1::' === $rows[1]['network'] && 64 === $rows[1]['prefix'] && '2001:db8:1::100' === $rows[1]['rangeStart']);
$t->check('networks(): a scope row carries its own network and range', '10.0.1.0' === $rows[2]['network'] && '10.0.1.19' === $rows[2]['rangeEnd']);
$gate = function (array $over) use ($cfg, $subnets) {
    return C::networks(array_merge($cfg, $over), $subnets, [])[0];
};
$t->check('gate: DHCP not enabled gives no pool range', !isset($gate(['DHCP_enabled' => 'no'])['rangeStart']));
$t->check('gate: DHCP_enabled missing gives no pool range', !isset(C::networks(['DHCP_range_start' => '10.0.0.1'], $subnets, [])[0]['rangeStart']));
$t->check('gate: a dnsmasq proxy gives no pool range', !isset($gate(['DHCP_engine' => 'dnsmasq', 'DHCP_proxy' => 'yes'])['rangeStart']));
$t->check('gate: dnsmasq serving DHCP (no proxy) keeps the range', '10.0.0.100' === ($gate(['DHCP_engine' => 'DNSMASQ', 'DHCP_proxy' => 'no'])['rangeStart'] ?? ''));
$t->check('gate: kea with the proxy flag set still keeps the range', '10.0.0.100' === ($gate(['DHCP_engine' => 'kea', 'DHCP_proxy' => 'yes'])['rangeStart'] ?? ''));
$t->check('networks(): no subnet and no DHCPv6 range leaves only the scopes', ['scope7', 'scope3'] === array_column(C::networks([], [], $scopes), 'key'));

$t->finish();
