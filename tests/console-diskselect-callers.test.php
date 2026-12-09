<?php
/**
 * The two registered-host callers of Host::createImagePackage() pass the
 * disk-select mode in slot 19 (#2640).
 *
 * THE RULE. A boot-menu Deploy Image asks FOS to pick the target disk
 * (mode 2) only when FOG_DISKSELECT_CONSOLE is on, the image is not a
 * multiple-disk (mpa) image, and the host has no Host Primary Disk. Anything
 * else passes 0. An unattended Boot PIN never asks.
 *
 * Drives IpxeBootMenu::setTasking() (Quick Image, by qihost) and
 * IpxeBootMenu::deployImagePin() through tests/lib/bootmenu-render.php, one
 * scenario per process. The harness host records every createImagePackage()
 * argument; slot 19 is index 18. The hostless path is pinned by
 * tests/console-diskselect-falsetasking.test.php.
 *
 * Usage: php tests/console-diskselect-callers.test.php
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

$renderer = __DIR__ . '/lib/bootmenu-render.php';
$classFile = dirname(__DIR__) . '/packages/web/src/Boot/IpxeBootMenu.php';

/**
 * Renders one scenario in its own process.
 *
 * @param array $scenario the scenario
 *
 * @return string
 */
function cdRender(array $scenario)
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
 * The createImagePackage() calls of one render, or null when the line is
 * missing.
 *
 * @param string $out the render
 *
 * @return array|null
 */
function cdCalls($out)
{
    return 1 === preg_match('/^#package-args (.*)$/m', $out, $m)
        ? json_decode($m[1], true)
        : null;
}

/**
 * A scenario for a registered host.
 *
 * @param string $setting   FOG_DISKSELECT_CONSOLE
 * @param string $imageType the image type: n, mps, mpa
 * @param string $device    the host's Host Primary Disk
 * @param array  $more      keys added
 *
 * @return array
 */
function cdScenario($setting, $imageType, $device, array $more)
{
    return $more + [
        'request' => ['arch' => 'x86_64', 'platform' => 'bios'],
        'requestMacs' => ['aa:bb:cc:dd:ee:ff'],
        'login' => true,
        'settings' => ['FOG_DISKSELECT_CONSOLE' => $setting],
        'host' => [
            'id' => 1,
            'name' => 'testhost',
            'kernelDevice' => $device,
            'image' => ['id' => 1, 'imagetype' => $imageType],
        ],
        'printPackageArgs' => true,
    ];
}

/**
 * A Quick Image scenario (setTasking).
 *
 * @param string $setting   FOG_DISKSELECT_CONSOLE
 * @param string $imageType the image type, 'mpa' for a multiple-disk image
 * @param string $device    the Host Primary Disk, '' for none
 *
 * @return array
 */
function cdQuick($setting, $imageType = 'n', $device = '')
{
    return cdScenario(
        $setting,
        $imageType,
        $device,
        [
            'request' => [
                'arch' => 'x86_64', 'platform' => 'bios',
                'qihost' => '1', 'imageID' => '1',
                'username' => 'menuuser', 'password' => 'x',
            ],
        ]
    );
}

/**
 * A Boot PIN deploy scenario (deployImagePin).
 *
 * @param string $setting   FOG_DISKSELECT_CONSOLE
 * @param string $imageType the image type, 'mpa' for a multiple-disk image
 * @param string $device    the Host Primary Disk, '' for none
 * @param bool   $askDisk   the third argument; false is an unattended PIN
 *
 * @return array
 */
function cdPin($setting, $imageType = 'n', $device = '', $askDisk = true)
{
    return cdScenario(
        $setting,
        $imageType,
        $device,
        [
            'deployImagePin' => [
                'askDisk' => $askDisk,
                'image' => ['id' => 1, 'imagetype' => $imageType],
            ],
        ]
    );
}

// name => [scenario, expected slot 19]
$cases = [
    'setTasking, setting off' => [cdQuick('0'), 0],
    'setTasking, setting on' => [cdQuick('1'), 2],
    'setTasking, setting on, mpa image' => [cdQuick('1', 'mpa'), 0],
    'setTasking, setting on, Host Primary Disk' => [cdQuick('1', 'n', '/dev/sdb'), 0],
    'deployImagePin, setting off' => [cdPin('0'), 0],
    'deployImagePin, setting on' => [cdPin('1'), 2],
    'deployImagePin, setting on, mpa image' => [cdPin('1', 'mpa'), 0],
    'deployImagePin, setting on, Host Primary Disk' => [cdPin('1', 'n', '/dev/sdb'), 0],
    'deployImagePin, setting on, unattended (askDisk false)' => [cdPin('1', 'n', '', false), 0],
];

$fails = [];
$checks = 0;
foreach ($cases as $name => list($scenario, $want)) {
    $out = cdRender($scenario);
    $calls = cdCalls($out);
    $checks++;
    if (!is_array($calls) || 1 !== count($calls)) {
        $fails[] = "$name: expected one createImagePackage() call\n$out";
        continue;
    }
    $checks++;
    if (19 !== count($calls[0])) {
        $fails[] = "$name: expected 19 arguments, got " . count($calls[0]);
        continue;
    }
    $checks++;
    if ($want !== $calls[0][18]) {
        $fails[] = "$name: slot 19 is " . json_encode($calls[0][18])
            . ", want $want";
    }
}

if ($fails) {
    fwrite(STDERR, "FAIL: console disk select callers\n  - " . implode("\n  - ", $fails) . "\n");
    exit(1);
}
echo "PASS  console disk select callers ($checks checks)\n";
exit(0);
