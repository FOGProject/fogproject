<?php

use FOG\Util\CaptureOS;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('capture-os-choice');
$t = new FogChecks();
$disk = '/dev/vda';
$windows = [
    'family' => 'windows', 'kind' => 'client', 'generation' => '11',
    'name' => 'Windows 11 Pro 24H2', 'product_name' => 'Windows 10 Pro',
    'edition_id' => 'Professional', 'build' => 26100, 'version' => '24H2',
    'osID' => 1,
];
$doc = [
    'schema_version' => 1, 'disk' => $disk, 'status' => 'detected',
    'candidates' => [$windows], 'issues' => [],
];
$choose = static function (array $input, string $selected = '/dev/vda'): ?array {
    return CaptureOS::choice(json_encode($input), $selected);
};
$winner = $choose($doc);
$t->check('the accepted native ID comes from the classification', 10 === ($winner['osID'] ?? null));
$t->check('the original Windows product name is preserved', 'Windows 10 Pro' === ($winner['productName'] ?? null));
$t->check('the Windows edition is a separate field', 'Professional' === ($winner['editionID'] ?? null));
$t->check('the Windows build is a separate number', 26100 === ($winner['build'] ?? null));
$t->check('a report from another disk cannot select an OS', null === $choose($doc, '/dev/vdb'));
foreach (['unknown', 'incomplete', 'ambiguous'] as $status) {
    $t->check($status . ' cannot select even with a candidate', null === $choose(['status' => $status] + $doc));
}
$t->check('a partial report cannot select', null === $choose(['issues' => [['reason' => 'encrypted']]] + $doc));
$t->check('two matching installations are still ambiguous', null === $choose(['candidates' => [$windows, $windows]] + $doc));
$t->check('new schemas need an explicit reader', null === $choose(['schema_version' => 2] + $doc));
$server = ['kind' => 'server', 'generation' => 'Server 2025'] + $windows;
$t->check('Server has its own native OS ID', 11 === ($choose(['candidates' => [$server]] + $doc)['osID'] ?? null));
$linux = [
    'family' => 'linux', 'name' => 'Debian GNU/Linux 12 (bookworm)',
    'distribution_id' => 'debian', 'distribution' => 'Debian GNU/Linux', 'version' => '12',
];
$t->check('Linux uses the native Linux OS ID', 50 === ($choose(['candidates' => [$linux]] + $doc)['osID'] ?? null));
$t->check('control characters are refused', null === $choose(['candidates' => [["name" => "Unknown\nName"] + $linux]] + $doc));
$t->finish();
