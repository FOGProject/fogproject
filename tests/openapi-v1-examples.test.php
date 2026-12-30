<?php
/**
 * Every request body of the v1 OpenAPI document has a valid example, and no
 * example or default looks like a secret (Phase 7, plan D4/D5/R8).
 *
 *  (a) each requestBody media type, in a path and in `webhooks`, has a
 *      non-empty `example` or `examples`, with every `required` key of its
 *      schema, that validates against that schema with opis/json-schema;
 *  (d) no example or default in the document holds a `fog_` token, a hex run
 *      of 32 or more characters (the all-zero synthetic signature excepted),
 *      a base64 run of 40 or more, or `Bearer `;
 *  (e) an allow-list of what an example may hold, so that pressing Send on an
 *      example changes nothing: every reference to a record is 2147483647
 *      (the task type and state fields excepted), every task type is
 *      read-only (Hardware Inventory), every boolean is false, every flag is
 *      off, and a create body has no `id` and the Complete `stateID`.
 *
 * A value outside the allow-list fails, so a new task type or a new
 * reference field is refused until someone decides it is safe.
 *
 * opis/json-schema is a require-dev dependency. A missing library FAILS this
 * test; it never skips.
 *
 * Usage: php tests/openapi-v1-examples.test.php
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

// The parsed document is larger than the 128M that PHP allows by default (#3089).
ini_set('memory_limit', '512M');
require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('openapi-v1-examples');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-openapi-v1-examples-test');
}
$t = new FogChecks();

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}
$t->check(
    'opis/json-schema is installed (composer install at the repo root)',
    class_exists('\Opis\JsonSchema\Validator')
);
if (!class_exists('\Opis\JsonSchema\Validator')) {
    $t->finish();
}

$v1 = \FOG\Router\OpenAPI::document(true);

// The document is registered whole, so a media type's schema is reached by a
// pointer and its own #/components/... references resolve.
//
// A request example is validated with request semantics: a property that is
// readOnly is not required in a request (OpenAPI: readOnly + required means
// required in a response only). $req is $v1 with every readOnly property
// removed from its schema's `required`.
$readOnlyOf = function ($def) use ($v1) {
    for ($i = 0; $i < 12 && is_array($def) && isset($def['$ref']); $i++) {
        $def = $v1['components']['schemas'][substr($def['$ref'], strlen('#/components/schemas/'))] ?? [];
    }
    return is_array($def) && !empty($def['readOnly']);
};
$stripRequired = function ($node) use (&$stripRequired, $readOnlyOf) {
    if (!is_array($node)) {
        return $node;
    }
    foreach ($node as $k => $v) {
        $node[$k] = $stripRequired($v);
    }
    if (isset($node['required'], $node['properties']) && is_array($node['required']) && is_array($node['properties'])) {
        $node['required'] = array_values(array_filter(
            $node['required'],
            function ($name) use ($node, $readOnlyOf) {
                return !$readOnlyOf($node['properties'][$name] ?? null);
            }
        ));
    }
    return $node;
};
$req = $stripRequired($v1);
$raw = json_decode(json_encode($req));
$raw->{'$id'} = 'urn:fog:v1-document';
$validator = new \Opis\JsonSchema\Validator();
$validator->setMaxErrors(5);
$validator->resolver()->registerRaw($raw);
$formatter = new \Opis\JsonSchema\Errors\ErrorFormatter();

/**
 * The pointer to a media type's schema, as a fragment.
 */
$pointer = function ($group, $path, $method, $type) {
    return '#/' . $group
        . '/' . rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $path))
        . '/' . $method . '/requestBody/content/'
        . rawurlencode(str_replace('/', '~1', $type)) . '/schema';
};

/**
 * Every `required` key of a schema, through $ref and allOf.
 */
$requiredOf = function ($schema, $depth = 0) use (&$requiredOf, $req) {
    if ($depth > 12 || !is_array($schema)) {
        return [];
    }
    if (isset($schema['$ref'])) {
        $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
        return $requiredOf($req['components']['schemas'][$name] ?? [], $depth + 1);
    }
    $out = (array)($schema['required'] ?? []);
    foreach ((array)($schema['allOf'] ?? []) as $part) {
        $out = array_merge($out, $requiredOf($part, $depth + 1));
    }
    return $out;
};

/**
 * The readOnly properties an example sends, as paths. Walks the schema and
 * the example together, through $ref, allOf, anyOf, oneOf and items.
 */
