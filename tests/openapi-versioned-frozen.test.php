<?php
/**
 * The documents of the frozen API versions change only by additions
 * (ADR 0050, section 5 and "The change policy of a frozen v2").
 *
 * It compares the v1 and the v2 document with the captures
 * tests/fixtures/openapi-v1.json and openapi-v2.json. The rules are in
 * tests/lib/openapi-frozen.php. The unversioned document has a stricter rule
 * of its own, in openapi-unversioned-frozen.test.php.
 *
 * When it fails, read the policy in ADR 0050 first. It decides, and these are
 * the usual cases:
 * - A new writable field that a PUT asks for: add it to V2Entity::ADDED.
 * - The document was wrong, and the server always sent something else: correct
 *   the document, and capture it again. Say so in the release notes, and
 *   generate the SDKs again.
 * - The server now sends something else, or a security fix refuses input: the
 *   maintainer approves it, as an amendment of ADR 0050. Then capture again.
 * - Anything else needs a new version.
 *
 * An addition is allowed, and it is frozen from the pull request that adds it:
 * this test fails until the capture holds it. Commit the result of
 * `php tests/openapi-versioned-frozen.test.php --capture`
 * with it. Other words in a description need no capture. When git cannot merge a
 * capture, take the one of the base branch and capture again.
 * A capture refuses a break, and prints it. --approved=v1 or --approved=v2
 * captures that version with a break that the policy allows.
 *
 * Usage: php tests/openapi-versioned-frozen.test.php [--capture [--approved=v2]]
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
require_once __DIR__ . '/lib/openapi-frozen.php';

FogTestHarness::boot('openapi-versioned-frozen');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.9.0-versioned-frozen-test');
}

$t = new FogChecks();
$documents = [
    'v1' => (string)json_encode(\FOG\Router\OpenAPI::document(true)),
    'v2' => (string)json_encode(\FOG\Router\V2OpenAPI::document()),
];
$capture = in_array('--capture', $argv, true);
foreach ($documents as $version => $json) {
    $fixture = __DIR__ . "/fixtures/openapi-$version.json";
    $captured = is_readable($fixture) ? (string)file_get_contents($fixture) : '';
    $was = json_decode($captured);
    $now = OpenApiFrozen::text(json_decode($json));
    $misses = $was instanceof \stdClass
        ? OpenApiFrozen::misses($was, json_decode($now), 'v2' === $version)
        : ['there is no captured document'];
    if ($capture && ([] === $misses || in_array("--approved=$version", $argv, true))) {
        echo implode('', array_map(static function ($miss) use ($version) {
            return "approved in $version: $miss\n";
        }, $misses));
        file_put_contents($fixture, $now);
        echo "captured $version: " . strlen($now) . " bytes\n";
        continue;
    }
    $t->check(
        "$version changed only by additions. The policy is in ADR 0050:\n    " . implode("\n    ", array_slice($misses, 0, 20)),
        [] === $misses
    );
    $new = array_diff(explode("\n", $now), explode("\n", $captured));
    $t->check(
        "$version is captured as it is now. Nothing holds an addition until it is. Run\n"
        . "    php tests/openapi-versioned-frozen.test.php --capture\n"
        . '    and commit tests/fixtures. New: ' . substr(implode("\n    ", array_slice($new, 0, 5)), 0, 600),
        [] !== $misses || $now === $captured
    );
}
// The captured text: an addition shows, other words do not, and a field with
// the name "description" is no words.
$held = json_decode('{"info":{"description":"a"},"components":{"schemas":{"A":{"properties":{"description":{"type":"string"}}}}}}');
$text = OpenApiFrozen::text($held);
$held->info->description = 'b';
$t->check('other words need no capture', $text === OpenApiFrozen::text($held));
$held->components->schemas->A->properties->description->type = 'integer';
$t->check('a field named description is captured', $text !== OpenApiFrozen::text($held));

// A client can check what it reads, so a new field of an answer has to fit: no
// schema of one is closed, and none is oneOf, where an open page fits twice.
// The contract walk closes the schemas, so it cannot see this.
$v2 = json_decode($documents['v2'], true);
/** The component schemas that the nodes reach, and what is strict on the way. */
$reach = static function (array $todo) use ($v2) {
    $reached = $strict = [];
    while ($todo) {
        $node = array_pop($todo);
        foreach ($node as $key => $value) {
            if ('$ref' === $key && 0 === strpos($value, '#/components/schemas/') && !isset($reached[$value])) {
                $todo[] = $reached[$value] = $v2['components']['schemas'][basename($value)];
            } elseif ('oneOf' === $key || ('additionalProperties' === $key && false === $value)) {
                $strict[] = $key . ' in ' . substr((string)json_encode($node), 0, 120);
            }
            if (is_array($value)) {
                $todo[] = $value;
            }
        }
    }

    return [$reached, $strict];
};
$answers = [$v2['webhooks']];
$requests = [];
foreach ($v2['paths'] as $item) {
    $answers[] = array_column($item, 'responses');
    $requests[] = array_column($item, 'parameters');
    $requests[] = array_column($item, 'requestBody');
}
list($reached, $strict) = $reach($answers);
$t->check('a new field fits every answer and webhook of v2, but not: ' . implode(', ', $strict), count($reached) > 100 && [] === $strict);
// The other way round, an unknown field of a request is a 422.
list($reached) = $reach($requests);
$open = array_keys(array_filter($reached, static function ($schema) {
    return isset($schema['properties']) && false !== ($schema['additionalProperties'] ?? null);
}));
$t->check('every request of v2 is closed, but not: ' . implode(', ', $open), count($reached) > 100 && [] === $open);

