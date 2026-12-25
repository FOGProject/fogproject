<?php
/**
 * Returns a listing of all ous in the system.
 *
 * PHP version 7.4+
 *
 * @category OUlisting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\TaskHandling\TaskingElement;

/**
 * Returns a listing of all ous in the system.
 *
 * @category OUlisting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
/*
 * A machine entry point: the caller is a booting NIC, FOS, the fog-client
 * or a storage node, none of which can present a credential. Declared per
 * file rather than inferred from the absence of one -- see
 * Authorization::_hasNoPrincipal() for what it licenses and why the
 * distinction matters.
 */
define('FOG_MACHINE_REQUEST', true);

require '../commons/base.inc.php';
// Retired plugin files can still be on disk, so the class proves nothing. This
// is the test of oucheck.php.
if (in_array('ou', FOGCore::$pluginsinstalled)) {
    TaskingElement::getlisting('ou');
}
exit;
