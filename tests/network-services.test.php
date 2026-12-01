<?php
/**
 * NetworkServices reads interfaces, listening sockets and the installer's
 * network settings, over fixture copies of each.
 *
 * #2267. The Network Services page is only as honest as three decoders: the
 * hex in /proc/net, the netmask-to-prefix count, and the table of "managed
 * by" answers. Each is one swapped byte or one wrong comparison away from
 * telling an administrator the wrong thing about their DHCP server, and
 * nothing else in the suite would notice.
 *
 * The /proc/net fixtures in tests/fixtures/netservices/proc/ keep the
 * kernel's own line layout, with documentation addresses (RFC 5737, RFC 3849)
 * in place of a real box's. The hex is the kernel's little-endian form: for
 * example 0A0200C0 is the bytes 0A 02 00 C0 read as a little-endian word, so
 * C0.00.02.0A = 192.0.2.10. tests/fixtures/netservices/hand/ holds more
 * lines, decoded by hand.
 *
 * Usage: php tests/network-services.test.php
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

$fx = __DIR__ . '/fixtures/netservices';
$t = new FogChecks();

/**
 * NetworkServices with the interface table swapped for a fixture one.
 */
class FixtureNetworkServices extends NetworkServices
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
 * Index the service rows by key.
 *
 * @param array $rows services()
 *
 * @return array
 */
function svcByKey(array $rows)
{
    $out = [];
    foreach ($rows as $r) {
        $out[$r['key']] = $r;
    }
    return $out;
}

/**
 * The "managed" answers of every row, by key, for one .fognetwork fixture.
 *
 * @param string $file the fixture name
 *
 * @return array key => [code, engine, detail]
 */
function managedFor($file)
{
    global $fx;
    $n = new NetworkServices(
        $fx . '/sys/class/net',
        $fx . '/hand',
        $fx . '/fognetwork/' . $file
    );
    return array_column($n->services(), 'managed', 'key');
}

/**
 * A managed answer, as the class returns it.
 *
 * @param string $code   code
 * @param string $engine engine
 * @param string $detail detail
 *
 * @return array
 */
function mg($code, $engine = '', $detail = '')
{
    return ['code' => $code, 'engine' => $engine, 'detail' => $detail];
}

