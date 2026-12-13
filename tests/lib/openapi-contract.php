<?php
/**
 * Turns the OpenAPI document's schemas into JSON Schema draft 2020-12 and
 * validates a decoded response body against one, with opis/json-schema.
 *
 * Why a library: a validator written beside the generator shares the
 * generator's assumptions, and would turn green on the wrong answer. This
 * is the independent check (plan D1). The in-repo bin/lib/openapi-
 * conformance-lib.php is the live-server tool and is not used here.
 *
 * Plain functions, no classes, for the reason bin/lib/openapi-conformance-
 * lib.php gives: tests/all-classes-load.test.php autoloads every class in a
 * tracked .php outside vendor/ and tests/ and a class here is never needed.
 *
 * OAS 3.0.3 is not JSON Schema. The converter changes only what differs:
 *
 *  - `nullable: true` adds "null" to `type`, and to `enum` when one exists.
 *    Beside a `$ref`, beside an `allOf`, inside an `allOf`, or with no
 *    `type`, adding "null" to `type` does not work, so the schema becomes
 *    `anyOf: [{the schema}, {type: "null"}]`.
 *  - `$ref: #/components/schemas/X` becomes `$ref: #/$defs/X`. The defs map
 *    is built from the whole document by openapi_contract_defs().
 *  - Annotations are dropped: `x-*`, example, description, title,
 *    deprecated, readOnly, writeOnly, default. `format` is kept, and
 *    opis checks date-time and date.
 *  - Any other keyword THROWS. A keyword the generator starts to emit
 *    must not pass unchecked (fail closed).
 *
 * A document with `openapi: 3.1.x` is already JSON Schema. It skips every 3.0
 * rule above (nullable, annotations, the unknown-keyword throw) and gets
 * only the `$ref` rewrite, plus closing when asked. A fragment given to
 * openapi_contract_convert() directly says so with $v31.
 *
 * $closeObjects (plan D3): the document keeps `additionalProperties: true`
 * on entity schemas on purpose (OpenAPI.php, plugin fields). The test closes
 * them. Every object schema that names `properties` gets
 * `unevaluatedProperties: false`, and a literal `additionalProperties: true`
 * beside it is removed (it would mark every key as evaluated). Not
 * `additionalProperties: false`: it does not see the properties of an
 * `allOf` or `$ref` sibling, so it rejects a valid composed body. A
 * free-form object with no `properties` is left alone. An `allOf` member
 * stays open at the top (a `$ref` member points at `X__open`), because
 * `unevaluatedProperties` inside a member does not see its siblings.
 *
 * The validator asserts `format` (date-time, date): draft 2020-12 treats it
 * as an annotation by default, so openapi_contract_loader() turns it on.
 *
 * Many calls: openapi_contract_register() the defs once and pass the id to
 * openapi_contract_validate(). Opis keeps every schema it parses, so the
 * defs and each distinct call schema are registered once, by content.
 *
 * A value to validate is the result of json_decode($body, false): objects
 * as stdClass, not as arrays. An empty `{}` and an empty `[]` differ only
 * that way.
 *
 * PHP version 7.4+
 *
 * @category Tools
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Keywords converted or passed on. Anything else throws.
 */
const OCT_KEEP = [
    'additionalProperties', 'allOf', 'anyOf', 'enum', 'format', 'items',
    'maxItems', 'maxLength', 'maximum', 'minItems', 'minLength', 'minimum',
    'oneOf', 'pattern', 'properties', 'required', 'type', 'uniqueItems',
];

/**
 * Keywords that are annotations only. They are dropped.
 */
const OCT_DROP = [
    'default', 'deprecated', 'description', 'example', 'readOnly', 'title',
    'writeOnly',
];

/**
 * Schemas that stay open when objects are closed: Problem (ADR 0049: a route
 * adds members such as valid, conflicts, splits) and Error, which is
 * `allOf [Problem]`. An allOf that names one of them stays open too.
 */
const OCT_OPEN = ['Problem', 'Error'];

/**
 * What a date-time must look like. Opis checks `format: date-time` but
 * accepts a "T" timestamp with no zone, so the converter adds this pattern.
 */
