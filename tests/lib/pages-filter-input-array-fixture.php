<?php
/**
 * Gives a page class in FOG\Pages an array request to read under the CLI.
 *
 * The array twin of pages-filter-input-fixture.php. filter_input_array()
 * reads the SAPI's own request and returns null under the CLI. PHP resolves
 * an unqualified call inside a namespace to the namespaced function first, so
 * this one answers for FOG\Pages only. A test sets
 * $GLOBALS['filter_input_array_fixture'][name] to the value the field would
 * have under FILTER_REQUIRE_ARRAY (a list, or null for an absent field).
 *
 * Guarded, so two tests can include it.
 */

namespace FOG\Pages;

if (!function_exists(__NAMESPACE__ . '\filter_input_array')) {
    /**
     * @param int   $type       INPUT_POST or INPUT_GET.
     * @param mixed $definition The field names are its keys.
     * @param bool  $addEmpty   Ignored.
     *
     * @return array
     */
    function filter_input_array($type, $definition = FILTER_DEFAULT, $addEmpty = true)
    {
        $out = [];
        foreach (array_keys((array)$definition) as $name) {
            $out[$name] = $GLOBALS['filter_input_array_fixture'][$name] ?? null;
        }
        return $out;
    }
}
