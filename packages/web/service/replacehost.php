<?php
/**
 * Replace Existing Host, the server side of FOS's replacehost mode (#3049).
 *
 * PHP version 7.4+
 *
 * @category ReplaceHost
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\HostReplace;

/**
 * Replace Existing Host, the server side of FOS's replacehost mode (#3049).
 *
 * Like service/checkcredentials.php, the caller is FOS and the login is the
 * technician's FOG account, sent base64-encoded. The first line of the body
 * is the verdict: `#!il` bad login, `#!rl` rate limited, `#!no <reason>`
 * refused, `#!ok` done. FOS never evaluates the body.
 *
 * @category ReplaceHost
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is FOS, which can present a FOG login
 * but no session. Declared per file rather than inferred from the absence
 * of one -- see Authorization::_hasNoPrincipal() for what it licenses.
 * HostReplace passes the user id to every scope check as an int, so that
 * license can never answer for it.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';
header('Content-Type: text/plain');
new HostReplace();
