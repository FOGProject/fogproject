<?php
/**
 * The names of the v2 OpenAPI document, which SDK generators build types and
 * methods from (ADR 0050, "Operation and schema names").
 *
 *  - A noun comes from the path segment. A plugin class starts with Ext.
 *  - An operationId is <Noun>_<Action>, and no two operations share one. The
 *    core ones are pinned, so a rename is a visible change.
 *  - No two classes share a schema name, and every $ref resolves.
 *  - Every body and every enum is a named component.
 *  - ProblemCode holds the codes of the registry.
 *  - No vendor extension but x-fog-*.
 *  - info.x-fog-version and each tag description are there.
 *  - The document is valid OAS 3.1.
 *
 * Usage: php tests/openapi-v2-names.test.php [--write]
 * --write rewrites tests/fixtures/api-v2-operations.txt.
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

use FOG\Router\ProblemCode;
use FOG\Router\Route;
use FOG\Router\V2Name;
use FOG\Router\V2Routes;

FogTestHarness::boot('openapi-v2-names');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-v2-names-test');
}
$t = new FogChecks();
\FOG\Base\FOGBase::$httpproto = 'https';
\FOG\Base\FOGBase::$httphost = 'fog.example.invalid';

// ---- the nouns.
$samples = [
    'hosts' => 'Host',
    'mac-address-associations' => 'MacAddressAssociation',
    'inventories' => 'Inventory',
    'software-statuses' => 'SoftwareStatus',
    'hardware-manufacturer-aliases' => 'HardwareManufacturerAlias',
    'software' => 'Software',
    'history-entries' => 'HistoryEntry',
    'host-directories' => 'HostDirectory',
    'ouis' => 'Oui',
    'pxe-menu-options' => 'PxeMenuOption',
    'operating-systems' => 'OperatingSystem',
    'webhooks' => 'Webhook',
    'image-generations' => 'ImageGeneration',
    'host-fact-states' => 'HostFactState',
    // A plugin class can have these.
    'mac-addresses' => 'MacAddress',
    'box-links' => 'BoxLink',
    'boxes' => 'Box',
    'location-status' => 'LocationStatus',
];
foreach ($samples as $segment => $noun) {
    $got = V2Name::noun($segment);
    $t->check("$segment is $noun, got $got", $noun === $got);
}

// ---- plugin classes, registered before the document is built.
eval(
    'class LocationAssociation extends \FOG\Base\FOGController {'
    . ' protected $databaseTable = "locationAssoc";'
    . ' protected $databaseFields = ["id" => "laID", "name" => "laName"]; }'
    . ' class Widget extends LocationAssociation {} class WidgetList extends LocationAssociation {}'
    . ' class Gadget extends LocationAssociation {} class Gizmo extends LocationAssociation {}'
);
array_push(Route::$validClasses, 'locationassociation', 'widgetlist', 'widget', 'gizmo', 'gadget');
// /ext/gadgets and /ext/gadget are two paths with one noun.
$policy = new class extends \FOG\Base\Hook {
    public $name = 'gadgets';
    public $active = true;
    public function __construct()
    {
    }
    public function policy($arguments)
    {
        $arguments['policies']['gizmo'] = ['v2Path' => 'gadget'];
    }
};
FogTestHarness::getStatic('FOGBase', 'HookManager')->register('API_CLASS_POLICY', [$policy, 'policy']);
$t->check(
    'a plugin class gives an Ext noun',
    'ExtLocationAssociation' === V2Routes::noun('locationassociation') && 'ExtWidget' === V2Routes::noun('widget')
);

$doc = \FOG\Router\V2OpenAPI::document();
$schemas = $doc['components']['schemas'];
$t->check('the plugin schemas are there', isset($schemas['ExtLocationAssociation'], $schemas['ExtWidgetList']));
// The first class in sorted order keeps a name. The later one gets a number.
foreach (['gadget' => 'ExtGadget', 'gizmo' => 'ExtGadget2', 'widget' => 'ExtWidget', 'widgetlist' => 'ExtWidgetList2'] as $class => $noun) {
    $got = V2Routes::noun($class);
    $t->check("$class is $noun, got $got", $noun === $got);
}
$t->check('ExtWidgetList is still the page of Widget', isset($schemas['ExtWidgetList']['properties']['data']));
$t->check(
    'and WidgetList has its own object and page',
    isset($schemas['ExtWidgetList2']['properties']['id'], $schemas['ExtWidgetList2List']['properties']['data'])
);
$t->check(
    'each gadget path names its own page',
    '#/components/schemas/ExtGadgetList' === ($doc['paths']['/ext/gadgets']['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? '')
    && '#/components/schemas/ExtGadget2List' === ($doc['paths']['/ext/gadget']['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? '')
);
// ---- the token URL is the absolute one v1 publishes.
$t->check(
    'tokenUrl is the v1 one',
    'https://fog.example.invalid' === substr((string)$doc['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['tokenUrl'], 0, 27)
    && \FOG\Router\OpenAPI::tokenUrl() === $doc['components']['securitySchemes']['clientCredentials']['flows']['clientCredentials']['tokenUrl']
);
// ---- a POST can answer 409 while its Idempotency-Key is in use.
$bare = [];
foreach ($doc['paths'] as $path => $item) {
    if (isset($item['post']) && !isset($item['post']['responses']['409']['headers']['Retry-After'])) {
        $bare[] = $path;
    }
}
$t->check('every POST names Retry-After on its 409: ' . implode(', ', $bare), [] === $bare);
$t->check('x-fog-version is the release', FOG_VERSION === ($doc['info']['x-fog-version'] ?? null));
foreach ($doc['tags'] as $tag) {
    $t->check("the tag $tag[name] has a description", '' !== (string)($tag['description'] ?? ''));
}

// ---- one schema name for each thing. A second class with a name would be
// lost without a word, so count the names each class may take.
$names = ['OpenApiDocument', 'Page', 'PageLinks', 'Problem', 'ProblemCode', 'ProblemField', 'ServerInformation', 'SnapinFilesUpload', 'StartedTask', 'StartedTasks'];
foreach (V2Routes::all() as $route) {
    if ('list' !== $route['op']) {
        continue;
    }
    foreach (['', 'List', 'Create', 'Replace', 'Patch', 'TaskStart', 'Field', 'SortField'] as $suffix) {
        $names[] = V2Routes::noun($route['class']) . $suffix;
    }
    foreach (array_keys(\FOG\Router\V2Entity::fields($route['class'])) as $field) {
        $enum = V2Routes::noun($route['class']) . ucfirst($field);
        // A field enum, where the field has one.
        if (isset($schemas[$enum]['enum'])) {
            $names[] = $enum;
        }
    }
}
$names = array_merge($names, ['GroupConflicts', 'ImageVerificationFailures', 'ImageVerificationFailuresItem']);
foreach (V2Routes::FILTER_KINDS as $kind) {
    $names[] = $kind . 'Filter';
    $names[] = $kind . 'FilterOperators';
    $t->check("no class may take {$kind}Filter", V2Routes::isSchemaName($kind . 'Filter'));
}
// A class schema written over a field enum would leave the field naming a
// class. So a field that names a component names an enum or its own object.
$wrong = [];
foreach ($schemas as $name => $schema) {
    foreach ($schema['properties'] ?? [] as $field => $property) {
        // PHP 7.4: substr() of an empty string is false.
        $ref = (string)substr((string)($property['$ref'] ?? $property['anyOf'][0]['$ref'] ?? ''), strlen('#/components/schemas/'));
        if ('' !== $ref && !isset($schemas[$ref]['enum'])
            && !in_array($ref, ['ImageVerificationFailures', 'Page', 'PageLinks'], true)
        ) {
            $wrong[] = "$name.$field is $ref";
        }
    }
}
$t->check('a field names its own component: ' . implode(', ', $wrong), [] === $wrong);
$twice = array_keys(array_filter(array_count_values($names), static function ($count) {
    return $count > 1;
}));
$t->check('no schema name has two meanings: ' . implode(', ', $twice), [] === $twice);
$other = array_diff(array_keys($schemas), $names);
$t->check('every schema has one of those names: ' . implode(', ', $other), [] === $other);

// ---- the operation ids.
$ids = [];
$lines = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        $id = (string)($operation['operationId'] ?? '');
        $t->check("$method $path: $id is <Noun>_<Action>", 1 === preg_match('/^[A-Z][A-Za-z0-9]+_[A-Z][A-Za-z0-9]+$/', $id));
        $t->check("$method $path: $id is there once", !isset($ids[$id]));
        $ids[$id] = "$method $path";
        if (0 !== strpos($path, V2Routes::PLUGIN_PREFIX)) {
            $lines[] = strtoupper($method) . " $path $id";
        }
    }
}
sort($lines);
$file = __DIR__ . '/fixtures/api-v2-operations.txt';
if (in_array('--write', $argv, true)) {
    file_put_contents($file, implode("\n", $lines) . "\n");
}
$pinned = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
$t->check(
    'the operations are the pinned ones: ' . implode('; ', array_slice(array_merge(array_diff($lines, $pinned), array_diff($pinned, $lines)), 0, 6)),
    $lines === $pinned
);
$t->check('a plugin list is named by its Ext noun', isset($ids['ExtLocationAssociation_List']));

// ---- every $ref resolves, every x- is FOG's, every enum is a component.
$lost = $vendor = $inline = [];
$walk = static function ($node, $at) use (&$walk, &$lost, &$vendor, &$inline, $doc) {
    foreach ((array)$node as $key => $value) {
        if ('$ref' === $key) {
            $found = $doc;
            foreach (explode('/', substr((string)$value, 2)) as $step) {
                $found = $found[$step] ?? null;
            }
            if (null === $found) {
                $lost[$value] = true;
            }
            continue;
        }
        if (0 === strpos((string)$key, 'x-') && 0 !== strpos((string)$key, 'x-fog-')) {
            $vendor[$key] = true;
        }
        // components/schemas/<name>/enum is the one place for an enum.
        if ('enum' === $key && 1 !== preg_match('#^/components/schemas/[^/]+$#', $at)) {
            $inline[] = $at;
        }
        if (is_array($value)) {
            $walk($value, "$at/$key");
        }
    }
};
$walk($doc, '');
$t->check('every $ref resolves: ' . implode(', ', array_keys($lost)), [] === $lost);
$t->check('no vendor extension but x-fog-*: ' . implode(', ', array_keys($vendor)), [] === $vendor);
$t->check('every enum is a component: ' . implode(', ', array_slice($inline, 0, 5)), [] === $inline);

// ---- every body is a named component, with no object written inside it.
$bodies = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        $contents = [$operation['requestBody']['content'] ?? []];
        foreach ($operation['responses'] as $response) {
            $contents[] = $response['content'] ?? [];
        }
        foreach ($contents as $content) {
            foreach ($content as $media) {
                if (['$ref'] !== array_keys($media['schema'])) {
                    $bodies["$method $path"] = true;
                }
            }
        }
    }
}
$t->check('every body is a $ref: ' . implode(', ', array_keys($bodies)), [] === $bodies);
$objects = [];
$nested = static function ($node, $at) use (&$nested, &$objects) {
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            if (isset($value['properties']) && 'properties' !== $key) {
                $objects[] = "$at/$key";
            }
            $nested($value, "$at/$key");
        }
    }
};
foreach ($schemas as $name => $schema) {
    $nested($schema, $name);
}
$t->check('no object inside a schema: ' . implode(', ', $objects), [] === $objects);

// ---- no union of an object is written in a path: each is a component.
$unions = [];
$union = static function ($node, $at) use (&$union, &$unions) {
    foreach ($node as $key => $value) {
        if (!is_array($value)) {
            continue;
        }
        if ('oneOf' === $key || 'anyOf' === $key) {
            foreach ($value as $arm) {
                if (isset($arm['properties']) || in_array('object', (array)($arm['type'] ?? []), true)) {
                    $unions[] = "$at/$key";
                }
            }
        }
        $union($value, "$at/$key");
    }
};
$union($doc['paths'], '');
$t->check(
    count($unions) . ' unions of an object are inline, first: ' . implode(', ', array_slice($unions, 0, 2)),
    [] === $unions
);

// ---- the rate limit headers: every answer after the caller is counted. A
// 401 always comes before.
$bare = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        foreach ($operation['responses'] as $status => $response) {
            if ((401 !== (int)$status) !== isset($response['headers']['RateLimit'], $response['headers']['RateLimit-Policy'])) {
                $bare[] = "$method $path $status";
            }
        }
    }
}
$t->check(
    count($bare) . ' answers name the wrong rate limit headers: ' . implode(', ', array_slice($bare, 0, 3)),
    [] === $bare
);

// ---- the problem codes.
$codes = $schemas['ProblemCode']['enum'] ?? [];
$t->check('ProblemCode is the registry', ProblemCode::all() === $codes);
$t->check('it holds every core code', [] === array_diff(array_keys(ProblemCode::core()), $codes));
$t->check('and the not-found codes', in_array('host.not_found', $codes, true) && in_array('webhook.not_found', $codes, true));
$t->check('every code in it is registered', [] === array_filter($codes, static function ($code) {
    return !ProblemCode::isRegistered($code);
}));
$t->check(
    'Problem.code is a ProblemCode',
    '#/components/schemas/ProblemCode' === ($schemas['Problem']['properties']['code']['$ref'] ?? '')
);

$t->check(
    'errors[].code is a ProblemCode',
    '#/components/schemas/ProblemCode' === ($schemas['ProblemField']['properties']['code']['$ref'] ?? '')
);

// ---- OAS 3.1, as tests/openapi-31-validates.test.php checks v1.
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}
$t->check(
    'opis/json-schema is installed (composer install at the repo root)',
    class_exists('\Opis\JsonSchema\Validator')
);
if (class_exists('\Opis\JsonSchema\Validator')) {
    $schema = json_decode(
        (string)preg_replace(
            '/"\$dynamicRef":\s*"#meta"/',
            '"$ref": "#/$defs/schema"',
            (string)file_get_contents(__DIR__ . '/fixtures/oas-3.1-schema.json')
        )
    );
    $validator = new \Opis\JsonSchema\Validator();
    $validator->setMaxErrors(20);
    $validator->parser()->setOption('allowDefaults', false);
    $validator->resolver()->registerRaw($schema);
    $result = $validator->validate(json_decode((string)json_encode($doc)), $schema->{'$id'});
    if (!$result->isValid()) {
        $formatter = new \Opis\JsonSchema\Errors\ErrorFormatter();
        echo 'validation errors: ' . substr((string)json_encode($formatter->format($result->error(), false)), 0, 3000) . "\n";
    }
    $t->check('the v2 document validates against the OAS 3.1 schema', $result->isValid());
}
$t->finish();
