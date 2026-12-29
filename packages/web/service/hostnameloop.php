<?php
/**
 * Hostname loop checks that a hostname can be used
 * and that no host has it already.
 *
 * PHP version 7.4+
 *
 * @category Hostnameloop
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Items\Host;

/**
 * Hostname loop checks that a hostname can be used
 * and that no host has it already.
 *
 * @category Hostnameloop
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
try {
    $host = FOGCore::requestParam('host');
    $host = trim($host);
    $host = base64_decode($host);
    $host = trim($host);
    // The rule that the registration applies at its end. FOS asks again here,
    // so nobody answers every question for a name that is refused (#4315).
    if (!(new Host())->isHostnameSafe($host)) {
        throw new \Exception(
            _('A hostname needs 1 to 15 letters, numbers, dashes or dots')
        );
    }
    $Host = (new Host())
        ->set('name', $host)
        ->load('name');
    if ($Host->isValid()) {
        $msg = sprintf(
            "\t%s\n\t%s: %s",
            _('A host with that name already exists'),
            _('The primary mac associated is'),
            $Host->get('mac')->__toString()
        );
        throw new \Exception($msg);
    }
    $msg = '#!ok';
} catch (\Exception $e) {
    $msg = $e->getMessage();
}
echo $msg;
exit;
