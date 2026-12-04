<?php
/**
 * NetworkReservations::groupPlan(): the rows of "Reserve a group".
 *
 * #2267 slice 4. The page's preview and the commit both call this pure
 * function, so what it marks "add" is what the commit tries to write. Pinned:
 *
 *   A  each verdict: add, reserved, conflict, nolease
 *   B  the order of the rows, and that a row sees the "add" rows above it
 *   C  a MAC that two hosts share, and a MAC that one host lists twice
 *   D  a lease outside every scope, and an IPv6 lease, which is ignored
 *
 * Usage: php tests/network-reservations-groupplan.test.php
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

$config = [
    'NET_interface' => 'eth0',
    'NET_fog_server_ip' => '192.0.2.10',
    'NET_subnet_mask' => '255.255.255.0',
    'DHCP_enabled' => 'yes',
    'DHCP_engine' => 'dnsmasq',
    'DHCP_proxy' => '',
    'DHCP_router' => '192.0.2.1',
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200',
];
$host = function ($id, $name, array $macs) {
    return ['id' => $id, 'name' => $name, 'macs' => $macs];
};
$lease = function ($mac, $address, $family = 'v4') {
    return ['family' => $family, 'mac' => $mac, 'address' => $address];
};
$plan = function (array $hosts, array $leases, array $stored = []) use ($config) {
    return N::groupPlan($hosts, $leases, $stored, $config, [], []);
};
$verdicts = function (array $rows) {
    return array_column($rows, 'verdict');
};
$m1 = 'aa:bb:cc:dd:ee:01';
$m2 = 'aa:bb:cc:dd:ee:02';
$m3 = 'aa:bb:cc:dd:ee:03';

// ---- A: each verdict -----------------------------------------------------
$r = $plan([$host(1, 'PC-01', [$m1])], [$lease($m1, '192.0.2.50')]);
$t->check('a host with a lease that passes is "add"', ['add'] === $verdicts($r));
$t->check(
    'the row carries the lease address, the address it would reserve, and the lowercase host name it would reserve',
    '192.0.2.50' === $r[0]['lease'] && '192.0.2.50' === $r[0]['address'] && 'pc-01' === $r[0]['hostname'] && $m1 === $r[0]['mac'] && 1 === $r[0]['hostID']
);
$r = $plan([$host(1, 'PC-01', [$m1])], []);
$t->check('a host with no lease is "nolease", and proposes nothing', ['nolease'] === $verdicts($r) && '' === $r[0]['lease'] && '' === $r[0]['hostname']);
$r = $plan(
    [$host(1, 'PC-01', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [['family' => 'v4', 'client' => $m1, 'address' => '192.0.2.50']]
);
$t->check('the same client with the same address already stored is "reserved"', ['reserved'] === $verdicts($r));
$r = $plan(
    [$host(1, 'PC-01', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [['family' => 'v4', 'client' => $m1, 'address' => '192.0.2.77', 'hostname' => 'old-name']]
);
$t->check(
    'a client already reserved at another address is "reserved", and shows the stored address and hostname, not the lease or the FOG name',
    ['reserved'] === $verdicts($r) && '192.0.2.77' === $r[0]['address'] && 'old-name' === $r[0]['hostname']
    && '192.0.2.50' === $r[0]['lease'] && [] === $r[0]['errors']
);
$r = $plan([$host(1, 'PC-01', [$m1])], [], [['family' => 'v4', 'client' => $m1, 'address' => '192.0.2.77']]);
$t->check('a client already reserved and with no lease is "reserved" too', ['reserved'] === $verdicts($r) && '192.0.2.77' === $r[0]['address']);
$r = $plan([$host(1, 'PC-01', [$m1])], [$lease($m1, '192.0.2.50')], [['family' => 'v6', 'client' => $m1, 'address' => 'fd00::5']]);
$t->check('a stored IPv6 row of the same text does not make an IPv4 row "reserved"', ['add'] === $verdicts($r));
$r = $plan(
    [$host(1, 'PC-01', [$m1])],
    [$lease($m1, '192.0.2.50')],
    [['family' => 'v4', 'client' => $m2, 'address' => '192.0.2.50']]
);
$t->check('an address another client holds is a "conflict" with dup_address', ['conflict'] === $verdicts($r) && 'dup_address' === ($r[0]['errors']['address'] ?? ''));
$r = $plan([$host(1, 'PC-01', [$m1])], [$lease($m1, '192.0.2.150')]);
$t->check('an address in the dnsmasq pool is fine: the pool rule is ISC only, and the address is the lease', ['add'] === $verdicts($r) && '192.0.2.150' === $r[0]['address']);
$iscConfig = ['DHCP_engine' => 'isc'] + $config;
// ISC: the host stays where it is. A lease inside the pool cannot be a
// reservation on ISC, so the row is a conflict with that reason, and no
// other address is proposed: the group never moves a host.
$isc = N::groupPlan(
    [$host(1, 'a-pc', [$m1]), $host(2, 'b-pc', [$m2])],
    [$lease($m1, '192.0.2.150'), $lease($m2, '192.0.2.151')],
    [],
    $iscConfig,
    [],
    []
);
$t->check(
    'on ISC a lease inside the pool is a "conflict" with in_pool_isc, and no other address is proposed',
    ['conflict', 'conflict'] === $verdicts($isc)
    && 'in_pool_isc' === ($isc[0]['errors']['address'] ?? '')
    && ['192.0.2.150', '192.0.2.151'] === array_column($isc, 'address')
    && ['192.0.2.150', '192.0.2.151'] === array_column($isc, 'lease')
);
$isc = N::groupPlan([$host(1, 'a-pc', [$m1])], [$lease($m1, '192.0.2.50')], [], $iscConfig, [], []);
$t->check('on ISC a lease outside the pool is "add" at that address', ['add'] === $verdicts($isc) && '192.0.2.50' === $isc[0]['address']);
$r = $plan([$host(1, 'PC_01', [$m1])], [$lease($m1, '192.0.2.50')]);
$t->check('a host name validate() refuses is a "conflict" on hostname', ['conflict'] === $verdicts($r) && 'invalid' === ($r[0]['errors']['hostname'] ?? ''));
$r = $plan([$host(1, 'PC-01', ['not-a-mac'])], [$lease($m1, '192.0.2.50')]);
$t->check('a host MAC that is not a MAC is a "conflict" on client', ['conflict'] === $verdicts($r) && 'invalid' === ($r[0]['errors']['client'] ?? ''));
$r = $plan([$host(1, 'PC-01', ['AA-BB-CC-DD-EE-01'])], [$lease($m1, '192.0.2.50')]);
$t->check('a MAC in capitals with dashes matches its lease and is shown in canonical form', ['add'] === $verdicts($r) && $m1 === $r[0]['mac']);
$r = $plan([], [$lease($m1, '192.0.2.50')]);
$t->check('a group with no hosts has no rows', [] === $r);

// ---- B: order, and the rows above ----------------------------------------
$hosts = [$host(3, 'pc-b', [$m3]), $host(2, 'PC-A', [$m2, $m1]), $host(1, 'pc-a', [])];
$r = $plan($hosts, [$lease($m1, '192.0.2.51'), $lease($m2, '192.0.2.52'), $lease($m3, '192.0.2.53')]);
$t->check(
    'rows are in host name order (not case sensitive), then host id, then MAC, whatever order they came in',
    [$m1, $m2, $m3] === array_column($r, 'mac') && [2, 2, 3] === array_column($r, 'hostID')
);
$t->check('a host with no MAC makes no row', 3 === count($r));
$same = $plan(array_reverse($hosts), [$lease($m3, '192.0.2.53'), $lease($m2, '192.0.2.52'), $lease($m1, '192.0.2.51')]);
$t->check('the same input in another order gives the same rows', $r === $same);
$r = $plan(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.50')]
);
$t->check(
    'two clients with one lease address: the first is "add", the second sees it and is a "conflict" with dup_address',
    ['add', 'conflict'] === $verdicts($r) && 'dup_address' === ($r[1]['errors']['address'] ?? '')
);
$r = $plan(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.50')],
    [['family' => 'v4', 'client' => $m1, 'address' => '192.0.2.50']]
);
$t->check('a stored row makes the first "reserved", and then the second is a "conflict"', ['reserved', 'conflict'] === $verdicts($r));
$r = $plan(
    [$host(1, 'a_pc', [$m1]), $host(2, 'b-pc', [$m2])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.50')]
);
$t->check('a conflict row does not hold its address: a later row with that address is still "add"', ['conflict', 'add'] === $verdicts($r));
$r = $plan(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m2]), $host(3, 'pc-c', [$m3])],
    [$lease($m1, '192.0.2.50'), $lease($m2, '192.0.2.51'), $lease($m3, '192.0.2.52')],
    [['family' => 'v6', 'client' => 'aa:bb:cc:dd:ee:01:02:03', 'address' => '192.0.2.50']]
);
$t->check('a stored IPv6 row never counts against an IPv4 row', ['add', 'add', 'add'] === $verdicts($r));

// ---- C: a MAC in two hosts, a MAC twice in one host -------------------------
$r = $plan(
    [$host(1, 'pc-a', [$m1]), $host(2, 'pc-b', [$m1])],
    [$lease($m1, '192.0.2.50')]
);
$t->check(
    'a MAC in two hosts: the first host gets "add", the second a "conflict" with dup_client',
    ['add', 'conflict'] === $verdicts($r) && 'dup_client' === ($r[1]['errors']['client'] ?? '')
);
$r = $plan([$host(1, 'pc-a', [$m1, $m1])], [$lease($m1, '192.0.2.50')]);
$t->check(
    'a MAC twice in one host: one "add", then one "conflict", so it is added once',
    ['add', 'conflict'] === $verdicts($r) && 'dup_client' === ($r[1]['errors']['client'] ?? '')
);
$r = $plan([$host(1, 'pc-a', [$m1])], [$lease($m1, '192.0.2.50'), $lease($m1, '192.0.2.60')]);
$t->check('two leases for one MAC: the first listed is the current one', '192.0.2.50' === $r[0]['lease']);

// ---- D: outside every scope, and IPv6 -----------------------------------
$r = $plan([$host(1, 'pc-a', [$m1])], [$lease($m1, '198.51.100.7')]);
$t->check(
    'a lease outside the subnet and every scope is a "conflict" with outside_subnet, and the detail names the subnet',
    ['conflict'] === $verdicts($r) && 'outside_subnet' === ($r[0]['errors']['address'] ?? '') && isset($r[0]['detail']['subnet'])
);
$scope = ['id' => 4, 'name' => 'branch', 'network' => '198.51.100.0', 'prefix' => 24, 'rangeStart' => '198.51.100.100', 'rangeEnd' => '198.51.100.200', 'router' => '198.51.100.1'];
$r = N::groupPlan([$host(1, 'pc-a', [$m1])], [$lease($m1, '198.51.100.7')], [], $config, [], [$scope]);
$t->check('the same lease inside an enabled scope is "add"', ['add'] === $verdicts($r));
$r = $plan([$host(1, 'pc-a', [$m1])], [$lease($m1, 'fd00::50', 'v6')]);
$t->check('a host whose only lease is IPv6 is "nolease"', ['nolease'] === $verdicts($r));
$r = $plan([$host(1, 'pc-a', [$m1])], [$lease($m1, 'fd00::50', 'v6'), $lease($m1, '192.0.2.50')]);
$t->check('an IPv6 lease listed before the IPv4 one is skipped, and the IPv4 one is used', ['add'] === $verdicts($r) && '192.0.2.50' === $r[0]['lease']);
$r = N::groupPlan([$host(1, 'pc-a', [$m1])], [$lease($m1, '192.0.2.50')], [], ['DHCP_enabled' => 'no'] + $config, [], []);
$t->check('on a server where nothing can be reserved the row is a "conflict", never "add"', ['conflict'] === $verdicts($r));

$t->finish();