$readOnlySent = function ($schema, $value, $where = '', $depth = 0) use (&$readOnlySent, $v1) {
    $found = [];
    if ($depth > 12 || !is_array($schema) || !is_array($value)) {
        return $found;
    }
    if (isset($schema['$ref'])) {
        $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
        return $readOnlySent($v1['components']['schemas'][$name] ?? [], $value, $where, $depth + 1);
    }
    $arms = array_merge((array)($schema['allOf'] ?? []), (array)($schema['anyOf'] ?? []), (array)($schema['oneOf'] ?? []));
    foreach ($arms as $arm) {
        $found = array_merge($found, $readOnlySent($arm, $value, $where, $depth + 1));
    }
    if (isset($schema['items']) && array_keys($value) === range(0, count($value) - 1)) {
        foreach ($value as $i => $member) {
            $found = array_merge($found, $readOnlySent($schema['items'], $member, "$where/$i", $depth + 1));
        }
    }
    foreach ((array)($schema['properties'] ?? []) as $prop => $def) {
        if (!array_key_exists($prop, $value)) {
            continue;
        }
        $resolved = $def;
        for ($i = 0; $i < 12 && is_array($resolved) && isset($resolved['$ref']); $i++) {
            $resolved = $v1['components']['schemas'][substr($resolved['$ref'], strlen('#/components/schemas/'))] ?? [];
        }
        if (is_array($resolved) && !empty($resolved['readOnly'])) {
            $found[] = "$where/$prop";
        } else {
            $found = array_merge($found, $readOnlySent($def, $value[$prop], "$where/$prop", $depth + 1));
        }
    }
    return $found;
};

/**
 * Checks one media type. Returns a reason, or '' when it is fine.
 */
$problem = function ($group, $path, $method, $type, $media) use ($validator, $formatter, $pointer, $requiredOf, $readOnlySent) {
    // A create body does not carry `id` (the server assigns it), so the
    // schema's own `required: [id]` is checked against a copy that has one.
    $isCreate = 'post' === $method && 'paths' === $group;
    $examples = [];
    if (isset($media['example'])) {
        $examples[] = $media['example'];
    }
    foreach ((array)($media['examples'] ?? []) as $e) {
        $examples[] = is_array($e) && array_key_exists('value', $e) ? $e['value'] : $e;
    }
    if ([] === $examples) {
        return 'has no example';
    }
    foreach ($examples as $example) {
        if ('' === $example || [] === $example) {
            return 'has an empty example';
        }
        if (is_array($example)) {
            $sent = $readOnlySent($media['schema'] ?? [], $example);
            if ([] !== $sent) {
                return 'sends readOnly ' . implode(',', $sent);
            }
            $required = $requiredOf($media['schema'] ?? []);
            if ($isCreate) {
                $required = array_diff($required, ['id']);
            }
            $missing = array_diff($required, array_keys($example));
            if ([] !== $missing) {
                return 'lacks required ' . implode(',', $missing);
            }
            if ($isCreate && !isset($example['id']) && in_array('id', $requiredOf($media['schema'] ?? []), true)) {
                $example['id'] = 1;
            }
        }
        $result = $validator->validate(
            json_decode(json_encode($example)),
            'urn:fog:v1-document' . $pointer($group, $path, $method, $type)
        );
        if (!$result->isValid()) {
            return 'does not validate: ' . substr(json_encode($formatter->format($result->error(), false)), 0, 240);
        }
    }
    return '';
};

$total = 0;
$bad = [];
foreach (['paths', 'webhooks'] as $group) {
    foreach ($v1[$group] as $path => $item) {
        foreach ($item as $method => $op) {
            if (!is_array($op) || !isset($op['requestBody']['content'])) {
                continue;
            }
            foreach ($op['requestBody']['content'] as $type => $media) {
                $total++;
                $why = $problem($group, $path, $method, $type, $media);
                if ('' !== $why) {
                    $bad[] = strtoupper($method) . " $path $type $why";
                }
            }
        }
    }
}
$t->check('the walk found the request bodies (more than 300)', $total > 300);
$t->check(
    'every requestBody media type has a non-empty example with its required keys that validates'
        . ($bad ? ' (first: ' . $bad[0] . ')' : ''),
    [] === $bad
);

