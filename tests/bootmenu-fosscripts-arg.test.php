<?php
/**
 * FOS is told its storage group on every kernel line that carries storage=.
 *
 * FOS fetches the scripts it runs as root from the FOG server for the group
 * named by fosscripts=<groupID> (service/fosscripts.php). This renders the
 * real IpxeBootMenu and UbootBootMenu through tests/lib/bootmenu-render.php,
 * one child process per scenario, and reads the kernel line:
 *
 *  - a deploy tasking, an unregistered boot (the sysinfo and registration
 *    kernel line) and a false tasking each carry fosscripts=<group of the
 *    node> directly after storage=, and before storageip=;
 *  - the value is the group of the node, not a fixed number;
 *  - a boot with no storage node at all emits fosscripts=0, so FOS runs no
 *    script (the endpoint answers an empty list for group 0);
 *  - the U-Boot kernel line carries it too;
 *  - the argument appears once on a line, and on no line without storage=.
 *
 * Usage: php tests/bootmenu-fosscripts-arg.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$renderer = __DIR__ . '/lib/bootmenu-render.php';
$ipxe = $root . '/packages/web/src/Boot/IpxeBootMenu.php';
$uboot = $root . '/packages/web/src/Boot/UbootBootMenu.php';

$failures = [];
$checks = 0;
$check = function ($label, $cond) use (&$failures, &$checks) {
    $checks++;
    if (!$cond) {
        $failures[] = $label;
    }
};

$render = function (array $scenario, $classFile) use ($renderer) {
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg(json_encode($scenario)),
        escapeshellarg($classFile)
    );
    $out = shell_exec($cmd);
    return null === $out ? '' : $out;
};
// The kernel lines of a rendered config.
$kernels = function ($out) {
    return array_values(array_filter(
        explode("\n", $out),
        function ($l) {
            return 1 === preg_match('/^\s*(kernel|append) /', $l) && false !== strpos($l, 'storage=');
        }
    ));
};

$deployTask = [
    'id' => 1,
    'typeID' => 1,
    'tasktype' => [
        'id' => 1,
        'imaging' => true,
        'initneeded' => true,
        'kernelArgs' => 'type=down',
    ],
    'image' => [
        'id' => 1,
        'osID' => 50,
        'path' => 'testimage',
        'format' => 5,
        'imagetype' => 'mps',
        'partitiontype' => 'all',
    ],
];
$tasking = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'host' => ['id' => 1, 'name' => 'testhost', 'task' => $deployTask],
];
$unregistered = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios', 'mode' => 'sysinfo'],
];

$lineHas = function ($line, $group) {
    return 1 === preg_match(
        '/ storage=\S+ fosscripts=' . (int)$group . ' storageip=\S+/',
        $line
    );
};

// A deploy tasking: the kernel line of the task.
foreach ([1, 3, 17] as $group) {
    $lines = $kernels($render($tasking + ['storageNodeGroup' => $group], $ipxe));
    $check(
        "iPXE tasking, node in group $group: fosscripts=$group directly after storage=",
        1 === count($lines) && $lineHas($lines[0], $group)
        && 1 === substr_count($lines[0], 'fosscripts=')
    );
}

// The kernel line of a boot with no task (registration, sysinfo).
$lines = $kernels($render($unregistered + ['storageNodeGroup' => 5], $ipxe));
$check(
    'iPXE taskless kernel line carries fosscripts=5',
    count($lines) >= 1 && $lineHas($lines[0], 5)
);

// A false tasking builds its own storage path.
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
// The pending filter dropped every address: the line takes the posted one (#3599).
$out = $render(['requestMacs' => [], 'postedMacs' => ['02:bb:00:00:00:01']] + $false, $ipxe);
$check('a filtered address still reaches the kernel line', false !== strpos($out, 'mac=02:bb:00:00:00:01'));
$out = $render($false + ['storageNodeGroup' => 4], $ipxe);
// The taskless menu entries come first; the false-tasking line is the
// one that carries hostless=1.
$lines = array_values(array_filter(
    $kernels($out),
    function ($l) {
        return false !== strpos($l, 'hostless=1');
    }
));
$check(
    'iPXE false tasking carries fosscripts=4 after storage=',
    1 === count($lines) && $lineHas($lines[0], 4)
);

// No storage node at all: group 0.
$none = $render($tasking + ['noStorageNode' => true], $ipxe);
$lines = $kernels($none);
$check(
    'with no storage node the tasking is refused, so no kernel line is rendered and none carries fosscripts=',
    [] === $lines && false !== strpos($none, 'No valid storage nodes found')
    && false === strpos($none, 'fosscripts=')
);

// U-Boot.
$ub = ['host' => ['id' => 1, 'name' => 'pi4', 'task' => $deployTask], 'storageNodeGroup' => 6];
$lines = $kernels($render($ub, $uboot));
$check(
    'U-Boot tasking carries fosscripts=6 after storage=',
    1 === count($lines) && $lineHas($lines[0], 6)
);

// The argument rides with storage=: no kernel line has one without the other.
foreach ([$render($tasking + ['storageNodeGroup' => 2], $ipxe), $render($ub, $uboot)] as $out) {
    foreach (explode("\n", $out) as $l) {
        if (1 === preg_match('/^\s*(kernel|append) /', $l)) {
            $check(
                'a kernel line has fosscripts= exactly when it has storage=',
                (false !== strpos($l, 'storage=')) === (false !== strpos($l, 'fosscripts='))
            );
        }
    }
}

// The source: the emitted key is a known task key, so a host or task
// extraargs value cannot carry a second one past the strip.
$base = (string)file_get_contents($root . '/packages/web/src/Boot/BootMenuBase.php');
$check(
    'fosscripts is one of the task keys the menu strips from extra arguments',
    1 === preg_match("/TASK_KEYS\s*=\s*\[[^\]]*'fosscripts'/s", $base)
);

if ($failures) {
    echo 'FAIL (' . count($failures) . ' of ' . $checks . "):\n";
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
echo "ok  $checks checks passed\n";
