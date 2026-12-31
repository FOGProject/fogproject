<?php
/**
 * The image storage group association class.
 *
 * PHP version 7.4+
 *
 * @category ImageAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Util\WimEdition;

/**
 * The image storage group association class.
 *
 * @category ImageAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ImageAssociation extends FOGController
{
    /**
     * Image association table name.
     *
     * @var string
     */
    protected $databaseTable = 'imageGroupAssoc';
    /**
     * Image association fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'igaID',
        'imageID' => 'igaImageID',
        'storagegroupID' => 'igaStorageGroupID',
        'primary' => 'igaPrimary',
        'newest' => 'igaNewest',
        'newestSince' => 'igaNewestSince'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'imageID',
        'storagegroupID'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'image',
        'storagegroup'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'Image' => [
            'id',
            'imageID',
            'image'
        ],
        'StorageGroup' => [
            'id',
            'storagegroupID',
            'storagegroup'
        ]
    ];
    /**
     * Saves the association.
     *
     * @throws \InvalidArgumentException code 400 for an edition of a WIM file,
     *                                   which has no storage group (#3571)
     *
     * @return bool|object
     */
    public function save()
    {
        WimEdition::assertNoStorageGroup([$this->get('imageID')]);
        if ((int)$this->get('id') < 1 || $this->isDirty('imageID') || $this->isDirty('storagegroupID')) {
            \FOG\Util\ImagePostDownloadScripts::assertPlacementChange(
                (int)$this->get('imageID'),
                [(int)$this->get('storagegroupID')]
            );
        }
        return parent::save();
    }
    /**
     * Returns the image object
     *
     * @return object
     */
    public function getImage()
    {
        return $this->get('image');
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
        return (bool)$this->get('primary') > 0;
    }
    /**
     * Returns if this group holds the newest copy of the image (#2961)
     *
     * The field newest is 0 (no), 1 (the copy has landed) or 2 (the copy is
     * landing: the capture task is complete but its upload has not moved
     * yet). Both 1 and 2 hold the newest copy.
     *
     * @return bool
     */
    public function isNewest()
    {
        return (int)$this->get('newest') > 0;
    }
}
