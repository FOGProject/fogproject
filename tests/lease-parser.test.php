<?php
/**
 * LeaseParser turns the three DHCP lease file formats into rows.
 *
 * #2267 phase 2. The DHCP Leases page is only as honest as these three
 * parsers, and the lease files are not trusted: a DHCP client chooses its own
 * hostname. So each format is pinned for what it keeps and for what it drops:
 * a later row for the same address wins, a released, declined or inactive
 * lease is not shown, an expiry of 0 or "never" is null, a MAC is normalized,
 * and a hostile hostname loses its control characters and is cut to the
 * column.
 *
 * The fixtures in tests/fixtures/netleases/ keep each engine's own layout and
 * use documentation addresses only: 192.0.2.0/24 (RFC 5737), 2001:db8::/32
 * (RFC 3849) and 02:00:00:xx:xx:xx MACs (locally administered).
 *
 * Usage: php tests/lease-parser.test.php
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

use FOG\Net\LeaseParser;

require __DIR__ . '/lib/fog-test-harness.php';
require dirname(__DIR__) . '/packages/web/src/Net/LeaseParser.php';

$fx = __DIR__ . '/fixtures/netleases';
$t = new FogChecks();

/**
 * The rows of a parse, keyed by address.
 *
 * @param array $rows parser output
 *
 * @return array
 */
function byAddress(array $rows)
{
    $out = [];
    foreach ($rows as $r) {
        $out[$r['address']] = $r;
    }
    return $out;
}

// ---- dnsmasq ----------------------------------------------------------
$rows = LeaseParser::dnsmasq((string)file_get_contents($fx . '/dnsmasq.leases'));
$a = byAddress($rows);
$t->check('dnsmasq: 4 v4 + 3 v6 leases, the bad lines dropped', count($rows) === 7);
$t->check(
    'dnsmasq: v4 row has family, mac, hostname, expiry',
    $a['192.0.2.50'] === [
        'family' => 'v4',
        'address' => '192.0.2.50',
        'mac' => '02:00:00:aa:bb:01',
        'duid' => '',
        'hostname' => 'labpc01',
        'expires' => 1796000000,
    ]
);
$t->check('dnsmasq: a * hostname is empty', $a['192.0.2.51']['hostname'] === '');
$t->check('dnsmasq: expiry 0 is infinite (null)', $a['192.0.2.52']['expires'] === null);
$t->check('dnsmasq: an upper-case MAC is lower-cased', $a['192.0.2.53']['mac'] === '02:00:00:aa:bb:04');
$t->check('dnsmasq: a line whose address is not an address is dropped', !isset($a['not-an-address']));
$t->check(
    'dnsmasq: a duid line switches to v6, and the v6 row carries the client DUID',
    $a['2001:db8::50'] === [
        'family' => 'v6',
        'address' => '2001:db8::50',
        'mac' => '',
        'duid' => '00:01:00:01:2b:44:55:66:02:00:00:00:00:02',
        'hostname' => 'v6pc',
        'expires' => 1796000400,
    ]
);
$t->check('dnsmasq: a T-prefixed IAID and an upper-case address parse', isset($a['2001:db8::51']));
$t->check('dnsmasq: v6 expiry 0 is infinite', $a['2001:db8::52']['expires'] === null);
$t->check('dnsmasq: the duid line itself is not a lease', !isset($a['00:01:00:01:2b:11:22:33:02:00:00:00:00:01']));
$t->check('dnsmasq: empty text gives no rows', LeaseParser::dnsmasq('') === []);

