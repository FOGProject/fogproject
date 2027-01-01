<?php
/**
 * A stored text is cut in characters, not in bytes (#4417).
 *
 * A cut by bytes can end inside a character of two or more bytes, and the
 * server then refuses the whole row. Each cut below is made so that the old
 * byte cut ends inside an e-acute.
 *
 * Needs no database.
 *
 * Usage: php tests/stored-texts-cut-in-characters.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Agent\DirectoryJoin;
use FOG\Agent\DirectoryPlacementIntent;
use FOG\Agent\InventoryFacts;
use FOG\Agent\NetworkFacts;
use FOG\Agent\PrinterFacts;
use FOG\Agent\PrinterSet;
use FOG\Agent\SoftwareFacts;
use FOG\Agent\UserSessions;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('stored-texts-cut');

$t = new FogChecks();
$call = static function ($class, $method, ...$args) {
    $ref = new \ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invoke(null, ...$args);
};
// Each e-acute has two bytes. The 'x' makes an even width end inside one.
$long = static function ($width) {
    return ($width % 2 ? '' : 'x') . str_repeat("\u{00e9}", $width + 10);
};
$whole = static function ($label, $value, $width) use ($t) {
    $t->check("$label is valid UTF-8", mb_check_encoding((string)$value, 'UTF-8'));
    $t->check("$label has $width characters", $width === mb_strlen((string)$value, 'UTF-8'));
};

$whole('a user session domain', $call(UserSessions::class, '_trim', $long(255), 'domain'), 255);
$whole('a join error', $call(DirectoryJoin::class, 'errorFor', 'failed', $long(DirectoryJoin::MAX_ERROR)), DirectoryJoin::MAX_ERROR);
$whole('a printer error', $call(PrinterSet::class, 'errorFor', 'failed', $long(PrinterSet::MAX_ERROR)), PrinterSet::MAX_ERROR);

$whole(
    'an inventory value',
    $call(InventoryFacts::class, '_value', ['sysman' => $long(InventoryFacts::MAX_VALUE)], 'sysman'),
    InventoryFacts::MAX_VALUE
);

$printers = $call(PrinterFacts::class, '_clean', [['name' => $long(255), 'uri' => $long(1024)]], '');
$printer = (array)reset($printers);
$whole('a printer name', $printer['name'] ?? '', 255);
$whole('a printer URI', $printer['uri'] ?? '', 1024);

$programs = $call(SoftwareFacts::class, '_clean', [['name' => $long(255), 'version' => $long(128)]]);
$program = (array)reset($programs);
$whole('a program name', $program['name'] ?? '', 255);
$whole('a program version', $program['version'] ?? '', 128);

$links = $call(NetworkFacts::class, 'clean', [['name' => $long(255), 'ipv4' => '10.1.2.3', 'prefix' => 24]]);
$link = (array)reset($links);
$whole('an interface name', $link['name'] ?? '', 255);

// The record shortens a long directory answer in steps until it fits.
$record = json_decode(
    $call(DirectoryPlacementIntent::class, '_resultRecord', false, 'x' . str_repeat("\u{00e9}", 600), 'not_attempted'),
    true
);
$preview = (string)($record['ldap_result'] ?? '');
$t->check('the directory answer is shortened', '' !== $preview && !empty($record['truncated']));
$t->check('the directory answer ends between two characters', false === strpos($preview, "\u{FFFD}"));

$t->finish();
