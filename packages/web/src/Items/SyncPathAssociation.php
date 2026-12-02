<?php
/**
 * The sync path storage group association class.
 *
 * PHP version 7.4+
 *
 * @category SyncPathAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * The sync path storage group association class.
 *
 * @category SyncPathAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncPathAssociation extends FOGController
{
    /**
     * Sync path association table name.
     *
     * @var string
     */
    protected $databaseTable = 'syncPathGroupAssoc';
    /**
     * Sync path association fields and common names.
     *
     * The key of the item id is the lowercased short name of SyncPath plus
     * `ID`, because FOGController::assocSetter() builds it that way.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'spgaID',
        'syncpathID' => 'spgaSyncPathID',
        'storagegroupID' => 'spgaStorageGroupID',
        'primary' => 'spgaPrimary'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'syncpathID',
        'storagegroupID'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'syncpath',
        'storagegroup'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'SyncPath' => [
            'id',
            'syncpathID',
            'syncpath'
        ],
        'StorageGroup' => [
            'id',
            'storagegroupID',
            'storagegroup'
        ]
    ];
    /**
     * Returns the sync path object
     *
     * @return object
     */
    public function getSyncPath()
    {
        return $this->get('syncpath');
    }
    /**
     * Returns the storage group object
     *
     * @return object
     */
    public function getStorageGroup()
    {
        return $this->get('storagegroup');
    }
    /**
     * Returns if we're primary or not
     *
     * @return bool
     */
    public function isPrimary()
    {
        return (bool)$this->get('primary');
    }
}
