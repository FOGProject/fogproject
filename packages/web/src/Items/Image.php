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
use FOG\Exception\ImageProtected;
use FOG\Managers\HostManager;
use FOG\Managers\RemoteImageManager;
use FOG\Net\UploadToken;
use FOG\Router\HTTPResponseCodes;
use FOG\Router\Route;
use FOG\Service\ImagePull;
use FOG\Util\DeployPolicy;
use FOG\Util\ImageArchiveStore;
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
     * What a capture adds to the image path to name the replaced copy while
     * the new one lands. A copy the archive cannot take then gets a name of
     * its own: keptName() (#3494).
     */
    const ASIDE = '.movetmp';
    /**
     * The most bytes a file system takes for the name of one folder.
     */
    const FOLDER_BYTES = 255;
    /**
     * The folders of the image store that FOG itself uses: the captures in
     * progress, and the scripts of the administrator (#3695). Every check for
     * these names, and the file lists of a node, read this one list.
     */
    const RESERVED_FOLDERS = ['dev', 'postdownloadscripts', 'postinitscripts'];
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
     * Whether giving this image to these hosts changes one of them.
     *
     * For an edit of several hosts, which is checked against the scope of the
     * image only when the image is new to a host. No hosts counts as new.
     *
     * @param int   $imageID the image id
     * @param array $hostIDs the ids of the hosts that get it
     *
     * @return bool
     */
    public static function isNewFor($imageID, array $hostIDs)
    {
        $hostIDs = array_values(array_unique(self::positiveIntIds($hostIDs)));
        return count($hostIDs) < 1
            || Route::getCount(
                'host',
                ['id' => $hostIDs, 'imageID' => [(int)$imageID]]
            ) < count($hostIDs);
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
     * The fields that a save gives a new or a changed value.
     *
     * An image that came with its task (Task::getImage()) has no original
     * values: setQuery() does not set them (#3494). Then the stored row is
     * read, so an old value is not taken for a changed one.
     *
     * @param string[] $fields the fields to compare
     *
     * @return string[] all of them for an image with no stored row
     */
    private function _changedFields(array $fields): array
    {
        $stored = $this->original;
        if ((int)$this->get('id') < 1) {
            $stored = [];
        } elseif (array_diff_key(array_flip($fields), $stored)) {
            $query = self::$DB->link()->prepare('SELECT * FROM `images` WHERE `imageID` = ?');
            $query->execute([(int)$this->get('id')]);
            $row = $query->fetchAll(\PDO::FETCH_ASSOC)[0] ?? [];
            foreach ($fields as $field) {
                $column = $this->databaseFields[$field];
                if (!array_key_exists($field, $stored) && array_key_exists($column, $row)) {
                    $stored[$field] = $row[$column];
                }
            }
        }
        return array_values(array_filter($fields, function ($field) use ($stored) {
            return !array_key_exists($field, $stored)
                || (string)$stored[$field] !== (string)$this->get($field);
        }));
    }
    /**
     * True when another image has the folder that a path names (#3629).
     *
     * It compares the folders, not the text: `win`, `win/` and `/win` are one
     * folder. So every writer of a path has the same answer.
     *
     * @param string $path     the path
     * @param int    $exceptID an image that may have the folder
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return bool
     */
    public static function pathInUse(string $path, int $exceptID = 0): bool
    {
        $mine = StorageNode::plainPath($path);
        $query = self::$DB->link()->prepare('SELECT `imagePath` FROM `images` WHERE `imageID` <> ?');
        $query->execute([$exceptID]);
        foreach ($query->fetchAll(\PDO::FETCH_COLUMN) as $other) {
            if ($mine === StorageNode::plainPath((string)$other)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Finds an image whose path is a folder, inside it or around it, on any
     * storage group (#4176).
     *
     * FOGFileDeleter asks this before it deletes an image folder on a node.
     * Two nodes with different addresses can use one share, and nothing in the
     * database says so. So it compares only the paths, as _assertPathFree()
     * does. A path with no folder name does not count. A kept copy with no
     * image ID goes by the path, as in folderUsedAt(). That method answers for
     * one machine, and a capture keeps its rules.
     *
     * @param string $folder the folder, relative to the image store
     *
     * @throws \PDOException when the read fails, so the caller keeps the folder
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string, as
     *                    stored] of the lowest image ID, or null
     */
    public static function pathOverlap(string $folder): ?array
    {
        $mine = StorageNode::plainPath($folder);
        $rows = self::$DB->link()->query('SELECT `imageID`, `imageName`, `imagePath` FROM `images` ORDER BY `imageID`');
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $path)) {
            $theirs = StorageNode::plainPath((string)$path);
            if ('' === $theirs) {
                continue;
            }
            $copy = self::keptName($mine, $theirs);
            if (0 === strpos($mine . '/', $theirs . '/')
                || 0 === strpos($theirs . '/', $mine . '/')
                || ($copy && $copy['image'] < 1)
            ) {
                return ['id' => (int)$id, 'name' => (string)$name, 'path' => (string)$path];
            }
        }
        return null;
    }
    /**
     * Refuses the folder of another image, and a path inside it (#3531) or
     * around it.
     *
     * A capture or a delete of the outer image takes its whole folder, so the
     * files of the inner one would go with it. Every image counts, whatever
     * its storage groups are: a group can be added later, and that checks no
     * path.
     *
     * A path with no folder name is the image store, so it is around every
     * image, also when there is no other one yet (#3549).
     *
     * @param string $path the new path
     *
     * @throws \InvalidArgumentException code 400
     *
     * @return void
     */
    private function _assertPathFree(string $path)
    {
        $mine = StorageNode::plainPath($path);
        if ('' === $mine) {
            throw new \InvalidArgumentException(
                sprintf(
                    _('The image path "%s" names no folder, so it is the whole image store. A capture or a delete of this image would remove the files of every image. Use a folder name.'),
                    $path
                ),
                400
            );
        }
        if (self::pathInUse($path, (int)$this->get('id'))) {
            throw new \InvalidArgumentException(
                _('The path requested is already in use by another image!'),
                400
            );
        }
        $query = self::$DB->link()->prepare(
            'SELECT `imageID`, `imageName`, `imagePath` FROM `images` WHERE `imageID` <> ? ORDER BY `imageID`'
        );
        $query->execute([(int)$this->get('id')]);
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $other)) {
            $theirs = StorageNode::plainPath((string)$other);
            if ('' === $theirs) {
                continue;
            }
            if (0 === strpos($mine, $theirs . '/')) {
                $text = _('The image path %1$s is inside %2$s, the folder of image %3$s. A capture or a delete of that image would remove the files of this one. Use a path outside that folder.');
                $unnamed = _('The image path %s is inside the folder of another image. A capture or a delete of that image would remove the files of this one. Use a path outside that folder.');
            } elseif (0 === strpos($theirs, $mine . '/')) {
                $text = _('The image path %1$s contains %2$s, the folder of image %3$s. A capture or a delete of this image would remove the files of that one. Use another path.');
                $unnamed = _('The image path %s contains the folder of another image. A capture or a delete of this image would remove the files of that one. Use another path.');
            } else {
                continue;
            }
            $text = sprintf($text, $path, $other, $name);
            // The name and the folder of an image the user may not see go to
            // the log only, so an administrator can still find it.
            if (!self::_mayName((int)$id, false)) {
                self::logFault($text);
                $text = sprintf($unnamed, $path);
            }
            throw new \InvalidArgumentException($text, 400);
        }
    }
    /**
     * May the user read the name of an image in a refusal?
     *
     * A client or a service has no user, and its texts have the names. Any
     * other caller with no user does not get them.
     *
     * @param int  $id      the image ID
     * @param bool $deleted not used: this line has no Recently Deleted. The
     *                      signature is that of working-1.9, so the merge-up
     *                      is simple
     *
     * @return bool false also when the check fails
     */
    private static function _mayName(int $id, bool $deleted): bool
    {
        try {
            if (!self::$FOGUser->isValid()) {
                return defined('FOG_MACHINE_REQUEST');
            }
            return Authorization::can('image.view')
                && Authorization::objectInScope('image', $id);
        } catch (\Throwable $e) {
            return false;
        }
    }
    /**
     * Stores data into the database
     *
     * @return bool|object
     */
    public function save()
    {
        $changed = $this->_changedFields(['name', 'path', 'archiveKeep']);
        // The name goes into the transfer log name that the lftp script
        // holds, and lftp splits that script at a newline. So a new or a
        // changed name may not have a control character.
        $imageName = (string)$this->get('name');
        if (in_array('name', $changed, true)) {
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
        if (in_array('path', $changed, true)) {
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
            // A capture or a delete of an image in one of these folders would
            // replace or remove it (#3695). Before the overlap check, so every
            // writer gives the text of New Image.
            if (in_array(explode('/', StorageNode::plainPath($path))[0], self::RESERVED_FOLDERS, true)) {
                throw new \InvalidArgumentException(
                    _('Please choose a different filename/path as this is reserved'),
                    400
                );
            }
            // A capture keeps replaced copies beside the image folder, and a
            // capture or a delete of that image can delete them (#3494).
            foreach (explode('/', $path) as $folder) {
                $aside = strripos($folder, self::ASIDE);
                if (false !== $aside && null !== self::keptName($folder, substr($folder, 0, $aside))) {
                    throw new \InvalidArgumentException(
                        sprintf(
                            _('The image path %s has a folder name that FOG gives to replaced copies of an image. Use a path without .movetmp.'),
                            $path
                        ),
                        400
                    );
                }
            }
            // The longest name of such a copy must fit in the same folder.
            $room = self::FOLDER_BYTES
                - strlen(self::ASIDE . '.img2147483647.gen4294967295.999' . ImageArchiveStore::DROP);
            if (strlen(substr((string)strrchr('/' . trim($path, '/'), '/'), 1)) > $room) {
                throw new \InvalidArgumentException(
                    sprintf(
                        _('The last folder name of the image path %1$s is too long. Use %2$d bytes or fewer, so FOG can give a name to the replaced copies of the image.'),
                        $path,
                        $room
                    ),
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
            $this->_assertPathFree($path);
        }
        // The keep number is NULL (inherit), or a whole number 0 to 100. The
        // REST PUT and PATCH and the edit page save through here, so they
        // share this one check. Checked only for a new image or a changed
        // number, as the name and the path are, so an unrelated save never
        // trips on the stored value.
        $keep = $this->get('archiveKeep');
        if (in_array('archiveKeep', $changed, true)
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
     * Queues the delete of the image folder. Call it before destroy().
     *
     * @return bool
     */
    public function deleteFile()
    {
        if ($this->get('protected')) {
            throw new \Exception(_('Image is protected and cannot be deleted'));
        }
        FileDeleteQueue::queueRows(FileDeleteQueue::rowsFor('Image', [$this->get('id')]));
        return true;
    }
    /**
     * Refuses a capture of a protected image: it would replace the files.
     * Refuses one of an image whose folder holds the folder of another image
     * too: that folder moves as a whole when the capture lands (#3531). And
     * one that another image store needs: assertNoOtherStore(). And one that
     * no enabled master node can take (#4429).
     *
     * Host::createImagePackage() and Group::createImagePackage() call it,
     * so every way to start a capture has the check. Route calls it when an
     * edit turns a task into one.
     *
     * @throws ImageProtected code 400
     * @throws \PDOException  when a read fails, so nothing starts
     *
     * @return void
     */
    public function assertCapturable()
    {
        if ($this->get('protected')) {
            throw new ImageProtected(
                _('Image is protected'),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        $path = (string)$this->get('path');
        // No such image: the other checks of the caller answer that.
        if ('' === $path) {
            return;
        }
        $inside = self::foldersInside($path, (int)$this->get('id'));
        // Only the places where a capture of this image can land: the site of
        // the host picks one of them (BootMenuBase::captureSiteMaster()). A
        // plugin can still send it to another group, so TaskQueue::checkout()
        // asks again.
        $groups = (array)$this->get('storagegroups') ?: [$this->getStorageGroup()->get('id')];
        $masters = self::$DB->link()->prepare(
            'SELECT `ngmGroupID`, `ngmHostname`, `ngmFTPPath`, `ngmMemberName` FROM `nfsGroupMembers`'
            . " WHERE `ngmIsMasterNode` = '1' AND `ngmIsEnabled` = '1' AND FIND_IN_SET(`ngmGroupID`, ?)"
        );
        $masters->execute([implode(',', $groups)]);
        $masters = $masters->fetchAll(\PDO::FETCH_NUM);
        // No group of the image can take the upload. The check-in would refuse
        // it, so say it now (#4429). A plugin can choose another group.
        if (!$masters && !self::$HookManager->hasListeners('HOST_NEW_SETTINGS')) {
            throw new ImageProtected(ImageSource::noMasterText(), HTTPResponseCodes::HTTP_BAD_REQUEST);
        }
        foreach ($masters as list($group, $ip, $root, $node)) {
            $this->assertNoOtherStore((int)$group, (string)$ip, (string)$root, (string)$node);
            $here = $inside ? StorageNode::itemsAt('image', (int)$group, (string)$ip, (string)$root) : [];
            foreach ($here as $row) {
                if (isset($inside[$row['id']])) {
                    $text = sprintf(
                        _('The folder of image %1$s contains the folder of image %2$s, so a capture of %1$s would remove the files of %2$s. Change the image path of %1$s to a folder of its own.'),
                        $this->get('name'),
                        $row['name']
                    );
                    if (!self::_mayName((int)$row['id'], false)) {
                        self::logFault($text);
                        $text = sprintf(
                            _('The folder of image %1$s contains the folder of another image, so a capture of %1$s would remove the files of that image. Change the image path of %1$s to a folder of its own.'),
                            $this->get('name')
                        );
                    }
                    // The user may not see this image itself (#4673).
                    $text = DeployPolicy::scopedText(
                        $text,
                        _('The folder of the image contains the folder of another image, so a capture would remove the files of that image. Change the image path to a folder of its own.'),
                        ['image' => (int)$this->get('id')]
                    );
                    throw new ImageProtected($text, HTTPResponseCodes::HTTP_BAD_REQUEST);
                }
            }
        }
    }
    /**
     * Refuses a capture into a folder that the image store of another storage
     * node record of the same machine needs (#3890): the store itself, a
     * folder around it, or a folder in it that something there uses.
     *
     * The image paths do not show this. Each is relative to its own store, and
     * one store can be in another. So folderUsedAt() compares full folders.
     *
     * @param int    $groupId the group of the node that the capture lands on
     * @param string $ip      the address of that node
     * @param string $path    its image path (ftppath)
     * @param string $node    its name
     *
     * @throws ImageProtected code 400, also when FOG cannot tell whether two
     *                        records are one machine
     * @throws \PDOException  when a read fails, so the caller refuses
     *
     * @return void
     */
    public function assertNoOtherStore(int $groupId, string $ip, string $path, string $node): void
    {
        $other = self::folderUsedAt((string)$this->get('path'), $groupId, $ip, $path, false, (int)$this->get('id'));
        if (null === $other) {
            return;
        }
        $text = sprintf(
            0 === $other['id']
                ? _('The folder of image %1$s is, holds or is part of the image store of storage node %2$s, so a capture of %1$s would remove files that this store needs. Change the image path of %1$s to a folder of its own.')
                : _('The folder of image %1$s is, or contains, the folder of image %2$s in the image store of another storage node record of the same machine, so a capture of %1$s would remove the files of %2$s. Change the image path of %1$s to a folder of its own.'),
            $this->get('name'),
            // No name: the store of the node that was asked about.
            '' === $other['name'] ? $node : $other['name']
        );
        // ID 0 is a store, whose text names a storage node and no image. A
        // client at checkout has no user, so its text keeps the name.
        if (0 !== $other['id'] && !self::_mayName((int)$other['id'], false)) {
            self::logFault($text);
            $text = sprintf(
                _('The folder of image %1$s is, or contains, the folder of another image in the image store of another storage node record of the same machine, so a capture of %1$s would remove the files of that image. Change the image path of %1$s to a folder of its own.'),
                $this->get('name')
            );
        }
        // The user may not see this image itself (#4673).
        $text = DeployPolicy::scopedText(
            $text,
            0 === $other['id']
                ? _('The folder of the image is, holds or is part of the image store of a storage node, so a capture would remove files that this store needs. Change the image path to a folder of its own.')
                : _('The folder of the image is, or contains, the folder of another image in the image store of another storage node record of the same machine, so a capture would remove the files of that image. Change the image path to a folder of its own.'),
            ['image' => (int)$this->get('id')]
        );
        throw new ImageProtected($text, HTTPResponseCodes::HTTP_BAD_REQUEST);
    }
    /**
     * The images whose folder is inside a folder, on any storage group.
     *
     * @param string $folder  the image path of the outer folder
     * @param int    $imageID the image that has that folder
     *
     * @throws \Exception when the read fails, so the caller refuses
     *
     * @return array image ID => ['name' => string, 'below' => string], where
     *               below is the path from the outer folder on, as stored
     */
    public static function foldersInside(string $folder, int $imageID): array
    {
        $outer = StorageNode::plainPath($folder);
        if ('' === $outer) {
            return [];
        }
        $query = self::$DB->link()->prepare(
            'SELECT `imageID`, `imageName`, `imagePath` FROM `images` WHERE `imageID` <> ? ORDER BY `imageID`'
        );
        $query->execute([$imageID]);
        $inside = [];
        foreach ($query->fetchAll(\PDO::FETCH_NUM) as list($id, $name, $path)) {
            if (0 !== strpos(StorageNode::plainPath((string)$path), $outer . '/')) {
                continue;
            }
            // With its letter case: this one names a folder on the disk.
            $parts = StorageNode::pathParts((string)$path);
            $inside[(int)$id] = [
                'name' => (string)$name,
                'below' => implode('/', array_slice($parts, substr_count($outer, '/') + 1))
            ];
        }
        return $inside;
    }
    /**
     * The same for a folder on a node, in every image store around it (#3890):
     * one folder has another image path in each of them. The machine of a store
     * does not count, so the caller looks on the disk for the folders.
     *
     * @param string $folder  the full path of the folder
     * @param int    $imageID the image that has that folder
     *
     * @throws \Exception when the read fails, so the caller refuses
     *
     * @return array a list of what foldersInside() gives for each image
     */
    public static function foldersInsideStores(string $folder, int $imageID): array
    {
        $full = StorageNode::plainPath($folder);
        $stores = self::$DB->link()->query(
            'SELECT `ngmFTPPath` FROM `nfsGroupMembers` UNION SELECT `ngmRootPath` FROM `nfsGroupMembers`'
        )->fetchAll(\PDO::FETCH_COLUMN);
        $inside = [];
        foreach ($stores as $store) {
            $store = StorageNode::plainPath((string)$store);
            if ('' === $store || 0 === strpos($full, $store . '/')) {
                $below = ltrim(substr($full, strlen($store)), '/');
                $inside = array_merge($inside, self::foldersInside($below, $imageID));
            }
        }
        return $inside;
    }
    /**
     * The part of a file's path that is not the image's own (#3549): the
     * folder of another image, or a copy that a capture kept (keptName()).
     *
     * @param string $file    a file or a folder, relative to the image folder
     * @param array  $folders the folders of other images in it, each 'below'
     *                        of foldersInside()
     *
     * @return string|null that part, as $file spells it; null when $file is
     *                     the image's own
     */
    public static function insideFolder(string $file, array $folders): ?string
    {
        $plain = StorageNode::plainPath($file) . '/';
        foreach (self::foreignPatterns($folders) as $pattern) {
            if (1 === preg_match('/^' . $pattern . '\//i', $plain, $part)) {
                return implode('/', array_slice(explode('/', $file), 0, substr_count($part[0], '/')));
            }
        }
        return null;
    }
    /**
     * The patterns of what is in an image folder and is not that image's. Each
     * matches a whole path that StorageNode::plainPath() gives. The helper of
     * the HTTPS pull gets them.
     *
     * A kept copy with an image ID is never the image's own, at any depth: a
     * path change moves no files, so its image can be anywhere by now. One
     * with no ID counts only beside the folder of another image. While a
     * capture lands, it can be the only old copy of that image.
     *
     * @param array $folders see insideFolder()
     *
     * @return string[] without anchors, for a regex between two slashes
     */
    public static function foreignPatterns(array $folders): array
    {
        $patterns = ['([^\/]+\/)*?[^\/]+' . self::keptPattern(true)];
        foreach ($folders as $folder) {
            $patterns[] = preg_quote(StorageNode::plainPath((string)$folder), '/') . '(' . self::keptPattern() . ')?';
        }
        return $patterns;
    }
    /**
     * Finds a kept copy (keptName()) of an image at any depth in a folder on a
     * node, for a caller that moves or deletes that folder as a whole.
     *
     * It is there when the path of its image was inside the folder and then
     * changed: a path change moves no files. So no path in the database names
     * it, and only the disk can tell. A copy counts while its image exists. A
     * copy whose delete began (ImageArchiveStore::DROP) is of no more use, and
     * the name without an ID names no image, so neither counts.
     *
     * A link is not followed: the move and the delete take the link, not what
     * it points to. The chunk stores hold no image folder and many files.
     *
     * @param object $ssh     the open session to the node
     * @param string $folder  the full path of the folder on the node
     * @param int    $imageID an image whose own copies do not count, 0 for none
     *
     * @throws \Exception when a folder or the database cannot be read, so the
     *                    caller refuses
     *
     * @return array|null ['id' => int, 'name' => string, 'path' => string] of
     *                    the first copy, or null
     */
    public static function keptCopyInside($ssh, string $folder, int $imageID = 0): ?array
    {
        $isFolder = static function (string $path) use ($ssh): bool {
            $stat = @$ssh->sftp_lstat($path);
            if (false === $stat && !$ssh->isGone($path)) {
                throw new \Exception(sprintf(_('The folder %s cannot be read.'), $path));
            }
            return is_array($stat) && 0040000 === ((int)($stat['mode'] ?? 0) & 0170000);
        };
        $folder = rtrim($folder, '/');
        $todo = $isFolder($folder) ? [$folder] : [];
        $owner = null;
        while ($todo) {
            $path = array_pop($todo);
            $names = $ssh->listDir($path);
            if (null === $names) {
                throw new \Exception(sprintf(_('The folder %s cannot be read.'), $path));
            }
            foreach ($names as $name) {
                $name = (string)$name;
                $inner = $path . '/' . $name;
                if (in_array($name, [ImageChunker::CHUNK_DIR, ImagePull::PULL_DIR], true) || !$isFolder($inner)) {
                    continue;
                }
                $todo[] = $inner;
                $copy = self::keptName($name, (string)substr($name, 0, (int)strripos($name, self::ASIDE)));
                if (!$copy || $copy['drop'] || $copy['image'] < 1 || $copy['image'] === $imageID) {
                    continue;
                }
                $owner = $owner ?? self::$DB->link()->prepare('SELECT `imageName` FROM `images` WHERE `imageID` = ?');
                $owner->execute([$copy['image']]);
                $of = $owner->fetchColumn();
                $owner->closeCursor();
                if (false !== $of) {
                    return ['id' => $copy['image'], 'name' => (string)$of, 'path' => $inner];
                }
            }
        }
        return null;
    }
    /**
     * Finds an image that uses a folder at a node's location, or a folder
     * in it.
     *
     * FOGFileDeleter asks this before it deletes an image folder on a node, and
     * assertNoOtherStore() before a capture replaces one.
     * It compares full paths with the image path and the FTP path of every node
     * record of the same machine (StorageNode::sameMachine()), disabled ones
     * too, because one store can be in another (#3882). A folder that is a
     * store, or holds one, is used. In a store, the images of the record's
     * group count, disabled ones and those of any site too. An image with no
     * group row is on the lowest group id. Letter case does not matter: see
     * plainPath().
     * The copies a capture kept beside an image (keptName()) are used too
     * (#3494). The ID in the name says whose copy it is: that image uses it
     * for as long as it is there, whatever its path is now. A name with no ID
     * goes by the path.
     *
     * For a capture ($exceptImageID) the captured image does not count. Nor
     * does an image of a record with the same path as the node: two images may
     * share one folder there, and TaskQueue::checkout() looks on the disk for
     * one that is inside. In another store, what _storeUses() finds counts too.
     *
     * The folder is compared under the FTP path and under the root path of its
     * node, because the two can differ for one store.
     *
     * Limits: it compares text, so a store behind a symbolic link is not found.
     * And an image that is not in the group of a store can have its files there.
     * When that is this same folder, nothing says whose files are in it.
     *
     * @param string $folder        the folder that would be removed or replaced
     * @param int    $groupId       the node's group
     * @param string $ip            the node's address
     * @param string $path          the node's image path (ftppath)
     * @param bool   $kept          false to ask only for the folders
     *                              themselves, not for the copies kept beside
     *                              them
     * @param int    $exceptImageID the image that a capture would replace: the
     *                              rules for a capture above hold. 0 for a
     *                              delete
     *
     * @throws \PDOException  when the read fails, so the caller refuses
     * @throws ImageProtected when nobody can tell whether a record that needs
     *                        the folder is the same machine, so the caller
     *                        refuses
     *
     * @return array|null ['id' => int, 'name' => string] of an image that uses
     *                    it; for a store, ID 0 and the name of its node, ''
     *                    for the node of the caller; or null
     */
    public static function folderUsedAt(
        string $folder,
        int $groupId,
        string $ip,
        string $path,
        bool $kept = true,
        int $exceptImageID = 0
    ): ?array {
        $folder = StorageNode::plainPath($folder);
        $copy = $kept ? self::keptName($folder, (string)substr($folder, 0, (int)strripos($folder, self::ASIDE))) : null;
        if ($copy && $copy['image'] > 0) {
            $owner = self::$DB->link()->prepare('SELECT `imageName` FROM `images` WHERE `imageID` = ?');
            $owner->execute([$copy['image']]);
            $name = $owner->fetchColumn();
            if (false !== $name) {
                return ['id' => $copy['image'], 'name' => (string)$name];
            }
        }
        $rows = self::$DB->link()->prepare(
            'SELECT COALESCE(`igaStorageGroupID`, (SELECT MIN(`ngID`) FROM `nfsGroups`)), `imageID`, `imageName`, `imagePath`'
            . ' FROM `images` LEFT JOIN `imageGroupAssoc` ON `igaImageID` = `imageID` WHERE `imageID` <> ? ORDER BY `imageID`'
        );
        $rows->execute([$exceptImageID]);
        $images = [];
        foreach ($rows->fetchAll(\PDO::FETCH_NUM) as list($group, $id, $name, $imagePath)) {
            $images[(int)$group][] = [(int)$id, (string)$name, StorageNode::plainPath((string)$imagePath)];
        }
        $nodes = self::$DB->link()->query(
            'SELECT `ngmGroupID`, `ngmHostname`, `ngmFTPPath`, `ngmMemberName`, `ngmRootPath` FROM `nfsGroupMembers`'
            . ' UNION SELECT `ngmGroupID`, `ngmHostname`, `ngmRootPath`, `ngmMemberName`, `ngmFTPPath` FROM `nfsGroupMembers`'
        )->fetchAll(\PDO::FETCH_NUM);
        // First the node of the caller: its answer needs no name lookup, and it
        // counts when its record is gone by now.
        array_unshift($nodes, [$groupId, $ip, $path, '', '']);
        // The names of the caller's store, and of the folder in each. An FTP
        // server that shows its users another root gives a store two names.
        $own = StorageNode::plainPath($path);
        $fulls = [$own => trim($own . '/' . $folder, '/')];
        foreach ($nodes as list($group, $host, $root, , $also)) {
            if ((int)$group === $groupId && (string)$host === $ip && '' !== trim((string)$also)
                && StorageNode::plainPath((string)$root) === $own
            ) {
                $name = StorageNode::plainPath((string)$also);
                $fulls[$name] = trim($name . '/' . $folder, '/');
            }
        }
        $capture = $exceptImageID > 0;
        $unknown = null;
        foreach ($nodes as list($group, $host, $root, $nodeName)) {
            $store = StorageNode::plainPath((string)$root);
            $usedBy = null;
            foreach ($fulls as $name => $full) {
                // PHP makes an integer of a key such as '2024'.
                $usedBy = $usedBy ?? self::_neededIn(
                    $store,
                    $full,
                    (string)$name,
                    $capture,
                    $capture && isset($fulls[$store]),
                    (int)$group,
                    (string)$nodeName,
                    $images[(int)$group] ?? [],
                    $copy
                );
            }
            // Only now, because a name that does not resolve can take seconds.
            $same = $usedBy ? StorageNode::sameMachine($ip, (string)$host) : false;
            if ($same) {
                return $usedBy;
            }
            $unknown = $unknown ?? (null === $same ? [$ip, (string)$host, (string)$nodeName] : null);
        }
        if ($unknown) {
            throw new ImageProtected(
                vsprintf(
                    _('FOG cannot tell whether %1$s and %2$s (storage node %3$s) are one machine: one of them does not resolve, or one has only IPv4 and the other only IPv6. Correct the address, add the missing address to the storage node, or delete the storage node if it is gone.'),
                    $unknown
                ),
                HTTPResponseCodes::HTTP_BAD_REQUEST
            );
        }
        return null;
    }
    /**
     * What needs a folder in one image store, for folderUsedAt(). All paths
     * are full, from StorageNode::plainPath().
     *
     * @param string     $store     the image store
     * @param string     $full      the folder
     * @param string     $own       the store that the folder is in
     * @param bool       $capture   true for a capture
     * @param bool       $sameStore true to ask only whether the folder is, or
     *                              holds, the store
     * @param int        $groupId   the group of the store's node
     * @param string     $nodeName  the name of the store's node
     * @param array      $images    [id, name, path] of each image of the group
     * @param array|null $copy      what keptName() reads in the folder
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return array|null as folderUsedAt()
     */
    private static function _neededIn(
        string $store,
        string $full,
        string $own,
        bool $capture,
        bool $sameStore,
        int $groupId,
        string $nodeName,
        array $images,
        ?array $copy
    ): ?array {
        if (0 === strpos($store . '/', $full . '/')) {
            return ['id' => 0, 'name' => $nodeName];
        }
        if ($sameStore || ('' !== $store && 0 !== strpos($full, $store . '/'))) {
            return null;
        }
        $below = ltrim(substr($full, strlen($store)), '/');
        foreach ($images as list($id, $name, $imagePath)) {
            if (0 === strpos($imagePath . '/', $below . '/')
                || ($copy && $copy['image'] < 1 && null !== self::keptName($below, $imagePath))
            ) {
                return ['id' => $id, 'name' => $name];
            }
        }
        if (!$capture) {
            return null;
        }
        $isInside = '' === $store || 0 === strpos($own, $store . '/');
        $ownBelow = $isInside ? ltrim(substr($own, strlen($store)), '/') : '';
        return self::_storeUses($below, $groupId, $ownBelow) ? ['id' => 0, 'name' => $nodeName] : null;
    }
    /**
     * Whether a folder in an image store is, holds or lies in one that the
     * store uses for more than an image (#3890): a folder of FOG itself, such
     * as the captures in progress, or a sync item of the storage group. The
     * snapin and SSL folders of a node do not count, as in save().
     *
     * A folder that holds the captured node's own store does not count, for
     * example a store /images/dev beside the store /images. What is in that
     * store is its own, and a refusal would stop every capture into it.
     *
     * @param string $below    the folder in the store, from plainPath()
     * @param int    $groupId  the group of the store's node
     * @param string $ownBelow the captured node's own store in this one, or ''
     *
     * @throws \PDOException when the read fails, so the caller refuses
     *
     * @return bool
     */
    private static function _storeUses(string $below, int $groupId, string $ownBelow): bool
    {
        $items = self::$DB->link()->prepare(
            'SELECT `spPath` FROM `syncPaths` INNER JOIN `syncPathGroupAssoc` ON `spgaSyncPathID` = `spID`'
            . ' WHERE `spgaStorageGroupID` = ?'
        );
        $items->execute([$groupId]);
        $used = array_merge(
            self::RESERVED_FOLDERS,
            [UploadToken::STAGING, ImageChunker::CHUNK_DIR, ImagePull::PULL_DIR],
            $items->fetchAll(\PDO::FETCH_COLUMN)
        );
        foreach ($used as $folder) {
            $folder = StorageNode::plainPath((string)$folder);
            if ('' !== $ownBelow && 0 === strpos($ownBelow . '/', $folder . '/')) {
                continue;
            }
            if (0 === strpos($below . '/', $folder . '/') || 0 === strpos($folder . '/', $below . '/')) {
                return true;
            }
        }
        return false;
    }
    /**
     * Reads the name of a copy that a capture kept beside an image (#3494):
     *
     * - <image>.movetmp: the replaced copy while the new one lands. It names
     *   no image. When a request ends there and another image takes the path,
     *   the next capture of that image takes the copy for its own.
     * - <image>.movetmp.img<ID>.gen<G>, or .gen<G>.<n> when that name was
     *   taken: the copy of generation G of the image with that ID, which the
     *   archive could not take. The ID stays right when the image gets
     *   another path and a new image gets this one.
     * - Each of them with ImageArchiveStore::DROP: a delete of it began.
     *
     * The whole name must match, so an image with a longer name is not one.
     *
     * A change of the image path moves no files: the image folder stays at
     * the old path, and so do its kept copies.
     *
     * @param string $name  the name or the path of a folder
     * @param string $image the image folder, in the same form
     *
     * @return array|null ['image' => int, 0 for none, 'generation' => int, -1
     *                    for none, 'number' => int, 'drop' => bool]; null when
     *                    it is no such name
     */
    public static function keptName(string $name, string $image): ?array
    {
        if (0 !== strpos($name, $image)
            || 1 !== preg_match(
                '/^' . self::keptPattern() . '$/Di',
                substr($name, strlen($image)),
                $part
            )
        ) {
            return null;
        }
        return [
            'image' => (int)($part[2] ?? 0),
            'generation' => '' === ($part[3] ?? '') ? -1 : (int)$part[3],
            'number' => (int)($part[5] ?? 0),
            'drop' => '' !== ($part[6] ?? '')
        ];
    }
    /**
     * The pattern of what keptName() reads after the image folder. lftp gets
     * it too, so it has only what a POSIX extended regex knows.
     *
     * @param bool $withID true for the names with an image ID only (#3549)
     *
     * @return string without anchors, for a regex between two slashes
     */
    public static function keptPattern(bool $withID = false): string
    {
        return preg_quote(self::ASIDE, '/')
            . '(\.img([0-9]+)\.gen([0-9]+)(\.([0-9]+))?)' . ($withID ? '' : '?')
            . '(' . preg_quote(ImageArchiveStore::DROP, '/') . ')?';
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
        $this->_holdStorageGroups((array)$groups);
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
        return $this->_addStorageGroups((array)$addArray);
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
        return $this->_removeStorageGroups((array)$removeArray);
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
        return self::_isPrimaryGroup(
            $groupID,
            $imageID,
            'imageID',
            'imageassociation',
            'ImageAssociation'
        );
    }
    /**
     * Is a group the one replication copies this image from? (#2961)
     *
     * The group that holds the newest copy, else the primary group. The
     * replicator asks this where it used to ask getPrimaryGroup(). It runs
     * getPrimaryGroup() first, which sets the flag of an image with no primary
     * group (on the main server only), as the replicator always did.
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
    /**
     * Adds the size of one captured partition to the image's size list.
     *
     * The list holds one entry per partition, each closed by a colon. The
     * database reads, checks and appends in one UPDATE, so two reports at once
     * both land. A size the list already holds changes nothing: FOS sends the
     * same size with each report of a partition.
     *
     * @param int    $imageID the image that is being captured
     * @param string $size    the partition size FOS reported
     *
     * @return void
     */
    public static function addCapturedSize(int $imageID, string $size): void
    {
        // The size is bound under two names: a native prepare refuses one
        // name used twice.
        self::$DB->query(
            'UPDATE `images` SET `imageSize` = CONCAT(`imageSize`, '
            . "IF(`imageSize` = '' OR RIGHT(`imageSize`, 1) = ':', '', ':'), "
            . ":size, ':') "
            . 'WHERE `imageID` = :id '
            . "AND LOCATE(CONCAT(':', :entry, ':'), CONCAT(':', `imageSize`, ':')) = 0",
            [],
            [
                ':size' => $size,
                ':id' => $imageID,
                ':entry' => $size
            ]
        );
    }
}
