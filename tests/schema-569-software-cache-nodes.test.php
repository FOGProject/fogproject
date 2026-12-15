<?php
/**
 * Schema step 569 creates softwareCacheNodes and seeds FOG_SOFTWARECACHE_NODES
 * (the WinGet installer cache on storage nodes, #2874 slice 5b).
 *
 * THE RISK. A node writes one row for each software entry and node record,
 * and the main server offers a node only for a row that is held, fresh and
 * carries the current manifest hash. Four things go wrong without a sound
 * sign:
 *  - a table that differs from the manifest is re-made by the reconciler;
 *  - a unique key that is not (scnSoftwareID, scnNodeID) turns the upsert into
 *    a second row for every pass;
 *  - a foreign key that is missing leaves rows for a deleted entry or node;
 *  - a setting that defaults on, or a plain INSERT that resets an
 *    administrator's value, puts every node on the public network without a
 *    choice.
 *
 * WHAT THIS PINS, by reading packages/web/commons/schema.php,
 * schema-constraints.php, schema-expected.php and System.php as text. No
 * database, never skipped (the SQL runs in
 * tests/software-cache-node-offer-db.test.php):
 *  - the step exists, creates softwareCacheNodes, and the statement equals the
 *    manifest's `create`, character for character;
 *  - the unique key and the node key are as the node pass and the holder
 *    query need them;
 *  - both ids are declared satellite CASCADE keys in group 22;
 *  - FOG_SOFTWARECACHE_NODES is INSERT IGNORE, value 0, with no apostrophe in
 *    its description;
 *  - FOG_SCHEMA is at least 569.
 *
 * Usage: php tests/schema-569-software-cache-nodes.test.php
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
require_once __DIR__ . '/lib/schema-step-text.php';

FogTestHarness::boot('schema-569-software-cache-nodes');
$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

$schema = (string)file_get_contents($web . '/commons/schema.php');
$step = fogSchemaStepText($schema, 569);
$t->check('schema.php carries a step 569', '' !== $step);

$create = preg_match(
    '/CREATE TABLE IF NOT EXISTS `softwareCacheNodes`.*?ROW_FORMAT=DYNAMIC/s',
    $step,
    $m
) ? $m[0] : '';
$create = trim((string)preg_replace('/\s+/', ' ', str_replace('"', '', $create)));
$t->check('the step creates softwareCacheNodes', '' !== $create);

$manifest = require $web . '/commons/schema-expected.php';
$table = $manifest['tables']['softwareCacheNodes'] ?? null;
$t->check('the manifest lists softwareCacheNodes', null !== $table);
$t->check(
    'the step statement is the manifest create, character for character',
    null !== $table && $create === $table['create']
);
$t->check(
    'the table has the columns the node pass and the holder query use',
    null !== $table && [
        'scnID', 'scnSoftwareID', 'scnNodeID', 'scnManifestSHA256', 'scnState',
        'scnMessage', 'scnCheckedAt',
    ] === array_keys($table['columns'])
);
$t->check(
    'the unique key is (scnSoftwareID, scnNodeID), so the upsert keeps one row for each pair',
    false !== strpos($create, 'UNIQUE KEY `scnSoftwareNode` (`scnSoftwareID`,`scnNodeID`)')
);
$t->check(
    'scnNodeID has its own key, so its foreign key adds no index the manifest does not list',
    false !== strpos($create, 'KEY `scnNodeID` (`scnNodeID`)')
);
$t->check(
    'the ids match software.swID and nfsGroupMembers.ngmID (int(11) NOT NULL), as a foreign key needs',
    'int(11) NOT NULL' === ($table['columns']['scnSoftwareID'] ?? '')
        && 'int(11) NOT NULL' === ($table['columns']['scnNodeID'] ?? '')
        && 'int(11) NOT NULL' === $manifest['tables']['nfsGroupMembers']['columns']['ngmID']
);
$t->check(
    'scnState is a varchar, not an enum (an enum stores an index, and an ALTER can invert it)',
    0 === strpos((string)($table['columns']['scnState'] ?? ''), 'varchar(16)')
);
$t->check(
    'the check time is a nullable datetime, so a row never holds a zero date',
    'datetime DEFAULT NULL' === ($table['columns']['scnCheckedAt'] ?? '')
);

$map = require $web . '/commons/schema-constraints.php';
$byColumn = [];
foreach ($map as $rel) {
    $byColumn[$rel['child'] . '.' . $rel['column']] = $rel;
}
foreach ([
    'scnSoftwareID' => ['software', 'swID'],
    'scnNodeID' => ['nfsGroupMembers', 'ngmID'],
] as $column => $parent) {
    $rel = $byColumn['softwareCacheNodes.' . $column] ?? [];
    $t->check(
        $column . ' is a declared satellite CASCADE to ' . $parent[0] . '.' . $parent[1] . ', in group 22',
        $parent[0] === ($rel['parent'] ?? '')
            && $parent[1] === ($rel['pcolumn'] ?? '')
            && 'satellite' === ($rel['class'] ?? '')
            && 'CASCADE' === ($rel['action'] ?? '')
            && true === ($rel['enabled'] ?? false)
            && 22 === ($rel['group'] ?? 0)
    );
}

$t->check(
    'FOG_SOFTWARECACHE_NODES is INSERT IGNORE with value 0 in FOG Client',
    false !== strpos($step, 'INSERT IGNORE INTO `globalSettings`')
        && 1 === preg_match(
            "/\('FOG_SOFTWARECACHE_NODES','([^']*)',\s*'0',\s*'FOG Client'\)/s",
            str_replace('"', '', (string)preg_replace('/"\s*\.\s*"/', '', $step)),
            $desc
        )
);
$t->check(
    'the step has no plain INSERT INTO, so a second run keeps an administrator value',
    0 === preg_match('/INSERT\s+INTO/i', $step)
);

$system = (string)file_get_contents($web . '/src/Base/System.php');
$t->check(
    'FOG_SCHEMA is at least 569',
    1 === preg_match("/define\('FOG_SCHEMA',\s*(\d+)\)/", $system, $m)
        && (int)$m[1] >= 569
);

$t->finish();
