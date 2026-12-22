<?php
/**
 * The image object
 *
 * PHP version 7.4+
 *
 * @category Image
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Auth\Authorization;
use FOG\Base\FOGController;
use FOG\Managers\HostManager;
use FOG\Managers\RemoteImageManager;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Util\ImageChunker;
use FOG\Util\ImageSource;
use FOG\Util\SyncPathRules;

/**
 * The image object
 *
 * @category Image
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Image extends FOGController
{
    /**
     * The image formats the image pages offer: 0 (Partclone Gzip) to
     * 6 (Partclone Zstd Split 200MiB). The REST routes and the pages refuse
     * any other value (#2694).
     */
    const FORMAT_MIN = 0;
    const FORMAT_MAX = 6;
    /**
     * The image table
     *
     * @var string
     */
    protected $databaseTable = 'images';
    /**
     * The Image table fields and common names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'imageID',
        'name' => 'imageName',
        'description' => 'imageDesc',
        'path' => 'imagePath',
        'createdTime' => 'imageDateTime',
        'createdBy' => 'imageCreateBy',
        'building' => 'imageBuilding',
        'size' => 'imageSize',
        'imageTypeID' => 'imageTypeID',
        'imagePartitionTypeID' => 'imagePartitionTypeID',
        'osID' => 'imageOSID',
        'deployed' => 'imageLastDeploy',
        'format' => 'imageFormat',
        'magnet' => 'imageMagnetUri',
        'protected' => 'imageProtect',
        'compress' => 'imageCompress',
        'isEnabled' => 'imageEnabled',
        'toReplicate' => 'imageReplicate',
        'srvsize' => 'imageServerSize',
        // The architecture of the machine this image was captured from, as a
        // row in `architectures` (schema step 372; it was a free-text column
        // in 370). Stamped by TaskQueue::_moveUpload() when the captured
        // bytes land, and settable by hand on the edit form for images
        // captured before any of this existed. NULL means not recorded, which
        // is why Architecture::canRun() treats unknown as allowed.
        'archID' => 'imageArchID',
        // The LOGICAL sector size, in bytes, of the disk this image was
        // captured from -- 512 or 4096, NULL when unknown. Read out of the
        // image's own sfdisk dump; see parseSectorSize(). Schema step 371.
        'sectorsize' => 'imageSectorSize',
        // How many times this image has been captured (schema step 519,
        // #2429). TaskQueue::_moveUpload() adds 1 when a capture lands. 0
        // means captured before this existed. A manifest and a verification
        // are tied to a generation, so a recapture makes them stale.
        'generation' => 'imageGeneration',
        // The Allow remote pull box (ADR 0055, D2): off by default. Last, so
        // no grid column position moves.
        'allowRemotePull' => 'imageAllowRemotePull',
        // How many older generations of this image the archive keeps (schema
        // step 565, #2331). NULL inherits IMAGEARCHIVEGENERATIONS, 0 turns
        // history off for this image, 1 to 100 keeps that many. Last, so no
        // grid column position moves.
        'archiveKeep' => 'imageArchiveKeep'
    ];
    /**
     * The required fields
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'path',
        'imageTypeID',
        'osID'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'hosts',
        'storagegroups',
        'os',
        'imagepartitiontype',
        'imagetype',
        'arch'
    ];
    /**
     * Database -> Class field relationships
     *
     * @var array
     */
    protected $databaseFieldClassRelationships = [
        'OS' => [
            'id',
            'osID',
            'os'
        ],
        'ImagePartitionType' => [
            'id',
            'imagePartitionTypeID',
            'imagepartitiontype'
        ],
        'ImageType' => [
            'id',
            'imageTypeID',
            'imagetype'
        ],
        'Architecture' => [
            'id',
            'archID',
            'arch'
        ]
    ];
    /**
     * The logical sector size recorded in an sfdisk dump.
     *
     * FOS writes the source disk's geometry into the dump at capture, and
     * util-linux 2.35+ puts the logical sector size on its own line:
     *
     *     label: gpt
     *     device: /dev/sda
     *     unit: sectors
     *     sector-size: 4096
     *
     * This is the same line, read the same way, that
     * validateImageSectorSize() in FOS's funcs.sh keys its refusal off. Two
     * readers of one fact is one too many, but the alternative is asking FOS
     * to report something it has been writing to disk for years -- which
     * would need an init release to reach anybody.
     *
     * Returns 0 when the dump has no such line. That is not a failure: dumps
     * written before util-linux 2.35 do not carry it, and FOS treats the same
     * absence as "allow the deploy rather than guess". Nothing here may be
     * stricter than the code doing the actual refusing.
     *
     * @param string $dump the contents of a d<N>.*partitions file
     *
     * @return int bytes, or 0 when the dump does not say
     */
    public static function parseSectorSize($dump)
    {
        if (!preg_match('/^sector-size:\\s*(\\d+)\\s*$/mi', (string)$dump, $m)) {
            return 0;
        }

        return (int)$m[1];
    }
    /**
     * How a sector size should be described to a person.
     *
     * 4096 is 4Kn. 512 is deliberately NOT called "512n" or "512e": those
     * differ only in PHYSICAL block size, which no capture records, and they
     * are interchangeable as deploy targets anyway because only the logical
     * size governs whether an image's geometry fits. Claiming one or the
     * other would be inventing a fact.
     *
     * @param int $bytes the logical sector size
     *
     * @return string '' when unknown
     */
    public static function sectorSizeLabel($bytes)
    {
        $bytes = (int)$bytes;
        if ($bytes < 1) {
            return '';
        }
        if (4096 === $bytes) {
            return '4Kn (4096-byte logical sectors)';
        }
        if (512 === $bytes) {
            return '512n/512e (512-byte logical sectors)';
        }

        return sprintf('%d-byte logical sectors', $bytes);
    }
    /**
     * Removes the item from the database
     *
     * @param string $key the key to remove
     *
     * @throws Exception
     * @return object
     */
    public function destroy($key = 'id')
    {
        // DESTROY_IMAGE is fired by Route::deletemass(), not here, for the same
        // reason DESTROY_HOST moved: the REST delete path never builds an
        // Image, so this override -- and the event with it -- never ran there.
        //
        // Funnel cleanup through the single cascade authority: the image case in
        // Route::deletemass already resets HostManager imageID=0 and removes
        // imageassociation rows, and fires DELETEMASS_API for plugins. deletemass
        // also deletes the image row; the trailing parent::destroy() is a
        // harmless no-op that preserves the audit-log/history entry.
        //
        // Checks the raw id before the cascade clears hostImage (#3299), as
        // Group::destroy() does. deletemass() checks again over the ids it
        // resolves.
        self::assertDeleteInScope([$this->get('id')]);
        Route::deletemass('image', ['id' => $this->get('id')]);
        return parent::destroy($key);
    }
    /**
     * Refuses an image delete when a host outside the scope uses the image.
     *
     * Deleting an image clears hostImage on every host that uses it, and
     * cancels its active tasks and boot PINs. Images carry no site, so a
     * bounded caller must not delete an image that a host outside their
     * sites uses, or that an active task on such a host uses (#3299). The
     * refusal names only the count of distinct hosts, as #2713 does. One
     * query reads the hosts of all the ids; the scope is compared in PHP,
     * as Group::assertDeleteInScope() does.
     *
     * @param array $ids the image ids about to be deleted
     *
     * @throws \Exception code 409 when a host outside the scope uses an image
     *                    or has an active task on one
     *
     * @return void
     */
    public static function assertDeleteInScope($ids)
    {
        $ids = self::positiveIntIds($ids);
        if (count($ids) < 1) {
            return;
        }
        $scope = Authorization::scopedObjectIDs('host');
        if (null === $scope) {
            return;
        }
        // The cascade also cancels the active tasks on the image, so a host
        // with one counts even when its hostImage differs. The states are
        // the ones Route::_removeItemsFor() cancels: queued and in progress.
        $states = array_values(
            array_unique(
                array_map(
                    'intval',
                    self::fastmerge(
                        (array)self::getQueuedStates(),
                        (array)self::getProgressState()
                    )
                )
            )
        );
        $idMarks = implode(',', array_fill(0, count($ids), '?'));
        $rows = self::$DB->link()->prepare(
            'SELECT `hostID` FROM `hosts` WHERE `hostImage` IN ('
            . $idMarks . ') UNION SELECT `h`.`hostID` FROM `tasks` `t` '
            . 'INNER JOIN `hosts` `h` ON `h`.`hostID` = `t`.`taskHostID` '
            . 'WHERE `t`.`taskImageID` IN (' . $idMarks . ') '
            . 'AND `t`.`taskStateID` IN ('
            . implode(',', array_fill(0, count($states), '?')) . ')'
        );
        $rows->execute(array_merge($ids, $ids, $states));
        $hosts = array_unique(
            array_map('intval', $rows->fetchAll(\PDO::FETCH_COLUMN))
        );
        $rows->closeCursor();
        $outside = count(
            array_diff($hosts, array_map('intval', (array)$scope))
        );
        if ($outside < 1) {
            return;
        }
        // A mass delete of several images names them in the plural.
        $message = count(array_unique($ids)) > 1
            ? ngettext(
                '%d host outside your sites uses these images.',
                '%d hosts outside your sites use these images.',
                $outside
            )
            : ngettext(
                '%d host outside your sites uses this image.',
                '%d hosts outside your sites use this image.',
                $outside
            );
        throw new \Exception(
            sprintf($message, $outside),
            \FOG\Router\HTTPResponseCodes::HTTP_CONFLICT
        );
    }
    /**
     * Stores data into the database
     *
     * @return bool|object
     */
    public function save()
    {
        // The name goes into the transfer log name that the lftp script
        // holds, and lftp splits that script at a newline. So a new or a
        // changed name may not have a control character.
        $imageName = (string)$this->get('name');
        if ((int)$this->get('id') < 1
            || !array_key_exists('name', $this->original)
            || (string)$this->original['name'] !== $imageName
        ) {
            if (SyncPathRules::hasControlChar($imageName)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image name %s has a control character.'),
                        addcslashes($imageName, "\0..\37\177")
                    ),
                    400
                );
            }
        }
        // An image path may not overlap a sync item (#2336). The replicator
        // deletes what is not in the image on a target, and an image delete
        // "and file" removes the folder, so either one would remove the
        // files of the sync item. Checked only for a new or a changed path,
        // so an unrelated save of an image never reads the sync items.
        $path = (string)$this->get('path');
        if ((int)$this->get('id') < 1
            || !array_key_exists('path', $this->original)
            || (string)$this->original['path'] !== $path
        ) {
            // The path reaches the lftp script too: no control character.
            if (SyncPathRules::hasControlChar($path)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image path %s has a control character.'),
                        addcslashes($path, "\0..\37\177")
                    ),
                    400
                );
            }
            // A `.` or `..` folder makes the path mean another folder on
            // the node, or one outside ftppath: the same escape as #2336.
            // Checked first, so its own message shows, not an overlap.
            if (SyncPathRules::hasDotFolder($path)) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The image path %s has a . or .. folder. Use a path without them.'),
                        $path
                    ),
                    400
                );
            }
            // <ftppath>/.chunks holds the chunk index of every image on a
            // node (#2487). An image there would mix its files with it.
            if (ImageChunker::CHUNK_DIR === explode('/', trim($path, '/'))[0]) {
                throw new \InvalidArgumentException(
                    _('The image path .chunks is reserved for the chunk index'),
                    400
                );
            }
            // <ftppath>/.fog-pull holds the temporary files of an HTTPS
            // pull (ADR 0046, step 2). An image there would have its files
            // removed by the pull's own clean-up.
            if (ImagePull::PULL_DIR === explode('/', trim($path, '/'))[0]) {
                throw new \InvalidArgumentException(
                    _('The image path .fog-pull is reserved for image replication'),
                    400
                );
            }
            $why = SyncPathRules::overlapReason(
                $path,
                SyncPath::itemEntries(SyncPath::others())
            );
            if (null !== $why) {
                throw new \InvalidArgumentException($why, 400);
            }
        }
        // The keep number is NULL (inherit), or a whole number 0 to 100. The
        // REST PUT and PATCH and the edit page save through here, so they
        // share this one check. Checked only for a new image or a changed
        // number, as the name and the path are, so an unrelated save never
        // trips on the stored value.
        $keep = $this->get('archiveKeep');
        if (((int)$this->get('id') < 1
            || !array_key_exists('archiveKeep', $this->original)
            || (string)$this->original['archiveKeep'] !== (string)$keep)
            && null !== $keep && '' !== trim((string)$keep)
            && (false === filter_var(
                trim((string)$keep),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 100]]
            ))
        ) {
            throw new \InvalidArgumentException(
                _('Generations to keep must be empty or a whole number from 0 to 100.'),
                400
            );
        }
        // A pulled image stays disabled while its files move and until its
        // first pull finishes (ADR 0055, decision 7). The puller writes the
        // flag itself; the UI and the API come through here.
        if ((int)$this->get('id') > 0 && 1 === (int)$this->get('isEnabled')) {
            if ((new RemoteImageManager())->enableLocked((int)$this->get('id'))) {
                throw new \InvalidArgumentException(
                    _('This image stays disabled until its first pull finishes, and while its files move.'),
                    400
                );
            }
        }
        // Propagate a failed write rather than reporting success; the
        // association work below has no row to attach to either. See
        // tests/save-propagates-failure.test.php.
        if (!parent::save()) {
            return false;
        }
        // isDirty(), not isPopulated(): isPopulated() is also true when
        // 'hosts' was merely lazy-loaded for reading, which would make an
        // unrelated image save (e.g. renaming it) re-run this whole
        // reassignment block for a no-op result. isDirty() only reports
        // true when the caller actually set the host list.
        if ($this->isDirty('hosts')) {
            $ids = Route::getIds(
                'host',
                ['imageID' => $this->get('id')]
            );
            // What THIS object changed: the hosts it dropped from the list
            // it first read (and that are still on the image), and the hosts
            // it added. A host another writer put on the image after that
            // read is in $ids and not in the list, and is not removed. With
            // no first read of the list (a new image) the table is the
            // baseline, as it always was.
            $hosts = self::positiveIntIds($this->get('hosts'));
            $base = array_key_exists('hosts', $this->assocBaseline)
                ? self::positiveIntIds($this->assocBaseline['hosts'])
                : null;
            $AddIDs = $hosts;
            if (null !== $base) {
                $RemIDs = array_intersect(
                    array_diff($base, $hosts),
                    (array)$ids
                );
                $AddIDs = array_diff($hosts, $base);
            } elseif (count($this->get('hosts')) > 0) {
                $DBIDs = $ids;
            } else {
                $RemIDs = $ids;
            }
            if (!isset($RemIDs)) {
                $DBCount = count($DBIDs);
                $tokeep = count($this->get('hosts'));
                if ($DBCount > 0
                    && $DBCount != $tokeep
                ) {
                    $RemIDs = array_diff(
                        (array)$DBIDs,
                        (array)$this->get('hosts')
                    );
                }
            }
            $this->assocBaseline['hosts'] = $hosts;
            $RemIDs = array_filter($RemIDs ?? []);
            if (count($RemIDs) > 0) {
                (new HostManager())->update(
                    [
                        'imageID' => $this->get('id'),
                        'id' => $RemIDs
                    ],
                    '',
                    // NULL, not 0 -- see schema step 386. A host with no
                    // image is a host whose hostImage is NULL.
                    ['imageID' => null]
                );
                unset($RemIDs);
            }
            // No early return for an emptied list (#2689): the storage
            // groups, the primary group and the closing load() below must
            // still run. With no hosts, $AddIDs is empty.
            if (count($AddIDs) > 0) {
                (new HostManager())
                    ->update(
                        ['id' => array_values($AddIDs)],
                        '',
                        ['imageID' => $this->get('id')]
                    );
            }
        }
        $find = [
            'imageID' => $this->get('id'),
            'primary' => 1
        ];
        $primary = Route::getIds(
            'imageassociation',
            $find,
            'storagegroupID'
        );
        $this->assocSetter('Image', 'storagegroup');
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
     * Deletes the image file
     *
     * @return bool
     */
    public function deleteFile()
    {
        if ($this->get('protected')) {
            throw new \Exception(_('Image is protected and cannot be deleted'));
        }
        foreach ($this->get('storagegroups') as $storagegroupID) {
            (new FileDeleteQueue())
                ->set('path', $this->get('path'))
                ->set('pathtype', 'Image')
                ->set('createdTime', self::storageNow())
                ->set('stateID', self::getQueuedState())
                ->set('createdBy', self::$FOGUser->get('name'))
                ->set('storagegroupID', $storagegroupID)
                ->save();
        }
        return true;
    }
    /**
     * Refuses a capture of a protected image: it would replace the files.
     *
     * Host::createImagePackage() and Group::createImagePackage() call it,
     * so every way to start a capture has the check. Route calls it when an
     * edit turns a task into one.
     *
     * @throws \Exception code 400
     *
     * @return void
     */
    public function assertCapturable()
    {
        if ($this->get('protected')) {
            throw new \Exception(
                _('Image is protected'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
    }
    /**
     * Finds an image that uses a folder at a node's location, or a folder
     * in it.
     *
     * FOGFileDeleter asks this before it deletes an image folder on a node,
     * with the location rule of Snapin::fileNamedByOtherAt(): the image
     * counts when it is on the node's group, or on a group with a node at
     * the same address and image path. An image with no group row is on the
     * lowest group id. Every image row counts: disabled, any site. A failed
     * read throws, so the caller refuses (fails closed).
     *
     * @param string $folder  the folder the delete would remove
     * @param int    $groupId the node's group
     * @param string $ip      the node's address
     * @param string $path    the node's image path (ftppath)
     *
     * @return array|null ['id' => int, 'name' => string] of the lowest match,
     *                    or null
     */
    public static function folderUsedAt(
        string $folder,
        int $groupId,
        string $ip,
        string $path
    ): ?array {
        $lowest = '(SELECT MIN(`ngID`) FROM `nfsGroups`)';
        $used = "TRIM(BOTH '/' FROM `i`.`imagePath`)";
        $folder = trim($folder, '/');
        $statement = self::$DB->link()->prepare(
            'SELECT `i`.`imageID`, `i`.`imageName` FROM `images` `i` '
            . 'LEFT JOIN `imageGroupAssoc` `iga` '
            . 'ON `iga`.`igaImageID` = `i`.`imageID` '
            . 'WHERE (' . $used . ' = :folder '
            . 'OR LEFT(' . $used . ', CHAR_LENGTH(:inside1)) = :inside2) '
            . 'AND (COALESCE(`iga`.`igaStorageGroupID`, ' . $lowest . ') = :group '
            . 'OR EXISTS (SELECT 1 FROM `nfsGroupMembers` `n` '
            . 'WHERE `n`.`ngmGroupID` = COALESCE(`iga`.`igaStorageGroupID`, '
            . $lowest . ') '
            . 'AND `n`.`ngmHostname` = :ip '
            . "AND TRIM(BOTH '/' FROM `n`.`ngmFTPPath`) = :path)) "
            . 'ORDER BY `i`.`imageID` LIMIT 1'
        );
        $statement->execute(
            [
                ':folder' => $folder,
                ':inside1' => $folder . '/',
                ':inside2' => $folder . '/',
                ':group' => $groupId,
                ':ip' => $ip,
                ':path' => trim($path, '/')
            ]
        );
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!$row) {
            return null;
        }
        return ['id' => (int)$row['imageID'], 'name' => (string)$row['imageName']];
    }
    /**
     * Loads hosts
     *
     * @return void
     */
    protected function loadHosts()
    {
        $this->_loadHostIds('host', ['imageID' => $this->get('id')]);
    }
    /**
     * Add hosts to image object
     *
     * @param array $addArray the items to add
     *
     * @return object
     */
    public function addHost($addArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$addArray,
            'merge'
        );
    }
    /**
     * Remove hosts from image object
     *
     * @param array $removeArray the items to remove
     *
     * @return object
     */
    public function removeHost($removeArray)
    {
        return $this->addRemItem(
            'hosts',
            (array)$removeArray,
            'diff'
        );
    }
    /**
     * Loads storage groups with this object
     *
     * @return void
     */
    protected function loadStoragegroups()
    {
        $find = ['imageID' => $this->get('id')];
        $groups = Route::getIds(
            'imageassociation',
            $find,
            'storagegroupID'
        );
        if (count($groups) < 1) {
            $groups = Route::getIds('storagegroup', false);
            $groups = [self::minId($groups)];
        }
        $this->set('storagegroups', $groups);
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
     * Gets the storage group
     *
     * @throws Exception
     * @return object
     */
    public function getStorageGroup()
    {
        $groupids = $this->get('storagegroups');
        $count = count($groupids);
        if ($count < 1) {
            $groupids = Route::getIds('storagegroup', false);
            $groupids = [self::minId($groupids)];
            if (count($groupids) < 1) {
                throw new \Exception(_('No viable storage groups found'));
            }
        }
        $primaryGroup = [];
        foreach ($groupids as &$groupid) {
            if (!self::getPrimaryGroup($groupid, $this->get('id'))) {
                continue;
            }
            $primaryGroup[] = $groupid;
            unset($groupid);
        }
        if (count($primaryGroup) < 1) {
            $primaryGroup = self::minId($groupids);
        } else {
            $primaryGroup = array_shift($primaryGroup);
        }

        return new StorageGroup($primaryGroup);
    }
    /**
     * Returns the OS object
     *
     * @return object
     */
    public function getOS()
    {
        return $this->get('os');
    }
    /**
     * Returns the OS family (windows, macos, linux, other) for this image.
     * FOS reads the family from here, not from a list of osIDs. Empty when
     * the image has no valid OS; FOS reads that as "not sent".
     *
     * @return string
     */
    public function getOSFamily()
    {
        $OS = $this->getOS();
        return $OS->isValid() ? $OS->get('family') : '';
    }
    /**
     * Returns the ImageType object
     *
     * @return object
     */
    public function getImageType()
    {
        return $this->get('imagetype');
    }
    /**
     * Returns the ImagePartitionType object
     *
     * @return object
     */
    public function getImagePartitionType()
    {
        return $this->get('imagepartitiontype');
    }
    /**
     * Returns the Architecture object
     *
     * @return Architecture
     */
    public function getArch()
    {
        return $this->get('arch');
    }
    /**
     * Returns the partition type
     *
     * @return string
     */
    public function getPartitionType()
    {
        return $this->getImagePartitionType()->get('type');
    }
    /**
     * Gets the image's primary group
     *
     * @param int $groupID the group id to check
     * @param int $imageID the image id to check
     *
     * @return bool
     */
    public static function getPrimaryGroup($groupID, $imageID)
    {
        if (!$imageID) {
            return true;
        }
        $primaryCount = Route::getCount(
            'imageassociation',
            [
                'imageID' => $imageID,
                'primary' => 1
            ]
        );
        if ($primaryCount < 1) {
            // The image has no primary group. Promote the lowest group that is
            // already associated to primary; if none are associated at all,
            // fall back to the lowest storage group. Mirrors
            // Snapin::getPrimaryGroup(). The previous Route::indiv('image', ...)
            // re-serialized this same image, which re-entered
            // getStorageGroup()/getPrimaryGroup() and recursed until memory was
            // exhausted for any image lacking a primary association.
            $groupids = Route::getIds(
                'imageassociation',
                ['imageID' => $imageID],
                'storagegroupID'
            );
            if (count($groupids) < 1) {
                $groupids = Route::getIds('storagegroup', false);
            }
            $groupid = self::minId($groupids);
            if ($groupid > 0) {
                self::setPrimaryGroup($groupid, $imageID);
            }
        }
        $find = [
            'storagegroupID' => $groupID,
            'imageID' => $imageID
        ];
        $assocID = Route::getIds(
            'imageassociation',
            $find
        );
        $assocID = self::minId($assocID);

        return (new ImageAssociation($assocID))->isPrimary();
    }
    /**
     * Is a group the one replication copies this image from? (#2961)
     *
     * The group that holds the newest copy, else the primary group. The
     * replicator asks this where it used to ask getPrimaryGroup(). It runs
     * getPrimaryGroup() first, which repairs an image with no primary group,
     * as the replicator always did.
     *
     * @param int $groupID the group id to check
     * @param int $imageID the image id to check
     *
     * @return bool
     */
    public static function isReplicationSource($groupID, $imageID)
    {
        self::getPrimaryGroup($groupID, $imageID);
        return ImageSource::isSource((int)$groupID, (int)$imageID);
    }
    /**
     * The group replication copies this image from (#2961)
     *
     * @param int $imageID the image id
     *
     * @return int 0 when the image has no group
     */
    public static function replicationSourceGroupID($imageID)
    {
        return ImageSource::sourceGroupID((int)$imageID);
    }
    /**
     * Gets the primary storage group.
     *
     * @return object
     */
    public function getPrimaryStorageGroup()
    {
        $groupids = Route::getIds(
            'imageassociation',
            [
                'imageID' => $this->get('id'),
                'storagegroupID' => $this->get('storagegroups'),
                'primary' => [1],
            ],
            'storagegroupID'
        );
        if (count($groupids ?: []) < 1) {
            $groupid = self::minId($this->get('storagegroups'));
        } else {
            $groupid = self::minId($groupids);
        }
        return new StorageGroup($groupid);
    }
    /**
     * Sets the primary group for the image
     *
     * @param int $groupID the id to set as primary
     * @param int $imageID the id to use with primary group
     *
     * @return array
     */
    public static function setPrimaryGroup($groupID, $imageID)
    {
        self::_setPrimaryGroup(
            $groupID,
            $imageID,
            'imageID',
            'imageassociation',
            'ImageAssociation'
        );
    }
}
