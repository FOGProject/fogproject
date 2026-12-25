<?php
/**
 * Role association between user -> role links.
 *
 * PHP version 7.4+
 *
 * @category RoleUserAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;

/**
 * Role association between user -> role links.
 *
 * Shares the roleUserAssoc table with the retired accesscontrol plugin so
 * plugin-era assignments carry over natively.
 *
 * @category RoleUserAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RoleUserAssociation extends FOGController
{
    /**
     * Role user association table.
     *
     * @var string
     */
    protected $databaseTable = 'roleUserAssoc';
    /**
     * Role user association fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'ruaID',
        'name' => 'ruaName',
        'roleID' => 'ruaRoleID',
        'userID' => 'ruaUserID'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'roleID',
        'userID'
    ];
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
     * Gets the user object
     *
     * @return object
     */
    public function getUser()
    {
        return new User($this->get('userID'));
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
        if ($this->differsFromStored(['roleID', 'userID'])) {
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
            'roleuserassociation',
            $this->get('id'),
            $this->get('userID'),
            $this->get('roleID'),
            function () {
                return parent::save();
            }
        );
    }
}
