<?php
/**
 * BootPin::humanMinutes(): the help lines on the PIN forms read in human
 * units (#2638).
 *
 * It picks the largest of minutes, hours, days and weeks that divides the
 * value exactly, so "Maximum: 1440 minutes" now reads "Maximum: 1 day" and
 * 90 stays "90 minutes" rather than "1.5 hours".
 *
 * Usage: php tests/boot-pin-human-minutes.test.php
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

use FOG\Items\BootPin;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('boot-pin-human-minutes');
$t = new FogChecks();

foreach ([
    1 => '1 minute',
    60 => '1 hour',
    90 => '90 minutes',
    1440 => '1 day',
    2880 => '2 days',
    10080 => '1 week',
    20160 => '2 weeks'
] as $minutes => $want) {
    $got = BootPin::humanMinutes($minutes);
    $t->check("{$minutes} reads '{$want}' (got '{$got}')", $want === $got);
}

$t->finish();
