<?php
/**
 * Schema step 549 adds FOG_AGENT_NAME_FROM_CLIENT.
 *
 * THE RISK. A new globalSettings row needs its schema step AND a FOG_SCHEMA
 * bump, or no install ever gets the row. A default other than 0 renames
 * every host from the name its agent reports, on upgrade, without an admin
 * asking. A plain INSERT or an UPDATE would reset an administrator's value
 * when the step runs again. An apostrophe in the description breaks the
 * single-quoted SQL literal. A setting that is not a checkbox in the settings
 * page lets a stray text value be saved.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * src/Base/System.php and src/Pages/FOGConfigurationPage.php as text. No
 * database, never skipped.
 *   - step 549 is INSERT IGNORE into globalSettings, with no plain INSERT
 *     INTO and no UPDATE;
 *   - the row is FOG_AGENT_NAME_FROM_CLIENT, value 0, category FOG Agent;
 *   - the description holds no apostrophe;
 *   - FOG_SCHEMA is at least 549;
 *   - the settings page lists the key as a checkbox.
 *
 * Usage: php tests/schema-549-agent-name-from-client.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-549-agent-name-from-client');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 549);
$t->check('schema.php carries a step 549', '' !== $step);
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
    'the row is FOG_AGENT_NAME_FROM_CLIENT, value 0, category FOG Agent',
    1 === preg_match(
        "/\('FOG_AGENT_NAME_FROM_CLIENT','(.*?)',\s*'0',\s*'FOG Agent'\)/s",
        $flat,
        $row
    )
);
$t->check(
    'the description holds no apostrophe',
    isset($row[1]) && false === strpos($row[1], "'")
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 549 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 549
);

$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders the key as a checkbox',
    false !== strpos($page, "'FOG_AGENT_NAME_FROM_CLIENT' => true")
);

$t->finish();
