<?php
/**
 * The relay checks of the Routing and Relay page (#2313).
 *
 * RelayDiagnostics is pure, so every check is DRIVEN with fixture text in the
 * layout of /proc/net/route: tab separated, little-endian hex words.
 *
 *   A  routeFor(): a default route only, a specific route beats the default,
 *      no route, a host route, a metric tie, a route that is not up
 *   B  leaseStats(): leases in and out of the subnet, IPv6 ignored, the newest
 *   C  problems() and leaseHint(): one sentence for each cause
 *
 * Usage: php tests/relay-diagnostics.test.php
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

use FOG\Net\RelayDiagnostics as R;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('relay-diagnostics');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * One /proc/net/route line, from readable values.
 *
 * @param string $if     the interface
 * @param string $dest   the destination network
 * @param string $gw     the gateway
 * @param int    $prefix the prefix length
 * @param int    $metric the metric
 * @param int    $flags  the flags; 3 is UP and GATEWAY, 1 is UP
 *
 * @return string the line
 */
function routeLine($if, $dest, $gw, $prefix, $metric = 0, $flags = 3)
{
    $word = function ($ip) {
        return strtoupper(bin2hex(strrev(pack('N', ip2long($ip)))));
    };
    $mask = 0 === $prefix ? 0 : (0xFFFFFFFF << (32 - $prefix)) & 0xFFFFFFFF;
    return implode(
        "\t",
        [$if, $word($dest), $word($gw), sprintf('%04X', $flags), 0, 0, $metric,
            $word(long2ip($mask)), 0, 0, 0]
    );
}
$head = "Iface\tDestination\tGateway \tFlags\tRefCnt\tUse\tMetric\tMask\t\tMTU\tWindow\tIRTT";
$table = function (array $lines) use ($head) {
    return $head . "\n" . implode("\n", $lines) . "\n";
};

// ---- A: the return route -------------------------------------------------
$default = $table([routeLine('eth0', '0.0.0.0', '10.0.0.1', 0)]);
$r = R::routeFor($default, '192.168.50.1');
$t->check(
    'a default route alone answers any address, by its gateway',
    ['iface' => 'eth0', 'gateway' => '10.0.0.1', 'prefix' => 0] === $r
);
$both = $table([
    routeLine('eth0', '0.0.0.0', '10.0.0.1', 0),
    routeLine('eth1', '192.168.50.0', '10.0.1.2', 24),
]);
$r = R::routeFor($both, '192.168.50.1');
$t->check('a specific route beats the default', 'eth1' === ($r['iface'] ?? '') && 24 === ($r['prefix'] ?? 0));
$r = R::routeFor($both, '192.168.51.1');
$t->check('an address outside the specific route takes the default', 'eth0' === ($r['iface'] ?? ''));
$t->check(
    'no route when there is no default and nothing matches',
    null === R::routeFor($table([routeLine('eth1', '192.168.50.0', '10.0.1.2', 24)]), '172.16.0.1')
);
$t->check('an empty table is no route', null === R::routeFor('', '10.0.0.1'));
$hostRoute = $table([
    routeLine('eth0', '0.0.0.0', '10.0.0.1', 0),
    routeLine('eth2', '192.168.50.1', '0.0.0.0', 32),
]);
$r = R::routeFor($hostRoute, '192.168.50.1');
$t->check('a host route wins, and a connected route has no gateway', 'eth2' === ($r['iface'] ?? '') && '' === ($r['gateway'] ?? 'x') && 32 === ($r['prefix'] ?? 0));
$r = R::routeFor($hostRoute, '192.168.50.2');
$t->check('a host route does not match the next address', 'eth0' === ($r['iface'] ?? ''));
$tie = $table([
    routeLine('eth0', '192.168.50.0', '10.0.0.1', 24, 200),
    routeLine('eth1', '192.168.50.0', '10.0.1.1', 24, 100),
]);
$t->check('the lower metric breaks a tie', 'eth1' === (R::routeFor($tie, '192.168.50.9')['iface'] ?? ''));
$down = $table([routeLine('eth1', '192.168.50.0', '10.0.1.1', 24, 0, 2)]);
$t->check('a route that is not up is ignored', null === R::routeFor($down, '192.168.50.9'));
$t->check('text that is no IPv4 address gives no route', null === R::routeFor($default, 'not-an-ip'));

