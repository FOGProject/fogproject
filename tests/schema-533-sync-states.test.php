<?php
/**
 * Schema step 533 creates syncStates and adds the Storage Sync cycle times to
 * nfsGroupMembers (the Storage Sync overview).
 *
 * THE RISK. The replicator writes one row for each sync item or snapin and
 * target node, and the overview reads them. Four things go wrong without a
 * sound sign:
 *  - a table that differs from the manifest is re-made by the reconciler;
 *  - a unique key that is not (ssKind, ssItemID, ssNodeID) turns the upsert
 *    into a second row for every cycle;
 *  - ssNodeID without its foreign key leaves rows for a deleted node, and
 *    ssItemID given a foreign key refuses every row of the other kind (it
 *    names a syncPaths id or a snapins id, by ssKind);
 *  - the cycle columns left in StorageNode::$databaseFields would change the
 *    /storagenode REST body and the OpenAPI document.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * schema-constraints.php, schema-expected.php and System.php as text, and
 * StorageNode by reflection. No database, never skipped (the SQL runs in
 * tests/sync-state-manager.test.php):
 *  - the step exists, creates syncStates, and the statement equals the
 *    manifest's `create`, column for column;
 *  - the unique key and the node key are as the replicator and the overview
 *    need them;
 *  - the step adds both nfsGroupMembers columns after ngmImagingBudget, in a
 *    closure that checks for each column first (a second run is safe), and the
 *    manifest lists them in that order;
 *  - ssNodeID is a declared CASCADE (group 15) and ssItemID is classified
 *    poly with no action;
 *  - FOG_SCHEMA is at least 533;
 *  - StorageNode does not carry the cycle columns.
 *
 * Usage: php tests/schema-533-sync-states.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Items\StorageNode;

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-533-sync-states');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 533);
$t->check('schema.php carries a step 533', '' !== $step);

// The statement, from CREATE to ROW_FORMAT, as the step spells it.
$create = preg_match(
    '/CREATE TABLE IF NOT EXISTS `syncStates`.*?ROW_FORMAT=DYNAMIC/s',
    $step,
    $m
) ? $m[0] : '';
$create = trim((string)preg_replace('/\s+/', ' ', str_replace('"', '', $create)));
$t->check('the step creates syncStates', '' !== $create);

$manifest = require $web . '/commons/schema-expected.php';
$table = $manifest['tables']['syncStates'] ?? null;
$t->check('the manifest lists syncStates', null !== $table);
$t->check(
    'the step statement is the manifest create, character for character',
    null !== $table && $create === $table['create']
);
$t->check(
    'the table has the columns the replicator and the overview use',
    null !== $table && [
        'ssID', 'ssKind', 'ssItemID', 'ssNodeID', 'ssState', 'ssLastCheck',
        'ssLastChange', 'ssMessage',
    ] === array_keys($table['columns'])
);
$t->check(
    'the unique key is (ssKind, ssItemID, ssNodeID), so the upsert keeps one row for each pair',
    false !== strpos($create, 'UNIQUE KEY `ssKindItemNode` (`ssKind`,`ssItemID`,`ssNodeID`)')
);
$t->check(
    'ssNodeID has its own key, so its foreign key adds no index the manifest does not list',
    false !== strpos($create, 'KEY `ssNodeID` (`ssNodeID`)')
);
$t->check(
    'ssNodeID matches nfsGroupMembers.ngmID (int(11) NOT NULL), as a foreign key needs',
    'int(11) NOT NULL' === ($table['columns']['ssNodeID'] ?? '')
        && 'int(11) NOT NULL' === $manifest['tables']['nfsGroupMembers']['columns']['ngmID']
);
$t->check(
    'ssState is a varchar, not an enum (an enum stores an index, and an ALTER can invert it)',
    'varchar(16) NOT NULL' === ($table['columns']['ssState'] ?? '')
);
$t->check(
    'the dates are nullable datetimes, so a row never holds a zero date',
    'datetime DEFAULT NULL' === ($table['columns']['ssLastCheck'] ?? '')
        && 'datetime DEFAULT NULL' === ($table['columns']['ssLastChange'] ?? '')
);

// The two columns of the node.
$t->check(
    'the step adds ngmSyncCycleStart and ngmSyncCycleEnd to nfsGroupMembers in a closure that checks first',
    false !== strpos($step, 'function ()')
        && false !== strpos($step, "['ngmSyncCycleStart', 'ngmSyncCycleEnd']")
        && false !== strpos($step, '`information_schema`.`COLUMNS`')
        && false !== strpos($step, '(int)$have < 1')
);
$t->check(
    'the first column goes after ngmImagingBudget and the second after the first',
    false !== strpos($step, "\$after = 'ngmImagingBudget'")
        && false !== strpos($step, 'AFTER `$after`')
        && false !== strpos($step, '$after = $column')
);
$columns = array_keys($manifest['tables']['nfsGroupMembers']['columns']);
$at = array_search('ngmImagingBudget', $columns, true);
$t->check(
    'the manifest lists both columns right after ngmImagingBudget, as nullable datetimes',
    false !== $at
        && 'ngmSyncCycleStart' === ($columns[$at + 1] ?? '')
        && 'ngmSyncCycleEnd' === ($columns[$at + 2] ?? '')
        && 'datetime DEFAULT NULL' === $manifest['tables']['nfsGroupMembers']['columns']['ngmSyncCycleStart']
        && 'datetime DEFAULT NULL' === $manifest['tables']['nfsGroupMembers']['columns']['ngmSyncCycleEnd']
        && false !== strpos(
            $manifest['tables']['nfsGroupMembers']['create'],
            '`ngmImagingBudget` int(11) NOT NULL DEFAULT 0, `ngmSyncCycleStart` datetime DEFAULT NULL, `ngmSyncCycleEnd` datetime DEFAULT NULL, `ngmTlsPin`'
        )
);

// The foreign key map.
$map = require $web . '/commons/schema-constraints.php';
$byColumn = [];
foreach ($map as $rel) {
    $byColumn[$rel['child'] . '.' . $rel['column']] = $rel;
}
$node = $byColumn['syncStates.ssNodeID'] ?? [];
$t->check(
    'ssNodeID is a declared satellite CASCADE to nfsGroupMembers.ngmID, in group 15',
    'nfsGroupMembers' === ($node['parent'] ?? '')
        && 'ngmID' === ($node['pcolumn'] ?? '')
        && 'satellite' === ($node['class'] ?? '')
        && 'CASCADE' === ($node['action'] ?? '')
        && true === ($node['enabled'] ?? false)
        && 15 === ($node['group'] ?? 0)
);
$item = $byColumn['syncStates.ssItemID'] ?? [];
$t->check(
    'ssItemID is poly with no action: it names a syncPaths or a snapins id, by ssKind',
    'poly' === ($item['class'] ?? '')
        && 'none' === ($item['action'] ?? '')
        && '(ssKind)' === ($item['parent'] ?? '')
        && empty($item['enabled'])
);

// The version, and the REST body of a node.
$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is at least 533',
    1 === preg_match("/define\('FOG_SCHEMA',\s*(\d+)\)/", $system, $m)
        && (int)$m[1] >= 533
);
$fields = (new \ReflectionClass(StorageNode::class))
    ->getProperty('databaseFields');
$fields->setAccessible(true);
$declared = $fields->getValue(
    (new \ReflectionClass(StorageNode::class))->newInstanceWithoutConstructor()
);
$t->check(
    'StorageNode::$databaseFields does not carry the cycle columns, so the /storagenode body is unchanged',
    !in_array('ngmSyncCycleStart', $declared, true)
        && !in_array('ngmSyncCycleEnd', $declared, true)
        && in_array('ngmImagingBudget', $declared, true)
);

$t->finish();
