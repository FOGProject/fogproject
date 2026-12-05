<?php
/**
 * A host whose Firmware Update (ttID 30) or Secure Boot dbx Update (ttID 32)
 * task is in progress boots the task again, with the task's mode (#2489).
 *
 * THE RISK. A firmware update or a dbx update reboots the host. The host PXE
 * boots again with the task still in progress. If the boot menu showed the
 * default menu instead of the task, the update would stop half done. The
 * mode FOS runs comes from the ttKernelArgs of the task type row, so a wrong
 * seed makes FOS boot with no mode.
 *
 * WHAT THIS PINS, by rendering the real IpxeBootMenu through
 * tests/lib/bootmenu-render.php and tests/lib/bootmenu-harness.php, one
 * scenario in each process, as tests/scope-node-at-pxe-boot.test.php does:
 *   - a host with an in-progress task of type 30 gets the task boot (a
 *     `kernel` line with `taskinfo=`, an `imgfetch init.xz`, no default
 *     menu), and the kernel line holds `mode=fwupdate`.
 *   - the same for type 32, with `mode=fwdbx`.
 *   - the kernel arguments come from the seeded rows: the INSERT tuple of
 *     ttID 30 in schema step 526 and of ttID 32 in step 531, field
 *     ttKernelArgs. The test reads them from packages/web/commons/schema.php.
 *   - the control: the same scenario with empty kernel arguments gives a
 *     kernel line with no `mode=`, so the assertion above reads the seed.
 *
 * WHAT THIS DOES NOT COVER. The harness stubs the host task lookup, so
 * Host::loadTask() (a queued or an in-progress task) and the Pre_Stage1
 * `##@GO` check-in are NOT covered here. The maintainer's lab run after the
 * merge covers them.
 *
 * Usage: php tests/bootmenu-firmware-task-reboot.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/schema-step-text.php';

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';
$web = dirname(__DIR__) . '/packages/web';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function renderFwTask(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    return null === $out ? '' : (string)$out;
}

/**
 * A scenario: host 1 with one task of the given type, in progress.
 *
 * The harness reports the In-Progress state as 3 (its getProgressState()).
 *
 * @param int    $type       the ttID
 * @param string $kernelArgs the task type's ttKernelArgs
 *
 * @return array
 */
function fwTaskScenario($type, $kernelArgs)
{
    return [
        'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'task' => [
                'id' => 1,
                'typeID' => $type,
                'stateID' => 3,
                'tasktype' => [
                    'id' => $type,
                    'imaging' => false,
                    'initneeded' => true,
                    'kernelArgs' => $kernelArgs,
                ],
            ],
        ],
    ];
}

/**
 * The ttKernelArgs (sixth field) of the seeded row of one task type.
 *
 * @param string $step the step text
 * @param int    $id   the ttID
 *
 * @return string|null null when the row is not in the step
 */
function fwSeededArgs($step, $id)
{
    $re = "/\\($id,'[^']*','[^']*','[^']*','[^']*','([^']*)','/";
    return 1 === preg_match($re, $step, $m) ? $m[1] : null;
}

/**
 * The `kernel` line of a render.
 *
 * @param string $out the render
 *
 * @return string
 */
function fwKernelLine($out)
{
    foreach (explode("\n", $out) as $line) {
        if (0 === strpos($line, 'kernel ')) {
            return $line;
        }
    }
    return '';
}

$schema = (string)file_get_contents($web . '/commons/schema.php');
$fwupdate = fwSeededArgs(fogSchemaStepText($schema, 526), 30);
$fwdbx = fwSeededArgs(fogSchemaStepText($schema, 531), 32);

$results = [];
$results[] = [
    'mode=fwupdate' === $fwupdate,
    'step 526 seeds ttID 30 with ttKernelArgs mode=fwupdate',
];
$results[] = [
    'mode=fwdbx' === $fwdbx,
    'step 531 seeds ttID 32 with ttKernelArgs mode=fwdbx',
];

$renders = [];
foreach ([30 => [$fwupdate, 'mode=fwupdate'], 32 => [$fwdbx, 'mode=fwdbx']] as $type => $want) {
    $out = renderFwTask(fwTaskScenario($type, (string)$want[0]));
    $renders["ttID $type"] = $out;
    $kernel = fwKernelLine($out);
    // The task boot has a kernel line with taskinfo= and fetches init.xz.
    // The default menu has the :MENU label and neither.
    $results[] = [
        '' !== $kernel
            && false !== strpos($kernel, 'taskinfo=')
            && false !== strpos($out, 'imgfetch init.xz')
            && false === strpos($out, ':MENU'),
        "ttID $type in progress: the render is the task boot, not the default menu",
    ];
    $results[] = [
        false !== strpos($kernel, $want[1]),
        "ttID $type in progress: the kernel line holds {$want[1]}",
    ];
}

// The control: with no kernel arguments the kernel line has no mode=, so the
// checks above read the seeded value and not something else on the line.
foreach ([30, 32] as $type) {
    $out = renderFwTask(fwTaskScenario($type, ''));
    $renders["control ttID $type"] = $out;
    $kernel = fwKernelLine($out);
    $results[] = [
        '' !== $kernel && false === strpos($kernel, 'mode='),
        "control, ttID $type with empty kernel arguments: the kernel line has no mode=",
    ];
}

$failed = 0;
foreach ($results as $r) {
    if ($r[0]) {
        continue;
    }
    $failed++;
    echo 'FAIL: ' . $r[1] . "\n";
}
if ($failed) {
    foreach ($renders as $what => $out) {
        echo "--- render, $what ---\n$out\n";
    }
    echo "\n$failed of " . count($results) . " checks failed\n";
    exit(1);
}
echo 'ok  ' . count($results) . " checks passed\n";
exit(0);
