<?php
/**
 * tests/lib/openapi-contract.php turns OAS 3.0.3 schemas into draft 2020-12
 * and validates a decoded body with opis/json-schema.
 *
 * Hand-built fragments prove each rule, one at a time. Then the real
 * OpenAPI::document() (v1 and unversioned, open and closed) proves that
 * every components schema converts and that opis can compile each one.
 *
 *  - nullable adds "null" to type, and to enum when one exists
 *  - $ref becomes #/$defs/X over the defs map
 *  - annotations (x-*, example, description, ...) are dropped
 *  - a keyword the converter does not know throws
 *  - closeObjects: an extra key fails only when closed; a free-form object
 *    stays open; an allOf composition is closed as a whole
 *  - date-time is a checked format
 *  - an error names the JSON pointer of the failing value
 *
 * The root vendor/ holds opis/json-schema (composer require-dev at the repo
 * root). Without it the test fails when CI is set and skips otherwise.
 *
 * Usage: php tests/openapi-contract-converter.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';
require_once __DIR__ . '/lib/openapi-contract.php';

$validator = openapi_contract_loader();
if (null === $validator) {
    if (getenv('CI')) {
        fwrite(STDERR, "FAIL: opis/json-schema is missing: run composer install at the repo root\n");
        exit(1);
    }
    echo "SKIP openapi-contract-converter: root vendor/ is not installed\n";
    exit(0);
}

FogTestHarness::boot('openapi-contract-converter');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-contract-converter-test');
}
$t = new FogChecks();

/**
 * Problems for a JSON text against an OAS fragment.
 *
 * @param string $json    the body
 * @param array  $oas     the OAS schema
 * @param bool   $close   closeObjects
 * @param array  $schemas components.schemas of a hand-built document
 *
 * @return string[]
 */
function contract_problems($json, array $oas, $close = false, array $schemas = [])
{
    global $validator;
    $defs = openapi_contract_defs(['components' => ['schemas' => $schemas]], $close);
    $open = [];
    return openapi_contract_validate(
        $validator,
        json_decode($json, false),
        openapi_contract_convert($oas, $close, $open),
        $defs
    );
}

/**
 * Whether a conversion throws.
 *
 * @param array $oas the OAS schema
 *
 * @return bool
 */
function contract_throws(array $oas)
{
    $open = [];
    try {
        openapi_contract_convert($oas, false, $open);
    } catch (\InvalidArgumentException $e) {
        return true;
    }
    return false;
}

// nullable
$s = ['type' => 'string', 'nullable' => true];
$t->check('nullable: null passes', [] === contract_problems('null', $s));
$t->check('nullable: a string passes', [] === contract_problems('"a"', $s));
$t->check('nullable: a number fails', [] !== contract_problems('5', $s));
$t->check('not nullable: null fails', [] !== contract_problems('null', ['type' => 'string']));
$t->check(
    'nullable false adds nothing',
    [] !== contract_problems('null', ['type' => 'string', 'nullable' => false])
);

// enum and nullable
$s = ['type' => 'string', 'enum' => ['a', 'b'], 'nullable' => true];
$t->check('enum+nullable: null passes', [] === contract_problems('null', $s));
$t->check('enum+nullable: a member passes', [] === contract_problems('"a"', $s));
$t->check('enum+nullable: a non-member fails', [] !== contract_problems('"c"', $s));
$t->check(
    'enum, not nullable: null fails',
    [] !== contract_problems('null', ['type' => 'string', 'enum' => ['a', 'b']])
);

// $ref
$schemas = ['A' => ['type' => 'integer'], 'B' => ['type' => 'object', 'properties' => ['a' => ['$ref' => '#/components/schemas/A']]]];
$ref = ['$ref' => '#/components/schemas/B'];
$open = [];
$t->check(
    '$ref points at #/$defs/X',
    ['$ref' => '#/$defs/B'] === openapi_contract_convert($ref, false, $open)
);
$t->check('$ref: a good value passes', [] === contract_problems('{"a":1}', $ref, false, $schemas));
$t->check('$ref: a nested bad value fails', [] !== contract_problems('{"a":"x"}', $ref, false, $schemas));
$t->check('a $ref outside components/schemas throws', contract_throws(['$ref' => '#/components/parameters/P']));

