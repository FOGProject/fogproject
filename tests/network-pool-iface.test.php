<?php
/**
 * The DHCP interface warning and the IPv4 pool usage.
 *
 * #2267 phase 4c. Both are read-only. dhcpInterfaceProblem() says why the
 * interface in .fognetwork cannot serve FOG clients, and poolUsage() says how
 * full the IPv4 range is. Each is one wrong comparison away from telling an
 * administrator the wrong thing, so each branch is pinned here. The last
 * checks pin that the two pages call them.
 *
 * Usage: php tests/network-pool-iface.test.php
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
require dirname(__DIR__) . '/packages/web/src/Net/NetworkServices.php';

$t = new FogChecks();
$fx = __DIR__ . '/fixtures/netservices';

/**
 * NetworkServices with the interface table swapped for a fixture one.
 */
class PoolIfaceNetworkServices extends NetworkServices
{
    /** @var array */
    public $raw = [];

    /**
     * @return array the injected table
     */
    protected function _rawInterfaces(): array
    {
        return $this->raw;
    }
}

/**
 * Makes a scratch .fognetwork file and removes it when the test ends.
 *
 * @param string $body the file text
 *
 * @return string the path
 */
function scratchFile($body)
{
    static $made = [];
    if ([] === $made) {
        register_shutdown_function(function () {
            foreach (glob(sys_get_temp_dir() . '/fognet-pool-' . getmypid() . '-*') ?: [] as $f) {
                @unlink($f);
            }
        });
    }
    $f = sys_get_temp_dir() . '/fognet-pool-' . getmypid() . '-' . count($made);
    $made[] = $f;
    file_put_contents($f, $body);
    return $f;
}

/**
 * The interface table for the checks: eth0 up with two addresses, eth1 down.
 *
 * @return array
 */
function ifaces()
{
    return [
        'eth0' => [
            'unicast' => [
                ['family' => 2, 'address' => '192.0.2.5', 'netmask' => '255.255.255.0'],
                ['family' => 2, 'address' => '192.0.2.10', 'netmask' => '255.255.255.0'],
            ],
            'up' => true,
        ],
        'eth1' => [
            'unicast' => [
                ['family' => 2, 'address' => '198.51.100.20', 'netmask' => '255.255.255.0'],
            ],
            'up' => false,
        ],
    ];
}

/**
 * The problem code for one .fognetwork body.
 *
 * @param string $body the file text
 *
 * @return array dhcpInterfaceProblem()
 */
function problemFor($body)
{
    global $fx;
    $f = scratchFile($body);
    $n = new PoolIfaceNetworkServices($fx . '/sys/class/net', $fx . '/proc', $f);
    $n->raw = ifaces();
    return $n->dhcpInterfaceProblem();
}

$on = "DHCP_enabled='yes'\nDHCP_engine='isc'\n";
$p = problemFor("NET_interface='eth0'\nNET_fog_server_ip='192.0.2.10'\n" . $on);
$t->check('interface up and holds the FOG address: no problem', '' === $p['code']);
$t->check(
    'the answer carries the interface and the address',
    'eth0' === $p['interface'] && '192.0.2.10' === $p['ip']
);
$p = problemFor("NET_interface='eth0'\nNET_fog_server_ip='192.0.2.5'\n" . $on);
$t->check(
    'a second address on the interface does not hide the match, and /prefix is ignored',
    '' === $p['code']
);
$p = problemFor("NET_interface='eth9'\nNET_fog_server_ip='192.0.2.10'\n" . $on);
$t->check('no interface of that name: if_missing', NetworkServices::IF_MISSING === $p['code']);
$p = problemFor("NET_interface='eth1'\nNET_fog_server_ip='198.51.100.20'\n" . $on);
$t->check('interface down: if_down', NetworkServices::IF_DOWN === $p['code']);
$p = problemFor("NET_interface='eth0'\nNET_fog_server_ip='192.0.2.99'\n" . $on);
$t->check('interface lacks the FOG address: if_no_fog_ip', NetworkServices::IF_NO_FOG_IP === $p['code']);
$p = problemFor("NET_interface='eth0'\nNET_fog_server_ip='192.0.2.1'\n" . $on);
$t->check('an address that only starts the same is not a match', NetworkServices::IF_NO_FOG_IP === $p['code']);
$p = problemFor("NET_interface='eth9'\nNET_fog_server_ip='192.0.2.10'\nDHCP_enabled='no'\nDHCP_engine='isc'\n");
$t->check('DHCP not managed by FOG: no problem', '' === $p['code']);
$p = problemFor("NET_interface='eth9'\nNET_fog_server_ip=''\n" . $on);
$t->check('NET_fog_server_ip empty: no problem', '' === $p['code']);
$p = problemFor("NET_fog_server_ip='192.0.2.10'\n" . $on);
$t->check('NET_interface empty: no problem', '' === $p['code']);
$n = new PoolIfaceNetworkServices($fx . '/sys/class/net', $fx . '/proc', $fx . '/fognetwork/absent.fognetwork');
$t->check('no .fognetwork: no problem', '' === $n->dhcpInterfaceProblem()['code']);
$p = problemFor(
    "NET_interface='eth9'\nNET_fog_server_ip='192.0.2.10'\nDHCP_enabled='no'\n"
    . "DHCP6_range_start='2001:db8::100'\nDHCP6_range_end='2001:db8::200'\n"
);
$t->check('only DHCPv6 managed (Kea v6 pool): still checked', NetworkServices::IF_MISSING === $p['code']);