// The checker must be able to say no.
$sample = ['schema' => ['$ref' => '#/components/schemas/Host'], 'example' => ['name' => 'example']];
$t->check('the checker accepts a valid example', '' === $problem('paths', '/host', 'post', 'application/json', $sample));
$t->check(
    'the checker refuses a missing example',
    'has no example' === $problem('paths', '/host', 'post', 'application/json', ['schema' => $sample['schema']])
);
$t->check(
    'the checker refuses an example without a required key',
    0 === strpos($problem('paths', '/host', 'post', 'application/json', ['schema' => $sample['schema'], 'example' => ['description' => 'x']]), 'lacks required')
);
$t->check(
    'the checker refuses an example that sends a readOnly property',
    0 === strpos($problem('paths', '/x', 'post', 'application/json', [
        'schema' => ['type' => 'object', 'properties' => ['hostID' => ['type' => 'integer', 'readOnly' => true]]],
        'example' => ['hostID' => 1]
    ]), 'sends readOnly')
);
$t->check(
    'the checker refuses a readOnly property inside a list member',
    [] !== $readOnlySent(
        ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['a' => ['readOnly' => true]]]],
        [['a' => 1]]
    )
);
$t->check(
    'the checker refuses an example that fails the schema',
    0 === strpos($problem('paths', '/host', 'post', 'application/json', ['schema' => $sample['schema'], 'example' => ['name' => 'a name that is much too long for a host']]), 'does not validate')
);

/**
 * The secret-shape findings of one document: every `example`, `examples` and
 * `default` value, wherever it sits. A key of those names under `properties`
 * is a property name, not a keyword.
 */
$scan = function (array $doc) {
    $found = [];
    $check = function ($value, $where) use (&$check, &$found) {
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $check($v, "$where/$k");
            }
            return;
        }
        if (!is_string($value)) {
            return;
        }
        // The one synthetic value: a signature that is 64 zeros.
        if ('v1=' . str_repeat('0', 64) === $value) {
            return;
        }
        if (false !== stripos($value, 'fog_')) {
            $found[] = "$where fog_";
        }
        if (false !== strpos($value, 'Bearer ')) {
            $found[] = "$where Bearer";
        }
        if (preg_match_all('/[0-9a-fA-F]{32,}/', $value, $m)) {
            foreach ($m[0] as $run) {
                if (trim($run, '0') !== '') {
                    $found[] = "$where hex run";
                }
            }
        }
        if (preg_match_all('/[A-Za-z0-9+\/=_-]{40,}/', $value, $m)) {
            foreach ($m[0] as $run) {
                if (trim($run, '0') !== '') {
                    $found[] = "$where base64 run";
                }
            }
        }
    };
    $walk = function ($node, $where, $parent) use (&$walk, $check) {
        if (!is_array($node)) {
            return;
        }
        foreach ($node as $k => $v) {
            if ('properties' !== $parent && in_array($k, ['example', 'examples', 'default'], true)) {
                $check($v, "$where/$k");
                continue;
            }
            $walk($v, "$where/$k", (string)$k);
        }
    };
    $walk($doc, '', '');
    return $found;
};
$leaks = $scan($v1);
$t->check('no example or default holds a secret shape' . ($leaks ? ' (first: ' . $leaks[0] . ')' : ''), [] === $leaks);
$t->check(
    'the scan reaches the examples (the synthetic signature is the only hex run and is all zeros)',
    [] !== array_filter(
        $v1['webhooks']['task.failed']['post']['parameters'],
        static function ($p) {
            return 'X-FOG-Signature' === $p['name'] && 'v1=' . str_repeat('0', 64) === $p['example'];
        }
    )
);
foreach (
    [
        'a fog_ token' => 'fog_abcdef',
        'a Bearer header' => 'Bearer x',
        'a hex run' => str_repeat('a1', 16),
        'a base64 run' => str_repeat('Ab3/', 11),
    ] as $what => $value
) {
    $t->check(
        "the scan finds $what",
        [] !== $scan(['paths' => ['/x' => ['post' => ['requestBody' => ['content' => ['a/b' => ['example' => ['k' => $value]]]]]]]])
    );
}
$t->check(
    'the scan finds a default',
    [] !== $scan(['components' => ['schemas' => ['S' => ['type' => 'string', 'default' => 'fog_abc']]]])
);
$t->check(
    'the scan ignores a property named example',
    [] === $scan(['components' => ['schemas' => ['S' => ['properties' => ['example' => ['type' => 'string']]]]]])
);

// ---------------------------------------------------------------------------
// Example safety, as an allow-list. A reader who presses Send on an example
// unedited must change nothing. A value that is not on the list fails: a new
// task type, a new reference field or a new flag is refused until it is
// decided here.
// ---------------------------------------------------------------------------