// ---- Kea --------------------------------------------------------------
$rows = LeaseParser::keaCsv((string)file_get_contents($fx . '/kea-leases4.csv'));
$a = byAddress($rows);
$t->check('kea4: 3 live leases (declined, expired and released dropped)', count($rows) === 3);
$t->check('kea4: a later row for the same address wins', $a['192.0.2.61']['hostname'] === 'labpc61-renewed' && $a['192.0.2.61']['expires'] === 1796009999);
$t->check('kea4: state 1 (declined) is dropped', !isset($a['192.0.2.62']));
$t->check('kea4: state 2 (expired-reclaimed) is dropped', !isset($a['192.0.2.63']));
$t->check('kea4: a later valid_lifetime 0 row (a release) removes the lease', !isset($a['192.0.2.64']));
$t->check(
    'kea4: the row has family, mac, no duid, hostname, expiry',
    $a['192.0.2.60'] === [
        'family' => 'v4',
        'address' => '192.0.2.60',
        'mac' => '02:00:00:cc:dd:01',
        'duid' => '',
        'hostname' => 'labpc60',
        'expires' => 1796000000,
    ]
);
$t->check('kea4: an upper-case MAC is lower-cased, an empty hostname stays empty', $a['192.0.2.65']['mac'] === '02:00:00:cc:dd:06' && $a['192.0.2.65']['hostname'] === '');
// Kea's cleanup run: the unchanged leases are in .2, the main file holds what
// changed since, and the files are given oldest first.
$files = [
    (string)file_get_contents($fx . '/kea-leases4.csv.2'),
    (string)file_get_contents($fx . '/kea-leases4.csv'),
];
$a = byAddress(LeaseParser::keaCsvFiles($files));
$t->check('kea files: a lease only in .2 is kept', isset($a['192.0.2.66']) && 'only-in-dot2' === $a['192.0.2.66']['hostname']);
$t->check('kea files: the main file wins over .2 for the same address', 'labpc60' === $a['192.0.2.60']['hostname']);
$t->check('kea files: a release in the main file removes a lease from .2', !isset($a['192.0.2.67']));
$t->check('kea files: 4 live leases in all', 4 === count($a));
$a = byAddress(LeaseParser::keaCsvFiles(array_reverse($files)));
$t->check('kea files: the order is what decides (.2 last makes its old row win)', 'old-labpc60' === $a['192.0.2.60']['hostname']);
$t->check('kea files: a file with no header adds nothing', 3 === count(LeaseParser::keaCsvFiles(["junk\n1,2\n", $files[1]])));
$rows = LeaseParser::keaCsv((string)file_get_contents($fx . '/kea-leases6.csv'));
$a = byAddress($rows);
$t->check('kea6: the declined lease is dropped, two remain', count($rows) === 2);
$t->check(
    'kea6: the row has family v6, the DUID, and the hwaddr when there is one',
    $a['2001:db8::60'] === [
        'family' => 'v6',
        'address' => '2001:db8::60',
        'mac' => '02:00:00:00:00:60',
        'duid' => '00:01:00:01:2b:aa:bb:cc:02:00:00:00:00:60',
        'hostname' => 'v6lab60',
        'expires' => 1796000000,
    ]
);
$t->check('kea6: no hwaddr leaves the MAC empty', $a['2001:db8::61']['mac'] === '');
$t->check('kea: text with no address column gives no rows', LeaseParser::keaCsv("a,b\n1,2\n") === []);
$t->check('kea: empty text gives no rows', LeaseParser::keaCsv('') === []);

// ---- ISC --------------------------------------------------------------
$rows = LeaseParser::isc((string)file_get_contents($fx . '/dhcpd.leases'));
$a = byAddress($rows);
$t->check('isc: 4 active leases (renewed and free and abandoned resolved)', count($rows) === 4);
$t->check(
    'isc: the row has the mac, the hostname and the UTC expiry',
    $a['192.0.2.70'] === [
        'family' => 'v4',
        'address' => '192.0.2.70',
        'mac' => '02:00:00:ee:ff:01',
        'duid' => '',
        'hostname' => 'labpc70',
        'expires' => gmmktime(22, 0, 0, 11, 26, 2026),
    ]
);
$t->check('isc: a later block for the same address wins', $a['192.0.2.71']['hostname'] === 'labpc71-renewed' && $a['192.0.2.71']['expires'] === gmmktime(23, 0, 0, 11, 26, 2026));
$t->check('isc: a later "binding state free" block removes the lease', !isset($a['192.0.2.72']));
$t->check('isc: "ends never" is null', array_key_exists('192.0.2.73', $a) && $a['192.0.2.73']['expires'] === null);
$t->check('isc: a lease with no client-hostname has an empty one', $a['192.0.2.73']['hostname'] === '');
$t->check('isc: a brace inside a hostname and a nested block do not end the block early', isset($a['192.0.2.74']) && $a['192.0.2.74']['hostname'] === 'brace {pc}');
$t->check('isc: "binding state abandoned" is dropped', !isset($a['192.0.2.75']));
$t->check('isc: server-duid and the header are not leases', count($a) === 4);
$t->check('isc: empty text gives no rows', LeaseParser::isc('') === []);
$t->check(
    'isc: an ia-na block (dhcpd6.leases) is skipped, and the lease after it still parses',
    count(LeaseParser::isc(
        "ia-na \"abc\" {\n  starts 1796000000;\n  iaaddr 2001:db8::1 {\n    binding state active;\n  }\n}\n"
        . "lease 192.0.2.80 {\n  binding state active;\n  hardware ethernet 02:00:00:ee:ff:80;\n}\n"
    )) === 1
);

