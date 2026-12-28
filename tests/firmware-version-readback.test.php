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
    if ($matches->invoke(null, $target, $reported) !== $expected) {
        fwrite(STDERR, "FAIL: $name\n");
        exit(1);
    }
    echo "PASS: $name\n";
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
        || $matches->invoke(null, $fixture['approvedTarget'], $rows[0]) !== true
    ) {
        throw new \RuntimeException('The recorded physical readback did not match the approved target');
    }
    echo "PASS: retained physical readback parses and matches the approved target\n";
}
