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
 *      a base64 run of 40 or more, or `Bearer `.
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
$raw = json_decode(json_encode($v1));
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
$requiredOf = function ($schema, $depth = 0) use (&$requiredOf, $v1) {
    if ($depth > 12 || !is_array($schema)) {
        return [];
    }
    if (isset($schema['$ref'])) {
        $name = substr((string)$schema['$ref'], strlen('#/components/schemas/'));
        return $requiredOf($v1['components']['schemas'][$name] ?? [], $depth + 1);
    }
    $out = (array)($schema['required'] ?? []);
    foreach ((array)($schema['allOf'] ?? []) as $part) {
        $out = array_merge($out, $requiredOf($part, $depth + 1));
    }
    return $out;
};

/**
 * Checks one media type. Returns a reason, or '' when it is fine.
 */
$problem = function ($group, $path, $method, $type, $media) use ($validator, $formatter, $pointer, $requiredOf) {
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
            $missing = array_diff($requiredOf($media['schema'] ?? []), array_keys($example));
            if ([] !== $missing) {
                return 'lacks required ' . implode(',', $missing);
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

$t->finish();
