<?php
/**
 * A write the server refuses is reported as a failure, not as success.
 *
 * PDODB::query() returns itself whether the statement ran or not, so
 * `(bool)$DB->query(...)` and `false === $DB->query(...)` are always true
 * and always false. Each case below once reported success for a refused
 * write. The stub DB answers the named statements with ->error set, the way
 * PDODB does when the server refuses one.
 *
 * Usage: php tests/db-write-failures-reported.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

use FOG\Items\BootPin;
use FOG\Items\Schema;
use FOG\Items\Site;
use FOG\Managers\UserPrefManager;

FogTestHarness::boot('db-write-failures-reported');
$db = FogTestHarness::fakeDb();

$t = new FogChecks();

/**
 * Answers $rows for statements containing a key of $answers, and refuses
 * (sets ->error) those containing one of $refuse.
 *
 * @param FogFakeDb $db      the stub
 * @param array     $refuse  substrings of the statements to refuse
 * @param array     $answers substring => rows
 *
 * @return void
 */
function refuse($db, array $refuse, array $answers = [])
{
    $db->log = [];
    $db->responder = function ($sql) use ($db, $refuse, $answers) {
        $db->error = false;
        foreach ($refuse as $needle) {
            if (false !== strpos($sql, $needle)) {
                $db->error = 'refused';
                return [];
            }
        }
        foreach ($answers as $needle => $rows) {
            if (false !== strpos($sql, $needle)) {
                return $rows;
            }
        }
        return null;
    };
}

// ------------------------------------------------------------- boot PINs

refuse($db, ['FROM `bootPinFailures`']);
$t->check(
    'a lockout check the server cannot read counts as locked, not unlimited guesses',
    true === BootPin::isLocked('ip:192.0.2.1', '2026-12-02 10:00:00')
);
refuse($db, [], ['FROM `bootPinFailures`' => []]);
$t->check(
    'a lockout check that reads no lock is not locked',
    false === BootPin::isLocked('ip:192.0.2.1', '2026-12-02 10:00:00')
);

refuse(
    $db,
    ['UPDATE `bootPins`'],
    ['FROM `bootPins`' => ['bpScope' => 'session', 'bpTargetID' => 3, 'bpRevoked' => 0]]
);
$t->check('a revoke the server refuses is not reported as revoked', false === BootPin::revoke(9));
$t->check(
    'and is not audited as revoked',
    false !== strpos((string)end($db->log), 'UPDATE `bootPins`')
);

// ------------------------------------------------------------- preferences

refuse($db, ['INTO `userPrefs`']);
$t->check(
    'a preference the server refuses is not reported as stored',
    false === (new UserPrefManager())->store(1, 'grid.hosts', 'x')
);
refuse($db, ['FROM `userPrefs`']);
$t->check(
    'a preference delete the server refuses is not reported as done',
    false === (new UserPrefManager())->clear(1, 'grid.hosts')
);
refuse($db, []);
$t->check('a preference write that runs is reported as stored', true === (new UserPrefManager())->store(1, 'grid.hosts', 'x'));

// ------------------------------------------------------------- the catch-all site

$site = (new Site())->set('id', 4);
refuse($db, ['UPDATE `sites`']);
$threw = false;
try {
    $site->makeCatchAll(false);
} catch (\Exception $e) {
    $threw = true;
}
$t->check('clearing the catch-all, refused, throws instead of reporting success', $threw);

refuse($db, ['SET `siteCatchAll` = 1']);
$threw = false;
try {
    $site->makeCatchAll(true);
} catch (\Exception $e) {
    $threw = true;
}
$t->check('setting the catch-all, refused, throws', $threw);
$t->check(
    'and rolls back the clear of the old catch-all',
    'ROLLBACK' === end($db->log)
);

// ------------------------------------------------------------- schema steps

refuse(
    $db,
    ['TINYINT(1)'],
    ['information_schema' => [['c' => 'atEnabled', 'ty' => "enum('0','1')", 'd' => "'1'", 'n' => 'NO']]]
);
$result = Schema::enumToTinyint(['apiTokens' => ['atEnabled']]);
$t->check(
    'a column conversion the server refuses fails the schema step (a string), not true',
    is_string($result) && false !== strpos($result, 'apiTokens.atEnabled')
);
refuse(
    $db,
    [],
    ['information_schema' => [['c' => 'atEnabled', 'ty' => "enum('0','1')", 'd' => "'1'", 'n' => 'NO']]]
);
$t->check('a conversion that runs is true', true === Schema::enumToTinyint(['apiTokens' => ['atEnabled']]));

$db->responder = null;
$db->error = false;
$t->finish();