const OCT_DATETIME_PATTERN = '^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$';

/**
 * Load opis/json-schema from the ROOT vendor/ and make a validator.
 *
 * @return object|null a \Opis\JsonSchema\Validator, or null when the root
 *                     vendor/ is absent. A caller fails on null when
 *                     getenv('CI') is set and skips otherwise.
 */
function openapi_contract_loader()
{
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (!is_readable($autoload)) {
        return null;
    }
    require_once $autoload;
    if (!class_exists('\Opis\JsonSchema\Validator')) {
        return null;
    }
    $validator = new \Opis\JsonSchema\Validator();
    $validator->setMaxErrors(50);
    // Format is an annotation in 2020-12. A zone-less timestamp must fail.
    $validator->parser()->setOption('allowFormats', true);
    return $validator;
}

/**
 * Convert one OAS 3.0.3 schema into a draft 2020-12 schema, as arrays.
 *
 * @param array $schema       the OAS schema
 * @param bool  $closeObjects see the file header
 * @param array $openRefs     by reference: names of $ref targets that a
 *                            closed allOf member needs as X__open
 * @param bool  $member       true for an allOf, anyOf or oneOf member: do not
 *                            close its top
 * @param bool  $v31          true for a 3.1 schema: only rewrite the $ref
 *
 * @throws InvalidArgumentException on a keyword that is not known
 *
 * @return array
 */
function openapi_contract_convert(
    array $schema,
    $closeObjects = false,
    array &$openRefs = [],
    $member = false,
    $v31 = false
) {
    $out = [];
    foreach ($schema as $key => $value) {
        if (!$v31) {
            if (0 === strpos((string)$key, 'x-') || in_array($key, OCT_DROP, true)) {
                continue;
            }
            if ('nullable' === $key) {
                continue;
            }
        }
        if ('$ref' === $key) {
            $prefix = '#/components/schemas/';
            if (0 !== strpos((string)$value, $prefix)) {
                throw new \InvalidArgumentException('unsupported $ref ' . $value);
            }
            $name = substr($value, strlen($prefix));
            if ($member && $closeObjects) {
                $openRefs[$name] = true;
                $name .= '__open';
            }
            $out['$ref'] = '#/$defs/' . $name;
            continue;
        }
        if (!$v31 && !in_array($key, OCT_KEEP, true)) {
            throw new \InvalidArgumentException('unknown OAS keyword ' . $key);
        }
        switch ($key) {
            case 'properties':
                $out[$key] = [];
                foreach ($value as $name => $sub) {
                    $out[$key][$name] = openapi_contract_convert($sub, $closeObjects, $openRefs, false, $v31);
                }
                break;
            case 'items':
            case 'additionalProperties':
                $out[$key] = is_array($value)
                    ? openapi_contract_convert($value, $closeObjects, $openRefs, false, $v31)
                    : $value;
                break;
            case 'allOf':
            case 'anyOf':
            case 'oneOf':
                // A branch is a member like an allOf member: its top stays
                // open, and the parent's unevaluatedProperties closes the
                // object. A closed branch would reject the parent's own
                // properties (v1 POST /agent/v1/poll, directory_rejoin).
                $out[$key] = [];
                foreach ($value as $sub) {
                    $out[$key][] = openapi_contract_convert($sub, $closeObjects, $openRefs, true, $v31);
                }
                break;
            default:
                $out[$key] = $v31 ? openapi_contract_refs($value) : $value;
        }
    }
    // Problem, and an allOf that names it, stays open (ADR 0049).
    $problemMember = false;
    foreach ((array)($schema['allOf'] ?? []) as $sub) {
        $ref = (string)($sub['$ref'] ?? '');
        if (in_array(substr($ref, strlen('#/components/schemas/')), OCT_OPEN, true)) {
            $problemMember = true;
        }
    }
    if ($closeObjects && !$member && !$problemMember
        && (isset($out['allOf']) || isset($out['anyOf']) || isset($out['oneOf']) || isset($out['properties']))
    ) {
        $out['unevaluatedProperties'] = false;
        // A literal `true` marks every key as evaluated and defeats the close.
        if (true === ($out['additionalProperties'] ?? null)) {
            unset($out['additionalProperties']);
        }
    }
    // A date-time must carry a zone. Opis accepts "2026-12-12T10:00:00".
    if (!$v31 && 'date-time' === ($out['format'] ?? null)) {
        if (isset($out['pattern'])) {
            $out['allOf'][] = ['pattern' => OCT_DATETIME_PATTERN];
        } else {
            $out['pattern'] = OCT_DATETIME_PATTERN;
        }
    }
    if ($v31 || empty($schema['nullable'])) {
        return $out;
    }
    if (isset($out['type']) && !$member
        && !isset($out['$ref']) && !isset($out['allOf'])
        && !isset($out['oneOf']) && !isset($out['anyOf'])
    ) {
        $types = (array)$out['type'];
        if (!in_array('null', $types, true)) {
            $types[] = 'null';
        }
        $out['type'] = count($types) > 1 ? $types : $types[0];
        if (isset($out['enum']) && !in_array(null, $out['enum'], true)) {
            $out['enum'][] = null;
        }
        return $out;
    }
    return ['anyOf' => [$out, ['type' => 'null']]];
}

