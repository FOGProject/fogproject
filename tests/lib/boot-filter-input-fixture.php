<?php
/**
 * Gives a class in FOG\Boot or FOG\Auth a request to read under the CLI.
 *
 * The twin of filter-input-fixture.php, which answers for FOG\Base. It reads
 * the same $GLOBALS['filter_input_fixture'][INPUT_*][name]. Registration, the
 * host replacement and the login lockout read their fields with it.
 */

namespace FOG\Boot {
    /**
     * @param int    $type    INPUT_POST, INPUT_GET or INPUT_SERVER.
     * @param string $name    The field.
     * @param mixed  ...$rest Ignored.
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}

namespace FOG\Auth {
    /**
     * @param int    $type    INPUT_POST, INPUT_GET or INPUT_SERVER.
     * @param string $name    The field.
     * @param mixed  ...$rest Ignored.
     *
     * @return string|null
     */
    function filter_input($type, $name, ...$rest)
    {
        return $GLOBALS['filter_input_fixture'][$type][$name] ?? null;
    }
}
