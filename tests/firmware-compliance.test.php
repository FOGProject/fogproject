<?php
/**
 * Firmware minimums use the device's fwupd format and require a comparable
 * version for every configured GUID.
 *
 * @category Tests
 * @package FOGProject
 */

use FOG\Items\HostFirmware;
use FOG\Util\FirmwareCompliance;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('firmware-compliance');
$t = new FogChecks();

foreach ([
    ['plain', 'V10', 'V2', -1],
    ['plain', 'v1', 'V1', 1],
    ['number', '00042', '42', 0],
    ['number', '9223372036854775807', '9223372036854775806', 1],
    ['number', '9223372036854775808', '9223372036854775807', null],
    ['pair', '1.10', '1.2', 1],
    ['bcd', '20.02', '20.2', 0],
    ['triplet', '10.0.2', '10.0.11', -1],
    ['dell-bios', '1.24.0', '1.23.9', 1],
    ['dell-bios-msb', '1.03.9', '1.3.9', 0],
    ['surface', '1.121.0', '1.120.9', 1],
    ['surface-legacy', '2.0.0', '1.100.10', 1],
    ['quad', '1.2.3.009', '1.2.3.10', -1],
    ['intel-me', '11.8.91.1', '11.8.90.10', 1],
    ['intel-me2', '11.8.91.1', '11.8.90.10', 1],
    ['intel-csme19', '19.0.1.1', '19.0.1.10', -1],
    ['hex', '0x0000000000000010', '0x0f', 1],
    ['hex', '0x0', '0x00', -1],
    ['hex', '0xffffffff', '0x80000000', 1],
    ['hex', '0x100000000', '0x10', null],
    ['hex', '10', '0x0a', null],
    ['triplet', '1.2', '1.2.3', null],
    ['triplet', '2.0.9223372036854775808', '1.0.0', null],
    ['triplet', '1.0.0~rc1', '1.0.0', null],
    ['plain', "1\n2", '1.0', null],
    ['plain', '', '1.0', null],
    ['unknown', '1.0', '1.0', null],
    ['future-format', '1.0', '1.0', null],
] as [$format, $installed, $minimum, $expected]) {
    $t->check(
        "$format: $installed compared with $minimum",
        $expected === FirmwareCompliance::compareVersions($installed, $minimum, $format)
    );
}

$guid = '12345678-1111-2222-aaaa-123456789abc';
$other = 'aaaaaaaa-1111-2222-aaaa-123456789abc';
$required = ['guid' => $guid, 'version' => '1.2.10', 'versionFormat' => 'triplet'];
$second = ['guid' => $other, 'version' => '2', 'versionFormat' => 'number'];
$reported = [
    'DeviceId' => str_repeat('a', 40),
    'Name' => 'System firmware',
    'Guid' => [strtoupper($guid), $guid],
    'Version' => '1.2.10',
    'VersionFormat' => 'triplet',
];
$scan = static function (array $devices): ?array {
    return HostFirmware::parse((string)json_encode(['Devices' => $devices]));
};
$check = static function ($description, $expected, $requirements, $devices, $pending = false) use ($t) {
    $result = FirmwareCompliance::evaluate($requirements, $devices, $pending);
    $t->check($description, $expected === $result['status']);
    return $result;
};
$check('an unconfigured model needs no report', FirmwareCompliance::NO_REQUIREMENT, [], null, true);
$check('no model needs no report', FirmwareCompliance::NO_REQUIREMENT, [], null);
$check('a missing report stays unknown', FirmwareCompliance::UNKNOWN, [$required], null);
$check('a missing device stays unknown', FirmwareCompliance::UNKNOWN, [$required], []);
$check('pending verification ignores installed versions', FirmwareCompliance::PENDING, [$required], $scan([$reported]), true);
$check('a device at the minimum passes', FirmwareCompliance::COMPLIANT, [$required], $scan([$reported]));
$check('every configured GUID needs a device', FirmwareCompliance::UNKNOWN, [$required, $second], $scan([$reported]));

