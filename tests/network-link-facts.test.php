<?php
/**
 * The link facts of the Network Services page: operstate, speed and duplex.
 *
 * #2313 phase 6. NetworkServices::interfaces() reads them from the kernel's
 * /sys/class/net/<if>/ files the way it reads the address. The test builds a
 * fake tree in a scratch directory: operstate up and down, speed 1000, -1
 * and missing, duplex full, half and missing, and an interface with none of
 * the files, as a virtual interface has. The page labels run through the
 * real private methods.
 *
 * Usage: php tests/network-link-facts.test.php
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
use FOG\Pages\NetworkManagement;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('network-link-facts');
FogTestHarness::fakeDb();
$t = new FogChecks();

/**
 * NetworkServices with the interface table swapped for a fixture one.
 */
class LinkFactsNetworkServices extends NetworkServices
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

$root = sys_get_temp_dir() . '/fog-link-facts-' . getmypid();
register_shutdown_function(function () use ($root) {
    foreach (glob($root . '/*/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob($root . '/*') ?: [] as $d) {
        @rmdir($d);
    }
    @rmdir($root);
});
/**
 * Writes the files of one fake interface.
 *
 * @param string $root  the fake /sys/class/net
 * @param string $name  the interface
 * @param array  $files file => text; a file not listed is not made
 *
 * @return void
 */
$make = function ($root, $name, array $files) {
    mkdir($root . '/' . $name, 0700, true);
    foreach ($files as $leaf => $text) {
        file_put_contents($root . '/' . $name . '/' . $leaf, $text);
    }
};
$make($root, 'eth0', ['address' => "02:00:00:00:00:01\n", 'operstate' => "up\n", 'speed' => "1000\n", 'duplex' => "full\n"]);
$make($root, 'eth1', ['address' => "02:00:00:00:00:02\n", 'operstate' => "down\n", 'speed' => "-1\n", 'duplex' => "unknown\n"]);
$make($root, 'eth2', ['address' => "02:00:00:00:00:03\n", 'operstate' => "up\n", 'duplex' => "half\n"]);
$make($root, 'veth9', []);
$make($root, 'eth3', ['operstate' => "UP\n", 'speed' => "10G\n", 'duplex' => "Full\n"]);

$n = new LinkFactsNetworkServices($root, $root . '/proc', $root . '/absent.fognetwork');
$n->raw = [];
foreach (['eth0', 'eth1', 'eth2', 'veth9', 'eth3'] as $name) {
    $n->raw[$name] = ['unicast' => [], 'up' => true];
}
$by = [];
foreach ($n->interfaces() as $r) {
    $by[$r['name']] = $r;
}
$t->check('operstate up is read', 'up' === $by['eth0']['operstate']);
$t->check('operstate down is read', 'down' === $by['eth1']['operstate']);
$t->check('operstate is lower-cased', 'up' === $by['eth3']['operstate']);
$t->check('speed 1000 is the int 1000', 1000 === $by['eth0']['speed']);
$t->check('speed -1 is unknown (null)', null === $by['eth1']['speed']);
$t->check('a missing speed file is unknown (null)', null === $by['eth2']['speed']);
$t->check('a speed that is not a number is unknown (null)', null === $by['eth3']['speed']);
$t->check('duplex full is read', 'full' === $by['eth0']['duplex']);
$t->check('duplex half is read', 'half' === $by['eth2']['duplex']);
$t->check('duplex "unknown" from the kernel is empty', '' === $by['eth1']['duplex']);
$t->check('duplex is lower-cased', 'full' === $by['eth3']['duplex']);
$t->check(
    'an interface with none of the files has empty facts and no warning',
    '' === $by['veth9']['operstate'] && null === $by['veth9']['speed'] && '' === $by['veth9']['duplex']
);
$t->check('the MAC read is unchanged', '02:00:00:00:00:01' === $by['eth0']['mac'] && '' === $by['eth3']['mac']);

$page = (new \ReflectionClass(NetworkManagement::class))->newInstanceWithoutConstructor();
$call = function ($name, $arg) use ($page) {
    $m = new \ReflectionMethod($page, $name);
    $m->setAccessible(true);
    return $m->invoke($page, $arg);
};
$t->check(
    'the page shows Up, Down and Unknown for the link',
    'Up' === $call('_netLinkText', 'up') && 'Down' === $call('_netLinkText', 'down')
    && 'Unknown' === $call('_netLinkText', '') && 'Unknown' === $call('_netLinkText', 'unknown')
);
$t->check(
    'the page shows "1000 Mb/s" or Unknown for the speed',
    '1000 Mb/s' === $call('_netSpeedText', 1000) && 'Unknown' === $call('_netSpeedText', null)
);
$t->check(
    'the page shows Full, Half or Unknown for the duplex',
    'Full' === $call('_netDuplexText', 'full') && 'Half' === $call('_netDuplexText', 'half')
    && 'Unknown' === $call('_netDuplexText', '')
);
$src = (string)file_get_contents(dirname(__DIR__) . '/packages/web/src/Pages/NetworkManagement.php');
$t->check(
    'the Network Interfaces table has the Link, Speed and Duplex columns after State and prints each cell',
    1 === preg_match("/_\('State'\).*?_\('Link'\).*?_\('Speed'\).*?_\('Duplex'\).*?_\('IPv4'\)/s", $src)
    && false !== strpos($src, "_netLinkText(\$if['operstate'])")
    && false !== strpos($src, "_netSpeedText(\$if['speed'])")
    && false !== strpos($src, "_netDuplexText(\$if['duplex'])")
);

$t->finish();
