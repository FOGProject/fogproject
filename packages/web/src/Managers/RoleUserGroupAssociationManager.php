<?php
/**
 * Role user group association manager class.
 *
 * PHP version 7.4+
 *
 * @category RoleUserGroupAssociationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;

/**
 * Role user group association manager class.
 *
 * @category RoleUserGroupAssociationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RoleUserGroupAssociationManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'roleUserGroupAssoc';
    /**
     * Stores links in bulk, with the check RoleUserGroupAssociation::save() makes.
     *
     * @param array  $fields the fields to insert into
     * @param array  $values the values to insert
     * @param string $table  optional table override
     *
     * @throws \Exception code 403 when the caller may not assign a role
     *
     * @return array
     */
    public function insertBatch($fields, $values, $table = null)
    {
        $col = array_search('roleID', (array)$fields, true);
        Authorization::assertCanAssignRoles(
            false === $col ? [] : array_column((array)$values, $col)
        );
        return parent::insertBatch($fields, $values, $table);
    }
}
