<?php
/**
 * HardwareManufacturerAlias manager class.
 *
 * PHP version 7.4+
 *
 * @category HardwareManufacturerAliasManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * HardwareManufacturerAlias manager class.
 *
 * @category HardwareManufacturerAliasManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HardwareManufacturerAliasManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hardwareManufacturerAliases';
}