// --- config() ---------------------------------------------------------------
$none = new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $fx . '/fognetwork/absent.fognetwork');
$t->check('config(): a missing .fognetwork is []', $none->config() === []);
$m = array_column($none->services(), 'managed', 'key');
$t->check(
    'missing .fognetwork: every DHCP/PXE/DNS/RA row is unknown',
    $m['dhcp4'] === mg('unknown') && $m['pxeproxy'] === mg('unknown')
    && $m['dhcp6'] === mg('unknown') && $m['dns'] === mg('unknown')
    && $m['ra'] === mg('unknown')
);
$t->check(
    'missing .fognetwork: TFTP/HTTP/HTTPS stay fog',
    $m['tftp'] === mg('fog') && $m['http'] === mg('fog') && $m['https'] === mg('fog')
);
$t->check(
    'config(): a parsed file keeps its keys',
    (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $fx . '/fognetwork/kea.fognetwork'))
        ->config()['DHCP6_range_start'] === '2001:db8::100'
);
// The file is parsed line by line, so a bad line costs only itself: a comment,
// a line with no quotes, a value that breaks out of its quotes, and a key with
// a space are all skipped, and the good lines around them still count.
$bad = sys_get_temp_dir() . '/fognetwork-bad-' . getmypid();
file_put_contents(
    $bad,
    "## comment\nDHCP_engine='kea'\nDHCP_router=1.2.3.4\n"
    . "DHCP_proxy='a'b'\nbad key='x'\nDHCP6_ra='router'\n"
);
$badCfg = (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $bad))->config();
unlink($bad);
$t->check(
    'config(): a malformed line is skipped and the others still parse',
    $badCfg === ['DHCP_engine' => 'kea', 'DHCP6_ra' => 'router']
);
// A listed key with a bad value, and an unlisted key, are skipped like the
// installer's loader skips them; the good ones around them still count.
$bad = sys_get_temp_dir() . '/fognetwork-badval-' . getmypid();
file_put_contents(
    $bad,
    "DHCP_engine='evil'\nDHCP_enabled='maybe'\nDHCP_range_start='999.1.1.1'\n"
    . "DHCP6_range_start='1.2.3.4'\nDHCP6_dns='fd00::1,,fd00::2'\n"
    . "DHCP_service_name='-x'\nDHCP_dnsmasq_domain='Fog.Test'\nDHCP6_ra='bogus'\n"
    . "PATH='/tmp'\nDHCP_router='#   No router address added'\n"
    . "DHCP_range_end='10.0.0.200'\nDHCP6_dns='fd00::53,fd00::54'\n"
);
$badCfg = (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $bad))->config();
unlink($bad);
$t->check(
    'config(): a bad value and an unlisted key are skipped, good ones kept',
    $badCfg === [
        'DHCP_router' => '#   No router address added',
        'DHCP_range_end' => '10.0.0.200',
        'DHCP6_dns' => 'fd00::53,fd00::54',
    ]
);
// The installer publishes NET_fog_server_ip and NET_subnet_mask as copies.
// The installer builds its DHCP subnet from the two, so the Network Settings
// validator checks a pool against that same subnet.
$cp = sys_get_temp_dir() . '/fognetwork-netcopies-' . getmypid();
file_put_contents(
    $cp,
    "NET_interface='eth0'\nNET_fog_server_ip='192.0.2.10'\n"
    . "NET_subnet_mask='255.255.255.0'\nNET_fog_server_ip_x='1.2.3.4'\n"
);
$cpCfg = (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $cp))->config();
unlink($cp);
$t->check(
    'config(): the NET_ copies the installer publishes are read',
    $cpCfg === [
        'NET_interface' => 'eth0',
        'NET_fog_server_ip' => '192.0.2.10',
        'NET_subnet_mask' => '255.255.255.0',
    ]
);
// The installer's validip() does bash arithmetic, which reads a leading 0 as
// octal: "08" and "099" are errors there (skipped), "010" is fine. The page
// must give the same verdict, or it shows a value the installer ignores.
$oct = sys_get_temp_dir() . '/fognetwork-octal-' . getmypid();
file_put_contents(
    $oct,
    "DHCP_range_start='10.0.0.08'\nDHCP_range_end='10.0.0.099'\n"
    . "DHCP_router='10.0.0.09'\nDHCP_dns_server_ip='10.0.0.010'\n"
);
$octCfg = (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $oct))->config();
unlink($oct);
$t->check(
    'config(): octets the installer rejects as bad octal are skipped, valid octal kept',
    $octCfg === ['DHCP_dns_server_ip' => '10.0.0.010']
);

// The DNS list, the lease time, the NTP servers and the search list
// (#2267 phase 4a). config() keeps a good value and skips a bad one, as the
// installer's loadNetworkSettings() does (tests/fognetwork-file.test.sh).
$lst = sys_get_temp_dir() . '/fognetwork-lists-' . getmypid();
$readLines = function ($lines) use ($lst, $fx) {
    file_put_contents($lst, implode("\n", $lines) . "\n");
    return (new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $lst))->config();
};
$t->check(
    'config(): a DNS list, the placeholder, an empty DNS and the new keys are kept',
    ['DHCP_dns_server_ip' => '10.0.0.2,8.8.8.8'] === $readLines(["DHCP_dns_server_ip='10.0.0.2,8.8.8.8'"])
    && ['DHCP_dns_server_ip' => '#   No dns added'] === $readLines(["DHCP_dns_server_ip='#   No dns added'"])
    && ['DHCP_dns_server_ip' => ''] === $readLines(["DHCP_dns_server_ip=''"])
    && ['DHCP_lease_time' => '300', 'DHCP_ntp_servers' => '10.0.0.3', 'DHCP_domain_search' => 'a.test,b.test']
        === $readLines(["DHCP_lease_time='300'", "DHCP_ntp_servers='10.0.0.3'", "DHCP_domain_search='a.test,b.test'"])
    && ['DHCP_lease_time' => '2592000'] === $readLines(["DHCP_lease_time='2592000'"])
);
$badLists = [
    "DHCP_dns_server_ip='1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5'",
    "DHCP_dns_server_ip='8.8.8.8,8.8.8.8'",
    "DHCP_dns_server_ip='#   No dns added,8.8.8.8'",
    "DHCP_dns_server_ip='8.8.8.8,'",
    "DHCP_lease_time='299'", "DHCP_lease_time='2592001'", "DHCP_lease_time='0300'", "DHCP_lease_time='1h'",
    "DHCP_ntp_servers='10.0.0.1,10.0.0.2,10.0.0.3,10.0.0.4,10.0.0.5'",
    "DHCP_ntp_servers='10.0.0.1,10.0.0.1'", "DHCP_ntp_servers='pool.ntp.org'", "DHCP_ntp_servers='10.0.0.1,,10.0.0.2'",
    "DHCP_domain_search='a.test,a.test'", "DHCP_domain_search='A.test'", "DHCP_domain_search='a.test,'",
    "DHCP_domain_search='a.test,b.test,c.test,d.test,e.test,f.test,g.test'", "DHCP_domain_search='-a.test'",
];
$leaked = [];
foreach ($badLists as $line) {
    if ([] !== $readLines([$line])) {
        $leaked[] = $line;
    }
}
unlink($lst);
$t->check('config(): each bad DNS list, lease time, NTP list and search list is skipped' . ($leaked ? ' (kept: ' . implode(' | ', $leaked) . ')' : ''), [] === $leaked);