// The only task types an example may name: the ones that only read a host.
$allowedTaskTypes = [\FOG\Items\TaskType::INVENTORY];
// The Complete state (taskStates in commons/schema.php). A row in it never runs.
$completeState = 4;
// The id of a record that cannot exist.
$noRecord = 2147483647;
$taskTypeFields = ['taskTypeID', 'typeID'];
// $flagNames and the ID-name regex below are kept separate from the generator
// on purpose, as an oracle: update both together.
$flagNames = ['default', 'isDefault', 'enabled', 'state', 'isMaster', 'reboot', 'shutdown', 'api', 'isEnabled'];

/**
 * The property names the document's own schemas mark as a reference
 * (x-fog-references) or as a flag (an enum of 0 and 1, as integers or
 * strings). The name rules cannot see these, the schemas can.
 */
$schemaNames = function (array $doc) {
    $refs = [];
    $flags = [];
    $mark = function ($def, $name) use (&$refs, &$flags) {
        if (!is_array($def)) {
            return;
        }
        $arms = array_merge([$def], is_array($def['items'] ?? null) ? [$def['items']] : []);
        foreach (['anyOf', 'oneOf'] as $key) {
            foreach ((array)($def[$key] ?? []) as $arm) {
                $arms[] = $arm;
            }
        }
        foreach ($arms as $arm) {
            if (!is_array($arm)) {
                continue;
            }
            if (isset($arm['x-fog-references'])) {
                $refs[$name] = true;
            }
            $enum = $arm['enum'] ?? null;
            if (is_array($enum) && ([0, 1] === array_values($enum) || ['0', '1'] === array_values($enum))) {
                $flags[$name] = true;
            }
        }
    };
    $walk = function ($node) use (&$walk, $mark) {
        if (!is_array($node)) {
            return;
        }
        foreach ((array)($node['properties'] ?? []) as $name => $def) {
            $mark($def, (string)$name);
        }
        foreach ($node as $v) {
            $walk($v);
        }
    };
    $walk($doc['components']['schemas'] ?? []);
    return [array_keys($refs), array_keys($flags)];
};
list($schemaRefs, $schemaFlags) = $schemaNames($v1);
// The route class names, from the document's own tags (not a hand list): an
// integer named like one is the id of a row of that class.
$classTags = array_values(array_diff(
    array_map('strtolower', array_column($v1['tags'], 'name')),
    ['system', 'webhook', 'webhook-event', 'oauth']
));
$t->check(
    'the schemas mark reference fields (x-fog-references)',
    count($schemaRefs) > 10
);

/**
 * The unsafe values of every request example of a document, in `paths` and in
 * `webhooks`. Returns a list of "where: what".
 */
