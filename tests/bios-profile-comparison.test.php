<?php

declare(strict_types=1);

namespace FOG\Tests\BiosProfile;

use FOG\Util\BiosProfileComparison;

require_once __DIR__ . '/../packages/web/src/Util/BiosProfileComparison.php';

function expect($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: $message\nExpected: " . var_export($expected, true)
            . "\nActual: " . var_export($actual, true) . "\n");
        exit(1);
    }
}

$target = [
    'vendor' => 'Fixture Vendor',
    'model' => 'Fixture Model',
    'variant' => 'Variant A',
    'firmware' => 'V1',
    'provider' => 'thinklmi',
];
$entry = [
    'provider' => 'thinklmi',
    'id' => 'Beep',
    'type' => 'enumeration',
    'choices' => ['Enabled', 'Disabled'],
    'current' => 'Enabled',
    'access' => 'read-only',
];
$report = $target + ['schema' => 1, 'settings' => [$entry]];
$required = ['Beep' => ['mode' => 'required', 'value' => 'Enabled']];
$optional = ['Beep' => ['mode' => 'optional', 'value' => 'Disabled']];

expect(['Beep' => ['mode' => 'required', 'status' => 'match']], BiosProfileComparison::compare($target, $required, $report), 'Read-only match');
expect(['Beep' => ['mode' => 'optional', 'status' => 'different']], BiosProfileComparison::compare($target, $optional, $report), 'Optional mismatch');
expect(['Beep' => ['mode' => 'unmanaged', 'status' => 'unmanaged']], BiosProfileComparison::compare($target, ['Beep' => []], $report), 'Unmanaged default');
expect('unsupported', BiosProfileComparison::compare($target, $required, array_replace($report, ['settings' => []]))['Beep']['status'], 'Missing attribute');
expect('unknown', BiosProfileComparison::compare($target, $required, array_replace($report, ['settings' => [array_replace($entry, ['current' => null])]]))['Beep']['status'], 'Unreadable attribute');
expect(null, BiosProfileComparison::settings(array_replace($target, ['variant' => 'Variant B']), $report), 'Different variant');
expect(null, BiosProfileComparison::settings($target, array_replace($report, ['firmware' => 'V2'])), 'Different firmware');
expect(null, BiosProfileComparison::settings($target, array_replace($report, ['settings' => [$entry, $entry]])), 'Duplicate attribute');
expect(null, BiosProfileComparison::settings($target, array_replace($report, ['settings' => ['Beep' => $entry]])), 'Settings must be a list');
expect([], BiosProfileComparison::settings($target, array_replace($report, ['settings' => [array_replace($entry, ['provider' => 'hp-bioscfg'])]])), 'Different provider');
expect([], BiosProfileComparison::settings($target, array_replace($report, ['settings' => [array_replace($entry, ['label' => 'Supervisor Password'])]])), 'Sensitive label');
expect(null, BiosProfileComparison::settings($target, array_replace($report, ['settings' => [array_replace($entry, ['id' => '<script>'])]])), 'Unsafe identifier');
expect(false, BiosProfileComparison::accepts('Enabled', array_replace($entry, ['choices' => ['Enabled', 'Enabled']])), 'Ambiguous choices');
expect(false, BiosProfileComparison::accepts('Enabled', array_replace($entry, ['choices' => []])), 'Missing choices');
expect(false, BiosProfileComparison::accepts('Enabled', array_replace($entry, ['choices' => ['label' => 'Enabled']])), 'Choices must be a list');
expect(['Beep' => ['mode' => 'invalid', 'status' => 'unknown']], BiosProfileComparison::compare($target, [
    'Beep' => ['mode' => null, 'value' => 'Enabled'],
], $report), 'Explicit unknown mode cannot become unmanaged');

$integer = ['type' => 'integer', 'min' => -2, 'max' => 10, 'step' => 3];
expect(true, BiosProfileComparison::accepts(4, $integer), 'Integer step from lower bound');
expect(false, BiosProfileComparison::accepts(5, $integer), 'Wrong integer step');
expect(false, BiosProfileComparison::accepts('4', $integer), 'No numeric string coercion');
expect(false, BiosProfileComparison::accepts(4, array_replace($integer, ['step' => null])), 'Unknown increment');
expect(false, BiosProfileComparison::accepts(4, array_replace($integer, ['max' => 2])), 'Above maximum');

$string = ['type' => 'string', 'minLength' => 2, 'maxLength' => 4];
expect(true, BiosProfileComparison::accepts('Test', $string), 'Bounded string');
expect(false, BiosProfileComparison::accepts('Tests', $string), 'String too long');
expect(false, BiosProfileComparison::accepts("T\n", $string), 'Control characters');
expect(false, BiosProfileComparison::accepts('Test', ['type' => 'ordered-list']), 'Unsupported type');
echo "PASS BIOS profile comparison\n";
