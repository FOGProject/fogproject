<?php
/**
 * Firmware Inventory and Firmware Update on the iPXE boot menu (#2457,
 * phase 5).
 *
 * THE RISK. A technician at the boot console starts a firmware task from the
 * menu. That path makes a task from a login, so every trust check Deploy Image
 * has must run first and in order: the item hidden from this network, the
 * unregistered or pending host, the item password, the login, and the task
 * type permission (tasktype.29 or tasktype.30). A guard that goes missing makes
 * a task for an account that may not start it, or for a host with no record.
 *
 * WHAT THIS PINS, by rendering the real IpxeBootMenu through
 * tests/lib/bootmenu-render.php, one scenario per process:
 *   - the registered host's menu lists both entries; an unregistered and a
 *     pending host's does not
 *   - a valid login with the permission creates one task of the right type,
 *     named for the item and owned by the account, and chains to boot.php
 *   - the next boot of that host (the task in progress) carries the kernel
 *     argument of the type, read from the seeded schema step
 *   - no permission: "That account may not start ... tasks.", no task
 *   - the permission is per type: tasktype.29 does not open type 30
 *   - a bad password: "Invalid login!", no task
 *   - an item hidden by network, an unregistered or pending host, and a menu
 *     password each refuse, with no task
 *   - an unknown or missing fwtype is refused before any task exists
 *   - an active task on the host: the refusal is shown and the menu returns
 *   - the verifyCreds() branch asks in the order the brief names
 *
 * WHAT THIS DOES NOT COVER. The harness records the createImagePackage() call;
 * the task row it writes, and FirmwareHold at check-in, are the model's own
 * tests and the lab run.
 *
 * Usage: php tests/ipxe-firmware-menu-entries.test.php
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
function fwRender(array $scenario)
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
 * The tasks the menu asked the host to create, from the `#tasks` line.
 *
 * @param string $out the render
 *
 * @return array|null null when the line is missing
 */
function fwTasks($out)
{
    return 1 === preg_match('/^#tasks (.*)$/m', $out, $m)
        ? json_decode($m[1], true)
        : null;
}

/**
 * A posted firmware request from a registered host with a good login.
 *
 * @param string|null $fwtype the posted fwtype, null to leave it out
 * @param array       $more   fields that replace the defaults
 *
 * @return array
 */
function fwPost($fwtype, array $more = [])
{
    $request = [
        'arch' => 'x86_64', 'platform' => 'bios',
        'fwTask' => '1',
        'username' => 'menuuser', 'password' => 'x',
    ];
    if (null !== $fwtype) {
        $request['fwtype'] = $fwtype;
    }
    return $more + [
        'request' => $request,
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => true,
        'host' => ['id' => 1, 'name' => 'testhost'],
        'printTasks' => true,
    ];
}

$results = [];
$renders = [];
/**
 * Records one check, with the render that backs it.
 *
 * @param bool   $ok     the result
 * @param string $label  what it checks
 * @param string $render the render to print when it fails
 *
 * @return void
 */
$check = function ($ok, $label, $render = '') use (&$results, &$renders) {
    $results[] = [(bool)$ok, $label];
    if ('' !== $render) {
        $renders[$label] = $render;
    }
};

$registered = fwRender(
    [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'host' => ['id' => 1, 'name' => 'testhost'],
    ]
);
$unregistered = fwRender(
    [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    ]
);
$pending = fwRender(
    [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
    ]
);
foreach (['fog.fwinventory Firmware Inventory', 'fog.fwupdate Firmware Update'] as $item) {
    $check(
        false !== strpos($registered, "item $item\n"),
        "a registered host's menu lists $item",
        $registered
    );
    $check(
        false === strpos($unregistered, $item),
        "an unregistered host's menu does not list $item",
        $unregistered
    );
    $check(
        false === strpos($pending, $item),
        "a pending host's menu does not list $item",
        $pending
    );
}

// A valid login with the permission creates the task.
$out = fwRender(fwPost('inventory', [
    'host' => ['id' => 1, 'name' => 'fw-reserved', 'maintenanceOnly' => 1],
]));
$check(
    [] === fwTasks($out) && false !== strpos($out, 'reserved for firmware maintenance'),
    'a temporary host cannot enter the regular firmware task path',
    $out
);
$out = fwRender(fwPost('update'));
$check(
    [[30, 'iPXE Firmware Update', 'storedname']] === fwTasks($out),
    'update: one type 30 task, named for the item, owned by the account',
    $out
);
$check(
    false !== strpos($out, 'chain -ar http://10.0.0.1/fog/service/ipxe/boot.php##params')
    && false === strpos($out, 'That account may not'),
    'update: the script chains to boot.php so the task boots',
    $out
);
$out = fwRender(fwPost('inventory'));
$check(
    [[29, 'iPXE Firmware Inventory', 'storedname']] === fwTasks($out),
    'inventory: one type 29 task, named for the item, owned by the account',
    $out
);

