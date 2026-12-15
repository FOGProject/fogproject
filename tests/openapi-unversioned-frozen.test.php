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
 * - a list keeps its length, and each item follows the same rule;
 * - a scalar keeps its exact value and type, except the prose of a
 *   `description` or `summary` string, which may be reworded.
 *
 * So a new property, path or schema passes. A removed or renamed key, a
 * changed type, a new `required` entry, a new parameter or enum value fails.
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
    exit(0);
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
 *
 * @return void
 */
function frozenMisses($was, $now, string $path, array &$misses): void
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
            frozenMisses($value, $now->{$key}, $child, $misses);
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
frozenMisses($was, json_decode($json), '', $misses);
$t->check(
    "the unversioned document keeps everything it had:\n    " . implode("\n    ", $misses),
    [] === $misses
);

// The rule must still catch a change. These prove the walker, not the tree.
$probe = static function (string $was, string $now): bool {
    $misses = [];
    frozenMisses(json_decode($was), json_decode($now), '', $misses);

    return [] === $misses;
};
$t->check('a new key passes', $probe('{"a":{"b":1}}', '{"a":{"b":1,"c":2}}'));
$t->check('a removed key fails', !$probe('{"a":{"b":1}}', '{"a":{}}'));
$t->check('a changed type fails', !$probe('{"a":"1"}', '{"a":1}'));
$t->check('a new list item fails', !$probe('{"required":["a"]}', '{"required":["a","b"]}'));
$t->check('an object that became a list fails', !$probe('{"a":{}}', '{"a":[]}'));
$t->check('reworded prose passes', $probe('{"description":"x"}', '{"description":"y"}'));
$t->check('a property named description still compares', !$probe('{"properties":{"description":{"type":"string"}}}', '{"properties":{"description":{"type":"integer"}}}'));
$t->finish();
