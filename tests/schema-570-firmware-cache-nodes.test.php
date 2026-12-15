<?php
/**
 * Schema step 570 adds FOG_FIRMWARECACHE_NODES (#2874, slice 5c).
 *
 * THE RISK. A new globalSettings row needs its schema step AND a FOG_SCHEMA
 * bump, or no install ever gets the row. The row must default to 0: the
 * switch lets FOS take firmware CAB files from a storage node, and
 * FirmwareCache reads only an exact '1' as on. A plain INSERT or an UPDATE
 * would reset an administrator's value when the step runs again. A flag that
 * is not a checkbox in the settings page lets a stray text value be saved.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * src/Base/System.php, src/Pages/FOGConfigurationPage.php and
 * src/Net/FirmwareCache.php as text. No database, never skipped.
 *   - step 570 is INSERT IGNORE into globalSettings, with no plain INSERT
 *     and no UPDATE;
 *   - FOG_FIRMWARECACHE_NODES is value 0 in the Firmware category, and its
 *     description holds no apostrophe;
 *   - FOG_SCHEMA is at least 570;
 *   - the settings page lists the key as a checkbox;
 *   - FirmwareCache reads that same key name, and only an exact 1 is on.
 *
 * Usage: php tests/schema-570-firmware-cache-nodes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-570-firmware-cache-nodes');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 570);
$t->check('schema.php carries a step 570', '' !== $step);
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
$t->check(
    'FOG_FIRMWARECACHE_NODES is value 0 in Firmware',
    1 === preg_match(
        "/\('FOG_FIRMWARECACHE_NODES','(.*?)',\s*'0',\s*'Firmware'\)/s",
        $step,
        $one
    )
);
$t->check(
    'the description holds no apostrophe',
    isset($one[1]) && false === strpos($one[1], "'")
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 570 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 570
);

$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders FOG_FIRMWARECACHE_NODES as a checkbox',
    false !== strpos($page, "'FOG_FIRMWARECACHE_NODES' => true")
);

$cache = (string)file_get_contents($web . '/src/Net/FirmwareCache.php');
$t->check(
    'FirmwareCache reads the same key',
    false !== strpos($cache, "const NODE_SETTING = 'FOG_FIRMWARECACHE_NODES';")
);
$t->check(
    'FirmwareCache reads only an exact 1 as on',
    false !== strpos($cache, "'1' !== trim((string)\$io['switch']())")
);

$t->finish();
