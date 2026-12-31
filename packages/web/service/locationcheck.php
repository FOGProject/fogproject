<?php
/**
 * Tells FOS whether full registration asks for a site.
 *
 * It answers '##' when at least one site has no network (#3688). No address
 * can choose such a site, so a person must. The file keeps the name FOS
 * calls it by.
 *
 * PHP version 7.4+
 *
 * @category Locationcheck
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Managers\NetworkScopeManager;

/**
 * Tells FOS whether full registration asks for a site.
 *
 * @category Locationcheck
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
if (count((new NetworkScopeManager())->withoutNetwork()) > 0) {
    echo '##';
}
exit;