// ---- poolUsage ------------------------------------------------------------
$cfg = [
    'DHCP_enabled' => 'yes',
    'DHCP_engine' => 'isc',
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.199',
];
$u = NetworkServices::poolUsage($cfg, []);
$t->check(
    'a /24 slice: start, end, size 100, used 0, percent 0',
    ['start' => '192.0.2.100', 'end' => '192.0.2.199', 'size' => 100, 'used' => 0, 'percent' => 0] === $u
);
$t->check('DHCP off: []', [] === NetworkServices::poolUsage(['DHCP_enabled' => 'no'] + $cfg, []));
$t->check(
    'dnsmasq proxy (any case): []',
    [] === NetworkServices::poolUsage(['DHCP_engine' => 'DNSMASQ', 'DHCP_proxy' => 'yes'] + $cfg, [])
);
$t->check(
    'a proxy flag on another engine does not hide the pool',
    [] !== NetworkServices::poolUsage(['DHCP_proxy' => 'yes'] + $cfg, [])
);
$t->check('no range: []', [] === NetworkServices::poolUsage(['DHCP_range_start' => '', 'DHCP_range_end' => ''] + $cfg, []));
$t->check(
    'start after end: []',
    [] === NetworkServices::poolUsage(['DHCP_range_start' => '192.0.2.200', 'DHCP_range_end' => '192.0.2.100'] + $cfg, [])
);
$t->check('invalid IP: []', [] === NetworkServices::poolUsage(['DHCP_range_end' => '192.0.2.300'] + $cfg, []));
$t->check(
    'start equals end: size 1',
    1 === NetworkServices::poolUsage(['DHCP_range_end' => '192.0.2.100'] + $cfg, [])['size']
);
$u = NetworkServices::poolUsage(
    $cfg,
    ['192.0.2.100', '192.0.2.100', '192.0.2.150', '192.0.2.199', '192.0.2.99', '192.0.2.200', '2001:db8::1', 'junk']
);
$t->check('duplicates count once; outside the range, v6 and junk are ignored: used 3', 3 === $u['used']);
$t->check('both ends of the range are inside it', 3 === $u['used'] && 3 === $u['percent']);
$addrs = [];
for ($i = 100; $i < 150; $i++) {
    $addrs[] = '192.0.2.' . $i;
}
$t->check('50 of 100: 50 percent', 50 === NetworkServices::poolUsage($cfg, $addrs)['percent']);
$big = ['DHCP_range_start' => '10.0.0.0', 'DHCP_range_end' => '10.0.255.255'];
$t->check(
    '1 of 65536 is at least 1 percent, not 0',
    1 === NetworkServices::poolUsage($big + $cfg, ['10.0.0.7'])['percent']
);
$t->check('0 used stays 0 percent', 0 === NetworkServices::poolUsage($big + $cfg, [])['percent']);
$t->check(
    'percent floors: 199 of 200 is 99',
    99 === NetworkServices::poolUsage(
        ['DHCP_range_start' => '192.0.2.0', 'DHCP_range_end' => '192.0.2.199'] + $cfg,
        array_map(function ($i) {
            return '192.0.2.' . $i;
        }, range(0, 198))
    )['percent']
);
$hi = ['DHCP_range_start' => '200.0.0.10', 'DHCP_range_end' => '200.0.0.19'];
$u = NetworkServices::poolUsage($hi + $cfg, ['200.0.0.10', '200.0.0.19', '200.0.0.20', '100.0.0.15']);
$t->check('a range above 128.0.0.0 compares as unsigned: size 10, used 2', 10 === $u['size'] && 2 === $u['used']);
$straddle = ['DHCP_range_start' => '127.255.255.250', 'DHCP_range_end' => '128.0.0.5'];
$t->check(
    'a range that crosses 128.0.0.0 is not empty',
    12 === NetworkServices::poolUsage($straddle + $cfg, [])['size']
);

// ---- wiring ---------------------------------------------------------------
$web = dirname(__DIR__) . '/packages/web';
$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
/**
 * The body of one method of the page source.
 *
 * @param string $source the file
 * @param string $name   the method
 *
 * @return string
 */
function pageMethod($source, $name)
{
    return 1 === preg_match(
        '/function ' . preg_quote($name, '/') . '\([^)]*\)\s*\{(.*?)\n    \}\n/s',
        $source,
        $m
    ) ? $m[1] : '';
}
$svcPage = pageMethod($page, 'netservices');
$t->check(
    'netservices() calls dhcpInterfaceProblem() and renders an alert-warning',
    false !== strpos($svcPage, 'dhcpInterfaceProblem()')
    && false !== strpos($svcPage, 'alert alert-warning')
);
$leasePage = pageMethod($page, 'netleases');
$t->check(
    'netleases() renders id="poolUsage" from poolUsage() and activeAddresses()',
    false !== strpos($leasePage, 'NetworkServices::poolUsage(')
    && false !== strpos($leasePage, "activeAddresses('v4')")
    && false !== strpos($leasePage, 'id="poolUsage"')
);

$t->finish();
