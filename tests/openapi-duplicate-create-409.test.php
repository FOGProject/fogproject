<?php
/**
 * Every create operation documents the duplicate 409 (#2756).
 *
 * A create never overwrites a row: a value that another row holds under a
 * unique key answers 409 with the problem code resource.duplicate. Both
 * documents (unversioned and /api/v1) must say so for every operation that
 * creates a row:
 *
 *  - POST /{class} for every class that can be created, and
 *    POST /group/join and POST /snapin/createwithfile;
 *  - the 409 response names `resource.duplicate` and uses the Problem body,
 *    whose `errors` member is the list of fields;
 *  - the code is registered in ProblemCode, so Problem::build() keeps it;
 *  - the unversioned document stays OAS 3.0.3; the v1 document is 3.1.0.
 *
 * Walks the whole generated document, so a create added later without the 409
 * fails here. Calls OpenAPI::document() for real, against the fake database.
 *
 * Usage: php tests/openapi-duplicate-create-409.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-duplicate-409');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-duplicate-409-test');
}
$t = new FogChecks();

$t->check('resource.duplicate is a registered 409 code', [409, 'The item already exists'] === \FOG\Router\ProblemCode::lookup('resource.duplicate'));

foreach ([false => 'unversioned', true => 'v1'] as $v1 => $label) {
    $doc = \FOG\Router\OpenAPI::document((bool)$v1);
    $t->check("$label: OAS " . ($v1 ? '3.1.0' : '3.0.3'), ($v1 ? '3.1.0' : '3.0.3') === $doc['openapi']);
    $creates = [];
    foreach ($doc['paths'] as $path => $item) {
        if (!isset($item['post']['operationId'])) {
            continue;
        }
        $id = $item['post']['operationId'];
        $isCreate = 1 === preg_match('/^\/[a-z0-9]+$/', $path) && 0 === strpos(substr($id, strpos($id, '_') + 1), 'Create')
            || '/group/join' === $path
            || '/snapin/createwithfile' === $path;
        // /webhook creates an endpoint. webhookEndpoints has no unique key
        // besides its primary key, so it cannot answer resource.duplicate.
        if ($isCreate && '/webhook' !== $path) {
            $creates[$path] = $item['post'];
        }
    }
    $t->check("$label: the walk found the creates (" . count($creates) . ')', count($creates) > 20);
    $t->check("$label: group/join and createwithfile are among them", isset($creates['/group/join'], $creates['/snapin/createwithfile']));
    $missing = [];
    foreach ($creates as $path => $op) {
        $r = $op['responses']['409'] ?? null;
        $text = is_array($r) ? (string)($r['description'] ?? '') : '';
        $ref = $r['content']['application/json']['schema']['$ref'] ?? '';
        if (null === $r || false === strpos($text, 'resource.duplicate') || '#/components/schemas/Problem' !== $ref) {
            $missing[] = $path;
        }
    }
    $t->check("$label: every create documents a 409 resource.duplicate with the Problem body: " . implode(',', $missing), [] === $missing);
    $t->check(
        "$label: the Problem body carries errors[] of field errors",
        '#/components/schemas/ProblemFieldError' === ($doc['components']['schemas']['Problem']['properties']['errors']['items']['$ref'] ?? '')
    );
    $t->check("$label: the document names the legacy error key", isset($doc['components']['schemas']['Problem']['properties']['error']));

    // A host write with a MAC another host owns answers 409 (#2763). The
    // group join takes no MAC, so it documents none.
    $macOwned = function ($path, $method) use ($doc) {
        $r = $doc['paths'][$path][$method]['responses']['409'] ?? null;
        $text = is_array($r) ? (string)($r['description'] ?? '') : '';
        return false !== strpos($text, 'MAC') && false !== strpos($text, 'resource.duplicate');
    };
    foreach ([['/host', 'post'], ['/host/{id}', 'put'], ['/host/{id}', 'patch'], ['/host/join', 'put']] as $op) {
        $t->check("$label: $op[1] $op[0] documents the owned-MAC 409", $macOwned($op[0], $op[1]));
    }
    $t->check("$label: post /group/join documents no owned-MAC 409", !$macOwned('/group/join', 'post'));
    $editText = (string)($doc['paths']['/host/{id}']['put']['responses']['409']['description'] ?? '');
    $t->check("$label: the edit 409 names primac and macs, not a body mac", false !== strpos($editText, '(`primac` or `macs`)') && false === strpos($editText, '`mac`,'));
    $t->check("$label: the join 409 opens with a complete sentence", 0 === strpos((string)($doc['paths']['/host/join']['put']['responses']['409']['description'] ?? ''), 'Only `macs` is checked'));

    // An update onto a taken unique value answers 409 resource.duplicate
    // (scorecard gap 19). A single update writes nothing. The bulk update runs
    // in one transaction (gap 66): a clash rolls back every object.
    $single = (string)($doc['paths']['/imagetype/{id}']['put']['responses']['409']['description'] ?? '');
    $bulk = (string)($doc['paths']['/imagetype/join']['put']['responses']['409']['description'] ?? '');
    foreach (['put', 'patch'] as $verb) {
        $text = (string)($doc['paths']['/imagetype/{id}'][$verb]['responses']['409']['description'] ?? '');
        $t->check("$label: $verb /imagetype/{id} documents the update 409 and that nothing is written", false !== strpos($text, 'resource.duplicate') && false !== strpos($text, 'Nothing is written.'));
    }
    $t->check("$label: put /imagetype/join documents the update 409", false !== strpos($bulk, 'resource.duplicate'));
    $t->check("$label: put /imagetype/join says a clash rolls back every object", false !== strpos($bulk, 'The bulk update runs in one transaction. A clash rolls back every object, so nothing is changed.'));
    $t->check("$label: put /imagetype/join does not say nothing is written", false === strpos($bulk, 'Nothing is written'));
    $t->check("$label: the single update does not say earlier objects keep a change", false === strpos($single, 'keep the change'));
}

$t->finish();
