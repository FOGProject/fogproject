<?php
/**
 * One DHCP reservation: an address kept for one client.
 *
 * PHP version 7.4+
 *
 * @category NetworkReservation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One DHCP reservation: an address kept for one client.
 *
 * The Reservations page validates a row (NetworkReservations::validate()) and
 * stores it. FOGNetworkServices, the root daemon on the master node, validates
 * it again and writes /opt/fog/.fogreservations from the enabled rows. So the
 * web user never writes a DHCP file. NetworkReservationManager is the one
 * writer: its plain INSERT is refused by the unique keys when the client or
 * the address is already reserved, and nothing here overwrites a row.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkLease and
 * NetworkSettingsRequest are. A generic CRUD surface would let an API caller
 * store a row the page never validated, and the daemon would apply it as root.
 *
 * @category NetworkReservation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkReservation extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkReservations';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nrID',
        'family' => 'nrFamily',
        'client' => 'nrClient',
        'address' => 'nrAddress',
        'hostname' => 'nrHostname',
        'hostID' => 'nrHostID',
        'enabled' => 'nrEnabled',
        'state' => 'nrState',
        'message' => 'nrMessage',
        'createdBy' => 'nrCreatedBy',
        'createdAt' => 'nrCreatedAt',
        'updatedAt' => 'nrUpdatedAt'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since nrCreatedAt is a
     * NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'family',
        'client',
        'address',
        'createdAt'
    ];
}
