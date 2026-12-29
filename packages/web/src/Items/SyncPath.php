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
use FOG\Util\StorageScripts;
use FOG\Util\SyncPathRules;

/**
 * The sync path object.
 *
 * A sync path is a directory under a storage node's ftppath that FOG copies
 * from the primary storage group to the other groups it is associated with
 * (#2322). It has the model of an image: a name, an enabled flag, a
 * replicate flag and a list of storage groups with one primary.
 *
 * A built-in item is a row whose path is one of StorageScripts::ROOTS. A
 * schema step seeds it, and its name and path never change. Any other row
 * is an item that an administrator added (#2336). Its path is checked by
 * SyncPathRules, and it never removes a file that is only on a target.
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
     * A file name that ends in this is never copied by a sync item: a key
     * file. FOGService::replicateItems() passes it to lftp as
     * --exclude-glob "*<suffix>", and the two listings (the local one and
     * FOGFTP::listrecursive()) skip it through isExcluded(), so the compare
     * and the transfer agree.
     *
     * @var string
     */
    const EXCLUDED_SUFFIX = '.key';
    /**
     * The regex of the --exclude that lftp gets for every item, the private
     * server files. isExcluded() reads the same value.
     *
     * @var string
     */
    const EXCLUDED_REGEX = '.srvprivate';
    /**
     * Whether a sync item leaves a path out of its copy.
     *
     * The two listings of a sync item call this, so a file that lftp never
     * copies is never "missing" on the target.
     *
     * @param string $relativePath The path, relative to the sync folder.
     *
     * @return bool
     */
    public static function isExcluded($relativePath)
    {
        $suffix = self::EXCLUDED_SUFFIX;
        return 1 === preg_match('~' . self::EXCLUDED_REGEX . '~', $relativePath)
            // The ID of an image store stays in that store (#4177).
            || in_array(basename($relativePath), [\FOG\Util\StoreId::FILE, \FOG\Util\StoreId::COPY], true)
            || $suffix === substr($relativePath, -strlen($suffix));
    }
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
        // Relative to a storage node's ftppath. A built-in row keeps the path
        // its schema step seeded. save() checks the path of any other row.
        'path' => 'spPath',
        'isEnabled' => 'spIsEnabled',
        'toReplicate' => 'spToReplicate',
        // 1 removes a file on a target that is not on the source. 0 keeps it.
        'deleteOnTarget' => 'spDeleteOnTarget',
        'createdTime' => 'spCreatedTime',
        'createdBy' => 'spCreatedBy'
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
        // The rules are enforced here, not only by the page: a path names
        // the folder FOG copies to other nodes, root-run scripts included
        // (#2322), and the storage account can reach the whole file system
        // over FTP (#2336).
        $id = (int)$this->get('id');
        $stored = $id > 0 ? new self($id) : null;
        if (null !== $stored && $stored->isBuiltIn()) {
            // A built-in row: a schema step seeded the name and the path.
            if ((string)$stored->get('path') !== (string)$this->get('path')) {
                throw new \InvalidArgumentException(
                    _('The path of a built-in sync item cannot be changed.'),
                    400
                );
            }
            if ((string)$stored->get('name') !== (string)$this->get('name')) {
                throw new \InvalidArgumentException(
                    _('The name of a built-in sync item cannot be changed.'),
                    400
                );
            }
        } else {
            $this->_checkAdminItem($stored);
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
     * Checks a row that an administrator adds or edits.
     *
     * The name is trimmed, 1 to 250 characters, with no control character,
     * and no other item has it. The path is stored in the form
     * SyncPathRules::normalize() gives. A new path, or a changed one, may not
     * overlap a path in use (SyncPathRules::overlapReason()). The item never
     * removes a file that is only on a target: one wrong path would remove
     * files on every node.
     *
     * @param ?self $stored The row as stored, or null for a new row.
     *
     * @throws \InvalidArgumentException The translated reason.
     *
     * @return void
     */
    private function _checkAdminItem(?self $stored)
    {
        $name = trim((string)$this->get('name'));
        if ('' === $name
            || mb_strlen($name, 'UTF-8') > SyncPathRules::MAX_LENGTH
            || SyncPathRules::hasControlChar($name)
        ) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The name of a sync item must have 1 to %d characters and no control characters.'),
                    SyncPathRules::MAX_LENGTH
                ),
                400
            );
        }
        $this->set('name', $name);
        // normalize() throws a whole sentence that names the path; it is
        // thrown as is, with the code the page reads.
        try {
            $path = SyncPathRules::normalize((string)$this->get('path'));
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException($e->getMessage(), 400);
        }
        $this->set('path', $path);
        if (0 !== (int)$this->get('deleteOnTarget')) {
            throw new \InvalidArgumentException(
                _('A sync item that an administrator adds cannot remove files that are only on a target node.'),
                400
            );
        }
        $others = self::others((int)$this->get('id'));
        foreach ($others as $other) {
            if (0 === strcasecmp($name, trim((string)$other->get('name')))) {
                throw new \InvalidArgumentException(
                    _('A sync item with this name exists.'),
                    400
                );
            }
        }
        if (null !== $stored && (string)$stored->get('path') === $path) {
            return;
        }
        // The script store holds the scripts FOS runs as root. No new item
        // may name it, on any storage node.
        $ftppaths = [];
        foreach ((array)Route::getIds('storagenode') as $nodeID) {
            $ftppaths[] = (string)(new StorageNode((int)$nodeID))->get('ftppath');
        }
        $why = SyncPathRules::scriptStoreRefusal(
            $path,
            $ftppaths,
            defined('FOG_BASE_DIR') ? (string)FOG_BASE_DIR : '/opt/fog'
        );
        if (null !== $why) {
            throw new \InvalidArgumentException($why, 400);
        }
        $why = SyncPathRules::overlapReason($path, self::_takenPaths($others));
        if (null !== $why) {
            throw new \InvalidArgumentException($why, 400);
        }
    }
    /**
     * The sync items other than one, as loaded objects.
     *
     * @param int $exceptID The item to leave out, or 0 for none.
     *
     * @return self[]
     */
    public static function others($exceptID = 0)
    {
        $others = [];
        foreach ((array)Route::getIds('syncpath') as $otherID) {
            if ((int)$otherID !== (int)$exceptID) {
                $others[] = new self((int)$otherID);
            }
        }
        return $others;
    }
    /**
     * The sync items as SyncPathRules::overlapReason() entries. Shared by
     * this class and Image::save(), so both compare the same list.
     *
     * @param self[] $items The sync items, from others().
     *
     * @return array
     */
    public static function itemEntries(array $items)
    {
        $entries = [];
        foreach ($items as $item) {
            $entries[] = [
                SyncPathRules::KIND_ITEM,
                (string)$item->get('name'),
                (string)$item->get('path')
            ];
        }
        return $entries;
    }
    /**
     * The paths that a sync item path may not overlap, except the built-in
     * ones, which SyncPathRules::overlapReason() adds itself.
     *
     * The other sync items, every image path, and the snapin and SSL paths
     * of each storage node that lie inside that node's ftppath. Each entry
     * is [kind, name, path], the shape overlapReason() reads.
     *
     * @param self[] $others The other sync items.
     *
     * @return array
     */
    private static function _takenPaths(array $others)
    {
        $taken = self::itemEntries($others);
        foreach ((array)Route::getIds('image', [], 'path') as $imagePath) {
            if ('' === trim((string)$imagePath)) {
                continue;
            }
            $taken[] = [
                SyncPathRules::KIND_IMAGE,
                (string)$imagePath,
                (string)$imagePath
            ];
        }
        foreach ((array)Route::getIds('storagenode') as $nodeID) {
            $node = new StorageNode((int)$nodeID);
            $ftppath = (string)$node->get('ftppath');
            $stores = [
                SyncPathRules::KIND_SNAPIN => 'snapinpath',
                SyncPathRules::KIND_SSL => 'sslpath'
            ];
            foreach ($stores as $kind => $field) {
                $full = trim((string)$node->get($field));
                if ('' === $full) {
                    continue;
                }
                $rel = SyncPathRules::relativeInside($ftppath, $full);
                if (null === $rel) {
                    continue;
                }
                $taken[] = [$kind, (string)$node->get('name'), $rel];
            }
        }
        return $taken;
    }
    /**
     * Whether a path is the path of a built-in item.
     *
     * @param string $path The path as stored.
     *
     * @return bool
     */
    public static function isBuiltInPath($path)
    {
        return in_array(
            (string)$path,
            array_column(StorageScripts::ROOTS, 'dir'),
            true
        );
    }
    /**
     * Whether this row is a built-in item, by its path.
     *
     * @return bool
     */
    public function isBuiltIn()
    {
        return self::isBuiltInPath($this->get('path'));
    }
    /**
     * Refuses to delete a built-in item.
     *
     * The post-download and post-init scripts depend on it. Route::
     * deletemass() calls this for every sync path delete: the page, the
     * list, the REST delete and destroy() (#3158). A delete removes no file
     * on any node; the files already copied stay where they are.
     *
     * @param int[] $ids the items about to be deleted
     *
     * @throws \InvalidArgumentException 400 for a built-in item.
     *
     * @return void
     */
    public static function assertNoneBuiltIn(array $ids)
    {
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            return;
        }
        foreach ((array)Route::getIds('syncpath', ['id' => $ids], 'path') as $path) {
            if (self::isBuiltInPath($path)) {
                throw new \InvalidArgumentException(
                    _('A built-in sync item cannot be deleted.'),
                    400
                );
            }
        }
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
