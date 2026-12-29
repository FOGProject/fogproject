<?php
/**
 * Gives a page class in FOG\Pages a request to read under the CLI.
 *
 * Same shape as filter-input-fixture.php, which answers for FOG\Base only.
 * filter_input() reads the SAPI's own request and returns null under the CLI.
 * PHP resolves an unqualified call inside a namespace to the namespaced
 * function first, so this one answers for FOG\Pages only. A test sets
 * $GLOBALS['filter_input_fixture'][INPUT_POST|INPUT_GET][name] to a string;
 * a missing entry is null, as for an absent parameter.
 *
 * One more input, for IpxeManagement's "networks" field:
 * $GLOBALS['menu_networks_post'] is an array of ids, false for a value that
 * is not an array (what the real function returns with
 * FILTER_REQUIRE_ARRAY), or null for a field that is not posted. It answers
 * only when 'filter_input_fixture' has no entry for the field.
 *
 * Options with a range filter the value, as PHP does. Any other filter is
 * ignored.
 *
 * Two tests share this file, so the declaration is guarded.
 */

namespace FOG\Pages;

if (!function_exists(__NAMESPACE__ . '\filter_input')) {
    /**
     * @param int    $type    INPUT_POST or INPUT_GET.
     * @param string $name    The field.
     * @param int    $filter  The filter, for $options with a range.
     * @param mixed  $options The options of the filter.
     *
     * @return mixed
     */
    function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
    {
        if (isset($GLOBALS['filter_input_fixture'][$type][$name])) {
            if (is_array($options) && isset($options['options'])) {
                return \filter_var($GLOBALS['filter_input_fixture'][$type][$name], $filter, $options);
            }
            return $GLOBALS['filter_input_fixture'][$type][$name];
        }
        return 'networks' === $name
            ? ($GLOBALS['menu_networks_post'] ?? null)
            : null;
    }
}

if (!function_exists(__NAMESPACE__ . '\filter_has_var')) {
    /**
     * Answers for a field a page tests by presence, such as the host
     * `enforce` checkbox. Present when the fixture holds the field, as a
     * browser posts a ticked checkbox and omits an unticked one.
     *
     * @param int    $type INPUT_POST or INPUT_GET.
     * @param string $name The field.
     *
     * @return bool
     */
    function filter_has_var($type, $name)
    {
        return array_key_exists($name, $GLOBALS['filter_input_fixture'][$type] ?? []);
    }
}
