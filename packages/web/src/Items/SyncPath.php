<?php
/**
 * The sync path object
 *
 * PHP version 7.4+
 *
 * @category SyncPath
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;
use FOG\Router\Route;

/**
 * The sync path object.
 *
 * A sync path is a directory under a storage node's ftppath (or its
 * snapinpath, see BASES) that FOG copies
 * from the primary storage group to the other groups it is associated with
 * (#2322). It has the model of an image: a name, an enabled flag, a
 * replicate flag and a list of storage groups with one primary.
 *
 * @category SyncPath
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SyncPath extends FOGController
{
    /**
     * The node path fields a sync path can be relative to (#2336).
     *
     * ftppath is the storage node's image root, where the post-download and
     * post-init scripts live. snapinpath is its snapin root, where ssl/CA
     * lives. Any other value is refused: the base names which directory of a
     * node FOG writes into.
     *
     * @var array
     */
    const BASES = ['ftppath', 'snapinpath'];
    /**
     * The sync path table
     *
     * @var string
     */
    protected $databaseTable = 'syncPaths';
    /**
     * The sync path table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'spID',
        'name' => 'spName',
        // Relative to a storage node's ftppath. Fixed by the schema step that
        // seeds the row; save() refuses a new row and a changed path.
        'path' => 'spPath',
        'isEnabled' => 'spIsEnabled',
        'toReplicate' => 'spToReplicate',
        // 1 removes a file on a target that is not on the source. 0 keeps it.
        'deleteOnTarget' => 'spDeleteOnTarget',
        'createdTime' => 'spCreatedTime',
        'createdBy' => 'spCreatedBy',
        // The node path field the path is relative to, one of BASES. Fixed
        // by the schema step that seeds the row, like the path. Last, in the
        // order of the column the ALTER of step 505 adds.
        'base' => 'spBase'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'path'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'storagegroups'
    ];
    /**
     * Stores data into the database
     *
     * @return bool|object
     */
    public function save()
    {
        // Sync paths come only from a schema step, and a path never changes:
        // the REST routes reach this model, so the rule is enforced here, not
        // only by the page offering no path field. A path names the folder
        // FOG copies to other nodes, root-run scripts included (#2322).
        $id = (int)$this->get('id');
        if ($id < 1) {
            throw new \InvalidArgumentException(
                _('A sync path cannot be created here.'),
                400
            );
        }
        // One load of the stored row serves the path and the base.
        $storedRow = new self($id);
        $stored = (string)$storedRow->get('path');
        if ($stored !== (string)$this->get('path')) {
            throw new \InvalidArgumentException(
                _('The path of a sync path cannot be changed.'),
                400
            );
        }
        // The base picks the node directory FOG writes into, so it is held
        // to the same rule as the path: one of BASES, and never changed.
        if (!in_array((string)$this->get('base'), self::BASES, true)) {
            throw new \InvalidArgumentException(
                _('The base folder of a sync path is not valid.'),
                400
            );
        }
        $storedBase = (string)$storedRow->get('base');
        if ($storedBase !== (string)$this->get('base')) {
            throw new \InvalidArgumentException(
                _('The base folder of a sync path cannot be changed.'),
                400
            );
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either.
        if (!parent::save()) {
            return false;
        }
        // Keep the primary flag of a group that stays associated. assocSetter()
        // inserts and removes rows, and a new row has no primary flag.
        $primary = Route::getIds(
            'syncpathassociation',
            [
                'syncpathID' => $this->get('id'),
                'primary' => 1
            ],
            'storagegroupID'
        );
        $this->assocSetter('SyncPath', 'storagegroup');
        // Restore the flag only for a group that is still associated.
        // setPrimaryGroup() inserts a missing row, so it would put back a
        // primary group that the admin just removed.
        if (count($primary) > 0) {
            $primary = (int)array_shift($primary);
            $kept = array_map('intval', (array)$this->get('storagegroups'));
            if (in_array($primary, $kept, true)) {
                self::setPrimaryGroup($primary, $this->get('id'));
            }
        }
        return $this->load();
    }
    /**
     * The name an administrator sees for a base folder.
     *
     * @param string $base one of BASES
     *
     * @return string A value outside BASES is named as invalid.
     */
    public static function baseLabel($base)
    {
        if (!in_array($base, self::BASES, true)) {
            return _('Not a valid folder');
        }
        return 'snapinpath' === $base
            ? _('Snapin folder')
            : _('Storage folder');
    }
    /**
     * Loads the storage groups of this sync path.
     *
     * Unlike an image, a sync path with no association row has no group. The
     * seed is opt-in: no row means nothing crosses a group.
     *
     * @return void
     */
    protected function loadStoragegroups()
    {
        $groups = Route::getIds(
            'syncpathassociation',
            ['syncpathID' => $this->get('id')],
            'storagegroupID'
        );
        $this->set('storagegroups', $groups ?: []);
    }
    /**
     * Adds groups to this object
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addGroup($addArray)
    {
        return $this->addRemItem(
            'storagegroups',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Removes groups from this object
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeGroup($removeArray)
    {
        return $this->addRemItem(
            'storagegroups',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Gets the storage groups of this sync path.
     *
     * @return array the storage group ids, empty when none
     */
    public function getStorageGroups()
    {
        return (array)$this->get('storagegroups');
    }
    /**
     * Gets the sync path's primary group
     *
     * Returns false when the sync path has no group, and never creates a row
     * to make one: no row means nothing crosses a group. A primary is never
     * chosen automatically. When the sync path has groups and none is
     * primary, this returns false and writes nothing, so nothing crosses
     * groups until an admin picks a primary.
     *
     * @param int $groupID    the group id to check
     * @param int $syncPathID the sync path id to check
     *
     * @return bool
     */
    public static function getPrimaryGroup($groupID, $syncPathID)
    {
        if (!$syncPathID) {
            return false;
        }
        $groupids = Route::getIds(
            'syncpathassociation',
            ['syncpathID' => $syncPathID],
            'storagegroupID'
        );
        if (count($groupids ?: []) < 1) {
            return false;
        }
        $primaryIds = Route::getIds(
            'syncpathassociation',
            [
                'syncpathID' => $syncPathID,
                'primary' => 1
            ]
        );
        if (count($primaryIds ?: []) < 1) {
            return false;
        }
        $assocID = Route::getIds(
            'syncpathassociation',
            [
                'storagegroupID' => $groupID,
                'syncpathID' => $syncPathID
            ]
        );
        $assocID = self::minId($assocID);

        return (new SyncPathAssociation($assocID))->isPrimary();
    }
    /**
     * Gets the primary storage group.
     *
     * An object with no id when no group is flagged primary. There is no
     * fallback to the lowest group.
     *
     * @return object
     */
    public function getPrimaryStorageGroup()
    {
        if (count((array)$this->get('storagegroups')) < 1) {
            return new StorageGroup(0);
        }
        $groupids = Route::getIds(
            'syncpathassociation',
            [
                'syncpathID' => $this->get('id'),
                'storagegroupID' => $this->get('storagegroups'),
                'primary' => [1],
            ],
            'storagegroupID'
        );
        $groupid = count($groupids ?: []) < 1 ? 0 : self::minId($groupids);
        return new StorageGroup($groupid);
    }
    /**
     * Sets the primary group for the sync path
     *
     * @param int $groupID    the id to set as primary
     * @param int $syncPathID the id to use with primary group
     *
     * @return void
     */
    public static function setPrimaryGroup($groupID, $syncPathID)
    {
        self::_setPrimaryGroup(
            $groupID,
            $syncPathID,
            'syncpathID',
            'syncpathassociation',
            'SyncPathAssociation'
        );
    }
}
