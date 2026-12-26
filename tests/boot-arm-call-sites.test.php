<?php
/**
 * The boot menu and hostinfo.php arm a task for the IP that booted it (#2607).
 *
 * THE RISK. The first IP that boots a task owns its FOS secrets. A boot path
 * that forgets to arm leaves the task with no owner, and then the secrets
 * never go out (the endpoint fails closed): the feature stays off for that
 * path, with no error. A path that arms with the wrong IP gives the secrets to
 * the wrong computer. So each call site is pinned with the arguments it sends.
 *
 * WHAT THIS PINS, by rendering real BootMenuBase::getTasking(), real
 * IpxeBootMenu::falseTasking() and the real merge block of
 * service/hostinfo.php (cut out by its anchors) in the process of
 * tests/lib/bootmenu-render.php. TaskBootArm and BootToken are stubs there
 * that record their arguments. The real arm and release are in
 * tests/task-boot-arm.test.php, and BootToken::issue() arming is in
 * tests/task-save-keeps-token-hashes.test.php.
 *   - getTasking() arms the host's task, a new boot, for the request IP;
 *   - a refused deploy (Require Verified, no verified node) arms nothing;
 *   - falseTasking() hands BootToken::issue() the request IP;
 *   - hostinfo.php with report=1 arms, and it is not a new boot;
 *   - hostinfo.php without report=1 arms nothing (no token, no FOS fetch);
 *   - no request IP (a CLI run, a SAPI with no REMOTE_ADDR) arms with ''.
 *
 * Usage: php tests/boot-arm-call-sites.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

$t = new \FogChecks();

/**
 * The calls TaskBootArm::arm() received in one render.
 *
 * @param array $scenario the scenario
 *
 * @return array|null null when the render printed none
 */
function armCalls(array $scenario)
{
    $scenario['printArm'] = true;
    [, , $out] = renderParity($scenario);
    if (1 !== preg_match('/^#arm (.*)$/m', $out, $m)) {
        return null;
    }
    return json_decode($m[1], true);
}

$deploy = parityScenario(PARITY_DEPLOY, [], [], ['remoteaddr' => '10.0.0.5']);
$calls = armCalls($deploy);
$t->check(
    'getTasking() arms the host task, a new boot, for the request IP',
    [['task' => 1, 'ip' => '10.0.0.5', 'newBoot' => true, 'who' => 'testhost']] === array_slice((array)$calls, 0, 1)
);

// hostinfo.php runs in the same render, after getTasking(): report=1 adds an arm
// that is not a new boot.
$asked = $deploy;
$asked['request']['report'] = '1';
$calls = (array)armCalls($asked);
$t->check(
    'hostinfo.php with report=1 arms the task for the request IP, not as a new boot',
    2 === count($calls)
    && ['task' => 1, 'ip' => '10.0.0.5', 'newBoot' => false, 'who' => 'testhost'] === $calls[1]
);
$calls = (array)armCalls($deploy);
$t->check(
    'hostinfo.php without report=1 arms nothing (only getTasking() armed)',
    1 === count($calls)
);

// A deploy that Require Verified refuses never boots FOS, so it arms nothing.
$refused = parityScenario(PARITY_DEPLOY, [], [], ['remoteaddr' => '10.0.0.5', 'verifiedNodes' => []]);
[, , $out] = renderParity($refused);
$calls = armCalls($refused);
$t->check(
    'the refused deploy is really refused in this scenario',
    false !== strpos($out, 'is refused (policy Require Verified)')
);
$t->check(
    'a refused deploy arms nothing from getTasking()',
    [] === array_filter((array)$calls, function ($c) {
        return true === $c['newBoot'];
    })
);

// The storage of the image is resolved with the kernel arguments (#3986).
$refused = parityScenario(PARITY_DEPLOY, [], [], ['remoteaddr' => '10.0.0.5', 'storagePoolRoots' => [1 => null]]);
[, , $out] = renderParity($refused);
$t->check(
    'a deploy with no storage pool is refused and arms nothing from getTasking()',
    false !== strpos($out, 'Assigned storage path is unavailable')
    && [] === array_filter((array)armCalls($refused), function ($c) {
        return true === $c['newBoot'];
    })
);

$calls = armCalls(parityScenario(PARITY_DEPLOY));
$t->check(
    'no request IP: getTasking() passes an empty IP, which arms nothing',
    '' === ($calls[0]['ip'] ?? 'x')
);

// falseTasking(): the hostless task BootToken::issue() creates.
$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'remoteaddr' => '10.0.0.5',
    'printArm' => true,
    'falseTasking' => [
        'id' => 1,
        'osID' => 50,
        'path' => 'testimage',
        'format' => 5,
        'imagetype' => 'mps',
        'partitiontype' => 'all',
        'name' => 'testimage',
    ],
];
$out = (string)shell_exec(
    sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/lib/bootmenu-render.php'),
        escapeshellarg((string)json_encode($false)),
        escapeshellarg(dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php')
    )
);
$t->check(
    'falseTasking() hands BootToken::issue() the request IP',
    1 === preg_match('/^#arm-issue (.*)$/m', $out, $m)
    && ['10.0.0.5'] === json_decode($m[1], true)
);

$t->finish();
