<?php
/**
 * A client images from the node address in its own network (#4182).
 *
 * One node, `nas`, has the primary address 10.0.1.5 and the extra address
 * 10.0.2.5. storage=, storageip= and ftp= carry the address in the network
 * scope of the client, for a deploy, a capture, a pending host and a Boot PIN,
 * and service/hostinfo.php sends the same three values. A multicast task gives
 * the same output with and without the extra address.
 *
 * The rule itself is tests/node-address-for-client.test.php's; the harness has
 * a fixture for it. Which node a scope chooses is
 * tests/scope-node-at-pxe-boot.test.php's.
 *
 * Usage: php tests/node-address-for-client-boot.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new \FogChecks();

$nas = [
    'storageNodeIp' => '10.0.1.5',
    'siteNodes' => [1 => '10.0.1.5'],
    'siteNodeExtra' => [1 => ['10.0.2.5']],
    'scopes' => [
        ['id' => 1, 'network' => '10.0.1.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
        ['id' => 2, 'network' => '10.0.2.0', 'prefix' => 24, 'family' => 'v4', 'storageNodeIDs' => []],
        ['id' => 3, 'network' => '2001:db8::', 'prefix' => 64, 'family' => 'v6', 'storageNodeIDs' => []],
    ],
    'scopeEligible' => [1 => [1]],
];

/**
 * Renders a scenario.
 *
 * @param array $scenario the scenario
 *
 * @return array [task kernel vars, hostinfo fields or null, raw output]
 */
function render(array $scenario)
{
    list(, $fields, $out) = renderParity($scenario);
    // The task's kernel line is the last one that carries mac=.
    $kernel = '';
    if (preg_match_all('/^kernel .* mac=.*$/m', $out, $m)) {
        $kernel = end($m[0]);
    }
    return [kernelVars($kernel), $fields, $out];
}

/**
 * Whether the values name this node address, in all three keys.
 *
 * @param array|null $vars    kernel vars or hostinfo fields
 * @param string     $ip      the address
 * @param string     $storage the expected storage= value
 *
 * @return bool
 */
function carries($vars, $ip, $storage)
{
    return ($vars['storageip'] ?? null) === $ip
        && ($vars['ftp'] ?? null) === $ip
        && ($vars['storage'] ?? null) === $storage;
}

$request = ['request' => ['arch' => 'x86_64', 'platform' => 'bios'], 'requestMacs' => ['aa:bb:cc:dd:ee:ff']];
$boots = [
    'deploy' => [parityScenario(PARITY_DEPLOY), ''],
    'capture' => [parityScenario(PARITY_CAPTURE), 'dev/'],
    'pending host' => [
        $request + ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1], 'falseTasking' => parityImage()],
        '',
    ],
    'boot PIN' => [$request + ['deployImagePin' => ['image' => parityImage()]], ''],
];
$clients = ['10.0.2.77' => '10.0.2.5', '10.0.1.77' => '10.0.1.5', '10.0.9.77' => '10.0.1.5'];
foreach ($boots as $label => list($scenario, $dir)) {
    foreach ($clients as $client => $ip) {
        list($vars, $fields) = render(['remoteaddr' => $client] + $nas + $scenario);
        $t->check("$label from $client: $ip", carries($vars, $ip, "$ip:/images/$dir"));
        if (!empty($scenario['printHostinfoFields'])) {
            $t->check("$label from $client: hostinfo.php sends the same", carries($fields, $ip, "$ip:/images/$dir"));
        }
    }
    list($vars) = render(
        ['remoteaddr' => '2001:db8::77', 'siteNodeExtra' => [1 => ['10.0.2.5', '2001:db8::10']]] + $nas + $scenario
    );
    $t->check(
        "$label from an IPv6 client: storage= has brackets, storageip= has none",
        carries($vars, '2001:db8::10', "[2001:db8::10]:/images/$dir")
    );
    $with = render(['remoteaddr' => '10.0.9.77'] + $nas + $scenario)[2];
    $without = render(['remoteaddr' => '10.0.9.77', 'siteNodeExtra' => []] + $nas + $scenario)[2];
    $t->check("$label from no scope: the output has no trace of the extra address", '' !== $with && $with === $without);
}

// A managed path sends the three values after every other argument.
list($vars, , $out) = render(
    ['remoteaddr' => '10.0.2.77', 'storagePoolRoots' => [1 => '/pool/images']] + $nas + $boots['deploy'][0]
);
$t->check(
    'a deploy from a storage pool: the same address, and no other value on the line',
    carries($vars, '10.0.2.5', '10.0.2.5:/pool/images/') && false === strpos($out, 'storage=10.0.1.5:/pool')
);

// A TFTP file is written in the request of an administrator, whose address is
// not the client's. The file keeps the primary address.
$file = (string)shell_exec(
    sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/lib/bootmenu-render.php'),
        escapeshellarg((string)json_encode(['remoteaddr' => '10.0.2.77', 'renderOnly' => true] + $nas + [
            'request' => $request['request'],
            'host' => $boots['deploy'][0]['host'],
        ])),
        escapeshellarg(dirname(__DIR__) . '/packages/web/src/Boot/UbootBootMenu.php')
    )
);
$t->check(
    'a TFTP render keeps the primary address',
    false !== strpos($file, 'storage=10.0.1.5:/images/') && false === strpos($file, '10.0.2.5')
);

// Multicast: the extra address in the client's scope changes nothing.
$families = ['nodeFamilyAddresses' => [1 => [4 => '10.0.1.5', 6 => '2001:db8::10']]];
foreach ([0 => '10.0.1.5', 4 => '10.0.1.5', 6 => '2001:db8::10'] as $family => $ip) {
    $joins = [
        'host task' => parityScenario(PARITY_MULTICAST, [], ['imageID' => 1], [
            'mcastAssoc' => [[
                'id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1,
                'port' => 53000, 'maxwait' => 7, 'family' => $family,
            ]],
        ]),
        'join' => $request + [
            'falseTasking' => parityImage(),
            'falseTaskingSession' => ['id' => 1, 'port' => 53000, 'family' => $family],
        ],
    ];
    foreach ($joins as $label => $scenario) {
        $scenario = ['remoteaddr' => '10.0.2.77', 'printSiteChild' => true] + $families + $nas + $scenario;
        list($vars, $fields, $with) = render($scenario);
        $without = render(['siteNodeExtra' => []] + $scenario)[2];
        $storage = (6 === $family ? "[$ip]" : $ip) . ':/images/';
        $t->check(
            "multicast $label, family $family: the address of the session, and the same output",
            carries($vars, $ip, $storage) && $with === $without
                && (null === $fields || carries($fields, $ip, $storage))
        );
    }
}

$t->finish();
