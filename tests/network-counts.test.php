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

$t->finish();
