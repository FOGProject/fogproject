<?php
/**
 * The boot menu loads ipxe.efi first for a hardware model that asks for it
 * (#4477).
 *
 * THE RISK. A script that chains ipxe.efi again and again, or that chains a
 * shim, is a computer that never boots. A script for the wrong request is a
 * task that never starts.
 *
 * Renders the real IpxeBootMenu through tests/lib/bootmenu-render.php, one
 * scenario per process, with the real matcher and the real rule catalog over
 * the rows below. Each "normal answer" case changes one input of a case that
 * prints the script.
 *
 * Usage: php tests/boot-ipxe-network-driver.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$root = dirname(__DIR__);
$t = new FogChecks();

/**
 * Renders one scenario in its own process.
 *
 * @param array  $scenario the scenario
 * @param string $class    the menu class
 *
 * @return array the script, the faults, the model reads, the task lines
 */
function ndRender(array $scenario, $class = 'IpxeBootMenu')
{
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg(__DIR__ . '/lib/bootmenu-render.php'),
        escapeshellarg((string)json_encode($scenario + ['printFaults' => 1, 'printTaskWrites' => 1])),
        escapeshellarg(dirname(__DIR__) . "/packages/web/src/Boot/$class.php")
    );
    $out = (string)shell_exec($cmd);
    $at = (int)strpos($out, '#faults ');
    $tail = substr($out, $at);
    $json = static function ($name) use ($tail) {
        return 1 === preg_match('/^#' . $name . ' (.*)$/m', $tail, $m) ? json_decode($m[1], true) : null;
    };
    return [
        substr($out, 0, $at), $json('faults'), $json('model-reads'),
        [$json('harness-task-saves'), $json('harness-arms')],
    ];
}

// Model 1 has the setting on, model 2 off.
$models = [
    ['hwmID' => 1, 'hwmName' => 'On', 'hwmIpxeDriver' => 1],
    ['hwmID' => 2, 'hwmName' => 'Off', 'hwmIpxeDriver' => 0],
];
$rule = static function ($model, $source, $pattern) {
    return [
        'hwrModelID' => $model, 'hwrManufacturerID' => 1, 'hwrSource' => $source,
        'hwrMode' => 'exact', 'hwrPattern' => $pattern, 'hwrConditions' => null,
    ];
};
$tables = [
    'hardwareModels' => $models,
    'hardwareModelRules' => [
        $rule(1, 'sysproduct', '82C4'), $rule(1, 'sysversion', 'LENOVO V14-IIL'), $rule(2, 'sysproduct', 'OTHER'),
    ],
    'hardwareManufacturers' => [['hwfID' => 1, 'hwfName' => 'LENOVO']],
    'hardwareManufacturerAliases' => [],
];
$request = ['arch' => 'x86_64', 'buildarch' => 'x86_64', 'platform' => 'efi', 'netchip' => 'SNP'];
$host = [
    'request' => $request,
    'host' => [
        'id' => 1, 'name' => 'testhost', 'hardwareModelID' => 1,
        'task' => [
            'id' => 1, 'typeID' => 1,
            'tasktype' => ['id' => 1, 'imaging' => true, 'initneeded' => true, 'kernelArgs' => 'type=down'],
            'image' => ['id' => 1, 'name' => 'img', 'path' => 'img', 'osID' => 9, 'imageTypeID' => 1],
        ],
    ],
    'modelTables' => $tables,
    'fognetwork' => [
        'NET_boot_uefi32' => 'i386-efi/snponly.efi',
        'NET_boot_uefi64' => 'secureboot-local/snponly-shimx64.efi',
        'NET_boot_arm64' => 'arm64-efi/snponly.efi',
    ],
];
$new = ['host' => []] + $host;
$new['request'] += ['manufacturer' => 'LENOVO', 'product' => '82C4'];