// pointer
$p = contract_problems('{"a":"x"}', $ref, false, $schemas);
$t->check('the problem names the JSON pointer', 1 === count($p) && 0 === strpos($p[0], '/a: '));
$p = contract_problems('{"a":{"b":[1,"x"]}}', ['type' => 'object', 'properties' => ['a' => ['type' => 'object', 'properties' => ['b' => ['type' => 'array', 'items' => ['type' => 'integer']]]]]]);
$t->check('a nested pointer is complete', 1 === count($p) && 0 === strpos($p[0], '/a/b/1: '));

// annotations dropped
$open = [];
$c = openapi_contract_convert(
    [
        'type' => 'string', 'description' => 'd', 'title' => 't', 'example' => 'e',
        'deprecated' => true, 'readOnly' => true, 'writeOnly' => true,
        'default' => 'x', 'x-fog-column' => 'c', 'x-other' => 1, 'nullable' => false,
    ],
    false,
    $open
);
$t->check('annotations, x-* and nullable are dropped', ['type' => 'string'] === $c);
$c = openapi_contract_convert(['type' => 'string', 'format' => 'date-time', 'maxLength' => 5], false, $open);
$t->check('format and maxLength are kept', ['type' => 'string', 'format' => 'date-time', 'maxLength' => 5, 'pattern' => OCT_DATETIME_PATTERN] === $c);

