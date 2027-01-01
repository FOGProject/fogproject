<?php
/**
 * The unversioned OpenAPI document only grows (ADR 0050).
 *
 * The unversioned routes are frozen: they can gain additive keys, and
 * nothing else changes. The document that describes them follows the same
 * rule. This test compares OpenAPI::document(false) with the captured
 * document in tests/fixtures/openapi-unversioned.json.gz.
 *
 * The rule, applied from the root down:
 * - an object may gain keys; every captured key must still be there;
 * - a captured schema does not gain `nullable: true`;
 * - a `responses` map gains no key: the status codes are frozen;
 * - the root `tags` list and each `parameters` list match items by name
 *   (and `in`); they may gain a tag or an optional inline parameter;
 * - any other list keeps its length, and each item follows the same rule;
 * - a scalar keeps its exact value and type, except the prose of a
 *   `description` or `summary` string, which may be reworded.
 *
 * So a new property, path, schema, class or optional parameter passes. A
 * removed or renamed key, a changed type, a field that can now be null, a
 * new status code, a new `required` entry, a new required parameter or a new enum value fails.
 * A v1-only edit that leaks into the unversioned document also fails,
 * unless it is purely a new key.
 *
 * A legitimate non-additive edit needs an ADR 0050 amendment and a new
 * capture: run `php tests/openapi-unversioned-frozen.test.php --capture`.
 *
 * Usage: php tests/openapi-unversioned-frozen.test.php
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

FogTestHarness::boot('openapi-unversioned-frozen');
FogTestHarness::fakeDb();
if (!defined('FOG_VERSION')) {
    define('FOG_VERSION', '1.6.0-unversioned-frozen-test');
}

$fixture = __DIR__ . '/fixtures/openapi-unversioned.json.gz';
$json = (string)json_encode(\FOG\Router\OpenAPI::document(false));

if ('--capture' === ($argv[1] ?? '')) {
    file_put_contents($fixture, gzencode($json, 9));
    echo 'captured ' . strlen($json) . " bytes\n";
    FogTestHarness::verdict(0);
}

/**
 * Lists every place where $now does not keep what $was holds.
 *
 * Objects decode as stdClass, so an empty object and an empty list stay
 * distinct.
 *
 * @param mixed  $was    The captured value.
 * @param mixed  $now    The current value.
 * @param string $path   The JSON pointer of this value.
 * @param array  $misses The places found so far.
 * @param string $parent The key that holds this value.
 *
 * @return void
 */
function frozenMisses($was, $now, string $path, array &$misses, string $parent = ''): void
{
    if (count($misses) >= 20) {
        return;
    }
    if ($was instanceof \stdClass) {
        if (!$now instanceof \stdClass) {
            $misses[] = "$path: was an object";
            return;
        }
        foreach (get_object_vars($was) as $key => $value) {
            $child = $path . '/' . str_replace(['~', '/'], ['~0', '~1'], (string)$key);
            if (!property_exists($now, (string)$key)) {
                $misses[] = "$child: removed";
                continue;
            }
            // Prose that tells a reader about a new key is not contract.
            if (in_array($key, ['description', 'summary'], true) && is_string($value) && is_string($now->{$key})) {
                continue;
            }
            frozenMisses($value, $now->{$key}, $child, $misses, (string)$key);
        }
        // A schema that can now answer null breaks a client that reads the
        // value as its type, though `nullable` is a new key. A captured
        // `nullable` is compared above, as any scalar. A field with that name
        // holds a schema, not true.
        if (!property_exists($was, 'nullable') && true === ($now->nullable ?? null)) {
            $misses[] = "$path: gained nullable";
        }
        // The status codes are frozen (ADR 0050 section 2): a responses map
        // gains no key.
        if ('responses' === $parent) {
            foreach (array_diff(array_keys(get_object_vars($now)), array_keys(get_object_vars($was))) as $key) {
                $misses[] = "$path/$key: new status code";
            }
        }
        return;
    }
    // The root tag list and a parameter list are matched by identity, so a
    // new class (a new tag) or a new optional parameter is additive.
    if (is_array($was) && is_array($now) && ('/tags' === $path || 'parameters' === $parent)) {
        $id = static function ($item) {
            return $item instanceof \stdClass
                ? ($item->{'$ref'} ?? (($item->name ?? '') . ' in ' . ($item->in ?? '')))
                : json_encode($item);
        };
        $index = [];
        foreach ($now as $item) {
            $index[$id($item)] = $item;
        }
        $known = [];
        foreach ($was as $item) {
            $known[$id($item)] = true;
            if (!array_key_exists($id($item), $index)) {
                $misses[] = "$path: " . $id($item) . ' removed';
                continue;
            }
            frozenMisses($item, $index[$id($item)], "$path/" . $id($item), $misses);
        }
        // Two items with one id would hide one of them from the walk.
        if (count($index) !== count($now) || count($known) !== count($was)) {
            $misses[] = "$path: two items share one id";
        }
        foreach ($now as $item) {
            if (isset($known[$id($item)]) || 'parameters' !== $parent) {
                continue;
            }
            // A new parameter may be a component: read the one it names.
            $target = $item;
            $ref = $item instanceof \stdClass ? ($item->{'$ref'} ?? null) : null;
            if (is_string($ref) && 0 === strpos($ref, '#/components/parameters/')) {
                $name = substr($ref, strlen('#/components/parameters/'));
                $target = $GLOBALS['frozenNowRoot']->components->parameters->{$name} ?? null;
            }
            if (!$target instanceof \stdClass || isset($target->{'$ref'}) || true === ($target->required ?? false)) {
                $misses[] = "$path: new parameter " . $id($item) . ' is required or does not resolve';
            }
        }
        return;
    }
    if (is_array($was)) {
        if (!is_array($now) || count($now) !== count($was)) {
            $misses[] = "$path: list changed length or type";
            return;
        }
        foreach ($was as $i => $value) {
            frozenMisses($value, $now[$i], "$path/$i", $misses);
        }
        return;
    }
    if ($was !== $now) {
        $misses[] = "$path: " . json_encode($was) . ' became ' . json_encode($now);
    }
}

