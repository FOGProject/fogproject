<?php
/**
 * Returns the sites that full registration can choose.
 *
 * Only a site with no network is listed (#3688): a site with a network is
 * chosen by address. The caller has no login, so the list holds the ID and
 * the name and nothing else. No such site answers nothing.
 *
 * PHP version 7.4+
 *
 * @category Locationlisting
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\NetworkScopeManager;
use FOG\TaskHandling\TaskingElement;

/**
 * Returns the sites that full registration can choose.
 *
 * @category Locationlisting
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
foreach ((new NetworkScopeManager())->withoutNetwork() as $site) {
    printf(TaskingElement::LISTING_LINE, $site['id'], $site['name']);
}
exit;