// The next boot carries the type's own kernel argument. The harness has no
// task row, so the in-progress task is the scenario's, and the argument is
// the one the seeded step holds.
$schema = (string)file_get_contents($web . '/commons/schema.php');
// Step 522 seeds type 29 and step 526 seeds type 30.
foreach ([29 => [522, 'mode=firmware'], 30 => [526, 'mode=fwupdate']] as $type => $seed) {
    $re = "/\\($type,'[^']*','[^']*','[^']*','[^']*','([^']*)','/";
    $args = 1 === preg_match($re, fogSchemaStepText($schema, $seed[0]), $m)
        ? $m[1]
        : null;
    $out = fwRender(
        [
            'request' => ['arch' => 'x86_64', 'platform' => 'efi'],
            'host' => [
                'id' => 1, 'name' => 'testhost',
                'task' => [
                    'id' => 1, 'typeID' => $type, 'stateID' => 3,
                    'tasktype' => [
                        'id' => $type, 'imaging' => false,
                        'initneeded' => true, 'kernelArgs' => (string)$args,
                    ],
                ],
            ],
        ]
    );
    $kernel = '';
    foreach (explode("\n", $out) as $line) {
        if (0 === strpos($line, 'kernel ')) {
            $kernel = $line;
        }
    }
    $check(
        $seed[1] === $args && false !== strpos($kernel, $seed[1]),
        "the next boot of a type $type task carries {$seed[1]}",
        $out
    );
}

// No permission: the message, and no task.
$out = fwRender(fwPost('update', ['denyTypes' => [30]]));
$check(
    false !== strpos($out, 'echo That account may not start Firmware Update tasks.')
    && [] === fwTasks($out),
    'update without tasktype.30: the refusal is printed and no task is made',
    $out
);
$out = fwRender(fwPost('inventory', ['denyTypes' => [29]]));
$check(
    false !== strpos($out, 'echo That account may not start Firmware Inventory tasks.')
    && [] === fwTasks($out),
    'inventory without tasktype.29: the refusal is printed and no task is made',
    $out
);
$out = fwRender(fwPost('update', ['denyTypes' => [29]]));
$check(
    [[30, 'iPXE Firmware Update', 'storedname']] === fwTasks($out),
    'the permission is per type: tasktype.29 alone does not block type 30',
    $out
);
$out = fwRender(fwPost('inventory', ['denyTypes' => [30]]));
$check(
    [[29, 'iPXE Firmware Inventory', 'storedname']] === fwTasks($out),
    'the permission is per type: tasktype.30 alone does not block type 29',
    $out
);

// A bad password.
$out = fwRender(fwPost('update', ['badLogin' => true]));
$check(
    false !== strpos($out, 'echo Invalid login!') && [] === fwTasks($out),
    'a bad password prints Invalid login! and makes no task',
    $out
);

// The item is hidden by network: the client is outside the entry's scope.
$limit = [['menuID' => 17, 'network' => '10.9.8.0', 'prefix' => 24]];
$out = fwRender(
    fwPost('update', ['menuLimits' => $limit, 'remoteaddr' => '10.9.9.40'])
);
$check(
    false !== strpos($out, 'That menu is not available.')
    && [] === fwTasks($out),
    'an update entry limited to another network is refused and makes no task',
    $out
);
$out = fwRender(
    fwPost('update', ['menuLimits' => $limit, 'remoteaddr' => '10.9.8.40'])
);
$check(
    [[30, 'iPXE Firmware Update', 'storedname']] === fwTasks($out),
    'the same entry is allowed inside its network (control)',
    $out
);
// Hiding the inventory entry does not hide the update entry.
$out = fwRender(
    fwPost('update', ['menuLimits' => [['menuID' => 16] + $limit[0]], 'remoteaddr' => '10.9.9.40'])
);
$check(
    [[30, 'iPXE Firmware Update', 'storedname']] === fwTasks($out),
    'a network limit on the inventory entry does not refuse update',
    $out
);

