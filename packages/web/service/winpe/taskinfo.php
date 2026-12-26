<?php
/**
 * The values of a WIM task, for a computer with no host record (#3576).
 *
 * PHP version 7.4+
 *
 * @category WinpeTaskInfo
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Boot\WinpeTaskInfo;

/*
 * A machine entry point: the caller is the FOG WinPE script, which cannot
 * present a credential. Declared per file rather than inferred from the
 * absence of one -- see Authorization::_hasNoPrincipal() for what it
 * licenses and why the distinction matters.
 *
 * No login: the boot token of the task and the MAC it was issued for are the
 * proof. They buy a read token for the files of that one image on one
 * storage node. See FOG\Boot\WinpeTaskInfo.
 */
define('FOG_MACHINE_REQUEST', true);

require '../../commons/base.inc.php';
WinpeTaskInfo::serve();
