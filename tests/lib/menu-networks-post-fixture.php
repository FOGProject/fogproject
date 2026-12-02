<?php
/**
 * Gives IpxeManagement a posted "networks" field under the CLI.
 *
 * filter_input() reads the SAPI's own request and returns null under the CLI.
 * PHP resolves an unqualified call inside a namespace to the namespaced
 * function first, so this one answers for FOG\Pages only. A test sets
 * $GLOBALS['menu_networks_post'] to an array of ids, to false for a value
 * that is not an array (what the real function returns with
 * FILTER_REQUIRE_ARRAY), or to null for a field that is not posted. Every
 * other field is not posted.
 */

namespace FOG\Pages;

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
    return 'networks' === $name
        ? ($GLOBALS['menu_networks_post'] ?? null)
        : null;
}
