<?php
/**
 * Deploy by Hardware Model on the iPXE boot menu (#3584).
 *
 * THE RISK. The entry deploys an image with no login. It must show only to an
 * unregistered or pending machine, only while some model holds an enabled
 * image, and its script must post the four SMBIOS strings the server matches.
 *
 * Renders the real IpxeBootMenu through tests/lib/bootmenu-render.php, one
 * scenario per process. The entry's parameters are the ones the schema step
 * writes: the step runs here against a recording database.
 *
 * The requests themselves are in deploy-by-model-db.test.php.
 *
 * Usage: php tests/ipxe-deploy-model-menu.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/deploy-model-menu-row.php';

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function dmRender(array $scenario)
{
    global $renderer, $classFile;
    $cmd = sprintf(
        '%s %s %s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($renderer),
        escapeshellarg((string)json_encode($scenario)),
        escapeshellarg($classFile)
    );
    return (string)shell_exec($cmd);
}

$params = deployModelParams();
$failed = 0;
$count = 0;
/**
 * One check, with the render that backs it.
 *
 * @param bool   $ok     the result
 * @param string $label  what it checks
 * @param string $render the render to print when it fails
 *
 * @return void
 */
$check = static function ($ok, $label, $render = '') use (&$failed, &$count) {
    ++$count;
    if ($ok) {
        return;
    }
    ++$failed;
    echo "FAIL: $label\n";
    if ('' !== $render) {
        echo '--- render ---' . "\n" . substr($render, -1500) . "\n";
    }
};

$check(null !== $params, 'the schema step writes the menu row');
foreach (
    [
        'param deploymodel 1',
        'param product ${product}',
        'param manufacturer ${manufacturer}',
        'param sysversion ${smbios/1.6.0}',
        'param mbproductname ${smbios/2.5.0}',
        'param sysserial ${serial}',
        'param caseasset ${asset}',
    ] as $line
) {
    $check(false !== strpos((string)$params, $line . "\n"), "the row posts: $line", (string)$params);
}
$check(
    0 !== strpos((string)$params, 'login') && false === strpos((string)$params, 'username'),
    'the row asks for no login',
    (string)$params
);

$row = [
    'id' => 40, 'name' => 'fog.deploymodel',
    'description' => 'Deploy by Hardware Model', 'regMenu' => '2',
    'params' => (string)$params,
];
$base = [
    'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
    'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
    'menuRows' => [$row],
];
$host = ['id' => 1, 'name' => 'testhost'];
$item = "item fog.deploymodel Deploy by Hardware Model\n";

$out = dmRender($base);
$check(false === strpos($out, 'fog.deploymodel'), 'hidden while no model has an enabled image', $out);

$out = dmRender($base + ['modelImages' => 1]);
$check(false !== strpos($out, $item), 'listed for an unregistered machine', $out);
foreach (
    [
        'param deploymodel 1',
        'param sysversion ${smbios/1.6.0}',
        'param mbproductname ${smbios/2.5.0}',
        'param sysserial ${serial}',
        'param caseasset ${asset}',
    ] as $line
) {
    $check(false !== strpos($out, $line), "the entry's script holds: $line", $out);
}
// The script jumps to :bootme at the first absent NIC, so a line after its
// NIC lines may not be sent.
$check(
    strpos((string)$params, 'param caseasset ') < strpos((string)$params, 'isset ${netX/mac}'),
    'the row posts the serial number and the asset tag before the NIC lines',
    (string)$params
);
// An entry an administrator edited keeps its text, without the two lines. The
// menu adds them when it draws the entry.
$edited = $base;
$edited['menuRows'] = [
    ['params' => str_replace(
        ["param sysserial \${serial}\n", "param caseasset \${asset}\n"],
        '',
        (string)$params
    )] + $row,
];
$out = dmRender($edited + ['modelImages' => 1]);
foreach (['param sysserial ${serial}', 'param caseasset ${asset}'] as $line) {
    $check(false !== strpos($out, $line), "an edited entry still posts: $line", $out);
}

$out = dmRender($base + ['modelImages' => 1, 'host' => $host + ['pending' => 1]]);
$check(false !== strpos($out, $item), 'listed for a pending machine', $out);

$out = dmRender($base + ['modelImages' => 1, 'host' => $host]);
$check(false === strpos($out, 'fog.deploymodel'), 'hidden for a registered host', $out);

$out = dmRender($base + ['modelImages' => 1, 'onNode' => true]);
$check(false !== strpos($out, $item), 'a storage node menu offers it too', $out);

// A submenu that holds only this entry is empty for a registered host, so it
// is not drawn and the menu does not change.
$inSubmenu = $base;
$inSubmenu['menuRows'] = [
    ['id' => 41, 'name' => 'fog.menu.imaging', 'description' => 'Imaging', 'submenu' => 1],
    ['parent' => 41] + $row,
];
$out = dmRender($inSubmenu + ['modelImages' => 1, 'host' => $host]);
$check(false === strpos($out, 'fog.menu.imaging'), 'its submenu is not drawn for a registered host', $out);
$out = dmRender($inSubmenu + ['modelImages' => 1]);
$check(
    false !== strpos($out, 'item fog.menu.imaging') && false === strpos($out, 'item fog.deploymodel'),
    'an unregistered machine sees the submenu, not the entry, on the top menu',
    $out
);

if ($failed) {
    echo "\n$failed of $count checks failed\n";
    exit(1);
}
echo "ok  $count checks passed\n";
exit(0);
