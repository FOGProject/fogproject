<?php
/**
 * A Quick Registration Profile's group link.
 *
 * PHP version 7.4+
 *
 * @category RegProfileGroup
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * A Quick Registration Profile's group link.
 *
 * The friendly `regprofileID` key matches assocSetter's derivation from the
 * RegProfile class name, so a profile's save() drives its groups through this
 * association the same way Site drives SiteGroupMember.
 *
 * @category RegProfileGroup
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RegProfileGroup extends FOGController
{
    /**
     * The table name.
     *
     * @var string
     */
    protected $databaseTable = 'regProfileGroups';
    /**
     * The table fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rpgID',
        'regprofileID' => 'rpgProfileID',
        'groupID' => 'rpgGroupID'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'regprofileID',
        'groupID'
    ];
}
