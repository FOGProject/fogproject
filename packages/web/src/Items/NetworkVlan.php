<?php
/**
 * One VLAN interface that FOG makes on this server.
 *
 * PHP version 7.4+
 *
 * @category NetworkVlan
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One VLAN interface that FOG makes on this server.
 *
 * The VLANs page validates a row (NetworkVlans::validate()) and stores it.
 * FOGNetworkServices, the root daemon on the master node, validates it again
 * and applies it through the platform's own rollback timer. So the web user
 * never changes an interface. NetworkVlanManager is the one writer.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkScope is. A generic
 * CRUD surface would let an API caller store a row the page never validated,
 * and the daemon would apply it as root.
 *
 * @category NetworkVlan
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkVlan extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkVlans';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nvID',
        'parent' => 'nvParent',
        'vid' => 'nvVID',
        'address' => 'nvAddress',
        'state' => 'nvState',
        'action' => 'nvAction',
        'confirm' => 'nvConfirm',
        'deadline' => 'nvDeadline',
        'message' => 'nvMessage',
        'createdBy' => 'nvCreatedBy',
        'createdAt' => 'nvCreatedAt',
        'updatedAt' => 'nvUpdatedAt'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since nvCreatedAt is a
     * NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'parent',
        'vid',
        'address',
        'createdAt'
    ];
}
