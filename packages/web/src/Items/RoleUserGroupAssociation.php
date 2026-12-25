<?php
/**
 * Role association between user group -> role links.
 *
 * PHP version 7.4+
 *
 * @category RoleUserGroupAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;

/**
 * Role association between user group -> role links.
 *
 * Assigns a role to a whole user group; every member inherits the role's
 * permissions (see Authorization::getPermissions()). The friendly
 * `usergroupID` key matches assocSetter's derivation from the UserGroup
 * class name.
 *
 * @category RoleUserGroupAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RoleUserGroupAssociation extends FOGController
{
    /**
     * Role user group association table.
     *
     * @var string
     */
    protected $databaseTable = 'roleUserGroupAssoc';
    /**
     * Role user group association fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rugID',
        'name' => 'rugName',
        'usergroupID' => 'rugGroupID',
        'roleID' => 'rugRoleID'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'usergroupID',
        'roleID'
    ];
    /**
     * Gets the user group object
     *
     * @return object
     */
    public function getUserGroup()
    {
        return new UserGroup($this->get('usergroupID'));
    }
    /**
     * Gets the role object
     *
     * @return object
     */
    public function getRole()
    {
        return new Role($this->get('roleID'));
    }
    /**
     * Refuses a link that gives a user more than the caller holds.
     *
     * A link saved again with the same two ends grants nothing new.
     *
     * @throws \Exception code 403 when the caller may not assign the role
     *
     * @return void
     */
    public function assertAssignable()
    {
        if ($this->differsFromStored(['roleID', 'usergroupID'])) {
            Authorization::assertCanAssignRoles([$this->get('roleID')]);
        }
    }
    /**
     * Stores the link. The check is here, and in the manager's
     * insertBatch(), because every writer passes one of the two.
     *
     * @throws \Exception code 403 when the caller may not assign the role
     *
     * @return bool|object
     */
    public function save()
    {
        $this->assertAssignable();
        // An edit can take the last administrator away (#3719).
        return Authorization::writeAdminLink(
            'roleusergroupassociation',
            $this->get('id'),
            $this->get('usergroupID'),
            $this->get('roleID'),
            function () {
                return parent::save();
            }
        );
    }
}
