<?php
/**
 * The Network Settings validator: what it accepts, what it canonicalizes, and
 * what it refuses.
 *
 * #2267 phase 3. A validated value reaches a root-owned file that the
 * installer parses, and then a dnsmasq, Kea or ISC configuration. A dnsmasq
 * line such as "dhcp-script=" runs a program as root. So the test that
 * matters is the hostile one: EVERY field must refuse every payload below,
 * whatever its type. A payload that one type happens to accept would be a
 * root command one day, so the matrix is fields x payloads, not a sample.
 *
 *  1. Hostile payloads, for every field, on every engine.
 *  2. Valid values are accepted and stored in one canonical form, and the
 *     stored values validate again unchanged (the daemon runs them again).
 *  3. The rules between fields: order, subnet, half a pool, stateless and a
 *     pool, router advertisements, the domain.
 *  4. The engine decides which keys exist; a key that is not editable is
 *     refused when it is submitted, and so is a key nobody defined.
 *
 * Usage: php tests/network-settings-validator.test.php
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
use FOG\Net\NetworkSettings;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php';
require dirname(__DIR__) . '/packages/web/src/Net/NetworkServices.php';

$t = new FogChecks();

$config = function (array $over = []) {
    return $over + [
        'NET_interface' => 'eth0',
        'DHCP_enabled' => 'yes',
        'DHCP_engine' => 'dnsmasq',
        'DHCP_proxy' => '',
    ];
};
$ifaces = [
    [
        'name' => 'eth0',
        'mac' => '02:00:00:00:00:01',
        'up' => true,
        'ipv4' => ['192.0.2.10/24'],
        'ipv6' => ['fd00::10/64'],
        'fog' => true,
    ],
    [
        'name' => 'eth1',
        'mac' => '02:00:00:00:00:02',
        'up' => true,
        'ipv4' => ['198.51.100.10/24'],
        'ipv6' => [],
        'fog' => false,
    ],
];
// Every dnsmasq key, set to a value that is valid together.
$good = [
    'DHCP_range_start' => '192.0.2.100',
    'DHCP_range_end' => '192.0.2.200',
    'DHCP_router' => '192.0.2.1',
    'DHCP_dns_server_ip' => '192.0.2.2',
    'DHCP_lease_time' => '3600',
    'DHCP_ntp_servers' => '192.0.2.3,192.0.2.4',
    'DHCP_domain_search' => 'fog.test,example.org',
    'DHCP6_range_start' => 'fd00::100',
    'DHCP6_range_end' => 'fd00::1ff',
    'DHCP6_dns' => 'fd00::53,fd00::54',
    'DHCP6_stateless' => '',
    'DHCP6_ra' => 'prefix',
    'DHCP6_slaac' => '',
    'DHCP6_boot_only' => '',
    'DHCP_dnsmasq_dns' => 'yes',
    'DHCP_dnsmasq_domain' => 'fog.test',
];
// Every value set the validator accepts is kept, for the loader check at the
// end: a value the web accepts must be one the installer's loader keeps.
$accepted = [];
$run = function (array $input, ?array $cfg = null) use ($config, $ifaces, &$accepted) {
    $res = NetworkSettings::validate($input, $cfg ?? $config(), $ifaces);
    if ([] === $res['errors']) {
        $accepted[] = $res['values'];
    }
    return $res;
};
$base = $run($good);
$t->check('the baseline input is valid, on dnsmasq', [] === $base['errors'] && $good === $base['values']);
// Read through reflection: the values are pinned here on purpose, and a
// literal comparison of two constants is a constant for the analyzer.
$consts = (new \ReflectionClass(NetworkSettings::class))->getConstants();
$t->check(
    'the table has the sixteen keys, each with a type, and dnsmasq edits all of them',
    16 === count($consts['FIELDS'])
    && array_keys($consts['FIELDS']) === $consts['ENGINES']['dnsmasq']
);

// ---- 1. Hostile payloads, every field ---------------------------------
$payloads = [
    'a line feed' => "\n",
    'a carriage return' => "\r",
    'a single quote' => "'",
    'a double quote' => '"',
    'a backtick' => '`',
    'a command substitution' => '$(id)',
    'a semicolon' => ';',
    'an equals sign' => '=',
    'a backslash' => '\\',
    'a NUL byte' => "\0",
    'a dnsmasq script directive' => 'dhcp-script=/bin/sh',
    'an address then a directive on the next line' => "192.0.2.1\ndhcp-script=/bin/sh",
    'a leading space' => ' 192.0.2.1',
    'a trailing space' => '192.0.2.1 ',
    'a tab' => "\t",
    'a leading zero' => '192.0.2.01',
    'a fullwidth digit' => "\u{FF11}92.0.2.1",
    'an Arabic-Indic digit' => "192.0.2.\u{0661}",
    'a Unicode letter' => "fog.t\u{00E9}st",
    'an address then a final line feed' => "192.0.2.1\n",
    'a value 600 characters long' => str_repeat('1', 600),
    'a domain label of 64 characters' => str_repeat('a', 64) . '.test',
    'a domain of 254 characters' => str_repeat('a.', 126) . 'bb',
    'a percent zone id' => 'fd00::1%eth0',
    'a bracketed address' => '[fd00::1]',
    'a slash' => '192.0.2.1/24',
];
foreach (NetworkSettings::ENGINES['dnsmasq'] as $key) {
    $bad = [];
    foreach ($payloads as $what => $payload) {
        $res = $run([$key => $payload] + $good);
        if (!isset($res['errors'][$key]) || [] !== $res['values']) {
            $bad[] = $what;
        }
    }
    $t->check(
        "$key refuses all " . count($payloads) . ' hostile payloads' . ($bad ? ' (accepted: ' . implode(', ', $bad) . ')' : ''),
        [] === $bad
    );
}
// Layer 1 alone: a payload with any byte outside the whitelist is stopped by
// the whitelist, whatever the type check behind it would have said. Without
// this, a loosened whitelist stays hidden behind the type checks.
foreach (NetworkSettings::ENGINES['dnsmasq'] as $key) {
    $bad = [];
    foreach ($payloads as $what => $payload) {
        if (strlen($payload) > NetworkSettings::MAX_LENGTH || !preg_match('/[^0-9A-Za-z.:,-]/', $payload)) {
            continue;
        }
        $res = $run([$key => $payload] + $good);
        if ('bad_chars' !== ($res['errors'][$key] ?? '')) {
            $bad[] = $what;
        }
    }
    $t->check("$key: a byte outside [0-9A-Za-z.:,-] is stopped by the whitelist" . ($bad ? ' (not: ' . implode(', ', $bad) . ')' : ''), [] === $bad);
}
$res = $run(['DHCP_router' => str_repeat('1', 513)] + $good);
$t->check('a value over 512 bytes is too_long', 'too_long' === ($res['errors']['DHCP_router'] ?? ''));
// The same, as the one key that reaches the file, on the other engines.
foreach (['kea', 'isc'] as $engine) {
    foreach (NetworkSettings::ENGINES[$engine] as $key) {
        $bad = 0;
        foreach ($payloads as $payload) {
            $in = array_intersect_key($good, array_flip(NetworkSettings::ENGINES[$engine]));
            $res = $run([$key => $payload] + $in, $config(['DHCP_engine' => $engine]));
            $bad += isset($res['errors'][$key]) ? 0 : 1;
        }
        $t->check("$engine: $key refuses every hostile payload", 0 === $bad);
    }
}
$t->check(
    'the whitelist is [0-9A-Za-z.:,-], 512 characters at most',
    1 === preg_match('/\[0-9A-Za-z\.:,-\]/', (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Net/NetworkSettings.php'))
    && 512 === $consts['MAX_LENGTH']
);
$res = $run(['DHCP_router' => ['192.0.2.1']] + $good);
$t->check('an array value is refused', 'invalid' === ($res['errors']['DHCP_router'] ?? ''));
$res = $run(['DHCP_router' => null] + $good);
$t->check('a null value is refused', 'invalid' === ($res['errors']['DHCP_router'] ?? ''));
$res = $run(['DHCP_router' => 1921681] + $good);
$t->check('a number is refused: values arrive as text', 'invalid' === ($res['errors']['DHCP_router'] ?? ''));

// ---- 2. Valid values, canonical form ----------------------------------
$res = $run(
    [
        'DHCP6_range_start' => 'FD00:0:0:0:0:0:0:100',
        'DHCP6_range_end' => 'fd00::0001:ff',
        'DHCP6_dns' => 'FD00:0:0:0:0:0:0:53,fd00::54',
        'DHCP_dnsmasq_domain' => 'Fog.Example.TEST',
    ] + $good
);
$t->check(
    'an IPv6 address is stored in canonical form (lower case, shortest)',
    [] === $res['errors']
    && 'fd00::100' === $res['values']['DHCP6_range_start']
    && 'fd00:0:0:0:0:0:1:ff' !== $res['values']['DHCP6_range_end']
    && 'fd00::1:ff' === $res['values']['DHCP6_range_end']
    && 'fd00::53,fd00::54' === $res['values']['DHCP6_dns']
);
$t->check('a domain is stored in lower case', 'fog.example.test' === ($res['values']['DHCP_dnsmasq_domain'] ?? ''));
$again = $run($res['values']);
$t->check('the stored values validate again, unchanged (the daemon runs them again)', [] === $again['errors'] && $again['values'] === $res['values']);
$res = $run(
    [
        'DHCP_router' => '',
        'DHCP_dns_server_ip' => '',
        'DHCP6_range_start' => '',
        'DHCP6_range_end' => '',
        'DHCP6_dns' => '',
        'DHCP6_ra' => '',
        'DHCP_dnsmasq_dns' => '',
        'DHCP_dnsmasq_domain' => '',
        'DHCP_lease_time' => '',
        'DHCP_ntp_servers' => '',
        'DHCP_domain_search' => '',
    ] + $good
);
$t->check(
    'router, DNS, the IPv6 pool, the list, RA, the domain, the lease time, NTP and the search list may be empty',
    [] === $res['errors'] && '' === $res['values']['DHCP6_ra'] && '' === $res['values']['DHCP_lease_time']
    && '' === $res['values']['DHCP_ntp_servers'] && '' === $res['values']['DHCP_domain_search']
);
foreach (['prefix', 'router', ''] as $ra) {
    $res = $run(['DHCP6_ra' => $ra] + $good);
    $t->check("RA '$ra' is accepted", [] === $res['errors']);
}
foreach (['Prefix', 'both', 'yes'] as $ra) {
    $res = $run(['DHCP6_ra' => $ra] + $good);
    $t->check("RA '$ra' is refused", isset($res['errors']['DHCP6_ra']));
}
foreach (['Yes', 'true', '1', 'no', 'YES'] as $yn) {
    $res = $run(['DHCP6_stateless' => $yn] + $good);
    $t->check("yes/no '$yn' is refused", isset($res['errors']['DHCP6_stateless']));
}
foreach (['::ffff:192.0.2.1', '1:2:3:4:5:6:7:8:9', '1::2::3', ':1', '1:', 'gggg::1', '12345::1'] as $v6) {
    $res = $run(['DHCP6_range_start' => $v6] + $good);
    $t->check("IPv6 '$v6' is refused", isset($res['errors']['DHCP6_range_start']));
}
foreach (['fd00::53,', ',fd00::53', 'fd00::53,,fd00::54', 'fd00::53,192.0.2.1'] as $list) {
    $res = $run(['DHCP6_dns' => $list] + $good);
    $t->check("IPv6 list '$list' is refused", isset($res['errors']['DHCP6_dns']));
}
foreach (['256.0.2.1', '192.0.2', '192.0.2.1.1', '0x7f.0.0.1', '1921681', '192.0.2.-1'] as $v4) {
    $res = $run(['DHCP_dns_server_ip' => $v4] + $good);
    $t->check("IPv4 '$v4' is refused", isset($res['errors']['DHCP_dns_server_ip']));
}
foreach (['-a.test', 'a-.test', 'a..test', '.test', 'test.', 'a_b.test', '192.0.2.1', '123'] as $d) {
    $res = $run(['DHCP_dnsmasq_domain' => $d] + $good);
    $t->check("domain '$d' is refused", isset($res['errors']['DHCP_dnsmasq_domain']));
}
$res = $run(['DHCP_dnsmasq_domain' => str_repeat('a', 63) . '.test'] + $good);
$t->check('a domain label of 63 characters is accepted', [] === $res['errors']);

// The lease time (#2267 phase 4a): empty, or 300 to 2592000 seconds, decimal,
// no sign, no leading zero. The installer's _leaseTimeValid is the same rule.
foreach (['300', '3600', '86400', '2592000', ''] as $sec) {
    $res = $run(['DHCP_lease_time' => $sec] + $good);
    $t->check("lease time '$sec' is accepted and stored as it is", [] === $res['errors'] && $sec === $res['values']['DHCP_lease_time']);
}
foreach (['299', '2592001', '0', '0300', '00300', '+300', '-300', '3e2', '3.5', '300s', '1h', '99999999', '3,600'] as $sec) {
    $res = $run(['DHCP_lease_time' => $sec] + $good);
    $t->check("lease time '$sec' is refused", isset($res['errors']['DHCP_lease_time']) && [] === $res['values']);
}
// The NTP servers: 1 to 4 IPv4 addresses.
$res = $run(['DHCP_ntp_servers' => '192.0.2.3'] + $good);
$t->check('one NTP server is accepted', [] === $res['errors'] && '192.0.2.3' === $res['values']['DHCP_ntp_servers']);
$res = $run(['DHCP_ntp_servers' => '10.0.0.1,10.0.0.2,10.0.0.3,10.0.0.4'] + $good);
$t->check('four NTP servers are accepted, outside the subnet too', [] === $res['errors']);
foreach ([
    'five NTP servers' => '10.0.0.1,10.0.0.2,10.0.0.3,10.0.0.4,10.0.0.5',
    'a repeated NTP server' => '10.0.0.1,10.0.0.2,10.0.0.1',
    'a trailing comma' => '10.0.0.1,',
    'a leading comma' => ',10.0.0.1',
    'an empty entry' => '10.0.0.1,,10.0.0.2',
    'a host name' => 'pool.ntp.org',
    'an IPv6 address' => 'fd00::123',
    'a leading zero' => '10.0.0.01',
    'an octet over 255' => '10.0.0.256',
] as $what => $ntp) {
    $res = $run(['DHCP_ntp_servers' => $ntp] + $good);
    $t->check("NTP: $what is refused", 'invalid' === ($res['errors']['DHCP_ntp_servers'] ?? '') && [] === $res['values']);
}
// The DNS key is a list now: the same rule, and the placeholder stays whole.
$res = $run(['DHCP_dns_server_ip' => '192.0.2.2,8.8.8.8,8.8.4.4,1.1.1.1'] + $good);
$t->check('four DNS servers are accepted', [] === $res['errors'] && '192.0.2.2,8.8.8.8,8.8.4.4,1.1.1.1' === $res['values']['DHCP_dns_server_ip']);
foreach ([
    'five DNS servers' => '1.1.1.1,1.1.1.2,1.1.1.3,1.1.1.4,1.1.1.5',
    'a repeated DNS server' => '8.8.8.8,8.8.8.8',
    'a trailing comma' => '8.8.8.8,',
    'an empty entry' => '8.8.8.8,,1.1.1.1',
] as $what => $dns) {
    $res = $run(['DHCP_dns_server_ip' => $dns] + $good);
    $t->check("DNS: $what is refused", 'invalid' === ($res['errors']['DHCP_dns_server_ip'] ?? '') && [] === $res['values']);
}
$res = $run(['DHCP_dns_server_ip' => '#   No DNS address added,192.0.2.2'] + $good, $config(['DHCP_dns_server_ip' => '#   No DNS address added']));
$t->check('DNS: the placeholder plus an address is refused (a # is never accepted from the page)', 'bad_chars' === ($res['errors']['DHCP_dns_server_ip'] ?? ''));
$res = $run(['DHCP_dns_server_ip' => '192.0.2.2,#'] + $good);
$t->check('DNS: an address plus a # is refused', 'bad_chars' === ($res['errors']['DHCP_dns_server_ip'] ?? ''));
// The search list: 1 to 6 domains, each as the single domain rule.
$res = $run(['DHCP_domain_search' => 'Fog.Test,Example.ORG'] + $good);
$t->check('a search list is stored in lower case', [] === $res['errors'] && 'fog.test,example.org' === $res['values']['DHCP_domain_search']);
$res = $run(['DHCP_domain_search' => 'a.test,b.test,c.test,d.test,e.test,f.test'] + $good);
$t->check('six search domains are accepted', [] === $res['errors']);
foreach ([
    'seven search domains' => 'a.test,b.test,c.test,d.test,e.test,f.test,g.test',
    'a repeated domain' => 'a.test,b.test,a.test',
    'a repeat that differs in case' => 'a.test,A.TEST',
    'a trailing comma' => 'a.test,',
    'a leading comma' => ',a.test',
    'an empty entry' => 'a.test,,b.test',
    'a bad label' => 'a.test,-b.test',
    'an address' => 'a.test,192.0.2.1',
    'a label of 64 characters' => 'a.test,' . str_repeat('a', 64) . '.test',
    'a domain of 254 characters' => 'a.test,' . str_repeat('a.', 126) . 'bb',
] as $what => $sd) {
    $res = $run(['DHCP_domain_search' => $sd] + $good);
    $t->check("search list: $what is refused", isset($res['errors']['DHCP_domain_search']) && [] === $res['values']);
}

// ---- 3. Rules between fields -------------------------------------------
$res = $run(['DHCP_range_start' => '192.0.2.200', 'DHCP_range_end' => '192.0.2.100'] + $good);
$t->check('an IPv4 range with start after end is refused', 'range_order' === ($res['errors']['DHCP_range_end'] ?? ''));
$res = $run(['DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.100'] + $good);
$t->check('a range of one address is accepted', [] === $res['errors']);
$res = $run(['DHCP_range_start' => '192.0.2.2', 'DHCP_range_end' => '192.0.2.99'] + $good);
$t->check('the numeric order is used, not the text order', [] === $res['errors']);
$res = $run(['DHCP_range_end' => '192.0.3.5'] + $good);
$t->check('a range end outside the subnet is refused', 'outside_subnet' === ($res['errors']['DHCP_range_end'] ?? ''));
$res = $run(['DHCP_range_start' => '198.51.100.20', 'DHCP_range_end' => '198.51.100.30'] + $good);
$t->check('a range in the subnet of ANOTHER interface is refused', isset($res['errors']['DHCP_range_start']) && isset($res['errors']['DHCP_range_end']));
$res = $run(['DHCP_router' => '10.0.0.1'] + $good);
$t->check('a router outside the subnet is refused', 'outside_subnet' === ($res['errors']['DHCP_router'] ?? ''));
$res = $run(['DHCP_dns_server_ip' => '8.8.8.8'] + $good);
$t->check('a DNS server outside the subnet is accepted (it is often external)', [] === $res['errors']);
$res = $run(['DHCP_range_start' => '', 'DHCP_range_end' => ''] + $good);
$t->check('an empty IPv4 pool is refused', 'required' === ($res['errors']['DHCP_range_start'] ?? '') && 'required' === ($res['errors']['DHCP_range_end'] ?? ''));
$res = $run($good, $config(['NET_interface' => 'eth9']));
$t->check('no subnet for the FOG interface: a pool is refused, not trusted', 'subnet_unknown' === ($res['errors']['DHCP_range_start'] ?? ''));
$res = $run($good, $config(['NET_interface' => '']));
$t->check('no FOG interface named: refused', 'subnet_unknown' === ($res['errors']['DHCP_range_start'] ?? ''));
// Two subnets on the interface: the server address picks one.
$two = [['name' => 'eth0', 'ipv4' => ['192.0.2.10/24', '203.0.113.10/24'], 'ipv6' => ['fd00::10/64']]];
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '203.0.113.20', 'DHCP_range_end' => '203.0.113.30', 'DHCP_router' => '192.0.2.1'] + $good,
    $config(['NET_fog_server_ip' => '192.0.2.10']),
    $two
);
$t->check('with two subnets and a server address, only the server\'s subnet counts', isset($res['errors']['DHCP_range_start']) && !isset($res['errors']['DHCP_router']));
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '203.0.113.20', 'DHCP_range_end' => '203.0.113.30', 'DHCP_router' => '203.0.113.1'] + $good,
    $config(),
    $two
);
$t->check('with two subnets and no server address, either subnet counts', [] === $res['errors']);
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '203.0.113.20', 'DHCP_range_end' => '192.0.2.30'] + $good,
    $config(),
    $two
);
$t->check('a range with its ends in two subnets is still ordered: refused', isset($res['errors']['DHCP_range_end']));
// The installer declares its subnet from NET_fog_server_ip and
// NET_subnet_mask. When the interface's live prefix is wider (/16 here) but
// the saved mask is /24, a pool in the /16 but outside the /24 would make ISC
// fail with "range not in subnet". The saved pair wins.
$wide = [['name' => 'eth0', 'ipv4' => ['10.0.0.5/16'], 'ipv6' => ['fd00::10/64']]];
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '10.0.5.10', 'DHCP_range_end' => '10.0.5.50', 'DHCP_router' => '10.0.0.1'] + $good,
    $config(['NET_fog_server_ip' => '10.0.0.5', 'NET_subnet_mask' => '255.255.255.0']),
    $wide
);
$t->check(
    'the installer\'s saved mask decides the subnet, not the live prefix: a pool outside it is refused',
    'outside_subnet' === ($res['errors']['DHCP_range_start'] ?? '')
    && !isset($res['errors']['DHCP_router'])
);
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '10.0.0.10', 'DHCP_range_end' => '10.0.0.50', 'DHCP_router' => '10.0.0.1'] + $good,
    $config(['NET_fog_server_ip' => '10.0.0.5', 'NET_subnet_mask' => '255.255.255.0']),
    $wide
);
$t->check('a pool inside the saved subnet is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(
    ['DHCP_range_start' => '10.0.5.10', 'DHCP_range_end' => '10.0.5.50', 'DHCP_router' => '10.0.0.1'] + $good,
    $config(['NET_fog_server_ip' => '10.0.0.5', 'NET_subnet_mask' => '255.0.255.0']),
    $wide
);
$t->check('a mask that is not contiguous is ignored: the interface prefix is used', [] === $res['errors']);

$res = $run(['DHCP6_range_start' => 'fd00::1ff', 'DHCP6_range_end' => 'fd00::100'] + $good);
$t->check('an IPv6 range with start after end is refused', 'range_order' === ($res['errors']['DHCP6_range_end'] ?? ''));
$res = $run(['DHCP6_range_end' => ''] + $good);
$t->check('half an IPv6 range (no end) is refused', 'v6_range_pair' === ($res['errors']['DHCP6_range_end'] ?? ''));
$res = $run(['DHCP6_range_start' => ''] + $good);
$t->check('half an IPv6 range (no start) is refused', 'v6_range_pair' === ($res['errors']['DHCP6_range_start'] ?? ''));
$res = $run(['DHCP6_stateless' => 'yes'] + $good);
$t->check('stateless DHCPv6 with an IPv6 pool is refused (installfog.sh)', 'stateless_and_range' === ($res['errors']['DHCP6_stateless'] ?? ''));
$res = $run(['DHCP6_stateless' => 'yes', 'DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $good);
$t->check('stateless DHCPv6 without a pool is accepted, with RA', [] === $res['errors']);
$res = $run(['DHCP6_ra' => 'router', 'DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $good);
$t->check('RA with no pool and not stateless is refused (installfog.sh)', 'ra_needs_pool' === ($res['errors']['DHCP6_ra'] ?? ''));
$res = $run(['DHCP_dnsmasq_dns' => ''] + $good);
$t->check('a local domain with DNS off is refused (installfog.sh)', 'domain_needs_dns' === ($res['errors']['DHCP_dnsmasq_domain'] ?? ''));
$res = $run(['DHCP_dnsmasq_dns' => '', 'DHCP_dnsmasq_domain' => ''] + $good);
$t->check('DNS off with no domain is accepted', [] === $res['errors']);
$res = $run(['DHCP6_dns' => 'fd00::53', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_ra' => ''] + $good);
$t->check('a DHCPv6 DNS list with no pool is accepted: the installer only warns', [] === $res['errors']);

// Kea: clearing a set IPv6 range is accepted. configureDHCP6() turns kea-dhcp6
// off and moves FOG's config aside (tests/dhcp-dnsmasq.test.sh runs that).
$kea = [
    'DHCP_range_start' => '192.0.2.100', 'DHCP_range_end' => '192.0.2.200',
    'DHCP_router' => '192.0.2.1', 'DHCP_dns_server_ip' => '192.0.2.2',
    'DHCP_lease_time' => '', 'DHCP_ntp_servers' => '', 'DHCP_domain_search' => '',
    'DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff', 'DHCP6_dns' => '',
    'DHCP6_boot_only' => '',
];
$keaSet = $config(['DHCP_engine' => 'kea', 'DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff']);
$res = NetworkSettings::validate(['DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $kea, $keaSet, $ifaces);
$t->check(
    'kea: clearing a set IPv6 range is accepted, and stores both ends empty',
    [] === $res['errors'] && '' === $res['values']['DHCP6_range_start'] && '' === $res['values']['DHCP6_range_end']
);
$res = NetworkSettings::validate($kea, $keaSet, $ifaces);
$t->check('kea: keeping the range is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(['DHCP6_range_start' => 'fd00::110', 'DHCP6_range_end' => 'fd00::1f0'] + $kea, $keaSet, $ifaces);
$t->check('kea: changing the range is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(
    ['DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $kea,
    $config(['DHCP_engine' => 'kea']),
    $ifaces
);
$t->check('kea: an empty range submitted when none is set is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(
    ['DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $kea,
    $config(['DHCP_engine' => 'kea', 'DHCP6_range_start' => 'fd00::100']),
    $ifaces
);
$t->check('kea: a range with one key set now, submitted empty, is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(
    ['DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_stateless' => '', 'DHCP6_ra' => '', 'DHCP6_slaac' => '', 'DHCP_dnsmasq_dns' => '', 'DHCP_dnsmasq_domain' => ''] + $kea,
    $config(['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff']),
    $ifaces
);
$t->check('dnsmasq: clearing a set IPv6 range is accepted', [] === $res['errors']);
$res = NetworkSettings::validate(['DHCP6_range_end' => ''] + $kea, $keaSet, $ifaces);
$t->check(
    'kea: half a range is still a v6_range_pair',
    'v6_range_pair' === ($res['errors']['DHCP6_range_end'] ?? '')
);

// SLAAC (#2267 phase 4a): editable on dnsmasq, with the installer's rules
// (bin/installfog.sh, --dhcp6-slaac): a stateful pool, router advertisements,
// and no stateless DHCPv6.
$res = $run(['DHCP6_slaac' => 'yes'] + $good);
$t->check('slaac with a pool and RA is accepted and stored as yes', [] === $res['errors'] && 'yes' === $res['values']['DHCP6_slaac']);
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_ra' => ''] + $good);
$t->check('slaac without RA is refused with slaac_needs_ra', 'slaac_needs_ra' === ($res['errors']['DHCP6_slaac'] ?? '') && [] === $res['values']);
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_ra' => 'prefix'] + $good);
$t->check('slaac without a pool is refused with slaac_needs_pool', 'slaac_needs_pool' === ($res['errors']['DHCP6_slaac'] ?? ''));
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_stateless' => 'yes'] + $good);
$t->check('slaac with stateless is refused with slaac_and_stateless', 'slaac_and_stateless' === ($res['errors']['DHCP6_slaac'] ?? ''));
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_stateless' => 'yes'] + $good);
$t->check('slaac with stateless and a pool: the stateless/pool error shows, and only it', 'stateless_and_range' === ($res['errors']['DHCP6_stateless'] ?? '') && !isset($res['errors']['DHCP6_slaac']));
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_range_end' => ''] + $good);
$t->check('slaac with half a pool shows only the pool error', 'v6_range_pair' === ($res['errors']['DHCP6_range_end'] ?? '') && !isset($res['errors']['DHCP6_slaac']));
$res = $run(['DHCP6_slaac' => 'yes', 'DHCP6_ra' => '', 'DHCP6_range_start' => 'fd00:dead:0:9::100', 'DHCP6_range_end' => 'fd00:dead:0:9::1ff'] + $good);
$t->check(
    'slaac with a range that failed its own check and no RA shows only the range errors',
    'outside_subnet' === ($res['errors']['DHCP6_range_start'] ?? '') && !isset($res['errors']['DHCP6_slaac']) && !isset($res['errors']['DHCP6_ra'])
);
$res = $run(['DHCP6_slaac' => 'no'] + $good);
$t->check('slaac "no" is refused: it would read as on to the installer', 'invalid' === ($res['errors']['DHCP6_slaac'] ?? ''));
$res = $run(['DHCP6_slaac' => '', 'DHCP6_ra' => ''] + $good);
$t->check('slaac off needs nothing', [] === $res['errors']);
foreach (['kea', 'isc'] as $engine) {
    $in = array_intersect_key($good, array_flip(NetworkSettings::ENGINES[$engine])) + ['DHCP6_slaac' => ''];
    $res = $run($in, $config(['DHCP_engine' => $engine]));
    $t->check("$engine: DHCP6_slaac is not editable", 'not_editable' === ($res['errors']['DHCP6_slaac'] ?? ''));
}

// DHCPv6 addresses for network boot clients only (#2267, bin/installfog.sh
// --dhcp6-boot-only): a stateful pool, no stateless DHCPv6, and on dnsmasq
// with router advertisements on, SLAAC too (FOG's RA would otherwise send M
// without A and leave the other clients no address).
$bootOnly = ['DHCP6_boot_only' => 'yes', 'DHCP6_slaac' => 'yes'];
$res = $run($bootOnly + $good);
$t->check('boot-only with a pool, RA and SLAAC is accepted and stored as yes', [] === $res['errors'] && 'yes' === $res['values']['DHCP6_boot_only']);
$res = $run(['DHCP6_boot_only' => 'yes'] + $good);
$t->check('boot-only on dnsmasq with RA on and no SLAAC is refused with boot_only_needs_slaac', 'boot_only_needs_slaac' === ($res['errors']['DHCP6_boot_only'] ?? '') && [] === $res['values']);
$res = $run(['DHCP6_boot_only' => 'yes', 'DHCP6_ra' => ''] + $good);
$t->check('boot-only on dnsmasq with RA off is accepted without SLAAC (the router sends the flags)', [] === $res['errors']);
$res = $run($bootOnly + ['DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_ra' => ''] + $good);
$t->check('boot-only without a pool is refused with boot_only_needs_pool', 'boot_only_needs_pool' === ($res['errors']['DHCP6_boot_only'] ?? ''));
$res = $run($bootOnly + ['DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_stateless' => 'yes'] + $good);
$t->check('boot-only with stateless is refused with boot_only_and_stateless', 'boot_only_and_stateless' === ($res['errors']['DHCP6_boot_only'] ?? ''));
$res = $run(['DHCP6_boot_only' => 'yes', 'DHCP6_stateless' => 'yes'] + $good);
$t->check('boot-only with stateless and a pool: the stateless/pool error shows, and boot-only adds no second one', 'stateless_and_range' === ($res['errors']['DHCP6_stateless'] ?? '') && !isset($res['errors']['DHCP6_boot_only']));
$res = $run($bootOnly + ['DHCP6_range_end' => ''] + $good);
$t->check('boot-only with half a pool shows only the pool error', 'v6_range_pair' === ($res['errors']['DHCP6_range_end'] ?? '') && !isset($res['errors']['DHCP6_boot_only']));
$res = $run(['DHCP6_boot_only' => 'no'] + $good);
$t->check('boot-only "no" is refused: it would read as on to the installer', 'invalid' === ($res['errors']['DHCP6_boot_only'] ?? ''));
$res = $run(['DHCP6_boot_only' => ''] + $good);
$t->check('boot-only off needs nothing', [] === $res['errors']);
$keaIn = array_intersect_key($good, array_flip(NetworkSettings::ENGINES['kea']));
$res = $run(['DHCP6_boot_only' => 'yes'] + $keaIn, $config(['DHCP_engine' => 'kea']));
$t->check('kea: boot-only is accepted without SLAAC (the router sends the flags)', [] === $res['errors'] && 'yes' === $res['values']['DHCP6_boot_only']);
$res = $run(['DHCP6_boot_only' => 'yes', 'DHCP6_range_start' => '', 'DHCP6_range_end' => ''] + $keaIn, $config(['DHCP_engine' => 'kea']));
$t->check('kea: boot-only without a pool is refused with boot_only_needs_pool', 'boot_only_needs_pool' === ($res['errors']['DHCP6_boot_only'] ?? ''));
$in = array_intersect_key($good, array_flip(NetworkSettings::ENGINES['isc'])) + ['DHCP6_boot_only' => ''];
$res = $run($in, $config(['DHCP_engine' => 'isc']));
$t->check('isc: DHCP6_boot_only is not editable', 'not_editable' === ($res['errors']['DHCP6_boot_only'] ?? ''));

// The installer's "off" is "", not "no": it tests DHCP6_stateless with -n, and
// the stateless/pool block of bin/installfog.sh drops a saved pool when the
// value is not empty. tests/dhcp-dnsmasq.test.sh runs that block with the value
// stored here.
$cfg = $config(
    [
        'DHCP6_stateless' => '',
        'DHCP6_ra' => 'prefix',
        'DHCP_dnsmasq_dns' => 'yes',
        'DHCP_dnsmasq_domain' => 'fog.test',
        'DHCP_range_start' => '192.0.2.100',
        'DHCP_range_end' => '192.0.2.200',
        'DHCP_router' => '192.0.2.1',
        'DHCP_dns_server_ip' => '192.0.2.2',
        'DHCP6_range_start' => 'fd00::100',
        'DHCP6_range_end' => 'fd00::1ff',
        'DHCP6_dns' => 'fd00::53',
    ]
);
$unchanged = NetworkSettings::currentValues($cfg);
$res = $run($unchanged, $cfg);
$t->check(
    'an unchanged save, stateless off and a pool set, stores DHCP6_stateless as "" (not "no")',
    [] === $res['errors'] && '' === $res['values']['DHCP6_stateless']
    && 'fd00::100' === $res['values']['DHCP6_range_start']
    && '' === $unchanged['DHCP6_stateless']
);
$res = $run(['DHCP6_stateless' => 'no'] + $unchanged, $cfg);
$t->check('"no" is not a yes/no value: it would read as on to the installer', 'invalid' === ($res['errors']['DHCP6_stateless'] ?? ''));
$res = $run(['DHCP_dnsmasq_dns' => 'yes'] + $unchanged, $cfg);
$t->check('the yes/no on-value is "yes"', [] === $res['errors'] && 'yes' === $res['values']['DHCP_dnsmasq_dns']);
$t->check(
    'the enumerated types are one list: yes/no is yes or "", RA is "", prefix or router',
    ['yes', ''] === $consts['ENUMS']['yesno'] && ['', 'prefix', 'router'] === $consts['ENUMS']['ra']
);
$t->check(
    'unavailable() names why nothing is editable, and is the one source of those codes',
    'dhcp_not_managed' === NetworkSettings::unavailable($config(['DHCP_enabled' => 'no']))
    && 'engine_unknown' === NetworkSettings::unavailable($config(['DHCP_engine' => 'dhcpd']))
    && '' === NetworkSettings::unavailable($config())
);

// The IPv6 pool must sit in one /64 that holds an address of the FOG interface
// (the installer: "no IPv6 address in the /64").
$res = $run(['DHCP6_range_start' => 'fd00:dead:0:9::100', 'DHCP6_range_end' => 'fd00:dead:0:9::1ff'] + $good);
$t->check(
    'an IPv6 pool outside every /64 of the interface is refused, on both ends',
    'outside_subnet' === ($res['errors']['DHCP6_range_start'] ?? '') && 'outside_subnet' === ($res['errors']['DHCP6_range_end'] ?? '')
);
$res = $run(['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00:0:0:1::1ff'] + $good);
$t->check(
    'an IPv6 pool with its ends in two different /64s is refused on the end',
    'outside_subnet' === ($res['errors']['DHCP6_range_end'] ?? '') && !isset($res['errors']['DHCP6_range_start'])
);
$both = [['name' => 'eth0', 'ipv4' => ['192.0.2.10/24'], 'ipv6' => ['fd00::10/64', 'fd00:0:0:1::10/64']]];
$res = NetworkSettings::validate(['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00:0:0:1::1ff'] + $good, $config(), $both);
$t->check(
    'two /64s, both on the interface: the pool still has to stay in one',
    'outside_subnet' === ($res['errors']['DHCP6_range_end'] ?? '')
);
$res = $run(['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff'] + $good);
$t->check('a good IPv6 pool, in the /64 of an interface address, is accepted', [] === $res['errors']);
$res = $run($good, $config(['NET_interface' => 'eth1']));
$t->check('an interface with no IPv6 address: a pool is refused as subnet_unknown', 'subnet_unknown' === ($res['errors']['DHCP6_range_start'] ?? '') && 'subnet_unknown' === ($res['errors']['DHCP6_range_end'] ?? ''));
$ll = [['name' => 'eth0', 'ipv4' => ['192.0.2.10/24'], 'ipv6' => ['fe80::10/64']]];
$res = NetworkSettings::validate(['DHCP6_range_start' => 'fe80::100', 'DHCP6_range_end' => 'fe80::1ff'] + $good, $config(), $ll);
$t->check('a link-local address does not make a /64 for a pool: the installer counts global addresses', 'subnet_unknown' === ($res['errors']['DHCP6_range_start'] ?? ''));
$res = $run(['DHCP6_range_start' => '', 'DHCP6_range_end' => '', 'DHCP6_ra' => ''] + $good, $config(['NET_interface' => 'eth1']));
$t->check('no IPv6 pool: no /64 rule runs, so an interface with no IPv6 address is fine', !isset($res['errors']['DHCP6_range_start']) && !isset($res['errors']['DHCP6_range_end']));

// The installer writes a comment for a router or DNS the administrator
// declined. It stops the installer asking again, so an empty field keeps it.
$note = $config(['DHCP_router' => '#   No router address added', 'DHCP_dns_server_ip' => '#   No DNS address added']);
$res = $run(['DHCP_router' => '', 'DHCP_dns_server_ip' => ''] + $good, $note);
$t->check(
    'an empty router and DNS keep the installer\'s placeholder unchanged',
    [] === $res['errors']
    && '#   No router address added' === $res['values']['DHCP_router']
    && '#   No DNS address added' === $res['values']['DHCP_dns_server_ip']
);
$res = $run(['DHCP_router' => '192.0.2.1', 'DHCP_dns_server_ip' => '192.0.2.2'] + $good, $note);
$t->check('an address replaces the placeholder', [] === $res['errors'] && '192.0.2.1' === $res['values']['DHCP_router'] && '192.0.2.2' === $res['values']['DHCP_dns_server_ip']);
foreach (['#', '#   No router address added', '192.0.2.1#'] as $hash) {
    $res = $run(['DHCP_router' => $hash, 'DHCP_dns_server_ip' => $hash] + $good, $note);
    $t->check(
        "a '#' in the input is still refused ($hash)",
        'bad_chars' === ($res['errors']['DHCP_router'] ?? '') && 'bad_chars' === ($res['errors']['DHCP_dns_server_ip'] ?? '') && [] === $res['values']
    );
}
$res = $run(['DHCP_router' => '', 'DHCP_dns_server_ip' => ''] + $good);
$t->check('with no placeholder in the config, an empty router stays empty', [] === $res['errors'] && '' === $res['values']['DHCP_router']);
$res = $run(['DHCP_range_start' => '', 'DHCP_range_end' => ''] + $good, $config(['DHCP_range_start' => '#x']));
$t->check('a placeholder is for the router and DNS only: an empty pool is still required', 'required' === ($res['errors']['DHCP_range_start'] ?? ''));

// ---- 4. The engine decides which keys exist -----------------------------
$keaKeys = ['DHCP_range_start', 'DHCP_range_end', 'DHCP_router', 'DHCP_dns_server_ip', 'DHCP_lease_time', 'DHCP_ntp_servers', 'DHCP_domain_search', 'DHCP6_range_start', 'DHCP6_range_end', 'DHCP6_dns', 'DHCP6_boot_only'];
$iscKeys = ['DHCP_range_start', 'DHCP_range_end', 'DHCP_router', 'DHCP_dns_server_ip', 'DHCP_lease_time', 'DHCP_ntp_servers', 'DHCP_domain_search'];
$t->check('kea edits the IPv4 pool, router, DNS, lease time, NTP, search list and the IPv6 pool and DNS', $keaKeys === NetworkSettings::editableKeys($config(['DHCP_engine' => 'kea'])));
$t->check('isc edits the IPv4 pool, router, DNS, lease time, NTP and the search list', $iscKeys === NetworkSettings::editableKeys($config(['DHCP_engine' => 'isc'])));
$t->check('the engine name is case-folded, as the installer folds it', $iscKeys === NetworkSettings::editableKeys($config(['DHCP_engine' => 'ISC'])));
$kea = array_intersect_key($good, array_flip($keaKeys));
$isc = array_intersect_key($good, array_flip($iscKeys));
$res = $run($kea, $config(['DHCP_engine' => 'kea']));
$t->check('kea: its own keys are accepted', [] === $res['errors'] && $kea === $res['values']);
$res = $run($isc, $config(['DHCP_engine' => 'isc']));
$t->check('isc: its own keys are accepted', [] === $res['errors'] && $isc === $res['values']);
foreach (['DHCP6_stateless' => '', 'DHCP6_ra' => '', 'DHCP6_slaac' => '', 'DHCP_dnsmasq_dns' => '', 'DHCP_dnsmasq_domain' => ''] as $key => $val) {
    $res = $run([$key => $val] + $kea, $config(['DHCP_engine' => 'kea']));
    $t->check("kea: $key is not editable, so it is refused even with a harmless value", 'not_editable' === ($res['errors'][$key] ?? '') && [] === $res['values']);
}
foreach (['DHCP6_range_start' => 'fd00::100', 'DHCP6_range_end' => 'fd00::1ff', 'DHCP6_dns' => 'fd00::53', 'DHCP6_ra' => ''] as $key => $val) {
    $res = $run([$key => $val] + $isc, $config(['DHCP_engine' => 'isc']));
    $t->check("isc: $key is not editable, so it is refused", 'not_editable' === ($res['errors'][$key] ?? ''));
}
$proxy = $config(['DHCP_proxy' => 'yes']);
$t->check(
    'dnsmasq proxyDHCP: the pool, router and DNS are not editable (no pool exists)',
    [] === array_intersect(NetworkSettings::V4_KEYS, NetworkSettings::editableKeys($proxy))
    && in_array('DHCP6_ra', NetworkSettings::editableKeys($proxy), true)
);
$t->check(
    'dnsmasq proxyDHCP: the lease time, NTP servers and search list are not editable either; SLAAC still is',
    [] === array_intersect(['DHCP_lease_time', 'DHCP_ntp_servers', 'DHCP_domain_search'], NetworkSettings::editableKeys($proxy))
    && [] === array_diff(['DHCP_lease_time', 'DHCP_ntp_servers', 'DHCP_domain_search'], NetworkSettings::V4_KEYS)
    && in_array('DHCP6_slaac', NetworkSettings::editableKeys($proxy), true)
);
$res = $run(['DHCP_range_start' => '192.0.2.100'] + array_diff_key($good, array_flip(NetworkSettings::V4_KEYS)), $proxy);
$t->check('dnsmasq proxyDHCP: a pool is refused', 'not_editable' === ($res['errors']['DHCP_range_start'] ?? ''));
foreach (['DHCP_enabled' => 'yes', 'DHCP_engine' => 'dnsmasq', 'NET_interface' => 'eth0'] as $key => $val) {
    $res = $run([$key => $val] + $good);
    $t->check("$key is read-only, so it is refused when submitted", 'not_editable' === ($res['errors'][$key] ?? ''));
}
$res = $run(['evil' => 'x', 'DHCP_proxy' => 'yes', 'dhcp_script' => '/bin/sh'] + $good);
$t->check(
    'an unknown key is refused (DHCP_proxy and DHCP6_slaac are the installer\'s, not this page\'s)',
    'unknown_key' === ($res['errors']['evil'] ?? '')
    && 'unknown_key' === ($res['errors']['DHCP_proxy'] ?? '')
    && 'unknown_key' === ($res['errors']['dhcp_script'] ?? '')
);
$res = $run(["x\ny=z" => 'x'] + $good);
$t->check('a hostile key name is reported as "*", never echoed', isset($res['errors']['*']) && !isset($res['errors']["x\ny=z"]));
$res = $run([0 => 'x'] + $good);
$t->check('a numeric key is refused', isset($res['errors']['*']));
$short = $good;
unset($short['DHCP6_ra']);
$res = $run($short);
$t->check('a missing key is an error, not a default', 'missing' === ($res['errors']['DHCP6_ra'] ?? ''));
$res = $run($good, $config(['DHCP_enabled' => 'no']));
$t->check('DHCP not managed by FOG: nothing is editable', 'dhcp_not_managed' === ($res['errors']['DHCP_enabled'] ?? '') && [] === NetworkSettings::editableKeys($config(['DHCP_enabled' => 'no'])));
$res = $run($good, $config(['DHCP_engine' => 'dhcpd']));
$t->check('an engine FOG does not know: nothing is editable', 'engine_unknown' === ($res['errors']['DHCP_engine'] ?? ''));
$res = $run($good, []);
$t->check('no settings file: nothing is editable', isset($res['errors']['DHCP_enabled']) && [] === NetworkSettings::editableKeys([]));

// ---- The form's values ------------------------------------------------------
$cur = NetworkSettings::currentValues(
    $config(['DHCP_router' => '#   No router address added', 'DHCP6_stateless' => 'yes', 'DHCP6_ra' => 'prefix', 'DHCP_dnsmasq_dns' => ''])
);
$t->check(
    'currentValues: a "#" comment shows empty, yes/no is "yes" or "" (the installer\'s off), and only editable keys are returned',
    '' === $cur['DHCP_router'] && 'yes' === $cur['DHCP6_stateless'] && '' === $cur['DHCP_dnsmasq_dns']
    && 'prefix' === $cur['DHCP6_ra'] && array_keys($cur) === NetworkSettings::ENGINES['dnsmasq']
);

// ---- 5. One rule for both sides: the loader keeps what the web accepts ------
// Each accepted value set is written as .fognetwork lines and read back through
// NetworkServices::config(), whose type checks are those of the installer's
// loadNetworkSettings() (tests/fognetwork-file.test.sh runs the bash side). A
// value config() drops is a value the installer would skip with a warning.
$tmp = tempnam(sys_get_temp_dir(), 'fognet');
$lose = [];
$count = 0;
foreach ($accepted as $values) {
    $lines = '';
    foreach ($values as $key => $val) {
        $lines .= $key . "='" . $val . "'\n";
    }
    file_put_contents($tmp, $lines);
    $back = (new NetworkServices('/nonexistent', '/nonexistent', $tmp))->config();
    foreach ($values as $key => $val) {
        $count++;
        if (!array_key_exists($key, $back) || $back[$key] !== $val) {
            $lose[$key . '=' . $val] = true;
        }
    }
}
$t->check(
    "every value the validator accepted ($count in " . count($accepted) . ' sets) survives the loader' . ($lose ? ' (lost: ' . implode(', ', array_keys($lose)) . ')' : ''),
    $count > 100 && [] === $lose
);
// A control: the loader does drop a bad value, so the check above can fail.
file_put_contents($tmp, "DHCP_range_start='192.0.2.300'\nDHCP6_ra='both'\nDHCP_dnsmasq_domain='Fog.Test'\nDHCP6_dns='fd00::1,'\n");
$back = (new NetworkServices('/nonexistent', '/nonexistent', $tmp))->config();
$t->check('control: the loader drops an octet over 255, an RA mode, an upper-case domain and a list with an empty entry', [] === $back);
// The keys the page edits are all keys the loader knows, with the same type name.
$known = (new \ReflectionClass(NetworkServices::class))->getConstant('TYPES');
$t->check(
    'every editable key is a key NetworkServices::config() accepts',
    [] === array_diff(array_keys(NetworkSettings::FIELDS), array_keys($known))
);
// The two keys the page does not edit but must not break: the service name and
// the router placeholder stay as the installer wrote them.
file_put_contents($tmp, "DHCP_service_name='fog-dnsmasq.service'\nDHCP_router='#   No router address added'\nNET_interface='eth0'\n");
$back = (new NetworkServices('/nonexistent', '/nonexistent', $tmp))->config();
$cur = NetworkSettings::currentValues($back + $config());
$t->check(
    'the service name and the router placeholder are read, and the placeholder shows as an empty router',
    'fog-dnsmasq.service' === $back['DHCP_service_name'] && 'eth0' === $back['NET_interface'] && '' === $cur['DHCP_router']
);
@unlink($tmp);

$t->finish();
