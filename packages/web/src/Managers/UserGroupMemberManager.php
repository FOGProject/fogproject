<?php
/**
 * User group member manager class.
 *
 * PHP version 7.4+
 *
 * @category UserGroupMemberManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;

/**
 * User group member manager class.
 *
 * @category UserGroupMemberManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class UserGroupMemberManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'userGroupMembers';
    /**
     * Stores links in bulk, with the check UserGroupMember::save() makes.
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
        $col = array_search('usergroupID', (array)$fields, true);
        Authorization::assertCanJoinUserGroups(
            false === $col ? [] : array_column((array)$values, $col)
        );
        return parent::insertBatch($fields, $values, $table);
    }
}