// ---- B: the leases -------------------------------------------------------
$leases = [
    ['family' => 'v4', 'address' => '192.168.50.20', 'seen' => '2026-12-01 10:00:00'],
    ['family' => 'v4', 'address' => '192.168.50.21', 'seen' => '2026-12-02 09:00:00'],
    ['family' => 'v4', 'address' => '192.168.51.20', 'seen' => '2026-12-03 09:00:00'],
    ['family' => 'v6', 'address' => '192.168.50.22', 'seen' => '2026-12-04 09:00:00'],
    ['family' => 'v6', 'address' => 'fd00::5', 'seen' => '2026-12-05 09:00:00'],
];
$s = R::leaseStats($leases, '192.168.50.0', 24);
$t->check('two leases are inside the subnet', 2 === $s['count']);
$t->check('the newest seen time is the newest inside the subnet', '2026-12-02 09:00:00' === $s['newest']);
$t->check('a v6 lease is ignored even with a v4-looking address', 2 === $s['count']);
$s = R::leaseStats($leases, '172.16.0.0', 16);
$t->check('no lease in a subnet gives zero and no time', 0 === $s['count'] && '' === $s['newest']);
$t->check('a bad network gives zero', 0 === R::leaseStats($leases, 'nope', 24)['count']);
$t->check('a prefix of 0 takes every v4 lease', 3 === R::leaseStats($leases, '0.0.0.0', 0)['count']);

// ---- C: the sentences ----------------------------------------------------
$scope = ['name' => 'Branch', 'enabled' => true, 'state' => 'applied', 'message' => '', 'router' => '192.168.50.1'];
$route = ['iface' => 'eth1', 'gateway' => '10.0.1.2', 'prefix' => 24];
$stats = ['count' => 3, 'newest' => 'x'];
$p = function (array $scope, $route, $stats, $dhcpOn, $listening, $up, $read = true) {
    return R::problems($scope, $route, $stats, $dhcpOn, $listening, $up, $read);
};
$t->check('a healthy scope has no problem', [] === $p($scope, $route, $stats, true, true, ['eth1' => true]));
$x = $p($scope, $route, $stats, false, true, ['eth1' => true]);
$t->check('FOG not serving DHCP is one sentence naming the card', 1 === count($x) && false !== strpos($x[0], 'does not serve DHCP') && false !== strpos($x[0], 'Another DHCP server'));
$x = $p($scope, $route, $stats, true, false, ['eth1' => true]);
$t->check('no listener on UDP 67 says the service is not running', 1 === count($x) && false !== strpos($x[0], 'UDP port 67'));
$x = $p(['enabled' => false] + $scope, $route, $stats, true, true, ['eth1' => true]);
$t->check('a disabled scope says so', 1 === count($x) && false !== strpos($x[0], 'disabled'));
$x = $p(['state' => 'failed', 'message' => 'bad range'] + $scope, $route, $stats, true, true, ['eth1' => true]);
$t->check('a failed scope shows the daemon message', 1 === count($x) && false !== strpos($x[0], 'bad range'));
$x = $p($scope, null, $stats, true, true, ['eth1' => true]);
$t->check('no route says the offer cannot go back', 1 === count($x) && false !== strpos($x[0], 'no route to the scope router'));
$x = $p($scope, null, $stats, true, true, [], false);
$t->check('an unreadable routing table is not "no route"', 1 === count($x) && false !== strpos($x[0], 'cannot read the routing table') && false === strpos($x[0], 'no route'));
$x = $p($scope, $route, $stats, true, true, ['eth1' => false]);
$t->check('a return route on a down interface names the interface', 1 === count($x) && false !== strpos($x[0], 'eth1') && false !== strpos($x[0], 'down'));
$x = $p($scope, $route, $stats, true, true, ['eth0' => false]);
$t->check('a down interface the route does not use is not a problem', [] === $x);
$x = $p($scope, null, $stats, false, false, [], true);
$t->check('causes add up: DHCP off, no listener, no route', 3 === count($x));
$t->check('no lease gives the hint', false !== strpos(R::leaseHint(['count' => 0, 'newest' => '']), 'No client has received an address'));
$t->check('a lease gives no hint', '' === R::leaseHint(['count' => 1, 'newest' => 'x']));
$t->check('the hint is not a problem', [] === $p($scope, $route, ['count' => 0, 'newest' => ''], true, true, ['eth1' => true]));

$t->finish();
