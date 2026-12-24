<?php
/**
 * The pure rules of the /api/v1 data layer (ADR 0050 section 9).
 *
 * FOG\Router\V1Shape reads no database, so every rule runs here with a
 * hand-built zone context. WHAT IS PINNED:
 *
 *  - kind() and nullable() read the manifest definition string.
 *  - A timestamp is RFC 3339 with Z. A zero date, an empty value and a value
 *    that is not a date are null. A date column is YYYY-MM-DD.
 *  - tinyint(1) and enum('0','1') are true or false; '' is null; a value that
 *    is not 0 or 1 is left alone.
 *  - An int column with '' is null; a nullable column with '' is null; a NOT
 *    NULL string column keeps ''; a column the manifest does not know keeps
 *    everything.
 *  - The UTC storage boundary. EAST of UTC (Asia/Tokyo): a DATETIME before the
 *    boundary is read in Tokyo, one inside the window is null (never
 *    guessed), one after it is UTC. WEST of UTC (America/Chicago): no window.
 *    A DST change near the boundary (Europe/Berlin) widens the window to the
 *    larger offset of the day before. A TIMESTAMP is never pre-boundary.
 *  - Inbound: an RFC 3339 instant with a zone is stored in the storage zone;
 *    a naive value, a bare date and a non-string are refused. JSON booleans
 *    become 1 or 0. Filter operands follow the same rule, and a date column
 *    takes YYYY-MM-DD only.
 *  - Route shapes the entity nested in an expanded relation by that class's
 *    own table.
 *
 * Usage: php tests/api-v1-shape.test.php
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

use FOG\Router\V1Shape;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/read-scope.php';

FogTestHarness::boot('api-v1-shape');
FogTestHarness::fakeDb();
$t = new FogChecks();

$utc = new \DateTimeZone('UTC');
$utcCtx = V1Shape::context(false, null, null, $utc);
$chicagoStorage = V1Shape::context(false, null, null, new \DateTimeZone('America/Chicago'));
$boundary = new \DateTime('2026-12-01 00:00:00', $utc);
$tokyo = V1Shape::context(true, $boundary, new \DateTimeZone('Asia/Tokyo'), $utc);
$chicago = V1Shape::context(true, $boundary, new \DateTimeZone('America/Chicago'), $utc);

$dt = 'datetime DEFAULT NULL';
$ts = 'timestamp NOT NULL DEFAULT current_timestamp()';

// ---------------------------------------------------------------- kind()

$kinds = [
    'datetime DEFAULT NULL' => V1Shape::DATETIME,
    'datetime NOT NULL DEFAULT current_timestamp()' => V1Shape::DATETIME,
    'timestamp NULL DEFAULT NULL' => V1Shape::TIMESTAMP,
    'timestamp NOT NULL DEFAULT current_timestamp()' => V1Shape::TIMESTAMP,
    'date DEFAULT NULL' => V1Shape::DATE,
    'tinyint(1) NOT NULL DEFAULT 0' => V1Shape::BOOL,
    'tinyint(1) unsigned NOT NULL DEFAULT 1' => V1Shape::BOOL,
    "enum('0','1') NOT NULL DEFAULT '0'" => V1Shape::BOOL,
    'tinyint(4) NOT NULL' => V1Shape::INT,
    'int(11) NOT NULL' => V1Shape::INT,
    'mediumint(9) DEFAULT NULL' => V1Shape::INT,
    'bigint(20) unsigned NOT NULL DEFAULT 0' => V1Shape::INT,
    'varchar(40) NOT NULL' => V1Shape::OTHER,
    'longtext DEFAULT NULL' => V1Shape::OTHER,
    "enum('windows','linux') NOT NULL" => V1Shape::OTHER,
    '' => V1Shape::UNKNOWN,
];
foreach ($kinds as $definition => $kind) {
    $t->check("kind('$definition') is '$kind'", $kind === V1Shape::kind($definition));
}
$t->check('nullable: DEFAULT NULL is nullable', V1Shape::nullable('varchar(10) DEFAULT NULL'));
$t->check('nullable: NOT NULL is not', !V1Shape::nullable('varchar(10) NOT NULL DEFAULT 0'));
$t->check('nullable: an unknown column is not', !V1Shape::nullable(''));

// ----------------------------------------------------- timestamps, no boundary

$t->check(
    'datetime, no boundary, storage UTC: read as UTC',
    '2026-12-12T14:03:00Z' === V1Shape::value('2026-12-12 14:03:00', $dt, $utcCtx)
);
$t->check(
    'datetime, no boundary, storage America/Chicago: converted to UTC',
    '2026-12-12T14:03:00Z' === V1Shape::value('2026-12-12 08:03:00', $dt, $chicagoStorage)
);
$t->check(
    'datetime, no boundary, summer Chicago (-05:00) converted to UTC',
    '2026-07-01T17:00:00Z' === V1Shape::value('2026-07-01 12:00:00', $dt, $chicagoStorage)
);
foreach (['0000-00-00 00:00:00', '', '2026-02-30 10:00:00', 'No Data', '2026-12-12'] as $bad) {
    $t->check(
        'datetime ' . json_encode($bad) . ' is null',
        null === V1Shape::value($bad, $dt, $utcCtx)
    );
}
$t->check('a null stays null', null === V1Shape::value(null, $dt, $utcCtx));

// ------------------------------------------------------------ date columns

$d = 'date DEFAULT NULL';
$t->check('date keeps YYYY-MM-DD', '2026-12-12' === V1Shape::value('2026-12-12', $d, $utcCtx));
$t->check('date drops a time part', '2026-12-12' === V1Shape::value('2026-12-12 00:00:00', $d, $utcCtx));
$t->check('date zero is null', null === V1Shape::value('0000-00-00', $d, $utcCtx));
$t->check('date empty is null', null === V1Shape::value('', $d, $utcCtx));

// --------------------------------------------------------------- booleans

$b = 'tinyint(1) NOT NULL DEFAULT 0';
foreach ([['1', true], ['0', false], [1, true], [0, false], [true, true], [false, false]] as $pair) {
    $t->check('bool ' . json_encode($pair[0]) . ' is ' . json_encode($pair[1]), $pair[1] === V1Shape::value($pair[0], $b, $utcCtx));
}
$t->check('bool "" is null', null === V1Shape::value('', $b, $utcCtx));
$t->check('bool 2 is left alone', 2 === V1Shape::value(2, $b, $utcCtx));
$t->check('bool "x" is left alone', 'x' === V1Shape::value('x', $b, $utcCtx));
$t->check("enum('0','1') '1' is true", true === V1Shape::value('1', "enum('0','1') NOT NULL DEFAULT '0'", $utcCtx));
$t->check("a mediumint '1' is NOT a boolean", 1 === V1Shape::value('1', 'mediumint(9) NOT NULL', $utcCtx));

// --------------------------------------------------- empty values by type

$t->check('int "" is null', null === V1Shape::value('', 'int(11) NOT NULL', $utcCtx));
$t->check('int 7 stays', 7 === V1Shape::value(7, 'int(11) NOT NULL', $utcCtx));
// The driver decides whether an integer arrives as text (PHP 7.4 and a zerofill
// column), so v1 sends a number on every driver.
$t->check('int "7" becomes 7', 7 === V1Shape::value('7', 'int(11) NOT NULL', $utcCtx));
$t->check('a zerofill "0000000050" becomes 50', 50 === V1Shape::value('0000000050', 'int(10) unsigned zerofill NOT NULL DEFAULT 0000000000', $utcCtx));
$t->check('a zerofill "0000000000" becomes 0', 0 === V1Shape::value('0000000000', 'int(10) unsigned zerofill NOT NULL DEFAULT 0000000000', $utcCtx));
$t->check('an int beyond PHP_INT_MAX stays text', '99999999999999999999' === V1Shape::value('99999999999999999999', 'bigint(20) unsigned NOT NULL', $utcCtx));
$t->check('int 0 stays 0', 0 === V1Shape::value(0, 'int(11) DEFAULT NULL', $utcCtx));
$t->check('nullable varchar "" is null', null === V1Shape::value('', 'varchar(10) DEFAULT NULL', $utcCtx));
$t->check('NOT NULL varchar "" stays ""', '' === V1Shape::value('', "varchar(10) NOT NULL DEFAULT ''", $utcCtx));
$t->check('nullable varchar "x" stays', 'x' === V1Shape::value('x', 'varchar(10) DEFAULT NULL', $utcCtx));
$t->check('unknown column "" stays ""', '' === V1Shape::value('', '', $utcCtx));
$t->check('unknown column "0000-00-00 00:00:00" stays', '0000-00-00 00:00:00' === V1Shape::value('0000-00-00 00:00:00', '', $utcCtx));
$t->check('an array in a date column stays an array', ['a' => 1] === V1Shape::value(['a' => 1], $dt, $utcCtx));

// ------------------------------------------- the UTC storage boundary: EAST

// Boundary 2026-12-01 00:00:00 UTC, prior zone Asia/Tokyo (+09:00).
$t->check('Tokyo window is 9 hours', 32400 === V1Shape::window($boundary, new \DateTimeZone('Asia/Tokyo')));
$east = [
    'well before the boundary: read in Tokyo' => ['2026-11-30 12:00:00', '2026-11-30T03:00:00Z'],
    'one second before the boundary: read in Tokyo' => ['2026-11-30 23:59:59', '2026-11-30T14:59:59Z'],
    'at the boundary: inside the window, null' => ['2026-12-01 00:00:00', null],
    'inside the window: null' => ['2026-12-01 05:00:00', null],
    'last second of the window: null' => ['2026-12-01 08:59:59', null],
    'end of the window: UTC' => ['2026-12-01 09:00:00', '2026-12-01T09:00:00Z'],
    'long after: UTC' => ['2026-12-12 14:03:00', '2026-12-12T14:03:00Z'],
];
foreach ($east as $label => $pair) {
    $got = V1Shape::value($pair[0], $dt, $tokyo);
    $t->check("east (Tokyo) datetime, $label (got " . json_encode($got) . ')', $pair[1] === $got);
}
foreach (['2020-01-01 00:00:00', '2026-11-30 12:00:00', '2026-12-01 05:00:00', '2026-12-12 14:03:00'] as $stamp) {
    $t->check(
        "east (Tokyo) TIMESTAMP $stamp is read as UTC, never pre-boundary",
        gmdate('Y-m-d\TH:i:s\Z', strtotime($stamp . ' UTC')) === V1Shape::value($stamp, $ts, $tokyo)
    );
}

// ------------------------------------------- the UTC storage boundary: WEST

$t->check('Chicago window is 0', 0 === V1Shape::window($boundary, new \DateTimeZone('America/Chicago')));
$west = [
    'before the boundary: read in Chicago (-06:00)' => ['2026-11-30 12:00:00', '2026-11-30T18:00:00Z'],
    'at the boundary: UTC, no window' => ['2026-12-01 00:00:00', '2026-12-01T00:00:00Z'],
    'one second after: UTC' => ['2026-12-01 00:00:01', '2026-12-01T00:00:01Z'],
    'long after: UTC' => ['2026-12-12 14:03:00', '2026-12-12T14:03:00Z'],
];
foreach ($west as $label => $pair) {
    $got = V1Shape::value($pair[0], $dt, $chicago);
    $t->check("west (Chicago) datetime, $label (got " . json_encode($got) . ')', $pair[1] === $got);
}
$t->check(
    'west (Chicago) TIMESTAMP before the boundary is still UTC',
    '2026-11-30T12:00:00Z' === V1Shape::value('2026-11-30 12:00:00', $ts, $chicago)
);

// A prior zone that is UTC has no window and no offset.
$prior = V1Shape::context(true, $boundary, $utc, $utc);
$t->check('prior zone UTC: before the boundary is read as UTC', '2026-11-30T12:00:00Z' === V1Shape::value('2026-11-30 12:00:00', $dt, $prior));

// A DST change the day before the boundary: Berlin is +02:00 until
// 2026-10-25 01:00 UTC and +01:00 after. The boundary sits after the change,
// the day before it sat before the change, so the window is the larger +02:00.
$berlinBoundary = new \DateTime('2026-10-25 01:30:00', $utc);
$berlin = new \DateTimeZone('Europe/Berlin');
$t->check('Berlin: the window takes the larger offset of the day before', 7200 === V1Shape::window($berlinBoundary, $berlin));
$bctx = V1Shape::context(true, $berlinBoundary, $berlin, $utc);
$t->check('Berlin: 01:30 + 1h59m59s is still inside the window', null === V1Shape::value('2026-10-25 03:29:59', $dt, $bctx));
$t->check('Berlin: 01:30 + 2h is UTC', '2026-10-25T03:30:00Z' === V1Shape::value('2026-10-25 03:30:00', $dt, $bctx));

// -------------------------------------------------------------- entity()

$def = function ($column) {
    return ['c_made' => 'timestamp NOT NULL', 'c_flag' => 'tinyint(1) NOT NULL', 'c_note' => 'varchar(9) DEFAULT NULL'][$column] ?? '';
};
$out = V1Shape::entity(
    ['made' => '2026-12-12 14:03:00', 'flag' => '1', 'note' => '', 'extra' => '', 'gone' => 'x', 'nocol' => ''],
    ['made' => 'c_made', 'flag' => 'c_flag', 'note' => 'c_note', 'absent' => 'c_made', 'nocol' => 'c_unknown'],
    $def,
    $utcCtx
);
$t->check('entity: mapped keys are shaped', '2026-12-12T14:03:00Z' === $out['made'] && true === $out['flag'] && null === $out['note']);
$t->check('entity: a key with no column is untouched', '' === $out['extra'] && 'x' === $out['gone']);
$t->check('entity: a column the callback does not know is untouched', '' === $out['nocol']);
$t->check('entity: a mapped key the entity lacks is not added', !array_key_exists('absent', $out));

// -------------------------------------------------------------- envelope()

$env = V1Shape::envelope([['id' => 1], ['id' => 2]], 10, 2, '/n', null);
$t->check('envelope: data, page, links in that order', ['data', 'page', 'links'] === array_keys($env));
$t->check('envelope: page', ['start' => 10, 'length' => 2, 'returned' => 2] === $env['page']);
$t->check('envelope: links', ['next' => '/n', 'prev' => null] === $env['links']);
$cursor = V1Shape::envelope([], null, 50, null, null);
$t->check('envelope: cursor mode has a null start', null === $cursor['page']['start'] && 0 === $cursor['page']['returned']);

// ------------------------------------------------------------- inbound

$chicagoZone = new \DateTimeZone('America/Chicago');
$accepted = [
    ['2026-12-12T14:03:00Z', '2026-12-12 14:03:00'],
    ['2026-12-12T14:03:00z', '2026-12-12 14:03:00'],
    ['2026-12-12T08:03:00-06:00', '2026-12-12 14:03:00'],
    ['2026-12-12T16:03:00+02:00', '2026-12-12 14:03:00'],
    ['2026-12-12T14:03:00.250Z', '2026-12-12 14:03:00'],
];
foreach ($accepted as $pair) {
    $t->check("instantIn {$pair[0]} to UTC", $pair[1] === V1Shape::instantIn($pair[0], $utc));
}
$t->check('instantIn to America/Chicago', '2026-12-12 08:03:00' === V1Shape::instantIn('2026-12-12T14:03:00Z', $chicagoZone));
foreach (['2026-12-12 14:03:00', '2026-12-12T14:03:00', '2026-12-12', '2026-12-12T14:03Z', '2026-02-30T10:00:00Z', 'tomorrow', '', 1796860800, true, []] as $bad) {
    $t->check('instantIn refuses ' . json_encode($bad), null === V1Shape::instantIn($bad, $utc));
}
list($ok, $stored) = V1Shape::valueIn('2026-12-12T08:03:00-06:00', $dt, $utcCtx);
$t->check('valueIn: datetime with a zone is stored in the storage zone', $ok && '2026-12-12 14:03:00' === $stored);
list($ok, $stored) = V1Shape::valueIn('2026-12-12T14:03:00Z', $dt, $chicagoStorage);
$t->check('valueIn: stored in the storage zone when it is not UTC', $ok && '2026-12-12 08:03:00' === $stored);
list($ok) = V1Shape::valueIn('2026-12-12 14:03:00', $dt, $utcCtx);
$t->check('valueIn: a naive datetime is refused', !$ok);
list($ok) = V1Shape::valueIn('2026-12-12 14:03:00', $ts, $utcCtx);
$t->check('valueIn: a naive timestamp is refused', !$ok);
list($ok, $stored) = V1Shape::valueIn(null, $dt, $utcCtx);
$t->check('valueIn: null clears a date', $ok && null === $stored);
list($ok, $stored) = V1Shape::valueIn('2026-12-12 14:03:00', 'varchar(20) NOT NULL', $utcCtx);
$t->check('valueIn: a string column is not judged', $ok && '2026-12-12 14:03:00' === $stored);
list($ok, $stored) = V1Shape::valueIn(true, $b, $utcCtx);
$t->check('valueIn: true into a boolean column is 1', $ok && 1 === $stored);
list($ok, $stored) = V1Shape::valueIn(false, $b, $utcCtx);
$t->check('valueIn: false into a boolean column is 0', $ok && 0 === $stored);
list($ok, $stored) = V1Shape::valueIn(true, 'mediumint(9) NOT NULL', $utcCtx);
$t->check('valueIn: true into an int column passes untouched', $ok && true === $stored);
list($ok, $stored) = V1Shape::valueIn('1', $b, $utcCtx);
$t->check('valueIn: "1" into a boolean column passes untouched', $ok && '1' === $stored);

// ------------------------------------------------------ filter operands

list($ok, $stored) = V1Shape::operandIn('2026-12-12T08:03:00-06:00', $dt, $utcCtx);
$t->check('operand: datetime with a zone is converted', $ok && '2026-12-12 14:03:00' === $stored);
list($ok, $stored) = V1Shape::operandIn('2026-12-12T09:00:00 09:00', $dt, $utcCtx);
$t->check('operand: a + the query string turned into a space is read as +', $ok && '2026-12-12 00:00:00' === $stored);
list($ok) = V1Shape::valueIn('2026-12-12T09:00:00 09:00', $dt, $utcCtx);
$t->check('valueIn: a request body has no such tolerance', !$ok);
list($ok) = V1Shape::operandIn('2026-12-12 14:03:00', $dt, $utcCtx);
$t->check('operand: a naive datetime is refused', !$ok);
list($ok) = V1Shape::operandIn('2026-12-12', $dt, $utcCtx);
$t->check('operand: a bare date on a datetime column is refused', !$ok);
list($ok) = V1Shape::operandIn('2026-12-12T14:03:00Z', $ts, $utcCtx);
$t->check('operand: a timestamp column takes RFC 3339', $ok);
list($ok, $stored) = V1Shape::operandIn('2026-12-12', $d, $utcCtx);
$t->check('operand: a date column takes YYYY-MM-DD', $ok && '2026-12-12' === $stored);
foreach (['2026-12-12 10:00:00', '2026-12-12T10:00:00Z', '2026-13-01', 'x'] as $bad) {
    list($ok) = V1Shape::operandIn($bad, $d, $utcCtx);
    $t->check('operand: a date column refuses ' . json_encode($bad), !$ok);
}
list($ok, $stored) = V1Shape::operandIn('abc', 'varchar(9) NOT NULL', $utcCtx);
$t->check('operand: another column is not judged', $ok && 'abc' === $stored);

// ------------------------------------- nested entities, by their own table

// A host with an expanded image: the image's own columns are shaped by the
// images table, the host's by hosts. `deployed` is on both and a datetime on
// both; `isEnabled` exists only on the image and `pending` only on the host.
fogScopeSet('nestedClasses', ['host' => ['image' => 'image', 'groups' => 'group']]);
$host = [
    'id' => 1,
    'pending' => '1',
    'createdTime' => '2026-12-12 14:03:00',
    'image' => ['id' => 5, 'isEnabled' => '0', 'deployed' => '', 'createdTime' => '2026-11-01 09:15:30', 'pending' => '1'],
    'groups' => [
        ['id' => 8, 'autoSpeedSplit' => '1', 'createdTime' => '2026-09-09 01:02:03', 'isEnabled' => '1'],
    ],
];
$shaped = FogTestHarness::callStatic('RoutePrefixShim', '_v1Entity', [fogRequestScope(), 'host', $host, $utcCtx]);
$t->check('nested: the host is shaped by hosts', true === $shaped['pending'] && '2026-12-12T14:03:00Z' === $shaped['createdTime']);
$t->check('nested: the image is shaped by images', false === $shaped['image']['isEnabled'] && null === $shaped['image']['deployed'] && '2026-11-01T09:15:30Z' === $shaped['image']['createdTime']);
$t->check('nested: a key the image has no column for is untouched', '1' === $shaped['image']['pending']);
$t->check('nested: a to-many relation is shaped row by row, by groups', true === $shaped['groups'][0]['autoSpeedSplit'] && '2026-09-09T01:02:03Z' === $shaped['groups'][0]['createdTime'] && '1' === $shaped['groups'][0]['isEnabled']);
fogScopeSet('nestedClasses', []);

// ------------------------------------------------- a broken epoch fails closed

// Active, but the boundary is missing or the prior zone is not known: a
// DATETIME cannot be placed, so it is null; a TIMESTAMP keeps its UTC rule.
foreach (
    [
        'no boundary' => [null, new \DateTimeZone('Asia/Tokyo')],
        'no known prior zone' => [$boundary, null],
        'neither' => [null, null],
    ] as $label => $pair
) {
    $broken = V1Shape::context(true, $pair[0], $pair[1], $utc);
    $t->check("broken epoch ($label): a DATETIME is null", null === V1Shape::value('2026-12-12 14:03:00', $dt, $broken));
    $t->check("broken epoch ($label): an old DATETIME is null too", null === V1Shape::value('2020-01-01 00:00:00', $dt, $broken));
    $t->check("broken epoch ($label): a TIMESTAMP is UTC", '2026-12-12T14:03:00Z' === V1Shape::value('2026-12-12 14:03:00', $ts, $broken));
}
$t->check('a healthy active epoch still reads a DATETIME after the window', '2026-12-12T14:03:00Z' === V1Shape::value('2026-12-12 14:03:00', $dt, $tokyo));
$t->check('sameInstant: the same instant as a Tokyo pre-boundary value', V1Shape::sameInstant('2026-11-30 03:00:00', '2026-11-30 12:00:00', $dt, $tokyo));
$t->check('sameInstant: another instant is not the same', !V1Shape::sameInstant('2026-11-30 04:00:00', '2026-11-30 12:00:00', $dt, $tokyo));
$t->check('sameInstant: a value in the window (shaped null) is never the same', !V1Shape::sameInstant('2026-12-01 05:00:00', '2026-12-01 05:00:00', $dt, $tokyo));

$t->finish();
