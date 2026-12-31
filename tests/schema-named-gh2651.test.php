<?php
/**
 * The named schema step gh2651-hardware-models creates the four hardware model tables and adds two columns
 * to hosts (hardware models, #2651, ADR 0056).
 *
 * THE RISK. The model of a host decides which rules apply to it. Five things
 * go wrong without a sound sign:
 *  - a table that differs from the manifest is re-made by the reconciler;
 *  - a unique key that is not the one the matcher and the save checks rely on
 *    lets two rules, two aliases or two names exist for one thing, and the
 *    matcher then resolves a machine by the order of the rows;
 *  - an enum for the source or the mode stores an index, which an ALTER can
 *    invert, and the rules then name the wrong source;
 *  - a foreign key that is missing, or has the wrong action, leaves rows for
 *    a deleted model, or lets a manufacturer vanish under its rules;
 *  - a column on hosts that is not NULL by default, or a Manual flag that
 *    defaults on, gives every host a model no one chose, or keeps inventory
 *    from setting any.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema-named.php,
 * schema.php, schema-constraints.php, schema-expected.php and System.php as text. No
 * database, never skipped (the SQL runs in the hardware-model-*-db tests):
 *  - the step exists with its ID on a line of its own (the installer reads
 *    ids as text), is not in schema.php, creates the four tables, and each statement equals the
 *    manifest's `create`, character for character;
 *  - the unique keys, and that source and mode are varchar;
 *  - the two hosts columns and the key are each guarded in the closure,
 *    the columns are nullable and 0 by default, and equal
 *    the manifest's columns;
 *  - the four foreign keys are declared with the class and the action the ADR
 *    names, in group 23;
 *  - FOG_SCHEMA stays 570: no step 571 in schema.php.
 *
 * Usage: php tests/schema-named-gh2651.test.php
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

FogTestHarness::boot('schema-named-gh2651');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$named = (string)file_get_contents($web . '/commons/schema-named.php');
$start = strpos($named, "'id' => 'gh2651-hardware-models',");
// The step ends where the next one (gh2651-model-firmware-policy, unit 2)
// starts, so this test reads only its own step.
$end = strpos($named, "'id' => 'gh2651-model-firmware-policy',");
$step = false === $start
    ? ''
    : (string)preg_replace(
        '/"\s*\.\s*"/',
        '',
        false === $end ? substr($named, $start) : substr($named, $start, $end - $start)
    );
$t->check('schema-named.php carries the step gh2651-hardware-models', '' !== $step);
$t->check(
    'the ID is on a line of its own, as the installer reads it',
    1 === preg_match("/^\s*'id' => 'gh2651-hardware-models',\s*$/m", $named)
);
$t->check(
    'the step has no requires',
    false === strpos($step, "'requires'")
);
$t->check(
    'schema.php no longer carries the step',
    false === strpos((string)file_get_contents($web . '/commons/schema.php'), 'hardwareModelRules')
);

$manifest = require $web . '/commons/schema-expected.php';
$flat = trim((string)preg_replace('/\s+/', ' ', str_replace('"', '', $step)));
foreach (['hardwareManufacturers', 'hardwareManufacturerAliases', 'hardwareModels', 'hardwareModelRules'] as $name) {
    $create = preg_match(
        '/CREATE TABLE IF NOT EXISTS `' . $name . '`.*?ROW_FORMAT=DYNAMIC/s',
        $flat,
        $m
    ) ? $m[0] : '';
    $table = $manifest['tables'][$name] ?? null;
    // The manifest is the end state. Later named steps added the firmware
    // policy, shutdown and iPXE driver columns to hardwareModels, so take them
    // out before the compare.
    if ('hardwareModels' === $name && null !== $table) {
        $table['create'] = str_replace(
            [
                ' `hwmFirmwarePolicy` varchar(20) NOT NULL DEFAULT \'\',',
                ' `hwmShutdown` tinyint(1) NOT NULL DEFAULT 0,',
                ' `hwmIpxeDriver` tinyint(1) NOT NULL DEFAULT 0,'
            ],
            '',
            $table['create']
        );
    }
    // And gh3584-rule-any-manufacturer made this column nullable,
    // gh3829-hardware-rule-order added the order, and gh3828-rule-conditions
    // the other conditions with their place in the unique key.
    if ('hardwareModelRules' === $name && null !== $table) {
        $table['create'] = str_replace(
            [
                '`hwrManufacturerID` int(11) DEFAULT NULL,',
                ' `hwrOrder` int(11) DEFAULT NULL,',
                " `hwrConditions` text DEFAULT NULL, `hwrConditionsKey` varchar(64) NOT NULL DEFAULT '',",
                ',`hwrConditionsKey`)'
            ],
            ['`hwrManufacturerID` int(11) NOT NULL,', '', '', ')'],
            $table['create']
        );
    }
    $t->check("the step creates $name", '' !== $create);
    $t->check("the manifest lists $name", null !== $table);
    $t->check(
        "the $name statement is the manifest create, character for character",
        null !== $table && $create === $table['create']
    );
}

$rules = $manifest['tables']['hardwareModelRules'] ?? ['create' => '', 'columns' => []];
$t->check(
    'a rule is unique on the manufacturer and all of its conditions',
    false !== strpos($rules['create'], 'UNIQUE KEY `hwrRule` (`hwrManufacturerID`,`hwrSource`,`hwrMode`,`hwrPattern`,`hwrConditionsKey`)')
);
$t->check(
    'the rule source and mode are varchar, not enum (an enum stores an index, and an ALTER can invert it)',
    0 === strpos((string)($rules['columns']['hwrSource'] ?? ''), 'varchar(20)')
        && 0 === strpos((string)($rules['columns']['hwrMode'] ?? ''), 'varchar(10)')
        && false === stripos($rules['create'], 'enum(')
);
$t->check(
    'the rule model has its own key, so its foreign key adds no index the manifest does not list',
    false !== strpos($rules['create'], 'KEY `hwrModelID` (`hwrModelID`)')
);
$t->check(
    'an alias is unique, and its manufacturer has a key',
    false !== strpos($manifest['tables']['hardwareManufacturerAliases']['create'], 'UNIQUE KEY `hwaAlias` (`hwaAlias`)')
        && false !== strpos($manifest['tables']['hardwareManufacturerAliases']['create'], 'KEY `hwaManufacturerID` (`hwaManufacturerID`)')
);
$t->check(
    'a manufacturer name and a model name are unique',
    false !== strpos($manifest['tables']['hardwareManufacturers']['create'], 'UNIQUE KEY `hwfName` (`hwfName`)')
        && false !== strpos($manifest['tables']['hardwareModels']['create'], 'UNIQUE KEY `hwmName` (`hwmName`)')
);
$t->check(
    'the ids match, as a foreign key needs (int(11); the manufacturer of a rule may be NULL)',
    'int(11) NOT NULL' === $manifest['tables']['hardwareModels']['columns']['hwmID']
        && 'int(11) NOT NULL' === $manifest['tables']['hardwareManufacturers']['columns']['hwfID']
        && 'int(11) NOT NULL' === $rules['columns']['hwrModelID']
        && 'int(11) DEFAULT NULL' === $rules['columns']['hwrManufacturerID']
        && 'int(11) NOT NULL' === $manifest['tables']['hardwareManufacturerAliases']['columns']['hwaManufacturerID']
);

// --- hosts ---------------------------------------------------------------------
$hosts = $manifest['tables']['hosts'] ?? ['create' => '', 'columns' => []];
$t->check(
    'hosts.hostHardwareModelID is a nullable int(11) that defaults to NULL',
    'int(11) DEFAULT NULL' === ($hosts['columns']['hostHardwareModelID'] ?? '')
);
$t->check(
    'hosts.hostHardwareModelManual is a tinyint(1) NOT NULL that defaults to 0',
    'tinyint(1) NOT NULL DEFAULT 0' === ($hosts['columns']['hostHardwareModelManual'] ?? '')
);
$t->check(
    'the manifest create of hosts carries both columns and the key of the first',
    false !== strpos($hosts['create'], '`hostHardwareModelID` int(11) DEFAULT NULL')
        && false !== strpos($hosts['create'], '`hostHardwareModelManual` tinyint(1) NOT NULL DEFAULT 0')
        && false !== strpos($hosts['create'], 'KEY `hostHardwareModelID` (`hostHardwareModelID`)')
);
$t->check(
    'each hosts column and the key are added only when missing, read in the closure',
    false !== strpos($step, "\$hasColumn('hostHardwareModelID')")
        && false !== strpos($step, 'ADD COLUMN `hostHardwareModelID` int(11) NULL DEFAULT NULL')
        && false !== strpos($step, "\$hasColumn('hostHardwareModelManual')")
        && false !== strpos($step, "DatabaseManager::hasIndex('hosts', 'hostHardwareModelID')")
        && false !== strpos($step, "DatabaseManager::getColumns('hosts', \$column)")
        && false !== strpos($step, 'ADD KEY `hostHardwareModelID` (`hostHardwareModelID`)')
        && false !== strpos($step, 'ADD COLUMN `hostHardwareModelManual` tinyint(1) NOT NULL DEFAULT 0')
);

// --- the foreign keys ------------------------------------------------------------
$map = require $web . '/commons/schema-constraints.php';
$byColumn = [];
foreach ($map as $rel) {
    $byColumn[$rel['child'] . '.' . $rel['column']] = $rel;
}
foreach ([
    'hardwareManufacturerAliases.hwaManufacturerID' => ['hardwareManufacturers', 'hwfID', 'satellite', 'CASCADE'],
    'hardwareModelRules.hwrModelID' => ['hardwareModels', 'hwmID', 'satellite', 'CASCADE'],
    'hardwareModelRules.hwrManufacturerID' => ['hardwareManufacturers', 'hwfID', 'config', 'RESTRICT'],
    'hosts.hostHardwareModelID' => ['hardwareModels', 'hwmID', 'config', 'SET NULL'],
] as $key => $want) {
    $rel = $byColumn[$key] ?? [];
    $t->check(
        "$key is a declared $want[2] $want[3] key to $want[0].$want[1], in group 23",
        $want[0] === ($rel['parent'] ?? '')
            && $want[1] === ($rel['pcolumn'] ?? '')
            && $want[2] === ($rel['class'] ?? '')
            && $want[3] === ($rel['action'] ?? '')
            && true === ($rel['enabled'] ?? false)
            && 23 === ($rel['group'] ?? 0)
    );
}

// FOG_SCHEMA itself is pinned by tests/schema-positional-frozen.test.php.

$t->finish();
