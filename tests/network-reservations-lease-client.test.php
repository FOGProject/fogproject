<?php
/**
 * The client that the Reserve button prefills from a DHCP lease row.
 *
 * #2267 phase 4b. An IPv6 lease is reserved by its DUID. Kea records a MAC for
 * a v6 lease too (LeaseParser), so a v6 row must never prefill the MAC. A v4
 * lease keeps the MAC, and the DUID only when it has no MAC.
 *
 * Usage: php tests/network-reservations-lease-client.test.php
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

use FOG\Pages\NetworkManagement as P;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-reservations-lease-client');
FogTestHarness::fakeDb();
$t = new FogChecks();

$mac = 'aa:bb:cc:dd:ee:01';
$duid = '00:01:00:01:2b:4c:5d:6e:aa:bb:cc:dd:ee:01';
$t->check('a v6 lease with a MAC and a DUID prefills the DUID, never the MAC', $duid === P::leaseClient('v6', $mac, $duid));
$t->check('a v6 lease with only a DUID prefills the DUID', $duid === P::leaseClient('v6', '', $duid));
$t->check('a v6 lease with a MAC and no DUID prefills nothing, never the MAC', '' === P::leaseClient('v6', $mac, ''));
$t->check('a v4 lease prefills the MAC', $mac === P::leaseClient('v4', $mac, $duid));
$t->check('a v4 lease with no MAC prefills nothing', '' === P::leaseClient('v4', '', $duid));
$t->check(
    'getnetleases() builds the Reserve prefill through leaseClient(), and the JS prefills from it',
    false !== strpos(
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/NetworkManagement.php'),
        "'reserveClient' => self::leaseClient("
    ) && false !== strpos(
        (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/network/fog.network.netreservations.js'),
        'client: row.reserveClient'
    )
);
// The address half: on ISC a lease address is in the pool, which ISC refuses
// for a reservation. NetworkReservations::suggestV4() is pinned by the
// validator test; this pins that the button actually uses it.
$pageSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/NetworkManagement.php');
$jsSrc = (string)file_get_contents(dirname(__DIR__) . '/packages/web/management/js/fog/network/fog.network.netreservations.js');
$t->check(
    'getnetleases() prefills the address through suggestV4(), and the JS prefills from it and shows the note',
    false !== strpos($pageSrc, 'NetworkReservations::suggestV4(')
        && false !== strpos($pageSrc, "'reserveAddress' => \$reserveAddress")
        && false !== strpos($pageSrc, 'id="reservation-address-note"')
        && false !== strpos($jsSrc, 'address: row.reserveAddress || row.address')
        && false !== strpos($jsSrc, "\$('#reservation-address-note').toggleClass('d-none', !row.addressMoved)")
);

$t->finish();