$unsafe = function (array $doc) use (
    $allowedTaskTypes,
    $completeState,
    $noRecord,
    $taskTypeFields,
    $flagNames,
    $schemaRefs,
    $schemaFlags,
    $classTags
) {
    $found = [];
    $isRef = static function ($k) use ($schemaRefs, $classTags) {
        $lower = strtolower((string)$k);
        return 'id' === $k || 'ids' === $k || in_array($k, $schemaRefs, true)
            || 1 === preg_match('/(ID|Id|IDs|_id|_ids)$/', (string)$k)
            || in_array($lower, $classTags, true)
            || ('s' === substr($lower, -1) && in_array(substr($lower, 0, -1), $classTags, true));
    };
    // A leaf value under a key. A list repeats the key for each member.
    $leaf = function ($k, $v, $where) use (
        &$found,
        $allowedTaskTypes,
        $noRecord,
        $taskTypeFields,
        $flagNames,
        $schemaFlags,
        $isRef
    ) {
        if (true === $v) {
            $found[] = "$where/$k is true";
        }
        if ((in_array($k, $flagNames, true) || in_array($k, $schemaFlags, true))
            && !in_array($v, [false, 0, '0', '', null], true)
        ) {
            $found[] = "$where/$k is " . json_encode($v) . ', a flag that is on';
        }
        if (in_array($k, $taskTypeFields, true)) {
            if (!in_array($v, $allowedTaskTypes, true)) {
                $found[] = "$where/$k is " . json_encode($v) . ', not an allowed task type';
            }
        } elseif ('stateID' !== $k && $isRef($k) && is_int($v) && $noRecord !== $v) {
            $found[] = "$where/$k is $v, not $noRecord";
        }
    };
    $walk = function ($value, $where, $key) use (&$walk, $leaf) {
        if (!is_array($value)) {
            $leaf($key, $value, $where);
            return;
        }
        foreach ($value as $k => $v) {
            if (is_int($k)) {
                // A list member: it answers to the key of the list.
                $walk($v, "$where/$k", $key);
            } else {
                $walk($v, "$where/$k", (string)$k);
            }
        }
    };
    foreach (['paths', 'webhooks'] as $group) {
        foreach (($doc[$group] ?? []) as $path => $item) {
            foreach ($item as $method => $op) {
                if (!is_array($op) || !isset($op['requestBody']['content'])) {
                    continue;
                }
                foreach ($op['requestBody']['content'] as $type => $media) {
                    $examples = isset($media['example']) ? [$media['example']] : [];
                    foreach ((array)($media['examples'] ?? []) as $e) {
                        $examples[] = is_array($e) && array_key_exists('value', $e) ? $e['value'] : $e;
                    }
                    foreach ($examples as $example) {
                        $where = strtoupper($method) . " $path";
                        if ('paths' === $group && 'post' === $method && is_array($example)) {
                            if (array_key_exists('id', $example)) {
                                $found[] = "$where has an id in a create body";
                            }
                            if (array_key_exists('stateID', $example) && $completeState !== $example['stateID']) {
                                $found[] = "$where/stateID is " . json_encode($example['stateID'])
                                    . ', not the Complete state';
                            }
                        }
                        $walk($example, $where, '');
                    }
                }
            }
        }
    }
    return $found;
};
$unsafeFound = $unsafe($v1);
$t->check(
    'every v1 request example is on the allow-list (references, task types, booleans, flags, create id and state)'
        . ($unsafeFound ? ' (first: ' . $unsafeFound[0] . ')' : ''),
    [] === $unsafeFound
);

$post = static function ($example) {
    return ['paths' => ['/x' => ['post' => ['requestBody' => ['content' => ['application/json' => ['example' => $example]]]]]]];
};
$put = static function ($example) {
    return ['paths' => ['/x' => ['put' => ['requestBody' => ['content' => ['application/json' => ['example' => $example]]]]]]];
};

// (a) references
foreach (['ids' => [1], 'hostID' => 1, 'userId' => 1, 'groupIDs' => [5]] as $field => $value) {
    $t->check("the allow-list refuses a reference field $field of a real value", [] !== $unsafe($put([$field => $value])));
}
$t->check('the allow-list refuses a nested id', [] !== $unsafe($put(['rows' => [['id' => 1]]])));
$t->check('the allow-list refuses an id in a create body', [] !== $unsafe($post(['id' => 2147483647])));
$t->check(
    'the allow-list accepts 2147483647 in every reference shape',
    [] === $unsafe($put(['ids' => [2147483647], 'hostID' => 2147483647, 'userId' => 2147483647, 'rows' => [['id' => 2147483647]]]))
);
$odd = null;
foreach ($schemaRefs as $name) {
    if (1 !== preg_match('/(ID|Id|IDs)$/', $name) && 'id' !== $name && 'ids' !== $name) {
        $odd = $name;
        break;
    }
}
if (null !== $odd) {
    $t->check("the allow-list refuses $odd, a reference field only the schema marks", [] !== $unsafe($put([$odd => 1])));
}

// (b) task types
$t->check('the allow-list refuses taskTypeID 1 (Deploy)', [] !== $unsafe($post(['taskTypeID' => 1])));
$t->check('the allow-list refuses typeID 2 (Capture)', [] !== $unsafe($post(['typeID' => 2])));
foreach ([
    'Multicast' => \FOG\Items\TaskType::MULTICAST,
    'Password Reset' => \FOG\Items\TaskType::PASSWORD_RESET,
    'Secure Boot enroll' => \FOG\Items\TaskType::ENROLL_SECUREBOOT,
    'Firmware update' => \FOG\Items\TaskType::FIRMWARE_UPDATE,
    'a type that does not exist' => 999,
] as $what => $id) {
    $t->check("the allow-list refuses the task type $what", [] !== $unsafe($post(['taskTypeID' => $id])));
}
$t->check(
    'the allow-list accepts Hardware Inventory',
    [] === $unsafe($post(['taskTypeID' => \FOG\Items\TaskType::INVENTORY, 'typeID' => \FOG\Items\TaskType::INVENTORY]))
);

