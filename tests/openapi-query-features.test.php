<?php
/**
 * The OpenAPI document describes the query features of API phase 2: sort,
 * fields, cursor, filter operators, and the cursor keys of the envelope.
 *
 * Only the list operation takes sort, fields and cursor. A single GET takes
 * fields only. count, names, ids and search take none of the three.
 *
 * DB-free: the document itself.
 *
 * Usage: php tests/openapi-query-features.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Router\OpenAPI;

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-query-features');
FogTestHarness::fakeDb();

$t = new FogChecks();
$doc = OpenAPI::document();

/**
 * The parameter names of one operation, with $refs resolved.
 *
 * @param array $op The operation.
 *
 * @return array names
 */
$names = static function (array $op) use ($doc) {
    $out = [];
    foreach ((array)($op['parameters'] ?? []) as $p) {
        if (isset($p['$ref'])) {
            $p = $doc['components']['parameters'][substr($p['$ref'], strrpos($p['$ref'], '/') + 1)] ?? [];
        }
        $out[] = ($p['name'] ?? '?');
    }
    return $out;
};

$common = $doc['components']['parameters'];
foreach (['sort', 'fields', 'cursor'] as $name) {
    $p = $common[$name] ?? [];
    $t->check("$name is a documented query string parameter", 'query' === ($p['in'] ?? null) && $name === ($p['name'] ?? null));
    $t->check("$name has a description and a string schema", '' !== (string)($p['description'] ?? '') && 'string' === ($p['schema']['type'] ?? null));
    $t->check("$name is optional", false === ($p['required'] ?? true));
}
// id is the one key every class declares (openapi-contract-routes proves the
// router accepts the example on every class).
$t->check('sort has the example -id', '-id' === ($common['sort']['example'] ?? null));
$t->check('fields has the example id', 'id' === ($common['fields']['example'] ?? null));
$t->check('cursor example is the empty first page', '' === ($common['cursor']['example'] ?? null));
$t->check('the sort description names the limit and the id', false !== strpos($common['sort']['description'], 'At most 5') && false !== strpos($common['sort']['description'], 'id is always the last'));
$t->check('the cursor description says it cannot go with start', false !== strpos($common['cursor']['description'], 'Do not send it with start'));

// The filter description names every operator and the rules.
$fd = (string)$common['filter']['description'];
foreach (['gt', 'gte', 'lt', 'lte', 'ne', 'like'] as $op) {
    $t->check("the filter description names $op", false !== strpos($fd, $op));
}
$t->check('the filter description names the date formats', false !== strpos($fd, 'Y-m-d H:i:s'));
$t->check('the filter description says ne leaves out NULL rows', false !== strpos($fd, 'NULL'));
$t->check('the filter description says names and ids refuse operators', false !== strpos($fd, 'names and ids'));
$example = '';
foreach ((array)($common['filter']['examples'] ?? []) as $e) {
    $example .= ' ' . ($e['value'] ?? '');
}
// The shared examples use id, the one key every class declares. The date
// window is prose, written for a class that has createdTime.
$t->check('the filter has the id range example', false !== strpos($example, 'id[gte]=1&id[lt]=100'));
$t->check(
    'the filter description gives the date window for a class with createdTime',
    false !== strpos($fd, 'createdTime[gte]=2026-01-01&createdTime[lt]=2026-02-01')
        && false !== strpos($fd, 'such as host')
);

// Which operation gets which parameter.
$host = $doc['paths']['/host'];
$t->check('host list takes sort, fields and cursor', [] === array_diff(['sort', 'fields', 'cursor', 'filter'], $names($host['get'])));
$single = $names($doc['paths']['/host/{id}']['get']);
$t->check('a single GET takes fields', in_array('fields', $single, true));
$t->check('a single GET takes no sort or cursor', !in_array('sort', $single, true) && !in_array('cursor', $single, true));
foreach (['/host/count', '/host/names', '/host/ids', '/host/search/{term}'] as $path) {
    if (!isset($doc['paths'][$path]['get'])) {
        continue;
    }
    $got = $names($doc['paths'][$path]['get']);
    $t->check("$path takes none of sort, fields, cursor", [] === array_intersect(['sort', 'fields', 'cursor'], $got));
}
$t->check('the count path exists', isset($doc['paths']['/host/count']['get']));
$t->check('the names path exists', isset($doc['paths']['/host/names']['get']));

// The envelope.
$env = $doc['components']['schemas']['ListEnvelope']['properties'] ?? [];
foreach (['nextCursor', 'prevCursor'] as $key) {
    $t->check("the envelope has $key as a nullable string", 'string' === ($env[$key]['type'] ?? null) && true === ($env[$key]['nullable'] ?? false));
    $t->check("$key says it is present only with cursor", false !== strpos((string)($env[$key]['description'] ?? ''), 'only when the request sent cursor'));
}

// The error documentation of a list.
$resp = $host['get']['responses'];
$t->check('the list 400 names unknown_filter, unknown_field and invalid', isset($resp['400']) && false !== strpos($resp['400']['description'], 'request.unknown_filter') && false !== strpos($resp['400']['description'], 'validation.unknown_field') && false !== strpos($resp['400']['description'], 'validation.invalid'));
$t->check('the list 400 says /api/v1 answers 422', false !== strpos($resp['400']['description'], '422'));
$t->check('the list documents a 422', isset($resp['422']) && false !== strpos($resp['422']['description'], '/api/v1'));
$t->check('the document stays OAS 3.0.x', 0 === strpos((string)$doc['openapi'], '3.0.'));

$t->finish();