// An unregistered or pending host is refused, with no falseTasking path.
$out = fwRender(fwPost('maintenance-availability', ['host' => []]));
$check(
    false !== strpos($out, 'That menu is not available.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'a direct request for default-off maintenance availability is refused',
    $out
);
$out = fwRender(fwPost('maintenance-inventory', [
    'host' => ['id' => 1, 'name' => 'pending', 'pending' => 1],
    'settings' => [
        'FOG_FIRMWARE_MAINTENANCE_HOSTS' => '1',
        'FOG_FIRMWARE_MAINTENANCE_INVENTORY' => '1',
    ],
]));
$check(
    false !== strpos($out, 'That menu is not available.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'a pending host cannot use the temporary inventory menu',
    $out
);
$out = fwRender(fwPost('update', ['host' => []]));
$check(
    false !== strpos($out, 'echo This host must be registered before it can be imaged.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'an unregistered host is refused and makes no task and no token',
    $out
);
$out = fwRender(fwPost('inventory', ['host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1]]));
$check(
    false !== strpos($out, 'echo This host must be registered before it can be imaged.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'a pending host is refused and makes no task and no token',
    $out
);
// An administrator can show an item to an unregistered (0) or pending (6)
// host. The menu gate then lets it through, so the task step refuses a host
// with no record on its own: there is no falseTasking() path.
$out = fwRender(fwPost('update', ['host' => [], 'regMenu' => ['fog.fwupdate' => 0]]));
$check(
    false !== strpos($out, 'echo This host must be registered before it can start a firmware task.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'an unregistered host shown the item by regMenu 0 still gets no task and no token',
    $out
);
$out = fwRender(
    fwPost(
        'inventory',
        [
            'host' => ['id' => 1, 'name' => 'testhost', 'pending' => 1],
            'regMenu' => ['fog.fwinventory' => 6],
        ]
    )
);
$check(
    false !== strpos($out, 'echo This host must be registered before it can start a firmware task.')
    && [] === fwTasks($out) && false === strpos($out, 'fogtoken='),
    'a pending host shown the item by regMenu 6 still gets no task and no token',
    $out
);

// A menu password.
$out = fwRender(fwPost('update', ['menuPasswords' => [17 => 'pw'], 'httpproto' => 'https']));
$check(
    false !== strpos($out, 'echo Enter the password.') && [] === fwTasks($out),
    'a password on the update entry: no password, no task',
    $out
);
$out = fwRender(
    fwPost(
        'update',
        [
            'menuPasswords' => [17 => 'pw'],
            'httpproto' => 'https',
            'request' => fwPost('update')['request'] + ['menupass17' => 'wrong'],
        ]
    )
);
$check(
    false !== strpos($out, 'echo That password is not valid.') && [] === fwTasks($out),
    'a password on the update entry: a wrong password, no task',
    $out
);
$out = fwRender(
    fwPost(
        'update',
        [
            'menuPasswords' => [17 => 'pw'],
            'httpproto' => 'https',
            'request' => fwPost('update')['request'] + ['menupass17' => 'pw'],
        ]
    )
);
$check(
    [[30, 'iPXE Firmware Update', 'storedname']] === fwTasks($out),
    'a password on the update entry: the right password makes the task',
    $out
);

// An unknown or missing fwtype is refused before any task exists.
foreach (['dbx' => 'dbx', 'Update' => 'Update', 'empty' => '', 'missing' => null, 'update ' => 'update '] as $label => $value) {
    $out = fwRender(fwPost($value));
    $check(
        false !== strpos($out, 'echo Unknown firmware task.') && [] === fwTasks($out),
        "fwtype $label is refused as an unknown firmware task, no task",
        $out
    );
}

// A task the constructor did not see, of any type: createImagePackage() would
// keep that task and the menu would boot it, so the menu refuses first and
// never calls createImagePackage(). A host whose task the constructor sees
// boots it and never reaches the login, so this guard is defense in depth.
// `taskAfterFirstRead` hides the task from the constructor's read only.
foreach ([1 => 'a Deploy', 30 => 'a Firmware Update', 29 => 'a Firmware Inventory'] as $activeType => $what) {
    $out = fwRender(
        fwPost(
            'update',
            [
                'host' => [
                    'id' => 1, 'name' => 'testhost', 'taskAfterFirstRead' => true,
                    'task' => ['id' => 5, 'typeID' => $activeType, 'stateID' => 3],
                ],
            ]
        )
    );
    $check(
        false !== strpos($out, 'echo This host already has an active task.')
        && [] === fwTasks($out)
        && false !== strpos($out, 'chain -ar http://10.0.0.1/fog/service/ipxe/boot.php##params'),
        "an active task of $what: refused, createImagePackage is not called, the menu chains back",
        $out
    );
}

// Source order. The behavior above proves each guard; this proves the order
// the brief names, which a behavior test cannot see.
$src = (string)file_get_contents($classFile);
$start = (int)strpos($src, "hasRequestParam('fwTask')");
$branch = substr($src, $start, (int)strpos($src, "hasRequestParam('menuaccess')", $start) - $start);
$order = ['_refuseNotVisible(', '_refuseUnregistered(', '_refuseMenuPassword(', '_mayStart(', '_firmwareTasking('];
$at = [];
foreach ($order as $needle) {
    $at[] = strpos($branch, $needle);
}
$check(
    !in_array(false, $at, true) && $at === (function ($a) {
        sort($a);
        return $a;
    })($at),
    'the fwTask branch asks _refuseNotVisible, _refuseUnregistered, _refuseMenuPassword, _mayStart, then makes the task'
);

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
        foreach ($results as $r) {
            if (!$r[0] && $r[1] === $what) {
                echo "--- render, $what ---\n" . substr($out, -1500) . "\n";
            }
        }
    }
    echo "\n$failed of " . count($results) . " checks failed\n";
    exit(1);
}
echo 'ok  ' . count($results) . " checks passed\n";
exit(0);
