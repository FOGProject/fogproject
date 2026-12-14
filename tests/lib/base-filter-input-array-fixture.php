<?php
/**
 * Gives a class in FOG\Base an array request to read under the CLI.
 *
 * The FOG\Base twin of pages-filter-input-array-fixture.php, for the shared
 * FOGPage handlers (deletemulti()) that read the posted list with
 * filter_input_array(). The CLI answers null to that call. A test sets
 * $GLOBALS['filter_input_array_fixture'][name] to the value the field would
 * have under FILTER_REQUIRE_ARRAY (a list, or null for an absent field).
 *
 * Guarded, so two tests can include it.
 */

namespace FOG\Base;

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
