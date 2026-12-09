<?php
/**
 * Schema step 544 adds the boot-arm columns to `tasks` (#2607).
 *
 * THE RISK. The columns are the only place a task remembers which IP booted
 * it and whether its secrets went out. A NULL-able column breaks the
 * `WHERE taskBootIP = ''` of the arm. A default other than '' / 0 arms a task
 * that no boot armed. A manifest that disagrees with the step makes the
 * reconciler "repair" the table on every upgrade. A Task model that does not
 * map the columns, or that lets save() write them, lets a stale save reset
 * secretsServed.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * schema-expected.php, src/Base/System.php and src/Items/Task.php as text. No
 * database, never skipped. The upgrade tests run the step against a real
 * database.
 *   - step 544 adds taskBootIP varchar(45), taskBootTime int and
 *     taskSecretsServed tinyint, each NOT NULL with a default of '' or 0;
 *   - the manifest holds the same three columns, and the `tasks` create
 *     string names them;
 *   - FOG_SCHEMA is at least 544;
 *   - Task maps bootIP, bootTime and secretsServed, and lists all three as
 *     insert-only.
 *
 * Usage: php tests/schema-544-boot-arm.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-544-boot-arm');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 544);
$t->check('schema.php carries a step 544', '' !== $step);
$t->check(
    'the step alters tasks',
    false !== strpos($step, 'ALTER TABLE `tasks`')
);
$t->check(
    'taskBootIP is varchar(45) NOT NULL DEFAULT empty',
    false !== strpos($step, "ADD COLUMN `taskBootIP` varchar(45) NOT NULL DEFAULT ''")
);
$t->check(
    'taskBootTime is int NOT NULL DEFAULT 0',
    false !== strpos($step, 'ADD COLUMN `taskBootTime` int(11) NOT NULL DEFAULT 0')
);
$t->check(
    'taskSecretsServed is tinyint NOT NULL DEFAULT 0',
    false !== strpos($step, 'ADD COLUMN `taskSecretsServed` tinyint(1) NOT NULL DEFAULT 0')
);
$t->check(
    'the step names no foreign key',
    false === stripos($step, 'FOREIGN KEY') && false === stripos($step, 'REFERENCES')
);

$manifest = require $web . '/commons/schema-expected.php';
$table = $manifest['tables']['tasks'] ?? [];
$columns = (array)($table['columns'] ?? []);
$t->check(
    'the manifest holds the three columns with the step types',
    "varchar(45) NOT NULL DEFAULT ''" === ($columns['taskBootIP'] ?? null)
    && 'int(11) NOT NULL DEFAULT 0' === ($columns['taskBootTime'] ?? null)
    && 'tinyint(1) NOT NULL DEFAULT 0' === ($columns['taskSecretsServed'] ?? null)
);
$create = (string)($table['create'] ?? '');
$t->check(
    'the manifest create string for tasks names the three columns',
    false !== strpos($create, "`taskBootIP` varchar(45) NOT NULL DEFAULT ''")
    && false !== strpos($create, '`taskBootTime` int(11) NOT NULL DEFAULT 0')
    && false !== strpos($create, '`taskSecretsServed` tinyint(1) NOT NULL DEFAULT 0')
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is 544 or later',
    1 === preg_match("/define\('FOG_SCHEMA', (\d+)\);/", $system, $m)
    && (int)$m[1] >= 544
);

$task = (string)file_get_contents($web . '/src/Items/Task.php');
$t->check(
    'Task maps bootIP, bootTime and secretsServed to the columns',
    false !== strpos($task, "'bootIP' => 'taskBootIP'")
    && false !== strpos($task, "'bootTime' => 'taskBootTime'")
    && false !== strpos($task, "'secretsServed' => 'taskSecretsServed'")
);
$t->check(
    'Task lists all three as insert-only, so save() on an existing task never writes them',
    1 === preg_match(
        "/databaseFieldsInsertOnly = \[[^\]]*'bootIP'[^\]]*'bootTime'[^\]]*'secretsServed'[^\]]*\]/s",
        $task
    )
);

$t->finish();