$chain = implode("\n", [
    'params',
    'param mac0 ${net0/mac}',
    'param arch ${arch}',
    'param platform ${platform}',
    'param buildarch ${buildarch}',
    'param product ${product}',
    'param manufacturer ${manufacturer}',
    'param ipxever ${version}',
    'param filename ${filename}',
    'param sysuuid ${uuid}',
    'param sysserial ${serial}',
    'param mbserial ${board-serial}',
    'param caseasset ${asset}',
    'param sysversion ${smbios/1.6.0}',
    'param mbproductname ${smbios/2.5.0}',
    'param memserial0 ${smbios/0.17.24.0}',
    'param memserial1 ${smbios/1.17.24.0}',
    'param memserial2 ${smbios/2.17.24.0}',
    'param memserial3 ${smbios/3.17.24.0}',
    'param memserial4 ${smbios/4.17.24.0}',
    'param memserial5 ${smbios/5.17.24.0}',
    'param memserial6 ${smbios/6.17.24.0}',
    'param memserial7 ${smbios/7.17.24.0}',
    'isset ${netX/mac} && param macboot ${netX/mac} ||',
    'isset ${net1/mac} && param mac1 ${net1/mac} || goto bootme',
    'isset ${net2/mac} && param mac2 ${net2/mac} || goto bootme',
    'isset ${net3/mac} && param mac3 ${net3/mac} || goto bootme',
    'isset ${net4/mac} && param mac4 ${net4/mac} || goto bootme',
    'isset ${net5/mac} && param mac5 ${net5/mac} || goto bootme',
    'isset ${net6/mac} && param mac6 ${net6/mac} || goto bootme',
    'isset ${net7/mac} && param mac7 ${net7/mac} || goto bootme',
    ':bootme',
    'chain -ar boot.php##params',
]) . "\n";
$script = static function ($file) use ($chain) {
    return implode("\n", [
        '#!ipxe',
        'echo A message about a missing image CMDLINE is normal here.',
        'imgfree <CMDLINE> && goto fognetdriver ||',
        'isset ${next-server} || goto fognetdriver',
        'echo Loading ipxe.efi for this hardware model...',
        'chain --autofree tftp://${next-server}/' . $file . ' fog-netdriver ||',
        ':fognetdriver',
    ]) . "\n" . $chain;
};

/**
 * Checks that a scenario prints one exact script.
 */
$prints = static function ($label, array $scenario, $want) use ($t) {
    list($out, $faults, , $task) = ndRender($scenario);
    $t->check("$label: the short script, and nothing else, got:\n$out", $want === $out);
    $t->check("$label: no fault, got " . json_encode($faults), [] === $faults);
    $t->check("$label: the task is not saved or armed, got " . json_encode($task), [0, 0] === $task);
};
/**
 * Checks that a scenario gets what the same request without netchip gets.
 */
$normal = static function ($label, array $scenario, $class = 'IpxeBootMenu', $wantFaults = 0) use ($t) {
    list($out, $faults, $reads) = ndRender($scenario, $class);
    unset($scenario['request']['netchip']);
    list($want) = ndRender($scenario, $class);
    $t->check("$label: the normal answer, got:\n" . substr($out, 0, 600), $want === $out);
    $t->check(
        "$label: the normal answer is a menu or a task",
        1 === preg_match('/^(?:kernel |:MENU|bootz |booti |LABEL |label )/m', $want)
    );
    $t->check("$label: no line of the short script", false === strpos($out, 'netdriver'));
    $t->check("$label: $wantFaults fault(s), got " . json_encode($faults), is_array($faults) && $wantFaults === count($faults));
    return $reads;
};

// --- the script ----------------------------------------------------------------
$prints('a registered host', $host, $script('secureboot-local/ipxe.efi'));
foreach (['NII', 'MNP'] as $chip) {
    $prints($chip, array_replace_recursive($host, ['request' => ['netchip' => $chip]]), $script('secureboot-local/ipxe.efi'));
}
// As the Location plugin does: the next request stays on this server.
$prints(
    'a plugin moved the web server',
    $host + ['hookMutations' => ['BOOT_ITEM_NEW_SETTINGS' => ['webserver' => '10.9.9.9']]],
    $script('secureboot-local/ipxe.efi')
);
$prints(
    'a driver of iPXE',
    array_replace_recursive($host, ['request' => ['netchip' => '82574l']]),
    "#!ipxe\nimgfree ||\n" . $chain
);
$prints('an unregistered computer, by product', $new, $script('secureboot-local/ipxe.efi'));
$version = $new;
$version['request'] = ['product' => 'nothing', 'sysversion' => 'Lenovo V14-IIL'] + $new['request'];
$prints('an unregistered computer, by sysversion only', $version, $script('secureboot-local/ipxe.efi'));
$noModel = $new;
$noModel['host'] = ['hardwareModelID' => ''] + $host['host'];
$prints('a registered host with no model, by product', $noModel, $script('secureboot-local/ipxe.efi'));

