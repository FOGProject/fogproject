<?php
/**
 * service/hostinfo.php sends fwcacheurl and fwcachepin, the storage node FOS
 * may fetch firmware CAB files from (#2874, slice 5c).
 *
 * THE RISK. FOS reads the two values from /tmp/hinfo.continue and sends the
 * host MAC to that URL. So the server alone decides them: no HOST_INFO_EXPOSE
 * listener and no kernel argument may set them, or a forged fwcacheurl sends
 * FOS to another server. This runs hostinfo.php's own merge block through
 * tests/lib/hostinfo-parity.php, with the real FirmwareCache::hostinfoFields(),
 * the real FOG_FIRMWARECACHE_NODES setting and the scenario's nodes on the
 * `nodes` seam. It checks that:
 *
 *  - a Firmware Update task, a firmware-first deploy and a dbx task get the
 *    node, with the setting on;
 *  - any other task, and the setting off, get both fields, empty;
 *  - a listener on HOST_INFO_EXPOSE and a kernel argument cannot set them,
 *    on an eligible task or on any other;
 *  - neither name is a BootMenuBase::TASK_KEYS key;
 *  - the call sits after the kernel-token loop, after the hook and after the
 *    FirmwareApproval loop, and before the printf loop.
 *
 * SHARED FIXTURE NOTE. The fos repository pins the same two URLs in
 * tests/checks/firmware-update.sh. Keep them equal.
 *
 * Needs no database.
 *
 * Usage: php tests/hostinfo-firmware-cache-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new FogChecks();

const FWH_FW = [
    'id' => 30, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => 'mode=fwupdate',
];
const FWH_DBX = [
    'id' => 32, 'imaging' => false, 'initneeded' => true, 'kernelArgs' => '',
];
const FWH_PIN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789+/AbCde=';
const FWH_URL = 'https://10.0.0.5/fog/service/firmware-cache.php';

$node = [
    'ip' => '10.0.0.5', 'isEnabled' => '1', 'serveHttps' => '1',
    'tlsPin' => FWH_PIN, 'webroot' => '/fog',
];
// The harness refuses a setting with no fixture, so the approval mode that
// FirmwareApproval::hostinfoFields() reads is named too.
$settings = ['FOG_FIRMWARE_APPROVAL' => 'required'];
$on = [
    'settings' => $settings + [
        'FOG_FIRMWARECACHE_NODES' => '1',
        'FOG_FIRMWARECACHE_OFFLINE' => '0',
    ],
    'remoteaddr' => '10.1.1.9',
    'firmwareCacheNodes' => [1 => $node],
];
$run = function (array $type, array $extra = [], array $host = []) use ($on) {
    return hostinfoFields(parityScenario($type, $host, [], $extra + $on));
};
$flagged = function (array $extra = []) use ($run) {
    return $run(PARITY_DEPLOY, $extra, ['task' => ['firmwareFirst' => '1']]);
};
$empty = function ($fields) {
    return array_key_exists('fwcacheurl', $fields) && '' === $fields['fwcacheurl']
        && array_key_exists('fwcachepin', $fields) && '' === $fields['fwcachepin'];
};
$offered = function ($fields) {
    return FWH_URL === ($fields['fwcacheurl'] ?? null)
        && FWH_PIN === ($fields['fwcachepin'] ?? null);
};

$t->check('a Firmware Update task gets the node', $offered($run(FWH_FW)));
$t->check('a dbx Update task gets the node', $offered($run(FWH_DBX)));
$t->check(
    'a firmware-first deploy gets the node',
    $offered(hostinfoFields(parityScenario(
        PARITY_DEPLOY,
        [],
        ['firmwareFirst' => '1'],
        $on
    )))
);
foreach ([
    'a deploy' => PARITY_DEPLOY,
    'a capture' => PARITY_CAPTURE,
    'a Hardware Inventory task' => PARITY_NON_IMAGING,
    'a Firmware Inventory task' => ['id' => 29] + PARITY_NON_IMAGING,
] as $what => $type) {
    $t->check("$what sends both fields, empty", $empty($run($type)));
}
$t->check(
    'the setting at 0 sends both fields, empty',
    $empty($run(FWH_FW, ['settings' => $settings + ['FOG_FIRMWARECACHE_NODES' => '0']]))
);

// A listener and a kernel argument cannot set them.
$listener = ['hookMutations' => ['HOST_INFO_EXPOSE' => ['repFields' => [
    'fwcacheurl' => 'https://evil/fog/service/firmware-cache.php',
    'fwcachepin' => 'x',
]]]];
$t->check(
    'a HOST_INFO_EXPOSE listener cannot change either field on an eligible task',
    $offered($run(FWH_FW, $listener))
);
$t->check(
    'a HOST_INFO_EXPOSE listener cannot set either field on another task',
    $empty($run(PARITY_DEPLOY, $listener))
);
$t->check(
    'a HOST_INFO_EXPOSE listener cannot set either field with the setting off',
    $empty($run(FWH_FW, $listener + ['settings' => $settings + ['FOG_FIRMWARECACHE_NODES' => '0']]))
);
$kernelArgs = ['kernelArgs' => 'fwcacheurl=https://evil/ fwcachepin=x'];
$t->check(
    'a kernel argument cannot change either field on an eligible task',
    $offered($run(FWH_FW, [], $kernelArgs))
);
$t->check(
    'a kernel argument cannot set either field on another task',
    $empty($run(PARITY_DEPLOY, [], $kernelArgs))
);

// The names are not task keys, and the call is placed last.
list(, , $out) = renderParity(parityScenario(FWH_FW, [], [], $on));
$t->check(
    'neither name is a TASK_KEYS key',
    [] === array_intersect(['fwcacheurl', 'fwcachepin'], taskKeysFrom($out))
    && [] !== taskKeysFrom($out)
);
$source = (string)file_get_contents(dirname(__DIR__) . '/packages/web/service/hostinfo.php');
$kernelLoop = (int)strpos($source, '$repFields[$name] = $value;');
$hook = (int)strpos($source, "'HOST_INFO_EXPOSE'");
$approval = (int)strpos($source, 'FirmwareApproval::hostinfoFields(');
$call = (int)strpos($source, 'FirmwareCache::hostinfoFields(');
$loop = (int)strpos($source, 'foreach ((array)$repFields as $key => $val) {');
$t->check(
    'the node call comes after the kernel tokens, the hook and the approval fields',
    $kernelLoop > 0 && $hook > 0 && $approval > $kernelLoop && $approval > $hook
        && $call > $approval && $call > $kernelLoop && $call > $hook
);
$t->check(
    'the node call comes before the printf loop',
    $call > 0 && $loop > $call
);

$t->finish();
