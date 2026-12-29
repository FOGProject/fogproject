<?php
/** A UEFI version may return as a raw number after the firmware reboot. */

spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'FOG\\') !== 0) {
        return;
    }
    $path = __DIR__ . '/../packages/web/src/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

use FOG\Items\HostFirmware;
use FOG\TaskHandling\MaintenanceInventory;

$matches = new \ReflectionMethod(MaintenanceInventory::class, 'matchesGrantedVersion');
$matches->setAccessible(true);
$report = static function (string $version, string $format, string $plugin): array {
    return ['version' => $version, 'versionFormat' => $format, 'plugin' => $plugin];
};
$cases = [
    ['exact target remains accepted', '0.1.52', $report('0.1.52', 'triplet', 'uefi_capsule'), true],
    ['MP518 raw readback matches the approved triplet', '0.1.52', $report('65588', 'number', 'uefi_capsule'), true],
    ['previous raw version is rejected', '0.1.52', $report('65587', 'number', 'uefi_capsule'), false],
    ['another plugin cannot reinterpret the number', '0.1.52', $report('65588', 'number', 'other'), false],
    ['another format cannot reinterpret the number', '0.1.52', $report('65588', 'plain', 'uefi_capsule'), false],
    ['leading-zero numeric report is rejected', '0.1.52', $report('065588', 'number', 'uefi_capsule'), false],
    ['triplet fields must fit the fwupd 32-bit layout', '0.256.52', $report('16777268', 'number', 'uefi_capsule'), false],
];
foreach ($cases as [$name, $target, $reported, $expected]) {
    if ($matches->invoke(null, $target, $reported, 'triplet') !== $expected) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    echo "PASS: $name\n";
}

/*
 * The stored format of the scan before the write decides how the raw number is
 * read. The pairs are those of fu_common_version_func() in fwupd 2.0.4's
 * libfwupdplugin/fu-self-test.c. That test has no 32-bit pair or bcd, so those
 * two follow fu_version_from_uint32(). dell-bios uses a Dell-style 1.15.2.
 * The neighbor is the number of the next lower version.
 */
$formats = [
    'quad' => [0xff000100, '255.0.1.0', 0xff0000ff],
    'triplet' => [0x00010034, '0.1.52', 0x00010033],
    'pair' => [0x00010034, '1.52', 0x00010033],
    'bcd' => [0x01100203, '1.10.2.3', 0x01100202],
    'intel-me' => [0x0b32057a, '11.11.50.1402', 0x0b320579],
    'intel-me2' => [0xb8320d84, '11.8.50.3460', 0xb8320d83],
    'intel-csme19' => [0x00000741, '19.0.0.1857', 0x00000740],
    'surface-legacy' => [0x226a4b00, '137.2706.768', 0x226a4aff],
    'surface' => [0x06001988, '6.25.136', 0x06001987],
    'dell-bios' => [0x00010f02, '1.15.2', 0x00010f01],
    'dell-bios-msb' => [0x010f0201, '1.15.2', 0x010f0101],
    'hex' => [0x000000c8, '0x000000c8', 0x000000c7],
];
$failed = 0;
$expect = static function (string $name, bool $expected, string $target, string $raw, string $format) use (
    $matches,
    $report,
    &$failed
): void {
    $ok = $matches->invoke(null, $target, $report($raw, 'number', 'uefi_capsule'), $format) === $expected;
    echo $ok ? 'PASS' : 'FAIL', ": $name\n";
    $failed += $ok ? 0 : 1;
};
foreach ($formats as $format => [$raw, $target, $neighbor]) {
    $expect("$format: $raw is $target", true, $target, (string)$raw, $format);
    $expect("$format: the neighbor $neighbor is not $target", false, $target, (string)$neighbor, $format);
    $expect("$format: a number past 32 bits is not $target", false, $target, (string)($raw + 0x100000000), $format);
    $expect("$format: a leading zero is not $target", false, $target, "0$raw", $format);
    foreach (array_diff(array_keys($formats), [$format]) as $wrong) {
        $expect("$format: stored as $wrong, $raw is not $target", false, $target, (string)$raw, $wrong);
    }
    $expect("$format: stored as an unlisted format, $raw is not $target", false, $target, (string)$raw, 'later-format');
    // With no usable format the number has no known meaning.
    foreach (['', 'number', 'plain', 'unknown'] as $none) {
        $expect("$format: stored as '$none', $raw is not $target", false, $target, (string)$raw, $none);
    }
}
// 17760258 is 1.15.2 as a triplet and 15.0.2 as a dell-bios version. So it
// proves an update to 1.15.2 only when the stored format is triplet.
foreach (['triplet' => true, 'dell-bios' => false, '' => false, 'number' => false] as $format => $same) {
    $expect("17760258 stored as '$format' for the target 1.15.2", $same, '1.15.2', '17760258', $format);
}
$expect('17760258 stored as dell-bios is 15.0.2', true, '15.0.2', '17760258', 'dell-bios');
// A release can write a section with zeros in front. LVFS names the ThinkPad P53
// BIOS N2NET66W 0.2.01; the computer reports 131073 after the restart, or 0.2.1
// when the metadata is loaded. Hex and plain versions are compared as text.
$expect('131073 as a triplet is the release 0.2.01', true, '0.2.01', '131073', 'triplet');
$expect('131072 is not the release 0.2.01', false, '0.2.01', '131072', 'triplet');
$expect('131082 (0.2.10) is not the release 0.2.01', false, '0.2.01', '131082', 'triplet');
$expect('131073 is not the release 0.2.010', false, '0.2.010', '131073', 'triplet');
$expect('131072 as a triplet is the release 0.2.00', true, '0.2.00', '131072', 'triplet');
$expect('131073 with no stored format is not 0.2.01', false, '0.2.01', '131073', '');
$expect('the hex text 0xc8 is not 0x000000c8', false, '0xc8', '200', 'hex');
foreach ([
    ['triplet', '0.2.1', '0.2.01', true], ['triplet', '0.2.01', '0.2.1', true], ['triplet', '0.2.10', '0.2.01', false],
    ['triplet', '0.2.1', '0.2.1.0', false], ['plain', '0.2.1', '0.2.01', false], ['', '0.2.1', '0.2.01', false],
] as [$format, $observed, $target, $same]) {
    $ok = $matches->invoke(null, $target, $report($observed, $format, 'uefi_capsule'), '') === $same;
    echo $ok ? 'PASS' : 'FAIL', ": the text $observed ('$format') for the target $target\n";
    $failed += $ok ? 0 : 1;
}
if ($failed) {
    fwrite(STDERR, "$failed stored format checks failed\n");
    exit(1);
}

// The optional private fixture is reconstructed from the retained physical
// readback. The original HTTP body was not stored, so do not call it a replay.
if (isset($argv[1])) {
    $fixture = json_decode((string)file_get_contents($argv[1]), true);
    if (!is_array($fixture) || ($fixture['storedState'] ?? '') !== 'Failed'
        || ($fixture['task'] ?? 0) !== 15
    ) {
        throw new \RuntimeException('Unexpected physical readback fixture');
    }
    $rows = HostFirmware::parse((string)json_encode($fixture['reported']));
    if (!is_array($rows) || count($rows) !== 1
        || $rows[0]['version'] !== '65588'
        || $rows[0]['versionFormat'] !== 'number'
        || $matches->invoke(null, $fixture['approvedTarget'], $rows[0], 'triplet') !== true
    ) {
        throw new \RuntimeException('The recorded physical readback did not match the approved target');
    }
    echo "PASS: retained physical readback parses and matches the approved target\n";
}
