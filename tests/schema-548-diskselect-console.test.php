<?php
/**
 * Schema step 548 adds FOG_DISKSELECT_CONSOLE (#2640).
 *
 * THE RISK. A new globalSettings row needs its schema step AND a FOG_SCHEMA
 * bump, or no install ever gets the row. A default other than 0 changes every
 * boot-menu Deploy Image on upgrade without an admin asking. A plain INSERT
 * or an UPDATE would reset an administrator's value when the step runs again.
 * A setting that is not a checkbox in the settings page lets a stray text
 * value be saved.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * src/Base/System.php and src/Pages/FOGConfigurationPage.php as text. No
 * database, never skipped.
 *   - step 548 is INSERT IGNORE into globalSettings, which is the idempotence
 *     guarantee: a second run adds nothing and keeps an administrator's value.
 *     The step has no plain INSERT INTO and no UPDATE;
 *   - the row is FOG_DISKSELECT_CONSOLE, value 0, category FOG Boot Settings;
 *   - the description says what it does and that an older FOS ignores it;
 *   - FOG_SCHEMA is at least 548;
 *   - the settings page lists the key as a checkbox.
 *
 * Usage: php tests/schema-548-diskselect-console.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-548-diskselect-console');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 548);
$t->check('schema.php carries a step 548', '' !== $step);
$t->check(
    'the step is INSERT IGNORE into globalSettings',
    false !== strpos($step, 'INSERT IGNORE INTO `globalSettings`')
);
$t->check(
    'the step has no plain INSERT INTO',
    0 === preg_match('/INSERT\s+INTO/i', $step)
);
$t->check(
    'the step has no UPDATE',
    0 === preg_match('/\bUPDATE\b/i', $step)
);
$flat = (string)preg_replace('/"\s*\.\s*"/', '', $step);
$t->check(
    'the row is FOG_DISKSELECT_CONSOLE, value 0, category FOG Boot Settings',
    1 === preg_match(
        "/\('FOG_DISKSELECT_CONSOLE','.*?',\s*'0',\s*'FOG Boot Settings'\)/s",
        $flat
    )
);
$t->check(
    'the description says it asks when the client has more than one eligible disk',
    false !== strpos($flat, 'asks for the target disk when the client has more than one eligible disk')
);
$t->check(
    'the description says an older FOS ignores it',
    false !== strpos($flat, 'an older FOS ignores it')
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 548 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 548
);

$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders the key as a checkbox',
    false !== strpos($page, "'FOG_DISKSELECT_CONSOLE' => true")
);

$t->finish();
