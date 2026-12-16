<?php
/**
 * SiteBootFiles::winpeName(), winpeFileName() and urlPath(): the one slash
 * name (#2914, ADR 0058 D11).
 *
 * THE RISK. A boot file name becomes a URL path on a node, and later a file
 * path on it. validName() refuses every slash. winpeName() is the single
 * exception, so it must accept exactly winpe/<id>/<file> and nothing that
 * can climb, double a slash, hide a character, or overflow the id column.
 * urlPath() must not give a path to any name that neither rule accepts, and
 * must keep the slashes of an accepted name (a %2F is refused by Apache).
 *
 * Usage: php tests/site-boot-files-winpe-name.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Net\SiteBootFiles;

FogTestHarness::boot('site-boot-files-winpe-name');
$t = new FogChecks();

// --- winpeName(): accepted ------------------------------------------------
$accepted = [
    'winpe/1/bcd' => [1, 'bcd'],
    'winpe/5/boot.sdi' => [5, 'sdi'],
    'winpe/12/boot.wim' => [12, 'wim'],
    'winpe/2147483647/boot.wim' => [2147483647, 'wim'],
    'winpe/1000000000/bcd' => [1000000000, 'bcd'],
];
foreach ($accepted as $name => $want) {
    $t->check("winpeName accepts $name", $want === SiteBootFiles::winpeName($name));
}

// --- winpeName(): refused -------------------------------------------------
$refused = [
    'id 0' => 'winpe/0/bcd',
    'leading zero' => 'winpe/01/bcd',
    'dot dot id' => 'winpe/../bcd',
    'dot dot after' => 'winpe/1/../bcd',
    'dot dot file' => 'winpe/1/..',
    'encoded slash' => 'winpe%2F1%2Fbcd',
    'encoded slash in id' => 'winpe/1%2Fx/bcd',
    'trailing newline' => "winpe/1/bcd\n",
    'leading slash' => '/winpe/1/bcd',
    'double slash' => 'winpe//1/bcd',
    'double slash 2' => 'winpe/1//bcd',
    'upper case dir' => 'WINPE/1/bcd',
    'upper case file' => 'winpe/1/BCD',
    'upper case wim' => 'winpe/1/boot.WIM',
    'id too big' => 'winpe/2147483648/bcd',
    'id 11 digits' => 'winpe/10000000000/bcd',
    'negative id' => 'winpe/-1/bcd',
    'id with plus' => 'winpe/+1/bcd',
    'id hex' => 'winpe/0x1/bcd',
    'id letter' => 'winpe/a/bcd',
    'other file' => 'winpe/1/boot.sdi.bak',
    'file with dir' => 'winpe/1/x/bcd',
    'no file' => 'winpe/1/',
    'no id' => 'winpe//bcd',
    'wrong dir' => 'winpex/1/bcd',
    'sdi key as file' => 'winpe/1/sdi',
    'empty' => '',
    'plain name' => 'bzImage',
];
foreach ($refused as $why => $name) {
    $t->check("winpeName refuses $why", null === SiteBootFiles::winpeName($name));
}
foreach ([null, 5, 1.5, true, ['winpe/1/bcd']] as $i => $value) {
    $t->check("winpeName refuses a non-string ($i)", null === SiteBootFiles::winpeName($value));
}

// --- validName() is unchanged: no slash name ------------------------------
foreach (array_keys($accepted) as $name) {
    $t->check("validName refuses the slash name $name", false === SiteBootFiles::validName($name));
}
$t->check('validName still accepts bzImage', true === SiteBootFiles::validName('bzImage'));
$t->check('validName still accepts init.xz', true === SiteBootFiles::validName('init.xz'));
$t->check('validName still refuses ..', false === SiteBootFiles::validName('..'));

// --- winpeFileName(): the one builder --------------------------------------
$t->check('winpeFileName bcd', 'winpe/7/bcd' === SiteBootFiles::winpeFileName(7, 'bcd'));
$t->check('winpeFileName sdi', 'winpe/7/boot.sdi' === SiteBootFiles::winpeFileName(7, 'sdi'));
$t->check('winpeFileName wim', 'winpe/7/boot.wim' === SiteBootFiles::winpeFileName(7, 'wim'));
$t->check(
    'winpeFileName output round-trips through winpeName',
    [2147483647, 'sdi'] === SiteBootFiles::winpeName(SiteBootFiles::winpeFileName(2147483647, 'sdi'))
);
foreach ([[0, 'bcd'], [-1, 'bcd'], [2147483648, 'bcd'], [1, 'boot.wim'], [1, 'BCD'], [1, ''], [1, '../x']] as $i => $args) {
    $threw = false;
    try {
        $built = SiteBootFiles::winpeFileName($args[0], $args[1]);
    } catch (\InvalidArgumentException $e) {
        $threw = true;
    }
    $t->check("winpeFileName throws on a bad id or key ($i)", $threw);
}

// --- urlPath() -------------------------------------------------------------
$t->check('urlPath keeps the slashes of a WinPE name', 'winpe/5/boot.sdi' === SiteBootFiles::urlPath('winpe/5/boot.sdi'));
$t->check('urlPath of a plain name', 'bzImage' === SiteBootFiles::urlPath('bzImage'));
$t->check('urlPath encodes a plus in a plain name', 'init%2B1.xz' === SiteBootFiles::urlPath('init+1.xz'));
foreach (['winpe/0/bcd', 'a/b', '../bzImage', "bzImage\n", '', 'winpe/1/x', '/winpe/1/bcd', 'winpe%2F1%2Fbcd'] as $name) {
    $t->check('urlPath gives no path to ' . json_encode($name), null === SiteBootFiles::urlPath($name));
}
$t->check('urlPath gives no path to a non-string', null === SiteBootFiles::urlPath(5));

$t->finish();