// The rule must catch a change. Each case edits this small document.
$base = <<<'JSON'
{
  "openapi": "3.1.0",
  "info": {"version": "2.0.0", "x-fog-stability": "stable", "description": "a"},
  "tags": [{"name": "hosts"}],
  "paths": {"/hosts": {"post": {
    "operationId": "Host_Create",
    "security": [{"b": []}],
    "parameters": [
      {"$ref": "#/components/parameters/Key"},
      {"name": "sort", "in": "query", "schema": {"$ref": "#/components/schemas/SortField"}}
    ],
    "requestBody": {"required": true, "content": {"application/json": {"schema": {"$ref": "#/components/schemas/In"}}}},
    "responses": {"200": {"content": {"application/json": {"schema": {"$ref": "#/components/schemas/Thing"}}}}, "201": {
      "description": "x",
      "headers": {"ETag": {"$ref": "#/components/headers/ETag"}},
      "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Out"}}},
      "links": {"get": {"operationId": "Host_Get"}}
    }}
  }}},
  "webhooks": {"host.created": {"post": {
    "parameters": [{"name": "Signature", "in": "header", "required": true, "schema": {"type": "string", "pattern": "^v1"}}],
    "requestBody": {"required": true, "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Event"}}}}
  }}},
  "components": {
    "parameters": {"Key": {"name": "Key", "in": "header", "schema": {"type": "string"}}},
    "headers": {"ETag": {"schema": {"type": "string"}}},
    "schemas": {
      "In": {"type": "object", "additionalProperties": false, "required": ["name"], "properties": {
        "name": {"type": "string", "maxLength": 10},
        "kind": {"$ref": "#/components/schemas/Kind"},
        "seen": {"type": "string", "readOnly": true},
        "size": {"type": "integer"},
        "any": {},
        "pick": {"anyOf": [{"type": "string"}, {"type": "null"}]},
        "free": {"type": "object"}
      }},
      "Out": {"type": "object", "additionalProperties": false, "required": ["id"], "properties": {
        "id": {"type": "integer", "minimum": 1},
        "name": {"type": "string", "maxLength": 10},
        "description": {"type": "string"},
        "kind": {"$ref": "#/components/schemas/Kind"},
        "state": {"type": "string", "enum": ["a"], "description": "A client must accept a value it does not know."},
        "when": {"anyOf": [{"type": "string"}, {"type": "null"}]}
      }},
      "Event": {"type": "object", "required": ["id"], "properties": {"id": {"type": "integer"}}},
      "Thing": {"type": "object", "properties": {"name": {"type": "string", "maxLength": 10}}},
      "ThingCreate": {"type": "object", "properties": {"name": {"type": "string", "maxLength": 10}}},
      "SortField": {"type": "string", "enum": ["id"]},
      "Kind": {"type": "string", "enum": ["a", "b"]}
    }
  }
}
JSON;
/** Whether the edited document passes. The edit gets it, its schemas and its operation. */
$passes = static function (callable $edit, $openEnums = true) use ($base) {
    $now = json_decode($base);
    $edit($now, $now->components->schemas, $now->paths->{'/hosts'}->post);

    return [] === OpenApiFrozen::misses(json_decode($base), $now, $openEnums);
};
$text = static function () {
    return (object)['type' => 'string'];
};
$additions = [
    'nothing' => static function () {
    },
    'a new path' => static function ($d) {
        $d->paths->{'/new'} = (object)['get' => (object)['operationId' => 'New_Get', 'security' => []]];
    },
    'a new operation' => static function ($d) {
        $d->paths->{'/hosts'}->get = (object)['operationId' => 'Host_List'];
    },
    'a new optional field of a request' => static function ($d, $s) use ($text) {
        $s->In->properties->new = $text();
    },
    'a new field of an answer, always there' => static function ($d, $s) use ($text) {
        $s->Out->properties->new = $text();
        $s->Out->required[] = 'new';
    },
    'a new field of a webhook body, always there' => static function ($d, $s) use ($text) {
        $s->Event->properties->new = $text();
        $s->Event->required[] = 'new';
    },
    'a new enum value' => static function ($d, $s) {
        $s->Kind->enum[] = 'c';
    },
    'a new optional parameter' => static function ($d, $s, $op) use ($text) {
        array_unshift($op->parameters, (object)['name' => 'new', 'in' => 'query', 'schema' => $text()]);
    },
    'a looser limit of a request' => static function ($d, $s) {
        $s->In->properties->name->maxLength = 20;
    },
    'a limit of a request that is gone' => static function ($d, $s) {
        unset($s->In->properties->name->maxLength);
    },
    'a looser limit of a field that an answer shows too' => static function ($d, $s) {
        $s->Thing->properties->name->maxLength = $s->ThingCreate->properties->name->maxLength = 20;
    },
    'one more choice for a request' => static function ($d, $s) {
        array_unshift($s->In->properties->pick->anyOf, (object)['type' => 'integer']);
    },
    'a request field that may now be null' => static function ($d, $s) {
        $s->In->properties->kind = (object)['anyOf' => [$s->In->properties->kind, (object)['type' => 'null']]];
    },
    'a request field that takes more numbers' => static function ($d, $s) {
        $s->In->properties->size->type = 'number';
    },
    'a request that now takes any field' => static function ($d, $s) {
        $s->In->additionalProperties = true;
    },
    'a field that a request may now leave out' => static function ($d, $s) {
        $s->In->required = [];
    },
    'a read-only field that can now be written' => static function ($d, $s) {
        unset($s->In->properties->seen->readOnly);
    },
    'other words' => static function ($d, $s, $op) {
        $d->info->description = 'b';
        $op->responses->{'201'}->description = 'y';
    },
    'a deprecated operation' => static function ($d, $s, $op) {
        $op->deprecated = true;
    },
    'a new minor version of the contract' => static function ($d) {
        $d->info->version = '2.1.0';
    },
];
foreach ($additions as $what => $edit) {
    $t->check("$what passes", $passes($edit));
}
$breaks = [
    'a path that is gone' => static function ($d) {
        unset($d->paths->{'/hosts'});
    },
    'an operation that is gone' => static function ($d) {
        unset($d->paths->{'/hosts'}->post);
    },
    'a renamed operation' => static function ($d, $s, $op) {
        $op->operationId = 'Host_Make';
    },
    'a field that is gone' => static function ($d, $s) {
        unset($s->Out->properties->description);
    },
    'a field of a request that is gone' => static function ($d, $s) {
        unset($s->In->properties->kind);
    },
    'a new field that a request must hold' => static function ($d, $s) use ($text) {
        $s->In->properties->new = $text();
        $s->In->required[] = 'new';
    },
    'a field that an answer may now leave out' => static function ($d, $s) {
        $s->Out->required = [];
    },
    'a field of a webhook body that may now be absent' => static function ($d, $s) {
        $s->Event->required = [];
    },
    'another type' => static function ($d, $s) {
        $s->Out->properties->id->type = 'string';
    },
    'another type of the field named description' => static function ($d, $s) {
        $s->Out->properties->description->type = 'integer';
    },
    'an answer that can now be null' => static function ($d, $s) {
        $s->Out->properties->id->type = ['integer', 'null'];
    },
    'an answer with another choice of types' => static function ($d, $s) {
        array_pop($s->Out->properties->when->anyOf);
    },
    'a choice of a request that is gone' => static function ($d, $s) {
        array_pop($s->In->properties->pick->anyOf);
    },
    'a choice of a request that got tighter' => static function ($d, $s) {
        $s->In->properties->pick->anyOf[0]->maxLength = 5;
    },
    'a looser limit of a field that no request sets' => static function ($d, $s) {
        $s->Out->properties->id->minimum = 0;
    },
    'an answer that got a choice' => static function ($d, $s) {
        $s->Out->properties->id = (object)['anyOf' => [$s->Out->properties->id, (object)['type' => 'null']]];
    },
    'a type for a request field that took any' => static function ($d, $s) {
        $s->In->properties->any->type = 'number';
    },
    'an enum value that is gone' => static function ($d, $s) {
        array_shift($s->Kind->enum);
    },
    'an enum where any value was taken' => static function ($d, $s) {
        $s->In->properties->name->enum = ['x'];
    },
    'a new limit of a request' => static function ($d, $s) {
        $s->In->properties->seen->maxLength = 5;
    },
    'a tighter limit of a request' => static function ($d, $s) {
        $s->In->properties->name->maxLength = 5;
    },
    'a field that can no longer be written' => static function ($d, $s) {
        $s->In->properties->name->readOnly = true;
    },
    'a new required parameter' => static function ($d, $s, $op) use ($text) {
        $op->parameters[] = (object)['name' => 'new', 'in' => 'query', 'required' => true, 'schema' => $text()];
    },
    'a parameter that is now required' => static function ($d) {
        $d->components->parameters->Key->required = true;
    },
    'a parameter that is gone' => static function ($d, $s, $op) {
        array_pop($op->parameters);
    },
    'a new status code' => static function ($d, $s, $op) {
        $op->responses->{'422'} = (object)['description' => 'x'];
    },
    'a status code that is gone' => static function ($d, $s, $op) {
        unset($op->responses->{'201'});
    },
    'a header that is gone' => static function ($d, $s, $op) {
        unset($op->responses->{'201'}->headers->ETag);
    },
    'another scope' => static function ($d, $s, $op) {
        $op->security[0]->b[] = 'host.create';
    },
    'a permission where there was none' => static function ($d, $s, $op) {
        $op->{'x-fog-permission'} = 'host.create';
    },
    'another way to write a list in the query' => static function ($d, $s, $op) {
        $op->parameters[1]->explode = false;
    },
    'a required parameter for a whole path' => static function ($d) use ($text) {
        $d->paths->{'/hosts'}->parameters = [(object)['name' => 'new', 'in' => 'header', 'required' => true, 'schema' => $text()]];
    },
    'a webhook header that may now be absent' => static function ($d) {
        $d->webhooks->{'host.created'}->post->parameters[0]->required = false;
    },
    'a webhook header with another form' => static function ($d) {
        unset($d->webhooks->{'host.created'}->post->parameters[0]->schema->pattern);
    },
    'a link that is gone' => static function ($d, $s, $op) {
        unset($op->responses->{'201'}->links->get);
    },
    'rules for the fields of a free object' => static function ($d, $s) use ($text) {
        $s->In->properties->free->properties = (object)['a' => $text()];
    },
    'another stability' => static function ($d) {
        $d->info->{'x-fog-stability'} = 'preview';
    },
    'a new major version of the contract' => static function ($d) {
        $d->info->version = '3.0.0';
    },
];
foreach ($breaks as $what => $edit) {
    $t->check("$what fails", !$passes($edit));
}
// v1 has closed lists: a client was told that no other value comes.
$t->check('on v1 a new value in a closed list of an answer fails', !$passes($additions['a new enum value'], false));
$t->check('on v1 a list that says it is open can grow', $passes(static function ($d, $s) {
    $s->Out->properties->state->enum[] = 'b';
}, false));
$t->check('on v1 a value that only a request sends can be new', $passes(static function ($d, $s) {
    $s->SortField->enum[] = 'name';
}, false));
$t->finish();