$finalScan = static function (array $devices): ?array {
    return HostFirmware::parseVerification((string)json_encode(['Devices' => $devices]));
};
$t->check('a final scan preserves the same device rows as inventory', $scan([$reported]) === $finalScan([$reported]));
$t->check('a final scan without devices supplies no evidence', null === $finalScan([]));
$placeholder = ['Plugin' => 'uefi'];
$t->check('fwupd placeholders with no GUID do not hide comparable devices', $finalScan([$reported]) === $finalScan([$placeholder, $reported]));
$t->check('fwupd placeholders alone supply no evidence', null === $finalScan([$placeholder]));
$t->check('an offer list is a preliminary report even if the offered releases are empty', null === $finalScan([
    $reported + ['Releases' => []]
]));
$unreadable = array_replace($reported, ['DeviceId' => 'missing']);
$t->check('a final scan cannot discard a device that shares a required GUID', null === $finalScan([$reported, $unreadable]));
foreach (['missing' => array_diff_key($reported, ['Name' => true]), 'empty' => array_replace($reported, ['Name' => ' '])] as $what => $nameless) {
    $check("a final scan keeps a device whose name is $what", FirmwareCompliance::COMPLIANT, [$required], $finalScan([$nameless]));
}
$t->check('the display snapshot still accepts the readable device', 1 === count($scan([$reported, $unreadable]) ?? []));
$t->check('the final scan cannot truncate a device list', null === $finalScan(array_fill(0, HostFirmware::MAX_DEVICES + 1, $reported)));
$t->check('the final scan cannot truncate a GUID list', null === $finalScan([
    array_replace($reported, ['Guid' => array_fill(0, HostFirmware::MAX_GUIDS + 1, $guid)])
]));
$t->check('a malformed GUID cannot be cleaned into evidence', null === $finalScan([
    array_replace($reported, ['Guid' => ["$guid\n"]])
]));
$check('the final scan cannot invent a format', FirmwareCompliance::UNKNOWN, [$required], $finalScan([
    array_diff_key($reported, ['VersionFormat' => true])
]));

$check(
    'a different reported format is not comparable',
    FirmwareCompliance::UNKNOWN,
    [$required],
    $scan([array_replace($reported, ['VersionFormat' => 'plain'])])
);
// Two equal disks report one GUID. Each of them must pass.
$twin = ['DeviceId' => str_repeat('b', 40)];
foreach ([
    ['both at the minimum', FirmwareCompliance::COMPLIANT, []],
    ['one below the minimum', FirmwareCompliance::BELOW, ['Version' => '1.2.9']],
    ['one with a version that cannot be compared', FirmwareCompliance::UNKNOWN, ['VersionFormat' => 'plain']],
] as [$what, $status, $change]) {
    $pair = [$reported, array_replace($reported, $twin, $change)];
    $check('two devices with one GUID, ' . $what, $status, [$required], $scan($pair));
    $result = $check('in the other order, ' . $what, $status, [$required], $scan(array_reverse($pair)));
    $t->check(
        'the result shows the device that fails, ' . $what,
        ($change['Version'] ?? '1.2.10') === $result['devices'][0]['installed']
    );
}
$result = $check(
    'an unmet minimum and an unknown device retain separate results',
    FirmwareCompliance::BELOW,
    [$required, $second],
    $scan([array_replace($reported, ['Version' => '1.2.9'])])
);
$t->check('the result identifies the device and both versions', [
    'guid' => $guid,
    'name' => 'System firmware',
    'installed' => '1.2.9',
    'minimum' => '1.2.10',
    'versionFormat' => 'triplet',
    'status' => FirmwareCompliance::BELOW,
] === $result['devices'][0]);
$t->check('the missing second device stays unknown', FirmwareCompliance::UNKNOWN === $result['devices'][1]['status']);

// The sentence that the computer, the task log and the API show.
$alone = FirmwareCompliance::evaluate([$second], $scan([$reported]));
$t->check(
    'a device that this computer did not report is named, and the text says so',
    'This computer did not report the firmware device Dock (' . $second['guid'] . ').'
    . ' This deployment requires it with at least version ' . $second['version'] . '.'
    === FirmwareCompliance::refusal($alone, [$second['guid'] => 'Dock'])
);
$t->check(
    'without a known name the text has the GUID once',
    1 === substr_count(FirmwareCompliance::refusal($alone), $second['guid'])
    && false === strpos(FirmwareCompliance::refusal($alone), '(')
);
$t->check(
    'a reported version that cannot be compared is another sentence, with both versions',
    'The firmware version 1.2.10 of System firmware cannot be compared with the required minimum 1.2.10.'
    === FirmwareCompliance::refusal(
        FirmwareCompliance::evaluate([$required], $scan([array_replace($reported, ['VersionFormat' => 'plain'])]))
    )
);
$t->check(
    'a device reported with no version has a text without a gap',
    'This computer reported no firmware version for System firmware. This deployment requires at least version 1.2.10.'
    === FirmwareCompliance::refusal(
        FirmwareCompliance::evaluate([$required], $scan([array_replace($reported, ['Version' => ''])]))
    )
);
$t->check('deviceNames() names every GUID of a device, the first device wins', [
    'a' => 'One', 'b' => 'One', 'c' => 'Two'
] === FirmwareCompliance::deviceNames([
    ['name' => 'One', 'guids' => ['a', 'b']],
    ['name' => 'Two', 'guids' => ['b', 'c']]
]));
$t->finish();
