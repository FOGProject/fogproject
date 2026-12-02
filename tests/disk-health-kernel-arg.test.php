<?php
/**
 * The kernel line carries diskcheck=warn or diskcheck=block on a deploy, and
 * only then (#2354).
 *
 * FOS runs the SMART health check of the target disk before a deploy writes
 * anything, and only when it sees diskcheck= on the kernel line. The setting
 * FOG_DISK_HEALTH_CHECK is off, warn or block. off sends nothing, so an
 * upgrade changes no boot. A capture or a non-imaging task never carries it:
 * it does not write the disk. A value that is none of the three is the same
 * as off.
 *
 * Both builders are pinned: BootMenuBase::taskKernelArgs() (a task boot, and
 * the hostinfo reply, which flattens the same set) and
 * IpxeBootMenu::falseTasking() (the "Deploy Image" menu item, which builds its
 * own list).
 *
 * Each scenario renders once in a child process of tests/lib/bootmenu-render.php
 * (see tests/lib/hostinfo-parity.php), as tests/shutdown-forced-kernel-arg.test.php
 * does. Requires no database.
 *
 * Usage: php tests/disk-health-kernel-arg.test.php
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

FogTestHarness::boot('disk-health-kernel-arg');

$t = new \FogChecks();

/**
 * A task scenario with the setting at one value.
 *
 * @param array  $taskType the task type
 * @param string $value    FOG_DISK_HEALTH_CHECK
 * @param array  $extra    scenario keys added
 *
 * @return array
 */
function taskWith(array $taskType, $value, array $extra = [])
{
    $task = isset($taskType['multicast']) ? ['imageID' => 1] : [];
    $extra += isset($taskType['multicast'])
        ? ['mcastAssoc' => [['id' => 1, 'taskID' => 1, 'msID' => 1, 'image' => 1, 'port' => 53000, 'maxwait' => 7]]]
        : [];

    return parityScenario(
        $taskType,
        [],
        $task,
        ['settings' => ['FOG_DISK_HEALTH_CHECK' => $value]] + $extra
    );
}

// name => [scenario, expected diskcheck value, or null for no argument]
$cases = [
    'deploy, warn' => [taskWith(PARITY_DEPLOY, 'warn'), 'warn'],
    'deploy, block' => [taskWith(PARITY_DEPLOY, 'block'), 'block'],
    'deploy, off' => [taskWith(PARITY_DEPLOY, 'off'), null],
    'deploy, empty' => [taskWith(PARITY_DEPLOY, ''), null],
    'deploy, a value that is none of the three' => [taskWith(PARITY_DEPLOY, 'BLOCK'), null],
    'multicast deploy, block' => [taskWith(PARITY_MULTICAST, 'block'), 'block'],
    'multicast deploy, warn' => [taskWith(PARITY_MULTICAST, 'warn'), 'warn'],
    'capture, block' => [taskWith(PARITY_CAPTURE, 'block'), null],
    'capture, warn' => [taskWith(PARITY_CAPTURE, 'warn'), null],
    'a non-imaging task, block' => [taskWith(PARITY_NON_IMAGING, 'block'), null],
];

$taskKeys = [];
foreach ($cases as $name => list($scenario, $want)) {
    list($kernel, $fields, $out) = renderParity($scenario);
    $vars = kernelVars($kernel);
    $t->check("$name: the kernel line rendered", '' !== $kernel);
    $t->check(
        "$name: diskcheck is " . (null === $want ? 'not sent' : "sent as $want"),
        ($vars['diskcheck'] ?? null) === $want
    );
    // The hostinfo reply flattens the same set: it must agree.
    $t->check(
        "$name: the hostinfo reply agrees with the kernel line",
        is_array($fields) && (($fields['diskcheck'] ?? null) === $want)
    );
    if ([] === $taskKeys) {
        $taskKeys = taskKeysFrom($out);
    }
}

$t->check(
    'BootMenuBase::TASK_KEYS lists diskcheck',
    in_array('diskcheck', $taskKeys, true)
);

// The false tasking builds its own list. It is always a deploy, so only the
// setting decides.
$false = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'falseTasking' => [
        'id' => 1,
        'osID' => 50,
        'path' => 'testimage',
        'format' => 5,
        'imagetype' => 'mps',
        'partitiontype' => 'all',
    ],
];
$falseCases = [
    'false tasking, warn' => ['warn', 'warn'],
    'false tasking, block' => ['block', 'block'],
    'false tasking, off' => ['off', null],
    'false tasking, a value that is none of the three' => ['yes', null],
];
foreach ($falseCases as $name => list($value, $want)) {
    list(, , $out) = renderParity(
        ['settings' => ['FOG_DISK_HEALTH_CHECK' => $value]] + $false
    );
    // The first kernel line of this output is the memtest entry; the task
    // boot is the one that carries mac=.
    $kernel = preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
    $vars = kernelVars($kernel);
    $t->check("$name: the kernel line rendered", '' !== $kernel);
    $t->check(
        "$name: diskcheck is " . (null === $want ? 'not sent' : "sent as $want"),
        ($vars['diskcheck'] ?? null) === $want
    );
}

// Joining a multicast session by name takes the same false-tasking path with
// a session ($mc), which sends port=, mc=yes and mcastMaxWait= as well.
$session = ['falseTaskingSession' => ['id' => 5, 'port' => 9000, 'maxwait' => 5]];
foreach (['block' => 'block', 'off' => null] as $value => $want) {
    list(, , $out) = renderParity(
        ['settings' => ['FOG_DISK_HEALTH_CHECK' => $value]] + $session + $false
    );
    $kernel = preg_match('/^kernel .* mac=.*$/m', $out, $m) ? $m[0] : '';
    $vars = kernelVars($kernel);
    $t->check(
        "false tasking, multicast session, $value: the session is on the line",
        '9000' === ($vars['port'] ?? null) && 'yes' === ($vars['mc'] ?? null)
    );
    $t->check(
        "false tasking, multicast session, $value: diskcheck is "
        . (null === $want ? 'not sent' : "sent as $want"),
        ($vars['diskcheck'] ?? null) === $want
    );
}

$t->finish();