// unknown keyword
$t->check('an unknown keyword throws', contract_throws(['type' => 'object', 'patternProperties' => []]));
$t->check('an unknown keyword nested in properties throws', contract_throws(['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'not' => ['type' => 'null']]]]));
$t->check('an unknown keyword in allOf throws', contract_throws(['allOf' => [['multipleOf' => 2]]]));
$t->check('a known schema does not throw', !contract_throws(['type' => 'array', 'items' => ['type' => 'string', 'nullable' => true]]));

// date-time
$s = ['type' => 'string', 'format' => 'date-time'];
$t->check('date-time: an RFC 3339 value passes', [] === contract_problems('"2026-12-12T10:00:00Z"', $s));
$t->check('date-time: an offset value passes', [] === contract_problems('"2026-12-12T10:00:00+02:00"', $s));
$t->check('date-time: a SQL datetime fails', [] !== contract_problems('"2026-12-12 10:00:00"', $s));
$t->check('date-time: a zone-less timestamp fails', [] !== contract_problems('"2026-12-12 10:00:00"', $s));
$t->check('date-time: free text fails', [] !== contract_problems('"yesterday"', $s));
$t->check('date: a date passes', [] === contract_problems('"2026-12-12"', ['type' => 'string', 'format' => 'date']));
$t->check('date: a datetime fails', [] !== contract_problems('"2026-12-12T10:00:00Z"', ['type' => 'string', 'format' => 'date']));

// closeObjects
$obj = ['type' => 'object', 'additionalProperties' => true, 'properties' => ['a' => ['type' => 'integer'], 'n' => ['type' => 'object', 'properties' => ['b' => ['type' => 'integer']]]]];
$t->check('open: an extra key passes', [] === contract_problems('{"a":1,"z":2}', $obj, false));
$t->check('closed: an extra key fails', [] !== contract_problems('{"a":1,"z":2}', $obj, true));
$p = contract_problems('{"a":1,"n":{"b":1,"z":2}}', $obj, true);
$t->check('closed: a nested extra key fails', 1 === count($p) && 0 === strpos($p[0], '/n: '));
$t->check('closed: a documented body passes', [] === contract_problems('{"a":1,"n":{"b":2}}', $obj, true));
$free = ['type' => 'object', 'additionalProperties' => true];
$t->check('closed: a free-form object stays open', [] === contract_problems('{"x":1}', $free, true));
$map = ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];
$t->check('closed: a typed map stays a map', [] === contract_problems('{"x":1}', $map, true) && [] !== contract_problems('{"x":"s"}', $map, true));
$t->check(
    'closed: an array of closed objects checks each item',
    [] !== contract_problems('[{"a":1},{"a":1,"z":1}]', ['type' => 'array', 'items' => $obj], true)
);
$open = [];
$before = json_encode($obj);
$c = openapi_contract_convert($obj, true, $open);
$t->check(
    'closed: the converted object says unevaluatedProperties false and drops additionalProperties true',
    false === $c['unevaluatedProperties'] && !array_key_exists('additionalProperties', $c)
);
$t->check('closed: the input is unchanged', json_encode($obj) === $before);

// allOf composition under closeObjects
$schemas = [
    'P' => ['type' => 'object', 'properties' => ['code' => ['type' => 'string']]],
    'E' => ['allOf' => [['$ref' => '#/components/schemas/P'], ['type' => 'object', 'properties' => ['more' => ['type' => 'integer']]]]],
];
$e = ['$ref' => '#/components/schemas/E'];
$t->check('allOf closed: keys of both members pass', [] === contract_problems('{"code":"c","more":1}', $e, true, $schemas));
$t->check('allOf closed: an unknown key fails', [] !== contract_problems('{"code":"c","z":1}', $e, true, $schemas));
$t->check('allOf closed: a member type is still checked', [] !== contract_problems('{"code":"c","more":"x"}', $e, true, $schemas));
$t->check('P itself stays closed on its own', [] !== contract_problems('{"code":"c","more":1}', ['$ref' => '#/components/schemas/P'], true, $schemas));
$t->check('allOf open: keys of both members pass', [] === contract_problems('{"code":"c","more":1,"z":1}', $e, false, $schemas));
// An object with its own properties AND an allOf $ref sibling.
$schemas['C'] = [
    'type' => 'object',
    'allOf' => [['$ref' => '#/components/schemas/P']],
    'properties' => ['own' => ['type' => 'integer']],
];
$c = ['$ref' => '#/components/schemas/C'];
$t->check('composed object closed: own and sibling keys pass', [] === contract_problems('{"own":1,"code":"c"}', $c, true, $schemas));
$t->check('composed object closed: an extra key fails', [] !== contract_problems('{"own":1,"code":"c","z":1}', $c, true, $schemas));
$t->check('composed object open: an extra key passes', [] === contract_problems('{"own":1,"code":"c","z":1}', $c, false, $schemas));

// anyOf / oneOf branches are members: the parent closes the object (the
// shape of v1 POST /agent/v1/poll, directory_rejoin)
$rj = [
    'type' => 'object',
    'properties' => ['version' => ['type' => 'integer'], 'phase' => ['type' => 'string'], 'reason' => ['type' => 'string']],
    'anyOf' => [
        ['required' => ['phase', 'reason'], 'properties' => ['phase' => ['type' => 'string']]],
        ['required' => ['version', 'phase'], 'properties' => ['phase' => ['type' => 'string']]],
    ],
];
$t->check('anyOf closed: a body matching one branch passes', [] === contract_problems('{"version":2,"phase":"ready"}', $rj, true));
$t->check('anyOf closed: the other branch passes', [] === contract_problems('{"phase":"p","reason":"r"}', $rj, true));
$t->check('anyOf closed: an extra key fails', [] !== contract_problems('{"version":2,"phase":"ready","z":1}', $rj, true));
$t->check('anyOf closed: a body matching no branch fails', [] !== contract_problems('{"phase":"p"}', $rj, true));
$t->check('anyOf open: an extra key passes', [] === contract_problems('{"version":2,"phase":"ready","z":1}', $rj, false));
$ro = ['oneOf' => [
    ['type' => 'object', 'required' => ['a'], 'properties' => ['a' => ['type' => 'integer']]],
    ['type' => 'object', 'required' => ['b'], 'properties' => ['b' => ['type' => 'integer']]],
]];
$t->check('oneOf of objects closed: each branch body passes', [] === contract_problems('{"a":1}', $ro, true) && [] === contract_problems('{"b":1}', $ro, true));
$t->check('oneOf of objects closed: an extra key fails', [] !== contract_problems('{"a":1,"z":1}', $ro, true));
$t->check('oneOf of scalars closed: still works', [] === contract_problems('"s"', ['oneOf' => [['type' => 'string'], ['type' => 'integer']]], true));

// the explicit format assertion is pinned: opis asserts by default, so
// removing the setOption would not turn a format check red
$t->check('the validator asserts formats (allowFormats reads true)', true === $validator->parser()->option('allowFormats'));

// nullable beside a $ref, inside an allOf, or with no type becomes anyOf
$open = [];
$conv = openapi_contract_convert(['$ref' => '#/components/schemas/P', 'nullable' => true], false, $open);
$t->check(
    'nullable beside $ref is anyOf [ref, null]',
    ['anyOf' => [['$ref' => '#/$defs/P'], ['type' => 'null']]] === $conv
);
$nr = ['$ref' => '#/components/schemas/P', 'nullable' => true];
$t->check('nullable $ref: null passes', [] === contract_problems('null', $nr, false, $schemas));
$t->check('nullable $ref: the object passes', [] === contract_problems('{"code":"c"}', $nr, false, $schemas));
$t->check('nullable $ref: a wrong type fails', [] !== contract_problems('5', $nr, false, $schemas));
$nm = ['allOf' => [['type' => 'object', 'nullable' => true, 'properties' => ['a' => ['type' => 'integer']]]]];
$conv = openapi_contract_convert($nm, false, $open);
$t->check(
    'nullable inside allOf is anyOf [schema, null]',
    isset($conv['allOf'][0]['anyOf']) && ['type' => 'null'] === $conv['allOf'][0]['anyOf'][1]
);
$t->check('nullable inside allOf: the object passes', [] === contract_problems('{"a":1}', $nm, false, $schemas));
$t->check(
    'nullable with allOf beside it is anyOf',
    isset(openapi_contract_convert(['allOf' => [['$ref' => '#/components/schemas/P']], 'nullable' => true], false, $open)['anyOf'])
);
$t->check(
    'plain nullable keeps the type array',
    ['type' => ['string', 'null']] === openapi_contract_convert(['type' => 'string', 'nullable' => true], false, $open)
);
$t->check(
    'closed + nullable $ref: null passes, a bad key fails',
    [] === contract_problems('null', $nr, true, $schemas) && [] !== contract_problems('{"code":"c","z":1}', $nr, true, $schemas)
);

// R2: nullable with a type AND an allOf / oneOf / anyOf takes the anyOf form
$nt = ['type' => 'object', 'nullable' => true, 'allOf' => [['$ref' => '#/components/schemas/P']]];
$t->check('nullable type+allOf: null passes', [] === contract_problems('null', $nt, false, $schemas));
$t->check('nullable type+allOf: the object passes', [] === contract_problems('{"code":"c"}', $nt, false, $schemas));
$t->check('nullable type+allOf: a non-object fails', [] !== contract_problems('5', $nt, false, $schemas) && [] !== contract_problems('"s"', $nt, false, $schemas));
$t->check('nullable type+allOf: is anyOf', isset(openapi_contract_convert($nt, false, $open)['anyOf']));
$no = ['type' => 'string', 'nullable' => true, 'oneOf' => [['type' => 'string', 'maxLength' => 3]]];
$t->check('nullable type+oneOf: is anyOf, null passes', isset(openapi_contract_convert($no, false, $open)['anyOf']) && [] === contract_problems('null', $no));
$t->check('nullable type+$ref: null passes, a non-object fails', [] === contract_problems('null', ['type' => 'object', '$ref' => '#/components/schemas/P', 'nullable' => true], false, $schemas) && [] !== contract_problems('5', ['type' => 'object', '$ref' => '#/components/schemas/P', 'nullable' => true], false, $schemas));

// R1: a date-time carries a zone. Opis alone accepts the zone-less T form.
$s = ['type' => 'string', 'format' => 'date-time', 'nullable' => true];
$t->check('date-time: the converter adds the zone pattern', OCT_DATETIME_PATTERN === openapi_contract_convert($s, false, $open)['pattern']);
$t->check('date-time: Z passes', [] === contract_problems('"2026-12-12T10:00:00Z"', $s));
$t->check('date-time: fractional seconds and an offset pass', [] === contract_problems('"2026-12-12T10:00:00.123+02:00"', $s));
$t->check('date-time: the T form with no zone fails', [] !== contract_problems('"2026-12-12T10:00:00"', $s));
$t->check('date-time: the SQL space form fails', [] !== contract_problems('"2026-12-12 10:00:00"', $s));
$t->check('date-time: null still passes', [] === contract_problems('null', $s));
$both = openapi_contract_convert(['type' => 'string', 'format' => 'date-time', 'pattern' => '^2'], false, $open);
$t->check('date-time: an existing pattern is kept beside the zone pattern', '^2' === $both['pattern'] && OCT_DATETIME_PATTERN === $both['allOf'][0]['pattern']);

// R3: 2000 validations do not grow memory
$mdefs = ['A' => ['type' => 'object', 'properties' => ['n' => ['type' => 'integer'], 's' => ['type' => 'string', 'format' => 'date-time']]]];
$mid = openapi_contract_register($validator, $mdefs);
openapi_contract_validate($validator, json_decode('{"n":1}', false), ['$ref' => '#/$defs/A'], $mid);
gc_collect_cycles();
$mem = memory_get_usage();
$wrong = 0;
for ($i = 0; $i < 2000; $i++) {
    // Half by a bare $ref, half by an inline schema.
    $schema = 0 === $i % 2 ? ['$ref' => '#/$defs/A'] : ['type' => 'array', 'items' => ['$ref' => '#/$defs/A']];
    $body = 0 === $i % 2 ? '{"n":' . $i . '}' : '[{"n":' . $i . '}]';
    $wrong += count(openapi_contract_validate($validator, json_decode($body, false), $schema, $mid));
}
gc_collect_cycles();
$grew = memory_get_usage() - $mem;
$t->check('2000 validations all pass', 0 === $wrong);
$t->check('2000 validations grow memory under 2 MB (grew ' . round($grew / 1048576, 2) . ' MB)', $grew < 2 * 1048576);
$t->check('the same map registers to the same id', $mid === openapi_contract_register($validator, $mdefs));

// the version in the document decides the rules
$d30 = ['openapi' => '3.0.3', 'components' => ['schemas' => ['N' => ['type' => 'string', 'nullable' => true, 'x-a' => 1, 'description' => 'd']]]];
$d31 = ['openapi' => '3.1.0', 'components' => ['schemas' => [
    'N' => ['type' => ['string', 'null'], 'description' => 'd', 'x-a' => 1, 'const' => 'k'],
    'R' => ['type' => 'object', 'properties' => ['n' => ['$ref' => '#/components/schemas/N']], 'additionalProperties' => true],
    'U' => ['type' => 'object', 'nullable' => true],
]]];
$t->check('3.0: nullable and annotations convert', ['type' => ['string', 'null']] === openapi_contract_defs($d30)['N']);
$defs31 = openapi_contract_defs($d31);
$t->check('3.1: a schema is left as written', ['type' => ['string', 'null'], 'description' => 'd', 'x-a' => 1, 'const' => 'k'] === $defs31['N']);
$t->check('3.1: the $ref is rewritten', ['$ref' => '#/$defs/N'] === $defs31['R']['properties']['n']);
$t->check('3.1: a 3.0 nullable is not converted', ['type' => 'object', 'nullable' => true] === $defs31['U']);
$t->check('3.1: a keyword unknown to 3.0 does not throw', 'k' === $defs31['N']['const']);
$t->check(
    '3.1: the value is checked as JSON Schema',
    [] === openapi_contract_validate($validator, 'k', ['$ref' => '#/$defs/N'], $defs31)
        && [] !== openapi_contract_validate($validator, 'j', ['$ref' => '#/$defs/N'], $defs31)
        && [] === openapi_contract_validate($validator, json_decode('{"n":"k"}', false), ['$ref' => '#/$defs/R'], $defs31)
);
$closed31 = openapi_contract_defs($d31, true);
$t->check(
    '3.1 closed: an extra key fails',
    [] !== openapi_contract_validate($validator, json_decode('{"n":"k","z":1}', false), ['$ref' => '#/$defs/R'], $closed31)
);
$threw = false;
try {
    openapi_contract_defs(['openapi' => '2.0']);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
$t->check('an unsupported openapi version throws', $threw);
$threw = false;
try {
    openapi_contract_defs(['openapi' => '3.0.3', 'components' => ['schemas' => ['X' => ['const' => 1]]]]);
} catch (\InvalidArgumentException $e) {
    $threw = true;
}
$t->check('3.0 document: an unknown keyword in a component throws', $threw);

// the real document
foreach ([true, false] as $v1) {
    $label = $v1 ? 'v1' : 'unversioned';
    $doc = \FOG\Router\OpenAPI::document($v1);
    $names = array_keys($doc['components']['schemas']);
    foreach ([false, true] as $close) {
        $mode = $label . ($close ? ' closed' : ' open');
        $err = '';
        try {
            $defs = openapi_contract_defs($doc, $close);
        } catch (\Throwable $e) {
            $err = $e->getMessage();
            $defs = [];
        }
        $t->check($mode . ': every components schema converts (' . $err . ')', '' === $err && count($defs) >= count($names));
        // Every $ref the conversion wrote names a def that exists.
        preg_match_all('/"\$ref":"#\\\\\/\$defs\\\\\/([^"]+)"/', json_encode($defs), $m);
        $missing = array_diff(array_unique($m[1]), array_keys($defs));
        $t->check($mode . ': every $ref names a def (' . implode(',', $missing) . ')', [] === $missing);
        // Opis compiles each def: a stub value is judged, never a crash.
        $bad = [];
        $id = openapi_contract_register($validator, $defs);
        foreach ($names as $name) {
            try {
                openapi_contract_validate($validator, new \stdClass(), ['$ref' => '#/$defs/' . $name], $id);
            } catch (\Throwable $e) {
                $bad[] = $name . ': ' . $e->getMessage();
            }
        }
        $t->check($mode . ': opis compiles every schema (' . implode('; ', array_slice($bad, 0, 3)) . ')', [] === $bad);
    }
    $defs = openapi_contract_defs($doc, true);
    $problem = ['$ref' => '#/$defs/Problem'];
    $ok = '{"type":"u","title":"t","status":404,"code":"host.not_found","instance":"urn:fog:request:1","detail":null}';
    $t->check($mode . ': a real Problem body passes closed', [] === openapi_contract_validate($validator, json_decode($ok, false), $problem, $defs));
    // ADR 0049: Problem stays open. A route adds members such as valid.
    $ext = substr($ok, 0, -1) . ',"valid":false,"conflicts":[]}';
    $t->check(
        $mode . ': a Problem with an extension member passes while closed',
        [] === openapi_contract_validate($validator, json_decode($ext, false), $problem, $defs)
    );
    $t->check(
        $mode . ': an Error (allOf Problem) with an extension member passes while closed',
        [] === openapi_contract_validate($validator, json_decode($ext, false), ['$ref' => '#/$defs/Error'], $defs)
    );
    $t->check(
        $mode . ': a Problem still checks the type of a member it names',
        [] !== openapi_contract_validate($validator, json_decode(str_replace('404', '"x"', $ok), false), $problem, $defs)
    );
    // Any other schema that names properties is closed.
    $t->check(
        $mode . ': an extra key fails on a closed entity (Host)',
        [] !== openapi_contract_validate($validator, json_decode('{"name":"h","zzzUnknown":1}', false), ['$ref' => '#/$defs/Host'], $defs)
            && [] === openapi_contract_validate($validator, json_decode('{"name":"h"}', false), ['$ref' => '#/$defs/Host'], $defs)
    );
    $t->check(
        $mode . ': the same key passes on an open entity (Host)',
        [] === openapi_contract_validate($validator, json_decode('{"name":"h","zzzUnknown":1}', false), ['$ref' => '#/$defs/Host'], openapi_contract_defs($doc, false))
    );
    $t->check(
        $mode . ': a Problem missing a required key fails',
        [] !== openapi_contract_validate($validator, json_decode('{"type":"u"}', false), $problem, $defs)
    );
    $odefs = openapi_contract_defs($doc, false);
    $t->check(
        $mode . ': the same extra key passes open',
        [] === openapi_contract_validate($validator, json_decode(substr($ok, 0, -1) . ',"z":1}', false), $problem, $odefs)
    );
}

// v1 date columns: a nullable date-time, checked.
$doc = \FOG\Router\OpenAPI::document(true);
$defs = openapi_contract_defs($doc, true);
$deployed = $doc['components']['schemas']['Host']['properties']['deployed'];
$open = [];
$conv = openapi_contract_convert($deployed, true, $open);
$t->check('v1 host.deployed accepts null', [] === openapi_contract_validate($validator, null, $conv, $defs));
$t->check('v1 host.deployed accepts a date-time', [] === openapi_contract_validate($validator, '2026-12-12T00:00:00Z', $conv, $defs));
$t->check('v1 host.deployed refuses a SQL datetime', [] !== openapi_contract_validate($validator, '2026-12-12 00:00:00', $conv, $defs));

// Unversioned multicast session: a single GET of a session with no image sends
// an Image with every field null. It has to fit the null-id arm of
// MulticastSession.image and no other arm (a oneOf fails on two matches).
$doc = \FOG\Router\OpenAPI::document(false);
$defs = openapi_contract_defs($doc, false);
$arms = $doc['components']['schemas']['Multicastsession']['properties']['image']['oneOf'];
$allNull = array_fill_keys(array_keys($doc['components']['schemas']['Image']['properties']), null);
$fits = [];
foreach ($arms as $i => $arm) {
    $open = [];
    $fits[$i] = [] === openapi_contract_validate($validator, json_decode(json_encode($allNull), false), openapi_contract_convert($arm, false, $open), $defs);
}
$t->check('the unversioned image has 3 arms: an id string, the Image, the null-id object', 3 === count($arms) && isset($arms[1]['$ref']) && isset($arms[2]['properties']['id']));
$t->check('an all-null Image fits exactly one arm of MulticastSession.image, the null-id one', [false, false, true] === $fits);
$open = [];
$t->check('an all-null Image validates against the whole image schema', [] === openapi_contract_validate($validator, json_decode(json_encode($allNull), false), openapi_contract_convert($doc['components']['schemas']['Multicastsession']['properties']['image'], false, $open), $defs));

$t->finish();