// --- interfaces() -----------------------------------------------------------
$ifs = new FixtureNetworkServices(
    $fx . '/sys/class/net',
    $fx . '/proc',
    $fx . '/fognetwork/dnsmasq-proxy.fognetwork'
);
$ifs->raw = require $fx . '/interfaces.php';
// A name that is not a plain interface name must never reach a path.
$ifs->raw['../../etc'] = ['unicast' => [], 'up' => true];
$ifs->raw['bad name'] = ['unicast' => [], 'up' => true];
$byName = [];
foreach ($ifs->interfaces() as $r) {
    $byName[$r['name']] = $r;
}
$t->check('interfaces(): lo is skipped', !isset($byName['lo']));
$t->check(
    'interfaces(): a path-shaped name is skipped',
    !isset($byName['../../etc']) && !isset($byName['bad name'])
);
$names = array_column($ifs->interfaces(), 'name');
$sorted = $names;
sort($sorted, SORT_STRING);
$t->check('interfaces(): sorted by name', $names === $sorted && count($names) === 3);
$t->check('interfaces(): MAC read from sysfs', ($byName['eth0']['mac'] ?? '') === '02:00:00:00:00:01');
$t->check('interfaces(): a missing address file gives an empty MAC', ($byName['eth2']['mac'] ?? 'x') === '');
$t->check('interfaces(): up is a bool', ($byName['eth0']['up'] ?? null) === true && ($byName['eth1']['up'] ?? null) === false);
$t->check(
    'interfaces(): IPv4 carries a /24 prefix from 255.255.255.0, in order',
    ($byName['eth0']['ipv4'] ?? []) === ['192.0.2.10/24', '192.0.2.11/24']
);
$t->check(
    'interfaces(): IPv6 carries a /64 prefix from ffff:ffff:ffff:ffff::',
    ($byName['eth0']['ipv6'] ?? []) === [
        '2001:db8:0:1::10/64',
        'fe80::200:ff:fe00:1/64',
    ]
);
// Other mask shapes: a /8 and a /128.
$ifs->raw = [
    'eth9' => [
        'unicast' => [
            ['family' => 2, 'address' => '192.0.2.5', 'netmask' => '255.0.0.0'],
            ['family' => 10, 'address' => '2001:db8::1', 'netmask' => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
            ['family' => 17, 'flags' => 1],
        ],
        'up' => false,
    ],
];
$one = $ifs->interfaces()[0];
$t->check('interfaces(): /8 from 255.0.0.0', $one['ipv4'] === ['192.0.2.5/8']);
$t->check('interfaces(): /128 from an all-ones IPv6 mask', $one['ipv6'] === ['2001:db8::1/128']);
$t->check('interfaces(): a link-layer entry adds no address', count($one['ipv4']) + count($one['ipv6']) === 2);
$t->check('interfaces(): down is false', $one['up'] === false);
$ifs->raw = require $fx . '/interfaces.php';
$byName = [];
foreach ($ifs->interfaces() as $r) {
    $byName[$r['name']] = $r;
}
$t->check('interfaces(): the NET_interface one is marked fog', ($byName['eth0']['fog'] ?? false) === true);
$t->check('interfaces(): the others are not', ($byName['eth1']['fog'] ?? true) === false);

// --- listeners(): the /proc/net fixtures ------------------------------------
$real = new NetworkServices($fx . '/sys/class/net', $fx . '/proc', $fx . '/fognetwork/absent.fognetwork');
$has = function (array $l, $proto, $port, $addr) {
    foreach ($l as $e) {
        if ($e['proto'] === $proto && $e['port'] === $port && $e['addr'] === $addr) {
            return true;
        }
    }
    return false;
};
$l = $real->listeners();
$t->check('udp: 0.0.0.0:67 (00000000:0043)', $has($l, 'udp', 67, '0.0.0.0'));
$t->check('udp: 0.0.0.0:4011 (00000000:0FAB)', $has($l, 'udp', 4011, '0.0.0.0'));
$t->check('udp: 0.0.0.0:69 (00000000:0045)', $has($l, 'udp', 69, '0.0.0.0'));
$t->check('udp: 192.0.2.10:53 (0A0200C0:0035)', $has($l, 'udp', 53, '192.0.2.10'));
$t->check('udp: 127.0.0.1:53 (0100007F:0035)', $has($l, 'udp', 53, '127.0.0.1'));
$t->check('udp: a connected socket (state 01, port 123) is ignored', !$has($l, 'udp', 123, '192.0.2.10'));
$t->check('udp6: :::547 (...:0223)', $has($l, 'udp', 547, '::'));
$t->check('udp6: ::1:53', $has($l, 'udp', 53, '::1'));
$t->check('tcp: 0.0.0.0:80 listening', $has($l, 'tcp', 80, '0.0.0.0'));
$t->check('tcp6: :::443 listening', $has($l, 'tcp', 443, '::'));
$t->check(
    'tcp: ESTABLISHED 192.0.2.10:8080 (0A0200C0:1F90) is not a listener',
    !$has($l, 'tcp', 0x1F90, '192.0.2.10')
);
$t->check(
    'tcp: TIME_WAIT 192.0.2.10:8081 (0A0200C0:1F91) is not a listener',
    !$has($l, 'tcp', 0x1F91, '192.0.2.10')
);
$t->check('fixture: 10 listeners in all', count($l) === 10);
$hand = new NetworkServices($fx . '/sys/class/net', $fx . '/hand', $fx . '/fognetwork/absent.fognetwork');
$h = $hand->listeners();
$t->check('hand udp: 127.0.0.1:53', $has($h, 'udp', 53, '127.0.0.1'));
$t->check('hand udp: 192.0.2.10:67 (0A0200C0:0043)', $has($h, 'udp', 67, '192.0.2.10'));
$t->check('hand udp: a connected UDP socket (state 01) is ignored', !$has($h, 'udp', 69, '192.0.2.10'));
$t->check(
    'hand udp6: fe80::200:ff:fe00:1 port 547 (0223)',
    $has($h, 'udp', 547, 'fe80::200:ff:fe00:1')
);
$t->check('hand udp6: ::1 port 53', $has($h, 'udp', 53, '::1'));
$t->check('hand tcp: 0.0.0.0:80 LISTEN', $has($h, 'tcp', 80, '0.0.0.0'));
$t->check('hand tcp: 127.0.0.1:443 ESTABLISHED is ignored', !$has($h, 'tcp', 443, '127.0.0.1'));
$t->check('hand tcp6: :::443 LISTEN', $has($h, 'tcp', 443, '::'));
$t->check('hand: exactly 6 listeners', count($h) === 6);
$empty = new NetworkServices($fx . '/sys/class/net', $fx . '/nowhere', $fx . '/fognetwork/absent.fognetwork');
$t->check('missing /proc/net files yield nothing', $empty->listeners() === []);

// --- services(): listening --------------------------------------------------
$svc = svcByKey($real->services());
$t->check(
    'services(): the keys, in order',
    array_keys($svc) === ['dhcp4', 'pxeproxy', 'dhcp6', 'dns', 'tftp', 'http', 'https', 'ra']
);
$t->check('dhcp4 listening on 0.0.0.0', $svc['dhcp4']['listening'] === true && $svc['dhcp4']['addresses'] === ['0.0.0.0']);
$t->check('pxeproxy is udp 4011 and listening', $svc['pxeproxy']['proto'] === 'udp' && $svc['pxeproxy']['port'] === 4011 && $svc['pxeproxy']['listening'] === true);
$t->check('dhcp6 listening on ::', $svc['dhcp6']['listening'] === true && $svc['dhcp6']['addresses'] === ['::']);
$t->check(
    'dns lists every distinct address',
    count($svc['dns']['addresses']) === 3
    && in_array('192.0.2.10', $svc['dns']['addresses'], true)
    && in_array('127.0.0.1', $svc['dns']['addresses'], true)
    && in_array('::1', $svc['dns']['addresses'], true)
);
$t->check('RA has no socket to see, and null proto and port', $svc['ra']['listening'] === null && $svc['ra']['proto'] === null && $svc['ra']['port'] === null);
$hs = svcByKey($hand->services());
$t->check('hand: dhcp6 listening, protocol and port', $hs['dhcp6']['listening'] === true && $hs['dhcp6']['proto'] === 'udp' && $hs['dhcp6']['port'] === 547);
$t->check('hand: tftp not listening (only a state 01 socket)', $hs['tftp']['listening'] === false);
$t->check('hand: pxeproxy not listening', $hs['pxeproxy']['listening'] === false && $hs['pxeproxy']['addresses'] === []);
$t->check('hand: https listens on :: only', $hs['https']['addresses'] === ['::']);

// --- services(): the managed-by table ---------------------------------------
$m = managedFor('dnsmasq-proxy.fognetwork');
$t->check('dnsmasq proxy: dhcp4 is fog/dnsmasq/proxy', $m['dhcp4'] === mg('fog', 'dnsmasq', 'proxy'));
$t->check('dnsmasq proxy: pxeproxy is fog/dnsmasq', $m['pxeproxy'] === mg('fog', 'dnsmasq'));
$t->check('dnsmasq stateless: dhcp6 is fog/dnsmasq', $m['dhcp6'] === mg('fog', 'dnsmasq'));
$t->check('dnsmasq dns: dns is fog/dnsmasq', $m['dns'] === mg('fog', 'dnsmasq'));
$t->check('dnsmasq ra prefix: ra carries the mode', $m['ra'] === mg('fog', 'dnsmasq', 'prefix'));
$t->check('tftp, http, https are fog with no engine', $m['tftp'] === mg('fog') && $m['http'] === mg('fog') && $m['https'] === mg('fog'));
$m = managedFor('dnsmasq-pool.fognetwork');
$t->check('dnsmasq without proxy: dhcp4 has no detail', $m['dhcp4'] === mg('fog', 'dnsmasq'));
$t->check('dnsmasq without proxy: pxeproxy is none', $m['pxeproxy'] === mg('none'));
$t->check('dnsmasq with a pool: dhcp6 is fog/dnsmasq, not kea', $m['dhcp6'] === mg('fog', 'dnsmasq'));
$t->check('dnsmasq with a pool: ra router', $m['ra'] === mg('fog', 'dnsmasq', 'router'));
$m = managedFor('kea.fognetwork');
$t->check('kea: dhcp4 is fog/kea, no detail', $m['dhcp4'] === mg('fog', 'kea'));
$t->check('kea: pxeproxy is none', $m['pxeproxy'] === mg('none'));
$t->check('kea with a pool: dhcp6 is fog/kea', $m['dhcp6'] === mg('fog', 'kea'));
$t->check('kea: dns is none', $m['dns'] === mg('none'));
$t->check('kea: ra is none', $m['ra'] === mg('none'));
$m = managedFor('isc-off.fognetwork');
$t->check('DHCP disabled: dhcp4 none', $m['dhcp4'] === mg('none'));
$t->check('DHCP disabled: dns none', $m['dns'] === mg('none'));
$t->check('DHCP disabled: ra none (dnsmasq does not serve v6)', $m['ra'] === mg('none'));
// configureDHCP6 does not look at DHCP_enabled: a full pool means Kea v6.
$t->check('DHCP disabled, pool start+end set: dhcp6 is fog/kea', $m['dhcp6'] === mg('fog', 'kea'));
$m = managedFor('half-pool.fognetwork');
$t->check('DHCP disabled, start without end: dhcp6 none', $m['dhcp6'] === mg('none'));
$m = managedFor('isc-on.fognetwork');
$t->check('isc enabled: dhcp4 is fog/isc', $m['dhcp4'] === mg('fog', 'isc'));
$t->check('isc with stateless only: dhcp6 none', $m['dhcp6'] === mg('none'));
$t->check('isc with dnsmasq_dns set: dns still none', $m['dns'] === mg('none'));
$t->check('isc with ra set: ra none', $m['ra'] === mg('none'));

$t->finish();
