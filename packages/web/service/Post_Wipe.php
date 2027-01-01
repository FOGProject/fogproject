<?php
/**
 * Check out other tasks.
 *
 * PHP version 7.4+
 *
 * @category Other_Complete
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\Items\TaskState;
use FOG\TaskHandling\BootToken;
use FOG\TaskHandling\MaintenanceInventory;
use FOG\TaskHandling\TaskQueue;

/**
 * Check out other tasks.
 *
 * @category Other_Complete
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
$proof = (string)filter_input(INPUT_POST, BootToken::FIELD);
$mac = (string)filter_input(INPUT_POST, 'mac');
// FOS had an update to do, or could not find out, and wrote nothing.
$refused = 'refused' === filter_input(INPUT_POST, 'unwritten');
if ($proof !== '' && ($status = MaintenanceInventory::checkoutUnwritten($mac, $proof, $refused)) !== null) {
    http_response_code($status);
    exit($status === 200 ? '##' : 'Firmware checkout was refused');
}
if ($proof !== '' && MaintenanceInventory::requestTask($mac, $proof, (int)TaskState::getCompleteState())) {
    exit('##');
}
if (filter_has_var(INPUT_POST, 'firmware_result')) {
    $status = TaskQueue::checkoutFirmwareUpdate($refused);
    http_response_code($status);
    exit(200 === $status ? '##' : 'Firmware checkout was refused');
}
// As in Post_Stage3.php, for a client that names its task (#4576).
TaskQueue::ackIfAlreadyComplete();
TaskQueue::$signalNoTask = true;
(new TaskQueue())
    ->checkout();
