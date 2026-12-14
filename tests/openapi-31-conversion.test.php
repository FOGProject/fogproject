<?php
/**
 * OpenAPI::_to31() respells a 3.0 document as 3.1 (Phase 7, plan D2/R1).
 *
 * Hand-built fixtures, one per rule:
 *  (a) a oneOf of bare scalar types with disjoint types is one `type` array;
 *      an overlapping bare oneOf is an anyOf; a non-bare oneOf is left alone;
 *  (b) nullable beside a type makes the type an array with 'null'; an enum
 *      gains null once;
 *  (c) nullable beside a $ref or a composition becomes anyOf [inner, null],
 *      other siblings staying on the outer node;
 *  (d) nullable with no type and no composition throws, naming the pointer.
 * Also: `nullable` is always removed, the walk is structural (a property
 * NAMED nullable, type, example or enum is not a keyword; an enum, example
 * or default holding a nullable key is data), every root of the walk is
 * reached, and a second pass changes nothing.
 *
 * Usage: php tests/openapi-31-conversion.test.php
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

FogTestHarness::boot('openapi-31-conversion');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-openapi-31-conversion-test');
}
$t = new FogChecks();

$to31 = new \ReflectionMethod('\FOG\Router\OpenAPI', '_to31');
$to31->setAccessible(true);
// Wraps one schema as components.schemas.S and returns what it becomes.
$conv = function (array $schema) use ($to31) {
    $doc = $to31->invoke(null, ['components' => ['schemas' => ['S' => $schema]]]);
    return $doc['components']['schemas']['S'];
};

// (a) oneOf of bare disjoint scalar types
$t->check(
    '(a) a oneOf of bare disjoint types is one type array',
    ['description' => 'd', 'type' => ['boolean', 'string']]
        ===$conv(['oneOf' => [['type' => 'boolean'], ['type' => 'string']], 'description' => 'd'])
);
$t->check(
    '(a) integer and number overlap: the oneOf becomes an anyOf',
    ['anyOf' => [['type' => 'integer'], ['type' => 'number']]]
        === $conv(['oneOf' => [['type' => 'integer'], ['type' => 'number']]])
);
$t->check(
    '(a) two arms of one type overlap too: anyOf',
    ['anyOf' => [['type' => 'string'], ['type' => 'string']]]
        === $conv(['oneOf' => [['type' => 'string'], ['type' => 'string']]])
);
$t->check(
    '(a) an arm with a sibling keyword is not bare: the oneOf stays',
    isset($conv(['oneOf' => [['type' => 'string', 'maxLength' => 3], ['type' => 'integer']]])['oneOf'])
);
$t->check(
    '(a) an arm that is a $ref: the oneOf stays',
    isset($conv(['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'integer']]])['oneOf'])
);
$t->check(
    '(a) then nullable: the type array gains null once',
    ['type' => ['boolean', 'string', 'null']]
        === $conv(['oneOf' => [['type' => 'boolean'], ['type' => 'string']], 'nullable' => true])
);

// (b) nullable beside a type
$t->check('(b) type string becomes [string, null]', ['type' => ['string', 'null']] === $conv(['type' => 'string', 'nullable' => true]));
$t->check(
    '(b) a type array gains null',
    ['type' => ['string', 'integer', 'null']] === $conv(['type' => ['string', 'integer'], 'nullable' => true])
);
$t->check(
    '(b) a type array that has null is not doubled',
    ['type' => ['string', 'null']] === $conv(['type' => ['string', 'null'], 'nullable' => true])
);
$t->check(
    '(b) an enum gains null',
    ['type' => ['string', 'null'], 'enum' => ['a', 'b', null]]
        === $conv(['type' => 'string', 'enum' => ['a', 'b'], 'nullable' => true])
);
$t->check(
    '(b) an enum that has null is not doubled',
    ['type' => ['string', 'null'], 'enum' => ['a', null]]
        === $conv(['type' => 'string', 'enum' => ['a', null], 'nullable' => true])
);
$t->check('(b) nullable false is removed and changes nothing else', ['type' => 'string'] === $conv(['type' => 'string', 'nullable' => false]));
$t->check('a schema with no nullable is untouched', ['type' => 'string', 'format' => 'uuid'] === $conv(['type' => 'string', 'format' => 'uuid']));

// (c) nullable beside a $ref or a composition
$t->check(
    '(c) nullable $ref: anyOf [$ref, null], description stays outside',
    ['description' => 'd', 'anyOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'null']]]
        === $conv(['$ref' => '#/components/schemas/X', 'nullable' => true, 'description' => 'd'])
);
$t->check(
    '(c) nullable allOf: the allOf moves inside, readOnly stays outside',
    ['readOnly' => true, 'anyOf' => [['allOf' => [['$ref' => '#/components/schemas/X']]], ['type' => 'null']]]
        === $conv(['allOf' => [['$ref' => '#/components/schemas/X']], 'nullable' => true, 'readOnly' => true])
);
$t->check(
    '(c) nullable overlapping oneOf: it is an anyOf first, then moves inside',
    ['anyOf' => [['anyOf' => [['type' => 'integer'], ['type' => 'number']]], ['type' => 'null']]]
        === $conv(['oneOf' => [['type' => 'integer'], ['type' => 'number']], 'nullable' => true])
);
$t->check(
    '(c) nullable non-bare oneOf stays a oneOf and moves inside',
    ['anyOf' => [['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'integer']]], ['type' => 'null']]]
        === $conv(['oneOf' => [['$ref' => '#/components/schemas/X'], ['type' => 'integer']], 'nullable' => true])
);
$t->check(
    '(c) an enum beside the composition moves in with it, so null is not rejected',
    ['readOnly' => true, 'anyOf' => [['allOf' => [['$ref' => '#/components/schemas/X']], 'enum' => ['a']], ['type' => 'null']]]
        === $conv(['allOf' => [['$ref' => '#/components/schemas/X']], 'enum' => ['a'], 'nullable' => true, 'readOnly' => true])
);
$t->check(
    '(c) a const beside the composition moves in with it',
    ['anyOf' => [['$ref' => '#/components/schemas/X', 'const' => 'a'], ['type' => 'null']]]
        === $conv(['$ref' => '#/components/schemas/X', 'const' => 'a', 'nullable' => true])
);
$t->check(
    '(c) nullable anyOf: the anyOf moves inside',
    ['anyOf' => [['anyOf' => [['type' => 'string'], ['type' => 'integer']]], ['type' => 'null']]]
        === $conv(['anyOf' => [['type' => 'string'], ['type' => 'integer']], 'nullable' => true])
);
$t->check(
    '(c) a type beside the composition moves in with it, so null is not rejected',
    ['anyOf' => [['allOf' => [['$ref' => '#/components/schemas/X']], 'type' => 'object'], ['type' => 'null']]]
        === $conv(['type' => 'object', 'allOf' => [['$ref' => '#/components/schemas/X']], 'nullable' => true])
);

// (d) nullable with nothing to widen
$msg = '';
try {
    $conv(['properties' => ['a' => ['nullable' => true]]]);
} catch (\LogicException $e) {
    $msg = $e->getMessage();
}
$t->check('(d) nullable with no type and no composition throws, naming the pointer', false !== strpos($msg, '/components/schemas/S/properties/a'));
$msg = '';
try {
    $conv(['enum' => ['a'], 'nullable' => true]);
} catch (\LogicException $e) {
    $msg = $e->getMessage();
}
$t->check('(d) nullable beside only an enum throws', false !== strpos($msg, '/components/schemas/S'));

// The walk is structural
$t->check(
    'a property named nullable, type, example or enum is a property, not a keyword',
    [
        'type' => 'object',
        'properties' => [
            'nullable' => ['type' => 'boolean'],
            'type' => ['type' => 'string'],
            'example' => ['type' => 'string'],
            'enum' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['nullable', 'type'],
    ] === $conv([
        'type' => 'object',
        'properties' => [
            'nullable' => ['type' => 'boolean'],
            'type' => ['type' => 'string'],
            'example' => ['type' => 'string'],
            'enum' => ['type' => 'array', 'items' => ['type' => 'string']],
        ],
        'required' => ['nullable', 'type'],
    ])
);
$t->check(
    '...and such a property converts like any other',
    ['type' => 'object', 'properties' => ['nullable' => ['type' => ['boolean', 'null']]]]
        === $conv(['type' => 'object', 'properties' => ['nullable' => ['type' => 'boolean', 'nullable' => true]]])
);
$data = [
    'type' => 'string',
    'enum' => ['x'],
    'example' => ['nullable' => true],
    'default' => ['type' => 'string', 'nullable' => true],
    'x-fog-thing' => ['nullable' => true],
    'examples' => [['nullable' => true]],
];
$t->check('enum, example, examples, default and x-* are never walked', $data === $conv($data));
$t->check(
    'items, additionalProperties, allOf, anyOf, oneOf and not are walked',
    [
        'type' => 'object',
        'additionalProperties' => ['type' => ['string', 'null']],
        'properties' => [
            'l' => ['type' => 'array', 'items' => ['type' => ['integer', 'null']]],
            'a' => ['allOf' => [['type' => ['string', 'null']]]],
            'b' => ['anyOf' => [['type' => ['string', 'null']]]],
            'c' => ['oneOf' => [['type' => ['string', 'null'], 'maxLength' => 2], ['type' => 'integer']]],
            'n' => ['not' => ['type' => ['string', 'null']]],
        ],
    ] === $conv([
        'type' => 'object',
        'additionalProperties' => ['type' => 'string', 'nullable' => true],
        'properties' => [
            'l' => ['type' => 'array', 'items' => ['type' => 'integer', 'nullable' => true]],
            'a' => ['allOf' => [['type' => 'string', 'nullable' => true]]],
            'b' => ['anyOf' => [['type' => 'string', 'nullable' => true]]],
            'c' => ['oneOf' => [['type' => 'string', 'nullable' => true, 'maxLength' => 2], ['type' => 'integer']]],
            'n' => ['not' => ['type' => 'string', 'nullable' => true]],
        ],
    ])
);
$t->check(
    'additionalProperties: true is left alone',
    ['type' => 'object', 'additionalProperties' => true] === $conv(['type' => 'object', 'additionalProperties' => true])
);

// Every root of the walk is reached
$n = ['type' => 'string', 'nullable' => true];
$c = ['type' => ['string', 'null']];
$in = [
    'components' => [
        'schemas' => ['S' => $n],
        'parameters' => ['P' => ['name' => 'p', 'in' => 'query', 'schema' => $n]],
        'headers' => ['H' => ['schema' => $n]],
    ],
    'paths' => [
        '/a/{id}' => [
            'parameters' => [['name' => 'id', 'in' => 'path', 'schema' => $n]],
            'post' => [
                'parameters' => [['name' => 'q', 'in' => 'query', 'schema' => $n]],
                'requestBody' => ['content' => ['application/json' => ['schema' => $n]]],
                'responses' => [
                    '200' => [
                        'content' => ['application/json' => ['schema' => $n]],
                        'headers' => ['X-H' => ['schema' => $n]],
                    ],
                    '404' => ['$ref' => '#/components/responses/NotFound'],
                ],
            ],
        ],
    ],
    'webhooks' => [
        'evt' => [
            'post' => [
                'parameters' => [['name' => 'X-W', 'in' => 'header', 'schema' => $n]],
                'requestBody' => ['content' => ['application/json' => ['schema' => $n]]],
                'responses' => ['2XX' => ['description' => 'ok']],
            ],
        ],
    ],
];
$out = $to31->invoke(null, $in);
$want = [
    $out['components']['schemas']['S'],
    $out['components']['parameters']['P']['schema'],
    $out['components']['headers']['H']['schema'],
    $out['paths']['/a/{id}']['parameters'][0]['schema'],
    $out['paths']['/a/{id}']['post']['parameters'][0]['schema'],
    $out['paths']['/a/{id}']['post']['requestBody']['content']['application/json']['schema'],
    $out['paths']['/a/{id}']['post']['responses']['200']['content']['application/json']['schema'],
    $out['paths']['/a/{id}']['post']['responses']['200']['headers']['X-H']['schema'],
    $out['webhooks']['evt']['post']['parameters'][0]['schema'],
    $out['webhooks']['evt']['post']['requestBody']['content']['application/json']['schema'],
];
$all = true;
foreach ($want as $w) {
    $all = $all && $c === $w;
}
$t->check('every root of the walk is converted', $all);
// The test helper's walk has the same roots: it must reach a node from each.
require_once __DIR__ . '/lib/openapi-schema-nodes.php';
$seen = [];
openapi_each_schema($in, function ($s, $ptr) use (&$seen) {
    foreach (['/components/schemas/', '/components/parameters/', '/components/headers/', '/paths/', '/webhooks/'] as $root) {
        if (0 === strpos($ptr, $root)) {
            $seen[$root] = ($seen[$root] ?? 0) + 1;
        }
    }
    foreach (['/requestBody/content/', '/responses/200/content/', '/responses/200/headers/', '/parameters/'] as $part) {
        if (false !== strpos($ptr, $part) && 0 === strpos($ptr, '/paths/')) {
            $seen['paths' . $part] = true;
        }
    }
});
$t->check(
    'the test helper walk reaches every root kind (schemas, parameters, headers, path request, response content and headers, webhooks)',
    [] === array_diff(
        [
            '/components/schemas/', '/components/parameters/', '/components/headers/', '/paths/', '/webhooks/',
            'paths/requestBody/content/', 'paths/responses/200/content/', 'paths/responses/200/headers/', 'paths/parameters/'
        ],
        array_keys($seen)
    )
);
$t->check('a $ref response is passed over', ['$ref' => '#/components/responses/NotFound'] === $out['paths']['/a/{id}']['post']['responses']['404']);

// Idempotent
$t->check('a second pass changes nothing', $out === $to31->invoke(null, $out));
$big = $conv(['type' => 'object', 'properties' => [
    'a' => ['oneOf' => [['type' => 'boolean'], ['type' => 'string']], 'nullable' => true],
    'b' => ['$ref' => '#/components/schemas/X', 'nullable' => true],
    'c' => ['type' => 'string', 'enum' => ['a'], 'nullable' => true],
]]);
$t->check(
    'a second pass over every rule changes nothing',
    $big === $to31->invoke(null, ['components' => ['schemas' => ['S' => $big]]])['components']['schemas']['S']
);

$t->finish();
