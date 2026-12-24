<?php
/**
 * filter_input() for a CLI child that runs a boot request.
 *
 * The built-in reads the SAPI's own request, which the CLI does not have. PHP
 * takes a function of the calling namespace first, so these answer from
 * $_POST, $_GET and $_SERVER. Require it only in the child process.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Base {
    function filter_input($type, $name, ...$rest)
    {
        $from = [INPUT_POST => $_POST, INPUT_GET => $_GET, INPUT_SERVER => $_SERVER];
        return $from[$type][$name] ?? null;
    }
}

namespace FOG\TaskHandling {
    function filter_input($type, $name, ...$rest)
    {
        return \FOG\Base\filter_input($type, $name);
    }
}

namespace FOG\Boot {
    function filter_input($type, $name, ...$rest)
    {
        return \FOG\Base\filter_input($type, $name);
    }
}
