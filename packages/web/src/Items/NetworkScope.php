<?php
/**
 * One DHCP scope: an extra IPv4 subnet that FOG-managed DHCP serves.
 *
 * PHP version 7.4+
 *
 * @category NetworkScope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One DHCP scope: an extra IPv4 subnet that FOG-managed DHCP serves.
 *
 * The DHCP Scopes page validates a row (NetworkScopes::validate()) and stores
 * it. FOGNetworkServices, the root daemon on the master node, validates it
 * again and writes /opt/fog/.fogscopes from the enabled rows. So the web user
 * never writes a DHCP file. NetworkScopeManager is the one writer: its plain
 * INSERT is refused by the unique keys when the name or the subnet is already
 * used, and nothing here overwrites a row.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkReservation and
 * NetworkSettingsRequest are. A generic CRUD surface would let an API caller
 * store a row the page never validated, and the daemon would apply it as root.
 *
 * @category NetworkScope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkScope extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkScopes';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nsID',
        'name' => 'nsName',
        'description' => 'nsDescription',
        'vlan' => 'nsVLAN',
        'kind' => 'nsKind',
        'interface' => 'nsInterface',
        // NULL in network and prefix: a site with no network, which hosts are
        // pinned to by hand (#3688).
        'network' => 'nsNetwork',
        'prefix' => 'nsPrefix',
        'rangeStart' => 'nsRangeStart',
        'rangeEnd' => 'nsRangeEnd',
        'router' => 'nsRouter',
        'dns' => 'nsDNS',
        'leaseTime' => 'nsLeaseTime',
        'enabled' => 'nsEnabled',
        'state' => 'nsState',
        'message' => 'nsMessage',
        'createdBy' => 'nsCreatedBy',
        'createdAt' => 'nsCreatedAt',
        'updatedAt' => 'nsUpdatedAt',
        // The registration profile an unregistered client on this network
        // registers with. NULL names none. Not DHCP data: the daemon and
        // .fogscopes ignore it (#2313).
        'regProfileID' => 'nsRegProfileID',
        // The storage group whose enabled nodes serve this scope (#2960).
        // NULL names none.
        'storageGroupID' => 'nsStorageGroupID',
        // v4 or v6 (step 505). A v6 scope is a /64.
        'family' => 'nsFamily',
        // 1 serves the FOS kernel and init from a site node that holds the
        // same bytes. Not DHCP data: the daemon and .fogscopes ignore it
        // (#2892 phase 2).
        'bootFiles' => 'nsBootFiles'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since nsCreatedAt is a
     * NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'kind',
        'rangeStart',
        'rangeEnd',
        'createdAt'
    ];
}