// ---- MAC normalization ------------------------------------------------
$t->check('mac: upper case and dashes', LeaseParser::mac('02-00-00-AA-BB-01') === '02:00:00:aa:bb:01');
$t->check('mac: no separators', LeaseParser::mac('020000aabb01') === '02:00:00:aa:bb:01');
$t->check('mac: dotted', LeaseParser::mac('0200.00aa.bb01') === '02:00:00:aa:bb:01');
$t->check('mac: seven octets is not a MAC', LeaseParser::mac('ff:02:00:00:aa:bb:01') === '');
$t->check('mac: not hex is not a MAC', LeaseParser::mac('zz:00:00:aa:bb:01') === '');
$t->check('mac: empty', LeaseParser::mac('') === '');

// ---- Hostile input ----------------------------------------------------
$evil = "evil\x00\x1b[31m\x07\x7fhost";
$rows = LeaseParser::dnsmasq("1796000000 02:00:00:aa:bb:09 192.0.2.90 {$evil} *\n");
$t->check('hostile: control characters are dropped from a dnsmasq hostname', $rows[0]['hostname'] === 'evil[31mhost');
$rows = LeaseParser::keaCsv(
    "address,hwaddr,hostname\n192.0.2.91,02:00:00:aa:bb:0a,\"a\x07b\x1fc\"\n"
);
$t->check('hostile: control characters are dropped from a Kea hostname', $rows[0]['hostname'] === 'abc');
$rows = LeaseParser::isc(
    "lease 192.0.2.92 {\n  binding state active;\n  client-hostname \"a\x01b\";\n}\n"
);
$t->check('hostile: control characters are dropped from an ISC hostname', $rows[0]['hostname'] === 'ab');
$long = str_repeat('h', 4000);
$rows = LeaseParser::dnsmasq("1796000000 02:00:00:aa:bb:0b 192.0.2.93 {$long} *\n");
$t->check('hostile: an over-long hostname is cut to the column (255)', strlen($rows[0]['hostname']) === 255);
$rows = LeaseParser::dnsmasq("1796000000 02:00:00:aa:bb:0c 192.0.2.94 caf\xc3\xa9\xf0\x9f\x98\x80 *\n");
$t->check('hostile: multibyte characters are dropped, so the INSERT cannot fail on them', $rows[0]['hostname'] === 'caf');
$longDuid = implode(':', array_fill(0, 200, 'ab'));
$rows = LeaseParser::dnsmasq("duid 00:01\n1796000000 1 2001:db8::95 * {$longDuid}\n");
$t->check('hostile: an over-long DUID is cut to the column (255)', strlen($rows[0]['duid']) === 255);
$rows = LeaseParser::dnsmasq("duid 00:01\n1796000000 1 2001:db8::96 * <script>alert(1)</script>\n");
$t->check('hostile: a DUID that is not hex is dropped', $rows[0]['duid'] === '');
$rows = LeaseParser::dnsmasq("1796000000 02:00:00:aa:bb:0d 192.0.2.97<script> x *\n");
$t->check('hostile: an address with markup drops the row', $rows === []);
$rows = LeaseParser::dnsmasq("1796000000 not-a-mac 192.0.2.98 x *\n");
$t->check('hostile: a MAC that is not a MAC becomes empty', $rows[0]['mac'] === '');

$t->finish();
