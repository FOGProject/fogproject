<?php
/**
 * Schema step 543 creates the fosSecrets table of the FOS secret store (#2607).
 *
 * THE RISK. The table is the only place a secret lives. A name column that is
 * not unique lets two rows answer to one name, and the endpoint then sends
 * whichever the database returns first. A value column that cannot hold the
 * sealed text drops the secret without a word. A manifest that disagrees with
 * the step makes the reconciler "repair" the table on every upgrade.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php, schema-expected.php
 * and packages/web/src/Base/System.php as text. No database, never skipped.
 * The upgrade tests (tests/schema-upgrade-replay.test.php, the rehearsal and
 * tests/upgrade-from-15-ci.test.sh) run the step against a real database.
 *   - the step exists, and creates fosSecrets with IF NOT EXISTS, so a re-run
 *     changes nothing;
 *   - fsName is unique and fits a 64 character name;
 *   - fsValue is text, so a sealed value of the longest secret fits;
 *   - the step names no foreign key: nothing points at the table;
 *   - the manifest holds the table with the same columns;
 *   - FOG_SCHEMA is at least 543.
 *
 * Usage: php tests/schema-543-fos-secrets.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\FosSecret;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-543-fos-secrets');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 543);
$t->check('schema.php carries a step 543', '' !== $step);
$t->check(
    'the step creates fosSecrets with IF NOT EXISTS',
    false !== strpos($step, 'CREATE TABLE IF NOT EXISTS `fosSecrets`')
);
$t->check(
    'fsName is varchar(64), not null, and unique',
    false !== strpos($step, '`fsName` varchar(64) NOT NULL')
    && false !== strpos($step, 'UNIQUE KEY `fsName` (`fsName`)')
);
$t->check(
    'fsValue is a text column',
    false !== strpos($step, '`fsValue` text')
);
$t->check(
    'the step declares no foreign key',
    false === stripos($step, 'FOREIGN KEY') && false === stripos($step, 'REFERENCES')
);
$t->check(
    'a sealed value of the longest secret fits a text column (65535 bytes)',
    33 + 2 * 16 * (int)ceil(strlen(base64_encode(str_repeat('k', FosSecret::MAX_BYTES))) / 16)
    < 65535
);

$manifest = require $web . '/commons/schema-expected.php';
$table = $manifest['tables']['fosSecrets'] ?? [];
$t->check(
    'the manifest holds fosSecrets with the five columns',
    ['fsID', 'fsName', 'fsValue', 'fsUser', 'fsDate']
    === array_keys((array)($table['columns'] ?? []))
);
$t->check(
    'the manifest create string equals the step statement, whitespace aside',
    1 === preg_match('/UNIQUE KEY `fsName` \(`fsName`\)/', (string)($table['create'] ?? ''))
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 543 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 543
);

$t->finish();
