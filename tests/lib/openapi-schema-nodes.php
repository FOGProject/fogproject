<?php
/**
 * Every Schema Object position of an OpenAPI document, found structurally.
 *
 * Keep in step with OpenAPI::_to31(): the walk and the converter must have
 * the same roots. openapi-31-conversion.test.php checks that this reaches
 * one node from each root kind.
 *
 * The roots are the ones OpenAPI::_to31() converts: components.schemas.*,
 * components.parameters.*.schema, components.headers.*.schema and, in each
 * path item, webhook and operation, parameters[].schema, requestBody.content.*.schema,
 * responses.*.content.*.schema and responses.*.headers.*.schema. Inside a
 * schema it follows properties.* (values), items, additionalProperties,
 * allOf, anyOf, oneOf and not, and never enum, example, examples, default or
 * x-*, so a property NAMED `nullable` or an example holding that key is not a
 * Schema Object position. A $ref is only a node; nothing is resolved.
 *
 * Included by tests, never run: run-all.sh globs tests/*.test.* only.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Calls $visit(array $node, string $pointer) for every Schema Object.
 *
 * @param array    $doc   The document.
 * @param callable $visit The visitor.
 *
 * @return int The number of Schema Objects visited.
 */
function openapi_each_schema(array $doc, callable $visit)
{
    $count = 0;
    $node = function ($s, $ptr) use (&$node, $visit, &$count) {
        if (!is_array($s)) {
            return;
        }
        $count++;
        $visit($s, $ptr);
        foreach (($s['properties'] ?? []) as $name => $sub) {
            $node($sub, "$ptr/properties/$name");
        }
        foreach (['items', 'additionalProperties', 'not'] as $key) {
            if (isset($s[$key])) {
                $node($s[$key], "$ptr/$key");
            }
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $key) {
            foreach (($s[$key] ?? []) as $i => $sub) {
                $node($sub, "$ptr/$key/$i");
            }
        }
    };
    $holder = function ($h, $ptr) use ($node) {
        if (is_array($h) && isset($h['schema'])) {
            $node($h['schema'], "$ptr/schema");
        }
    };
    foreach (($doc['components']['schemas'] ?? []) as $n => $s) {
        $node($s, "/components/schemas/$n");
    }
    foreach (($doc['components']['parameters'] ?? []) as $n => $p) {
        $holder($p, "/components/parameters/$n");
    }
    foreach (($doc['components']['headers'] ?? []) as $n => $h) {
        $holder($h, "/components/headers/$n");
    }
    $operation = function ($op, $ptr) use ($holder) {
        foreach (($op['parameters'] ?? []) as $i => $p) {
            $holder($p, "$ptr/parameters/$i");
        }
        foreach (($op['requestBody']['content'] ?? []) as $mt => $m) {
            $holder($m, "$ptr/requestBody/content/$mt");
        }
        foreach (($op['responses'] ?? []) as $code => $r) {
            if (!is_array($r)) {
                continue;
            }
            foreach (($r['content'] ?? []) as $mt => $m) {
                $holder($m, "$ptr/responses/$code/content/$mt");
            }
            foreach (($r['headers'] ?? []) as $hn => $h) {
                $holder($h, "$ptr/responses/$code/headers/$hn");
            }
        }
    };
    foreach (['paths', 'webhooks'] as $group) {
        foreach (($doc[$group] ?? []) as $path => $item) {
            if (!is_array($item)) {
                continue;
            }
            $operation($item, "/$group/$path");
            foreach ($item as $method => $op) {
                if (is_array($op) && 'parameters' !== $method) {
                    $operation($op, "/$group/$path/$method");
                }
            }
        }
    }
    return $count;
}
