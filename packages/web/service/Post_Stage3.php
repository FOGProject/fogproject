<?php
/**
 * Check out download task.
 *
 * PHP version 7.4+
 *
 * @category Download_Complete
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Base\FOGCore;
use FOG\TaskHandling\TaskQueue;

/**
 * Check out download task.
 *
 * @category Download_Complete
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
TaskQueue::ackIfAlreadyComplete();
// A task that is gone is named in a header, for the FOG WinPE script (#4083).
TaskQueue::$signalNoTask = true;
(new TaskQueue())
    ->checkout();
