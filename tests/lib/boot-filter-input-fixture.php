<?php
/**
 * Gives a class in FOG\Boot a request to read under the CLI.
 *
 * Same shape as filter-input-fixture.php, which answers for FOG\Base only.
 * A test sets $GLOBALS['filter_input_fixture'][INPUT_POST|INPUT_GET][name] to
 * a string; a missing entry is null, as for an absent parameter.
 */

namespace FOG\Boot;

if (!function_exists(__NAMESPACE__ . '\filter_input')) {
    /**
     * @param int    $type    INPUT_POST or INPUT_GET.
     * @param string $name    The field.
     * @param int    $filter  Ignored.
     * @param mixed  $options Ignored.
     *
     * @return mixed
     */
    function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}