$t = new FogChecks();
$raw = is_readable($fixture) ? gzdecode((string)file_get_contents($fixture)) : false;
$was = false === $raw ? null : json_decode($raw);
$t->check('the captured document exists', $was instanceof \stdClass);

$misses = [];
$frozenNowRoot = json_decode($json);
frozenMisses($was, $frozenNowRoot, '', $misses);
$t->check(
    "the unversioned document keeps everything it had:\n    " . implode("\n    ", $misses),
    [] === $misses
);

// The rule must still catch a change. These prove the walker, not the tree.
$probe = static function (string $was, string $now): bool {
    $misses = [];
    $GLOBALS['frozenNowRoot'] = json_decode($now);
    frozenMisses(json_decode($was), $GLOBALS['frozenNowRoot'], '', $misses);

    return [] === $misses;
};
$t->check('a new key passes', $probe('{"a":{"b":1}}', '{"a":{"b":1,"c":2}}'));
$t->check('a field that gains nullable fails', !$probe('{"properties":{"a":{"type":"integer"}}}', '{"properties":{"a":{"type":"integer","nullable":true}}}'));
$t->check('a field that gains nullable: false passes', $probe('{"properties":{"a":{"type":"integer"}}}', '{"properties":{"a":{"type":"integer","nullable":false}}}'));
$t->check('a field that was nullable passes', $probe('{"a":{"nullable":true}}', '{"a":{"nullable":true}}'));
$t->check('a new nullable field passes', $probe('{"properties":{"a":{}}}', '{"properties":{"a":{},"b":{"nullable":true}}}'));
$t->check('a new field named nullable passes', $probe('{"properties":{"a":{}}}', '{"properties":{"a":{},"nullable":{"type":"boolean"}}}'));
$t->check('a removed key fails',!$probe('{"a":{"b":1}}', '{"a":{}}'));
$t->check('a changed type fails', !$probe('{"a":"1"}', '{"a":1}'));
$t->check('a new list item fails', !$probe('{"required":["a"]}', '{"required":["a","b"]}'));
$t->check('an object that became a list fails', !$probe('{"a":{}}', '{"a":[]}'));
$t->check('a new tag passes', $probe('{"tags":[{"name":"a"}]}', '{"tags":[{"name":"b"},{"name":"a"}]}'));
$t->check('a removed tag fails', !$probe('{"tags":[{"name":"a"}]}', '{"tags":[{"name":"b"}]}'));
$t->check('a new status code fails', !$probe('{"responses":{"200":{}}}', '{"responses":{"200":{},"422":{}}}'));
$t->check(
    'a new optional parameter passes',
    $probe('{"parameters":[{"name":"a","in":"query"}]}', '{"parameters":[{"name":"b","in":"query"},{"name":"a","in":"query"}]}')
);
$t->check(
    'a new required parameter fails',
    !$probe('{"parameters":[{"name":"a","in":"query"}]}', '{"parameters":[{"name":"a","in":"query"},{"name":"b","in":"query","required":true}]}')
);
$t->check(
    'a changed parameter fails',
    !$probe('{"parameters":[{"name":"a","in":"query","schema":{"type":"string"}}]}', '{"parameters":[{"name":"a","in":"query","schema":{"type":"integer"}}]}')
);
$p = '"components":{"parameters":{"a":{"name":"a","in":"query","required":false},'
    . '"b":{"name":"b","in":"header","required":true}}}';
$t->check(
    'a new optional $ref parameter passes',
    $probe("{\"parameters\":[],$p}", "{\"parameters\":[{\"\$ref\":\"#/components/parameters/a\"}],$p}")
);
$t->check(
    'a new required $ref parameter fails',
    !$probe("{\"parameters\":[],$p}", "{\"parameters\":[{\"\$ref\":\"#/components/parameters/b\"}],$p}")
);
$t->check(
    'a new $ref parameter that does not resolve fails',
    !$probe("{\"parameters\":[],$p}", "{\"parameters\":[{\"\$ref\":\"#/components/parameters/zz\"}],$p}")
);
$t->check('a duplicated tag fails', !$probe('{"tags":[{"name":"a"}]}', '{"tags":[{"name":"a"},{"name":"a"}]}'));
$t->check('reworded prose passes', $probe('{"description":"x"}', '{"description":"y"}'));
$t->check('a property named description still compares', !$probe('{"properties":{"description":{"type":"string"}}}', '{"properties":{"description":{"type":"integer"}}}'));
$t->finish();