// A plugin on these events sees the task or edits the menu, and neither is here.
$events = array_column((array)json_decode(ndRender($host + ['hooks' => 1])[0], true), 'event');
$t->check(
    'the short script fires no menu and no task event, got ' . json_encode($events),
    [] === array_diff($events, ['BOOT_ITEM_NEW_SETTINGS'])
);

// --- the file ------------------------------------------------------------------
foreach ([
    'buildarch i386' => [['arch' => 'i386', 'buildarch' => 'i386'], [], 'i386-efi/ipxe.efi'],
    'buildarch i386 on a 64-bit CPU' => [['arch' => 'x86_64', 'buildarch' => 'i386'], [], 'i386-efi/ipxe.efi'],
    'arm64' => [['arch' => 'arm64', 'buildarch' => 'arm64'], [], 'arm64-efi/ipxe.efi'],
    'arm64 shim' => [
        ['arch' => 'arm64', 'buildarch' => 'arm64'],
        ['NET_boot_arm64' => 'secureboot/arm64-efi/snponly-shimaa64.efi'],
        'secureboot/arm64-efi/ipxe.efi',
    ],
    'x86_64 with no folder' => [[], ['NET_boot_uefi64' => 'snponly.efi'], 'ipxe.efi'],
] as $label => list($fields, $files, $want)) {
    $prints($label, array_replace_recursive($host, ['request' => $fields, 'fognetwork' => $files]), $script($want));
}

// --- the normal answer ---------------------------------------------------------
$normal('platform pcbios', array_replace_recursive($host, ['request' => ['platform' => 'pcbios']]));
$normal('U-Boot', $host, 'UbootBootMenu');
$normal('a host whose model has the setting off', array_replace_recursive($host, ['host' => ['hardwareModelID' => 2]]));
$normal(
    // The model of the host wins over the one that its strings match.
    'a host of model 2 that matches model 1',
    array_replace_recursive($new, ['host' => ['hardwareModelID' => 2] + $host['host']])
);
$normal('an unregistered computer whose model has it off', array_replace_recursive($new, ['request' => ['product' => 'OTHER']]));
$normal('a computer with no model', array_replace_recursive($new, ['request' => ['product' => 'nothing']]));
$normal('another manufacturer', array_replace_recursive($new, ['request' => ['manufacturer' => 'DELL']]));
$off = $new;
$off['modelTables']['hardwareModels'][0]['hwmIpxeDriver'] = 0;
$reads = $normal('no model has the setting', $off);
$t->check('no model has the setting: one read, and no match, got ' . json_encode($reads), ['hardwareModels'] === $reads);
$t->check('a request without netchip reads no model', [] === ndRender(['request' => array_diff_key($request, ['netchip' => 1])] + $host)[2]);
$normal('no boot file', ['fognetwork' => []] + $host);
foreach (['secureboot-local/ipxe-shimx64.efi', 'ipxe.efi', 'secureboot-local/'] as $file) {
    $normal("the boot file $file", array_replace_recursive($host, ['fognetwork' => ['NET_boot_uefi64' => $file]]));
}
$normal('a failed read', $host + ['modelReadThrows' => 1], 'IpxeBootMenu', 1);

// --- what sends netchip --------------------------------------------------------
$functions = (string)file_get_contents($root . '/lib/common/functions.sh');
$t->check(
    'default.ipxe sends the three params after caseasset',
    1 === substr_count(
        $functions,
        '\nparam caseasset \${asset}\nparam sysversion \${smbios/1.6.0}\nparam mbproductname \${smbios/2.5.0}'
        . '\nparam netchip \${netX/chip}\nparam memserial0 '
    )
);
$t->check(
    'the boot menu never sends netchip, so the next answer is the normal one',
    false === strpos((string)file_get_contents($root . '/packages/web/src/Boot/IpxeBootMenu.php'), 'param netchip')
);

$t->finish(' (boot-ipxe-network-driver)');
