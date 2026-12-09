<?php
/**
 * Schema step 545 adds FOG_FOS_SECRETS_REQUIRE_BOOT_IP (#2607).
 *
 * THE RISK. A new globalSettings row needs its schema step AND a FOG_SCHEMA
 * bump, or no install ever gets the row. A default other than 1 turns the boot
 * IP match off for every upgrade, which weakens the secrets release without
 * an admin asking. A category other than Security hides the setting from the
 * place an admin looks. A setting that is not a checkbox in the settings page
 * lets a stray text value be saved.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * src/Base/System.php and src/Pages/FOGConfigurationPage.php as text. No
 * database, never skipped.
 *   - step 545 inserts FOG_FOS_SECRETS_REQUIRE_BOOT_IP with the value 1 in
 *     the Security category, with INSERT IGNORE, and with a description that
 *     says when to turn it off;
 *   - FOG_SCHEMA is at least 545;
 *   - the settings page lists the key as a checkbox.
 *
 * Usage: php tests/schema-545-boot-ip-setting.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-545-boot-ip-setting');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 545);
$t->check('schema.php carries a step 545', '' !== $step);
$t->check(
    'the step is INSERT IGNORE into globalSettings',
    false !== strpos($step, 'INSERT IGNORE INTO `globalSettings`')
);
$t->check(
    'the row is FOG_FOS_SECRETS_REQUIRE_BOOT_IP, value 1, category Security',
    1 === preg_match(
        "/\('FOG_FOS_SECRETS_REQUIRE_BOOT_IP','.*?',\s*'1',\s*'Security'\)/s",
        str_replace(['" . "', "\"\n    . \""], '', $step)
    )
);
$flat = (string)preg_replace('/"\s*\.\s*"/', '', $step);
$t->check(
    'the description says to turn it off only when FOS has another IP, and that it is logged',
    false !== strpos($flat, 'Turn this off only when your network gives FOS a different IP address than the PXE boot')
    && false !== strpos($flat, 'once per boot, and every request is logged')
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 545 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 545
);

$page = (string)file_get_contents($web . '/src/Pages/FOGConfigurationPage.php');
$t->check(
    'the settings page renders the key as a checkbox',
    false !== strpos($page, "'FOG_FOS_SECRETS_REQUIRE_BOOT_IP' => true")
);

$t->finish();