/**
 * Rewrite every `$ref: #/components/schemas/X` inside a value, for 3.1.
 *
 * @param mixed $value any JSON value as arrays
 *
 * @return mixed
 */
function openapi_contract_refs($value)
{
    if (!is_array($value)) {
        return $value;
    }
    $out = [];
    foreach ($value as $key => $sub) {
        $prefix = '#/components/schemas/';
        if ('$ref' === $key && is_string($sub) && 0 === strpos($sub, $prefix)) {
            $out[$key] = '#/$defs/' . substr($sub, strlen($prefix));
        } else {
            $out[$key] = openapi_contract_refs($sub);
        }
    }
    return $out;
}

/**
 * Convert every components schema of a document into one defs map.
 *
 * With $closeObjects, an `X__open` entry is added for each schema that an
 * allOf names, converted as a member (top not closed).
 *
 * @param array $document     the result of OpenAPI::document()
 * @param bool  $closeObjects see the file header
 *
 * @return array name => draft 2020-12 schema
 */
function openapi_contract_defs(array $document, $closeObjects = false)
{
    $source = $document['components']['schemas'] ?? [];
    $version = (string)($document['openapi'] ?? '3.0.3');
    if (0 !== strpos($version, '3.0.') && 0 !== strpos($version, '3.1.')) {
        throw new \InvalidArgumentException('unsupported openapi version ' . $version);
    }
    $v31 = 0 === strpos($version, '3.1.');
    $openRefs = [];
    $defs = [];
    foreach ($source as $name => $schema) {
        $defs[$name] = openapi_contract_convert(
            $schema,
            $closeObjects && !in_array($name, OCT_OPEN, true),
            $openRefs,
            false,
            $v31
        );
    }
    // An open variant may itself name another open variant: loop to rest.
    $done = [];
    while ($closeObjects && count(array_diff_key($openRefs, $done))) {
        foreach (array_diff_key($openRefs, $done) as $name => $unused) {
            $done[$name] = true;
            if (isset($source[$name])) {
                $defs[$name . '__open'] = openapi_contract_convert(
                    $source[$name],
                    true,
                    $openRefs,
                    true,
                    $v31
                );
            }
        }
    }
    return $defs;
}

/**
 * Turn a converted schema (arrays) into the objects opis reads.
 *
 * Only a schema position needs care: `properties` and $defs are maps of
 * schemas and must stay objects when empty. The rest is plain JSON.
 *
 * @param mixed $schema an array schema, or a boolean schema
 *
 * @return mixed
 */
function openapi_contract_object($schema)
{
    if (!is_array($schema)) {
        return $schema;
    }
    $out = new \stdClass();
    foreach ($schema as $key => $value) {
        if ('properties' === $key || '$defs' === $key) {
            $map = new \stdClass();
            foreach ($value as $name => $sub) {
                $map->{$name} = openapi_contract_object($sub);
            }
            $out->{$key} = $map;
        } elseif (in_array($key, ['items', 'additionalProperties', 'unevaluatedProperties'], true)) {
            $out->{$key} = openapi_contract_object($value);
        } elseif (in_array($key, ['allOf', 'anyOf', 'oneOf'], true)) {
            $out->{$key} = array_map('openapi_contract_object', $value);
        } else {
            $out->{$key} = json_decode(json_encode($value), false);
        }
    }
    return $out;
}

