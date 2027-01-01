<?php
/**
 * The fog.ini that iPXE injects into WinPE for a WIM task (#3029).
 *
 * PHP version 7.4+
 *
 * @category WinpeConfig
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\WinpeConfig;

/*
 * A machine entry point: the caller is iPXE, which boots WinPE for a WIM
 * task and cannot present a credential. Declared per file rather than
 * inferred from the absence of one -- see Authorization::_hasNoPrincipal()
 * for what it licenses and why the distinction matters.
 *
 * No login: the reply is the web address and TLS pin every tasked host's
 * boot script already prints. The inputs are the MAC of the host and the ID
 * of its task (#4563), or the boot token of a computer with no host record.
 * They are posted, and they only come back in the reply.
 * See FOG\Boot\WinpeConfig.
 */
define('FOG_MACHINE_REQUEST', true);

require '../../commons/base.inc.php';
WinpeConfig::serve();
