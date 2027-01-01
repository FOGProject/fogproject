<?php
/** Firmware discovery evidence and structured component report regression tests. */

use FOG\Util\FirmwareDiscovery;
use FOG\Util\FirmwareUpdateHistory;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('firmware-evidence');
$t = new FogChecks();

$id = str_repeat('a', 40);
$device = ['deviceID' => $id, 'installed' => '1.2'];
$raw = ['DeviceId' => $id, 'FogCoverage' => true, 'Releases' => []];
$parsed = [['deviceID' => $id, 'version' => '1.2']];
$coverage = FirmwareDiscovery::coverage([$raw], $parsed, []);
$t->check('explicit successful empty comparison covers the component', [$id => '1.2'] === $coverage);
$raw['Releases'] = [['Version' => '2.0', 'FogCab' => 'invalid']];
$t->check('a dropped release invalidates the component coverage', [] === FirmwareDiscovery::coverage([$raw], $parsed, []));
$t->check('ambiguous repeated DeviceId cannot establish coverage', [] === FirmwareDiscovery::coverage([$raw], array_merge($parsed, $parsed), [['deviceID' => $id]]));
$raw['FogCoverage'] = false;
$t->check('unsupported or unqualified firmware coverage stays unknown',
    [] === FirmwareDiscovery::coverage([$raw], $parsed, [['deviceID' => $id]]));

$now = 1800000000;
$hash = str_repeat('b', 64);
$evidence = [
    'result' => 'success', 'devices' => $coverage, 'checkedTime' => $now,
    'catalogTime' => $now - 8 * 86400, 'catalogHash' => $hash,
];
$label = FirmwareDiscovery::label($device, $evidence, ['hash' => str_repeat('c', 64)], $now, false);
$t->check('catalog age and a newer hash warn without invalidating the checked result',
    strpos($label, 'No newer release in the catalog of 2027-01-07') === 0
    && false !== strpos($label, 'older than seven days')
    && false !== stripos($label, 'a newer catalog is cached'));
$t->check('absence of discovery is unknown', 'Discovery unknown' === FirmwareDiscovery::label($device, [], [], $now, false));
$t->check('pending verification is never an up-to-date claim',
    strpos(FirmwareDiscovery::label($device, $evidence, [], $now, true), 'Update pending verification') === 0);
$t->check('checked version changed',
    strpos(FirmwareDiscovery::label(['installed' => '1.3'] + $device, $evidence, [], $now, false), 'Discovery stale') === 0);
$t->check('check older than seven days is stale',
    strpos(FirmwareDiscovery::label($device, $evidence, [], $now + 7 * 86400 + 1, false), 'Discovery stale') === 0);
$t->check('failure takes precedence over a previously successful check',
    strpos(FirmwareDiscovery::label($device, ['result' => 'failed'] + $evidence, [], $now, false), 'Discovery failed') === 0);

$component = [
    'device' => $id, 'name' => 'System Firmware', 'previous' => '1.0',
    'target' => '2.0', 'checked' => '2.0', 'result' => 'updated', 'reason' => '', 'time' => time(),
];
$pack = static function (array $components): string {
    return base64_encode(json_encode(['version' => 1, 'components' => $components]));
};
$typed = FirmwareUpdateHistory::parse($pack([$component]), false);
$t->check('verified results carry the previous, chosen and checked versions',
    ['1.0', '2.0', '2.0'] === [$typed[$id]['previousVersion'], $typed[$id]['targetVersion'], $typed[$id]['checkedVersion']]);
$t->check('results with no chosen release cannot be recorded',
    null === FirmwareUpdateHistory::parse($pack([['target' => ''] + $component]), false));
$t->check('structured success requires readback',
    null === FirmwareUpdateHistory::parse($pack([['checked' => ''] + $component]), false));
$t->check('a duplicate component is rejected',
    null === FirmwareUpdateHistory::parse($pack([$component, $component]), false));
$t->check('pending is accepted only before terminal checkout',
    FirmwareUpdateHistory::parse($pack([['result' => 'pending'] + $component]), true) !== null
    && FirmwareUpdateHistory::parse($pack([['result' => 'pending'] + $component]), false) === null);
$t->finish();

