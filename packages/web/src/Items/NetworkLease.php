<?php
/**
 * One DHCP lease, as FOGNetworkServices read it from a lease file.
 *
 * PHP version 7.4+
 *
 * @category NetworkLease
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One DHCP lease, as FOGNetworkServices read it from a lease file.
 *
 * A read model. Only FOGNetworkServices writes these rows, and it writes them
 * in bulk through NetworkLeaseManager::replaceAll(), which replaces the whole
 * table in one transaction. So nothing saves or destroys a single lease
 * through this class. The required fields below are not a save path: they
 * keep the date test (tests/date-columns-nullable.test.php) satisfied, since
 * nlSeen is a NOT NULL date.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as BootPin is. A generic
 * CRUD surface would let an API caller write a lease the DHCP server never
 * gave.
 *
 * @category NetworkLease
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkLease extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkLeases';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nlID',
        'server' => 'nlServer',
        'family' => 'nlFamily',
        'address' => 'nlAddress',
        'mac' => 'nlMAC',
        'duid' => 'nlDUID',
        'hostname' => 'nlHostname',
        'expires' => 'nlExpires',
        'engine' => 'nlEngine',
        'seen' => 'nlSeen'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'server',
        'family',
        'address',
        'engine',
        'seen'
    ];
}
