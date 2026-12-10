<?php
/**
 * Makes filter_input(INPUT_SERVER) answer under php-cgi, for the router.
 *
 * php-cgi leaves filter_input(INPUT_SERVER, ...) at NULL for every key, where
 * the web server SAPIs fill it. Route reads the credential headers through
 * it. PHP resolves an unqualified function call in a namespace to a function
 * of that namespace first, so defining this one in FOG\Router stands in for
 * the SAPI table in the test child, and nowhere else. A key it does not know
 * and any other input type fall through to the real function.
 *
 * Require this file before the first request header is read.
 */

namespace FOG\Router;

/**
 * The real filter_input(), except INPUT_SERVER reads $_SERVER.
 *
 * @param int       $type    The input type.
 * @param string    $name    The key.
 * @param int       $filter  The filter.
 * @param array|int $options The options.
 *
 * @return mixed
 */
function filter_input($type, $name, $filter = FILTER_DEFAULT, $options = 0)
{
    if (INPUT_SERVER === $type) {
        return array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null;
    }

    return \filter_input($type, $name, $filter, $options);
}
