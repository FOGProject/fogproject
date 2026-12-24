<?php
/**
 * FOS shows the real name of an image, a snapin and a group.
 *
 * FOS expands a listing with `echo -e` (fog.man.reg, setIDs and askIDs). A
 * name with a backslash was sent as it is. So "HQ\north" split into two lines,
 * and "Bldg\cluster" ended the text: every later item was missing from the
 * list at registration.
 *
 * The text goes through the same `echo -e` here, in a real bash.
 *
 * Usage: php tests/fos-listing-names.test.php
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

use FOG\TaskHandling\TaskingElement;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('fos-listing-names');
$t = new FogChecks();

$names = [
    '7' => 'Bldg\cluster',
    '8' => 'HQ\north',
    '9' => 'Two\\\\slashes',
    '10' => '100% plain (x64)',
];
$text = '';
foreach ($names as $id => $name) {
    $text .= TaskingElement::listingLine($id, $name);
}
$expanded = (string)shell_exec(
    'bash -c ' . escapeshellarg('echo -e "$1"') . ' _ ' . escapeshellarg($text)
);
$read = [];
foreach (explode("\n", $expanded) as $line) {
    if (preg_match('/ID# ([0-9]+)[[:space:]]+-[[:space:]]+(.*)$/', $line, $m)) {
        $read[$m[1]] = $m[2];
    }
}
$t->check('FOS reads each name as it is: ' . var_export($read, true), $names === $read);
$t->check(
    'a plain name is sent as before',
    '\tID# 3\t-\tWindows 11\n' === TaskingElement::listingLine(3, 'Windows 11')
);

// Each listing FOS reads must use the one line builder.
$web = dirname(__DIR__) . '/packages/web/';
$own = [];
foreach (glob($web . 'service/*listing.php') as $file) {
    if (false !== strpos((string)file_get_contents($file), 'ID# %')) {
        $own[] = basename($file);
    }
}
$t->check('no service builds its own line: ' . implode(', ', $own), [] === $own);

$t->finish();
