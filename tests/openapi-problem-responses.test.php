<?php
/**
 * The OpenAPI document describes the problem body (ADR 0049 section 8).
 *
 *  - `Problem` and `ProblemFieldError` exist, with the required members.
 *  - `Error` stays, as allOf [Problem], deprecated, so a generated client
 *    that names it keeps compiling.
 *  - EVERY operation's 4xx and 5xx response references Problem under both
 *    application/json and application/problem+json. Walked over the whole
 *    generated document, so a route added later that forgets it fails here.
 *  - No operation still points at the old Error schema directly.
 *  - Every operation answers a 500.
 *  - The document stays OAS 3.0.3: no `type: [x, null]` union.
 *
 * Calls OpenAPI::document() for real, against the fake database.
 *
 * Usage: php tests/openapi-problem-responses.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-problem');
FogTestHarness::fakeDb();
$t = new FogChecks();

$doc = \FOG\Router\OpenAPI::document();
$schemas = $doc['components']['schemas'];

$problem = $schemas['Problem'] ?? [];
$t->check('the Problem schema exists', [] !== $problem);
$t->check(
    'Problem requires type, title, status, code, instance',
    ['type', 'title', 'status', 'code', 'instance'] === ($problem['required'] ?? null)
);
$t->check('Problem allows extension members', true === ($problem['additionalProperties'] ?? null));
foreach (['type', 'title', 'status', 'detail', 'instance', 'code', 'errors', 'error'] as $member) {
    $t->check("Problem documents `$member`", isset($problem['properties'][$member]));
}
$t->check(
    'Problem.errors items are ProblemFieldError',
    '#/components/schemas/ProblemFieldError' === ($problem['properties']['errors']['items']['$ref'] ?? '')
);
$fieldError = $schemas['ProblemFieldError']['properties'] ?? [];
$t->check(
    'ProblemFieldError has field, code and message',
    isset($fieldError['field'], $fieldError['code'], $fieldError['message'])
);
$t->check(
    'Error is allOf [Problem] and deprecated',
    [['$ref' => '#/components/schemas/Problem']] === ($schemas['Error']['allOf'] ?? null)
    && true === ($schemas['Error']['deprecated'] ?? null)
);
$t->check('the description documents the code and the request id header',
    false !== strpos($doc['info']['description'], 'FOG-Request-Id')
    && false !== strpos($doc['info']['description'], '`code`'));
$t->check('the document is still OAS 3.0.3', '3.0.3' === $doc['openapi']);
$t->check(
    'no schema uses a type union (OAS 3.0.3)',
    false === strpos(json_encode($doc), '"type":["')
);

$ref = ['schema' => ['$ref' => '#/components/schemas/Problem']];
$checked = 0;
$bad = [];
$noFiveHundred = [];
$old = [];
$agentUntouched = 0;
foreach ($doc['paths'] as $path => $item) {
    // The fog-agent channel keeps its own body (ADR 0049 section 3), so its
    // documented answers must NOT claim to be a problem document.
    if (0 === strpos($path, '/agent/v1/')) {
        foreach ($item as $op) {
            foreach ((array)($op['responses'] ?? []) as $status => $response) {
                if ((int)$status >= 400
                    && false === strpos(json_encode($response), '#/components/schemas/Problem')
                ) {
                    $agentUntouched++;
                }
            }
        }
        continue;
    }
    foreach ($item as $verb => $op) {
        if (!is_array($op) || !isset($op['responses'])) {
            continue;
        }
        if (!isset($op['responses']['500'])) {
            $noFiveHundred[] = "$verb $path";
        }
        foreach ($op['responses'] as $status => $response) {
            if ((int)$status < 400) {
                continue;
            }
            $checked++;
            $content = $response['content'] ?? [];
            // Plain Problem, or Problem composed with the operation's own
            // extra members (a 409 that documents `conflicts`).
            $isProblem = function ($media) use ($content, $ref) {
                $schema = $content[$media]['schema'] ?? null;

                return $schema === $ref['schema']
                    || ($schema['allOf'][0] ?? null) === $ref['schema'];
            };
            if (!$isProblem('application/json') || !$isProblem('application/problem+json')) {
                $bad[] = "$verb $path $status";
            }
        }
    }
}
$t->check("the walk found error responses ($checked)", $checked > 100);
$t->check("the fog-agent channel's answers are not described as Problem ($agentUntouched)", $agentUntouched > 0);
$t->check(
    'every 4xx/5xx references Problem under both media types (' . implode('; ', array_slice($bad, 0, 5)) . ')',
    [] === $bad
);
$t->check(
    'every operation answers a 500 (' . implode('; ', array_slice($noFiveHundred, 0, 5)) . ')',
    [] === $noFiveHundred
);
$t->check(
    'nothing under paths still points at the old Error schema',
    false === strpos(json_encode($doc['paths']), '#/components/schemas/Error')
);

$t->finish();
