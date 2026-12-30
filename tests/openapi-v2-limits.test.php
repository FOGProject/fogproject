<?php
/**
 * The limits, the formats and the texts of the v2 OpenAPI document.
 *
 *  - Every integer is int32 or int64, and an int32 can hold its values.
 *  - The `maxLength` of a text column is the one of the server: the write
 *    service accepts a value of that length and refuses a longer one.
 *  - The lists that a request writes have the limit of the server, and the
 *    ones of an answer have none. The v1 document too.
 *  - Every operation has a description, and the document has a contact.
 *
 * Usage: php tests/openapi-v2-limits.test.php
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

use FOG\Router\OpenAPI;
use FOG\Router\Route;
use FOG\Router\RouteEntityWrite;
use FOG\Router\RouteRead;
use FOG\Router\V2Entity;
use FOG\Router\V2OpenAPI;
use FOG\Router\V2Routes;
use FOG\Webhook\Endpoints;

FogTestHarness::boot('openapi-v2-limits');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-v2-limits-test');
}
$t = new FogChecks();
$doc = json_decode((string)json_encode(V2OpenAPI::document()), true);
$display = json_decode((string)json_encode(V2OpenAPI::document(true)), true);

// ---- the integers. A map of names is walked too: there, "type" can be a
// field, and its value is a schema and no list.
$walk = static function (array $node, $path) use (&$walk) {
    $found = [];
    $type = $node['type'] ?? null;
    if ('integer' === $type || (isset($type[0]) && is_array($type) && in_array('integer', $type, true))) {
        $format = $node['format'] ?? '';
        $values = array_filter(array_merge($node['enum'] ?? [], [$node['maximum'] ?? 0, $node['const'] ?? 0]), 'is_int');
        $found[$path] = 'int64' === $format || ('int32' === $format && max($values) <= 2147483647);
    }
    foreach ($node as $key => $value) {
        if (is_array($value) && !in_array($key, ['example', 'examples', 'default', 'enum'], true)) {
            $found += $walk($value, $path . '/' . $key);
        }
    }

    return $found;
};
foreach (['document' => $doc, 'display form' => $display] as $form => $one) {
    $found = $walk($one, '');
    $bad = array_keys($found, false, true);
    $t->check("$form: every integer has a format, but not: " . implode(', ', array_slice($bad, 0, 10)), count($found) > 500 && [] === $bad);
}
$schemas = $doc['components']['schemas'];
$formats = [
    ['Host', 'id', 'int64'],
    ['Host', 'imageId', 'int64'],
    ['Snapin', 'size', 'int64'],
    ['Problem', 'status', 'int32'],
    ['Page', 'limit', 'int32'],
    ['Page', 'total', 'int64'],
];
foreach ($formats as list($schema, $field, $format)) {
    $got = $schemas[$schema]['properties'][$field]['format'] ?? 'none';
    $t->check("$schema.$field is $format, got $got", $format === $got);
}

$got = $schemas['TaskDiskSelect']['format'] ?? 'none';
$t->check("an integer enum is int32, got $got", 'int32' === $got);

$narrow = [];
foreach ([$doc['components'], $doc['paths']] as $part) {
    foreach ($walk($part, '') as $path => $fits) {
        if (1 === preg_match('#/([A-Za-z]*I|i)d(/anyOf/\d+|/oneOf/\d+)?$#', $path)) {
            $at = $part;
            foreach (array_slice(explode('/', $path), 1) as $key) {
                // A path has slashes of its own, and holds no property.
                $at = $at[$key] ?? [];
            }
            if ('int32' === ($at['format'] ?? '')) {
                $narrow[] = $path;
            }
        }
    }
}
$t->check('every id is int64, but not: ' . implode(', ', $narrow), [] === $narrow);
$t->check('an id with no foreign key too', 'int64' === ($schemas['ScheduledTask']['properties']['hostId']['format'] ?? ''));

// ---- the text limits, each against the check of the write service.
$texts = 0;
foreach (V2Routes::all() as $route) {
    if ('list' !== $route['op']) {
        continue;
    }
    $class = $route['class'];
    $noun = V2Routes::noun($class);
    foreach (V2Entity::fields($class) as $name => $def) {
        if (1 !== preg_match('/^(medium)?text\b/i', $def['definition'])) {
            continue;
        }
        $limit = null;
        foreach (['Create', 'Replace', 'Patch'] as $body) {
            $limit = $limit ?? ($schemas[$noun . $body]['properties'][$name]['maxLength'] ?? null);
        }
        if (null === $limit || V2Entity::READ_ONLY === $def['mode']) {
            continue;
        }
        $texts++;
        $refused = static function ($length) use ($class, $def) {
            $problems = [];
            RouteEntityWrite::_assertFieldLengths(
                $class,
                RouteRead::_classVars($class),
                (object)[$def['key'] => str_repeat('a', $length)],
                $problems
            );

            return isset($problems[$def['key']]);
        };
        $t->check("$noun.$name: the server takes $limit characters", !$refused($limit));
        $t->check("$noun.$name: the server refuses one more than $limit", $refused($limit + 1));
    }
}
$t->check("text columns with a limit: $texts", $texts >= 10);
$t->check('a sealed password has the limit of the plain value', 250 === ($schemas['HostPatch']['properties']['adPass']['maxLength'] ?? 0));
$t->check('the value of a setting has no limit: the server has none', !isset($schemas['SettingPatch']['properties']['value']['maxLength']));

// ---- the lists.
$lists = 0;
foreach (V2Entity::RELATIONS as $class => $relations) {
    $noun = V2Routes::noun($class);
    foreach ($relations as $name => $relation) {
        $t->check("$noun.$name of an answer has no limit", !isset($schemas[$noun]['properties'][$name]['maxItems']));
        $written = V2Entity::READ_ONLY !== ($relation['mode'] ?? '');
        $most = 'macs' === $name ? Route::MACS_MAX_ITEMS : Route::EXPAND_MAX_ITEMS;
        foreach (['Replace', 'Patch'] as $body) {
            $got = $schemas[$noun . $body]['properties'][$name]['maxItems'] ?? null;
            // An edit of the hosts or the users counts only the added ids.
            $limited = $written && !in_array($name, ['hostIds', 'userIds'], true);
            $t->check("$noun$body.$name: maxItems is " . json_encode($got), ($limited ? $most : null) === $got);
            $lists++;
        }
    }
}
foreach (['Group' => 'hostIds', 'UserGroup' => 'userIds', 'Role' => 'userIds'] as $noun => $name) {
    $t->check("{$noun}Create.$name has the limit", Route::EXPAND_MAX_ITEMS === ($schemas[$noun . 'Create']['properties'][$name]['maxItems'] ?? null));
}
$t->check('HostCreate.macs has the limit', Route::MACS_MAX_ITEMS === ($schemas['HostCreate']['properties']['macs']['maxItems'] ?? null));
foreach (['WebhookCreate', 'WebhookReplace', 'WebhookPatch'] as $body) {
    $t->check("$body.events has the limit", Endpoints::MAX_EVENTS === ($schemas[$body]['properties']['events']['maxItems'] ?? null));
}
foreach (['Webhook', 'WebhookIssued'] as $answer) {
    $t->check("$answer.events has no limit", isset($schemas[$answer]['properties']['events']) && !isset($schemas[$answer]['properties']['events']['maxItems']));
}

// ---- ?fields= has a limit, and a request can name every field.
$parameters = 0;
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        foreach ($operation['parameters'] ?? [] as $parameter) {
            if ('fields' !== ($parameter['name'] ?? '')) {
                continue;
            }
            $parameters++;
            $names = $schemas[basename($parameter['schema']['items']['$ref'] ?? '')]['enum'] ?? [];
            $t->check(
                "$method $path: fields has the limit, and " . count($names) . ' names',
                Route::FIELDS_MAX_KEYS === ($parameter['schema']['maxItems'] ?? null)
                && count($names) > 0 && count($names) < Route::FIELDS_MAX_KEYS
            );
        }
    }
}
$t->check("fields parameters: $parameters", $parameters > 100);

// ---- the v1 document has the limits in the requests only, and the
// unversioned one, which is frozen, has none.
foreach (['v1' => true, 'unversioned' => false] as $version => $isV1) {
    $other = json_decode((string)json_encode(OpenAPI::document($isV1)), true);
    $got = $other['components']['schemas']['NamesRequest']['properties']['names']['maxItems'] ?? null;
    $t->check("$version NamesRequest.names: " . json_encode($got), ($isV1 ? Route::NAMES_MAX_ITEMS : null) === $got);
    foreach (['/webhook' => ['post'], '/webhook/{id}' => ['put', 'patch']] as $path => $methods) {
        foreach ($methods as $method) {
            $events = $other['paths'][$path][$method]['requestBody']['content']['application/json']['schema']['properties']['events'] ?? [];
            $t->check("$version $method $path: events", [] !== $events && ($isV1 ? Endpoints::MAX_EVENTS : null) === ($events['maxItems'] ?? null));
        }
    }
    $t->check("$version Webhook.events of an answer has no limit", !isset($other['components']['schemas']['Webhook']['properties']['events']['maxItems']));
}

$text = $doc['paths']['/groups/{id}']['patch']['description'] ?? '';
$t->check("the edit of a group says how many hosts it can add: $text", false !== strpos($text, 'add at most ' . Route::EXPAND_MAX_ITEMS . ' ids'));
$t->check("lists in a request: $lists", $lists >= 20);

// ---- the 413 of a body over the limit. FOG never stores it for a replay.
$refusals = ['get' => 0, 'other' => 0];
$bad = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        $refusals['get' === $method ? 'get' : 'other']++;
        $got = $operation['responses']['413'] ?? null;
        if ('get' === $method) {
            $right = null === $got;
        } else {
            $text = 'StorageGroup_UploadSnapinFiles' === $operation['operationId']
                ? 'The form is larger than post_max_size in php.ini, or a body that is not a form has more than 8388608 bytes.'
                : 'The body has more than 8388608 bytes.';
            $right = $text === ($got['description'] ?? '')
                && '#/components/schemas/Problem' === ($got['content']['application/problem+json']['schema']['$ref'] ?? '')
                && !isset($got['headers']['Idempotent-Replayed']);
        }
        if (!$right) {
            $bad[] = "$method $path";
        }
    }
}
$t->check(
    'each operation but a GET has the 413, and it is wrong for ' . count($bad) . ': ' . implode(', ', array_slice($bad, 0, 10)),
    [] === $bad && $refusals['get'] > 100 && $refusals['other'] > 200
);

// ---- the words.
$silent = [];
foreach ($doc['paths'] as $path => $item) {
    foreach ($item as $method => $operation) {
        if ('' === trim($operation['description'] ?? '')) {
            $silent[] = "$method $path";
        }
    }
}
$t->check('every operation has a description, but not: ' . implode(', ', array_slice($silent, 0, 10)), [] === $silent);
$t->check('the document has a contact', isset($doc['info']['contact']['name'], $doc['info']['contact']['url']));

$t->finish();
