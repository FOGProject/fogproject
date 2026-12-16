<?php
/**
 * The named schema step gh2651-model-firmware-policy adds the firmware policy
 * column to hardwareModels (#2651 unit 2, ADR 0057).
 *
 * THE RISK. A column that is an enum stores an index, which an ALTER can
 * invert, so a model set to `none` could read as `off`. A column that is NULL
 * by default, or that defaults to a policy, gives every model a policy no one
 * chose. A step that adds the column with no guard fails on a server where the
 * reconcile at step 290 already added it from the manifest. A manifest that
 * differs from the step is re-made by the reconciler. FOG_SCHEMA must stay 570.
 *
 * WHAT THIS PINS, by reading schema-named.php, schema.php, and
 * schema-expected.php as text. No database, never skipped (the SQL runs in
 * the hardware-model-api-db test):
 *  - the step exists with its ID on a line of its own, requires
 *    gh2651-hardware-models, and comes after it;
 *  - the column is varchar(20) NOT NULL DEFAULT '', in the manifest columns
 *    and in the manifest create, and equals the ALTER in the step;
 *  - the closure reads the column first (DatabaseManager::getColumns) and
 *    adds it only when missing;
 *  - schema.php has no step 571.
 *
 * Usage: php tests/schema-named-gh2651-model-firmware-policy.test.php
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

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('schema-named-gh2651-model-firmware-policy');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$named = (string)file_get_contents($web . '/commons/schema-named.php');
$first = strpos($named, "'id' => 'gh2651-hardware-models',");
$start = strpos($named, "'id' => 'gh2651-model-firmware-policy',");
$step = false === $start ? '' : (string)preg_replace('/"\s*\.\s*"/', '', substr($named, $start));
$t->check('schema-named.php carries the step gh2651-model-firmware-policy', '' !== $step);
$t->check(
    'the ID is on a line of its own, as the installer reads it',
    1 === preg_match("/^\s*'id' => 'gh2651-model-firmware-policy',\s*$/m", $named)
);
$t->check(
    'the step comes after gh2651-hardware-models',
    false !== $first && false !== $start && $first < $start
);
$t->check(
    "the step requires gh2651-hardware-models",
    false !== strpos($step, "'requires' => ['gh2651-hardware-models']")
);
$t->check(
    'the closure reads the column first and returns no statement when it exists',
    false !== strpos($step, "DatabaseManager::getColumns('hardwareModels', 'hwmFirmwarePolicy')")
        && false !== strpos($step, 'return [];')
);
$t->check(
    'the ALTER adds a varchar(20) NOT NULL DEFAULT \'\' column, not an enum',
    false !== strpos($step, "ADD COLUMN `hwmFirmwarePolicy` varchar(20) NOT NULL DEFAULT ''")
        && false === stripos($step, 'enum(')
);
$t->check(
    'schema.php does not carry the step',
    false === strpos((string)file_get_contents($web . '/commons/schema.php'), 'hwmFirmwarePolicy')
);

$manifest = require $web . '/commons/schema-expected.php';
$models = $manifest['tables']['hardwareModels'] ?? ['create' => '', 'columns' => []];
$t->check(
    'the manifest column is varchar(20) NOT NULL DEFAULT \'\'',
    "varchar(20) NOT NULL DEFAULT ''" === ($models['columns']['hwmFirmwarePolicy'] ?? '')
);
$t->check(
    'the manifest create carries the column',
    false !== strpos($models['create'], "`hwmFirmwarePolicy` varchar(20) NOT NULL DEFAULT ''")
);

// FOG_SCHEMA itself is pinned by tests/schema-positional-frozen.test.php.

$t->finish();
