<?php
/**
 * Version information follows the updater's sources and compares known formats.
 *
 * PHP version 7.4+
 */
require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Util\UpdateInformation;

FogTestHarness::boot('update-information');
$t = new FogChecks();
$urls = [];
$legacyOnly = static function (string $url) use (&$urls): ?string {
    $urls[] = $url;
    return strpos($url, '/lib/fog/system.class.php') !== false
        ? "<?php\n    define('FOG_VERSION', '1.8.1.30');"
        : null;
};
$t->check('legacy updater path works', UpdateInformation::branchVersion($legacyOnly, 'stable') === '1.8.1.30');
$t->check('modern path is tried first', substr($urls[0], -strlen('/src/Base/System.php')) === '/src/Base/System.php');
$t->check(
    'offline metadata stays unavailable',
    UpdateInformation::branchVersion(static function () { return null; }, 'stable') === ''
);
$t->check(
    'arbitrary upstream markup is rejected',
    UpdateInformation::branchVersion(static function () { return '<b>1.8.1</b>'; }, 'stable') === ''
);
foreach ([
    ['1.8.1.2', '1.8.1.30', -1],
    ['1.8.1', '1.8.1.0', 0],
    ['1.8.1.30', '1.8.1', 1],
    ['1.9.0-beta.30', '1.8.1', null],
    ['1.8.1-RC-10', '1.8.1', null],
    ['local-1.8.1', '1.8.1', null],
    ['1.8.1', '', null],
] as [$installed, $available, $expected]) {
    $t->check(
        "$installed compared with $available",
        UpdateInformation::compareRelease($installed, $available) === $expected
    );
}
$t->finish();