/**
 * Validate a decoded value against a converted schema.
 *
 * @param object $validator the opis Validator from openapi_contract_loader()
 * @param mixed  $value     json_decode($body, false)
 * @param array  $schema    a converted schema (arrays)
 * @param array|string $defs the map from openapi_contract_defs(), or the id
 *                           that openapi_contract_register() returned (a
 *                           loop of many calls registers once and passes
 *                           the id)
 *
 * @return string[] one "<json pointer>: <message>" per problem, empty = valid
 */
function openapi_contract_validate($validator, $value, array $schema, $defs)
{
    $id = is_string($defs) ? $defs : openapi_contract_register($validator, $defs);
    $anchored = openapi_contract_anchor($schema, $id);
    if (1 === count($anchored) && isset($anchored['$ref'])) {
        // A bare $ref is validated by its uri: opis parses nothing new.
        $target = $anchored['$ref'];
    } else {
        // Any other schema registers once by content, for the same reason:
        // a schema parsed per call stays in opis for good.
        static $seen = [];
        $target = 'urn:fog:contract-call:' . md5(json_encode($anchored));
        $key = spl_object_hash($validator) . '|' . $target;
        if (!isset($seen[$key])) {
            $doc = openapi_contract_object($anchored);
            $doc->{'$id'} = $target;
            $validator->resolver()->registerRaw($doc);
            $seen[$key] = true;
        }
    }
    $result = $validator->validate($value, $target);
    if ($result->isValid()) {
        return [];
    }
    $problems = [];
    openapi_contract_leaves($result->error(), $problems);
    return array_values(array_unique($problems));
}

/**
 * Register a defs map with the validator once, under a fixed $id.
 *
 * Opis keeps every schema it parses, so parsing the defs again on each call
 * leaks about 0.11 MB per call. The id is a hash of the map, so the same map
 * registers once per validator.
 *
 * @param object $validator the opis Validator
 * @param array  $defs      the map from openapi_contract_defs()
 *
 * @return string the $id to give openapi_contract_validate()
 */
function openapi_contract_register($validator, array $defs)
{
    static $done = [];
    $id = 'urn:fog:contract:' . md5(json_encode($defs));
    $key = spl_object_hash($validator) . '|' . $id;
    if (!isset($done[$key])) {
        $doc = openapi_contract_object(['$defs' => $defs]);
        $doc->{'$id'} = $id;
        $validator->resolver()->registerRaw($doc);
        $done[$key] = true;
    }
    return $id;
}

/**
 * Point every `#/$defs/X` in a converted schema at the registered document.
 *
 * @param mixed  $schema a converted schema (arrays)
 * @param string $id     the id from openapi_contract_register()
 *
 * @return mixed
 */
function openapi_contract_anchor($schema, $id)
{
    if (!is_array($schema)) {
        return $schema;
    }
    $out = [];
    foreach ($schema as $key => $value) {
        if ('$ref' === $key && is_string($value) && 0 === strpos($value, '#/$defs/')) {
            $out[$key] = $id . $value;
        } else {
            $out[$key] = openapi_contract_anchor($value, $id);
        }
    }
    return $out;
}

/**
 * Collect the leaf errors of an opis error tree.
 *
 * @param object   $error    a \Opis\JsonSchema\Errors\ValidationError
 * @param string[] $problems by reference
 *
 * @return void
 */
function openapi_contract_leaves($error, array &$problems)
{
    $subs = $error->subErrors();
    if (!count($subs)) {
        $path = $error->data()->fullPath();
        $problems[] = '/' . implode('/', array_map(
            function ($part) {
                return str_replace(['~', '/'], ['~0', '~1'], (string)$part);
            },
            $path
        )) . ': ' . (new \Opis\JsonSchema\Errors\ErrorFormatter())->formatErrorMessage($error);
        return;
    }
    foreach ($subs as $sub) {
        openapi_contract_leaves($sub, $problems);
    }
}
