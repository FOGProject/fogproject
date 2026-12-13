<?php
/**
 * The unversioned (/api) responses match the frozen OpenAPI document (plan D6),
 * through the REAL router on a REAL database.
 *
 * The walk, the skip list, the coverage ratchet, the canary check and the
 * isolation are shared with tests/openapi-contract-v1.test.php and live in
 * tests/lib/openapi-contract-walk.php. Here the schemas stay OPEN, as the
 * unversioned document publishes them, and an error body is checked against
 * Problem (open) as on v1.
 *
 * The routes are frozen. A mismatch is fixed in the 3.0.3 document, never in a
 * route. The unversioned routes send a timestamp as "YYYY-MM-DD HH:MM:SS", not
 * as RFC 3339, so the document describes that with a `pattern` and has no
 * `format: date-time`. The check below pins that every datetime column carries
 * the pattern: the walk alone cannot, because a schema with no `format` and no
 * `pattern` accepts any string.
 *
 * Needs FOG_TEST_DSN, php-cgi and opis/json-schema in the root vendor/
 * (composer install at the repo root). CI fails, not skips, when the library
 * is missing.
 *
 * Usage: FOG_TEST_DSN=mysql:host=127.0.0.1;port=3306 php tests/openapi-contract-unversioned.test.php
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

/**
 * Every datetime or timestamp column schema of the document carries the
 * unversioned timestamp pattern and no `format: date-time`.
 *
 * @param FogChecks $t        The checks.
 * @param array     $doc      OpenAPI::document(false).
 * @param array     $manifest commons/schema-expected.php.
 *
 * @return void
 */
function cfuTimestampPattern($t, array $doc, array $manifest)
{
    $want = \FOG\Router\OpenAPI::UNVERSIONED_TIMESTAMP_PATTERN;
    $columns = 0;
    $bad = [];
    $types = [];
    foreach ($manifest['tables'] as $table => $def) {
        foreach ((array)($def['columns'] ?? []) as $column => $sql) {
            $types[strtolower($table)][strtolower($column)] = $sql;
        }
    }
    foreach ($doc['components']['schemas'] as $name => $schema) {
        $table = $schema['x-fog-table'] ?? null;
        foreach ((array)($schema['properties'] ?? []) as $prop => $def) {
            $column = $def['x-fog-column'] ?? null;
            $sql = null !== $table && null !== $column ? ($types[strtolower($table)][strtolower($column)] ?? null) : null;
            if (!is_string($sql) || 1 !== preg_match('/^(datetime|timestamp)/i', $sql)) {
                continue;
            }
            $columns++;
            if (($def['pattern'] ?? null) !== $want || isset($def['format'])) {
                $bad[] = "$name.$prop";
            }
        }
    }
    // The other way in, not through x-fog-column: every datetime or timestamp
    // column of the manifest that a documented class exposes must be a
    // property carrying the pattern, so a property that lost its x-fog-column
    // is still caught.
    $fromManifest = 0;
    $missing = [];
    foreach (cfxClassTables() as $class => $info) {
        foreach ($info['fields'] as $friendly => $column) {
            $sql = $manifest['tables'][$info['table']]['columns'][$column] ?? null;
            if (!is_string($sql) || 1 !== preg_match('/^(datetime|timestamp)/i', $sql)) {
                continue;
            }
            $fromManifest++;
            $prop = $doc['components']['schemas'][\FOG\Router\OpenAPI::schemaName($class)]['properties'][$friendly] ?? null;
            if (!is_array($prop) || ($prop['pattern'] ?? null) !== $want || isset($prop['format'])) {
                $missing[] = "$class.$friendly ($column)";
            }
        }
    }
    $t->check("the manifest names timestamp columns of documented classes to check ($fromManifest)", $fromManifest > 40);
    $t->check(count($missing) . ' manifest timestamp columns of a documented class lack the pattern, or are not documented: ' . implode('; ', array_slice($missing, 0, 8)), !count($missing));
    $t->check("the unversioned document has timestamp columns to check ($columns)", $columns > 40);
    $t->check(count($bad) . ' unversioned timestamp columns lack the pattern or keep a format: ' . implode('; ', array_slice($bad, 0, 8)), !count($bad));
}

$cfg = [
    'name' => 'openapi contract unversioned',
    'versioned' => false,
    'prefix' => '/fog',
    'script' => __FILE__,
    'extraChecks' => 'cfuTimestampPattern',
];
require __DIR__ . '/lib/openapi-contract-walk.php';
