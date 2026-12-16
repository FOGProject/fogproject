<?php
/**
 * getMasterInterface() never hands its address to a shell (#2931).
 *
 * It used to run `ip route | grep '<ip>' | awk ...`. resolveHostname()
 * returns a name it cannot resolve unchanged, so a storage node address
 * holding a quote ran as a command in the multicast daemon. The grep was
 * also a substring match, and a route list with no line for the address
 * read past the end of the array ("Undefined array key 0").
 *
 * Usage: php tests/master-interface-no-shell.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('master-interface-no-shell');

$t = new FogChecks();

// The real entry point, with an address that breaks out of the old quotes.
$marker = tempnam(sys_get_temp_dir(), 'fog2931-');
unlink($marker);
$evil = "x'; touch " . $marker . "; echo '";
$result = FOGBase::getMasterInterface($evil);
$t->check('an injected address runs no command', !file_exists($marker));
$t->check('an injected address finds no interface', false === $result);
if (file_exists($marker)) {
    unlink($marker);
}
$t->check('an empty address finds no interface', false === FOGBase::getMasterInterface('  '));

$routes = [
    'default via 192.0.2.254 dev eth0 proto static metric 100',
    '192.0.2.0/24 dev eth0 proto kernel scope link src 192.0.2.10 metric 100',
    '198.51.100.0/24 dev eth1 proto kernel scope link src 198.51.100.1',
    '203.0.113.0/24 dev eth2 proto static scope link src 203.0.113.5',
];
$t->check(
    'the kernel route with that src gives its device',
    'eth1' === FOGBase::interfaceForSource($routes, '198.51.100.1')
);
$t->check(
    'an address that is a prefix of another src does not match it',
    false === FOGBase::interfaceForSource($routes, '192.0.2.1')
);
$t->check(
    'a non-kernel route does not match',
    false === FOGBase::interfaceForSource($routes, '203.0.113.5')
);
$t->check(
    'no matching route gives false, with no warning',
    false === FOGBase::interfaceForSource($routes, '10.9.9.9')
);
$t->check(
    'an empty route list gives false',
    false === FOGBase::interfaceForSource([], '192.0.2.10')
);

$t->finish();