// (c) booleans and flags
$t->check('the allow-list refuses a true boolean', [] !== $unsafe($put(['anything' => true])));
$t->check('the allow-list refuses a true boolean in a webhook', [] !== $unsafe([
    'webhooks' => ['w' => ['post' => ['requestBody' => ['content' => ['application/json' => ['example' => ['enabled' => true]]]]]]]
]));
foreach (['default' => 1, 'isDefault' => '1', 'enabled' => 1, 'state' => '1', 'isMaster' => '1', 'reboot' => 1,
    'shutdown' => '1', 'api' => 1, 'isEnabled' => 1] as $field => $value) {
    $t->check("the allow-list refuses the flag $field on", [] !== $unsafe($put([$field => $value])));
}
if ([] !== $schemaFlags) {
    $t->check(
        "the allow-list refuses {$schemaFlags[0]}, a flag only the schema marks, on",
        [] !== $unsafe($put([$schemaFlags[0] => '1']))
    );
}
$t->check(
    'the allow-list accepts every flag off',
    [] === $unsafe($put(['default' => 0, 'isDefault' => '0', 'enabled' => false, 'state' => '0', 'api' => false]))
);

// (f) rules widened in round 5: snake_case ids, a route class name, the
// schema's own default, and the hand-written bodies.
$t->check('the allow-list refuses a snake_case id', [] !== $unsafe($put(['host_id' => 1])));
$t->check('the allow-list refuses a route class name as an id', [] !== $unsafe($put(['storagegroup' => 1])));
$t->check('the allow-list refuses a plural route class name as ids', [] !== $unsafe($put(['users' => [1]])));
$ex = function ($path, $method) use ($v1) {
    $c = $v1['paths'][$path][$method]['requestBody']['content'];
    return reset($c)['example'] ?? null;
};
$cwf = $ex('/snapin/createwithfile', 'post');
$t->check('createwithfile storagegroup is the no-record id', $noRecord === ($cwf['storagegroup'] ?? null));
$t->check('createwithfile packtype is the schema default', 0 === ($cwf['packtype'] ?? null));
$shares = $ex('/system/savedfilter/{id}', 'put')['shares'] ?? [];
$t->check(
    'savedfilter shares users, groups and roles are the no-record id',
    [$noRecord] === ($shares['users'] ?? null) && [$noRecord] === ($shares['groups'] ?? null) && [$noRecord] === ($shares['roles'] ?? null)
);
$t->check('leases import source is example-invalid', 'example-invalid' === ($ex('/network/leases/import', 'post')['source'] ?? null));
$t->check(
    'pxemenuoptions create is hidden from every menu (regMenu 7) and its note says it joins the boot menu',
    7 === ($ex('/pxemenuoptions', 'post')['regMenu'] ?? null)
        && false !== strpos($v1['paths']['/pxemenuoptions']['post']['description'], 'adds it to the boot menu')
);
// An imported menu item with no regMenu shows to every unregistered host.
$imp = $v1['paths']['/pxemenuoptions/import']['post']['requestBody']['content'];
$t->check(
    'pxemenuoptions import rows are hidden from every menu (regMenu 7), JSON and CSV',
    7 === ($imp['application/json']['example']['rows'][0]['regMenu'] ?? null)
        && 1 === preg_match('/^name,description,regMenu\nexample,An example,7\n$/', (string)($imp['text/csv']['example'] ?? ''))
);
$t->check(
    'the user create note says the account can sign in',
    false !== strpos($v1['paths']['/user']['post']['description'], 'can sign in')
);
$idNote = 'The example names no existing record';
foreach ([['/host', 'post'], ['/host/{id}', 'put'], ['/host/{id}', 'patch'], ['/host/join', 'put']] as $p) {
    $t->check("{$p[1]} {$p[0]} carries the set-the-ids note", false !== strpos($v1['paths'][$p[0]][$p[1]]['description'] ?? '', $idNote));
}
foreach ([['/oauth/token', 'post'], ['/unisearch', 'post'], ['/network/leases/import', 'post']] as $p) {
    $t->check("{$p[1]} {$p[0]} has no set-the-ids note", false === strpos($v1['paths'][$p[0]][$p[1]]['description'] ?? '', $idNote));
}

// (e) a create body's stateID
$t->check('the allow-list refuses a create stateID of Queued', [] !== $unsafe($post(['stateID' => 1])));
$t->check('the allow-list accepts the Complete stateID', [] === $unsafe($post(['stateID' => 4])));

$t->finish();
