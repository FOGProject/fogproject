<?php
/**
 * One local DNS record: a host name, a cname or a conditional forwarder.
 *
 * PHP version 7.4+
 *
 * @category NetworkDnsRecord
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One local DNS record: a host name, a cname or a conditional forwarder.
 *
 * The DNS Records page validates a row (NetworkDnsRecords::validate()) and
 * stores it. FOGNetworkServices, the root daemon on the master node, validates
 * it again and writes /opt/fog/.fogdnsrecords from the enabled rows. So the
 * web user never writes a DNS file. NetworkDnsRecordManager is the one writer:
 * its plain INSERT is refused by the unique key when the name is already in
 * use for that type, and nothing here overwrites a row.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkReservation is. A
 * generic CRUD surface would let an API caller store a row the page never
 * validated, and the daemon would apply it as root.
 *
 * @category NetworkDnsRecord
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkDnsRecord extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkDnsRecords';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ndrID',
        'type' => 'ndrType',
        'name' => 'ndrName',
        'value' => 'ndrValue',
        'value6' => 'ndrValue6',
        'enabled' => 'ndrEnabled',
        'state' => 'ndrState',
        'message' => 'ndrMessage',
        'createdBy' => 'ndrCreatedBy',
        'createdAt' => 'ndrCreatedAt',
        'updatedAt' => 'ndrUpdatedAt'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since ndrCreatedAt is a
     * NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'type',
        'name',
        'createdAt'
    ];
}
