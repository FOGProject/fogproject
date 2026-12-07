<?php
/**
 * The hostNetworkConnection manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * The hostNetworkConnection manager.
 *
 * The rows are written by HostNetworkNeighborManager::replaceForHost(),
 * inside the transaction that replaces the host's current report.
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostNetworkConnectionManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostNetworkConnection';
}
