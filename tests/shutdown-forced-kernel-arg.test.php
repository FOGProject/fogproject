<?php
/**
 * The kernel line carries shutdownforced=1 only for a shutdown the task flag
 * cannot change (#2286).
 *
 * FOS reads X-FOG-Shutdown from the completion reply, and uses it at the end
 * of the task UNLESS the kernel line carries shutdownforced=1. The task's own
 * flag can change while the task runs, so it must not force. The task type's
 * kernel arguments, the FOG_KERNEL_ARGS setting, the host's kernel arguments
 * and the chain's extraargs are fixed at boot, so each of them must force.
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php), as tests/hostinfo-kernel-parity.test.php
 * does. The false-tasking path is checked in tests/bootmenu-ipxe-output.test.php.
 *
 * Requires no database.
 *
 * Usage: php tests/shutdown-forced-kernel-arg.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/hostinfo-parity.php';

FogTestHarness::boot('shutdown-forced-kernel-arg');

$t = new \FogChecks();

$ttShutdown = ['kernelArgs' => 'type=down shutdown=1'] + PARITY_DEPLOY;

// name => [scenario, shutdown=1 expected, shutdownforced=1 expected]
$cases = [
    'no source' => [parityScenario(PARITY_DEPLOY), false, false],
    'the task flag alone' => [
        parityScenario(PARITY_DEPLOY, [], ['shutdown' => 1]),
        true,
        false,
    ],
    'the task type kernel arguments' => [
        parityScenario($ttShutdown),
        true,
        true,
    ],
    'FOG_KERNEL_ARGS' => [
        parityScenario(PARITY_DEPLOY, [], [], [
            'settings' => ['FOG_KERNEL_ARGS' => 'quiet shutdown=1'],
        ]),
        true,
        true,
    ],
    'the host kernel arguments' => [
        parityScenario(PARITY_DEPLOY, ['kernelArgs' => 'shutdown=1']),
        true,
        true,
    ],
    'extraargs' => [
        parityScenario(PARITY_DEPLOY, [], [], [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'extraargs' => 'shutdown=1 mode=debug'],
        ]),
        true,
        true,
    ],
    'the task flag with extraargs' => [
        parityScenario(PARITY_DEPLOY, [], ['shutdown' => 1], [
            'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'extraargs' => 'shutdown=1'],
        ]),
        true,
        true,
    ],
];

$taskKeys = [];
foreach ($cases as $name => list($scenario, $wantShutdown, $wantForced)) {
    list($kernel, , $out) = renderParity($scenario);
    $vars = kernelVars($kernel);
    $t->check("$name: the kernel line rendered", '' !== $kernel);
    $t->check(
        "$name: shutdown=1 is " . ($wantShutdown ? 'sent' : 'not sent'),
        $wantShutdown === (($vars['shutdown'] ?? '') === '1')
    );
    $t->check(
        "$name: shutdownforced=1 is " . ($wantForced ? 'sent' : 'not sent'),
        $wantForced === (($vars['shutdownforced'] ?? '') === '1')
    );
    if ([] === $taskKeys) {
        $taskKeys = taskKeysFrom($out);
    }
}

$t->check(
    'BootMenuBase::TASK_KEYS lists shutdownforced',
    in_array('shutdownforced', $taskKeys, true)
);

$t->finish();
